export function normalizeDomain(value) {
  const text = String(value ?? "").trim().toLowerCase();
  if (!text) return "";
  try {
    return new URL(text.includes("://") ? text : `https://${text}`).hostname;
  } catch {
    return text.replace(/^https?:\/\//, "").split("/")[0];
  }
}
