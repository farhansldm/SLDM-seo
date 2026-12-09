/** @type {Record<string, string>} */
export const taskStatuses = Object.freeze({
  todo: "To do",
  in_progress: "In progress",
  blocked: "Blocked",
  done: "Done",
  cancelled: "Cancelled",
});

/** @param {string | null | undefined} status */
export function taskStatusLabel(status) {
  return taskStatuses[String(status ?? "").toLowerCase()] ?? status ?? "";
}

const countryLocaleMap = new Map([
  ["australia", "en-AU"],
  ["au", "en-AU"],
  ["united kingdom", "en-GB"],
  ["uk", "en-GB"],
  ["great britain", "en-GB"],
  ["canada", "en-CA"],
  ["new zealand", "en-NZ"],
  ["india", "en-IN"],
  ["ireland", "en-IE"],
  ["singapore", "en-SG"],
  ["south africa", "en-ZA"],
  ["united states", "en-US"],
  ["usa", "en-US"],
  ["us", "en-US"],
]);

/**
 * @param {string | null | undefined} country
 * @param {string} fallback
 */
export function countryDefaultLocale(country, fallback = "en-US") {
  const key = String(country ?? "").trim().toLowerCase();
  return countryLocaleMap.get(key) ?? fallback;
}

/**
 * @param {any} website
 * @param {any[]} crawledUrls
 */
export function publicSiteBrand(website = null, crawledUrls = []) {
  const home = crawledUrls[0] ?? null;
  const ogSiteName = String(home?.signals?.siteName ?? "").trim();
  if (ogSiteName && !/[{}[\]]|testing|\btest\b/i.test(ogSiteName)) {
    return ogSiteName;
  }

  const title = String(home?.title ?? "").trim();
  const parts = title.split(/\s*[|\-–—]\s*/).map((part) => part.trim()).filter(Boolean);
  if (parts.length > 1) {
    const candidate = parts.at(-1);
    if (candidate && candidate.length <= 36 && !/[{}[\]]|testing/i.test(candidate)) {
      return candidate;
    }
  }

  const rawDomain = String(website?.domain ?? "").trim();
  if (!rawDomain) return "our team";
  try {
    const host = new URL(rawDomain.includes("://") ? rawDomain : `https://${rawDomain}`).hostname;
    return host.replace(/^www\./i, "");
  } catch {
    return rawDomain.replace(/^https?:\/\//i, "").replace(/^www\./i, "").split("/")[0] || "our team";
  }
}

/**
 * @param {number | null | undefined} score
 * @param {any} website
 */
export function displaySeoScore(score, website) {
  if (score == null) return "No audit";
  if (score === 0 && website && website.seoScore == null && !website.lastAuditAt) return "No audit";
  return score;
}

/**
 * @param {string} summary
 * @param {any} technicalHealth
 */
export function displayReportSummary(summary, technicalHealth) {
  if (technicalHealth?.averageScore != null || typeof summary !== "string") return summary;
  return summary.replace(/\bhas an SEO health score of not audited yet\./i, "has not been audited yet.");
}
