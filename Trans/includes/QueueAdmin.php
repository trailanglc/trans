<?php
/**
 * Trans → Hàng đợi dịch.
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

final class QueueAdmin {

	private static ?array $initial_snapshot = null;

	public const PAGE = 'trans-queue';

	public const TAB_MISSING = 'missing';
	public const TAB_QUEUE   = 'queue';

	public static function register_menu(): void {
		add_menu_page(
			__( 'Trans Hàng đợi', 'trans' ),
			__( 'Trans', 'trans' ),
			'edit_posts',
			self::PAGE,
			array( self::class, 'render' ),
			'dashicons-translation',
			58
		);
		add_submenu_page(
			self::PAGE,
			__( 'Hàng đợi dịch', 'trans' ),
			__( 'Hàng đợi dịch', 'trans' ),
			'edit_posts',
			self::PAGE,
			array( self::class, 'render' )
		);
		add_submenu_page( self::PAGE, 'Nhật ký lỗi dịch', 'Nhật ký lỗi', 'manage_options', 'trans-errors', array( JobLog::class, 'render' ) );
	}

	public static function enqueue( string $hook ): void {
		if ( ! str_contains( $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style(
			'trans-queue-admin',
			plugins_url( 'assets/queue-admin.css', TRANS_FILE ),
			array(),
			(string) filemtime( dirname( TRANS_FILE ) . '/assets/queue-admin.css' )
		);
		wp_enqueue_script(
			'trans-queue-admin',
			plugins_url( 'assets/queue-admin.js', TRANS_FILE ),
			array(),
			(string) filemtime( dirname( TRANS_FILE ) . '/assets/queue-admin.js' ),
			true
		);
		$tab = self::current_tab();
		if ( self::TAB_QUEUE === $tab ) {
			Queue::nudge_overdue_cron();
			self::$initial_snapshot = Queue::snapshot();
		}
		$snap = self::$initial_snapshot ?? array();
		$wait = (int) ( $snap['waiting'] ?? 0 );
		$run  = (int) ( $snap['running'] ?? 0 );
		wp_localize_script(
			'trans-queue-admin',
			'transQueue',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'trans_queue_poll' ),
				'missingNonce' => wp_create_nonce( 'trans_queue_missing' ),
				'assistNonce'  => wp_create_nonce( 'trans_queue_assist' ),
				'groupNonce'   => wp_create_nonce( 'trans_queue_group' ),
				'active'       => self::TAB_QUEUE === $tab && (
					( $wait + $run ) > 0
					|| (int) ( $snap['ready'] ?? 0 ) > 0
					|| ! empty( $snap['health']['can_reschedule'] )
				),
				'pollMs'       => 5000,
				'idlePollMs'   => 10000,
				'page'         => self::PAGE,
				'tab'          => $tab,
				'slotsFree'    => (int) ( $snap['slots_free'] ?? 0 ),
				'maxWaiting'   => Queue::max_waiting(),
				'queueUrl'     => self::tab_url( self::TAB_QUEUE ),
				'i18n'         => array(
					'loading'       => __( 'Đang tải…', 'trans' ),
					'emptyDone'     => __( 'Không còn nội dung thiếu bản Anh phù hợp bộ lọc.', 'trans' ),
					'loadError'     => __( 'Không tải được danh sách. Dữ liệu gần nhất vẫn được giữ.', 'trans' ),
					'retry'         => __( 'Thử lại', 'trans' ),
					'needSelect'    => __( 'Hãy chọn ít nhất một mục.', 'trans' ),
					'overSlots'     => __( 'Đã chọn %1$d mục nhưng chỉ còn %2$d chỗ. Hãy bỏ chọn %3$d mục.', 'trans' ),
					'selectedBar'   => __( 'Đã chọn %1$d · Còn %2$d chỗ', 'trans' ),
					'enqueueBtn'    => __( 'Xếp %d mục vào hàng đợi', 'trans' ),
					'enqueued'      => __( 'Đã xếp %d mục.', 'trans' ),
					'viewQueue'     => __( 'Xem hàng đợi', 'trans' ),
					'clearSelect'   => __( 'Bỏ chọn', 'trans' ),
					'selectPage'    => __( 'Chọn trang này', 'trans' ),
					'locked'        => __( 'Không xếp được', 'trans' ),
					'pollError'     => __( 'Chưa cập nhật được trạng thái. Dữ liệu gần nhất vẫn được giữ.', 'trans' ),
					'enqueueError'  => __( 'Không xếp được nhóm. Hãy thử lại.', 'trans' ),
					'emptyTitle'    => __( 'Không có tiêu đề', 'trans' ),
				),
			)
		);
	}

	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : self::TAB_MISSING;

		return in_array( $tab, array( self::TAB_QUEUE, 'terms' ), true ) ? $tab : self::TAB_MISSING;
	}

	/**
	 * @param array<string, scalar|null> $extra
	 */
	public static function tab_url( string $tab, array $extra = array() ): string {
		$args = array_merge(
			array(
				'page' => self::PAGE,
				'tab'  => $tab,
			),
			$extra
		);

		return add_query_arg(
			array_filter(
				$args,
				static fn( $v ) => null !== $v && '' !== $v && false !== $v
			),
			admin_url( 'admin.php' )
		);
	}

	public static function handle_toggle(): void {
		check_admin_referer( 'trans_queue_toggle' );
		if ( ! current_user_can( 'manage_options' ) || ! in_array( $_POST['paused'] ?? '', array( '0', '1' ), true ) ) {
			wp_die( esc_html__( 'Yêu cầu không hợp lệ hoặc thiếu quyền quản trị.', 'trans' ) );
		}
		$paused = '1' === $_POST['paused'];
		update_option( Queue::OPTION_PAUSED, $paused ? '1' : '0', false );
		if ( Queue::paused() !== $paused ) {
			wp_die( esc_html__( 'Không lưu được trạng thái worker.', 'trans' ) );
		}
		if ( ! $paused ) {
			Queue::activate_worker();
			TermJobs::resume();
		}
		wp_safe_redirect( self::tab_url( self::TAB_QUEUE ) );
		exit;
	}

	public static function handle_reschedule(): void {
		check_admin_referer( 'trans_queue_reschedule' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		$result = Queue::reschedule_worker();
		$code   = ! empty( $result['ok'] )
			? ( 'already_scheduled' === (string) $result['code'] ? 'already_scheduled' : 'rescheduled' )
			: (string) $result['code'];
		wp_safe_redirect(
			self::tab_url(
				self::TAB_QUEUE,
				array(
					'trans_notice' => $code,
				)
			)
		);
		exit;
	}

	public static function handle_retranslate(): void {
		$source = absint( $_POST['source_id'] ?? 0 );
		$target = absint( $_POST['target_id'] ?? 0 );
		check_admin_referer( "trans_retranslate_{$source}_{$target}" );
		if ( ! current_user_can( 'edit_post', $source ) || ! current_user_can( 'edit_post', $target )
			|| Languages::resolve()->translation( $source, SiteStatus::TARGET_SLUG ) !== $target ) {
			wp_die( esc_html__( 'Kiểm tra lại quyền và liên kết bản Anh.', 'trans' ) );
		}
		$result = Enqueue::propose( $source, get_current_user_id() );
		wp_safe_redirect( self::tab_url( self::TAB_QUEUE, array(
			'trans_notice' => $result['code'],
			'trans_job'    => $result['job_id'],
			'trans_target' => $target,
		) ) );
		exit;
	}

	public static function handle_retry(): void {
		$job_id = isset( $_REQUEST['job_id'] ) ? absint( wp_unslash( $_REQUEST['job_id'] ) ) : 0;
		check_admin_referer( 'trans_retry_' . $job_id );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		$result = Enqueue::manual_retry( $job_id, get_current_user_id() );
		if ( wp_doing_ajax() ) {
			wp_send_json_success( $result );
		}
		$code   = in_array( $result['code'], array( 'queued', 'queued_no_schedule', 'in_progress' ), true ) ? 'retried' : $result['code'];
		if ( 'queued_no_schedule' === $result['code'] ) {
			$code = 'queued_no_schedule';
		}
		wp_safe_redirect(
			self::tab_url(
				self::TAB_QUEUE,
				array(
					'trans_notice' => $code,
					'trans_job'    => (int) $result['job_id'],
					'trans_target' => (int) $result['target_post_id'],
				)
			)
		);
		exit;
	}

	public static function handle_cancel(): void {
		$job_id = isset( $_REQUEST['job_id'] ) ? absint( wp_unslash( $_REQUEST['job_id'] ) ) : 0;
		check_admin_referer( 'trans_cancel_' . $job_id );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		$result = Enqueue::cancel( $job_id, get_current_user_id() );
		$code   = 'cancelled' === $result['code'] ? 'cancelled' : $result['code'];
		wp_safe_redirect(
			self::tab_url(
				self::TAB_QUEUE,
				array(
					'trans_notice' => $code,
					'trans_job'    => (int) $result['job_id'],
				)
			)
		);
		exit;
	}

	public static function handle_save_limit(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		check_admin_referer( 'trans_queue_limit' );
		$max = isset( $_POST['max_waiting'] ) ? absint( wp_unslash( $_POST['max_waiting'] ) ) : Queue::DEFAULT_MAX_WAIT;
		Queue::save_settings( array( 'max_waiting' => $max ) );
		wp_safe_redirect(
			self::tab_url(
				self::TAB_QUEUE,
				array(
					'trans_notice' => 'queued',
					'trans_saved'  => 1,
				)
			)
		);
		exit;
	}

	public static function handle_group(): void {
		check_admin_referer( 'trans_queue_group' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		$ids    = self::parse_post_ids_from_request();
		$result = Enqueue::attempt_group( $ids, get_current_user_id(), QueueGroups::MODE_MISSING );
		$code   = ! empty( $result['ok'] )
			? ( 'queued_no_schedule' === (string) $result['code'] ? 'queued_no_schedule' : 'group_queued' )
			: (string) $result['code'];
		wp_safe_redirect(
			self::tab_url(
				self::TAB_MISSING,
				array(
					'trans_notice' => $code,
					'group_id'     => (int) ( $result['group_id'] ?? 0 ),
					'slots_free'   => (int) ( $result['slots_free'] ?? 0 ),
					'need_slots'   => (int) ( $result['need_slots'] ?? 0 ),
					'queued_count' => count( $result['queued'] ?? array() ),
				)
			)
		);
		exit;
	}

	/**
	 * @return list<int>
	 */
	private static function parse_post_ids_from_request(): array {
		$ids = array();
		if ( isset( $_POST['post_ids'] ) && is_array( $_POST['post_ids'] ) ) {
			foreach ( wp_unslash( $_POST['post_ids'] ) as $part ) {
				$id = absint( $part );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}

			return array_values( $ids );
		}
		$ids_raw = isset( $_POST['post_ids'] ) ? (string) wp_unslash( $_POST['post_ids'] ) : '';
		foreach ( preg_split( '/[\s,;]+/', $ids_raw ) ?: array() as $part ) {
			$id = absint( $part );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		return array_values( $ids );
	}

	public static function ajax_missing_list(): void {
		check_ajax_referer( 'trans_queue_missing', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$result = MissingEnQuery::query(
			array(
				'lookahead' => true,
				'post_type' => isset( $_GET['post_type'] ) ? sanitize_key( (string) wp_unslash( $_GET['post_type'] ) ) : 'all',
				's'         => isset( $_GET['s'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['s'] ) ) : '',
				'id'        => isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0,
				'page'      => isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1,
				'per_page'  => 20,
				'user_id'   => get_current_user_id(),
			)
		);
		wp_send_json_success( $result );
	}

	public static function ajax_queue_group(): void {
		check_ajax_referer( 'trans_queue_group', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$ids    = self::parse_post_ids_from_request();
		$result = Enqueue::attempt_group( $ids, get_current_user_id(), QueueGroups::MODE_MISSING );
		wp_send_json_success(
			array(
				'ok'         => ! empty( $result['ok'] ),
				'code'       => (string) ( $result['code'] ?? '' ),
				'message'    => (string) ( $result['message'] ?? '' ),
				'group_id'   => (int) ( $result['group_id'] ?? 0 ),
				'queued'     => array_values( $result['queued'] ?? array() ),
				'skipped'    => array_values( $result['skipped'] ?? array() ),
				'slots_free' => (int) ( $result['slots_free'] ?? Queue::slots_free() ),
				'need_slots' => (int) ( $result['need_slots'] ?? 0 ),
			)
		);
	}

	public static function ajax_search_posts(): void {
		check_ajax_referer( 'trans_queue_search', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$q = isset( $_GET['q'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['q'] ) ) : '';
		$q = trim( $q );
		if ( strlen( $q ) < 1 ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$types = Capabilities::supported_post_types();
		if ( array() === $types ) {
			wp_send_json_success( array( 'items' => array() ) );
		}

		$args = array(
			'post_type'              => $types,
			'post_status'            => array( 'publish', 'draft', 'private', 'pending', 'future' ),
			'posts_per_page'         => 20,
			'orderby'                => 'relevance',
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'perm'                   => 'editable',
		);
		if ( ctype_digit( $q ) ) {
			$args['p'] = (int) $q;
			unset( $args['orderby'], $args['order'] );
		} else {
			$args['s'] = $q;
		}
		if ( taxonomy_exists( 'language' ) ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'language',
					'field'    => 'slug',
					'terms'    => SiteStatus::SOURCE_SLUG,
				),
			);
		}

		$query = new \WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', (int) $post->ID ) ) {
				continue;
			}
			if ( ! Capabilities::supports_post_type( $post->post_type ) ) {
				continue;
			}
			if ( function_exists( 'pll_get_post_language' ) ) {
				$lang = pll_get_post_language( (int) $post->ID, 'slug' );
				if ( is_string( $lang ) && '' !== $lang && SiteStatus::SOURCE_SLUG !== $lang ) {
					continue;
				}
			}
			$title = trim( wp_strip_all_tags( (string) $post->post_title ) );
			if ( '' === $title ) {
				$title = __( 'Không có tiêu đề', 'trans' );
			}
			$type_label = self::object_type_label( $post->post_type );
			$items[]    = array(
				'id'    => (int) $post->ID,
				'title' => $title,
				'type'  => $post->post_type,
				'label' => sprintf(
					/* translators: 1: title, 2: type label, 3: id. */
					__( '%1$s (%2$s · #%3$d)', 'trans' ),
					$title,
					$type_label,
					(int) $post->ID
				),
				'meta'  => sprintf(
					/* translators: 1: type label, 2: id. */
					__( '%1$s · #%2$d', 'trans' ),
					$type_label,
					(int) $post->ID
				),
			);
		}

		wp_send_json_success( array( 'items' => $items ) );
	}

	/** Separate request for hosts where a cron loopback never reaches WordPress. */
	public static function ajax_assist(): void {
		check_ajax_referer( 'trans_queue_assist', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$running = Queue::query_running_count();
		if ( Queue::paused() || ! $running['ok'] || ( $running['count'] > 0 && ! Queue::query_expired_lease_count()['count'] ) || ! Jobs::has_claimable_now() ) {
			wp_send_json_success( array( 'more' => false ) );
		}
		ignore_user_abort( true );
		$results = Worker::run_with_budget( 1, 25 );
		wp_send_json_success( array( 'more' => ! empty( $results ) && ! Queue::paused() && Jobs::has_claimable_now() ) );
	}

	public static function ajax_poll(): void {
		check_ajax_referer( 'trans_queue_poll', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}
		$snap   = Queue::snapshot();
		$status = isset( $_GET['status'] ) ? sanitize_key( (string) wp_unslash( $_GET['status'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$group  = isset( $_GET['group_id'] ) ? absint( wp_unslash( $_GET['group_id'] ) ) : 0;
		$list   = Jobs::list_jobs(
			array(
				'status'   => $status,
				'group_id' => $group,
				'page'     => $page,
				'per_page' => 20,
			)
		);
		$wait = null !== $snap['waiting'] ? (int) $snap['waiting'] : 0;
		$run  = null !== $snap['running'] ? (int) $snap['running'] : 0;
		$payloads = self::rows_payload( $list['rows'] );
		$revision = self::history_revision( $payloads, $list, $status, $group );
		$known = isset( $_GET['history_revision'] ) ? sanitize_key( wp_unslash( $_GET['history_revision'] ) ) : '';
		$history_html = null;
		if ( $known !== $revision ) {
			ob_start();
			self::render_table( $payloads );
			self::render_pagination( $list, $status, $group );
			$history_html = ob_get_clean();
		}
		$health_html = null;
		if ( ! isset( $_GET['health_open'] ) || ! empty( $_GET['health_open'] ) ) {
			ob_start();
			self::render_health( $snap );
			$health_html = ob_get_clean();
		}
		$group_row = $group > 0 ? QueueGroups::get( $group ) : null;
		ob_start();
		if ( is_array( $group_row ) ) {
			self::render_group_banner( $group_row );
		}
		$group_html = ob_get_clean();
		wp_send_json_success(
			array(
				'snapshot' => $snap,
				'health'   => $snap['health'],
				'total'    => $list['total'],
				'query_ok' => ! empty( $list['query_ok'] ),
				'active'   => ( $wait + $run + (int) ( $snap['ready'] ?? 0 ) ) > 0,
				'history_revision' => $revision,
				'history_html' => $history_html,
				'health_html'  => $health_html,
				'group_html'   => $group_html,
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $jobs
	 * @return list<array<string, mixed>>
	 */
	public static function rows_payload( array $jobs ): array {
		if ( array() === $jobs ) {
			return array();
		}

		$source_ids = array();
		$job_ids    = array();
		$target_ids = array();
		foreach ( $jobs as $job ) {
			$sid = (int) ( $job['source_id'] ?? 0 );
			$jid = (int) ( $job['id'] ?? 0 );
			$tid = (int) ( $job['target_id'] ?? 0 );
			if ( $sid > 0 ) {
				$source_ids[ $sid ] = $sid;
			}
			if ( $jid > 0 ) {
				$job_ids[ $jid ] = $jid;
			}
			if ( $tid > 0 ) {
				$target_ids[ $tid ] = $tid;
			}
		}

		$sources   = self::load_posts_meta( array_values( $source_ids ) );
		$targets   = self::load_posts_meta( array_values( $target_ids ) );
		$proposals = Proposals::map_for_job_ids( array_values( $job_ids ), true );

		$out = array();
		foreach ( $jobs as $job ) {
			$out[] = self::row_payload_with_context( $job, $sources, $targets, $proposals );
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>              $job
	 * @param array<int, array<string, mixed>>  $sources
	 * @param array<int, array<string, mixed>>  $targets
	 * @param array<int, array<string, mixed>>  $proposals
	 * @return array<string, mixed>
	 */
	public static function row_payload_with_context( array $job, array $sources, array $targets, array $proposals ): array {
		$source_id = (int) ( $job['source_id'] ?? 0 );
		$target_id = (int) ( $job['target_id'] ?? 0 );
		$job_id    = (int) ( $job['id'] ?? 0 );
		$status    = (string) ( $job['status'] ?? '' );
		$available = (string) ( $job['available_at'] ?? '' );
		$result    = (string) ( $job['result_code'] ?? '' );
		$retry_at  = '';
		if ( Jobs::RETRY === $status && $available > Jobs::now() ) {
			$retry_at = $available;
		}

		$proposal         = $proposals[ $job_id ] ?? null;
		$has_proposal_row = is_array( $proposal );
		$request_kind     = Jobs::request_kind_of( $job, $has_proposal_row );
		$object_type      = (string) ( $job['object_type'] ?? '' );
		$source_view      = self::source_view( $source_id, $object_type, $sources[ $source_id ] ?? null );

		// A recreated translation can reuse a snapshot that once held a proposal for a deleted post.
		if ( is_array( $proposal ) && isset( $proposal['target_post_id'] ) && (int) $proposal['target_post_id'] !== $target_id ) {
			$proposal = null;
		}
		$proposal_pending = is_array( $proposal ) && Jobs::KIND_PROPOSE === $request_kind
			&& Proposals::PENDING === (string) ( $proposal['status'] ?? '' );
		$can_edit_target  = $target_id > 0
			&& isset( $targets[ $target_id ] )
			&& current_user_can( 'edit_post', $target_id );
		$edit_target      = $can_edit_target ? (string) get_edit_post_link( $target_id, 'raw' ) : '';

		$cancellable = Jobs::is_cancellable( $job )
			&& empty( $source_view['deleted'] )
			&& empty( $source_view['restricted'] )
			&& current_user_can( 'edit_post', $source_id );

		$target_missing = Jobs::COMPLETED === $status
			&& in_array( $result, array( 'draft_created', 'proposal_created' ), true )
			&& ! isset( $targets[ $target_id ] )
			&& empty( $source_view['deleted'] )
			&& empty( $source_view['restricted'] )
			&& Jobs::can_recreate_completed( $job, $job );
		$type = $target_missing ? get_post_type_object( $object_type ) : null;
		$recreate = $target_missing && $type && current_user_can( $type->cap->create_posts )
			&& null === Jobs::open_for_source( $source_id );
		$retryable = Jobs::is_manual_retryable( $job ) || $recreate;

		$action = self::primary_action(
			array(
				'result_code'      => $result,
				'request_kind'     => $request_kind,
				'retryable'        => $retryable,
				'recreate'         => $recreate,
				'proposal_pending' => $proposal_pending,
				'edit_target'      => $edit_target,
				'target_id'        => $target_id,
				'can_edit_target'  => $can_edit_target,
				'cancellable'      => $cancellable,
				'status'           => $status,
			)
		);

		return array(
			'id'               => $job_id,
			'group_id'         => (int) ( $job['group_id'] ?? 0 ),
			'source_id'        => $source_id,
			'source_primary'   => $source_view['primary'],
			'source_secondary' => $source_view['secondary'],
			'source_deleted'   => $source_view['deleted'],
			'source_restricted'=> $source_view['restricted'],
			'edit_source'      => $source_view['edit_url'],
			'object_type'      => $object_type,
			'object_type_label'=> self::object_type_label( $object_type ),
			'request_kind'     => $request_kind,
			'kind'             => self::request_kind_label( $request_kind ),
			'status'           => $status,
			'status_label'     => $target_missing ? __( 'Bản Anh đã bị xóa', 'trans' ) : self::status_label(
				$status, $retry_at, $result, $request_kind,
				$can_edit_target ? (string) $targets[ $target_id ]['post_status'] : ''
			),
			'result_label'     => self::result_label( $result ),
			'attempts'         => (int) ( $job['attempts'] ?? 0 ),
			'updated_at'       => (string) ( $job['updated_at'] ?? '' ),
			'available_at'     => $available,
			'retry_at'         => $retry_at,
			'result_code'      => $result,
			'error_message'    => self::safe_error( (string) ( $job['error_message'] ?? '' ) ),
			'target_id'        => $target_id,
			'proposal_id'      => is_array( $proposal ) ? (int) ( $proposal['id'] ?? 0 ) : 0,
			'proposal_pending' => $proposal_pending,
			'retryable'        => $retryable,
			'target_missing'   => $target_missing,
			'cancellable'      => $cancellable,
			'edit_target'      => $edit_target,
			'action_label'     => $action['label'],
			'action_url'       => $action['url'],
			'retry_url'        => wp_nonce_url(
				admin_url( 'admin-post.php?action=trans_queue_retry&job_id=' . $job_id ),
				'trans_retry_' . $job_id
			),
			'cancel_url'       => wp_nonce_url(
				admin_url( 'admin-post.php?action=trans_queue_cancel&job_id=' . $job_id ),
				'trans_cancel_' . $job_id
			),
		);
	}

	/**
	 * @deprecated Dùng rows_payload để tránh N+1.
	 *
	 * @param array<string, mixed> $job
	 * @return array<string, mixed>
	 */
	public static function row_payload( array $job ): array {
		$payloads = self::rows_payload( array( $job ) );

		return $payloads[0] ?? array();
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, array{ID: int, post_title: string, post_type: string, post_status: string}>
	 */
	private static function load_posts_meta( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE ID IN ({$placeholders})",
				...$ids
			),
			ARRAY_A
		);
		$out = array();
		if ( ! is_array( $rows ) ) {
			return $out;
		}
		foreach ( $rows as $row ) {
			$id = (int) ( $row['ID'] ?? 0 );
			if ( $id > 0 ) {
				$out[ $id ] = $row;
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed>|null $row
	 * @return array{primary: string, secondary: string, edit_url: string, deleted: bool, restricted: bool}
	 */
	private static function source_view( int $source_id, string $object_type, ?array $row ): array {
		$type_label = self::object_type_label( $object_type );
		$meta_line  = sprintf(
			/* translators: 1: object type label, 2: post id. */
			__( '%1$s · #%2$d', 'trans' ),
			$type_label,
			$source_id
		);

		if ( $source_id <= 0 || null === $row ) {
			return array(
				'primary'    => sprintf(
					/* translators: %d: source id. */
					__( 'Nguồn đã bị xóa · #%d', 'trans' ),
					$source_id
				),
				'secondary'  => '',
				'edit_url'   => '',
				'deleted'    => true,
				'restricted' => false,
			);
		}

		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return array(
				'primary'    => $meta_line,
				'secondary'  => '',
				'edit_url'   => '',
				'deleted'    => false,
				'restricted' => true,
			);
		}

		$title = trim( wp_strip_all_tags( (string) ( $row['post_title'] ?? '' ) ) );
		if ( '' === $title ) {
			$title = __( 'Không có tiêu đề', 'trans' );
		}
		$edit = (string) get_edit_post_link( $source_id, 'raw' );

		return array(
			'primary'    => $title,
			'secondary'  => $meta_line,
			'edit_url'   => $edit,
			'deleted'    => false,
			'restricted' => false,
		);
	}

	private static function object_type_label( string $type ): string {
		$map = array(
			'post'   => __( 'Bài viết', 'trans' ),
			'page'   => __( 'Trang', 'trans' ),
			'blocks' => __( 'UX Block', 'trans' ),
		);

		return $map[ $type ] ?? ( '' !== $type ? $type : __( 'Nguồn', 'trans' ) );
	}

	private static function request_kind_label( string $kind ): string {
		if ( Jobs::KIND_PROPOSE === $kind ) {
			return __( 'Đề xuất cập nhật', 'trans' );
		}

		return __( 'Tạo bản Anh', 'trans' );
	}

	private static function result_label( string $code ): string {
		$map = array(
			'draft_created'    => __( 'Đã tạo bản nháp', 'trans' ),
			'proposal_created' => __( 'Đã tạo đề xuất', 'trans' ),
			'batch_cancelled'  => __( 'Đã hủy theo batch', 'trans' ),
			'cancelled'        => __( 'Đã hủy', 'trans' ),
		);

		return $map[ $code ] ?? '';
	}

	private static function status_label( string $status, string $retry_at, string $result_code = '', string $request_kind = '', string $target_status = '' ): string {
		// The job result is historical. The English post can change after completion.
		if ( Jobs::COMPLETED === $status && 'draft_created' === $result_code ) {
			return match ( $target_status ) {
				'publish' => __( 'Đã xuất bản', 'trans' ),
				'future'  => __( 'Đã lên lịch', 'trans' ),
				'pending' => __( 'Chờ duyệt', 'trans' ),
				'private' => __( 'Riêng tư', 'trans' ),
				'trash'   => __( 'Trong thùng rác', 'trans' ),
				'draft'   => self::result_label( $result_code ),
				default   => __( 'Đã dịch', 'trans' ),
			};
		}
		$result = self::result_label( $result_code );
		if ( Jobs::COMPLETED === $status && '' !== $result ) {
			return $result;
		}
		if ( Jobs::FAILED === $status && 'cancelled' === $result_code ) {
			return __( 'Đã hủy', 'trans' );
		}
		if ( Jobs::RETRY === $status && '' !== $retry_at ) {
			return sprintf(
				/* translators: %s: UTC datetime. */
				__( 'Chờ thử lại lúc %s UTC', 'trans' ),
				$retry_at
			);
		}
		$kind = self::request_kind_label( $request_kind );
		if ( Jobs::RUNNING === $status ) {
			return sprintf(
				/* translators: %s: request kind label. */
				__( 'Đang chạy · %s', 'trans' ),
				$kind
			);
		}
		if ( Jobs::PENDING === $status ) {
			return sprintf(
				/* translators: %s: request kind label. */
				__( 'Đang chờ · %s', 'trans' ),
				$kind
			);
		}
		$map = array(
			Jobs::RETRY     => __( 'Chờ thử lại', 'trans' ),
			Jobs::COMPLETED => __( 'Thành công', 'trans' ),
			Jobs::FAILED    => __( 'Thất bại', 'trans' ),
			Jobs::STALE     => __( 'Thất bại (quá hạn)', 'trans' ),
			Jobs::CONFLICT  => __( 'Thất bại (xung đột)', 'trans' ),
			Jobs::RECONCILE => __( 'Thất bại (cần đối soát)', 'trans' ),
		);

		return $map[ $status ] ?? $status;
	}

	/**
	 * @param array<string, mixed> $ctx
	 * @return array{label: string, url: string}
	 */
	private static function primary_action( array $ctx ): array {
		$edit_target = (string) ( $ctx['edit_target'] ?? '' );
		$retryable   = ! empty( $ctx['retryable'] );
		$pending     = ! empty( $ctx['proposal_pending'] );
		$result      = (string) ( $ctx['result_code'] ?? '' );
		$kind        = (string) ( $ctx['request_kind'] ?? '' );

		if ( $retryable ) {
			return array(
				'label' => ! empty( $ctx['recreate'] ) ? __( 'Tạo lại bản Anh', 'trans' ) : __( 'Thử lại', 'trans' ),
				'url'   => '',
			);
		}
		if ( $pending && '' !== $edit_target ) {
			return array(
				'label' => __( 'Xem đề xuất', 'trans' ),
				'url'   => $edit_target,
			);
		}
		if ( 'draft_created' === $result && '' !== $edit_target ) {
			return array(
				'label' => __( 'Mở bản Anh', 'trans' ),
				'url'   => $edit_target,
			);
		}
		if ( 'proposal_created' === $result && '' !== $edit_target ) {
			return array(
				'label' => __( 'Xem đề xuất', 'trans' ),
				'url'   => $edit_target,
			);
		}
		if ( Jobs::KIND_TRANSLATE === $kind && '' !== $edit_target ) {
			return array(
				'label' => __( 'Mở bản Anh', 'trans' ),
				'url'   => $edit_target,
			);
		}
		if ( Jobs::KIND_PROPOSE === $kind && '' !== $edit_target ) {
			return array(
				'label' => __( 'Xem đề xuất', 'trans' ),
				'url'   => $edit_target,
			);
		}

		return array(
			'label' => '',
			'url'   => '',
		);
	}

	private static function safe_error( string $message ): string {
		$message = wp_strip_all_tags( $message );
		$message = preg_replace( '/sk-[A-Za-z0-9_-]+/', '[redacted]', $message ) ?? $message;
		$message = preg_replace( '/Bearer\s+\S+/i', 'Bearer [redacted]', $message ) ?? $message;

		return $message;
	}

	public static function render(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}

		$tab = self::current_tab();
		echo '<div class="wrap trans-queue-wrap" id="trans-queue-app" data-active-tab="' . esc_attr( $tab ) . '">';
		echo '<h1>' . esc_html__( 'Hàng đợi dịch', 'trans' ) . '</h1>';
		echo Plugin::documentation_link( true );
		self::render_notices();
		self::render_tabs( $tab );
		if ( self::TAB_QUEUE === $tab ) {
			self::render_queue_tab();
		} elseif ( 'terms' === $tab ) {
			TermAdmin::render();
		} else {
			self::render_missing_tab();
		}
		echo '</div>';
	}

	private static function render_notices(): void {
		$notice = isset( $_GET['trans_notice'] ) ? sanitize_key( (string) wp_unslash( $_GET['trans_notice'] ) ) : '';
		if ( 'cancelled' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Đã hủy job đang chờ.', 'trans' ) . '</p></div>';
		} elseif ( 'running' === $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Job đang chạy — không hủy được.', 'trans' ) . '</p></div>';
		} elseif ( 'not_cancellable' === $notice ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Chỉ hủy được job đang chờ.', 'trans' ) . '</p></div>';
		}
		if ( isset( $_GET['trans_saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Đã lưu giới hạn hàng chờ.', 'trans' ) . '</p></div>';
		}
		if ( isset( $_GET['need_slots'] ) && (int) $_GET['need_slots'] > 0 ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html(
				sprintf(
					/* translators: 1: need, 2: free. */
					__( 'Không xếp nhóm: cần %1$d chỗ, còn trống %2$d.', 'trans' ),
					(int) $_GET['need_slots'],
					(int) ( $_GET['slots_free'] ?? 0 )
				)
			) . '</p></div>';
		}
		if ( isset( $_GET['queued_count'] ) && (int) $_GET['queued_count'] > 0 ) {
			$count = (int) $_GET['queued_count'];
			echo '<div class="notice notice-success is-dismissible"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: queued count. */
					__( 'Đã xếp %d mục.', 'trans' ),
					$count
				)
			);
			echo ' <a href="' . esc_url( self::tab_url( self::TAB_QUEUE ) ) . '">' . esc_html__( 'Xem hàng đợi', 'trans' ) . '</a>';
			echo '</p></div>';
		}
	}

	private static function render_tabs( string $tab ): void {
		echo '<nav class="nav-tab-wrapper trans-queue-tabs" aria-label="' . esc_attr__( 'Hàng đợi dịch', 'trans' ) . '">';
		echo '<a class="nav-tab' . ( self::TAB_MISSING === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::tab_url( self::TAB_MISSING ) ) . '">';
		echo esc_html__( 'Chưa có bản Anh', 'trans' );
		echo '</a>';
		echo '<a class="nav-tab' . ( self::TAB_QUEUE === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::tab_url( self::TAB_QUEUE ) ) . '">';
		echo esc_html__( 'Hàng đợi', 'trans' );
		echo '</a>';
		echo '<a class="nav-tab' . ( 'terms' === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::tab_url( 'terms' ) ) . '">Danh mục &amp; thẻ</a>';
        echo '</nav>';
    }

    private static function render_missing_tab(): void {
		$type = isset( $_GET['post_type'] ) ? sanitize_key( (string) wp_unslash( $_GET['post_type'] ) ) : 'all';
		$s    = isset( $_GET['s'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['s'] ) ) : '';
		$id   = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$page = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;

		$result = MissingEnQuery::query(
			array(
				'lookahead' => true,
				'post_type' => $type,
				's'         => $s,
				'id'        => $id,
				'page'      => $page,
				'per_page'  => 20,
				'user_id'   => get_current_user_id(),
			)
		);

		echo '<section class="trans-queue-panel trans-missing-panel" data-missing-root';
		echo ' data-status="' . esc_attr( (string) $result['status'] ) . '"';
		echo ' data-page="' . (int) $result['page'] . '"';
		echo ' data-total="' . esc_attr( (string) $result['total'] ) . '"';
		echo ' data-slots="' . (int) $result['slots_free'] . '">';

		echo '<div class="trans-missing-toolbar">';
		echo '<form class="trans-missing-filters" method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" data-missing-filters>';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( self::TAB_MISSING ) . '" />';
		echo '<label class="screen-reader-text" for="trans-missing-type">' . esc_html__( 'Loại nội dung', 'trans' ) . '</label>';
		echo '<select name="post_type" id="trans-missing-type" data-missing-type>';
		foreach (
			array(
				'all'    => __( 'Tất cả', 'trans' ),
				'post'   => __( 'Bài viết', 'trans' ),
				'page'   => __( 'Trang', 'trans' ),
				'blocks' => __( 'UX Block', 'trans' ),
			) as $key => $label
		) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $type, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="trans-missing-s">' . esc_html__( 'Tìm theo tiêu đề', 'trans' ) . '</label>';
		echo '<input type="search" name="s" id="trans-missing-s" value="' . esc_attr( $s ) . '" placeholder="' . esc_attr__( 'Tìm theo tiêu đề', 'trans' ) . '" data-missing-s />';
		echo '<details class="trans-missing-id-opt"' . ( $id > 0 ? ' open' : '' ) . '>';
		echo '<summary>' . esc_html__( 'Tìm theo ID', 'trans' ) . '</summary>';
		echo '<input type="number" name="id" min="1" value="' . ( $id > 0 ? (int) $id : '' ) . '" placeholder="ID" data-missing-id />';
		echo '</details>';
		echo '<button type="submit" class="button">' . esc_html__( 'Lọc', 'trans' ) . '</button>';
		echo '</form>';
		echo '<div class="trans-missing-selection-meta">';
		echo '<label><input type="checkbox" data-missing-select-page /> ' . esc_html__( 'Chọn trang này', 'trans' ) . '</label>';
		echo '<button type="button" class="button-link" data-missing-clear hidden>' . esc_html__( 'Bỏ chọn', 'trans' ) . '</button>';
		echo '<span data-missing-selected-count hidden></span>';
		echo '</div></div>';

		echo '<p class="trans-queue-poll-message" role="status" data-missing-message hidden></p>';
		echo '<div data-missing-body>';
		self::render_missing_body( $result );
		echo '</div>';

		echo '<div class="trans-missing-actionbar" data-missing-actionbar hidden>';
		echo '<p class="trans-missing-actionbar-text" data-missing-action-text></p>';
		echo '<p class="trans-missing-actionbar-warn" data-missing-action-warn hidden></p>';
		echo '<button type="button" class="button button-primary" data-missing-enqueue disabled></button>';
		echo '</div>';
		echo '</section>';
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private static function render_missing_body( array $result ): void {
		$status = (string) ( $result['status'] ?? '' );
		if ( MissingEnQuery::STATUS_POLYLANG === $status || MissingEnQuery::STATUS_ERROR === $status ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( (string) ( $result['message'] ?? '' ) ) . '</p>';
			echo '<p><button type="button" class="button" data-missing-reload>' . esc_html__( 'Thử lại', 'trans' ) . '</button></p></div>';

			return;
		}
		if ( MissingEnQuery::STATUS_EMPTY === $status || array() === ( $result['items'] ?? array() ) ) {
			self::render_missing_pagination( $result );
			echo '<p class="trans-missing-empty" data-missing-empty>' . esc_html( (string) ( $result['message'] ?: __( 'Không còn nội dung thiếu bản Anh phù hợp bộ lọc.', 'trans' ) ) ) . '</p>';

			return;
		}

		/** @var list<array<string, mixed>> $items */
		$items = $result['items'];
		echo '<table class="widefat striped trans-missing-table"><thead><tr>';
		echo '<td class="check-column"><span class="screen-reader-text">' . esc_html__( 'Chọn', 'trans' ) . '</span></td>';
		echo '<th>' . esc_html__( 'Tiêu đề', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Loại', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Cập nhật', 'trans' ) . '</th>';
		echo '</tr></thead><tbody data-missing-rows>';
		foreach ( $items as $item ) {
			self::render_missing_row( $item );
		}
		echo '</tbody></table>';

		echo '<div class="trans-queue-cards trans-missing-cards" data-missing-cards>';
		foreach ( $items as $item ) {
			self::render_missing_card( $item );
		}
		echo '</div>';

		self::render_missing_pagination( $result );
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private static function render_missing_row( array $item ): void {
		$id         = (int) ( $item['id'] ?? 0 );
		$selectable = ! empty( $item['selectable'] );
		$title      = (string) ( $item['title'] ?? '' );
		$edit       = (string) ( $item['edit_url'] ?? '' );
		echo '<tr data-missing-id="' . $id . '" data-selectable="' . ( $selectable ? '1' : '0' ) . '">';
		echo '<th class="check-column">';
		if ( $selectable ) {
			echo '<input type="checkbox" value="' . $id . '" data-missing-check />';
		} else {
			echo '<span class="dashicons dashicons-lock" title="' . esc_attr( (string) ( $item['lock_reason'] ?? '' ) ) . '"></span>';
		}
		echo '</th><td>';
		echo '<strong class="trans-queue-source-title">';
		if ( '' !== $edit ) {
			echo '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html( $title );
		}
		echo '</strong>';
		if ( ! $selectable && '' !== (string) ( $item['lock_reason'] ?? '' ) ) {
			echo '<br><span class="trans-queue-error">' . esc_html( (string) $item['lock_reason'] ) . '</span>';
		}
		echo '<div class="trans-queue-source-meta">#' . $id . '</div>';
		echo '</td>';
		echo '<td>' . esc_html( (string) ( $item['type_label'] ?? '' ) ) . '</td>';
		echo '<td>' . esc_html( (string) ( $item['modified'] ?? '' ) ) . '</td>';
		echo '</tr>';
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private static function render_missing_card( array $item ): void {
		$id         = (int) ( $item['id'] ?? 0 );
		$selectable = ! empty( $item['selectable'] );
		$title      = (string) ( $item['title'] ?? '' );
		$edit       = (string) ( $item['edit_url'] ?? '' );
		echo '<article class="trans-queue-card" data-missing-id="' . $id . '" data-selectable="' . ( $selectable ? '1' : '0' ) . '">';
		echo '<div class="trans-queue-card-top">';
		echo '<label class="trans-missing-card-check">';
		if ( $selectable ) {
			echo '<input type="checkbox" value="' . $id . '" data-missing-check /> ';
		} else {
			echo '<span class="dashicons dashicons-lock"></span> ';
		}
		echo '<strong class="trans-queue-source-title">';
		if ( '' !== $edit ) {
			echo '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html( $title );
		}
		echo '</strong></label></div>';
		echo '<p class="trans-queue-source-meta">' . esc_html( (string) ( $item['type_label'] ?? '' ) ) . ' · #' . $id . ' · ' . esc_html( (string) ( $item['modified'] ?? '' ) ) . '</p>';
		if ( ! $selectable && '' !== (string) ( $item['lock_reason'] ?? '' ) ) {
			echo '<p class="trans-queue-error">' . esc_html( (string) $item['lock_reason'] ) . '</p>';
		}
		echo '</article>';
	}

	/**
	 * @param array{has_more: bool, page: int} $result
	 */
	private static function render_missing_pagination( array $result ): void {
		$page = (int) $result['page'];
		if ( 1 === $page && empty( $result['has_more'] ) ) {
			return;
		}
		echo '<div class="tablenav"><div class="tablenav-pages" data-missing-pagination>';
		if ( $page > 1 ) {
			echo '<a class="button" data-missing-page="' . ( $page - 1 ) . '" href="' . esc_url( add_query_arg( 'paged', $page - 1 ) ) . '">' . esc_html__( '« Trang trước', 'trans' ) . '</a> ';
		}
		echo '<span class="button disabled" aria-current="page">' . $page . '</span>';
		if ( ! empty( $result['has_more'] ) ) {
			echo ' <a class="button" data-missing-page="' . ( $page + 1 ) . '" href="' . esc_url( add_query_arg( 'paged', $page + 1 ) ) . '">' . esc_html__( 'Trang sau »', 'trans' ) . '</a>';
		}
		echo '</div></div>';
	}

	private static function render_queue_tab(): void {
		$status = isset( $_GET['status'] ) ? sanitize_key( (string) wp_unslash( $_GET['status'] ) ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		$group  = isset( $_GET['group_id'] ) ? absint( wp_unslash( $_GET['group_id'] ) ) : 0;
		$snap   = self::$initial_snapshot ?? Queue::snapshot();
		self::$initial_snapshot = null;
		$list   = Jobs::list_jobs(
			array(
				'status'   => $status,
				'group_id' => $group,
				'page'     => $page,
				'per_page' => 20,
			)
		);
		$group_row = $group > 0 ? QueueGroups::get( $group ) : null;

		if ( current_user_can( 'manage_options' ) ) {
			$paused = Queue::paused();
			echo '<form class="trans-queue-panel trans-queue-section-head" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'trans_queue_toggle' );
			echo '<input type="hidden" name="action" value="trans_queue_toggle">';
			echo '<input type="hidden" name="paused" value="' . ( $paused ? '0' : '1' ) . '">';
			echo '<strong>' . esc_html( $paused ? __( 'Worker đang tạm dừng', 'trans' ) : __( 'Đã bật xử lý nền', 'trans' ) ) . '</strong>';
			submit_button( $paused ? __( 'Bật worker', 'trans' ) : __( 'Tạm dừng worker', 'trans' ), $paused ? 'primary' : 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '<details class="trans-queue-panel trans-queue-disclosure"><summary>' . esc_html__( 'Tình trạng chạy nền', 'trans' ) . '</summary>';
		echo '<div data-queue-health-panel>';
		self::render_health( $snap );
		echo '</div></details>';
		self::render_summary( $snap );
		echo '<section class="trans-queue-panel" aria-labelledby="trans-queue-history-title">';
		echo '<div class="trans-queue-section-head"><h2 id="trans-queue-history-title">' . esc_html__( 'Lịch sử dịch', 'trans' ) . '</h2>';
		echo '<button type="button" class="button" data-queue-refresh>' . esc_html__( 'Làm mới', 'trans' ) . '</button></div>';
		echo '<p class="trans-queue-poll-message" role="status" data-queue-poll-message hidden></p>';
		echo '<div data-queue-group>';
		if ( is_array( $group_row ) ) {
			self::render_group_banner( $group_row );
		}
		echo '</div>';
		self::render_filters( $status, $group );
		$payloads = self::rows_payload( $list['rows'] );
		$revision = ! empty( $list['query_ok'] ) ? self::history_revision( $payloads, $list, $status, $group ) : '';
		echo '<div data-queue-history data-revision="' . esc_attr( $revision ) . '">';
		if ( isset( $list['query_ok'] ) && ! $list['query_ok'] ) {
			echo '<p class="trans-queue-error">' . esc_html__( 'Không đọc được danh sách. Hãy làm mới sau khi kiểm tra kết nối cơ sở dữ liệu.', 'trans' ) . '</p>';
		} else {
			self::render_table( $payloads );
			self::render_pagination( $list, $status, $group );
		}
		echo '</div></section>';
		echo '<div>';
		self::render_setup_guide( $snap );
		if ( current_user_can( 'manage_options' ) ) {
			self::render_limit_form( $snap );
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $snap
	 */
	private static function render_health( array $snap ): void {
		$health = is_array( $snap['health'] ?? null ) ? $snap['health'] : array();
		$code   = (string) ( $health['code'] ?? 'empty' );
		$sev    = (string) ( $health['severity'] ?? 'info' );
		$class  = 'notice-info';
		if ( 'warning' === $sev ) {
			$class = 'notice-warning';
		} elseif ( 'error' === $sev ) {
			$class = 'notice-error';
		}
		echo '<div class="trans-queue-health notice ' . esc_attr( $class ) . ' inline" data-queue-health data-health-code="' . esc_attr( $code ) . '">';
		echo '<p><strong data-health-title>' . esc_html( (string) ( $health['title'] ?? '' ) ) . '</strong></p>';
		echo '<p data-health-detail>' . esc_html( (string) ( $health['detail'] ?? '' ) ) . '</p>';

		$last  = (string) ( $snap['last_runner_at'] ?? '' );
		$src   = (string) ( $snap['last_runner_source'] ?? '' );
		$next  = $snap['next_cron'] ?? false;
		$wait  = (int) ( $snap['oldest_wait_seconds'] ?? 0 );
		$spawn = (string) ( $snap['spawn_attempted_at'] ?? '' );
		$sched = is_array( $snap['schedule'] ?? null ) ? $snap['schedule'] : array();
		$ready = (int) ( $snap['ready'] ?? 0 );
		$run_n = (int) ( $snap['running'] ?? 0 );
		$wait_n = (int) ( $snap['waiting'] ?? 0 );
		echo '<ul class="trans-queue-health-meta">';
		echo '<li><strong>' . esc_html__( 'Đã xếp hàng', 'trans' ) . ':</strong> ';
		if ( $wait_n > 0 || $ready > 0 ) {
			echo esc_html(
				sprintf(
					/* translators: 1: waiting count, 2: claimable count. */
					__( '%1$d chờ · %2$d đến lượt claim', 'trans' ),
					$wait_n,
					$ready
				)
			);
		} else {
			echo esc_html__( 'Không', 'trans' );
		}
		echo '</li>';
		echo '<li><strong>' . esc_html__( 'Đã hẹn cron', 'trans' ) . ':</strong> ';
		if ( false !== $next && null !== $next ) {
			echo esc_html( wp_date( 'Y-m-d H:i:s', (int) $next ) );
			if ( (int) $next <= time() ) {
				echo ' (' . esc_html__( 'đã tới giờ', 'trans' ) . ')';
			}
			$code = (string) ( $sched['code'] ?? '' );
			if ( '' !== $code ) {
				echo ' · ' . esc_html( $code );
			}
		} else {
			echo esc_html__( 'Chưa có', 'trans' );
		}
		echo '</li>';
		echo '<li><strong>' . esc_html__( 'Đã thử kích cron', 'trans' ) . ':</strong> ';
		echo '' !== $spawn
			? esc_html( $spawn . ' UTC' )
			: esc_html__( 'Chưa ghi nhận', 'trans' );
		echo '</li>';
		echo '<li><strong>' . esc_html__( 'Runner thức dậy gần nhất', 'trans' ) . ':</strong> ';
		if ( '' === $last ) {
			echo esc_html__( 'Chưa ghi nhận (có thể thức dậy khi queue trống — không đồng nghĩa đang dịch).', 'trans' );
		} else {
			$src_label = array(
				Queue::SOURCE_CRON    => 'WP-Cron',
				Queue::SOURCE_CLI     => 'WP-CLI',
				Queue::SOURCE_AJAX    => 'Admin AJAX',
				Queue::SOURCE_UNKNOWN => __( 'không xác định', 'trans' ),
			);
			echo esc_html( $last . ' UTC · ' . ( $src_label[ $src ] ?? $src ) );
		}
		echo '</li>';
		echo '<li><strong>' . esc_html__( 'Đang chạy', 'trans' ) . ':</strong> ';
		echo $run_n > 0
			? esc_html(
				sprintf(
					/* translators: %d: running job count. */
					__( '%d job (đã claim)', 'trans' ),
					$run_n
				)
			)
			: esc_html__( 'Không — chỉ hiện khi job chuyển running sau claim.', 'trans' );
		echo '</li>';
		if ( $wait > 0 && $ready > 0 ) {
			echo '<li><strong>' . esc_html__( 'Job đến lượt lâu nhất đã chờ', 'trans' ) . ':</strong> ';
			echo esc_html(
				sprintf(
					/* translators: %d: seconds. */
					__( '%d giây', 'trans' ),
					$wait
				)
			);
			echo '</li>';
		}
		if ( (int) ( $snap['expired_lease'] ?? 0 ) > 0 ) {
			echo '<li><strong>' . esc_html__( 'Running quá lease', 'trans' ) . ':</strong> ';
			echo esc_html( (string) (int) $snap['expired_lease'] );
			echo ' — ' . esc_html__( 'sẽ được claim lại; không đưa job failed trở lại queue.', 'trans' );
			echo '</li>';
		}
		if ( (int) ( $snap['retry_scheduled'] ?? 0 ) > 0 ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: %d: count. */
					__( '%d job retry chưa đến available_at (không đánh dấu kẹt).', 'trans' ),
					(int) $snap['retry_scheduled']
				)
			) . '</li>';
		}
		if ( ! empty( $snap['disable_wp_cron'] ) ) {
			echo '<li>' . esc_html__( 'DISABLE_WP_CRON đang bật — WordPress không tự kích cron theo lượt truy cập.', 'trans' ) . '</li>';
		}
		if ( isset( $sched['ok'] ) && false === $sched['ok'] && '' !== (string) ( $sched['message'] ?? '' ) ) {
			echo '<li><strong>' . esc_html__( 'Lỗi hẹn lịch gần nhất', 'trans' ) . ':</strong> ';
			echo esc_html( (string) $sched['message'] );
			echo '</li>';
		}
		echo '</ul>';

		if ( ! empty( $health['can_reschedule'] ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:0.75rem">';
			echo '<input type="hidden" name="action" value="trans_queue_reschedule" />';
			wp_nonce_field( 'trans_queue_reschedule' );
			echo '<button type="submit" class="button">' . esc_html__( 'Hẹn lại worker', 'trans' ) . '</button> ';
			echo '<span class="description">' . esc_html__( 'Chỉ hẹn lịch — không dịch trong request Admin, không retry job failed.', 'trans' ) . '</span>';
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $snap
	 */
	private static function render_summary( array $snap ): void {
		$fmt = static function ( $v ): string {
			return null === $v ? '—' : (string) (int) $v;
		};
		echo '<div class="trans-queue-summary" data-queue-summary>';
		echo '<p><strong>' . esc_html__( 'Chờ', 'trans' ) . ':</strong> <span data-k="waiting">' . esc_html( $fmt( $snap['waiting'] ?? null ) ) . '</span></p>';
		echo '<p><strong>' . esc_html__( 'Đang chạy', 'trans' ) . ':</strong> <span data-k="running">' . esc_html( $fmt( $snap['running'] ?? null ) ) . '</span></p>';
		echo '<p><strong>' . esc_html__( 'Sẵn sàng ngay', 'trans' ) . ':</strong> <span data-k="ready">' . esc_html( $fmt( $snap['ready'] ?? null ) ) . '</span></p>';
		echo '<p><strong>' . esc_html__( 'Chỗ trống', 'trans' ) . ':</strong> <span data-k="slots_free">' . esc_html( $fmt( $snap['slots_free'] ?? null ) ) . '</span> / ' . (int) $snap['max_waiting'] . '</p>';
		echo '<p><strong>' . esc_html__( 'Giới hạn chờ', 'trans' ) . ':</strong> ' . (int) $snap['max_waiting'] . '</p>';
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $snap
	 */
	private static function render_setup_guide( array $snap ): void {
		echo '<details class="trans-queue-panel trans-queue-disclosure"><summary>' . esc_html__( 'Hướng dẫn chạy nền', 'trans' ) . '</summary>';
		echo '<ol>';
		echo '<li>' . esc_html__( 'Xếp bài từ tab Chưa có bản Anh, hoặc nút dịch trên bài viết.', 'trans' ) . '</li>';
		echo '<li>' . esc_html__( 'Đóng Admin / rời trang — không cần giữ tab mở.', 'trans' ) . '</li>';
		echo '<li>' . esc_html__( 'Xác nhận worker tự chạy (mục Tình trạng chạy nền cập nhật Runner gần nhất) và mở được bản nháp Anh.', 'trans' ) . '</li>';
		echo '</ol>';
		echo '<p><strong>' . esc_html__( 'VPS có WP-CLI', 'trans' ) . ':</strong> <code>' . esc_html( (string) ( $snap['cli_command'] ?? 'wp trans work --limit=5' ) ) . '</code></p>';
		echo '<p><strong>' . esc_html__( 'Hosting không WP-CLI', 'trans' ) . ':</strong> ';
		echo esc_html__( 'Nếu hosting hỗ trợ, thêm cron định kỳ kích', 'trans' );
		echo ' <code>' . esc_html( (string) ( $snap['wp_cron_url'] ?? 'wp-cron.php' ) ) . '</code>.</p>';
		echo '</details>';
	}

	/**
	 * @param array<string, mixed> $group
	 */
	private static function render_group_banner( array $group ): void {
		echo '<div class="notice notice-info"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: group id, 2-6: counters. */
				__( 'Nhóm #%1$d — chờ %2$d · chạy %3$d · xong %4$d · lỗi %5$d · bỏ qua %6$d', 'trans' ),
				(int) $group['id'],
				(int) $group['waiting'],
				(int) $group['running'],
				(int) $group['done_ok'],
				(int) $group['done_failed'],
				(int) $group['skipped']
			)
		);
		echo '</p></div>';
	}

	private static function render_filters( string $status, int $group ): void {
		$filters = array(
			''                 => __( 'Tất cả', 'trans' ),
			'waiting'          => __( 'Chờ', 'trans' ),
			'retry_scheduled'  => __( 'Chờ thử lại', 'trans' ),
			'running'          => __( 'Đang chạy', 'trans' ),
			'success'          => __( 'Thành công', 'trans' ),
			'failed'           => __( 'Thất bại', 'trans' ),
		);
		echo '<ul class="subsubsub trans-queue-filters">';
		$parts = array();
		foreach ( $filters as $key => $label ) {
			$url = self::tab_url(
				self::TAB_QUEUE,
				array(
					'status'   => '' === $key ? null : $key,
					'group_id' => $group > 0 ? $group : null,
				)
			);
			$cls = $status === $key ? 'current' : '';
			$parts[] = '<li><a class="' . esc_attr( $cls ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></li>';
		}
		echo implode( ' | ', $parts );
		echo '</ul><br class="clear" />';
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private static function history_revision( array $rows, array $list, string $status, int $group ): string {
		return hash( 'sha256', serialize( array( $rows, $list['total'], $list['page'], $status, $group ) ) );
	}

	private static function render_table( array $payloads ): void {
		echo '<table class="widefat striped trans-queue-table"><thead><tr>';
		echo '<th>' . esc_html__( 'Job', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Nguồn', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Loại', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Trạng thái', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Thử', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Cập nhật', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Thao tác', 'trans' ) . '</th>';
		echo '</tr></thead><tbody data-queue-rows>';
		if ( array() === $payloads ) {
			echo '<tr><td colspan="7">' . esc_html__( 'Không có job.', 'trans' ) . '</td></tr>';
		} else {
			foreach ( $payloads as $payload ) {
				self::render_row( $payload );
			}
		}
		echo '</tbody></table>';
		echo '<div class="trans-queue-cards" data-queue-cards>';
		if ( array() === $payloads ) {
			echo '<p class="trans-queue-empty">' . esc_html__( 'Không có job.', 'trans' ) . '</p>';
		}
		foreach ( $payloads as $payload ) {
			self::render_card( $payload );
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $p
	 */
	private static function render_row( array $p ): void {
		echo '<tr>';
		echo '<td>#' . (int) $p['id'];
		if ( (int) $p['group_id'] > 0 ) {
			echo '<br><small>g#' . (int) $p['group_id'] . '</small>';
		}
		echo '</td>';
		echo '<td>' . self::source_html( $p ) . '</td>';
		echo '<td>' . esc_html( (string) $p['kind'] ) . '</td>';
		echo '<td>' . self::status_html( $p ) . '</td>';
		echo '<td>' . (int) $p['attempts'] . '</td>';
		echo '<td>' . esc_html( (string) $p['updated_at'] ) . '</td>';
		echo '<td>' . self::actions_html( $p ) . '</td>';
		echo '</tr>';
	}

	/**
	 * @param array<string, mixed> $p
	 */
	private static function render_card( array $p ): void {
		echo '<article class="trans-queue-card">';
		echo '<div class="trans-queue-card-top">' . self::source_html( $p ) . self::status_html( $p ) . '</div>';
		echo '<p class="trans-queue-source-meta">#' . (int) $p['id'] . ' · ' . esc_html( (string) $p['kind'] ) . ' · ' . esc_html( (string) $p['updated_at'] ) . '</p>';
		$actions = self::actions_html( $p );
		if ( '' !== $actions ) {
			echo '<div class="trans-queue-card-actions">' . $actions . '</div>';
		}
		echo '</article>';
	}

	private static function status_html( array $p ): string {
		$status = sanitize_html_class( (string) $p['status'] );
		$code   = sanitize_html_class( (string) ( $p['result_code'] ?? '' ) );
		$extra  = '';
		if ( ! empty( $p['target_missing'] ) ) {
			$extra = ' is-target-missing';
		} elseif ( 'cancelled' === (string) ( $p['result_code'] ?? '' ) ) {
			$extra = ' is-cancelled';
		}
		$html = '<div class="trans-queue-status" data-job-status="' . esc_attr( (string) $p['status'] ) . '">';
		$html .= '<span class="trans-queue-badge is-' . esc_attr( $status ) . $extra . '">' . esc_html( (string) $p['status_label'] ) . '</span>';
		if ( Jobs::RUNNING === (string) ( $p['status'] ?? '' ) ) {
			$html .= '<small class="trans-queue-running-hint">' . esc_html__( 'Worker đang dịch — vui lòng đợi.', 'trans' ) . '</small>';
		}
		$error = (string) ( $p['error_message'] ?? '' );
		if ( '' !== $error && Jobs::COMPLETED !== (string) ( $p['status'] ?? '' ) && 'cancelled' !== (string) ( $p['result_code'] ?? '' ) ) {
			$html .= '<small class="trans-queue-error">' . esc_html( $error ) . '</small>';
		} elseif ( 'cancelled' === (string) ( $p['result_code'] ?? '' ) && '' !== $error ) {
			$html .= '<small class="trans-queue-tech">' . esc_html( $error ) . '</small>';
		}
		if ( current_user_can( 'manage_options' ) && ( $p['attempts'] > 1 || in_array( $p['status'], array( Jobs::FAILED, Jobs::RETRY, Jobs::CONFLICT, Jobs::STALE, Jobs::RECONCILE ), true ) ) ) {
			$html .= '<small><a href="' . esc_url( JobLog::url( (int) $p['id'] ) ) . '">Xem nhật ký</a></small>';
		}
		unset( $code );

		return $html . '</div>';
	}

	/**
	 * @param array<string, mixed> $p
	 */
	private static function source_html( array $p ): string {
		$primary   = (string) ( $p['source_primary'] ?? '' );
		$secondary = (string) ( $p['source_secondary'] ?? '' );
		$edit      = (string) ( $p['edit_source'] ?? '' );
		$html      = '<div class="trans-queue-source">';
		$html     .= '<span class="trans-queue-source-title">';
		if ( '' !== $edit && ! empty( $p['source_primary'] ) && empty( $p['source_restricted'] ) && empty( $p['source_deleted'] ) ) {
			$html .= '<a href="' . esc_url( $edit ) . '">' . esc_html( $primary ) . '</a>';
		} else {
			$html .= esc_html( $primary );
		}
		$html .= '</span>';
		if ( '' !== $secondary ) {
			$html .= '<span class="trans-queue-source-meta">' . esc_html( $secondary ) . '</span>';
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * @param array<string, mixed> $p
	 */
	private static function actions_html( array $p ): string {
		$html = '';
		if ( ! empty( $p['cancellable'] ) && '' !== (string) ( $p['cancel_url'] ?? '' ) ) {
			$html .= '<a class="button button-small" href="' . esc_url( (string) $p['cancel_url'] ) . '">' . esc_html__( 'Hủy', 'trans' ) . '</a>';
		}
		if ( Jobs::RUNNING === (string) ( $p['status'] ?? '' ) ) {
			$html .= '<span class="description">' . esc_html__( 'Worker đang xử lý…', 'trans' ) . '</span>';

			return $html;
		}
		if ( ! empty( $p['retryable'] ) ) {
			$html .= '<a class="button button-small" data-queue-retry href="' . esc_url( (string) $p['retry_url'] ) . '">' . esc_html( (string) ( $p['action_label'] ?? __( 'Thử lại', 'trans' ) ) ) . '</a>';

			return $html;
		}
		$label = (string) ( $p['action_label'] ?? '' );
		$url   = (string) ( $p['action_url'] ?? '' );
		if ( '' !== $label && '' !== $url ) {
			$html .= '<a class="button button-small" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}

		if ( Jobs::COMPLETED === $p['status'] && empty( $p['proposal_pending'] )
			&& ! empty( $p['edit_target'] ) && ! empty( $p['edit_source'] )
			&& in_array( $p['result_code'], array( 'draft_created', 'proposal_created' ), true ) ) {
			$source = (int) $p['source_id'];
			$target = (int) $p['target_id'];
			$html .= ' <form method="post" style="display:inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			$html .= '<input type="hidden" name="action" value="trans_queue_retranslate">';
			$html .= '<input type="hidden" name="source_id" value="' . $source . '">';
			$html .= '<input type="hidden" name="target_id" value="' . $target . '">';
			$html .= '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( "trans_retranslate_{$source}_{$target}" ) ) . '">';
			$html .= '<button type="submit" class="button button-small" title="' . esc_attr__( 'Dịch mới và tạo đề xuất để duyệt trước khi thay bản hiện tại.', 'trans' ) . '">' . esc_html__( 'Dịch lại', 'trans' ) . '</button></form>';
		}

		return $html;
	}

	/**
	 * @param array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int} $list
	 */
	private static function render_pagination( array $list, string $status, int $group ): void {
		$total_pages = (int) ceil( $list['total'] / max( 1, $list['per_page'] ) );
		if ( $total_pages <= 1 ) {
			return;
		}
		echo '<div class="tablenav"><div class="tablenav-pages">';
		// Poll responses originate at admin-ajax.php. Keep all page links on the queue screen.
		$current = (int) $list['page'];
		$center  = min( $total_pages, max( 1, $current ) );
		$pages = array_unique( array_merge( array( 1 ), range( max( 1, $center - 2 ), min( $total_pages, $center + 2 ) ), array( $total_pages ) ) );
		$previous = 0;
		foreach ( $pages as $number ) {
			if ( $number > $previous + 1 ) {
				echo ' … ';
			}
			if ( $number === $current ) {
				echo '<span aria-current="page" class="page-numbers current">' . $number . '</span> ';
			} else {
				$url = self::tab_url( self::TAB_QUEUE, array( 'paged' => $number, 'status' => $status, 'group_id' => $group ?: null ) );
				echo '<a class="page-numbers" href="' . esc_url( $url ) . '">' . $number . '</a> ';
			}
			$previous = $number;
		}
		echo '</div></div>';
	}

	/**
	 * @param array{max_waiting: int} $snap
	 */
	private static function render_limit_form( array $snap ): void {
		echo '<details class="trans-queue-panel trans-queue-disclosure"><summary>' . esc_html__( 'Giới hạn hàng chờ', 'trans' ) . '</summary>';
		echo '<p>' . esc_html__( 'Đếm chỗ chờ = job pending + retry. Running hiển thị riêng, không trừ vào giới hạn này. Mặc định 20.', 'trans' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="trans_queue_save_limit" />';
		wp_nonce_field( 'trans_queue_limit' );
		echo '<p><label>' . esc_html__( 'Số job chờ tối đa', 'trans' ) . ' ';
		echo '<input type="number" name="max_waiting" min="1" max="200" value="' . (int) $snap['max_waiting'] . '" /></label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Lưu giới hạn', 'trans' ) . '</button></p>';
		echo '</form></details>';
	}
}
