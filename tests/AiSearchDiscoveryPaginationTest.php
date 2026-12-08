<?php
/**
 * Read-only integration tests for Smart Cart AI Shopping Assistant Product Discovery (`ai/search.php` & `ai/chat.php`).
 * Uses real `smart_cart` MySQL catalog (SELECT only) and mocked/disabled GeminiClient (zero outbound API calls).
 */

define('SMARTCART_AI_SEARCH_LIB_ONLY', true);
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../ai/search.php';

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$disabledGemini = new GeminiClient(
    '',
    null,
    null,
    null,
    null,
    sys_get_temp_dir() . '/smartcart_test_gemini',
    null,
    false
);

$rlDir = sys_get_temp_dir() . '/smartcart_test_rl_' . getmypid();

// 1. Samsung mobiles under ₹20,000 (fallback mode)
$res1 = handleAiSearchRequest($conn, ['query' => 'I need a Samsung mobile under ₹20,000'], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($res1['_http_code'] === 200 && $res1['success'] === true, 'Samsung under 20000 returns 200');
assertTrue($res1['ai_source'] === 'fallback', 'Gemini unavailable uses fallback');
assertTrue(($res1['parsed_filters']['brand'] ?? '') === 'Samsung', 'Parsed brand = Samsung');
assertTrue(($res1['parsed_filters']['category'] ?? '') === 'Mobiles', 'Parsed category = Mobiles');
assertTrue(($res1['parsed_filters']['max_price'] ?? 0) === 20000, 'Parsed max_price = 20000');
assertTrue($res1['total_count'] > 0 && count($res1['products']) > 0, 'Samsung under 20000 returns matching DB products');
$allUnder20k = true;
foreach ($res1['products'] as $p) {
    if ($p['numeric_price'] > 20000) { $allUnder20k = false; break; }
}
assertTrue($allUnder20k, 'All Samsung results have numeric_price <= 20000');

// 2. Different brands and categories
$resJbl = handleAiSearchRequest($conn, ['query' => 'Best JBL headphones below 3000'], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($resJbl['success'] === true && ($resJbl['parsed_filters']['brand'] ?? '') === 'JBL' && ($resJbl['parsed_filters']['category'] ?? '') === 'Audio', 'JBL Audio filter extracted');

$resVivo = handleAiSearchRequest($conn, ['query' => 'Show all available Vivo 5G phones'], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($resVivo['success'] === true && ($resVivo['parsed_filters']['brand'] ?? '') === 'Vivo' && ($resVivo['parsed_filters']['category'] ?? '') === 'Mobiles' && $resVivo['total_count'] > 0, 'Vivo 5G phones returns matches');

$resLaptop = handleAiSearchRequest($conn, ['query' => 'I need a laptop with 16GB RAM under 60000'], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($resLaptop['success'] === true && ($resLaptop['parsed_filters']['category'] ?? '') === 'Laptops' && ($resLaptop['parsed_filters']['max_price'] ?? 0) === 60000, 'Laptop 16GB under 60000 parsed');

// 3. Min and max price filtering
$resRange = handleAiSearchRequest($conn, ['query' => 'Samsung mobile between 15000 and 25000'], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue(($resRange['parsed_filters']['min_price'] ?? 0) === 15000 && ($resRange['parsed_filters']['max_price'] ?? 0) === 25000, 'Min and max price parsed for between range');
$inRange = true;
foreach ($resRange['products'] as $p) {
    if ($p['numeric_price'] < 15000 || $p['numeric_price'] > 25000) { $inRange = false; break; }
}
assertTrue($inRange, 'All range results fall within 15000..25000');

// 4. Empty search results
$resEmpty = handleAiSearchRequest($conn, ['query' => 'nonexistentbrandxyz9999 under 500'], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($resEmpty['_http_code'] === 200 && $resEmpty['total_count'] === 0 && count($resEmpty['products']) === 0 && $resEmpty['has_more'] === false, 'Empty search returns 0 count and has_more=false');

// 5 & 6 & 7. More than 25 matching products + Load subsequent pages + No duplicate IDs across pages
$resP1 = handleAiSearchRequest($conn, ['query' => 'Show me mobiles under 25k', 'page' => 1, 'page_size' => 25], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($resP1['total_count'] > 25, 'Mobiles under 25k has > 25 total matches (' . $resP1['total_count'] . ')');
assertTrue(count($resP1['products']) === 25 && $resP1['page'] === 1 && $resP1['has_more'] === true && $resP1['next_page'] === 2, 'Page 1 returns 25 items and has_more=true');

$resP2 = handleAiSearchRequest($conn, ['query' => 'Show me mobiles under 25k', 'page' => 2, 'page_size' => 25, 'filters' => $resP1['parsed_filters']], $disabledGemini, ['storage_dir' => $rlDir, 'client_ip' => '127.0.0.1']);
assertTrue($resP2['ai_source'] === 'cached_filters', 'Page 2 reuses filters without calling Gemini');
assertTrue($resP2['page'] === 2 && count($resP2['products']) > 0 && $resP2['total_count'] === $resP1['total_count'], 'Page 2 returns remaining items with identical total_count');

$ids1 = array_column($resP1['products'], 'id');
$ids2 = array_column($resP2['products'], 'id');
$overlap = array_intersect($ids1, $ids2);
assertTrue(count($overlap) === 0, 'Zero duplicate product IDs between page 1 and page 2');

// 9. Store platform prices attached (including missing Amazon or Flipkart handled honestly)
$hasStoreStructure = true;
$sawMissingStore = false;
foreach ($resP1['products'] as $p) {
    if (!isset($p['store_prices']['amazon'], $p['store_prices']['flipkart'])) {
        $hasStoreStructure = false;
        break;
    }
    if ($p['store_prices']['amazon']['available'] === false || $p['store_prices']['flipkart']['available'] === false) {
        $sawMissingStore = true;
    }
}
assertTrue($hasStoreStructure, 'Every product includes store_prices.amazon and store_prices.flipkart');
assertTrue($sawMissingStore, 'Missing Amazon/Flipkart prices are explicitly marked unavailable');

// 10. Invalid page parameters
$resBad0 = handleAiSearchRequest($conn, ['query' => 'Samsung mobile', 'page' => 0], $disabledGemini);
$resBadNeg = handleAiSearchRequest($conn, ['query' => 'Samsung mobile', 'page' => -2], $disabledGemini);
$resBadStr = handleAiSearchRequest($conn, ['query' => 'Samsung mobile', 'page' => 'abc'], $disabledGemini);
assertTrue($resBad0['_http_code'] === 400 && ($resBad0['error_code'] ?? '') === 'INVALID_PAGE_PARAMETER', 'page=0 rejected with 400');
assertTrue($resBadNeg['_http_code'] === 400 && ($resBadNeg['error_code'] ?? '') === 'INVALID_PAGE_PARAMETER', 'page=-2 rejected with 400');
assertTrue($resBadStr['_http_code'] === 400 && ($resBadStr['error_code'] ?? '') === 'INVALID_PAGE_PARAMETER', 'page=abc rejected with 400');

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
