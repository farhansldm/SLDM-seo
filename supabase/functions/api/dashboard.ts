import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate } from "./_shared/auth.ts";
import { assertWebsite } from "./_shared/data.ts";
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
    db.from("PageMetric").select("*").eq("websiteId", w.id).order("recordedAt"),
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
  ]);
  for (const x of tables) if (x.error) throw x.error;
  const [metrics, keywords, backlinks, tasks, competitors, audits] = tables.map(
    (x) => x.data ?? [],
  );
  const { data: client, error: clientError } = await db
    .from("Client")
    .select("id, companyName")
    .eq("id", w.clientId)
    .single();
  if (clientError) throw clientError;
  const byDate = new Map<string, any>();
  for (const x of metrics) {
    const date = String(x.recordedAt).slice(0, 10),
      r = byDate.get(date) ?? {
        date,
        clicks: 0,
        impressions: 0,
        organicTraffic: 0,
        averagePosition: 0,
        ctr: 0,
      };
    r.clicks += x.clicks ?? 0;
    r.impressions += x.impressions ?? 0;
    r.organicTraffic += x.organicSessions ?? 0;
    r.averagePosition = Number(x.avgPosition ?? 0);
    r.ctr = r.impressions ? r.clicks / r.impressions : 0;
    byDate.set(date, r);
  }
  const traffic = [...byDate.values()],
    latest = traffic.at(-1) ?? {},
    open = tasks.filter((x) => x.status !== "done"),
    payload: any = {
      website: { id: w.id, domain: w.domain, clientId: w.clientId },
      client,
      freshness: {
        mode: w.isMock ? "mock" : "live",
        lastUpdatedAt: w.lastAuditAt,
        label: w.isMock ? "Mock data" : "Live data",
      },
      kpis: {
        organicTraffic: latest.organicTraffic ?? 0,
        clicks: latest.clicks ?? 0,
        impressions: latest.impressions ?? 0,
        ctr: latest.ctr ?? 0,
        averagePosition: latest.averagePosition ?? 0,
        seoScore: w.seoScore ?? audits[0]?.overallScore ?? 0,
        rankingMovement: {
          improved: 0,
          declined: 0,
          unchanged: keywords.length,
          top3: 0,
          top10: 0,
          top100: 0,
        },
        auditHealth: {
          openIssues: 0,
          criticalIssues: 0,
          score: w.seoScore ?? 0,
        },
        backlinks: backlinks.length,
        tasks: {
          open: open.length,
          overdue: open.filter(
            (x) => x.deadline && new Date(x.deadline) < new Date(),
          ).length,
          completed: tasks.filter((x) => x.status === "done").length,
        },
      },
      trends: { traffic, ranking: [], distribution: [], keywordMovement: [] },
      topPages: [],
      topKeywords: [],
      shareOfVoice: [],
      competitors: competitors.map((x) => ({
        id: x.id,
        name: x.name ?? x.domain,
        domain: x.domain,
        priority: x.priority,
        keywordCount: 0,
      })),
      backlinks: backlinks.slice(0, 20),
      audience: user.role === "client" ? "client" : "internal",
    };
  if (user.role !== "client")
    payload.operations = { openTasks: open, latestAudit: audits[0] ?? null };
  if (m[2] === "summary")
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
  if (m[2] === "traffic-trend")
    return {
      status: 200,
      payload: {
        website: payload.website,
        freshness: payload.freshness,
        traffic,
        audience: payload.audience,
      },
    };
  return { status: 200, payload };
}
