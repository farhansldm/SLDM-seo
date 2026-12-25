<?php

declare(strict_types=1);

namespace App\LearningAgent;

use App\Auth\WorkspaceContext;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Uuid;
use PDO;
use RuntimeException;

final class SeoAgent
{
    public const MAX_SELF_REPAIR_ATTEMPTS = 2;

    /** @var callable|null */
    private $llmTransport;

    public function __construct(
        private readonly PDO $pdo,
        private readonly RuleRetriever $retriever,
        private readonly PreFlightCritic $critic = new PreFlightCritic(),
        private readonly string $provider = 'gemini',
        private readonly string $apiKey = '',
        private readonly string $model = 'gemini-4-hydrogen',
        private readonly int $timeoutSeconds = 30,
        ?callable $llmTransport = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->llmTransport = $llmTransport;
    }

    /**
     * Generates a self-critiqued, rule-guided SEO deliverable with up to 2 automatic self-repair iterations
     * whenever PreFlightCritic score < 90. Persists episode to agent_episodes cleanly.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function generate(WorkspaceContext $context, array $input): array
    {
        $startedMicro = microtime(true);
        $projectId = (string) ($input['projectId'] ?? '');
        $taskType = (string) ($input['taskType'] ?? 'content_brief');
        $primaryKeyword = trim((string) ($input['primaryKeyword'] ?? ''));
        $targetUrl = isset($input['targetUrl']) && trim((string) $input['targetUrl']) !== ''
            ? trim((string) $input['targetUrl'])
            : null;
        $instructions = trim((string) ($input['instructions'] ?? ''));

        $projStmt = $this->pdo->prepare(
            'SELECT p.id, p.domain, p.name, p.industry_tag, p.seo_score, p.client_id
             FROM projects p
             WHERE p.id = :id AND p.workspace_id = :workspace_id
             LIMIT 1'
        );
        $projStmt->execute(['id' => $projectId, 'workspace_id' => $context->workspaceId]);
        $project = $projStmt->fetch();
        if (!is_array($project)) {
            throw new HttpException(404, 'project_not_found', 'Project not found in workspace.');
        }

        $internalNames = array_values(array_filter(array_unique([
            trim((string) ($project['name'] ?? '')),
            $this->fetchClientCompanyName($context->workspaceId, (string) ($project['client_id'] ?? '')),
        ]), static fn (string $v): bool => $v !== ''));

        $industryTag = (string) ($input['industryTag'] ?? $project['industry_tag'] ?? 'general');
        $serpContext = $this->assembleSerpContext(
            $context->workspaceId,
            $projectId,
            $primaryKeyword,
            $targetUrl,
            is_array($input['serpContext'] ?? null) ? $input['serpContext'] : [],
            (string) ($project['domain'] ?? ''),
            $internalNames
        );

        // Retrieve Top 5 active rules & Top 2 high-reward golden episodes
        $queryText = trim("{$taskType} {$industryTag} {$primaryKeyword} {$instructions}");
        $retrieved = $this->retriever->retrieveContext(
            $context->workspaceId,
            $taskType,
            $industryTag,
            $queryText,
            5,
            2
        );

        $ruleIds = array_map(static fn (array $r): string => (string) $r['id'], $retrieved['rules']);
        $prompt = $this->buildInitialPrompt(
            $project,
            $taskType,
            $primaryKeyword,
            $targetUrl,
            $instructions,
            $serpContext,
            $retrieved['rules'],
            $retrieved['goldenEpisodes']
        );
        $promptHash = hash('sha256', $prompt);

        $draft = $this->invokeLlmJson($prompt, 0, []);
        $criticReport = $this->critic->validate($serpContext, $draft);
        $repairAttempts = 0;

        while (($criticReport['score'] < PreFlightCritic::MIN_PASS_SCORE || !$criticReport['passed'])
            && $repairAttempts < self::MAX_SELF_REPAIR_ATTEMPTS
        ) {
            $repairAttempts++;
            $repairPrompt = $this->buildRepairPrompt($prompt, $draft, $criticReport['failures'], $repairAttempts);
            $draft = $this->invokeLlmJson($repairPrompt, $repairAttempts, $criticReport['failures']);
            $criticReport = $this->critic->validate($serpContext, $draft);
        }

        $episodeId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $durationMs = (int) round((microtime(true) - $startedMicro) * 1000);

        $ins = $this->pdo->prepare(
            'INSERT INTO agent_episodes (
                id, workspace_id, project_id, user_id, task_type, target_url, primary_keyword,
                industry_tag, serp_context_json, retrieved_rule_ids_json, prompt_hash,
                agent_output_json, critic_score, critic_passed, critic_report_json,
                repair_attempts, team_status, model_used, duration_ms, created_at
            ) VALUES (
                :id, :workspace_id, :project_id, :user_id, :task_type, :target_url, :primary_keyword,
                :industry_tag, :serp_context_json, :retrieved_rule_ids_json, :prompt_hash,
                :agent_output_json, :critic_score, :critic_passed, :critic_report_json,
                :repair_attempts, :team_status, :model_used, :duration_ms, :created_at
            )'
        );
        $ins->execute([
            'id' => $episodeId,
            'workspace_id' => $context->workspaceId,
            'project_id' => $projectId,
            'user_id' => $context->userId,
            'task_type' => $taskType,
            'target_url' => $targetUrl !== null ? substr($targetUrl, 0, 2048) : null,
            'primary_keyword' => substr($primaryKeyword, 0, 255),
            'industry_tag' => substr($industryTag, 0, 64),
            'serp_context_json' => json_encode($serpContext, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            'retrieved_rule_ids_json' => json_encode($ruleIds, JSON_UNESCAPED_SLASHES) ?: '[]',
            'prompt_hash' => $promptHash,
            'agent_output_json' => json_encode($draft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            'critic_score' => (int) $criticReport['score'],
            'critic_passed' => $criticReport['passed'] ? 1 : 0,
            'critic_report_json' => json_encode($criticReport, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            'repair_attempts' => $repairAttempts,
            'team_status' => 'pending_review',
            'model_used' => $this->model,
            'duration_ms' => $durationMs,
            'created_at' => $now,
        ]);

        return [
            'id' => $episodeId,
            'workspaceId' => $context->workspaceId,
            'projectId' => $projectId,
            'taskType' => $taskType,
            'targetUrl' => $targetUrl,
            'primaryKeyword' => $primaryKeyword,
            'industryTag' => $industryTag,
            'retrievedRuleIds' => $ruleIds,
            'output' => $draft,
            'criticScore' => (int) $criticReport['score'],
            'criticPassed' => (bool) $criticReport['passed'],
            'criticReport' => $criticReport,
            'repairAttempts' => $repairAttempts,
            'teamStatus' => 'pending_review',
            'modelUsed' => $this->model,
            'durationMs' => $durationMs,
            'createdAt' => $now,
        ];
    }

    private function fetchClientCompanyName(string $workspaceId, string $clientId): string
    {
        if ($clientId === '') {
            return '';
        }
        try {
            $stmt = $this->pdo->prepare(
                'SELECT company_name FROM clients WHERE id = :id AND workspace_id = :workspace_id LIMIT 1'
            );
            $stmt->execute(['id' => $clientId, 'workspace_id' => $workspaceId]);
            $row = $stmt->fetch();
            return is_array($row) ? trim((string) ($row['company_name'] ?? '')) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Merges supplied $serpContext with workspace DB truth (keyword_metrics_cache + crawled_pages).
     *
     * @param array<string, mixed> $suppliedContext
     * @param list<string> $internalNames
     * @return array<string, mixed>
     */
    private function assembleSerpContext(
        string $workspaceId,
        string $projectId,
        string $primaryKeyword,
        ?string $targetUrl,
        array $suppliedContext,
        string $projectDomain = '',
        array $internalNames = []
    ): array {
        $ctx = $suppliedContext;
        $ctx['primaryKeyword'] = $primaryKeyword;
        if ($targetUrl !== null && trim($targetUrl) !== '' && empty($ctx['targetUrl'])) {
            $ctx['targetUrl'] = trim($targetUrl);
        }
        if ($projectDomain !== '' && empty($ctx['publicDomain'])) {
            $ctx['publicDomain'] = $projectDomain;
        }
        if ($internalNames !== []) {
            $existingInternal = is_array($ctx['internalNames'] ?? null) ? $ctx['internalNames'] : [];
            $ctx['internalNames'] = array_values(array_unique(array_merge($existingInternal, $internalNames)));
        }

        // Hydrate keywordMetrics from keyword_metrics_cache if missing
        if (empty($ctx['keywordMetrics']) && $primaryKeyword !== '') {
            $normKw = strtolower(trim((string) preg_replace('/\s+/', ' ', $primaryKeyword)));
            $kwStmt = $this->pdo->prepare(
                'SELECT search_volume, cpc, kd_score, intent_label
                 FROM keyword_metrics_cache
                 WHERE keyword_normalized = :kw
                 ORDER BY fetched_at DESC
                 LIMIT 1'
            );
            $kwStmt->execute(['kw' => $normKw]);
            $kwRow = $kwStmt->fetch();
            if (is_array($kwRow)) {
                $ctx['keywordMetrics'] = [
                    'searchVolume' => (int) $kwRow['search_volume'],
                    'cpc' => (float) $kwRow['cpc'],
                    'kdScore' => (int) $kwRow['kd_score'],
                    'intent' => (string) $kwRow['intent_label'],
                ];
            }
        }

        // Hydrate targetDom from latest crawled_pages snapshot if missing & targetUrl provided
        if (empty($ctx['targetDom']) && $targetUrl !== null) {
            $domStmt = $this->pdo->prepare(
                'SELECT status_code, title, title_pixel_width, meta_description, meta_pixel_width,
                        h1, canonical_url, canonical_status, is_client_rendered, word_count, schema_types_json
                 FROM crawled_pages
                 WHERE workspace_id = :workspace_id AND project_id = :project_id AND url_hash = :url_hash
                 ORDER BY crawled_at DESC
                 LIMIT 1'
            );
            $domStmt->execute([
                'workspace_id' => $workspaceId,
                'project_id' => $projectId,
                'url_hash' => hash('sha256', strtolower($targetUrl)),
            ]);
            $domRow = $domStmt->fetch();
            if (is_array($domRow)) {
                $schemas = is_string($domRow['schema_types_json'] ?? null)
                    ? json_decode($domRow['schema_types_json'], true)
                    : [];
                $ctx['targetDom'] = [
                    'statusCode' => (int) $domRow['status_code'],
                    'title' => $domRow['title'],
                    'metaDescription' => $domRow['meta_description'],
                    'h1' => $domRow['h1'],
                    'canonicalUrl' => $domRow['canonical_url'],
                    'canonicalStatus' => (string) $domRow['canonical_status'],
                    'isClientRendered' => (int) ($domRow['is_client_rendered'] ?? 0) === 1,
                    'wordCount' => (int) $domRow['word_count'],
                    'schemaTypes' => is_array($schemas) ? $schemas : [],
                ];
            }
        }

        return $ctx;
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, mixed> $serpContext
     * @param list<array<string, mixed>> $rules
     * @param list<array<string, mixed>> $goldenEpisodes
     */
    private function buildInitialPrompt(
        array $project,
        string $taskType,
        string $primaryKeyword,
        ?string $targetUrl,
        string $instructions,
        array $serpContext,
        array $rules,
        array $goldenEpisodes
    ): string {
        $contextJson = json_encode($serpContext, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $rulesText = '';
        foreach ($rules as $idx => $r) {
            $rulesText .= sprintf(
                "%d. [%s] %s — %s\n",
                $idx + 1,
                (string) $r['industryTag'],
                (string) $r['ruleTitle'],
                (string) $r['ruleText']
            );
        }
        $goldenText = $goldenEpisodes !== []
            ? json_encode(array_map(static fn (array $g): array => $g['output'], $goldenEpisodes), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '[]';

        return <<<PROMPT
You are LemonBoard SEO Expert Agent generating strict JSON for a {$taskType} deliverable.
Public site: {$project['domain']} | Industry: {$project['industry_tag']}
Primary Keyword: {$primaryKeyword}
Target URL: {$targetUrl}
The public brand is the domain only. Do not put the internal project name or client name in title, metaDescription, h1, bodyCopy, or jsonLd.
metaDescription must be a complete sentence between 430 and 920 pixels of Arial 14px.
jsonLd must include @context https://schema.org, a type, and a description that is the same sentence as metaDescription.
Every URL written in the draft must be exactly the Target URL.
Team Instructions: {$instructions}

VERIFIED GROUND TRUTH SERP & DOM CONTEXT (NEVER contradict or fabricate numbers):
{$contextJson}

ACTIVE LEARNED MISTAKE-PREVENTION RULES:
{$rulesText}

GOLDEN HIGH-REWARD REFERENCE EXAMPLES:
{$goldenText}

Return STRICT JSON matching this schema:
{
  "title": "SEO title (280-580px Arial 20px including keyword stem)",
  "metaDescription": "Meta description (430-920px Arial 14px)",
  "proposedFormat": "dominantPageFormat matching SERP gap",
  "h1": "Primary H1",
  "outline": ["H2 headings"],
  "bodyCopy": "Comprehensive copy covering >=80% must_cover_entities cleanly with <=2.5% keyword density",
  "citedMetrics": {"searchVolume": 0, "kdScore": 0},
  "domClaims": [],
  "jsonLd": {"@context": "https://schema.org", "@type": "Article"},
  "recommendations": ["Concrete technical/content recommendations"]
}
PROMPT;
    }

    /**
     * @param array<string, mixed> $previousDraft
     * @param list<array<string, string>> $failures
     */
    private function buildRepairPrompt(string $basePrompt, array $previousDraft, array $failures, int $attempt): string
    {
        $errorLines = [];
        foreach ($failures as $idx => $f) {
            $errorLines[] = sprintf('%d. [%s/%s] %s', $idx + 1, $f['gate'], $f['code'], $f['message']);
        }
        $draftJson = json_encode($previousDraft, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $errorsStr = implode("\n", $errorLines);

        return <<<REPAIR
{$basePrompt}

SELF-REPAIR ATTEMPT #{$attempt}: Your previous draft failed deterministic Pre-Flight Critic gates:
{$errorsStr}

PREVIOUS DRAFT JSON:
{$draftJson}

Fix EVERY failed assertion precisely and return ONLY valid JSON.
REPAIR;
    }

    /**
     * @param list<array<string, string>> $lastFailures
     * @return array<string, mixed>
     */
    private function invokeLlmJson(string $prompt, int $attempt, array $lastFailures): array
    {
        if ($this->llmTransport !== null) {
            $result = ($this->llmTransport)($prompt, $attempt, $lastFailures);
            if (!is_array($result)) {
                throw new RuntimeException('Injected LLM transport must return decoded draft array.');
            }
            return $result;
        }

        if (trim($this->apiKey) === '') {
            throw new HttpException(
                503,
                'llm_not_configured',
                'LLM API key is not configured in app_core/config/env.php (llm.api_key).'
            );
        }

        if (strtolower(trim($this->provider)) === 'openai') {
            return $this->callOpenAiJson($prompt);
        }
        return $this->callGeminiJson($prompt);
    }

    /**
     * @return array<string, mixed>
     */
    private function callGeminiJson(string $prompt): array
    {
        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            rawurlencode($this->model),
            rawurlencode($this->apiKey)
        );
        $payload = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'temperature' => 0.2,
                'responseMimeType' => 'application/json',
            ],
        ];
        $decoded = $this->postLlm($url, ['Content-Type: application/json'], $payload);
        $text = (string) ($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
        return $this->parseStrictJsonDraft($text);
    }

    /**
     * @return array<string, mixed>
     */
    private function callOpenAiJson(string $prompt): array
    {
        $url = 'https://api.openai.com/v1/chat/completions';
        $payload = [
            'model' => $this->model,
            'temperature' => 0.2,
            'response_format' => ['type' => 'json_object'],
            'messages' => [
                ['role' => 'system', 'content' => 'Return strict valid JSON only.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];
        $decoded = $this->postLlm($url, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ], $payload);
        $text = (string) ($decoded['choices'][0]['message']['content'] ?? '');
        return $this->parseStrictJsonDraft($text);
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postLlm(string $url, array $headers, array $payload): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for LLM request.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => max(10, $this->timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        \App\Core\Tls::apply($ch);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            $this->logger?->error('LLM network error', ['error' => $err]);
            throw new HttpException(502, 'llm_network_error', 'LLM API call failed.');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || $status >= 400) {
            $msg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? "HTTP {$status}") : "HTTP {$status}";
            throw new HttpException(502, 'llm_api_error', "LLM API error: {$msg}");
        }
        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseStrictJsonDraft(string $text): array
    {
        $clean = trim($text);
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/mi', '', $clean) ?? $clean;
        $clean = trim($clean);
        $parsed = json_decode($clean, true);
        if (!is_array($parsed)) {
            // Gracefully extract outermost JSON object if the LLM wrapped JSON in prose
            $first = strpos($clean, '{');
            $last = strrpos($clean, '}');
            if ($first !== false && $last !== false && $last > $first) {
                $parsed = json_decode(substr($clean, $first, $last - $first + 1), true);
            }
        }
        if (!is_array($parsed)) {
            throw new HttpException(502, 'llm_invalid_json', 'LLM did not return a valid JSON object draft.');
        }
        return $parsed;
    }
}
