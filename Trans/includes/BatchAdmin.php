<?php
/**
 * Admin Bulk Translation + Review & Estimate (M4.1/M4.2).
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BatchAdmin {

	public const PAGE = 'trans-bulk';

	/**
	 * Bulk live còn khóa — tạm ẩn menu Tools. Bật lại khi mở pilot Agnes.
	 */
	public static function menu_enabled(): bool {
		return (bool) apply_filters( 'trans_bulk_menu_enabled', false );
	}

	public static function register_menu(): void {
		if ( ! self::menu_enabled() ) {
			return;
		}
		add_management_page(
			__( 'Trans Bulk', 'trans' ),
			__( 'Trans Bulk', 'trans' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	private static function require_menu_enabled(): void {
		if ( ! self::menu_enabled() ) {
			wp_die( esc_html__( 'Bulk tạm ẩn — Start live còn khóa.', 'trans' ) );
		}
	}

	public static function handle_create(): void {
		if ( ! Capabilities::can_manage_bulk() ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		self::require_menu_enabled();
		check_admin_referer( 'trans_bulk_create' );

		$types = isset( $_POST['post_types'] ) && is_array( $_POST['post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['post_types'] ) )
			: Capabilities::bulk_post_types();
		$mode  = isset( $_POST['mode'] ) ? sanitize_key( (string) wp_unslash( $_POST['mode'] ) ) : Batch::MODE_MISSING;
		$search = isset( $_POST['search'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['search'] ) ) : '';
		$budget_raw = isset( $_POST['budget_cap_usd'] ) ? trim( (string) wp_unslash( $_POST['budget_cap_usd'] ) ) : '';
		$budget     = null;
		$has_budget = array_key_exists( 'budget_cap_usd', $_POST );
		if ( $has_budget && '' !== $budget_raw && is_numeric( $budget_raw ) ) {
			$budget = (int) round( ( (float) $budget_raw ) * 1_000_000 );
		} elseif ( ! $has_budget || '' === $budget_raw ) {
			$budget = Batch::default_budget_micros();
		}

		$batch = Batch::create(
			get_current_user_id(),
			array(
				'mode'              => $mode,
				'post_types'        => $types,
				'search'            => $search,
				'selection_mode'    => 'query',
				'budget_cap_micros' => $budget,
				'concurrency'       => 1,
			)
		);
		if ( null === $batch ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'trans_bulk' => 'create_failed' ), admin_url( 'tools.php' ) ) );
			exit;
		}

		// Chỉ tạo + một chunk snapshot — resume trên Review.
		Batch::materialize_chunk( (int) $batch['id'], Batch::CHUNK );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => self::PAGE,
					'batch_id' => (int) $batch['id'],
					'view'     => 'review',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	public static function handle_continue(): void {
		if ( ! Capabilities::can_manage_bulk() ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		self::require_menu_enabled();
		$batch_id = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		check_admin_referer( 'trans_bulk_continue_' . $batch_id );
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			wp_safe_redirect( admin_url( 'tools.php?page=' . self::PAGE ) );
			exit;
		}
		if ( Batch::STATUS_PREPARING === (string) $batch['status'] ) {
			Batch::materialize_chunk( $batch_id, Batch::CHUNK );
		} elseif ( Batch::STATUS_ESTIMATING === (string) $batch['status'] ) {
			BatchEstimate::run_chunk( $batch_id, 100 );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => self::PAGE,
					'batch_id' => $batch_id,
					'view'     => 'review',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	public static function handle_start(): void {
		if ( ! Capabilities::can_manage_bulk() ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		self::require_menu_enabled();
		$batch_id = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		check_admin_referer( 'trans_bulk_start_' . $batch_id );
		$result = BatchDispatch::start( $batch_id, get_current_user_id() );
		if ( $result['ok'] ) {
			BatchDispatch::enqueue_chunk( $batch_id, 20 );
			BatchDispatch::work_chunk( $batch_id, 10 );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE,
					'batch_id'   => $batch_id,
					'view'       => 'review',
					'trans_bulk' => $result['ok'] ? 'started' : $result['code'],
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	public static function handle_cancel(): void {
		if ( ! Capabilities::can_manage_bulk() ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		self::require_menu_enabled();
		$batch_id = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		check_admin_referer( 'trans_bulk_cancel_' . $batch_id );
		BatchDispatch::request_cancel( $batch_id, get_current_user_id() );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE,
					'batch_id'   => $batch_id,
					'view'       => 'review',
					'trans_bulk' => 'cancelled',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	public static function handle_save_budget(): void {
		if ( ! Capabilities::can_manage_bulk() ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		self::require_menu_enabled();
		$batch_id = isset( $_POST['batch_id'] ) ? absint( $_POST['batch_id'] ) : 0;
		check_admin_referer( 'trans_bulk_budget_' . $batch_id );
		$raw = isset( $_POST['budget_cap_usd'] ) ? trim( (string) wp_unslash( $_POST['budget_cap_usd'] ) ) : '';
		$cap = null;
		if ( '' !== $raw && is_numeric( $raw ) && (float) $raw > 0 ) {
			$cap = (int) round( ( (float) $raw ) * 1_000_000 );
		}
		Batch::update( $batch_id, array( 'budget_cap_micros' => $cap ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'       => self::PAGE,
					'batch_id'   => $batch_id,
					'view'       => 'review',
					'trans_bulk' => 'budget_saved',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	public static function render(): void {
		if ( ! Capabilities::can_manage_bulk() ) {
			wp_die( esc_html__( 'Bạn không có quyền xem trang này.', 'trans' ) );
		}
		if ( ! self::menu_enabled() ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Trans Bulk Translation', 'trans' ) . '</h1>';
			echo '<div class="notice notice-info"><p>' . esc_html__(
				'Bulk tạm ẩn — Start live còn khóa. Dùng dịch lẻ và Trans Menu & Footer trong giai đoạn M3.S.',
				'trans'
			) . '</p></div></div>';
			return;
		}

		$view     = isset( $_GET['view'] ) ? sanitize_key( (string) wp_unslash( $_GET['view'] ) ) : 'create';
		$batch_id = isset( $_GET['batch_id'] ) ? absint( $_GET['batch_id'] ) : 0;

		echo '<div class="wrap">';
		echo '<h1>' . esc_html__( 'Trans Bulk Translation', 'trans' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'M4.3: Fake Start + reservation HTTP (live Start vẫn khóa).', 'trans' ) . '</p>';

		if ( 'review' === $view && $batch_id > 0 ) {
			self::render_review( $batch_id );
		} else {
			self::render_create();
		}
		echo '</div>';
	}

	private static function render_create(): void {
		$types = Capabilities::bulk_post_types();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'trans_bulk_create' );
		echo '<input type="hidden" name="action" value="trans_bulk_create" />';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th>' . esc_html__( 'Loại nội dung', 'trans' ) . '</th><td>';
		foreach ( $types as $type ) {
			echo '<label style="margin-right:12px"><input type="checkbox" name="post_types[]" value="' . esc_attr( $type ) . '" checked /> ' . esc_html( $type ) . '</label>';
		}
		echo '</td></tr>';
		echo '<tr><th><label for="trans-bulk-mode">' . esc_html__( 'Chế độ', 'trans' ) . '</label></th><td>';
		echo '<select name="mode" id="trans-bulk-mode">';
		echo '<option value="missing">' . esc_html__( 'Translate missing (mặc định)', 'trans' ) . '</option>';
		echo '<option value="outdated">' . esc_html__( 'Update outdated (proposal)', 'trans' ) . '</option>';
		echo '<option value="smart">' . esc_html__( 'Smart sync', 'trans' ) . '</option>';
		echo '</select></td></tr>';
		echo '<tr><th><label for="trans-bulk-search">' . esc_html__( 'Tìm title / ID', 'trans' ) . '</label></th><td>';
		echo '<input type="text" class="regular-text" name="search" id="trans-bulk-search" value="" /></td></tr>';
		echo '<tr><th><label for="trans-bulk-budget">' . esc_html__( 'Budget cap (USD, tùy chọn)', 'trans' ) . '</label></th><td>';
		$def     = Batch::default_budget_micros();
		$def_usd = null !== $def ? (string) ( $def / 1_000_000 ) : '';
		echo '<input type="text" class="regular-text" name="budget_cap_usd" id="trans-bulk-budget" value="' . esc_attr( $def_usd ) . '" placeholder="ví dụ 5.00" />';
		echo '<p class="description">' . esc_html__( 'Mặc định lấy từ Settings khi để trống ô lúc tạo (override form). Live Start bắt buộc có cap.', 'trans' ) . '</p>';
		echo '</td></tr>';
		echo '</tbody></table>';
		submit_button( __( 'Tạo batch', 'trans' ) );
		echo '</form>';
	}

	private static function render_review( int $batch_id ): void {
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Không tìm thấy batch.', 'trans' ) . '</p></div>';
			return;
		}

		$status = (string) $batch['status'];
		$snap_done = Batch::STATUS_PREPARING !== $status;
		$est_done  = Batch::estimate_done( $batch );
		$gate      = Batch::start_gate( $batch );

		echo '<h2>' . esc_html( sprintf( __( 'Batch #%d — Review & Estimate', 'trans' ), $batch_id ) ) . '</h2>';

		if ( ! empty( $batch['error_code'] ) ) {
			echo '<div class="notice notice-error"><p><code>' . esc_html( (string) $batch['error_code'] ) . '</code> ';
			echo esc_html( (string) ( $batch['error_message'] ?? '' ) ) . '</p></div>';
		}

		echo '<ul>';
		echo '<li>' . esc_html__( 'Trạng thái:', 'trans' ) . ' <code>' . esc_html( $status ) . '</code></li>';
		echo '<li>' . esc_html__( 'Snapshot:', 'trans' ) . ' ';
		echo $snap_done
			? esc_html__( 'xong', 'trans' )
			: esc_html( sprintf( __( 'đang chạy — cursor %d / cutoff %d', 'trans' ), (int) $batch['snapshot_cursor'], (int) $batch['id_cutoff'] ) );
		echo '</li>';
		echo '<li>' . esc_html__( 'Estimate:', 'trans' ) . ' ';
		echo $est_done
			? esc_html__( 'xong', 'trans' )
			: ( Batch::STATUS_ESTIMATING === $status
				? esc_html( sprintf( __( 'đang chạy — cursor item %d', 'trans' ), (int) ( $batch['estimate_cursor'] ?? 0 ) ) )
				: esc_html__( 'chưa bắt đầu', 'trans' ) );
		echo '</li>';
		echo '<li>' . esc_html__( 'Mode:', 'trans' ) . ' <code>' . esc_html( (string) $batch['mode'] ) . '</code></li>';
		echo '<li>' . esc_html__( 'Tổng item:', 'trans' ) . ' ' . (int) $batch['total_items'] . '</li>';
		echo '<li>' . esc_html__( 'Cần dịch mới:', 'trans' ) . ' ' . (int) $batch['planned_translate'] . '</li>';
		echo '<li>' . esc_html__( 'Cần proposal:', 'trans' ) . ' ' . (int) $batch['planned_propose'] . '</li>';
		echo '<li>' . esc_html__( 'Skip:', 'trans' ) . ' ' . (int) $batch['planned_skip'] . '</li>';
		echo '<li>' . esc_html__( 'Done ok/skip/fail/cancel:', 'trans' ) . ' '
			. (int) $batch['done_ok'] . ' / ' . (int) $batch['done_skip'] . ' / '
			. (int) $batch['done_failed'] . ' / ' . (int) $batch['done_cancelled'] . '</li>';
		$snap = BatchBudget::snapshot( $batch_id );
		echo '<li>' . esc_html__( 'Ngân sách spent / reserved / unknown req:', 'trans' ) . ' '
			. (int) $snap['spent'] . ' / ' . (int) $snap['reserved'] . ' / ' . (int) $snap['unknown_requests'] . ' µUSD</li>';
		if ( Batch::STATUS_PAUSED === $status && 'budget_exhausted' === (string) ( $batch['error_code'] ?? '' ) ) {
			echo '<li><strong>' . esc_html__( 'Tạm dừng hết ngân sách — không tự resume.', 'trans' ) . '</strong></li>';
		}
		echo '<li>' . esc_html__( 'Segment ước tính:', 'trans' ) . ' ' . (int) $batch['segments_est'] . '</li>';
		echo '<li>' . esc_html__( 'Token in/out ước tính:', 'trans' ) . ' ' . (int) $batch['tokens_in_est'] . ' / ' . (int) $batch['tokens_out_est'] . '</li>';
		$cost = $batch['cost_est_micros'];
		if ( null === $cost || '' === $cost ) {
			echo '<li>' . esc_html__( 'Chi phí ước tính:', 'trans' ) . ' <em>' . esc_html__( 'unknown (thiếu giá — không hiện 0)', 'trans' ) . '</em></li>';
		} else {
			echo '<li>' . esc_html__( 'Chi phí ước tính (USD):', 'trans' ) . ' ' . esc_html( number_format( ( (int) $cost ) / 1_000_000, 6 ) ) . '</li>';
		}
		echo '</ul>';

		if ( in_array( $status, array( Batch::STATUS_PREPARING, Batch::STATUS_ESTIMATING ), true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:1em 0">';
			wp_nonce_field( 'trans_bulk_continue_' . $batch_id );
			echo '<input type="hidden" name="action" value="trans_bulk_continue" />';
			echo '<input type="hidden" name="batch_id" value="' . (int) $batch_id . '" />';
			submit_button(
				Batch::STATUS_PREPARING === $status
					? __( 'Tiếp tục snapshot', 'trans' )
					: __( 'Tiếp tục estimate', 'trans' ),
				'primary',
				'submit',
				false
			);
			echo '</form>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:1em 0">';
		wp_nonce_field( 'trans_bulk_budget_' . $batch_id );
		echo '<input type="hidden" name="action" value="trans_bulk_save_budget" />';
		echo '<input type="hidden" name="batch_id" value="' . (int) $batch_id . '" />';
		$cap_usd = null !== $batch['budget_cap_micros'] && (int) $batch['budget_cap_micros'] > 0
			? (string) ( ( (int) $batch['budget_cap_micros'] ) / 1_000_000 )
			: '';
		echo '<label>' . esc_html__( 'Budget cap USD', 'trans' ) . ' <input name="budget_cap_usd" value="' . esc_attr( $cap_usd ) . '" /></label> ';
		submit_button( __( 'Lưu budget', 'trans' ), 'secondary', 'submit', false );
		echo '</form>';

		if ( ! $snap_done || ! $est_done ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Chỉ báo sẵn sàng Start sau khi snapshot và estimate hoàn tất.', 'trans' ) . '</p></div>';
			echo '<p><button class="button button-primary" disabled>' . esc_html__( 'Start (chưa sẵn sàng)', 'trans' ) . '</button></p>';
		} elseif ( ! $gate['ok'] ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $gate['message'] ) . '</p></div>';
			echo '<p><button class="button button-primary" disabled>' . esc_html__( 'Start (chưa đủ điều kiện)', 'trans' ) . '</button></p>';
		} else {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Sẵn sàng Start với FakeProvider.', 'trans' ) . '</p></div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'trans_bulk_start_' . $batch_id );
			echo '<input type="hidden" name="action" value="trans_bulk_start" />';
			echo '<input type="hidden" name="batch_id" value="' . (int) $batch_id . '" />';
			submit_button( __( 'Start FakeProvider', 'trans' ), 'primary', 'submit', false );
			echo '</form>';
		}

		if ( in_array( $status, array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:1em">';
			wp_nonce_field( 'trans_bulk_cancel_' . $batch_id );
			echo '<input type="hidden" name="action" value="trans_bulk_cancel" />';
			echo '<input type="hidden" name="batch_id" value="' . (int) $batch_id . '" />';
			submit_button( __( 'Cancel (giữ draft/proposal)', 'trans' ), 'delete', 'submit', false );
			echo '</form>';
		}

		echo '<p><a href="' . esc_url( admin_url( 'tools.php?page=' . self::PAGE ) ) . '">' . esc_html__( '← Batch mới', 'trans' ) . '</a></p>';
	}
}
