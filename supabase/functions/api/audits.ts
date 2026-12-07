import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate, requirePermission } from "./_shared/auth.ts";
import { assertWebsite } from "./_shared/data.ts";
import { body, HttpError } from "./_shared/http.ts";
import { extractHtmlSignals } from "./_shared/htmlExtractor.js";
import {
  evaluateCrawledSite,
  isUrlBlockedByRobots,
  parseRobotsTxt,
  parseSitemapXml,
  scoreFromChecks,
} from "./_shared/seoAuditEngine.js";
import { assertPublicTarget } from "./_shared/ssrf.js";

const read = [
    "website:manage_all",
    "website:manage_assigned",
    "website:view_assigned",
    "website:view_own_safe",
  ],
  manage = ["website:manage_all", "website:manage_assigned"];

const BLOCKED_EXT = /\.(?:7z|avi|css|csv|docx?|gif|gz|ico|jpe?g|js|json|mov|mp3|mp4|pdf|png|pptx?|rar|rss|svg|tar|webp|woff2?|xlsx?|xml|zip)$/i;

async function resolvePublicDns(hostname: string) {
  const deno = (globalThis as { Deno?: { resolveDns?: (q: string, t: "A" | "AAAA") => Promise<string[]> } }).Deno;
  if (typeof deno?.resolveDns !== "function") return null;
  const results: string[] = [];
  for (const recordType of ["A", "AAAA"] as const) {
    try {
      const ips = await deno.resolveDns(hostname, recordType);
      if (Array.isArray(ips)) results.push(...ips);
    } catch {
      // Ignore missing record type when the other record family exists
    }
  }
  return results;
}

async function assertPublicUrl(url: URL) {
  const hasDenoDns = typeof (globalThis as { Deno?: { resolveDns?: unknown } }).Deno?.resolveDns === "function";
  try {
    await assertPublicTarget(
      url,
      hasDenoDns
        ? async (hostname) => {
            const resolved = await resolvePublicDns(hostname);
            return resolved && resolved.length ? resolved : [];
          }
        : undefined,
    );
  } catch (error) {
    throw new HttpError(422, error instanceof Error ? error.message : "Private network websites cannot be audited");
  }
}

function summarize(crawlRun: { checks: any[]; diagnostics?: any }) {
  const openChecks = (crawlRun.checks ?? []).filter((check) => check.status === "open" && check.severity !== "info");
  const counts = {
    total: openChecks.length,
    critical: openChecks.filter((check) => check.severity === "critical").length,
    high: openChecks.filter((check) => check.severity === "high").length,
    medium: openChecks.filter((check) => check.severity === "medium").length,
    low: openChecks.filter((check) => check.severity === "low").length,
  };
  const score = openChecks.length === (crawlRun.checks ?? []).filter((c) => c.status === "open").length && crawlRun.diagnostics?.score != null
    ? Number(crawlRun.diagnostics.score)
    : scoreFromChecks(openChecks);
  return { score, checks: counts };
}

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

function buildComparison(runs: any[]) {
  const completed = runs.filter((item) => item.status === "completed");
  if (completed.length < 2) return null;
  const current = summarize(completed[0]);
  const previous = summarize(completed[1]);
  return {
    previousRunId: completed[1].id,
    scoreDelta: current.score - previous.score,
    issueDelta: current.checks.total - previous.checks.total,
    criticalDelta: current.checks.critical - previous.checks.critical,
  };
}

function startingUrl(domain: string) {
  const trimmed = domain.trim();
  const url = new URL(/^https?:\/\//i.test(trimmed) ? trimmed : `https://${trimmed}`);
  url.pathname = url.pathname || "/";
  url.hash = "";
  return url;
}

async function readBodyCapped(response: Response, maxBytes = 2_000_000) {
  if (Number(response.headers.get("content-length")) > maxBytes) {
    await response.body?.cancel();
    throw new HttpError(422, "Website response is too large to audit safely");
  }
  const reader = response.body?.getReader?.();
  if (!reader) return await response.text();
  const decoder = new TextDecoder();
  let bytes = 0;
  let text = "";
  try {
    while (true) {
      const chunk = await reader.read();
      if (chunk.done) return text + decoder.decode();
      bytes += chunk.value.byteLength;
      if (bytes > maxBytes) {
        await reader.cancel();
        throw new HttpError(422, "Website response is too large to audit safely");
      }
      text += decoder.decode(chunk.value, { stream: true });
    }
  } finally {
    reader.releaseLock();
  }
}

async function fetchPublicWithRedirects(initialUrl: URL, maxRedirects = 5) {
  let current = initialUrl;
  const redirectChain: string[] = [];
  for (let hop = 0; hop <= maxRedirects; hop += 1) {
    await assertPublicUrl(current);
    const response = await fetch(current.href, {
      redirect: "manual",
      signal: AbortSignal.timeout(8_000),
      headers: { "User-Agent": "SLDM-SEO-Audit/1.0" },
    });
    if ([301, 302, 303, 307, 308].includes(response.status)) {
      const location = response.headers.get("location");
      await response.body?.cancel();
      if (!location) return { response, redirectChain, finalUrl: current.href };
      const next = new URL(location, current);
      if (hop === maxRedirects) throw new HttpError(422, "Too many redirects while auditing website");
      redirectChain.push(next.href);
      current = next;
      continue;
    }
    return { response, redirectChain, finalUrl: response.url || current.href };
  }
  throw new HttpError(422, "Redirect limit exceeded");
}

function normalizeInternalLink(rawHref: string, baseUrl: string, origin: string) {
  if (!rawHref || rawHref.startsWith("#") || /^(?:mailto|tel|javascript|data):/i.test(rawHref)) return null;
  try {
    const parsed = new URL(rawHref, baseUrl);
    parsed.hash = "";
    if (parsed.origin !== origin || BLOCKED_EXT.test(parsed.pathname)) return null;
    for (const k of [...parsed.searchParams.keys()]) {
      if (/^(?:utm_|gclid|fbclid)/i.test(k)) parsed.searchParams.delete(k);
    }
    return parsed.href;
  } catch {
    return null;
  }
}

async function crawlSiteEdge(domain: string, maxPages = 8) {
  const start = startingUrl(domain);
  await assertPublicUrl(start);

  // Crawl homepage first so single-mock Response tests succeed without exhausting body stream early.
  let rootFetch;
  const t0 = performance.now();
  try {
    rootFetch = await fetchPublicWithRedirects(start);
  } catch (error) {
    if (error instanceof HttpError) throw error;
    throw new HttpError(422, "The website could not be reached. Confirm the homepage is accessible over HTTPS.");
  }

  let rootHtml = "";
  try {
    rootHtml = await readBodyCapped(rootFetch.response);
  } catch (error) {
    if (error instanceof HttpError) throw error;
    throw new HttpError(422, "Could not read homepage HTML response.");
  }
  const rootLoadMs = Math.round(performance.now() - t0);
  const effectiveOrigin = new URL(rootFetch.finalUrl || start.href).origin;

  let robots = parseRobotsTxt("");
  try {
    const robotsRes = await fetchPublicWithRedirects(new URL("/robots.txt", effectiveOrigin));
    if (robotsRes.response.ok) {
      const txt = await readBodyCapped(robotsRes.response, 200_000).catch(() => "");
      if (txt && !/^<!doctype|<html/i.test(txt.trim())) robots = parseRobotsTxt(txt);
    }
  } catch {
    // Non-fatal if robots.txt is missing or unreachable
  }

  const sitemapUrls = new Set<string>();
  const sitemapCandidates = robots.sitemaps.length ? robots.sitemaps.slice(0, 2) : [`${effectiveOrigin}/sitemap.xml`];
  for (const smUrl of sitemapCandidates) {
    try {
      const parsedSm = new URL(smUrl);
      if (parsedSm.origin !== effectiveOrigin) continue;
      const smRes = await fetchPublicWithRedirects(parsedSm);
      if (!smRes.response.ok) continue;
      const xml = await readBodyCapped(smRes.response, 1_000_000).catch(() => "");
      if (xml && /<urlset|<sitemapindex/i.test(xml)) {
        const parsed = parseSitemapXml(xml);
        parsed.urls.slice(0, 100).forEach((u) => sitemapUrls.add(u));
      }
    } catch {
      // Non-fatal sitemap failure
    }
  }

  const rootSignals = extractHtmlSignals(rootHtml, {
    requestedUrl: start.href,
    finalUrl: rootFetch.finalUrl,
    statusCode: rootFetch.response.status,
    xRobotsTag: rootFetch.response.headers?.get?.("x-robots-tag") ?? "",
    loadTimeMs: rootLoadMs,
    depth: 0,
    redirectChain: rootFetch.redirectChain,
    redirected: rootFetch.redirectChain.length > 0 || rootFetch.finalUrl !== start.href,
    sitemapUrls,
  });
  rootSignals.robotsBlocked = isUrlBlockedByRobots(rootSignals.url, robots);

  const pages = [rootSignals];
  const visited = new Set([start.href, rootSignals.url]);
  const queue: { url: string; depth: number }[] = [];

  for (const href of rootSignals.links) {
    const norm = normalizeInternalLink(href, rootSignals.url, effectiveOrigin);
    if (norm && !visited.has(norm) && !queue.some((q) => q.url === norm)) {
      queue.push({ url: norm, depth: 1 });
    }
  }

  while (queue.length && pages.length < maxPages) {
    const next = queue.shift()!;
    if (visited.has(next.url)) continue;
    visited.add(next.url);
    try {
      const started = performance.now();
      const fetched = await fetchPublicWithRedirects(new URL(next.url));
      const ctype = fetched.response.headers?.get?.("content-type") ?? "";
      const body = /html|text|^\s*$/i.test(ctype) ? await readBodyCapped(fetched.response).catch(() => "") : "";
      const loadMs = Math.round(performance.now() - started);
      const signals = extractHtmlSignals(body, {
        requestedUrl: next.url,
        finalUrl: fetched.finalUrl,
        statusCode: fetched.response.status,
        xRobotsTag: fetched.response.headers?.get?.("x-robots-tag") ?? "",
        loadTimeMs: loadMs,
        depth: next.depth,
        redirectChain: fetched.redirectChain,
        redirected: fetched.redirectChain.length > 0 || fetched.finalUrl !== next.url,
        sitemapUrls,
      });
      signals.robotsBlocked = isUrlBlockedByRobots(signals.url, robots);
      pages.push(signals);
      visited.add(signals.url);
    } catch {
      pages.push({
        url: next.url,
        statusCode: 0,
        title: "",
        metaDescription: "",
        h1: "",
        h1Count: 0,
        h2s: [],
        h3s: [],
        headingHierarchySkipped: false,
        canonicalUrl: null,
        isIndexable: false,
        wordCount: 0,
        bodySnippet: "",
        loadTimeMs: 0,
        depth: next.depth,
        redirected: false,
        redirectChain: [],
        missingAltImages: 0,
        missingAltSrcs: [],
        hasViewport: false,
        hasJsonLd: false,
        invalidJsonLdCount: 0,
        schemaTypes: [],
        missingOpenGraph: [],
        mixedContentUrls: [],
        robotsBlocked: isUrlBlockedByRobots(next.url, robots),
        sitemapIncluded: sitemapUrls.size ? sitemapUrls.has(next.url) : null,
        links: [],
      });
    }
  }

  return { pages, robots, sitemapUrls, brokenLinkMap: new Map(), pageSpeed: null };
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
        .order("startedAt", { ascending: false })
        .limit(20);
      if (error) throw error;
      const detailedRuns = await Promise.all((data ?? []).map((item) => run(db, item.id)));
      return {
        status: 200,
        payload: {
          runs: detailedRuns.map((item) => ({ ...item, ...summarize(item) })),
          comparison: buildComparison(detailedRuns),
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
        const crawlResult = await crawlSiteEdge(w.domain, 8);
        const evaluated = evaluateCrawledSite(crawlResult);

        const urlRows: any[] = [];
        const checkRows: any[] = [];

        for (const page of evaluated.pages) {
          const urlId = crypto.randomUUID();
          urlRows.push({
            id: urlId,
            crawlRunId: id,
            websiteId: w.id,
            url: page.url,
            statusCode: page.statusCode ?? null,
            title: page.title || null,
            metaDescription: page.metaDescription || null,
            h1: page.h1 || null,
            canonicalUrl: page.canonicalUrl || null,
            isIndexable: Boolean(page.isIndexable),
            wordCount: page.wordCount ?? 0,
            loadTimeMs: page.loadTimeMs ?? null,
            depth: page.depth ?? 0,
            signals: {
              h1Count: page.h1Count ?? 0,
              h2s: page.h2s ?? [],
              h3s: page.h3s ?? [],
              headingHierarchySkipped: Boolean(page.headingHierarchySkipped),
              hasViewport: Boolean(page.hasViewport),
              hasJsonLd: Boolean(page.hasJsonLd),
              schemaTypes: page.schemaTypes ?? [],
              missingOpenGraph: page.missingOpenGraph ?? [],
              textToHtmlRatio: page.textToHtmlRatio ?? null,
              bodySnippet: page.bodySnippet ?? "",
            },
          });

          const pageChecks = page.checks ?? [];
          for (const check of pageChecks) {
            checkRows.push({
              id: crypto.randomUUID(),
              crawlRunId: id,
              crawledUrlId: urlId,
              status: check.severity === "info" ? "pass" : "open",
              checkType: check.checkType,
              severity: check.severity,
              description: check.description,
              recommendation: check.recommendation,
            });
          }
        }

        if (urlRows.length) {
          const { error: urlError } = await db.from("CrawledUrl").insert(urlRows);
          if (urlError) throw urlError;
        }
        if (checkRows.length) {
          const { error: checkError } = await db.from("TechnicalCheck").insert(checkRows);
          if (checkError) throw checkError;
        }

        const completedAt = new Date().toISOString();
        const { error: runError } = await db
          .from("CrawlRun")
          .update({
            status: "completed",
            completedAt,
            totalUrls: urlRows.length,
            diagnostics: { ...evaluated.diagnostics, score: evaluated.score },
          })
          .eq("id", id);
        if (runError) throw runError;

        const createdRun = await run(db, id);
        const summary = {
          score: evaluated.score,
          checks: {
            total: checkRows.filter((c) => c.status === "open" && c.severity !== "info").length,
            critical: checkRows.filter((c) => c.status === "open" && c.severity === "critical").length,
            high: checkRows.filter((c) => c.status === "open" && c.severity === "high").length,
            medium: checkRows.filter((c) => c.status === "open" && c.severity === "medium").length,
            low: checkRows.filter((c) => c.status === "open" && c.severity === "low").length,
          },
        };
        const { error: websiteError } = await db
          .from("Website")
          .update({ lastAuditAt: completedAt, seoScore: evaluated.score })
          .eq("id", w.id);
        if (websiteError) throw websiteError;

        const { data: recentRuns } = await db
          .from("CrawlRun")
          .select("*")
          .eq("websiteId", w.id)
          .order("startedAt", { ascending: false })
          .limit(5);
        const hydratedRecent = recentRuns?.length ? await Promise.all(recentRuns.map((item) => run(db, item.id))) : [];

        return {
          status: 200,
          payload: {
            run: createdRun,
            summary,
            comparison: buildComparison(hydratedRecent),
          },
        };
      } catch (crawlError) {
        await db
          .from("CrawlRun")
          .update({
            status: "failed",
            completedAt: new Date().toISOString(),
            errorMessage: crawlError instanceof Error ? crawlError.message.slice(0, 500) : "Crawl failed",
          })
          .eq("id", id);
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
          title: `${check.checkType}: ${check.description}`,
          category: "technical",
          priority: ["critical", "high"].includes(check.severity) ? "high" : check.severity ?? "medium",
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
