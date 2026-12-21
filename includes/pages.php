<?php
namespace Wumetax\Booking;

defined( 'ABSPATH' ) || exit;

const PAGES_VERSION = 1;

function page_definitions(): array {
	return array(
		'wpb_page_booking' => array( 'title' => __( '線上預約', 'wp-booking' ), 'slug' => 'booking', 'code' => '[wp_booking]' ),
		'wpb_page_lookup'  => array( 'title' => __( '查詢我的預約', 'wp-booking' ), 'slug' => 'my-booking', 'code' => '[wp_booking_lookup]' ),
	);
}

function booking_page( string $option ): ?\WP_Post {
	$post = get_post( (int) get_option( $option, 0 ) ?: -1 );
	return $post instanceof \WP_Post && 'page' === $post->post_type && ! in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ? $post : null;
}

function get_booking_page_url(): string {
	$page = booking_page( 'wpb_page_booking' );
	return $page && 'publish' === $page->post_status ? ( get_permalink( $page ) ?: home_url( '/' ) ) : home_url( '/' );
}

function ensure_default_pages() {
	return with_calendar_lock( static function () {
		foreach ( page_definitions() as $option => $definition ) {
			if ( booking_page( $option ) ) {
				continue;
			}
			// Reuse an existing published page only if its shortcode exactly matches.
			$existing = get_page_by_path( $definition['slug'], OBJECT, 'page' );
			if ( $existing && 'publish' === $existing->post_status && trim( $existing->post_content ) === $definition['code'] ) {
				update_option( $option, $existing->ID, false );
				continue;
			}
			$id = wp_insert_post( wp_slash( array(
				'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $definition['title'],
				'post_name' => wp_unique_post_slug( $definition['slug'], 0, 'publish', 'page', 0 ),
				'post_content' => $definition['code'], 'meta_input' => array( '_wpb_created_page' => $option ),
			) ), true );
			if ( is_wp_error( $id ) || ! $id ) {
				return new \WP_Error( 'wpb_page_create', __( '無法建立預設頁面，請檢查網站權限後重試。', 'wp-booking' ) );
			}
			update_option( $option, $id, false );
		}
		update_option( 'wpb_pages_version', PAGES_VERSION, false );
		return true;
	} );
}

function activate_booking( bool $network = false ): void {
	$fresh = ! get_option( SCHEMA_OPTION );
	install_schema();
	ensure_default_pages();
	if ( $fresh && ! get_option( 'wpb_wizard_done' ) && ! $network && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_ajax() && ! is_network_admin() && empty( $_REQUEST['activate-multi'] ) && 'activate-selected' !== ( $_REQUEST['action'] ?? '' ) ) {
		set_transient( 'wpb_wizard_redirect_' . get_current_user_id(), 1, 300 );
	}
}

function shortcode_button( $atts = array() ): string {
	$atts = shortcode_atts( array( 'text' => __( '立即預約', 'wp-booking' ), 'class' => '' ), $atts, 'wp_booking_button' );
	wp_enqueue_style( 'wp-booking' );
	return '<span class="wpb wpb-inline-button"><a class="wpb-button ' . esc_attr( $atts['class'] ) . '" href="' . esc_url( get_booking_page_url() ) . '">' . esc_html( $atts['text'] ) . '</a></span>';
}

function render_lookup_panel( bool $standalone = false ): void {
	if ( $standalone ) {
		echo '<div class="wpb-lookup">';
	} else {
		echo '<details class="wpb-lookup"><summary>' . esc_html__( '查看我的預約', 'wp-booking' ) . '</summary>';
	}
	render_receipt_panel();
	if ( 'required' !== booking_contact_modes()['customer_email'] ) {
		echo '<p class="wpb-help">' . esc_html__( '未填寫電子郵件的預約，請使用完成時儲存的預約憑證。', 'wp-booking' ) . '</p>';
	}
	echo $standalone ? '</div>' : '</details>';
}

function shortcode_lookup(): string {
	wp_enqueue_style( 'wp-booking' );
	ob_start();
	echo '<section class="wpb wpb-embedded"' . appearance_attributes() . '><header class="wpb-header"><h2>' . esc_html__( '查詢我的預約', 'wp-booking' ) . '</h2></header>';
	render_lookup_panel( true );
	powered_by();
	echo '</section>';
	return ob_get_clean();
}

function render_shortcode_list(): void {
	$examples = array(
		'[wp_booking]' => __( '完整線上預約', 'wp-booking' ),
		'[wp_booking_lookup]' => __( '獨立預約查詢', 'wp-booking' ),
		'[wp_booking_button text="立即預約" class=""]' => __( '導向預約頁的按鈕', 'wp-booking' ),
		'[wp_booking_availability]' => __( '僅展示可預約時段', 'wp-booking' ),
	);
	foreach ( services() as $id => $service ) {
		if ( ! empty( $service['enabled'] ) ) {
			$examples[ '[wp_booking service="' . $id . '"]' ] = $service['name'];
		}
	}
	foreach ( $examples as $code => $label ) : ?>
		<div class="wpb-code-row"><code><?php echo esc_html( $code ); ?></code><span><?php echo esc_html( $label ); ?></span><button type="button" class="wpb-admin-btn" data-wpb-copy="<?php echo esc_attr( $code ); ?>"><?php esc_html_e( '複製', 'wp-booking' ); ?></button></div>
	<?php endforeach;
}

function render_pages_admin(): void {
	foreach ( page_definitions() as $option => $definition ) :
		$page = booking_page( $option ); ?>
		<section class="wpb-admin-card">
			<h2><?php echo esc_html( $definition['title'] ); ?></h2>
			<p><?php echo esc_html( $page ? ( 'publish' === $page->post_status ? __( '已發佈', 'wp-booking' ) : __( '尚未發佈（草稿或其他狀態）', 'wp-booking' ) ) : __( '已刪除或尚未建立', 'wp-booking' ) ); ?></p>
			<?php if ( $page ) : ?>
				<p><?php echo esc_html( get_permalink( $page ) ); ?></p>
				<?php if ( 'publish' === $page->post_status ) : ?><a class="wpb-admin-btn" href="<?php echo esc_url( get_permalink( $page ) ); ?>"><?php esc_html_e( '檢視', 'wp-booking' ); ?></a><?php endif; ?>
				<a class="wpb-admin-btn" href="<?php echo esc_url( get_edit_post_link( $page->ID ) ); ?>"><?php esc_html_e( '編輯頁面', 'wp-booking' ); ?></a>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
	<section class="wpb-admin-card">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php admin_form_fields( 'pages_rebuild', 'wpb-pages_rebuild' ); ?>
			<button class="wpb-admin-btn" type="submit"><?php esc_html_e( '重新建立預設頁', 'wp-booking' ); ?></button>
			<p><?php esc_html_e( '只補建遺失頁面，不會覆蓋現有內容。', 'wp-booking' ); ?></p>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php admin_form_fields( 'pages_select', 'wpb-pages_select' ); ?>
			<label><?php esc_html_e( '改用其他頁面作為預約頁', 'wp-booking' ); ?>
			<?php wp_dropdown_pages( array( 'name' => 'booking_page', 'selected' => get_option( 'wpb_page_booking' ), 'post_status' => 'publish', 'show_option_none' => __( '選擇頁面', 'wp-booking' ) ) ); ?></label>
			<p><?php esc_html_e( '請確認頁面已加入預約短代碼。', 'wp-booking' ); ?></p>
			<label><input type="checkbox" name="delete_pages" value="1" <?php checked( get_option( 'wpb_delete_pages_on_uninstall' ), 1 ); ?>><?php esc_html_e( '解除安裝時刪除外掛建立且未修改的預設頁面', 'wp-booking' ); ?></label>
			<button class="wpb-admin-btn wpb-admin-primary" type="submit"><?php esc_html_e( '儲存', 'wp-booking' ); ?></button>
		</form>
	</section>
	<section class="wpb-admin-card"><h2><?php esc_html_e( '短代碼中心', 'wp-booking' ); ?></h2><?php render_shortcode_list(); ?></section>
	<?php
}

function save_page_selection( array $posted ) {
	$page = get_post( absint( read_field( $posted, 'booking_page' ) ) ?: -1 );
	if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
		return new \WP_Error( 'wpb_page_invalid', __( '請選擇已發佈的頁面。', 'wp-booking' ) );
	}
	update_option( 'wpb_page_booking', $page->ID, false );
	update_option( 'wpb_delete_pages_on_uninstall', (int) ( '1' === read_field( $posted, 'delete_pages' ) ), false );
	return true;
}
