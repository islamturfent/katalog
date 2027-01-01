<?php
declare(strict_types=1);

namespace CatalogMatch\Api;

use CatalogMatch\Database;
use CatalogMatch\Integrations\ErpAdapter;
use CatalogMatch\Integrations\WebhookDispatcher;
use CatalogMatch\Matcher\AiProvider;
use CatalogMatch\Matcher\AttributeExtractor;
use CatalogMatch\Matcher\EmbeddingService;
use CatalogMatch\Matcher\HybridMatcher;
use CatalogMatch\Matcher\Normalizer;
use CatalogMatch\Matcher\Verticals\VerticalRegistry;
use PDO;

class Router
{
    public static function dispatch(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, X-API-Key, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');

        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'OPTIONS') {
            http_response_code(204);
            exit;
        }

        $route = self::resolveRoute();

        try {
            // Public endpoints (health + local signed webhook test sink)
            if ($method === 'GET' && ($route === '/v1/health' || $route === '/health' || $route === '/')) {
                self::handleHealth();
                return;
            }
            if ($method === 'POST' && $route === '/v1/webhooks/sink') {
                self::handleWebhookSink();
                return;
            }

            // All other endpoints require a valid API key
            $body = self::readJsonBody();

            // Estimate credit cost for batch
            $estimatedCredits = 1;
            if ($route === '/v1/match/batch') {
                $items = $body['items'] ?? [];
                $estimatedCredits = is_array($items) ? max(1, count($items)) : 1;
            } elseif (
                in_array($route, [
                    '/v1/usage', '/v1/api-keys', '/v1/settings', '/v1/master-products',
                    '/v1/supplier-items', '/v1/verticals', '/v1/embeddings/stats',
                    '/v1/webhooks', '/v1/erp/sample',
                ], true) && $method === 'GET'
            ) {
                $estimatedCredits = 0;
            }

            $auth = Auth::authenticate($estimatedCredits);
            if (!$auth['ok']) {
                self::json(['ok' => false, 'error' => $auth['error']], $auth['status'] ?? 401);
                return;
            }
            $apiKey = $auth['key'];
            $apiKeyId = (int)$apiKey['id'];

            // Route matching
            if ($method === 'POST' && $route === '/v1/match') {
                self::handleMatch($body, $apiKeyId);
            } elseif ($method === 'POST' && $route === '/v1/match/batch') {
                self::handleBatchMatch($body, $apiKeyId);
            } elseif ($method === 'POST' && $route === '/v1/extract') {
                self::handleExtract($body, $apiKeyId);
            } elseif ($method === 'GET' && $route === '/v1/master-products') {
                self::handleListMasters();
            } elseif ($method === 'POST' && $route === '/v1/master-products') {
                self::handleCreateMaster($body, $apiKeyId);
            } elseif ($method === 'DELETE' && preg_match('#^/v1/master-products/(\d+)$#', $route, $m)) {
                self::handleDeleteMaster((int)$m[1]);
            } elseif ($method === 'GET' && $route === '/v1/supplier-items') {
                self::handleListSupplierItems();
            } elseif ($method === 'POST' && $route === '/v1/feedback') {
                self::handleFeedback($body, $apiKeyId);
            } elseif ($method === 'GET' && $route === '/v1/usage') {
                self::handleUsage($apiKey);
            } elseif ($method === 'GET' && $route === '/v1/api-keys') {
                self::handleListApiKeys();
            } elseif ($method === 'POST' && $route === '/v1/api-keys') {
                self::handleCreateApiKey($body);
            } elseif ($method === 'GET' && $route === '/v1/settings') {
                self::handleGetSettings();
            } elseif ($method === 'POST' && $route === '/v1/settings') {
                self::handleSaveSettings($body);
            } elseif ($method === 'POST' && $route === '/v1/settings/test-ai') {
                self::handleTestAi($body);
            } elseif ($method === 'GET' && $route === '/v1/verticals') {
                self::json(['ok' => true, 'data' => VerticalRegistry::VERTICALS]);
            } elseif ($method === 'GET' && $route === '/v1/embeddings/stats') {
                $embedder = new EmbeddingService();
                self::json(['ok' => true, 'data' => $embedder->getCacheStats()]);
            } elseif ($method === 'POST' && $route === '/v1/embeddings/reindex') {
                $embedder = new EmbeddingService();
                $res = $embedder->reindexAllMasterProducts();
                self::json(['ok' => true, 'data' => $res]);
            } elseif ($method === 'POST' && $route === '/v1/embeddings/clear-cache') {
                $embedder = new EmbeddingService();
                $cleared = $embedder->clearCache();
                self::json(['ok' => true, 'cleared_entries' => $cleared]);
            } elseif ($method === 'GET' && $route === '/v1/erp/sample') {
                $erpType = (string)($_GET['erp_type'] ?? 'logo');
                self::json(['ok' => true, 'data' => ErpAdapter::samplePayload($erpType)]);
            } elseif ($method === 'POST' && $route === '/v1/erp/import') {
                self::handleErpImport($body, $apiKeyId);
            } elseif ($method === 'GET' && $route === '/v1/webhooks') {
                self::json([
                    'ok'         => true,
                    'webhooks'   => WebhookDispatcher::listWebhooks(),
                    'deliveries' => WebhookDispatcher::listDeliveries(25),
                    'events'     => WebhookDispatcher::AVAILABLE_EVENTS,
                ]);
            } elseif ($method === 'POST' && $route === '/v1/webhooks') {
                self::handleCreateWebhook($body);
            } elseif ($method === 'DELETE' && preg_match('#^/v1/webhooks/(\d+)$#', $route, $m)) {
                $deleted = WebhookDispatcher::deleteWebhook((int)$m[1]);
                self::json(['ok' => $deleted, 'deleted_id' => (int)$m[1]], $deleted ? 200 : 404);
            } elseif ($method === 'POST' && preg_match('#^/v1/webhooks/(\d+)/test$#', $route, $m)) {
                $delivery = WebhookDispatcher::sendTestPing((int)$m[1]);
                self::json(['ok' => true, 'data' => $delivery]);
            } else {
                self::json([
                    'ok'    => false,
                    'error' => "Endpoint bulunamadi: {$method} {$route}",
                ], 404);
            }
        } catch (\Throwable $e) {
            self::json([
                'ok'    => false,
                'error' => 'Sunucu hatasi: ' . $e->getMessage(),
            ], 500);
        }
    }

    private static function handleHealth(): void
    {
        $pdo = Database::pdo();
        $masterCount = (int)$pdo->query('SELECT COUNT(*) FROM master_products')->fetchColumn();
        $settings = Database::getSettings();
        $ai = new AiProvider($settings);

        self::json([
            'ok'               => true,
            'service'          => Database::config()['app_name'],
            'version'          => Database::config()['version'],
            'database'         => 'connected',
            'master_products'  => $masterCount,
            'ai_layer_enabled' => $ai->isConfigured(),
            'ai_provider'      => $ai->getProviderName(),
            'timestamp'        => date('c'),
        ]);
    }

    private static function handleMatch(array $body, int $apiKeyId): void
    {
        $title = trim((string)($body['title'] ?? $body['raw_title'] ?? ''));
        $desc = trim((string)($body['description'] ?? $body['raw_description'] ?? ''));
        if ($title === '' && $desc === '') {
            self::json(['ok' => false, 'error' => 'En az "title" veya "description" alani zorunludur.'], 422);
            return;
        }

        $topK = (int)($body['top_k'] ?? 5);
        $mode = (string)($body['mode'] ?? 'auto'); // local | hybrid | auto
        $vertical = !empty($body['vertical']) ? (string)$body['vertical'] : null;

        $matcher = new HybridMatcher();
        $result = $matcher->match($title, $desc, ['top_k' => $topK, 'mode' => $mode, 'vertical' => $vertical]);

        // Optionally persist into supplier_items if save=true
        $savedId = null;
        if (!empty($body['save'])) {
            $savedId = self::saveSupplierItem(
                (string)($body['supplier_name'] ?? 'API Isteği'),
                isset($body['supplier_sku']) ? (string)$body['supplier_sku'] : null,
                $title,
                $desc,
                isset($body['unit']) ? (string)$body['unit'] : null,
                isset($body['price']) && is_numeric($body['price']) ? (float)$body['price'] : null,
                $result
            );
        }

        $credits = ($result['engine']['mode_used'] === 'hybrid') ? 2 : 1;
        Auth::recordUsage(
            $apiKeyId,
            '/v1/match',
            'POST',
            $result['engine']['mode_used'],
            1,
            $credits,
            (int)$result['engine']['latency_ms'],
            200
        );

        self::json([
            'ok'               => true,
            'credits_consumed' => $credits,
            'supplier_item_id' => $savedId,
            'data'             => $result,
        ]);
    }

    private static function handleBatchMatch(array $body, int $apiKeyId): void
    {
        $start = microtime(true);
        $items = $body['items'] ?? null;

        // Also allow raw CSV string in "csv" field
        if (!is_array($items) && !empty($body['csv']) && is_string($body['csv'])) {
            $items = self::parseCsvText($body['csv']);
        }

        if (!is_array($items) || empty($items)) {
            self::json(['ok' => false, 'error' => '"items" dizisi veya "csv" metni gereklidir.'], 422);
            return;
        }
        if (count($items) > 500) {
            self::json(['ok' => false, 'error' => 'Tek seferde en fazla 500 satir eslestirilebilir.'], 422);
            return;
        }

        $mode = (string)($body['mode'] ?? 'auto');
        $topK = (int)($body['top_k'] ?? 3);
        $persist = !empty($body['save']);
        $vertical = !empty($body['vertical']) ? (string)$body['vertical'] : null;

        $matcher = new HybridMatcher();
        $results = [];
        $summary = [
            'total'        => 0,
            'auto_matched' => 0,
            'needs_review' => 0,
            'no_match'     => 0,
            'hybrid_calls' => 0,
        ];
        $totalCredits = 0;

        foreach ($items as $idx => $item) {
            if (is_string($item)) {
                $item = ['title' => $item];
            }
            $title = trim((string)($item['title'] ?? $item['raw_title'] ?? ''));
            $desc = trim((string)($item['description'] ?? $item['raw_description'] ?? ''));
            if ($title === '' && $desc === '') {
                continue;
            }

            $res = $matcher->match($title, $desc, ['top_k' => $topK, 'mode' => $mode, 'vertical' => $vertical]);
            $summary['total']++;
            $summary[$res['decision']] = ($summary[$res['decision']] ?? 0) + 1;
            $usedHybrid = ($res['engine']['mode_used'] === 'hybrid');
            if ($usedHybrid) {
                $summary['hybrid_calls']++;
            }
            $totalCredits += $usedHybrid ? 2 : 1;

            $savedId = null;
            if ($persist) {
                $savedId = self::saveSupplierItem(
                    (string)($item['supplier_name'] ?? $item['supplier'] ?? 'Toplu Iceri Aktarim'),
                    isset($item['supplier_sku']) ? (string)$item['supplier_sku'] : null,
                    $title,
                    $desc,
                    isset($item['unit']) ? (string)$item['unit'] : null,
                    isset($item['price']) && is_numeric($item['price']) ? (float)$item['price'] : null,
                    $res
                );
            }

            $results[] = [
                'index'            => $idx,
                'supplier_item_id' => $savedId,
                'supplier_name'    => (string)($item['supplier_name'] ?? $item['supplier'] ?? ''),
                'supplier_sku'     => (string)($item['supplier_sku'] ?? ''),
                'price'            => isset($item['price']) && is_numeric($item['price']) ? (float)$item['price'] : null,
                'raw_title'        => $title,
                'extracted_specs'  => $res['query']['extracted_specs'],
                'decision'         => $res['decision'],
                'best_match'       => $res['best_match'],
                'top_candidates'   => $res['candidates'],
                'mode_used'        => $res['engine']['mode_used'],
            ];
        }

        $elapsedMs = (int)round((microtime(true) - $start) * 1000);
        Auth::recordUsage(
            $apiKeyId,
            '/v1/match/batch',
            'POST',
            $summary['hybrid_calls'] > 0 ? 'hybrid' : 'local',
            $summary['total'],
            max(1, $totalCredits),
            $elapsedMs,
            200
        );

        $webhookResults = [];
        if (!empty($body['trigger_webhooks'])) {
            $webhookResults = WebhookDispatcher::dispatch('batch.completed', [
                'summary'    => $summary,
                'latency_ms' => $elapsedMs,
            ]);
        }

        self::json([
            'ok'               => true,
            'credits_consumed' => max(1, $totalCredits),
            'latency_ms'       => $elapsedMs,
            'summary'          => $summary,
            'webhooks_fired'   => count($webhookResults),
            'results'          => $results,
        ]);
    }

    private static function handleExtract(array $body, int $apiKeyId): void
    {
        $start = microtime(true);
        $title = trim((string)($body['title'] ?? $body['text'] ?? ''));
        $desc = trim((string)($body['description'] ?? ''));
        if ($title === '' && $desc === '') {
            self::json(['ok' => false, 'error' => '"title" veya "text" alani gereklidir.'], 422);
            return;
        }

        $attrs = AttributeExtractor::extract($title, $desc);
        $norm = Normalizer::normalizeText($title . ' ' . $desc);
        $tokens = Normalizer::tokenize($title . ' ' . $desc);
        $elapsed = (int)round((microtime(true) - $start) * 1000);

        Auth::recordUsage($apiKeyId, '/v1/extract', 'POST', 'local', 1, 1, $elapsed, 200);

        self::json([
            'ok'   => true,
            'data' => [
                'raw_text'        => trim($title . ' ' . $desc),
                'normalized_text' => $norm,
                'tokens'          => $tokens,
                'attributes'      => $attrs,
            ],
        ]);
    }

    private static function handleListMasters(): void
    {
        $pdo = Database::pdo();
        $q = trim((string)($_GET['q'] ?? ''));
        $cat = trim((string)($_GET['category'] ?? ''));

        $sql = 'SELECT * FROM master_products WHERE 1=1';
        $params = [];
        if ($cat !== '') {
            $sql .= ' AND category = :cat';
            $params[':cat'] = $cat;
        }
        if ($q !== '') {
            $sql .= ' AND (sku LIKE :q OR title LIKE :q2 OR description LIKE :q3)';
            $params[':q'] = "%{$q}%";
            $params[':q2'] = "%{$q}%";
            $params[':q3'] = "%{$q}%";
        }
        $sql .= ' ORDER BY id DESC LIMIT 200';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['reference_price'] = $r['reference_price'] !== null ? (float)$r['reference_price'] : null;
            $r['attributes'] = $r['attributes_json'] ? json_decode($r['attributes_json'], true) : [];
            unset($r['attributes_json'], $r['tokens_json'], $r['embedding_json']);
        }
        unset($r);

        self::json(['ok' => true, 'count' => count($rows), 'data' => $rows]);
    }

    private static function handleCreateMaster(array $body, int $apiKeyId): void
    {
        $sku = trim((string)($body['sku'] ?? ''));
        $title = trim((string)($body['title'] ?? ''));
        if ($sku === '' || $title === '') {
            self::json(['ok' => false, 'error' => '"sku" ve "title" zorunludur.'], 422);
            return;
        }

        $desc = trim((string)($body['description'] ?? ''));
        $vertical = !empty($body['vertical']) ? (string)$body['vertical'] : null;
        $attrs = AttributeExtractor::extract($title, $desc, $vertical);
        $category = trim((string)($body['category'] ?? ($attrs['category'] ?? 'genel')));
        $attrs['category'] = $category;
        $tokens = Normalizer::tokenize($title . ' ' . $desc);

        $embedder = new EmbeddingService();
        $emb = $embedder->embed($title . ' ' . $desc, $attrs);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO master_products
              (sku, title, description, category, brand, unit, reference_price, currency, attributes_json, tokens_json, embedding_json, embedding_provider, embedding_model)
             VALUES (:sku, :title, :desc, :cat, :brand, :unit, :price, :curr, :attrs, :tokens, :emb, :ep, :em)'
        );
        $stmt->execute([
            ':sku'    => $sku,
            ':title'  => $title,
            ':desc'   => $desc,
            ':cat'    => $category,
            ':brand'  => $body['brand'] ?? ($attrs['brand'] ?? null),
            ':unit'   => strtoupper(trim((string)($body['unit'] ?? 'ADET'))),
            ':price'  => isset($body['reference_price']) && is_numeric($body['reference_price']) ? (float)$body['reference_price'] : null,
            ':curr'   => strtoupper(trim((string)($body['currency'] ?? 'TRY'))),
            ':attrs'  => json_encode($attrs, JSON_UNESCAPED_UNICODE),
            ':tokens' => json_encode($tokens, JSON_UNESCAPED_UNICODE),
            ':emb'    => json_encode($emb['vector']),
            ':ep'     => $emb['provider'],
            ':em'     => $emb['model'],
        ]);

        $newId = (int)$pdo->lastInsertId();
        Auth::recordUsage($apiKeyId, '/v1/master-products', 'POST', 'local', 1, 0, 5, 201);

        self::json([
            'ok'   => true,
            'id'   => $newId,
            'data' => [
                'id'         => $newId,
                'sku'        => $sku,
                'title'      => $title,
                'category'   => $category,
                'attributes' => $attrs,
            ],
        ], 201);
    }

    private static function handleDeleteMaster(int $id): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('DELETE FROM master_products WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if ($stmt->rowCount() === 0) {
            self::json(['ok' => false, 'error' => 'Urun bulunamadi.'], 404);
            return;
        }
        self::json(['ok' => true, 'deleted_id' => $id]);
    }

    private static function handleListSupplierItems(): void
    {
        $pdo = Database::pdo();
        $rows = $pdo->query(
            'SELECT s.*, m.sku AS master_sku, m.title AS master_title
             FROM supplier_items s
             LEFT JOIN master_products m ON m.id = s.matched_master_id
             ORDER BY s.id DESC LIMIT 100'
        )->fetchAll();

        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['attributes'] = $r['attributes_json'] ? json_decode($r['attributes_json'], true) : [];
            unset($r['attributes_json'], $r['match_details_json']);
        }
        unset($r);

        self::json(['ok' => true, 'count' => count($rows), 'data' => $rows]);
    }

    private static function handleFeedback(array $body, int $apiKeyId): void
    {
        $rawText = trim((string)($body['raw_text'] ?? $body['raw_title'] ?? ''));
        $masterId = (int)($body['master_product_id'] ?? $body['master_id'] ?? 0);
        $decision = (string)($body['decision'] ?? '');

        if ($rawText === '' || $masterId <= 0 || !in_array($decision, ['confirmed', 'rejected'], true)) {
            self::json(['ok' => false, 'error' => '"raw_text", "master_product_id" ve "decision" (confirmed|rejected) zorunludur.'], 422);
            return;
        }

        $norm = Normalizer::normalizeText($rawText);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO match_feedback (raw_text, normalized_text, master_product_id, decision, supplier_name, notes)
             VALUES (:raw, :norm, :mid, :dec, :sup, :notes)'
        );
        $stmt->execute([
            ':raw'   => $rawText,
            ':norm'  => $norm,
            ':mid'   => $masterId,
            ':dec'   => $decision,
            ':sup'   => $body['supplier_name'] ?? null,
            ':notes' => $body['notes'] ?? null,
        ]);

        if (!empty($body['supplier_item_id'])) {
            $upd = $pdo->prepare(
                'UPDATE supplier_items SET matched_master_id = :mid, match_status = :st WHERE id = :id'
            );
            $upd->execute([
                ':mid' => $decision === 'confirmed' ? $masterId : null,
                ':st'  => $decision,
                ':id'  => (int)$body['supplier_item_id'],
            ]);
        }

        Auth::recordUsage($apiKeyId, '/v1/feedback', 'POST', 'local', 1, 0, 3, 200);

        if ($decision === 'confirmed') {
            WebhookDispatcher::dispatch('feedback.confirmed', [
                'raw_text'          => $rawText,
                'master_product_id' => $masterId,
                'decision'          => $decision,
            ]);
        }

        self::json([
            'ok'      => true,
            'message' => $decision === 'confirmed'
                ? 'Eslestirme onaylandi ve ogrenme hafizasina kaydedildi.'
                : 'Eslestirme reddedildi; gelecekte bu ciftin skoru dusurulecek.',
        ]);
    }

    private static function handleUsage(array $apiKey): void
    {
        $pdo = Database::pdo();
        $logs = $pdo->query(
            'SELECT l.*, k.name AS key_name, k.plan
             FROM api_usage_logs l
             LEFT JOIN api_keys k ON k.id = l.api_key_id
             ORDER BY l.id DESC LIMIT 50'
        )->fetchAll();

        $totals = $pdo->query(
            'SELECT COUNT(*) AS total_requests,
                    COALESCE(SUM(items_count), 0) AS total_items,
                    COALESCE(SUM(credits_used), 0) AS total_credits,
                    COALESCE(AVG(latency_ms), 0) AS avg_latency_ms
             FROM api_usage_logs'
        )->fetch();

        $feedbackCount = (int)$pdo->query('SELECT COUNT(*) FROM match_feedback')->fetchColumn();
        $masterCount = (int)$pdo->query('SELECT COUNT(*) FROM master_products')->fetchColumn();

        self::json([
            'ok' => true,
            'current_key' => [
                'name'          => $apiKey['name'],
                'plan'          => $apiKey['plan'],
                'monthly_quota' => (int)$apiKey['monthly_quota'],
                'used_credits'  => (int)$apiKey['used_credits'],
                'remaining'     => max(0, (int)$apiKey['monthly_quota'] - (int)$apiKey['used_credits']),
            ],
            'stats' => [
                'total_requests'  => (int)$totals['total_requests'],
                'total_items'     => (int)$totals['total_items'],
                'total_credits'   => (int)$totals['total_credits'],
                'avg_latency_ms'  => round((float)$totals['avg_latency_ms'], 1),
                'master_products' => $masterCount,
                'learned_aliases' => $feedbackCount,
            ],
            'recent_logs' => $logs,
        ]);
    }

    private static function handleListApiKeys(): void
    {
        $pdo = Database::pdo();
        $rows = $pdo->query(
            'SELECT id, name, api_key, plan, monthly_quota, used_credits, is_active, created_at, last_used_at
             FROM api_keys ORDER BY id ASC'
        )->fetchAll();
        self::json(['ok' => true, 'data' => $rows]);
    }

    private static function handleCreateApiKey(array $body): void
    {
        $name = trim((string)($body['name'] ?? ''));
        $plan = (string)($body['plan'] ?? 'growth');
        if ($name === '') {
            self::json(['ok' => false, 'error' => 'Anahtar adi (name) zorunludur.'], 422);
            return;
        }
        $planQuotas = [
            'starter'    => 2500,
            'growth'     => 25000,
            'enterprise' => 250000,
        ];
        if (!isset($planQuotas[$plan])) {
            $plan = 'growth';
        }
        $quota = (int)($body['monthly_quota'] ?? $planQuotas[$plan]);
        $newKey = 'km_live_' . bin2hex(random_bytes(12));

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO api_keys (name, api_key, plan, monthly_quota) VALUES (:n, :k, :p, :q)'
        );
        $stmt->execute([':n' => $name, ':k' => $newKey, ':p' => $plan, ':q' => $quota]);

        self::json([
            'ok'   => true,
            'data' => [
                'id'            => (int)$pdo->lastInsertId(),
                'name'          => $name,
                'api_key'       => $newKey,
                'plan'          => $plan,
                'monthly_quota' => $quota,
            ],
        ], 201);
    }

    private static function handleGetSettings(): void
    {
        $s = Database::getSettings();
        // Mask API key in GET response
        $rawKey = (string)($s['ai_api_key'] ?? '');
        $s['ai_api_key_configured'] = $rawKey !== '';
        $s['ai_api_key_masked'] = $rawKey !== '' ? substr($rawKey, 0, 6) . '••••' . substr($rawKey, -4) : '';
        unset($s['ai_api_key']);
        self::json(['ok' => true, 'data' => $s]);
    }

    private static function handleSaveSettings(array $body): void
    {
        $allowed = [
            'ai_enabled',
            'ai_provider',
            'ai_api_key',
            'ai_model',
            'ai_base_url',
            'embedding_provider',
            'auto_match_threshold',
            'review_threshold',
            'ai_ambiguity_low',
            'ai_ambiguity_high',
        ];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            // Don't overwrite existing secret if blank placeholder submitted
            if ($key === 'ai_api_key' && trim((string)$body[$key]) === '') {
                continue;
            }
            Database::setSetting($key, (string)$body[$key]);
        }
        self::json(['ok' => true, 'message' => 'Motor ayarlari kaydedildi.']);
    }

    private static function handleTestAi(array $body): void
    {
        $settings = Database::getSettings();
        foreach (['ai_provider', 'ai_api_key', 'ai_model', 'ai_base_url'] as $k) {
            if (!empty($body[$k])) {
                $settings[$k] = (string)$body[$k];
            }
        }
        $settings['ai_enabled'] = '1';
        $provider = new AiProvider($settings);
        $res = $provider->testConnection();
        self::json(['ok' => $res['ok'], 'data' => $res], $res['ok'] ? 200 : 400);
    }

    private static function handleErpImport(array $body, int $apiKeyId): void
    {
        $start = microtime(true);
        $erpType = strtolower(trim((string)($body['erp_type'] ?? 'logo')));
        $payload = $body['payload'] ?? null;
        if ($payload === null || $payload === '') {
            self::json(['ok' => false, 'error' => '"payload" alani (ERP XML veya JSON) zorunludur.'], 422);
            return;
        }

        $parsedItems = ErpAdapter::parseInput($erpType, $payload);
        if (empty($parsedItems)) {
            self::json(['ok' => false, 'error' => 'ERP verisinden hic urun satiri ayristirilamadi.'], 422);
            return;
        }

        $mode = (string)($body['mode'] ?? 'auto');
        $matcher = new HybridMatcher();
        $matchedRows = [];
        $summary = ['total' => 0, 'auto_matched' => 0, 'needs_review' => 0, 'no_match' => 0];
        $credits = 0;

        foreach ($parsedItems as $item) {
            $res = $matcher->match((string)$item['title'], (string)($item['description'] ?? ''), [
                'top_k' => 2,
                'mode'  => $mode,
            ]);
            $summary['total']++;
            $summary[$res['decision']] = ($summary[$res['decision']] ?? 0) + 1;
            $credits += ($res['engine']['mode_used'] === 'hybrid') ? 2 : 1;

            $matchedRows[] = [
                'erp_code'        => $item['erp_code'],
                'raw_title'       => $item['title'],
                'unit'            => $item['unit'] ?? 'ADET',
                'extracted_specs' => $res['query']['extracted_specs'],
                'decision'        => $res['decision'],
                'best_match'      => $res['best_match'],
                'top_candidates'  => $res['candidates'],
            ];
        }

        $erpOutput = ErpAdapter::formatOutput($erpType, $matchedRows);
        $elapsedMs = (int)round((microtime(true) - $start) * 1000);

        Auth::recordUsage($apiKeyId, '/v1/erp/import', 'POST', $mode, $summary['total'], max(1, $credits), $elapsedMs, 200);

        $deliveries = [];
        if (($body['trigger_webhooks'] ?? true) !== false) {
            $deliveries = WebhookDispatcher::dispatch('erp.synced', [
                'erp_type'   => $erpType,
                'summary'    => $summary,
                'latency_ms' => $elapsedMs,
            ]);
        }

        self::json([
            'ok'               => true,
            'erp_type'         => $erpType,
            'credits_consumed' => max(1, $credits),
            'latency_ms'       => $elapsedMs,
            'summary'          => $summary,
            'webhooks_fired'   => count($deliveries),
            'webhook_results'  => $deliveries,
            'erp_export'       => $erpOutput,
            'results'          => $matchedRows,
        ]);
    }

    private static function handleCreateWebhook(array $body): void
    {
        $name = trim((string)($body['name'] ?? ''));
        $url = trim((string)($body['url'] ?? ''));
        $events = is_array($body['events'] ?? null) ? $body['events'] : ['batch.completed', 'erp.synced'];
        $secret = isset($body['secret']) ? (string)$body['secret'] : null;

        if ($name === '' || $url === '') {
            self::json(['ok' => false, 'error' => '"name" ve "url" zorunludur.'], 422);
            return;
        }

        $created = WebhookDispatcher::createWebhook($name, $url, $events, $secret);
        self::json(['ok' => true, 'data' => $created], 201);
    }

    /**
     * Built-in local webhook receiver endpoint for end-to-end HMAC signature verification testing.
     */
    private static function handleWebhookSink(): void
    {
        $rawBody = (string)file_get_contents('php://input');
        $sigHeader = (string)($_SERVER['HTTP_X_CATALOGMATCH_SIGNATURE'] ?? '');
        $eventHeader = (string)($_SERVER['HTTP_X_CATALOGMATCH_EVENT'] ?? 'unknown');

        // Verify signature against any active webhook secret in DB
        $verified = false;
        $matchedHook = null;
        if ($sigHeader !== '') {
            $hooks = Database::pdo()->query('SELECT name, secret FROM webhooks')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($hooks as $h) {
                $expected = WebhookDispatcher::signPayload($rawBody, (string)$h['secret']);
                if (hash_equals($expected, $sigHeader)) {
                    $verified = true;
                    $matchedHook = $h['name'];
                    break;
                }
            }
        }

        self::json([
            'ok'                 => true,
            'sink'               => 'CatalogMatch Local Webhook Test Receiver',
            'event'              => $eventHeader,
            'signature_verified' => $verified,
            'matched_webhook'    => $matchedHook,
            'bytes_received'     => strlen($rawBody),
            'received_at'        => date('c'),
        ]);
    }

    private static function saveSupplierItem(
        string $supplierName,
        ?string $supplierSku,
        string $rawTitle,
        string $rawDesc,
        ?string $unit,
        ?float $price,
        array $matchResult
    ): int {
        $pdo = Database::pdo();
        $best = $matchResult['best_match'];
        $stmt = $pdo->prepare(
            'INSERT INTO supplier_items
              (supplier_name, supplier_sku, raw_title, raw_description, unit, price, attributes_json, matched_master_id, match_confidence, match_status, match_details_json)
             VALUES
              (:sup, :ssku, :title, :desc, :unit, :price, :attrs, :mid, :conf, :status, :details)'
        );
        $stmt->execute([
            ':sup'     => $supplierName,
            ':ssku'    => $supplierSku,
            ':title'   => $rawTitle,
            ':desc'    => $rawDesc,
            ':unit'    => $unit,
            ':price'   => $price,
            ':attrs'   => json_encode($matchResult['query']['extracted_specs'], JSON_UNESCAPED_UNICODE),
            ':mid'     => $best ? (int)$best['master_id'] : null,
            ':conf'    => $best ? (float)$best['score'] : null,
            ':status'  => $matchResult['decision'],
            ':details' => json_encode($matchResult['candidates'], JSON_UNESCAPED_UNICODE),
        ]);
        return (int)$pdo->lastInsertId();
    }

    private static function parseCsvText(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($csv)) ?: [];
        if (empty($lines)) {
            return [];
        }

        // Auto-detect delimiter (; or ,)
        $delimiter = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $rows = [];
        $first = str_getcsv($lines[0], $delimiter);
        $hasHeader = false;

        $headerLower = array_map(static fn($h) => Normalizer::toAsciiLower(trim((string)$h)), $first);
        if (in_array('title', $headerLower, true) || in_array('urun', $headerLower, true) || in_array('urun_adi', $headerLower, true) || in_array('tedarikci', $headerLower, true)) {
            $hasHeader = true;
        }

        $startIdx = $hasHeader ? 1 : 0;
        for ($i = $startIdx; $i < count($lines); $i++) {
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }
            $cols = str_getcsv($line, $delimiter);
            if ($hasHeader) {
                $assoc = [];
                foreach ($headerLower as $ci => $hName) {
                    $assoc[$hName] = trim((string)($cols[$ci] ?? ''));
                }
                $rows[] = [
                    'supplier_name' => $assoc['supplier'] ?? $assoc['supplier_name'] ?? $assoc['tedarikci'] ?? 'CSV Tedarikci',
                    'supplier_sku'  => $assoc['sku'] ?? $assoc['supplier_sku'] ?? $assoc['kod'] ?? '',
                    'title'         => $assoc['title'] ?? $assoc['raw_title'] ?? $assoc['urun'] ?? $assoc['urun_adi'] ?? ($cols[0] ?? ''),
                    'description'   => $assoc['description'] ?? $assoc['aciklama'] ?? '',
                    'price'         => $assoc['price'] ?? $assoc['fiyat'] ?? null,
                ];
            } else {
                // Plain list of titles or supplier;sku;title
                if (count($cols) >= 3) {
                    $rows[] = [
                        'supplier_name' => trim($cols[0]),
                        'supplier_sku'  => trim($cols[1]),
                        'title'         => trim($cols[2]),
                        'price'         => isset($cols[3]) && is_numeric(str_replace(',', '.', trim($cols[3]))) ? (float)str_replace(',', '.', trim($cols[3])) : null,
                    ];
                } else {
                    $rows[] = ['title' => trim($cols[0])];
                }
            }
        }
        return $rows;
    }

    private static function resolveRoute(): string
    {
        if (!empty($_GET['route'])) {
            return '/' . ltrim((string)$_GET['route'], '/');
        }
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string)parse_url($uri, PHP_URL_PATH);

        // Strip /katalog/api or /api prefix
        $path = preg_replace('#^/katalog/api(?:/index\.php)?#', '', $path) ?? $path;
        $path = preg_replace('#^/api(?:/index\.php)?#', '', $path) ?? $path;
        $path = '/' . trim($path, '/');
        return $path;
    }

    private static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return $_POST ?: [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private static function json(array $payload, int $status = 200): void
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
