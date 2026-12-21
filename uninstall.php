<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Preserve customer content and bookings unless the owner explicitly opts in.
if ( 1 === (int) get_option( 'wpb_delete_pages_on_uninstall' ) ) {
	$pages = array( 'wpb_page_booking' => '[wp_booking]', 'wpb_page_lookup' => '[wp_booking_lookup]' );
	foreach ( $pages as $option => $shortcode ) {
		$id = (int) get_option( $option );
		$page = $id ? get_post( $id ) : null;
		if ( $page && 'page' === $page->post_type && get_post_meta( $id, '_wpb_created_page', true ) === $option && trim( $page->post_content ) === $shortcode ) {
			wp_delete_post( $id, true );
			delete_option( $option );
		}
	}
}
delete_option( 'wpb_pages_version' );
