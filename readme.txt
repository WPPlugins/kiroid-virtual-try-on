=== Kiroid – Virtual Try-On ===
Contributors: liveroomtech
Tags: virtual try-on, fitting room, size guide, woocommerce, 3d
Requires at least: 7.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shoppers try your clothes on their own Kiroid model, in their size, and add what fits to the cart.

== Description ==

Kiroid adds a "Try on Kiroid" button to the products Kiroid has made garments for. A shopper connects their Kiroid model once, sees the product on their own body next to another garment from your store, and adds the size that fits to your cart.

* The button matches your theme's buttons, and appears only in browsers that can run the fitting room (WebGPU).
* It goes under Add to cart automatically, in classic and block themes. With a page builder, use the `[kiroid_try_on]` shortcode.
* The fitting room runs on kiroid.com, in a window over your page. Your store never handles the shopper's model or measurements.

You need a connect code from Kiroid, which you get once Kiroid has made your garments.

== Installation ==

1. In Plugins → Add New, search for "Kiroid", then install and activate it. WooCommerce must be active.
2. Open Settings → Kiroid, paste your connect code and press Connect.
3. Open a product Kiroid has mapped: the button is under Add to cart.

If connecting fails, the settings page says why. Kiroid must be able to reach your site over HTTPS: a firewall, a security plugin that blocks the REST API, or a password on a staging site can stop it.

== Frequently Asked Questions ==

= Which products get the button? =

The ones Kiroid has mapped to its garments. Settings → Kiroid shows how many, and Refresh products fetches the list again (it's also refreshed every hour).

= Why don't I see the button? =

It shows only where the browser has WebGPU (recent Chrome, Edge and Safari, and most recent phones), and only on mapped products.

= Does it set cookies or send shopper data? =

No. The plugin sets no cookies and sends Kiroid nothing about your shoppers. The fitting room runs on kiroid.com under Kiroid's privacy policy, and your store gets only the size the shopper adds to the cart.

== Screenshots ==

1. The fitting room over a product page: the garment on a model, simulated at its real size, with the best-fitting size, stock and Add to cart.
2. The "Try on Kiroid" button under Add to cart, styled like the theme's own buttons.
3. Settings → Kiroid: the connection, the products that have the button, and where the button goes.

== External services ==

This plugin connects your store to Kiroid (kiroid.com), the service that runs the fitting room. Nothing is sent until you paste a connect code in Settings → Kiroid.

From your store's server to kiroid.com:

* **Connecting** (when you press Connect): the connect code, your site's address, its REST API address, the address of the plugin's challenge route, and the plugin, WordPress, WooCommerce and PHP versions. Kiroid then calls that route once to prove the site is yours.
* **Mapped products** (when you connect, press Refresh products, and hourly): your merchant ID, to get the list of products Kiroid has garments for.
* **Status check** (when the settings page opens, and hourly): the plugin, WordPress, WooCommerce and PHP versions, signed with your site's secret. Kiroid answers whether the connection is still active.
* **Disconnecting** (when you press Disconnect or delete the plugin): a signed message so Kiroid forgets the site.

From the shopper's browser, on mapped product pages only:

* **The fitting room**: when a shopper presses "Try on Kiroid", a window loads kiroid.com/embed/room with your merchant ID and the product's ID. The shopper signs in to Kiroid there; their model and measurements stay with Kiroid.
* **Error reports**: if the button's script fails, it sends kiroid.com your merchant ID and a short error message. Nothing about the shopper.

None of these calls carry shopper data or set cookies on your store. Kiroid's privacy notice: https://kiroid.com/privacy#stores. Kiroid's terms: https://kiroid.com/terms.

== Privacy ==

The plugin suggests text for your privacy policy (Settings → Privacy → Policy guide). See External services for every call it makes to kiroid.com.

== Changelog ==

= 1.0.0 =
* First release: connect with a code, the button on mapped products (classic themes, block themes and the shortcode), hourly refresh.
