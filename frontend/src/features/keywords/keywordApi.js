import { apiFetchText, apiRequest } from "../../lib/apiClient.ts";

/** @param {Record<string, any>} [filters] */
function buildQuery(filters = {}) {
  const params = new URLSearchParams();
  Object.entries(filters).forEach(([key, value]) => {
    if (key !== "movement" && value) params.set(key, String(value));
  });
  return params.toString();
}

/** @param {{ websiteId: string, filters?: Record<string, any> }} p */
export function fetchKeywordDashboard({ websiteId, filters }) {
  const query = buildQuery(filters);
  return apiRequest(`/websites/${websiteId}/keywords${query ? `?${query}` : ""}`);
}

/** @param {{ websiteId: string, input: any }} p */
export const createKeyword = ({ websiteId, input }) => apiRequest(`/websites/${websiteId}/keywords`, { method: "POST", body: JSON.stringify(input) });
/** @param {{ keywordId: string, input: any }} p */
export const updateKeyword = ({ keywordId, input }) => apiRequest(`/keywords/${keywordId}`, { method: "PATCH", body: JSON.stringify(input) });
/** @param {string} keywordId */
export const deleteKeyword = (keywordId) => apiRequest(`/keywords/${keywordId}`, { method: "DELETE" });
/** @param {{ websiteId: string, name: string }} p */
export const createKeywordGroup = ({ websiteId, name }) => apiRequest(`/websites/${websiteId}/keyword-groups`, { method: "POST", body: JSON.stringify({ name }) });
/** @param {{ websiteId: string, csv: string }} p */
export const importKeywords = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/keywords/import`, { method: "POST", body: JSON.stringify({ csv }) });
/** @param {{ websiteId: string, csv: string }} p */
export const importKeywordRankings = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/keywords/import-rankings`, { method: "POST", body: JSON.stringify({ csv }) });
/** @param {{ websiteId: string, days: number }} p */
export const generateRankings = ({ websiteId, days }) => apiRequest(`/websites/${websiteId}/keywords/generate-rankings`, { method: "POST", body: JSON.stringify({ days }) });
/** @param {{ seed: string, location?: string, websiteId?: string }} p */
export const researchKeywords = ({ seed, location, websiteId }) =>
  apiRequest("/keywords/research", {
    method: "POST",
    body: JSON.stringify({ seed, location, ...(websiteId ? { websiteId } : {}) }),
  });

/** @param {{ websiteId: string, filters?: Record<string, any> }} p */
export async function exportKeywords({ websiteId, filters }) {
  const query = buildQuery(filters);
  return apiFetchText(`/websites/${websiteId}/keywords/export${query ? `?${query}` : ""}`, "Export failed");
}
