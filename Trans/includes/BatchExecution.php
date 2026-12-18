<?php
/**
 * Điều kiện thực thi thống nhất cho job Bulk / lẻ.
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

final class BatchExecution {

	/** @var array{job_id: int, batch_id: int, user_id: int}|null */
	private static ?array $current = null;

	/** Leave the parent's context on the dispatch stack while a nested job runs. */
	public static function suspend(): ?array {
		$parent = self::$current;
		self::$current = null;
		return $parent;
	}

	public static function restore( ?array $parent ): void {
		self::$current = $parent;
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array{ok: bool, code: string, message: string, batch: array<string, mixed>|null}
	 */
	public static function begin( array $job ): array {
		self::end();
		$job_id   = (int) ( $job['id'] ?? 0 );
		$batch_id = (int) ( $job['batch_id'] ?? 0 );

		if ( $batch_id <= 0 ) {
			// Job lẻ: không gắn batch chịu phí.
			self::$current = array(
				'job_id'   => $job_id,
				'batch_id' => 0,
				'user_id'  => BatchDispatch::actor_user_id() ?? (int) get_current_user_id(),
			);

			return array(
				'ok'      => true,
				'code'    => 'ok',
				'message' => '',
				'batch'   => null,
			);
		}

		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array(
				'ok'      => false,
				'code'    => 'missing_batch',
				'message' => __( 'Job Bulk mất batch chịu phí.', 'trans' ),
				'batch'   => null,
			);
		}

		$user_id = (int) $batch['created_by'];
		if ( ! Capabilities::can_manage_bulk( $user_id ) ) {
			return array(
				'ok'      => false,
				'code'    => 'capability_revoked',
				'message' => __( 'Người yêu cầu batch mất quyền.', 'trans' ),
				'batch'   => $batch,
			);
		}

		$status = (string) $batch['status'];
		if ( ! empty( $batch['cancel_requested'] ) || Batch::STATUS_CANCELLING === $status || Batch::STATUS_CANCELLED === $status ) {
			return array(
				'ok'      => false,
				'code'    => 'batch_cancelled',
				'message' => __( 'Batch đã hủy — không gửi request mới.', 'trans' ),
				'batch'   => $batch,
			);
		}
		if ( Batch::STATUS_PAUSED === $status || ! empty( $batch['pause_requested'] ) ) {
			return array(
				'ok'      => false,
				'code'    => 'batch_paused',
				'message' => __( 'Batch đang tạm dừng.', 'trans' ),
				'batch'   => $batch,
			);
		}
		if ( ! in_array( $status, array( Batch::STATUS_QUEUED, Batch::STATUS_RUNNING ), true ) ) {
			return array(
				'ok'      => false,
				'code'    => 'batch_not_active',
				'message' => __( 'Batch không ở trạng thái chạy.', 'trans' ),
				'batch'   => $batch,
			);
		}

		$drift = Batch::config_drift( $batch );
		if ( '' !== $drift ) {
			return array(
				'ok'      => false,
				'code'    => $drift,
				'message' => __( 'Cấu hình provider/model đã đổi so với batch.', 'trans' ),
				'batch'   => $batch,
			);
		}

		BatchDispatch::push_context( $batch_id, $user_id );
		self::$current = array(
			'job_id'   => $job_id,
			'batch_id' => $batch_id,
			'user_id'  => $user_id,
		);

		return array(
			'ok'      => true,
			'code'    => 'ok',
			'message' => '',
			'batch'   => $batch,
		);
	}

	public static function end(): void {
		if ( null !== self::$current && (int) self::$current['batch_id'] > 0 ) {
			// Chỉ pop nếu stack top khớp batch hiện tại.
			$active = BatchDispatch::active_batch_id();
			if ( $active === (int) self::$current['batch_id'] ) {
				BatchDispatch::pop_context();
			}
		}
		self::$current = null;
	}

	/**
	 * @return array{job_id: int, batch_id: int, user_id: int}|null
	 */
	public static function current(): ?array {
		return self::$current;
	}

	public static function current_batch_id(): int {
		if ( null !== self::$current && (int) self::$current['batch_id'] > 0 ) {
			return (int) self::$current['batch_id'];
		}
		$active = BatchDispatch::active_batch_id();

		return null !== $active ? $active : 0;
	}

	public static function current_job_id(): int {
		return null !== self::$current ? (int) self::$current['job_id'] : 0;
	}

	/**
	 * Nested UX Block: chỉ chạy job khi cùng batch chịu phí hoặc job lẻ trong context hiện tại.
	 *
	 * @param array<string, mixed> $job
	 */
	public static function may_run_nested( array $job ): bool {
		$job_batch = (int) ( $job['batch_id'] ?? 0 );
		$current   = self::current_batch_id();
		if ( $current > 0 ) {
			// Cùng batch chịu phí, hoặc job lẻ mới tạo trong context (sẽ gắn batch).
			return 0 === $job_batch || $job_batch === $current;
		}
		// Ngoài bulk: chỉ chạy job không thuộc batch khác.
		return $job_batch <= 0;
	}

	/**
	 * HTTP có được gửi không (cancel/pause/drift).
	 *
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function allow_http(): array {
		$batch_id = self::current_batch_id();
		if ( $batch_id <= 0 ) {
			return array( 'ok' => true, 'code' => 'ok', 'message' => '' );
		}
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array( 'ok' => false, 'code' => 'missing_batch', 'message' => __( 'Mất batch chịu phí.', 'trans' ) );
		}
		if ( ! empty( $batch['cancel_requested'] ) || in_array( (string) $batch['status'], array( Batch::STATUS_CANCELLING, Batch::STATUS_CANCELLED ), true ) ) {
			return array( 'ok' => false, 'code' => 'batch_cancelled', 'message' => __( 'Batch đã hủy — chặn request mới.', 'trans' ) );
		}
		if ( Batch::STATUS_PAUSED === (string) $batch['status'] || ! empty( $batch['pause_requested'] ) ) {
			return array( 'ok' => false, 'code' => 'batch_paused', 'message' => __( 'Batch tạm dừng — chặn request mới.', 'trans' ) );
		}
		$drift = Batch::config_drift( $batch );
		if ( '' !== $drift ) {
			return array( 'ok' => false, 'code' => $drift, 'message' => __( 'Config drift — chặn request.', 'trans' ) );
		}

		return array( 'ok' => true, 'code' => 'ok', 'message' => '' );
	}
}
