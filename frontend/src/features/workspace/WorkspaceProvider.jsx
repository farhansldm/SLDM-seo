import { createContext, useCallback, useContext, useEffect, useMemo, useState } from "react";

import { useAuth } from "../auth/AuthProvider.jsx";
import { fetchProjects } from "../projects/projectApi.ts";

/** @type {import("react").Context<any>} */
const WorkspaceContext = createContext(null);

/**
 * @param {string | undefined} workspaceId
 * @param {string} name
 */
function storageKey(workspaceId, name) {
  return `sldm_ws_${workspaceId ?? "default"}_${name}`;
}

/** @param {{ children: import("react").ReactNode }} props */
export function WorkspaceProvider({ children }) {
  const { isAuthenticated, user, workspace, workspaces } = useAuth();
  /** @type {[any[], Function]} */
  const [projects, setProjects] = useState([]);
  const [projectId, setProjectIdState] = useState("");
  const [status, setStatus] = useState("loading");

  const activeWorkspaceId = workspace?.id ?? user?.workspaceId ?? "";

  const loadProjects = useCallback(async () => {
    if (!isAuthenticated || !activeWorkspaceId) {
      setProjects([]);
      setProjectIdState("");
      setStatus("ready");
      return [];
    }
    setStatus("loading");
    try {
      const response = await fetchProjects();
      const nextProjects = response.projects ?? [];
      const saved = window.localStorage.getItem(storageKey(activeWorkspaceId, "project"));
      const nextId = (saved && nextProjects.some((p) => p.id === saved) ? saved : nextProjects[0]?.id) ?? "";
      setProjects(nextProjects);
      setProjectIdState(nextId);
      setStatus("ready");
      return nextProjects;
    } catch {
      setProjects([]);
      setProjectIdState("");
      setStatus("error");
      return [];
    }
  }, [activeWorkspaceId, isAuthenticated]);

  useEffect(() => {
    const timeout = window.setTimeout(loadProjects, 0);
    return () => window.clearTimeout(timeout);
  }, [loadProjects]);

  const setProjectId = useCallback((/** @type {string} */ nextId) => {
    setProjectIdState(nextId);
    if (activeWorkspaceId) {
      window.localStorage.setItem(storageKey(activeWorkspaceId, "project"), nextId);
    }
  }, [activeWorkspaceId]);

  const selectedProject = useMemo(
    () => projects.find((project) => project.id === projectId) ?? null,
    [projectId, projects],
  );

  // Compatibility adapter so existing feature modules referencing workspace.clients/websites continue to operate cleanly.
  const clients = useMemo(
    () => (workspace ? [{ id: workspace.id, companyName: workspace.name, status: "active", websites: projects }] : []),
    [projects, workspace],
  );

  const value = useMemo(() => ({
    workspace,
    workspaces,
    projects,
    projectId,
    selectedProject,
    setProjectId,
    refreshProjects: loadProjects,
    status,
    clients,
    websites: projects,
    clientId: activeWorkspaceId,
    websiteId: projectId,
    selectedClient: clients[0] ?? null,
    selectedWebsite: selectedProject,
    websitesStatus: status,
    setClientId: () => {},
    setWebsiteId: setProjectId,
    refreshClients: loadProjects,
    refreshWebsites: loadProjects,
  }), [
    activeWorkspaceId,
    clients,
    loadProjects,
    projectId,
    projects,
    selectedProject,
    setProjectId,
    status,
    workspace,
    workspaces,
  ]);

  return <WorkspaceContext.Provider value={value}>{children}</WorkspaceContext.Provider>;
}

export function useWorkspace() {
  const value = useContext(WorkspaceContext);
  if (!value) throw new Error("useWorkspace must be used inside WorkspaceProvider");
  return value;
}
