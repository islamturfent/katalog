<?php
declare(strict_types=1);

namespace CatalogMatch\Api;

use CatalogMatch\Database;
use PDO;

class Auth
{
    /**
     * Validate X-API-Key or Bearer token and enforce monthly credit quota.
     *
     * @return array{ok: bool, status?: int, error?: string, key?: array}
     */
    public static function authenticate(int $creditsRequired = 1): array
    {
        $apiKey = self::extractApiKey();
        if ($apiKey === '') {
            return [
                'ok'     => false,
                'status' => 401,
                'error'  => 'API anahtari eksik. X-API-Key header veya Authorization: Bearer <key> gonderin.',
            ];
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM api_keys WHERE api_key = :k LIMIT 1');
        $stmt->execute([':k' => $apiKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || (int)$row['is_active'] !== 1) {
            return [
                'ok'     => false,
                'status' => 401,
                'error'  => 'Gecersiz veya pasif API anahtari.',
            ];
        }

        $used = (int)$row['used_credits'];
        $quota = (int)$row['monthly_quota'];
        if (($used + $creditsRequired) > $quota) {
            return [
                'ok'     => false,
                'status' => 429,
                'error'  => "Aylik API kredi kotaniz doldu ({$used}/{$quota}). Paketinizi yukseltin.",
            ];
        }

        return ['ok' => true, 'key' => $row];
    }

    public static function recordUsage(
        ?int $apiKeyId,
        string $endpoint,
        string $method,
        string $mode,
        int $itemsCount,
        int $creditsUsed,
        int $latencyMs,
        int $statusCode = 200
    ): void {
        $pdo = Database::pdo();

        if ($apiKeyId !== null && $creditsUsed > 0) {
            $upd = $pdo->prepare(
                'UPDATE api_keys SET used_credits = used_credits + :c, last_used_at = NOW() WHERE id = :id'
            );
            $upd->execute([':c' => $creditsUsed, ':id' => $apiKeyId]);
        }

        $log = $pdo->prepare(
            'INSERT INTO api_usage_logs (api_key_id, endpoint, method, mode, items_count, credits_used, latency_ms, status_code)
             VALUES (:kid, :ep, :m, :mode, :items, :cred, :lat, :sc)'
        );
        $log->execute([
            ':kid'   => $apiKeyId,
            ':ep'    => $endpoint,
            ':m'     => $method,
            ':mode'  => $mode,
            ':items' => $itemsCount,
            ':cred'  => $creditsUsed,
            ':lat'   => $latencyMs,
            ':sc'    => $statusCode,
        ]);
    }

    public static function extractApiKey(): string
    {
        if (!empty($_SERVER['HTTP_X_API_KEY'])) {
            return trim((string)$_SERVER['HTTP_X_API_KEY']);
        }
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m)) {
            return trim($m[1]);
        }
        if (!empty($_GET['api_key'])) {
            return trim((string)$_GET['api_key']);
        }
        return '';
    }
}
