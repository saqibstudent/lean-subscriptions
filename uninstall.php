<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Settings, webhook secrets and the scheduled sync are always removed.
 * Subscription records are kept (they are part of your order history) unless you add
 *     define( 'LSUB_REMOVE_ALL_DATA', true );
 * to wp-config.php before deleting the plugin.
 *
 * The webhook endpoint in your Stripe Dashboard is not removed automatically: delete it under
 * Developers > Webhooks, and cancel any live Stripe subscriptions you no longer want billed.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( [ 'lsub_settings', 'lsub_webhook_id_live', 'lsub_webhook_id_test', 'lsub_webhook_secret_live', 'lsub_webhook_secret_test' ] as $option ) {
	delete_option( $option );
}
wp_clear_scheduled_hook( 'lsub_daily_sync' );

if ( defined( 'LSUB_REMOVE_ALL_DATA' ) && LSUB_REMOVE_ALL_DATA ) {
	$ids = get_posts( [
		'post_type'      => 'lsub_subscription',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
	] );
	foreach ( $ids as $id ) {
		wp_delete_post( $id, true );
	}
}
