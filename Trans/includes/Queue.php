<?php
/**
 * Giới hạn hàng chờ, khóa enqueue, hẹn cron runner, chẩn đoán chạy nền.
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
 * Đếm pending+retry là chỗ chờ; running hiển thị riêng.
 */
final class Queue {

	public const OPTION_PAUSED       = 'trans_worker_paused';

	/** Read across requests, including a CLI process already waiting for new work. */
	public static function paused(): bool {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION_PAUSED
		) );
		return '1' === $value || '' !== (string) $wpdb->last_error;
	}

	public const OPTION              = 'trans_queue_settings';
	public const OPTION_LAST_RUN     = 'trans_queue_last_runner_at';
	public const OPTION_LAST_SOURCE  = 'trans_queue_last_runner_source';
	public const OPTION_SCHEDULE     = 'trans_queue_schedule_status';
	public const CRON_HOOK           = 'trans_process_queue';
	public const DEFAULT_MAX_WAIT    = 20;
	public const LOCK_NAME           = 'trans_queue_enqueue'; // Prefix; actual lock is scoped to the site's jobs table.
	public const READY_STALE_SECONDS = 300;

	public const SOURCE_AJAX    = 'ajax';
	public const SOURCE_CRON    = 'cron';
	public const SOURCE_CLI     = 'cli';
	public const SOURCE_UNKNOWN = 'unknown';

	/**
	 * @return array{max_waiting: int}
	 */
	public static function settings(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$max = isset( $raw['max_waiting'] ) ? (int) $raw['max_waiting'] : self::DEFAULT_MAX_WAIT;

		return array(
			'max_waiting' => max( 1, min( 200, $max ) ),
		);
	}

	/**
	 * @param array{max_waiting?: int} $input
	 * @return array{ok: bool, code: string, message: string, settings: array{max_waiting: int}}
	 */
	public static function save_settings( array $input ): array {
		$max = isset( $input['max_waiting'] ) ? (int) $input['max_waiting'] : self::DEFAULT_MAX_WAIT;
		$max = max( 1, min( 200, $max ) );
		update_option(
			self::OPTION,
			array(
				'max_waiting' => $max,
			),
			false
		);

		return array(
			'ok'       => true,
			'code'     => 'saved',
			'message'  => __( 'Đã lưu giới hạn hàng chờ.', 'trans' ),
			'settings' => self::settings(),
		);
	}

	public static function max_waiting(): int {
		return self::settings()['max_waiting'];
	}

	/**
	 * @return array{ok: bool, count: int|null, code: string, message: string}
	 */
	public static function query_waiting_count(): array {
		return self::query_status_count(
			array( Jobs::PENDING, Jobs::RETRY ),
			__( 'Không đọc được số job đang chờ.', 'trans' )
		);
	}

	/**
	 * @return array{ok: bool, count: int|null, code: string, message: string}
	 */
	public static function query_running_count(): array {
		return self::query_status_count(
			array( Jobs::RUNNING ),
			__( 'Không đọc được số job đang chạy.', 'trans' )
		);
	}

	/** Job chiếm chỗ chờ: pending + retry. Trả 0 chỉ khi đếm thành công và thực sự trống. */
	public static function waiting_count(): int {
		$q = self::query_waiting_count();

		return $q['ok'] ? (int) $q['count'] : 0;
	}

	public static function running_count(): int {
		$q = self::query_running_count();

		return $q['ok'] ? (int) $q['count'] : 0;
	}

	public static function slots_free(): int {
		$q = self::query_waiting_count();
		if ( ! $q['ok'] ) {
			return 0;
		}

		return max( 0, self::max_waiting() - (int) $q['count'] );
	}

	/**
	 * Có job sẵn sàng ngay hoặc retry đã lên lịch (available_at trong tương lai).
	 *
	 * @return array{ok: bool, has_work: bool, code: string, message: string}
	 */
	public static function query_has_work_pending(): array {
		global $wpdb;

		$id = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM ' . Schema::jobs_table() . ' WHERE status IN (%s, %s) OR (status = %s AND lease_until IS NOT NULL AND lease_until < %s) ORDER BY id ASC LIMIT 1',
				Jobs::PENDING,
				Jobs::RETRY,
				Jobs::RUNNING,
				Jobs::now()
			)
		);
		$db = self::db_result( $id, __( 'Không kiểm tra được job chờ trong database.', 'trans' ) );
		if ( ! $db['ok'] ) {
			return array(
				'ok'       => false,
				'has_work' => false,
				'code'     => $db['code'],
				'message'  => $db['message'],
			);
		}

		return array(
			'ok'       => true,
			'has_work' => null !== $id && (int) $id > 0,
			'code'     => 'ok',
			'message'  => '',
		);
	}

	public static function has_work_pending(): bool {
		$q = self::query_has_work_pending();

		return $q['ok'] && $q['has_work'];
	}

	/**
	 * Thời điểm available_at sớm nhất của pending/retry (UTC).
	 */
	public static function next_available_at(): ?string {
		global $wpdb;

		$at = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN(available_at) FROM ' . Schema::jobs_table() . ' WHERE status IN (%s, %s)',
				Jobs::PENDING,
				Jobs::RETRY
			)
		);
		if ( null === $at && '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return is_string( $at ) && '' !== $at ? $at : null;
	}

	/**
	 * Job claimable ngay (pending/retry đến lượt hoặc running hết lease) — cùng điều kiện Jobs::claim.
	 *
	 * @return array{ok: bool, count: int|null, oldest_ready_at: string, oldest_wait_seconds: int, code: string, message: string}
	 */
	public static function query_ready_jobs(): array {
		global $wpdb;
		$now     = Jobs::now();
		$table   = Schema::jobs_table();
		$batches = Schema::batches_table();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS cnt,
					MIN(
						CASE
							WHEN j.status = %s AND j.lease_until IS NOT NULL AND j.lease_until < %s THEN j.lease_until
							ELSE j.available_at
						END
					) AS oldest
				FROM {$table} j
				LEFT JOIN {$batches} b ON b.id = j.batch_id
				WHERE j.available_at <= %s
				AND (j.status IN (%s, %s) OR (j.status = %s AND (j.lease_until IS NULL OR j.lease_until < %s)))
				AND (
					j.batch_id IS NULL OR j.batch_id = 0
					OR (
						b.cancel_requested = 0 AND b.pause_requested = 0
						AND b.status IN (%s, %s)
					)
				)",
				Jobs::RUNNING,
				$now,
				$now,
				Jobs::PENDING,
				Jobs::RETRY,
				Jobs::RUNNING,
				$now,
				Batch::STATUS_QUEUED,
				Batch::STATUS_RUNNING
			),
			ARRAY_A
		);
		if ( ( null === $row || ! is_array( $row ) ) && '' !== (string) $wpdb->last_error ) {
			return array(
				'ok'                  => false,
				'count'               => null,
				'oldest_ready_at'     => '',
				'oldest_wait_seconds' => 0,
				'code'                => self::classify_db_error( (string) $wpdb->last_error ),
				'message'             => __( 'Không đọc được job đã đến lượt.', 'trans' ),
			);
		}
		$count  = is_array( $row ) ? (int) ( $row['cnt'] ?? 0 ) : 0;
		$oldest = is_array( $row ) && is_string( $row['oldest'] ?? null ) ? (string) $row['oldest'] : '';
		$wait   = 0;
		if ( '' !== $oldest ) {
			$ts = strtotime( $oldest . ' UTC' );
			if ( false !== $ts ) {
				$wait = max( 0, time() - $ts );
			}
		}

		return array(
			'ok'                  => true,
			'count'               => $count,
			'oldest_ready_at'     => $oldest,
			'oldest_wait_seconds' => $wait,
			'code'                => 'ok',
			'message'             => '',
		);
	}

	/**
	 * Retry chưa đến available_at (không coi là kẹt).
	 *
	 * @return array{ok: bool, count: int|null, code: string, message: string}
	 */
	public static function query_retry_scheduled_count(): array {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::jobs_table() . ' WHERE status = %s AND available_at > %s',
				Jobs::RETRY,
				Jobs::now()
			)
		);
		$db = self::db_result( $count, __( 'Không đọc được job retry đã hẹn giờ.', 'trans' ) );
		if ( ! $db['ok'] ) {
			return array(
				'ok'      => false,
				'count'   => null,
				'code'    => $db['code'],
				'message' => $db['message'],
			);
		}

		return array(
			'ok'      => true,
			'count'   => (int) $count,
			'code'    => 'ok',
			'message' => '',
		);
	}

	/**
	 * Running quá lease — phục hồi bằng claim hiện có, không đưa failed lại queue.
	 *
	 * @return array{ok: bool, count: int|null, code: string, message: string}
	 */
	public static function query_expired_lease_count(): array {
		global $wpdb;

		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::jobs_table() . ' WHERE status = %s AND (lease_until IS NULL OR lease_until < %s)',
				Jobs::RUNNING,
				Jobs::now()
			)
		);
		$db = self::db_result( $count, __( 'Không đọc được job hết lease.', 'trans' ) );
		if ( ! $db['ok'] ) {
			return array(
				'ok'      => false,
				'count'   => null,
				'code'    => $db['code'],
				'message' => $db['message'],
			);
		}

		return array(
			'ok'      => true,
			'count'   => (int) $count,
			'code'    => 'ok',
			'message' => '',
		);
	}

	/**
	 * @return array{ok: bool, count: int|null, code: string, message: string}
	 */
	public static function query_failed_open_count(): array {
		return self::query_status_count(
			array( Jobs::FAILED, Jobs::STALE, Jobs::CONFLICT, Jobs::RECONCILE ),
			__( 'Không đọc được job thất bại.', 'trans' )
		);
	}

	/**
	 * @param string $source cron|cli|unknown
	 */
	public static function mark_runner( string $source = self::SOURCE_UNKNOWN ): void {
		$source = self::normalize_source( $source );
		update_option( self::OPTION_LAST_RUN, Jobs::now(), false );
		update_option( self::OPTION_LAST_SOURCE, $source, false );
	}

	public static function detect_runner_source(): string {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return self::SOURCE_CLI;
		}
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return self::SOURCE_CRON;
		}

		return wp_doing_ajax() ? self::SOURCE_AJAX : self::SOURCE_UNKNOWN;
	}

	public static function last_runner_at(): string {
		$raw = get_option( self::OPTION_LAST_RUN, '' );

		return is_string( $raw ) ? $raw : '';
	}

	public static function last_runner_source(): string {
		$raw = get_option( self::OPTION_LAST_SOURCE, '' );

		return self::normalize_source( is_string( $raw ) ? $raw : '' );
	}

	/**
	 * @return array{ok: bool, code: string, message: string, at: string, spawn_attempted_at: string}
	 */
	public static function last_schedule_status(): array {
		$raw = get_option( self::OPTION_SCHEDULE, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		return array(
			'ok'                 => ! isset( $raw['ok'] ) || (bool) $raw['ok'],
			'code'               => sanitize_key( (string) ( $raw['code'] ?? '' ) ),
			'message'            => self::safe_diag_text( (string) ( $raw['message'] ?? '' ) ),
			'at'                 => is_string( $raw['at'] ?? null ) ? (string) $raw['at'] : '',
			'spawn_attempted_at' => is_string( $raw['spawn_attempted_at'] ?? null ) ? (string) $raw['spawn_attempted_at'] : '',
		);
	}

	/**
	 * Hẹn cron theo Jobs::claim: claimable now → time(); chỉ retry tương lai → available_at.
	 * Giữ event đã due; kéo lịch về now khi job mới sẵn sàng trong lúc còn lịch tương lai.
	 *
	 * @return array{ok: bool, code: string, message: string, when: int|null, next_cron: int|false}
	 */
	public static function schedule_if_needed(): array {
		$empty = array(
			'ok'        => true,
			'code'      => 'no_work',
			'message'   => '',
			'when'      => null,
			'next_cron' => wp_next_scheduled( self::CRON_HOOK ),
		);

		if ( self::paused() ) {
			$empty['code'] = 'paused';
			return $empty;
		}
		if ( ! apply_filters( 'trans_schedule_queue', true ) ) {
			$result = array(
				'ok'        => true,
				'code'      => 'disabled',
				'message'   => __( 'Hẹn lịch bị tắt bởi bộ lọc kiểm thử.', 'trans' ),
				'when'      => null,
				'next_cron' => wp_next_scheduled( self::CRON_HOOK ),
			);
			self::store_schedule_status( $result );

			return $result;
		}

		global $wpdb;
		$next_at = Jobs::next_claimable_at();
		if ( '' !== (string) $wpdb->last_error ) {
			$result = array(
				'ok' => false, 'code' => self::classify_db_error( $wpdb->last_error ),
				'message' => __( 'Không đọc được lịch job từ database.', 'trans' ),
				'when' => null, 'next_cron' => $empty['next_cron'],
			);
			self::store_schedule_status( $result );
			return $result;
		}
		if ( null === $next_at ) {
			// A concurrent enqueue may already own the event. Let a stray single event expire.
			self::store_schedule_status( $empty );
			return $empty;
		}
		$when = max( time(), (int) strtotime( $next_at . ' UTC' ) );
		$cooldown = RateLimiter::cooldown_remaining();
		if ( $cooldown > 0 ) { $when = max( $when, time() + $cooldown ); }
		$claimable_now = $when <= time();
		$scheduled = wp_next_scheduled( self::CRON_HOOK );

		// Event đã due + còn việc → giữ nguyên, spawn (không unschedule chỉ vì quá giờ).
		if ( $cooldown > 0 && false !== $scheduled && (int) $scheduled < $when ) {
			wp_unschedule_event( (int) $scheduled, self::CRON_HOOK );
			$scheduled = false;
		}
		if ( false !== $scheduled && (int) $scheduled <= time() ) {
			$result = array(
				'ok'        => true,
				'code'      => 'already_scheduled',
				'message'   => __( 'Đã có lịch worker phù hợp.', 'trans' ),
				'when'      => (int) $scheduled,
				'next_cron' => (int) $scheduled,
			);
			self::store_schedule_status( $result );
			self::spawn_cron_soon( time() );

			return $result;
		}

		// Lịch tương lai nhưng vừa có job claimable now → kéo về now.
		if ( false !== $scheduled && (int) $scheduled > time() && $claimable_now ) {
			wp_unschedule_event( (int) $scheduled, self::CRON_HOOK );
			$scheduled = false;
		}

		if ( false !== $scheduled && (int) $scheduled <= $when + 2 ) {
			$result = array(
				'ok'        => true,
				'code'      => 'already_scheduled',
				'message'   => __( 'Đã có lịch worker phù hợp.', 'trans' ),
				'when'      => (int) $scheduled,
				'next_cron' => (int) $scheduled,
			);
			self::store_schedule_status( $result );
			self::spawn_cron_soon( (int) $scheduled );

			return $result;
		}
		if ( false !== $scheduled ) {
			wp_unschedule_event( (int) $scheduled, self::CRON_HOOK );
		}

		$ok         = wp_schedule_single_event( $when, self::CRON_HOOK );
		$next_after = wp_next_scheduled( self::CRON_HOOK );

		if ( false === $ok || is_wp_error( $ok ) ) {
			if ( false !== $next_after && abs( (int) $next_after - $when ) <= 2 ) {
				$result = array(
					'ok'        => true,
					'code'      => 'already_scheduled',
					'message'   => __( 'Đã có lịch worker phù hợp.', 'trans' ),
					'when'      => (int) $next_after,
					'next_cron' => (int) $next_after,
				);
				self::store_schedule_status( $result );
				self::spawn_cron_soon( (int) $next_after );

				return $result;
			}
			$result = array(
				'ok'        => false,
				'code'      => 'schedule_failed',
				'message'   => __( 'Không hẹn được WP-Cron cho worker. Job vẫn trong hàng đợi; có thể chạy bằng WP-CLI: wp trans work --limit=5', 'trans' ),
				'when'      => $when,
				'next_cron' => $next_after,
			);
			self::store_schedule_status( $result );

			return $result;
		}

		$result = array(
			'ok'        => true,
			'code'      => 'scheduled',
			'message'   => __( 'Đã hẹn worker qua WP-Cron.', 'trans' ),
			'when'      => $when,
			'next_cron' => false !== $next_after ? (int) $next_after : $when,
		);
		self::store_schedule_status( $result );
		self::spawn_cron_soon( (int) $result['when'] );

		return $result;
	}

	/**
	 * Hẹn lịch + spawn khi due (Admin enqueue). Không chạy Worker trong request này.
	 *
	 * @return array{ok: bool, code: string, message: string, when: int|null, next_cron: int|false, spawn_attempted_at?: string}
	 */
	public static function activate_worker(): array {
		$result = self::schedule_if_needed();
		$sched = self::last_schedule_status();
		if ( '' !== (string) ( $sched['spawn_attempted_at'] ?? '' ) ) {
			$result['spawn_attempted_at'] = (string) $sched['spawn_attempted_at'];
		}

		return $result;
	}

	/**
	 * Gợi ý WordPress kích cron sớm (không chạy worker trong request Admin).
	 *
	 * Môi trường có port mapping riêng cần cấu hình loopback rõ ràng; mặc định giữ URL WordPress.
	 */
	/**
	 * @return bool true nếu spawn_cron nhận request (không bị khóa doing_cron bỏ qua).
	 */
	private static function spawn_cron_soon( int $when ): bool {
		// Keep the durable cron event. The browser sends a separate worker request after acknowledgement.
		if ( doing_action( 'wp_ajax_trans_queue_group' ) || doing_action( 'wp_ajax_trans_queue_retry' ) ) {
			return false;
		}
		if ( $when > time() || ! function_exists( 'spawn_cron' ) || wp_doing_cron()
			|| ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			return false;
		}
		$ok = spawn_cron();
		// spawn_cron trả false khi đang khóa / không gửi được — không ghi "đã thử kích" giả.
		if ( false === $ok ) {
			return false;
		}
		self::record_spawn_attempt();

		return true;
	}

	private static function record_spawn_attempt(): void {
		$raw = get_option( self::OPTION_SCHEDULE, array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$raw['spawn_attempted_at'] = Jobs::now();
		if ( ! isset( $raw['at'] ) || ! is_string( $raw['at'] ) || '' === $raw['at'] ) {
			$raw['at'] = Jobs::now();
		}
		update_option( self::OPTION_SCHEDULE, $raw, false );
	}

	/**
	 * Sửa URL spawn cron khi siteurl trỏ localhost kèm cổng publish (Docker).
	 *
	 * @param array<string, mixed> $cron_request
	 * @return array<string, mixed>
	 */
	public static function filter_cron_request_loopback( array $cron_request ): array {
		// Only a site operator may opt into rewriting a local HTTP cron endpoint.
		$port = defined( 'TRANS_CRON_LOOPBACK_PORT' ) ? (int) TRANS_CRON_LOOPBACK_PORT : 0;
		if ( $port < 1 || $port > 65535 ) { return $cron_request; }
		$url = (string) ( $cron_request['url'] ?? '' );
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'http' !== strtolower( $parts['scheme'] ?? '' )
			|| ! in_array( strtolower( $parts['host'] ?? '' ), array( 'localhost', '127.0.0.1', '::1', '[::1]' ), true )
			|| isset( $parts['user'] ) || isset( $parts['pass'] )
			|| ! str_ends_with( $parts['path'] ?? '', '/wp-cron.php' ) ) {
			return $cron_request;
		}
		$cron_request['url'] = 'http://127.0.0.1' . ( 80 === $port ? '' : ':' . $port ) . $parts['path']
			. ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
		return $cron_request;
	}

	/**
	 * Hỗ trợ khi mở trang Hàng đợi: kéo lịch nếu claimable / due (không gọi mỗi lần poll).
	 */
	public static function nudge_overdue_cron(): array {
		return self::activate_worker();
	}

	/**
	 * Chỉ hẹn lại lịch (không dịch trong request Admin).
	 *
	 * @return array{ok: bool, code: string, message: string, when: int|null, next_cron: int|false}
	 */
	public static function reschedule_worker(): array {
		if ( ! self::has_work_pending() ) {
			return array(
				'ok'        => false,
				'code'      => 'no_work',
				'message'   => __( 'Không có job chờ để hẹn worker.', 'trans' ),
				'when'      => null,
				'next_cron' => wp_next_scheduled( self::CRON_HOOK ),
			);
		}

		$existing = wp_next_scheduled( self::CRON_HOOK );
		if ( false !== $existing && (int) $existing > time() && ! Jobs::has_claimable_now() ) {
			$result = array(
				'ok'        => true,
				'code'      => 'already_scheduled',
				'message'   => __( 'Đã có lịch worker phù hợp.', 'trans' ),
				'when'      => (int) $existing,
				'next_cron' => (int) $existing,
			);
			self::spawn_cron_soon( (int) $existing );

			return $result;
		}

		return self::activate_worker();
	}

	/** MariaDB advisory locks are shared across databases on one server. */
	public static function lock_name(): string {
		global $wpdb;
		return self::LOCK_NAME . '_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 32 );
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T|array{ok: false, code: string, message: string}
	 */
	public static function with_lock( callable $callback ) {
		global $wpdb;

		$lock = self::lock_name();
		$got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 10 ) );
		if ( null === $got || '' === (string) $got ) {
			$err = (string) $wpdb->last_error;
			if ( '' !== $err ) {
				return array(
					'ok'      => false,
					'code'    => self::classify_db_error( $err ),
					'message' => __( 'Không lấy được khóa hàng đợi do lỗi database.', 'trans' ),
				);
			}

			return array(
				'ok'      => false,
				'code'    => 'lock_error',
				'message' => __( 'Không lấy được khóa hàng đợi (GET_LOCK trả về NULL). Kiểm tra quyền MariaDB/MySQL.', 'trans' ),
			);
		}
		if ( '1' !== (string) $got ) {
			return array(
				'ok'      => false,
				'code'    => 'lock_busy',
				'message' => __( 'Hàng đợi đang bận. Hãy thử lại sau vài giây.', 'trans' ),
			);
		}
		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Snapshot + chẩn đoán cho Admin / AJAX (không gọi API dịch).
	 *
	 * @return array<string, mixed>
	 */
	public static function snapshot(): array {
		global $wpdb;
		$now = Jobs::now();
		$table = Schema::jobs_table();
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(CASE WHEN status IN (%s,%s) THEN 1 END) AS waiting_n,
					COUNT(CASE WHEN status = %s THEN 1 END) AS running_n,
					COUNT(CASE WHEN status = %s AND available_at > %s THEN 1 END) AS retry_n,
					COUNT(CASE WHEN status = %s AND lease_until < %s THEN 1 END) AS lease_n,
					COUNT(CASE WHEN status IN (%s,%s,%s,%s) THEN 1 END) AS failed_n
				FROM {$table} WHERE status IN (%s,%s,%s,%s,%s,%s,%s)",
				Jobs::PENDING, Jobs::RETRY, Jobs::RUNNING,
				Jobs::RETRY, $now, Jobs::RUNNING, $now,
				Jobs::FAILED, Jobs::STALE, Jobs::CONFLICT, Jobs::RECONCILE,
				Jobs::PENDING, Jobs::RETRY, Jobs::RUNNING, Jobs::FAILED, Jobs::STALE, Jobs::CONFLICT, Jobs::RECONCILE
			),
			ARRAY_A
		);
		$count_error = (string) $wpdb->last_error;
		// Keep the batch pause/cancel and lease predicates shared with the scheduler.
		$ready_q = self::query_ready_jobs();
		$sched     = self::last_schedule_status();
		$next_cron = wp_next_scheduled( self::CRON_HOOK );
		$last_at   = self::last_runner_at();
		$last_src  = self::last_runner_source();
		$disable   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		$db_ok   = is_array( $counts ) && $ready_q['ok'];
		$db_code = $db_ok ? '' : ( is_array( $counts ) ? $ready_q['code'] : self::classify_db_error( $count_error ) );
		$db_msg  = $db_ok ? '' : ( is_array( $counts ) ? $ready_q['message'] : __( 'Không đọc được thống kê hàng đợi.', 'trans' ) );
		$waiting = is_array( $counts ) ? (int) $counts['waiting_n'] : null;
		$running = is_array( $counts ) ? (int) $counts['running_n'] : null;
		$ready   = $ready_q['ok'] ? (int) $ready_q['count'] : null;
		$retry_n = is_array( $counts ) ? (int) $counts['retry_n'] : null;
		$lease_n = is_array( $counts ) ? (int) $counts['lease_n'] : null;
		$failed  = is_array( $counts ) ? (int) $counts['failed_n'] : null;

		$health = self::classify_health(
			array(
				'db_ok'               => $db_ok,
				'db_code'             => $db_code,
				'db_message'          => $db_msg,
				'waiting'             => $waiting,
				'running'             => $running,
				'ready'               => $ready,
				'retry_scheduled'     => $retry_n,
				'expired_lease'       => $lease_n,
				'failed'              => $failed,
				'oldest_wait_seconds' => (int) ( $ready_q['oldest_wait_seconds'] ?? 0 ),
				'next_cron'           => $next_cron,
				'last_runner_at'      => $last_at,
				'last_runner_source'  => $last_src,
				'schedule'            => $sched,
				'disable_wp_cron'     => $disable,
			)
		);

		return array(
			'waiting'             => $waiting,
			'running'             => $running,
			'max_waiting'         => self::max_waiting(),
			'slots_free'          => ( null !== $waiting ) ? max( 0, self::max_waiting() - $waiting ) : null,
			'ready'               => $ready,
			'retry_scheduled'     => $retry_n,
			'expired_lease'       => $lease_n,
			'failed'              => $failed,
			'oldest_ready_at'     => (string) ( $ready_q['oldest_ready_at'] ?? '' ),
			'oldest_wait_seconds' => (int) ( $ready_q['oldest_wait_seconds'] ?? 0 ),
			'next_cron'           => $next_cron,
			'last_runner_at'      => $last_at,
			'last_runner_source'  => $last_src,
			'spawn_attempted_at'  => (string) ( $sched['spawn_attempted_at'] ?? '' ),
			'schedule'            => $sched,
			'disable_wp_cron'     => $disable,
			'db_ok'               => $db_ok,
			'db_code'             => $db_code,
			'db_message'          => $db_msg,
			'health'              => $health,
			'cli_command'         => 'wp trans work --limit=5',
			'wp_cron_url'         => site_url( 'wp-cron.php' ),
		);
	}

	/**
	 * @param array<string, mixed> $ctx
	 * @return array{code: string, severity: string, title: string, detail: string, can_reschedule: bool}
	 */
	public static function classify_health( array $ctx ): array {
		$db_ok = ! empty( $ctx['db_ok'] );
		if ( ! $db_ok ) {
			return array(
				'code'           => 'db_error',
				'severity'       => 'error',
				'title'          => __( 'Hàng đợi không đọc/ghi được', 'trans' ),
				'detail'         => (string) ( $ctx['db_message'] ?? '' ),
				'can_reschedule' => false,
			);
		}

		if ( self::paused() ) {
			return array(
				'code' => 'paused',
				'severity' => 'info',
				'title' => __( 'Worker đang tạm dừng', 'trans' ),
				'detail' => __( 'Job đang chạy sẽ hoàn tất. Job chờ sẽ tiếp tục khi quản trị viên bật worker.', 'trans' ),
				'can_reschedule' => false,
			);
		}

		$sched = is_array( $ctx['schedule'] ?? null ) ? $ctx['schedule'] : array();
		if ( isset( $sched['ok'] ) && false === $sched['ok'] && 'schedule_failed' === (string) ( $sched['code'] ?? '' ) ) {
			$ready = (int) ( $ctx['ready'] ?? 0 );
			$wait  = (int) ( $ctx['waiting'] ?? 0 );
			if ( $ready > 0 || $wait > 0 ) {
				return array(
					'code'           => 'schedule_failed',
					'severity'       => 'warning',
					'title'          => __( 'Hẹn lịch thất bại', 'trans' ),
					'detail'         => (string) ( $sched['message'] ?? '' ),
					'can_reschedule' => true,
				);
			}
		}

		$waiting = (int) ( $ctx['waiting'] ?? 0 );
		$running = (int) ( $ctx['running'] ?? 0 );
		$ready   = (int) ( $ctx['ready'] ?? 0 );
		$retry_n = (int) ( $ctx['retry_scheduled'] ?? 0 );
		$lease_n = (int) ( $ctx['expired_lease'] ?? 0 );
		$failed  = (int) ( $ctx['failed'] ?? 0 );
		$last_at = (string) ( $ctx['last_runner_at'] ?? '' );
		$last_src = self::normalize_source( (string) ( $ctx['last_runner_source'] ?? '' ) );
		$next    = $ctx['next_cron'] ?? false;
		$disable = ! empty( $ctx['disable_wp_cron'] );
		$oldest_wait = (int) ( $ctx['oldest_wait_seconds'] ?? 0 );

		if ( $lease_n > 0 ) {
			return array(
				'code'           => 'expired_lease',
				'severity'       => 'warning',
				'title'          => __( 'Có job running quá lease', 'trans' ),
				'detail'         => __( 'Worker kế tiếp sẽ claim lại theo cơ chế hiện có. Job failed không bị đưa lại hàng đợi tự động.', 'trans' ),
				'can_reschedule' => $ready > 0 && ( false === $next || (int) $next <= time() ),
			);
		}

		if ( $running > 0 && 0 === $ready ) {
			return array(
				'code'           => 'running',
				'severity'       => 'info',
				'title'          => __( 'Worker đang xử lý', 'trans' ),
				'detail'         => __( 'Các tác vụ đang chạy đã được nhận.', 'trans' ),
				'can_reschedule' => false,
			);
		}

		if ( 0 === $waiting && 0 === $running ) {
			$detail = __( 'Hàng đợi trống.', 'trans' );
			if ( $failed > 0 ) {
				$detail = __( 'Không còn job chờ. Có job thất bại — mở bảng bên dưới để xem lỗi và Thử lại khi đủ điều kiện.', 'trans' );
			}

			return array(
				'code'           => $failed > 0 ? 'idle_with_failures' : 'empty',
				'severity'       => $failed > 0 ? 'warning' : 'info',
				'title'          => $failed > 0 ? __( 'Hàng đợi trống, còn job lỗi', 'trans' ) : __( 'Hàng đợi trống', 'trans' ),
				'detail'         => $detail,
				'can_reschedule' => false,
			);
		}

		if ( 0 === $ready && $retry_n > 0 && $waiting === $retry_n ) {
			return array(
				'code'           => 'waiting_scheduled',
				'severity'       => 'info',
				'title'          => __( 'Có lịch chạy, đang chờ tới giờ', 'trans' ),
				'detail'         => __( 'Job retry chưa đến available_at — không bị đánh dấu kẹt.', 'trans' ),
				'can_reschedule' => false,
			);
		}

		if ( $ready > 0 && '' === $last_at ) {
			return array(
				'code'           => 'ready_never_ran',
				'severity'       => 'warning',
				'title'          => __( 'Có job sẵn sàng nhưng chưa từng ghi nhận worker chạy', 'trans' ),
				'detail'         => self::hosting_hint( $disable, $last_src, false ),
				'can_reschedule' => false === $next || (int) $next <= time(),
			);
		}

		$cron_overdue = false !== $next && (int) $next < ( time() - 60 );
		$ready_stale  = $ready > 0 && $oldest_wait >= self::READY_STALE_SECONDS;
		if ( $ready > 0 && ( $cron_overdue || $ready_stale ) ) {
			$known_cli = self::SOURCE_CLI === $last_src && '' !== $last_at;
			if ( $disable && $known_cli ) {
				$detail = __( 'DISABLE_WP_CRON đang bật — WordPress không tự kích cron theo lượt truy cập. Đã thấy WP-CLI chạy worker trước đó; nếu job vẫn chờ hãy chạy lại wp trans work.', 'trans' );
			} elseif ( $disable ) {
				$detail = __( 'DISABLE_WP_CRON đang bật — WordPress không tự kích cron theo lượt truy cập. Dùng WP-CLI hoặc cron hosting gọi wp-cron.php / wp trans work.', 'trans' );
			} else {
				$detail = self::cron_due_detail();
			}

			return array(
				'code'           => 'ready_stale',
				'severity'       => 'warning',
				'title'          => __( 'Có job sẵn sàng đã chờ quá lâu hoặc lịch WP-Cron đã quá giờ', 'trans' ),
				'detail'         => $detail,
				'can_reschedule' => false === $next || (int) $next <= time(),
			);
		}

		if ( $ready > 0 || $running > 0 ) {
			$title = __( 'Đang chờ worker / đang chạy', 'trans' );
			$detail = '';
			if ( false !== $next && (int) $next > time() ) {
				$detail = sprintf(
					/* translators: %s: local datetime. */
					__( 'Có lịch chạy, đang chờ tới giờ (%s).', 'trans' ),
					wp_date( 'Y-m-d H:i:s', (int) $next )
				);
			} elseif ( false !== $next ) {
				$detail = self::cron_due_detail();
			} else {
				$detail = __( 'Chưa thấy lịch WP-Cron; có thể hẹn lại hoặc chạy WP-CLI.', 'trans' );
			}
			if ( $disable ) {
				$detail .= ' ' . __( 'DISABLE_WP_CRON đang bật — WordPress không tự kích cron theo lượt truy cập.', 'trans' );
				if ( self::SOURCE_CLI === $last_src ) {
					$detail .= ' ' . __( 'Đã ghi nhận WP-CLI chạy worker — không báo queue bị tắt.', 'trans' );
				}
			}

			return array(
				'code'           => 'waiting_scheduled',
				'severity'       => 'info',
				'title'          => $title,
				'detail'         => $detail,
				'can_reschedule' => false === $next,
			);
		}

		return array(
			'code'           => 'waiting_scheduled',
			'severity'       => 'info',
			'title'          => __( 'Có lịch chạy, đang chờ tới giờ', 'trans' ),
			'detail'         => '',
			'can_reschedule' => false,
		);
	}

	/**
	 * @param list<string> $statuses
	 * @return array{ok: bool, count: int|null, code: string, message: string}
	 */
	private static function query_status_count( array $statuses, string $fail_message ): array {
		global $wpdb;

		if ( array() === $statuses ) {
			return array(
				'ok'      => true,
				'count'   => 0,
				'code'    => 'ok',
				'message' => '',
			);
		}

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$count        = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Schema::jobs_table() . " WHERE status IN ({$placeholders})",
				...$statuses
			)
		);
		$db = self::db_result( $count, $fail_message );
		if ( ! $db['ok'] ) {
			return array(
				'ok'      => false,
				'count'   => null,
				'code'    => $db['code'],
				'message' => $db['message'],
			);
		}

		return array(
			'ok'      => true,
			'count'   => (int) $count,
			'code'    => 'ok',
			'message' => '',
		);
	}

	/**
	 * @param mixed $value
	 * @return array{ok: bool, code: string, message: string}
	 */
	private static function db_result( $value, string $fail_message ): array {
		global $wpdb;

		if ( null === $value && '' !== (string) $wpdb->last_error ) {
			return array(
				'ok'      => false,
				'code'    => self::classify_db_error( (string) $wpdb->last_error ),
				'message' => $fail_message,
			);
		}

		return array(
			'ok'      => true,
			'code'    => 'ok',
			'message' => '',
		);
	}

	public static function classify_db_error( string $error ): string {
		$lower = strtolower( $error );
		if ( str_contains( $lower, 'get_lock' ) || str_contains( $lower, 'release_lock' ) ) {
			return 'lock_error';
		}
		if ( str_contains( $lower, "doesn't exist" ) || str_contains( $lower, 'does not exist' ) || str_contains( $lower, 'unknown table' ) || str_contains( $lower, 'unknown column' ) ) {
			return 'schema_error';
		}
		if ( str_contains( $lower, 'access denied' ) || str_contains( $lower, 'command denied' ) || str_contains( $lower, 'permission' ) ) {
			return 'db_permission';
		}
		if ( '' !== trim( $error ) ) {
			return 'db_query_error';
		}

		return 'db_error';
	}

	/**
	 * @param array{ok: bool, code: string, message: string} $result
	 */
	private static function store_schedule_status( array $result ): void {
		$prev  = get_option( self::OPTION_SCHEDULE, array() );
		$spawn = '';
		if ( is_array( $prev ) && is_string( $prev['spawn_attempted_at'] ?? null ) ) {
			$spawn = (string) $prev['spawn_attempted_at'];
		}
		if ( isset( $result['spawn_attempted_at'] ) && is_string( $result['spawn_attempted_at'] ) ) {
			$spawn = (string) $result['spawn_attempted_at'];
		}
		update_option(
			self::OPTION_SCHEDULE,
			array(
				'ok'                 => ! empty( $result['ok'] ),
				'code'               => sanitize_key( (string) ( $result['code'] ?? '' ) ),
				'message'            => self::safe_diag_text( (string) ( $result['message'] ?? '' ) ),
				'at'                 => Jobs::now(),
				'spawn_attempted_at' => $spawn,
			),
			false
		);
	}

	private static function normalize_source( string $source ): string {
		$source = sanitize_key( $source );
		if ( in_array( $source, array( self::SOURCE_CRON, self::SOURCE_CLI, self::SOURCE_AJAX ), true ) ) {
			return $source;
		}

		return self::SOURCE_UNKNOWN;
	}

	private static function safe_diag_text( string $message ): string {
		$message = wp_strip_all_tags( $message );
		$message = preg_replace( '/sk-[A-Za-z0-9_-]+/', '[redacted]', $message ) ?? $message;

		return substr( $message, 0, 500 );
	}

	private static function hosting_hint( bool $disable_wp_cron, string $last_src, bool $assert_blocked ): string {
		unset( $assert_blocked );
		$parts = array();
		if ( $disable_wp_cron ) {
			$parts[] = __( 'DISABLE_WP_CRON đang bật — WordPress không tự kích cron theo lượt truy cập.', 'trans' );
		}
		if ( self::SOURCE_CLI === $last_src ) {
			$parts[] = __( 'Đã ghi nhận WP-CLI chạy worker trước đó — không báo queue bị tắt.', 'trans' );
		} else {
			$parts[] = __( 'Thử đóng Admin và đợi, hoặc chạy wp trans work --limit=5 / cron hosting gọi wp-cron.php.', 'trans' );
		}

		return implode( ' ', $parts );
	}

	/**
	 * Copy khi lịch đã tới giờ nhưng job chưa claim — phân biệt khóa doing_cron.
	 */
	private static function cron_due_detail(): string {
		$lock = get_transient( 'doing_cron' );
		if ( is_numeric( $lock ) && (float) $lock + WP_CRON_LOCK_TIMEOUT > microtime( true ) ) {
			return __( 'WP-Cron đang giữ khóa doing_cron (request trước chưa xong hoặc bị kẹt ~60s). Đợi hết khóa, bấm Hẹn lại worker, hoặc chạy wp trans work --limit=5. Không dịch trong request Admin.', 'trans' );
		}

		return __( 'Đã gửi kích WP-Cron; đợi request cron hoàn tất hoặc CLI runner (wp trans work). Không dịch trong request Admin.', 'trans' );
	}
}
