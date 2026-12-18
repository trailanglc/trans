<?php
/**
 * Lệnh WP-CLI hữu hạn cho worker.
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
 * `wp trans work` chạy cùng Worker với cron.
 */
final class Cli {

	public static function register(): void {
		\WP_CLI::add_command( 'trans work', array( self::class, 'work' ) );
		\WP_CLI::add_command( 'trans links', array( self::class, 'links' ) );
	}

	/**
	 * Rà/đồng bộ link nội bộ, không dịch bằng AI.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<count>]
	 * : Số bài tối đa mỗi lượt, 1–50 (mặc định 10).
	 *
	 * [--scan]
	 * : Yêu cầu rà toàn bộ, giữ ý định đồng bộ đã có trong hàng chờ.
	 *
	 * [--sync]
	 * : Yêu cầu đồng bộ toàn bộ link hợp lệ.
	 */
	public static function links( array $args, array $assoc ): void {
		if ( ! LinkSync::ready() || ! Languages::resolve()->readiness()['ok'] ) {
			\WP_CLI::error( 'Chưa sẵn sàng đồng bộ link (schema/Polylang).' );
		}
		if ( isset( $assoc['scan'], $assoc['sync'] ) ) {
			\WP_CLI::error( 'Chỉ chọn một chế độ scan hoặc sync.' );
		}
		if ( isset( $assoc['scan'] ) || isset( $assoc['sync'] ) ) {
			LinkSync::request_scan( isset( $assoc['sync'] ) ? LinkSync::MANUAL : LinkSync::SCAN );
		}
		\WP_CLI::log( sprintf( 'Đã xử lý %d tác vụ link.', LinkSync::run( (int) ( $assoc['limit'] ?? 10 ) ) ) );
	}

	/**
	 * Chạy tối đa một số job đang chờ (cùng Worker với WP-Cron).
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<count>]
	 * : Số job tối đa, từ 1 đến 20. Mặc định 5.
	 *
	 * [--wait=<seconds>]
	 * : Chờ job tối đa 300 giây, kiểm tra mỗi 2 giây. Mặc định chạy một lượt.
	 *
	 * ## EXAMPLES
	 *
	 *     # Một lần (shared hosting / kiểm tra tay):
	 *     # wp trans work --limit=5
	 *
	 *     # VPS/Docker — vòng lặp do supervisor (xem docker/trans-worker.sh):
	 *     # không tự bật trên production; mẫu supervisord: docker/trans-worker.supervisord.conf.example
	 *
	 *     # Hosting không WP-CLI: cron hosting gọi wp-cron.php mỗi phút (nếu hỗ trợ).
	 *     # DISABLE_WP_CRON=true → bắt buộc hosting cron hoặc CLI runner.
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assoc
	 */
	public static function work( array $args, array $assoc ): void {
		unset( $args );
		$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 5;
		$limit = max( 1, min( 20, $limit ) );
		$wait = max( 0, min( 300, (int) ( $assoc['wait'] ?? 0 ) ) );
		Queue::mark_runner( Queue::SOURCE_CLI );
		self::maintain_links();
		self::maintain_terms();
		$next_links = time() + 10;
		if ( $wait > 0 ) {
			global $wpdb;
			$deadline = time() + $wait;
			$heartbeat = time() + 30;
			// Poll one indexed query. Avoid reloading WordPress and writing options while idle.
			while ( Queue::paused() || ! Jobs::has_claimable_now() ) {
				if ( '' !== (string) $wpdb->last_error ) {
					\WP_CLI::error( 'Không truy vấn được hàng đợi Trans.' );
				}
				$remaining = $deadline - time();
				if ( $remaining <= 0 ) {
					return;
				}
				if ( time() >= $heartbeat ) {
					Queue::mark_runner( Queue::SOURCE_CLI );
					$heartbeat = time() + 30;
				}
				if ( time() >= $next_links ) {
					self::maintain_links();
					self::maintain_terms();
					$next_links = time() + 10;
				}
				sleep( min( 2, $remaining ) );
			}
			// Drop request-local options cached at bootstrap before processing newly arrived work.
			if ( wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
		$results = Worker::run( $limit );

		if ( array() === $results ) {
			\WP_CLI::log( 'Không có job để chạy (worker đã được gọi).' );
			return;
		}

		foreach ( $results as $result ) {
			\WP_CLI::log( sprintf( 'job %d %s %s', $result['id'], $result['status'], $result['code'] ) );
		}
	}
	private static function maintain_terms(): void {
		try {
			TermJobs::run();
		} catch ( \Throwable $e ) {
			// A taxonomy/plugin/database error must not stop the post consumer.
			error_log( 'Trans: taxonomy runner failed (' . get_class( $e ) . ')' );
		}
	}
	private static function maintain_links(): void {
		// A persistent CLI process may have cached the options before a new request arrived.
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		} else {
			foreach ( array( LinkSync::OPTION_REQUEST, LinkSync::OPTION_PROGRESS, LinkSync::OPTION_AUTO, 'notoptions' ) as $key ) {
				wp_cache_delete( $key, 'options' );
			}
		}
		try {
			if ( LinkSync::due() ) {
				LinkSync::run( 10 );
			}
			if ( time() - (int) get_option( 'trans_term_link_last_run', 0 ) >= 300 ) {
				TermJobs::sync_links();
				update_option( 'trans_term_link_last_run', time(), false );
			}
		} catch ( \Throwable $e ) {
			// A link maintenance failure must never prevent translation from claiming work.
			error_log( 'Trans: link maintenance runner failed (' . get_class( $e ) . ')' );
		}
	}

}
