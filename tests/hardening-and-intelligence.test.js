import { readFileSync } from "node:fs";
import request from "supertest";
import { describe, expect, it, vi } from "vitest";

import { createApp } from "../server/app.js";
import { createAiProvider } from "../server/ai/providerFactory.js";
import { PrismaKeywordRepository } from "../server/repositories/keywordRepository.js";
import { evaluateCrawledSite, isUrlBlockedByRobots, parseRobotsTxt, parseSitemapXml } from "../shared/seoAuditEngine.js";
import { exportKeywordsCsv, parseKeywordCsv } from "../shared/csv.js";
import { roles } from "../shared/permissions.js";
import { assertPublicTarget, isPrivateIp } from "../shared/ssrf.js";
import { generateSeoIntelligence } from "../shared/seoIntelligenceEngine.js";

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
    for (const file of ["ssrf.js", "csv.js", "seoAuditEngine.js", "seoIntelligenceEngine.js", "htmlExtractor.js"]) {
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
});
