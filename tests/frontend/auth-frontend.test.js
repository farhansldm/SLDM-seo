import { afterEach, describe, expect, it, vi } from "vitest";

import { clearAuthSession, setAccessToken } from "../../frontend/src/lib/apiClient.ts";
import { getCurrentUser, loginWithPassword } from "../../frontend/src/features/auth/authApi.js";

const validUser = {
  id: "user-1",
  email: "admin@sldm.com",
  fullName: "Admin User",
  role: "admin",
  workspaceId: "ws-1",
};

const validWorkspace = {
  id: "ws-1",
  name: "SLDM Company",
  defaultCountryCode: "AU",
  defaultLocationCode: 2036,
};

const mePayload = {
  user: validUser,
  workspace: validWorkspace,
  workspaces: [{ ...validWorkspace, role: "admin" }],
};

afterEach(() => {
  clearAuthSession();
  vi.unstubAllGlobals();
});

describe("Native JWT frontend API client", () => {
  it("validates login credentials and sends explicit bearer token on /auth/me", async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        json: async () => ({
          ok: true,
          requestId: "req-login",
          data: {
            accessToken: "fresh-token",
            expiresIn: 900,
            user: validUser,
            workspace: validWorkspace,
          },
          error: null,
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        json: async () => ({
          ok: true,
          requestId: "req-me",
          data: mePayload,
          error: null,
        }),
      });
    vi.stubGlobal("fetch", fetchMock);

    const loginRes = await loginWithPassword({
      email: "admin@sldm.com",
      password: "Password123!",
    });
    expect(loginRes.accessToken).toBe("fresh-token");

    const meRes = await getCurrentUser("fresh-token");
    expect(meRes.user.role).toBe("admin");
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(fetchMock.mock.calls[1][1].headers.Authorization).toBe("Bearer fresh-token");
  });

  it("refreshes an expired JWT once and retries the failed request", async () => {
    setAccessToken("stale-token");
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce({
        ok: false,
        status: 401,
        json: async () => ({
          ok: false,
          requestId: "req-401",
          data: null,
          error: { code: "token_expired", message: "Expired" },
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        json: async () => ({
          ok: true,
          requestId: "req-refresh",
          data: {
            accessToken: "refreshed-token",
            expiresIn: 900,
            user: validUser,
            workspace: validWorkspace,
          },
          error: null,
        }),
      })
      .mockResolvedValueOnce({
        ok: true,
        status: 200,
        json: async () => ({
          ok: true,
          requestId: "req-me-2",
          data: mePayload,
          error: null,
        }),
      });
    vi.stubGlobal("fetch", fetchMock);

    const profile = await getCurrentUser();

    expect(profile).toEqual(mePayload);
    expect(fetchMock).toHaveBeenCalledTimes(3);
    expect(fetchMock.mock.calls[1][0]).toContain("/auth/refresh");
    expect(fetchMock.mock.calls[2][1].headers.Authorization).toBe("Bearer refreshed-token");
  });

  it("coalesces concurrent 401 retries into a single refresh request", async () => {
    setAccessToken("stale-token");
    let resolveRefresh;
    const refreshPending = new Promise((resolve) => {
      resolveRefresh = resolve;
    });
    const fetchMock = vi.fn((url) => {
      if (String(url).includes("/auth/refresh")) return refreshPending;
      const callIndex = fetchMock.mock.calls.length;
      if (callIndex <= 2) {
        return Promise.resolve({
          ok: false,
          status: 401,
          json: async () => ({
            ok: false,
            requestId: "req-401",
            data: null,
            error: { code: "token_expired", message: "Expired" },
          }),
        });
      }
      return Promise.resolve({
        ok: true,
        status: 200,
        json: async () => ({
          ok: true,
          requestId: "req-me-ok",
          data: mePayload,
          error: null,
        }),
      });
    });
    vi.stubGlobal("fetch", fetchMock);

    const pendingRequests = Promise.all([getCurrentUser(), getCurrentUser()]);
    await Promise.resolve();
    resolveRefresh({
      ok: true,
      status: 200,
      json: async () => ({
        ok: true,
        requestId: "req-refresh-single",
        data: {
          accessToken: "refreshed-token",
          expiresIn: 900,
          user: validUser,
          workspace: validWorkspace,
        },
        error: null,
      }),
    });
    await pendingRequests;

    const refreshCalls = fetchMock.mock.calls.filter(([url]) => String(url).includes("/auth/refresh"));
    expect(refreshCalls).toHaveLength(1);
    expect(fetchMock).toHaveBeenCalledTimes(5);
  });
});
