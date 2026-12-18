<?php
/**
 * Footer Flatsome theo ngôn ngữ (Theme Options UX Block).
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ưu tiên Flatsome: page `_footer=disabled` → tắt; có `footer_block` → UX Block;
 * không thì template footer. Trans chỉ đổi block theo ngôn ngữ lúc render.
 */
final class FooterSync {

	public const OPTION = 'trans_footer_map';

	/** true khi đang render UX Block footer EN (scoped rewrite). */
	private static bool $rewriting_footer = false;

	public static function register(): void {
		add_filter( 'theme_mod_footer_block', array( self::class, 'filter_footer_block' ), 20 );
		// Flatsome flatsome_get_block_id() gọi pll_get_post không kiểm tra publish → chặn nháp lộ ra guest.
		add_filter( 'pre_do_shortcode_tag', array( self::class, 'guard_block_shortcode' ), 10, 4 );
		add_filter( 'the_content', array( self::class, 'rewrite_footer_en_content' ), 12 );
		add_filter( 'flatsome_render_block', array( self::class, 'rewrite_footer_en_content' ), 12 );
	}

	/**
	 * @return array{
	 *     mode: string,
	 *     theme_ref: string,
	 *     source_block_id: int,
	 *     target_block_id: int,
	 *     target_status: string,
	 *     page_footer_meta: string,
	 *     notes: list<string>
	 * }
	 */
	public static function inspect(): array {
		$theme_ref = (string) get_theme_mod( 'footer_block', '' );
		$notes     = array();
		$mode      = 'unknown';

		if ( '' === $theme_ref || '0' === $theme_ref || 'false' === $theme_ref ) {
			$mode    = 'template_or_widgets';
			$notes[] = __( 'Theme Options không trỏ UX Block footer — Flatsome dùng template/widget. Phần tĩnh cần chỉnh tay.', 'trans' );
		} else {
			$mode = 'ux_block';
		}

		$footer_menu = MenuSync::theme_location_menu( 'footer' );
		if ( $footer_menu > 0 ) {
			$notes[] = __( 'Có Menu chân trang (location footer) — áp dụng luồng menu theo ngôn ngữ riêng.', 'trans' );
		} else {
			$notes[] = __( 'Location Footer Menu đang trống.', 'trans' );
		}

		$source_id = self::resolve_block_id( $theme_ref );
		$target_id = 0;
		$status    = '';
		if ( $source_id > 0 ) {
			$map       = Languages::resolve();
			$linked    = $map->translation( $source_id, SiteStatus::TARGET_SLUG );
			$target_id = null !== $linked ? (int) $linked : 0;
			if ( $target_id > 0 ) {
				$post   = get_post( $target_id );
				$status = $post instanceof \WP_Post ? (string) $post->post_status : '';
			}
		}

		$page_meta = '';
		$front     = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		if ( $front > 0 ) {
			$page_meta = (string) get_post_meta( $front, '_footer', true );
		}

		return array(
			'mode'             => $mode,
			'theme_ref'        => $theme_ref,
			'source_block_id'  => $source_id,
			'target_block_id'  => $target_id,
			'target_status'    => $status,
			'page_footer_meta' => $page_meta,
			'notes'            => $notes,
		);
	}

	/**
	 * Tạo hoặc tái dùng UX Block Anh cho footer Theme Options.
	 *
	 * @return array{ok: bool, code: string, message: string, source_block_id: int, target_block_id: int, job_status: string}
	 */
	public static function create_english( int $user_id ): array {
		$info = self::inspect();
		if ( 'ux_block' !== $info['mode'] ) {
			return array(
				'ok'              => false,
				'code'            => 'not_ux_block',
				'message'         => __( 'Footer hiện không lấy từ UX Block Theme Options.', 'trans' ),
				'source_block_id' => 0,
				'target_block_id' => 0,
				'job_status'      => '',
			);
		}

		$source_id = (int) $info['source_block_id'];
		if ( $source_id <= 0 ) {
			return array(
				'ok'              => false,
				'code'            => 'missing_block',
				'message'         => __( 'Không resolve được UX Block footer từ Theme Options.', 'trans' ),
				'source_block_id' => 0,
				'target_block_id' => 0,
				'job_status'      => '',
			);
		}

		if ( ! self::ensure_source_language( $source_id ) ) {
			return array(
				'ok'              => false,
				'code'            => 'wrong_language',
				'message'         => __( 'Không gán được ngôn ngữ Việt cho UX Block footer.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => 0,
				'job_status'      => '',
			);
		}

		if ( $info['target_block_id'] > 0 ) {
			self::store_map( $source_id, (int) $info['target_block_id'], (string) $info['theme_ref'] );

			return array(
				'ok'              => true,
				'code'            => 'linked',
				'message'         => __( 'Đã có footer tiếng Anh — dùng lại, không tạo trùng.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => (int) $info['target_block_id'],
				'job_status'      => (string) $info['target_status'],
			);
		}

		$result = Enqueue::direct( $source_id, $user_id );
		$target = (int) $result['target_post_id'];
		if ( ! in_array( $result['code'], array( 'draft_created', 'linked' ), true ) || $target <= 0 ) {
			return array(
				'ok'              => false,
				'code'            => $result['code'],
				'message'         => $result['message'] ?: __( 'Không tạo được footer tiếng Anh.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => 0,
				'job_status'      => $result['job_status'],
			);
		}

		self::store_map( $source_id, $target, (string) $info['theme_ref'] );

		return array(
			'ok'              => true,
			'code'            => 'created',
			'message'         => __( 'Đã tạo footer tiếng Anh (nháp). Bấm Xuất bản trên trang này để bản Anh dùng bản Anh — không cần mở UX Builder.', 'trans' ),
			'source_block_id' => $source_id,
			'target_block_id' => $target,
			'job_status'      => 'draft',
		);
	}

	/**
	 * Xuất bản UX Block footer Anh đã tạo (không bắt buộc mở editor/UX Builder).
	 *
	 * @return array{ok: bool, code: string, message: string, source_block_id: int, target_block_id: int, job_status: string}
	 */
	public static function publish_english( int $user_id ): array {
		$info      = self::inspect();
		$source_id = (int) ( $info['source_block_id'] ?? 0 );
		$target_id = (int) ( $info['target_block_id'] ?? 0 );

		if ( 'ux_block' !== ( $info['mode'] ?? '' ) || $source_id <= 0 ) {
			return array(
				'ok'              => false,
				'code'            => 'not_ux_block',
				'message'         => __( 'Footer hiện không lấy từ UX Block Theme Options.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => $target_id,
				'job_status'      => (string) ( $info['target_status'] ?? '' ),
			);
		}

		if ( $target_id <= 0 ) {
			return array(
				'ok'              => false,
				'code'            => 'missing_en',
				'message'         => __( 'Chưa có footer tiếng Anh để xuất bản. Hãy tạo trước.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => 0,
				'job_status'      => '',
			);
		}

		$post = get_post( $target_id );
		if ( ! $post instanceof \WP_Post ) {
			return array(
				'ok'              => false,
				'code'            => 'missing_post',
				'message'         => __( 'Không tìm thấy UX Block footer tiếng Anh.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => $target_id,
				'job_status'      => '',
			);
		}

		if ( 'publish' === $post->post_status ) {
			self::store_map( $source_id, $target_id, (string) ( $info['theme_ref'] ?? '' ) );

			return array(
				'ok'              => true,
				'code'            => 'already_published',
				'message'         => __( 'Footer tiếng Anh đã xuất bản sẵn.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => $target_id,
				'job_status'      => 'publish',
			);
		}

		if ( $user_id <= 0 || ! user_can( $user_id, 'publish_post', $target_id ) ) {
			return array(
				'ok'              => false,
				'code'            => 'forbidden',
				'message'         => __( 'Bạn không có quyền xuất bản UX Block này.', 'trans' ),
				'source_block_id' => $source_id,
				'target_block_id' => $target_id,
				'job_status'      => (string) $post->post_status,
			);
		}

		$updated = wp_update_post(
			array(
				'ID'          => $target_id,
				'post_status' => 'publish',
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return array(
				'ok'              => false,
				'code'            => 'publish_failed',
				'message'         => $updated->get_error_message(),
				'source_block_id' => $source_id,
				'target_block_id' => $target_id,
				'job_status'      => (string) $post->post_status,
			);
		}

		clean_post_cache( $target_id );
		self::store_map( $source_id, $target_id, (string) ( $info['theme_ref'] ?? '' ) );

		return array(
			'ok'              => true,
			'code'            => 'published',
			'message'         => __( 'Đã xuất bản footer tiếng Anh. Khách bản Anh sẽ dùng bản Anh (purge cache nếu có).', 'trans' ),
			'source_block_id' => $source_id,
			'target_block_id' => $target_id,
			'job_status'      => 'publish',
		);
	}

	/**
	 * `/en/` dùng block Anh đã publish; nháp/thiếu → giữ footer Việt. `/` không đổi.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_footer_block( $value ) {
		if ( is_admin() || ! function_exists( 'pll_current_language' ) ) {
			return $value;
		}
		if ( SiteStatus::TARGET_SLUG !== pll_current_language( 'slug' ) ) {
			return $value;
		}
		if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
			return $value;
		}
		$ref = (string) $value;
		if ( '' === $ref || '0' === $ref || 'false' === $ref ) {
			return $value;
		}

		$source_id = self::resolve_block_id( $ref );
		if ( $source_id <= 0 ) {
			return $value;
		}

		$published = self::published_translation_id( $source_id );
		if ( $published <= 0 ) {
			return $value;
		}
		$post = get_post( $published );

		return $post instanceof \WP_Post && '' !== $post->post_name
			? (string) $post->post_name
			: (string) $published;
	}

	/**
	 * Rewrite link nội bộ trong nội dung footer EN (publish). Không đụng footer VI / HTML trang khác.
	 *
	 * @param mixed $content
	 * @return mixed
	 */
	public static function rewrite_footer_en_content( $content ) {
		if ( ! is_string( $content ) || '' === $content || is_admin() ) {
			return $content;
		}
		if ( ! function_exists( 'pll_current_language' ) || SiteStatus::TARGET_SLUG !== pll_current_language( 'slug' ) ) {
			return $content;
		}
		if ( ! self::$rewriting_footer && ! self::is_rendering_footer_en_block() ) {
			return $content;
		}

		$result = EnNav::rewrite_html(
			$content,
			array(
				'strip_missing' => true,
				'hide_cta'      => true,
			)
		);

		return $result['content'];
	}

	/**
	 * Khi bản Anh của UX Block chưa publish: render đúng block nguồn (VI), không để Flatsome/pll_get_post kéo nháp.
	 *
	 * @param false|string $false
	 * @param string       $tag
	 * @param array<string, string>|string $attr
	 * @param array<int, string> $m
	 * @return false|string
	 */
	public static function guard_block_shortcode( $false, string $tag, $attr, $m ) {
		unset( $m );
		if ( false !== $false || 'block' !== $tag || is_admin() ) {
			return $false;
		}
		if ( ! function_exists( 'pll_current_language' ) || ! function_exists( 'PLL' ) ) {
			return $false;
		}
		if ( SiteStatus::TARGET_SLUG !== pll_current_language( 'slug' ) ) {
			return $false;
		}
		if ( ! is_array( $attr ) ) {
			$attr = array();
		}
		$ref = isset( $attr['id'] ) ? (string) $attr['id'] : '';
		if ( '' === $ref ) {
			return $false;
		}

		$source_id = self::resolve_block_id( $ref );
		if ( $source_id <= 0 ) {
			// Có thể ref đã là slug EN — thử lấy post rồi tìm nguồn VI.
			$maybe = get_page_by_path( $ref, OBJECT, 'blocks' );
			if ( ! $maybe instanceof \WP_Post && is_numeric( $ref ) ) {
				$maybe = get_post( (int) $ref );
			}
			if ( $maybe instanceof \WP_Post && 'blocks' === $maybe->post_type ) {
				$map = Languages::resolve();
				$vi  = $map->translation( (int) $maybe->ID, SiteStatus::SOURCE_SLUG );
				if ( null !== $vi ) {
					$source_id = $vi;
				} elseif ( SiteStatus::SOURCE_SLUG === $map->language( (int) $maybe->ID ) ) {
					$source_id = (int) $maybe->ID;
				}
			}
		}
		if ( $source_id <= 0 ) {
			return $false;
		}

		$published = self::published_translation_id( $source_id );
		if ( $published > 0 ) {
			// Footer EN publish: rewrite link trong output block (không đổi block khác).
			if ( self::is_footer_source_block( $source_id ) || self::is_footer_source_block( $published ) ) {
				return self::render_footer_en_block( $published );
			}

			return $false;
		}

		// Bản Anh thiếu hoặc nháp: render block VI trong ngữ cảnh ngôn ngữ nguồn.
		if ( ! function_exists( 'block_shortcode' ) ) {
			return $false;
		}
		$pll  = PLL();
		$prev = $pll->curlang ?? null;
		$vi   = $pll->model->get_language( SiteStatus::SOURCE_SLUG );
		if ( false === $vi || null === $vi ) {
			return $false;
		}

		// Render trực tiếp post nguồn — không gọi lại shortcode (tránh pll_get_post / đệ quy filter).
		$source_post = get_post( $source_id );
		if ( ! $source_post instanceof \WP_Post || 'blocks' !== $source_post->post_type ) {
			return $false;
		}
		$html = (string) $source_post->post_content;
		if ( '' === $html ) {
			return $false;
		}

		$pll->curlang = $vi;
		try {
			return do_shortcode( $html );
		} finally {
			$pll->curlang = $prev;
		}
	}

	/**
	 * @return string|false
	 */
	private static function render_footer_en_block( int $published_id ) {
		$en_post = get_post( $published_id );
		if ( ! $en_post instanceof \WP_Post || 'blocks' !== $en_post->post_type || '' === (string) $en_post->post_content ) {
			return false;
		}
		if ( self::$rewriting_footer ) {
			return false;
		}
		self::$rewriting_footer = true;
		try {
			$html   = do_shortcode( (string) $en_post->post_content );
			$result = EnNav::rewrite_html(
				is_string( $html ) ? $html : (string) $en_post->post_content,
				array(
					'strip_missing' => true,
					'hide_cta'      => true,
				)
			);

			return $result['content'];
		} finally {
			self::$rewriting_footer = false;
		}
	}

	private static function is_footer_source_block( int $block_id ): bool {
		if ( $block_id <= 0 ) {
			return false;
		}
		$info = self::inspect();
		if ( 'ux_block' !== $info['mode'] ) {
			return false;
		}
		if ( (int) $info['source_block_id'] === $block_id || (int) $info['target_block_id'] === $block_id ) {
			return true;
		}
		$map = Languages::resolve();
		$vi  = $map->translation( $block_id, SiteStatus::SOURCE_SLUG );
		if ( null !== $vi && (int) $info['source_block_id'] === (int) $vi ) {
			return true;
		}
		$en = $map->translation( $block_id, SiteStatus::TARGET_SLUG );

		return null !== $en && (int) $info['target_block_id'] === (int) $en;
	}

	private static function is_rendering_footer_en_block(): bool {
		if ( self::$rewriting_footer ) {
			return true;
		}
		// Flatsome đôi khi gọi the_content trên block hiện tại.
		$post = get_post();
		if ( ! $post instanceof \WP_Post || 'blocks' !== $post->post_type ) {
			return false;
		}
		$map = Languages::resolve();
		$info = self::inspect();
		$target = (int) $info['target_block_id'];
		if ( $target > 0 && (int) $post->ID === $target && 'publish' === $post->post_status ) {
			return true;
		}
		$vi = $map->translation( (int) $post->ID, SiteStatus::SOURCE_SLUG );
		if ( null !== $vi && (int) $info['source_block_id'] === (int) $vi ) {
			return 'publish' === $post->post_status;
		}

		return false;
	}

	private static function published_translation_id( int $source_id ): int {
		$map  = Languages::resolve();
		$lang = $map->language( $source_id );
		// Ref đã là block EN.
		if ( SiteStatus::TARGET_SLUG === $lang ) {
			$post = get_post( $source_id );

			return $post instanceof \WP_Post && 'publish' === $post->post_status ? (int) $post->ID : 0;
		}
		$linked = $map->translation( $source_id, SiteStatus::TARGET_SLUG );
		if ( null === $linked ) {
			return 0;
		}
		$post = get_post( $linked );

		return $post instanceof \WP_Post && 'publish' === $post->post_status ? (int) $post->ID : 0;
	}

	public static function resolve_block_id( string $ref ): int {
		$ref = trim( $ref );
		if ( '' === $ref || '0' === $ref || 'false' === $ref ) {
			return 0;
		}
		if ( is_numeric( $ref ) ) {
			$post = get_post( (int) $ref );

			return $post instanceof \WP_Post && 'blocks' === $post->post_type ? (int) $post->ID : 0;
		}
		$found = get_page_by_path( $ref, OBJECT, 'blocks' );

		return $found instanceof \WP_Post ? (int) $found->ID : 0;
	}

	private static function ensure_source_language( int $block_id ): bool {
		$map = Languages::resolve();
		$lang = $map->language( $block_id );
		if ( SiteStatus::SOURCE_SLUG === $lang ) {
			return true;
		}
		if ( null !== $lang && '' !== $lang ) {
			return false;
		}
		if ( ! function_exists( 'pll_set_post_language' ) ) {
			return false;
		}
		pll_set_post_language( $block_id, SiteStatus::SOURCE_SLUG );

		return SiteStatus::SOURCE_SLUG === $map->language( $block_id );
	}

	private static function store_map( int $source_id, int $target_id, string $theme_ref ): void {
		update_option(
			self::OPTION,
			array(
				'source_block_id' => $source_id,
				'target_block_id' => $target_id,
				'theme_ref'       => $theme_ref,
				'updated_at'      => gmdate( 'c' ),
			),
			false
		);
	}
}
