<?php
/** Integration in a disposable WP/Polylang test database; wp eval-file tests/term-translation-runner.php */
if ( ! defined( 'ABSPATH' ) ) { exit( 1 ); }
use Trans\TermJobs;
use Trans\Schema;
use Trans\FakeProvider;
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
    $assert( 'choose_existing_en' === TermJobs::enqueue( $source, 'category', 1 )['code'], 'orphan collision requires explicit selection' );
    $job = TermJobs::enqueue( $source, 'category', 1, $orphan, true, true );
    $assert( 'ok' === $job['code'], 'direct translation succeeds' );
    $assert( TermJobs::linked( $source, 'category' ) === $orphan, 'repair preserves existing EN ID' );
    $term = get_term( $orphan, 'category' );
    $assert( str_starts_with( $term->name, 'EN:' ), 'name went through fake provider' );
    $assert( str_contains( $term->description, 'EN:' ) && str_contains( $term->description, '<strong>' ), 'description translated with HTML preserved' );
    $assert( $term->slug === $slug . '-en', 'existing permalink preserved' );
    $assert( str_contains( get_term_meta( $orphan, 'rank_math_title', true ), '%sitename%' ), 'Rank Math variable preserved' );
    $assert( get_term( $source )->description === '<p>Mô tả <strong>tiếng Việt</strong>.</p>', 'VI unchanged' );
    $next = TermJobs::enqueue( $source, 'category', 1, 0, false );
    $assert( $next['id'] > 0, 'linked term can be queued again' );
    $assert( 'already_queued' === TermJobs::enqueue( $source, 'category', 1 )['code'], 'no duplicate active job' );
    wp_update_term( $source, 'category', array( 'description' => 'Thay đổi trong lúc chờ' ) );
    TermJobs::run( $next['id'] );
    global $wpdb;
    $row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::term_jobs_table() . ' WHERE id=%d', $next['id'] ), ARRAY_A );
    $assert( 'source_or_target_changed' === $row['code'], 'stale source rejected' );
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
