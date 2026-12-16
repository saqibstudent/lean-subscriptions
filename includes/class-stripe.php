<?php
/**
 * Minimal Stripe API client.
 *
 * Keys: the plugin's own settings first, then the WooCommerce Stripe gateway's keys.
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Stripe {

	/** API version pinned so response shapes stay stable. */
	const API_VERSION = '2024-06-20';

	public static function settings(): array {
		return wp_parse_args( (array) get_option( 'lsub_settings', [] ), [
			'mode'        => 'live',
			'live_secret' => '',
			'test_secret' => '',
		] );
	}

	public static function mode(): string {
		return 'test' === self::settings()['mode'] ? 'test' : 'live';
	}

	public static function secret( ?string $mode = null ): string {
		$mode = $mode ?: self::mode();
		$own  = self::settings()[ $mode . '_secret' ];
		if ( $own ) {
			return $own;
		}
		$gw = (array) get_option( 'woocommerce_stripe_settings', [] );
		return (string) ( 'test' === $mode ? ( $gw['test_secret_key'] ?? '' ) : ( $gw['secret_key'] ?? '' ) );
	}

	public static function is_configured(): bool {
		return '' !== self::secret();
	}

	/**
	 * @return array|WP_Error Decoded Stripe object or error.
	 */
	public static function request( string $method, string $path, array $params = [], string $idempotency_key = '' ) {
		$secret = self::secret();
		if ( ! $secret ) {
			return new WP_Error( 'lsub_no_key', __( 'Stripe is not configured.', 'lean-subscriptions' ) );
		}
		$url     = 'https://api.stripe.com/v1/' . ltrim( $path, '/' );
		$headers = [
			'Authorization'  => 'Bearer ' . $secret,
			'Stripe-Version' => self::API_VERSION,
		];
		if ( $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$args = [ 'method' => $method, 'headers' => $headers, 'timeout' => 45 ];
		if ( 'GET' === $method ) {
			if ( $params ) {
				$url .= '?' . http_build_query( $params );
			}
		} else {
			$args['body'] = http_build_query( $params );
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$code = wp_remote_retrieve_response_code( $res );
		if ( $code >= 400 || ! is_array( $body ) ) {
			$msg = $body['error']['message'] ?? ( 'Stripe HTTP ' . $code );
			return new WP_Error( 'lsub_stripe', $msg, [ 'status' => $code ] );
		}
		return $body;
	}

	public static function get( string $path, array $params = [] ) {
		return self::request( 'GET', $path, $params );
	}

	public static function post( string $path, array $params = [], string $idempotency_key = '' ) {
		return self::request( 'POST', $path, $params, $idempotency_key );
	}

	/** Period end of a Stripe subscription (field moved to items in newer API versions). */
	public static function period_end( array $sub ): int {
		return (int) ( $sub['current_period_end'] ?? ( $sub['items']['data'][0]['current_period_end'] ?? 0 ) );
	}

	/** Verify a webhook signature header against a signing secret. */
	public static function verify_signature( string $payload, string $header, string $secret, int $tolerance = 300 ): bool {
		$t  = 0;
		$v1 = [];
		foreach ( explode( ',', $header ) as $part ) {
			$kv = explode( '=', trim( $part ), 2 );
			if ( 2 !== count( $kv ) ) {
				continue;
			}
			if ( 't' === $kv[0] ) {
				$t = (int) $kv[1];
			} elseif ( 'v1' === $kv[0] ) {
				$v1[] = $kv[1];
			}
		}
		if ( ! $t || ! $v1 || abs( time() - $t ) > $tolerance ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $t . '.' . $payload, $secret );
		foreach ( $v1 as $sig ) {
			if ( hash_equals( $expected, $sig ) ) {
				return true;
			}
		}
		return false;
	}
}
