import { apiRequest } from "../../lib/apiClient.js";

export const fetchSeoDashboard = ({ websiteId }) => apiRequest(`/websites/${websiteId}/seo-dashboard`);
export const fetchSeoSummary = (websiteId) => apiRequest(`/websites/${websiteId}/seo-dashboard/summary`);
export const importSeoMetrics = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/metrics/import`, { method: "POST", body: JSON.stringify({ csv }) });
export const importBacklinks = ({ websiteId, csv }) => apiRequest(`/websites/${websiteId}/backlinks/import`, { method: "POST", body: JSON.stringify({ csv }) });
export const importCompetitorKeywords = ({ competitorId, csv }) => apiRequest(`/competitors/${competitorId}/keywords/import`, { method: "POST", body: JSON.stringify({ csv }) });
