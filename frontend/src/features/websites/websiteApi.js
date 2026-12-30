import { apiRequest } from "../../lib/apiClient.ts";

/** @param {string} clientId */
export const fetchWebsites = (clientId) => apiRequest(`/clients/${clientId}/websites`);
/**
 * @param {string} clientId
 * @param {any} input
 */
export const createWebsite = (clientId, input) => apiRequest(`/clients/${clientId}/websites`, { method: "POST", body: JSON.stringify(input) });
/**
 * @param {string} websiteId
 * @param {any} input
 */
export const updateWebsite = (websiteId, input) => apiRequest(`/websites/${websiteId}`, { method: "PATCH", body: JSON.stringify(input) });
/** @param {string} websiteId */
export const deleteWebsite = (websiteId) => apiRequest(`/websites/${websiteId}`, { method: "DELETE" });
/**
 * @param {string} websiteId
 * @param {any} input
 */
export const createCompetitor = (websiteId, input) => apiRequest(`/websites/${websiteId}/competitors`, { method: "POST", body: JSON.stringify(input) });
/**
 * @param {string} competitorId
 * @param {any} input
 */
export const updateCompetitor = (competitorId, input) => apiRequest(`/competitors/${competitorId}`, { method: "PATCH", body: JSON.stringify(input) });
/** @param {string} competitorId */
export const deleteCompetitor = (competitorId) => apiRequest(`/competitors/${competitorId}`, { method: "DELETE" });
/**
 * @param {string} projectId
 * @param {{ propertyUri: string, serviceAccountJson?: string, refreshToken?: string }} input
 */
export const connectGsc = (projectId, input) => apiRequest(`/projects/${projectId}/gsc-connect`, { method: "POST", body: JSON.stringify(input) });
/** @param {string} projectId */
export const disconnectGsc = (projectId) => apiRequest(`/projects/${projectId}/gsc-connect`, { method: "DELETE" });
