<?php
// C:\xampp\htdocs\smartcart_backend\price_tracking\list_alerts.php
// SMART CART AI - List All Active Target Price Alerts for Authenticated User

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

try {
    $stmt = $conn->prepare("
        SELECT pt.product_id, pt.target_price, pt.is_active, pt.created_at, pt.updated_at,
               p.name AS product_name, p.numeric_price AS current_catalog_price, p.price_text, p.image_url
        FROM price_tracking pt
        JOIN products p ON pt.product_id = p.id
        WHERE pt.user_id = :uid AND pt.is_active = 1
        ORDER BY pt.created_at DESC
    ");
    $stmt->execute([':uid' => $userId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $alerts = [];
    foreach ($rows as $r) {
        $tp = (int)$r['target_price'];
        $alerts[] = [
            "product_id" => $r['product_id'],
            "product_name" => $r['product_name'],
            "current_catalog_price" => (int)$r['current_catalog_price'],
            "current_catalog_price_text" => $r['price_text'],
            "target_price" => $tp,
            "target_price_formatted" => "₹" . number_format($tp),
            "image_url" => $r['image_url'],
            "is_active" => (int)$r['is_active'],
            "created_at" => $r['created_at'],
            "updated_at" => $r['updated_at']
        ];
    }

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "success" => true,
        "count" => count($alerts),
        "alerts" => $alerts
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error listing price alerts"
    ]);
}
