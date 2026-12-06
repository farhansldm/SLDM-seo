import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate, clientsFor, requirePermission } from "./_shared/auth.ts";
import { assertClient, assertWebsite } from "./_shared/data.ts";
import { body, HttpError, requiredString } from "./_shared/http.ts";
const workflows = {
  keyword_expansion: "Keyword research expansion",
  backlink_prospects: "Backlink prospect research",
  ranking_explanation: "Ranking explanation",
  content_brief: "Content brief",
  audit_summary: "Technical audit summary",
  report_summary: "Report executive summary",
};
async function reportAccess(db: SupabaseClient, user: any, id: string) {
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
  const keywords = websiteIds.length
    ? await db.from("Keyword").select("id").in("websiteId", websiteIds)
    : { data: [], error: null };
  if (keywords.error) throw keywords.error;
  const keywordIds = (keywords.data ?? []).map((keyword) => keyword.id);
  const rankings = keywordIds.length
    ? await db.from("KeywordRanking").select("keywordId, rankPosition, recordedAt").in("keywordId", keywordIds)
      .neq("source", "mock").gte("recordedAt", start).lt("recordedAt", end)
    : { data: [], error: null };
  if (rankings.error) throw rankings.error;
  const byKeyword = new Map<string, { rankPosition: number; recordedAt: string }[]>();
  for (const ranking of rankings.data ?? []) {
    if (ranking.rankPosition == null) continue;
    const rows = byKeyword.get(ranking.keywordId) ?? [];
    rows.push(ranking);
    byKeyword.set(ranking.keywordId, rows);
  }
  let improved = 0;
  let declined = 0;
  for (const rows of byKeyword.values()) {
    rows.sort((a, b) => String(a.recordedAt).localeCompare(String(b.recordedAt)));
    const latest = rows.at(-1)?.rankPosition;
    const previous = rows.at(-2)?.rankPosition;
    if (latest == null || previous == null || latest === previous) continue;
    if (latest < previous) improved += 1;
    else declined += 1;
  }
  const { data: tasks, error: taskError } = await db.from("Task").select("title, status, priority")
    .eq("clientId", clientId).gte("createdAt", start).lt("createdAt", end);
  if (taskError) throw taskError;
  const inPeriod = tasks ?? [];
  const completed = inPeriod.filter((task) => task.status === "done");
  const open = inPeriod.filter((task) => !["done", "cancelled"].includes(task.status));
  const recommendations = open.filter((task) => ["urgent", "high"].includes(task.priority)).map((task) => `Priority task: ${task.title}`);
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
    performance: {
      organicTraffic: trend.length ? trend.reduce((total, day) => total + day.organicTraffic, 0) : null,
      clicks: trend.length ? trend.reduce((total, day) => total + day.clicks, 0) : null,
      impressions: trend.length ? trend.reduce((total, day) => total + day.impressions, 0) : null,
      trend,
    },
    keywords: { improved, declined, tracked: keywordIds.length },
    technicalHealth: { averageScore, openIssues: 0, highlights: [] },
    tasks: {
      completed: completed.length,
      open: open.length,
      completedTitles: completed.slice(0, 12).map((task) => task.title),
    },
    backlinks: { newLinks: 0 },
    recommendations,
  };
}

function reportSummary(clientName: string, snapshot: any) {
  const score = snapshot.technicalHealth.averageScore;
  const health = score == null ? "has not been audited yet" : `has an SEO health score of ${score}`;
  return `${clientName} ${health}. ${snapshot.keywords.improved} tracked keywords improved and ${snapshot.tasks.completed} tasks are complete.`;
}

function reportDocument(report: any) {
  const data = report.reportData ?? emptyReportData;
  const health = data.technicalHealth?.averageScore;
  const lines = [
    report.title ?? "SEO performance report",
    `Client: ${report.client?.companyName ?? "Client"}`,
    `Period: ${reportDate(report.periodStart)} - ${reportDate(report.periodEnd)}`,
    "",
    report.summary ?? "",
    "",
    `SEO health: ${health == null ? "No audit yet" : health}`,
    `Keywords improved: ${data.keywords?.improved ?? 0}`,
    `Keywords declined: ${data.keywords?.declined ?? 0}`,
    `Completed tasks: ${data.tasks?.completed ?? 0}`,
    `Open tasks: ${data.tasks?.open ?? 0}`,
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
  technicalHealth: { averageScore: 0 },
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
export async function reportRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  if (!path.startsWith("/reports") && path !== "/portal/dashboard") return null;
  const user = await authenticate(req, db),
    manage = ["admin", "manager"].includes(user.role),
    ids = clientsFor(user);
  if (req.method === "GET" && path === "/reports") {
    let q = db
      .from("Report")
      .select("*")
      .order("createdAt", { ascending: false });
    if (ids !== null) {
      if (!ids.length) return { status: 200, payload: { reports: [] } };
      q = q.in("clientId", ids);
    }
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
        reports: await Promise.all(
          (data ?? []).map((report) => hydrateReport(db, report)),
        ),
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
    end.setUTCDate(end.getUTCDate() + 1);
    const reportData = await buildReportSnapshot(db, clientId, start.toISOString(), end.toISOString());
    const record = {
      id: crypto.randomUUID(),
      clientId,
      title: input.title ?? `${client.companyName} SEO report`,
      summary: input.summary ?? reportSummary(client.companyName, reportData),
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
    if (user.role !== "client")
      throw new HttpError(403, "Insufficient permissions");
    const client = await assertClient(db, user, user.clientId);
    const { data, error } = await db
      .from("Report")
      .select("*")
      .eq("clientId", client.id)
      .eq("status", "approved")
      .order("createdAt", { ascending: false });
    if (error) throw error;
    return {
      status: 200,
      payload: {
        client: { id: client.id, companyName: client.companyName, status: client.status },
        reports: await Promise.all(
          (data ?? []).map((report) => hydrateReport(db, report)),
        ),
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
        workflows: Object.entries(workflows).map(([type, label]) => ({
          type,
          label,
        })),
      },
    };
  if (req.method === "GET" && path === "/ai/history") {
    let q = db
      .from("AiRequest")
      .select("*")
      .eq("userId", user.id)
      .order("createdAt", { ascending: false });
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
      .eq("userId", user.id)
      .maybeSingle();
    if (error) throw error;
    if (!data)
      throw new HttpError(404, "AI request not found or access denied");
    if (req.method === "GET")
      return { status: 200, payload: { request: data } };
    if (req.method === "PATCH" && path.endsWith("/review")) {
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
    if (!(type in workflows))
      throw new HttpError(422, "Unsupported AI workflow");
    const clientId = requiredString(input.clientId, "clientId");
    const client = await assertClient(db, user, clientId);
    const website = input.websiteId ? await assertWebsite(db, user, String(input.websiteId)) : null;
    const note = String(input.instructions ?? "").trim();
    const analystContext = note
      ? `\n\n## Analyst context\nClient: ${client.companyName}\nWebsite: ${website?.domain ?? "not selected"}\n${note}`
      : "";
    const outputText = `# ${workflows[type as keyof typeof workflows]}\n\n## Findings\nResearch prepared from the selected account data.\n\n## Recommended actions\n1. Validate the available evidence.\n2. Prioritize the highest-impact opportunity.\n3. Review this draft before client use.${analystContext}`;
    const record = {
      id: crypto.randomUUID(),
      userId: user.id,
      clientId,
      websiteId: input.websiteId ?? null,
      requestType: type,
      provider: "edge-mock",
      model: "structured-template",
      status: "completed",
      reviewStatus: "pending",
      inputPayload: input,
      outputText,
      outputPayload: { source: "account_context" },
      durationMs: 1,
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
