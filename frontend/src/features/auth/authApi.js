import { apiRequest } from "../../lib/apiClient.ts";
import {
  AuthTokenDataSchema,
  InviteMemberRequestSchema,
  LoginRequestSchema,
  MemberDataSchema,
  MeResponseDataSchema,
  TeamListDataSchema,
  UpdateMemberRoleRequestSchema,
} from "../../shared/schemas/auth.schema.ts";

/**
 * @param {string | undefined} accessToken
 * @returns {Record<string, string>}
 */
function sessionHeaders(accessToken) {
  return accessToken ? { Authorization: `Bearer ${accessToken}` } : {};
}

/** @param {import("../../shared/schemas/auth.schema.ts").LoginRequestSchema["_input"]} input */
export const loginWithPassword = (input) => {
  const body = LoginRequestSchema.parse(input);
  return apiRequest("/auth/login", {
    method: "POST",
    body: JSON.stringify(body),
    skipRefresh: true,
    schema: AuthTokenDataSchema,
  });
};

export const logoutSession = () =>
  apiRequest("/auth/logout", {
    method: "POST",
    skipRefresh: true,
  });

/** @param {string | undefined} [accessToken] */
export const getCurrentUser = (accessToken) =>
  apiRequest("/auth/me", {
    headers: sessionHeaders(accessToken),
    schema: MeResponseDataSchema,
  });

export const fetchWorkspaceTeam = () =>
  apiRequest("/auth/team", {
    schema: TeamListDataSchema,
  });

/** @param {import("../../shared/schemas/auth.schema.ts").InviteMemberRequestSchema["_input"]} input */
export const inviteWorkspaceMember = (input) => {
  const body = InviteMemberRequestSchema.parse(input);
  return apiRequest("/auth/team/invite", {
    method: "POST",
    body: JSON.stringify(body),
    schema: MemberDataSchema,
  });
};

/**
 * @param {string} userId
 * @param {import("../../shared/schemas/auth.schema.ts").UpdateMemberRoleRequestSchema["_input"]} input
 */
export const updateWorkspaceMemberRole = (userId, input) => {
  const body = UpdateMemberRoleRequestSchema.parse(input);
  return apiRequest(`/auth/team/${encodeURIComponent(userId)}/role`, {
    method: "PATCH",
    body: JSON.stringify(body),
    schema: MemberDataSchema,
  });
};
