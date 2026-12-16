<?php
/**
 * End-to-end test in Stripe TEST mode using a test clock.
 * Run: LSUB_E2E_PRODUCT=<subscription product ID> wp eval-file e2e-testclock.php <step> [month|year] --user=1
 *   step "start":  connect webhook, create clock+customer+subscription, activate locally
 *   step "advance": advance clock ~1 month (Stripe sends invoice.paid to the webhook)
 *   step "check":  print subscription record and orders
 *   step "cleanup": cancel, delete test user/orders/records and the clock
 */
if ( 'test' !== LSUB_Stripe::mode() ) {
	WP_CLI::error( 'Not in test mode — refusing.' );
}
$step  = $args[0] ?? 'check';
$state = (array) get_option( 'lsub_e2e_state', [] );
$email = 'lsub-e2e@example.com';

function e2e_ok( $r, $what ) {
	if ( is_wp_error( $r ) ) {
		WP_CLI::error( $what . ': ' . $r->get_error_message() );
	}
	return $r;
}

if ( 'start' === $step ) {
	if ( ! get_option( LSUB_Webhook::secret_option() ) ) {
		e2e_ok( LSUB_Webhook::connect(), 'webhook' );
		WP_CLI::log( 'webhook connected (test)' );
	}
	$product = wc_get_product( absint( getenv( 'LSUB_E2E_PRODUCT' ) ) );
	if ( ! $product ) {
		WP_CLI::error( 'Set LSUB_E2E_PRODUCT to the ID of a subscription product.' );
	}
	$billing = $args[1] ?? 'default';
	$price   = e2e_ok( LSUB_Checkout::stripe_price( $product, $billing ), 'price' );
	$clock   = e2e_ok( LSUB_Stripe::post( 'test_helpers/test_clocks', [ 'frozen_time' => time(), 'name' => 'lsub e2e' ] ), 'clock' );
	$cust    = e2e_ok( LSUB_Stripe::post( 'customers', [ 'email' => $email, 'name' => 'E2E Test', 'test_clock' => $clock['id'], 'payment_method' => 'pm_card_visa', 'invoice_settings' => [ 'default_payment_method' => 'pm_card_visa' ] ] ), 'customer' );
	$sub     = e2e_ok( LSUB_Stripe::post( 'subscriptions', [ 'customer' => $cust['id'], 'items' => [ [ 'price' => $price ] ], 'metadata' => [ 'lsub' => '1', 'wc_product_id' => $product->get_id() ] ] ), 'subscription' );
	WP_CLI::log( "stripe sub {$sub['id']} status {$sub['status']}" );
	// Same shape as a completed Checkout Session.
	$session = [
		'id'               => 'cs_test_e2e',
		'subscription'     => $sub['id'],
		'customer'         => $cust['id'],
		'customer_details' => [ 'email' => $email, 'name' => 'E2E Test', 'address' => [ 'country' => 'GB' ] ],
		'metadata'         => [ 'lsub' => '1', 'wc_product_id' => (string) $product->get_id(), 'billing' => $billing ],
		'amount_total'     => (int) round( LSUB_Product::option( $product, $billing )['amount'] * 100 ),
		'currency'         => 'gbp',
	];
	$local = LSUB_Checkout::activate( $session );
	$again = LSUB_Checkout::activate( $session ); // Must not duplicate.
	update_option( 'lsub_e2e_state', [ 'clock' => $clock['id'], 'sub' => $sub['id'], 'local' => $local ? $local->get_id() : 0, 'frozen' => $clock['frozen_time'] ], false );
	WP_CLI::log( 'local sub ' . ( $local ? $local->get_id() : 'FAILED' ) . ' idempotent=' . ( $again && $local && $again->get_id() === $local->get_id() ? 'yes' : 'NO' ) );
}

if ( 'advance' === $step ) {
	$to = (int) $state['frozen'] + 32 * DAY_IN_SECONDS;
	e2e_ok( LSUB_Stripe::post( 'test_helpers/test_clocks/' . $state['clock'] . '/advance', [ 'frozen_time' => $to ] ), 'advance' );
	$state['frozen'] = $to;
	update_option( 'lsub_e2e_state', $state, false );
	WP_CLI::log( 'clock advancing to ' . gmdate( 'Y-m-d', $to ) );
}

if ( 'check' === $step || 'advance' === $step || 'start' === $step ) {
	$sub = LSUB_Subscription::get( (int) ( $state['local'] ?? get_option( 'lsub_e2e_state' )['local'] ?? 0 ) );
	if ( ! $sub ) {
		WP_CLI::log( 'no local sub' );
		return;
	}
	WP_CLI::log( sprintf( 'local #%d status=%s next=%s orders=%s user=%d', $sub->get_id(), $sub->get_status(), gmdate( 'Y-m-d', $sub->get_next_payment() ), implode( ',', $sub->get_order_ids() ), $sub->get_user_id() ) );
	foreach ( $sub->get_order_ids() as $oid ) {
		$o = wc_get_order( $oid );
		WP_CLI::log( sprintf( '  order #%d %s %s %s renewal=%s', $oid, $o->get_status(), $o->get_total(), $o->get_payment_method_title(), $o->get_meta( '_lsub_renewal' ) ?: 'no' ) );
	}
	foreach ( (array) $sub->meta( 'notes' ) as $n ) {
		WP_CLI::log( '  note: ' . $n['note'] );
	}
}

if ( 'cancel' === $step ) {
	$sub = LSUB_Subscription::get( (int) $state['local'] );
	WP_CLI::log( 'commitment_end: ' . ( $sub->meta( 'commitment_end' ) ? gmdate( 'Y-m-d', (int) $sub->meta( 'commitment_end' ) ) : 'none' ) );
	$r = e2e_ok( LSUB_Checkout::request_cancel( $sub ), 'cancel' );
	LSUB_Checkout::sync( $sub, $r );
	WP_CLI::log( 'after customer cancel: ' . $sub->get_status() . ' ends ' . gmdate( 'Y-m-d', (int) $sub->meta( 'ends_at' ) ) . ' (stripe cancel_at ' . ( $r['cancel_at'] ? gmdate( 'Y-m-d', $r['cancel_at'] ) : 'none' ) . ')' );
	$r = e2e_ok( LSUB_Checkout::undo_cancel( $sub ), 'resume' );
	LSUB_Checkout::sync( $sub, $r );
	WP_CLI::log( 'after resume: ' . $sub->get_status() . ' (stripe cancel_at ' . ( $r['cancel_at'] ? 'set' : 'none' ) . ')' );
	$r = e2e_ok( LSUB_Stripe::request( 'DELETE', 'subscriptions/' . $sub->get_stripe_id() ), 'cancel now' );
	LSUB_Checkout::sync( $sub, $r );
	WP_CLI::log( 'after admin cancel now: ' . $sub->get_status() );
}

if ( 'cleanup' === $step ) {
	$sub = LSUB_Subscription::get( (int) $state['local'] );
	if ( $sub ) {
		foreach ( $sub->get_order_ids() as $oid ) {
			$o = wc_get_order( $oid );
			if ( $o ) {
				$o->delete( true );
			}
		}
		$uid = $sub->get_user_id();
		wp_delete_post( $sub->get_id(), true );
		$u = get_userdata( $uid );
		if ( $u && $email === $u->user_email ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( $uid );
		}
	}
	if ( ! empty( $state['clock'] ) ) {
		LSUB_Stripe::request( 'DELETE', 'test_helpers/test_clocks/' . $state['clock'] );
	}
	delete_option( 'lsub_e2e_state' );
	WP_CLI::log( 'cleaned up' );
}
