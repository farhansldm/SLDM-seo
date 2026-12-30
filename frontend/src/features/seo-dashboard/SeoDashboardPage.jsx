import { useEffect, useMemo, useState } from "react";
import { ArrowDownRight, ArrowRight, ArrowUpRight, Link2, Radar, RefreshCw, Upload } from "lucide-react";
import { Link } from "react-router-dom";
import { Bar, BarChart, CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";

import { Alert, Badge, Button, ContextSummary, Dialog, EmptyState, ErrorState, KpiCard, PageHeader, Panel, Select, Skeleton, StatusIndicator, Tabs, Textarea, Toolbar, VirtualizedDataTable, useToast } from "../../components/ui/index.js";
import { formatDate, formatDateTime } from "../../lib/formatDate.js";
import { performanceDataLabel } from "../../lib/workspaceLabels.js";
import { displaySeoScore } from "../../shared/seoDisplay.js";
import { fetchProjectGscSnapshots, queueProjectGscSync } from "../keywords/telemetryApi.ts";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import { fetchSeoDashboard, importBacklinks, importSeoMetrics } from "./seoDashboardApi.js";

const viewTabs = [
  { value: "overview", label: "Overview" },
  { value: "keywords", label: "Keywords" },
  { value: "competitors", label: "Competitors" },
  { value: "backlinks", label: "Backlinks" },
];

/** @param {string | number | Date | null | undefined} value */
function formatStamp(value) {
  return formatDateTime(value, "Not synced");
}

/** @param {unknown} value */
function percent(value) {
  return value == null ? "Not available" : `${Math.round(Number(value) * 1000) / 10}%`;
}

/** @param {string | number | Date | null | undefined} value */
function shortDate(value) {
  return formatDate(value);
}

/** @param {any} props */
function ChartTooltip({ active, payload, label }) {
  if (!active || !payload?.length) return null;
  return (
    <div className="chart-tooltip">
      <strong>{label}</strong>
      {payload.map((/** @type {any} */ item) => <span key={item.dataKey}>{item.name}: {item.value}</span>)}
    </div>
  );
}

/** @param {{ value: number | null | undefined }} props */
function ChangeCell({ value }) {
  if (value == null) return <span className="metric-neutral">—</span>;
  if (value > 0) return <span className="metric-positive"><ArrowUpRight size={14} />+{value}</span>;
  if (value < 0) return <span className="metric-negative"><ArrowDownRight size={14} />{value}</span>;
  return <span className="metric-neutral">0</span>;
}

export function SeoDashboardPage() {
  const { selectedWebsite, websiteId } = useWorkspace();
  const { notify } = useToast();
  const [dashboard, setDashboard] = useState(/** @type {any} */ (null));
  const [gscRows, setGscRows] = useState(/** @type {any[]} */ ([]));
  const [activeTab, setActiveTab] = useState("overview");
  const [range, setRange] = useState("30");
  const [error, setError] = useState("");
  const [isLoading, setIsLoading] = useState(false);
  const [importKind, setImportKind] = useState("");
  const [csvText, setCsvText] = useState("");
  const [importError, setImportError] = useState("");

  async function loadDashboard() {
    if (!websiteId) return;
    setError("");
    setIsLoading(true);
    try {
      const [dashRes, gscRes] = await Promise.all([
        fetchSeoDashboard({ websiteId }),
        fetchProjectGscSnapshots(websiteId, 1000).catch(() => ({ snapshots: [] })),
      ]);
      setDashboard(dashRes);
      setGscRows(gscRes.snapshots ?? []);
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Failed to load SEO dashboard");
      setDashboard(null);
    } finally {
      setIsLoading(false);
    }
  }

  useEffect(() => {
    let active = true;
    const timeout = window.setTimeout(async () => {
      setDashboard(null);
      setGscRows([]);
      setError("");
      if (!websiteId) return;
      setIsLoading(true);
      try {
        const [response, gscRes] = await Promise.all([
          fetchSeoDashboard({ websiteId }),
          fetchProjectGscSnapshots(websiteId, 1000).catch(() => ({ snapshots: [] })),
        ]);
        if (active) {
          setDashboard(response);
          setGscRows(gscRes.snapshots ?? []);
        }
      } catch (requestError) {
        if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load SEO dashboard");
      } finally {
        if (active) setIsLoading(false);
      }
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
  }, [websiteId]);

  const traffic = useMemo(() => {
    const rows = dashboard?.trends?.traffic ?? [];
    if (range === "all") return rows.map((/** @type {any} */ row) => ({ ...row, date: shortDate(row.date) }));
    return rows.slice(-Number(range)).map((/** @type {any} */ row) => ({ ...row, date: shortDate(row.date) }));
  }, [dashboard, range]);

  const ranking = useMemo(() => {
    const rows = dashboard?.trends?.ranking ?? [];
    if (range === "all") return rows.map((/** @type {any} */ row) => ({ ...row, date: shortDate(row.date) }));
    return rows.slice(-Number(range)).map((/** @type {any} */ row) => ({ ...row, date: shortDate(row.date) }));
  }, [dashboard, range]);

  const movement = useMemo(() => {
    const rows = dashboard?.trends?.keywordMovement ?? [];
    if (range === "all") return rows.map((/** @type {any} */ row) => ({ ...row, date: shortDate(row.date) }));
    return rows.slice(-Number(range)).map((/** @type {any} */ row) => ({ ...row, date: shortDate(row.date) }));
  }, [dashboard, range]);

  const kpis = dashboard?.kpis;
  const keywordColumns = [
    { key: "keyword", label: "Keyword" },
    { key: "position", label: "Position" },
    { key: "change", label: "Change", render: (/** @type {any} */ row) => <ChangeCell value={row.change} /> },
  ];
  const pageColumns = [
    { key: "url", label: "Page", render: (/** @type {any} */ row) => <span className="audit-url" title={row.url}>{row.url}</span> },
    { key: "organicTraffic", label: "Traffic" },
    { key: "clicks", label: "Clicks" },
    { key: "impressions", label: "Impressions" },
  ];
  const competitorColumns = [
    { key: "name", label: "Competitor", render: (/** @type {any} */ row) => <span><strong>{row.name}</strong><small className="seo-subline">{row.domain}</small></span> },
    { key: "priority", label: "Priority", render: (/** @type {any} */ row) => <Badge tone={row.priority === "high" ? "danger" : row.priority === "medium" ? "warning" : "neutral"}>{row.priority}</Badge> },
    { key: "status", label: "Data status", render: (/** @type {any} */ row) => <Badge tone={row.isManualOnly ? "warning" : "success"}>{row.isManualOnly ? "Manual watchlist (unverified)" : `${row.keywordCount} measured terms`}</Badge> },
    {
      key: "share",
      label: "Share of voice",
      render: (/** @type {any} */ row) => {
        const match = dashboard?.shareOfVoice?.find((/** @type {any} */ item) => item.domain === row.domain);
        return match ? `${match.share}%` : "Not measured";
      },
    },
  ];
  const backlinkColumns = [
    { key: "sourceUrl", label: "Source", render: (/** @type {any} */ row) => <span className="audit-url" title={row.sourceUrl}>{row.sourceUrl}</span> },
    { key: "anchorText", label: "Anchor", render: (/** @type {any} */ row) => row.anchorText || "—" },
    { key: "domainAuthority", label: "DA", render: (/** @type {any} */ row) => row.domainAuthority ?? "—" },
    { key: "isDofollow", label: "Type", render: (/** @type {any} */ row) => <Badge tone={row.isDofollow ? "success" : "neutral"}>{row.isDofollow ? "Dofollow" : "Nofollow"}</Badge> },
    { key: "discoveredAt", label: "Found", render: (/** @type {any} */ row) => formatDate(row.discoveredAt, "—") },
  ];

  const gscColumns = [
    { key: "snapshotDate", label: "Date", sortValue: (/** @type {any} */ row) => row.snapshotDate ?? "" },
    { key: "queryText", label: "Query", sortValue: (/** @type {any} */ row) => String(row.queryText ?? "").toLowerCase() },
    { key: "pageUrl", label: "Page URL", render: (/** @type {any} */ row) => <span className="audit-url" title={row.pageUrl}>{row.pageUrl}</span> },
    { key: "clicks", label: "Clicks", sortValue: (/** @type {any} */ row) => Number(row.clicks ?? 0) },
    { key: "impressions", label: "Impressions", sortValue: (/** @type {any} */ row) => Number(row.impressions ?? 0) },
    { key: "ctr", label: "CTR", sortValue: (/** @type {any} */ row) => Number(row.ctr ?? 0), render: (/** @type {any} */ row) => `${Math.round(Number(row.ctr ?? 0) * 1000) / 10}%` },
    { key: "avgPosition", label: "Position", sortValue: (/** @type {any} */ row) => Number(row.avgPosition ?? 0) },
  ];

  async function triggerGscSync() {
    if (!websiteId) return;
    setError("");
    setIsLoading(true);
    try {
      const queued = await queueProjectGscSync(websiteId);
      notify(`Queued 28-day GSC sync (${queued.startDate} to ${queued.endDate})`, "success");
    } catch (reqErr) {
      setError(reqErr instanceof Error ? reqErr.message : "Failed to queue GSC sync");
    } finally {
      setIsLoading(false);
    }
  }

  return (
    <main className="page-shell seo-page">
      <PageHeader
        actions={(
          <div className="ui-page-header__actions">
            {dashboard?.audience !== "client" ? (
              <>
                <Button disabled={!websiteId || isLoading} icon={RefreshCw} onClick={triggerGscSync} variant="secondary">Sync GSC API</Button>
                <Button disabled={!websiteId || isLoading} icon={Upload} onClick={() => { setCsvText(""); setImportError(""); setImportKind("metrics"); }} variant="secondary">Import GSC / GA4 CSV</Button>
              </>
            ) : null}
            <Button disabled={!websiteId || isLoading} icon={RefreshCw} onClick={loadDashboard} variant="secondary">Refresh</Button>
          </div>
        )}
        description="Review traffic, visibility, rankings, and competitive share of voice for the active website."
        eyebrow="Performance intelligence"
        title="SEO performance"
      />

      <Toolbar label="SEO dashboard controls">
        <ContextSummary label="Active website" value={selectedWebsite?.domain ?? "Select a website from the header"} />
        <Select aria-label="Chart date range" onChange={(/** @type {any} */ event) => setRange(event.target.value)} value={range}>
          <option value="14">Last 14 days</option>
          <option value="30">Last 30 days</option>
          <option value="90">Last 90 days</option>
          <option value="all">All available</option>
        </Select>
        <Link className="panel-link" to="/keywords">Open keywords <ArrowRight size={14} /></Link>
        <Link className="panel-link" to="/audits">Open audits <ArrowRight size={14} /></Link>
      </Toolbar>

      {!websiteId ? <Panel><EmptyState description="Choose a website in the workspace header to load performance analytics." title="Select a website" /></Panel> : null}
      {error ? <Alert tone="error" title="SEO dashboard could not be loaded">{error}</Alert> : null}

      {isLoading && !dashboard ? <section className="seo-kpis">{Array.from({ length: 8 }, (_, index) => <Skeleton key={index} lines={2} />)}</section> : null}

      {dashboard ? (
        <>
          <section aria-label="Data freshness" className="freshness-strip">
            <strong>{dashboard.website.domain}</strong>
            <span>{dashboard.client.companyName}</span>
            <StatusIndicator label={performanceDataLabel(dashboard.freshness)} status={dashboard.freshness.mode === "live" ? "success" : "warning"} />
            <StatusIndicator label={dashboard.gscConnected ? "GSC connected" : "GSC not connected"} status={dashboard.gscConnected ? "success" : "warning"} />
            {!dashboard.gscConnected && dashboard.audience !== "client" ? <Link className="panel-link" to="/websites">Connect GSC</Link> : null}
            {dashboard.freshness.lastUpdatedAt ? <span>Updated {formatStamp(dashboard.freshness.lastUpdatedAt)}</span> : null}
            <Badge tone={dashboard.audience === "client" ? "info" : "neutral"}>{dashboard.audience === "client" ? "Client-safe view" : "Internal view"}</Badge>
          </section>

          <section aria-label="SEO key metrics" className="seo-kpis">
            <KpiCard label="Organic traffic" value={kpis.organicTraffic == null ? "Not available" : new Intl.NumberFormat().format(kpis.organicTraffic)} />
            <KpiCard label="Clicks" value={kpis.clicks == null ? "Not available" : new Intl.NumberFormat().format(kpis.clicks)} />
            <KpiCard label="Impressions" value={kpis.impressions == null ? "Not available" : new Intl.NumberFormat().format(kpis.impressions)} />
            <KpiCard label="CTR" value={percent(kpis.ctr)} />
            <KpiCard label="Avg position" value={kpis.averagePosition || "—"} />
            <KpiCard label="SEO score" value={displaySeoScore(kpis.seoScore, selectedWebsite)} />
            <KpiCard change={`${kpis.rankingMovement.improved} up · ${kpis.rankingMovement.declined} down`} changeTone={kpis.rankingMovement.declined > kpis.rankingMovement.improved ? "negative" : "positive"} label="Top 10 keywords" value={kpis.rankingMovement.top10} />
            <KpiCard change={`${kpis.tasks.overdue} overdue`} changeTone={kpis.tasks.overdue ? "negative" : "positive"} label="Open tasks" value={kpis.tasks.open} />
          </section>

          <Tabs active={activeTab} ariaLabel="SEO research views" items={viewTabs} onChange={setActiveTab} />

          {dashboard.liveReadings ? (
            <Panel description={`Measured from the live crawl on ${formatStamp(dashboard.liveReadings.auditedAt)}. Search Console traffic stays separate until that property is connected.`} title="Live page readings">
              <div className="record-list">
                <div><span><strong>{dashboard.liveReadings.pagesCrawled} pages</strong><small>Health score {dashboard.liveReadings.healthScore ?? "Not scored"}</small></span></div>
                {(dashboard.liveReadings.pages ?? []).map((/** @type {any} */ page) => (
                  <div key={page.url}><span><strong>{page.url}</strong><small>HTTP {page.statusCode} · {page.title ?? "No title"} · H1 {page.h1 || (page.isClientRendered ? "JS-rendered (SPA)" : "not found")} · {page.wordCount} words · canonical {page.canonicalStatus}</small></span></div>
                ))}
              </div>
            </Panel>
          ) : null}

          {activeTab === "overview" ? (
            <section className="seo-grid">
              <Panel title="Traffic trend">
                {traffic.length ? (
                  <div className="ui-chart">
                  <ResponsiveContainer height={240} width="100%">
                    <LineChart data={traffic}>
                      <CartesianGrid strokeDasharray="3 3" stroke="var(--color-divider)" />
                      <XAxis dataKey="date" />
                      <YAxis />
                      <Tooltip content={<ChartTooltip />} />
                      <Line dataKey="organicTraffic" name="Organic traffic" stroke="var(--chart-1)" strokeWidth={2} />
                      <Line dataKey="clicks" name="Clicks" stroke="var(--chart-3)" strokeWidth={2} />
                    </LineChart>
                  </ResponsiveContainer>
                  </div>
                ) : <EmptyState description="Traffic history appears after page metrics are recorded." title="No traffic data" />}
              </Panel>

              <Panel title="Keyword movement">
                {movement.length ? (
                  <div className="ui-chart">
                  <ResponsiveContainer height={240} width="100%">
                    <BarChart data={movement}>
                      <CartesianGrid strokeDasharray="3 3" stroke="var(--color-divider)" />
                      <XAxis dataKey="date" />
                      <YAxis allowDecimals={false} />
                      <Tooltip content={<ChartTooltip />} />
                      <Bar dataKey="improved" fill="var(--chart-3)" name="Improved" />
                      <Bar dataKey="declined" fill="var(--color-danger)" name="Declined" />
                      <Bar dataKey="unchanged" fill="var(--color-text-muted)" name="Stable" />
                    </BarChart>
                  </ResponsiveContainer>
                  </div>
                ) : <EmptyState description="Movement trends appear after ranking history is available." title="No movement data" />}
              </Panel>

              <Panel title="Average ranking">
                {ranking.length ? (
                  <div className="ui-chart">
                  <ResponsiveContainer height={240} width="100%">
                    <LineChart data={ranking}>
                      <CartesianGrid strokeDasharray="3 3" stroke="var(--color-divider)" />
                      <XAxis dataKey="date" />
                      <YAxis reversed />
                      <Tooltip content={<ChartTooltip />} />
                      <Line dataKey="averagePosition" name="Average position" stroke="var(--color-warning)" strokeWidth={2} />
                    </LineChart>
                  </ResponsiveContainer>
                  </div>
                ) : <EmptyState description="Average ranking appears after keyword measurements are recorded." title="No ranking trend" />}
              </Panel>

              <Panel title="Share of voice">
                {dashboard.shareOfVoice?.length ? (
                  <div className="ui-chart">
                  <ResponsiveContainer height={240} width="100%">
                    <BarChart data={dashboard.shareOfVoice}>
                      <CartesianGrid strokeDasharray="3 3" stroke="var(--color-divider)" />
                      <XAxis dataKey="name" />
                      <YAxis />
                      <Tooltip content={<ChartTooltip />} />
                      <Bar dataKey="share" fill="var(--chart-3)" name="Share %" />
                    </BarChart>
                  </ResponsiveContainer>
                  </div>
                ) : <EmptyState description="Connect measured rankings and add competitors to measure comparative visibility." icon={Radar} title="No share of voice yet" />}
              </Panel>
            </section>
          ) : null}

          {activeTab === "keywords" ? (
            (() => {
              const measured = kpis.rankingMovement.measured ?? (dashboard.topKeywords?.length ?? 0);
              const trackedTotal = dashboard.trackedKeywordsCount ?? measured;
              return (
                <section className="seo-grid lower">
                  <Panel description={measured === 0 && trackedTotal > 0 ? `${trackedTotal} tracked keywords awaiting SERP check or rank CSV import` : undefined} title="Ranking summary">
                    <div className="movement-list">
                      <span>Improved <strong>{measured > 0 ? kpis.rankingMovement.improved : "—"}</strong></span>
                      <span>Declined <strong>{measured > 0 ? kpis.rankingMovement.declined : "—"}</strong></span>
                      <span>Stable <strong>{measured > 0 ? kpis.rankingMovement.unchanged : "—"}</strong></span>
                      <span>Top 3 <strong>{measured > 0 ? kpis.rankingMovement.top3 : "—"}</strong></span>
                      <span>Top 10 <strong>{measured > 0 ? kpis.rankingMovement.top10 : "—"}</strong></span>
                      <span>Top 100 <strong>{measured > 0 ? kpis.rankingMovement.top100 : "—"}</strong></span>
                    </div>
                  </Panel>
                  <Panel actions={<Link className="panel-link" to="/keywords">Manage keywords</Link>} title="Top ranking keywords">
                    <VirtualizedDataTable
                      caption="Top keywords"
                      columns={keywordColumns}
                      empty={
                        <EmptyState
                          action={<Link className="panel-link" to="/keywords">Open Tracked keywords & import ranks</Link>}
                          description={trackedTotal > 0
                            ? `${trackedTotal} keyword${trackedTotal === 1 ? " is" : "s are"} tracked on Keywords. Import real SERP positions to display top ranking positions.`
                            : "Add keywords on the Keywords page to begin tracking."}
                          title={trackedTotal > 0 ? `${trackedTotal} keywords awaiting rank checks` : "No keyword rankings"}
                        />
                      }
                      rowKey="keyword"
                      rows={dashboard.topKeywords}
                      searchable
                      searchPlaceholder="Filter ranking keywords..."
                      urlSyncKey="gscKw"
                    />
                  </Panel>
                  <Panel title="Top pages">
                    <VirtualizedDataTable caption="Top pages" columns={pageColumns} empty={<EmptyState description="Import a Search Console Pages CSV to view top pages." title="No page metrics" />} rowKey="url" rows={dashboard.topPages} searchable searchPlaceholder="Filter top pages..." urlSyncKey="gscPages" />
                  </Panel>
                  <Panel description={`${gscRows.length} synced Search Console query/page records`} title="GSC Query & Page Performance">
                    <VirtualizedDataTable
                      caption="GSC Query & Page Performance"
                      columns={gscColumns}
                      empty={<EmptyState description="Connect a Search Console property on the project and run Sync GSC API to stream query performance." title="No live GSC snapshots yet" />}
                      rowKey="id"
                      rows={gscRows}
                      searchable
                      searchPlaceholder="Filter queries or landing URLs..."
                      urlSyncKey="gsc"
                    />
                  </Panel>
                  <Panel title="Keyword distribution">
                    {(dashboard.trends.distribution ?? []).length && measured > 0 ? (
                      <ResponsiveContainer height={240} width="100%">
                        <BarChart data={dashboard.trends.distribution}>
                          <CartesianGrid strokeDasharray="3 3" stroke="var(--color-divider)" />
                          <XAxis dataKey="bucket" />
                          <YAxis allowDecimals={false} />
                          <Tooltip content={<ChartTooltip />} />
                          <Bar dataKey="count" fill="var(--chart-1)" name="Keywords" />
                        </BarChart>
                      </ResponsiveContainer>
                    ) : <EmptyState description={trackedTotal > 0 ? `${trackedTotal} keywords tracked — distribution populates once rank positions are recorded.` : "Track keywords and record rankings to see position distribution."} title="No distribution data" />}
                  </Panel>
                </section>
              );
            })()
          ) : null}

          {activeTab === "competitors" ? (
            <Panel
              actions={<Link className="panel-link" to="/websites">Manage competitors</Link>}
              description="Domains compared for share of voice and ranking coverage"
              title="Competitor research"
            >
              <VirtualizedDataTable
                caption="Competitors"
                columns={competitorColumns}
                empty={<EmptyState action={<Link className="panel-link" to="/websites">Add competitors</Link>} description="Add competitor domains on the website settings page to unlock comparative research." icon={Radar} title="No competitors tracked" />}
                rows={dashboard.competitors ?? []}
                searchable
                searchPlaceholder="Filter competitor domains..."
                urlSyncKey="comp"
              />
            </Panel>
          ) : null}

          {activeTab === "backlinks" ? (
            <Panel
              actions={dashboard?.audience !== "client" ? <Button disabled={!websiteId || isLoading} icon={Upload} onClick={() => { setCsvText(""); setImportError(""); setImportKind("backlinks"); }} size="sm" variant="secondary">Import backlinks CSV</Button> : null}
              description={`${kpis.backlinks} verified backlinks for this website`}
              title="Backlink research"
            >
              <VirtualizedDataTable
                caption="Backlinks"
                columns={backlinkColumns}
                empty={<EmptyState description="Import a Google Search Console Links or Ahrefs/Semrush backlink CSV to populate verified referring domains." icon={Link2} title="No verified backlinks yet" />}
                rows={dashboard.backlinks ?? []}
                searchable
                searchPlaceholder="Filter backlinks by URL or anchor..."
                urlSyncKey="bl"
              />
            </Panel>
          ) : null}
        </>
      ) : !isLoading && websiteId && error ? (
        <Panel><ErrorState action={<Button onClick={loadDashboard}>Try again</Button>} description={error} title="Performance unavailable" /></Panel>
      ) : null}

      <Dialog
        description={importKind === "backlinks"
          ? "Upload or paste CSV/TSV from Ahrefs, Semrush, Moz, Google Search Console Links, or custom (sourceUrl, targetUrl, anchorText, domainAuthority, dofollow)."
          : "Upload or paste CSV/TSV from Google Search Console (Pages, Queries, or Dates) or GA4 (date, url, clicks, impressions, ctr, position, organicSessions)."}
        onClose={() => { setImportKind(""); setImportError(""); }}
        open={Boolean(importKind)}
        title={importKind === "backlinks" ? "Import backlinks CSV" : "Import GSC / GA4 metrics CSV"}
      >
        <form
          className="ui-form-stack"
          onSubmit={async (event) => {
            event.preventDefault();
            setError("");
            setImportError("");
            setIsLoading(true);
            try {
              const res = importKind === "backlinks"
                ? await importBacklinks({ websiteId, csv: csvText })
                : await importSeoMetrics({ websiteId, csv: csvText });
              const extra = importKind === "backlinks" && res.skippedDuplicates
                ? ` (${res.skippedDuplicates} duplicate${res.skippedDuplicates === 1 ? "" : "s"} skipped)`
                : res.matchedRankings
                  ? ` (${res.matchedRankings} keyword ranking${res.matchedRankings === 1 ? "" : "s"} updated)`
                  : "";
              notify(`Imported ${res.imported} ${importKind === "backlinks" ? "backlink" : "metric"} row${res.imported === 1 ? "" : "s"}${extra}`, "success");
              setImportKind("");
              setCsvText("");
              setImportError("");
              await loadDashboard();
            } catch (reqErr) {
              setImportError(reqErr instanceof Error ? reqErr.message : "Import failed");
            } finally {
              setIsLoading(false);
            }
          }}
        >
          {importError ? <Alert tone="error" title="Import failed">{importError}</Alert> : null}
          <div className="ui-form-stack">
            <label className="ui-field-label" htmlFor="seo-csv-file">Upload CSV / TSV file (optional)</label>
            <input
              accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values"
              id="seo-csv-file"
              onChange={async (event) => {
                const file = event.target.files?.[0];
                if (file) {
                  setImportError("");
                  setCsvText(await file.text());
                }
              }}
              type="file"
            />
          </div>
          <Textarea
            label="CSV / TSV data"
            onChange={(/** @type {any} */ event) => setCsvText(event.target.value)}
            placeholder={importKind === "backlinks"
              ? "Referring page URL,Target URL,Anchor,Domain Rating,Nofollow\nhttps://directory.example/list,https://site.com/,Site Brand,48,false"
              : "Top pages,Clicks,Impressions,CTR,Position\nhttps://site.com/,145,3200,4.5%,6.2"}
            required
            rows={7}
            value={csvText}
          />
          <div className="ui-confirm-actions">
            <Button onClick={() => { setImportKind(""); setImportError(""); }} variant="secondary">Cancel</Button>
            <Button disabled={!csvText.trim() || isLoading} type="submit">{isLoading ? "Importing..." : "Import data"}</Button>
          </div>
        </form>
      </Dialog>
    </main>
  );
}
