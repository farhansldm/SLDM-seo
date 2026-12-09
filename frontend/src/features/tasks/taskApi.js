import { apiRequest } from "../../lib/apiClient.ts";

/** @param {string} [query] */
export const fetchTasks = (query = "") => apiRequest(`/tasks${query}`);
export const fetchMyTasks = () => apiRequest("/tasks/my");
/** @param {string} id */
export const fetchTask = (id) => apiRequest(`/tasks/${id}`);
/** @param {any} body */
export const createTask = (body) => apiRequest("/tasks", { method: "POST", body: JSON.stringify(body) });
/**
 * @param {string} id
 * @param {any} body
 */
export const updateTask = (id, body) => apiRequest(`/tasks/${id}`, { method: "PATCH", body: JSON.stringify(body) });
/** @param {string} id */
export const deleteTask = (id) => apiRequest(`/tasks/${id}`, { method: "DELETE" });
/**
 * @param {string} id
 * @param {string} comment
 */
export const addTaskComment = (id, comment) => apiRequest(`/tasks/${id}/comments`, { method: "POST", body: JSON.stringify({ comment }) });
/**
 * @param {string} id
 * @param {string} fileUrl
 */
export const addTaskAttachment = (id, fileUrl) => apiRequest(`/tasks/${id}/attachments`, { method: "POST", body: JSON.stringify({ fileUrl }) });
export const fetchWorkload = () => apiRequest("/tasks/workload");
export const fetchNotifications = () => apiRequest("/notifications");
/** @param {string} id */
export const readNotification = (id) => apiRequest(`/notifications/${id}/read`, { method: "PATCH" });
export const fetchAlerts = () => apiRequest("/alerts?status=open");
/** @param {string} id */
export const resolveAlert = (id) => apiRequest(`/alerts/${id}/resolve`, { method: "PATCH" });
