<?php
/**
 * The site's connection to Kiroid: connect with a code, the challenge REST
 * route, signed calls (ping, disconnect).
 *
 * @package Kiroid\TryOn
 */

namespace Kiroid\TryOn;

defined( 'ABSPATH' ) || exit;

/**
 * Connection to Kiroid.
 */
class Connection {

	const OPTION         = 'kiroid_try_on_connection';
	const SECRET_OPTION  = 'kiroid_try_on_site_secret';
	const CHALLENGE      = 'kiroid_try_on_challenge';
	const NOTICE         = 'kiroid_try_on_disconnected_by_kiroid';
	const REST_NAMESPACE = 'kiroid-try-on/v1';

	/**
	 * Hooks: the challenge route.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * GET kiroid-try-on/v1/challenge: the challenge this site sent with its
	 * connect request, which Kiroid fetches back to prove the plugin is here.
	 * Public by design: it's random, lives 10 minutes, and proves nothing else.
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/challenge',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => array( $this, 'challenge_response' ),
			)
		);
	}

	/**
	 * The challenge, or 404 when there's none waiting.
	 *
	 * @return \WP_REST_Response
	 */
	public function challenge_response() {
		$challenge = get_transient( self::CHALLENGE );
		$response  = $challenge
			? new \WP_REST_Response( array( 'challenge' => $challenge ), 200 )
			: new \WP_REST_Response( array( 'code' => 'no_challenge' ), 404 );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * The saved connection: merchant_id, merchant_name, install_id,
	 * connected_at, status ('connected' or 'paused').
	 *
	 * @return array|null
	 */
	public function get() {
		$connection = get_option( self::OPTION );
		return is_array( $connection ) && ! empty( $connection['merchant_id'] ) && get_option( self::SECRET_OPTION ) ? $connection : null;
	}

	/**
	 * Whether the site is connected.
	 *
	 * @return bool
	 */
	public function is_connected() {
		return null !== $this->get();
	}

	/**
	 * The merchant's id, or ''.
	 *
	 * @return string
	 */
	public function merchant_id() {
		$connection = $this->get();
		return $connection ? (string) $connection['merchant_id'] : '';
	}

	/**
	 * Whether Kiroid has paused the merchant.
	 *
	 * @return bool
	 */
	public function is_paused() {
		$connection = $this->get();
		return $connection && isset( $connection['status'] ) && 'paused' === $connection['status'];
	}

	/**
	 * Versions Kiroid records with the install.
	 *
	 * @return array
	 */
	public function versions() {
		return array(
			'plugin'      => KIROID_TRY_ON_VERSION,
			'wordpress'   => get_bloginfo( 'version' ),
			'woocommerce' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'php'         => PHP_VERSION,
		);
	}

	/**
	 * Kiroid's API address for a path.
	 *
	 * @param string $path Path starting with /.
	 * @return string
	 */
	public static function api_url( $path ) {
		return untrailingslashit( KIROID_TRY_ON_API_URL ) . $path;
	}

	/**
	 * Connects with a code from Kiroid.
	 *
	 * @param string $code The code, as pasted.
	 * @return true|\WP_Error
	 */
	public function connect( $code ) {
		$code = trim( (string) $code );
		if ( '' === $code ) {
			return new \WP_Error( 'kiroid_no_code', __( 'Paste the connect code Kiroid sent you.', 'kiroid-virtual-try-on' ) );
		}
		$challenge = wp_generate_password( 48, false, false );
		set_transient( self::CHALLENGE, $challenge, 10 * MINUTE_IN_SECONDS );

		$response = wp_remote_post(
			self::api_url( '/api/merchants/connect' ),
			array(
				'timeout' => 30,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'         => $code,
						'siteUrl'      => home_url( '/' ),
						'restUrl'      => rest_url(),
						'challengeUrl' => rest_url( self::REST_NAMESPACE . '/challenge' ),
						'challenge'    => $challenge,
						'platform'     => 'woocommerce',
						'versions'     => $this->versions(),
					)
				),
			)
		);
		delete_transient( self::CHALLENGE );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'kiroid_unreachable', __( 'This site couldn\'t reach Kiroid. Check that it can make outgoing HTTPS requests, then try again.', 'kiroid-virtual-try-on' ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 !== $status || ! is_array( $body ) || empty( $body['siteSecret'] ) ) {
			$message = is_array( $body ) && ! empty( $body['message'] ) && is_string( $body['message'] )
				? $body['message']
				: __( 'Kiroid couldn\'t connect this site. Try again, or ask Kiroid for help.', 'kiroid-virtual-try-on' );
			return new \WP_Error( 'kiroid_refused', $message );
		}

		update_option( self::SECRET_OPTION, (string) $body['siteSecret'], false );
		update_option(
			self::OPTION,
			array(
				'merchant_id'   => sanitize_key( $body['merchantId'] ),
				'merchant_name' => sanitize_text_field( $body['merchantName'] ),
				'install_id'    => sanitize_text_field( $body['installId'] ),
				'connected_at'  => time(),
				'status'        => 'connected',
			),
			false
		);
		delete_option( self::NOTICE );
		return true;
	}

	/**
	 * The headers that sign a call to Kiroid (plan D2).
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path on Kiroid, e.g. /api/merchants/ping.
	 * @param string $body   The exact body sent.
	 * @param int    $time   Unix time (for tests).
	 * @return array
	 */
	public function signed_headers( $method, $path, $body, $time = null ) {
		$connection = $this->get();
		$secret     = (string) get_option( self::SECRET_OPTION );
		$timestamp  = (string) ( null === $time ? time() : $time );
		$base       = strtoupper( $method ) . "\n" . $path . "\n" . $timestamp . "\n" . hash( 'sha256', $body );
		return array(
			'Content-Type'       => 'application/json',
			'X-Kiroid-Install'   => $connection ? $connection['install_id'] : '',
			'X-Kiroid-Timestamp' => $timestamp,
			'X-Kiroid-Signature' => hash_hmac( 'sha256', $base, $secret ),
		);
	}

	/**
	 * A signed POST to Kiroid.
	 *
	 * @param string $path Path on Kiroid.
	 * @param array  $data JSON body.
	 * @return array|\WP_Error Decoded answer, with its HTTP status as _status.
	 */
	private function signed_post( $path, $data ) {
		$body     = wp_json_encode( (object) $data );
		$response = wp_remote_post(
			self::api_url( $path ),
			array(
				'timeout' => 15,
				'headers' => $this->signed_headers( 'POST', $path, $body ),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$answer            = json_decode( wp_remote_retrieve_body( $response ), true );
		$answer            = is_array( $answer ) ? $answer : array();
		$answer['_status'] = (int) wp_remote_retrieve_response_code( $response );
		return $answer;
	}

	/**
	 * Tells Kiroid the site is alive, and learns whether it's still connected
	 * (plan D17). Removed by Kiroid: the site forgets the connection and the
	 * settings page says so.
	 *
	 * @return string|\WP_Error 'connected', 'paused' or 'removed'.
	 */
	public function ping() {
		if ( ! $this->is_connected() ) {
			return 'removed';
		}
		$answer = $this->signed_post( '/api/merchants/ping', array( 'versions' => $this->versions() ) );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$status = isset( $answer['status'] ) ? $answer['status'] : '';
		if ( 200 === $answer['_status'] && 'removed' === $status ) {
			$this->forget();
			update_option( self::NOTICE, 1, false );
			return 'removed';
		}
		if ( 200 === $answer['_status'] && in_array( $status, array( 'connected', 'paused' ), true ) ) {
			$connection           = $this->get();
			$connection['status'] = $status;
			if ( ! empty( $answer['merchantName'] ) ) {
				$connection['merchant_name'] = sanitize_text_field( $answer['merchantName'] );
			}
			update_option( self::OPTION, $connection, false );
			return $status;
		}
		return new \WP_Error( 'kiroid_ping_failed', __( 'Kiroid didn\'t confirm the connection.', 'kiroid-virtual-try-on' ) );
	}

	/**
	 * Disconnects: tells Kiroid (signed), then forgets the connection even if
	 * Kiroid can't be reached.
	 *
	 * @return true
	 */
	public function disconnect() {
		if ( $this->is_connected() ) {
			$this->signed_post( '/api/merchants/disconnect', array() );
		}
		$this->forget();
		return true;
	}

	/**
	 * Forgets the connection and the mapped products.
	 */
	public function forget() {
		delete_option( self::OPTION );
		delete_option( self::SECRET_OPTION );
		delete_transient( Products::TRANSIENT );
		delete_option( Products::BACKUP_OPTION );
	}
}
