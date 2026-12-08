<?php
// C:\xampp\htdocs\smartcart_backend\auth\logout.php
// SMART CART AI - Server-Side Token Revocation

header("Content-Type: application/json; charset=UTF-8");
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth_helper.php';

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Only POST requests are allowed"
    ]);
    exit;
}

$authHeader = '';
if (function_exists('getallheaders')) {
    $headers = getallheaders();
    $authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? '';
}
if (empty($authHeader) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
} elseif (empty($authHeader) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $authHeader = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}

if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($authHeader), $matches)) {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "success" => false,
        "message" => "Missing or malformed Bearer token"
    ]);
    exit;
}

$rawToken = $matches[1];
$revoked = revokeAuthToken($conn, $rawToken);

http_response_code(200);
echo json_encode([
    "status" => "success",
    "success" => true,
    "message" => "Logged out successfully"
]);
