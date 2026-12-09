import { createElement } from "react";
import { renderToStaticMarkup } from "react-dom/server";
import { describe, expect, it } from "vitest";

import {
  createApiEnvelopeSchema,
  HealthDataSchema,
} from "../../frontend/src/shared/schemas/apiEnvelope.schema.ts";
import {
  AuthTokenDataSchema,
  InviteMemberRequestSchema,
  LoginRequestSchema,
  RoleSchema,
} from "../../frontend/src/shared/schemas/auth.schema.ts";
import {
  AuditExportDataSchema,
  AuditRunDetailDataSchema,
  TriggerAuditResponseDataSchema,
} from "../../frontend/src/shared/schemas/audit.schema.ts";
import {
  GscSyncQueuedDataSchema,
  KeywordResearchDataSchema,
  PsiAnalyzeDataSchema,
  SerpGapAnalysisDataSchema,
} from "../../frontend/src/shared/schemas/telemetry.schema.ts";
import {
  CreateProjectRequestSchema,
  ProjectSchema,
} from "../../frontend/src/shared/schemas/project.schema.ts";
import {
  AgentAnalyticsDataSchema,
  AgentEpisodeListDataSchema,
  FeedbackResultDataSchema,
  GenerateEpisodeDataSchema,
  GenerateEpisodeRequestSchema,
  LearnedRuleListDataSchema,
  ModeratedRuleDataSchema,
  SubmitFeedbackRequestSchema,
} from "../../frontend/src/shared/schemas/agent.schema.ts";
import { VirtualizedDataTable } from "../../frontend/src/components/ui/VirtualizedDataTable.tsx";
import { REJECT_REASON_CHIPS } from "../../frontend/src/features/agent/RecommendationCard.tsx";

describe("Phase 2 Zod API contracts", () => {
  it("validates only the 4 company RBAC roles", () => {
    for (const role of ["admin", "seo_lead", "analyst", "content_writer"]) {
      expect(RoleSchema.safeParse(role).success).toBe(true);
    }
    expect(RoleSchema.safeParse("client").success).toBe(false);
    expect(RoleSchema.safeParse("manager").success).toBe(false);
  });

  it("validates login requests and auth token envelopes", () => {
    expect(
      LoginRequestSchema.safeParse({
        email: "admin@sldm.com",
        password: "StrongPassword123",
      }).success,
    ).toBe(true);

    expect(
      LoginRequestSchema.safeParse({
        email: "not-an-email",
        password: "",
      }).success,
    ).toBe(false);

    const envelope = createApiEnvelopeSchema(AuthTokenDataSchema);
    const parsed = envelope.safeParse({
      ok: true,
      requestId: "req-123",
      error: null,
      data: {
        accessToken: "header.payload.sig",
        expiresIn: 900,
        user: {
          id: "01JABCDEF",
          email: "admin@sldm.com",
          fullName: "System Admin",
          role: "admin",
          workspaceId: "01JWS",
        },
        workspace: {
          id: "01JWS",
          name: "SLDM Company",
          defaultCountryCode: "AU",
          defaultLocationCode: 2036,
        },
      },
    });
    expect(parsed.success).toBe(true);
  });

  it("validates team invite requests with strict password length and company role", () => {
    expect(
      InviteMemberRequestSchema.safeParse({
        email: "lead@sldm.com",
        fullName: "Fareha Lead",
        password: "Password123!",
        role: "seo_lead",
      }).success,
    ).toBe(true);

    expect(
      InviteMemberRequestSchema.safeParse({
        email: "lead@sldm.com",
        fullName: "F",
        password: "short",
        role: "seo_lead",
      }).success,
    ).toBe(false);
  });

  it("validates project records, creation payloads, and error envelopes", () => {
    expect(
      CreateProjectRequestSchema.safeParse({
        domain: "rrcw.com.au",
        name: "RRCW",
        industryTag: "automotive",
        primaryCountry: "Australia",
        preferredLocale: "en-AU",
        targetLocationCode: 2036,
        targetLanguageCode: "en",
        status: "active",
      }).success,
    ).toBe(true);

    expect(
      ProjectSchema.safeParse({
        id: "01JPROJ",
        workspaceId: "01JWS",
        domain: "rrcw.com.au",
        name: "RRCW",
        industryTag: "automotive",
        cms: "WordPress",
        primaryCountry: "Australia",
        preferredLocale: "en-AU",
        targetLocationCode: 2036,
        targetLanguageCode: "en",
        targetLocations: ["Australia"],
        targetSearchEngines: ["google"],
        status: "active",
        seoScore: 88,
        createdAt: "2026-12-09T00:00:00Z",
      }).success,
    ).toBe(true);

    const errEnvelope = createApiEnvelopeSchema(HealthDataSchema).safeParse({
      ok: false,
      requestId: "req-401",
      data: null,
      error: {
        code: "rate_limited",
        message: "Too many failed login attempts.",
      },
    });
    expect(errEnvelope.success).toBe(true);
  });

  it("validates Phase 3 audit triggers, paginated crawl details, and export metadata", () => {
    expect(
      TriggerAuditResponseDataSchema.safeParse({
        queued: true,
        job: {
          id: "job-1",
          status: "pending",
          progressPct: 0,
          progressMessage: "Queued for worker execution",
          attempts: 0,
        },
        crawlRun: {
          id: "run-1",
          workspaceId: "ws-1",
          projectId: "proj-1",
          status: "queued",
          score: null,
          totalUrls: 0,
          checks: { total: 0, critical: 0, high: 0, medium: 0, low: 0, resolved: 0 },
          createdAt: "2026-12-09T00:00:00Z",
        },
      }).success,
    ).toBe(true);

    expect(
      AuditRunDetailDataSchema.safeParse({
        run: {
          id: "run-1",
          workspaceId: "ws-1",
          projectId: "proj-1",
          status: "completed",
          score: 84,
          totalUrls: 1,
          checks: { total: 1, critical: 0, high: 1, medium: 0, low: 0, resolved: 0 },
          createdAt: "2026-12-09T00:00:00Z",
        },
        crawledUrls: [
          {
            id: "page-1",
            url: "https://rrcw.com.au/",
            statusCode: 200,
            title: "RR Car Wash Parramatta",
            titlePixelWidth: 420,
            metaDescription: "Car wash & detailing",
            metaPixelWidth: 510,
            h1: "RR Car Wash",
            canonicalStatus: "self",
            isClientRendered: false,
            wordCount: 410,
            loadTimeMs: 280,
            schemaTypes: ["AutoWash"],
            checks: [
              {
                id: "iss-1",
                pageId: "page-1",
                checkType: "image_alt_issue",
                severity: "high",
                status: "open",
                description: "1 image missing alt",
                recommendation: "Add descriptive alt text",
              },
            ],
          },
        ],
        summary: {
          score: 84,
          checks: { total: 1, critical: 0, high: 1, medium: 0, low: 0, resolved: 0 },
        },
        pagination: { page: 1, limit: 25, totalItems: 1, totalPages: 1 },
      }).success,
    ).toBe(true);

    expect(
      AuditExportDataSchema.safeParse({
        export: {
          id: "exp-1",
          auditRunId: "run-1",
          projectId: "proj-1",
          format: "csv",
          fileName: "audit-rrcw.com.au-run-1.csv",
          mimeType: "text/csv; charset=utf-8",
          byteSize: 1024,
          downloadUrl: "/api/exports/exp-1",
          createdAt: "2026-12-09T00:00:00Z",
        },
      }).success,
    ).toBe(true);
  });

  it("validates Phase 4 keyword telemetry, SERP gap IQR, PSI, and GSC sync contracts", () => {
    expect(
      KeywordResearchDataSchema.safeParse({
        keywords: [
          {
            cacheKey: "abc123",
            keyword: "ceramic coating parramatta",
            locationCode: 2036,
            languageCode: "en",
            searchVolume: 1900,
            cpc: 6.45,
            competition: 0.72,
            kdScore: 48,
            intent: "commercial",
            monthlyTrends: [{ year: 2026, month: 11, searchVolume: 2100 }],
            topSerp: [
              {
                rank: 1,
                url: "https://comp1.example/ceramic",
                domain: "comp1.example",
                title: "Ceramic Coating Parramatta",
                referringDomains: 45,
                domainRank: 58,
              },
            ],
            cacheHit: true,
          },
        ],
        cacheHits: 1,
        apiCalls: 0,
      }).success,
    ).toBe(true);

    expect(
      SerpGapAnalysisDataSchema.safeParse({
        keyword: "ceramic coating parramatta",
        locationCode: 2036,
        languageCode: "en",
        competitorsAnalyzed: 5,
        wordCountBenchmarks: {
          p25: 1100,
          median: 1400,
          p75: 1800,
          recommendedMin: 1100,
          recommendedMax: 1800,
          targetWordCount: 400,
          assessment: "under_iqr",
        },
        structureBenchmarks: {
          medianHeadingDepth: 8,
          targetHeadingDepth: 2,
          medianInternalLinks: 12,
          targetInternalLinks: 3,
          internalLinkRatio: 0.25,
        },
        dominant_page_format: "guide_or_article",
        dominantPageFormat: "guide_or_article",
        recommendedSchemaTypes: ["Article", "FAQPage"],
        missing_schema_types: ["FAQPage"],
        missingSchemaTypes: ["FAQPage"],
        must_cover_entities: [{ term: "hydrophobic sealant", competitorCount: 4, outOf: 5 }],
        mustCoverEntities: [{ term: "hydrophobic sealant", competitorCount: 4, outOf: 5 }],
        coveredEntities: [],
      }).success,
    ).toBe(true);

    expect(
      PsiAnalyzeDataSchema.safeParse({
        url: "https://rrcw.com.au/",
        analyzedAt: "2026-12-09T00:00:00Z",
        strategies: {
          mobile: {
            strategy: "mobile",
            crux: { overallCategory: "FAST", lcpMs: 1850, inpMs: 120, cls: 0.04 },
            lighthouse: {
              performanceScore: 91,
              seoScore: 98,
              accessibilityScore: 93,
              bestPracticesScore: 96,
              fcpMs: 920,
              lcpMs: 1800,
              tbtMs: 85,
              cls: 0.04,
            },
            opportunities: [],
          },
        },
      }).success,
    ).toBe(true);

    expect(
      GscSyncQueuedDataSchema.safeParse({
        queued: true,
        projectId: "proj-1",
        startDate: "2026-11-09",
        endDate: "2026-12-08",
        job: {
          id: "job-1",
          status: "pending",
          progressPct: 0,
          progressMessage: "Queued for worker execution",
        },
      }).success,
    ).toBe(true);
  });
});

describe("Phase 5 Zod self-learning agent contracts", () => {
  it("validates generation request defaults and rejects unknown task types", () => {
    const parsed = GenerateEpisodeRequestSchema.safeParse({
      projectId: "proj-1",
      primaryKeyword: "ceramic coating parramatta",
    });
    expect(parsed.success).toBe(true);
    if (parsed.success) {
      expect(parsed.data.taskType).toBe("content_brief");
    }

    expect(
      GenerateEpisodeRequestSchema.safeParse({
        projectId: "proj-1",
        taskType: "invented_workflow",
      }).success,
    ).toBe(false);
  });

  it("validates episode payloads, critic reports, and repair bounds", () => {
    const episodePayload = {
      id: "ep-1",
      workspaceId: "ws-1",
      projectId: "proj-1",
      taskType: "content_brief",
      targetUrl: "https://rrcw.com.au/ceramic-coating",
      primaryKeyword: "ceramic coating parramatta",
      industryTag: "automotive",
      retrievedRuleIds: ["rule-1"],
      output: { title: "Ceramic Coating Parramatta" },
      criticScore: 100,
      criticPassed: true,
      criticReport: {
        score: 100,
        passed: true,
        gates: {
          pixel_widths: { passed: true, details: "Title 460px, Meta 740px OK." },
        },
        failures: [],
        metrics: {
          titlePixelWidth: 460,
          metaPixelWidth: 740,
          entityCoverageRatio: 1,
          keywordDensityPct: 1.4,
          wordCount: 820,
        },
      },
      repairAttempts: 1,
      teamStatus: "pending_review",
      appliedAt: null,
      rewardScore: null,
      modelUsed: "gemini-4-hydrogen",
      durationMs: 1420,
      createdAt: "2026-12-09 10:00:00",
    };

    expect(GenerateEpisodeDataSchema.safeParse({ episode: episodePayload }).success).toBe(true);
    expect(AgentEpisodeListDataSchema.safeParse({ episodes: [episodePayload] }).success).toBe(true);

    expect(
      GenerateEpisodeDataSchema.safeParse({
        episode: { ...episodePayload, repairAttempts: 3 },
      }).success,
    ).toBe(false);
  });

  it("validates team feedback, learned rule moderation, and analytics envelopes", () => {
    expect(
      SubmitFeedbackRequestSchema.safeParse({
        action: "edited",
        reasonCode: "missing_warranty_entity",
        correctedOutput: { title: "Updated SEO Title" },
      }).success,
    ).toBe(true);

    expect(
      FeedbackResultDataSchema.safeParse({
        feedbackId: "fb-1",
        episodeId: "ep-1",
        teamStatus: "applied_live",
        createdAt: "2026-12-09 10:05:00",
      }).success,
    ).toBe(true);

    expect(
      LearnedRuleListDataSchema.safeParse({
        rules: [
          {
            id: "rule-1",
            sourceEpisodeId: "ep-1",
            taskType: "content_brief",
            industryTag: "*",
            ruleTitle: "Include warranty details",
            ruleText: "Always mention warranty length.",
            badSnippet: null,
            goodSnippet: "Backed 5-year warranty",
            embeddingDims: 768,
            confidenceWeight: 1.25,
            winCount: 2,
            lossCount: 0,
            approvalStatus: "pending_lead_review",
            approvedBy: null,
            lastReinforcedAt: "2026-12-09 03:00:00",
            createdAt: "2026-12-09 03:00:00",
          },
        ],
      }).success,
    ).toBe(true);

    expect(
      ModeratedRuleDataSchema.safeParse({
        id: "rule-1",
        approvalStatus: "active",
        approvedBy: "lead-1",
      }).success,
    ).toBe(true);

    expect(
      AgentAnalyticsDataSchema.safeParse({
        episodes: {
          total: 12,
          approved: 9,
          edited: 2,
          rejected: 1,
          approvalRatePct: 75.0,
          avgCriticScore: 95.5,
          avgRewardScore: 4.2,
        },
        rules: {
          active: 6,
          pendingLeadReview: 1,
          archived: 0,
          totalWins: 8,
          totalLosses: 1,
        },
        calibratedWeights: [
          {
            industryTag: "automotive",
            weightRefDomains: 0.41,
            weightDomainRank: 0.27,
            weightExactTitle: 0.16,
            weightHomepage: 0.16,
            weightContentLength: 0.22,
            weightEntityCoverage: 0.28,
            weightSchemaPresence: 0.14,
            spearmanRho: 0.78,
            sampleSize: 30,
            calibratedAt: "2026-12-09 02:00:00",
          },
        ],
      }).success,
    ).toBe(true);
  });
});

describe("Phase 6 virtualization, health telemetry & agent reject chips", () => {
  it("validates enhanced /api/health schema with storage and cron heartbeat fields", () => {
    const res = HealthDataSchema.safeParse({
      status: "degraded",
      db: "ok",
      phase: 6,
      runtime: "php-8.3.0",
      storage: { exportsWritable: true, logsWritable: true },
      cron: {
        serviceKey: "cron_queue_worker",
        healthy: false,
        lastRanAt: "2026-12-09 10:00:00",
        ageSeconds: 245,
        maxAllowedSeconds: 180,
      },
      warnings: ["cPanel cron worker heartbeat is stale (245s ago; max 180s)."],
      timestamp: "2026-12-09T10:04:05+00:00",
    });
    expect(res.success).toBe(true);
  });

  it("includes all 6 1-click reject reason chips on RecommendationCard", () => {
    const ids = REJECT_REASON_CHIPS.map((c) => c.id);
    expect(ids).toEqual([
      "wrong_search_intent",
      "inaccurate_metric",
      "keyword_stuffed",
      "missed_serp_competitor_angle",
      "invalid_technical_fix",
      "brand_tone_mismatch",
    ]);
  });

  it("virtualizes 50,000 rows via TanStack Table + Virtual without rendering all DOM rows", () => {
    const rows = Array.from({ length: 50000 }, (_, i) => ({
      id: `row-${i}`,
      keyword: `ceramic coating keyword ${i}`,
      volume: 100 + i,
    }));

    const html = renderToStaticMarkup(
      createElement(VirtualizedDataTable, {
        caption: "50k stress test",
        columns: [
          { key: "keyword", label: "Keyword" },
          { key: "volume", label: "Volume" },
        ],
        rows,
        searchable: true,
        estimateRowHeight: 52,
        maxHeight: 520,
      }),
    );

    expect(html).toContain("50,000 rows");
    const renderedBodyRows = (html.match(/data-index="/g) ?? []).length;
    expect(renderedBodyRows).toBeGreaterThan(0);
    expect(renderedBodyRows).toBeLessThan(60);
  });
});
