const taskStatuses = { todo: "To do", in_progress: "In progress", blocked: "Blocked", done: "Done", cancelled: "Cancelled" };

export function taskStatusLabel(status) {
  return taskStatuses[status] ?? status;
}

export function searchEngineLabels(engines) {
  const names = { google: "Google", bing: "Bing" };
  return engines?.map((engine) => names[engine.toLowerCase()] ?? engine).join(", ") || "Google";
}

export function performanceDataLabel(freshness) {
  if (freshness?.mode === "mock") return "Demo data";
  return freshness?.mode === "live" && freshness.lastUpdatedAt ? "Live data" : "Awaiting connected data";
}
