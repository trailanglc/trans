<?php
/**
 * Truy vấn chọn bài cho bulk — chỉ ID, keyset, bounded memory.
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

final class BatchQuery {

	/**
	 * @param array<string, mixed> $filter
	 */
	public static function resolve_cutoff( array $filter, string $selection_mode ): int {
		if ( 'ids' === $selection_mode ) {
			$ids = isset( $filter['include_ids'] ) && is_array( $filter['include_ids'] ) ? $filter['include_ids'] : array();
			$max = 0;
			foreach ( $ids as $id ) {
				$max = max( $max, (int) $id );
			}

			return $max;
		}

		global $wpdb;

		$types = self::types_sql( $filter );
		$sql   = "SELECT MAX(ID) FROM {$wpdb->posts} WHERE post_type IN ({$types})";
		$max   = $wpdb->get_var( $sql );

		return (int) $max;
	}

	/**
	 * Quét keyset: exclusion nằm trong SQL/duyệt trước LIMIT chọn.
	 * scanned_to = ID cao nhất đã xét (kể cả bị exclude), không phải số item chọn.
	 *
	 * @param array<string, mixed> $filter
	 * @param list<int>            $exclude
	 * @return array{ids: list<int>, scanned_to: int, exhausted: bool, error: string}
	 */
	public static function next_page( array $filter, string $selection_mode, array $exclude, int $cursor, int $cutoff, int $limit ): array {
		$limit = max( 1, min( 500, $limit ) );
		$empty = array(
			'ids'        => array(),
			'scanned_to' => $cursor,
			'exhausted'  => true,
			'error'      => '',
		);
		if ( $cutoff <= 0 || $cursor >= $cutoff ) {
			return $empty;
		}

		if ( 'ids' === $selection_mode ) {
			$include = isset( $filter['include_ids'] ) && is_array( $filter['include_ids'] ) ? $filter['include_ids'] : array();
			sort( $include, SORT_NUMERIC );
			$out        = array();
			$scanned_to = $cursor;
			$seen       = 0;
			foreach ( $include as $raw ) {
				$id = (int) $raw;
				if ( $id <= $cursor || $id > $cutoff ) {
					continue;
				}
				$scanned_to = $id;
				++$seen;
				if ( in_array( $id, $exclude, true ) ) {
					continue;
				}
				$out[] = $id;
				if ( count( $out ) >= $limit ) {
					break;
				}
			}
			// Hết danh sách include phía sau cursor?
			$more = false;
			foreach ( $include as $raw ) {
				if ( (int) $raw > $scanned_to && (int) $raw <= $cutoff ) {
					$more = true;
					break;
				}
			}

			return array(
				'ids'        => $out,
				'scanned_to' => $scanned_to,
				'exhausted'  => ! $more,
				'error'      => '',
			);
		}

		global $wpdb;

		$types     = isset( $filter['post_types'] ) && is_array( $filter['post_types'] ) ? $filter['post_types'] : Capabilities::supported_post_types();
		$statuses  = isset( $filter['post_status'] ) && is_array( $filter['post_status'] ) ? $filter['post_status'] : array( 'publish' );
		$type_in   = self::quote_list( $types );
		$status_in = self::quote_list( $statuses );

		$sql    = "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type IN ({$type_in}) AND p.post_status IN ({$status_in}) AND p.ID > %d AND p.ID <= %d";
		$params = array( $cursor, $cutoff );

		if ( array() !== $exclude ) {
			$exclude = array_values( array_unique( array_map( 'intval', $exclude ) ) );
			$exclude = array_filter( $exclude, static fn( int $id ): bool => $id > 0 );
			if ( array() !== $exclude ) {
				$placeholders = implode( ',', array_fill( 0, count( $exclude ), '%d' ) );
				$sql         .= " AND p.ID NOT IN ({$placeholders})";
				foreach ( $exclude as $ex ) {
					$params[] = $ex;
				}
			}
		}

		$search = isset( $filter['search'] ) ? trim( (string) $filter['search'] ) : '';
		if ( '' !== $search ) {
			if ( ctype_digit( $search ) ) {
				$sql     .= ' AND p.ID = %d';
				$params[] = (int) $search;
			} else {
				$sql     .= ' AND p.post_title LIKE %s';
				$params[] = '%' . $wpdb->esc_like( $search ) . '%';
			}
		}

		$author = isset( $filter['author'] ) ? (int) $filter['author'] : 0;
		if ( $author > 0 ) {
			$sql     .= ' AND p.post_author = %d';
			$params[] = $author;
		}

		$date_from = isset( $filter['date_from'] ) ? (string) $filter['date_from'] : '';
		if ( '' !== $date_from ) {
			$sql     .= ' AND p.post_date_gmt >= %s';
			$params[] = gmdate( 'Y-m-d H:i:s', strtotime( $date_from . ' UTC' ) ?: time() );
		}
		$date_to = isset( $filter['date_to'] ) ? (string) $filter['date_to'] : '';
		if ( '' !== $date_to ) {
			$sql     .= ' AND p.post_date_gmt <= %s';
			$params[] = gmdate( 'Y-m-d 23:59:59', strtotime( $date_to . ' UTC' ) ?: time() );
		}

		$tax_join = '';
		$cat      = isset( $filter['category'] ) ? (int) $filter['category'] : 0;
		if ( $cat > 0 ) {
			$tax_join .= " INNER JOIN {$wpdb->term_relationships} trc ON trc.object_id = p.ID INNER JOIN {$wpdb->term_taxonomy} ttc ON ttc.term_taxonomy_id = trc.term_taxonomy_id AND ttc.taxonomy = 'category' AND ttc.term_id = " . $cat;
		}
		$tag = isset( $filter['tag'] ) ? (int) $filter['tag'] : 0;
		if ( $tag > 0 ) {
			$tax_join .= " INNER JOIN {$wpdb->term_relationships} trt ON trt.object_id = p.ID INNER JOIN {$wpdb->term_taxonomy} ttt ON ttt.term_taxonomy_id = trt.term_taxonomy_id AND ttt.taxonomy = 'post_tag' AND ttt.term_id = " . $tag;
		}

		$sql = str_replace( 'FROM ' . $wpdb->posts . ' p', 'FROM ' . $wpdb->posts . ' p' . $tax_join, $sql );
		$sql .= ' ORDER BY p.ID ASC LIMIT %d';
		$params[] = $limit;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$prepared = $wpdb->prepare( $sql, $params );
		if ( ! is_string( $prepared ) ) {
			return array(
				'ids'        => array(),
				'scanned_to' => $cursor,
				'exhausted'  => false,
				'error'      => 'prepare_failed',
			);
		}
		$ids = $wpdb->get_col( $prepared );
		if ( null === $ids && '' !== (string) $wpdb->last_error ) {
			return array(
				'ids'        => array(),
				'scanned_to' => $cursor,
				'exhausted'  => false,
				'error'      => 'query_failed',
			);
		}

		$out        = array();
		$scanned_to = $cursor;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			$scanned_to = max( $scanned_to, $id );
			$out[]      = $id;
		}

		// Exclusion đã trong SQL → exhausted khi số hàng < limit.
		$exhausted = count( $out ) < $limit;
		if ( $exhausted && $scanned_to < $cutoff && array() === $out ) {
			// Không còn ID thỏa filter trong khoảng — nhảy cursor tới cutoff.
			$scanned_to = $cutoff;
		}

		return array(
			'ids'        => $out,
			'scanned_to' => $scanned_to,
			'exhausted'  => $exhausted,
			'error'      => '',
		);
	}

	/**
	 * @param array<string, mixed> $filter
	 */
	private static function types_sql( array $filter ): string {
		$types = isset( $filter['post_types'] ) && is_array( $filter['post_types'] ) ? $filter['post_types'] : Capabilities::supported_post_types();

		return self::quote_list( $types );
	}

	/**
	 * @param list<string>|array<int, mixed> $values
	 */
	private static function quote_list( array $values ): string {
		global $wpdb;

		$parts = array();
		foreach ( $values as $value ) {
			$parts[] = $wpdb->prepare( '%s', (string) $value );
		}
		if ( array() === $parts ) {
			return $wpdb->prepare( '%s', 'post' );
		}

		return implode( ',', $parts );
	}
}
