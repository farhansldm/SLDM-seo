import { afterEach, describe, expect, it, vi } from "vitest";

import { clearAuthSession, setAccessToken } from "../../frontend/src/lib/apiClient.ts";
import { generateAiResearch, reviewAiResearch } from "../../frontend/src/features/ai/aiApi.js";

afterEach(() => {
  clearAuthSession();
  vi.unstubAllGlobals();
});

describe("AI workspace API client", () => {
  it("sends authenticated generation and review requests", async () => {
    setAccessToken("jwt-token");
    const fetchMock = vi.fn()
      .mockResolvedValueOnce({ ok: true, json: async () => ({ ok: true, data: { request: { id: "ai-1" } } }) })
      .mockResolvedValueOnce({ ok: true, json: async () => ({ ok: true, data: { request: { id: "ai-1", reviewStatus: "approved" } } }) });
    vi.stubGlobal("fetch", fetchMock);

    await generateAiResearch({ type: "content_brief", clientId: "client-1" });
    await reviewAiResearch("ai-1", "approved");

    expect(fetchMock.mock.calls[0][1]).toMatchObject({ method: "POST" });
    expect(fetchMock.mock.calls[0][1].headers.Authorization).toBe("Bearer jwt-token");
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ type: "content_brief", clientId: "client-1" });
    expect(fetchMock.mock.calls[1][0]).toContain("/ai/history/ai-1/review");
  });
});
