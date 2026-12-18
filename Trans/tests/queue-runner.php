<?php
/**
 * Regression hàng đợi nền (FakeProvider).
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

require_once __DIR__ . '/_bootstrap-fake.php';

if ( ! defined( 'TRANS_USE_FAKE_PROVIDER' ) ) {
	define( 'TRANS_USE_FAKE_PROVIDER', true );
}

$failures = 0;
$assert   = static function ( bool $ok, string $label ) use ( &$failures ): void {
	echo ( $ok ? 'ok ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		++$failures;
	}
};

remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_false' );

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();

\Trans\Schema::migrate();
// Dọn job chờ/running sót từ lần runner trước trên DB dùng chung.
global $wpdb;
$wpdb->query(
	$wpdb->prepare(
		'UPDATE ' . \Trans\Schema::jobs_table()
		. ' SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
		. ' WHERE status IN (%s, %s, %s)',
		\Trans\Jobs::FAILED,
		'test_runner_reset',
		'reset',
		\Trans\Jobs::now(),
		\Trans\Jobs::PENDING,
		\Trans\Jobs::RETRY,
		\Trans\Jobs::RUNNING
	)
);
\Trans\Queue::save_settings( array( 'max_waiting' => 3 ) );

$track = array();
$mk    = static function ( string $title ) use ( &$track ): int {
	$id = (int) wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => $title,
			'post_name'   => sanitize_title( $title ),
		),
		true
	);
	$track[] = $id;
	if ( $id > 0 && function_exists( 'pll_set_post_language' ) ) {
		pll_set_post_language( $id, 'vi' );
	}

	return $id;
};

$nonce = 'q-' . gmdate( 'His' ) . '-' . wp_generate_password( 4, false );
$a     = $mk( 'Queue A ' . $nonce );
$b     = $mk( 'Queue B ' . $nonce );
$c     = $mk( 'Queue C ' . $nonce );
$d     = $mk( 'Queue D ' . $nonce );
$assert( $a > 0 && $b > 0 && $c > 0 && $d > 0, 'fixture_pages' );

// Enqueue không gọi provider (Fake chưa chạy).
$q1 = \Trans\Enqueue::attempt( $a, $user_id );
$assert( 'queued' === $q1['code'] && $q1['job_id'] > 0, 'enqueue_no_drain' );
$job1 = \Trans\Jobs::job( (int) $q1['job_id'] );
$assert( is_array( $job1 ) && \Trans\Jobs::PENDING === $job1['status'], 'job_pending_after_enqueue' );
$assert( (int) ( $job1['requested_by'] ?? 0 ) === $user_id, 'requested_by_stored' );

// Giới hạn 3: xếp A đã chiếm 1; nhóm 3 bài mới cần 3 chỗ nhưng chỉ còn 2 → fail toàn bộ.
$group_fail = \Trans\Enqueue::attempt_group( array( $b, $c, $d ), $user_id, \Trans\QueueGroups::MODE_MISSING );
$assert( empty( $group_fail['ok'] ) && 'need_slots' === ( $group_fail['code'] ?? '' ), 'group_need_slots' );
$assert( 0 === (int) ( $group_fail['group_id'] ?? 0 ), 'group_not_partial' );
$assert( null === \Trans\Jobs::open_for_source( $b ), 'b_not_enqueued' );

// Nhóm vừa đủ chỗ (2 còn lại).
$group_ok = \Trans\Enqueue::attempt_group( array( $b, $c ), $user_id, \Trans\QueueGroups::MODE_MISSING );
$assert( ! empty( $group_ok['ok'] ) && (int) $group_ok['group_id'] > 0, 'group_ok' );
$assert( count( $group_ok['queued'] ) === 2, 'group_queued_two' );

// Trùng bài / đã có job mở.
$dup = \Trans\Enqueue::attempt( $a, $user_id );
$assert( 'in_progress' === $dup['code'] && (int) $dup['job_id'] === (int) $q1['job_id'], 'no_dup_job' );

// Hàng đầy.
$full = \Trans\Enqueue::attempt( $d, $user_id );
$assert( 'queue_full' === $full['code'], 'queue_full' );

// Worker chạy nền (giả lập cron/CLI), không Admin drain.
$worked = \Trans\Worker::run( 5 );
$assert( count( $worked ) >= 1, 'worker_ran' );
$fresh_a = \Trans\Jobs::job( (int) $q1['job_id'] );
$assert( is_array( $fresh_a ) && \Trans\Jobs::COMPLETED === (string) $fresh_a['status'], 'job_a_completed' );
$map = \Trans\Languages::resolve();
$en  = $map->translation( $a, 'en' );
$assert( null !== $en && get_post( $en ), 'draft_created_after_worker' );

// Manual retry: tạo job failed giả.
$fail_src = $mk( 'Queue Fail ' . $nonce );
$qf       = \Trans\Enqueue::attempt( $fail_src, $user_id );
$assert( 'queued' === $qf['code'], 'fail_fixture_queued' );
$fid = (int) $qf['job_id'];
global $wpdb;
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'        => \Trans\Jobs::FAILED,
		'result_code'   => 'server',
		'error_message' => 'boom',
		'claim_token'   => null,
		'lease_until'   => null,
	),
	array( 'id' => $fid ),
	array( '%s', '%s', '%s', '%s', '%s' ),
	array( '%d' )
);
$assert( \Trans\Jobs::is_manual_retryable( (array) \Trans\Jobs::job( $fid ) ), 'manual_retryable' );
$r1 = \Trans\Enqueue::manual_retry( $fid, $user_id );
$assert( 'queued' === $r1['code'], 'manual_retry_queued' );
$r2 = \Trans\Enqueue::manual_retry( $fid, $user_id );
$assert( 'in_progress' === $r2['code'] || 'queued' === $r2['code'], 'manual_retry_idempotent' );

// Claim không trùng: claim_id sau claim.
$pending = \Trans\Jobs::open_for_source( $fail_src );
$assert( is_array( $pending ), 'retry_pending' );
$c1 = \Trans\Jobs::claim_id( (int) $pending['id'] );
$c2 = \Trans\Jobs::claim_id( (int) $pending['id'] );
$assert( is_array( $c1 ) && null === $c2, 'claim_no_dup' );
if ( is_array( $c1 ) ) {
	\Trans\Jobs::finish( $c1, \Trans\Jobs::FAILED, 'test_stop', 'stop' );
}

// Nested UX Block quyền requested_by.
$block_vi = (int) wp_insert_post(
	array(
		'post_type'    => 'blocks',
		'post_status'  => 'publish',
		'post_title'   => 'Queue Block ' . $nonce,
		'post_content' => '<p>Block VI</p>',
	),
	true
);
$track[] = $block_vi;
if ( $block_vi > 0 && function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $block_vi, 'vi' );
}
$page_block = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Queue Page Block ' . $nonce,
		'post_content' => '[block id="' . $block_vi . '"]',
	),
	true
);
$track[] = $page_block;
if ( $page_block > 0 && function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $page_block, 'vi' );
}
\Trans\Queue::save_settings( array( 'max_waiting' => 50 ) );
$qb = \Trans\Enqueue::attempt( $page_block, $user_id );
$assert( 'queued' === $qb['code'], 'page_with_block_queued' );
wp_set_current_user( 0 );
$wb = \Trans\Worker::run_job( (int) $qb['job_id'] );
$assert( is_array( $wb ) && 'draft_created' === ( $wb['code'] ?? '' ), 'cron_user0_still_works' );
$en_block = $map->translation( $block_vi, 'en' );
$assert( null !== $en_block && get_post( $en_block ), 'nested_block_translated' );

// --- Chẩn đoán chạy nền ---
wp_set_current_user( $user_id );
$diag_src = $mk( 'Queue Diag ' . $nonce );

// Enqueue OK nhưng hẹn cron thất bại.
remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_true' );
// Xóa lịch cũ để không rơi nhánh already_scheduled.
while ( false !== ( $prev_cron = wp_next_scheduled( \Trans\Queue::CRON_HOOK ) ) ) {
	wp_unschedule_event( (int) $prev_cron, \Trans\Queue::CRON_HOOK );
}
$pre_sched = static function () {
	return new WP_Error( 'trans_test_schedule', 'forced schedule failure' );
};
add_filter( 'pre_schedule_event', $pre_sched, 10, 1 );
$qs = \Trans\Enqueue::attempt( $diag_src, $user_id );
$assert( 'queued_no_schedule' === $qs['code'] && $qs['job_id'] > 0, 'enqueue_schedule_failed' );
$sched_st = \Trans\Queue::last_schedule_status();
$assert( empty( $sched_st['ok'] ) && 'schedule_failed' === $sched_st['code'], 'schedule_status_stored' );
remove_filter( 'pre_schedule_event', $pre_sched, 10 );
$job_diag = \Trans\Jobs::job( (int) $qs['job_id'] );
$assert( is_array( $job_diag ) && \Trans\Jobs::PENDING === $job_diag['status'], 'job_kept_after_schedule_fail' );

// Hẹn lại worker (chỉ lịch).
$re = \Trans\Queue::reschedule_worker();
$assert( ! empty( $re['ok'] ) && in_array( $re['code'], array( 'scheduled', 'already_scheduled' ), true ), 'reschedule_ok' );

// Snap health: có job sẵn sàng.
$snap1 = \Trans\Queue::snapshot();
$assert( is_array( $snap1['health'] ?? null ), 'health_present' );
$assert( null !== ( $snap1['waiting'] ?? null ), 'waiting_not_null_on_ok' );

// Retry chưa đến giờ → không đánh dấu kẹt.
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'       => \Trans\Jobs::RETRY,
		'available_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
	),
	array( 'id' => (int) $qs['job_id'] ),
	array( '%s', '%s' ),
	array( '%d' )
);
$h_retry = \Trans\Queue::classify_health(
	array(
		'db_ok'               => true,
		'waiting'             => 1,
		'running'             => 0,
		'ready'               => 0,
		'retry_scheduled'     => 1,
		'expired_lease'       => 0,
		'failed'              => 0,
		'oldest_wait_seconds' => 0,
		'next_cron'           => time() + 100,
		'last_runner_at'      => \Trans\Jobs::now(),
		'last_runner_source'  => \Trans\Queue::SOURCE_CLI,
		'schedule'            => array( 'ok' => true, 'code' => 'already_scheduled', 'message' => '' ),
		'disable_wp_cron'     => false,
	)
);
$assert( 'waiting_scheduled' === $h_retry['code'], 'retry_not_stuck' );

// Cron quá giờ / ready stale → chưa xác định nguyên nhân (không khẳng định hosting).
$h_stale = \Trans\Queue::classify_health(
	array(
		'db_ok'               => true,
		'waiting'             => 1,
		'running'             => 0,
		'ready'               => 1,
		'retry_scheduled'     => 0,
		'expired_lease'       => 0,
		'failed'              => 0,
		'oldest_wait_seconds' => 600,
		'next_cron'           => time() - 120,
		'last_runner_at'      => \Trans\Jobs::now(),
		'last_runner_source'  => \Trans\Queue::SOURCE_UNKNOWN,
		'schedule'            => array( 'ok' => true, 'code' => 'scheduled', 'message' => '' ),
		'disable_wp_cron'     => false,
	)
);
$assert( 'ready_stale' === $h_stale['code'], 'ready_stale_code' );
$assert(
	str_contains( $h_stale['detail'], 'Đã gửi kích WP-Cron' )
	|| str_contains( $h_stale['detail'], 'doing_cron' )
	|| str_contains( $h_stale['detail'], 'wp trans work' ),
	'ready_stale_due_detail'
);

// Local port mapping is only rewritten when explicitly configured.
$cron_rewritten = \Trans\Queue::filter_cron_request_loopback(
	array(
		'url' => 'http://localhost:8080/wp-cron.php?doing_wp_cron=1.23',
		'key' => 1.23,
		'args' => array(),
	)
);
$assert(
	( defined( 'TRANS_CRON_LOOPBACK_PORT' ) && (int) TRANS_CRON_LOOPBACK_PORT >= 1 && (int) TRANS_CRON_LOOPBACK_PORT <= 65535 ? 'http://127.0.0.1' . ( 80 === (int) TRANS_CRON_LOOPBACK_PORT ? '' : ':' . (int) TRANS_CRON_LOOPBACK_PORT ) . '/wp-cron.php?doing_wp_cron=1.23' : 'http://localhost:8080/wp-cron.php?doing_wp_cron=1.23' ) === (string) ( $cron_rewritten['url'] ?? '' ),
	'cron_loopback_rewrite'
);
$cron_keep = \Trans\Queue::filter_cron_request_loopback(
	array(
		'url' => 'https://example.com/wp-cron.php?doing_wp_cron=9',
		'key' => 9,
		'args' => array(),
	)
);
$assert(
	'https://example.com/wp-cron.php?doing_wp_cron=9' === (string) ( $cron_keep['url'] ?? '' ),
	'cron_loopback_keep_remote'
);

// DISABLE_WP_CRON + đã thấy CLI → không báo queue tắt.
$h_cli = \Trans\Queue::classify_health(
	array(
		'db_ok'               => true,
		'waiting'             => 1,
		'running'             => 0,
		'ready'               => 1,
		'retry_scheduled'     => 0,
		'expired_lease'       => 0,
		'failed'              => 0,
		'oldest_wait_seconds' => 600,
		'next_cron'           => time() - 120,
		'last_runner_at'      => \Trans\Jobs::now(),
		'last_runner_source'  => \Trans\Queue::SOURCE_CLI,
		'schedule'            => array( 'ok' => true, 'code' => 'scheduled', 'message' => '' ),
		'disable_wp_cron'     => true,
	)
);
$assert( 'ready_stale' === $h_cli['code'] && str_contains( $h_cli['detail'], 'WP-CLI' ), 'disable_cron_with_cli' );

// Ready nhưng chưa từng runner.
$h_never = \Trans\Queue::classify_health(
	array(
		'db_ok'               => true,
		'waiting'             => 1,
		'running'             => 0,
		'ready'               => 1,
		'retry_scheduled'     => 0,
		'expired_lease'       => 0,
		'failed'              => 0,
		'oldest_wait_seconds' => 10,
		'next_cron'           => false,
		'last_runner_at'      => '',
		'last_runner_source'  => '',
		'schedule'            => array( 'ok' => false, 'code' => 'schedule_failed', 'message' => 'x' ),
		'disable_wp_cron'     => false,
	)
);
$assert( 'schedule_failed' === $h_never['code'] || 'ready_never_ran' === $h_never['code'], 'ready_or_schedule_fail' );

// Claim hết lease.
$lease_src = $mk( 'Queue Lease ' . $nonce );
$ql        = \Trans\Enqueue::attempt( $lease_src, $user_id );
$assert( in_array( $ql['code'], array( 'queued', 'queued_no_schedule' ), true ), 'lease_fixture_queued' );
$lid = (int) $ql['job_id'];
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'      => \Trans\Jobs::RUNNING,
		'claim_token' => 'lease-test',
		'lease_until' => gmdate( 'Y-m-d H:i:s', time() - 120 ),
	),
	array( 'id' => $lid ),
	array( '%s', '%s', '%s' ),
	array( '%d' )
);
$lease_q = \Trans\Queue::query_expired_lease_count();
$assert( $lease_q['ok'] && (int) $lease_q['count'] >= 1, 'expired_lease_counted' );
$claimed = \Trans\Jobs::claim_id( $lid );
$assert( is_array( $claimed ), 'expired_lease_reclaim' );
if ( is_array( $claimed ) ) {
	\Trans\Jobs::finish( $claimed, \Trans\Jobs::FAILED, 'auth', 'API từ chối kiểm soát' );
}
$assert( \Trans\Jobs::is_manual_retryable( (array) \Trans\Jobs::job( $lid ) ), 'api_reject_retryable' );

// Phân loại lỗi DB (chuỗi).
$assert( 'schema_error' === \Trans\Queue::classify_db_error( "Table 'x.trans_jobs' doesn't exist" ), 'db_schema_class' );
$assert( 'lock_busy' !== \Trans\Queue::classify_db_error( 'GET_LOCK failed' ), 'db_lock_class_name' );
$assert( 'lock_error' === \Trans\Queue::classify_db_error( 'GET_LOCK failed' ), 'db_lock_class' );

// Worker nguồn CLI (eval-file không set WP_CLI) — mark thủ công.
\Trans\Queue::mark_runner( \Trans\Queue::SOURCE_CLI );
$assert( \Trans\Queue::SOURCE_CLI === \Trans\Queue::last_runner_source(), 'runner_source_cli' );
$assert( '' !== \Trans\Queue::last_runner_at(), 'runner_at_set' );

// Dọn job diag/lease rồi worker xử lý phần còn lại nếu cần.
foreach ( array( (int) $qs['job_id'], $lid ) as $cleanup_jid ) {
	$j = \Trans\Jobs::job( $cleanup_jid );
	if ( is_array( $j ) && in_array( (string) $j['status'], array( \Trans\Jobs::PENDING, \Trans\Jobs::RETRY, \Trans\Jobs::RUNNING ), true ) ) {
		$wpdb->update(
			\Trans\Schema::jobs_table(),
			array(
				'status'      => \Trans\Jobs::FAILED,
				'result_code' => 'test_cleanup',
				'claim_token' => null,
				'lease_until' => null,
			),
			array( 'id' => $cleanup_jid ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}
}

add_filter( 'trans_schedule_queue', '__return_false' );

// --- UI hàng đợi: nguồn / loại yêu cầu / không suy từ target_id ---
wp_set_current_user( $user_id );
$ui_page = $mk( 'Queue UI Page ' . $nonce );
$ui_q    = \Trans\Enqueue::attempt( $ui_page, $user_id );
$assert( in_array( $ui_q['code'], array( 'queued', 'queued_no_schedule' ), true ), 'ui_enqueue' );
$ui_job  = \Trans\Jobs::job( (int) $ui_q['job_id'] );
$assert( is_array( $ui_job ) && \Trans\Jobs::KIND_TRANSLATE === (string) ( $ui_job['request_kind'] ?? '' ), 'request_kind_translate' );
\Trans\Worker::run_job( (int) $ui_q['job_id'] );
$ui_done = \Trans\Jobs::job( (int) $ui_q['job_id'] );
$assert( is_array( $ui_done ) && 'draft_created' === (string) ( $ui_done['result_code'] ?? '' ), 'ui_draft_created' );
// Sau draft, target_id đã có — Loại vẫn là Tạo bản Anh, không phải đề xuất.
$list_ui = \Trans\Jobs::list_jobs( array( 'per_page' => 50 ) );
$payloads = \Trans\QueueAdmin::rows_payload( $list_ui['rows'] );
$found_ui = null;
foreach ( $payloads as $p ) {
	if ( (int) ( $p['id'] ?? 0 ) === (int) $ui_q['job_id'] ) {
		$found_ui = $p;
		break;
	}
}
$assert( is_array( $found_ui ), 'ui_payload_found' );
$assert( \Trans\Jobs::KIND_TRANSLATE === (string) ( $found_ui['request_kind'] ?? '' ), 'ui_kind_not_from_target' );
$assert( str_contains( (string) ( $found_ui['kind'] ?? '' ), 'Tạo bản Anh' ), 'ui_kind_label_translate' );
$assert( str_contains( (string) ( $found_ui['status_label'] ?? '' ), 'Đã tạo bản nháp' ), 'ui_status_draft_label' );
$assert( str_contains( (string) ( $found_ui['source_secondary'] ?? '' ), 'Trang · #' ), 'ui_source_secondary' );
$assert( 'Mở bản Anh' === (string) ( $found_ui['action_label'] ?? '' ), 'ui_action_open_en' );

// Reuse the same job snapshot, as polling does when only the EN post changes.
$ui_target = (int) $found_ui['target_id'];
foreach ( array( 'publish' => 'Đã xuất bản', 'draft' => 'Đã tạo bản nháp' ) as $state => $label ) {
	wp_update_post( array( 'ID' => $ui_target, 'post_status' => $state ) );
	$updated = array_column( \Trans\QueueAdmin::rows_payload( $list_ui['rows'] ), null, 'id' );
	$assert( $label === ( $updated[ $ui_q['job_id'] ]['status_label'] ?? '' ), 'ui_live_target_' . $state );
}

// Completed snapshot must not block recreation after permanent deletion of EN.
// Trash and unlinked surviving drafts remain protected.
$recreate_id = (int) $ui_q['job_id'];
$recreate_source_hash = (string) $ui_done['source_hash'];
$old_token = (string) $ui_done['run_token'];
$assert( wp_trash_post( $ui_target ) instanceof WP_Post, 'recreate_trash_target' );
$trashed_target = \Trans\Jobs::target( (int) $ui_done['target_row_id'] );
$assert( ! \Trans\Jobs::can_recreate_completed( $ui_done, $trashed_target ?? array() ), 'recreate_trash_protected' );
$trash_payload = \Trans\QueueAdmin::rows_payload( array( array_merge( $ui_done, (array) $trashed_target, array( 'id' => $recreate_id ) ) ) )[0];
$assert( empty( $trash_payload['target_missing'] ) && empty( $trash_payload['retryable'] ), 'recreate_trash_no_action' );
$assert( wp_delete_post( $ui_target, true ) instanceof WP_Post, 'recreate_delete_target' );
$assert( null === \Trans\Languages::resolve()->translation( $ui_page, 'en' ), 'recreate_mapping_removed' );
$recreate_row = array_merge( $ui_done, (array) \Trans\Jobs::target( (int) $ui_done['target_row_id'] ), array( 'id' => $recreate_id ) );
$recreate_payload = \Trans\QueueAdmin::rows_payload( array( $recreate_row ) )[0];
$assert( ! empty( $recreate_payload['retryable'] ) && 'Tạo lại bản Anh' === $recreate_payload['action_label'] && 'Bản Anh đã bị xóa' === $recreate_payload['status_label'], 'recreate_history_action' );
$missing_recreate = \Trans\MissingEnQuery::query( array( 'id' => $ui_page, 'user_id' => $user_id ) );
$assert( ! empty( $missing_recreate['items'][0]['selectable'] ), 'recreate_missing_list_selectable' );
$recreate_group = \Trans\Enqueue::attempt_group( array( $ui_page ), $user_id );
$assert( 1 === count( $recreate_group['queued'] ?? array() ), 'recreate_missing_tab_group' );
$reopened = \Trans\Jobs::job( $recreate_id );
$assert( \Trans\Jobs::PENDING === ( $reopened['status'] ?? '' ) && empty( $reopened['run_token'] )
	&& $recreate_source_hash === ( $reopened['source_hash'] ?? '' ) && (int) $ui_done['attempts'] === (int) $reopened['attempts'], 'recreate_same_snapshot_fresh_execution' );
$recreate_dup = \Trans\Enqueue::manual_retry( $recreate_id, $user_id );
$assert( 'in_progress' === $recreate_dup['code'] && $recreate_id === (int) $recreate_dup['job_id'], 'recreate_no_duplicate' );
\Trans\Worker::run_job( $recreate_id );
$new_target = \Trans\Languages::resolve()->translation( $ui_page, 'en' );
$new_done = \Trans\Jobs::job( $recreate_id );
$assert( $new_target > 0 && $new_target !== $ui_target && get_post( $new_target )
	&& 'draft_created' === ( $new_done['result_code'] ?? '' ) && $old_token !== ( $new_done['run_token'] ?? '' ), 'recreate_worker_new_target' );
if ( $new_target ) {
	$assert( 'linked' === \Trans\Enqueue::attempt( $ui_page, $user_id )['code'], 'recreate_current_link_protected' );
	wp_delete_post( $new_target, true );
}
$history_retry = \Trans\Enqueue::manual_retry( $recreate_id, $user_id );
$assert( in_array( $history_retry['code'], array( 'queued', 'queued_no_schedule' ), true ), 'recreate_history_retry' );
\Trans\Worker::run_job( $recreate_id );
$third_target = \Trans\Languages::resolve()->translation( $ui_page, 'en' );
$assert( $third_target > 0 && $third_target !== $new_target && $third_target !== $ui_target, 'recreate_history_worker_new_target' );
if ( $third_target ) {
	wp_delete_post( $third_target, true );
}
$direct_recreate = \Trans\Enqueue::attempt( $ui_page, $user_id, array( 'direct' => true ) );
$assert( 'draft_created' === $direct_recreate['code'] && (int) $direct_recreate['target_post_id'] > 0
	&& (int) $direct_recreate['target_post_id'] !== $third_target, 'recreate_direct_same_snapshot' );
if ( ! empty( $direct_recreate['target_post_id'] ) ) {
	$track[] = (int) $direct_recreate['target_post_id'];
}

// Nguồn đã xóa.
$del_id = $mk( 'Queue Deleted ' . $nonce );
$dq     = \Trans\Enqueue::attempt( $del_id, $user_id );
$assert( in_array( $dq['code'], array( 'queued', 'queued_no_schedule' ), true ), 'del_queued' );
wp_delete_post( $del_id, true );
$track   = array_values( array_filter( $track, static fn( $id ) => (int) $id !== $del_id ) );
$del_job = \Trans\Jobs::job( (int) $dq['job_id'] );
$del_row = array_merge(
	(array) $del_job,
	array(
		'source_id'   => $del_id,
		'object_type' => 'page',
		'target_id'   => 0,
	)
);
$del_p = \Trans\QueueAdmin::rows_payload( array( $del_row ) )[0] ?? null;
$assert( is_array( $del_p ) && ! empty( $del_p['source_deleted'] ), 'ui_source_deleted' );
$assert( str_contains( (string) ( $del_p['source_primary'] ?? '' ), 'Nguồn đã bị xóa' ), 'ui_source_deleted_label' );
// Danh sách Hàng đợi không còn hiện job nguồn đã xóa.
$list_after_del = \Trans\Jobs::list_jobs( array( 'per_page' => 100 ) );
$seen_deleted   = false;
foreach ( $list_after_del['rows'] as $lr ) {
	if ( (int) ( $lr['id'] ?? 0 ) === (int) $dq['job_id'] || (int) ( $lr['source_id'] ?? 0 ) === $del_id ) {
		$seen_deleted = true;
		break;
	}
}
$assert( ! $seen_deleted, 'list_hides_deleted_source' );

// UX Block nhãn loại.
$blk = (int) wp_insert_post(
	array(
		'post_type'    => 'blocks',
		'post_status'  => 'publish',
		'post_title'   => 'Queue UI Block ' . $nonce,
		'post_content' => '<p>B</p>',
	),
	true
);
$track[] = $blk;
if ( $blk > 0 && function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $blk, 'vi' );
}
$bq = \Trans\Enqueue::attempt( $blk, $user_id );
$assert( in_array( $bq['code'], array( 'queued', 'queued_no_schedule' ), true ), 'block_queued' );
$bj = \Trans\Jobs::job( (int) $bq['job_id'] );
$br = array_merge(
	(array) $bj,
	array(
		'source_id'   => $blk,
		'object_type' => 'blocks',
		'target_id'   => 0,
	)
);
$bp = \Trans\QueueAdmin::rows_payload( array( $br ) )[0] ?? null;
$assert( is_array( $bp ) && str_contains( (string) ( $bp['source_secondary'] ?? '' ), 'UX Block · #' ), 'ui_block_secondary' );

// Tiêu đề trống.
$empty_t = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => '',
		'post_content' => '<p>x</p>',
		'post_name'    => 'queue-empty-title-' . $nonce,
	),
	true
);
$track[] = $empty_t;
if ( $empty_t > 0 && function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $empty_t, 'vi' );
}
$eq = \Trans\Enqueue::attempt( $empty_t, $user_id );
$assert( in_array( $eq['code'], array( 'queued', 'queued_no_schedule', 'queue_full' ), true ), 'empty_title_enqueue' );
if ( (int) $eq['job_id'] > 0 ) {
	$ej = \Trans\Jobs::job( (int) $eq['job_id'] );
	$er = array_merge(
		(array) $ej,
		array(
			'source_id'   => $empty_t,
			'object_type' => 'page',
			'target_id'   => 0,
		)
	);
	$ep = \Trans\QueueAdmin::rows_payload( array( $er ) )[0] ?? null;
	$assert( is_array( $ep ) && 'Không có tiêu đề' === (string) ( $ep['source_primary'] ?? '' ), 'ui_empty_title' );
}

// --- Missing EN list ---
\Trans\Queue::save_settings( array( 'max_waiting' => 20 ) );
$miss_nonce = 'miss-' . gmdate( 'His' ) . '-' . wp_generate_password( 4, false );
$miss_post  = (int) wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Missing Post ' . $miss_nonce,
		'post_content' => '<p>vi</p>',
		'post_name'    => 'missing-post-' . $miss_nonce,
	),
	true
);
$miss_page = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Missing Page ' . $miss_nonce,
		'post_content' => '<p>vi</p>',
		'post_name'    => 'missing-page-' . $miss_nonce,
	),
	true
);
$miss_block = 0;
if ( post_type_exists( 'blocks' ) ) {
	$miss_block = (int) wp_insert_post(
		array(
			'post_type'    => 'blocks',
			'post_status'  => 'publish',
			'post_title'   => 'Missing Block ' . $miss_nonce,
			'post_content' => '<p>block</p>',
			'post_name'    => 'missing-block-' . $miss_nonce,
		),
		true
	);
}
$track[] = $miss_post;
$track[] = $miss_page;
$track[] = $miss_block;
foreach ( array( $miss_post, $miss_page, $miss_block ) as $mid ) {
	if ( $mid > 0 && function_exists( 'pll_set_post_language' ) ) {
		pll_set_post_language( $mid, 'vi' );
	}
}

$has_en_src = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Has EN VI ' . $miss_nonce,
		'post_content' => '<p>vi</p>',
		'post_name'    => 'has-en-vi-' . $miss_nonce,
	),
	true
);
$has_en_tgt = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'draft',
		'post_title'   => 'Has EN Draft ' . $miss_nonce,
		'post_content' => '<p>en</p>',
		'post_name'    => 'has-en-draft-' . $miss_nonce,
	),
	true
);
$track[] = $has_en_src;
$track[] = $has_en_tgt;
if ( $has_en_src > 0 && $has_en_tgt > 0 && function_exists( 'pll_set_post_language' ) && function_exists( 'pll_save_post_translations' ) ) {
	pll_set_post_language( $has_en_src, 'vi' );
	pll_set_post_language( $has_en_tgt, 'en' );
	pll_save_post_translations(
		array(
			'vi' => $has_en_src,
			'en' => $has_en_tgt,
		)
	);
}

$pending_src = $mk( 'Missing Pending ' . $miss_nonce );
$pend_q      = \Trans\Enqueue::attempt( $pending_src, $user_id );
$assert( in_array( $pend_q['code'], array( 'queued', 'queued_no_schedule' ), true ), 'missing_pending_enqueued' );

$failed_src = $mk( 'Missing Failed ' . $miss_nonce );
$fail_q     = \Trans\Enqueue::attempt( $failed_src, $user_id );
$assert( (int) $fail_q['job_id'] > 0, 'missing_fail_job' );
if ( (int) $fail_q['job_id'] > 0 ) {
	$wpdb->update(
		\Trans\Schema::jobs_table(),
		array(
			'status'        => \Trans\Jobs::FAILED,
			'result_code'   => 'test_fail',
			'error_message' => 'forced fail',
			'claim_token'   => null,
			'lease_until'   => null,
			'request_kind'  => \Trans\Jobs::KIND_TRANSLATE,
			'updated_at'    => \Trans\Jobs::now(),
		),
		array( 'id' => (int) $fail_q['job_id'] ),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
		array( '%d' )
	);
}

$miss_list = \Trans\MissingEnQuery::query(
	array(
		'post_type' => 'all',
		's'         => $miss_nonce,
		'page'      => 1,
		'per_page'  => 20,
		'user_id'   => $user_id,
	)
);
$assert( \Trans\MissingEnQuery::STATUS_OK === $miss_list['status'] || \Trans\MissingEnQuery::STATUS_EMPTY === $miss_list['status'], 'missing_query_status' );
$miss_ids = array();
foreach ( $miss_list['items'] as $row ) {
	$miss_ids[ (int) $row['id'] ] = true;
}
$assert( isset( $miss_ids[ $miss_post ] ), 'missing_lists_post' );
$assert( isset( $miss_ids[ $miss_page ] ), 'missing_lists_page' );
if ( $miss_block > 0 ) {
	$assert( isset( $miss_ids[ $miss_block ] ), 'missing_lists_block' );
}
$assert( ! isset( $miss_ids[ $has_en_src ] ), 'missing_hides_has_en' );
$assert( ! isset( $miss_ids[ $pending_src ] ), 'missing_hides_pending_job' );
$assert( ! isset( $miss_ids[ $failed_src ] ), 'missing_hides_failed_job' );

$lookahead = array( 's' => $miss_nonce, 'user_id' => $user_id, 'per_page' => 1, 'lookahead' => true );
$first_page = \Trans\MissingEnQuery::query( $lookahead );
$next_page = \Trans\MissingEnQuery::query( $lookahead + array( 'page' => 2 ) );
$assert( $first_page['has_more'] && null === $first_page['total'], 'missing_lookahead_no_fake_count' );
$assert( array_merge( $first_page['items'], $next_page['items'] ) === array_slice( $miss_list['items'], 0, 2 ), 'missing_pages_match_full_list' );
$statuses = \Trans\Jobs::list_statuses( array( $pending_src, $failed_src ) );
foreach ( array( $pending_src, $failed_src ) as $source ) {
	$assert( ( $statuses[ $source ]['open_status'] ?? null ) === ( \Trans\Jobs::open_for_source( $source )['status'] ?? null ), 'bulk_open_matches_single_' . $source );
	$assert( ( $statuses[ $source ]['status'] ?? null ) === ( \Trans\Jobs::latest_for_source( $source )['status'] ?? null ), 'bulk_latest_matches_single_' . $source );
}
$summary = \Trans\Queue::snapshot();
$assert( $summary['waiting'] === \Trans\Queue::waiting_count() && $summary['running'] === \Trans\Queue::running_count(), 'combined_queue_counts' );
$assert( $summary['failed'] === \Trans\Queue::query_failed_open_count()['count'], 'combined_failed_count' );

$retry_fail = \Trans\Enqueue::manual_retry( (int) $fail_q['job_id'], $user_id );
$assert( in_array( $retry_fail['code'], array( 'queued', 'queued_no_schedule', 'in_progress' ), true ), 'failed_retry_from_queue' );

$group_from_list = \Trans\Enqueue::attempt_group(
	array( $miss_post, $miss_page ),
	$user_id,
	\Trans\QueueGroups::MODE_MISSING
);
$assert( ! empty( $group_from_list['ok'] ), 'missing_group_enqueue_ok' );
$assert( count( $group_from_list['queued'] ) >= 1, 'missing_group_queued' );

$miss_after = \Trans\MissingEnQuery::query(
	array(
		'post_type' => 'page',
		's'         => $miss_nonce,
		'page'      => 1,
		'per_page'  => 20,
		'user_id'   => $user_id,
	)
);
$after_ids = array();
foreach ( $miss_after['items'] as $row ) {
	$after_ids[ (int) $row['id'] ] = true;
}
$assert( ! isset( $after_ids[ $miss_page ] ), 'missing_removes_after_enqueue' );

// Hủy job đang chờ.
$cancel_src = $mk( 'Cancel Waiting ' . $miss_nonce );
$cancel_q   = \Trans\Enqueue::attempt( $cancel_src, $user_id );
$assert( (int) $cancel_q['job_id'] > 0, 'cancel_fixture_queued' );
$cancel_res = \Trans\Enqueue::cancel( (int) $cancel_q['job_id'], $user_id );
$assert( 'cancelled' === $cancel_res['code'], 'cancel_waiting_ok' );
$cancel_job = \Trans\Jobs::job( (int) $cancel_q['job_id'] );
$assert( is_array( $cancel_job ) && \Trans\Jobs::FAILED === $cancel_job['status'] && 'cancelled' === (string) $cancel_job['result_code'], 'cancel_job_terminal' );
$assert( null === \Trans\Jobs::open_for_source( $cancel_src ), 'cancel_no_open_job' );
$running_block = \Trans\Enqueue::cancel( (int) $cancel_q['job_id'], $user_id );
$assert( 'not_cancellable' === $running_block['code'], 'cancel_already_done' );
$cp = \Trans\QueueAdmin::rows_payload(
	array(
		array_merge(
			(array) $cancel_job,
			array(
				'source_id'   => $cancel_src,
				'object_type' => 'page',
				'target_id'   => 0,
			)
		),
	)
)[0] ?? null;
$assert( is_array( $cp ) && 'Đã hủy' === (string) ( $cp['status_label'] ?? '' ), 'ui_cancelled_label' );
$assert( empty( $cp['cancellable'] ), 'ui_cancelled_not_cancellable' );

// --- Siết lịch claimable (enqueue → cron near now) ---
remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_true' );
$wpdb->query(
	$wpdb->prepare(
		'UPDATE ' . \Trans\Schema::jobs_table()
		. ' SET status = %s, result_code = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
		. ' WHERE status IN (%s, %s, %s)',
		\Trans\Jobs::FAILED,
		'test_lat_reset',
		\Trans\Jobs::now(),
		\Trans\Jobs::PENDING,
		\Trans\Jobs::RETRY,
		\Trans\Jobs::RUNNING
	)
);
while ( false !== ( $prev_cron = wp_next_scheduled( \Trans\Queue::CRON_HOOK ) ) ) {
	wp_unschedule_event( (int) $prev_cron, \Trans\Queue::CRON_HOOK );
}

$lat_src = $mk( 'Lat Ready ' . $nonce );
$lat_q   = \Trans\Enqueue::attempt( $lat_src, $user_id );
$assert( in_array( $lat_q['code'], array( 'queued', 'queued_no_schedule' ), true ), 'lat_enqueue' );
$assert( \Trans\Jobs::has_claimable_now(), 'lat_claimable_now' );
$lat_when = wp_next_scheduled( \Trans\Queue::CRON_HOOK );
$assert( false !== $lat_when && (int) $lat_when <= time() + 2, 'schedule_when_ready_is_now' );
$sched_lat = \Trans\Queue::last_schedule_status();
$assert( defined( 'WP_CLI' ) && WP_CLI && ! empty( $sched_lat['ok'] ), 'cli_schedules_without_loopback' );

$previous_pause = get_option( \Trans\Queue::OPTION_PAUSED, null );
try {
	update_option( \Trans\Queue::OPTION_PAUSED, '1', false );
	$assert( array() === \Trans\Worker::run( 1 ), 'pause_skips_new_claims' );
	$assert( \Trans\Jobs::PENDING === \Trans\Jobs::job( (int) $lat_q['job_id'] )['status'], 'pause_preserves_pending' );
	$assert( 'paused' === \Trans\Queue::activate_worker()['code'], 'pause_skips_activation' );
	update_option( \Trans\Queue::OPTION_PAUSED, '0', false );
	$assert( ! \Trans\Queue::paused() && \Trans\Jobs::has_claimable_now(), 'resume_keeps_ready_job' );
} finally {
	if ( null === $previous_pause ) {
		delete_option( \Trans\Queue::OPTION_PAUSED );
	} else {
		update_option( \Trans\Queue::OPTION_PAUSED, $previous_pause, false );
	}
}

// Event due sẵn → giữ, không mất hook.
$due_ts = time() - 30;
while ( false !== ( $prev_cron = wp_next_scheduled( \Trans\Queue::CRON_HOOK ) ) ) {
	wp_unschedule_event( (int) $prev_cron, \Trans\Queue::CRON_HOOK );
}
wp_schedule_single_event( $due_ts, \Trans\Queue::CRON_HOOK );
$keep = \Trans\Queue::schedule_if_needed();
$assert( ! empty( $keep['ok'] ) && 'already_scheduled' === (string) ( $keep['code'] ?? '' ), 'keep_due_event' );
$assert( (int) wp_next_scheduled( \Trans\Queue::CRON_HOOK ) === $due_ts, 'keep_due_timestamp' );

// Lịch tương lai + job mới ready → kéo về now.
while ( false !== ( $prev_cron = wp_next_scheduled( \Trans\Queue::CRON_HOOK ) ) ) {
	wp_unschedule_event( (int) $prev_cron, \Trans\Queue::CRON_HOOK );
}
wp_schedule_single_event( time() + 3600, \Trans\Queue::CRON_HOOK );
$beat = \Trans\Queue::activate_worker();
$assert( ! empty( $beat['ok'] ), 'new_ready_beats_future_ok' );
$beat_next = wp_next_scheduled( \Trans\Queue::CRON_HOOK );
$assert( false !== $beat_next && (int) $beat_next <= time() + 2, 'new_ready_beats_future_cron' );

// Chỉ retry tương lai → hẹn đúng available_at.
$wpdb->query(
	$wpdb->prepare(
		'UPDATE ' . \Trans\Schema::jobs_table()
		. ' SET status = %s, result_code = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
		. ' WHERE status IN (%s, %s, %s)',
		\Trans\Jobs::FAILED,
		'test_lat_future',
		\Trans\Jobs::now(),
		\Trans\Jobs::PENDING,
		\Trans\Jobs::RETRY,
		\Trans\Jobs::RUNNING
	)
);
$fut_src = $mk( 'Lat Future ' . $nonce );
$fut_q   = \Trans\Enqueue::attempt( $fut_src, $user_id );
$fut_at  = gmdate( 'Y-m-d H:i:s', time() + 600 );
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'       => \Trans\Jobs::RETRY,
		'available_at' => $fut_at,
	),
	array( 'id' => (int) $fut_q['job_id'] ),
	array( '%s', '%s' ),
	array( '%d' )
);
while ( false !== ( $prev_cron = wp_next_scheduled( \Trans\Queue::CRON_HOOK ) ) ) {
	wp_unschedule_event( (int) $prev_cron, \Trans\Queue::CRON_HOOK );
}
$assert( ! \Trans\Jobs::has_claimable_now(), 'future_not_claimable' );
$fut_sched = \Trans\Queue::schedule_if_needed();
$fut_ts    = strtotime( $fut_at . ' UTC' );
$fut_next  = wp_next_scheduled( \Trans\Queue::CRON_HOOK );
$assert( ! empty( $fut_sched['ok'] ) && false !== $fut_next && abs( (int) $fut_next - (int) $fut_ts ) <= 2, 'schedule_future_retry_only' );

// Running hết lease → claimable.
$lease_src2 = $mk( 'Lat Lease ' . $nonce );
$lease_q2   = \Trans\Enqueue::attempt( $lease_src2, $user_id );
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'       => \Trans\Jobs::RUNNING,
		'claim_token'  => 'lat-lease',
		'lease_until'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
		'available_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ),
	),
	array( 'id' => (int) $lease_q2['job_id'] ),
	array( '%s', '%s', '%s', '%s' ),
	array( '%d' )
);
// Fail the future retry so only lease job matters for has_claimable.
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array( 'status' => \Trans\Jobs::FAILED, 'result_code' => 'test_lat_skip' ),
	array( 'id' => (int) $fut_q['job_id'] ),
	array( '%s', '%s' ),
	array( '%d' )
);
$assert( \Trans\Jobs::has_claimable_now(), 'expired_lease_counts_ready' );

$h_due = \Trans\Queue::classify_health(
	array(
		'db_ok'               => true,
		'waiting'             => 1,
		'running'             => 0,
		'ready'               => 1,
		'retry_scheduled'     => 0,
		'expired_lease'       => 0,
		'failed'              => 0,
		'oldest_wait_seconds' => 10,
		'next_cron'           => time() - 5,
		'last_runner_at'      => \Trans\Jobs::now(),
		'last_runner_source'  => \Trans\Queue::SOURCE_CRON,
		'schedule'            => array( 'ok' => true, 'code' => 'scheduled', 'message' => '' ),
		'disable_wp_cron'     => false,
	)
);
$assert( 'waiting_scheduled' === $h_due['code'] && ( str_contains( $h_due['detail'], 'Đã gửi kích WP-Cron' ) || str_contains( $h_due['detail'], 'doing_cron' ) ), 'health_spawn_copy' );

\Trans\Queue::save_settings( array( 'max_waiting' => \Trans\Queue::DEFAULT_MAX_WAIT ) );
foreach ( $track as $pid ) {
	if ( $pid > 0 ) {
		\Trans\Jobs::delete_for_source( (int) $pid );
		wp_delete_post( $pid, true );
	}
}
// Không để job chờ sót làm hỏng claim của runner khác (m1).
$wpdb->query(
	$wpdb->prepare(
		'UPDATE ' . \Trans\Schema::jobs_table()
		. ' SET status = %s, result_code = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
		. ' WHERE status IN (%s, %s, %s)',
		\Trans\Jobs::FAILED,
		'test_runner_cleanup',
		\Trans\Jobs::now(),
		\Trans\Jobs::PENDING,
		\Trans\Jobs::RETRY,
		\Trans\Jobs::RUNNING
	)
);

echo 'failures=' . $failures . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
