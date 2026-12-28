# LemonBoard — SEO Operations Platform

Enterprise cPanel-native SEO operations, technical audit, telemetry, reporting, and closed-loop **self-learning AI agent** platform built with **Apache + PHP 8.2/8.3 (PDO / MySQL 8.0+ / MariaDB 10.6+) + cPanel Cron** and a **React 19 + TypeScript + Vite SPA**.

- **Production:** `https://lemonboard.paintingbydesignsydney.com.au`
- **Visual End-to-End User Manual:** [`LemonBoard_User_Manual.pdf`](./LemonBoard_User_Manual.pdf) (9 illustrated vector pages) · [`LemonBoard_User_Manual.html`](./LemonBoard_User_Manual.html)

---

## Table of Contents

1. [Core Modules & Routes](#core-modules--routes)
2. [Roles & Permissions (RBAC)](#roles--permissions-rbac)
3. [Key Capabilities](#key-capabilities)
4. [Architecture & Repository Layout](#architecture--repository-layout)
5. [Local Verification & Testing](#local-verification--testing)
6. [cPanel Production Deployment](#cpanel-production-deployment)
7. [Environment Configuration (`env.php`)](#environment-configuration-envphp)
8. [Required cPanel Cron Jobs](#required-cpanel-cron-jobs)
9. [API Overview](#api-overview)
10. [Security Posture](#security-posture)
11. [Troubleshooting](#troubleshooting)

---

## Core Modules & Routes

| Section | Module | Route | Roles | Purpose |
| :--- | :--- | :--- | :--- | :--- |
| **Workspace** | **Overview** | `/` | All | Agency KPIs, SEO score ring, overdue tasks, alerts, recent internal notes |
| **Workspace** | **Clients** | `/clients` | All | Client portfolio, retainers, primary contacts, team invites/assignments, internal-only notes |
| **Workspace** | **Websites** | `/websites` | All | Domain config, AU (`en-AU`) default targeting, CMS, search engines, competitor watchlist |
| **Workspace** | **Projects & Team** | `/projects` | All | Combined project setup, market targeting, and team overview |
| **Intelligence** | **SEO performance** | `/seo-dashboard` | `admin`, `seo_lead`, `analyst` | Organic traffic, clicks, impressions, CTR, avg position, GSC snapshots, Share of Voice, backlinks |
| **Intelligence** | **Keywords** | `/keywords` | All | 50k+ row virtualized table, debounced `?kwFilter=` search, ideas, CSV import/export, ranking charts |
| **Intelligence** | **Technical audits** | `/audits` | `admin`, `seo_lead`, `analyst` | Queued SSRF-hardened crawl, pixel-width checks, resolve/reopen, task creation, CSV/HTML/PDF exports |
| **Intelligence** | **AI analyst** | `/ai` | All | Self-learning SEO agent, 5 Pre-Flight Critic gates, 1-click feedback, Learning Dashboard, Research Drafts |
| **Delivery** | **Tasks and alerts** | `/tasks` | All | List, Kanban Board (`To do`, `In progress`, `Blocked`, `Done`), My Work, Workload, Alerts, comments & URLs |
| **Delivery** | **Reports** | `/reports` | `admin`, `seo_lead` | Frozen client snapshots, multi-page PDF generation, client approval workflow |
| **Public SSR** | **Audit Share Link** | `/share/audit/{token}` | Public (token) | Dynamic server-side OpenGraph/meta previews for Slack, WhatsApp & LinkedIn (404 when expired/revoked) |

---

## Roles & Permissions (RBAC)

Enforced on **both** the React frontend and PHP API middleware:

| Capability | `admin` | `seo_lead` | `analyst` | `content_writer` |
| :--- | :---: | :---: | :---: | :---: |
| Overview, Clients (view), Websites (view), Keywords, AI Analyst | Yes | Yes | Yes | Yes |
| SEO performance & Technical audits | Yes | Yes | Yes | — |
| Reports (build, PDF, approve for client) | Yes | Yes | — | — |
| Create/Edit/Delete Clients, Websites, Competitors, Projects | Yes | Yes | — | — |
| Create/Edit/Assign/Delete Tasks, Alerts & Workload | Yes | Yes | — | — |
| Update **status**, comment & attach URLs on assigned tasks | Yes | Yes | Yes | Yes |
| Approve/Reject AI Research Drafts & Global Learned Rules | Yes | Yes | — | — |
| Invite team members, activate/deactivate accounts & change roles | Yes | — | — | — |

---

## Key Capabilities

### 1. SSRF-Hardened Technical Crawler
- Asynchronous MySQL job queue (`job_queue`) supporting MySQL 8 `FOR UPDATE SKIP LOCKED` + atomic fallback for MariaDB.
- Pre-resolves DNS, pins IPs via `CURLOPT_RESOLVE`, manually validates up to 5 redirect hops, blocks private/loopback/link-local/cloud-metadata IPv4/IPv6 ranges, respects `robots.txt` (`Disallow` + `Crawl-delay`), enforces 10s timeout, hard 5 MB stream abort, and max 2 concurrent requests per host.
- Measures exact **Arial 20px title pixel width** (`280px–580px`) and **Arial 14px meta description pixel width** (`430px–920px`), validates JSON-LD, detects canonical loops, `hreflang`, missing `alt` attributes, CSR/SPA pages (preventing false thin-content/missing-H1 alerts), and duplicate `content_hash` clusters.
- Private CSV, printable HTML, and multi-page PDF exports stored outside public access in `storage/exports/{workspace_id}/`.

### 2. Deterministic Keyword & Telemetry Engine
- **DataForSEO v3** integration for search volume, CPC, 12-month trends, keyword ideas, and live Top-10 SERP data with **30-day MySQL read-through caching** (`$0.00` repeat query cost).
- **Fallback:** when DataForSEO credentials are unset, automatically extracts keyword ideas from the website's own crawled pages (leaving volume/KD empty rather than guessing).
- **Deterministic SEO Difficulty (0–100):**
  ```text
  KD = 0.45 * logScaledRefDomains + 0.25 * normalizedDomainRank + 0.15 * exactTitleMatchRatio + 0.15 * homepageDominanceRatio
  ```
- **Pure-PHP Google Search Console client** (RS256 service account JWT + OAuth2 refresh token, no heavy Google SDK) + **Google PageSpeed Insights v5** (CrUX LCP, INP, CLS).
- **Honest telemetry priority:** imported `page_metrics` CSV → live `gsc_page_query_snapshots` API data → explicit `"Not available"` / `—`. Sample 30/90-day ranking charts are strictly labeled and never mixed into live traffic KPIs. Manually added competitors display `Manual watchlist (unverified)` and never generate fake Share of Voice.
- **CSV safety:** multiline-safe `fgetcsv` import (2 MB / 5,000-row caps) and formula-injection neutralization (`=`, `+`, `-`, `@`, tab, CR) on export.

### 3. Closed-Loop Self-Learning AI SEO Agent
- **Pure-PHP vector rule retriever:** packs embeddings as binary float32 (`BLOB`), ranks active workspace rules via `cosineSimilarity * log(1 + confidence_weight)`, and injects Top 5 mistake-prevention rules + Top 2 golden episodes (`reward >= 7.0`).
- **5 Hard Pre-Flight Critic Gates (`PreFlightCritic.php`, requires score >= 90):**
  1. Title (`280–580px` + primary keyword stem) & Meta description (`430–920px`, complete sentence — no `...` truncation).
  2. Byte-for-byte **zero-hallucination audit** against verified DB metrics & DOM claims, plus checks blocking **leaked internal client/project names**, **`metaDescription` != `jsonLd.description`**, and **mismatched target URL hosts**.
  3. Proposed page format alignment with dominant Top-5 SERP format.
  4. `>= 80%` coverage of Top-5 competitor `must_cover_entities` with `<= 2.5%` keyword density cap.
  5. Strictly valid JSON-LD with `https://schema.org` `@context` and required `@type`.
- Up to **2 automatic self-repair passes** feed exact failed assertions back to the LLM before saving.
- **1-Click Team Feedback:** *Approve & Mark Applied Live*, *Edit Inline & Save* (diff capture), and *Reject* with 6 reason chips.
- **Nightly Training Crons:**
  - `02:00 AM` (`gsc_outcomes.php`): evaluates Day 14 & Day 28 GSC outcomes (`-10` to `+10` reward), promotes winning rules (`+0.15`), penalizes/auto-archives losing rules (`-0.30`, archived `< 0.40`), and recalibrates industry scoring weights via Spearman rank correlation (`ρ`).
  - `03:00 AM` (`train_agent.php`): distills edits/rejections into vector rules, deduplicates at `0.90` cosine similarity (`+0.25` boost), auto-activates industry rules, and queues global (`*`) rules for `admin`/`seo_lead` review.

---

## Architecture & Repository Layout

```text
public_html/                 # Web root (compiled Vite SPA + PHP entrypoints)
  .htaccess                  # Blocks /app_core/*, /storage/*, dotfiles & .sql/.log/.json; SPA + API routing
  api/index.php              # PHP REST API front controller (auto-detects single-folder & sibling layouts)
  share.php                  # Dynamic SSR OpenGraph/meta injector for /share/audit/{token}
  favicon.svg                # LemonBoard brand app icon
app_core/                    # Private PHP 8.2/8.3 backend (blocked via HTTP 403 if inside web folder)
  bootstrap.php              # Autoloader, strict production config guard, UTC timezone, JSON error handler
  config/
    constants.php            # Worker budgets (50s / 180MB), crawler caps, SSRF CIDR blocklist
    cacert.pem               # TLS CA bundle for outbound cURL requests
    env.example.php          # Template for server-side config/env.php (gitignored)
  cron/
    process_queue.php        # * * * * * MySQL job queue worker, crawls, GSC sync & heartbeat
    gsc_outcomes.php         # 0 2 * * * Day 14/28 GSC evaluator & Spearman weight calibrator
    train_agent.php          # 0 3 * * * Nightly rule distiller & cosine deduplicator
  src/
    Auth/                    # JWT (HS256), rotated refresh sessions, rate limiter, RBAC middleware
    Contracts/               # Strict PHP input validators mirrored by frontend Zod schemas
    Controllers/             # Projects, Clients, Audits, Telemetry, Agent, Delivery
    Core/                    # AppFactory, Router, Database, Crypto (AES-256-GCM), HealthService, ShareRenderer, Tls
    Crawler/                 # SafeHttpClient, BrowserRenderer (gated), DomAnalyzer, ExportService
    Delivery/                # Keywords, rankings, dashboard, tasks, alerts, reports, multi-page PDF, AI drafts
    LearningAgent/           # EmbeddingClient, RuleRetriever, PreFlightCritic, SeoAgent, LearningTrainer
    Queue/                   # JobQueue, CrawlWorker
    Repositories/            # TenantRepository (mandatory workspace_id scoping), Client/Project/Audit repos
    Telemetry/               # DataForSeoClient, GscClient, PsiClient, KdCalculator, SerpGapAnalyzer, SiteKeywordIdeas
database/
  migrations/                # Ordered SQL migrations 001 through 006
  seeds/                     # Initial admin/workspace (001), SEO scoring weights (002), default client (003)
storage/                     # Runtime storage (chmod 750)
  exports/                   # Private workspace-scoped CSV/HTML/PDF exports
  logs/                      # Rotating JSON logs
frontend/                    # React 19 + TypeScript + Zod + TanStack Table/Virtual + Recharts + Vite 8
scripts/
  verify-release.ps1         # Runs all 6 local release gates (php -l, PHPUnit, ESLint, tsc, Vitest, Vite)
  package-cpanel.php         # Builds clean cPanel upload bundles (single-folder.zip, public.zip, private.zip)
  dev-router.php             # Local PHP built-in server router
  dev-sqlite-bootstrap.php   # Local SQLite dev database bootstrapper
tests/
  php/                       # PHPUnit 11 test suite (Auth/Tenant, HostileCrawler, Telemetry/KD, Agent, Delivery, Share/Health)
  frontend/                  # Vitest unit, contract & 50,000-row virtualization tests
```

---

## Local Verification & Testing

### Requirements
- PHP **8.2+** (tested on **8.3.37**) with `pdo_mysql`, `curl`, `dom`, `mbstring`, `openssl`, `fileinfo`, `zip`
- Composer (`app_core/vendor/`)
- Node.js **20+** & npm

### Run All 6 Release Gates (Windows PowerShell)
```powershell
powershell -ExecutionPolicy Bypass -File .\scripts\verify-release.ps1
```
Checks performed:
1. `php -l` syntax check across `app_core/`, `public_html/`, and `tests/php/`
2. PHPUnit 11 suite (`tests/php/`)
3. Frontend ESLint (`eslint src --ext .js,.jsx,.ts,.tsx`)
4. TypeScript typecheck (`tsc --noEmit`)
5. Vitest suite (`tests/frontend/`, incl. 50,000-row virtualization)
6. Vite production build → `public_html/` (entry bundle budget `< 180 KB` gzipped)

### Run Local Preview Server
```powershell
php -S 127.0.0.1:5173 -t public_html scripts/dev-router.php
```

---

## cPanel Production Deployment

LemonBoard supports **both** standard sibling hosting (`app_core/` & `storage/` beside `public_html/`) **and** **single-folder subdomain hosting** (everything inside `/home/USER/subdomain.example.com/` with `app_core/` & `storage/` locked to `HTTP 403 Forbidden`).

### 1. Build the Release Bundle
Pass your exact live HTTPS origin (no trailing slash):
```powershell
php scripts/package-cpanel.php https://lemonboard.example.com
```
Generates `output/cpanel-YYYYMMDD-HHMMSS/` containing:
- `single-folder.zip` — combined public + locked private files for single-folder subdomain hosting
- `public.zip` & `private.zip` — split archives for sibling `public_html/` hosting
- `env.php` — pre-filled origin with freshly generated 32-byte base64 `master_key` & 96-char `jwt_secret`
- `fresh.sql` — full schema (`001`–`006`) + initial workspace/admin + default industry weights (empty DB only)
- `upgrade.sql` — schema migrations only (keeps existing accounts/data)
- `KEEP-LOCAL.txt` — generated fresh admin credentials (**never upload**)

### 2. Deploy in cPanel
1. **Extract archive:** upload & extract `single-folder.zip` directly into your subdomain folder (or `private.zip` in parent + `public.zip` in `public_html/`), then delete the ZIP.
2. **MySQL Database:** in **Manage My Databases**, create DB & user and grant **ALL PRIVILEGES**. In **phpMyAdmin**, select that DB and import **one** file (`fresh.sql` for empty DB, or `upgrade.sql` for upgrade). Never upload `.sql` files to the web folder.
3. **Configure `app_core/config/env.php`:** fill in your cPanel-prefixed `db.database`, `db.username`, `db.password`, and `db.host` (`'localhost'`). Keep `chmod 600`.
4. **Permissions:** set `storage/logs` and `storage/exports` to **`750`** (never `777`).
5. **Cron Jobs:** add the 3 jobs below (adjust `/home2/...` path to match your cPanel Home Directory).
6. **Verify Live:**
   - `GET /api/health` → `"ok": true`, `"db": "ok"`, `"cron.healthy": true`, `"warnings": []`
   - `GET /app_core/bootstrap.php` & `GET /app_core/config/env.php` → **must return `403 Forbidden`**
   - Open `/` → sign in and change the initial admin password (store securely in a password manager).

---

## Environment Configuration (`env.php`)

Template: [`app_core/config/env.example.php`](./app_core/config/env.example.php)

| Key | Purpose |
| :--- | :--- |
| `app.env` / `app.debug` | Must be `'production'` and `false` in production (enforced by `bootstrap.php`) |
| `app.url` / `app.cors_origin` | Exact live HTTPS origin without trailing slash |
| `app.master_key` | 32-byte base64 key used for AES-256-GCM encryption of OAuth/GSC credentials |
| `db.host` / `port` / `database` / `username` / `password` | MySQL 8 / MariaDB credentials (use `'localhost'` on cPanel) |
| `auth.jwt_secret` / `cookie_secure` | Minimum 32-char HMAC secret; `cookie_secure => true` on HTTPS |
| `telemetry.dataforseo_login` / `dataforseo_password` | Optional — enables live volume, CPC, KD & Top-10 SERPs (30-day cached) |
| `telemetry.google_psi_key` | Optional — enables Google PageSpeed Insights v5 CrUX metrics |
| `telemetry.gsc_client_id` / `gsc_client_secret` | Optional — enables Google Search Console OAuth/API sync |
| `llm.provider` / `api_key` / `model` / `embedding_model` | Optional — enables live Gemini/OpenAI agent generation & rule distillation |

---

## Required cPanel Cron Jobs

Replace `HOME_DIR` and `DOMAIN_DIR` with your actual cPanel paths (e.g. `/home2/paintingbydesign/lemonboard.paintingbydesignsydney.com.au`):

```cron
* * * * * /usr/local/bin/php -q /HOME_DIR/DOMAIN_DIR/app_core/cron/process_queue.php
0 2 * * * /usr/local/bin/php -q /HOME_DIR/DOMAIN_DIR/app_core/cron/gsc_outcomes.php
0 3 * * * /usr/local/bin/php -q /HOME_DIR/DOMAIN_DIR/app_core/cron/train_agent.php
```

> If your host's default `/usr/local/bin/php` is older than 8.2, use the versioned binary (e.g. `/usr/local/bin/ea-php83`).

---

## API Overview

All REST endpoints are mounted under `/api/` and return the standard `{ ok, requestId, data, error }` JSON envelope:

- **Health:** `GET /health`
- **Auth & Team:** `POST /auth/login`, `POST /auth/refresh`, `POST /auth/logout`, `GET /auth/me`, `GET /auth/team`, `POST /auth/team/invite`, `PATCH /auth/team/{userId}/role`
- **Clients & Websites:** `/clients`, `/clients/{id}/contacts`, `/clients/{id}/notes`, `/clients/{id}/assignments`, `/clients/{id}/websites`, `/websites/{id}`, `/team-members`, `/projects`
- **Technical Audits & Exports:** `GET|POST /audits`, `GET /audits/{id}`, `PATCH /audits/{id}/issues/resolve`, `POST|GET /audits/{id}/export`, `GET /exports/{id}`
- **Telemetry:** `POST /keywords/research`, `POST /keywords/ideas`, `POST /serp/gap-analysis`, `POST /psi/analyze`, `POST /projects/{id}/gsc-sync`, `GET /projects/{id}/gsc-snapshots`
- **Keywords, Performance & Backlinks:** `/websites/{id}/keywords`, `/import`, `/import-rankings`, `/generate-rankings`, `/export`, `/seo-dashboard`, `/metrics/import`, `/backlinks/import`, `/competitors`
- **Tasks, Alerts & Notifications:** `/tasks`, `/tasks/my`, `/tasks/workload`, `/tasks/{id}`, `/comments`, `/attachments`, `/alerts`, `/notifications`
- **Reports & Share Links:** `/reports`, `/reports/{id}/pdf`, `/reports/{id}/approve`, `/reports/{id}/download`, `POST|DELETE /projects/{id}/share-token`, `POST /projects/{id}/gsc-connect`
- **AI Agent & Drafts:** `POST /agent/generate`, `GET /agent/episodes`, `POST /agent/episodes/{id}/feedback`, `GET /agent/rules`, `PATCH /agent/rules/{id}`, `GET /agent/analytics`, `/ai/workflows`, `/ai/history`, `/ai/generate`, `/ai/history/{id}/review`

---

## Security Posture

- **Tenant isolation:** every repository extends `TenantRepository`, scoping every query to the authenticated `workspace_id`.
- **Auth:** `PASSWORD_BCRYPT` (`cost: 12`), 15-min HS256 JWTs, 30-day SHA-256-hashed refresh cookies (`HttpOnly; Secure; SameSite=Strict`) with replay-attack family revocation, and MySQL-backed login rate limiting (5 fails / 15m).
- **Encryption:** AES-256-GCM (`App\Core\Crypto`) for stored OAuth/GSC credentials; outbound TLS CA verification via `App\Core\Tls`.
- **Crawler hardening:** SSRF IP/CIDR blocklist, DNS pinning, disabled `FOLLOWLOCATION`, bounded memory/time/bytes; headless browser renderer disabled by default unless `SLDM_ENABLE_BROWSER_RENDER=1`.
- **Web security:** `.htaccess` blocks `app_core/`, `storage/`, dotfiles, and `.sql`/`.log`/`.md`/`.json`/`.lock`/`.yml`; strict security headers (`X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`); CSV formula-injection neutralization; zero raw DB errors leaked on `/api/health`.

---

## Troubleshooting

| Symptom | Fix |
| :--- | :--- |
| `503 configuration_required` | Confirm `app_core/config/env.php` exists and contains no placeholder passwords/keys, with `debug => false` and `cookie_secure => true`. |
| `500 internal_error` on `/api/health` | Check the latest JSON line in `storage/logs/`. Verify cPanel-prefixed DB name/user, `host => 'localhost'`, and `ALL PRIVILEGES`. |
| Yellow **Worker Health Warning** banner | Verify the every-minute `process_queue.php` cron path matches your cPanel Home Directory; wait 2 minutes and refresh `/api/health`. |
| Audits stay at `Queued` | Confirm cron ticks every minute and PHP CLI is 8.2/8.3 (`ea-php83` if needed). |
| `Too many attempts` on `/login` | Wait 15 minutes or run `DELETE FROM auth_rate_limits;` in phpMyAdmin (LemonBoard DB only). |
| `503 llm_not_configured` | Add `llm.api_key` to `app_core/config/env.php` (use **Research Drafts** while unconfigured). |
| Share link returns `404` | Token expired or revoked — generate a new share token on the project. |
| Organic traffic shows `Not available` | Connect Search Console & sync, or import a Page Metrics CSV (LemonBoard never fabricates metrics). |

---

*LemonBoard SEO Operations Platform — Complete Documentation*
