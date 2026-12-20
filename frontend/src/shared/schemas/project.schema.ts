import { z } from "zod";

export const ProjectStatusSchema = z.enum(["active", "paused"]);

export const ProjectSchema = z.object({
  id: z.string().min(1),
  workspaceId: z.string().min(1),
  clientId: z.string().nullable().optional(),
  competitors: z.array(z.object({
    id: z.string().min(1),
    name: z.string(),
    domain: z.string(),
    priority: z.string(),
    backlinks: z.array(z.unknown()).optional(),
  })).optional(),
  domain: z.string().min(3),
  name: z.string().min(1),
  industryTag: z.string().min(1),
  cms: z.string().nullable().optional(),
  businessCategory: z.string().nullable().optional(),
  primaryCountry: z.string().nullable().optional(),
  preferredLocale: z.string().nullable().optional(),
  targetLocationCode: z.number().int().positive(),
  targetLanguageCode: z.string().min(2),
  targetLocations: z.array(z.string()),
  targetSearchEngines: z.array(z.string()),
  status: ProjectStatusSchema,
  seoScore: z.number().int().min(0).max(100).nullable().optional(),
  lastAuditAt: z.string().nullable().optional(),
  gscPropertyUri: z.string().nullable().optional(),
  shareToken: z.string().nullable().optional(),
  createdAt: z.string(),
});

export const ProjectListDataSchema = z.object({
  projects: z.array(ProjectSchema),
});

export const ProjectItemDataSchema = z.object({
  project: ProjectSchema,
});

export const DeleteProjectDataSchema = z.object({
  deleted: z.boolean(),
  id: z.string().min(1),
});

export const CreateProjectRequestSchema = z.object({
  clientId: z.string().uuid().optional(),
  domain: z.string().trim().min(3).max(255),
  name: z.string().trim().min(1).max(150).optional(),
  industryTag: z.string().trim().min(1).max(64).optional(),
  cms: z.string().trim().max(64).nullable().optional(),
  businessCategory: z.string().trim().max(120).nullable().optional(),
  primaryCountry: z.string().trim().min(2).max(64).optional(),
  preferredLocale: z.string().trim().min(2).max(16).optional(),
  targetLocationCode: z.number().int().positive().optional(),
  targetLanguageCode: z.string().trim().min(2).max(10).optional(),
  targetLocations: z.array(z.string()).optional(),
  targetSearchEngines: z.array(z.string()).optional(),
  status: ProjectStatusSchema.optional(),
  gscPropertyUri: z.string().trim().max(255).nullable().optional(),
});

export const UpdateProjectRequestSchema = CreateProjectRequestSchema.omit({ clientId: true }).partial();

export type ProjectRecord = z.infer<typeof ProjectSchema>;
export type CreateProjectInput = z.infer<typeof CreateProjectRequestSchema>;
export type UpdateProjectInput = z.infer<typeof UpdateProjectRequestSchema>;
