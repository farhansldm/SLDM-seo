# LemonBoard — SEO Operations Platform

Enterprise cPanel-native SEO operations, technical audit, telemetry, and self-learning AI agent platform built with **Apache + PHP 8.2+ (PDO / MySQL 8.0 / MariaDB 10.6+) + cPanel Cron** and a **React + TypeScript + Vite SPA**.

---

## Architecture Overview

```text
public_html/                 # Apache web root (compiled Vite SPA + PHP entrypoints)
  .htaccess                  # Routes /share/audit/{token} -> share.php & /api/* -> api/index.php
  api/index.php              # PHP REST API front controller (App\Core\AppFactory)
  share.php                  # Dynamic SSR OpenGraph / Meta injector for shareable client audit links
app_core/                    # Private PHP 8.2+ backend (outside web root)
  bootstrap.php              # PSR-4 autoloader + strict JSON error handler + UTC timezone
  config/
    constants.php            # Worker budgets (50s / 180MB), crawler limits, SSRF CIDR blocklist
    env.example.php          # Copy to config/env.php on server (excluded from Git & rsync)
  cron/
    process_queue.php        # * * * * * worker: MySQL job queue, crawls, GSC sync, heartbeat
    gsc_outcomes.php         # 0 2 * * * Day 14/28 GSC outcome evaluator & Spearman rank calibrator
    train_agent.php          # 0 3 * * * Nightly diff distiller + vector rule deduplication
  src/                       # Auth/RBAC, Crawler, Queue, Telemetry, LearningAgent, Repositories
database/
  migrations/                # Ordered SQL migrations 001 through 004
  seeds/                     # Initial admin/workspace seed (001) & industry weights (002)
storage/                     # Private runtime files (chmod 750, outside public_html)
  exports/                   # Workspace-scoped CSV/HTML/PDF reports streamed via GET /api/exports/{id}
  logs/                      # Rotating JSON logs + cron flock lockfiles
frontend/                    # React 19 + TypeScript + Zod + TanStack Table/Virtual + Vite 8
tests/
  php/                       # PHPUnit suites (AuthAndTenant, HostileCrawler, TelemetryAndKd, SelfLearningAgent, ShareAndHealth)
  frontend/                  # Vitest + Zod contract + UI component tests
scripts/
  verify-release.ps1         # Pre-release verification script (PHP + Frontend + bundle check)
```

---

## Key Platform Modules

- **Company Auth & Multi-Tenant Isolation:** Self-hosted bcrypt (`cost=12`), 15-minute `HS256` JWT access tokens, 30-day SHA-256 `HttpOnly; Secure; SameSite=Strict` refresh token rotation with automatic family revocation on replay, brute-force `auth_rate_limits`, and 4 RBAC roles (`admin`, `seo_lead`, `analyst`, `content_writer`).
- **SSRF-Hardened Technical Crawler & cPanel Queue:** `SafeHttpClient` (DNS pinning via `CURLOPT_RESOLVE`, private/loopback/metadata IPv4/IPv6 CIDR blocking, 5-hop manual redirects, 5 MB abort, `robots.txt`), `DomAnalyzer` (`LIBXML_NONET`, Arial 20px/14px pixel widths, JSON-LD, CSR SPA guard, duplicate `content_hash`), CloudLinux-safe `JobQueue` (`FOR UPDATE SKIP LOCKED` + MariaDB atomic update fallback), and private exports.
- **Deterministic Telemetry Engine:** DataForSEO v3 keyword volume/trends/ideas + live Top-10 SERP (with 30-day MySQL read-through caching), pure-PHP RS256/OAuth2 `GscClient`, Google PSI v5 `CrUX`, deterministic `KdCalculator`, and Top-5 `SerpGapAnalyzer`.
- **Closed-Loop Self-Learning SEO Agent:** Vector memory (`EmbeddingClient` binary `float32` BLOB + `RuleRetriever`), 5-gate deterministic `PreFlightCritic` with 2 automatic LLM self-repair passes, `RecommendationCard.tsx` inline diff & 1-click reject workflow, `LearningDashboard.tsx`, nightly `train_agent.php`, and Day 14/28 `gsc_outcomes.php` Spearman calibration.
- **Virtualized High-Scale UX & Dynamic SSR Previews:** `@tanstack/react-table` + `@tanstack/react-virtual` for 50,000+ row URL-synced tables, live `AuditSyncDrawer`, `public_html/share.php` OpenGraph injector, and `/api/health` cron heartbeat monitoring.

---

## Quick Verification & Build

### Frontend (Windows / macOS / Linux)

```powershell
cd frontend
npm install
npm run typecheck
npm run lint
npm test
npm run build
```

### Full Release Gate (requires PHP 8.2+ & Composer installed in `app_core/`)

```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\verify-release.ps1
```

---

## Production cPanel Deployment

See the step-by-step [cPanel Go-Live Runbook](./docs/CPANEL_GO_LIVE_RUNBOOK.md) for MySQL creation, migration import order (`001`–`004` + seeds), `app_core/config/env.php` setup, `.cpanel.yml` Git deploy tasks, and the 3 required cron jobs.
