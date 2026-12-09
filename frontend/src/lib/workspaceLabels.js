import { countryDefaultLocale, taskStatusLabel } from "../shared/seoDisplay.js";

export { countryDefaultLocale, taskStatusLabel };

/** @param {string[] | null | undefined} engines */
export function searchEngineLabels(engines) {
  /** @type {Record<string, string>} */
  const names = { google: "Google", bing: "Bing" };
  return engines?.map((engine) => names[engine.toLowerCase()] ?? engine).join(", ") || "Google";
}

/** @param {any} freshness */
export function performanceDataLabel(freshness) {
  if (freshness?.mode === "mock") return "Demo data";
  return freshness?.mode === "live" && freshness.lastUpdatedAt ? "Live data" : "Awaiting connected data";
}
