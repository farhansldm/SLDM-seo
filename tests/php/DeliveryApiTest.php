<?php

declare(strict_types=1);

namespace Tests;

use App\Core\AppFactory;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use PDO;
use PHPUnit\Framework\TestCase;

final class DeliveryApiTest extends TestCase
{
    private PDO $pdo;
    private Router $router;
    private string $workspaceId = '11111111-1111-4111-8111-111111111111';
    private string $userId = '22222222-2222-4222-8222-222222222222';
    private string $projectId = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        $this->pdo = Database::connect(['driver' => 'sqlite', 'path' => ':memory:']);
        $this->createSchema();
        $now = gmdate('Y-m-d H:i:s');
        $hash = password_hash('DeliveryPass123!', PASSWORD_BCRYPT, ['cost' => 4]);
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->workspaceId, 'SLDM Delivery', 'AU', 2036, $now]);
        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->userId, 'lead@sldm.com', $hash, 'Lead User', $now]);
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$this->workspaceId, $this->userId, 'seo_lead', $now]);
        $this->pdo->prepare('INSERT INTO projects (id, workspace_id, domain, name, industry_tag, status, share_token, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->projectId, $this->workspaceId, 'rrcw.com.au', 'RRCW', 'local_service', 'active', 'oldtokenoldtokenoldtokenoldtoken', $now]);
        $this->router = AppFactory::createRouter($this->pdo, [
            'app' => ['debug' => true, 'cors_origin' => 'http://localhost', 'master_key' => 'phpunit-delivery-master-key-32b'],
            'auth' => [
                'jwt_secret' => 'delivery-suite-jwt-secret-32chars!!',
                'access_ttl_seconds' => 900,
                'refresh_ttl_days' => 30,
                'cookie_secure' => false,
            ],
        ]);
    }

    public function testKeywordTaskDashboardReportAndShareFlows(): void
    {
        $token = $this->login();

        $created = $this->dispatch('POST', '/websites/' . $this->projectId . '/keywords', [
            'keyword' => 'ceramic coating parramatta',
            'searchVolume' => 1200,
            'difficulty' => 42,
            'intent' => 'commercial',
            'location' => 'Australia',
        ], $token);
        $this->assertSame(201, $created->status(), json_encode($created->payload()));
        $keywordId = $created->payload()['data']['keyword']['id'];

        $sample = $this->dispatch('POST', '/websites/' . $this->projectId . '/keywords/generate-rankings', ['days' => 30], $token);
        $this->assertSame(200, $sample->status(), json_encode($sample->payload()));
        $this->assertNotNull($sample->payload()['data']['keywords'][0]['movement']['latest']);

        $list = $this->dispatch('GET', '/websites/' . $this->projectId . '/keywords?q=ceramic', [], $token);
        $this->assertSame(200, $list->status());
        $this->assertCount(1, $list->payload()['data']['keywords']);

        $task = $this->dispatch('POST', '/tasks', [
            'title' => 'Fix title width',
            'clientId' => $this->workspaceId,
            'websiteId' => $this->projectId,
            'priority' => 'high',
            'assignedTo' => $this->userId,
            'deadline' => gmdate('Y-m-d H:i:s', time() - 3600),
        ], $token);
        $this->assertSame(201, $task->status(), json_encode($task->payload()));

        $tasks = $this->dispatch('GET', '/tasks', [], $token);
        $this->assertSame('Fix title width', $tasks->payload()['data']['tasks'][0]['title']);
        $this->assertSame('rrcw.com.au', $tasks->payload()['data']['tasks'][0]['website']['domain'] ?? null);

        $alerts = $this->dispatch('GET', '/alerts?status=open', [], $token);
        $this->assertNotEmpty($alerts->payload()['data']['alerts']);

        $dashboard = $this->dispatch('GET', '/websites/' . $this->projectId . '/seo-dashboard', [], $token);
        $this->assertSame(200, $dashboard->status(), json_encode($dashboard->payload()));
        $this->assertSame(1, $dashboard->payload()['data']['kpis']['rankingMovement']['measured']);
        $this->assertSame(1, $dashboard->payload()['data']['kpis']['tasks']['overdue']);

        $metrics = $this->dispatch('POST', '/websites/' . $this->projectId . '/metrics/import', [
            'csv' => "date,url,clicks,impressions,ctr,position,organicSessions\n2026-12-01,https://rrcw.com.au/,10,100,10%,4.2,12",
        ], $token);
        $this->assertSame(1, $metrics->payload()['data']['imported']);

        $report = $this->dispatch('POST', '/reports', [
            'clientId' => $this->workspaceId,
            'title' => 'December snapshot',
            'periodStart' => '2026-12-01',
            'periodEnd' => '2026-12-14',
        ], $token);
        $this->assertSame(201, $report->status(), json_encode($report->payload()));
        $reportId = $report->payload()['data']['report']['id'];
        $this->assertSame('rrcw.com.au', str_contains((string) $report->payload()['data']['report']['summary'], 'rrcw.com.au') ? 'rrcw.com.au' : '');

        $pdf = $this->dispatch('POST', '/reports/' . $reportId . '/pdf', [], $token);
        $this->assertNotNull($pdf->payload()['data']['report']['pdfUrl']);
        $download = $this->dispatch('GET', '/reports/' . $reportId . '/download', [], $token);
        $this->assertStringStartsWith('%PDF', (string) $download->rawBody());

        $workflows = $this->dispatch('GET', '/ai/workflows', [], $token);
        $this->assertCount(6, $workflows->payload()['data']['workflows']);
        $draft = $this->dispatch('POST', '/ai/generate', [
            'type' => 'content_brief',
            'instructions' => 'Focus on ceramic coating.',
            'websiteId' => $this->projectId,
            'clientId' => $this->workspaceId,
        ], $token);
        $this->assertSame(201, $draft->status(), json_encode($draft->payload()));
        $this->assertStringContainsString('ceramic coating', strtolower((string) $draft->payload()['data']['request']['outputText']));

        $share = $this->dispatch('POST', '/projects/' . $this->projectId . '/share-token', [], $token);
        $this->assertSame(200, $share->status(), json_encode($share->payload()));
        $this->assertSame(32, strlen((string) $share->payload()['data']['shareToken']));

        $gsc = $this->dispatch('POST', '/projects/' . $this->projectId . '/gsc-connect', [
            'propertyUri' => 'sc-domain:rrcw.com.au',
            'refreshToken' => '1//test-refresh',
        ], $token);
        $this->assertTrue($gsc->payload()['data']['credentialsStored']);

        $this->dispatch('DELETE', '/keywords/' . $keywordId, [], $token);
        $after = $this->dispatch('GET', '/websites/' . $this->projectId . '/keywords', [], $token);
        $this->assertSame([], $after->payload()['data']['keywords']);
    }

    private function login(): string
    {
        $res = $this->dispatch('POST', '/auth/login', [
            'email' => 'lead@sldm.com',
            'password' => 'DeliveryPass123!',
        ]);
        $this->assertSame(200, $res->status(), json_encode($res->payload()));

        return (string) $res->payload()['data']['accessToken'];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(string $method, string $path, array $body = [], string $token = ''): Response
    {
        $query = [];
        $cleanPath = $path;
        $question = strpos($path, '?');
        if ($question !== false) {
            $cleanPath = substr($path, 0, $question);
            parse_str(substr($path, $question + 1), $query);
        }
        $headers = $token !== '' ? ['authorization' => 'Bearer ' . $token] : [];

        return $this->router->dispatch(new Request($method, $cleanPath, $headers, $query, $body, [], '127.0.0.1', 'PHPUnit'));
    }

    private function createSchema(): void
    {
        $this->pdo->exec('CREATE TABLE workspaces (id TEXT PRIMARY KEY, name TEXT NOT NULL, default_country_code TEXT NOT NULL, default_location_code INTEGER NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, full_name TEXT NOT NULL, is_active INTEGER NOT NULL, last_login_at TEXT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE workspace_members (workspace_id TEXT NOT NULL, user_id TEXT NOT NULL, role TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (workspace_id, user_id))');
        $this->pdo->exec('CREATE TABLE auth_sessions (id TEXT PRIMARY KEY, user_id TEXT NOT NULL, workspace_id TEXT NOT NULL, token_family_id TEXT NOT NULL, refresh_token_hash TEXT NOT NULL UNIQUE, ip_address TEXT NOT NULL, user_agent TEXT NOT NULL, expires_at TEXT NOT NULL, revoked_at TEXT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE auth_rate_limits (rate_key TEXT PRIMARY KEY, attempts INTEGER NOT NULL, window_expires_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE projects (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, client_id TEXT NULL, domain TEXT NOT NULL, name TEXT NOT NULL, industry_tag TEXT NOT NULL, status TEXT NOT NULL, seo_score INTEGER NULL, share_token TEXT NULL, share_token_expires_at TEXT NULL, gsc_property_uri TEXT NULL, gsc_oauth_tokens_enc TEXT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE tracked_keywords (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, group_id TEXT NULL, keyword TEXT NOT NULL, search_volume INTEGER NULL, difficulty INTEGER NULL, cpc REAL NULL, intent TEXT NOT NULL, device TEXT NOT NULL, location TEXT NOT NULL, language_code TEXT NOT NULL, source TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE keyword_groups (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, name TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE keyword_rankings (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, keyword_id TEXT NOT NULL, rank_position INTEGER NULL, source TEXT NOT NULL, recorded_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE page_metrics (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, metric_date TEXT NOT NULL, url TEXT NOT NULL, clicks INTEGER NOT NULL, impressions INTEGER NOT NULL, ctr REAL NOT NULL, average_position REAL NULL, organic_traffic INTEGER NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE competitors (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, name TEXT NOT NULL, domain TEXT NOT NULL, priority TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE competitor_keywords (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, competitor_id TEXT NOT NULL, keyword TEXT NOT NULL, rank_position INTEGER NULL, recorded_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE backlinks (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, source_url TEXT NOT NULL, target_url TEXT NOT NULL, anchor_text TEXT NOT NULL, domain_authority INTEGER NULL, is_dofollow INTEGER NOT NULL, discovered_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE tasks (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, title TEXT NOT NULL, description TEXT NULL, status TEXT NOT NULL, priority TEXT NOT NULL, category TEXT NOT NULL, assigned_to TEXT NULL, deadline TEXT NULL, created_by TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE task_comments (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, task_id TEXT NOT NULL, author_id TEXT NULL, comment TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE task_attachments (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, task_id TEXT NOT NULL, file_url TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE alerts (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, task_id TEXT NULL, title TEXT NOT NULL, severity TEXT NOT NULL, status TEXT NOT NULL, created_at TEXT NOT NULL, resolved_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE notifications (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, user_id TEXT NOT NULL, message TEXT NOT NULL, is_read INTEGER NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE client_reports (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, title TEXT NOT NULL, status TEXT NOT NULL, period_start TEXT NOT NULL, period_end TEXT NOT NULL, summary TEXT NOT NULL, report_data_json TEXT NOT NULL, pdf_blob BLOB NULL, approved_at TEXT NULL, created_by TEXT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE ai_research_drafts (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, request_type TEXT NOT NULL, instructions TEXT NOT NULL, output_text TEXT NOT NULL, status TEXT NOT NULL, review_status TEXT NOT NULL, provider TEXT NOT NULL, model TEXT NOT NULL, duration_ms INTEGER NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE crawled_pages (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, url TEXT NOT NULL, title TEXT NULL, h1 TEXT NULL)');
        $this->pdo->exec('CREATE TABLE audit_runs (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, issues_critical INTEGER NOT NULL DEFAULT 0, health_score INTEGER NULL, created_at TEXT NOT NULL)');
    }
}
