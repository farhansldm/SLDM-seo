import { countryDefaultLocale, taskStatusLabel } from "../../shared/seoDisplay.js";

export { countryDefaultLocale, taskStatusLabel };

export function searchEngineLabels(engines) {
  const names = { google: "Google", bing: "Bing" };
  return engines?.map((engine) => names[engine.toLowerCase()] ?? engine).join(", ") || "Google";
}

export function performanceDataLabel(freshness) {
  if (freshness?.mode === "mock") return "Demo data";
  return freshness?.mode === "live" && freshness.lastUpdatedAt ? "Live data" : "Awaiting connected data";
}
