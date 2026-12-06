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
  const measured = metrics.filter((x) => x.source !== "mock");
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
      r.averagePosition = r.positionTotal / r.positionWeight;
    }
    r.ctr = r.impressions ? r.clicks / r.impressions : null;
    byDate.set(date, r);
  }
  const traffic = [...byDate.values()].map(({ positionTotal: _total, positionWeight: _weight, ...row }) => row),
    latest = traffic.at(-1) ?? {},
    latestMeasured = measured[0],
    open = tasks.filter((x) => !["done", "cancelled"].includes(x.status)),
    payload: any = {
      website: { id: w.id, domain: w.domain, clientId: w.clientId },
      client,
      freshness: {
        mode: latestMeasured ? "live" : w.isMock || metrics.length ? "mock" : "unconnected",
        lastUpdatedAt: latestMeasured?.recordedAt ?? metrics[0]?.recordedAt ?? null,
      },
      kpis: {
        organicTraffic: latest.organicTraffic ?? null,
        clicks: latest.clicks ?? null,
        impressions: latest.impressions ?? null,
        ctr: latest.ctr ?? null,
        averagePosition: latest.averagePosition ?? null,
        seoScore: w.seoScore ?? audits[0]?.overallScore ?? null,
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
