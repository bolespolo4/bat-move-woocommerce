# Bat Move for WooCommerce

Sends WooCommerce orders to Bat Move (Egyptian same-day courier) and writes tracking and delivery status back to the order.

Requirements: WordPress 6.0+, WooCommerce 8.0+, PHP 7.4+. HPOS compatible. English and Arabic (RTL).

## Install

Build the zip, then upload it in Plugins > Add New > Upload Plugin.

    bin/build.sh        # writes dist/bat-move-woocommerce.zip (git-ignored)

Open WooCommerce > Settings > Bat Move, paste the API key, fill the pickup address (including the governorate), save, then use Test connection and Connect webhook. The key needs the `orders:read`, `orders:write`, `returns:write` and `webhooks:manage` scopes.

## How it works

| Area | Behaviour |
|---|---|
| Push | Order reaches Processing (auto-send on), or the "Send to Bat Move" order or bulk action. Runs in Action Scheduler (`batmove` group), up to 5 attempts with exponential backoff on network errors, 429 and 5xx. Other 4xx and invalid local data (phone, address, non-EGP COD) mark the order failed with an order note. |
| Idempotency | `Idempotency-Key` and `externalReference` are `wc-<site id>-<order id>`; the site id is generated once per install. If an edited order is resent and the API answers `409 IDEMPOTENCY_KEY_REUSED`, the request is repeated once without the header (the reference is idempotent too), and an order note says later edits were not sent. |
| Transport | The API base URL must be https (plain http only for localhost with `WP_DEBUG` on). |
| Payload | `source=woocommerce`, `platformOrderId`, `platformOrderNumber`, `customerNote`, `itemsSummary`. `cashOnDeliveryEgp` is the order total minus refunds at send time (never below 0), only for payment method `cod` in EGP, otherwise 0. |
| Zones | The API resolves the delivery zone from `dropAddress.governorate` (the WooCommerce state code, e.g. `EGC`, or the state name) and `city`. When it answers `ZONE_UNRESOLVED` the order is marked failed with a note asking to fix the city or governorate. |
| Status back | `POST /wp-json/batmove/v1/webhook`, `BM-Signature` verified over the raw body with `hash_equals`, 5 minute timestamp tolerance, deduped by event id, events older than the last applied `updatedAt` ignored. Fallback poll every 10 minutes with `updatedSince`. |
| Delivered | Order becomes Completed (setting, default on). Cancelled in Bat Move only adds a note. Cancelling in WooCommerce cancels in Bat Move while the shipment is still `processing`, with the same bounded retries as sending. |
| Returns | Order screen box on delivered orders: request a return or exchange. Return events add order notes. Refunds stay manual. |
| Uninstall | Removes options, transients and scheduled actions. Order meta (`_batmove_*`) is kept. |

## Develop

    composer install
    vendor/bin/phpunit    # pure logic: phone, payload, signature, stale rule, retry
    vendor/bin/phpcs      # WordPress coding standards + PHP 7.4 compatibility

`includes/class-batmove-logic.php` has no WordPress calls so it can be tested on its own.

Order meta: `_batmove_order_id`, `_batmove_tracking_code`, `_batmove_public_status`, `_batmove_tracking_url`, `_batmove_last_error`, `_batmove_state` (`queued`, `sent`, `failed`).
