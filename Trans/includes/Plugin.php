<?php
/**
 * Bootstrap. Frontend chỉ gắn hook menu/footer theo ngôn ngữ.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Điểm khởi động plugin.
 */
final class Plugin {

	/**
	 * Đăng ký hook quản trị khi PHP đủ phiên bản.
	 */
	public static function boot(): void {
		if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
			add_action( 'admin_notices', array( self::class, 'render_php_notice' ) );
			return;
		}

		add_action( 'plugins_loaded', array( Schema::class, 'migrate' ), 20 );
		add_action( 'plugins_loaded', array( Credentials::class, 'protect_stored' ), 21 );
		add_action( 'admin_menu', array( Settings::class, 'register_page' ) );
		add_action( 'admin_menu', array( ThemeChromeAdmin::class, 'register_page' ) );
		add_action( 'admin_menu', array( BatchAdmin::class, 'register_menu' ) );
		add_action( 'admin_init', array( Settings::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( Settings::class, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( ThemeChromeAdmin::class, 'enqueue' ) );
		add_filter( 'post_row_actions', array( PostAction::class, 'row' ), 10, 2 );
		add_filter( 'page_row_actions', array( PostAction::class, 'row' ), 10, 2 );
		add_action( 'admin_post_trans_enqueue', array( PostAction::class, 'handle' ) );
		add_action( 'admin_post_trans_propose', array( PostAction::class, 'handle_propose' ) );
		add_action( 'admin_post_trans_apply_proposal', array( PostAction::class, 'handle_apply' ) );
		add_action( 'admin_post_trans_reject_proposal', array( PostAction::class, 'handle_reject' ) );
		add_action( 'admin_post_trans_bulk_create', array( BatchAdmin::class, 'handle_create' ) );
		add_action( 'admin_post_trans_bulk_continue', array( BatchAdmin::class, 'handle_continue' ) );
		add_action( 'admin_post_trans_bulk_start', array( BatchAdmin::class, 'handle_start' ) );
		add_action( 'admin_post_trans_bulk_cancel', array( BatchAdmin::class, 'handle_cancel' ) );
		add_action( 'admin_post_trans_bulk_save_budget', array( BatchAdmin::class, 'handle_save_budget' ) );
		add_action( 'admin_post_trans_chrome_preview_menu', array( ThemeChromeAdmin::class, 'handle_preview_menu' ) );
		add_action( 'admin_post_trans_chrome_sync_menu', array( ThemeChromeAdmin::class, 'handle_sync_menu' ) );
		add_action( 'admin_post_trans_chrome_assign_menu', array( ThemeChromeAdmin::class, 'handle_assign_menu' ) );
		add_action( 'admin_post_trans_chrome_preview_relabel', array( ThemeChromeAdmin::class, 'handle_preview_relabel' ) );
		add_action( 'admin_post_trans_chrome_apply_relabel', array( ThemeChromeAdmin::class, 'handle_apply_relabel' ) );
		add_action( 'admin_post_trans_chrome_footer', array( ThemeChromeAdmin::class, 'handle_footer' ) );
		add_action( 'admin_post_trans_chrome_refresh_links', array( ThemeChromeAdmin::class, 'handle_refresh_links' ) );
		add_action( 'admin_post_trans_chrome_audit_links', array( ThemeChromeAdmin::class, 'handle_audit_links' ) );
		add_action( 'admin_post_trans_chrome_save_labels', array( ThemeChromeAdmin::class, 'handle_save_labels' ) );
		add_action( 'admin_post_trans_chrome_suggest_labels', array( ThemeChromeAdmin::class, 'handle_suggest_labels' ) );
		add_action( 'admin_post_trans_chrome_dismiss_labels_preview', array( ThemeChromeAdmin::class, 'handle_dismiss_labels_preview' ) );
		add_action( 'admin_post_trans_en_link_preview', array( EnLinkScan::class, 'handle_preview' ) );
		add_action( 'admin_post_trans_en_link_apply', array( EnLinkScan::class, 'handle_apply' ) );
		add_action( 'admin_post_trans_en_link_dismiss', array( EnLinkScan::class, 'handle_dismiss' ) );
		add_action( 'admin_post_trans_delete_api_key', array( Settings::class, 'delete_key' ) );
		add_action( 'admin_post_trans_check_connection', array( Settings::class, 'check_connection' ) );
		add_action( 'admin_post_trans_load_models', array( Settings::class, 'load_models' ) );
		add_action( 'wp_ajax_trans_delete_api_key', array( Settings::class, 'ajax_delete_key' ) );
		add_action( 'wp_ajax_trans_check_connection', array( Settings::class, 'ajax_check_connection' ) );
		add_action( 'wp_ajax_trans_load_models', array( Settings::class, 'ajax_load_models' ) );
		add_action( 'admin_notices', array( PostAction::class, 'notice' ) );
		add_action( 'edit_form_after_title', array( PostAction::class, 'review_box' ) );
		add_action( 'trans_process_queue', array( Worker::class, 'cron' ) );

		MenuFrontend::register();
		FooterSync::register();
		ThemeChromeLabels::register();
		Canonical::register();
		EnLinkScan::register();
		EnNav::register_cache_hooks();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}
	}

	/**
	 * Báo PHP thấp hơn mức plugin khai báo.
	 */
	public static function render_php_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html(
			sprintf(
				/* translators: %s: current PHP version. */
				__( 'Trans cần PHP 8.3 trở lên. Máy này đang chạy PHP %s.', 'trans' ),
				PHP_VERSION
			)
		);
		echo '</p></div>';
	}
}
