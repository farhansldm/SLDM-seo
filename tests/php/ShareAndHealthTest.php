<?php

declare(strict_types=1);

namespace Tests;

use App\Core\AppFactory;
use App\Core\Database;
use App\Core\HealthService;
use App\Core\Request;
use App\Core\ShareRenderer;
use PDO;
use PHPUnit\Framework\TestCase;

final class ShareAndHealthTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = Database::connect([
            'driver' => 'sqlite',
            'path' => ':memory:',
        ]);
        $this->createSchema($this->pdo);
    }

    public function testShareRendererInjectsEscapedDynamicMetaTagsAndHandlesMissingTokens(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $wsId = '11111111-1111-4111-8111-1111111111a1';
        $projId = '55555555-5555-4555-8555-5555555555a1';
        $auditId = '77777777-7777-4777-8777-7777777777a1';
        $token = 'auditsharetoken1234567890abcdef12';

        $this->pdo->prepare('INSERT INTO workspaces (id, name, created_at) VALUES (?, ?, ?)')->execute([$wsId, 'SLDM', $now]);
        $this->pdo->prepare(
            "INSERT INTO projects (id, workspace_id, domain, name, status, seo_score, share_token, created_at)
             VALUES (?, ?, 'rrcw.com.au', 'RRCW \"Coatings\" <Script>', 'active', 72, ?, ?)"
        )->execute([$projId, $wsId, $token, $now]);
        $this->pdo->prepare(
            "INSERT INTO audit_runs (id, workspace_id, project_id, status, health_score, total_pages, pages_crawled, issues_critical, issues_high, completed_at, created_at)
             VALUES (?, ?, ?, 'completed', 91, 24, 24, 1, 3, ?, ?)"
        )->execute([$auditId, $wsId, $projId, $now, $now]);

        $template = "<!doctype html><html><head><title>SEO Agency Platform</title></head><body><div id=\"root\"></div></body></html>";
        $renderer = new ShareRenderer($this->pdo);

        $ok = $renderer->renderAuditShareHtml($token, $template, 'https://seo.example.com');
        $this->assertTrue($ok['found']);
        $this->assertSame(200, $ok['statusCode']);
        $this->assertStringContainsString('SEO Health 91/100', $ok['html']);
        $this->assertStringContainsString('<meta property="og:title" content="RRCW &quot;Coatings&quot; &lt;Script&gt; (rrcw.com.au)', $ok['html']);
        $this->assertStringContainsString('24 crawled pages (1 critical, 3 high-priority issues)', $ok['html']);
        $this->assertStringContainsString('https://seo.example.com/share/audit/' . $token, $ok['html']);
        $this->assertStringNotContainsString('<Script>', $ok['html']);

        $missing = $renderer->renderAuditShareHtml('nonexistent_token_value', $template, 'https://seo.example.com');
        $this->assertFalse($missing['found']);
        $this->assertSame(404, $missing['statusCode']);
        $this->assertStringContainsString('noindex, nofollow', $missing['html']);
        $this->assertStringContainsString('LemonBoard', $ok['html']);

        // Expired share token must return 404
        $expiredToken = 'expiredsharetoken1234567890abcde';
        $this->pdo->prepare(
            "INSERT INTO projects (id, workspace_id, domain, name, status, seo_score, share_token, share_token_expires_at, created_at)
             VALUES (?, ?, 'expired.com.au', 'Expired Site', 'active', 80, ?, ?, ?)"
        )->execute(['55555555-5555-4555-8555-5555555555e9', $wsId, $expiredToken, gmdate('Y-m-d H:i:s', time() - 3600), $now]);
        $expired = $renderer->renderAuditShareHtml($expiredToken, $template, 'https://seo.example.com');
        $this->assertFalse($expired['found']);
        $this->assertSame(404, $expired['statusCode']);
        $this->assertStringContainsString('noindex, nofollow', $expired['html']);
    }

    public function testHealthServiceDetectsFreshStaleAndMissingCronHeartbeats(): void
    {
        $tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sldm_health_' . bin2hex(random_bytes(4));
        $exportsDir = $tmpRoot . DIRECTORY_SEPARATOR . 'exports';
        $logsDir = $tmpRoot . DIRECTORY_SEPARATOR . 'logs';
        mkdir($exportsDir, 0750, true);
        mkdir($logsDir, 0750, true);

        $cfg = [
            'storage' => [
                'exports_path' => $exportsDir,
                'logs_path' => $logsDir,
            ],
        ];
        $now = 1796800000;

        // 1. Missing heartbeat -> degraded
        $missing = HealthService::check($this->pdo, $cfg, $now);
        $this->assertSame(200, $missing['statusCode']);
        $this->assertSame('degraded', $missing['payload']['status']);
        $this->assertFalse($missing['payload']['cron']['healthy']);
        $this->assertNull($missing['payload']['cron']['ageSeconds']);

        // 2. Fresh heartbeat (60s ago <= 180s) -> ok
        $this->pdo->prepare("INSERT INTO system_heartbeats (service_key, last_ran_at, meta_json) VALUES ('cron_queue_worker', ?, '{}')")
            ->execute([gmdate('Y-m-d H:i:s', $now - 60)]);
        $fresh = HealthService::check($this->pdo, $cfg, $now);
        $this->assertSame('ok', $fresh['payload']['status']);
        $this->assertTrue($fresh['payload']['cron']['healthy']);
        $this->assertSame(60, $fresh['payload']['cron']['ageSeconds']);
        $this->assertTrue($fresh['payload']['storage']['exportsWritable']);
        $this->assertTrue($fresh['payload']['storage']['logsWritable']);

        // 3. Stale heartbeat (240s ago > 180s) -> degraded
        $this->pdo->prepare("UPDATE system_heartbeats SET last_ran_at = ? WHERE service_key = 'cron_queue_worker'")
            ->execute([gmdate('Y-m-d H:i:s', $now - 240)]);
        $stale = HealthService::check($this->pdo, $cfg, $now);
        $this->assertSame('degraded', $stale['payload']['status']);
        $this->assertFalse($stale['payload']['cron']['healthy']);
        $this->assertSame(240, $stale['payload']['cron']['ageSeconds']);
        $this->assertNotEmpty($stale['payload']['warnings']);

        // 4. Router /health route check
        $router = AppFactory::createRouter($this->pdo, $cfg + [
            'auth' => ['jwt_secret' => 'test-phase6-secret-min-32-chars-ok'],
        ]);
        $resp = $router->dispatch(new Request('GET', '/health'));
        $this->assertSame(200, $resp->status());
        $this->assertSame('ok', $resp->payload()['data']['db']);
        $this->assertSame(6, $resp->payload()['data']['phase']);

        @rmdir($exportsDir);
        @rmdir($logsDir);
        @rmdir($tmpRoot);
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE workspaces (id TEXT PRIMARY KEY, name TEXT NOT NULL, default_country_code TEXT NOT NULL DEFAULT "AU", default_location_code INTEGER NOT NULL DEFAULT 2036, created_at TEXT NOT NULL)');
        $pdo->exec("CREATE TABLE projects (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, client_id TEXT NULL, domain TEXT NOT NULL, name TEXT NOT NULL, industry_tag TEXT NOT NULL DEFAULT 'general', status TEXT NOT NULL DEFAULT 'active', seo_score INTEGER NULL, last_audit_at TEXT NULL, share_token TEXT NULL UNIQUE, share_token_expires_at TEXT NULL, created_at TEXT NOT NULL)");
        $pdo->exec("CREATE TABLE audit_runs (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', health_score INTEGER NULL, total_pages INTEGER NOT NULL DEFAULT 0, pages_crawled INTEGER NOT NULL DEFAULT 0, issues_critical INTEGER NOT NULL DEFAULT 0, issues_high INTEGER NOT NULL DEFAULT 0, completed_at TEXT NULL, created_at TEXT NOT NULL)");
        $pdo->exec('CREATE TABLE system_heartbeats (service_key TEXT PRIMARY KEY, last_ran_at TEXT NOT NULL, meta_json TEXT NULL)');
    }
}
