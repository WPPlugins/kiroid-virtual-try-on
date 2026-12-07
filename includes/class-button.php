<?php
/**
 * The "Try on Kiroid" button and where it goes (plan decision 11): after the
 * add-to-cart form in classic themes, after WooCommerce's add-to-cart blocks
 * in block themes, or wherever [kiroid_try_on] is. Once per page.
 *
 * @package Kiroid\TryOn
 */

namespace Kiroid\TryOn;

defined( 'ABSPATH' ) || exit;

/**
 * The button.
 */
class Button {

	const SETTINGS = 'kiroid_try_on_button';

	/**
	 * Mapped products.
	 *
	 * @var Products
	 */
	private $products;

	/**
	 * The loader.
	 *
	 * @var Assets
	 */
	private $assets;

	/**
	 * Whether the button is already on this page.
	 *
	 * @var bool
	 */
	private $rendered = false;

	/**
	 * Button.
	 *
	 * @param Products $products Mapped products.
	 * @param Assets   $assets   The loader.
	 */
	public function __construct( Products $products, Assets $assets ) {
		$this->products = $products;
		$this->assets   = $assets;
	}

	/**
	 * The button's settings: automatic placement, and optional colours.
	 *
	 * @return array { auto: bool, background: string, text: string }
	 */
	public static function settings() {
		$saved = get_option( self::SETTINGS );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'auto'       => isset( $saved['auto'] ) ? (bool) $saved['auto'] : true,
			'background' => isset( $saved['background'] ) ? (string) sanitize_hex_color( $saved['background'] ) : '',
			'text'       => isset( $saved['text'] ) ? (string) sanitize_hex_color( $saved['text'] ) : '',
		);
	}

	/**
	 * Hooks: automatic placement (unless turned off) and the shortcode.
	 */
	public function register() {
		add_shortcode( 'kiroid_try_on', array( $this, 'shortcode' ) );
		if ( ! self::settings()['auto'] ) {
			return;
		}
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'after_form' ) );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( $this, 'after_block' ), 10, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'after_block' ), 10, 2 );
	}

	/**
	 * Classic themes: after the add-to-cart form.
	 */
	public function after_form() {
		global $product;
		if ( $product instanceof \WC_Product ) {
			echo $this->render( $product->get_id() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in render()
		}
	}

	/**
	 * Block themes: appended to WooCommerce's add-to-cart blocks.
	 *
	 * @param string $content The block's HTML.
	 * @param array  $block   The block.
	 * @return string
	 */
	public function after_block( $content, $block ) {
		$product_id = isset( $block['attrs']['productId'] ) ? absint( $block['attrs']['productId'] ) : 0;
		if ( ! $product_id ) {
			$product_id = $this->current_product_id();
		}
		return $product_id ? $content . $this->render( $product_id ) : $content;
	}

	/**
	 * [kiroid_try_on] or [kiroid_try_on product="123"], for page builders.
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts       = shortcode_atts( array( 'product' => 0 ), $atts, 'kiroid_try_on' );
		$product_id = absint( $atts['product'] );
		if ( ! $product_id ) {
			$product_id = $this->current_product_id();
		}
		return $product_id ? $this->render( $product_id ) : '';
	}

	/**
	 * The product this page is about.
	 *
	 * @return int
	 */
	private function current_product_id() {
		global $product;
		if ( $product instanceof \WC_Product ) {
			return $product->get_id();
		}
		return is_singular( 'product' ) ? (int) get_queried_object_id() : 0;
	}

	/**
	 * The button, hidden until the loader finds WebGPU (plan D8); '' for an
	 * unmapped product or a second button on the page.
	 *
	 * @param int $product_id Product id.
	 * @return string
	 */
	public function render( $product_id ) {
		if ( $this->rendered || ! $this->products->is_mapped( $product_id ) ) {
			return '';
		}
		$this->rendered = true;
		$this->assets->enqueue( $product_id );

		$settings = self::settings();
		$style    = '';
		if ( $settings['background'] ) {
			$style .= 'background:' . $settings['background'] . ';';
		}
		if ( $settings['text'] ) {
			$style .= 'color:' . $settings['text'] . ';';
		}

		// The Kiroid mark (plugins decision 23): the wave, drawn in the button's
		// own text colour (a CSS mask, class-assets.php), so it suits any theme.
		return sprintf(
			'<button type="button" class="button wp-element-button kiroid-try-on" data-kiroid-product="%1$s"%2$s hidden><span class="kiroid-try-on__mark" aria-hidden="true"></span><span>%3$s</span></button>',
			esc_attr( (string) $product_id ),
			$style ? ' style="' . esc_attr( $style ) . '"' : '',
			esc_html__( 'Try on Kiroid', 'kiroid-virtual-try-on' )
		);
	}

	/**
	 * For tests: a fresh page.
	 */
	public function reset() {
		$this->rendered = false;
	}
}
