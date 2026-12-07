import { supabase } from "../features/auth/supabaseClient.js";

export const API_BASE_URL = import.meta.env.VITE_API_BASE_URL ?? "/api/v1";

let refreshPromise = null;

export async function getAuthHeaders() {
  const { data, error } = await supabase.auth.getSession();
  if (error) throw new Error(error.message);
  return data.session?.access_token ? { Authorization: `Bearer ${data.session.access_token}` } : {};
}

async function refreshAccessToken() {
  if (!refreshPromise) {
    refreshPromise = supabase.auth
      .refreshSession()
      .then(({ data, error }) => (!error && data.session?.access_token ? data.session.access_token : null))
      .catch(() => null)
      .finally(() => {
        refreshPromise = null;
      });
  }
  return refreshPromise;
}

async function sendRequest(path, options, authHeaders) {
  return fetch(`${API_BASE_URL}${path}`, {
    ...options,
    headers: { ...authHeaders, ...(options.body ? { "Content-Type": "application/json" } : {}), ...options.headers },
  });
}

async function fetchWithRefresh(path, options = {}) {
  let response;
  try {
    response = await sendRequest(path, options, await getAuthHeaders());
  } catch {
    throw new Error("Unable to reach the server. Check your connection and try again.");
  }

  if (response.status === 401) {
    const newToken = await refreshAccessToken();
    if (newToken) {
      try {
        response = await sendRequest(path, {
          ...options,
          headers: { ...options.headers, Authorization: `Bearer ${newToken}` },
        }, {});
      } catch {
        throw new Error("Unable to reach the server. Check your connection and try again.");
      }
    }
  }
  return response;
}

async function throwResponseError(response, fallbackMessage = "Request failed") {
  const payload = await response.json().catch(() => ({}));
  if (response.status === 403) throw new Error(payload.error ?? "You do not have permission for this action.");
  if (response.status >= 500) {
    const reference = payload.requestId ? ` Reference ${payload.requestId}.` : "";
    throw new Error(`${payload.error ?? "The service is temporarily unavailable. Try again shortly."}${reference}`);
  }
  throw new Error(payload.error ?? fallbackMessage);
}

export async function apiRequest(path, options = {}) {
  const response = await fetchWithRefresh(path, options);
  if (response.status === 204) return null;
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    if (response.status === 403) throw new Error(payload.error ?? "You do not have permission for this action.");
    if (response.status >= 500) {
      const reference = payload.requestId ? ` Reference ${payload.requestId}.` : "";
      throw new Error(`${payload.error ?? "The service is temporarily unavailable. Try again shortly."}${reference}`);
    }
    throw new Error(payload.error ?? "Request failed");
  }
  return payload;
}

export async function apiFetchText(path, fallbackMessage = "Request failed", options = {}) {
  const response = await fetchWithRefresh(path, options);
  if (!response.ok) await throwResponseError(response, fallbackMessage);
  return response.text();
}

export async function apiFetchBlob(path, fallbackMessage = "Request failed", options = {}) {
  const response = await fetchWithRefresh(path, options);
  if (!response.ok) await throwResponseError(response, fallbackMessage);
  return response.blob();
}
