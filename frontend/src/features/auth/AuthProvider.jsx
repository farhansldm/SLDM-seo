import { createContext, useCallback, useContext, useEffect, useMemo, useState } from "react";

import { clearAuthSession, refreshAccessToken, setAccessToken } from "../../lib/apiClient.ts";
import { getCurrentUser, loginWithPassword, logoutSession } from "./authApi.js";

/** @type {import("react").Context<any>} */
const AuthContext = createContext(null);

/** @param {{ children: import("react").ReactNode }} props */
export function AuthProvider({ children }) {
  /** @type {[any, Function]} */
  const [user, setUser] = useState(null);
  /** @type {[any, Function]} */
  const [workspace, setWorkspace] = useState(null);
  /** @type {[any[], Function]} */
  const [workspaces, setWorkspaces] = useState([]);
  const [isLoading, setIsLoading] = useState(true);
  const [authError, setAuthError] = useState("");

  const applySession = useCallback((/** @type {any} */ payload) => {
    if (payload?.accessToken) setAccessToken(payload.accessToken);
    setUser(payload?.user ?? null);
    setWorkspace(payload?.workspace ?? null);
    setWorkspaces(Array.isArray(payload?.workspaces) ? payload.workspaces : (payload?.workspace ? [payload.workspace] : []));
  }, []);

  useEffect(() => {
    let mounted = true;
    (async () => {
      try {
        const token = await refreshAccessToken();
        if (!token) {
          if (mounted) {
            setUser(null);
            setWorkspace(null);
            setWorkspaces([]);
          }
          return;
        }
        const profile = await getCurrentUser(token);
        if (mounted) applySession({ ...profile, accessToken: token });
      } catch {
        if (mounted) {
          clearAuthSession();
          setUser(null);
          setWorkspace(null);
          setWorkspaces([]);
        }
      } finally {
        if (mounted) setIsLoading(false);
      }
    })();
    return () => {
      mounted = false;
    };
  }, [applySession]);

  const signIn = useCallback(async (/** @type {{ email: string, password: string, workspaceId?: string }} */ { email, password, workspaceId }) => {
    setAuthError("");
    const response = await loginWithPassword({ email, password, ...(workspaceId ? { workspaceId } : {}) });
    applySession(response);
    return response;
  }, [applySession]);

  const switchWorkspace = useCallback(async () => {
    const profile = await getCurrentUser();
    applySession(profile);
    return profile;
  }, [applySession]);

  const signOut = useCallback(async () => {
    try {
      await logoutSession();
    } finally {
      clearAuthSession();
      setUser(null);
      setWorkspace(null);
      setWorkspaces([]);
      setAuthError("");
    }
  }, []);

  const refreshUser = useCallback(async () => {
    const profile = await getCurrentUser();
    applySession(profile);
    return profile.user;
  }, [applySession]);

  const value = useMemo(() => ({
    user,
    workspace,
    workspaces,
    authError,
    isAuthenticated: Boolean(user),
    isLoading,
    refreshUser,
    switchWorkspace,
    signIn,
    signOut,
  }), [authError, isLoading, refreshUser, signIn, signOut, switchWorkspace, user, workspace, workspaces]);

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth() {
  const value = useContext(AuthContext);
  if (!value) throw new Error("useAuth must be used inside AuthProvider");
  return value;
}
