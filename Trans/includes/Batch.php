<?php
/**
 * Batch dịch hàng loạt (M4).
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trạng thái và cấu hình batch.
 */
final class Batch {

	public const MODE_MISSING  = 'missing';
	public const MODE_OUTDATED = 'outdated';
	public const MODE_SMART    = 'smart';
	public const MODE_RETRY    = 'retry';
	public const MODE_DRY_RUN  = 'dry_run';

	public const STATUS_PREPARING  = 'preparing';
	public const STATUS_ESTIMATING = 'estimating';
	public const STATUS_READY      = 'ready';
	public const STATUS_QUEUED     = 'queued';
	public const STATUS_RUNNING    = 'running';
	public const STATUS_PAUSING    = 'pausing';
	public const STATUS_PAUSED     = 'paused';
	public const STATUS_CANCELLING = 'cancelling';
	public const STATUS_CANCELLED  = 'cancelled';
	public const STATUS_COMPLETED  = 'completed';
	public const STATUS_COMPLETED_ERRORS = 'completed_with_errors';
	public const STATUS_FAILED     = 'failed';

	public const CHUNK = 200;

	/**
	 * @param array{
	 *     mode?: string,
	 *     post_types?: list<string>,
	 *     post_status?: list<string>,
	 *     search?: string,
	 *     category?: int,
	 *     tag?: int,
	 *     author?: int,
	 *     date_from?: string,
	 *     date_to?: string,
	 *     translation_status?: string,
	 *     include_ids?: list<int>,
	 *     exclude_ids?: list<int>,
	 *     selection_mode?: string,
	 *     budget_cap_micros?: int|null,
	 *     concurrency?: int
	 * } $args
	 * @return array<string, mixed>|null
	 */
	public static function create( int $user_id, array $args ): ?array {
		Schema::migrate();
		if ( ! Capabilities::can_manage_bulk( $user_id ) ) {
			return null;
		}

		$mode = isset( $args['mode'] ) ? sanitize_key( (string) $args['mode'] ) : self::MODE_MISSING;
		if ( ! in_array( $mode, array( self::MODE_MISSING, self::MODE_OUTDATED, self::MODE_SMART, self::MODE_RETRY, self::MODE_DRY_RUN ), true ) ) {
			$mode = self::MODE_MISSING;
		}

		$types = isset( $args['post_types'] ) && is_array( $args['post_types'] ) ? $args['post_types'] : Capabilities::bulk_post_types();
		$types = array_values( array_intersect( array_map( 'strval', $types ), Capabilities::bulk_post_types() ) );
		if ( array() === $types ) {
			$types = Capabilities::bulk_post_types();
		}

		$statuses = isset( $args['post_status'] ) && is_array( $args['post_status'] ) ? array_map( 'sanitize_key', $args['post_status'] ) : array( 'publish' );
		$statuses = array_values( array_filter( $statuses ) );
		if ( array() === $statuses ) {
			$statuses = array( 'publish' );
		}

		$selection = isset( $args['selection_mode'] ) ? sanitize_key( (string) $args['selection_mode'] ) : 'query';
		if ( ! in_array( $selection, array( 'query', 'ids' ), true ) ) {
			$selection = 'query';
		}

		$include = self::int_list( $args['include_ids'] ?? array() );
		$exclude = self::int_list( $args['exclude_ids'] ?? array() );

		$filter = array(
			'post_types'         => $types,
			'post_status'        => $statuses,
			'search'             => isset( $args['search'] ) ? sanitize_text_field( (string) $args['search'] ) : '',
			'category'           => isset( $args['category'] ) ? absint( $args['category'] ) : 0,
			'tag'                => isset( $args['tag'] ) ? absint( $args['tag'] ) : 0,
			'author'             => isset( $args['author'] ) ? absint( $args['author'] ) : 0,
			'date_from'          => isset( $args['date_from'] ) ? sanitize_text_field( (string) $args['date_from'] ) : '',
			'date_to'            => isset( $args['date_to'] ) ? sanitize_text_field( (string) $args['date_to'] ) : '',
			'translation_status' => isset( $args['translation_status'] ) ? sanitize_key( (string) $args['translation_status'] ) : 'any',
			'include_ids'        => $include,
		);

		$cutoff          = BatchQuery::resolve_cutoff( $filter, $selection );
		$price           = ModelPrices::for_current();
		$settings_budget = self::default_budget_micros();
		$budget          = array_key_exists( 'budget_cap_micros', $args ) ? $args['budget_cap_micros'] : $settings_budget;
		if ( null !== $budget ) {
			$budget = max( 0, (int) $budget );
			if ( 0 === $budget ) {
				$budget = null;
			}
		}

		$concurrency = isset( $args['concurrency'] ) ? max( 1, min( 8, (int) $args['concurrency'] ) ) : 1;
		$now         = Jobs::now();
		$uuid        = wp_generate_uuid4();

		$config = array(
			'policy_version'       => TRANS_POLICY_VERSION,
			'provider_fingerprint' => FakeProvider::enabled() ? 'fake' : Credentials::job_fingerprint(),
			'model'                => Settings::stored_values()['model'],
			'base_host'            => EndpointPolicy::host( Settings::stored_values()['base_url'] ),
			'fake_provider'        => FakeProvider::enabled(),
		);

		global $wpdb;
		$ok = $wpdb->insert(
			Schema::batches_table(),
			array(
				'uuid'                    => $uuid,
				'created_by'              => $user_id,
				'mode'                    => $mode,
				'status'                  => self::STATUS_PREPARING,
				'filter_json'             => wp_json_encode( $filter ),
				'selection_mode'          => $selection,
				'exclude_ids'             => wp_json_encode( $exclude ),
				'id_cutoff'               => $cutoff,
				'snapshot_cursor'         => 0,
				'estimate_cursor'         => 0,
				'config_json'             => wp_json_encode( $config ),
				'price_snapshot_json'     => null !== $price ? wp_json_encode( $price ) : null,
				'budget_cap_micros'       => $budget,
				'budget_reserved_micros'  => 0,
				'budget_spent_micros'     => 0,
				'budget_unknown_requests' => 0,
				'estimate_confidence'     => 'low',
				'concurrency'             => $concurrency,
				'created_at'              => $now,
				'updated_at'              => $now,
			)
		);
		if ( false === $ok ) {
			return null;
		}

		return self::get( (int) $wpdb->insert_id );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::batches_table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Materialize một chunk. Cursor = ID đã quét; không đánh dấu xong khi SELECT/INSERT lỗi.
	 *
	 * @return array{added: int, scanned_to: int, exhausted: bool, error: string}
	 */
	public static function materialize_chunk( int $batch_id, int $limit = self::CHUNK ): array {
		$empty = array(
			'added'      => 0,
			'scanned_to' => 0,
			'exhausted'  => false,
			'error'      => '',
		);
		$batch = self::get( $batch_id );
		if ( null === $batch || self::STATUS_PREPARING !== (string) $batch['status'] ) {
			$empty['error'] = 'not_preparing';

			return $empty;
		}

		$limit   = max( 1, min( 500, $limit ) );
		$filter  = is_array( $batch['filter'] ) ? $batch['filter'] : array();
		$exclude = is_array( $batch['exclude_ids'] ) ? $batch['exclude_ids'] : array();
		$cursor  = (int) $batch['snapshot_cursor'];
		$cutoff  = (int) $batch['id_cutoff'];
		$mode    = (string) $batch['selection_mode'];

		$page = BatchQuery::next_page( $filter, $mode, $exclude, $cursor, $cutoff, $limit );
		if ( '' !== $page['error'] ) {
			self::update(
				$batch_id,
				array(
					'error_code'    => $page['error'],
					'error_message' => __( 'Snapshot query thất bại; giữ trạng thái preparing để resume.', 'trans' ),
				)
			);
			$empty['error'] = $page['error'];

			return $empty;
		}

		$added      = 0;
		$scanned_to = (int) $page['scanned_to'];
		$insert_ok  = true;
		foreach ( $page['ids'] as $source_id ) {
			$post = get_post( $source_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( ! Capabilities::supports_post_type( $post->post_type ) ) {
				continue;
			}
			$wrote = BatchItems::insert_pending( $batch_id, $post->post_type, $source_id );
			if ( BatchItems::RESULT_ERROR === $wrote ) {
				$insert_ok  = false;
				$scanned_to = max( $cursor, $source_id - 1 );
				break;
			}
			if ( BatchItems::RESULT_INSERTED === $wrote ) {
				++$added;
			}
		}

		$new_cursor = max( $cursor, $scanned_to );
		if ( ! $insert_ok ) {
			if ( ! self::advance_snapshot( $batch_id, $cursor, $new_cursor, false ) ) {
				$empty['error'] = 'concurrent';

				return $empty;
			}
			self::update(
				$batch_id,
				array(
					'total_items'   => BatchItems::count_for_batch( $batch_id ),
					'error_code'    => 'insert_failed',
					'error_message' => __( 'Ghi batch item thất bại; resume từ cursor hiện tại.', 'trans' ),
				)
			);

			return array(
				'added'      => $added,
				'scanned_to' => $new_cursor,
				'exhausted'  => false,
				'error'      => 'insert_failed',
			);
		}

		if ( ! self::advance_snapshot( $batch_id, $cursor, $new_cursor, (bool) $page['exhausted'] ) ) {
			$empty['error']     = 'concurrent';
			$empty['scanned_to'] = $cursor;

			return $empty;
		}
		self::update(
			$batch_id,
			array(
				'total_items'   => BatchItems::count_for_batch( $batch_id ),
				'error_code'    => '',
				'error_message' => '',
			)
		);

		return array(
			'added'      => $added,
			'scanned_to' => $new_cursor,
			'exhausted'  => (bool) $page['exhausted'],
			'error'      => '',
		);
	}

	/**
	 * Tiến snapshot_cursor bằng CAS; khi exhausted chuyển estimating.
	 */
	private static function advance_snapshot( int $batch_id, int $expected_cursor, int $new_cursor, bool $exhausted ): bool {
		global $wpdb;

		$table = Schema::batches_table();
		$now   = Jobs::now();
		if ( $exhausted ) {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET snapshot_cursor = %d, status = %s, estimate_cursor = 0, updated_at = %s WHERE id = %d AND snapshot_cursor = %d AND status = %s",
					$new_cursor,
					self::STATUS_ESTIMATING,
					$now,
					$batch_id,
					$expected_cursor,
					self::STATUS_PREPARING
				)
			);
		} else {
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET snapshot_cursor = %d, updated_at = %s WHERE id = %d AND snapshot_cursor = %d AND status = %s",
					$new_cursor,
					$now,
					$batch_id,
					$expected_cursor,
					self::STATUS_PREPARING
				)
			);
		}

		return 1 === (int) $updated;
	}

	/**
	 * Chạy materialize đến hết (hoặc max_chunks lần).
	 */
	public static function materialize_all( int $batch_id, int $max_chunks = 100 ): int {
		$total = 0;
		for ( $i = 0; $i < $max_chunks; $i++ ) {
			$batch = self::get( $batch_id );
			if ( null === $batch || self::STATUS_PREPARING !== (string) $batch['status'] ) {
				break;
			}
			$result = self::materialize_chunk( $batch_id );
			$total += (int) $result['added'];
			if ( '' !== $result['error'] && 'concurrent' !== $result['error'] ) {
				break;
			}
			if ( $result['exhausted'] ) {
				break;
			}
			if ( 0 === (int) $result['added'] && ! $result['exhausted'] && '' === $result['error'] ) {
				// Cursor tiến nhưng không chọn item — tiếp tục đến exhausted.
				continue;
			}
		}

		return $total;
	}

	/**
	 * Snapshot đã xong (đang estimate hoặc đã sẵn sàng trở đi).
	 */
	public static function snapshot_done( array $batch ): bool {
		$status = (string) $batch['status'];

		return ! in_array( $status, array( self::STATUS_PREPARING, self::STATUS_FAILED ), true )
			|| ( (int) $batch['snapshot_cursor'] >= (int) $batch['id_cutoff'] && (int) $batch['id_cutoff'] > 0 && self::STATUS_PREPARING !== $status );
	}

	/**
	 * Estimate đã ghi xong và status ready+.
	 */
	public static function estimate_done( array $batch ): bool {
		return in_array(
			(string) $batch['status'],
			array(
				self::STATUS_READY,
				self::STATUS_QUEUED,
				self::STATUS_RUNNING,
				self::STATUS_PAUSING,
				self::STATUS_PAUSED,
				self::STATUS_CANCELLING,
				self::STATUS_CANCELLED,
				self::STATUS_COMPLETED,
				self::STATUS_COMPLETED_ERRORS,
			),
			true
		);
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public static function update( int $id, array $fields ): bool {
		global $wpdb;

		$allowed = array(
			'status', 'snapshot_cursor', 'estimate_cursor', 'total_items', 'planned_translate', 'planned_propose', 'planned_skip',
			'done_ok', 'done_skip', 'done_failed', 'done_cancelled',
			'segments_est', 'cache_hits_est', 'tokens_in_est', 'tokens_out_est', 'cost_est_micros', 'estimate_confidence',
			'budget_cap_micros', 'budget_reserved_micros', 'budget_spent_micros', 'budget_unknown_requests',
			'price_snapshot_json', 'config_json', 'updated_at', 'error_code', 'error_message',
			'pause_requested', 'cancel_requested', 'last_runner_at', 'started_at', 'finished_at',
		);
		$data = array();
		$fmt  = array();
		foreach ( $fields as $key => $value ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}
			$data[ $key ] = $value;
			if ( null === $value || is_int( $value ) ) {
				$fmt[] = '%d';
			} else {
				$fmt[] = '%s';
			}
		}
		if ( array() === $data ) {
			return false;
		}
		if ( ! isset( $data['updated_at'] ) ) {
			$data['updated_at'] = Jobs::now();
			$fmt[]              = '%s';
		}

		return false !== $wpdb->update( Schema::batches_table(), $data, array( 'id' => $id ), $fmt, array( '%d' ) );
	}

	/**
	 * CAS cột cursor (tránh hai materialize chồng).
	 */
	public static function cas_cursor( int $batch_id, string $column, int $expected, int $next ): bool {
		if ( ! in_array( $column, array( 'snapshot_cursor', 'estimate_cursor' ), true ) ) {
			return false;
		}
		global $wpdb;
		$table = Schema::batches_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET {$column} = %d, updated_at = %s WHERE id = %d AND {$column} = %d",
				$next,
				Jobs::now(),
				$batch_id,
				$expected
			)
		);

		return 1 === (int) $updated;
	}

	/**
	 * Gate Start cho Fake và live.
	 *
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function start_gate( array $batch ): array {
		$status = (string) $batch['status'];
		if ( self::STATUS_PREPARING === $status ) {
			return array(
				'ok'      => false,
				'code'    => 'snapshot_incomplete',
				'message' => __( 'Snapshot chưa hoàn tất.', 'trans' ),
			);
		}
		if ( self::STATUS_ESTIMATING === $status ) {
			return array(
				'ok'      => false,
				'code'    => 'estimate_incomplete',
				'message' => __( 'Estimate chưa hoàn tất.', 'trans' ),
			);
		}
		if ( self::STATUS_READY !== $status ) {
			return array(
				'ok'      => false,
				'code'    => 'not_ready',
				'message' => __( 'Batch không ở trạng thái ready (đang chuẩn bị, đang chạy, hoặc đã kết thúc).', 'trans' ),
			);
		}
		if ( self::MODE_DRY_RUN === (string) $batch['mode'] ) {
			return array(
				'ok'      => false,
				'code'    => 'dry_run_only',
				'message' => __( 'Batch dry-run-only không được Start.', 'trans' ),
			);
		}
		if ( (int) $batch['total_items'] <= 0 ) {
			return array(
				'ok'      => false,
				'code'    => 'empty_batch',
				'message' => __( 'Batch rỗng — không có item để dispatch.', 'trans' ),
			);
		}
		$work = (int) $batch['planned_translate'] + (int) $batch['planned_propose'];
		if ( $work <= 0 ) {
			return array(
				'ok'      => false,
				'code'    => 'nothing_to_do',
				'message' => __( 'Không còn item translate/propose sau dry-run.', 'trans' ),
			);
		}

		$config = is_array( $batch['config'] ?? null ) ? $batch['config'] : array();
		$drift  = self::config_drift( $batch );
		if ( '' !== $drift ) {
			return array(
				'ok'      => false,
				'code'    => $drift,
				'message' => __( 'Provider, model hoặc chế độ fake/live đã đổi sau dry-run. Hãy review lại trước khi Start.', 'trans' ),
			);
		}

		$fake = ! empty( $config['fake_provider'] );
		if ( $fake ) {
			if ( ! FakeProvider::enabled() ) {
				return array(
					'ok'      => false,
					'code'    => 'fake_mode_drift',
					'message' => __( 'Batch được tạo với FakeProvider nhưng hiện đang live. Review lại.', 'trans' ),
				);
			}

			return array(
				'ok'      => true,
				'code'    => 'ok',
				'message' => '',
			);
		}

		if ( FakeProvider::enabled() ) {
			return array(
				'ok'      => false,
				'code'    => 'live_mode_drift',
				'message' => __( 'Batch live nhưng hiện FakeProvider đang bật. Review lại.', 'trans' ),
			);
		}

		$cap = $batch['budget_cap_micros'] ?? null;
		if ( null === $cap || (int) $cap <= 0 ) {
			return array(
				'ok'      => false,
				'code'    => 'budget_required',
				'message' => __( 'Live API cần budget cap dương trước khi Start.', 'trans' ),
			);
		}

		$price = is_array( $batch['price_snapshot'] ?? null ) ? $batch['price_snapshot'] : null;
		if ( null === $price ) {
			return array(
				'ok'      => false,
				'code'    => 'price_missing',
				'message' => __( 'Thiếu snapshot giá model cho batch.', 'trans' ),
			);
		}
		$cfg_model = (string) ( $config['model'] ?? '' );
		$cfg_host  = (string) ( $config['base_host'] ?? '' );
		if ( (string) ( $price['model'] ?? '' ) !== $cfg_model || 0 !== strcasecmp( (string) ( $price['provider'] ?? '' ), $cfg_host ) ) {
			return array(
				'ok'      => false,
				'code'    => 'price_mismatch',
				'message' => __( 'Giá snapshot không khớp provider/model đã lưu trong batch.', 'trans' ),
			);
		}
		$in  = (float) ( $price['input_per_mtok'] ?? 0 );
		$out = (float) ( $price['output_per_mtok'] ?? 0 );
		if ( $in <= 0 && $out <= 0 ) {
			return array(
				'ok'      => false,
				'code'    => 'price_zero',
				'message' => __( 'Giá đã cấu hình là 0 — không hợp lệ cho Start live (khác với thiếu giá).', 'trans' ),
			);
		}

		// M4.3 đã có reservation/đối soát HTTP; Start live vẫn khóa đến pilot Agnes.
		return array(
			'ok'      => false,
			'code'    => 'live_budget_lock',
			'message' => __( 'Start live vẫn khóa (live_budget_lock). Reservation HTTP đã sẵn; chờ nghiệm thu pilot.', 'trans' ),
		);
	}

	/**
	 * @return string mã drift hoặc '' nếu khớp.
	 */
	public static function config_drift( array $batch ): string {
		$config = is_array( $batch['config'] ?? null ) ? $batch['config'] : array();
		$fake   = ! empty( $config['fake_provider'] );
		if ( $fake !== FakeProvider::enabled() ) {
			if ( ! (bool) apply_filters( 'trans_ignore_provider_mode_drift', false, $batch ) ) {
				return 'provider_mode_drift';
			}
		}
		if ( $fake ) {
			return '';
		}
		$model = Settings::stored_values()['model'];
		$host  = EndpointPolicy::host( Settings::stored_values()['base_url'] );
		if ( (string) ( $config['model'] ?? '' ) !== $model ) {
			return 'model_drift';
		}
		if ( 0 !== strcasecmp( (string) ( $config['base_host'] ?? '' ), $host ) ) {
			return 'host_drift';
		}
		$stored_fp = (string) ( $config['provider_fingerprint'] ?? '' );
		$current   = Credentials::job_fingerprint();
		if ( '' !== $stored_fp && ( strlen( $stored_fp ) !== strlen( $current ) || ! hash_equals( $stored_fp, $current ) ) ) {
			return 'fingerprint_drift';
		}

		return '';
	}

	public static function default_budget_micros(): ?int {
		$raw = get_option( 'trans_default_budget_micros', '' );
		if ( '' === $raw || null === $raw ) {
			return null;
		}
		$n = (int) $raw;

		return $n > 0 ? $n : null;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$row['filter']         = json_decode( (string) ( $row['filter_json'] ?? '' ), true );
		$row['exclude_ids']    = json_decode( (string) ( $row['exclude_ids'] ?? '' ), true );
		$row['config']         = json_decode( (string) ( $row['config_json'] ?? '' ), true );
		$row['price_snapshot'] = json_decode( (string) ( $row['price_snapshot_json'] ?? '' ), true );
		if ( ! is_array( $row['filter'] ) ) {
			$row['filter'] = array();
		}
		if ( ! is_array( $row['exclude_ids'] ) ) {
			$row['exclude_ids'] = array();
		}
		if ( ! is_array( $row['config'] ) ) {
			$row['config'] = array();
		}
		if ( ! is_array( $row['price_snapshot'] ) ) {
			$row['price_snapshot'] = null;
		}
		if ( ! isset( $row['estimate_cursor'] ) ) {
			$row['estimate_cursor'] = 0;
		}

		return $row;
	}

	/**
	 * @param mixed $value
	 * @return list<int>
	 */
	private static function int_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$out = array();
		foreach ( $value as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$out[ $id ] = $id;
			}
		}

		return array_values( $out );
	}
}
