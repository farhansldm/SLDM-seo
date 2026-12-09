<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\WorkspaceContext;
use App\Contracts\AgentContract;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Uuid;
use App\LearningAgent\SeoAgent;
use PDO;

final class AgentController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SeoAgent $agent,
    ) {
    }

    /**
     * POST /api/agent/generate
     */
    public function generate(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $input = AgentContract::validateGenerate($request->body());
        $episode = $this->agent->generate($ctx, $input);
        return Response::ok(['episode' => $episode], 201);
    }

    /**
     * GET /api/agent/episodes?projectId=&status=&limit=
     */
    public function listEpisodes(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $projectId = trim((string) $request->query('projectId', ''));
        $status = trim((string) $request->query('status', ''));
        $limit = max(1, min(100, (int) $request->query('limit', 30)));

        $sql = 'SELECT id, workspace_id, project_id, user_id, task_type, target_url, primary_keyword,
                       industry_tag, retrieved_rule_ids_json, agent_output_json, critic_score,
                       critic_passed, critic_report_json, repair_attempts, team_status,
                       applied_at, reward_score, model_used, duration_ms, created_at
                FROM agent_episodes
                WHERE workspace_id = :workspace_id';

        if ($projectId !== '') {
            if (!Uuid::isValid($projectId)) {
                throw new HttpException(422, 'validation_error', 'Invalid projectId query filter.');
            }
            $sql .= ' AND project_id = :project_id';
        }
        if ($status !== '') {
            $sql .= ' AND team_status = :team_status';
        }
        $sql .= ' ORDER BY created_at DESC LIMIT :limit';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('workspace_id', $ctx->workspaceId, PDO::PARAM_STR);
        if ($projectId !== '') {
            $stmt->bindValue('project_id', $projectId, PDO::PARAM_STR);
        }
        if ($status !== '') {
            $stmt->bindValue('team_status', $status, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $episodes = array_map(static function (array $r): array {
            $out = is_string($r['agent_output_json'] ?? null) ? json_decode($r['agent_output_json'], true) : [];
            $report = is_string($r['critic_report_json'] ?? null) ? json_decode($r['critic_report_json'], true) : [];
            $ruleIds = is_string($r['retrieved_rule_ids_json'] ?? null) ? json_decode($r['retrieved_rule_ids_json'], true) : [];
            return [
                'id' => (string) $r['id'],
                'workspaceId' => (string) $r['workspace_id'],
                'projectId' => (string) $r['project_id'],
                'taskType' => (string) $r['task_type'],
                'targetUrl' => $r['target_url'] !== null ? (string) $r['target_url'] : null,
                'primaryKeyword' => (string) $r['primary_keyword'],
                'industryTag' => (string) $r['industry_tag'],
                'retrievedRuleIds' => is_array($ruleIds) ? $ruleIds : [],
                'output' => is_array($out) ? $out : [],
                'criticScore' => (int) $r['critic_score'],
                'criticPassed' => (int) $r['critic_passed'] === 1,
                'criticReport' => is_array($report) ? $report : [],
                'repairAttempts' => (int) $r['repair_attempts'],
                'teamStatus' => (string) $r['team_status'],
                'appliedAt' => $r['applied_at'] !== null ? (string) $r['applied_at'] : null,
                'rewardScore' => $r['reward_score'] !== null ? round((float) $r['reward_score'], 2) : null,
                'modelUsed' => (string) $r['model_used'],
                'durationMs' => (int) $r['duration_ms'],
                'createdAt' => (string) $r['created_at'],
            ];
        }, $stmt->fetchAll());

        return Response::ok(['episodes' => $episodes]);
    }

    /**
     * POST /api/agent/episodes/{episodeId}/feedback
     * Handles Approve & Apply, Save Team Inline Edit, and 1-Click Reject cleanly.
     *
     * @param array<string, string> $params
     */
    public function submitFeedback(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $episodeId = (string) ($params['episodeId'] ?? '');
        if (!Uuid::isValid($episodeId)) {
            throw new HttpException(404, 'episode_not_found', 'Agent episode not found.');
        }

        $input = AgentContract::validateFeedback($request->body());
        if ($input['action'] === 'applied_live' && !in_array($ctx->role, ['admin', 'seo_lead'], true)) {
            throw new HttpException(403, 'forbidden', 'Only admin or seo_lead can deploy an episode live.');
        }

        $epStmt = $this->pdo->prepare(
            'SELECT id, project_id, target_url, agent_output_json
             FROM agent_episodes
             WHERE id = :id AND workspace_id = :workspace_id
             LIMIT 1'
        );
        $epStmt->execute(['id' => $episodeId, 'workspace_id' => $ctx->workspaceId]);
        $ep = $epStmt->fetch();
        if (!is_array($ep)) {
            throw new HttpException(404, 'episode_not_found', 'Agent episode not found in active workspace.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $feedbackId = Uuid::v4();

        $ins = $this->pdo->prepare(
            'INSERT INTO team_feedback_ledger (
                id, workspace_id, project_id, episode_id, reviewer_user_id, action,
                reason_code, reviewer_notes, agent_output_json, team_corrected_output_json, created_at
             ) VALUES (
                :id, :workspace_id, :project_id, :episode_id, :reviewer_user_id, :action,
                :reason_code, :reviewer_notes, :agent_output_json, :team_corrected_output_json, :created_at
             )'
        );
        $ins->execute([
            'id' => $feedbackId,
            'workspace_id' => $ctx->workspaceId,
            'project_id' => (string) $ep['project_id'],
            'episode_id' => $episodeId,
            'reviewer_user_id' => $ctx->userId,
            'action' => $input['action'],
            'reason_code' => $input['reasonCode'],
            'reviewer_notes' => $input['reviewerNotes'],
            'agent_output_json' => (string) $ep['agent_output_json'],
            'team_corrected_output_json' => $input['correctedOutput'] !== null
                ? json_encode($input['correctedOutput'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : null,
            'created_at' => $now,
        ]);

        // Snapshot baseline GSC metrics when deploying live so Day 14/28 reward scoring is accurate
        $sets = ['team_status = :team_status'];
        $updParams = [
            'team_status' => $input['action'],
            'id' => $episodeId,
            'workspace_id' => $ctx->workspaceId,
        ];
        if ($input['action'] === 'applied_live') {
            $base = $this->fetchGscBaseline($ctx->workspaceId, (string) $ep['project_id'], (string) ($ep['target_url'] ?? ''));
            $sets[] = 'applied_at = :applied_at';
            $sets[] = 'baseline_clicks = :b_clicks';
            $sets[] = 'baseline_impressions = :b_imps';
            $sets[] = 'baseline_ctr = :b_ctr';
            $sets[] = 'baseline_position = :b_pos';
            $updParams['applied_at'] = $now;
            $updParams['b_clicks'] = $base['clicks'];
            $updParams['b_imps'] = $base['impressions'];
            $updParams['b_ctr'] = $base['ctr'];
            $updParams['b_pos'] = $base['position'];
        }

        $this->pdo->prepare(
            'UPDATE agent_episodes SET ' . implode(', ', $sets) . ' WHERE id = :id AND workspace_id = :workspace_id'
        )->execute($updParams);

        return Response::ok([
            'feedbackId' => $feedbackId,
            'episodeId' => $episodeId,
            'teamStatus' => $input['action'],
            'createdAt' => $now,
        ], 201);
    }

    /**
     * GET /api/agent/rules?status=&taskType=&industry=
     */
    public function listRules(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $status = trim((string) $request->query('status', ''));
        $taskType = trim((string) $request->query('taskType', ''));
        $industry = trim((string) $request->query('industry', ''));

        $sql = 'SELECT id, source_episode_id, task_type, industry_tag, rule_title, rule_text,
                       bad_snippet, good_snippet, embedding_dims, confidence_weight,
                       win_count, loss_count, approval_status, approved_by, last_reinforced_at, created_at
                FROM agent_learned_rules
                WHERE workspace_id = :workspace_id';

        if ($status !== '') {
            $sql .= ' AND approval_status = :approval_status';
        }
        if ($taskType !== '') {
            $sql .= ' AND task_type = :task_type';
        }
        if ($industry !== '') {
            $sql .= ' AND industry_tag = :industry_tag';
        }
        $sql .= ' ORDER BY confidence_weight DESC, created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('workspace_id', $ctx->workspaceId, PDO::PARAM_STR);
        if ($status !== '') {
            $stmt->bindValue('approval_status', $status, PDO::PARAM_STR);
        }
        if ($taskType !== '') {
            $stmt->bindValue('task_type', $taskType, PDO::PARAM_STR);
        }
        if ($industry !== '') {
            $stmt->bindValue('industry_tag', $industry, PDO::PARAM_STR);
        }
        $stmt->execute();

        $rules = array_map(static fn (array $r): array => [
            'id' => (string) $r['id'],
            'sourceEpisodeId' => $r['source_episode_id'] !== null ? (string) $r['source_episode_id'] : null,
            'taskType' => (string) $r['task_type'],
            'industryTag' => (string) $r['industry_tag'],
            'ruleTitle' => (string) $r['rule_title'],
            'ruleText' => (string) $r['rule_text'],
            'badSnippet' => $r['bad_snippet'] !== null ? (string) $r['bad_snippet'] : null,
            'goodSnippet' => $r['good_snippet'] !== null ? (string) $r['good_snippet'] : null,
            'embeddingDims' => (int) $r['embedding_dims'],
            'confidenceWeight' => round((float) $r['confidence_weight'], 3),
            'winCount' => (int) $r['win_count'],
            'lossCount' => (int) $r['loss_count'],
            'approvalStatus' => (string) $r['approval_status'],
            'approvedBy' => $r['approved_by'] !== null ? (string) $r['approved_by'] : null,
            'lastReinforcedAt' => $r['last_reinforced_at'] !== null ? (string) $r['last_reinforced_at'] : null,
            'createdAt' => (string) $r['created_at'],
        ], $stmt->fetchAll());

        return Response::ok(['rules' => $rules]);
    }

    /**
     * PATCH /api/agent/rules/{ruleId} (seo_lead / admin moderation of global or pending rules)
     *
     * @param array<string, string> $params
     */
    public function moderateRule(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);
        $ruleId = (string) ($params['ruleId'] ?? '');
        if (!Uuid::isValid($ruleId)) {
            throw new HttpException(404, 'rule_not_found', 'Learned rule not found.');
        }

        $input = AgentContract::validateRuleModeration($request->body());
        $upd = $this->pdo->prepare(
            'UPDATE agent_learned_rules
             SET approval_status = :approval_status, approved_by = :approved_by
             WHERE id = :id AND workspace_id = :workspace_id'
        );
        $upd->execute([
            'approval_status' => $input['approvalStatus'],
            'approved_by' => $ctx->userId,
            'id' => $ruleId,
            'workspace_id' => $ctx->workspaceId,
        ]);
        if ($upd->rowCount() === 0) {
            throw new HttpException(404, 'rule_not_found', 'Learned rule not found in workspace.');
        }

        return Response::ok([
            'id' => $ruleId,
            'approvalStatus' => $input['approvalStatus'],
            'approvedBy' => $ctx->userId,
        ]);
    }

    /**
     * GET /api/agent/analytics
     */
    public function analytics(Request $request, array $params, mixed $context): Response
    {
        $ctx = $this->requireContext($context);

        $epStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_episodes,
                    AVG(critic_score) AS avg_critic_score,
                    SUM(CASE WHEN team_status IN ('approved', 'applied_live') THEN 1 ELSE 0 END) AS approved_count,
                    SUM(CASE WHEN team_status = 'rejected' THEN 1 ELSE 0 END) AS rejected_count,
                    SUM(CASE WHEN team_status = 'edited' THEN 1 ELSE 0 END) AS edited_count,
                    AVG(reward_score) AS avg_reward_score
             FROM agent_episodes
             WHERE workspace_id = :workspace_id"
        );
        $epStmt->execute(['workspace_id' => $ctx->workspaceId]);
        $epStats = $epStmt->fetch() ?: [];

        $totalEp = (int) ($epStats['total_episodes'] ?? 0);
        $approvedCount = (int) ($epStats['approved_count'] ?? 0);
        $approvalRatePct = $totalEp > 0 ? round(($approvedCount / $totalEp) * 100.0, 1) : 0.0;

        $ruleStmt = $this->pdo->prepare(
            "SELECT SUM(CASE WHEN approval_status = 'active' THEN 1 ELSE 0 END) AS active_rules,
                    SUM(CASE WHEN approval_status = 'pending_lead_review' THEN 1 ELSE 0 END) AS pending_rules,
                    SUM(CASE WHEN approval_status = 'archived' THEN 1 ELSE 0 END) AS archived_rules,
                    COALESCE(SUM(win_count), 0) AS total_wins,
                    COALESCE(SUM(loss_count), 0) AS total_losses
             FROM agent_learned_rules
             WHERE workspace_id = :workspace_id"
        );
        $ruleStmt->execute(['workspace_id' => $ctx->workspaceId]);
        $ruleStats = $ruleStmt->fetch() ?: [];

        $wStmt = $this->pdo->prepare(
            'SELECT industry_tag, weight_ref_domains, weight_domain_rank, weight_exact_title,
                    weight_homepage, weight_content_length, weight_entity_coverage,
                    weight_schema_presence, spearman_rho, sample_size, calibrated_at
             FROM seo_scoring_weights
             WHERE workspace_id = :workspace_id
             ORDER BY industry_tag ASC'
        );
        $wStmt->execute(['workspace_id' => $ctx->workspaceId]);
        $weights = array_map(static fn (array $w): array => [
            'industryTag' => (string) $w['industry_tag'],
            'weightRefDomains' => (float) $w['weight_ref_domains'],
            'weightDomainRank' => (float) $w['weight_domain_rank'],
            'weightExactTitle' => (float) $w['weight_exact_title'],
            'weightHomepage' => (float) $w['weight_homepage'],
            'weightContentLength' => (float) $w['weight_content_length'],
            'weightEntityCoverage' => (float) $w['weight_entity_coverage'],
            'weightSchemaPresence' => (float) $w['weight_schema_presence'],
            'spearmanRho' => $w['spearman_rho'] !== null ? (float) $w['spearman_rho'] : null,
            'sampleSize' => (int) $w['sample_size'],
            'calibratedAt' => $w['calibrated_at'] !== null ? (string) $w['calibrated_at'] : null,
        ], $wStmt->fetchAll());

        return Response::ok([
            'episodes' => [
                'total' => $totalEp,
                'approved' => $approvedCount,
                'edited' => (int) ($epStats['edited_count'] ?? 0),
                'rejected' => (int) ($epStats['rejected_count'] ?? 0),
                'approvalRatePct' => $approvalRatePct,
                'avgCriticScore' => isset($epStats['avg_critic_score']) ? round((float) $epStats['avg_critic_score'], 1) : 0.0,
                'avgRewardScore' => isset($epStats['avg_reward_score']) ? round((float) $epStats['avg_reward_score'], 2) : null,
            ],
            'rules' => [
                'active' => (int) ($ruleStats['active_rules'] ?? 0),
                'pendingLeadReview' => (int) ($ruleStats['pending_rules'] ?? 0),
                'archived' => (int) ($ruleStats['archived_rules'] ?? 0),
                'totalWins' => (int) ($ruleStats['total_wins'] ?? 0),
                'totalLosses' => (int) ($ruleStats['total_losses'] ?? 0),
            ],
            'calibratedWeights' => $weights,
        ]);
    }

    /**
     * @return array{clicks: int, impressions: int, ctr: float, position: float}
     */
    private function fetchGscBaseline(string $workspaceId, string $projectId, string $targetUrl): array
    {
        if ($targetUrl === '') {
            return ['clicks' => 0, 'impressions' => 0, 'ctr' => 0.0, 'position' => 0.0];
        }
        $since = gmdate('Y-m-d', time() - (14 * 86400));
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(clicks), 0) AS clicks,
                    COALESCE(SUM(impressions), 0) AS impressions,
                    COALESCE(AVG(avg_position), 0) AS avg_pos
             FROM gsc_page_query_snapshots
             WHERE workspace_id = :wid AND project_id = :pid
               AND page_url_hash = :url_hash AND snapshot_date >= :since'
        );
        $stmt->execute([
            'wid' => $workspaceId,
            'pid' => $projectId,
            'url_hash' => hash('sha256', $targetUrl),
            'since' => $since,
        ]);
        $r = $stmt->fetch() ?: ['clicks' => 0, 'impressions' => 0, 'avg_pos' => 0];
        $clicks = (int) $r['clicks'];
        $imps = (int) $r['impressions'];
        return [
            'clicks' => $clicks,
            'impressions' => $imps,
            'ctr' => $imps > 0 ? round($clicks / $imps, 6) : 0.0,
            'position' => round((float) $r['avg_pos'], 2),
        ];
    }

    private function requireContext(mixed $context): WorkspaceContext
    {
        if (!$context instanceof WorkspaceContext) {
            throw new HttpException(401, 'unauthorized', 'Authentication required.');
        }
        return $context;
    }
}
