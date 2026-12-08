import type { SupabaseClient } from "npm:@supabase/supabase-js@2";
import {
  authenticate,
  requirePermission,
  type AppUser,
} from "./_shared/auth.ts";
import { activity, assertClient, assertWebsite, tabs } from "./_shared/data.ts";
import { parseBacklinksCsv, parseCompetitorKeywordsCsv, parseMetricsCsv } from "./_shared/csv.js";
import { body, HttpError, requiredString } from "./_shared/http.ts";

const readPermissions = [
  "website:manage_all",
  "website:manage_assigned",
  "website:view_assigned",
  "website:view_own_safe",
];
const managePermissions = ["website:manage_all", "website:manage_assigned"];

function normalizeDomain(value: string) {
  const text = value.trim().toLowerCase();
  try {
    return new URL(text.includes("://") ? text : `https://${text}`).hostname;
  } catch {
    return text.replace(/^https?:\/\//, "").split("/")[0];
  }
}

async function assertUniqueDomain(
  db: SupabaseClient,
  clientId: string,
  domain: string,
  excludeId?: string,
) {
  const { data, error } = await db.from("Website").select("id, domain").eq("clientId", clientId);
  if (error) throw error;
  if ((data ?? []).some((website) => website.id !== excludeId && normalizeDomain(website.domain) === domain)) {
    throw new HttpError(409, "This client already has that domain");
  }
}

function websiteInput(input: Record<string, unknown>, partial = false) {
  const output: Record<string, unknown> = {};
  if (!partial || input.domain !== undefined)
    output.domain = normalizeDomain(requiredString(input.domain, "domain", 3, 255));
  if (!partial || input.status !== undefined)
    output.status = typeof input.status === "string" ? input.status : "active";
  for (const field of [
    "cms",
    "businessCategory",
    "preferredLocale",
    "primaryCountry",
  ])
    if (input[field] !== undefined) output[field] = input[field];
  if (input.seoScore !== undefined) {
    const score = input.seoScore === null ? null : Number(input.seoScore);
    if (
      score !== null &&
      (!Number.isInteger(score) || score < 0 || score > 100)
    )
      throw new HttpError(422, "SEO score must be between 0 and 100");
    output.seoScore = score;
  }
  if (!partial || input.targetLocations !== undefined)
    output.targetLocations = Array.isArray(input.targetLocations)
      ? input.targetLocations
      : [];
  if (!partial || input.targetSearchEngines !== undefined)
    output.targetSearchEngines = Array.isArray(input.targetSearchEngines)
      ? input.targetSearchEngines
      : ["google"];
  if (!partial || input.isMock !== undefined)
    output.isMock = input.isMock === undefined ? true : Boolean(input.isMock);
  return output;
}

async function hydrateWebsite(
  db: SupabaseClient,
  website: Record<string, unknown>,
) {
  const { data: client, error: clientError } = await db
    .from("Client")
    .select("*")
    .eq("id", website.clientId)
    .single();
  if (clientError) throw clientError;
  const { data: competitors, error } = await db
    .from("Competitor")
    .select("*")
    .eq("websiteId", website.id)
    .order("createdAt", { ascending: false });
  if (error) throw error;
  const competitorIds = (competitors ?? []).map((item) => item.id);
  const backlinksResult = competitorIds.length
    ? await db
        .from("CompetitorBacklink")
        .select("*")
        .in("competitorId", competitorIds)
    : { data: [], error: null };
  if (backlinksResult.error) throw backlinksResult.error;
  return {
    ...website,
    client,
    competitors: (competitors ?? []).map((competitor) => ({
      ...competitor,
      backlinks: (backlinksResult.data ?? []).filter(
        (item) => item.competitorId === competitor.id && item.source !== "mock",
      ),
    })),
    tabs: tabs(website.id as string),
  };
}

async function hydrateWebsiteList(
  db: SupabaseClient,
  websites: Array<Record<string, unknown>>,
) {
  if (!websites.length) return [];
  const clientIds = [...new Set(websites.map((website) => website.clientId as string))];
  const websiteIds = websites.map((website) => website.id as string);
  const [clientsResult, competitorsResult] = await Promise.all([
    db.from("Client").select("*").in("id", clientIds),
    db.from("Competitor").select("*").in("websiteId", websiteIds).order("createdAt", { ascending: false }),
  ]);
  if (clientsResult.error) throw clientsResult.error;
  if (competitorsResult.error) throw competitorsResult.error;
  const clients = new Map((clientsResult.data ?? []).map((client) => [client.id, client]));
  const competitors = competitorsResult.data ?? [];
  const competitorIds = competitors.map((competitor) => competitor.id);
  const backlinksResult = competitorIds.length
    ? await db.from("CompetitorBacklink").select("*").in("competitorId", competitorIds)
    : { data: [], error: null };
  if (backlinksResult.error) throw backlinksResult.error;
  return websites.map((website) => ({
    ...website,
    client: clients.get(website.clientId),
    competitors: competitors
      .filter((competitor) => competitor.websiteId === website.id)
      .map((competitor) => ({
        ...competitor,
        backlinks: (backlinksResult.data ?? []).filter((item) => item.competitorId === competitor.id && item.source !== "mock"),
      })),
    tabs: tabs(website.id as string),
  }));
}

async function competitorAccess(
  db: SupabaseClient,
  user: AppUser,
  competitorId: string,
) {
  const { data, error } = await db
    .from("Competitor")
    .select("*")
    .eq("id", competitorId)
    .maybeSingle();
  if (error) throw error;
  if (!data) throw new HttpError(404, "Website not found or access denied");
  await assertWebsite(db, user, data.websiteId);
  return data;
}

export async function websiteRoutes(
  req: Request,
  path: string,
  db: SupabaseClient,
) {
  const listMatch = path.match(/^\/clients\/([^/]+)\/websites$/);
  const websiteMatch = path.match(/^\/websites\/([^/]+)(?:\/(competitors|metrics\/import|backlinks\/import))?$/);
  const competitorMatch = path.match(/^\/competitors\/([^/]+)(?:\/(keywords\/import))?$/);
  if (!listMatch && !websiteMatch && !competitorMatch) return null;
  const user = await authenticate(req, db);
  if (listMatch) {
    const clientId = listMatch[1];
    await assertClient(db, user, clientId);
    if (req.method === "GET") {
      requirePermission(user, ...readPermissions);
      const { data, error } = await db
        .from("Website")
        .select("*")
        .eq("clientId", clientId)
        .order("createdAt", { ascending: false });
      if (error) throw error;
      return {
        status: 200,
        payload: { websites: await hydrateWebsiteList(db, data ?? []) },
      };
    }
    if (req.method === "POST") {
      requirePermission(user, ...managePermissions);
      const record = {
        id: crypto.randomUUID(),
        clientId,
        ...websiteInput(await body(req)),
      };
      await assertUniqueDomain(db, clientId, String(record.domain));
      const { data, error } = await db
        .from("Website")
        .insert(record)
        .select("*")
        .single();
      if (error) throw error;
      await activity(db, user.id, "website", data.id, "website.created", {
        domain: data.domain,
      });
      return {
        status: 201,
        payload: { website: await hydrateWebsite(db, data) },
      };
    }
  }

  if (websiteMatch) {
    requirePermission(user, ...managePermissions);
    const websiteId = websiteMatch[1];
    const website = await assertWebsite(db, user, websiteId);
    if (req.method === "PATCH" && !websiteMatch[2]) {
      const input = websiteInput(await body(req), true);
      if (input.domain !== undefined) await assertUniqueDomain(db, website.clientId as string, String(input.domain), websiteId);
      const { data, error } = await db
        .from("Website")
        .update(input)
        .eq("id", websiteId)
        .select("*")
        .single();
      if (error) throw error;
      await activity(
        db,
        user.id,
        "website",
        websiteId,
        "website.updated",
        input,
      );
      return {
        status: 200,
        payload: { website: await hydrateWebsite(db, data) },
      };
    }
    if (req.method === "DELETE" && !websiteMatch[2]) {
      const { error } = await db.from("Website").delete().eq("id", websiteId);
      if (error) throw error;
      await activity(db, user.id, "website", websiteId, "website.deleted");
      return { status: 200, payload: { deleted: true } };
    }
    if (req.method === "POST" && websiteMatch[2] === "competitors") {
      const input = await body(req);
      const domain = requiredString(input.domain, "domain", 3, 255);
      const record = {
        id: crypto.randomUUID(),
        agencyId: user.agencyId,
        clientId: website.clientId,
        websiteId,
        domain,
        name: input.name ?? null,
        notes: input.notes ?? null,
        priority: input.priority ?? "medium",
        source: input.source ?? "manual",
      };
      const { data, error } = await db
        .from("Competitor")
        .insert(record)
        .select("*")
        .single();
      if (error) throw error;
      await activity(db, user.id, "competitor", data.id, "competitor.created", {
        domain,
      });
      return {
        status: 201,
        payload: { competitor: { ...data, backlinks: [] } },
      };
    }
    if (req.method === "POST" && websiteMatch[2] === "metrics/import") {
      const input = await body(req);
      let rows: Record<string, unknown>[];
      try {
        rows = typeof input.csv === "string"
          ? parseMetricsCsv(input.csv)
          : Array.isArray(input.rows)
            ? input.rows
            : [];
      } catch (err) {
        throw new HttpError(422, (err as Error).message);
      }
      if (!rows.length) {
        throw new HttpError(422, "Provide GSC/GA4 CSV rows with at least one metric (clicks, impressions, sessions, or position)");
      }
      const records = rows.slice(0, 500).map((row) => ({
        id: crypto.randomUUID(),
        websiteId,
        url: String(row.url || "/").slice(0, 500),
        clicks: row.clicks ?? null,
        impressions: row.impressions ?? null,
        ctr: row.ctr ?? null,
        avgPosition: row.avgPosition ?? null,
        organicSessions: row.organicSessions ?? null,
        conversions: row.conversions ?? null,
        recordedAt: `${String(row.date || new Date().toISOString().slice(0, 10)).slice(0, 10)}T00:00:00Z`,
        source: String(row.source || "csv_import"),
      }));
      for (let i = 0; i < records.length; i += 200) {
        const { error } = await db.from("PageMetric").insert(records.slice(i, i + 200));
        if (error) throw error;
      }
      await db.from("Website").update({ isMock: false }).eq("id", websiteId);
      await activity(db, user.id, "website", websiteId, "metrics.imported", { count: records.length });
      return { status: 201, payload: { imported: records.length } };
    }
    if (req.method === "POST" && websiteMatch[2] === "backlinks/import") {
      const input = await body(req);
      let rows: Record<string, unknown>[];
      try {
        rows = typeof input.csv === "string"
          ? parseBacklinksCsv(input.csv)
          : Array.isArray(input.rows)
            ? input.rows
            : [];
      } catch (err) {
        throw new HttpError(422, (err as Error).message);
      }
      if (!rows.length) {
        throw new HttpError(422, "Provide backlink rows with valid http/https sourceUrl values");
      }
      const records = rows.slice(0, 500).map((row) => ({
        id: crypto.randomUUID(),
        websiteId,
        sourceUrl: String(row.sourceUrl).slice(0, 1000),
        targetUrl: String(row.targetUrl || `https://${website.domain}/`).slice(0, 1000),
        domainAuthority: row.domainAuthority ?? null,
        anchorText: row.anchorText ? String(row.anchorText).slice(0, 250) : null,
        isDofollow: row.isDofollow !== false,
        discoveredAt: `${String(row.discoveredAt || new Date().toISOString().slice(0, 10)).slice(0, 10)}T00:00:00Z`,
        source: "csv_import",
      }));
      for (let i = 0; i < records.length; i += 200) {
        const { error } = await db.from("Backlink").insert(records.slice(i, i + 200));
        if (error) throw error;
      }
      await db.from("Website").update({ isMock: false }).eq("id", websiteId);
      await activity(db, user.id, "website", websiteId, "backlinks.imported", { count: records.length });
      return { status: 201, payload: { imported: records.length } };
    }
  }

  if (competitorMatch) {
    requirePermission(user, ...managePermissions);
    const competitor = await competitorAccess(db, user, competitorMatch[1]);
    if (req.method === "POST" && competitorMatch[2] === "keywords/import") {
      const input = await body(req);
      let rows: Record<string, unknown>[];
      try {
        rows = typeof input.csv === "string"
          ? parseCompetitorKeywordsCsv(input.csv)
          : Array.isArray(input.rows)
            ? input.rows
            : [];
      } catch (err) {
        throw new HttpError(422, (err as Error).message);
      }
      if (!rows.length) {
        throw new HttpError(422, "Provide competitor keywords with keyword and rank position");
      }
      const records = rows.slice(0, 500).map((row) => ({
        id: crypto.randomUUID(),
        competitorId: competitor.id,
        keyword: String(row.keyword).slice(0, 300),
        rankPosition: Number(row.rankPosition),
        searchVolume: row.searchVolume ?? null,
        difficulty: row.difficulty ?? null,
        trafficEstimate: row.trafficEstimate ?? null,
        targetUrl: row.targetUrl ? String(row.targetUrl).slice(0, 500) : null,
        recordedAt: `${String(row.recordedAt || new Date().toISOString().slice(0, 10)).slice(0, 10)}T00:00:00Z`,
        source: "csv_import",
      }));
      for (let i = 0; i < records.length; i += 200) {
        const { error } = await db.from("CompetitorKeyword").insert(records.slice(i, i + 200));
        if (error) throw error;
      }
      return { status: 201, payload: { imported: records.length } };
    }
    if (req.method === "PATCH") {
      const input = await body(req);
      const allowed = Object.fromEntries(
        Object.entries(input).filter(([key]) =>
          ["domain", "name", "notes", "priority", "source"].includes(key),
        ),
      );
      if (allowed.domain !== undefined)
        allowed.domain = requiredString(allowed.domain, "domain", 3, 255);
      const { data, error } = await db
        .from("Competitor")
        .update(allowed)
        .eq("id", competitor.id)
        .select("*")
        .single();
      if (error) throw error;
      const { data: backlinks, error: backlinkError } = await db
        .from("CompetitorBacklink")
        .select("*")
        .eq("competitorId", competitor.id);
      if (backlinkError) throw backlinkError;
      return { status: 200, payload: { competitor: { ...data, backlinks } } };
    }
    if (req.method === "DELETE") {
      const { error } = await db
        .from("Competitor")
        .delete()
        .eq("id", competitor.id);
      if (error) throw error;
      return { status: 200, payload: { deleted: true } };
    }
  }
  return null;
}
