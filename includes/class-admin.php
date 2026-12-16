<?php
/**
 * WooCommerce → Subscriptions admin screen: list, cancel, settings, webhook connect.
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Admin {

	public static function init(): void {
		add_action( 'admin_menu', function () {
			add_submenu_page( 'woocommerce', __( 'Subscriptions', 'lean-subscriptions' ), __( 'Subscriptions', 'lean-subscriptions' ), 'manage_woocommerce', 'lsub', [ __CLASS__, 'page' ] );
		}, 60 );
		add_action( 'admin_post_lsub_save', [ __CLASS__, 'save' ] );
		add_action( 'admin_post_lsub_connect', [ __CLASS__, 'connect' ] );
		add_action( 'admin_post_lsub_cancel', [ __CLASS__, 'cancel' ] );
		add_action( 'admin_notices', [ __CLASS__, 'notice' ] );
	}

	protected static function back( string $msg = '', string $type = 'success' ): void {
		wp_safe_redirect( add_query_arg( array_filter( [ 'page' => 'lsub', 'lsub_msg' => rawurlencode( $msg ), 'lsub_type' => $type ] ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['lsub_msg'] ) || 'lsub' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) {
			return;
		}
		$type = 'error' === sanitize_key( wp_unslash( $_GET['lsub_type'] ?? '' ) ) ? 'error' : 'success';
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['lsub_msg'] ) ) ) . '</p></div>';
		// phpcs:enable
	}

	public static function page(): void {
		$s      = LSUB_Stripe::settings();
		$mode   = LSUB_Stripe::mode();
		$hooked = (bool) get_option( LSUB_Webhook::secret_option() );
		$labels = LSUB_Subscription::statuses();
		$filter = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$args   = [ 'post_type' => LSUB_Subscription::POST_TYPE, 'post_status' => 'any', 'numberposts' => 200 ];
		if ( $filter ) {
			$args['meta_query'] = [ [ 'key' => '_lsub_status', 'value' => $filter ] ]; // phpcs:ignore WordPress.DB.SlowDBQuery
		}
		$subs = array_map( fn( $p ) => new LSUB_Subscription( $p->ID ), get_posts( $args ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Subscriptions', 'lean-subscriptions' ); ?></h1>
			<ul class="subsubsub">
				<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=lsub' ) ); ?>"<?php echo $filter ? '' : ' class="current"'; ?>><?php esc_html_e( 'All', 'lean-subscriptions' ); ?></a></li>
				<?php foreach ( $labels as $k => $l ) : ?>
					| <li><a href="<?php echo esc_url( admin_url( 'admin.php?page=lsub&status=' . $k ) ); ?>"<?php echo $filter === $k ? ' class="current"' : ''; ?>><?php echo esc_html( $l ); ?></a></li>
				<?php endforeach; ?>
			</ul>
			<table class="widefat striped" style="margin-top:12px">
				<thead><tr><th>#</th><th><?php esc_html_e( 'Customer', 'lean-subscriptions' ); ?></th><th><?php esc_html_e( 'Product', 'lean-subscriptions' ); ?></th><th><?php esc_html_e( 'Status', 'lean-subscriptions' ); ?></th><th><?php esc_html_e( 'Price', 'lean-subscriptions' ); ?></th><th><?php esc_html_e( 'Next payment', 'lean-subscriptions' ); ?></th><th><?php esc_html_e( 'Orders', 'lean-subscriptions' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $subs ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'No subscriptions yet.', 'lean-subscriptions' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $subs as $sub ) : ?>
					<tr>
						<td><?php echo (int) $sub->get_id(); ?><?php echo 'test' === $sub->meta( 'mode' ) ? ' <em>(test)</em>' : ''; ?></td>
						<td><?php echo esc_html( $sub->get_billing_email() ); ?></td>
						<td><?php echo esc_html( $sub->get_product_name() ); ?></td>
						<td><?php echo esc_html( $labels[ $sub->get_status() ] ?? $sub->get_status() ); ?></td>
						<td><?php echo wp_kses_post( $sub->get_recurring_total_html() ); ?></td>
						<td><?php echo $sub->get_next_payment() && 'cancelled' !== $sub->get_status() ? esc_html( date_i18n( wc_date_format(), $sub->get_next_payment() ) ) : '&ndash;'; ?></td>
						<td><?php echo implode( ', ', array_map( fn( $id ) => '<a href="' . esc_url( admin_url( 'post.php?post=' . $id . '&action=edit' ) ) . '">#' . (int) $id . '</a>', $sub->get_order_ids() ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
						<td>
							<?php if ( 'cancelled' !== $sub->get_status() ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Cancel this subscription immediately in Stripe?', 'lean-subscriptions' ) ); ?>')">
									<?php wp_nonce_field( 'lsub_cancel_' . $sub->get_id() ); ?>
									<input type="hidden" name="action" value="lsub_cancel"><input type="hidden" name="sub" value="<?php echo (int) $sub->get_id(); ?>">
									<button class="button-link-delete"><?php esc_html_e( 'Cancel now', 'lean-subscriptions' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2 style="margin-top:32px"><?php esc_html_e( 'Settings', 'lean-subscriptions' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'lsub_save' ); ?>
				<input type="hidden" name="action" value="lsub_save">
				<table class="form-table">
					<tr><th><?php esc_html_e( 'Mode', 'lean-subscriptions' ); ?></th><td>
						<label><input type="radio" name="mode" value="live" <?php checked( 'live', $mode ); ?>> <?php esc_html_e( 'Live', 'lean-subscriptions' ); ?></label> &nbsp;
						<label><input type="radio" name="mode" value="test" <?php checked( 'test', $mode ); ?>> <?php esc_html_e( 'Test', 'lean-subscriptions' ); ?></label>
					</td></tr>
					<tr><th><?php esc_html_e( 'Live secret key', 'lean-subscriptions' ); ?></th><td>
						<input type="password" name="live_secret" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $s['live_secret'] ? esc_attr__( 'Saved — leave blank to keep', 'lean-subscriptions' ) : esc_attr__( 'Blank = use the WooCommerce Stripe gateway key', 'lean-subscriptions' ); ?>">
						<p class="description"><?php echo LSUB_Stripe::secret( 'live' ) ? esc_html__( 'A live key is available.', 'lean-subscriptions' ) : esc_html__( 'No live key found.', 'lean-subscriptions' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'Test secret key', 'lean-subscriptions' ); ?></th><td>
						<input type="password" name="test_secret" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $s['test_secret'] ? esc_attr__( 'Saved — leave blank to keep', 'lean-subscriptions' ) : 'sk_test_…'; ?>">
						<p class="description"><?php echo LSUB_Stripe::secret( 'test' ) ? esc_html__( 'A test key is available.', 'lean-subscriptions' ) : esc_html__( 'No test key found.', 'lean-subscriptions' ); ?></p>
					</td></tr>
				</table>
				<?php submit_button( __( 'Save settings', 'lean-subscriptions' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Stripe webhook', 'lean-subscriptions' ); ?> (<?php echo esc_html( $mode ); ?>)</h2>
			<p><?php echo $hooked ? '✅ ' . esc_html__( 'Connected. Renewals, failed payments and cancellations sync automatically.', 'lean-subscriptions' ) : '⚠️ ' . esc_html__( 'Not connected. Connect it so renewals create orders automatically.', 'lean-subscriptions' ); ?><br><code><?php echo esc_html( LSUB_Webhook::url() ); ?></code></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'lsub_connect' ); ?>
				<input type="hidden" name="action" value="lsub_connect">
				<?php submit_button( $hooked ? __( 'Reconnect webhook', 'lean-subscriptions' ) : __( 'Connect webhook', 'lean-subscriptions' ), 'secondary' ); ?>
			</form>
			<p class="description"><?php esc_html_e( 'For “Update card” to work, save your Customer portal settings once in the Stripe Dashboard (Settings → Billing → Customer portal).', 'lean-subscriptions' ); ?></p>

			<?php $help = 'https://expertwebdeveloper.com/contact/?utm_source=lean-subscriptions&utm_medium=plugin&utm_campaign=settings'; ?>
			<div style="margin-top:32px;max-width:760px;padding:18px 20px;background:#fff;border:1px solid #c3c4c7;border-radius:6px">
				<h2 style="margin:0 0 6px"><?php esc_html_e( 'Want this set up for you?', 'lean-subscriptions' ); ?></h2>
				<p style="margin:0 0 12px"><?php esc_html_e( 'Lean Subscriptions is built and maintained by Expert Web Developer. I can connect Stripe, create your plans, test a full renewal before you go live, move subscribers over from another plugin, or build custom features such as plan switching, member areas or licence keys.', 'lean-subscriptions' ); ?></p>
				<p style="margin:0">
					<a class="button button-primary" href="<?php echo esc_url( $help ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Ask about setup or custom work', 'lean-subscriptions' ); ?></a>
					&nbsp; <a href="<?php echo esc_url( 'https://expertwebdeveloper.com/lean-subscriptions/?utm_source=lean-subscriptions&utm_medium=plugin&utm_campaign=docs' ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Read the documentation', 'lean-subscriptions' ); ?></a>
				</p>
			</div>
		</div>
		<?php
	}

	public static function save(): void {
		check_admin_referer( 'lsub_save' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden' );
		}
		$s         = LSUB_Stripe::settings();
		$s['mode'] = 'test' === sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) ) ? 'test' : 'live';
		foreach ( [ 'live_secret' => 'sk_live_', 'test_secret' => 'sk_test_' ] as $k => $prefix ) {
			$v = trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) ) );
			if ( '' === $v ) {
				continue;
			}
			if ( 0 !== strpos( $v, $prefix ) && 0 !== strpos( $v, str_replace( 'sk_', 'rk_', $prefix ) ) ) {
				self::back( sprintf( 'That does not look like a %s key.', $prefix . '…' ), 'error' );
			}
			$s[ $k ] = $v;
		}
		update_option( 'lsub_settings', $s, false );
		self::back( __( 'Settings saved.', 'lean-subscriptions' ) );
	}

	public static function connect(): void {
		check_admin_referer( 'lsub_connect' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden' );
		}
		$r = LSUB_Webhook::connect();
		is_wp_error( $r ) ? self::back( $r->get_error_message(), 'error' ) : self::back( __( 'Webhook connected.', 'lean-subscriptions' ) );
	}

	public static function cancel(): void {
		$id = absint( $_POST['sub'] ?? 0 );
		check_admin_referer( 'lsub_cancel_' . $id );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden' );
		}
		$sub = LSUB_Subscription::get( $id );
		if ( ! $sub ) {
			self::back( 'Not found.', 'error' );
		}
		$r = LSUB_Stripe::request( 'DELETE', 'subscriptions/' . $sub->get_stripe_id() );
		if ( is_wp_error( $r ) ) {
			self::back( $r->get_error_message(), 'error' );
		}
		LSUB_Checkout::sync( $sub, $r );
		$sub->add_note( 'Cancelled by ' . wp_get_current_user()->user_login . '.' );
		self::back( __( 'Subscription cancelled.', 'lean-subscriptions' ) );
	}
}
