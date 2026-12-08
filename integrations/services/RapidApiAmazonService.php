<?php
/**
 * Smart Cart AI - RapidAPI Real-Time Amazon Data Service
 * 
 * Provides live Amazon product search, price tracking, ratings, and delivery details
 * without requiring the official Amazon Associates (affiliate) program or PA-API v5 keys.
 * 
 * Uses RapidAPI "Real-Time Amazon Data" API:
 * https://rapidapi.com/letscrape-6bRBa33Odf5/api/real-time-amazon-data
 */

require_once __DIR__ . '/../config/credentials.php';

class RapidApiAmazonService {
    private ?string $apiKey;
    private string $host;
    private string $country;

    public function __construct(?string $apiKey = null) {
        $configuredKey = (defined('RAPIDAPI_KEY') && RAPIDAPI_KEY !== null) ? RAPIDAPI_KEY : '';
        $this->apiKey = $apiKey ?: ($configuredKey ?: null);
        $this->host = defined('RAPIDAPI_AMAZON_HOST') ? RAPIDAPI_AMAZON_HOST : 'real-time-amazon-data.p.rapidapi.com';
        $this->country = defined('RAPIDAPI_COUNTRY') ? RAPIDAPI_COUNTRY : 'IN';
    }

    /**
     * Checks if a valid non-placeholder RapidAPI key is configured.
     */
    public function isConfigured(): bool {
        return !empty($this->apiKey)
            && $this->apiKey !== 'YOUR_RAPIDAPI_KEY'
            && trim((string)$this->apiKey) !== '';
    }

    /**
     * Searches items by keyword on Amazon India via RapidAPI.
     */
    public function searchProducts(string $keywords, int $limit = 5): array {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'provider' => 'rapidapi',
                'error_code' => 'RAPIDAPI_KEY_NOT_CONFIGURED',
                'message' => 'RapidAPI key is not configured. Please set RAPIDAPI_KEY environment variable.',
                'raw_status' => 401,
                'items' => []
            ];
        }

        $cleanKeywords = trim($keywords);
        if (empty($cleanKeywords)) {
            return [
                'success' => false,
                'provider' => 'rapidapi',
                'error_code' => 'EMPTY_QUERY',
                'message' => 'Search keywords cannot be empty.',
                'raw_status' => 400,
                'items' => []
            ];
        }

        $params = http_build_query([
            'query' => $cleanKeywords,
            'page' => '1',
            'country' => $this->country
        ]);

        $url = "https://{$this->host}/search?{$params}";

        $headers = [
            "x-rapidapi-key: {$this->apiKey}",
            "x-rapidapi-host: {$this->host}",
            "Accept: application/json"
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'SmartCart-AI/1.0'
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return [
                'success' => false,
                'provider' => 'rapidapi',
                'error_code' => 'RAPIDAPI_CONNECTION_ERROR',
                'message' => 'Network error connecting to RapidAPI: ' . $curlError,
                'raw_status' => 0,
                'items' => []
            ];
        }

        $decoded = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && isset($decoded['data']['products']) && is_array($decoded['data']['products'])) {
            $parsed = $this->parseRapidApiProducts($decoded['data']['products'], $limit);
            if (empty($parsed)) {
                return [
                    'success' => false,
                    'provider' => 'rapidapi',
                    'error_code' => 'NO_VALID_ITEMS_FOUND',
                    'message' => 'RapidAPI responded but no items with valid pricing and ASIN were found.',
                    'raw_status' => $httpCode,
                    'items' => []
                ];
            }

            return [
                'success' => true,
                'provider' => 'rapidapi',
                'error_code' => null,
                'message' => 'Fetched live Amazon data successfully via RapidAPI',
                'raw_status' => $httpCode,
                'total_found' => count($parsed),
                'items' => $parsed
            ];
        }

        $msg = $decoded['message'] ?? ($decoded['error'] ?? 'RapidAPI returned HTTP ' . $httpCode);
        return [
            'success' => false,
            'provider' => 'rapidapi',
            'error_code' => 'RAPIDAPI_HTTP_' . $httpCode,
            'message' => $msg,
            'raw_status' => $httpCode,
            'items' => []
        ];
    }

    /**
     * Normalizes RapidAPI Amazon product items to Smart Cart standard format.
     * Strictly verifies ASIN and price (> 0). Does NOT fabricate MRP, ratings, sellers, offers, or delivery.
     */
    public function parseRapidApiProducts(array $products, int $limit): array {
        $items = [];
        $count = 0;

        foreach ($products as $p) {
            if ($count >= $limit) break;

            $asin = trim($p['asin'] ?? '');
            if (empty($asin)) {
                continue; // Reject items without genuine ASIN identifier
            }

            // Clean prices
            $rawPrice = $p['product_price'] ?? ($p['product_minimum_offer_price'] ?? null);
            $price = $this->cleanNumericPrice($rawPrice);

            // Strictly reject items with zero, negative, or invalid prices
            if ($price <= 0) {
                continue;
            }

            $title = !empty($p['product_title']) ? trim((string)$p['product_title']) : 'Amazon Product';
            $productUrl = !empty($p['product_url']) ? trim((string)$p['product_url']) : ("https://www.amazon.in/dp/" . $asin);
            $photo = !empty($p['product_photo']) ? trim((string)$p['product_photo']) : null;

            // Genuine original price (MRP) resolution - NEVER fabricate with multiplier
            $rawOrigPrice = $p['product_original_price'] ?? null;
            $originalPrice = $this->cleanNumericPrice($rawOrigPrice);
            if ($originalPrice <= $price) {
                $originalPrice = null; // No artificial markup if original price is missing or lower than selling price
            }

            $discountPercent = null;
            if ($originalPrice !== null && $originalPrice > $price) {
                $discountPercent = round((($originalPrice - $price) / $originalPrice) * 100) . '% off';
            }

            // Rating & Reviews - NEVER fabricate defaults
            $rating = null;
            if (isset($p['product_star_rating']) && is_numeric($p['product_star_rating']) && (float)$p['product_star_rating'] > 0) {
                $rating = (string)$p['product_star_rating'];
            }

            $ratingsCount = null;
            if (isset($p['product_num_ratings']) && is_numeric($p['product_num_ratings']) && (int)$p['product_num_ratings'] > 0) {
                $ratingsCount = number_format((int)$p['product_num_ratings']) . ' ratings';
            }

            // Delivery info - use genuine provider value only
            $delivery = null;
            if (!empty($p['delivery']) && is_string($p['delivery'])) {
                $delivery = trim($p['delivery']);
            } elseif (!empty($p['is_prime'])) {
                $delivery = 'Prime Delivery Available';
            }

            // Seller name - use genuine provider value only, omit/null if not supplied
            $seller = null;
            if (!empty($p['seller']) && is_string($p['seller'])) {
                $seller = trim($p['seller']);
            } elseif (!empty($p['seller_name']) && is_string($p['seller_name'])) {
                $seller = trim($p['seller_name']);
            }

            // Offer text - use genuine provider value only, omit/null if not supplied
            $offer = null;
            if (!empty($p['offer']) && is_string($p['offer'])) {
                $offer = trim($p['offer']);
            } elseif (!empty($p['product_offers']) && is_string($p['product_offers'])) {
                $offer = trim($p['product_offers']);
            }

            // Stock status
            $inStock = true;
            if (isset($p['is_in_stock'])) {
                $inStock = (bool)$p['is_in_stock'];
            }

            $items[] = [
                'platform' => 'amazon',
                'source' => 'rapidapi_live',
                'asin' => $asin,
                'product_id' => $asin,
                'title' => $title,
                'brand' => $this->extractBrandFromTitle($title),
                'price' => $price,
                'price_formatted' => '₹' . number_format($price),
                'original_price' => $originalPrice,
                'original_price_formatted' => $originalPrice !== null ? ('₹' . number_format($originalPrice)) : null,
                'discount_percent' => $discountPercent,
                'rating' => $rating,
                'ratings_count' => $ratingsCount,
                'in_stock' => $inStock,
                'stock_status' => $inStock ? 'In Stock' : 'Out of Stock',
                'seller' => $seller,
                'delivery' => $delivery,
                'offer' => $offer,
                'product_url' => $productUrl,
                'affiliate_url' => $productUrl,
                'image_url' => $photo,
                'app_package' => 'com.amazon.mShop.android.shopping',
                'accent_color' => '#FF9900'
            ];

            $count++;
        }

        return $items;
    }

    /**
     * Converts raw string or numeric price like "₹49,999" or "49999" to integer.
     * Returns 0 for invalid, empty, or negative values.
     */
    public function cleanNumericPrice($rawPrice): int {
        if ($rawPrice === null || $rawPrice === '') {
            return 0;
        }
        if (is_numeric($rawPrice)) {
            $num = (float)$rawPrice;
            return ($num > 0) ? (int)round($num) : 0;
        }
        if (is_string($rawPrice)) {
            $clean = preg_replace('/[^\d.]/', '', $rawPrice);
            if ($clean === '' || !is_numeric($clean)) {
                return 0;
            }
            $num = (float)$clean;
            return ($num > 0) ? (int)round($num) : 0;
        }
        return 0;
    }

    /**
     * Extracts probable brand name from the product title.
     */
    private function extractBrandFromTitle(string $title): string {
        $commonBrands = [
            'Samsung', 'Apple', 'OnePlus', 'Xiaomi', 'Redmi', 'Realme',
            'Sony', 'JBL', 'boAt', 'Boat', 'Noise', 'Boult', 'Lenovo',
            'HP', 'Dell', 'Asus', 'Acer', 'LG', 'Philips', 'Whirlpool'
        ];
        foreach ($commonBrands as $b) {
            if (stripos($title, $b) !== false) {
                return $b;
            }
        }
        $parts = explode(' ', trim($title));
        return $parts[0] ?? '';
    }

    /**
     * Tests RapidAPI connection and quota with a lightweight ping.
     */
    public function testConnection(): array {
        if (!$this->isConfigured()) {
            return [
                'configured' => false,
                'connected' => false,
                'message' => 'RapidAPI key not set in environment'
            ];
        }

        $res = $this->searchProducts('phone', 1);
        return [
            'configured' => true,
            'connected' => $res['success'],
            'message' => $res['message'],
            'http_status' => $res['raw_status'] ?? 0
        ];
    }
}
