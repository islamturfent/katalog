<?php
declare(strict_types=1);

namespace CatalogMatch\Integrations;

use CatalogMatch\Database;
use PDO;

/**
 * Signed Webhook Dispatcher (HMAC-SHA256) with delivery logs and local loopback testing support.
 */
class WebhookDispatcher
{
    public const AVAILABLE_EVENTS = [
        'match.completed',
        'batch.completed',
        'erp.synced',
        'feedback.confirmed',
        'webhook.test',
    ];

    public static function listWebhooks(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query('SELECT * FROM webhooks ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['is_active'] = (int)$r['is_active'] === 1;
            $r['events'] = json_decode((string)$r['events_json'], true) ?: [];
            unset($r['events_json']);
        }
        unset($r);
        return $rows;
    }

    public static function createWebhook(string $name, string $url, array $events, ?string $secret = null): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Gecerli bir Webhook URL girin (http:// veya https://).');
        }
        $cleanEvents = array_values(array_intersect($events, self::AVAILABLE_EVENTS));
        if (empty($cleanEvents)) {
            $cleanEvents = ['batch.completed', 'erp.synced'];
        }
        $sec = $secret && trim($secret) !== '' ? trim($secret) : ('whsec_' . bin2hex(random_bytes(16)));

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO webhooks (name, url, secret, events_json, is_active) VALUES (:n, :u, :s, :e, 1)'
        );
        $stmt->execute([
            ':n' => $name,
            ':u' => $url,
            ':s' => $sec,
            ':e' => json_encode($cleanEvents),
        ]);

        return [
            'id'        => (int)$pdo->lastInsertId(),
            'name'      => $name,
            'url'       => $url,
            'secret'    => $sec,
            'events'    => $cleanEvents,
            'is_active' => true,
        ];
    }

    public static function deleteWebhook(int $id): bool
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('DELETE FROM webhooks WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    public static function listDeliveries(int $limit = 30): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT d.id, d.webhook_id, w.name AS webhook_name, w.url AS webhook_url,
                    d.event_name, d.signature, d.http_status, d.response_body, d.latency_ms, d.success, d.created_at
             FROM webhook_deliveries d
             JOIN webhooks w ON w.id = d.webhook_id
             ORDER BY d.id DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Dispatch an event to all subscribed active webhooks.
     */
    public static function dispatch(string $eventName, array $data): array
    {
        $pdo = Database::pdo();
        $hooks = $pdo->query('SELECT * FROM webhooks WHERE is_active = 1')->fetchAll(PDO::FETCH_ASSOC);
        $results = [];

        foreach ($hooks as $hook) {
            $events = json_decode((string)$hook['events_json'], true) ?: [];
            if ($eventName !== 'webhook.test' && !in_array($eventName, $events, true) && !in_array('*', $events, true)) {
                continue;
            }
            $results[] = self::deliverSingle($hook, $eventName, $data);
        }

        return $results;
    }

    public static function sendTestPing(int $webhookId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM webhooks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $webhookId]);
        $hook = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$hook) {
            throw new \RuntimeException('Webhook bulunamadi.');
        }

        return self::deliverSingle($hook, 'webhook.test', [
            'message'   => 'CatalogMatch B2B API imzali webhook test bildirimi.',
            'sample'    => [
                'raw_title'  => 'DX51D Z100 1 mm',
                'matched'    => 'SAC-GLV-100-1020',
                'confidence' => 0.92,
            ],
            'timestamp' => date('c'),
        ]);
    }

    public static function signPayload(string $rawBody, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $rawBody, $secret);
    }

    private static function deliverSingle(array $hook, string $eventName, array $data): array
    {
        $deliveryId = bin2hex(random_bytes(8));
        $envelope = [
            'delivery_id' => $deliveryId,
            'event'       => $eventName,
            'sent_at'     => date('c'),
            'data'        => $data,
        ];
        $rawBody = json_encode($envelope, JSON_UNESCAPED_UNICODE);
        $signature = self::signPayload((string)$rawBody, (string)$hook['secret']);

        $start = microtime(true);
        $ch = curl_init((string)$hook['url']);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS     => $rawBody,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'User-Agent: CatalogMatch-Webhook/1.0',
                'X-CatalogMatch-Event: ' . $eventName,
                'X-CatalogMatch-Delivery: ' . $deliveryId,
                'X-CatalogMatch-Signature: ' . $signature,
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $latencyMs = (int)round((microtime(true) - $start) * 1000);
        $success = ($response !== false && $httpCode >= 200 && $httpCode < 300);
        $respBody = $response !== false ? mb_substr((string)$response, 0, 500) : ('cURL Error: ' . $curlErr);

        $pdo = Database::pdo();
        $ins = $pdo->prepare(
            'INSERT INTO webhook_deliveries
              (webhook_id, event_name, payload_json, signature, http_status, response_body, latency_ms, success)
             VALUES (:wid, :ev, :pl, :sig, :st, :rb, :lat, :ok)'
        );
        $ins->execute([
            ':wid' => (int)$hook['id'],
            ':ev'  => $eventName,
            ':pl'  => $rawBody,
            ':sig' => $signature,
            ':st'  => $httpCode > 0 ? $httpCode : null,
            ':rb'  => $respBody,
            ':lat' => $latencyMs,
            ':ok'  => $success ? 1 : 0,
        ]);

        return [
            'webhook_id'  => (int)$hook['id'],
            'url'         => $hook['url'],
            'event'       => $eventName,
            'signature'   => $signature,
            'http_status' => $httpCode,
            'latency_ms'  => $latencyMs,
            'success'     => $success,
            'response'    => $respBody,
        ];
    }
}
