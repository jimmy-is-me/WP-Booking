<?php
namespace Wumetax\Booking;

defined( 'ABSPATH' ) || exit;

function appearance_defaults(): array {
	return array( 'primary' => '#111827', 'background' => '#ffffff', 'text' => '#111827', 'button_text' => '#ffffff', 'radius' => 12, 'width' => 960, 'shadow' => 'none', 'theme' => 'minimal', 'service_view' => 'list', 'calendar_view' => 'standard', 'inherit_font' => 1, 'progress' => 1, 'summary' => 1 );
}

function appearance(): array {
	return array_replace( appearance_defaults(), (array) get_option( 'wpb_appearance', array() ) );
}

function save_appearance( array $posted ) {
	if ( '1' === read_field( $posted, 'reset' ) ) {
		delete_option( 'wpb_appearance' );
		return true;
	}
	$values = appearance_defaults();
	foreach ( array( 'primary', 'background', 'text', 'button_text' ) as $key ) {
		$color = sanitize_hex_color( read_field( $posted, $key ) );
		if ( ! $color ) { return new \WP_Error( 'wpb_color', __( '請輸入有效的色彩。', 'wp-booking' ) ); }
		$values[ $key ] = $color;
	}
	foreach ( array( 'radius' => array( 0, 24 ), 'width' => array( 320, 1400 ) ) as $key => $limits ) {
		$number = read_field( $posted, $key );
		if ( ! ctype_digit( $number ) || (int) $number < $limits[0] || (int) $number > $limits[1] ) { return new \WP_Error( 'wpb_size', __( '請確認外觀尺寸範圍。', 'wp-booking' ) ); }
		$values[ $key ] = (int) $number;
	}
	foreach ( array( 'shadow' => array( 'none', 'light', 'standard' ), 'theme' => array( 'minimal', 'card', 'classic' ), 'service_view' => array( 'list', 'card', 'select' ), 'calendar_view' => array( 'standard', 'compact' ) ) as $key => $choices ) {
		$value = read_field( $posted, $key );
		if ( ! in_array( $value, $choices, true ) ) { return new \WP_Error( 'wpb_style', __( '請選擇有效的外觀設定。', 'wp-booking' ) ); }
		$values[ $key ] = $value;
	}
	foreach ( array( 'inherit_font', 'progress', 'summary' ) as $key ) { $values[ $key ] = (int) ( '1' === read_field( $posted, $key ) ); }
	update_option( 'wpb_appearance', $values, false );
	return true;
}

function appearance_attributes(): string {
	$a = appearance();
	$vars = '';
	foreach ( array( 'primary', 'background', 'text', 'button_text' ) as $key ) {
		$color = sanitize_hex_color( $a[ $key ] );
		if ( 'background' === $key && in_array( strtolower( (string) $color ), array( '#ffffff', '#fff' ), true ) ) {
			$color = 'transparent';
		}
		$vars .= '--wpb-custom-' . str_replace( '_', '-', $key ) . ':' . ( $color ?: appearance_defaults()[ $key ] ) . ';';
	}
	$vars .= '--wpb-custom-radius:' . max( 0, min( 24, (int) $a['radius'] ) ) . 'px;--wpb-custom-width:' . max( 320, min( 1400, (int) $a['width'] ) ) . 'px;';
	$attrs = ' style="' . esc_attr( $vars ) . '" data-wpb-custom="1"';
	foreach ( array( 'theme', 'shadow', 'service_view', 'calendar_view', 'progress', 'summary', 'inherit_font' ) as $key ) {
		$attrs .= ' data-wpb-' . str_replace( '_', '-', $key ) . '="' . esc_attr( $a[ $key ] ) . '"';
	}
	return $attrs;
}

function render_appearance(): void {
	$a = appearance();
	?>
	<section class="wpb-admin-card">
		<h2><?php esc_html_e( '預約外觀設定', 'wp-booking' ); ?></h2>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" data-wpb-appearance>
			<?php admin_form_fields( 'appearance', 'wpb-appearance' ); ?>
			<div class="wpb-appearance-grid">
				<div>
				<?php foreach ( array( 'primary' => '品牌主色', 'background' => '背景顏色', 'text' => '文字顏色', 'button_text' => '按鈕文字' ) as $key => $label ) : ?><label><?php echo esc_html( $label ); ?><input type="color" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $a[ $key ] ); ?>"></label><?php endforeach; ?>
				<?php wizard_input( 'radius', __( '圓角（px）', 'wp-booking' ), $a, 'number', 'min="0" max="24" required' ); wizard_input( 'width', __( '最大寬度（px）', 'wp-booking' ), $a, 'number', 'min="320" max="1400" required' ); ?>
				<?php foreach ( array( 'theme' => array( '外觀', 'minimal' => '極簡', 'card' => '卡片', 'classic' => '經典' ), 'shadow' => array( '陰影', 'none' => '無', 'light' => '輕微', 'standard' => '標準' ), 'service_view' => array( '服務顯示', 'list' => '列表', 'card' => '卡片', 'select' => '下拉選單' ), 'calendar_view' => array( '日曆', 'standard' => '標準', 'compact' => '精簡' ) ) as $key => $options ) : ?><label><?php echo esc_html( array_shift( $options ) ); ?><select name="<?php echo esc_attr( $key ); ?>"><?php foreach ( $options as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $a[ $key ], $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
				<?php foreach ( array( 'inherit_font' => '繼承網站字體', 'progress' => '顯示進度條', 'summary' => '顯示側邊摘要' ) as $key => $label ) : ?><label><input type="checkbox" value="1" name="<?php echo esc_attr( $key ); ?>" <?php checked( $a[ $key ], 1 ); ?>><?php echo esc_html( $label ); ?></label><?php endforeach; ?>
				<button class="wpb-admin-btn wpb-admin-primary"><?php esc_html_e( '儲存外觀', 'wp-booking' ); ?></button>
				<button name="reset" value="1" formnovalidate class="wpb-admin-btn"><?php esc_html_e( '恢復預設', 'wp-booking' ); ?></button>
				</div>
				<div><button type="button" class="wpb-admin-btn" data-wpb-preview-toggle><?php esc_html_e( '切換電腦／手機預覽', 'wp-booking' ); ?></button>
					<div class="wpb wpb-embedded wpb-preview" <?php echo appearance_attributes(); ?>>
						<header class="wpb-header"><h2><?php esc_html_e( '線上預約', 'wp-booking' ); ?></h2></header>
						<div class="wpb-wizard"><div class="wpb-stage"><h3><?php esc_html_e( '選擇服務', 'wp-booking' ); ?></h3><div class="wpb-services"><button type="button" class="wpb-service" aria-pressed="true"><?php esc_html_e( '服務名稱 · 60 分鐘', 'wp-booking' ); ?></button><button type="button" class="wpb-service"><?php esc_html_e( '另一項服務', 'wp-booking' ); ?></button></div><p><button type="button" class="wpb-button"><?php esc_html_e( '下一步', 'wp-booking' ); ?></button></p></div></div>
					</div>
				</div>
			</div>
		</form>
	</section>
	<?php
}
