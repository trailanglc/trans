<?php
/** Standalone controller regression. No WordPress DB or provider needed. */
declare(strict_types=1);

namespace Trans {
    final class TermJobs {
        public static array $calls = array();
        public static bool $allowed = true;
        public static function ready(): bool { return true; }
        public static function allowed( string $tax, int $user ): bool { return self::$allowed && 'category' === $tax && 7 === $user; }
        public static function enqueue( int $id, string $tax, int $user, int $target, bool $fresh, bool $direct ): array {
            self::$calls[] = array( $id, $tax, $user, $target, $fresh, $direct );
            return array( 'id' => $id + 100, 'code' => 'queued' );
        }
    }
}
namespace {
    define( 'ABSPATH', __DIR__ );
    function absint( $value ): int { return abs( (int) $value ); }
    function wp_unslash( $value ) { return $value; }
    function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ); }
    function get_current_user_id(): int { return 7; }
    function check_ajax_referer( $action ): void {
        if ( 'trans_term_translate' !== $action || 'test' !== ( $_POST['_wpnonce'] ?? '' ) ) { throw new RuntimeException( 'nonce' ); }
    }
    final class Response extends RuntimeException {
        public function __construct( public bool $ok, public array $data ) { parent::__construct(); }
    }
    function wp_send_json_success( $data ): void { throw new Response( true, $data ); }
    function wp_send_json_error( $data, $status ): void { throw new Response( false, $data ); }
    require dirname( __DIR__ ) . '/includes/TermAdmin.php';
    function call_ajax( array $data ): Response {
        $_POST = $data + array( '_wpnonce' => 'test', 'taxonomy' => 'category' );
        try { \Trans\TermAdmin::ajax_enqueue(); } catch ( Response $response ) { return $response; }
        throw new RuntimeException( 'Missing JSON response' );
    }
    function verify( bool $ok, string $message ): void {
        if ( ! $ok ) { throw new RuntimeException( 'FAIL ' . $message ); }
        echo "OK $message\n";
    }
    $r = call_ajax( array( 'single' => 9, 'ids' => array( 5, 10 ), 'targets' => array( 9 => 40 ), 'fresh' => 1, 'command' => 'direct' ) );
    verify( $r->ok && count( $r->data['results'] ) === 1, 'one row overrides bulk selection' );
    verify( \Trans\TermJobs::$calls === array( array( 9, 'category', 7, 40, true, false ) ), 'AJAX never runs direct translation, target and fresh preserved' );
    \Trans\TermJobs::$calls = array();
    $r = call_ajax( array( 'ids' => array( 5, 10, 5, 0 ), 'targets' => array( 5 => 27 ), 'fresh' => 1 ) );
    verify( $r->ok && count( $r->data['results'] ) === 2, 'bulk deduplicates and ignores zero' );
    verify( \Trans\TermJobs::$calls === array( array( 5, 'category', 7, 27, false, false ), array( 10, 'category', 7, 0, false, false ) ), 'bulk passes chosen targets without direct or fresh mode' );
    \Trans\TermJobs::$calls = array();
    verify( ! call_ajax( array() )->ok && ! \Trans\TermJobs::$calls, 'empty selection rejected' );
    \Trans\TermJobs::$allowed = false;
    verify( ! call_ajax( array( 'single' => 9 ) )->ok && ! \Trans\TermJobs::$calls, 'capability denied before enqueue' );
    try {
        call_ajax( array( 'single' => 9, '_wpnonce' => 'invalid' ) );
        throw new RuntimeException( 'nonce not checked' );
    } catch ( RuntimeException $e ) {
        verify( 'nonce' === $e->getMessage(), 'nonce required' );
    }
}
