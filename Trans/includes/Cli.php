<?php
/**
 * Lệnh WP-CLI hữu hạn cho worker.
 *
 * @package Trans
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
	 * Chạy tối đa một số job đang chờ.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<count>]
	 * : Số job tối đa, từ 1 đến 20. Mặc định 1.
	 *
	 * @param list<string>         $args
	 * @param array<string, mixed> $assoc
	 */
	public static function work( array $args, array $assoc ): void {
		unset( $args );
		$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 1;
		$limit = max( 1, min( 20, $limit ) );
		$results = Worker::run( $limit );

		if ( array() === $results ) {
			\WP_CLI::log( 'Không có job để chạy.' );
			return;
		}

		foreach ( $results as $result ) {
			\WP_CLI::log( sprintf( 'job %d %s %s', $result['id'], $result['status'], $result['code'] ) );
		}
	}
}
