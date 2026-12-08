<?php
/**
 * Smart Cart AI - Server-Side Google Gemini API Client (Free Tier Only)
 *
 * Security & Cost Controls:
 * - API key stays strictly server-side (never logged or returned to clients).
 * - Atomic file-based daily and per-minute quota guards using flock().
 * - Response caching by normalized query/context to avoid duplicate quota usage.
 * - Strict JSON validation; never invents products, prices, ratings, or URLs.
 */

require_once __DIR__ . '/../../integrations/config/credentials.php';

class GeminiClient {
    public const MAX_QUERY_LENGTH = 300;
    public const ALLOWED_CATEGORIES = [
        'Mobiles',
        'Laptops',
        'Audio',
        'Fashion',
        'Home Appliances',
    ];

    private string $apiKey;
    private string $model;
    private int $dailyCap;
    private int $minuteCap;
    private int $cacheTtl;
    private bool $enabled;
    private string $storageDir;
    /** @var callable|null */
    private $httpTransport;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?int $dailyCap = null,
        ?int $minuteCap = null,
        ?int $cacheTtl = null,
        ?string $storageDir = null,
        ?callable $httpTransport = null,
        ?bool $enabled = null
    ) {
        $envKey = defined('GEMINI_API_KEY') ? (string)GEMINI_API_KEY : '';
        $this->apiKey = $apiKey !== null ? trim($apiKey) : trim($envKey);
        $this->model = $model ?: (defined('GEMINI_MODEL') ? GEMINI_MODEL : 'gemini-3.5-flash-lite');
        $this->dailyCap = $dailyCap ?? (defined('GEMINI_DAILY_CAP') ? (int)GEMINI_DAILY_CAP : 150);
        $this->minuteCap = $minuteCap ?? (defined('GEMINI_MINUTE_CAP') ? (int)GEMINI_MINUTE_CAP : 10);
        $this->cacheTtl = $cacheTtl ?? (defined('GEMINI_CACHE_TTL') ? (int)GEMINI_CACHE_TTL : 3600);
        $this->enabled = $enabled ?? (function_exists('isGeminiEnabled') ? isGeminiEnabled() : true);

        $defaultDir = getenv('SMARTCART_LOG_DIR') ?: 'C:/xampp/smartcart_logs';
        $baseDir = $storageDir ?: $defaultDir;
        $this->storageDir = rtrim(str_replace('\\', '/', $baseDir), '/');
        if (!is_dir($this->storageDir)) {
            @mkdir($this->storageDir, 0755, true);
        }
        if (!is_dir($this->storageDir)) {
            $this->storageDir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/smartcart_gemini';
            @mkdir($this->storageDir, 0755, true);
        }

        $this->httpTransport = $httpTransport;
    }

    public function isEnabled(): bool {
        return $this->enabled;
    }

    public function isConfigured(): bool {
        return $this->apiKey !== ''
            && $this->apiKey !== 'YOUR_GEMINI_API_KEY';
    }

    /**
     * Extracts structured search filters from a natural-language shopping query.
     * Returns ['success' => bool, 'source' => 'gemini'|'fallback', 'cached' => bool, 'fallback_reason' => ?string, 'filters' => array|null].
     */
    public function extractSearchIntent(string $query, array $context = []): array {
        if (!$this->isEnabled()) {
            return $this->fallbackResult('GEMINI_DISABLED');
        }
        $cleanQuery = trim(preg_replace('/\s+/', ' ', $query) ?? '');
        if ($cleanQuery === '') {
            return $this->fallbackResult('EMPTY_QUERY');
        }
        if (mb_strlen($cleanQuery, 'UTF-8') > self::MAX_QUERY_LENGTH) {
            return $this->fallbackResult('QUERY_TOO_LONG');
        }

        $normContext = [
            'category' => isset($context['category']) ? trim((string)$context['category']) : '',
            'max_price' => isset($context['max_price']) && is_numeric($context['max_price']) ? (int)$context['max_price'] : 0,
        ];

        $cacheKey = hash('sha256', json_encode([
            'v' => 1,
            'model' => $this->model,
            'q' => mb_strtolower($cleanQuery, 'UTF-8'),
            'ctx' => $normContext,
        ]));

        // 1. Check response cache first (zero quota cost)
        $cached = $this->readCache($cacheKey);
        if ($cached !== null) {
            return [
                'success' => true,
                'source' => 'gemini',
                'cached' => true,
                'fallback_reason' => null,
                'filters' => $cached,
            ];
        }

        // 2. Check key configuration
        if (!$this->isConfigured()) {
            return $this->fallbackResult('GEMINI_NOT_CONFIGURED');
        }

        // 3. Enforce concurrency-safe quota limits before outbound call
        $quotaCheck = $this->consumeQuotaSlot();
        if (!$quotaCheck['allowed']) {
            return $this->fallbackResult($quotaCheck['reason'] ?? 'LOCAL_QUOTA_EXCEEDED');
        }

        // 4. Call Gemini API (structured JSON schema, no retries)
        $prompt = $this->buildSearchPrompt($cleanQuery, $normContext);
        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $prompt]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.1,
                'maxOutputTokens' => 256,
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'category' => ['type' => 'STRING', 'nullable' => true],
                        'brand' => ['type' => 'STRING', 'nullable' => true],
                        'min_price' => ['type' => 'INTEGER', 'nullable' => true],
                        'max_price' => ['type' => 'INTEGER', 'nullable' => true],
                        'keywords' => [
                            'type' => 'ARRAY',
                            'items' => ['type' => 'STRING'],
                        ],
                        'preferences' => [
                            'type' => 'ARRAY',
                            'items' => ['type' => 'STRING'],
                        ],
                        'summary' => ['type' => 'STRING'],
                    ],
                    'required' => ['keywords', 'preferences', 'summary'],
                ],
            ],
        ];

        $httpResult = $this->postToGemini($payload);
        if (!$httpResult['ok']) {
            return $this->fallbackResult($httpResult['error_code'] ?? 'GEMINI_REQUEST_FAILED');
        }

        $parsedFilters = $this->parseAndValidateFilters($httpResult['body']);
        if ($parsedFilters === null) {
            return $this->fallbackResult('GEMINI_MALFORMED_JSON');
        }

        $this->writeCache($cacheKey, $parsedFilters);

        return [
            'success' => true,
            'source' => 'gemini',
            'cached' => false,
            'fallback_reason' => null,
            'filters' => $parsedFilters,
        ];
    }

    /**
     * Reusable server-side structured JSON generation helper for grounded AI features.
     * Preserves cache, key isolation, flock() quota caps, 6s timeout, and fallback behavior.
     */
    public function generateStructuredJson(
        string $cacheNamespace,
        string $cacheIdentity,
        string $prompt,
        array $responseSchema,
        int $maxOutputTokens = 320,
        ?int $cacheTtlOverride = null
    ): array {
        if (!$this->isEnabled()) {
            return $this->fallbackResult('GEMINI_DISABLED');
        }
        $cleanPrompt = trim($prompt);
        if ($cleanPrompt === '') {
            return $this->fallbackResult('EMPTY_PROMPT');
        }

        $cacheKey = hash('sha256', json_encode([
            'v' => 1,
            'ns' => $cacheNamespace,
            'model' => $this->model,
            'id' => $cacheIdentity,
        ]));

        $cached = $this->readCache($cacheKey);
        if ($cached !== null) {
            return [
                'success' => true,
                'source' => 'gemini',
                'cached' => true,
                'fallback_reason' => null,
                'data' => $cached,
            ];
        }

        if (!$this->isConfigured()) {
            return $this->fallbackResult('GEMINI_NOT_CONFIGURED');
        }

        $quotaCheck = $this->consumeQuotaSlot();
        if (!$quotaCheck['allowed']) {
            return $this->fallbackResult($quotaCheck['reason'] ?? 'LOCAL_QUOTA_EXCEEDED');
        }

        $payload = [
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $cleanPrompt]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.2,
                'maxOutputTokens' => max(64, min(1024, $maxOutputTokens)),
                'responseMimeType' => 'application/json',
                'responseSchema' => $responseSchema,
            ],
        ];

        $httpResult = $this->postToGemini($payload);
        if (!$httpResult['ok']) {
            return $this->fallbackResult($httpResult['error_code'] ?? 'GEMINI_REQUEST_FAILED');
        }

        $outer = json_decode($httpResult['body'], true);
        $text = is_array($outer) ? ($outer['candidates'][0]['content']['parts'][0]['text'] ?? null) : null;
        if (!is_string($text) || trim($text) === '') {
            return $this->fallbackResult('GEMINI_MALFORMED_JSON');
        }

        $cleaned = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $cleaned, $m)) {
            $cleaned = trim($m[1]);
        }
        $decoded = json_decode($cleaned, true);
        if (!is_array($decoded)) {
            return $this->fallbackResult('GEMINI_MALFORMED_JSON');
        }

        $this->writeCache($cacheKey, $decoded, $cacheTtlOverride);

        return [
            'success' => true,
            'source' => 'gemini',
            'cached' => false,
            'fallback_reason' => null,
            'data' => $decoded,
        ];
    }

    private function buildSearchPrompt(string $query, array $context): string {
        $cats = implode(', ', self::ALLOWED_CATEGORIES);
        $ctxCat = $context['category'] !== '' ? $context['category'] : 'unspecified';
        $ctxMax = $context['max_price'] > 0 ? (string)$context['max_price'] : 'unspecified';

        return "You are a structured search intent parser for an Indian e-commerce catalog.\n"
            . "Extract ONLY search filters from the user query. Never invent product IDs, product names, prices, ratings, sellers, or URLs.\n"
            . "Allowed categories: [{$cats}] or null.\n"
            . "UI context category: {$ctxCat}. UI context max_price (INR): {$ctxMax}.\n"
            . "User query: \"{$query}\"\n"
            . "Return JSON with: category (one of allowed categories or null), brand (string or null), "
            . "min_price (integer INR or null), max_price (integer INR or null), "
            . "keywords (array of short product/spec terms like '5G', 'camera', 'battery'), "
            . "preferences (array of user priorities), summary (one short sentence describing the search intent).";
    }

    private function postToGemini(array $payload): array {
        if (!$this->isEnabled()) {
            return ['ok' => false, 'status' => 0, 'error_code' => 'GEMINI_DISABLED', 'body' => ''];
        }
        $url = "https://generativelanguage.googleapis.com/v1beta/models/" . rawurlencode($this->model) . ":generateContent";
        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($this->httpTransport !== null) {
            return ($this->httpTransport)($url, $jsonBody, $this->apiKey);
        }

        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'error_code' => 'CURL_MISSING', 'body' => ''];
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['ok' => false, 'status' => 0, 'error_code' => 'GEMINI_NETWORK_ERROR', 'body' => $curlErr];
        }
        if ($httpCode === 429) {
            return ['ok' => false, 'status' => 429, 'error_code' => 'GEMINI_RATE_LIMITED', 'body' => ''];
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            return ['ok' => false, 'status' => $httpCode, 'error_code' => 'GEMINI_HTTP_' . $httpCode, 'body' => ''];
        }

        return ['ok' => true, 'status' => $httpCode, 'error_code' => null, 'body' => (string)$response];
    }

    /**
     * Parses Gemini generateContent response and strictly validates extracted fields.
     */
    public function parseAndValidateFilters(string $rawResponse): ?array {
        $outer = json_decode($rawResponse, true);
        if (!is_array($outer)) {
            return null;
        }

        $text = $outer['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            return null;
        }

        // Strip optional markdown code fences if returned
        $cleaned = trim($text);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $cleaned, $m)) {
            $cleaned = trim($m[1]);
        }

        $data = json_decode($cleaned, true);
        if (!is_array($data)) {
            return null;
        }

        // Validate category against allowlist
        $category = null;
        if (!empty($data['category']) && is_string($data['category'])) {
            foreach (self::ALLOWED_CATEGORIES as $allowed) {
                if (strcasecmp(trim($data['category']), $allowed) === 0) {
                    $category = $allowed;
                    break;
                }
            }
        }

        // Sanitize brand
        $brand = null;
        if (!empty($data['brand']) && is_string($data['brand'])) {
            $b = trim(preg_replace('/[^a-zA-Z0-9\s\-\&\.\']/', '', $data['brand']) ?? '');
            if ($b !== '' && mb_strlen($b, 'UTF-8') <= 40) {
                $brand = $b;
            }
        }

        // Sanitize prices
        $minPrice = (isset($data['min_price']) && is_numeric($data['min_price']) && (int)$data['min_price'] > 0)
            ? (int)$data['min_price']
            : null;
        $maxPrice = (isset($data['max_price']) && is_numeric($data['max_price']) && (int)$data['max_price'] > 0)
            ? (int)$data['max_price']
            : null;

        if ($minPrice !== null && $maxPrice !== null && $minPrice > $maxPrice) {
            $minPrice = null;
        }

        // Sanitize keywords and preferences
        $keywords = $this->sanitizeStringArray($data['keywords'] ?? [], 8, 32);
        $preferences = $this->sanitizeStringArray($data['preferences'] ?? [], 5, 40);

        $summary = '';
        if (!empty($data['summary']) && is_string($data['summary'])) {
            $summary = mb_substr(trim(strip_tags($data['summary'])), 0, 240, 'UTF-8');
        }

        return [
            'category' => $category,
            'brand' => $brand,
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'keywords' => $keywords,
            'preferences' => $preferences,
            'summary' => $summary,
        ];
    }

    private function sanitizeStringArray($items, int $maxItems, int $maxLen): array {
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }
            $clean = trim(preg_replace('/[^a-zA-Z0-9\s\-\.\+\/]/', '', $item) ?? '');
            if ($clean === '' || mb_strlen($clean, 'UTF-8') > $maxLen) {
                continue;
            }
            $key = mb_strtolower($clean, 'UTF-8');
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $clean;
                if (count($out) >= $maxItems) {
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Concurrency-safe daily and per-minute quota check & increment using flock().
     */
    public function consumeQuotaSlot(): array {
        $quotaFile = $this->storageDir . '/gemini_quota.json';
        $fp = @fopen($quotaFile, 'c+');
        if ($fp === false) {
            return ['allowed' => false, 'reason' => 'QUOTA_STORAGE_UNAVAILABLE'];
        }

        try {
            if (!flock($fp, LOCK_EX)) {
                return ['allowed' => false, 'reason' => 'QUOTA_LOCK_FAILED'];
            }

            $raw = stream_get_contents($fp);
            $state = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            if (!is_array($state)) {
                $state = [];
            }

            $today = gmdate('Y-m-d');
            $minute = gmdate('Y-m-d H:i');

            if (($state['day'] ?? '') !== $today) {
                $state['day'] = $today;
                $state['daily_count'] = 0;
            }
            if (($state['minute'] ?? '') !== $minute) {
                $state['minute'] = $minute;
                $state['minute_count'] = 0;
            }

            $dailyCount = (int)($state['daily_count'] ?? 0);
            $minuteCount = (int)($state['minute_count'] ?? 0);

            if ($dailyCount >= $this->dailyCap) {
                return ['allowed' => false, 'reason' => 'DAILY_QUOTA_EXCEEDED', 'daily_count' => $dailyCount];
            }
            if ($minuteCount >= $this->minuteCap) {
                return ['allowed' => false, 'reason' => 'MINUTE_QUOTA_EXCEEDED', 'minute_count' => $minuteCount];
            }

            $state['daily_count'] = $dailyCount + 1;
            $state['minute_count'] = $minuteCount + 1;

            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($state));
            fflush($fp);

            return [
                'allowed' => true,
                'reason' => null,
                'daily_count' => $state['daily_count'],
                'minute_count' => $state['minute_count'],
            ];
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    private function readCache(string $cacheKey): ?array {
        if ($this->cacheTtl <= 0) {
            return null;
        }
        $file = $this->storageDir . '/gemini_cache/' . $cacheKey . '.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['expires_at'], $decoded['filters'])) {
            return null;
        }
        if ((int)$decoded['expires_at'] < time()) {
            @unlink($file);
            return null;
        }
        return is_array($decoded['filters']) ? $decoded['filters'] : null;
    }

    private function writeCache(string $cacheKey, array $filters, ?int $ttlOverride = null): void {
        $ttl = $ttlOverride ?? $this->cacheTtl;
        if ($ttl <= 0) {
            return;
        }
        $dir = $this->storageDir . '/gemini_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $file = $dir . '/' . $cacheKey . '.json';
        $payload = json_encode([
            'expires_at' => time() + $ttl,
            'filters' => $filters,
        ]);
        @file_put_contents($file, $payload, LOCK_EX);
    }

    private function fallbackResult(string $reason): array {
        return [
            'success' => false,
            'source' => 'fallback',
            'cached' => false,
            'fallback_reason' => $reason,
            'filters' => null,
        ];
    }
}
