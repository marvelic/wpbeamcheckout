=== Payment gateway via BeamCheckout Payment Gateway ===
Contributors: Marvelic
Tags: woocommerce, gateway
Requires at least: 6.0
Tested up to: 6.2
Requires PHP: 7.4
Stable tag: 2.0.0
License: GPL v2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.txt

Short description

== Description ==
Full description

== Changelog ==
v 2.0.0 - Move to Beam API V1 (payment links), Beam closes V0 on 1 July 2027. After updating, change the webhook in Beam Lighthouse to the event payment_link.paid; the old purchase.succeeded webhook is still accepted meanwhile. An order the merchant cancelled or put on hold after payment is no longer reopened; an order is no longer auto-cancelled while Beam cannot be reached; a repeated "Place order" cannot leave two payable links; remove the unused V0 refund and cancel code
v 1.9.1 - Check payments with Beam directly when the webhook is not received (order-received page, before WooCommerce auto-cancels an unpaid order, and every 5 minutes); stop logging credentials and customer data; constant-time webhook signature check and reject an empty HMAC key; back off on 429/5xx; unschedule on deactivation
v 1.0.0 - Release
