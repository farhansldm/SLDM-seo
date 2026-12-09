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

export function deleteProject(projectId: string) {
  return apiRequest(`/projects/${encodeURIComponent(projectId)}`, {
    method: "DELETE",
    schema: DeleteProjectDataSchema,
  });
}
