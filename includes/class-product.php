<?php
/**
 * Subscription settings on products, price display and add-to-cart routing.
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Product {

	public static function init(): void {
		add_action( 'woocommerce_product_options_general_product_data', [ __CLASS__, 'fields' ] );
		add_action( 'woocommerce_process_product_meta', [ __CLASS__, 'save' ] );
		add_filter( 'woocommerce_get_price_html', [ __CLASS__, 'price_html' ], 20, 2 );
		add_filter( 'woocommerce_product_single_add_to_cart_text', [ __CLASS__, 'button_text' ], 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_text', [ __CLASS__, 'button_text' ], 20, 2 );
		add_filter( 'woocommerce_product_add_to_cart_url', [ __CLASS__, 'add_to_cart_url' ], 20, 2 );
		add_filter( 'woocommerce_product_supports', [ __CLASS__, 'no_ajax' ], 10, 3 );
		// Subscriptions are billed by Stripe Checkout, never through the cart.
		add_filter( 'woocommerce_add_to_cart_validation', [ __CLASS__, 'route_add_to_cart' ], 1, 2 );
		// Product page: show one Subscribe button per billing option instead of the cart form.
		add_action( 'woocommerce_simple_add_to_cart', [ __CLASS__, 'single_buttons' ], 1 );
		add_shortcode( 'lsub_subscribe', [ __CLASS__, 'shortcode' ] );
	}

	/**
	 * Billing options for a product: 'default' (the product's own period) and,
	 * when a yearly price is set, 'year'.
	 */
	public static function options( WC_Product $p ): array {
		$opts = [
			'default' => [
				'amount'     => (float) $p->get_price(),
				'period'     => self::period( $p ),
				'interval'   => self::interval( $p ),
				'commitment' => self::commitment( $p ),
			],
		];
		$yearly = (float) $p->get_meta( '_lsub_yearly_price' );
		if ( $yearly > 0 && 'year' !== self::period( $p ) ) {
			$opts['year'] = [ 'amount' => $yearly, 'period' => 'year', 'interval' => 1, 'commitment' => 0 ];
		}
		return $opts;
	}

	public static function option( WC_Product $p, string $key = 'default' ): array {
		$o = self::options( $p );
		return $o[ $key ] ?? $o['default'];
	}

	/** Percentage saved by paying yearly instead of 12 monthly payments (0 when not applicable). */
	public static function yearly_saving( WC_Product $p ): int {
		$o = self::options( $p );
		if ( empty( $o['year'] ) || 'month' !== $o['default']['period'] || 1 !== $o['default']['interval'] || $o['default']['amount'] <= 0 ) {
			return 0;
		}
		return max( 0, (int) round( ( 1 - $o['year']['amount'] / ( $o['default']['amount'] * 12 ) ) * 100 ) );
	}

	/** Subscribe buttons for every billing option of a product. */
	public static function buttons_html( WC_Product $p, string $only = '', string $label = '' ): string {
		$html = '<div class="lsub-options" style="display:flex;flex-wrap:wrap;gap:10px;margin:12px 0">';
		foreach ( self::options( $p ) as $key => $opt ) {
			if ( $only && $only !== $key && ! ( 'month' === $only && 'default' === $key ) ) {
				continue;
			}
			$text = $label ?: sprintf(
				/* translators: 1: price, 2: period label */
				__( 'Subscribe — %1$s %2$s', 'lean-subscriptions' ),
				wp_strip_all_tags( wc_price( $opt['amount'] ) ),
				self::period_label( $opt['period'], $opt['interval'] )
			);
			if ( 'year' === $key && self::yearly_saving( $p ) && ! $label ) {
				/* translators: %d: percent */
				$text .= ' · ' . sprintf( __( 'save %d%%', 'lean-subscriptions' ), self::yearly_saving( $p ) );
			}
			$html .= '<a class="button alt lsub-button lsub-button--' . esc_attr( $key ) . '" rel="nofollow" href="' . esc_url( self::subscribe_url( $p->get_id(), $key ) ) . '">' . esc_html( $text ) . '</a>';
		}
		$html .= '</div>';
		if ( self::commitment( $p ) && ( ! $only || 'year' !== $only ) ) {
			/* translators: %d: months */
			$html .= '<p class="lsub-note" style="font-size:.9em;opacity:.8">' . esc_html( sprintf( __( 'Monthly billing has a %d-month minimum term.', 'lean-subscriptions' ), self::commitment( $p ) ) ) . '</p>';
		}
		return $html;
	}

	public static function single_buttons(): void {
		global $product;
		if ( $product instanceof WC_Product && self::is_subscription( $product ) ) {
			remove_action( 'woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart', 30 );
			echo self::buttons_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside.
		} elseif ( ! has_action( 'woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart' ) ) {
			add_action( 'woocommerce_simple_add_to_cart', 'woocommerce_simple_add_to_cart', 30 );
		}
	}

	/** [lsub_subscribe product="123" billing="month|year" label="Start now"] */
	public static function shortcode( $atts ): string {
		$a = shortcode_atts( [ 'product' => 0, 'billing' => '', 'label' => '' ], $atts, 'lsub_subscribe' );
		$p = wc_get_product( absint( $a['product'] ) );
		if ( ! $p || ! self::is_subscription( $p ) ) {
			return '';
		}
		return self::buttons_html( $p, sanitize_key( $a['billing'] ), sanitize_text_field( $a['label'] ) );
	}

	public static function is_subscription( $product ): bool {
		$product = $product instanceof WC_Product ? $product : wc_get_product( $product );
		return $product && 'yes' === $product->get_meta( '_lsub_enabled' );
	}

	public static function period( WC_Product $p ): string {
		return in_array( $p->get_meta( '_lsub_period' ), [ 'day', 'week', 'month', 'year' ], true ) ? $p->get_meta( '_lsub_period' ) : 'month';
	}

	public static function interval( WC_Product $p ): int {
		return max( 1, min( 12, (int) ( $p->get_meta( '_lsub_interval' ) ?: 1 ) ) );
	}

	/** Minimum term in billing periods' months (0 = cancel any time). */
	public static function commitment( WC_Product $p ): int {
		return max( 0, min( 36, (int) $p->get_meta( '_lsub_commitment' ) ) );
	}

	public static function period_label( string $period, int $interval = 1 ): string {
		$names = [
			'day'   => [ __( 'day', 'lean-subscriptions' ), __( 'days', 'lean-subscriptions' ) ],
			'week'  => [ __( 'week', 'lean-subscriptions' ), __( 'weeks', 'lean-subscriptions' ) ],
			'month' => [ __( 'month', 'lean-subscriptions' ), __( 'months', 'lean-subscriptions' ) ],
			'year'  => [ __( 'year', 'lean-subscriptions' ), __( 'years', 'lean-subscriptions' ) ],
		];
		$n = $names[ $period ] ?? $names['month'];
		/* translators: %s: billing period */
		return $interval > 1 ? sprintf( __( 'every %1$d %2$s', 'lean-subscriptions' ), $interval, $n[1] ) : sprintf( __( '/ %s', 'lean-subscriptions' ), $n[0] );
	}

	public static function subscribe_url( int $product_id, string $billing = 'default' ): string {
		$args = [ 'lsub_subscribe' => $product_id ];
		if ( 'year' === $billing ) {
			$args['billing'] = 'year';
		}
		return add_query_arg( $args, home_url( '/' ) );
	}

	public static function fields(): void {
		global $product_object;
		echo '<div class="options_group show_if_simple">';
		woocommerce_wp_checkbox( [
			'id'          => '_lsub_enabled',
			'label'       => __( 'Subscription', 'lean-subscriptions' ),
			'description' => __( 'Bill this product on a recurring schedule through Stripe.', 'lean-subscriptions' ),
			'value'       => $product_object ? $product_object->get_meta( '_lsub_enabled' ) : '',
		] );
		woocommerce_wp_select( [
			'id'      => '_lsub_period',
			'label'   => __( 'Billing period', 'lean-subscriptions' ),
			'options' => [ 'month' => __( 'Month', 'lean-subscriptions' ), 'year' => __( 'Year', 'lean-subscriptions' ), 'week' => __( 'Week', 'lean-subscriptions' ), 'day' => __( 'Day', 'lean-subscriptions' ) ],
			'value'   => $product_object ? ( $product_object->get_meta( '_lsub_period' ) ?: 'month' ) : 'month',
		] );
		woocommerce_wp_text_input( [
			'id'                => '_lsub_interval',
			'label'             => __( 'Bill every', 'lean-subscriptions' ),
			'type'              => 'number',
			'custom_attributes' => [ 'min' => 1, 'max' => 12 ],
			'value'             => $product_object ? ( $product_object->get_meta( '_lsub_interval' ) ?: 1 ) : 1,
			'description'       => __( 'Number of periods between payments (1 = every period).', 'lean-subscriptions' ),
		] );
		woocommerce_wp_text_input( [
			'id'          => '_lsub_yearly_price',
			'label'       => __( 'Yearly price (optional)', 'lean-subscriptions' ) . ' (' . get_woocommerce_currency_symbol() . ')',
			'data_type'   => 'price',
			'value'       => $product_object ? $product_object->get_meta( '_lsub_yearly_price' ) : '',
			'description' => __( 'Also offer yearly billing at this price. Customers choose monthly or yearly. Leave blank for one option.', 'lean-subscriptions' ),
			'desc_tip'    => true,
		] );
		woocommerce_wp_text_input( [
			'id'                => '_lsub_commitment',
			'label'             => __( 'Minimum term (months)', 'lean-subscriptions' ),
			'type'              => 'number',
			'custom_attributes' => [ 'min' => 0, 'max' => 36 ],
			'value'             => $product_object ? (int) $product_object->get_meta( '_lsub_commitment' ) : 0,
			'description'       => __( '0 = cancel any time. Otherwise a cancellation takes effect when the minimum term ends; after that the plan continues until cancelled.', 'lean-subscriptions' ),
		] );
		woocommerce_wp_text_input( [
			'id'                => '_lsub_trial_days',
			'label'             => __( 'Free trial (days)', 'lean-subscriptions' ),
			'type'              => 'number',
			'custom_attributes' => [ 'min' => 0, 'max' => 730 ],
			'value'             => $product_object ? (int) $product_object->get_meta( '_lsub_trial_days' ) : 0,
		] );
		echo '</div>';
	}

	public static function save( int $product_id ): void {
		// Nonce is checked by WooCommerce before this action runs.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$p = wc_get_product( $product_id );
		if ( ! $p ) {
			return;
		}
		$p->update_meta_data( '_lsub_enabled', isset( $_POST['_lsub_enabled'] ) ? 'yes' : 'no' );
		$p->update_meta_data( '_lsub_period', sanitize_key( wp_unslash( $_POST['_lsub_period'] ?? 'month' ) ) );
		$p->update_meta_data( '_lsub_interval', max( 1, min( 12, absint( $_POST['_lsub_interval'] ?? 1 ) ) ) );
		$p->update_meta_data( '_lsub_yearly_price', wc_format_decimal( sanitize_text_field( wp_unslash( $_POST['_lsub_yearly_price'] ?? '' ) ) ) );
		$p->update_meta_data( '_lsub_commitment', min( 36, absint( $_POST['_lsub_commitment'] ?? 0 ) ) );
		$p->update_meta_data( '_lsub_trial_days', min( 730, absint( $_POST['_lsub_trial_days'] ?? 0 ) ) );
		$p->save_meta_data();
		// phpcs:enable
	}

	public static function price_html( $html, $product ) {
		if ( $html && self::is_subscription( $product ) ) {
			$html .= ' <span class="lsub-period">' . esc_html( self::period_label( self::period( $product ), self::interval( $product ) ) ) . '</span>';
			if ( self::commitment( $product ) ) {
				/* translators: %d: months */
				$html .= ' <span class="lsub-term">' . esc_html( sprintf( __( '(%d-month minimum term)', 'lean-subscriptions' ), self::commitment( $product ) ) ) . '</span>';
			}
			$opts = self::options( $product );
			if ( ! empty( $opts['year'] ) ) {
				/* translators: 1: yearly price */
				$html .= ' <span class="lsub-or">' . sprintf( esc_html__( 'or %1$s / year', 'lean-subscriptions' ), wc_price( $opts['year']['amount'] ) ) . '</span>';
			}
		}
		return $html;
	}

	public static function button_text( $text, $product ) {
		return self::is_subscription( $product ) ? __( 'Subscribe', 'lean-subscriptions' ) : $text;
	}

	public static function add_to_cart_url( $url, $product ) {
		return self::is_subscription( $product ) ? self::subscribe_url( $product->get_id() ) : $url;
	}

	public static function no_ajax( $supports, $feature, $product ) {
		return ( 'ajax_add_to_cart' === $feature && self::is_subscription( $product ) ) ? false : $supports;
	}

	public static function route_add_to_cart( $passed, $product_id ) {
		if ( ! self::is_subscription( (int) $product_id ) ) {
			return $passed;
		}
		if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			wc_add_notice( __( 'Subscriptions are started from the product page.', 'lean-subscriptions' ), 'error' );
			return false;
		}
		wp_safe_redirect( self::subscribe_url( (int) $product_id ) );
		exit;
	}
}
