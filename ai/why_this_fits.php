<?php
/**
 * Smart Cart AI - Grounded Product Advisor ("Why This Fits") Endpoint
 */

require_once __DIR__ . '/services/GeminiClient.php';

function handleWhyThisFitsRequest(PDO $conn, array $input, ?GeminiClient $geminiClient = null): array {
    $productId = trim((string)($input['product_id'] ?? $input['id'] ?? ''));
    $productName = trim((string)($input['name'] ?? ''));
    $budget = isset($input['budget']) && is_numeric($input['budget']) && (int)$input['budget'] > 0
        ? (int)$input['budget']
        : null;
    $preferences = trim((string)($input['preferences'] ?? ''));
    $userId = isset($input['user_id']) && is_numeric($input['user_id']) ? (int)$input['user_id'] : null;

    if ($productId === '' && $productName === '') {
        return [
            '_http_code' => 400,
            'status' => 'error',
            'success' => false,
            'message' => 'product_id or name parameter is required',
        ];
    }

    if ($productId !== '') {
        $stmt = $conn->prepare("SELECT * FROM products WHERE id = :id OR name = :name LIMIT 1");
        $stmt->execute([':id' => $productId, ':name' => $productId]);
    } else {
        $stmt = $conn->prepare("SELECT * FROM products WHERE name = :name OR id = :id LIMIT 1");
        $stmt->execute([':name' => $productName, ':id' => $productName]);
    }
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        return [
            '_http_code' => 404,
            'status' => 'error',
            'success' => false,
            'message' => 'Product not found',
        ];
    }

    // Load stored user preferences if user_id is provided and preferences are not passed
    if ($preferences === '' && $userId !== null) {
        try {
            $prefStmt = $conn->prepare("SELECT budget_range, priority_focus FROM user_preferences WHERE user_id = :uid LIMIT 1");
            $prefStmt->execute([':uid' => $userId]);
            $prefRow = $prefStmt->fetch(PDO::FETCH_ASSOC);
            if ($prefRow) {
                $preferences = trim((string)($prefRow['priority_focus'] ?? ''));
            }
        } catch (Exception $e) {
            // Ignore optional preference lookup error
        }
    }

    $price = (int)$product['numeric_price'];
    $effectiveBudget = $budget ?? ($price > 0 ? $price : 3000);
    $diff = $effectiveBudget - $price;

    $fallbackBudgetFit = ($budget === null)
        ? "Catalog price is ₹" . number_format($price) . " (no target budget specified)."
        : (($diff >= 0)
            ? "Budget: ₹" . number_format($diff) . " below your ₹" . number_format($effectiveBudget) . " limit."
            : "Budget: ₹" . number_format(abs($diff)) . " above your ₹" . number_format($effectiveBudget) . " limit.");

    $callMic = trim((string)($product['call_mic'] ?? 'N/A'));
    $multipoint = trim((string)($product['multipoint'] ?? 'N/A'));
    $battery = trim((string)($product['battery'] ?? 'N/A'));

    $fallbackUseCaseFit = "Use-case: " . ($callMic !== 'N/A' && $callMic !== '' ? "{$callMic} mic quality" : "Targeted for {$product['best_for']}")
        . ($multipoint === 'Yes' ? " with multipoint device switching." : ".");
    $fallbackRoutineFit = "Routine: " . ($battery !== 'N/A' && $battery !== '' ? "{$battery} battery specification" : "Designed for {$product['category_name']} daily use") . ".";

    // Stored review pros/cons if available
    $revStmt = $conn->prepare("SELECT pros, cons FROM ai_reviews WHERE product_id = :pid LIMIT 1");
    $revStmt->execute([':pid' => $product['id']]);
    $revRow = $revStmt->fetch(PDO::FETCH_ASSOC);

    $fallbackPros = $revRow && !empty($revRow['pros'])
        ? (json_decode((string)$revRow['pros'], true) ?: [])
        : array_values(array_filter([
            "Value score: {$product['value_score']}/10",
            !empty($product['best_for']) ? "Best for: {$product['best_for']}" : null,
            !empty($product['specs']) ? "Specs: {$product['specs']}" : null,
        ]));

    $fallbackCons = $revRow && !empty($revRow['cons'])
        ? (json_decode((string)$revRow['cons'], true) ?: [])
        : [
            "Warranty: " . (!empty($product['warranty']) ? $product['warranty'] : 'Not specified'),
            "No stored user review breakdown available beyond catalog rating ({$product['rating']})",
        ];

    $altStmt = $conn->prepare("SELECT id, name, brand, price_text, rating, match_percentage FROM products WHERE category_name = :cat AND id != :pid ORDER BY match_percentage DESC LIMIT 1");
    $altStmt->execute([':cat' => $product['category_name'], ':pid' => $product['id']]);
    $alternative = $altStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $client = $geminiClient ?? new GeminiClient();
    $cleanPrefs = mb_substr($preferences, 0, 200, 'UTF-8');
    $prompt = "Explain why this catalog product fits the user's requirements using ONLY the verified database attributes below.\n"
        . "Do NOT invent specs, discounts, sellers, ratings, or unavailable values.\n"
        . "Product: id={$product['id']}, name={$product['name']}, brand={$product['brand']}, category={$product['category_name']}, "
        . "price_inr={$price}, rating={$product['rating']}, review_count={$product['review_count']}, specs={$product['specs']}, "
        . "battery={$battery}, call_mic={$callMic}, weight={$product['weight']}, multipoint={$multipoint}, active_nc={$product['active_nc']}, "
        . "warranty={$product['warranty']}, best_for={$product['best_for']}, value_score={$product['value_score']}.\n"
        . "User budget_inr=" . ($budget !== null ? (string)$budget : 'unspecified') . ", preferences=" . ($cleanPrefs !== '' ? $cleanPrefs : 'unspecified') . ".\n"
        . "Return JSON with: headline, budget_fit, use_case_fit, routine_fit, verdict, pros (up to 3), cons (up to 3).";

    $schema = [
        'type' => 'OBJECT',
        'properties' => [
            'headline' => ['type' => 'STRING'],
            'budget_fit' => ['type' => 'STRING'],
            'use_case_fit' => ['type' => 'STRING'],
            'routine_fit' => ['type' => 'STRING'],
            'verdict' => ['type' => 'STRING'],
            'pros' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            'cons' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
        ],
        'required' => ['headline', 'budget_fit', 'use_case_fit', 'routine_fit', 'verdict', 'pros', 'cons'],
    ];

    $aiRes = $client->generateStructuredJson('why_this_fits', $product['id'] . ':' . ($budget ?? 0) . ':' . md5($cleanPrefs), $prompt, $schema, 360);

    $cleanStr = fn($val, $fb, $max = 220) => (is_string($val) && trim($val) !== '') ? mb_substr(trim(strip_tags($val)), 0, $max, 'UTF-8') : $fb;
    $cleanList = function ($arr, $fb) {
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
        $fitReasons = [
            'headline' => $cleanStr($g['headline'] ?? null, 'Why this product is right for you', 100),
            'budget_fit' => $cleanStr($g['budget_fit'] ?? null, $fallbackBudgetFit),
            'use_case_fit' => $cleanStr($g['use_case_fit'] ?? null, $fallbackUseCaseFit),
            'routine_fit' => $cleanStr($g['routine_fit'] ?? null, $fallbackRoutineFit),
            'verdict' => $cleanStr($g['verdict'] ?? null, "Match score {$product['match_percentage']}%", 120),
        ];
        $pros = $cleanList($g['pros'] ?? null, $fallbackPros);
        $cons = $cleanList($g['cons'] ?? null, $fallbackCons);
    } else {
        $aiSource = 'fallback';
        $fallbackReason = $aiRes['fallback_reason'] ?? 'FALLBACK_USED';
        $fitReasons = [
            'headline' => 'Why this product is right for you',
            'budget_fit' => $fallbackBudgetFit,
            'use_case_fit' => $fallbackUseCaseFit,
            'routine_fit' => $fallbackRoutineFit,
            'verdict' => "Match score {$product['match_percentage']}%",
        ];
        $pros = $fallbackPros;
        $cons = $fallbackCons;
    }

    return [
        '_http_code' => 200,
        'status' => 'success',
        'success' => true,
        'ai_source' => $aiSource,
        'fallback_reason' => $fallbackReason,
        'product' => [
            'id' => $product['id'],
            'name' => $product['name'],
            'brand' => $product['brand'],
            'price' => $product['price_text'],
            'numeric_price' => $price,
            'match_percentage' => (int)$product['match_percentage'],
            'value_score' => (float)$product['value_score'],
            'rating' => (string)$product['rating'],
        ],
        'ai_fit_reasons' => $fitReasons,
        'pros' => $pros,
        'cons' => $cons,
        'alternative_product' => $alternative,
    ];
}

if (!defined('SMARTCART_AI_LIB_ONLY')) {
    header("Content-Type: application/json; charset=UTF-8");
    require_once __DIR__ . '/../config/db.php';

    try {
        $resp = handleWhyThisFitsRequest($conn, $_GET);
        $code = (int)($resp['_http_code'] ?? 200);
        unset($resp['_http_code']);
        http_response_code($code);
        echo json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'AI advisor failed.']);
    }
}
