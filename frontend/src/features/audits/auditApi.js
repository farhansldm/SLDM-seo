import { apiFetchBlob, apiRequest } from "../../lib/apiClient.ts";
import {
  AuditExportDataSchema,
  AuditRunDetailDataSchema,
  AuditRunListDataSchema,
  TriggerAuditResponseDataSchema,
} from "../../shared/schemas/audit.schema.ts";

/** @param {{ websiteId?: string, projectId?: string }} p */
export const fetchAuditRuns = ({ websiteId, projectId }) => {
  const id = projectId ?? websiteId ?? "";
  return apiRequest(`/audits?projectId=${encodeURIComponent(id)}`, {
    schema: AuditRunListDataSchema,
  });
};

/** @param {{ websiteId?: string, projectId?: string, maxPages?: number }} p */
export const runTechnicalAudit = ({ websiteId, projectId, maxPages = 25 }) => {
  const targetId = projectId ?? websiteId ?? "";
  return apiRequest("/audits", {
    method: "POST",
    body: JSON.stringify({ projectId: targetId, maxPages }),
    schema: TriggerAuditResponseDataSchema,
  });
};

/** @param {{ crawlRunId: string, page?: number, limit?: number, severity?: string, repairStatus?: string }} p */
export const fetchAuditRun = ({ crawlRunId, page = 1, limit = 25, severity = "all", repairStatus = "all" }) => {
  const qs = new URLSearchParams({
    page: String(page),
    limit: String(limit),
    severity,
    repairStatus,
  });
  return apiRequest(`/audits/${encodeURIComponent(crawlRunId)}?${qs.toString()}`, {
    schema: AuditRunDetailDataSchema,
  });
};

/** @param {{ auditRunId: string, pageId: string, issueId: string, resolved: boolean }} p */
export const resolveAuditIssue = ({ auditRunId, pageId, issueId, resolved }) =>
  apiRequest(`/audits/${encodeURIComponent(auditRunId)}/issues/resolve`, {
    method: "PATCH",
    body: JSON.stringify({ pageId, issueId, resolved }),
    schema: AuditRunDetailDataSchema,
  });

/** @param {{ auditRunId: string, format: "csv" | "html" | "pdf" }} p */
export const createAuditExport = ({ auditRunId, format }) =>
  apiRequest(`/audits/${encodeURIComponent(auditRunId)}/export`, {
    method: "POST",
    body: JSON.stringify({ format }),
    schema: AuditExportDataSchema,
  });

/**
 * Downloads an export file securely through GET /api/exports/{exportId}.
 *
 * @param {string} exportId
 * @param {string} fileName
 */
export async function downloadAuditExport(exportId, fileName) {
  const blob = await apiFetchBlob(`/exports/${encodeURIComponent(exportId)}`, "Failed to download audit export");
  const url = URL.createObjectURL(blob);
  const anchor = document.createElement("a");
  anchor.href = url;
  anchor.download = fileName;
  document.body.appendChild(anchor);
  anchor.click();
  anchor.remove();
  URL.revokeObjectURL(url);
}
