export const SEVERITY_WEIGHTS = Object.freeze({
  critical: 16,
  high: 9,
  medium: 4,
  low: 1.5,
  info: 0,
});

function escapeRegex(value) {
  return value.replace(/[.+?^${}()|[\]\\]/g, "\\$&");
}

function robotsRuleToRegex(pattern) {
  const anchorEnd = pattern.endsWith("$");
  const core = anchorEnd ? pattern.slice(0, -1) : pattern;
  const converted = core.split("*").map(escapeRegex).join(".*");
  return new RegExp(`^${converted}${anchorEnd ? "$" : ""}`);
}

export function parseRobotsTxt(text, targetAgents = ["sldmseoaudit", "googlebot", "*"]) {
  const lines = String(text ?? "").split(/\r?\n/);
  const blocks = [];
  let currentAgents = [];
  let currentRules = [];
  const sitemaps = [];

  const flush = () => {
    if (currentAgents.length) {
      blocks.push({ agents: currentAgents, rules: currentRules });
    }
    currentAgents = [];
    currentRules = [];
  };

  for (const rawLine of lines) {
    const line = rawLine.replace(/#.*$/, "").trim();
    if (!line) continue;
    const colon = line.indexOf(":");
    if (colon < 1) continue;
    const directive = line.slice(0, colon).trim().toLowerCase();
    const value = line.slice(colon + 1).trim();
    if (directive === "sitemap" && value) {
      sitemaps.push(value);
      continue;
    }
    if (directive === "user-agent") {
      if (currentRules.length) flush();
      currentAgents.push(value.toLowerCase());
    } else if ((directive === "allow" || directive === "disallow") && currentAgents.length) {
      if (value) currentRules.push({ type: directive, pattern: value, length: value.length });
    }
  }
  flush();

  const lowerTargets = targetAgents.map((agent) => agent.toLowerCase());
  let matchedRules = [];
  for (const agent of lowerTargets) {
    const found = blocks.filter((block) => block.agents.includes(agent));
    if (found.length) {
      matchedRules = found.flatMap((block) => block.rules);
      break;
    }
  }

  return {
    found: Boolean(String(text ?? "").trim().length > 0),
    sitemaps: [...new Set(sitemaps)],
    rules: matchedRules,
    hasDisallowAll: matchedRules.some((rule) => rule.type === "disallow" && rule.pattern === "/"),
  };
}

export function isUrlBlockedByRobots(urlString, parsedRobots) {
  const rules = parsedRobots?.rules ?? [];
  if (!rules.length) return false;
  let pathWithQuery = "/";
  try {
    const parsed = new URL(urlString);
    pathWithQuery = `${parsed.pathname || "/"}${parsed.search || ""}`;
  } catch {
    return false;
  }

  let bestMatch = null;
  for (const rule of rules) {
    const regex = robotsRuleToRegex(rule.pattern);
    if (!regex.test(pathWithQuery)) continue;
    if (
      !bestMatch ||
      rule.length > bestMatch.length ||
      (rule.length === bestMatch.length && rule.type === "allow" && bestMatch.type === "disallow")
    ) {
      bestMatch = rule;
    }
  }
  return bestMatch?.type === "disallow";
}

function decodeXmlEntities(text) {
  return String(text ?? "")
    .replaceAll("&amp;", "&")
    .replaceAll("&lt;", "<")
    .replaceAll("&gt;", ">")
    .replaceAll("&quot;", '"')
    .replaceAll("&apos;", "'")
    .trim();
}

export function parseSitemapXml(xml) {
  const source = String(xml ?? "");
  const isIndex = /<sitemapindex[\s>]/i.test(source);
  const childSitemaps = [];
  const urls = [];

  if (isIndex) {
    for (const match of source.matchAll(/<sitemap\b[^>]*>[\s\S]*?<loc[^>]*>([\s\S]*?)<\/loc>[\s\S]*?<\/sitemap>/gi)) {
      const loc = decodeXmlEntities(match[1]);
      if (loc) childSitemaps.push(loc);
    }
  }

  for (const match of source.matchAll(/<url\b[^>]*>[\s\S]*?<loc[^>]*>([\s\S]*?)<\/loc>[\s\S]*?<\/url>/gi)) {
    const loc = decodeXmlEntities(match[1]);
    if (loc) urls.push(loc);
  }

  if (!isIndex && !urls.length) {
    for (const match of source.matchAll(/<loc[^>]*>([\s\S]*?)<\/loc>/gi)) {
      const loc = decodeXmlEntities(match[1]);
      if (loc) urls.push(loc);
    }
  }

  return {
    isIndex,
    childSitemaps: [...new Set(childSitemaps)],
    urls: [...new Set(urls)],
  };
}

function shingleSet(text) {
  const words = String(text ?? "")
    .toLowerCase()
    .replace(/[^a-z0-9\s]/g, " ")
    .split(/\s+/)
    .filter((word) => word.length > 2);
  if (words.length < 40) return null;
  const set = new Set();
  for (let i = 0; i <= words.length - 4; i += 1) {
    set.add(`${words[i]} ${words[i + 1]} ${words[i + 2]} ${words[i + 3]}`);
  }
  return set;
}

function jaccard(a, b) {
  if (!a || !b || !a.size || !b.size) return 0;
  let intersection = 0;
  const [smaller, larger] = a.size <= b.size ? [a, b] : [b, a];
  for (const item of smaller) {
    if (larger.has(item)) intersection += 1;
  }
  return intersection / (a.size + b.size - intersection);
}

function issue(checkType, severity, description, recommendation) {
  return { checkType, severity, description, recommendation, status: "open" };
}

function normalizeUrlKey(rawUrl) {
  try {
    const parsed = new URL(rawUrl);
    parsed.hash = "";
    if (parsed.pathname !== "/" && parsed.pathname.endsWith("/")) {
      parsed.pathname = parsed.pathname.slice(0, -1);
    }
    return parsed.href;
  } catch {
    return String(rawUrl ?? "");
  }
}

export function scoreFromChecks(checks) {
  const openChecks = (checks ?? []).filter((check) => check.status !== "resolved" && check.status !== "pass" && check.severity !== "info");
  const seenByType = new Map();
  let penalty = 0;

  for (const check of openChecks) {
    const base = SEVERITY_WEIGHTS[check.severity] ?? 4;
    const count = seenByType.get(check.checkType) ?? 0;
    seenByType.set(check.checkType, count + 1);
    // First occurrence takes full weight; repeated occurrences on other URLs decay (capped at 3x per check type)
    if (count === 0) penalty += base;
    else if (count < 9) penalty += base * 0.25;
  }

  return Math.max(0, Math.min(100, Math.round(100 - penalty)));
}

export function evaluateCrawledSite({
  pages = [],
  robots = null,
  sitemapUrls = new Set(),
  brokenLinkMap = new Map(),
  pageSpeed = null,
} = {}) {
  const titleUrls = new Map();
  const metaUrls = new Map();

  for (const page of pages) {
    if (page.title) {
      const list = titleUrls.get(page.title) ?? [];
      list.push(page.url);
      titleUrls.set(page.title, list);
    }
    if (page.metaDescription) {
      const list = metaUrls.get(page.metaDescription) ?? [];
      list.push(page.url);
      metaUrls.set(page.metaDescription, list);
    }
  }

  const shingles = pages.map((page) => ({ url: page.url, set: shingleSet(page.bodyText) }));
  const nearDuplicateMap = new Map();
  for (let i = 0; i < shingles.length; i += 1) {
    if (!shingles[i].set) continue;
    for (let j = i + 1; j < shingles.length; j += 1) {
      if (!shingles[j].set) continue;
      const sim = jaccard(shingles[i].set, shingles[j].set);
      if (sim >= 0.82) {
        nearDuplicateMap.set(shingles[i].url, { peer: shingles[j].url, similarity: Math.round(sim * 100) });
        nearDuplicateMap.set(shingles[j].url, { peer: shingles[i].url, similarity: Math.round(sim * 100) });
      }
    }
  }

  const normalizedSitemap = new Set([...sitemapUrls].map(normalizeUrlKey));
  const crawledSet = new Set(pages.map((page) => normalizeUrlKey(page.url)));
  const orphanSitemapUrls = [...normalizedSitemap].filter((url) => !crawledSet.has(url)).slice(0, 25);

  const evaluatedPages = pages.map((page, index) => {
    const checks = [];
    const normalizedPageUrl = normalizeUrlKey(page.url);
    const titleLength = (page.title ?? "").length;
    const metaLength = (page.metaDescription ?? "").length;
    const h1Count = page.h1Count ?? (page.h1 ? 1 : 0);

    if (page.statusCode === 0) {
      checks.push(issue(
        "crawl_error",
        "critical",
        page.crawlError || "URL could not be fetched.",
        "Confirm the URL resolves publicly, returns valid TLS/HTTP, and permits crawling.",
      ));
    }
    if (page.statusCode >= 400) {
      checks.push(issue(
        "broken_link",
        "critical",
        `URL returns HTTP ${page.statusCode}.`,
        "Restore the destination page or 301-redirect it to the closest live equivalent.",
      ));
    }

    const pageBrokenLinks = brokenLinkMap.get(page.url) ?? page.brokenOutboundLinks ?? [];
    if (pageBrokenLinks.length) {
      const sample = pageBrokenLinks.slice(0, 3).map((link) => `${link.url} (${link.statusCode || "unreachable"})`).join(", ");
      checks.push(issue(
        "broken_link",
        "critical",
        `Page links to ${pageBrokenLinks.length} broken URL${pageBrokenLinks.length === 1 ? "" : "s"}: ${sample}.`,
        "Update or remove these broken href targets to preserve crawl budget and user trust.",
      ));
    }

    const hops = page.redirectChain?.length ?? (page.redirected ? 1 : 0);
    if (hops >= 2) {
      checks.push(issue(
        "redirect_chain",
        "high",
        `URL goes through a ${hops}-hop redirect chain (${(page.redirectChain ?? []).join(" -> ")}).`,
        "Update internal links and canonicals to point directly to the final 200 URL.",
      ));
    } else if (page.redirected || (page.statusCode >= 300 && page.statusCode < 400)) {
      checks.push(issue(
        "redirect",
        "medium",
        `URL redirects (${page.statusCode || 301}) before resolving to ${page.url}.`,
        "Update internal links to point directly to the final destination URL.",
      ));
    }

    if (!page.title) {
      checks.push(issue(
        "missing_title",
        "high",
        "Page is missing a <title> tag.",
        "Write a unique 50–60 character title leading with the page's primary search topic.",
      ));
    } else {
      if (titleLength < 25) {
        checks.push(issue(
          "short_title",
          "low",
          `Title "${page.title}" is only ${titleLength} characters (< 25).`,
          "Expand the title to 45–60 characters with relevant service/brand modifiers.",
        ));
      } else if (titleLength > 60) {
        checks.push(issue(
          "long_title",
          "low",
          `Title is ${titleLength} characters (> 60) and may truncate in SERPs.`,
          "Trim the title to <= 60 characters while preserving the primary keyword early.",
        ));
      }
      const siblings = (titleUrls.get(page.title) ?? []).filter((u) => u !== page.url);
      if (siblings.length) {
        checks.push(issue(
          "duplicate_title",
          "medium",
          `Title "${page.title}" is duplicated on ${siblings.slice(0, 3).join(", ")}.`,
          "Differentiate each URL's <title> so pages do not compete for identical queries.",
        ));
      }
    }

    if (!page.metaDescription) {
      checks.push(issue(
        "missing_meta_description",
        "medium",
        "Page is missing a meta description.",
        "Add a compelling 135–155 character summary explaining the page's value and CTA.",
      ));
    } else {
      if (metaLength < 70) {
        checks.push(issue(
          "short_meta_description",
          "low",
          `Meta description is short (${metaLength} characters).`,
          "Expand to 130–155 characters with clear intent match and differentiation.",
        ));
      } else if (metaLength > 160) {
        checks.push(issue(
          "long_meta_description",
          "low",
          `Meta description is ${metaLength} characters (> 160) and may truncate.`,
          "Tighten the description to 140–155 characters.",
        ));
      }
      const siblings = (metaUrls.get(page.metaDescription) ?? []).filter((u) => u !== page.url);
      if (siblings.length) {
        checks.push(issue(
          "duplicate_meta_description",
          "low",
          `Meta description is duplicated across ${siblings.length + 1} URLs (e.g. ${siblings[0]}).`,
          "Write a page-specific meta description matching this URL's subtopic.",
        ));
      }
    }

    if (page.isClientRendered) {
      checks.push(issue(
        "client_rendered_content",
        "medium",
        "Page renders content via client-side JavaScript (<div id=\"root\">), leaving raw HTML without server-rendered <h1> or body copy.",
        "Enable pre-rendering or server-side rendering (SSR/SSG) so search bots receive immediate <h1> and primary service copy without waiting for JS execution.",
      ));
    } else if (!h1Count) {
      checks.push(issue(
        "missing_h1",
        "medium",
        "Page is missing an <h1> heading.",
        "Add one descriptive <h1> tag near the top of main content matching search intent.",
      ));
    } else if (h1Count > 1) {
      checks.push(issue(
        "multiple_h1",
        "medium",
        `Page contains ${h1Count} <h1> headings.`,
        "Keep a single primary <h1> and demote secondary section headings to <h2>/<h3>.",
      ));
    }

    if (page.headingHierarchySkipped) {
      checks.push(issue(
        "heading_hierarchy_gap",
        "low",
        "Heading levels skip structure (e.g., <h1> jumps directly to <h3>/<h4> without <h2>).",
        "Use sequential heading hierarchy (H1 -> H2 -> H3) for semantic clarity and accessibility.",
      ));
    }

    if (page.statusCode === 200 && !page.isClientRendered && (page.wordCount ?? 0) < 300) {
      checks.push(issue(
        "thin_content",
        "medium",
        `Page has only ${page.wordCount ?? 0} visible words (< 300).`,
        "Expand with specific service/product answers, FAQs, proof, and internal context (aim for 500+ words where appropriate).",
      ));
    }

    if (page.statusCode === 200 && page.textToHtmlRatio != null && page.textToHtmlRatio < 0.08 && (page.htmlBytes ?? 0) > 20_000) {
      checks.push(issue(
        "low_text_html_ratio",
        "low",
        `Low text-to-HTML ratio (${Math.round(page.textToHtmlRatio * 100)}%) across ${Math.round(page.htmlBytes / 1024)} KB HTML.`,
        "Reduce inline script/style bloat and surface meaningful readable HTML content.",
      ));
    }

    const nearDup = nearDuplicateMap.get(page.url);
    if (nearDup) {
      checks.push(issue(
        "near_duplicate_content",
        "medium",
        `Body copy is ${nearDup.similarity}% similar to ${nearDup.peer}.`,
        "Consolidate overlapping pages with a 301/canonical or rewrite with distinct intent.",
      ));
    }

    if (page.loadTimeMs > 5000) {
      checks.push(issue(
        "slow_page",
        "medium",
        `Server/HTML response took ${page.loadTimeMs} ms (> 5,000 ms critical latency).`,
        "Enable full-page caching, optimize TTFB, compress responses, and reduce render-blocking assets.",
      ));
    } else if (page.loadTimeMs > 2800) {
      checks.push(issue(
        "slow_page",
        "low",
        `Server/HTML response took ${page.loadTimeMs} ms (> 2,800 ms target).`,
        "Review server caching/CDN configuration to bring TTFB under 800 ms.",
      ));
    }

    if (page.isIndexable === false) {
      checks.push(issue(
        "noindex",
        "high",
        `Page is blocked from indexing (${page.xRobotsNoindex ? "X-Robots-Tag header" : "meta robots"} noindex).`,
        "Confirm noindex is intentional for private/utility pages, or remove it if this page should rank.",
      ));
    }

    if (page.statusCode === 200 && !page.canonicalUrl) {
      checks.push(issue(
        "missing_canonical",
        "low",
        "Page does not declare a <link rel=\"canonical\"> URL.",
        "Add a self-referencing canonical tag to prevent parameter/trailing-slash duplication.",
      ));
    } else if (page.canonicalUrl) {
      if (page.canonicalUrl.includes("?")) {
        checks.push(issue(
          "canonical_problem",
          "medium",
          `Canonical URL "${page.canonicalUrl}" contains query parameters.`,
          "Point the canonical tag to the clean, parameter-free preferred URL.",
        ));
      } else if (normalizeUrlKey(page.canonicalUrl) !== normalizedPageUrl) {
        checks.push(issue(
          "canonical_problem",
          "medium",
          `Canonical URL points elsewhere (${page.canonicalUrl}) instead of self-referencing.`,
          "Verify whether this URL intentionally consolidates authority to that target or fix the canonical.",
        ));
      }
    }

    if ((page.missingAltImages ?? 0) > 0) {
      const sampleSrcs = page.missingAltSrcs?.length ? ` (e.g. ${page.missingAltSrcs.slice(0, 2).join(", ")})` : "";
      checks.push(issue(
        "image_alt_issue",
        "low",
        `${page.missingAltImages} image${page.missingAltImages === 1 ? " is" : "s are"} missing descriptive alt text${sampleSrcs}.`,
        "Add concise, descriptive alt attributes for accessibility and image search context.",
      ));
    }

    if (page.hasViewport === false) {
      checks.push(issue(
        "missing_viewport",
        "high",
        "Page is missing a <meta name=\"viewport\"> tag for mobile responsiveness.",
        "Add <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"> in <head>.",
      ));
    }

    if (page.invalidJsonLdCount > 0) {
      checks.push(issue(
        "invalid_structured_data",
        "medium",
        `${page.invalidJsonLdCount} malformed JSON-LD script block${page.invalidJsonLdCount === 1 ? "" : "s"} could not be parsed.`,
        "Fix JSON syntax errors and validate structured data in Google Rich Results Test.",
      ));
    } else if (page.statusCode === 200 && page.hasJsonLd === false) {
      checks.push(issue(
        "missing_structured_data",
        "low",
        "No JSON-LD Schema.org structured data detected on this page.",
        "Add valid JSON-LD (e.g., Organization, LocalBusiness, Article, FAQPage, or BreadcrumbList).",
      ));
    }

    if (page.statusCode === 200 && page.missingOpenGraph?.length) {
      checks.push(issue(
        "missing_open_graph",
        "low",
        `Missing Open Graph tags: ${page.missingOpenGraph.join(", ")}.`,
        "Add og:title, og:description, and og:image metadata for clean social & AI preview cards.",
      ));
    }

    if ((page.mixedContentUrls?.length ?? 0) > 0) {
      checks.push(issue(
        "mixed_content",
        "high",
        `${page.mixedContentUrls.length} insecure http:// subresource(s) referenced on an HTTPS page.`,
        "Serve all scripts, stylesheets, and images over HTTPS to avoid browser blocking.",
      ));
    }

    if (page.sitemapIncluded === false || (normalizedSitemap.size > 0 && page.statusCode === 200 && page.isIndexable !== false && !normalizedSitemap.has(normalizedPageUrl))) {
      checks.push(issue(
        "sitemap_gap",
        "low",
        "Indexable 200 page is missing from sitemap.xml.",
        "Include indexable canonical URLs in your XML sitemap so search engines discover updates promptly.",
      ));
    }

    const blockedByRobots = page.robotsBlocked || isUrlBlockedByRobots(page.url, robots);
    if (blockedByRobots) {
      checks.push(issue(
        "robots_block",
        "medium",
        "Robots.txt rules restrict crawling of this URL.",
        "Review robots.txt Disallow directives if search engines should crawl and index this path.",
      ));
    }

    if (index === 0 && pageSpeed && !pageSpeed.error) {
      if (pageSpeed.lcpMs != null && pageSpeed.lcpMs > 2500) {
        checks.push(issue(
          "poor_lcp",
          "high",
          `Mobile Largest Contentful Paint (LCP) measured at ${(pageSpeed.lcpMs / 1000).toFixed(2)}s (> 2.5s Core Web Vitals threshold).`,
          "Preload hero media, inline critical CSS, and optimize server TTFB / WebP image sizes.",
        ));
      }
      if (pageSpeed.cls != null && pageSpeed.cls > 0.1) {
        checks.push(issue(
          "poor_cls",
          "medium",
          `Cumulative Layout Shift (CLS) measured at ${pageSpeed.cls.toFixed(3)} (> 0.10 threshold).`,
          "Set explicit width/height on images and reserve space for dynamic banners or web fonts.",
        ));
      }
      if (pageSpeed.tbtMs != null && pageSpeed.tbtMs > 200) {
        checks.push(issue(
          "poor_tbt",
          "medium",
          `Total Blocking Time (TBT) measured at ${Math.round(pageSpeed.tbtMs)} ms (> 200 ms).`,
          "Defer non-critical third-party scripts and split large JavaScript bundles.",
        ));
      }
      if (pageSpeed.seoScore != null && pageSpeed.seoScore < 85) {
        checks.push(issue(
          "low_lighthouse_seo",
          "medium",
          `Lighthouse SEO score is ${pageSpeed.seoScore}/100.`,
          "Address Lighthouse SEO audit failures (tap targets, crawlable links, robots/canonical).",
        ));
      }
    }

    return { ...page, checks };
  });

  const allChecks = evaluatedPages.flatMap((page) => page.checks.map((check) => ({ ...check, affectedUrl: page.url })));
  const score = scoreFromChecks(allChecks);

  const diagnostics = {
    crawledPages: evaluatedPages.length,
    indexablePages: evaluatedPages.filter((p) => p.statusCode === 200 && p.isIndexable !== false).length,
    averageLoadTimeMs: evaluatedPages.filter((p) => p.loadTimeMs != null).length
      ? Math.round(evaluatedPages.filter((p) => p.loadTimeMs != null).reduce((s, p) => s + p.loadTimeMs, 0) / evaluatedPages.filter((p) => p.loadTimeMs != null).length)
      : null,
    averageWordCount: evaluatedPages.length
      ? Math.round(evaluatedPages.reduce((s, p) => s + (p.wordCount ?? 0), 0) / evaluatedPages.length)
      : 0,
    robotsTxtFound: Boolean(robots?.found),
    robotsDisallowAll: Boolean(robots?.hasDisallowAll),
    sitemapUrlCount: normalizedSitemap.size,
    orphanSitemapUrls,
    brokenLinksCount: [...brokenLinkMap.values()].reduce((sum, list) => sum + list.length, 0),
    schemaTypesFound: [...new Set(evaluatedPages.flatMap((p) => p.schemaTypes ?? []))],
    pageSpeed: pageSpeed ?? null,
  };

  return {
    pages: evaluatedPages,
    allChecks,
    score,
    diagnostics,
  };
}
