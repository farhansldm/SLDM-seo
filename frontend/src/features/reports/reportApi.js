import { apiFetchBlob, apiRequest } from "../../lib/apiClient.ts";

/** @param {string} [clientId] */
export const fetchReports = (clientId = "") => apiRequest(`/reports${clientId ? `?clientId=${encodeURIComponent(clientId)}` : ""}`);
/** @param {string} id */
export const fetchReport = (id) => apiRequest(`/reports/${id}`);
/** @param {any} body */
export const createReport = (body) => apiRequest("/reports", { method: "POST", body: JSON.stringify(body) });
/** @param {string} id */
export const generateReportPdf = (id) => apiRequest(`/reports/${id}/pdf`, { method: "POST" });
/** @param {string} id */
export const approveReport = (id) => apiRequest(`/reports/${id}/approve`, { method: "PATCH" });
export const fetchPortalDashboard = () => apiRequest("/portal/dashboard");

/**
 * @param {string} id
 * @param {string} [title]
 */
export async function downloadReportPdf(id, title = "seo-report") {
  const blob = await apiFetchBlob(`/reports/${id}/download`, "PDF download failed");
  const url = URL.createObjectURL(blob);
  const link = document.createElement("a");
  link.href = url;
  link.download = `${title}.pdf`;
  link.click();
  URL.revokeObjectURL(url);
}
