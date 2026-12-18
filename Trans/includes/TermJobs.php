<?php
declare(strict_types=1);
namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Taxonomy translations have their own identity and durable history (never post IDs). */
final class TermJobs {
    public const HOOK = 'trans_process_terms';
    private static bool $kick = false;

    public static function register(): void {
        add_action( self::HOOK, array( self::class, 'run' ) );
        add_action( LinkSync::WATCHDOG, array( self::class, 'run' ), 20 );
        add_action( LinkSync::WATCHDOG, array( self::class, 'sync_links' ), 30 );
        add_action( 'shutdown', array( self::class, 'kick' ), 21 );
        register_deactivation_hook( TRANS_FILE, static function () { wp_clear_scheduled_hook( self::HOOK ); } );
    }

    public static function ready(): bool {
        return (int) get_option( 'trans_schema_verified' ) >= 14 && function_exists( 'pll_get_term_language' ) && function_exists( 'pll_save_term_translations' );
    }

    public static function allowed( string $taxonomy, int $user ): bool {
        $tax = get_taxonomy( $taxonomy );
        return $user > 0 && in_array( $taxonomy, array( 'category', 'post_tag', 'block_category', 'block_categories' ), true )
            && $tax && function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy )
            && user_can( $user, $tax->cap->manage_terms ) && user_can( $user, $tax->cap->edit_terms );
    }

    public static function term( int $id, string $taxonomy, string $lang ): ?\WP_Term {
        $t = get_term( $id, $taxonomy, OBJECT, 'raw' );
        return $t instanceof \WP_Term && pll_get_term_language( $id, 'slug' ) === $lang ? $t : null;
    }

    public static function linked( int $id, string $taxonomy ): int {
        $en = (int) pll_get_term( $id, 'en' );
        return $en !== $id && $en > 0 && self::term( $en, $taxonomy, 'en' ) && (int) pll_get_term( $en, 'vi' ) === $id ? $en : 0;
    }

    private static function fingerprint( \WP_Term $term ): string {
        $meta = array();
        foreach ( RankMath::KEYS as $key ) {
            $meta[$key] = get_term_meta( $term->term_id, $key, true );
        }
        return hash( 'sha256', serialize( array( $term->name, $term->description, $term->slug, $term->parent, $meta, pll_get_term_translations( $term->term_id ) ) ) );
    }

    /** Never adopt an orphan by guessing. These are suggestions only. */
    public static function candidates( \WP_Term $source ): array {
        $terms = get_terms( array( 'taxonomy' => $source->taxonomy, 'lang' => 'en', 'hide_empty' => false,
            'slug' => array_unique( array( $source->slug, $source->slug . '-en', sanitize_title( $source->name . '-en' ) ) ) ) );
        return array_values( array_filter( is_array( $terms ) ? $terms : array(), static fn( $t ) =>
            pll_get_term_language( $t->term_id, 'slug' ) === 'en' && ! pll_get_term( $t->term_id, 'vi' ) ) );
    }

    private static function valid_target( \WP_Term $source, int $target ): bool {
        $linked = self::linked( $source->term_id, $source->taxonomy );
        if ( $linked ) { return $target === $linked; }
        if ( ! $target ) { return ! self::candidates( $source ); }
        return self::term( $target, $source->taxonomy, 'en' ) && ! pll_get_term( $target, 'vi' );
    }

    public static function enqueue( int $id, string $taxonomy, int $user, int $target = 0, bool $fresh = false, bool $direct = false ): array {
        global $wpdb;
        if ( ! self::ready() || ! self::allowed( $taxonomy, $user ) || ! ( $source = self::term( $id, $taxonomy, 'vi' ) ) ) {
            return array( 'id' => 0, 'code' => 'forbidden_or_not_ready' );
        }
        $target = $target ?: self::linked( $id, $taxonomy );
        if ( ! self::valid_target( $source, $target ) ) { return array( 'id' => 0, 'code' => 'choose_existing_en' ); }
        if ( $target && '' === trim( $source->description ) && '' !== trim( self::term( $target, $taxonomy, 'en' )->description ) ) {
            return array( 'id' => 0, 'code' => 'empty_vi_description_check_language' );
        }
        // Parent must be ready first; never flatten a hierarchical category.
        if ( $source->parent && ! self::linked( (int) $source->parent, $taxonomy ) ) {
            return array( 'id' => 0, 'code' => 'translate_parent_first' );
        }
        $table = Schema::term_jobs_table();
        $existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE active_source=%d", $id ) );
        if ( $existing ) { return array( 'id' => 0, 'code' => 'already_queued' ); }
        if ( ! $direct && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status='pending'" ) >= Queue::max_waiting() ) {
            return array( 'id' => 0, 'code' => 'queue_full' );
        }
        $ok = $wpdb->insert( $table, array(
            'source_id' => $id, 'active_source' => $id, 'target_id' => $target, 'requester' => $user, 'taxonomy' => $taxonomy,
            'status' => 'pending', 'source_hash' => self::fingerprint( $source ),
            'target_hash' => $target ? self::fingerprint( self::term( $target, $taxonomy, 'en' ) ) : '',
            'provider_fingerprint' => FakeProvider::enabled() ? FakeProvider::JOB_FINGERPRINT : Credentials::job_fingerprint(),
            'fresh' => (int) $fresh, 'details' => '{}', 'updated_at' => Jobs::now(),
        ) );
        if ( ! $ok ) { return array( 'id' => 0, 'code' => 'enqueue_failed' ); }
        $job_id = (int) $wpdb->insert_id;
        if ( $direct ) {
            self::run( $job_id );
            $state = $wpdb->get_row( $wpdb->prepare( "SELECT status,code FROM {$table} WHERE id=%d", $job_id ), ARRAY_A );
            return array( 'id' => $job_id, 'code' => $state['code'] ?: $state['status'] );
        } else {
            self::$kick = true;
        }
        return array( 'id' => $job_id, 'code' => 'queued' );
    }

    public static function enqueue_dependency( int $id, string $taxonomy, int $user ): void {
        global $wpdb;
        if ( ! self::ready() ) { return; }
        $table = Schema::term_jobs_table();
        if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE source_id=%d LIMIT 1", $id ) ) ) {
            self::enqueue( $id, $taxonomy, $user );
        }
    }

    public static function resume(): void {
        self::$kick = true;
    }

    public static function kick(): void {
        if ( ! self::$kick || Queue::paused() ) { return; }
        self::$kick = false;
        if ( ! wp_next_scheduled( self::HOOK ) ) { wp_schedule_single_event( time(), self::HOOK ); }
        if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) { spawn_cron(); }
    }

    public static function run( int $direct_id = 0 ): void {
        global $wpdb;
        if ( ! self::ready() || ( ! $direct_id && Queue::paused() ) ) { return; }
        $table = Schema::term_jobs_table();
        $lock = 'trans_terms_' . md5( DB_NAME . ':' . $wpdb->prefix );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
            if ( $direct_id ) {
                $wpdb->update( $table, array( 'status' => 'failed', 'active_source' => null, 'code' => 'worker_busy', 'updated_at' => Jobs::now() ), array( 'id' => $direct_id, 'status' => 'pending' ) );
            }
            return;
        }
        $previous = get_current_user_id();
        try {
            $job = $wpdb->get_row( $direct_id ? $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d AND status='pending'", $direct_id ) :
                "SELECT * FROM {$table} WHERE status IN ('pending','running','mapping') ORDER BY id LIMIT 1", ARRAY_A );
            if ( ! $job ) { return; }
            $job_id = (int) $job['id'];
            $claimed = $wpdb->update( $table, array( 'status' => 'mapping' === $job['status'] ? 'mapping' : 'running', 'updated_at' => Jobs::now() ), array( 'id' => $job_id, 'status' => $job['status'] ) );
            if ( false === $claimed || ( 'pending' === $job['status'] && 1 !== $claimed ) ) { return; }
            wp_set_current_user( (int) $job['requester'] );
            try {
                if ( 'mapping' === $job['status'] ) {
                    $diagnostics = json_decode( $job['details'], true ) ?: array();
                    $result = self::map_posts( $job, (int) $job['target_id'], (int) $job['map_cursor'] );
                    $result = array_replace( $diagnostics['result'] ?? array(), $result );
                } else {
                    [ $result, $diagnostics ] = JobLog::capture( static fn() => self::process( $job, $lock ) );
                }
            } catch ( \Throwable $e ) {
                $result = array( 'code' => 'exception' );
                $diagnostics = array( 'exception' => get_class( $e ), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
            }
            if ( ! self::owns( $lock ) ) { return; }
            $ok = 'ok' === $result['code'];
            $key = Credentials::key();
            $diagnostics = map_deep( $diagnostics, static function ( $value ) use ( $key ) {
                if ( ! is_string( $value ) ) { return $value; }
                if ( '' !== $key ) { $value = str_replace( $key, '[redacted]', $value ); }
                return wp_html_excerpt( preg_replace( '~Bearer\s+\S+|https?://\S+|sk-[\w-]+~i', '[redacted]', $value ) ?? '', 500, '…' );
            } );
            $wpdb->update( $table, array(
                'status' => $ok ? ( ! empty( $result['more'] ) ? 'mapping' : 'completed' ) : 'failed',
                'active_source' => $ok && ! empty( $result['more'] ) ? (int) $job['source_id'] : null,
                'map_cursor' => (int) ( $result['cursor'] ?? 0 ),
                'target_id' => (int) ( $result['target_id'] ?? $job['target_id'] ), 'code' => $result['code'],
                'details' => wp_json_encode( array_replace( $diagnostics, array( 'result' => $result ) ) ), 'updated_at' => Jobs::now(),
            ), array( 'id' => $job_id ) );
        } finally {
            wp_set_current_user( $previous );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            if ( $wpdb->get_var( "SELECT id FROM {$table} WHERE status IN ('pending','running','mapping') LIMIT 1" ) && ! wp_next_scheduled( self::HOOK ) && ! Queue::paused() ) {
                wp_schedule_single_event( time() + 1, self::HOOK );
            }
        }
    }

    private static function owns( string $lock ): bool {
        global $wpdb;
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', $lock ) );
    }

    private static function state( array $job ): ?\WP_Term {
        $id = (int) $job['source_id']; $target = (int) $job['target_id']; $tax = $job['taxonomy'];
        $source = self::term( $id, $tax, 'vi' );
        if ( ! $source || ! self::allowed( $tax, (int) $job['requester'] ) || ! self::valid_target( $source, $target )
            || ! hash_equals( $job['source_hash'], self::fingerprint( $source ) ) ) { return null; }
        if ( $target && ! hash_equals( $job['target_hash'], self::fingerprint( self::term( $target, $tax, 'en' ) ) ) ) { return null; }
        return $source;
    }

    private static function process( array $job, string $lock ): array {
        global $wpdb;
        if ( ! ( $source = self::state( $job ) ) ) { return array( 'code' => 'source_or_target_changed' ); }
        $mode = FakeProvider::JOB_FINGERPRINT === $job['provider_fingerprint'] ? Translator::MODE_FAKE : Translator::MODE_LIVE;
        if ( Translator::MODE_FAKE === $mode ? ! FakeProvider::enabled() :
            ( ! hash_equals( $job['provider_fingerprint'], Credentials::job_fingerprint() ) || Credentials::sending_block() ) ) {
            return array( 'code' => 'provider_not_ready_or_changed' );
        }
        $parent = $source->parent ? self::linked( (int) $source->parent, $source->taxonomy ) : 0;
        if ( $source->parent && ! $parent ) { return array( 'code' => 'translate_parent_first' ); }
        $media = ImageAlt::collect_media_segments( new \WP_Post( (object) array( 'ID' => 0, 'post_content' => $source->description ) ) );
        $translated = Translator::translate_fields( array( 'title' => $source->name, 'excerpt' => '', 'content' => $source->description ),
            $media, $mode, (bool) $job['fresh'] );
        $usage = array_intersect_key( $translated, array_flip( array( 'segments', 'cache_hits', 'http_requests', 'prompt_tokens', 'completion_tokens' ) ) );
        if ( ! $translated['ok'] ) { return array( 'code' => $translated['code'], 'usage' => $usage ); }
        $seo = RankMath::translate_for_post( $source->term_id, true, (bool) $job['fresh'], $mode );
        if ( ! $seo['ok'] ) { return array( 'code' => $seo['code'], 'phase' => 'rank_math', 'usage' => $usage ); }
        // Drop cached term/meta state before conflict detection after network requests.
        clean_term_cache( array_filter( array( $source->term_id, (int) $job['target_id'] ) ), $source->taxonomy );
        foreach ( array_filter( array( $source->term_id, (int) $job['target_id'] ) ) as $id ) { wp_cache_delete( $id, 'term_meta' ); }
        if ( ! self::owns( $lock ) || ! self::state( $job ) || ( $source->parent && self::linked( (int) $source->parent, $source->taxonomy ) !== $parent ) ) { return array( 'code' => 'source_or_target_changed' ); }
        $name = trim( wp_strip_all_tags( $translated['title'] ) );
        if ( '' === $name ) { return array( 'code' => 'empty_name' ); }
        $target = (int) $job['target_id'];
        $content = LinkContent::scan( $translated['content'], array( EnNav::class, 'resolve_url' ), true )['content'];
        $args = array( 'name' => wp_slash( $name ), 'description' => wp_slash( $content ), 'parent' => $parent );
        // Existing URLs remain stable; new terms get a translated slug.
        if ( ! $target ) {
            $slug = sanitize_title( $name );
            if ( '' === $slug ) { $slug = $source->slug . '-en'; }
            $collision = get_terms( array( 'taxonomy' => $source->taxonomy, 'slug' => $slug, 'lang' => '', 'hide_empty' => false, 'number' => 1 ) );
            if ( is_array( $collision ) && $collision ) { $slug .= '-en'; }
            $args['slug'] = $slug;
        }
        // Core term description KSES may strip attributes; require unfiltered capability for rich HTML.
        if ( ! current_user_can( 'unfiltered_html' ) && wp_kses_data( $content ) !== $content ) { return array( 'code' => 'rich_html_permission_required' ); }
        $kses = has_filter( 'pre_term_description', 'wp_filter_kses' );
        if ( current_user_can( 'unfiltered_html' ) && false !== $kses ) { remove_filter( 'pre_term_description', 'wp_filter_kses', $kses ); }
        $created = 0;
        $remember = static function ( int $id, int $tt, string $taxonomy ) use ( &$created, $source ): void {
            if ( $taxonomy === $source->taxonomy ) { $created = $id; }
        };
        add_action( 'created_term', $remember, 10, 3 );
        try {
            $write = $target ? wp_update_term( $target, $source->taxonomy, $args ) : wp_insert_term( wp_slash( $name ), $source->taxonomy, $args );
        } finally {
            remove_action( 'created_term', $remember, 10 );
            if ( current_user_can( 'unfiltered_html' ) && false !== $kses ) { add_filter( 'pre_term_description', 'wp_filter_kses', $kses ); }
        }
        if ( is_wp_error( $write ) ) { return array( 'code' => sanitize_key( $write->get_error_code() ) ); }
        if ( ! $target && (int) $write['term_id'] !== $created ) { return array( 'code' => 'term_exists' ); }
        $target = (int) $write['term_id'];
        $saved_term = get_term( $target, $source->taxonomy, OBJECT, 'raw' );
        if ( ! $saved_term instanceof \WP_Term || $saved_term->description !== $content ) {
            return array( 'code' => 'description_changed_on_save', 'target_id' => $target );
        }
        pll_set_term_language( $target, 'en' );
        $map = pll_get_term_translations( $source->term_id );
        $map['vi'] = $source->term_id; $map['en'] = $target;
        pll_save_term_translations( $map );
        if ( self::linked( $source->term_id, $source->taxonomy ) !== $target ) {
            return array( 'code' => 'link_failed', 'target_id' => $target );
        }
        update_term_meta( $target, ImageAlt::META, $translated['attachment_alts'] );
        foreach ( $seo['values'] as $key => $value ) { update_term_meta( $target, $key, wp_slash( $value ) ); }
        update_term_meta( $target, '_trans_term_source_hash', self::fingerprint( get_term( $source->term_id, $source->taxonomy ) ) );
        LinkSync::request_auto_scan();
        // Persist the validated target before mapping. Large archives are processed in bounded pages.
        $saved = $wpdb->update( Schema::term_jobs_table(), array(
            'target_id' => $target, 'status' => 'mapping', 'map_cursor' => 0, 'updated_at' => Jobs::now(),
        ), array( 'id' => (int) $job['id'] ) );
        if ( false === $saved ) { return array( 'code' => 'mapping_state_write_failed', 'target_id' => $target ); }
        return array( 'usage' => $usage ) + self::map_posts( $job, $target, 0 );
    }

    private static function map_posts( array $job, int $target, int $cursor ): array {
        global $wpdb;
        $source = self::term( (int) $job['source_id'], $job['taxonomy'], 'vi' );
        if ( ! $source || ! self::allowed( $job['taxonomy'], (int) $job['requester'] ) || self::linked( $source->term_id, $source->taxonomy ) !== $target ) {
            return array( 'code' => 'mapping_changed', 'target_id' => $target, 'more' => false );
        }
        $objects = $wpdb->get_col( $wpdb->prepare(
            "SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id=%d AND object_id>%d ORDER BY object_id LIMIT 101",
            $source->term_taxonomy_id, $cursor
        ) );
        if ( $wpdb->last_error ) { return array( 'code' => 'mapping_query_failed', 'target_id' => $target, 'more' => false ); }
        $old = json_decode( $job['details'], true )['result'] ?? array();
        $mapped = (int) ( $old['mapped_posts'] ?? 0 ); $skipped = (int) ( $old['mapping_errors'] ?? 0 );
        foreach ( array_slice( $objects, 0, 100 ) as $post_id ) {
            $cursor = (int) $post_id;
            $en = (int) pll_get_post( $cursor, 'en' );
            if ( $en && $en !== $cursor && current_user_can( 'edit_post', $en ) ) {
                $assigned = wp_set_object_terms( $en, array( $target ), $source->taxonomy, true );
                is_wp_error( $assigned ) ? ++$skipped : ++$mapped;
            }
        }
        return array( 'code' => 'ok', 'target_id' => $target, 'mapped_posts' => $mapped, 'mapping_errors' => $skipped, 'cursor' => $cursor, 'more' => count( $objects ) > 100 );
    }

    /** Bounded maintenance of taxonomy descriptions, independent of AI and translation pause. */
    public static function sync_links(): void {
        global $wpdb;
        if ( ! self::ready() || ! LinkSync::automatic() ) { return; }
        $lock = 'trans_term_links_' . md5( DB_NAME . ':' . $wpdb->prefix );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) { return; }
        try {
        $cursor = (int) get_option( 'trans_term_link_cursor', 0 );
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('category','post_tag','block_category','block_categories') AND term_id>%d ORDER BY term_id LIMIT 30", $cursor ) );
        foreach ( $ids as $id ) {
            $term = get_term( (int) $id );
            if ( ! $term instanceof \WP_Term || pll_get_term_language( (int) $id, 'slug' ) !== 'en' || ! pll_get_term( (int) $id, 'vi' ) || '' === $term->description ) { continue; }
            $result = LinkContent::scan( $term->description, array( EnNav::class, 'resolve_url' ), true );
            if ( $result['content'] === $term->description ) { continue; }
            // Compare-and-swap only description, preserve IDs, metadata, relationships and editor changes.
            $changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->term_taxonomy} SET description=%s WHERE term_taxonomy_id=%d AND BINARY description=%s", $result['content'], $term->term_taxonomy_id, $term->description ) );
            if ( 1 === $changed ) {
                clean_term_cache( (int) $id, $term->taxonomy );
                update_term_meta( (int) $id, '_trans_term_link_sync', array( 'at' => Jobs::now(), 'changed' => count( $result['changes'] ) ) );
                do_action( 'litespeed_purge_term', (int) $id );
            }
        }
        update_option( 'trans_term_link_cursor', count( $ids ) === 30 ? (int) end( $ids ) : 0, false );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }
}
