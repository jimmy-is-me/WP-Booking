<?php
namespace Wumetax\Booking {
	function settings(): array { return $GLOBALS['booking_test_settings']; }
}
namespace {
	define( 'ABSPATH', __DIR__ );
	class WP_Error {
		public $code;
		public function __construct( $code, $message, $data ) { $this->code = $code; }
	}
	function sanitize_text_field( $value ) { return trim( $value ); }
	function sanitize_textarea_field( $value ) { return trim( $value ); }
	function is_email( $value ) { return filter_var( $value, FILTER_VALIDATE_EMAIL ); }
	require __DIR__ . '/../includes/public.php';

	function expect_contact( bool $condition, string $message ): void {
		if ( ! $condition ) { throw new RuntimeException( $message ); }
	}

	$booking_test_settings = array();
	$booking = array(
		'request_id' => str_repeat( 'a', 32 ), 'service_id' => str_repeat( 'b', 32 ),
		'starts_at' => 1, 'customer_name' => 'Customer', 'customer_email' => 'customer@example.com', 'website' => '',
	);
	expect_contact( is_array( Wumetax\Booking\validate_booking( $booking ) ), 'Existing defaults accept name and valid email.' );
	$without_email = $booking;
	unset( $without_email['customer_email'] );
	expect_contact( Wumetax\Booking\validate_booking( $without_email ) instanceof WP_Error, 'Email remains required by default.' );
	$booking_test_settings['contact_fields'] = array( 'customer_email' => 'optional', 'customer_phone' => 'required', 'note' => 'hidden' );
	expect_contact( Wumetax\Booking\validate_booking( $without_email ) instanceof WP_Error, 'Phone can be required.' );
	$without_email['customer_phone'] = '0912345678';
	$without_email['note'] = 'Do not store';
	$result = Wumetax\Booking\validate_booking( $without_email );
	expect_contact( is_array( $result ) && '' === $result['note'] && '' === $result['customer_email'], 'Hidden fields are dropped and optional email may be empty.' );
	$without_email['customer_email'] = 'not-an-email';
	expect_contact( Wumetax\Booking\validate_booking( $without_email ) instanceof WP_Error, 'Optional email still validates when supplied.' );
}
