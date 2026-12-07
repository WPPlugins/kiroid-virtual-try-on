<?php
/**
 * Which products get the button: the merchant's mapping from Kiroid, kept in
 * a transient and refreshed hourly and on Refresh products.
 *
 * @package Kiroid\TryOn
 */

namespace Kiroid\TryOn;

defined( 'ABSPATH' ) || exit;

/**
 * Mapped products.
 */
class Products {

	const TRANSIENT     = 'kiroid_try_on_products';
	const BACKUP_OPTION = 'kiroid_try_on_products_backup';
	const REFRESH_HOOK  = 'kiroid_try_on_refresh_products';

	/**
	 * Connection to Kiroid.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * Products.
	 *
	 * @param Connection $connection Connection to Kiroid.
	 */
	public function __construct( Connection $connection ) {
		$this->connection = $connection;
	}

	/**
	 * Hooks: a one-off refresh, scheduled when the cached list has expired.
	 */
	public function register() {
		add_action( self::REFRESH_HOOK, array( $this, 'refresh' ) );
	}

	/**
	 * Fetches the mapping from Kiroid. On failure the last good list stays.
	 *
	 * @return int|\WP_Error How many products are mapped.
	 */
	public function refresh() {
		$merchant = $this->connection->merchant_id();
		if ( '' === $merchant ) {
			return new \WP_Error( 'kiroid_not_connected', __( 'Connect to Kiroid first.', 'kiroid-virtual-try-on' ) );
		}
		$response = wp_remote_get(
			Connection::api_url( '/api/merchants/' . rawurlencode( $merchant ) . '/products?platform=woocommerce' ),
			array( 'timeout' => 15 )
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new \WP_Error( 'kiroid_products_failed', __( 'Kiroid\'s product list couldn\'t be read. The last one stays in use.', 'kiroid-virtual-try-on' ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['products'] ) || ! is_array( $body['products'] ) ) {
			return new \WP_Error( 'kiroid_products_failed', __( 'Kiroid\'s product list wasn\'t readable. The last one stays in use.', 'kiroid-virtual-try-on' ) );
		}
		$ids  = array_values( array_filter( array_map( 'absint', array_keys( $body['products'] ) ) ) );
		$list = array(
			'ids'        => $ids,
			'fetched_at' => time(),
		);
		set_transient( self::TRANSIENT, $list, HOUR_IN_SECONDS );
		update_option( self::BACKUP_OPTION, $list, false );
		return count( $ids );
	}

	/**
	 * The mapped product ids, and when they were fetched.
	 *
	 * @return array { ids: int[], fetched_at: int }
	 */
	public function get() {
		$list = get_transient( self::TRANSIENT );
		if ( is_array( $list ) ) {
			return $list;
		}
		// Expired: keep serving the last good list, and refresh in the
		// background rather than on this page view.
		if ( $this->connection->is_connected() && ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK );
		}
		$backup = get_option( self::BACKUP_OPTION );
		return is_array( $backup ) ? $backup : array(
			'ids'        => array(),
			'fetched_at' => 0,
		);
	}

	/**
	 * Whether a product gets the button.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public function is_mapped( $product_id ) {
		if ( ! $this->connection->is_connected() || $this->connection->is_paused() ) {
			return false;
		}
		$list = $this->get();
		return in_array( (int) $product_id, array_map( 'intval', $list['ids'] ), true );
	}
}
