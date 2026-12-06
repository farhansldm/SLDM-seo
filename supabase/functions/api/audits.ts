import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate, requirePermission } from "./_shared/auth.ts";
import { assertWebsite } from "./_shared/data.ts";
import { body, HttpError } from "./_shared/http.ts";
const read = [
    "website:manage_all",
    "website:manage_assigned",
    "website:view_assigned",
    "website:view_own_safe",
  ],
  manage = ["website:manage_all", "website:manage_assigned"];
async function run(db: SupabaseClient, id: string) {
  const { data, error } = await db
    .from("CrawlRun")
    .select("*")
    .eq("id", id)
    .maybeSingle();
  if (error) throw error;
  if (!data) throw new HttpError(404, "Audit not found");
  const { data: urls, error: ue } = await db
    .from("CrawledUrl")
    .select("*")
    .eq("crawlRunId", id);
  if (ue) throw ue;
  const { data: checks, error: ce } = await db
    .from("TechnicalCheck")
    .select("*")
    .eq("crawlRunId", id);
  if (ce) throw ce;
  const allChecks = checks ?? [];
  return {
    ...data,
    crawledUrls: (urls ?? []).map((url) => ({
      ...url,
      checks: allChecks.filter((check) => check.crawledUrlId === url.id),
    })),
    checks: allChecks,
  };
}

function summarize(crawlRun: Awaited<ReturnType<typeof run>>) {
  const openChecks = crawlRun.checks.filter((check) => check.status === "open");
  const checks = {
    total: openChecks.length,
    critical: openChecks.filter((check) => check.severity === "critical").length,
    high: openChecks.filter((check) => check.severity === "high").length,
    medium: openChecks.filter((check) => check.severity === "medium").length,
    low: openChecks.filter((check) => check.severity === "low").length,
  };
  const penalty = checks.critical * 20 + checks.high * 10 + checks.medium * 4 + checks.low;
  return { score: Math.max(0, 100 - penalty), checks };
}

function targetUrl(domain: string) {
  const url = new URL(/^https?:\/\//i.test(domain) ? domain : `https://${domain}`);
  const hostname = url.hostname.toLowerCase();
  if (
    hostname === "localhost" ||
    hostname.endsWith(".local") ||
    /^127\./.test(hostname) ||
    /^10\./.test(hostname) ||
    /^192\.168\./.test(hostname) ||
    /^169\.254\./.test(hostname) ||
    /^172\.(1[6-9]|2\d|3[01])\./.test(hostname) ||
    hostname === "::1"
  ) throw new HttpError(422, "Private network websites cannot be audited");
  return url;
}

function matchContent(html: string, pattern: RegExp) {
  return html.match(pattern)?.[1]?.replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim() ?? null;
}

async function readHomepage(response: Response) {
  const maxBytes = 2_000_000;
  if (Number(response.headers.get("content-length")) > maxBytes) {
    await response.body?.cancel();
    throw new HttpError(422, "Website response is too large to audit safely");
  }
  const reader = response.body?.getReader();
  if (!reader) return "";
  const decoder = new TextDecoder();
  let bytes = 0, html = "";
  try {
    while (true) {
      const chunk = await reader.read();
      if (chunk.done) return html + decoder.decode();
      bytes += chunk.value.byteLength;
      if (bytes > maxBytes) {
        await reader.cancel();
        throw new HttpError(422, "Website response is too large to audit safely");
      }
      html += decoder.decode(chunk.value, { stream: true });
    }
  } finally {
    reader.releaseLock();
  }
}
export async function auditRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  if (!path.includes("audit") && !path.startsWith("/technical-checks"))
    return null;
  const user = await authenticate(req, db);
  const wm = path.match(/^\/websites\/([^/]+)\/audits(?:\/run)?$/);
  if (wm) {
    const w = await assertWebsite(db, user, wm[1]);
    if (req.method === "GET") {
      requirePermission(user, ...read);
      const { data, error } = await db
        .from("CrawlRun")
        .select("*")
        .eq("websiteId", w.id)
        .order("startedAt", { ascending: false });
      if (error) throw error;
      const detailedRuns = await Promise.all((data ?? []).map((item) => run(db, item.id)));
      return {
        status: 200,
        payload: {
          runs: detailedRuns.map((item) => ({ ...item, ...summarize(item) })),
        },
      };
    }
    if (req.method === "POST" && path.endsWith("/run")) {
      requirePermission(user, ...manage);
      const id = crypto.randomUUID(),
        now = new Date().toISOString(),
        record = {
          id,
          agencyId: user.agencyId,
          clientId: w.clientId,
          websiteId: w.id,
          status: "running",
          startedAt: now,
          totalUrls: 0,
          source: "live",
          triggeredBy: user.id,
        };
      const { error } = await db.from("CrawlRun").insert(record);
      if (error) throw error;
      try {
        const url = targetUrl(w.domain);
        const startedAt = performance.now();
        let response: Response, html: string;
        try {
          response = await fetch(url, {
            redirect: "follow",
            signal: AbortSignal.timeout(12_000),
            headers: { "User-Agent": "SLDM-SEO-Audit/1.0" },
          });
          html = await readHomepage(response);
        } catch (error) {
          if (error instanceof HttpError) throw error;
          throw new HttpError(422, "The website could not be reached. Confirm the homepage is accessible over HTTPS.");
        }
        const title = matchContent(html, /<title[^>]*>([\s\S]*?)<\/title>/i);
        const metaDescription = html.match(/<meta[^>]+name=["']description["'][^>]+content=["']([^"']*)["']/i)?.[1]
          ?? html.match(/<meta[^>]+content=["']([^"']*)["'][^>]+name=["']description["']/i)?.[1]
          ?? null;
        const h1 = matchContent(html, /<h1[^>]*>([\s\S]*?)<\/h1>/i);
        const canonicalUrl = html.match(/<link[^>]+rel=["']canonical["'][^>]+href=["']([^"']*)["']/i)?.[1] ?? null;
        const noindex = /<meta[^>]+name=["']robots["'][^>]+content=["'][^"']*noindex/i.test(html);
        const urlId = crypto.randomUUID();
        const loadTimeMs = Math.round(performance.now() - startedAt);
        const { error: urlError } = await db.from("CrawledUrl").insert({
          id: urlId,
          crawlRunId: id,
          websiteId: w.id,
          url: response.url,
          statusCode: response.status,
          title,
          metaDescription,
          h1,
          canonicalUrl,
          isIndexable: response.ok && !noindex,
          wordCount: html.replace(/<script[\s\S]*?<\/script>|<style[\s\S]*?<\/style>|<[^>]+>/gi, " ").trim().split(/\s+/).filter(Boolean).length,
          loadTimeMs,
          depth: 0,
        });
        if (urlError) throw urlError;
        const observed = [
          { checkType: "http_status", pass: response.ok, severity: "critical", description: `Homepage returned HTTP ${response.status}`, recommendation: "Restore a successful 2xx response." },
          { checkType: "title", pass: Boolean(title), severity: "high", description: title ? `Title: ${title}` : "Homepage title is missing", recommendation: "Add a unique, descriptive title element." },
          { checkType: "meta_description", pass: Boolean(metaDescription), severity: "medium", description: metaDescription ? `Meta description: ${metaDescription}` : "Meta description is missing", recommendation: "Add a concise description aligned to search intent." },
          { checkType: "h1", pass: Boolean(h1), severity: "medium", description: h1 ? `H1: ${h1}` : "Homepage H1 is missing", recommendation: "Add one clear primary heading." },
          { checkType: "load_time", pass: true, severity: "low", description: `Homepage loaded in ${loadTimeMs} ms`, recommendation: "Keep the page responsive for searchers." },
          { checkType: "noindex", pass: !noindex, severity: "critical", description: noindex ? "Homepage is marked noindex" : "Homepage is indexable", recommendation: "Remove noindex if this page should appear in search." },
        ];
        const checks = observed.map((check) => ({
          id: crypto.randomUUID(),
          crawlRunId: id,
          crawledUrlId: urlId,
          status: check.pass ? "pass" : "open",
          checkType: check.checkType,
          severity: check.pass ? "info" : check.severity,
          description: check.description,
          recommendation: check.pass ? "Checked during the crawl." : check.recommendation,
        }));
        if (checks.length) {
          const { error: checkError } = await db.from("TechnicalCheck").insert(checks);
          if (checkError) throw checkError;
        }
        const completedAt = new Date().toISOString();
        const { error: runError } = await db.from("CrawlRun").update({ status: "completed", completedAt, totalUrls: 1 }).eq("id", id);
        if (runError) throw runError;
        const createdRun = await run(db, id);
        const summary = summarize(createdRun);
        const { error: websiteError } = await db.from("Website").update({ lastAuditAt: completedAt, seoScore: summary.score }).eq("id", w.id);
        if (websiteError) throw websiteError;
        return { status: 200, payload: { run: createdRun, summary, comparison: null } };
      } catch (crawlError) {
        await db.from("CrawlRun").update({ status: "failed", completedAt: new Date().toISOString() }).eq("id", id);
        throw crawlError;
      }
    }
  }
  const rm = path.match(/^\/audits\/([^/]+)$/);
  if (req.method === "GET" && rm) {
    const r = await run(db, rm[1]);
    await assertWebsite(db, user, r.websiteId);
    requirePermission(user, ...read);
    return {
      status: 200,
      payload: { run: r, summary: summarize(r), comparison: null },
    };
  }
  const cm = path.match(
    /^\/technical-checks\/([^/]+)\/(create-task|resolution)$/,
  );
  if (cm) {
    requirePermission(user, ...manage);
    const { data: check, error } = await db
      .from("TechnicalCheck")
      .select("*")
      .eq("id", cm[1])
      .maybeSingle();
    if (error) throw error;
    if (!check) throw new HttpError(404, "Technical check not found");
    const r = await run(db, check.crawlRunId);
    const w = await assertWebsite(db, user, r.websiteId);
    if (req.method === "PATCH" && cm[2] === "resolution") {
      const input = await body(req),
        resolved = Boolean(input.resolved);
      const { data, error: e } = await db
        .from("TechnicalCheck")
        .update({
          status: resolved ? "resolved" : "open",
          resolvedAt: resolved ? new Date().toISOString() : null,
        })
        .eq("id", check.id)
        .select("*")
        .single();
      if (e) throw e;
      return { status: 200, payload: { check: data } };
    }
    if (req.method === "POST" && cm[2] === "create-task") {
      const id = crypto.randomUUID();
      const { data, error: e } = await db
        .from("Task")
        .insert({
          id,
          clientId: w.clientId,
          websiteId: w.id,
          createdBy: user.id,
          title: check.description ?? `Resolve ${check.checkType}`,
          category: "technical_seo",
          priority: ["critical", "high"].includes(check.severity) ? "high" : ["medium", "low"].includes(check.severity) ? check.severity : "medium",
          status: "todo",
        })
        .select("*")
        .single();
      if (e) throw e;
      return { status: 201, payload: { task: data } };
    }
  }
  return null;
}
