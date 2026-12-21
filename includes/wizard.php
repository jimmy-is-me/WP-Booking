<?php
namespace Wumetax\Booking;

defined( 'ABSPATH' ) || exit;

function maybe_redirect_wizard(): void {
	$key = 'wpb_wizard_redirect_' . get_current_user_id();
	if ( ! current_user_can( 'manage_options' ) || wp_doing_ajax() || is_network_admin() || ! get_transient( $key ) ) {
		return;
	}
	delete_transient( $key );
	if ( ! get_option( 'wpb_wizard_done' ) && empty( $_GET['activate-multi'] ) ) {
		wp_safe_redirect( admin_url_for( array( 'tab' => 'wizard' ) ) );
		exit;
	}
}

function wizard_hours_text( array $hours ): string {
	return implode( ', ', array_map( static function ( $range ) { return clock_label( $range[0] ) . '-' . clock_label( $range[1] ); }, $hours ) );
}

function wizard_settings_payload(): array {
	$config = settings();
	$values = array();
	foreach ( array( 'lead_minutes', 'horizon_days', 'notify_email', 'cancel_cutoff', 'move_cutoff', 'hold_minutes', 'self_cancel', 'self_move', 'auto_confirm', 'remind_day', 'remind_soon' ) as $key ) {
		$values[ $key ] = (string) $config[ $key ];
	}
	$values['closed'] = implode( "\n", $config['closed'] );
	$values['hours'] = array_map( __NAMESPACE__ . '\\wizard_hours_text', $config['week'] );
	$values['contact_fields'] = booking_contact_modes();
	$overrides = array();
	foreach ( $config['date_hours'] as $date => $hours ) {
		$overrides[] = $date . ' ' . wizard_hours_text( $hours );
	}
	$values['date_hours'] = implode( "\n", $overrides );
	return $values;
}

function wizard_validate( int $step, array $posted ) {
	$data = array();
	switch ( $step ) {
		case 2:
			$email = sanitize_email( read_field( $posted, 'notify_email' ) );
			if ( ! is_email( $email ) || $email !== trim( read_field( $posted, 'notify_email' ) ) ) {
				return new \WP_Error( 'wpb_wizard_email', __( '請填寫有效的通知信箱。', 'wp-booking' ) );
			}
			$data['notify_email'] = $email;
			break;
		case 3:
			$data['hours'] = array();
			for ( $i = 0; $i < 7; $i++ ) {
				$hours = read_field( (array) ( $posted['hours'] ?? array() ), (string) $i );
				if ( strlen( $hours ) > 300 || is_wp_error( parse_hours( $hours ) ) ) {
					return new \WP_Error( 'wpb_wizard_hours', __( '營業時間須使用 15 分鐘刻度，且結束晚於開始。', 'wp-booking' ) );
				}
				$data['hours'][] = $hours;
			}
			$data['closed'] = sanitize_textarea_field( read_field( $posted, 'closed' ) );
			break;
		case 4:
			if ( services() ) {
				return array();
			}
			foreach ( array( 'name', 'duration', 'price', 'description' ) as $key ) {
				$data[ $key ] = sanitize_textarea_field( read_field( $posted, $key ) );
			}
			$duration = $data['duration'];
			if ( ! ctype_digit( $duration ) || (int) $duration < 15 || (int) $duration > 480 || (int) $duration % 15 || '' === $data['name'] ) {
				return new \WP_Error( 'wpb_wizard_service', __( '請填寫服務名稱及 15 至 480 分鐘的有效時長。', 'wp-booking' ) );
			}
			$data['enabled'] = '1';
			break;
		case 5:
			foreach ( array( 'horizon_days' => array( 1, 365 ), 'lead_minutes' => array( 0, 10080 ), 'cancel_cutoff' => array( 0, 10080 ), 'move_cutoff' => array( 0, 10080 ) ) as $key => $bounds ) {
				$value = read_field( $posted, $key );
				if ( ! ctype_digit( $value ) || (int) $value < $bounds[0] || (int) $value > $bounds[1] ) {
					return new \WP_Error( 'wpb_wizard_rules', __( '請確認預約規則的數值範圍。', 'wp-booking' ) );
				}
				$data[ $key ] = $value;
			}
			$data['auto_confirm'] = '1' === read_field( $posted, 'auto_confirm' ) ? '1' : '0';
			break;
		case 6:
			$data['contact_fields'] = array();
			foreach ( booking_contact_fields() as $key => $field ) {
				$mode = read_field( (array) ( $posted['contact_fields'] ?? array() ), $key );
				if ( ! in_array( $mode, array( 'required', 'optional', 'hidden' ), true ) ) {
					return new \WP_Error( 'wpb_wizard_contact', __( '請設定每個顧客資料欄位。', 'wp-booking' ) );
				}
				$data['contact_fields'][ $key ] = $mode;
			}
			break;
	}
	return $data;
}

function wizard_submit( array $posted ) {
	$state = (array) get_option( 'wpb_wizard_state', array() );
	$step = max( 1, min( 7, (int) ( $state['step'] ?? 1 ) ) );
	$direction = read_field( $posted, 'direction' );
	if ( 'restart' === $direction ) {
		update_option( 'wpb_wizard_state', array( 'step' => 1 ), false );
		return true;
	}
	if ( 'skip' === $direction ) {
		update_option( 'wpb_wizard_done', 1, false );
		return true;
	}
	if ( (int) read_field( $posted, 'step' ) !== $step ) {
		return new \WP_Error( 'wpb_wizard_step', __( '設定進度已變更，請重新整理頁面。', 'wp-booking' ) );
	}
	if ( 'back' === $direction ) {
		update_option( 'wpb_wizard_state', array( 'step' => max( 1, $step - 1 ) ), false );
		return true;
	}
	$data = wizard_validate( $step, $posted );
	$result = $data;
	if ( ! is_wp_error( $data ) ) {
		if ( 4 === $step && $data ) {
			$result = save_service( '', wp_slash( $data ), true );
		} elseif ( in_array( $step, array( 2, 3, 5, 6 ), true ) ) {
			$result = save_settings( wp_slash( array_replace( wizard_settings_payload(), $data ) ) );
			if ( true === $result && 2 === $step && '1' === read_field( $posted, 'taipei' ) ) {
				update_option( 'timezone_string', 'Asia/Taipei' );
				update_option( 'gmt_offset', 8 );
			}
		} elseif ( $step >= 6 ) {
			$result = ensure_default_pages();
		}
	}
	if ( is_wp_error( $result ) ) {
		// Only keep known, sanitized form fields; never store a nonce or arbitrary POST data.
		$draft = array();
		foreach ( array( 'notify_email', 'closed', 'name', 'duration', 'price', 'description', 'horizon_days', 'lead_minutes', 'cancel_cutoff', 'move_cutoff', 'auto_confirm', 'taipei' ) as $key ) {
			if ( isset( $posted[ $key ] ) ) { $draft[ $key ] = sanitize_textarea_field( read_field( $posted, $key ) ); }
		}
		foreach ( array( 'hours', 'contact_fields' ) as $key ) {
			if ( is_array( $posted[ $key ] ?? null ) ) {
				$draft[ $key ] = array_map( 'sanitize_text_field', array_filter( wp_unslash( $posted[ $key ] ), 'is_string' ) );
			}
		}
		update_option( 'wpb_wizard_state', array( 'step' => $step, 'draft' => $draft ), false );
		return $result;
	}
	if ( 6 === $step ) {
		$result = ensure_default_pages();
		if ( is_wp_error( $result ) ) { return $result; }
	}
	update_option( 'wpb_wizard_state', array( 'step' => min( 7, $step + 1 ) ), false );
	if ( 7 === $step ) { update_option( 'wpb_wizard_done', 1, false ); }
	return true;
}

function wizard_input( string $key, string $label, array $values, string $type = 'text', string $extra = '' ): void {
	?><label><?php echo esc_html( $label ); ?><input name="<?php echo esc_attr( $key ); ?>" type="<?php echo esc_attr( $type ); ?>" value="<?php echo esc_attr( $values[ $key ] ?? '' ); ?>" <?php echo $extra; ?>></label><?php
}

function render_setup_wizard(): void {
	$state = (array) get_option( 'wpb_wizard_state', array() );
	$step = max( 1, min( 7, (int) ( $state['step'] ?? 1 ) ) );
	$values = wizard_settings_payload();
	$values['notify_email'] = $values['notify_email'] ?: get_option( 'admin_email' );
	$values = array_replace( $values, (array) ( $state['draft'] ?? array() ) );
	$steps = array( __( '歡迎', 'wp-booking' ), __( '基本資料', 'wp-booking' ), __( '營業時間', 'wp-booking' ), __( '第一個服務', 'wp-booking' ), __( '預約規則', 'wp-booking' ), __( '顧客資料', 'wp-booking' ), __( '完成', 'wp-booking' ) );
	?>
	<section class="wpb-admin-card wpb-setup">
		<ol class="wpb-setup-steps"><?php foreach ( $steps as $i => $label ) : ?><li <?php echo $i + 1 === $step ? 'aria-current="step"' : ''; ?>><?php echo esc_html( ( $i + 1 ) . ' ' . $label ); ?></li><?php endforeach; ?></ol>
		<h2><?php echo esc_html( $steps[ $step - 1 ] ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php admin_form_fields( 'wizard', 'wpb-wizard' ); ?>
			<input type="hidden" name="step" value="<?php echo esc_attr( $step ); ?>">
			<?php if ( 1 === $step ) : ?>
				<p><?php esc_html_e( '約 3 分鐘完成基本設定：營業時間、服務、預約規則與顧客資料。已儲存的步驟會保留。', 'wp-booking' ); ?></p>
			<?php elseif ( 2 === $step ) : ?>
				<p><?php echo esc_html( sprintf( __( '目前網站時區：%s', 'wp-booking' ), wp_timezone_string() ) ); ?></p>
				<?php if ( 'Asia/Taipei' !== wp_timezone_string() ) : ?><label><input type="checkbox" name="taipei" value="1" <?php checked( $values['taipei'] ?? '', '1' ); ?>><?php esc_html_e( '將 WordPress 全站時區改為 Asia/Taipei（台北）', 'wp-booking' ); ?></label><?php endif; ?>
				<?php wizard_input( 'notify_email', __( '通知信箱', 'wp-booking' ), $values, 'email', 'required' ); ?>
			<?php elseif ( 3 === $step ) : ?>
				<button type="button" class="wpb-admin-btn" data-wpb-weekdays><?php esc_html_e( '快速套用平日 09:00–18:00', 'wp-booking' ); ?></button>
				<?php foreach ( array( '日', '一', '二', '三', '四', '五', '六' ) as $i => $day ) : ?><label><?php echo esc_html( '星期' . $day ); ?><input name="hours[<?php echo esc_attr( $i ); ?>]" value="<?php echo esc_attr( $values['hours'][ $i ] ?? '' ); ?>" placeholder="09:00-18:00"></label><?php endforeach; ?>
				<p><?php esc_html_e( '留空表示休息；多段營業時間請以逗號分隔。', 'wp-booking' ); ?></p>
				<label><?php esc_html_e( '公休日（YYYY-MM-DD，每行一日）', 'wp-booking' ); ?><textarea name="closed" rows="3"><?php echo esc_textarea( $values['closed'] ); ?></textarea></label>
			<?php elseif ( 4 === $step ) : ?>
				<?php if ( services() ) : ?><p><?php esc_html_e( '已有服務，保留既有資料。可到服務項目管理調整。', 'wp-booking' ); ?></p><?php else : ?>
					<div class="wpb-wizard-templates"><?php foreach ( array( 30 => '諮詢', 60 => '美容', 90 => '課程' ) as $duration => $name ) : ?><button type="button" class="wpb-admin-btn" data-wpb-template="<?php echo esc_attr( $name ); ?>" data-duration="<?php echo esc_attr( $duration ); ?>"><?php echo esc_html( $name . ' ' . $duration . ' 分鐘' ); ?></button><?php endforeach; ?></div>
					<?php wizard_input( 'name', __( '服務名稱', 'wp-booking' ), $values, 'text', 'required maxlength="120"' ); ?>
					<label><?php esc_html_e( '時長（分鐘）', 'wp-booking' ); ?><select name="duration"><?php for ( $n = 15; $n <= 480; $n += 15 ) : ?><option value="<?php echo esc_attr( $n ); ?>" <?php selected( $values['duration'] ?? 60, $n ); ?>><?php echo esc_html( $n ); ?></option><?php endfor; ?></select></label>
					<?php wizard_input( 'price', __( '費用（選填）', 'wp-booking' ), $values, 'number', 'min="0" max="9999999" step="1"' ); ?>
					<label><?php esc_html_e( '服務簡介（選填）', 'wp-booking' ); ?><textarea name="description" maxlength="500"><?php echo esc_textarea( $values['description'] ?? '' ); ?></textarea></label>
					<p><?php esc_html_e( '此服務將自動開放預約。', 'wp-booking' ); ?></p>
				<?php endif; ?>
			<?php elseif ( 5 === $step ) : ?>
				<?php wizard_input( 'horizon_days', __( '預約開放天數', 'wp-booking' ), $values, 'number', 'required min="1" max="365"' );
				wizard_input( 'lead_minutes', __( '最短提前時間（分鐘）', 'wp-booking' ), $values, 'number', 'required min="0" max="10080"' );
				wizard_input( 'cancel_cutoff', __( '取消截止（分鐘）', 'wp-booking' ), $values, 'number', 'required min="0" max="10080"' );
				wizard_input( 'move_cutoff', __( '改期截止（分鐘）', 'wp-booking' ), $values, 'number', 'required min="0" max="10080"' ); ?>
				<label><?php esc_html_e( '確認方式', 'wp-booking' ); ?><select name="auto_confirm"><option value="0" <?php selected( (int) $values['auto_confirm'], 0 ); ?>><?php esc_html_e( '人工確認', 'wp-booking' ); ?></option><option value="1" <?php selected( (int) $values['auto_confirm'], 1 ); ?>><?php esc_html_e( '自動確認', 'wp-booking' ); ?></option></select></label>
			<?php elseif ( 6 === $step ) : ?>
				<?php foreach ( booking_contact_fields() as $key => $field ) : ?><label><?php echo esc_html( $field['label'] ); ?><select name="contact_fields[<?php echo esc_attr( $key ); ?>]"><?php foreach ( array( 'required' => '必填', 'optional' => '選填', 'hidden' => '隱藏' ) as $mode => $label ) : ?><option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $values['contact_fields'][ $key ] ?? '', $mode ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
				<p><?php esc_html_e( '信箱非必填時，顧客若未填信箱，必須保留預約憑證才能查詢。', 'wp-booking' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( '請檢查預約頁並排除頁面快取、CDN 快取及 REST API 快取。', 'wp-booking' ); ?></p>
				<?php if ( booking_page( 'wpb_page_booking' ) && 'publish' === booking_page( 'wpb_page_booking' )->post_status ) : ?><a class="wpb-admin-btn" href="<?php echo esc_url( get_booking_page_url() ); ?>"><?php esc_html_e( '前往檢視', 'wp-booking' ); ?></a><p><?php echo esc_html( get_booking_page_url() ); ?></p><?php else : ?><a href="<?php echo esc_url( admin_url_for( array( 'tab' => 'pages' ) ) ); ?>"><?php esc_html_e( '請先建立或發佈預約頁', 'wp-booking' ); ?></a><?php endif; ?>
				<?php render_shortcode_list(); ?>
			<?php endif; ?>
			<div class="wpb-setup-actions">
				<?php if ( $step > 1 ) : ?><button formnovalidate name="direction" value="back" class="wpb-admin-btn"><?php esc_html_e( '上一步', 'wp-booking' ); ?></button><?php endif; ?>
				<button name="direction" value="next" class="wpb-admin-btn wpb-admin-primary"><?php echo esc_html( 7 === $step ? __( '完成設定', 'wp-booking' ) : __( '下一步', 'wp-booking' ) ); ?></button>
				<button formnovalidate name="direction" value="skip" class="wpb-admin-btn"><?php esc_html_e( '略過', 'wp-booking' ); ?></button>
			</div>
		</form>
		<?php if ( 7 === $step ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php admin_form_fields( 'test_mail', 'wpb-test-mail' ); ?><button class="wpb-admin-btn"><?php esc_html_e( '寄送測試信', 'wp-booking' ); ?></button></form><?php endif; ?>
	</section>
	<?php
}

function render_setup_checklist(): void {
	if ( ! current_user_can( 'manage_options' ) ) { return; }
	$config = settings();
	$page = booking_page( 'wpb_page_booking' );
	$checks = array(
		'services' => array( (bool) array_filter( services(), static function ( $item ) { return ! empty( $item['enabled'] ); } ), __( '已有開放中的服務', 'wp-booking' ) ),
		'settings' => array( (bool) array_filter( $config['week'] ), __( '已設定營業時間', 'wp-booking' ) ),
		'pages' => array( $page && 'publish' === $page->post_status, __( '預約頁已發佈', 'wp-booking' ) ),
		'wizard' => array( (bool) is_email( $config['notify_email'] ), __( '已填通知信箱', 'wp-booking' ) ),
		'notifications' => array( (bool) get_option( 'wpb_test_mail_at' ) && booking_admin_email() === get_option( 'wpb_test_mail_email' ), __( '已寄送測試信', 'wp-booking' ) ),
	);
	$done = count( array_filter( $checks, static function ( $item ) { return $item[0]; } ) );
	?>
	<details class="wpb-admin-card" <?php echo $done < count( $checks ) ? 'open' : ''; ?>><summary><?php echo esc_html( sprintf( __( '上線檢查：%d / %d 完成', 'wp-booking' ), $done, count( $checks ) ) ); ?></summary>
		<ul><?php foreach ( $checks as $tab => $item ) : ?><li><?php echo esc_html( ( $item[0] ? '✓ ' : '○ ' ) . $item[1] ); ?> <?php if ( ! $item[0] ) : ?><a href="<?php echo esc_url( admin_url_for( array( 'tab' => $tab ) ) ); ?>"><?php esc_html_e( '前往設定', 'wp-booking' ); ?></a><?php endif; ?></li><?php endforeach; ?></ul>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php admin_form_fields( 'wizard', 'wpb-wizard' ); ?><button name="direction" value="restart" class="wpb-admin-btn"><?php esc_html_e( '重新執行設定精靈', 'wp-booking' ); ?></button></form>
	</details>
	<?php
}
