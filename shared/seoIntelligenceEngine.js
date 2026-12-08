import { publicSiteBrand, taskStatusLabel } from "./seoDisplay.js";

const STOPWORDS = new Set([
  "a", "about", "above", "after", "again", "against", "all", "am", "an", "and", "any", "are", "as", "at",
  "be", "because", "been", "before", "being", "below", "between", "both", "but", "by", "can", "could",
  "did", "do", "does", "doing", "down", "during", "each", "few", "for", "from", "further", "get", "got",
  "had", "has", "have", "having", "he", "her", "here", "hers", "herself", "him", "himself", "his", "how",
  "i", "if", "in", "into", "is", "it", "its", "itself", "just", "me", "more", "most", "my", "myself",
  "no", "nor", "not", "now", "of", "off", "on", "once", "only", "or", "other", "our", "ours", "out",
  "over", "own", "same", "she", "should", "so", "some", "such", "than", "that", "the", "their", "theirs",
  "them", "themselves", "then", "there", "these", "they", "this", "those", "through", "to", "too", "under",
  "until", "up", "very", "was", "we", "were", "what", "when", "where", "which", "while", "who", "whom",
  "why", "will", "with", "would", "you", "your", "yours", "yourself", "home", "page", "pages", "site",
  "website", "menu", "skip", "content", "copyright", "privacy", "policy", "terms", "cookie", "cookies",
  "all", "rights", "reserved", "read", "learn", "click", "contact", "us", "login", "sign", "more", "http", "https", "www", "com",
]);

export const SEO_WORKFLOWS = Object.freeze({
  keyword_expansion: {
    label: "Keyword research expansion",
    task: "Discover clustered keyword opportunities, target-page mapping, cannibalization risks, and quick wins.",
  },
  backlink_prospects: {
    label: "Backlink prospect research",
    task: "Audit existing link profile, competitor link gaps, linkable site assets, and outreach targets.",
  },
  ranking_explanation: {
    label: "Ranking explanation",
    task: "Explain ranking movement using time-series trends correlated with page-level technical and on-page defects.",
  },
  content_brief: {
    label: "Content brief",
    task: "Produce a complete page-ready SEO brief with exact title, meta, outline, internal links, and JSON-LD schema.",
  },
  audit_summary: {
    label: "Technical audit summary",
    task: "Diagnose crawl findings by URL, priority, Core Web Vitals, and exact engineering remediation.",
  },
  report_summary: {
    label: "Report executive summary",
    task: "Synthesize period traffic, ranking trajectory, audit posture, completed delivery, and next actions.",
  },
});

function cleanText(value) {
  return String(value ?? "").replace(/\s+/g, " ").trim();
}

function cleanKeywordPhrase(value) {
  return String(value ?? "")
    .replace(/&(?:amp|#0*38|#x0*26);/gi, " ")
    .replace(/&[a-z0-9#]+;/gi, " ")
    .replace(/[&;|{}[\]<>~`"'()]/g, " ")
    .replace(/\s+/g, " ")
    .trim();
}

function tokenize(text) {
  return cleanText(text)
    .toLowerCase()
    .replace(/[^a-z0-9\s-]/g, " ")
    .split(/\s+/)
    .map((word) => word.replace(/^-+|-+$/g, ""))
    .filter((word) => word.length > 2 && !/^\d+$/.test(word) && !STOPWORDS.has(word));
}

function ngrams(tokens, n) {
  const list = [];
  for (let i = 0; i <= tokens.length - n; i += 1) {
    list.push(tokens.slice(i, i + n).join(" "));
  }
  return list;
}

function slugText(urlString) {
  try {
    const pathname = new URL(urlString).pathname;
    return pathname.replace(/[-_/]+/g, " ");
  } catch {
    return String(urlString ?? "").replace(/[-_/]+/g, " ");
  }
}

function pageSignals(crawledUrl) {
  const signals = crawledUrl?.signals ?? {};
  return {
    url: crawledUrl.url,
    statusCode: crawledUrl.statusCode ?? 200,
    title: cleanText(crawledUrl.title),
    metaDescription: cleanText(crawledUrl.metaDescription),
    h1: cleanText(crawledUrl.h1),
    h2s: Array.isArray(signals.h2s) ? signals.h2s.map(cleanText).filter(Boolean) : [],
    h3s: Array.isArray(signals.h3s) ? signals.h3s.map(cleanText).filter(Boolean) : [],
    bodySnippet: cleanText(signals.bodySnippet ?? ""),
    schemaTypes: Array.isArray(signals.schemaTypes) ? signals.schemaTypes : [],
    internalLinksOut: Array.isArray(signals.internalLinksOut) ? signals.internalLinksOut : [],
    wordCount: crawledUrl.wordCount ?? 0,
    loadTimeMs: crawledUrl.loadTimeMs ?? null,
    depth: crawledUrl.depth ?? 0,
    isIndexable: crawledUrl.isIndexable !== false,
    canonicalUrl: crawledUrl.canonicalUrl ?? null,
    checks: Array.isArray(crawledUrl.checks) ? crawledUrl.checks : [],
  };
}

export function extractSiteTopics(crawledUrls = [], website = null) {
  const scores = new Map();
  const pageMatches = new Map();
  const pages = crawledUrls.map(pageSignals);

  const addPhrase = (phrase, weight, url) => {
    if (!phrase || phrase.length < 3) return;
    scores.set(phrase, (scores.get(phrase) ?? 0) + weight);
    if (!pageMatches.has(phrase)) pageMatches.set(phrase, new Set());
    if (url) pageMatches.get(phrase).add(url);
  };

  for (const page of pages) {
    const zones = [
      [tokenize(page.title), 4.2],
      [tokenize(page.h1), 3.4],
      [tokenize(slugText(page.url)), 2.6],
      [tokenize(page.h2s.join(" ")), 2.0],
      [tokenize(page.metaDescription), 1.6],
      [tokenize(page.bodySnippet), 1.0],
    ];
    for (const [tokens, weight] of zones) {
      for (const gram of ngrams(tokens, 2)) addPhrase(gram, weight * 1.4, page.url);
      for (const gram of ngrams(tokens, 3)) addPhrase(gram, weight * 1.5, page.url);
      for (const token of tokens) addPhrase(token, weight * 0.7, page.url);
    }
  }

  if (website?.businessCategory) {
    for (const token of tokenize(website.businessCategory)) addPhrase(token, 3.0, null);
    const catTokens = tokenize(website.businessCategory);
    if (catTokens.length >= 2) addPhrase(catTokens.slice(0, 3).join(" "), 5.0, null);
  }

  const ranked = [...scores.entries()]
    .map(([topic, score]) => ({
      topic,
      score: Math.round(score * 10) / 10,
      words: topic.split(" ").length,
      pages: [...(pageMatches.get(topic) ?? [])],
    }))
    .filter((entry) => entry.score >= 2.0)
    .sort((a, b) => (b.words > 1 ? b.score * 1.15 : b.score) - (a.words > 1 ? a.score * 1.15 : a.score));

  const deduped = [];
  for (const item of ranked) {
    if (deduped.some((existing) => existing.topic.includes(item.topic) && existing.score >= item.score * 0.75)) continue;
    deduped.push(item);
    if (deduped.length >= 16) break;
  }
  return deduped;
}

function keywordPageRelevance(keywordText, page) {
  const kwTokens = tokenize(keywordText);
  if (!kwTokens.length) return 0;
  const normalizedKw = cleanText(keywordText).toLowerCase();
  const titleLower = page.title.toLowerCase();
  const h1Lower = page.h1.toLowerCase();
  const metaLower = page.metaDescription.toLowerCase();
  const slugLower = slugText(page.url).toLowerCase();
  const bodyLower = `${page.h2s.join(" ")} ${page.bodySnippet}`.toLowerCase();

  let score = 0;
  if (titleLower.includes(normalizedKw)) score += 38;
  if (h1Lower.includes(normalizedKw)) score += 30;
  if (slugLower.includes(normalizedKw)) score += 22;
  if (metaLower.includes(normalizedKw)) score += 16;
  if (bodyLower.includes(normalizedKw)) score += 14;

  const titleSet = new Set(tokenize(page.title));
  const h1Set = new Set(tokenize(page.h1));
  const slugSet = new Set(tokenize(slugLower));
  const bodySet = new Set(tokenize(`${page.metaDescription} ${page.h2s.join(" ")} ${page.bodySnippet}`));

  let matchedTokens = 0;
  for (const token of kwTokens) {
    let hit = false;
    if (titleSet.has(token)) { score += 12 / kwTokens.length; hit = true; }
    if (h1Set.has(token)) { score += 10 / kwTokens.length; hit = true; }
    if (slugSet.has(token)) { score += 8 / kwTokens.length; hit = true; }
    if (bodySet.has(token)) { score += 6 / kwTokens.length; hit = true; }
    if (hit) matchedTokens += 1;
  }

  const coverage = matchedTokens / kwTokens.length;
  return Math.round(score * (0.4 + 0.6 * coverage));
}

export function mapKeywordsToPages(keywords = [], crawledUrls = []) {
  const pages = crawledUrls.map(pageSignals).filter((p) => p.statusCode >= 200 && p.statusCode < 400);
  if (!pages.length) return [];

  return keywords.map((kw) => {
    const scored = pages
      .map((page) => ({ page, score: keywordPageRelevance(kw.keyword, page) }))
      .filter((item) => item.score > 0)
      .sort((a, b) => b.score - a.score);

    const best = scored[0] ?? null;
    const competing = scored.filter((item) => best && item.score >= Math.max(20, best.score * 0.78));
    let mappingStatus = "content_gap";
    if (best && best.score >= 22) {
      if (competing.length >= 2) mappingStatus = "cannibalized";
      else if (kw.targetPage && !best.page.url.includes(kw.targetPage)) mappingStatus = "mismatched_target";
      else mappingStatus = "matched";
    }

    return {
      keyword: kw.keyword,
      targetPage: kw.targetPage ?? null,
      bestUrl: best?.page.url ?? null,
      bestScore: best?.score ?? 0,
      competingUrls: competing.map((c) => ({ url: c.page.url, score: c.score })),
      mappingStatus,
      bestPage: best?.page ?? null,
    };
  });
}

function linearSlope(values) {
  if (values.length < 2) return 0;
  const n = values.length;
  const sumX = (n * (n - 1)) / 2;
  const sumX2 = ((n - 1) * n * (2 * n - 1)) / 6;
  const sumY = values.reduce((a, b) => a + b, 0);
  const sumXY = values.reduce((acc, y, x) => acc + x * y, 0);
  const denom = n * sumX2 - sumX * sumX;
  return denom ? (n * sumXY - sumX * sumY) / denom : 0;
}

function stdDev(values) {
  if (values.length < 2) return 0;
  const mean = values.reduce((a, b) => a + b, 0) / values.length;
  const variance = values.reduce((acc, v) => acc + (v - mean) ** 2, 0) / values.length;
  return Math.sqrt(variance);
}

export function analyzeKeywordSeries(keyword, includeMock = true) {
  const raw = (keyword.rankings ?? [])
    .filter((r) => r.rankPosition != null && (includeMock || (r.source && r.source !== "mock")))
    .sort((a, b) => new Date(a.recordedAt) - new Date(b.recordedAt));

  if (!raw.length) {
    return {
      keyword: keyword.keyword,
      observations: 0,
      hasMeasured: false,
      latest: null,
      previous: null,
      earliest: null,
      netDelta: 0,
      stepDelta: 0,
      slope: 0,
      volatility: 0,
      trajectory: "unmeasured",
      strikingDistance: false,
    };
  }

  const positions = raw.map((r) => Number(r.rankPosition));
  const latest = positions.at(-1);
  const previous = positions.at(-2) ?? latest;
  const earliest = positions[0];
  // Negative slope means rank number is decreasing -> positions are improving toward #1
  const slope = Math.round(linearSlope(positions) * 100) / 100;
  const volatility = Math.round(stdDev(positions) * 10) / 10;
  const netDelta = earliest - latest;
  const stepDelta = previous - latest;
  const hasMeasured = raw.some((r) => r.source && r.source !== "mock");

  let trajectory = "stable";
  if (positions.length === 1) trajectory = "baseline";
  else if (volatility >= 6 && Math.abs(netDelta) < 4) trajectory = "volatile";
  else if (netDelta >= 5 || slope <= -0.35) trajectory = "surging";
  else if (netDelta > 0 || stepDelta > 0) trajectory = "improving";
  else if (netDelta <= -5 || slope >= 0.35) trajectory = "declining";
  else if (netDelta < 0 || stepDelta < 0) trajectory = "slipping";

  return {
    keyword: keyword.keyword,
    intent: keyword.intent ?? "unspecified",
    searchVolume: keyword.searchVolume ?? null,
    difficulty: keyword.difficulty ?? null,
    targetPage: keyword.targetPage ?? null,
    observations: positions.length,
    hasMeasured,
    latest,
    previous,
    earliest,
    netDelta,
    stepDelta,
    slope,
    volatility,
    trajectory,
    strikingDistance: latest > 3 && latest <= 20,
    latestDate: String(raw.at(-1).recordedAt).slice(0, 10),
  };
}

export function classifyIntent(phrase) {
  const lower = cleanText(phrase).toLowerCase();
  if (/\b(buy|price|pricing|cost|quote|hire|book|near me|agency|services|consultant|company|packages)\b/.test(lower)) return "transactional";
  if (/\b(best|top|vs|versus|alternative|alternatives|review|reviews|compare|comparison|software|tools)\b/.test(lower)) return "commercial";
  if (/\b(how|what|why|when|guide|tutorial|checklist|examples|meaning|template|tips)\b/.test(lower)) return "informational";
  return "commercial";
}

function toSlug(phrase) {
  return cleanText(phrase)
    .toLowerCase()
    .replace(/[^a-z0-9\s-]/g, "")
    .trim()
    .replace(/\s+/g, "-")
    .slice(0, 60) || "seo-guide";
}

export function generateSmartKeywordIdeas({
  seed = "",
  location = "",
  website = null,
  crawledUrls = [],
  existingKeywords = [],
} = {}) {
  const base = cleanKeywordPhrase(seed).toLowerCase();
  if (!base) return { ideas: [] };

  const market = cleanKeywordPhrase(location || website?.primaryCountry || website?.targetLocations?.[0] || "");
  const siteTopics = extractSiteTopics(crawledUrls, website);
  const existingSet = new Set(existingKeywords.map((k) => cleanKeywordPhrase(k.keyword).toLowerCase()));
  const pages = crawledUrls.map(pageSignals);
  const baseWords = new Set(base.split(/\s+/).filter(Boolean));

  const topicAdditions = siteTopics
    .map((t) => cleanKeywordPhrase(t.topic).toLowerCase())
    .filter((topic) => {
      if (!topic || topic.split(/\s+/).length < 2) return false;
      if (topic.includes(base) || base.includes(topic)) return false;
      const words = topic.split(/\s+/);
      return words.some((word) => !baseWords.has(word));
    })
    .slice(0, 3)
    .map((topic) => ({ keyword: `${base} ${topic}`.trim(), group: "site-topic" }));

  const rawCandidates = [
    { keyword: base, group: "seed" },
    { keyword: `${base} services`, group: "commercial" },
    { keyword: `best ${base} company`, group: "commercial" },
    { keyword: `${base} pricing`, group: "transactional" },
    { keyword: `${base} vs alternatives`, group: "comparison" },
    { keyword: `how to choose ${base}`, group: "informational" },
    { keyword: `${base} checklist`, group: "informational" },
    { keyword: `what is ${base}`, group: "informational" },
    { keyword: `affordable ${base}`, group: "transactional" },
    { keyword: market ? `${base} ${market.toLowerCase()}` : `${base} near me`, group: "local" },
    ...topicAdditions,
  ];

  const seen = new Set();
  const ideas = [];

  for (const candidate of rawCandidates) {
    const phrase = cleanKeywordPhrase(candidate.keyword).toLowerCase();
    if (!phrase || seen.has(phrase)) continue;
    seen.add(phrase);

    const intent = classifyIntent(phrase);
    const words = phrase.split(/\s+/).length;
    const isLocal = Boolean(market && phrase.includes(market.toLowerCase())) || phrase.includes("near me");
    const difficulty = Math.max(12, Math.min(88, Math.round(52 - (words - 2) * 8 + (intent === "transactional" ? 8 : intent === "informational" ? -6 : 2) - (isLocal ? 7 : 0))));
    const searchVolume = Math.max(70, Math.round((1900 / Math.max(1, words - 0.5)) * (isLocal ? 0.65 : 1.0)));
    const cpc = Math.round(((intent === "transactional" ? 4.4 : intent === "commercial" ? 2.9 : 1.1) * (100 - difficulty * 0.3) / 60) * 100) / 100;

    const bestPage = pages
      .map((p) => ({ url: p.url, score: keywordPageRelevance(phrase, p) }))
      .sort((a, b) => b.score - a.score)[0];
    const hasExistingPage = bestPage && bestPage.score >= 22;
    const recommendedTarget = hasExistingPage ? bestPage.url : `/${toSlug(phrase)}`;
    const businessBonus = intent === "transactional" ? 25 : intent === "commercial" ? 20 : 12;
    const opp = Math.round(Math.min(100, Math.min(28, searchVolume / 45) + (100 - difficulty) * 0.45 + businessBonus + (hasExistingPage ? 8 : 0)));

    ideas.push({
      keyword: phrase,
      intent,
      location: market,
      language: website?.preferredLocale?.split("-")[0] || "en",
      device: isLocal ? "mobile" : "desktop",
      searchVolume,
      difficulty,
      cpc,
      source: "seo_model_estimate",
      opportunityScore: opp,
      group: candidate.group,
      alreadyTracked: existingSet.has(phrase),
      coverage: hasExistingPage ? "existing_page" : "content_gap",
      recommendedTarget,
    });
    if (ideas.length >= 12) break;
  }

  return { ideas };
}

function fitLength(text, min, max) {
  const clean = cleanText(text);
  if (clean.length <= max) return clean;
  const sliced = clean.slice(0, max - 1);
  const lastSpace = sliced.lastIndexOf(" ");
  let candidate = (lastSpace > min ? sliced.slice(0, lastSpace) : sliced).trim();
  // Never end a sentence right on a trailing conjunction/preposition/article or loose punctuation
  while (/\s+\b(?:and|or|but|with|for|to|of|in|on|at|by|from|as|the|a|an|that|which|your|our)$/i.test(candidate)) {
    candidate = candidate.replace(/\s+\b(?:and|or|but|with|for|to|of|in|on|at|by|from|as|the|a|an|that|which|your|our)$/i, "").trim();
  }
  return candidate.replace(/[,;:\-&]+$/, "").trim();
}

function buildTitleRewrite(keyword, brand, location, category) {
  const cap = (str) => cleanKeywordPhrase(str).replace(/\b[a-z]/g, (ch) => ch.toUpperCase());
  const kw = cap(keyword);
  const cleanBrand = cleanText(brand);
  const loc = location ? ` in ${cleanText(location)}` : "";
  const primary = `${kw}${loc}${cleanBrand ? ` | ${cleanBrand}` : ""}`;
  if (primary.length <= 60) return primary;
  const concise = `${kw}${cleanBrand ? ` | ${cleanBrand}` : ""}`;
  if (concise.length <= 60) return concise;
  return fitLength(`${kw}${category ? ` - ${cap(category)}` : ""}`, 30, 60);
}

function buildMetaRewrite(keyword, brand, location, category) {
  const cleanKw = cleanKeywordPhrase(keyword);
  const cleanBrand = cleanText(brand);
  const loc = location ? ` in ${cleanText(location)}` : "";
  const cat = category ? ` for ${cleanText(category).toLowerCase()}` : "";
  const candidates = [
    `Explore ${cleanKw}${loc} with ${cleanBrand}${cat}. Compare services, clear pricing, and local booking options today.`,
    `Discover trusted ${cleanKw}${loc} from ${cleanBrand}. View options, pricing, and book your visit online.`,
    `Explore ${cleanKw}${loc} with ${cleanBrand}. Get transparent scope, clear options, and fast next steps.`,
    `Trusted ${cleanKw}${loc} from ${cleanBrand}. Compare services and book online.`,
    `Trusted ${cleanKw} from ${cleanBrand}. Compare services and book today.`,
  ].map((line) => cleanText(line));
  const hit = candidates.find((line) => line.length <= 155);
  if (hit) return hit;
  return `${fitLength(candidates[candidates.length - 1], 60, 152).replace(/\.+$/, "")}.`;
}

function buildJsonLdSnippet({ website, crawledUrls = [], title, description, targetUrl, keyword }) {
  const domain = website?.domain || "example.com";
  const publicBrand = publicSiteBrand(website, crawledUrls);
  const cleanCategory = cleanText(website?.businessCategory || "");
  const catLower = `${cleanCategory} ${keyword} ${title}`.toLowerCase();
  const orgName = cleanCategory && publicBrand.includes(".") ? `${publicBrand} — ${cleanCategory}` : publicBrand;
  const isInformational = classifyIntent(keyword) === "informational";
  const areaServed = website?.targetLocations?.length ? website.targetLocations : website?.primaryCountry || "Global";

  const schemaType = isInformational
    ? "Article"
    : /(?:loan|finance|mortgage|credit|lending)/i.test(catLower)
      ? "FinancialProduct"
      : /(?:cakery|bakery|cafe|restaurant|catering)/i.test(catLower)
        ? "MenuSection"
        : "Service";

  const faqEntity = [
    {
      "@type": "Question",
      name: `What is included in ${cleanKeywordPhrase(keyword)}?`,
      acceptedAnswer: {
        "@type": "Answer",
        text: `${publicBrand} provides transparent scope, qualified delivery, and tailored pricing for ${cleanKeywordPhrase(keyword)}${areaServed !== "Global" ? ` across ${Array.isArray(areaServed) ? areaServed[0] : areaServed}` : ""}.`,
      },
    },
    {
      "@type": "Question",
      name: `How do I get a quote or book ${cleanKeywordPhrase(keyword)}?`,
      acceptedAnswer: {
        "@type": "Answer",
        text: `Request an itemised quote or schedule an appointment online at https://${domain} with verified turnaround times and local support.`,
      },
    },
  ];

  const primaryNode = isInformational
    ? {
      "@type": schemaType,
      headline: title,
      description,
      mainEntityOfPage: targetUrl,
      publisher: { "@type": "Organization", name: orgName, url: `https://${domain}` },
    }
    : {
      "@type": schemaType,
      name: title,
      description,
      url: targetUrl,
      ...(schemaType === "MenuSection" ? {} : { areaServed }),
      provider: { "@type": "Organization", name: orgName, url: `https://${domain}` },
    };

  const schema = {
    "@context": "https://schema.org",
    "@graph": [
      primaryNode,
      { "@type": "FAQPage", mainEntity: faqEntity },
    ],
  };
  return JSON.stringify(schema, null, 2);
}

function industryGuidanceNotes(category = "", domain = "", focusKw = "") {
  const hay = `${category} ${domain} ${focusKw}`.toLowerCase();
  if (/(?:loan|finance|mortgage|credit|broker)/i.test(hay)) {
    return "Include YMYL trust signals: Australian Credit Licence / broker credentials, transparent rate/fee comparisons, representative repayment examples, and clear Risk & Eligibility disclaimers.";
  }
  if (/(?:ndis|disability|support|care|abilities)/i.test(hay)) {
    return "Emphasize NDIS participant eligibility, registered/unregistered provider clarity, core & capacity building supports, plain-English safety assurances, and local coordination contact paths.";
  }
  if (/(?:car wash|detailing|ceramic|unwanted car|cash for cars|wreck)/i.test(hay)) {
    return "Highlight turnaround time, transparent service/valuation tiers, covered suburbs/postcode pickup or bay location, EPA-safe/warranty standards, and before/after customer proof.";
  }
  if (/(?:cakery|bakery|cake|pastry|catering)/i.test(hay)) {
    return "Highlight custom flavour options, dietary tags (halal/vegan/gluten-free), lead times for bespoke orders, click-and-collect/delivery zones, and high-res product schema.";
  }
  if (/(?:shotcrete|concret|cabling|cctv|network|construction|excavation|trade)/i.test(hay)) {
    return "Detail licensing/compliance standards, commercial vs residential project capacity, Australian Standards adherence, safety certifications, and itemised quote turnaround.";
  }
  if (/(?:leads|seo|marketing|agency|digital)/i.test(hay)) {
    return "Anchor authority with measurable ROI metrics, verifiable local case studies, clear deliverables by channel, and transparent reporting cadence without vague guarantees.";
  }
  return "Reinforce E-E-A-T with verified credentials, local service-area clarity, transparent pricing tiers, and primary buyer FAQs.";
}

function pickLatestCrawl(website, crawlRuns = []) {
  const runs = [...(crawlRuns.length ? crawlRuns : website?.crawlRuns ?? [])]
    .filter((r) => r.status === "completed")
    .sort((a, b) => new Date(b.completedAt ?? b.startedAt ?? 0) - new Date(a.completedAt ?? a.startedAt ?? 0));
  return runs[0] ?? null;
}

export function buildEvidenceItems({
  type = "audit_summary",
  website = null,
  crawlRun = null,
  keywords = [],
  backlinks = [],
  competitors = [],
  pageMetrics = [],
  tasks = [],
}) {
  const evidence = [];
  const push = (category, kind, label, value, verified = true) => {
    evidence.push({
      id: `E${evidence.length + 1}`,
      category,
      kind,
      verified,
      label: cleanText(label).slice(0, 140),
      value: cleanText(value).slice(0, 260),
    });
  };

  if (website) {
    push("Website & Technical Audit", "website", website.domain, [website.businessCategory, website.primaryCountry, website.cms].filter(Boolean).join(" / ") || "Active website", true);
  }

  const urls = crawlRun?.crawledUrls ?? [];
  const openChecks = urls
    .flatMap((u) => (u.checks ?? []).map((c) => ({ ...c, url: u.url })))
    .filter((c) => c.status !== "resolved" && c.status !== "pass" && c.severity !== "info");

  const severityOrder = ["critical", "high", "medium", "low"];
  openChecks
    .sort((a, b) => severityOrder.indexOf(a.severity) - severityOrder.indexOf(b.severity))
    .slice(0, 12)
    .forEach((c) => push("Website & Technical Audit", "audit", `${c.severity}: ${c.checkType} (${c.url})`, c.description, true));

  urls.slice(0, 8).forEach((u) => {
    push("Website & Technical Audit", "page", u.url, `HTTP ${u.statusCode ?? "?"} | title ${u.title ? `"${u.title}"` : "missing"} | H1 ${u.h1 ? `"${u.h1}"` : "missing"} | ${u.wordCount ?? 0} words | ${u.loadTimeMs ?? "?"} ms`, true);
  });

  if (["keyword_expansion", "content_brief", "ranking_explanation", "report_summary"].includes(type)) {
    keywords.slice(0, 12).forEach((k) => {
      const series = analyzeKeywordSeries(k, true);
      push("Tracked Keywords", "keyword", cleanKeywordPhrase(k.keyword), `est. vol ${k.searchVolume ?? "?"} | est. diff ${k.difficulty ?? "?"} | pos ${series.latest ?? "unmeasured"} (${series.trajectory})`, true);
    });
  }

  pageMetrics.filter((m) => m.source && m.source !== "mock").slice(0, 8).forEach((m) => {
    push("Measured Search Performance", "performance", `${String(m.recordedAt).slice(0, 10)} ${m.url}`, `sessions ${m.organicSessions ?? 0}, clicks ${m.clicks ?? 0}, impressions ${m.impressions ?? 0}`, true);
  });

  if (["backlink_prospects", "report_summary"].includes(type)) {
    backlinks.filter((b) => b.source && b.source !== "mock" && b.sourceUrl).slice(0, 8).forEach((b) => {
      push("Verified Backlinks", "backlink", b.sourceUrl, `DA ${b.domainAuthority ?? "?"} -> ${b.targetUrl || "/"} (${b.anchorText || "no anchor"})`, true);
    });
    competitors.slice(0, 6).forEach((c) => {
      const verifiedLinks = (c.backlinks ?? []).filter((b) => b.source && b.source !== "mock").length;
      const verifiedKw = (c.keywords ?? []).filter((k) => k.source && k.source !== "mock").length;
      push(
        "Manual Competitor Watchlist (Unverified)",
        "competitor",
        c.domain,
        verifiedLinks || verifiedKw
          ? `${c.priority ?? "medium"} priority | ${verifiedLinks} verified links | ${verifiedKw} measured competitor terms`
          : `${c.priority ?? "medium"} priority | Manual watchlist only (not verified ranking or backlink evidence)`,
        Boolean(verifiedLinks || verifiedKw),
      );
    });
  }

  if (["audit_summary", "report_summary"].includes(type)) {
    tasks.slice(0, 10).forEach((t) => {
      push("Internal Agency Tasks", "task", t.title, `${taskStatusLabel(t.status)} | ${t.priority} priority`, true);
    });
  }

  return evidence;
}

export function generateSeoIntelligence({
  type,
  client,
  website = null,
  crawlRun = null,
  instructions = "",
}) {
  if (!SEO_WORKFLOWS[type]) throw new Error(`Unsupported AI workflow: ${type}`);

  const activeWebsite = website ?? client?.websites?.[0] ?? null;
  const activeCrawl = crawlRun ?? pickLatestCrawl(activeWebsite);
  const crawledUrls = activeCrawl?.crawledUrls ?? [];
  const pages = crawledUrls.map(pageSignals);
  const diagnostics = activeCrawl?.diagnostics ?? null;

  const keywords = activeWebsite?.keywords ?? [];
  const backlinks = activeWebsite?.backlinks ?? [];
  const competitors = activeWebsite?.competitors ?? [];
  const pageMetrics = activeWebsite?.pageMetrics ?? [];
  const tasks = client?.tasks ?? [];
  const reports = client?.reports ?? [];
  const contentBriefs = client?.contentBriefs ?? [];

  const siteTopics = extractSiteTopics(crawledUrls, activeWebsite);
  const keywordMaps = mapKeywordsToPages(keywords, crawledUrls);
  const keywordSeries = keywords.map((k) => analyzeKeywordSeries(k, true));
  const evidence = buildEvidenceItems({
    type,
    website: activeWebsite,
    crawlRun: activeCrawl,
    keywords,
    backlinks,
    competitors,
    pageMetrics,
    tasks,
  });

  const note = cleanText(instructions);
  const domain = activeWebsite?.domain || "your website";
  const siteBrand = publicSiteBrand(activeWebsite, crawledUrls);
  const brand = String(client?.companyName || domain).replace(/\s*\{[^}]*\}/g, "").trim() || siteBrand;
  const market = activeWebsite?.primaryCountry || activeWebsite?.targetLocations?.[0] || "";
  const category = activeWebsite?.businessCategory || "";
  const openChecks = pages.flatMap((p) =>
    p.checks
      .filter((c) => c.status !== "resolved" && c.status !== "pass" && c.severity !== "info")
      .map((c) => ({ ...c, url: p.url })),
  );
  const legacyIssues = (activeWebsite?.audits?.[0]?.issues ?? []).filter((i) => !i.resolved);
  const allDefects = openChecks.length
    ? openChecks
    : legacyIssues.map((i) => ({ checkType: i.issueType, severity: i.severity, url: i.affectedUrl, description: i.description, recommendation: "" }));

  const dataGaps = [];
  if (!activeCrawl) dataGaps.push("No completed live or crawled technical audit is stored for this website yet (run Technical Audits for exact page-by-page diagnostics).");
  if (!keywords.length) dataGaps.push("No tracked keywords exist yet on this website.");
  if (!keywordSeries.some((s) => s.hasMeasured)) dataGaps.push("No measured (non-mock) keyword ranking observations exist yet.");
  if (!pageMetrics.some((m) => m.source !== "mock")) dataGaps.push("No live Google Search Console / GA4 page metrics are connected yet.");

  const sections = [];
  const findings = [];
  const actions = [];

  if (type === "audit_summary") {
    const bySeverity = {
      critical: allDefects.filter((d) => d.severity === "critical"),
      high: allDefects.filter((d) => d.severity === "high"),
      medium: allDefects.filter((d) => d.severity === "medium"),
      low: allDefects.filter((d) => d.severity === "low"),
    };
    const score = activeWebsite?.seoScore ?? activeWebsite?.audits?.[0]?.overallScore ?? null;
    sections.push(`## Executive summary\nAnalyzed **${domain}** (${pages.length} crawled URL${pages.length === 1 ? "" : "s"}, latest SEO score: **${score ?? "Not audited"}**, crawl source: **${activeCrawl?.source ?? "none"}**). Found **${allDefects.length}** open technical issue${allDefects.length === 1 ? "" : "s"} (${bySeverity.critical.length} critical, ${bySeverity.high.length} high, ${bySeverity.medium.length} medium, ${bySeverity.low.length} low).`);

    if (diagnostics) {
      const cwv = diagnostics.pageSpeed;
      const cwvLine = cwv && !cwv.error
        ? `- **Core Web Vitals (Mobile Lighthouse):** Performance ${cwv.performanceScore ?? "?"}/100, SEO ${cwv.seoScore ?? "?"}/100, LCP ${cwv.lcpMs != null ? `${(cwv.lcpMs / 1000).toFixed(2)}s` : "?"}, CLS ${cwv.cls ?? "?"}, TBT ${cwv.tbtMs != null ? `${Math.round(cwv.tbtMs)} ms` : "?"}.`
        : "- **Core Web Vitals:** PageSpeed data not fetched for this crawl.";
      sections.push(`## Crawl & infrastructure diagnostics\n- **Indexable 200 pages:** ${diagnostics.indexablePages ?? pages.length} of ${diagnostics.crawledPages ?? pages.length}\n- **Avg response / word count:** ${diagnostics.averageLoadTimeMs ?? "?"} ms | ${diagnostics.averageWordCount ?? 0} words/page\n- **robots.txt / sitemap.xml:** ${diagnostics.robotsTxtFound ? "robots.txt found" : "robots.txt missing"}${diagnostics.robotsDisallowAll ? " (**WARNING: Disallow: / active**)" : ""} | ${diagnostics.sitemapUrlCount ?? 0} sitemap URLs (${diagnostics.orphanSitemapUrls?.length ?? 0} unlinked in crawl)\n- **Structured data schemas detected:** ${diagnostics.schemaTypesFound?.length ? diagnostics.schemaTypesFound.join(", ") : "None detected"}\n${cwvLine}`);
    }

    const criticalBlock = [...bySeverity.critical, ...bySeverity.high]
      .slice(0, 10)
      .map((d) => `- **[${d.severity.toUpperCase()}] ${d.checkType}** on \`${d.url}\`: ${d.description}${d.recommendation ? ` — *Fix:* ${d.recommendation}` : ""}`);
    sections.push(`## Critical & high-priority defects\n${criticalBlock.length ? criticalBlock.join("\n") : "- No critical or high-severity defects recorded in the latest crawl."}`);

    const pageFixes = pages.slice(0, 8).map((p) => {
      const topTopics = extractSiteTopics([p], activeWebsite).slice(0, 3).map((t) => t.topic);
      const fixItems = [];
      if (!p.title || p.title.length < 25 || p.title.length > 60) {
        const candidateTitle = buildTitleRewrite(topTopics[0] || category || domain, siteBrand, market, category);
        fixItems.push(`Replace title (${p.title ? `${p.title.length} chars` : "missing"}) with \`${candidateTitle}\` (${candidateTitle.length} chars)`);
      }
      if (!p.metaDescription || p.metaDescription.length < 70 || p.metaDescription.length > 160) {
        const candidateMeta = buildMetaRewrite(topTopics[0] || category || domain, siteBrand, market, category);
        fixItems.push(`Set meta description (${p.metaDescription ? `${p.metaDescription.length} chars` : "missing"}) to \`${candidateMeta}\` (${candidateMeta.length} chars)`);
      }
      if (!p.h1) fixItems.push(`Add a single \`<h1>\` covering "${topTopics[0] || category || "the primary topic"}"`);
      if (p.wordCount < 300 && p.statusCode === 200) fixItems.push(`Expand thin copy (${p.wordCount} words -> target 550+ words with FAQs and service proof)`);
      if (!p.schemaTypes.length && p.statusCode === 200) fixItems.push("Add JSON-LD schema (`Organization` / `Service` / `BreadcrumbList`)");
      return fixItems.length ? `### \`${p.url}\` (${p.statusCode}, ${p.wordCount} words, ${p.loadTimeMs ?? "?"} ms)\n${fixItems.map((f) => `- ${f}`).join("\n")}` : null;
    }).filter(Boolean);

    sections.push(`## Page-by-page remediation & copy rewrites\n${pageFixes.length ? pageFixes.join("\n\n") : "Run a live audit first to inspect per-page HTML signals and generate exact copy rewrites."}`);

    const mediumLow = [...bySeverity.medium, ...bySeverity.low].slice(0, 8).map((d) => `- **${d.checkType}** (\`${d.url}\`): ${d.description}`);
    sections.push(`## Verification & medium/low queue\n${mediumLow.length ? mediumLow.join("\n") : "- No remaining medium/low findings."}\n\n**Verification steps:**\n1. Deploy fixes on \`${domain}\` and confirm HTTP 200 status + canonical headers.\n2. Re-run **Technical Audits -> Run live audit** and confirm critical/high count drops to 0.`);
    allDefects.slice(0, 5).forEach((d) => findings.push({ observation: `${d.severity} ${d.checkType} on ${d.url}: ${d.description}`, evidenceIds: evidence.slice(0, 2).map((e) => e.id) }));
    actions.push(...(criticalBlock.length ? criticalBlock.slice(0, 3) : ["Run a multi-page live technical audit to verify every template URL."]));
  } else if (type === "keyword_expansion") {
    const seedTerm = note || keywords[0]?.keyword || siteTopics[0]?.topic || category || domain;
    const ideas = generateSmartKeywordIdeas({ seed: seedTerm, location: market, website: activeWebsite, crawledUrls, existingKeywords: keywords }).ideas;
    const quickWins = keywordSeries.filter((s) => s.strikingDistance).sort((a, b) => a.latest - b.latest);
    const cannibalized = keywordMaps.filter((m) => m.mappingStatus === "cannibalized");
    const gaps = keywordMaps.filter((m) => m.mappingStatus === "content_gap");

    sections.push(`## Extracted site topical footprint\nAnalyzed **${pages.length}** crawled page(s) on **${domain}**${category ? ` (${category})` : ""}. Top detected entities/topics: ${siteTopics.length ? siteTopics.slice(0, 8).map((t) => `\`${t.topic}\` (score ${t.score})`).join(", ") : "none extracted yet (run a live audit first)"}.`);

    const oppRows = ideas.slice(0, 10).map((idea) =>
      `| ${idea.keyword} | ${idea.intent} | ${idea.searchVolume} (est.) | ${idea.difficulty} (est.) | ${idea.opportunityScore}/100 | \`${idea.recommendedTarget}\` (${idea.coverage === "existing_page" ? "Optimize existing" : "New page"}) |`,
    );
    sections.push(`## Priority opportunities (for "${seedTerm}")\n| Keyword | Intent | Volume | Diff | Score | Target Action |\n|---|---|---|---|---|---|\n${oppRows.join("\n")}`);

    const quickWinLines = quickWins.length
      ? quickWins.slice(0, 6).map((w) => `- **${w.keyword}** — currently **#${w.latest}** (${w.trajectory}, net ${w.netDelta >= 0 ? `+${w.netDelta}` : w.netDelta}). Target: \`${w.targetPage || keywordMaps.find((m) => m.keyword === w.keyword)?.bestUrl || "/"}\`.`)
      : ["- No tracked keywords currently sit in positions #4–#20 (or ranking history has not been collected yet)."];
    const cannLines = cannibalized.length
      ? cannibalized.slice(0, 5).map((c) => `- **Cannibalization risk on "${c.keyword}":** ${c.competingUrls.map((u) => `\`${u.url}\` (${u.score})`).join(" vs ")} — consolidate intent or strengthen canonical/internal anchor focus to \`${c.bestUrl}\`.`)
      : ["- No multi-page keyword cannibalization detected across crawled URLs."];
    const gapLines = gaps.length
      ? gaps.slice(0, 5).map((g) => `- **Content gap:** Tracked keyword \`${g.keyword}\` has weak/no coverage across crawled pages — build a dedicated landing page at \`/${toSlug(g.keyword)}\`.`)
      : [];
    sections.push(`## Quick wins, cannibalization & content gaps\n${[...quickWinLines, ...cannLines, ...gapLines].join("\n")}`);

    const clusters = ["transactional", "commercial", "informational"].map((intent) => {
      const group = ideas.filter((i) => i.intent === intent);
      return group.length ? `- **${intent[0].toUpperCase() + intent.slice(1)} cluster:** ${group.map((i) => `\`${i.keyword}\` -> \`${i.recommendedTarget}\``).join("; ")}` : null;
    }).filter(Boolean);
    sections.push(`## Intent clusters & validation notes\n${clusters.join("\n")}\n\n*Note: Demand estimates marked \`(est.)\` come from the local keyword model until Google Ads / Search Console data is connected.*`);
    ideas.slice(0, 4).forEach((i) => findings.push({ observation: `${i.keyword} (${i.intent}, score ${i.opportunityScore}) -> ${i.recommendedTarget}`, evidenceIds: evidence.slice(0, 1).map((e) => e.id) }));
    actions.push(`Prioritize top ${Math.min(3, ideas.length)} gaps/opportunities and map each to one canonical landing URL.`);
  } else if (type === "content_brief") {
    const focusKw = cleanKeywordPhrase(note || keywords[0]?.keyword || siteTopics[0]?.topic || `${category || domain} services`);
    const matchedMap = mapKeywordsToPages([{ keyword: focusKw }], crawledUrls)[0] ?? null;
    const isContentGap = !matchedMap || matchedMap.mappingStatus === "content_gap" || !matchedMap.bestPage;
    const targetPage = isContentGap ? null : matchedMap.bestPage;
    const targetUrl = targetPage?.url ?? `https://${domain.replace(/^https?:\/\//i, "").replace(/\/.*$/, "")}/${toSlug(focusKw)}`;
    const suggestedTitle = buildTitleRewrite(focusKw, siteBrand, market, category);
    const suggestedMeta = buildMetaRewrite(focusKw, siteBrand, market, category);
    const relatedEntities = [...new Set([
      ...siteTopics.slice(0, 8).map((t) => cleanKeywordPhrase(t.topic)),
      ...keywords.slice(0, 6).map((k) => cleanKeywordPhrase(k.keyword)),
    ])].filter((t) => t && t.toLowerCase() !== focusKw.toLowerCase()).slice(0, 8);
    const targetWords = Math.max(850, (diagnostics?.averageWordCount ?? 450) + 350);

    sections.push(`## Target intent & page assignment\n- **Primary topic:** \`${focusKw}\`\n- **Classified search intent:** **${classifyIntent(focusKw)}**\n- **Target URL:** \`${targetUrl}\` (${isContentGap ? "Create new dedicated page" : `Optimize existing page — currently ${targetPage.wordCount} words, title "${targetPage.title || "missing"}"`})\n- **Recommended word count:** **${targetWords}–${targetWords + 350} words**\n- **Domain / sector focus:** ${industryGuidanceNotes(category, domain, focusKw)}`);

    sections.push(`## Ready-to-publish metadata & H1\n- **Title tag (${suggestedTitle.length} chars):** \`${suggestedTitle}\`\n- **Meta description (${suggestedMeta.length} chars):** \`${suggestedMeta}\`\n- **Primary \`<h1>\`:** \`${focusKw.replace(/\b[a-z]/g, (c) => c.toUpperCase())}${market ? ` in ${market}` : ""}\``);

    const existingH2s = targetPage?.h2s?.length ? `\n*(Existing H2s currently on page: ${targetPage.h2s.slice(0, 4).join(" | ")})*` : "";
    sections.push(`## Recommended content outline${existingH2s}\n1. **H2: Clear Overview & Core Value of ${focusKw}** — Answer who it helps, timeline, and measurable outcomes in the first 100 words.\n2. **H2: Key Deliverables, Process & Pricing Factors** — Structured checklist/table comparing scope tiers.\n3. **H2: Common Mistakes & Technical Requirements** — Address ${relatedEntities.slice(0, 3).join(", ") || "top buyer objections"}.\n4. **H2: Local / Industry Proof & Case Outcomes${market ? ` (${market})` : ""}** — Cite verified client metrics and before/after examples.\n5. **H2: Frequently Asked Questions about ${focusKw}** — Matching \`FAQPage\` JSON-LD schema below for rich results.`);

    const internalLinkLines = pages
      .filter((p) => p.url !== targetUrl && p.statusCode === 200)
      .slice(0, 4)
      .map((p) => `- Link **from** \`${p.url}\` (${p.wordCount} words) **to** \`${targetUrl}\` using anchor text \`"${focusKw}"\` or \`"${focusKw} guide"\`.`);
    sections.push(`## Entities, internal links & JSON-LD Schema\n- **Semantic entities to cover:** ${relatedEntities.join(", ") || focusKw}\n${internalLinkLines.length ? internalLinkLines.join("\n") : `- Add contextual internal links from the homepage (\`https://${domain}/\`) and service hub pages to \`${targetUrl}\`.`}\n\n\`\`\`json\n${buildJsonLdSnippet({ website: activeWebsite, crawledUrls, title: suggestedTitle, description: suggestedMeta, targetUrl, keyword: focusKw })}\n\`\`\``);
    findings.push({ observation: `Content brief mapped to ${targetUrl} (${classifyIntent(focusKw)} intent, ${isContentGap ? "new page" : "optimize existing"})`, evidenceIds: evidence.slice(0, 2).map((e) => e.id) });
    actions.push(`Publish/update ${targetUrl} with the ${suggestedTitle.length}-char title, ${targetWords}+ words, and JSON-LD schema.`);
  } else if (type === "ranking_explanation") {
    const withHistory = keywordSeries.filter((s) => s.observations > 0);
    const gainers = withHistory.filter((s) => s.netDelta > 0).sort((a, b) => b.netDelta - a.netDelta);
    const losers = withHistory.filter((s) => s.netDelta < 0).sort((a, b) => a.netDelta - b.netDelta);
    const volatile = withHistory.filter((s) => s.trajectory === "volatile");

    sections.push(`## What changed across tracked keywords\n- **Tracked keywords:** ${keywords.length} (${withHistory.length} with position observations; ${withHistory.filter((s) => s.hasMeasured).length} with verified non-mock history)\n- **Gainers:** ${gainers.length} | **Decliners:** ${losers.length} | **High-volatility (>6 pos std dev):** ${volatile.length}\n${gainers.slice(0, 4).map((g) => `- **Improved:** \`${g.keyword}\` moved **#${g.earliest} -> #${g.latest}** (+${g.netDelta}, slope ${g.slope}/day)`).join("\n")}\n${losers.slice(0, 4).map((l) => `- **Declined:** \`${l.keyword}\` moved **#${l.earliest} -> #${l.latest}** (${l.netDelta}, slope +${l.slope}/day)`).join("\n")}`);

    const correlations = [...losers, ...withHistory.filter((s) => s.latest > 10)].slice(0, 6).map((s) => {
      const mapping = keywordMaps.find((m) => m.keyword === s.keyword);
      const matchedUrl = mapping?.bestUrl || s.targetPage;
      const page = pages.find((p) => p.url === matchedUrl);
      const pageDefects = page ? page.checks.filter((c) => c.status !== "resolved" && c.severity !== "info") : [];
      const causes = [];
      if (mapping?.mappingStatus === "cannibalized") causes.push(`Cannibalized across ${mapping.competingUrls.map((u) => `\`${u.url}\``).join(" & ")}`);
      if (mapping?.mappingStatus === "content_gap") causes.push("No crawled page strongly targets this term in Title/H1");
      if (pageDefects.length) causes.push(`Page defects on \`${page.url}\`: ${pageDefects.slice(0, 3).map((d) => `${d.checkType} (${d.severity})`).join(", ")}`);
      if (!causes.length && !s.hasMeasured) causes.push("Observations come from sample history (`source=mock`), not live SERP checks");
      return `- **\`${s.keyword}\` (#${s.latest}, ${s.trajectory}):** ${causes.join(" | ") || "On-page signals look clean; check competitor SERP changes and link velocity."}`;
    });
    sections.push(`## Root-cause correlation with crawl & on-page data\n${correlations.length ? correlations.join("\n") : "- Track keywords and collect ranking observations to diagnose movement causes."}`);
    sections.push(`## Confidence & recommended recovery actions\n- **Data confidence:** ${withHistory.some((s) => s.hasMeasured) ? "High — backed by measured ranking records and crawl findings." : "Directional only — measured rank provider data is not yet connected."}\n1. Fix critical/high technical defects and cannibalization on the declining URLs listed above.\n2. Align \`<title>\` and \`<h1>\` on underperforming #4–#20 striking-distance pages.\n3. Re-check rankings 14 days post-deployment.`);
    withHistory.slice(0, 4).forEach((s) => findings.push({ observation: `${s.keyword}: #${s.latest} (${s.trajectory}, delta ${s.netDelta})`, evidenceIds: evidence.slice(0, 2).map((e) => e.id) }));
    actions.push("Remediate technical/cannibalization defects on declining keywords first.");
  } else if (type === "backlink_prospects") {
    const verifiedLinks = backlinks.filter((b) => b.source && b.source !== "mock");
    const dofollowCount = verifiedLinks.filter((b) => b.isDofollow).length;
    const avgDa = verifiedLinks.filter((b) => b.domainAuthority != null).length
      ? Math.round(verifiedLinks.filter((b) => b.domainAuthority != null).reduce((sum, b) => sum + b.domainAuthority, 0) / verifiedLinks.filter((b) => b.domainAuthority != null).length)
      : null;

    const clientHosts = new Set(verifiedLinks.map((b) => { try { return new URL(b.sourceUrl).hostname; } catch { return ""; } }).filter(Boolean));
    const competitorGaps = competitors.flatMap((comp) =>
      (comp.backlinks ?? [])
        .filter((link) => link.source !== "mock" && link.sourceUrl)
        .map((link) => {
          let host = "";
          try { host = new URL(link.sourceUrl).hostname; } catch { host = link.sourceUrl; }
          return { competitor: comp.domain, sourceUrl: link.sourceUrl, host, da: link.domainAuthority, anchor: link.anchorText, isNewGap: !clientHosts.has(host) };
        }),
    ).filter((g) => g.isNewGap);

    const linkableAssets = pages
      .filter((p) => p.statusCode === 200 && p.isIndexable)
      .sort((a, b) => b.wordCount - a.wordCount)
      .slice(0, 4);

    sections.push(`## Current link profile & competitor gap\n- **Verified backlinks:** ${verifiedLinks.length} | **Dofollow:** ${dofollowCount}/${verifiedLinks.length} | **Avg DA:** ${avgDa ?? "N/A"}\n- **Competitor watchlist:** ${competitors.length ? competitors.map((c) => `\`${c.domain}\` *(manual watchlist)*`).join(", ") : "None added yet"}\n${competitorGaps.length ? `**Verified competitor link-intersect prospects (linking to competitors, not \`${domain}\`):**\n${competitorGaps.slice(0, 6).map((g) => `- \`${g.sourceUrl}\` (DA ${g.da ?? "?"}) links to competitor \`${g.competitor}\` with anchor "${g.anchor || "brand"}"`).join("\n")}` : "- No verified competitor backlink gaps stored yet (manually added competitor domains are watchlist targets only until verified backlink CSV/API data is imported)."}`);

    sections.push(`## Best linkable assets on ${domain} & outreach angles\n${linkableAssets.length ? linkableAssets.map((p) => `- **Asset:** \`${p.url}\` (${p.wordCount} words, title "${p.title || "Untitled"}") — pitch as an editorial resource/benchmark reference.`).join("\n") : `- Publish an authoritative guide/tool on \`${domain}\` targeting \`${siteTopics[0]?.topic || category || "your core niche"}\` before outreach.`}\n\n**Targeted prospect categories${market ? ` (${market})` : ""}:**\n- Industry associations, chambers, and vetted ${category || "niche"} directories.\n- Partner/supplier ecosystems and digital PR case studies citing real outcomes.\n- Broken-link replacement & unlinked brand-mention reclamation.`);

    sections.push("## Quality & risk checklist\n- Verify real organic traffic and editorial relevance before outreach (avoid link farms or PBNs).\n- Keep anchor text natural (>= 70% branded/URL/generic; avoid repetitive exact-match commercial anchors).");
    findings.push({ observation: `${backlinks.length} backlinks (${verifiedLinks.length} measured); ${competitorGaps.length} competitor gap prospects`, evidenceIds: evidence.slice(0, 2).map((e) => e.id) });
    actions.push("Run outreach against competitor link-intersect domains using your deepest content assets.");
  } else if (type === "report_summary") {
    const liveMetrics = pageMetrics.filter((m) => m.source !== "mock");
    const visibleMetrics = liveMetrics.length ? liveMetrics : pageMetrics;
    const totalSessions = visibleMetrics.reduce((s, m) => s + (m.organicSessions ?? 0), 0);
    const totalClicks = visibleMetrics.reduce((s, m) => s + (m.clicks ?? 0), 0);
    const totalImpressions = visibleMetrics.reduce((s, m) => s + (m.impressions ?? 0), 0);
    const completedTasks = tasks.filter((t) => t.status === "done");
    const openTasks = tasks.filter((t) => !["done", "cancelled"].includes(t.status));
    const overdueTasks = openTasks.filter((t) => t.deadline && new Date(t.deadline) < new Date());
    const gainers = keywordSeries.filter((s) => s.netDelta > 0);
    const losers = keywordSeries.filter((s) => s.netDelta < 0);

    sections.push(`## Performance summary (${brand} — ${domain})\n- **Data provenance:** ${liveMetrics.length ? "Live connected metrics" : pageMetrics.length ? "Sample/mock metrics only" : "No traffic measurements recorded yet"}\n- **Organic sessions:** ${totalSessions} | **Clicks:** ${totalClicks} | **Impressions:** ${totalImpressions}\n- **Keyword movement:** ${gainers.length} improved, ${losers.length} declined out of ${keywords.length} tracked\n- **Technical SEO score:** ${activeWebsite?.seoScore ?? activeWebsite?.audits?.[0]?.overallScore ?? "Not audited yet"} (${allDefects.length} open findings)`);

    sections.push(`## Completed work & active delivery\n- **Completed tasks (${completedTasks.length}):** ${completedTasks.length ? completedTasks.slice(0, 6).map((t) => t.title).join("; ") : "None recorded yet"}\n- **Open tasks (${openTasks.length}, ${overdueTasks.length} overdue):** ${openTasks.length ? openTasks.slice(0, 6).map((t) => `${t.title} (${t.priority})`).join("; ") : "Queue clear"}\n- **Content briefs / reports:** ${contentBriefs.length} brief(s), ${reports.length} stored report(s)`);

    const risks = [
      ...allDefects.filter((d) => ["critical", "high"].includes(d.severity)).slice(0, 4).map((d) => `[${d.severity}] ${d.checkType} on \`${d.url}\``),
      ...overdueTasks.slice(0, 3).map((t) => `Overdue task: ${t.title}`),
      ...losers.slice(0, 3).map((l) => `Ranking drop on \`${l.keyword}\` (#${l.earliest} -> #${l.latest})`),
    ];
    sections.push(`## Risks & next priorities\n${risks.length ? risks.map((r) => `- ${r}`).join("\n") : "- No critical risks flagged in stored workspace records."}\n\n**Next priorities:**\n1. Resolve high/critical technical defects and overdue delivery tasks.\n2. Execute content updates on #4–#20 striking-distance keywords.\n3. Re-audit and approve the client-facing monthly report after verification.`);
    findings.push({ observation: `${completedTasks.length} completed tasks, ${allDefects.length} open audit issues, ${gainers.length} improved keywords`, evidenceIds: evidence.slice(0, 2).map((e) => e.id) });
    actions.push("Review overdue tasks and critical audit findings before publishing the monthly client report.");
  }

  if (note) {
    const contextLabel = type === "content_brief" ? siteBrand : brand;
    sections.push(`## Analyst context\nClient: ${contextLabel}\nWebsite: ${activeWebsite?.domain ?? "not selected"}\n${note}`);
  }
  if (dataGaps.length) {
    sections.push(`## Data provenance & limitations\n${dataGaps.map((g) => `- ${g}`).join("\n")}`);
  }

  return {
    text: sections.join("\n\n"),
    evidence,
    draft: {
      summary: `Evidence-grounded ${SEO_WORKFLOWS[type].label.toLowerCase()} for ${brand} (${domain}).`,
      findings,
      actions,
      limitations: dataGaps.length ? dataGaps : ["Analysis strictly grounded in stored crawl, keyword, backlink, metric, and task records."],
    },
    topics: siteTopics.slice(0, 10),
    providerRequestId: null,
    usage: null,
  };
}
