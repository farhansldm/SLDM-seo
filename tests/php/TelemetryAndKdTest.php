<?php

declare(strict_types=1);

namespace Tests;

use App\Core\AppFactory;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Queue\JobQueue;
use App\Telemetry\GscClient;
use App\Telemetry\KdCalculator;
use PDO;
use PHPUnit\Framework\TestCase;

final class TelemetryAndKdTest extends TestCase
{
    private PDO $pdo;
    private Router $router;
    private int $dataForSeoCalls = 0;
    private int $psiCalls = 0;

    private string $wsAId = '11111111-1111-4111-8111-1111111111a1';
    private string $wsBId = '22222222-2222-4222-8222-2222222222b2';
    private string $adminAId = '33333333-3333-4333-8333-3333333333a1';
    private string $adminBId = '44444444-4444-4444-8444-4444444444b2';
    private string $projAId = '55555555-5555-4555-8555-5555555555a1';
    private string $masterKey = '';

    protected function setUp(): void
    {
        $this->pdo = Database::connect([
            'driver' => 'sqlite',
            'path' => ':memory:',
        ]);
        $this->createSchema($this->pdo);
        $this->seedData();
        $this->masterKey = base64_encode(random_bytes(32));
        $this->dataForSeoCalls = 0;
        $this->psiCalls = 0;

        $this->router = $this->buildRouter();
    }

    public function testKdCalculatorDeterministicFormulaAndIntentClassification(): void
    {
        $calc = new KdCalculator();

        // Empty & zero-authority boundaries
        $this->assertSame(0, $calc->calculate('zero keyword', [])['kdScore']);
        $zeroSerp = [
            ['url' => 'https://site1.example/blog/post', 'title' => 'Other topic', 'referringDomains' => 0, 'domainRank' => 0],
            ['url' => 'https://site2.example/article', 'title' => 'Another article', 'referringDomains' => 0, 'domainRank' => 0],
        ];
        $this->assertSame(0, $calc->calculate('zero keyword', $zeroSerp)['kdScore']);

        // Maximum authority boundary (clamped cleanly to 100)
        $maxSerp = [];
        for ($i = 1; $i <= 10; $i++) {
            $maxSerp[] = [
                'url' => "https://authority{$i}.com/",
                'title' => 'Ceramic Coating Parramatta Experts',
                'referringDomains' => 25000,
                'domainRank' => 100,
            ];
        }
        $maxRes = $calc->calculate('ceramic coating parramatta', $maxSerp);
        $this->assertSame(100, $maxRes['kdScore']);
        $this->assertSame('very_hard', $maxRes['difficultyBand']);

        // Exact weighted mathematical check: 0.45*logScaledRefDomains + 0.25*normRank + 0.15*titleRatio + 0.15*homeRatio
        $mixedSerp = [
            ['url' => 'https://brand.com/', 'title' => 'Best CRM Software', 'referringDomains' => 99, 'domainRank' => 60],
            ['url' => 'https://review.com/best-crm', 'title' => 'Unrelated Title', 'referringDomains' => 99, 'domainRank' => 40],
        ];
        // log10(100)/log10(10001) * 100 = 2 / 4.0000434 * 100 = 50.00; avgRank = 50.0; exactTitle = 50.0; home = 50.0 -> 50!
        $mixedRes = $calc->calculate('best crm', $mixedSerp);
        $this->assertSame(50, $mixedRes['kdScore']);

        // All 4 SERP intents
        $this->assertSame('transactional', $calc->classifyIntent('buy ceramic coating near me')['intent']);
        $this->assertSame('commercial', $calc->classifyIntent('best seo audit tools comparison')['intent']);
        $this->assertSame('informational', $calc->classifyIntent('how to apply ceramic coating guide')['intent']);
        $this->assertSame('navigational', $calc->classifyIntent('sldm portal login')['intent']);
    }

    public function testDataForSeoReadThroughCacheZeroApiCallsOnRepeat(): void
    {
        $token = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');

        $first = $this->dispatch('POST', '/keywords/research', [
            'keywords' => ['Ceramic Coating Parramatta'],
            'locationCode' => 2036,
            'languageCode' => 'en',
        ], ['authorization' => 'Bearer ' . $token]);

        $this->assertSame(200, $first->status());
        $data1 = $first->payload()['data'];
        $this->assertSame(0, $data1['cacheHits']);
        $this->assertSame(2, $data1['apiCalls']);
        $this->assertSame(2, $this->dataForSeoCalls);
        $this->assertCount(1, $data1['keywords']);
        $this->assertSame(1900, $data1['keywords'][0]['searchVolume']);
        $this->assertSame(6.45, $data1['keywords'][0]['cpc']);
        $this->assertGreaterThan(0, $data1['keywords'][0]['kdScore']);

        // Second lookup with whitespace/casing variation MUST cost $0.00 (0 outbound DataForSEO HTTP calls)
        $second = $this->dispatch('POST', '/keywords/research', [
            'keywords' => ['  ceramic   coating parramatta '],
            'locationCode' => 2036,
            'languageCode' => 'en',
        ], ['authorization' => 'Bearer ' . $token]);

        $this->assertSame(200, $second->status());
        $data2 = $second->payload()['data'];
        $this->assertSame(1, $data2['cacheHits']);
        $this->assertSame(0, $data2['apiCalls']);
        $this->assertSame(2, $this->dataForSeoCalls, 'Repeat lookup must not make outbound DataForSEO HTTP calls.');
        $this->assertTrue($data2['keywords'][0]['cacheHit']);

        // Keyword Ideas warms cache for returned terms cleanly
        $ideasRes = $this->dispatch('POST', '/keywords/ideas', [
            'seed' => 'car wash parramatta',
            'locationCode' => 2036,
            'languageCode' => 'en',
        ], ['authorization' => 'Bearer ' . $token]);
        $this->assertSame(200, $ideasRes->status());
        $this->assertNotEmpty($ideasRes->payload()['data']['ideas']);
        $callsAfterIdeas = $this->dataForSeoCalls;

        // Researching an idea returned above (without SERP or cached metrics) should hit cache if present
        $cachedIdeaLookup = $this->dispatch('POST', '/keywords/research', [
            'keywords' => ['hand car wash parramatta'],
            'locationCode' => 2036,
            'languageCode' => 'en',
        ], ['authorization' => 'Bearer ' . $token]);
        $this->assertSame(200, $cachedIdeaLookup->status());
        $this->assertSame(1, $cachedIdeaLookup->payload()['data']['cacheHits']);
        $this->assertSame($callsAfterIdeas, $this->dataForSeoCalls);
    }

    public function testGscClientRs256SigningOAuthRefreshAndQueuedSync(): void
    {
        [$privatePem, $publicPem] = $this->generateEphemeralRsaKeypair();
        $crypto = new Crypto($this->masterKey);

        $gscTransportCalls = [];
        $gsc = new GscClient(
            $this->pdo,
            $crypto,
            'test-client-id',
            'test-client-secret',
            static function (string $method, string $url, array $headers, string $body) use (&$gscTransportCalls): array {
                $gscTransportCalls[] = ['method' => $method, 'url' => $url];
                if (str_contains($url, 'oauth2.googleapis.com/token')) {
                    return ['access_token' => 'ya29.mock-gsc-token', 'expires_in' => 3600];
                }
                if (str_contains($url, 'searchAnalytics/query')) {
                    return [
                        'rows' => [
                            ['keys' => ['2026-12-08', 'https://rrcw.com.au/', 'car wash parramatta'], 'clicks' => 84, 'impressions' => 1120, 'ctr' => 0.075, 'position' => 4.2],
                            ['keys' => ['2026-12-08', 'https://rrcw.com.au/ceramic', 'ceramic coating parramatta'], 'clicks' => 41, 'impressions' => 610, 'ctr' => 0.067213, 'position' => 6.8],
                        ],
                    ];
                }
                return [];
            }
        );

        // Verify RS256 Service Account JWT signing + signature check
        $jwt = $gsc->mintServiceAccountJwt('seo-bot@sldm-project.iam.gserviceaccount.com', $privatePem, GscClient::GSC_SCOPE, 1700000000);
        $this->assertTrue($gsc->verifyRs256Signature($jwt, $publicPem));

        $parts = explode('.', $jwt);
        $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
        $this->assertSame('RS256', $header['alg']);
        $this->assertSame('seo-bot@sldm-project.iam.gserviceaccount.com', $claims['iss']);
        $this->assertSame(3600, $claims['exp'] - $claims['iat']);

        // Store encrypted OAuth refresh_token on Project A & enqueue queued sync via API
        $encCreds = $crypto->encrypt(json_encode(['refreshToken' => '1//09-refresh-token']) ?: '{}');
        $this->pdo->prepare("UPDATE projects SET gsc_property_uri = ?, gsc_oauth_tokens_enc = ? WHERE id = ?")
            ->execute(['sc-domain:rrcw.com.au', $encCreds, $this->projAId]);

        $tokenA = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');
        $queueRes = $this->dispatch('POST', "/projects/{$this->projAId}/gsc-sync", [
            'startDate' => '2026-12-01',
            'endDate' => '2026-12-08',
        ], ['authorization' => 'Bearer ' . $tokenA]);

        $this->assertSame(202, $queueRes->status());
        $this->assertTrue($queueRes->payload()['data']['queued']);
        $this->assertSame('gsc_sync', $queueRes->payload()['data']['job']['jobType']);

        // Simulate cron worker claiming & running the queued GSC sync job
        $queue = new JobQueue($this->pdo);
        $job = $queue->claimNext('test-gsc-worker');
        $this->assertNotNull($job);
        $syncResult = $gsc->syncProjectSnapshots(
            $job['workspaceId'],
            $job['payload']['projectId'],
            $job['payload']['startDate'],
            $job['payload']['endDate']
        );
        $this->assertSame(2, $syncResult['syncedRows']);
        $this->assertGreaterThanOrEqual(2, count($gscTransportCalls));

        // Authenticated list returns synced GSC snapshots; Workspace B blocked with 404
        $snapsA = $this->dispatch('GET', "/projects/{$this->projAId}/gsc-snapshots", [], ['authorization' => 'Bearer ' . $tokenA]);
        $this->assertSame(200, $snapsA->status());
        $this->assertCount(2, $snapsA->payload()['data']['snapshots']);
        $this->assertSame(84, $snapsA->payload()['data']['snapshots'][0]['clicks']);

        $tokenB = $this->loginToken('admin-b@other.com', 'OtherPass123!');
        $this->assertSame(404, $this->dispatch('GET', "/projects/{$this->projAId}/gsc-snapshots", [], ['authorization' => 'Bearer ' . $tokenB])->status());
    }

    public function testPsiClientParsesCruxAndLighthouseAndBlocksSsrfUrls(): void
    {
        $token = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');

        $res = $this->dispatch('POST', '/psi/analyze', [
            'url' => 'https://rrcw.com.au/',
            'strategies' => ['mobile', 'desktop'],
        ], ['authorization' => 'Bearer ' . $token]);

        $this->assertSame(200, $res->status());
        $data = $res->payload()['data'];
        $this->assertSame(2, $this->psiCalls);
        $this->assertSame(2150, $data['strategies']['mobile']['crux']['lcpMs']);
        $this->assertSame(140, $data['strategies']['mobile']['crux']['inpMs']);
        $this->assertSame(0.05, $data['strategies']['mobile']['crux']['cls']);
        $this->assertSame(78, $data['strategies']['mobile']['lighthouse']['performanceScore']);
        $this->assertSame(94, $data['strategies']['desktop']['lighthouse']['performanceScore']);
        $this->assertSame('render-blocking-resources', $data['strategies']['mobile']['opportunities'][0]['id']);

        // SSRF blocked on PSI endpoint
        $ssrf = $this->dispatch('POST', '/psi/analyze', [
            'url' => 'http://169.254.169.254/latest/meta-data/',
            'strategies' => ['mobile'],
        ], ['authorization' => 'Bearer ' . $token]);
        $this->assertGreaterThanOrEqual(400, $ssrf->status());
        $this->assertSame(2, $this->psiCalls);
    }

    public function testSerpGapAnalyzerComputesIqrWordCountsEntitiesAndMissingSchemas(): void
    {
        $token = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');

        $res = $this->dispatch('POST', '/serp/gap-analysis', [
            'keyword' => 'ceramic coating parramatta',
            'locationCode' => 2036,
            'languageCode' => 'en',
            'targetUrl' => 'https://rrcw.com.au/ceramic-coating',
            'competitorUrls' => [
                'https://comp1.example/guide/ceramic-coating',
                'https://comp2.example/guide/paint-protection',
                'https://comp3.example/guide/auto-detailing',
                'https://comp4.example/guide/coating-benefits',
                'https://comp5.example/guide/hydrophobic-care',
            ],
        ], ['authorization' => 'Bearer ' . $token]);

        $this->assertSame(200, $res->status());
        $gap = $res->payload()['data'];

        $this->assertSame(5, $gap['competitorsAnalyzed']);
        $this->assertLessThan($gap['wordCountBenchmarks']['p25'], $gap['wordCountBenchmarks']['targetWordCount']);
        $this->assertGreaterThan($gap['wordCountBenchmarks']['p25'], $gap['wordCountBenchmarks']['median']);
        $this->assertGreaterThan($gap['wordCountBenchmarks']['median'], $gap['wordCountBenchmarks']['p75']);
        $this->assertSame('under_iqr', $gap['wordCountBenchmarks']['assessment']);
        $this->assertSame('guide_or_article', $gap['dominant_page_format']);

        // Competitors use FAQPage & Article JSON-LD; target only has LocalBusiness
        $this->assertContains('FAQPage', $gap['missing_schema_types']);
        $this->assertContains('Article', $gap['missing_schema_types']);

        // Consensus entities present in >=3 competitors but absent from target URL
        $missingTerms = array_column($gap['must_cover_entities'], 'term');
        $this->assertContains('hydrophobic sealant', $missingTerms);
        $this->assertContains('paint correction', $missingTerms);
    }

    private function buildRouter(): Router
    {
        $dataForSeoTransport = function (string $path, array $payload): array {
            $this->dataForSeoCalls++;
            if (str_contains($path, 'search_volume/live')) {
                $kws = $payload[0]['keywords'] ?? [];
                $items = [];
                foreach ($kws as $kw) {
                    $items[] = [
                        'keyword' => $kw,
                        'search_volume' => 1900,
                        'cpc' => 6.45,
                        'competition' => 0.72,
                        'monthly_searches' => [
                            ['year' => 2026, 'month' => 11, 'search_volume' => 2100],
                            ['year' => 2026, 'month' => 10, 'search_volume' => 1850],
                        ],
                    ];
                }
                return ['tasks' => [['status_code' => 20000, 'result' => $items]]];
            }

            if (str_contains($path, 'serp/google/organic/live/advanced')) {
                return ['tasks' => [['status_code' => 20000, 'result' => [[
                    'items' => [
                        ['type' => 'organic', 'rank_group' => 1, 'url' => 'https://comp1.example/ceramic', 'domain' => 'comp1.example', 'title' => 'Ceramic Coating Parramatta Experts', 'backlinks_info' => ['referring_domains' => 45, 'rank' => 58]],
                        ['type' => 'organic', 'rank_group' => 2, 'url' => 'https://comp2.example/', 'domain' => 'comp2.example', 'title' => 'Best Ceramic Coating Parramatta', 'backlinks_info' => ['referring_domains' => 120, 'rank' => 65]],
                        ['type' => 'organic', 'rank_group' => 3, 'url' => 'https://comp3.example/paint-protection', 'domain' => 'comp3.example', 'title' => 'Paint Protection Sydney', 'backlinks_info' => ['referring_domains' => 22, 'rank' => 42]],
                    ],
                ]]]]];
            }

            if (str_contains($path, 'keyword_ideas/live')) {
                return ['tasks' => [['status_code' => 20000, 'result' => [[
                    'items' => [
                        [
                            'keyword' => 'hand car wash parramatta',
                            'keyword_info' => ['search_volume' => 880, 'cpc' => 3.2, 'competition' => 0.55, 'monthly_searches' => []],
                            'keyword_properties' => ['keyword_difficulty' => 34],
                            'search_intent_info' => ['main_intent' => 'transactional'],
                        ],
                    ],
                ]]]]];
            }

            return ['tasks' => [['status_code' => 20000, 'result' => []]]];
        };

        $psiTransport = function (string $endpoint, string $strategy): array {
            $this->psiCalls++;
            return [
                'loadingExperience' => [
                    'overall_category' => 'AVERAGE',
                    'metrics' => [
                        'LARGEST_CONTENTFUL_PAINT_MS' => ['percentile' => $strategy === 'mobile' ? 2150 : 1200],
                        'INTERACTION_TO_NEXT_PAINT' => ['percentile' => 140],
                        'CUMULATIVE_LAYOUT_SHIFT_SCORE' => ['percentile' => 5], // 0.05
                    ],
                ],
                'lighthouseResult' => [
                    'categories' => [
                        'performance' => ['score' => $strategy === 'mobile' ? 0.78 : 0.94],
                        'seo' => ['score' => 0.96],
                        'accessibility' => ['score' => 0.91],
                        'best-practices' => ['score' => 0.95],
                    ],
                    'audits' => [
                        'first-contentful-paint' => ['numericValue' => 980],
                        'largest-contentful-paint' => ['numericValue' => 2100],
                        'total-blocking-time' => ['numericValue' => 110],
                        'cumulative-layout-shift' => ['numericValue' => 0.04],
                        'render-blocking-resources' => [
                            'title' => 'Eliminate render-blocking resources',
                            'score' => 0.45,
                            'details' => ['type' => 'opportunity', 'overallSavingsMs' => 420, 'overallSavingsBytes' => 38000],
                        ],
                    ],
                ],
            ];
        };

        $makeCompetitorHtml = static function (string $title, int $repeatCount, string $extraPhrase): string {
            $filler = implode(' ', array_fill(0, $repeatCount, 'ceramic coating protection guide maintenance workshop'));
            return '<!doctype html><html><head><title>' . $title . '</title>'
                . '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"Article"},{"@type":"FAQPage"}]}</script>'
                . '</head><body><h1>' . $title . '</h1><h2>How Paint Correction Works</h2>'
                . '<p>Applying a hydrophobic sealant after thorough paint correction gives multi-year gloss. '
                . $extraPhrase . ' ' . $filler . '</p>'
                . '<a href="/a">A</a><a href="/b">B</a><a href="/c">C</a></body></html>';
        };

        $htmlMap = [
            'https://comp1.example/guide/ceramic-coating' => $makeCompetitorHtml('Complete Guide to Ceramic Coating', 90, 'Modern Hydrophobic Sealant durability test.'),
            'https://comp2.example/guide/paint-protection' => $makeCompetitorHtml('Guide: Paint Protection Explained', 130, 'Why paint correction and hydrophobic sealant matter.'),
            'https://comp3.example/guide/auto-detailing' => $makeCompetitorHtml('Auto Detailing Preparation Guide', 180, 'Professional hydrophobic sealant application guide.'),
            'https://comp4.example/guide/coating-benefits' => $makeCompetitorHtml('Benefits Guide for Coatings', 240, 'Full paint correction before ceramic layers.'),
            'https://comp5.example/guide/hydrophobic-care' => $makeCompetitorHtml('Hydrophobic Maintenance Guide', 310, 'Maintaining hydrophobic sealant and paint correction finish.'),
            'https://rrcw.com.au/ceramic-coating' => '<!doctype html><html><head><title>Ceramic Coating</title>'
                . '<script type="application/ld+json">{"@context":"https://schema.org","@type":"LocalBusiness"}</script>'
                . '</head><body><h1>Ceramic Coating Parramatta</h1><p>Book your vehicle wash service with our Parramatta team today.</p><a href="/contact">Contact</a></body></html>',
        ];

        $httpTransport = static function (array $req) use ($htmlMap): array {
            return [
                'statusCode' => 200,
                'headers' => ['content-type' => 'text/html'],
                'body' => $htmlMap[$req['url']] ?? '<html><body></body></html>',
            ];
        };

        return AppFactory::createRouter($this->pdo, [
            'app' => ['debug' => true],
            'auth' => [
                'jwt_secret' => 'phpunit-phase4-secret-at-least-32-chars!',
                'access_ttl_seconds' => 900,
                'refresh_ttl_days' => 30,
                'cookie_secure' => true,
            ],
            'telemetry' => [
                'dataforseo_login' => 'fixture',
                'dataforseo_password' => 'fixture',
                'google_psi_key' => 'fixture',
            ],
            'telemetry_transports' => [
                'dataforseo' => $dataForSeoTransport,
                'psi' => $psiTransport,
                'dns' => static fn (): array => ['93.184.216.34'],
                'http' => $httpTransport,
            ],
        ]);
    }

    /**
     * @return array{0: string, 1: string} [privatePem, publicPem]
     */
    private function generateEphemeralRsaKeypair(): array
    {
        $cfg = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        $res = @openssl_pkey_new($cfg);
        if ($res === false) {
            // Windows environments without global OPENSSL_CONF need a minimal temporary config file
            $tmpConf = tempnam(sys_get_temp_dir(), 'ossl_');
            if (is_string($tmpConf)) {
                file_put_contents($tmpConf, "[req]\ndistinguished_name=dn\n[dn]\n");
                $res = openssl_pkey_new($cfg + ['config' => $tmpConf]);
                @unlink($tmpConf);
            }
        }
        $this->assertNotFalse($res, 'OpenSSL must generate an RSA keypair for RS256 test.');
        $priv = '';
        openssl_pkey_export($res, $priv);
        $details = openssl_pkey_get_details($res);
        $this->assertIsArray($details);
        return [$priv, (string) $details['key']];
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
        $res = $this->dispatch('POST', '/auth/login', ['email' => $email, 'password' => $password]);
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
        $pdo->exec("CREATE TABLE projects (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, domain TEXT NOT NULL, name TEXT NOT NULL, industry_tag TEXT NOT NULL DEFAULT 'general', cms TEXT NULL, business_category TEXT NULL, primary_country TEXT NULL, preferred_locale TEXT NULL DEFAULT 'en-AU', target_location_code INTEGER NOT NULL DEFAULT 2036, target_language_code TEXT NOT NULL DEFAULT 'en', target_locations_json TEXT NULL, target_search_engines_json TEXT NULL, status TEXT NOT NULL DEFAULT 'active', seo_score INTEGER NULL, last_audit_at TEXT NULL, gsc_property_uri TEXT NULL, gsc_oauth_tokens_enc TEXT NULL, share_token TEXT NULL UNIQUE, created_at TEXT NOT NULL)");
        $pdo->exec('CREATE TABLE job_queue (id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NULL, job_type TEXT NOT NULL, payload_json TEXT NOT NULL, status TEXT NOT NULL DEFAULT "pending", attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, progress_pct INTEGER NOT NULL DEFAULT 0, progress_message TEXT NOT NULL DEFAULT "", last_error TEXT NULL, available_at TEXT NOT NULL, locked_at TEXT NULL, locked_by TEXT NULL, completed_at TEXT NULL, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE keyword_metrics_cache (
            cache_key TEXT PRIMARY KEY, keyword_normalized TEXT NOT NULL, location_code INTEGER NOT NULL,
            language_code TEXT NOT NULL, search_volume INTEGER NOT NULL DEFAULT 0, cpc REAL NOT NULL DEFAULT 0.0,
            competition REAL NULL, kd_score INTEGER NOT NULL DEFAULT 0, intent_label TEXT NOT NULL DEFAULT "informational",
            monthly_trends_json TEXT NULL, top_serp_snapshot_json TEXT NULL, source_provider TEXT NOT NULL DEFAULT "dataforseo",
            fetched_at TEXT NOT NULL, expires_at TEXT NOT NULL
        )');
        $pdo->exec('CREATE TABLE gsc_page_query_snapshots (
            id TEXT PRIMARY KEY, workspace_id TEXT NOT NULL, project_id TEXT NOT NULL, snapshot_date TEXT NOT NULL,
            page_url TEXT NOT NULL, page_url_hash TEXT NOT NULL, query_text TEXT NOT NULL, query_hash TEXT NOT NULL,
            clicks INTEGER NOT NULL DEFAULT 0, impressions INTEGER NOT NULL DEFAULT 0, ctr REAL NOT NULL DEFAULT 0.0,
            avg_position REAL NOT NULL DEFAULT 0.0, source TEXT NOT NULL DEFAULT "gsc_api", synced_at TEXT NOT NULL,
            UNIQUE (project_id, snapshot_date, page_url_hash, query_hash)
        )');
    }
}
