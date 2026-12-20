import { apiRequest } from "../../lib/apiClient.ts";
import {
  GscSnapshotListDataSchema,
  GscSyncQueuedDataSchema,
  KeywordIdeasDataSchema,
  KeywordResearchDataSchema,
  KeywordResearchRequestSchema,
  PsiAnalyzeDataSchema,
  SerpGapAnalysisDataSchema,
} from "../../shared/schemas/telemetry.schema.ts";

export function researchTelemetryKeywords(input: {
  keywords: string[];
  locationCode?: number;
  languageCode?: string;
  includeLiveSerp?: boolean;
}) {
  const payload = KeywordResearchRequestSchema.parse(input);
  return apiRequest("/keywords/research", {
    method: "POST",
    body: JSON.stringify(payload),
    schema: KeywordResearchDataSchema,
  });
}

export function fetchTelemetryKeywordIdeas(input: {
  seed: string;
  locationCode?: number;
  languageCode?: string;
  limit?: number;
  websiteId?: string;
}) {
  return apiRequest("/keywords/ideas", {
    method: "POST",
    body: JSON.stringify(input),
    schema: KeywordIdeasDataSchema,
  });
}

export function analyzeSerpGap(input: {
  keyword: string;
  locationCode?: number;
  languageCode?: string;
  targetUrl?: string;
  competitorUrls?: string[];
}) {
  return apiRequest("/serp/gap-analysis", {
    method: "POST",
    body: JSON.stringify(input),
    schema: SerpGapAnalysisDataSchema,
  });
}

export function analyzePageSpeedInsights(input: {
  url: string;
  strategies?: Array<"mobile" | "desktop">;
}) {
  return apiRequest("/psi/analyze", {
    method: "POST",
    body: JSON.stringify(input),
    schema: PsiAnalyzeDataSchema,
  });
}

export function queueProjectGscSync(projectId: string, input: { startDate?: string; endDate?: string } = {}) {
  return apiRequest(`/projects/${encodeURIComponent(projectId)}/gsc-sync`, {
    method: "POST",
    body: JSON.stringify(input),
    schema: GscSyncQueuedDataSchema,
  });
}

export function fetchProjectGscSnapshots(projectId: string, limit = 50) {
  return apiRequest(`/projects/${encodeURIComponent(projectId)}/gsc-snapshots?limit=${limit}`, {
    schema: GscSnapshotListDataSchema,
  });
}
