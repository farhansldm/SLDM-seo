import { readFileSync } from "node:fs";
import request from "supertest";
import { describe, expect, it, vi } from "vitest";

import { createApp } from "../server/app.js";
import { createAiProvider } from "../server/ai/providerFactory.js";
import { PrismaKeywordRepository } from "../server/repositories/keywordRepository.js";
import { evaluateCrawledSite, isUrlBlockedByRobots, parseRobotsTxt, parseSitemapXml } from "../shared/seoAuditEngine.js";
import { exportKeywordsCsv, parseBacklinksCsv, parseKeywordCsv, parseMetricsCsv, parseRankingsCsv } from "../shared/csv.js";
import { extractHtmlSignals } from "../shared/htmlExtractor.js";
import { callGeminiInteractions, generateHybridKeywordIdeas, generateHybridSeoAnalysis } from "../shared/geminiSeo.js";
import { roles } from "../shared/permissions.js";
import { countryDefaultLocale } from "../shared/seoDisplay.js";
import { assertPublicTarget, isPrivateIp } from "../shared/ssrf.js";
import { generateSeoIntelligence } from "../shared/seoIntelligenceEngine.js";
import { dueDateLabel } from "../src/lib/formatDate.js";

describe("Security hardening & shared module parity", () => {
  it("blocks IPv4, CGNAT, IPv6, IPv4-mapped IPv6, opaque numeric hosts, and URL credentials", async () => {
    for (const ip of [
      "127.0.0.1",
      "10.2.3.4",
      "172.16.0.1",
      "192.168.1.50",
      "169.254.169.254",
      "100.64.0.1",
      "::1",
      "fe80::1",
      "fc00::1",
      "::ffff:127.0.0.1",
      "::ffff:169.254.169.254",
      "::ffff:7f00:1",
    ]) {
      expect(isPrivateIp(ip)).toBe(true);
    }

    for (const badUrl of [
      "https://localhost/admin",
      "https://metadata.google.internal/computeMetadata/v1/",
      "https://2130706433/",
      "https://0x7f000001/",
      "https://user:pass@example.com/",
      "https://[::ffff:127.0.0.1]/",
    ]) {
      await expect(assertPublicTarget(new URL(badUrl))).rejects.toThrow();
    }

    await expect(assertPublicTarget(new URL("https://example.com/"), async () => [{ address: "93.184.216.34" }])).resolves.toBeUndefined();
    await expect(assertPublicTarget(new URL("https://example.com/"), async () => [{ address: "::ffff:127.0.0.1" }])).rejects.toThrow();
  });

  it("neutralizes spreadsheet formula injection on CSV export and rejects groupId in CSV import", () => {
    const imported = parseKeywordCsv('keyword,searchVolume,groupId\n"seo, services",1200,malicious-id');
    expect(imported).toEqual([{ keyword: "seo, services", searchVolume: "1200" }]);

    const exported = exportKeywordsCsv([
      { keyword: "=cmd|'/C calc'!A0", searchVolume: 100, cpc: -2.5 },
      { keyword: "+1+1", searchVolume: 50 },
      { keyword: "@SUM(1,2)", searchVolume: 10 },
    ], ["keyword", "searchVolume", "cpc"]);

    expect(exported).toContain("'=cmd|'/C calc'!A0");
    expect(exported).toContain("'+1+1");
    expect(exported).toContain("'@SUM(1,2)");
    expect(exported).toContain(",-2.5");
  });

  it("keeps Supabase Edge _shared JS modules identical to root shared modules", () => {
    const read = (rel) => readFileSync(new URL(`../${rel}`, import.meta.url), "utf8");
    for (const file of ["ssrf.js", "csv.js", "seoDisplay.js", "seoAuditEngine.js", "seoIntelligenceEngine.js", "geminiSeo.js", "htmlExtractor.js"]) {
      expect(read(`supabase/functions/api/_shared/${file}`)).toBe(read(`shared/${file}`));
    }
  });
});

describe("SEO Audit Engine & Local Intelligence Model", () => {
  it("parses robots.txt rules, sitemaps, and evaluates structural/technical checks", () => {
    const robots = parseRobotsTxt("User-agent: *\nDisallow: /private/\nAllow: /private/public-guide\nSitemap: https://acme.test/sitemap.xml");
    expect(isUrlBlockedByRobots("https://acme.test/private/secret", robots)).toBe(true);
    expect(isUrlBlockedByRobots("https://acme.test/private/public-guide", robots)).toBe(false);

    const sitemap = parseSitemapXml("<urlset><url><loc>https://acme.test/</loc></url><url><loc>https://acme.test/orphan</loc></url></urlset>");
    expect(sitemap.urls).toEqual(["https://acme.test/", "https://acme.test/orphan"]);

    const evaluated = evaluateCrawledSite({
      pages: [
        {
          url: "https://acme.test/",
          statusCode: 200,
          title: "Acme SEO",
          metaDescription: "Technical SEO consulting.",
          h1: "Acme SEO Services",
          h1Count: 1,
          headingHierarchySkipped: true,
          canonicalUrl: "https://acme.test/",
          isIndexable: true,
          wordCount: 450,
          loadTimeMs: 420,
          missingAltImages: 0,
          hasViewport: false,
          hasJsonLd: false,
          invalidJsonLdCount: 1,
          missingOpenGraph: ["og:image"],
          mixedContentUrls: [],
          sitemapIncluded: true,
        },
      ],
      robots,
      sitemapUrls: new Set(sitemap.urls),
      brokenLinkMap: new Map([["https://acme.test/", ["https://acme.test/missing-link"]]]),
    });

    const types = evaluated.allChecks.map((c) => c.checkType);
    expect(types).toEqual(expect.arrayContaining([
      "missing_viewport",
      "invalid_structured_data",
      "missing_open_graph",
      "heading_hierarchy_gap",
      "broken_link",
    ]));
    expect(evaluated.score).toBeLessThan(100);
    expect(evaluated.diagnostics.orphanSitemapUrls).toEqual(["https://acme.test/orphan"]);
  });

  it("generates specific, non-boilerplate site intelligence across all 6 workflows with no external API key", async () => {
    const provider = createAiProvider({ AI_PROVIDER: "local", OPENAI_API_KEY: "" });
    expect(provider.name).toBe("local");

    const client = {
      id: "c1",
      companyName: "Acme Dental Marketing",
      status: "active",
      tasks: [{ title: "Fix /implants canonical", category: "technical", priority: "high", status: "todo", deadline: null }],
      reports: [],
      contentBriefs: [],
    };
    const crawlRun = {
      id: "crawl-1",
      status: "completed",
      source: "live",
      diagnostics: { crawledPages: 2, indexablePages: 2, averageLoadTimeMs: 620, averageWordCount: 540, robotsTxtFound: true, sitemapUrlCount: 2, schemaTypesFound: ["Dentist"] },
      crawledUrls: [
        {
          url: "https://acmedental.test/dental-implants-austin",
          statusCode: 200,
          title: "Dental Implants Austin",
          metaDescription: "Affordable dental implants in Austin TX.",
          h1: "Dental Implants Austin",
          isIndexable: true,
          wordCount: 720,
          loadTimeMs: 550,
          signals: { h2s: ["Cost & Financing", "Recovery Timeline"], bodySnippet: "dental implants austin titanium crown cost consultation" },
          checks: [{ status: "open", severity: "medium", checkType: "structured_data", description: "Missing Service schema", recommendation: "Add Service JSON-LD" }],
        },
        {
          url: "https://acmedental.test/services/implants",
          statusCode: 200,
          title: "Dental Implants Austin Services",
          metaDescription: "",
          h1: "Dental Implants Austin",
          isIndexable: true,
          wordCount: 360,
          loadTimeMs: 690,
          signals: { h2s: ["Why Choose Us"], bodySnippet: "dental implants austin services" },
          checks: [],
        },
      ],
    };
    const website = {
      id: "w1",
      domain: "acmedental.test",
      seoScore: 74,
      businessCategory: "Dental Marketing",
      primaryCountry: "United States",
      targetLocations: ["Austin"],
      preferredLocale: "en-US",
      keywords: [
        {
          id: "k1",
          keyword: "dental implants austin",
          intent: "commercial",
          searchVolume: 1400,
          difficulty: 45,
          rankings: [
            { rankPosition: 14, recordedAt: "2026-10-01T00:00:00Z", source: "gsc" },
            { rankPosition: 9, recordedAt: "2026-10-15T00:00:00Z", source: "gsc" },
          ],
        },
        {
          id: "k2",
          keyword: "teeth whitening austin price",
          intent: "transactional",
          searchVolume: 900,
          difficulty: 32,
          rankings: [],
        },
      ],
      backlinks: [{ sourceUrl: "https://dentistdir.example/list", targetUrl: "https://acmedental.test/", domainAuthority: 48, anchorText: "Acme Dental", isDofollow: true, source: "ahrefs" }],
      competitors: [{ domain: "rivaldental.test", priority: "high", backlinks: [{ sourceUrl: "https://austinhealth.example/top", domainAuthority: 62, anchorText: "Best Austin Dentists" }] }],
      pageMetrics: [{ recordedAt: "2026-10-15T00:00:00Z", url: "/dental-implants-austin", source: "gsc", organicSessions: 310, clicks: 190, impressions: 4200, avgPosition: 8.4 }],
      audits: [],
      crawlRuns: [crawlRun],
    };

    for (const type of ["keyword_expansion", "backlink_prospects", "ranking_explanation", "content_brief", "audit_summary", "report_summary"]) {
      const output = generateSeoIntelligence({ type, client, website, crawlRun, instructions: "Prioritize dental implants austin" });
      expect(output.text).toContain("acmedental.test");
      expect(output.text).not.toContain("Validate long-tail service and comparison terms against current volume");
      expect(output.evidence.length).toBeGreaterThan(0);
    }

    const expansion = generateSeoIntelligence({ type: "keyword_expansion", client, website, crawlRun });
    expect(expansion.text).toContain("Cannibalization risk");
    expect(expansion.text).toContain("Content gap:");
    expect(expansion.text).toContain("teeth whitening austin price");

    const brief = generateSeoIntelligence({ type: "content_brief", client, website, crawlRun, instructions: "dental implants austin" });
    expect(brief.text).toContain('"@context": "https://schema.org"');
    expect(brief.text).toContain("Dental Implants Austin");

    const prospects = generateSeoIntelligence({ type: "backlink_prospects", client, website, crawlRun });
    expect(prospects.text).toContain("https://austinhealth.example/top");
    expect(prospects.text).toContain("DA 62");
  });

  it("blocks seo-dashboard access for unauthorized roles on Express and deletes only mock rankings when regenerating samples", async () => {
    const deleteCalls = [];
    const repo = new PrismaKeywordRepository({
      keywordRanking: {
        deleteMany: async (arg) => { deleteCalls.push(arg); return { count: 1 }; },
        createMany: async () => ({ count: 1 }),
        findMany: async () => [],
      },
    });
    await repo.replaceRankings("k1", [{ rankPosition: 10, recordedAt: new Date(), source: "mock" }]);
    expect(deleteCalls[0]).toEqual({ where: { keywordId: "k1", source: "mock" } });

    const app = createApp({
      userRepository: {
        findUserBySupabaseAuthId: async (id) => ({
          id,
          agencyId: "a1",
          email: `${id}@test.dev`,
          isActive: true,
          role: { name: id === "guest" ? "unprivileged" : roles.MANAGER },
          clientId: null,
          assignments: [{ clientId: "c1" }],
        }),
      },
      authProvider: { verifyAccessToken: async (id) => ({ id }) },
      seoDashboardRepository: {
        findWebsiteDashboard: async () => ({
          id: "w1",
          clientId: "c1",
          domain: "acme.test",
          seoScore: 80,
          isMock: false,
          client: { id: "c1", agencyId: "a1", companyName: "Acme" },
          pageMetrics: [],
          keywords: [],
          audits: [],
          competitors: [],
          backlinks: [],
          tasks: [],
        }),
      },
    });

    const denied = await request(app).get("/api/v1/websites/w1/seo-dashboard").set("Authorization", "Bearer guest");
    expect(denied.status).toBe(403);

    const allowed = await request(app).get("/api/v1/websites/w1/seo-dashboard").set("Authorization", "Bearer manager");
    expect(allowed.status).toBe(200);
    vi.clearAllMocks();
  });

  it("decodes HTML entities, allows decorative alt=\"\", skips 1x1 tracking pixels, sets robots found, and avoids latency false-positives", () => {
    const signals = extractHtmlSignals(
      `<!doctype html><html><head><title>Sparkle &#038; Shine Car Wash</title><meta property="og:site_name" content="Sparkle Shine"></head><body><header><nav>Menu Home About</nav></header><main><h1>Hand Car Wash &#038; Detailing</h1><img src="/hero.jpg" alt=""><img src="https://www.facebook.com/tr?id=123&ev=PageView" width="1" height="1"><p>Premium ceramic coating in Melbourne.</p></main><footer>Copyright</footer></body></html>`,
      { finalUrl: "https://sparkle.test/", statusCode: 200, loadTimeMs: 2100 },
    );
    expect(signals.title).toBe("Sparkle & Shine Car Wash");
    expect(signals.h1).toBe("Hand Car Wash & Detailing");
    expect(signals.missingAltImages).toBe(0);
    expect(signals.bodySnippet).not.toContain("Menu Home About");

    expect(parseRobotsTxt("").found).toBe(false);
    expect(parseRobotsTxt("User-agent: *\nAllow: /").found).toBe(true);

    const stableAudit = evaluateCrawledSite({ pages: [{ ...signals, hasViewport: true, hasJsonLd: true, canonicalUrl: "https://sparkle.test/", isIndexable: true, wordCount: 400, missingOpenGraph: [], mixedContentUrls: [], robotsBlocked: false }], robots: parseRobotsTxt("User-agent: *\nAllow: /"), sitemapUrls: new Set(["https://sparkle.test/"]), brokenLinkMap: new Map() });
    expect(stableAudit.allChecks.some((c) => c.checkType === "slow_page")).toBe(false);
  });

  it("hides CRM client labels from public briefs, maps country locales, and formats calendar due dates", () => {
    expect(countryDefaultLocale("Australia")).toBe("en-AU");

    const soonToday = new Date();
    soonToday.setHours(23, 59, 0, 0);
    expect(["Due today", "Overdue today"]).toContain(dueDateLabel(soonToday.toISOString()));

    const tomorrow = new Date();
    tomorrow.setDate(tomorrow.getDate() + 1);
    expect(dueDateLabel(tomorrow.toISOString())).toBe("Due in 1d");

    const client = {
      id: "c1",
      companyName: "Internal CRM Code {testing}",
      tasks: [{ title: "Fix titles", status: "in_progress", priority: "high", category: "technical" }],
    };
    const website = {
      id: "w1",
      domain: "rrcw.com.au",
      primaryCountry: "Australia",
      keywords: [{ id: "k1", keyword: "car detailing melbourne", intent: "commercial", searchVolume: 900, difficulty: 30, rankings: [] }],
      crawlRuns: [{
        id: "cr1",
        status: "completed",
        crawledUrls: [{
          url: "https://rrcw.com.au/",
          title: "Red Rose Car Wash &#038; Detailing",
          h1: "Red Rose Car Wash",
          statusCode: 200,
          isIndexable: true,
          wordCount: 500,
          signals: { h2s: ["Services"] },
          checks: [],
        }],
      }],
    };
    const brief = generateSeoIntelligence({ type: "content_brief", client, website, crawlRun: website.crawlRuns[0], instructions: "car detailing melbourne" });
    expect(brief.text).not.toContain("{testing}");
    expect(brief.text).not.toContain("Internal CRM Code");
    expect(brief.text).not.toContain("in_progress");
    expect(brief.text).toContain("https://rrcw.com.au/car-detailing-melbourne");
  });

  it("calls Gemini 4 Interactions API without sampling params and falls back cleanly on error", async () => {
    let capturedBody = null;
    let capturedHeaders = null;
    const mockFetch = async (_url, init) => {
      capturedHeaders = init.headers;
      capturedBody = JSON.parse(init.body);
      return new Response(JSON.stringify({
        id: "int-123",
        model: "gemini-4-hydrogen",
        status: "completed",
        outputs: [{ type: "text", text: "## Prioritized Recommendations\nFix missing H1 [E1] and publish detailing guide." }],
        usage: { total_tokens: 420 },
      }), { status: 200, headers: { "Content-Type": "application/json" } });
    };

    const direct = await callGeminiInteractions({
      apiKey: "test-key",
      systemInstruction: "Grounded SEO analyst",
      input: "Analyze website",
      fetchImpl: mockFetch,
    });
    expect(direct.text).toContain("[E1]");
    expect(capturedHeaders["Api-Revision"]).toBe("2026-05-20");
    expect(capturedHeaders["x-goog-api-key"]).toBe("test-key");
    expect(capturedBody.model).toBe("gemini-4-hydrogen");
    expect(capturedBody.store).toBe(false);
    expect(capturedBody.temperature).toBeUndefined();
    expect(capturedBody.top_p).toBeUndefined();
    expect(capturedBody.top_k).toBeUndefined();

    const hybridSuccess = await generateHybridSeoAnalysis({
      type: "audit_summary",
      client: { companyName: "Internal {testing}" },
      website: { domain: "rrcw.com.au" },
      crawlRun: null,
      apiKey: "test-key",
      fetchImpl: mockFetch,
    });
    expect(hybridSuccess.provider).toBe("gemini");
    expect(hybridSuccess.providerRequestId).toBe("int-123");

    const hybridFallback = await generateHybridSeoAnalysis({
      type: "audit_summary",
      client: { companyName: "Test Site" },
      website: { domain: "rrcw.com.au" },
      crawlRun: null,
      apiKey: "test-key",
      fetchImpl: async () => new Response(JSON.stringify({ error: { message: "Rate limit" } }), { status: 429 }),
    });
    expect(hybridFallback.provider).toBe("local");
    expect(hybridFallback.fallbackReason).toContain("429");

    const geminiProvider = createAiProvider({ AI_PROVIDER: "gemini", GEMINI_API_KEY: "test-key", GEMINI_MODEL: "gemini-4-hydrogen" });
    expect(geminiProvider.name).toBe("gemini");

    const kwIdeas = await generateHybridKeywordIdeas({
      seed: "car wash",
      location: "Australia",
      website: { domain: "rrcw.com.au" },
      crawlRun: null,
      existingKeywords: [],
      apiKey: "test-key",
      fetchImpl: async () => new Response(JSON.stringify({
        id: "int-kw",
        outputs: [{ type: "text", text: JSON.stringify([{ keyword: "hand car wash melbourne", group: "core", intent: "transactional", estimatedVolume: 1200, estimatedDifficulty: 34, rationale: "High buyer intent" }]) }],
      }), { status: 200 }),
    });
    expect(kwIdeas.ideas[0]).toMatchObject({ keyword: "hand car wash melbourne", source: "gemini_research_estimate", location: "Australia" });
  });

  it("handles CSR SPA shells without false missing_h1/thin_content and produces grammatical meta descriptions for long phrases", () => {
    const csr = extractHtmlSignals(
      `<!doctype html><html><head><title>RR Car Wash Parramatta</title><script type="module" src="/assets/index.js"></script></head><body><div id="root"></div></body></html>`,
      { finalUrl: "https://rrcw.com.au/", statusCode: 200, loadTimeMs: 420 },
    );
    expect(csr.isClientRendered).toBe(true);
    const audited = evaluateCrawledSite({ pages: [csr], robots: parseRobotsTxt("User-agent: *\nAllow: /"), sitemapUrls: new Set(["https://rrcw.com.au/"]), brokenLinkMap: new Map() });
    const types = audited.allChecks.map((c) => c.checkType);
    expect(types).toContain("client_rendered_content");
    expect(types).not.toContain("missing_h1");
    expect(types).not.toContain("thin_content");

    const brief = generateSeoIntelligence({
      type: "content_brief",
      client: { companyName: "Square Loans {internal}", tasks: [{ title: "Internal Admin Task", status: "todo", priority: "high" }] },
      website: { domain: "squareloans.com.au", businessCategory: "Commercial Finance & Loans", primaryCountry: "Australia" },
      crawlRun: null,
      instructions: "hand car wash and ceramic detailing services in parramatta",
    });
    expect(brief.text).not.toMatch(/and\.\s*`?$/m);
    expect(brief.text).toContain("FAQPage");
    expect(brief.text).toContain("YMYL");
    expect(brief.evidence.some((e) => e.kind === "task")).toBe(false);
  });

  it("parses GSC/GA4 metrics, keyword rankings, and backlinks CSV imports accurately", () => {
    const metrics = parseMetricsCsv("Date,Page,Clicks,Impressions,CTR,Position,Organic Sessions\n2026-12-08,/services,\"1,200\",\"14,500\",8.2%,4.3,950");
    expect(metrics[0]).toMatchObject({ date: "2026-12-08", url: "/services", clicks: 1200, impressions: 14500, ctr: 0.082, avgPosition: 4.3, organicSessions: 950 });

    const ranks = parseRankingsCsv("Query,Position,Date\ncar wash parramatta,6,2026-12-08");
    expect(ranks[0]).toMatchObject({ keyword: "car wash parramatta", rankPosition: 6, recordedAt: "2026-12-08" });

    const todayIso = new Date().toISOString().slice(0, 10);
    const headerlessRanks = parseRankingsCsv("sydney leads,4,2026-12-08\ncar wash,9");
    expect(headerlessRanks).toEqual([
      expect.objectContaining({ keyword: "sydney leads", rankPosition: 4, recordedAt: "2026-12-08" }),
      expect.objectContaining({ keyword: "car wash", rankPosition: 9, recordedAt: todayIso }),
    ]);

    const links = parseBacklinksCsv("sourceUrl,targetUrl,DA,anchorText,rel\nhttps://directory.au/car-wash,https://rrcw.com.au/,52,RR Car Wash,nofollow");
    expect(links[0]).toMatchObject({ sourceUrl: "https://directory.au/car-wash", domainAuthority: 52, isDofollow: false });
  });
});
