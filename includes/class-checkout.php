<?php
/**
 * Sign-up through Stripe Checkout, activation, renewal orders and status sync.
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Checkout {

	const CREATED_VIA = 'lean-subscriptions';

	public static function init(): void {
		add_action( 'template_redirect', [ __CLASS__, 'route' ], 1 );
		// Paid subscription orders go straight to Completed (one set of emails, normal fulfilment).
		add_filter( 'woocommerce_payment_complete_order_status', function ( $status, $order_id, $order = null ) {
			$order = $order ?: wc_get_order( $order_id );
			return ( $order && self::CREATED_VIA === $order->get_created_via() ) ? 'completed' : $status;
		}, 20, 3 );
	}

	public static function route(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['lsub_subscribe'] ) ) {
			self::start( absint( $_GET['lsub_subscribe'] ), 'year' === sanitize_key( wp_unslash( $_GET['billing'] ?? '' ) ) ? 'year' : 'default' );
		}
		if ( isset( $_GET['lsub_return'] ) ) {
			self::finish( sanitize_text_field( wp_unslash( $_GET['lsub_return'] ) ) );
		}
		// phpcs:enable
	}

	protected static function fail( string $message, string $back = '' ): void {
		wc_add_notice( $message, 'error' );
		wp_safe_redirect( $back ?: wc_get_page_permalink( 'myaccount' ) );
		exit;
	}

	/** Create (or reuse) the Stripe Product + recurring Price for a WooCommerce product. */
	public static function stripe_price( WC_Product $product, string $billing = 'default' ) {
		$mode      = LSUB_Stripe::mode();
		$opt       = LSUB_Product::option( $product, $billing );
		$amount    = (int) round( $opt['amount'] * 100 );
		$currency  = strtolower( get_woocommerce_currency() );
		$period    = $opt['period'];
		$interval  = $opt['interval'];
		$sig       = implode( '|', [ $amount, $currency, $period, $interval ] );
		$cache_key = '_lsub_price_' . $mode . ( 'year' === $billing ? '_year' : '' );
		$cached    = (array) $product->get_meta( $cache_key );
		if ( ( $cached['sig'] ?? '' ) === $sig && ! empty( $cached['id'] ) ) {
			return $cached['id'];
		}
		$stripe_product = (string) $product->get_meta( '_lsub_stripe_product_' . $mode );
		if ( ! $stripe_product ) {
			$sp = LSUB_Stripe::post( 'products', [
				'name'     => $product->get_name(),
				'metadata' => [ 'wc_product_id' => $product->get_id(), 'site' => home_url() ],
			], 'lsub-prod-' . $mode . '-' . $product->get_id() . '-' . md5( home_url() ) );
			if ( is_wp_error( $sp ) ) {
				return $sp;
			}
			$stripe_product = $sp['id'];
			$product->update_meta_data( '_lsub_stripe_product_' . $mode, $stripe_product );
		}
		$price = LSUB_Stripe::post( 'prices', [
			'product'     => $stripe_product,
			'unit_amount' => $amount,
			'currency'    => $currency,
			'recurring'   => [ 'interval' => $period, 'interval_count' => $interval ],
			'metadata'    => [ 'wc_product_id' => $product->get_id() ],
		] );
		if ( is_wp_error( $price ) ) {
			return $price;
		}
		$product->update_meta_data( $cache_key, [ 'sig' => $sig, 'id' => $price['id'] ] );
		$product->save_meta_data();
		return $price['id'];
	}

	/** Send the visitor to Stripe Checkout for a subscription product. */
	protected static function start( int $product_id, string $billing = 'default' ): void {
		$product = wc_get_product( $product_id );
		$back    = wp_get_referer() ?: home_url( '/' );
		if ( ! $product || ! LSUB_Product::is_subscription( $product ) ) {
			self::fail( __( 'That subscription is not available.', 'lean-subscriptions' ), $back );
		}
		if ( 'publish' !== $product->get_status() && ! current_user_can( 'edit_post', $product_id ) ) {
			self::fail( __( 'That subscription is not available.', 'lean-subscriptions' ), $back );
		}
		$opt   = LSUB_Product::option( $product, $billing );
		$price = self::stripe_price( $product, $billing );
		if ( is_wp_error( $price ) ) {
			wc_get_logger()->error( 'Price: ' . $price->get_error_message(), [ 'source' => 'lean-subscriptions' ] );
			self::fail( __( 'Subscriptions are temporarily unavailable. Please try again shortly.', 'lean-subscriptions' ), $back );
		}

		// {CHECKOUT_SESSION_ID} must reach Stripe unencoded.
		$success = add_query_arg( 'lsub_return', 'SESSIONID', home_url( '/' ) );
		$success = str_replace( 'SESSIONID', '{CHECKOUT_SESSION_ID}', $success );

		$params = [
			'mode'                       => 'subscription',
			'line_items'                 => [ [ 'price' => $price, 'quantity' => 1 ] ],
			'success_url'                => $success,
			'cancel_url'                 => $back,
			'allow_promotion_codes'      => 'true',
			'billing_address_collection' => 'auto',
			'metadata'                   => [ 'lsub' => '1', 'wc_product_id' => $product_id, 'billing' => $billing ],
			'subscription_data'          => [ 'metadata' => [ 'lsub' => '1', 'wc_product_id' => $product_id, 'billing' => $billing, 'site' => home_url() ] ],
		];
		$term = (int) $opt['commitment'];
		if ( $term ) {
			/* translators: 1: billing frequency, 2: months */
			$params['custom_text']['submit']['message'] = sprintf( __( 'Billed %1$s with a %2$d-month minimum term. After that it continues until you cancel.', 'lean-subscriptions' ), 'month' === $opt['period'] && 1 === $opt['interval'] ? __( 'monthly', 'lean-subscriptions' ) : LSUB_Product::period_label( $opt['period'], $opt['interval'] ), $term );
			$params['subscription_data']['metadata']['commitment_months'] = $term;
		}
		$trial = (int) $product->get_meta( '_lsub_trial_days' );
		if ( $trial > 0 ) {
			$params['subscription_data']['trial_period_days'] = $trial;
		}
		$user = wp_get_current_user();
		if ( $user->ID ) {
			$params['client_reference_id'] = (string) $user->ID;
			$customer                      = (string) get_user_meta( $user->ID, '_lsub_stripe_customer_' . LSUB_Stripe::mode(), true );
			if ( $customer ) {
				$params['customer'] = $customer;
			} else {
				$params['customer_email'] = $user->user_email;
			}
		}
		$session = LSUB_Stripe::post( 'checkout/sessions', $params );
		if ( is_wp_error( $session ) ) {
			wc_get_logger()->error( 'Checkout session: ' . $session->get_error_message(), [ 'source' => 'lean-subscriptions' ] );
			self::fail( __( 'Could not start checkout. Please try again.', 'lean-subscriptions' ), $back );
		}
		wp_redirect( $session['url'] ); // phpcs:ignore WordPress.Security.SafeRedirect -- Stripe-hosted page.
		exit;
	}

	/** Customer returns from Stripe Checkout. */
	protected static function finish( string $session_id ): void {
		if ( ! preg_match( '/^cs_(test|live)_[A-Za-z0-9]+$/', $session_id ) ) {
			self::fail( __( 'Invalid checkout session.', 'lean-subscriptions' ) );
		}
		$session = LSUB_Stripe::get( 'checkout/sessions/' . $session_id, [ 'expand' => [ 'subscription' ] ] );
		if ( is_wp_error( $session ) || 'complete' !== ( $session['status'] ?? '' ) ) {
			self::fail( __( 'We could not confirm your payment yet. If you were charged, your subscription will appear in your account within a few minutes.', 'lean-subscriptions' ) );
		}
		$sub   = self::activate( $session );
		$order = $sub ? $sub->get_parent_order() : null;
		if ( $order ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}
		self::fail( __( 'Your payment was received. Your subscription is being set up.', 'lean-subscriptions' ) );
	}

	/**
	 * Create the WooCommerce order and subscription record from a completed Checkout Session.
	 * Safe to call more than once (return URL and webhook both call it).
	 */
	public static function activate( array $session ): ?LSUB_Subscription {
		$stripe_sub = $session['subscription'] ?? null;
		if ( is_string( $stripe_sub ) ) {
			$stripe_sub = LSUB_Stripe::get( 'subscriptions/' . $stripe_sub );
		}
		if ( ! is_array( $stripe_sub ) || is_wp_error( $stripe_sub ) || empty( $stripe_sub['id'] ) ) {
			return null;
		}
		$existing = LSUB_Subscription::find_by_stripe_id( $stripe_sub['id'] );
		if ( $existing ) {
			return $existing;
		}
		// Short lock so the return URL and the webhook don't both create it.
		$lock = 'lsub_lock_' . md5( $stripe_sub['id'] );
		if ( ! add_option( $lock, time(), '', 'no' ) ) {
			if ( (int) get_option( $lock ) > time() - 60 ) {
				sleep( 2 );
				return LSUB_Subscription::find_by_stripe_id( $stripe_sub['id'] );
			}
			update_option( $lock, time() );
		}

		$product_id = (int) ( $session['metadata']['wc_product_id'] ?? 0 );
		$product    = wc_get_product( $product_id );
		$details    = (array) ( $session['customer_details'] ?? [] );
		$email      = sanitize_email( $details['email'] ?? '' );
		if ( ! $product || ! $email ) {
			delete_option( $lock );
			return null;
		}
		$opt     = LSUB_Product::option( $product, (string) ( $session['metadata']['billing'] ?? 'default' ) );
		$user_id = self::customer_user( $email, (string) ( $details['name'] ?? '' ), (int) ( $session['client_reference_id'] ?? 0 ) );
		update_user_meta( $user_id, '_lsub_stripe_customer_' . LSUB_Stripe::mode(), (string) $session['customer'] );

		$order = self::create_order( $product, $user_id, $details, ( (int) $session['amount_total'] ) / 100, strtoupper( $session['currency'] ), (string) ( $stripe_sub['latest_invoice'] ?? $session['id'] ) );

		$sub = LSUB_Subscription::create( [
			'user_id'             => $user_id,
			'email'               => $email,
			'product_id'          => $product->get_id(),
			'product_name'        => $product->get_name(),
			'stripe_subscription' => $stripe_sub['id'],
			'stripe_customer'     => (string) $session['customer'],
			'mode'                => LSUB_Stripe::mode(),
			'parent_order'        => $order->get_id(),
			'orders'              => [ $order->get_id() ],
			'amount'              => (float) $opt['amount'],
			'currency'            => strtoupper( $session['currency'] ),
			'period'              => $opt['period'],
			'interval'            => $opt['interval'],
			'billing'             => (string) ( $session['metadata']['billing'] ?? 'default' ),
			'next_payment'        => LSUB_Stripe::period_end( $stripe_sub ),
			'commitment_end'      => $opt['commitment'] ? strtotime( '+' . (int) $opt['commitment'] . ' months', (int) ( $stripe_sub['billing_cycle_anchor'] ?? time() ) ) : 0,
			'status'              => '',
		] );
		$order->update_meta_data( '_lsub_subscription_id', $sub->get_id() );
		$order->save();
		$sub->update_status( 'active', 'Started via Stripe Checkout.' );

		// Completing the order runs the store's normal fulfilment (emails, licences, plans).
		$order->update_status( 'completed', __( 'Subscription started.', 'lean-subscriptions' ) );
		do_action( 'lsub_subscription_activated', $sub, $order );
		delete_option( $lock );
		return $sub;
	}

	protected static function customer_user( string $email, string $name, int $ref_user ): int {
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			return (int) $user->ID;
		}
		if ( $ref_user && get_userdata( $ref_user ) ) {
			return $ref_user;
		}
		$parts   = explode( ' ', trim( $name ), 2 );
		$user_id = wc_create_new_customer( $email, '', wp_generate_password( 20 ), [
			'first_name' => $parts[0] ?? '',
			'last_name'  => $parts[1] ?? '',
		] );
		return is_wp_error( $user_id ) ? 0 : (int) $user_id;
	}

	protected static function create_order( WC_Product $product, int $user_id, array $details, float $total, string $currency, string $txn, bool $renewal = false ): WC_Order {
		$order = wc_create_order( [ 'customer_id' => $user_id, 'created_via' => self::CREATED_VIA ] );
		$order->add_product( $product, 1, [ 'subtotal' => $total, 'total' => $total ] );
		$parts   = explode( ' ', trim( (string) ( $details['name'] ?? '' ) ), 2 );
		$address = (array) ( $details['address'] ?? [] );
		$order->set_address( [
			'first_name' => $parts[0] ?? '',
			'last_name'  => $parts[1] ?? '',
			'email'      => $details['email'] ?? '',
			'country'    => $address['country'] ?? '',
			'postcode'   => $address['postal_code'] ?? '',
			'city'       => $address['city'] ?? '',
			'address_1'  => $address['line1'] ?? '',
			'address_2'  => $address['line2'] ?? '',
			'state'      => $address['state'] ?? '',
		], 'billing' );
		$order->set_currency( $currency );
		$order->set_payment_method( 'lsub_stripe' );
		$order->set_payment_method_title( __( 'Card (Stripe subscription)', 'lean-subscriptions' ) );
		$order->set_total( $total );
		$order->update_meta_data( '_lsub_invoice', $txn );
		if ( $renewal ) {
			$order->update_meta_data( '_lsub_renewal', 'yes' );
		}
		$order->save();
		$order->payment_complete( $txn );
		return wc_get_order( $order->get_id() );
	}

	/** Paid renewal invoice → renewal order. Idempotent per invoice. */
	public static function renewal( array $invoice ): void {
		$sub = LSUB_Subscription::find_by_stripe_id( (string) ( $invoice['subscription'] ?? '' ) );
		if ( ! $sub ) {
			return;
		}
		$existing = wc_get_orders( [ 'limit' => 1, 'return' => 'ids', 'meta_key' => '_lsub_invoice', 'meta_value' => $invoice['id'] ] ); // phpcs:ignore WordPress.DB.SlowDBQuery
		if ( $existing ) {
			return;
		}
		$product = wc_get_product( $sub->get_product_id() );
		$parent  = $sub->get_parent_order();
		if ( ! $product || ! $parent ) {
			return;
		}
		$details = [
			'name'  => trim( $parent->get_billing_first_name() . ' ' . $parent->get_billing_last_name() ),
			'email' => $sub->get_billing_email(),
			'address' => [ 'country' => $parent->get_billing_country(), 'postal_code' => $parent->get_billing_postcode(), 'city' => $parent->get_billing_city(), 'line1' => $parent->get_billing_address_1(), 'line2' => $parent->get_billing_address_2(), 'state' => $parent->get_billing_state() ],
		];
		$order = self::create_order( $product, $sub->get_user_id(), $details, ( (int) $invoice['amount_paid'] ) / 100, strtoupper( $invoice['currency'] ), (string) $invoice['id'], true );
		$order->update_meta_data( '_lsub_subscription_id', $sub->get_id() );
		$order->save();
		$order->update_status( 'completed', __( 'Subscription renewal.', 'lean-subscriptions' ) );
		$sub->add_order( $order->get_id() );
		$end = (int) ( $invoice['lines']['data'][0]['period']['end'] ?? 0 );
		if ( $end ) {
			$sub->set( 'next_payment', $end );
		}
		$sub->add_note( 'Renewal paid, order #' . $order->get_id() . '.' );
		if ( 'on-hold' === $sub->get_status() ) {
			$sub->update_status( 'active', 'Payment recovered.' );
		}
		do_action( 'lsub_subscription_renewed', $sub, $order );
	}

	/** Apply a Stripe subscription object's state to our record. */
	public static function sync( LSUB_Subscription $sub, array $stripe ): void {
		$map = [
			'active'             => 'active',
			'trialing'           => 'active',
			'past_due'           => 'on-hold',
			'unpaid'             => 'on-hold',
			'paused'             => 'on-hold',
			'incomplete'         => 'on-hold',
			'canceled'           => 'cancelled',
			'incomplete_expired' => 'cancelled',
		];
		$status = $map[ $stripe['status'] ?? '' ] ?? $sub->get_status();
		// Cancelled is final in Stripe; never resurrect it from a stale payload.
		if ( 'cancelled' === $sub->get_status() ) {
			return;
		}
		if ( 'active' === $status && ( ! empty( $stripe['cancel_at_period_end'] ) || ! empty( $stripe['cancel_at'] ) ) ) {
			$status = 'pending-cancel';
			$sub->set( 'ends_at', (int) ( ( $stripe['cancel_at'] ?? 0 ) ?: LSUB_Stripe::period_end( $stripe ) ) );
		}
		$end = LSUB_Stripe::period_end( $stripe );
		if ( $end ) {
			$sub->set( 'next_payment', $end );
		}
		$sub->update_status( $status );
	}

	/**
	 * Customer-initiated cancellation: ends at the later of the current period end
	 * and the end of the minimum term. Returns the Stripe subscription or WP_Error.
	 */
	public static function request_cancel( LSUB_Subscription $sub ) {
		$term_end = (int) $sub->meta( 'commitment_end' );
		if ( $term_end > time() + HOUR_IN_SECONDS ) {
			return LSUB_Stripe::post( 'subscriptions/' . $sub->get_stripe_id(), [ 'cancel_at' => $term_end, 'proration_behavior' => 'none' ] );
		}
		return LSUB_Stripe::post( 'subscriptions/' . $sub->get_stripe_id(), [ 'cancel_at_period_end' => 'true' ] );
	}

	public static function undo_cancel( LSUB_Subscription $sub ) {
		$cur = LSUB_Stripe::get( 'subscriptions/' . $sub->get_stripe_id() );
		if ( is_wp_error( $cur ) ) {
			return $cur;
		}
		return LSUB_Stripe::post( 'subscriptions/' . $sub->get_stripe_id(), ! empty( $cur['cancel_at_period_end'] ) ? [ 'cancel_at_period_end' => 'false' ] : [ 'cancel_at' => '' ] );
	}

	/** Daily safety net in case a webhook was missed. */
	public static function daily_sync(): void {
		$ids = get_posts( [
			'post_type'   => LSUB_Subscription::POST_TYPE,
			'post_status' => 'any',
			'numberposts' => 200,
			'fields'      => 'ids',
			'meta_query'  => [ [ 'key' => '_lsub_status', 'value' => [ 'active', 'on-hold', 'pending-cancel' ], 'compare' => 'IN' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery
		] );
		foreach ( $ids as $id ) {
			$sub = new LSUB_Subscription( (int) $id );
			if ( $sub->meta( 'mode' ) !== LSUB_Stripe::mode() ) {
				continue;
			}
			$stripe = LSUB_Stripe::get( 'subscriptions/' . $sub->get_stripe_id(), [ 'expand' => [ 'latest_invoice' ] ] );
			if ( is_wp_error( $stripe ) ) {
				continue;
			}
			$inv = $stripe['latest_invoice'] ?? null;
			if ( is_array( $inv ) && 'paid' === ( $inv['status'] ?? '' ) && 'subscription_cycle' === ( $inv['billing_reason'] ?? '' ) ) {
				self::renewal( $inv );
			}
			self::sync( $sub, $stripe );
		}
	}
}
