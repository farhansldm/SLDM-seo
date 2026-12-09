export const roles = Object.freeze({
  ADMIN: "admin",
  SEO_LEAD: "seo_lead",
  ANALYST: "analyst",
  CONTENT_WRITER: "content_writer",
  MANAGER: "manager",
  EMPLOYEE: "employee",
  CLIENT: "client",
});

/** @type {Record<string, readonly string[]>} */
export const rolePermissions = Object.freeze({
  [roles.ADMIN]: [
    "agency:manage",
    "team:manage",
    "projects:read",
    "projects:write",
    "projects:delete",
    "audits:run",
    "keywords:research",
    "agent:generate",
    "agent:approve",
    "rules:approve_global",
    "report:approve_all",
  ],
  [roles.SEO_LEAD]: [
    "team:read",
    "projects:read",
    "projects:write",
    "projects:delete",
    "audits:run",
    "keywords:research",
    "agent:generate",
    "agent:approve",
    "rules:approve_global",
    "report:approve_assigned",
  ],
  [roles.ANALYST]: [
    "projects:read",
    "audits:run",
    "keywords:research",
    "agent:generate",
    "agent:approve",
  ],
  [roles.CONTENT_WRITER]: [
    "projects:read",
    "keywords:research",
    "agent:generate",
  ],
  [roles.MANAGER]: [
    "client:manage_assigned",
    "website:manage_assigned",
    "keyword:manage_assigned",
    "audit:manage_assigned",
    "task:assign_assigned",
    "report:approve_assigned",
    "ai:use_internal",
  ],
  [roles.EMPLOYEE]: [
    "client:view_assigned",
    "website:view_assigned",
    "keyword:view_assigned",
    "audit:view_assigned",
    "task:update_assigned",
    "ai:use_internal",
  ],
  [roles.CLIENT]: ["client:view_own_safe", "website:view_own_safe", "dashboard:view_own_safe", "report:view_approved"],
});

/**
 * @param {string | undefined | null} role
 * @param {string} permission
 */
export function hasPermission(role, permission) {
  if (!role) return false;
  return rolePermissions[role]?.includes(permission) ?? false;
}
