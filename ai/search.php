<?php
/**
 * Smart Cart AI - Natural-Language Product Search Endpoint
 *
 * Uses Google Gemini (server-side only via GeminiClient) to extract structured
 * search filters, validates them, and executes parameterized SQL against the
 * existing `products` catalog. Falls back to local regex intent parsing when
 * Gemini is unconfigured, quota-limited, or unavailable.
 */

require_once __DIR__ . '/services/GeminiClient.php';

/**
 * Local deterministic fallback parser when Gemini is unavailable or unconfigured.
 */
function parseLocalFallbackFilters(string $query, ?string $explicitCategory = null, ?int $explicitMaxPrice = null): array {
    $qLower = mb_strtolower(trim($query), 'UTF-8');

    $minPrice = null;
    $maxPrice = ($explicitMaxPrice !== null && $explicitMaxPrice > 0) ? $explicitMaxPrice : null;

    if (preg_match('/between\s*(?:₹|rs\.?)?\s*([\d,]+)(?:\s*(k|thousand))?\s*(?:and|to|-)\s*(?:₹|rs\.?)?\s*([\d,]+)(?:\s*(k|thousand))?/i', $qLower, $m)) {
        $n1 = (int)str_replace(',', '', $m[1]) * (!empty($m[2]) ? 1000 : 1);
        $n2 = (int)str_replace(',', '', $m[3]) * (!empty($m[4]) ? 1000 : 1);
        if ($n1 > 0 && $n2 > 0) {
            $minPrice = min($n1, $n2);
            if ($maxPrice === null) {
                $maxPrice = max($n1, $n2);
            }
        }
    }

    if ($minPrice === null && preg_match('/(?:above|over|min|minimum|more than|at least|>=?)\s*(?:₹|rs\.?)?\s*([\d,]+)(?:\s*(k|thousand))?/i', $qLower, $m)) {
        $num = (int)str_replace(',', '', $m[1]);
        $mult = (!empty($m[2])) ? 1000 : 1;
        if ($num > 0) {
            $minPrice = $num * $mult;
        }
    }

    if ($maxPrice === null && preg_match('/(?:under|below|less than|within|max|maximum|upto|up to|<=?)\s*(?:₹|rs\.?)?\s*([\d,]+)(?:\s*(k|thousand))?/i', $qLower, $m)) {
        $num = (int)str_replace(',', '', $m[1]);
        $mult = (!empty($m[2])) ? 1000 : 1;
        if ($num > 0) {
            $maxPrice = $num * $mult;
        }
    } elseif ($maxPrice === null && preg_match('/\b(\d+)\s*k\b/i', $qLower, $m)) {
        $maxPrice = (int)$m[1] * 1000;
    }

    $category = ($explicitCategory !== null && $explicitCategory !== '' && strcasecmp($explicitCategory, 'All') !== 0)
        ? $explicitCategory
        : null;
    if ($category === null) {
        $catMap = [
            'Mobiles' => ['mobile', 'mobiles', 'phone', 'phones', 'smartphone', 'smartphones', '5g', 'android', 'iphone', 'galaxy', 'redmi', 'narzo'],
            'Laptops' => ['laptop', 'laptops', 'notebook', 'macbook', 'ultrabook'],
            'Audio' => ['headphone', 'headphones', 'earphone', 'earphones', 'earbud', 'earbuds', 'speaker', 'speakers', 'tws', 'headset'],
            'Fashion' => ['shirt', 'jeans', 'dress', 'kurta', 'watch', 'watches', 'fashion', 'bag'],
            'Home Appliances' => ['tv', 'television', 'fridge', 'refrigerator', 'washing machine', 'air fryer', 'purifier', 'cooler'],
        ];
        foreach ($catMap as $catName => $syns) {
            foreach ($syns as $syn) {
                if (preg_match('/\b' . preg_quote($syn, '/') . '\b/i', $qLower)) {
                    $category = $catName;
                    break 2;
                }
            }
        }
    }

    $brands = [
        'Samsung', 'Apple', 'OnePlus', 'Redmi', 'Realme', 'Xiaomi', 'Vivo', 'Motorola',
        'Oppo', 'iQOO', 'POCO', 'Nothing', 'Google', 'Dell', 'Asus', 'HP', 'Lenovo',
        'JBL', 'Soundcore', 'boAt', 'Sony', 'LG', 'Philips', 'Dyson'
    ];
    $brand = null;
    foreach ($brands as $b) {
        if (strpos($qLower, strtolower($b)) !== false) {
            $brand = $b;
            break;
        }
    }

    $stopWords = [
        'find', 'show', 'me', 'best', 'good', 'with', 'and', 'for', 'the', 'under', 'below',
        'less', 'than', 'within', 'max', 'maximum', 'min', 'minimum', 'above', 'over', 'between',
        'upto', 'up', 'to', 'rs', 'inr', 'phones', 'phone', 'mobiles', 'mobile', 'smartphones',
        'smartphone', 'laptops', 'laptop', 'headphones', 'headphone', 'earphones', 'earbuds',
        'speakers', 'prices', 'price', 'amazon', 'flipkart', 'need', 'want', 'looking', 'buy',
        'get', 'all', 'available', 'some', 'any', 'ram', 'storage', 'budget', 'top'
    ];
    $tokens = preg_split('/[^a-zA-Z0-9]+/', $qLower) ?: [];
    $keywords = [];
    foreach ($tokens as $tok) {
        if ($tok === '' || in_array($tok, $stopWords, true)) {
            continue;
        }
        if ($brand !== null && strcasecmp($tok, $brand) === 0) {
            continue;
        }
        if (ctype_digit($tok) || preg_match('/^\d+k$/i', $tok)) {
            continue;
        }
        if (!in_array($tok, $keywords, true)) {
            $keywords[] = $tok;
            if (count($keywords) >= 6) {
                break;
            }
        }
    }

    $summaryParts = [];
    if ($brand !== null) {
        $summaryParts[] = $brand;
    }
    $summaryParts[] = $category ?? 'products';
    if (!empty($keywords)) {
        $summaryParts[] = 'matching ' . implode(', ', array_slice($keywords, 0, 3));
    }
    if ($minPrice !== null && $maxPrice !== null) {
        $summaryParts[] = 'between ₹' . number_format($minPrice) . ' and ₹' . number_format($maxPrice);
    } elseif ($maxPrice !== null) {
        $summaryParts[] = 'under ₹' . number_format($maxPrice);
    } elseif ($minPrice !== null) {
        $summaryParts[] = 'above ₹' . number_format($minPrice);
    }

    return [
        'category' => $category,
        'brand' => $brand,
        'min_price' => $minPrice,
        'max_price' => $maxPrice,
        'keywords' => $keywords,
        'preferences' => [],
        'summary' => ucfirst(implode(' ', $summaryParts)),
    ];
}

/**
 * Merges Gemini-extracted filters with explicit UI constraints, giving precedence
 * to explicit UI selections and validating all values before SQL execution.
 */
function mergeValidatedFilters(array $aiFilters, ?string $explicitCategory, ?int $explicitMaxPrice): array {
    $category = ($explicitCategory !== null && $explicitCategory !== '' && strcasecmp($explicitCategory, 'All') !== 0)
        ? $explicitCategory
        : ($aiFilters['category'] ?? null);

    $maxPrice = ($explicitMaxPrice !== null && $explicitMaxPrice > 0)
        ? $explicitMaxPrice
        : ($aiFilters['max_price'] ?? null);

    $minPrice = $aiFilters['min_price'] ?? null;
    if ($minPrice !== null && $maxPrice !== null && $minPrice > $maxPrice) {
        $minPrice = null;
    }

    return [
        'category' => $category,
        'brand' => $aiFilters['brand'] ?? null,
        'min_price' => $minPrice,
        'max_price' => $maxPrice,
        'keywords' => array_values(array_slice($aiFilters['keywords'] ?? [], 0, 6)),
        'preferences' => array_values(array_slice($aiFilters['preferences'] ?? [], 0, 5)),
        'summary' => (string)($aiFilters['summary'] ?? ''),
    ];
}

/**
 * Sanitizes pre-extracted filters supplied by client pagination requests so Gemini is not re-called.
 */
function sanitizeSubmittedFilters(array $raw): array {
    $allowedCats = ['Mobiles', 'Laptops', 'Audio', 'Fashion', 'Home Appliances'];
    $category = null;
    $rawCat = trim((string)($raw['category'] ?? ''));
    foreach ($allowedCats as $allowed) {
        if (strcasecmp($rawCat, $allowed) === 0) {
            $category = $allowed;
            break;
        }
    }

    $brand = isset($raw['brand']) ? trim((string)$raw['brand']) : '';
    $brand = $brand !== '' ? mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $brand) ?? '', 0, 60, 'UTF-8') : null;

    $minPrice = (isset($raw['min_price']) && is_numeric($raw['min_price']) && (int)$raw['min_price'] > 0)
        ? (int)$raw['min_price']
        : null;
    $maxPrice = (isset($raw['max_price']) && is_numeric($raw['max_price']) && (int)$raw['max_price'] > 0)
        ? (int)$raw['max_price']
        : null;

    $keywords = [];
    if (isset($raw['keywords']) && is_array($raw['keywords'])) {
        foreach ($raw['keywords'] as $kw) {
            $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$kw) ?? '');
            if ($clean !== '') {
                $keywords[] = mb_substr($clean, 0, 40, 'UTF-8');
                if (count($keywords) >= 6) break;
            }
        }
    }

    $preferences = [];
    if (isset($raw['preferences']) && is_array($raw['preferences'])) {
        foreach ($raw['preferences'] as $pref) {
            $clean = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)$pref) ?? '');
            if ($clean !== '') {
                $preferences[] = mb_substr($clean, 0, 40, 'UTF-8');
                if (count($preferences) >= 5) break;
            }
        }
    }

    $summary = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string)($raw['summary'] ?? '')) ?? '');
    $summary = mb_substr($summary, 0, 200, 'UTF-8');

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

/**
 * Executes parameterized read-only SQL search against `products` with deterministic pagination
 * and attaches stored Amazon/Flipkart `store_platform_prices` records.
 *
 * @return array{products: array, total_count: int, page: int, page_size: int, total_pages: int, has_more: bool, next_page: ?int}
 */
function executeCatalogSearch(PDO $conn, array $filters, string $sortBy = 'match', int $pageSize = 25, int $page = 1): array {
    $safePageSize = max(1, min(100, $pageSize));
    $safePage = max(1, $page);
    $offset = ($safePage - 1) * $safePageSize;

    $buildWhere = function (bool $requireAllKeywords) use ($filters): array {
        $where = [];
        $params = [];

        if (!empty($filters['category'])) {
            $where[] = "p.category_name = :category";
            $params[':category'] = $filters['category'];
        }
        if (!empty($filters['brand'])) {
            $where[] = "(p.brand LIKE :brand1 OR p.name LIKE :brand2)";
            $params[':brand1'] = '%' . $filters['brand'] . '%';
            $params[':brand2'] = '%' . $filters['brand'] . '%';
        }
        if (!empty($filters['min_price']) && (int)$filters['min_price'] > 0) {
            $where[] = "p.numeric_price >= :min_price";
            $params[':min_price'] = (int)$filters['min_price'];
        }
        if (!empty($filters['max_price']) && (int)$filters['max_price'] > 0) {
            $where[] = "p.numeric_price <= :max_price";
            $params[':max_price'] = (int)$filters['max_price'];
        }

        $keywords = $filters['keywords'] ?? [];
        if (!empty($keywords)) {
            $kwClauses = [];
            foreach ($keywords as $idx => $kw) {
                $kParam = ":kw_{$idx}";
                $spacedGb = preg_replace('/^(\d+)\s*(gb|tb)$/i', '$1 $2', $kw);
                if ($spacedGb !== null && strcasecmp($spacedGb, $kw) !== 0) {
                    $kwClauses[] = "(p.name LIKE {$kParam}_1 OR p.name LIKE {$kParam}_1s OR p.brand LIKE {$kParam}_2 OR p.subcategory LIKE {$kParam}_3 OR p.description LIKE {$kParam}_4 OR p.description LIKE {$kParam}_4s OR p.specs LIKE {$kParam}_5 OR p.specs LIKE {$kParam}_5s OR p.best_for LIKE {$kParam}_6 OR EXISTS (SELECT 1 FROM product_needs pn WHERE pn.product_id = p.id AND pn.need_tag LIKE {$kParam}_7))";
                    $spacedLike = '%' . $spacedGb . '%';
                    $params["{$kParam}_1s"] = $spacedLike;
                    $params["{$kParam}_4s"] = $spacedLike;
                    $params["{$kParam}_5s"] = $spacedLike;
                } else {
                    $kwClauses[] = "(p.name LIKE {$kParam}_1 OR p.brand LIKE {$kParam}_2 OR p.subcategory LIKE {$kParam}_3 OR p.description LIKE {$kParam}_4 OR p.specs LIKE {$kParam}_5 OR p.best_for LIKE {$kParam}_6 OR EXISTS (SELECT 1 FROM product_needs pn WHERE pn.product_id = p.id AND pn.need_tag LIKE {$kParam}_7))";
                }
                $likeVal = '%' . $kw . '%';
                for ($j = 1; $j <= 7; $j++) {
                    $params["{$kParam}_{$j}"] = $likeVal;
                }
            }
            $joiner = $requireAllKeywords ? " AND " : " OR ";
            $where[] = "(" . implode($joiner, $kwClauses) . ")";
        }

        return [$where, $params];
    };

    $runCount = function (array $where, array $params) use ($conn): int {
        $sql = "SELECT COUNT(DISTINCT p.id) FROM products p";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    };

    [$where, $params] = $buildWhere(true);
    $totalCount = $runCount($where, $params);
    if ($totalCount === 0 && count($filters['keywords'] ?? []) > 1) {
        [$where, $params] = $buildWhere(false);
        $totalCount = $runCount($where, $params);
    }

    $totalPages = $totalCount > 0 ? (int)ceil($totalCount / $safePageSize) : 0;

    $products = [];
    if ($totalCount > 0 && $offset < $totalCount) {
        $sql = "SELECT DISTINCT p.* FROM products p";
        if (!empty($where)) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }

        switch (strtolower($sortBy)) {
            case 'price: low to high':
            case 'price_asc':
                $sql .= " ORDER BY p.numeric_price ASC, p.id ASC";
                break;
            case 'price: high to low':
            case 'price_desc':
                $sql .= " ORDER BY p.numeric_price DESC, p.id ASC";
                break;
            case 'rating':
                $sql .= " ORDER BY p.rating DESC, p.review_count DESC, p.id ASC";
                break;
            case 'match':
            case 'popularity':
            default:
                $sql .= " ORDER BY p.match_percentage DESC, p.value_score DESC, p.id ASC";
                break;
        }

        $sql .= " LIMIT {$safePageSize} OFFSET {$offset}";
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $needsStmt = $conn->prepare("SELECT need_tag FROM product_needs WHERE product_id = :pid");
    $storeStmt = $conn->prepare("SELECT platform, price, in_stock, product_url, last_synced_at FROM store_platform_prices WHERE product_id = :pid AND platform IN ('amazon', 'flipkart')");
    $staleCutoff = time() - (7 * 86400);

    foreach ($products as &$p) {
        $p['numeric_price'] = (int)$p['numeric_price'];
        $p['stock_quantity'] = (int)$p['stock_quantity'];
        $p['match_percentage'] = (int)$p['match_percentage'];
        $p['review_count'] = (int)$p['review_count'];
        $p['value_score'] = (float)$p['value_score'];
        $p['rating'] = (string)$p['rating'];
        $p['is_available'] = $p['stock_quantity'] > 0;
        $p['stock_status'] = $p['is_available'] ? "In Stock" : "Unavailable";

        $needsStmt->execute([':pid' => $p['id']]);
        $p['needs'] = $needsStmt->fetchAll(PDO::FETCH_COLUMN);

        $storeStmt->execute([':pid' => $p['id']]);
        $storeRows = $storeStmt->fetchAll(PDO::FETCH_ASSOC);
        $storePrices = [
            'amazon' => [
                'available' => false,
                'price' => null,
                'price_formatted' => 'Unavailable',
                'product_url' => null,
                'last_synced_at' => null,
                'is_stale' => false,
                'in_stock' => false,
                'data_source' => 'unavailable',
            ],
            'flipkart' => [
                'available' => false,
                'price' => null,
                'price_formatted' => 'Unavailable',
                'product_url' => null,
                'last_synced_at' => null,
                'is_stale' => false,
                'in_stock' => false,
                'data_source' => 'unavailable',
            ],
        ];
        foreach ($storeRows as $sr) {
            $plat = strtolower((string)($sr['platform'] ?? ''));
            if ($plat !== 'amazon' && $plat !== 'flipkart') continue;
            $pr = (int)($sr['price'] ?? 0);
            if ($pr <= 0) continue;
            $synced = !empty($sr['last_synced_at']) ? (string)$sr['last_synced_at'] : null;
            $ts = $synced !== null ? strtotime($synced) : false;
            $isStale = ($ts !== false && $ts < $staleCutoff);
            $url = !empty($sr['product_url']) ? trim((string)$sr['product_url']) : null;
            $storePrices[$plat] = [
                'available' => true,
                'price' => $pr,
                'price_formatted' => '₹' . number_format($pr),
                'product_url' => $url,
                'last_synced_at' => $synced,
                'is_stale' => $isStale,
                'in_stock' => (bool)($sr['in_stock'] ?? true),
                'data_source' => 'scraped_dataset',
            ];
        }
        $p['store_prices'] = $storePrices;
    }

    $hasMore = ($offset + count($products)) < $totalCount;
    $nextPage = $hasMore ? ($safePage + 1) : null;

    return [
        'products' => $products,
        'total_count' => $totalCount,
        'page' => $safePage,
        'page_size' => $safePageSize,
        'total_pages' => $totalPages,
        'has_more' => $hasMore,
        'next_page' => $nextPage,
    ];
}

/**
 * Extracts client IP safely from REMOTE_ADDR without trusting spoofable forwarding headers.
 */
function getSafeClientIp(): string {
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
        return $ip;
    }
    return 'cli';
}

/**
 * Concurrency-safe per-IP per-minute throttling stored outside webroot using hashed IPs.
 */
function checkPerIpAiRateLimit(string $clientIp, ?string $storageDir = null, int $maxPerMinute = 15): array {
    $baseDir = $storageDir ?: (getenv('SMARTCART_LOG_DIR') ?: 'C:/xampp/smartcart_logs');
    $dir = rtrim(str_replace('\\', '/', $baseDir), '/');
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    if (!is_dir($dir)) {
        $dir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/smartcart_gemini';
        @mkdir($dir, 0755, true);
    }

    $file = $dir . '/gemini_ip_ratelimit.json';
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return ['allowed' => false, 'reason' => 'RATE_LIMIT_STORAGE_UNAVAILABLE'];
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            return ['allowed' => false, 'reason' => 'RATE_LIMIT_LOCK_FAILED'];
        }

        $raw = stream_get_contents($fp);
        $state = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
        if (!is_array($state)) {
            $state = [];
        }

        $minute = gmdate('Y-m-d H:i');
        $ipHash = hash('sha256', 'smartcart_rl_' . $clientIp);

        // Keep only current minute bucket to prevent unbounded file growth
        $currentBucket = (isset($state['minute']) && $state['minute'] === $minute && is_array($state['counts'] ?? null))
            ? $state['counts']
            : [];

        $count = (int)($currentBucket[$ipHash] ?? 0);
        if ($count >= $maxPerMinute) {
            return ['allowed' => false, 'reason' => 'IP_RATE_LIMITED', 'count' => $count];
        }

        $currentBucket[$ipHash] = $count + 1;
        $newState = ['minute' => $minute, 'counts' => $currentBucket];

        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($newState));
        fflush($fp);

        return ['allowed' => true, 'reason' => null, 'count' => $currentBucket[$ipHash]];
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

/**
 * Orchestrates AI search intent extraction + validated catalog lookup.
 */
function handleAiSearchRequest(PDO $conn, array $input, ?GeminiClient $geminiClient = null, array $rateLimitOpts = []): array {
    $query = trim((string)($input['query'] ?? $input['q'] ?? ''));
    $category = isset($input['category']) ? trim((string)$input['category']) : '';
    $maxPrice = (isset($input['max_price']) && is_numeric($input['max_price']) && (int)$input['max_price'] > 0)
        ? (int)$input['max_price']
        : null;
    $sortBy = trim((string)($input['sort_by'] ?? 'match'));

    $page = 1;
    if (isset($input['page']) && $input['page'] !== '') {
        $rawPage = $input['page'];
        $parsedPage = is_int($rawPage) ? $rawPage : (is_string($rawPage) && preg_match('/^-?\d+$/', trim($rawPage)) ? (int)trim($rawPage) : null);
        if ($parsedPage === null || $parsedPage < 1) {
            return [
                '_http_code' => 400,
                'status' => 'error',
                'success' => false,
                'error_code' => 'INVALID_PAGE_PARAMETER',
                'message' => 'Parameter "page" must be a positive integer (>= 1).',
            ];
        }
        $page = $parsedPage;
    }

    $pageSize = 25;
    if (isset($input['page_size']) && is_numeric($input['page_size'])) {
        $pageSize = (int)$input['page_size'];
    } elseif (isset($input['limit']) && is_numeric($input['limit'])) {
        $pageSize = (int)$input['limit'];
    }
    $pageSize = max(1, min(100, $pageSize));

    $submittedFilters = (isset($input['filters']) && is_array($input['filters']))
        ? $input['filters']
        : ((isset($input['parsed_filters']) && is_array($input['parsed_filters'])) ? $input['parsed_filters'] : null);

    if ($query === '' && $submittedFilters === null && ($category === '' || strcasecmp($category, 'All') === 0) && $maxPrice === null) {
        return [
            '_http_code' => 400,
            'status' => 'error',
            'success' => false,
            'message' => 'Query parameter "query" or filter is required.',
        ];
    }

    $normalizedQuery = trim(preg_replace('/\s+/', ' ', $query) ?? '');
    $isOversized = mb_strlen($normalizedQuery, 'UTF-8') > GeminiClient::MAX_QUERY_LENGTH;

    if ($submittedFilters !== null) {
        // Pagination or client-supplied filter reuse: skip Gemini call completely
        $aiSource = 'cached_filters';
        $fallbackReason = null;
        $aiCached = true;
        $rawFilters = sanitizeSubmittedFilters($submittedFilters);
    } else {
        $client = $geminiClient ?? new GeminiClient();

        if ($normalizedQuery === '') {
            $aiResult = ['success' => false, 'source' => 'fallback', 'cached' => false, 'fallback_reason' => 'EMPTY_QUERY', 'filters' => null];
        } elseif ($isOversized) {
            $aiResult = ['success' => false, 'source' => 'fallback', 'cached' => false, 'fallback_reason' => 'QUERY_TOO_LONG', 'filters' => null];
        } else {
            $clientIp = (string)($rateLimitOpts['client_ip'] ?? getSafeClientIp());
            $rlDir = $rateLimitOpts['storage_dir'] ?? null;
            $rlMax = (int)($rateLimitOpts['max_per_minute'] ?? 15);
            $rlCheck = checkPerIpAiRateLimit($clientIp, $rlDir, $rlMax);
            if (!$rlCheck['allowed']) {
                $aiResult = ['success' => false, 'source' => 'fallback', 'cached' => false, 'fallback_reason' => $rlCheck['reason'] ?? 'IP_RATE_LIMITED', 'filters' => null];
            } else {
                $aiResult = $client->extractSearchIntent($normalizedQuery, ['category' => $category, 'max_price' => $maxPrice]);
            }
        }

        if ($aiResult['success'] && is_array($aiResult['filters'])) {
            $aiSource = 'gemini';
            $fallbackReason = null;
            $rawFilters = $aiResult['filters'];
        } else {
            $aiSource = 'fallback';
            $fallbackReason = $aiResult['fallback_reason'] ?? 'FALLBACK_USED';
            $fallbackQuery = $isOversized ? mb_substr($normalizedQuery, 0, GeminiClient::MAX_QUERY_LENGTH, 'UTF-8') : $normalizedQuery;
            $rawFilters = parseLocalFallbackFilters($fallbackQuery, $category, $maxPrice);
        }
        $aiCached = (bool)($aiResult['cached'] ?? false);
    }

    $validatedFilters = mergeValidatedFilters($rawFilters, $category, $maxPrice);
    $searchResult = executeCatalogSearch($conn, $validatedFilters, $sortBy, $pageSize, $page);
    $products = $searchResult['products'];

    return [
        '_http_code' => 200,
        'status' => 'success',
        'success' => true,
        'ai_source' => $aiSource,
        'fallback_reason' => $fallbackReason,
        'cached' => $aiCached,
        'query' => $query,
        'parsed_filters' => $validatedFilters,
        'page' => $searchResult['page'],
        'page_size' => $searchResult['page_size'],
        'total_count' => $searchResult['total_count'],
        'total_pages' => $searchResult['total_pages'],
        'has_more' => $searchResult['has_more'],
        'next_page' => $searchResult['next_page'],
        'count' => count($products),
        'products' => $products,
    ];
}

if (!defined('SMARTCART_AI_SEARCH_LIB_ONLY')) {
    header("Content-Type: application/json; charset=UTF-8");
    require_once __DIR__ . '/../config/db.php';

    $rawInput = file_get_contents("php://input");
    $data = json_decode($rawInput, true);
    if (!is_array($data)) {
        $data = $_GET;
    }

    try {
        $response = handleAiSearchRequest($conn, $data);
        $code = (int)($response['_http_code'] ?? 200);
        unset($response['_http_code']);
        http_response_code($code);
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'AI search query failed.',
        ]);
    }
}
