<?php

declare(strict_types=1);

namespace App\Core;

final class Tls
{
    public static function caBundle(): ?string
    {
        $candidates = [
            ini_get('curl.cainfo'),
            ini_get('openssl.cafile'),
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'cacert.pem',
        ];
        foreach ($candidates as $path) {
            if (is_string($path) && $path !== '' && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    public static function apply(\CurlHandle $handle): void
    {
        $bundle = self::caBundle();
        if ($bundle !== null) {
            curl_setopt($handle, CURLOPT_CAINFO, $bundle);
        }
    }
}
