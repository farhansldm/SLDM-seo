import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from "react";

import { fetchClients } from "../clients/clientApi.js";
import { useAuth } from "../auth/AuthProvider.jsx";
import { fetchWebsites } from "../websites/websiteApi.js";

const WorkspaceContext = createContext(null);

function storageKey(user, name) {
  return `seo_workspace_${user?.agencyId ?? "agency"}_${name}`;
}

export function WorkspaceProvider({ children }) {
  const { user } = useAuth();
  const [clients, setClients] = useState([]);
  const [websites, setWebsites] = useState([]);
  const [clientId, setClientIdState] = useState("");
  const [websiteId, setWebsiteIdState] = useState("");
  const [status, setStatus] = useState("loading");
  const [websiteRequestStatus, setWebsiteRequestStatus] = useState("loading");
  const websiteCache = useRef(new Map());
  const activeClient = useRef("");

  const loadClients = useCallback(async () => {
    setStatus("loading");
    try {
      const response = await fetchClients();
      const nextClients = response.clients ?? [];
      const saved = window.localStorage.getItem(storageKey(user, "client"));
      const nextClientId = nextClients.some((client) => client.id === saved) ? saved : nextClients[0]?.id ?? "";
      setClients(nextClients);
      if (activeClient.current !== nextClientId) {
        setWebsites([]);
        setWebsiteIdState("");
        setWebsiteRequestStatus("loading");
      }
      activeClient.current = nextClientId;
      setClientIdState(nextClientId);
      setStatus("ready");
    } catch {
      setClients([]);
      activeClient.current = "";
      setClientIdState("");
      setWebsites([]);
      setWebsiteIdState("");
      setWebsiteRequestStatus("ready");
      setStatus("error");
    }
  }, [user]);

  useEffect(() => {
    const timeout = window.setTimeout(loadClients, 0);
    return () => window.clearTimeout(timeout);
  }, [loadClients]);

  useEffect(() => {
    if (!clientId) return undefined;
    let active = true;
    const loadWebsites = async () => {
      if (!websiteCache.current.has(storageKey(user, clientId))) setWebsiteRequestStatus("loading");
      try {
        const response = await fetchWebsites(clientId);
        if (!active || activeClient.current !== clientId) return;
        const nextWebsites = response.websites ?? [];
        websiteCache.current.set(storageKey(user, clientId), nextWebsites);
        const saved = window.localStorage.getItem(storageKey(user, `website_${clientId}`)) ?? window.localStorage.getItem(storageKey(user, "website"));
        const nextWebsiteId = nextWebsites.some((website) => website.id === saved) ? saved : nextWebsites[0]?.id ?? "";
        setWebsites(nextWebsites);
        setWebsiteIdState(nextWebsiteId);
        setWebsiteRequestStatus("ready");
      } catch {
        if (!active || activeClient.current !== clientId || websiteCache.current.has(storageKey(user, clientId))) return;
        setWebsites([]);
        setWebsiteIdState("");
        setWebsiteRequestStatus("error");
      }
    };
    loadWebsites();
    return () => { active = false; };
  }, [clientId, user]);

  const setClientId = useCallback((nextClientId) => {
    if (activeClient.current === nextClientId) return;
    activeClient.current = nextClientId;
    const cached = websiteCache.current.get(storageKey(user, nextClientId));
    const clientWebsites = clients.find((client) => client.id === nextClientId)?.websites;
    const initialSites = cached ?? (Array.isArray(clientWebsites) ? clientWebsites : []);
    const saved = window.localStorage.getItem(storageKey(user, `website_${nextClientId}`));
    setClientIdState(nextClientId);
    setWebsites(initialSites);
    setWebsiteIdState(initialSites.some((site) => site.id === saved) ? saved : initialSites[0]?.id ?? "");
    setWebsiteRequestStatus(cached || Array.isArray(clientWebsites) ? "ready" : "loading");
    window.localStorage.setItem(storageKey(user, "client"), nextClientId);
  }, [clients, user]);

  const setWebsiteId = useCallback((nextWebsiteId) => {
    setWebsiteIdState(nextWebsiteId);
    window.localStorage.setItem(storageKey(user, `website_${activeClient.current}`), nextWebsiteId);
  }, [user]);

  const refreshWebsites = useCallback(async () => {
    if (!clientId) {
      setWebsites([]);
      setWebsiteIdState("");
      return [];
    }

    let response;
    try {
      response = await fetchWebsites(clientId);
    } catch (error) {
      if (activeClient.current !== clientId) return [];
      setWebsites([]);
      setWebsiteIdState("");
      setWebsiteRequestStatus("error");
      throw error;
    }
    if (activeClient.current !== clientId) return [];
    const nextWebsites = response.websites ?? [];
    websiteCache.current.set(storageKey(user, clientId), nextWebsites);
    setWebsites(nextWebsites);
    setWebsiteRequestStatus("ready");
    setWebsiteIdState((currentWebsiteId) => {
      const nextWebsiteId = nextWebsites.some((website) => website.id === currentWebsiteId)
        ? currentWebsiteId
        : nextWebsites[0]?.id ?? "";
      window.localStorage.setItem(storageKey(user, `website_${clientId}`), nextWebsiteId);
      return nextWebsiteId;
    });
    return nextWebsites;
  }, [clientId, user]);

  const value = useMemo(() => ({
    clients,
    websites,
    clientId,
    websiteId,
    selectedClient: clients.find((client) => client.id === clientId) ?? null,
    selectedWebsite: websites.find((website) => website.id === websiteId) ?? null,
    status,
    websitesStatus: clientId ? websiteRequestStatus : (status === "loading" ? "loading" : status === "error" ? "error" : "ready"),
    setClientId,
    setWebsiteId,
    refreshClients: loadClients,
    refreshWebsites,
  }), [clientId, clients, loadClients, refreshWebsites, setClientId, setWebsiteId, status, websiteId, websiteRequestStatus, websites]);

  return <WorkspaceContext.Provider value={value}>{children}</WorkspaceContext.Provider>;
}

export function useWorkspace() {
  const value = useContext(WorkspaceContext);
  if (!value) throw new Error("useWorkspace must be used inside WorkspaceProvider");
  return value;
}
