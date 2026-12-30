<?php

declare(strict_types=1);

namespace App\Delivery;

use App\Auth\WorkspaceContext;
use App\Core\Crypto;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Repositories\TenantRepository;
use PDO;

final class DeliveryRepository extends TenantRepository
{
    /** @var array<string, bool> */
    private array $columnCache = [];

    public function __construct(
        PDO $pdo,
        WorkspaceContext $context,
        private readonly ?Crypto $crypto = null,
    ) {
        parent::__construct($pdo, $context);
    }

    /**
     * @param array<string, string> $filters
     * @return array<string, mixed>
     */
    public function keywordDashboard(string $projectId, array $filters = []): array
    {
        $project = $this->requireProject($projectId);
        $sql = 'SELECT * FROM tracked_keywords WHERE workspace_id = :workspace_id AND project_id = :project_id';
        $params = ['project_id' => $projectId];
        foreach (['intent' => 'intent', 'device' => 'device', 'location' => 'location'] as $filter => $column) {
            $value = trim((string) ($filters[$filter] ?? ''));
            if ($value !== '') {
                $sql .= " AND {$column} = :{$filter}";
                $params[$filter] = $value;
            }
        }
        $query = trim((string) ($filters['q'] ?? ''));
        if ($query !== '') {
            $sql .= ' AND keyword LIKE :q';
            $params['q'] = '%' . $query . '%';
        }
        $sql .= ' ORDER BY keyword ASC';
        $rows = $this->fetchAllScoped($sql, $params);
        $crawledPages = $this->latestCrawledPages($projectId);
        $keywords = [];
        foreach ($rows as $row) {
            $keywords[] = $this->formatKeyword($row, $project, $crawledPages);
        }
        $groups = $this->fetchAllScoped(
            'SELECT id, name FROM keyword_groups WHERE workspace_id = :workspace_id AND project_id = :project_id ORDER BY name ASC',
            ['project_id' => $projectId]
        );

        $measured = 0;
        $improved = 0;
        $declined = 0;
        $unchanged = 0;
        $top3 = 0;
        $top10 = 0;
        $top100 = 0;
        foreach ($keywords as $keyword) {
            $latest = $keyword['movement']['latest'] ?? null;
            if ($latest === null) {
                continue;
            }
            $measured++;
            if ($latest <= 3) {
                $top3++;
            }
            if ($latest <= 10) {
                $top10++;
            }
            if ($latest <= 100) {
                $top100++;
            }
            $movementStatus = $keyword['movement']['status'] ?? null;
            if ($movementStatus === 'improved') {
                $improved++;
            } elseif ($movementStatus === 'declined') {
                $declined++;
            } elseif ($movementStatus === 'unchanged') {
                $unchanged++;
            }
        }

        return [
            'keywords' => $keywords,
            'groups' => array_map(static fn (array $group): array => [
                'id' => (string) $group['id'],
                'name' => (string) $group['name'],
            ], $groups),
            'summary' => [
                'total' => count($keywords),
                'tracked' => count($keywords),
                'measured' => $measured,
                'improved' => $improved,
                'declined' => $declined,
                'unchanged' => $unchanged,
                'top3' => $top3,
                'top10' => $top10,
                'top100' => $top100,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createKeyword(string $projectId, array $input): array
    {
        $this->requireProject($projectId);
        $keyword = $this->cleanKeyword((string) ($input['keyword'] ?? ''));
        $device = $this->enum((string) ($input['device'] ?? 'desktop'), ['desktop', 'mobile'], 'desktop');
        $location = trim((string) ($input['location'] ?? ''));
        if ($location === '') {
            $location = $this->defaultProjectLocation($projectId);
        }
        $existing = $this->fetchOneScoped(
            'SELECT id FROM tracked_keywords
             WHERE workspace_id = :workspace_id AND project_id = :project_id AND keyword = :keyword AND device = :device AND location = :location
             LIMIT 1',
            ['project_id' => $projectId, 'keyword' => $keyword, 'device' => $device, 'location' => $location]
        );
        if ($existing !== null) {
            throw new HttpException(409, 'duplicate_keyword', 'That keyword is already tracked for this device and location.');
        }

        $groupId = $this->nullableId($input['groupId'] ?? null);
        if ($groupId !== null) {
            $group = $this->fetchOneScoped(
                'SELECT id FROM keyword_groups WHERE id = :id AND workspace_id = :workspace_id AND project_id = :project_id LIMIT 1',
                ['id' => $groupId, 'project_id' => $projectId]
            );
            if ($group === null) {
                throw new HttpException(422, 'invalid_group', 'Keyword group not found for this website.');
            }
        }

        $now = gmdate('Y-m-d H:i:s');
        $id = Uuid::v4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO tracked_keywords (
                id, workspace_id, project_id, group_id, keyword, search_volume, difficulty, cpc,
                intent, device, location, language_code, source, created_at
             ) VALUES (
                :id, :workspace_id, :project_id, :group_id, :keyword, :search_volume, :difficulty, :cpc,
                :intent, :device, :location, :language_code, :source, :created_at
             )'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'project_id' => $projectId,
            'group_id' => $groupId,
            'keyword' => $keyword,
            'search_volume' => $this->nullableInt($input['searchVolume'] ?? null),
            'difficulty' => $this->nullableInt($input['difficulty'] ?? null),
            'cpc' => $this->nullableNumber($input['cpc'] ?? null),
            'intent' => $this->enum((string) ($input['intent'] ?? 'commercial'), ['informational', 'commercial', 'transactional', 'navigational'], 'commercial'),
            'device' => $device,
            'location' => $location,
            'language_code' => substr(trim((string) ($input['language'] ?? 'en')) ?: 'en', 0, 10),
            'source' => substr(trim((string) ($input['source'] ?? 'manual')) ?: 'manual', 0, 40),
            'created_at' => $now,
        ]);

        return ['keyword' => $this->keywordById($id)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateKeyword(string $keywordId, array $input): array
    {
        $row = $this->requireKeyword($keywordId);
        $newKeyword = array_key_exists('keyword', $input) ? $this->cleanKeyword((string) $input['keyword']) : (string) $row['keyword'];
        $newDevice = $this->enum((string) ($input['device'] ?? $row['device']), ['desktop', 'mobile'], (string) $row['device']);
        $newLocation = array_key_exists('location', $input) ? trim((string) $input['location']) : (string) $row['location'];

        $dup = $this->fetchOneScoped(
            'SELECT id FROM tracked_keywords
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND keyword = :keyword AND device = :device AND location = :location
               AND id <> :id
             LIMIT 1',
            [
                'project_id' => (string) $row['project_id'],
                'keyword' => $newKeyword,
                'device' => $newDevice,
                'location' => $newLocation,
                'id' => $keywordId,
            ]
        );
        if ($dup !== null) {
            throw new HttpException(409, 'duplicate_keyword', 'That keyword is already tracked for this device and location.');
        }

        $groupId = array_key_exists('groupId', $input) ? $this->nullableId($input['groupId']) : ($row['group_id'] !== null ? (string) $row['group_id'] : null);
        if ($groupId !== null) {
            $group = $this->fetchOneScoped(
                'SELECT id FROM keyword_groups WHERE id = :id AND workspace_id = :workspace_id AND project_id = :project_id LIMIT 1',
                ['id' => $groupId, 'project_id' => (string) $row['project_id']]
            );
            if ($group === null) {
                throw new HttpException(422, 'invalid_group', 'Keyword group not found for this website.');
            }
        }

        $stmt = $this->pdo->prepare(
            'UPDATE tracked_keywords
             SET group_id = :group_id, keyword = :keyword, search_volume = :search_volume, difficulty = :difficulty, cpc = :cpc,
                 intent = :intent, device = :device, location = :location, language_code = :language_code, source = :source
             WHERE id = :id AND workspace_id = :workspace_id'
        );
        $stmt->execute([
            'group_id' => $groupId,
            'keyword' => $newKeyword,
            'search_volume' => array_key_exists('searchVolume', $input) ? $this->nullableInt($input['searchVolume']) : $row['search_volume'],
            'difficulty' => array_key_exists('difficulty', $input) ? $this->nullableInt($input['difficulty']) : $row['difficulty'],
            'cpc' => array_key_exists('cpc', $input) ? $this->nullableNumber($input['cpc']) : $row['cpc'],
            'intent' => $this->enum((string) ($input['intent'] ?? $row['intent']), ['informational', 'commercial', 'transactional', 'navigational'], (string) $row['intent']),
            'device' => $newDevice,
            'location' => $newLocation,
            'language_code' => substr(trim((string) ($input['language'] ?? $row['language_code'])) ?: 'en', 0, 10),
            'source' => substr(trim((string) ($input['source'] ?? $row['source'])) ?: 'manual', 0, 40),
            'id' => $keywordId,
            'workspace_id' => $this->workspaceId(),
        ]);

        return ['keyword' => $this->keywordById($keywordId)];
    }

    public function deleteKeyword(string $keywordId): void
    {
        $this->requireKeyword($keywordId);
        $this->executeScoped('DELETE FROM tracked_keywords WHERE id = :id AND workspace_id = :workspace_id', ['id' => $keywordId]);
    }

    /**
     * @return array<string, mixed>
     */
    public function createGroup(string $projectId, string $name): array
    {
        $this->requireProject($projectId);
        $clean = trim($name);
        if ($clean === '' || strlen($clean) > 120) {
            throw new HttpException(422, 'validation_error', 'Group name is required.');
        }
        $existing = $this->fetchOneScoped(
            'SELECT id, name FROM keyword_groups WHERE workspace_id = :workspace_id AND project_id = :project_id AND name = :name LIMIT 1',
            ['project_id' => $projectId, 'name' => $clean]
        );
        if ($existing !== null) {
            return ['group' => ['id' => (string) $existing['id'], 'name' => (string) $existing['name']]];
        }
        $id = Uuid::v4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO keyword_groups (id, workspace_id, project_id, name, created_at)
             VALUES (:id, :workspace_id, :project_id, :name, :created_at)'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'project_id' => $projectId,
            'name' => $clean,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return ['group' => ['id' => $id, 'name' => $clean]];
    }

    /**
     * @return array<string, mixed>
     */
    public function importKeywords(string $projectId, string $csv): array
    {
        $project = $this->requireProject($projectId);
        $defaultLocation = $this->defaultProjectLocation($projectId);
        $table = $this->csvTable($csv);
        $imported = 0;
        $skipped = 0;
        foreach ($table['rows'] as $row) {
            if ($table['headerless']) {
                $parsed = $this->parseHeaderlessKeywordRow($row);
                $keyword = $parsed['keyword'];
                $volumeVal = $parsed['searchVolume'];
                $kdVal = $parsed['difficulty'];
                $cpcVal = $parsed['cpc'];
                $intentVal = 'commercial';
                $locationVal = $defaultLocation;
                $deviceVal = 'desktop';
            } else {
                $keyword = $this->csvValue($row, ['keyword', 'topqueries', 'query', 'searchquery', 'term', 'keyphrase']) ?? '';
                $volumeRaw = $this->csvValue($row, ['searchvolume', 'volume', 'avgmonthlysearches', 'monthlysearches', 'vol', 'searches']);
                $kdRaw = $this->csvValue($row, ['difficulty', 'kd', 'sd', 'seodifficulty', 'keyworddifficulty', 'seo_difficulty']);
                $cpcRaw = $this->csvValue($row, ['cpc', 'costperclick']);
                $volumeVal = $volumeRaw !== null ? $this->csvNumber($volumeRaw) : null;
                $kdVal = $kdRaw !== null ? $this->csvNumber($kdRaw) : null;
                $cpcVal = $cpcRaw !== null ? $this->csvNumber($cpcRaw) : null;
                $intentVal = $this->csvValue($row, ['intent', 'searchintent']) ?? 'commercial';
                $locationVal = $this->csvValue($row, ['location', 'country', 'market']) ?? $defaultLocation;
                $deviceVal = $this->csvValue($row, ['device']) ?? 'desktop';
            }
            if ($keyword === '') {
                continue;
            }
            try {
                $this->createKeyword($projectId, [
                    'keyword' => $keyword,
                    'searchVolume' => $volumeVal,
                    'difficulty' => $kdVal,
                    'cpc' => $cpcVal,
                    'intent' => $intentVal,
                    'location' => $locationVal,
                    'device' => $deviceVal,
                    'source' => 'import',
                ]);
                $imported++;
            } catch (HttpException $e) {
                if ($e->status() === 409) {
                    $skipped++;
                    continue;
                }
                throw $e;
            }
        }
        if ($imported === 0 && $skipped === 0) {
            throw new HttpException(422, 'csv_no_matching_rows', $this->csvNoMatchMessage($table['headers'], 'keyword, searchVolume, intent, location (or Top queries)'));
        }
        $dashboard = $this->keywordDashboard($projectId);

        return $dashboard + ['imported' => $imported, 'skipped' => $skipped];
    }

    /**
     * @return array<string, mixed>
     */
    public function importRankings(string $projectId, string $csv): array
    {
        $this->requireProject($projectId);
        $table = $this->csvTable($csv);
        $imported = 0;
        foreach ($table['rows'] as $row) {
            $keyword = $this->csvValue($row, ['keyword', 'topqueries', 'query', 'searchquery', 'term', 'keyphrase'])
                ?? ($table['headerless'] ? trim((string) ($row[0] ?? '')) : '');
            $positionRaw = $this->csvValue($row, ['position', 'rank', 'rankposition', 'averageposition', 'avgposition', 'currentposition', 'googleposition'])
                ?? ($table['headerless'] ? ($row[1] ?? null) : null);
            $recorded = $this->csvValue($row, ['date', 'recordedat', 'snapshotdate', 'checkedat'])
                ?? ($table['headerless'] ? ($row[2] ?? null) : null);
            $position = $positionRaw !== null ? $this->csvNumber($positionRaw) : null;
            if ($keyword === '' || $position === null || $position <= 0) {
                continue;
            }
            $keywordId = $this->findOrCreateKeywordId($projectId, $keyword);
            $this->insertRanking($keywordId, (int) round($position), 'import', $this->parseDate($recorded));
            $imported++;
        }
        if ($imported === 0) {
            throw new HttpException(422, 'csv_no_matching_rows', $this->csvNoMatchMessage($table['headers'], 'keyword, position, date (or GSC Queries CSV: Top queries, Position)'));
        }

        return $this->keywordDashboard($projectId) + ['imported' => $imported];
    }

    /**
     * Writes clearly labelled sample history so the ranking chart can be exercised without a rank provider.
     *
     * @return array<string, mixed>
     */
    public function sampleRankings(string $projectId, int $days): array
    {
        $this->requireProject($projectId);
        $days = max(7, min(90, $days));
        $keywords = $this->fetchAllScoped(
            'SELECT id, keyword FROM tracked_keywords WHERE workspace_id = :workspace_id AND project_id = :project_id',
            ['project_id' => $projectId]
        );
        if ($keywords === []) {
            throw new HttpException(422, 'no_keywords', 'Track at least one keyword before generating sample history.');
        }
        foreach ($keywords as $index => $keyword) {
            $start = 18 + ($index % 12);
            for ($day = $days; $day >= 0; $day -= 3) {
                $position = max(1, $start - (int) floor(($days - $day) / 6));
                $this->insertRanking(
                    (string) $keyword['id'],
                    $position,
                    'sample',
                    gmdate('Y-m-d H:i:s', time() - ($day * 86400))
                );
            }
        }

        return $this->keywordDashboard($projectId);
    }

    public function exportKeywords(string $projectId, array $filters = []): string
    {
        $dashboard = $this->keywordDashboard($projectId, $filters);
        $lines = ['keyword,intent,device,location,searchVolume,difficulty,latestPosition,movement'];
        foreach ($dashboard['keywords'] as $keyword) {
            $lines[] = implode(',', [
                $this->csvCell($keyword['keyword']),
                $this->csvCell($keyword['intent']),
                $this->csvCell($keyword['device']),
                $this->csvCell($keyword['location']),
                $this->csvCell($keyword['searchVolume']),
                $this->csvCell($keyword['difficulty']),
                $this->csvCell($keyword['movement']['latest'] ?? ''),
                $this->csvCell($keyword['movement']['status'] ?? ''),
            ]);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string, mixed>
     */
    public function seoDashboard(string $projectId): array
    {
        $project = $this->requireProject($projectId);
        $workspace = $this->fetchOneScoped('SELECT name FROM workspaces WHERE id = :workspace_id AND id = :id', ['id' => $this->workspaceId()]);
        $metrics = $this->fetchAllScoped(
            'SELECT metric_date, url, clicks, impressions, ctr, average_position, organic_traffic
             FROM page_metrics WHERE workspace_id = :workspace_id AND project_id = :project_id
             ORDER BY metric_date ASC',
            ['project_id' => $projectId]
        );
        $metricsSource = $metrics !== [] ? 'search_console' : '';
        // Automatically link live Search Console API/CSV snapshots when page_metrics have not been imported.
        if ($metrics === []) {
            try {
                $gscRows = $this->fetchAllScoped(
                    'SELECT snapshot_date AS metric_date, page_url AS url, clicks, impressions, ctr,
                            avg_position AS average_position, clicks AS organic_traffic, source
                     FROM gsc_page_query_snapshots
                     WHERE workspace_id = :workspace_id AND project_id = :project_id
                     ORDER BY snapshot_date ASC',
                    ['project_id' => $projectId]
                );
                if ($gscRows !== []) {
                    $metrics = $gscRows;
                    $metricsSource = (string) ($gscRows[0]['source'] ?? 'gsc_api');
                }
            } catch (\Throwable) {
                $metrics = [];
            }
        }
        $clicks = 0;
        $impressions = 0;
        $traffic = 0;
        $positionWeight = 0.0;
        $positionImpressions = 0;
        $lastUpdated = null;
        /** @var array<string, array{date: string, clicks: int, organicTraffic: int, impressions: int}> $byDate */
        $byDate = [];
        /** @var array<string, array{url: string, clicks: int, impressions: int, organicTraffic: int}> $byUrl */
        $byUrl = [];
        foreach ($metrics as $metric) {
            $clicks += (int) $metric['clicks'];
            $impressions += (int) $metric['impressions'];
            $traffic += (int) $metric['organic_traffic'];
            $impressionsForPosition = max(1, (int) $metric['impressions']);
            if ($metric['average_position'] !== null) {
                $positionWeight += (float) $metric['average_position'] * $impressionsForPosition;
                $positionImpressions += $impressionsForPosition;
            }
            $date = substr((string) $metric['metric_date'], 0, 10);
            $lastUpdated = $date;
            if (!isset($byDate[$date])) {
                $byDate[$date] = ['date' => $date, 'clicks' => 0, 'organicTraffic' => 0, 'impressions' => 0];
            }
            $byDate[$date]['clicks'] += (int) $metric['clicks'];
            $byDate[$date]['organicTraffic'] += (int) $metric['organic_traffic'];
            $byDate[$date]['impressions'] += (int) $metric['impressions'];
            $url = (string) $metric['url'];
            if (!isset($byUrl[$url])) {
                $byUrl[$url] = ['url' => $url, 'clicks' => 0, 'impressions' => 0, 'organicTraffic' => 0];
            }
            $byUrl[$url]['clicks'] += (int) $metric['clicks'];
            $byUrl[$url]['impressions'] += (int) $metric['impressions'];
            $byUrl[$url]['organicTraffic'] += (int) $metric['organic_traffic'];
        }
        ksort($byDate);
        usort($byUrl, static fn (array $a, array $b): int => $b['clicks'] <=> $a['clicks']);

        $keywordRows = $this->keywordDashboard($projectId)['keywords'];
        $movement = ['improved' => 0, 'declined' => 0, 'unchanged' => 0, 'top3' => 0, 'top10' => 0, 'top100' => 0, 'measured' => 0];
        $topKeywords = [];
        $rankingByDate = [];
        foreach ($keywordRows as $keyword) {
            $latest = $keyword['movement']['latest'] ?? null;
            $status = $keyword['movement']['status'] ?? null;
            if ($latest !== null) {
                $movement['measured']++;
                if ($latest <= 3) {
                    $movement['top3']++;
                }
                if ($latest <= 10) {
                    $movement['top10']++;
                }
                if ($latest <= 100) {
                    $movement['top100']++;
                }
            }
            if ($status === 'improved') {
                $movement['improved']++;
            } elseif ($status === 'declined') {
                $movement['declined']++;
            } elseif ($status === 'unchanged') {
                $movement['unchanged']++;
            }
            if ($latest !== null) {
                $change = null;
                if ($keyword['movement']['previous'] !== null) {
                    $change = (int) $keyword['movement']['previous'] - (int) $latest;
                }
                $topKeywords[] = ['keyword' => $keyword['keyword'], 'position' => $latest, 'change' => $change];
            }
            foreach ($keyword['rankings'] as $ranking) {
                $date = substr((string) $ranking['recordedAt'], 0, 10);
                $rankingByDate[$date][] = (int) $ranking['rankPosition'];
            }
        }
        usort($topKeywords, static fn (array $a, array $b): int => ($a['position'] ?? 999) <=> ($b['position'] ?? 999));

        $rankingTrend = [];
        $movementTrend = [];
        foreach ($rankingByDate as $date => $positions) {
            $rankingTrend[] = [
                'date' => $date,
                'averagePosition' => round(array_sum($positions) / max(1, count($positions)), 2),
            ];
        }
        usort($rankingTrend, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));
        if ($movement['measured'] > 0 && $lastUpdated === null) {
            $lastUpdated = gmdate('Y-m-d');
        }
        if ($movement['measured'] > 0) {
            $movementTrend[] = [
                'date' => $lastUpdated ?? gmdate('Y-m-d'),
                'improved' => $movement['improved'],
                'declined' => $movement['declined'],
                'unchanged' => $movement['unchanged'],
            ];
        }

        $openTasks = (int) $this->fetchOneScoped(
            "SELECT COUNT(*) AS total FROM tasks
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND status NOT IN ('done', 'cancelled')",
            ['project_id' => $projectId]
        )['total'];
        $overdue = (int) $this->fetchOneScoped(
            "SELECT COUNT(*) AS total FROM tasks
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND status NOT IN ('done', 'cancelled')
               AND deadline IS NOT NULL AND deadline < :now",
            ['project_id' => $projectId, 'now' => gmdate('Y-m-d H:i:s')]
        )['total'];
        $backlinkCount = (int) $this->fetchOneScoped(
            'SELECT COUNT(*) AS total FROM backlinks WHERE workspace_id = :workspace_id AND project_id = :project_id',
            ['project_id' => $projectId]
        )['total'];
        $backlinks = $this->fetchAllScoped(
            'SELECT id, source_url, target_url, anchor_text, domain_authority, is_dofollow, discovered_at
             FROM backlinks WHERE workspace_id = :workspace_id AND project_id = :project_id
             ORDER BY discovered_at DESC LIMIT 200',
            ['project_id' => $projectId]
        );
        $competitors = $this->competitorRows($projectId);
        $voice = [];
        $ownScore = 0;
        foreach ($keywordRows as $keyword) {
            $latest = $keyword['movement']['latest'] ?? null;
            if ($latest !== null && ($keyword['movement']['previous'] ?? null) !== null) {
                $ownScore += max(0, 101 - (int) $latest);
            }
        }
        $competitorSlices = [];
        foreach ($competitors as $competitor) {
            if (($competitor['visibilityScore'] ?? 0) > 0) {
                $competitorSlices[] = [
                    'name' => $competitor['name'],
                    'domain' => $competitor['domain'],
                    'share' => $competitor['visibilityScore'],
                ];
            }
        }
        if ($ownScore > 0 && $competitorSlices !== []) {
            $voice[] = ['name' => (string) $project['domain'], 'domain' => (string) $project['domain'], 'share' => $ownScore];
            array_push($voice, ...$competitorSlices);
        }
        $voiceTotal = array_sum(array_column($voice, 'share'));
        if ($voiceTotal > 0) {
            foreach ($voice as &$slice) {
                $slice['share'] = round(($slice['share'] / $voiceTotal) * 100, 1);
            }
            unset($slice);
        }

        $critical = 0;
        try {
            $audit = $this->fetchOneScoped(
                'SELECT issues_critical, health_score FROM audit_runs
                 WHERE workspace_id = :workspace_id AND project_id = :project_id
                 ORDER BY created_at DESC LIMIT 1',
                ['project_id' => $projectId]
            );
            $critical = (int) ($audit['issues_critical'] ?? 0);
            if (is_array($audit) && $audit['health_score'] !== null) {
                $project['seo_score'] = $audit['health_score'];
            }
        } catch (\Throwable) {
            $critical = 0;
        }

        $liveRankings = 0;
        foreach ($keywordRows as $keyword) {
            if (($keyword['rankingSource'] ?? '') !== '' && ($keyword['rankingSource'] ?? '') !== 'sample' && ($keyword['movement']['latest'] ?? null) !== null) {
                $liveRankings++;
            }
        }
        $liveReadings = $this->livePageReadings($projectId);
        $hasLive = $metrics !== [] || $liveRankings > 0 || $backlinkCount > 0 || $liveReadings !== null;

        $gscConnected = false;
        try {
            $gscMeta = $this->fetchOneScoped(
                'SELECT gsc_property_uri, gsc_oauth_tokens_enc FROM projects WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
                ['id' => $projectId]
            );
            $gscConnected = is_array($gscMeta)
                && trim((string) ($gscMeta['gsc_property_uri'] ?? '')) !== ''
                && trim((string) ($gscMeta['gsc_oauth_tokens_enc'] ?? '')) !== '';
        } catch (\Throwable) {
            $gscConnected = false;
        }

        return [
            'website' => ['id' => (string) $project['id'], 'domain' => (string) $project['domain']],
            'client' => ['id' => $this->clientIdForProject($projectId), 'companyName' => $this->clientNameForProject($projectId, (string) ($workspace['name'] ?? 'Workspace'))],
            'audience' => 'internal',
            'gscConnected' => $gscConnected,
            'gscPropertyUri' => isset($gscMeta['gsc_property_uri']) && $gscMeta['gsc_property_uri'] !== '' ? (string) $gscMeta['gsc_property_uri'] : null,
            'freshness' => [
                'mode' => $hasLive ? 'live' : 'empty',
                'lastUpdatedAt' => $liveReadings['auditedAt'] ?? $lastUpdated,
                'source' => $metrics !== [] ? ($metricsSource !== '' ? $metricsSource : 'search_console') : ($liveReadings !== null ? 'live_crawl' : ($liveRankings > 0 ? 'rankings' : 'none')),
            ],
            'liveReadings' => $liveReadings,
            'trackedKeywordsCount' => count($keywordRows),
            'kpis' => [
                'organicTraffic' => $metrics === [] ? null : $traffic,
                'clicks' => $metrics === [] ? null : $clicks,
                'impressions' => $metrics === [] ? null : $impressions,
                'ctr' => $impressions > 0 ? round($clicks / $impressions, 4) : null,
                'averagePosition' => $positionImpressions > 0 ? round($positionWeight / $positionImpressions, 2) : null,
                'seoScore' => $project['seo_score'] !== null ? (int) $project['seo_score'] : null,
                'rankingMovement' => $movement,
                'tasks' => ['open' => $openTasks, 'overdue' => $overdue],
                'backlinks' => $backlinkCount,
                'auditHealth' => ['criticalIssues' => $critical],
            ],
            'trends' => [
                'traffic' => array_values($byDate),
                'ranking' => $rankingTrend,
                'keywordMovement' => $movementTrend,
                'distribution' => [
                    ['bucket' => 'Top 3', 'count' => $movement['top3'], 'name' => 'Top 3', 'value' => $movement['top3']],
                    ['bucket' => 'Top 10', 'count' => $movement['top10'], 'name' => 'Top 10', 'value' => $movement['top10']],
                    ['bucket' => 'Top 100', 'count' => $movement['top100'], 'name' => 'Top 100', 'value' => $movement['top100']],
                ],
            ],
            'topKeywords' => array_slice($topKeywords, 0, 50),
            'topPages' => array_slice(array_values($byUrl), 0, 50),
            'shareOfVoice' => $voice,
            'competitors' => $competitors,
            'backlinks' => array_map(static fn (array $row): array => [
                'id' => (string) $row['id'],
                'sourceUrl' => (string) $row['source_url'],
                'targetUrl' => (string) $row['target_url'],
                'anchorText' => (string) $row['anchor_text'],
                'domainAuthority' => $row['domain_authority'] !== null ? (int) $row['domain_authority'] : null,
                'isDofollow' => (int) $row['is_dofollow'] === 1,
                'discoveredAt' => (string) $row['discovered_at'],
            ], $backlinks),
        ];
    }

    /**
     * Imports Search Console / GA4 CSV (Pages, Queries, Dates, or combined page+query exports).
     *
     * @return array{imported: int, mode: string, headers: list<string>, matchedRankings: int}
     */
    public function importMetrics(string $projectId, string $csv): array
    {
        $project = $this->requireProject($projectId);
        $table = $this->csvTable($csv);
        $imported = 0;
        $matchedRankings = 0;
        $mode = 'pages';
        $now = gmdate('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'INSERT INTO page_metrics (
                id, workspace_id, project_id, metric_date, url, clicks, impressions, ctr, average_position, organic_traffic, created_at
             ) VALUES (
                :id, :workspace_id, :project_id, :metric_date, :url, :clicks, :impressions, :ctr, :average_position, :organic_traffic, :created_at
             )'
        );
        $gscInsert = null;
        $gscCheck = null;
        $gscUpdate = null;
        try {
            $gscCheck = $this->pdo->prepare(
                'SELECT id FROM gsc_page_query_snapshots
                 WHERE project_id = :project_id AND snapshot_date = :snapshot_date
                   AND page_url_hash = :page_url_hash AND query_hash = :query_hash
                 LIMIT 1'
            );
            $gscUpdate = $this->pdo->prepare(
                'UPDATE gsc_page_query_snapshots
                 SET clicks = :clicks, impressions = :impressions, ctr = :ctr,
                     avg_position = :avg_position, source = :source, synced_at = :synced_at
                 WHERE id = :id AND workspace_id = :workspace_id'
            );
            $gscInsert = $this->pdo->prepare(
                'INSERT INTO gsc_page_query_snapshots (
                    id, workspace_id, project_id, snapshot_date, page_url, page_url_hash,
                    query_text, query_hash, clicks, impressions, ctr, avg_position, source, synced_at
                 ) VALUES (
                    :id, :workspace_id, :project_id, :snapshot_date, :page_url, :page_url_hash,
                    :query_text, :query_hash, :clicks, :impressions, :ctr, :avg_position, :source, :synced_at
                 )'
            );
        } catch (\Throwable) {
            $gscInsert = null;
        }
        $trackedByName = [];
        try {
            foreach ($this->fetchAllScoped(
                'SELECT id, keyword FROM tracked_keywords WHERE workspace_id = :workspace_id AND project_id = :project_id',
                ['project_id' => $projectId]
            ) as $kwRow) {
                $trackedByName[strtolower(trim((string) $kwRow['keyword']))] = (string) $kwRow['id'];
            }
        } catch (\Throwable) {
            $trackedByName = [];
        }

        foreach ($table['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $url = $this->csvValue($row, ['url', 'page', 'toppages', 'landingpage', 'landingpageurl', 'pageurl', 'targeturl', 'finalurl', 'address']);
            $query = $this->csvValue($row, ['query', 'topqueries', 'keyword', 'searchquery', 'term', 'queries']);
            $dateRaw = $this->csvValue($row, ['date', 'day', 'snapshotdate', 'metricdate', 'period']);
            $clicksRaw = $this->csvValue($row, ['clicks', 'organicclicks', 'totalclicks']);
            $impressionsRaw = $this->csvValue($row, ['impressions', 'organicimpressions', 'totalimpressions']);
            $ctrRaw = $this->csvValue($row, ['ctr', 'clickthroughrate']);
            $posRaw = $this->csvValue($row, ['position', 'averageposition', 'avgposition', 'rank', 'avgrank']);
            $trafficRaw = $this->csvValue($row, ['organicsessions', 'organictraffic', 'sessions', 'visits', 'users', 'totalusers']);

            $clicks = (int) round($this->csvNumber($clicksRaw ?? '0') ?? 0);
            $impressions = (int) round($this->csvNumber($impressionsRaw ?? '0') ?? 0);
            $position = $posRaw !== null ? $this->csvNumber($posRaw) : null;
            $traffic = $trafficRaw !== null ? (int) round($this->csvNumber($trafficRaw) ?? $clicks) : $clicks;
            $ctr = $this->parseCtr($ctrRaw, $clicks, $impressions);
            $metricDate = $this->parseDate($dateRaw, true);

            // Need at least one identifying dimension (url, query, or date with clicks/impressions)
            if ($url === null && $query === null && ($dateRaw === null || ($clicksRaw === null && $impressionsRaw === null))) {
                continue;
            }

            if ($query !== null && $gscInsert !== null && $gscCheck !== null && $gscUpdate !== null) {
                $mode = $url !== null ? 'page_query' : 'queries';
                $pageVal = substr($url ?? ('https://' . (string) $project['domain'] . '/'), 0, 2048);
                $queryVal = substr($query, 0, 512);
                $pageHash = hash('sha256', $pageVal);
                $queryHash = hash('sha256', strtolower($queryVal));
                $gscCheck->execute([
                    'project_id' => $projectId,
                    'snapshot_date' => $metricDate,
                    'page_url_hash' => $pageHash,
                    'query_hash' => $queryHash,
                ]);
                $existingId = $gscCheck->fetchColumn();
                if (is_string($existingId) && $existingId !== '') {
                    $gscUpdate->execute([
                        'clicks' => max(0, $clicks),
                        'impressions' => max(0, $impressions),
                        'ctr' => $ctr,
                        'avg_position' => $position ?? 0.0,
                        'source' => 'gsc_csv',
                        'synced_at' => $now,
                        'id' => $existingId,
                        'workspace_id' => $this->workspaceId(),
                    ]);
                } else {
                    $gscInsert->execute([
                        'id' => Uuid::v4(),
                        'workspace_id' => $this->workspaceId(),
                        'project_id' => $projectId,
                        'snapshot_date' => $metricDate,
                        'page_url' => $pageVal,
                        'page_url_hash' => $pageHash,
                        'query_text' => $queryVal,
                        'query_hash' => $queryHash,
                        'clicks' => max(0, $clicks),
                        'impressions' => max(0, $impressions),
                        'ctr' => $ctr,
                        'avg_position' => $position ?? 0.0,
                        'source' => 'gsc_csv',
                        'synced_at' => $now,
                    ]);
                }
                // Update matching tracked keyword ranking from real GSC avg position
                $kwKey = strtolower(trim($queryVal));
                if ($position !== null && $position > 0 && isset($trackedByName[$kwKey])) {
                    $this->insertRanking($trackedByName[$kwKey], (int) max(1, round($position)), 'gsc_csv', $metricDate . ' 00:00:00');
                    $matchedRankings++;
                }
                $imported++;
                continue;
            }

            $metricUrl = substr($url ?? ($query !== null ? ('query:' . $query) : '/'), 0, 2048);
            $stmt->execute([
                'id' => Uuid::v4(),
                'workspace_id' => $this->workspaceId(),
                'project_id' => $projectId,
                'metric_date' => $metricDate,
                'url' => $metricUrl,
                'clicks' => max(0, $clicks),
                'impressions' => max(0, $impressions),
                'ctr' => $ctr,
                'average_position' => $position,
                'organic_traffic' => max(0, $traffic),
                'created_at' => $now,
            ]);
            if ($query !== null && $position !== null && $position > 0) {
                $kwKey = strtolower(trim($query));
                if (isset($trackedByName[$kwKey])) {
                    $this->insertRanking($trackedByName[$kwKey], (int) max(1, round($position)), 'gsc_csv', $metricDate . ' 00:00:00');
                    $matchedRankings++;
                }
            }
            $imported++;
        }

        if ($imported === 0) {
            throw new HttpException(
                422,
                'csv_no_matching_rows',
                $this->csvNoMatchMessage($table['headers'], 'GSC Pages (Top pages, Clicks, Impressions, CTR, Position), GSC Queries (Top queries, Clicks, Impressions, CTR, Position), GSC Dates (Date, Clicks, Impressions), or GA4 (date, url, organicSessions)')
            );
        }

        return [
            'imported' => $imported,
            'mode' => $mode,
            'headers' => $table['headers'],
            'matchedRankings' => $matchedRankings,
        ];
    }

    /**
     * Imports backlinks from Ahrefs, Semrush, Moz, Google Search Console Links, or custom CSV/TSV exports.
     *
     * @return array{imported: int, skippedDuplicates: int, headers: list<string>}
     */
    public function importBacklinks(string $projectId, string $csv): array
    {
        $project = $this->requireProject($projectId);
        $table = $this->csvTable($csv);
        $imported = 0;
        $skippedDuplicates = 0;
        $defaultTarget = 'https://' . (string) $project['domain'] . '/';

        $existing = [];
        foreach ($this->fetchAllScoped(
            'SELECT source_url, target_url FROM backlinks WHERE workspace_id = :workspace_id AND project_id = :project_id',
            ['project_id' => $projectId]
        ) as $row) {
            $existing[strtolower((string) $row['source_url']) . '|' . strtolower((string) $row['target_url'])] = true;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO backlinks (
                id, workspace_id, project_id, source_url, target_url, anchor_text, domain_authority, is_dofollow, discovered_at
             ) VALUES (
                :id, :workspace_id, :project_id, :source_url, :target_url, :anchor_text, :domain_authority, :is_dofollow, :discovered_at
             )'
        );
        foreach ($table['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $sourceRaw = $this->csvValue($row, [
                'sourceurl', 'source', 'referringpageurl', 'referringpage', 'sourcepage',
                'linkingpageurl', 'linkingpage', 'fromurl', 'from', 'referringdomain',
                'linkingsite', 'site', 'domain', 'url', 'page',
            ]);
            if ($sourceRaw === null) {
                continue;
            }
            $source = $this->normalizeBacklinkUrl($sourceRaw);
            if ($source === '') {
                continue;
            }
            $targetRaw = $this->csvValue($row, ['targeturl', 'target', 'targetpage', 'targetpages', 'destination', 'tourl', 'to', 'linkedpage']);
            $target = $targetRaw !== null && !is_numeric($targetRaw) ? $this->normalizeBacklinkUrl($targetRaw) : $defaultTarget;
            if ($target === '') {
                $target = $defaultTarget;
            }

            $dedupKey = strtolower($source) . '|' . strtolower($target);
            if (isset($existing[$dedupKey])) {
                $skippedDuplicates++;
                continue;
            }
            $existing[$dedupKey] = true;

            $authorityRaw = $this->csvValue($row, ['domainauthority', 'da', 'domainrating', 'dr', 'authorityscore', 'as', 'domainascore', 'pageascore', 'ascore', 'rating']);
            $authority = $authorityRaw !== null ? $this->csvNumber($authorityRaw) : null;
            if ($authority !== null) {
                $authority = max(0, min(100, (int) round($authority)));
            }

            $isDofollow = 1;
            $nofollowCol = $this->csvValue($row, ['nofollow']);
            $dofollowCol = $this->csvValue($row, ['isdofollow', 'dofollow', 'follow']);
            $typeCol = $this->csvValue($row, ['rel', 'linktype', 'type', 'linkattribute', 'attributes']);
            if ($nofollowCol !== null) {
                $isDofollow = in_array(strtolower($nofollowCol), ['1', 'true', 'yes', 'nofollow'], true) ? 0 : 1;
            } elseif ($dofollowCol !== null) {
                $isDofollow = in_array(strtolower($dofollowCol), ['0', 'false', 'no', 'nofollow'], true) ? 0 : 1;
            } elseif ($typeCol !== null) {
                $tLower = strtolower($typeCol);
                if (str_contains($tLower, 'nofollow') || str_contains($tLower, 'ugc') || str_contains($tLower, 'sponsored')) {
                    $isDofollow = 0;
                }
            }

            $anchor = $this->csvValue($row, ['anchortext', 'anchor', 'linktext', 'text']) ?? '';
            $dateRaw = $this->csvValue($row, ['discoveredat', 'firstseen', 'lastseen', 'date', 'found', 'founddate']);

            $stmt->execute([
                'id' => Uuid::v4(),
                'workspace_id' => $this->workspaceId(),
                'project_id' => $projectId,
                'source_url' => substr($source, 0, 2048),
                'target_url' => substr($target, 0, 2048),
                'anchor_text' => substr($anchor, 0, 500),
                'domain_authority' => $authority,
                'is_dofollow' => $isDofollow,
                'discovered_at' => $this->parseDate($dateRaw),
            ]);
            $imported++;
        }

        if ($imported === 0 && $skippedDuplicates === 0) {
            throw new HttpException(
                422,
                'csv_no_matching_rows',
                $this->csvNoMatchMessage($table['headers'], 'Ahrefs (Referring page URL, Target URL, Anchor, Domain Rating), Semrush (Source url, Target url, Anchor, Authority Score), GSC Links (Site), or custom (sourceUrl, targetUrl, domainAuthority, anchorText, dofollow)')
            );
        }

        return [
            'imported' => $imported,
            'skippedDuplicates' => $skippedDuplicates,
            'headers' => $table['headers'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createCompetitor(string $projectId, string $name, string $domain, string $priority = 'medium'): array
    {
        $this->requireProject($projectId);
        $cleanDomain = strtolower(trim(preg_replace('#^https?://#', '', $domain) ?? $domain));
        $cleanDomain = explode('/', $cleanDomain)[0];
        if ($cleanDomain === '' || trim($name) === '') {
            throw new HttpException(422, 'validation_error', 'Competitor name and domain are required.');
        }
        $normalizedPriority = $this->enum($priority, ['high', 'medium', 'low'], 'medium');
        $existing = $this->fetchOneScoped(
            'SELECT id FROM competitors WHERE workspace_id = :workspace_id AND project_id = :project_id AND domain = :domain LIMIT 1',
            ['project_id' => $projectId, 'domain' => $cleanDomain]
        );
        if ($existing !== null) {
            $this->executeScoped(
                'UPDATE competitors SET name = :name, priority = :priority WHERE id = :id AND workspace_id = :workspace_id',
                ['id' => (string) $existing['id'], 'name' => substr(trim($name), 0, 150), 'priority' => $normalizedPriority]
            );
            return ['competitor' => ['id' => (string) $existing['id'], 'name' => trim($name), 'domain' => $cleanDomain, 'priority' => $normalizedPriority]];
        }
        $id = Uuid::v4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO competitors (id, workspace_id, project_id, name, domain, priority, created_at)
             VALUES (:id, :workspace_id, :project_id, :name, :domain, :priority, :created_at)'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'project_id' => $projectId,
            'name' => substr(trim($name), 0, 150),
            'domain' => substr($cleanDomain, 0, 255),
            'priority' => $normalizedPriority,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return ['competitor' => ['id' => $id, 'name' => trim($name), 'domain' => $cleanDomain, 'priority' => $normalizedPriority]];
    }

    /**
     * @return array<string, mixed>
     */
    public function updateCompetitor(string $competitorId, array $input): array
    {
        $row = $this->fetchOneScoped(
            'SELECT id, name, domain, priority FROM competitors WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $competitorId]
        );
        if ($row === null) {
            throw new HttpException(404, 'competitor_not_found', 'Competitor not found.');
        }
        $priority = $this->enum((string) ($input['priority'] ?? $row['priority']), ['high', 'medium', 'low'], (string) $row['priority']);
        $name = trim((string) ($input['name'] ?? $row['name']));
        $this->executeScoped(
            'UPDATE competitors SET name = :name, priority = :priority WHERE id = :id AND workspace_id = :workspace_id',
            ['id' => $competitorId, 'name' => substr($name !== '' ? $name : (string) $row['name'], 0, 150), 'priority' => $priority]
        );
        return ['competitor' => ['id' => $competitorId, 'name' => $name, 'domain' => (string) $row['domain'], 'priority' => $priority]];
    }

    public function deleteCompetitor(string $competitorId): void
    {
        $row = $this->fetchOneScoped(
            'SELECT id FROM competitors WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $competitorId]
        );
        if ($row === null) {
            throw new HttpException(404, 'competitor_not_found', 'Competitor not found.');
        }
        $this->executeScoped(
            'DELETE FROM competitor_keywords WHERE workspace_id = :workspace_id AND competitor_id = :competitor_id',
            ['competitor_id' => $competitorId]
        );
        $this->executeScoped(
            'DELETE FROM competitors WHERE workspace_id = :workspace_id AND id = :id',
            ['id' => $competitorId]
        );
    }

    /**
     * @return array{imported: int}
     */
    public function importCompetitorKeywords(string $competitorId, string $csv): array
    {
        $competitor = $this->fetchOneScoped(
            'SELECT id FROM competitors WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $competitorId]
        );
        if ($competitor === null) {
            throw new HttpException(404, 'competitor_not_found', 'Competitor not found.');
        }
        $table = $this->csvTable($csv);
        $imported = 0;
        $stmt = $this->pdo->prepare(
            'INSERT INTO competitor_keywords (id, workspace_id, competitor_id, keyword, rank_position, recorded_at)
             VALUES (:id, :workspace_id, :competitor_id, :keyword, :rank_position, :recorded_at)'
        );
        foreach ($table['rows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $keyword = $this->csvValue($row, ['keyword', 'topqueries', 'query', 'searchquery', 'term'])
                ?? ($table['headerless'] ? trim((string) ($row[0] ?? '')) : '');
            if ($keyword === '') {
                continue;
            }
            $positionRaw = $this->csvValue($row, ['position', 'rank', 'averageposition', 'avgposition', 'currentposition'])
                ?? ($table['headerless'] ? ($row[1] ?? null) : null);
            $position = $positionRaw !== null ? $this->csvNumber($positionRaw) : null;
            $stmt->execute([
                'id' => Uuid::v4(),
                'workspace_id' => $this->workspaceId(),
                'competitor_id' => $competitorId,
                'keyword' => substr($keyword, 0, 180),
                'rank_position' => $position !== null ? (int) round($position) : null,
                'recorded_at' => $this->parseDate($this->csvValue($row, ['date', 'recordedat'])),
            ]);
            $imported++;
        }
        if ($imported === 0) {
            throw new HttpException(422, 'csv_no_matching_rows', $this->csvNoMatchMessage($table['headers'], 'keyword, position, date'));
        }

        return ['imported' => $imported];
    }

    /**
     * @return array{tasks: list<array<string, mixed>>}
     */
    public function listTasks(bool $mineOnly): array
    {
        $sql = 'SELECT * FROM tasks WHERE workspace_id = :workspace_id';
        $params = [];
        if ($mineOnly) {
            $sql .= ' AND assigned_to = :assigned_to';
            $params['assigned_to'] = $this->userId();
        }
        $sql .= ' ORDER BY CASE WHEN deadline IS NULL THEN 1 ELSE 0 END, deadline ASC, created_at DESC';
        $rows = $this->fetchAllScoped($sql, $params);

        return ['tasks' => array_map(fn (array $row): array => $this->formatTask($row, false), $rows)];
    }

    /**
     * @return array{task: array<string, mixed>}
     */
    public function showTask(string $taskId): array
    {
        return ['task' => $this->formatTask($this->requireTask($taskId), true)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{task: array<string, mixed>}
     */
    public function createTask(array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw new HttpException(422, 'validation_error', 'Task title is required.');
        }
        $projectId = $this->nullableId($input['websiteId'] ?? $input['projectId'] ?? null);
        if ($projectId !== null) {
            $this->requireProject($projectId);
        }
        $assignee = $this->nullableId($input['assignedTo'] ?? null);
        if ($assignee !== null) {
            $this->requireMember($assignee);
        }
        $hasOwnerCol = $this->hasColumn('tasks', 'owner_id');
        $owner = array_key_exists('ownerId', $input) ? $this->nullableId($input['ownerId']) : $this->userId();
        if ($owner !== null) {
            $this->requireMember($owner);
        }
        $id = Uuid::v4();
        $now = gmdate('Y-m-d H:i:s');
        if ($hasOwnerCol) {
            $stmt = $this->pdo->prepare(
                'INSERT INTO tasks (
                    id, workspace_id, project_id, title, description, status, priority, category,
                    owner_id, assigned_to, deadline, created_by, created_at, updated_at
                 ) VALUES (
                    :id, :workspace_id, :project_id, :title, :description, :status, :priority, :category,
                    :owner_id, :assigned_to, :deadline, :created_by, :created_at, :updated_at
                 )'
            );
            $stmt->execute([
                'id' => $id,
                'workspace_id' => $this->workspaceId(),
                'project_id' => $projectId,
                'title' => substr($title, 0, 180),
                'description' => trim((string) ($input['description'] ?? '')) ?: null,
                'status' => $this->enum((string) ($input['status'] ?? 'todo'), ['todo', 'in_progress', 'blocked', 'done', 'cancelled'], 'todo'),
                'priority' => $this->enum((string) ($input['priority'] ?? 'medium'), ['low', 'medium', 'high', 'urgent'], 'medium'),
                'category' => substr(trim((string) ($input['category'] ?? 'technical_seo')) ?: 'technical_seo', 0, 32),
                'owner_id' => $owner,
                'assigned_to' => $assignee,
                'deadline' => $this->nullableDate($input['deadline'] ?? null),
                'created_by' => $this->userId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'INSERT INTO tasks (
                    id, workspace_id, project_id, title, description, status, priority, category,
                    assigned_to, deadline, created_by, created_at, updated_at
                 ) VALUES (
                    :id, :workspace_id, :project_id, :title, :description, :status, :priority, :category,
                    :assigned_to, :deadline, :created_by, :created_at, :updated_at
                 )'
            );
            $stmt->execute([
                'id' => $id,
                'workspace_id' => $this->workspaceId(),
                'project_id' => $projectId,
                'title' => substr($title, 0, 180),
                'description' => trim((string) ($input['description'] ?? '')) ?: null,
                'status' => $this->enum((string) ($input['status'] ?? 'todo'), ['todo', 'in_progress', 'blocked', 'done', 'cancelled'], 'todo'),
                'priority' => $this->enum((string) ($input['priority'] ?? 'medium'), ['low', 'medium', 'high', 'urgent'], 'medium'),
                'category' => substr(trim((string) ($input['category'] ?? 'technical_seo')) ?: 'technical_seo', 0, 32),
                'assigned_to' => $assignee,
                'deadline' => $this->nullableDate($input['deadline'] ?? null),
                'created_by' => $owner ?? $this->userId(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        if ($assignee !== null && $assignee !== $this->userId()) {
            $this->notify($assignee, 'You were assigned "' . substr($title, 0, 120) . '".');
        }
        if ($owner !== null && $owner !== $this->userId() && $owner !== $assignee) {
            $this->notify($owner, 'You were set as owner of "' . substr($title, 0, 120) . '".');
        }
        $this->syncOverdueAlerts();

        return ['task' => $this->formatTask($this->requireTask($id), true)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{task: array<string, mixed>}
     */
    public function updateTask(string $taskId, array $input): array
    {
        $row = $this->requireTask($taskId);
        $isLeadOrAdmin = in_array($this->context->role, ['admin', 'seo_lead'], true);
        if (!$isLeadOrAdmin) {
            if ((string) ($row['assigned_to'] ?? '') !== $this->userId()) {
                throw new HttpException(403, 'forbidden', 'You can only update status on tasks assigned to you.');
            }
            $nonStatusKeys = array_diff(array_keys($input), ['status']);
            if ($nonStatusKeys !== []) {
                throw new HttpException(403, 'forbidden', 'Only an admin or SEO lead can edit task details.');
            }
        }

        $title = (string) $row['title'];
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if ($title === '') {
                throw new HttpException(422, 'validation_error', 'Task title cannot be empty.');
            }
            $title = substr($title, 0, 180);
        }

        $projectId = $row['project_id'];
        if (array_key_exists('projectId', $input) || array_key_exists('websiteId', $input)) {
            $candidateProject = $this->nullableId($input['websiteId'] ?? $input['projectId'] ?? null);
            if ($candidateProject !== null) {
                $this->requireProject($candidateProject);
            }
            $projectId = $candidateProject;
        }

        $assignee = array_key_exists('assignedTo', $input) ? $this->nullableId($input['assignedTo']) : $row['assigned_to'];
        if ($assignee !== null) {
            $this->requireMember($assignee);
        }
        $hasOwnerCol = $this->hasColumn('tasks', 'owner_id');
        $currentOwner = $hasOwnerCol ? ($row['owner_id'] ?? $row['created_by'] ?? null) : ($row['created_by'] ?? null);
        $owner = array_key_exists('ownerId', $input) ? $this->nullableId($input['ownerId']) : $currentOwner;
        if ($owner !== null) {
            $this->requireMember($owner);
        }
        $deadline = array_key_exists('deadline', $input) ? $this->nullableDate($input['deadline']) : $row['deadline'];
        $description = array_key_exists('description', $input) ? trim((string) $input['description']) : $row['description'];
        $status = $this->enum((string) ($input['status'] ?? $row['status']), ['todo', 'in_progress', 'blocked', 'done', 'cancelled'], (string) $row['status']);

        if ($hasOwnerCol) {
            $stmt = $this->pdo->prepare(
                'UPDATE tasks
                 SET project_id = :project_id, title = :title, description = :description, status = :status,
                     priority = :priority, category = :category, owner_id = :owner_id, assigned_to = :assigned_to,
                     deadline = :deadline, updated_at = :updated_at
                 WHERE id = :id AND workspace_id = :workspace_id'
            );
            $stmt->execute([
                'project_id' => $projectId,
                'title' => $title,
                'description' => $description,
                'status' => $status,
                'priority' => $this->enum((string) ($input['priority'] ?? $row['priority']), ['low', 'medium', 'high', 'urgent'], (string) $row['priority']),
                'category' => substr((string) ($input['category'] ?? $row['category']), 0, 32),
                'owner_id' => $owner,
                'assigned_to' => $assignee,
                'deadline' => $deadline,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'id' => $taskId,
                'workspace_id' => $this->workspaceId(),
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE tasks
                 SET project_id = :project_id, title = :title, description = :description, status = :status,
                     priority = :priority, category = :category, assigned_to = :assigned_to,
                     deadline = :deadline, updated_at = :updated_at
                 WHERE id = :id AND workspace_id = :workspace_id'
            );
            $stmt->execute([
                'project_id' => $projectId,
                'title' => $title,
                'description' => $description,
                'status' => $status,
                'priority' => $this->enum((string) ($input['priority'] ?? $row['priority']), ['low', 'medium', 'high', 'urgent'], (string) $row['priority']),
                'category' => substr((string) ($input['category'] ?? $row['category']), 0, 32),
                'assigned_to' => $assignee,
                'deadline' => $deadline,
                'updated_at' => gmdate('Y-m-d H:i:s'),
                'id' => $taskId,
                'workspace_id' => $this->workspaceId(),
            ]);
        }
        if ($assignee !== null && $assignee !== $row['assigned_to'] && $assignee !== $this->userId()) {
            $this->notify($assignee, 'You were assigned "' . $title . '".');
        }
        if ($owner !== null && $owner !== $currentOwner && $owner !== $this->userId() && $owner !== $assignee) {
            $this->notify($owner, 'You were set as owner of "' . $title . '".');
        }
        if ($deadline !== null && strtotime($deadline) !== false && strtotime($deadline) < time() && !in_array($status, ['done', 'cancelled'], true)) {
            $this->syncOverdueAlerts();
        }

        return ['task' => $this->formatTask($this->requireTask($taskId), true)];
    }

    public function deleteTask(string $taskId): void
    {
        $this->requireTask($taskId);
        $this->executeScoped('DELETE FROM tasks WHERE id = :id AND workspace_id = :workspace_id', ['id' => $taskId]);
    }

    /**
     * @return array{task: array<string, mixed>}
     */
    public function addComment(string $taskId, string $comment): array
    {
        $this->requireTask($taskId);
        $clean = trim($comment);
        if ($clean === '') {
            throw new HttpException(422, 'validation_error', 'Comment cannot be empty.');
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO task_comments (id, workspace_id, task_id, author_id, comment, created_at)
             VALUES (:id, :workspace_id, :task_id, :author_id, :comment, :created_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'workspace_id' => $this->workspaceId(),
            'task_id' => $taskId,
            'author_id' => $this->userId(),
            'comment' => $clean,
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return ['task' => $this->formatTask($this->requireTask($taskId), true)];
    }

    /**
     * @return array{task: array<string, mixed>}
     */
    public function addAttachment(string $taskId, string $fileUrl): array
    {
        $this->requireTask($taskId);
        $url = trim($fileUrl);
        if (!preg_match('#^https?://#i', $url)) {
            throw new HttpException(422, 'validation_error', 'Attachment URL must start with http:// or https://.');
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO task_attachments (id, workspace_id, task_id, file_url, created_at)
             VALUES (:id, :workspace_id, :task_id, :file_url, :created_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'workspace_id' => $this->workspaceId(),
            'task_id' => $taskId,
            'file_url' => substr($url, 0, 2048),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return ['task' => $this->formatTask($this->requireTask($taskId), true)];
    }

    /**
     * @return array{workload: list<array<string, mixed>>, unassigned: int}
     */
    public function workload(): array
    {
        $members = $this->fetchAllScoped(
            'SELECT u.id, u.full_name, u.email, m.role
             FROM workspace_members m
             INNER JOIN users u ON u.id = m.user_id
             WHERE m.workspace_id = :workspace_id
             ORDER BY u.full_name ASC',
            []
        );
        $tasks = $this->fetchAllScoped('SELECT assigned_to, status, deadline FROM tasks WHERE workspace_id = :workspace_id', []);
        $now = gmdate('Y-m-d H:i:s');
        $workload = [];
        $unassigned = 0;
        foreach ($members as $member) {
            $bucket = ['total' => 0, 'inProgress' => 0, 'blocked' => 0, 'overdue' => 0];
            foreach ($tasks as $task) {
                if ((string) ($task['assigned_to'] ?? '') !== (string) $member['id']) {
                    continue;
                }
                if (in_array((string) $task['status'], ['done', 'cancelled'], true)) {
                    continue;
                }
                $bucket['total']++;
                if ($task['status'] === 'in_progress') {
                    $bucket['inProgress']++;
                }
                if ($task['status'] === 'blocked') {
                    $bucket['blocked']++;
                }
                if ($task['deadline'] !== null && (string) $task['deadline'] < $now) {
                    $bucket['overdue']++;
                }
            }
            $workload[] = [
                'user' => [
                    'id' => (string) $member['id'],
                    'fullName' => (string) $member['full_name'],
                    'email' => (string) $member['email'],
                    'role' => (string) $member['role'],
                ],
            ] + $bucket;
        }
        foreach ($tasks as $task) {
            if (($task['assigned_to'] ?? null) === null && !in_array((string) $task['status'], ['done', 'cancelled'], true)) {
                $unassigned++;
            }
        }

        return ['workload' => $workload, 'unassigned' => $unassigned];
    }

    /**
     * @return array{notifications: list<array<string, mixed>>}
     */
    public function notifications(): array
    {
        $rows = $this->fetchAllScoped(
            'SELECT id, message, is_read, created_at FROM notifications
             WHERE workspace_id = :workspace_id AND user_id = :user_id
             ORDER BY created_at DESC LIMIT 50',
            ['user_id' => $this->userId()]
        );

        return ['notifications' => array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'message' => (string) $row['message'],
            'isRead' => (int) $row['is_read'] === 1,
            'createdAt' => (string) $row['created_at'],
        ], $rows)];
    }

    public function readNotification(string $id): void
    {
        $this->executeScoped(
            'UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :user_id AND workspace_id = :workspace_id',
            ['id' => $id, 'user_id' => $this->userId()]
        );
    }

    /**
     * @return array{alerts: list<array<string, mixed>>}
     */
    public function alerts(string $status = 'open'): array
    {
        $this->syncOverdueAlerts();
        $rows = $this->fetchAllScoped(
            'SELECT id, title, severity, status, created_at FROM alerts
             WHERE workspace_id = :workspace_id AND status = :status
             ORDER BY created_at DESC LIMIT 100',
            ['status' => $status === '' ? 'open' : $status]
        );

        return ['alerts' => array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'severity' => (string) $row['severity'],
            'status' => (string) $row['status'],
            'createdAt' => (string) $row['created_at'],
        ], $rows)];
    }

    public function resolveAlert(string $id): void
    {
        $affected = $this->executeScoped(
            "UPDATE alerts SET status = 'resolved', resolved_at = :now
             WHERE id = :id AND workspace_id = :workspace_id",
            ['id' => $id, 'now' => gmdate('Y-m-d H:i:s')]
        );
        if ($affected === 0) {
            throw new HttpException(404, 'alert_not_found', 'Alert not found.');
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{report: array<string, mixed>}
     */
    public function createReport(array $input): array
    {
        $start = $this->dateOnly($input['periodStart'] ?? null);
        $end = $this->dateOnly($input['periodEnd'] ?? null);
        if ($start > $end) {
            throw new HttpException(422, 'validation_error', 'Period start must be on or before period end.');
        }

        $requestedProjectId = $this->nullableId($input['websiteId'] ?? $input['projectId'] ?? null);
        $requestedClientId = $this->nullableId($input['clientId'] ?? null);
        $project = null;
        if ($requestedProjectId !== null) {
            $project = $this->requireProject($requestedProjectId);
        } elseif ($requestedClientId !== null && $this->hasColumn('projects', 'client_id')) {
            $project = $this->fetchOneScoped(
                'SELECT * FROM projects WHERE workspace_id = :workspace_id AND client_id = :client_id ORDER BY created_at DESC LIMIT 1',
                ['client_id' => $requestedClientId]
            );
        }
        if ($project === null && ($requestedClientId === null || $requestedClientId === $this->workspaceId())) {
            $project = $this->fetchOneScoped(
                'SELECT * FROM projects WHERE workspace_id = :workspace_id ORDER BY created_at DESC LIMIT 1',
                []
            );
        }

        $projectId = $project !== null ? (string) $project['id'] : null;
        $dashboard = $projectId !== null ? $this->seoDashboard($projectId) : null;

        if ($projectId !== null) {
            $taskCounts = $this->fetchOneScoped(
                "SELECT
                    SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN status NOT IN ('done', 'cancelled') THEN 1 ELSE 0 END) AS open_count
                 FROM tasks WHERE workspace_id = :workspace_id AND project_id = :project_id",
                ['project_id' => $projectId]
            );
            $doneTitles = $this->fetchAllScoped(
                "SELECT title FROM tasks WHERE workspace_id = :workspace_id AND project_id = :project_id AND status = 'done' ORDER BY updated_at DESC LIMIT 8",
                ['project_id' => $projectId]
            );
        } else {
            $taskCounts = $this->fetchOneScoped(
                "SELECT
                    SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN status NOT IN ('done', 'cancelled') THEN 1 ELSE 0 END) AS open_count
                 FROM tasks WHERE workspace_id = :workspace_id",
                []
            );
            $doneTitles = $this->fetchAllScoped(
                "SELECT title FROM tasks WHERE workspace_id = :workspace_id AND status = 'done' ORDER BY updated_at DESC LIMIT 8",
                []
            );
        }

        $resolvedIssues = 0;
        if ($projectId !== null && $this->hasColumn('audit_runs', 'issues_resolved')) {
            try {
                $auditRow = $this->fetchOneScoped(
                    'SELECT issues_resolved FROM audit_runs WHERE workspace_id = :workspace_id AND project_id = :project_id ORDER BY created_at DESC LIMIT 1',
                    ['project_id' => $projectId]
                );
                $resolvedIssues = (int) ($auditRow['issues_resolved'] ?? 0);
            } catch (\Throwable) {
                $resolvedIssues = 0;
            }
        }

        $domain = (string) ($project['domain'] ?? 'the workspace');
        $score = $dashboard['kpis']['seoScore'] ?? ($project['seo_score'] ?? null);
        $summary = $score === null
            ? "{$domain} has not been audited yet."
            : "{$domain} has an SEO health score of {$score}.";
        $data = [
            'performance' => [
                'organicTraffic' => $dashboard['kpis']['organicTraffic'] ?? null,
                'clicks' => $dashboard['kpis']['clicks'] ?? null,
                'impressions' => $dashboard['kpis']['impressions'] ?? null,
                'ctr' => $dashboard['kpis']['ctr'] ?? null,
                'averagePosition' => $dashboard['kpis']['averagePosition'] ?? null,
                'trend' => $dashboard['trends']['traffic'] ?? [],
            ],
            'keywords' => [
                'tracked' => $dashboard['trackedKeywordsCount'] ?? 0,
                'measured' => $dashboard['kpis']['rankingMovement']['measured'] ?? 0,
                'improved' => $dashboard['kpis']['rankingMovement']['improved'] ?? 0,
            ],
            'technicalHealth' => [
                'averageScore' => $score !== null ? (int) $score : null,
                'openIssues' => $dashboard['kpis']['auditHealth']['criticalIssues'] ?? 0,
                'resolvedIssues' => $resolvedIssues,
            ],
            'tasks' => [
                'completed' => (int) ($taskCounts['completed'] ?? 0),
                'open' => (int) ($taskCounts['open_count'] ?? 0),
                'completedTitles' => array_map(static fn (array $row): string => (string) $row['title'], $doneTitles),
            ],
            'backlinks' => ['newLinks' => $dashboard['kpis']['backlinks'] ?? 0],
            'recommendations' => $score === null
                ? ['Run a technical audit and import Search Console metrics before the next client review.']
                : ['Keep publishing against the tracked keyword set and resolve open technical issues before the next report.'],
        ];
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = 'SEO report ' . $start . ' to ' . $end;
        }
        $id = Uuid::v4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO client_reports (
                id, workspace_id, project_id, title, status, period_start, period_end, summary, report_data_json, created_by, created_at
             ) VALUES (
                :id, :workspace_id, :project_id, :title, :status, :period_start, :period_end, :summary, :report_data_json, :created_by, :created_at
             )'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'project_id' => $projectId,
            'title' => substr($title, 0, 180),
            'status' => 'draft',
            'period_start' => $start,
            'period_end' => $end,
            'summary' => $summary,
            'report_data_json' => json_encode($data, JSON_UNESCAPED_SLASHES) ?: '{}',
            'created_by' => $this->userId(),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);

        return ['report' => $this->formatReport($this->requireReport($id))];
    }

    /**
     * @return array{reports: list<array<string, mixed>>}
     */
    public function listReports(?string $clientId = null): array
    {
        if ($clientId !== null && $clientId !== '' && $this->hasColumn('projects', 'client_id')) {
            $rows = $this->fetchAllScoped(
                'SELECT r.* FROM client_reports r
                 INNER JOIN projects p ON p.id = r.project_id AND p.workspace_id = r.workspace_id
                 WHERE r.workspace_id = :workspace_id AND p.client_id = :client_id
                 ORDER BY r.created_at DESC',
                ['client_id' => $clientId]
            );
        } else {
            $rows = $this->fetchAllScoped(
                'SELECT * FROM client_reports WHERE workspace_id = :workspace_id ORDER BY created_at DESC',
                []
            );
        }

        return ['reports' => array_map(fn (array $row): array => $this->formatReport($row), $rows)];
    }

    /**
     * @return array{report: array<string, mixed>}
     */
    public function showReport(string $id): array
    {
        return ['report' => $this->formatReport($this->requireReport($id))];
    }

    /**
     * @return array{report: array<string, mixed>}
     */
    public function approveReport(string $id): array
    {
        $this->requireReport($id);
        $this->executeScoped(
            "UPDATE client_reports SET status = 'approved', approved_at = :now WHERE id = :id AND workspace_id = :workspace_id",
            ['id' => $id, 'now' => gmdate('Y-m-d H:i:s')]
        );

        return ['report' => $this->formatReport($this->requireReport($id))];
    }

    /**
     * @return array{report: array<string, mixed>}
     */
    public function generateReportPdf(string $id): array
    {
        $row = $this->requireReport($id);
        $pdf = $this->renderPdf($row);
        $stmt = $this->pdo->prepare(
            'UPDATE client_reports SET pdf_blob = :pdf WHERE id = :id AND workspace_id = :workspace_id'
        );
        $stmt->bindValue('pdf', $pdf, PDO::PARAM_LOB);
        $stmt->bindValue('id', $id);
        $stmt->bindValue('workspace_id', $this->workspaceId());
        $stmt->execute();

        return ['report' => $this->formatReport($this->requireReport($id), true)];
    }

    public function reportPdf(string $id): string
    {
        $row = $this->requireReport($id);
        $blob = $row['pdf_blob'] ?? null;
        if (is_resource($blob)) {
            $blob = stream_get_contents($blob);
        }
        if (!is_string($blob) || !str_starts_with($blob, '%PDF')) {
            throw new HttpException(404, 'pdf_missing', 'Generate the PDF before downloading it.');
        }

        return $blob;
    }

    /**
     * @return array{workflows: list<array{type: string, label: string}>}
     */
    public function aiWorkflows(): array
    {
        return ['workflows' => [
            ['type' => 'keyword_expansion', 'label' => 'Keyword expansion'],
            ['type' => 'backlink_prospects', 'label' => 'Backlink prospects'],
            ['type' => 'ranking_explanation', 'label' => 'Ranking explanation'],
            ['type' => 'content_brief', 'label' => 'Content brief'],
            ['type' => 'audit_summary', 'label' => 'Audit summary'],
            ['type' => 'report_summary', 'label' => 'Report summary'],
        ]];
    }

    /**
     * @return array{requests: list<array<string, mixed>>}
     */
    public function aiHistory(?string $clientId = null, ?string $projectId = null): array
    {
        if ($projectId !== null && $projectId !== '') {
            $rows = $this->fetchAllScoped(
                'SELECT * FROM ai_research_drafts
                 WHERE workspace_id = :workspace_id AND project_id = :project_id
                 ORDER BY created_at DESC LIMIT 50',
                ['project_id' => $projectId]
            );
        } elseif ($clientId !== null && $clientId !== '' && $this->hasColumn('projects', 'client_id')) {
            $rows = $this->fetchAllScoped(
                'SELECT d.* FROM ai_research_drafts d
                 INNER JOIN projects p ON p.id = d.project_id AND p.workspace_id = d.workspace_id
                 WHERE d.workspace_id = :workspace_id AND p.client_id = :client_id
                 ORDER BY d.created_at DESC LIMIT 50',
                ['client_id' => $clientId]
            );
        } else {
            $rows = $this->fetchAllScoped(
                'SELECT * FROM ai_research_drafts WHERE workspace_id = :workspace_id ORDER BY created_at DESC LIMIT 50',
                []
            );
        }

        return ['requests' => array_map(fn (array $row): array => $this->formatDraft($row), $rows)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{request: array<string, mixed>}
     */
    public function generateDraft(array $input): array
    {
        $type = $this->enum(
            (string) ($input['type'] ?? 'keyword_expansion'),
            ['keyword_expansion', 'backlink_prospects', 'ranking_explanation', 'content_brief', 'audit_summary', 'report_summary'],
            'keyword_expansion'
        );
        $instructions = trim((string) ($input['instructions'] ?? ''));
        $projectId = $this->nullableId($input['websiteId'] ?? null);
        $domain = 'the active workspace';
        if ($projectId !== null) {
            $project = $this->requireProject($projectId);
            $domain = (string) $project['domain'];
        }
        $started = microtime(true);
        $labels = array_column($this->aiWorkflows()['workflows'], 'label', 'type');
        $publicUrl = str_starts_with($domain, 'http') ? $domain : 'https://' . $domain;
        $meta = 'Professional search guidance for ' . $domain . ', covering the pages, keywords, and technical checks already stored for this website.';
        $evidenceSection = $projectId !== null ? $this->buildAiEvidenceSection($projectId, $type, $domain) : '';
        $body = "# " . ($labels[$type] ?? $type) . "\n\n"
            . "Target URL: {$publicUrl}\n"
            . "Page label: {$domain}\n"
            . "Meta description: {$meta}\n"
            . "JSON-LD description: {$meta}\n\n"
            . "This draft is grounded in workspace evidence for {$publicUrl}. It is internal until a lead reviews it.\n\n"
            . ($instructions !== '' ? "### Instructions\n{$instructions}\n\n" : '')
            . $evidenceSection;
        $id = Uuid::v4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO ai_research_drafts (
                id, workspace_id, project_id, request_type, instructions, output_text, status, review_status,
                provider, model, duration_ms, created_at
             ) VALUES (
                :id, :workspace_id, :project_id, :request_type, :instructions, :output_text, :status, :review_status,
                :provider, :model, :duration_ms, :created_at
             )'
        );
        $stmt->execute([
            'id' => $id,
            'workspace_id' => $this->workspaceId(),
            'project_id' => $projectId,
            'request_type' => $type,
            'instructions' => $instructions,
            'output_text' => $body,
            'status' => 'completed',
            'review_status' => 'pending',
            'provider' => 'workspace-evidence',
            'model' => 'workspace-evidence',
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $row = $this->fetchOneScoped('SELECT * FROM ai_research_drafts WHERE id = :id AND workspace_id = :workspace_id', ['id' => $id]);

        return ['request' => $this->formatDraft($row ?? [])];
    }

    /**
     * @return array{request: array<string, mixed>}
     */
    public function reviewDraft(string $id, string $reviewStatus): array
    {
        if (!in_array($this->context->role, ['admin', 'seo_lead'], true)) {
            throw new HttpException(403, 'forbidden', 'Only an admin or SEO lead can review research drafts.');
        }
        $status = $this->enum($reviewStatus, ['approved', 'rejected', 'pending'], '');
        if ($status === '') {
            throw new HttpException(422, 'validation_error', 'Review status must be approved or rejected.');
        }
        $affected = $this->executeScoped(
            'UPDATE ai_research_drafts SET review_status = :review_status WHERE id = :id AND workspace_id = :workspace_id',
            ['review_status' => $status, 'id' => $id]
        );
        if ($affected === 0) {
            throw new HttpException(404, 'draft_not_found', 'Research draft not found.');
        }
        $row = $this->fetchOneScoped('SELECT * FROM ai_research_drafts WHERE id = :id AND workspace_id = :workspace_id', ['id' => $id]);

        return ['request' => $this->formatDraft($row ?? [])];
    }

    /**
     * @return array<string, mixed>
     */
    public function rotateShareToken(string $projectId): array
    {
        $project = $this->requireProject($projectId);
        $token = bin2hex(random_bytes(16));
        $expires = gmdate('Y-m-d H:i:s', time() + (30 * 86400));
        if ($this->hasColumn('projects', 'share_token_expires_at')) {
            $stmt = $this->pdo->prepare(
                'UPDATE projects SET share_token = :token, share_token_expires_at = :expires
                 WHERE id = :id AND workspace_id = :workspace_id'
            );
            $stmt->execute([
                'token' => $token,
                'expires' => $expires,
                'id' => $projectId,
                'workspace_id' => $this->workspaceId(),
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE projects SET share_token = :token WHERE id = :id AND workspace_id = :workspace_id'
            );
            $stmt->execute(['token' => $token, 'id' => $projectId, 'workspace_id' => $this->workspaceId()]);
            $expires = null;
        }

        return [
            'projectId' => $projectId,
            'domain' => (string) $project['domain'],
            'shareToken' => $token,
            'sharePath' => '/share/audit/' . $token,
            'expiresAt' => $expires,
        ];
    }

    public function revokeShareToken(string $projectId): void
    {
        $this->requireProject($projectId);
        $sql = 'UPDATE projects SET share_token = NULL';
        if ($this->hasColumn('projects', 'share_token_expires_at')) {
            $sql .= ', share_token_expires_at = NULL';
        }
        $sql .= ' WHERE id = :id AND workspace_id = :workspace_id';
        $this->executeScoped($sql, ['id' => $projectId]);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function connectGsc(string $projectId, array $input): array
    {
        $project = $this->requireProject($projectId);
        $property = trim((string) ($input['propertyUri'] ?? $input['gscPropertyUri'] ?? ''));
        if ($property === '') {
            throw new HttpException(422, 'validation_error', 'A Search Console property URI is required.');
        }
        $refresh = trim((string) ($input['refreshToken'] ?? ''));
        $serviceAccount = $input['serviceAccount'] ?? null;
        if (!is_array($serviceAccount) && isset($input['serviceAccountJson']) && is_string($input['serviceAccountJson']) && trim($input['serviceAccountJson']) !== '') {
            $parsedSa = json_decode(trim($input['serviceAccountJson']), true);
            if (!is_array($parsedSa) || empty($parsedSa['client_email']) || empty($parsedSa['private_key'])) {
                throw new HttpException(422, 'validation_error', 'Service Account JSON must include client_email and private_key.');
            }
            $serviceAccount = $parsedSa;
        }
        if (is_array($serviceAccount) && (empty($serviceAccount['client_email']) || empty($serviceAccount['private_key']))) {
            throw new HttpException(422, 'validation_error', 'Service Account JSON must include client_email and private_key.');
        }
        $encrypted = null;
        if ($refresh !== '' || is_array($serviceAccount)) {
            if ($this->crypto === null) {
                throw new HttpException(503, 'master_key_missing', 'Set app.master_key before storing Search Console credentials.');
            }
            $payload = ['propertyUri' => $property];
            if ($refresh !== '') {
                $payload['refreshToken'] = $refresh;
            }
            if (is_array($serviceAccount)) {
                $payload['serviceAccount'] = $serviceAccount;
            }
            $encrypted = $this->crypto->encrypt(json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}');
        }
        $stmt = $this->pdo->prepare(
            'UPDATE projects SET gsc_property_uri = :uri, gsc_oauth_tokens_enc = COALESCE(:enc, gsc_oauth_tokens_enc)
             WHERE id = :id AND workspace_id = :workspace_id'
        );
        $stmt->execute([
            'uri' => substr($property, 0, 255),
            'enc' => $encrypted,
            'id' => $projectId,
            'workspace_id' => $this->workspaceId(),
        ]);

        return [
            'projectId' => $projectId,
            'domain' => (string) $project['domain'],
            'gscPropertyUri' => $property,
            'credentialsStored' => $encrypted !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function disconnectGsc(string $projectId): array
    {
        $project = $this->requireProject($projectId);
        $stmt = $this->pdo->prepare(
            'UPDATE projects SET gsc_oauth_tokens_enc = NULL WHERE id = :id AND workspace_id = :workspace_id'
        );
        $stmt->execute([
            'id' => $projectId,
            'workspace_id' => $this->workspaceId(),
        ]);

        return [
            'projectId' => $projectId,
            'domain' => (string) $project['domain'],
            'gscPropertyUri' => $project['gsc_property_uri'] ?? null,
            'gscConnected' => false,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $project
     * @param list<array<string, mixed>>|null $preloadedPages
     * @return array<string, mixed>
     */
    private function formatKeyword(array $row, array $project, ?array $preloadedPages = null): array
    {
        $rankings = $this->fetchAllScoped(
            'SELECT rank_position, source, recorded_at FROM keyword_rankings
             WHERE workspace_id = :workspace_id AND keyword_id = :keyword_id
             ORDER BY recorded_at ASC',
            ['keyword_id' => $row['id']]
        );
        $preferred = array_values(array_filter($rankings, static fn (array $ranking): bool => ($ranking['source'] ?? '') !== 'sample'));
        $series = $preferred !== [] ? $preferred : $rankings;
        $latest = $series === [] ? null : $series[array_key_last($series)];
        $previous = count($series) > 1 ? $series[count($series) - 2] : null;
        $latestPos = $latest !== null && $latest['rank_position'] !== null ? (int) $latest['rank_position'] : null;
        $previousPos = $previous !== null && $previous['rank_position'] !== null ? (int) $previous['rank_position'] : null;
        $status = null;
        if ($latestPos !== null && $previousPos !== null) {
            $status = $latestPos < $previousPos ? 'improved' : ($latestPos > $previousPos ? 'declined' : 'unchanged');
        }

        return [
            'id' => (string) $row['id'],
            'keyword' => (string) $row['keyword'],
            'searchVolume' => $row['search_volume'] !== null ? (int) $row['search_volume'] : null,
            'difficulty' => $row['difficulty'] !== null ? (int) $row['difficulty'] : null,
            'cpc' => $row['cpc'] !== null ? (float) $row['cpc'] : null,
            'intent' => (string) $row['intent'],
            'device' => (string) $row['device'],
            'location' => trim((string) $row['location']) !== '' ? (string) $row['location'] : $this->defaultProjectLocation((string) $project['id']),
            'rankingSource' => $latest !== null ? (string) ($latest['source'] ?? '') : null,
            'language' => (string) $row['language_code'],
            'source' => (string) $row['source'],
            'pageMatch' => $this->pageMatch((string) $row['keyword'], (string) $project['id'], $preloadedPages),
            'movement' => [
                'latest' => $latestPos,
                'previous' => $previousPos,
                'status' => $status,
            ],
            'rankings' => array_map(static fn (array $ranking): array => [
                'rankPosition' => $ranking['rank_position'] !== null ? (int) $ranking['rank_position'] : null,
                'recordedAt' => (string) $ranking['recorded_at'],
                'source' => (string) $ranking['source'],
            ], $rankings),
        ];
    }

    /**
     * Preloads pages from the latest completed audit run once so keyword lists do not hit N+1 or stale runs.
     *
     * @return list<array<string, mixed>>|null
     */
    private function latestCrawledPages(string $projectId): ?array
    {
        try {
            $run = $this->fetchOneScoped(
                "SELECT id FROM audit_runs
                 WHERE workspace_id = :workspace_id AND project_id = :project_id AND status = 'completed'
                 ORDER BY created_at DESC LIMIT 1",
                ['project_id' => $projectId]
            );
            if ($run !== null) {
                return $this->fetchAllScoped(
                    'SELECT url, title, h1 FROM crawled_pages
                     WHERE workspace_id = :workspace_id AND audit_run_id = :audit_run_id
                     LIMIT 200',
                    ['audit_run_id' => (string) $run['id']]
                );
            }
            return $this->fetchAllScoped(
                'SELECT url, title, h1 FROM crawled_pages
                 WHERE workspace_id = :workspace_id AND project_id = :project_id
                 ORDER BY crawled_at DESC LIMIT 80',
                ['project_id' => $projectId]
            );
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param list<array<string, mixed>>|null $preloadedPages
     * @return array{status: string, url?: string}
     */
    private function pageMatch(string $keyword, string $projectId, ?array $preloadedPages = null): array
    {
        $pages = $preloadedPages ?? $this->latestCrawledPages($projectId);
        if ($pages === null || $pages === []) {
            return ['status' => 'no_crawl'];
        }
        $tokens = preg_split('/\s+/', strtolower($keyword)) ?: [];
        $best = ['status' => 'content_gap', 'score' => 0, 'url' => ''];
        foreach ($pages as $page) {
            $haystack = strtolower((string) $page['title'] . ' ' . (string) $page['h1'] . ' ' . (string) $page['url']);
            $score = 0;
            foreach ($tokens as $token) {
                if ($token !== '' && str_contains($haystack, $token)) {
                    $score++;
                }
            }
            if ($score > $best['score']) {
                $best = ['status' => $score >= count($tokens) ? 'optimized' : 'partial', 'score' => $score, 'url' => (string) $page['url']];
            }
        }

        return ['status' => $best['status'], 'url' => $best['url']];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatTask(array $row, bool $withThread): array
    {
        $project = null;
        if (!empty($row['project_id'])) {
            $project = $this->fetchOneScoped(
                'SELECT domain FROM projects WHERE id = :id AND workspace_id = :workspace_id',
                ['id' => $row['project_id']]
            );
        }
        $workspace = $this->fetchOneScoped('SELECT name FROM workspaces WHERE id = :workspace_id AND id = :id', ['id' => $this->workspaceId()]);
        $ownerId = $this->hasColumn('tasks', 'owner_id')
            ? (($row['owner_id'] ?? null) !== null && $row['owner_id'] !== '' ? (string) $row['owner_id'] : (($row['created_by'] ?? null) !== null ? (string) $row['created_by'] : null))
            : (($row['created_by'] ?? null) !== null && $row['created_by'] !== '' ? (string) $row['created_by'] : null);
        $assignedId = $row['assigned_to'] !== null && $row['assigned_to'] !== '' ? (string) $row['assigned_to'] : null;

        $task = [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'description' => $row['description'] !== null ? (string) $row['description'] : '',
            'status' => (string) $row['status'],
            'priority' => (string) $row['priority'],
            'category' => (string) $row['category'],
            'ownerId' => $ownerId,
            'owner' => $this->taskUserSummary($ownerId),
            'assignedTo' => $assignedId,
            'assignee' => $this->taskUserSummary($assignedId),
            'deadline' => $row['deadline'] !== null ? (string) $row['deadline'] : null,
            'clientId' => $this->clientIdForProject($row['project_id'] !== null ? (string) $row['project_id'] : null),
            'websiteId' => $row['project_id'] !== null ? (string) $row['project_id'] : null,
            'client' => ['id' => $this->clientIdForProject($row['project_id'] !== null ? (string) $row['project_id'] : null), 'companyName' => $this->clientNameForProject($row['project_id'] !== null ? (string) $row['project_id'] : null, (string) ($workspace['name'] ?? 'Workspace'))],
            'website' => $project !== null ? ['domain' => (string) $project['domain']] : null,
            'createdAt' => (string) $row['created_at'],
        ];
        if ($withThread) {
            $comments = $this->fetchAllScoped(
                'SELECT c.id, c.comment, c.created_at, u.full_name, u.email
                 FROM task_comments c
                 LEFT JOIN users u ON u.id = c.author_id
                 WHERE c.workspace_id = :workspace_id AND c.task_id = :task_id
                 ORDER BY c.created_at ASC',
                ['task_id' => $row['id']]
            );
            $attachments = $this->fetchAllScoped(
                'SELECT id, file_url, created_at FROM task_attachments
                 WHERE workspace_id = :workspace_id AND task_id = :task_id ORDER BY created_at ASC',
                ['task_id' => $row['id']]
            );
            $task['comments'] = array_map(static fn (array $comment): array => [
                'id' => (string) $comment['id'],
                'comment' => (string) $comment['comment'],
                'createdAt' => (string) $comment['created_at'],
                'author' => ['fullName' => (string) ($comment['full_name'] ?? ''), 'email' => (string) ($comment['email'] ?? '')],
            ], $comments);
            $task['attachments'] = array_map(static fn (array $attachment): array => [
                'id' => (string) $attachment['id'],
                'fileUrl' => (string) $attachment['file_url'],
                'createdAt' => (string) $attachment['created_at'],
            ], $attachments);
        }

        return $task;
    }

    /**
     * @return array{id: string, fullName: string, email: string}|null
     */
    private function taskUserSummary(?string $userId): ?array
    {
        if ($userId === null || $userId === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id, full_name, email FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $userId]);
        $user = $stmt->fetch();
        if (!is_array($user)) {
            return null;
        }
        return [
            'id' => (string) $user['id'],
            'fullName' => (string) $user['full_name'],
            'email' => (string) $user['email'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatReport(array $row, bool $hasPdf = false): array
    {
        $workspace = $this->fetchOneScoped('SELECT name FROM workspaces WHERE id = :workspace_id AND id = :id', ['id' => $this->workspaceId()]);
        $data = json_decode((string) ($row['report_data_json'] ?? '{}'), true);
        $blob = $row['pdf_blob'] ?? null;
        if (is_resource($blob)) {
            $blob = stream_get_contents($blob);
        }
        $pdfReady = $hasPdf || (is_string($blob) && str_starts_with($blob, '%PDF'));

        return [
            'id' => (string) $row['id'],
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'summary' => (string) $row['summary'],
            'periodStart' => (string) $row['period_start'],
            'periodEnd' => (string) $row['period_end'],
            'createdAt' => (string) $row['created_at'],
            'approvedAt' => $row['approved_at'] !== null ? (string) $row['approved_at'] : null,
            'pdfUrl' => $pdfReady ? '/reports/' . $row['id'] . '/download' : null,
            'clientId' => $this->clientIdForProject($row['project_id'] !== null ? (string) $row['project_id'] : null),
            'client' => ['id' => $this->clientIdForProject($row['project_id'] !== null ? (string) $row['project_id'] : null), 'companyName' => $this->clientNameForProject($row['project_id'] !== null ? (string) $row['project_id'] : null, (string) ($workspace['name'] ?? 'Workspace'))],
            'reportData' => is_array($data) ? $data : [],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatDraft(array $row): array
    {
        $workspace = $this->fetchOneScoped('SELECT name FROM workspaces WHERE id = :workspace_id AND id = :id', ['id' => $this->workspaceId()]);
        $projectId = isset($row['project_id']) && $row['project_id'] !== null && $row['project_id'] !== '' ? (string) $row['project_id'] : null;

        return [
            'id' => (string) ($row['id'] ?? ''),
            'requestType' => (string) ($row['request_type'] ?? ''),
            'status' => (string) ($row['status'] ?? 'completed'),
            'reviewStatus' => (string) ($row['review_status'] ?? 'pending'),
            'outputText' => (string) ($row['output_text'] ?? ''),
            'provider' => (string) ($row['provider'] ?? 'workspace-evidence'),
            'model' => (string) ($row['model'] ?? 'workspace-evidence'),
            'durationMs' => (int) ($row['duration_ms'] ?? 0),
            'createdAt' => (string) ($row['created_at'] ?? ''),
            'client' => ['companyName' => $this->clientNameForProject($projectId, (string) ($workspace['name'] ?? 'Workspace'))],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function competitorRows(string $projectId): array
    {
        $rows = $this->fetchAllScoped(
            'SELECT id, name, domain, priority FROM competitors WHERE workspace_id = :workspace_id AND project_id = :project_id ORDER BY name ASC',
            ['project_id' => $projectId]
        );
        $formatted = [];
        foreach ($rows as $row) {
            $ranks = $this->fetchAllScoped(
                'SELECT rank_position FROM competitor_keywords WHERE workspace_id = :workspace_id AND competitor_id = :competitor_id AND rank_position IS NOT NULL',
                ['competitor_id' => $row['id']]
            );
            $score = 0;
            foreach ($ranks as $rank) {
                $score += max(0, 101 - (int) $rank['rank_position']);
            }
            $formatted[] = [
                'id' => (string) $row['id'],
                'name' => (string) $row['name'],
                'domain' => (string) $row['domain'],
                'priority' => (string) $row['priority'],
                'keywordCount' => count($ranks),
                'isManualOnly' => $ranks === [],
                'visibilityScore' => $score,
            ];
        }

        return $formatted;
    }

    private function syncOverdueAlerts(): void
    {
        $overdue = $this->fetchAllScoped(
            "SELECT id, title, project_id FROM tasks
             WHERE workspace_id = :workspace_id AND status NOT IN ('done', 'cancelled')
               AND deadline IS NOT NULL AND deadline < :now",
            ['now' => gmdate('Y-m-d H:i:s')]
        );
        foreach ($overdue as $task) {
            $existing = $this->fetchOneScoped(
                "SELECT id FROM alerts WHERE workspace_id = :workspace_id AND task_id = :task_id AND status = 'open' LIMIT 1",
                ['task_id' => $task['id']]
            );
            if ($existing !== null) {
                continue;
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO alerts (id, workspace_id, project_id, task_id, title, severity, status, created_at)
                 VALUES (:id, :workspace_id, :project_id, :task_id, :title, :severity, :status, :created_at)'
            );
            $stmt->execute([
                'id' => Uuid::v4(),
                'workspace_id' => $this->workspaceId(),
                'project_id' => $task['project_id'],
                'task_id' => $task['id'],
                'title' => 'Overdue: ' . $task['title'],
                'severity' => 'high',
                'status' => 'open',
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        }
    }

    private function notify(string $userId, string $message): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO notifications (id, workspace_id, user_id, message, is_read, created_at)
             VALUES (:id, :workspace_id, :user_id, :message, 0, :created_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'workspace_id' => $this->workspaceId(),
            'user_id' => $userId,
            'message' => substr($message, 0, 500),
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireProject(string $projectId): array
    {
        if (!Uuid::isValid($projectId)) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }
        $row = $this->fetchOneScoped(
            'SELECT * FROM projects WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $projectId]
        );
        if ($row === null) {
            throw new HttpException(404, 'project_not_found', 'Project not found or access denied.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireKeyword(string $keywordId): array
    {
        $row = $this->fetchOneScoped(
            'SELECT * FROM tracked_keywords WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
            ['id' => $keywordId]
        );
        if ($row === null) {
            throw new HttpException(404, 'keyword_not_found', 'Keyword not found.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function keywordById(string $keywordId): array
    {
        $row = $this->requireKeyword($keywordId);
        $project = $this->requireProject((string) $row['project_id']);

        return $this->formatKeyword($row, $project);
    }

    /**
     * @return array<string, mixed>
     */
    private function requireTask(string $taskId): array
    {
        $row = $this->fetchOneScoped('SELECT * FROM tasks WHERE id = :id AND workspace_id = :workspace_id LIMIT 1', ['id' => $taskId]);
        if ($row === null) {
            throw new HttpException(404, 'task_not_found', 'Task not found.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireReport(string $id): array
    {
        $row = $this->fetchOneScoped('SELECT * FROM client_reports WHERE id = :id AND workspace_id = :workspace_id LIMIT 1', ['id' => $id]);
        if ($row === null) {
            throw new HttpException(404, 'report_not_found', 'Report not found.');
        }

        return $row;
    }

    private function requireMember(string $userId): void
    {
        $row = $this->fetchOneScoped(
            'SELECT user_id FROM workspace_members WHERE workspace_id = :workspace_id AND user_id = :user_id LIMIT 1',
            ['user_id' => $userId]
        );
        if ($row === null) {
            throw new HttpException(422, 'invalid_assignee', 'Assignee is not a member of this workspace.');
        }
    }

    private function findOrCreateKeywordId(string $projectId, string $keyword, string $device = 'desktop', string $location = ''): string
    {
        $cleanKw = $this->cleanKeyword($keyword);
        $cleanDevice = $this->enum($device, ['desktop', 'mobile'], 'desktop');
        $cleanLocation = trim($location);
        $existing = $this->fetchOneScoped(
            'SELECT id FROM tracked_keywords
             WHERE workspace_id = :workspace_id AND project_id = :project_id
               AND keyword = :keyword AND device = :device AND location = :location
             LIMIT 1',
            ['project_id' => $projectId, 'keyword' => $cleanKw, 'device' => $cleanDevice, 'location' => $cleanLocation]
        );
        if ($existing !== null) {
            return (string) $existing['id'];
        }
        $created = $this->createKeyword($projectId, [
            'keyword' => $cleanKw,
            'device' => $cleanDevice,
            'location' => $cleanLocation,
            'source' => 'import',
        ]);

        return (string) $created['keyword']['id'];
    }

    private function insertRanking(string $keywordId, int $position, string $source, string $recordedAt): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO keyword_rankings (id, workspace_id, keyword_id, rank_position, source, recorded_at)
             VALUES (:id, :workspace_id, :keyword_id, :rank_position, :source, :recorded_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'workspace_id' => $this->workspaceId(),
            'keyword_id' => $keywordId,
            'rank_position' => max(1, min(100, $position)),
            'source' => $source,
            'recorded_at' => $recordedAt,
        ]);
    }

    private function cleanKeyword(string $keyword): string
    {
        $decoded = html_entity_decode($keyword, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $clean = trim(preg_replace('/\s+/', ' ', $decoded) ?? '');
        if ($clean === '' || strlen($clean) > 180) {
            throw new HttpException(422, 'validation_error', 'Keyword is required.');
        }

        return $clean;
    }

    /**
     * @param list<string> $allowed
     */
    private function enum(string $value, array $allowed, string $fallback): string
    {
        $clean = strtolower(trim($value));
        return in_array($clean, $allowed, true) ? $clean : $fallback;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw new HttpException(422, 'validation_error', 'Numeric fields must be numbers.');
        }

        return max(0, (int) $value);
    }

    private function nullableNumber(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw new HttpException(422, 'validation_error', 'Numeric fields must be numbers.');
        }

        return round((float) $value, 2);
    }

    private function nullableId(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private function nullableDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->parseDate($value);
    }

    private function dateOnly(mixed $value): string
    {
        return substr($this->parseDate($value, true), 0, 10);
    }

    private function parseDate(mixed $value, bool $dateOnly = false): string
    {
        if (!is_string($value) || trim($value) === '') {
            return $dateOnly ? gmdate('Y-m-d') : gmdate('Y-m-d H:i:s');
        }
        $stamp = strtotime($value);
        if ($stamp === false) {
            return $dateOnly ? gmdate('Y-m-d') : gmdate('Y-m-d H:i:s');
        }

        return $dateOnly ? gmdate('Y-m-d', $stamp) : gmdate('Y-m-d H:i:s', $stamp);
    }

    /**
     * Parses CSV/TSV safely (handles UTF-8 & UTF-16 BOMs, auto-detects comma/tab/semicolon delimiters,
     * recognizes GSC/Ahrefs/Semrush/Moz headers, and enforces 2 MB / 5,000-row caps).
     *
     * @return array{headerless: bool, headers: list<string>, rows: list<array<string, string>|list<string>>}
     */
    private function csvTable(string $csv): array
    {
        if (strlen($csv) > 2 * 1024 * 1024) {
            throw new HttpException(413, 'csv_too_large', 'CSV import exceeds the 2 MB limit.');
        }
        // Handle UTF-16 exports (commonly produced by Ahrefs)
        if (str_starts_with($csv, "\xFF\xFE")) {
            $csv = mb_convert_encoding(substr($csv, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($csv, "\xFE\xFF")) {
            $csv = mb_convert_encoding(substr($csv, 2), 'UTF-8', 'UTF-16BE');
        } else {
            $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
        }

        // Auto-detect delimiter from first non-empty line
        $delimiter = ',';
        foreach (preg_split('/\r\n|\n|\r/', $csv) ?: [] as $sampleLine) {
            if (trim($sampleLine) === '') {
                continue;
            }
            $tabCount = substr_count($sampleLine, "\t");
            $semiCount = substr_count($sampleLine, ';');
            $commaCount = substr_count($sampleLine, ',');
            if ($tabCount > $commaCount && $tabCount >= $semiCount) {
                $delimiter = "\t";
            } elseif ($semiCount > $commaCount && $semiCount > $tabCount) {
                $delimiter = ';';
            }
            break;
        }

        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return ['headerless' => true, 'headers' => [], 'rows' => []];
        }
        fwrite($stream, $csv);
        rewind($stream);

        $first = null;
        while (($row = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($row === [null] || array_filter($row, static fn ($c): bool => trim((string) $c) !== '') === []) {
                continue;
            }
            $first = array_map(static fn ($c): string => (string) $c, $row);
            break;
        }
        if ($first === null) {
            fclose($stream);
            return ['headerless' => true, 'headers' => [], 'rows' => []];
        }

        $header = array_map(static fn (string $cell): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', $cell) ?? ''), $first);
        $known = [
            'keyword', 'query', 'topqueries', 'searchquery', 'queries', 'term', 'keyphrase',
            'url', 'page', 'toppages', 'landingpage', 'landingpageurl', 'pageurl', 'finalurl', 'address',
            'clicks', 'organicclicks', 'totalclicks', 'impressions', 'organicimpressions', 'totalimpressions',
            'ctr', 'clickthroughrate', 'position', 'averageposition', 'avgposition', 'rank', 'rankposition',
            'currentposition', 'organicsessions', 'organictraffic', 'sessions', 'visits', 'date', 'day',
            'sourceurl', 'source', 'sourcepage', 'referringpageurl', 'referringpage', 'referringdomain',
            'linkingpageurl', 'linkingpage', 'linkingsite', 'site', 'domain', 'fromurl', 'from',
            'targeturl', 'target', 'targetpage', 'targetpages', 'destination', 'tourl', 'to', 'linkedpage',
            'anchor', 'anchortext', 'linktext', 'domainauthority', 'da', 'domainrating', 'dr',
            'authorityscore', 'as', 'domainascore', 'pageascore', 'dofollow', 'isdofollow', 'nofollow',
            'linktype', 'rel', 'firstseen', 'lastseen', 'discoveredat', 'links', 'searchvolume', 'volume',
        ];
        $hasHeader = count(array_intersect($header, $known)) > 0;
        $rows = [];
        $maxRows = 5000;

        if (!$hasHeader) {
            $rows[] = array_map(static fn (string $cell): string => trim($cell), $first);
        }

        while (count($rows) < $maxRows && ($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($cells === [null] || array_filter($cells, static fn ($c): bool => trim((string) $c) !== '') === []) {
                continue;
            }
            if ($hasHeader) {
                $assoc = [];
                foreach ($header as $index => $name) {
                    if ($name !== '') {
                        $assoc[$name] = trim((string) ($cells[$index] ?? ''));
                    }
                }
                $rows[] = $assoc;
            } else {
                $rows[] = array_map(static fn ($cell): string => trim((string) $cell), $cells);
            }
        }
        fclose($stream);

        if ($delimiter === ',' && !$hasHeader) {
            // Re-merge unquoted thousands commas in pasted headerless lines (e.g. "car wash 1,400 32 $2.50")
            $rebuilt = [];
            foreach ($rows as $rowCells) {
                $rebuilt[] = $this->repairSplitCommaNumbers($rowCells);
            }
            $rows = $rebuilt;
        }

        return [
            'headerless' => !$hasHeader,
            'headers' => $hasHeader ? array_values(array_map('trim', $first)) : [],
            'rows' => $rows,
        ];
    }

    /**
     * Re-joins adjacent headerless CSV cells accidentally split inside a thousands-grouped number
     * like ["keyword 1", "400 32 $2.50"] -> ["keyword 1,400 32 $2.50"].
     *
     * @param list<string> $cells
     * @return list<string>
     */
    private function repairSplitCommaNumbers(array $cells): array
    {
        $count = count($cells);
        if ($count < 2) {
            return $cells;
        }
        $merged = [];
        for ($i = 0; $i < $count; $i++) {
            $cur = $cells[$i];
            while ($i + 1 < $count
                && preg_match('/\d$/', $cur) === 1
                && preg_match('/^\d{3}(?:\s|\$|$)/', $cells[$i + 1]) === 1
            ) {
                $cur .= ',' . $cells[$i + 1];
                $i++;
            }
            $merged[] = $cur;
        }
        return $merged;
    }

    /**
     * @param array<string|int, string> $row
     * @param list<string> $keys
     */
    private function csvValue(array $row, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $row)) {
                $value = trim((string) $row[$key]);
                if ($value !== '') {
                    return $value;
                }
            }
        }
        return null;
    }

    private function csvNumber(string $raw): ?float
    {
        $clean = trim($raw);
        if ($clean === '' || $clean === '-' || $clean === '—' || strtolower($clean) === 'n/a') {
            return null;
        }
        // Reject strings containing multiple space-separated tokens (e.g. "400 32 $2.50")
        if (preg_match('/\d\s+\$?\d/', $clean) === 1) {
            return null;
        }
        $clean = str_replace([',', ' ', '$', '£', '€', '%'], '', $clean);
        return is_numeric($clean) ? (float) $clean : null;
    }

    private function parseCtr(?string $ctrRaw, int $clicks, int $impressions): float
    {
        if ($ctrRaw !== null) {
            $hasPercent = str_contains($ctrRaw, '%');
            $num = $this->csvNumber($ctrRaw);
            if ($num !== null) {
                if ($hasPercent || $num > 1.0) {
                    return round(max(0.0, min(1.0, $num / 100.0)), 6);
                }
                return round(max(0.0, min(1.0, $num)), 6);
            }
        }
        if ($impressions > 0) {
            return round(max(0.0, min(1.0, $clicks / $impressions)), 6);
        }
        return 0.0;
    }

    private function normalizeBacklinkUrl(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('#^https?://#i', $trimmed) === 1) {
            return $trimmed;
        }
        if (str_contains($trimmed, '.') && !preg_match('/\s/', $trimmed)) {
            return 'https://' . ltrim($trimmed, '/');
        }
        return '';
    }

    /**
     * @param list<string> $headers
     */
    private function csvNoMatchMessage(array $headers, string $expected): string
    {
        $found = $headers !== [] ? implode(', ', array_slice($headers, 0, 12)) : 'none detected (headerless input)';
        return "0 rows matched the expected format. Columns found: {$found}. Expected formats include: {$expected}.";
    }

    private function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        $text = (string) $value;
        if (preg_match('/^[=+\-@\t\r]/', $text) === 1 && preg_match('/^-?\d+(?:\.\d+)?$/', trim($text)) !== 1) {
            $text = "'" . $text;
        }
        if (preg_match('/[",\r\n]/', $text) === 1) {
            return '"' . str_replace('"', '""', $text) . '"';
        }

        return $text;
    }

    private function hasColumn(string $table, string $column): bool
    {
        $cacheKey = $table . '.' . $column;
        if (array_key_exists($cacheKey, $this->columnCache)) {
            return $this->columnCache[$cacheKey];
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $stmt = $this->pdo->query('PRAGMA table_info(' . $table . ')');
            foreach ($stmt->fetchAll() as $info) {
                if (($info['name'] ?? '') === $column) {
                    return $this->columnCache[$cacheKey] = true;
                }
            }

            return $this->columnCache[$cacheKey] = false;
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name AND COLUMN_NAME = :column_name'
        );
        $stmt->execute(['table_name' => $table, 'column_name' => $column]);

        return $this->columnCache[$cacheKey] = ((int) $stmt->fetchColumn() > 0);
    }

    /**
     * Renders a multi-page client-ready %PDF-1.4 SEO report containing KPIs, keywords, technical health, tasks, and next steps.
     *
     * @param array<string, mixed> $row
     */
    private function renderPdf(array $row): string
    {
        $data = json_decode((string) ($row['report_data_json'] ?? '{}'), true);
        if (!is_array($data)) {
            $data = [];
        }
        $perf = is_array($data['performance'] ?? null) ? $data['performance'] : [];
        $kw = is_array($data['keywords'] ?? null) ? $data['keywords'] : [];
        $tech = is_array($data['technicalHealth'] ?? null) ? $data['technicalHealth'] : [];
        $tasks = is_array($data['tasks'] ?? null) ? $data['tasks'] : [];
        $backlinks = is_array($data['backlinks'] ?? null) ? $data['backlinks'] : [];
        $recs = is_array($data['recommendations'] ?? null) ? $data['recommendations'] : [];

        $fmtVal = static fn (mixed $v): string => ($v === null || $v === '') ? 'Not available' : (string) $v;
        $allLines = [
            'RankLemon SEO Report',
            str_repeat('=', 76),
            'Title: ' . (string) $row['title'],
            'Period: ' . $row['period_start'] . ' to ' . $row['period_end'] . ' | Status: ' . ucfirst((string) $row['status']),
            'Summary: ' . (string) $row['summary'],
            '',
            'SEO Performance',
            '  Organic traffic: ' . $fmtVal($perf['organicTraffic'] ?? null),
            '  Clicks: ' . $fmtVal($perf['clicks'] ?? null) . ' | Impressions: ' . $fmtVal($perf['impressions'] ?? null),
            '  Average position: ' . $fmtVal($perf['averagePosition'] ?? null),
            '',
            'Keywords & Rankings',
            '  Tracked keywords: ' . (int) ($kw['tracked'] ?? 0),
            '  Measured: ' . (int) ($kw['measured'] ?? 0) . ' | Improved: ' . (int) ($kw['improved'] ?? 0),
            '',
            'Technical Health',
            '  Health score: ' . ($tech['averageScore'] !== null ? ((int) $tech['averageScore'] . '/100') : 'Not audited'),
            '  Open critical issues: ' . (int) ($tech['openIssues'] ?? 0) . ' | Resolved issues: ' . (int) ($tech['resolvedIssues'] ?? 0),
            '',
            'Backlinks',
            '  Total backlinks: ' . (int) ($backlinks['newLinks'] ?? 0),
            '',
            'Tasks',
            '  Completed: ' . (int) ($tasks['completed'] ?? 0) . ' | Open: ' . (int) ($tasks['open'] ?? 0),
        ];
        if (!empty($tasks['completedTitles']) && is_array($tasks['completedTitles'])) {
            foreach ($tasks['completedTitles'] as $taskTitle) {
                $allLines[] = '    - ' . substr((string) $taskTitle, 0, 72);
            }
        }
        if ($recs !== []) {
            $allLines[] = '';
            $allLines[] = 'Recommendations';
            foreach ($recs as $rec) {
                $allLines[] = '  - ' . substr((string) $rec, 0, 78);
            }
        }

        $chunks = array_chunk($allLines, 42);
        $objects = [];
        $pageObjNums = [];
        $nextObj = 4;
        foreach ($chunks as $chunk) {
            $contentObjNum = $nextObj++;
            $pageObjNum = $nextObj++;
            $pageObjNums[] = $pageObjNum;
            $streamLines = ["BT\n/F1 11 Tf\n48 748 Td\n15 TL"];
            foreach ($chunk as $index => $line) {
                $safe = preg_replace('/[^\x20-\x7E]/', '?', $line) ?? '';
                $escaped = strtr($safe, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
                $streamLines[] = ($index === 0 ? "({$escaped}) Tj" : "T* ({$escaped}) Tj");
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
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $pdf;
    }

    private function clientIdForProject(?string $projectId): string
    {
        if ($projectId !== null && $this->hasColumn('projects', 'client_id')) {
            $row = $this->fetchOneScoped(
                'SELECT client_id FROM projects WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
                ['id' => $projectId]
            );
            if (is_array($row) && !empty($row['client_id'])) {
                return (string) $row['client_id'];
            }
        }
        return $this->workspaceId();
    }

    private function clientNameForProject(?string $projectId, string $fallback): string
    {
        $clientId = $this->clientIdForProject($projectId);
        if ($clientId === $this->workspaceId() || !$this->hasColumn('clients', 'id')) {
            return $fallback;
        }
        try {
            $row = $this->fetchOneScoped(
                'SELECT company_name FROM clients WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
                ['id' => $clientId]
            );
        } catch (\Throwable) {
            return $fallback;
        }
        return is_array($row) ? (string) $row['company_name'] : $fallback;
    }

    /**
     * Parses headerless keyword rows cleanly, stripping trailing numeric metrics
     * (search volume, difficulty 0-100, $CPC) into their own columns.
     *
     * @param array<int|string, string> $row
     * @return array{keyword: string, searchVolume: ?float, difficulty: ?float, cpc: ?float}
     */
    private function parseHeaderlessKeywordRow(array $row): array
    {
        $cells = array_values($row);
        $rawFirst = trim((string) ($cells[0] ?? ''));
        $searchVolume = null;
        $difficulty = null;
        $cpc = null;

        if (count($cells) >= 2) {
            $volumeCandidate = $this->csvNumber((string) ($cells[1] ?? ''));
            if ($volumeCandidate !== null) {
                $searchVolume = $volumeCandidate;
            }
            if (isset($cells[2])) {
                $kdCandidate = $this->csvNumber((string) $cells[2]);
                if ($kdCandidate !== null && $kdCandidate >= 0 && $kdCandidate <= 100) {
                    $difficulty = $kdCandidate;
                }
            }
            if (isset($cells[3])) {
                $cpcCandidate = $this->csvNumber((string) $cells[3]);
                if ($cpcCandidate !== null) {
                    $cpc = $cpcCandidate;
                }
            }
            $rawFirst = $this->stripTrailingMetricNumbers($rawFirst, $searchVolume, $difficulty, $cpc);
        } else {
            // Single pasted line like "car wash parramatta 1200 35 $1.50" or "car wash parramatta 1,200"
            $rawFirst = $this->stripTrailingMetricNumbers($rawFirst, $searchVolume, $difficulty, $cpc);
        }

        return [
            'keyword' => trim($rawFirst),
            'searchVolume' => $searchVolume,
            'difficulty' => $difficulty,
            'cpc' => $cpc,
        ];
    }

    private function stripTrailingMetricNumbers(string $text, ?float &$searchVolume, ?float &$difficulty, ?float &$cpc): string
    {
        $clean = trim($text);
        if ($clean === '') {
            return '';
        }
        // Match trailing currency ($1.50), difficulty/volume numbers separated by spaces/tabs
        $extracted = [];
        while (preg_match('/^(.*\S)\s+(\$?[\d,]+(?:\.\d+)?%?)$/u', $clean, $m) === 1) {
            $candidate = trim($m[1]);
            $token = $m[2];
            // Keep realistic years inside keywords (e.g. "seo 2026") if it is the only token after words
            if (preg_match('/^(?:19|20)\d{2}$/', $token) === 1 && $extracted === [] && $searchVolume === null) {
                break;
            }
            // Don't strip if nothing meaningful remains
            if (strlen($candidate) < 2) {
                break;
            }
            array_unshift($extracted, $token);
            $clean = $candidate;
        }
        // If a pasted line ends with a percentage token (GSC row: "query clicks impressions ctr% position"),
        // strip those 4 GSC stats cleanly instead of mislabeling clicks as searchVolume.
        $hasPercent = false;
        foreach ($extracted as $token) {
            if (str_ends_with($token, '%')) {
                $hasPercent = true;
                break;
            }
        }
        if ($hasPercent) {
            return $clean;
        }
        foreach ($extracted as $token) {
            if (str_starts_with($token, '$') && $cpc === null) {
                $cpc = $this->csvNumber($token);
            } elseif ($searchVolume === null) {
                $searchVolume = $this->csvNumber($token);
            } elseif ($difficulty === null) {
                $num = $this->csvNumber($token);
                if ($num !== null && $num >= 0 && $num <= 100) {
                    $difficulty = $num;
                }
            } elseif ($cpc === null) {
                $cpc = $this->csvNumber($token);
            }
        }
        return $clean;
    }

    private function defaultProjectLocation(string $projectId): string
    {
        if ($this->hasColumn('projects', 'primary_country')) {
            try {
                $row = $this->fetchOneScoped(
                    'SELECT primary_country FROM projects WHERE id = :id AND workspace_id = :workspace_id LIMIT 1',
                    ['id' => $projectId]
                );
                $country = trim((string) ($row['primary_country'] ?? ''));
                if ($country !== '') {
                    return $country;
                }
            } catch (\Throwable) {
                // Fall back to Australia below
            }
        }
        return 'Australia';
    }

    private function buildAiEvidenceSection(string $projectId, string $type, string $domain): string
    {
        $lines = [];
        try {
            $hasIssues = $this->hasColumn('crawled_pages', 'issues_json');
            $run = $this->fetchOneScoped(
                "SELECT id, health_score, pages_crawled, issues_critical, issues_high, issues_medium, issues_low, completed_at, created_at
                 FROM audit_runs
                 WHERE workspace_id = :workspace_id AND project_id = :project_id AND status = 'completed'
                 ORDER BY created_at DESC LIMIT 1",
                ['project_id' => $projectId]
            );
            if (is_array($run)) {
                $score = $run['health_score'] !== null ? ((int) $run['health_score'] . '/100') : 'Not scored';
                $lines[] = '## Latest Technical Audit Findings (' . $domain . ')';
                $lines[] = '- Health score: ' . $score . ' (' . (int) ($run['pages_crawled'] ?? 0) . ' page(s) crawled)';
                $lines[] = sprintf(
                    '- Issues by severity: %d critical, %d high, %d medium, %d low',
                    (int) ($run['issues_critical'] ?? 0),
                    (int) ($run['issues_high'] ?? 0),
                    (int) ($run['issues_medium'] ?? 0),
                    (int) ($run['issues_low'] ?? 0)
                );
                if ($hasIssues) {
                    $pages = $this->fetchAllScoped(
                        'SELECT url, status_code, h1, word_count, issues_json FROM crawled_pages
                         WHERE workspace_id = :workspace_id AND audit_run_id = :audit_run_id
                         ORDER BY url ASC LIMIT 25',
                        ['audit_run_id' => $run['id']]
                    );
                    $findings = [];
                    foreach ($pages as $page) {
                        $decoded = json_decode((string) ($page['issues_json'] ?? '[]'), true);
                        if (!is_array($decoded)) {
                            continue;
                        }
                        foreach ($decoded as $issue) {
                            if (!is_array($issue)) {
                                continue;
                            }
                            $sev = strtoupper((string) ($issue['severity'] ?? 'LOW'));
                            $msg = trim((string) ($issue['description'] ?? $issue['message'] ?? $issue['checkType'] ?? $issue['code'] ?? ''));
                            $fix = trim((string) ($issue['recommendation'] ?? ''));
                            if ($msg === '') {
                                continue;
                            }
                            $rank = ['CRITICAL' => 0, 'HIGH' => 1, 'MEDIUM' => 2, 'LOW' => 3][$sev] ?? 4;
                            $findings[] = [
                                'rank' => $rank,
                                'line' => "- **[$sev]** `" . (string) $page['url'] . "`: {$msg}" . ($fix !== '' ? " — Fix: {$fix}" : ''),
                            ];
                        }
                    }
                    usort($findings, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);
                    if ($findings !== []) {
                        $lines[] = '';
                        $lines[] = '### Priority issues & fixes';
                        foreach (array_slice($findings, 0, 15) as $item) {
                            $lines[] = $item['line'];
                        }
                    } else {
                        $lines[] = '- No technical issues were flagged in the latest completed crawl.';
                    }
                }
            } elseif ($type === 'audit_summary') {
                $lines[] = '## Latest Technical Audit Findings';
                $lines[] = '- No completed site audit exists yet for ' . $domain . '. Run a live audit from Site Audits first.';
            }
        } catch (\Throwable) {
            if ($type === 'audit_summary') {
                $lines[] = '## Latest Technical Audit Findings';
                $lines[] = '- Could not read audit findings for ' . $domain . '.';
            }
        }

        if ($lines === []) {
            $lines[] = '## Analyst context';
            $lines[] = 'Use tracked keywords, the latest audit, and Search Console imports before sending anything to a client.';
        }
        return implode("\n", $lines) . "\n";
    }

    /**
     * @return array<string, mixed>|null
     */
    private function livePageReadings(string $projectId): ?array
    {
        try {
            $run = $this->fetchOneScoped(
                "SELECT id, health_score, pages_crawled, completed_at, created_at
                 FROM audit_runs
                 WHERE workspace_id = :workspace_id AND project_id = :project_id AND status = 'completed'
                 ORDER BY created_at DESC LIMIT 1",
                ['project_id' => $projectId]
            );
        } catch (\Throwable) {
            return null;
        }
        if ($run === null) {
            return null;
        }
        $hasIssues = $this->hasColumn('crawled_pages', 'issues_json');
        $hasSpaCol = $this->hasColumn('crawled_pages', 'is_client_rendered');
        $selectCols = 'url, status_code, title, h1, word_count, canonical_status'
            . ($hasIssues ? ', issues_json' : '')
            . ($hasSpaCol ? ', is_client_rendered' : '');
        try {
            $pages = $this->fetchAllScoped(
                "SELECT {$selectCols}
                 FROM crawled_pages
                 WHERE workspace_id = :workspace_id AND audit_run_id = :audit_run_id
                 ORDER BY url ASC",
                ['audit_run_id' => $run['id']]
            );
        } catch (\Throwable) {
            $pages = [];
        }
        return [
            'source' => 'live_crawl',
            'auditRunId' => (string) $run['id'],
            'auditedAt' => (string) ($run['completed_at'] ?? $run['created_at']),
            'healthScore' => $run['health_score'] !== null ? (int) $run['health_score'] : null,
            'pagesCrawled' => (int) $run['pages_crawled'],
            'pages' => array_map(static function (array $page): array {
                $isSpa = (int) ($page['is_client_rendered'] ?? 0) === 1;
                if (!$isSpa && !empty($page['issues_json'])) {
                    $decoded = json_decode((string) $page['issues_json'], true);
                    if (is_array($decoded)) {
                        foreach ($decoded as $issue) {
                            if (is_array($issue) && (($issue['checkType'] ?? $issue['code'] ?? '') === 'client_rendered_content')) {
                                $isSpa = true;
                                break;
                            }
                        }
                    }
                }
                return [
                    'url' => (string) $page['url'],
                    'statusCode' => (int) $page['status_code'],
                    'title' => $page['title'] !== null ? (string) $page['title'] : null,
                    'h1' => $page['h1'] !== null ? (string) $page['h1'] : null,
                    'isClientRendered' => $isSpa,
                    'wordCount' => (int) $page['word_count'],
                    'canonicalStatus' => (string) $page['canonical_status'],
                ];
            }, $pages),
        ];
    }
}
