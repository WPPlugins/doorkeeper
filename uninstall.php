<?php
/**
 * Removes the settings, the used anti-bot solutions and the counts of failed logins. Login names and author addresses changed from the
 * profiles stay as they are.
 *
 * @package DoorKeeper
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'doorkeeper' );
delete_transient( 'doorkeeper_check' );
delete_option( 'doorkeeper_integrity' );
// Anti-bot solutions already used and failed logins: transients that would expire by themselves.
global $wpdb;
foreach ( [ 'doorkeeper_altcha_', 'doorkeeper_limit_' ] as $doorkeeper_prefix ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' . $doorkeeper_prefix ) . '%', $wpdb->esc_like( '_transient_timeout_' . $doorkeeper_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
