import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate, clientsFor, requirePermission, type AppUser } from "./_shared/auth.ts";
import { assertClient, assertWebsite } from "./_shared/data.ts";
import { body, HttpError, requiredString } from "./_shared/http.ts";
import { generateHybridWorkspaceDraft, workflows } from "./_shared/seo-analyst.js";
import { taskStatusLabel } from "./_shared/seoDisplay.js";
import { loadSeoWorkspaceContext } from "./_shared/seo-evidence.ts";

async function visibleAgencyClientIds(db: SupabaseClient, user: AppUser) {
  const ids = clientsFor(user);
  if (ids !== null) return ids;
  const { data, error } = await db
    .from("Client")
    .select("id")
    .eq("agencyId", user.agencyId);
  if (error) throw error;
  return (data ?? []).map((row) => row.id);
}

async function reportAccess(db: SupabaseClient, user: AppUser, id: string) {
  const { data, error } = await db
    .from("Report")
    .select("*")
    .eq("id", id)
    .maybeSingle();
  if (error) throw error;
  if (!data) throw new HttpError(404, "Report not found or access denied");
  await assertClient(db, user, data.clientId);
  if (user.role === "client" && data.status !== "approved")
    throw new HttpError(404, "Report not found or access denied");
  return data;
}

function reportDate(value: unknown) {
  const match = String(value ?? "").match(/^(\d{4})-(\d{2})-(\d{2})/);
  return match ? `${match[3]}/${match[2]}/${match[1]}` : String(value ?? "");
}

function reportBoundary(value: unknown) {
  const date = typeof value === "string" && /^\d{4}-\d{2}-\d{2}$/.test(value)
    ? new Date(`${value}T00:00:00Z`) : new Date(NaN);
  if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0, 10) !== value) {
    throw new HttpError(422, "Choose valid report start and end dates");
  }
  return date;
}

async function buildReportSnapshot(db: SupabaseClient, clientId: string, start: string, end: string) {
  const { data: websites, error: websiteError } = await db.from("Website").select("id, domain, seoScore").eq("clientId", clientId);
  if (websiteError) throw websiteError;
  const scores = (websites ?? []).map((website) => website.seoScore).filter((score) => score != null);
  const averageScore = scores.length ? Math.round(scores.reduce((total, score) => total + Number(score), 0) / scores.length) : null;
  const websiteIds = (websites ?? []).map((website) => website.id);

  const [keywordsRes, crawlRes] = await Promise.all([
    websiteIds.length ? db.from("Keyword").select("id, keyword").in("websiteId", websiteIds) : Promise.resolve({ data: [], error: null }),
    websiteIds.length
      ? db.from("CrawlRun").select("id, websiteId").in("websiteId", websiteIds).eq("status", "completed").order("completedAt", { ascending: false }).limit(25)
      : Promise.resolve({ data: [], error: null }),
  ]);
  if (keywordsRes.error) throw keywordsRes.error;
  if (crawlRes.error) throw crawlRes.error;

  const keywordMap = new Map<string, string>((keywordsRes.data ?? []).map((k: any) => [k.id, k.keyword]));
  const keywordIds = [...keywordMap.keys()];
  const latestRunBySite = new Map<string, string>();
  for (const r of crawlRes.data ?? []) {
    if (r.websiteId && !latestRunBySite.has(r.websiteId)) latestRunBySite.set(r.websiteId, r.id);
  }
  const runIds = [...latestRunBySite.values()];

  const [rankings, checksRes, backlinksRes] = await Promise.all([
    keywordIds.length
      ? db.from("KeywordRanking").select("keywordId, rankPosition, recordedAt").in("keywordId", keywordIds)
        .neq("source", "mock").gte("recordedAt", start).lt("recordedAt", end)
      : Promise.resolve({ data: [], error: null }),
    runIds.length
      ? db.from("TechnicalCheck").select("checkType, severity, description, status").in("crawlRunId", runIds)
      : Promise.resolve({ data: [], error: null }),
    websiteIds.length
      ? db.from("Backlink").select("id, source").in("websiteId", websiteIds).gte("discoveredAt", start).lt("discoveredAt", end)
      : Promise.resolve({ data: [], error: null }),
  ]);
  if (rankings.error) throw rankings.error;
  if (checksRes.error) throw checksRes.error;
  if (backlinksRes.error) throw backlinksRes.error;

  const byKeyword = new Map<string, { rankPosition: number; recordedAt: string }[]>();
  for (const ranking of rankings.data ?? []) {
    if (ranking.rankPosition == null) continue;
    const rows = byKeyword.get(ranking.keywordId) ?? [];
    rows.push(ranking);
    byKeyword.set(ranking.keywordId, rows);
  }
  let improved = 0;
  let declined = 0;
  const topKeywords: { keyword: string; position: number; change: number }[] = [];
  for (const [kwId, rows] of byKeyword.entries()) {
    rows.sort((a, b) => String(a.recordedAt).localeCompare(String(b.recordedAt)));
    const latest = rows.at(-1)?.rankPosition;
    const previous = rows.at(-2)?.rankPosition ?? latest;
    if (latest != null) {
      const change = previous != null ? previous - latest : 0;
      if (change > 0) improved += 1;
      else if (change < 0) declined += 1;
      topKeywords.push({ keyword: keywordMap.get(kwId) ?? "Keyword", position: latest, change });
    }
  }
  topKeywords.sort((a, b) => a.position - b.position);

  const { data: tasks, error: taskError } = await db.from("Task").select("title, status, priority, deadline")
    .eq("clientId", clientId).gte("createdAt", start).lt("createdAt", end);
  if (taskError) throw taskError;
  const inPeriod = tasks ?? [];
  const completed = inPeriod.filter((task) => task.status === "done");
  const inProgress = inPeriod.filter((task) => task.status === "in_progress");
  const blocked = inPeriod.filter((task) => task.status === "blocked");
  const todo = inPeriod.filter((task) => task.status === "todo");
  const open = inPeriod.filter((task) => !["done", "cancelled"].includes(task.status));

  const nonInfoChecks = (checksRes.data ?? []).filter((c: any) => c.severity !== "info");
  const openChecks = nonInfoChecks.filter((c: any) => c.status === "open");
  const resolvedChecks = nonInfoChecks.filter((c: any) => c.status === "resolved");
  const verifiedBacklinks = (backlinksRes.data ?? []).filter((b: any) => b.source !== "mock");
  const auditHighlights = openChecks
    .filter((c: any) => ["critical", "high"].includes(c.severity))
    .slice(0, 6)
    .map((c: any) => c.description ?? c.checkType);

  const recommendations = [
    ...auditHighlights,
    ...open.filter((task) => ["urgent", "high"].includes(task.priority)).map((task) => `Priority task (${taskStatusLabel(task.status)}): ${task.title}`),
  ].slice(0, 10);

  const days = new Map<string, { date: string; organicTraffic: number; clicks: number; impressions: number }>();
  if (websiteIds.length) {
    for (let offset = 0; ; offset += 500) {
      const { data, error } = await db.from("PageMetric").select("recordedAt, organicSessions, clicks, impressions")
        .in("websiteId", websiteIds).neq("source", "mock").gte("recordedAt", start).lt("recordedAt", end)
        .order("recordedAt").order("id").range(offset, offset + 499);
      if (error) throw error;
      for (const row of data ?? []) {
        const date = row.recordedAt.slice(0, 10);
        const day = days.get(date) ?? { date, organicTraffic: 0, clicks: 0, impressions: 0 };
        day.organicTraffic += row.organicSessions ?? 0;
        day.clicks += row.clicks ?? 0;
        day.impressions += row.impressions ?? 0;
        days.set(date, day);
      }
      if ((data?.length ?? 0) < 500) break;
    }
  }
  const trend = [...days.values()];
  return {
    websites: (websites ?? []).map((w) => ({ id: w.id, domain: w.domain, seoScore: w.seoScore ?? null })),
    performance: {
      organicTraffic: trend.length ? trend.reduce((total, day) => total + day.organicTraffic, 0) : null,
      clicks: trend.length ? trend.reduce((total, day) => total + day.clicks, 0) : null,
      impressions: trend.length ? trend.reduce((total, day) => total + day.impressions, 0) : null,
      trend,
    },
    keywords: { improved, declined, measured: byKeyword.size, tracked: keywordIds.length, topKeywords: topKeywords.slice(0, 15) },
    technicalHealth: {
      averageScore,
      openIssues: openChecks.length,
      resolvedIssues: resolvedChecks.length,
      criticalIssues: openChecks.filter((c: any) => ["critical", "high"].includes(c.severity)).length,
      highlights: auditHighlights,
    },
    tasks: {
      completed: completed.length,
      open: open.length,
      inProgress: inProgress.length,
      blocked: blocked.length,
      todo: todo.length,
      completedTitles: completed.slice(0, 12).map((task) => task.title),
      currentPriorities: open.slice(0, 12).map((task) => ({ title: task.title, priority: task.priority, status: taskStatusLabel(task.status), deadline: task.deadline ?? null })),
    },
    backlinks: { newLinks: verifiedBacklinks.length },
    recommendations,
  };
}

function reportSummary(clientName: string, snapshot: any) {
  const score = snapshot.technicalHealth.averageScore;
  const openIssues = snapshot.technicalHealth.openIssues ?? 0;
  const resolvedIssues = snapshot.technicalHealth.resolvedIssues ?? 0;
  const health = score == null
    ? "has not been audited yet"
    : `has a technical SEO health score of ${score} (${openIssues} open audit check${openIssues === 1 ? "" : "s"}${resolvedIssues ? `, ${resolvedIssues} resolved` : ""})`;
  const kwText = (snapshot.keywords.measured ?? 0) > 0
    ? `${snapshot.keywords.improved} of ${snapshot.keywords.measured} measured keywords improved`
    : snapshot.keywords.tracked > 0
      ? `${snapshot.keywords.tracked} keywords tracked (awaiting ranking measurements)`
      : "0 tracked keywords improved";
  const trafficText = snapshot.performance.trend?.length
    ? `${snapshot.performance.organicTraffic ?? 0} organic sessions`
    : "organic traffic data not connected yet";
  const openTasks = snapshot.tasks.open ?? 0;
  const taskDetail = openTasks ? ` (${snapshot.tasks.inProgress ?? 0} in progress, ${snapshot.tasks.todo ?? 0} to do${snapshot.tasks.blocked ? `, ${snapshot.tasks.blocked} blocked` : ""})` : "";
  return `${clientName} ${health} and ${trafficText}. ${kwText}, and ${snapshot.tasks.completed} delivery tasks are complete${taskDetail}.`;
}

function reportDocument(report: any) {
  const data = report.reportData ?? emptyReportData;
  const health = data.technicalHealth?.averageScore;
  const kwLabel = (data.keywords?.measured ?? 0) > 0 || (data.keywords?.improved ?? 0) > 0
    ? `${data.keywords?.improved ?? 0} (${data.keywords?.measured ?? data.keywords?.improved ?? 0} measured)`
    : `${data.keywords?.tracked ?? 0} tracked (awaiting ranking measurements)`;
  const lines = [
    report.title ?? "SEO performance report",
    `Client: ${report.client?.companyName ?? "Client"}`,
    `Period: ${reportDate(report.periodStart)} - ${reportDate(report.periodEnd)}`,
    "",
    report.summary ?? "",
    "",
    `Technical SEO health: ${health == null ? "No audit yet" : `${health} (${data.technicalHealth?.openIssues ?? 0} open audit checks, ${data.technicalHealth?.resolvedIssues ?? 0} resolved)`}`,
    `Keywords improved: ${kwLabel}`,
    `Keywords declined: ${data.keywords?.declined ?? 0}`,
    `Delivery tasks completed: ${data.tasks?.completed ?? 0}`,
    `Delivery tasks open: ${data.tasks?.open ?? 0} (${data.tasks?.inProgress ?? 0} in progress, ${data.tasks?.todo ?? 0} to do, ${data.tasks?.blocked ?? 0} blocked)`,
  ];
  if (data.tasks?.completedTitles?.length) {
    lines.push("", "Completed work");
    data.tasks.completedTitles.forEach((title: string) => lines.push(`- ${title}`));
  }
  if (data.recommendations?.length) {
    lines.push("", "Recommendations");
    data.recommendations.forEach((item: string) => lines.push(`- ${item}`));
  }
  return lines.join("\n");
}

const emptyReportData = {
  performance: { organicTraffic: 0, clicks: 0, trend: [] },
  keywords: { improved: 0 },
  technicalHealth: { averageScore: null },
  tasks: { completed: 0, completedTitles: [] },
  backlinks: { newLinks: 0 },
  recommendations: [],
};

async function hydrateReport(db: SupabaseClient, report: any) {
  const { data: client, error } = await db
    .from("Client")
    .select("id, companyName, status")
    .eq("id", report.clientId)
    .single();
  if (error) throw error;
  const source = report.reportData ?? {};
  return {
    ...report,
    client,
    summary: source.technicalHealth?.averageScore == null && typeof report.summary === "string"
      ? report.summary.replace(/\bhas an SEO health score of not audited yet\./i, "has not been audited yet.")
      : report.summary,
    reportData: {
      ...emptyReportData,
      ...source,
      performance: { ...emptyReportData.performance, ...source.performance },
      keywords: { ...emptyReportData.keywords, ...source.keywords },
      technicalHealth: {
        ...emptyReportData.technicalHealth,
        ...source.technicalHealth,
      },
      tasks: { ...emptyReportData.tasks, ...source.tasks },
      backlinks: { ...emptyReportData.backlinks, ...source.backlinks },
      recommendations: Array.isArray(source.recommendations)
        ? source.recommendations
        : [],
    },
  };
}

async function hydrateReportsBatch(db: SupabaseClient, reports: any[]) {
  if (!reports.length) return [];
  const clientIds = [...new Set(reports.map((r) => r.clientId).filter(Boolean))];
  const { data: clientRows, error } = clientIds.length
    ? await db.from("Client").select("id, companyName, status").in("id", clientIds)
    : { data: [], error: null };
  if (error) throw error;
  const clientMap = new Map((clientRows ?? []).map((c: any) => [c.id, c]));
  return reports.map((report) => {
    const client = clientMap.get(report.clientId) ?? { id: report.clientId, companyName: "Client", status: "active" };
    const source = report.reportData ?? {};
    return {
      ...report,
      client,
      summary: source.technicalHealth?.averageScore == null && typeof report.summary === "string"
        ? report.summary.replace(/\bhas an SEO health score of not audited yet\./i, "has not been audited yet.")
        : report.summary,
      reportData: {
        ...emptyReportData,
        ...source,
        performance: { ...emptyReportData.performance, ...source.performance },
        keywords: { ...emptyReportData.keywords, ...source.keywords },
        technicalHealth: {
          ...emptyReportData.technicalHealth,
          ...source.technicalHealth,
        },
        tasks: { ...emptyReportData.tasks, ...source.tasks },
        backlinks: { ...emptyReportData.backlinks, ...source.backlinks },
        recommendations: Array.isArray(source.recommendations)
          ? source.recommendations
          : [],
      },
    };
  });
}

export async function reportRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  if (!path.startsWith("/reports") && path !== "/portal/dashboard") return null;
  const user = await authenticate(req, db),
    manage = ["admin", "manager"].includes(user.role);

  if (req.method === "GET" && path === "/reports") {
    const allowedIds = await visibleAgencyClientIds(db, user);
    if (!allowedIds.length) return { status: 200, payload: { reports: [] } };
    let q = db
      .from("Report")
      .select("*")
      .in("clientId", allowedIds)
      .order("createdAt", { ascending: false })
      .limit(100);
    const cid = new URL(req.url).searchParams.get("clientId");
    if (cid) {
      await assertClient(db, user, cid);
      q = q.eq("clientId", cid);
    }
    if (user.role === "client") q = q.eq("status", "approved");
    const { data, error } = await q;
    if (error) throw error;
    return {
      status: 200,
      payload: {
        reports: await hydrateReportsBatch(db, data ?? []),
      },
    };
  }

  if (req.method === "POST" && path === "/reports") {
    if (!manage) throw new HttpError(403, "Insufficient permissions");
    const input = await body(req),
      clientId = requiredString(input.clientId, "clientId");
    const client = await assertClient(db, user, clientId),
      now = new Date().toISOString();
    const start = reportBoundary(input.periodStart), end = reportBoundary(input.periodEnd);
    if (start > end) throw new HttpError(422, "Report start must be on or before the end date");
    if (end.getTime() - start.getTime() > 366 * 86400000) {
      throw new HttpError(422, "Report period cannot exceed 366 days");
    }
    const title = input.title !== undefined ? requiredString(input.title, "title", 2, 200) : null;
    const summaryInput = input.summary !== undefined ? requiredString(input.summary, "summary", 2, 5000) : null;

    end.setUTCDate(end.getUTCDate() + 1);
    const reportData = await buildReportSnapshot(db, clientId, start.toISOString(), end.toISOString());
    const record = {
      id: crypto.randomUUID(),
      clientId,
      title: title ?? `${client.companyName} SEO report`,
      summary: summaryInput ?? reportSummary(client.companyName, reportData),
      periodStart: input.periodStart,
      periodEnd: input.periodEnd,
      reportData,
      status: "draft",
      generatedBy: user.id,
      updatedAt: now,
    };
    const { data, error } = await db
      .from("Report")
      .insert(record)
      .select("*")
      .single();
    if (error) throw error;
    return { status: 201, payload: { report: await hydrateReport(db, data) } };
  }

  const m = path.match(/^\/reports\/([^/]+)(?:\/(pdf|approve|download))?$/);
  if (m) {
    const r = await reportAccess(db, user, m[1]);
    if (req.method === "GET" && !m[2])
      return { status: 200, payload: { report: await hydrateReport(db, r) } };
    if (!manage && m[2] !== "download")
      throw new HttpError(403, "Insufficient permissions");
    if (req.method === "POST" && m[2] === "pdf") {
      const pdfUrl = `edge-report://${r.id}`;
      const { data, error } = await db
        .from("Report")
        .update({ pdfUrl, updatedAt: new Date().toISOString() })
        .eq("id", r.id)
        .select("*")
        .single();
      if (error) throw error;
      return {
        status: 200,
        payload: { report: await hydrateReport(db, data) },
      };
    }
    if (req.method === "PATCH" && m[2] === "approve") {
      const { data, error } = await db
        .from("Report")
        .update({
          status: "approved",
          approvedBy: user.id,
          approvedAt: new Date().toISOString(),
          updatedAt: new Date().toISOString(),
        })
        .eq("id", r.id)
        .select("*")
        .single();
      if (error) throw error;
      return {
        status: 200,
        payload: { report: await hydrateReport(db, data) },
      };
    }
    if (req.method === "GET" && m[2] === "download") {
      const hydrated = await hydrateReport(db, r);
      const text = reportDocument(hydrated);
      return {
        status: 200,
        payload: text,
        contentType: "text/plain",
        headers: {
          "Content-Disposition": `attachment; filename="seo-report-${r.id}.txt"`,
        },
      };
    }
  }

  if (req.method === "GET" && path === "/portal/dashboard") {
    if (user.role !== "client" || !user.clientId)
      throw new HttpError(403, "Insufficient permissions");
    const client = await assertClient(db, user, user.clientId);
    const periodEnd = new Date();
    const periodStart = new Date(periodEnd);
    periodStart.setUTCDate(periodStart.getUTCDate() - 30);
    const [snapshot, approvedRes] = await Promise.all([
      buildReportSnapshot(db, client.id, periodStart.toISOString(), periodEnd.toISOString()),
      db
        .from("Report")
        .select("*")
        .eq("clientId", client.id)
        .eq("status", "approved")
        .order("createdAt", { ascending: false })
        .limit(50),
    ]);
    if (approvedRes.error) throw approvedRes.error;
    const approvedReports = await Promise.all((approvedRes.data ?? []).map((report) => hydrateReport(db, report)));
    return {
      status: 200,
      payload: {
        client: { id: client.id, companyName: client.companyName, status: client.status },
        websites: snapshot.websites,
        performance: snapshot.performance,
        keywordMovement: { improved: snapshot.keywords.improved, declined: snapshot.keywords.declined },
        technicalHealth: snapshot.technicalHealth,
        completedWork: snapshot.tasks.completedTitles,
        currentPriorities: snapshot.tasks.currentPriorities,
        recommendations: snapshot.recommendations,
        approvedReports,
        reports: approvedReports,
        audience: "client",
      },
    };
  }
  return null;
}

export async function aiRoutes(req: Request, path: string, db: SupabaseClient) {
  if (!path.startsWith("/ai")) return null;
  const user = await authenticate(req, db);
  requirePermission(user, "ai:use_internal");
  if (req.method === "GET" && path === "/ai/workflows")
    return {
      status: 200,
      payload: {
        workflows: Object.entries(workflows).map(([type, { label }]) => ({
          type,
          label,
        })),
      },
    };

  if (req.method === "GET" && path === "/ai/history") {
    const allowedIds = await visibleAgencyClientIds(db, user);
    if (!allowedIds.length) return { status: 200, payload: { requests: [] } };
    let q = db
      .from("AiRequest")
      .select("*")
      .in("clientId", allowedIds)
      .order("createdAt", { ascending: false })
      .limit(100);
    const cid = new URL(req.url).searchParams.get("clientId");
    if (cid) {
      await assertClient(db, user, cid);
      q = q.eq("clientId", cid);
    }
    const { data, error } = await q;
    if (error) throw error;
    return { status: 200, payload: { requests: data ?? [] } };
  }

  const hm = path.match(/^\/ai\/history\/([^/]+)(?:\/review)?$/);
  if (hm) {
    const { data, error } = await db
      .from("AiRequest")
      .select("*")
      .eq("id", hm[1])
      .maybeSingle();
    if (error) throw error;
    if (!data)
      throw new HttpError(404, "AI request not found or access denied");
    if (data.clientId) await assertClient(db, user, data.clientId);
    if (req.method === "GET")
      return { status: 200, payload: { request: data } };
    if (req.method === "PATCH" && path.endsWith("/review")) {
      if (!["admin", "manager"].includes(user.role)) throw new HttpError(403, "Insufficient permissions");
      const input = await body(req);
      if (!["approved", "rejected"].includes(String(input.reviewStatus)))
        throw new HttpError(422, "Invalid review status");
      const { data: u, error: e } = await db
        .from("AiRequest")
        .update({
          reviewStatus: input.reviewStatus,
          reviewedBy: user.id,
          reviewedAt: new Date().toISOString(),
        })
        .eq("id", data.id)
        .select("*")
        .single();
      if (e) throw e;
      return { status: 200, payload: { request: u } };
    }
  }

  if (req.method === "POST" && path === "/ai/generate") {
    const input = await body(req),
      type = String(input.type);
    if (!Object.hasOwn(workflows, type))
      throw new HttpError(422, "Unsupported AI workflow");
    const clientId = requiredString(input.clientId, "clientId");
    const client = await assertClient(db, user, clientId);
    const website = input.websiteId ? await assertWebsite(db, user, String(input.websiteId)) : null;
    if (website && website.clientId !== clientId) throw new HttpError(422, "Website must belong to the selected client");
    if (input.instructions != null && (typeof input.instructions !== "string" || input.instructions.length > 2000)) {
      throw new HttpError(422, "Research direction must be 2,000 characters or fewer");
    }
    const direction = String(input.instructions ?? "").trim();
    const started = Date.now();
    const ctx = await loadSeoWorkspaceContext(db, user, clientId, website, type);
    const denoEnv = (globalThis as { Deno?: { env?: { get?: (key: string) => string | undefined } } }).Deno?.env;
    const geminiApiKey = denoEnv?.get?.("GEMINI_API_KEY") ?? "";
    const geminiModel = denoEnv?.get?.("GEMINI_MODEL") ?? "";
    const result = await generateHybridWorkspaceDraft({
      type,
      client,
      website,
      ...ctx,
      instructions: direction,
      apiKey: geminiApiKey,
      model: geminiModel || undefined,
    });
    const record = {
      id: crypto.randomUUID(),
      userId: user.id,
      clientId,
      websiteId: input.websiteId ?? null,
      requestType: type,
      provider: result.provider === "gemini" ? "gemini" : "workspace-evidence",
      model: result.model || "sldm-seo-intelligence-v2",
      status: "completed",
      reviewStatus: "pending",
      inputPayload: { type, clientId, websiteId: website?.id ?? null, instructions: direction },
      outputText: result.text,
      outputPayload: {
        version: 1,
        draft: result.draft,
        evidence: result.evidence,
        topics: result.topics,
        providerRequestId: result.providerRequestId ?? null,
        fallbackReason: result.fallbackReason ?? null,
      },
      durationMs: Date.now() - started,
    };
    const { data, error } = await db
      .from("AiRequest")
      .insert(record)
      .select("*")
      .single();
    if (error) throw error;
    return { status: 201, payload: { request: data } };
  }
  return null;
}
