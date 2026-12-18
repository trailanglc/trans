<?php
/**
 * Kiểm thử M1 trong WordPress. Chạy bằng WP-CLI, rồi xóa fixture.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/_bootstrap-fake.php';

/**
 * Polylang giả trong tiến trình test. Không ghi option ngôn ngữ của site.
 */
final class Trans_M1_Memory_Map implements \Trans\LanguageMap {

	/** @var array<string, array<int, bool>> */
	public array $languages = array(
		'vi' => array(),
		'en' => array(),
	);

	/** @var array<int, int> */
	public array $links = array();

	public bool $ready = true;

	public function readiness(): array {
		if ( ! $this->ready ) {
			return array(
				'ok'      => false,
				'reasons' => array( 'Polylang test chưa sẵn sàng.' ),
			);
		}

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
		$this->links[ $source_id ]                                 = $target_id;

		return true;
	}
}

$GLOBALS['trans_m1_failures'] = 0;
$GLOBALS['trans_m1_posts']    = array();
$GLOBALS['trans_m1_users']    = array();

/**
 * @param mixed $condition
 */
function trans_m1_assert( $condition, string $name ): void {
	if ( $condition ) {
		echo "ok {$name}\n";
		return;
	}
	++$GLOBALS['trans_m1_failures'];
	echo "FAIL {$name}\n";
}

function trans_m1_cleanup(): void {
	global $trans_m1_posts, $trans_m1_users, $wpdb;

	remove_all_filters( 'trans_language_map' );
	remove_all_filters( 'trans_test_checkpoint' );
	remove_all_filters( 'trans_schedule_queue' );
	wp_clear_scheduled_hook( 'trans_process_queue' );

	$like = '%' . $wpdb->esc_like( 'TRANS_M1_FIXTURE' ) . '%';
	$found = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s OR post_content LIKE %s",
			$like,
			$like
		)
	);
	foreach ( $found as $post_id ) {
		$trans_m1_posts[] = (int) $post_id;
	}

	$trans_m1_posts = array_values( array_unique( array_map( 'intval', $trans_m1_posts ) ) );
	foreach ( $trans_m1_posts as $post_id ) {
		$source = (int) get_post_meta( $post_id, '_trans_source_id', true );
		if ( $source > 0 ) {
			\Trans\Jobs::delete_for_source( $source );
		}
		\Trans\Jobs::delete_for_source( $post_id );
		wp_delete_post( $post_id, true );
	}
	foreach ( $trans_m1_users as $user_id ) {
		if ( $user_id > 1 ) {
			wp_delete_user( (int) $user_id );
		}
	}
}

register_shutdown_function( 'trans_m1_cleanup' );

function trans_m1_fixture( string $suffix, string $content, string $excerpt = 'Đoạn trích' ): int {

	$post_id = wp_insert_post(
		array(
			'post_type'    => 'post',
			'post_status'  => 'draft',
			'post_title'   => 'TRANS_M1_FIXTURE ' . $suffix,
			'post_excerpt' => $excerpt,
			'post_content' => $content,
			'post_author'  => 1,
		),
		true
	);
	if ( is_wp_error( $post_id ) ) {
		throw new RuntimeException( $post_id->get_error_message() );
	}
	$GLOBALS['trans_m1_posts'][] = (int) $post_id;

	return (int) $post_id;
}

$html = '<p>Xin chào <strong>bạn</strong></p><img src="https://example.com/a.jpg" alt="ảnh" class="x" /><a href="https://example.com/path?q=1">Xem</a>[caption id="1" align="aligncenter" width="800"]<img src="https://example.com/a.jpg" alt="ảnh" class="x" /> Giữ nguyên[/caption]<figure><figcaption>Chú HTML</figcaption></figure><script>alert(1)</script>';
$translated = \Trans\ClassicHtml::translate( $html, array( \Trans\FakeProvider::class, 'translate' ) );
trans_m1_assert( str_contains( $translated, '<img src="https://example.com/a.jpg" alt="EN: ảnh" class="x" />' ), 'dịch alt ảnh, giữ src/class' );
trans_m1_assert( str_contains( $translated, '[caption id="1" align="aligncenter" width="800"]' ) && str_contains( $translated, '[/caption]' ), 'giữ cấu trúc shortcode caption' );
trans_m1_assert( str_contains( $translated, 'EN: Giữ nguyên' ), 'dịch chữ thân [caption]' );
trans_m1_assert( str_contains( $translated, '<figcaption>EN: Chú HTML</figcaption>' ), 'dịch figcaption HTML' );
trans_m1_assert( str_contains( $translated, '<script>alert(1)</script>' ), 'giữ script' );
trans_m1_assert( str_contains( $translated, 'href="https://example.com/path?q=1"' ), 'giữ URL trong thuộc tính' );
trans_m1_assert( str_contains( $translated, 'EN: Xin chào' ) && str_contains( $translated, 'EN: bạn' ) && str_contains( $translated, '>EN: Xem<' ), 'dịch node văn bản' );
trans_m1_assert( \Trans\ClassicHtml::translate( 'Xin chào', array( \Trans\FakeProvider::class, 'translate' ) ) === \Trans\FakeProvider::translate( 'Xin chào' ), 'provider giả lập xác định' );

$caption_attr = \Trans\ClassicHtml::translate(
	'[caption id="attachment_9" caption="Chú attr"]<img src="https://example.com/b.jpg" width="100" /> Thân chú[/caption]',
	array( \Trans\FakeProvider::class, 'translate' )
);
trans_m1_assert(
	str_contains( $caption_attr, 'id="attachment_9"' )
	&& str_contains( $caption_attr, 'caption="EN: Chú attr"' )
	&& str_contains( $caption_attr, 'src="https://example.com/b.jpg"' )
	&& str_contains( $caption_attr, 'EN: Thân chú' )
	&& str_starts_with( $caption_attr, '[caption ' )
	&& str_ends_with( $caption_attr, '[/caption]' ),
	'dịch caption= và thân, giữ id/img'
);

$apostrophe_src = "[caption id=\"attachment_9\" width=\"100\" caption='Chưa']<img src=\"https://example.com/b.jpg\" width=\"100\" height=\"50\" />[/caption]";
$apostrophe_map = array();
$ref_plan       = new ReflectionClass( \Trans\Segments::class );
$plan_m         = $ref_plan->getMethod( 'plan' );
$plan_m->setAccessible( true );
foreach ( $plan_m->invoke( null, $apostrophe_src, 'content' )['segments'] as $seg ) {
	$apostrophe_map[ $seg['id'] ] = "Don't skip this";
}
$apostrophe_out = \Trans\Segments::apply( $apostrophe_src, 'content', $apostrophe_map );
trans_m1_assert( ! empty( $apostrophe_out['ok'] ), 'caption apostrophe apply ok' );
trans_m1_assert(
	str_contains( (string) $apostrophe_out['text'], 'caption="Don\'t skip this"' )
	&& preg_match( '/^\[caption([^\]]*)\]/s', (string) $apostrophe_out['text'], $cap_m )
	&& is_array( shortcode_parse_atts( $cap_m[1] ) )
	&& "Don't skip this" === (string) ( shortcode_parse_atts( $cap_m[1] )['caption'] ?? '' ),
	'caption attr quote an toàn với apostrophe'
);
$apostrophe_html = do_shortcode( (string) $apostrophe_out['text'] );
trans_m1_assert(
	str_contains( $apostrophe_html, '<img' )
	&& str_contains( html_entity_decode( wp_strip_all_tags( $apostrophe_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), "Don't skip this" ),
	'caption apostrophe render WP đúng chữ + ảnh'
);

$specials = array(
	'He said "hello"'     => 'double_quote',
	'Mix \'and\' "quotes"' => 'mixed_quotes',
	'A & B'               => 'ampersand',
	'Has [brackets] here' => 'brackets',
);
foreach ( $specials as $en_text => $label ) {
	$map = array();
	foreach ( $plan_m->invoke( null, $apostrophe_src, 'content' )['segments'] as $seg ) {
		$map[ $seg['id'] ] = $en_text;
	}
	$out = \Trans\Segments::apply( $apostrophe_src, 'content', $map );
	trans_m1_assert( ! empty( $out['ok'] ) && preg_match( '/^\[caption([^\]]*)\]/s', (string) $out['text'], $sm ), 'caption special plan ' . $label );
	$atts = shortcode_parse_atts( $sm[1] );
	$cap  = is_array( $atts ) ? html_entity_decode( (string) ( $atts['caption'] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
	$vis  = html_entity_decode( wp_strip_all_tags( do_shortcode( (string) $out['text'] ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	trans_m1_assert(
		$en_text === $cap && str_contains( $vis, $en_text ) && str_contains( do_shortcode( (string) $out['text'] ), '<img' ),
		'caption special render ' . $label
	);
}

$fake_apos = \Trans\ClassicHtml::translate(
	"[caption id=\"1\" caption='Chưa']<img src=\"https://example.com/c.jpg\" /> Chưa[/caption]",
	static fn( string $t ): string => "Don't skip this"
);
trans_m1_assert(
	str_contains( $fake_apos, 'caption="Don\'t skip this"' )
	&& str_contains( do_shortcode( $fake_apos ), '<img' )
	&& str_contains( html_entity_decode( wp_strip_all_tags( do_shortcode( $fake_apos ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), "Don't skip this" ),
	'Fake/local caption apostrophe an toàn'
);

$sample = get_post( trans_m1_fixture( 'hash', '<p>Một</p>' ) );
$again  = get_post( (int) $sample->ID );
trans_m1_assert( $sample instanceof WP_Post && $again instanceof WP_Post && \Trans\Fingerprint::of_post( $sample ) === \Trans\Fingerprint::of_post( $again ), 'fingerprint ổn định' );
wp_update_post(
	array(
		'ID'         => (int) $sample->ID,
		'post_title' => 'TRANS_M1_FIXTURE hash đổi',
	)
);
$changed = get_post( (int) $sample->ID );
trans_m1_assert( $changed instanceof WP_Post && \Trans\Fingerprint::of_post( $sample ) !== \Trans\Fingerprint::of_post( $changed ), 'fingerprint đổi khi sửa tiêu đề' );

$nonce = wp_create_nonce( 'trans_enqueue_' . (int) $sample->ID );
trans_m1_assert( false !== wp_verify_nonce( $nonce, 'trans_enqueue_' . (int) $sample->ID ), 'nonce hợp lệ được chấp nhận' );
trans_m1_assert( false === wp_verify_nonce( 'khong-dung', 'trans_enqueue_' . (int) $sample->ID ), 'nonce sai bị từ chối' );
wp_set_current_user( 1 );
$row = \Trans\PostAction::row( array(), $sample );
trans_m1_assert( isset( $row['trans'] ) && str_contains( $row['trans'], '_wpnonce=' ) && str_contains( $row['trans'], 'admin-post.php' ), 'nút danh sách gắn nonce' );

global $wpdb;

$permalink_before = (string) get_option( 'permalink_structure' );
$front_before     = (string) get_option( 'show_on_front' );
$real_id = trans_m1_fixture( 'untouched', '<p>Nội dung đối chứng không được dịch.</p>' );
pll_set_post_language( $real_id, 'vi' );
$real = get_post( $real_id );
trans_m1_assert( $real instanceof WP_Post, 'tạo bài đối chứng độc lập' );
if ( $real instanceof WP_Post ) {
	$content_before = (string) $real->post_content;
	$targets_before = \Trans\Jobs::count_for_source( $real_id );
	$readiness = ( new \Trans\PolylangLanguageMap() )->readiness();
	trans_m1_assert( ! empty( $readiness['ok'] ), 'Polylang đang chạy và đã có slug vi, en' );
	trans_m1_assert( 'vi' === pll_get_post_language( $real_id, 'slug' ), 'bài đối chứng là nguồn tiếng Việt' );
	$real_after = get_post( $real_id );
	trans_m1_assert( $real_after instanceof WP_Post && $content_before === (string) $real_after->post_content, 'bài đối chứng không bị sửa' );
	trans_m1_assert( \Trans\Jobs::count_for_source( $real_id ) === $targets_before, 'không tạo target cho bài đối chứng' );
}
$foreign = trans_m1_fixture( 'notvi', '<p>Nhãn khác</p>' );
pll_set_post_language( $foreign, 'en' );
$blocked = \Trans\Enqueue::attempt( $foreign, 1 );
trans_m1_assert( 'wrong_language' === $blocked['code'], 'bài không phải vi thì không nhận job' );
trans_m1_assert( 0 === \Trans\Jobs::count_for_source( $foreign ), 'không tạo target cho bài không phải vi' );

$subscriber = wp_insert_user(
	array(
		'user_login' => 'trans_m1_subscriber',
		'user_pass'  => wp_generate_password( 24 ),
		'user_email' => 'trans-m1-subscriber@example.com',
		'role'       => 'subscriber',
	)
);
if ( is_wp_error( $subscriber ) ) {
	$existing = get_user_by( 'login', 'trans_m1_subscriber' );
	$subscriber = $existing instanceof WP_User ? (int) $existing->ID : 0;
}
if ( is_int( $subscriber ) || ( is_string( $subscriber ) && ctype_digit( $subscriber ) ) ) {
	$subscriber = (int) $subscriber;
}
if ( $subscriber > 0 ) {
	$GLOBALS['trans_m1_users'][] = $subscriber;
	$denied = \Trans\Enqueue::attempt( (int) $sample->ID, $subscriber );
	trans_m1_assert( 'forbidden' === $denied['code'], 'subscriber không được xếp job' );
}

$map = new Trans_M1_Memory_Map();
add_filter(
	'trans_language_map',
	static function () use ( $map ) {
		return $map;
	}
);
add_filter( 'trans_schedule_queue', '__return_false' );

$source_id = trans_m1_fixture( 'happy', $html, 'Tóm tắt tiếng Việt' );
$map->languages['vi'][ $source_id ] = true;
$queued = \Trans\Enqueue::attempt( $source_id, 1 );
trans_m1_assert( 'queued' === $queued['code'] && $queued['job_id'] > 0, 'admin xếp được job khi test bật provider và ngôn ngữ' );
$first_claim = \Trans\Jobs::claim();
$second_claim = \Trans\Jobs::claim();
trans_m1_assert( is_array( $first_claim ) && null === $second_claim, 'hai worker không claim cùng một job' );
\Trans\Jobs::expire_lease( (int) $first_claim['id'] );
trans_m1_assert( ! \Trans\Jobs::renew_claim( (int) $first_claim['id'], $first_claim['claim_token'] ), 'lease hết hạn không thể gia hạn lại' );
trans_m1_assert( ! \Trans\Jobs::finish( $first_claim, \Trans\Jobs::COMPLETED, 'unexpected' ), 'lease hết hạn không thể báo thành công' );
$worked = \Trans\Worker::run( 1 );
trans_m1_assert( isset( $worked[0]['code'] ) && 'draft_created' === $worked[0]['code'], 'worker tạo nháp' );
$draft_id = (int) ( $map->links[ $source_id ] ?? 0 );
$draft    = get_post( $draft_id );
$GLOBALS['trans_m1_posts'][] = $draft_id;
trans_m1_assert( $draft instanceof WP_Post && 'draft' === $draft->post_status, 'bản Anh là nháp' );
trans_m1_assert( $draft instanceof WP_Post && str_starts_with( (string) $draft->post_title, 'EN: ' ), 'tiêu đề đi qua provider giả lập' );
$fake_usage = get_post_meta( $draft_id, '_trans_usage', true );
trans_m1_assert( is_array( $fake_usage ) && 0 === (int) $fake_usage['http_requests'], 'dấu EN: của provider giả lập không tính là request HTTP' );
trans_m1_assert( $draft instanceof WP_Post && str_starts_with( (string) $draft->post_excerpt, 'EN: ' ), 'excerpt đi qua provider giả lập' );
trans_m1_assert(
	$draft instanceof WP_Post
	&& str_contains( (string) $draft->post_content, '<img src="https://example.com/a.jpg" alt="EN: ảnh" class="x" />' )
	&& str_contains( (string) $draft->post_content, '[caption id="1" align="aligncenter" width="800"]' )
	&& str_contains( (string) $draft->post_content, 'EN: Giữ nguyên' )
	&& str_contains( (string) $draft->post_content, '[/caption]' )
	&& str_contains( (string) $draft->post_content, '<figcaption>EN: Chú HTML</figcaption>' )
	&& ! str_contains( (string) $draft->post_content, '<!--trans-run:' ),
	'nháp giữ cấu trúc caption/figcaption, dịch chữ + alt, gỡ dấu phiên'
);
trans_m1_assert( $draft_id > 0 && current_user_can( 'edit_post', $draft_id ), 'admin sửa được nháp trong editor' );
$again_enqueue = \Trans\Enqueue::attempt( $source_id, 1 );
trans_m1_assert( 'linked' === $again_enqueue['code'] && $again_enqueue['target_post_id'] === $draft_id, 'lần bấm thứ hai trả bản đã có' );
echo 'fixture_source=' . $source_id . ' fixture_draft=' . $draft_id . "\n";

$stale_id = trans_m1_fixture( 'stale', '<p>Nội dung cũ</p>' );
$map->languages['vi'][ $stale_id ] = true;
$stale_queue = \Trans\Enqueue::attempt( $stale_id, 1 );
wp_update_post(
	array(
		'ID'         => $stale_id,
		'post_title' => 'TRANS_M1_FIXTURE stale đã đổi',
	)
);
$stale_work = \Trans\Worker::run( 1 );
$stale_job  = \Trans\Jobs::job( (int) $stale_queue['job_id'] );
trans_m1_assert( isset( $stale_work[0]['code'] ) && 'source_changed' === $stale_work[0]['code'] && is_array( $stale_job ) && \Trans\Jobs::STALE === $stale_job['status'], 'nguồn đổi thì job quá hạn' );
trans_m1_assert( ! isset( $map->links[ $stale_id ] ), 'job quá hạn không tạo bản Anh' );

$interrupt_id = trans_m1_fixture( 'interrupt', $html );
$map->languages['vi'][ $interrupt_id ] = true;
$interrupt_queue = \Trans\Enqueue::attempt( $interrupt_id, 1 );
add_filter(
	'trans_test_checkpoint',
	static function ( $action, $name ) {
		if ( 'after_insert' === $name ) {
			return 'abort';
		}
		return $action;
	},
	10,
	2
);
$interrupted = \Trans\Worker::run( 1 );
remove_all_filters( 'trans_test_checkpoint' );
$partial_ids = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
		'_trans_source_id',
		(string) $interrupt_id
	)
);
trans_m1_assert( isset( $interrupted[0]['status'] ) && 'interrupted' === $interrupted[0]['status'] && 1 === count( $partial_ids ), 'gián đoạn sau lúc tạo nháp chỉ để lại một bài' );
\Trans\Jobs::expire_lease( (int) $interrupt_queue['job_id'] );
$resumed = \Trans\Worker::run( 1 );
$resumed_ids = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
		'_trans_source_id',
		(string) $interrupt_id
	)
);
trans_m1_assert( isset( $resumed[0]['code'] ) && 'draft_created' === $resumed[0]['code'] && 1 === count( $resumed_ids ), 'chạy lại dùng nháp cũ, không tạo bài thứ hai' );
$resumed_draft = isset( $map->links[ $interrupt_id ] ) ? get_post( (int) $map->links[ $interrupt_id ] ) : null;
$GLOBALS['trans_m1_posts'][] = (int) ( $map->links[ $interrupt_id ] ?? 0 );
trans_m1_assert( $resumed_draft instanceof WP_Post && ! str_contains( (string) $resumed_draft->post_content, '<!--trans-run:' ), 'nháp phục hồi đã bỏ dấu phiên và được liên kết' );
echo 'fixture_interrupt_source=' . $interrupt_id . ' fixture_interrupt_draft=' . (int) ( $map->links[ $interrupt_id ] ?? 0 ) . "\n";

// Crash immediately after Polylang link: resume creation, never create a fresh proposal.
$linked_source = trans_m1_fixture( 'after-link-crash', '<p>Đã liên kết</p>' );
$map->languages['vi'][ $linked_source ] = true;
$linked_queue = \Trans\Enqueue::attempt( $linked_source, 1 );
add_filter( 'trans_test_checkpoint', static fn( $action, $name ) => 'after_link' === $name ? 'abort' : $action, 10, 2 );
$after_link = \Trans\Worker::run_job( (int) $linked_queue['job_id'] );
remove_all_filters( 'trans_test_checkpoint' );
$linked_draft = (int) ( $map->links[ $linked_source ] ?? 0 );
$GLOBALS['trans_m1_posts'][] = $linked_draft;
\Trans\Jobs::expire_lease( (int) $linked_queue['job_id'] );
$after_link_resumed = \Trans\Worker::run_job( (int) $linked_queue['job_id'] );
trans_m1_assert( 'interrupted' === $after_link['status'] && $linked_draft > 0, 'crash sau khi Polylang đã liên kết' );
trans_m1_assert( 'draft_created' === $after_link_resumed['code'] && $linked_draft === (int) $map->links[$linked_source] && ! \Trans\Proposals::for_job( (int) $linked_queue['job_id'] ), 'resume after_link không gọi luồng proposal' );
$limit_source = trans_m1_fixture( 'recovery-limit', '<p>Giới hạn phục hồi</p>' );
$map->languages['vi'][ $limit_source ] = true;
$limit_queue = \Trans\Enqueue::attempt( $limit_source, 1 );
for ( $i = 0; $i <= \Trans\Jobs::MAX_AUTO_RETRIES; ++$i ) {
	$claim = \Trans\Jobs::claim_id( (int) $limit_queue['job_id'] );
	trans_m1_assert( is_array( $claim ), 'claim mô phỏng crash ' . $i );
	\Trans\Jobs::expire_lease( (int) $limit_queue['job_id'] );
}
$limited = \Trans\Worker::run_job( (int) $limit_queue['job_id'] );
trans_m1_assert( 'recovery_limit' === $limited['code'] && ! isset( $map->links[ $limit_source ] ), 'crash liên tục bị giới hạn, không tạo nháp' );

$conflict_id = trans_m1_fixture( 'conflict', '<p>Xung đột</p>' );
$decoy_id    = trans_m1_fixture( 'decoy', '<p>Bài khác</p>' );
$map->languages['vi'][ $conflict_id ] = true;
\Trans\Enqueue::attempt( $conflict_id, 1 );
add_filter(
	'trans_test_checkpoint',
	static function ( $action, $name ) use ( $map, $conflict_id, $decoy_id ) {
		if ( 'after_insert' === $name ) {
			$map->links[ $conflict_id ] = $decoy_id;
		}
		return $action;
	},
	10,
	2
);
$conflict = \Trans\Worker::run( 1 );
remove_all_filters( 'trans_test_checkpoint' );
$conflict_drafts = $wpdb->get_col(
	$wpdb->prepare(
		"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s",
		'_trans_source_id',
		(string) $conflict_id
	)
);
trans_m1_assert( isset( $conflict[0]['code'] ) && 'mapping_changed' === $conflict[0]['code'] && 1 === count( $conflict_drafts ), 'mapping đổi trong lúc chạy thì báo xung đột và không tạo thêm bài' );

remove_all_filters( 'trans_language_map' );
$default_before = function_exists( 'pll_default_language' ) ? (string) pll_default_language( 'slug' ) : '';
$poly_source    = trans_m1_fixture( 'polylang', $html, 'Tóm tắt Polylang' );
pll_set_post_language( $poly_source, 'vi' );
$poly_queue = \Trans\Enqueue::attempt( $poly_source, 1 );
$poly_work  = \Trans\Worker::run( 1 );
$poly_draft = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $poly_source, 'en' ) : 0;
if ( $poly_draft > 0 ) {
	$GLOBALS['trans_m1_posts'][] = $poly_draft;
}
$poly_post = get_post( $poly_draft );
trans_m1_assert( 'queued' === $poly_queue['code'], 'bài fixture tiếng Việt được xếp hàng qua Polylang thật' );
trans_m1_assert( isset( $poly_work[0]['code'] ) && 'draft_created' === $poly_work[0]['code'], 'worker tạo nháp với Polylang thật' );
trans_m1_assert( $poly_post instanceof WP_Post && 'draft' === $poly_post->post_status && str_starts_with( (string) $poly_post->post_title, 'EN: ' ), 'nháp Polylang mở được như bài draft' );
trans_m1_assert( function_exists( 'pll_get_post_language' ) && 'vi' === pll_get_post_language( $poly_source, 'slug' ) && 'en' === pll_get_post_language( $poly_draft, 'slug' ), 'bài nguồn giữ vi và nháp được gán en' );
trans_m1_assert( (string) pll_default_language( 'slug' ) === $default_before, 'ngôn ngữ mặc định của site không đổi' );
$poly_again = \Trans\Enqueue::attempt( $poly_source, 1 );
trans_m1_assert( 'linked' === $poly_again['code'] && $poly_again['target_post_id'] === $poly_draft, 'lần enqueue sau trả đúng bản Anh đã liên kết' );
echo 'fixture_polylang_source=' . $poly_source . ' fixture_polylang_draft=' . $poly_draft . "\n";

trans_m1_assert( (string) get_option( 'permalink_structure' ) === $permalink_before, 'permalink không đổi' );
trans_m1_assert( (string) get_option( 'show_on_front' ) === $front_before, 'trang chủ tĩnh không đổi' );
$indexes = $wpdb->get_results( 'SHOW INDEX FROM ' . \Trans\Schema::targets_table(), ARRAY_A );
$unique  = false;
foreach ( $indexes as $index ) {
	if ( 'object_source_lang' === $index['Key_name'] && '0' === (string) $index['Non_unique'] ) {
		$unique = true;
	}
}
trans_m1_assert( $unique && (int) get_option( \Trans\Schema::OPTION ) >= 1, 'migration có khóa duy nhất target' );

trans_m1_cleanup();
echo 'failures=' . (int) $GLOBALS['trans_m1_failures'] . "\n";
exit( (int) $GLOBALS['trans_m1_failures'] > 0 ? 1 : 0 );
