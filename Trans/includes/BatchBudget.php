<?php
/**
 * Reservation và đối soát chi phí theo từng HTTP attempt.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BatchBudget {

	public const STATUS_RESERVED = 'reserved';
	public const STATUS_SETTLED  = 'settled';
	public const STATUS_UNKNOWN  = 'unknown';
	public const STATUS_RELEASED = 'released';

	public const USAGE_PENDING         = 'pending';
	public const USAGE_KNOWN           = 'known';
	public const USAGE_KNOWN_ZERO      = 'known_zero';
	public const USAGE_MISSING         = 'missing';
	public const USAGE_TIMEOUT_UNKNOWN = 'timeout_unknown';

	/**
	 * Ước lượng mức giữ từ payload + trần output model. Không dùng dry-run estimate.
	 *
	 * @param array<string, mixed> $payload
	 * @param array{input_per_mtok: float, output_per_mtok: float, cached_input_per_mtok?: float|null} $price
	 * @return array{ok: bool, code: string, message: string, reserved_micros: int, tokens_in_est: int, tokens_out_est: int}
	 */
	public static function estimate_hold( array $payload, array $price ): array {
		$body = wp_json_encode( $payload );
		if ( ! is_string( $body ) || '' === $body ) {
			return array(
				'ok'               => false,
				'code'             => 'payload_unusable',
				'message'          => __( 'Không ước lượng được payload để giữ ngân sách.', 'trans' ),
				'reserved_micros'  => 0,
				'tokens_in_est'    => 0,
				'tokens_out_est'   => 0,
			);
		}
		if ( ! ModelPrices::is_positive( $price ) ) {
			return array(
				'ok'               => false,
				'code'             => 'price_unusable',
				'message'          => __( 'Thiếu giá đáng tin để giữ ngân sách.', 'trans' ),
				'reserved_micros'  => 0,
				'tokens_in_est'    => 0,
				'tokens_out_est'   => 0,
			);
		}

		$max_out = (int) apply_filters( 'trans_budget_max_output_tokens', 4096 );
		$max_out = max( 64, min( 128000, $max_out ) );
		if ( isset( $payload['max_tokens'] ) && (int) $payload['max_tokens'] > 0 ) {
			$max_out = min( $max_out, (int) $payload['max_tokens'] );
		}

		$tokens_in  = max( 1, (int) ceil( strlen( $body ) / 4 ) );
		$tokens_out = $max_out;
		$micros     = ModelPrices::cost_micros( $price, $tokens_in, $tokens_out );
		if ( $micros <= 0 ) {
			return array(
				'ok'               => false,
				'code'             => 'hold_unusable',
				'message'          => __( 'Mức giữ tính ra không đáng tin.', 'trans' ),
				'reserved_micros'  => 0,
				'tokens_in_est'    => $tokens_in,
				'tokens_out_est'   => $tokens_out,
			);
		}

		return array(
			'ok'              => true,
			'code'            => 'ok',
			'message'         => '',
			'reserved_micros' => $micros,
			'tokens_in_est'   => $tokens_in,
			'tokens_out_est'  => $tokens_out,
		);
	}

	/**
	 * Gate trước wp_remote_post. Fake / job lẻ: bỏ qua reserve tiền.
	 *
	 * @param array<string, mixed> $payload
	 * @return array{ok: bool, code: string, message: string, attempt_id: string}
	 */
	public static function before_http( array $payload ): array {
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
		if ( $batch_id <= 0 ) {
			return array( 'ok' => true, 'code' => 'ok', 'message' => '', 'attempt_id' => '' );
		}

		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array( 'ok' => false, 'code' => 'missing_batch', 'message' => __( 'Mất batch.', 'trans' ), 'attempt_id' => '' );
		}

		$config = is_array( $batch['config'] ) ? $batch['config'] : array();
		if ( ! empty( $config['fake_provider'] ) ) {
			// Batch Fake: Worker không đi ChatClient — không reserve tiền.
			return array( 'ok' => true, 'code' => 'ok', 'message' => '', 'attempt_id' => '' );
		}

		$price = is_array( $batch['price_snapshot'] ) ? $batch['price_snapshot'] : null;
		if ( null === $price || ! ModelPrices::is_positive( $price ) ) {
			return array(
				'ok'         => false,
				'code'       => 'price_required',
				'message'    => __( 'Batch thiếu giá snapshot — chặn gửi HTTP.', 'trans' ),
				'attempt_id' => '',
			);
		}

		$hold = self::estimate_hold( $payload, $price );
		if ( ! $hold['ok'] ) {
			return array(
				'ok'         => false,
				'code'       => $hold['code'],
				'message'    => $hold['message'],
				'attempt_id' => '',
			);
		}

		$cap = $batch['budget_cap_micros'] ?? null;
		if ( null === $cap || (int) $cap <= 0 ) {
			return array(
				'ok'         => false,
				'code'       => 'budget_required',
				'message'    => __( 'Batch thiếu budget cap — chặn gửi HTTP.', 'trans' ),
				'attempt_id' => '',
			);
		}

		$attempt_id = wp_generate_uuid4();
		$reserved   = self::reserve_atomic( $batch_id, (int) $hold['reserved_micros'], $attempt_id, BatchExecution::current_job_id() );
		if ( ! $reserved['ok'] ) {
			if ( 'budget_exhausted' === $reserved['code'] ) {
				self::pause_exhausted( $batch_id );
			}

			return array(
				'ok'         => false,
				'code'       => $reserved['code'],
				'message'    => $reserved['message'],
				'attempt_id' => '',
			);
		}

		return array(
			'ok'         => true,
			'code'       => 'ok',
			'message'    => '',
			'attempt_id' => $attempt_id,
		);
	}

	/**
	 * Đối soát một lần theo attempt_id.
	 *
	 * @param array{
	 *     ok: bool,
	 *     code: string,
	 *     prompt_tokens?: int|null,
	 *     completion_tokens?: int|null,
	 *     prompt_tokens_known?: bool,
	 *     completion_tokens_known?: bool
	 * } $result
	 */
	public static function after_http( string $attempt_id, array $result ): void {
		if ( '' === $attempt_id ) {
			return;
		}
		$row = self::get_attempt( $attempt_id );
		if ( null === $row ) {
			return;
		}
		if ( self::STATUS_SETTLED === (string) $row['status'] || self::STATUS_RELEASED === (string) $row['status'] ) {
			return; // Idempotent.
		}
		if ( self::STATUS_UNKNOWN === (string) $row['status'] && self::is_known_usage( $result ) ) {
			// Đối soát muộn từ unknown → settled.
			self::settle_from_unknown( $row, $result );

			return;
		}
		if ( self::STATUS_RESERVED !== (string) $row['status'] ) {
			return;
		}

		$batch_id = (int) $row['batch_id'];
		$hold     = (int) $row['reserved_micros'];

		if ( self::is_timeout_or_crash_unknown( $result ) ) {
			self::mark_unknown( $row, $result );

			return;
		}

		if ( ! self::is_known_usage( $result ) ) {
			self::mark_unknown( $row, $result );

			return;
		}

		$prompt = (int) ( $result['prompt_tokens'] ?? 0 );
		$compl  = (int) ( $result['completion_tokens'] ?? 0 );
		$batch  = Batch::get( $batch_id );
		$price  = is_array( $batch['price_snapshot'] ?? null ) ? $batch['price_snapshot'] : null;
		$spent  = ( null !== $price && ModelPrices::is_positive( $price ) )
			? ModelPrices::cost_micros( $price, $prompt, $compl )
			: 0;

		$usage_state = ( 0 === $prompt && 0 === $compl ) ? self::USAGE_KNOWN_ZERO : self::USAGE_KNOWN;
		self::settle_reserved( $row, $spent, $prompt, $compl, $usage_state, (string) ( $result['code'] ?? '' ) );
		unset( $hold );
	}

	/**
	 * @param array<string, mixed> $result
	 */
	public static function is_known_usage( array $result ): bool {
		return ! empty( $result['prompt_tokens_known'] ) && ! empty( $result['completion_tokens_known'] );
	}

	/**
	 * @param array<string, mixed> $result
	 */
	private static function is_timeout_or_crash_unknown( array $result ): bool {
		$code = (string) ( $result['code'] ?? '' );

		return in_array( $code, array( 'timeout', 'crash_after_send' ), true );
	}

	/**
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function reserve_atomic( int $batch_id, int $micros, string $attempt_id, int $job_id ): array {
		global $wpdb;

		$micros = max( 0, $micros );
		if ( $micros <= 0 || '' === $attempt_id ) {
			return array( 'ok' => false, 'code' => 'bad_reserve', 'message' => __( 'Reservation không hợp lệ.', 'trans' ) );
		}

		$table = Schema::batches_table();
		$now   = Jobs::now();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET budget_reserved_micros = budget_reserved_micros + %d, updated_at = %s
				WHERE id = %d
				AND cancel_requested = 0
				AND pause_requested = 0
				AND status IN (%s, %s)
				AND budget_cap_micros IS NOT NULL
				AND budget_cap_micros > 0
				AND (budget_spent_micros + budget_reserved_micros + %d) <= budget_cap_micros",
				$micros,
				$now,
				$batch_id,
				Batch::STATUS_QUEUED,
				Batch::STATUS_RUNNING,
				$micros
			)
		);
		if ( 1 !== (int) $updated ) {
			return array(
				'ok'      => false,
				'code'    => 'budget_exhausted',
				'message' => __( 'Không đủ ngân sách để giữ cho attempt này.', 'trans' ),
			);
		}

		$row = array(
			'attempt_id'      => $attempt_id,
			'batch_id'        => $batch_id,
			'status'          => self::STATUS_RESERVED,
			'reserved_micros' => $micros,
			'usage_state'     => self::USAGE_PENDING,
			'created_at'      => $now,
		);
		$fmt = array( '%s', '%d', '%s', '%d', '%s', '%s' );
		if ( $job_id > 0 ) {
			$row['job_id'] = $job_id;
			$fmt[]         = '%d';
		}
		$ok = $wpdb->insert( Schema::http_attempts_table(), $row, $fmt );
		if ( false === $ok ) {
			// Nhả reserve nếu không ghi được attempt.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET budget_reserved_micros = GREATEST(0, budget_reserved_micros - %d), updated_at = %s WHERE id = %d",
					$micros,
					$now,
					$batch_id
				)
			);

			return array( 'ok' => false, 'code' => 'attempt_insert_failed', 'message' => __( 'Không ghi được attempt.', 'trans' ) );
		}

		return array( 'ok' => true, 'code' => 'ok', 'message' => '' );
	}

	public static function pause_exhausted( int $batch_id ): void {
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return;
		}
		$spent    = (int) $batch['budget_spent_micros'];
		$reserved = (int) $batch['budget_reserved_micros'];
		$unknown  = (int) $batch['budget_unknown_requests'];
		$msg      = sprintf(
			/* translators: 1: spent micros, 2: reserved, 3: unknown count */
			__( 'Hết ngân sách. Đã ghi nhận %1$d µUSD, đang giữ %2$d µUSD, chưa xác định %3$d request. Không tự resume.', 'trans' ),
			$spent,
			$reserved,
			$unknown
		);
		Batch::update(
			$batch_id,
			array(
				'status'         => Batch::STATUS_PAUSED,
				'pause_requested'=> 1,
				'error_code'     => 'budget_exhausted',
				'error_message'  => $msg,
			)
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get_attempt( string $attempt_id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::http_attempts_table() . ' WHERE attempt_id = %s LIMIT 1',
				$attempt_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $result
	 */
	private static function mark_unknown( array $row, array $result ): void {
		global $wpdb;

		$attempt_id = (string) $row['attempt_id'];
		$batch_id   = (int) $row['batch_id'];
		$now        = Jobs::now();
		$code       = (string) ( $result['code'] ?? '' );
		$usage      = 'timeout' === $code || 'crash_after_send' === $code
			? self::USAGE_TIMEOUT_UNKNOWN
			: self::USAGE_MISSING;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::http_attempts_table() . ' SET status = %s, usage_state = %s, http_code = %s, settled_at = %s
				WHERE attempt_id = %s AND status = %s',
				self::STATUS_UNKNOWN,
				$usage,
				$code,
				$now,
				$attempt_id,
				self::STATUS_RESERVED
			)
		);
		if ( 1 !== (int) $updated ) {
			return;
		}

		$table = Schema::batches_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET budget_unknown_requests = budget_unknown_requests + 1, updated_at = %s WHERE id = %d",
				$now,
				$batch_id
			)
		);
		// Giữ reserved_micros đến khi đối soát được — không trừ.
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, mixed> $result
	 */
	private static function settle_from_unknown( array $row, array $result ): void {
		global $wpdb;

		$batch_id = (int) $row['batch_id'];
		$hold     = (int) $row['reserved_micros'];
		$prompt   = (int) ( $result['prompt_tokens'] ?? 0 );
		$compl    = (int) ( $result['completion_tokens'] ?? 0 );
		$batch    = Batch::get( $batch_id );
		$price    = is_array( $batch['price_snapshot'] ?? null ) ? $batch['price_snapshot'] : null;
		$spent    = ( null !== $price && ModelPrices::is_positive( $price ) )
			? ModelPrices::cost_micros( $price, $prompt, $compl )
			: 0;
		$usage    = ( 0 === $prompt && 0 === $compl ) ? self::USAGE_KNOWN_ZERO : self::USAGE_KNOWN;
		$now      = Jobs::now();

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::http_attempts_table() . ' SET status = %s, spent_micros = %d, prompt_tokens = %d, completion_tokens = %d,
				usage_state = %s, http_code = %s, settled_at = %s WHERE attempt_id = %s AND status = %s',
				self::STATUS_SETTLED,
				$spent,
				$prompt,
				$compl,
				$usage,
				(string) ( $result['code'] ?? 'ok' ),
				$now,
				(string) $row['attempt_id'],
				self::STATUS_UNKNOWN
			)
		);
		if ( 1 !== (int) $updated ) {
			return;
		}

		$table = Schema::batches_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET
					budget_reserved_micros = GREATEST(0, budget_reserved_micros - %d),
					budget_spent_micros = budget_spent_micros + %d,
					budget_unknown_requests = GREATEST(0, budget_unknown_requests - 1),
					updated_at = %s
				WHERE id = %d",
				$hold,
				$spent,
				$now,
				$batch_id
			)
		);
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function settle_reserved( array $row, int $spent, int $prompt, int $compl, string $usage_state, string $http_code ): void {
		global $wpdb;

		$hold   = (int) $row['reserved_micros'];
		$now    = Jobs::now();
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::http_attempts_table() . ' SET status = %s, spent_micros = %d, prompt_tokens = %d, completion_tokens = %d,
				usage_state = %s, http_code = %s, settled_at = %s WHERE attempt_id = %s AND status = %s',
				self::STATUS_SETTLED,
				$spent,
				$prompt,
				$compl,
				$usage_state,
				$http_code,
				$now,
				(string) $row['attempt_id'],
				self::STATUS_RESERVED
			)
		);
		if ( 1 !== (int) $updated ) {
			return;
		}

		$table = Schema::batches_table();
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET
					budget_reserved_micros = GREATEST(0, budget_reserved_micros - %d),
					budget_spent_micros = budget_spent_micros + %d,
					updated_at = %s
				WHERE id = %d",
				$hold,
				$spent,
				$now,
				(int) $row['batch_id']
			)
		);
	}

	/**
	 * Snapshot ngân sách cho UI / test.
	 *
	 * @return array{spent: int, reserved: int, unknown_requests: int, cap: int|null}
	 */
	public static function snapshot( int $batch_id ): array {
		$batch = Batch::get( $batch_id );
		if ( null === $batch ) {
			return array(
				'spent'            => 0,
				'reserved'         => 0,
				'unknown_requests' => 0,
				'cap'              => null,
			);
		}

		return array(
			'spent'            => (int) $batch['budget_spent_micros'],
			'reserved'         => (int) $batch['budget_reserved_micros'],
			'unknown_requests' => (int) $batch['budget_unknown_requests'],
			'cap'              => null !== $batch['budget_cap_micros'] ? (int) $batch['budget_cap_micros'] : null,
		);
	}
}
