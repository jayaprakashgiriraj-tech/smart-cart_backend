<?php
/**
 * Smart Cart AI - External Affiliate API Credentials
 * 
 * SECURITY NOTICE:
 * This file configures server-side API keys and affiliate secrets.
 * Direct web access is strictly forbidden by .htaccess.
 * NEVER commit production credentials to public version control.
 * NEVER expose these secrets to the client Android application.
 */

// Amazon India Creators API (PA-API v5)
// Sign up at: https://affiliate-program.amazon.in/assoc_credentials/home
$envAmazonAccessKey = getenv('AMAZON_ACCESS_KEY');
$envAmazonSecretKey = getenv('AMAZON_SECRET_KEY');
$envAmazonAssociateTag = getenv('AMAZON_ASSOCIATE_TAG');
defined('AMAZON_ACCESS_KEY')     || define('AMAZON_ACCESS_KEY',     ($envAmazonAccessKey !== false && trim($envAmazonAccessKey) !== '') ? trim($envAmazonAccessKey) : null);
defined('AMAZON_SECRET_KEY')     || define('AMAZON_SECRET_KEY',     ($envAmazonSecretKey !== false && trim($envAmazonSecretKey) !== '') ? trim($envAmazonSecretKey) : null);
defined('AMAZON_ASSOCIATE_TAG')  || define('AMAZON_ASSOCIATE_TAG',  ($envAmazonAssociateTag !== false && trim($envAmazonAssociateTag) !== '') ? trim($envAmazonAssociateTag) : null);
defined('AMAZON_REGION')         || define('AMAZON_REGION',         getenv('AMAZON_REGION')         ?: 'eu-west-1');
defined('AMAZON_HOST')           || define('AMAZON_HOST',           getenv('AMAZON_HOST')           ?: 'webservices.amazon.in');

// Flipkart Affiliate API
// Sign up / manage at: https://affiliate.flipkart.com/api-tools
$envFlipkartId = getenv('FLIPKART_AFFILIATE_ID');
$envFlipkartToken = getenv('FLIPKART_AFFILIATE_TOKEN');
defined('FLIPKART_AFFILIATE_ID')    || define('FLIPKART_AFFILIATE_ID',    ($envFlipkartId !== false && trim($envFlipkartId) !== '') ? trim($envFlipkartId) : null);
defined('FLIPKART_AFFILIATE_TOKEN') || define('FLIPKART_AFFILIATE_TOKEN', ($envFlipkartToken !== false && trim($envFlipkartToken) !== '') ? trim($envFlipkartToken) : null);

// RapidAPI Real-Time Amazon Data
// Sourced strictly from server-side environment configuration. Fails closed if missing.
$envRapidApiKey = getenv('RAPIDAPI_KEY');
defined('RAPIDAPI_KEY')         || define('RAPIDAPI_KEY',         ($envRapidApiKey !== false && trim($envRapidApiKey) !== '') ? trim($envRapidApiKey) : null);
defined('RAPIDAPI_AMAZON_HOST') || define('RAPIDAPI_AMAZON_HOST', getenv('RAPIDAPI_AMAZON_HOST') ?: 'real-time-amazon-data.p.rapidapi.com');
defined('RAPIDAPI_COUNTRY')     || define('RAPIDAPI_COUNTRY',     getenv('RAPIDAPI_COUNTRY')     ?: 'IN');

// Cache configuration
// Seconds before querying external APIs again for the same product (default: 3600s / 1 hour)
defined('AFFILIATE_CACHE_TTL') || define('AFFILIATE_CACHE_TTL', 3600);

// Internal Marketplace Ingestion Secret
// Used to protect direct HTTP access to observation recording endpoints (e.g., internal cron jobs, background workers).
// MUST be configured exclusively via server environment variable. Fails closed if missing or empty.
$envIngestionSecret = getenv('SMARTCART_INTERNAL_INGESTION_SECRET');
if ($envIngestionSecret === false || trim($envIngestionSecret) === '') {
    $envIngestionSecret = null;
} else {
    $envIngestionSecret = trim($envIngestionSecret);
}
defined('INTERNAL_INGESTION_SECRET') || define('INTERNAL_INGESTION_SECRET', $envIngestionSecret);

/**
 * Returns whether the internal marketplace ingestion secret has been configured in the environment.
 * Treats false, null, empty, or whitespace-only values as unconfigured/missing.
 */
function isInternalIngestionSecretConfigured(): bool {
    $secret = defined('INTERNAL_INGESTION_SECRET') ? INTERNAL_INGESTION_SECRET : null;
    return $secret !== null && trim((string)$secret) !== '';
}

/**
 * Extracts and verifies server-to-server internal ingestion secret.
 *
 * FAIL-CLOSED SECURITY CONTRACT:
 * 1. If SMARTCART_INTERNAL_INGESTION_SECRET is not configured or empty:
 *    Fails closed for BOTH HTTP and CLI execution (returns false).
 * 2. If running under CLI (php_sapi_name() === 'cli') AND secret is configured:
 *    Execution is authorized under the trusted local process model (returns true).
 * 3. If running over HTTP AND secret is configured:
 *    Requires client to supply matching secret strictly via HTTP request headers:
 *    - 'X-Internal-Secret: <secret>'
 *    - 'Authorization: Bearer <secret>'
 *    Query-string secret authentication ($_GET['secret']) is strictly unsupported and rejected.
 *    Validated in constant time using hash_equals().
 *
 * Never prints or exposes the secret in errors or logs.
 */
function verifyInternalSecret(): bool {
    if (!isInternalIngestionSecretConfigured()) {
        return false; // Fail closed: unconfigured secret blocks both HTTP and CLI execution
    }

    if (php_sapi_name() === 'cli') {
        return true; // Trusted local process ONLY when secret is actively configured
    }

    $expectedSecret = (string)INTERNAL_INGESTION_SECRET;
    $provided = null;

    if (!empty($_SERVER['HTTP_X_INTERNAL_SECRET'])) {
        $provided = trim($_SERVER['HTTP_X_INTERNAL_SECRET']);
    } else {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (empty($auth) && function_exists('getallheaders')) {
            $headers = getallheaders();
            foreach ($headers as $k => $v) {
                if (strcasecmp($k, 'X-Internal-Secret') === 0) {
                    $provided = trim($v);
                    break;
                }
                if (strcasecmp($k, 'Authorization') === 0) {
                    $auth = $v;
                }
            }
        }
        if (empty($provided) && !empty($auth) && preg_match('/Bearer\s+(.+)$/i', trim($auth), $m)) {
            $provided = trim($m[1]);
        }
    }

    return !empty($provided) && hash_equals($expectedSecret, $provided);
}

/**
 * Returns whether RapidAPI credentials have been configured with genuine non-placeholder values.
 */
function isRapidApiConfigured(): bool {
    return defined('RAPIDAPI_KEY')
        && RAPIDAPI_KEY !== null
        && RAPIDAPI_KEY !== 'YOUR_RAPIDAPI_KEY'
        && trim((string)RAPIDAPI_KEY) !== '';
}

/**
 * Returns whether Amazon credentials have been configured with genuine non-placeholder values.
 */
function isAmazonConfigured(): bool {
    return defined('AMAZON_ACCESS_KEY') && defined('AMAZON_SECRET_KEY') && defined('AMAZON_ASSOCIATE_TAG')
        && AMAZON_ACCESS_KEY !== null && AMAZON_SECRET_KEY !== null && AMAZON_ASSOCIATE_TAG !== null
        && AMAZON_ACCESS_KEY !== 'YOUR_AMAZON_ACCESS_KEY'
        && AMAZON_SECRET_KEY !== 'YOUR_AMAZON_SECRET_KEY'
        && AMAZON_ASSOCIATE_TAG !== 'YOUR_AMAZON_ASSOCIATE_TAG'
        && trim((string)AMAZON_ACCESS_KEY) !== ''
        && trim((string)AMAZON_SECRET_KEY) !== ''
        && trim((string)AMAZON_ASSOCIATE_TAG) !== '';
}

/**
 * Returns whether Flipkart credentials have been configured with genuine non-placeholder values.
 */
function isFlipkartConfigured(): bool {
    return defined('FLIPKART_AFFILIATE_ID') && defined('FLIPKART_AFFILIATE_TOKEN')
        && FLIPKART_AFFILIATE_ID !== null && FLIPKART_AFFILIATE_TOKEN !== null
        && FLIPKART_AFFILIATE_ID !== 'YOUR_FLIPKART_AFFILIATE_ID'
        && FLIPKART_AFFILIATE_TOKEN !== 'YOUR_FLIPKART_AFFILIATE_TOKEN'
        && trim((string)FLIPKART_AFFILIATE_ID) !== ''
        && trim((string)FLIPKART_AFFILIATE_TOKEN) !== '';
}

// =============================================================================
// Google Gemini API Configuration (Free Tier Only - Server-Side Exclusive)
// =============================================================================
if (is_file(__DIR__ . '/credentials.local.php')) {
    require_once __DIR__ . '/credentials.local.php';
}
defined('GEMINI_API_KEY')    || define('GEMINI_API_KEY', getenv('GEMINI_API_KEY') ?: '');
defined('GEMINI_MODEL')      || define('GEMINI_MODEL', getenv('GEMINI_MODEL') ?: 'gemini-3.5-flash-lite');
defined('GEMINI_DAILY_CAP')  || define('GEMINI_DAILY_CAP', (int)(getenv('GEMINI_DAILY_CAP') ?: 150));
defined('GEMINI_MINUTE_CAP') || define('GEMINI_MINUTE_CAP', (int)(getenv('GEMINI_MINUTE_CAP') ?: 10));
defined('GEMINI_CACHE_TTL')  || define('GEMINI_CACHE_TTL', (int)(getenv('GEMINI_CACHE_TTL') ?: 3600));

/**
 * Parses a boolean configuration value safely. Invalid values fail closed (false).
 */
function parseGeminiEnabledFlag($value): bool {
    if (is_bool($value)) {
        return $value;
    }
    if (is_int($value)) {
        return $value === 1;
    }
    if (is_string($value)) {
        $norm = strtolower(trim($value));
        if (in_array($norm, ['true', '1', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($norm, ['false', '0', 'no', 'off'], true)) {
            return false;
        }
    }
    return false;
}

/**
 * Returns whether Gemini is enabled.
 * Precedence: 1. getenv('GEMINI_ENABLED'), 2. credentials.local.php GEMINI_ENABLED, 3. true.
 */
function isGeminiEnabled(): bool {
    $envVal = getenv('GEMINI_ENABLED');
    if ($envVal !== false && trim((string)$envVal) !== '') {
        return parseGeminiEnabledFlag($envVal);
    }
    if (defined('GEMINI_ENABLED')) {
        return parseGeminiEnabledFlag(GEMINI_ENABLED);
    }
    return true;
}

defined('GEMINI_ENABLED') || define('GEMINI_ENABLED', isGeminiEnabled());

/**
 * Returns whether Gemini API key is configured server-side with a non-placeholder value.
 */
function isGeminiConfigured(): bool {
    return defined('GEMINI_API_KEY')
        && GEMINI_API_KEY !== null
        && GEMINI_API_KEY !== 'YOUR_GEMINI_API_KEY'
        && trim((string)GEMINI_API_KEY) !== '';
}
