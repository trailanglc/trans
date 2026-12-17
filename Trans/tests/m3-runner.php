<?php
/**
 * Kiểm thử M3: đề xuất cập nhật, giữ chỉnh tay, xung đột, áp dụng hai lần.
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

$GLOBALS['trans_m3_failures'] = 0;
$GLOBALS['trans_m3_posts']    = array();

/**
 * @param mixed $condition
 */
function trans_m3_assert( $condition, string $name ): void {
	if ( $condition ) {
		echo "ok {$name}\n";
		return;
	}
	++$GLOBALS['trans_m3_failures'];
	echo "FAIL {$name}\n";
}

final class Trans_M3_Memory_Map implements \Trans\LanguageMap {

	/** @var array<string, array<int, bool>> */
	public array $languages = array(
		'vi' => array(),
		'en' => array(),
	);

	/** @var array<int, int> */
	public array $links = array();

	public function readiness(): array {
		return array(
			'ok'      => true,
			'reasons' => array(),
		);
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
		if ( \Trans\SiteStatus::TARGET_SLUG === $language && isset( $this->links[ $post_id ] ) ) {
			return $this->links[ $post_id ];
		}

		return null;
	}

	public function link( int $source_id, int $target_id ): bool {
		$this->languages[ \Trans\SiteStatus::SOURCE_SLUG ][ $source_id ] = true;
		$this->languages[ \Trans\SiteStatus::TARGET_SLUG ][ $target_id ] = true;
		$this->links[ $source_id ]                                       = $target_id;

		return true;
	}
}

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();

remove_all_filters( 'trans_language_map' );
remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_false' );

\Trans\Schema::migrate();
trans_m3_assert( (int) get_option( \Trans\Schema::OPTION ) >= 4, 'schema_v4' );

$map = new Trans_M3_Memory_Map();
add_filter(
	'trans_language_map',
	static function () use ( $map ) {
		return $map;
	}
);

$source_id = (int) wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'M3 nguồn gốc',
		'post_excerpt' => 'Tóm tắt gốc',
		'post_content' => '<p>Đoạn nguồn M3 lần một.</p>',
	),
	true
);
$GLOBALS['trans_m3_posts'][]         = $source_id;
$map->languages['vi'][ $source_id ] = true;
update_post_meta( $source_id, 'rank_math_title', 'SEO gốc %title%' );
update_post_meta( $source_id, 'rank_math_description', 'Mô tả gốc' );

$r = \Trans\Enqueue::attempt( $source_id, $user_id );
trans_m3_assert( 'queued' === $r['code'], 'enqueue_first' );
$worked = \Trans\Worker::run( 2 );
trans_m3_assert( isset( $worked[0]['code'] ) && 'draft_created' === $worked[0]['code'], 'first_draft' );
$en_id = (int) $map->translation( $source_id, 'en' );
trans_m3_assert( $en_id > 0, 'en_created' );
$GLOBALS['trans_m3_posts'][] = $en_id;
$en_slug = (string) get_post_field( 'post_name', $en_id );

wp_update_post(
	array(
		'ID'           => $en_id,
		'post_title'   => 'EN manual edit keep me',
		'post_content' => '<p>Manual EN body kept until apply.</p>',
	)
);
update_post_meta( $en_id, 'rank_math_title', 'Manual SEO title' );
$manual_title = (string) get_post_field( 'post_title', $en_id );

wp_update_post(
	array(
		'ID'           => $source_id,
		'post_title'   => 'M3 nguồn đổi',
		'post_content' => '<p>Đoạn nguồn M3 lần hai đã đổi.</p>',
	)
);
update_post_meta( $source_id, 'rank_math_title', 'SEO đổi %title%' );
update_post_meta( $source_id, 'rank_math_description', 'Mô tả đổi' );

$propose = \Trans\Enqueue::propose( $source_id, $user_id );
trans_m3_assert( 'queued' === $propose['code'], 'propose_queued' );
trans_m3_assert( $en_id === (int) $propose['target_post_id'], 'propose_same_en_id' );
$worked2 = \Trans\Worker::run( 2 );
trans_m3_assert( isset( $worked2[0]['code'] ) && 'proposal_created' === $worked2[0]['code'], 'proposal_created' );

$proposal = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal ), 'proposal_pending_row' );
trans_m3_assert( 'EN manual edit keep me' === (string) get_post_field( 'post_title', $en_id ), 'manual_kept_while_pending' );
trans_m3_assert( $en_slug === (string) get_post_field( 'post_name', $en_id ), 'slug_unchanged' );

$diffs  = \Trans\Proposals::field_diffs( get_post( $en_id ), $proposal['fields'] );
$fields = array_column( $diffs, 'field' );
trans_m3_assert( in_array( 'title', $fields, true ), 'diff_title' );
trans_m3_assert( in_array( 'content', $fields, true ), 'diff_content' );
trans_m3_assert(
	! in_array( 'rank_math_title', $fields, true ) && ! in_array( 'rank_math_description', $fields, true ),
	'diff_no_rank_math'
);
trans_m3_assert( empty( $proposal['fields']['seo'] ), 'proposal_payload_no_seo' );

wp_update_post(
	array(
		'ID'         => $en_id,
		'post_title' => 'EN concurrent editor save',
	)
);
$conflict = \Trans\Proposals::apply( (int) $proposal['id'], $user_id );
trans_m3_assert( 'conflict' === $conflict['code'], 'apply_conflict_after_target_change' );
$stale = \Trans\Proposals::get( (int) $proposal['id'] );
trans_m3_assert( is_array( $stale ) && \Trans\Proposals::STALE === $stale['status'], 'proposal_marked_stale' );

wp_update_post(
	array(
		'ID'           => $en_id,
		'post_title'   => $manual_title,
		'post_content' => '<p>Manual EN body kept until apply.</p>',
	)
);
update_post_meta( $en_id, 'rank_math_title', 'Manual SEO title' );

$propose2 = \Trans\Enqueue::propose( $source_id, $user_id );
trans_m3_assert( 'queued' === $propose2['code'], 'propose_again' );
$worked3 = \Trans\Worker::run( 2 );
trans_m3_assert( isset( $worked3[0]['code'] ) && 'proposal_created' === $worked3[0]['code'], 'proposal_created_again' );
$proposal2 = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal2 ), 'proposal2_pending' );

$reject = \Trans\Proposals::reject( (int) $proposal2['id'], $user_id );
trans_m3_assert( 'rejected' === $reject['code'], 'reject_ok' );
trans_m3_assert( $manual_title === (string) get_post_field( 'post_title', $en_id ), 'manual_kept_after_reject' );

$propose3 = \Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 2 );
$proposal3 = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal3 ), 'proposal3_pending' );
$apply = \Trans\Proposals::apply( (int) $proposal3['id'], $user_id );
trans_m3_assert( 'applied' === $apply['code'], 'apply_ok' );
trans_m3_assert( $en_id === (int) get_post( $en_id )->ID, 'same_en_id_after_apply' );
trans_m3_assert( $en_slug === (string) get_post_field( 'post_name', $en_id ), 'slug_stable_after_apply' );
$applied_title = (string) get_post_field( 'post_title', $en_id );
trans_m3_assert( $applied_title !== $manual_title && str_contains( $applied_title, 'M3' ), 'title_updated_from_proposal' );

$twice = \Trans\Proposals::apply( (int) $proposal3['id'], $user_id );
trans_m3_assert( 'not_pending' === $twice['code'], 'apply_twice_blocked' );

$again = \Trans\Enqueue::propose( $source_id, $user_id );
trans_m3_assert( $en_id === (int) $again['target_post_id'], 'repropose_same_target' );
\Trans\Worker::run( 2 );
$pending_after = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $pending_after ), 'repropose_creates_pending' );
\Trans\Proposals::reject( (int) $pending_after['id'], $user_id );

wp_update_post(
	array(
		'ID'         => $source_id,
		'post_title' => 'M3 nguồn đổi lần ba',
	)
);
\Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 2 );
$proposal4 = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal4 ), 'proposal4' );
wp_update_post(
	array(
		'ID'         => $source_id,
		'post_title' => 'M3 nguồn đổi lần bốn concurrent',
	)
);
$src_conflict = \Trans\Proposals::apply( (int) $proposal4['id'], $user_id );
trans_m3_assert( 'conflict' === $src_conflict['code'], 'apply_conflict_after_source_change' );

// SEO-only nguồn đổi → không conflict (fingerprint không gồm Rank Math).
wp_update_post(
	array(
		'ID'         => $source_id,
		'post_title' => 'M3 nguồn đổi lần ba',
	)
);
\Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 2 );
$proposal_seo = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal_seo ), 'proposal_before_seo_only' );
update_post_meta( $source_id, 'rank_math_description', 'Mô tả SEO đổi riêng' );
update_post_meta( $en_id, 'rank_math_title', 'EN SEO tay trước apply' );
$seo_ok = \Trans\Proposals::apply( (int) $proposal_seo['id'], $user_id );
trans_m3_assert( 'applied' === $seo_ok['code'], 'apply_ok_after_source_seo_only' );
trans_m3_assert( 'EN SEO tay trước apply' === (string) get_post_meta( $en_id, 'rank_math_title', true ), 'manual_seo_kept_on_apply' );

// Giữ post_status draft + slug khi apply.
wp_update_post(
	array(
		'ID'          => $en_id,
		'post_status' => 'draft',
		'post_title'  => 'EN before status preserve',
	)
);
$en_slug_keep = (string) get_post_field( 'post_name', $en_id );
update_post_meta( $source_id, 'rank_math_description', 'Mô tả SEO ổn định' );
wp_update_post(
	array(
		'ID'           => $source_id,
		'post_title'   => 'M3 nguồn cho preserve',
		'post_content' => '<p>Nội dung preserve status.</p>',
	)
);
\Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 2 );
$proposal_preserve = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal_preserve ), 'proposal_preserve' );
$apply_preserve = \Trans\Proposals::apply( (int) $proposal_preserve['id'], $user_id );
trans_m3_assert( 'applied' === $apply_preserve['code'], 'apply_preserve_ok' );
trans_m3_assert( 'draft' === get_post_status( $en_id ), 'status_unchanged_after_apply' );
trans_m3_assert( $en_slug_keep === (string) get_post_field( 'post_name', $en_id ), 'slug_unchanged_explicit' );

// Apply đồng thời: lần hai phải not_pending nhờ CAS.
wp_update_post(
	array(
		'ID'           => $source_id,
		'post_title'   => 'M3 nguồn CAS',
		'post_content' => '<p>Nội dung CAS apply.</p>',
	)
);
\Trans\Enqueue::propose( $source_id, $user_id );
\Trans\Worker::run( 2 );
$proposal_cas = \Trans\Proposals::pending_for_target( $en_id );
trans_m3_assert( is_array( $proposal_cas ), 'proposal_cas' );
$cas_id = (int) $proposal_cas['id'];
$first  = \Trans\Proposals::apply( $cas_id, $user_id );
$second = \Trans\Proposals::apply( $cas_id, $user_id );
trans_m3_assert( 'applied' === $first['code'], 'cas_first_applied' );
trans_m3_assert( 'not_pending' === $second['code'], 'cas_second_blocked' );

// Worker target_changed: đích đổi giữa baseline và lúc ghi proposal.
wp_update_post(
	array(
		'ID'         => $source_id,
		'post_title' => 'M3 nguồn target_changed',
	)
);
\Trans\Enqueue::propose( $source_id, $user_id );
$open_job = \Trans\Jobs::open_for_source( $source_id );
trans_m3_assert( is_array( $open_job ), 'job_open_for_target_changed' );
add_filter(
	'trans_test_checkpoint',
	static function ( $action, $name ) use ( $en_id ) {
		if ( 'after_proposal_baseline' === $name ) {
			wp_update_post(
				array(
					'ID'         => $en_id,
					'post_title' => 'EN edited during proposal job',
				)
			);
		}
		return $action;
	},
	10,
	2
);
$worked_tc = \Trans\Worker::run( 1 );
remove_all_filters( 'trans_test_checkpoint' );
trans_m3_assert( isset( $worked_tc[0]['code'] ) && 'target_changed' === $worked_tc[0]['code'], 'worker_stale_on_target_change' );
trans_m3_assert( null === \Trans\Proposals::pending_for_target( $en_id ), 'no_pending_after_target_changed' );
trans_m3_assert( 'EN edited during proposal job' === (string) get_post_field( 'post_title', $en_id ), 'manual_kept_when_job_stale' );

\Trans\Jobs::delete_for_source( $source_id );
wp_delete_post( $source_id, true );
if ( $en_id > 0 ) {
	wp_delete_post( $en_id, true );
}
remove_all_filters( 'trans_language_map' );
remove_all_filters( 'trans_schedule_queue' );

echo 'failures=' . (int) $GLOBALS['trans_m3_failures'] . "\n";
if ( $GLOBALS['trans_m3_failures'] > 0 ) {
	exit( 1 );
}
echo "m3_ok\n";
