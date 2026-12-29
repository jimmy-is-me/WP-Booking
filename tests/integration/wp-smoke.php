<?php
// Run with wp eval-file from a disposable WordPress installation.
use function Wumetax\Booking\ensure_default_pages;
use function Wumetax\Booking\wizard_validate;
use function Wumetax\Booking\wizard_submit;
use function Wumetax\Booking\services;
use function Wumetax\Booking\settings;

function wpb_expect( $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function wutm_license_is_valid(): bool { return true; }
$booking_id = (int) get_option( 'wpb_page_booking' );
$lookup_id = (int) get_option( 'wpb_page_lookup' );
wpb_expect( $booking_id && $lookup_id && $booking_id !== $lookup_id, 'Activation creates both pages.' );
wpb_expect( 'publish' === get_post_status( $booking_id ), 'Published booking page.' );
wpb_expect( true === ensure_default_pages() && $booking_id === (int) get_option( 'wpb_page_booking' ), 'Repeated creation preserves IDs.' );
wp_trash_post( $booking_id );
wpb_expect( true === ensure_default_pages() && $booking_id !== (int) get_option( 'wpb_page_booking' ), 'Trashed page replaced.' );
wpb_expect( $lookup_id === (int) get_option( 'wpb_page_lookup' ), 'Lookup not duplicated.' );
$custom = wp_insert_post( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Custom', 'post_content' => '[wp_booking]' ) );
wpb_expect( true === Wumetax\Booking\save_page_selection( array( 'booking_page' => (string) $custom ) ), 'Custom page selected.' );
wpb_expect( get_permalink( $custom ) === Wumetax\Booking\get_booking_page_url(), 'Selected permalink.' );
wpb_expect( true === ensure_default_pages() && $custom === (int) get_option( 'wpb_page_booking' ), 'Existing custom page retained.' );
update_option( 'wpb_wizard_state', array( 'step' => 2 ) );
wpb_expect( is_wp_error( wizard_submit( array( 'step' => '2', 'direction' => 'next', 'notify_email' => 'bad' ) ) ), 'Email validation.' );
wpb_expect( 'bad' === get_option( 'wpb_wizard_state' )['draft']['notify_email'], 'Error draft retained.' );
wpb_expect( true === wizard_submit( array( 'step' => '2', 'direction' => 'next', 'notify_email' => 'booking@example.test' ) ), 'Settings saved.' );
wpb_expect( 'booking@example.test' === settings()['notify_email'], 'Uses existing settings.' );
$hours = array( '', '09:00-18:00', '09:00-18:00', '', '', '', '' );
wpb_expect( true === wizard_submit( array( 'step' => '3', 'direction' => 'next', 'hours' => $hours, 'closed' => '' ) ), 'Hours saved.' );
wpb_expect( array( array( 540, 1080 ) ) === settings()['week'][1], 'Uses original schedule format.' );
wpb_expect( true === wizard_submit( array( 'step' => '4', 'direction' => 'next', 'name' => 'Test booking', 'duration' => '60', 'price' => '100' ) ), 'First service saved.' );
$service = array_key_first( services() );
wpb_expect( 1 === count( services() ), 'One service.' );
update_option( 'wpb_wizard_state', array( 'step' => 4 ) );
wpb_expect( true === wizard_submit( array( 'step' => '4', 'direction' => 'next', 'name' => 'Duplicate', 'duration' => '30' ) ) && 1 === count( services() ), 'Wizard rerun does not duplicate service.' );
$markup = do_shortcode( '[wp_booking service="' . $service . '"] [wp_booking] [wp_booking_lookup] [wp_booking_button] [wp_booking_availability]' );
preg_match_all( '/\sid="([^"]+)"/', $markup, $ids );
wpb_expect( count( $ids[1] ) === count( array_unique( $ids[1] ) ), 'No duplicate DOM IDs.' );
wpb_expect( false !== strpos( $markup, 'data-wpb-service="' . $service . '"' ), 'Service preset passed to client.' );
wpb_expect( false !== strpos( $markup, 'data-wpb-receipt-panel="lookup"' ), 'Lookup rendered.' );
wpb_expect( false !== strpos( $markup, esc_url( get_permalink( $custom ) ) ), 'Button uses selected page.' );
wpb_expect( 2 === substr_count( $markup, 'data-wpb-loading="1"' ), 'Only the two booking forms delay lookup.' );
wpb_expect( 2 === substr_count( $markup, 'data-wpb="math-answer"' ), 'Only public booking forms require math.' );
wpb_expect( false !== strpos( $markup, '--wpb-custom-background:transparent' ), 'Default background is transparent.' );
$challenge = Wumetax\Booking\booking_challenge();
list( $a, $b ) = explode( ' + ', str_replace( ' = ?', '', $challenge['question'] ) );
$payload = array( 'math_token' => $challenge['token'], 'math_answer' => (string) ( (int) $a + (int) $b ) );
wpb_expect( Wumetax\Booking\valid_booking_answer( $payload ), 'Accept correct sum.' );
wpb_expect( ! Wumetax\Booking\valid_booking_answer( array() ), 'Reject missing challenge.' );
wpb_expect( ! Wumetax\Booking\valid_booking_answer( array( 'math_answer' => '0' ) + $payload ), 'Reject incorrect sum.' );
wpb_expect( ! Wumetax\Booking\valid_booking_answer( array( 'math_token' => $challenge['token'] . '0' ) + $payload ), 'Reject modified challenge.' );
$request = new WP_REST_Request( 'POST', '/wp-booking/v1/bookings' );
$request->set_header( 'content-type', 'application/json' );
$request->set_body( '{}' );
$error = Wumetax\Booking\booking_response( $request );
wpb_expect( 'wpb_math' === $error->get_error_code() && isset( $error->get_error_data()['challenge']['token'] ), 'Missing answer gets a fresh challenge.' );
echo "WordPress integration smoke passed.\n";
