<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Core\HttpException;
use App\Core\Uuid;

final class ProjectRepository extends TenantRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $rows = $this->fetchAllScoped(
            'SELECT id, workspace_id, client_id, domain, name, industry_tag, cms, business_category,
                    primary_country, preferred_locale, target_location_code, target_language_code,
                    target_locations_json, target_search_engines_json, status, seo_score,
                    last_audit_at, gsc_property_uri, gsc_oauth_tokens_enc, share_token, created_at
             FROM projects
             WHERE workspace_id = :workspace_id
             ORDER BY created_at DESC, name ASC'
        );
        $competitorsByProject = $this->allCompetitorsByProject();

        return array_map(
            fn (array $row): array => $this->formatRow($row, $competitorsByProject[(string) $row['id']] ?? []),
            $rows
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function findOrFail(string $projectId): array
    {
        $row = $this->fetchOneScoped(
            'SELECT id, workspace_id, client_id, domain, name, industry_tag, cms, business_category,
                    primary_country, preferred_locale, target_location_code, target_language_code,
                    target_locations_json, target_search_engines_json, status, seo_score,
                    last_audit_at, gsc_property_uri, gsc_oauth_tokens_enc, share_token, created_at
             FROM projects
             WHERE id = :id AND workspace_id = :workspace_id
             LIMIT 1',
            ['id' => $projectId]
        );
        if ($row === null) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }
        return $this->formatRow($row);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $domain = (string) $input['domain'];
        $existing = $this->fetchOneScoped(
            'SELECT id FROM projects WHERE workspace_id = :workspace_id AND domain = :domain LIMIT 1',
            ['domain' => $domain]
        );
        if ($existing !== null) {
            throw new HttpException(409, 'duplicate_domain', 'A project with this domain already exists in this workspace.');
        }

        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        $shareToken = bin2hex(random_bytes(16));

        $stmt = $this->pdo->prepare(
            'INSERT INTO projects (
                id, workspace_id, client_id, domain, name, industry_tag, cms, business_category,
                primary_country, preferred_locale, target_location_code, target_language_code,
                target_locations_json, target_search_engines_json, status,
                gsc_property_uri, share_token, created_at
            ) VALUES (
                :id, :workspace_id, :client_id, :domain, :name, :industry_tag, :cms, :business_category,
                :primary_country, :preferred_locale, :target_location_code, :target_language_code,
                :target_locations_json, :target_search_engines_json, :status,
                :gsc_property_uri, :share_token, :created_at
            )'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'client_id' => $this->resolveClientId($input['clientId'] ?? null),
            'domain' => $domain,
            'name' => $input['name'],
            'industry_tag' => $input['industryTag'] ?? 'general',
            'cms' => $input['cms'] ?? null,
            'business_category' => $input['businessCategory'] ?? null,
            'primary_country' => $input['primaryCountry'] ?? 'Australia',
            'preferred_locale' => $input['preferredLocale'] ?? 'en-AU',
            'target_location_code' => (int) ($input['targetLocationCode'] ?? 2036),
            'target_language_code' => $input['targetLanguageCode'] ?? 'en',
            'target_locations_json' => json_encode($input['targetLocations'] ?? ['Australia'], JSON_UNESCAPED_SLASHES),
            'target_search_engines_json' => json_encode($input['targetSearchEngines'] ?? ['google'], JSON_UNESCAPED_SLASHES),
            'status' => $input['status'] ?? 'active',
            'gsc_property_uri' => $input['gscPropertyUri'] ?? null,
            'share_token' => $shareToken,
            'created_at' => $now,
        ]);

        return $this->findOrFail($id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $projectId, array $input): array
    {
        $current = $this->findOrFail($projectId);

        if (isset($input['domain']) && $input['domain'] !== $current['domain']) {
            $dup = $this->fetchOneScoped(
                'SELECT id FROM projects WHERE workspace_id = :workspace_id AND domain = :domain AND id <> :id LIMIT 1',
                ['domain' => $input['domain'], 'id' => $projectId]
            );
            if ($dup !== null) {
                throw new HttpException(409, 'duplicate_domain', 'Another project already uses this domain in the workspace.');
            }
        }

        $fields = [
            'domain' => $input['domain'] ?? $current['domain'],
            'name' => $input['name'] ?? $current['name'],
            'industry_tag' => $input['industryTag'] ?? $current['industryTag'],
            'cms' => array_key_exists('cms', $input) ? $input['cms'] : $current['cms'],
            'business_category' => array_key_exists('businessCategory', $input) ? $input['businessCategory'] : $current['businessCategory'],
            'primary_country' => $input['primaryCountry'] ?? $current['primaryCountry'],
            'preferred_locale' => $input['preferredLocale'] ?? $current['preferredLocale'],
            'target_location_code' => (int) ($input['targetLocationCode'] ?? $current['targetLocationCode']),
            'target_language_code' => $input['targetLanguageCode'] ?? $current['targetLanguageCode'],
            'target_locations_json' => json_encode($input['targetLocations'] ?? $current['targetLocations'], JSON_UNESCAPED_SLASHES),
            'target_search_engines_json' => json_encode($input['targetSearchEngines'] ?? $current['targetSearchEngines'], JSON_UNESCAPED_SLASHES),
            'status' => $input['status'] ?? $current['status'],
            'gsc_property_uri' => array_key_exists('gscPropertyUri', $input) ? $input['gscPropertyUri'] : $current['gscPropertyUri'],
            'id' => $projectId,
        ];

        $this->executeScoped(
            'UPDATE projects
             SET domain = :domain,
                 name = :name,
                 industry_tag = :industry_tag,
                 cms = :cms,
                 business_category = :business_category,
                 primary_country = :primary_country,
                 preferred_locale = :preferred_locale,
                 target_location_code = :target_location_code,
                 target_language_code = :target_language_code,
                 target_locations_json = :target_locations_json,
                 target_search_engines_json = :target_search_engines_json,
                 status = :status,
                 gsc_property_uri = :gsc_property_uri
             WHERE id = :id AND workspace_id = :workspace_id',
            $fields
        );

        return $this->findOrFail($projectId);
    }

    public function delete(string $projectId): void
    {
        $affected = $this->executeScoped(
            'DELETE FROM projects WHERE id = :id AND workspace_id = :workspace_id',
            ['id' => $projectId]
        );
        if ($affected === 0) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>>|null $preloadedCompetitors
     * @return array<string, mixed>
     */
    private function formatRow(array $row, ?array $preloadedCompetitors = null): array
    {
        $locations = is_string($row['target_locations_json'] ?? null)
            ? json_decode($row['target_locations_json'], true)
            : [];
        $engines = is_string($row['target_search_engines_json'] ?? null)
            ? json_decode($row['target_search_engines_json'], true)
            : ['google'];

        return [
            'id' => (string) $row['id'],
            'workspaceId' => (string) $row['workspace_id'],
            'clientId' => isset($row['client_id']) && $row['client_id'] !== null && $row['client_id'] !== '' ? (string) $row['client_id'] : null,
            'domain' => (string) $row['domain'],
            'competitors' => $preloadedCompetitors ?? $this->competitorsFor((string) $row['id']),
            'name' => (string) $row['name'],
            'industryTag' => (string) $row['industry_tag'],
            'cms' => $row['cms'] !== null ? (string) $row['cms'] : null,
            'businessCategory' => $row['business_category'] !== null ? (string) $row['business_category'] : null,
            'primaryCountry' => $row['primary_country'] !== null ? (string) $row['primary_country'] : null,
            'preferredLocale' => $row['preferred_locale'] !== null ? (string) $row['preferred_locale'] : null,
            'targetLocationCode' => (int) $row['target_location_code'],
            'targetLanguageCode' => (string) $row['target_language_code'],
            'targetLocations' => is_array($locations) ? array_values($locations) : [],
            'targetSearchEngines' => is_array($engines) ? array_values($engines) : ['google'],
            'status' => (string) $row['status'],
            'seoScore' => $row['seo_score'] !== null ? (int) $row['seo_score'] : null,
            'lastAuditAt' => $row['last_audit_at'] !== null ? (string) $row['last_audit_at'] : null,
            'gscPropertyUri' => $row['gsc_property_uri'] !== null ? (string) $row['gsc_property_uri'] : null,
            'gscConnected' => trim((string) ($row['gsc_property_uri'] ?? '')) !== ''
                && trim((string) ($row['gsc_oauth_tokens_enc'] ?? '')) !== '',
            'shareToken' => $row['share_token'] !== null ? (string) $row['share_token'] : null,
            'createdAt' => (string) $row['created_at'],
        ];
    }

    private function resolveClientId(mixed $clientId): ?string
    {
        if (is_string($clientId) && Uuid::isValid($clientId)) {
            $row = $this->fetchOneScoped(
                'SELECT id FROM clients WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
                ['id' => $clientId]
            );
            if ($row === null) {
                throw new HttpException(404, 'client_not_found', 'Client not found.');
            }
            return $clientId;
        }
        try {
            $fallback = $this->fetchOneScoped(
                'SELECT id FROM clients WHERE workspace_id = :workspace_id ORDER BY created_at ASC LIMIT 1',
                []
            );
        } catch (\Throwable) {
            return null;
        }
        return is_array($fallback) ? (string) $fallback['id'] : null;
    }

    /**
     * Batch-loads all workspace competitors once grouped by project_id to avoid N+1 queries.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function allCompetitorsByProject(): array
    {
        try {
            $rows = $this->fetchAllScoped(
                'SELECT id, project_id, name, domain, priority FROM competitors
                 WHERE workspace_id = :workspace_id
                 ORDER BY name ASC'
            );
        } catch (\Throwable) {
            return [];
        }
        $grouped = [];
        foreach ($rows as $row) {
            $pid = (string) $row['project_id'];
            $grouped[$pid][] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'domain' => (string) $row['domain'],
                'priority' => (string) $row['priority'],
                'backlinks' => [],
            ];
        }
        return $grouped;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function competitorsFor(string $projectId): array
    {
        try {
            $rows = $this->fetchAllScoped(
                'SELECT id, name, domain, priority FROM competitors
                 WHERE workspace_id = :workspace_id AND project_id = :project_id
                 ORDER BY name ASC',
                ['project_id' => $projectId]
            );
        } catch (\Throwable) {
            return [];
        }
        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'name' => (string) $row['name'],
            'domain' => (string) $row['domain'],
            'priority' => (string) $row['priority'],
            'backlinks' => [],
        ], $rows);
    }
}
