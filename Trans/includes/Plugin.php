<?php
/**
 * Bootstrap. Frontend chỉ gắn hook menu/footer theo ngôn ngữ.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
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

	public const DOCS_URL = 'https://github.com/trailanglc/trans/wiki/T%C3%A0i-Li%E1%BB%87u-H%C6%B0%E1%BB%9Bng-D%E1%BA%ABn-C%C3%A0i-%C4%90%E1%BA%B7t-V%C3%A0-S%E1%BB%AD-D%E1%BB%A5ng';

	/** A navigation link only: no remote request during admin rendering. */
	public static function documentation_link( bool $page_action = false ): string {
		return '<a' . ( $page_action ? ' class="page-title-action"' : '' ) . ' href="' . esc_url( self::DOCS_URL ) . '" target="_blank" rel="noopener noreferrer">'
			. esc_html__( 'Tài liệu', 'trans' ) . '</a>';
	}

	/**
	 * Đăng ký hook quản trị khi PHP đủ phiên bản.
	 */
	public static function boot(): void {
		if ( version_compare( PHP_VERSION, '8.3', '<' ) ) {
			add_action( 'admin_notices', array( self::class, 'render_php_notice' ) );
			return;
		}

		add_action( 'admin_init', static function () {
			if ( ! wp_doing_ajax() && current_user_can( 'manage_options' ) && ! get_option( 'trans_job_log_imported' ) ) {
				JobLog::import_previous();
			}
		} );
		add_action( 'wp_scheduled_delete', array( JobLog::class, 'prune' ) );
		register_activation_hook( TRANS_FILE, array( Schema::class, 'repair' ) );
		register_deactivation_hook( TRANS_FILE, array( self::class, 'deactivate' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy_content' ) );
		add_action( 'plugins_loaded', array( Schema::class, 'migrate' ), 20 );
		add_action( 'plugins_loaded', array( Credentials::class, 'protect_stored' ), 21 );
		add_filter( 'plugin_action_links_' . plugin_basename( TRANS_FILE ), array( self::class, 'plugin_action_links' ) );
		add_filter( 'plugin_row_meta', array( self::class, 'plugin_row_meta' ), 10, 2 );
		add_action( 'admin_menu', array( QueueAdmin::class, 'register_menu' ) );
		add_action( 'admin_menu', array( Settings::class, 'register_page' ) );
		add_action( 'admin_menu', array( ThemeChromeAdmin::class, 'register_page' ) );
		add_action( 'admin_init', array( Settings::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( Settings::class, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( ThemeChromeAdmin::class, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( QueueAdmin::class, 'enqueue' ) );
		add_filter( 'post_row_actions', array( PostAction::class, 'row' ), 10, 2 );
		add_filter( 'page_row_actions', array( PostAction::class, 'row' ), 10, 2 );
		add_action( 'admin_post_trans_enqueue', array( PostAction::class, 'handle' ) );
		add_action( 'admin_post_trans_propose', array( PostAction::class, 'handle_propose' ) );
		add_action( 'admin_post_trans_queue_retranslate', array( QueueAdmin::class, 'handle_retranslate' ) );
		add_action( 'wp_ajax_trans_queue_retry', array( QueueAdmin::class, 'handle_retry' ) );
		add_action( 'admin_post_trans_queue_retry', array( QueueAdmin::class, 'handle_retry' ) );
		add_action( 'admin_post_trans_queue_cancel', array( QueueAdmin::class, 'handle_cancel' ) );
		add_action( 'admin_post_trans_queue_save_limit', array( QueueAdmin::class, 'handle_save_limit' ) );
		add_action( 'admin_post_trans_queue_group', array( QueueAdmin::class, 'handle_group' ) );
		add_action( 'admin_post_trans_queue_toggle', array( QueueAdmin::class, 'handle_toggle' ) );
		add_action( 'admin_post_trans_queue_reschedule', array( QueueAdmin::class, 'handle_reschedule' ) );
		add_action( 'wp_ajax_trans_queue_assist', array( QueueAdmin::class, 'ajax_assist' ) );
		add_action( 'wp_ajax_trans_queue_poll', array( QueueAdmin::class, 'ajax_poll' ) );
		add_action( 'wp_ajax_trans_queue_search_posts', array( QueueAdmin::class, 'ajax_search_posts' ) );
		add_action( 'wp_ajax_trans_queue_missing_list', array( QueueAdmin::class, 'ajax_missing_list' ) );
		add_action( 'wp_ajax_trans_queue_group', array( QueueAdmin::class, 'ajax_queue_group' ) );
		add_action( 'admin_post_trans_apply_proposal', array( PostAction::class, 'handle_apply' ) );
		add_action( 'admin_post_trans_reject_proposal', array( PostAction::class, 'handle_reject' ) );
		add_action( 'admin_post_trans_chrome_preview_menu', array( ThemeChromeAdmin::class, 'handle_preview_menu' ) );
		add_action( 'admin_post_trans_chrome_sync_menu', array( ThemeChromeAdmin::class, 'handle_sync_menu' ) );
		add_action( 'admin_post_trans_chrome_assign_menu', array( ThemeChromeAdmin::class, 'handle_assign_menu' ) );
		add_action( 'admin_post_trans_chrome_preview_relabel', array( ThemeChromeAdmin::class, 'handle_preview_relabel' ) );
		add_action( 'admin_post_trans_chrome_apply_relabel', array( ThemeChromeAdmin::class, 'handle_apply_relabel' ) );
		add_action( 'admin_post_trans_chrome_footer', array( ThemeChromeAdmin::class, 'handle_footer' ) );
		add_action( 'admin_post_trans_chrome_publish_footer', array( ThemeChromeAdmin::class, 'handle_publish_footer' ) );
		add_action( 'admin_post_trans_chrome_refresh_links', array( ThemeChromeAdmin::class, 'handle_refresh_links' ) );
		add_action( 'admin_post_trans_chrome_audit_links', array( ThemeChromeAdmin::class, 'handle_audit_links' ) );
		add_action( 'admin_post_trans_chrome_save_labels', array( ThemeChromeAdmin::class, 'handle_save_labels' ) );
		add_action( 'admin_post_trans_chrome_save_language_switcher', array( ThemeChromeAdmin::class, 'handle_save_language_switcher' ) );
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
		// Core may spawn before the admin enqueue handler, including on ordinary page loads.
		add_filter( 'cron_request', array( Queue::class, 'filter_cron_request_loopback' ) );
		add_action( Queue::CRON_HOOK, array( Worker::class, 'cron' ) );
		// Repair a lost single event even if the previous worker died before its finally block.
		add_action( LinkSync::WATCHDOG, array( Queue::class, 'schedule_if_needed' ), 5 );

		Updater::register();
		MenuFrontend::register();
		LanguageSwitcher::register();
		FooterSync::register();
		ThemeChromeLabels::register();
		FrontendLabels::register();
		Canonical::register();
		CategoryPermalinks::register();
		EnLinkScan::register();
		EnNav::register_cache_hooks();
		LinkSync::register();
		LinkAdmin::register();
		TermJobs::register();
		TermAdmin::register();
		ImageAlt::register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Cli::register();
		}
	}

	/** Stop future queue events; keep jobs, content and credentials for reactivation. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( Queue::CRON_HOOK );
	}

	/** Suggested text for the site operator to adapt, not a published policy. */
	public static function privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'Trans gửi các đoạn nội dung được chọn dịch (có thể gồm tiêu đề, mô tả, văn bản, nhãn giao diện, thuật ngữ và ngữ cảnh SEO) cùng thông tin xác thực API tới nhà cung cấp AI do quản trị viên cấu hình. Kiểm tra kết nối và tải danh sách model cũng liên hệ nhà cung cấp. Chính sách lưu trữ và xử lý dữ liệu bên ngoài phụ thuộc vào dịch vụ được chọn.', 'trans' ) . '</p>';
		$text .= '<p>' . esc_html__( 'Website lưu bản dịch, đề xuất, cache, cấu hình và nhật ký công việc để quản lý bản dịch. Nhật ký lỗi dịch và nhật ký link có thời hạn dọn định kỳ 30 ngày khi cron hoạt động; dữ liệu khác không tự xóa theo thời hạn này. Quản trị viên có thể xóa API key đã lưu trong Cài đặt → Trans. Tắt hoặc gỡ Trans không tự xóa bản dịch và dữ liệu đã lưu.', 'trans' ) . '</p>';
		$text .= '<p>' . esc_html__( 'Kiểm tra cập nhật Trans dùng GitHub Releases công khai và gửi thông tin HTTP/IP thông thường; không gửi API key AI hay nội dung dịch.', 'trans' ) . '</p>';
		wp_add_privacy_policy_content( 'Trans', $text );
	}

	/**
	 * Liên kết nhanh dưới tên plugin trên Plugins.
	 *
	 * @param list<string> $links
	 * @return list<string>
	 */
	public static function plugin_action_links( array $links ): array {
		$extra = array();
		if ( current_user_can( 'edit_posts' ) ) {
			$extra[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . QueueAdmin::PAGE ) ) . '">'
				. esc_html__( 'Hàng đợi dịch', 'trans' ) . '</a>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			$extra[] = '<a href="' . esc_url( admin_url( 'options-general.php?page=' . Settings::PAGE ) ) . '">'
				. esc_html__( 'Cài đặt', 'trans' ) . '</a>';
			$extra[] = '<a href="' . esc_url( admin_url( 'options-general.php?page=' . ThemeChromeAdmin::PAGE ) ) . '">'
				. esc_html__( 'Menu & Footer', 'trans' ) . '</a>';
		}
		return array_merge( $extra, $links );
	}

	/** Add the documentation to Trans's description column only. */
	public static function plugin_row_meta( array $links, string $plugin_file ): array {
		if ( plugin_basename( TRANS_FILE ) === $plugin_file ) {
			$links[] = self::documentation_link();
		}
		return $links;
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
