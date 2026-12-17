<?php
/**
 * Item trong batch M4.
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

final class BatchItems {

	public const ACTION_TRANSLATE = 'translate';
	public const ACTION_PROPOSE   = 'propose';
	public const ACTION_SKIP      = 'skip';

	public const STATUS_PENDING   = 'pending';
	public const STATUS_QUEUED    = 'queued';
	public const STATUS_RUNNING   = 'running';
	public const STATUS_OK        = 'ok';
	public const STATUS_SKIPPED   = 'skipped';
	public const STATUS_FAILED    = 'failed';
	public const STATUS_CANCELLED = 'cancelled';

	public const RESULT_INSERTED  = 'inserted';
	public const RESULT_DUPLICATE = 'duplicate';
	public const RESULT_ERROR     = 'error';

	/**
	 * @return self::RESULT_*
	 */
	public static function insert_pending( int $batch_id, string $object_type, int $source_id ): string {
		global $wpdb;

		if ( self::exists( $batch_id, $object_type, $source_id ) ) {
			return self::RESULT_DUPLICATE;
		}

		$now = Jobs::now();
		$ok  = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO ' . Schema::batch_items_table() . ' (batch_id, object_type, source_id, planned_action, status, created_at, updated_at) VALUES (%d, %s, %d, %s, %s, %s, %s)',
				$batch_id,
				$object_type,
				$source_id,
				self::ACTION_SKIP,
				self::STATUS_PENDING,
				$now,
				$now
			)
		);
		if ( false === $ok ) {
			return self::RESULT_ERROR;
		}
		if ( (int) $ok > 0 ) {
			return self::RESULT_INSERTED;
		}

		return self::exists( $batch_id, $object_type, $source_id ) ? self::RESULT_DUPLICATE : self::RESULT_ERROR;
	}

	public static function exists( int $batch_id, string $object_type, int $source_id ): bool {
		global $wpdb;

		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . Schema::batch_items_table() . ' WHERE batch_id = %d AND object_type = %s AND source_id = %d LIMIT 1',
				$batch_id,
				$object_type,
				$source_id
			)
		);

		return null !== $id && (int) $id > 0;
	}

	public static function count_for_batch( int $batch_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::batch_items_table() . ' WHERE batch_id = %d', $batch_id )
		);
	}

	/**
	 * @return array<string, int>
	 */
	public static function count_by_status( int $batch_id ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT status, COUNT(*) AS c FROM ' . Schema::batch_items_table() . ' WHERE batch_id = %d GROUP BY status',
				$batch_id
			),
			ARRAY_A
		);
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['c'];
		}

		return $out;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public static function page( int $batch_id, int $after_id, int $limit ): array {
		global $wpdb;

		$limit = max( 1, min( 500, $limit ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::batch_items_table() . ' WHERE batch_id = %d AND id > %d ORDER BY id ASC LIMIT %d',
				$batch_id,
				$after_id,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Item chờ enqueue (translate/propose, chưa có job).
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function pending_dispatch( int $batch_id, int $limit ): array {
		global $wpdb;

		$limit = max( 1, min( 100, $limit ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::batch_items_table() . ' WHERE batch_id = %d AND status = %s AND planned_action IN (%s, %s) AND (job_id IS NULL OR job_id = 0) ORDER BY id ASC LIMIT %d',
				$batch_id,
				self::STATUS_PENDING,
				self::ACTION_TRANSLATE,
				self::ACTION_PROPOSE,
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Gắn job_id một lần (chịu retry / race).
	 */
	public static function link_job( int $item_id, int $job_id ): bool {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::batch_items_table() . ' SET job_id = %d, status = %s, updated_at = %s WHERE id = %d AND (job_id IS NULL OR job_id = 0 OR job_id = %d)',
				$job_id,
				self::STATUS_QUEUED,
				Jobs::now(),
				$item_id,
				$job_id
			)
		);

		return (int) $updated > 0;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function by_job( int $job_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::batch_items_table() . ' WHERE job_id = %d ORDER BY id DESC LIMIT 1', $job_id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	public static function update( int $id, array $fields ): bool {
		global $wpdb;

		$data = array();
		$fmt  = array();
		foreach ( $fields as $key => $value ) {
			if ( ! in_array( $key, array( 'planned_action', 'status', 'skip_code', 'result_code', 'source_hash', 'target_id', 'job_id', 'proposal_id', 'usage_json', 'error_message', 'updated_at' ), true ) ) {
				continue;
			}
			$data[ $key ] = $value;
			$fmt[]        = is_int( $value ) || null === $value ? '%d' : '%s';
		}
		if ( array() === $data ) {
			return false;
		}
		$data['updated_at'] = Jobs::now();
		$fmt[]              = '%s';

		return false !== $wpdb->update( Schema::batch_items_table(), $data, array( 'id' => $id ), $fmt, array( '%d' ) );
	}

	/**
	 * Hủy item chưa chạy; giữ draft/proposal đã tạo.
	 */
	public static function cancel_pending( int $batch_id ): int {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::batch_items_table() . ' SET status = %s, updated_at = %s WHERE batch_id = %d AND status IN (%s, %s) AND (job_id IS NULL OR job_id = 0)',
				self::STATUS_CANCELLED,
				Jobs::now(),
				$batch_id,
				self::STATUS_PENDING,
				self::STATUS_QUEUED
			)
		);

		return max( 0, (int) $updated );
	}

	public static function delete_for_batch( int $batch_id ): void {
		global $wpdb;

		$wpdb->delete( Schema::batch_items_table(), array( 'batch_id' => $batch_id ), array( '%d' ) );
	}
}
