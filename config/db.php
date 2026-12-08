
<?php

// Standardize application timezone to Asia/Kolkata (IST, UTC+5:30)
date_default_timezone_set('Asia/Kolkata');

$host = "localhost";
$dbname = "smart_cart";
$username = "root";
$password = "";

try {
    $conn = new PDO(
        "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
        $username,
        $password
    );

    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $conn->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $conn->exec("SET time_zone = '+05:30'");

} catch (PDOException $e) {
    http_response_code(500);
    error_log($e->getMessage());

    header("Content-Type: application/json");
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}
?>