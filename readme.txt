=== Bat Move for WooCommerce ===
Contributors: batmove
Tags: shipping, delivery, courier, egypt, cash on delivery
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WooCommerce orders to Bat Move same-day delivery in Egypt and keep tracking and delivery status in sync.

== Description ==

Bat Move for WooCommerce connects your store to your Bat Move merchant account.

* Orders reaching Processing are sent to Bat Move automatically, or on demand with the "Send to Bat Move" order action and bulk action.
* Optional live delivery rates at checkout: add the "Bat Move" shipping method to a shipping zone (store currency must be EGP).
* Cash on delivery amounts (order total minus refunds) are sent for COD orders in EGP.
* Egyptian mobile numbers are normalised to the international format; orders with an unusable phone or address are flagged with an order note instead of being dropped.
* Status updates arrive through a signed webhook, with a 10 minute polling fallback. Delivered shipments can complete the WooCommerce order.
* Customers see a tracking link in order emails and in My Account.
* Merchants can request a return or exchange for a delivered order from the order screen.
* Compatible with High-Performance Order Storage. Arabic and right-to-left layouts are supported.

Sending orders never blocks checkout: it runs in the background through Action Scheduler and retries on network errors, rate limits and server errors.

= External service =

This plugin sends order data (recipient name, phone, delivery address, order total, payment type (cash on delivery or prepaid), parcel weight, shipping method, customer note and an item summary) to the Bat Move API, and the delivery city, governorate, postcode and parcel weight of the cart while a customer checks out when live rates are on, at the URL configured in WooCommerce > Settings > Bat Move (default: https://batmove-backend.savvytonic.com/api/v1). Nothing is sent until you save an API key.

== Installation ==

1. Upload the plugin zip in Plugins > Add New > Upload Plugin, then activate it.
2. Open WooCommerce > Settings > Bat Move.
3. Paste your API key and save. Pickup comes from your supplier address in Bat Move.
4. Click "Test connection", then "Connect webhook".

== Frequently Asked Questions ==

= Which API key scopes are needed? =

orders:read, orders:write, returns:write and webhooks:manage. Test connection checks that rates works too.

= Why was my order not sent? =

Open the order and read the Bat Move order notes. Fix the phone number or address, then use "Send to Bat Move" on the order.

= Does it work without a public site for the webhook? =

Yes. Without the webhook the plugin polls Bat Move every 10 minutes.

= How are refunds handled? =

Refunds stay manual. Return events only add order notes.

== Changelog ==

= 1.1.0 =
* Orders are sent through the new Bat Move intake endpoint; orders that need review or are skipped get an order note.
* New "Bat Move" shipping method with live rates, handling fee and free-delivery threshold.
* Parcel weight and local pickup flag are sent with each order.
* Removed the pickup address fields: the pickup address now comes from your supplier record in Bat Move.
* Admin notice and stop when the integration is disconnected in Bat Move.
* Test connection also checks the rates endpoint.

= 1.0.0 =
* First release.
