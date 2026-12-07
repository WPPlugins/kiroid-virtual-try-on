<?php
/**
 * The loader and its config, on mapped products only.
 *
 * @package Kiroid\TryOn
 */

namespace Kiroid\TryOn;

defined( 'ABSPATH' ) || exit;

/**
 * The loader and its config.
 */
class Assets {

	const HANDLE = 'kiroid-try-on-loader';
	const STYLE  = 'kiroid-try-on';

	/**
	 * Connection to Kiroid.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * Whether the loader is already enqueued.
	 *
	 * @var bool
	 */
	private $enqueued = false;

	/**
	 * Assets.
	 *
	 * @param Connection $connection Connection to Kiroid.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * The wave before the label: assets/kiroid-mark.svg as a mask over the
	 * button's text colour; in forced colours, the system's button text.
	 *
	 * @return string
	 */
	public static function mark_css() {
		$mask = 'url("' . esc_url_raw( plugins_url( 'assets/kiroid-mark.svg', KIROID_TRY_ON_FILE ) ) . '") center/contain no-repeat';
		return '.kiroid-try-on__mark{display:inline-block;flex:none;height:.8em;aspect-ratio:875/280;background:currentColor;'
			. '-webkit-mask:' . $mask . ';mask:' . $mask . '}'
			. '@media (forced-colors:active){.kiroid-try-on__mark{forced-color-adjust:none;background:ButtonText}}';
	}

	/**
	 * Enqueues the loader (assets/js/loader.js, the plugin's copy of the one
	 * kiroid.com serves, plan D7) with this page's product, and the button's
	 * few styles. Once per page.
	 *
	 * @param int $product_id The product the button is for.
	 */
	public function enqueue( $product_id ) {
		if ( $this->enqueued ) {
			return;
		}
		$this->enqueued = true;

		wp_register_style( self::STYLE, false, array(), KIROID_TRY_ON_VERSION );
		wp_enqueue_style( self::STYLE );
		wp_add_inline_style(
			self::STYLE,
			'.kiroid-try-on[hidden]{display:none!important}'
			. '.kiroid-try-on{display:inline-flex;align-items:center;gap:.5em;margin-top:.75em}'
			. self::mark_css()
		);

		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/loader.js', KIROID_TRY_ON_FILE ),
			array(),
			KIROID_TRY_ON_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::HANDLE, 'window.kiroidTryOn = ' . wp_json_encode( $this->config( $product_id ) ) . ';', 'before' );
		wp_enqueue_script( self::HANDLE );
	}

	/**
	 * What the loader needs: who the merchant is, which product, and where
	 * this store's cart and Store API are.
	 *
	 * @param int $product_id Product id.
	 * @return array
	 */
	public function config( $product_id ) {
		return array(
			'merchantId' => $this->connection->merchant_id(),
			'productId'  => (string) $product_id,
			'kiroidUrl'  => untrailingslashit( KIROID_TRY_ON_URL ),
			'storeApi'   => rest_url( 'wc/store/v1/' ),
			'cartUrl'    => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ),
			'version'    => KIROID_TRY_ON_VERSION,
		);
	}
}
