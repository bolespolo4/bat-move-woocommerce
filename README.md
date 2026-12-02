# Bat Move for WooCommerce

Sends WooCommerce orders to Bat Move (Egyptian same-day courier) and writes tracking and delivery status back to the order.

Requirements: WordPress 6.0+, WooCommerce 8.0+, PHP 7.4+. HPOS compatible. English and Arabic (RTL).

## Install

Build the zip, then upload it in Plugins > Add New > Upload Plugin.

    bin/build.sh        # writes dist/bat-move-woocommerce.zip (git-ignored)

Open WooCommerce > Settings > Bat Move, paste the API key, save, then use Test connection and Connect webhook. The key needs the `orders:read`, `orders:write`, `returns:write` and `webhooks:manage` scopes. Test connection also calls the rates endpoint, so a key without `orders:read` is reported there.

The pickup address fields were removed in 1.1.0: the backend takes the pickup address from the supplier's saved address in Bat Move. Old values stay in the options table, unused, until the plugin is uninstalled.

## How it works

| Area | Behaviour |
|---|---|
| Push | Order reaches Processing (auto-send on), or the "Send to Bat Move" order or bulk action. Posts to `POST /integrations/intake` from Action Scheduler (`batmove` group), up to 5 attempts with exponential backoff on network errors, 429 and 5xx. Invalid local data (phone, address, non-EGP COD) marks the order failed with an order note. |
| Intake outcome | The endpoint always answers 200, so `outcome` decides. `imported` and `duplicate` store the Bat Move order id, tracking code and tracking URL. `review` and `skipped` add an order note with the reason (for example "needs review in your Bat Move dashboard (zone not matched)") and are not resent automatically; use "Send to Bat Move" after fixing it. `409 INTEGRATION_DISCONNECTED` shows an admin notice and stops pushing until Test connection succeeds or a new key is saved. |
| Idempotency | An order that already has `_batmove_order_id` is never resent. `externalReference` stays `wc-<site id>-<order id>` (the site id is generated once per install) and is what the webhook handler matches on. |
| Transport | The API base URL must be https (plain http only for localhost with `WP_DEBUG` on). |
| Payload | `platform=woocommerce`, `storeUrl`, `platformOrderId`, `platformOrderNumber`, `externalReference`, `paymentType` (`cod` for the `cod` gateway, otherwise `prepaid`), `shippingMethodId`, `pickupInStore` (local pickup methods), `total`, `currency`, `codAmountEgp` (total minus refunds, never below 0, COD in EGP only), `recipient`, `destination` (street, governorate as the WooCommerce state code or name, city, postcode), `weightKg`, `itemsSummary`, `customerNote` and a small `raw` subset (id, number, status, payment method id, currency, total, created date; never card or payment data). |
| Weight | Sum of product weight times quantity converted to kg; 2 kg when no product has a weight. |
| Live rates | Optional "Bat Move" shipping method for shipping zones. At checkout it calls `POST /integrations/rates` with a 3 second timeout and shows "Bat Move delivery (etaText)" with the fee. No rate is shown when Bat Move says unavailable, the call fails or times out, the destination has no city or state, or the store currency is not EGP (an admin notice explains). Results are cached 10 minutes per governorate, city and half-kilo weight bucket (failures 1 minute). Options: on/off, title, handling fee (fixed or percent) and a free-delivery threshold. The rate does not depend on the payment method, so no COD amount is sent. |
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
