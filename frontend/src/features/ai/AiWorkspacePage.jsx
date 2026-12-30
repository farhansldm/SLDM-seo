import { useEffect, useMemo, useState } from "react";
import MarkdownIt from "markdown-it";
import { Brain, Check, Clock3, RefreshCw, Send, ShieldAlert, ShieldCheck, Sparkles, X } from "lucide-react";

const md = new MarkdownIt({ html: false, linkify: true, breaks: true });

import { Alert, Badge, Button, ContextSummary, EmptyState, ErrorState, Input, PageHeader, Panel, Select, Skeleton, StatusIndicator, Tabs, Textarea, Toolbar, useToast } from "../../components/ui/index.js";
import { formatDateTime } from "../../lib/formatDate.js";
import { fetchAgentEpisodes, fetchLearnedRules, generateAgentEpisode } from "../agent/agentApi.ts";
import { LearningDashboard } from "../agent/LearningDashboard.tsx";
import { RecommendationCard } from "../agent/RecommendationCard.tsx";
import { useAuth } from "../auth/AuthProvider.jsx";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import { fetchAiHistory, fetchAiWorkflows, generateAiResearch, reviewAiResearch } from "./aiApi.js";

/** @param {string} status */
function reviewTone(status) {
  if (status === "approved") return "success";
  if (status === "rejected") return "danger";
  if (status === "pending") return "warning";
  return "neutral";
}

/** @param {any} request */
function draftText(request) {
  const text = String(request?.outputText ?? "");
  const match = text.match(/\n*## Analyst context\s*([\s\S]*)$/i);
  if (!match) return text;
  const body = match[1].trim();
  if (!body || /^no additional instructions provided\.?$/i.test(body)) return text.slice(0, match.index).trim();
  return text;
}

/** @param {any} request */
function reviewCopy(request) {
  if (request.status === "failed") return { label: "Generation failed", status: "error", note: "This draft was not produced. Retry after checking provider configuration." };
  if (request.reviewStatus === "approved") return { label: "Approved for internal use", status: "success", note: "Approved research is still internal. Publish through client reports only." };
  if (request.reviewStatus === "rejected") return { label: "Rejected", status: "error", note: "This draft should not be used in client delivery." };
  return { label: "Pending review", status: "warning", note: "Treat this as an unreviewed AI draft. Do not send it to clients yet." };
}

export function AiWorkspacePage() {
  const { user } = useAuth();
  const { clientId, selectedClient, selectedWebsite, websiteId } = useWorkspace();
  const { notify } = useToast();
  const canReview = ["admin", "seo_lead"].includes(user?.role ?? "");
  const [studioTab, setStudioTab] = useState("agent");
  const [episodes, setEpisodes] = useState(/** @type {any[]} */ ([]));
  const [learnedRules, setLearnedRules] = useState(/** @type {any[]} */ ([]));
  const [agentForm, setAgentForm] = useState({ taskType: "content_brief", primaryKeyword: "", targetUrl: "", instructions: "" });
  const [workflows, setWorkflows] = useState(/** @type {any[]} */ ([]));
  const [history, setHistory] = useState(/** @type {any[]} */ ([]));
  const [selected, setSelected] = useState(/** @type {any} */ (null));
  const [form, setForm] = useState({ type: "keyword_expansion", instructions: "" });
  const [filter, setFilter] = useState("all");
  const [isLoading, setIsLoading] = useState(false);
  const [error, setError] = useState("");

  async function refreshAgentWorkspace() {
    if (!websiteId) return;
    const [epRes, ruleRes] = await Promise.all([
      fetchAgentEpisodes({ projectId: websiteId, limit: 25 }).catch(() => ({ episodes: [] })),
      fetchLearnedRules().catch(() => ({ rules: [] })),
    ]);
    setEpisodes(epRes.episodes ?? []);
    setLearnedRules(ruleRes.rules ?? []);
  }

  /** @param {() => Promise<void>} callback */
  async function run(callback) {
    setError("");
    setIsLoading(true);
    try { await callback(); } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "AI workspace request failed"); } finally { setIsLoading(false); }
  }

  async function load() {
    const [workflowResponse, historyResponse] = await Promise.all([
      fetchAiWorkflows(),
      websiteId || clientId ? fetchAiHistory(clientId, websiteId) : Promise.resolve({ requests: [] }),
    ]);
    setWorkflows(workflowResponse.workflows);
    setHistory(historyResponse.requests);
    setSelected((/** @type {any} */ current) => {
      if (!current) return historyResponse.requests[0] ?? null;
      return historyResponse.requests.find((/** @type {any} */ item) => item.id === current.id) ?? historyResponse.requests[0] ?? null;
    });
  }

  useEffect(() => {
    if (!websiteId) return undefined;
    let active = true;
    const timeout = window.setTimeout(async () => {
      setIsLoading(true);
      setError("");
      try {
        const [epRes, ruleRes] = await Promise.all([
          fetchAgentEpisodes({ projectId: websiteId, limit: 25 }).catch(() => ({ episodes: [] })),
          fetchLearnedRules().catch(() => ({ rules: [] })),
        ]);
        if (!active) return;
        setEpisodes(epRes.episodes ?? []);
        setLearnedRules(ruleRes.rules ?? []);
      } catch (requestError) {
        if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load AI workspace");
      } finally {
        if (active) setIsLoading(false);
      }
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [websiteId]);

  useEffect(() => {
    if (studioTab !== "legacy") return undefined;
    let active = true;
    const timeout = window.setTimeout(async () => {
      setIsLoading(true);
      setError("");
      setSelected(null);
      try {
        const [workflowResponse, historyResponse] = await Promise.all([
          fetchAiWorkflows(),
          websiteId || clientId ? fetchAiHistory(clientId, websiteId) : Promise.resolve({ requests: [] }),
        ]);
        if (!active) return;
        setWorkflows(workflowResponse.workflows);
        setHistory(historyResponse.requests);
        setSelected(historyResponse.requests[0] ?? null);
      } catch (requestError) {
        if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load research drafts");
      } finally {
        if (active) setIsLoading(false);
      }
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [studioTab, clientId, websiteId]);

  /** @type {any[]} */
  const visibleHistory = useMemo(() => {
    if (filter === "all") return history;
    if (filter === "failed") return history.filter((item) => item.status === "failed");
    return history.filter((item) => item.status !== "failed" && item.reviewStatus === filter);
  }, [filter, history]);

  const selectedMeta = selected ? reviewCopy(selected) : null;
  const selectedWorkflow = workflows.find((workflow) => workflow.type === (selected?.requestType ?? form.type));

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function submit(event) {
    event.preventDefault();
    await run(async () => {
      if (!clientId) throw new Error("Select a client from the workspace header first");
      const response = await generateAiResearch({ ...form, clientId, websiteId: websiteId || undefined });
      setSelected(response.request);
      setHistory((items) => [response.request, ...items]);
      notify("Research generated and queued for internal review", "success");
    });
  }

  /** @param {string} reviewStatus */
  async function review(reviewStatus) {
    if (!selected) return;
    await run(async () => {
      const response = await reviewAiResearch(selected.id, reviewStatus);
      setSelected(response.request);
      setHistory((items) => items.map((item) => item.id === response.request.id ? response.request : item));
      notify(reviewStatus === "approved" ? "Draft approved for internal use" : "Draft rejected", reviewStatus === "approved" ? "success" : "warning");
    });
  }

  return (
    <main className="page-shell ai-page">
      <PageHeader
        description="Build an internal research draft from the evidence in the selected workspace."
        eyebrow="Internal research workspace"
        title="AI SEO analyst"
      />

      <Toolbar label="AI workspace tools">
        <ContextSummary label="Workspace" value={`${selectedClient?.companyName ?? "Select a client"}${selectedWebsite ? ` · ${selectedWebsite.domain}` : ""}`} />
        <Select aria-label="Filter research history" onChange={(/** @type {any} */ event) => setFilter(event.target.value)} value={filter}>
          <option value="all">All drafts</option>
          <option value="pending">Pending review</option>
          <option value="approved">Approved</option>
          <option value="rejected">Rejected</option>
          <option value="failed">Failed</option>
        </Select>
        <Button disabled={isLoading} icon={RefreshCw} onClick={() => run(async () => { await Promise.all([studioTab === "legacy" ? load() : Promise.resolve(), refreshAgentWorkspace()]); })} variant="secondary">Refresh</Button>
      </Toolbar>

      <Tabs
        active={studioTab}
        ariaLabel="AI workspace views"
        items={[
          { value: "agent", label: "Self-Learning Agent & Feedback" },
          { value: "learning", label: "Learning Analytics & Rule Queue" },
          { value: "legacy", label: "Research Drafts" },
        ]}
        onChange={setStudioTab}
      />

      {error ? <Alert tone="error" title="AI workspace request failed">{error}</Alert> : null}

      {studioTab === "agent" ? (
        <section className="ui-form-stack">
          <Panel description="Generate critic-verified SEO deliverables grounded in workspace SERP & DOM telemetry." title="Run Self-Learning SEO Agent">
            <form
              className="ui-form-stack"
              onSubmit={(event) => {
                event.preventDefault();
                void run(async () => {
                  if (!websiteId) throw new Error("Select a project from the workspace header first");
                  const res = await generateAgentEpisode({
                    projectId: websiteId,
                    taskType: /** @type {any} */ (agentForm.taskType),
                    primaryKeyword: agentForm.primaryKeyword,
                    targetUrl: agentForm.targetUrl || null,
                    instructions: agentForm.instructions,
                  });
                  setEpisodes((prev) => [res.episode, ...prev]);
                  notify(`Episode generated (Critic ${res.episode.criticScore}/100)`, "success");
                });
              }}
            >
              <div className="ui-form-grid">
                <Select label="Agent Task" onChange={(/** @type {any} */ event) => setAgentForm({ ...agentForm, taskType: event.target.value })} value={agentForm.taskType}>
                  <option value="content_brief">Content brief</option>
                  <option value="meta_optimization">Meta &amp; title optimization</option>
                  <option value="schema_generation">JSON-LD schema generation</option>
                  <option value="keyword_expansion">Keyword expansion</option>
                  <option value="audit_remediation">Technical remediation</option>
                  <option value="ranking_explanation">Ranking movement diagnosis</option>
                </Select>
                <Input label="Primary Keyword" onChange={(/** @type {any} */ event) => setAgentForm({ ...agentForm, primaryKeyword: event.target.value })} placeholder="e.g. ceramic coating parramatta" required value={agentForm.primaryKeyword} />
              </div>
              <Input label="Target URL (optional)" onChange={(/** @type {any} */ event) => setAgentForm({ ...agentForm, targetUrl: event.target.value })} placeholder="https://example.com.au/service-page" value={agentForm.targetUrl} />
              <Textarea label="Specialist Direction" onChange={(/** @type {any} */ event) => setAgentForm({ ...agentForm, instructions: event.target.value })} placeholder="Tone, local market focus, conversion CTA, or competitor differentiators..." rows={3} value={agentForm.instructions} />
              <div className="ui-confirm-actions">
                <Button disabled={isLoading || !websiteId || !agentForm.primaryKeyword.trim()} icon={Brain} type="submit">
                  {isLoading ? "Running Pre-Flight Critic..." : "Generate Verified Deliverable"}
                </Button>
              </div>
            </form>
          </Panel>

          {episodes.length ? (
            episodes.map((ep) => (
              <RecommendationCard
                canDeployLive={canReview}
                episode={ep}
                key={ep.id}
                learnedRules={learnedRules}
                onFeedbackComplete={refreshAgentWorkspace}
              />
            ))
          ) : (
            <Panel>
              <EmptyState description="Run the Self-Learning Agent above to generate a 5-gate critic-verified deliverable with inline training feedback." icon={Brain} title="No agent episodes yet for this project" />
            </Panel>
          )}
        </section>
      ) : null}

      {studioTab === "learning" ? (
        <LearningDashboard canModerateGlobalRules={canReview} />
      ) : null}

      {studioTab === "legacy" ? (
      <section className="ai-layout">
        <aside className="ai-controls">
          <Panel description="Choose a workflow and research direction for the active client." title="New research">
            <form className="ui-form-stack" onSubmit={submit}>
              <Select label="Workflow" onChange={(/** @type {any} */ event) => setForm({ ...form, type: event.target.value })} value={form.type}>
                {workflows.map((workflow) => <option key={workflow.type} value={workflow.type}>{workflow.label}</option>)}
              </Select>
              <Textarea
                hint="Focus, seed terms, audience, or reporting angle"
                label="Research direction"
                maxLength={4000}
                onChange={(/** @type {any} */ event) => setForm({ ...form, instructions: event.target.value })}
                placeholder="Focus, seed terms, audience, or reporting angle"
                rows={6}
                value={form.instructions}
              />
              <Button disabled={isLoading || !clientId} icon={Send} type="submit">{isLoading ? "Generating..." : "Generate draft"}</Button>
            </form>
          </Panel>

          <Panel actions={<Sparkles size={16} />} className="ai-history" description={`${visibleHistory.length} item${visibleHistory.length === 1 ? "" : "s"}`} title="History">
            {isLoading && !history.length ? <Skeleton lines={5} /> : visibleHistory.length ? visibleHistory.map((item) => {
              const meta = reviewCopy(item);
              return (
                <button className={selected?.id === item.id ? "active" : ""} key={item.id} onClick={() => setSelected(item)} type="button">
                  <strong>{workflows.find((workflow) => workflow.type === item.requestType)?.label ?? item.requestType}</strong>
                  <span>{item.client?.companyName}</span>
                  <Badge tone={reviewTone(item.status === "failed" ? "rejected" : item.reviewStatus)}>{meta.label}</Badge>
                  <small>{formatDateTime(item.createdAt)}</small>
                </button>
              );
            }) : <EmptyState description="Generated research drafts will appear here for review." icon={Clock3} title="No research history" />}
          </Panel>
        </aside>

        <section className="ai-output">
          {isLoading && !selected ? <Panel><Skeleton lines={8} /></Panel> : selected && selectedMeta ? (
            <Panel
              actions={<StatusIndicator label={selectedMeta.label} status={selectedMeta.status === "error" ? "danger" : selectedMeta.status} />}
              description={selected.client?.companyName}
              title={selectedWorkflow?.label ?? selected.requestType}
            >
              <Alert tone={selectedMeta.status === "error" ? "error" : selectedMeta.status === "success" ? "success" : "warning"} title="Review state">
                {selectedMeta.note}
              </Alert>

              <div className="ai-meta">
                <span>Source <strong>{selected.provider === "workspace-evidence" ? "Workspace evidence" : selected.provider === "edge-mock" ? "Legacy template" : selected.provider}</strong></span>
                <span>Model <strong>{selected.model}</strong></span>
                <span>Runtime <strong>{selected.durationMs ?? 0} ms</strong></span>
                <Badge tone={reviewTone(selected.status === "failed" ? "rejected" : selected.reviewStatus)}>
                  {selected.status === "failed" ? "Failed draft" : selected.reviewStatus.replaceAll("_", " ")}
                </Badge>
              </div>

              {selected.status === "failed" ? (
                <EmptyState description="Generation failed. Review the server provider configuration and try again." icon={ShieldAlert} title="No usable output" />
              ) : (
                <div
                  className={`ai-draft ai-draft--markdown ai-draft--${selected.reviewStatus}`}
                  dangerouslySetInnerHTML={{ __html: md.render(draftText(selected)) }}
                />
              )}

              {selected.outputPayload?.version === 1 && selected.outputPayload.evidence?.length ? (
                <details className="ai-evidence">
                  <summary>{selected.outputPayload.evidence.length} categorized workspace evidence records</summary>
                  {Object.entries(
                    selected.outputPayload.evidence.reduce((/** @type {Record<string, any[]>} */ acc, /** @type {any} */ row) => {
                      const cat = row.category || "Workspace Evidence";
                      if (!acc[cat]) acc[cat] = [];
                      acc[cat].push(row);
                      return acc;
                    }, /** @type {Record<string, any[]>} */ ({})),
                  ).map(([category, rows]) => (
                    <div key={category} className="ai-evidence-group">
                      <h4>{category}</h4>
                      <ul>
                        {rows.map((/** @type {any} */ row) => (
                          <li key={row.id}>
                            <strong>{row.id}: {row.label}</strong>{" "}
                            <Badge tone={row.verified === false ? "warning" : "info"}>
                              {row.verified === false ? "Manual watchlist (unverified)" : "Verified workspace record"}
                            </Badge>
                            <div>{row.value}</div>
                          </li>
                        ))}
                      </ul>
                    </div>
                  ))}
                </details>
              ) : null}

              {canReview && selected.status === "completed" && selected.reviewStatus === "pending" ? (
                <div className="ai-review-actions">
                  <Button icon={Check} onClick={() => review("approved")}>Approve for internal use</Button>
                  <Button icon={X} onClick={() => review("rejected")} variant="danger">Reject draft</Button>
                </div>
              ) : null}

              {selected.reviewStatus === "approved" ? (
                <p className="ai-safe-note"><ShieldCheck size={15} /> Approved drafts remain internal. Use Reports to publish client-facing material.</p>
              ) : null}
            </Panel>
          ) : error ? (
            <Panel><ErrorState action={<Button onClick={() => run(load)}>Try again</Button>} description={error} title="AI workspace unavailable" /></Panel>
          ) : (
            <Panel><EmptyState description="Generate or select research to review it. Drafts always need human review before client delivery." icon={Sparkles} title="No draft selected" /></Panel>
          )}
        </section>
      </section>
      ) : null}
    </main>
  );
}
