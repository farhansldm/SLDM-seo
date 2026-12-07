import { afterEach, describe, expect, it, vi } from "vitest";
import { parseKeywordCsv } from "../supabase/functions/api/_shared/keyword-csv.js";
import { auditRoutes } from "../supabase/functions/api/audits.ts";
import { dashboardRoutes } from "../supabase/functions/api/dashboard.ts";
import { keywordRoutes } from "../supabase/functions/api/keywords.ts";
import { aiRoutes, reportRoutes } from "../supabase/functions/api/reports-ai.ts";
import { countLabel } from "../src/lib/formatDate.js";
import { performanceDataLabel, searchEngineLabels, taskStatusLabel } from "../src/lib/workspaceLabels.js";
import { displayReportSummary, displaySeoScore } from "../shared/seoDisplay.js";
import { evidenceDraft, makeEvidence } from "../supabase/functions/api/_shared/seo-analyst.js";

vi.mock("../supabase/functions/api/_shared/auth.ts", () => ({
  authenticate: async () => ({ id: "admin", role: "admin", agencyId: "agency" }),
  requirePermission: () => {},
  clientsFor: () => null,
}));
vi.mock("../supabase/functions/api/_shared/data.ts", () => ({
  assertClient: async () => ({ id: "client", companyName: "Test client" }),
  assertWebsite: async () => ({ id: "website", domain: "example.com", clientId: "client" }),
}));

function fakeDb(initial) {
  const tables = structuredClone(initial);
  return { tables, from(table) {
    const rows = () => (tables[table] ??= []);
    const filters = [];
    let action = "select", value, single = false, offset = 0, limit = Infinity;
    const q = {
      select: () => q,
      eq: (key, match) => { filters.push((row) => row[key] === match); return q; },
      neq: (key, match) => { filters.push((row) => row[key] !== match); return q; },
      in: (key, matches) => { filters.push((row) => matches.includes(row[key])); return q; },
      gte: (key, match) => { filters.push((row) => row[key] >= match); return q; },
      lt: (key, match) => { filters.push((row) => row[key] < match); return q; },
      order: () => q,
      limit: (count) => { limit = count; return q; },
      range: (start, end) => { offset = start; limit = end + 1; return q; },
      single: () => { single = true; return q; },
      maybeSingle: () => q.single(),
      insert: (input) => { action = "insert"; value = Array.isArray(input) ? input : [input]; return q; },
      update: (input) => { action = "update"; value = input; return q; },
      delete: () => { action = "delete"; return q; },
      then(resolve) {
        let result = rows().filter((row) => filters.every((test) => test(row)));
        if (action === "insert") { rows().push(...value); result = value; }
        if (action === "update") result.forEach((row) => Object.assign(row, value));
        if (action === "delete") tables[table] = rows().filter((row) => !result.includes(row));
        return resolve({ data: single ? result[0] ?? null : result.slice(offset, limit), error: null });
      },
    };
    return q;
  } };
}

function request(path, method, body) {
  return new Request(`https://example.test${path}`, { method, body: body === undefined ? undefined : JSON.stringify(body) });
}

afterEach(() => vi.unstubAllGlobals());

describe("audit sheet regressions on Edge", () => {
  it("imports quoted data and a plain keyword list, preserving canonical headers", async () => {
    expect(parseKeywordCsv('"keyword","searchVolume","location","groupId"\r\n"Car ""care""","120","Sydney, AU","ignored"'))
      .toEqual([{ keyword: 'Car "care"', searchVolume: "120", location: "Sydney, AU" }]);
    const db = fakeDb({ Keyword: [] });
    const path = "/websites/website/keywords/import";
    const result = await keywordRoutes(request(path, "POST", { csv: "car wash\r\ncar detailing\r\ncar wash" }), path, db);
    expect(result.payload).toMatchObject({ imported: 2, skipped: 1 });
    expect(db.tables.Keyword.map((row) => row.keyword)).toEqual(["car wash", "car detailing"]);
  });

  it("generates a chartable 30-day sample without deleting measured rankings", async () => {
    const db = fakeDb({
      Keyword: [{ id: "term", websiteId: "website", keyword: "car wash" }],
      KeywordRanking: [
        { id: "old", keywordId: "term", source: "mock", recordedAt: "2020-01-01" },
        { id: "measured", keywordId: "term", source: "provider", recordedAt: "2020-02-01", rankPosition: 9 },
      ],
    });
    const path = "/websites/website/keywords/generate-rankings";
    const result = await keywordRoutes(request(path, "POST", { days: 30 }), path, db);
    expect(result.payload.keywords[0].rankings.filter((row) => row.source === "mock")).toHaveLength(30);
    expect(db.tables.KeywordRanking).toContainEqual(expect.objectContaining({ id: "measured" }));
    expect(db.tables.KeywordRanking).not.toContainEqual(expect.objectContaining({ id: "old" }));
  });

  it("records homepage findings, reopens a resolved check and creates a task", async () => {
    vi.stubGlobal("fetch", vi.fn().mockResolvedValue(new Response("<html><title>Car wash</title></html>")));
    const db = fakeDb({ Website: [{ id: "website" }] });
    const path = "/websites/website/audits/run";
    const result = await auditRoutes(request(path, "POST"), path, db);
    expect(result.payload.run).toMatchObject({ source: "live", status: "completed", totalUrls: 1 });
    const check = result.payload.run.checks.find((item) => item.checkType === "missing_h1");
    expect(check).toBeDefined();
    const resolution = `/technical-checks/${check.id}/resolution`;
    for (const resolved of [true, false]) {
      const update = await auditRoutes(request(resolution, "PATCH", { resolved }), resolution, db);
      expect(update.payload.check.status).toBe(resolved ? "resolved" : "open");
    }
    const create = `/technical-checks/${check.id}/create-task`;
    expect((await auditRoutes(request(create, "POST"), create, db)).payload.task)
      .toMatchObject({ clientId: "client", websiteId: "website", status: "todo" });
  });

  it("builds a dated report with a real organic series and no unaudited score", async () => {
    const db = fakeDb({
      Website: [{ id: "website", clientId: "client", seoScore: null }],
      Client: [{ id: "client", companyName: "Test client" }],
      Task: [
        { clientId: "client", createdAt: "2026-11-30T00:00:00Z", status: "done" },
        { clientId: "client", createdAt: "2026-12-03T21:00:00Z", status: "done" },
      ],
      PageMetric: [
        { websiteId: "website", recordedAt: "2026-12-03T21:00:00Z", source: "provider", organicSessions: 7, clicks: 3 },
        { websiteId: "website", recordedAt: "2026-12-03T00:00:00Z", source: "mock", organicSessions: 99 },
      ],
    });
    const path = "/reports";
    const result = await reportRoutes(request(path, "POST", { clientId: "client", periodStart: "2026-12-01", periodEnd: "2026-12-03" }), path, db);
    expect(result.payload.report.summary).toContain("has not been audited yet");
    expect(result.payload.report.reportData).toMatchObject({
      tasks: { completed: 1 },
      performance: { organicTraffic: 7, clicks: 3, trend: [{ date: "2026-12-03" }] },
    });
  });

  it("does not confuse a missing audit and missing measurements with zero scores", async () => {
    const db = fakeDb({ Client: [{ id: "client", companyName: "Test client" }] });
    const path = "/websites/website/seo-dashboard";
    const result = await dashboardRoutes(request(path, "GET"), path, db);
    expect(result.payload).toMatchObject({
      freshness: { mode: "unconnected", lastUpdatedAt: null },
      kpis: { seoScore: null, clicks: null, averagePosition: null },
    });
  });

  it("preserves a real zero audit score and corrects legacy unaudited summaries", async () => {
    expect(displaySeoScore(0, { seoScore: null, lastAuditAt: null })).toBe("No audit");
    expect(displaySeoScore(0, { seoScore: 0, lastAuditAt: "2026-12-01" })).toBe(0);
    const oldCopy = "Test client has an SEO health score of not audited yet. Other text.";
    expect(displayReportSummary(oldCopy, { averageScore: null })).toBe("Test client has not been audited yet. Other text.");
    const db = fakeDb({
      Client: [{ id: "client", companyName: "Test client" }],
      Report: [{ id: "old", clientId: "client", summary: oldCopy, reportData: { technicalHealth: { averageScore: null } } }],
    });
    const path = "/reports/old/download";
    expect((await reportRoutes(request(path, "GET"), path, db)).payload)
      .toContain("Test client has not been audited yet. Other text.");
  });

  it("generates a cited audit draft using the selected client's live findings only", async () => {
    const db = fakeDb({
      CrawlRun: [
        { id: "r1", websiteId: "website", clientId: "client", status: "completed", source: "live" },
        { id: "r2", websiteId: "website", clientId: "other", status: "completed", source: "live" },
      ],
      TechnicalCheck: [
        { crawlRunId: "r1", status: "open", severity: "medium", checkType: "h1", description: "Homepage H1 is missing" },
        { crawlRunId: "r2", status: "open", severity: "critical", checkType: "status", description: "Other tenant secret" },
      ],
    });
    const path = "/ai/generate";
    const input = { type: "audit_summary", clientId: "client", websiteId: "website" };
    const draft = (await aiRoutes(request(path, "POST", input), path, db)).payload.request;
    expect(draft).toMatchObject({ provider: "workspace-evidence", reviewStatus: "pending" });
    expect(draft.outputText).toContain("Homepage H1 is missing [E2]");
    expect(draft.outputText).not.toContain("Other tenant");
    await expect(aiRoutes(request(path, "POST", { ...input, clientId: "other" }), path, db))
      .rejects.toMatchObject({ status: 422 });
  });

  it("excludes sample observations and does not invent ranking findings", () => {
    const evidence = makeEvidence({
      keywords: [{ id: "k1", keyword: "car wash" }],
      rankings: [{ keywordId: "k1", source: "mock", rankPosition: 1 }],
      metrics: [{ source: "mock", clicks: 99 }],
      backlinks: [{ source: "mock", sourceUrl: "https://example.com" }],
    });
    expect(evidence.map((row) => row.kind)).toEqual(["keyword"]);
    const draft = evidenceDraft("ranking_explanation", evidence);
    expect(draft.findings).toEqual([]);
    expect(draft.limitations).toContain("No ranking evidence is available in this scope.");
  });

  it("uses consistent labels without presenting unsynced data as live", () => {
    expect(countLabel(1, "website")).toBe("1 website");
    expect(countLabel(1, "known link")).toBe("1 known link");
    expect(countLabel(2, "task")).toBe("2 tasks");
    expect(taskStatusLabel("todo")).toBe("To do");
    expect(taskStatusLabel("in_progress")).toBe("In progress");
    expect(searchEngineLabels(["google", "bing"])).toBe("Google, Bing");
    expect(performanceDataLabel({ mode: "live", lastUpdatedAt: null })).toBe("Awaiting connected data");
  });
});
