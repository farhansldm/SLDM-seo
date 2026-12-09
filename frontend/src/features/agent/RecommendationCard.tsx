import { useState } from "react";
import { CheckCircle2, ChevronDown, Edit3, Rocket, Save, XCircle } from "lucide-react";

import { Alert, Badge, Button, Input, Textarea } from "../../components/ui/index.js";
import type { AgentEpisode, CriticGateResult, LearnedRule } from "../../shared/schemas/agent.schema.ts";
import { submitEpisodeFeedback } from "./agentApi.ts";

export const REJECT_REASON_CHIPS = [
  { id: "wrong_search_intent", label: "Wrong search intent" },
  { id: "inaccurate_metric", label: "Inaccurate metric" },
  { id: "keyword_stuffed", label: "Keyword stuffed" },
  { id: "missed_serp_competitor_angle", label: "Missed SERP competitor angle" },
  { id: "invalid_technical_fix", label: "Invalid technical fix" },
  { id: "brand_tone_mismatch", label: "Brand tone mismatch" },
] as const;

export interface SerpEvidenceSummary {
  keyword?: string;
  searchVolume?: number | null;
  kdScore?: number | null;
  dominantPageFormat?: string | null;
  wordCountRange?: { p25?: number; median?: number; p75?: number } | null;
  mustCoverEntities?: string[];
  missingEntities?: string[];
  competitors?: Array<{
    url: string;
    title?: string;
    referringDomains?: number;
    domainRank?: number;
    wordCount?: number;
  }>;
}

export interface RecommendationCardProps {
  episode: AgentEpisode;
  learnedRules?: LearnedRule[];
  serpEvidence?: SerpEvidenceSummary | null;
  canDeployLive?: boolean;
  onFeedbackComplete?: () => void | Promise<void>;
}

export function RecommendationCard({
  episode,
  learnedRules = [],
  serpEvidence,
  canDeployLive = false,
  onFeedbackComplete,
}: RecommendationCardProps) {
  const output = (episode.output ?? {}) as Record<string, any>;
  const appliedRules = learnedRules.filter((rule) => episode.retrievedRuleIds.includes(rule.id));

  const [editing, setEditing] = useState(false);
  const [editedTitle, setEditedTitle] = useState(String(output.title ?? ""));
  const [editedMeta, setEditedMeta] = useState(String(output.metaDescription ?? ""));
  const [editedH1, setEditedH1] = useState(String(output.h1 ?? ""));
  const [editedBody, setEditedBody] = useState(String(output.bodyCopy ?? ""));

  const [selectedChip, setSelectedChip] = useState<string>("");
  const [rejectNote, setRejectNote] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [feedbackError, setFeedbackError] = useState("");
  const [feedbackDone, setFeedbackDone] = useState("");

  async function handleAction(action: "approved" | "applied_live" | "edited" | "rejected") {
    setFeedbackError("");
    setFeedbackDone("");
    setSubmitting(true);
    try {
      const correctedOutput =
        action === "edited"
          ? {
              ...output,
              title: editedTitle.trim(),
              metaDescription: editedMeta.trim(),
              h1: editedH1.trim(),
              bodyCopy: editedBody.trim(),
            }
          : undefined;

      if (action === "rejected" && !selectedChip) {
        setFeedbackError("Select one 1-click reject reason chip before rejecting.");
        setSubmitting(false);
        return;
      }

      const res = await submitEpisodeFeedback(episode.id, {
        action,
        reasonCode: selectedChip || null,
        reviewerNotes: rejectNote.trim() || null,
        correctedOutput: correctedOutput ?? null,
      });

      setEditing(false);
      setFeedbackDone(
        action === "applied_live"
          ? "Marked Applied Live — baseline GSC snapshot captured for Day 14/28 reinforcement."
          : action === "edited"
            ? "Inline diff saved — tonight's trainer will compile this correction into learned memory."
            : action === "rejected"
              ? `Rejected (${selectedChip}) — queued for tonight's mistake distillation.`
              : `Feedback recorded (${res.teamStatus}).`,
      );
      if (onFeedbackComplete) {
        await onFeedbackComplete();
      }
    } catch (err) {
      setFeedbackError(err instanceof Error ? err.message : "Failed to submit feedback");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <article className="agent-card ui-panel">
      <header className="ui-panel__header">
        <div>
          <h2>{String(output.title || episode.primaryKeyword || episode.taskType)}</h2>
          <p>
            Task: <strong>{episode.taskType.replaceAll("_", " ")}</strong> · Market/Industry:{" "}
            <strong>{episode.industryTag}</strong> · Model: <strong>{episode.modelUsed}</strong>
          </p>
        </div>
        <div className="ui-page-header__actions">
          <Badge tone={episode.criticPassed ? "success" : "danger"}>
            Critic {episode.criticScore}/100
          </Badge>
          {episode.repairAttempts > 0 ? (
            <Badge tone="info">{episode.repairAttempts} self-repair{episode.repairAttempts === 1 ? "" : "s"}</Badge>
          ) : null}
          <Badge
            tone={
              episode.teamStatus === "applied_live" || episode.teamStatus === "approved"
                ? "success"
                : episode.teamStatus === "rejected"
                  ? "danger"
                  : episode.teamStatus === "edited"
                    ? "info"
                    : "warning"
            }
          >
            {episode.teamStatus.replaceAll("_", " ")}
          </Badge>
        </div>
      </header>

      {feedbackError ? <Alert tone="error" title="Feedback failed">{feedbackError}</Alert> : null}
      {feedbackDone ? <Alert tone="success" title="Training ledger updated">{feedbackDone}</Alert> : null}

      <div className="agent-card__metrics">
        <div className="agent-card__metric">
          <span>Title Width</span>
          <strong>{episode.criticReport.metrics.titlePixelWidth} px</strong>
        </div>
        <div className="agent-card__metric">
          <span>Meta Width</span>
          <strong>{episode.criticReport.metrics.metaPixelWidth} px</strong>
        </div>
        <div className="agent-card__metric">
          <span>Entity Coverage</span>
          <strong>{Math.round(episode.criticReport.metrics.entityCoverageRatio * 100)}%</strong>
        </div>
        <div className="agent-card__metric">
          <span>Keyword Density</span>
          <strong>{episode.criticReport.metrics.keywordDensityPct}%</strong>
        </div>
        <div className="agent-card__metric">
          <span>Word Count</span>
          <strong>{episode.criticReport.metrics.wordCount}</strong>
        </div>
        {episode.rewardScore != null ? (
          <div className="agent-card__metric">
            <span>GSC Reward</span>
            <strong>{episode.rewardScore > 0 ? `+${episode.rewardScore}` : episode.rewardScore}</strong>
          </div>
        ) : null}
      </div>

      {!editing ? (
        <div className="ui-form-stack">
          <div>
            <strong>H1:</strong> {String(output.h1 || "—")}
          </div>
          <div>
            <strong>Meta description:</strong> {String(output.metaDescription || "—")}
          </div>
          {output.bodyCopy ? (
            <p className="ai-draft">{String(output.bodyCopy)}</p>
          ) : null}
        </div>
      ) : (
        <div className="agent-diff-grid">
          <div className="ui-form-stack">
            <strong>Original Agent Output</strong>
            <div>
              <small>Title</small>
              <p>{String(output.title ?? "")}</p>
            </div>
            <div>
              <small>Meta Description</small>
              <p>{String(output.metaDescription ?? "")}</p>
            </div>
            <div>
              <small>H1</small>
              <p>{String(output.h1 ?? "")}</p>
            </div>
            <div>
              <small>Copy</small>
              <p>{String(output.bodyCopy ?? "")}</p>
            </div>
          </div>

          <div className="ui-form-stack">
            <strong>Team Corrected Output (Captured on Save)</strong>
            <Input
              label="Final Title"
              onChange={(e: any) => setEditedTitle(e.target.value)}
              value={editedTitle}
            />
            <Textarea
              label="Final Meta Description"
              onChange={(e: any) => setEditedMeta(e.target.value)}
              rows={2}
              value={editedMeta}
            />
            <Input
              label="Final H1"
              onChange={(e: any) => setEditedH1(e.target.value)}
              value={editedH1}
            />
            <Textarea
              label="Final Body Copy"
              onChange={(e: any) => setEditedBody(e.target.value)}
              rows={5}
              value={editedBody}
            />
            <div className="ui-confirm-actions">
              <Button disabled={submitting} icon={Save} onClick={() => handleAction("edited")} size="sm">
                Save Inline Edit
              </Button>
              <Button disabled={submitting} onClick={() => setEditing(false)} size="sm" variant="secondary">
                Cancel
              </Button>
            </div>
          </div>
        </div>
      )}

      <details className="agent-evidence-drawer">
        <summary>
          <ChevronDown size={14} style={{ verticalAlign: "middle", marginRight: 6 }} />
          SERP Evidence &amp; Applied Rules Drawer ({appliedRules.length} rule{appliedRules.length === 1 ? "" : "s"} injected)
        </summary>
        <div className="agent-evidence-grid">
          <div>
            <strong>5-Gate Deterministic Audit</strong>
            <ul>
              {Object.entries(episode.criticReport.gates as Record<string, CriticGateResult>).map(([gateName, gate]) => (
                <li key={gateName}>
                  <Badge tone={gate.passed ? "success" : "danger"}>{gateName}</Badge> {gate.details}
                </li>
              ))}
            </ul>
          </div>

          {serpEvidence ? (
            <div>
              <strong>Live Top-5 SERP Telemetry &amp; Entity Gaps</strong>
              <p>
                Volume: {serpEvidence.searchVolume ?? "N/A"} · KD: {serpEvidence.kdScore ?? "N/A"} · Dominant Format:{" "}
                {serpEvidence.dominantPageFormat || "Mixed"}
                {serpEvidence.wordCountRange?.median ? ` · Top-5 Median Words: ${serpEvidence.wordCountRange.median}` : ""}
              </p>
              {serpEvidence.missingEntities?.length ? (
                <p>
                  <strong>Missing Entities:</strong> {serpEvidence.missingEntities.join(", ")}
                </p>
              ) : null}
              {serpEvidence.competitors?.length ? (
                <ul>
                  {serpEvidence.competitors.slice(0, 5).map((comp) => (
                    <li key={comp.url}>
                      <strong>{comp.url}</strong> — RD: {comp.referringDomains ?? 0} · Rank: {comp.domainRank ?? 0}
                      {comp.wordCount ? ` · Words: ${comp.wordCount}` : ""}
                    </li>
                  ))}
                </ul>
              ) : null}
            </div>
          ) : null}

          <div>
            <strong>Applied Learned Rules</strong>
            {appliedRules.length ? (
              <ul>
                {appliedRules.map((rule) => (
                  <li key={rule.id}>
                    <Badge tone="info">Weight {rule.confidenceWeight.toFixed(2)}</Badge>{" "}
                    <strong>{rule.ruleTitle}</strong> ({rule.industryTag}) — {rule.ruleText}
                  </li>
                ))}
              </ul>
            ) : episode.retrievedRuleIds.length ? (
              <p>{episode.retrievedRuleIds.length} workspace rule ID(s) applied: {episode.retrievedRuleIds.join(", ")}</p>
            ) : (
              <p>No workspace mistake-prevention rules triggered on this run.</p>
            )}
          </div>
        </div>
      </details>

      <div className="ui-form-stack">
        <div className="ui-confirm-actions">
          {canDeployLive ? (
            <Button
              disabled={submitting}
              icon={Rocket}
              onClick={() => handleAction("applied_live")}
              size="sm"
            >
              Approve &amp; Mark Applied Live
            </Button>
          ) : null}
          <Button
            disabled={submitting}
            icon={CheckCircle2}
            onClick={() => handleAction("approved")}
            size="sm"
            variant={canDeployLive ? "secondary" : "primary"}
          >
            Approve Draft
          </Button>
          <Button
            disabled={submitting}
            icon={Edit3}
            onClick={() => setEditing((cur) => !cur)}
            size="sm"
            variant="secondary"
          >
            {editing ? "Close Inline Diff" : "Edit Inline & Save"}
          </Button>
        </div>

        <div>
          <small style={{ display: "block", marginBottom: 6, color: "var(--color-text-muted)" }}>
            1-Click Reject Reason Chips (trains tonight&apos;s Mistake Compiler)
          </small>
          <div className="agent-reject-chips">
            {REJECT_REASON_CHIPS.map((chip) => (
              <button
                aria-pressed={selectedChip === chip.id}
                className={`reject-chip${selectedChip === chip.id ? " is-selected" : ""}`}
                key={chip.id}
                onClick={() => setSelectedChip((cur) => (cur === chip.id ? "" : chip.id))}
                type="button"
              >
                {chip.label}
              </button>
            ))}
          </div>
        </div>

        <div className="keyword-action-buttons">
          <Input
            label="Optional reviewer note"
            onChange={(e: any) => setRejectNote(e.target.value)}
            placeholder="1-line note explaining why this missed..."
            value={rejectNote}
          />
          <Button
            disabled={submitting || !selectedChip}
            icon={XCircle}
            onClick={() => handleAction("rejected")}
            size="sm"
            variant="danger"
          >
            Reject Draft
          </Button>
        </div>
      </div>
    </article>
  );
}
