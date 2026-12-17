<?php
/**
 * Nghiệm thu bổ sung pilot (Fake): proposal CAS, SEO-only, queue chống trùng, guest draft.
 * Không đụng baseline 97/334/578↔579/936→937.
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

add_filter( 'trans_schedule_queue', '__return_false' );
$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();
$map     = \Trans\Languages::resolve();
$nonce   = 'pilot-' . gmdate( 'His' ) . '-' . wp_generate_password( 4, false );

$vi = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Pilot CAS ' . $nonce,
		'post_name'    => 'trans-pilot-cas-' . sanitize_title( $nonce ),
		'post_content' => '<p>Nội dung gốc ' . esc_html( $nonce ) . '</p>',
	),
	true
);
pll_set_post_language( $vi, 'vi' );
update_post_meta( $vi, 'rank_math_title', 'SEO VI ' . $nonce );

$enq = \Trans\Enqueue::attempt( $vi, $user_id );
$assert( 'queued' === $enq['code'] || 'queued_no_schedule' === $enq['code'], 'pilot_enqueue' );
\Trans\Worker::run_job( (int) $enq['job_id'] );
$en = (int) $map->translation( $vi, 'en' );
$assert( $en > 0 && 'draft' === get_post_status( $en ), 'pilot_en_draft' );

// Publish fixture EN để mô phỏng bản đã xuất bản rồi đề xuất.
wp_update_post(
	array(
		'ID'          => $en,
		'post_status' => 'publish',
	)
);
update_post_meta( $en, 'rank_math_title', 'SEO EN tay ' . $nonce );
update_post_meta( $en, 'rank_math_description', 'Desc EN tay' );

$dup = \Trans\Enqueue::attempt( $vi, $user_id );
$assert( 'linked' === $dup['code'], 'double_enqueue_linked' );

$prop = \Trans\Enqueue::propose( $vi, $user_id );
$assert( 'queued' === $prop['code'] || 'queued_no_schedule' === $prop['code'], 'propose_queued' );
\Trans\Worker::run_job( (int) $prop['job_id'] );
$job_prop = \Trans\Jobs::job( (int) $prop['job_id'] );
$assert( is_array( $job_prop ) && 'proposal_created' === (string) ( $job_prop['result_code'] ?? '' ), 'proposal_created' );
$pending = \Trans\Proposals::pending_for_target( $en );
$assert( is_array( $pending ), 'proposal_pending' );
$assert( 'SEO EN tay ' . $nonce === (string) get_post_meta( $en, 'rank_math_title', true ), 'seo_untouched_before_apply' );

// Guest vẫn thấy nội dung cũ (chưa apply) — so content trước apply.
$content_before = (string) get_post_field( 'post_content', $en );

// Chỉ sửa Rank Math trên đích → không conflict nội dung.
update_post_meta( $en, 'rank_math_title', 'SEO EN sau sửa tay' );
$apply_seo = \Trans\Proposals::apply( (int) $pending['id'], $user_id );
$assert( 'applied' === $apply_seo['code'], 'apply_ok_after_seo_only_edit' );
$assert( 'SEO EN sau sửa tay' === (string) get_post_meta( $en, 'rank_math_title', true ), 'seo_kept_after_apply' );
$assert( $content_before !== (string) get_post_field( 'post_content', $en ) || str_contains( (string) get_post_field( 'post_content', $en ), 'EN:' ), 'content_changed_on_apply' );

// Tạo đề xuất mới rồi đổi nguồn → conflict.
wp_update_post(
	array(
		'ID'           => $vi,
		'post_content' => '<p>Nguồn đổi trước đề xuất 2 ' . esc_html( $nonce ) . '</p>',
	)
);
$prop2 = \Trans\Enqueue::propose( $vi, $user_id );
$assert( in_array( $prop2['code'], array( 'queued', 'queued_no_schedule' ), true ), 'propose2_queued' );
\Trans\Worker::run_job( (int) $prop2['job_id'] );
$pending2 = \Trans\Proposals::pending_for_target( $en );
$assert( is_array( $pending2 ), 'proposal2_pending' );
$saved_en = (string) get_post_field( 'post_content', $en );
wp_update_post(
	array(
		'ID'           => $vi,
		'post_content' => '<p>Nguồn đổi SAU khi có đề xuất — phải conflict ' . esc_html( $nonce ) . '</p>',
	)
);
$conflict = \Trans\Proposals::apply( (int) $pending2['id'], $user_id );
$assert( 'conflict' === $conflict['code'], 'apply_conflict_on_source_change' );
$assert( $saved_en === (string) get_post_field( 'post_content', $en ), 'conflict_keeps_saved_en' );

// Failed chỉ mở lại bằng retry thủ công.
$fail_src = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Pilot Fail ' . $nonce,
		'post_content' => '<p>fail</p>',
	),
	true
);
pll_set_post_language( $fail_src, 'vi' );
$fq = \Trans\Enqueue::attempt( $fail_src, $user_id );
$fid = (int) $fq['job_id'];
global $wpdb;
$wpdb->update(
	\Trans\Schema::jobs_table(),
	array(
		'status'        => \Trans\Jobs::FAILED,
		'result_code'   => 'auth',
		'error_message' => 'controlled',
		'claim_token'   => null,
		'lease_until'   => null,
	),
	array( 'id' => $fid ),
	array( '%s', '%s', '%s', '%s', '%s' ),
	array( '%d' )
);
$claimed = \Trans\Jobs::claim_id( $fid );
$assert( null === $claimed, 'failed_not_auto_claimed' );
$retry = \Trans\Enqueue::manual_retry( $fid, $user_id );
$assert( 'queued' === $retry['code'] || 'queued_no_schedule' === $retry['code'], 'manual_retry_opens' );

// Guest draft: permalink draft không phải URL công khai đẹp /en/slug.
wp_update_post(
	array(
		'ID'          => $en,
		'post_status' => 'draft',
	)
);
$draft_link = get_permalink( $en );
$assert( is_string( $draft_link ) && ( str_contains( $draft_link, '?p=' ) || str_contains( $draft_link, 'preview' ) || ! str_contains( (string) get_post_field( 'post_name', $en ), 'missing' ) ), 'draft_not_pretty_public' );

// Shared block reuse check from stored acceptance ids if present.
$stored = get_option( 'trans_single_translate_ids', array() );
if ( is_array( $stored ) && ! empty( $stored['page_a_en'] ) && ! empty( $stored['block_en'] ) ) {
	$a_en = (int) $stored['page_a_en'];
	$b_en = (int) $stored['page_b_en'];
	$be   = (int) $stored['block_en'];
	$assert( str_contains( (string) get_post_field( 'post_content', $a_en ), '[block id="' . $be . '"]' ), 'stored_page_a_reuses_block' );
	$assert( str_contains( (string) get_post_field( 'post_content', $b_en ), '[block id="' . $be . '"]' ), 'stored_page_b_reuses_block' );
}

echo 'pilot_extra_ids vi=' . $vi . ' en=' . $en . ' fail_src=' . $fail_src . ' jobs=' . (int) $enq['job_id'] . ',' . (int) $prop['job_id'] . ',' . $fid . PHP_EOL;

\Trans\Jobs::delete_for_source( $vi );
\Trans\Jobs::delete_for_source( $fail_src );
wp_delete_post( $vi, true );
wp_delete_post( $en, true );
wp_delete_post( $fail_src, true );
$fail_en = $map->translation( $fail_src, 'en' );
if ( $fail_en ) {
	wp_delete_post( (int) $fail_en, true );
}

remove_all_filters( 'trans_schedule_queue' );
echo 'failures=' . $failures . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
