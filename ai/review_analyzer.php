<?php
/**
 * Smart Cart AI - Grounded Review Analyzer Endpoint
 *
 * Reads actual review records from `ai_reviews` only. Never fabricates sample
 * or synthetic reviews when no `ai_reviews` row exists for a product.
 */

require_once __DIR__ . '/services/GeminiClient.php';

function sanitizeStringList($items, int $max = 5): array {
    if (!is_array($items)) {
        return [];
    }
    $out = [];
    foreach ($items as $item) {
        if (!is_string($item)) {
            continue;
        }
        $clean = mb_substr(trim(strip_tags($item)), 0, 140, 'UTF-8');
        if ($clean !== '') {
            $out[] = $clean;
            if (count($out) >= $max) {
                break;
            }
        }
    }
    return $out;
}

function handleReviewAnalyzerRequest(PDO $conn, array $input, ?GeminiClient $geminiClient = null): array {
    $productId = trim((string)($input['product_id'] ?? $input['id'] ?? ''));
    $name = trim((string)($input['name'] ?? ''));

    if ($productId === '' && $name === '') {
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
        $stmt->execute([':name' => $name, ':id' => $name]);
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

    $revStmt = $conn->prepare("SELECT * FROM ai_reviews WHERE product_id = :pid LIMIT 1");
    $revStmt->execute([':pid' => $product['id']]);
    $review = $revStmt->fetch(PDO::FETCH_ASSOC);

    if (!$review) {
        return [
            '_http_code' => 200,
            'status' => 'success',
            'success' => true,
            'reviews_available' => false,
            'ai_source' => 'unavailable',
            'fallback_reason' => 'NO_REVIEW_DATA',
            'product' => [
                'id' => $product['id'],
                'name' => $product['name'],
                'brand' => $product['brand'],
                'rating' => (string)$product['rating'],
                'review_count' => (int)$product['review_count'],
            ],
            'dataset_info' => [
                'dataset_label' => 'NO STORED REVIEW RECORDS',
                'sample_reviews_count' => 0,
                'sample_period' => null,
            ],
            'rating_breakdown' => [
                'overall_rating' => (string)$product['rating'],
                'star_breakdown' => [],
            ],
            'ai_summary' => "No stored review records are available in the database for {$product['name']}. Catalog rating ({$product['rating']} across {$product['review_count']} ratings) is a product attribute and not review text.",
            'sentiment_analysis' => null,
            'pros' => [],
            'cons' => [],
            'recommendation_verdict' => 'Review data unavailable',
        ];
    }

    $sampleCount = max(1, (int)$review['sample_count']);
    $s5 = (int)$review['star_5_count'];
    $s4 = (int)$review['star_4_count'];
    $s3 = (int)$review['star_3_count'];
    $s2 = (int)$review['star_2_count'];
    $s1 = (int)$review['star_1_count'];
    $pos = (int)$review['positive_pct'];
    $neu = (int)$review['neutral_pct'];
    $neg = (int)$review['negative_pct'];
    $dbSummary = (string)($review['ai_summary'] ?? '');
    $dbPros = sanitizeStringList(json_decode((string)($review['pros'] ?? '[]'), true) ?: [], 5);
    $dbCons = sanitizeStringList(json_decode((string)($review['cons'] ?? '[]'), true) ?: [], 5);
    $period = (string)($review['sample_period'] ?? '');

    $client = $geminiClient ?? new GeminiClient();
    $prompt = "Summarize ONLY the stored review analysis below for {$product['name']} ({$product['brand']}).\n"
        . "Do NOT invent new reviews, ratings, percentages, or claims outside this data.\n"
        . "Stored review stats: sample_count={$sampleCount}, positive={$pos}%, neutral={$neu}%, negative={$neg}%, period={$period}.\n"
        . "Stored summary: {$dbSummary}\n"
        . "Stored pros: " . json_encode($dbPros, JSON_UNESCAPED_UNICODE) . "\n"
        . "Stored cons: " . json_encode($dbCons, JSON_UNESCAPED_UNICODE) . "\n"
        . "Return JSON with: ai_summary (concise grounded summary), top_loved_features (array of up to 4 pros), "
        . "common_complaints (array of up to 4 cons), recommendation_verdict (short verdict string).";

    $schema = [
        'type' => 'OBJECT',
        'properties' => [
            'ai_summary' => ['type' => 'STRING'],
            'top_loved_features' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            'common_complaints' => ['type' => 'ARRAY', 'items' => ['type' => 'STRING']],
            'recommendation_verdict' => ['type' => 'STRING'],
        ],
        'required' => ['ai_summary', 'top_loved_features', 'common_complaints', 'recommendation_verdict'],
    ];

    $aiRes = $client->generateStructuredJson('review_analyzer', $product['id'] . ':' . md5($dbSummary), $prompt, $schema, 320);

    if ($aiRes['success'] && is_array($aiRes['data'])) {
        $aiSource = 'gemini';
        $fallbackReason = null;
        $g = $aiRes['data'];
        $summary = !empty($g['ai_summary']) && is_string($g['ai_summary']) ? mb_substr(trim(strip_tags($g['ai_summary'])), 0, 400, 'UTF-8') : $dbSummary;
        $pros = sanitizeStringList($g['top_loved_features'] ?? [], 4) ?: $dbPros;
        $cons = sanitizeStringList($g['common_complaints'] ?? [], 4) ?: $dbCons;
        $verdict = !empty($g['recommendation_verdict']) && is_string($g['recommendation_verdict'])
            ? mb_substr(trim(strip_tags($g['recommendation_verdict'])), 0, 120, 'UTF-8')
            : 'Based on stored review dataset';
    } else {
        $aiSource = 'fallback';
        $fallbackReason = $aiRes['fallback_reason'] ?? 'FALLBACK_USED';
        $summary = $dbSummary;
        $pros = $dbPros;
        $cons = $dbCons;
        $verdict = 'Based on stored review dataset';
    }

    return [
        '_http_code' => 200,
        'status' => 'success',
        'success' => true,
        'reviews_available' => true,
        'ai_source' => $aiSource,
        'fallback_reason' => $fallbackReason,
        'product' => [
            'id' => $product['id'],
            'name' => $product['name'],
            'brand' => $product['brand'],
            'rating' => (string)$product['rating'],
            'review_count' => (int)$product['review_count'],
        ],
        'dataset_info' => [
            'dataset_label' => 'STORED REVIEW DATASET',
            'sample_reviews_count' => $sampleCount,
            'sample_period' => $period,
        ],
        'rating_breakdown' => [
            'overall_rating' => (string)$product['rating'],
            'star_breakdown' => [
                ['star' => '5', 'count' => $s5, 'progress' => round($s5 / $sampleCount, 2)],
                ['star' => '4', 'count' => $s4, 'progress' => round($s4 / $sampleCount, 2)],
                ['star' => '3', 'count' => $s3, 'progress' => round($s3 / $sampleCount, 2)],
                ['star' => '2', 'count' => $s2, 'progress' => round($s2 / $sampleCount, 2)],
                ['star' => '1', 'count' => $s1, 'progress' => round($s1 / $sampleCount, 2)],
            ],
        ],
        'ai_summary' => $summary,
        'sentiment_analysis' => [
            'positive_percentage' => $pos,
            'neutral_percentage' => $neu,
            'negative_percentage' => $neg,
            'positive_label' => "{$pos}% Positive",
            'neutral_label' => "{$neu}% Neutral",
            'negative_label' => "{$neg}% Critical",
        ],
        'pros' => $pros,
        'cons' => $cons,
        'recommendation_verdict' => $verdict,
    ];
}

if (!defined('SMARTCART_AI_LIB_ONLY')) {
    header("Content-Type: application/json; charset=UTF-8");
    require_once __DIR__ . '/../config/db.php';

    try {
        $resp = handleReviewAnalyzerRequest($conn, $_GET);
        $code = (int)($resp['_http_code'] ?? 200);
        unset($resp['_http_code']);
        http_response_code($code);
        echo json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'AI review analyzer failed.']);
    }
}
