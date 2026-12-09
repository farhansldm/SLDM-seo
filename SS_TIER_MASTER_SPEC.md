# SLDM-seo: SS-Tier Architecture, cPanel Migration & Self-Learning SEO Engine Master Specification

**Target Local Workspace:** `D:\SLDM\SLDM-seo`  
**Target Production Platform:** cPanel (Apache + PHP 8.2+ PDO + MySQL 8.0 / MariaDB 10.6+ + cPanel Cron Jobs)  
**Target Benchmark:** Ubersuggest-Grade Data Accuracy + Closed-Loop Self-Learning Company Intelligence  
**Zero-Dependency Mandate:** No Docker, No Supabase, No Prisma, No Node Backend Server, No Redis

---

## How to Use This Specification With Your Local AI Coding Assistant

Save this file directly to `D:\SLDM\SLDM-seo\SS_TIER_MASTER_SPEC.md`. Open `D:\SLDM\SLDM-seo` in **Cursor, Claude Code, Windsurf, Cline, or GitHub Copilot Edits**, and execute **one phase at a time** in strict sequential order (`Phase 1` -> `Phase 6`). Do not advance to the next phase until every check in that phase's **Verification Gate** passes.

---

## Target Repository & cPanel Directory Topology

When all 6 phases are complete, `D:\SLDM\SLDM-seo` maps 1-to-1 to a cPanel home directory (`/home/cpanel_user/`) while keeping secrets, application source code, logs, and generated exports **above** `public_html/`:

```text
D:\SLDM\SLDM-seo\
├── app_core\                         # Deploys to /home/cpanel_user/app_core/ (PRIVATE - above public_html)
│   ├── composer.json                 # PSR-4 autoloading (App\ -> src/), firebase/php-jwt, phpunit
│   ├── bootstrap.php                 # Autoloader, UTC timezone, error envelope handler, env loader
│   ├── config\
│   │   ├── env.example.php           # Typed PHP config array (MySQL, JWT, DataForSEO, GSC, LLM keys)
│   │   └── constants.php             # Execution caps, pixel widths, crawl limits, CIDR blocklists
│   ├── src\
│   │   ├── Core\                     # Database.php (PDO), Router.php, Request.php, Response.php, Logger.php, Crypto.php
│   │   ├── Auth\                     # JwtService.php, SessionService.php, RateLimiter.php, RbacMiddleware.php, AuthController.php
│   │   ├── Contracts\                # Strict input/output PHP DTO validators mirrored with frontend Zod
│   │   ├── Repositories\             # TenantRepository.php (enforces workspace_id on all SQL)
│   │   ├── Queue\                    # JobQueue.php (MySQL SKIP LOCKED + MariaDB fallback), CrawlWorker.php
│   │   ├── Crawler\                  # SafeHttpClient.php (SSRF guard), DomAnalyzer.php, ExportService.php
│   │   ├── Telemetry\                # DataForSeoClient.php, GscClient.php, PsiClient.php, KdCalculator.php, SerpGapAnalyzer.php
│   │   └── LearningAgent\            # SeoAgent.php, PreFlightCritic.php, RuleRetriever.php, WeightCalibrator.php
│   └── cron\                         # Triggered by cPanel Cron Jobs
│       ├── process_queue.php         # Every minute (* * * * *) - 55s / 180MB bounded worker loop
│       ├── gsc_outcomes.php          # Daily (0 2 * * *) - 14d/28d GSC rank & CTR reward scorer
│       └── train_agent.php           # Daily (0 3 * * *) - Distills team edits/rejections into rules
├── database\
│   ├── migrations\                   # Ordered MySQL 8.0 / MariaDB 10.6+ .sql files for phpMyAdmin
│   │   ├── 001_core_auth_and_projects.sql
│   │   ├── 002_queue_and_crawler.sql
│   │   ├── 003_seo_telemetry_cache.sql
│   │   └── 004_self_learning_agent.sql
│   └── seeds\
│       ├── 001_initial_admin.sql
│       └── 002_default_seo_weights.sql
├── storage\                          # Deploys to /home/cpanel_user/storage/ (PRIVATE)
│   ├── exports\                      # Generated PDF/CSV client reports (replaces tracked output/)
│   └── logs\                         # Rotating structured JSON logs
├── frontend\                         # Vite React SPA (migrated from root src/, index.html, vite.config.js)
│   ├── src\
│   │   ├── shared\schemas\           # Zod contracts matching app_core\src\Contracts\
│   │   ├── lib\apiClient.ts          # Fetch wrapper with auto-401 JWT refresh + Zod parsing
│   │   ├── features\audits\          # Virtualized crawl grids + live job progress bar
│   │   ├── features\keywords\        # Ubersuggest-style KD, volume, CPC, SERP diff explorer
│   │   └── features\agent\           # Approve / Inline Diff Edit / 1-Click Reject + Learning Dashboard
│   ├── index.html
│   ├── tsconfig.json                 # Strict checkJs/TypeScript contract verification
│   └── vite.config.ts                # Builds static output directly into ..\public_html\
├── public_html\                      # Deploys to /home/cpanel_user/public_html/ (WEB ROOT)
│   ├── .htaccess                     # Routes /api/* -> api/index.php, /share/* -> share.php, SPA -> index.html
│   ├── share.php                     # Dynamic SSR OpenGraph & meta tag injector for client report links
│   └── api\
│       └── index.php                 # Thin front controller requiring ../../app_core/bootstrap.php
├── scripts\
│   └── verify-release.ps1            # Windows PowerShell verification gate (PHPUnit + TypeScript + Vitest + Vite Build)
├── tests\
│   ├── php\                          # PHPUnit suites (Auth, Tenant isolation, SSRF hostile crawler, Critic, Calibration)
│   └── frontend\                     # Vitest contract & component tests
├── docs\                             # Consolidated specs, migration inventory, cPanel go-live runbook
└── .cpanel.yml                       # Native cPanel Git Version Control automated deployment manifest
```

---

## Phase 1: Repository Hygiene, Legacy Pruning & cPanel Monorepo Restructuring

### 1.1 Objective
Eliminate repository bloat (`output/`), move legacy planning files into `docs/archive/`, inventory and decommission Supabase/Prisma/Node backend dependencies, prune dead CRM views/routes, and establish the split `app_core\` + `frontend\` + `public_html\` monorepo structure.

### 1.2 Step-by-Step Operations
1. **Inventory Existing Business Logic First:**
   * Inspect `prisma/`, `supabase/`, `server/`, `shared/`, and `src/`.
   * Document all domain entities, SEO scoring formulas, prompt templates, and UI routes inside `docs/migration-inventory.md` before deleting legacy directories so zero domain features are lost.
2. **Untrack & Relocate Generated Artifacts:**
   * Run `git rm -r --cached output` and remove temporary files inside `output\`.
   * Create `storage\exports\.gitkeep` and `storage\logs\.gitkeep`.
   * Update root `.gitignore`.
3. **Consolidate Root Markdown Planning Docs:**
   * Move `features-use-cases-10-day-timeline.md`, `frontend-ui-ux-redesign-plan.md`, `seo-crm-architecture-no-crm.md`, and `DEPLOYMENT_CHECKLIST.md` into `docs\archive\`.
4. **Prune Dead CRM Code & Legacy Stack:**
   * Cross-check the frontend against `docs\archive\seo-crm-architecture-no-crm.md` and delete orphaned CRM lead, contact, deal, or pipeline components, routes, and state slices.
   * Remove `prisma\`, `supabase\`, and Node `server\` once inventoried. Remove `@prisma/client`, `prisma`, `@supabase/supabase-js`, and Express/Node backend packages.
5. **Scaffold `frontend\`, `app_core\`, and `public_html\`:**
   * Move `src\`, `public\`, `index.html`, `vite.config.js`, and `eslint.config.js` into `frontend\`.
   * Configure `frontend\vite.config.js` with `build.outDir = '../public_html'` and `build.emptyOutDir = false` (add a custom Vite clean plugin that cleans only `../public_html/assets` so `public_html/api/`, `public_html/share.php`, and `public_html/.htaccess` are never deleted).
   * Create `app_core\composer.json`, `app_core\config\env.example.php`, `app_core\config\constants.php`, `app_core\bootstrap.php`, `public_html\.htaccess`, and `public_html\api\index.php`.

### 1.4 Phase 1 Verification Gate
* `git status` shows zero tracked files under `output/` or `storage/exports/`.
* Zero imports of `@supabase/supabase-js` or `@prisma/client` exist anywhere in `frontend/`.
* Running `npm run build` inside `frontend/` outputs `public_html/index.html` and `public_html/assets/*` while leaving `public_html/.htaccess` and `public_html/api/index.php` intact.

---

## Phase 2: MySQL Database Engine, Company Auth (RBAC) & Contract Layer

### 2.1 Objective
Replace Supabase Postgres, Supabase Auth, and RLS with a self-contained **MySQL 8.0 / MariaDB 10.6+ schema**, a **PHP 8.2 PDO repository layer** with mandatory workspace scoping, **JWT + HttpOnly Refresh Cookie RBAC authentication**, and **end-to-end Zod + PHP DTO contract validation**.

### 2.2 SQL Migration (`database\migrations\001_core_auth_and_projects.sql`)
```sql
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE workspaces (
    id CHAR(36) PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    default_country_code CHAR(2) NOT NULL DEFAULT 'IN',
    default_location_code INT UNSIGNED NOT NULL DEFAULT 2356,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id CHAR(36) PRIMARY KEY,
    email VARCHAR(190) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(120) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE workspace_members (
    workspace_id CHAR(36) NOT NULL,
    user_id CHAR(36) NOT NULL,
    role ENUM('admin', 'seo_lead', 'analyst', 'content_writer') NOT NULL DEFAULT 'analyst',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (workspace_id, user_id),
    FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_sessions (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    workspace_id CHAR(36) NOT NULL,
    token_family_id CHAR(36) NOT NULL,
    refresh_token_hash CHAR(64) NOT NULL UNIQUE,
    ip_address VARCHAR(45) NOT NULL,
    user_agent VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    revoked_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_user_expires (user_id, expires_at),
    INDEX idx_family (token_family_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE auth_rate_limits (
    rate_key VARCHAR(128) PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL DEFAULT 1,
    window_expires_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE projects (
    id CHAR(36) PRIMARY KEY,
    workspace_id CHAR(36) NOT NULL,
    domain VARCHAR(255) NOT NULL,
    name VARCHAR(150) NOT NULL,
    industry_tag VARCHAR(64) NOT NULL DEFAULT 'general',
    target_location_code INT UNSIGNED NOT NULL DEFAULT 2356,
    target_language_code VARCHAR(10) NOT NULL DEFAULT 'en',
    gsc_property_uri VARCHAR(255) NULL,
    gsc_oauth_tokens_enc TEXT NULL,
    share_token CHAR(32) NULL UNIQUE,
    created_at DATETIME NOT NULL,
    UNIQUE KEY uq_workspace_domain (workspace_id, domain),
    FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_heartbeats (
    service_key VARCHAR(64) PRIMARY KEY,
    last_ran_at DATETIME NOT NULL,
    meta_json JSON NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

### 2.5 Phase 2 Verification Gate
* `npx tsc --noEmit` in `frontend/` succeeds with 0 errors.
* `vendor/bin/phpunit tests/php/AuthAndTenantTest.php` passes 100% of login, token rotation, replay revocation, RBAC, and tenant isolation assertions.

---

## Phase 3: Fault-Tolerant cPanel Job Queue, Hardened Crawler & Storage Engine

### 3.2 SQL Migration (`database\migrations\002_queue_and_crawler.sql`)
- `job_queue`, `audit_runs`, `crawled_pages` tables (`SKIP LOCKED` + MariaDB atomic update fallback, stale lock recovery, exponential backoff).
- `SafeHttpClient`: HTTP/HTTPS ports 80/443 only, DNS A/AAAA IPv4/IPv6 private/link-local/metadata SSRF guard + `CURLOPT_RESOLVE` DNS pinning, manual redirects up to 5 hops, `CURLOPT_CONNECTTIMEOUT => 5`, `CURLOPT_TIMEOUT => 12`, 5 MB stream abort, `robots.txt` parser, max 2 concurrent handles per host.
- `DomAnalyzer`: `DOMDocument` with `LIBXML_NONET`, Arial 20px title & 14px meta pixel widths, deterministic technical issue codes.
- `ExportService`: writes private exports to `storage/exports/{workspace_id}/{audit_run_id}.csv` served via `GET /api/audits/{id}/export`.

### 3.5 Phase 3 Verification Gate
* `vendor/bin/phpunit tests/php/HostileCrawlerTest.php` passes all 12 hostile scenarios with zero SSRF bypasses and peak PHP worker memory under 64 MB.

---

## Phase 4: Ubersuggest-Grade SEO Telemetry & Deterministic Scoring Engine

- `database\migrations\003_seo_telemetry_cache.sql`: `keyword_metrics_cache` (30-day SHA-256 key cache), `gsc_page_query_snapshots`.
- `DataForSeoClient`, `GscClient` (pure PHP RS256/OAuth2), `PsiClient` (PageSpeed Insights v5).
- `KdCalculator` (Top-10 SERP KD 0–100 + intent classifier) and `SerpGapAnalyzer` (Top-5 live DOM IQR, `must_cover_entities`, `dominant_page_format`, `missing_schema_types`).

### 4.5 Phase 4 Verification Gate
* `vendor/bin/phpunit tests/php/TelemetryAndKdTest.php` passes 100%; repeat keyword lookups hit `keyword_metrics_cache` with zero outbound HTTP calls.

---

## Phase 5: Closed-Loop Self-Learning SEO Agent (Memory, Critic & GSC Reinforcement)

- `database\migrations\004_self_learning_agent.sql`: `agent_episodes`, `team_feedback_ledger`, `agent_learned_rules`, `seo_scoring_weights`.
- `RuleRetriever` (binary float32 `pack('f*')` / `unpack('f*')` cosine similarity), `PreFlightCritic` (5 deterministic gates + up to 2 auto-repair retries when `critic_score < 90`), `train_agent.php` (diff distiller + 0.90 cosine deduplication), `gsc_outcomes.php` (14d/28d baseline-adjusted GSC reward + `WeightCalibrator` Spearman rho update).

### 5.5 Phase 5 Verification Gate
* `vendor/bin/phpunit tests/php/LearningAgentTest.php` passes 100% of critic hallucination traps, repair retries, cosine vector retrieval, rule deduplication, and Spearman calibration tests.

---

## Phase 6: High-Scale Frontend UX, Shareable SSR Meta & cPanel Automated Release

- Virtualized 50,000+ row tables (`@tanstack/react-table` + `@tanstack/react-virtual`), Vite chunks (`<180 KB` gzipped entry).
- `RecommendationCard.tsx` + `LearningDashboard.tsx`.
- `public_html/share.php` dynamic SSR OpenGraph/meta injector on `/share/audit/{token}`, `GET /api/health` cron/DB/storage health check, `.cpanel.yml`, `scripts/verify-release.ps1`.

### 6.4 Phase 6 Verification Gate
* `powershell -ExecutionPolicy Bypass -File .\scripts\verify-release.ps1` completes with 0 errors across PHPUnit, ESLint, TypeScript, Vitest, and Vite production build.
* Fetching `share.php?token={valid_token}` returns escaped `<meta property="og:title">` tags containing live health score.

---

## Deep Architectural Review Safeguards (Applied Before Phase 2–6 Implementation)

1. **Preserve Customer Client Portal & Staff Roles:** Keep `client` role (`/portal`, approved PDF reports) and map `manager`/`employee` cleanly alongside `admin`/`seo_lead`/`analyst`/`content_writer`.
2. **Preserve Core Agency Delivery Entities:** Retain full domain support for client accounts, contacts, notes, assignments, competitors watchlist, tracked keywords/rankings, backlinks, tasks/comments/attachments/alerts/notifications, resolved technical checks, and PDF reports alongside the new SS-Tier tables.
3. **Preserve CSR SPA Guard:** Keep `isClientRendered` / `client_rendered_content` SPA detection in `DomAnalyzer` & `PreFlightCritic` so React/Vite SPAs do not suffer false `h1_missing` or `thin_content` rejections.
4. **cPanel Build & Cron Hardening:** Include `flock()` non-overlapping mutex in `process_queue.php`, batch chunking for 100-page crawls, embedding dimension validation + lexical fallback in `RuleRetriever`, CSV fallback retention in Phase 4, token expiration/revocation on `share.php`, and Vite 8 `rolldownOptions.output.codeSplitting` configuration.
