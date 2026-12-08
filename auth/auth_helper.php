<?php
// C:\xampp\htdocs\smartcart_backend\auth\auth_helper.php
// SMART CART AI - Authentication & Token Security Helper

/**
 * Generate a 64-character cryptographically secure bearer token (256 bits entropy).
 */
function generateAuthToken(): string {
    return bin2hex(random_bytes(32));
}

/**
 * Store SHA-256 digest of token in MariaDB; plaintext token is never stored.
 */
function storeAuthToken(PDO $conn, int $userId, string $plainToken, ?string $deviceInfo = null, int $lifespanDays = 30): string {
    $tokenHash = hash('sha256', $plainToken);
    $expiresAt = date('Y-m-d H:i:s', strtotime("+$lifespanDays days"));

    $stmt = $conn->prepare("
        INSERT INTO user_auth_tokens (user_id, token_hash, device_info, expires_at)
        VALUES (?, ?, ?, ?)
    ");
    $stmt->execute([$userId, $tokenHash, $deviceInfo, $expiresAt]);

    return $expiresAt;
}

/**
 * Extract and validate Bearer token from HTTP headers.
 * Derives user_id strictly from verified token hash in database.
 * Terminates with HTTP 401 if invalid, expired, or revoked.
 */
function getAuthenticatedUserId(PDO $conn): int {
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
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'Unauthorized: Missing, invalid, or malformed Bearer token'
        ]);
        exit;
    }

    $rawToken = $matches[1];
    $tokenHash = hash('sha256', $rawToken);

    $stmt = $conn->prepare("
        SELECT user_id, expires_at 
        FROM user_auth_tokens 
        WHERE token_hash = ? AND is_revoked = 0 AND expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([$tokenHash]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(401);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'Unauthorized: Token is invalid, revoked, or expired'
        ]);
        exit;
    }

    // Sliding window: update last_used_at
    try {
        $updateStmt = $conn->prepare("
            UPDATE user_auth_tokens 
            SET last_used_at = NOW() 
            WHERE token_hash = ?
        ");
        $updateStmt->execute([$tokenHash]);
    } catch (Exception $e) {
        // Non-blocking for high concurrency
    }

    return (int)$row['user_id'];
}

/**
 * Revoke a specific bearer token (single session logout).
 */
function revokeAuthToken(PDO $conn, string $plainToken): bool {
    $tokenHash = hash('sha256', $plainToken);
    $stmt = $conn->prepare("
        UPDATE user_auth_tokens 
        SET is_revoked = 1, revoked_at = NOW() 
        WHERE token_hash = ?
    ");
    return $stmt->execute([$tokenHash]);
}

/**
 * Revoke all active tokens for a user (password change / global logout).
 */
function revokeAllUserTokens(PDO $conn, int $userId): bool {
    $stmt = $conn->prepare("
        UPDATE user_auth_tokens 
        SET is_revoked = 1, revoked_at = NOW() 
        WHERE user_id = ? AND is_revoked = 0
    ");
    return $stmt->execute([$userId]);
}
