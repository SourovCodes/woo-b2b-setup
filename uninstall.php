<?php
/**
 * Uninstall Woo B2B Setup.
 *
 * Removes lightweight plugin options when the plugin is deleted via WordPress admin.
 * Customer accounts, approval statuses, uploaded documents, and the generated account page
 * are preserved to avoid deleting business records unexpectedly.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'woo_b2b_auth_page_id' );

global $wpdb;

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( '_transient_woo_b2b_notice_' ) . '%'
	)
);

$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
		$wpdb->esc_like( '_transient_timeout_woo_b2b_notice_' ) . '%'
	)
);
