<?php
/**
 * Wires the plugin's parts to WordPress and WooCommerce.
 *
 * @package Kiroid\TryOn
 */

namespace Kiroid\TryOn;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin.
 */
final class Plugin {

	const CRON_HOOK = 'kiroid_try_on_hourly';

	/**
	 * The one instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Connection to Kiroid.
	 *
	 * @var Connection
	 */
	public $connection;

	/**
	 * Mapped products.
	 *
	 * @var Products
	 */
	public $products;

	/**
	 * The button.
	 *
	 * @var Button
	 */
	public $button;

	/**
	 * The loader and its config.
	 *
	 * @var Assets
	 */
	public $assets;

	/**
	 * The plugin.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Makes the parts.
	 */
	private function __construct() {
		$this->connection = new Connection();
		$this->products   = new Products( $this->connection );
		$this->assets     = new Assets( $this->connection );
		$this->button     = new Button( $this->products, $this->assets );
	}

	/**
	 * Hooks everything up.
	 */
	public function boot() {
		add_action( 'before_woocommerce_init', array( $this, 'declare_compatibility' ) );
		add_action( 'plugins_loaded', array( $this, 'start' ), 20 );
	}

	/**
	 * HPOS and the cart and checkout blocks: the plugin touches neither orders
	 * nor checkout, so it's compatible with both.
	 */
	public function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', KIROID_TRY_ON_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', KIROID_TRY_ON_FILE, true );
		}
	}

	/**
	 * Everything that needs WooCommerce.
	 */
	public function start() {
		$this->connection->register();
		$this->products->register();
		if ( is_admin() ) {
			( new Settings( $this->connection, $this->products ) )->register();
		}
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$this->button->register();
		add_action( self::CRON_HOOK, array( $this, 'hourly' ) );
		add_action( 'admin_init', array( $this, 'privacy_policy_content' ) );
	}

	/**
	 * Hourly: tell Kiroid the site is alive (and learn if it was removed or
	 * paused), then refresh the mapped products.
	 */
	public function hourly() {
		if ( $this->connection->is_connected() ) {
			$this->connection->ping();
		}
		if ( $this->connection->is_connected() ) {
			$this->products->refresh();
		}
	}

	/**
	 * Suggested text for the site's privacy policy (plan D11).
	 */
	public function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>' . esc_html__( 'Product pages offer "Try on Kiroid", a fitting room run by Kiroid (kiroid.com). It opens in a window served by Kiroid. If you use it, you sign in to Kiroid there, and Kiroid holds your body model under its own privacy policy: https://kiroid.com/privacy.', 'kiroid-virtual-try-on' ) . '</p>'
			. '<p>' . esc_html__( 'This store gets only the size you add to the cart. It never receives your measurements, your model or who you are, and this plugin sets no cookies and sends Kiroid nothing about you. Kiroid tells the store anonymous totals, such as how many people tried a product on.', 'kiroid-virtual-try-on' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Kiroid – Virtual Try-On', 'kiroid-virtual-try-on' ), wp_kses_post( $content ) );
	}

	/**
	 * On activation: the hourly refresh.
	 */
	public static function activate() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * On deactivation: no more refreshes. The connection stays.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
