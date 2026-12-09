<?php

declare(strict_types=1);

namespace App\LearningAgent;

use PDO;

final class RuleRetriever
{
    public const MIN_CONFIDENCE_WEIGHT = 0.500;
    public const MIN_GOLDEN_REWARD = 7.00;

    public function __construct(
        private readonly PDO $pdo,
        private readonly EmbeddingClient $embeddings,
    ) {
    }

    /**
     * Retrieves the Top 5 mistake-prevention rules ranked by:
     *   cosineSimilarity * log(1 + confidence_weight)
     * plus the Top 2 highest-reward (reward_score >= 7.0) golden episodes for prompt injection.
     * Enforces embedding dimension validation with Jaccard lexical fallback.
     *
     * @return array{
     *   rules: list<array<string, mixed>>,
     *   goldenEpisodes: list<array<string, mixed>>
     * }
     */
    public function retrieveContext(
        string $workspaceId,
        string $taskType,
        string $industryTag,
        string $queryText,
        int $ruleLimit = 5,
        int $goldenLimit = 2
    ): array {
        $industry = trim($industryTag) !== '' ? strtolower(trim($industryTag)) : 'general';
        $queryVec = $this->embeddings->embed($queryText);
        $queryDims = count($queryVec);

        $stmt = $this->pdo->prepare(
            "SELECT id, source_episode_id, task_type, industry_tag, rule_title, rule_text,
                    bad_snippet, good_snippet, embedding_blob, embedding_dims,
                    confidence_weight, win_count, loss_count, approval_status
             FROM agent_learned_rules
             WHERE workspace_id = :workspace_id
               AND approval_status = 'active'
               AND task_type = :task_type
               AND industry_tag IN (:industry_tag, '*')
               AND confidence_weight >= :min_conf"
        );
        $stmt->execute([
            'workspace_id' => $workspaceId,
            'task_type' => $taskType,
            'industry_tag' => $industry,
            'min_conf' => self::MIN_CONFIDENCE_WEIGHT,
        ]);
        $rows = $stmt->fetchAll();

        $scoredRules = [];
        foreach ($rows as $row) {
            $confidence = (float) ($row['confidence_weight'] ?? 0.0);
            $blob = $row['embedding_blob'] ?? null;
            $dims = (int) ($row['embedding_dims'] ?? 0);

            $similarity = 0.0;
            $matchMode = 'lexical_fallback';
            if ($queryDims > 0 && is_string($blob) && $blob !== '' && $dims === $queryDims) {
                $ruleVec = $this->embeddings->unpackVector($blob);
                if (count($ruleVec) === $queryDims) {
                    $similarity = max(0.0, $this->embeddings->cosineSimilarity($queryVec, $ruleVec));
                    $matchMode = 'vector_cosine';
                }
            }

            if ($matchMode === 'lexical_fallback') {
                $ruleText = (string) ($row['rule_title'] ?? '') . ' ' . (string) ($row['rule_text'] ?? '');
                $similarity = $this->lexicalSimilarity($queryText, $ruleText);
            }

            $rankScore = round($similarity * log(1.0 + max(0.0, $confidence)), 6);
            $scoredRules[] = [
                'id' => (string) $row['id'],
                'sourceEpisodeId' => $row['source_episode_id'] !== null ? (string) $row['source_episode_id'] : null,
                'taskType' => (string) $row['task_type'],
                'industryTag' => (string) $row['industry_tag'],
                'ruleTitle' => (string) $row['rule_title'],
                'ruleText' => (string) $row['rule_text'],
                'badSnippet' => $row['bad_snippet'] !== null ? (string) $row['bad_snippet'] : null,
                'goodSnippet' => $row['good_snippet'] !== null ? (string) $row['good_snippet'] : null,
                'confidenceWeight' => round($confidence, 3),
                'winCount' => (int) ($row['win_count'] ?? 0),
                'lossCount' => (int) ($row['loss_count'] ?? 0),
                'similarity' => $similarity,
                'rankScore' => $rankScore,
                'matchMode' => $matchMode,
            ];
        }

        usort($scoredRules, static function (array $a, array $b): int {
            $cmp = $b['rankScore'] <=> $a['rankScore'];
            if ($cmp !== 0) {
                return $cmp;
            }
            return $b['confidenceWeight'] <=> $a['confidenceWeight'];
        });
        $topRules = array_slice($scoredRules, 0, max(1, $ruleLimit));

        // Top 2 golden episodes (reward_score >= 7.0)
        $epStmt = $this->pdo->prepare(
            "SELECT id, task_type, industry_tag, primary_keyword, target_url, agent_output_json, reward_score, critic_score, created_at
             FROM agent_episodes
             WHERE workspace_id = :workspace_id
               AND task_type = :task_type
               AND reward_score >= :min_reward
             ORDER BY CASE WHEN industry_tag = :industry_tag THEN 0 ELSE 1 END ASC,
                      reward_score DESC,
                      created_at DESC
             LIMIT :limit"
        );
        $epStmt->bindValue('workspace_id', $workspaceId, \PDO::PARAM_STR);
        $epStmt->bindValue('task_type', $taskType, \PDO::PARAM_STR);
        $epStmt->bindValue('min_reward', self::MIN_GOLDEN_REWARD);
        $epStmt->bindValue('industry_tag', $industry, \PDO::PARAM_STR);
        $epStmt->bindValue('limit', max(1, $goldenLimit), \PDO::PARAM_INT);
        $epStmt->execute();

        $goldenEpisodes = [];
        foreach ($epStmt->fetchAll() as $ep) {
            $out = is_string($ep['agent_output_json'] ?? null) ? json_decode($ep['agent_output_json'], true) : [];
            $goldenEpisodes[] = [
                'id' => (string) $ep['id'],
                'taskType' => (string) $ep['task_type'],
                'industryTag' => (string) $ep['industry_tag'],
                'primaryKeyword' => (string) $ep['primary_keyword'],
                'targetUrl' => $ep['target_url'] !== null ? (string) $ep['target_url'] : null,
                'rewardScore' => round((float) $ep['reward_score'], 2),
                'criticScore' => (int) $ep['critic_score'],
                'output' => is_array($out) ? $out : [],
                'createdAt' => (string) $ep['created_at'],
            ];
        }

        return [
            'rules' => $topRules,
            'goldenEpisodes' => $goldenEpisodes,
        ];
    }

    private function lexicalSimilarity(string $a, string $b): float
    {
        $tokA = $this->tokens($a);
        $tokB = $this->tokens($b);
        if ($tokA === [] || $tokB === []) {
            return 0.0;
        }
        $inter = count(array_intersect($tokA, $tokB));
        $union = count(array_unique(array_merge($tokA, $tokB)));
        return $union > 0 ? round($inter / $union, 6) : 0.0;
    }

    /**
     * @return list<string>
     */
    private function tokens(string $text): array
    {
        $norm = strtolower(preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text) ?? '');
        $parts = preg_split('/\s+/u', trim($norm), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return [];
        }
        $out = [];
        foreach ($parts as $p) {
            if (strlen($p) >= 2) {
                $out[] = $p;
            }
        }
        return array_values(array_unique($out));
    }
}
