import { z } from "zod";

export const AgentTaskTypeSchema = z.enum([
  "content_brief",
  "meta_optimization",
  "schema_generation",
  "keyword_expansion",
  "audit_remediation",
  "ranking_explanation",
]);

export const TeamFeedbackActionSchema = z.enum(["approved", "edited", "rejected", "applied_live"]);
export const RuleApprovalStatusSchema = z.enum(["active", "pending_lead_review", "archived"]);

export const CriticGateResultSchema = z.object({
  passed: z.boolean(),
  details: z.string(),
});

export const CriticFailureSchema = z.object({
  gate: z.string(),
  code: z.string(),
  message: z.string(),
});

export const CriticReportSchema = z.object({
  score: z.number().int().min(0).max(100),
  passed: z.boolean(),
  gates: z.record(z.string(), CriticGateResultSchema),
  failures: z.array(CriticFailureSchema),
  metrics: z.object({
    titlePixelWidth: z.number().int().nonnegative(),
    metaPixelWidth: z.number().int().nonnegative(),
    entityCoverageRatio: z.number().min(0).max(1),
    keywordDensityPct: z.number().nonnegative(),
    wordCount: z.number().int().nonnegative(),
  }),
});

export const AgentEpisodeSchema = z.object({
  id: z.string().min(1),
  workspaceId: z.string().min(1),
  projectId: z.string().min(1),
  taskType: AgentTaskTypeSchema,
  targetUrl: z.string().nullable().optional(),
  primaryKeyword: z.string(),
  industryTag: z.string(),
  retrievedRuleIds: z.array(z.string()).default([]),
  output: z.record(z.string(), z.unknown()),
  criticScore: z.number().int().min(0).max(100),
  criticPassed: z.boolean(),
  criticReport: CriticReportSchema,
  repairAttempts: z.number().int().min(0).max(2),
  teamStatus: z.enum(["pending_review", "approved", "edited", "rejected", "applied_live"]),
  appliedAt: z.string().nullable().optional(),
  rewardScore: z.number().min(-10).max(10).nullable().optional(),
  modelUsed: z.string(),
  durationMs: z.number().int().nonnegative(),
  createdAt: z.string(),
});

export const GenerateEpisodeRequestSchema = z.object({
  projectId: z.string().min(1),
  taskType: AgentTaskTypeSchema.default("content_brief"),
  primaryKeyword: z.string().max(255).optional().default(""),
  targetUrl: z.string().max(1024).nullable().optional(),
  industryTag: z.string().max(64).optional(),
  instructions: z.string().max(4000).optional().default(""),
  serpContext: z.record(z.string(), z.unknown()).optional(),
});

export const GenerateEpisodeDataSchema = z.object({
  episode: AgentEpisodeSchema,
});

export const AgentEpisodeListDataSchema = z.object({
  episodes: z.array(AgentEpisodeSchema),
});

export const SubmitFeedbackRequestSchema = z.object({
  action: TeamFeedbackActionSchema,
  reasonCode: z.string().max(64).nullable().optional(),
  reviewerNotes: z.string().max(2000).nullable().optional(),
  correctedOutput: z.record(z.string(), z.unknown()).nullable().optional(),
});

export const FeedbackResultDataSchema = z.object({
  feedbackId: z.string().min(1),
  episodeId: z.string().min(1),
  teamStatus: TeamFeedbackActionSchema,
  createdAt: z.string(),
});

export const LearnedRuleSchema = z.object({
  id: z.string().min(1),
  sourceEpisodeId: z.string().nullable().optional(),
  taskType: z.string().min(1),
  industryTag: z.string().min(1),
  ruleTitle: z.string().min(1),
  ruleText: z.string().min(1),
  badSnippet: z.string().nullable().optional(),
  goodSnippet: z.string().nullable().optional(),
  embeddingDims: z.number().int().nonnegative(),
  confidenceWeight: z.number().nonnegative(),
  winCount: z.number().int().nonnegative(),
  lossCount: z.number().int().nonnegative(),
  approvalStatus: RuleApprovalStatusSchema,
  approvedBy: z.string().nullable().optional(),
  lastReinforcedAt: z.string().nullable().optional(),
  createdAt: z.string(),
});

export const LearnedRuleListDataSchema = z.object({
  rules: z.array(LearnedRuleSchema),
});

export const ModeratedRuleDataSchema = z.object({
  id: z.string().min(1),
  approvalStatus: RuleApprovalStatusSchema,
  approvedBy: z.string().min(1),
});

export const CalibratedIndustryWeightSchema = z.object({
  industryTag: z.string().min(1),
  weightRefDomains: z.number().min(0).max(1),
  weightDomainRank: z.number().min(0).max(1),
  weightExactTitle: z.number().min(0).max(1),
  weightHomepage: z.number().min(0).max(1),
  weightContentLength: z.number().min(0).max(1),
  weightEntityCoverage: z.number().min(0).max(1),
  weightSchemaPresence: z.number().min(0).max(1),
  spearmanRho: z.number().nullable(),
  sampleSize: z.number().int().nonnegative(),
  calibratedAt: z.string().nullable(),
});

export const AgentAnalyticsDataSchema = z.object({
  episodes: z.object({
    total: z.number().int().nonnegative(),
    approved: z.number().int().nonnegative(),
    edited: z.number().int().nonnegative(),
    rejected: z.number().int().nonnegative(),
    approvalRatePct: z.number().min(0).max(100),
    avgCriticScore: z.number().min(0).max(100),
    avgRewardScore: z.number().nullable(),
  }),
  rules: z.object({
    active: z.number().int().nonnegative(),
    pendingLeadReview: z.number().int().nonnegative(),
    archived: z.number().int().nonnegative(),
    totalWins: z.number().int().nonnegative(),
    totalLosses: z.number().int().nonnegative(),
  }),
  calibratedWeights: z.array(CalibratedIndustryWeightSchema),
});

export type CriticGateResult = z.infer<typeof CriticGateResultSchema>;
export type AgentEpisode = z.infer<typeof AgentEpisodeSchema>;
export type LearnedRule = z.infer<typeof LearnedRuleSchema>;
export type AgentAnalyticsData = z.infer<typeof AgentAnalyticsDataSchema>;
