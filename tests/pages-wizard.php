<?php
namespace Wumetax\Booking {
	function with_calendar_lock( callable $callback ) { return $callback(); }
	function read_field( array $source, string $key ): string { return is_string( $source[ $key ] ?? null ) ? $source[ $key ] : ''; }
}
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'OBJECT', 'OBJECT' );
	class WP_Post { public $ID, $post_type, $post_status, $post_content; }
	class WP_Error { public function __construct( ...$args ) {} }
	function __( $text, $domain ) { return $text; }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
	function update_option( $key, $value, $autoload = false ) { $GLOBALS['options'][ $key ] = $value; return true; }
	function get_post( $id ) { return $GLOBALS['posts'][ $id ] ?? null; }
	function get_page_by_path( ...$args ) { return null; }
	function wp_unique_post_slug( $slug, ...$args ) { return $slug; }
	function wp_slash( $value ) { return $value; }
	function wp_insert_post( $data, $error ) {
		$post = new WP_Post();
		$post->ID = count( $GLOBALS['posts'] ) + 1;
		foreach ( array( 'post_type', 'post_status', 'post_content' ) as $key ) { $post->$key = $data[ $key ]; }
		$GLOBALS['posts'][ $post->ID ] = $post;
		return $post->ID;
	}
	function home_url( $path ) { return 'https://example.test' . $path; }
	function get_permalink( $post ) { return home_url( '/?page_id=' . $post->ID ); }
	function shortcode_atts( $defaults, $atts, $tag ) { return array_replace( $defaults, $atts ); }
	function wp_enqueue_style( ...$args ) {}
	function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
	function esc_html( $value ) { return esc_attr( $value ); }
	function esc_url( $value ) { return esc_attr( $value ); }
	function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
	function expect( $condition, $message ) { if ( ! $condition ) { throw new RuntimeException( $message ); } }

	$options = $posts = array();
	require __DIR__ . '/../includes/schedule.php';
	require __DIR__ . '/../includes/pages.php';
	require __DIR__ . '/../includes/wizard.php';
	expect( true === Wumetax\Booking\ensure_default_pages(), 'Pages created.' );
	expect( 2 === count( $posts ), 'Two default pages.' );
	expect( true === Wumetax\Booking\ensure_default_pages() && 2 === count( $posts ), 'Idempotent.' );
	$posts[1]->post_status = 'trash';
	expect( true === Wumetax\Booking\ensure_default_pages() && 3 === count( $posts ), 'Trashed page replaced.' );
	expect( 'https://example.test/?page_id=3' === Wumetax\Booking\get_booking_page_url(), 'Configured page used.' );
	$button = Wumetax\Booking\shortcode_button( array( 'text' => '<script>', 'class' => 'a" onclick="x' ) );
	expect( false === strpos( $button, '<script>' ) && false === strpos( $button, 'onclick="x' ), 'Escaped output.' );
	$posts[3]->post_status = 'draft';
	expect( 'https://example.test/' === Wumetax\Booking\get_booking_page_url(), 'Unpublished fallback.' );
	expect( is_wp_error( Wumetax\Booking\wizard_validate( 3, array( 'hours' => array( '18:00-09:00' ) ) ) ), 'Invalid hours rejected.' );
	expect( is_wp_error( Wumetax\Booking\wizard_validate( 4, array( 'name' => 'Test', 'duration' => '481' ) ) ), 'Invalid duration rejected.' );
	expect( ! is_wp_error( Wumetax\Booking\wizard_validate( 4, array( 'name' => 'Test', 'duration' => '60' ) ) ), 'Valid service.' );
	expect( is_wp_error( Wumetax\Booking\wizard_validate( 5, array( 'horizon_days' => '0' ) ) ), 'Invalid horizon rejected.' );
}
