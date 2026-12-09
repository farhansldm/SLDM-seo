# SLDM-seo SS-Tier Migration Tracker

Target Architecture: **cPanel (`Apache + PHP 8.2+ PDO + MySQL 8.0 / MariaDB 10.6+ + Cron`) + React Vite SPA**  
Master Spec: [SS_TIER_MASTER_SPEC.md](./SS_TIER_MASTER_SPEC.md) · Domain Inventory: [docs/migration-inventory.md](./docs/migration-inventory.md)

- [x] **Phase 1: Repository Hygiene, Legacy Pruning & cPanel Monorepo Restructuring**
  - [x] Inspect `prisma/`, `supabase/`, `server/`, `shared/`, `scripts/`, `src/` and preserve business logic in `docs/migration-inventory.md`
  - [x] Untrack `output/`, create `storage/exports/.gitkeep` & `storage/logs/.gitkeep`, archive planning docs to `docs/archive/`, harden `.gitignore`
  - [x] Prune `@supabase/supabase-js`, `@prisma/client`, `prisma`, Node backend deps, and unused stores (`src/data/`)
  - [x] Move Vite SPA into `frontend/` building to `public_html/` without wiping `api/`, `share.php`, or `.htaccess`
  - [x] Scaffold `app_core/` (PHP 8.2+ PSR-4, config, bootstrap) + `public_html/.htaccess` + `public_html/api/index.php`
  - [x] Verify Phase 1 gate (`npm install` + `npm run build` in `frontend/`, zero legacy SDK imports)
- [ ] **Phase 2: MySQL Database Engine, Company Auth (RBAC) & Contract Layer** *(Code complete; awaiting PHP 8.2+ & Composer runtime to execute `php -l` & PHPUnit)*
  - [x] Create MySQL 8.0 / MariaDB 10.6+ migration `database/migrations/001_core_auth_and_projects.sql` and admin bootstrap seed `database/seeds/001_initial_admin.sql`
  - [x] Implement PHP 8.2 core (`Database`, `Router`, `Request`, `Response`, `Logger`, `Crypto`, `Uuid`, `HttpException`, `AppFactory`) and mandatory workspace-scoped `TenantRepository` + `ProjectRepository` (`/api/projects`)
  - [x] Implement self-hosted Auth & RBAC (`RateLimiter`, `JwtService`, `SessionService`, `RbacMiddleware`, `AuthController`) with bcrypt cost 12, 15m HS256 JWT, 30d SHA-256 `HttpOnly; Secure; SameSite=Strict` refresh cookies with replay revocation, and 4 roles (`admin`, `seo_lead`, `analyst`, `content_writer`)
  - [x] Configure `frontend/tsconfig.json` (`strict: true`, `allowJs: true`, `checkJs: true`), Zod schemas in `frontend/src/shared/schemas/`, `frontend/src/lib/apiClient.ts`, Login/RBAC guards, and Projects & Team workspace UI
  - [x] Verify frontend TypeScript (`npm run typecheck`: 0 errors), ESLint (`npm run lint`: 0 errors), Vite build (`npm run build`), and Vitest (`npm test`: 6 files / 19 tests passed)
  - [ ] Run PHP syntax lint (`php -l`) across all 27 PHP files and execute PHPUnit suite `tests/php/AuthAndTenantTest.php` in a PHP 8.2+ & Composer environment
- [ ] **Phase 3: Fault-Tolerant cPanel Job Queue, Hardened Crawler & Storage Engine** *(Code complete; awaiting PHP 8.2+ & Composer runtime to execute `php -l` & `HostileCrawlerTest`)*
  - [x] Create MySQL 8.0 / MariaDB 10.6+ migration `database/migrations/002_queue_and_crawler.sql` (`job_queue`, `audit_runs`, `crawled_pages`, `audit_exports`)
  - [x] Implement CloudLinux-safe MySQL queue `App\Queue\JobQueue` (`FOR UPDATE SKIP LOCKED` + MariaDB atomic update fallback, exponential backoff, dead-letter queue, real-time progress) and `app_core/cron/process_queue.php` (`flock()`, stale 10m lock recovery, 50s / 180MB ceiling, heartbeat)
  - [x] Implement SSRF-hardened `App\Crawler\SafeHttpClient` (DNS pinning via `CURLOPT_RESOLVE`, blocked private/metadata CIDRs & IPv6, manual redirect check up to 5 hops, 10s timeout, 5 MB stream abort, `robots.txt` parser, max 2 concurrent `curl_multi` per domain), `DomAnalyzer` (LIBXML_NONET, Arial 20px/14px pixel widths, JSON-LD, hreflang, canonical loop/duplicate `content_hash`, SPA guard, deterministic 0–100 score), and `CrawlWorker`
  - [x] Implement private `ExportService` (`storage/exports/{workspace_id}/`) + `/api/audits*` + `/api/exports/{exportId}` endpoints, Zod `audit.schema.ts`, and live polling/export UI in `TechnicalAuditPage.jsx`
  - [x] Verify frontend TypeScript (`npm run typecheck`: 0 errors), ESLint (`npm run lint`: 0 errors), Vite build (`npm run build`), and Vitest (`npm test`: 6 files / 20 tests passed)
  - [ ] Run PHP syntax lint (`php -l`) across all 37 PHP files and execute PHPUnit suite `tests/php/HostileCrawlerTest.php` in a PHP 8.2+ & Composer environment
- [ ] **Phase 4: Ubersuggest-Grade SEO Telemetry & Deterministic Scoring Engine**
- [ ] **Phase 5: Closed-Loop Self-Learning SEO Agent (Memory, Critic & GSC Reinforcement)**
- [ ] **Phase 6: High-Scale Frontend UX, Shareable SSR Meta & cPanel Automated Release**
