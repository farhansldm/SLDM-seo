# Backend Recovery and SEO Product Roadmap

## 1. Purpose

This document defines the recovery and product-development plan for the SLDM SEO Agency Platform. The immediate priority is to make the existing React.js, Node.js, PostgreSQL, Prisma, and Supabase application reliable before expanding it with professional SEO research features.

The target is a production-capable platform that completes this operating loop with real, traceable data:

**Client -> Website -> Data Source -> SEO Insight -> Task -> Report -> Client Portal**

The project remains JavaScript-only across the frontend, backend, workers, integrations, crawling, reporting, and AI services.

## 2. Current Verified State

The following findings were verified through source-code inspection, runtime logs, Prisma diagnostics, direct database queries, and repository validation.

### 2.1 Working Foundations

- React.js and Vite frontend.
- Node.js and Express API.
- PostgreSQL database hosted through Supabase.
- Prisma ORM and a reachable production database.
- Supabase email/password authentication foundation.
- Role and permission definitions.
- Client, website, keyword, audit, task, report, and AI domain models.
- A bounded Node.js website crawler.
- PDF reporting foundation.
- BullMQ/Redis worker foundation.
- 60 automated tests currently passing.
- Lint and production build currently passing.
- No known production dependency vulnerabilities reported by `npm audit`.

### 2.2 Critical Problems

- Authentication can perform overlapping session/profile requests.
- Session and initialization errors are swallowed by the frontend.
- User provisioning depends on browser `localStorage` state.
- Generic `Internal server error` responses hide the real cause.
- There are no request IDs or structured application logs.
- The health endpoint does not check PostgreSQL, Supabase, Redis, workers, or migrations.
- Failed crawls do not store their failure reason.
- All existing database crawl runs are failed and contain zero URLs.
- Keyword research, rankings, and competitor backlinks still contain mock-generation logic.
- Website `isMock` flags can be mistaken for proof that all displayed data is live.
- There are no connected analytics or SEO data providers.
- Migration history was replaced by a consolidated migration.
- Database constraints allow duplicate website records.
- Redis job mode is not configured, so expensive work can run inside API requests.
- Most tests use fake authentication and in-memory repositories rather than real infrastructure.

## 3. Delivery Principles

1. Reliability work comes before additional UI redesign.
2. Live mode must never silently generate fake SEO metrics.
3. Every metric must identify its provider, collection time, location, device, and sync status where applicable.
4. Failures must be observable and actionable instead of becoming generic server errors.
5. Expensive crawling, synchronization, reporting, and AI operations must run in background workers.
6. Every repository query must enforce agency and client ownership.
7. External SEO metrics must come from an authorized first-party integration or licensed data provider.
8. AI must interpret real platform data; it must not invent keyword volumes, rankings, backlinks, or traffic.
9. Each phase must pass its acceptance criteria before the next phase begins.
10. Planning and architecture documents are requirements, not substitutes for implementation.

## 4. Phase 1: Observability and Error Recovery

**Estimated duration:** 2 working days

### Objectives

- Introduce centralized API error handling.
- Generate a request ID for every API request.
- Add structured logs with request ID, route, status, duration, user, agency, and error category.
- Return stable error codes while keeping sensitive details out of production responses.
- Add `/health/live` for process health.
- Add `/health/ready` for PostgreSQL, Supabase configuration, Redis, and migration readiness.
- Add frontend error boundaries and consistent API error presentation.
- Store background-job and crawler failure details.

### Acceptance Criteria

- Every unexpected API error creates a searchable server log.
- Every error response includes a request ID and stable error code.
- Readiness checks fail when a required dependency is unavailable.
- A failed crawl shows a safe, useful reason to the user.
- Unknown failures are no longer represented only as `Internal server error`.

### Suggested Commit Messages

- `Make backend failures visible and traceable`
- `Teach health checks about the services the platform depends on`
- `Keep crawl failures useful instead of hiding their cause`

## 5. Phase 2: Supabase Authentication and Tenant Security

**Estimated duration:** 2 working days

### Objectives

- Rebuild frontend authentication around one controlled session lifecycle.
- Prevent duplicate profile loads from sign-in and auth-state callbacks.
- Coordinate refresh requests so parallel API calls share one token refresh.
- Distinguish expired sessions, unavailable Supabase, missing application profiles, and permission failures.
- Replace localStorage-dependent account provisioning with an idempotent backend provisioning flow.
- Make signup confirmation and returning-user flows work across devices.
- Validate Supabase project URL and publishable-key consistency at startup.
- Audit every protected route for agency and client isolation.
- Ensure the browser cannot directly access private application tables.

### Acceptance Criteria

- Login, refresh, reload, logout, and email-confirmation flows work consistently.
- Fifty repeated authenticated page loads do not create a session-error loop.
- Concurrent API requests trigger at most one coordinated token refresh.
- Existing Supabase users can recover or create their local application profile safely.
- Users cannot access another agency's or unassigned client's data.

### Suggested Commit Messages

- `Give Supabase sessions one predictable lifecycle`
- `Make account setup recoverable across browsers and devices`
- `Lock every workspace query to its rightful tenant`

## 6. Phase 3: Database and Migration Reliability

**Estimated duration:** 2 working days

### Objectives

- Record and document the current migration baseline without rewriting history again.
- Use incremental migrations for all future schema changes.
- Add deployment-time migration checks.
- Normalize domains before storage.
- Add a unique client-and-domain constraint.
- Add appropriate keyword, ranking, integration, and provider-record constraints.
- Add crawl failure fields, attempt count, timestamps, and worker metadata.
- Add data-provenance fields where existing `source` strings are insufficient.
- Create a safe duplicate-data cleanup migration.
- Define backup and rollback procedures.

### Acceptance Criteria

- A clean database can be created from migrations.
- An existing database can deploy migrations without manual table editing.
- The same domain cannot be added twice to one client.
- Duplicate provider records are prevented through deterministic keys.
- Migration status is checked automatically during deployment.

### Suggested Commit Messages

- `Give the database a migration history we can trust`
- `Stop duplicate websites at the database boundary`
- `Record where every SEO measurement came from`

## 7. Phase 4: Audit and Background Job Reliability

**Estimated duration:** 2 working days

### Objectives

- Configure Redis and BullMQ for non-development environments.
- Move crawls, integration syncs, report generation, alerts, and long AI requests into workers.
- Add job retries, exponential backoff, timeout, cancellation, progress, and dead-job handling.
- Add graceful API and worker shutdown.
- Persist crawl progress and final failure details.
- Improve detection for robots.txt, sitemap indexes, redirect chains, internal broken links, canonical conflicts, structured data, and crawl depth.
- Integrate PageSpeed Insights for Core Web Vitals instead of inferring performance from fetch duration.
- Add scheduled recurring audits.

### Acceptance Criteria

- Starting an audit returns immediately with a queued job.
- API restarts do not lose queued audit work.
- A public test website completes an audit and stores crawled URLs and issues.
- Blocked, unavailable, oversized, and redirected websites produce clear outcomes.
- Users can see queued, running, completed, failed, and cancelled states.

### Suggested Commit Messages

- `Move heavy SEO work out of customer requests`
- `Make audit jobs survive restarts and temporary failures`
- `Turn crawler results into dependable technical findings`

## 8. Phase 5: Real SEO Data Foundation

**Estimated duration:** 2 working days for the foundation, followed by provider-specific work

### Objectives

- Remove mock generation from live workflows.
- Introduce provider adapters with consistent interfaces.
- Add encrypted integration credential storage.
- Add connection, sync, refresh, disconnect, and failure-recovery workflows.
- Store provider sync logs and checkpoints.
- Display freshness and source information for every dashboard metric.
- Show honest empty states when no provider is connected.

### Initial Integrations

1. Google Search Console for queries, clicks, impressions, CTR, average position, countries, devices, and pages.
2. Google Analytics 4 for sessions, engagement, conversions, and landing pages.
3. PageSpeed Insights for Core Web Vitals and performance recommendations.

### Acceptance Criteria

- Live mode never creates fabricated SEO records.
- Dashboard metrics can be traced to a provider and synchronization run.
- Expired provider credentials produce a reconnect workflow.
- Syncs are incremental, retryable, and idempotent.
- Users can distinguish fresh, stale, syncing, disconnected, and failed data.

### Suggested Commit Messages

- `Replace placeholder metrics with a real data-source contract`
- `Bring Search Console performance into each website workspace`
- `Show where every dashboard number came from`

## 9. Phase 6: Professional Keyword Research and Rank Tracking

**Estimated duration:** 2 to 3 weeks

### Objectives

- Integrate a licensed keyword and SERP data provider.
- Research by seed keyword, URL, domain, competitor, category, and location.
- Store real volume, CPC, difficulty, intent, trend, and SERP results.
- Add related terms, questions, comparisons, prepositions, and long-tail views.
- Track desktop and mobile rankings by country, region, or city.
- Store SERP snapshots and owned SERP features.
- Add scheduled rank checks and ranking-change alerts.
- Add topic clustering, keyword lists, tagging, and bulk actions.
- Detect cannibalization using GSC and ranking data.
- Calculate opportunity scores from real measurements and configurable business value.

### Acceptance Criteria

- No displayed keyword metric is generated from a formula pretending to be provider data.
- Users can inspect the exact SERP behind a ranking measurement.
- Scheduled tracking is reliable and respects provider quotas.
- Keyword opportunities explain the data used to calculate their score.
- CSV import/export preserves location, device, language, and provenance.

## 10. Phase 7: Competitor Intelligence and Content Gaps

**Estimated duration:** 2 weeks

### Objectives

- Add domain overview and historical visibility trends.
- Discover organic competitors from keyword overlap.
- Compare shared, missing, weak, and strong keywords.
- Identify competitor top pages and estimated traffic.
- Calculate share of voice by tracked keyword set.
- Compare content coverage, intent, freshness, and page type.
- Generate prioritized content-gap opportunities.
- Convert opportunities into content briefs and tasks.

### Acceptance Criteria

- Competitor metrics originate from the configured provider.
- Share of voice is reproducible from stored ranking data.
- Content gaps show the competing pages and keywords supporting the recommendation.
- Users can turn a researched opportunity into assigned work without re-entering data.

## 11. Phase 8: Backlink Research and Link Building

**Estimated duration:** 2 to 3 weeks

### Objectives

- Integrate a licensed backlink-data provider.
- Store backlinks, referring domains, anchors, target pages, follow type, authority metrics, and discovery dates.
- Track new and lost links.
- Find broken links pointing to the client's website.
- Add backlink-gap and link-intersect analysis.
- Identify domains linking to competitors but not the client.
- Create link prospects with relevance and quality scoring.
- Track outreach status without building a full sales CRM.
- Convert backlink opportunities into tasks.

### Acceptance Criteria

- The platform never fabricates authority or backlink records.
- New and lost links are based on comparable snapshots.
- Backlink-gap results identify the source provider and comparison date.
- Users can move from backlink discovery to task and report workflows.

## 12. Phase 9: AI Research, Optimization, and AI Visibility

**Estimated duration:** 1 to 2 weeks

### Objectives

- Configure a real AI provider with validated models and timeouts.
- Build context packages from approved platform data.
- Add keyword-cluster interpretation and content-brief generation.
- Add ranking-drop explanations grounded in rankings, audits, and changes.
- Add on-page optimization, internal-link, title, meta, and schema recommendations.
- Add report summaries backed by stored metrics.
- Preserve prompt, context references, provider, model, cost, output, and approval state.
- Keep generated work internal until reviewed.
- Add AI-search visibility experiments for ChatGPT, Gemini, AI Overviews, and similar answer engines.

### Acceptance Criteria

- AI outputs cite the internal records used to produce recommendations.
- AI cannot invent unavailable metrics and present them as measured facts.
- Costs, failures, rate limits, and timeouts are visible.
- Managers can approve, reject, edit, or convert outputs into tasks.

## 13. Phase 10: Production Hardening and Staging

**Estimated duration:** 1 week

### Objectives

- Add PostgreSQL integration tests using an isolated test database.
- Add Supabase authentication integration tests.
- Add Playwright tests for critical browser workflows.
- Add queue, retry, migration, permission, and tenant-isolation tests.
- Add load tests for high-traffic API routes.
- Add dependency, secret, and security checks in CI.
- Deploy a staging frontend, API, worker, PostgreSQL connection, Redis, and report storage.
- Add monitoring, error alerts, backup verification, and rollback instructions.
- Test deployment using production commands without file watchers.

### Acceptance Criteria

- The complete client-to-report workflow passes in staging.
- Production startup refuses invalid or incomplete configuration.
- Backups and rollback procedures are tested.
- Critical authentication, tenant, audit, and integration failures trigger alerts.
- No release proceeds with failing tests, migrations, lint, or build checks.

## 14. Ten-Day Stabilization Sprint

This sprint does not attempt to reproduce all of Ubersuggest in ten days. Its purpose is to transform the current project into a reliable base for real feature development.

| Day | Focus | Required Outcome |
|---|---|---|
| 1 | Error handling and logs | Request IDs, centralized errors, structured logs |
| 2 | Health and diagnostics | Dependency-aware readiness and useful failure reporting |
| 3 | Supabase session flow | Stable login, reload, refresh, and logout behavior |
| 4 | User provisioning and tenant security | Idempotent profiles and verified workspace isolation |
| 5 | Migration and data integrity | Stable migration baseline and duplicate prevention |
| 6 | Audit failure recovery | Persisted errors and reliable crawl completion |
| 7 | Redis and workers | Durable queued audits with progress and retries |
| 8 | Real data adapter foundation | Provider interfaces, provenance, and sync states |
| 9 | Integration and browser testing | Real database, auth, API, and workflow tests |
| 10 | Staging deployment | Monitored staging system and release checklist |

## 15. Feature Priority After Stabilization

| Priority | Feature | Reason |
|---|---|---|
| P0 | Search Console integration | Provides real owned-site query and page performance |
| P0 | Reliable technical audits | Existing core workflow must become dependable |
| P0 | Data provenance | Prevents mock or stale information from appearing live |
| P1 | PageSpeed integration | Adds trustworthy Core Web Vitals data |
| P1 | Rank tracking | Core recurring SEO workflow and alert source |
| P1 | Keyword research | Core research workflow requiring licensed provider data |
| P2 | Competitor keyword gaps | Turns research into prioritized opportunities |
| P2 | Competitor top pages | Supports content and traffic strategy |
| P2 | Backlink research | Valuable but dependent on licensed external data |
| P3 | AI optimization | Useful only after reliable SEO context exists |
| P3 | AI visibility tracking | Strategic expansion after conventional SEO data is stable |

## 16. Required Test Layers

### Unit Tests

- Domain scoring and normalization.
- Permission and tenant helpers.
- Provider response transformations.
- Audit rules and issue scoring.

### Integration Tests

- Prisma against a real PostgreSQL test database.
- Supabase token verification and profile provisioning.
- Repository tenant isolation.
- Migration deployment and rollback checks.
- Redis queue and worker processing.

### Contract Tests

- Search Console adapter.
- GA4 adapter.
- PageSpeed adapter.
- Keyword, SERP, and backlink providers.
- AI provider responses and failures.

### End-to-End Tests

- Signup and email confirmation.
- Login, refresh, reload, and logout.
- Client and website creation.
- Integration connection and synchronization.
- Audit execution and issue-to-task conversion.
- Keyword research and rank tracking.
- Report approval, PDF creation, and client download.

## 17. Definition of Done for Every Task

A task is complete only when:

- The implementation uses existing project patterns where appropriate.
- Tenant and permission behavior is verified.
- Input validation and expected failure cases are implemented.
- Errors are logged safely and shown clearly.
- Automated tests cover the important behavior.
- Lint, tests, Prisma validation, and production build pass.
- Live workflows do not use fabricated metrics.
- Any required environment variables are documented.
- The task has a clear humanized commit message.

## 18. Expected Delivery Window

- Backend stabilization and staging foundation: approximately 10 working days.
- Real keyword and rank-tracking system: approximately 2 to 3 additional weeks.
- Competitor and content intelligence: approximately 2 additional weeks.
- Backlink research: approximately 2 to 3 additional weeks.
- AI optimization, production hardening, and final staging verification: approximately 1 to 2 additional weeks.

A credible company-level release is therefore expected to require approximately 6 to 10 weeks after stabilization, depending on provider access, quotas, infrastructure, and acceptance-test results.

## 19. Immediate Starting Point

Implementation should begin with **Phase 1: Observability and Error Recovery**. No new SEO feature should be treated as production-ready until failures can be traced, Supabase sessions are stable, and real data can be distinguished from mock data.
