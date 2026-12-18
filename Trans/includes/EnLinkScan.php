<?php
/**
 * Rà và áp dụng link nội bộ trên bản EN (preview → chọn → apply).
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
 * Chỉ sửa URL đã chọn. Không rewrite frontend, không HTTP trên request khách.
 */
final class EnLinkScan {

	public const TRANSIENT_PREFIX = 'trans_en_link_scan_';

	public const META_PENDING = '_trans_pending_links';

	/**
	 * @return list<string>
	 */
	private static function shortcode_link_attrs(): array {
		return array( 'link', 'href' );
	}

	public static function register(): void {
		add_action( 'edit_form_after_title', array( self::class, 'render_box' ), 25 );
		add_action( 'admin_post_trans_en_link_preview', array( self::class, 'handle_preview' ) );
		add_action( 'admin_post_trans_en_link_apply', array( self::class, 'handle_apply' ) );
		add_action( 'admin_post_trans_en_link_dismiss', array( self::class, 'handle_dismiss' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function is_en_target( \WP_Post $post ): bool {
		if ( ! in_array( $post->post_type, Capabilities::engine_post_types(), true ) ) {
			return false;
		}
		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			return false;
		}

		return SiteStatus::TARGET_SLUG === $map->language( (int) $post->ID );
	}

	/**
	 * @return array{
	 *     items: list<array<string, mixed>>,
	 *     block_refs: list<array{id: int, title: string, edit_url: string}>,
	 *     content_hash: string,
	 *     updatable: int
	 * }
	 */
	public static function scan_post( \WP_Post $post ): array {
		$content = (string) $post->post_content;
		$items   = self::collect( $content );
		$updatable = 0;
		foreach ( $items as $item ) {
			if ( ! empty( $item['selectable'] ) ) {
				++$updatable;
			}
		}

		return array(
			'items'        => $items,
			'block_refs'   => self::block_refs_in_content( $content ),
			'content_hash' => self::content_hash( $content ),
			'updatable'    => $updatable,
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function collect( string $content ): array {
		$items = array();
		$index = 0;

		$updated = preg_replace_callback(
			'/<a\b([^>]*?)href=("|\')(.*?)\2([^>]*)>(.*?)<\/a>/is',
			static function ( array $m ) use ( &$items, &$index ): string {
				$url      = html_entity_decode( $m[3], ENT_QUOTES );
				$inner    = wp_strip_all_tags( $m[5] );
				$resolved = EnNav::resolve_url( $url );
				$items[]  = self::item_from_resolved(
					$index,
					'a',
					'href',
					$url,
					$resolved,
					self::snippet( $inner ),
					''
				);
				++$index;

				return $m[0];
			},
			$content
		);
		$content = is_string( $updated ) ? $updated : $content;

		foreach ( self::shortcode_link_attrs() as $attr ) {
			$content = (string) preg_replace_callback(
				'/\['
				. '([a-z0-9_-]+)'
				. '([^\]]*?\s)'
				. preg_quote( $attr, '/' )
				. '=("|\')(.*?)\3'
				. '([^\]]*)\]/i',
				static function ( array $m ) use ( &$items, &$index, $attr ): string {
					$tag      = strtolower( $m[1] );
					$url      = html_entity_decode( $m[4], ENT_QUOTES );
					$resolved = EnNav::resolve_url( $url );
					$items[]  = self::item_from_resolved(
						$index,
						'shortcode',
						$attr,
						$url,
						$resolved,
						'[' . $tag . ']',
						$tag
					);
					++$index;

					return $m[0];
				},
				$content
			);
		}

		return $items;
	}

	/**
	 * @param array<string, mixed> $resolved
	 * @return array<string, mixed>
	 */
	private static function item_from_resolved(
		int $index,
		string $kind,
		string $attr,
		string $current,
		array $resolved,
		string $snippet,
		string $tag
	): array {
		$status = (string) ( $resolved['status'] ?? EnNav::STATUS_MISSING );
		$suggested = (string) ( $resolved['url'] ?? '' );
		$skip = in_array(
			$status,
			array(
				EnNav::STATUS_EXTERNAL,
				EnNav::STATUS_MAILTO_TEL,
				EnNav::STATUS_ANCHOR,
				EnNav::STATUS_SWITCHER,
			),
			true
		);
		$same = '' !== $suggested && self::urls_equal( $current, $suggested );
		$usable = ! empty( $resolved['usable'] ) && '' !== $suggested && ! $same && ! $skip;
		$reason = '';
		if ( $skip ) {
			$reason = EnNav::status_label( $status );
		} elseif ( $same ) {
			$reason = __( 'Đã trỏ đúng EN.', 'trans' );
		} elseif ( ! empty( $resolved['usable'] ) && '' !== $suggested ) {
			$reason = EnNav::status_label( $status );
		} else {
			$reason = '' !== (string) ( $resolved['label_hint'] ?? '' )
				? (string) $resolved['label_hint']
				: EnNav::status_label( $status );
		}

		return array(
			'index'         => $index,
			'kind'          => $kind,
			'attr'          => $attr,
			'tag'           => $tag,
			'current_url'   => $current,
			'suggested_url' => $suggested,
			'status'        => $status,
			'status_label'  => EnNav::status_label( $status ),
			'snippet'       => $snippet,
			'selectable'    => $usable,
			'reason'        => $reason,
			'object_type'   => (string) ( $resolved['object_type'] ?? '' ),
			'object_id'     => (int) ( $resolved['object_id'] ?? 0 ),
		);
	}

	/**
	 * @return list<array{id: int, title: string, edit_url: string}>
	 */
	public static function block_refs_in_content( string $content ): array {
		$refs = array();
		if ( ! preg_match_all( '/\[block([^\]]*)\]/i', $content, $matches ) ) {
			return $refs;
		}
		foreach ( $matches[1] as $attrs ) {
			$id = 0;
			if ( preg_match( '/\bid=("|\')?(\d+)/i', $attrs, $m ) ) {
				$id = (int) $m[2];
			}
			if ( $id <= 0 ) {
				continue;
			}
			$block = get_post( $id );
			$title = $block instanceof \WP_Post ? (string) $block->post_title : '#' . $id;
			$edit  = $block instanceof \WP_Post && current_user_can( 'edit_post', $id )
				? (string) get_edit_post_link( $id, 'raw' )
				: '';
			$refs[ $id ] = array(
				'id'       => $id,
				'title'    => $title,
				'edit_url' => $edit,
			);
		}

		return array_values( $refs );
	}

	/**
	 * Áp dụng các index đã chọn. Chỉ đổi giá trị URL.
	 *
	 * @param list<int> $selected_indexes
	 * @return array{ok: bool, code: string, message: string, content: string, applied: int, pending: list<string>}
	 */
	public static function apply_to_content( string $content, array $selected_indexes ): array {
		$selected = array();
		foreach ( $selected_indexes as $i ) {
			$selected[ (int) $i ] = true;
		}
		if ( array() === $selected ) {
			return array(
				'ok'      => false,
				'code'    => 'nothing_selected',
				'message' => __( 'Chưa chọn link nào để cập nhật.', 'trans' ),
				'content' => $content,
				'applied' => 0,
				'pending' => array(),
			);
		}

		$scan    = self::collect( $content );
		$by_index = array();
		foreach ( $scan as $item ) {
			$by_index[ (int) $item['index'] ] = $item;
		}

		$applied = 0;
		$pending = array();
		$cursor  = 0;

		$updated = preg_replace_callback(
			'/<a\b([^>]*?)href=("|\')(.*?)\2([^>]*)>(.*?)<\/a>/is',
			static function ( array $m ) use ( &$cursor, &$applied, &$pending, $selected, $by_index ): string {
				$idx = $cursor;
				++$cursor;
				$url = html_entity_decode( $m[3], ENT_QUOTES );
				$item = $by_index[ $idx ] ?? null;
				if ( null === $item ) {
					return $m[0];
				}
				if ( empty( $selected[ $idx ] ) ) {
					if ( empty( $item['selectable'] ) && ! in_array(
						(string) $item['status'],
						array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ),
						true
					) && ! self::urls_equal( $url, (string) $item['suggested_url'] ) ) {
						$pending[] = $url;
					}

					return $m[0];
				}
				if ( empty( $item['selectable'] ) || '' === (string) $item['suggested_url'] ) {
					$pending[] = $url;

					return $m[0];
				}
				++$applied;

				return '<a' . $m[1] . 'href=' . $m[2] . esc_url( (string) $item['suggested_url'] ) . $m[2] . $m[4] . '>' . $m[5] . '</a>';
			},
			$content
		);
		$content = is_string( $updated ) ? $updated : $content;

		foreach ( self::shortcode_link_attrs() as $attr ) {
			$content = (string) preg_replace_callback(
				'/\['
				. '([a-z0-9_-]+)'
				. '([^\]]*?\s)'
				. preg_quote( $attr, '/' )
				. '=("|\')(.*?)\3'
				. '([^\]]*)\]/i',
				static function ( array $m ) use ( &$cursor, &$applied, &$pending, $selected, $by_index, $attr ): string {
					$idx = $cursor;
					++$cursor;
					$url  = html_entity_decode( $m[4], ENT_QUOTES );
					$item = $by_index[ $idx ] ?? null;
					if ( null === $item ) {
						return $m[0];
					}
					if ( empty( $selected[ $idx ] ) ) {
						if ( empty( $item['selectable'] ) && ! in_array(
							(string) $item['status'],
							array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ),
							true
						) && ! self::urls_equal( $url, (string) $item['suggested_url'] ) ) {
							$pending[] = $url;
						}

						return $m[0];
					}
					if ( empty( $item['selectable'] ) || '' === (string) $item['suggested_url'] ) {
						$pending[] = $url;

						return $m[0];
					}
					++$applied;

					return '[' . $m[1] . $m[2] . $attr . '=' . $m[3] . esc_url( (string) $item['suggested_url'] ) . $m[3] . $m[5] . ']';
				},
				$content
			);
		}

		// Pending còn lại: quét lại sau apply.
		$after = self::collect( $content );
		$pending_after = array();
		foreach ( $after as $item ) {
			if ( ! empty( $item['selectable'] ) ) {
				continue;
			}
			if ( in_array(
				(string) $item['status'],
				array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ),
				true
			) ) {
				continue;
			}
			if ( self::urls_equal( (string) $item['current_url'], (string) $item['suggested_url'] ) ) {
				continue;
			}
			if ( in_array( (string) $item['status'], array( EnNav::STATUS_MISSING, EnNav::STATUS_DRAFT, EnNav::STATUS_WRONG_LANG ), true ) ) {
				$pending_after[] = (string) $item['current_url'];
			}
		}

		return array(
			'ok'      => true,
			'code'    => 'applied',
			'message' => '',
			'content' => $content,
			'applied' => $applied,
			'pending' => array_values( array_unique( $pending_after ) ),
		);
	}

	public static function content_hash( string $content ): string {
		return hash( 'sha256', str_replace( array( "\r\n", "\r" ), "\n", $content ) );
	}

	public static function urls_equal( string $a, string $b ): bool {
		$norm = static function ( string $u ): string {
			$u = trim( html_entity_decode( $u, ENT_QUOTES ) );
			$u = untrailingslashit( $u );

			return strtolower( $u );
		};

		return $norm( $a ) === $norm( $b );
	}

	private static function snippet( string $text ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? $text );
		if ( strlen( $text ) > 80 ) {
			return substr( $text, 0, 80 ) . '…';
		}

		return $text;
	}

	private static function transient_key( int $post_id ): string {
		return self::TRANSIENT_PREFIX . $post_id . '_' . get_current_user_id();
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function load_preview( int $post_id ): ?array {
		$raw = get_transient( self::transient_key( $post_id ) );
		if ( ! is_array( $raw ) ) {
			return null;
		}

		return $raw;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function store_preview( int $post_id, array $data ): void {
		set_transient( self::transient_key( $post_id ), $data, HOUR_IN_SECONDS );
	}

	private static function clear_preview( int $post_id ): void {
		delete_transient( self::transient_key( $post_id ) );
	}

	public static function render_box( \WP_Post $post ): void {
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! self::is_en_target( $post ) ) {
			return;
		}

		$preview = self::load_preview( (int) $post->ID );
		$preview_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=trans_en_link_preview&post_id=' . (int) $post->ID ),
			'trans_en_link_preview_' . (int) $post->ID
		);

		echo '<div class="notice notice-info inline" style="padding:12px;max-width:1100px">';
		echo '<p><strong>' . esc_html__( 'Trans: Rà link nội bộ', 'trans' ) . '</strong></p>';
		echo '<p>' . esc_html__(
			'Đối chiếu link trong nội dung với bản Anh công khai (EnNav/Polylang). Không đoán URL bằng cách thêm /en/ vào slug Việt. Chỉ thay đúng giá trị URL đã chọn.',
			'trans'
		) . '</p>';

		if ( 'blocks' === $post->post_type ) {
			echo '<p>' . esc_html__( 'Đây là UX Block EN — sửa link tại đây sẽ ảnh hưởng mọi trang nhúng block này.', 'trans' ) . '</p>';
		}

		echo '<p><a class="button" href="' . esc_url( $preview_url ) . '">' . esc_html__( 'Rà link nội bộ', 'trans' ) . '</a>';
		if ( current_user_can( 'manage_options' ) ) {
			echo ' <a href="' . esc_url( LinkAdmin::url() ) . '">Quản lý link nội bộ toàn site</a>';
		}
		echo '</p>';

		if ( ! is_array( $preview ) ) {
			echo '</div>';

			return;
		}

		$items      = is_array( $preview['items'] ?? null ) ? $preview['items'] : array();
		$block_refs = is_array( $preview['block_refs'] ?? null ) ? $preview['block_refs'] : array();
		$updatable  = (int) ( $preview['updatable'] ?? 0 );
		$hash       = (string) ( $preview['content_hash'] ?? '' );
		$current_hash = self::content_hash( (string) $post->post_content );
		$stale      = '' !== $hash && ! hash_equals( $hash, $current_hash );

		if ( $stale ) {
			echo '<p style="color:#b32d2e"><strong>' . esc_html__(
				'Nội dung đã đổi sau lần rà. Hãy rà lại trước khi áp dụng để tránh ghi đè.',
				'trans'
			) . '</strong></p>';
		}

		if ( array() !== $block_refs ) {
			echo '<p><strong>' . esc_html__( 'UX Block được nhúng (sửa link trong bản EN của block, không sửa block VI):', 'trans' ) . '</strong></p><ul>';
			foreach ( $block_refs as $ref ) {
				echo '<li>';
				$title = (string) ( $ref['title'] ?? '' );
				$id    = (int) ( $ref['id'] ?? 0 );
				$edit  = (string) ( $ref['edit_url'] ?? '' );
				if ( '' !== $edit ) {
					echo '<a href="' . esc_url( $edit ) . '">' . esc_html( $title . ' (#' . $id . ')' ) . '</a>';
				} else {
					echo esc_html( $title . ' (#' . $id . ')' );
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		if ( array() === $items ) {
			echo '<p>' . esc_html__( 'Không tìm thấy thẻ &lt;a href&gt; hoặc shortcode link/href trong nội dung.', 'trans' ) . '</p>';
			echo '</div>';

			return;
		}

		if ( 0 === $updatable ) {
			echo '<p>' . esc_html__( 'Không còn link cần cập nhật (đã đúng EN, ngoài phạm vi, hoặc chưa có đích Anh công khai).', 'trans' ) . '</p>';
		}

		$apply_url = admin_url( 'admin-post.php' );
		echo '<form method="post" action="' . esc_url( $apply_url ) . '">';
		wp_nonce_field( 'trans_en_link_apply_' . (int) $post->ID );
		echo '<input type="hidden" name="action" value="trans_en_link_apply" />';
		echo '<input type="hidden" name="post_id" value="' . esc_attr( (string) (int) $post->ID ) . '" />';
		echo '<input type="hidden" name="content_hash" value="' . esc_attr( $hash ) . '" />';
		echo '<table class="widefat striped" style="margin-top:8px"><thead><tr>';
		echo '<th style="width:36px">' . esc_html__( 'Chọn', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Vị trí', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Hiện tại', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Đề xuất EN', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Trạng thái', 'trans' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $items as $item ) {
			$idx        = (int) ( $item['index'] ?? 0 );
			$selectable = ! empty( $item['selectable'] );
			$kind       = (string) ( $item['kind'] ?? '' );
			$snippet    = (string) ( $item['snippet'] ?? '' );
			$where      = 'a' === $kind
				? sprintf(
					/* translators: %s: anchor text snippet. */
					__( 'Thẻ a: %s', 'trans' ),
					'' !== $snippet ? $snippet : '—'
				)
				: sprintf(
					/* translators: 1: shortcode tag, 2: attribute. */
					__( 'Shortcode %1$s (%2$s)', 'trans' ),
					(string) ( $item['tag'] ?? '' ),
					(string) ( $item['attr'] ?? '' )
				);

			echo '<tr>';
			echo '<td>';
			if ( $selectable && ! $stale ) {
				echo '<input type="checkbox" name="link_indexes[]" value="' . esc_attr( (string) $idx ) . '" checked="checked" />';
			} else {
				echo '—';
			}
			echo '</td>';
			echo '<td>' . esc_html( $where ) . '</td>';
			echo '<td><code style="word-break:break-all">' . esc_html( (string) ( $item['current_url'] ?? '' ) ) . '</code></td>';
			echo '<td>';
			$sug = (string) ( $item['suggested_url'] ?? '' );
			if ( '' !== $sug ) {
				echo '<code style="word-break:break-all">' . esc_html( $sug ) . '</code>';
			} else {
				echo '—';
			}
			echo '</td>';
			echo '<td>' . esc_html( (string) ( $item['reason'] ?? $item['status_label'] ?? '' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		echo '<p style="margin-top:10px">';
		if ( $updatable > 0 && ! $stale ) {
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Áp dụng link đã chọn', 'trans' ) . '</button> ';
		}
		$dismiss = wp_nonce_url(
			admin_url( 'admin-post.php?action=trans_en_link_dismiss&post_id=' . (int) $post->ID ),
			'trans_en_link_dismiss_' . (int) $post->ID
		);
		echo '<a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Đóng bảng rà', 'trans' ) . '</a>';
		echo '</p></form></div>';
	}

	public static function handle_preview(): void {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;
		check_admin_referer( 'trans_en_link_preview_' . $post_id );
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) || ! self::is_en_target( $post ) ) {
			wp_die( esc_html__( 'Không có quyền hoặc bài không phải bản Anh.', 'trans' ) );
		}

		$scan = self::scan_post( $post );
		self::store_preview(
			$post_id,
			array(
				'items'        => $scan['items'],
				'block_refs'   => $scan['block_refs'],
				'content_hash' => $scan['content_hash'],
				'updatable'    => $scan['updatable'],
				'created_at'   => time(),
			)
		);

		$code = $scan['updatable'] > 0 ? 'en_link_preview' : 'en_link_clean';
		wp_safe_redirect(
			add_query_arg(
				array(
					'post'         => $post_id,
					'action'       => 'edit',
					'trans_notice' => $code,
				),
				admin_url( 'post.php' )
			)
		);
		exit;
	}

	public static function handle_apply(): void {
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		check_admin_referer( 'trans_en_link_apply_' . $post_id );
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post_id ) || ! self::is_en_target( $post ) ) {
			wp_die( esc_html__( 'Không có quyền hoặc bài không phải bản Anh.', 'trans' ) );
		}

		$expected = isset( $_POST['content_hash'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['content_hash'] ) ) : '';
		$actual   = self::content_hash( (string) $post->post_content );
		if ( '' === $expected || ! hash_equals( $expected, $actual ) ) {
			self::clear_preview( $post_id );
			wp_safe_redirect(
				add_query_arg(
					array(
						'post'         => $post_id,
						'action'       => 'edit',
						'trans_notice' => 'en_link_conflict',
					),
					admin_url( 'post.php' )
				)
			);
			exit;
		}

		$indexes = array();
		if ( isset( $_POST['link_indexes'] ) && is_array( $_POST['link_indexes'] ) ) {
			foreach ( wp_unslash( $_POST['link_indexes'] ) as $raw ) {
				$indexes[] = absint( $raw );
			}
		}

		$result = self::apply_to_content( (string) $post->post_content, $indexes );
		if ( ! $result['ok'] ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'post'         => $post_id,
						'action'       => 'edit',
						'trans_notice' => $result['code'],
					),
					admin_url( 'post.php' )
				)
			);
			exit;
		}

		$new_content = $result['content'];
		if ( $new_content !== (string) $post->post_content ) {
			$slug   = (string) $post->post_name;
			$status = (string) $post->post_status;
			self::without_kses(
				static function () use ( $post_id, $new_content, $slug, $status ): void {
					wp_update_post(
						array(
							'ID'           => $post_id,
							'post_content' => $new_content,
							'post_name'    => $slug,
							'post_status'  => $status,
						)
					);
				}
			);
			// Khôi phục nếu WP đổi slug/status (không mong muốn).
			$after = get_post( $post_id );
			if ( $after instanceof \WP_Post && ( (string) $after->post_name !== $slug || (string) $after->post_status !== $status ) ) {
				wp_update_post(
					array(
						'ID'          => $post_id,
						'post_name'   => $slug,
						'post_status' => $status,
					)
				);
			}
		}

		update_post_meta( $post_id, self::META_PENDING, $result['pending'] );

		// Preview mới sau apply để “chạy lại” thấy sạch.
		$fresh = get_post( $post_id );
		if ( $fresh instanceof \WP_Post ) {
			$scan = self::scan_post( $fresh );
			self::store_preview(
				$post_id,
				array(
					'items'        => $scan['items'],
					'block_refs'   => $scan['block_refs'],
					'content_hash' => $scan['content_hash'],
					'updatable'    => $scan['updatable'],
					'created_at'   => time(),
				)
			);
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'post'         => $post_id,
					'action'       => 'edit',
					'trans_notice' => 'en_link_applied',
					'trans_links'  => (int) $result['applied'],
				),
				admin_url( 'post.php' )
			)
		);
		exit;
	}

	public static function handle_dismiss(): void {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;
		check_admin_referer( 'trans_en_link_dismiss_' . $post_id );
		if ( $post_id > 0 && current_user_can( 'edit_post', $post_id ) ) {
			self::clear_preview( $post_id );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'post'   => $post_id,
					'action' => 'edit',
				),
				admin_url( 'post.php' )
			)
		);
		exit;
	}

	/**
	 * @return mixed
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

	public static function notice(): void {
		if ( ! is_admin() || ! isset( $_GET['trans_notice'] ) ) {
			return;
		}
		$raw  = wp_unslash( $_GET['trans_notice'] );
		$code = sanitize_key( is_string( $raw ) ? $raw : '' );
		$messages = array(
			'en_link_preview'  => __( 'Đã rà link nội bộ. Chọn các URL cần đổi rồi áp dụng.', 'trans' ),
			'en_link_clean'    => __( 'Rà xong: không còn link nội bộ cần cập nhật.', 'trans' ),
			'en_link_applied'  => __( 'Đã cập nhật link đã chọn. SEO tay, slug và trạng thái được giữ.', 'trans' ),
			'en_link_conflict' => __( 'Nội dung đã đổi giữa lúc rà và áp dụng. Hãy rà lại.', 'trans' ),
			'nothing_selected' => __( 'Chưa chọn link nào để cập nhật.', 'trans' ),
		);
		if ( ! isset( $messages[ $code ] ) ) {
			return;
		}
		$text = $messages[ $code ];
		if ( 'en_link_applied' === $code && isset( $_GET['trans_links'] ) ) {
			$n = absint( wp_unslash( $_GET['trans_links'] ) );
			$text = sprintf(
				/* translators: %d: number of links updated. */
				__( 'Đã cập nhật %d link. SEO tay, slug và trạng thái được giữ.', 'trans' ),
				$n
			);
		}
		$class = in_array( $code, array( 'en_link_conflict', 'nothing_selected' ), true ) ? 'notice-error' : 'notice-success';
		echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}
}
