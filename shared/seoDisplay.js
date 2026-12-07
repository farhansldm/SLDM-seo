export function displaySeoScore(score, website) {
  if (score == null) return "No audit";
  if (score === 0 && website && website.seoScore == null && !website.lastAuditAt) return "No audit";
  return score;
}

export function displayReportSummary(summary, technicalHealth) {
  if (technicalHealth?.averageScore != null || typeof summary !== "string") return summary;
  return summary.replace(/\bhas an SEO health score of not audited yet\./i, "has not been audited yet.");
}
