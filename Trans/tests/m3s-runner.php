<?php
/**
 * Regression M3.S (Fake): cảnh báo UX Block, drain đúng job, proposal lỗi vẫn báo trạng thái.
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

$langs = \Trans\Languages::resolve();

$track = array();
$track_post = static function ( int $id ) use ( &$track ): int {
	$track[] = $id;

	return $id;
};

// --- 1) Cảnh báo UX Block: ghi _trans_unsupported, PostAction/Warnings đọc được; sau khi block dịch thì hết ---
$bad_block_ref = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'M3S trang block lỗi',
			'post_content' => '[section][block id="999999001"][title text="Giữ layout"][/section]',
		),
		true
	)
);
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $bad_block_ref, 'vi' );
} else {
	$langs->languages['vi'][ $bad_block_ref ] = true;
}

$enq_bad = \Trans\Enqueue::attempt( $bad_block_ref, $user_id );
$assert( 'queued' === $enq_bad['code'], 'enqueue_page_bad_block' );
\Trans\Worker::run_job( (int) $enq_bad['job_id'] );
$page_bad_en = (int) $langs->translation( $bad_block_ref, 'en' );
$assert( $page_bad_en > 0, 'page_bad_en_created' );
if ( $page_bad_en > 0 ) {
	$track_post( $page_bad_en );
}
$parts_bad = \Trans\Warnings::read( $page_bad_en );
$assert( array() !== $parts_bad['block_missing'], 'block_missing_in_unsupported' );
$unsupported_meta = get_post_meta( $page_bad_en, \Trans\Warnings::META_UNSUPPORTED, true );
$assert( is_array( $unsupported_meta ) && array() !== $unsupported_meta, 'meta_unsupported_has_block' );
$assert( str_contains( (string) get_post_field( 'post_content', $page_bad_en ), 'id="999999001"' ), 'keeps_vi_block_ref_on_fail' );

$ok_block = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'    => 'blocks',
			'post_status'  => 'publish',
			'post_title'   => 'M3S CTA ok',
			'post_content' => '[button text="Đăng ký M3S"]',
		),
		true
	)
);
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $ok_block, 'vi' );
} else {
	$langs->languages['vi'][ $ok_block ] = true;
}
$page_ok = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'M3S trang block ok',
			'post_content' => '[section][block id="' . $ok_block . '"][title text="Banner OK"][/section]',
		),
		true
	)
);
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $page_ok, 'vi' );
} else {
	$langs->languages['vi'][ $page_ok ] = true;
}
$enq_ok = \Trans\Enqueue::attempt( $page_ok, $user_id );
\Trans\Worker::run_job( (int) $enq_ok['job_id'] );
$page_ok_en  = (int) $langs->translation( $page_ok, 'en' );
$block_ok_en = (int) $langs->translation( $ok_block, 'en' );
$assert( $page_ok_en > 0 && $block_ok_en > 0, 'page_and_block_en' );
if ( $page_ok_en > 0 ) {
	$track_post( $page_ok_en );
}
if ( $block_ok_en > 0 ) {
	$track_post( $block_ok_en );
}
$parts_ok = \Trans\Warnings::read( $page_ok_en );
$assert( array() === $parts_ok['block_missing'], 'no_block_missing_after_success' );
$assert( str_contains( (string) get_post_field( 'post_content', $page_ok_en ), '[block id="' . $block_ok_en . '"]' ), 'refs_en_block' );

// Glossary vs block: lưu lẫn rồi partition.
\Trans\Warnings::store(
	$page_ok_en,
	array(
		'Glossary: “xả kèo” chưa thấy “cash out” trong đoạn “test”.',
		'Chưa tạo được bản Anh cho UX Block #123. Giữ tham chiếu gốc.',
		'Shortcode [foo] chưa hỗ trợ.',
	)
);
$parted = \Trans\Warnings::read( $page_ok_en );
$assert( 1 === count( $parted['glossary'] ), 'partition_glossary' );
$assert( 1 === count( $parted['block_missing'] ), 'partition_block' );
$assert( 1 === count( $parted['unsupported'] ), 'partition_unsupported' );

// --- 2) Drain chỉ chạy job chọn: job khác vẫn pending ---
$other = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'M3S job khác đang chờ',
			'post_content' => '<p>Nội dung job khác.</p>',
		),
		true
	)
);
$focus = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'M3S job được bấm',
			'post_content' => '<p>Nội dung job focus.</p>',
		),
		true
	)
);
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $other, 'vi' );
	pll_set_post_language( $focus, 'vi' );
} else {
	$langs->languages['vi'][ $other ] = true;
	$langs->languages['vi'][ $focus ] = true;
}

$enq_other = \Trans\Enqueue::attempt( $other, $user_id );
$assert( 'queued' === $enq_other['code'] && $enq_other['job_id'] > 0, 'other_queued' );
$other_job_id = (int) $enq_other['job_id'];

$enq_focus = \Trans\Enqueue::attempt( $focus, $user_id );
$assert( 'queued' === $enq_focus['code'] && $enq_focus['job_id'] > 0, 'focus_queued' );
$focus_job_id = (int) $enq_focus['job_id'];

// Worker nền / CLI: chỉ run_job đúng job (không quét hàng đợi chung).
\Trans\Worker::run_job( $focus_job_id );
$other_job = \Trans\Jobs::job( $other_job_id );
$focus_job = \Trans\Jobs::job( $focus_job_id );
$assert( is_array( $other_job ) && \Trans\Jobs::PENDING === (string) $other_job['status'], 'other_still_pending' );
$assert( is_array( $focus_job ) && \Trans\Jobs::COMPLETED === (string) $focus_job['status'], 'focus_completed' );
$focus_en = (int) $langs->translation( $focus, 'en' );
$assert( $focus_en > 0, 'focus_en_created' );
if ( $focus_en > 0 ) {
	$track_post( $focus_en );
}
$assert( null === $langs->translation( $other, 'en' ), 'other_no_en_yet' );

// Dọn job other để không lẫn runner sau.
\Trans\Worker::run_job( $other_job_id );
$other_en = (int) $langs->translation( $other, 'en' );
if ( $other_en > 0 ) {
	$track_post( $other_en );
}

// Proposal thất bại khi đã có EN: UI/drain phải báo lỗi, không giả linked thành công.
wp_update_post(
	array(
		'ID'         => $focus,
		'post_title' => 'M3S job được bấm đổi để propose',
	)
);
$prop = \Trans\Enqueue::propose( $focus, $user_id );
$assert( 'queued' === $prop['code'], 'propose_queued' );
$prop_job = (int) $prop['job_id'];
global $wpdb;
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array( 'provider_fingerprint' => str_repeat( 'b', 64 ) ),
	array( 'id' => $prop_job ),
	array( '%s' ),
	array( '%d' )
);
// Tắt fake tạm? FakeProvider bỏ qua fingerprint check... Looking at Worker process_proposal - fingerprint check only when !FakeProvider::enabled().
// Với Fake luôn bật trong runner này, provider_changed không kích hoạt.
// Mô phỏng fail bằng interrupt/source_changed: đổi nguồn sau enqueue.
wp_update_post(
	array(
		'ID'         => $focus,
		'post_title' => 'M3S concurrent đổi sau propose',
	)
);
\Trans\Worker::run_job( $prop_job );
$prop_after = \Trans\Jobs::job( $prop_job );
$assert( is_array( $prop_after ), 'prop_job_exists' );
$assert( \Trans\Jobs::STALE === (string) ( $prop_after['status'] ?? '' ), 'prop_job_stale_on_source_change' );
$assert( 'source_changed' === (string) ( $prop_after['result_code'] ?? '' ), 'prop_result_source_changed' );
$assert( null === \Trans\Proposals::pending_for_target( $focus_en ), 'no_proposal_after_fail' );
$assert( $focus_en === (int) $langs->translation( $focus, 'en' ), 'en_kept_after_failed_propose' );

// --- 3) Mode gate helper cho acceptance (Fake bật → Live từ chối) ---
$assert( \Trans\FakeProvider::enabled(), 'fake_enabled_in_m3s' );

foreach ( array_unique( $track ) as $id ) {
	if ( $id > 0 && get_post( $id ) ) {
		wp_delete_post( $id, true );
	}
}

remove_all_filters( 'trans_schedule_queue' );

echo 'failures=' . $failures . PHP_EOL;
if ( $failures > 0 ) {
	echo "m3s_FAIL\n";
	exit( 1 );
}
echo "m3s_ok\n";
