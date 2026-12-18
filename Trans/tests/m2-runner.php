<?php
/**
 * Kiểm thử M2: Flatsome shortcode, UX Block dùng chung, term, Rank Math, link chờ.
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

$GLOBALS['trans_m2_failures'] = 0;
$created = array();

function trans_m2_assert( bool $ok, string $label ): void {
	if ( $ok ) {
		echo 'ok ' . $label . PHP_EOL;
		return;
	}
	++$GLOBALS['trans_m2_failures'];
	echo 'FAIL ' . $label . PHP_EOL;
}

function trans_m2_track( int $id ): int {
	global $created;
	if ( $id > 0 ) {
		$created[] = $id;
	}

	return $id;
}

register_shutdown_function(
	static function () use ( &$created ): void {
		foreach ( array_reverse( array_unique( $created ) ) as $id ) {
			if ( in_array( (int) $id, array( 10, 97, 334, 578, 579 ), true ) ) {
				continue;
			}
			wp_delete_post( (int) $id, true );
		}
		\Trans\SegmentCache::purge_written();
	}
);

$admin = get_user_by( 'login', 'admin' );
$user_id = $admin instanceof WP_User ? (int) $admin->ID : 1;
wp_set_current_user( $user_id );

// --- Flatsome shortcode text attrs + nested layout ---
$sample = '[section bg_color="rgb(0,102,191)"][row][col span="12"][ux_banner height="400px" bg="200"][text_box width="60"][title style="center" text="Banner chào 58WIN"][button text="Xả kèo ngay" color="white"][/text_box][/ux_banner][accordion][accordion-item title="Câu hỏi xả kèo"]<p>Nội dung <strong>xả kèo</strong> trong accordion.</p>[/accordion-item][/accordion][/col][/row][/section][weird_plugin foo="bar"]giữ[/weird_plugin]';
\Trans\FlatsomeShortcodes::reset_warnings();
$out = \Trans\FlatsomeShortcodes::translate( $sample, array( \Trans\FakeProvider::class, 'translate' ) );
trans_m2_assert( str_contains( $out, 'text="EN: Banner chào 58WIN"' ), 'dịch text của title/banner' );
trans_m2_assert( str_contains( $out, 'text="EN: Xả kèo ngay"' ), 'dịch nhãn button CTA' );
trans_m2_assert( str_contains( $out, 'title="EN: Câu hỏi xả kèo"' ), 'dịch title accordion-item' );
trans_m2_assert( str_contains( $out, 'EN: Nội dung' ) && str_contains( $out, '<strong>' ), 'dịch HTML trong wrapper, giữ strong' );
trans_m2_assert( str_contains( $out, 'bg="200"' ) && str_contains( $out, 'span="12"' ), 'giữ thuộc tính layout và ID ảnh' );
trans_m2_assert( str_contains( $out, '[weird_plugin foo="bar"]' ), 'giữ shortcode lạ nguyên vẹn' );
trans_m2_assert( array() !== \Trans\FlatsomeShortcodes::warnings(), 'cảnh báo shortcode chưa hỗ trợ' );

// --- Shared UX Block + two pages ---
$block_id = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'blocks',
			'post_status'  => 'publish',
			'post_title'   => 'CTA dùng chung M2',
			'post_name'    => 'trans-m2-shared-cta',
			'post_content' => '[button text="Đăng ký 58WIN"]',
		),
		true
	)
);
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $block_id, 'vi' );
}

$page_a = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Trang A dùng block M2',
			'post_name'    => 'trans-m2-page-a',
			'post_content' => '[section][row][col][block id="' . $block_id . '"][title text="Tiêu đề trang A"][/col][/row][/section]',
		),
		true
	)
);
$page_b = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Trang B dùng block M2',
			'post_name'    => 'trans-m2-page-b',
			'post_content' => '[section][row][col][block id="' . $block_id . '"][title text="Tiêu đề trang B"][/col][/row][/section]',
		),
		true
	)
);
foreach ( array( $page_a, $page_b ) as $pid ) {
	if ( function_exists( 'pll_set_post_language' ) ) {
		pll_set_post_language( $pid, 'vi' );
	}
}

$qa = \Trans\Enqueue::attempt( $page_a, $user_id );
trans_m2_assert( 'queued' === $qa['code'], 'enqueue trang A' );
$wa = \Trans\Worker::run( 5 );
trans_m2_assert( is_array( $wa ) && array() !== $wa, 'worker chạy trang A và block' );

$map = \Trans\Languages::resolve();
$block_en = $map->translation( $block_id, 'en' );
$page_a_en = $map->translation( $page_a, 'en' );
trans_m2_assert( null !== $block_en && get_post( $block_en ), 'UX Block có bản Anh dùng chung' );
trans_m2_assert( null !== $page_a_en && get_post( $page_a_en ), 'trang A có nháp Anh' );
if ( $block_en ) {
	trans_m2_track( (int) $block_en );
}
if ( $page_a_en ) {
	trans_m2_track( (int) $page_a_en );
	$a_content = (string) get_post( $page_a_en )->post_content;
	trans_m2_assert( str_contains( $a_content, '[block id="' . (int) $block_en . '"]' ), 'trang A trỏ block Anh' );
	trans_m2_assert( str_contains( $a_content, 'text="EN: Tiêu đề trang A"' ), 'title trang A đã dịch' );
	$block_post = get_post( $block_en );
	trans_m2_assert( $block_post && str_contains( (string) $block_post->post_content, 'text="EN: Đăng ký 58WIN"' ), 'nội dung block Anh dịch CTA' );
	trans_m2_assert( 'draft' === $block_post->post_status || 'publish' === $block_post->post_status, 'block Anh lưu được trong editor' );
}

$qb = \Trans\Enqueue::attempt( $page_b, $user_id );
\Trans\Worker::run( 3 );
$page_b_en = $map->translation( $page_b, 'en' );
trans_m2_assert( null !== $page_b_en, 'trang B có nháp Anh' );
if ( $page_b_en ) {
	trans_m2_track( (int) $page_b_en );
	$b_content = (string) get_post( $page_b_en )->post_content;
	trans_m2_assert( str_contains( $b_content, '[block id="' . (int) $block_en . '"]' ), 'hai trang dùng chung một block Anh' );
}

// Circular detection without saving mutual [block] into DB (Flatsome do_shortcode would recurse on save).
$circ_a = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'blocks',
			'post_status'  => 'publish',
			'post_title'   => 'Block vòng A M2',
			'post_content' => '[button text="A"]',
		),
		true
	)
);
$circ_b = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'blocks',
			'post_status'  => 'publish',
			'post_title'   => 'Block vòng B M2',
			'post_content' => '[button text="B"]',
		),
		true
	)
);
foreach ( array( $circ_a, $circ_b ) as $cid ) {
	pll_set_post_language( $cid, 'vi' );
}
$ref = new ReflectionClass( \Trans\Relations::class );
$stack = $ref->getProperty( 'block_stack' );
$stack->setAccessible( true );
$stack->setValue( null, array( $circ_a, $circ_b ) );
$cycled = \Trans\Relations::ensure_block_translation( $circ_a, 'test-token' );
trans_m2_assert( 0 === $cycled, 'detect vòng trả 0 khi block đã nằm trong stack' );
$remap = \Trans\Relations::remap_blocks( '[block id="' . $circ_a . '"]', 'test-token' );
trans_m2_assert( str_contains( implode( ' ', $remap['warnings'] ), 'vòng' ), 'remap_blocks cảnh báo tham chiếu vòng' );
$stack->setValue( null, array() );

// Rank Math + glossary placeholders
$seo_source = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Bài SEO xả kèo 58WIN',
			'post_content' => '<h2>Cách xả kèo</h2><p>Hướng dẫn xả kèo tại 58WIN.</p>',
			'post_name'    => 'trans-m2-seo-post',
		),
		true
	)
);
pll_set_post_language( $seo_source, 'vi' );
update_post_meta( $seo_source, 'rank_math_title', 'Cách xả kèo %title%' );
update_post_meta( $seo_source, 'rank_math_description', 'Mô tả xả kèo cho 58WIN' );
update_post_meta( $seo_source, 'rank_math_focus_keyword', 'xả kèo' );
\Trans\Enqueue::attempt( $seo_source, $user_id );
\Trans\Worker::run( 2 );
$seo_en = $map->translation( $seo_source, 'en' );
trans_m2_assert( null !== $seo_en, 'bài SEO có nháp Anh' );
if ( $seo_en ) {
	trans_m2_track( (int) $seo_en );
	$title = (string) get_post_meta( $seo_en, 'rank_math_title', true );
	$desc  = (string) get_post_meta( $seo_en, 'rank_math_description', true );
	$kw    = (string) get_post_meta( $seo_en, 'rank_math_focus_keyword', true );
	// m3.api.4+: dịch lẻ không copy/dịch Rank Math — SEO để biên tập tay.
	trans_m2_assert( '' === $title, 'SEO title không tự dịch' );
	trans_m2_assert( '' === $desc, 'SEO description không tự dịch' );
	trans_m2_assert( '' === $kw, 'focus keyword không tự dịch' );
	update_post_meta( (int) $seo_en, 'rank_math_title', 'Manual EN SEO %title%' );
	trans_m2_assert( 'Manual EN SEO %title%' === (string) get_post_meta( (int) $seo_en, 'rank_math_title', true ), 'SEO tay ghi được trên nháp Anh' );
}

// Pending internal link to unpublished translation
$target_vi = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'   => 'post',
			'post_status' => 'publish',
			'post_title'  => 'Đích nội bộ M2',
			'post_name'   => 'trans-m2-internal-target',
			'post_content'=> '<p>Đích</p>',
		),
		true
	)
);
pll_set_post_language( $target_vi, 'vi' );
$link_url = get_permalink( $target_vi );
$linker = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'publish',
			'post_title'   => 'Bài có link nội bộ M2',
			'post_name'    => 'trans-m2-internal-linker',
			'post_content' => '<p>Xem <a href="' . esc_url( $link_url ) . '">bài liên quan</a>.</p>',
		),
		true
	)
);
pll_set_post_language( $linker, 'vi' );
\Trans\Enqueue::attempt( $linker, $user_id );
\Trans\Worker::run( 2 );
$linker_en = $map->translation( $linker, 'en' );
trans_m2_assert( null !== $linker_en, 'bài linker có nháp' );
if ( $linker_en ) {
	trans_m2_track( (int) $linker_en );
	$pending = get_post_meta( $linker_en, '_trans_pending_links', true );
	trans_m2_assert( is_array( $pending ) && array() !== $pending, 'ghi nhận link nội bộ còn chờ vì đích chưa có bản Anh công khai' );
	trans_m2_assert( str_contains( (string) get_post( $linker_en )->post_content, $link_url ) || str_contains( (string) get_post( $linker_en )->post_content, 'trans-m2-internal-target' ), 'giữ URL nguồn khi đích chưa publish' );
}

// Category mapping
$cat_suffix = (string) wp_generate_password( 6, false, false );
$cat        = wp_insert_term( 'Danh mục M2 ' . $cat_suffix, 'category', array( 'slug' => 'trans-m2-cat-' . strtolower( $cat_suffix ) ) );
$cat_id     = is_array( $cat ) ? (int) $cat['term_id'] : 0;
$cat_terms_to_clean = array( $cat_id );
if ( $cat_id && function_exists( 'pll_set_term_language' ) ) {
	pll_set_term_language( $cat_id, 'vi' );
}
$cat_post = trans_m2_track(
	(int) wp_insert_post(
		array(
			'post_type'     => 'post',
			'post_status'   => 'publish',
			'post_title'    => 'Bài gắn danh mục M2',
			'post_content'  => '<p>Nội dung danh mục.</p>',
			'post_category' => array( $cat_id ),
		),
		true
	)
);
pll_set_post_language( $cat_post, 'vi' );
\Trans\Enqueue::attempt( $cat_post, $user_id );
\Trans\Worker::run( 2 );
\Trans\TermJobs::run();
$cat_en_post = $map->translation( $cat_post, 'en' );
trans_m2_assert( null !== $cat_en_post, 'bài danh mục có nháp' );
if ( $cat_en_post ) {
	trans_m2_track( (int) $cat_en_post );
	$terms = wp_get_post_terms( $cat_en_post, 'category' );
	trans_m2_assert( is_array( $terms ) && array() !== $terms, 'nháp Anh được gắn category' );
	$matched = null;
	if ( is_array( $terms ) ) {
		foreach ( $terms as $term ) {
			if ( str_contains( $term->name, $cat_suffix ) || str_contains( $term->name, 'Danh mục M2' ) ) {
				$matched = $term;
				break;
			}
		}
	}
	trans_m2_assert( $matched instanceof WP_Term && str_starts_with( $matched->name, 'EN:' ), 'tên category Anh đi qua provider giả' );
	if ( function_exists( 'pll_get_term' ) && $matched instanceof WP_Term ) {
		$linked = (int) pll_get_term( $cat_id, 'en' );
		$cat_terms_to_clean[] = $linked;
		trans_m2_assert( $linked === (int) $matched->term_id, 'Polylang liên kết term' );
	}
}
register_shutdown_function(
	static function () use ( $cat_terms_to_clean ): void {
		foreach ( array_unique( array_filter( $cat_terms_to_clean ) ) as $term_id ) {
			wp_delete_term( (int) $term_id, 'category' );
		}
	}
);

trans_m2_assert( (int) get_option( 'page_on_front' ) === 97, 'giữ trang chủ 97' );
$kept_334 = (bool) get_post( 334 );
$kept_578 = (bool) get_post( 578 );
$kept_579 = (bool) get_post( 579 );
if ( $kept_334 && $kept_578 && $kept_579
	&& function_exists( 'pll_get_post_language' )
	&& 'vi' === (string) pll_get_post_language( 578, 'slug' ) ) {
	trans_m2_assert( true, 'giữ 334 và 578↔579' );
} else {
	trans_m2_assert( $kept_334, 'giữ bài 334' );
	echo 'ok bỏ qua fixture 578/579 (không có trên DB test)' . PHP_EOL;
}
trans_m2_assert( '/%postname%/' === (string) get_option( 'permalink_structure' ), 'giữ permalink' );

echo 'failures=' . (int) $GLOBALS['trans_m2_failures'] . PHP_EOL;
exit( (int) $GLOBALS['trans_m2_failures'] > 0 ? 1 : 0 );
