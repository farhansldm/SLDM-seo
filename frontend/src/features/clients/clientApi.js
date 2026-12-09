import { apiRequest } from "../../lib/apiClient.ts";

export const fetchClients = () => apiRequest("/clients");
export const fetchTeamMembers = () => apiRequest("/team-members");
/** @param {any} body */
export const inviteTeamMember = (body) => apiRequest("/team-members", { method: "POST", body: JSON.stringify(body) });
/**
 * @param {string} userId
 * @param {boolean} isActive
 */
export const setTeamMemberStatus = (userId, isActive) => apiRequest(`/team-members/${userId}/status`, { method: "PATCH", body: JSON.stringify({ isActive }) });
/** @param {any} input */
export const createClient = (input) => apiRequest("/clients", { method: "POST", body: JSON.stringify(input) });
/**
 * @param {string} clientId
 * @param {any} input
 */
export const updateClient = (clientId, input) => apiRequest(`/clients/${clientId}`, { method: "PATCH", body: JSON.stringify(input) });
/** @param {string} clientId */
export const deleteClient = (clientId) => apiRequest(`/clients/${clientId}`, { method: "DELETE" });
/**
 * @param {string} clientId
 * @param {any} input
 */
export const addClientContact = (clientId, input) => apiRequest(`/clients/${clientId}/contacts`, { method: "POST", body: JSON.stringify(input) });
/**
 * @param {string} clientId
 * @param {string} contactId
 */
export const deleteClientContact = (clientId, contactId) => apiRequest(`/clients/${clientId}/contacts/${contactId}`, { method: "DELETE" });
/**
 * @param {string} clientId
 * @param {string} note
 */
export const addClientNote = (clientId, note) => apiRequest(`/clients/${clientId}/notes`, { method: "POST", body: JSON.stringify({ note }) });
/**
 * @param {string} clientId
 * @param {string} noteId
 */
export const deleteClientNote = (clientId, noteId) => apiRequest(`/clients/${clientId}/notes/${noteId}`, { method: "DELETE" });
/**
 * @param {string} clientId
 * @param {string} userId
 */
export const assignClientUser = (clientId, userId) => apiRequest(`/clients/${clientId}/assignments`, { method: "POST", body: JSON.stringify({ userId }) });
/**
 * @param {string} clientId
 * @param {string} userId
 */
export const removeClientAssignment = (clientId, userId) => apiRequest(`/clients/${clientId}/assignments/${userId}`, { method: "DELETE" });
