import { generateSeoIntelligence } from "../../../shared/seoIntelligenceEngine.js";

/**
 * Zero-API-key deterministic SEO Intelligence engine that produces
 * site-specific, evidence-cited analysis from crawled pages, technical checks,
 * tracked keywords, backlinks, competitors, and delivery tasks.
 */
export class LocalSeoProvider {
  name = "local";
  model = "sldm-seo-intelligence-v2";

  async generate({ type, prompt, context = null }) {
    const result = generateSeoIntelligence({
      type,
      client: context?.client ?? { companyName: "Workspace Client", tasks: [], reports: [], contentBriefs: [], websites: [] },
      website: context?.website ?? null,
      crawlRun: context?.crawlRun ?? null,
      instructions: context?.instructions ?? prompt?.instructions ?? "",
    });
    return {
      text: result.text,
      draft: result.draft,
      evidence: result.evidence,
      topics: result.topics,
      providerRequestId: null,
      usage: null,
    };
  }
}
