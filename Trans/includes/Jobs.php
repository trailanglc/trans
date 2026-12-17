<?php
/**
 * Bảng target/job và claim có thời hạn.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lưu hàng đợi. Mọi câu lệnh ghi đều ràng buộc bằng prepare.
 */
final class Jobs {

	public const PENDING   = 'pending';
	public const RUNNING   = 'running';
	public const RETRY     = 'retry';
	public const FAILED    = 'failed';
	public const COMPLETED = 'completed';
	public const STALE     = 'stale';
	public const CONFLICT  = 'conflict';
	public const RECONCILE = 'reconcile';

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	public static function lease_seconds(): int {
		$seconds = (int) apply_filters( 'trans_job_lease_seconds', 120 );

		return max( 1, $seconds );
	}

	public static function token(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	public static function run_slug( string $token ): string {
		return 'trans-run-' . $token;
	}

	public static function marker( string $token ): string {
		return '<!--trans-run:' . $token . '-->';
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function target( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::targets_table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function job( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::jobs_table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public static function ensure_target( string $object_type, int $source_id ): int {
		global $wpdb;

		$table = Schema::targets_table();
		$now   = self::now();
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE object_type = %s AND source_id = %d AND target_lang = %s",
				$object_type,
				$source_id,
				SiteStatus::TARGET_SLUG
			)
		);
		if ( $found ) {
			return (int) $found;
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'object_type' => $object_type,
				'source_id'   => $source_id,
				'target_lang' => SiteStatus::TARGET_SLUG,
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%s', '%d', '%s', '%s', '%s' )
		);
		if ( false !== $inserted ) {
			return (int) $wpdb->insert_id;
		}

		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE object_type = %s AND source_id = %d AND target_lang = %s",
				$object_type,
				$source_id,
				SiteStatus::TARGET_SLUG
			)
		);

		return $found ? (int) $found : 0;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function job_for_snapshot( int $target_row_id, string $source_hash ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::jobs_table() . ' WHERE target_row_id = %d AND source_hash = %s AND policy_version = %s',
				$target_row_id,
				$source_hash,
				TRANS_POLICY_VERSION
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function open_for_source( int $source_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT j.* FROM ' . Schema::jobs_table() . ' j INNER JOIN ' . Schema::targets_table() . ' t ON t.id = j.target_row_id WHERE t.source_id = %d AND t.target_lang = %s AND j.status IN (%s, %s, %s, %s, %s) ORDER BY j.id DESC LIMIT 1',
				$source_id,
				SiteStatus::TARGET_SLUG,
				self::PENDING,
				self::RUNNING,
				self::RETRY,
				self::RECONCILE,
				self::CONFLICT
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function queue( int $target_row_id, string $source_hash, string $fingerprint = '', bool $reopen_terminal = false ): ?array {
		$batch_id = BatchDispatch::active_batch_id();
		$existing = self::job_for_snapshot( $target_row_id, $source_hash );
		if ( null !== $existing ) {
			$status = (string) $existing['status'];
			$terminal = array( self::FAILED, self::COMPLETED, self::STALE, self::CONFLICT, self::RECONCILE );
			if ( self::FAILED === $status || ( $reopen_terminal && in_array( $status, $terminal, true ) ) ) {
				self::reopen( (int) $existing['id'], $fingerprint );
				if ( null !== $batch_id ) {
					self::attach_batch( (int) $existing['id'], $batch_id );
				}

				return self::job( (int) $existing['id'] );
			}
			if ( null !== $batch_id ) {
				self::attach_batch( (int) $existing['id'], $batch_id );
			}

			return self::job( (int) $existing['id'] );
		}

		global $wpdb;

		$now  = self::now();
		$data = array(
			'target_row_id'         => $target_row_id,
			'source_hash'           => $source_hash,
			'policy_version'        => TRANS_POLICY_VERSION,
			'status'                => self::PENDING,
			'attempts'              => 0,
			'available_at'          => $now,
			'provider_fingerprint'  => $fingerprint,
			'created_at'            => $now,
			'updated_at'            => $now,
		);
		$fmt = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' );
		if ( null !== $batch_id ) {
			$data['batch_id'] = $batch_id;
			$fmt[]            = '%d';
		}
		$ok = $wpdb->insert( Schema::jobs_table(), $data, $fmt );
		if ( false === $ok ) {
			$race = self::job_for_snapshot( $target_row_id, $source_hash );
			if ( is_array( $race ) && null !== $batch_id ) {
				self::attach_batch( (int) $race['id'], $batch_id );
			}

			return $race;
		}

		return self::job( (int) $wpdb->insert_id );
	}

	/**
	 * Gắn batch_id nếu chưa có (idempotent; không ghi đè batch khác).
	 */
	public static function attach_batch( int $job_id, int $batch_id ): void {
		if ( $job_id <= 0 || $batch_id <= 0 ) {
			return;
		}
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET batch_id = %d, updated_at = %s WHERE id = %d AND (batch_id IS NULL OR batch_id = 0 OR batch_id = %d)',
				$batch_id,
				self::now(),
				$job_id,
				$batch_id
			)
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function claim(): ?array {
		global $wpdb;

		$table   = Schema::jobs_table();
		$batches = Schema::batches_table();
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$now = self::now();
			// Bỏ qua job Bulk khi batch pause/cancel — worker thường không claim nhầm.
			$id  = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT j.id FROM {$table} j
					LEFT JOIN {$batches} b ON b.id = j.batch_id
					WHERE j.available_at <= %s
					AND (j.status IN (%s, %s) OR (j.status = %s AND j.lease_until IS NOT NULL AND j.lease_until < %s))
					AND (
						j.batch_id IS NULL OR j.batch_id = 0
						OR (
							b.cancel_requested = 0 AND b.pause_requested = 0
							AND b.status IN (%s, %s)
						)
					)
					ORDER BY j.id ASC LIMIT 1",
					$now,
					self::PENDING,
					self::RETRY,
					self::RUNNING,
					$now,
					Batch::STATUS_QUEUED,
					Batch::STATUS_RUNNING
				)
			);
			if ( ! $id ) {
				return null;
			}

			$row = self::claim_id( (int) $id );
			if ( null !== $row ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Trả job về RETRY sau một khoảng (vd. batch tạm dừng ngân sách).
	 */
	public static function defer_retry( array $job, string $code, string $error, int $delay_seconds = 60 ): bool {
		global $wpdb;

		$available = gmdate( 'Y-m-d H:i:s', time() + max( 5, $delay_seconds ) );
		$updated   = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, available_at = %s, updated_at = %s WHERE id = %d AND claim_token = %s AND status = %s',
				self::RETRY,
				$code,
				self::clip( $error ),
				$available,
				self::now(),
				(int) $job['id'],
				(string) $job['claim_token'],
				self::RUNNING
			)
		);

		return 1 === (int) $updated;
	}

	/**
	 * Claim một job cụ thể (dùng khi cần xử lý UX Block lồng trước job trang khác).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function claim_id( int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}

		global $wpdb;

		$table = Schema::jobs_table();
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$now   = self::now();
			$token = self::token();
			$lease = gmdate( 'Y-m-d H:i:s', time() + self::lease_seconds() );
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, claim_token = %s, lease_until = %s, attempts = attempts + 1, updated_at = %s WHERE id = %d AND available_at <= %s AND (status IN (%s, %s) OR (status = %s AND lease_until IS NOT NULL AND lease_until < %s))",
					self::RUNNING,
					$token,
					$lease,
					$now,
					$id,
					$now,
					self::PENDING,
					self::RETRY,
					self::RUNNING,
					$now
				)
			);
			if ( 1 === (int) $updated ) {
				$row = self::job( $id );
				if ( is_array( $row ) && hash_equals( $token, (string) $row['claim_token'] ) ) {
					return $row;
				}
			}
			$fresh = self::job( $id );
			if ( ! is_array( $fresh ) ) {
				return null;
			}
			$status = (string) $fresh['status'];
			if ( ! in_array( $status, array( self::PENDING, self::RETRY, self::RUNNING ), true ) ) {
				return null;
			}
		}

		return null;
	}

	public static function set_run_token( array $job, string $token ): bool {
		global $wpdb;

		$current = isset( $job['run_token'] ) && is_string( $job['run_token'] ) ? $job['run_token'] : '';
		if ( '' !== $current && hash_equals( $token, $current ) ) {
			return true;
		}

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET run_token = %s, updated_at = %s WHERE id = %d AND claim_token = %s AND status = %s AND (run_token IS NULL OR run_token = %s OR run_token = %s)',
				$token,
				self::now(),
				(int) $job['id'],
				(string) $job['claim_token'],
				self::RUNNING,
				'',
				$token
			)
		);

		return 1 === (int) $updated;
	}

	public static function remember_draft( int $target_row_id, int $post_id ): void {
		global $wpdb;

		$wpdb->update(
			Schema::targets_table(),
			array(
				'target_id'  => $post_id,
				'updated_at' => self::now(),
			),
			array( 'id' => $target_row_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
	}

	public static function remember_report( array $job, int $segments, int $hits, int $requests ): void {
		global $wpdb;

		$wpdb->update(
			Schema::jobs_table(),
			array(
				'report_segments'      => max( 0, $segments ),
				'report_cache_hits'    => max( 0, $hits ),
				'report_http_requests' => max( 0, $requests ),
			),
			array( 'id' => (int) $job['id'] ),
			array( '%d', '%d', '%d' ),
			array( '%d' )
		);
	}

	public static function remember_hashes( int $target_row_id, string $source_hash, string $target_hash ): void {
		global $wpdb;

		$wpdb->update(
			Schema::targets_table(),
			array(
				'applied_source_hash' => $source_hash,
				'applied_target_hash' => $target_hash,
				'updated_at'          => self::now(),
			),
			array( 'id' => $target_row_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	public static function finish( array $job, string $status, string $code, string $error = '' ): bool {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, updated_at = %s WHERE id = %d AND claim_token = %s AND status = %s',
				$status,
				$code,
				self::clip( $error ),
				self::now(),
				(int) $job['id'],
				(string) $job['claim_token'],
				self::RUNNING
			)
		);

		return 1 === (int) $updated;
	}

	/**
	 * @return list<int>
	 */
	public static function posts_for_run( string $token ): array {
		global $wpdb;

		$slug = self::run_slug( $token );
		$ids  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_name = %s OR post_content LIKE %s",
				$slug,
				'%' . $wpdb->esc_like( self::marker( $token ) ) . '%'
			)
		);

		$unique = array();
		foreach ( $ids as $id ) {
			$unique[ (int) $id ] = (int) $id;
		}

		return array_values( $unique );
	}

	public static function expire_lease( int $job_id ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET lease_until = %s WHERE id = %d',
				'2000-01-01 00:00:00',
				$job_id
			)
		);
	}

	public static function rebind( int $job_id, string $fingerprint ): void {
		self::reopen( $job_id, $fingerprint );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function latest_for_source( int $source_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT j.* FROM ' . Schema::jobs_table() . ' j INNER JOIN ' . Schema::targets_table() . ' t ON t.id = j.target_row_id WHERE t.source_id = %d AND t.target_lang = %s ORDER BY j.id DESC LIMIT 1',
				$source_id,
				SiteStatus::TARGET_SLUG
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	public static function count_for_source( int $source_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::targets_table() . ' WHERE source_id = %d',
				$source_id
			)
		);
	}

	public static function delete_for_source( int $source_id ): void {
		global $wpdb;

		$target_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM ' . Schema::targets_table() . ' WHERE source_id = %d',
				$source_id
			)
		);
		foreach ( $target_ids as $target_id ) {
			$wpdb->delete( Schema::jobs_table(), array( 'target_row_id' => (int) $target_id ), array( '%d' ) );
			$wpdb->delete( Schema::proposals_table(), array( 'target_row_id' => (int) $target_id ), array( '%d' ) );
		}
		$wpdb->delete( Schema::targets_table(), array( 'source_id' => $source_id ), array( '%d' ) );
	}

	private static function reopen( int $job_id, string $fingerprint = '' ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET status = %s, provider_fingerprint = %s, result_code = NULL, error_message = NULL, claim_token = NULL, lease_until = NULL, available_at = %s, updated_at = %s WHERE id = %d',
				self::PENDING,
				$fingerprint,
				self::now(),
				self::now(),
				$job_id
			)
		);
	}

	private static function clip( string $error ): string {
		if ( strlen( $error ) <= 255 ) {
			return $error;
		}

		return substr( $error, 0, 255 );
	}
}
