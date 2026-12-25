=== Payment gateway via BeamCheckout Payment Gateway ===
Contributors: Marvelic
Tags: woocommerce, gateway
Requires at least: 6.0
Tested up to: 6.2
Requires PHP: 7.4
Stable tag: 2.0.1
License: GPL v2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.txt

Accept payments in WooCommerce through Beam Checkout. Supports Beam API V1.

== Description ==
Customers pay on Beam's hosted payment page and return to the store. The order is updated by Beam's webhook, and the plugin also checks payments with Beam directly when a webhook is missed.

Payment methods: credit card, eWallet, internet banking, card installments, buy now pay later and Thai QR (PromptPay). Each one must also be enabled for your Beam merchant account. A method that is not enabled there, or whose minimum amount is above the order total, is left out of the payment page.

== Beam API version ==
* Supported: Beam API V1 (payment links), written against Beam's API specification 1.26.0.
* Live: https://api.beamcheckout.com/api/v1
* Test: https://playground.api.beamcheckout.com/api/v1
* Beam API V0 (partner-api.beamdata.co) is used only by plugin versions 1.9.1 and older. Beam closes V0 on 1 July 2027, so update to 2.0.0 or newer before that date.

== Webhook ==
1. Copy the webhook URL shown on the plugin's settings page.
2. In Beam Lighthouse, add a webhook with that URL and the event payment_link.paid.
3. Copy the webhook's HMAC key into the plugin settings.

Stores updating from 1.9.1 or older must add the payment_link.paid event. The old purchase.succeeded webhook is still accepted until V0 closes.

== Changelog ==
v 2.0.1 - A payment method that is not enabled at Beam, or whose minimum is above the order total, is left out of the payment page instead of blocking the whole checkout
v 2.0.0 - Move to Beam API V1 (payment links), Beam closes V0 on 1 July 2027. After updating, change the webhook in Beam Lighthouse to the event payment_link.paid; the old purchase.succeeded webhook is still accepted meanwhile. An order the merchant cancelled or put on hold after payment is no longer reopened; an order is no longer auto-cancelled while Beam cannot be reached; a repeated "Place order" cannot leave two payable links; remove the unused V0 refund and cancel code
v 1.9.1 - Check payments with Beam directly when the webhook is not received (order-received page, before WooCommerce auto-cancels an unpaid order, and every 5 minutes); stop logging credentials and customer data; constant-time webhook signature check and reject an empty HMAC key; back off on 429/5xx; unschedule on deactivation
v 1.0.0 - Release
