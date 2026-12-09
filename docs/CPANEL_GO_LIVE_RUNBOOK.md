# SLDM-seo cPanel Go-Live Runbook

Follow this runbook in order when deploying SLDM-seo to cPanel (`Apache + PHP 8.2+ + MySQL 8.0 / MariaDB 10.6+ + Cron`).

---

## 1. Prerequisites on cPanel

- **PHP Version:** PHP `8.2` or `8.3` with extensions enabled: `pdo_mysql`, `curl`, `openssl`, `mbstring`, `dom`, `libxml`, `json`.
- **Database:** MySQL `8.0+` or MariaDB `10.6+`.
- **CLI Tools:** SSH / cPanel Terminal with `php` and `composer`.

---

## 2. Create MySQL Database & User (cPanel -> MySQL Databases)

1. Open **MySQL Databases** in cPanel.
2. Create a database, e.g. `cpaneluser_sldm_seo` (use `utf8mb4` / `utf8mb4_unicode_ci`).
3. Create a dedicated MySQL user, e.g. `cpaneluser_sldm_app`, with a strong random password.
4. Assign **ALL PRIVILEGES** for `cpaneluser_sldm_app` on `cpaneluser_sldm_seo`.

---

## 3. Import Migrations & Seeds in Exact Order (phpMyAdmin or MySQL CLI)

Select `cpaneluser_sldm_seo` in **phpMyAdmin -> Import** and execute the SQL files in this strict order:

1. `database/migrations/001_core_auth_and_projects.sql`
2. `database/migrations/002_queue_and_crawler.sql`
3. `database/migrations/003_seo_telemetry_cache.sql`
4. `database/migrations/004_self_learning_agent.sql`
5. `database/seeds/001_initial_admin.sql` *(creates initial workspace + default admin account; change password immediately after first login!)*
6. `database/seeds/002_default_seo_weights.sql` *(seeds baseline industry ranking weights for `general`, `saas`, `ecommerce`, `local_service`, `healthcare`, `finance`)*

Verify via SQL query:

```sql
SHOW TABLES;
SELECT industry_tag, weight_ref_domains, weight_domain_rank FROM seo_scoring_weights;
```

---

## 4. Deploy Code via `.cpanel.yml` & Configure `app_core/config/env.php`

1. Point cPanel **Git Version Control** to this repository; `.cpanel.yml` automatically:
   - Creates `/home/$USER/storage/exports` and `/home/$USER/storage/logs` with `chmod 750`.
   - Syncs `app_core/` to `/home/$USER/app_core/` **without overwriting** your live `config/env.php`.
   - Runs `composer install --no-dev --optimize-autoloader` inside `/home/$USER/app_core/`.
   - Syncs compiled `public_html/` assets, `.htaccess`, `api/index.php`, and `share.php` into `/home/$USER/public_html/`.
2. Copy `app_core/config/env.example.php` to `/home/$USER/app_core/config/env.php` and set every production key:

```php
<?php
return [
    'app' => [
        'env' => 'production',
        'debug' => false,
        'url' => 'https://seo.yourcompany.com',
        'cors_origin' => 'https://seo.yourcompany.com',
        // 32 random bytes base64-encoded (used for AES-256-GCM OAuth token encryption):
        // php -r "echo base64_encode(random_bytes(32));"
        'master_key' => '<REPLACE_WITH_32_BYTE_BASE64>',
    ],
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'cpaneluser_sldm_seo',
        'username' => 'cpaneluser_sldm_app',
        'password' => '<MYSQL_USER_PASSWORD>',
        'charset' => 'utf8mb4',
    ],
    'auth' => [
        // 64-char hex/random HMAC secret: php -r "echo bin2hex(random_bytes(32));"
        'jwt_secret' => '<REPLACE_WITH_64_CHAR_SECRET>',
        'access_ttl_seconds' => 900,
        'refresh_ttl_days' => 30,
        'cookie_secure' => true,
    ],
    'telemetry' => [
        'dataforseo_login' => '<DATAFORSEO_LOGIN>',
        'dataforseo_password' => '<DATAFORSEO_PASSWORD>',
        'google_psi_key' => '<GOOGLE_PSI_API_KEY>',
        'gsc_client_id' => '<GOOGLE_OAUTH_CLIENT_ID>',
        'gsc_client_secret' => '<GOOGLE_OAUTH_CLIENT_SECRET>',
    ],
    'llm' => [
        'provider' => 'gemini', // or 'openai'
        'api_key' => '<GEMINI_OR_OPENAI_API_KEY>',
        'model' => 'gemini-4-hydrogen',
        'embedding_model' => 'text-embedding-004',
        'timeout_seconds' => 30,
    ],
];
```

Lock permissions on `env.php`:

```bash
chmod 600 /home/$USER/app_core/config/env.php
```

---

## 5. Configure the 3 Required cPanel Cron Jobs

Open **cPanel -> Cron Jobs** and add these exact 3 commands (replace `YOUR_CPANEL_USER`):

| Schedule | Frequency | Command | Purpose |
| :--- | :--- | :--- | :--- |
| `* * * * *` | Every minute | `/usr/local/bin/php -q /home/YOUR_CPANEL_USER/app_core/cron/process_queue.php >/dev/null 2>&1` | Claims crawl & GSC sync jobs with `flock()`, 50s/180MB guard, writes `cron_queue_worker` heartbeat |
| `0 2 * * *` | Daily 02:00 UTC | `/usr/local/bin/php -q /home/YOUR_CPANEL_USER/app_core/cron/gsc_outcomes.php >/dev/null 2>&1` | Evaluates 14d/28d `applied_live` agent episodes against GSC & recalibrates Spearman industry weights |
| `0 3 * * *` | Daily 03:00 UTC | `/usr/local/bin/php -q /home/YOUR_CPANEL_USER/app_core/cron/train_agent.php >/dev/null 2>&1` | Diffs team edits/rejects, extracts learned rules, deduplicates at cosine `>= 0.90` |

> [!TIP]
> If your host places PHP CLI at `/usr/bin/php` instead of `/usr/local/bin/php`, verify via `which php` in SSH.

---

## 6. Post-Deploy Verification Checklist

1. **API & Cron Heartbeat Health:**  
   Fetch `https://seo.yourcompany.com/api/health`. Confirm:
   - `"db": "ok"`
   - `"storage": { "exportsWritable": true, "logsWritable": true }`
   - `"cron": { "serviceKey": "cron_queue_worker", "healthy": true, "ageSeconds": <= 180 }`
2. **SSR White-Label Share Link:**  
   Fetch `https://seo.yourcompany.com/share/audit/{valid_project_share_token}` via `curl -s` and confirm `<title>` and `<meta property="og:title">` contain the project domain and live SEO health score.
3. **Full PHPUnit Verification on Server:**  
   Run inside `/home/$USER`:
   ```bash
   cd /home/$USER/app_core && composer install --dev && cd /home/$USER
   find app_core public_html tests/php -name "*.php" -exec php -l {} +
   php app_core/vendor/bin/phpunit tests/php
   ```
4. **First Login Security:**  
   Log in with the seeded admin email from `001_initial_admin.sql`, immediately rotate password, and verify the admin cron health banner disappears once minute 1 cron finishes.
