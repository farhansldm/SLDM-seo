# SLDM-seo Legacy Logic & Domain Migration Inventory

**Captured prior to Phase 1 removal of `prisma/`, `supabase/`, and `server/`**  
**Baseline Git Commit:** `b6d4861`

---

## 1. Domain & Database Models (`prisma/schema.prisma` — 44 Models)

| Model | Key Fields & Types | Relations / Indexes / Constraints | Target Phase Mapping |
| :--- | :--- | :--- | :--- |
| `RoleName` enum | `admin`, `manager`, `employee`, `client` | Mapped via `Role.name` | Phase 2 (`workspace_members.role` + client portal role preservation) |
| `Agency` | `id`, `name`, `whiteLabelLogoUrl`, `createdAt` | Has many `User`, `Client`, `Competitor`, `Alert`, `ReportTemplate`, `TaskTemplate`, `DataSource` | Phase 2 (`workspaces`) |
| `Role` | `id` (auto int), `name` (`RoleName` unique) | Referenced by `User.roleId` | Phase 2 (`workspace_members.role`) |
| `User` | `id`, `agencyId`, `roleId`, `email` (unique), `supabaseAuthId` (unique), `fullName`, `isActive`, `emailVerifiedAt`, `clientId`, `createdAt`, `updatedAt` | `@@index([agencyId])` | Phase 2 (`users` + `workspace_members`) |
| `Client` | `id`, `agencyId`, `companyName`, `status`, `retainerAmount` (Decimal 10,2), `retainerCycle`, `onboardedAt`, `createdAt` | `@@index([agencyId])`; cascades to contacts, assignments, notes, websites, tasks, reports | Phase 2/5 delivery schema (`clients`) |
| `ClientContact` | `id`, `clientId`, `name`, `email`, `phone`, `roleTitle`, `isPrimary` | `@@index([clientId])` | Phase 2/5 delivery schema (`client_contacts`) |
| `ClientAssignment` | `id`, `clientId`, `userId`, `assignedAt` | `@@unique([clientId, userId])` | Phase 2 (`client_assignments`) |
| `ClientNote` | `id`, `clientId`, `authorId`, `note`, `createdAt` | Internal-only notes (`@@index([clientId])`) | Phase 2/5 (`client_notes`) |
| `Website` | `id`, `clientId`, `domain`, `status`, `seoScore` (Int), `lastAuditAt`, `cms`, `businessCategory`, `targetLocations` (Json), `targetSearchEngines` (Json), `preferredLocale`, `primaryCountry`, `isMock` | `@@unique([clientId, domain])` | Phase 2 (`projects` + SEO settings columns) |
| `Competitor` | `id`, `agencyId`, `clientId`, `websiteId`, `domain`, `name`, `notes`, `priority`, `source` (`manual`) | `CompetitorKeyword`, `CompetitorPage`, `CompetitorBacklink` | Phase 4 (`competitors` + manual watchlist tracking) |
| `CompetitorKeyword` / `CompetitorPage` / `CompetitorBacklink` | Ranking position, volume, difficulty, traffic, DA, anchor, dofollow, `source` | Owned by `competitorId` | Phase 4 telemetry cache / competitor comparison |
| `KeywordGroup` & `Keyword` | `id`, `websiteId`, `groupId`, `keyword`, `searchVolume`, `difficulty`, `cpc` (10,2), `intent`, `device`, `location`, `language`, `targetPage`, `status`, `source` | `KeywordRanking[]`, `SerpSnapshot[]` | Phase 4 (`tracked_keywords`, `keyword_groups`, `keyword_metrics_cache`) |
| `KeywordRanking` | `id`, `keywordId`, `rankPosition`, `recordedAt`, `source` (`mock`, `csv_import`, etc.) | `@@index([keywordId, recordedAt])` | Phase 4 (`keyword_rankings`) |
| `SerpSnapshot` & `SerpFeature` | `recordedAt`, `location`, `device`, `featureType`, `ownedByClient`, `rankingUrl` | SERP feature ownership | Phase 4 (`top_serp_snapshot_json` + SERP tracker) |
| `Backlink` | `id`, `websiteId`, `sourceUrl`, `targetUrl`, `domainAuthority`, `anchorText`, `isDofollow`, `discoveredAt`, `source` | Excludes `source="mock"` unless `website.isMock` | Phase 4 (`backlinks`) |
| `SeoAudit` & `SeoIssue` | Legacy snapshot score (`overallScore`, `runAt`) & `issueType`, `severity`, `affectedUrl`, `resolved` | Superseded by `CrawlRun` / `TechnicalCheck` | Phase 3 (`audit_runs`) |
| `CrawlRun` | `id`, `agencyId`, `clientId`, `websiteId`, `status` (`queued`/`running`/`completed`/`failed`), `startedAt`, `completedAt`, `totalUrls`, `source`, `triggeredBy`, `errorMessage`, `diagnostics` (Json) | Crawled site diagnostics & score snapshot | Phase 3 (`audit_runs`) |
| `CrawledUrl` | `id`, `crawlRunId`, `websiteId`, `url`, `statusCode`, `title`, `metaDescription`, `h1`, `canonicalUrl`, `isIndexable`, `wordCount`, `loadTimeMs`, `depth`, `signals` (Json), `discoveredAt` | `signals` holds `isClientRendered`, `h1Count`, `h2s`, `h3s`, `headingHierarchySkipped`, `hasViewport`, `hasJsonLd`, `schemaTypes`, `missingOpenGraph`, `textToHtmlRatio`, `bodySnippet` | Phase 3 (`crawled_pages`) |
| `TechnicalCheck` | `id`, `crawlRunId`, `crawledUrlId`, `checkType`, `severity` (`critical`/`high`/`medium`/`low`/`info`), `status` (`open`/`resolved`/`pass`), `description`, `recommendation`, `resolvedAt` | Resolution recalculates `Website.seoScore` | Phase 3 (`crawled_pages.issues_json` / `technical_checks`) |
| `PageMetric` | `id`, `websiteId`, `url`, `clicks`, `impressions`, `ctr` (6,4), `avgPosition` (6,2), `organicSessions`, `conversions`, `recordedAt`, `source` | Search Console / GA4 per-page metrics | Phase 4 (`gsc_page_query_snapshots` + CSV page metrics) |
| `Project` / `Task` / `TaskComment` / `TaskAttachment` | `clientId`, `websiteId`, `assignedTo`, `createdBy`, `title`, `category`, `priority`, `status` (`todo`/`in_progress`/`blocked`/`done`/`cancelled`), `deadline`, comments (`isInternal`), URL attachments | Full delivery kanban/list/workload workflow | Phase 2–6 delivery (`tasks`, `task_comments`, `task_attachments`) |
| `Activity` / `Notification` / `Alert` | Audit trail log, per-user notifications (`isRead`), agency/client operational alerts (`alertType`, `severity`, `status`) | Assignment & deadline notifications | Phase 2–6 delivery (`notifications`, `alerts`) |
| `TaskTemplate` / `RecurringTask` | Reusable task checklists & recurring schedules | Optional agency automation | Phase 5+ scheduling |
| `Report` / `ReportTemplate` / `ScheduledReport` | Frozen `reportData` (Json snapshot), `periodStart`, `periodEnd`, `status` (`draft`/`approved`), `pdfUrl`, `approvedBy`, `approvedAt` | Client portal displays `status="approved"` only | Phase 3/6 reporting + `public_html/share.php` |
| `Integration` / `IntegrationSyncLog` / `DataSource` | `provider`, `status`, `credentialsEncrypted`, sync run stats | OAuth/API credentials storage | Phase 4 (`projects.gsc_oauth_tokens_enc` + AES-256-GCM) |
| `ContentCluster` / `ContentBrief` / `ContentCalendarItem` | Cluster topics, briefs, assigned calendar tasks | Grounded content planning | Phase 5 (`agent_episodes`) |
| `AiRequest` | `userId`, `clientId`, `websiteId`, `requestType`, `provider`, `model`, `status`, `reviewStatus` (`pending`/`approved`/`rejected`), `inputPayload`, `outputText`, `outputPayload` (categorized evidence JSON), `durationMs`, `reviewedBy`, `reviewedAt` | Internal review queue before client use | Phase 5 (`agent_episodes` + `team_feedback_ledger`) |
| `PermissionOverride` | `userId`, `permission`, `effect` | Per-user overrides | Phase 2 (`RbacMiddleware`) |

---

## 2. Backend API Endpoint Inventory (`supabase/functions/api/*` & `server/routes/*`)

### Auth & Health
- `GET /health`, `GET /health/ready` — service/DB status check.
- `GET /auth/me` — current authenticated user profile, agency, role, assigned client IDs.
- `POST /auth/bootstrap-agency` — creates initial `Agency` + `admin` `User`.

### Clients, Contacts, Notes & Team
- `GET /clients`, `POST /clients`, `GET /clients/:clientId`, `PATCH /clients/:clientId`, `DELETE /clients/:clientId`
- `POST /clients/:clientId/contacts`, `DELETE /clients/:clientId/contacts/:contactId`
- `POST /clients/:clientId/notes`, `DELETE /clients/:clientId/notes/:noteId` (hidden from `client` role)
- `POST /clients/:clientId/assignments`, `DELETE /clients/:clientId/assignments/:userId`
- `GET /team-members`, `POST /team-members`, `PATCH /team-members/:userId/status`

### Websites, Competitors & CSV Telemetry Imports
- `GET /clients/:clientId/websites`, `POST /clients/:clientId/websites`
- `PATCH /websites/:websiteId`, `DELETE /websites/:websiteId`
- `POST /websites/:websiteId/competitors`, `PATCH /competitors/:competitorId`, `DELETE /competitors/:competitorId`
- `POST /websites/:websiteId/metrics/import` — parses GSC/GA4 CSV (`parseMetricsCsv`) into `PageMetric`.
- `POST /websites/:websiteId/backlinks/import` — parses backlink CSV (`parseBacklinksCsv`) into `Backlink`.
- `POST /competitors/:competitorId/keywords/import` — parses competitor rank CSV (`parseCompetitorKeywordsCsv`).

### SEO Dashboard & Keywords
- `GET /websites/:websiteId/seo-dashboard` (`?summary`, `?traffic-trend`) — returns `kpis`, `freshness`, `trends`, `topPages`, `topKeywords`, `shareOfVoice`, `competitors`, `backlinks`.
- `GET /websites/:websiteId/keywords`, `POST /websites/:websiteId/keywords`, `PATCH /keywords/:keywordId`, `DELETE /keywords/:keywordId`
- `POST /websites/:websiteId/keyword-groups`
- `POST /keywords/research` — `generateHybridKeywordIdeas` (Gemini + baseline local heuristics).
- `POST /websites/:websiteId/keywords/import` — bulk keyword CSV (`parseKeywordCsv`).
- `POST /websites/:websiteId/keywords/import-rankings` — ranking CSV (`parseRankingsCsv`, supports headered & headerless `keyword,position[,date]`, same-day ISO timestamps).
- `POST /websites/:websiteId/keywords/generate-rankings` — sample `mock` test rankings (`30` / `90` days).
- `GET /websites/:websiteId/keywords/export` — CSV download.

### Technical Audits & Crawler
- `GET /websites/:websiteId/audits` — list `CrawlRun` history + comparison delta vs previous run.
- `POST /websites/:websiteId/audits/run` — live crawl up to `12` URLs (`crawlSiteEdge` / `SiteCrawler`), parses `robots.txt` + `<sitemapindex>`/`<urlset>`, scores checks via `evaluateCrawledSite`, syncs `Website.seoScore`.
- `GET /audits/:crawlRunId` — hydrated `CrawlRun`, `CrawledUrl[]`, `TechnicalCheck[]`, and summary counts.
- `PATCH /technical-checks/:checkId/resolution` — toggles `resolved` / `open` and recalculates `Website.seoScore` via `scoreFromChecks`.
- `POST /technical-checks/:checkId/create-task` — converts technical check to a `Task`.

### Tasks, Alerts, Reports & Client Portal
- `GET /tasks`, `GET /tasks/my`, `GET /tasks/workload`, `POST /tasks`, `GET /tasks/:taskId`, `PATCH /tasks/:taskId`, `DELETE /tasks/:taskId`
- `POST /tasks/:taskId/comments`, `POST /tasks/:taskId/attachments`
- `GET /notifications`, `PATCH /notifications/:id/read`, `GET /alerts`, `PATCH /alerts/:id/resolve`
- `GET /reports`, `POST /reports`, `GET /reports/:reportId`, `POST /reports/:reportId/pdf`, `PATCH /reports/:reportId/approve`, `GET /reports/:reportId/download` (valid `%PDF-1.4` generator via `createTextPdf` / `reportPdfService`), `GET /portal/dashboard` (`client` role safe view).

### AI SEO Analyst
- `GET /ai/workflows`, `GET /ai/history`, `GET /ai/history/:requestId`
- `POST /ai/generate` — evidence assembly (`buildEvidenceItems` / `makeEvidence`) + `generateHybridSeoAnalysis` (`gemini-4-hydrogen` via Google Interactions API `v1/interactions` or local deterministic `generateSeoIntelligence`).
- `PATCH /ai/history/:requestId/review` — `approved` / `rejected` (`admin` / `manager` only).

---

## 3. Core SEO Formulas, Rules & Utilities (`shared/`)

1. **Technical Audit Scoring (`shared/seoAuditEngine.js`):**
   - `SEVERITY_WEIGHTS`: `critical: 16`, `high: 9`, `medium: 4`, `low: 1.5`, `info: 0`.
   - `scoreFromChecks(checks)`: starts at `100`, excludes `resolved`, `pass`, and `info` checks; per `checkType`, 1st open check takes `100%` of weight and occurrences `2..8` (`count < 9`) deduct `25%` (`base * 0.25`); clamped `0..100`.
   - **Check Suite (~30 check types):** `crawl_error`, `broken_link`, `redirect_chain`, `redirect`, `missing_title`, `short_title`, `long_title`, `duplicate_title`, `missing_meta_description`, `short_meta_description`, `long_meta_description`, `duplicate_meta_description`, `client_rendered_content` (CSR/SPA detection prevents false `missing_h1` / `thin_content`), `missing_h1`, `multiple_h1`, `heading_hierarchy_gap`, `thin_content` (`<300` words), `low_text_html_ratio` (`<8%` over `>20KB`), `near_duplicate_content` (5-shingle Jaccard similarity), `slow_page` (`>2800ms` low / `>5000ms` medium), `noindex`, `missing_canonical`, `canonical_problem`, `image_alt_issue`, `missing_viewport`, `invalid_structured_data`, `missing_structured_data`, `missing_open_graph`, `mixed_content`, `sitemap_gap`, `robots_block`, plus optional PSI checks (`poor_lcp`, `poor_cls`, `poor_tbt`, `low_lighthouse_seo`).
   - **SSRF Hardening (`shared/ssrf.js`):** blocks private IPv4/IPv6 (`127/8`, `10/8`, `172.16/12`, `192.168/16`, `169.254/16`, CGNAT `100.64/10`, `::1`, `fc/fd/fe80`), IPv4-mapped IPv6 (`::ffff:`), credentials in URL, and opaque integer/hex/octal IPs.

2. **Dashboard, Keyword & Report Formulas (`dashboard.ts`, `keywords.ts`, `reports-ai.ts`):**
   - **Share of Voice:** `visibilityScoreFromRanks = sum(max(0, 101 - rankPosition))` across non-mock latest positions; hidden (`[]`) unless at least one competitor has measured rankings (`score > 0`).
   - **Keyword `opportunityScore`:** `min(100, round(volume/100 + (100 - difficulty)*0.35 + max(0, 101 - (latestRank ?? 100))*0.25 + intentBonus))` (`transactional: 25`, `commercial: 20`, `informational: 12`, `navigational: 8`, default `10`).
   - **Ranking `movement`:** prefers `source !== "mock"` rows when present; `delta = first - latest`; classifies `improved` / `declined` / `unchanged`.
   - **`resolvePageMatch` / `mapKeywordsToPages`:** scores crawled URL `title` (`+3`), `h1` (`+2`), `url` (`+2`) tokens -> `optimized` / `partial` / `no_match` / `cannibalized` / `content_gap`.
   - **Report Latest-Run Deduplication:** `buildReportSnapshot` uses `latestRunBySite` so historical `CrawlRun` checks are never double-counted; preserves separate `technicalHealth` (`openIssues`/`resolvedIssues`) vs `tasks` (`completed`/`inProgress`/`open`) vs `unmeasured` keyword messaging.
   - **CSV Parsers (`shared/csv.js`):** supports BOM removal, TSV/CSV delimiter detection, quoted numbers (`"1,200"`), `%` CTR normalization, alias header matching, and headerless `parseRankingsCsv` (`keyword,position[,date]`).

3. **AI Prompt Templates (`server/ai/prompts.js`, `shared/seoIntelligenceEngine.js`, `shared/geminiSeo.js`):**
   - 6 Workflows: `keyword_expansion`, `backlink_prospects`, `ranking_explanation`, `content_brief`, `audit_summary`, `report_summary`.
   - **Grounded Guardrails:** categorizes evidence into `Website & Technical Audit`, `Tracked Keywords`, `Measured Search Performance`, `Verified Backlinks`, `Manual Competitor Watchlist (Unverified)` (`verified: false`), and excludes internal `Task` records from `seoIntelligenceEngine` evidence (`audit_summary`/`report_summary` handle delivery status explicitly).
   - **Sentence & Schema Builders:** `fitLength` cleanly trims `title` (`<= 60`) and `metaDescription` (`135–155`) without trailing dangling conjunctions; `buildJsonLdSnippet` outputs `@graph` schema + `FAQPage`; `industryGuidanceNotes` adds vertical guidance (YMYL finance, NDIS/care, automotive, food/bakery, trade/construction, agencies).
   - **UI Display Helpers (`shared/seoDisplay.js`):** `countryDefaultLocale`, `publicSiteBrand`, `displaySeoScore`, `displayReportSummary`, `taskStatusLabel`.

---

## 4. Active Frontend Routes & Scripts Inventory

### Active Views (`src/app/App.jsx` & `src/app/navigation.js`)
- `/login` — `LoginPage` (sign in, signup, recovery, password update).
- `/onboarding` — `OnboardingPage` (3-step new-admin business/website wizard).
- `/` — `DashboardPage` (agency overview: active clients, open tasks, client health, alerts, recent notes).
- `/clients` — `ClientsPage` (client portfolio, contacts, websites, team assignments, internal notes, tasks, reports; `Needs attention` `< 80`).
- `/websites` — `WebsitesPage` (website settings, target countries/locales auto-map, competitor watchlist).
- `/seo-dashboard` — `SeoDashboardPage` (`Import GSC / GA4 CSV`, `Import backlinks CSV`, traffic/ranking/SOV charts, top keywords/pages).
- `/keywords` — `KeywordPage` (`Tracked keywords`, `Research ideas`, `Import and export` CSVs, `Ranking history` chart).
- `/audits` — `TechnicalAuditPage` (`Run live audit`, per-URL `Signals read` with `JS-rendered (SPA)`, grouped check table with `Resolve` & `Task` buttons).
- `/ai` — `AiWorkspacePage` (`Workflow` generator, Markdown output, grouped evidence details, Manager/Admin review buttons).
- `/tasks` — `TasksPage` (`List`, `Board`, `My work`, `Workload`, `Alerts`, task drawer with deadline/comments/attachments).
- `/reports` — `ReportsPage` (`Build report`, `Generate PDF`, `Approve for client`, `Download PDF` — Admin & Manager).
- `/portal` — `ClientPortalPage` (client-safe approved reports, KPIs, completed work, priorities).

### Legacy Scripts (`scripts/`)
- `api-smoke.mjs` — authenticated end-to-end CRUD smoke script targeting Supabase API.
- `release-smoke.mjs` — Puppeteer authenticated route verification script.
- `seed-demo.js` — Prisma demo seed (`Northstar Dental`).
- `render-plan-pdf.mjs`, `debug-mermaid-render.mjs` — Markdown/Mermaid plan PDF helpers.

### Phase 1 Dead/Unused Code Pruned
- Removed `src/features/auth/supabaseClient.js` (replaced Supabase client dependency with standalone JWT/cookie-ready auth client in `frontend/src/lib/apiClient.js` and `frontend/src/features/auth/AuthProvider.jsx`).
- Removed unused `src/data/mockStore.js` and `src/data/schema.js` (zero runtime imports in `src/`).
- Kept `ClientsPage`, `WebsitesPage`, and `ClientPortalPage` intact (`docs/archive/seo-crm-architecture-no-crm.md` already excluded CRM leads/deals/pipelines).
