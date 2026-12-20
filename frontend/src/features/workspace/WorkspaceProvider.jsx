import { createContext, useCallback, useContext, useEffect, useMemo, useState } from "react";

import { useAuth } from "../auth/AuthProvider.jsx";
import { fetchClients } from "../clients/clientApi.js";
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
  /** @type {[any[], Function]} */
  const [clients, setClients] = useState([]);
  const [projectId, setProjectIdState] = useState("");
  const [clientId, setClientIdState] = useState("");
  const [status, setStatus] = useState("loading");

  const activeWorkspaceId = workspace?.id ?? user?.workspaceId ?? "";

  const loadProjects = useCallback(async () => {
    if (!isAuthenticated || !activeWorkspaceId) {
      setProjects([]);
      setClients([]);
      setProjectIdState("");
      setClientIdState("");
      setStatus("ready");
      return [];
    }
    setStatus("loading");
    try {
      const [projectResponse, clientResponse] = await Promise.all([fetchProjects(), fetchClients()]);
      const nextProjects = projectResponse.projects ?? [];
      const nextClients = clientResponse.clients ?? [];
      const savedClient = window.localStorage.getItem(storageKey(activeWorkspaceId, "client"));
      const nextClientId = (savedClient && nextClients.some((client) => client.id === savedClient) ? savedClient : nextClients[0]?.id) ?? "";
      const clientProjects = nextProjects.filter((project) => !nextClientId || project.clientId === nextClientId || !project.clientId);
      const saved = window.localStorage.getItem(storageKey(activeWorkspaceId, "project"));
      const nextId = (saved && clientProjects.some((project) => project.id === saved) ? saved : clientProjects[0]?.id) ?? "";
      setProjects(nextProjects);
      setClients(nextClients);
      setClientIdState(nextClientId);
      setProjectIdState(nextId);
      setStatus("ready");
      return nextProjects;
    } catch {
      setProjects([]);
      setClients([]);
      setProjectIdState("");
      setClientIdState("");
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
    const owner = projects.find((project) => project.id === nextId)?.clientId;
    if (owner) {
      setClientIdState(owner);
      if (activeWorkspaceId) window.localStorage.setItem(storageKey(activeWorkspaceId, "client"), owner);
    }
  }, [activeWorkspaceId, projects]);

  const setClientId = useCallback((/** @type {string} */ nextId) => {
    setClientIdState(nextId);
    if (activeWorkspaceId) {
      window.localStorage.setItem(storageKey(activeWorkspaceId, "client"), nextId);
    }
    const owned = projects.filter((project) => project.clientId === nextId);
    const nextProject = owned.some((project) => project.id === projectId) ? projectId : (owned[0]?.id ?? "");
    setProjectIdState(nextProject);
    if (activeWorkspaceId && nextProject) {
      window.localStorage.setItem(storageKey(activeWorkspaceId, "project"), nextProject);
    }
  }, [activeWorkspaceId, projectId, projects]);

  const selectedProject = useMemo(
    () => projects.find((project) => project.id === projectId) ?? null,
    [projectId, projects],
  );
  const selectedClient = useMemo(
    () => clients.find((client) => client.id === clientId) ?? null,
    [clientId, clients],
  );
  const clientProjects = useMemo(
    () => projects.filter((project) => !clientId || project.clientId === clientId || !project.clientId),
    [clientId, projects],
  );

  const value = useMemo(() => ({
    workspace,
    workspaces,
    projects: clientProjects,
    projectId,
    selectedProject,
    setProjectId,
    refreshProjects: loadProjects,
    status,
    clients,
    websites: clientProjects,
    clientId,
    websiteId: projectId,
    selectedClient,
    selectedWebsite: selectedProject,
    websitesStatus: status,
    setClientId,
    setWebsiteId: setProjectId,
    refreshClients: loadProjects,
    refreshWebsites: loadProjects,
  }), [
    clientId,
    clientProjects,
    clients,
    loadProjects,
    projectId,
    selectedClient,
    selectedProject,
    setClientId,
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
