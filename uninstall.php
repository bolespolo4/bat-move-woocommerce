<?php
/**
 * Removes plugin options and scheduled actions. Order meta is kept as shipping history.
 *
 * @package BatMove
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( 'batmove_' ) . '%',
		$wpdb->esc_like( '_transient_batmove_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_batmove_' ) . '%'
	)
);

$actions = $wpdb->prefix . 'actionscheduler_actions';
if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions ) ) ) === $actions ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$actions} WHERE hook LIKE %s", $wpdb->esc_like( 'batmove_' ) . '%' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
