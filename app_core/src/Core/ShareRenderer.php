<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

final class ShareRenderer
{
    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    /**
     * Looks up project + latest completed audit by share_token and injects escaped
     * <title>, <meta name="description">, OpenGraph og:title / og:description, and canonical
     * tags into index.html for Slack / WhatsApp / LinkedIn previews.
     *
     * @return array{statusCode: int, html: string, found: bool}
     */
    public function renderAuditShareHtml(string $token, string $indexHtml, string $canonicalBaseUrl = ''): array
    {
        $cleanToken = trim($token);
        if ($cleanToken === '' || preg_match('/^[a-zA-Z0-9_-]{8,128}$/', $cleanToken) !== 1) {
            return [
                'statusCode' => 404,
                'html' => $this->injectHead($indexHtml, 'Shared SEO Report Not Found | SLDM', 'This shareable SEO audit link is missing or malformed.', '', false),
                'found' => false,
            ];
        }

        $projStmt = $this->pdo->prepare(
            "SELECT id, workspace_id, domain, name, seo_score, last_audit_at, share_token
             FROM projects
             WHERE share_token = :token AND status = 'active'
             LIMIT 1"
        );
        $projStmt->execute(['token' => $cleanToken]);
        $project = $projStmt->fetch();

        if (!is_array($project)) {
            return [
                'statusCode' => 404,
                'html' => $this->injectHead($indexHtml, 'Shared SEO Report Unavailable | SLDM', 'This shareable SEO audit report link has expired or been revoked.', '', false),
                'found' => false,
            ];
        }

        $auditStmt = $this->pdo->prepare(
            "SELECT id, health_score, pages_crawled, total_pages, issues_critical, issues_high, completed_at
             FROM audit_runs
             WHERE project_id = :project_id AND workspace_id = :workspace_id AND status = 'completed'
             ORDER BY completed_at DESC, created_at DESC
             LIMIT 1"
        );
        $auditStmt->execute([
            'project_id' => (string) $project['id'],
            'workspace_id' => (string) $project['workspace_id'],
        ]);
        $audit = $auditStmt->fetch();

        $projectName = (string) ($project['name'] ?? 'SEO Audit');
        $domain = (string) ($project['domain'] ?? '');
        $score = is_array($audit) && $audit['health_score'] !== null
            ? (int) $audit['health_score']
            : ($project['seo_score'] !== null ? (int) $project['seo_score'] : null);
        $pagesCrawled = is_array($audit) ? (int) ($audit['pages_crawled'] ?? $audit['total_pages'] ?? 0) : 0;
        $criticalCount = is_array($audit) ? (int) ($audit['issues_critical'] ?? 0) : 0;
        $highCount = is_array($audit) ? (int) ($audit['issues_high'] ?? 0) : 0;

        $scoreLabel = $score !== null ? "{$score}/100" : 'Pending';
        $title = "{$projectName} ({$domain}) — SEO Health {$scoreLabel} | SLDM";
        $description = sprintf(
            'Verified technical SEO audit for %s: Health Score %s across %d crawled pages (%d critical, %d high-priority issues).',
            $domain !== '' ? $domain : $projectName,
            $scoreLabel,
            $pagesCrawled,
            $criticalCount,
            $highCount
        );

        $base = rtrim(trim($canonicalBaseUrl), '/');
        $canonicalUrl = $base !== '' ? "{$base}/share/audit/{$cleanToken}" : '';

        return [
            'statusCode' => 200,
            'html' => $this->injectHead($indexHtml, $title, $description, $canonicalUrl, true),
            'found' => true,
        ];
    }

    private function injectHead(
        string $html,
        string $title,
        string $description,
        string $canonicalUrl,
        bool $allowIndex
    ): string {
        $eTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $eDesc = htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
        $eCanon = htmlspecialchars($canonicalUrl, ENT_QUOTES, 'UTF-8');

        $updated = preg_replace('/<title>.*?<\/title>/is', "<title>{$eTitle}</title>", $html, 1);
        if (!is_string($updated)) {
            $updated = $html;
        }

        $metaLines = [
            "    <meta name=\"description\" content=\"{$eDesc}\" />",
            '    <meta property="og:type" content="website" />',
            "    <meta property=\"og:title\" content=\"{$eTitle}\" />",
            "    <meta property=\"og:description\" content=\"{$eDesc}\" />",
            "    <meta name=\"twitter:card\" content=\"summary\" />",
            "    <meta name=\"twitter:title\" content=\"{$eTitle}\" />",
            "    <meta name=\"twitter:description\" content=\"{$eDesc}\" />",
        ];
        if ($eCanon !== '') {
            $metaLines[] = "    <meta property=\"og:url\" content=\"{$eCanon}\" />";
            $metaLines[] = "    <link rel=\"canonical\" href=\"{$eCanon}\" />";
        }
        if (!$allowIndex) {
            $metaLines[] = '    <meta name="robots" content="noindex, nofollow" />';
        }

        $injection = implode("\n", $metaLines) . "\n  </head>";
        $result = preg_replace('/<\/head>/i', $injection, $updated, 1);
        return is_string($result) ? $result : $updated;
    }
}
