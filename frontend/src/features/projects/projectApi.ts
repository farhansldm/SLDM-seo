import { apiRequest } from "../../lib/apiClient.ts";
import {
  CreateProjectRequestSchema,
  DeleteProjectDataSchema,
  ProjectItemDataSchema,
  ProjectListDataSchema,
  UpdateProjectRequestSchema,
  type CreateProjectInput,
  type UpdateProjectInput,
} from "../../shared/schemas/project.schema.ts";

export function fetchProjects() {
  return apiRequest("/projects", { schema: ProjectListDataSchema });
}

export function fetchProject(projectId: string) {
  return apiRequest(`/projects/${encodeURIComponent(projectId)}`, { schema: ProjectItemDataSchema });
}

export function createProject(input: CreateProjectInput) {
  const body = CreateProjectRequestSchema.parse(input);
  return apiRequest("/projects", {
    method: "POST",
    body: JSON.stringify(body),
    schema: ProjectItemDataSchema,
  });
}

export function updateProject(projectId: string, input: UpdateProjectInput) {
  const body = UpdateProjectRequestSchema.parse(input);
  return apiRequest(`/projects/${encodeURIComponent(projectId)}`, {
    method: "PATCH",
    body: JSON.stringify(body),
    schema: ProjectItemDataSchema,
  });
}

export function rotateProjectShareToken(projectId: string) {
  return apiRequest<{ shareToken: string; sharePath: string; expiresAt: string | null }>(
    `/projects/${encodeURIComponent(projectId)}/share-token`,
    { method: "POST" },
  );
}

export function revokeProjectShareToken(projectId: string) {
  return apiRequest(`/projects/${encodeURIComponent(projectId)}/share-token`, { method: "DELETE" });
}

export function connectProjectGsc(projectId: string, input: { propertyUri: string; refreshToken?: string }) {
  return apiRequest<{ gscPropertyUri: string; credentialsStored: boolean }>(
    `/projects/${encodeURIComponent(projectId)}/gsc-connect`,
    { method: "POST", body: JSON.stringify(input) },
  );
}

export function deleteProject(projectId: string) {
  return apiRequest(`/projects/${encodeURIComponent(projectId)}`, {
    method: "DELETE",
    schema: DeleteProjectDataSchema,
  });
}
