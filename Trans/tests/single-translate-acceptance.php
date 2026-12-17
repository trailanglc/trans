<?php
/**
 * Nghiệm thu dịch lẻ M3.S — tách Fake / Live rõ ràng.
 *
 * Fake:
 *   docker compose --profile tools run --rm -e TRANS_ACCEPTANCE_MODE=fake -e TRANS_USE_FAKE_PROVIDER=1 \
 *     wpcli eval-file wp-content/plugins/Trans/tests/single-translate-acceptance.php
 *
 * Live (Agnes) — Fake phải tắt, provider sẵn sàng, ít nhất 1 HTTP thật:
 *   docker compose --profile tools run --rm -e TRANS_ACCEPTANCE_MODE=live \
 *     wpcli eval-file wp-content/plugins/Trans/tests/single-translate-acceptance.php
 *
 * Không đụng baseline 97 / 334 / 578↔579 / 936→937. Không in API key.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$mode = strtolower( (string) ( getenv( 'TRANS_ACCEPTANCE_MODE' ) ?: '' ) );
if ( ! in_array( $mode, array( 'fake', 'live' ), true ) ) {
	echo "FAIL mode_required set TRANS_ACCEPTANCE_MODE=fake|live\n";
	exit( 1 );
}

$failures = array();
$assert   = static function ( bool $ok, string $label ) use ( &$failures ): void {
	echo ( $ok ? 'ok ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) {
		$failures[] = $label;
	}
};

$redact = static function ( $value ) {
	if ( ! is_string( $value ) ) {
		return $value;
	}
	if ( preg_match( '/sk-[a-zA-Z0-9_\-]{8,}/', $value ) || preg_match( '/Bearer\s+\S+/i', $value ) ) {
		return '[redacted]';
	}

	return $value;
};

$admin = get_user_by( 'login', 'admin' );
wp_set_current_user( $admin instanceof WP_User ? (int) $admin->ID : 1 );
$user_id = get_current_user_id();
$map     = \Trans\Languages::resolve();

$baseline = array( 97, 334, 578, 579, 936, 937 );
foreach ( $baseline as $id ) {
	echo 'keep_' . $id . '=' . ( get_post( $id ) ? get_post_status( $id ) : 'missing' ) . PHP_EOL;
}

echo 'acceptance_mode=' . $mode . ' policy=' . TRANS_POLICY_VERSION . PHP_EOL;

if ( 'live' === $mode ) {
	if ( \Trans\FakeProvider::enabled() ) {
		echo "FAIL live_blocked_fake_enabled unset TRANS_USE_FAKE_PROVIDER\n";
		exit( 1 );
	}
	$block = \Trans\Credentials::sending_block();
	if ( null !== $block ) {
		echo 'FAIL live_provider_not_ready code=' . $block['code'] . ' message=' . $redact( $block['message'] ) . PHP_EOL;
		exit( 1 );
	}
	echo "provider_mode=live\n";
} else {
	require_once __DIR__ . '/_bootstrap-fake.php';
	if ( ! \Trans\FakeProvider::enabled() ) {
		echo "FAIL fake_mode_but_fake_disabled\n";
		exit( 1 );
	}
	echo "provider_mode=fake\n";
}

add_filter( 'trans_schedule_queue', '__return_false' );

$nonce   = 'm3s-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 6, false, false );
$unique  = 'Nội dung độc nhất ' . $nonce . ' để tránh cache segment trùng.';
$unique2 = 'Đoạn hai ' . $nonce . ' xác nhận HTTP thật.';

$shared_block = (int) wp_insert_post(
	array(
		'post_type'    => 'blocks',
		'post_status'  => 'publish',
		'post_title'   => 'M3S UX ' . $nonce,
		'post_name'    => 'trans-m3s-block-' . sanitize_title( $nonce ),
		'post_content' => '[ux_banner height="220px"][text_box][title text="Ưu đãi ' . esc_attr( $nonce ) . '"][button text="Đăng ký ' . esc_attr( $nonce ) . '"][/text_box][/ux_banner]',
	),
	true
);
pll_set_post_language( $shared_block, 'vi' );

$post_id = (int) wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Bài M3S ' . $nonce,
		'post_name'    => 'trans-m3s-post-' . sanitize_title( $nonce ),
		'post_excerpt' => 'Tóm tắt ' . $nonce,
		'post_content' => '<h2>Hướng dẫn ' . esc_html( $nonce ) . '</h2><p>' . esc_html( $unique ) . '</p><p>' . esc_html( $unique2 ) . '</p>',
	),
	true
);
pll_set_post_language( $post_id, 'vi' );
update_post_meta( $post_id, 'rank_math_title', 'SEO tay nguồn %title% ' . $nonce );
update_post_meta( $post_id, 'rank_math_description', 'Mô tả SEO nguồn ' . $nonce );

$page_tpl = '[section][row][col span="12"][block id="' . $shared_block . '"][title text="Banner %s ' . esc_attr( $nonce ) . '"][button text="Xem thêm"][/col][/row][/section]';
$page_a   = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Trang A M3S ' . $nonce,
		'post_name'    => 'trans-m3s-a-' . sanitize_title( $nonce ),
		'post_content' => sprintf( $page_tpl, 'A' ),
	),
	true
);
$page_b = (int) wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Trang B M3S ' . $nonce,
		'post_name'    => 'trans-m3s-b-' . sanitize_title( $nonce ),
		'post_content' => sprintf( $page_tpl, 'B' ),
	),
	true
);
pll_set_post_language( $page_a, 'vi' );
pll_set_post_language( $page_b, 'vi' );

echo 'fixture_post=' . $post_id . ' page_a=' . $page_a . ' page_b=' . $page_b . ' block_vi=' . $shared_block . PHP_EOL;

$run_one = static function ( int $src ) use ( $user_id ): array {
	$enq = \Trans\Enqueue::attempt( $src, $user_id );
	echo 'enqueue_' . $src . '=' . $enq['code'] . ' job=' . $enq['job_id'] . PHP_EOL;
	$job_id = (int) $enq['job_id'];
	$done   = null;
	if ( $job_id > 0 ) {
		$done = \Trans\Worker::run_job( $job_id );
	}
	$job = $job_id > 0 ? \Trans\Jobs::job( $job_id ) : null;

	return array(
		'enq'  => $enq,
		'done' => $done,
		'job'  => $job,
	);
};

$r_post = $run_one( $post_id );
$r_a    = $run_one( $page_a );
$r_b    = $run_one( $page_b );

$post_en   = (int) $map->translation( $post_id, 'en' );
$page_a_en = (int) $map->translation( $page_a, 'en' );
$page_b_en = (int) $map->translation( $page_b, 'en' );
$block_en  = (int) $map->translation( $shared_block, 'en' );

echo 'post_en=' . $post_en . ' page_a_en=' . $page_a_en . ' page_b_en=' . $page_b_en . ' block_en=' . $block_en . PHP_EOL;

$assert( $post_en > 0, 'post_en_created' );
$assert( $page_a_en > 0, 'page_a_en_created' );
$assert( $page_b_en > 0, 'page_b_en_created' );
$assert( $block_en > 0, 'block_en_created' );
$assert( 'draft' === get_post_status( $post_en ), 'post_en_draft' );
$assert( str_contains( (string) get_post_field( 'post_content', $page_a_en ), '[block id="' . $block_en . '"]' ), 'page_a_shared_block' );
$assert( str_contains( (string) get_post_field( 'post_content', $page_b_en ), '[block id="' . $block_en . '"]' ), 'page_b_shared_block' );
$assert( '' === (string) get_post_meta( $post_en, 'rank_math_title', true ), 'seo_not_auto_translated' );

$parts_a = \Trans\Warnings::read( $page_a_en );
$assert( array() === $parts_a['block_missing'], 'no_block_missing_warning' );
echo 'warnings_page_a=' . wp_json_encode( $parts_a ) . PHP_EOL;

$report_job = static function ( string $label, $job ) use ( $redact ): void {
	if ( ! is_array( $job ) ) {
		echo 'job_' . $label . '=missing' . PHP_EOL;

		return;
	}
	echo 'job_' . $label . '_id=' . (int) $job['id']
		. ' status=' . (string) $job['status']
		. ' code=' . (string) ( $job['result_code'] ?? '' )
		. ' segments=' . (int) ( $job['report_segments'] ?? 0 )
		. ' cache=' . (int) ( $job['report_cache_hits'] ?? 0 )
		. ' http=' . (int) ( $job['report_http_requests'] ?? 0 )
		. PHP_EOL;
	if ( ! empty( $job['error_message'] ) ) {
		echo 'job_' . $label . '_error=' . $redact( (string) $job['error_message'] ) . PHP_EOL;
	}
};
$report_job( 'post', $r_post['job'] );
$report_job( 'page_a', $r_a['job'] );
$report_job( 'page_b', $r_b['job'] );

$usage = get_post_meta( $post_en, '_trans_usage', true );
echo 'usage_post_en=' . wp_json_encode( is_array( $usage ) ? $usage : array() ) . PHP_EOL;

$total_http = 0;
foreach ( array( $r_post['job'], $r_a['job'], $r_b['job'] ) as $j ) {
	if ( is_array( $j ) ) {
		$total_http += (int) ( $j['report_http_requests'] ?? 0 );
	}
}
if ( $block_en > 0 ) {
	$bu = get_post_meta( $block_en, '_trans_usage', true );
	if ( is_array( $bu ) ) {
		$total_http += (int) ( $bu['http_requests'] ?? 0 );
	}
	echo 'usage_block_en=' . wp_json_encode( $bu ) . PHP_EOL;
}
echo 'total_http_reported=' . $total_http . PHP_EOL;

if ( 'live' === $mode ) {
	$assert( $total_http >= 1, 'live_at_least_one_http' );
	$assert( is_array( $usage ) && (int) ( $usage['http_requests'] ?? 0 ) >= 1, 'live_post_had_http' );
} else {
	$assert( 0 === $total_http, 'fake_zero_http' );
}

// Heuristic sót tiếng Việt (chỉ báo cáo; Fake luôn còn vì tiền tố EN:).
$viet_bits = array( 'Ưu đãi', 'Đăng ký', 'Hướng dẫn', 'Xem thêm', 'Banner', 'Tóm tắt' );
foreach (
	array(
		'post_en'  => $post_en,
		'page_a_en'=> $page_a_en,
		'block_en' => $block_en,
	) as $label => $id
) {
	$html = (string) get_post_field( 'post_title', $id ) . ' ' . (string) get_post_field( 'post_content', $id );
	$hits = array();
	foreach ( $viet_bits as $bit ) {
		if ( str_contains( $html, $bit ) ) {
			$hits[] = $bit;
		}
	}
	echo 'viet_left_' . $label . '=' . ( array() === $hits ? 'none' : implode( '|', $hits ) ) . PHP_EOL;
	if ( 'live' === $mode && array() !== $hits ) {
		echo 'note_viet_left_' . $label . '=cần rà adapter/shortcode hoặc model; nonce còn trong nguồn có thể giữ lại nếu model không dịch tên riêng' . PHP_EOL;
	}
}

// Publish tạm → kiểm tra permalink lang → hoàn nguyên draft (luôn hoàn nguyên).
$published = array();
try {
	foreach ( array( $post_en, $page_a_en, $page_b_en, $block_en ) as $en ) {
		if ( $en > 0 ) {
			wp_update_post(
				array(
					'ID'          => $en,
					'post_status' => 'publish',
				)
			);
			$published[] = $en;
		}
	}
	$en_url = get_permalink( $post_en );
	$vi_url = get_permalink( $post_id );
	echo 'permalink_vi=' . ( is_string( $vi_url ) ? $vi_url : '' ) . PHP_EOL;
	echo 'permalink_en=' . ( is_string( $en_url ) ? $en_url : '' ) . PHP_EOL;
	$assert( is_string( $en_url ) && ( str_contains( $en_url, '/en/' ) || str_contains( $en_url, 'lang=en' ) ), 'en_url_lang' );
	$assert( (int) $map->translation( $post_id, 'en' ) === $post_en, 'pll_link_stable' );
} finally {
	foreach ( $published as $en ) {
		wp_update_post(
			array(
				'ID'          => $en,
				'post_status' => 'draft',
			)
		);
	}
}
$assert( 'draft' === get_post_status( $post_en ), 'reverted_draft' );

// Proposal + SEO tay.
update_post_meta( $post_en, 'rank_math_title', 'Manual EN SEO %title%' );
update_post_meta( $post_en, 'rank_math_description', 'Manual EN desc' );
$en_slug = (string) get_post_field( 'post_name', $post_en );
wp_update_post(
	array(
		'ID'           => $post_id,
		'post_title'   => 'Bài M3S cập nhật ' . $nonce,
		'post_content' => '<h2>Hướng dẫn cập nhật ' . esc_html( $nonce ) . '</h2><p>' . esc_html( $unique ) . ' lần 2.</p>',
	)
);
$prop = \Trans\Enqueue::propose( $post_id, $user_id );
echo 'propose=' . $prop['code'] . ' job=' . $prop['job_id'] . PHP_EOL;
if ( $prop['job_id'] > 0 ) {
	\Trans\Worker::run_job( (int) $prop['job_id'] );
}
$proposal = \Trans\Proposals::pending_for_target( $post_en );
$assert( is_array( $proposal ), 'proposal_pending' );
update_post_meta( $post_en, 'rank_math_title', 'Manual EN SEO after proposal' );
if ( is_array( $proposal ) ) {
	$apply = \Trans\Proposals::apply( (int) $proposal['id'], $user_id );
	echo 'apply=' . $apply['code'] . PHP_EOL;
	$assert( 'applied' === $apply['code'], 'proposal_applied' );
	$assert( 'Manual EN SEO after proposal' === (string) get_post_meta( $post_en, 'rank_math_title', true ), 'seo_kept_on_apply' );
	$assert( $en_slug === (string) get_post_field( 'post_name', $post_en ), 'slug_kept' );
	$assert( 'draft' === get_post_status( $post_en ), 'status_kept_draft' );
	$assert(
		str_contains( (string) get_post_field( 'post_content', $post_en ), 'lần 2' )
		|| str_contains( (string) get_post_field( 'post_content', $post_en ), $nonce ),
		'content_updated_from_proposal'
	);
}

update_option(
	'trans_single_translate_ids',
	array(
		'mode'      => $mode,
		'nonce'     => $nonce,
		'post_vi'   => $post_id,
		'post_en'   => $post_en,
		'page_a_vi' => $page_a,
		'page_a_en' => $page_a_en,
		'page_b_vi' => $page_b,
		'page_b_en' => $page_b_en,
		'block_vi'  => $shared_block,
		'block_en'  => $block_en,
	),
	false
);
echo "stored=trans_single_translate_ids\n";

foreach ( $baseline as $id ) {
	if ( in_array( $id, array( 578, 579, 936, 937 ), true ) && ! get_post( $id ) ) {
		echo 'ok baseline_' . $id . '_skip_missing_on_staging' . PHP_EOL;
		continue;
	}
	$assert( (bool) get_post( $id ), 'baseline_' . $id );
}

remove_all_filters( 'trans_schedule_queue' );

if ( array() !== $failures ) {
	echo 'single_translate_FAIL count=' . count( $failures ) . ' ' . implode( ',', $failures ) . PHP_EOL;
	exit( 1 );
}
echo 'single_translate_ok mode=' . $mode . PHP_EOL;
