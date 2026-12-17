<?php
/**
 * Term, trang cha, UX Block và link nội bộ sau khi có nháp Anh.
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
 * Ánh xạ quan hệ phụ thuộc. Không publish. Phát hiện vòng block.
 */
final class Relations {

	/** @var list<int> */
	private static array $block_stack = array();

	/**
	 * @return array{warnings: list<string>, pending_links: list<string>}
	 */
	public static function apply_after_draft( \WP_Post $source, int $draft_id, string $run_token ): array {
		$warnings = array();
		$pending  = array();

		self::copy_thumbnail( $source, $draft_id );
		$warnings = array_merge( $warnings, self::map_terms( $source, $draft_id ) );
		$warnings = array_merge( $warnings, self::map_parent( $source, $draft_id ) );

		$draft = get_post( $draft_id );
		if ( ! $draft instanceof \WP_Post ) {
			return array(
				'warnings'      => $warnings,
				'pending_links' => $pending,
			);
		}

		$block    = self::remap_blocks( (string) $draft->post_content, $run_token );
		$warnings = array_merge( $warnings, $block['warnings'] );
		$content  = $block['content'];

		$links    = self::remap_internal_links( $content );
		$pending  = $links['pending'];
		$content  = $links['content'];
		$warnings = array_merge( $warnings, $links['warnings'] );

		if ( $content !== (string) $draft->post_content ) {
			self::without_kses(
				static function () use ( $draft_id, $content ): void {
					wp_update_post(
						array(
							'ID'           => $draft_id,
							'post_content' => $content,
						)
					);
				}
			);
		}

		update_post_meta( $draft_id, '_trans_pending_links', $pending );
		// Bổ sung cảnh báo cấu trúc (block/link/term); giữ glossary và shortcode lạ đã ghi trước đó.
		$glossary = get_post_meta( $draft_id, Warnings::META_GLOSSARY, true );
		$prior    = get_post_meta( $draft_id, Warnings::META_UNSUPPORTED, true );
		Warnings::store_split(
			$draft_id,
			is_array( $glossary ) ? $glossary : array(),
			array_merge( is_array( $prior ) ? $prior : array(), $warnings )
		);

		return array(
			'warnings'      => $warnings,
			'pending_links' => $pending,
		);
	}

	/**
	 * Đảm bảo UX Block nguồn có bản Anh; trả về ID đích hoặc 0.
	 */
	public static function ensure_block_translation( int $source_block_id, string $run_token ): int {
		if ( $source_block_id <= 0 ) {
			return 0;
		}
		if ( in_array( $source_block_id, self::$block_stack, true ) ) {
			return 0;
		}
		$source = get_post( $source_block_id );
		if ( ! $source instanceof \WP_Post || 'blocks' !== $source->post_type ) {
			return 0;
		}

		$map      = Languages::resolve();
		$existing = $map->translation( $source_block_id, SiteStatus::TARGET_SLUG );
		if ( null !== $existing && get_post( $existing ) ) {
			return $existing;
		}

		self::$block_stack[] = $source_block_id;
		try {
			$user_id = BatchDispatch::actor_user_id();
			if ( null === $user_id || $user_id <= 0 ) {
				$user    = wp_get_current_user();
				$user_id = $user instanceof \WP_User ? (int) $user->ID : 0;
			}
			if ( $user_id <= 0 ) {
				return 0;
			}
			if ( Worker::is_direct() ) {
				$result = Enqueue::direct( $source_block_id, $user_id );
				return in_array( $result['code'], array( 'linked', 'draft_created' ), true ) ? (int) $result['target_post_id'] : 0;
			}
			// Nested UX Block: giữ chỗ ngoài giới hạn hàng chờ người dùng; quyền theo requested_by của job cha.
			$queued = Enqueue::attempt(
				$source_block_id,
				$user_id,
				array(
					'bypass_limit' => true,
				)
			);
			if ( 'linked' === $queued['code'] && $queued['target_post_id'] > 0 ) {
				return $queued['target_post_id'];
			}

			$job_id = (int) ( $queued['job_id'] ?? 0 );
			$open   = Jobs::open_for_source( $source_block_id );
			if ( $job_id <= 0 && is_array( $open ) ) {
				$job_id = (int) $open['id'];
			}
			if ( $job_id > 0 ) {
				$job = Jobs::job( $job_id );
				if ( is_array( $job ) && BatchExecution::may_run_nested( $job )
					&& in_array( (string) $job['status'], array( Jobs::PENDING, Jobs::RETRY ), true ) ) {
					Worker::run_job( $job_id );
				}
				// Job thuộc worker/batch khác: theo dõi kết quả, không claim job bất kỳ, không đổi batch chịu phí.
			}
			$map    = Languages::resolve();
			$linked = $map->translation( $source_block_id, SiteStatus::TARGET_SLUG );
			if ( null !== $linked ) {
				return $linked;
			}
			$open = Jobs::open_for_source( $source_block_id );
			if ( is_array( $open ) ) {
				$target = Jobs::target( (int) $open['target_row_id'] );
				$stored = (int) ( $target['target_id'] ?? 0 );
				if ( $stored > 0 ) {
					return $stored;
				}
			}
		} finally {
			array_pop( self::$block_stack );
		}

		unset( $run_token );

		return 0;
	}

	/**
	 * @return array{content: string, warnings: list<string>}
	 */
	public static function remap_blocks( string $content, string $run_token ): array {
		$warnings = array();
		$updated  = preg_replace_callback(
			'/\[block([^\]]*)\]/i',
			static function ( array $matches ) use ( &$warnings, $run_token ): string {
				$attrs = $matches[1];
				$id    = self::attr_value( $attrs, 'id' );
				if ( null === $id || '' === $id ) {
					return $matches[0];
				}
				$source_id = self::resolve_block_id( $id );
				if ( $source_id <= 0 ) {
					$warnings[] = sprintf(
						/* translators: %s: block id or slug. */
						__( 'Không tìm thấy UX Block %s.', 'trans' ),
						$id
					);

					return $matches[0];
				}
				if ( in_array( $source_id, self::$block_stack, true ) ) {
					$warnings[] = sprintf(
						/* translators: %d: block ID. */
						__( 'Phát hiện tham chiếu vòng tới UX Block #%d. Giữ ID gốc.', 'trans' ),
						$source_id
					);

					return $matches[0];
				}
				$target_id = self::ensure_block_translation( $source_id, $run_token );
				if ( $target_id <= 0 ) {
					$warnings[] = sprintf(
						/* translators: %d: block ID. */
						__( 'Chưa tạo được bản Anh cho UX Block #%d. Giữ tham chiếu gốc.', 'trans' ),
						$source_id
					);

					return $matches[0];
				}

				return '[block' . self::replace_attr( $attrs, 'id', (string) $target_id ) . ']';
			},
			$content
		);

		return array(
			'content'  => is_string( $updated ) ? $updated : $content,
			'warnings' => $warnings,
		);
	}

	/**
	 * @return array{content: string, pending: list<string>, warnings: list<string>}
	 */
	public static function remap_internal_links( string $content ): array {
		// Worker: đổi <a href> + shortcode link/href khi có EN publish; thiếu EN giữ nguyên + pending.
		$result = EnNav::rewrite_html(
			$content,
			array(
				'strip_missing' => false,
				'hide_cta'      => false,
			)
		);

		return array(
			'content'  => $result['content'],
			'pending'  => $result['pending'],
			'warnings' => $result['warnings'],
		);
	}

	/**
	 * @return list<string>
	 */
	private static function map_terms( \WP_Post $source, int $draft_id ): array {
		$warnings = array();
		$taxonomies = get_object_taxonomies( $source->post_type, 'names' );
		foreach ( $taxonomies as $taxonomy ) {
			if ( ! is_string( $taxonomy ) || ! is_taxonomy_hierarchical( $taxonomy ) && ! in_array( $taxonomy, array( 'category', 'post_tag' ), true ) ) {
				if ( ! in_array( $taxonomy, array( 'category', 'post_tag', 'block_category' ), true ) ) {
					continue;
				}
			}
			$terms = wp_get_post_terms( $source->ID, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_array( $terms ) || array() === $terms ) {
				continue;
			}
			$mapped = array();
			foreach ( $terms as $term_id ) {
				$term_id = (int) $term_id;
				$target  = self::ensure_term_translation( $term_id, $taxonomy );
				if ( $target <= 0 ) {
					$warnings[] = sprintf(
						/* translators: 1: taxonomy, 2: term ID. */
						__( 'Chưa ánh xạ được term %1$s #%2$d.', 'trans' ),
						$taxonomy,
						$term_id
					);
					continue;
				}
				$mapped[] = $target;
			}
			if ( array() !== $mapped ) {
				wp_set_object_terms( $draft_id, $mapped, $taxonomy, false );
			}
		}

		return $warnings;
	}

	private static function ensure_term_translation( int $term_id, string $taxonomy ): int {
		if ( ! function_exists( 'pll_get_term' ) || ! function_exists( 'pll_set_term_language' ) || ! function_exists( 'pll_save_term_translations' ) ) {
			return 0;
		}
		$existing = pll_get_term( $term_id, SiteStatus::TARGET_SLUG );
		if ( is_numeric( $existing ) && (int) $existing > 0 ) {
			return (int) $existing;
		}
		$term = get_term( $term_id, $taxonomy );
		if ( ! $term instanceof \WP_Term ) {
			return 0;
		}
		$parent = 0;
		if ( $term->parent > 0 ) {
			$parent = self::ensure_term_translation( (int) $term->parent, $taxonomy );
		}
		$name = FakeProvider::enabled()
			? FakeProvider::translate( $term->name )
			: $term->name;
		$created = wp_insert_term(
			$name,
			$taxonomy,
			array(
				'description' => (string) $term->description,
				'parent'      => $parent,
				'slug'        => sanitize_title( $name . '-en' ),
			)
		);
		if ( is_wp_error( $created ) ) {
			if ( 'term_exists' === $created->get_error_code() ) {
				$found = (int) $created->get_error_data();
				if ( $found > 0 ) {
					pll_set_term_language( $found, SiteStatus::TARGET_SLUG );
					pll_save_term_translations(
						array(
							SiteStatus::SOURCE_SLUG => $term_id,
							SiteStatus::TARGET_SLUG => $found,
						)
					);

					return $found;
				}
			}

			return 0;
		}
		$new_id = (int) $created['term_id'];
		pll_set_term_language( $new_id, SiteStatus::TARGET_SLUG );
		pll_save_term_translations(
			array(
				SiteStatus::SOURCE_SLUG => $term_id,
				SiteStatus::TARGET_SLUG => $new_id,
			)
		);

		return $new_id;
	}

	/**
	 * @return list<string>
	 */
	private static function map_parent( \WP_Post $source, int $draft_id ): array {
		if ( $source->post_parent <= 0 ) {
			return array();
		}
		$map = Languages::resolve();
		$translated = $map->translation( (int) $source->post_parent, SiteStatus::TARGET_SLUG );
		if ( null === $translated ) {
			return array(
				sprintf(
					/* translators: %d: parent post ID. */
					__( 'Trang cha #%d chưa có bản Anh công khai hoặc nháp liên kết. Giữ trang gốc không cha.', 'trans' ),
					(int) $source->post_parent
				),
			);
		}
		wp_update_post(
			array(
				'ID'          => $draft_id,
				'post_parent' => $translated,
			)
		);

		return array();
	}

	private static function copy_thumbnail( \WP_Post $source, int $draft_id ): void {
		$thumbnail = (int) get_post_thumbnail_id( $source );
		if ( $thumbnail > 0 ) {
			set_post_thumbnail( $draft_id, $thumbnail );
		}
	}

	private static function resolve_block_id( string $id ): int {
		if ( is_numeric( $id ) ) {
			return (int) $id;
		}
		$found = get_page_by_path( $id, OBJECT, 'blocks' );

		return $found instanceof \WP_Post ? (int) $found->ID : 0;
	}

	private static function attr_value( string $attrs, string $name ): ?string {
		if ( 1 !== preg_match( '/' . preg_quote( $name, '/' ) . '\s*=\s*(["\'])(.*?)\1/i', $attrs, $matches ) ) {
			if ( 1 !== preg_match( '/' . preg_quote( $name, '/' ) . '\s*=\s*([^\s\]]+)/i', $attrs, $matches ) ) {
				return null;
			}

			return $matches[1];
		}

		return $matches[2];
	}

	private static function replace_attr( string $attrs, string $name, string $value ): string {
		$pattern = '/' . preg_quote( $name, '/' ) . '\s*=\s*(["\']).*?\1/i';
		if ( 1 === preg_match( $pattern, $attrs ) ) {
			$replaced = preg_replace( $pattern, $name . '="' . $value . '"', $attrs, 1 );

			return is_string( $replaced ) ? $replaced : $attrs;
		}
		$pattern2 = '/' . preg_quote( $name, '/' ) . '\s*=\s*[^\s\]]+/i';
		if ( 1 === preg_match( $pattern2, $attrs ) ) {
			$replaced = preg_replace( $pattern2, $name . '="' . $value . '"', $attrs, 1 );

			return is_string( $replaced ) ? $replaced : $attrs;
		}

		return rtrim( $attrs ) . ' id="' . $value . '"';
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private static function without_kses( callable $callback ) {
		$hooks   = array(
			array( 'content_save_pre', 'wp_filter_post_kses' ),
			array( 'content_filtered_save_pre', 'wp_filter_post_kses' ),
		);
		$removed = array();
		foreach ( $hooks as $hook ) {
			if ( false !== has_filter( $hook[0], $hook[1] ) ) {
				remove_filter( $hook[0], $hook[1] );
				$removed[] = $hook;
			}
		}
		try {
			return $callback();
		} finally {
			foreach ( $removed as $hook ) {
				add_filter( $hook[0], $hook[1] );
			}
		}
	}
}
