<?php
declare(strict_types=1);
namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Taxonomy translations have their own identity and durable history (never post IDs). */
final class TermJobs {
    public const HOOK = 'trans_process_terms';
    private static bool $kick = false;
    private static ?string $active_lock = null;
    public const LINK_PROGRESS = 'trans_term_link_progress';
    public const LINK_ERROR = 'trans_term_link_error';

    public static function register(): void {
        add_action( self::HOOK, array( self::class, 'run' ) );
        add_action( LinkSync::WATCHDOG, array( self::class, 'run' ), 20 );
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
        // Even while the background worker is paused, an abandoned direct
        // reservation that never started must not permanently block a manual retry.
        $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status='failed', active_source=NULL, code='direct_interrupted', updated_at=%s WHERE active_source=%d AND status='direct_pending' AND updated_at < %s", Jobs::now(), $id, gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
        $existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE active_source=%d", $id ) );
        if ( $existing ) { return array( 'id' => 0, 'code' => 'already_queued' ); }
        if ( ! $direct && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status='pending'" ) >= Queue::max_waiting() ) {
            return array( 'id' => 0, 'code' => 'queue_full' );
        }
        $ok = $wpdb->insert( $table, array(
            'source_id' => $id, 'active_source' => $id, 'target_id' => $target, 'requester' => $user, 'taxonomy' => $taxonomy,
            'status' => $direct ? 'direct_pending' : 'pending', 'source_hash' => self::fingerprint( $source ),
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
        self::schedule( time() );
        if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) { spawn_cron(); }
    }

    private static function schedule( int $when ): void {
        if ( Queue::paused() ) { return; }
        $cooldown = RateLimiter::cooldown_remaining();
        $when = max( $when, time() + $cooldown );
        $next = wp_next_scheduled( self::HOOK );
        if ( $cooldown > 0 && false !== $next && $next < $when ) { wp_unschedule_event( $next, self::HOOK ); $next = false; }
        if ( false !== $next && $next <= $when ) { return; }
        if ( false !== $next ) { wp_unschedule_event( $next, self::HOOK ); }
        wp_schedule_single_event( $when, self::HOOK );
    }

    public static function run( int $direct_id = 0 ): void {
        global $wpdb;
        if ( ! self::ready() || ( ! $direct_id && Queue::paused() ) ) { return; }
        if ( ! $direct_id && RateLimiter::cooldown_remaining() > 0 ) { self::schedule( time() + RateLimiter::cooldown_remaining() ); return; }
        $table = Schema::term_jobs_table();
        $lock = 'trans_terms_' . md5( DB_NAME . ':' . $wpdb->prefix );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
            if ( $direct_id ) {
                $wpdb->update( $table, array( 'status' => 'failed', 'active_source' => null, 'code' => 'worker_busy', 'updated_at' => Jobs::now() ), array( 'id' => $direct_id, 'status' => 'direct_pending' ) );
            } else {
                self::schedule( time() + 15 );
            }
            return;
        }
        $previous = get_current_user_id();
        self::$active_lock = $lock;
        try {
            // Direct reservation is never claimable by a background worker. Expired
            // reservations are released for an explicit retry, not silently translated.
            if ( ! $direct_id ) {
                $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status='failed', active_source=NULL, code='direct_interrupted', updated_at=%s WHERE status='direct_pending' AND updated_at < %s ORDER BY id LIMIT 50", Jobs::now(), gmdate( 'Y-m-d H:i:s', time() - 120 ) ) );
            }
            $job = $wpdb->get_row( $direct_id ? $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d AND status='direct_pending'", $direct_id ) :
                "SELECT * FROM {$table} WHERE status IN ('pending','running','mapping') ORDER BY id LIMIT 1", ARRAY_A );
            if ( ! $job ) { return; }
            $job_id = (int) $job['id'];
            $claimed = $wpdb->update( $table, array( 'status' => 'mapping' === $job['status'] ? 'mapping' : 'running', 'updated_at' => Jobs::now() ), array( 'id' => $job_id, 'status' => $job['status'] ) );
            if ( false === $claimed || ( in_array( $job['status'], array( 'pending', 'direct_pending' ), true ) && 1 !== $claimed ) ) { return; }
            // Arm recovery before an API call, not only after the request returns.
            if ( ! $direct_id ) { self::schedule( time() + 120 ); }
            wp_set_current_user( (int) $job['requester'] );
            try {
                if ( 'running' === $job['status'] ) {
                    // The old process lost its DB lock. There may already be a
                    // partially inserted term, so do not call AI or create another.
                    $result = array( 'code' => 'term_interrupted_review' );
                    $diagnostics = json_decode( $job['details'], true ) ?: array();
                    $diagnostics['phase'] = 'recovery';
                } elseif ( 'mapping' === $job['status'] ) {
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
            // Local pacing did not send the blocked request. A cacheable background
            // term can resume rather than fail due to other traffic on this site.
            if ( ! $direct_id && ! $job['fresh'] && 'rate_wait' === $result['code'] ) {
                $wpdb->update( $table, array( 'status' => 'pending', 'code' => 'rate_wait', 'updated_at' => Jobs::now() ), array( 'id' => $job_id, 'status' => 'running' ) );
                self::schedule( time() + max( 5, RateLimiter::wait_remaining() ) );
                return;
            }
            $ok = 'ok' === $result['code'];
            $key = Credentials::key();
            $diagnostics = map_deep( $diagnostics, static function ( $value ) use ( $key ) {
                if ( ! is_string( $value ) ) { return $value; }
                if ( '' !== $key ) { $value = str_replace( $key, '[redacted]', $value ); }
                return wp_html_excerpt( preg_replace( '~Bearer\s+\S+|https?://\S+|sk-[\w-]+~i', '[redacted]', $value ) ?? '', 500, '…' );
            } );
            $recorded_target = (int) $wpdb->get_var( $wpdb->prepare( "SELECT target_id FROM {$table} WHERE id=%d", $job_id ) );
            $wpdb->update( $table, array(
                'status' => $ok ? ( ! empty( $result['more'] ) ? 'mapping' : 'completed' ) : 'failed',
                'active_source' => $ok && ! empty( $result['more'] ) ? (int) $job['source_id'] : null,
                'map_cursor' => (int) ( $result['cursor'] ?? 0 ),
                'target_id' => (int) ( $result['target_id'] ?? ( $recorded_target ?: $job['target_id'] ) ), 'code' => $result['code'],
                'details' => wp_json_encode( array_replace( $diagnostics, array( 'result' => $result ) ) ), 'updated_at' => Jobs::now(),
            ), array( 'id' => $job_id ) );
        } finally {
            self::$active_lock = null;
            wp_set_current_user( $previous );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            if ( $wpdb->get_var( "SELECT id FROM {$table} WHERE status IN ('pending','running','mapping') LIMIT 1" ) && ! Queue::paused() ) {
                self::schedule( time() + max( 1, RateLimiter::wait_remaining() ) );
            }
        }
    }

    private static function owns( string $lock ): bool {
        global $wpdb;
        return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)=CONNECTION_ID()', $lock ) );
    }

    /** Checked before every AI request, not only before term writes. */
    public static function active_claim_valid(): bool {
        return null === self::$active_lock || self::owns( self::$active_lock );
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
            $media, $mode, (bool) $job['fresh'], TranslationContext::rank_math( (int) $source->term_id, true ), (string) $source->taxonomy );
        $usage = array_intersect_key( $translated, array_flip( array( 'segments', 'cache_hits', 'http_requests', 'prompt_tokens', 'completion_tokens' ) ) );
        if ( ! $translated['ok'] ) { return array( 'code' => $translated['code'], 'usage' => $usage ); }
        $seo = RankMath::translate_for_post( $source->term_id, true, (bool) $job['fresh'], $mode, $translated['document_context'] ?? array() );
        foreach ( array_keys( $usage ) as $metric ) { $usage[ $metric ] += (int) ( $seo[ $metric ] ?? 0 ); }
        if ( ! $seo['ok'] ) { return array( 'code' => $seo['code'], 'phase' => 'rank_math', 'usage' => $usage ); }
        // Drop cached term/meta state before conflict detection after network requests.
        clean_term_cache( array_filter( array( $source->term_id, (int) $job['target_id'] ) ), $source->taxonomy );
        foreach ( array_filter( array( $source->term_id, (int) $job['target_id'] ) ) as $id ) { wp_cache_delete( $id, 'term_meta' ); }
        if ( ! self::owns( $lock ) || ! self::state( $job ) || ( $source->parent && self::linked( (int) $source->parent, $source->taxonomy ) !== $parent ) ) { return array( 'code' => 'source_or_target_changed' ); }
        $name = trim( wp_strip_all_tags( $translated['title'] ) );
        if ( '' === $name ) { return array( 'code' => 'empty_name' ); }
        $target = (int) $job['target_id'];
        $content = LinkContent::scan( $translated['content'], array( LinkSync::class, 'resolve' ), true )['content'];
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
            $write_term = static function () use ( $target, $source, $args, $name ) {
                return $target ? wp_update_term( $target, $source->taxonomy, $args ) : wp_insert_term( wp_slash( $name ), $source->taxonomy, $args );
            };
            $previous = $target ? get_term( $target, $source->taxonomy ) : null;
            // Preserve Rank Math's real redirects if an existing category changes parent.
            $write = ! $target || ( $previous instanceof \WP_Term && (int) $previous->parent === (int) $parent )
                ? CategoryPermalinks::without_transient_redirects( $source->taxonomy, $write_term )
                : $write_term();
        } finally {
            remove_action( 'created_term', $remember, 10 );
            if ( current_user_can( 'unfiltered_html' ) && false !== $kses ) { add_filter( 'pre_term_description', 'wp_filter_kses', $kses ); }
        }
        if ( is_wp_error( $write ) ) { return array( 'code' => sanitize_key( $write->get_error_code() ) ); }
        if ( ! $target && (int) $write['term_id'] !== $created ) { return array( 'code' => 'term_exists' ); }
        $target = (int) $write['term_id'];
        if ( ! self::owns( $lock ) ) { return array( 'code' => 'lost_claim', 'target_id' => $target ); }
        // Record an inserted target promptly so review can find partial artifacts
        // even if the process dies before language linking or metadata writes.
        if ( false === $wpdb->update( Schema::term_jobs_table(), array( 'target_id' => $target, 'updated_at' => Jobs::now() ), array( 'id' => (int) $job['id'], 'status' => 'running' ) ) ) {
            return array( 'code' => 'term_checkpoint_failed', 'target_id' => $target );
        }
        $saved_term = get_term( $target, $source->taxonomy, OBJECT, 'raw' );
        if ( ! $saved_term instanceof \WP_Term || $saved_term->description !== $content ) {
            return array( 'code' => 'description_changed_on_save', 'target_id' => $target );
        }
        CategoryPermalinks::without_transient_redirects( $source->taxonomy, static function () use ( $target, $source ) {
            pll_set_term_language( $target, 'en' );
            $map = pll_get_term_translations( $source->term_id );
            $map['vi'] = $source->term_id; $map['en'] = $target;
            pll_save_term_translations( $map );
        } );
        if ( self::linked( $source->term_id, $source->taxonomy ) !== $target ) {
            return array( 'code' => 'link_failed', 'target_id' => $target );
        }
        CategoryPermalinks::request_refresh( $source->taxonomy );
        update_term_meta( $target, ImageAlt::META, $translated['attachment_alts'] );
        update_term_meta( $target, '_trans_translation_warnings', $translated['warnings'] ?? array() );
        foreach ( $seo['values'] as $key => $value ) { update_term_meta( $target, $key, wp_slash( $value ) ); }
        update_term_meta( $target, '_trans_term_source_hash', self::fingerprint( get_term( $source->term_id, $source->taxonomy ) ) );
        LinkSync::request_auto_scan();
        // Persist the validated target before mapping. Large archives are processed in bounded pages.
        $saved = $wpdb->update( Schema::term_jobs_table(), array(
            'target_id' => $target, 'status' => 'mapping', 'map_cursor' => 0, 'updated_at' => Jobs::now(),
            'details' => wp_json_encode( array( 'result' => array( 'usage' => $usage, 'target_id' => $target ) ) ),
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

    /** Taxonomy descriptions participate in the same scan generation as posts. */
    public static function links_pending(): bool {
        if ( ! self::ready() ) { return false; }
        $request = get_option( LinkSync::OPTION_REQUEST, array() );
        $progress = get_option( self::LINK_PROGRESS, array() );
        return ! empty( $request['token'] ) && ( ( $progress['token'] ?? '' ) !== $request['token'] || empty( $progress['finished'] ) );
    }

    public static function links_due(): bool {
        if ( ! self::links_pending() ) { return false; }
        $error = get_option( self::LINK_ERROR, array() );
        $request = get_option( LinkSync::OPTION_REQUEST, array() );
        return ! is_array( $error ) || ( $error['token'] ?? '' ) !== ( $request['token'] ?? '' ) || time() >= (int) ( $error['retry_at'] ?? 0 );
    }

    /** Keep failed runs visible and let the watchdog retry rather than spinning every 2 seconds. */
    public static function link_scan_failed( string $code ): void {
        $request = get_option( LinkSync::OPTION_REQUEST, array() );
        update_option( self::LINK_ERROR, array( 'code' => $code, 'token' => $request['token'] ?? '', 'retry_at' => time() + 300 ), false );
    }

    /** Bounded maintenance, with scan/manual/automatic semantics matching LinkSync. */
    public static function sync_links(): bool {
        global $wpdb;
        if ( ! self::links_due() ) { return false; }
        $lock = 'trans_term_links_' . md5( DB_NAME . ':' . $wpdb->prefix );
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) { return true; }
        try {
            $request = get_option( LinkSync::OPTION_REQUEST, array() );
            $progress = get_option( self::LINK_PROGRESS, array() );
            if ( empty( $request['token'] ) ) { return false; }
            if ( ( $progress['token'] ?? '' ) !== $request['token'] ) {
                $progress = array( 'token' => $request['token'], 'cursor' => 0, 'scanned' => 0, 'changed' => 0, 'ready' => 0, 'unresolved' => 0, 'conflicts' => 0, 'finished' => 0 );
            }
            if ( ! empty( $progress['finished'] ) ) { return false; }
            $mode = (int) ( $request['mode'] ?? LinkSync::SCAN );
            $apply = LinkSync::MANUAL === $mode || ( LinkSync::AUTO === $mode && LinkSync::automatic() );
            $ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy IN ('category','post_tag','block_category','block_categories') AND term_id>%d ORDER BY term_id LIMIT 11", (int) $progress['cursor'] ) );
            if ( $wpdb->last_error ) {
                self::link_scan_failed( 'term_query_failed' );
                return false;
            }
            $deadline = microtime( true ) + 2;
            $processed = 0;
            foreach ( array_slice( $ids, 0, 10 ) as $id ) {
                $term = get_term( (int) $id );
                if ( $term instanceof \WP_Term && 'en' === pll_get_term_language( (int) $id, 'slug' ) && pll_get_term( (int) $id, 'vi' ) && '' !== $term->description ) {
                    // Use the same identity/URL policy as posts, not a weaker taxonomy resolver.
                    $result = LinkContent::scan( $term->description, array( LinkSync::class, 'resolve' ), $apply );
                    if ( $apply && $result['content'] !== $term->description ) {
                        // A pause or newer scan should stop additional writes from this generation.
                        $latest = get_option( LinkSync::OPTION_REQUEST, array() );
                        if ( ( $latest['token'] ?? '' ) !== $request['token'] || ( LinkSync::AUTO === $mode && ! LinkSync::automatic() ) ) { return true; }
                        if ( 'en' !== pll_get_term_language( (int) $id, 'slug' ) || ! pll_get_term( (int) $id, 'vi' ) ) { return true; }
                        // CAS only description, preserve slug, metadata, relationships and editor changes.
                        $changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->term_taxonomy} SET description=%s WHERE term_taxonomy_id=%d AND BINARY description=%s", $result['content'], $term->term_taxonomy_id, $term->description ) );
                        if ( false === $changed ) {
                            self::link_scan_failed( 'term_description_write_failed' );
                            return false;
                        }
                        if ( 0 === $changed ) {
                            // Do not overwrite concurrent edits; leave it for the next pass.
                            $progress['conflicts'] = (int) ( $progress['conflicts'] ?? 0 ) + 1;
                        }
                        if ( 1 === $changed ) {
                            clean_term_cache( (int) $id, $term->taxonomy );
                            update_term_meta( (int) $id, '_trans_term_link_sync', array( 'at' => Jobs::now(), 'changed' => count( $result['changes'] ) ) );
                            do_action( 'litespeed_purge_term', (int) $id );
                            $progress['changed'] += array_sum( array_column( $result['changes'], 'count' ) );
                        }
                    }
                    ++$progress['scanned'];
                    foreach ( $result['links'] as $link ) {
                        if ( 'ready' === $link['status'] ) { $progress['ready'] += (int) $link['occurrences']; }
                        elseif ( 'correct' !== $link['status'] ) { $progress['unresolved'] += (int) $link['occurrences']; }
                    }
                }
                $progress['cursor'] = (int) $id;
                ++$processed;
                if ( microtime( true ) >= $deadline ) { break; }
            }
            if ( count( $ids ) <= 10 && $processed === count( $ids ) ) { $progress['finished'] = time(); }
            update_option( self::LINK_PROGRESS, $progress, false );
            delete_option( self::LINK_ERROR );
            return empty( $progress['finished'] );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }
}
