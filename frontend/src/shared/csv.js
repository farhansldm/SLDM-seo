const fieldAliases = new Map([
  ["keyword", "keyword"],
  ["keywords", "keyword"],
  ["term", "keyword"],
  ["query", "keyword"],
  ["searchvolume", "searchVolume"],
  ["volume", "searchVolume"],
  ["difficulty", "difficulty"],
  ["kd", "difficulty"],
  ["cpc", "cpc"],
  ["intent", "intent"],
  ["device", "device"],
  ["location", "location"],
  ["country", "location"],
  ["language", "language"],
  ["targetpage", "targetPage"],
  ["url", "targetPage"],
  ["status", "status"],
  ["source", "source"],
]);

/** @param {unknown} name */
const normalizeHeader = (name) => String(name ?? "").toLowerCase().replace(/[^a-z0-9]/g, "");

/** @param {unknown} input @returns {string[][]} */
export function parseCsvMatrix(input) {
  const text = String(input ?? "").replace(/^\uFEFF/, "").trim();
  if (!text) return [];
  const firstLine = text.split(/\r?\n/, 1)[0] ?? "";
  const delimiter = firstLine.includes("\t") && !firstLine.includes(",") ? "\t" : ",";
  /** @type {string[][]} */
  const rows = [];
  /** @type {string[]} */
  let row = [];
  let value = "";
  let quoted = false;

  const pushCell = () => {
    row.push(value.trim());
    value = "";
  };
  const pushRow = () => {
    pushCell();
    if (row.some(Boolean)) rows.push(row);
    row = [];
  };

  for (let i = 0; i < text.length; i += 1) {
    const char = text[i];
    if (char === '"' && (quoted || !value.trim())) {
      if (quoted && text[i + 1] === '"') {
        value += '"';
        i += 1;
      } else {
        quoted = !quoted;
      }
    } else if (!quoted && char === delimiter) {
      pushCell();
    } else if (!quoted && (char === "\r" || char === "\n")) {
      if (char === "\r" && text[i + 1] === "\n") i += 1;
      pushRow();
    } else {
      value += char;
    }
  }

  if (quoted) throw new Error("CSV contains an unclosed quoted field");
  pushRow();
  return rows;
}

/**
 * @param {unknown} input
 * @param {Map<string, string>} aliases
 * @returns {{ hasHeader: boolean, rows: Record<string, string>[], rawRows: string[][] }}
 */
function mapCsvByAliases(input, aliases) {
  const rows = parseCsvMatrix(input);
  if (!rows.length) return { hasHeader: false, rows: [], rawRows: [] };
  const mappedHeaders = rows[0].map((col) => aliases.get(normalizeHeader(col)) ?? null);
  const hasHeader = mappedHeaders.some(Boolean);
  if (!hasHeader) return { hasHeader: false, rows: [], rawRows: rows };
  const records = rows.slice(1).map((cells) =>
    Object.fromEntries(mappedHeaders.flatMap((field, i) => (field && cells[i] != null && cells[i] !== "" ? [[field, cells[i]]] : []))),
  );
  return { hasHeader: true, rows: records, rawRows: rows };
}

/** @param {unknown} val @returns {number | null} */
function cleanMetricNum(val) {
  if (val == null || val === "") return null;
  const s = String(val).trim().replaceAll(",", "").replace(/%$/, "");
  const n = Number(s);
  return Number.isFinite(n) ? n : null;
}

/** @param {unknown} input */
export function parseKeywordCsv(input) {
  const { hasHeader, rows, rawRows } = mapCsvByAliases(input, fieldAliases);
  if (!rawRows.length) return [];
  if (!hasHeader || !rows.some((r) => r.keyword)) {
    const headerCheck = parseCsvMatrix(input)[0]?.map((n) => fieldAliases.get(normalizeHeader(n)));
    if (headerCheck?.includes("keyword")) return rows.filter((item) => item.keyword);
    return rawRows.map(([keyword]) => ({ keyword })).filter((item) => item.keyword);
  }
  return rows.filter((item) => item.keyword);
}

const metricAliases = new Map([
  ["date", "date"],
  ["recordedat", "date"],
  ["day", "date"],
  ["url", "url"],
  ["page", "url"],
  ["toppages", "url"],
  ["landingpage", "url"],
  ["pagepath", "url"],
  ["clicks", "clicks"],
  ["impressions", "impressions"],
  ["ctr", "ctr"],
  ["position", "avgPosition"],
  ["avgposition", "avgPosition"],
  ["averageposition", "avgPosition"],
  ["organicsessions", "organicSessions"],
  ["sessions", "organicSessions"],
  ["organictraffic", "organicSessions"],
  ["traffic", "organicSessions"],
  ["users", "organicSessions"],
  ["conversions", "conversions"],
  ["source", "source"],
]);

/** @param {unknown} input */
export function parseMetricsCsv(input) {
  const { rows } = mapCsvByAliases(input, metricAliases);
  const today = new Date().toISOString().slice(0, 10);
  return rows
    .filter((r) => r.clicks != null || r.impressions != null || r.organicSessions != null || r.avgPosition != null)
    .map((r) => {
      let ctr = cleanMetricNum(r.ctr);
      if (ctr != null && String(r.ctr).includes("%")) ctr = Math.round((ctr / 100) * 10000) / 10000;
      else if (ctr != null && ctr > 1) ctr = Math.round((ctr / 100) * 10000) / 10000;
      return {
        date: String(r.date || today).slice(0, 10),
        url: String(r.url || "/").trim(),
        clicks: cleanMetricNum(r.clicks),
        impressions: cleanMetricNum(r.impressions),
        ctr,
        avgPosition: cleanMetricNum(r.avgPosition),
        organicSessions: cleanMetricNum(r.organicSessions),
        conversions: cleanMetricNum(r.conversions),
        source: String(r.source || "csv_import").trim() || "csv_import",
      };
    });
}

const rankingAliases = new Map([
  ["keyword", "keyword"],
  ["query", "keyword"],
  ["term", "keyword"],
  ["topqueries", "keyword"],
  ["position", "rankPosition"],
  ["rank", "rankPosition"],
  ["rankposition", "rankPosition"],
  ["date", "recordedAt"],
  ["recordedat", "recordedAt"],
  ["device", "device"],
  ["location", "location"],
  ["country", "location"],
  ["source", "source"],
]);

/**
 * @param {unknown} value
 * @param {string} fallback
 * @returns {string}
 */
function normalizeCsvDate(value, fallback) {
  const raw = String(value ?? "").trim();
  if (/^\d{4}-\d{2}-\d{2}/.test(raw)) return raw.slice(0, 10);
  if (raw.includes("/") || raw.includes("-")) {
    const ms = Date.parse(raw);
    if (Number.isFinite(ms)) return new Date(ms).toISOString().slice(0, 10);
  }
  return fallback;
}

/** @param {unknown} input */
export function parseRankingsCsv(input) {
  const { hasHeader, rows, rawRows } = mapCsvByAliases(input, rankingAliases);
  if (!rawRows.length) return [];
  /** @type {Record<string, any>[]} */
  const sourceRows = hasHeader
    ? rows
    : rawRows.map(([keyword, rankPosition, recordedAt, device, location]) => ({
        keyword,
        rankPosition,
        recordedAt,
        device,
        location,
      }));
  const today = new Date().toISOString().slice(0, 10);
  return sourceRows
    .filter((r) => Boolean(r.keyword) && cleanMetricNum(r.rankPosition) != null)
    .map((r) => ({
      keyword: String(r.keyword).trim(),
      rankPosition: Math.max(1, Math.round(cleanMetricNum(r.rankPosition) ?? 1)),
      recordedAt: normalizeCsvDate(r.recordedAt, today),
      device: String(r.device || "desktop").trim().toLowerCase() || "desktop",
      location: r.location ? String(r.location).trim() : null,
      source: String(r.source || "csv_import").trim() || "csv_import",
    }));
}

const backlinkAliases = new Map([
  ["sourceurl", "sourceUrl"],
  ["referringpage", "sourceUrl"],
  ["referringurl", "sourceUrl"],
  ["externalurl", "sourceUrl"],
  ["url", "sourceUrl"],
  ["source", "sourceUrl"],
  ["targeturl", "targetUrl"],
  ["target", "targetUrl"],
  ["domainauthority", "domainAuthority"],
  ["da", "domainAuthority"],
  ["dr", "domainAuthority"],
  ["domainrating", "domainAuthority"],
  ["authority", "domainAuthority"],
  ["anchortext", "anchorText"],
  ["anchor", "anchorText"],
  ["isdofollow", "isDofollow"],
  ["dofollow", "isDofollow"],
  ["rel", "isDofollow"],
  ["type", "isDofollow"],
  ["discoveredat", "discoveredAt"],
  ["date", "discoveredAt"],
  ["firstseen", "discoveredAt"],
]);

/** @param {unknown} input */
export function parseBacklinksCsv(input) {
  const { hasHeader, rows, rawRows } = mapCsvByAliases(input, backlinkAliases);
  if (!rawRows.length) return [];
  /** @type {Record<string, any>[]} */
  const sourceRows = hasHeader ? rows : rawRows.map(([sourceUrl, targetUrl, domainAuthority, anchorText]) => ({
    sourceUrl,
    targetUrl,
    domainAuthority,
    anchorText,
  }));
  const today = new Date().toISOString().slice(0, 10);
  return sourceRows
    .filter((r) => r.sourceUrl && /^https?:\/\//i.test(String(r.sourceUrl).trim()))
    .map((r) => {
      const da = cleanMetricNum(r.domainAuthority);
      const relStr = String(r.isDofollow ?? "true").trim().toLowerCase();
      const isDofollow = !(relStr === "false" || relStr.includes("nofollow") || relStr.includes("ugc") || relStr.includes("sponsored"));
      return {
        sourceUrl: String(r.sourceUrl).trim(),
        targetUrl: r.targetUrl ? String(r.targetUrl).trim() : "/",
        domainAuthority: da != null ? Math.max(0, Math.min(100, Math.round(da))) : null,
        anchorText: r.anchorText ? String(r.anchorText).trim() : null,
        isDofollow,
        discoveredAt: String(r.discoveredAt || today).slice(0, 10),
        source: "csv_import",
      };
    });
}

const compKeywordAliases = new Map([
  ["keyword", "keyword"],
  ["query", "keyword"],
  ["term", "keyword"],
  ["position", "rankPosition"],
  ["rank", "rankPosition"],
  ["rankposition", "rankPosition"],
  ["searchvolume", "searchVolume"],
  ["volume", "searchVolume"],
  ["difficulty", "difficulty"],
  ["kd", "difficulty"],
  ["traffic", "trafficEstimate"],
  ["trafficestimate", "trafficEstimate"],
  ["url", "targetUrl"],
  ["targeturl", "targetUrl"],
  ["date", "recordedAt"],
]);

/** @param {unknown} input */
export function parseCompetitorKeywordsCsv(input) {
  const { rows } = mapCsvByAliases(input, compKeywordAliases);
  const today = new Date().toISOString().slice(0, 10);
  return rows
    .filter((r) => r.keyword && cleanMetricNum(r.rankPosition) != null)
    .map((r) => ({
      keyword: String(r.keyword).trim(),
      rankPosition: Math.max(1, Math.round(cleanMetricNum(r.rankPosition) ?? 1)),
      searchVolume: cleanMetricNum(r.searchVolume),
      difficulty: cleanMetricNum(r.difficulty),
      trafficEstimate: cleanMetricNum(r.trafficEstimate),
      targetUrl: r.targetUrl ? String(r.targetUrl).trim() : null,
      recordedAt: String(r.recordedAt || today).slice(0, 10),
      source: "csv_import",
    }));
}

/** @param {unknown} value @returns {string} */
export function safeCsvCell(value) {
  if (value === null || value === undefined) return "";
  let text = String(value);
  // Neutralize spreadsheet formula injection (=, +, -, @, tab, CR) unless plain signed number
  if (/^[=+\-@\t\r]/.test(text) && !/^-?\d+(?:\.\d+)?$/.test(text.trim())) {
    text = `'${text}`;
  }
  return /[",\r\n]/.test(text) ? `"${text.replaceAll('"', '""')}"` : text;
}

/**
 * @param {Record<string, any>[]} keywords
 * @param {string[]} columns
 * @returns {string}
 */
export function exportKeywordsCsv(keywords, columns) {
  const lines = [columns.join(",")];
  for (const keyword of keywords) {
    lines.push(columns.map((column) => safeCsvCell(keyword[column])).join(","));
  }
  return lines.join("\n");
}
