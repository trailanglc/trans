<?php
/**
 * Bảng target/job và claim có thời hạn.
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
	// Per explicit request, not lifetime attempts (which identify historical logs).
	public const MAX_AUTO_RETRIES = 3;

	/** Loại yêu cầu lúc enqueue — không suy từ target_id sau khi job xong. */
	public const KIND_TRANSLATE = 'translate';
	public const KIND_PROPOSE   = 'propose';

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

	/** Load the latest and latest open job for each source on the current admin page. */
	public static function list_statuses( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$jobs = Schema::jobs_table();
		$targets = Schema::targets_table();
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$sql = "SELECT s.source_id, latest.status, latest.result_code, opened.status AS open_status
			FROM (SELECT t.source_id, MAX(j.id) AS latest_id,
				MAX(CASE WHEN j.status IN (%s,%s,%s,%s,%s) THEN j.id END) AS open_id
				FROM {$targets} t JOIN {$jobs} j ON j.target_row_id = t.id
				WHERE t.target_lang = %s AND t.source_id IN ({$in}) GROUP BY t.source_id) s
			JOIN {$jobs} latest ON latest.id = s.latest_id
			LEFT JOIN {$jobs} opened ON opened.id = s.open_id";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, self::PENDING, self::RUNNING, self::RETRY, self::RECONCILE, self::CONFLICT, SiteStatus::TARGET_SLUG, ...$ids ), ARRAY_A );
		return array_column( $rows ?: array(), null, 'source_id' );
	}

	/**
	 * A completed snapshot is historical evidence, not proof that its EN post still exists.
	 * Never reset an interrupted run or replace a live, trashed or ambiguous target.
	 */
	public static function can_recreate_completed( array $job, array $target ): bool {
		global $wpdb;
		if ( self::COMPLETED !== ( $job['status'] ?? '' )
			|| ! in_array( $job['result_code'] ?? '', array( 'draft_created', 'proposal_created' ), true ) ) {
			return false;
		}
		$source_id = (int) ( $target['source_id'] ?? 0 );
		$stored = (int) ( $target['target_id'] ?? 0 );
		if ( $source_id <= 0 || ( $stored > 0 && get_post( $stored ) ) ) {
			return false;
		}
		$map = Languages::resolve();
		if ( empty( $map->readiness()['ok'] ) || SiteStatus::SOURCE_SLUG !== $map->language( $source_id )
			|| null !== $map->translation( $source_id, SiteStatus::TARGET_SLUG ) ) {
			return false;
		}
		$token = (string) ( $job['run_token'] ?? '' );
		return '' === $token || ( array() === self::posts_for_run( $token ) && '' === (string) $wpdb->last_error );
	}

	/** Reset execution identity only after a previously successful target was removed. */
	private static function recreation_fields(): array {
		return array(
			'run_token'            => null,
			'report_segments'      => null,
			'report_cache_hits'    => null,
			'report_http_requests' => null,
			'result_code'          => null,
			'error_message'        => null,
			'auto_retries'         => 0,
		);
	}

	/** Reserve an execution directly in RUNNING. A concurrent queue consumer never sees it pending. */
	public static function start_direct( int $target_id, string $hash, string $fingerprint, int $user_id, string $kind ): ?array {
		global $wpdb;
		$now   = self::now();
		$token = self::token();
		$prior = self::job_for_snapshot( $target_id, $hash );
		$data  = array(
			'status'               => self::RUNNING,
			'claim_token'          => $token,
			'lease_until'          => gmdate( 'Y-m-d H:i:s', time() + self::lease_seconds() ),
			'available_at'         => $now,
			'updated_at'           => $now,
			'provider_fingerprint' => $fingerprint,
			'requested_by'         => $user_id,
			'request_kind'         => $kind,
			'attempts'             => (int) ( $prior['attempts'] ?? 0 ) + 1,
			'auto_retries'         => 0,
		);
		if ( $prior ) {
			$recreate = self::COMPLETED === $prior['status'] && self::KIND_TRANSLATE === $kind;
			if ( $recreate ) {
				if ( ! self::can_recreate_completed( $prior, self::target( $target_id ) ?? array() ) ) {
					return null;
				}
				$data = array_merge( $data, self::recreation_fields(), array( 'batch_id' => null ) );
			} elseif ( ! empty( $prior['batch_id'] ) || ! in_array( $prior['status'], array( self::FAILED, self::STALE, self::COMPLETED ), true ) ) {
				return null;
			}
			$id = (int) $prior['id'];
			$data['error_message'] = null;
			$data['result_code']   = null;
			$where = array( 'id' => $id, 'status' => $prior['status'], 'attempts' => $prior['attempts'] );
			if ( 1 !== $wpdb->update( Schema::jobs_table(), $data, $where ) ) {
				return null;
			}
		} else {
			$data['target_row_id']  = $target_id;
			$data['source_hash']    = $hash;
			$data['policy_version'] = TRANS_POLICY_VERSION;
			$data['created_at']     = $now;
			if ( ! $wpdb->insert( Schema::jobs_table(), $data ) ) {
				return null;
			}
			$id = (int) $wpdb->insert_id;
		}
		$job = self::job( $id );
		return $job && hash_equals( $token, (string) $job['claim_token'] ) ? $job : null;
	}

	/**
	 * @param array{requested_by?: int, group_id?: int, request_kind?: string} $meta
	 * @return array<string, mixed>|null
	 */
	public static function queue( int $target_row_id, string $source_hash, string $fingerprint = '', bool $reopen_terminal = false, array $meta = array() ): ?array {
		$batch_id     = BatchDispatch::active_batch_id();
		$requested_by = isset( $meta['requested_by'] ) ? (int) $meta['requested_by'] : 0;
		if ( $requested_by <= 0 ) {
			$actor = BatchDispatch::actor_user_id();
			$requested_by = null !== $actor ? $actor : 0;
		}
		$group_id     = isset( $meta['group_id'] ) ? (int) $meta['group_id'] : 0;
		$request_kind = self::normalize_request_kind( (string) ( $meta['request_kind'] ?? '' ), $reopen_terminal );

		$existing = self::job_for_snapshot( $target_row_id, $source_hash );
		if ( null !== $existing ) {
			$status = (string) $existing['status'];
			if ( self::COMPLETED === $status && self::KIND_TRANSLATE === $request_kind ) {
				if ( ! self::can_recreate_completed( $existing, self::target( $target_row_id ) ?? array() ) ) {
					return $existing;
				}
				global $wpdb;
				$data = array_merge( self::recreation_fields(), array(
					'status'               => self::PENDING,
					'provider_fingerprint' => $fingerprint,
					'requested_by'         => $requested_by > 0 ? $requested_by : null,
					'group_id'             => $group_id > 0 ? $group_id : null,
					'batch_id'             => $batch_id,
					'request_kind'         => self::KIND_TRANSLATE,
					'claim_token'          => null,
					'lease_until'          => null,
					'available_at'         => self::now(),
					'updated_at'           => self::now(),
				) );
				$updated = $wpdb->update( Schema::jobs_table(), $data, array(
					'id'       => (int) $existing['id'],
					'status'   => self::COMPLETED,
					'attempts' => (int) $existing['attempts'],
				) );
				if ( 1 !== $updated ) {
					return null; // A concurrent execution won; do not reset its identity.
				}
				$old_group = (int) ( $existing['group_id'] ?? 0 );
				if ( $old_group > 0 && $old_group !== $group_id ) {
					QueueGroups::sync_counters( $old_group );
				}
				return self::job( (int) $existing['id'] );
			}
			$terminal = array( self::FAILED, self::COMPLETED, self::STALE, self::CONFLICT, self::RECONCILE );
			if ( self::FAILED === $status || ( $reopen_terminal && in_array( $status, $terminal, true ) ) ) {
				self::reopen( (int) $existing['id'], $fingerprint, $requested_by, $group_id, $request_kind );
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
			'request_kind'          => $request_kind,
			'created_at'            => $now,
			'updated_at'            => $now,
		);
		$fmt = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' );
		if ( $requested_by > 0 ) {
			$data['requested_by'] = $requested_by;
			$fmt[]                = '%d';
		}
		if ( $group_id > 0 ) {
			$data['group_id'] = $group_id;
			$fmt[]            = '%d';
		}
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
	 * Có ít nhất một job thỏa điều kiện claim (pending/retry đến lượt hoặc running hết lease).
	 */
	public static function has_claimable_now(): bool {
		return null !== self::peek_claimable_id();
	}

	/** Earliest eligible job, including recovery after a crashed process. */
	public static function next_claimable_at(): ?string {
		global $wpdb;
		$table   = Schema::jobs_table();
		$batches = Schema::batches_table();
		// claim_id uses lease_until < now, hence the extra second.
		$at = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MIN(CASE WHEN j.status = %s
					THEN GREATEST(j.available_at, COALESCE(DATE_ADD(j.lease_until, INTERVAL 1 SECOND), j.available_at))
					ELSE j.available_at END)
				FROM {$table} j LEFT JOIN {$batches} b ON b.id = j.batch_id
				WHERE (j.status IN (%s, %s) OR j.status = %s)
				AND (j.batch_id IS NULL OR j.batch_id = 0 OR (
					b.cancel_requested = 0 AND b.pause_requested = 0 AND b.status IN (%s, %s)
				))",
				self::RUNNING, self::PENDING, self::RETRY, self::RUNNING,
				Batch::STATUS_QUEUED, Batch::STATUS_RUNNING
			)
		);
		return is_string( $at ) && '' !== $at ? max( self::now(), $at ) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function claim(): ?array {
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$id = self::peek_claimable_id();
			if ( null === $id ) {
				return null;
			}

			$row = self::claim_id( $id );
			if ( null !== $row ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * ID job claimable sớm nhất (không đổi trạng thái).
	 */
	private static function peek_claimable_id(): ?int {
		global $wpdb;

		$table   = Schema::jobs_table();
		$batches = Schema::batches_table();
		$now     = self::now();
		// Bỏ qua job Bulk khi batch pause/cancel — worker thường không claim nhầm.
		$id      = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT j.id FROM {$table} j
				LEFT JOIN {$batches} b ON b.id = j.batch_id
				WHERE j.available_at <= %s
				AND (j.status IN (%s, %s) OR (j.status = %s AND (j.lease_until IS NULL OR j.lease_until < %s)))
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
		if ( null === $id || '' === (string) $id ) {
			return null;
		}

		return (int) $id;
	}

	/**
	 * Trả job về RETRY sau một khoảng (vd. batch tạm dừng ngân sách).
	 */
	public static function defer_retry( array $job, string $code, string $error, int $delay_seconds = 60, bool $count_retry = false ): bool {
		global $wpdb;

		$available = gmdate( 'Y-m-d H:i:s', time() + max( 5, $delay_seconds ) );
		$increment = $count_retry ? ', auto_retries = auto_retries + 1' : '';
		$updated   = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . " SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, available_at = %s, updated_at = %s {$increment} WHERE id = %d AND claim_token = %s AND status = %s AND lease_until >= %s",
				self::RETRY,
				$code,
				self::clip( $error ),
				$available,
				self::now(),
				(int) $job['id'],
				(string) $job['claim_token'],
				self::RUNNING,
				self::now()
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
					"UPDATE {$table} SET auto_retries = auto_retries + IF(status = 'running', 1, 0), status = %s, claim_token = %s, lease_until = %s, attempts = attempts + 1, updated_at = %s WHERE id = %d AND available_at <= %s AND (status IN (%s, %s) OR (status = %s AND (lease_until IS NULL OR lease_until < %s)))",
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

	public static function renew_claim( int $id, string $token ): bool {
		global $wpdb;
		$table = Schema::jobs_table();
		$lease = gmdate( 'Y-m-d H:i:s', time() + self::lease_seconds() );
		$now = self::now();
		$updated = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET lease_until = %s WHERE id = %d AND status = %s AND claim_token = %s AND lease_until >= %s AND lease_until < %s",
			$lease, $id, self::RUNNING, $token, $now, $lease
		) );
		if ( 0 !== $updated ) {
			return 1 === $updated;
		}
		// Multiple calls during the same second can leave the timestamp unchanged.
		$row = self::job( $id );
		return $row && self::RUNNING === $row['status'] && hash_equals( $token, (string) $row['claim_token'] ) && (string) $row['lease_until'] >= self::now();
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
			array( 'id' => (int) $job['id'], 'claim_token' => (string) $job['claim_token'], 'status' => self::RUNNING ),
			array( '%d', '%d', '%d' ),
			array( '%d', '%s', '%s' )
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
				'UPDATE ' . Schema::jobs_table() . ' SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, updated_at = %s WHERE id = %d AND claim_token = %s AND status = %s AND lease_until >= %s',
				$status,
				$code,
				self::clip( $error ),
				self::now(),
				(int) $job['id'],
				(string) $job['claim_token'],
				self::RUNNING,
				self::now()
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
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . Schema::jobs_table() . ' SET provider_fingerprint=%s, status=%s, auto_retries=0, result_code=NULL, error_message=NULL, available_at=%s, updated_at=%s WHERE id=%d AND status IN (%s,%s)',
			$fingerprint, self::PENDING, self::now(), self::now(), $job_id, self::PENDING, self::RETRY
		) );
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

	private static function reopen( int $job_id, string $fingerprint = '', int $requested_by = 0, int $group_id = 0, string $request_kind = self::KIND_TRANSLATE ): void {
		global $wpdb;

		$request_kind = self::normalize_request_kind( $request_kind, self::KIND_PROPOSE === $request_kind );
		$set          = 'status = %s, provider_fingerprint = %s, result_code = NULL, error_message = NULL, claim_token = NULL, lease_until = NULL, auto_retries = 0, available_at = %s, updated_at = %s, request_kind = %s';
		$args         = array(
			self::PENDING,
			$fingerprint,
			self::now(),
			self::now(),
			$request_kind,
		);
		if ( $requested_by > 0 ) {
			$set   .= ', requested_by = %d';
			$args[] = $requested_by;
		}
		if ( $group_id > 0 ) {
			$set   .= ', group_id = %d';
			$args[] = $group_id;
		}
		$args[] = $job_id;
		$args[] = self::RUNNING;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . " SET {$set} WHERE id = %d AND status <> %s",
				...$args
			)
		);
	}

	public static function normalize_request_kind( string $kind, bool $propose_hint = false ): string {
		$kind = sanitize_key( $kind );
		if ( self::KIND_PROPOSE === $kind || self::KIND_TRANSLATE === $kind ) {
			return $kind;
		}

		return $propose_hint ? self::KIND_PROPOSE : self::KIND_TRANSLATE;
	}

	/**
	 * Loại yêu cầu đã ghi lúc enqueue. Job cũ thiếu cột: chỉ suy từ result_code / proposal, không từ target_id.
	 *
	 * @param array<string, mixed> $job
	 */
	public static function request_kind_of( array $job, bool $has_proposal_row = false ): string {
		$raw = sanitize_key( (string) ( $job['request_kind'] ?? '' ) );
		if ( self::KIND_PROPOSE === $raw || self::KIND_TRANSLATE === $raw ) {
			return $raw;
		}
		$code = (string) ( $job['result_code'] ?? '' );
		if ( 'draft_created' === $code ) {
			return self::KIND_TRANSLATE;
		}
		if ( in_array( $code, array( 'proposal_created', 'proposal_failed' ), true ) || $has_proposal_row ) {
			return self::KIND_PROPOSE;
		}

		return self::KIND_TRANSLATE;
	}

	/**
	 * @param array{status?: string, group_id?: int, page?: int, per_page?: int} $args
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int}
	 */
	public static function list_jobs( array $args = array() ): array {
		global $wpdb;

		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$offset   = ( $page - 1 ) * $per_page;
		$status   = isset( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : '';
		$group_id = isset( $args['group_id'] ) ? (int) $args['group_id'] : 0;

		$where  = array( '1=1' );
		$params = array();
		if ( 'waiting' === $status ) {
			$where[]  = 'j.status IN (%s, %s) AND j.available_at <= %s';
			$params[] = self::PENDING;
			$params[] = self::RETRY;
			$params[] = self::now();
		} elseif ( 'retry_scheduled' === $status ) {
			$where[]  = 'j.status = %s AND j.available_at > %s';
			$params[] = self::RETRY;
			$params[] = self::now();
		} elseif ( 'running' === $status ) {
			$where[]  = 'j.status = %s';
			$params[] = self::RUNNING;
		} elseif ( 'success' === $status ) {
			$where[]  = 'j.status = %s';
			$params[] = self::COMPLETED;
		} elseif ( 'failed' === $status ) {
			$where[]  = 'j.status IN (%s, %s, %s, %s)';
			$params[] = self::FAILED;
			$params[] = self::STALE;
			$params[] = self::CONFLICT;
			$params[] = self::RECONCILE;
		} elseif ( '' !== $status ) {
			$where[]  = 'j.status = %s';
			$params[] = $status;
		}
		if ( $group_id > 0 ) {
			$where[]  = 'j.group_id = %d';
			$params[] = $group_id;
		}

		$where[] = "p.post_status <> 'trash'";
		$where_sql = implode( ' AND ', $where );
		// Chỉ hiện job còn nguồn (đã xóa cứng / không còn trong posts → ẩn).
		$from_sql  = Schema::jobs_table() . ' j INNER JOIN ' . Schema::targets_table()
			. ' t ON t.id = j.target_row_id INNER JOIN ' . $wpdb->posts . ' p ON p.ID = t.source_id';
		$count_sql = "SELECT COUNT(*) FROM {$from_sql} WHERE {$where_sql}";
		$count_raw = array() === $params
			? $wpdb->get_var( $count_sql )
			: $wpdb->get_var( $wpdb->prepare( $count_sql, ...$params ) );
		$query_ok  = true;
		$total     = 0;
		if ( null === $count_raw && '' !== (string) $wpdb->last_error ) {
			$query_ok = false;
			$total    = -1;
		} else {
			$total = (int) $count_raw;
		}

		$list_sql = "SELECT j.*, t.source_id, t.object_type, t.target_id FROM {$from_sql} WHERE {$where_sql}"
			. ' ORDER BY j.id DESC LIMIT %d OFFSET %d';
		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$rows        = $query_ok
			? $wpdb->get_results( $wpdb->prepare( $list_sql, ...$list_params ), ARRAY_A )
			: array();
		if ( ! is_array( $rows ) ) {
			$rows = array();
			if ( '' !== (string) $wpdb->last_error ) {
				$query_ok = false;
				$total    = -1;
			}
		}

		return array(
			'rows'      => $rows,
			'total'     => $total,
			'page'      => $page,
			'per_page'  => $per_page,
			'query_ok'  => $query_ok,
			'db_error'  => $query_ok ? '' : Queue::classify_db_error( (string) $wpdb->last_error ),
		);
	}

	public static function is_manual_retryable( array $job ): bool {
		return in_array(
			(string) ( $job['status'] ?? '' ),
			array( self::FAILED, self::STALE, self::CONFLICT, self::RECONCILE ),
			true
		);
	}

	/** Only after Enqueue has verified the operator's resolved mapping/artifact. */
	public static function release_review( array $job ): bool {
		global $wpdb;
		if ( ! in_array( (string) $job['status'], array( self::RECONCILE, self::CONFLICT ), true ) ) {
			return false;
		}
		return 1 === $wpdb->update(
			Schema::jobs_table(),
			array( 'status' => self::FAILED, 'updated_at' => self::now() ),
			array( 'id' => (int) $job['id'], 'status' => $job['status'], 'attempts' => (int) $job['attempts'] ),
			array( '%s', '%s' ),
			array( '%d', '%s', '%d' )
		);
	}

	/**
	 * Job đang chờ (pending/retry) có thể hủy trước khi worker claim.
	 */
	public static function is_cancellable( array $job ): bool {
		return in_array( (string) ( $job['status'] ?? '' ), array( self::PENDING, self::RETRY ), true );
	}

	/**
	 * Hủy job chờ — không đụng job đang running.
	 */
	public static function cancel_waiting( int $job_id ): bool {
		if ( $job_id <= 0 ) {
			return false;
		}
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET status = %s, result_code = %s, error_message = %s, claim_token = NULL, lease_until = NULL, updated_at = %s'
				. ' WHERE id = %d AND status IN (%s, %s)',
				self::FAILED,
				'cancelled',
				self::clip( __( 'Đã hủy bởi người dùng trước khi worker chạy.', 'trans' ) ),
				self::now(),
				$job_id,
				self::PENDING,
				self::RETRY
			)
		);

		return 1 === (int) $updated;
	}

	private static function clip( string $error ): string {
		if ( strlen( $error ) <= 255 ) {
			return $error;
		}

		return substr( $error, 0, 255 );
	}
}
