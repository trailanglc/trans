<?php
/**
 * Nhóm enqueue nhỏ (không phải Bulk M4).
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

final class QueueGroups {

	public const MODE_MISSING = 'missing';
	public const MODE_PROPOSE = 'propose';

	public const STATUS_OPEN       = 'open';
	public const STATUS_COMPLETED  = 'completed';

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::queue_groups_table() . ' WHERE id = %d LIMIT 1',
				$id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function create( int $user_id, string $mode, int $skipped ): ?array {
		global $wpdb;

		$now = Jobs::now();
		$ok  = $wpdb->insert(
			Schema::queue_groups_table(),
			array(
				'created_by'  => $user_id,
				'mode'        => $mode,
				'status'      => self::STATUS_OPEN,
				'waiting'     => 0,
				'running'     => 0,
				'done_ok'     => 0,
				'done_failed' => 0,
				'skipped'     => max( 0, $skipped ),
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s' )
		);
		if ( false === $ok ) {
			return null;
		}

		return self::get( (int) $wpdb->insert_id );
	}

	public static function sync_counters( int $group_id ): void {
		if ( $group_id <= 0 ) {
			return;
		}
		global $wpdb;

		$table = Schema::jobs_table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM(CASE WHEN status IN (%s, %s) THEN 1 ELSE 0 END) AS waiting,
					SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS running,
					SUM(CASE WHEN status = %s THEN 1 ELSE 0 END) AS done_ok,
					SUM(CASE WHEN status IN (%s, %s, %s, %s) THEN 1 ELSE 0 END) AS done_failed
				FROM {$table} WHERE group_id = %d",
				Jobs::PENDING,
				Jobs::RETRY,
				Jobs::RUNNING,
				Jobs::COMPLETED,
				Jobs::FAILED,
				Jobs::STALE,
				Jobs::CONFLICT,
				Jobs::RECONCILE,
				$group_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return;
		}
		$waiting = (int) ( $row['waiting'] ?? 0 );
		$running = (int) ( $row['running'] ?? 0 );
		$done_ok = (int) ( $row['done_ok'] ?? 0 );
		$failed  = (int) ( $row['done_failed'] ?? 0 );
		$status  = ( $waiting + $running ) > 0 ? self::STATUS_OPEN : self::STATUS_COMPLETED;

		$wpdb->update(
			Schema::queue_groups_table(),
			array(
				'waiting'     => $waiting,
				'running'     => $running,
				'done_ok'     => $done_ok,
				'done_failed' => $failed,
				'status'      => $status,
				'updated_at'  => Jobs::now(),
			),
			array( 'id' => $group_id ),
			array( '%d', '%d', '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}
}
