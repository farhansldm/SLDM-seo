function decodeEntities(text) {
  return String(text ?? "")
    .replaceAll("&amp;", "&")
    .replaceAll("&lt;", "<")
    .replaceAll("&gt;", ">")
    .replaceAll("&quot;", '"')
    .replaceAll("&#039;", "'")
    .replaceAll("&#39;", "'")
    .replaceAll("&#x27;", "'")
    .replaceAll("&nbsp;", " ");
}

function parseAttributes(tag) {
  const attrs = {};
  const attrPattern = /([a-zA-Z_:][a-zA-Z0-9_.:-]*)\s*(?:=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>`]+)))?/g;
  let match;
  while ((match = attrPattern.exec(tag)) !== null) {
    const key = match[1].toLowerCase();
    const val = match[2] ?? match[3] ?? match[4] ?? "";
    attrs[key] = decodeEntities(val);
  }
  return attrs;
}

function stripTags(html) {
  return decodeEntities(String(html ?? "").replace(/<[^>]*>/g, " ")).replace(/\s+/g, " ").trim();
}

function extractHeadingList(html, tagName) {
  const list = [];
  const regex = new RegExp(`<${tagName}\\b[^>]*>([\\s\\S]*?)<\\/${tagName}>`, "gi");
  let match;
  while ((match = regex.exec(html)) !== null) {
    const value = stripTags(match[1]);
    if (value) list.push(value);
  }
  return list;
}

function extractHeadingHierarchySkipped(html) {
  const levels = [];
  const regex = /<(h[1-4])\b[^>]*>/gi;
  let match;
  while ((match = regex.exec(html)) !== null) {
    levels.push(Number(match[1].slice(1)));
  }
  for (let i = 1; i < levels.length; i += 1) {
    if (levels[i] - levels[i - 1] > 1) return true;
  }
  return false;
}

function extractJsonLdSignals(html) {
  const blocks = [];
  const regex = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi;
  let match;
  while ((match = regex.exec(html)) !== null) {
    const attrs = parseAttributes(match[1]);
    if (String(attrs.type ?? "").toLowerCase().includes("application/ld+json")) {
      blocks.push(match[2]);
    }
  }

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

function resolveMaybeUrl(value, baseUrl) {
  if (!value) return null;
  try {
    return new URL(value, baseUrl).href;
  } catch {
    return null;
  }
}

export function extractHtmlSignals(html, {
  requestedUrl,
  finalUrl = requestedUrl,
  statusCode = 200,
  xRobotsTag = "",
  loadTimeMs = null,
  depth = 0,
  redirectChain = [],
  redirected = false,
  sitemapUrls = new Set(),
} = {}) {
  const source = String(html ?? "");
  const cleanSource = source.replace(/<!--[\s\S]*?-->/g, " ");
  const htmlBytes = new TextEncoder().encode(source).length;

  const titleMatch = cleanSource.match(/<title\b[^>]*>([\s\S]*?)<\/title>/i);
  const title = titleMatch ? stripTags(titleMatch[1]) : "";

  let metaDescription = "";
  let robotsMeta = "";
  let hasViewport = false;
  let ogTitle = "";
  let ogDescription = "";
  let ogImage = "";

  const metaRegex = /<meta\b([^>]*)>/gi;
  let mMatch;
  while ((mMatch = metaRegex.exec(cleanSource)) !== null) {
    const attrs = parseAttributes(mMatch[1]);
    const name = String(attrs.name ?? "").toLowerCase();
    const property = String(attrs.property ?? "").toLowerCase();
    const content = String(attrs.content ?? "").trim();
    if (name === "description" && !metaDescription) metaDescription = content.replace(/\s+/g, " ");
    else if (name === "robots" && !robotsMeta) robotsMeta = content.toLowerCase();
    else if (name === "viewport" && content) hasViewport = true;
    else if (property === "og:title" && content) ogTitle = content;
    else if (property === "og:description" && content) ogDescription = content;
    else if (property === "og:image" && content) ogImage = content;
  }

  let canonicalRaw = null;
  const isHttpsPage = String(finalUrl).startsWith("https://");
  const mixedContentUrls = [];

  const linkRegex = /<link\b([^>]*)>/gi;
  let lMatch;
  while ((lMatch = linkRegex.exec(cleanSource)) !== null) {
    const attrs = parseAttributes(lMatch[1]);
    const rel = String(attrs.rel ?? "").toLowerCase().split(/\s+/);
    if (rel.includes("canonical") && attrs.href && !canonicalRaw) {
      canonicalRaw = attrs.href;
    }
    if (isHttpsPage && attrs.href && /^http:\/\//i.test(attrs.href.trim()) && mixedContentUrls.length < 10) {
      mixedContentUrls.push(attrs.href.trim());
    }
  }

  if (isHttpsPage) {
    const scriptImgRegex = /<(?:script|img)\b([^>]*)>/gi;
    let sMatch;
    while ((sMatch = scriptImgRegex.exec(cleanSource)) !== null && mixedContentUrls.length < 10) {
      const attrs = parseAttributes(sMatch[1]);
      if (attrs.src && /^http:\/\//i.test(attrs.src.trim())) {
        mixedContentUrls.push(attrs.src.trim());
      }
    }
  }

  const h1List = extractHeadingList(cleanSource, "h1");
  const h2s = extractHeadingList(cleanSource, "h2").slice(0, 20);
  const h3s = extractHeadingList(cleanSource, "h3").slice(0, 20);
  const headingHierarchySkipped = extractHeadingHierarchySkipped(cleanSource);
  const jsonLd = extractJsonLdSignals(cleanSource);

  let missingAltImages = 0;
  const missingAltSrcs = [];
  const imgRegex = /<img\b([^>]*)>/gi;
  let iMatch;
  while ((iMatch = imgRegex.exec(cleanSource)) !== null) {
    const attrs = parseAttributes(iMatch[1]);
    if (!String(attrs.alt ?? "").trim()) {
      missingAltImages += 1;
      if (attrs.src && missingAltSrcs.length < 5) missingAltSrcs.push(attrs.src);
    }
  }

  const links = [];
  const anchorRegex = /<a\b([^>]*)>/gi;
  let aMatch;
  while ((aMatch = anchorRegex.exec(cleanSource)) !== null) {
    const attrs = parseAttributes(aMatch[1]);
    if (attrs.href) links.push(attrs.href);
  }

  const bodyOnly = cleanSource
    .replace(/<(script|style|noscript|template|svg)\b[\s\S]*?<\/\1>/gi, " ");
  const bodyMatch = bodyOnly.match(/<body\b[^>]*>([\s\S]*?)<\/body>/i);
  const bodyText = stripTags(bodyMatch ? bodyMatch[1] : bodyOnly);
  const bodyBytes = new TextEncoder().encode(bodyText).length;
  const textToHtmlRatio = htmlBytes > 0 ? Math.round((bodyBytes / htmlBytes) * 1000) / 1000 : null;

  const xRobotsNoindex = String(xRobotsTag ?? "").toLowerCase().split(",").some((d) => d.trim().startsWith("noindex"));
  const metaNoindex = robotsMeta.split(",").some((d) => d.trim() === "noindex");
  const missingOpenGraph = [
    ...(!ogTitle ? ["og:title"] : []),
    ...(!ogDescription ? ["og:description"] : []),
    ...(!ogImage ? ["og:image"] : []),
  ];

  return {
    url: finalUrl,
    statusCode,
    title,
    metaDescription,
    h1: h1List[0] ?? "",
    h1Count: h1List.length,
    h2s,
    h3s,
    headingHierarchySkipped,
    canonicalUrl: resolveMaybeUrl(canonicalRaw, finalUrl),
    isIndexable: !(metaNoindex || xRobotsNoindex),
    xRobotsNoindex,
    wordCount: bodyText ? bodyText.split(/\s+/).filter(Boolean).length : 0,
    bodyText,
    bodySnippet: bodyText.slice(0, 1500),
    htmlBytes,
    textToHtmlRatio,
    loadTimeMs,
    depth,
    redirected: Boolean(redirected || redirectChain.length > 0 || finalUrl !== requestedUrl),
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
