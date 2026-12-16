<?php
/**
 * My Account → Subscriptions: list, cancel, resume, update card.
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Account {

	public static function init(): void {
		add_action( 'init', function () {
			add_rewrite_endpoint( 'subscriptions', EP_ROOT | EP_PAGES );
		} );
		add_filter( 'woocommerce_get_query_vars', function ( $vars ) {
			$vars['subscriptions'] = 'subscriptions';
			return $vars;
		} );
		add_filter( 'woocommerce_account_menu_items', [ __CLASS__, 'menu' ] );
		add_filter( 'woocommerce_endpoint_subscriptions_title', fn() => __( 'Subscriptions', 'lean-subscriptions' ) );
		add_action( 'woocommerce_account_subscriptions_endpoint', [ __CLASS__, 'render' ] );
		add_action( 'template_redirect', [ __CLASS__, 'actions' ] );
	}

	public static function menu( array $items ): array {
		$out = [];
		foreach ( $items as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'orders' === $key ) {
				$out['subscriptions'] = __( 'Subscriptions', 'lean-subscriptions' );
			}
		}
		if ( ! isset( $out['subscriptions'] ) ) {
			$out['subscriptions'] = __( 'Subscriptions', 'lean-subscriptions' );
		}
		return $out;
	}

	protected static function action_url( string $action, LSUB_Subscription $sub ): string {
		return wp_nonce_url( add_query_arg( [ 'lsub_action' => $action, 'sub' => $sub->get_id() ], wc_get_account_endpoint_url( 'subscriptions' ) ), 'lsub_' . $action . '_' . $sub->get_id() );
	}

	public static function render(): void {
		$subs = LSUB_Subscription::for_user( get_current_user_id() );
		if ( ! $subs ) {
			echo '<p>' . esc_html__( 'You have no subscriptions yet.', 'lean-subscriptions' ) . '</p>';
			return;
		}
		$labels = LSUB_Subscription::statuses();
		echo '<table class="woocommerce-orders-table shop_table shop_table_responsive lsub-table"><thead><tr>';
		foreach ( [ __( 'Subscription', 'lean-subscriptions' ), __( 'Status', 'lean-subscriptions' ), __( 'Price', 'lean-subscriptions' ), __( 'Next payment', 'lean-subscriptions' ), '' ] as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $subs as $sub ) {
			$status = $sub->get_status();
			$next   = $sub->get_next_payment();
			echo '<tr>';
			echo '<td data-title="' . esc_attr__( 'Subscription', 'lean-subscriptions' ) . '">#' . (int) $sub->get_id() . ' ' . esc_html( $sub->get_product_name() ) . '</td>';
			echo '<td data-title="' . esc_attr__( 'Status', 'lean-subscriptions' ) . '">' . esc_html( $labels[ $status ] ?? $status ) . '</td>';
			$term_end = (int) $sub->meta( 'commitment_end' );
			echo '<td data-title="' . esc_attr__( 'Price', 'lean-subscriptions' ) . '">' . wp_kses_post( $sub->get_recurring_total_html() );
			if ( $term_end > time() && 'cancelled' !== $status ) {
				/* translators: %s: date */
				echo '<br><small>' . esc_html( sprintf( __( 'Minimum term until %s', 'lean-subscriptions' ), date_i18n( wc_date_format(), $term_end ) ) ) . '</small>';
			}
			echo '</td>';
			echo '<td data-title="' . esc_attr__( 'Next payment', 'lean-subscriptions' ) . '">';
			if ( 'cancelled' === $status ) {
				echo '&ndash;';
			} elseif ( 'pending-cancel' === $status ) {
				$ends = (int) $sub->meta( 'ends_at' ) ?: $next;
				/* translators: %s: date the subscription ends */
				echo esc_html( sprintf( __( 'Ends %s', 'lean-subscriptions' ), $ends ? date_i18n( wc_date_format(), $ends ) : '' ) );
			} else {
				echo esc_html( $next ? date_i18n( wc_date_format(), $next ) : '' );
			}
			echo '</td><td class="lsub-actions">';
			if ( in_array( $status, [ 'active', 'on-hold' ], true ) ) {
				echo '<a class="button" href="' . esc_url( self::action_url( 'card', $sub ) ) . '">' . esc_html__( 'Update card', 'lean-subscriptions' ) . '</a> ';
			}
			if ( 'active' === $status || 'on-hold' === $status ) {
				echo '<a class="button" href="' . esc_url( self::action_url( 'cancel', $sub ) ) . '" onclick="return confirm(\'' . esc_js( __( 'Cancel this plan? If you are within the minimum term, billing continues until the term ends.', 'lean-subscriptions' ) ) . '\')">' . esc_html__( 'Cancel', 'lean-subscriptions' ) . '</a>';
			} elseif ( 'pending-cancel' === $status ) {
				echo '<a class="button" href="' . esc_url( self::action_url( 'resume', $sub ) ) . '">' . esc_html__( 'Resume', 'lean-subscriptions' ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified below, once the action and subscription are known.
		if ( empty( $_GET['lsub_action'] ) || empty( $_GET['sub'] ) || ! is_user_logged_in() ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_GET['lsub_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified below.
		$sub    = LSUB_Subscription::get( absint( $_GET['sub'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified on the next line.
		$back   = wc_get_account_endpoint_url( 'subscriptions' );
		if ( ! $sub || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ?? '' ) ), 'lsub_' . $action . '_' . $sub->get_id() ) ) {
			return;
		}
		if ( $sub->get_user_id() !== get_current_user_id() && ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		switch ( $action ) {
			case 'cancel':
				$r = LSUB_Checkout::request_cancel( $sub );
				if ( is_wp_error( $r ) ) {
					wc_add_notice( $r->get_error_message(), 'error' );
				} else {
					LSUB_Checkout::sync( $sub, $r );
					/* translators: %s: date */
					wc_add_notice( sprintf( __( 'Cancellation confirmed. Your plan stays active and is billed until %s, then ends.', 'lean-subscriptions' ), date_i18n( wc_date_format(), (int) $sub->meta( 'ends_at' ) ) ) );
				}
				break;
			case 'resume':
				$r = LSUB_Checkout::undo_cancel( $sub );
				if ( is_wp_error( $r ) ) {
					wc_add_notice( $r->get_error_message(), 'error' );
				} else {
					LSUB_Checkout::sync( $sub, $r );
					wc_add_notice( __( 'Your subscription will continue.', 'lean-subscriptions' ) );
				}
				break;
			case 'card':
				$portal = LSUB_Stripe::post( 'billing_portal/sessions', [ 'customer' => (string) $sub->meta( 'stripe_customer' ), 'return_url' => $back ] );
				if ( ! is_wp_error( $portal ) ) {
					wp_redirect( $portal['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- Stripe-hosted page.
					exit;
				}
				wc_get_logger()->error( 'Billing portal: ' . $portal->get_error_message(), [ 'source' => 'lean-subscriptions' ] );
				wc_add_notice( __( 'Card updates are unavailable right now. Please contact us.', 'lean-subscriptions' ), 'error' );
				break;
		}
		wp_safe_redirect( $back );
		exit;
	}
}
