<?php
/**
 * Smart Cart AI — JSON Catalog Product Importer (CLI Only)
 * ========================================================
 *
 * Imports curated product catalog records (and optional `needs` tags) from a JSON
 * file into MariaDB tables `products` and `product_needs`.
 *
 * Usage:
 *   Dry run (validate JSON only, zero DB writes):
 *     C:\xampp\php\php.exe scripts\import_products_json.php --file=database\sample_products_import.json --dry-run
 *
 *   Commit import to local `smart_cart` DB:
 *     C:\xampp\php\php.exe scripts\import_products_json.php --file=path\to\products.json --commit
 *
 * Accepted JSON formats:
 *   1. Top-level array of product objects: [ { "id": "...", ... }, ... ]
 *   2. Object wrapping a "products" array: { "products": [ { "id": "...", ... }, ... ] }
 */

if (php_sapi_name() !== 'cli' && !defined('TEST_RUNNER_ACTIVE')) {
    http_response_code(403);
    echo "This script can only be executed from the command line (CLI).\n";
    exit(1);
}

class ProductJsonImporter {
    private const ALLOWED_DECISION_TAGS = ['BUY', 'CONSIDER', 'WAIT'];

    /**
     * Parses and validates a JSON file into normalized product records ready for DB upsert.
     *
     * @return array{valid:bool, products:array<int, array<string, mixed>>, errors:array<int, string>}
     */
    public static function loadAndValidateFile(string $filePath): array {
        if (!is_file($filePath)) {
            return [
                'valid' => false,
                'products' => [],
                'errors' => ["JSON file not found: {$filePath}"],
            ];
        }

        $raw = @file_get_contents($filePath);
        if ($raw === false || trim($raw) === '') {
            return [
                'valid' => false,
                'products' => [],
                'errors' => ["JSON file is empty or unreadable: {$filePath}"],
            ];
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            return [
                'valid' => false,
                'products' => [],
                'errors' => ['Invalid JSON syntax: ' . json_last_error_msg()],
            ];
        }

        $rows = isset($decoded['products']) && is_array($decoded['products'])
            ? $decoded['products']
            : $decoded;

        if (empty($rows) || !array_is_list($rows)) {
            return [
                'valid' => false,
                'products' => [],
                'errors' => ['JSON must be a non-empty array of products or {"products": [...]}.'],
            ];
        }

        $normalized = [];
        $errors = [];
        $seenIds = [];

        foreach ($rows as $idx => $row) {
            $label = 'Row #' . ($idx + 1);
            if (!is_array($row)) {
                $errors[] = "{$label}: Must be a JSON object.";
                continue;
            }

            $id = strtolower(trim((string)($row['id'] ?? '')));
            if (!preg_match('/^[a-z0-9_]{2,50}$/', $id)) {
                $errors[] = "{$label}: 'id' must be 2-50 chars of [a-z0-9_].";
                continue;
            }
            if (isset($seenIds[$id])) {
                $errors[] = "{$label}: Duplicate product id '{$id}' in JSON file.";
                continue;
            }
            $seenIds[$id] = true;

            $name = trim((string)($row['name'] ?? ''));
            $brand = trim((string)($row['brand'] ?? ''));
            $category = trim((string)($row['category_name'] ?? ($row['category'] ?? '')));
            $subcategory = trim((string)($row['subcategory'] ?? ''));

            if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
                $errors[] = "{$label} ({$id}): 'name' is required (1-150 chars).";
                continue;
            }
            if ($brand === '' || mb_strlen($brand, 'UTF-8') > 100) {
                $errors[] = "{$label} ({$id}): 'brand' is required (1-100 chars).";
                continue;
            }
            if ($category === '' || mb_strlen($category, 'UTF-8') > 50) {
                $errors[] = "{$label} ({$id}): 'category_name' is required (1-50 chars).";
                continue;
            }
            if ($subcategory === '' || mb_strlen($subcategory, 'UTF-8') > 100) {
                $errors[] = "{$label} ({$id}): 'subcategory' is required (1-100 chars).";
                continue;
            }

            $rawNumPrice = $row['numeric_price'] ?? null;
            if (!is_numeric($rawNumPrice) || (int)$rawNumPrice <= 0) {
                $errors[] = "{$label} ({$id}): 'numeric_price' must be a positive integer.";
                continue;
            }
            $numericPrice = (int)round((float)$rawNumPrice);

            $priceText = trim((string)($row['price_text'] ?? ($row['price'] ?? '')));
            if ($priceText === '') {
                $priceText = '₹' . number_format($numericPrice);
            }
            if (mb_strlen($priceText, 'UTF-8') > 50) {
                $priceText = mb_substr($priceText, 0, 50, 'UTF-8');
            }

            $rating = isset($row['rating']) && is_numeric($row['rating'])
                ? max(0.0, min(5.0, round((float)$row['rating'], 1)))
                : 4.0;
            $reviewCount = isset($row['review_count']) && is_numeric($row['review_count'])
                ? max(0, (int)$row['review_count'])
                : 0;
            $stockQty = isset($row['stock_quantity']) && is_numeric($row['stock_quantity'])
                ? max(0, (int)$row['stock_quantity'])
                : 10;

            $valueScore = isset($row['value_score']) && is_numeric($row['value_score'])
                ? max(0.0, min(10.0, round((float)$row['value_score'], 1)))
                : 8.0;
            $matchPct = isset($row['match_percentage']) && is_numeric($row['match_percentage'])
                ? max(0, min(100, (int)$row['match_percentage']))
                : 90;
            $matchScoreText = trim((string)($row['match_score_text'] ?? ($matchPct . '% match')));
            if ($matchScoreText === '') {
                $matchScoreText = $matchPct . '% match';
            }

            $decisionTag = strtoupper(trim((string)($row['decision_tag'] ?? 'BUY')));
            if (!in_array($decisionTag, self::ALLOWED_DECISION_TAGS, true)) {
                $errors[] = "{$label} ({$id}): 'decision_tag' must be BUY, CONSIDER, or WAIT.";
                continue;
            }

            $imageUrl = trim((string)($row['image_url'] ?? ''));
            if ($imageUrl !== '' && !preg_match('/^https:\/\//i', $imageUrl)) {
                $errors[] = "{$label} ({$id}): 'image_url' must start with https:// when provided.";
                continue;
            }

            $needs = [];
            if (isset($row['needs']) && is_array($row['needs'])) {
                foreach ($row['needs'] as $tag) {
                    $t = trim((string)$tag);
                    if ($t !== '' && mb_strlen($t, 'UTF-8') <= 100 && !in_array($t, $needs, true)) {
                        $needs[] = $t;
                    }
                }
            }

            $normalized[] = [
                'id' => $id,
                'name' => $name,
                'brand' => $brand,
                'category_name' => $category,
                'subcategory' => $subcategory,
                'price_text' => $priceText,
                'numeric_price' => $numericPrice,
                'rating' => number_format($rating, 1, '.', ''),
                'review_count' => $reviewCount,
                'stock_quantity' => $stockQty,
                'description' => trim((string)($row['description'] ?? '')),
                'specs' => trim((string)($row['specs'] ?? '')),
                'battery' => self::truncateStr($row['battery'] ?? 'N/A', 50),
                'call_mic' => self::truncateStr($row['call_mic'] ?? 'N/A', 100),
                'weight' => self::truncateStr($row['weight'] ?? 'N/A', 50),
                'multipoint' => self::truncateStr($row['multipoint'] ?? 'N/A', 50),
                'active_nc' => self::truncateStr($row['active_nc'] ?? 'N/A', 50),
                'app_eq' => self::truncateStr($row['app_eq'] ?? 'N/A', 50),
                'warranty' => self::truncateStr($row['warranty'] ?? '1 year', 50),
                'value_score' => number_format($valueScore, 1, '.', ''),
                'match_score_text' => self::truncateStr($matchScoreText, 50),
                'match_percentage' => $matchPct,
                'decision_tag' => $decisionTag,
                'best_for' => self::truncateStr($row['best_for'] ?? 'General use', 255),
                'recommendation_summary' => trim((string)($row['recommendation_summary'] ?? '')),
                'image_url' => self::truncateStr($imageUrl, 255),
                'needs' => $needs,
            ];
        }

        return [
            'valid' => empty($errors),
            'products' => $normalized,
            'errors' => $errors,
        ];
    }

    /**
     * Upserts validated product records into `products` and refreshes `product_needs`.
     *
     * @param array<int, array<string, mixed>> $products
     * @return array{inserted:int, updated:int, needs_written:int}
     */
    public static function commitToDatabase(PDO $conn, array $products): array {
        $existsStmt = $conn->prepare('SELECT 1 FROM products WHERE id = :id LIMIT 1');

        $upsertStmt = $conn->prepare(
            'INSERT INTO products (
                id, name, brand, category_name, subcategory, price_text, numeric_price,
                rating, review_count, stock_quantity, description, specs, battery,
                call_mic, weight, multipoint, active_nc, app_eq, warranty,
                value_score, match_score_text, match_percentage, decision_tag,
                best_for, recommendation_summary, image_url
            ) VALUES (
                :id, :name, :brand, :category_name, :subcategory, :price_text, :numeric_price,
                :rating, :review_count, :stock_quantity, :description, :specs, :battery,
                :call_mic, :weight, :multipoint, :active_nc, :app_eq, :warranty,
                :value_score, :match_score_text, :match_percentage, :decision_tag,
                :best_for, :recommendation_summary, :image_url
            ) ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                brand = VALUES(brand),
                category_name = VALUES(category_name),
                subcategory = VALUES(subcategory),
                price_text = VALUES(price_text),
                numeric_price = VALUES(numeric_price),
                rating = VALUES(rating),
                review_count = VALUES(review_count),
                stock_quantity = VALUES(stock_quantity),
                description = VALUES(description),
                specs = VALUES(specs),
                battery = VALUES(battery),
                call_mic = VALUES(call_mic),
                weight = VALUES(weight),
                multipoint = VALUES(multipoint),
                active_nc = VALUES(active_nc),
                app_eq = VALUES(app_eq),
                warranty = VALUES(warranty),
                value_score = VALUES(value_score),
                match_score_text = VALUES(match_score_text),
                match_percentage = VALUES(match_percentage),
                decision_tag = VALUES(decision_tag),
                best_for = VALUES(best_for),
                recommendation_summary = VALUES(recommendation_summary),
                image_url = VALUES(image_url)'
        );

        $delNeedsStmt = $conn->prepare('DELETE FROM product_needs WHERE product_id = :pid');
        $insNeedStmt = $conn->prepare('INSERT INTO product_needs (product_id, need_tag) VALUES (:pid, :tag)');

        $inserted = 0;
        $updated = 0;
        $needsWritten = 0;

        $conn->beginTransaction();
        try {
            foreach ($products as $p) {
                $existsStmt->execute([':id' => $p['id']]);
                $alreadyExists = (bool)$existsStmt->fetchColumn();

                $upsertStmt->execute([
                    ':id' => $p['id'],
                    ':name' => $p['name'],
                    ':brand' => $p['brand'],
                    ':category_name' => $p['category_name'],
                    ':subcategory' => $p['subcategory'],
                    ':price_text' => $p['price_text'],
                    ':numeric_price' => $p['numeric_price'],
                    ':rating' => $p['rating'],
                    ':review_count' => $p['review_count'],
                    ':stock_quantity' => $p['stock_quantity'],
                    ':description' => $p['description'],
                    ':specs' => $p['specs'],
                    ':battery' => $p['battery'],
                    ':call_mic' => $p['call_mic'],
                    ':weight' => $p['weight'],
                    ':multipoint' => $p['multipoint'],
                    ':active_nc' => $p['active_nc'],
                    ':app_eq' => $p['app_eq'],
                    ':warranty' => $p['warranty'],
                    ':value_score' => $p['value_score'],
                    ':match_score_text' => $p['match_score_text'],
                    ':match_percentage' => $p['match_percentage'],
                    ':decision_tag' => $p['decision_tag'],
                    ':best_for' => $p['best_for'],
                    ':recommendation_summary' => $p['recommendation_summary'],
                    ':image_url' => $p['image_url'],
                ]);

                if ($alreadyExists) {
                    $updated++;
                } else {
                    $inserted++;
                }

                if (!empty($p['needs'])) {
                    $delNeedsStmt->execute([':pid' => $p['id']]);
                    foreach ($p['needs'] as $tag) {
                        $insNeedStmt->execute([':pid' => $p['id'], ':tag' => $tag]);
                        $needsWritten++;
                    }
                }
            }

            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            throw $e;
        }

        return [
            'inserted' => $inserted,
            'updated' => $updated,
            'needs_written' => $needsWritten,
        ];
    }

    private static function truncateStr($val, int $maxLen): string {
        $s = trim((string)$val);
        if (mb_strlen($s, 'UTF-8') > $maxLen) {
            return mb_substr($s, 0, $maxLen, 'UTF-8');
        }
        return $s;
    }
}

if (!defined('TEST_RUNNER_ACTIVE')) {
    $opts = getopt('', ['file:', 'dry-run', 'commit']);
    $file = $opts['file'] ?? '';
    $commit = isset($opts['commit']) && !isset($opts['dry-run']);

    if ($file === '') {
        fwrite(STDERR, "Usage: php scripts/import_products_json.php --file=<path-to-json> [--dry-run | --commit]\n");
        exit(1);
    }

    $validation = ProductJsonImporter::loadAndValidateFile($file);
    if (!$validation['valid']) {
        fwrite(STDERR, "Validation failed:\n");
        foreach ($validation['errors'] as $err) {
            fwrite(STDERR, "  - {$err}\n");
        }
        exit(1);
    }

    $count = count($validation['products']);
    if (!$commit) {
        echo "[DRY-RUN] Validated {$count} product(s) from {$file}. Zero database writes performed.\n";
        foreach ($validation['products'] as $p) {
            echo "  * {$p['id']} | {$p['name']} ({$p['category_name']} / {$p['subcategory']}) | {$p['price_text']} | needs=" . count($p['needs']) . "\n";
        }
        echo "Re-run with --commit when MySQL is running to import into smart_cart.\n";
        exit(0);
    }

    require_once __DIR__ . '/../config/db.php';
    global $conn;
    $stats = ProductJsonImporter::commitToDatabase($conn, $validation['products']);
    echo "[COMMITTED] Processed {$count} product(s): inserted={$stats['inserted']}, updated={$stats['updated']}, needs_written={$stats['needs_written']}.\n";
    exit(0);
}
