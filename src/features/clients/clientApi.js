import { apiRequest } from "../../lib/apiClient.js";

export const fetchClients = () => apiRequest("/clients");
export const fetchTeamMembers = () => apiRequest("/team-members");
export const inviteTeamMember = (body) => apiRequest("/team-members", { method: "POST", body: JSON.stringify(body) });
export const setTeamMemberStatus = (userId, isActive) => apiRequest(`/team-members/${userId}/status`, { method: "PATCH", body: JSON.stringify({ isActive }) });
export const createClient = (input) => apiRequest("/clients", { method: "POST", body: JSON.stringify(input) });
export const updateClient = (clientId, input) => apiRequest(`/clients/${clientId}`, { method: "PATCH", body: JSON.stringify(input) });
export const deleteClient = (clientId) => apiRequest(`/clients/${clientId}`, { method: "DELETE" });
export const addClientContact = (clientId, input) => apiRequest(`/clients/${clientId}/contacts`, { method: "POST", body: JSON.stringify(input) });
export const deleteClientContact = (clientId, contactId) => apiRequest(`/clients/${clientId}/contacts/${contactId}`, { method: "DELETE" });
export const addClientNote = (clientId, note) => apiRequest(`/clients/${clientId}/notes`, { method: "POST", body: JSON.stringify({ note }) });
export const deleteClientNote = (clientId, noteId) => apiRequest(`/clients/${clientId}/notes/${noteId}`, { method: "DELETE" });
export const assignClientUser = (clientId, userId) => apiRequest(`/clients/${clientId}/assignments`, { method: "POST", body: JSON.stringify({ userId }) });
export const removeClientAssignment = (clientId, userId) => apiRequest(`/clients/${clientId}/assignments/${userId}`, { method: "DELETE" });
