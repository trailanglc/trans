<?php
/**
 * Regression M3.S menu + footer Flatsome (FakeProvider).
 *
 * Fixture riêng — không đụng menu main #8 / footer production trừ khi assert đọc inspect.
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

$track_posts = array();
$track_terms = array();
$track_post  = static function ( int $id ) use ( &$track_posts ): int {
	if ( $id > 0 ) {
		$track_posts[] = $id;
	}

	return $id;
};
$track_term = static function ( int $id ) use ( &$track_terms ): int {
	if ( $id > 0 ) {
		$track_terms[] = $id;
	}

	return $id;
};

$nonce = 'm3s-chrome-' . gmdate( 'YmdHis' ) . '-' . wp_generate_password( 5, false );

// Snapshot cấu hình production — runner không được để /en/ mất menu EN sau cleanup.
$prev_menu_maps = get_option( \Trans\MenuSync::OPTION, null );
$prev_footer_opt = get_option( \Trans\FooterSync::OPTION, null );
$prev_nav_menus  = array();
if ( function_exists( 'PLL' ) && isset( PLL()->options ) && method_exists( PLL()->options, 'get' ) ) {
	$snap = PLL()->options->get( 'nav_menus' );
	$prev_nav_menus = is_array( $snap ) ? $snap : array();
}

// --- Fixture: page VI + EN publish, page VI only, category VI only, UX block footer ---
$page_home_vi = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Chrome Home VI ' . $nonce,
			'post_name'   => 'chrome-home-vi-' . sanitize_title( $nonce ),
		),
		true
	)
);
$page_home_en = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Chrome Home EN ' . $nonce,
			'post_name'   => 'chrome-home-en-' . sanitize_title( $nonce ),
		),
		true
	)
);
$page_only_vi = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Chrome Only VI ' . $nonce,
			'post_name'   => 'chrome-only-vi-' . sanitize_title( $nonce ),
		),
		true
	)
);
$footer_vi = $track_post(
	(int) wp_insert_post(
		array(
			'post_type'    => 'blocks',
			'post_status'  => 'publish',
			'post_title'   => 'Chrome Footer VI ' . $nonce,
			'post_name'    => 'chrome-footer-vi-' . sanitize_title( $nonce ),
			'post_content' => '[section][row][col]<p><a href="' . esc_url( get_permalink( $page_home_vi ) ) . '">Trang chủ footer</a></p><p>Footer tĩnh ' . $nonce . '</p>[/col][/row][/section]',
		),
		true
	)
);

if ( function_exists( 'pll_set_post_language' ) && function_exists( 'pll_save_post_translations' ) ) {
	pll_set_post_language( $page_home_vi, 'vi' );
	pll_set_post_language( $page_home_en, 'en' );
	pll_set_post_language( $page_only_vi, 'vi' );
	pll_set_post_language( $footer_vi, 'vi' );
	pll_save_post_translations(
		array(
			'vi' => $page_home_vi,
			'en' => $page_home_en,
		)
	);
}

$cat = wp_insert_term( 'Chrome Cat VI ' . $nonce, 'category', array( 'slug' => 'chrome-cat-vi-' . sanitize_title( $nonce ) ) );
$cat_id = is_array( $cat ) ? (int) $cat['term_id'] : 0;
$track_term( $cat_id );
if ( $cat_id > 0 && function_exists( 'pll_set_term_language' ) ) {
	pll_set_term_language( $cat_id, 'vi' );
}

$menu_id = wp_create_nav_menu( 'Chrome Menu VI ' . $nonce );
$assert( ! is_wp_error( $menu_id ), 'create_source_menu' );
$menu_id = (int) $menu_id;
$track_term( $menu_id );

$home_item = wp_update_nav_menu_item(
	$menu_id,
	0,
	array(
		'menu-item-title'     => 'Trang chủ',
		'menu-item-type'      => 'post_type',
		'menu-item-object'    => 'page',
		'menu-item-object-id' => $page_home_vi,
		'menu-item-status'    => 'publish',
		'menu-item-position'  => 1,
	)
);
$child_item = wp_update_nav_menu_item(
	$menu_id,
	0,
	array(
		'menu-item-title'     => 'Chỉ Việt',
		'menu-item-type'      => 'post_type',
		'menu-item-object'    => 'page',
		'menu-item-object-id' => $page_only_vi,
		'menu-item-status'    => 'publish',
		'menu-item-parent-id' => is_wp_error( $home_item ) ? 0 : (int) $home_item,
		'menu-item-position'  => 2,
	)
);
$cat_item = wp_update_nav_menu_item(
	$menu_id,
	0,
	array(
		'menu-item-title'     => 'Danh mục Chrome',
		'menu-item-type'      => 'taxonomy',
		'menu-item-object'    => 'category',
		'menu-item-object-id' => $cat_id,
		'menu-item-status'    => 'publish',
		'menu-item-position'  => 3,
	)
);
$ext_item = wp_update_nav_menu_item(
	$menu_id,
	0,
	array(
		'menu-item-title'    => 'Link ngoài',
		'menu-item-type'     => 'custom',
		'menu-item-url'      => 'https://example.com/out',
		'menu-item-status'   => 'publish',
		'menu-item-position' => 4,
	)
);
$assert( ! is_wp_error( $home_item ) && ! is_wp_error( $child_item ) && ! is_wp_error( $cat_item ) && ! is_wp_error( $ext_item ), 'create_menu_items' );

// Flatsome-ish meta on home item.
if ( ! is_wp_error( $home_item ) ) {
	update_post_meta( (int) $home_item, '_menu_item_design', 'default' );
	update_post_meta( (int) $home_item, '_menu_item_icon-type', 'media' );
}

$preview = \Trans\MenuSync::preview( $menu_id, array( 'primary', 'primary_mobile' ) );
$assert( ! empty( $preview['ok'] ), 'preview_ok' );
$assert( count( $preview['items'] ) >= 4, 'preview_item_count' );
$flags = array_column( $preview['items'], 'flag' );
$assert( in_array( 'missing_translation', $flags, true ), 'preview_marks_missing' );
$assert(
	in_array( 'home_en', $flags, true )
	|| in_array( 'confirmed_en', $flags, true )
	|| in_array( 'ok', $flags, true ),
	'preview_home_or_ok'
);

$sync1 = \Trans\MenuSync::sync( $menu_id, array( 'primary', 'primary_mobile' ), true );
$assert( ! empty( $sync1['ok'] ), 'sync1_ok:' . (string) ( $sync1['message'] ?? '' ) );
$en_menu = (int) ( $sync1['target_menu_id'] ?? 0 );
$assert( $en_menu > 0, 'en_menu_created' );
$track_term( $en_menu );
$assert( in_array( 'primary', $sync1['assigned'], true ), 'assigned_primary' );
$assert( in_array( 'primary_mobile', $sync1['assigned'], true ), 'assigned_primary_mobile' );

$en_items = wp_get_nav_menu_items( $en_menu );
$assert( is_array( $en_items ) && count( $en_items ) >= 4, 'en_item_count' );
$home_en_item = null;
$child_en_item = null;
$ext_en_item = null;
foreach ( $en_items as $it ) {
	$src = (int) get_post_meta( (int) $it->ID, \Trans\MenuSync::META_SOURCE_ITEM, true );
	if ( $src === (int) $home_item ) {
		$home_en_item = $it;
	}
	if ( $src === (int) $child_item ) {
		$child_en_item = $it;
	}
	if ( $src === (int) $ext_item ) {
		$ext_en_item = $it;
	}
}
$assert( $home_en_item instanceof WP_Post || is_object( $home_en_item ), 'home_en_item' );
if ( $home_en_item ) {
	$assert( (int) $home_en_item->object_id === $page_home_en, 'home_points_en_page' );
	$assert( str_starts_with( (string) $home_en_item->title, \Trans\FakeProvider::MARKER ), 'home_label_translated' );
	$assert( (int) $home_en_item->menu_item_parent === 0, 'home_top_level' );
	$assert( 'default' === (string) get_post_meta( (int) $home_en_item->ID, '_menu_item_design', true ), 'flatsome_meta_copied' );
}
$assert( $child_en_item && (int) $child_en_item->object_id === $page_only_vi, 'missing_keeps_vi_object_in_menu' );
$assert( $child_en_item && (int) $child_en_item->menu_item_parent === (int) $home_en_item->ID, 'child_parent_mapped' );
$assert( $ext_en_item && 'https://example.com/out' === (string) $ext_en_item->url, 'external_url_kept' );

// EnNav: post publish / missing / external / home.
$nav_home = \Trans\EnNav::resolve_post( $page_home_vi );
$assert( ! empty( $nav_home['usable'] ) && (int) $nav_home['object_id'] === $page_home_en, 'ennav_home_publish' );
$nav_miss = \Trans\EnNav::resolve_post( $page_only_vi );
$assert( empty( $nav_miss['usable'] ) && \Trans\EnNav::STATUS_MISSING === $nav_miss['status'], 'ennav_missing' );
$nav_ext = \Trans\EnNav::resolve_url( 'https://example.com/out' );
$assert( ! empty( $nav_ext['usable'] ) && \Trans\EnNav::STATUS_EXTERNAL === $nav_ext['status'], 'ennav_external' );

// Frontend EN: ẩn leaf thiếu EN; giữ Home + external.
if ( function_exists( 'PLL' ) ) {
	$pll      = PLL();
	$prev_lang = $pll->curlang ?? null;
	$en_lang   = $pll->model->get_language( 'en' );
	$assert( false !== $en_lang && null !== $en_lang, 'pll_en_for_menu_filter' );
	$pll->curlang = $en_lang;
	$filtered     = \Trans\MenuFrontend::filter_en_menu_items( $en_items, $en_menu, array() );
	$filtered_ids = array();
	$home_ok      = false;
	$ext_ok       = false;
	$missing_hidden = true;
	foreach ( (array) $filtered as $it ) {
		$filtered_ids[] = (int) $it->ID;
		$src            = (int) get_post_meta( (int) $it->ID, \Trans\MenuSync::META_SOURCE_ITEM, true );
		if ( $src === (int) $home_item ) {
			$home_ok = (int) $it->object_id === $page_home_en;
		}
		if ( $src === (int) $ext_item ) {
			$ext_ok = 'https://example.com/out' === (string) $it->url;
		}
		if ( $src === (int) $child_item ) {
			$missing_hidden = false;
		}
	}
	$assert( $home_ok, 'en_filter_remaps_home' );
	$assert( $ext_ok, 'en_filter_keeps_external' );
	$assert( $missing_hidden, 'en_filter_hides_missing_leaf' );

	// Fallback VI trên EN: nhãn lấy từ đối tượng EN công khai (không giữ tiếng Việt).
	$theme = (string) get_option( 'stylesheet' );
	$nav   = method_exists( $pll->options, 'get' ) ? $pll->options->get( 'nav_menus' ) : array();
	if ( ! is_array( $nav ) ) {
		$nav = array();
	}
	$snap_primary = $nav[ $theme ]['primary'] ?? array();
	// Bỏ EN + trỏ VI tạm sang menu fixture (không đụng primary production #8).
	unset( $nav[ $theme ]['primary']['en'] );
	$nav[ $theme ]['primary']['vi'] = $menu_id;
	$pll->options->set( 'nav_menus', $nav );
	if ( method_exists( $pll->options, 'save' ) ) {
		$pll->options->save();
	}
	$mods = array( 'primary' => 0 );
	$filled = \Trans\MenuFrontend::fill_empty_en_locations( $mods );
	$assert( (int) ( $filled['primary'] ?? 0 ) === $menu_id, 'fallback_fills_vi_menu' );
	$vi_items = wp_get_nav_menu_items( $menu_id );
	$fb       = \Trans\MenuFrontend::filter_en_menu_items( $vi_items, $menu_id, array() );
	$fb_home  = '';
	foreach ( (array) $fb as $it ) {
		if ( (int) $it->ID === (int) $home_item ) {
			$fb_home = (string) $it->title;
			break;
		}
	}
	$en_home_title = (string) get_the_title( $page_home_en );
	$assert( '' !== $fb_home && $fb_home === $en_home_title && ! str_contains( $fb_home, 'Trang' ), 'fallback_uses_en_object_title' );
	// Khôi phục primary trước assign_existing.
	$nav[ $theme ]['primary'] = is_array( $snap_primary ) ? $snap_primary : array();
	$nav[ $theme ]['primary']['en'] = $en_menu;
	$nav[ $theme ]['primary']['vi'] = $menu_id;
	$pll->options->set( 'nav_menus', $nav );
	if ( method_exists( $pll->options, 'save' ) ) {
		$pll->options->save();
	}

	$assign_only = \Trans\MenuSync::assign_existing( array( 'primary', 'primary_mobile' ) );
	$assert( ! empty( $assign_only['ok'] ) && (int) $assign_only['target_menu_id'] === $en_menu, 'assign_existing_ok' );
	$assert( \Trans\MenuSync::polylang_location_menu( 'primary', 'en' ) === $en_menu, 'assign_existing_persisted' );

	$pll->curlang = $prev_lang;
}

// refresh_links: không đổi nhãn EN đã có.
if ( $home_en_item ) {
	$manual_title = 'Manual EN Home Label ' . $nonce;
	wp_update_nav_menu_item(
		$en_menu,
		(int) $home_en_item->ID,
		array(
			'menu-item-db-id'      => (int) $home_en_item->ID,
			'menu-item-title'      => $manual_title,
			'menu-item-status'     => 'publish',
			'menu-item-type'       => 'post_type',
			'menu-item-object'     => 'page',
			'menu-item-object-id'  => $page_home_en,
			'menu-item-url'        => (string) get_permalink( $page_home_en ),
			'menu-item-position'   => 1,
		)
	);
	$refresh = \Trans\MenuSync::refresh_links( $menu_id );
	$assert( ! empty( $refresh['ok'] ), 'refresh_links_ok' );
	$after = wp_get_nav_menu_items( $en_menu );
	$found_manual = false;
	foreach ( (array) $after as $it ) {
		$src = (int) get_post_meta( (int) $it->ID, \Trans\MenuSync::META_SOURCE_ITEM, true );
		if ( $src === (int) $home_item ) {
			$found_manual = (string) $it->title === $manual_title && (int) $it->object_id === $page_home_en;
		}
	}
	$assert( $found_manual, 'refresh_keeps_manual_label' );
}

$audit = \Trans\MenuSync::audit_links( $menu_id, array( 'primary' ), false );
$assert( is_array( $audit ) && count( $audit ) > 0, 'audit_rows' );

$pll_primary = \Trans\MenuSync::polylang_location_menu( 'primary', 'en' );
$assert( $pll_primary === $en_menu, 'polylang_primary_en' );

// Re-run: không nhân bản menu / item.
$en_before_sync2 = wp_get_nav_menu_items( $en_menu, array( 'post_status' => 'any' ) );
$before_count    = is_array( $en_before_sync2 ) ? count( $en_before_sync2 ) : 0;
$sync2 = \Trans\MenuSync::sync( $menu_id, array( 'primary', 'primary_mobile' ), true );
$assert( ! empty( $sync2['ok'] ), 'sync2_ok' );
$assert( (int) $sync2['target_menu_id'] === $en_menu, 'sync2_same_menu' );
$en_items2 = wp_get_nav_menu_items( $en_menu, array( 'post_status' => 'any' ) );
$assert( is_array( $en_items2 ) && count( $en_items2 ) === $before_count, 'sync2_no_dup_items' );

// Manual EN location: tạo menu tay, gán EN, sync phải bỏ qua.
$manual = wp_create_nav_menu( 'Chrome Manual EN ' . $nonce );
$assert( ! is_wp_error( $manual ), 'manual_menu' );
$manual = (int) $manual;
$track_term( $manual );
\Trans\MenuSync::assign_location( 'footer', 'en', $manual );
$sync3 = \Trans\MenuSync::sync( $menu_id, array( 'footer' ), true );
$assert( ! empty( $sync3['ok'] ), 'sync3_ok' );
$assert( in_array( 'footer', $sync3['skipped_manual'], true ), 'skip_manual_footer' );
$assert( \Trans\MenuSync::polylang_location_menu( 'footer', 'en' ) === $manual, 'manual_footer_kept' );

// Fallback remap: giả lập VI menu khi EN trống.
$ref = new ReflectionClass( \Trans\MenuFrontend::class );
$prop = $ref->getProperty( 'fallback' );
$prop->setAccessible( true );
$prop->setValue( null, array( 'primary' => $menu_id ) );
$vi_items = wp_get_nav_menu_items( $menu_id );
$remapped = \Trans\MenuFrontend::remap_fallback_items( $vi_items, $menu_id, array() );
$found_home = false;
foreach ( (array) $remapped as $it ) {
	if ( (int) $it->ID === (int) $home_item ) {
		$found_home = (int) $it->object_id === $page_home_en;
	}
}
$assert( $found_home, 'fallback_remaps_home_en' );
$prop->setValue( null, array() );

// --- Footer UX Block ---
$prev_footer_mod = get_theme_mod( 'footer_block' );
set_theme_mod( 'footer_block', (string) get_post_field( 'post_name', $footer_vi ) );

$info = \Trans\FooterSync::inspect();
$assert( 'ux_block' === $info['mode'], 'footer_mode_ux_block' );
$assert( (int) $info['source_block_id'] === $footer_vi, 'footer_source_resolved' );

$foot1 = \Trans\FooterSync::create_english( get_current_user_id() );
$assert( ! empty( $foot1['ok'] ), 'footer_create_ok:' . (string) ( $foot1['message'] ?? '' ) . ':' . (string) ( $foot1['code'] ?? '' ) );
$footer_en = (int) ( $foot1['target_block_id'] ?? 0 );
$assert( $footer_en > 0, 'footer_en_id' );
$track_post( $footer_en );
$en_post = get_post( $footer_en );
$assert( $en_post instanceof WP_Post && 'draft' === $en_post->post_status, 'footer_en_draft' );

$vi_slug = (string) get_post_field( 'post_name', $footer_vi );
wp_update_post( array( 'ID' => $footer_en, 'post_status' => 'draft' ) );

if ( function_exists( 'PLL' ) ) {
	$pll  = PLL();
	$prev = $pll->curlang ?? null;
	$en_lang = $pll->model->get_language( 'en' );
	$assert( false !== $en_lang && null !== $en_lang, 'pll_en_lang' );
	$pll->curlang = $en_lang;
	$draft_ref = \Trans\FooterSync::filter_footer_block( $vi_slug );
	$assert( $draft_ref === $vi_slug, 'footer_draft_keeps_vi' );
	$draft_html = do_shortcode( '[block id="' . $vi_slug . '"]' );
	$assert( ! str_contains( $draft_html, \Trans\FakeProvider::MARKER ), 'footer_draft_shortcode_keeps_vi' );

	$pub_api = \Trans\FooterSync::publish_english( get_current_user_id() );
	$assert( ! empty( $pub_api['ok'] ) && 'published' === (string) ( $pub_api['code'] ?? '' ), 'footer_publish_api' );
	$en_slug = (string) get_post_field( 'post_name', $footer_en );
	$pub_ref = \Trans\FooterSync::filter_footer_block( $vi_slug );
	$assert( $pub_ref === $en_slug || (string) $pub_ref === (string) $footer_en, 'footer_publish_uses_en' );
	$pub_html = do_shortcode( '[block id="' . $vi_slug . '"]' );
	$assert( str_contains( $pub_html, \Trans\FakeProvider::MARKER ), 'footer_publish_shortcode_uses_en' );

	$pll->curlang = $prev;
} else {
	$pub_api = \Trans\FooterSync::publish_english( get_current_user_id() );
	$assert( ! empty( $pub_api['ok'] ), 'footer_publish_api_no_pll' );
}

$published = get_post( $footer_en );
$assert( $published instanceof WP_Post && 'publish' === $published->post_status, 'footer_published' );
$again = \Trans\FooterSync::publish_english( get_current_user_id() );
$assert( ! empty( $again['ok'] ) && 'already_published' === (string) ( $again['code'] ?? '' ), 'footer_publish_idempotent' );

// Footer rewrite: link Home VI trong nội dung → EN; link thiếu EN bị bỏ thẻ a.
$page_only_url = (string) get_permalink( $page_only_vi );
$home_vi_url   = (string) get_permalink( $page_home_vi );
$home_en_url   = (string) get_permalink( $page_home_en );
wp_update_post(
	array(
		'ID'           => $footer_en,
		'post_content' => '<p><a href="' . esc_url( $home_vi_url ) . '">Home</a> và <a href="' . esc_url( $page_only_url ) . '">Only VI</a></p>',
	)
);
$rewritten = \Trans\EnNav::rewrite_html(
	(string) get_post_field( 'post_content', $footer_en ),
	array(
		'strip_missing' => true,
		'hide_cta'      => true,
	)
);
$assert( str_contains( $rewritten['content'], esc_url( $home_en_url ) ) || str_contains( $rewritten['content'], $home_en_url ), 'footer_rewrite_home_en' );
$assert( ! str_contains( $rewritten['content'], 'href="' . $page_only_url . '"' ) && ! str_contains( $rewritten['content'], "href='" . $page_only_url . "'" ), 'footer_strip_missing_href' );
$assert( str_contains( $rewritten['content'], 'Only VI' ), 'footer_keeps_anchor_text' );

// Re-run footer: không tạo block mới.
$foot2 = \Trans\FooterSync::create_english( get_current_user_id() );
$assert( ! empty( $foot2['ok'] ), 'footer_rerun_ok' );
$assert( (int) $foot2['target_block_id'] === $footer_en, 'footer_rerun_same' );
$assert( 'linked' === $foot2['code'], 'footer_rerun_linked' );

// API lỗi giữa chừng: provider block không làm mất menu đã có.
$sync_ok_menu = \Trans\MenuSync::polylang_location_menu( 'primary', 'en' );
$assert( $sync_ok_menu === $en_menu, 'menu_survives_after_footer' );

// --- CTA header + Easy TOC labels (EN only) ---
$prev_chrome_labels = get_option( \Trans\ThemeChromeLabels::OPTION, null );
$prev_btn1          = get_theme_mod( 'header_button_1', null );
$prev_btn2          = get_theme_mod( 'header_button_2', null );
$prev_btn1_link     = get_theme_mod( 'header_button_1_link', null );
$prev_btn2_link     = get_theme_mod( 'header_button_2_link', null );
$prev_els_left      = get_theme_mod( 'header_elements_left', null );
$prev_els_mobile    = get_theme_mod( 'header_mobile_elements_bottom', null );
$save_labels        = \Trans\ThemeChromeLabels::save(
	array(
		'header_button_1' => 'Sign Up + 58K',
		'header_button_2' => 'Log In',
		'toc_heading'     => 'Table of Contents %PAGE_TITLE%',
	)
);
$assert( ! empty( $save_labels['ok'] ), 'chrome_labels_save' );
$vi_btn = 'ĐĂNG KÝ TEST ' . $nonce;
set_theme_mod( 'header_button_1', $vi_btn );
set_theme_mod( 'header_button_2', 'ĐĂNG NHẬP TEST' );
set_theme_mod( 'header_elements_left', array( 'button-1', 'nav' ) );
set_theme_mod( 'header_mobile_elements_bottom', array( 'button-1', 'button-2' ) );

// Đề xuất không ghi option.
$before_suggest = \Trans\ThemeChromeLabels::get();
$suggest        = \Trans\ThemeChromeLabels::suggest();
$assert( ! empty( $suggest['ok'] ) && 'preview' === ( $suggest['code'] ?? '' ), 'chrome_suggest_preview_ok' );
$assert( $before_suggest === \Trans\ThemeChromeLabels::get(), 'chrome_suggest_keeps_saved' );
$assert( is_array( \Trans\ThemeChromeLabels::preview() ), 'chrome_suggest_has_preview' );
\Trans\ThemeChromeLabels::dismiss_preview();
$assert( null === \Trans\ThemeChromeLabels::preview(), 'chrome_dismiss_preview' );

if ( function_exists( 'PLL' ) ) {
	$pll     = PLL();
	$prev_l  = $pll->curlang ?? null;
	$en_lang = $pll->model->get_language( 'en' );
	$vi_lang = $pll->model->get_language( 'vi' );
	$assert( false !== $en_lang && false !== $vi_lang, 'chrome_pll_langs' );

	// Flatsome parent declares theme_mods_flatsome in wpml-config.xml.
	// Emulate the full Polylang language switch, including its string catalog;
	// changing only curlang leaves the previous language's option cache active.
	$prev_strings = $GLOBALS['l10n']['pll_string'] ?? null;
	$switch_lang = static function ( $lang ) use ( $pll ): void {
		$pll->curlang = $lang;
		$pll->load_strings_translations( $lang->slug );
	};
	$set_vi_link = static function ( string $url ) use ( $switch_lang, $vi_lang, $en_lang, $assert ): void {
		$switch_lang( $vi_lang );
		set_theme_mod( 'header_button_1_link', $url );
		$switch_lang( $vi_lang ); // Reload translations after option change.
		$actual = (string) get_theme_mod( 'header_button_1_link' );
		if ( $url !== $actual ) { echo 'cta_fixture_vi_expected=' . $url . ' actual=' . $actual . PHP_EOL; }
		$assert( $url === $actual, 'cta_fixture_vi_link_saved' );
		$switch_lang( $en_lang );
	};

	$switch_lang( $en_lang );
	$assert( 'Sign Up + 58K' === (string) get_theme_mod( 'header_button_1' ), 'cta1_en_label' );
	$assert( 'Log In' === (string) get_theme_mod( 'header_button_2' ), 'cta2_en_label' );
	$toc_en = apply_filters( 'ez_toc_get_option_heading_text', 'MỤC LỤC', 'heading_text', 'Table of Contents' );
	$assert( 'Table of Contents %PAGE_TITLE%' === $toc_en, 'toc_en_label_keeps_placeholder' );

	$switch_lang( $vi_lang );
	$assert( $vi_btn === (string) get_theme_mod( 'header_button_1' ), 'cta1_vi_unchanged' );
	$assert( 'ĐĂNG NHẬP TEST' === (string) get_theme_mod( 'header_button_2' ), 'cta2_vi_unchanged' );
	$toc_vi = apply_filters( 'ez_toc_get_option_heading_text', 'MỤC LỤC', 'heading_text', 'Table of Contents' );
	$assert( 'MỤC LỤC' === $toc_vi, 'toc_vi_unchanged' );

	// Link nội bộ CTA → EnNav; ngoài giữ nguyên.
	$home_vi_link = (string) get_permalink( $page_home_vi );
	$set_vi_link( $home_vi_link );
	$cta_link     = (string) get_theme_mod( 'header_button_1_link' );
	$assert( $cta_link === (string) get_permalink( $page_home_en ) || str_contains( $cta_link, (string) get_post_field( 'post_name', $page_home_en ) ), 'cta_internal_link_en' );
	$status_ok = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( ! empty( $status_ok['show'] ), 'cta_show_when_en_ready' );
	$els = get_theme_mod( 'header_elements_left' );
	$assert( is_array( $els ) && in_array( 'button-1', $els, true ), 'cta_desktop_keeps_button' );
	$mels = get_theme_mod( 'header_mobile_elements_bottom' );
	$assert( is_array( $mels ) && in_array( 'button-1', $mels, true ), 'cta_mobile_keeps_button' );

	$switch_lang( $vi_lang );
	$assert( $home_vi_link === (string) get_theme_mod( 'header_button_1_link' ), 'cta_vi_home_link_unchanged_after_en_render' );
	$set_vi_link( 'https://example.com/out?x=1' );
	$external_status = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( $external_status['external'] && 'https://example.com/out?x=1' === $external_status['vi_url'] && 'https://example.com/out?x=1' === (string) get_theme_mod( 'header_button_1_link' ), 'cta_external_link_kept' );

	// Thiếu bản Anh → ẩn CTA.
	$switch_lang( $vi_lang );
	$only_vi_url = (string) get_permalink( $page_only_vi );
	$set_vi_link( $only_vi_url );
	$st_miss = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( $only_vi_url === $st_miss['vi_url'] && empty( $st_miss['show'] ) && '' === (string) get_theme_mod( 'header_button_1_link' ), 'cta_hide_missing_en' );
	$els_hide = get_theme_mod( 'header_elements_left' );
	$assert( is_array( $els_hide ) && ! in_array( 'button-1', $els_hide, true ), 'cta_desktop_hides_button' );
	$mels_hide = get_theme_mod( 'header_mobile_elements_bottom' );
	$assert( is_array( $mels_hide ) && ! in_array( 'button-1', $mels_hide, true ), 'cta_mobile_hides_button' );

	// Nháp EN → ẩn; publish lại → hiện.
	$page_draft_en = $track_post(
		(int) wp_insert_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => 'Chrome Draft EN ' . $nonce,
				'post_name'   => 'chrome-draft-en-' . sanitize_title( $nonce ),
			),
			true
		)
	);
	if ( function_exists( 'pll_set_post_language' ) && function_exists( 'pll_save_post_translations' ) ) {
		pll_set_post_language( $page_draft_en, 'en' );
		pll_save_post_translations(
			array(
				'vi' => $page_only_vi,
				'en' => $page_draft_en,
			)
		);
	}
	$st_draft = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( empty( $st_draft['show'] ) && \Trans\EnNav::STATUS_DRAFT === ( $st_draft['status'] ?? '' ), 'cta_hide_draft_en' );
	wp_update_post( array( 'ID' => $page_draft_en, 'post_status' => 'publish' ) );
	$st_pub = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( ! empty( $st_pub['show'] ) && '' !== (string) $st_pub['en_url'], 'cta_show_after_publish' );
	wp_update_post( array( 'ID' => $page_draft_en, 'post_status' => 'draft' ) );
	$st_back = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( empty( $st_back['show'] ), 'cta_hide_after_draft_again' );
	wp_update_post( array( 'ID' => $page_draft_en, 'post_status' => 'publish' ) );
	$st_re = \Trans\ThemeChromeLabels::cta_status( 1 );
	$assert( ! empty( $st_re['show'] ), 'cta_show_after_republish' );

	// VI không đổi nhãn/URL khi lang=vi.
	$switch_lang( $vi_lang );
	$actual_vi_link = (string) get_theme_mod( 'header_button_1_link' );
	if ( $only_vi_url !== $actual_vi_link ) { echo 'cta_vi_expected=' . $only_vi_url . ' actual=' . $actual_vi_link . PHP_EOL; }
	$assert( $only_vi_url === $actual_vi_link, 'cta_vi_link_unchanged' );
	$assert( $vi_btn === (string) get_theme_mod( 'header_button_1' ), 'cta_vi_label_still' );

	$pll->curlang = $prev_l;
	if ( null === $prev_strings ) { unset( $GLOBALS['l10n']['pll_string'] ); } else { $GLOBALS['l10n']['pll_string'] = $prev_strings; }
}

// Caption shortcode trong chrome runner (Fake + apostrophe).
$cap = \Trans\ClassicHtml::translate(
	'[caption id="attachment_99" align="aligncenter" width="800"]<img class="size-full wp-image-99" src="https://example.com/c.jpg" alt="a" width="800" height="400" /> Chú ảnh[/caption]',
	array( \Trans\FakeProvider::class, 'translate' )
);
$assert( str_contains( $cap, 'id="attachment_99"' ) && str_contains( $cap, 'align="aligncenter"' ) && str_contains( $cap, 'width="800"' ), 'caption_keeps_attrs' );
$assert( str_contains( $cap, 'src="https://example.com/c.jpg"' ) && str_contains( $cap, 'wp-image-99' ), 'caption_keeps_img' );
$assert( str_contains( $cap, 'alt="EN: a"' ), 'caption_translates_img_alt' );
$assert( str_contains( $cap, 'EN: Chú ảnh' ) && str_starts_with( $cap, '[caption ' ) && str_ends_with( $cap, '[/caption]' ), 'caption_translates_body' );
$cap_apos = \Trans\ClassicHtml::translate(
	"[caption id=\"attachment_99\" caption='Chưa']<img src=\"https://example.com/c.jpg\" width=\"100\" />[/caption]",
	static fn( string $t ): string => "Don't skip this"
);
$assert( str_contains( $cap_apos, 'caption="Don\'t skip this"' ), 'caption_apostrophe_attr' );
$assert( str_contains( do_shortcode( $cap_apos ), '<img' ), 'caption_apostrophe_render_img' );

if ( null === $prev_chrome_labels ) {
	delete_option( \Trans\ThemeChromeLabels::OPTION );
} else {
	update_option( \Trans\ThemeChromeLabels::OPTION, $prev_chrome_labels, false );
}
\Trans\ThemeChromeLabels::dismiss_preview();
foreach (
	array(
		'header_button_1'                 => $prev_btn1,
		'header_button_2'                 => $prev_btn2,
		'header_button_1_link'            => $prev_btn1_link,
		'header_button_2_link'            => $prev_btn2_link,
		'header_elements_left'            => $prev_els_left,
		'header_mobile_elements_bottom'   => $prev_els_mobile,
	) as $mod_key => $mod_val
) {
	if ( null === $mod_val || false === $mod_val ) {
		remove_theme_mod( $mod_key );
	} else {
		set_theme_mod( $mod_key, $mod_val );
	}
}

// Restore theme_mod footer.
if ( false === $prev_footer_mod || null === $prev_footer_mod ) {
	remove_theme_mod( 'footer_block' );
} else {
	set_theme_mod( 'footer_block', $prev_footer_mod );
}

// Khôi phục Polylang nav_menus + option Trans (không để /en/ mất gán EN production).
if ( function_exists( 'PLL' ) && isset( PLL()->options ) && method_exists( PLL()->options, 'set' ) ) {
	PLL()->options->set( 'nav_menus', $prev_nav_menus );
	if ( method_exists( PLL()->options, 'save' ) ) {
		PLL()->options->save();
	}
}
if ( null === $prev_menu_maps || false === $prev_menu_maps ) {
	delete_option( \Trans\MenuSync::OPTION );
} else {
	update_option( \Trans\MenuSync::OPTION, $prev_menu_maps, false );
}
if ( null === $prev_footer_opt || false === $prev_footer_opt ) {
	delete_option( \Trans\FooterSync::OPTION );
} else {
	update_option( \Trans\FooterSync::OPTION, $prev_footer_opt, false );
}

foreach ( $track_posts as $pid ) {
	wp_delete_post( $pid, true );
}
foreach ( $track_terms as $tid ) {
	$term = get_term( $tid );
	if ( $term && ! is_wp_error( $term ) ) {
		if ( 'nav_menu' === $term->taxonomy ) {
			wp_delete_nav_menu( $tid );
		} else {
			wp_delete_term( $tid, $term->taxonomy );
		}
	}
}

echo 'failures=' . $failures . PHP_EOL;
exit( $failures > 0 ? 1 : 0 );
