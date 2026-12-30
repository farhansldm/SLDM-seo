import { apiRequest } from "../../lib/apiClient.ts";

export const fetchAiWorkflows = () => apiRequest("/ai/workflows");
/**
 * @param {string} [clientId]
 * @param {string} [websiteId]
 */
export const fetchAiHistory = (clientId = "", websiteId = "") => {
  const params = new URLSearchParams();
  if (clientId) params.set("clientId", clientId);
  if (websiteId) params.set("websiteId", websiteId);
  const qs = params.toString();
  return apiRequest(`/ai/history${qs ? `?${qs}` : ""}`);
};
/** @param {Record<string, any>} body */
export const generateAiResearch = (body) => apiRequest("/ai/generate", { method: "POST", body: JSON.stringify(body) });
/**
 * @param {string} id
 * @param {string} reviewStatus
 */
export const reviewAiResearch = (id, reviewStatus) => apiRequest(`/ai/history/${id}/review`, { method: "PATCH", body: JSON.stringify({ reviewStatus }) });
