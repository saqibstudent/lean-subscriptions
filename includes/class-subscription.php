<?php
/**
 * Subscription record (stored as a private custom post type).
 *
 * Statuses mirror WooCommerce Subscriptions: active, on-hold, pending-cancel, cancelled.
 * Compatible accessors (get_billing_email, get_items, get_id) let code written for
 * WC_Subscription objects work with these records.
 */

defined( 'ABSPATH' ) || exit;

class LSUB_Subscription {

	const POST_TYPE = 'lsub_subscription';

	/** @var int */
	protected $id;

	public static function register(): void {
		register_post_type( self::POST_TYPE, [
			'labels'          => [ 'name' => __( 'Subscriptions', 'lean-subscriptions' ) ],
			'public'          => false,
			'show_ui'         => false,
			'rewrite'         => false,
			'query_var'       => false,
			'supports'        => [ 'title' ],
			'capability_type' => 'post',
			'map_meta_cap'    => true,
		] );
	}

	public static function statuses(): array {
		return [
			'active'         => __( 'Active', 'lean-subscriptions' ),
			'on-hold'        => __( 'On hold (payment failed)', 'lean-subscriptions' ),
			'pending-cancel' => __( 'Pending cancellation', 'lean-subscriptions' ),
			'cancelled'      => __( 'Cancelled', 'lean-subscriptions' ),
		];
	}

	public function __construct( int $id ) {
		$this->id = $id;
	}

	public static function get( int $id ): ?self {
		$p = get_post( $id );
		return ( $p && self::POST_TYPE === $p->post_type ) ? new self( $id ) : null;
	}

	public static function find_by_stripe_id( string $stripe_id ): ?self {
		$ids = get_posts( [
			'post_type'   => self::POST_TYPE,
			'post_status' => 'any',
			'numberposts' => 1,
			'fields'      => 'ids',
			'meta_key'    => '_lsub_stripe_subscription', // phpcs:ignore WordPress.DB.SlowDBQuery
			'meta_value'  => $stripe_id, // phpcs:ignore WordPress.DB.SlowDBQuery
		] );
		return $ids ? new self( (int) $ids[0] ) : null;
	}

	/** @return self[] */
	public static function for_user( int $user_id ): array {
		$ids = get_posts( [
			'post_type'   => self::POST_TYPE,
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'author'      => $user_id,
		] );
		return array_map( fn( $id ) => new self( (int) $id ), $ids );
	}

	public static function create( array $data ): self {
		$id = wp_insert_post( [
			'post_type'   => self::POST_TYPE,
			'post_status' => 'publish',
			'post_author' => (int) $data['user_id'],
			'post_title'  => $data['email'],
		] );
		$sub = new self( (int) $id );
		foreach ( $data as $k => $v ) {
			update_post_meta( $id, '_lsub_' . $k, $v );
		}
		return $sub;
	}

	public function get_id(): int {
		return $this->id;
	}

	public function meta( string $key ) {
		return get_post_meta( $this->id, '_lsub_' . $key, true );
	}

	public function set( string $key, $value ): void {
		update_post_meta( $this->id, '_lsub_' . $key, $value );
	}

	public function get_status(): string {
		return (string) $this->meta( 'status' );
	}

	public function get_user_id(): int {
		return (int) get_post_field( 'post_author', $this->id );
	}

	public function get_billing_email(): string {
		return (string) $this->meta( 'email' );
	}

	public function get_product_id(): int {
		return (int) $this->meta( 'product_id' );
	}

	public function get_stripe_id(): string {
		return (string) $this->meta( 'stripe_subscription' );
	}

	public function get_parent_order(): ?WC_Order {
		$o = wc_get_order( (int) $this->meta( 'parent_order' ) );
		return $o ?: null;
	}

	/** Items of the parent order (same shape WC_Subscription::get_items() returns). */
	public function get_items(): array {
		$o = $this->get_parent_order();
		return $o ? $o->get_items() : [];
	}

	public function get_next_payment(): int {
		return (int) $this->meta( 'next_payment' );
	}

	public function get_order_ids(): array {
		return array_map( 'intval', (array) ( $this->meta( 'orders' ) ?: [] ) );
	}

	public function add_order( int $order_id ): void {
		$ids   = $this->get_order_ids();
		$ids[] = $order_id;
		$this->set( 'orders', array_values( array_unique( $ids ) ) );
	}

	/**
	 * Change status and fire lifecycle hooks:
	 *   lsub_subscription_status_{new}( $sub, $old )
	 *   lsub_subscription_status_changed( $sub, $old, $new )
	 */
	public function update_status( string $new, string $note = '' ): void {
		$old = $this->get_status();
		if ( $old === $new ) {
			return;
		}
		$this->set( 'status', $new );
		$this->add_note( sprintf( 'Status changed from %s to %s.%s', $old ?: 'new', $new, $note ? ' ' . $note : '' ) );
		do_action( 'lsub_subscription_status_' . $new, $this, $old );
		do_action( 'lsub_subscription_status_changed', $this, $old, $new );
	}

	public function add_note( string $note ): void {
		$notes   = (array) ( $this->meta( 'notes' ) ?: [] );
		$notes[] = [ 'time' => time(), 'note' => $note ];
		$this->set( 'notes', array_slice( $notes, -50 ) );
	}

	public function get_product_name(): string {
		$p = wc_get_product( $this->get_product_id() );
		return $p ? $p->get_name() : (string) $this->meta( 'product_name' );
	}

	public function get_recurring_total_html(): string {
		$amount = (float) $this->meta( 'amount' );
		return wc_price( $amount, [ 'currency' => strtoupper( (string) $this->meta( 'currency' ) ) ] ) . ' ' . LSUB_Product::period_label( (string) $this->meta( 'period' ), (int) $this->meta( 'interval' ) );
	}
}
