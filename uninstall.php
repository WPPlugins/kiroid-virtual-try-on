<?php
/**
 * Uninstall: a signed disconnect if connected, then every option, transient
 * and scheduled event the plugin made is deleted.
 *
 * @package Kiroid\TryOn
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'KIROID_TRY_ON_VERSION' ) ) {
	define( 'KIROID_TRY_ON_VERSION', '1.0.0' );
}
if ( ! defined( 'KIROID_TRY_ON_FILE' ) ) {
	define( 'KIROID_TRY_ON_FILE', __DIR__ . '/kiroid-virtual-try-on.php' );
}
if ( ! defined( 'KIROID_TRY_ON_URL' ) ) {
	define( 'KIROID_TRY_ON_URL', 'https://www.kiroid.com' );
}
if ( ! defined( 'KIROID_TRY_ON_API_URL' ) ) {
	define( 'KIROID_TRY_ON_API_URL', 'https://www.kiroid.com' );
}
require_once __DIR__ . '/includes/class-connection.php';
require_once __DIR__ . '/includes/class-products.php';

( new Kiroid\TryOn\Connection() )->disconnect();

foreach ( array( 'kiroid_try_on_connection', 'kiroid_try_on_site_secret', 'kiroid_try_on_products_backup', 'kiroid_try_on_button', 'kiroid_try_on_disconnected_by_kiroid' ) as $kiroid_try_on_option ) {
	delete_option( $kiroid_try_on_option );
}
foreach ( array( 'kiroid_try_on_products', 'kiroid_try_on_challenge', 'kiroid_try_on_manifest', 'kiroid_try_on_settings_ping' ) as $kiroid_try_on_transient ) {
	delete_transient( $kiroid_try_on_transient );
}
global $wpdb;
// Per-user notices: kiroid_try_on_notice_<user id>.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_kiroid\_try\_on\_notice\_%' OR option_name LIKE '\_transient\_timeout\_kiroid\_try\_on\_notice\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
wp_clear_scheduled_hook( 'kiroid_try_on_hourly' );
wp_clear_scheduled_hook( 'kiroid_try_on_refresh_products' );
