<?php

namespace Wumetax\Booking;

use DateTimeImmutable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

const API = 'wp-booking/v1';

function register_routes(): void {
	register_management_routes();
	register_rest_route( API, '/calendar', array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => __NAMESPACE__ . '\\calendar_response',
		'permission_callback' => '__return_true',
	) );
	register_rest_route( API, '/slots', array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => __NAMESPACE__ . '\\slots_response',
		'permission_callback' => '__return_true',
	) );
	register_rest_route( API, '/month', array(
		'methods'             => WP_REST_Server::READABLE,
		'callback'            => __NAMESPACE__ . '\\month_response',
		'permission_callback' => '__return_true',
	) );
	register_rest_route( API, '/bookings', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'callback'            => __NAMESPACE__ . '\\booking_response',
		'permission_callback' => __NAMESPACE__ . '\\permit_public_booking',
	) );
	register_rest_route( API, '/admin-bookings', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'callback'            => __NAMESPACE__ . '\\admin_booking_response',
		'permission_callback' => static function (): bool {
			return can_manage_bookings();
		},
	) );
}

function prevent_rest_cache( WP_REST_Response $response, WP_REST_Server $server, WP_REST_Request $request ): WP_REST_Response {
	if ( 0 === strpos( $request->get_route(), '/' . API . '/' ) ) {
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
	}
	return $response;
}

function calendar_response(): array {
	$timezone = wp_timezone();
	$now = new DateTimeImmutable( 'now', $timezone );
	$available = array();
	$config = settings();
	foreach ( services() as $id => $service ) {
		if ( $service['enabled'] ) {
			$available[] = array(
				'id'           => $id,
				'name'         => $service['name'],
				'description'  => $service['description'],
				'image' => wp_get_attachment_image_url( (int) ( $service['image_id'] ?? 0 ), 'thumbnail' ) ?: '',
				'label' => $service['label'] ?? '',
				'duration'     => (int) $service['duration'],
				'price'        => isset( $service['price'] ) ? booking_price( $service['price'] ) : null,
				'capacity_unit' => $service['capacity_unit'] ?? 'bookings',
				'price_amount' => isset( $service['price'] ) ? (int) $service['price'] : null,
				'dates'        => calendar_limits( service_schedule( $config, $service ), $now ),
			);
		}
	}
	return array(
		'services' => $available,
		'challenge' => booking_challenge(),
		'dates'    => calendar_limits( $config, $now ),
		'timezone' => $timezone->getName(),
	);
}

function slots_response( WP_REST_Request $request ) {
	$id = $request->get_query_params()['service'] ?? null;
	$date = $request->get_query_params()['date'] ?? null;
	$timezone = wp_timezone();
	$day = is_string( $date ) ? calendar_date( $date, $timezone ) : null;
	$service = is_string( $id ) ? services()[ $id ] ?? null : null;
	if ( ! $day || ! $service || ! $service['enabled'] ) {
		return new WP_Error( 'wpb_selection', '請選擇有效的服務與日期。', array( 'status' => 400 ) );
	}

	return slots_for_day( $day, (int) $service['duration'], service_schedule( settings(), $service ) + array( 'service_id' => $id ) );
}

function slots_for_day( DateTimeImmutable $day, int $duration, array $config, int $exclude = 0, int $party_size = 1 ) {
	$now = new DateTimeImmutable( 'now', $day->getTimezone() );
	$starts = scheduled_slots( $day, $duration, $config, $now );
	if ( ! $starts ) {
		return array( 'slots' => array() );
	}

	$before = $config['buffer_before'] * MINUTE_IN_SECONDS;
	$after = ( $duration + $config['buffer_after'] ) * MINUTE_IN_SECONDS;
	$busy = overlaps( array_key_first( $starts ) - $before, array_key_last( $starts ) + $after, $exclude );
	if ( is_wp_error( $busy ) ) {
		return $busy;
	}

	$slots = array();
	$services = services();
	foreach ( $starts as $timestamp => $label ) {
		$remaining = remaining_capacity( $timestamp - $before, $timestamp + $after, $busy, $config, $services );
		if ( $remaining >= required_capacity( $config, $party_size ) ) {
			$slots[] = array( 'start' => $timestamp, 'label' => $label, 'remaining' => $remaining );
		}
	}
	return array( 'slots' => $slots );
}

function month_response( WP_REST_Request $request ) {
	$params = $request->get_query_params();
	$id = $params['service'] ?? null;
	$month = $params['month'] ?? null;
	$timezone = wp_timezone();
	$first = is_string( $month ) ? calendar_date( $month . '-01', $timezone ) : null;
	$service = is_string( $id ) ? services()[ $id ] ?? null : null;
	$config = service_schedule( settings(), $service ?? array() ) + array( 'service_id' => $id );
	$now = new DateTimeImmutable( 'now', $timezone );
	$limits = calendar_limits( $config, $now );
	if ( ! $first || ! $service || ! $service['enabled']
		|| $month < substr( $limits['min'], 0, 7 ) || $month > substr( $limits['max'], 0, 7 ) ) {
		return new WP_Error( 'wpb_selection', '請選擇預約範圍內的月份與有效的服務。', array( 'status' => 400 ) );
	}

	return month_availability( $first, (int) $service['duration'], $config, $now );
}

function month_availability( DateTimeImmutable $first, int $duration, array $config, DateTimeImmutable $now, int $exclude = 0, int $original = 0, int $party_size = 1 ) {
	$limits = calendar_limits( $config, $now );
	$days = array();
	$starts = array();
	$last = $first->modify( 'first day of next month' );
	for ( $day = $first; $day < $last; $day = $day->modify( 'tomorrow' ) ) {
		$date = $day->format( 'Y-m-d' );
		if ( $date < $limits['min'] || $date > $limits['max'] ) {
			$days[ $date ] = 'outside';
			continue;
		}
		if ( ! opening_hours( $day, $config ) ) {
			$days[ $date ] = 'closed';
			continue;
		}
		$times = scheduled_slots( $day, $duration, $config, $now );
		$days[ $date ] = $times ? 'full' : 'outside';
		foreach ( $times as $timestamp => $label ) {
			if ( $timestamp !== $original ) {
				$starts[ $timestamp ] = $date;
			}
		}
	}
	if ( $starts ) {
		$before = $config['buffer_before'] * MINUTE_IN_SECONDS;
		$after = ( $duration + $config['buffer_after'] ) * MINUTE_IN_SECONDS;
		$busy = overlaps( array_key_first( $starts ) - $before, array_key_last( $starts ) + $after, $exclude );
		if ( is_wp_error( $busy ) ) {
			return $busy;
		}
		$services = services();
		foreach ( $starts as $timestamp => $date ) {
			if ( 'available' !== $days[ $date ] && remaining_capacity( $timestamp - $before, $timestamp + $after, $busy, $config, $services ) >= required_capacity( $config, $party_size ) ) {
				$days[ $date ] = 'available';
			}
		}
	}
	return array( 'days' => $days );
}

function permit_public_booking( WP_REST_Request $request ) {
	$origin = $request->get_header( 'origin' );
	$home = wp_parse_url( home_url( '/' ) );
	$source = $origin ? wp_parse_url( $origin ) : array();
	$valid_origin = ! $origin || ( isset( $source['scheme'], $source['host'], $home['scheme'], $home['host'] )
		&& $source['scheme'] === $home['scheme'] && 0 === strcasecmp( $source['host'], $home['host'] )
		&& ( $source['port'] ?? ( 'https' === $source['scheme'] ? 443 : 80 ) )
			=== ( $home['port'] ?? ( 'https' === $home['scheme'] ? 443 : 80 ) ) );
	if ( '1' !== $request->get_header( 'x-wpb-request' ) || ! $valid_origin ) {
		return new WP_Error( 'wpb_origin', '請從網站的預約表單送出。', array( 'status' => 403 ) );
	}
	if ( ! $request->is_json_content_type() ) {
		return new WP_Error( 'wpb_content_type', '請使用 JSON 送出預約資料。', array( 'status' => 415 ) );
	}
	if ( strlen( $request->get_body() ) > 12000 ) {
		return new WP_Error( 'wpb_body_size', '預約資料長度超過限制。', array( 'status' => 413 ) );
	}
	return true;
}

function text_size( string $value ): int {
	return preg_match_all( '/./us', $value ) ?: 0;
}

function booking_contact_fields(): array {
	return array(
		'customer_name'  => array( 'label' => '姓名', 'type' => 'text', 'autocomplete' => 'name', 'length' => 100, 'default' => 'required' ),
		'customer_email' => array( 'label' => '電子郵件', 'type' => 'email', 'autocomplete' => 'email', 'length' => 254, 'default' => 'required' ),
		'customer_phone' => array( 'label' => '電話', 'type' => 'tel', 'autocomplete' => 'tel', 'length' => 40, 'default' => 'optional' ),
		'note'           => array( 'label' => '備註', 'type' => 'textarea', 'autocomplete' => '', 'length' => 500, 'default' => 'optional' ),
	);
}

function booking_contact_modes(): array {
	$saved = settings()['contact_fields'] ?? array();
	$modes = array();
	foreach ( booking_contact_fields() as $key => $field ) {
		$value = $saved[ $key ] ?? null;
		$modes[ $key ] = in_array( $value, array( 'required', 'optional', 'hidden' ), true ) ? $value : $field['default'];
	}
	return $modes;
}

function validate_booking( array $payload ) {
	$modes = booking_contact_modes();
	foreach ( $modes as $key => $mode ) {
		if ( 'hidden' === $mode || ! array_key_exists( $key, $payload ) ) {
			$payload[ $key ] = '';
		}
	}
	foreach ( array( 'request_id', 'service_id', 'customer_name', 'customer_email', 'customer_phone', 'note', 'website' ) as $key ) {
		if ( ! is_string( $payload[ $key ] ?? null ) ) {
			return new WP_Error( 'wpb_input', '預約資料格式有誤，請重新確認。', array( 'status' => 400 ) );
		}
	}

	$input = array(
		'request_id'     => $payload['request_id'],
		'service_id'     => $payload['service_id'],
		'starts_at'      => $payload['starts_at'] ?? null,
		'customer_name'  => sanitize_text_field( $payload['customer_name'] ),
		'customer_email' => trim( $payload['customer_email'] ),
		'customer_phone' => sanitize_text_field( $payload['customer_phone'] ),
		'note'           => sanitize_textarea_field( $payload['note'] ),
	);
	if ( '' !== $payload['website'] || ! preg_match( '/^[a-f0-9]{32}$/D', $input['request_id'] )
		|| ! preg_match( '/^[a-f0-9]{32}$/D', $input['service_id'] )
		|| ! is_int( $input['starts_at'] ) || $input['starts_at'] <= 0 ) {
		return new WP_Error( 'wpb_input', '預約資料格式有誤，請重新確認。', array( 'status' => 400 ) );
	}
	foreach ( booking_contact_fields() as $key => $field ) {
		$value = $input[ $key ];
		if ( 'required' === $modes[ $key ] && '' === trim( $value ) ) {
			return new WP_Error( 'wpb_contact', '請填寫' . $field['label'] . '。', array( 'status' => 400 ) );
		}
		$valid = 'customer_email' === $key
			? ( '' === $value || ( strlen( $value ) <= $field['length'] && is_email( $value ) ) )
			: text_size( $value ) <= $field['length'];
		if ( ! $valid ) {
			return new WP_Error( 'wpb_contact', '請確認' . $field['label'] . '的格式與長度。', array( 'status' => 400 ) );
		}
	}
	if ( array_key_exists( 'expected_duration', $payload ) || array_key_exists( 'expected_price', $payload ) ) {
		$expected_price = $payload['expected_price'] ?? null;
		if ( ! is_int( $payload['expected_duration'] ?? null ) || ( null !== $expected_price && ! is_int( $expected_price ) ) ) {
			return new WP_Error( 'wpb_input', '服務資料格式有誤，請重新選擇服務。', array( 'status' => 400 ) );
		}
		$input['expected_duration'] = $payload['expected_duration'];
		$input['expected_price'] = $expected_price;
	}
	$party = $payload['party_size'] ?? 1;
	if ( ! is_int( $party ) || $party < 1 || $party > 100 ) {
		return new WP_Error( 'wpb_party', '請輸入有效的預約人數。', array( 'status' => 400 ) );
	}
	if ( $party > 1 ) {
		$input['party_size'] = $party;
	}
	return $input;
}

// Keep the challenge out of cached page HTML and out of the booking payload hash.
function booking_challenge(): array {
	$a = wp_rand( 1, 9 );
	$b = wp_rand( 1, 9 );
	$data = implode( '.', array( time(), $a, $b, wp_generate_password( 16, false ) ) );
	return array(
		'question' => "$a + $b = ?",
		'token'    => $data . '.' . wp_hash( 'wpb-math:' . $data, 'nonce' ),
	);
}

function valid_booking_answer( array $payload ): bool {
	$token = $payload['math_token'] ?? null;
	$answer = $payload['math_answer'] ?? null;
	if ( ! is_string( $token ) || ! is_string( $answer ) || ! preg_match( '/^[0-9]{1,2}$/D', $answer )
		|| ! preg_match( '/^(([0-9]{10})\.([1-9])\.([1-9])\.[a-zA-Z0-9]{16})\.([a-f0-9]+)$/D', $token, $parts ) ) {
		return false;
	}
	$age = time() - (int) $parts[2];
	return $age >= 0 && $age <= HOUR_IN_SECONDS
		&& hash_equals( wp_hash( 'wpb-math:' . $parts[1], 'nonce' ), $parts[5] )
		&& (int) $answer === (int) $parts[3] + (int) $parts[4];
}

function booking_response( WP_REST_Request $request ) {
	$payload = $request->get_json_params();
	if ( ! is_array( $payload ) || ! valid_booking_answer( $payload ) ) {
		return booking_challenge_error();
	}
	$key = 'wpb_math_' . md5( $payload['math_token'] );
	$used = get_transient( $key );
	if ( false !== $used && $used !== ( $payload['request_id'] ?? null ) ) {
		return booking_challenge_error();
	}
	$ip = $_SERVER['REMOTE_ADDR'] ?? '';
	// A host can provide a verified client IP when using a trusted reverse proxy.
	$ip = apply_filters( 'wpb_client_ip', $ip, $request );
	$rate_key = 'wpb_rate_' . substr( wp_hash( (string) $ip, 'nonce' ), 0, 32 );
	$response = create_booking_response( $request, $rate_key );
	if ( ! is_wp_error( $response ) && false === $used ) {
		set_transient( $key, $payload['request_id'], HOUR_IN_SECONDS );
	}
	return $response;
}

function booking_challenge_error(): WP_Error {
	return new WP_Error( 'wpb_math', '答案錯誤或驗證已過期，請回答新的加法題。', array(
		'status' => 400, 'challenge' => booking_challenge(),
	) );
}

function admin_booking_response( WP_REST_Request $request ) {
	$permitted = permit_public_booking( $request );
	if ( is_wp_error( $permitted ) ) {
		return $permitted;
	}
	return create_booking_response( $request );
}

function create_booking_response( WP_REST_Request $request, string $rate_key = '' ) {
	if ( ! booking_license_is_active() ) {
		return new WP_Error( 'wpb_license_required', '此網站目前暫停接受新預約，請聯絡店家。', array( 'status' => 403 ) );
	}
	$payload = $request->get_json_params();
	$input = validate_booking( is_array( $payload ) ? $payload : array() );
	if ( is_wp_error( $input ) ) {
		return $input;
	}
	$result = book( $input, $rate_key );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	$booking = $result['booking'];
	$status = pending_expired( $booking, time() ) ? 'expired' : $booking['status'];
	return new WP_REST_Response( array(
		'reference' => $booking['reference'],
		'receipt' => receipt_link( $booking ),
		'manage' => ! empty( $booking['customer_email'] ) ? management_link( $booking ) : '',
		'calendar' => 'confirmed' === $status ? array( 'start' => (int) $booking['starts_at'], 'end' => (int) $booking['ends_at'] ) : null,
		'party_size' => (int) ( $booking['party_size'] ?? 1 ),
		'service'   => $booking['service_name'],
		'status'    => status_labels()[ $status ],
		'time'      => booking_time( $booking ),
		'price'     => isset( $booking['price'] ) ? booking_price( $booking['price'] ) : null,
	), $result['created'] ? 201 : 200 );
}

function register_form(): void {
	wp_register_style( 'wp-booking', plugins_url( 'assets/booking.css', FILE ), array(), VERSION );
	wp_register_script( 'wp-booking', plugins_url( 'assets/booking.js', FILE ), array(), VERSION, true );
	add_shortcode( 'wp_booking', __NAMESPACE__ . '\\render_form' );
	add_shortcode( 'wp_booking_lookup', __NAMESPACE__ . '\\shortcode_lookup' );
	add_shortcode( 'wp_booking_button', __NAMESPACE__ . '\\shortcode_button' );
	add_shortcode( 'wp_booking_availability', __NAMESPACE__ . '\\render_availability' );
	add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\enqueue_shortcode_style' );
}

function enqueue_shortcode_style(): void {
	$post = get_queried_object();
	if ( $post instanceof \WP_Post && ( has_shortcode( $post->post_content, 'wp_booking' ) || has_shortcode( $post->post_content, 'wp_booking_availability' ) || has_shortcode( $post->post_content, 'wp_booking_lookup' ) || has_shortcode( $post->post_content, 'wp_booking_button' ) ) ) {
		wp_enqueue_style( 'wp-booking' );
	}
}

function render_form( $atts = array() ): string {
	$atts = shortcode_atts( array( 'service' => '' ), $atts, 'wp_booking' );
	return booking_wizard( false, '', false, sanitize_key( $atts['service'] ) );
}

function render_availability(): string {
	return booking_wizard( false, '', true );
}

function booking_wizard( bool $admin = false, string $selected_date = '', bool $availability = false, string $service_id = '' ): string {
	$accepting = $admin || $availability || booking_license_is_active();
	wp_enqueue_style( 'wp-booking' );
	wp_enqueue_script( 'wp-booking' );
	$id = wp_unique_id( 'wpb-' );
	$privacy = get_privacy_policy_url();

	ob_start();
	?>
	<section class="wpb<?php echo $admin ? ' wpb-compact' : ' wpb-embedded'; ?>" aria-labelledby="<?php echo esc_attr( $id . '-title' ); ?>"
		<?php if ( $accepting && ! $admin && ! $availability ) : ?>data-wpb-loading="1"<?php endif; ?>
		<?php if ( $accepting ) : ?>data-wpb-calendar="<?php echo esc_url( rest_url( API . '/calendar' ) ); ?>"<?php endif; ?>
		<?php if ( ! $admin ) { echo appearance_attributes(); } ?>
		data-wpb-service="<?php echo esc_attr( $service_id ); ?>"
		data-wpb-mode="<?php echo $availability ? 'availability' : 'booking'; ?>"
		data-wpb-month="<?php echo esc_url( rest_url( API . '/month' ) ); ?>"
		data-wpb-slots="<?php echo esc_url( rest_url( API . '/slots' ) ); ?>"
		<?php if ( ! $availability ) : ?>data-wpb-bookings="<?php echo esc_url( rest_url( API . ( $admin ? '/admin-bookings' : '/bookings' ) ) ); ?>"<?php endif; ?>
		<?php if ( $admin ) : ?>
			data-wpb-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-wpb-date="<?php echo esc_attr( $selected_date ); ?>"
		<?php endif; ?>>
<?php if ( $admin ) : ?>
		<div class="wpb-window-bar" aria-hidden="true"><span class="wpb-window-lights"><i></i><i></i><i></i></span><span class="wpb-window-tab">WP Booking</span></div>
		<?php endif; ?>
		<header class="wpb-header">
			<?php if ( $admin ) : ?>
				<h2 id="<?php echo esc_attr( $id . '-title' ); ?>">新增預約</h2>
			<?php else : ?>
				<h2 id="<?php echo esc_attr( $id . '-title' ); ?>"><?php echo $availability ? '可預約時段' : '線上預約'; ?></h2>
			<?php endif; ?>
		</header>
		<?php if ( $accepting ) : ?>
		<noscript><p class="wpb-message">請啟用 JavaScript 以使用預約表單。</p></noscript>
		<p class="wpb-message" data-wpb="calendar-message" role="status" hidden></p>
		<button class="wpb-button wpb-secondary" type="button" data-wpb="retry" hidden>重新載入</button>
		<div class="wpb-wizard" data-wpb="wizard" hidden>
			<ol class="wpb-stepper<?php echo ! $admin ? ' wpb-stepper-animated' : ''; ?><?php echo $availability ? ' wpb-stepper-short' : ''; ?>" aria-label="預約進度">
				<?php foreach ( ( $availability ? array( '選擇服務', '日期時段' ) : array( '選擇服務', '日期時段', '聯絡資料', '預約完成' ) ) as $index => $label ) : ?>
					<li data-wpb-step="<?php echo esc_attr( $index + 1 ); ?>">
						<?php if ( ! $admin ) : ?><button type="button" data-wpb-step-back disabled><?php endif; ?>
						<span<?php if ( ! $admin ) : ?> class="wpb-step-number" aria-hidden="true"<?php endif; ?>><?php echo esc_html( $index + 1 ); ?></span><?php echo esc_html( $label ); ?>
						<?php if ( ! $admin ) : ?></button><?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
			<p class="wpb-feedback" data-wpb="flow-message" role="status" hidden></p>
			<div class="wpb-stage" data-wpb-panel="1">
				<h3 tabindex="-1">選擇預約服務</h3>
				<div class="wpb-services" data-wpb="services" role="group" aria-label="選擇服務"></div>
				<div class="wpb-actions wpb-actions-end">
					<?php if ( ! $admin ) : ?><p class="wpb-step-hint" data-wpb="service-hint">請先選擇一項服務。</p><?php endif; ?>
					<button class="wpb-button" type="button" data-wpb="date-next" disabled>下一步：選擇日期 <span aria-hidden="true">→</span></button></div>
			</div>
			<div class="wpb-stage" data-wpb-panel="2" hidden>
				<h3 tabindex="-1">選擇日期與時段</h3>
				<?php if ( ! $admin ) : ?><p class="wpb-selection-summary" data-wpb="date-summary"></p><?php endif; ?>
				<div class="wpb-columns">
					<div class="wpb-calendar">
						<div class="wpb-month">
							<h4 data-wpb="month-label"></h4>
							<button class="wpb-icon-button" type="button" data-wpb="previous" aria-label="上個月">‹</button>
							<button class="wpb-icon-button" type="button" data-wpb="next" aria-label="下個月">›</button>
						</div>
						<div class="wpb-week" aria-hidden="true"><?php foreach ( array( '日', '一', '二', '三', '四', '五', '六' ) as $day ) : ?><span><?php echo esc_html( $day ); ?></span><?php endforeach; ?></div>
						<div class="wpb-days" data-wpb="days" role="group" aria-label="可預約日期"></div>
						<p class="wpb-help" data-wpb="month-message" role="status" hidden></p>
						<button class="wpb-button wpb-secondary" data-wpb="retry-month" type="button" hidden>重新查詢月曆</button>
						<ul class="wpb-legend"><li class="wpb-available">可預約</li><li class="wpb-closed">公休</li><li class="wpb-full">額滿</li></ul>
					</div>
					<div class="wpb-time-panel">
						<h4 data-wpb="date-label">可預約時段</h4>
						<p class="wpb-help" data-wpb="timezone"></p>
						<p class="wpb-help" data-wpb="slot-message" role="status">請先選擇日期。</p>
						<div class="wpb-slots" data-wpb="slots" role="group" aria-label="可預約時段"></div>
					</div>
				</div>
				<div class="wpb-actions">
					<button class="wpb-button wpb-secondary" data-wpb="back-service" type="button"><span aria-hidden="true">←</span> 上一步</button>
					<?php if ( ! $availability && ! $admin ) : ?><p class="wpb-step-hint" data-wpb="slot-hint">請先選擇日期。</p><?php endif; ?>
					<?php if ( ! $availability ) : ?><button class="wpb-button" data-wpb="contact-next" type="button" disabled>下一步：填寫資料 <span aria-hidden="true">→</span></button><?php endif; ?>
				</div>
			</div>
			<?php if ( ! $availability ) : ?>
			<div class="wpb-stage" data-wpb-panel="3" hidden>
				<h3 tabindex="-1">填寫聯絡資料</h3>
				<form class="wpb-form" data-wpb="form">
					<div class="wpb-columns wpb-contact">
						<div class="wpb-contact-fields">
							<?php $contact_modes = booking_contact_modes(); ?>
							<?php foreach ( booking_contact_fields() as $key => $field ) : ?>
								<?php if ( 'hidden' === $contact_modes[ $key ] ) { continue; } ?>
								<label class="wpb-field">
									<span><?php echo esc_html( $field['label'] ); ?> <?php if ( 'optional' === $contact_modes[ $key ] ) : ?><small>選填</small><?php endif; ?></span>
									<?php if ( 'textarea' === $field['type'] ) : ?>
										<textarea name="<?php echo esc_attr( $key ); ?>" maxlength="<?php echo esc_attr( $field['length'] ); ?>" rows="3" <?php echo 'required' === $contact_modes[ $key ] ? 'required' : ''; ?>></textarea>
									<?php else : ?>
										<input name="<?php echo esc_attr( $key ); ?>" type="<?php echo esc_attr( $field['type'] ); ?>" autocomplete="<?php echo esc_attr( $admin ? 'off' : $field['autocomplete'] ); ?>" maxlength="<?php echo esc_attr( $field['length'] ); ?>" <?php echo 'required' === $contact_modes[ $key ] ? 'required' : ''; ?>>
									<?php endif; ?>
								</label>
							<?php endforeach; ?>
							<label class="wpb-field" data-wpb="party-field" hidden><span>預約人數</span><input name="party_size" type="number" value="1" min="1" max="100" step="1"></label>
							<?php if ( ! $admin ) : ?>
								<label class="wpb-field wpb-math">
									<span>簡易驗證 <strong data-wpb="math-question"></strong></span>
									<input data-wpb="math-answer" type="text" inputmode="numeric" pattern="[0-9]{1,2}" maxlength="2" autocomplete="off" required placeholder="請填入答案">
								</label>
							<?php endif; ?>
							<div hidden><input name="website" tabindex="-1" autocomplete="off" aria-label="請留空"></div>
							<p class="wpb-help">聯絡資料用於處理預約與寄送通知。未填寫電子郵件時，請保留完成畫面的預約憑證。<?php if ( $privacy ) : ?> <a href="<?php echo esc_url( $privacy ); ?>">隱私權政策</a><?php endif; ?></p>
						</div>
						<div class="wpb-summary">
							<h4>預約摘要</h4>
							<dl>
								<div><dt>服務</dt><dd data-wpb="summary-service"></dd></div>
								<div><dt>日期與時段</dt><dd data-wpb="summary-time"></dd></div>
								<div><dt>服務時間</dt><dd data-wpb="summary-duration"></dd></div>
								<div data-wpb="summary-price-row" hidden><dt>服務費用</dt><dd data-wpb="summary-price"></dd></div>
							</dl>
						</div>
					</div>
					<p class="wpb-feedback" data-wpb="submit-message" role="alert" hidden></p>
					<div class="wpb-actions">
						<button class="wpb-button wpb-secondary" data-wpb="back-date" type="button"><span aria-hidden="true">←</span> 上一步</button>
						<button class="wpb-button" type="submit" data-wpb="submit">送出預約</button>
					</div>
				</form>
			</div>
			<div class="wpb-stage wpb-result" data-wpb-panel="4" data-wpb="result" hidden>
				<?php if ( ! $admin ) : ?>
					<div class="wpb-confetti" aria-hidden="true"></div>
					<div class="wpb-ticket">
					<span class="wpb-confirm-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" width="38" height="38" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
							<path class="wpb-ticket-check" d="M22 11.08V12a10 10 0 1 1-5.93-9.14 M22 4 12 14 9 11"/>
							<path class="wpb-ticket-clock" d="M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0 M12 6v6l4 2"/>
						</svg>
					</span>
				<?php else : ?>
					<span class="wpb-confirm-icon" aria-hidden="true">✓</span>
				<?php endif; ?>
				<h3 tabindex="-1">預約已送出</h3>
				<p data-wpb="result-message"></p>
				<dl class="<?php echo $admin ? 'wpb-summary' : 'wpb-ticket-info'; ?>">
					<div class="wpb-ticket-id"><dt>預約編號</dt><dd data-wpb="reference"></dd></div>
					<div class="wpb-ticket-service"><dt>預約服務</dt><dd data-wpb="service"></dd></div>
					<div class="wpb-ticket-time"><dt>日期與時段</dt><dd data-wpb="time"></dd></div>
					<div><dt>預約狀態</dt><dd data-wpb="status"></dd></div>
					<div><dt>人數</dt><dd data-wpb="result-party"></dd></div>
					<div data-wpb="result-price-row" hidden><dt>服務費用</dt><dd data-wpb="result-price"></dd></div>
				</dl>
				<?php render_booking_qr(); ?>
				<?php if ( ! $admin ) : ?>
					</div>
					<div class="wpb-actions">
						<a class="wpb-button wpb-secondary" data-wpb="manage-result" hidden><?php esc_html_e( '管理預約', 'wp-booking' ); ?></a>
						<a class="wpb-button wpb-secondary" data-wpb="google-calendar" target="_blank" rel="noopener noreferrer" hidden><?php esc_html_e( '加入 Google 日曆', 'wp-booking' ); ?></a>
						<button type="button" class="wpb-button wpb-secondary" data-wpb="download-ics" hidden><?php esc_html_e( '下載 ICS', 'wp-booking' ); ?></button>
						<a class="wpb-button wpb-secondary" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( '返回首頁', 'wp-booking' ); ?></a>
					</div>
				<?php endif; ?>
				<?php if ( $admin ) : ?>
					<a class="wpb-button" href="<?php echo esc_url( admin_url_for( array( 'tab' => 'bookings' ) ) ); ?>">返回預約訂單列表</a>
				<?php else : ?>
					<button class="wpb-button wpb-secondary" type="button" data-wpb="another">新增另一筆預約</button>
				<?php endif; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php else : ?>
			<p class="wpb-message" role="status">目前暫停接受新預約，請聯絡店家。</p>
		<?php endif; ?>
		<?php if ( ! $admin && ! $availability ) : ?>
			<?php render_lookup_panel(); ?>
		<?php endif; ?>
		<?php if ( ! $admin ) : ?>
			<?php powered_by(); ?>
		<?php endif; ?>
	</section>
	<?php
	return ob_get_clean();
}

function powered_by(): void {
	echo '<footer class="wpb-credit">Powered by <a href="https://wumetax.com/" rel="noopener">wumetax</a></footer>';
}

function wpb_icon( string $name ): string {
	$paths = array(
		'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		'alert' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6m0 3h.01"/>',
		'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
		'amount' => '<rect x="2" y="5" width="20" height="14" rx="3"/><circle cx="12" cy="12" r="3"/><path d="M6 12h.01m12 0h.01"/>',
		'calendar' => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M8 3v4m8-4v4M3 10h18m-13 5h2m4 0h2"/>',
		'overview' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
		'bookings' => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8m-8 4h8m-8 4h5"/>',
		'services' => '<path d="m12 3 9 5-9 5-9-5 9-5Zm-9 9 9 5 9-5M3 16l9 5 9-5"/>',
		'settings' => '<path d="M4 6h5m4 0h7M4 12h9m4 0h3M4 18h3m4 0h9"/><circle cx="11" cy="6" r="2"/><circle cx="15" cy="12" r="2"/><circle cx="9" cy="18" r="2"/>',
	);
	return isset( $paths[ $name ] ) ? '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' . $paths[ $name ] . '</svg>' : '';
}

