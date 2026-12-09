<?php

declare(strict_types=1);

namespace App\Core;

use App\Auth\AuthController;
use App\Auth\JwtService;
use App\Auth\RateLimiter;
use App\Auth\RbacMiddleware;
use App\Auth\SessionService;
use App\Controllers\AgentController;
use App\Controllers\AuditController;
use App\Controllers\ProjectController;
use App\Controllers\TelemetryController;
use App\Crawler\DomAnalyzer;
use App\Crawler\SafeHttpClient;
use App\LearningAgent\EmbeddingClient;
use App\LearningAgent\PreFlightCritic;
use App\LearningAgent\RuleRetriever;
use App\LearningAgent\SeoAgent;
use App\Telemetry\DataForSeoClient;
use App\Telemetry\KdCalculator;
use App\Telemetry\PsiClient;
use App\Telemetry\SerpGapAnalyzer;
use PDO;

final class AppFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public static function createRouter(PDO $pdo, array $config): Router
    {
        $logger = new Logger();
        $appCfg = is_array($config['app'] ?? null) ? $config['app'] : [];
        $authCfg = is_array($config['auth'] ?? null) ? $config['auth'] : [];
        $storageCfg = is_array($config['storage'] ?? null) ? $config['storage'] : [];

        $router = new Router(
            (string) ($appCfg['cors_origin'] ?? ''),
            $logger,
            (bool) ($appCfg['debug'] ?? false)
        );

        $jwt = new JwtService(
            (string) ($authCfg['jwt_secret'] ?? 'dev-fallback-secret-key-change-me'),
            (int) ($authCfg['access_ttl_seconds'] ?? 900)
        );
        $sessions = new SessionService($pdo, (int) ($authCfg['refresh_ttl_days'] ?? 30));
        $rateLimiter = new RateLimiter($pdo);
        $cookieSecure = (bool) ($authCfg['cookie_secure'] ?? true);

        $authController = new AuthController($pdo, $jwt, $sessions, $rateLimiter, $logger, $cookieSecure);
        $rbac = new RbacMiddleware($jwt, $pdo);
        $authOnly = [$rbac->authenticate()];
        $adminOnly = [$rbac->authenticate(), $rbac->requireRoles(['admin'])];
        $leadOrAdmin = [$rbac->authenticate(), $rbac->requireRoles(['admin', 'seo_lead'])];
        $auditRoles = [$rbac->authenticate(), $rbac->requireRoles(['admin', 'seo_lead', 'analyst'])];

        $projects = new ProjectController($pdo);
        $exportsRoot = isset($storageCfg['exports_path']) && is_string($storageCfg['exports_path'])
            ? $storageCfg['exports_path']
            : null;
        $audits = new AuditController($pdo, $exportsRoot);

        $telemetryCfg = is_array($config['telemetry'] ?? null) ? $config['telemetry'] : [];
        $transports = is_array($config['telemetry_transports'] ?? null) ? $config['telemetry_transports'] : [];
        $kdCalc = new KdCalculator();
        $dataForSeo = new DataForSeoClient(
            $pdo,
            (string) ($telemetryCfg['dataforseo_login'] ?? ''),
            (string) ($telemetryCfg['dataforseo_password'] ?? ''),
            DataForSeoClient::DEFAULT_BASE_URL,
            $kdCalc,
            is_callable($transports['dataforseo'] ?? null) ? $transports['dataforseo'] : null,
            $logger
        );
        $safeHttp = new SafeHttpClient(
            is_callable($transports['dns'] ?? null) ? $transports['dns'] : null,
            is_callable($transports['http'] ?? null) ? $transports['http'] : null
        );
        $psiClient = new PsiClient(
            (string) ($telemetryCfg['google_psi_key'] ?? ''),
            $safeHttp,
            is_callable($transports['psi'] ?? null) ? $transports['psi'] : null
        );
        $gapAnalyzer = new SerpGapAnalyzer($safeHttp, new DomAnalyzer(), $dataForSeo);
        $telemetry = new TelemetryController($pdo, $dataForSeo, $psiClient, $gapAnalyzer);

        // Phase 5 Self-Learning SEO Agent (RuleRetriever + PreFlightCritic + SeoAgent)
        $llmCfg = is_array($config['llm'] ?? null) ? $config['llm'] : [];
        $agentTransports = is_array($config['agent_transports'] ?? null) ? $config['agent_transports'] : [];
        $embeddings = new EmbeddingClient(
            (string) ($llmCfg['provider'] ?? 'gemini'),
            (string) ($llmCfg['api_key'] ?? ''),
            (string) ($llmCfg['embedding_model'] ?? 'text-embedding-004'),
            (int) ($llmCfg['timeout_seconds'] ?? 20),
            is_callable($agentTransports['embedding'] ?? null) ? $agentTransports['embedding'] : null,
            $logger
        );
        $retriever = new RuleRetriever($pdo, $embeddings);
        $critic = new PreFlightCritic(new DomAnalyzer());
        $seoAgent = new SeoAgent(
            $pdo,
            $retriever,
            $critic,
            (string) ($llmCfg['provider'] ?? 'gemini'),
            (string) ($llmCfg['api_key'] ?? ''),
            (string) ($llmCfg['model'] ?? 'gemini-4-hydrogen'),
            (int) ($llmCfg['timeout_seconds'] ?? 30),
            is_callable($agentTransports['llm'] ?? null) ? $agentTransports['llm'] : null,
            $logger
        );
        $agentController = new AgentController($pdo, $seoAgent);

        // Health
        $router->get('/health', static function () use ($pdo): Response {
            $pdo->query('SELECT 1');
            return Response::ok([
                'status' => 'ok',
                'db' => 'ok',
                'phase' => 2,
                'runtime' => 'php-' . PHP_VERSION,
                'timestamp' => gmdate('c'),
            ]);
        });

        // Auth & Team RBAC
        $router->post('/auth/login', [$authController, 'login']);
        $router->post('/auth/refresh', [$authController, 'refresh']);
        $router->post('/auth/logout', [$authController, 'logout']);
        $router->get('/auth/me', [$authController, 'me'], $authOnly);
        $router->get('/auth/team', [$authController, 'listTeam'], $leadOrAdmin);
        $router->post('/auth/team/invite', [$authController, 'inviteMember'], $adminOnly);
        $router->patch('/auth/team/{userId}/role', [$authController, 'updateMemberRole'], $adminOnly);

        // Tenant-Isolated Projects CRUD
        $router->get('/projects', [$projects, 'list'], $authOnly);
        $router->post('/projects', [$projects, 'create'], $leadOrAdmin);
        $router->get('/projects/{projectId}', [$projects, 'show'], $authOnly);
        $router->patch('/projects/{projectId}', [$projects, 'update'], $leadOrAdmin);
        $router->delete('/projects/{projectId}', [$projects, 'delete'], $leadOrAdmin);

        // Audits, Job Queue Progress & Private Exports
        $router->get('/audits', [$audits, 'list'], $auditRoles);
        $router->post('/audits', [$audits, 'trigger'], $auditRoles);
        $router->get('/websites/{projectId}/audits', [$audits, 'list'], $auditRoles);
        $router->post('/websites/{projectId}/audits/run', [$audits, 'trigger'], $auditRoles);
        $router->get('/audits/{auditRunId}', [$audits, 'show'], $auditRoles);
        $router->patch('/audits/{auditRunId}/issues/resolve', [$audits, 'resolveIssue'], $auditRoles);
        $router->post('/audits/{auditRunId}/export', [$audits, 'createExport'], $auditRoles);
        $router->get('/audits/{auditRunId}/export', [$audits, 'streamAuditExport'], $auditRoles);
        $router->get('/exports/{exportId}', [$audits, 'downloadExport'], $auditRoles);

        // Phase 4 Telemetry, Keyword Research, SERP Gap, PSI & GSC Sync
        $router->post('/keywords/research', [$telemetry, 'researchKeywords'], $authOnly);
        $router->post('/keywords/ideas', [$telemetry, 'keywordIdeas'], $authOnly);
        $router->post('/serp/gap-analysis', [$telemetry, 'gapAnalysis'], $authOnly);
        $router->post('/psi/analyze', [$telemetry, 'psiAnalyze'], $auditRoles);
        $router->post('/projects/{projectId}/gsc-sync', [$telemetry, 'queueGscSync'], $auditRoles);
        $router->get('/projects/{projectId}/gsc-snapshots', [$telemetry, 'listGscSnapshots'], $auditRoles);

        // Phase 5 Closed-Loop Self-Learning Agent, Feedback & Rule Moderation
        $router->post('/agent/generate', [$agentController, 'generate'], $authOnly);
        $router->get('/agent/episodes', [$agentController, 'listEpisodes'], $authOnly);
        $router->post('/agent/episodes/{episodeId}/feedback', [$agentController, 'submitFeedback'], $authOnly);
        $router->get('/agent/rules', [$agentController, 'listRules'], $authOnly);
        $router->patch('/agent/rules/{ruleId}', [$agentController, 'moderateRule'], $leadOrAdmin);
        $router->get('/agent/analytics', [$agentController, 'analytics'], $authOnly);

        return $router;
    }
}
