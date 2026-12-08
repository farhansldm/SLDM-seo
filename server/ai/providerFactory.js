import { env } from "../config/env.js";
import { GeminiAiProvider } from "./providers/geminiAiProvider.js";
import { LocalSeoProvider } from "./providers/localSeoProvider.js";
import { OpenAiProvider } from "./providers/openAiProvider.js";

export function createAiProvider(config = env) {
  if (config.AI_PROVIDER === "openai" && config.OPENAI_API_KEY) {
    return new OpenAiProvider({
      apiKey: config.OPENAI_API_KEY,
      baseUrl: config.OPENAI_BASE_URL,
      model: config.OPENAI_MODEL,
      timeoutMs: config.AI_REQUEST_TIMEOUT_MS,
    });
  }
  if ((config.AI_PROVIDER === "gemini" || (config.AI_PROVIDER === "local" && config.GEMINI_API_KEY)) && config.GEMINI_API_KEY) {
    return new GeminiAiProvider({
      apiKey: config.GEMINI_API_KEY,
      model: config.GEMINI_MODEL || "gemini-4-hydrogen",
      timeoutMs: config.AI_REQUEST_TIMEOUT_MS,
    });
  }
  return new LocalSeoProvider();
}
