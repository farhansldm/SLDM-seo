<?php

declare(strict_types=1);

namespace App\Crawler;

use App\Auth\WorkspaceContext;
use App\Core\HttpException;
use App\Core\Response;
use App\Core\Uuid;
use App\Repositories\TenantRepository;
use PDO;

final class ExportService extends TenantRepository
{
    private string $exportsRoot;

    public function __construct(PDO $pdo, WorkspaceContext $context, ?string $exportsRoot = null)
    {
        parent::__construct($pdo, $context);
        $defaultRoot = defined('SLDM_EXPORTS_PATH')
            ? SLDM_EXPORTS_PATH
            : dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'exports';
        $this->exportsRoot = rtrim($exportsRoot ?? $defaultRoot, '/\\');
    }

    /**
     * Generates a private audit export inside storage/exports/{workspace_id}/ (outside public_html/).
     *
     * @return array<string, mixed>
     */
    public function generateAuditExport(string $auditRunId, string $format = 'csv'): array
    {
        $fmt = strtolower(trim($format));
        if (!in_array($fmt, ['csv', 'html', 'pdf'], true)) {
            throw new HttpException(422, 'validation_error', "Unsupported export format '{$format}'. Use csv, html, or pdf.");
        }

        $run = $this->fetchOneScoped(
            'SELECT ar.id, ar.project_id, ar.status, ar.health_score, ar.total_pages, ar.pages_crawled,
                    ar.issues_critical, ar.issues_high, ar.issues_medium, ar.issues_low, ar.issues_resolved,
                    ar.diagnostics_json, ar.started_at, ar.completed_at, ar.created_at,
                    p.domain, p.name AS project_name
             FROM audit_runs ar
             INNER JOIN projects p ON p.id = ar.project_id AND p.workspace_id = ar.workspace_id
             WHERE ar.id = :id AND ar.workspace_id = :workspace_id
             LIMIT 1',
            ['id' => $auditRunId]
        );
        if ($run === null) {
            throw new HttpException(404, 'audit_not_found', 'Audit run not found in workspace.');
        }

        $pages = $this->fetchAllScoped(
            'SELECT id, url, final_url, status_code, title, title_pixel_width, meta_description, meta_pixel_width,
                    h1, canonical_status, is_indexable, is_client_rendered, word_count, load_time_ms,
                    schema_types_json, issues_json, resolved_issues_json
             FROM crawled_pages
             WHERE audit_run_id = :run_id AND workspace_id = :workspace_id
             ORDER BY depth ASC, url ASC',
            ['run_id' => $auditRunId]
        );

        $wsId = $this->workspaceId();
        $wsDir = $this->exportsRoot . DIRECTORY_SEPARATOR . $wsId;
        if (!is_dir($wsDir) && !@mkdir($wsDir, 0750, true) && !is_dir($wsDir)) {
            throw new HttpException(500, 'storage_error', 'Unable to prepare private export storage directory.');
        }

        $exportId = Uuid::v4();
        $safeDomain = preg_replace('/[^a-z0-9.-]/', '_', strtolower((string) $run['domain'])) ?: 'site';
        $shortRun = substr($auditRunId, 0, 8);
        $relFile = $wsId . '/' . "{$auditRunId}-{$exportId}.{$fmt}";
        $absFile = $wsDir . DIRECTORY_SEPARATOR . "{$auditRunId}-{$exportId}.{$fmt}";

        [$bytes, $mimeType, $downloadName] = match ($fmt) {
            'csv' => [$this->renderCsv($pages), 'text/csv; charset=utf-8', "audit-{$safeDomain}-{$shortRun}.csv"],
            'html' => [$this->renderHtmlReport($run, $pages), 'text/html; charset=utf-8', "audit-{$safeDomain}-{$shortRun}.html"],
            'pdf' => [$this->renderPdfReport($run, $pages), 'application/pdf', "audit-{$safeDomain}-{$shortRun}.pdf"],
        };

        $written = @file_put_contents($absFile, $bytes, LOCK_EX);
        if ($written === false) {
            throw new HttpException(500, 'storage_error', 'Failed writing export file to private storage.');
        }

        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO audit_exports (
                id, workspace_id, project_id, audit_run_id, format, file_path, file_name, mime_type, byte_size, created_by, created_at
            ) VALUES (
                :id, :workspace_id, :project_id, :audit_run_id, :format, :file_path, :file_name, :mime_type, :byte_size, :created_by, :created_at
            )'
        );
        $stmt->execute([
            'id' => $exportId,
            'workspace_id' => $wsId,
            'project_id' => (string) $run['project_id'],
            'audit_run_id' => $auditRunId,
            'format' => $fmt,
            'file_path' => $relFile,
            'file_name' => $downloadName,
            'mime_type' => $mimeType,
            'byte_size' => strlen($bytes),
            'created_by' => $this->userId(),
            'created_at' => $now,
        ]);

        return [
            'id' => $exportId,
            'auditRunId' => $auditRunId,
            'projectId' => (string) $run['project_id'],
            'format' => $fmt,
            'fileName' => $downloadName,
            'mimeType' => $mimeType,
            'byteSize' => strlen($bytes),
            'downloadUrl' => "/api/exports/{$exportId}",
            'createdAt' => $now,
        ];
    }

    /**
     * Streams a previously generated export strictly after verifying workspace ownership and realpath containment.
     */
    public function streamExport(string $exportId): Response
    {
        $row = $this->fetchOneScoped(
            'SELECT id, workspace_id, project_id, audit_run_id, format, file_path, file_name, mime_type, byte_size, created_at
             FROM audit_exports
             WHERE id = :id AND workspace_id = :workspace_id
             LIMIT 1',
            ['id' => $exportId]
        );
        if ($row === null) {
            throw new HttpException(404, 'export_not_found', 'Export record not found or access denied.');
        }

        $wsRoot = realpath($this->exportsRoot . DIRECTORY_SEPARATOR . $this->workspaceId());
        $candidate = realpath($this->exportsRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $row['file_path']));

        if (
            $wsRoot === false
            || $candidate === false
            || !str_starts_with($candidate, $wsRoot . DIRECTORY_SEPARATOR)
            || !is_file($candidate)
        ) {
            throw new HttpException(404, 'export_file_missing', 'Export artifact is unavailable in private storage.');
        }

        $contents = @file_get_contents($candidate);
        if ($contents === false) {
            throw new HttpException(500, 'storage_read_error', 'Unable to read export artifact.');
        }

        return Response::download($contents, (string) $row['mime_type'], (string) $row['file_name']);
    }

    /**
     * @param list<array<string, mixed>> $pages
     */
    private function renderCsv(array $pages): string
    {
        $headers = [
            'Page URL', 'Final URL', 'Status Code', 'Title', 'Title Width px (20px)',
            'Meta Description', 'Meta Width px (14px)', 'H1', 'Words', 'Load ms',
            'Canonical Status', 'Schema Types', 'Severity', 'Issue Type', 'Repair Status',
            'Description', 'Recommendation',
        ];
        $lines = [implode(',', $headers)];

        foreach ($pages as $page) {
            $issues = is_string($page['issues_json'] ?? null) ? json_decode($page['issues_json'], true) : [];
            $resolvedMap = is_string($page['resolved_issues_json'] ?? null) ? json_decode($page['resolved_issues_json'], true) : [];
            $resolvedIds = is_array($resolvedMap) ? $resolvedMap : [];
            $schemas = is_string($page['schema_types_json'] ?? null) ? json_decode($page['schema_types_json'], true) : [];
            $schemaStr = is_array($schemas) ? implode(' | ', $schemas) : '';

            $issueRows = is_array($issues) && $issues !== []
                ? $issues
                : [['id' => '', 'severity' => 'info', 'checkType' => 'passed', 'status' => 'pass', 'description' => 'No technical issues flagged', 'recommendation' => '']];

            foreach ($issueRows as $iss) {
                $issId = (string) ($iss['id'] ?? '');
                $repairStatus = ($issId !== '' && isset($resolvedIds[$issId])) ? 'resolved' : (string) ($iss['status'] ?? 'open');
                $row = [
                    $page['url'] ?? '',
                    $page['final_url'] ?? '',
                    $page['status_code'] ?? 0,
                    $page['title'] ?? '',
                    $page['title_pixel_width'] ?? 0,
                    $page['meta_description'] ?? '',
                    $page['meta_pixel_width'] ?? 0,
                    $page['h1'] ?? '',
                    $page['word_count'] ?? 0,
                    $page['load_time_ms'] ?? 0,
                    $page['canonical_status'] ?? 'missing',
                    $schemaStr,
                    $iss['severity'] ?? '',
                    $iss['checkType'] ?? '',
                    $repairStatus,
                    $iss['description'] ?? '',
                    $iss['recommendation'] ?? '',
                ];
                $lines[] = implode(',', array_map([$this, 'csvCell'], $row));
            }
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    /**
     * @param array<string, mixed> $run
     * @param list<array<string, mixed>> $pages
     */
    private function renderHtmlReport(array $run, array $pages): string
    {
        $e = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $domain = $e($run['domain']);
        $project = $e($run['project_name']);
        $score = $run['health_score'] !== null ? (int) $run['health_score'] . '/100' : 'Pending';
        $completed = $e($run['completed_at'] ?? $run['created_at']);

        $rowsHtml = '';
        foreach ($pages as $p) {
            $issues = is_string($p['issues_json'] ?? null) ? json_decode($p['issues_json'], true) : [];
            $resolvedMap = is_string($p['resolved_issues_json'] ?? null) ? json_decode($p['resolved_issues_json'], true) : [];
            $openIssues = is_array($issues) ? array_filter($issues, static fn (array $i): bool => ($i['severity'] ?? '') !== 'info' && !isset($resolvedMap[$i['id'] ?? ''])) : [];
            $rowsHtml .= sprintf(
                '<tr><td>%s</td><td>%d</td><td>%dpx</td><td>%dpx</td><td>%d</td><td>%d</td></tr>',
                $e($p['url']),
                (int) $p['status_code'],
                (int) $p['title_pixel_width'],
                (int) $p['meta_pixel_width'],
                (int) $p['word_count'],
                count($openIssues)
            );
        }

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Technical SEO Audit — {$domain}</title>
<style>
  body { font-family: Arial, sans-serif; color: #1a1f36; margin: 32px; line-height: 1.45; }
  h1 { margin: 0 0 4px; font-size: 22px; }
  .meta { color: #525f7f; font-size: 13px; margin-bottom: 24px; }
  .kpis { display: grid; grid-template-columns: repeat(5, 1fr); gap: 12px; margin-bottom: 24px; }
  .card { border: 1px solid #dce1eb; border-radius: 6px; padding: 12px; background: #fafbfd; }
  .card span { display: block; font-size: 11px; color: #525f7f; text-transform: uppercase; }
  .card strong { font-size: 20px; }
  table { width: 100%; border-collapse: collapse; font-size: 12px; }
  th, td { border-bottom: 1px solid #e5e9f2; padding: 8px; text-align: left; word-break: break-word; }
  th { background: #f4f6fa; font-weight: 700; }
  @media print { body { margin: 12mm; } .no-print { display: none; } }
</style>
</head>
<body>
  <h1>Technical SEO Audit Report: {$project} ({$domain})</h1>
  <div class="meta">Generated (UTC): {$completed} · Health Score: {$score}</div>
  <div class="kpis">
    <div class="card"><span>Health Score</span><strong>{$score}</strong></div>
    <div class="card"><span>Pages Crawled</span><strong>{$e($run['pages_crawled'])}</strong></div>
    <div class="card"><span>Critical</span><strong>{$e($run['issues_critical'])}</strong></div>
    <div class="card"><span>High</span><strong>{$e($run['issues_high'])}</strong></div>
    <div class="card"><span>Medium / Low</span><strong>{$e(((int) $run['issues_medium']) + ((int) $run['issues_low']))}</strong></div>
  </div>
  <table>
    <thead><tr><th>URL</th><th>HTTP</th><th>Title Width</th><th>Meta Width</th><th>Words</th><th>Open Issues</th></tr></thead>
    <tbody>{$rowsHtml}</tbody>
  </table>
</body>
</html>
HTML;
    }

    /**
     * Minimal valid %PDF-1.4 deterministic text report for direct offline download.
     *
     * @param array<string, mixed> $run
     * @param list<array<string, mixed>> $pages
     */
    private function renderPdfReport(array $run, array $pages): string
    {
        $allLines = [
            'LemonBoard Technical SEO Audit Report',
            sprintf('Project: %s (%s)', (string) ($run['project_name'] ?? ''), (string) ($run['domain'] ?? '')),
            sprintf('Completed UTC: %s', (string) ($run['completed_at'] ?? $run['created_at'] ?? '')),
            sprintf(
                'Health Score: %s/100 | Pages Crawled: %d',
                $run['health_score'] !== null ? (string) $run['health_score'] : 'N/A',
                (int) ($run['pages_crawled'] ?? 0)
            ),
            sprintf(
                'Open Severity Tally -> Critical: %d | High: %d | Medium: %d | Low: %d',
                (int) ($run['issues_critical'] ?? 0),
                (int) ($run['issues_high'] ?? 0),
                (int) ($run['issues_medium'] ?? 0),
                (int) ($run['issues_low'] ?? 0)
            ),
            str_repeat('-', 84),
        ];

        foreach ($pages as $p) {
            $url = (string) ($p['url'] ?? '');
            $metaLine = sprintf(
                '  HTTP %d | Title %dpx | Meta %dpx | %d words',
                (int) ($p['status_code'] ?? 0),
                (int) ($p['title_pixel_width'] ?? 0),
                (int) ($p['meta_pixel_width'] ?? 0),
                (int) ($p['word_count'] ?? 0)
            );
            $allLines[] = strlen($url) > 84 ? substr($url, 0, 81) . '...' : $url;
            $allLines[] = $metaLine;
        }

        // Paginate cleanly across PDF pages (44 lines per page, font 10pt, leading 14pt)
        $chunks = array_chunk($allLines, 44);
        if ($chunks === []) {
            $chunks = [['LemonBoard Technical SEO Audit Report']];
        }

        $objects = [];
        $pageObjNums = [];
        $nextObj = 4; // 1=Catalog, 2=Pages, 3=Font
        foreach ($chunks as $chunk) {
            $contentObjNum = $nextObj++;
            $pageObjNum = $nextObj++;
            $pageObjNums[] = $pageObjNum;

            $streamLines = ["BT\n/F1 10 Tf\n44 756 Td\n14 TL"];
            foreach ($chunk as $idx => $line) {
                $safe = preg_replace('/[^\x20-\x7E]/', '?', $line) ?? '';
                $escaped = strtr($safe, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
                $streamLines[] = ($idx === 0 ? "({$escaped}) Tj" : "T* ({$escaped}) Tj");
            }
            $streamLines[] = 'ET';
            $stream = implode("\n", $streamLines);

            $objects[$contentObjNum] = "<< /Length " . strlen($stream) . " >>\nstream\n{$stream}\nendstream";
            $objects[$pageObjNum] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents {$contentObjNum} 0 R /Resources << /Font << /F1 3 0 R >> >> >>";
        }

        $kids = implode(' ', array_map(static fn (int $n): string => "{$n} 0 R", $pageObjNums));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = "<< /Type /Pages /Kids [{$kids}] /Count " . count($pageObjNums) . ' >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private function csvCell(mixed $val): string
    {
        if ($val === null) {
            return '';
        }
        $text = (string) $val;
        if (preg_match('/^[=+\-@\t\r]/', $text) === 1 && preg_match('/^-?\d+(?:\.\d+)?$/', trim($text)) !== 1) {
            $text = "'" . $text;
        }
        return preg_match('/[",\r\n]/', $text) === 1
            ? '"' . str_replace('"', '""', $text) . '"'
            : $text;
    }
}
