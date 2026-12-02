import { API_BASE_URL, apiRequest, getAuthHeaders } from "../../lib/apiClient.js";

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
export const generateRankings = ({ websiteId, days }) => apiRequest(`/websites/${websiteId}/keywords/generate-rankings`, { method: "POST", body: JSON.stringify({ days }) });
export const researchKeywords = ({ seed, location }) => apiRequest("/keywords/research", { method: "POST", body: JSON.stringify({ seed, location }) });

export async function exportKeywords({ websiteId, filters }) {
  const query = buildQuery(filters);
  const response = await fetch(`${API_BASE_URL}/websites/${websiteId}/keywords/export${query ? `?${query}` : ""}`, { headers: await getAuthHeaders() });
  if (!response.ok) {
    const payload = await response.json().catch(() => ({}));
    throw new Error(payload.error ?? "Export failed");
  }
  return response.text();
}
