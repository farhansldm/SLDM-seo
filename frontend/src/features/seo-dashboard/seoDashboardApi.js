import { apiRequest } from "../../lib/apiClient.ts";

/** @param {{ websiteId: string }} p */
export const fetchSeoDashboard = ({ websiteId }) => apiRequest(`/websites/${websiteId}/seo-dashboard`);
/** @param {string} websiteId */
export const fetchSeoSummary = (websiteId) => apiRequest(`/websites/${websiteId}/seo-dashboard/summary`);
/** @param {{ websiteId: string, csv: string }} p */
export const importSeoMetrics = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/metrics/import`, { method: "POST", body: JSON.stringify({ csv }) });
/** @param {{ websiteId: string, csv: string }} p */
export const importBacklinks = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/backlinks/import`, { method: "POST", body: JSON.stringify({ csv }) });
/** @param {{ competitorId: string, csv: string }} p */
export const importCompetitorKeywords = ({ competitorId, csv }) => apiRequest(`/competitors/${competitorId}/keywords/import`, { method: "POST", body: JSON.stringify({ csv }) });
