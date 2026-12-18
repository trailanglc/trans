<?php
/** Phase 6 disposable integration fixtures. wp eval-file fixture.php <mode>. */
// WP-CLI eval-file prepends a PHP closing tag; strict_types is not valid in that eval context.
// Keep strict_types in the plugin and standalone test files.

use Trans\Enqueue;
use Trans\FakeProvider;
use Trans\Jobs;
use Trans\Queue;
use Trans\Schema;
use Trans\Worker;

// Fail closed before any fixture writes: three independent environment checks.
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! defined( 'TRANS_PHASE6_FIXTURE' ) || true !== TRANS_PHASE6_FIXTURE
    || ! defined( 'DB_NAME' ) || DB_NAME !== 'trans_phase6_fixture' || DB_HOST !== 'db'
    || $GLOBALS['wpdb']->prefix !== 'phase6_' || get_option( 'siteurl' ) !== 'http://trans-phase6.invalid:8080' ) {
    throw new RuntimeException( 'Refusing to run outside the isolated Phase 6 fixture.' );
}

function phase6_assert( bool $ok, string $label ): void {
    if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $label ); }
    echo "OK: $label\n";
}

$mode = $args[0] ?? '';
wp_set_current_user( 1 );
// Use the actual core activation API in the normal CLI eval context. Admin
// setup wizards can redirect and exit(0) during `wp plugin activate`, which
// would make a bulk activation appear successful even when nothing was loaded.
$fixture_plugins = array(
    'polylang/polylang.php',
    'Trans/trans.php',
    'seo-by-rank-math/rank-math.php',
    'classic-editor/classic-editor.php',
    'easy-table-of-contents/easy-table-of-contents.php',
    'intelly-related-posts/index.php',
);
if ( $mode === 'activate' || $mode === 'verify_plugins' ) {
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    if ( $mode === 'activate' ) {
        $plugin = $args[1] ?? '';
        phase6_assert( in_array( $plugin, $fixture_plugins, true ), 'allowed fixture plugin ' . $plugin );
        $result = activate_plugin( $plugin ); // Real activation, including activation hooks.
        phase6_assert( ! is_wp_error( $result ), 'activate ' . $plugin . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) );
        phase6_assert( is_plugin_active( $plugin ), 'active option saved for ' . $plugin );
    } else {
        foreach ( $fixture_plugins as $plugin ) {
            phase6_assert( is_plugin_active( $plugin ), 'active on fresh WordPress load: ' . $plugin );
        }
        phase6_assert( defined( 'TRANS_VERSION' ) && class_exists( FakeProvider::class, false ), 'Trans bootstrap and FakeProvider loaded' );
    }
    echo "FINISH fixture:$mode\n";
    return;
}
if ( $mode === 'switch_theme' ) {
    $theme = $args[1] ?? '';
    phase6_assert( in_array( $theme, array( 'flatsome', 'trans-fixture-child' ), true ) && wp_get_theme( $theme )->exists(), 'fixture theme available' );
    switch_theme( $theme );
    phase6_assert( get_option( 'stylesheet' ) === $theme, 'fixture theme switched' );
    echo "FINISH fixture:$mode\n";
    return;
}
if ( $mode === 'bootstrap' ) {
    foreach ( array( 'vi' => 'vi', 'en' => 'en_US' ) as $slug => $locale ) {
        if ( ! in_array( $slug, pll_languages_list( array( 'fields' => 'slug' ) ), true ) ) {
            $language = PLL()->model->add_language( array( 'locale' => $locale, 'slug' => $slug, 'name' => $slug === 'vi' ? 'Vietnamese' : 'English', 'rtl' => false, 'flag' => $slug === 'vi' ? 'vn' : 'us' ) );
            phase6_assert( ! is_wp_error( $language ), 'create Polylang language ' . $slug );
        }
    }
    phase6_assert( pll_default_language() === 'vi', 'Vietnamese is default' );
    // Language setup has already been performed non-interactively.
    delete_transient( 'pll_activation_redirect' );
    echo "FINISH fixture:$mode\n";
    return;
}

phase6_assert( defined( 'TRANS_VERSION' ) && class_exists( FakeProvider::class, false ), 'Trans is loaded before fixture operations' );
FakeProvider::bootstrap_tests();
add_filter( 'trans_schedule_queue', '__return_false' );
Schema::migrate();
phase6_assert( (int) get_option( 'trans_schema_verified' ) === Schema::VERSION, 'schema verified' );
phase6_assert( PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3, 'PHP 8.3 container' );
phase6_assert( \Trans\Languages::resolve()->readiness()['ok'], 'Polylang ready' );

function phase6_source( string $label ): int {
    $id = wp_insert_post( array( 'post_title' => 'Nội dung thử nghiệm ' . $label, 'post_content' => '<p>Đây là nội dung thử nghiệm. <strong>Giữ cấu trúc HTML.</strong></p>', 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1, 'post_name' => 'phase6-' . $label . '-' . wp_generate_password( 8, false, false ) ), true );
    phase6_assert( ! is_wp_error( $id ) && $id > 0, 'fixture source ' . $label );
    pll_set_post_language( (int) $id, 'vi' );
    return (int) $id;
}

function phase6_enqueue( int $source ): int {
    $result = Enqueue::attempt( $source, 1 );
    phase6_assert( $result['code'] === 'queued' && $result['job_id'] > 0, 'job enqueued' );
    return (int) $result['job_id'];
}

function phase6_verify_draft( int $source, int $job, int $attempts, int $recoveries ): int {
    global $wpdb;
    $row = Jobs::job( $job );
    phase6_assert( $row && $row['status'] === Jobs::COMPLETED && $row['result_code'] === 'draft_created', 'job completed: ' . ( $row['result_code'] ?? 'missing' ) );
    phase6_assert( (int) $row['attempts'] === $attempts && (int) $row['auto_retries'] === $recoveries, 'expected attempt/recovery count' );
    $target = (int) pll_get_post( $source, 'en' );
    phase6_assert( $target > 0 && get_post_status( $target ) === 'draft' && (int) pll_get_post( $target, 'vi' ) === $source, 'bidirectional Polylang link, EN remains draft' );
    $found = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_trans_source_id' AND meta_value = %s", (string) $source ) );
    phase6_assert( array_map( 'intval', $found ) === array( $target ), 'exactly one created target' );
    phase6_assert( str_contains( (string) get_post_field( 'post_content', $target ), '<strong>' ), 'HTML structure retained' );
    phase6_assert( ! \Trans\Proposals::for_job( $job ), 'no accidental proposal' );
    return $target;
}

function phase6_delete( int $source ): void {
    $target = (int) pll_get_post( $source, 'en' );
    Jobs::delete_for_source( $source );
    if ( $target > 0 && $target !== $source ) { wp_delete_post( $target, true ); }
    wp_delete_post( $source, true );
}

function phase6_barrier( string $marker, bool $write = false ): void {
    // Shared disposable filesystem, not WP object cache. Bound every wait.
    $path = ABSPATH . '.phase6-' . $marker;
    if ( $write ) {
        phase6_assert( file_put_contents( $path, 'ready', LOCK_EX ) !== false, 'signal ' . $marker );
        return;
    }
    $deadline = microtime( true ) + 90;
    do {
        clearstatcache( true, $path );
        if ( is_file( $path ) ) { return; }
        usleep( 100000 );
    } while ( microtime( true ) < $deadline );
    throw new RuntimeException( 'Timed out waiting for ' . $marker );
}

$state = get_option( 'trans_phase6_state', array() );
switch ( $mode ) {
    case 'http_health':
        $response = wp_remote_get( home_url( '/' ), array( 'timeout' => 20, 'redirection' => 0, 'cookies' => array() ) );
        phase6_assert( ! is_wp_error( $response ), 'isolated frontend HTTP reachable' . ( is_wp_error( $response ) ? ': ' . $response->get_error_message() : '' ) );
        phase6_assert( 200 === (int) wp_remote_retrieve_response_code( $response ) && '' !== wp_remote_retrieve_body( $response ), 'real frontend home rendered' );
        break;
    case 'migration':
        global $wpdb;
        $source = phase6_source( 'migration' );
        $job = phase6_enqueue( $source );
        $before = Jobs::job( $job );
        // Simulate the exact v14 -> v15 additive column migration on a disposable DB.
        phase6_assert( $wpdb->query( 'ALTER TABLE ' . Schema::jobs_table() . ' DROP COLUMN auto_retries' ) !== false, 'simulate schema 14' );
        update_option( Schema::OPTION, 14 );
        delete_option( 'trans_schema_verified' );
        Schema::migrate();
        phase6_assert( (int) get_option( 'trans_schema_verified' ) === 15, 'v15 successfully verified' );
        $after = Jobs::job( $job );
        phase6_assert( $after && isset( $after['auto_retries'] ) && (int) $after['auto_retries'] === 0, 'existing job receives default retry count' );
        unset( $before['auto_retries'], $after['auto_retries'] );
        phase6_assert( $before === $after, 'existing job fields preserved' );
        Schema::repair();
        phase6_assert( (int) get_option( 'trans_schema_verified' ) === 15 && Jobs::job( $job ) !== null, 'repair idempotent' );
        phase6_delete( $source );
        break;
    case 'theme':
        $theme = \Trans\SiteStatus::collect()['theme'];
        $expected = $args[1] ?? '';
        phase6_assert( $theme['is_flatsome'] && $theme['stylesheet'] === $expected && $theme['is_child'] === ( $expected !== 'flatsome' ), 'recognizes active theme ' . $expected );
        phase6_assert( post_type_exists( 'blocks' ), 'Flatsome UX Block registered' );
        break;
    case 'setup':
        phase6_assert( empty( $state ), 'no unfinished Phase 6 fixture' );
        update_option( Queue::OPTION_PAUSED, '0' );
        Queue::save_settings( array( 'max_waiting' => 20 ) );
        foreach ( array( 'crash', 'race', 'direct', 'paused' ) as $key ) { $state[$key] = phase6_source( $key ); }
        $state['crash_job'] = phase6_enqueue( $state['crash'] );
        $state['race_job'] = phase6_enqueue( $state['race'] );
        update_option( 'trans_phase6_state', $state, false );
        break;
    case 'crash':
        add_filter( 'trans_test_checkpoint', static function ( $action, $name ) {
            if ( $name === 'after_link' ) {
                echo "CHECKPOINT: after durable Polylang link\n";
                flush();
                // The shell supervisor kills its own PHP child. Never self-signal
                // PID 1, which is protected inside a Linux PID namespace.
                phase6_barrier( 'crash-ready', true );
                sleep( 90 );
                throw new RuntimeException( 'Crash supervisor failed to stop worker' );
            }
            return $action;
        }, 10, 2 );
        Worker::run_job( $state['crash_job'] );
        throw new RuntimeException( 'Crash checkpoint not reached' );
    case 'recover':
        global $wpdb;
        $old = Jobs::job( $state['crash_job'] );
        $linked = (int) pll_get_post( $state['crash'], 'en' );
        phase6_assert( $old && $old['status'] === Jobs::RUNNING && $linked > 0, 'crashed running row and original linked draft exist' );
        phase6_assert( Jobs::claim_id( $state['crash_job'] ) === null, 'second process cannot claim live lease' );
        // Advance only this fixture lease instead of waiting the production timeout.
        phase6_assert( $wpdb->update( Schema::jobs_table(), array( 'lease_until' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $state['crash_job'] ) ) === 1, 'simulate elapsed lease' );
        phase6_assert( ! Jobs::renew_claim( $state['crash_job'], $old['claim_token'] ), 'expired owner cannot renew' );
        phase6_assert( ! Jobs::finish( $old, Jobs::COMPLETED, 'stale_write' ), 'expired owner cannot finish' );
        Worker::run_job( $state['crash_job'] );
        phase6_assert( phase6_verify_draft( $state['crash'], $state['crash_job'], 2, 1 ) === $linked, 'recovered original linked draft' );
        phase6_assert( ! Jobs::finish( $old, Jobs::FAILED, 'stale_write' ), 'old owner cannot overwrite completion' );
        break;
    case 'race':
        $side = $args[1] ?? '';
        phase6_assert( in_array( $side, array( 'a', 'b' ), true ), 'race contender specified' );
        phase6_barrier( 'race-' . $side, true );
        phase6_barrier( 'race-' . ( $side === 'a' ? 'b' : 'a' ) );
        // Both CLI processes are ready. Keep the winning claim occupied until
        // the separate manual request completes; this proves actual overlap.
        add_filter( 'trans_test_checkpoint', static function ( $action, $name ) {
            if ( $name === 'after_run_token' ) {
                phase6_barrier( 'race-claimed', true );
                phase6_barrier( 'direct-done' );
            }
            return $action;
        }, 10, 2 );
        $result = Worker::run_job( $state['race_job'] );
        phase6_assert( $result === null || $result['status'] === Jobs::COMPLETED, 'winner completes or loser cannot claim' );
        break;
    case 'direct':
        phase6_barrier( 'race-claimed' );
        try {
            phase6_assert( Jobs::job( $state['race_job'] )['status'] === Jobs::RUNNING, 'queued worker active during manual request' );
            $result = Enqueue::direct( $state['direct'], 1 );
            phase6_assert( $result['job_status'] === Jobs::COMPLETED, 'direct translation succeeds independently' );
            phase6_verify_draft( $state['direct'], $result['job_id'], 1, 0 );
            phase6_assert( Jobs::job( $state['race_job'] )['status'] === Jobs::RUNNING, 'queued claim remained active' );
        } finally { phase6_barrier( 'direct-done', true ); }
        break;
    case 'verify':
        phase6_verify_draft( $state['race'], $state['race_job'], 1, 0 );
        break;
    case 'pause':
        $job = phase6_enqueue( $state['paused'] );
        update_option( Queue::OPTION_PAUSED, '1' );
        try {
            phase6_assert( Queue::paused() && Worker::run( 1 ) === array(), 'background worker stops when paused' );
            phase6_assert( Jobs::job( $job )['status'] === Jobs::PENDING, 'pending job preserved' );
            $source = phase6_source( 'while-paused' );
            try {
                $result = Enqueue::direct( $source, 1 );
                phase6_assert( $result['job_status'] === Jobs::COMPLETED, 'manual translation remains available while paused' );
                phase6_verify_draft( $source, $result['job_id'], 1, 0 );
            } finally { phase6_delete( $source ); }
        } finally { update_option( Queue::OPTION_PAUSED, '0' ); }
        Worker::run_job( $job );
        phase6_verify_draft( $state['paused'], $job, 1, 0 );
        break;
    case 'cli_enqueue':
        phase6_barrier( 'cli-ready' );
        // Leave time for the actual worker to enter its polling loop.
        sleep( 3 );
        $state['cli'] = phase6_source( 'cli-idle' );
        $state['cli_job'] = phase6_enqueue( $state['cli'] );
        update_option( 'trans_phase6_state', $state, false );
        break;
    case 'cli_verify':
        phase6_verify_draft( $state['cli'], $state['cli_job'], 1, 0 );
        phase6_assert( get_option( Queue::OPTION_LAST_SOURCE ) === Queue::SOURCE_CLI, 'actual WP-CLI runner recorded' );
        break;
    case 'cleanup':
        foreach ( array( 'crash', 'race', 'direct', 'paused', 'cli' ) as $key ) { phase6_delete( $state[$key] ); }
        delete_option( 'trans_phase6_state' );
        break;
    default:
        throw new RuntimeException( 'Unknown fixture mode' );
}

echo "FINISH fixture:$mode\n";
