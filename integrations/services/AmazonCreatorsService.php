<?php
/**
 * Smart Cart AI - Amazon India Creators API (PA-API v5) Service
 * 
 * Implements native AWS Signature Version 4 (SigV4) HMAC-SHA256 signing
 * to interact with Amazon Product Advertising API v5 (India Marketplace).
 */

require_once __DIR__ . '/../config/credentials.php';

class AmazonCreatorsService {
    private string $accessKey;
    private string $secretKey;
    private string $associateTag;
    private string $region;
    private string $host;
    private string $service = 'ProductAdvertisingAPI';

    public function __construct() {
        $this->accessKey = defined('AMAZON_ACCESS_KEY') && AMAZON_ACCESS_KEY !== null ? AMAZON_ACCESS_KEY : '';
        $this->secretKey = defined('AMAZON_SECRET_KEY') && AMAZON_SECRET_KEY !== null ? AMAZON_SECRET_KEY : '';
        $this->associateTag = defined('AMAZON_ASSOCIATE_TAG') && AMAZON_ASSOCIATE_TAG !== null ? AMAZON_ASSOCIATE_TAG : '';
        $this->region = defined('AMAZON_REGION') ? AMAZON_REGION : 'eu-west-1';
        $this->host = defined('AMAZON_HOST') ? AMAZON_HOST : 'webservices.amazon.in';
    }

    /**
     * Searches items by keyword on Amazon India.
     */
    public function searchProducts(string $keywords, int $limit = 5): array {
        if (!isAmazonConfigured()) {
            return [
                'success' => false,
                'provider' => 'amazon_paapi',
                'error_code' => 'CREDENTIALS_NOT_CONFIGURED',
                'message' => 'Amazon API credentials are set to default placeholders. Please configure AMAZON_ACCESS_KEY and AMAZON_SECRET_KEY in the server environment.',
                'raw_status' => 401,
                'items' => []
            ];
        }

        $cleanKeywords = trim($keywords);
        if (empty($cleanKeywords)) {
            return [
                'success' => false,
                'provider' => 'amazon_paapi',
                'error_code' => 'EMPTY_QUERY',
                'message' => 'Keywords cannot be empty.',
                'raw_status' => 400,
                'items' => []
            ];
        }

        $payload = [
            'Keywords' => $cleanKeywords,
            'PartnerTag' => $this->associateTag,
            'PartnerType' => 'Associates',
            'Marketplace' => 'www.amazon.in',
            'ItemCount' => max(1, min(10, $limit)),
            'Resources' => [
                'ItemInfo.Title',
                'ItemInfo.ByLineInfo',
                'ItemInfo.Features',
                'Images.Primary.Large',
                'Offers.Listings.Price',
                'Offers.Listings.SavingBasis',
                'Offers.Listings.Availability.Message',
                'Offers.Listings.MerchantInfo',
                'CustomerReviews.Count',
                'CustomerReviews.StarRating'
            ]
        ];

        return $this->executeRequest('com.amazon.paapi5.v1.ProductAdvertisingAPIv1.SearchItems', '/paapi5/searchitems', $payload, $limit);
    }

    /**
     * Retrieves specific items by their ASINs.
     */
    public function getItems(array $asins): array {
        if (!isAmazonConfigured()) {
            return [
                'success' => false,
                'provider' => 'amazon_paapi',
                'error_code' => 'CREDENTIALS_NOT_CONFIGURED',
                'message' => 'Amazon API credentials are set to default placeholders. Please configure AMAZON_ACCESS_KEY and AMAZON_SECRET_KEY in the server environment.',
                'raw_status' => 401,
                'items' => []
            ];
        }

        $payload = [
            'ItemIds' => array_values($asins),
            'ItemIdType' => 'ASIN',
            'PartnerTag' => $this->associateTag,
            'PartnerType' => 'Associates',
            'Marketplace' => 'www.amazon.in',
            'Resources' => [
                'ItemInfo.Title',
                'ItemInfo.ByLineInfo',
                'Images.Primary.Large',
                'Offers.Listings.Price',
                'Offers.Listings.SavingBasis',
                'Offers.Listings.Availability.Message',
                'Offers.Listings.MerchantInfo',
                'CustomerReviews.Count',
                'CustomerReviews.StarRating'
            ]
        ];

        return $this->executeRequest('com.amazon.paapi5.v1.ProductAdvertisingAPIv1.GetItems', '/paapi5/getitems', $payload);
    }

    /**
     * Tests connectivity to Amazon PA-API.
     */
    public function testConnection(): array {
        if (!isAmazonConfigured()) {
            return [
                'configured' => false,
                'connected' => false,
                'message' => 'Credentials not configured (using placeholders)'
            ];
        }

        $res = $this->searchProducts('phone', 1);
        if ($res['success']) {
            return [
                'configured' => true,
                'connected' => true,
                'message' => 'Amazon PA-API v5 connected and authenticated successfully'
            ];
        } else {
            return [
                'configured' => true,
                'connected' => false,
                'error_code' => $res['error_code'] ?? 'UNKNOWN',
                'message' => $res['message'] ?? 'Connection test failed',
                'http_status' => $res['raw_status'] ?? 0
            ];
        }
    }

    /**
     * Signs and dispatches an AWS SigV4 signed request via cURL.
     */
    private function executeRequest(string $target, string $path, array $payloadArray, int $limit = 5): array {
        $payload = json_encode($payloadArray, JSON_UNESCAPED_SLASHES);
        $timestamp = gmdate('Ymd\THis\Z');
        $date = substr($timestamp, 0, 8);

        $headers = [
            'content-encoding' => 'amz-1.0',
            'content-type' => 'application/json; charset=utf-8',
            'host' => $this->host,
            'x-amz-date' => $timestamp,
            'x-amz-target' => $target
        ];

        // 1. Build Canonical Request
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= strtolower($k) . ':' . trim($v) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $hashedPayload = hash('sha256', $payload);

        $canonicalRequest = "POST\n"
            . $path . "\n"
            . "\n" // canonical query string empty for POST
            . $canonicalHeaders . "\n"
            . $signedHeaders . "\n"
            . $hashedPayload;

        // 2. Build String to Sign
        $credentialScope = "$date/{$this->region}/{$this->service}/aws4_request";
        $stringToSign = "AWS4-HMAC-SHA256\n"
            . $timestamp . "\n"
            . $credentialScope . "\n"
            . hash('sha256', $canonicalRequest);

        // 3. Calculate Signature Key (kSigning)
        $kSecret  = 'AWS4' . $this->secretKey;
        $kDate    = hash_hmac('sha256', $date, $kSecret, true);
        $kRegion  = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', $this->service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        // 4. Build Authorization Header
        $authorizationHeader = "AWS4-HMAC-SHA256 Credential={$this->accessKey}/$credentialScope, SignedHeaders=$signedHeaders, Signature=$signature";

        $curlHeaders = [
            'Content-Encoding: amz-1.0',
            'Content-Type: application/json; charset=utf-8',
            'Host: ' . $this->host,
            'x-amz-date: ' . $timestamp,
            'x-amz-target: ' . $target,
            'Authorization: ' . $authorizationHeader,
            'User-Agent: SmartCartAI/1.0 (Language=PHP)'
        ];

        $ch = curl_init('https://' . $this->host . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $curlHeaders);
        curl_setopt($ch, CURLOPT_TIMEOUT, 8);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return [
                'success' => false,
                'provider' => 'amazon_paapi',
                'error_code' => 'NETWORK_ERROR',
                'message' => 'cURL request to Amazon failed: ' . $curlError,
                'raw_status' => 0,
                'items' => []
            ];
        }

        $decoded = json_decode($response, true);

        if ($httpCode >= 200 && $httpCode < 300) {
            $rawItems = $decoded['SearchResult']['Items'] ?? ($decoded['ItemsResult']['Items'] ?? []);
            $parsedItems = $this->parseAmazonItems($rawItems, $limit);

            if (empty($parsedItems)) {
                return [
                    'success' => false,
                    'provider' => 'amazon_paapi',
                    'error_code' => 'NO_VALID_ITEMS_FOUND',
                    'message' => 'Amazon PA-API responded but no items with valid pricing and ASIN were found.',
                    'raw_status' => $httpCode,
                    'items' => []
                ];
            }

            return [
                'success' => true,
                'provider' => 'amazon_paapi',
                'error_code' => null,
                'message' => 'Fetched successfully from Amazon',
                'raw_status' => $httpCode,
                'items' => $parsedItems,
                'raw_payload' => $decoded
            ];
        }

        // Process Amazon Errors
        $amazonError = $decoded['Errors'][0] ?? null;
        $errorCode = $amazonError['Code'] ?? ('HTTP_' . $httpCode);
        $errorMessage = $amazonError['Message'] ?? ($decoded['message'] ?? 'Amazon API request returned HTTP ' . $httpCode);

        return [
            'success' => false,
            'provider' => 'amazon_paapi',
            'error_code' => $errorCode,
            'message' => $errorMessage,
            'raw_status' => $httpCode,
            'items' => [],
            'raw_payload' => $decoded
        ];
    }

    /**
     * Parses raw Amazon PA-API items into normalized Smart Cart structure.
     * Strictly verifies ASIN and price (> 0). Does NOT fabricate MRP, ratings, review counts, sellers, offers, or delivery.
     */
    public function parseAmazonItems(array $rawItems, int $limit = 5): array {
        $items = [];
        $count = 0;

        foreach ($rawItems as $item) {
            if ($count >= $limit) break;

            $asin = trim($item['ASIN'] ?? '');
            if (empty($asin)) {
                continue; // Reject items without genuine ASIN identifier
            }

            $title = !empty($item['ItemInfo']['Title']['DisplayValue']) ? trim((string)$item['ItemInfo']['Title']['DisplayValue']) : 'Amazon Product';
            $brand = !empty($item['ItemInfo']['ByLineInfo']['Brand']['DisplayValue']) ? trim((string)$item['ItemInfo']['ByLineInfo']['Brand']['DisplayValue']) : '';
            $productUrl = !empty($item['DetailPageURL']) ? trim((string)$item['DetailPageURL']) : ("https://www.amazon.in/dp/" . $asin . "?tag=" . $this->associateTag);
            $imageUrl = !empty($item['Images']['Primary']['Large']['URL']) ? trim((string)$item['Images']['Primary']['Large']['URL']) : null;

            // Price extraction
            $listing = $item['Offers']['Listings'][0] ?? null;
            $price = 0;

            if ($listing && isset($listing['Price']['Amount'])) {
                $price = (int)round((float)$listing['Price']['Amount']);
            }

            // Strictly reject items with zero, negative, or invalid prices
            if ($price <= 0) {
                continue;
            }

            // Genuine original price (SavingBasis) resolution - NEVER fabricate
            $originalPrice = null;
            if ($listing && isset($listing['SavingBasis']['Amount']) && is_numeric($listing['SavingBasis']['Amount'])) {
                $rawSavingBasis = (int)round((float)$listing['SavingBasis']['Amount']);
                if ($rawSavingBasis > $price) {
                    $originalPrice = $rawSavingBasis;
                }
            }

            $discountPercent = null;
            if ($originalPrice !== null && $originalPrice > $price) {
                $discountPercent = round((($originalPrice - $price) / $originalPrice) * 100) . '% off';
            }

            // Rating & Reviews - NEVER fabricate defaults
            $rating = null;
            if (isset($item['CustomerReviews']['StarRating']['Value']) && is_numeric($item['CustomerReviews']['StarRating']['Value']) && (float)$item['CustomerReviews']['StarRating']['Value'] > 0) {
                $rating = (string)$item['CustomerReviews']['StarRating']['Value'];
            }

            $ratingsCount = null;
            if (isset($item['CustomerReviews']['Count']) && is_numeric($item['CustomerReviews']['Count']) && (int)$item['CustomerReviews']['Count'] > 0) {
                $ratingsCount = number_format((int)$item['CustomerReviews']['Count']) . ' ratings';
            }

            // Stock status
            $inStock = true;
            $availMessage = !empty($listing['Availability']['Message']) ? trim((string)$listing['Availability']['Message']) : 'In Stock';
            if (stripos($availMessage, 'currently unavailable') !== false || stripos($availMessage, 'out of stock') !== false) {
                $inStock = false;
            }

            // Seller name - use genuine provider value only, omit/null if not supplied
            $seller = null;
            if (!empty($listing['MerchantInfo']['Name']) && is_string($listing['MerchantInfo']['Name'])) {
                $seller = trim($listing['MerchantInfo']['Name']);
            }

            // Delivery info - use genuine provider value only, omit/null if not supplied
            $delivery = null;
            if (!empty($listing['DeliveryInfo']['IsPrimeEligible'])) {
                $delivery = 'Prime Delivery Available';
            } elseif (!empty($availMessage) && stripos($availMessage, 'delivery') !== false) {
                $delivery = $availMessage;
            }

            // Offer text - use genuine provider value only, omit/null if not supplied
            $offer = null;
            if (!empty($listing['Promotions'][0]['Summary']) && is_string($listing['Promotions'][0]['Summary'])) {
                $offer = trim($listing['Promotions'][0]['Summary']);
            }

            $items[] = [
                'platform' => 'amazon',
                'asin' => $asin,
                'product_id' => $asin,
                'title' => $title,
                'brand' => $brand,
                'price' => $price,
                'price_formatted' => '₹' . number_format($price),
                'original_price' => $originalPrice,
                'original_price_formatted' => $originalPrice !== null ? ('₹' . number_format($originalPrice)) : null,
                'discount_percent' => $discountPercent,
                'rating' => $rating,
                'ratings_count' => $ratingsCount,
                'in_stock' => $inStock,
                'stock_status' => $inStock ? 'In Stock' : 'Out of Stock',
                'availability_message' => $availMessage,
                'seller' => $seller,
                'delivery' => $delivery,
                'offer' => $offer,
                'product_url' => $productUrl,
                'affiliate_url' => $productUrl,
                'image_url' => $imageUrl,
                'app_package' => 'com.amazon.mShop.android.shopping',
                'accent_color' => '#FF9900'
            ];

            $count++;
        }

        return $items;
    }
}
