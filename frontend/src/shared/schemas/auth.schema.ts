import { z } from "zod";

export const RoleSchema = z.enum(["admin", "seo_lead", "analyst", "content_writer"]);
export type Role = z.infer<typeof RoleSchema>;

export const WorkspaceSchema = z.object({
  id: z.string().min(1),
  name: z.string().min(1),
  defaultCountryCode: z.string().length(2),
  defaultLocationCode: z.number().int().positive(),
});

export const WorkspaceMembershipSchema = WorkspaceSchema.extend({
  role: RoleSchema,
});

export const UserSchema = z.object({
  id: z.string().min(1),
  email: z.string().email(),
  fullName: z.string().min(1),
  role: RoleSchema,
  workspaceId: z.string().min(1),
});

export const LoginRequestSchema = z.object({
  email: z.string().email(),
  password: z.string().min(1),
  workspaceId: z.string().min(1).optional(),
});

export const AuthTokenDataSchema = z.object({
  accessToken: z.string().min(1),
  expiresIn: z.number().int().positive(),
  user: UserSchema,
  workspace: WorkspaceSchema,
  workspaces: z.array(WorkspaceMembershipSchema).optional(),
});

export const RefreshTokenDataSchema = z.object({
  accessToken: z.string().min(1),
  expiresIn: z.number().int().positive(),
  user: UserSchema,
  workspace: WorkspaceSchema,
});

export const MeResponseDataSchema = z.object({
  user: UserSchema,
  workspace: WorkspaceSchema,
  workspaces: z.array(WorkspaceMembershipSchema),
});

export const TeamMemberSchema = z.object({
  id: z.string().min(1),
  email: z.string().email(),
  fullName: z.string().min(1),
  role: RoleSchema,
  isActive: z.boolean(),
  lastLoginAt: z.string().nullable().optional(),
  createdAt: z.string().optional(),
});

export const TeamListDataSchema = z.object({
  members: z.array(TeamMemberSchema),
});

export const InviteMemberRequestSchema = z.object({
  email: z.string().email(),
  fullName: z.string().min(2).max(120),
  password: z.string().min(8).max(200),
  role: RoleSchema,
});

export const UpdateMemberRoleRequestSchema = z.object({
  role: RoleSchema.optional(),
  isActive: z.boolean().optional(),
});

export const MemberDataSchema = z.object({
  member: TeamMemberSchema,
});

export type UserProfile = z.infer<typeof UserSchema>;
export type WorkspaceSummary = z.infer<typeof WorkspaceSchema>;
export type TeamMember = z.infer<typeof TeamMemberSchema>;
