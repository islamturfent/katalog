<?php
declare(strict_types=1);

namespace CatalogMatch\Matcher;

/**
 * Optional LLM semantic re-ranker supporting Google Gemini & OpenAI-compatible APIs.
 * Designed for hybrid operation: called only when enabled and useful (ambiguous local scores or explicit hybrid mode).
 */
class AiProvider
{
    private array $settings;

    public function __construct(array $settings)
    {
        $this->settings = $settings;
    }

    public function isConfigured(): bool
    {
        return ($this->settings['ai_enabled'] ?? '0') === '1'
            && trim((string)($this->settings['ai_api_key'] ?? '')) !== '';
    }

    public function getProviderName(): string
    {
        return (string)($this->settings['ai_provider'] ?? 'gemini');
    }

    /**
     * Ask the configured LLM to evaluate top candidates for a raw supplier item.
     *
     * @param string $rawTitle
     * @param string $rawDescription
     * @param array  $extractedAttrs
     * @param array  $candidates Top local candidates with id, sku, title, attributes
     * @return array{used: bool, error?: string, scores: array<int, array{score: float, reason: string}>}
     */
    public function rerank(
        string $rawTitle,
        string $rawDescription,
        array $extractedAttrs,
        array $candidates
    ): array {
        if (!$this->isConfigured() || empty($candidates)) {
            return ['used' => false, 'scores' => []];
        }

        $candidatePayload = [];
        foreach (array_slice($candidates, 0, 5) as $c) {
            $candidatePayload[] = [
                'id'         => (int)$c['master_id'],
                'sku'        => $c['sku'],
                'title'      => $c['title'],
                'attributes' => $c['master_attributes'] ?? [],
            ];
        }

        $prompt = "Sen bir B2B endustriyel urun katalog eslestirme uzmanisin.\n"
            . "Tedarikci urun kaydini asagidaki ana katalog adaylariyla teknik olarak karsilastir.\n"
            . "KRITIK KURAL: Kalinlik (mm), cap (M10/M12), kablo kesiti (3x2.5/3x1.5), rulman kodu (6205/6206) gibi fiziksel olculer uyusmuyorsa skor 0.25'in altinda olmalidir!\n"
            . "Tedarikci Kaydi: " . json_encode([
                'title'       => $rawTitle,
                'description' => $rawDescription,
                'parsed'      => $extractedAttrs,
            ], JSON_UNESCAPED_UNICODE) . "\n"
            . "Adaylar: " . json_encode($candidatePayload, JSON_UNESCAPED_UNICODE) . "\n"
            . "SADECE asagidaki JSON formatinda cevap ver (baska metin yazma):\n"
            . '{"evaluations":[{"id":1,"score":0.92,"reason":"Kisa Turkce teknik gerekce"}]}';

        try {
            $provider = $this->getProviderName();
            if ($provider === 'gemini') {
                $rawJson = $this->callGemini($prompt);
            } else {
                $rawJson = $this->callOpenAiCompatible($prompt);
            }

            $decoded = $this->extractJson($rawJson);
            if (!is_array($decoded) || !isset($decoded['evaluations']) || !is_array($decoded['evaluations'])) {
                return ['used' => false, 'error' => 'AI yaniti beklenen JSON formatinda degil.', 'scores' => []];
            }

            $scores = [];
            foreach ($decoded['evaluations'] as $ev) {
                if (!isset($ev['id'], $ev['score'])) {
                    continue;
                }
                $id = (int)$ev['id'];
                $scores[$id] = [
                    'score'  => max(0.0, min(1.0, (float)$ev['score'])),
                    'reason' => (string)($ev['reason'] ?? 'AI semantik degerlendirmesi'),
                ];
            }

            return ['used' => true, 'scores' => $scores];
        } catch (\Throwable $e) {
            return ['used' => false, 'error' => $e->getMessage(), 'scores' => []];
        }
    }

    public function testConnection(): array
    {
        if (trim((string)($this->settings['ai_api_key'] ?? '')) === '') {
            return ['ok' => false, 'message' => 'API anahtari bos.'];
        }
        try {
            $prompt = 'Sadece {"status":"ok"} JSON dondur.';
            $raw = $this->getProviderName() === 'gemini'
                ? $this->callGemini($prompt)
                : $this->callOpenAiCompatible($prompt);
            return ['ok' => true, 'message' => 'AI baglantisi basarili.', 'sample' => mb_substr($raw, 0, 120)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Baglanti hatasi: ' . $e->getMessage()];
        }
    }

    private function callGemini(string $prompt): string
    {
        $apiKey = trim((string)$this->settings['ai_api_key']);
        $model = trim((string)($this->settings['ai_model'] ?: 'gemini-2.5-flash'));
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);

        $body = [
            'contents' => [
                ['parts' => [['text' => $prompt]]],
            ],
            'generationConfig' => [
                'temperature'      => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $resp = $this->postJson($url, $body, []);
        return (string)($resp['candidates'][0]['content']['parts'][0]['text'] ?? '');
    }

    private function callOpenAiCompatible(string $prompt): string
    {
        $apiKey = trim((string)$this->settings['ai_api_key']);
        $model = trim((string)($this->settings['ai_model'] ?: 'gpt-4o-mini'));
        $baseUrl = rtrim((string)($this->settings['ai_base_url'] ?: 'https://api.openai.com/v1'), '/');
        $url = $baseUrl . '/chat/completions';

        $body = [
            'model'           => $model,
            'temperature'     => 0.1,
            'response_format' => ['type' => 'json_object'],
            'messages'        => [
                ['role' => 'system', 'content' => 'You return strictly valid JSON only.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ];

        $resp = $this->postJson($url, $body, [
            'Authorization: Bearer ' . $apiKey,
        ]);

        return (string)($resp['choices'][0]['message']['content'] ?? '');
    }

    private function postJson(string $url, array $payload, array $extraHeaders): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('cURL baslatilamadi.');
        }

        $headers = array_merge(['Content-Type: application/json'], $extraHeaders);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            throw new \RuntimeException('cURL hatasi: ' . $curlErr);
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 400) {
            $errMsg = $decoded['error']['message'] ?? substr($response, 0, 200);
            throw new \RuntimeException("HTTP {$httpCode}: {$errMsg}");
        }

        if (!is_array($decoded)) {
            throw new \RuntimeException('Gecersiz JSON yaniti.');
        }

        return $decoded;
    }

    private function extractJson(string $text): ?array
    {
        $trimmed = trim($text);
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (preg_match('/\{.*\}/s', $trimmed, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }
}
