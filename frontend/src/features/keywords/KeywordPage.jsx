import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { ArrowDownRight, ArrowUpRight, Download, Minus, Pencil, Play, RefreshCw, Search, Trash2, Upload } from "lucide-react";
import { useSearchParams } from "react-router-dom";
import { CartesianGrid, Line, LineChart, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";

import { Alert, Badge, Button, ContextSummary, Dialog, EmptyState, ErrorState, Input, KpiCard, PageHeader, Panel, Select, Skeleton, StatusIndicator, Tabs, Textarea, Toolbar, VirtualizedDataTable, useToast } from "../../components/ui/index.js";
import { formatDate, parseTimestamp } from "../../lib/formatDate.js";
import { useWorkspace } from "../workspace/WorkspaceProvider.jsx";
import { analyzeSerpGap, fetchTelemetryKeywordIdeas, researchTelemetryKeywords } from "./telemetryApi.ts";
import { createKeyword, createKeywordGroup, deleteKeyword, exportKeywords, fetchKeywordDashboard, generateRankings, importKeywordRankings, importKeywords, updateKeyword } from "./keywordApi.js";

const initialFilters = { q: "", intent: "", device: "", location: "", movement: "" };
const initialKeyword = { keyword: "", searchVolume: "", difficulty: "", cpc: "", intent: "commercial", device: "desktop", location: "", language: "en", source: "manual" };

/** @param {any} website */
function websiteLocation(website) {
  if (website?.primaryCountry) return website.primaryCountry;
  const locations = Array.isArray(website?.targetLocations) ? website.targetLocations : [];
  return locations.find(Boolean) ?? "";
}

const MARKET_LOCATION_CODES = new Map([
  ["australia", 2036],
  ["au", 2036],
  ["united states", 2840],
  ["usa", 2840],
  ["us", 2840],
  ["united kingdom", 2826],
  ["uk", 2826],
  ["great britain", 2826],
  ["canada", 2124],
  ["new zealand", 2554],
  ["india", 2356],
  ["ireland", 2372],
  ["singapore", 2702],
  ["south africa", 2710],
]);

/** @param {string} market */
function marketLocationCode(market) {
  return MARKET_LOCATION_CODES.get(String(market ?? "").trim().toLowerCase()) ?? 2036;
}

/** @param {any} website */
function websiteLanguageCode(website) {
  const raw = String(website?.preferredLocale ?? "en").trim().toLowerCase();
  if (/^[a-z]{2}(?:-[a-z]{2})?$/.test(raw)) return raw;
  const short = raw.slice(0, 2);
  return /^[a-z]{2}$/.test(short) ? short : "en";
}

/**
 * @param {any} item
 * @param {string} market
 * @param {string} language
 */
function mapTelemetryIdea(item, market, language) {
  return {
    keyword: String(item.keyword ?? "").replaceAll("&amp;", "&").replaceAll("&lt;", "<").replaceAll("&gt;", ">"),
    group: item.intent,
    searchVolume: item.searchVolume,
    difficulty: item.kdScore,
    cpc: item.cpc,
    intent: item.intent,
    device: "desktop",
    location: market,
    language,
    source: item.sourceProvider ?? "dataforseo",
    kdBreakdown: item.kdBreakdown ?? null,
    cacheHit: Boolean(item.cacheHit),
  };
}
const workspaceTabs = [
  { value: "tracked", label: "Tracked keywords" },
  { value: "research", label: "Research ideas" },
  { value: "bulk", label: "Import and export" },
];

/**
 * @param {any} keyword
 * @param {string} days
 */
function chartRowsFor(keyword, days) {
  const cutoff = days === "all" ? 0 : Date.now() - Number(days) * 86400000;
  return (keyword?.rankings ?? [])
    .filter((/** @type {any} */ ranking) => {
      const recorded = parseTimestamp(ranking.recordedAt);
      return ranking.rankPosition != null && recorded && (days === "all" || recorded.getTime() >= cutoff);
    })
    .map((/** @type {any} */ ranking) => ({
      date: formatDate(ranking.recordedAt),
      position: ranking.rankPosition,
    }));
}

/** @param {string} status */
function movementLabel(status) {
  if (status === "improved") return "Improved";
  if (status === "declined") return "Declined";
  return "Stable";
}

/** @param {{ status?: string | null, change?: number | null }} props */
function MovementBadge({ status, change }) {
  if (!status) return <span className="keyword-unmeasured">—</span>;
  const Icon = status === "improved" ? ArrowUpRight : status === "declined" ? ArrowDownRight : Minus;
  const tone = status === "improved" ? "success" : status === "declined" ? "danger" : "neutral";
  const delta = change == null || change === 0 ? "" : change > 0 ? ` +${change}` : ` ${change}`;
  return <Badge tone={tone}><Icon aria-hidden="true" size={13} />{movementLabel(status)}{delta}</Badge>;
}

/** @param {any} props */
function RankingTooltip({ active, payload, label }) {
  if (!active || !payload?.length) return null;
  return <div className="chart-tooltip"><strong>{label}</strong><span>Position {payload[0].value}</span><small>Lower is better</small></div>;
}

/** @param {{ rows: any[] }} props */
function RankingHistoryChart({ rows }) {
  return (
    <div aria-label="Keyword position history" className="ui-chart keyword-ranking-chart">
      <ResponsiveContainer height={240} initialDimension={{ width: 300, height: 240 }} width="100%">
        <LineChart data={rows}>
          <CartesianGrid stroke="var(--color-divider)" vertical={false} />
          <XAxis dataKey="date" minTickGap={28} tick={{ fontSize: 11 }} />
          <YAxis allowDecimals={false} domain={[1, "dataMax + 5"]} reversed width={34} />
          <Tooltip content={<RankingTooltip />} />
          <Line dataKey="position" dot={rows.length === 1} isAnimationActive={false} name="Position" stroke="var(--chart-1)" strokeWidth={2} />
        </LineChart>
      </ResponsiveContainer>
    </div>
  );
}

export function KeywordPage() {
  const { selectedWebsite, websiteId } = useWorkspace();
  const { notify } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  const [filters, setFiltersState] = useState(() => ({
    q: searchParams.get("q") ?? "",
    intent: searchParams.get("intent") ?? "",
    device: searchParams.get("device") ?? "",
    location: searchParams.get("location") ?? "",
    movement: searchParams.get("movement") ?? "",
  }));
  const [activeTab, setActiveTabState] = useState(() => searchParams.get("tab") || "tracked");

  /** @type {(nextFilters: typeof initialFilters) => void} */
  const setFilters = useCallback((nextFilters) => {
    setFiltersState(nextFilters);
    setSearchParams((prev) => {
      const updated = new URLSearchParams(prev);
      for (const key of /** @type {const} */ (["q", "intent", "device", "location", "movement"])) {
        if (nextFilters[key]) updated.set(key, nextFilters[key]);
        else updated.delete(key);
      }
      return updated;
    }, { replace: true });
  }, [setSearchParams]);

  /** @param {string} nextTab */
  function setActiveTab(nextTab) {
    setActiveTabState(nextTab);
    setSearchParams((prev) => {
      const updated = new URLSearchParams(prev);
      if (nextTab && nextTab !== "tracked") updated.set("tab", nextTab);
      else updated.delete("tab");
      return updated;
    }, { replace: true });
  }
  const [keywordForm, setKeywordForm] = useState(initialKeyword);
  const [importCsv, setImportCsv] = useState("");
  const [rankingCsv, setRankingCsv] = useState("");
  const [seed, setSeed] = useState("");
  const [ideas, setIdeas] = useState(/** @type {any[]} */ ([]));
  const [seedMetrics, setSeedMetrics] = useState(/** @type {any[] | null} */ (null));
  const [gapReport, setGapReport] = useState(/** @type {any} */ (null));
  const [dashboard, setDashboard] = useState(/** @type {any} */ (null));
  const [selectedKeywordId, setSelectedKeywordId] = useState("");
  const [range, setRange] = useState("30");
  const [addOpen, setAddOpen] = useState(false);
  const [editingId, setEditingId] = useState("");
  const [groupName, setGroupName] = useState("");
  const [error, setError] = useState("");
  const [isLoading, setIsLoading] = useState(false);

  /** @param {() => Promise<void>} action */
  async function run(action) {
    setError("");
    setIsLoading(true);
    try { await action(); } catch (requestError) { setError(requestError instanceof Error ? requestError.message : "Keyword request failed"); } finally { setIsLoading(false); }
  }

  async function loadDashboard(nextFilters = filters) {
    if (!websiteId) return;
    const response = await fetchKeywordDashboard({ websiteId, filters: nextFilters });
    setDashboard(response);
    setSelectedKeywordId((current) => response.keywords.some((/** @type {any} */ item) => item.id === current) ? current : response.keywords[0]?.id ?? "");
  }

  const initialLoadWebsiteRef = useRef(websiteId);

  useEffect(() => {
    let active = true;
    const switchedWebsite = initialLoadWebsiteRef.current !== websiteId;
    initialLoadWebsiteRef.current = websiteId;
    const timeout = window.setTimeout(async () => {
      setError("");
      setDashboard(null);
      setIdeas([]);
      if (switchedWebsite) setFilters(initialFilters);
      if (!websiteId) return;
      setIsLoading(true);
      try {
        const activeFilters = switchedWebsite ? initialFilters : filters;
        const response = await fetchKeywordDashboard({ websiteId, filters: activeFilters });
        if (!active) return;
        setDashboard(response);
        setSelectedKeywordId(response.keywords[0]?.id ?? "");
      } catch (requestError) {
        if (active) setError(requestError instanceof Error ? requestError.message : "Failed to load keywords");
      } finally {
        if (active) setIsLoading(false);
      }
    }, 0);
    return () => { active = false; window.clearTimeout(timeout); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [websiteId, setFilters]);

  const market = websiteLocation(selectedWebsite);
  const filtersActive = Boolean(filters.q || filters.intent || filters.device || filters.location || filters.movement);
  /** @type {any[]} */
  const visibleKeywords = useMemo(() => {
    const rows = dashboard?.keywords ?? [];
    if (!filters.movement) return rows;
    return rows.filter((/** @type {any} */ keyword) => keyword.movement?.status === filters.movement);
  }, [dashboard, filters.movement]);

  const trackedKeywordsSet = useMemo(
    () => new Set((dashboard?.keywords ?? []).map((/** @type {any} */ item) => String(item.keyword ?? "").trim().toLowerCase())),
    [dashboard],
  );
  const selectedKeyword = useMemo(
    () => visibleKeywords.find((item) => item.id === selectedKeywordId) ?? visibleKeywords[0] ?? null,
    [visibleKeywords, selectedKeywordId],
  );
  const chartRows = useMemo(() => chartRowsFor(selectedKeyword, range), [range, selectedKeyword]);
  const intentGroups = useMemo(() => {
    /** @type {Map<string, number>} */
    const groups = new Map();
    (dashboard?.keywords ?? []).forEach((/** @type {any} */ keyword) => {
      const intent = keyword.intent || "unspecified";
      groups.set(intent, (groups.get(intent) ?? 0) + 1);
    });
    return [...groups.entries()].sort((a, b) => b[1] - a[1]);
  }, [dashboard]);

  const columns = [
    {
      key: "keyword",
      label: "Keyword",
      sortValue: (/** @type {any} */ row) => String(row.keyword ?? "").toLowerCase(),
      render: (/** @type {any} */ row) => (
        <button className="keyword-select-button" onClick={() => { setSelectedKeywordId(row.id); setActiveTab("tracked"); }} type="button">
          <strong>{row.keyword}</strong>
          <small>{row.location || websiteLocation(selectedWebsite) || "Australia"} · {row.device || "desktop"}</small>
        </button>
      ),
    },
    { key: "intent", label: "Intent", sortValue: (/** @type {any} */ row) => String(row.intent ?? ""), render: (/** @type {any} */ row) => <Badge tone="info">{row.intent ?? "Unknown"}</Badge> },
    {
      key: "searchVolume",
      label: "Volume",
      sortValue: (/** @type {any} */ row) => Number(row.searchVolume ?? -1),
      render: (/** @type {any} */ row) => {
        if (row.searchVolume == null) return "-";
        const estimated = ["seo_model_estimate", "gemini_research_estimate", "gemini_seo_model", "seed"].includes(row.source);
        return estimated ? `${row.searchVolume} (Est.)` : row.searchVolume;
      },
    },
    {
      key: "difficulty",
      label: "Difficulty",
      sortValue: (/** @type {any} */ row) => Number(row.difficulty ?? -1),
      render: (/** @type {any} */ row) => {
        if (row.difficulty == null) return "-";
        const estimated = ["seo_model_estimate", "gemini_research_estimate", "gemini_seo_model", "seed"].includes(row.source);
        return estimated ? `${row.difficulty} (Est.)` : row.difficulty;
      },
    },
    { key: "latest", label: "Position", sortValue: (/** @type {any} */ row) => Number(row.movement?.latest ?? 999), render: (/** @type {any} */ row) => row.movement?.latest ?? "—" },
    {
      key: "pageMatch",
      label: "On-page match",
      sortValue: (/** @type {any} */ row) => String(row.pageMatch?.status ?? "z"),
      render: (/** @type {any} */ row) => {
        const status = row.pageMatch?.status;
        if (!status || status === "no_crawl") return <span className="keyword-unmeasured">Run audit</span>;
        if (status === "optimized") return <Badge tone="success">Matched</Badge>;
        if (status === "partial") return <Badge tone="warning">Partial</Badge>;
        return <Badge tone="neutral">Content gap</Badge>;
      },
    },
    {
      key: "movement",
      label: "Movement",
      sortValue: (/** @type {any} */ row) => (row.movement?.previous != null && row.movement?.latest != null ? row.movement.previous - row.movement.latest : -9999),
      render: (/** @type {any} */ row) => {
        const change = row.movement?.previous != null && row.movement?.latest != null ? row.movement.previous - row.movement.latest : null;
        return <MovementBadge change={change} status={row.movement?.status} />;
      },
    },
    {
      key: "actions",
      label: "Actions",
      sortable: false,
      render: (/** @type {any} */ row) => (
        <div className="audit-row-actions">
          <Button onClick={() => openEditor(row)} size="sm" variant="secondary" icon={Pencil}>Edit</Button>
          <Button onClick={() => removeKeyword(row)} size="sm" variant="danger" icon={Trash2}>Delete</Button>
        </div>
      ),
    },
  ];

  function openAdd() {
    setEditingId("");
    setKeywordForm({ ...initialKeyword, location: websiteLocation(selectedWebsite) });
    setAddOpen(true);
  }

  /** @param {any} row */
  function openEditor(row) {
    setEditingId(row.id);
    setKeywordForm({
      keyword: row.keyword ?? "",
      searchVolume: row.searchVolume ?? "",
      difficulty: row.difficulty ?? "",
      cpc: row.cpc ?? "",
      intent: row.intent || "commercial",
      device: row.device || "desktop",
      location: row.location || websiteLocation(selectedWebsite),
      language: row.language || "en",
      source: row.source || "manual",
    });
    setAddOpen(true);
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function handleCreateKeyword(event) {
    event.preventDefault();
    await run(async () => {
      const input = {
        ...keywordForm,
        location: keywordForm.location || websiteLocation(selectedWebsite),
        searchVolume: keywordForm.searchVolume === "" ? null : keywordForm.searchVolume,
        difficulty: keywordForm.difficulty === "" ? null : keywordForm.difficulty,
        cpc: keywordForm.cpc === "" ? null : keywordForm.cpc,
      };
      if (editingId) await updateKeyword({ keywordId: editingId, input });
      else await createKeyword({ websiteId, input });
      setKeywordForm({ ...initialKeyword, location: websiteLocation(selectedWebsite) });
      setEditingId("");
      setAddOpen(false);
      await loadDashboard();
      notify(editingId ? "Keyword updated" : "Keyword added to tracking", "success");
    });
  }

  /** @param {any} row */
  async function removeKeyword(row) {
    if (!window.confirm(`Stop tracking "${row.keyword}"?`)) return;
    await run(async () => {
      await deleteKeyword(row.id);
      await loadDashboard();
      notify("Keyword removed from tracking", "success");
    });
  }

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function handleCreateGroup(event) {
    event.preventDefault();
    await run(async () => {
      await createKeywordGroup({ websiteId, name: groupName.trim() });
      setGroupName("");
      await loadDashboard();
      notify("Keyword group created", "success");
    });
  }

  /** @param {any} idea */
  async function trackIdea(idea) {
    await run(async () => {
      await createKeyword({
        websiteId,
        input: {
          keyword: idea.keyword,
          searchVolume: idea.searchVolume,
          difficulty: idea.difficulty,
          cpc: idea.cpc,
          intent: idea.intent,
          device: idea.device,
          location: idea.location,
          language: idea.language,
          source: idea.source,
        },
      });
      setIdeas((current) =>
        current.map((item) =>
          String(item.keyword ?? "").trim().toLowerCase() === String(idea.keyword ?? "").trim().toLowerCase()
            ? { ...item, alreadyTracked: true }
            : item,
        ),
      );
      await loadDashboard();
      notify(`Tracking "${idea.keyword}"`, "success");
    });
  }

  async function handleExport() {
    await run(async () => {
      const csv = await exportKeywords({ websiteId, filters });
      const url = URL.createObjectURL(new Blob([csv], { type: "text/csv" }));
      const link = document.createElement("a");
      link.href = url;
      link.download = `keywords-${selectedWebsite?.domain ?? "export"}.csv`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      URL.revokeObjectURL(url);
      notify("Keyword export downloaded", "success");
    });
  }

  return (
    <main className="page-shell keyword-page">
      <PageHeader
        actions={<Button disabled={!websiteId} icon={Search} onClick={openAdd}>Add keyword</Button>}
        description="Research opportunities, track ranking movement, and manage keyword lists for the active website."
        eyebrow="Search intelligence"
        title="Keywords"
      />

      <Toolbar label="Keyword filters">
        <ContextSummary label="Active website" value={selectedWebsite?.domain ?? "Select a website from the header"} />
        <Input label="Search" onChange={(/** @type {any} */ event) => setFilters({ ...filters, q: event.target.value })} placeholder="Filter keywords" value={filters.q} />
        <Select label="Intent" onChange={(/** @type {any} */ event) => setFilters({ ...filters, intent: event.target.value })} value={filters.intent}>
          <option value="">All intents</option>
          <option value="informational">Informational</option>
          <option value="commercial">Commercial</option>
          <option value="transactional">Transactional</option>
          <option value="navigational">Navigational</option>
        </Select>
        <Select label="Device" onChange={(/** @type {any} */ event) => setFilters({ ...filters, device: event.target.value })} value={filters.device}>
          <option value="">All devices</option>
          <option value="desktop">Desktop</option>
          <option value="mobile">Mobile</option>
        </Select>
        <Input label="Location" onChange={(/** @type {any} */ event) => setFilters({ ...filters, location: event.target.value })} placeholder="Market" value={filters.location} />
        <Select label="Movement" onChange={(/** @type {any} */ event) => setFilters({ ...filters, movement: event.target.value })} value={filters.movement}>
          <option value="">All movement</option>
          <option value="improved">Improved</option>
          <option value="declined">Declined</option>
          <option value="unchanged">Stable</option>
        </Select>
        <Button disabled={!websiteId || isLoading} icon={RefreshCw} onClick={() => run(() => loadDashboard())} variant="secondary">Apply filters</Button>
        {filtersActive ? <Button disabled={isLoading} onClick={() => { setFilters(initialFilters); run(() => loadDashboard(initialFilters)); }} variant="secondary">Clear filters</Button> : null}
      </Toolbar>

      {!websiteId ? <Panel><EmptyState description="Choose a website in the workspace header to load keyword tracking." icon={Search} title="Select a website" /></Panel> : null}
      {error ? <Alert tone="error" title="Keyword request failed">{error}</Alert> : null}

      <section aria-label="Keyword movement summary" className="keyword-summary">
        {isLoading && !dashboard ? Array.from({ length: 6 }, (_, index) => <Skeleton key={index} lines={2} />) : (
          (() => {
            const tracked = dashboard?.summary?.total ?? dashboard?.summary?.tracked ?? dashboard?.keywords?.length ?? 0;
            const measured = dashboard?.summary?.measured ?? dashboard?.keywords?.filter((/** @type {any} */ k) => k.movement?.latest != null).length ?? 0;
            const unmeasuredHint = measured === 0 && tracked > 0 ? "Awaiting rank data" : undefined;
            return (
              <>
                <KpiCard label="Tracked" value={tracked} change={unmeasuredHint} />
                <KpiCard changeTone="positive" label="Improved" value={measured > 0 ? (dashboard?.summary?.improved ?? 0) : "—"} change={unmeasuredHint} />
                <KpiCard changeTone="negative" label="Declined" value={measured > 0 ? (dashboard?.summary?.declined ?? 0) : "—"} change={unmeasuredHint} />
                <KpiCard label="Top 3" value={measured > 0 ? (dashboard?.summary?.top3 ?? 0) : "—"} />
                <KpiCard label="Top 10" value={measured > 0 ? (dashboard?.summary?.top10 ?? 0) : "—"} />
                <KpiCard label="Top 100" value={measured > 0 ? (dashboard?.summary?.top100 ?? 0) : "—"} />
              </>
            );
          })()
        )}
      </section>

      {intentGroups.length ? (
        <section aria-label="Intent groups" className="keyword-intent-groups">
          {intentGroups.map(([intent, count]) => (
            <button
              aria-pressed={filters.intent === intent}
              key={intent}
              onClick={() => {
                const next = { ...filters, intent: filters.intent === intent ? "" : intent };
                setFilters(next);
                run(() => loadDashboard(next));
              }}
              type="button"
            >
              <strong>{intent}</strong>
              <span>{count} keyword{count === 1 ? "" : "s"}</span>
            </button>
          ))}
        </section>
      ) : null}

      <Tabs active={activeTab} ariaLabel="Keyword workspaces" items={workspaceTabs} onChange={setActiveTab} />

      {activeTab === "tracked" ? (
        <section className="keyword-workspace">
          <Panel
            actions={(
              <Select aria-label="Ranking history range" onChange={(/** @type {any} */ event) => setRange(event.target.value)} value={range}>
                <option value="30">Last 30 days</option>
                <option value="90">Last 90 days</option>
                <option value="all">All history</option>
              </Select>
            )}
            description={selectedKeyword ? `Position history for ${selectedKeyword.keyword}` : "Select a keyword to review movement."}
            title="Ranking history"
          >
            {isLoading && !dashboard ? <Skeleton lines={6} /> : chartRows.length ? (
              <RankingHistoryChart rows={chartRows} />
            ) : (
              <EmptyState description="Generate ranking history or wait for the first measurements." title="No ranking history" />
            )}
            {selectedKeyword ? (
              <div className="keyword-chart-meta">
                <StatusIndicator label={selectedKeyword.source === "manual" ? "Manual tracking" : "Imported tracking"} status="info" />
                <span>Latest position {selectedKeyword.movement?.latest ?? "—"}</span>
                <MovementBadge
                  change={selectedKeyword.movement?.previous != null && selectedKeyword.movement?.latest != null ? selectedKeyword.movement.previous - selectedKeyword.movement.latest : null}
                  status={selectedKeyword.movement?.status}
                />
              </div>
            ) : null}
          </Panel>

          <Panel className="keyword-table-wrap" description={`${visibleKeywords.length} tracked term${visibleKeywords.length === 1 ? "" : "s"}`} title="Tracked keywords">
            {isLoading && !dashboard ? <Skeleton lines={6} /> : error && !dashboard ? (
              <ErrorState action={<Button onClick={() => run(() => loadDashboard())}>Try again</Button>} description={error} title="Keywords unavailable" />
            ) : (
              <VirtualizedDataTable
                caption="Tracked keywords"
                columns={columns}
                empty={filtersActive
                  ? <EmptyState description="Try a different search, intent, device, location, or movement." title="No keywords match your filters" />
                  : <EmptyState action={<Button icon={Search} onClick={openAdd}>Add keyword</Button>} description="Add a keyword, import a CSV, or research ideas to begin tracking." title="No tracked keywords" />}
                rowClassName={(/** @type {any} */ row) => row.id === selectedKeyword?.id ? "is-selected" : undefined}
                rows={visibleKeywords}
                searchable
                searchPlaceholder="Instant filter across all tracked keywords..."
                urlSyncKey="kw"
              />
            )}
          </Panel>
          <Panel description="Custom groups sit alongside the intent summary above." title="Keyword groups">
            {dashboard?.groups?.length ? (
              <div className="keyword-intent-groups">
                {dashboard.groups.map((/** @type {any} */ group) => <span key={group.id}><strong>{group.name}</strong></span>)}
              </div>
            ) : <EmptyState description="Create a group when you want a list that is not based on search intent." title="No custom groups" />}
            <form className="keyword-research-form" onSubmit={handleCreateGroup}>
              <Input label="Group name" onChange={(/** @type {any} */ event) => setGroupName(event.target.value)} placeholder="e.g. Service pages" required value={groupName} />
              <Button disabled={!websiteId || !groupName.trim() || isLoading} type="submit">Create group</Button>
            </form>
          </Panel>
        </section>
      ) : null}

      {activeTab === "research" ? (
          <Panel description="Keyword ideas for the selected market. When DataForSEO is not configured, ideas come from the website's crawled pages and keep this website's location and device." title="Keyword research">
          <form
            className="keyword-research-form"
            onSubmit={(event) => {
              event.preventDefault();
              run(async () => {
                const locationCode = marketLocationCode(market);
                const languageCode = websiteLanguageCode(selectedWebsite);
                const response = await fetchTelemetryKeywordIdeas({ seed: seed.trim(), locationCode, languageCode, limit: 30, websiteId });
                const nextIdeas = (response.ideas ?? []).map((/** @type {any} */ item) => mapTelemetryIdea(item, market, languageCode));
                setIdeas(nextIdeas);
                setGapReport(null);
                notify(`${nextIdeas.length} idea${nextIdeas.length === 1 ? "" : "s"} generated`, "success");
              });
            }}
          >
            <Input label="Seed term" onChange={(/** @type {any} */ event) => setSeed(event.target.value)} placeholder="e.g. dental clinic SEO" required value={seed} />
            <Input label="Market" readOnly value={market || "Set the website country to choose a market"} />
            <Button disabled={!seed.trim() || isLoading} icon={Search} type="submit">Generate keyword ideas</Button>
            <Button
              disabled={!seed.trim() || isLoading}
              onClick={() => run(async () => {
                const locationCode = marketLocationCode(market);
                const languageCode = websiteLanguageCode(selectedWebsite);
                const response = await researchTelemetryKeywords({
                  keywords: [seed.trim()],
                  locationCode,
                  languageCode,
                  includeLiveSerp: true,
                });
                setSeedMetrics(response.keywords ?? []);
                notify(`${response.keywords?.length ?? 0} keyword${response.keywords?.length === 1 ? "" : "s"} scored · ${response.cacheHits ?? 0} cache hits`, "success");
              })}
              type="button"
              variant="secondary"
            >Score seed keyword</Button>
          </form>
          {seedMetrics?.length ? (
            <div className="keyword-idea-grid">
              {seedMetrics.map((/** @type {any} */ metric) => (
                <article key={metric.keyword}>
                  <div>
                    <strong>{metric.keyword}</strong>
                    <small>
                      vol {metric.searchVolume} · KD {metric.kdScore} · CPC {metric.cpc}
                      {metric.kdBreakdown ? ` · title match ${Math.round(metric.kdBreakdown.exactTitleMatchRatio * 100)}%` : ""}
                      {metric.cacheHit ? " · cached" : ""}
                    </small>
                  </div>
                  <Badge tone="info">{metric.intent}</Badge>
                </article>
              ))}
            </div>
          ) : null}
          <div className="keyword-idea-grid">
            {ideas.length ? ideas.map((idea) => {
              const isTracked = Boolean(idea.alreadyTracked || trackedKeywordsSet.has(String(idea.keyword ?? "").trim().toLowerCase()));
              return (
                <article key={idea.keyword}>
                  <div>
                    <strong>{idea.keyword}</strong>
                    <small>
                      {idea.intent} · vol {idea.searchVolume ?? "Not measured"} · KD {idea.difficulty ?? "Not measured"} · CPC {idea.cpc ?? "Not measured"} · {idea.source === "site_crawl" ? "From crawled pages" : idea.source}
                      {idea.kdBreakdown ? ` · homepage ${Math.round(idea.kdBreakdown.homepageDominanceRatio * 100)}%` : ""}
                    </small>
                  </div>
                  <Badge tone="info">{idea.intent}</Badge>
                  <Button disabled={!websiteId || isLoading || isTracked} onClick={() => trackIdea(idea)} size="sm">
                    {isTracked ? "Tracked" : "Track"}
                  </Button>
                  <Button
                    disabled={isLoading}
                    onClick={() => run(async () => {
                      const response = await analyzeSerpGap({
                        keyword: idea.keyword,
                        locationCode: marketLocationCode(market),
                        languageCode: websiteLanguageCode(selectedWebsite),
                        targetUrl: selectedWebsite?.domain ? `https://${String(selectedWebsite.domain).replace(/^https?:\/\//, "")}` : undefined,
                      });
                      setGapReport(response);
                      notify(`SERP gap ready for "${idea.keyword}"`, "success");
                    })}
                    size="sm"
                    variant="secondary"
                  >SERP gap</Button>
                </article>
              );
            }) : <EmptyState description="Enter a seed term to generate research ideas for this market." icon={Search} title="No research ideas yet" />}
          </div>
          {gapReport ? (
            <div className="keyword-chart-meta">
              <StatusIndicator label={gapReport.dominantPageFormat || gapReport.dominant_page_format} status="info" />
              <span>Words p25 {gapReport.wordCountBenchmarks?.p25} · median {gapReport.wordCountBenchmarks?.median} · p75 {gapReport.wordCountBenchmarks?.p75}</span>
              <span>Missing schema {(gapReport.missingSchemaTypes ?? gapReport.missing_schema_types ?? []).join(", ") || "none"}</span>
              <span>Must cover {(gapReport.mustCoverEntities ?? gapReport.must_cover_entities ?? []).map((/** @type {any} */ entity) => entity.term).slice(0, 8).join(", ") || "none"}</span>
            </div>
          ) : null}
        </Panel>
      ) : null}

      {activeTab === "bulk" ? (
        <Panel className="keyword-actions" description="Paste keyword lists or real rank measurements (CSV), generate sample history for chart testing, or export the current view." title="Import and export">
          <div className="ui-form-stack">
            <label className="ui-field-label" htmlFor="kw-csv-file">Upload keywords CSV / TSV (optional)</label>
            <input accept=".csv,.tsv,.txt,text/csv" id="kw-csv-file" onChange={async (event) => { const file = event.target.files?.[0]; if (file) setImportCsv(await file.text()); }} type="file" />
          </div>
          <Textarea aria-label="Keyword CSV data" label="Import tracked keywords CSV" placeholder="One keyword per line, or CSV with keyword,searchVolume,intent,location (or GSC Top queries)" onChange={(/** @type {any} */ event) => setImportCsv(event.target.value)} value={importCsv} />
          <div className="keyword-action-buttons">
            <Button disabled={!websiteId || isLoading || !importCsv.trim()} icon={Upload} onClick={() => run(async () => {
              const result = await importKeywords({ websiteId, csv: importCsv });
              setFilters(initialFilters);
              if (result.keywords && result.summary) {
                setDashboard(result);
                setSelectedKeywordId((current) => result.keywords.some((/** @type {any} */ item) => item.id === current) ? current : result.keywords[0]?.id ?? "");
              } else {
                await loadDashboard(initialFilters);
              }
              setActiveTab("tracked");
              setImportCsv("");
              notify(result.imported ? `Imported ${result.imported} keyword${result.imported === 1 ? "" : "s"}${result.skipped ? `, ${result.skipped} already tracked` : ""}` : "Those keywords are already tracked — showing Tracked keywords", result.imported ? "success" : "info");
            })}>Import CSV</Button>
            <Button disabled={!websiteId || isLoading} icon={Play} onClick={() => run(async () => {
              const response = await generateRankings({ websiteId, days: 30 });
              setFilters(initialFilters);
              setDashboard(response);
              setSelectedKeywordId(response.keywords?.[0]?.id ?? "");
              setRange("30");
              setActiveTab("tracked");
              notify("Sample 30-day ranking history generated", "success");
            })} variant="secondary">Sample 30-day history</Button>
            <Button disabled={!websiteId || isLoading} icon={Play} onClick={() => run(async () => {
              const response = await generateRankings({ websiteId, days: 90 });
              setFilters(initialFilters);
              setDashboard(response);
              setSelectedKeywordId(response.keywords?.[0]?.id ?? "");
              setRange("90");
              setActiveTab("tracked");
              notify("Sample 90-day ranking history generated", "success");
            })} variant="secondary">Sample 90-day history</Button>
            <Button disabled={!websiteId || isLoading} icon={Download} onClick={handleExport} variant="secondary">Export CSV</Button>
          </div>
          <div className="ui-form-stack">
            <label className="ui-field-label" htmlFor="rank-csv-file">Upload rankings CSV / TSV (optional)</label>
            <input accept=".csv,.tsv,.txt,text/csv" id="rank-csv-file" onChange={async (event) => { const file = event.target.files?.[0]; if (file) setRankingCsv(await file.text()); }} type="file" />
          </div>
          <Textarea aria-label="Ranking measurements CSV" label="Import real ranking history CSV (keyword,position,date or GSC Top queries)" placeholder={"Top queries,Clicks,Impressions,CTR,Position\ncar wash parramatta,18,420,4.3%,8.2"} onChange={(/** @type {any} */ event) => setRankingCsv(event.target.value)} value={rankingCsv} />
          <div className="keyword-action-buttons">
            <Button disabled={!websiteId || isLoading || !rankingCsv.trim()} icon={Upload} onClick={() => run(async () => {
              const result = await importKeywordRankings({ websiteId, csv: rankingCsv });
              setFilters(initialFilters);
              setDashboard(result);
              setSelectedKeywordId(result.keywords?.[0]?.id ?? "");
              setRankingCsv("");
              setActiveTab("tracked");
              notify(`Imported ${result.imported} real ranking observation${result.imported === 1 ? "" : "s"}`, "success");
            })} variant="secondary">Import rankings CSV</Button>
          </div>
        </Panel>
      ) : null}

      <Dialog description={editingId ? "Update this tracked search term." : "Add one search term to the active website."} onClose={() => { setAddOpen(false); setEditingId(""); setError(""); }} open={addOpen} title={editingId ? "Edit keyword" : "Add keyword"}>
        <form className="ui-form-stack" onSubmit={handleCreateKeyword}>
          {error ? <Alert tone="error" title="Could not save keyword">{error}</Alert> : null}
          <Input label="Keyword" onChange={(/** @type {any} */ event) => setKeywordForm({ ...keywordForm, keyword: event.target.value })} placeholder="e.g. local SEO agency" required value={keywordForm.keyword} />
          <div className="ui-form-grid">
            <Input label="Volume" min="0" onChange={(/** @type {any} */ event) => setKeywordForm({ ...keywordForm, searchVolume: event.target.value })} type="number" value={keywordForm.searchVolume} />
            <Input label="Difficulty" max="100" min="0" onChange={(/** @type {any} */ event) => setKeywordForm({ ...keywordForm, difficulty: event.target.value })} type="number" value={keywordForm.difficulty} />
          </div>
          <div className="ui-form-grid">
            <Select label="Intent" onChange={(/** @type {any} */ event) => setKeywordForm({ ...keywordForm, intent: event.target.value })} value={keywordForm.intent}>
              <option value="informational">Informational</option>
              <option value="commercial">Commercial</option>
              <option value="transactional">Transactional</option>
              <option value="navigational">Navigational</option>
            </Select>
            <Select label="Device" onChange={(/** @type {any} */ event) => setKeywordForm({ ...keywordForm, device: event.target.value })} value={keywordForm.device}>
              <option value="desktop">Desktop</option>
              <option value="mobile">Mobile</option>
            </Select>
          </div>
          <Input label="Location" onChange={(/** @type {any} */ event) => setKeywordForm({ ...keywordForm, location: event.target.value })} value={keywordForm.location} />
          <div className="ui-confirm-actions">
            <Button onClick={() => { setAddOpen(false); setEditingId(""); }} variant="secondary">Cancel</Button>
            <Button disabled={isLoading || !websiteId} type="submit">{isLoading ? "Saving..." : editingId ? "Save keyword" : "Add keyword"}</Button>
          </div>
        </form>
      </Dialog>
    </main>
  );
}
