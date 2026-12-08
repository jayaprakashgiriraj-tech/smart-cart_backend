<?php
/**
 * Smart Cart AI - Smart Shopping Insights Endpoint
 *
 * Computes authoritative SQL aggregates from `products`, `store_platform_prices`,
 * `product_needs`, and `ai_reviews`. Uses Gemini (6h cached) only to explain
 * verified statistics without inventing savings, prices, or reviews.
 */

require_once __DIR__ . '/services/GeminiClient.php';

const SMARTCART_INSIGHTS_CACHE_TTL = 21600; // 6 hours

function handleAiInsightsRequest(PDO $conn, array $input, ?GeminiClient $geminiClient = null): array {
    $totalProducts = (int)$conn->query("SELECT COUNT(*) FROM products")->fetchColumn();
    $generatedAt = gmdate('c');
    $dataSources = ['products', 'store_platform_prices', 'product_needs', 'ai_reviews'];

    if ($totalProducts === 0) {
        return [
            '_http_code' => 200,
            'status' => 'success',
            'success' => true,
            'ai_source' => 'unavailable',
            'fallback_reason' => 'EMPTY_CATALOG',
            'generated_at' => $generatedAt,
            'catalog_summary' => [
                'total_products' => 0,
                'categories' => [],
                'comparable_pairs_count' => 0,
                'missing_comparison_count' => 0,
                'reviewed_products_count' => 0,
            ],
            'insights' => [],
            'data_sources' => $dataSources,
        ];
    }

    $catRows = $conn->query("SELECT category_name, COUNT(*) AS cnt, MIN(numeric_price) AS min_p, MAX(numeric_price) AS max_p FROM products GROUP BY category_name ORDER BY cnt DESC")->fetchAll(PDO::FETCH_ASSOC);
    $categories = [];
    foreach ($catRows as $cr) {
        $categories[] = [
            'category' => (string)$cr['category_name'],
            'count' => (int)$cr['cnt'],
            'min_price' => (int)$cr['min_p'],
            'max_price' => (int)$cr['max_p'],
        ];
    }

    // Stored Amazon/Flipkart comparisons (fresh within 7 days & valid positive price)
    $staleCutoff = date('Y-m-d H:i:s', time() - (7 * 86400));
    $compRows = $conn->query("
        SELECT p.id, p.name, p.category_name,
               MAX(CASE WHEN s.platform = 'amazon' THEN s.price END) AS amz_price,
               MAX(CASE WHEN s.platform = 'flipkart' THEN s.price END) AS flp_price,
               MIN(s.last_synced_at) AS oldest_sync
        FROM products p
        JOIN store_platform_prices s ON s.product_id = p.id
        WHERE s.platform IN ('amazon', 'flipkart') AND s.price > 0
        GROUP BY p.id, p.name, p.category_name
        HAVING amz_price IS NOT NULL AND flp_price IS NOT NULL
    ")->fetchAll(PDO::FETCH_ASSOC);

    $freshComparable = [];
    $staleComparableCount = 0;
    foreach ($compRows as $row) {
        $amz = (int)$row['amz_price'];
        $flp = (int)$row['flp_price'];
        $sync = (string)($row['oldest_sync'] ?? '');
        if ($sync === '' || $sync < $staleCutoff) {
            $staleComparableCount++;
            continue;
        }
        $diff = abs($amz - $flp);
        $cheaper = $amz < $flp ? 'Amazon' : ($flp < $amz ? 'Flipkart' : 'Equal');
        $freshComparable[] = [
            'id' => $row['id'],
            'name' => $row['name'],
            'savings' => $diff,
            'cheaper_store' => $cheaper,
        ];
    }
    usort($freshComparable, fn($a, $b) => $b['savings'] <=> $a['savings']);

    $reviewedCount = (int)$conn->query("SELECT COUNT(*) FROM ai_reviews")->fetchColumn();
    $missingCompCount = max(0, $totalProducts - count($compRows));

    $catalogSummary = [
        'total_products' => $totalProducts,
        'categories' => $categories,
        'comparable_pairs_count' => count($freshComparable),
        'stale_comparable_count' => $staleComparableCount,
        'missing_comparison_count' => $missingCompCount,
        'reviewed_products_count' => $reviewedCount,
    ];

    $fallbackInsights = [];
    if (!empty($categories)) {
        $topCat = $categories[0];
        $fallbackInsights[] = [
            'title' => "{$topCat['category']} leads the catalog",
            'summary' => "{$topCat['count']} products available from ₹" . number_format($topCat['min_price']) . " to ₹" . number_format($topCat['max_price']) . ".",
            'tag' => 'Catalog',
            'product_id' => null,
        ];
    }
    if (!empty($freshComparable) && $freshComparable[0]['savings'] > 0) {
        $topDeal = $freshComparable[0];
        $fallbackInsights[] = [
            'title' => "Stored dataset price gap: {$topDeal['name']}",
            'summary' => "{$topDeal['cheaper_store']} is ₹" . number_format($topDeal['savings']) . " lower in the stored dataset.",
            'tag' => 'Comparison',
            'product_id' => $topDeal['id'],
        ];
    } else {
        $fallbackInsights[] = [
            'title' => 'Stored comparison coverage',
            'summary' => "{$missingCompCount} of {$totalProducts} products do not have fresh dual-store comparison records yet.",
            'tag' => 'Coverage',
            'product_id' => null,
        ];
    }
    $fallbackInsights[] = [
        'title' => 'Review data availability',
        'summary' => $reviewedCount > 0
            ? "{$reviewedCount} product(s) have stored review breakdowns; remaining products show catalog ratings only."
            : 'Detailed text review records are currently unavailable; catalog ratings are shown instead.',
        'tag' => 'Reviews',
        'product_id' => null,
    ];

    $client = $geminiClient ?? new GeminiClient();
    $statsJson = json_encode([
        'summary' => $catalogSummary,
        'top_fresh_comparison' => array_slice($freshComparable, 0, 2),
    ], JSON_UNESCAPED_UNICODE);

    $prompt = "Generate 3 concise shopping insights strictly from the verified database statistics below.\n"
        . "RULES: Never invent savings, prices, trends, or review counts. Only reference product_id from top_fresh_comparison or null.\n"
        . "If comparable_pairs_count is 0 or savings is 0, do not claim price savings.\n"
        . "Statistics:\n{$statsJson}\n"
        . "Return JSON with: insights (array of 3 objects with title, summary, tag, product_id nullable).";

    $schema = [
        'type' => 'OBJECT',
        'properties' => [
            'insights' => [
                'type' => 'ARRAY',
                'items' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'title' => ['type' => 'STRING'],
                        'summary' => ['type' => 'STRING'],
                        'tag' => ['type' => 'STRING'],
                        'product_id' => ['type' => 'STRING', 'nullable' => true],
                    ],
                    'required' => ['title', 'summary', 'tag'],
                ],
            ],
        ],
        'required' => ['insights'],
    ];

    $aiRes = $client->generateStructuredJson(
        'insights',
        md5($statsJson),
        $prompt,
        $schema,
        360,
        SMARTCART_INSIGHTS_CACHE_TTL
    );

    $allowedIds = array_column(array_slice($freshComparable, 0, 2), 'id');
    if ($aiRes['success'] && is_array($aiRes['data']) && !empty($aiRes['data']['insights']) && is_array($aiRes['data']['insights'])) {
        $aiSource = 'gemini';
        $fallbackReason = null;
        $insights = [];
        foreach ($aiRes['data']['insights'] as $item) {
            if (!is_array($item)) continue;
            $title = mb_substr(trim(strip_tags((string)($item['title'] ?? ''))), 0, 80, 'UTF-8');
            $summary = mb_substr(trim(strip_tags((string)($item['summary'] ?? ''))), 0, 200, 'UTF-8');
            $tag = mb_substr(trim(strip_tags((string)($item['tag'] ?? 'Insight'))), 0, 24, 'UTF-8');
            $pid = isset($item['product_id']) && is_string($item['product_id']) && in_array($item['product_id'], $allowedIds, true)
                ? $item['product_id']
                : null;
            if ($title !== '' && $summary !== '') {
                $insights[] = ['title' => $title, 'summary' => $summary, 'tag' => $tag ?: 'Insight', 'product_id' => $pid];
                if (count($insights) >= 4) break;
            }
        }
        if (empty($insights)) {
            $aiSource = 'fallback';
            $fallbackReason = 'GEMINI_MALFORMED_JSON';
            $insights = $fallbackInsights;
        }
    } else {
        $aiSource = 'fallback';
        $fallbackReason = $aiRes['fallback_reason'] ?? 'FALLBACK_USED';
        $insights = $fallbackInsights;
    }

    return [
        '_http_code' => 200,
        'status' => 'success',
        'success' => true,
        'ai_source' => $aiSource,
        'fallback_reason' => $fallbackReason,
        'cached' => (bool)($aiRes['cached'] ?? false),
        'generated_at' => $generatedAt,
        'catalog_summary' => $catalogSummary,
        'insights' => $insights,
        'data_sources' => $dataSources,
    ];
}

if (!defined('SMARTCART_AI_LIB_ONLY')) {
    header("Content-Type: application/json; charset=UTF-8");
    require_once __DIR__ . '/../config/db.php';

    try {
        $resp = handleAiInsightsRequest($conn, $_GET);
        $code = (int)($resp['_http_code'] ?? 200);
        unset($resp['_http_code']);
        http_response_code($code);
        echo json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Insights generation failed.']);
    }
}
