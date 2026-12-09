<?php
/**
 * Unit tests for Phase 3C Amazon + Flipkart Brand + Model + Color matching
 * and price-integrity safeguards in integrations/compare_prices.php
 * (zero DB writes, zero network calls).
 */

define('COMPARE_PRICES_TEST_MODE', true);
require_once __DIR__ . '/../integrations/compare_prices.php';

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function assertSameVal(mixed $expected, mixed $actual, string $label): void {
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$label} | expected=" . var_export($expected, true) . " actual=" . var_export($actual, true) . "\n");
    }
}

// 1. Samsung Galaxy M07 with "Without Charger" -> EXACT when both colors match
$m07Amz = extractDatasetMatchAttributes(
    'Samsung Galaxy M07 Mobile (Black, 4GB RAM, 64GB Storage) | MediaTek Helio G99 | Without Charger',
    'Samsung',
    '',
    'Mobiles'
);
$m07Flp = extractDatasetMatchAttributes(
    'Samsung Galaxy M07 (Black, 64 GB)',
    'Samsung',
    '',
    'Mobiles'
);
assertSameVal(false, $m07Amz['is_accessory'], '1a. Samsung Galaxy M07 Without Charger is not an accessory');
$r1Exact = classifyDatasetCandidateMatch($m07Amz, $m07Flp, false);
assertSameVal('EXACT', $r1Exact['status'], '1b. Samsung Galaxy M07 same model & Black color (single RAM variant) -> EXACT');
$r1Prob = classifyDatasetCandidateMatch($m07Amz, $m07Flp, true);
assertSameVal('PROBABLE', $r1Prob['status'], '1c. Samsung Galaxy M07 missing RAM with multiple RAM variants possible -> PROBABLE');

// 2. Variant conflicts (RAM, Storage, CPU) -> VARIANT_MISMATCH
$a36Amz = extractDatasetMatchAttributes('Samsung Galaxy A36 5G (Dark Blue, 8GB RAM, 128GB Storage)', 'Samsung', '', 'Mobiles');
$a36Flp = extractDatasetMatchAttributes('Samsung Galaxy A36 5G (Dark Blue, 12GB RAM, 256GB Storage)', 'Samsung', '', 'Mobiles');
assertSameVal('VARIANT_MISMATCH', classifyDatasetCandidateMatch($a36Amz, $a36Flp)['status'], '2a. Different RAM/storage -> VARIANT_MISMATCH');

$redmi14Amz = extractDatasetMatchAttributes('Redmi Note 14 Pro+ 5G (Spectre Blue, 8GB RAM, 128GB Storage)', 'Redmi', '', 'Mobiles');
$redmi14Flp = extractDatasetMatchAttributes('REDMI Note-14 Pro+ 5G (Spectre Blue, 256 GB)', 'Redmi', '', 'Mobiles');
assertSameVal('VARIANT_MISMATCH', classifyDatasetCandidateMatch($redmi14Amz, $redmi14Flp)['status'], '2b. Redmi Note 14 Pro+ 5G 128GB vs 256GB -> VARIANT_MISMATCH');

$moto70Amz = extractDatasetMatchAttributes('Motorola Edge 70 Fusion (Pantone Silhouette, 12GB RAM, 256GB Storage)', 'Motorola', '', 'Mobiles');
$moto70Flp = extractDatasetMatchAttributes('MOTOROLA Edge 70 Fusion (Pantone SILHOUETTE, 512 GB)', 'Motorola', '', 'Mobiles');
assertSameVal('VARIANT_MISMATCH', classifyDatasetCandidateMatch($moto70Amz, $moto70Flp)['status'], '2c. Motorola Edge 70 Fusion 256GB vs 512GB -> VARIANT_MISMATCH');

$asusExpAmz = extractDatasetMatchAttributes('ASUS ExpertBook P1 (i3 14th Gen) Intel Core 3 100U - (8 GB/512 GB SSD/Windows 11 Home) P1403CVAI-S60065WS', 'ASUS', '', 'Laptops');
$asusExpFlp = extractDatasetMatchAttributes('ASUS ExpertBook P1 (i3 14th Gen) Intel Core 3 100U - (16 GB/512 GB SSD/Windows 11 Home) P1403CVAI-S60065WS', 'ASUS', '', 'Laptops');
assertSameVal('VARIANT_MISMATCH', classifyDatasetCandidateMatch($asusExpAmz, $asusExpFlp)['status'], '2d. ASUS ExpertBook P1 8GB vs 16GB -> VARIANT_MISMATCH');

$vivoAmz = extractDatasetMatchAttributes('ASUS Vivobook 15 (2026), Intel Core i3-1315U, 16GB RAM, 512GB SSD, Cool Silver, X1504VA-D5341WS', 'ASUS', '', 'Laptops');
$vivoFlp = extractDatasetMatchAttributes('ASUS Vivobook 15 (2026), Intel Core 3 100U, 16GB RAM, 512GB SSD, Cool Silver, X1504VA-D5341WS', 'ASUS', '', 'Laptops');
assertSameVal('VARIANT_MISMATCH', classifyDatasetCandidateMatch($vivoAmz, $vivoFlp)['status'], '2e. ASUS Vivobook 15 i3-1315U vs Core 3 100U -> VARIANT_MISMATCH');

$onePlus15 = extractDatasetMatchAttributes('OnePlus 15 | 12GB+256GB | Infinite Black', 'OnePlus', '', 'Mobiles');
$redmi15 = extractDatasetMatchAttributes('REDMI 15 5G (Midnight Black, 256 GB)', '', '', 'Mobiles');
assertSameVal('UNMATCHED', classifyDatasetCandidateMatch($onePlus15, $redmi15)['status'], '2f. OnePlus 15 vs Redmi 15 5G -> UNMATCHED');

$hp15Lap = extractDatasetMatchAttributes('HP 15, 13th Gen Intel Core i5-1334U (16GB DDR4, 512GB SSD) Silver', 'HP', '', 'Laptops');
assertSameVal('UNMATCHED', classifyDatasetCandidateMatch($hp15Lap, $redmi15)['status'], '2g. HP 15 vs Redmi 15 5G -> UNMATCHED');

// 3. Same model, color missing on one side -> PROBABLE
$m07NoColor = extractDatasetMatchAttributes('Samsung Galaxy M07 (64 GB)', 'Samsung', '', 'Mobiles');
$r3 = classifyDatasetCandidateMatch($m07Amz, $m07NoColor);
assertSameVal('PROBABLE', $r3['status'], '3. Same model, color missing on one side -> PROBABLE');

// 4. Same model but different colors -> VARIANT_MISMATCH
$m07Blue = extractDatasetMatchAttributes('Samsung Galaxy M07 (Blue, 64 GB)', 'Samsung', '', 'Mobiles');
$r4 = classifyDatasetCandidateMatch($m07Amz, $m07Blue);
assertSameVal('VARIANT_MISMATCH', $r4['status'], '4. Same model but different colors (Black vs Blue) -> VARIANT_MISMATCH');

// 5. Galaxy M07 vs Galaxy F07 -> UNMATCHED
$f07Flp = extractDatasetMatchAttributes('Samsung Galaxy F07 (Black, 64 GB)', 'Samsung', '', 'Mobiles');
$r5 = classifyDatasetCandidateMatch($m07Amz, $f07Flp);
assertSameVal('UNMATCHED', $r5['status'], '5. Galaxy M07 vs Galaxy F07 -> UNMATCHED');

// 6. Different brands -> UNMATCHED
$moto = extractDatasetMatchAttributes('Motorola G06 Power (Black, 64 GB)', 'Motorola', '', 'Mobiles');
$r6 = classifyDatasetCandidateMatch($m07Amz, $moto);
assertSameVal('UNMATCHED', $r6['status'], '6. Different brands -> UNMATCHED');

// 7. Genuine standalone charger vs phone -> UNMATCHED
$charger = extractDatasetMatchAttributes('Samsung 25W Travel Adapter Charger (Black)', 'Samsung', '', 'Mobiles');
assertSameVal(true, $charger['is_accessory'], '7a. Standalone charger is marked accessory');
$r7 = classifyDatasetCandidateMatch($m07Amz, $charger);
assertSameVal('UNMATCHED', $r7['status'], '7b. Standalone charger vs phone -> UNMATCHED');

// 8. HP laptop mentioning GaN Charger -> not classified as an accessory
$hpOmni = extractDatasetMatchAttributes(
    'HP OmniBook 5 ● Intel Core 5 Series 3 Processor 320 ● 8GB LPDDR5 ● 512GB SSD ● Silver ● mh0017TU ● GaN Charger ● AI Laptop',
    'HP',
    '',
    'Laptops'
);
assertSameVal(false, $hpOmni['is_accessory'], '8. HP laptop mentioning GaN Charger is not an accessory');

// 9. Missing or ambiguous model -> UNMATCHED
$genericGalaxy = extractDatasetMatchAttributes('Samsung Galaxy (Black, 64 GB)', 'Samsung', '', 'Mobiles');
$r9a = classifyDatasetCandidateMatch($m07Amz, $genericGalaxy);
assertSameVal('UNMATCHED', $r9a['status'], '9a. Ambiguous model ("Samsung Galaxy") -> UNMATCHED');

$genericHp = extractDatasetMatchAttributes('HP Laptop', 'HP', '', 'Laptops');
$r9b = classifyDatasetCandidateMatch($hpOmni, $genericHp);
assertSameVal('UNMATCHED', $r9b['status'], '9b. Missing laptop model -> UNMATCHED');

// 10. HP 15 vs HP 15s -> UNMATCHED; Pro vs Standard -> UNMATCHED; Audio exact -> EXACT
$hp15 = extractDatasetMatchAttributes('HP 15 (2026) Intel Core 3 100U (Silver)', 'HP', '', 'Laptops');
$hp15s = extractDatasetMatchAttributes('HP 15s Intel Core 3 100U (Silver)', 'HP', '', 'Laptops');
assertSameVal('UNMATCHED', classifyDatasetCandidateMatch($hp15, $hp15s)['status'], '10a. HP 15 vs HP 15s -> UNMATCHED');

$redmiStd = extractDatasetMatchAttributes('Redmi Note 13 5G (Arctic White, 128GB)', 'Redmi', '', 'Mobiles');
$redmiPro = extractDatasetMatchAttributes('Redmi Note 13 Pro 5G (Arctic White, 128GB)', 'Redmi', '', 'Mobiles');
assertSameVal('UNMATCHED', classifyDatasetCandidateMatch($redmiStd, $redmiPro)['status'], '10b. Pro vs standard -> UNMATCHED');

$audAmz = extractDatasetMatchAttributes('JBL Tune 510BT On-Ear Wireless Headphones (Black)', 'JBL', '', 'Audio');
$audFlp = extractDatasetMatchAttributes('JBL Tune 510BT Bluetooth On-Ear Headset (Black)', 'JBL', '', 'Audio');
assertSameVal('EXACT', classifyDatasetCandidateMatch($audAmz, $audFlp)['status'], '10c. Exact audio model & color -> EXACT');

// 11. Direct-linked color conflict & dual-fallback confidence preservation
$sampleProd = ['id' => 'amz_b0fn7qtrpy', 'name' => 'Samsung Galaxy M07', 'brand' => 'Samsung', 'category_name' => 'Mobiles', 'subcategory' => 'Smartphones', 'specs' => ''];
$nowTs = strtotime('2026-12-09 10:55:00');
$amzM07Row = [
    'platform' => 'amazon',
    'platform_item_id' => 'B0FN7QTRPY',
    'title' => 'Samsung Galaxy M07 Mobile (Black, 4GB RAM, 64GB Storage) | Without Charger',
    'price' => 11999,
    'original_price' => 14999,
    'discount_percent' => '20% off',
    'rating' => '4.2',
    'ratings_count' => '120 ratings',
    'in_stock' => 1,
    'seller_name' => 'Amazon India',
    'delivery_info' => 'FREE delivery',
    'offer_text' => '',
    'product_url' => 'https://www.amazon.in/dp/B0FN7QTRPY',
    'image_url' => 'https://m.media-amazon.com/images/I/test.jpg',
    'last_synced_at' => '2026-12-09 09:00:00',
];
$flpM07Row = [
    'platform' => 'flipkart',
    'platform_item_id' => 'MOBHGWKEV2HYWMQP',
    'title' => 'Samsung Galaxy M07 (Black, 64 GB)',
    'price' => 12165,
    'original_price' => 14999,
    'discount_percent' => '19% off',
    'rating' => '4.3',
    'ratings_count' => '80 ratings',
    'in_stock' => 1,
    'seller_name' => 'Flipkart',
    'delivery_info' => 'Free delivery',
    'offer_text' => '',
    'product_url' => 'https://www.flipkart.com/samsung-galaxy-m07-black-64-gb/p/itm123',
    'image_url' => 'https://rukminim2.flixcart.com/test.jpg',
    'last_synced_at' => '2026-12-09 09:00:00',
];

$resM07 = resolveDatasetOfferPair($sampleProd, $amzM07Row, $flpM07Row, 'EXACT', 'EXACT', '', '', false, $nowTs);
assertSameVal('EXACT', $resM07['body']['match_confidence'], '11a. M07 pair -> EXACT');
assertSameVal(true, $resM07['body']['comparison_available'], '11b. M07 -> comparison_available=true');
assertSameVal('Amazon', $resM07['body']['comparison']['cheaper_store'], '11c. M07 cheaper_store=Amazon');
assertSameVal(166, $resM07['body']['comparison']['savings'], '11d. M07 savings=166');
assertSameVal('INR', $resM07['body']['stores']['amazon']['currency'], '11e. amazon.currency=INR');
assertSameVal('INR', $resM07['body']['stores']['flipkart']['currency'], '11f. flipkart.currency=INR');

// Direct-linked color conflict -> VARIANT_MISMATCH, no winner
$flpBlueRow = $flpM07Row;
$flpBlueRow['title'] = 'Samsung Galaxy M07 (Blue, 64 GB)';
$resColorDiff = resolveDatasetOfferPair($sampleProd, $amzM07Row, $flpBlueRow, 'EXACT', 'EXACT', '', '', false, $nowTs);
assertSameVal('VARIANT_MISMATCH', $resColorDiff['body']['match_confidence'], '11g. Direct-linked color conflict -> VARIANT_MISMATCH');
assertSameVal(false, $resColorDiff['body']['comparison_available'], '11h. Color conflict -> comparison_available=false');

// Out-of-stock -> no winner
$flpOosRow = $flpM07Row;
$flpOosRow['in_stock'] = 0;
$resOos = resolveDatasetOfferPair($sampleProd, $amzM07Row, $flpOosRow, 'EXACT', 'EXACT', '', '', false, $nowTs);
assertSameVal(false, $resOos['body']['comparison_available'], '12a. Out-of-stock -> no winner');
assertSameVal('Out of Stock', $resOos['body']['stores']['flipkart']['stock_status'], '12b. Out-of-stock label');

// Invalid URL -> url_valid=false, buy_url=null
$amzBadUrl = $amzM07Row;
$amzBadUrl['product_url'] = 'https://www.amazon.in/#';
$resBadUrl = resolveDatasetOfferPair($sampleProd, $amzBadUrl, $flpM07Row, 'EXACT', 'EXACT', '', '', false, $nowTs);
assertSameVal(false, $resBadUrl['body']['stores']['amazon']['url_valid'], '13a. Invalid URL -> url_valid=false');
assertSameVal(null, $resBadUrl['body']['stores']['amazon']['buy_url'], '13b. Invalid URL -> buy_url=null');

// Resolved-offer comparison on colorless catalog product (e.g. mob_samsung_m07) -> EXACT when offers match
$colorlessProd = ['id' => 'mob_samsung_m07', 'name' => 'Samsung Galaxy M07', 'brand' => 'Samsung', 'category_name' => 'Mobiles', 'subcategory' => 'Smartphones', 'specs' => ''];
$resColorless = resolveDatasetOfferPair($colorlessProd, $amzM07Row, $flpM07Row, 'PROBABLE', 'PROBABLE', 'Colorless catalog', 'Colorless catalog', false, $nowTs);
assertSameVal('EXACT', $resColorless['body']['match_confidence'], '14a. Colorless catalog with Black+Black offers -> EXACT');
assertSameVal(true, $resColorless['body']['comparison_available'], '14b. Colorless catalog resolved EXACT -> comparison_available=true');

// Missing color on Flipkart offer -> PROBABLE, no winner
$flpNoColorRow = $flpM07Row;
$flpNoColorRow['title'] = 'Samsung Galaxy M07 (64 GB)';
$resProb = resolveDatasetOfferPair($sampleProd, $amzM07Row, $flpNoColorRow, 'EXACT', 'PROBABLE', '', 'Color missing', false, $nowTs);
assertSameVal('PROBABLE', $resProb['body']['match_confidence'], '14c. Missing color on offer -> PROBABLE');
assertSameVal(false, $resProb['body']['comparison_available'], '14d. PROBABLE -> comparison_available=false');

// One store unavailable -> UNMATCHED, no winner or fabricated second store
$resOneStore = resolveDatasetOfferPair($sampleProd, $amzM07Row, null, 'EXACT', 'UNMATCHED', '', '', false, $nowTs);
assertSameVal('UNMATCHED', $resOneStore['body']['match_confidence'], '15a. One store unavailable -> UNMATCHED');
assertSameVal(false, $resOneStore['body']['comparison_available'], '15b. One store unavailable -> comparison_available=false');
assertSameVal(false, $resOneStore['body']['stores']['flipkart']['available'], '15c. Missing Flipkart store available=false');

// Stale offer (>24h) -> is_stale=true, freshness_status=older
$amzStaleRow = $amzM07Row;
$amzStaleRow['last_synced_at'] = '2026-12-07 09:00:00';
$resStale = resolveDatasetOfferPair($sampleProd, $amzStaleRow, $flpM07Row, 'EXACT', 'EXACT', '', '', false, $nowTs);
assertSameVal(true, $resStale['body']['stores']['amazon']['is_stale'], '16a. Stale offer (>24h) -> is_stale=true');
assertSameVal('older', $resStale['body']['stores']['amazon']['freshness_status'], '16b. Stale offer -> freshness_status=older');

echo json_encode(['passed' => $passed, 'failed' => $failed], JSON_PRETTY_PRINT) . "\n";
exit($failed > 0 ? 1 : 0);
