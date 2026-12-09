import { useEffect, useState } from "react";
import { Archive, Award, Check, RefreshCw, ShieldCheck, TrendingUp } from "lucide-react";

import { Alert, Badge, Button, EmptyState, KpiCard, Panel, Skeleton, VirtualizedDataTable } from "../../components/ui/index.js";
import type { AgentAnalyticsData, LearnedRule } from "../../shared/schemas/agent.schema.ts";
import { fetchAgentAnalytics, fetchLearnedRules, moderateLearnedRule } from "./agentApi.ts";

export interface LearningDashboardProps {
  canModerateGlobalRules: boolean;
}

export function LearningDashboard({ canModerateGlobalRules }: LearningDashboardProps) {
  const [analytics, setAnalytics] = useState<AgentAnalyticsData | null>(null);
  const [rules, setRules] = useState<LearnedRule[]>([]);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [statusMessage, setStatusMessage] = useState("");

  async function loadAll() {
    setError("");
    setLoading(true);
    try {
      const [analyticsRes, rulesRes] = await Promise.all([
        fetchAgentAnalytics(),
        fetchLearnedRules(),
      ]);
      setAnalytics(analyticsRes);
      setRules(rulesRes.rules);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Failed to load learning analytics");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => {
    void loadAll();
  }, []);

  async function handleModeration(ruleId: string, approvalStatus: "active" | "archived") {
    setError("");
    setStatusMessage("");
    setLoading(true);
    try {
      await moderateLearnedRule(ruleId, approvalStatus);
      setStatusMessage(
        approvalStatus === "active"
          ? "Global rule approved and activated across workspace."
          : "Rule archived cleanly.",
      );
      await loadAll();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Failed to update learned rule");
      setLoading(false);
    }
  }

  const pendingGlobalRules = rules.filter((r) => r.approvalStatus === "pending_lead_review");

  const weightColumns = [
    { key: "industryTag", label: "Industry" },
    {
      key: "weightRefDomains",
      label: "Ref Domains",
      render: (w: any) => `${Math.round(w.weightRefDomains * 100)}%`,
    },
    {
      key: "weightDomainRank",
      label: "Domain Rank",
      render: (w: any) => `${Math.round(w.weightDomainRank * 100)}%`,
    },
    {
      key: "weightExactTitle",
      label: "Exact Title",
      render: (w: any) => `${Math.round(w.weightExactTitle * 100)}%`,
    },
    {
      key: "weightContentLength",
      label: "Word Count",
      render: (w: any) => `${Math.round(w.weightContentLength * 100)}%`,
    },
    {
      key: "weightEntityCoverage",
      label: "Entities",
      render: (w: any) => `${Math.round(w.weightEntityCoverage * 100)}%`,
    },
    {
      key: "weightSchemaPresence",
      label: "Schema",
      render: (w: any) => `${Math.round(w.weightSchemaPresence * 100)}%`,
    },
    {
      key: "spearmanRho",
      label: "Spearman ρ",
      render: (w: any) => (w.spearmanRho != null ? w.spearmanRho.toFixed(3) : "Baseline"),
    },
    { key: "sampleSize", label: "Samples" },
  ];

  const ruleColumns = [
    { key: "ruleTitle", label: "Rule", render: (r: LearnedRule) => <span><strong>{r.ruleTitle}</strong><br /><small>{r.ruleText}</small></span> },
    { key: "industryTag", label: "Scope", render: (r: LearnedRule) => <Badge tone={r.industryTag === "*" ? "warning" : "info"}>{r.industryTag === "*" ? "Global (*)" : r.industryTag}</Badge> },
    { key: "taskType", label: "Workflow" },
    { key: "confidenceWeight", label: "Weight", sortValue: (r: LearnedRule) => r.confidenceWeight, render: (r: LearnedRule) => r.confidenceWeight.toFixed(2) },
    { key: "record", label: "14d/28d W-L", render: (r: LearnedRule) => `${r.winCount}W / ${r.lossCount}L` },
    {
      key: "approvalStatus",
      label: "Status",
      render: (r: LearnedRule) => (
        <Badge tone={r.approvalStatus === "active" ? "success" : r.approvalStatus === "pending_lead_review" ? "warning" : "neutral"}>
          {r.approvalStatus.replaceAll("_", " ")}
        </Badge>
      ),
    },
  ];

  return (
    <section aria-label="Agent learning intelligence dashboard" className="learning-grid">
      <div className="ui-confirm-actions" style={{ justifyContent: "space-between" }}>
        <div>
          <strong>Closed-Loop Reinforcement &amp; Calibration Metrics</strong>
        </div>
        <Button disabled={loading} icon={RefreshCw} onClick={() => void loadAll()} size="sm" variant="secondary">
          Refresh Analytics
        </Button>
      </div>

      {error ? <Alert tone="error" title="Learning analytics failed">{error}</Alert> : null}
      {statusMessage ? <Alert tone="success" title="Rule registry updated">{statusMessage}</Alert> : null}

      {loading && !analytics ? (
        <Skeleton lines={4} />
      ) : analytics ? (
        <div className="learning-kpi-row">
          <KpiCard
            label="Team Approval Rate"
            value={`${analytics.episodes.approvalRatePct}%`}
            change={`${analytics.episodes.approved}/${analytics.episodes.total} approved`}
            changeTone="positive"
          />
          <KpiCard
            label="Avg Pre-Flight Critic"
            value={`${analytics.episodes.avgCriticScore}/100`}
            change={`${analytics.episodes.edited} edited · ${analytics.episodes.rejected} rejected`}
          />
          <KpiCard
            label="Avg 14d/28d GSC Reward"
            value={analytics.episodes.avgRewardScore != null ? analytics.episodes.avgRewardScore.toFixed(2) : "Pending 14d"}
            change={`${analytics.rules.totalWins} wins · ${analytics.rules.totalLosses} losses`}
            changeTone={analytics.episodes.avgRewardScore != null && analytics.episodes.avgRewardScore >= 0 ? "positive" : "neutral"}
          />
          <KpiCard
            label="Active Learned Rules"
            value={analytics.rules.active}
            change={`${analytics.rules.pendingLeadReview} pending lead review · ${analytics.rules.archived} archived`}
          />
        </div>
      ) : null}

      <Panel
        description="Global cross-industry rules extracted by the nightly Mistake Compiler require seo_lead or admin approval before prompt injection."
        title={`Global Rule Approval Queue (${pendingGlobalRules.length})`}
      >
        {!pendingGlobalRules.length ? (
          <EmptyState
            description="No global (*) learned rules are waiting for moderation."
            icon={ShieldCheck}
            title="Approval queue clear"
          />
        ) : (
          <div className="ui-form-stack">
            {pendingGlobalRules.map((rule) => (
              <div className="ui-panel" key={rule.id}>
                <div className="ui-panel__header">
                  <div>
                    <strong>{rule.ruleTitle}</strong>
                    <p>{rule.ruleText}</p>
                    <small>
                      Task: {rule.taskType} · Scope: Global (*) · Confidence: {rule.confidenceWeight.toFixed(2)}
                    </small>
                  </div>
                  {canModerateGlobalRules ? (
                    <div className="ui-confirm-actions">
                      <Button
                        disabled={loading}
                        icon={Check}
                        onClick={() => void handleModeration(rule.id, "active")}
                        size="sm"
                      >
                        Approve Global Rule
                      </Button>
                      <Button
                        disabled={loading}
                        icon={Archive}
                        onClick={() => void handleModeration(rule.id, "archived")}
                        size="sm"
                        variant="secondary"
                      >
                        Archive
                      </Button>
                    </div>
                  ) : (
                    <Badge tone="warning">Requires seo_lead / admin approval</Badge>
                  )}
                </div>
              </div>
            ))}
          </div>
        )}
      </Panel>

      <Panel
        description="Smoothed empirical ranking factor weights updated via Spearman rank correlation across live Top-30 SERPs."
        title="Empirical Industry Scoring Weights"
      >
        <VirtualizedDataTable
          caption="Empirical industry scoring weights"
          columns={weightColumns}
          empty={<EmptyState description="Calibrated weights appear after industry seed migration or gsc_outcomes cron execution." icon={TrendingUp} title="No calibrated weights yet" />}
          rowKey="industryTag"
          rows={analytics?.calibratedWeights ?? []}
          urlSyncKey="weights"
        />
      </Panel>

      <Panel
        description="All distilled, reinforced, and archived rules stored in vector memory."
        title={`Learned Memory Registry (${rules.length})`}
      >
        <VirtualizedDataTable
          caption="Learned rules registry"
          columns={ruleColumns}
          empty={<EmptyState description="Team edits and rejections compile into workspace rules automatically at 03:00 AM UTC." icon={Award} title="No learned rules yet" />}
          rowKey="id"
          rows={rules}
          searchable
          searchPlaceholder="Filter learned rules..."
          urlSyncKey="rules"
        />
      </Panel>
    </section>
  );
}
