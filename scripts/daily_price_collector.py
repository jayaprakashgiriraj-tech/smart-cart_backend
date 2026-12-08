#!/usr/bin/env python3
"""
Smart Cart AI - Daily Automated Price Collection Worker
=======================================================

Purpose:
  Scheduled background worker that collects genuine marketplace prices once
  daily for products tracked by users. Communicates with the PHP backend over
  an authenticated server-to-server HTTP API.

Design Principles:
  1. Standard Library Only: Requires no external pip packages (urllib, json, logging, argparse).
  2. Authenticated: Sends X-Internal-Secret or Bearer token header.
  3. Resilient: Built-in retry with exponential backoff for transient network issues.
  4. Non-Destructive: Never fabricates or estimates prices.
  5. Audit Logged: Logs every run to console and persistent log file.
"""

import sys
import os
import json
import time
import uuid
import logging
import argparse
from datetime import datetime
from urllib import request, error, parse

DEFAULT_BACKEND_URL = os.environ.get(
    "SMARTCART_BACKEND_URL",
    "http://localhost/smartcart_backend/integrations/daily_price_sync.php"
)
ENV_SECRET_KEY = "SMARTCART_INTERNAL_INGESTION_SECRET"
DEFAULT_LOG_FILE = os.path.join(
    os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
    "logs",
    "daily_collector.log"
)
DEFAULT_MAX_RETRIES = 3
DEFAULT_TIMEOUT_SEC = 30
DEFAULT_RETRY_DELAY_SEC = 2.0


def setup_logger(log_file_path: str, verbose: bool = False) -> logging.Logger:
    """Configures structured file and console logging."""
    logger = logging.getLogger("SmartCartDailyCollector")
    logger.setLevel(logging.DEBUG if verbose else logging.INFO)

    # Ensure log directory exists
    log_dir = os.path.dirname(log_file_path)
    if log_dir and not os.path.exists(log_dir):
        try:
            os.makedirs(log_dir, exist_ok=True)
        except OSError:
            pass

    formatter = logging.Formatter(
        "[%(asctime)s] [%(levelname)s] %(message)s",
        datefmt="%Y-%m-%d %H:%M:%S"
    )

    # Console Handler
    ch = logging.StreamHandler(sys.stdout)
    ch.setLevel(logging.DEBUG if verbose else logging.INFO)
    ch.setFormatter(formatter)
    logger.addHandler(ch)

    # File Handler
    try:
        fh = logging.FileHandler(log_file_path, encoding="utf-8")
        fh.setLevel(logging.DEBUG)
        fh.setFormatter(formatter)
        logger.addHandler(fh)
    except IOError as e:
        logger.warning(f"Could not open log file '{log_file_path}': {e}")

    return logger


class DailyPriceCollector:
    def __init__(
        self,
        backend_url: str,
        secret: str,
        max_retries: int = DEFAULT_MAX_RETRIES,
        retry_delay: float = DEFAULT_RETRY_DELAY_SEC,
        timeout: int = DEFAULT_TIMEOUT_SEC,
        logger: logging.Logger = None
    ):
        self.backend_url = backend_url.rstrip("/")
        self.secret = secret
        self.max_retries = max(1, max_retries)
        self.retry_delay = max(0.5, retry_delay)
        self.timeout = max(5, timeout)
        self.logger = logger or logging.getLogger("SmartCartDailyCollector")

    def _make_request(self, payload: dict, attempt: int = 1) -> dict:
        """Executes an authenticated JSON POST request to the PHP backend."""
        data_bytes = json.dumps(payload).encode("utf-8")
        headers = {
            "Content-Type": "application/json; charset=UTF-8",
            "User-Agent": "SmartCartAI-DailyCollector/1.0",
        }

        if self.secret:
            headers["X-Internal-Secret"] = self.secret
            headers["Authorization"] = f"Bearer {self.secret}"

        req = request.Request(
            url=self.backend_url,
            data=data_bytes,
            headers=headers,
            method="POST"
        )

        try:
            with request.urlopen(req, timeout=self.timeout) as resp:
                resp_body = resp.read().decode("utf-8")
                return json.loads(resp_body)
        except error.HTTPError as e:
            error_body = ""
            try:
                error_body = e.read().decode("utf-8")
                parsed = json.loads(error_body)
                return parsed
            except Exception:
                pass
            return {
                "status": "error",
                "success": False,
                "http_code": e.code,
                "error_code": f"HTTP_{e.code}",
                "message": f"HTTP {e.code}: {e.reason}. Raw: {error_body[:200]}"
            }
        except error.URLError as e:
            return {
                "status": "error",
                "success": False,
                "http_code": 0,
                "error_code": "NETWORK_UNREACHABLE",
                "message": f"Connection failed: {e.reason}"
            }
        except Exception as e:
            return {
                "status": "error",
                "success": False,
                "http_code": 0,
                "error_code": "UNEXPECTED_CLIENT_ERROR",
                "message": str(e)
            }

    def check_health(self) -> dict:
        """Pings the backend health endpoint to ensure availability and auth status."""
        self.logger.debug(f"Pinging backend health at {self.backend_url}...")
        payload = {"action": "health"}
        res = self._make_request(payload)
        return res

    def get_tracked_products(self) -> list:
        """Retrieves list of active tracked products from backend."""
        self.logger.info("Fetching active tracked products from backend...")
        payload = {"action": "tracked_products"}
        res = self._make_request(payload)

        if not res.get("success"):
            self.logger.error(
                f"Failed to fetch tracked products: [{res.get('error_code')}] {res.get('message')}"
            )
            return []

        products = res.get("products", [])
        self.logger.info(f"Retrieved {len(products)} active tracked product(s).")
        return products

    def collect_for_product(self, product_id: str, product_name: str, batch_id: str) -> dict:
        """Collects genuine prices for a single product with retry support."""
        for attempt in range(1, self.max_retries + 1):
            self.logger.info(
                f"Collecting prices for '{product_name}' (ID: {product_id}) [Attempt {attempt}/{self.max_retries}]..."
            )
            payload = {
                "action": "collect",
                "product_id": product_id,
                "batch_id": batch_id,
                "attempt": attempt
            }

            res = self._make_request(payload, attempt=attempt)
            success = res.get("success", False)
            data = res.get("data", {})
            status = data.get("status") or res.get("status")

            if success and status in ("success", "partial_success"):
                updated = data.get("platforms_updated", [])
                self.logger.info(
                    f"-> Success for '{product_id}': updated platforms {updated} in {data.get('execution_time_ms', 0)}ms"
                )
                return data

            # Inspect error
            error_code = data.get("error_code") or res.get("error_code") or "COLLECT_FAILED"
            msg = data.get("message") or res.get("message") or "Unknown error"

            # Check if error is unrecoverable (credentials missing or product not found)
            unrecoverable = (
                "CREDENTIALS_UNCONFIGURED" in error_code or
                "PRODUCT_NOT_FOUND" in error_code or
                "UNAUTHORIZED" in error_code
            )

            if unrecoverable:
                self.logger.warning(
                    f"-> Permanent unrecoverable status for '{product_id}': [{error_code}] {msg}. Skipping retries."
                )
                return data or res

            self.logger.warning(
                f"-> Attempt {attempt} failed for '{product_id}': [{error_code}] {msg}."
            )

            if attempt < self.max_retries:
                sleep_time = self.retry_delay * (2 ** (attempt - 1))
                self.logger.info(f"Waiting {sleep_time:.1f}s before retry...")
                time.sleep(sleep_time)

        self.logger.error(f"-> All {self.max_retries} retries exhausted for product '{product_id}'.")
        return {
            "product_id": product_id,
            "status": "retry_exhausted",
            "message": f"Exhausted {self.max_retries} attempts."
        }

    def run_daily_collection(self, target_product_id: str = None) -> dict:
        """Main execution loop for daily price collection."""
        start_time = time.time()
        batch_id = f"worker_{datetime.now().strftime('%Y%m%d_%H%M%S')}_{uuid.uuid4().hex[:6]}"
        self.logger.info(f"=== Starting Daily Price Collection Batch: {batch_id} ===")

        # 1. Health & Auth check
        health = self.check_health()
        if not health.get("success"):
            self.logger.error(
                f"Backend preflight check failed: [{health.get('error_code')}] {health.get('message')}"
            )
            self.logger.error("Please verify that Apache/XAMPP is running and SMARTCART_INTERNAL_INGESTION_SECRET matches.")
            return {"batch_id": batch_id, "success": False, "error": health.get("message")}

        self.logger.info(
            f"Backend healthy. Providers: Amazon PA-API={health.get('providers_configured', {}).get('amazon_creators_paapi')}, "
            f"RapidAPI={health.get('providers_configured', {}).get('rapidapi_amazon')}, "
            f"Flipkart={health.get('providers_configured', {}).get('flipkart_affiliate')}"
        )

        # 2. Determine products to track
        if target_product_id:
            products = [{"product_id": target_product_id, "product_name": target_product_id}]
        else:
            products = self.get_tracked_products()

        if not products:
            self.logger.info("No active tracked products to process today. Exiting.")
            return {
                "batch_id": batch_id,
                "success": True,
                "total_products": 0,
                "message": "No active products tracked."
            }

        # 3. Process each tracked product
        results = []
        success_count = 0
        failure_count = 0

        for item in products:
            pid = item.get("product_id")
            pname = item.get("product_name", pid)
            res = self.collect_for_product(pid, pname, batch_id)
            results.append(res)

            status = res.get("status")
            if status in ("success", "partial_success"):
                success_count += 1
            else:
                failure_count += 1

        elapsed = round(time.time() - start_time, 2)
        self.logger.info("=== Daily Price Collection Batch Completed ===")
        self.logger.info(
            f"Batch ID: {batch_id} | Elapsed: {elapsed}s | Total: {len(products)} | "
            f"Success/Partial: {success_count} | Failed/Exhausted: {failure_count}"
        )

        return {
            "batch_id": batch_id,
            "success": True,
            "elapsed_seconds": elapsed,
            "total_products": len(products),
            "success_count": success_count,
            "failure_count": failure_count,
            "results": results
        }


def main():
    parser = argparse.ArgumentParser(
        description="Smart Cart AI - Daily Automated Marketplace Price Collector"
    )
    parser.add_argument(
        "--backend-url",
        default=DEFAULT_BACKEND_URL,
        help=f"PHP backend sync endpoint URL (default: {DEFAULT_BACKEND_URL})"
    )
    parser.add_argument(
        "--product-id",
        default=None,
        help="Optional single product ID to sync (defaults to all active tracked products)"
    )
    parser.add_argument(
        "--max-retries",
        type=int,
        default=DEFAULT_MAX_RETRIES,
        help=f"Maximum retry attempts for transient failures (default: {DEFAULT_MAX_RETRIES})"
    )
    parser.add_argument(
        "--retry-delay",
        type=float,
        default=DEFAULT_RETRY_DELAY_SEC,
        help=f"Base retry delay in seconds (default: {DEFAULT_RETRY_DELAY_SEC})"
    )
    parser.add_argument(
        "--timeout",
        type=int,
        default=DEFAULT_TIMEOUT_SEC,
        help=f"HTTP request timeout in seconds (default: {DEFAULT_TIMEOUT_SEC})"
    )
    parser.add_argument(
        "--log-file",
        default=DEFAULT_LOG_FILE,
        help=f"Path to write log output (default: {DEFAULT_LOG_FILE})"
    )
    parser.add_argument(
        "--verbose",
        "-v",
        action="store_true",
        help="Enable detailed debug logging"
    )

    args = parser.parse_args()

    logger = setup_logger(args.log_file, args.verbose)
    logger.info("Initializing Smart Cart Daily Price Collection Worker...")

    # Read server-to-server secret strictly from environment variable (never from process arguments)
    internal_secret = os.environ.get(ENV_SECRET_KEY, "").strip()
    if not internal_secret:
        logger.error(
            f"Configuration Error: Environment variable '{ENV_SECRET_KEY}' is not set or empty. "
            "Server-to-server ingestion secret is required to authenticate daily price collection. "
            "Worker exiting safely without initiating network requests."
        )
        sys.exit(1)

    collector = DailyPriceCollector(
        backend_url=args.backend_url,
        secret=internal_secret,
        max_retries=args.max_retries,
        retry_delay=args.retry_delay,
        timeout=args.timeout,
        logger=logger
    )

    summary = collector.run_daily_collection(target_product_id=args.product_id)

    if not summary.get("success"):
        logger.error(f"Worker finished with error: {summary.get('error')}")
        sys.exit(1)

    sys.exit(0)


if __name__ == "__main__":
    main()
