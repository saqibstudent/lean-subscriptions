<?php
/**
 * Plugin Name:       Lean Subscriptions for WooCommerce
 * Description:       Recurring products for WooCommerce, billed by Stripe. Subscription records, renewal orders, customer self-service and lifecycle hooks — without the heavyweight stack.
 * Version:           1.1.1
 * Plugin URI:        https://expertwebdeveloper.com/lean-subscriptions/
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Expert Web Developer
 * Author URI:        https://expertwebdeveloper.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lean-subscriptions
 * Domain Path:       /languages
 *
 * WC requires at least: 8.0
 */

defined( 'ABSPATH' ) || exit;

define( 'LSUB_VERSION', '1.1.1' );
define( 'LSUB_FILE', __FILE__ );
define( 'LSUB_DIR', plugin_dir_path( __FILE__ ) );

require_once LSUB_DIR . 'includes/class-stripe.php';
require_once LSUB_DIR . 'includes/class-subscription.php';
require_once LSUB_DIR . 'includes/class-product.php';
require_once LSUB_DIR . 'includes/class-checkout.php';
require_once LSUB_DIR . 'includes/class-webhook.php';
require_once LSUB_DIR . 'includes/class-account.php';
require_once LSUB_DIR . 'includes/class-admin.php';

add_action( 'before_woocommerce_init', function () {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
	}
} );

add_action( 'plugins_loaded', function () {
	load_plugin_textdomain( 'lean-subscriptions', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html__( 'Lean Subscriptions needs WooCommerce to be installed and active.', 'lean-subscriptions' ) . '</p></div>';
			}
		} );
		return;
	}
	add_action( 'init', [ 'LSUB_Subscription', 'register' ] );
	LSUB_Product::init();
	LSUB_Checkout::init();
	LSUB_Webhook::init();
	LSUB_Account::init();
	if ( is_admin() ) {
		LSUB_Admin::init();
	}
	add_action( 'lsub_daily_sync', [ 'LSUB_Checkout', 'daily_sync' ] );
} );

register_activation_hook( __FILE__, function () {
	LSUB_Subscription::register();
	add_rewrite_endpoint( 'subscriptions', EP_ROOT | EP_PAGES );
	flush_rewrite_rules();
	if ( ! wp_next_scheduled( 'lsub_daily_sync' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'lsub_daily_sync' );
	}
} );

// Settings, docs and support links on the Plugins screen.
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=lsub' ) ) . '">' . esc_html__( 'Settings', 'lean-subscriptions' ) . '</a>' );
	return $links;
} );
add_filter( 'plugin_row_meta', function ( $meta, $file ) {
	if ( plugin_basename( LSUB_FILE ) === $file ) {
		$meta[] = '<a href="https://expertwebdeveloper.com/lean-subscriptions/?utm_source=lean-subscriptions&amp;utm_medium=plugin&amp;utm_campaign=plugins-list" target="_blank" rel="noopener">' . esc_html__( 'Documentation', 'lean-subscriptions' ) . '</a>';
		$meta[] = '<a href="https://expertwebdeveloper.com/contact/?utm_source=lean-subscriptions&amp;utm_medium=plugin&amp;utm_campaign=plugins-list" target="_blank" rel="noopener"><strong>' . esc_html__( 'Hire a developer', 'lean-subscriptions' ) . '</strong></a>';
	}
	return $meta;
}, 10, 2 );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'lsub_daily_sync' );
	flush_rewrite_rules();
} );
