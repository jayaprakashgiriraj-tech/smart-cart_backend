<?php
// C:\xampp\htdocs\smartcart_backend\price_tracking\remove_alert.php
// SMART CART AI - Deactivate Target Price Alert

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

$userId = getAuthenticatedUserId($conn);

$raw = file_get_contents("php://input");
$data = json_decode($raw, true);
if (!is_array($data)) $data = $_POST;

$productId = trim((string)($data["product_id"] ?? ""));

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
        UPDATE price_tracking 
        SET is_active = 0, updated_at = NOW() 
        WHERE user_id = :uid AND product_id = :pid
    ");
    $stmt->execute([':uid' => $userId, ':pid' => $productId]);

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "success" => true,
        "message" => "Target price alert deactivated successfully"
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Database error deactivating price alert"
    ]);
}
