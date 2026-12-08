<?php
// C:\xampp\htdocs\smartcart_backend\price_tracking\set_alert.php
// SMART CART AI - Secure Target Price Alert Creation / Upsert

header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../auth/auth_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Only POST requests are allowed"
    ]);
    exit;
}

// 1. Enforce Token Authentication (derives user_id strictly from validated token)
$userId = getAuthenticatedUserId($conn);

$raw = file_get_contents("php://input");
$data = json_decode($raw, true);
if (!is_array($data)) $data = $_POST;

$productId = trim((string)($data["product_id"] ?? ""));
$rawPrice = $data["target_price"] ?? null;

if ($rawPrice === null || $productId === "") {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "product_id and target_price are required"
    ]);
    exit;
}

// Parse price: remove any currency symbols or formatting
$cleanPriceStr = str_replace(['₹', 'INR', ',', ' '], '', (string)$rawPrice);
$targetPrice = filter_var($cleanPriceStr, FILTER_VALIDATE_FLOAT);

// Validate price bounds: positive, 1.00 to 10,000,000.00
if ($targetPrice === false || $targetPrice < 1.00 || $targetPrice > 10000000.00) {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Target price must be a positive number between 1.00 and 10,000,000.00"
    ]);
    exit;
}

$targetPriceInt = (int)round($targetPrice);

try {
    // 2. Validate product exists in catalog
    $pStmt = $conn->prepare("SELECT id, name, price_text, numeric_price FROM products WHERE id = :pid LIMIT 1");
    $pStmt->execute([':pid' => $productId]);
    $prod = $pStmt->fetch(PDO::FETCH_ASSOC);

    if (!$prod) {
        http_response_code(404);
        echo json_encode([
            "status" => "error",
            "success" => false,
            "message" => "Product not found in catalog"
        ]);
        exit;
    }

    // 3. Ownership-safe upsert strictly scoped to authenticated $userId
    $upsertSql = "INSERT INTO price_tracking (user_id, product_id, target_price, is_active, created_at)
                  VALUES (:uid, :pid, :tp, 1, NOW())
                  ON DUPLICATE KEY UPDATE 
                      target_price = VALUES(target_price), 
                      is_active = 1,
                      updated_at = NOW()";
    $stmt = $conn->prepare($upsertSql);
    $stmt->execute([
        ':uid' => $userId,
        ':pid' => $productId,
        ':tp' => $targetPriceInt
    ]);

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "success" => true,
        "message" => "Target price alert saved successfully",
        "data" => [
            "product_id" => $prod['id'],
            "product_name" => $prod['name'],
            "current_catalog_price" => (int)$prod['numeric_price'],
            "current_catalog_price_text" => $prod['price_text'],
            "target_price" => $targetPriceInt,
            "target_price_formatted" => "₹" . number_format($targetPriceInt),
            "is_active" => 1
        ]
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error while saving price alert"
    ]);
}
