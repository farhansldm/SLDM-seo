<?php

declare(strict_types=1);

namespace App\LearningAgent;

use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Uuid;
use PDO;
use RuntimeException;

final class LearningTrainer
{
    public const DEDUP_COSINE_THRESHOLD = 0.90;

    /** @var callable|null */
    private $distillerTransport;

    public function __construct(
        private readonly PDO $pdo,
        private readonly EmbeddingClient $embeddings,
        private readonly string $provider = 'gemini',
        private readonly string $apiKey = '',
        private readonly string $model = 'gemini-4-hydrogen',
        ?callable $distillerTransport = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->distillerTransport = $distillerTransport;
    }

    /**
     * Distills un-processed edited/rejected rows from team_feedback_ledger into generalizable learned rules,
     * embeds into binary float32 BLOB, deduplicates at cosine >= 0.90 (boosting confidence +0.25),
     * and queues global ('*') rules as pending_lead_review.
     *
     * @return array{processed: int, createdRules: int, deduplicatedBoosts: int, pendingLeadReview: int}
     */
    public function processPendingFeedback(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT l.id, l.workspace_id, l.project_id, l.episode_id, l.action, l.reason_code,
                    l.reviewer_notes, l.agent_output_json, l.team_corrected_output_json,
                    e.task_type, e.industry_tag, e.primary_keyword
             FROM team_feedback_ledger l
             INNER JOIN agent_episodes e ON e.id = l.episode_id AND e.workspace_id = l.workspace_id
             WHERE l.distilled_at IS NULL
               AND l.action IN ('edited', 'rejected')
             ORDER BY l.created_at ASC
             LIMIT :limit"
        );
        $stmt->bindValue('limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $processed = 0;
        $created = 0;
        $dedupBoosts = 0;
        $pendingLead = 0;
        $now = gmdate('Y-m-d H:i:s');

        foreach ($rows as $row) {
            $ledgerId = (string) $row['id'];
            $workspaceId = (string) $row['workspace_id'];
            $episodeId = (string) $row['episode_id'];
            $taskType = (string) $row['task_type'];
            $industryTag = (string) ($row['industry_tag'] ?: 'general');
            $agentOut = is_string($row['agent_output_json'] ?? null)
                ? (json_decode($row['agent_output_json'], true) ?: [])
                : [];
            $teamOut = is_string($row['team_corrected_output_json'] ?? null)
                ? (json_decode($row['team_corrected_output_json'], true) ?: [])
                : [];

            $diff = $this->computeStructuredDiff($agentOut, $teamOut);
            $distilled = $this->distillMistakeRule([
                'action' => (string) $row['action'],
                'taskType' => $taskType,
                'industryTag' => $industryTag,
                'primaryKeyword' => (string) ($row['primary_keyword'] ?? ''),
                'reasonCode' => (string) ($row['reason_code'] ?? ''),
                'reviewerNotes' => (string) ($row['reviewer_notes'] ?? ''),
                'diff' => $diff,
                'agentOutput' => $agentOut,
                'teamCorrected' => $teamOut,
            ]);

            $targetIndustry = ($distilled['scope'] === 'global') ? '*' : $industryTag;
            $approvalStatus = $targetIndustry === '*' ? 'pending_lead_review' : 'active';
            $embedInput = trim("{$taskType} {$targetIndustry} {$distilled['ruleTitle']} {$distilled['ruleText']}");
            $vec = $this->embeddings->embed($embedInput);
            $dims = count($vec);

            $dupRuleId = $this->findDuplicateRuleId($workspaceId, $taskType, $vec, $embedInput);
            if ($dupRuleId !== null) {
                $this->pdo->prepare(
                    'UPDATE agent_learned_rules
                     SET confidence_weight = CASE WHEN confidence_weight + 0.250 > 5.000 THEN 5.000 ELSE confidence_weight + 0.250 END,
                         last_reinforced_at = :now
                     WHERE id = :id AND workspace_id = :workspace_id'
                )->execute([
                    'now' => $now,
                    'id' => $dupRuleId,
                    'workspace_id' => $workspaceId,
                ]);
                $dedupBoosts++;
            } else {
                $ruleId = Uuid::v4();
                $blob = $dims > 0 ? $this->embeddings->packVector($vec) : null;
                $ins = $this->pdo->prepare(
                    'INSERT INTO agent_learned_rules (
                        id, workspace_id, source_episode_id, task_type, industry_tag,
                        rule_title, rule_text, bad_snippet, good_snippet, embedding_blob,
                        embedding_dims, confidence_weight, win_count, loss_count,
                        approval_status, last_reinforced_at, created_at
                    ) VALUES (
                        :id, :workspace_id, :source_episode_id, :task_type, :industry_tag,
                        :rule_title, :rule_text, :bad_snippet, :good_snippet, :embedding_blob,
                        :embedding_dims, 1.000, 0, 0,
                        :approval_status, :last_reinforced_at, :created_at
                    )'
                );
                $ins->bindValue('id', $ruleId, PDO::PARAM_STR);
                $ins->bindValue('workspace_id', $workspaceId, PDO::PARAM_STR);
                $ins->bindValue('source_episode_id', $episodeId, PDO::PARAM_STR);
                $ins->bindValue('task_type', $taskType, PDO::PARAM_STR);
                $ins->bindValue('industry_tag', substr($targetIndustry, 0, 64), PDO::PARAM_STR);
                $ins->bindValue('rule_title', substr($distilled['ruleTitle'], 0, 180), PDO::PARAM_STR);
                $ins->bindValue('rule_text', $distilled['ruleText'], PDO::PARAM_STR);
                $ins->bindValue('bad_snippet', $distilled['badSnippet'], $distilled['badSnippet'] !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
                $ins->bindValue('good_snippet', $distilled['goodSnippet'], $distilled['goodSnippet'] !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
                $ins->bindValue('embedding_blob', $blob, $blob !== null ? PDO::PARAM_LOB : PDO::PARAM_NULL);
                $ins->bindValue('embedding_dims', $dims, PDO::PARAM_INT);
                $ins->bindValue('approval_status', $approvalStatus, PDO::PARAM_STR);
                $ins->bindValue('last_reinforced_at', $now, PDO::PARAM_STR);
                $ins->bindValue('created_at', $now, PDO::PARAM_STR);
                $ins->execute();

                $created++;
                if ($approvalStatus === 'pending_lead_review') {
                    $pendingLead++;
                }
            }

            $this->pdo->prepare(
                'UPDATE team_feedback_ledger
                 SET diff_summary_json = :diff, distilled_at = :distilled_at
                 WHERE id = :id AND workspace_id = :workspace_id'
            )->execute([
                'diff' => json_encode($diff, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
                'distilled_at' => $now,
                'id' => $ledgerId,
                'workspace_id' => $workspaceId,
            ]);
            $processed++;
        }

        return [
            'processed' => $processed,
            'createdRules' => $created,
            'deduplicatedBoosts' => $dedupBoosts,
            'pendingLeadReview' => $pendingLead,
        ];
    }

    /**
     * Computes exact field-by-field diff between agent draft and human team edit.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<array{field: string, before: mixed, after: mixed}>
     */
    public function computeStructuredDiff(array $before, array $after): array
    {
        if ($after === []) {
            return [];
        }
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        $diffs = [];
        foreach ($keys as $k) {
            $b = $before[$k] ?? null;
            $a = $after[$k] ?? null;
            if (json_encode($b) !== json_encode($a)) {
                $diffs[] = [
                    'field' => (string) $k,
                    'before' => $b,
                    'after' => $a,
                ];
            }
        }
        return $diffs;
    }

    /**
     * @param list<float> $candidateVec
     */
    private function findDuplicateRuleId(string $workspaceId, string $taskType, array $candidateVec, string $candidateText): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, rule_title, rule_text, embedding_blob, embedding_dims
             FROM agent_learned_rules
             WHERE workspace_id = :workspace_id
               AND task_type = :task_type
               AND approval_status <> 'archived'"
        );
        $stmt->execute([
            'workspace_id' => $workspaceId,
            'task_type' => $taskType,
        ]);

        $candDims = count($candidateVec);
        $bestId = null;
        $bestSim = 0.0;

        foreach ($stmt->fetchAll() as $row) {
            $sim = 0.0;
            $blob = $row['embedding_blob'] ?? null;
            $dims = (int) ($row['embedding_dims'] ?? 0);
            if ($candDims > 0 && is_string($blob) && $blob !== '' && $dims === $candDims) {
                $existingVec = $this->embeddings->unpackVector($blob);
                $sim = $this->embeddings->cosineSimilarity($candidateVec, $existingVec);
            } else {
                // Exact normalized rule string fallback if vectors unconfigured
                $normCand = strtolower(trim((string) preg_replace('/\s+/', ' ', $candidateText)));
                $normExist = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $row['rule_title'] . ' ' . (string) $row['rule_text'])));
                similar_text($normCand, $normExist, $pct);
                $sim = $pct / 100.0;
            }

            if ($sim >= self::DEDUP_COSINE_THRESHOLD && $sim > $bestSim) {
                $bestSim = $sim;
                $bestId = (string) $row['id'];
            }
        }

        return $bestId;
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array{ruleTitle: string, ruleText: string, scope: string, badSnippet: ?string, goodSnippet: ?string}
     */
    private function distillMistakeRule(array $ctx): array
    {
        if ($this->distillerTransport !== null) {
            $res = ($this->distillerTransport)($ctx);
            if (is_array($res) && !empty($res['ruleTitle']) && !empty($res['ruleText'])) {
                return [
                    'ruleTitle' => (string) $res['ruleTitle'],
                    'ruleText' => (string) $res['ruleText'],
                    'scope' => (($res['scope'] ?? 'industry') === 'global') ? 'global' : 'industry',
                    'badSnippet' => isset($res['badSnippet']) ? (string) $res['badSnippet'] : null,
                    'goodSnippet' => isset($res['goodSnippet']) ? (string) $res['goodSnippet'] : null,
                ];
            }
        }

        if (trim($this->apiKey) !== '') {
            try {
                return $this->callMetaDistillerLlm($ctx);
            } catch (\Throwable $e) {
                $this->logger?->warning('Meta-distiller LLM fallback to deterministic diff rule', ['error' => $e->getMessage()]);
            }
        }

        // Deterministic rule synthesis from exact reviewer feedback & structured diff
        $reason = trim((string) ($ctx['reasonCode'] ?: $ctx['action']));
        $notes = trim((string) ($ctx['reviewerNotes'] ?? ''));
        $diffs = is_array($ctx['diff'] ?? null) ? $ctx['diff'] : [];
        $changedFields = array_map(static fn (array $d): string => (string) $d['field'], $diffs);
        $fieldSummary = $changedFields !== [] ? implode(', ', $changedFields) : 'recommendation';

        $badSnippet = $diffs !== [] ? json_encode($diffs[0]['before'] ?? null, JSON_UNESCAPED_SLASHES) : null;
        $goodSnippet = $diffs !== [] ? json_encode($diffs[0]['after'] ?? null, JSON_UNESCAPED_SLASHES) : null;

        return [
            'ruleTitle' => substr("Avoid {$reason} on {$fieldSummary}", 0, 180),
            'ruleText' => $notes !== ''
                ? "Team correction ({$reason}) on {$fieldSummary}: {$notes}"
                : "Enforce human team correction on {$fieldSummary} for {$ctx['taskType']} ({$reason}).",
            'scope' => 'industry',
            'badSnippet' => is_string($badSnippet) ? $badSnippet : null,
            'goodSnippet' => is_string($goodSnippet) ? $goodSnippet : null,
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array{ruleTitle: string, ruleText: string, scope: string, badSnippet: ?string, goodSnippet: ?string}
     */
    private function callMetaDistillerLlm(array $ctx): array
    {
        $payloadJson = json_encode($ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $prompt = <<<PROMPT
Analyze this human SEO team correction/rejection diff and extract ONE reusable mistake-prevention rule.
Feedback context:
{$payloadJson}

Return strict JSON:
{
  "ruleTitle": "Short imperative rule name (<=120 chars)",
  "ruleText": "Clear generalizable rule explaining what to do / avoid",
  "scope": "industry or global",
  "badSnippet": "Example of flawed text/JSON",
  "goodSnippet": "Example of corrected text/JSON"
}
PROMPT;

        if (strtolower(trim($this->provider)) === 'openai') {
            $url = 'https://api.openai.com/v1/chat/completions';
            $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $this->apiKey];
            $body = [
                'model' => $this->model,
                'temperature' => 0.1,
                'response_format' => ['type' => 'json_object'],
                'messages' => [['role' => 'user', 'content' => $prompt]],
            ];
            $decoded = $this->postJson($url, $headers, $body);
            $rawText = (string) ($decoded['choices'][0]['message']['content'] ?? '{}');
        } else {
            $url = sprintf(
                'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
                rawurlencode($this->model),
                rawurlencode($this->apiKey)
            );
            $decoded = $this->postJson($url, ['Content-Type: application/json'], [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => ['temperature' => 0.1, 'responseMimeType' => 'application/json'],
            ]);
            $rawText = (string) ($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '{}');
        }

        $parsed = json_decode(trim($rawText), true);
        if (!is_array($parsed) || empty($parsed['ruleTitle']) || empty($parsed['ruleText'])) {
            throw new HttpException(502, 'distiller_invalid_json', 'Meta-distiller returned malformed JSON.');
        }

        return [
            'ruleTitle' => (string) $parsed['ruleTitle'],
            'ruleText' => (string) $parsed['ruleText'],
            'scope' => (($parsed['scope'] ?? 'industry') === 'global') ? 'global' : 'industry',
            'badSnippet' => isset($parsed['badSnippet']) ? (string) $parsed['badSnippet'] : null,
            'goodSnippet' => isset($parsed['goodSnippet']) ? (string) $parsed['goodSnippet'] : null,
        ];
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $headers, array $payload): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for Meta-Distiller.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        \App\Core\Tls::apply($ch);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || $status >= 400) {
            throw new RuntimeException("Meta-distiller HTTP {$status}");
        }
        return $decoded;
    }
}
