<?php
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Local, bounded link maintenance. Independent of the translation queue and provider. */
final class LinkSync {
	public const HOOK = 'trans_process_links';
	public const WATCHDOG = 'trans_links_watchdog';
	public const OPTION_AUTO = 'trans_links_auto';
	public const OPTION_REQUEST = 'trans_links_scan_request';
	public const OPTION_PROGRESS = 'trans_links_scan_progress';
	public const OPTION_LAST_RUN = 'trans_links_last_run';
	public const OPTION_ERROR = 'trans_links_runner_error';
	public const SCAN = 0;
	public const AUTO = 1;
	public const MANUAL = 2;
	private static bool $kick = false;
	private static bool $running = false;
	private static bool $purge_blocks = false;

	public static function register(): void {
		add_filter( 'cron_schedules', static function ( array $schedules ): array {
			$schedules['trans_links_5min'] = array( 'interval' => 300, 'display' => 'Trans link maintenance (5 minutes)' );
			return $schedules;
		} );
		add_action( 'init', array( self::class, 'ensure_watchdog' ), 30 );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( self::WATCHDOG, array( self::class, 'run' ) );
		add_action( 'wp_after_insert_post', array( self::class, 'post_saved' ), 30, 4 );
		add_action( 'deleted_post', array( self::class, 'post_deleted' ), 30, 2 );
		add_action( 'set_object_terms', array( self::class, 'terms_assigned' ), 30, 4 );
		add_action( 'deleted_term_relationships', static function ( int $id, array $tt_ids, string $taxonomy ): void {
			self::terms_assigned( $id, array(), $tt_ids, $taxonomy );
		}, 30, 3 );
		add_action( 'created_term', array( self::class, 'term_changed' ), 30, 3 );
		add_action( 'edited_term', array( self::class, 'term_changed' ), 30, 3 );
		add_action( 'delete_term', array( self::class, 'term_changed' ), 30, 3 );
		add_action( 'update_option_permalink_structure', array( self::class, 'request_auto_scan' ) );
		add_action( 'update_option_category_base', array( self::class, 'request_auto_scan' ) );
		add_action( 'update_option_tag_base', array( self::class, 'request_auto_scan' ) );
		add_action( 'update_option_page_on_front', array( self::class, 'request_auto_scan' ) );
		add_action( 'update_option_show_on_front', array( self::class, 'request_auto_scan' ) );
		add_action( 'shutdown', array( self::class, 'kick_after_request' ), 20 );
		add_action( 'wp_scheduled_delete', array( self::class, 'prune' ) );
		register_deactivation_hook( TRANS_FILE, array( self::class, 'deactivate' ) );
	}

	public static function ready(): bool {
		return (int) get_option( 'trans_schema_verified' ) >= 12;
	}

	public static function automatic(): bool {
		return (bool) get_option( self::OPTION_AUTO, true );
	}

	public static function ensure_watchdog(): void {
		if ( self::ready() && ! wp_next_scheduled( self::WATCHDOG ) ) {
			wp_schedule_event( time(), 'trans_links_5min', self::WATCHDOG );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::WATCHDOG );
	}

	public static function kick_after_request(): void {
		if ( ! self::$kick || ! self::ready() ) {
			return;
		}
		self::$kick = false;
		self::schedule( time() );
		if ( ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}
	}

	private static function schedule( int $when ): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( false !== $next && $next <= $when ) {
			return;
		}
		if ( false !== $next ) {
			wp_unschedule_event( $next, self::HOOK );
		}
		wp_schedule_single_event( $when, self::HOOK );
	}

	public static function request_auto_scan(): void {
		$request = get_option( self::OPTION_REQUEST, array() );
		$progress = get_option( self::OPTION_PROGRESS, array() );
		if ( ! empty( $request['token'] ) && in_array( (int) ( $request['mode'] ?? self::AUTO ), array( self::SCAN, self::MANUAL ), true )
			&& ( ( $progress['token'] ?? '' ) !== $request['token'] || empty( $progress['finished'] ) || TermJobs::links_pending() ) ) {
			self::$kick = true;
			return;
		}
		self::request_scan( self::AUTO );
	}

	public static function request_scan( int $mode ): void {
		$request = get_option( self::OPTION_REQUEST, array() );
		$progress = get_option( self::OPTION_PROGRESS, array() );
		// A scan must not cancel a manual sync that has not been fully seeded.
		if ( self::SCAN === $mode && self::MANUAL === (int) ( $request['mode'] ?? self::SCAN )
			&& ( ( $progress['token'] ?? '' ) !== ( $request['token'] ?? '' ) || empty( $progress['finished'] ) || TermJobs::links_pending() ) ) {
			self::$kick = true;
			return;
		}
		update_option( self::OPTION_REQUEST, array( 'token' => wp_generate_uuid4(), 'mode' => $mode ), false );
		self::$kick = true;
	}

	public static function enqueue( int $post_id, int $mode = self::AUTO ): bool {
		if ( $post_id <= 0 || ! self::ready() ) {
			return false;
		}
		global $wpdb;
		$table = Schema::link_work_table();
		$ok = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table} (post_id,due_at,generation,mode) VALUES (%d,%s,1,%d)
			ON DUPLICATE KEY UPDATE due_at=LEAST(due_at,VALUES(due_at)), generation=generation+1, mode=GREATEST(mode,VALUES(mode))",
			$post_id, Jobs::now(), $mode
		) );
		if ( false !== $ok ) {
			self::$kick = true;
		} else {
			self::runner_error( 'enqueue_failed' );
		}
		return false !== $ok;
	}

	/** Signal dependents by stable object identity, without walking post bodies in save requests. */
	private static function dependents( string $type, int $id, bool $include_unknown = false ): void {
		if ( $id <= 0 || ! self::ready() ) {
			return;
		}
		global $wpdb;
		$work = Schema::link_work_table();
		$index = Schema::link_index_table();
		$sql = "INSERT INTO {$work} (post_id,due_at,generation,mode)
			SELECT DISTINCT post_id,%s,1,1 FROM {$index} WHERE (object_type=%s AND (source_id=%d OR target_id=%d))"
			. ( $include_unknown ? " OR status='unknown'" : '' ) . "
			ON DUPLICATE KEY UPDATE due_at=LEAST(due_at,VALUES(due_at)), generation=generation+1, mode=GREATEST(mode,VALUES(mode))";
		if ( $wpdb->query( $wpdb->prepare( $sql, Jobs::now(), $type, $id, $id ) ) > 0 ) {
			self::$kick = true;
		}
	}

	public static function post_saved( int $id, \WP_Post $post, bool $update, ?\WP_Post $before ): void {
		if ( ! in_array( $post->post_type, Capabilities::engine_post_types(), true ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( ! $before || $before->post_content !== $post->post_content || $before->post_status !== $post->post_status ) {
			self::enqueue( $id );
		}
		foreach ( array( 'post_name', 'post_status', 'post_parent', 'post_date', 'post_password', 'post_type' ) as $field ) {
			if ( ! $before || $before->$field !== $post->$field ) {
				self::dependents( $post->post_type, $id, 'publish' === $post->post_status && ( ! $before || 'publish' !== $before->post_status ) );
				// Pages may have child permalinks; the daily pass also covers children.
				break;
			}
		}
	}

	public static function post_deleted( int $id, \WP_Post $post ): void {
		if ( ! in_array( $post->post_type, Capabilities::engine_post_types(), true ) ) {
			return;
		}
		self::dependents( $post->post_type, $id );
		self::enqueue( $id );
	}

	public static function terms_assigned( int $id, $terms, array $tt_ids, string $taxonomy ): void {
		if ( in_array( $taxonomy, array( 'language', 'post_translations' ), true ) ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && in_array( $post->post_type, Capabilities::engine_post_types(), true ) ) {
				self::enqueue( $id );
				self::dependents( $post->post_type, $id );
			}
		} elseif ( in_array( $taxonomy, array( 'term_language', 'term_translations' ), true ) ) {
			$term = get_term( $id );
			if ( $term instanceof \WP_Term ) {
				self::dependents( $term->taxonomy, $id );
			}
		} elseif ( 'category' === $taxonomy ) {
			// %category% permalink may change even when the post slug does not.
			self::dependents( 'post', $id );
		}
	}

	public static function term_changed( int $id, int $tt_id, string $taxonomy ): void {
		$tax = get_taxonomy( $taxonomy );
		if ( $tax && $tax->public ) {
			self::dependents( $taxonomy, $id, true );
		}
	}

	/** Seed older content incrementally. A newer manual request cannot be lost by a running scan. */
	private static function seed(): bool {
		global $wpdb;
		$request = get_option( self::OPTION_REQUEST, array() );
		$progress = get_option( self::OPTION_PROGRESS, array() );
		if ( empty( $request['token'] ) || ( ! empty( $progress['finished'] ) && $progress['token'] === $request['token'] && time() - (int) $progress['finished'] >= DAY_IN_SECONDS && ! TermJobs::links_pending() ) ) {
			$request = array( 'token' => wp_generate_uuid4(), 'mode' => self::AUTO );
			update_option( self::OPTION_REQUEST, $request, false );
		}
		if ( ( $progress['token'] ?? '' ) !== $request['token'] ) {
			$progress = array( 'token' => $request['token'], 'cursor' => 0, 'finished' => 0, 'started' => time() );
		}
		if ( ! empty( $progress['finished'] ) ) {
			return false;
		}
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE ID>%d AND post_type IN ('post','page','blocks') AND post_status NOT IN ('auto-draft','inherit','trash') ORDER BY ID LIMIT 50",
			(int) $progress['cursor']
		) );
		if ( $wpdb->last_error ) {
			self::runner_error( 'seed_query_failed' );
			return true;
		}
		$map = Languages::resolve();
		foreach ( $ids as $id ) {
			if ( SiteStatus::TARGET_SLUG === $map->language( (int) $id ) && ! self::enqueue( (int) $id, (int) $request['mode'] ) ) {
				update_option( self::OPTION_PROGRESS, $progress, false );
				return true;
			}
			$progress['cursor'] = (int) $id;
		}
		delete_option( self::OPTION_ERROR );
		if ( count( $ids ) < 50 ) {
			$progress['finished'] = time();
		}
		update_option( self::OPTION_PROGRESS, $progress, false );
		return empty( $progress['finished'] );
	}

	private static function runner_error( string $code ): void {
		global $wpdb;
		// Do not persist SQL or values; keep recognizable schema/lock failure types.
		$raw = (string) $wpdb->last_error;
		$kind = match ( true ) {
			str_contains( strtolower( $raw ), 'unknown column' ) => 'unknown_column',
			str_contains( strtolower( $raw ), "doesn't exist" ) => 'missing_table',
			str_contains( strtolower( $raw ), 'deadlock' ) => 'deadlock',
			str_contains( strtolower( $raw ), 'lock wait timeout' ) => 'lock_timeout',
			default => 'database_error',
		};
		update_option( self::OPTION_ERROR, $code . ' / ' . $kind, false );
	}


	/** Cheap check for CLI and the separate authenticated admin request. */
	public static function due(): bool {
		if ( ! self::ready() ) {
			return false;
		}
		$request = get_option( self::OPTION_REQUEST, array() );
		$progress = get_option( self::OPTION_PROGRESS, array() );
		if ( empty( $progress['finished'] ) || ( $request['token'] ?? '' ) !== ( $progress['token'] ?? '' )
			|| time() - (int) $progress['finished'] >= DAY_IN_SECONDS || TermJobs::links_due() ) {
			return true;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare(
			'SELECT post_id FROM ' . Schema::link_work_table() . ' WHERE due_at<=%s LIMIT 1', Jobs::now()
		) );
	}


	/** A single MySQL advisory lock serializes link workers (cron and CLI). */
	public static function run( int $limit = 10 ): int {
		if ( self::$running || ! self::ready() || ! Languages::resolve()->readiness()['ok'] ) {
			return 0;
		}
		global $wpdb;
		$lock = 'trans_links_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 40 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			return 0;
		}
		self::$running = true;
		$count = 0;
		try {
			$more = self::seed();
			try {
				$term_more = TermJobs::sync_links();
				$more = $more || $term_more;
			} catch ( \Throwable $e ) {
				// Watchdog retries without preventing queued posts from progressing.
				TermJobs::link_scan_failed( 'term_link_scan_failed' );
			}
			$deadline = microtime( true ) + 5;
			$table = Schema::link_work_table();
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$table} WHERE due_at<=%s ORDER BY due_at,post_id LIMIT %d",
				Jobs::now(), max( 1, min( 50, $limit ) )
			), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				try {
					$delay = self::process( (int) $row['post_id'], (int) $row['mode'] );
				} catch ( \Throwable $e ) {
					self::log( (int) $row['post_id'], 'process_error', array( 'exception' => get_class( $e ), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() ) );
					$delay = 300;
				}
				// A save or new trigger during the scan increments generation. Never acknowledge newer work.
				$where = array( 'post_id' => (int) $row['post_id'], 'generation' => (int) $row['generation'] );
				if ( $delay > 0 ) {
					$wpdb->update( $table, array( 'due_at' => gmdate( 'Y-m-d H:i:s', time() + $delay ) ), $where );
				} else {
					$wpdb->delete( $table, $where );
				}
				++$count;
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			update_option( self::OPTION_LAST_RUN, Jobs::now(), false );
			$next = $wpdb->get_var( "SELECT MIN(due_at) FROM {$table}" );
			if ( $more || $next ) {
				$when = $more ? time() + 2 : max( time() + 2, (int) strtotime( $next . ' UTC' ) );
				self::schedule( $when );
			}
		} finally {
			self::$running = false;
			self::$kick = false; // next chunk is already scheduled; watchdog covers failures.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			if ( self::$purge_blocks ) {
				self::$purge_blocks = false;
				do_action( 'litespeed_purge_all' );
			}
		}
		return $count;
	}

	private static function eligible( \WP_Post $post ): bool {
		return in_array( $post->post_status, array( 'publish', 'draft', 'pending', 'future', 'private' ), true )
			&& EnLinkScan::is_en_target( $post );
	}

	private static function busy( int $id ): bool {
		global $wpdb;
		$edit_lock = explode( ':', (string) get_post_meta( $id, '_edit_lock', true ) );
		if ( (int) $edit_lock[0] > time() - (int) apply_filters( 'wp_check_post_lock_window', 150 ) ) {
			return true;
		}
		$proposals = Schema::proposals_table();
		$jobs = Schema::jobs_table();
		$targets = Schema::targets_table();
		$proposal = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$proposals} WHERE target_post_id=%d AND status IN ('pending','applying') LIMIT 1", $id ) );
		if ( $proposal || $wpdb->last_error ) {
			return true;
		}
		$job = $wpdb->get_var( $wpdb->prepare( "SELECT j.id FROM {$jobs} j JOIN {$targets} t ON t.id=j.target_row_id WHERE t.target_id=%d AND j.status IN ('pending','running','retry') LIMIT 1", $id ) );
		return (bool) $job || (bool) $wpdb->last_error;
	}

	/** Resolve only the current site's HTTP(S) URLs, excluding ambiguous WordPress routes. */
	public static function resolve( string $url, ?array $old = null ): array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return EnNav::empty_result( EnNav::STATUS_EXTERNAL );
		}
		if ( str_starts_with( $url, '#' ) || preg_match( '/^(mailto|tel):/i', $url ) ) {
			return EnNav::resolve_url( $url );
		}
		if ( ! self::local( $url ) ) {
			return EnNav::empty_result( EnNav::STATUS_EXTERNAL );
		}
		$query = (string) ( $parts['query'] ?? '' );
		parse_str( $query, $params );
		if ( array_intersect( array_keys( $params ), array( 's','cat','tag','author','post_type','name','pagename','preview','rest_route','redirect_to','feed','attachment_id' ) ) ) {
			return EnNav::empty_result();
		}
		$res = EnNav::resolve_url( $url );
		if ( $old && ! empty( $res['object_type'] ) && ( $res['source_id'] || $res['object_id'] )
			&& ( $old['source_id'] || $old['target_id'] ) ) {
			$previous = array_filter( array( (int) $old['source_id'], (int) $old['target_id'] ) );
			$current = array_filter( array( (int) $res['source_id'], (int) $res['object_id'] ) );
			if ( $old['object_type'] !== $res['object_type'] || ! array_intersect( $previous, $current )
				|| ( $old['source_id'] && $res['source_id'] && (int) $old['source_id'] !== (int) $res['source_id'] ) ) {
				return array_replace( EnNav::empty_result( 'ambiguous' ), array(
					'object_type' => $old['object_type'], 'source_id' => (int) $old['source_id'], 'object_id' => (int) $old['target_id'],
					'label_hint' => 'URL hiện dẫn tới một đối tượng khác với lần rà trước.',
				) );
			}
		}
		// A previously verified link may no longer resolve after a permalink change.
		// Never use historical IDs when the live URL identifies a different object.
		if ( $old && EnNav::STATUS_MISSING === $res['status'] && empty( $res['source_id'] ) && empty( $res['object_id'] )
			&& ! isset( $params['p'] ) && ! isset( $params['page_id'] ) && ! isset( $params['lang'] ) && '' !== (string) $old['object_type'] ) {
			$id = (int) ( $old['source_id'] ?: $old['target_id'] );
			$type = (string) $old['object_type'];
			$candidate = self::identity( $type, $id );
			if ( $candidate && ( $candidate['usable'] || $candidate['source_id'] || $candidate['object_id'] ) ) {
				$res = $candidate;
				if ( $res['usable'] ) {
					$res['url'] .= '' !== $query ? ( str_contains( $res['url'], '?' ) ? '&' : '?' ) . $query : '';
					$res['url'] .= isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
				}
			}
		}
		if ( $res['usable'] ) {
			$type = (string) $res['object_type'];
			$id = (int) $res['object_id'];
			$confirmed = 'home' === $type ? EnNav::resolve_home() : self::identity( $type, $id );
			if ( ! $confirmed || ! $confirmed['usable'] || (int) $confirmed['object_id'] !== $id || ! self::local( (string) $res['url'] ) ) {
				$res['status'] = EnNav::STATUS_WRONG_LANG;
				$res['usable'] = false;
				$res['url'] = '';
			}
		}
		return EnNav::preserve_link_transport( $res, $url );
	}

	private static function local( string $url ): bool {
		return null !== EnNav::local_url( $url, true );
	}

	private static function identity( string $type, int $id ): ?array {
		if ( $id <= 0 ) {
			return null;
		}
		if ( in_array( $type, Capabilities::engine_post_types(), true ) ) {
			$post = get_post( $id );
			$lang = Languages::resolve()->language( $id );
			if ( ! $post instanceof \WP_Post || $post->post_type !== $type || ! in_array( $lang, array( SiteStatus::SOURCE_SLUG, SiteStatus::TARGET_SLUG ), true ) ) {
				return null;
			}
			return EnNav::resolve_post( $id );
		}
		$tax = get_taxonomy( $type );
		if ( ! $tax || ! $tax->public || ! function_exists( 'pll_get_term_language' )
			|| ! in_array( pll_get_term_language( $id ), array( SiteStatus::SOURCE_SLUG, SiteStatus::TARGET_SLUG ), true ) ) {
			return null;
		}
		return EnNav::resolve_term( $id, $type );
	}

	private static function process( int $id, int $mode ): int {
		global $wpdb;
		$index = Schema::link_index_table();
		$post = get_post( $id );
		if ( ! $post instanceof \WP_Post || ! self::eligible( $post ) ) {
			return false === $wpdb->delete( $index, array( 'post_id' => $id ) ) ? 300 : 0;
		}
		$prior = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$index} WHERE post_id=%d", $id ), ARRAY_A );
		if ( $wpdb->last_error ) {
			return 300;
		}
		$old = array_column( (array) $prior, null, 'url_hash' );
		$resolver = static fn( string $url ) => self::resolve( $url, $old[ hash( 'sha256', $url ) ] ?? null );
		$apply = self::MANUAL === $mode || ( self::AUTO === $mode && self::automatic() );
		$busy = $apply && self::busy( $id );
		$scan = LinkContent::scan( (string) $post->post_content, $resolver, $apply && ! $busy );
		if ( $scan['changes'] ) {
			if ( ! self::write_content( $post, $scan['content'], $mode ) ) {
				return 180;
			}
			self::log( $id, 'updated', $scan['changes'] );
			$scan = LinkContent::scan( $scan['content'], $resolver, false );
		}
		// Replace index only after a successful fresh scan. Keep old identities if writing fails.
		$token = bin2hex( random_bytes( 16 ) );
		foreach ( $scan['links'] as $key => $link ) {
			$ok = $wpdb->replace( $index, $link + array( 'post_id' => $id, 'url_hash' => $key, 'scan_token' => $token ) );
			if ( false === $ok ) {
				return 300;
			}
		}
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$index} WHERE post_id=%d AND scan_token<>%s", $id, $token ) ) ) {
			return 300;
		}
		$pending = array_column( array_filter( $scan['links'], static fn( $row ) => 'correct' !== $row['status'] ), 'url' );
		update_post_meta( $id, EnLinkScan::META_PENDING, $pending );
		return $busy && in_array( 'ready', array_column( $scan['links'], 'status' ), true ) ? 180 : 0;
	}

	/** Compare-and-swap only post_content. WordPress's full post save can change Polylang terms. */
	private static function write_content( \WP_Post $post, string $content, int $mode ): bool {
		global $wpdb;
		$id = (int) $post->ID;
		if ( self::AUTO === $mode ) {
			$auto = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::OPTION_AUTO ) );
			if ( $wpdb->last_error || '0' === (string) $auto ) {
				return false;
			}
		}
		if ( self::busy( $id ) || ! self::eligible( $post ) ) {
			return false;
		}
		wp_save_post_revision( $id );
		$ok = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->posts} p SET p.post_content=%s WHERE p.ID=%d AND BINARY p.post_content=BINARY %s
			AND p.post_type=%s AND p.post_status=%s AND BINARY p.post_name=BINARY %s
			AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=r.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id=tt.term_id WHERE r.object_id=p.ID AND tt.taxonomy='language' AND t.slug=%s)",
			$content, $id, $post->post_content, $post->post_type, $post->post_status, $post->post_name, SiteStatus::TARGET_SLUG
		) );
		if ( 1 !== $ok ) {
			self::log( $id, false === $ok ? 'write_error' : 'content_changed', array() );
			return false;
		}
		clean_post_cache( $id );
		wp_save_post_revision( $id );
		do_action( 'litespeed_purge_post', $id );
		if ( 'blocks' === $post->post_type ) {
			self::$purge_blocks = true;
		}
		do_action( 'trans_internal_links_updated', $id );
		return true;
	}

	private static function log( int $id, string $code, array $details ): void {
		global $wpdb;
		// Keep exact path; omit query and fragment values from long-lived audit records.
		foreach ( $details as &$change ) {
			if ( is_array( $change ) && isset( $change['from'], $change['to'] ) ) {
				foreach ( array( 'from', 'to' ) as $key ) {
					$change[ $key ] = preg_replace( '/[?#].*$/', ' […]', $change[ $key ] );
				}
			}
		}
		unset( $change );
		foreach ( 'updated' === $code ? array_chunk( $details, 10 ) : array( $details ) as $chunk ) {
			if ( false === $wpdb->insert( Schema::link_logs_table(), array(
				'post_id' => $id, 'code' => $code, 'details' => wp_json_encode( $chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 'created_at' => Jobs::now(),
			) ) ) {
				error_log( 'Trans: cannot persist link maintenance log for post ' . $id );
			}
		}
	}

	public static function prune(): void {
		global $wpdb;
		if ( self::ready() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::link_logs_table() . ' WHERE created_at<%s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		}
	}
}
