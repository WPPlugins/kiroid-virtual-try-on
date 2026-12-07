<?php
/**
 * Plugin Name:          Kiroid – Virtual Try-On
 * Description:          Lets shoppers try your clothes on their own Kiroid model, in their size, then add what fits to the cart.
 * Version:              1.0.0
 * Requires at least:    7.0
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Kiroid
 * Author URI:           https://kiroid.com
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          kiroid-virtual-try-on
 * WC requires at least: 10.0
 * WC tested up to:      11.3
 *
 * @package Kiroid\TryOn
 */

defined( 'ABSPATH' ) || exit;

define( 'KIROID_TRY_ON_VERSION', '1.0.0' );
define( 'KIROID_TRY_ON_FILE', __FILE__ );

// Where the shopper's browser loads the loader and the room from, and where
// WordPress's server calls Kiroid. Both www.kiroid.com (kiroid.com redirects
// there, and the loader must name the room's real origin); overridden in wp-config.php
// for development (plan D13).
if ( ! defined( 'KIROID_TRY_ON_URL' ) ) {
	define( 'KIROID_TRY_ON_URL', 'https://www.kiroid.com' );
}
if ( ! defined( 'KIROID_TRY_ON_API_URL' ) ) {
	define( 'KIROID_TRY_ON_API_URL', 'https://www.kiroid.com' );
}

require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-products.php';
require_once __DIR__ . '/includes/class-button.php';
require_once __DIR__ . '/includes/class-assets.php';
require_once __DIR__ . '/includes/class-settings.php';

register_activation_hook( __FILE__, array( 'Kiroid\TryOn\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Kiroid\TryOn\Plugin', 'deactivate' ) );

Kiroid\TryOn\Plugin::instance()->boot();
