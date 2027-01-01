<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher;

use CatalogMatch\Database;
use PDO;

/**
 * Vector Embedding Service with persistent MySQL cache (`embedding_cache`).
 * - Default mode: Zero-cost deterministic 128-dim L2-normalized local feature-hashed dense vector
 *   (combines canonical domain tokens + character trigrams + structured spec tags).
 * - Cloud mode (when configured): Google Gemini (`text-embedding-004`) or OpenAI (`text-embedding-3-small`)
 *   with automatic SHA-256 caching so repeated queries never incur duplicate API calls.
 */
class EmbeddingService
{
    private const LOCAL_DIM = 128;

    private PDO $pdo;
    private array $settings;

    public function __construct(?PDO $pdo = null, ?array $settings = null)
    {
        $this->pdo = $pdo ?? Database::pdo();
        $this->settings = $settings ?? Database::getSettings();
    }

    /**
     * Resolve active embedding provider & model.
     *
     * @return array{provider: string, model: string}
     */
    public function activeProvider(): array
    {
        $mode = (string)($this->settings['embedding_provider'] ?? 'local_hash');
        $apiKey = trim((string)($this->settings['ai_api_key'] ?? ''));

        if ($mode === 'gemini' && $apiKey !== '') {
            return ['provider' => 'gemini', 'model' => 'text-embedding-004'];
        }
        if ($mode === 'openai' && $apiKey !== '') {
            return ['provider' => 'openai', 'model' => 'text-embedding-3-small'];
        }

        return ['provider' => 'local_hash', 'model' => 'hash-v1-128d'];
    }

    /**
     * Return L2-normalized dense vector for text, backed by MySQL `embedding_cache`.
     *
     * @return array{vector: float[], cache_hit: bool, provider: string, model: string, dimensions: int}
     */
    public function embed(string $text, array $extractedSpecs = []): array
    {
        $active = $this->activeProvider();
        $enriched = $this->buildEmbeddingText($text, $extractedSpecs);
        $hash = hash('sha256', $enriched);

        // 1. Check MySQL embedding_cache
        $stmt = $this->pdo->prepare(
            'SELECT id, vector_json, dimensions FROM embedding_cache
             WHERE text_hash = :h AND provider = :p AND model = :m LIMIT 1'
        );
        $stmt->execute([
            ':h' => $hash,
            ':p' => $active['provider'],
            ':m' => $active['model'],
        ]);
        $cached = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($cached) {
            $this->pdo->prepare(
                'UPDATE embedding_cache SET hit_count = hit_count + 1, last_hit_at = NOW() WHERE id = :id'
            )->execute([':id' => (int)$cached['id']]);

            $vec = json_decode((string)$cached['vector_json'], true);
            if (is_array($vec) && !empty($vec)) {
                return [
                    'vector'     => $vec,
                    'cache_hit'  => true,
                    'provider'   => $active['provider'],
                    'model'      => $active['model'],
                    'dimensions' => count($vec),
                ];
            }
        }

        // 2. Compute vector (cloud with graceful fallback to local_hash)
        $providerUsed = $active['provider'];
        $modelUsed = $active['model'];
        $vector = null;

        if ($active['provider'] === 'gemini') {
            $vector = $this->callGeminiEmbedding($enriched, $active['model']);
        } elseif ($active['provider'] === 'openai') {
            $vector = $this->callOpenAiEmbedding($enriched, $active['model']);
        }

        if (!is_array($vector) || empty($vector)) {
            $providerUsed = 'local_hash';
            $modelUsed = 'hash-v1-128d';
            $vector = self::computeLocalHashVector($enriched, $extractedSpecs);
        }

        // 3. Persist to embedding_cache
        $ins = $this->pdo->prepare(
            'INSERT INTO embedding_cache (text_hash, normalized_text, provider, model, dimensions, vector_json, hit_count)
             VALUES (:h, :txt, :p, :m, :dim, :vec, 0)
             ON DUPLICATE KEY UPDATE vector_json = VALUES(vector_json), dimensions = VALUES(dimensions)'
        );
        $ins->execute([
            ':h'   => $hash,
            ':txt' => mb_substr($enriched, 0, 250),
            ':p'   => $providerUsed,
            ':m'   => $modelUsed,
            ':dim' => count($vector),
            ':vec' => json_encode($vector),
        ]);

        return [
            'vector'     => $vector,
            'cache_hit'  => false,
            'provider'   => $providerUsed,
            'model'      => $modelUsed,
            'dimensions' => count($vector),
        ];
    }

    /**
     * Reindex all master_products with fresh embeddings and store on the row + cache.
     */
    public function reindexAllMasterProducts(): array
    {
        $start = microtime(true);
        $rows = $this->pdo->query(
            'SELECT id, title, description, attributes_json FROM master_products ORDER BY id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);

        $upd = $this->pdo->prepare(
            'UPDATE master_products
             SET embedding_json = :vec, embedding_provider = :p, embedding_model = :m
             WHERE id = :id'
        );

        $indexed = 0;
        $cacheHits = 0;
        $providerUsed = 'local_hash';
        $modelUsed = 'hash-v1-128d';
        $dims = self::LOCAL_DIM;

        foreach ($rows as $row) {
            $attrs = $row['attributes_json'] ? json_decode((string)$row['attributes_json'], true) : [];
            if (!is_array($attrs)) {
                $attrs = AttributeExtractor::extract((string)$row['title'], (string)$row['description']);
            }
            $res = $this->embed($row['title'] . ' ' . (string)$row['description'], $attrs);
            $upd->execute([
                ':vec' => json_encode($res['vector']),
                ':p'   => $res['provider'],
                ':m'   => $res['model'],
                ':id'  => (int)$row['id'],
            ]);
            $indexed++;
            if ($res['cache_hit']) {
                $cacheHits++;
            }
            $providerUsed = $res['provider'];
            $modelUsed = $res['model'];
            $dims = $res['dimensions'];
        }

        return [
            'indexed_products' => $indexed,
            'cache_hits'       => $cacheHits,
            'provider'         => $providerUsed,
            'model'            => $modelUsed,
            'dimensions'       => $dims,
            'latency_ms'       => (int)round((microtime(true) - $start) * 1000),
        ];
    }

    public function getCacheStats(): array
    {
        $cacheRow = $this->pdo->query(
            'SELECT COUNT(*) AS entries,
                    COALESCE(SUM(hit_count), 0) AS total_hits,
                    COALESCE(MAX(dimensions), 128) AS dimensions
             FROM embedding_cache'
        )->fetch(PDO::FETCH_ASSOC);

        $indexedMasters = (int)$this->pdo->query(
            'SELECT COUNT(*) FROM master_products WHERE embedding_json IS NOT NULL'
        )->fetchColumn();
        $totalMasters = (int)$this->pdo->query('SELECT COUNT(*) FROM master_products')->fetchColumn();

        $active = $this->activeProvider();
        return [
            'active_provider'  => $active['provider'],
            'active_model'     => $active['model'],
            'cache_entries'    => (int)($cacheRow['entries'] ?? 0),
            'total_cache_hits' => (int)($cacheRow['total_hits'] ?? 0),
            'dimensions'       => (int)($cacheRow['dimensions'] ?? self::LOCAL_DIM),
            'indexed_masters'  => $indexedMasters,
            'total_masters'    => $totalMasters,
        ];
    }

    public function clearCache(): int
    {
        $count = (int)$this->pdo->query('SELECT COUNT(*) FROM embedding_cache')->fetchColumn();
        $this->pdo->exec('TRUNCATE TABLE embedding_cache');
        return $count;
    }

    /**
     * Cosine similarity between two L2-normalized vectors of matching length.
     */
    public static function cosineSimilarity(array $a, array $b): float
    {
        $len = count($a);
        if ($len === 0 || $len !== count($b)) {
            return 0.0;
        }
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $len; $i++) {
            $av = (float)$a[$i];
            $bv = (float)$b[$i];
            $dot += $av * $bv;
            $normA += $av * $av;
            $normB += $bv * $bv;
        }
        if ($normA <= 0.0 || $normB <= 0.0) {
            return 0.0;
        }
        $sim = $dot / (sqrt($normA) * sqrt($normB));
        return max(0.0, min(1.0, $sim));
    }

    /**
     * Deterministic signed feature-hashing dense vector (128 dimensions, L2 normalized).
     * Projects canonical tokens (weight 2.2), structured specs (weight 3.0), and char trigrams (weight 0.8).
     *
     * @return float[]
     */
    public static function computeLocalHashVector(string $text, array $specs = []): array
    {
        $dim = self::LOCAL_DIM;
        $vec = array_fill(0, $dim, 0.0);

        $tokens = Normalizer::tokenize($text);
        foreach ($tokens as $tok) {
            self::accumulateHash($vec, 'tok:' . $tok, 2.2, $dim);
        }

        foreach ($specs as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            self::accumulateHash($vec, 'spec:' . $k . '=' . strtolower((string)$v), 3.0, $dim);
        }

        $trigrams = Normalizer::trigrams($text);
        foreach ($trigrams as $tri) {
            self::accumulateHash($vec, 'tri:' . $tri, 0.8, $dim);
        }

        // L2 normalize
        $sumSq = 0.0;
        for ($i = 0; $i < $dim; $i++) {
            $sumSq += $vec[$i] * $vec[$i];
        }
        $norm = $sumSq > 0.0 ? sqrt($sumSq) : 1.0;
        for ($i = 0; $i < $dim; $i++) {
            $vec[$i] = round($vec[$i] / $norm, 5);
        }

        return $vec;
    }

    private static function accumulateHash(array &$vec, string $feature, float $weight, int $dim): void
    {
        $h1 = crc32($feature);
        $idx = (int)(sprintf('%u', $h1) % $dim);
        $sign = ((crc32('sign:' . $feature) & 1) === 0) ? 1.0 : -1.0;
        $vec[$idx] += $sign * $weight;
    }

    private function buildEmbeddingText(string $text, array $specs): string
    {
        $norm = Normalizer::normalizeText($text);
        if (empty($specs)) {
            return $norm;
        }
        ksort($specs);
        $pairs = [];
        foreach ($specs as $k => $v) {
            $pairs[] = "{$k}:{$v}";
        }
        return trim($norm . ' | ' . implode(' ', $pairs));
    }

    private function callGeminiEmbedding(string $text, string $model): ?array
    {
        $apiKey = trim((string)($this->settings['ai_api_key'] ?? ''));
        if ($apiKey === '') {
            return null;
        }
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:embedContent?key=" . urlencode($apiKey);
        $payload = [
            'model'   => "models/{$model}",
            'content' => ['parts' => [['text' => $text]]],
        ];
        $resp = $this->postJson($url, $payload, []);
        $vals = $resp['embedding']['values'] ?? null;
        return is_array($vals) ? array_map('floatval', $vals) : null;
    }

    private function callOpenAiEmbedding(string $text, string $model): ?array
    {
        $apiKey = trim((string)($this->settings['ai_api_key'] ?? ''));
        if ($apiKey === '') {
            return null;
        }
        $baseUrl = rtrim((string)($this->settings['ai_base_url'] ?: 'https://api.openai.com/v1'), '/');
        $url = $baseUrl . '/embeddings';
        $payload = ['model' => $model, 'input' => $text];
        $resp = $this->postJson($url, $payload, ['Authorization: Bearer ' . $apiKey]);
        $vals = $resp['data'][0]['embedding'] ?? null;
        return is_array($vals) ? array_map('floatval', $vals) : null;
    }

    private function postJson(string $url, array $payload, array $extraHeaders): ?array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $extraHeaders),
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($raw === false || $code >= 400) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
