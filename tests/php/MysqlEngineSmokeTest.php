<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Database;
use App\Core\Uuid;
use App\LearningAgent\EmbeddingClient;
use App\Queue\JobQueue;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Live MySQL 8 checks that SQLite :memory: suites cannot exercise:
 * FOR UPDATE SKIP LOCKED, native ENUM rejection, JSON columns, and BLOB round-trips.
 *
 * Skips unless app_core/config/env.php or SLDM_MYSQL_* points at a server the
 * current user can CREATE DATABASE on. Always uses sldm_seo_engine_test, never the app database.
 */
final class MysqlEngineSmokeTest extends TestCase
{
    private const TEST_DATABASE = 'sldm_seo_engine_test';

    private ?PDO $pdo = null;

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testSkipLockedClaimBlobRoundTripEnumAndBoundLimit(): void
    {
        $credentials = $this->credentials();
        if ($credentials === null) {
            $this->markTestSkipped('Live MySQL smoke test needs app_core/config/env.php or SLDM_MYSQL_HOST, SLDM_MYSQL_USER, and SLDM_MYSQL_PASSWORD.');
        }

        $server = $this->serverPdo($credentials);
        $version = (string) $server->query('SELECT VERSION()')->fetchColumn();
        $this->assertMatchesRegularExpression('/^8\./', $version, 'Expected MySQL 8.x, got ' . $version);

        $server->exec('DROP DATABASE IF EXISTS ' . self::TEST_DATABASE);
        $server->exec(
            'CREATE DATABASE ' . self::TEST_DATABASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );

        $this->pdo = Database::connect([
            'driver' => 'mysql',
            'host' => $credentials['host'],
            'port' => $credentials['port'],
            'database' => self::TEST_DATABASE,
            'username' => $credentials['username'],
            'password' => $credentials['password'],
            'charset' => 'utf8mb4',
        ]);
        $this->assertFalse((bool) $this->pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));

        $root = dirname(__DIR__, 2) . '/database/migrations';
        foreach ([
            '001_core_auth_and_projects.sql',
            '002_queue_and_crawler.sql',
            '003_seo_telemetry_cache.sql',
            '004_self_learning_agent.sql',
        ] as $file) {
            $this->applySqlFile($this->pdo, $root . '/' . $file);
        }

        $workspaceId = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $insertWorkspace = $this->pdo->prepare(
            'INSERT INTO workspaces (id, name, default_country_code, default_location_code, created_at)
             VALUES (:id, :name, :country, :location, :created_at)'
        );
        $insertWorkspace->execute([
            'id' => $workspaceId,
            'name' => 'Engine smoke',
            'country' => 'AU',
            'location' => 2036,
            'created_at' => $now,
        ]);

        $queue = new JobQueue($this->pdo);
        $job = $queue->enqueue($workspaceId, null, 'gsc_sync', ['probe' => true]);
        $claimed = $queue->claimNext('mysql-smoke');
        $this->assertNotNull($claimed);
        $this->assertSame($job['id'], $claimed['id']);
        $this->assertSame('processing', $claimed['status']);
        $this->assertSame(1, (int) $claimed['attempts']);
        $this->assertNotSame('', (string) ($claimed['locked_by'] ?? ''));

        $limitStmt = $this->pdo->prepare(
            'SELECT id FROM workspaces WHERE id = :id ORDER BY created_at DESC LIMIT :limit'
        );
        $limitStmt->bindValue('id', $workspaceId);
        $limitStmt->bindValue('limit', 1, PDO::PARAM_INT);
        $limitStmt->execute();
        $this->assertSame($workspaceId, $limitStmt->fetchColumn());

        $embeddings = new EmbeddingClient();
        $blob = $embeddings->packVector([0.25, -0.5, 1.5]);
        $ruleId = Uuid::v4();
        $rule = $this->pdo->prepare(
            'INSERT INTO agent_learned_rules (
                id, workspace_id, task_type, industry_tag, rule_title, rule_text,
                embedding_blob, embedding_dims, created_at
             ) VALUES (
                :id, :workspace_id, :task_type, :industry_tag, :rule_title, :rule_text,
                :embedding_blob, :embedding_dims, :created_at
             )'
        );
        $rule->bindValue('id', $ruleId);
        $rule->bindValue('workspace_id', $workspaceId);
        $rule->bindValue('task_type', 'content_brief');
        $rule->bindValue('industry_tag', 'general');
        $rule->bindValue('rule_title', 'Blob probe');
        $rule->bindValue('rule_text', 'Vectors survive MySQL BLOB storage.');
        $rule->bindValue('embedding_blob', $blob, PDO::PARAM_LOB);
        $rule->bindValue('embedding_dims', 3, PDO::PARAM_INT);
        $rule->bindValue('created_at', $now);
        $rule->execute();

        $read = $this->pdo->prepare('SELECT embedding_blob, embedding_dims FROM agent_learned_rules WHERE id = :id');
        $read->execute(['id' => $ruleId]);
        $row = $read->fetch();
        $this->assertIsArray($row);
        $stored = $row['embedding_blob'];
        if (is_resource($stored)) {
            $stored = stream_get_contents($stored);
        }
        $this->assertIsString($stored);
        $this->assertEqualsWithDelta([0.25, -0.5, 1.5], $embeddings->unpackVector($stored), 0.00001);
        $this->assertSame(3, (int) $row['embedding_dims']);

        $duplicate = $this->pdo->prepare(
            'INSERT INTO workspaces (id, name, created_at) VALUES (:id, :name, :created_at)
             ON DUPLICATE KEY UPDATE name = VALUES(name)'
        );
        $duplicate->execute([
            'id' => $workspaceId,
            'name' => 'Engine smoke updated',
            'created_at' => $now,
        ]);
        $name = $this->pdo->prepare('SELECT name FROM workspaces WHERE id = :id');
        $name->execute(['id' => $workspaceId]);
        $this->assertSame('Engine smoke updated', $name->fetchColumn());

        $this->expectException(PDOException::class);
        $badRole = $this->pdo->prepare(
            'INSERT INTO workspace_members (workspace_id, user_id, role, created_at)
             VALUES (:workspace_id, :user_id, :role, :created_at)'
        );
        $badRole->execute([
            'workspace_id' => $workspaceId,
            'user_id' => Uuid::v4(),
            'role' => 'client',
            'created_at' => $now,
        ]);
    }

    /**
     * @param array{host: string, port: int, username: string, password: string} $credentials
     */
    private function serverPdo(array $credentials): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=utf8mb4',
            $credentials['host'],
            $credentials['port']
        );

        return new PDO($dsn, $credentials['username'], $credentials['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function applySqlFile(PDO $pdo, string $path): void
    {
        $sql = file_get_contents($path);
        $this->assertIsString($sql, 'Missing migration ' . $path);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement === '') {
                continue;
            }
            $pdo->exec($statement);
        }
    }

    /**
     * @return array{host: string, port: int, username: string, password: string}|null
     */
    private function credentials(): ?array
    {
        $host = getenv('SLDM_MYSQL_HOST');
        $user = getenv('SLDM_MYSQL_USER');
        $password = getenv('SLDM_MYSQL_PASSWORD');
        if (is_string($host) && $host !== '' && is_string($user) && $user !== '' && is_string($password) && $password !== '') {
            $port = getenv('SLDM_MYSQL_PORT');
            return [
                'host' => $host,
                'port' => is_string($port) && ctype_digit($port) ? (int) $port : 3306,
                'username' => $user,
                'password' => $password,
            ];
        }

        $envFile = dirname(__DIR__, 2) . '/app_core/config/env.php';
        if (!is_file($envFile)) {
            return null;
        }
        $config = require $envFile;
        if (!is_array($config) || !is_array($config['db'] ?? null)) {
            return null;
        }
        $db = $config['db'];
        $filePassword = (string) ($db['password'] ?? '');
        $fileUser = (string) ($db['username'] ?? '');
        if ($fileUser === '' || $filePassword === '' || str_contains($filePassword, 'replace-with')) {
            return null;
        }

        return [
            'host' => (string) ($db['host'] ?? '127.0.0.1'),
            'port' => (int) ($db['port'] ?? 3306),
            'username' => $fileUser,
            'password' => $filePassword,
        ];
    }
}
