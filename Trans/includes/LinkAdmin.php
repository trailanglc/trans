<?php
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Site-wide snapshot and controls; this page never traverses post bodies or calls an API. */
final class LinkAdmin {
	public const PAGE = 'trans-links';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_trans_links_control', array( self::class, 'control' ) );
		add_action( 'wp_ajax_trans_links_assist', array( self::class, 'assist' ) );
		add_action( 'admin_enqueue_scripts', static function ( string $hook ): void {
			if ( str_contains( $hook, self::PAGE ) ) {
				wp_enqueue_style( 'trans-links-admin', plugins_url( 'assets/link-admin.css', TRANS_FILE ), array(), (string) filemtime( dirname( TRANS_FILE ) . '/assets/link-admin.css' ) );
				wp_enqueue_script( 'trans-links-admin', plugins_url( 'assets/link-admin.js', TRANS_FILE ), array(), (string) filemtime( dirname( TRANS_FILE ) . '/assets/link-admin.js' ), true );
				wp_localize_script( 'trans-links-admin', 'transLinks', array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'trans_links_assist' ),
				) );
			}
		} );
	}

	public static function menu(): void {
		add_submenu_page( QueueAdmin::PAGE, 'Link nội bộ', 'Link nội bộ', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	public static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $args, admin_url( 'admin.php' ) );
	}

	public static function control(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Bạn không có quyền.' );
		}
		check_admin_referer( 'trans_links_control' );
		if ( ! LinkSync::ready() ) {
			wp_die( 'Chưa tạo được bảng dữ liệu link nội bộ.' );
		}
		$command = sanitize_key( wp_unslash( $_POST['command'] ?? '' ) );
		switch ( $command ) {
			case 'scan':
				LinkSync::request_scan( LinkSync::SCAN );
				break;
			case 'sync':
				LinkSync::request_scan( LinkSync::MANUAL );
				break;
			case 'pause':
				update_option( LinkSync::OPTION_AUTO, 0, false );
				break;
			case 'resume':
				update_option( LinkSync::OPTION_AUTO, 1, false );
				LinkSync::request_auto_scan();
				break;
			default:
				wp_die( 'Thao tác không hợp lệ.' );
		}
		wp_safe_redirect( self::url( array( 'notice' => $command ) ) );
		exit;
	}

	/** Browser assist is a separate bounded request, never in the enqueue or page-render request. */
	public static function assist(): void {
		check_ajax_referer( 'trans_links_assist', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		if ( ! LinkSync::ready() || ! Languages::resolve()->readiness()['ok'] ) {
			wp_send_json_error( array( 'message' => 'not_ready' ), 409 );
		}
		$processed = 0;
		if ( LinkSync::due() ) {
			ignore_user_abort( true );
			$processed = LinkSync::run( 10 );
		}
		wp_send_json_success( array(
			'more' => LinkSync::due(),
			'processed' => $processed,
			'lastRun' => get_option( LinkSync::OPTION_LAST_RUN, '' ),
			'progress' => get_option( LinkSync::OPTION_PROGRESS, array() ),
		) );
	}

	private static function statuses(): array {
		return array(
			'correct' => 'Đã trỏ đúng EN',
			'ready' => 'Có thể đồng bộ',
			'missing_en' => 'Chưa có bản Anh',
			'draft_en' => 'Bản Anh chưa công khai',
			'unknown' => 'Không xác định đích',
			'wrong_lang' => 'Sai ngôn ngữ hoặc đích không hợp lệ',
			'ambiguous' => 'Đích link đã thay đổi',
		);
	}

	public static function render(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Bạn không có quyền.' );
		}
		echo '<div class="wrap trans-links"><h1>Link nội bộ</h1>';
		echo Plugin::documentation_link( true );
		if ( ! LinkSync::ready() ) {
			echo '<div class="notice notice-error"><p>Chưa tạo được bảng dữ liệu link nội bộ.</p></div></div>';
			return;
		}
		if ( ! Languages::resolve()->readiness()['ok'] ) {
			echo '<div class="notice notice-warning"><p>Cần cấu hình Polylang với tiếng Việt và tiếng Anh để chạy đồng bộ.</p></div>';
		}

		$auto = LinkSync::automatic();
		$index = Schema::link_index_table();
		$work = Schema::link_work_table();
		$stats = $wpdb->get_results( "SELECT status,SUM(occurrences) AS total FROM {$index} GROUP BY status", ARRAY_A );
		$query_error = (bool) $wpdb->last_error;
		$counts = array_column( (array) $stats, 'total', 'status' );
		$waiting = $wpdb->get_var( "SELECT COUNT(*) FROM {$work}" );
		$query_error = $query_error || (bool) $wpdb->last_error;
		$request = get_option( LinkSync::OPTION_REQUEST, array() );
		$progress = get_option( LinkSync::OPTION_PROGRESS, array() );
		$in_progress = empty( $progress['finished'] ) || ( $progress['token'] ?? '' ) !== ( $request['token'] ?? '' );
		$term_progress = get_option( TermJobs::LINK_PROGRESS, array() );
		$term_pending = TermJobs::links_pending();
		$notice = sanitize_key( wp_unslash( $_GET['notice'] ?? '' ) );
		if ( in_array( $notice, array( 'scan','sync','pause','resume' ), true ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( match ( $notice ) {
				'pause' => 'Đã tạm dừng tự động thay URL. Tác vụ đồng bộ thủ công vẫn được phép chạy, lượt đang ghi có thể hoàn tất.',
				'resume' => 'Đã bật tự động đồng bộ và yêu cầu rà soát lại.',
				default => 'Đã nhận yêu cầu. Tác vụ sẽ chạy nền.',
			} ) . '</p></div>';
		}
		echo '<section class="trans-links-panel trans-links-toolbar"><div><strong>' . ( $auto ? 'Đã bật tự động đồng bộ' : 'Đã tạm dừng tự động thay link' ) . '</strong><p>Chỉ dùng URL tiếng Anh đã xác nhận từ Polylang. Không gọi API dịch.</p></div>';
		self::form( $auto ? 'pause' : 'resume', $auto ? 'Tạm dừng tự động' : 'Bật tự động', false );
		echo '</section><div class="trans-links-stats">';
		$filter = sanitize_key( wp_unslash( $_GET['status'] ?? 'attention' ) );
		$statuses = self::statuses();
		foreach ( $statuses as $status => $label ) {
			echo '<a class="trans-links-stat' . ( $filter === $status ? ' is-selected' : '' ) . '" href="' . esc_url( self::url( array( 'status' => $status ) ) ) . '"><span>' . esc_html( $label ) . '</span><strong>' . ( $query_error ? '—' : esc_html( number_format_i18n( (int) ( $counts[ $status ] ?? 0 ) ) ) ) . '</strong></a>';
		}
		echo '</div>';
		echo '<section class="trans-links-panel"><div class="trans-links-toolbar"><div><h2>Danh sách liên kết</h2><p data-links-summary data-last-run="' . esc_attr( (string) get_option( LinkSync::OPTION_LAST_RUN, '' ) ) . '">';
		echo $query_error ? 'Không truy vấn được chỉ mục.' : esc_html( sprintf( '%d bài chờ rà · %s', (int) $waiting, $in_progress ? 'Đang lập chỉ mục đến ID #' . (int) ( $progress['cursor'] ?? 0 ) : 'Đã lập chỉ mục' ) );
		if ( TermJobs::ready() ) {
			echo ' · ' . esc_html( $term_pending ? 'Đang rà mô tả danh mục/thẻ' : sprintf( 'Đã rà %d mô tả danh mục/thẻ · %d link đã đổi · %d đề xuất trong lần rà · %d link chưa đủ điều kiện · %d xung đột', (int) ( $term_progress['scanned'] ?? 0 ), (int) ( $term_progress['changed'] ?? 0 ), (int) ( $term_progress['ready'] ?? 0 ), (int) ( $term_progress['unresolved'] ?? 0 ), (int) ( $term_progress['conflicts'] ?? 0 ) ) );
		}
		echo ' · Lần chạy nền gần nhất (UTC) ' . esc_html( (string) get_option( LinkSync::OPTION_LAST_RUN, 'Chưa chạy' ) ) . '</p></div><div class="trans-links-actions">';
		self::form( 'scan', 'Rà soát toàn bộ', false );
		self::form( 'sync', 'Đồng bộ toàn bộ', true );
		echo '<a class="button" href="' . esc_url( self::url( array( 'status' => $filter ) ) ) . '">Làm mới</a></div></div>';
		$term_error = get_option( TermJobs::LINK_ERROR, '' );
		if ( $term_error ) {
			echo '<p class="notice notice-error inline">' . esc_html( 'Lỗi rà mô tả danh mục/thẻ: ' . ( is_array( $term_error ) ? ( $term_error['code'] ?? 'unknown' ) . ' · thử lại sau ' . gmdate( 'H:i:s', (int) ( $term_error['retry_at'] ?? 0 ) ) . ' UTC' : $term_error ) ) . '</p>';
		}
		$runner_error = get_option( LinkSync::OPTION_ERROR, '' );
		if ( $runner_error ) {
			echo '<p class="notice notice-error inline">' . esc_html( 'Lỗi lập chỉ mục: ' . $runner_error ) . '</p>';
		}
		echo '<p class="description" data-links-live role="status" hidden></p><p class="description">Số liệu từ lần rà gần nhất. Tác vụ đang chờ đồng bộ vẫn được giữ khi yêu cầu chỉ rà soát. Link chưa đủ điều kiện hoặc không xác định được sẽ giữ nguyên.</p>';
		echo '<nav class="trans-links-filters">';
		$filters = array( 'attention' => 'Cần xử lý', 'all' => 'Tất cả' ) + $statuses;
		if ( ! isset( $filters[ $filter ] ) ) {
			$filter = 'attention';
		}
		foreach ( $filters as $key => $label ) {
			echo '<a' . ( $filter === $key ? ' class="current" aria-current="page"' : '' ) . ' href="' . esc_url( self::url( array( 'status' => $key ) ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		$page = max( 1, min( 100000, absint( $_GET['paged'] ?? 1 ) ) );
		$where = 'attention' === $filter ? "WHERE i.status<>'correct'" : ( 'all' === $filter ? '' : $wpdb->prepare( 'WHERE i.status=%s', $filter ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT i.*,p.post_title FROM {$index} i JOIN {$wpdb->posts} p ON p.ID=i.post_id {$where} ORDER BY i.post_id DESC,i.url_hash LIMIT 31 OFFSET %d",
			( $page - 1 ) * 30
		), ARRAY_A );
		$error = (bool) $wpdb->last_error;
		echo '<table class="widefat striped trans-links-table"><thead><tr><th>Bài chứa link</th><th>URL hiện tại</th><th>Đề xuất EN</th><th>Trạng thái</th></tr></thead><tbody>';
		foreach ( array_slice( (array) $rows, 0, 30 ) as $row ) {
			$id = (int) $row['post_id'];
			$edit = current_user_can( 'edit_post', $id ) ? get_edit_post_link( $id, 'raw' ) : '';
			echo '<tr><td>';
			$title = $row['post_title'] ?: '#' . $id;
			echo $edit ? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : esc_html( $title );
			echo '<div class="description">#' . $id . ' · ' . (int) $row['occurrences'] . ' vị trí</div></td><td><code>' . esc_html( $row['url'] ) . '</code></td><td>' . ( $row['suggested_url'] ? '<code>' . esc_html( $row['suggested_url'] ) . '</code>' : '—' ) . '</td>';
			echo '<td><span class="trans-link-badge is-' . esc_attr( $row['status'] ) . '">' . esc_html( $statuses[ $row['status'] ] ?? $row['status'] ) . '</span>';
			if ( ! empty( $row['reason'] ) && 'correct' !== $row['status'] ) {
				echo '<div class="description">' . esc_html( $row['reason'] ) . '</div>';
			}
			if ( (int) $row['source_id'] > 0 ) {
				echo '<div class="description">' . esc_html( $row['object_type'] ) . ' #' . (int) $row['source_id'] . '</div>';
			}
			echo '</td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="4">' . ( $error ? 'Không đọc được danh sách.' : 'Không có link phù hợp trong chỉ mục hiện tại.' ) . '</td></tr>';
		}
		echo '</tbody></table><div class="trans-links-actions trans-links-pagination">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'status' => $filter, 'paged' => $page - 1 ) ) ) . '">Trang trước</a>';
		}
		if ( count( (array) $rows ) > 30 ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'status' => $filter, 'paged' => $page + 1 ) ) ) . '">Trang sau</a>';
		}
		echo '</div></section>';
		self::render_logs();
		echo '<details class="trans-links-panel"><summary>Hướng dẫn chạy nền</summary><p>WP-Cron tự chạy khi có thay đổi. Trên production nên có system cron gọi WP-Cron định kỳ. Có thể chạy độc lập bằng <code>wp trans links --limit=10</code> nếu hosting hỗ trợ WP-CLI. Tác vụ này không phụ thuộc công tắc worker dịch.</p></details></div>';
	}

	private static function form( string $command, string $label, bool $primary ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="trans_links_control"><input type="hidden" name="command" value="' . esc_attr( $command ) . '">';
		wp_nonce_field( 'trans_links_control', '_wpnonce', false );
		echo '<button class="button' . ( $primary ? ' button-primary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
	}

	private static function render_logs(): void {
		global $wpdb;
		$page = max( 1, min( 100000, absint( $_GET['log_page'] ?? 1 ) ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Schema::link_logs_table() . ' ORDER BY id DESC LIMIT 11 OFFSET %d', ( $page - 1 ) * 10 ), ARRAY_A );
		$error = (bool) $wpdb->last_error;
		echo '<section class="trans-links-panel"><h2>Nhật ký cập nhật</h2><p class="description">Lưu 30 ngày · Thời gian UTC · Ẩn giá trị query và fragment trong nhật ký.</p>';
		foreach ( array_slice( (array) $rows, 0, 10 ) as $row ) {
			$id = (int) $row['post_id'];
			$code = match ( $row['code'] ) {
				'updated' => 'Đã đổi URL',
				'content_changed' => 'Bài vừa thay đổi, sẽ rà lại',
				'write_error' => 'Lỗi ghi dữ liệu, sẽ thử lại',
				default => $row['code'],
			};
			echo '<details class="trans-links-log"><summary><strong>' . esc_html( $code ) . '</strong> · Bài #' . $id . ' · ' . esc_html( $row['created_at'] ) . '</summary>';
			$data = json_decode( $row['details'], true ) ?: array();
			if ( 'updated' === $row['code'] ) {
				foreach ( $data as $item ) {
					echo '<p><code>' . esc_html( $item['from'] ) . '</code> → <code>' . esc_html( $item['to'] ) . '</code> (' . (int) $item['count'] . ' vị trí)</p>';
				}
			} else {
				echo '<pre>' . esc_html( wp_json_encode( $data, JSON_PRETTY_PRINT ) ) . '</pre>';
			}
			echo '</details>';
		}
		if ( ! $rows ) {
			echo '<p>' . ( $error ? 'Không đọc được nhật ký.' : 'Chưa có nhật ký cập nhật.' ) . '</p>';
		}
		echo '<div class="trans-links-actions trans-links-pagination">';
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'log_page' => $page - 1 ) ) ) . '">Nhật ký trước</a>';
		}
		if ( count( (array) $rows ) > 10 ) {
			echo '<a class="button" href="' . esc_url( self::url( array( 'log_page' => $page + 1 ) ) ) . '">Nhật ký sau</a>';
		}
		echo '</div></section>';
	}
}
