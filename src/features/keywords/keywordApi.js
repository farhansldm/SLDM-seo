import { apiFetchText, apiRequest } from "../../lib/apiClient.js";

function buildQuery(filters = {}) {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (key !== "movement" && value) params.set(key, value);
  });
  return params.toString();
}

export function fetchKeywordDashboard({ websiteId, filters }) {
  const query = buildQuery(filters);
  return apiRequest(`/websites/${websiteId}/keywords${query ? `?${query}` : ""}`);
}

export const createKeyword = ({ websiteId, input }) => apiRequest(`/websites/${websiteId}/keywords`, { method: "POST", body: JSON.stringify(input) });
export const updateKeyword = ({ keywordId, input }) => apiRequest(`/keywords/${keywordId}`, { method: "PATCH", body: JSON.stringify(input) });
export const deleteKeyword = (keywordId) => apiRequest(`/keywords/${keywordId}`, { method: "DELETE" });
export const createKeywordGroup = ({ websiteId, name }) => apiRequest(`/websites/${websiteId}/keyword-groups`, { method: "POST", body: JSON.stringify({ name }) });
export const importKeywords = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/keywords/import`, { method: "POST", body: JSON.stringify({ csv }) });
export const importKeywordRankings = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/keywords/import-rankings`, { method: "POST", body: JSON.stringify({ csv }) });
export const generateRankings = ({ websiteId, days }) => apiRequest(`/websites/${websiteId}/keywords/generate-rankings`, { method: "POST", body: JSON.stringify({ days }) });
export const researchKeywords = ({ seed, location, websiteId }) =>
  apiRequest("/keywords/research", {
    method: "POST",
    body: JSON.stringify({ seed, location, ...(websiteId ? { websiteId } : {}) }),
  });

export async function exportKeywords({ websiteId, filters }) {
  const query = buildQuery(filters);
  return apiFetchText(`/websites/${websiteId}/keywords/export${query ? `?${query}` : ""}`, "Export failed");
}
