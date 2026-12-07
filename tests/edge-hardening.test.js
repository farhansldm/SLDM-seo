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

import { dashboardRoutes } from "../supabase/functions/api/dashboard.ts";
import { keywordRoutes } from "../supabase/functions/api/keywords.ts";
import { taskRoutes } from "../supabase/functions/api/operations.ts";
import { reportRoutes } from "../supabase/functions/api/reports-ai.ts";

function fakeDb(initial) {
  const tables = structuredClone(initial);
  return {
    tables,
    from(table) {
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
    expect(adminRes.payload.reports.map((r) => r.id)).toEqual(["r-a1", "r-a2"]);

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
});
