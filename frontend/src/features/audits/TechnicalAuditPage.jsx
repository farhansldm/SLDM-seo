import { useEffect, useMemo, useRef, useState } from "react";
import { Activity, Download, FileSpreadsheet, FileText, Play, RefreshCw, ShieldCheck } from "lucide-react";
import { useSearchParams } from "react-router-dom";

import { Alert, Badge, Button, ContextSummary, EmptyState, ErrorState, Input, KpiCard, PageHeader, Panel, Select, Skeleton, StatusIndicator, Toolbar, VirtualizedDataTable, useToast } from "../../components/ui/index.js";
import { analyzePageSpeedInsights } from "../keywords/telemetryApi.ts";
import { countLabel, formatDateTime } from "../../lib/formatDate.js";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import { AuditSyncDrawer } from "./AuditSyncDrawer.tsx";
import { createAuditExport, downloadAuditExport, fetchAuditRun, fetchAuditRuns, resolveAuditIssue, runTechnicalAudit } from "./auditApi.js";

/** @param {any} run */
function flattenChecks(run) {
  return (run?.crawledUrls ?? []).flatMap((/** @type {any} */ url) =>
    (url.checks ?? []).map((/** @type {any} */ check) => ({
      ...check,
      pageId: check.pageId ?? url.id,
      url: url.url,
      statusCode: url.statusCode,
    })),
  );
}

/** @param {string | number | Date | null | undefined} value */
function formatDate(value) {
  return formatDateTime(value, "Not available");
}

/** @param {string} status */
function statusTone(status) {
  return status === "completed" || status === "resolved" ? "success" : status === "failed" ? "danger" : "warning";
}

/** @param {string} severity */
function severityTone(severity) {
  return severity === "critical" ? "danger" : severity === "high" || severity === "medium" ? "warning" : "info";
}

/** @param {unknown} checkType */
function groupLabel(checkType) {
  return String(checkType ?? "other").replaceAll("_", " ");
}

export function TechnicalAuditPage() {
  const { refreshClients, refreshWebsites, selectedWebsite, websiteId } = useWorkspace();
  const { notify } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const [runs, setRuns] = useState(/** @type {any[]} */ ([]));
  const [selected, setSelected] = useState(/** @type {any} */ (null));
  const [error, setError] = useState("");
  const [isLoading, setIsLoading] = useState(false);
  const [severity, setSeverityState] = useState(() => searchParams.get("severity") || "all");
  const [repairStatus, setRepairStatusState] = useState(() => searchParams.get("repair") || "open");
  const [groupBy, setGroupByState] = useState(() => searchParams.get("groupBy") || "severity");
  const [page, setPage] = useState(1);
  const [progress, setProgress] = useState("");
  const [jobState, setJobState] = useState(/** @type {any} */ (null));
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [psiUrl, setPsiUrl] = useState("");
  const [psiReport, setPsiReport] = useState(/** @type {any} */ (null));
  const [psiError, setPsiError] = useState("");
  const [psiLoading, setPsiLoading] = useState(false);
  const activeWebsiteRef = useRef(websiteId);
  const pollTokenRef = useRef(0);

  /** @param {string} next */
  function setSeverity(next) {
    setSeverityState(next);
    setSearchParams((prev) => {
      const u = new URLSearchParams(prev);
      if (next && next !== "all") u.set("severity", next); else u.delete("severity");
      return u;
    }, { replace: true });
  }

  /** @param {string} next */
  function setRepairStatus(next) {
    setRepairStatusState(next);
    setSearchParams((prev) => {
      const u = new URLSearchParams(prev);
      if (next && next !== "open") u.set("repair", next); else u.delete("repair");
      return u;
    }, { replace: true });
  }

  /** @param {string} next */
  function setGroupBy(next) {
    setGroupByState(next);
    setSearchParams((prev) => {
      const u = new URLSearchParams(prev);
      if (next && next !== "severity") u.set("groupBy", next); else u.delete("groupBy");
      return u;
    }, { replace: true });
  }

  /** @param {() => Promise<void>} callback */
  async function action(callback) {
    setError("");
    setIsLoading(true);
    try { await callback(); } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Audit request failed"); } finally { setIsLoading(false); setProgress(""); }
  }

  /**
   * @param {string} crawlRunId
   * @param {number} [nextPage]
   */
  async function openRun(crawlRunId, nextPage = 1) {
    const detail = await fetchAuditRun({ crawlRunId, page: nextPage, limit: 25 });
    setPage(nextPage);
    setSelected(detail);
    setJobState(detail.job ?? detail.run?.job ?? null);
  }

  async function loadRuns(openLatest = false) {
    if (!websiteId) throw new Error("Select a project from the workspace header first");
    const response = await fetchAuditRuns({ projectId: websiteId });
    setRuns(response.runs);
    if (openLatest && response.runs[0]) await openRun(response.runs[0].id, 1);
  }

  useEffect(() => {
    activeWebsiteRef.current = websiteId;
    pollTokenRef.current += 1;
    let active = true;
    const timeout = window.setTimeout(async () => {
      setError(""); setSelected(null); setRuns([]); setJobState(null); setPage(1);
      setDrawerOpen(false); setPsiReport(null); setPsiError(""); setPsiLoading(false);
      setPsiUrl(selectedWebsite?.domain ? `https://${String(selectedWebsite.domain).replace(/^https?:\/\//i, "")}/` : "");
      if (!websiteId) return;
      setIsLoading(true); setProgress("Loading audit history");
      try {
        const response = await fetchAuditRuns({ projectId: websiteId });
        if (!active || activeWebsiteRef.current !== websiteId) return;
        setRuns(response.runs);
        if (response.runs[0]) {
          const detail = await fetchAuditRun({ crawlRunId: response.runs[0].id, page: 1, limit: 25 });
          if (active && activeWebsiteRef.current === websiteId) {
            setSelected(detail);
            setJobState(detail.job ?? detail.run?.job ?? null);
          }
        }
      } catch (requestError) { if (active && activeWebsiteRef.current === websiteId) setError(requestError instanceof Error ? requestError.message : "Failed to load audit runs"); } finally { if (active && activeWebsiteRef.current === websiteId) { setIsLoading(false); setProgress(""); } }
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [websiteId, selectedWebsite?.domain]);

  /** @param {string} crawlRunId */
  async function waitForRun(crawlRunId) {
    const startToken = pollTokenRef.current;
    const startWebsite = websiteId;
    for (let attempt = 0; attempt < 40; attempt += 1) {
      await new Promise((resolve) => window.setTimeout(resolve, 1500));
      if (pollTokenRef.current !== startToken || activeWebsiteRef.current !== startWebsite) {
        return null;
      }
      const detail = await fetchAuditRun({ crawlRunId, page: 1, limit: 25 });
      if (pollTokenRef.current !== startToken || activeWebsiteRef.current !== startWebsite) {
        return null;
      }
      setSelected(detail);
      const currentJob = detail.job ?? detail.run?.job ?? null;
      setJobState(currentJob);
      const status = detail.run?.status;
      if (status === "completed") return detail;
      if (status === "failed") {
        throw new Error(detail.run?.errorMessage || "The crawl failed. Confirm the target site is publicly reachable.");
      }
      if (currentJob) {
        setProgress(`${currentJob.progressPct}% · ${currentJob.progressMessage || `Crawling ${selectedWebsite?.domain ?? "website"}`}`);
      } else {
        setProgress(`Crawling ${selectedWebsite?.domain ?? "website"}`);
      }
    }
    return null;
  }

  async function runAudit() {
    if (!websiteId) throw new Error("Select a project from the workspace header first");
    setDrawerOpen(true);
    setProgress(`Queueing ${selectedWebsite?.domain ?? "website"}`);
    let response;
    try {
      response = await runTechnicalAudit({ projectId: websiteId });
      setJobState(response.job ?? null);
    } catch (err) {
      await loadRuns(false).catch(() => {});
      throw err;
    }
    if (response.queued) {
      setProgress("0% · Queued for worker");
      const completed = await waitForRun(response.crawlRun.id);
      if (completed) { setSelected(completed); notify("Technical audit completed", "success"); }
      else notify("Audit is still queued — verify the every-minute cPanel cron (* * * * *) and click Refresh history.", "info");
    } else { setSelected(response); notify("Technical audit completed", "success"); }
    await Promise.all([loadRuns(false), refreshWebsites(), refreshClients()]);
  }

  /**
   * @param {string} pageId
   * @param {string} issueId
   * @param {boolean} resolved
   */
  async function setResolution(pageId, issueId, resolved) {
    const crawlRunId = selected?.run?.id ?? selected?.crawlRun?.id;
    if (!crawlRunId || !pageId || !issueId) return;
    const detail = await resolveAuditIssue({ auditRunId: crawlRunId, pageId, issueId, resolved });
    setSelected(detail);
    if (resolved) setRepairStatus("all");
    await Promise.all([
      loadRuns(false),
      refreshWebsites(),
      refreshClients(),
    ]);
    notify(resolved ? "Issue marked resolved" : "Issue reopened", "success");
  }

  /** @param {"csv" | "html" | "pdf"} format */
  async function handleExport(format) {
    const crawlRunId = selected?.run?.id ?? selected?.crawlRun?.id;
    if (!crawlRunId) return;
    const { export: exp } = await createAuditExport({ auditRunId: crawlRunId, format });
    await downloadAuditExport(exp.id, exp.fileName);
    notify(`Exported ${exp.fileName}`, "success");
  }

  const activeRun = selected?.run ?? selected?.crawlRun;
  /** @type {any[]} */
  const checks = useMemo(() => flattenChecks(activeRun), [activeRun]);
  /** @type {any[]} */
  const visibleChecks = useMemo(() => checks.filter((check) => {
    const severityMatch = severity === "all" || check.severity === severity;
    const isResolved = check.status === "resolved";
    const isPassing = check.status === "pass" || check.severity === "info";
    const repairMatch = repairStatus === "all"
      || (repairStatus === "open" && !isResolved && !isPassing)
      || (repairStatus === "resolved" && isResolved);
    return severityMatch && repairMatch;
  }), [checks, repairStatus, severity]);

  const groupedChecks = useMemo(() => {
    /** @type {Map<string, any[]>} */
    const groups = new Map();
    visibleChecks.forEach((check) => {
      const key = groupBy === "type" ? groupLabel(check.checkType) : String(check.severity ?? "info");
      const list = groups.get(key) ?? [];
      list.push(check);
      groups.set(key, list);
    });
    const order = groupBy === "severity" ? ["critical", "high", "medium", "low", "info"] : [...groups.keys()].sort();
    return order.filter((key) => groups.has(key)).map((key) => ({ key, checks: groups.get(key) ?? [] }));
  }, [groupBy, visibleChecks]);

  const columns = [
    { key: "severity", label: "Severity", render: (/** @type {any} */ check) => <Badge tone={severityTone(check.severity)}>{check.severity}</Badge> },
    { key: "checkType", label: "Issue", render: (/** @type {any} */ check) => groupLabel(check.checkType) },
    { key: "url", label: "URL", render: (/** @type {any} */ check) => <span className="audit-url" title={check.url}>{check.url}</span> },
    { key: "status", label: "Repair status", render: (/** @type {any} */ check) => <StatusIndicator label={check.status === "resolved" ? "Resolved" : "Needs repair"} status={statusTone(check.status)} /> },
    { key: "recommendation", label: "Recommendation" },
    {
      key: "actions",
      label: "Actions",
      render: (/** @type {any} */ check) => (
        <div className="audit-row-actions">
          <Button disabled={!check.id || !check.pageId} onClick={() => action(() => setResolution(check.pageId, check.id, check.status !== "resolved"))} size="sm" variant="secondary">
            {check.status === "resolved" ? "Reopen" : "Resolve"}
          </Button>
        </div>
      ),
    },
  ];

  return (
    <main className="page-shell audit-page">
      <PageHeader description="Queue SSRF-hardened crawls, inspect rendered pixel widths & schema, and export private audit reports." eyebrow="Technical health" title="Site audits" />

      <Panel description="Lab scores from PageSpeed Insights for one URL on the active project." title="PageSpeed check">
        <form className="ui-form-stack" onSubmit={async (event) => {
          event.preventDefault();
          setPsiError("");
          if (!websiteId) {
            setPsiError("Select a project from the workspace header first");
            return;
          }
          setPsiLoading(true);
          try {
            const report = await analyzePageSpeedInsights({ url: psiUrl, strategies: ["mobile"] });
            setPsiReport(report);
            notify("PageSpeed report ready", "success");
          } catch (requestError) {
            setPsiError(requestError instanceof Error ? requestError.message : "PageSpeed check failed");
          } finally {
            setPsiLoading(false);
          }
        }}>
          {psiError ? <Alert tone="warning" title="PageSpeed check unavailable">{psiError}</Alert> : null}
          <Input label="Page URL" onChange={(/** @type {any} */ e) => setPsiUrl(e.target.value)} placeholder="https://example.com/" required type="url" value={psiUrl} />
          <Button disabled={psiLoading || !websiteId} type="submit">{psiLoading ? "Checking..." : "Run PageSpeed"}</Button>
        </form>
        {psiReport?.strategies?.mobile ? (
          <p>Mobile performance {psiReport.strategies.mobile.lighthouse.performanceScore ?? "—"} · SEO {psiReport.strategies.mobile.lighthouse.seoScore ?? "—"}</p>
        ) : null}
      </Panel>

      <Toolbar label="Audit controls">
        <ContextSummary label="Active website" value={selectedWebsite?.domain ?? "Select a project from the header"} />
        <Button disabled={isLoading || !websiteId} icon={RefreshCw} onClick={() => action(() => loadRuns(true))} variant="secondary">Refresh history</Button>
        {activeRun?.id ? (
          <>
            <Button icon={Activity} onClick={() => setDrawerOpen(true)} size="sm" variant="secondary">Progress drawer</Button>
            <Button disabled={isLoading || activeRun.status !== "completed"} icon={FileSpreadsheet} onClick={() => action(() => handleExport("csv"))} size="sm" title={activeRun.status !== "completed" ? "Available once audit completes" : undefined} variant="secondary">Export CSV</Button>
            <Button disabled={isLoading || activeRun.status !== "completed"} icon={FileText} onClick={() => action(() => handleExport("html"))} size="sm" title={activeRun.status !== "completed" ? "Available once audit completes" : undefined} variant="secondary">HTML Report</Button>
            <Button disabled={isLoading || activeRun.status !== "completed"} icon={Download} onClick={() => action(() => handleExport("pdf"))} size="sm" title={activeRun.status !== "completed" ? "Available once audit completes" : undefined}>PDF Report</Button>
          </>
        ) : null}
        <Button disabled={isLoading || !websiteId} icon={Play} onClick={() => action(runAudit)}>{progress || "Run live audit"}</Button>
      </Toolbar>

      {jobState && (jobState.status === "pending" || jobState.status === "processing") ? (
        <Alert tone="info" title={`Job ${jobState.status} (${jobState.progressPct}%)`}>
          {jobState.progressMessage || "Waiting for cPanel queue worker."} {jobState.status === "pending" ? "Exports (CSV, HTML, PDF) unlock automatically once the audit finishes." : ""}
        </Alert>
      ) : null}

      {!websiteId ? <Panel><EmptyState description="Choose a website in the workspace header before running technical audits." icon={ShieldCheck} title="Select a website" /></Panel> : null}
      {error ? <Alert tone="error" title="Audit request failed">{error}</Alert> : null}

      {activeRun ? (
        <section className="audit-run-meta">
          <StatusIndicator label={activeRun.status} status={statusTone(activeRun.status)} />
          <Badge tone={activeRun.source === "live" ? "success" : "warning"}>{activeRun.source === "live" ? "Live crawl" : "Demo crawl"}</Badge>
          <span>{countLabel(activeRun.totalUrls ?? 0, "page")}</span>
          <span>{formatDate(activeRun.completedAt ?? activeRun.startedAt)}</span>
          {activeRun.diagnostics?.robotsTxtFound != null ? (
            <span>robots.txt {activeRun.diagnostics.robotsTxtFound ? (activeRun.diagnostics.robotsDisallowAll ? "blocks all" : "ok") : "missing"}</span>
          ) : null}
          {activeRun.diagnostics?.sitemapUrlCount != null ? (
            <span>{activeRun.diagnostics.sitemapUrlCount} sitemap URLs</span>
          ) : null}
          {activeRun.diagnostics?.schemaTypesFound?.length ? (
            <span>Schema: {activeRun.diagnostics.schemaTypesFound.join(", ")}</span>
          ) : null}
          {activeRun.diagnostics?.pageSpeed && !activeRun.diagnostics.pageSpeed.error ? (
            <span>Lighthouse SEO {activeRun.diagnostics.pageSpeed.seoScore ?? "-"} · Perf {activeRun.diagnostics.pageSpeed.performanceScore ?? "-"}</span>
          ) : null}
        </section>
      ) : null}

      {activeRun?.status === "failed" && activeRun.errorMessage ? (
        <Alert tone="error" title="Crawl interrupted">{activeRun.errorMessage}</Alert>
      ) : null}

      <section className="audit-summary">
        {isLoading && !selected ? Array.from({ length: 6 }, (_, index) => <Skeleton key={index} lines={2} />) : ["score", "total", "critical", "high", "medium", "low"].map((key) => (
          <KpiCard key={key} label={key === "score" ? "Health score" : key} value={key === "score" ? selected?.summary?.score ?? "-" : selected?.summary?.checks?.[key] ?? 0} />
        ))}
      </section>

      {selected?.comparison ? (
        <section className="comparison-strip">
          <strong>Compared with previous crawl</strong>
          <span>Score {selected.comparison.scoreDelta > 0 ? "+" : ""}{selected.comparison.scoreDelta}</span>
          <span>Issues {selected.comparison.issueDelta > 0 ? "+" : ""}{selected.comparison.issueDelta}</span>
          <span>Critical {selected.comparison.criticalDelta > 0 ? "+" : ""}{selected.comparison.criticalDelta}</span>
        </section>
      ) : null}

      {activeRun?.crawledUrls?.length ? (
        <Panel description="These are the signals read from the crawled pages, including checks that passed." title="Signals read">
          <div className="record-list">
            {activeRun.crawledUrls.map((/** @type {any} */ url) => (
              <div key={url.id ?? url.url}>
                <span>
                  <strong>{url.url}</strong>
                  <small>
                    HTTP {url.statusCode ?? "—"} · Title {url.title ? `${url.title} (${url.titlePixelWidth ?? 0}px)` : "not found"} · Meta {url.metaDescription ? `${url.metaPixelWidth ?? 0}px` : "not found"} · H1 {url.h1 || (url.isClientRendered || url.signals?.isClientRendered ? "JS-rendered (SPA)" : "not found")} · Words {url.wordCount ?? 0} · Canonical {url.canonicalStatus ?? "missing"} · Schema {url.schemaTypes?.length ? url.schemaTypes.join(", ") : "none"} · Load {url.loadTimeMs != null ? `${url.loadTimeMs} ms` : "—"}
                  </small>
                </span>
              </div>
            ))}
          </div>
          {selected?.pagination && selected.pagination.totalPages > 1 ? (
            <div className="audit-row-actions" style={{ marginTop: "12px" }}>
              <Button disabled={page <= 1 || isLoading} onClick={() => action(() => openRun(activeRun.id, page - 1))} size="sm" variant="secondary">Previous</Button>
              <span>Page {page} of {selected.pagination.totalPages} ({selected.pagination.totalItems} pages)</span>
              <Button disabled={page >= selected.pagination.totalPages || isLoading} onClick={() => action(() => openRun(activeRun.id, page + 1))} size="sm" variant="secondary">Next</Button>
            </div>
          ) : null}
        </Panel>
      ) : null}

      <section className="audit-layout">
        <Panel className="audit-history" title="Crawl history">
          {isLoading && !runs.length ? <Skeleton lines={5} /> : !runs.length ? (
            <EmptyState description="Run the first crawl to establish this website's technical baseline." icon={ShieldCheck} title="No audits yet" />
          ) : runs.map((run) => (
            <button className={activeRun?.id === run.id ? "active" : ""} key={run.id} onClick={() => action(() => openRun(run.id))} type="button">
              <strong>{formatDate(run.completedAt)}</strong>
              <span>{countLabel(run.totalUrls ?? 0, "page")} · {countLabel(run.checks?.total ?? 0, "issue")} · score {run.score ?? "pending"}</span>
              <small>{run.source === "live" ? "Live" : "Demo"} · {run.status}</small>
            </button>
          ))}
        </Panel>

        <Panel
          actions={(
            <div className="audit-filters">
              <Select aria-label="Filter audit issues by severity" onChange={(/** @type {any} */ event) => setSeverity(event.target.value)} value={severity}>
                <option value="all">All severities</option>
                <option value="critical">Critical</option>
                <option value="high">High</option>
                <option value="medium">Medium</option>
                <option value="low">Low</option>
                <option value="info">Passed / Info</option>
              </Select>
              <Select aria-label="Filter by repair status" onChange={(/** @type {any} */ event) => setRepairStatus(event.target.value)} value={repairStatus}>
                <option value="open">Needs repair</option>
                <option value="resolved">Resolved</option>
                <option value="all">All statuses</option>
              </Select>
              <Select aria-label="Group issues" onChange={(/** @type {any} */ event) => setGroupBy(event.target.value)} value={groupBy}>
                <option value="severity">Group by severity</option>
                <option value="type">Group by issue type</option>
              </Select>
            </div>
          )}
          className="audit-issues"
          description={`${countLabel(visibleChecks.length, "issue")} in this view. Resolved issues stay listed when repair status is All statuses.`}
          title="Issues"
        >
          {isLoading && !selected ? <Skeleton lines={6} /> : error && !selected ? (
            <ErrorState action={<Button onClick={() => action(() => loadRuns(true))}>Try again</Button>} description={error} title="Audits unavailable" />
          ) : !groupedChecks.length ? (
            <EmptyState description="Run an audit or change the filters to review findings." title="No matching issues" />
          ) : groupedChecks.map((group) => (
            <section className="audit-issue-group" key={group.key}>
              <header>
                <h3>{group.key}</h3>
                <Badge tone={groupBy === "severity" ? severityTone(group.key) : "neutral"}>{group.checks.length}</Badge>
              </header>
              <VirtualizedDataTable
                caption={`${group.key} issues`}
                columns={columns}
                rowKey={(/** @type {any} */ check) => check.id ?? `${check.url}-${check.checkType}`}
                rows={group.checks}
                searchable
                searchPlaceholder={`Filter ${group.key} issues by URL or rule...`}
                urlSyncKey="audit"
              />
            </section>
          ))}
        </Panel>
      </section>

      <AuditSyncDrawer
        auditRunId={activeRun?.id}
        crawledCount={activeRun?.totalUrls ?? activeRun?.crawledUrls?.length ?? 0}
        domain={selectedWebsite?.domain}
        isExporting={isLoading}
        job={jobState}
        onClose={() => setDrawerOpen(false)}
        onExport={(format) => action(() => handleExport(format))}
        onRefresh={activeRun?.id ? () => action(() => openRun(activeRun.id, page)) : undefined}
        open={drawerOpen}
        runStatus={activeRun?.status}
        totalIssues={checks.length}
      />
    </main>
  );
}
