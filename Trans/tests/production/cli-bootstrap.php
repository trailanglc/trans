<?php
/** Loaded by WP-CLI --require ONLY in the isolated mocked test matrix. */
declare(strict_types=1);

WP_CLI::add_hook( 'after_wp_load', static function (): void {
    if ( ! defined( 'TRANS_PHASE6_FIXTURE' ) || true !== TRANS_PHASE6_FIXTURE
        || DB_NAME !== 'trans_phase6_fixture' || DB_HOST !== 'db'
        || $GLOBALS['wpdb']->prefix !== 'phase6_' || get_option( 'siteurl' ) !== 'http://trans-phase6.invalid:8080' ) {
        WP_CLI::error( 'Refusing fixture provider outside the isolated Phase 6 database.' );
    }
    \Trans\FakeProvider::bootstrap_tests();
    add_filter( 'trans_schedule_queue', '__return_false' );
    if ( file_put_contents( ABSPATH . '.phase6-cli-ready', 'ready', LOCK_EX ) === false ) {
        WP_CLI::error( 'Could not signal fixture CLI readiness.' );
    }
} );
