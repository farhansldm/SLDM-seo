import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import { authenticate, requirePermission } from "./_shared/auth.ts";
import { assertWebsite } from "./_shared/data.ts";
import { exportKeywordsCsv, parseKeywordCsv } from "./_shared/csv.js";
import { body, HttpError, requiredString } from "./_shared/http.ts";
import { generateSmartKeywordIdeas } from "./_shared/seoIntelligenceEngine.js";

const read = [
  "keyword:manage_all",
  "keyword:manage_assigned",
  "keyword:view_assigned",
];
const manage = ["keyword:manage_all", "keyword:manage_assigned"];

const movement = (r: Record<string, unknown>[]) => {
  const a = r.map((x) => x.rankPosition as number).filter((x) => x != null);
  const latest = a.at(-1) ?? null,
    previous = a.at(-2) ?? null;
  return {
    latest,
    previous,
    delta: latest != null && a[0] != null ? a[0] - latest : null,
    status:
      latest == null || previous == null
        ? null
        : latest < previous
          ? "improved"
          : latest > previous
            ? "declined"
            : "unchanged",
    top3: latest != null && latest <= 3,
    top10: latest != null && latest <= 10,
    top100: latest != null && latest <= 100,
  };
};

const enrich = (k: Record<string, unknown>) => {
  const m = movement((k.rankings as Record<string, unknown>[]) ?? []);
  const businessValue: Record<string, number> = {
    transactional: 25,
    commercial: 20,
    informational: 12,
    navigational: 8,
  };
  const bonus = businessValue[String(k.intent ?? "")] ?? 10;
  const score = Math.round(
    Math.min(
      100,
      Number(k.searchVolume ?? 0) / 100 +
        (100 - Number(k.difficulty ?? 50)) * 0.35 +
        Math.max(0, 101 - (m.latest ?? 100)) * 0.25 +
        bonus,
    ),
  );
  return { ...k, movement: m, opportunityScore: score };
};

async function dashboard(db: SupabaseClient, websiteId: string, url: URL) {
  const [{ data: groups, error: gerr }, { data: keywords, error: kerr }] =
    await Promise.all([
      db.from("KeywordGroup").select("*").eq("websiteId", websiteId),
      db
        .from("Keyword")
        .select("*")
        .eq("websiteId", websiteId)
        .order("createdAt", { ascending: false }),
    ]);
  if (gerr) throw gerr;
  if (kerr) throw kerr;
  let list = keywords ?? [];
  for (const key of ["status", "intent", "groupId"]) {
    const v = url.searchParams.get(key);
    if (v) list = list.filter((x) => String(x[key]) === v);
  }
  const query = url.searchParams.get("q")?.trim().toLowerCase();
  const device = url.searchParams.get("device")?.trim().toLowerCase();
  const location = url.searchParams.get("location")?.trim().toLowerCase();
  if (query) list = list.filter((x) => String(x.keyword ?? "").toLowerCase().includes(query));
  if (device) list = list.filter((x) => String(x.device ?? "").toLowerCase() === device);
  if (location) list = list.filter((x) => String(x.location ?? "").toLowerCase() === location);
  const ids = list.map((x) => x.id);
  const rankings = new Map<string, Record<string, unknown>[]>();
  for (let batch = 0; batch < ids.length; batch += 50) {
    for (let offset = 0; ; offset += 500) {
      const { data, error } = await db.from("KeywordRanking").select("*")
        .in("keywordId", ids.slice(batch, batch + 50))
        .order("recordedAt").order("id").range(offset, offset + 499);
      if (error) throw error;
      for (const row of data ?? []) {
        const history = rankings.get(row.keywordId) ?? [];
        history.push(row);
        rankings.set(row.keywordId, history);
      }
      if ((data?.length ?? 0) < 500) break;
    }
  }
  const enriched = list.map((k) =>
    enrich({
      ...k,
      rankings: rankings.get(k.id) ?? [],
    }),
  );
  const ms = enriched.map((k) => k.movement);
  return {
    groups: groups ?? [],
    keywords: enriched,
    summary: {
      total: enriched.length,
      improved: ms.filter((x) => x.status === "improved").length,
      declined: ms.filter((x) => x.status === "declined").length,
      unchanged: ms.filter((x) => x.status === "unchanged").length,
      top3: ms.filter((x) => x.top3).length,
      top10: ms.filter((x) => x.top10).length,
      top100: ms.filter((x) => x.top100).length,
    },
  };
}

function keywordIdentity(input: Record<string, unknown>) {
  return [
    String(input.keyword ?? "").trim().toLowerCase(),
    String(input.location ?? "").trim().toLowerCase(),
    String(input.device ?? "desktop").trim().toLowerCase(),
  ].join("|");
}

async function assertUniqueKeyword(db: SupabaseClient, websiteId: string, input: Record<string, unknown>, excludeId = "") {
  const { data, error } = await db.from("Keyword").select("id, keyword, location, device").eq("websiteId", websiteId);
  if (error) throw error;
  const identity = keywordIdentity(input);
  if ((data ?? []).some((keyword) => keyword.id !== excludeId && keywordIdentity(keyword) === identity)) {
    throw new HttpError(409, "This keyword is already tracked for that location and device");
  }
}

function toFiniteNumber(val: unknown) {
  if (val === undefined || val === null || val === "") return null;
  const num = Number(val);
  return Number.isFinite(num) ? num : null;
}

function keywordRecord(input: Record<string, unknown>) {
  return {
    keyword: requiredString(input.keyword, "keyword", 1, 300),
    searchVolume: toFiniteNumber(input.searchVolume),
    difficulty: toFiniteNumber(input.difficulty),
    cpc: toFiniteNumber(input.cpc),
    intent: input.intent ?? null,
    device: input.device ?? "desktop",
    location: input.location ?? null,
    language: input.language ?? "en",
    targetPage: input.targetPage ?? null,
    status: input.status ?? "tracking",
    source: input.source ?? "manual",
    groupId: input.groupId ?? null,
  };
}

export async function keywordRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  if (!path.includes("keyword")) return null;
  const user = await authenticate(req, db);
  const url = new URL(req.url);
  if (req.method === "POST" && path === "/keywords/research") {
    requirePermission(user, ...read);
    const input = await body(req);
    const seed = requiredString(input.seed, "seed");
    const location = String(input.location ?? "").trim();

    let website: Record<string, unknown> | null = null;
    let crawlRun: Record<string, unknown> | null = null;
    let existingKeywords: Record<string, unknown>[] = [];

    if (typeof input.websiteId === "string" && input.websiteId.trim()) {
      website = await assertWebsite(db, user, input.websiteId.trim());
      const [kwRes, runRes] = await Promise.all([
        db.from("Keyword").select("id,keyword").eq("websiteId", website.id),
        db
          .from("CrawlRun")
          .select("*")
          .eq("websiteId", website.id)
          .eq("status", "completed")
          .order("completedAt", { ascending: false })
          .limit(1),
      ]);
      if (kwRes.error) throw kwRes.error;
      if (runRes.error) throw runRes.error;
      existingKeywords = kwRes.data ?? [];
      const latestRun = runRes.data?.[0];
      if (latestRun) {
        const { data: urls, error: urlErr } = await db
          .from("CrawledUrl")
          .select("*")
          .eq("crawlRunId", latestRun.id)
          .limit(40);
        if (urlErr) throw urlErr;
        crawlRun = { ...latestRun, crawledUrls: urls ?? [] };
      }
    }

    return {
      status: 200,
      payload: generateSmartKeywordIdeas({
        seed,
        location,
        website,
        crawlRun,
        existingKeywords,
      }),
    };
  }
  const item = path.match(/^\/keywords\/([^/]+)$/);
  if (item) {
    requirePermission(user, ...manage);
    const { data: existing, error: findError } = await db
      .from("Keyword")
      .select("*")
      .eq("id", item[1])
      .maybeSingle();
    if (findError) throw findError;
    if (!existing)
      throw new HttpError(404, "Keyword not found or access denied");
    await assertWebsite(db, user, existing.websiteId);
    if (req.method === "DELETE") {
      const { error } = await db.from("Keyword").delete().eq("id", existing.id);
      if (error) throw error;
      return { status: 200, payload: { deleted: true } };
    }
    if (req.method === "PATCH") {
      const input = await body(req);
      const record = keywordRecord({ ...existing, ...input });
      await assertUniqueKeyword(db, existing.websiteId, record, existing.id);
      const { data, error } = await db
        .from("Keyword")
        .update(record)
        .eq("id", existing.id)
        .select("*")
        .single();
      if (error) throw error;
      const { data: rankings } = await db
        .from("KeywordRanking")
        .select("*")
        .eq("keywordId", existing.id)
        .order("recordedAt");
      return {
        status: 200,
        payload: enrich({ ...data, rankings: rankings ?? [] }),
      };
    }
  }
  const group = path.match(/^\/websites\/([^/]+)\/keyword-groups$/);
  if (group && req.method === "POST") {
    requirePermission(user, ...manage);
    await assertWebsite(db, user, group[1]);
    const input = await body(req),
      record = {
        id: crypto.randomUUID(),
        websiteId: group[1],
        name: requiredString(input.name, "name", 1, 160),
      };
    const { data, error } = await db
      .from("KeywordGroup")
      .insert(record)
      .select("*")
      .single();
    if (error) throw error;
    return { status: 201, payload: data };
  }
  const m = path.match(
    /^\/websites\/([^/]+)\/keywords(?:\/(import|export|generate-rankings))?$/,
  );
  if (!m) return null;
  const wid = m[1],
    action = m[2];
  const website = await assertWebsite(db, user, wid);
  if (req.method === "GET" && !action) {
    requirePermission(user, ...read);
    return {
      status: 200,
      payload: { website, ...(await dashboard(db, wid, url)) },
    };
  }
  if (req.method === "POST" && !action) {
    requirePermission(user, ...manage);
    const record = {
      id: crypto.randomUUID(),
      websiteId: wid,
      ...keywordRecord(await body(req)),
    };
    await assertUniqueKeyword(db, wid, record);
    const { data, error } = await db
      .from("Keyword")
      .insert(record)
      .select("*")
      .single();
    if (error) throw error;
    return { status: 201, payload: enrich({ ...data, rankings: [] }) };
  }
  if (req.method === "POST" && action === "import") {
    requirePermission(user, ...manage);
    const input = await body(req);
    const { data: current, error: currentError } = await db
      .from("Keyword")
      .select("id, keyword, location, device")
      .eq("websiteId", wid);
    if (currentError) throw currentError;
    const seen = new Set((current ?? []).map((keyword) => keywordIdentity(keyword)));
    let skipped = 0;
    let parsed: Record<string, unknown>[];
    try {
      if (typeof input.csv === "string") {
        parsed = parseKeywordCsv(input.csv);
      } else if (Array.isArray(input.keywords)) {
        parsed = input.keywords.filter((row): row is Record<string, unknown> => Boolean(row && typeof row === "object"));
      } else {
        parsed = [];
      }
    } catch (error) {
      throw new HttpError(422, (error as Error).message);
    }
    if (!parsed.some((row) => String(row.keyword ?? "").trim())) {
      throw new HttpError(422, "Paste at least one keyword to import");
    }
    const records = parsed.flatMap((row) => {
      if (!String(row.keyword ?? "").trim()) return [];
      const record = { id: crypto.randomUUID(), websiteId: wid, ...keywordRecord(row) };
      const identity = keywordIdentity(record);
      if (seen.has(identity)) {
        skipped += 1;
        return [];
      }
      seen.add(identity);
      return [record];
    });
    if (records.length) {
      const { error } = await db.from("Keyword").insert(records);
      if (error) throw error;
    }
    return {
      status: 201,
      payload: {
        imported: records.length,
        skipped,
        keywords: records.map((x) => enrich({ ...x, rankings: [] })),
      },
    };
  }
  if (req.method === "POST" && action === "generate-rankings") {
    requirePermission(user, ...manage);
    const input = await body(req),
      days = Number(input.days) === 90 ? 90 : 30;
    const { data: keywords, error: keywordError } = await db.from("Keyword").select("id, keyword").eq("websiteId", wid);
    if (keywordError) throw keywordError;
    if (!keywords?.length) throw new HttpError(422, "Track at least one keyword before generating sample history");
    const ids = keywords.map((keyword) => keyword.id);
    const now = new Date();
    const rows = keywords.flatMap((k) => {
      const base = 15 + Math.abs([...String(k.keyword ?? "")].reduce((total, ch) => total + ch.charCodeAt(0), 0) % 70);
      return Array.from({ length: days }, (_, i) => {
        const date = new Date(now);
        date.setDate(now.getDate() - (days - i - 1));
        const trend = Math.round((days - i) / 8);
        const wave = Math.round(Math.sin(i / 4) * 4);
        return {
          id: crypto.randomUUID(),
          keywordId: k.id,
          rankPosition: Math.max(1, Math.min(100, base - trend + wave)),
          recordedAt: date.toISOString(),
          source: "mock",
        };
      });
    });
    // Replace only previous sample rows. Measured rankings are never deleted by this action.
    for (let offset = 0; offset < ids.length; offset += 50) {
      const { error } = await db.from("KeywordRanking").delete()
        .in("keywordId", ids.slice(offset, offset + 50)).eq("source", "mock");
      if (error) throw error;
    }
    for (let offset = 0; offset < rows.length; offset += 500) {
      const { error } = await db.from("KeywordRanking").insert(rows.slice(offset, offset + 500));
      if (error) throw error;
    }
    return {
      status: 200,
      payload: { website, ...(await dashboard(db, wid, url)) },
    };
  }
  if (req.method === "GET" && action === "export") {
    requirePermission(user, ...read);
    const d = await dashboard(db, wid, url);
    const cols = [
      "keyword",
      "searchVolume",
      "difficulty",
      "cpc",
      "intent",
      "device",
      "location",
      "language",
      "source",
      "groupId",
    ];
    return { status: 200, payload: exportKeywordsCsv(d.keywords, cols), contentType: "text/csv; charset=utf-8" };
  }
  return null;
}
