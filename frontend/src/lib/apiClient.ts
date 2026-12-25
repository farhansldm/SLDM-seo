import type { z } from "zod";

export const API_BASE_URL: string = import.meta.env.VITE_API_BASE_URL ?? "/api";

let accessToken: string | null = null;
let refreshPromise: Promise<string | null> | null = null;

export interface ApiRequestOptions<T = unknown> extends RequestInit {
  skipRefresh?: boolean;
  schema?: z.ZodType<T>;
}

export function getAccessToken(): string | null {
  return accessToken;
}

export function setAccessToken(token: string | null | undefined): void {
  accessToken = token ? String(token) : null;
}

export function clearAuthSession(): void {
  accessToken = null;
}

export async function getAuthHeaders(): Promise<Record<string, string>> {
  return accessToken ? { Authorization: `Bearer ${accessToken}` } : {};
}

export async function refreshAccessToken(): Promise<string | null> {
  if (!refreshPromise) {
    refreshPromise = fetch(`${API_BASE_URL}/auth/refresh`, {
      method: "POST",
      credentials: "include",
      headers: { Accept: "application/json" },
    })
      .then(async (response): Promise<string | null> => {
        if (!response.ok) return null;
        const payload = (await response.json().catch(() => ({}))) as Record<string, unknown>;
        const data =
          payload.ok === true && payload.data && typeof payload.data === "object"
            ? (payload.data as Record<string, unknown>)
            : payload;
        const nextToken =
          typeof data.accessToken === "string"
            ? data.accessToken
            : typeof data.access_token === "string"
              ? data.access_token
              : null;
        if (nextToken) setAccessToken(nextToken);
        return nextToken;
      })
      .catch(() => null)
      .finally(() => {
        refreshPromise = null;
      });
  }
  return refreshPromise;
}

async function sendRequest(
  path: string,
  options: ApiRequestOptions,
  authHeaders: Record<string, string>,
): Promise<Response> {
  const customHeaders = (options.headers ?? {}) as Record<string, string>;
  const hasExplicitAuth = Boolean(customHeaders.Authorization || customHeaders.authorization);
  const headers: Record<string, string> = {
    ...(hasExplicitAuth ? {} : authHeaders),
    ...(options.body && !(options.body instanceof FormData) ? { "Content-Type": "application/json" } : {}),
    ...customHeaders,
  };
  return fetch(`${API_BASE_URL}${path}`, {
    credentials: "include",
    ...options,
    headers,
  });
}

async function fetchWithRefresh(path: string, options: ApiRequestOptions = {}): Promise<Response> {
  let response: Response;
  try {
    response = await sendRequest(path, options, await getAuthHeaders());
  } catch {
    throw new Error("Unable to reach the server. Check your connection and try again.");
  }

  if (response.status === 401 && !options.skipRefresh) {
    const newToken = await refreshAccessToken();
    if (newToken) {
      try {
        const customHeaders = (options.headers ?? {}) as Record<string, string>;
        response = await sendRequest(
          path,
          {
            ...options,
            headers: { ...customHeaders, Authorization: `Bearer ${newToken}` },
          },
          {},
        );
      } catch {
        throw new Error("Unable to reach the server. Check your connection and try again.");
      }
    } else {
      clearAuthSession();
    }
  }
  return response;
}

function extractErrorMessage(payload: Record<string, unknown>, fallbackMessage: string): string {
  const errObj = payload.error as Record<string, unknown> | string | undefined;
  if (typeof errObj === "string") return errObj;
  if (errObj && typeof errObj === "object" && typeof errObj.message === "string") {
    return errObj.message;
  }
  return fallbackMessage;
}

async function throwResponseError(
  response: Response,
  fallbackMessage = "Request failed",
  parsedPayload?: Record<string, unknown>,
): Promise<never> {
  const payload = parsedPayload ?? ((await response.json().catch(() => ({}))) as Record<string, unknown>);
  const message = extractErrorMessage(payload, fallbackMessage);
  if (response.status === 403) {
    throw new Error(message || "You do not have permission for this action.");
  }
  if (response.status >= 500) {
    const reference = typeof payload.requestId === "string" ? ` Reference ${payload.requestId}.` : "";
    throw new Error(`${message || "The service is temporarily unavailable. Try again shortly."}${reference}`);
  }
  throw new Error(message);
}

export async function apiRequest<T = any>(path: string, options: ApiRequestOptions<T> = {}): Promise<T> {
  const response = await fetchWithRefresh(path, options);
  if (response.status === 204) return null as T;

  const payload = (await response.json().catch(() => ({}))) as Record<string, unknown>;
  if (!response.ok) {
    await throwResponseError(response, "Request failed", payload);
  }

  const data =
    payload && typeof payload === "object" && payload.ok === true && "data" in payload
      ? payload.data
      : payload;

  if (options.schema) {
    const parsed = options.schema.safeParse(data);
    if (!parsed.success) {
      throw new Error(`Invalid API response contract for ${path}`);
    }
    return parsed.data;
  }

  return data as T;
}

export async function apiFetchText(
  path: string,
  fallbackMessage = "Request failed",
  options: ApiRequestOptions = {},
): Promise<string> {
  const response = await fetchWithRefresh(path, options);
  if (!response.ok) await throwResponseError(response, fallbackMessage);
  return response.text();
}

export async function apiFetchBlob(
  path: string,
  fallbackMessage = "Request failed",
  options: ApiRequestOptions = {},
): Promise<Blob> {
  const response = await fetchWithRefresh(path, options);
  if (!response.ok) await throwResponseError(response, fallbackMessage);
  return response.blob();
}
