import { apiRequest } from "../../lib/apiClient.ts";
import {
  AgentAnalyticsDataSchema,
  AgentEpisodeListDataSchema,
  FeedbackResultDataSchema,
  GenerateEpisodeDataSchema,
  GenerateEpisodeRequestSchema,
  LearnedRuleListDataSchema,
  ModeratedRuleDataSchema,
  SubmitFeedbackRequestSchema,
} from "../../shared/schemas/agent.schema.ts";
import type { z } from "zod";

export function generateAgentEpisode(input: z.input<typeof GenerateEpisodeRequestSchema>) {
  const payload = GenerateEpisodeRequestSchema.parse(input);
  return apiRequest("/agent/generate", {
    method: "POST",
    body: JSON.stringify(payload),
    schema: GenerateEpisodeDataSchema,
  });
}

export function fetchAgentEpisodes(params: { projectId?: string; status?: string; limit?: number } = {}) {
  const qs = new URLSearchParams();
  if (params.projectId) qs.set("projectId", params.projectId);
  if (params.status) qs.set("status", params.status);
  if (params.limit) qs.set("limit", String(params.limit));
  const query = qs.toString();
  return apiRequest(`/agent/episodes${query ? `?${query}` : ""}`, {
    schema: AgentEpisodeListDataSchema,
  });
}

export function submitEpisodeFeedback(
  episodeId: string,
  input: z.input<typeof SubmitFeedbackRequestSchema>,
) {
  const payload = SubmitFeedbackRequestSchema.parse(input);
  return apiRequest(`/agent/episodes/${encodeURIComponent(episodeId)}/feedback`, {
    method: "POST",
    body: JSON.stringify(payload),
    schema: FeedbackResultDataSchema,
  });
}

export function fetchLearnedRules(params: { status?: string; taskType?: string; industry?: string } = {}) {
  const qs = new URLSearchParams();
  if (params.status) qs.set("status", params.status);
  if (params.taskType) qs.set("taskType", params.taskType);
  if (params.industry) qs.set("industry", params.industry);
  const query = qs.toString();
  return apiRequest(`/agent/rules${query ? `?${query}` : ""}`, {
    schema: LearnedRuleListDataSchema,
  });
}

export function moderateLearnedRule(
  ruleId: string,
  approvalStatus: "active" | "pending_lead_review" | "archived",
) {
  return apiRequest(`/agent/rules/${encodeURIComponent(ruleId)}`, {
    method: "PATCH",
    body: JSON.stringify({ approvalStatus }),
    schema: ModeratedRuleDataSchema,
  });
}

export function fetchAgentAnalytics() {
  return apiRequest("/agent/analytics", {
    schema: AgentAnalyticsDataSchema,
  });
}
