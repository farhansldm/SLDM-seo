import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate } from "./_shared/auth.ts";
import { assertWebsite } from "./_shared/data.ts";

function sortByDateAsc<T extends Record<string, unknown>>(rows: T[], key: string): T[] {
  return [...rows].sort((a, b) => new Date(String(a[key] ?? 0)).getTime() - new Date(String(b[key] ?? 0)).getTime());
}

function visibilityScoreFromRanks(ranks: number[]) {
  return ranks.reduce((total, rank) => total + Math.max(0, 101 - rank), 0);
}

export async function dashboardRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  const m = path.match(
    /^\/websites\/([^/]+)\/seo-dashboard(?:\/(summary|traffic-trend))?$/,
  );
  if (req.method !== "GET" || !m) return null;
  const user = await authenticate(req, db),
    w = await assertWebsite(db, user, m[1]);
  const tables = await Promise.all([
    db.from("PageMetric").select("*").eq("websiteId", w.id).order("recordedAt", { ascending: false }),
    db.from("Keyword").select("*").eq("websiteId", w.id),
    db.from("Backlink").select("*").eq("websiteId", w.id),
    db.from("Task").select("*").eq("websiteId", w.id),
    db.from("Competitor").select("*").eq("websiteId", w.id),
    db
      .from("SeoAudit")
      .select("*")
      .eq("websiteId", w.id)
      .order("runAt", { ascending: false })
      .limit(1),
    db
      .from("CrawlRun")
      .select("*")
      .eq("websiteId", w.id)
      .eq("status", "completed")
      .order("completedAt", { ascending: false })
      .limit(1),
  ]);
  for (const x of tables) if (x.error) throw x.error;
  const [metrics, keywords, backlinks, tasks, competitors, audits, crawlRuns] = tables.map(
    (x) => x.data ?? [],
  );

  const keywordIds = keywords.map((k: any) => k.id).filter(Boolean);
  const competitorIds = competitors.map((c: any) => c.id).filter(Boolean);
  const latestAudit = audits[0] ?? null;
  const latestRun = crawlRuns[0] ?? null;

  const fetchAllRankings = async () => {
    const allRows: any[] = [];
    const pageSize = 500;
    for (let batch = 0; batch < keywordIds.length; batch += 50) {
      const slice = keywordIds.slice(batch, batch + 50);
      for (let offset = 0; ; offset += pageSize) {
        let q: any = db
          .from("KeywordRanking")
          .select("*")
          .in("keywordId", slice)
          .order("recordedAt", { ascending: true })
          .order("id", { ascending: true });
        if (typeof q.range === "function") q = q.range(offset, offset + pageSize - 1);
        const { data, error } = await q;
        if (error) throw error;
        const rows = data ?? [];
        allRows.push(...rows);
        if (typeof q.range !== "function" || rows.length < pageSize) break;
      }
    }
    return { data: allRows, error: null };
  };

  const fetchAllCompetitorKeywords = async () => {
    const allRows: any[] = [];
    const pageSize = 500;
    for (let batch = 0; batch < competitorIds.length; batch += 25) {
      const slice = competitorIds.slice(batch, batch + 25);
      for (let offset = 0; ; offset += pageSize) {
        let q: any = db.from("CompetitorKeyword").select("*").in("competitorId", slice);
        if (typeof q.range === "function") q = q.range(offset, offset + pageSize - 1);
        const { data, error } = await q;
        if (error) throw error;
        const rows = data ?? [];
        allRows.push(...rows);
        if (typeof q.range !== "function" || rows.length < pageSize) break;
      }
    }
    return { data: allRows, error: null };
  };

  const [rankingsRes, compKwRes, issuesRes, checksRes] = await Promise.all([
    keywordIds.length ? fetchAllRankings() : Promise.resolve({ data: [], error: null }),
    competitorIds.length ? fetchAllCompetitorKeywords() : Promise.resolve({ data: [], error: null }),
    latestAudit?.id
      ? db.from("SeoIssue").select("*").eq("auditId", latestAudit.id)
      : Promise.resolve({ data: [], error: null }),
    latestRun?.id
      ? db.from("TechnicalCheck").select("*").eq("crawlRunId", latestRun.id)
      : Promise.resolve({ data: [], error: null }),
  ]);
  for (const res of [rankingsRes, compKwRes, issuesRes, checksRes]) if (res.error) throw res.error;

  const rankingsByKw = new Map<string, any[]>();
  for (const row of rankingsRes.data ?? []) {
    if (row.rankPosition == null) continue;
    const arr = rankingsByKw.get(row.keywordId) ?? [];
    arr.push(row);
    rankingsByKw.set(row.keywordId, arr);
  }
  const compKwByComp = new Map<string, any[]>();
  for (const row of compKwRes.data ?? []) {
    const arr = compKwByComp.get(row.competitorId) ?? [];
    arr.push(row);
    compKwByComp.set(row.competitorId, arr);
  }

  const { data: client, error: clientError } = await db
    .from("Client")
    .select("id, companyName")
    .eq("id", w.clientId)
    .single();
  if (clientError) throw clientError;

  const measured = metrics.filter((x: any) => x.source !== "mock");
  const visibleMetrics = [...(measured.length ? measured : metrics)].reverse();
  const byDate = new Map<string, any>();
  for (const x of visibleMetrics) {
    const date = String(x.recordedAt).slice(0, 10),
      r = byDate.get(date) ?? {
        date,
        clicks: 0,
        impressions: 0,
        organicTraffic: 0,
        averagePosition: null as number | null,
        positionTotal: 0,
        positionWeight: 0,
        ctr: null as number | null,
      };
    r.clicks += x.clicks ?? 0;
    r.impressions += x.impressions ?? 0;
    r.organicTraffic += x.organicSessions ?? 0;
    if (x.avgPosition != null && x.impressions > 0) {
      r.positionWeight += x.impressions;
      r.positionTotal += Number(x.avgPosition) * x.impressions;
      r.averagePosition = Math.round((r.positionTotal / r.positionWeight) * 10) / 10;
    }
    r.ctr = r.impressions ? r.clicks / r.impressions : null;
    byDate.set(date, r);
  }
  const traffic = [...byDate.values()].map(({ positionTotal: _total, positionWeight: _weight, ...row }) => row);
  const latest = traffic.at(-1) ?? {};
  const latestMeasured = measured[0];

  const movements = keywords.map((kw: any) => {
    const series = sortByDateAsc(rankingsByKw.get(kw.id) ?? [], "recordedAt");
    const last = series.at(-1)?.rankPosition ?? null;
    const prev = series.at(-2)?.rankPosition ?? null;
    return { keyword: kw.keyword, latest: last, previous: prev };
  });

  const rankingMovement = {
    measured: movements.filter((item) => item.latest != null).length,
    improved: movements.filter((item) => item.latest != null && item.previous != null && item.latest < item.previous).length,
    declined: movements.filter((item) => item.latest != null && item.previous != null && item.latest > item.previous).length,
    unchanged: movements.filter((item) => item.latest != null && item.previous != null && item.latest === item.previous).length,
    top3: movements.filter((item) => item.latest != null && item.latest <= 3).length,
    top10: movements.filter((item) => item.latest != null && item.latest <= 10).length,
    top100: movements.filter((item) => item.latest != null && item.latest <= 100).length,
  };

  const rankingAggByDate = new Map<string, { total: number; count: number }>();
  for (const r of rankingsRes.data ?? []) {
    if (r.rankPosition == null) continue;
    const d = String(r.recordedAt).slice(0, 10);
    const cur = rankingAggByDate.get(d) ?? { total: 0, count: 0 };
    cur.total += Number(r.rankPosition);
    cur.count += 1;
    rankingAggByDate.set(d, cur);
  }
  const rankingTrend = [...rankingAggByDate.entries()]
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([date, val]) => ({ date, averagePosition: Math.round((val.total / val.count) * 10) / 10 }));

  const movementByDate = new Map<string, { improved: number; declined: number; unchanged: number }>();
  for (const kw of keywords) {
    const series = sortByDateAsc(rankingsByKw.get(kw.id) ?? [], "recordedAt");
    for (let i = 1; i < series.length; i += 1) {
      const date = String(series[i].recordedAt).slice(0, 10);
      const bucket = movementByDate.get(date) ?? { improved: 0, declined: 0, unchanged: 0 };
      if (series[i].rankPosition < series[i - 1].rankPosition) bucket.improved += 1;
      else if (series[i].rankPosition > series[i - 1].rankPosition) bucket.declined += 1;
      else bucket.unchanged += 1;
      movementByDate.set(date, bucket);
    }
  }
  const keywordMovementTrend = [...movementByDate.entries()]
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([date, val]) => ({ date, ...val }));

  const latestPositions = movements.map((m) => m.latest).filter((v): v is number => v != null);
  const distribution = [
    { bucket: "Top 3", count: latestPositions.filter((r) => r <= 3).length },
    { bucket: "4-10", count: latestPositions.filter((r) => r > 3 && r <= 10).length },
    { bucket: "11-20", count: latestPositions.filter((r) => r > 10 && r <= 20).length },
    { bucket: "21-50", count: latestPositions.filter((r) => r > 20 && r <= 50).length },
    { bucket: "51-100", count: latestPositions.filter((r) => r > 50 && r <= 100).length },
  ];

  const latestByPage = new Map<string, any>();
  for (const m of metrics) {
    const cur = latestByPage.get(m.url);
    if (!cur || new Date(m.recordedAt) > new Date(cur.recordedAt)) latestByPage.set(m.url, m);
  }
  const topPages = [...latestByPage.values()]
    .sort((a, b) => (b.organicSessions ?? b.clicks ?? 0) - (a.organicSessions ?? a.clicks ?? 0))
    .slice(0, 5)
    .map((x) => ({
      url: x.url,
      clicks: x.clicks ?? 0,
      impressions: x.impressions ?? 0,
      organicTraffic: x.organicSessions ?? 0,
    }));

  const topKeywords = movements
    .filter((m) => m.latest != null)
    .map((m) => ({
      keyword: m.keyword,
      position: m.latest as number,
      change: m.previous != null ? m.previous - (m.latest as number) : 0,
    }))
    .sort((a, b) => a.position - b.position)
    .slice(0, 10);

  const measuredLatestPositions = keywords
    .map((kw: any) => {
      const series = sortByDateAsc((rankingsByKw.get(kw.id) ?? []).filter((r: any) => r.source !== "mock"), "recordedAt");
      return series.at(-1)?.rankPosition ?? null;
    })
    .filter((v): v is number => v != null);
  const clientVisibility = visibilityScoreFromRanks(measuredLatestPositions);
  const compSovEntries = competitors.map((comp: any) => {
    const ckws = (compKwByComp.get(comp.id) ?? []).filter((c: any) => c.source !== "mock");
    const latestMap = new Map<string, any>();
    for (const c of ckws) {
      const key = String(c.keyword ?? "").toLowerCase();
      const prev = latestMap.get(key);
      if (!prev || new Date(c.recordedAt) > new Date(prev.recordedAt)) latestMap.set(key, c);
    }
    return {
      name: comp.name ?? comp.domain,
      domain: comp.domain,
      score: visibilityScoreFromRanks([...latestMap.values()].map((c) => Number(c.rankPosition)).filter((n) => n > 0)),
    };
  });
  const hasCompetitorVisibility = competitors.length > 0 && compSovEntries.some((entry) => entry.score > 0);
  const sovAll = hasCompetitorVisibility
    ? [{ name: w.domain, domain: w.domain, score: clientVisibility }, ...compSovEntries]
    : [];
  const sovTotal = sovAll.reduce((sum, entry) => sum + entry.score, 0) || 1;
  const shareOfVoice = sovAll.map((entry) => ({ ...entry, share: Math.round((entry.score / sovTotal) * 1000) / 10 }));

  const openIssuesList = (issuesRes.data ?? []).filter((i: any) => !i.resolved);
  const openChecksList = (checksRes.data ?? []).filter((c: any) => c.status === "open" && c.severity !== "info");
  const openIssueCount = openChecksList.length || openIssuesList.length;
  const criticalIssueCount = openChecksList.length
    ? openChecksList.filter((c: any) => ["critical", "high"].includes(c.severity)).length
    : openIssuesList.filter((i: any) => ["critical", "high"].includes(i.severity)).length;
  const resolvedSeoScore = w.seoScore ?? latestAudit?.overallScore ?? null;

  const verifiedBacklinks = backlinks.filter((b: any) => b.source !== "mock");
  const visibleBacklinks = verifiedBacklinks.length ? verifiedBacklinks : (w.isMock ? backlinks : []);
  const latestMeasuredRank = (rankingsRes.data ?? []).find((r: any) => r.source !== "mock");

  const open = tasks.filter((x: any) => !["done", "cancelled"].includes(x.status));
  const payload: any = {
    website: { id: w.id, domain: w.domain, clientId: w.clientId },
    client,
    freshness: {
      mode: latestMeasured || latestMeasuredRank || verifiedBacklinks.length ? "live" : w.isMock || metrics.length ? "mock" : "unconnected",
      lastUpdatedAt: latestMeasured?.recordedAt ?? latestMeasuredRank?.recordedAt ?? metrics[0]?.recordedAt ?? latestRun?.completedAt ?? null,
    },
    kpis: {
      organicTraffic: latest.organicTraffic ?? null,
      clicks: latest.clicks ?? null,
      impressions: latest.impressions ?? null,
      ctr: latest.ctr ?? null,
      averagePosition: latest.averagePosition ?? null,
      seoScore: resolvedSeoScore,
      rankingMovement,
      auditHealth: {
        openIssues: openIssueCount,
        criticalIssues: criticalIssueCount,
        score: resolvedSeoScore ?? 0,
      },
      backlinks: visibleBacklinks.length,
      tasks: {
        open: open.length,
        overdue: open.filter(
          (x: any) => x.deadline && new Date(x.deadline) < new Date(),
        ).length,
        completed: tasks.filter((x: any) => x.status === "done").length,
      },
    },
    trends: {
      traffic,
      ranking: rankingTrend,
      distribution,
      keywordMovement: keywordMovementTrend,
    },
    topPages,
    topKeywords,
    trackedKeywordsCount: keywords.length,
    shareOfVoice,
    competitors: competitors.map((x: any) => {
      const measuredKwCount = (compKwByComp.get(x.id) ?? []).filter((c: any) => c.source !== "mock").length;
      return {
        id: x.id,
        name: x.name ?? x.domain,
        domain: x.domain,
        priority: x.priority,
        source: x.source ?? "manual",
        keywordCount: measuredKwCount,
        isManualOnly: measuredKwCount === 0,
      };
    }),
    backlinks: visibleBacklinks.slice(0, 50),
    audience: user.role === "client" ? "client" : "internal",
  };
  if (user.role !== "client") {
    payload.operations = {
      openTasks: open,
      latestAudit: latestAudit ?? (latestRun ? { ...latestRun, checks: checksRes.data ?? [] } : null),
    };
  }
  if (m[2] === "summary") {
    return {
      status: 200,
      payload: {
        website: payload.website,
        client: payload.client,
        freshness: payload.freshness,
        kpis: payload.kpis,
        audience: payload.audience,
      },
    };
  }
  return {
    status: 200,
    payload: m[2] === "traffic-trend" ? { traffic } : payload,
  };
}
