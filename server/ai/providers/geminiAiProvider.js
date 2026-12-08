import { generateHybridSeoAnalysis } from "../../../shared/geminiSeo.js";

/**
 * Gemini 4 Interactions provider grounded on Layer-1 deterministic workspace facts,
 * with automatic fallback to the offline LocalSeoProvider if unconfigured or rate-limited.
 */
export class GeminiAiProvider {
  name = "gemini";

  constructor({ apiKey, model = "gemini-4-hydrogen", timeoutMs = 25000, fetchImpl = fetch } = {}) {
    this.apiKey = apiKey || "";
    this.model = model || "gemini-4-hydrogen";
    this.timeoutMs = timeoutMs;
    this.fetch = fetchImpl;
  }

  async generate({ type, prompt, context = null }) {
    const result = await generateHybridSeoAnalysis({
      type,
      client: context?.client ?? { companyName: "Workspace Client", tasks: [], reports: [], contentBriefs: [], websites: [] },
      website: context?.website ?? null,
      crawlRun: context?.crawlRun ?? null,
      instructions: context?.instructions ?? prompt?.instructions ?? "",
      apiKey: this.apiKey,
      model: this.model,
      timeoutMs: this.timeoutMs,
      fetchImpl: this.fetch,
    });
    return {
      text: result.text,
      draft: result.draft,
      evidence: result.evidence,
      topics: result.topics,
      provider: result.provider,
      model: result.model,
      providerRequestId: result.providerRequestId ?? null,
      usage: result.usage ?? null,
    };
  }
}
