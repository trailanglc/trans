<?php
/**
 * Kiểm thử M4.1/M4.2: snapshot, fingerprint, gate, FakeProvider dispatch.
 * Không gọi API dịch thật. Khôi phục option/giá kể cả khi assert fail.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/_bootstrap-fake.php';

if ( ! defined( 'TRANS_USE_FAKE_PROVIDER' ) ) {
	define( 'TRANS_USE_FAKE_PROVIDER', true );
}

$GLOBALS['trans_m4_failures'] = 0;
$GLOBALS['trans_m4_cleanup']  = static function (): void {};

/**
 * @param mixed $condition
 */
function trans_m4_assert( $condition, string $name ): void {
	if ( $condition ) {
		echo "ok {$name}\n";
		return;
	}
	++$GLOBALS['trans_m4_failures'];
	echo "FAIL {$name}\n";
}

$schema_before  = (int) get_option( \Trans\Schema::OPTION, 0 );

$baseline_meta = array();
foreach ( array( 97, 334, 578, 579, 936, 937 ) as $keep ) {
	$p = get_post( $keep );
	$baseline_meta[ $keep ] = $p instanceof WP_Post
		? array(
			'title'   => (string) $p->post_title,
			'status'  => (string) $p->post_status,
			'content' => (string) $p->post_content,
			'name'    => (string) $p->post_name,
		)
		: null;
}

$GLOBALS['trans_m4_cleanup'] = static function (): void {};

register_shutdown_function(
	static function (): void {
		if ( is_callable( $GLOBALS['trans_m4_cleanup'] ?? null ) ) {
			( $GLOBALS['trans_m4_cleanup'] )();
		}
	}
);

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();

\Trans\Schema::migrate();
trans_m4_assert( (int) get_option( \Trans\Schema::OPTION ) >= 7, 'schema_v7' );
trans_m4_assert( $schema_before <= (int) \Trans\Schema::VERSION, 'schema_upgrade_compatible' );

$map = new class() implements \Trans\LanguageMap {
	/** @var array<string, array<int, bool>> */
	public array $languages = array( 'vi' => array(), 'en' => array() );
	/** @var array<int, int> */
	public array $links = array();
	public function readiness(): array {
		return array( 'ok' => true, 'reasons' => array() );
	}
	public function language( int $post_id ): ?string {
		foreach ( $this->languages as $slug => $ids ) {
			if ( isset( $ids[ $post_id ] ) ) {
				return $slug;
			}
		}
		return null;
	}
	public function translation( int $post_id, string $language ): ?int {
		return \Trans\SiteStatus::TARGET_SLUG === $language ? ( $this->links[ $post_id ] ?? null ) : null;
	}
	public function link( int $source_id, int $target_id ): bool {
		$this->languages['vi'][ $source_id ] = true;
		$this->languages['en'][ $target_id ] = true;
		$this->links[ $source_id ]           = $target_id;
		return true;
	}
};
add_filter(
	'trans_language_map',
	static function () use ( $map ) {
		return $map;
	}
);
add_filter( 'trans_schedule_queue', '__return_false' );

$fixture_ids = array();
$en_ids      = array();

try {
	// --- Snapshot exclusion giữa chunk ---
	$ids = array();
	for ( $i = 0; $i < 25; $i++ ) {
		$id = (int) wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'M4 bulk fixture ' . $i,
				'post_content' => '<p>Nội dung bulk ' . $i . ' xả kèo.</p>',
			),
			true
		);
		$ids[]         = $id;
		$fixture_ids[] = $id;
		$map->languages['vi'][ $id ] = true;
	}
	$en = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'EN existing',
			'post_content' => '<p>EN</p>',
		),
		true
	);
	$en_ids[] = $en;
	$map->link( $ids[0], $en );

	trans_m4_assert( \Trans\Capabilities::can_manage_bulk( $user_id ), 'capability_manage' );
	trans_m4_assert( in_array( 'blocks', \Trans\Capabilities::bulk_post_types(), true ), 'default_types_include_blocks' );
	trans_m4_assert( \Trans\Capabilities::supports_post_type( 'post' ), 'enqueue_bulk_same_cpt' );

	// Exclude giữa khoảng: ids[1] và cả chunk đầu nếu exclude dày.
	$exclude_mid = array( $ids[1], $ids[2], $ids[3], $ids[4], $ids[5], $ids[6], $ids[7], $ids[8], $ids[9], $ids[10] );
	$batch       = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'post_types'     => array( 'post' ),
			'selection_mode' => 'ids',
			'include_ids'    => $ids,
			'exclude_ids'    => $exclude_mid,
		)
	);
	trans_m4_assert( is_array( $batch ), 'batch_created' );
	$batch_id = (int) $batch['id'];

	$r1 = \Trans\Batch::materialize_chunk( $batch_id, 5 );
	trans_m4_assert( '' === $r1['error'], 'chunk1_no_error' );
	trans_m4_assert( (int) $r1['scanned_to'] > 0, 'chunk1_scanned' );
	// Exclusion giữa chunk không được coi là hết kết quả.
	$mid = \Trans\Batch::get( $batch_id );
	trans_m4_assert( is_array( $mid ) && \Trans\Batch::STATUS_PREPARING === $mid['status'], 'not_exhausted_after_excluded_chunk' );

	\Trans\Batch::materialize_all( $batch_id );
	$snap = \Trans\Batch::get( $batch_id );
	trans_m4_assert( is_array( $snap ) && \Trans\Batch::STATUS_ESTIMATING === $snap['status'], 'snapshot_estimating' );
	// 25 - 10 excluded = 15
	trans_m4_assert( 15 === (int) $snap['total_items'], 'total_after_mid_exclusions' );

	// Concurrent materialize: batch đã estimating → chunk trả not_preparing.
	$r_conc = \Trans\Batch::materialize_chunk( $batch_id, 5 );
	trans_m4_assert( 'not_preparing' === $r_conc['error'], 'concurrent_or_done_materialize' );

	$est = \Trans\BatchEstimate::run( $batch_id );
	trans_m4_assert( $est['planned_translate'] >= 10, 'planned_translate' );
	trans_m4_assert( $est['planned_skip'] >= 1, 'planned_skip_existing_en' );
	$ready = \Trans\Batch::get( $batch_id );
	trans_m4_assert( is_array( $ready ) && \Trans\Batch::STATUS_READY === $ready['status'], 'estimate_ready' );

	$gate = \Trans\Batch::start_gate( $ready );
	trans_m4_assert( $gate['ok'], 'fake_start_gate_ok' );

	// Preparing / empty / dry-run không Start.
	$prep = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $ids[11] ),
			'post_types'     => array( 'post' ),
		)
	);
	$gate_prep = \Trans\Batch::start_gate( $prep );
	trans_m4_assert( ! $gate_prep['ok'] && 'snapshot_incomplete' === $gate_prep['code'], 'gate_blocks_preparing' );

	$dry = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_DRY_RUN,
			'selection_mode' => 'ids',
			'include_ids'    => array( $ids[12] ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $dry['id'] );
	\Trans\BatchEstimate::run( (int) $dry['id'] );
	$gate_dry = \Trans\Batch::start_gate( \Trans\Batch::get( (int) $dry['id'] ) );
	trans_m4_assert( ! $gate_dry['ok'] && 'dry_run_only' === $gate_dry['code'], 'gate_blocks_dry_run' );

	// Live: không khóa theo ngân sách/giá — Fake bật → live_mode_drift; thiếu Fake → live_start_lock.
	\Trans\Batch::update(
		$batch_id,
		array(
			'config_json'         => wp_json_encode(
				array(
					'fake_provider'        => false,
					'model'                => 'x',
					'base_host'            => 'api.example.com',
					'provider_fingerprint' => 'deadbeef',
				)
			),
			'budget_cap_micros'   => null,
			'price_snapshot_json' => null,
		)
	);
	$gate2 = \Trans\Batch::start_gate( \Trans\Batch::get( $batch_id ) );
	trans_m4_assert( ! $gate2['ok'], 'live_gate_not_ok' );
	trans_m4_assert(
		in_array( $gate2['code'], array( 'live_mode_drift', 'live_start_lock', 'provider_mode_drift', 'provider_off', 'provider_blocked' ), true ),
		'live_blocked_code=' . $gate2['code']
	);

	// Giả lập config fake đúng với runtime để kiểm price/budget trên snapshot.
	\Trans\Batch::update(
		$batch_id,
		array(
			'config_json' => wp_json_encode(
				array(
					'fake_provider' => true,
					'model'         => 'fake',
					'base_host'     => '',
				)
			),
		)
	);
	$gate_fake = \Trans\Batch::start_gate( \Trans\Batch::get( $batch_id ) );
	trans_m4_assert( $gate_fake['ok'], 'fake_gate_restored' );

	$batch2 = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $ids[13], $ids[14] ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $batch2['id'] );
	$est2 = \Trans\BatchEstimate::run( (int) $batch2['id'] );
	trans_m4_assert( null === $est2['cost_est_micros'], 'cost_unknown_not_zero' );

	// --- Fingerprint legacy / SEO ---
	$fp_src = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'M4 fp source',
			'post_content' => '<p>Nội dung fingerprint.</p>',
		),
		true
	);
	$fixture_ids[] = $fp_src;
	$map->languages['vi'][ $fp_src ] = true;
	update_post_meta( $fp_src, 'rank_math_title', 'SEO gốc' );
	$fp_en = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'EN: M4 fp source',
			'post_content' => '<p>EN: Nội dung fingerprint.</p>',
		),
		true
	);
	$en_ids[] = $fp_en;
	$map->link( $fp_src, $fp_en );
	$post_fp = get_post( $fp_src );
	$row_id  = \Trans\Jobs::ensure_target( 'post', $fp_src );
	\Trans\Jobs::remember_draft( $row_id, $fp_en );
	// Bài vừa dịch: applied = of_source → skip.
	\Trans\Jobs::remember_hashes( $row_id, \Trans\Fingerprint::of_source( $post_fp ), \Trans\Fingerprint::of_target( get_post( $fp_en ) ) );
	$class = \Trans\BatchEstimate::classify_item(
		array( 'source_id' => $fp_src, 'object_type' => 'post' ),
		\Trans\Batch::MODE_SMART
	);
	trans_m4_assert( \Trans\BatchItems::ACTION_SKIP === $class['action'] && 'unchanged' === $class['skip_code'], 'fp_current_skip' );

	// Chỉ đổi Rank Math → vẫn skip (fingerprint không gồm SEO).
	update_post_meta( $fp_src, 'rank_math_title', 'SEO đổi' );
	$post_fp = get_post( $fp_src );
	$class2  = \Trans\BatchEstimate::classify_item(
		array( 'source_id' => $fp_src, 'object_type' => 'post' ),
		\Trans\Batch::MODE_OUTDATED
	);
	trans_m4_assert( \Trans\BatchItems::ACTION_SKIP === $class2['action'] && 'unchanged' === $class2['skip_code'], 'fp_seo_change_skip' );

	// Legacy hash (nội dung + SEO) vẫn khớp → skip như current.
	\Trans\Jobs::remember_hashes( $row_id, \Trans\Fingerprint::of_post_with_seo( $post_fp ), '' );
	$class3 = \Trans\BatchEstimate::classify_item(
		array( 'source_id' => $fp_src, 'object_type' => 'post' ),
		\Trans\Batch::MODE_SMART
	);
	trans_m4_assert(
		\Trans\BatchItems::ACTION_SKIP === $class3['action'] && 'unchanged' === $class3['skip_code'],
		'fp_legacy_seo_skip'
	);

	// Legacy thiếu baseline hoàn toàn → skip rõ ràng, không backfill.
	\Trans\Jobs::remember_hashes( $row_id, '', '' );
	global $wpdb;
	$wpdb->update(
		\Trans\Schema::targets_table(),
		array( 'applied_source_hash' => null ),
		array( 'id' => $row_id ),
		array( '%s' ),
		array( '%d' )
	);
	$class4 = \Trans\BatchEstimate::classify_item(
		array( 'source_id' => $fp_src, 'object_type' => 'post' ),
		\Trans\Batch::MODE_OUTDATED
	);
	trans_m4_assert(
		\Trans\BatchItems::ACTION_SKIP === $class4['action'] && 'legacy_no_baseline' === $class4['skip_code'],
		'fp_legacy_missing_skip'
	);

	// --- FakeProvider E2E dispatch ---
	$dispatch_ids = array();
	for ( $i = 0; $i < 3; $i++ ) {
		$id = (int) wp_insert_post(
			array(
				'post_type'    => 'post',
				'post_status'  => 'publish',
				'post_title'   => 'M4 dispatch ' . $i,
				'post_content' => '<p>Dispatch nội dung ' . $i . '.</p>',
			),
			true
		);
		$dispatch_ids[] = $id;
		$fixture_ids[]  = $id;
		$map->languages['vi'][ $id ] = true;
	}
	$batch_d = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => $dispatch_ids,
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $batch_d['id'] );
	\Trans\BatchEstimate::run( (int) $batch_d['id'] );
	$bd = \Trans\Batch::get( (int) $batch_d['id'] );
	trans_m4_assert( (int) $bd['planned_translate'] >= 3, 'dispatch_planned' );

	$start1 = \Trans\BatchDispatch::start( (int) $batch_d['id'], $user_id );
	trans_m4_assert( $start1['ok'], 'dispatch_start_ok' );
	$start2 = \Trans\BatchDispatch::start( (int) $batch_d['id'], $user_id );
	trans_m4_assert( ! $start2['ok'] && 'duplicate_start' === $start2['code'], 'dispatch_duplicate_start' );

	$run = \Trans\BatchDispatch::run_until_idle( (int) $batch_d['id'], 40 );
	trans_m4_assert( $run['ok'], 'dispatch_run_ok code=' . $run['code'] );
	$bd2 = \Trans\Batch::get( (int) $batch_d['id'] );
	trans_m4_assert(
		in_array( (string) $bd2['status'], array( \Trans\Batch::STATUS_COMPLETED, \Trans\Batch::STATUS_COMPLETED_ERRORS ), true ),
		'dispatch_completed'
	);
	trans_m4_assert( (int) $bd2['done_ok'] >= 3, 'dispatch_done_ok' );

	foreach ( $dispatch_ids as $sid ) {
		$linked = $map->translation( $sid, 'en' );
		trans_m4_assert( null !== $linked && get_post( $linked ), 'dispatch_draft_' . $sid );
		if ( $linked ) {
			$en_ids[] = $linked;
			$en_post  = get_post( $linked );
			trans_m4_assert( $en_post instanceof WP_Post && 'draft' === $en_post->post_status, 'no_auto_publish_' . $sid );
		}
	}

	// Shared source: job lẻ đã tồn tại → batch gắn, không nhân đôi.
	$shared = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'M4 shared source',
			'post_content' => '<p>Shared.</p>',
		),
		true
	);
	$fixture_ids[] = $shared;
	$map->languages['vi'][ $shared ] = true;
	$solo = \Trans\Enqueue::attempt( $shared, $user_id );
	trans_m4_assert( 'queued' === $solo['code'] && $solo['job_id'] > 0, 'solo_job_queued' );
	$batch_s = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $shared ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $batch_s['id'] );
	\Trans\BatchEstimate::run( (int) $batch_s['id'] );
	\Trans\BatchDispatch::start( (int) $batch_s['id'], $user_id );
	\Trans\BatchDispatch::enqueue_chunk( (int) $batch_s['id'], 5 );
	$items = \Trans\BatchItems::page( (int) $batch_s['id'], 0, 5 );
	trans_m4_assert( ! empty( $items[0]['job_id'] ) && (int) $items[0]['job_id'] === (int) $solo['job_id'], 'link_existing_job' );

	// Batch thứ hai cùng nguồn: skip owned_by_other_batch, không chịu phí lần hai.
	$batch_s2 = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $shared ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $batch_s2['id'] );
	\Trans\BatchEstimate::run( (int) $batch_s2['id'] );
	\Trans\BatchDispatch::start( (int) $batch_s2['id'], $user_id );
	\Trans\BatchDispatch::enqueue_chunk( (int) $batch_s2['id'], 5 );
	$items2 = \Trans\BatchItems::page( (int) $batch_s2['id'], 0, 5 );
	trans_m4_assert(
		! empty( $items2[0] ) && \Trans\BatchItems::STATUS_SKIPPED === $items2[0]['status']
		&& 'owned_by_other_batch' === (string) ( $items2[0]['skip_code'] ?? '' ),
		'second_batch_skip_other_owner'
	);
	$job_owner = \Trans\Jobs::job( (int) $solo['job_id'] );
	trans_m4_assert( is_array( $job_owner ) && (int) $job_owner['batch_id'] === (int) $batch_s['id'], 'billing_batch_unchanged' );

	// Provider drift sau review.
	$batch_drift = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $ids[15] ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $batch_drift['id'] );
	\Trans\BatchEstimate::run( (int) $batch_drift['id'] );
	\Trans\Batch::update(
		(int) $batch_drift['id'],
		array(
			'config_json' => wp_json_encode(
				array(
					'fake_provider' => false,
					'model'         => 'other',
					'base_host'     => 'other.example',
				)
			),
		)
	);
	$gate_drift = \Trans\Batch::start_gate( \Trans\Batch::get( (int) $batch_drift['id'] ) );
	trans_m4_assert( ! $gate_drift['ok'], 'provider_drift_blocks_start' );

	// --- M4.3: HTTP mock không phụ thuộc giá/cap ---
	$settings_bak = get_option( \Trans\Settings::OPTION, null );
	$key_bak      = get_option( \Trans\Credentials::OPTION, null );
	update_option(
		\Trans\Settings::OPTION,
		array(
			'base_url'       => 'https://api.example.test/v1',
			'model'          => 'budget-model',
			'confirmed_host' => 'api.example.test',
		),
		false
	);
	\Trans\Credentials::save( 'trans-m43-budget-key' );
	add_filter(
		'trans_host_addresses',
		static function ( $addresses, $host ) {
			if ( 'api.example.test' === $host ) {
				return array( '1.1.1.1' );
			}

			return $addresses;
		},
		10,
		2
	);
	add_filter( 'trans_rate_limit_enabled', '__return_false' );
add_filter( 'trans_http_retry_sleep', static function () {
		return 0;
	} );
	add_filter( 'trans_ignore_provider_mode_drift', '__return_true' );

	$budget_src = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'M43 nobudget',
			'post_content' => '<p>Không ngân sách.</p>',
		),
		true
	);
	$fixture_ids[] = $budget_src;
	$map->languages['vi'][ $budget_src ] = true;

	$batch_b = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $budget_src ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::update(
		(int) $batch_b['id'],
		array(
			'status'              => \Trans\Batch::STATUS_RUNNING,
			'config_json'         => wp_json_encode(
				array(
					'fake_provider'        => false,
					'model'                => 'budget-model',
					'base_host'            => 'api.example.test',
					'provider_fingerprint' => '',
				)
			),
			'price_snapshot_json' => null,
			'budget_cap_micros'   => null,
		)
	);
	$bid = (int) $batch_b['id'];

	$GLOBALS['trans_m43_http_calls'] = 0;
	$GLOBALS['trans_m43_responder']  = null;
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) {
			if ( ! is_string( $url ) || ! str_contains( $url, 'api.example.test' ) ) {
				return $pre;
			}
			++$GLOBALS['trans_m43_http_calls'];
			$fn = $GLOBALS['trans_m43_responder'] ?? null;
			if ( is_callable( $fn ) ) {
				return $fn( $args, $url );
			}

			return array(
				'headers'  => array( 'content-type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'choices' => array( array( 'message' => array( 'content' => '{"segments":[]}' ) ) ),
						'usage'   => array( 'prompt_tokens' => 10, 'completion_tokens' => 5 ),
					)
				),
				'response' => array( 'code' => 200, 'message' => 'OK' ),
			);
		},
		10,
		3
	);

	\Trans\BatchDispatch::push_context( $bid, $user_id );

	// Không có giá/cap vẫn cho phép HTTP (chỉ tôn pause/cancel).
	$gate_ok = \Trans\BatchBudget::before_http(
		array(
			'model'    => 'budget-model',
			'messages' => array( array( 'role' => 'user', 'content' => 'hi' ) ),
		)
	);
	trans_m4_assert( ! empty( $gate_ok['ok'] ) && '' === (string) ( $gate_ok['attempt_id'] ?? '' ), 'http_gate_ok_without_budget' );

	$calls_before = (int) $GLOBALS['trans_m43_http_calls'];
	$probe        = \Trans\ChatClient::probe();
	trans_m4_assert( $probe['ok'], 'chatclient_probe_without_budget' );
	trans_m4_assert( (int) $GLOBALS['trans_m43_http_calls'] > $calls_before, 'probe_did_http' );

	$to_responder = static function () {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	};
	$GLOBALS['trans_m43_responder'] = $to_responder;
	$to = \Trans\ChatClient::probe();
	trans_m4_assert( ! $to['ok'] && 'timeout' === $to['code'], 'timeout_code' );

	// 429 rồi retry thành công — giữ retry kỹ thuật provider.
	$GLOBALS['trans_m43_429']       = 0;
	$GLOBALS['trans_m43_responder'] = static function () {
		++$GLOBALS['trans_m43_429'];
		if ( 1 === (int) $GLOBALS['trans_m43_429'] ) {
			return array(
				'headers'  => array(),
				'body'     => '{}',
				'response' => array( 'code' => 429, 'message' => 'Too Many' ),
			);
		}

		return array(
			'headers'  => array(),
			'body'     => wp_json_encode(
				array(
					'choices' => array( array( 'message' => array( 'content' => 'ok' ) ) ),
					'usage'   => array( 'prompt_tokens' => 3, 'completion_tokens' => 2 ),
				)
			),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
		);
	};
	$retry = \Trans\ChatClient::probe();
	trans_m4_assert( $retry['ok'] && $retry['prompt_tokens'] === 3, 'retry_after_429' );

	// live_start_lock (không phải ngân sách).
	$live_lock = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $budget_src ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $live_lock['id'] );
	\Trans\BatchEstimate::run( (int) $live_lock['id'] );
	\Trans\Batch::update(
		(int) $live_lock['id'],
		array(
			'config_json'         => wp_json_encode(
				array(
					'fake_provider' => false,
					'model'         => 'budget-model',
					'base_host'     => 'api.example.test',
				)
			),
			'price_snapshot_json' => null,
			'budget_cap_micros'   => null,
		)
	);
	$gl = \Trans\Batch::start_gate( \Trans\Batch::get( (int) $live_lock['id'] ) );
	trans_m4_assert( ! $gl['ok'], 'live_start_still_blocked' );
	trans_m4_assert(
		in_array( (string) $gl['code'], array( 'live_mode_drift', 'live_start_lock', 'provider_mode_drift' ), true ),
		'live_lock_not_budget=' . (string) $gl['code']
	);

	\Trans\BatchDispatch::pop_context();
	remove_all_filters( 'pre_http_request' );
	remove_all_filters( 'trans_host_addresses' );
	remove_all_filters( 'trans_rate_limit_enabled' );
	remove_all_filters( 'trans_http_retry_sleep' );
	remove_all_filters( 'trans_ignore_provider_mode_drift' );
	if ( null === $settings_bak ) {
		delete_option( \Trans\Settings::OPTION );
	} else {
		update_option( \Trans\Settings::OPTION, $settings_bak, false );
	}
	if ( null === $key_bak ) {
		delete_option( \Trans\Credentials::OPTION );
	} else {
		update_option( \Trans\Credentials::OPTION, $key_bak, false );
	}

	// Cancel: dừng job pending.
	$cancel_src = (int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'M43 cancel',
			'post_content' => '<p>Cancel.</p>',
		),
		true
	);
	$fixture_ids[] = $cancel_src;
	$map->languages['vi'][ $cancel_src ] = true;
	$batch_c = \Trans\Batch::create(
		$user_id,
		array(
			'mode'           => \Trans\Batch::MODE_MISSING,
			'selection_mode' => 'ids',
			'include_ids'    => array( $cancel_src ),
			'post_types'     => array( 'post' ),
		)
	);
	\Trans\Batch::materialize_all( (int) $batch_c['id'] );
	\Trans\BatchEstimate::run( (int) $batch_c['id'] );
	\Trans\BatchDispatch::start( (int) $batch_c['id'], $user_id );
	\Trans\BatchDispatch::enqueue_chunk( (int) $batch_c['id'], 5 );
	\Trans\BatchDispatch::request_cancel( (int) $batch_c['id'], $user_id );
	$bc = \Trans\Batch::get( (int) $batch_c['id'] );
	trans_m4_assert(
		is_array( $bc ) && in_array( (string) $bc['status'], array( \Trans\Batch::STATUS_CANCELLED, \Trans\Batch::STATUS_CANCELLING ), true ),
		'cancel_stops_batch'
	);

	// Baseline: chỉ assert post còn tồn tại lúc bắt đầu (936/937 có thể thiếu trên staging).
	foreach ( $baseline_meta as $keep => $before ) {
		if ( null === $before ) {
			echo "skip keep_" . $keep . " (missing at baseline)\n";
			continue;
		}
		trans_m4_assert( (bool) get_post( $keep ), 'keep_exists_' . $keep );
		$after = get_post( $keep );
		trans_m4_assert(
			$after instanceof WP_Post
			&& $before['title'] === (string) $after->post_title
			&& $before['status'] === (string) $after->post_status
			&& $before['content'] === (string) $after->post_content
			&& $before['name'] === (string) $after->post_name,
			'keep_unchanged_' . $keep
		);
	}

	echo "http_to_real_provider=0 (FakeProvider + HTTP mock only)\n";

	// Cleanup batches.
	foreach ( array( $batch_id, (int) $batch2['id'], (int) $dry['id'], (int) $prep['id'], (int) $batch_d['id'], (int) $batch_s['id'], (int) $batch_s2['id'], (int) $batch_drift['id'], $bid, (int) $live_lock['id'], (int) $batch_c['id'] ) as $cleanup_bid ) {
		if ( $cleanup_bid > 0 ) {
			\Trans\BatchItems::delete_for_batch( $cleanup_bid );
			$wpdb->delete( \Trans\Schema::batches_table(), array( 'id' => $cleanup_bid ), array( '%d' ) );
			$wpdb->delete( \Trans\Schema::http_attempts_table(), array( 'batch_id' => $cleanup_bid ), array( '%d' ) );
		}
	}
	foreach ( $dispatch_ids as $sid ) {
		\Trans\Jobs::delete_for_source( $sid );
	}
	\Trans\Jobs::delete_for_source( $shared );
	\Trans\Jobs::delete_for_source( $fp_src );
	foreach ( $ids as $id ) {
		\Trans\Jobs::delete_for_source( $id );
	}
} finally {
	foreach ( $fixture_ids as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $en_ids as $id ) {
		wp_delete_post( $id, true );
	}
	remove_all_filters( 'trans_language_map' );
	remove_all_filters( 'trans_schedule_queue' );
	( $GLOBALS['trans_m4_cleanup'] )();
	$GLOBALS['trans_m4_cleanup'] = static function (): void {};
}

echo 'failures=' . (int) $GLOBALS['trans_m4_failures'] . "\n";
if ( $GLOBALS['trans_m4_failures'] > 0 ) {
	exit( 1 );
}
echo "m4_ok\n";
