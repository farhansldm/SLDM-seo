import { lookup } from "node:dns/promises";
import { isIP } from "node:net";

import * as cheerio from "cheerio";

import { parseRobotsTxt, parseSitemapXml } from "../../shared/seoAuditEngine.js";
import { assertPublicTarget } from "../../shared/ssrf.js";

const blockedExtensions = /\.(?:7z|avi|css|csv|docx?|gif|gz|ico|jpe?g|js|json|mov|mp3|mp4|pdf|png|pptx?|rar|rss|svg|tar|webp|woff2?|xlsx?|xml|zip)$/i;

export async function assertPublicUrl(url) {
  return assertPublicTarget(url, async (hostname) => {
    if (isIP(hostname)) return [{ address: hostname }];
    return lookup(hostname, { all: true });
  });
}

function startingUrl(domain) {
  const value = domain.trim();
  const url = new URL(value.includes("://") ? value : `https://${value}`);
  url.pathname = url.pathname || "/";
  url.hash = "";
  return url;
}

function normalizedLink(value, baseUrl, origin) {
  if (!value || value.startsWith("#") || /^(?:mailto|tel|javascript|data):/i.test(value)) return null;
  try {
    const url = new URL(value, baseUrl);
    url.hash = "";
    if (url.origin !== origin || blockedExtensions.test(url.pathname)) return null;
    for (const key of [...url.searchParams.keys()]) {
      if (/^(?:utm_|gclid|fbclid)/i.test(key)) url.searchParams.delete(key);
    }
    return url.href;
  } catch {
    return null;
  }
}

function resolvedUrl(value, baseUrl) {
  if (!value) return null;
  try {
    return new URL(value, baseUrl).href;
  } catch {
    return null;
  }
}

function extractHeadingHierarchy($) {
  const levels = $("h1, h2, h3, h4").map((_, element) => Number(element.tagName.slice(1))).get();
  let skipped = false;
  for (let i = 1; i < levels.length; i += 1) {
    if (levels[i] - levels[i - 1] > 1) {
      skipped = true;
      break;
    }
  }
  return skipped;
}

function extractJsonLd($) {
  const blocks = $('script[type="application/ld+json" i]').map((_, el) => $(el).html() || "").get();
  const schemaTypes = [];
  let invalidJsonLdCount = 0;

  const collectType = (node) => {
    if (!node || typeof node !== "object") return;
    if (Array.isArray(node)) {
      node.forEach(collectType);
      return;
    }
    if (typeof node["@type"] === "string") schemaTypes.push(node["@type"]);
    else if (Array.isArray(node["@type"])) schemaTypes.push(...node["@type"].filter((t) => typeof t === "string"));
    if (Array.isArray(node["@graph"])) node["@graph"].forEach(collectType);
  };

  for (const raw of blocks) {
    const trimmed = raw.trim();
    if (!trimmed) continue;
    try {
      collectType(JSON.parse(trimmed));
    } catch {
      invalidJsonLdCount += 1;
    }
  }

  return {
    hasJsonLd: blocks.length > 0 && invalidJsonLdCount < blocks.length,
    invalidJsonLdCount,
    schemaTypes: [...new Set(schemaTypes)],
  };
}

function pageDetails(html, response, requestedUrl, loadTimeMs, depth, sitemapUrls, redirectChain = []) {
  const htmlBytes = Buffer.byteLength(html || "", "utf8");
  const $ = cheerio.load(html);
  const jsonLd = extractJsonLd($);
  const hasViewport = Boolean($('meta[name="viewport" i]').attr("content")?.trim());
  const ogTitle = $('meta[property="og:title" i]').attr("content")?.trim();
  const ogDescription = $('meta[property="og:description" i]').attr("content")?.trim();
  const ogImage = $('meta[property="og:image" i]').attr("content")?.trim();
  const missingOpenGraph = [
    ...(!ogTitle ? ["og:title"] : []),
    ...(!ogDescription ? ["og:description"] : []),
    ...(!ogImage ? ["og:image"] : []),
  ];

  const finalUrl = response.url || requestedUrl;
  const isHttpsPage = finalUrl.startsWith("https://");
  const mixedContentUrls = isHttpsPage
    ? $("script[src], link[href], img[src]")
        .map((_, el) => $(el).attr("src") || $(el).attr("href") || "")
        .get()
        .filter((src) => /^http:\/\//i.test(src.trim()))
        .slice(0, 10)
    : [];

  const headingHierarchySkipped = extractHeadingHierarchy($);
  const h2s = $("h2").map((_, el) => $(el).text().replace(/\s+/g, " ").trim()).get().filter(Boolean).slice(0, 20);
  const h3s = $("h3").map((_, el) => $(el).text().replace(/\s+/g, " ").trim()).get().filter(Boolean).slice(0, 20);
  const title = $("title").first().text().replace(/\s+/g, " ").trim();
  const metaDescription = $('meta[name="description" i]').attr("content")?.replace(/\s+/g, " ").trim() ?? "";
  const headings = $("h1");
  const canonicalUrl = resolvedUrl($('link[rel="canonical" i]').attr("href"), finalUrl);
  const robots = $('meta[name="robots" i]').attr("content")?.toLowerCase() ?? "";
  const xRobotsTag = response.headers.get("x-robots-tag")?.toLowerCase() ?? "";
  const xRobotsNoindex = xRobotsTag.split(",").some((directive) => directive.trim().startsWith("noindex"));
  const metaNoindex = robots.split(",").some((directive) => directive.trim() === "noindex");

  const missingAltSrcs = [];
  let missingAltImages = 0;
  $("img").each((_, element) => {
    const src = ($(element).attr("src") || $(element).attr("data-src") || "").trim();
    const style = String($(element).attr("style") ?? "");
    const width = String($(element).attr("width") ?? "").trim();
    const height = String($(element).attr("height") ?? "").trim();
    const isTrackingPixel = /^(?:.*\/tr\?|.*doubleclick\.net|.*google-analytics\.com|.*googletagmanager\.com|.*bat\.bing\.com|.*connect\.facebook\.net)/i.test(src)
      || (width === "1" && height === "1")
      || /display\s*:\s*none|visibility\s*:\s*hidden/i.test(style);
    if (isTrackingPixel) return;
    const altAttr = $(element).attr("alt");
    const hasMeaningfulAlt = altAttr !== undefined && (altAttr === "" || altAttr.trim().length > 0);
    if (!hasMeaningfulAlt) {
      missingAltImages += 1;
      if (src && missingAltSrcs.length < 5) missingAltSrcs.push(src);
    }
  });

  const links = $("a[href]").map((_, element) => $(element).attr("href")).get();
  const hasSpaMount = $("#root, #app, #__next, #__nuxt, [data-reactroot]").length > 0;
  const hasModuleScript = $('script[type="module"], script[src*="/assets/"]').length > 0;
  const noscriptText = $("noscript").text().replace(/\s+/g, " ").trim();

  $("script, style, noscript, template, svg").remove();
  const bodyText = $("body").text().replace(/\s+/g, " ").trim();
  const bodyBytes = Buffer.byteLength(bodyText, "utf8");
  const wordCount = bodyText ? bodyText.split(/\s+/).filter(Boolean).length : 0;
  const textToHtmlRatio = htmlBytes > 0 ? Math.round((bodyBytes / htmlBytes) * 1000) / 1000 : null;
  const isClientRendered = Boolean(response.status === 200 && wordCount < 45 && (hasSpaMount || (hasModuleScript && htmlBytes > 1500 && !headings.length)));
  const mainText = $("main, article").first().text().replace(/\s+/g, " ").trim();
  const metaContext = [title, metaDescription, ogTitle, ogDescription, noscriptText].filter(Boolean).join(" ").trim();
  const bodySnippet = ((isClientRendered && mainText.length < 40 && metaContext) ? metaContext : (mainText || bodyText)).slice(0, 1500);

  return {
    url: finalUrl,
    statusCode: response.status,
    title,
    metaDescription,
    h1: headings.first().text().replace(/\s+/g, " ").trim(),
    h1Count: headings.length,
    h2s,
    h3s,
    headingHierarchySkipped,
    canonicalUrl,
    isIndexable: !(metaNoindex || xRobotsNoindex),
    isClientRendered,
    xRobotsNoindex,
    wordCount,
    bodyText,
    bodySnippet,
    htmlBytes,
    textToHtmlRatio,
    loadTimeMs,
    depth,
    redirected: redirectChain.length > 0 || response.redirected || finalUrl !== requestedUrl,
    redirectChain,
    missingAltImages,
    missingAltSrcs,
    hasViewport,
    hasJsonLd: jsonLd.hasJsonLd,
    invalidJsonLdCount: jsonLd.invalidJsonLdCount,
    schemaTypes: jsonLd.schemaTypes,
    missingOpenGraph,
    mixedContentUrls,
    sitemapIncluded: sitemapUrls.size ? sitemapUrls.has(finalUrl) : null,
    links,
  };
}

export class SiteCrawler {
  constructor({
    fetchImpl = globalThis.fetch,
    maxPages = 25,
    timeoutMs = 10000,
    maxResponseBytes = 2_000_000,
    validateTarget = assertPublicUrl,
    pageSpeedApiKey = undefined,
    enablePageSpeed = false,
  } = {}) {
    this.fetch = fetchImpl;
    this.maxPages = maxPages;
    this.timeoutMs = timeoutMs;
    this.maxResponseBytes = maxResponseBytes;
    this.validateTarget = validateTarget;
    this.pageSpeedApiKey = pageSpeedApiKey;
    this.enablePageSpeed = enablePageSpeed;
  }

  async request(url, accept = "text/html,application/xhtml+xml", method = "GET") {
    const startedAt = performance.now();
    let currentUrl = url;
    let response;
    const redirectChain = [];

    for (let redirectCount = 0; redirectCount <= 5; redirectCount += 1) {
      await this.validateTarget(new URL(currentUrl));
      response = await this.fetch(currentUrl, {
        method,
        redirect: "manual",
        signal: AbortSignal.timeout(this.timeoutMs),
        headers: {
          Accept: accept,
          "User-Agent": "SLDMSeoAudit/1.0 (+https://sldm.example/auditor)",
        },
      });
      const location = response.headers.get("location");
      if (!location || response.status < 300 || response.status >= 400) break;
      redirectChain.push(currentUrl);
      const nextUrl = new URL(location, currentUrl).href;
      if (redirectChain.includes(nextUrl)) throw new Error("Website entered a redirect loop");
      currentUrl = nextUrl;
      if (redirectCount === 5) throw new Error("Website exceeded the redirect limit");
    }

    if (!response) throw new Error("Website did not return a response");
    return {
      response,
      finalUrl: currentUrl,
      redirected: redirectChain.length > 0,
      redirectChain,
      loadTimeMs: Math.round(performance.now() - startedAt),
    };
  }

  async fetchRobots(origin) {
    try {
      const { response } = await this.request(`${origin}/robots.txt`, "text/plain,*/*");
      if (!response.ok) return { found: false, sitemaps: [], rules: [], hasDisallowAll: false };
      const text = (await response.text()).slice(0, 200_000);
      return { found: true, ...parseRobotsTxt(text) };
    } catch {
      return { found: false, sitemaps: [], rules: [], hasDisallowAll: false };
    }
  }

  async fetchSitemap(sitemapUrl, visitedSitemaps, urls, depth = 0) {
    if (depth > 1 || visitedSitemaps.has(sitemapUrl) || visitedSitemaps.size >= 5) return;
    visitedSitemaps.add(sitemapUrl);
    try {
      const { response } = await this.request(sitemapUrl, "application/xml,text/xml,*/*");
      if (!response.ok) return;
      const xml = (await response.text()).slice(0, this.maxResponseBytes);
      const parsed = parseSitemapXml(xml);
      parsed.urls.forEach((loc) => urls.add(loc));
      for (const child of parsed.childSitemaps.slice(0, 3)) {
        await this.fetchSitemap(child, visitedSitemaps, urls, depth + 1);
      }
    } catch {
      // Ignore unreachable/malformed sitemaps without failing the site crawl
    }
  }

  async sitemapUrls(origin, robotsSitemaps = []) {
    const urls = new Set();
    const visited = new Set();
    const candidates = [...new Set([...robotsSitemaps, `${origin}/sitemap.xml`])];
    for (const candidate of candidates.slice(0, 3)) {
      await this.fetchSitemap(candidate, visited, urls, 0);
    }
    return urls;
  }

  async fetchPageSpeed(url) {
    if (!this.enablePageSpeed) return null;
    try {
      const endpoint = new URL("https://www.googleapis.com/pagespeedonline/v5/runPagespeed");
      endpoint.searchParams.set("url", url);
      endpoint.searchParams.set("strategy", "mobile");
      endpoint.searchParams.append("category", "performance");
      endpoint.searchParams.append("category", "seo");
      if (this.pageSpeedApiKey) endpoint.searchParams.set("key", this.pageSpeedApiKey);

      const response = await this.fetch(endpoint.href, {
        signal: AbortSignal.timeout(Math.min(this.timeoutMs, 8000)),
        headers: { Accept: "application/json" },
      });
      if (!response.ok) return { error: `PageSpeed status ${response.status}` };
      const payload = await response.json();
      const categories = payload?.lighthouseResult?.categories ?? {};
      const audits = payload?.lighthouseResult?.audits ?? {};
      return {
        performanceScore: categories.performance?.score != null ? Math.round(categories.performance.score * 100) : null,
        seoScore: categories.seo?.score != null ? Math.round(categories.seo.score * 100) : null,
        lcpMs: audits["largest-contentful-paint"]?.numericValue ?? null,
        cls: audits["cumulative-layout-shift"]?.numericValue ?? null,
        tbtMs: audits["total-blocking-time"]?.numericValue ?? null,
        fcpMs: audits["first-contentful-paint"]?.numericValue ?? null,
      };
    } catch (error) {
      return { error: String(error?.message ?? "PageSpeed unavailable") };
    }
  }

  async probeBrokenLinks(pages, origin, crawledSet) {
    const brokenLinkMap = new Map();
    const statusCache = new Map();
    for (const page of pages) {
      statusCache.set(page.url, page.statusCode);
    }

    const targetsToProbe = [];
    for (const page of pages) {
      for (const href of page.links ?? []) {
        const normalized = normalizedLink(href, page.url, origin);
        if (!normalized || crawledSet.has(normalized)) continue;
        if (!targetsToProbe.some((item) => item.url === normalized)) {
          targetsToProbe.push({ url: normalized, referrer: page.url });
        }
        if (targetsToProbe.length >= 15) break;
      }
      if (targetsToProbe.length >= 15) break;
    }

    for (let i = 0; i < targetsToProbe.length; i += 5) {
      const batch = targetsToProbe.slice(i, i + 5);
      await Promise.all(
        batch.map(async ({ url }) => {
          if (statusCache.has(url)) return;
          try {
            let result = await this.request(url, "*/*", "HEAD");
            if (result.response.status === 405 || result.response.status === 501) {
              result = await this.request(url, "*/*", "GET");
            }
            statusCache.set(url, result.response.status);
          } catch {
            statusCache.set(url, 0);
          }
        }),
      );
    }

    for (const page of pages) {
      const broken = [];
      for (const href of page.links ?? []) {
        const normalized = normalizedLink(href, page.url, origin);
        if (!normalized) continue;
        const code = statusCache.get(normalized);
        if (code !== undefined && (code === 0 || code >= 400)) {
          if (!broken.some((item) => item.url === normalized)) {
            broken.push({ url: normalized, statusCode: code });
          }
        }
      }
      if (broken.length) brokenLinkMap.set(page.url, broken);
    }

    return brokenLinkMap;
  }

  async crawlSite(domain) {
    let root = startingUrl(domain);
    let firstRequest;
    try {
      firstRequest = await this.request(root.href);
    } catch (httpsError) {
      if (root.protocol !== "https:") throw httpsError;
      root = new URL(root.href);
      root.protocol = "http:";
      firstRequest = await this.request(root.href);
    }

    const firstFinalUrl = new URL(firstRequest.finalUrl || firstRequest.response.url || root.href);
    const origin = firstFinalUrl.origin;
    const robots = await this.fetchRobots(origin);
    const sitemapUrls = await this.sitemapUrls(origin, robots.sitemaps);

    const queue = [{ url: root.href, depth: 0, prefetched: firstRequest }];
    const queued = new Set([root.href]);
    const visited = new Set();
    const pages = [];

    for (const smUrl of sitemapUrls) {
      const link = normalizedLink(smUrl, root.href, origin);
      if (link && !queued.has(link) && queued.size < this.maxPages * 4) {
        queued.add(link);
        queue.push({ url: link, depth: 1 });
      }
    }

    while (queue.length && pages.length < this.maxPages) {
      const current = queue.shift();
      if (visited.has(current.url)) continue;
      visited.add(current.url);

      try {
        const { response, finalUrl, loadTimeMs, redirectChain } = current.prefetched ?? await this.request(current.url);
        const contentType = response.headers.get("content-type") ?? "";
        const contentLength = Number(response.headers.get("content-length") ?? 0);
        if (contentLength > this.maxResponseBytes) throw new Error("Page is larger than the audit response limit");
        const html = contentType.includes("html") || !contentType ? (await response.text()).slice(0, this.maxResponseBytes) : "";
        const page = pageDetails(html, response, finalUrl || current.url, loadTimeMs, current.depth, sitemapUrls, redirectChain);
        const internalLinksOut = [];
        for (const href of page.links) {
          const link = normalizedLink(href, page.url, origin);
          if (link) {
            internalLinksOut.push(link);
            if (!queued.has(link) && queued.size < this.maxPages * 4) {
              queued.add(link);
              queue.push({ url: link, depth: current.depth + 1 });
            }
          }
        }
        page.internalLinksOut = [...new Set(internalLinksOut)].slice(0, 40);
        pages.push(page);
      } catch (error) {
        pages.push({
          url: current.url,
          statusCode: 0,
          title: "",
          metaDescription: "",
          h1: "",
          h1Count: 0,
          h2s: [],
          h3s: [],
          canonicalUrl: null,
          isIndexable: null,
          wordCount: 0,
          bodyText: "",
          bodySnippet: "",
          loadTimeMs: null,
          depth: current.depth,
          missingAltImages: 0,
          crawlError: error.message,
          links: [],
          internalLinksOut: [],
        });
      }
    }

    if (!pages.length || pages.every((page) => page.statusCode === 0)) {
      const error = new Error("The website could not be reached or did not return crawlable HTML");
      error.statusCode = 422;
      throw error;
    }

    const brokenLinkMap = await this.probeBrokenLinks(pages, origin, visited);
    const pageSpeed = await this.fetchPageSpeed(firstFinalUrl.href);

    return {
      pages,
      robots,
      sitemapUrls,
      brokenLinkMap,
      pageSpeed,
    };
  }

  async crawl(domain) {
    const result = await this.crawlSite(domain);
    return result.pages;
  }
}
