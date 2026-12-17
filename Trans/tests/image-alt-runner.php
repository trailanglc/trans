<?php
/**
 * Nghiệm thu dịch alt ảnh VI→EN (FakeProvider): inline, caption, featured, Flatsome.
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

$track = array();
$track_id = static function ( int $id ) use ( &$track ): int {
	if ( $id > 0 ) {
		$track[] = $id;
	}

	return $id;
};

register_shutdown_function(
	static function () use ( &$track ): void {
		foreach ( array_reverse( array_unique( $track ) ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
		\Trans\SegmentCache::purge_written();
	}
);

$admin = get_user_by( 'login', 'admin' );
$user_id = $admin instanceof WP_User ? (int) $admin->ID : 1;
wp_set_current_user( $user_id );

remove_all_filters( 'trans_schedule_queue' );
add_filter( 'trans_schedule_queue', '__return_false' );

\Trans\Schema::migrate();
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

// --- Unit: Segments tách/escape alt ---
$ref  = new ReflectionClass( \Trans\Segments::class );
$plan = $ref->getMethod( 'plan' );
$plan->setAccessible( true );

$inline = '<p>Chào</p><img class="wp-image-1 size-full" src="https://example.com/a.jpg" srcset="https://example.com/a.jpg 1x" alt="ảnh demo" width="300" height="200" />';
$planned = $plan->invoke( null, $inline, 'content' );
$alt_segs = array_values(
	array_filter(
		$planned['segments'],
		static fn( array $s ): bool => 'img_alt' === ( $s['context'] ?? '' )
	)
);
$assert( 1 === count( $alt_segs ) && 'ảnh demo' === $alt_segs[0]['text'], 'segments_img_alt_extracted' );
$map = array();
foreach ( $planned['segments'] as $seg ) {
	$map[ $seg['id'] ] = 'img_alt' === ( $seg['context'] ?? '' ) ? 'EN photo' : ( 'EN: ' . $seg['text'] );
}
$applied = \Trans\Segments::apply( $inline, 'content', $map );
$assert( ! empty( $applied['ok'] ), 'segments_img_alt_apply_ok' );
$assert(
	str_contains( (string) $applied['text'], 'alt="EN photo"' )
	&& str_contains( (string) $applied['text'], 'src="https://example.com/a.jpg"' )
	&& str_contains( (string) $applied['text'], 'srcset="https://example.com/a.jpg 1x"' )
	&& str_contains( (string) $applied['text'], 'wp-image-1' )
	&& str_contains( (string) $applied['text'], 'width="300"' ),
	'segments_img_alt_keeps_attrs'
);

$empty_img = '<img src="https://example.com/e.jpg" alt="" class="deco" />';
$assert(
	$empty_img === \Trans\ClassicHtml::translate( $empty_img, array( \Trans\FakeProvider::class, 'translate' ) ),
	'empty_alt_kept'
);

$special = '<img src="https://example.com/s.jpg" alt="A & B &quot;quote&quot;" />';
$special_out = \Trans\ClassicHtml::translate( $special, static fn( string $t ): string => 'Say "hi" & bye' );
$assert(
	str_contains( $special_out, 'alt="Say &quot;hi&quot; &amp; bye"' )
	&& str_contains( $special_out, 'src="https://example.com/s.jpg"' ),
	'alt_escapes_quote_and_amp'
);

$caption_src = '[caption id="attachment_9" align="aligncenter" width="100"]'
	. '<img class="wp-image-9" src="https://example.com/c.jpg" alt="chú ảnh" width="100" height="50" /> Chú đề[/caption]';
$cap_out = \Trans\ClassicHtml::translate( $caption_src, array( \Trans\FakeProvider::class, 'translate' ) );
$assert(
	str_contains( $cap_out, 'alt="EN: chú ảnh"' )
	&& str_contains( $cap_out, 'EN: Chú đề' )
	&& str_contains( $cap_out, 'wp-image-9' )
	&& str_contains( $cap_out, 'src="https://example.com/c.jpg"' ),
	'caption_img_alt_translated'
);
$cap_html = do_shortcode( $cap_out );
$assert( str_contains( $cap_html, 'alt="EN: chú ảnh"' ) && str_contains( $cap_html, '<img' ), 'caption_render_en_alt' );

// --- Fixture attachments + post ---
$png = base64_decode(
	'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
	true
);
$assert( false !== $png && is_string( $png ), 'fixture_png' );

$mk_att = static function ( string $name, string $alt ) use ( $png, $track_id, $assert ): int {
	$upload = wp_upload_bits( $name, null, $png );
	$assert( empty( $upload['error'] ) && ! empty( $upload['file'] ), 'upload_' . $name );
	$att_id = $track_id(
		(int) wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				'post_title'     => $name,
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			(string) $upload['file']
		)
	);
	if ( $att_id > 0 ) {
		require_once ABSPATH . 'wp-admin/includes/image.php';
		wp_update_attachment_metadata( $att_id, wp_generate_attachment_metadata( $att_id, (string) $upload['file'] ) );
		update_post_meta( $att_id, '_wp_attachment_image_alt', $alt );
	}

	return $att_id;
};

$feat_id = $mk_att( 'trans-alt-featured.png', 'Ảnh đại diện VI' );
$flat_id = $mk_att( 'trans-alt-flatsome.png', 'Ảnh Flatsome VI' );
$inline_id = $mk_att( 'trans-alt-inline.png', 'Ảnh inline VI' );
$assert( $feat_id > 0 && $flat_id > 0 && $inline_id > 0, 'attachments_created' );

$nonce   = 'alt-' . gmdate( 'His' ) . '-' . wp_generate_password( 4, false );
$content = '<p>Đoạn mở</p>'
	. '<img class="alignnone size-full wp-image-' . $inline_id . '" src="' . esc_url( (string) wp_get_attachment_url( $inline_id ) ) . '" alt="A &amp; B \'quote\'" width="1" height="1" />'
	. '<img src="https://example.com/deco.png" alt="" class="deco" width="1" height="1" />'
	. '[caption id="attachment_' . $inline_id . '" align="aligncenter" width="1"]'
	. '<img class="wp-image-' . $inline_id . '" src="' . esc_url( (string) wp_get_attachment_url( $inline_id ) ) . '" alt="chú trong caption" width="1" height="1" /> Chú thích VI[/caption]'
	. '[ux_image id="' . $flat_id . '" width="100%"]';

$source_id = $track_id(
	(int) wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'TRANS_ALT_FIXTURE ' . $nonce,
			'post_name'    => 'trans-alt-fixture-' . $nonce,
			'post_content' => $content,
			'post_excerpt' => 'Tóm tắt VI',
			'post_author'  => $user_id,
		),
		true
	)
);
$assert( $source_id > 0, 'source_created' );
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $source_id, 'vi' );
}
set_post_thumbnail( $source_id, $feat_id );

$source = get_post( $source_id );
$assert( $source instanceof WP_Post, 'source_loaded' );

// Media segments collected for featured + flatsome (+ wp-image).
$media = \Trans\ImageAlt::collect_media_segments( $source );
$media_ids = array_values( $media['map'] );
$assert(
	in_array( $feat_id, $media_ids, true ) && in_array( $flat_id, $media_ids, true ),
	'collect_featured_and_flatsome'
);

$map = new class() implements \Trans\LanguageMap {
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

		return function_exists( 'pll_get_post_language' ) ? pll_get_post_language( $post_id, 'slug' ) : null;
	}

	public function translation( int $post_id, string $language ): ?int {
		if ( \Trans\SiteStatus::TARGET_SLUG === $language && isset( $this->links[ $post_id ] ) ) {
			return $this->links[ $post_id ];
		}
		if ( \Trans\SiteStatus::SOURCE_SLUG === $language ) {
			$flip = array_flip( $this->links );
			return isset( $flip[ $post_id ] ) ? (int) $flip[ $post_id ] : null;
		}

		return null;
	}

	public function link( int $source_id, int $target_id ): bool {
		$this->links[ $source_id ] = $target_id;
		$this->languages['en'][ $target_id ] = true;
		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $target_id, \Trans\SiteStatus::TARGET_SLUG );
		}
		if ( function_exists( 'pll_save_post_translations' ) ) {
			pll_save_post_translations(
				array(
					\Trans\SiteStatus::SOURCE_SLUG => $source_id,
					\Trans\SiteStatus::TARGET_SLUG => $target_id,
				)
			);
		}

		return true;
	}
};
$map->languages['vi'][ $source_id ] = true;
add_filter(
	'trans_language_map',
	static function () use ( $map ) {
		return $map;
	}
);

$queued = \Trans\Enqueue::attempt( $source_id, $user_id );
$assert( 'queued' === $queued['code'] && $queued['job_id'] > 0, 'enqueue_ok' );
$worked = \Trans\Worker::run( 1 );
$assert( isset( $worked[0]['code'] ) && 'draft_created' === $worked[0]['code'], 'worker_draft' );
$draft_id = (int) ( $map->links[ $source_id ] ?? 0 );
if ( $draft_id <= 0 ) {
	$latest = \Trans\Jobs::latest_for_source( $source_id );
	$row_id = is_array( $latest ) ? (int) ( $latest['target_row_id'] ?? 0 ) : 0;
	$target = $row_id > 0 ? \Trans\Jobs::target( $row_id ) : null;
	$draft_id = is_array( $target ) ? (int) ( $target['target_id'] ?? 0 ) : 0;
}
if ( $draft_id <= 0 ) {
	$found = get_posts(
		array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_trans_source_id',
			'meta_value'     => $source_id,
		)
	);
	$draft_id = isset( $found[0] ) ? (int) $found[0] : 0;
}
$track_id( $draft_id );
$draft = get_post( $draft_id );
$assert( $draft instanceof WP_Post && 'draft' === $draft->post_status, 'draft_exists' );
$assert( (int) ( $worked[0]['id'] ?? 0 ) === (int) $queued['job_id'], 'worker_ran_our_job' );

$en_content = (string) $draft->post_content;
$assert( str_contains( $en_content, 'alt="EN: A &amp; B \'quote\'"' ) || str_contains( $en_content, 'alt="EN: A &amp; B &#39;quote&#39;"' ), 'inline_alt_escaped_en' );
$assert( str_contains( $en_content, 'alt=""' ) && str_contains( $en_content, 'class="deco"' ), 'decorative_empty_alt' );
$assert( str_contains( $en_content, 'alt="EN: chú trong caption"' ), 'caption_alt_en_in_content' );
$assert( str_contains( $en_content, 'EN: Chú thích VI' ), 'caption_body_en' );
$assert( str_contains( $en_content, '[ux_image id="' . $flat_id . '"' ), 'flatsome_id_unchanged' );
$assert( str_contains( $en_content, 'wp-image-' . $inline_id ), 'inline_media_id_kept' );

// Media Library vẫn VI.
$assert( 'Ảnh đại diện VI' === (string) get_post_meta( $feat_id, '_wp_attachment_image_alt', true ), 'featured_attachment_alt_still_vi' );
$assert( 'Ảnh Flatsome VI' === (string) get_post_meta( $flat_id, '_wp_attachment_image_alt', true ), 'flatsome_attachment_alt_still_vi' );

$stored = get_post_meta( $draft_id, \Trans\ImageAlt::META, true );
$assert( is_array( $stored ), 'en_meta_map_exists' );
$assert(
	isset( $stored[ $feat_id ] ) && str_starts_with( (string) $stored[ $feat_id ], 'EN: ' ),
	'en_meta_featured'
);
$assert(
	isset( $stored[ $flat_id ] ) && str_starts_with( (string) $stored[ $flat_id ], 'EN: ' ),
	'en_meta_flatsome'
);

// Render VI: featured dùng alt Media Library.
$prev_post = $GLOBALS['post'] ?? null;
$GLOBALS['post'] = get_post( $source_id );
setup_postdata( $GLOBALS['post'] );
$vi_feat = wp_get_attachment_image( $feat_id, 'full' );
$assert( str_contains( $vi_feat, 'alt="Ảnh đại diện VI"' ), 'vi_featured_render_vi_alt' );
$vi_flat = wp_get_attachment_image( $flat_id, 'full' );
$assert( str_contains( $vi_flat, 'alt="Ảnh Flatsome VI"' ), 'vi_flatsome_render_vi_alt' );
$vi_html = apply_filters( 'the_content', (string) get_post( $source_id )->post_content );
$assert( str_contains( $vi_html, 'alt="A &amp; B' ) || str_contains( $vi_html, "alt=\"A & B" ), 'vi_inline_keeps_source_alt' );
$assert( str_contains( $vi_html, 'alt=""' ), 'vi_decorative_empty' );

// Render EN: filter gắn alt đã dịch.
$GLOBALS['post'] = get_post( $draft_id );
setup_postdata( $GLOBALS['post'] );
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $draft_id, 'en' );
}
$en_feat = wp_get_attachment_image( $feat_id, 'full' );
$assert( str_contains( $en_feat, 'alt="' . esc_attr( (string) $stored[ $feat_id ] ) . '"' ), 'en_featured_render_en_alt' );
$en_flat = wp_get_attachment_image( $flat_id, 'full' );
$assert( str_contains( $en_flat, 'alt="' . esc_attr( (string) $stored[ $flat_id ] ) . '"' ), 'en_flatsome_render_en_alt' );
$en_html = apply_filters( 'the_content', $en_content );
$assert( str_contains( $en_html, 'alt="EN: chú trong caption"' ), 'en_caption_render_alt' );
$assert( ! str_contains( $en_html, 'alt="chú trong caption"' ), 'en_caption_no_vi_alt' );

wp_reset_postdata();
$GLOBALS['post'] = $prev_post;

echo 'fixture_source=' . $source_id . ' fixture_draft=' . $draft_id
	. ' feat=' . $feat_id . ' flat=' . $flat_id . ' inline=' . $inline_id . PHP_EOL;
echo ( 0 === $failures ? 'PASS image-alt-runner' : 'FAIL image-alt-runner count=' . $failures ) . PHP_EOL;
exit( 0 === $failures ? 0 : 1 );
