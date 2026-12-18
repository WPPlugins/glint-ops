=== Glint Ops for WooCommerce ===
Contributors: tsugadigital
Tags: woocommerce, orders, inventory, qr code, shipping
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Connect your WooCommerce store to Glint Ops to manage orders, shipping, and inventory.

== Description ==

Glint Ops for WooCommerce connects your WooCommerce store to the Glint Ops web app and native clients. Pair a device from WordPress using a QR code or pairing JSON, or connect the web app using WooCommerce REST API credentials or a WordPress Application Password.

* View order summaries, update order status, and add private order notes.
* Manage product stock and prices, including variations.
* View customer details using an account with the required WordPress permissions.
* Save tracking numbers and carriers using ShipStation-compatible order metadata.
* Allow specific web app origins and revoke all Glint Ops web sessions from WordPress.

Requires WooCommerce 8.0 or later and a store served over HTTPS. Glint Ops for WooCommerce is an independent integration by Tsuga Digital.

Glint Ops clients connect through the WordPress REST API at `/wp-json/`. If your site uses Plain permalinks, choose a different structure under **Settings > Permalinks** and confirm that `/wp-json/` returns JSON before pairing.

= Glint Ops web app and data =

The Glint Ops web app is hosted separately. See the [connection guide](https://glintwp.com/setup/) for setup instructions. The plugin does not contact it or send telemetry. When a merchant opens the app and connects a store, the browser sends authenticated requests directly to the store. Add the origin of the web app you use to the Glint Ops settings to allow browser requests. Store data is returned to the connected client according to the account and API key permissions.

The plugin stores hashed web session tokens and their expiry and permissions on the WordPress site. WooCommerce manages the API keys used for pairing. The QR code is generated locally by the bundled [qrcode-generator library](https://github.com/kazuhikoarase/qrcode-generator/tree/js2.0.4/js), licensed under the MIT license.

The admin page loads its fonts and images locally. Glindsor (derived from Fraunces Bold), IBM Plex Sans and DM Mono are licensed under the SIL Open Font License 1.1. Their notices are in `assets/fonts/`.

== Installation ==

1. Install and activate WooCommerce, then upload and activate Glint Ops for WooCommerce under **Plugins**.
2. Open **WooCommerce > Glint**.
3. If you use the web app, add its exact origin (scheme, host and optional port, without a path) under **Allowed Webapp Origins** and save.
4. Choose **Read Only** to browse or **Read/Write** to make updates, then select **Generate pairing QR**. Scan it in Glint Ops or copy the pairing JSON if you are setting up on the same device.

See the [Glint Ops setup guide](https://glintwp.com/setup/) for connection instructions.

== Frequently Asked Questions ==

= How do I upgrade from an earlier beta? =

If you are replacing a beta installed under another plugin folder, note your allowed origins, session timeout and tracking settings before deactivating it. Activate Glint Ops and reapply those settings under **WooCommerce > Glint**. Sign in again in the web app. Existing WooCommerce API keys still work.

= Does this work with WooCommerce High-Performance Order Storage? =

Yes. Glint Ops declares compatibility with High-Performance Order Storage and uses WooCommerce's order APIs.

= How can I contact support? =

Email support@glintwp.com with the plugin version and the step where you need help. Keep pairing codes, API keys and customer details out of support messages.

= Can I share a pairing QR code? =

Keep the QR and pairing JSON private. They contain a WooCommerce consumer key and secret. If either is exposed, revoke its key in **WooCommerce > Settings > Advanced > REST API** and revoke any affected web sessions.

= What happens when I delete the plugin? =

Uninstall removes Glint Ops settings and stored web sessions. It preserves WooCommerce orders and their tracking metadata. WooCommerce API keys that were created during pairing remain valid until revoked in WooCommerce.

== Screenshots ==

1. Scan a shipping label from an order in the Glint Ops app.
2. Review the carrier and tracking number before saving.
3. Search orders by number or customer.


== Changelog ==

= 1.0.3 =
* Use Glint Ops identifiers throughout the plugin and remove the original beta route and header. Update older clients before switching.

= 1.0.2 =
* Rebrand as Glint Ops for WooCommerce and tighten REST permissions for orders and products.
* Add the `glint-ops/v1` REST namespace, retain earlier client routes and use WordPress.org language packs.

= 1.0.1 =
* Prepare the plugin for the WordPress.org directory.
* Includes QR and JSON pairing, revocable web sessions, order and inventory tools, and WooCommerce High-Performance Order Storage compatibility.
