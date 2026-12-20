<?php

declare(strict_types=1);

namespace Tests;

use App\Core\AppFactory;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use App\Queue\CrawlWorker;
use App\Queue\JobQueue;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HostileCrawlerTest extends TestCase
{
    private PDO $pdo;
    private Router $router;
    private string $exportsDir;
    private string $wsAId = '11111111-1111-4111-8111-1111111111a1';
    private string $wsBId = '22222222-2222-4222-8222-2222222222b2';
    private string $adminAId = '33333333-3333-4333-8333-3333333333a1';
    private string $adminBId = '44444444-4444-4444-8444-4444444444b2';
    private string $projAId = '55555555-5555-4555-8555-5555555555a1';

    protected function setUp(): void
    {
        $this->pdo = Database::connect([
            'driver' => 'sqlite',
            'path' => ':memory:',
        ]);
        $this->createSchema($this->pdo);
        $this->seedData();

        $this->exportsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sldm_phase3_exports_' . bin2hex(random_bytes(4));
        @mkdir($this->exportsDir, 0750, true);

        $this->router = AppFactory::createRouter($this->pdo, [
            'app' => ['debug' => true],
            'auth' => [
                'jwt_secret' => 'phpunit-phase3-secret-at-least-32-chars!',
                'access_ttl_seconds' => 900,
                'refresh_ttl_days' => 30,
                'cookie_secure' => true,
            ],
            'storage' => [
                'exports_path' => $this->exportsDir,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->exportsDir)) {
            $this->removeDirectoryRecursive($this->exportsDir);
        }
    }

    /** Scenario 1: Direct SSRF IPv4, IPv6, IPv4-mapped IPv6, integer/hex obfuscated IPs, and metadata hosts */
    public function testBlocksDirectSsrfPrivateAndMetadataIps(): void
    {
        $transportCalled = 0;
        $client = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static function () use (&$transportCalled): array {
                $transportCalled++;
                return ['statusCode' => 200, 'headers' => [], 'body' => 'should never run'];
            }
        );

        $blockedUrls = [
            'http://127.0.0.1/server-status',
            'http://10.0.0.8/internal',
            'http://172.16.10.2/admin',
            'http://192.168.1.1/router',
            'http://169.254.169.254/latest/meta-data/iam/security-credentials/',
            'http://[::1]/',
            'http://[fc00::1]/',
            'http://[fe80::1]/',
            'http://[::ffff:127.0.0.1]/',
            'http://[::ffff:169.254.169.254]/latest/meta-data/',
            'http://2130706433/',
            'http://0x7f000001/',
            'http://localhost/env',
            'http://metadata.google.internal/computeMetadata/v1/',
        ];

        foreach ($blockedUrls as $url) {
            try {
                $client->fetch($url);
                $this->fail("Expected SSRF rejection for URL: {$url}");
            } catch (RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }

        $this->assertSame(0, $transportCalled, 'Transport must never be called for direct SSRF URLs.');
    }

    /** Scenario 2: Non-HTTP schemes, embedded credentials, and non-80/443 ports */
    public function testBlocksUnsafeNonHttpSchemesCredentialsAndPorts(): void
    {
        $client = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static fn (): array => ['statusCode' => 200, 'headers' => [], 'body' => 'nope']
        );

        foreach ([
            'file:///etc/passwd',
            'ftp://example.com/file.txt',
            'gopher://127.0.0.1:6379/_INFO',
            'javascript:alert(1)',
            'https://user:pass@example.com/',
            'https://example.com:8443/secret',
            'http://example.com:22/',
        ] as $url) {
            try {
                $client->fetch($url);
                $this->fail("Expected scheme/port/credential rejection for {$url}");
            } catch (RuntimeException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    /** Scenario 3: DNS rebinding / mixed public+private A/AAAA answers fail closed before fetch */
    public function testBlocksDnsRebindingMixedPublicAndPrivateRecords(): void
    {
        $transportCalled = 0;
        $client = new SafeHttpClient(
            static fn (): array => ['93.184.216.34', '169.254.169.254'],
            static function () use (&$transportCalled): array {
                $transportCalled++;
                return ['statusCode' => 200, 'headers' => [], 'body' => 'ok'];
            }
        );

        try {
            $client->fetch('https://rebind.attacker.example/');
            $this->fail('Expected DNS fail-closed when any record resolves to metadata IP.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SSRF guard blocked', $e->getMessage());
        }
        $this->assertSame(0, $transportCalled);
    }

    /** Scenario 4: 302 redirect hop to 127.0.0.1 blocked before 2nd hop connects */
    public function testBlocks302RedirectHopToLocalhost127001(): void
    {
        $hopsSeen = [];
        $client = new SafeHttpClient(
            static fn (string $host): array => $host === 'evil.example' ? ['93.184.216.34'] : ['127.0.0.1'],
            static function (array $req) use (&$hopsSeen): array {
                $hopsSeen[] = $req['url'];
                return [
                    'statusCode' => 302,
                    'headers' => ['location' => 'http://127.0.0.1/internal-admin'],
                    'body' => '',
                ];
            }
        );

        try {
            $client->fetch('https://evil.example/start');
            $this->fail('Expected 302 -> 127.0.0.1 redirect to be blocked.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SSRF guard blocked', $e->getMessage());
        }
        $this->assertCount(1, $hopsSeen, 'Only initial public hop may touch transport before blocking redirect target.');
    }

    /** Scenario 5: 302 redirect hop to cloud metadata 169.254.169.254 blocked before 2nd hop */
    public function testBlocks302RedirectHopToCloudMetadata169254169254(): void
    {
        $hopsSeen = [];
        $client = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static function (array $req) use (&$hopsSeen): array {
                $hopsSeen[] = $req['url'];
                return [
                    'statusCode' => 302,
                    'headers' => ['location' => 'http://169.254.169.254/latest/meta-data/'],
                    'body' => '',
                ];
            }
        );

        try {
            $client->fetch('https://redirect.example/aws');
            $this->fail('Expected 302 -> 169.254.169.254 redirect to be blocked.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SSRF guard blocked', $e->getMessage());
        }
        $this->assertCount(1, $hopsSeen);
    }

    /** Scenario 6: 6-hop redirect chain and circular loop aborted cleanly */
    public function testAbortsSixHopRedirectChainAndLoop(): void
    {
        $client = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static function (array $req): array {
                preg_match('#/hop-(\d+)#', $req['url'], $m);
                $next = ((int) ($m[1] ?? 0)) + 1;
                return [
                    'statusCode' => 302,
                    'headers' => ['location' => "/hop-{$next}"],
                    'body' => '',
                ];
            }
        );

        try {
            $client->fetch('https://chain.example/hop-0');
            $this->fail('Expected >5 redirect hops to throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('maximum redirect limit of 5', $e->getMessage());
        }

        // Circular 2-hop loop
        $loopClient = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static fn (array $req): array => [
                'statusCode' => 301,
                'headers' => ['location' => str_ends_with($req['url'], '/a') ? '/b' : '/a'],
                'body' => '',
            ]
        );

        try {
            $loopClient->fetch('https://loop.example/a');
            $this->fail('Expected redirect loop exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Redirect loop detected', $e->getMessage());
        }
    }

    /** Scenario 7: > 5 MB stream response aborted cleanly + CURLOPT_RESOLVE DNS pinning check */
    public function testAbortsOversizedOverFiveMegabyteResponseAndPinsDns(): void
    {
        $observedResolve = '';
        $client = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static function (array $req) use (&$observedResolve): array {
                $observedResolve = $req['resolveEntry'];
                return [
                    'statusCode' => 200,
                    'headers' => ['content-type' => 'text/html'],
                    'body' => str_repeat('A', 5242881), // 5 MB + 1 byte
                ];
            }
        );

        try {
            $client->fetch('https://bloat.example/huge-page');
            $this->fail('Expected >5 MB body size exception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('5242880 bytes', $e->getMessage());
        }
        $this->assertSame('bloat.example:443:93.184.216.34', $observedResolve);
    }

    /** Scenario 8: robots.txt Disallow/Allow precedence, Crawl-delay, and Sitemap extraction */
    public function testParsesRobotsTxtRulesAndPrecedenceAccurately(): void
    {
        $robots = SafeHttpClient::parseRobotsTxt(
            "User-agent: *\n"
            . "Disallow: /wp-admin/\n"
            . "Disallow: /private*\n"
            . "Allow: /private/public-guide\n"
            . "Crawl-delay: 1.5\n"
            . "Sitemap: https://example.com/sitemap.xml\n"
        );

        $this->assertFalse($robots['disallowAll']);
        $this->assertSame(1.5, $robots['crawlDelay']);
        $this->assertSame(['https://example.com/sitemap.xml'], $robots['sitemaps']);
        $this->assertFalse(SafeHttpClient::isPathAllowed('/wp-admin/settings.php', $robots['rules']));
        $this->assertFalse(SafeHttpClient::isPathAllowed('/private-notes', $robots['rules']));
        $this->assertTrue(SafeHttpClient::isPathAllowed('/private/public-guide', $robots['rules']));
        $this->assertTrue(SafeHttpClient::isPathAllowed('/services/detailing', $robots['rules']));
    }

    /** Scenario 9: Malformed HTML parsed cleanly without warnings, exact Arial pixel widths & SPA guard */
    public function testParsesMalformedHtmlWithoutWarningsAndMeasuresPixelWidths(): void
    {
        $dom = new DomAnalyzer();
        $shortWidth = $dom->measureArialPixelWidth('Hi', DomAnalyzer::TITLE_FONT_PX);
        $validTitle = 'RR Car Wash Parramatta | Ceramic Coating & Detailing';
        $validWidth = $dom->measureArialPixelWidth($validTitle, DomAnalyzer::TITLE_FONT_PX);
        $this->assertLessThan(DomAnalyzer::TITLE_MIN_PX, $shortWidth);
        $this->assertGreaterThanOrEqual(DomAnalyzer::TITLE_MIN_PX, $validWidth);
        $this->assertLessThanOrEqual(DomAnalyzer::TITLE_MAX_PX, $validWidth);

        $brokenHtml = '<html><head><title>Broken Title</title>'
            . '<meta name="description" content="Too short"></head>'
            . '<body><div><p>Unclosed <span>tags everywhere<ul><li>One<li>Two';
        $res = $dom->analyze('https://broken.example/', 'https://broken.example/', 200, $brokenHtml);

        $this->assertSame('Broken Title', $res['title']);
        $types = array_column($res['issues'], 'checkType');
        $this->assertContains('short_title', $types);
        $this->assertContains('short_meta_description', $types);
        $this->assertContains('missing_h1', $types);
        $this->assertSame(0, libxml_get_errors() === [] ? 0 : count(libxml_get_errors()));

        // CSR / React SPA shell safeguard: must NOT falsely raise missing_h1 / thin_content
        $spaHtml = '<!doctype html><html><head><title>' . $validTitle . '</title></head>'
            . '<body><div id="root"></div><script type="module" src="/assets/app.js"></script></body></html>';
        $spaRes = $dom->analyze('https://spa.example/', 'https://spa.example/', 200, $spaHtml);
        $this->assertTrue($spaRes['isClientRendered']);
        $spaTypes = array_column($spaRes['issues'], 'checkType');
        $this->assertContains('client_rendered_content', $spaTypes);
        $this->assertNotContains('missing_h1', $spaTypes);
        $this->assertNotContains('thin_content', $spaTypes);
    }

    /** Scenario 10: Broken JSON-LD and invalid/duplicate hreflang detection */
    public function testDetectsBrokenJsonLdAndInvalidHreflang(): void
    {
        $dom = new DomAnalyzer();
        $html = <<<'HTML'
<!doctype html>
<html>
<head>
  <title>Car Wash Services Parramatta | Book Ceramic Coating</title>
  <meta name="description" content="Professional car wash, interior steam sanitizing, and ceramic paint protection in Parramatta with transparent booking options.">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="canonical" href="https://site.example/services">
  <link rel="alternate" hreflang="en-AU" href="https://site.example/services">
  <link rel="alternate" hreflang="en-AU" href="https://site.example/au/services">
  <link rel="alternate" hreflang="english-australia" href="https://site.example/bad">
  <script type="application/ld+json">{ "@context": "https://schema.org", "@type": "LocalBusiness", broken_json }</script>
  <script type="application/ld+json">{ "@context": "https://schema.org", "@type": "Service" }</script>
</head>
<body>
  <h1>Ceramic Coating Services in Parramatta</h1>
  <img src="/hero.jpg">
</body>
</html>
HTML;

        $res = $dom->analyze('https://site.example/services', 'https://site.example/services', 200, $html);
        $this->assertContains('Service', $res['schemaTypes']);
        $this->assertNotEmpty($res['jsonLdErrors']);
        $this->assertSame(1, $res['imagesMissingAlt']);

        $types = array_column($res['issues'], 'checkType');
        $this->assertContains('invalid_structured_data', $types);
        $this->assertContains('hreflang_issue', $types);
        $this->assertContains('image_alt_issue', $types);
    }

    /** Scenario 11: Canonical loops, duplicate content_hash clusters, full CrawlWorker run, memory < 64 MB */
    public function testCrawlWorkerDetectsCanonicalLoopDuplicateContentAndStaysUnderMemoryBudget(): void
    {
        $dom = new DomAnalyzer();
        $dupParagraph = implode(' ', array_fill(0, 60, 'ceramic coating paint protection parramatta detailing'));
        $pagesMap = [
            'https://rrcw.com.au/robots.txt' => [
                'statusCode' => 200,
                'body' => "User-agent: *\nSitemap: https://rrcw.com.au/sitemap.xml\n",
            ],
            'https://rrcw.com.au/sitemap.xml' => [
                'statusCode' => 200,
                'body' => '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
                    . '<url><loc>https://rrcw.com.au/</loc></url>'
                    . '<url><loc>https://rrcw.com.au/page-a</loc></url>'
                    . '<url><loc>https://rrcw.com.au/page-b</loc></url>'
                    . '</urlset>',
            ],
            'https://rrcw.com.au/' => [
                'statusCode' => 200,
                'body' => '<html><head><title>RR Car Wash Parramatta | Detailing &amp; Wash</title>'
                    . '<meta name="description" content="Trusted Parramatta car wash and ceramic paint protection specialists offering hand wash, cut &amp; polish, and interior care.">'
                    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
                    . '<link rel="canonical" href="https://rrcw.com.au/">'
                    . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"AutoWash"}</script>'
                    . '</head><body><h1>RR Car Wash Parramatta</h1><p>' . $dupParagraph . '</p></body></html>',
            ],
            'https://rrcw.com.au/page-a' => [
                'statusCode' => 200,
                'body' => '<html><head><title>Page A Detailing Services Parramatta</title>'
                    . '<link rel="canonical" href="https://rrcw.com.au/page-b">'
                    . '</head><body><h1>Page A</h1><p>' . str_repeat('unique alpha content ', 30) . '</p></body></html>',
            ],
            'https://rrcw.com.au/page-b' => [
                'statusCode' => 200,
                'body' => '<html><head><title>Duplicate Wash Package Parramatta</title>'
                    . '<link rel="canonical" href="https://rrcw.com.au/page-a">'
                    . '</head><body><h1>RR Car Wash Parramatta</h1><p>' . $dupParagraph . '</p></body></html>',
            ],
        ];

        $http = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static function (array $req) use ($pagesMap): array {
                $item = $pagesMap[$req['url']] ?? ['statusCode' => 404, 'body' => ''];
                return [
                    'statusCode' => $item['statusCode'],
                    'headers' => ['content-type' => 'text/html; charset=utf-8'],
                    'body' => $item['body'],
                ];
            }
        );

        $tokenA = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');
        $trigger = $this->dispatch('POST', '/audits', [
            'projectId' => $this->projAId,
            'maxPages' => 10,
        ], ['authorization' => 'Bearer ' . $tokenA]);
        $this->assertSame(202, $trigger->status());
        $auditRunId = $trigger->payload()['data']['crawlRun']['id'];

        $queue = new JobQueue($this->pdo);
        $job = $queue->claimNext('phpunit-worker');
        $this->assertNotNull($job);

        $worker = new CrawlWorker($this->pdo, $queue, $http, $dom);
        $result = $worker->handleJob($job);

        $this->assertSame(3, $result['pagesCrawled']);
        $this->assertGreaterThan(0, $result['healthScore']);
        $this->assertLessThan(100, $result['healthScore']);

        // Assert canonical loop & duplicate content_hash clusters detected in DB
        $detail = $this->dispatch('GET', '/audits/' . $auditRunId, [], ['authorization' => 'Bearer ' . $tokenA]);
        $this->assertSame(200, $detail->status());
        $runData = $detail->payload()['data'];
        $this->assertSame('completed', $runData['run']['status']);
        $this->assertGreaterThanOrEqual(1, $runData['run']['diagnostics']['canonicalLoops']);
        $this->assertGreaterThanOrEqual(1, $runData['run']['diagnostics']['duplicateClusters']);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage(true));
    }

    /** Scenario 12: Stale queue lock recovery, retry/dead backoff, private exports & cross-workspace isolation */
    public function testQueueStaleLockRecoveryAndPrivateExportsIsolation(): void
    {
        $queue = new JobQueue($this->pdo);

        // 1. Seed a stale processing job with attempts=1 (should be requeued to pending)
        $requeueJob = $queue->enqueue($this->wsAId, $this->projAId, 'crawl_audit', ['auditRunId' => 'run-1'], 3);
        $staleTime = gmdate('Y-m-d H:i:s', time() - 900); // 15 min ago
        $this->pdo->prepare("UPDATE job_queue SET status = 'processing', attempts = 1, locked_at = ?, locked_by = 'dead-worker' WHERE id = ?")
            ->execute([$staleTime, $requeueJob['id']]);

        // 2. Seed a stale processing job that already exhausted max_attempts=2 (should move to 'dead')
        $deadJob = $queue->enqueue($this->wsAId, $this->projAId, 'crawl_audit', ['auditRunId' => 'run-2'], 2);
        $this->pdo->prepare("UPDATE job_queue SET status = 'processing', attempts = 2, locked_at = ?, locked_by = 'dead-worker-2' WHERE id = ?")
            ->execute([$staleTime, $deadJob['id']]);

        $recovered = $queue->recoverStaleLocks(10);
        $this->assertSame(1, $recovered['requeued']);
        $this->assertSame(1, $recovered['deadLettered']);

        $requeuedRow = $queue->findScoped($this->wsAId, $requeueJob['id']);
        $deadRow = $queue->findScoped($this->wsAId, $deadJob['id']);
        $this->assertSame('pending', $requeuedRow['status']);
        $this->assertSame('dead', $deadRow['status']);

        // Retry backoff on failure -> 'pending' then 'dead'
        $claimed = $queue->claimNext('retry-worker');
        $this->assertSame($requeueJob['id'], $claimed['id']);
        $this->assertSame('pending', $queue->markFailedOrRetry($claimed['id'], 'Transient timeout'));

        $this->pdo->prepare("UPDATE job_queue SET available_at = ? WHERE id = ?")
            ->execute([gmdate('Y-m-d H:i:s', time() - 5), $claimed['id']]);
        $claimed2 = $queue->claimNext('retry-worker');
        $this->assertSame('dead', $queue->markFailedOrRetry($claimed2['id'], 'Permanent failure on attempt 3'));

        // Heartbeat write works across drivers
        $queue->recordHeartbeat('cron_queue_worker', ['processedJobs' => 2]);
        $hbCount = (int) $this->pdo->query("SELECT COUNT(*) FROM system_heartbeats WHERE service_key = 'cron_queue_worker'")->fetchColumn();
        $this->assertSame(1, $hbCount);

        // Private export storage & cross-workspace tenant isolation
        $tokenA = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');
        $tokenB = $this->loginToken('admin-b@other.com', 'OtherPass123!');

        $trigger = $this->dispatch('POST', '/audits', ['projectId' => $this->projAId], ['authorization' => 'Bearer ' . $tokenA]);
        $runId = $trigger->payload()['data']['crawlRun']['id'];
        $job = $queue->claimNext('export-worker');

        $formulaTitle = '=CMD|calc';
        $http = new SafeHttpClient(
            static fn (): array => ['93.184.216.34'],
            static fn (array $req): array => [
                'statusCode' => 200,
                'headers' => [],
                'body' => str_contains($req['url'], 'sitemap.xml')
                    ? ''
                    : "<html><head><title>{$formulaTitle}</title></head><body><h1>Hello</h1></body></html>",
            ]
        );
        (new CrawlWorker($this->pdo, $queue, $http, new DomAnalyzer()))->handleJob($job);

        foreach (['csv', 'html', 'pdf'] as $fmt) {
            $expRes = $this->dispatch('POST', "/audits/{$runId}/export", ['format' => $fmt], ['authorization' => 'Bearer ' . $tokenA]);
            $this->assertSame(201, $expRes->status());
            $exp = $expRes->payload()['data']['export'];

            // Download allowed for Workspace A
            $dlA = $this->dispatch('GET', "/exports/{$exp['id']}", [], ['authorization' => 'Bearer ' . $tokenA]);
            $this->assertSame(200, $dlA->status());
            $body = (string) $dlA->rawBody();
            if ($fmt === 'csv') {
                $this->assertStringContainsString("'=CMD|calc", $body);
            } elseif ($fmt === 'pdf') {
                $this->assertStringStartsWith('%PDF-1.4', $body);
            } else {
                $this->assertStringContainsString('<html', $body);
            }

            // Cross-workspace download blocked with 404
            $dlB = $this->dispatch('GET', "/exports/{$exp['id']}", [], ['authorization' => 'Bearer ' . $tokenB]);
            $this->assertSame(404, $dlB->status());
        }

        // Cross-workspace audit detail blocked with 404
        $this->assertSame(404, $this->dispatch('GET', "/audits/{$runId}", [], ['authorization' => 'Bearer ' . $tokenB])->status());
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     */
    private function dispatch(string $method, string $path, array $body = [], array $headers = []): Response
    {
        return $this->router->dispatch(new Request($method, $path, $headers, [], $body, [], '127.0.0.1', 'PHPUnit/11.0'));
    }

    private function loginToken(string $email, string $password): string
    {
        $res = $this->dispatch('POST', '/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
        $this->assertSame(200, $res->status());
        return (string) $res->payload()['data']['accessToken'];
    }

    private function seedData(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->wsAId, 'SLDM A', 'AU', 2036, $now]);
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->wsBId, 'Other B', 'AU', 2036, $now]);

        $hashA = password_hash('AdminPass123!', PASSWORD_BCRYPT, ['cost' => 12]);
        $hashB = password_hash('OtherPass123!', PASSWORD_BCRYPT, ['cost' => 12]);

        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->adminAId, 'admin-a@sldm.com', $hashA, 'Admin A', $now]);
        $this->pdo->prepare('INSERT INTO users (id, email, password_hash, full_name, is_active, created_at) VALUES (?, ?, ?, ?, 1, ?)')
            ->execute([$this->adminBId, 'admin-b@other.com', $hashB, 'Admin B', $now]);

        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$this->wsAId, $this->adminAId, 'admin', $now]);
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$this->wsBId, $this->adminBId, 'admin', $now]);

        $this->pdo->prepare(
            "INSERT INTO projects (id, workspace_id, domain, name, industry_tag, status, created_at) VALUES (?, ?, 'rrcw.com.au', 'RRCW', 'automotive', 'active', ?)"
        )->execute([$this->projAId, $this->wsAId, $now]);
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE workspaces (id TEXT PRIMARY KEY, name TEXT NOT NULL, default_country_code TEXT NOT NULL DEFAULT "AU", default_location_code INTEGER NOT NULL DEFAULT 2036, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE users (id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, full_name TEXT NOT NULL, is_active INTEGER NOT NULL DEFAULT 1, last_login_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec("CREATE TABLE workspace_members (workspace_id TEXT NOT NULL, user_id TEXT NOT NULL, role TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (workspace_id, user_id))");
        $pdo->exec('CREATE TABLE auth_sessions (id TEXT PRIMARY KEY, user_id TEXT NOT NULL, workspace_id TEXT NOT NULL, token_family_id TEXT NOT NULL, refresh_token_hash TEXT NOT NULL UNIQUE, ip_address TEXT NOT NULL, user_agent TEXT NOT NULL, expires_at TEXT NOT NULL, revoked_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE auth_rate_limits (rate_key TEXT PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 1, window_expires_at TEXT NOT NULL)');
        $pdo->exec("CREATE TABLE projects (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, client_id TEXT NULL, domain TEXT NOT NULL, name TEXT NOT NULL, industry_tag TEXT NOT NULL DEFAULT 'general', cms TEXT NULL, business_category TEXT NULL, primary_country TEXT NULL, preferred_locale TEXT NULL DEFAULT 'en-AU', target_location_code INTEGER NOT NULL DEFAULT 2036, target_language_code TEXT NOT NULL DEFAULT 'en', target_locations_json TEXT NULL, target_search_engines_json TEXT NULL, status TEXT NOT NULL DEFAULT 'active', seo_score INTEGER NULL, last_audit_at TEXT NULL, gsc_property_uri TEXT NULL, gsc_oauth_tokens_enc TEXT NULL, share_token TEXT NULL UNIQUE, created_at TEXT NOT NULL)");
        $pdo->exec('CREATE TABLE system_heartbeats (service_key TEXT PRIMARY KEY, last_ran_at TEXT NOT NULL, meta_json TEXT NULL)');

        $pdo->exec("CREATE TABLE job_queue (
            id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, job_type TEXT NOT NULL,
            payload_json TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0,
            max_attempts INTEGER NOT NULL DEFAULT 3, progress_pct INTEGER NOT NULL DEFAULT 0,
            progress_message TEXT NOT NULL DEFAULT '', last_error TEXT NULL, available_at TEXT NOT NULL,
            locked_at TEXT NULL, locked_by TEXT NULL, completed_at TEXT NULL, created_at TEXT NOT NULL
        )");
        $pdo->exec("CREATE TABLE audit_runs (
            id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, job_id TEXT NULL,
            triggered_by TEXT NULL, status TEXT NOT NULL DEFAULT 'queued', health_score INTEGER NULL,
            total_pages INTEGER NOT NULL DEFAULT 0, pages_crawled INTEGER NOT NULL DEFAULT 0,
            issues_critical INTEGER NOT NULL DEFAULT 0, issues_high INTEGER NOT NULL DEFAULT 0,
            issues_medium INTEGER NOT NULL DEFAULT 0, issues_low INTEGER NOT NULL DEFAULT 0,
            issues_resolved INTEGER NOT NULL DEFAULT 0, diagnostics_json TEXT NULL, error_message TEXT NULL,
            started_at TEXT NULL, completed_at TEXT NULL, created_at TEXT NOT NULL
        )");
        $pdo->exec("CREATE TABLE crawled_pages (
            id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, audit_run_id TEXT NOT NULL,
            url TEXT NOT NULL, url_hash TEXT NOT NULL, final_url TEXT NULL, redirect_hops INTEGER NOT NULL DEFAULT 0,
            status_code INTEGER NOT NULL DEFAULT 0, title TEXT NULL, title_pixel_width INTEGER NOT NULL DEFAULT 0,
            meta_description TEXT NULL, meta_pixel_width INTEGER NOT NULL DEFAULT 0, h1 TEXT NULL,
            headings_outline_json TEXT NULL, canonical_url TEXT NULL, canonical_status TEXT NOT NULL DEFAULT 'missing',
            hreflang_json TEXT NULL, robots_meta TEXT NULL, is_indexable INTEGER NOT NULL DEFAULT 1,
            is_client_rendered INTEGER NOT NULL DEFAULT 0, word_count INTEGER NOT NULL DEFAULT 0,
            text_html_ratio REAL NOT NULL DEFAULT 0.0, load_time_ms INTEGER NOT NULL DEFAULT 0,
            depth INTEGER NOT NULL DEFAULT 0, internal_links_count INTEGER NOT NULL DEFAULT 0,
            external_links_count INTEGER NOT NULL DEFAULT 0, images_total INTEGER NOT NULL DEFAULT 0,
            images_missing_alt INTEGER NOT NULL DEFAULT 0, schema_types_json TEXT NULL,
            json_ld_errors_json TEXT NULL, open_graph_complete INTEGER NOT NULL DEFAULT 0,
            content_hash TEXT NOT NULL, issues_json TEXT NOT NULL, resolved_issues_json TEXT NULL,
            crawled_at TEXT NOT NULL
        )");
        $pdo->exec('CREATE TABLE audit_exports (
            id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, audit_run_id TEXT NOT NULL,
            format TEXT NOT NULL, file_path TEXT NOT NULL, file_name TEXT NOT NULL, mime_type TEXT NOT NULL,
            byte_size INTEGER NOT NULL DEFAULT 0, created_by TEXT NULL, created_at TEXT NOT NULL
        )');
    }

    private function removeDirectoryRecursive(string $dir): void
    {
        $items = @scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDirectoryRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
