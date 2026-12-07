import { LocalSeoProvider } from "./localSeoProvider.js";

/**
 * Backward-compatible alias that delegates to the deterministic,
 * evidence-grounded LocalSeoProvider rather than static canned strings.
 */
export class MockAiProvider extends LocalSeoProvider {}
