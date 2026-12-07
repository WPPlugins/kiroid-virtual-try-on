<?php
/**
 * Settings → Kiroid: connect with a code, the connection's status, and the
 * button's placement and colours. Only for users who manage WooCommerce.
 *
 * @package Kiroid\TryOn
 */

namespace Kiroid\TryOn;

defined( 'ABSPATH' ) || exit;

/**
 * The settings page.
 */
class Settings {

	const PAGE          = 'kiroid-try-on';
	const CAPABILITY    = 'manage_woocommerce';
	const PING_THROTTLE = 'kiroid_try_on_settings_ping';

	/**
	 * Connection to Kiroid.
	 *
	 * @var Connection
	 */
	private $connection;

	/**
	 * Mapped products.
	 *
	 * @var Products
	 */
	private $products;

	/**
	 * Settings.
	 *
	 * @param Connection $connection Connection to Kiroid.
	 * @param Products   $products   Mapped products.
	 */
	public function __construct( Connection $connection, Products $products ) {
		$this->connection = $connection;
		$this->products   = $products;
	}

	/**
	 * Hooks: the menu entry, the forms' handlers, the plugins list link.
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		foreach ( array( 'connect', 'disconnect', 'refresh', 'button' ) as $action ) {
			add_action( 'admin_post_kiroid_try_on_' . $action, array( $this, 'handle_' . $action ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( KIROID_TRY_ON_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Settings → Kiroid.
	 */
	public function menu() {
		add_options_page(
			__( 'Kiroid – Virtual Try-On', 'kiroid-virtual-try-on' ),
			__( 'Kiroid', 'kiroid-virtual-try-on' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * "Settings" next to Deactivate in the plugins list.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'kiroid-virtual-try-on' ) . '</a>' );
		return $links;
	}

	/**
	 * The page's address.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'options-general.php' ) );
	}

	/**
	 * Checks the user and the form's nonce.
	 *
	 * @param string $action The form's action.
	 */
	private function check( $action ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You can\'t change Kiroid\'s settings.', 'kiroid-virtual-try-on' ), 403 );
		}
		check_admin_referer( 'kiroid_try_on_' . $action );
	}

	/**
	 * Back to the page with a message.
	 *
	 * @param string $type    'success' or 'error'.
	 * @param string $message The message.
	 */
	private function done( $type, $message ) {
		set_transient(
			'kiroid_try_on_notice_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( self::url() );
		exit;
	}

	/**
	 * Connect.
	 */
	public function handle_connect() {
		$this->check( 'connect' );
		$code   = isset( $_POST['kiroid_code'] ) ? sanitize_text_field( wp_unslash( $_POST['kiroid_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in check()
		$result = $this->connection->connect( $code );
		if ( is_wp_error( $result ) ) {
			$this->done( 'error', $result->get_error_message() );
		}
		$count      = $this->products->refresh();
		$connection = $this->connection->get();
		$message    = sprintf(
			/* translators: %s: the merchant's name */
			__( 'Connected to Kiroid as %s.', 'kiroid-virtual-try-on' ),
			$connection['merchant_name']
		);
		if ( is_wp_error( $count ) ) {
			$message .= ' ' . $count->get_error_message();
		}
		$this->done( 'success', $message );
	}

	/**
	 * Disconnect.
	 */
	public function handle_disconnect() {
		$this->check( 'disconnect' );
		$this->connection->disconnect();
		$this->done( 'success', __( 'Disconnected from Kiroid. The button is gone from your products.', 'kiroid-virtual-try-on' ) );
	}

	/**
	 * Refresh products.
	 */
	public function handle_refresh() {
		$this->check( 'refresh' );
		$count = $this->products->refresh();
		if ( is_wp_error( $count ) ) {
			$this->done( 'error', $count->get_error_message() );
		}
		$this->done(
			'success',
			sprintf(
				/* translators: %d: how many products */
				_n( '%d product has the button.', '%d products have the button.', $count, 'kiroid-virtual-try-on' ),
				$count
			)
		);
	}

	/**
	 * The button's settings.
	 */
	public function handle_button() {
		$this->check( 'button' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in check()
		$settings = array(
			'auto'       => ! empty( $_POST['kiroid_auto'] ),
			'background' => isset( $_POST['kiroid_background'] ) ? (string) sanitize_hex_color( wp_unslash( $_POST['kiroid_background'] ) ) : '',
			'text'       => isset( $_POST['kiroid_text'] ) ? (string) sanitize_hex_color( wp_unslash( $_POST['kiroid_text'] ) ) : '',
		);
		// phpcs:enable
		update_option( Button::SETTINGS, $settings, true );
		$this->done( 'success', __( 'Button settings saved.', 'kiroid-virtual-try-on' ) );
	}

	/**
	 * The page.
	 */
	public function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		// Opening the page checks the connection with Kiroid (at most once a minute).
		if ( $this->connection->is_connected() && ! get_transient( self::PING_THROTTLE ) ) {
			set_transient( self::PING_THROTTLE, 1, MINUTE_IN_SECONDS );
			$this->connection->ping();
		}
		$notice = get_transient( 'kiroid_try_on_notice_' . get_current_user_id() );
		delete_transient( 'kiroid_try_on_notice_' . get_current_user_id() );
		$connection = $this->connection->get();
		$settings   = Button::settings();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Kiroid – Virtual Try-On', 'kiroid-virtual-try-on' ); ?></h1>

			<?php if ( is_array( $notice ) ) : ?>
				<div class="notice notice-<?php echo 'error' === $notice['type'] ? 'error' : 'success'; ?>" role="<?php echo 'error' === $notice['type'] ? 'alert' : 'status'; ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $connection && get_option( Connection::NOTICE ) ) : ?>
				<div class="notice notice-warning" role="status"><p><?php esc_html_e( 'Kiroid disconnected this site. Ask Kiroid for a new connect code to connect again.', 'kiroid-virtual-try-on' ); ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Connection', 'kiroid-virtual-try-on' ); ?></h2>
			<?php if ( $connection ) : ?>
				<?php $list = $this->products->get(); ?>
				<p>
					<?php
					printf(
						/* translators: %s: the merchant's name */
						esc_html__( 'Connected to Kiroid as %s.', 'kiroid-virtual-try-on' ),
						'<strong>' . esc_html( $connection['merchant_name'] ) . '</strong>'
					);
					?>
				</p>
				<?php if ( $this->connection->is_paused() ) : ?>
					<p><strong><?php esc_html_e( 'Kiroid has paused your fitting room, so the button is hidden. Contact Kiroid to turn it back on.', 'kiroid-virtual-try-on' ); ?></strong></p>
				<?php endif; ?>
				<p>
					<?php
					$count = count( $list['ids'] );
					printf(
						/* translators: %d: how many products */
						esc_html( _n( '%d product has the button.', '%d products have the button.', $count, 'kiroid-virtual-try-on' ) ),
						(int) $count
					);
					if ( $list['fetched_at'] ) {
						echo ' ';
						printf(
							/* translators: %s: how long ago, e.g. "5 mins" */
							esc_html__( 'Checked %s ago.', 'kiroid-virtual-try-on' ),
							esc_html( human_time_diff( (int) $list['fetched_at'] ) )
						);
					}
					?>
				</p>
				<p>
					<?php $this->button_form( 'refresh', __( 'Refresh products', 'kiroid-virtual-try-on' ), 'secondary' ); ?>
					<?php $this->button_form( 'disconnect', __( 'Disconnect', 'kiroid-virtual-try-on' ), 'secondary', __( 'Disconnect from Kiroid? The button goes from every product until you connect again with a new code.', 'kiroid-virtual-try-on' ) ); ?>
				</p>
			<?php else : ?>
				<p><?php esc_html_e( 'Kiroid gives you a connect code once your garments are ready. Paste it here to connect this site.', 'kiroid-virtual-try-on' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="kiroid_try_on_connect">
					<?php wp_nonce_field( 'kiroid_try_on_connect' ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="kiroid_code"><?php esc_html_e( 'Connect code', 'kiroid-virtual-try-on' ); ?></label></th>
							<td>
								<input name="kiroid_code" id="kiroid_code" type="text" class="regular-text code" autocomplete="off" spellcheck="false" required aria-describedby="kiroid_code_help" placeholder="KRD-XXXX-XXXX-…">
								<p class="description" id="kiroid_code_help"><?php esc_html_e( 'Each code connects one site and works for 7 days.', 'kiroid-virtual-try-on' ); ?></p>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Connect', 'kiroid-virtual-try-on' ) ); ?>
				</form>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Button', 'kiroid-virtual-try-on' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="kiroid_try_on_button">
				<?php wp_nonce_field( 'kiroid_try_on_button' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Placement', 'kiroid-virtual-try-on' ); ?></th>
						<td>
							<label><input type="checkbox" name="kiroid_auto" value="1" <?php checked( $settings['auto'] ); ?>> <?php esc_html_e( 'Add the button under Add to cart automatically', 'kiroid-virtual-try-on' ); ?></label>
							<p class="description">
								<?php
								printf(
									/* translators: %s: the shortcode */
									esc_html__( 'With a page builder, or to place it yourself, turn this off and use the shortcode %s.', 'kiroid-virtual-try-on' ),
									'<code>[kiroid_try_on]</code>'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="kiroid_background"><?php esc_html_e( 'Background colour', 'kiroid-virtual-try-on' ); ?></label></th>
						<td><input name="kiroid_background" id="kiroid_background" type="text" class="small-text code" value="<?php echo esc_attr( $settings['background'] ); ?>" placeholder="#0b1d4f" pattern="#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?" aria-describedby="kiroid_colour_help"></td>
					</tr>
					<tr>
						<th scope="row"><label for="kiroid_text"><?php esc_html_e( 'Text colour', 'kiroid-virtual-try-on' ); ?></label></th>
						<td>
							<input name="kiroid_text" id="kiroid_text" type="text" class="small-text code" value="<?php echo esc_attr( $settings['text'] ); ?>" placeholder="#ffffff" pattern="#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?" aria-describedby="kiroid_colour_help">
							<p class="description" id="kiroid_colour_help"><?php esc_html_e( 'Optional. Left empty, the button looks like your theme\'s other buttons.', 'kiroid-virtual-try-on' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save button settings', 'kiroid-virtual-try-on' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * A one-button form for an action.
	 *
	 * @param string $action  The action.
	 * @param string $label   The button's label.
	 * @param string $type    Button class.
	 * @param string $confirm A confirmation question, or ''.
	 */
	private function button_form( $action, $label, $type, $confirm = '' ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px"<?php echo $confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : ''; ?>>
			<input type="hidden" name="action" value="kiroid_try_on_<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( 'kiroid_try_on_' . $action ); ?>
			<?php submit_button( $label, $type, 'submit', false ); ?>
		</form>
		<?php
	}
}
