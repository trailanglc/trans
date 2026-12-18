<?php
/** Offline tests for shared pacing state and transport integration (no external HTTP). */
declare(strict_types=1);

namespace Trans {
    final class Settings {
        public static array $values = array( 'rate_limit_enabled' => true, 'rate_limit_rpm' => 30, 'rate_limit_gap' => 1.5, 'base_url' => 'https://fixture.invalid/v1', 'model' => 'fixture' );
        public static function stored_values(): array { return self::$values; }
    }
    final class Credentials {
        public static function sending_block( $requires = true ): ?array { return null; }
        public static function key(): string { return 'fixture'; }
        public static function redact( string $value ): string { return $value; }
    }
    final class EndpointPolicy {
        public static function completions_url( $base ): string { return $base . '/chat/completions'; }
        public static function models_url( $base ): string { return $base . '/models'; }
    }
    final class Worker { public static function renew_claims(): bool { return true; } }
    final class BatchBudget {
        public static function before_http( $payload ): array { return array( 'ok' => true, 'attempt_id' => '' ); }
        public static function after_http( $id, $result ): void {}
    }
    final class JobLog { public static function http( ...$args ): void {} public static function note( ...$args ): void {} }
}
namespace {
    define( 'ABSPATH', __DIR__ );
    define( 'DB_NAME', 'fixture' );
    function __( $value, $domain = '' ) { return $value; }
    function apply_filters( $name, $value ) { return $value; }
    function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
    function is_wp_error( $value ) { return false; }
    function wp_remote_retrieve_header( $response, $key ) { return $response['headers'][$key] ?? ''; }
    function wp_remote_retrieve_response_code( $response ) { return $response['code']; }
    function wp_remote_retrieve_body( $response ) { return '{}'; }
    function wp_remote_post( $url, $args ) { ++$GLOBALS['calls']; return array( 'code' => 429, 'headers' => array( 'retry-after' => '90' ) ); }
    function wp_remote_get( $url, $args ) { ++$GLOBALS['calls']; return array( 'code' => 429, 'headers' => array( 'retry-after' => '90' ) ); }
    final class MockDb {
        public string $options = 'fixture_options';
        public string $last_error = '';
        public ?string $raw = null;
        public bool $deny_lock = false;
        public bool $deny_write = false;
        public bool $locked = false;
        public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
        public function get_var( $query ) {
            if ( str_contains( $query[0], 'GET_LOCK' ) ) { if ( $this->deny_lock ) { return 0; } $this->locked = true; return 1; }
            if ( str_contains( $query[0], 'RELEASE_LOCK' ) ) { $this->locked = false; return 1; }
            return $this->raw;
        }
        public function query( $query ) {
            if ( ! $this->locked || $this->deny_write ) { return false; }
            $this->raw = $query[1][1]; return 1;
        }
    }
    $wpdb = new MockDb();
    $GLOBALS['calls'] = 0;
    require __DIR__ . '/../includes/RateLimiter.php';
    require __DIR__ . '/../includes/ChatClient.php';
    function check( $pass, $label ) {
        if ( ! $pass ) { fwrite( STDERR, "FAIL $label\n" ); exit( 1 ); }
        echo "OK $label\n";
    }
    use Trans\RateLimiter as R;
    use Trans\Settings as S;
    use Trans\ChatClient as C;
    check( R::next_slot( array( 'starts' => array( 100.0 ) ), 100.5, 30, 1.5 )['next'] === 101.5, '1.5 second minimum interval' );
    $starts = array_map( static fn( $i ) => 100 + $i * 1.5, range( 0, 29 ) );
    check( R::next_slot( array( 'starts' => $starts ), 145, 30, 1.5 )['next'] === 160.0, 'rolling RPM blocks the 31st request' );
    check( R::next_slot( array( 'starts' => $starts ), 160, 30, 1.5 )['next'] === 160.0, 'oldest request expires at 60 seconds' );
    check( R::next_slot( array( 'cooldown_until' => 200 ), 150, 30, 1.5 )['next'] === 200.0, 'cooldown overrides gap and RPM' );
    check( R::retry_after( '90', 100 ) === 90 && R::retry_after( gmdate( 'D, d M Y H:i:s', 190 ) . ' GMT', 100 ) === 90, 'Retry-After seconds and HTTP-date' );
    check( R::retry_after( 'invalid', 100 ) === 0 && R::retry_after( '900000', 100 ) === 86400, 'invalid and bounded Retry-After' );
    S::$values['rate_limit_gap'] = 0;
    check( null === R::acquire() && count( json_decode( $wpdb->raw, true )['starts'] ) === 1 && ! $wpdb->locked, 'reservation persists and releases DB lock' );
    $wpdb->deny_lock = true;
    check( 'rate_limiter_unavailable' === R::acquire()['code'], 'lock failure fails closed' );
    $wpdb->deny_lock = false; $wpdb->deny_write = true;
    check( 'rate_limiter_unavailable' === R::acquire()['code'] && ! $wpdb->locked, 'write failure fails closed and releases lock' );
    $wpdb->deny_write = false;
    $first = C::probe();
    check( 'rate_limit' === $first['code'] && $GLOBALS['calls'] === 1 && R::cooldown_remaining() >= 89, '429 stops HTTP retry and persists provider cooldown' );
    $blocked = C::probe();
    check( 'rate_wait' === $blocked['code'] && $GLOBALS['calls'] === 1, 'next translation blocked without network' );
    C::list_models();
    check( $GLOBALS['calls'] === 1, 'model listing shares cooldown' );
    S::$values['rate_limit_enabled'] = false;
    check( null === R::acquire() && 0 === R::cooldown_remaining(), 'operator can disable limiter' );
    echo "PASS rate-limiter-runner\n";
}
