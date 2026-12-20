import { z } from "zod";

export const SearchIntentSchema = z.enum(["informational", "commercial", "transactional", "navigational"]);

export const MonthlyTrendSchema = z.object({
  year: z.number().int(),
  month: z.number().int().min(1).max(12),
  searchVolume: z.number().int().nonnegative(),
});

export const SerpResultItemSchema = z.object({
  rank: z.number().int().positive(),
  url: z.string().min(1),
  domain: z.string(),
  title: z.string(),
  description: z.string().optional(),
  referringDomains: z.number().int().nonnegative(),
  domainRank: z.number().nonnegative(),
});

export const KeywordTelemetrySchema = z.object({
  cacheKey: z.string().min(1).optional(),
  keyword: z.string().min(1),
  locationCode: z.number().int().positive(),
  languageCode: z.string().min(2),
  searchVolume: z.number().int().nonnegative().nullable(),
  cpc: z.number().nonnegative().nullable(),
  competition: z.number().min(0).max(1).nullable(),
  kdScore: z.number().int().min(0).max(100).nullable(),
  intent: SearchIntentSchema,
  monthlyTrends: z.array(MonthlyTrendSchema).default([]),
  topSerp: z.array(SerpResultItemSchema).default([]),
  sourceProvider: z.string().default("dataforseo"),
  fetchedAt: z.string().optional(),
  expiresAt: z.string().optional(),
  cacheHit: z.boolean().optional(),
  kdBreakdown: z.object({
    logScaledRefDomains: z.number().nonnegative(),
    normalizedDomainRank: z.number().nonnegative(),
    exactTitleMatchRatio: z.number().nonnegative(),
    homepageDominanceRatio: z.number().nonnegative(),
    analyzedSerpCount: z.number().int().nonnegative(),
  }).optional(),
});

export const KeywordResearchRequestSchema = z.object({
  keywords: z.array(z.string().min(1)).min(1).max(50),
  locationCode: z.number().int().positive().default(2036),
  languageCode: z.string().min(2).max(10).default("en"),
  includeLiveSerp: z.boolean().default(true),
});

export const KeywordResearchDataSchema = z.object({
  keywords: z.array(KeywordTelemetrySchema),
  cacheHits: z.number().int().nonnegative(),
  apiCalls: z.number().int().nonnegative(),
});

export const KeywordIdeasDataSchema = z.object({
  seed: z.string().min(1),
  locationCode: z.number().int().positive(),
  languageCode: z.string().min(2),
  ideas: z.array(KeywordTelemetrySchema),
  apiCalls: z.number().int().nonnegative(),
});

export const GapEntitySchema = z.object({
  term: z.string().min(1),
  competitorCount: z.number().int().positive(),
  outOf: z.number().int().positive(),
});

export const SerpGapAnalysisDataSchema = z.object({
  keyword: z.string().min(1),
  locationCode: z.number().int().positive(),
  languageCode: z.string().min(2),
  competitorsAnalyzed: z.number().int().positive(),
  wordCountBenchmarks: z.object({
    p25: z.number().int().nonnegative(),
    median: z.number().int().nonnegative(),
    p75: z.number().int().nonnegative(),
    recommendedMin: z.number().int().nonnegative(),
    recommendedMax: z.number().int().nonnegative(),
    targetWordCount: z.number().int().nonnegative().nullable(),
    assessment: z.enum(["under_iqr", "within_iqr", "above_iqr", "no_target_url"]),
  }),
  structureBenchmarks: z.object({
    medianHeadingDepth: z.number().int().nonnegative(),
    targetHeadingDepth: z.number().int().nonnegative().nullable(),
    medianInternalLinks: z.number().int().nonnegative(),
    targetInternalLinks: z.number().int().nonnegative().nullable(),
    internalLinkRatio: z.number().nonnegative().nullable(),
  }),
  dominant_page_format: z.string().min(1),
  dominantPageFormat: z.string().min(1),
  recommendedSchemaTypes: z.array(z.string()),
  missing_schema_types: z.array(z.string()),
  missingSchemaTypes: z.array(z.string()),
  must_cover_entities: z.array(GapEntitySchema),
  mustCoverEntities: z.array(GapEntitySchema),
  coveredEntities: z.array(GapEntitySchema),
});

export const PsiStrategyReportSchema = z.object({
  strategy: z.enum(["mobile", "desktop"]),
  crux: z.object({
    overallCategory: z.string(),
    lcpMs: z.number().int().nullable(),
    inpMs: z.number().int().nullable(),
    cls: z.number().nullable(),
  }),
  lighthouse: z.object({
    performanceScore: z.number().int().min(0).max(100).nullable(),
    seoScore: z.number().int().min(0).max(100).nullable(),
    accessibilityScore: z.number().int().min(0).max(100).nullable(),
    bestPracticesScore: z.number().int().min(0).max(100).nullable(),
    fcpMs: z.number().int().nullable(),
    lcpMs: z.number().int().nullable(),
    tbtMs: z.number().int().nullable(),
    cls: z.number().nullable(),
  }),
  opportunities: z.array(z.object({
    id: z.string(),
    title: z.string(),
    savingsMs: z.number().int().nonnegative(),
    savingsBytes: z.number().int().nonnegative(),
  })),
});

export const PsiAnalyzeDataSchema = z.object({
  url: z.string().min(1),
  analyzedAt: z.string(),
  strategies: z.object({
    mobile: PsiStrategyReportSchema.optional(),
    desktop: PsiStrategyReportSchema.optional(),
  }),
});

export const GscSyncQueuedDataSchema = z.object({
  queued: z.literal(true),
  projectId: z.string().min(1),
  startDate: z.string(),
  endDate: z.string(),
  job: z.object({
    id: z.string().min(1),
    status: z.string(),
    progressPct: z.number().int().min(0).max(100),
    progressMessage: z.string(),
  }),
});

export const GscSnapshotListDataSchema = z.object({
  snapshots: z.array(z.object({
    id: z.string().min(1),
    snapshotDate: z.string(),
    pageUrl: z.string(),
    queryText: z.string(),
    clicks: z.number().int().nonnegative(),
    impressions: z.number().int().nonnegative(),
    ctr: z.number().min(0).max(1),
    avgPosition: z.number().nonnegative(),
    source: z.string(),
    syncedAt: z.string(),
  })),
});
