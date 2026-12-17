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
		if ( $wait > 0 ) {
			global $wpdb;
			$deadline = time() + $wait;
			// Poll one indexed query. Avoid reloading WordPress and writing options while idle.
			while ( Queue::paused() || ! Jobs::has_claimable_now() ) {
				if ( '' !== (string) $wpdb->last_error ) {
					\WP_CLI::error( 'Không truy vấn được hàng đợi Trans.' );
				}
				$remaining = $deadline - time();
				if ( $remaining <= 0 ) {
					return;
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
}
