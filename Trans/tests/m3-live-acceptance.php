<?php
/**
 * Nghiệm thu M3 trên staging với provider thật (Polylang thật).
 * Không đụng baseline 97/334/578/579/936/937.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();
$map     = \Trans\Languages::resolve();

foreach ( array( 97, 334, 578, 579, 936, 937 ) as $id ) {
	echo 'keep_' . $id . '=' . ( get_post( $id ) ? get_post_status( $id ) : 'missing' ) . PHP_EOL;
}

$block = \Trans\Credentials::sending_block();
if ( null !== $block ) {
	echo 'provider_blocked=' . $block['code'] . ' ' . $block['message'] . PHP_EOL;
	exit( 1 );
}
echo 'provider_mode=live policy=' . TRANS_POLICY_VERSION . PHP_EOL;

$shared_block = (int) wp_insert_post(
	array(
		'post_type'    => 'blocks',
		'post_status'  => 'publish',
		'post_title'   => 'M3 live shared CTA',
		'post_name'    => 'trans-m3-live-cta',
		'post_content' => '[ux_banner height="200px"][text_box][title text="Ưu đãi M3 live"][button text="Đăng ký"][/text_box][/ux_banner]',
	),
	true
);
pll_set_post_language( $shared_block, 'vi' );

$source_id = (int) wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'M3 live nguồn xả kèo lần 1',
		'post_name'    => 'trans-m3-live-source',
		'post_excerpt' => 'Tóm tắt xả kèo M3',
		'post_content' => '<h2>Hướng dẫn xả kèo</h2><p>Nội dung lần một tại 58WIN.</p><p>Xem thêm <a href="' . esc_url( get_permalink( 334 ) ) . '">bài 334</a>.</p>[block id="' . $shared_block . '"]',
	),
	true
);
pll_set_post_language( $source_id, 'vi' );
update_post_meta( $source_id, 'rank_math_title', 'M3 live xả kèo %title%' );
update_post_meta( $source_id, 'rank_math_description', 'Mô tả xả kèo lần 1' );
update_post_meta( $source_id, 'rank_math_focus_keyword', 'xả kèo' );

echo 'fixture_source=' . $source_id . ' block_vi=' . $shared_block . PHP_EOL;

$enq = \Trans\Enqueue::attempt( $source_id, $user_id );
echo 'enqueue1=' . $enq['code'] . ' job=' . $enq['job_id'] . PHP_EOL;
$w1 = \Trans\Worker::run( 6 );
echo 'worker1=' . wp_json_encode( $w1 ) . PHP_EOL;

$en_id = (int) $map->translation( $source_id, 'en' );
$block_en = (int) $map->translation( $shared_block, 'en' );
echo 'en_id=' . $en_id . ' block_en=' . $block_en . ' status=' . get_post_status( $en_id ) . PHP_EOL;
if ( $en_id <= 0 ) {
	echo "FAIL no_en\n";
	exit( 1 );
}

$en_slug   = (string) get_post_field( 'post_name', $en_id );
$en_status = (string) get_post_status( $en_id );
$usage1    = get_post_meta( $en_id, '_trans_usage', true );
echo 'usage1=' . wp_json_encode( $usage1 ) . PHP_EOL;
echo 'en_content_has_block=' . ( str_contains( (string) get_post( $en_id )->post_content, '[block id="' . $block_en . '"]' ) || ( $block_en <= 0 && str_contains( (string) get_post( $en_id )->post_content, '[block' ) ) ? 'yes' : 'no' ) . PHP_EOL;
echo 'pending_links=' . wp_json_encode( get_post_meta( $en_id, '_trans_pending_links', true ) ) . PHP_EOL;

// Chỉnh tay EN trước proposal.
wp_update_post(
	array(
		'ID'           => $en_id,
		'post_title'   => 'EN manual keep before proposal',
		'post_content' => (string) get_post( $en_id )->post_content . "\n<!-- manual-marker -->",
	)
);
$manual_snip = (string) get_post_field( 'post_title', $en_id );

// Đổi nguồn + SEO rồi propose.
wp_update_post(
	array(
		'ID'           => $source_id,
		'post_title'   => 'M3 live nguồn xả kèo lần 2',
		'post_content' => '<h2>Hướng dẫn xả kèo cập nhật</h2><p>Nội dung lần hai tại 58WIN đã đổi.</p><p>Xem thêm <a href="' . esc_url( get_permalink( 334 ) ) . '">bài 334</a>.</p>[block id="' . $shared_block . '"]',
	)
);
update_post_meta( $source_id, 'rank_math_description', 'Mô tả xả kèo lần 2' );

$prop = \Trans\Enqueue::propose( $source_id, $user_id );
echo 'propose=' . $prop['code'] . ' job=' . $prop['job_id'] . ' target=' . $prop['target_post_id'] . PHP_EOL;
$w2 = \Trans\Worker::run( 4 );
echo 'worker2=' . wp_json_encode( $w2 ) . PHP_EOL;

$proposal = \Trans\Proposals::pending_for_target( $en_id );
echo 'proposal_id=' . ( is_array( $proposal ) ? (int) $proposal['id'] : 0 ) . PHP_EOL;
echo 'manual_kept=' . ( $manual_snip === (string) get_post_field( 'post_title', $en_id ) ? 'yes' : 'no' ) . PHP_EOL;
echo 'slug_same=' . ( $en_slug === (string) get_post_field( 'post_name', $en_id ) ? 'yes' : 'no' ) . PHP_EOL;
echo 'status_same=' . ( $en_status === (string) get_post_status( $en_id ) ? 'yes' : 'no' ) . PHP_EOL;

if ( ! is_array( $proposal ) ) {
	echo "FAIL no_proposal\n";
	exit( 1 );
}

$usage2 = get_post_meta( $en_id, '_trans_usage', true );
echo 'usage2=' . wp_json_encode( $usage2 ) . PHP_EOL;
$diffs = \Trans\Proposals::field_diffs( get_post( $en_id ), $proposal['fields'] );
echo 'diff_fields=' . implode( ',', array_column( $diffs, 'field' ) ) . PHP_EOL;

// Đổi nguồn sau proposal → conflict.
wp_update_post(
	array(
		'ID'         => $source_id,
		'post_title' => 'M3 live nguồn lần 3 concurrent',
	)
);
$c1 = \Trans\Proposals::apply( (int) $proposal['id'], $user_id );
echo 'conflict_source=' . $c1['code'] . PHP_EOL;

// Khôi phục nguồn đúng fingerprint proposal? Proposal đã stale — tạo mới.
wp_update_post(
	array(
		'ID'           => $source_id,
		'post_title'   => 'M3 live nguồn xả kèo lần 2b',
		'post_content' => '<h2>Hướng dẫn xả kèo cập nhật</h2><p>Nội dung lần 2b tại 58WIN.</p>[block id="' . $shared_block . '"]',
	)
);
update_post_meta( $source_id, 'rank_math_description', 'Mô tả xả kèo lần 2b' );
wp_update_post(
	array(
		'ID'         => $en_id,
		'post_title' => $manual_snip,
	)
);

$prop2 = \Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 4 );
$proposal2 = \Trans\Proposals::pending_for_target( $en_id );
echo 'proposal2=' . ( is_array( $proposal2 ) ? (int) $proposal2['id'] : 0 ) . PHP_EOL;

// Đổi đích → conflict.
if ( is_array( $proposal2 ) ) {
	wp_update_post(
		array(
			'ID'         => $en_id,
			'post_title' => 'EN concurrent editor during review',
		)
	);
	$c2 = \Trans\Proposals::apply( (int) $proposal2['id'], $user_id );
	echo 'conflict_target=' . $c2['code'] . PHP_EOL;
}

// SEO-only trên đích rồi discard path: tạo proposal mới, discard.
wp_update_post(
	array(
		'ID'         => $en_id,
		'post_title' => 'EN after conflicts ready',
	)
);
update_post_meta( $en_id, 'rank_math_title', 'EN SEO manual only' );
$prop3 = \Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 4 );
$proposal3 = \Trans\Proposals::pending_for_target( $en_id );
if ( is_array( $proposal3 ) ) {
	$rej = \Trans\Proposals::reject( (int) $proposal3['id'], $user_id );
	echo 'discard=' . $rej['code'] . PHP_EOL;
	echo 'manual_seo_kept=' . ( 'EN SEO manual only' === (string) get_post_meta( $en_id, 'rank_math_title', true ) ? 'yes' : 'no' ) . PHP_EOL;
}

// Apply thành công + apply lần hai.
$prop4 = \Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 4 );
$proposal4 = \Trans\Proposals::pending_for_target( $en_id );
if ( is_array( $proposal4 ) ) {
	$a1 = \Trans\Proposals::apply( (int) $proposal4['id'], $user_id );
	$a2 = \Trans\Proposals::apply( (int) $proposal4['id'], $user_id );
	echo 'apply=' . $a1['code'] . ' apply_twice=' . $a2['code'] . PHP_EOL;
	echo 'id_stable=' . ( $en_id === (int) get_post( $en_id )->ID ? 'yes' : 'no' ) . PHP_EOL;
	echo 'slug_stable=' . ( $en_slug === (string) get_post_field( 'post_name', $en_id ) ? 'yes' : 'no' ) . PHP_EOL;
	echo 'status_stable=' . ( $en_status === (string) get_post_status( $en_id ) ? 'yes' : 'no' ) . PHP_EOL;
	echo 'title_after=' . (string) get_post_field( 'post_title', $en_id ) . PHP_EOL;
	echo 'usage_final=' . wp_json_encode( get_post_meta( $en_id, '_trans_usage', true ) ) . PHP_EOL;
}

// API failure mô phỏng: đổi fingerprint provider trên job (provider_changed).
wp_update_post(
	array(
		'ID'         => $source_id,
		'post_title' => 'M3 live nguồn sau apply để fail test',
	)
);
$prop_fail = \Trans\Enqueue::propose( $source_id, $user_id );
$open_fail = \Trans\Jobs::open_for_source( $source_id );
if ( is_array( $open_fail ) ) {
	global $wpdb;
	$wpdb->update(
		\Trans\Schema::jobs_table(),
		array( 'provider_fingerprint' => str_repeat( 'a', 64 ) ),
		array( 'id' => (int) $open_fail['id'] ),
		array( '%s' ),
		array( '%d' )
	);
	$wf = \Trans\Worker::run( 1 );
	echo 'provider_changed_job=' . wp_json_encode( $wf ) . PHP_EOL;
	echo 'en_untouched_title=' . (string) get_post_field( 'post_title', $en_id ) . PHP_EOL;
}

update_option(
	'trans_m3_live_ids',
	array(
		'source'   => $source_id,
		'en'       => $en_id,
		'block_vi' => $shared_block,
		'block_en' => $block_en,
	),
	false
);
echo "stored=trans_m3_live_ids\n";
echo "m3_live_done\n";
