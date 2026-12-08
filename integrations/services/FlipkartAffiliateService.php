<?php
/**
 * Smart Cart AI - Flipkart Affiliate API Service
 * 
 * Interacts with Flipkart Affiliate Product & Search APIs.
 */

require_once __DIR__ . '/../config/credentials.php';

class FlipkartAffiliateService {
    private string $affiliateId;
    private string $affiliateToken;
    private string $searchBaseUrl = 'https://affiliate-api.flipkart.net/affiliate/1.0/search.json';

    public function __construct() {
        $this->affiliateId = defined('FLIPKART_AFFILIATE_ID') && FLIPKART_AFFILIATE_ID !== null ? FLIPKART_AFFILIATE_ID : '';
        $this->affiliateToken = defined('FLIPKART_AFFILIATE_TOKEN') && FLIPKART_AFFILIATE_TOKEN !== null ? FLIPKART_AFFILIATE_TOKEN : '';
    }

    /**
     * Searches products on Flipkart Affiliate API by keyword.
     */
    public function searchProducts(string $query, int $limit = 5): array {
        if (!isFlipkartConfigured()) {
            return [
                'success' => false,
                'provider' => 'flipkart_affiliate',
                'error_code' => 'CREDENTIALS_NOT_CONFIGURED',
                'message' => 'Flipkart Affiliate credentials are set to default placeholders. Please configure FLIPKART_AFFILIATE_ID and FLIPKART_AFFILIATE_TOKEN in the server environment.',
                'raw_status' => 401,
                'items' => []
            ];
        }

        $endpoint = $this->searchBaseUrl . '?query=' . urlencode(trim($query)) . '&resultCount=' . max(1, min(10, $limit));

        $headers = [
            'Fk-Affiliate-Id: ' . $this->affiliateId,
            'Fk-Affiliate-Token: ' . $this->affiliateToken,
            'Accept: application/json',
            'User-Agent: SmartCartAI/1.0 (Language=PHP)'
        ];

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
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
                'provider' => 'flipkart_affiliate',
                'error_code' => 'NETWORK_ERROR',
                'message' => 'cURL request to Flipkart failed: ' . $curlError,
                'raw_status' => 0,
                'items' => []
            ];
        }

        $decoded = json_decode($response, true);

        if ($httpCode >= 200 && $httpCode < 300) {
            $rawListings = $decoded['products'] ?? ($decoded['productInfoList'] ?? []);
            $parsed = $this->parseFlipkartItems($rawListings, $limit);

            if (empty($parsed)) {
                return [
                    'success' => false,
                    'provider' => 'flipkart_affiliate',
                    'error_code' => 'NO_VALID_ITEMS_FOUND',
                    'message' => 'Flipkart responded but no items with valid pricing and product ID were found.',
                    'raw_status' => $httpCode,
                    'items' => []
                ];
            }

            return [
                'success' => true,
                'provider' => 'flipkart_affiliate',
                'error_code' => null,
                'message' => 'Fetched successfully from Flipkart',
                'raw_status' => $httpCode,
                'items' => $parsed,
                'raw_payload' => $decoded
            ];
        }

        // Handle specific Flipkart HTTP codes
        $errorCode = 'HTTP_' . $httpCode;
        $errorMessage = 'Flipkart API returned HTTP ' . $httpCode;
        if ($httpCode === 401 || $httpCode === 403) {
            $errorCode = 'AUTH_FAILED';
            $errorMessage = 'Invalid or expired Flipkart Affiliate credentials (Fk-Affiliate-Id / Fk-Affiliate-Token).';
        } elseif ($httpCode === 429) {
            $errorCode = 'RATE_LIMIT_EXCEEDED';
            $errorMessage = 'Flipkart Affiliate API rate limit exceeded. Please throttle calls.';
        } elseif (isset($decoded['message'])) {
            $errorMessage = $decoded['message'];
        }

        return [
            'success' => false,
            'provider' => 'flipkart_affiliate',
            'error_code' => $errorCode,
            'message' => $errorMessage,
            'raw_status' => $httpCode,
            'items' => [],
            'raw_payload' => $decoded
        ];
    }

    /**
     * Tests connectivity to Flipkart Affiliate API.
     */
    public function testConnection(): array {
        if (!isFlipkartConfigured()) {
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
                'message' => 'Flipkart Affiliate API connected and authenticated successfully'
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
     * Parses raw Flipkart Affiliate items into normalized Smart Cart structure.
     * Strictly verifies product_id and price (> 0). Does NOT fabricate MRP, ratings, sellers, offers, or delivery.
     */
    public function parseFlipkartItems(array $rawItems, int $limit = 5): array {
        $items = [];
        $count = 0;

        foreach ($rawItems as $item) {
            if ($count >= $limit) break;

            $base = $item['productBaseInfoV1'] ?? ($item['productBaseInfo'] ?? $item);

            $productId = trim($base['productId'] ?? '');
            if (empty($productId)) {
                continue; // Reject items without genuine marketplace identifier
            }

            // Price resolution
            $price = 0;
            if (isset($base['flipkartSellingPrice']['amount'])) {
                $price = (int)round((float)$base['flipkartSellingPrice']['amount']);
            } elseif (isset($base['flipkartSpecialPrice']['amount'])) {
                $price = (int)round((float)$base['flipkartSpecialPrice']['amount']);
            }

            // Strictly reject items with zero, negative, or invalid prices
            if ($price <= 0) {
                continue;
            }

            $title = !empty($base['title']) ? trim((string)$base['title']) : 'Flipkart Product';
            $brand = !empty($base['productBrand']) ? trim((string)$base['productBrand']) : '';

            // Clean affiliate product URL
            $productUrl = !empty($base['productUrl']) ? trim((string)$base['productUrl']) : ("https://dl.flipkart.com/dl/search?q=" . urlencode($title));
            if (!empty($this->affiliateId) && isFlipkartConfigured() && stripos($productUrl, 'affid=') === false) {
                $separator = (strpos($productUrl, '?') === false) ? '?' : '&';
                $productUrl .= $separator . 'affid=' . urlencode($this->affiliateId);
            }

            // Image URL selection
            $imageUrl = null;
            if (isset($base['imageUrls']) && is_array($base['imageUrls'])) {
                $imageUrl = $base['imageUrls']['800x800']
                    ?? ($base['imageUrls']['400x400']
                    ?? ($base['imageUrls']['200x200']
                    ?? reset($base['imageUrls'])));
            }

            // Genuine original price (MRP) resolution - NEVER fabricate
            $originalPrice = null;
            if (isset($base['maximumRetailPrice']['amount']) && is_numeric($base['maximumRetailPrice']['amount'])) {
                $rawMrp = (int)round((float)$base['maximumRetailPrice']['amount']);
                if ($rawMrp > $price) {
                    $originalPrice = $rawMrp;
                }
            }

            $discountPercent = null;
            if (isset($base['discountPercentage']) && is_numeric($base['discountPercentage']) && (float)$base['discountPercentage'] > 0) {
                $discountPercent = round((float)$base['discountPercentage']) . '% off';
            } elseif ($originalPrice !== null && $originalPrice > $price) {
                $discountPercent = round((($originalPrice - $price) / $originalPrice) * 100) . '% off';
            }

            // Rating & Reviews - NEVER fabricate defaults
            $rating = null;
            if (isset($base['productRating']) && is_numeric($base['productRating']) && (float)$base['productRating'] > 0) {
                $rating = (string)$base['productRating'];
            } elseif (isset($base['customerRating']) && is_numeric($base['customerRating']) && (float)$base['customerRating'] > 0) {
                $rating = (string)$base['customerRating'];
            }

            $ratingsCount = null;
            if (isset($base['ratingCount']) && is_numeric($base['ratingCount']) && (int)$base['ratingCount'] > 0) {
                $ratingsCount = number_format((int)$base['ratingCount']) . ' ratings';
            } elseif (isset($base['totalRatings']) && is_numeric($base['totalRatings']) && (int)$base['totalRatings'] > 0) {
                $ratingsCount = number_format((int)$base['totalRatings']) . ' ratings';
            }

            // Seller name - use genuine provider value only, omit/null if not supplied
            $seller = null;
            if (!empty($base['sellerName']) && is_string($base['sellerName'])) {
                $seller = trim($base['sellerName']);
            } elseif (!empty($item['sellerName']) && is_string($item['sellerName'])) {
                $seller = trim($item['sellerName']);
            }

            // Delivery info - use genuine provider value only, omit/null if not supplied
            $delivery = null;
            if (!empty($base['shippingInfo']) && is_string($base['shippingInfo'])) {
                $delivery = trim($base['shippingInfo']);
            } elseif (!empty($base['deliveryTime']) && is_string($base['deliveryTime'])) {
                $delivery = trim($base['deliveryTime']);
            }

            // Offer text - use genuine provider value only, omit/null if not supplied
            $offer = null;
            if (!empty($base['offers']) && is_string($base['offers'])) {
                $offer = trim($base['offers']);
            } elseif (isset($base['offers']) && is_array($base['offers']) && !empty($base['offers'][0])) {
                $offer = is_string($base['offers'][0]) ? trim($base['offers'][0]) : ($base['offers'][0]['title'] ?? null);
            }

            $inStock = $base['inStock'] ?? true;

            $items[] = [
                'platform' => 'flipkart',
                'product_id' => $productId,
                'title' => $title,
                'brand' => $brand,
                'price' => $price,
                'price_formatted' => '₹' . number_format($price),
                'original_price' => $originalPrice,
                'original_price_formatted' => $originalPrice !== null ? ('₹' . number_format($originalPrice)) : null,
                'discount_percent' => $discountPercent,
                'rating' => $rating,
                'ratings_count' => $ratingsCount,
                'in_stock' => (bool)$inStock,
                'stock_status' => $inStock ? 'In Stock' : 'Out of Stock',
                'seller' => $seller,
                'delivery' => $delivery,
                'offer' => $offer,
                'product_url' => $productUrl,
                'affiliate_url' => $productUrl,
                'image_url' => $imageUrl,
                'app_package' => 'com.flipkart.android',
                'accent_color' => '#2874F0'
            ];

            $count++;
        }

        return $items;
    }
}
