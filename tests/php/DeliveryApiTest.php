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

    public function testGscFallbackReportTargetingCsvInjectionTaskRbacAndKeywordDupGuard(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $analystId = '99999999-9999-4999-8999-999999999999';
        $secondProjectId = '88888888-8888-4888-8888-888888888888';

        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$analystId, 'analyst@sldm.com', password_hash('AnalystPass123!', PASSWORD_BCRYPT, ['cost' => 4]), 'Analyst User', $now]);
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$this->workspaceId, $analystId, 'analyst', $now]);
        $this->pdo->prepare('INSERT INTO projects (id, workspace_id, domain, name, industry_tag, status, seo_score, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$secondProjectId, $this->workspaceId, 'second.com.au', 'Second Site', 'saas', 'active', 94, $now]);
        $this->pdo->prepare('INSERT INTO audit_runs (id, workspace_id, project_id, issues_critical, issues_resolved, health_score, created_at) VALUES (?, ?, ?, 1, 7, 94, ?)')
            ->execute(['77777777-7777-4777-8777-777777777777', $this->workspaceId, $secondProjectId, $now]);
        $this->pdo->prepare(
            'INSERT INTO gsc_page_query_snapshots (id, workspace_id, project_id, snapshot_date, page_url, page_url_hash, query_text, query_hash, clicks, impressions, ctr, avg_position, source, synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 42, 420, 0.1, 3.5, ?, ?)'
        )->execute(['66666666-6666-4666-8666-666666666666', $this->workspaceId, $secondProjectId, '2026-12-20', 'https://second.com.au/', hash('sha256', 'https://second.com.au/'), 'seo audit', hash('sha256', 'seo audit'), 'gsc_api', $now]);

        $leadToken = $this->login();
        $analystToken = (string) $this->dispatch('POST', '/auth/login', [
            'email' => 'analyst@sldm.com',
            'password' => 'AnalystPass123!',
        ])->payload()['data']['accessToken'];

        // 1. Live GSC snapshots populate seoDashboard() even when page_metrics CSV is empty
        $dash = $this->dispatch('GET', '/websites/' . $secondProjectId . '/seo-dashboard', [], $leadToken);
        $this->assertSame(200, $dash->status());
        $this->assertSame(42, $dash->payload()['data']['kpis']['clicks']);
        $this->assertSame(420, $dash->payload()['data']['kpis']['impressions']);
        $this->assertSame(42, $dash->payload()['data']['kpis']['organicTraffic']);
        $this->assertSame('gsc_api', $dash->payload()['data']['freshness']['source']);

        // 2. createReport honors websiteId and pulls audit_runs.issues_resolved
        $rep = $this->dispatch('POST', '/reports', [
            'websiteId' => $secondProjectId,
            'title' => 'Second Site Report',
            'periodStart' => '2026-12-01',
            'periodEnd' => '2026-12-24',
        ], $leadToken);
        $this->assertSame(201, $rep->status());
        $this->assertStringContainsString('second.com.au', (string) $rep->payload()['data']['report']['summary']);
        $this->assertSame(7, $rep->payload()['data']['report']['reportData']['technicalHealth']['resolvedIssues']);
        $this->assertSame(42, $rep->payload()['data']['report']['reportData']['performance']['clicks']);

        // 3. Duplicate keyword on PATCH returns 409; CSV export neutralizes formulas
        $k1 = $this->dispatch('POST', '/websites/' . $secondProjectId . '/keywords', ['keyword' => 'alpha term'], $leadToken);
        $k2 = $this->dispatch('POST', '/websites/' . $secondProjectId . '/keywords', ['keyword' => '=SUM(A1:A2)'], $leadToken);
        $this->assertSame(201, $k1->status());
        $this->assertSame(201, $k2->status());
        $dupPatch = $this->dispatch('PATCH', '/keywords/' . $k2->payload()['data']['keyword']['id'], ['keyword' => 'alpha term'], $leadToken);
        $this->assertSame(409, $dupPatch->status());
        $csv = $this->dispatch('GET', '/websites/' . $secondProjectId . '/keywords/export', [], $leadToken);
        $this->assertStringContainsString("'=SUM(A1:A2)", (string) $csv->rawBody());

        // 4. Competitor upsert updates priority cleanly
        $c1 = $this->dispatch('POST', '/websites/' . $secondProjectId . '/competitors', ['name' => 'Rival A', 'domain' => 'https://rival.com.au/page', 'priority' => 'low'], $leadToken);
        $c2 = $this->dispatch('POST', '/websites/' . $secondProjectId . '/competitors', ['name' => 'Rival Updated', 'domain' => 'rival.com.au', 'priority' => 'high'], $leadToken);
        $this->assertSame($c1->payload()['data']['competitor']['id'], $c2->payload()['data']['competitor']['id']);
        $this->assertSame('high', $c2->payload()['data']['competitor']['priority']);

        // 5. Task RBAC, distinct Owner vs Assignee & empty-title guard
        $assignedTask = $this->dispatch('POST', '/tasks', [
            'title' => 'Fix canonical',
            'websiteId' => $secondProjectId,
            'ownerId' => $this->userId,
            'assignedTo' => $analystId,
        ], $leadToken);
        $this->assertSame($this->userId, $assignedTask->payload()['data']['task']['ownerId']);
        $this->assertSame($analystId, $assignedTask->payload()['data']['task']['assignedTo']);
        $this->assertSame('Lead User', $assignedTask->payload()['data']['task']['owner']['fullName']);
        $this->assertSame('Analyst User', $assignedTask->payload()['data']['task']['assignee']['fullName']);

        $otherTask = $this->dispatch('POST', '/tasks', [
            'title' => 'Lead only task',
            'websiteId' => $secondProjectId,
            'assignedTo' => $this->userId,
        ], $leadToken);
        $assignedId = $assignedTask->payload()['data']['task']['id'];
        $otherId = $otherTask->payload()['data']['task']['id'];

        // Updating Owner must leave Assignee untouched, and vice versa
        $ownerUpdated = $this->dispatch('PATCH', '/tasks/' . $assignedId, ['ownerId' => $analystId], $leadToken);
        $this->assertSame(200, $ownerUpdated->status());
        $this->assertSame($analystId, $ownerUpdated->payload()['data']['task']['ownerId']);
        $this->assertSame($analystId, $ownerUpdated->payload()['data']['task']['assignedTo']);
        $ownerRestored = $this->dispatch('PATCH', '/tasks/' . $assignedId, ['ownerId' => $this->userId], $leadToken);
        $this->assertSame($this->userId, $ownerRestored->payload()['data']['task']['ownerId']);
        $this->assertSame($analystId, $ownerRestored->payload()['data']['task']['assignedTo']);

        $this->assertSame(200, $this->dispatch('PATCH', '/tasks/' . $assignedId, ['status' => 'in_progress'], $analystToken)->status());
        $this->assertSame(403, $this->dispatch('PATCH', '/tasks/' . $assignedId, ['title' => 'Hijacked'], $analystToken)->status());
        $this->assertSame(403, $this->dispatch('PATCH', '/tasks/' . $assignedId, ['ownerId' => $analystId], $analystToken)->status());
        $this->assertSame(403, $this->dispatch('PATCH', '/tasks/' . $otherId, ['status' => 'done'], $analystToken)->status());
        $this->assertSame(422, $this->dispatch('PATCH', '/tasks/' . $assignedId, ['title' => '   '], $leadToken)->status());
    }

    public function testRealWorldCsvImportsAndGscConnection(): void
    {
        $token = $this->login();

        // 1. Track a keyword first so GSC Queries CSV updates its real ranking position
        $this->dispatch('POST', '/websites/' . $this->projectId . '/keywords', ['keyword' => 'car wash parramatta'], $token);

        // 2. Real Google Search Console Pages CSV (Top pages + comma numbers + % CTR)
        $gscPagesCsv = "Top pages,Clicks,Impressions,CTR,Position\n\"https://rrcw.com.au/\",\"1,234\",\"10,000\",12.34%,4.2\nhttps://rrcw.com.au/ceramic,200,2000,10%,6.8\n";
        $pagesRes = $this->dispatch('POST', '/websites/' . $this->projectId . '/metrics/import', ['csv' => $gscPagesCsv], $token);
        $this->assertSame(200, $pagesRes->status(), json_encode($pagesRes->payload()));
        $this->assertSame(2, $pagesRes->payload()['data']['imported']);

        // 3. Real Google Search Console Queries CSV (Top queries -> gsc_page_query_snapshots + updates tracked keyword rank)
        $gscQueriesCsv = "Top queries,Clicks,Impressions,CTR,Position\ncar wash parramatta,85,1200,7.08%,3.4\ndetailing sydney,40,600,6.67%,9.1\n";
        $queriesRes = $this->dispatch('POST', '/websites/' . $this->projectId . '/metrics/import', ['csv' => $gscQueriesCsv], $token);
        $this->assertSame(200, $queriesRes->status(), json_encode($queriesRes->payload()));
        $this->assertSame(2, $queriesRes->payload()['data']['imported']);
        $this->assertSame(1, $queriesRes->payload()['data']['matchedRankings']);

        $kwDash = $this->dispatch('GET', '/websites/' . $this->projectId . '/keywords', [], $token);
        $this->assertSame(3, $kwDash->payload()['data']['keywords'][0]['movement']['latest']);

        // 4. Ahrefs TSV backlinks export (tab delimiter + Referring page URL + DR + Nofollow)
        $ahrefsTsv = "Referring page URL\tTarget URL\tAnchor\tDomain Rating\tNofollow\n"
            . "https://blog.example.com/cars\thttps://rrcw.com.au/\tbest wash\t62\tfalse\n"
            . "https://forum.example.com/t/1\thttps://rrcw.com.au/\tclick here\t28\ttrue\n";
        $blRes = $this->dispatch('POST', '/websites/' . $this->projectId . '/backlinks/import', ['csv' => $ahrefsTsv], $token);
        $this->assertSame(200, $blRes->status(), json_encode($blRes->payload()));
        $this->assertSame(2, $blRes->payload()['data']['imported']);

        // Re-importing the same backlinks skips duplicates instead of double-counting
        $blDup = $this->dispatch('POST', '/websites/' . $this->projectId . '/backlinks/import', ['csv' => $ahrefsTsv], $token);
        $this->assertSame(200, $blDup->status());
        $this->assertSame(0, $blDup->payload()['data']['imported']);
        $this->assertSame(2, $blDup->payload()['data']['skippedDuplicates']);

        // 5. GSC Links domain-only CSV (Site -> normalized https://.../)
        $gscLinksCsv = "Site,Links,Pages\nnews.example.com.au,14,3\n";
        $gscBlRes = $this->dispatch('POST', '/websites/' . $this->projectId . '/backlinks/import', ['csv' => $gscLinksCsv], $token);
        $this->assertSame(200, $gscBlRes->status(), json_encode($gscBlRes->payload()));
        $this->assertSame(1, $gscBlRes->payload()['data']['imported']);

        // 6. Unmatched CSV returns clear 422 instead of silently importing 0
        $badCsv = "foo,bar\n1,2\n";
        $badMetrics = $this->dispatch('POST', '/websites/' . $this->projectId . '/metrics/import', ['csv' => $badCsv], $token);
        $this->assertSame(422, $badMetrics->status());
        $this->assertStringContainsString('0 rows matched', (string) $badMetrics->payload()['error']['message']);

        // 7. Connect GSC with raw serviceAccountJson string & verify dashboard flags
        $saJson = json_encode(['client_email' => 'ranklemon@demo.iam.gserviceaccount.com', 'private_key' => '-----BEGIN PRIVATE KEY-----\ntest\n-----END PRIVATE KEY-----']);
        $conn = $this->dispatch('POST', '/projects/' . $this->projectId . '/gsc-connect', [
            'propertyUri' => 'sc-domain:rrcw.com.au',
            'serviceAccountJson' => $saJson,
        ], $token);
        $this->assertSame(200, $conn->status(), json_encode($conn->payload()));
        $this->assertTrue($conn->payload()['data']['credentialsStored']);

        $dash = $this->dispatch('GET', '/websites/' . $this->projectId . '/seo-dashboard', [], $token);
        $this->assertSame(200, $dash->status());
        $this->assertTrue($dash->payload()['data']['gscConnected']);
        $this->assertSame('sc-domain:rrcw.com.au', $dash->payload()['data']['gscPropertyUri']);
        $this->assertSame(3, $dash->payload()['data']['kpis']['backlinks']);
        $this->assertSame(1434, $dash->payload()['data']['kpis']['clicks']);
        $this->assertSame('Top 3', $dash->payload()['data']['trends']['distribution'][0]['bucket']);
        $this->assertSame(1, $dash->payload()['data']['trends']['distribution'][0]['count']);

        // 8. Disconnect GSC clears encrypted credentials
        $disc = $this->dispatch('DELETE', '/projects/' . $this->projectId . '/gsc-connect', [], $token);
        $this->assertSame(200, $disc->status());
        $this->assertFalse($disc->payload()['data']['gscConnected']);

        // 9. Headerless keyword import strips trailing numbers into metric columns & defaults location to Australia (not Global)
        $kwImport = $this->dispatch('POST', '/websites/' . $this->projectId . '/keywords/import', [
            'csv' => "mobile car detailing sydney 1,400 32 \$2.50\n",
        ], $token);
        $this->assertSame(200, $kwImport->status(), json_encode($kwImport->payload()));
        $this->assertSame(1, $kwImport->payload()['data']['imported']);
        $importedRow = null;
        foreach ($kwImport->payload()['data']['keywords'] as $kwItem) {
            if (str_contains((string) $kwItem['keyword'], 'mobile car detailing sydney')) {
                $importedRow = $kwItem;
                break;
            }
        }
        $this->assertNotNull($importedRow);
        $this->assertSame('mobile car detailing sydney', $importedRow['keyword']);
        $this->assertSame(1400, $importedRow['searchVolume']);
        $this->assertSame(32, $importedRow['difficulty']);
        $this->assertSame(2.5, (float) $importedRow['cpc']);
        $this->assertSame('Australia', $importedRow['location']);

        // 10. AI audit summary includes real audit findings & livePageReadings marks JS-rendered SPA consistently
        $now = gmdate('Y-m-d H:i:s');
        $runId = '55555555-5555-4555-8555-555555555555';
        $this->pdo->prepare(
            'INSERT INTO audit_runs (id, workspace_id, project_id, status, pages_crawled, issues_critical, issues_high, issues_medium, issues_low, issues_resolved, health_score, completed_at, created_at)
             VALUES (?, ?, ?, ?, 1, 1, 0, 1, 0, 0, 62, ?, ?)'
        )->execute([$runId, $this->workspaceId, $this->projectId, 'completed', $now, $now]);
        $this->pdo->prepare(
            'INSERT INTO crawled_pages (id, workspace_id, project_id, audit_run_id, url, status_code, title, h1, word_count, canonical_status, issues_json)
             VALUES (?, ?, ?, ?, ?, 200, ?, NULL, 0, ?, ?)'
        )->execute([
            '44444444-4444-4444-8444-444444444444',
            $this->workspaceId,
            $this->projectId,
            $runId,
            'https://rrcw.com.au/',
            'RR Car Wash',
            'missing',
            json_encode([
                ['checkType' => 'missing_canonical', 'severity' => 'medium', 'description' => 'Indexable page lacks a rel="canonical" link.', 'recommendation' => 'Add a self-referencing canonical URL.'],
                ['checkType' => 'client_rendered_content', 'severity' => 'medium', 'description' => 'Page renders primary content via client-side JavaScript.', 'recommendation' => 'Pre-render critical H1 and copy.'],
            ]),
        ]);

        $dashAfterAudit = $this->dispatch('GET', '/websites/' . $this->projectId . '/seo-dashboard', [], $token);
        $this->assertTrue($dashAfterAudit->payload()['data']['liveReadings']['pages'][0]['isClientRendered']);

        $aiAudit = $this->dispatch('POST', '/ai/generate', [
            'websiteId' => $this->projectId,
            'type' => 'audit_summary',
            'instructions' => 'Summarize urgent fixes.',
        ], $token);
        $this->assertSame(201, $aiAudit->status(), json_encode($aiAudit->payload()));
        $outputText = (string) $aiAudit->payload()['data']['request']['outputText'];
        $this->assertStringContainsString('62/100', $outputText);
        $this->assertStringContainsString('rel="canonical"', $outputText);

        // 11. Pasted GSC-style line with trailing clicks/impressions/CTR%/position strips stats cleanly
        $gscDirtyImport = $this->dispatch('POST', '/websites/' . $this->projectId . '/keywords/import', [
            'csv' => "any car wash open near me 1 3 33.33% 5\n",
        ], $token);
        $this->assertSame(200, $gscDirtyImport->status());
        $cleanRow = null;
        foreach ($gscDirtyImport->payload()['data']['keywords'] as $kwItem) {
            if ($kwItem['keyword'] === 'any car wash open near me') {
                $cleanRow = $kwItem;
                break;
            }
        }
        $this->assertNotNull($cleanRow);
        $this->assertNull($cleanRow['searchVolume']);

        // 12. AI history filters cleanly by websiteId so switching projects does not mix drafts
        $otherProj = '88888888-8888-4888-8888-888888888888';
        $this->pdo->prepare('INSERT INTO projects (id, workspace_id, domain, name, industry_tag, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$otherProj, $this->workspaceId, 'other.com.au', 'Other Site', 'general', 'active', $now]);
        $this->dispatch('POST', '/ai/generate', ['websiteId' => $otherProj, 'type' => 'audit_summary'], $token);
        $histA = $this->dispatch('GET', '/ai/history?websiteId=' . $this->projectId, [], $token);
        $this->assertSame(1, count($histA->payload()['data']['requests']));
        $this->assertStringContainsString('rrcw.com.au', (string) $histA->payload()['data']['requests'][0]['outputText']);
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
        $this->pdo->exec('CREATE TABLE tasks (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, title TEXT NOT NULL, description TEXT NULL, status TEXT NOT NULL, priority TEXT NOT NULL, category TEXT NOT NULL, owner_id TEXT NULL, assigned_to TEXT NULL, deadline TEXT NULL, created_by TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE task_comments (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, task_id TEXT NOT NULL, author_id TEXT NULL, comment TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE task_attachments (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, task_id TEXT NOT NULL, file_url TEXT NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE alerts (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, task_id TEXT NULL, title TEXT NOT NULL, severity TEXT NOT NULL, status TEXT NOT NULL, created_at TEXT NOT NULL, resolved_at TEXT NULL)');
        $this->pdo->exec('CREATE TABLE notifications (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, user_id TEXT NOT NULL, message TEXT NOT NULL, is_read INTEGER NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE client_reports (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, title TEXT NOT NULL, status TEXT NOT NULL, period_start TEXT NOT NULL, period_end TEXT NOT NULL, summary TEXT NOT NULL, report_data_json TEXT NOT NULL, pdf_blob BLOB NULL, approved_at TEXT NULL, created_by TEXT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE ai_research_drafts (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, request_type TEXT NOT NULL, instructions TEXT NOT NULL, output_text TEXT NOT NULL, status TEXT NOT NULL, review_status TEXT NOT NULL, provider TEXT NOT NULL, model TEXT NOT NULL, duration_ms INTEGER NOT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE crawled_pages (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, audit_run_id TEXT NULL, url TEXT NOT NULL, status_code INTEGER NOT NULL DEFAULT 200, title TEXT NULL, h1 TEXT NULL, word_count INTEGER NOT NULL DEFAULT 0, canonical_status TEXT NOT NULL DEFAULT "ok", issues_json TEXT NULL)');
        $this->pdo->exec('CREATE TABLE audit_runs (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, status TEXT NOT NULL DEFAULT "completed", pages_crawled INTEGER NOT NULL DEFAULT 0, issues_critical INTEGER NOT NULL DEFAULT 0, issues_high INTEGER NOT NULL DEFAULT 0, issues_medium INTEGER NOT NULL DEFAULT 0, issues_low INTEGER NOT NULL DEFAULT 0, issues_resolved INTEGER NOT NULL DEFAULT 0, health_score INTEGER NULL, completed_at TEXT NULL, created_at TEXT NOT NULL)');
        $this->pdo->exec('CREATE TABLE gsc_page_query_snapshots (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, snapshot_date TEXT NOT NULL, page_url TEXT NOT NULL, page_url_hash TEXT NOT NULL, query_text TEXT NOT NULL, query_hash TEXT NOT NULL, clicks INTEGER NOT NULL DEFAULT 0, impressions INTEGER NOT NULL DEFAULT 0, ctr REAL NOT NULL DEFAULT 0, avg_position REAL NOT NULL DEFAULT 0, source TEXT NOT NULL DEFAULT "gsc_api", synced_at TEXT NOT NULL)');
    }
}
