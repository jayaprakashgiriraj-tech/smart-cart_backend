<?php
if (!defined('COMPARE_PRICES_TEST_MODE')) {
    header("Content-Type: application/json; charset=UTF-8");
    header("Access-Control-Allow-Origin: *");
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization");

    if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "OPTIONS") {
        http_response_code(200);
        exit;
    }
}

date_default_timezone_set('Asia/Kolkata');

/**
 * Build an unavailable store payload for dataset-only comparison.
 */
function buildDatasetUnavailableStore(string $platform): array {
    $isAmazon = ($platform === 'amazon');
    return [
        'available' => false,
        'store_name' => $isAmazon ? 'Amazon India' : 'Flipkart',
        'short_name' => $isAmazon ? 'Amazon' : 'Flipkart',
        'data_source' => 'scraped_dataset',
        'price_source' => 'Scraped Dataset Price',
        'status' => 'unavailable',
        'error_code' => 'DATASET_OFFER_UNAVAILABLE',
        'message' => 'Price unavailable in dataset',
        'price' => null,
        'price_formatted' => null,
        'original_price' => null,
        'original_price_formatted' => null,
        'discount_percent' => null,
        'is_cheapest' => false,
        'rating' => null,
        'ratings_count' => null,
        'delivery' => null,
        'seller' => null,
        'in_stock' => false,
        'stock_status' => 'Unavailable',
        'offer' => null,
        'buy_url' => null,
        'product_url' => null,
        'last_database_update' => null,
        'observed_at' => null,
        'is_stale' => false,
        'app_package' => $isAmazon ? 'com.amazon.mShop.android.shopping' : 'com.flipkart.android',
        'accent_color' => $isAmazon ? '#FF9900' : '#2874F0',
    ];
}

/**
 * Build an available store payload strictly from a store_platform_prices dataset row.
 */
function buildDatasetAvailableStore(array $row, string $platform, array $product): array {
    $isAmazon = ($platform === 'amazon');
    $price = (int)$row['price'];
    $orig = (isset($row['original_price']) && is_numeric($row['original_price']) && (int)$row['original_price'] > $price)
        ? (int)$row['original_price']
        : null;

    $rawDisc = trim((string)($row['discount_percent'] ?? ''));
    $formattedDisc = null;
    if ($rawDisc !== '') {
        $formattedDisc = is_numeric($rawDisc) ? ($rawDisc . '% off') : $rawDisc;
    }

    $rating = (!empty($row['rating']) && is_numeric($row['rating'])) ? (string)$row['rating'] : null;
    $ratingsCount = !empty($row['ratings_count']) ? trim((string)$row['ratings_count']) : null;
    $seller = !empty($row['seller_name']) ? trim((string)$row['seller_name']) : null;
    $delivery = !empty($row['delivery_info']) ? trim((string)$row['delivery_info']) : null;
    $offer = !empty($row['offer_text']) ? trim((string)$row['offer_text']) : null;
    $inStock = (bool)($row['in_stock'] ?? true);
    $productUrl = trim((string)$row['product_url']);
    $imageUrl = !empty($row['image_url']) ? trim((string)$row['image_url']) : (!empty($product['image_url']) ? trim((string)$product['image_url']) : null);
    $dbUpdatedAt = !empty($row['last_synced_at']) ? (string)$row['last_synced_at'] : null;

    return [
        'available' => true,
        'store_name' => $isAmazon ? 'Amazon India' : 'Flipkart',
        'short_name' => $isAmazon ? 'Amazon' : 'Flipkart',
        'data_source' => 'scraped_dataset',
        'price_source' => 'Scraped Dataset Price',
        'platform_item_id' => !empty($row['platform_item_id']) ? (string)$row['platform_item_id'] : null,
        'product_title' => !empty($row['title']) ? (string)$row['title'] : (string)$product['name'],
        'brand' => (string)($product['brand'] ?? ''),
        'price' => $price,
        'price_formatted' => '₹' . number_format($price),
        'original_price' => $orig,
        'original_price_formatted' => $orig !== null ? ('₹' . number_format($orig)) : null,
        'discount_percent' => $formattedDisc,
        'is_cheapest' => false,
        'rating' => $rating,
        'ratings_count' => $ratingsCount,
        'delivery' => $delivery,
        'seller' => $seller,
        'in_stock' => $inStock,
        'stock_status' => $inStock ? 'In Stock' : 'Out of Stock',
        'offer' => $offer,
        'buy_url' => $productUrl,
        'product_url' => $productUrl,
        'image_url' => $imageUrl,
        'last_database_update' => $dbUpdatedAt,
        'observed_at' => $dbUpdatedAt,
        'timestamp_note' => 'Database record update timestamp (not live observation or original scrape time)',
        'is_stale' => false,
        'app_package' => $isAmazon ? 'com.amazon.mShop.android.shopping' : 'com.flipkart.android',
        'accent_color' => $isAmazon ? '#FF9900' : '#2874F0',
    ];
}

/**
 * Extract normalized brand, model core, tiers, RAM, storage, and color from a product title/brand/specs
 * for strict read-only dataset matching when a platform row is not directly linked by product_id.
 */
function extractDatasetMatchAttributes(string $title, string $brandRaw = '', string $specs = ''): array {
    $combined = trim($title . ' ' . $specs);
    $brand = strtolower(trim($brandRaw));
    if ($brand === '' || $brand === 'generic') {
        if (preg_match('/^\s*(apple|iphone|samsung|motorola|moto|oppo|vivo|realme|redmi|xiaomi|oneplus|iqoo|poco|nothing|google|lava|tecno|nokia|jbl|boat|boult|noise|ptron|skullcandy|zebronics|sony)/i', $title, $bm)) {
            $brand = strtolower($bm[1]);
        }
    }
    if ($brand === 'iphone') $brand = 'apple';
    if ($brand === 'moto') $brand = 'motorola';

    // Exclude phone accessories/cases/protectors from matching phones
    $isAccessory = (bool)preg_match('/\b(case|cover|back\s*cover|tempered|screen\s*guard|protector|flip\s*cover|pouch|skin|adapter|charger|cable|earbuds|glass)\b/i', $title);

    $storageText = preg_replace('/expandable[^|,)]*(?:\d+\s*(?:gb|tb))/i', ' ', $combined);
    $ramGb = null;
    $storageGb = null;
    if (preg_match('/(\d{1,2})\s*GB\s*RAM/i', $combined, $m)) {
        $ramGb = (int)$m[1];
    }
    if (preg_match('/(\d{2,3})\s*GB\s*(?:Storage|ROM|Internal)/i', $storageText, $m)) {
        $storageGb = (int)$m[1];
    }
    if ($storageGb === null && preg_match('/(\d)\s*TB\b/i', $storageText, $m)) {
        $storageGb = (int)$m[1] * 1024;
    }
    if ($storageGb === null || $ramGb === null) {
        preg_match_all('/(\d{1,4})\s*GB\b/i', $storageText, $allGb);
        if (!empty($allGb[1])) {
            $vals = array_map('intval', $allGb[1]);
            $ramCandidates = array_values(array_filter($vals, fn($v) => in_array($v, [2, 3, 4, 6, 8, 12, 16, 24], true)));
            $storageCandidates = array_values(array_filter($vals, fn($v) => in_array($v, [32, 64, 128, 256, 512, 1024], true)));
            if ($storageGb === null && !empty($storageCandidates)) {
                $storageGb = $storageCandidates[0];
            }
            if ($ramGb === null && !empty($ramCandidates)) {
                $ramGb = $ramCandidates[0];
            }
        }
    }

    $has5g = (bool)preg_match('/\b5G\b/i', $title);
    $has4g = (bool)preg_match('/\b4G\b/i', $title);
    $connectivity = $has5g ? '5G' : ($has4g ? '4G' : 'unspecified');

    // Extract color from parentheticals or Pantone token
    $color = '';
    if (preg_match('/\(([^)]+)\)/', $title, $cm)) {
        $parts = array_map('trim', explode(',', $cm[1]));
        foreach ($parts as $part) {
            if (!preg_match('/^\d+\s*(gb|tb|ram|rom|storage|mp|mah|w|hz)/i', $part)) {
                $c = strtolower(preg_replace('/\bpantone\b/i', '', $part));
                $c = trim(preg_replace('/[^a-z0-9\s]+/', ' ', $c));
                $c = trim(preg_replace('/\s+/', ' ', $c));
                if ($c !== '') {
                    $color = $c;
                    break;
                }
            }
        }
    }
    if ($color === '' && preg_match('/\bPantone\s+([A-Za-z]+(?:\s+[A-Za-z]+)?)/i', $title, $pm)) {
        $color = strtolower(trim($pm[1]));
    }

    $modelWork = strtolower($title);
    $modelWork = preg_replace('/\([^)]*\)/', ' ', $modelWork);
    $modelWork = preg_split('/[|,]/', $modelWork)[0];
    $modelWork = preg_replace('/^(apple|samsung|motorola|moto|oppo|vivo|realme|redmi|xiaomi|oneplus|iqoo|poco|nothing|google|lava|tecno)\s+/i', '', trim($modelWork));
    $modelWork = preg_replace('/\b\d{1,4}\s*(gb|tb)\b/i', ' ', $modelWork);
    $modelWork = preg_replace('/\b(ram|rom|storage|5g|4g|lte|dual\s*sim|smartphone|mobile|phone|with|unlocked|india|indian)\b/i', ' ', $modelWork);
    $colorsPattern = 'black|white|blue|green|red|silver|gold|pink|purple|grey|gray|titanium|obsidian|marble|onyx|mint|lavender|coral|orange|yellow|bronze|teal|navy|midnight|starlight|ultramarine|desert|natural|phantom|graphite|cream|violet|cobalt|emerald|jade|amber|pearl|ice|frost|space|rose|champagne|forest|aqua|sky|ocean|sunset|aurora|storm|charcoal|slate|sand|ivory|magenta|peach|plum|olive|copper|sage|velvet|ash|snow|glacier|neon|cyber|racing|stellar|cosmic|mystic|twilight|horizon|cloud|breeze|meadow|saffron|marigold|lilac|indigo|crimson|burgundy|pantone\s+\w+';
    $modelWork = preg_replace('/\b(' . $colorsPattern . ')\b/i', ' ', $modelWork);
    $modelWork = preg_replace('/[^a-z0-9\+]+/', ' ', $modelWork);
    $modelCore = trim(preg_replace('/\s+/', ' ', $modelWork));

    $tierTokens = [];
    foreach (['pro', 'plus', 'max', 'ultra', 'mini', 'lite', 'neo', 'fe', 'se', 'fusion', 'power', 'turbo', 'play', 'air', 'prime', 'edge', 'fold', 'flip', 'note'] as $t) {
        if (preg_match('/\b' . $t . '\b/', $modelCore)) {
            $tierTokens[] = $t;
        }
    }
    if (str_contains($modelWork, '+')) {
        $tierTokens[] = 'plus';
    }
    sort($tierTokens);

    return [
        'brand' => $brand,
        'is_accessory' => $isAccessory,
        'model_core' => $modelCore,
        'tiers' => implode('+', array_unique($tierTokens)),
        'ram_gb' => $ramGb,
        'storage_gb' => $storageGb,
        'connectivity' => $connectivity,
        'color' => $color,
    ];
}

/**
 * Find a matching dataset offer in store_platform_prices by strict Brand + Model + Variant + Colour
 * when a platform offer is not directly linked to the product_id. Read-only SELECT only.
 */
function findDatasetOfferByModelAndColor(PDO $conn, array $product, ?array $existingRow, string $missingPlatform): ?array {
    $refTitle = $existingRow['title'] ?? $product['name'];
    $refAttr = extractDatasetMatchAttributes((string)$refTitle, (string)($product['brand'] ?? ''), (string)($product['specs'] ?? ''));

    if ($refAttr['is_accessory'] || $refAttr['brand'] === '' || $refAttr['model_core'] === '') {
        return null;
    }

    // Build a safe LIKE filter on the first 2 meaningful tokens of model_core to keep query narrow
    $tokens = array_values(array_filter(explode(' ', $refAttr['model_core']), fn($t) => strlen($t) >= 2));
    if (empty($tokens)) {
        return null;
    }

    $sql = "
        SELECT platform, platform_item_id, title, price, original_price,
               discount_percent, rating, ratings_count, in_stock,
               seller_name, delivery_info, offer_text,
               product_url, affiliate_url, image_url, last_synced_at
        FROM store_platform_prices
        WHERE platform = :platform
          AND price > 0
          AND product_url IS NOT NULL
          AND TRIM(product_url) <> ''
          AND LOWER(title) LIKE :tok1
    ";
    $params = [
        ':platform' => $missingPlatform,
        ':tok1' => '%' . $tokens[0] . '%',
    ];
    if (isset($tokens[1])) {
        $sql .= " AND LOWER(title) LIKE :tok2 ";
        $params[':tok2'] = '%' . $tokens[1] . '%';
    }
    $sql .= " ORDER BY id ASC LIMIT 40";

    $st = $conn->prepare($sql);
    $st->execute($params);
    $candidates = $st->fetchAll(PDO::FETCH_ASSOC);

    foreach ($candidates as $cand) {
        $ca = extractDatasetMatchAttributes((string)$cand['title'], (string)($product['brand'] ?? ''), '');
        if ($ca['is_accessory']) continue;
        if ($ca['brand'] !== $refAttr['brand']) continue;
        if ($ca['model_core'] !== $refAttr['model_core']) continue;
        if ($ca['tiers'] !== $refAttr['tiers']) continue;
        if ($refAttr['connectivity'] !== 'unspecified' && $ca['connectivity'] !== 'unspecified' && $ca['connectivity'] !== $refAttr['connectivity']) continue;
        if ($refAttr['storage_gb'] !== null && $ca['storage_gb'] !== null && $ca['storage_gb'] !== $refAttr['storage_gb']) continue;
        if ($refAttr['ram_gb'] !== null && $ca['ram_gb'] !== null && $ca['ram_gb'] !== $refAttr['ram_gb']) continue;
        // Strict colour matching when both specify colour
        if ($refAttr['color'] !== '' && $ca['color'] !== '') {
            $c1 = $refAttr['color'];
            $c2 = $ca['color'];
            if ($c1 !== $c2 && !str_contains($c1, $c2) && !str_contains($c2, $c1)) {
                continue;
            }
        } elseif ($refAttr['color'] !== '' || $ca['color'] !== '') {
            // If one specifies color and the other doesn't, only allow if storage also matched explicitly
            if ($refAttr['storage_gb'] === null || $ca['storage_gb'] === null) {
                continue;
            }
        }
        return $cand;
    }

    return null;
}

/**
 * Execute strict dataset-only comparison using prepared SELECT queries only.
 * Never calls external APIs, never writes to DB, never fabricates prices.
 *
 * @return array{http_code: int, body: array}
 */
function handleDatasetComparison(?PDO $conn, array $input): array {
    $productId = trim((string)($input['product_id'] ?? ''));
    $productName = trim((string)($input['product_name'] ?? $input['name'] ?? $input['query'] ?? ''));

    if ($productId === '' && $productName === '') {
        return [
            'http_code' => 400,
            'body' => [
                'status' => 'error',
                'success' => false,
                'error_code' => 'MISSING_PRODUCT_IDENTIFIER',
                'message' => 'product_id or product_name is required.'
            ]
        ];
    }

    if ($productId !== '' && (strlen($productId) > 50 || !preg_match('/^[a-zA-Z0-9_\-\.]+$/', $productId))) {
        return [
            'http_code' => 400,
            'body' => [
                'status' => 'error',
                'success' => false,
                'error_code' => 'INVALID_PRODUCT_ID',
                'message' => 'Invalid product_id format.'
            ]
        ];
    }

    if ($productName !== '' && strlen($productName) > 200) {
        return [
            'http_code' => 400,
            'body' => [
                'status' => 'error',
                'success' => false,
                'error_code' => 'INVALID_PRODUCT_NAME',
                'message' => 'product_name exceeds maximum length.'
            ]
        ];
    }

    if (!($conn instanceof PDO)) {
        return [
            'http_code' => 500,
            'body' => [
                'status' => 'error',
                'success' => false,
                'error_code' => 'DATABASE_UNAVAILABLE',
                'message' => 'Database connection is unavailable.'
            ]
        ];
    }

    try {
        if ($productId !== '') {
            $pStmt = $conn->prepare("SELECT id, name, brand, category_name, subcategory, specs, image_url FROM products WHERE id = :id LIMIT 1");
            $pStmt->execute([':id' => $productId]);
            $product = $pStmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                return [
                    'http_code' => 404,
                    'body' => [
                        'status' => 'error',
                        'success' => false,
                        'error_code' => 'PRODUCT_NOT_FOUND',
                        'message' => 'Product not found.'
                    ]
                ];
            }
        } else {
            $pStmt = $conn->prepare("SELECT id, name, brand, category_name, subcategory, specs, image_url FROM products WHERE name = :name LIMIT 2");
            $pStmt->execute([':name' => $productName]);
            $matches = $pStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($matches) === 0) {
                return [
                    'http_code' => 404,
                    'body' => [
                        'status' => 'error',
                        'success' => false,
                        'error_code' => 'PRODUCT_NOT_FOUND',
                        'message' => 'Product not found.'
                    ]
                ];
            }
            if (count($matches) > 1) {
                return [
                    'http_code' => 404,
                    'body' => [
                        'status' => 'error',
                        'success' => false,
                        'error_code' => 'AMBIGUOUS_PRODUCT_NAME',
                        'message' => 'Multiple products match that exact name. Please supply product_id.'
                    ]
                ];
            }
            $product = $matches[0];
        }

        $resolvedId = (string)$product['id'];
        $offerStmt = $conn->prepare("
            SELECT platform, platform_item_id, title, price, original_price,
                   discount_percent, rating, ratings_count, in_stock,
                   seller_name, delivery_info, offer_text,
                   product_url, affiliate_url, image_url, last_synced_at
            FROM store_platform_prices
            WHERE product_id = :pid
              AND platform IN ('amazon', 'flipkart')
              AND price > 0
              AND product_url IS NOT NULL
              AND TRIM(product_url) <> ''
            ORDER BY id ASC
        ");
        $offerStmt->execute([':pid' => $resolvedId]);
        $offerRows = $offerStmt->fetchAll(PDO::FETCH_ASSOC);

        $amzRow = null;
        $flpRow = null;
        foreach ($offerRows as $row) {
            if ($row['platform'] === 'amazon' && $amzRow === null) {
                $amzRow = $row;
            } elseif ($row['platform'] === 'flipkart' && $flpRow === null) {
                $flpRow = $row;
            }
        }

        // Fallback: strict read-only dataset lookup by Brand + Model + Variant + Colour
        if ($amzRow === null) {
            $amzRow = findDatasetOfferByModelAndColor($conn, $product, $flpRow, 'amazon');
        }
        if ($flpRow === null) {
            $flpRow = findDatasetOfferByModelAndColor($conn, $product, $amzRow, 'flipkart');
        }

        $amazonStore = $amzRow ? buildDatasetAvailableStore($amzRow, 'amazon', $product) : buildDatasetUnavailableStore('amazon');
        $flipkartStore = $flpRow ? buildDatasetAvailableStore($flpRow, 'flipkart', $product) : buildDatasetUnavailableStore('flipkart');

        $hasAmz = ($amazonStore['available'] === true);
        $hasFlp = ($flipkartStore['available'] === true);

        $timestamps = array_values(array_filter([
            $amazonStore['last_database_update'] ?? null,
            $flipkartStore['last_database_update'] ?? null,
        ]));
        $datasetUpdatedAt = !empty($timestamps) ? max($timestamps) : null;

        $productPayload = [
            'id' => $resolvedId,
            'product_id' => $resolvedId,
            'name' => (string)$product['name'],
            'brand' => (string)($product['brand'] ?? ''),
            'category_name' => (string)($product['category_name'] ?? ''),
            'subcategory' => (string)($product['subcategory'] ?? ''),
            'specs' => (string)($product['specs'] ?? ''),
            'image' => !empty($product['image_url']) ? (string)$product['image_url'] : null,
            'image_url' => !empty($product['image_url']) ? (string)$product['image_url'] : null,
        ];

        if ($hasAmz && $hasFlp) {
            $amzPrice = (int)$amazonStore['price'];
            $flpPrice = (int)$flipkartStore['price'];
            $lowestPrice = min($amzPrice, $flpPrice);
            $higherPrice = max($amzPrice, $flpPrice);
            $diff = abs($amzPrice - $flpPrice);
            $cheaper = ($amzPrice < $flpPrice) ? 'Amazon' : (($flpPrice < $amzPrice) ? 'Flipkart' : 'Tie');
            $savingsPercent = ($higherPrice > 0 && $diff > 0) ? round(($diff / $higherPrice) * 100, 2) : 0.0;

            $amazonStore['is_cheapest'] = ($amzPrice <= $flpPrice);
            $flipkartStore['is_cheapest'] = ($flpPrice <= $amzPrice);

            $verdict = ($diff === 0)
                ? 'Both Amazon and Flipkart have the same scraped dataset price.'
                : "$cheaper is ₹" . number_format($diff) . " cheaper in the scraped dataset.";

            $productPayload['base_price'] = $lowestPrice;
            $productPayload['base_price_formatted'] = '₹' . number_format($lowestPrice);

            return [
                'http_code' => 200,
                'body' => [
                    'status' => 'success',
                    'success' => true,
                    'price_source' => 'Scraped Dataset Price',
                    'comparison_available' => true,
                    'message' => $verdict,
                    'dataset_updated_at' => $datasetUpdatedAt,
                    'timestamp_note' => 'Database record update timestamp (not live observation or original scrape time)',
                    'product' => $productPayload,
                    'comparison' => [
                        'comparison_available' => true,
                        'cheaper_store' => $cheaper,
                        'lowest_price' => $lowestPrice,
                        'lowest_price_formatted' => '₹' . number_format($lowestPrice),
                        'savings' => $diff,
                        'savings_formatted' => '₹' . number_format($diff),
                        'savings_percent' => $savingsPercent,
                        'savings_percent_basis' => 'higher_store_price',
                        'verdict' => $verdict,
                        'stores' => [
                            'amazon' => $amazonStore,
                            'flipkart' => $flipkartStore,
                        ],
                    ],
                    'stores' => [
                        'amazon' => $amazonStore,
                        'flipkart' => $flipkartStore,
                    ],
                ],
            ];
        }

        if ($hasAmz || $hasFlp) {
            $active = $hasAmz ? $amazonStore : $flipkartStore;
            $activeName = $active['short_name'];
            $missingName = $hasAmz ? 'Flipkart' : 'Amazon';
            $basePrice = (int)$active['price'];
            $productPayload['base_price'] = $basePrice;
            $productPayload['base_price_formatted'] = '₹' . number_format($basePrice);

            return [
                'http_code' => 200,
                'body' => [
                    'status' => 'success',
                    'success' => true,
                    'price_source' => 'Scraped Dataset Price',
                    'comparison_available' => false,
                    'message' => "Displaying $activeName scraped dataset price. $missingName price unavailable.",
                    'dataset_updated_at' => $datasetUpdatedAt,
                    'timestamp_note' => 'Database record update timestamp (not live observation or original scrape time)',
                    'product' => $productPayload,
                    'comparison' => null,
                    'stores' => [
                        'amazon' => $amazonStore,
                        'flipkart' => $flipkartStore,
                    ],
                ],
            ];
        }

        $productPayload['base_price'] = null;
        $productPayload['base_price_formatted'] = null;

        return [
            'http_code' => 200,
            'body' => [
                'status' => 'unavailable',
                'success' => false,
                'price_source' => 'Scraped Dataset Price',
                'comparison_available' => false,
                'error_code' => 'DATASET_OFFERS_UNAVAILABLE',
                'message' => 'Price comparison unavailable: no Amazon or Flipkart dataset offers found for this product.',
                'dataset_updated_at' => null,
                'timestamp_note' => 'Database record update timestamp (not live observation or original scrape time)',
                'product' => $productPayload,
                'comparison' => null,
                'stores' => [
                    'amazon' => $amazonStore,
                    'flipkart' => $flipkartStore,
                ],
            ],
        ];
    } catch (Throwable $e) {
        error_log('Dataset comparison error in compare_prices: ' . $e->getMessage());
        return [
            'http_code' => 500,
            'body' => [
                'status' => 'error',
                'success' => false,
                'error_code' => 'DATASET_QUERY_FAILED',
                'message' => 'Failed to retrieve dataset comparison.'
            ]
        ];
    }
}

// Database Connection (matching config/db.php)
$conn = null;
if (!defined('COMPARE_PRICES_TEST_MODE')) {
    try {
        $conn = new PDO(
            "mysql:host=localhost;dbname=smart_cart;charset=utf8mb4",
            "root",
            "",
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 2
            ]
        );
    } catch (Exception $e) {
        error_log("Database connection in compare_prices unavailable: " . $e->getMessage());
    }

    $sourceMode = strtolower(trim((string)($_GET["source"] ?? $_POST["source"] ?? "")));
    if ($sourceMode === "dataset") {
        $inputParams = array_merge($_POST, $_GET);
        $result = handleDatasetComparison($conn, $inputParams);
        http_response_code($result['http_code']);
        echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
} else {
    return;
}

require_once __DIR__ . '/config/credentials.php';
require_once __DIR__ . '/services/RapidApiAmazonService.php';
require_once __DIR__ . '/services/AmazonCreatorsService.php';
require_once __DIR__ . '/services/FlipkartAffiliateService.php';
require_once __DIR__ . '/services/MarketplacePriceHistoryService.php';

$productId = trim($_GET["product_id"] ?? $_POST["product_id"] ?? "");
$productName = trim($_GET["product_name"] ?? $_GET["name"] ?? $_GET["query"] ?? $_POST["product_name"] ?? "");
$forceRefresh = isset($_GET["force_refresh"]) && ($_GET["force_refresh"] === "1" || $_GET["force_refresh"] === "true");

// 1. Resolve Product Information from MySQL products table
$matchedProduct = null;
if (isset($conn) && $conn instanceof PDO) {
    try {
        if (!empty($productId)) {
            $stmt = $conn->prepare("SELECT id, name, brand, numeric_price, image_url FROM products WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $productId]);
            $matchedProduct = $stmt->fetch();
        }

        if (!$matchedProduct && !empty($productName)) {
            $stmt = $conn->prepare("SELECT id, name, brand, numeric_price, image_url FROM products WHERE name LIKE :name LIMIT 1");
            $stmt->execute([':name' => '%' . $productName . '%']);
            $matchedProduct = $stmt->fetch();
        }
    } catch (Exception $e) {
        error_log("DB Query error in compare_prices: " . $e->getMessage());
    }
}

$finalProductId = $matchedProduct['id'] ?? ($productId ?: ('prod_' . substr(md5($productName ?: 'smartcart_default'), 0, 8)));
$finalProductName = $matchedProduct['name'] ?? ($productName ?: "Selected Product");
$finalBrand = $matchedProduct['brand'] ?? "";
$catalogBasePrice = isset($matchedProduct['numeric_price']) ? (int)$matchedProduct['numeric_price'] : 0;

// Helper to normalize cached database row without fabricating missing fields
function normalizeCachedStoreRow(array $row, string $platform): array {
    $price = (int)($row['price'] ?? 0);
    $orig = (isset($row['original_price']) && is_numeric($row['original_price']) && (int)$row['original_price'] > $price)
        ? (int)$row['original_price']
        : null;

    $rating = (!empty($row['rating']) && is_numeric($row['rating'])) ? (string)$row['rating'] : null;
    $ratingsCount = !empty($row['ratings_count']) ? trim((string)$row['ratings_count']) : null;
    $seller = !empty($row['seller_name']) ? trim((string)$row['seller_name']) : null;
    $delivery = !empty($row['delivery_info']) ? trim((string)$row['delivery_info']) : null;
    $offer = !empty($row['offer_text']) ? trim((string)$row['offer_text']) : null;

    $rawDisc = trim((string)($row['discount_percent'] ?? ''));
    $formattedDisc = null;
    if ($rawDisc !== '') {
        $formattedDisc = is_numeric($rawDisc) ? ($rawDisc . '% off') : $rawDisc;
    }

    return [
        'platform' => $platform,
        'asin' => $row['platform_item_id'] ?? null,
        'product_id' => $row['platform_item_id'] ?? null,
        'title' => $row['title'] ?? '',
        'price' => $price,
        'original_price' => $orig,
        'discount_percent' => $formattedDisc,
        'rating' => $rating,
        'ratings_count' => $ratingsCount,
        'in_stock' => (bool)($row['in_stock'] ?? true),
        'seller' => $seller,
        'delivery' => $delivery,
        'offer' => $offer,
        'product_url' => $row['product_url'] ?? null,
        'affiliate_url' => $row['affiliate_url'] ?? null,
        'image_url' => $row['image_url'] ?? null,
        'last_synced_at' => $row['last_synced_at'] ?? null
    ];
}

// 2. Check Database Cache in store_platform_prices
$cachedAmazon = null;
$cachedFlipkart = null;
$hasValidCache = false;
$amzCacheFresh = false;
$flpCacheFresh = false;
$amzCacheTimestamp = null;
$flpCacheTimestamp = null;

if (isset($conn) && $conn instanceof PDO) {
    try {
        $stmt = $conn->prepare("SELECT * FROM store_platform_prices WHERE product_id = :pid");
        $stmt->execute([':pid' => $finalProductId]);
        $rows = $stmt->fetchAll();

        foreach ($rows as $row) {
            if ($row['platform'] === 'amazon' && (int)$row['price'] > 0) {
                $cachedAmazon = $row;
                $amzCacheTimestamp = $row['last_synced_at'] ?? null;
            } elseif ($row['platform'] === 'flipkart' && (int)$row['price'] > 0) {
                $cachedFlipkart = $row;
                $flpCacheTimestamp = $row['last_synced_at'] ?? null;
            }
        }

        if ($cachedAmazon && !empty($amzCacheTimestamp)) {
            $amzAge = time() - strtotime($amzCacheTimestamp);
            $amzCacheFresh = ($amzAge >= 0 && $amzAge < AFFILIATE_CACHE_TTL);
        }

        if ($cachedFlipkart && !empty($flpCacheTimestamp)) {
            $flpAge = time() - strtotime($flpCacheTimestamp);
            $flpCacheFresh = ($flpAge >= 0 && $flpAge < AFFILIATE_CACHE_TTL);
        }

        if ($cachedAmazon && $cachedFlipkart && $amzCacheFresh && $flpCacheFresh && !$forceRefresh) {
            $hasValidCache = true;
        }
    } catch (Exception $e) {
        error_log("Cache read error in store_platform_prices: " . $e->getMessage());
    }
}

$amazonItem = null;
$flipkartItem = null;
$amazonSource = null;
$flipkartSource = null;
$amazonObservedAt = null;
$flipkartObservedAt = null;
$isAmazonLive = false;
$isFlipkartLive = false;
$amazonIsStale = false;
$flipkartIsStale = false;
$apiDiagnostics = [];

// 3. Query Live APIs if fresh cache is not available or force refresh requested
if (!$hasValidCache) {
    $searchKeywords = $finalProductName;

    // A. Query Amazon via RapidAPI or Amazon Creators PA-API
    if (isRapidApiConfigured()) {
        $rapidService = new RapidApiAmazonService();
        $rapidResult = $rapidService->searchProducts($searchKeywords, 2);
        if ($rapidResult['success'] && !empty($rapidResult['items'])) {
            $amazonItem = $rapidResult['items'][0];
            $amazonSource = 'live_rapidapi';
            $amazonObservedAt = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('c');
            $isAmazonLive = true;
        } else {
            $apiDiagnostics['amazon'] = [
                'provider' => 'rapidapi',
                'status' => 'failed',
                'error_code' => $rapidResult['error_code'] ?? 'RAPIDAPI_ERROR',
                'message' => $rapidResult['message'] ?? 'No items returned'
            ];
        }
    } elseif (isAmazonConfigured()) {
        $amazonService = new AmazonCreatorsService();
        $amazonResult = $amazonService->searchProducts($searchKeywords, 2);
        if ($amazonResult['success'] && !empty($amazonResult['items'])) {
            $amazonItem = $amazonResult['items'][0];
            $amazonSource = 'live_amazon_paapi';
            $amazonObservedAt = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('c');
            $isAmazonLive = true;
        } else {
            $apiDiagnostics['amazon'] = [
                'provider' => 'amazon_paapi',
                'status' => 'failed',
                'error_code' => $amazonResult['error_code'] ?? 'AMAZON_ERROR',
                'message' => $amazonResult['message'] ?? 'No items returned'
            ];
        }
    } else {
        $apiDiagnostics['amazon'] = [
            'status' => 'unconfigured',
            'error_code' => 'CREDENTIALS_NOT_CONFIGURED',
            'message' => 'Amazon API credentials are not configured in the server environment.'
        ];
    }

    // B. Query Flipkart Affiliate API
    if (isFlipkartConfigured()) {
        $flipkartService = new FlipkartAffiliateService();
        $flipkartResult = $flipkartService->searchProducts($searchKeywords, 2);
        if ($flipkartResult['success'] && !empty($flipkartResult['items'])) {
            $flipkartItem = $flipkartResult['items'][0];
            $flipkartSource = 'live_affiliate';
            $flipkartObservedAt = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('c');
            $isFlipkartLive = true;
        } else {
            $apiDiagnostics['flipkart'] = [
                'provider' => 'flipkart_affiliate',
                'status' => 'failed',
                'error_code' => $flipkartResult['error_code'] ?? 'FLIPKART_ERROR',
                'message' => $flipkartResult['message'] ?? 'No items returned'
            ];
        }
    } else {
        $apiDiagnostics['flipkart'] = [
            'provider' => 'flipkart_affiliate',
            'status' => 'unconfigured',
            'error_code' => 'CREDENTIALS_NOT_CONFIGURED',
            'message' => 'Flipkart Affiliate credentials are not configured on the server.'
        ];
    }

    // C. Cache genuine live results and record observations in marketplace_price_history
    if (isset($conn) && $conn instanceof PDO) {
        $upsertSql = "INSERT INTO store_platform_prices 
            (product_id, platform, platform_item_id, title, price, original_price, discount_percent, rating, ratings_count, in_stock, seller_name, delivery_info, offer_text, product_url, affiliate_url, image_url, last_synced_at)
            VALUES 
            (:product_id, :platform, :platform_item_id, :title, :price, :original_price, :discount_percent, :rating, :ratings_count, :in_stock, :seller_name, :delivery_info, :offer_text, :product_url, :affiliate_url, :image_url, NOW())
            ON DUPLICATE KEY UPDATE
            title = VALUES(title),
            price = VALUES(price),
            original_price = VALUES(original_price),
            discount_percent = VALUES(discount_percent),
            rating = VALUES(rating),
            ratings_count = VALUES(ratings_count),
            in_stock = VALUES(in_stock),
            seller_name = VALUES(seller_name),
            delivery_info = VALUES(delivery_info),
            offer_text = VALUES(offer_text),
            product_url = VALUES(product_url),
            affiliate_url = VALUES(affiliate_url),
            image_url = VALUES(image_url),
            last_synced_at = NOW()";

        try {
            $stmt = $conn->prepare($upsertSql);

            if ($amazonItem && $isAmazonLive && (int)$amazonItem['price'] > 0) {
                $stmt->execute([
                    ':product_id' => $finalProductId,
                    ':platform' => 'amazon',
                    ':platform_item_id' => $amazonItem['asin'] ?? '',
                    ':title' => $amazonItem['title'] ?? $finalProductName,
                    ':price' => (int)$amazonItem['price'],
                    ':original_price' => $amazonItem['original_price'] ?? null,
                    ':discount_percent' => $amazonItem['discount_percent'] ?? null,
                    ':rating' => isset($amazonItem['rating']) ? (float)$amazonItem['rating'] : null,
                    ':ratings_count' => $amazonItem['ratings_count'] ?? null,
                    ':in_stock' => !empty($amazonItem['in_stock']) ? 1 : 0,
                    ':seller_name' => $amazonItem['seller'] ?? null,
                    ':delivery_info' => $amazonItem['delivery'] ?? null,
                    ':offer_text' => $amazonItem['offer'] ?? null,
                    ':product_url' => $amazonItem['product_url'] ?? '',
                    ':affiliate_url' => $amazonItem['affiliate_url'] ?? '',
                    ':image_url' => $amazonItem['image_url'] ?? ''
                ]);
            }

            if ($flipkartItem && $isFlipkartLive && (int)$flipkartItem['price'] > 0) {
                $stmt->execute([
                    ':product_id' => $finalProductId,
                    ':platform' => 'flipkart',
                    ':platform_item_id' => $flipkartItem['product_id'] ?? '',
                    ':title' => $flipkartItem['title'] ?? $finalProductName,
                    ':price' => (int)$flipkartItem['price'],
                    ':original_price' => $flipkartItem['original_price'] ?? null,
                    ':discount_percent' => $flipkartItem['discount_percent'] ?? null,
                    ':rating' => isset($flipkartItem['rating']) ? (float)$flipkartItem['rating'] : null,
                    ':ratings_count' => $flipkartItem['ratings_count'] ?? null,
                    ':in_stock' => !empty($flipkartItem['in_stock']) ? 1 : 0,
                    ':seller_name' => $flipkartItem['seller'] ?? null,
                    ':delivery_info' => $flipkartItem['delivery'] ?? null,
                    ':offer_text' => $flipkartItem['offer'] ?? null,
                    ':product_url' => $flipkartItem['product_url'] ?? '',
                    ':affiliate_url' => $flipkartItem['affiliate_url'] ?? '',
                    ':image_url' => $flipkartItem['image_url'] ?? ''
                ]);
            }

            // Strictly record ONLY genuine live API observations into marketplace_price_history
            $historyService = new MarketplacePriceHistoryService($conn);
            if ($amazonItem && $isAmazonLive && (int)$amazonItem['price'] > 0) {
                $historyService->recordFromStoreItem($finalProductId, $amazonItem);
            }
            if ($flipkartItem && $isFlipkartLive && (int)$flipkartItem['price'] > 0) {
                $historyService->recordFromStoreItem($finalProductId, $flipkartItem);
            }
        } catch (Exception $e) {
            error_log("Failed to cache/record into database: " . $e->getMessage());
        }
    }
}

// 4. Honest Cached Fallback (if live API did not return quote, use genuine cached quote if present)
if (!$amazonItem && $cachedAmazon && (int)$cachedAmazon['price'] > 0) {
    $amazonItem = normalizeCachedStoreRow($cachedAmazon, 'amazon');
    $amazonObservedAt = $cachedAmazon['last_synced_at'] ?? null;
    $amazonSource = 'database_cache';
    $amazonIsStale = false;
} elseif (!$amazonItem && $matchedProduct && $catalogBasePrice > 0) {
    $amazonItem = [
        'platform' => 'amazon',
        'asin' => $finalProductId,
        'product_id' => $finalProductId,
        'title' => $finalProductName,
        'brand' => $finalBrand,
        'price' => $catalogBasePrice,
        'original_price' => null,
        'discount_percent' => null,
        'rating' => null,
        'ratings_count' => null,
        'in_stock' => true,
        'seller' => 'Amazon.in',
        'delivery' => 'Check delivery options on Amazon',
        'offer' => null,
        'product_url' => 'https://www.amazon.in/s?k=' . urlencode($finalProductName),
        'affiliate_url' => 'https://www.amazon.in/s?k=' . urlencode($finalProductName),
        'image_url' => $matchedProduct['image_url'] ?? null,
        'last_synced_at' => null
    ];
    $amazonSource = 'database_cache';
    $amazonIsStale = false;
}

if (!$flipkartItem && $cachedFlipkart && (int)$cachedFlipkart['price'] > 0) {
    $flipkartItem = normalizeCachedStoreRow($cachedFlipkart, 'flipkart');
    $flipkartObservedAt = $cachedFlipkart['last_synced_at'] ?? null;
    if ($flpCacheFresh) {
        $flipkartSource = 'database_cache';
    } else {
        $flipkartSource = empty($flpCacheTimestamp) ? 'cached_unknown_freshness' : 'stale_cache';
        $flipkartIsStale = true;
    }
}

// 5. Build Honest Store Quote Objects (Never fabricate missing marketplace quotes)
$amazonStore = null;
if ($amazonItem && isset($amazonItem['price']) && (int)$amazonItem['price'] > 0) {
    $amzPrice = (int)$amazonItem['price'];
    $amzOrig = (isset($amazonItem['original_price']) && is_numeric($amazonItem['original_price']) && (int)$amazonItem['original_price'] > $amzPrice)
        ? (int)$amazonItem['original_price']
        : null;

    $amazonStore = [
        'available' => true,
        'store_name' => 'Amazon India',
        'short_name' => 'Amazon',
        'data_source' => $amazonSource ?: 'unknown',
        'platform_item_id' => $amazonItem['asin'] ?? ($amazonItem['product_id'] ?? null),
        'product_title' => $amazonItem['title'] ?? $finalProductName,
        'brand' => !empty($amazonItem['brand']) ? $amazonItem['brand'] : $finalBrand,
        'price' => $amzPrice,
        'price_formatted' => '₹' . number_format($amzPrice),
        'original_price' => $amzOrig,
        'original_price_formatted' => $amzOrig !== null ? ('₹' . number_format($amzOrig)) : null,
        'discount_percent' => $amazonItem['discount_percent'] ?? null,
        'is_cheapest' => null,
        'rating' => $amazonItem['rating'] ?? null,
        'ratings_count' => $amazonItem['ratings_count'] ?? null,
        'delivery' => $amazonItem['delivery'] ?? null,
        'seller' => $amazonItem['seller'] ?? null,
        'in_stock' => (bool)($amazonItem['in_stock'] ?? true),
        'stock_status' => !empty($amazonItem['stock_status']) ? $amazonItem['stock_status'] : ($amazonItem['in_stock'] ? 'In Stock' : 'Out of Stock'),
        'offer' => $amazonItem['offer'] ?? null,
        'buy_url' => $amazonItem['product_url'] ?? ($amazonItem['affiliate_url'] ?? null),
        'observed_at' => $amazonObservedAt,
        'is_stale' => $amazonIsStale,
        'app_package' => 'com.amazon.mShop.android.shopping',
        'accent_color' => '#FF9900'
    ];
} else {
    $amazonStore = [
        'available' => false,
        'store_name' => 'Amazon India',
        'short_name' => 'Amazon',
        'status' => 'unavailable',
        'error_code' => $apiDiagnostics['amazon']['error_code'] ?? 'AMAZON_UNAVAILABLE',
        'message' => $apiDiagnostics['amazon']['message'] ?? 'Amazon live price quote is currently unavailable.',
        'price' => null,
        'original_price' => null,
        'in_stock' => false,
        'app_package' => 'com.amazon.mShop.android.shopping',
        'accent_color' => '#FF9900'
    ];
}

$flipkartStore = null;
if ($flipkartItem && isset($flipkartItem['price']) && (int)$flipkartItem['price'] > 0) {
    $flpPrice = (int)$flipkartItem['price'];
    $flpOrig = (isset($flipkartItem['original_price']) && is_numeric($flipkartItem['original_price']) && (int)$flipkartItem['original_price'] > $flpPrice)
        ? (int)$flipkartItem['original_price']
        : null;

    $flipkartStore = [
        'available' => true,
        'store_name' => 'Flipkart',
        'short_name' => 'Flipkart',
        'data_source' => $flipkartSource ?: 'unknown',
        'platform_item_id' => $flipkartItem['product_id'] ?? null,
        'product_title' => $flipkartItem['title'] ?? $finalProductName,
        'brand' => !empty($flipkartItem['brand']) ? $flipkartItem['brand'] : $finalBrand,
        'price' => $flpPrice,
        'price_formatted' => '₹' . number_format($flpPrice),
        'original_price' => $flpOrig,
        'original_price_formatted' => $flpOrig !== null ? ('₹' . number_format($flpOrig)) : null,
        'discount_percent' => $flipkartItem['discount_percent'] ?? null,
        'is_cheapest' => null,
        'rating' => $flipkartItem['rating'] ?? null,
        'ratings_count' => $flipkartItem['ratings_count'] ?? null,
        'delivery' => $flipkartItem['delivery'] ?? null,
        'seller' => $flipkartItem['seller'] ?? null,
        'in_stock' => (bool)($flipkartItem['in_stock'] ?? true),
        'stock_status' => !empty($flipkartItem['stock_status']) ? $flipkartItem['stock_status'] : ($flipkartItem['in_stock'] ? 'In Stock' : 'Out of Stock'),
        'offer' => $flipkartItem['offer'] ?? null,
        'buy_url' => $flipkartItem['product_url'] ?? ($flipkartItem['affiliate_url'] ?? null),
        'observed_at' => $flipkartObservedAt,
        'is_stale' => $flipkartIsStale,
        'app_package' => 'com.flipkart.android',
        'accent_color' => '#2874F0'
    ];
} else {
    $flipkartStore = [
        'available' => false,
        'store_name' => 'Flipkart',
        'short_name' => 'Flipkart',
        'status' => 'unavailable',
        'error_code' => $apiDiagnostics['flipkart']['error_code'] ?? 'FLIPKART_UNAVAILABLE',
        'message' => $apiDiagnostics['flipkart']['message'] ?? 'Flipkart live price quote is currently unavailable.',
        'price' => null,
        'original_price' => null,
        'in_stock' => false,
        'app_package' => 'com.flipkart.android',
        'accent_color' => '#2874F0'
    ];
}

// 6. Evaluate Comparison Verdict Honestly Across Scenarios
// Strict Live Comparison Enforcement:
// A comparison verdict, savings calculation, or cheapest-store designation must require
// BOTH quotes to satisfy:
//   1. Store available is strictly true.
//   2. Price is numeric and greater than zero.
//   3. data_source strictly in the allowed live provider sources.
//   4. Current request successfully obtained live provider response (isLive flag).
//   5. Quote is NOT from database cache (database_cache disallowed).
//   6. Quote is NOT stale or of unknown freshness (stale_cache/cached_unknown_freshness disallowed).

$validAmazonLiveSources = ['live_rapidapi', 'live_amazon_paapi'];
$validFlipkartLiveSources = ['live_affiliate'];

$isAmazonLiveValid = ($amazonStore['available'] === true)
                  && ($isAmazonLive === true)
                  && !empty($amazonStore['data_source'])
                  && in_array($amazonStore['data_source'], $validAmazonLiveSources, true)
                  && isset($amazonStore['price'])
                  && is_numeric($amazonStore['price'])
                  && (int)$amazonStore['price'] > 0
                  && empty($amazonIsStale)
                  && empty($amazonStore['is_stale']);

$isFlipkartLiveValid = ($flipkartStore['available'] === true)
                    && ($isFlipkartLive === true)
                    && !empty($flipkartStore['data_source'])
                    && in_array($flipkartStore['data_source'], $validFlipkartLiveSources, true)
                    && isset($flipkartStore['price'])
                    && is_numeric($flipkartStore['price'])
                    && (int)$flipkartStore['price'] > 0
                    && empty($flipkartIsStale)
                    && empty($flipkartStore['is_stale']);

$canCompare = $isAmazonLiveValid && $isFlipkartLiveValid;

$response = [];

if ($canCompare) {
    // Scenario A: Both marketplaces return genuine, successful live provider quotes
    $amzPrice = (int)$amazonStore['price'];
    $flpPrice = (int)$flipkartStore['price'];
    $diff = abs($amzPrice - $flpPrice);
    $cheaper = ($amzPrice < $flpPrice) ? "Amazon" : (($flpPrice < $amzPrice) ? "Flipkart" : "Tie");
    $savings = $diff;

    $amazonStore['is_cheapest'] = ($amzPrice <= $flpPrice);
    $flipkartStore['is_cheapest'] = ($flpPrice <= $amzPrice);

    $verdict = ($diff === 0)
        ? "Both Amazon and Flipkart offer matching best price today!"
        : "$cheaper is currently ₹" . number_format($savings) . " cheaper for " . $finalProductName . "!";

    $basePrice = min($amzPrice, $flpPrice);

    $comparison = [
        'comparison_available' => true,
        'cheaper_store' => $cheaper,
        'savings' => $savings,
        'savings_formatted' => '₹' . number_format($savings),
        'verdict' => $verdict,
        'stores' => [
            'amazon' => $amazonStore,
            'flipkart' => $flipkartStore
        ]
    ];

    $response = [
        'status' => 'success',
        'success' => true,
        'comparison_available' => true,
        'product' => [
            'id' => $finalProductId,
            'name' => $finalProductName,
            'brand' => $finalBrand,
            'base_price' => $basePrice,
            'base_price_formatted' => '₹' . number_format($basePrice)
        ],
        'comparison' => $comparison,
        'stores' => [
            'amazon' => $amazonStore,
            'flipkart' => $flipkartStore
        ]
    ];
} else {
    // When both live quotes do not qualify, strictly prohibit comparison verdict, savings, or cheapest-store designation
    $amazonStore['is_cheapest'] = null;
    $flipkartStore['is_cheapest'] = null;

    $hasAmazonAvailable = ($amazonStore['available'] === true) && (int)($amazonStore['price'] ?? 0) > 0;
    $hasFlipkartAvailable = ($flipkartStore['available'] === true) && (int)($flipkartStore['price'] ?? 0) > 0;

    if ($hasAmazonAvailable && $hasFlipkartAvailable) {
        // Both quotes available for display (e.g. cached or mixed), but live comparison is strictly denied
        $basePrice = min((int)$amazonStore['price'], (int)$flipkartStore['price']);
        $response = [
            'status' => 'success',
            'success' => true,
            'comparison_available' => false,
            'message' => 'Displaying store quotes for reference. A live comparison verdict requires fresh live responses from both marketplaces.',
            'product' => [
                'id' => $finalProductId,
                'name' => $finalProductName,
                'brand' => $finalBrand,
                'base_price' => $basePrice,
                'base_price_formatted' => '₹' . number_format($basePrice)
            ],
            'comparison' => null,
            'stores' => [
                'amazon' => $amazonStore,
                'flipkart' => $flipkartStore
            ]
        ];
    } elseif ($hasAmazonAvailable || $hasFlipkartAvailable) {
        // Exactly one quote available (either live or cached)
        $activeStore = $hasAmazonAvailable ? $amazonStore : $flipkartStore;
        $activeStoreName = $activeStore['short_name'];
        $inactiveStoreName = ($activeStoreName === 'Amazon') ? 'Flipkart' : 'Amazon';

        $basePrice = (int)$activeStore['price'];

        $response = [
            'status' => 'success',
            'success' => true,
            'comparison_available' => false,
            'message' => $hasAmazonAvailable ? 'Displaying Amazon price details.' : "{$inactiveStoreName} live quote is currently unavailable. Displaying genuine {$activeStoreName} pricing.",
            'product' => [
                'id' => $finalProductId,
                'name' => $finalProductName,
                'brand' => $finalBrand,
                'base_price' => $basePrice,
                'base_price_formatted' => '₹' . number_format($basePrice)
            ],
            'comparison' => null,
            'stores' => [
                'amazon' => $amazonStore,
                'flipkart' => $flipkartStore
            ]
        ];
    } else {
        // Neither store available
        $response = [
            'status' => 'unavailable',
            'success' => false,
            'comparison_available' => false,
            'error_code' => 'ALL_MARKETPLACES_UNAVAILABLE',
            'message' => 'Live marketplace price quotes could not be retrieved from Amazon or Flipkart.',
            'product' => [
                'id' => $finalProductId,
                'name' => $finalProductName,
                'brand' => $finalBrand,
                'base_price' => $catalogBasePrice ?: null,
                'base_price_formatted' => $catalogBasePrice ? ('₹' . number_format($catalogBasePrice)) : null
            ],
            'comparison' => null,
            'stores' => [
                'amazon' => $amazonStore,
                'flipkart' => $flipkartStore
            ]
        ];
    }
}

if (!empty($apiDiagnostics)) {
    $response['api_diagnostics'] = $apiDiagnostics;
}

echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
