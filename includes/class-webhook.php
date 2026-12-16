<?php
/**
 * Stripe webhook endpoint: POST /wp-json/lean-subscriptions/v1/webhook
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Webhook {

	const EVENTS = [
		'checkout.session.completed',
		'invoice.paid',
		'invoice.payment_failed',
		'customer.subscription.updated',
		'customer.subscription.deleted',
	];

	public static function init(): void {
		add_action( 'rest_api_init', function () {
			register_rest_route( 'lean-subscriptions/v1', '/webhook', [
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'handle' ],
				'permission_callback' => '__return_true', // Authenticated by the Stripe signature.
			] );
		} );
	}

	public static function url(): string {
		return rest_url( 'lean-subscriptions/v1/webhook' );
	}

	public static function secret_option( ?string $mode = null ): string {
		return 'lsub_webhook_secret_' . ( $mode ?: LSUB_Stripe::mode() );
	}

	/** Register this site's endpoint in Stripe and store its signing secret. */
	public static function connect() {
		$mode = LSUB_Stripe::mode();
		$old  = get_option( 'lsub_webhook_id_' . $mode );
		if ( $old ) {
			LSUB_Stripe::request( 'DELETE', 'webhook_endpoints/' . $old );
		}
		$ep = LSUB_Stripe::post( 'webhook_endpoints', [
			'url'            => self::url(),
			'enabled_events' => self::EVENTS,
			'api_version'    => LSUB_Stripe::API_VERSION,
			'description'    => 'Lean Subscriptions (' . home_url() . ')',
		] );
		if ( is_wp_error( $ep ) ) {
			return $ep;
		}
		update_option( 'lsub_webhook_id_' . $mode, $ep['id'], false );
		update_option( self::secret_option( $mode ), $ep['secret'], false );
		return true;
	}

	public static function handle( WP_REST_Request $request ) {
		$payload = $request->get_body();
		$secret  = (string) get_option( self::secret_option() );
		if ( ! $secret || ! LSUB_Stripe::verify_signature( $payload, (string) $request->get_header( 'stripe-signature' ), $secret ) ) {
			return new WP_REST_Response( [ 'error' => 'invalid signature' ], 400 );
		}
		$event = json_decode( $payload, true );
		$obj   = $event['data']['object'] ?? [];
		try {
			self::dispatch( (string) ( $event['type'] ?? '' ), (array) $obj );
		} catch ( Throwable $e ) {
			wc_get_logger()->error( 'Webhook ' . ( $event['type'] ?? '' ) . ': ' . $e->getMessage(), [ 'source' => 'lean-subscriptions' ] );
			return new WP_REST_Response( [ 'error' => 'processing failed' ], 500 ); // Stripe retries.
		}
		return new WP_REST_Response( [ 'received' => true ], 200 );
	}

	public static function dispatch( string $type, array $obj ): void {
		switch ( $type ) {
			case 'checkout.session.completed':
				if ( 'subscription' === ( $obj['mode'] ?? '' ) && '1' === ( $obj['metadata']['lsub'] ?? '' ) ) {
					LSUB_Checkout::activate( $obj );
				}
				break;

			case 'invoice.paid':
				if ( 'subscription_cycle' === ( $obj['billing_reason'] ?? '' ) ) {
					LSUB_Checkout::renewal( $obj );
				}
				break;

			case 'invoice.payment_failed':
				$sub = LSUB_Subscription::find_by_stripe_id( (string) ( $obj['subscription'] ?? '' ) );
				if ( $sub && ! in_array( $sub->get_status(), [ 'cancelled', 'on-hold' ], true ) ) {
					$sub->update_status( 'on-hold', 'Renewal payment failed; Stripe will retry.' );
					do_action( 'lsub_subscription_payment_failed', $sub, $obj );
				}
				break;

			case 'customer.subscription.updated':
			case 'customer.subscription.deleted':
				$sub = LSUB_Subscription::find_by_stripe_id( (string) ( $obj['id'] ?? '' ) );
				if ( $sub ) {
					// Events can arrive out of order: apply Stripe's current state, not the event snapshot.
					$fresh = LSUB_Stripe::get( 'subscriptions/' . $sub->get_stripe_id() );
					LSUB_Checkout::sync( $sub, is_wp_error( $fresh ) ? $obj : $fresh );
				}
				break;
		}
	}
}
