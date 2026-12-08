<?php
/**
 * Smart Cart AI - Grounded Price & Spec Comparison Assistant Endpoint
 *
 * Uses ONLY `products` and stored `store_platform_prices` records.
 * Never calls live Amazon/Flipkart APIs or scrapes websites.
 */

require_once __DIR__ . '/services/GeminiClient.php';

function fetchStoredPricesForProduct(PDO $conn, string $productId): array {
    $stmt = $conn->prepare("SELECT platform, price, seller_name, last_synced_at, product_url FROM store_platform_prices WHERE product_id = :pid AND platform IN ('amazon', 'flipkart')");
    $stmt->execute([':pid' => $productId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $result = [
        'amazon' => ['available' => false, 'price' => null, 'price_formatted' => 'Unavailable', 'last_synced_at' => null, 'is_stale' => false, 'data_source' => 'unavailable'],
        'flipkart' => ['available' => false, 'price' => null, 'price_formatted' => 'Unavailable', 'last_synced_at' => null, 'is_stale' => false, 'data_source' => 'unavailable'],
    ];

    $staleCutoff = time() - (7 * 86400);
    foreach ($rows as $row) {
        $plat = strtolower((string)($row['platform'] ?? ''));
        $price = (int)($row['price'] ?? 0);
        if (!isset($result[$plat]) || $price <= 0) {
            continue;
        }
        $syncedAt = !empty($row['last_synced_at']) ? (string)$row['last_synced_at'] : null;
        $ts = $syncedAt !== null ? strtotime($syncedAt) : false;
        $isStale = ($ts === false || $ts < $staleCutoff);

        $result[$plat] = [
            'available' => true,
            'price' => $price,
            'price_formatted' => '₹' . number_format($price),
            'seller' => !empty($row['seller_name']) ? (string)$row['seller_name'] : null,
            'last_synced_at' => $syncedAt,
            'is_stale' => $isStale,
            'data_source' => 'scraped_dataset',
        ];
    }
    return $result;
}

function handleAiCompareRequest(PDO $conn, array $input, ?GeminiClient $geminiClient = null): array {
    $p1Query = trim((string)($input['prod1'] ?? ''));
    $p2Query = trim((string)($input['prod2'] ?? ''));

    if ($p1Query === '' || $p2Query === '') {
        return [
            '_http_code' => 400,
            'status' => 'error',
            'success' => false,
            'message' => 'Both prod1 and prod2 parameters are required',
        ];
    }

    $fetchP = function (string $q) use ($conn) {
        $stmt = $conn->prepare("SELECT * FROM products WHERE id = :id OR name = :name LIMIT 1");
        $stmt->execute([':id' => $q, ':name' => $q]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    };

    $p1 = $fetchP($p1Query);
    $p2 = $fetchP($p2Query);

    if (!$p1 || !$p2) {
        return [
            '_http_code' => 404,
            'status' => 'error',
            'success' => false,
            'message' => 'One or both comparison products could not be found',
        ];
    }

    $p1Stored = fetchStoredPricesForProduct($conn, $p1['id']);
    $p2Stored = fetchStoredPricesForProduct($conn, $p2['id']);

    $winner = ((int)$p1['match_percentage'] >= (int)$p2['match_percentage']) ? $p1 : $p2;
    $specRows = [
        ['label' => 'Battery', 'value1' => $p1['battery'], 'value2' => $p2['battery'], 'is_highlighted' => false, 'winner_column' => (strcasecmp((string)$p1['battery'], (string)$p2['battery']) > 0) ? 1 : 2],
        ['label' => 'Call mic', 'value1' => $p1['call_mic'], 'value2' => $p2['call_mic'], 'is_highlighted' => false, 'winner_column' => 1],
        ['label' => 'Weight', 'value1' => $p1['weight'], 'value2' => $p2['weight'], 'is_highlighted' => false, 'winner_column' => 1],
        ['label' => 'Multipoint', 'value1' => $p1['multipoint'], 'value2' => $p2['multipoint'], 'is_highlighted' => false, 'winner_column' => null],
        ['label' => 'Active NC', 'value1' => $p1['active_nc'], 'value2' => $p2['active_nc'], 'is_highlighted' => false, 'winner_column' => null],
        ['label' => 'App EQ', 'value1' => $p1['app_eq'], 'value2' => $p2['app_eq'], 'is_highlighted' => false, 'winner_column' => ($p1['app_eq'] === 'Yes') ? 1 : (($p2['app_eq'] === 'Yes') ? 2 : null)],
        ['label' => 'Warranty', 'value1' => $p1['warranty'], 'value2' => $p2['warranty'], 'is_highlighted' => false, 'winner_column' => null],
        ['label' => 'Value (/10)', 'value1' => (string)$p1['value_score'], 'value2' => (string)$p2['value_score'], 'is_highlighted' => true, 'winner_column' => ((float)$p1['value_score'] >= (float)$p2['value_score']) ? 1 : 2],
    ];

    $fallbackSummary = "{$winner['name']} scores higher overall ({$winner['match_percentage']}% match, value {$winner['value_score']}/10) for {$winner['best_for']}.";
    $fallbackP1Adv = array_values(array_filter([
        !empty($p1['best_for']) ? "Best for: {$p1['best_for']}" : null,
        "Catalog price: ₹" . number_format((int)$p1['numeric_price']),
        $p1Stored['amazon']['available'] ? "Stored Amazon dataset: {$p1Stored['amazon']['price_formatted']}" : null,
        $p1Stored['flipkart']['available'] ? "Stored Flipkart dataset: {$p1Stored['flipkart']['price_formatted']}" : null,
    ]));
    $fallbackP2Adv = array_values(array_filter([
        !empty($p2['best_for']) ? "Best for: {$p2['best_for']}" : null,
        "Catalog price: ₹" . number_format((int)$p2['numeric_price']),
        $p2Stored['amazon']['available'] ? "Stored Amazon dataset: {$p2Stored['amazon']['price_formatted']}" : null,
        $p2Stored['flipkart']['available'] ? "Stored Flipkart dataset: {$p2Stored['flipkart']['price_formatted']}" : null,
    ]));
    $fallbackRec = "Choose {$winner['name']} for {$winner['best_for']} (based on stored catalog specs and dataset prices only).";

    $client = $geminiClient ?? new GeminiClient();
    $prompt = "Compare these two products using ONLY the verified database specs and stored dataset prices below.\n"
        . "Never invent missing Amazon/Flipkart prices, live prices, or historical prices. Note unavailable/stale stored prices if applicable.\n"
        . "Product 1: id={$p1['id']}, name={$p1['name']}, price_inr={$p1['numeric_price']}, rating={$p1['rating']}, value_score={$p1['value_score']}, specs={$p1['specs']}, best_for={$p1['best_for']}, stored_prices=" . json_encode($p1Stored) . "\n"
        . "Product 2: id={$p2['id']}, name={$p2['name']}, price_inr={$p2['numeric_price']}, rating={$p2['rating']}, value_score={$p2['value_score']}, specs={$p2['specs']}, best_for={$p2['best_for']}, stored_prices=" . json_encode($p2Stored) . "\n"
        . "Return JSON with: ai_summary, p1_advantages (up to 3), p2_advantages (up to 3), buyer_recommendation.";

    $schema = [
        'type' => 'OBJECT',
        'properties' => [
            'ai_summary' => ['type' => 'STRING'],
            'p1_advantages' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            'p2_advantages' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            'buyer_recommendation' => ['type' => 'STRING'],
        ],
        'required' => ['ai_summary', 'p1_advantages', 'p2_advantages', 'buyer_recommendation'],
    ];

    $aiRes = $client->generateStructuredJson('compare', $p1['id'] . '_vs_' . $p2['id'], $prompt, $schema, 360);

    $cleanStr = fn($v, $fb, $max = 320) => (is_string($v) && trim($v) !== '') ? mb_substr(trim(strip_tags($v)), 0, $max, 'UTF-8') : $fb;
    $cleanArr = function ($arr, $fb) {
        if (!is_array($arr)) return $fb;
        $out = [];
        foreach ($arr as $s) {
            if (is_string($s) && trim($s) !== '') {
                $out[] = mb_substr(trim(strip_tags($s)), 0, 120, 'UTF-8');
                if (count($out) >= 3) break;
            }
        }
        return !empty($out) ? $out : $fb;
    };

    if ($aiRes['success'] && is_array($aiRes['data'])) {
        $aiSource = 'gemini';
        $fallbackReason = null;
        $g = $aiRes['data'];
        $aiSummary = $cleanStr($g['ai_summary'] ?? null, $fallbackSummary);
        $p1Adv = $cleanArr($g['p1_advantages'] ?? null, $fallbackP1Adv);
        $p2Adv = $cleanArr($g['p2_advantages'] ?? null, $fallbackP2Adv);
        $buyerRec = $cleanStr($g['buyer_recommendation'] ?? null, $fallbackRec, 220);
    } else {
        $aiSource = 'fallback';
        $fallbackReason = $aiRes['fallback_reason'] ?? 'FALLBACK_USED';
        $aiSummary = $fallbackSummary;
        $p1Adv = $fallbackP1Adv;
        $p2Adv = $fallbackP2Adv;
        $buyerRec = $fallbackRec;
    }

    return [
        '_http_code' => 200,
        'status' => 'success',
        'success' => true,
        'ai_source' => $aiSource,
        'fallback_reason' => $fallbackReason,
        'product1' => [
            'id' => $p1['id'],
            'name' => $p1['name'],
            'brand' => $p1['brand'],
            'price' => $p1['price_text'],
            'numeric_price' => (int)$p1['numeric_price'],
            'match_percentage' => (int)$p1['match_percentage'],
            'rating' => (string)$p1['rating'],
            'stored_prices' => $p1Stored,
        ],
        'product2' => [
            'id' => $p2['id'],
            'name' => $p2['name'],
            'brand' => $p2['brand'],
            'price' => $p2['price_text'],
            'numeric_price' => (int)$p2['numeric_price'],
            'match_percentage' => (int)$p2['match_percentage'],
            'rating' => (string)$p2['rating'],
            'stored_prices' => $p2Stored,
        ],
        'winner' => [
            'id' => $winner['id'],
            'name' => $winner['name'],
            'best_for' => $winner['best_for'],
        ],
        'ai_summary' => $aiSummary,
        'p1_advantages' => $p1Adv,
        'p2_advantages' => $p2Adv,
        'buyer_recommendation' => $buyerRec,
        'comparison_matrix' => $specRows,
    ];
}

if (!defined('SMARTCART_AI_LIB_ONLY')) {
    header("Content-Type: application/json; charset=UTF-8");
    require_once __DIR__ . '/../config/db.php';

    try {
        $resp = handleAiCompareRequest($conn, $_GET);
        $code = (int)($resp['_http_code'] ?? 200);
        unset($resp['_http_code']);
        http_response_code($code);
        echo json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'Comparison failed.']);
    }
}
