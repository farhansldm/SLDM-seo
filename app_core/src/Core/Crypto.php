<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const TAG_BYTES = 16;

    private string $key;

    public function __construct(string $masterKey)
    {
        if (trim($masterKey) === '') {
            throw new RuntimeException('APP_MASTER_KEY must not be empty');
        }
        $decoded = base64_decode($masterKey, true);
        if ($decoded !== false && strlen($decoded) === 32) {
            $this->key = $decoded;
        } else {
            $this->key = hash('sha256', $masterKey, true);
        }
    }

    public function encrypt(string $plaintext): string
    {
        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        if ($ivLen === false || $ivLen < 12) {
            throw new RuntimeException('Invalid AES-GCM IV length');
        }
        $iv = random_bytes($ivLen);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_BYTES
        );
        if ($ciphertext === false || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Encryption failed');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $encoded): string
    {
        if (!str_starts_with($encoded, 'v1:')) {
            throw new RuntimeException('Unsupported ciphertext format');
        }
        $raw = base64_decode(substr($encoded, 3), true);
        $ivLen = (int) openssl_cipher_iv_length(self::CIPHER);
        if ($raw === false || strlen($raw) <= $ivLen + self::TAG_BYTES) {
            throw new RuntimeException('Corrupted encrypted payload');
        }
        $iv = substr($raw, 0, $ivLen);
        $tag = substr($raw, $ivLen, self::TAG_BYTES);
        $ciphertext = substr($raw, $ivLen + self::TAG_BYTES);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );
        if ($plaintext === false) {
            throw new RuntimeException('Ciphertext authentication failed');
        }
        return $plaintext;
    }
}
