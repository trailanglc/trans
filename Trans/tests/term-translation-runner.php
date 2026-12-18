<?php
/** Integration in a disposable WP/Polylang test database; wp eval-file tests/term-translation-runner.php */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
use Trans\TermJobs;
use Trans\Schema;
use Trans\FakeProvider;
use Trans\Queue;
global $wpdb;
Schema::migrate();
wp_set_current_user( 1 );
if ( ! TermJobs::ready() || ! TermJobs::allowed( 'category', 1 ) ) { throw new RuntimeException( 'Missing Polylang/permissions' ); }
FakeProvider::bootstrap_tests();
$ids = array();
$slug = 'trans-term-' . strtolower( wp_generate_password( 8, false, false ) );
$assert = static function ( bool $ok, string $message ): void {
    if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $message ); }
    echo "OK: $message\n";
};
$make = static function ( string $name, string $lang, string $suffix, string $description = '' ) use ( &$ids, $slug ): int {
    $r = wp_insert_term( $name, 'category', array( 'slug' => $slug . $suffix, 'description' => $description ) );
    if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_code() ); }
    $id = (int) $r['term_id']; $ids[] = $id; pll_set_term_language( $id, $lang );
    return $id;
};
try {
    $source = $make( 'Danh mục ' . $slug, 'vi', '', '<p>Mô tả <strong>tiếng Việt</strong>.</p>' );
    $orphan = $make( 'Danh mục cũ ' . $slug, 'en', '-en', '<p>Mô tả cũ.</p>' );
    update_term_meta( $source, 'rank_math_title', 'Tiêu đề %sitename%' );
    // WordPress filters descriptions on insertion (e.g. may strip <p> under
    // its term KSES policy). Snapshot what was actually persisted BEFORE Trans.
    $snapshot_vi = static function ( int $id ): array {
        clean_term_cache( $id, 'category' );
        wp_cache_delete( $id, 'term_meta' );
        $term = get_term( $id, 'category', OBJECT, 'raw' );
        if ( ! $term instanceof WP_Term ) { throw new RuntimeException( 'VI fixture missing' ); }
        return array( $term->name, $term->slug, $term->description, $term->parent,
            pll_get_term_language( $id, 'slug' ), get_term_meta( $id, 'rank_math_title', true ) );
    };
    $vi_before = $snapshot_vi( $source );
    $assert( str_contains( $vi_before[2], '<strong>tiếng Việt</strong>' ) && 'vi' === $vi_before[4], 'VI fixture saved with expected text and markup' );
    echo 'VI fixture description before=' . wp_json_encode( $vi_before[2], JSON_UNESCAPED_UNICODE ) . "\n";
    $assert( 'choose_existing_en' === TermJobs::enqueue( $source, 'category', 1 )['code'], 'orphan collision requires explicit selection' );
    $job = TermJobs::enqueue( $source, 'category', 1, $orphan, true, true );
    $assert( 'ok' === $job['code'], 'direct translation succeeds' );
    $assert( TermJobs::linked( $source, 'category' ) === $orphan, 'repair preserves existing EN ID' );
    $term = get_term( $orphan, 'category' );
    $assert( str_starts_with( $term->name, 'EN:' ), 'name went through fake provider' );
    $assert( str_contains( $term->description, 'EN:' ) && str_contains( $term->description, '<strong>' ), 'description translated with HTML preserved' );
    $assert( $term->slug === $slug . '-en', 'existing permalink preserved' );
    $assert( str_contains( get_term_meta( $orphan, 'rank_math_title', true ), '%sitename%' ), 'Rank Math variable preserved' );
    $vi_after = $snapshot_vi( $source );
    if ( $vi_before !== $vi_after ) { echo 'VI fixture before/after=' . wp_json_encode( array( $vi_before, $vi_after ), JSON_UNESCAPED_UNICODE ) . "\n"; }
    $assert( $vi_before === $vi_after, 'VI unchanged (raw name, slug, description, parent, language, SEO)' );
    $next = TermJobs::enqueue( $source, 'category', 1, 0, false );
    $assert( $next['id'] > 0, 'linked term can be queued again' );
    $assert( 'already_queued' === TermJobs::enqueue( $source, 'category', 1 )['code'], 'no duplicate active job' );
    $edit = wp_update_term( $source, 'category', array( 'description' => 'Thay đổi trong lúc chờ' ) );
    $assert( ! is_wp_error( $edit ) && 'Thay đổi trong lúc chờ' === $snapshot_vi( $source )[2], 'source edit persisted while queued' );
    $job_row = static fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::term_jobs_table() . ' WHERE id=%d', $next['id'] ), ARRAY_A );
    // The ID path only claims direct_pending, not background pending jobs.
    TermJobs::run( $next['id'] );
    $assert( 'pending' === ( $job_row()['status'] ?? '' ), 'direct path cannot claim queued term' );
    $assert( ! Queue::paused(), 'background worker enabled for stale test' );
    $first = $wpdb->get_var( 'SELECT id FROM ' . Schema::term_jobs_table() . " WHERE status IN ('pending','running','mapping') ORDER BY id LIMIT 1" );
    $assert( (int) $first === (int) $next['id'], 'fixture is next background term (no unrelated claims)' );
    TermJobs::run();
    $row = $job_row();
    echo 'stale_term_job=' . wp_json_encode( array( 'status' => $row['status'] ?? '', 'code' => $row['code'] ?? '' ) ) . "\n";
    $assert( 'failed' === ( $row['status'] ?? '' ) && 'source_or_target_changed' === ( $row['code'] ?? '' ), 'stale source rejected' );
    $assert( $term->description === get_term( $orphan )->description, 'stale job leaves target unchanged' );
    $new = $make( 'Mới ' . $slug, 'vi', '-new', '<p>Xin chào.</p>' );
    $job = TermJobs::enqueue( $new, 'category', 1, 0, true, true );
    $target = TermJobs::linked( $new, 'category' );
    if ( $target ) { $ids[] = $target; }
    $assert( 'ok' === $job['code'] && $target > 0 && $target !== $new, 'create new linked taxonomy translation' );
} finally {
    global $wpdb;
    foreach ( $ids as $id ) {
        $wpdb->delete( Schema::term_jobs_table(), array( 'source_id' => $id ) );
        wp_delete_term( $id, 'category' );
    }
    FakeProvider::reset_bootstrap();
}

echo "PASS term-translation-runner\n";
