<?php

declare(strict_types=1);

namespace App\LearningAgent;

use App\Core\HttpException;
use App\Core\Logger;
use RuntimeException;

final class EmbeddingClient
{
    /** @var callable|null */
    private $transport;

    public function __construct(
        private readonly string $provider = 'gemini',
        private readonly string $apiKey = '',
        private readonly string $model = 'gemini-embedding-001',
        private readonly int $timeoutSeconds = 20,
        ?callable $transport = null,
        private readonly ?Logger $logger = null,
    ) {
        $this->transport = $transport;
    }

    /**
     * Generates a normalized float vector for input text via Gemini text-embedding-004
     * or OpenAI text-embedding-3-small. Returns [] when API key is unset so callers
     * can safely fall back to lexical matching without guessing metrics.
     *
     * @return list<float>
     */
    public function embed(string $text): array
    {
        $clean = trim($text);
        if ($clean === '') {
            return [];
        }

        if ($this->transport === null && trim($this->apiKey) === '') {
            return [];
        }

        $prov = strtolower(trim($this->provider));
        if ($prov === 'openai') {
            $vec = $this->embedOpenAi($clean);
        } else {
            $vec = $this->embedGemini($clean);
        }

        return $this->normalizeVector($vec);
    }

    /**
     * Packs float32 array cleanly into IEEE-754 little-endian binary BLOB bytes.
     *
     * @param list<float> $vector
     */
    public function packVector(array $vector): string
    {
        if ($vector === []) {
            return '';
        }
        return pack('f*', ...$vector);
    }

    /**
     * Unpacks binary float32 BLOB back into float list cleanly.
     *
     * @return list<float>
     */
    public function unpackVector(string $blob): array
    {
        $len = strlen($blob);
        if ($len === 0 || ($len % 4) !== 0) {
            return [];
        }
        $unpacked = unpack('f*', $blob);
        if (!is_array($unpacked)) {
            return [];
        }
        return array_values(array_map('floatval', $unpacked));
    }

    /**
     * Computes Cosine Similarity in [0.0, 1.0] (or [-1.0, 1.0]) enforcing exact dimension equality.
     *
     * @param list<float> $a
     * @param list<float> $b
     */
    public function cosineSimilarity(array $a, array $b): float
    {
        $countA = count($a);
        if ($countA === 0 || $countA !== count($b)) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $countA; $i++) {
            $va = (float) $a[$i];
            $vb = (float) $b[$i];
            $dot += $va * $vb;
            $normA += $va * $va;
            $normB += $vb * $vb;
        }

        $denom = sqrt($normA) * sqrt($normB);
        if ($denom <= 1e-12) {
            return 0.0;
        }
        return round($dot / $denom, 6);
    }

    /**
     * @param list<float> $vec
     * @return list<float>
     */
    public function normalizeVector(array $vec): array
    {
        if ($vec === []) {
            return [];
        }
        $sq = 0.0;
        foreach ($vec as $v) {
            $f = (float) $v;
            $sq += $f * $f;
        }
        $norm = sqrt($sq);
        if ($norm <= 1e-12) {
            return array_values(array_map(static fn ($x): float => (float) $x, $vec));
        }
        return array_values(array_map(static fn ($x): float => (float) $x / $norm, $vec));
    }

    /**
     * @return list<float>
     */
    private function embedGemini(string $text): array
    {
        $modelName = trim($this->model) !== '' ? trim($this->model) : 'text-embedding-004';
        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:embedContent?key=%s',
            rawurlencode($modelName),
            rawurlencode($this->apiKey)
        );
        $payload = [
            'model' => 'models/' . $modelName,
            'content' => [
                'parts' => [['text' => substr($text, 0, 8000)]],
            ],
        ];
        $headers = ['Content-Type: application/json'];
        $raw = $this->transport !== null
            ? ($this->transport)('gemini', $url, $headers, $payload)
            : $this->postJson($url, $headers, $payload);

        $values = $raw['embedding']['values'] ?? null;
        if (!is_array($values)) {
            throw new HttpException(502, 'embedding_api_error', 'Gemini embedContent did not return embedding.values.');
        }
        return array_values(array_map('floatval', $values));
    }

    /**
     * @return list<float>
     */
    private function embedOpenAi(string $text): array
    {
        $modelName = trim($this->model) !== '' ? trim($this->model) : 'text-embedding-3-small';
        $url = 'https://api.openai.com/v1/embeddings';
        $payload = [
            'model' => $modelName,
            'input' => substr($text, 0, 8000),
        ];
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->apiKey,
        ];
        $raw = $this->transport !== null
            ? ($this->transport)('openai', $url, $headers, $payload)
            : $this->postJson($url, $headers, $payload);

        $values = $raw['data'][0]['embedding'] ?? null;
        if (!is_array($values)) {
            throw new HttpException(502, 'embedding_api_error', 'OpenAI embeddings did not return data[0].embedding.');
        }
        return array_values(array_map('floatval', $values));
    }

    /**
     * @param list<string> $headers
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function postJson(string $url, array $headers, array $payload): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for embedding API.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => max(5, $this->timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        \App\Core\Tls::apply($ch);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if (!is_string($raw)) {
            $this->logger?->warning('Embedding API network failure', ['error' => $err]);
            throw new HttpException(502, 'embedding_network_error', 'Embedding request failed.');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || $status >= 400) {
            $msg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? "HTTP {$status}") : "HTTP {$status}";
            throw new HttpException(502, 'embedding_api_error', "Embedding request failed: {$msg}");
        }
        return $decoded;
    }
}
