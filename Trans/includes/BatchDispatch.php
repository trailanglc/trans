<?php
/**
 * Dispatcher M4.2 — enqueue item → job, sync counters, cancel.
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

final class BatchDispatch {

	/** @var list<array{batch_id: int, user_id: int}> */
	private static array $stack = array();

	public static function push_context( int $batch_id, int $user_id ): void {
		self::$stack[] = array(
			'batch_id' => $batch_id,
			'user_id'  => $user_id,
		);
	}

	public static function pop_context(): void {
		array_pop( self::$stack );
	}

	public static function actor_user_id(): ?int {
		$top = end( self::$stack );
		if ( ! is_array( $top ) ) {
			return null;
		}
		$id = (int) $top['user_id'];

		return $id > 0 ? $id : null;
	}

	public static function active_batch_id(): ?int {
		$top = end( self::$stack );
		if ( ! is_array( $top ) ) {
			return null;
		}
		$id = (int) $top['batch_id'];

		return $id > 0 ? $id : null;
	}

	/**
	 * Start batch (Fake E2E). Live bị chặn bởi start_gate.
	 *
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function start( int $batch_id, int $user_id ): array {
		Schema::migrate();
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array( 'ok' => false, 'code' => 'missing', 'message' => __( 'Không tìm thấy batch.', 'trans' ) );
		}
		if ( ! Capabilities::can_manage_bulk( $user_id ) ) {
			return array( 'ok' => false, 'code' => 'forbidden', 'message' => __( 'Không có quyền Start bulk.', 'trans' ) );
		}
		if ( (int) $batch['created_by'] !== $user_id && ! user_can( $user_id, 'manage_options' ) ) {
			return array( 'ok' => false, 'code' => 'forbidden', 'message' => __( 'Chỉ người tạo batch hoặc admin được Start.', 'trans' ) );
		}

		$status = (string) $batch['status'];
		if ( in_array( $status, array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
			return array( 'ok' => false, 'code' => 'duplicate_start', 'message' => __( 'Batch đã được Start.', 'trans' ) );
		}
		if ( in_array( $status, array( Batch::STATUS_COMPLETED, Batch::STATUS_COMPLETED_ERRORS, Batch::STATUS_CANCELLED, Batch::STATUS_FAILED ), true ) ) {
			return array( 'ok' => false, 'code' => 'already_finished', 'message' => __( 'Batch đã kết thúc.', 'trans' ) );
		}

		$gate = Batch::start_gate( $batch );
		if ( ! $gate['ok'] ) {
			return $gate;
		}

		$config = is_array( $batch['config'] ) ? $batch['config'] : array();
		if ( empty( $config['fake_provider'] ) || ! FakeProvider::enabled() ) {
			return array(
				'ok'      => false,
				'code'    => 'live_locked',
				'message' => __( 'Chỉ Start FakeProvider. Bulk live chờ nghiệm thu cấu hình provider.', 'trans' ),
			);
		}

		global $wpdb;
		$table   = Schema::batches_table();
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, started_at = %s, updated_at = %s WHERE id = %d AND status = %s",
				Batch::STATUS_QUEUED,
				Jobs::now(),
				Jobs::now(),
				$batch_id,
				Batch::STATUS_READY
			)
		);
		if ( 1 !== (int) $updated ) {
			$fresh = Batch::get( $batch_id );
			if ( is_array( $fresh ) && in_array( (string) $fresh['status'], array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
				return array( 'ok' => false, 'code' => 'duplicate_start', 'message' => __( 'Batch đã được Start.', 'trans' ) );
			}

			return array( 'ok' => false, 'code' => 'start_race', 'message' => __( 'Không Start được batch (race).', 'trans' ) );
		}

		return array( 'ok' => true, 'code' => 'ok', 'message' => '' );
	}

	/**
	 * Enqueue một chunk item → Jobs (Enqueue/propose).
	 *
	 * @return array{enqueued: int, skipped: int, failed: int, error: string}
	 */
	public static function enqueue_chunk( int $batch_id, int $limit = 20 ): array {
		$out = array(
			'enqueued' => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'error'    => '',
		);
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			$out['error'] = 'missing';

			return $out;
		}
		$status = (string) $batch['status'];
		if ( ! in_array( $status, array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
			$out['error'] = 'not_running';

			return $out;
		}
		if ( ! empty( $batch['cancel_requested'] ) ) {
			self::finalize_cancel( $batch_id );

			return $out;
		}

		$user_id = (int) $batch['created_by'];
		if ( ! Capabilities::can_manage_bulk( $user_id ) ) {
			Batch::update(
				$batch_id,
				array(
					'status'        => Batch::STATUS_FAILED,
					'error_code'    => 'capability_revoked',
					'error_message' => __( 'Người tạo batch mất quyền manage bulk.', 'trans' ),
					'finished_at'   => Jobs::now(),
				)
			);
			$out['error'] = 'capability_revoked';

			return $out;
		}

		if ( Batch::STATUS_QUEUED === $status ) {
			Batch::update( $batch_id, array( 'status' => Batch::STATUS_RUNNING, 'last_runner_at' => Jobs::now() ) );
		} else {
			Batch::update( $batch_id, array( 'last_runner_at' => Jobs::now() ) );
		}

		self::push_context( $batch_id, $user_id );
		try {
			$items = BatchItems::pending_dispatch( $batch_id, $limit );
			foreach ( $items as $item ) {
				if ( ! empty( Batch::get( $batch_id )['cancel_requested'] ) ) {
					break;
				}
				$result = self::enqueue_item( $batch, $item, $user_id );
				if ( 'enqueued' === $result ) {
					++$out['enqueued'];
				} elseif ( 'skipped' === $result ) {
					++$out['skipped'];
				} else {
					++$out['failed'];
				}
			}
		} finally {
			self::pop_context();
		}

		self::sync_counters( $batch_id );
		self::maybe_complete( $batch_id );

		return $out;
	}

	/**
	 * Chạy worker cho job thuộc batch (và job phụ cùng context).
	 *
	 * @return list<array{id: int, status: string, code: string}>
	 */
	public static function work_chunk( int $batch_id, int $limit = 10 ): array {
		$batch = Batch::get( $batch_id );
		if ( null === $batch || ! in_array( (string) $batch['status'], array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
			return array();
		}
		$user_id = (int) $batch['created_by'];
		self::push_context( $batch_id, $user_id );
		$results = array();
		try {
			global $wpdb;
			$limit = max( 1, min( 20, $limit ) );
			$ids   = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT j.id FROM ' . Schema::jobs_table() . ' j WHERE j.batch_id = %d AND j.status IN (%s, %s) AND j.available_at <= %s ORDER BY j.id ASC LIMIT %d',
					$batch_id,
					Jobs::PENDING,
					Jobs::RETRY,
					Jobs::now(),
					$limit
				)
			);
			foreach ( is_array( $ids ) ? $ids : array() as $job_id ) {
				$done = Worker::run_job( (int) $job_id );
				if ( is_array( $done ) ) {
					$results[] = $done;
					self::sync_item_from_job( (int) $job_id );
				}
			}
		} finally {
			self::pop_context();
		}
		self::sync_counters( $batch_id );
		self::maybe_complete( $batch_id );

		return $results;
	}

	/**
	 * Vòng enqueue + work đến hết (test / CLI).
	 *
	 * @return array{ok: bool, code: string}
	 */
	public static function run_until_idle( int $batch_id, int $max_rounds = 50 ): array {
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array( 'ok' => false, 'code' => 'missing' );
		}
		if ( ! in_array( (string) $batch['status'], array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
			$started = self::start( $batch_id, (int) $batch['created_by'] );
			if ( ! $started['ok'] && 'duplicate_start' !== $started['code'] ) {
				return array( 'ok' => false, 'code' => $started['code'] );
			}
		}
		for ( $i = 0; $i < $max_rounds; $i++ ) {
			$batch = Batch::get( $batch_id );
			if ( null === $batch ) {
				return array( 'ok' => false, 'code' => 'missing' );
			}
			if ( in_array( (string) $batch['status'], array( Batch::STATUS_COMPLETED, Batch::STATUS_COMPLETED_ERRORS, Batch::STATUS_CANCELLED, Batch::STATUS_FAILED ), true ) ) {
				return array( 'ok' => true, 'code' => (string) $batch['status'] );
			}
			self::enqueue_chunk( $batch_id, 20 );
			self::work_chunk( $batch_id, 10 );
			$pending = BatchItems::pending_dispatch( $batch_id, 1 );
			$open    = self::open_job_count( $batch_id );
			if ( array() === $pending && 0 === $open ) {
				self::maybe_complete( $batch_id );
				$batch = Batch::get( $batch_id );

				return array( 'ok' => true, 'code' => (string) ( $batch['status'] ?? 'done' ) );
			}
		}

		return array( 'ok' => false, 'code' => 'max_rounds' );
	}

	/**
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function request_cancel( int $batch_id, int $user_id ): array {
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array( 'ok' => false, 'code' => 'missing', 'message' => '' );
		}
		if ( ! Capabilities::can_manage_bulk( $user_id ) ) {
			return array( 'ok' => false, 'code' => 'forbidden', 'message' => '' );
		}
		Batch::update(
			$batch_id,
			array(
				'cancel_requested' => 1,
				'status'           => Batch::STATUS_CANCELLING,
			)
		);
		self::finalize_cancel( $batch_id );

		return array( 'ok' => true, 'code' => 'ok', 'message' => __( 'Đã dừng dispatch mới; draft/proposal đã tạo được giữ.', 'trans' ) );
	}

	public static function sync_counters( int $batch_id ): void {
		$by = BatchItems::count_by_status( $batch_id );
		Batch::update(
			$batch_id,
			array(
				'done_ok'        => (int) ( $by[ BatchItems::STATUS_OK ] ?? 0 ),
				'done_skip'      => (int) ( $by[ BatchItems::STATUS_SKIPPED ] ?? 0 ),
				'done_failed'    => (int) ( $by[ BatchItems::STATUS_FAILED ] ?? 0 ),
				'done_cancelled' => (int) ( $by[ BatchItems::STATUS_CANCELLED ] ?? 0 ),
			)
		);
	}

	public static function sync_item_from_job( int $job_id ): void {
		$item = BatchItems::by_job( $job_id );
		$job  = Jobs::job( $job_id );
		if ( null === $item || null === $job || (int) ( $job['batch_id'] ?? 0 ) !== (int) $item['batch_id'] ) {
			return;
		}
		$status = (string) $job['status'];
		$map    = array(
			Jobs::COMPLETED => BatchItems::STATUS_OK,
			Jobs::FAILED    => BatchItems::STATUS_FAILED,
			Jobs::STALE     => BatchItems::STATUS_FAILED,
			Jobs::CONFLICT  => BatchItems::STATUS_FAILED,
			Jobs::RECONCILE => BatchItems::STATUS_FAILED,
			Jobs::RUNNING   => BatchItems::STATUS_RUNNING,
			Jobs::PENDING   => BatchItems::STATUS_QUEUED,
			Jobs::RETRY     => BatchItems::STATUS_QUEUED,
		);
		$item_status = $map[ $status ] ?? BatchItems::STATUS_RUNNING;
		$fields      = array(
			'status'      => $item_status,
			'result_code' => (string) ( $job['result_code'] ?? '' ),
		);
		if ( Jobs::COMPLETED === $status ) {
			$target = Jobs::target( (int) $job['target_row_id'] );
			if ( is_array( $target ) && (int) ( $target['target_id'] ?? 0 ) > 0 ) {
				$fields['target_id'] = (int) $target['target_id'];
			}
			$proposal = Proposals::for_job( $job_id );
			if ( is_array( $proposal ) && Jobs::KIND_PROPOSE === Jobs::request_kind_of( $job )
				&& (int) ( $proposal['target_post_id'] ?? 0 ) === (int) ( $target['target_id'] ?? 0 ) ) {
				$fields['proposal_id'] = (int) $proposal['id'];
			}
		}
		BatchItems::update( (int) $item['id'], $fields );
	}

	/**
	 * @param array<string, mixed> $batch
	 * @param array<string, mixed> $item
	 */
	private static function enqueue_item( array $batch, array $item, int $user_id ): string {
		$item_id   = (int) $item['id'];
		$source_id = (int) $item['source_id'];
		$action    = (string) $item['planned_action'];
		$batch_id  = (int) $batch['id'];

		// Job mở sẵn: một batch chịu phí rõ ràng — không chuyển phí sang batch khác.
		$open = Jobs::open_for_source( $source_id );
		if ( is_array( $open ) ) {
			$owner = (int) ( $open['batch_id'] ?? 0 );
			if ( $owner > 0 && $owner !== $batch_id ) {
				BatchItems::update(
					$item_id,
					array(
						'status'      => BatchItems::STATUS_SKIPPED,
						'skip_code'   => 'owned_by_other_batch',
						'result_code' => 'follow_only',
						'job_id'      => (int) $open['id'],
					)
				);

				return 'skipped';
			}
			if ( $owner <= 0 ) {
				// Job lẻ đã tồn tại — gắn batch này làm chịu phí (lần đầu).
				Jobs::attach_batch( (int) $open['id'], $batch_id );
			}
			BatchItems::link_job( $item_id, (int) $open['id'] );
			self::sync_item_from_job( (int) $open['id'] );

			return 'enqueued';
		}

		if ( BatchItems::ACTION_TRANSLATE === $action ) {
			$result = Enqueue::attempt( $source_id, $user_id );
		} elseif ( BatchItems::ACTION_PROPOSE === $action ) {
			$result = Enqueue::propose( $source_id, $user_id );
		} else {
			BatchItems::update(
				$item_id,
				array(
					'status'    => BatchItems::STATUS_SKIPPED,
					'skip_code' => 'not_planned',
				)
			);

			return 'skipped';
		}

		$code = (string) ( $result['code'] ?? '' );
		if ( in_array( $code, array( 'queued', 'in_progress' ), true ) && (int) ( $result['job_id'] ?? 0 ) > 0 ) {
			$job_id = (int) $result['job_id'];
			$job    = Jobs::job( $job_id );
			$owner  = is_array( $job ) ? (int) ( $job['batch_id'] ?? 0 ) : 0;
			if ( $owner > 0 && $owner !== $batch_id ) {
				BatchItems::update(
					$item_id,
					array(
						'status'      => BatchItems::STATUS_SKIPPED,
						'skip_code'   => 'owned_by_other_batch',
						'result_code' => 'follow_only',
						'job_id'      => $job_id,
					)
				);

				return 'skipped';
			}
			Jobs::attach_batch( $job_id, $batch_id );
			BatchItems::link_job( $item_id, $job_id );

			return 'enqueued';
		}
		if ( in_array( $code, array( 'linked', 'proposal_pending' ), true ) ) {
			BatchItems::update(
				$item_id,
				array(
					'status'      => BatchItems::STATUS_SKIPPED,
					'skip_code'   => $code,
					'result_code' => $code,
					'target_id'   => (int) ( $result['target_post_id'] ?? 0 ) ?: null,
				)
			);

			return 'skipped';
		}

		BatchItems::update(
			$item_id,
			array(
				'status'        => BatchItems::STATUS_FAILED,
				'result_code'   => $code,
				'error_message' => (string) ( $result['message'] ?? '' ),
			)
		);

		return 'failed';
	}

	private static function finalize_cancel( int $batch_id ): void {
		BatchItems::cancel_pending( $batch_id );
		self::cancel_unstarted_jobs( $batch_id );
		self::reconcile_items( $batch_id );
		self::sync_counters( $batch_id );
		if ( self::all_items_terminal( $batch_id ) && 0 === self::open_job_count( $batch_id ) ) {
			Batch::update(
				$batch_id,
				array(
					'status'      => Batch::STATUS_CANCELLED,
					'finished_at' => Jobs::now(),
				)
			);
		}
	}

	/**
	 * Hủy job chưa claim — không gửi request mới. Job đang chạy được phép hoàn tất attempt hiện tại.
	 */
	private static function cancel_unstarted_jobs( int $batch_id ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::jobs_table() . ' SET status = %s, result_code = %s, error_message = %s, updated_at = %s
				WHERE batch_id = %d AND status IN (%s, %s)',
				Jobs::FAILED,
				'batch_cancelled',
				__( 'Batch hủy trước khi claim.', 'trans' ),
				Jobs::now(),
				$batch_id,
				Jobs::PENDING,
				Jobs::RETRY
			)
		);
	}

	/**
	 * Đối soát item ↔ job (crash, lease, job xong trước khi cập nhật item).
	 */
	public static function reconcile_items( int $batch_id ): void {
		$rows = BatchItems::page( $batch_id, 0, 500 );
		foreach ( $rows as $row ) {
			$job_id = (int) ( $row['job_id'] ?? 0 );
			if ( $job_id <= 0 ) {
				continue;
			}
			$status = (string) $row['status'];
			if ( in_array( $status, array( BatchItems::STATUS_OK, BatchItems::STATUS_SKIPPED, BatchItems::STATUS_FAILED, BatchItems::STATUS_CANCELLED ), true ) ) {
				continue;
			}
			self::sync_item_from_job( $job_id );
		}
	}

	public static function all_items_terminal( int $batch_id ): bool {
		global $wpdb;

		$open = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::batch_items_table() . ' WHERE batch_id = %d AND status NOT IN (%s, %s, %s, %s)',
				$batch_id,
				BatchItems::STATUS_OK,
				BatchItems::STATUS_SKIPPED,
				BatchItems::STATUS_FAILED,
				BatchItems::STATUS_CANCELLED
			)
		);

		return 0 === $open;
	}

	public static function maybe_complete_public( int $batch_id ): void {
		self::maybe_complete( $batch_id );
	}

	private static function maybe_complete( int $batch_id ): void {
		$batch = Batch::get( $batch_id );
		if ( null === $batch || ! in_array( (string) $batch['status'], array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING, Batch::STATUS_CANCELLING ), true ) ) {
			return;
		}
		self::reconcile_items( $batch_id );
		if ( ! empty( $batch['cancel_requested'] ) ) {
			self::finalize_cancel( $batch_id );

			return;
		}
		$pending = BatchItems::pending_dispatch( $batch_id, 1 );
		if ( array() !== $pending || self::open_job_count( $batch_id ) > 0 || ! self::all_items_terminal( $batch_id ) ) {
			return;
		}
		$by     = BatchItems::count_by_status( $batch_id );
		$failed = (int) ( $by[ BatchItems::STATUS_FAILED ] ?? 0 );
		$status = $failed > 0 ? Batch::STATUS_COMPLETED_ERRORS : Batch::STATUS_COMPLETED;
		Batch::update(
			$batch_id,
			array(
				'status'      => $status,
				'finished_at' => Jobs::now(),
			)
		);
		self::sync_counters( $batch_id );
	}

	private static function open_job_count( int $batch_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::jobs_table() . ' WHERE batch_id = %d AND status IN (%s, %s, %s, %s)',
				$batch_id,
				Jobs::PENDING,
				Jobs::RUNNING,
				Jobs::RETRY,
				Jobs::RECONCILE
			)
		);
	}
}
