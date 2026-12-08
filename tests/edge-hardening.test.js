import { beforeEach, describe, expect, it, vi } from "vitest";
import { rolePermissions } from "../shared/permissions.js";

let currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };

vi.mock("../supabase/functions/api/_shared/auth.ts", () => ({
  authenticate: async () => currentUser,
  requirePermission: (user, ...allowed) => {
    const grants = new Set(rolePermissions[user.role] ?? []);
    if (!allowed.some((perm) => grants.has(perm))) {
      const err = new Error("Insufficient permissions");
      err.status = 403;
      throw err;
    }
  },
  clientsFor: (user) => {
    if (user.role === "admin") return null;
    if (user.role === "client") return user.clientId ? [user.clientId] : [];
    return user.assignedClientIds ?? [];
  },
}));

vi.mock("../supabase/functions/api/_shared/data.ts", async () => {
  const { HttpError } = await import("../supabase/functions/api/_shared/http.ts");
  return {
    assertClient: async (db, user, clientId) => {
      const row = (db.tables.Client ?? []).find((c) => c.id === clientId);
      if (!row || row.agencyId !== user.agencyId) throw new HttpError(404, "Client not found or access denied");
      if (user.role === "client" && user.clientId !== clientId) throw new HttpError(404, "Client not found or access denied");
      if (["manager", "employee"].includes(user.role) && !user.assignedClientIds.includes(clientId)) throw new HttpError(404, "Client not found or access denied");
      return row;
    },
    assertWebsite: async (db, user, websiteId) => {
      const site = (db.tables.Website ?? []).find((w) => w.id === websiteId);
      if (!site) throw new HttpError(404, "Website not found or access denied");
      const client = (db.tables.Client ?? []).find((c) => c.id === site.clientId);
      if (!client || client.agencyId !== user.agencyId) throw new HttpError(404, "Website not found or access denied");
      if (user.role === "client" && user.clientId !== site.clientId) throw new HttpError(404, "Website not found or access denied");
      if (["manager", "employee"].includes(user.role) && !user.assignedClientIds.includes(site.clientId)) throw new HttpError(404, "Website not found or access denied");
      return site;
    },
    activity: async () => {},
  };
});

import { auditRoutes } from "../supabase/functions/api/audits.ts";
import { dashboardRoutes } from "../supabase/functions/api/dashboard.ts";
import { keywordRoutes } from "../supabase/functions/api/keywords.ts";
import { taskRoutes } from "../supabase/functions/api/operations.ts";
import { reportRoutes } from "../supabase/functions/api/reports-ai.ts";
import { websiteRoutes } from "../supabase/functions/api/websites.ts";

function fakeDb(initial) {
  const tables = structuredClone(initial);
  return {
    tables,
    from(table) {
      const rows = () => (tables[table] ??= []);
      const filters = [];
      const orders = [];
      let action = "select", value, single = false, offset = 0, limit = Infinity;
      const q = {
        select: () => q,
        eq: (key, match) => { filters.push((row) => row[key] === match); return q; },
        neq: (key, match) => { filters.push((row) => row[key] !== match); return q; },
        in: (key, matches) => { filters.push((row) => matches.includes(row[key])); return q; },
        gte: (key, match) => { filters.push((row) => row[key] >= match); return q; },
        lt: (key, match) => { filters.push((row) => row[key] < match); return q; },
        order: (key, opts) => { if (key) orders.push({ key, asc: opts?.ascending ?? true }); return q; },
        limit: (count) => { limit = count; return q; },
        range: (start, end) => { offset = start; limit = end + 1; return q; },
        single: () => { single = true; return q; },
        maybeSingle: () => q.single(),
        insert: (input) => { action = "insert"; value = Array.isArray(input) ? input : [input]; return q; },
        update: (input) => { action = "update"; value = input; return q; },
        delete: () => { action = "delete"; return q; },
        then(resolve) {
          let result = rows().filter((row) => filters.every((test) => test(row)));
          if (action === "select" && orders.length) {
            result = [...result].sort((a, b) => {
              for (const { key, asc } of orders) {
                const av = a[key] ?? "", bv = b[key] ?? "";
                if (av < bv) return asc ? -1 : 1;
                if (av > bv) return asc ? 1 : -1;
              }
              return 0;
            });
          }
          if (action === "insert") { rows().push(...value); result = value; }
          if (action === "update") result.forEach((row) => Object.assign(row, value));
          if (action === "delete") tables[table] = rows().filter((row) => !result.includes(row));
          return resolve({ data: single ? result[0] ?? null : result.slice(offset, limit), error: null });
        },
      };
      return q;
    },
  };
}

function makeReq(path, method = "GET", body) {
  return new Request(`https://example.test${path}`, {
    method,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
}

describe("Supabase Edge RBAC & Tenant Hardening", () => {
  beforeEach(() => {
    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };
  });

  it("blocks cross-tenant admin leak on GET /reports and hides unapproved drafts from client", async () => {
    const db = fakeDb({
      Client: [
        { id: "c-a", agencyId: "agency-a", companyName: "Alpha Co", status: "active" },
        { id: "c-b", agencyId: "agency-b", companyName: "Secret Co", status: "active" },
      ],
      Report: [
        { id: "r-a1", clientId: "c-a", title: "Alpha Draft", status: "draft", createdAt: "2026-10-01T00:00:00Z" },
        { id: "r-a2", clientId: "c-a", title: "Alpha Approved", status: "approved", createdAt: "2026-10-02T00:00:00Z" },
        { id: "r-b1", clientId: "c-b", title: "Tenant B Leak", status: "approved", createdAt: "2026-10-03T00:00:00Z" },
      ],
    });

    const adminRes = await reportRoutes(makeReq("/reports"), "/reports", db);
    expect(adminRes.payload.reports.map((r) => r.id)).toEqual(["r-a2", "r-a1"]);

    currentUser = { id: "client-u1", role: "client", agencyId: "agency-a", clientId: "c-a", assignedClientIds: [] };
    const clientRes = await reportRoutes(makeReq("/reports"), "/reports", db);
    expect(clientRes.payload.reports.map((r) => r.id)).toEqual(["r-a2"]);
  });

  it("returns the full Client Portal contract from Edge GET /portal/dashboard", async () => {
    currentUser = { id: "client-u1", role: "client", agencyId: "agency-a", clientId: "c-a", assignedClientIds: [] };
    const nowIso = new Date().toISOString();
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co", status: "active" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test", seoScore: 86 }],
      Keyword: [{ id: "kw-1", websiteId: "w-1", keyword: "alpha seo" }],
      KeywordRanking: [
        { keywordId: "kw-1", rankPosition: 12, recordedAt: nowIso, source: "gsc" },
        { keywordId: "kw-1", rankPosition: 6, recordedAt: nowIso, source: "gsc" },
      ],
      Task: [{ id: "t-1", clientId: "c-a", title: "Ship schema", status: "done", priority: "high", createdAt: nowIso }],
      Report: [{ id: "r-1", clientId: "c-a", title: "Monthly Report", status: "approved", createdAt: nowIso }],
    });

    const res = await reportRoutes(makeReq("/portal/dashboard"), "/portal/dashboard", db);
    expect(res.status).toBe(200);
    expect(res.payload).toMatchObject({
      client: { id: "c-a", companyName: "Alpha Co" },
      websites: [{ id: "w-1", domain: "alpha.test", seoScore: 86 }],
      keywordMovement: { improved: 1, declined: 0 },
      completedWork: ["Ship schema"],
      audience: "client",
    });
    expect(res.payload.approvedReports).toHaveLength(1);
  });

  it("computes real rankingMovement, topKeywords, distribution, and shareOfVoice on Edge seo-dashboard", async () => {
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test", seoScore: 88, isMock: false }],
      Keyword: [{ id: "kw-1", websiteId: "w-1", keyword: "alpha seo" }],
      KeywordRanking: [
        { keywordId: "kw-1", rankPosition: 9, recordedAt: "2026-10-01T00:00:00Z", source: "gsc" },
        { keywordId: "kw-1", rankPosition: 3, recordedAt: "2026-10-10T00:00:00Z", source: "gsc" },
      ],
      Competitor: [{ id: "comp-1", websiteId: "w-1", domain: "rival.test", priority: "high" }],
      CompetitorKeyword: [{ competitorId: "comp-1", keyword: "alpha seo", rankPosition: 5, recordedAt: "2026-10-10T00:00:00Z" }],
      CrawlRun: [{ id: "run-1", websiteId: "w-1", status: "completed", completedAt: "2026-10-10T00:00:00Z" }],
      TechnicalCheck: [{ id: "chk-1", crawlRunId: "run-1", status: "open", severity: "critical" }],
    });

    const res = await dashboardRoutes(makeReq("/websites/w-1/seo-dashboard"), "/websites/w-1/seo-dashboard", db);
    expect(res.payload.kpis.rankingMovement).toMatchObject({ improved: 1, top3: 1, top10: 1 });
    expect(res.payload.kpis.auditHealth).toMatchObject({ openIssues: 1, criticalIssues: 1, score: 88 });
    expect(res.payload.topKeywords[0]).toMatchObject({ keyword: "alpha seo", position: 3, change: 6 });
    expect(res.payload.competitors[0].keywordCount).toBe(1);
    expect(res.payload.shareOfVoice).toHaveLength(2);
  });

  it("blocks client role on Edge keyword endpoints and blocks employees on workload and alerts", async () => {
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test" }],
    });

    currentUser = { id: "client-u1", role: "client", agencyId: "agency-a", clientId: "c-a", assignedClientIds: [] };
    await expect(keywordRoutes(makeReq("/websites/w-1/keywords"), "/websites/w-1/keywords", db)).rejects.toMatchObject({ status: 403 });

    currentUser = { id: "emp-1", role: "employee", agencyId: "agency-a", assignedClientIds: ["c-a"] };
    await expect(taskRoutes(makeReq("/tasks/workload"), "/tasks/workload", db)).rejects.toMatchObject({ status: 403 });
    await expect(taskRoutes(makeReq("/alerts"), "/alerts", db)).rejects.toMatchObject({ status: 403 });
  });

  it("writes schema-valid Notification and Alert records and returns 201 even if side-effect inserts warn", async () => {
    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test" }],
      ClientAssignment: [{ clientId: "c-a", userId: "mgr-1" }],
      User: [{ id: "mgr-1", agencyId: "agency-a", isActive: true, roleId: "role-mgr", fullName: "Mgr", email: "mgr@test.dev" }],
      Role: [{ id: "role-mgr", name: "manager" }],
      Task: [],
      Notification: [],
      Alert: [],
    });

    const dueSoon = new Date(Date.now() + 2 * 3600 * 1000).toISOString();
    const res = await taskRoutes(
      makeReq("/tasks", "POST", { clientId: "c-a", websiteId: "w-1", assignedTo: "mgr-1", title: "Fix canonicals", deadline: dueSoon }),
      "/tasks",
      db,
    );
    expect(res.status).toBe(201);
    expect(db.tables.Notification[0]).toMatchObject({ userId: "mgr-1", isRead: false });
    expect(db.tables.Notification[0].title).toBeUndefined();
    expect(db.tables.Alert[0]).toMatchObject({ alertType: "task_deadline", entityType: "task", entityId: res.payload.task.id });
    expect(db.tables.Alert[0].title).toContain("Fix canonicals");

    const commentRes = await taskRoutes(makeReq(`/tasks/${res.payload.task.id}/comments`, "POST", { comment: "Checked robots" }), `/tasks/${res.payload.task.id}/comments`, db);
    expect(commentRes.status).toBe(201);
    expect(commentRes.payload.task.comments).toHaveLength(1);
  });

  it("crawls child sitemaps from sitemapindex and syncs Website.seoScore when resolving a technical check", async () => {
    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test", seoScore: null }],
    });

    vi.stubGlobal("fetch", vi.fn(async (input) => {
      const target = typeof input === "string" ? input : input.url;
      if (target.endsWith("/robots.txt")) {
        return new Response("User-agent: *\nSitemap: https://alpha.test/sitemap.xml", { status: 200, headers: { "content-type": "text/plain" } });
      }
      if (target.endsWith("/sitemap.xml")) {
        return new Response("<sitemapindex><sitemap><loc>https://alpha.test/page-sitemap.xml</loc></sitemap></sitemapindex>", { status: 200, headers: { "content-type": "application/xml" } });
      }
      if (target.endsWith("/page-sitemap.xml")) {
        return new Response("<urlset><url><loc>https://alpha.test/services</loc></url></urlset>", { status: 200, headers: { "content-type": "application/xml" } });
      }
      if (target.endsWith("/services")) {
        return new Response("<html><head><title>Services</title></head><body><h1>Car Wash Services</h1><p>Detailing service.</p></body></html>", { status: 200, headers: { "content-type": "text/html" } });
      }
      return new Response("<html><head><title>Home</title></head><body><p>Welcome</p></body></html>", { status: 200, headers: { "content-type": "text/html" } });
    }));

    const auditRes = await auditRoutes(makeReq("/websites/w-1/audits/run", "POST"), "/websites/w-1/audits/run", db);
    expect(auditRes.payload.run.totalUrls).toBe(2);
    const checkToResolve = auditRes.payload.run.checks.find((c) => c.status === "open" && c.severity !== "info");
    expect(checkToResolve).toBeDefined();
    const scoreBefore = db.tables.Website[0].seoScore;

    const patchRes = await auditRoutes(
      makeReq(`/technical-checks/${checkToResolve.id}/resolution`, "PATCH", { resolved: true }),
      `/technical-checks/${checkToResolve.id}/resolution`,
      db,
    );
    expect(patchRes.payload.summary.score).toBeGreaterThanOrEqual(scoreBefore);
    expect(db.tables.Website[0].seoScore).toBe(patchRes.payload.summary.score);
    vi.unstubAllGlobals();
  });

  it("paginates >1000 keyword rankings and hides mock-only 100% Share of Voice", async () => {
    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };
    const rankings = [];
    for (let i = 0; i < 650; i += 1) {
      const recordedAt = new Date(Date.UTC(2025, 0, 1 + i)).toISOString();
      rankings.push({ id: `r1-${i}`, keywordId: "k-1", rankPosition: i === 649 ? 2 : 15, recordedAt, source: "mock" });
      rankings.push({ id: `r2-${i}`, keywordId: "k-2", rankPosition: 10, recordedAt, source: "mock" });
    }
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test", seoScore: 80 }],
      Keyword: [
        { id: "k-1", websiteId: "w-1", keyword: "car wash" },
        { id: "k-2", websiteId: "w-1", keyword: "detailing" },
        { id: "k-3", websiteId: "w-1", keyword: "unmeasured term" },
      ],
      KeywordRanking: rankings,
      Competitor: [],
    });

    const res = await dashboardRoutes(makeReq("/websites/w-1/seo-dashboard"), "/websites/w-1/seo-dashboard", db);
    expect(res.payload.kpis.rankingMovement.unchanged).toBe(1);
    expect(res.payload.shareOfVoice).toEqual([]);
    expect(res.payload.kpis.rankingMovement.top10).toBe(2);
  });

  it("imports real GSC metrics, backlinks, and rankings while marking manual competitors unverified across 8 agency projects", async () => {
    const projects = [
      { id: "c1", wid: "w1", domain: "sydneyleads.com.au", owner: "mgr-fareha", name: "Sydney Leads" },
      { id: "c2", wid: "w2", domain: "rrcw.com.au", owner: "mgr-fareha", name: "RR Car Wash" },
      { id: "c3", wid: "w3", domain: "cgcsydney.com.au", owner: "mgr-fareha", name: "CGC Sydney" },
      { id: "c4", wid: "w4", domain: "absolutelyabilities.com.au", owner: "mgr-fareha", name: "Absolutely Abilities" },
      { id: "c5", wid: "w5", domain: "ramsgatecakery.com.au", owner: "mgr-ali", name: "Ramsgate Cakery" },
      { id: "c6", wid: "w6", domain: "sellmyunwantedcarbrisbane.com.au", owner: "mgr-fareha", name: "Sell My Unwanted Car Brisbane" },
      { id: "c7", wid: "w7", domain: "abodyshotcrete.com.au", owner: "mgr-ali", name: "Abody Shotcrete" },
      { id: "c8", wid: "w8", domain: "squareloans.com.au", owner: "mgr-ali", name: "Square Loans" },
    ];
    const db = fakeDb({
      Client: projects.map((p) => ({ id: p.id, agencyId: "agency-a", companyName: p.name, status: "active" })),
      Website: projects.map((p) => ({ id: p.wid, clientId: p.id, domain: p.domain, seoScore: 89, isMock: true })),
      CrawlRun: [
        ...projects.map((p) => ({ id: `run-${p.wid}`, websiteId: p.wid, clientId: p.id, status: "completed", completedAt: "2026-12-08T00:00:00Z" })),
        { id: "run-w2-old", websiteId: "w2", clientId: "c2", status: "completed", completedAt: "2026-12-01T00:00:00Z" },
      ],
      CrawledUrl: projects.map((p) => ({ id: `u-${p.wid}`, crawlRunId: `run-${p.wid}`, websiteId: p.wid, url: `https://${p.domain}/`, title: `${p.name} Services`, h1: p.name, isIndexable: true, wordCount: 420 })),
      TechnicalCheck: [
        ...projects.map((p, idx) => ({ id: `chk-${p.wid}`, crawlRunId: `run-${p.wid}`, crawledUrlId: `u-${p.wid}`, status: idx === 0 ? "resolved" : "open", severity: "medium", checkType: "meta_description", description: "Missing meta" })),
        { id: "chk-w2-old-1", crawlRunId: "run-w2-old", crawledUrlId: "u-w2", status: "open", severity: "medium", checkType: "missing_h1", description: "Old check 1" },
        { id: "chk-w2-old-2", crawlRunId: "run-w2-old", crawledUrlId: "u-w2", status: "open", severity: "medium", checkType: "thin_content", description: "Old check 2" },
      ],
      Task: projects.map((p) => ({ id: `t-${p.wid}`, clientId: p.id, websiteId: p.wid, assignedTo: p.owner, title: `Optimize ${p.domain}`, status: "in_progress", priority: "high", createdAt: "2026-12-08T01:00:00Z" })),
      Keyword: [],
      KeywordRanking: [],
      PageMetric: [],
      Backlink: [],
      Competitor: [],
    });

    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };

    // Verify manual competitor creates ZERO fake mock backlinks and displays manual-only status
    const compRes = await websiteRoutes(makeReq("/websites/w1/competitors", "POST", { domain: "rival-leads.com.au" }), "/websites/w1/competitors", db);
    expect(compRes.status).toBe(201);
    expect(compRes.payload.competitor.backlinks).toEqual([]);

    // Import GSC metrics + Backlinks + Keywords + Rankings onto w1
    const metRes = await websiteRoutes(makeReq("/websites/w1/metrics/import", "POST", { csv: "Date,URL,Clicks,Impressions,CTR,Position,Sessions\n2026-12-08,/,210,4500,4.6%,5.4,320" }), "/websites/w1/metrics/import", db);
    expect(metRes.payload.imported).toBe(1);
    const blRes = await websiteRoutes(makeReq("/websites/w1/backlinks/import", "POST", { csv: "sourceUrl,targetUrl,DA,anchorText\nhttps://aussiedir.test/seo,https://sydneyleads.com.au/,58,Sydney Leads" }), "/websites/w1/backlinks/import", db);
    expect(blRes.payload.imported).toBe(1);
    const rankRes = await keywordRoutes(makeReq("/websites/w1/keywords/import-rankings", "POST", { csv: "keyword,position,date\nsydney leads services,4,2026-12-08" }), "/websites/w1/keywords/import-rankings", db);
    expect(rankRes.payload.summary).toMatchObject({ total: 1, measured: 1, top10: 1 });
    expect(rankRes.payload.keywords[0].pageMatch).toMatchObject({ status: "optimized" });

    const dash = await dashboardRoutes(makeReq("/websites/w1/seo-dashboard"), "/websites/w1/seo-dashboard", db);
    expect(dash.payload.freshness.mode).toBe("live");
    expect(dash.payload.kpis).toMatchObject({ organicTraffic: 320, clicks: 210, impressions: 4500, backlinks: 1 });
    expect(dash.payload.competitors[0]).toMatchObject({ domain: "rival-leads.com.au", isManualOnly: true, keywordCount: 0 });
    expect(dash.payload.shareOfVoice).toEqual([]);

    // Executive isolation: Fareha sees her assigned tasks/clients cleanly across 8 projects
    currentUser = { id: "mgr-fareha", role: "manager", agencyId: "agency-a", assignedClientIds: ["c1", "c2", "c3", "c4", "c6"] };
    const farehaTasks = await taskRoutes(makeReq("/tasks"), "/tasks", db);
    expect(farehaTasks.payload.tasks).toHaveLength(5);

    // Reports clearly separate audit checks (1 resolved) from tasks (0 done, 1 in progress) and unmeasured keywords
    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };
    await keywordRoutes(makeReq("/websites/w2/keywords/import", "POST", { csv: "hand car wash parramatta" }), "/websites/w2/keywords/import", db);
    const rep = await reportRoutes(makeReq("/reports", "POST", { clientId: "c2", periodStart: "2026-12-01", periodEnd: "2026-12-09" }), "/reports", db);
    expect(rep.payload.report.reportData.technicalHealth).toMatchObject({ averageScore: 89, openIssues: 1, resolvedIssues: 0 });
    expect(rep.payload.report.reportData.tasks).toMatchObject({ completed: 0, inProgress: 1 });
    expect(rep.payload.report.summary).toContain("awaiting ranking measurements");
    expect(rep.payload.report.summary).toContain("1 in progress");
  });

  it("accepts headerless ranking CSV imports and prefers measured rankings over same-day mock rows", async () => {
    currentUser = { id: "admin-1", role: "admin", agencyId: "agency-a", assignedClientIds: [] };
    const today = new Date().toISOString().slice(0, 10);
    const db = fakeDb({
      Client: [{ id: "c-a", agencyId: "agency-a", companyName: "Alpha Co" }],
      Website: [{ id: "w-1", clientId: "c-a", domain: "alpha.test" }],
      Keyword: [{ id: "k-1", websiteId: "w-1", keyword: "hand car wash" }],
      KeywordRanking: [
        { id: "r-mock-1", keywordId: "k-1", rankPosition: 45, recordedAt: `${today}T23:59:59Z`, source: "mock" },
      ],
      CrawlRun: [],
    });

    const res = await keywordRoutes(
      makeReq("/websites/w-1/keywords/import-rankings", "POST", { csv: `hand car wash,3,${today}\nwheel detailing,7` }),
      "/websites/w-1/keywords/import-rankings",
      db,
    );
    expect(res.status).toBe(201);
    expect(res.payload.summary).toMatchObject({ total: 2, measured: 2, top3: 1, top10: 2 });
    const kw1 = res.payload.keywords.find((k) => k.keyword === "hand car wash");
    expect(kw1.movement.latest).toBe(3);
  });
});
