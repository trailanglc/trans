<?php
/**
 * Dry-run classify mục xếp hàng / bỏ qua (không gọi API dịch; không tính chi phí).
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

final class BatchEstimate {

	/**
	 * Phân loại và ước lượng toàn batch (chunk items). Trả về counters.
	 *
	 * @return array{
	 *     planned_translate: int,
	 *     planned_propose: int,
	 *     planned_skip: int,
	 *     segments_est: int,
	 *     cache_hits_est: int,
	 *     tokens_in_est: int,
	 *     tokens_out_est: int,
	 *     cost_est_micros: int|null,
	 *     estimate_confidence: string
	 * }
	 */
	/**
	 * Estimate một chunk (resume được). Khi hết item → status ready.
	 *
	 * @return array{
	 *     planned_translate: int,
	 *     planned_propose: int,
	 *     planned_skip: int,
	 *     segments_est: int,
	 *     cache_hits_est: int,
	 *     tokens_in_est: int,
	 *     tokens_out_est: int,
	 *     cost_est_micros: int|null,
	 *     estimate_confidence: string,
	 *     done: bool,
	 *     error: string
	 * }
	 */
	public static function run_chunk( int $batch_id, int $limit = 100 ): array {
		$batch = Batch::get( $batch_id );
		$stats = self::empty_result();
		$stats['done']  = false;
		$stats['error'] = '';
		if ( null === $batch ) {
			$stats['error'] = 'missing_batch';

			return $stats;
		}
		$status = (string) $batch['status'];
		if ( Batch::STATUS_READY === $status ) {
			$stats['done']                = true;
			$stats['planned_translate']   = (int) $batch['planned_translate'];
			$stats['planned_propose']     = (int) $batch['planned_propose'];
			$stats['planned_skip']        = (int) $batch['planned_skip'];
			$stats['segments_est']        = (int) $batch['segments_est'];
			$stats['cache_hits_est']      = (int) $batch['cache_hits_est'];
			$stats['tokens_in_est']       = (int) $batch['tokens_in_est'];
			$stats['tokens_out_est']      = (int) $batch['tokens_out_est'];
			$stats['cost_est_micros']     = null !== $batch['cost_est_micros'] && '' !== $batch['cost_est_micros'] ? (int) $batch['cost_est_micros'] : null;
			$stats['estimate_confidence'] = (string) $batch['estimate_confidence'];

			return $stats;
		}
		if ( Batch::STATUS_ESTIMATING !== $status && Batch::STATUS_PREPARING !== $status ) {
			$stats['error'] = 'bad_status';

			return $stats;
		}
		if ( Batch::STATUS_PREPARING === $status ) {
			$stats['error'] = 'snapshot_incomplete';

			return $stats;
		}

		$mode   = (string) $batch['mode'];
		$after  = (int) ( $batch['estimate_cursor'] ?? 0 );
		$limit  = max( 1, min( 500, $limit ) );
		$rows   = BatchItems::page( $batch_id, $after, $limit );
		$last   = $after;
		$chunk_t = 0;
		$chunk_p = 0;
		$chunk_s = 0;
		$chunk_seg = 0;
		$chunk_hit = 0;
		$chunk_in  = 0;
		$chunk_out = 0;

		foreach ( $rows as $row ) {
			$last = (int) $row['id'];
			$one  = self::classify_item( $row, $mode );
			BatchItems::update(
				(int) $row['id'],
				array(
					'planned_action' => $one['action'],
					'status'         => BatchItems::ACTION_SKIP === $one['action'] ? BatchItems::STATUS_SKIPPED : BatchItems::STATUS_PENDING,
					'skip_code'      => $one['skip_code'],
					'source_hash'    => $one['source_hash'],
					'target_id'      => $one['target_id'] > 0 ? $one['target_id'] : null,
				)
			);
			if ( BatchItems::ACTION_TRANSLATE === $one['action'] ) {
				++$chunk_t;
			} elseif ( BatchItems::ACTION_PROPOSE === $one['action'] ) {
				++$chunk_p;
			} else {
				++$chunk_s;
			}
			$chunk_seg += $one['segments'];
			$chunk_hit += $one['cache_hits'];
			$chunk_in  += $one['tokens_in'];
			$chunk_out += $one['tokens_out'];
		}

		$done = count( $rows ) < $limit;
		if ( ! Batch::cas_cursor( $batch_id, 'estimate_cursor', $after, $last ) && $last !== $after ) {
			$stats['error'] = 'concurrent';

			return $stats;
		}

		$planned_t = (int) $batch['planned_translate'] + $chunk_t;
		$planned_p = (int) $batch['planned_propose'] + $chunk_p;
		$planned_s = (int) $batch['planned_skip'] + $chunk_s;
		$seg       = (int) $batch['segments_est'] + $chunk_seg;
		$hits      = (int) $batch['cache_hits_est'] + $chunk_hit;
		$tin       = (int) $batch['tokens_in_est'] + $chunk_in;
		$tout      = (int) $batch['tokens_out_est'] + $chunk_out;

		// Không tính chi phí/giá — dry-run chỉ phục vụ đếm mục xếp hàng / bỏ qua.
		$sampled = $planned_t + $planned_p + $planned_s;
		$conf    = $sampled <= 20 ? 'high' : 'medium';
		if ( $seg > 5000 ) {
			$conf = 'low';
		}

		$fields = array(
			'planned_translate'   => $planned_t,
			'planned_propose'     => $planned_p,
			'planned_skip'        => $planned_s,
			'segments_est'        => $seg,
			'cache_hits_est'      => $hits,
			'tokens_in_est'       => $tin,
			'tokens_out_est'      => $tout,
			'cost_est_micros'     => null,
			'estimate_confidence' => $conf,
		);
		if ( $done ) {
			$fields['status'] = Batch::STATUS_READY;
		}
		Batch::update( $batch_id, $fields );

		$stats['planned_translate']   = $planned_t;
		$stats['planned_propose']     = $planned_p;
		$stats['planned_skip']        = $planned_s;
		$stats['segments_est']        = $seg;
		$stats['cache_hits_est']      = $hits;
		$stats['tokens_in_est']       = $tin;
		$stats['tokens_out_est']      = $tout;
		$stats['cost_est_micros']     = null;
		$stats['estimate_confidence'] = $conf;
		$stats['done']                = $done;

		return $stats;
	}

	/**
	 * Chạy estimate đến hết.
	 *
	 * @return array{
	 *     planned_translate: int,
	 *     planned_propose: int,
	 *     planned_skip: int,
	 *     segments_est: int,
	 *     cache_hits_est: int,
	 *     tokens_in_est: int,
	 *     tokens_out_est: int,
	 *     cost_est_micros: int|null,
	 *     estimate_confidence: string
	 * }
	 */
	public static function run( int $batch_id ): array {
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return self::empty_result();
		}
		if ( Batch::STATUS_PREPARING === (string) $batch['status'] ) {
			Batch::materialize_all( $batch_id );
			$batch = Batch::get( $batch_id );
		}
		if ( is_array( $batch ) && Batch::STATUS_ESTIMATING === (string) $batch['status'] ) {
			// Reset counters khi bắt đầu estimate từ đầu (cursor 0).
			if ( 0 === (int) ( $batch['estimate_cursor'] ?? 0 ) ) {
				Batch::update(
					$batch_id,
					array(
						'planned_translate' => 0,
						'planned_propose'   => 0,
						'planned_skip'      => 0,
						'segments_est'      => 0,
						'cache_hits_est'    => 0,
						'tokens_in_est'     => 0,
						'tokens_out_est'    => 0,
						'cost_est_micros'   => null,
					)
				);
			}
		}
		for ( $i = 0; $i < 500; $i++ ) {
			$chunk = self::run_chunk( $batch_id, 100 );
			if ( '' !== $chunk['error'] && 'concurrent' !== $chunk['error'] ) {
				break;
			}
			if ( ! empty( $chunk['done'] ) ) {
				unset( $chunk['done'], $chunk['error'] );

				return $chunk;
			}
		}
		$fresh = Batch::get( $batch_id );
		if ( null === $fresh ) {
			return self::empty_result();
		}

		return array(
			'planned_translate'   => (int) $fresh['planned_translate'],
			'planned_propose'     => (int) $fresh['planned_propose'],
			'planned_skip'        => (int) $fresh['planned_skip'],
			'segments_est'        => (int) $fresh['segments_est'],
			'cache_hits_est'      => (int) $fresh['cache_hits_est'],
			'tokens_in_est'       => (int) $fresh['tokens_in_est'],
			'tokens_out_est'      => (int) $fresh['tokens_out_est'],
			'cost_est_micros'     => null !== $fresh['cost_est_micros'] && '' !== $fresh['cost_est_micros'] ? (int) $fresh['cost_est_micros'] : null,
			'estimate_confidence' => (string) $fresh['estimate_confidence'],
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{action: string, skip_code: string, source_hash: string, target_id: int, segments: int, cache_hits: int, tokens_in: int, tokens_out: int}
	 */
	public static function classify_item( array $row, string $mode ): array {
		$source_id = (int) $row['source_id'];
		$post      = get_post( $source_id );
		$empty     = array(
			'action'      => BatchItems::ACTION_SKIP,
			'skip_code'   => 'missing_source',
			'source_hash' => '',
			'target_id'   => 0,
			'segments'    => 0,
			'cache_hits'  => 0,
			'tokens_in'   => 0,
			'tokens_out'  => 0,
		);
		if ( ! $post instanceof \WP_Post ) {
			return $empty;
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			$empty['skip_code'] = 'invalid_status';

			return $empty;
		}

		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			$empty['skip_code'] = 'not_ready';

			return $empty;
		}
		if ( SiteStatus::SOURCE_SLUG !== $map->language( $source_id ) ) {
			$empty['skip_code'] = 'wrong_language';

			return $empty;
		}

		$hash   = Fingerprint::of_source( $post );
		$linked = $map->translation( $source_id, SiteStatus::TARGET_SLUG );
		$target = null !== $linked && get_post( $linked ) ? (int) $linked : 0;

		// Proposal đang chờ: skip. Job mở: vẫn classify để dispatcher gắn job (không nhân đôi).
		if ( $target > 0 ) {
			$pending = Proposals::pending_for_target( $target );
			if ( null !== $pending ) {
				return array(
					'action'      => BatchItems::ACTION_SKIP,
					'skip_code'   => 'proposal_pending',
					'source_hash' => $hash,
					'target_id'   => $target,
					'segments'    => 0,
					'cache_hits'  => 0,
					'tokens_in'   => 0,
					'tokens_out'  => 0,
				);
			}
		}

		$action    = BatchItems::ACTION_SKIP;
		$skip_code = 'unchanged';
		if ( Batch::MODE_MISSING === $mode || Batch::MODE_DRY_RUN === $mode ) {
			if ( $target <= 0 ) {
				$action    = BatchItems::ACTION_TRANSLATE;
				$skip_code = '';
			} else {
				$skip_code = 'already_translated';
			}
		} elseif ( Batch::MODE_OUTDATED === $mode ) {
			if ( $target <= 0 ) {
				$skip_code = 'no_target';
			} else {
				$target_row = self::target_row( $post->post_type, $source_id );
				$applied    = is_array( $target_row ) ? (string) ( $target_row['applied_source_hash'] ?? '' ) : '';
				$state      = Fingerprint::applied_source_state( $applied, $post );
				if ( 'current' === $state || 'legacy_seo' === $state ) {
					// legacy_seo: baseline cũ gồm Rank Math nhưng nội dung chưa đổi — không đề xuất vì SEO.
					$skip_code = 'unchanged';
				} elseif ( 'missing' === $state ) {
					// Legacy không có baseline — không backfill từ nguồn hiện tại.
					$skip_code = 'legacy_no_baseline';
				} else {
					$action    = BatchItems::ACTION_PROPOSE;
					$skip_code = '';
				}
			}
		} elseif ( Batch::MODE_SMART === $mode ) {
			if ( $target <= 0 ) {
				$action    = BatchItems::ACTION_TRANSLATE;
				$skip_code = '';
			} else {
				$target_row = self::target_row( $post->post_type, $source_id );
				$applied    = is_array( $target_row ) ? (string) ( $target_row['applied_source_hash'] ?? '' ) : '';
				$state      = Fingerprint::applied_source_state( $applied, $post );
				if ( 'current' === $state || 'legacy_seo' === $state ) {
					$skip_code = 'unchanged';
				} elseif ( 'missing' === $state ) {
					$skip_code = 'legacy_no_baseline';
				} else {
					$action    = BatchItems::ACTION_PROPOSE;
					$skip_code = '';
				}
			}
		}

		$est = array(
			'segments'   => 0,
			'cache_hits' => 0,
			'tokens_in'  => 0,
			'tokens_out' => 0,
		);
		if ( BatchItems::ACTION_SKIP !== $action ) {
			$est = self::estimate_post( $post, BatchItems::ACTION_PROPOSE === $action );
		}

		return array(
			'action'      => $action,
			'skip_code'   => $skip_code,
			'source_hash' => $hash,
			'target_id'   => $target,
			'segments'    => $est['segments'],
			'cache_hits'  => $est['cache_hits'],
			'tokens_in'   => $est['tokens_in'],
			'tokens_out'  => $est['tokens_out'],
		);
	}

	/**
	 * @return array{segments: int, cache_hits: int, tokens_in: int, tokens_out: int}
	 */
	private static function estimate_post( \WP_Post $post, bool $fresh = false ): array {
		$fields = array( 'title' => (string) $post->post_title, 'excerpt' => (string) $post->post_excerpt, 'content' => (string) $post->post_content );
		$segments = array_merge( Segments::collect( $fields['title'], $fields['excerpt'], $fields['content'] ), ImageAlt::collect_media_segments( $post )['segments'] );
		$document = TranslationContext::document( $segments, TranslationContext::rank_math( (int) $post->ID ), (string) $post->post_type );
		$mode = FakeProvider::enabled() ? Translator::MODE_FAKE : Translator::MODE_LIVE;
		$keywords = Translator::resolve_keywords( $document, $mode, $fresh, true );
		$hits = $keywords['hits'];
		$miss_chars = 0;
		$local_context_chars = 0;
		foreach ( $segments as $segment ) {
			$length = strlen( (string) $segment['text'] );
			$cached = ! $fresh && $keywords['ok'] ? SegmentCache::get( TranslationContext::cache_key( $segment, $keywords['document'] ) ) : null;
			if ( is_string( $cached ) && TranslationQuality::check_segment( $segment, $cached, $mode )['ok'] ) {
				++$hits;
			} else {
				$miss_chars += $length;
				$local_context_chars += strlen( (string) $segment['context'] ) + strlen( (string) ( $segment['paragraph_context'] ?? '' ) ) + 32;
			}
		}
		$seg_count = count( $segments ) + $keywords['count'];
		$keyword_chars = strlen( implode( ' ', $document['keywords'] ) );
		$miss_chars += $keywords['count'] > $keywords['hits'] ? $keyword_chars : 0;
		$context_chars = strlen( (string) wp_json_encode( $document, JSON_UNESCAPED_UNICODE ) ) + strlen( TranslationPrompt::TRANSLATE );
		// Approximate context overhead (at least one request if cache misses).
		$tokens_in = $miss_chars > 0 ? (int) ceil( ( $miss_chars + $local_context_chars + max( 1, (int) ceil( ( $miss_chars + $local_context_chars ) / 3000 ) ) * $context_chars ) / 4 ) : 0;
		$tokens_out = (int) ceil( $miss_chars / 4 );
		if ( 'high' === ( Settings::stored_values()['quality_mode'] ?? 'standard' ) ) {
			$tokens_in = 2 * $tokens_in + $tokens_out;
			$tokens_out *= 2;
		}

		return array(
			'segments'   => $seg_count,
			'cache_hits' => $hits,
			'tokens_in'  => $tokens_in,
			'tokens_out' => $tokens_out,
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function target_row( string $object_type, int $source_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::targets_table() . ' WHERE object_type = %s AND source_id = %d AND target_lang = %s',
				$object_type,
				$source_id,
				SiteStatus::TARGET_SLUG
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array{planned_translate: int, planned_propose: int, planned_skip: int, segments_est: int, cache_hits_est: int, tokens_in_est: int, tokens_out_est: int, cost_est_micros: int|null, estimate_confidence: string}
	 */
	/**
	 * @return array{planned_translate: int, planned_propose: int, planned_skip: int, segments_est: int, cache_hits_est: int, tokens_in_est: int, tokens_out_est: int, cost_est_micros: int|null, estimate_confidence: string}
	 */
	private static function empty_result(): array {
		return array(
			'planned_translate'   => 0,
			'planned_propose'     => 0,
			'planned_skip'        => 0,
			'segments_est'        => 0,
			'cache_hits_est'      => 0,
			'tokens_in_est'       => 0,
			'tokens_out_est'      => 0,
			'cost_est_micros'     => null,
			'estimate_confidence' => 'low',
		);
	}
}
