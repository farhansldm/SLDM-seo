<?php

declare(strict_types=1);

namespace App\Core;

use App\Auth\AuthController;
use App\Auth\JwtService;
use App\Auth\RateLimiter;
use App\Auth\RbacMiddleware;
use App\Auth\SessionService;
use App\Controllers\AuditController;
use App\Controllers\ProjectController;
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

        return $router;
    }
}
