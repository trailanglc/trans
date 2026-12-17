<?php
/**
 * Danh sách nội dung VI chưa có bản Anh hợp lệ (phân trang server).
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
 * Lọc post/page/blocks tiếng Việt thiếu bản Anh draft|pending|private|publish.
 * Loại job đang mở hoặc lỗi chờ thử lại từ Hàng đợi.
 */
final class MissingEnQuery {

	public const STATUS_OK               = 'ok';
	public const STATUS_EMPTY            = 'empty';
	public const STATUS_POLYLANG         = 'polylang_not_ready';
	public const STATUS_ERROR            = 'query_error';

	private const PER_PAGE_DEFAULT = 20;
	private const SCAN_BATCH       = 80;

	/** @var list<string> */
	private const EN_OK_STATUSES = array( 'draft', 'pending', 'private', 'publish', 'future' );

	/**
	 * @param array{
	 *     post_type?: string,
	 *     s?: string,
	 *     id?: int,
	 *     page?: int,
	 *     per_page?: int,
	 *     lookahead?: bool,
	 *     user_id?: int
	 * } $args
	 * @return array{
	 *     status: string,
	 *     message: string,
	 *     items: list<array<string, mixed>>,
	 *     total: int|null,
	 *     has_more: bool,
	 *     page: int,
	 *     per_page: int,
	 *     slots_free: int,
	 *     max_waiting: int
	 * }
	 */
	public static function query( array $args = array() ): array {
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, min( 50, (int) ( $args['per_page'] ?? self::PER_PAGE_DEFAULT ) ) );
		$user_id  = isset( $args['user_id'] ) ? (int) $args['user_id'] : get_current_user_id();
		$type_key = isset( $args['post_type'] ) ? sanitize_key( (string) $args['post_type'] ) : 'all';
		$search   = isset( $args['s'] ) ? trim( (string) $args['s'] ) : '';
		$id_opt   = isset( $args['id'] ) ? absint( $args['id'] ) : 0;

		$base = array(
			'status'      => self::STATUS_OK,
			'message'     => '',
			'items'       => array(),
			'total'       => 0,
			'has_more'    => false,
			'page'        => $page,
			'per_page'    => $per_page,
			'slots_free'  => Queue::slots_free(),
			'max_waiting' => Queue::max_waiting(),
		);

		$map   = Languages::resolve();
		$ready = $map->readiness();
		if ( ! $ready['ok'] ) {
			$base['status']  = self::STATUS_POLYLANG;
			$base['message'] = implode( ' ', $ready['reasons'] );

			return $base;
		}

		$types = self::resolve_types( $type_key );
		if ( array() === $types ) {
			$base['status']  = self::STATUS_EMPTY;
			$base['message'] = __( 'Không có loại nội dung được phép dịch.', 'trans' );

			return $base;
		}

		$blocked = self::blocked_source_ids();
		if ( null === $blocked ) {
			$base['status']  = self::STATUS_ERROR;
			$base['message'] = __( 'Không đọc được trạng thái hàng đợi. Hãy thử lại.', 'trans' );

			return $base;
		}

		$need_skip = ( $page - 1 ) * $per_page;
		$items     = array();
		$total     = 0;
		$excluded  = array_keys( $blocked );
		$previous  = 0;
		$wp_page   = 1;
		$done      = false;

		while ( ! $done ) {
			$batch = self::fetch_vi_batch( $types, $search, $id_opt, $wp_page, self::SCAN_BATCH, $excluded );
			if ( null === $batch ) {
				$base['status']  = self::STATUS_ERROR;
				$base['message'] = __( 'Không tải được danh sách. Hãy thử lại.', 'trans' );

				return $base;
			}
			$posts = $batch['posts'];
			if ( array() === $posts ) {
				$done = true;
				break;
			}

			// Stop if a third-party query filter ignores pagination.
			if ( $previous === (int) $posts[0]->ID ) {
				$base['status'] = self::STATUS_ERROR;
				$base['message'] = __( 'Không thể chuyển trang danh sách nguồn.', 'trans' );
				return $base;
			}
			$previous = (int) $posts[0]->ID;
			$ids = array();
			foreach ( $posts as $post ) {
				$ids[] = (int) $post->ID;
			}
			$en_map = self::batch_en_targets( $map, $ids );
			$targets = array_unique( array_filter( $en_map ) );
			if ( $targets ) {
				_prime_post_caches( array_values( $targets ), false, false );
			}

			foreach ( $posts as $post ) {
				$id = (int) $post->ID;
				if ( ! user_can( $user_id, 'edit_post', $id ) ) {
					continue;
				}
				$type_obj = get_post_type_object( $post->post_type );
				if ( ! $type_obj || ! user_can( $user_id, $type_obj->cap->create_posts ) ) {
					continue;
				}
				if ( isset( $blocked[ $id ] ) ) {
					continue;
				}

				$en_id = $en_map[ $id ] ?? null;
				$row   = self::classify_row( $post, $en_id );
				if ( null === $row ) {
					continue;
				}

				++$total;
				if ( $total <= $need_skip ) {
					continue;
				}
				if ( count( $items ) < $per_page ) {
					$items[] = $row;
				} elseif ( ! empty( $args['lookahead'] ) ) {
					// Only expose pages with an additional eligible result. No estimated totals.
					$base['items'] = $items;
					$base['total'] = null;
					$base['has_more'] = true;
					return $base;
				}
			}

			if ( ! $batch['more'] ) {
				$done = true;
			} else {
				++$wp_page;
			}
		}

		if ( array() === $items && 0 === $total ) {
			$base['status']  = self::STATUS_EMPTY;
			$base['message'] = __( 'Không còn nội dung thiếu bản Anh phù hợp bộ lọc.', 'trans' );
			$base['total']   = 0;

			return $base;
		}

		$base['items'] = $items;
		$base['total'] = $total;
		$base['has_more'] = $total > $need_skip + $per_page;

		return $base;
	}

	/**
	 * @return list<string>
	 */
	private static function resolve_types( string $type_key ): array {
		$supported = Capabilities::supported_post_types();
		if ( 'all' === $type_key || '' === $type_key ) {
			return $supported;
		}
		if ( ! in_array( $type_key, $supported, true ) ) {
			return array();
		}

		return array( $type_key );
	}

	/**
	 * @param list<string> $types
	 * @return array{posts: list<\WP_Post>, more: bool}|null
	 */
	private static function fetch_vi_batch( array $types, string $search, int $id_opt, int $page, int $per_page, array $excluded ): ?array {
		$args = array(
			'post_type'              => $types,
			'post_status'            => array( 'publish', 'draft', 'private', 'pending', 'future' ),
			'posts_per_page'         => $per_page,
			'paged'                  => max( 1, $page ),
			'orderby'                => array( 'modified' => 'DESC', 'ID' => 'DESC' ),
			'post__not_in'           => $excluded,
			'lang'                   => SiteStatus::SOURCE_SLUG,
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => true,
			'perm'                   => 'editable',
		);

		if ( $id_opt > 0 ) {
			$args['p']         = $id_opt;
			$args['post_type'] = $types;
			unset( $args['orderby'], $args['order'] );
		} elseif ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				$args['p'] = (int) $search;
				unset( $args['orderby'], $args['order'] );
			} else {
				$args['s'] = $search;
			}
		}

		if ( taxonomy_exists( 'language' ) ) {
			$args['tax_query'] = array(
				array(
					'taxonomy' => 'language',
					'field'    => 'slug',
					'terms'    => SiteStatus::SOURCE_SLUG,
				),
			);
		}

		$query = new \WP_Query( $args );
		if ( $query->get( 'error' ) ) {
			return null;
		}

		$posts = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$posts[] = $post;
			}
		}

		return array(
			'posts' => $posts,
			'more'  => count( $posts ) >= $per_page && $id_opt <= 0,
		);
	}

	/**
	 * Nguồn đang có job tạo bản Anh mở hoặc lỗi chờ thử lại thủ công.
	 *
	 * @return array<int, true>|null
	 */
	private static function blocked_source_ids(): ?array {
		global $wpdb;

		// Job đã hủy (cancelled) không chặn — có thể xếp lại từ tab Chưa có bản Anh.
		$sql = 'SELECT DISTINCT t.source_id FROM ' . Schema::jobs_table() . ' j'
			. ' INNER JOIN ' . Schema::targets_table() . ' t ON t.id = j.target_row_id'
			. ' WHERE t.target_lang = %s AND ('
			. ' j.status IN (%s, %s, %s)'
			. ' OR ('
			. '   j.status IN (%s, %s, %s, %s)'
			. '   AND (j.result_code IS NULL OR j.result_code <> %s)'
			. '   AND (j.request_kind IS NULL OR j.request_kind = %s OR j.request_kind = %s)'
			. ' )'
			. ' )';

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				$sql,
				SiteStatus::TARGET_SLUG,
				Jobs::PENDING,
				Jobs::RUNNING,
				Jobs::RETRY,
				Jobs::FAILED,
				Jobs::STALE,
				Jobs::CONFLICT,
				Jobs::RECONCILE,
				'cancelled',
				Jobs::KIND_TRANSLATE,
				''
			)
		);

		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$out = array();
		foreach ( $rows as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$out[ $id ] = true;
			}
		}

		return $out;
	}

	/**
	 * @param list<int> $ids
	 * @return array<int, int|null> source_id => en_id|null
	 */
	private static function batch_en_targets( LanguageMap $map, array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			$linked = $map->translation( $id, SiteStatus::TARGET_SLUG );
			$out[ $id ] = null !== $linked && $linked > 0 ? $linked : null;
		}

		return $out;
	}

	/**
	 * @return array<string, mixed>|null null = ẩn (đã có EN hợp lệ)
	 */
	private static function classify_row( \WP_Post $post, ?int $en_id ): ?array {
		$selectable  = true;
		$lock_reason = '';

		if ( null !== $en_id && $en_id > 0 ) {
			$en = get_post( $en_id );
			if ( $en instanceof \WP_Post && in_array( $en->post_status, self::EN_OK_STATUSES, true ) ) {
				return null;
			}
			if ( $en instanceof \WP_Post && 'trash' === $en->post_status ) {
				$selectable  = false;
				$lock_reason = __( 'Bản Anh đang trong thùng rác. Hãy khôi phục hoặc xóa hẳn trước khi tạo lại.', 'trans' );
			} elseif ( ! $en instanceof \WP_Post ) {
				$selectable  = false;
				$lock_reason = __( 'Mapping Anh bị hỏng. Hãy sửa liên kết ngôn ngữ trước khi tạo lại.', 'trans' );
			} else {
				// Status khác (ví dụ inherit): coi như đã có để tránh tạo trùng.
				return null;
			}
		}

		$type_label = self::type_label( $post->post_type );
		$title      = trim( wp_strip_all_tags( (string) $post->post_title ) );
		if ( '' === $title ) {
			$title = __( 'Không có tiêu đề', 'trans' );
		}
		$edit = current_user_can( 'edit_post', (int) $post->ID )
			? (string) get_edit_post_link( (int) $post->ID, 'raw' )
			: '';

		return array(
			'id'          => (int) $post->ID,
			'title'       => $title,
			'type'        => $post->post_type,
			'type_label'  => $type_label,
			'modified'    => (string) $post->post_modified_gmt,
			'edit_url'    => $edit,
			'selectable'  => $selectable,
			'lock_reason' => $lock_reason,
		);
	}

	private static function type_label( string $type ): string {
		$map = array(
			'post'   => __( 'Bài viết', 'trans' ),
			'page'   => __( 'Trang', 'trans' ),
			'blocks' => __( 'UX Block', 'trans' ),
		);

		return $map[ $type ] ?? $type;
	}
}
