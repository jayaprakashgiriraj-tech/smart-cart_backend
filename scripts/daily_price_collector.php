<?php
/**
 * Smart Cart AI - Daily Automated Price Collection PHP CLI Runner
 * ===============================================================
 * 
 * Purpose:
 *   Native PHP command-line runner that executes the daily price collection
 *   directly in the local XAMPP PHP environment without needing external HTTP
 *   or Python if preferred.
 * 
 * Usage:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\smartcart_backend\scripts\daily_price_collector.php
 *   C:\xampp\php\php.exe C:\xampp\htdocs\smartcart_backend\scripts\daily_price_collector.php --product_id=jbl_510bt
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "This script can only be executed from the command line (CLI).\n";
    exit(1);
}

require_once __DIR__ . '/../integrations/daily_price_sync.php';
