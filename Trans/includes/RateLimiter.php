<?php
/** Shared per-site API pacing. No provider secrets or payloads stored. */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class RateLimiter {
    private const OPTION = 'trans_rate_state';
    private const WAIT_SECONDS = 5;

    public static function enabled(): bool {
        return (bool) apply_filters( 'trans_rate_limit_enabled', Settings::stored_values()['rate_limit_enabled'] ?? true );
    }

    /** Read uncached state: all PHP processes must observe the same reservations. */
    private static function read(): ?array {
        global $wpdb;
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::OPTION ) );
        if ( '' !== (string) $wpdb->last_error ) { return null; }
        $state = json_decode( (string) $raw, true );
        return is_array( $state ) ? $state : array();
    }

    private static function write( array $state ): bool {
        global $wpdb;
        return false !== $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
            self::OPTION, wp_json_encode( $state )
        ) );
    }

    /** Atomic across cron, CLI and direct requests, including persistent object cache sites. */
    private static function locked( callable $callback ): ?array {
        global $wpdb;
        $lock = 'trans_rate_' . md5( DB_NAME . ':' . $wpdb->options );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,1)', $lock ) ) ) { return null; }
        try {
            $state = self::read();
            if ( null === $state ) { return null; }
            return $callback( $state );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    /** Pure rolling-window calculation, also used by the offline regression suite. */
    public static function next_slot( array $state, float $now, int $rpm, float $gap ): array {
        $times = array_values( array_filter( $state['starts'] ?? array(), static fn( $t ) => is_numeric( $t ) && (float) $t > $now - 60 ) );
        sort( $times, SORT_NUMERIC );
        $rpm = max( 1, min( 600, $rpm ) );
        $last = max( (float) ( $state['last'] ?? 0 ), $times ? (float) end( $times ) : 0 );
        $next = max( $now, $last + $gap, (float) ( $state['cooldown_until'] ?? 0 ) );
        if ( count( $times ) >= $rpm ) {
            $next = max( $next, (float) $times[count( $times ) - $rpm] + 60 );
        }
        return array( 'next' => $next, 'starts' => $times );
    }

    public static function cooldown_remaining(): int {
        if ( ! self::enabled() ) { return 0; }
        $state = self::read();
        return null === $state ? 5 : max( 0, (int) ceil( (float) ( $state['cooldown_until'] ?? 0 ) - microtime( true ) ) );
    }

    public static function wait_remaining(): int {
        if ( ! self::enabled() ) { return 0; }
        $state = self::read();
        if ( null === $state ) { return 5; }
        $now = microtime( true );
        $settings = Settings::stored_values();
        $slot = self::next_slot( $state, $now, (int) ( $settings['rate_limit_rpm'] ?? 30 ), (float) ( $settings['rate_limit_gap'] ?? 1.5 ) );
        return max( 0, (int) ceil( $slot['next'] - $now ) );
    }

    /** These are admission counters, not provider billing or a cross-site metric. */
    public static function snapshot(): ?array {
        $state = self::read();
        if ( null === $state ) { return null; }
        $now = microtime( true );
        $slot = self::next_slot( $state, $now, 600, 0 );
        return array( 'minute' => count( $slot['starts'] ), 'total_429' => (int) ( $state['total_429'] ?? 0 ), 'last_429' => (int) ( $state['last_429'] ?? 0 ) );
    }

    /** Short pacing waits only. Never hold a DB lock during sleep or remote HTTP. */
    public static function acquire(): ?array {
        if ( ! self::enabled() ) { return null; }
        $deadline = microtime( true ) + self::WAIT_SECONDS;
        do {
            $settings = Settings::stored_values();
            $result = self::locked( static function ( array $state ) use ( $settings ): ?array {
                $now = microtime( true );
                $slot = self::next_slot( $state, $now, (int) ( $settings['rate_limit_rpm'] ?? 30 ), (float) ( $settings['rate_limit_gap'] ?? 1.5 ) );
                if ( $slot['next'] > $now ) {
                    return array( 'wait' => $slot['next'] - $now );
                }
                $state['starts'] = array_merge( $slot['starts'], array( $now ) );
                $state['last'] = $now;
                return self::write( $state ) ? array( 'wait' => 0 ) : null;
            } );
            if ( null === $result ) {
                return array( 'code' => 'rate_limiter_unavailable', 'message' => __( 'Không thể xác nhận giới hạn API trong database; chưa gửi request.', 'trans' ) );
            }
            $wait = (float) $result['wait'];
            if ( $wait <= 0 ) { return null; }
            if ( microtime( true ) + $wait > $deadline ) {
                return array( 'code' => 'rate_wait', 'message' => sprintf( __( 'Đang giới hạn tốc độ API. Thử lại sau khoảng %d giây.', 'trans' ), (int) ceil( $wait ) ) );
            }
            usleep( (int) ceil( $wait * 1000000 ) );
        } while ( microtime( true ) < $deadline );
        return array( 'code' => 'rate_wait', 'message' => __( 'Đang chờ lượt gọi API. Vui lòng thử lại.', 'trans' ) );
    }

    /** Honor Retry-After (seconds or HTTP date); fallback to shared exponential cooldown. */
    public static function retry_after( string $header, int $now ): int {
        $header = trim( $header );
        if ( '' === $header ) { return 0; }
        if ( ctype_digit( $header ) ) { return max( 0, min( 86400, (int) $header ) ); }
        $date = strtotime( $header );
        return false === $date ? 0 : max( 0, min( 86400, $date - $now ) );
    }

    public static function cooldown( $response ): void {
        if ( ! self::enabled() ) { return; }
        $header = wp_remote_retrieve_header( $response, 'retry-after' );
        $retry = self::retry_after( is_string( $header ) ? $header : '', time() );
        self::locked( static function ( array $state ) use ( $retry ): ?array {
            $now = microtime( true );
            $last = (float) ( $state['last_429'] ?? 0 );
            $streak = $now - $last <= 600 ? min( 4, (int) ( $state['streak'] ?? 0 ) + 1 ) : 1;
            $delay = max( 60 * ( 2 ** ( $streak - 1 ) ), $retry );
            $state['last_429'] = $now;
            $state['total_429'] = (int) ( $state['total_429'] ?? 0 ) + 1;
            $state['streak'] = $streak;
            $state['cooldown_until'] = max( (float) ( $state['cooldown_until'] ?? 0 ), $now + $delay );
            return self::write( $state ) ? array() : null;
        } );
    }
}
