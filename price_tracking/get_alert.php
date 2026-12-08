<?php
// C:\xampp\htdocs\smartcart_backend\price_tracking\get_alert.php
// SMART CART AI - Retrieve Target Price Alert for a Product

header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../auth/auth_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Only GET requests are allowed"
    ]);
    exit;
}

$userId = getAuthenticatedUserId($conn);
$productId = trim((string)($_GET["product_id"] ?? ""));

if ($productId === "") {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "product_id is required"
    ]);
    exit;
}

try {
    $stmt = $conn->prepare("
        SELECT pt.product_id, pt.target_price, pt.is_active, pt.created_at, pt.updated_at,
               p.name AS product_name, p.numeric_price AS current_catalog_price, p.price_text
        FROM price_tracking pt
        LEFT JOIN products p ON pt.product_id = p.id
        WHERE pt.user_id = :uid AND pt.product_id = :pid
        LIMIT 1
    ");
    $stmt->execute([':uid' => $userId, ':pid' => $productId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row && (int)$row['is_active'] === 1) {
        $tp = (int)$row['target_price'];
        http_response_code(200);
        echo json_encode([
            "status" => "success",
            "success" => true,
            "has_alert" => true,
            "data" => [
                "product_id" => $row['product_id'],
                "product_name" => $row['product_name'],
                "target_price" => $tp,
                "target_price_formatted" => "₹" . number_format($tp),
                "current_catalog_price" => (int)($row['current_catalog_price'] ?? 0),
                "is_active" => (int)$row['is_active'],
                "created_at" => $row['created_at'],
                "updated_at" => $row['updated_at']
            ]
        ]);
    } else {
        http_response_code(200);
        echo json_encode([
            "status" => "success",
            "success" => true,
            "has_alert" => false,
            "data" => null
        ]);
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error retrieving price alert"
    ]);
}
