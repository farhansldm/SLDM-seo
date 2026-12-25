<?php

declare(strict_types=1);

namespace App\Telemetry;

use App\Core\Crypto;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Uuid;
use PDO;
use RuntimeException;

final class GscClient
{
    public const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    public const GSC_SCOPE = 'https://www.googleapis.com/auth/webmasters.readonly';
    public const ANALYTICS_BASE = 'https://www.googleapis.com/webmasters/v3/sites/';

    /** @var callable|null */
    private $transport;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Crypto $crypto,
        private readonly string $oauthClientId = '',
        private readonly string $oauthClientSecret = '',
        ?callable $transport = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->transport = $transport;
    }

    /**
     * Creates a signed RS256 Google Service Account JWT assertion cleanly using pure PHP openssl_sign().
     */
    public function mintServiceAccountJwt(
        string $clientEmail,
        string $privateKeyPem,
        string $scope = self::GSC_SCOPE,
        ?int $nowTs = null,
        string $tokenUri = self::TOKEN_ENDPOINT
    ): string {
        if (trim($clientEmail) === '' || trim($privateKeyPem) === '') {
            throw new RuntimeException('Service account client_email and private_key are required.');
        }

        $now = $nowTs ?? time();
        $headerB64 = $this->base64UrlEncode((string) json_encode([
            'alg' => 'RS256',
            'typ' => 'JWT',
        ], JSON_UNESCAPED_SLASHES));

        $claimsB64 = $this->base64UrlEncode((string) json_encode([
            'iss' => $clientEmail,
            'scope' => $scope,
            'aud' => $tokenUri,
            'exp' => $now + 3600,
            'iat' => $now,
        ], JSON_UNESCAPED_SLASHES));

        $signingInput = $headerB64 . '.' . $claimsB64;
        $keyRes = @openssl_pkey_get_private($privateKeyPem);
        if ($keyRes === false) {
            throw new RuntimeException('Invalid RSA private key PEM for Google Service Account.');
        }

        $signature = '';
        $ok = openssl_sign($signingInput, $signature, $keyRes, OPENSSL_ALGO_SHA256);
        if (!$ok || $signature === '') {
            throw new RuntimeException('Failed signing Google Service Account JWT with RS256.');
        }

        return $signingInput . '.' . $this->base64UrlEncode($signature);
    }

    /**
     * Verifies a signed RS256 JWT assertion locally (handy for unit tests and pre-flight validation).
     */
    public function verifyRs256Signature(string $jwt, string $publicKeyPem): bool
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return false;
        }
        $pubKey = @openssl_pkey_get_public($publicKeyPem);
        if ($pubKey === false) {
            return false;
        }
        $sig = $this->base64UrlDecode($parts[2]);
        if ($sig === '') {
            return false;
        }
        return openssl_verify($parts[0] . '.' . $parts[1], $sig, $pubKey, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * Exchanges a Service Account RS256 JWT for a short-lived Google OAuth2 access token.
     */
    public function fetchServiceAccountAccessToken(string $clientEmail, string $privateKeyPem, string $tokenUri = self::TOKEN_ENDPOINT): string
    {
        $assertion = $this->mintServiceAccountJwt($clientEmail, $privateKeyPem, self::GSC_SCOPE, null, $tokenUri);
        $res = $this->postForm($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $token = (string) ($res['access_token'] ?? '');
        if ($token === '') {
            throw new HttpException(502, 'gsc_auth_failed', 'Google OAuth2 did not return an access_token for service account.');
        }
        return $token;
    }

    /**
     * Exchanges an OAuth2 refresh_token for a fresh access token via Google token endpoint.
     */
    public function exchangeRefreshToken(string $refreshToken): string
    {
        if ($this->oauthClientId === '' || $this->oauthClientSecret === '') {
            throw new HttpException(503, 'gsc_oauth_not_configured', 'Google OAuth2 client ID and secret are not configured.');
        }

        $res = $this->postForm(self::TOKEN_ENDPOINT, [
            'client_id' => $this->oauthClientId,
            'client_secret' => $this->oauthClientSecret,
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]);

        $token = (string) ($res['access_token'] ?? '');
        if ($token === '') {
            throw new HttpException(502, 'gsc_auth_failed', 'Google OAuth2 refresh token exchange failed.');
        }
        return $token;
    }

    /**
     * Pulls exact clicks, impressions, CTR, and average position per page and query from GSC Search Analytics API.
     *
     * @return list<array{snapshotDate: string, pageUrl: string, queryText: string, clicks: int, impressions: int, ctr: float, avgPosition: float}>
     */
    public function querySearchAnalytics(
        string $siteUrl,
        string $accessToken,
        string $startDate,
        string $endDate,
        int $rowLimit = 5000
    ): array {
        $encodedSite = rawurlencode($siteUrl);
        $endpoint = self::ANALYTICS_BASE . $encodedSite . '/searchAnalytics/query';
        $allRows = [];
        $startRow = 0;
        $batchSize = max(1, min(25000, $rowLimit));

        do {
            $payload = [
                'startDate' => $startDate,
                'endDate' => $endDate,
                'dimensions' => ['date', 'page', 'query'],
                'rowLimit' => $batchSize,
                'startRow' => $startRow,
            ];
            $resp = $this->postJson($endpoint, $payload, $accessToken);
            $rows = is_array($resp['rows'] ?? null) ? $resp['rows'] : [];

            foreach ($rows as $r) {
                $keys = is_array($r['keys'] ?? null) ? $r['keys'] : [];
                $date = substr((string) ($keys[0] ?? $endDate), 0, 10);
                $page = trim((string) ($keys[1] ?? '/'));
                $query = trim((string) ($keys[2] ?? ''));
                if ($query === '') {
                    continue;
                }

                $allRows[] = [
                    'snapshotDate' => $date,
                    'pageUrl' => substr($page !== '' ? $page : '/', 0, 2048),
                    'queryText' => substr($query, 0, 512),
                    'clicks' => max(0, (int) ($r['clicks'] ?? 0)),
                    'impressions' => max(0, (int) ($r['impressions'] ?? 0)),
                    'ctr' => round(max(0.0, min(1.0, (float) ($r['ctr'] ?? 0.0))), 6),
                    'avgPosition' => round(max(0.0, (float) ($r['position'] ?? 0.0)), 2),
                ];
            }

            $fetchedCount = count($rows);
            $startRow += $fetchedCount;
        } while ($fetchedCount >= $batchSize && $startRow < 25000);

        return $allRows;
    }

    /**
     * Syncs GSC snapshots into gsc_page_query_snapshots strictly scoped by workspace_id & project_id.
     *
     * @return array{projectId: string, propertyUri: string, syncedRows: int, startDate: string, endDate: string}
     */
    public function syncProjectSnapshots(
        string $workspaceId,
        string $projectId,
        ?string $startDate = null,
        ?string $endDate = null
    ): array {
        $stmt = $this->pdo->prepare(
            'SELECT id, workspace_id, domain, gsc_property_uri, gsc_oauth_tokens_enc
             FROM projects
             WHERE id = :id AND workspace_id = :workspace_id
             LIMIT 1'
        );
        $stmt->execute(['id' => $projectId, 'workspace_id' => $workspaceId]);
        $project = $stmt->fetch();
        if (!is_array($project)) {
            throw new HttpException(404, 'project_not_found', 'Project not found in workspace.');
        }

        $propertyUri = trim((string) ($project['gsc_property_uri'] ?? ''));
        $encrypted = trim((string) ($project['gsc_oauth_tokens_enc'] ?? ''));
        if ($propertyUri === '' || $encrypted === '') {
            throw new HttpException(422, 'gsc_not_connected', 'Project does not have GSC property URI and encrypted credentials configured.');
        }

        $credJson = $this->crypto->decrypt($encrypted);
        $creds = json_decode($credJson, true);
        if (!is_array($creds)) {
            throw new HttpException(500, 'gsc_credential_corrupt', 'Decrypted GSC credential payload is invalid.');
        }

        $accessToken = $this->resolveAccessTokenFromCredentials($creds);
        $end = $endDate ?? gmdate('Y-m-d', time() - 86400);
        $start = $startDate ?? gmdate('Y-m-d', time() - (30 * 86400));

        $rows = $this->querySearchAnalytics($propertyUri, $accessToken, $start, $end);
        $synced = $this->upsertSnapshots($workspaceId, $projectId, $rows, 'gsc_api');

        $this->logger?->info('GSC project sync completed', [
            'projectId' => $projectId,
            'syncedRows' => $synced,
            'startDate' => $start,
            'endDate' => $end,
        ]);

        return [
            'projectId' => $projectId,
            'propertyUri' => $propertyUri,
            'syncedRows' => $synced,
            'startDate' => $start,
            'endDate' => $end,
        ];
    }

    /**
     * Upserts normalized GSC rows (supports both API rows and CSV import retention rows).
     *
     * @param list<array{snapshotDate: string, pageUrl: string, queryText: string, clicks: int, impressions: int, ctr: float, avgPosition: float}> $rows
     */
    public function upsertSnapshots(string $workspaceId, string $projectId, array $rows, string $source = 'gsc_api'): int
    {
        if ($rows === []) {
            return 0;
        }
        $now = gmdate('Y-m-d H:i:s');
        $count = 0;

        $checkStmt = $this->pdo->prepare(
            'SELECT id FROM gsc_page_query_snapshots
             WHERE project_id = :project_id
               AND snapshot_date = :snapshot_date
               AND page_url_hash = :page_url_hash
               AND query_hash = :query_hash
             LIMIT 1'
        );
        $updStmt = $this->pdo->prepare(
            'UPDATE gsc_page_query_snapshots
             SET clicks = :clicks,
                 impressions = :impressions,
                 ctr = :ctr,
                 avg_position = :avg_position,
                 source = :source,
                 synced_at = :synced_at
             WHERE id = :id AND workspace_id = :workspace_id'
        );
        $insStmt = $this->pdo->prepare(
            'INSERT INTO gsc_page_query_snapshots (
                id, workspace_id, project_id, snapshot_date, page_url, page_url_hash,
                query_text, query_hash, clicks, impressions, ctr, avg_position, source, synced_at
             ) VALUES (
                :id, :workspace_id, :project_id, :snapshot_date, :page_url, :page_url_hash,
                :query_text, :query_hash, :clicks, :impressions, :ctr, :avg_position, :source, :synced_at
             )'
        );

        foreach ($rows as $row) {
            $pageUrl = substr(trim($row['pageUrl']), 0, 2048);
            $queryText = substr(trim($row['queryText']), 0, 512);
            $pageHash = hash('sha256', $pageUrl);
            $queryHash = hash('sha256', strtolower($queryText));
            $date = substr($row['snapshotDate'], 0, 10);

            $checkStmt->execute([
                'project_id' => $projectId,
                'snapshot_date' => $date,
                'page_url_hash' => $pageHash,
                'query_hash' => $queryHash,
            ]);
            $existingId = $checkStmt->fetchColumn();

            if (is_string($existingId) && $existingId !== '') {
                $updStmt->execute([
                    'clicks' => (int) $row['clicks'],
                    'impressions' => (int) $row['impressions'],
                    'ctr' => (float) $row['ctr'],
                    'avg_position' => (float) $row['avgPosition'],
                    'source' => $source,
                    'synced_at' => $now,
                    'id' => $existingId,
                    'workspace_id' => $workspaceId,
                ]);
            } else {
                $insStmt->execute([
                    'id' => Uuid::v4(),
                    'workspace_id' => $workspaceId,
                    'project_id' => $projectId,
                    'snapshot_date' => $date,
                    'page_url' => $pageUrl,
                    'page_url_hash' => $pageHash,
                    'query_text' => $queryText,
                    'query_hash' => $queryHash,
                    'clicks' => (int) $row['clicks'],
                    'impressions' => (int) $row['impressions'],
                    'ctr' => (float) $row['ctr'],
                    'avg_position' => (float) $row['avgPosition'],
                    'source' => $source,
                    'synced_at' => $now,
                ]);
            }
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $creds
     */
    private function resolveAccessTokenFromCredentials(array $creds): string
    {
        if (isset($creds['access_token']) && is_string($creds['access_token']) && trim($creds['access_token']) !== '') {
            return trim($creds['access_token']);
        }
        $sa = is_array($creds['serviceAccount'] ?? null) ? $creds['serviceAccount'] : $creds;
        if (!empty($sa['client_email']) && !empty($sa['private_key'])) {
            return $this->fetchServiceAccountAccessToken(
                (string) $sa['client_email'],
                (string) $sa['private_key'],
                (string) ($sa['token_uri'] ?? self::TOKEN_ENDPOINT)
            );
        }
        $refreshToken = (string) ($creds['refreshToken'] ?? $creds['refresh_token'] ?? '');
        if ($refreshToken !== '') {
            return $this->exchangeRefreshToken($refreshToken);
        }
        throw new HttpException(422, 'gsc_credential_invalid', 'GSC credentials must contain serviceAccount (client_email + private_key) or OAuth refreshToken.');
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function postForm(string $url, array $fields): array
    {
        $encoded = http_build_query($fields);
        if ($this->transport !== null) {
            return ($this->transport)('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $encoded);
        }
        return $this->executeCurlJson($url, 'POST', ['Content-Type: application/x-www-form-urlencoded'], $encoded);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $payload, string $bearerToken): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}';
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $bearerToken,
        ];
        if ($this->transport !== null) {
            return ($this->transport)('POST', $url, $headers, $body);
        }
        return $this->executeCurlJson($url, 'POST', $headers, $body);
    }

    /**
     * @param list<string> $headers
     * @return array<string, mixed>
     */
    private function executeCurlJson(string $url, string $method, array $headers, string $body): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for GSC API.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        \App\Core\Tls::apply($ch);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            throw new HttpException(502, 'gsc_network_error', 'GSC API request failed: ' . $err);
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new HttpException(502, 'gsc_invalid_response', "GSC returned non-JSON HTTP {$status}.");
        }
        if ($status >= 400) {
            $msg = (string) ($decoded['error_description'] ?? $decoded['error']['message'] ?? "GSC HTTP {$status}");
            throw new HttpException(502, 'gsc_api_error', $msg);
        }
        return $decoded;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $rem = strlen($data) % 4;
        if ($rem > 0) {
            $data .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
