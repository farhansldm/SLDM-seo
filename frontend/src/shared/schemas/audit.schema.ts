import { z } from "zod";

export const AuditSeveritySchema = z.enum(["critical", "high", "medium", "low", "info"]);
export const AuditIssueStatusSchema = z.enum(["open", "resolved", "pass"]);
export const AuditRunStatusSchema = z.enum(["queued", "running", "completed", "failed"]);
export const ExportFormatSchema = z.enum(["csv", "html", "pdf"]);

export const AuditIssueSchema = z.object({
  id: z.string().min(1),
  pageId: z.string().optional(),
  checkType: z.string().min(1),
  severity: AuditSeveritySchema,
  status: AuditIssueStatusSchema,
  description: z.string(),
  recommendation: z.string(),
});

export const JobProgressSchema = z.object({
  id: z.string().min(1),
  status: z.enum(["pending", "processing", "completed", "failed", "dead"]),
  progressPct: z.number().int().min(0).max(100),
  progressMessage: z.string(),
  attempts: z.number().int().nonnegative(),
});

export const AuditChecksCountSchema = z.object({
  total: z.number().int().nonnegative(),
  critical: z.number().int().nonnegative(),
  high: z.number().int().nonnegative(),
  medium: z.number().int().nonnegative(),
  low: z.number().int().nonnegative(),
  resolved: z.number().int().nonnegative().optional().default(0),
});

export const CrawledPageSchema = z.object({
  id: z.string().min(1),
  url: z.string().min(1),
  finalUrl: z.string().nullable().optional(),
  redirectHops: z.number().int().nonnegative().optional().default(0),
  statusCode: z.number().int().nonnegative(),
  title: z.string().nullable(),
  titlePixelWidth: z.number().int().nonnegative(),
  metaDescription: z.string().nullable(),
  metaPixelWidth: z.number().int().nonnegative(),
  h1: z.string().nullable(),
  canonicalUrl: z.string().nullable().optional(),
  canonicalStatus: z.string().optional(),
  hreflang: z.array(z.object({ hreflang: z.string(), href: z.string() })).optional().default([]),
  isIndexable: z.boolean().optional().default(true),
  isClientRendered: z.boolean().optional().default(false),
  wordCount: z.number().int().nonnegative(),
  textHtmlRatio: z.number().nonnegative().optional().default(0),
  loadTimeMs: z.number().int().nonnegative(),
  internalLinksCount: z.number().int().nonnegative().optional().default(0),
  externalLinksCount: z.number().int().nonnegative().optional().default(0),
  imagesTotal: z.number().int().nonnegative().optional().default(0),
  imagesMissingAlt: z.number().int().nonnegative().optional().default(0),
  schemaTypes: z.array(z.string()).optional().default([]),
  jsonLdErrors: z.array(z.string()).optional().default([]),
  openGraphComplete: z.boolean().optional().default(false),
  contentHash: z.string().optional().default(""),
  signals: z.object({ isClientRendered: z.boolean().optional() }).optional(),
  checks: z.array(AuditIssueSchema).default([]),
  crawledAt: z.string().optional(),
});

export const AuditRunSchema = z.object({
  id: z.string().min(1),
  workspaceId: z.string().min(1),
  projectId: z.string().min(1),
  domain: z.string().optional(),
  projectName: z.string().optional(),
  jobId: z.string().nullable().optional(),
  status: AuditRunStatusSchema,
  source: z.string().optional().default("live"),
  score: z.number().int().min(0).max(100).nullable(),
  healthScore: z.number().int().min(0).max(100).nullable().optional(),
  totalUrls: z.number().int().nonnegative(),
  totalPages: z.number().int().nonnegative().optional(),
  pagesCrawled: z.number().int().nonnegative().optional().default(0),
  checks: AuditChecksCountSchema,
  diagnostics: z.record(z.string(), z.unknown()).nullable().optional(),
  errorMessage: z.string().nullable().optional(),
  startedAt: z.string().nullable().optional(),
  completedAt: z.string().nullable().optional(),
  createdAt: z.string(),
  job: JobProgressSchema.nullable().optional(),
  crawledUrls: z.array(CrawledPageSchema).optional(),
});

export const AuditRunListDataSchema = z.object({
  runs: z.array(AuditRunSchema),
});

export const AuditRunDetailDataSchema = z.object({
  run: AuditRunSchema,
  crawlRun: AuditRunSchema.optional(),
  crawledUrls: z.array(CrawledPageSchema).default([]),
  pages: z.array(CrawledPageSchema).optional(),
  summary: z.object({
    score: z.number().int().min(0).max(100).nullable(),
    checks: AuditChecksCountSchema,
  }),
  comparison: z.object({
    scoreDelta: z.number(),
    issueDelta: z.number(),
    criticalDelta: z.number(),
  }).nullable().optional(),
  job: JobProgressSchema.nullable().optional(),
  pagination: z.object({
    page: z.number().int().positive(),
    limit: z.number().int().positive(),
    totalItems: z.number().int().nonnegative(),
    totalPages: z.number().int().positive(),
  }).optional(),
});

export const TriggerAuditResponseDataSchema = z.object({
  queued: z.boolean().default(true),
  job: JobProgressSchema.optional(),
  crawlRun: AuditRunSchema,
  run: AuditRunSchema.optional(),
  summary: z.object({
    score: z.number().int().min(0).max(100).nullable(),
    checks: AuditChecksCountSchema,
  }).optional(),
});

export const AuditExportRecordSchema = z.object({
  id: z.string().min(1),
  auditRunId: z.string().min(1),
  projectId: z.string().min(1),
  format: ExportFormatSchema,
  fileName: z.string().min(1),
  mimeType: z.string().min(1),
  byteSize: z.number().int().nonnegative(),
  downloadUrl: z.string().min(1),
  createdAt: z.string(),
});

export const AuditExportDataSchema = z.object({
  export: AuditExportRecordSchema,
});
