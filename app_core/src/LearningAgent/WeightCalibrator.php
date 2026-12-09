<?php

declare(strict_types=1);

namespace App\LearningAgent;

use App\Core\Uuid;
use PDO;

final class WeightCalibrator
{
    public const SMOOTHING_OLD = 0.70;
    public const SMOOTHING_EMPIRICAL = 0.30;
    public const RULE_PROMOTE_REWARD = 3.0;
    public const RULE_PENALIZE_REWARD = -3.0;
    public const RULE_ARCHIVE_FLOOR = 0.400;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?EmbeddingClient $embeddings = null,
    ) {
    }

    /**
     * Evaluates applied_live agent episodes at Day 14 and Day 28 using baseline-adjusted GSC deltas.
     * Reinforces winning rules (+0.15) or penalizes losing rules (-0.30, archiving <0.40 + regression counter-rule).
     *
     * @return array{evaluated14d: int, evaluated28d: int, rulesPromoted: int, rulesPenalized: int, regressionRulesCreated: int}
     */
    public function evaluateAppliedOutcomes(?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $nowStr = gmdate('Y-m-d H:i:s', $now);

        $stmt = $this->pdo->query(
            "SELECT id, workspace_id, project_id, task_type, industry_tag, target_url,
                    primary_keyword, retrieved_rule_ids_json, applied_at,
                    baseline_clicks, baseline_impressions, baseline_ctr, baseline_position,
                    outcome_14d_evaluated_at, outcome_28d_evaluated_at
             FROM agent_episodes
             WHERE team_status = 'applied_live'
               AND applied_at IS NOT NULL
               AND (outcome_14d_evaluated_at IS NULL OR outcome_28d_evaluated_at IS NULL)"
        );

        $eval14 = 0;
        $eval28 = 0;
        $promoted = 0;
        $penalized = 0;
        $regressions = 0;

        foreach ($stmt->fetchAll() as $ep) {
            $appliedTs = strtotime((string) $ep['applied_at']);
            if ($appliedTs === false) {
                continue;
            }
            $daysSince = ($now - $appliedTs) / 86400.0;
            $need14 = $ep['outcome_14d_evaluated_at'] === null && $daysSince >= 14.0;
            $need28 = $ep['outcome_28d_evaluated_at'] === null && $daysSince >= 28.0;
            if (!$need14 && !$need28) {
                continue;
            }

            $windowDays = $need28 ? 28 : 14;
            $reward = $this->computeBaselineAdjustedReward($ep, $appliedTs, $now, $windowDays);

            $sets = ['reward_score = :reward'];
            $params = [
                'reward' => $reward,
                'id' => (string) $ep['id'],
                'workspace_id' => (string) $ep['workspace_id'],
            ];
            if ($need14) {
                $sets[] = 'outcome_14d_evaluated_at = :eval14';
                $params['eval14'] = $nowStr;
                $eval14++;
            }
            if ($need28) {
                $sets[] = 'outcome_28d_evaluated_at = :eval28';
                $params['eval28'] = $nowStr;
                $eval28++;
            }

            $this->pdo->prepare(
                'UPDATE agent_episodes SET ' . implode(', ', $sets) . ' WHERE id = :id AND workspace_id = :workspace_id'
            )->execute($params);

            $ruleIds = is_string($ep['retrieved_rule_ids_json'] ?? null)
                ? json_decode($ep['retrieved_rule_ids_json'], true)
                : [];
            if (!is_array($ruleIds) || $ruleIds === []) {
                continue;
            }

            if ($reward >= self::RULE_PROMOTE_REWARD) {
                foreach ($ruleIds as $rId) {
                    $upd = $this->pdo->prepare(
                        'UPDATE agent_learned_rules
                         SET confidence_weight = CASE WHEN confidence_weight + 0.150 > 5.000 THEN 5.000 ELSE confidence_weight + 0.150 END,
                             win_count = win_count + 1,
                             last_reinforced_at = :now
                         WHERE id = :id AND workspace_id = :workspace_id'
                    );
                    $upd->execute([
                        'now' => $nowStr,
                        'id' => (string) $rId,
                        'workspace_id' => (string) $ep['workspace_id'],
                    ]);
                    $promoted += $upd->rowCount();
                }
            } elseif ($reward <= self::RULE_PENALIZE_REWARD) {
                foreach ($ruleIds as $rId) {
                    $ruleStmt = $this->pdo->prepare(
                        'SELECT id, rule_title, confidence_weight FROM agent_learned_rules WHERE id = :id AND workspace_id = :workspace_id LIMIT 1'
                    );
                    $ruleStmt->execute([
                        'id' => (string) $rId,
                        'workspace_id' => (string) $ep['workspace_id'],
                    ]);
                    $ruleRow = $ruleStmt->fetch();
                    if (!is_array($ruleRow)) {
                        continue;
                    }

                    $newWeight = round(max(0.0, (float) $ruleRow['confidence_weight'] - 0.300), 3);
                    $shouldArchive = $newWeight < self::RULE_ARCHIVE_FLOOR;
                    $nextStatus = $shouldArchive ? 'archived' : 'active';

                    $this->pdo->prepare(
                        'UPDATE agent_learned_rules
                         SET confidence_weight = :w,
                             loss_count = loss_count + 1,
                             approval_status = :status,
                             last_reinforced_at = :now
                         WHERE id = :id AND workspace_id = :workspace_id'
                    )->execute([
                        'w' => $newWeight,
                        'status' => $nextStatus,
                        'now' => $nowStr,
                        'id' => (string) $rId,
                        'workspace_id' => (string) $ep['workspace_id'],
                    ]);
                    $penalized++;

                    if ($shouldArchive) {
                        $this->insertRegressionCounterRule($ep, (string) $ruleRow['rule_title'], $reward, $nowStr);
                        $regressions++;
                    }
                }
            }
        }

        return [
            'evaluated14d' => $eval14,
            'evaluated28d' => $eval28,
            'rulesPromoted' => $promoted,
            'rulesPenalized' => $penalized,
            'regressionRulesCreated' => $regressions,
        ];
    }

    /**
     * Computes exact Spearman Rank Correlation rho in [-1.0, +1.0] across two paired series,
     * handling ties with average fractional ranks cleanly.
     *
     * @param list<float|int> $x
     * @param list<float|int> $y
     */
    public function computeSpearmanRho(array $x, array $y): float
    {
        $n = count($x);
        if ($n < 2 || $n !== count($y)) {
            return 0.0;
        }

        $rx = $this->assignAverageRanks($x);
        $ry = $this->assignAverageRanks($y);

        $meanX = array_sum($rx) / $n;
        $meanY = array_sum($ry) / $n;

        $num = 0.0;
        $denX = 0.0;
        $denY = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $rx[$i] - $meanX;
            $dy = $ry[$i] - $meanY;
            $num += $dx * $dy;
            $denX += $dx * $dx;
            $denY += $dy * $dy;
        }

        $denom = sqrt($denX * $denY);
        if ($denom <= 1e-12) {
            return 0.0;
        }

        return round(max(-1.0, min(1.0, $num / $denom)), 4);
    }

    /**
     * Recalculates Spearman rho across Top-30 SERP entries and smooth-updates seo_scoring_weights:
     *   new_weight = 0.7 * old_weight + 0.3 * empirical_weight
     *
     * @param list<array<string, mixed>> $serpObservations Optional Top-30 sample; reads cached SERP snapshots if empty
     * @return array<string, mixed>
     */
    public function calibrateIndustryWeights(string $workspaceId, string $industryTag, array $serpObservations = []): array
    {
        $industry = trim($industryTag) !== '' ? strtolower(trim($industryTag)) : 'general';
        $samples = $serpObservations !== [] ? $serpObservations : $this->loadCachedSerpSamples($workspaceId, $industry);
        $samples = array_slice($samples, 0, 30);

        $existing = $this->fetchCurrentWeights($workspaceId, $industry);
        if (count($samples) < 3) {
            return $existing + ['updated' => false, 'reason' => 'Insufficient SERP observations (<3).'];
        }

        $rankPerformance = [];
        $featRef = [];
        $featRank = [];
        $featTitle = [];
        $featHome = [];
        $featLen = [];
        $featEntity = [];
        $featSchema = [];

        foreach ($samples as $row) {
            $rank = max(1, min(30, (int) ($row['rank'] ?? 30)));
            $rankPerformance[] = 31 - $rank;
            $featRef[] = (float) ($row['referringDomains'] ?? $row['referring_domains'] ?? 0);
            $featRank[] = (float) ($row['domainRank'] ?? $row['domain_rank'] ?? 0);
            $featTitle[] = (float) ($row['exactTitleMatch'] ?? 0);
            $featHome[] = (float) ($row['isHomepage'] ?? 0);
            $featLen[] = (float) ($row['wordCount'] ?? 0);
            $featEntity[] = (float) ($row['entityCoverage'] ?? 0);
            $featSchema[] = (float) ($row['hasSchema'] ?? 0);
        }

        $rhoRef = $this->computeSpearmanRho($featRef, $rankPerformance);
        $rhoDomRank = $this->computeSpearmanRho($featRank, $rankPerformance);
        $rhoTitle = $this->computeSpearmanRho($featTitle, $rankPerformance);
        $rhoHome = $this->computeSpearmanRho($featHome, $rankPerformance);
        $rhoLen = $this->computeSpearmanRho($featLen, $rankPerformance);
        $rhoEntity = $this->computeSpearmanRho($featEntity, $rankPerformance);
        $rhoSchema = $this->computeSpearmanRho($featSchema, $rankPerformance);

        // Positive correlation floors keep normalized empirical proportions well-defined
        $kdRaw = [
            'ref' => max(0.05, $rhoRef),
            'rank' => max(0.05, $rhoDomRank),
            'title' => max(0.05, $rhoTitle),
            'home' => max(0.05, $rhoHome),
        ];
        $kdSum = array_sum($kdRaw);
        $empRef = $kdRaw['ref'] / $kdSum;
        $empRank = $kdRaw['rank'] / $kdSum;
        $empTitle = $kdRaw['title'] / $kdSum;
        $empHome = $kdRaw['home'] / $kdSum;

        // 0.7 * old + 0.3 * empirical
        $newRef = (self::SMOOTHING_OLD * (float) $existing['weightRefDomains']) + (self::SMOOTHING_EMPIRICAL * $empRef);
        $newRank = (self::SMOOTHING_OLD * (float) $existing['weightDomainRank']) + (self::SMOOTHING_EMPIRICAL * $empRank);
        $newTitle = (self::SMOOTHING_OLD * (float) $existing['weightExactTitle']) + (self::SMOOTHING_EMPIRICAL * $empTitle);
        $newHome = (self::SMOOTHING_OLD * (float) $existing['weightHomepage']) + (self::SMOOTHING_EMPIRICAL * $empHome);

        $blendSum = $newRef + $newRank + $newTitle + $newHome;
        $newRef = round($newRef / $blendSum, 4);
        $newRank = round($newRank / $blendSum, 4);
        $newTitle = round($newTitle / $blendSum, 4);
        $newHome = round(max(0.0, 1.0 - ($newRef + $newRank + $newTitle)), 4);

        $contentRaw = [
            'len' => max(0.05, $rhoLen),
            'ent' => max(0.05, $rhoEntity),
            'schema' => max(0.05, $rhoSchema),
        ];
        $contentSum = array_sum($contentRaw);
        $newLen = round((self::SMOOTHING_OLD * (float) $existing['weightContentLength']) + (self::SMOOTHING_EMPIRICAL * ($contentRaw['len'] / $contentSum)), 4);
        $newEnt = round((self::SMOOTHING_OLD * (float) $existing['weightEntityCoverage']) + (self::SMOOTHING_EMPIRICAL * ($contentRaw['ent'] / $contentSum)), 4);
        $newSchema = round((self::SMOOTHING_OLD * (float) $existing['weightSchemaPresence']) + (self::SMOOTHING_EMPIRICAL * ($contentRaw['schema'] / $contentSum)), 4);

        $avgRho = round(($rhoRef + $rhoDomRank + $rhoTitle + $rhoHome + $rhoLen + $rhoEntity + $rhoSchema) / 7.0, 4);
        $now = gmdate('Y-m-d H:i:s');

        $check = $this->pdo->prepare(
            'SELECT id FROM seo_scoring_weights WHERE workspace_id = :workspace_id AND industry_tag = :industry LIMIT 1'
        );
        $check->execute(['workspace_id' => $workspaceId, 'industry' => $industry]);
        $existingId = $check->fetchColumn();

        if (is_string($existingId) && $existingId !== '') {
            $this->pdo->prepare(
                'UPDATE seo_scoring_weights
                 SET weight_ref_domains = :w_ref,
                     weight_domain_rank = :w_rank,
                     weight_exact_title = :w_title,
                     weight_homepage = :w_home,
                     weight_content_length = :w_len,
                     weight_entity_coverage = :w_ent,
                     weight_schema_presence = :w_schema,
                     spearman_rho = :rho,
                     sample_size = :samples,
                     calibrated_at = :cal_at,
                     updated_at = :upd_at
                 WHERE id = :id AND workspace_id = :workspace_id'
            )->execute([
                'w_ref' => $newRef,
                'w_rank' => $newRank,
                'w_title' => $newTitle,
                'w_home' => $newHome,
                'w_len' => $newLen,
                'w_ent' => $newEnt,
                'w_schema' => $newSchema,
                'rho' => $avgRho,
                'samples' => count($samples),
                'cal_at' => $now,
                'upd_at' => $now,
                'id' => $existingId,
                'workspace_id' => $workspaceId,
            ]);
        } else {
            $this->pdo->prepare(
                'INSERT INTO seo_scoring_weights (
                    id, workspace_id, industry_tag, weight_ref_domains, weight_domain_rank,
                    weight_exact_title, weight_homepage, weight_content_length, weight_entity_coverage,
                    weight_schema_presence, spearman_rho, sample_size, calibrated_at, updated_at
                ) VALUES (
                    :id, :workspace_id, :industry_tag, :w_ref, :w_rank,
                    :w_title, :w_home, :w_len, :w_ent,
                    :w_schema, :rho, :samples, :cal_at, :upd_at
                )'
            )->execute([
                'id' => Uuid::v4(),
                'workspace_id' => $workspaceId,
                'industry_tag' => $industry,
                'w_ref' => $newRef,
                'w_rank' => $newRank,
                'w_title' => $newTitle,
                'w_home' => $newHome,
                'w_len' => $newLen,
                'w_ent' => $newEnt,
                'w_schema' => $newSchema,
                'rho' => $avgRho,
                'samples' => count($samples),
                'cal_at' => $now,
                'upd_at' => $now,
            ]);
        }

        return [
            'workspaceId' => $workspaceId,
            'industryTag' => $industry,
            'weightRefDomains' => $newRef,
            'weightDomainRank' => $newRank,
            'weightExactTitle' => $newTitle,
            'weightHomepage' => $newHome,
            'weightContentLength' => $newLen,
            'weightEntityCoverage' => $newEnt,
            'weightSchemaPresence' => $newSchema,
            'spearmanRho' => $avgRho,
            'sampleSize' => count($samples),
            'updated' => true,
        ];
    }

    /**
     * @param array<string, mixed> $episode
     */
    private function computeBaselineAdjustedReward(array $episode, int $appliedTs, int $nowTs, int $windowDays): float
    {
        $wsId = (string) $episode['workspace_id'];
        $projId = (string) $episode['project_id'];
        $targetUrl = (string) ($episode['target_url'] ?? '');

        $applyDate = gmdate('Y-m-d', $appliedTs);
        $endDate = gmdate('Y-m-d', $nowTs);
        $preStartDate = gmdate('Y-m-d', $appliedTs - ($windowDays * 86400));

        // Target URL post-apply GSC metrics
        $postStmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(clicks), 0) AS clicks,
                    COALESCE(SUM(impressions), 0) AS impressions,
                    COALESCE(AVG(avg_position), 0) AS avg_pos
             FROM gsc_page_query_snapshots
             WHERE workspace_id = :wid AND project_id = :pid
               AND page_url_hash = :url_hash
               AND snapshot_date > :apply_date AND snapshot_date <= :end_date'
        );
        $postStmt->execute([
            'wid' => $wsId,
            'pid' => $projId,
            'url_hash' => hash('sha256', $targetUrl),
            'apply_date' => $applyDate,
            'end_date' => $endDate,
        ]);
        $postRow = $postStmt->fetch() ?: ['clicks' => 0, 'impressions' => 0, 'avg_pos' => 0];

        $postClicks = (int) $postRow['clicks'];
        $postImps = (int) $postRow['impressions'];
        $postCtr = $postImps > 0 ? ($postClicks / $postImps) : 0.0;
        $postPos = (float) $postRow['avg_pos'];

        $baseClicks = (int) ($episode['baseline_clicks'] ?? 0);
        $baseCtr = (float) ($episode['baseline_ctr'] ?? 0.0);
        $basePos = (float) ($episode['baseline_position'] ?? $postPos);

        // Workspace-wide baseline change across non-target URLs to isolate seasonal traffic drift
        $wsPreStmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(clicks), 0) FROM gsc_page_query_snapshots
             WHERE workspace_id = :wid AND project_id = :pid
               AND page_url_hash <> :url_hash
               AND snapshot_date >= :pre_start AND snapshot_date <= :apply_date'
        );
        $wsPreStmt->execute([
            'wid' => $wsId,
            'pid' => $projId,
            'url_hash' => hash('sha256', $targetUrl),
            'pre_start' => $preStartDate,
            'apply_date' => $applyDate,
        ]);
        $wsPreClicks = (int) $wsPreStmt->fetchColumn();

        $wsPostStmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(clicks), 0) FROM gsc_page_query_snapshots
             WHERE workspace_id = :wid AND project_id = :pid
               AND page_url_hash <> :url_hash
               AND snapshot_date > :apply_date AND snapshot_date <= :end_date'
        );
        $wsPostStmt->execute([
            'wid' => $wsId,
            'pid' => $projId,
            'url_hash' => hash('sha256', $targetUrl),
            'apply_date' => $applyDate,
            'end_date' => $endDate,
        ]);
        $wsPostClicks = (int) $wsPostStmt->fetchColumn();

        $targetClickDeltaPct = ($postClicks - $baseClicks) / max(10.0, (float) $baseClicks);
        $wsBaselineDeltaPct = $wsPreClicks > 0 ? (($wsPostClicks - $wsPreClicks) / max(25.0, (float) $wsPreClicks)) : 0.0;
        $netClickLift = $targetClickDeltaPct - $wsBaselineDeltaPct;

        $ctrDeltaPctPts = ($postCtr - $baseCtr) * 100.0;
        $posImprovement = $basePos > 0.0 && $postPos > 0.0 ? ($basePos - $postPos) : 0.0;

        $score = ($netClickLift * 6.0) + ($ctrDeltaPctPts * 1.2) + ($posImprovement * 0.75);
        return round(max(-10.00, min(10.00, $score)), 2);
    }

    /**
     * @param array<string, mixed> $episode
     */
    private function insertRegressionCounterRule(array $episode, string $archivedTitle, float $reward, string $nowStr): void
    {
        $title = substr("Regression guard: avoid '{$archivedTitle}'", 0, 180);
        $text = sprintf(
            "Counter-rule triggered automatically after %.2f GSC outcome on '%s' (%s). Verify entity depth and SERP intent before applying similar guidance.",
            $reward,
            (string) ($episode['primary_keyword'] ?? ''),
            (string) ($episode['industry_tag'] ?? 'general')
        );

        $vec = $this->embeddings !== null ? $this->embeddings->embed($title . ' ' . $text) : [];
        $dims = count($vec);
        $blob = ($this->embeddings !== null && $dims > 0) ? $this->embeddings->packVector($vec) : null;

        $ins = $this->pdo->prepare(
            "INSERT INTO agent_learned_rules (
                id, workspace_id, source_episode_id, task_type, industry_tag,
                rule_title, rule_text, embedding_blob, embedding_dims,
                confidence_weight, win_count, loss_count, approval_status,
                last_reinforced_at, created_at
            ) VALUES (
                :id, :workspace_id, :source_episode_id, :task_type, :industry_tag,
                :rule_title, :rule_text, :embedding_blob, :embedding_dims,
                1.000, 0, 0, 'active', :last_reinforced_at, :created_at
            )"
        );
        $ins->bindValue('id', Uuid::v4(), PDO::PARAM_STR);
        $ins->bindValue('workspace_id', (string) $episode['workspace_id'], PDO::PARAM_STR);
        $ins->bindValue('source_episode_id', (string) $episode['id'], PDO::PARAM_STR);
        $ins->bindValue('task_type', (string) $episode['task_type'], PDO::PARAM_STR);
        $ins->bindValue('industry_tag', (string) ($episode['industry_tag'] ?: 'general'), PDO::PARAM_STR);
        $ins->bindValue('rule_title', $title, PDO::PARAM_STR);
        $ins->bindValue('rule_text', $text, PDO::PARAM_STR);
        $ins->bindValue('embedding_blob', $blob, $blob !== null ? PDO::PARAM_LOB : PDO::PARAM_NULL);
        $ins->bindValue('embedding_dims', $dims, PDO::PARAM_INT);
        $ins->bindValue('last_reinforced_at', $nowStr, PDO::PARAM_STR);
        $ins->bindValue('created_at', $nowStr, PDO::PARAM_STR);
        $ins->execute();
    }

    /**
     * @param list<float|int> $values
     * @return list<float>
     */
    private function assignAverageRanks(array $values): array
    {
        $n = count($values);
        $indexed = [];
        for ($i = 0; $i < $n; $i++) {
            $indexed[] = ['idx' => $i, 'val' => (float) $values[$i]];
        }
        usort($indexed, static fn (array $a, array $b): int => $a['val'] <=> $b['val']);

        $ranks = array_fill(0, $n, 0.0);
        $i = 0;
        while ($i < $n) {
            $j = $i;
            while ($j + 1 < $n && abs($indexed[$j + 1]['val'] - $indexed[$i]['val']) <= 1e-12) {
                $j++;
            }
            $avgRank = (($i + 1) + ($j + 1)) / 2.0;
            for ($k = $i; $k <= $j; $k++) {
                $ranks[$indexed[$k]['idx']] = $avgRank;
            }
            $i = $j + 1;
        }
        return $ranks;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchCurrentWeights(string $workspaceId, string $industryTag): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT weight_ref_domains, weight_domain_rank, weight_exact_title, weight_homepage,
                    weight_content_length, weight_entity_coverage, weight_schema_presence
             FROM seo_scoring_weights
             WHERE workspace_id = :wid AND industry_tag = :ind
             LIMIT 1'
        );
        $stmt->execute(['wid' => $workspaceId, 'ind' => $industryTag]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return [
                'weightRefDomains' => 0.45,
                'weightDomainRank' => 0.25,
                'weightExactTitle' => 0.15,
                'weightHomepage' => 0.15,
                'weightContentLength' => 0.20,
                'weightEntityCoverage' => 0.25,
                'weightSchemaPresence' => 0.15,
            ];
        }
        return [
            'weightRefDomains' => (float) $row['weight_ref_domains'],
            'weightDomainRank' => (float) $row['weight_domain_rank'],
            'weightExactTitle' => (float) $row['weight_exact_title'],
            'weightHomepage' => (float) $row['weight_homepage'],
            'weightContentLength' => (float) $row['weight_content_length'],
            'weightEntityCoverage' => (float) $row['weight_entity_coverage'],
            'weightSchemaPresence' => (float) $row['weight_schema_presence'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadCachedSerpSamples(string $workspaceId, string $industryTag): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT keyword_normalized, top_serp_snapshot_json
             FROM keyword_metrics_cache
             ORDER BY fetched_at DESC
             LIMIT 10'
        );
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $kw = strtolower((string) ($row['keyword_normalized'] ?? ''));
            $serp = is_string($row['top_serp_snapshot_json'] ?? null) ? json_decode($row['top_serp_snapshot_json'], true) : [];
            if (!is_array($serp)) {
                continue;
            }
            foreach ($serp as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $url = (string) ($item['url'] ?? '');
                $path = parse_url($url, PHP_URL_PATH);
                $title = strtolower((string) ($item['title'] ?? ''));
                $out[] = [
                    'rank' => (int) ($item['rank'] ?? 10),
                    'referringDomains' => (int) ($item['referringDomains'] ?? 0),
                    'domainRank' => (float) ($item['domainRank'] ?? 0),
                    'exactTitleMatch' => ($kw !== '' && str_contains($title, $kw)) ? 1 : 0,
                    'isHomepage' => ($path === null || $path === '' || $path === '/') ? 1 : 0,
                    'wordCount' => 0,
                    'entityCoverage' => 0,
                    'hasSchema' => 0,
                ];
                if (count($out) >= 30) {
                    return $out;
                }
            }
        }
        return $out;
    }
}
