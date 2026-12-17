<?php
/**
 * Đo độ trễ Admin enqueue vs enqueue→claim (FakeProvider). Staging/local Docker.
 *
 * Chạy:
 *   docker compose --profile tools run --rm -e TRANS_USE_FAKE_PROVIDER=1 \
 *     wpcli eval-file wp-content/plugins/Trans/tests/queue-latency-acceptance.php
 *
 * Chứng minh CLI không cần Admin/loopback:
 *   add_filter('pre_http_request', fn() => new WP_Error('blocked','no loopback'));
 *   đóng tab Admin → chỉ `wp trans work --limit=5`.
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
add_filter( 'trans_schedule_queue', '__return_true' );

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();
\Trans\Schema::migrate();
\Trans\Queue::save_settings( array( 'max_waiting' => 20 ) );

global $wpdb;
$wpdb->query(
	$wpdb->prepare(
		'UPDATE ' . \Trans\Schema::jobs_table()
		. ' SET status = %s, result_code = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
		. ' WHERE status IN (%s, %s, %s)',
		\Trans\Jobs::FAILED,
		'lat_accept_reset',
		\Trans\Jobs::now(),
		\Trans\Jobs::PENDING,
		\Trans\Jobs::RETRY,
		\Trans\Jobs::RUNNING
	)
);
while ( false !== ( $prev = wp_next_scheduled( \Trans\Queue::CRON_HOOK ) ) ) {
	wp_unschedule_event( (int) $prev, \Trans\Queue::CRON_HOOK );
}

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

$nonce = 'lat-' . gmdate( 'His' ) . '-' . wp_generate_password( 4, false );
$ms    = static function ( float $start ): float {
	return round( ( microtime( true ) - $start ) * 1000, 1 );
};

// 1) Queue rảnh → 1 job: đo enqueue Admin + claim.
$p1 = $mk( 'Lat Acc 1 ' . $nonce );
$t0 = microtime( true );
$q1 = \Trans\Enqueue::attempt( $p1, $user_id );
$admin_enqueue_ms = $ms( $t0 );
$assert( 'queued' === $q1['code'] || 'queued_no_schedule' === $q1['code'], 'idle_enqueue' );
echo 'metric admin_enqueue_ms=' . $admin_enqueue_ms . PHP_EOL;

$t_claim = microtime( true );
$job_id  = (int) $q1['job_id'];
$claimed = null;
for ( $i = 0; $i < 5 && null === $claimed; $i++ ) {
	\Trans\Queue::activate_worker();
	$claimed = \Trans\Jobs::claim();
}
$enqueue_to_claim_ms = $ms( $t0 );
$assert( is_array( $claimed ) && (int) $claimed['id'] === $job_id, 'idle_claim' );
echo 'metric enqueue_to_claim_ms=' . $enqueue_to_claim_ms . PHP_EOL;
if ( is_array( $claimed ) ) {
	\Trans\Worker::run_job( (int) $claimed['id'] );
}

// 2) Nhóm 2.
$g1 = $mk( 'Lat Acc G1 ' . $nonce );
$g2 = $mk( 'Lat Acc G2 ' . $nonce );
$tg = microtime( true );
$grp = \Trans\Enqueue::attempt_group( array( $g1, $g2 ), $user_id );
$group_enqueue_ms = $ms( $tg );
$assert( ! empty( $grp['ok'] ) && count( $grp['queued'] ?? array() ) >= 2, 'group_enqueue' );
echo 'metric group_enqueue_ms=' . $group_enqueue_ms . PHP_EOL;
$w1 = \Trans\Worker::run( 1 );
$w2 = \Trans\Worker::run( 1 );
$assert( count( $w1 ) + count( $w2 ) >= 2, 'group_worker_drain' );

// 3) Retry tương lai — không claim sớm.
$r = $mk( 'Lat Acc Retry ' . $nonce );
$rq = \Trans\Enqueue::attempt( $r, $user_id );
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'       => \Trans\Jobs::RETRY,
		'available_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ),
	),
	array( 'id' => (int) $rq['job_id'] )
);
$assert( null === \Trans\Jobs::claim(), 'future_retry_no_early_claim' );

// 4) Backlog sau limit=1.
$b1 = $mk( 'Lat Acc B1 ' . $nonce );
$b2 = $mk( 'Lat Acc B2 ' . $nonce );
\Trans\Enqueue::attempt( $b1, $user_id );
\Trans\Enqueue::attempt( $b2, $user_id );
$one = \Trans\Worker::run( 1 );
$assert( 1 === count( $one ), 'backlog_one_pass' );
$assert( \Trans\Jobs::has_claimable_now(), 'backlog_still_ready' );
\Trans\Worker::run( 5 );

// 5) Expired lease reclaim.
$el = $mk( 'Lat Acc Lease ' . $nonce );
$eq = \Trans\Enqueue::attempt( $el, $user_id );
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'      => \Trans\Jobs::RUNNING,
		'claim_token' => 'lat-acc-lease',
		'lease_until' => gmdate( 'Y-m-d H:i:s', time() - 30 ),
	),
	array( 'id' => (int) $eq['job_id'] )
);
$reclaim = \Trans\Jobs::claim();
$assert( is_array( $reclaim ) && (int) $reclaim['id'] === (int) $eq['job_id'], 'expired_lease_reclaim' );
if ( is_array( $reclaim ) ) {
	\Trans\Worker::run_job( (int) $reclaim['id'] );
}

// 6) Cron + CLI chồng — không double-complete.
$c1 = $mk( 'Lat Acc Race ' . $nonce );
$cq = \Trans\Enqueue::attempt( $c1, $user_id );
$jid = (int) $cq['job_id'];
$r_a = \Trans\Worker::run( 1 );
$r_b = \Trans\Worker::run( 1 );
$job = \Trans\Jobs::job( $jid );
$assert( is_array( $job ) && \Trans\Jobs::COMPLETED === $job['status'], 'race_completed_once' );
$assert( 1 === count( $r_a ) && 0 === count( $r_b ), 'race_second_empty' );

// 7) Loopback tắt — CLI vẫn chạy.
$blocked = static function () {
	return new WP_Error( 'trans_lat_block', 'loopback blocked' );
};
add_filter( 'pre_http_request', $blocked, 10, 1 );
$cli = $mk( 'Lat Acc CLI ' . $nonce );
$cq2 = \Trans\Enqueue::attempt( $cli, $user_id );
\Trans\Queue::activate_worker(); // spawn fail im lặng
$out = \Trans\Worker::run( 1 );
remove_filter( 'pre_http_request', $blocked, 10 );
$assert( 1 === count( $out ) && 'draft_created' === ( $out[0]['code'] ?? '' ), 'cli_without_loopback' );

echo "\n--- Hướng dẫn chạy lại ---\n";
echo "1) Fake queue-runner: wpcli eval-file wp-content/plugins/Trans/tests/queue-runner.php\n";
echo "2) Script này: wpcli eval-file wp-content/plugins/Trans/tests/queue-latency-acceptance.php\n";
echo "3) Bootstrap idle: time wp eval 'return;' && time wp trans work --limit=1\n";
echo "4) VPS runner: docker/trans-worker.sh (+ supervisord example, autostart=false)\n";
echo "5) Shared hosting: cron gọi wp-cron.php; DISABLE_WP_CRON → bắt buộc cron/CLI\n";

foreach ( $track as $pid ) {
	if ( $pid > 0 ) {
		\Trans\Jobs::delete_for_source( (int) $pid );
		wp_delete_post( $pid, true );
	}
}
$wpdb->query(
	$wpdb->prepare(
		'UPDATE ' . \Trans\Schema::jobs_table()
		. ' SET status = %s, result_code = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
		. ' WHERE status IN (%s, %s, %s)',
		\Trans\Jobs::FAILED,
		'lat_accept_cleanup',
		\Trans\Jobs::now(),
		\Trans\Jobs::PENDING,
		\Trans\Jobs::RETRY,
		\Trans\Jobs::RUNNING
	)
);

echo 'failures=' . $failures . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
