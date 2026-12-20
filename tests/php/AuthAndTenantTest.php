<?php

declare(strict_types=1);

namespace Tests;

use App\Auth\JwtService;
use App\Auth\SessionService;
use App\Auth\WorkspaceContext;
use App\Core\AppFactory;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Uuid;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AuthAndTenantTest extends TestCase
{
    private PDO $pdo;
    private Router $router;
    private string $wsAId = '11111111-1111-4111-8111-1111111111a1';
    private string $wsBId = '22222222-2222-4222-8222-2222222222b2';
    private string $adminAId = '33333333-3333-4333-8333-3333333333a1';
    private string $adminBId = '44444444-4444-4444-8444-4444444444b2';

    protected function setUp(): void
    {
        $this->pdo = Database::connect([
            'driver' => 'sqlite',
            'path' => ':memory:',
        ]);
        $this->createSchema($this->pdo);
        $this->seedWorkspacesAndAdmins();

        $this->router = AppFactory::createRouter($this->pdo, [
            'app' => [
                'cors_origin' => 'https://app.example.com',
                'debug' => true,
            ],
            'auth' => [
                'jwt_secret' => 'phpunit-test-secret-at-least-32-chars!!',
                'access_ttl_seconds' => 900,
                'refresh_ttl_days' => 30,
                'cookie_secure' => true,
            ],
        ]);
    }

    public function testHealthEndpointReturnsPhase2Envelope(): void
    {
        $res = $this->dispatch('GET', '/health');
        $this->assertSame(200, $res->status());

        $payload = $res->payload();
        $this->assertTrue($payload['ok']);
        $this->assertNull($payload['error']);
        $this->assertSame('ok', $payload['data']['db']);
        $this->assertSame(6, $payload['data']['phase']);
        $this->assertSame('degraded', $payload['data']['status']);
        $this->assertFalse($payload['data']['cron']['healthy']);
    }

    public function testLoginIssuesJwtAndStrictHttpOnlyRefreshCookie(): void
    {
        $hashStmt = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
        $hashStmt->execute(['id' => $this->adminAId]);
        $storedHash = (string) $hashStmt->fetchColumn();
        $this->assertStringStartsWith('$2y$12$', $storedHash);

        $login = $this->dispatch('POST', '/auth/login', [
            'email' => 'admin-a@sldm.com',
            'password' => 'AdminPass123!',
        ], [], [], '203.0.113.5');

        $this->assertSame(200, $login->status());
        $body = $login->payload();
        $this->assertTrue($body['ok']);
        $this->assertSame(900, $body['data']['expiresIn']);
        $this->assertSame('admin', $body['data']['user']['role']);
        $this->assertSame($this->wsAId, $body['data']['workspace']['id']);
        $this->assertNotEmpty($body['data']['accessToken']);

        $cookie = $this->findCookie($login, SessionService::COOKIE_NAME);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie['httpOnly']);
        $this->assertTrue($cookie['secure']);
        $this->assertSame('Strict', $cookie['sameSite']);
        $this->assertSame('/api/auth', $cookie['path']);
        $this->assertNotEmpty($cookie['value']);

        $me = $this->dispatch('GET', '/auth/me', [], [
            'authorization' => 'Bearer ' . $body['data']['accessToken'],
        ]);
        $this->assertSame(200, $me->status());
        $this->assertSame('admin-a@sldm.com', $me->payload()['data']['user']['email']);
    }

    public function testRateLimiterLocksOutAfterFiveFailedAttemptsAndClearsOnSuccess(): void
    {
        $ip = '198.51.100.77';
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $fail = $this->dispatch('POST', '/auth/login', [
                'email' => 'admin-a@sldm.com',
                'password' => 'WrongPassword' . $attempt,
            ], [], [], $ip);
            $this->assertSame(401, $fail->status());
            $this->assertSame('invalid_credentials', $fail->payload()['error']['code']);
        }

        $blocked = $this->dispatch('POST', '/auth/login', [
            'email' => 'admin-a@sldm.com',
            'password' => 'AdminPass123!',
        ], [], [], $ip);
        $this->assertSame(429, $blocked->status());
        $this->assertSame('rate_limited', $blocked->payload()['error']['code']);

        // Different IP succeeds and clears its own key
        $cleanIp = '198.51.100.88';
        $badOnce = $this->dispatch('POST', '/auth/login', [
            'email' => 'admin-a@sldm.com',
            'password' => 'Nope1234',
        ], [], [], $cleanIp);
        $this->assertSame(401, $badOnce->status());

        $ok = $this->dispatch('POST', '/auth/login', [
            'email' => 'admin-a@sldm.com',
            'password' => 'AdminPass123!',
        ], [], [], $cleanIp);
        $this->assertSame(200, $ok->status());

        $countStmt = $this->pdo->prepare('SELECT COUNT(*) FROM auth_rate_limits WHERE rate_key = :k');
        $countStmt->execute(['k' => hash('sha256', 'login:' . $cleanIp . ':admin-a@sldm.com')]);
        $this->assertSame(0, (int) $countStmt->fetchColumn());
    }

    public function testRefreshRotationAndReplayAttackRevokesEntireTokenFamily(): void
    {
        $login = $this->dispatch('POST', '/auth/login', [
            'email' => 'admin-a@sldm.com',
            'password' => 'AdminPass123!',
        ]);
        $cookie1 = $this->findCookie($login, SessionService::COOKIE_NAME);
        $this->assertNotNull($cookie1);
        $token1 = (string) $cookie1['value'];

        $refresh = $this->dispatch('POST', '/auth/refresh', [], [], [
            SessionService::COOKIE_NAME => $token1,
        ]);
        $this->assertSame(200, $refresh->status());
        $cookie2 = $this->findCookie($refresh, SessionService::COOKIE_NAME);
        $this->assertNotNull($cookie2);
        $token2 = (string) $cookie2['value'];
        $this->assertNotSame($token1, $token2);

        $familyCheck = $this->pdo->query('SELECT COUNT(DISTINCT token_family_id), COUNT(*) FROM auth_sessions')->fetch(PDO::FETCH_NUM);
        $this->assertSame(1, (int) $familyCheck[0]);
        $this->assertSame(2, (int) $familyCheck[1]);

        // Replay attack: attacker presents already-rotated $token1
        $replay = $this->dispatch('POST', '/auth/refresh', [], [], [
            SessionService::COOKIE_NAME => $token1,
        ]);
        $this->assertSame(401, $replay->status());
        $this->assertSame('token_replay_detected', $replay->payload()['error']['code']);

        // Subsequent attempt with $token2 MUST also be revoked because the family was invalidated
        $victimFollowup = $this->dispatch('POST', '/auth/refresh', [], [], [
            SessionService::COOKIE_NAME => $token2,
        ]);
        $this->assertSame(401, $victimFollowup->status());
        $this->assertSame('token_replay_detected', $victimFollowup->payload()['error']['code']);
    }

    public function testRbacMiddlewareEnforcesFourCompanyRoles(): void
    {
        $adminToken = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');

        // Admin invites seo_lead, analyst, content_writer
        foreach ([
            ['email' => 'lead@sldm.com', 'fullName' => 'Fareha Lead', 'password' => 'LeadPass123!', 'role' => 'seo_lead'],
            ['email' => 'analyst@sldm.com', 'fullName' => 'Ali Analyst', 'password' => 'AnalystPass1!', 'role' => 'analyst'],
            ['email' => 'writer@sldm.com', 'fullName' => 'Sam Writer', 'password' => 'WriterPass1!', 'role' => 'content_writer'],
        ] as $invite) {
            $res = $this->dispatch('POST', '/auth/team/invite', $invite, ['authorization' => 'Bearer ' . $adminToken]);
            $this->assertSame(201, $res->status());
            $this->assertSame($invite['role'], $res->payload()['data']['member']['role']);
        }

        // Self-demotion blocked
        $selfDemote = $this->dispatch('PATCH', '/auth/team/' . $this->adminAId . '/role', [
            'role' => 'analyst',
        ], ['authorization' => 'Bearer ' . $adminToken]);
        $this->assertSame(422, $selfDemote->status());
        $this->assertSame('self_lockout_blocked', $selfDemote->payload()['error']['code']);

        $leadToken = $this->loginToken('lead@sldm.com', 'LeadPass123!');
        $analystToken = $this->loginToken('analyst@sldm.com', 'AnalystPass1!');
        $writerToken = $this->loginToken('writer@sldm.com', 'WriterPass1!');

        // seo_lead cannot invite team members (admin only)
        $leadInvite = $this->dispatch('POST', '/auth/team/invite', [
            'email' => 'extra@sldm.com',
            'fullName' => 'Extra User',
            'password' => 'ExtraPass123',
            'role' => 'analyst',
        ], ['authorization' => 'Bearer ' . $leadToken]);
        $this->assertSame(403, $leadInvite->status());
        $leadHeaders = ['authorization' => 'Bearer ' . $leadToken];
        $this->assertSame(403, $this->dispatch('POST', '/team-members', [], $leadHeaders)->status());
        $this->assertSame(403, $this->dispatch('PATCH', '/team-members/' . $this->adminAId . '/status', ['isActive' => false], $leadHeaders)->status());
        $this->assertSame(403, $this->dispatch('GET', '/team-members', [], ['authorization' => 'Bearer ' . $writerToken])->status());
        $this->assertSame('forbidden', $leadInvite->payload()['error']['code']);

        // seo_lead CAN create projects and view team
        $this->pdo->exec('CREATE TABLE clients (id TEXT PRIMARY KEY, workspace_id TEXT, created_at TEXT)');
        $addClient = $this->pdo->prepare('INSERT INTO clients VALUES (?, ?, ?)');
        $addClient->execute([$this->adminAId, $this->wsAId, '2025-01-01']);
        $addClient->execute([$this->wsAId, $this->wsAId, '2025-02-01']);
        $addClient->execute([$this->wsBId, $this->wsBId, '2025-02-01']);
        foreach (['invalid' => 422, $this->wsBId => 404] as $clientId => $expected) {
            $response = $this->dispatch('POST', '/projects', ['domain' => 'example.org', 'clientId' => $clientId], $leadHeaders);
            $this->assertSame($expected, $response->status());
        }
        $leadTeam = $this->dispatch('GET', '/auth/team', [], ['authorization' => 'Bearer ' . $leadToken]);
        $this->assertSame(200, $leadTeam->status());

        $createRes = $this->dispatch('POST', '/projects', [
            'domain' => 'https://www.sydneyleads.com.au',
            'clientId' => $this->wsAId,
            'name' => 'Sydney Leads',
            'industryTag' => 'lead_gen',
            'targetLocationCode' => 2036,
        ], ['authorization' => 'Bearer ' . $leadToken]);
        $this->assertSame(201, $createRes->status());
        $this->assertSame($this->wsAId, $createRes->payload()['data']['project']['clientId']);
        $projectId = $createRes->payload()['data']['project']['id'];
        $this->assertSame('sydneyleads.com.au', $createRes->payload()['data']['project']['domain']);

        // analyst & content_writer can READ projects, CANNOT create/update/delete or list team
        foreach ([$analystToken, $writerToken] as $token) {
            $this->assertSame(200, $this->dispatch('GET', '/projects', [], ['authorization' => 'Bearer ' . $token])->status());
            $this->assertSame(200, $this->dispatch('GET', '/projects/' . $projectId, [], ['authorization' => 'Bearer ' . $token])->status());
            $this->assertSame(403, $this->dispatch('POST', '/projects', ['domain' => 'blocked.com.au'], ['authorization' => 'Bearer ' . $token])->status());
            $this->assertSame(403, $this->dispatch('PATCH', '/projects/' . $projectId, ['name' => 'Nope'], ['authorization' => 'Bearer ' . $token])->status());
            $this->assertSame(403, $this->dispatch('DELETE', '/projects/' . $projectId, [], ['authorization' => 'Bearer ' . $token])->status());
            $this->assertSame(403, $this->dispatch('GET', '/auth/team', [], ['authorization' => 'Bearer ' . $token])->status());
        }

        // Admin updates analyst -> seo_lead role
        $teamList = $this->dispatch('GET', '/auth/team', [], ['authorization' => 'Bearer ' . $adminToken])->payload()['data']['members'];
        $analystMember = null;
        foreach ($teamList as $m) {
            if ($m['email'] === 'analyst@sldm.com') {
                $analystMember = $m;
            }
        }
        $this->assertNotNull($analystMember);
        $promote = $this->dispatch('PATCH', '/auth/team/' . $analystMember['id'] . '/role', [
            'role' => 'seo_lead',
        ], ['authorization' => 'Bearer ' . $adminToken]);
        $this->assertSame(200, $promote->status());
        $this->assertSame('seo_lead', $promote->payload()['data']['member']['role']);
    }

    public function testSharedAccountStatusAndRoleRemainIntact(): void
    {
        $headers = ['authorization' => 'Bearer ' . $this->loginToken('admin-a@sldm.com', 'AdminPass123!')];
        $this->pdo->prepare('INSERT INTO workspace_members (workspace_id, user_id, role, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$this->wsAId, $this->adminBId, 'analyst', gmdate('Y-m-d H:i:s')]);
        $path = '/team-members/' . $this->adminBId . '/status';
        $this->assertSame(422, $this->dispatch('PATCH', $path, ['isActive' => 'false'], $headers)->status());
        $this->assertSame(409, $this->dispatch('PATCH', $path, ['isActive' => false], $headers)->status());
        $this->assertSame(409, $this->dispatch('PATCH', '/auth/team/' . $this->adminBId . '/role', [
            'role' => 'seo_lead', 'isActive' => false,
        ], $headers)->status());
        $stmt = $this->pdo->prepare('SELECT role, is_active FROM workspace_members JOIN users ON users.id = user_id WHERE workspace_id = ? AND user_id = ?');
        $stmt->execute([$this->wsAId, $this->adminBId]);
        $row = $stmt->fetch();
        $this->assertSame('analyst', $row['role']);
        $this->assertSame(1, (int) $row['is_active']);
    }

    public function testCrossWorkspaceTenantIsolationBlocksOtherWorkspaceAccess(): void
    {
        $tokenA = $this->loginToken('admin-a@sldm.com', 'AdminPass123!');
        $tokenB = $this->loginToken('admin-b@other.com', 'OtherPass123!');

        $projA = $this->dispatch('POST', '/projects', [
            'domain' => 'rrcw.com.au',
            'name' => 'RRCW A',
        ], ['authorization' => 'Bearer ' . $tokenA])->payload()['data']['project'];

        $projB = $this->dispatch('POST', '/projects', [
            'domain' => 'other-client.com.au',
            'name' => 'Other B',
        ], ['authorization' => 'Bearer ' . $tokenB])->payload()['data']['project'];

        $listB = $this->dispatch('GET', '/projects', [], ['authorization' => 'Bearer ' . $tokenB]);
        $this->assertSame(200, $listB->status());
        $projectsB = $listB->payload()['data']['projects'];
        $this->assertCount(1, $projectsB);
        $this->assertSame($projB['id'], $projectsB[0]['id']);

        // Workspace B admin cannot read, mutate, or delete Workspace A's project
        $this->assertSame(404, $this->dispatch('GET', '/projects/' . $projA['id'], [], ['authorization' => 'Bearer ' . $tokenB])->status());
        $this->assertSame(404, $this->dispatch('PATCH', '/projects/' . $projA['id'], ['name' => 'Hijacked'], ['authorization' => 'Bearer ' . $tokenB])->status());
        $this->assertSame(404, $this->dispatch('DELETE', '/projects/' . $projA['id'], [], ['authorization' => 'Bearer ' . $tokenB])->status());

        // Workspace A project remains untouched
        $checkA = $this->dispatch('GET', '/projects/' . $projA['id'], [], ['authorization' => 'Bearer ' . $tokenA]);
        $this->assertSame(200, $checkA->status());
        $this->assertSame('RRCW A', $checkA->payload()['data']['project']['name']);
    }

    public function testCryptoAes256GcmRoundTripAndTamperDetection(): void
    {
        $key = base64_encode(random_bytes(32));
        $crypto = new Crypto($key);
        $secret = '{"access_token":"ya29.secret","refresh_token":"1//04xyz"}';

        $enc1 = $crypto->encrypt($secret);
        $enc2 = $crypto->encrypt($secret);

        $this->assertStringStartsWith('v1:', $enc1);
        $this->assertNotSame($enc1, $enc2);
        $this->assertSame($secret, $crypto->decrypt($enc1));
        $this->assertSame($secret, $crypto->decrypt($enc2));

        // Flip last byte before base64 decode
        $tampered = substr($enc1, 0, -2) . ($enc1[-2] === 'A' ? 'B' : 'A') . $enc1[-1];
        $this->expectException(RuntimeException::class);
        $crypto->decrypt($tampered);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @param array<string, string> $cookies
     */
    private function dispatch(
        string $method,
        string $path,
        array $body = [],
        array $headers = [],
        array $cookies = [],
        string $ip = '127.0.0.1'
    ): Response {
        return $this->router->dispatch(new Request(
            $method,
            $path,
            $headers,
            [],
            $body,
            $cookies,
            $ip,
            'PHPUnit/11.0'
        ));
    }

    private function loginToken(string $email, string $password): string
    {
        $res = $this->dispatch('POST', '/auth/login', [
            'email' => $email,
            'password' => $password,
        ], [], [], '127.0.0.' . random_int(2, 250));
        $this->assertSame(200, $res->status());
        return (string) $res->payload()['data']['accessToken'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCookie(Response $response, string $name): ?array
    {
        foreach ($response->cookies() as $cookie) {
            if (($cookie['name'] ?? '') === $name) {
                return $cookie;
            }
        }
        return null;
    }

    private function seedWorkspacesAndAdmins(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->wsAId, 'SLDM Company', 'AU', 2036, $now]);
        $this->pdo->prepare('INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$this->wsBId, 'Other Agency', 'AU', 2036, $now]);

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
    }

    private function createSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE workspaces (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL,
            default_country_code TEXT NOT NULL DEFAULT "AU",
            default_location_code INTEGER NOT NULL DEFAULT 2036,
            created_at TEXT NOT NULL
        )');

        $pdo->exec('CREATE TABLE users (
            id TEXT PRIMARY KEY,
            email TEXT NOT NULL UNIQUE,
            password_hash TEXT NOT NULL,
            full_name TEXT NOT NULL,
            is_active INTEGER NOT NULL DEFAULT 1,
            last_login_at TEXT NULL,
            created_at TEXT NOT NULL
        )');

        $pdo->exec("CREATE TABLE workspace_members (
            workspace_id TEXT NOT NULL,
            user_id TEXT NOT NULL,
            role TEXT NOT NULL CHECK(role IN ('admin', 'seo_lead', 'analyst', 'content_writer')),
            created_at TEXT NOT NULL,
            PRIMARY KEY (workspace_id, user_id),
            FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )");

        $pdo->exec('CREATE TABLE auth_sessions (
            id TEXT PRIMARY KEY,
            user_id TEXT NOT NULL,
            workspace_id TEXT NOT NULL,
            token_family_id TEXT NOT NULL,
            refresh_token_hash TEXT NOT NULL UNIQUE,
            ip_address TEXT NOT NULL,
            user_agent TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            revoked_at TEXT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        )');

        $pdo->exec('CREATE TABLE auth_rate_limits (
            rate_key TEXT PRIMARY KEY,
            attempts INTEGER NOT NULL DEFAULT 1,
            window_expires_at TEXT NOT NULL
        )');

        $pdo->exec("CREATE TABLE projects (
            id TEXT PRIMARY KEY,
            workspace_id TEXT NOT NULL,
            client_id TEXT NULL,
            domain TEXT NOT NULL,
            name TEXT NOT NULL,
            industry_tag TEXT NOT NULL DEFAULT 'general',
            cms TEXT NULL,
            business_category TEXT NULL,
            primary_country TEXT NULL,
            preferred_locale TEXT NULL DEFAULT 'en-AU',
            target_location_code INTEGER NOT NULL DEFAULT 2036,
            target_language_code TEXT NOT NULL DEFAULT 'en',
            target_locations_json TEXT NULL,
            target_search_engines_json TEXT NULL,
            status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active', 'paused')),
            seo_score INTEGER NULL,
            last_audit_at TEXT NULL,
            gsc_property_uri TEXT NULL,
            gsc_oauth_tokens_enc TEXT NULL,
            share_token TEXT NULL UNIQUE,
            created_at TEXT NOT NULL,
            UNIQUE (workspace_id, domain),
            FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
        )");
    }
}
