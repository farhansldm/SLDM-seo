import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import type { AppUser } from "./auth.ts";

const empty = { data: [], error: null };

export async function loadSeoWorkspaceContext(
  db: SupabaseClient,
  user: AppUser,
  clientId: string,
  website: any,
  type: string,
) {
  const siteId = website?.id;
  const loadKeywords = ["keyword_expansion", "ranking_explanation", "content_brief", "report_summary", "audit_summary"].includes(type);
  const loadTasks = ["audit_summary", "report_summary"].includes(type);
  const loadCompetitors = ["backlink_prospects", "report_summary", "ranking_explanation"].includes(type);
  const loadAudit = true;

  let taskQuery = db.from("Task").select("title,category,status,priority,deadline").eq("clientId", clientId);
  if (siteId) taskQuery = taskQuery.eq("websiteId", siteId);
  if (user.role === "employee") taskQuery = taskQuery.eq("assignedTo", user.id);

  const [kw, run, tasksRes, metricsRes, rivalsRes] = await Promise.all([
    siteId && loadKeywords
      ? db.from("Keyword").select("id,keyword,intent,location,device,targetPage,searchVolume,difficulty").eq("websiteId", siteId).order("createdAt", { ascending: false }).limit(50)
      : empty,
    siteId && loadAudit
      ? db.from("CrawlRun").select("*").eq("websiteId", siteId).eq("clientId", clientId).eq("status", "completed").order("completedAt", { ascending: false }).limit(1)
      : empty,
    loadTasks ? taskQuery.order("createdAt", { ascending: false }).limit(25) : empty,
    siteId
      ? db.from("PageMetric").select("recordedAt,url,source,clicks,impressions,organicSessions,avgPosition").eq("websiteId", siteId).order("recordedAt", { ascending: false }).limit(30)
      : empty,
    siteId && loadCompetitors
      ? db.from("Competitor").select("id,domain,priority,source").eq("websiteId", siteId).eq("clientId", clientId).limit(10)
      : empty,
  ]);

  for (const result of [kw, run, tasksRes, metricsRes, rivalsRes]) {
    if (result.error) throw result.error;
  }

  const latestRun = run.data?.[0] ?? null;
  const keywordIds = (kw.data ?? []).map((row: any) => row.id).filter(Boolean);
  const competitorIds = (rivalsRes.data ?? []).map((row: any) => row.id).filter(Boolean);

  const loadDirectBacklinks = ["backlink_prospects", "report_summary"].includes(type);
  const [rankingsRes, crawledUrlsRes, checksRes, linksRes, siteLinksRes] = await Promise.all([
    keywordIds.length
      ? db.from("KeywordRanking").select("keywordId,rankPosition,recordedAt,source").in("keywordId", keywordIds).order("recordedAt", { ascending: false }).limit(200)
      : empty,
    latestRun
      ? db.from("CrawledUrl").select("*").eq("crawlRunId", latestRun.id).limit(40)
      : empty,
    latestRun
      ? db.from("TechnicalCheck").select("*").eq("crawlRunId", latestRun.id).limit(80)
      : empty,
    competitorIds.length
      ? db.from("CompetitorBacklink").select("competitorId,sourceUrl,targetUrl,domainAuthority,anchorText,isDofollow,source").in("competitorId", competitorIds).limit(30)
      : empty,
    siteId && loadDirectBacklinks
      ? db.from("Backlink").select("websiteId,sourceUrl,targetUrl,domainAuthority,anchorText,isDofollow,source").eq("websiteId", siteId).limit(30)
      : empty,
  ]);

  for (const result of [rankingsRes, crawledUrlsRes, checksRes, linksRes, siteLinksRes]) {
    if (result.error) throw result.error;
  }

  return {
    crawlRun: latestRun,
    crawledUrls: crawledUrlsRes.data ?? [],
    checks: checksRes.data ?? [],
    keywords: kw.data ?? [],
    rankings: rankingsRes.data ?? [],
    metrics: metricsRes.data ?? [],
    tasks: tasksRes.data ?? [],
    competitors: rivalsRes.data ?? [],
    backlinks: siteLinksRes.data ?? [],
    competitorBacklinks: linksRes.data ?? [],
  };
}
