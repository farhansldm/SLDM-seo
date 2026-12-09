import { apiRequest } from "../../lib/apiClient.ts";

export const fetchAiWorkflows = () => apiRequest("/ai/workflows");
/** @param {string} [clientId] */
export const fetchAiHistory = (clientId = "") => apiRequest(`/ai/history${clientId ? `?clientId=${encodeURIComponent(clientId)}` : ""}`);
/** @param {Record<string, any>} body */
export const generateAiResearch = (body) => apiRequest("/ai/generate", { method: "POST", body: JSON.stringify(body) });
/**
 * @param {string} id
 * @param {string} reviewStatus
 */
export const reviewAiResearch = (id, reviewStatus) => apiRequest(`/ai/history/${id}/review`, { method: "PATCH", body: JSON.stringify({ reviewStatus }) });
