<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\HttpException;
use App\Core\Uuid;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

final class JwtService
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 900,
    ) {
        if (strlen($this->secret) < 16) {
            throw new \InvalidArgumentException('JWT_SECRET must be at least 16 characters.');
        }
    }

    public function ttlSeconds(): int
    {
        return $this->ttlSeconds;
    }

    public function issue(WorkspaceContext $context, ?int $nowTs = null): string
    {
        $now = $nowTs ?? time();
        $payload = [
            'iss' => 'sldm-seo',
            'sub' => $context->userId,
            'wid' => $context->workspaceId,
            'role' => $context->role,
            'jti' => Uuid::v4(),
            'iat' => $now,
            'exp' => $now + $this->ttlSeconds,
        ];

        if (class_exists(JWT::class)) {
            return JWT::encode($payload, $this->secret, 'HS256');
        }

        $headerB64 = $this->base64UrlEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
        $payloadB64 = $this->base64UrlEncode((string) json_encode($payload));
        $sig = hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $this->secret, true);
        return $headerB64 . '.' . $payloadB64 . '.' . $this->base64UrlEncode($sig);
    }

    /**
     * @return array{sub: string, wid: string, role: string, jti: string, iat: int, exp: int}
     */
    public function verify(string $token): array
    {
        try {
            if (class_exists(JWT::class) && class_exists(Key::class)) {
                $decoded = (array) JWT::decode($token, new Key($this->secret, 'HS256'));
            } else {
                $decoded = $this->verifyFallback($token);
            }
        } catch (HttpException $e) {
            throw $e;
        } catch (Throwable) {
            throw new HttpException(401, 'invalid_token', 'Access token is invalid or expired.');
        }

        $sub = (string) ($decoded['sub'] ?? '');
        $wid = (string) ($decoded['wid'] ?? '');
        $role = (string) ($decoded['role'] ?? '');
        $exp = (int) ($decoded['exp'] ?? 0);

        if ($sub === '' || $wid === '' || !in_array($role, WorkspaceContext::VALID_ROLES, true)) {
            throw new HttpException(401, 'invalid_token', 'Access token claims are incomplete.');
        }
        if ($exp < time()) {
            throw new HttpException(401, 'token_expired', 'Access token has expired.');
        }

        return [
            'sub' => $sub,
            'wid' => $wid,
            'role' => $role,
            'jti' => (string) ($decoded['jti'] ?? ''),
            'iat' => (int) ($decoded['iat'] ?? 0),
            'exp' => $exp,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyFallback(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new HttpException(401, 'invalid_token', 'Malformed JWT format.');
        }
        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode($this->base64UrlDecode($headerB64), true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            throw new HttpException(401, 'invalid_token', 'Unsupported JWT algorithm.');
        }
        $expectedSig = hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $this->secret, true);
        $actualSig = $this->base64UrlDecode($sigB64);
        if (!hash_equals($expectedSig, $actualSig)) {
            throw new HttpException(401, 'invalid_token', 'Invalid JWT signature.');
        }
        $payload = json_decode($this->base64UrlDecode($payloadB64), true);
        if (!is_array($payload)) {
            throw new HttpException(401, 'invalid_token', 'Malformed JWT payload.');
        }
        return $payload;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded !== false ? $decoded : '';
    }
}
