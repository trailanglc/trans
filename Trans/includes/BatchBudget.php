<?php
/**
 * Gate HTTP trong ngữ cảnh Bulk (pause/cancel). Không quản lý giá/ngân sách.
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
 * Trước HTTP: tôn BatchExecution. Sau HTTP: no-op (cột ngân sách schema cũ giữ nguyên).
 */
final class BatchBudget {

	/**
	 * @param array<string, mixed> $payload
	 * @return array{ok: bool, code: string, message: string, attempt_id: string}
	 */
	public static function before_http( array $payload ): array {
		unset( $payload );
		$allow = BatchExecution::allow_http();
		if ( ! $allow['ok'] ) {
			return array(
				'ok'         => false,
				'code'       => $allow['code'],
				'message'    => $allow['message'],
				'attempt_id' => '',
			);
		}

		$batch_id = BatchExecution::current_batch_id();
		if ( $batch_id > 0 && null === Batch::get( $batch_id ) ) {
			return array(
				'ok'         => false,
				'code'       => 'missing_batch',
				'message'    => __( 'Mất batch.', 'trans' ),
				'attempt_id' => '',
			);
		}

		return array(
			'ok'         => true,
			'code'       => 'ok',
			'message'    => '',
			'attempt_id' => '',
		);
	}

	/**
	 * @param array<string, mixed> $result
	 */
	public static function after_http( string $attempt_id, array $result ): void {
		unset( $attempt_id, $result );
	}
}
