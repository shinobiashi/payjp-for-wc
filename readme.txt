=== PAY.JP for WooCommerce ===
Contributors:      payjp4woocommerce
Tags:              woocommerce, payment, payjp, paypay, checkout
Requires at least: 6.9
Tested up to:      7.2
Stable tag:        1.0.6
Requires PHP:      8.3
WC requires at least: 9.0
WC tested up to:   11.4.1
License:           GPLv2 or later
License URI:       https://www.gnu.org/licenses/gpl-2.0.html

The official plugin for adding PAY.JP payments (credit card and PayPay) to WooCommerce. Supports both one-time payments and subscriptions.

== Description ==

### What is PAY.JP?

[PAY.JP](https://pay.jp/) is an online payment service provided by PAY, Inc. Guided by its core message, "Making payment integration simple," PAY.JP offers a simple API and a rich set of libraries that make it easy to add payments to web services and mobile apps. It also provides support for both integration and day-to-day operation, helping a wide range of businesses, including startups, grow.

### Plugin Overview

PAY.JP for WooCommerce is the official plugin for adding PAY.JP payment features to online stores built with WooCommerce.

### Key Features

* **API:** PAY.JP API v2
* **Payment methods:** Credit card payments (with 3D Secure authentication) and PayPay payments (QR code and PayPay app)
* **Billing types:** One-time payments and subscription billing (subscriptions require the WooCommerce Subscriptions extension and are available for credit card payments only)
* **UI/UX:** Payment form embedded in your checkout page
* **WooCommerce admin integration:** Handle basic operations such as full refunds and partial refunds directly from the WooCommerce admin

### Recommended For

* Those launching a new online store with WooCommerce
* Those reviewing their current payment service or considering switching to a new one

== External Services ==

This plugin connects to the following external services. By using this plugin you agree to their respective terms and privacy policies.

=== 1. PAY.JP API ===

Used to create and manage Payment Flows, process payments, issue refunds, and manage saved payment methods.

* **Endpoint:** `https://api.pay.jp/v2`
* **When called:** When a customer pays, saves a card at checkout, or adds a card in My Account (starting when the Add payment method page is opened); when a payment is started over or the payment method is changed at checkout (to cancel the earlier payment); when the total of an unpaid order changes (to cancel the payment started with the earlier total); when a saved card is removed; when an order is completed (to capture a payment that was only authorized), cancelled, or refunded; for subscription renewal payments (usually made in the background); when webhooks are processed; and in the background, to check payments that are still in progress.
* **Data sent:** The data needed to process payments on PAY.JP. The email address of the customer's WordPress account is also sent, but only when their PAY.JP customer record is created. The record is created at the first of these: the plugin starts saving a card at checkout (when the customer chooses to save it, and always for a subscription that renews automatically); the customer opens the Add payment method page in My Account (even if they leave without adding a card); or a subscription renewal payment is attempted with a card that was not saved at checkout. Card details are **never** sent from your WordPress site.
* **Privacy Policy:** https://pay.co.jp/privacy
* **Terms of Service:** https://pay.jp/legal/tos

=== 2. PAY.JP payments.js (CDN) ===

The PAY.JP payments.js script is loaded from PAY.JP's CDN to render the card entry form and the PayPay widget. Card details are entered in an iframe provided by PAY.JP and sent from that iframe directly to PAY.JP, so they never pass through your site.

* **Script URL:** `https://js.pay.jp/payments.js`
* **When loaded:** When PAY.JP is an available payment method, on the checkout page (including the order payment and order received pages) and on the **My Account > Payment methods > Add payment method** page.
* **Data handled:** Card details entered by the customer, which are sent from PAY.JP's iframe directly to PAY.JP and are never accessible to your WordPress site. For card payments, the billing email address and phone number of the order are also passed to this script and sent to PAY.JP.
* **Privacy Policy:** https://pay.co.jp/privacy
* **Terms of Service:** https://pay.jp/legal/tos

== Installation ==

= Automatic Installation =

1. Log in to your WordPress admin panel.
2. Go to **Plugins > Add New**.
3. Search for "PAY.JP for WooCommerce".
4. Click **Install Now**, then **Activate**.
5. Go to **WooCommerce > Settings > Payments** and configure PAY.JP.

= Manual Installation =

1. Download the plugin ZIP from the WordPress.org plugin directory.
2. Go to **Plugins > Add New > Upload Plugin** and upload the ZIP.
3. Activate the plugin through the Plugins screen.
4. Go to **WooCommerce > Settings > Payments** and configure PAY.JP.

= Configuration =

1. Navigate to **WooCommerce > Settings > Payments**.
2. Click **PAY.JP** to open the unified settings page.
3. Enter your **Public Key** and **Secret Key** from the [PAY.JP dashboard](https://console.pay.jp/d/login).
4. Set the mode to **Test** for development or **Live** for production.
5. Copy the **Webhook URL** shown in the settings and register it in your PAY.JP dashboard under **Webhook**.
6. Copy the **webhook token** shown as "発信元トークン" in the **Webhook** section of the **API設定** (API settings) page of your PAY.JP dashboard (it starts with `whook_`) into the **Webhook Token** field in the plugin settings.
7. Save changes and place a test order.

**Webhook URL format:** `https://yoursite.com/wp-json/payjp/v2/webhook`

== Frequently Asked Questions ==

= Where do I get my PAY.JP API keys? =

Sign up or log in at [pay.jp](https://console.pay.jp/d/login), then go to **API** in the dashboard. You will find your Public Key and Secret Key there. Use the test keys during development and the live keys for production.

= Is this plugin PCI DSS compliant? =

Card details never pass through your server. Card entry is handled by the PAY.JP payments.js form loaded from PAY.JP's CDN: card details are entered in an iframe provided by PAY.JP and sent from that iframe directly to PAY.JP. The checkout page sends only the Payment Flow ID back to your server, which uses it to check the payment result with PAY.JP. PAY.JP v2 is designed so that it can be integrated in a PCI DSS compliant way, but PCI DSS compliance is assessed for your business as a whole and is not achieved by installing this plugin alone.

= How do I test payments? =

Enable **Test Mode** in the plugin settings and use your PAY.JP test API keys. For PayPay test payments, use one of the reserved test phone numbers: 080-1111-5912 through 080-1111-5921. Each PayPay test transaction is capped at ¥100.

= Which currencies are supported? =

Japanese yen (JPY) only. PAY.JP payment methods are not shown at checkout when the store currency is anything else, and a notice on the PAY.JP settings page explains why.

= Does this plugin support WooCommerce Subscriptions? =

Yes, for credit card payments. This plugin does not use a recurring billing feature on the PAY.JP side; billing schedules are managed by WooCommerce Subscriptions. The first payment is a regular card payment through a PAY.JP Payment Flow, and the plugin keeps the ID of the card used (the PAY.JP PaymentMethod ID) on the subscription. On each renewal date, the plugin creates a new Payment Flow for the renewal amount with that card and the customer's PAY.JP customer record, and completes the payment on the server without the customer having to re-enter their card. If a renewal payment fails or requires 3D Secure authentication, the renewal order is marked as failed, and WooCommerce Subscriptions handles it according to its settings (for example, it retries the payment if failed payment retries are enabled).

= Does this plugin support saving cards? =

Yes. Customers can save cards to their account during checkout. Saved cards are stored as WooCommerce payment tokens backed by PAY.JP Customer IDs and PaymentMethod IDs — no raw card data is stored in your database.

= How do I configure webhooks? =

1. In the PAY.JP for WooCommerce settings, copy the **Webhook URL** (`https://yoursite.com/wp-json/payjp/v2/webhook`).
2. Log in to your PAY.JP dashboard and go to **Webhook**.
3. Add the webhook URL for each mode you use (test and live). PAY.JP sends all events to this URL, and the plugin processes only the ones it needs.
4. Copy the **webhook token** shown as "発信元トークン" in the **Webhook** section of the **API設定** (API settings) page of your PAY.JP dashboard (it starts with `whook_`) into the **Webhook Token** field in the plugin settings.
5. Save the settings. The same token is used in test and live mode. If you change it in your PAY.JP dashboard, update the **Webhook Token** field too.

= Does this plugin work with Block Checkout? =

Yes. PAY.JP for WooCommerce supports both the Block-based Checkout (introduced in WooCommerce 8.3) and the Classic Checkout shortcode.

= Is HPOS (High-Performance Order Storage) supported? =

Yes. The plugin is fully compatible with WooCommerce HPOS and uses the WooCommerce order meta API (`$order->get_meta()`, `$order->update_meta_data()`) exclusively.

= Can I process partial refunds? =

Yes. Navigate to the WooCommerce order screen, click **Refund**, enter the amount to refund, and click **Refund via PAY.JP**. Both full and partial refunds are supported.

= What happens to my data if I uninstall the plugin? =

Uninstalling (deleting) the plugin removes all plugin options from your database. Order meta is intentionally retained as a permanent payment record. PAY.JP customer records remain on the PAY.JP side; manage or delete those from your PAY.JP dashboard.

= Is multisite supported? =

Yes. The plugin is compatible with WordPress multisite. Each site in the network uses its own PAY.JP API keys and settings.

== Screenshots ==

1. PAY.JP unified settings page — configure API keys, test/live mode, and the webhook token.
2. Credit card payment widget embedded in the Block Checkout page.
3. PayPay payment widget embedded in the Block Checkout page.
4. Saved card selection at checkout for returning customers.
5. WooCommerce order detail screen showing PAY.JP payment information and refund controls.

== Changelog ==

= 1.0.6 =
* Fixed: When the total of an order was changed after the customer had opened the payment screen, the order could be marked as paid with the earlier amount. The payment with the earlier amount is now cancelled at PAY.JP. If the customer has already paid it, the order is put on hold, and an order note and an email to the administrator show both amounts. Nothing is refunded automatically: move the order to processing to accept the payment, or cancel the order to refund it. (#74)
* Fixed: In stores that do not use High-Performance Order Storage (HPOS), a good payment could be refunded in full while its order was being completed. This could happen when two renewal payments for the same subscription order ran at the same time, or in stores that move paid orders to an order status of their own. When the plugin cannot tell whether an order was completed with the payment, it now adds an order note and emails the administrator instead of refunding. (#112)
* Fixed: When a customer started a payment over or switched to another payment method, the earlier payment stayed open at PAY.JP, and the store was not told when the customer completed it later. The earlier payment is now cancelled. If it is completed anyway and webhooks are set up, it is refunded in full, or the administrator is asked to check it when the plugin cannot tell whether the order was paid with it. (#78, #114)
* Fixed: With WooCommerce Subscriptions, some renewal orders kept a reference to the payment of the first order. Cancelling, refunding or completing such an unpaid renewal could refund or capture the payment of the first order, and the renewal could be marked as paid without a payment. Renewals that were already marked as paid in this way are not corrected automatically. (#104, #107)
* Fixed: When a customer completed a PAY.JP payment for an order that was already paid in another way, the store was not told. When webhooks are set up, an order note is now added and the administrator is emailed. The payment is not refunded automatically. (#94)
* Fixed: With "Authorize only", when the store changed an order to another payment method and the customer then authorized the PAY.JP payment, the payment was neither captured when the order was completed nor cancelled when the order was cancelled. The order now goes back to PAY.JP when the payment is authorized. For orders already in this state, cancelling the order cancels the authorization, but completing it does not capture the payment: an order note is added and the administrator is emailed instead. (#95)
* Fixed: In stores that move paid orders to an order status of their own, the administrator was told that a good payment was not reflected on the order, a late notification of a failed payment could mark a paid order as failed, and a customer who had paid could see "This order can no longer be paid." (#110, #112)

= 1.0.5 =
* Fixed: Refunding ¥0 through PAY.JP, for example to restock items, returned the whole payment to the customer. A refund of less than ¥1 through PAY.JP is now refused with an error. To restock items without returning money, use the manual refund button, or set api_refund to false in the WooCommerce REST API. (#98)
* Fixed: When a fully refunded order was set back to pending payment, it could be marked as paid by the refunded payment, for example when PAY.JP sent the notification of that payment again. The order now stays unpaid until a new payment is made, and an order note explains why. Refunds made before this update may not be recognized. When webhooks are set up, refunds made outside the order screen are recognized too. (#89)
* Fixed: With "Authorize only", an order set back to pending payment after a refund or a cancellation could move to processing without a payment when PAY.JP sent an earlier notification again. The plugin now checks the payment at PAY.JP before it updates the order. (#99)

= 1.0.4 =
* Fixed: In My Account, a customer could not change the card of a subscription: the change always failed. The customer can now select one of their saved cards, and nothing is charged for the change. A new card must first be added under Payment methods. With "Use this payment method for all of my current subscriptions" selected, their other active and on-hold subscriptions in Japanese yen also move to that card, including those that use another payment method. (#75, #76)
* Fixed: When a free trial or another ¥0 order was paid with a saved card, the renewals were charged to the customer's default card instead of the selected one. (#75)
* Fixed: When a customer deleted the card of a subscription, or chose to update their subscriptions to a new default card, the subscription kept the old card although the customer was told that it had changed. Subscriptions already affected are not corrected automatically: the customer can change the payment method of the subscription in My Account, or you can change the card on the edit screen of the subscription. (#76, #84)
* Fixed: When a cancelled order was reopened, paid again and cancelled again, the second payment was not refunded, and nothing on the order said so. Each payment is now refunded. If the order was already refunded automatically by version 1.0.3 or earlier, the plugin cannot tell which payment that was, so it adds an order note that asks you to check the PAY.JP dashboard instead. (#77)
* Fixed: In stores that add their own order statuses, a customer could be charged for an order that could not be completed, or charged again for an order that was already paid. The order is now checked before anything is sent to PAY.JP. (#79)
* Fixed: Changing the payment method of an order started with PAY.JP through the WooCommerce REST API or in a scheduled task (WP-Cron) caused a fatal error. The new payment method is now saved, as it is on the order edit screen. (#92)

= 1.0.3 =
* Fixed: When two renewal payments for the same subscription order ran at the same time (for example, an automatic retry and an administrator's "Retry Renewal Payment", or a retry submitted twice), the card could be charged twice. Such payments are now sent to PAY.JP as a single charge. (#57, #63)

= 1.0.2 =
* Fixed: Automatic subscription renewals failed when the card used for the first payment had not been saved. For an order that sets up an automatically renewing subscription, the card is now always saved, and checkout shows a notice instead of the save-card checkbox. For subscriptions bought before this update without a saved card, the card is saved at the next renewal. (#42)
* Fixed: The card was not saved when the payment was confirmed before the customer returned to the store (by a webhook or the background check), or when the payment was authorized only. When saving the card for a subscription fails, an order note is now added to the order and the subscription. (#42)
* Fixed: Orders in an unpaid status added by another plugin (for example, a quote plugin) were charged but not marked as paid. Such a status is now accepted when it is added to both of WooCommerce's payable status filters, `woocommerce_valid_order_statuses_for_payment` and `woocommerce_valid_order_statuses_for_payment_complete`. (#58)
* Fixed: A renewal order that was cancelled, refunded or already paid could be charged and marked as paid if a renewal payment was started for it, for example by another plugin. Such orders are now left unchanged with an order note. (#53)
* Fixed: An order cancelled while the plugin was waiting for PAY.JP (during a renewal payment, a payment with a saved card, the customer's return to the store, or the background check) could be marked as paid, undoing the cancellation. Such orders now stay cancelled. A renewal or saved-card payment charged for such an order is refunded, and the administrator is emailed if the refund fails. (#56)
* Fixed: When an administrator retried a failed renewal payment and it failed again, the reason was not recorded. It is now added as an order note. (#47)
* Changed: The webhook setup guide on the settings page now matches PAY.JP v2. No events need to be selected, and the token field is now called "Webhook Token", as shown in the PAY.JP dashboard ("発信元トークン"). (#43)
* Changed: The External Services section of this readme now lists every case in which the plugin calls the PAY.JP API, loads payments.js, or sends the customer's email address to PAY.JP. (#44, #49)

= 1.0.1 =
* Added: A notice on the PAY.JP settings page now explains why the payment methods are unavailable when the store currency is not Japanese yen (JPY).
* Fixed: Order totals were sent to PAY.JP without currency conversion, so a USD 100.00 order could be charged as ¥100. PAY.JP payment methods are now hidden at checkout, and payment is refused, when the store or order currency is not JPY.
* Fixed: Subscription renewals in a currency other than JPY are now marked as failed with an order note and are not sent to PAY.JP.

= 1.0.0 =
Initial release.

* Credit card payments via embedded PAY.JP v2 Payment Widgets — no redirect, and raw card data never reaches your server.
* PayPay payments via embedded PAY.JP v2 Payment Widgets.
* Saved cards for faster repeat checkout. Customers can save the card they pay with at checkout, or add a card from My Account without making a payment (PAY.JP Setup Flow). Saved cards are stored as WooCommerce payment tokens.
* WooCommerce Subscriptions support for automatic recurring billing with saved cards.
* Immediate capture or authorize only (capture when the order is marked Completed) for both credit card and PayPay.
* Full and partial refunds from the WooCommerce order screen for credit card and PayPay orders.
* Cancelling a WooCommerce order cancels the PAY.JP payment automatically, and payments that were already captured are refunded automatically.
* Orders paid with asynchronous methods such as PayPay are kept from WooCommerce's automatic "unpaid order" cancellation while the payment is in progress, and are confirmed automatically once the result is known.
* Webhook processing for `payment_flow.succeeded`, `payment_flow.payment_failed`, and `refund.created`. A notification that arrives after an order is already finalized is recorded as an order note and an admin email instead of changing the order status.
* One shared settings page for API keys, test/live mode, and the webhook token, with links to the PAY.JP dashboard and test card / PayPay test account information in test mode.
* Block Checkout and Classic Checkout support.
* HPOS (High-Performance Order Storage) and multisite compatible.
* Clean uninstall that removes all plugin options.

== Upgrade Notice ==

= 1.0.6 =
Fixes orders that could be marked as paid with an amount other than their total, and good payments that could be refunded while the order was being completed. Payments that the customer started over are now cancelled or refunded. Recommended update.

= 1.0.5 =
Fixes a refund of ¥0 through PAY.JP that returned the whole payment to the customer, and refunded orders that could be marked as paid again. Recommended update.

= 1.0.4 =
Fixes changing the card of a subscription in My Account, and subscriptions that kept the old card after the customer deleted or replaced it. Subscriptions already affected are not corrected automatically; see the changelog. Recommended update.

= 1.0.3 =
Stops a subscription renewal from being charged twice when two renewal payments for the same order run at the same time. Recommended update.

= 1.0.2 =
Fixes automatic subscription renewals that failed because the card was not saved at the first payment, and stops renewal payments for orders that are cancelled or already paid. Recommended update.

= 1.0.1 =
PAY.JP supports only Japanese yen. Stores and orders in any other currency can no longer pay with PAY.JP, which stops a USD 100.00 order from being charged as ¥100. Recommended update.

= 1.0.0 =
Initial release.
