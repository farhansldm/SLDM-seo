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
  CreateProjectRequestSchema,
  ProjectSchema,
} from "../../frontend/src/shared/schemas/project.schema.ts";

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
});
