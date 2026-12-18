<?php
/**
 * Keep category rewrite rules current when Rank Math removes the category base
 * and Polylang supplies language-specific URLs.
 *
 * @package Trans
 */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CategoryPermalinks {
	private const MIGRATION_OPTION = 'trans_category_rewrite_version';
	private const VERSION = 1;
	private static bool $pending = false;

	public static function register(): void {
		add_filter( 'get_terms_args', array( self::class, 'rewrite_terms_all_languages' ), 100, 2 );
		add_action( 'wp_loaded', array( self::class, 'repair_existing' ), 30 );
		add_action( 'shutdown', array( self::class, 'flush_pending' ), 25 );
	}

	private static function enabled(): bool {
		return function_exists( 'pll_get_term_language' )
			&& is_callable( array( '\\RankMath\\Helper', 'get_settings' ) )
			&& (bool) \RankMath\Helper::get_settings( 'general.strip_category_base' )
			&& '' !== (string) get_option( 'permalink_structure' );
	}

	/**
	 * Rank Math enumerates categories to generate literal slug rules. Never let
	 * an Admin/worker's current Polylang language exclude the other language.
	 * Run after Polylang's own adjustments; ordinary term queries are untouched.
	 */
	public static function rewrite_terms_all_languages( array $args, array $taxonomies ): array {
		if ( doing_filter( 'category_rewrite_rules' )
			&& array( 'category' ) === array_values( $taxonomies )
			&& self::enabled() ) {
			$args['lang'] = '';
		}
		return $args;
	}

	/**
	 * Trans writes descriptions/names without intentionally changing existing URLs.
	 * Rank Math compares term_link() during intermediate Polylang writes, when
	 * the language prefix can temporarily disappear. Suppress only its automatic
	 * term-update watcher for these operations; restore even on failure.
	 *
	 * Manual redirects and normal WordPress slug/parent changes are not affected.
	 */
	public static function without_transient_redirects( string $taxonomy, callable $write ) {
		global $wp_filter;
		if ( 'category' !== $taxonomy || ! isset( $wp_filter['edited_term'] ) ) {
			return $write();
		}

		$removed = array();
		foreach ( $wp_filter['edited_term']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$callback = $entry['function'];
				if ( is_array( $callback ) && isset( $callback[0], $callback[1] )
					&& $callback[0] instanceof \RankMath\Redirections\Watcher
					&& 'handle_term_update' === $callback[1]
					&& remove_action( 'edited_term', $callback, (int) $priority ) ) {
					$removed[] = array( $callback, (int) $priority, (int) $entry['accepted_args'] );
				}
			}
		}
		try {
			return $write();
		} finally {
			foreach ( $removed as [ $callback, $priority, $accepted ] ) {
				add_action( 'edited_term', $callback, $priority, $accepted );
			}
		}
	}

	/** Once per site after upgrading Trans, on an ordinary administrator request. */
	public static function repair_existing(): void {
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( (int) get_option( self::MIGRATION_OPTION, 0 ) >= self::VERSION || ! self::enabled() ) {
			return;
		}
		self::request_refresh( 'category' );
		self::flush_pending();
	}

	/** Call after successfully assigning the term language and translation pair. */
	public static function request_refresh( string $taxonomy ): void {
		if ( 'category' !== $taxonomy || ! self::enabled() ) {
			return;
		}
		self::$pending = true;
	}

	/** One soft flush per batch/request, after term and Polylang writes finish. */
	public static function flush_pending(): void {
		if ( ! self::$pending || ! did_action( 'wp_loaded' ) || ! self::enabled() ) {
			return;
		}
		self::$pending = false;
		// Only rebuild the database rewrite rules, never touch .htaccess.
		flush_rewrite_rules( false );
		update_option( self::MIGRATION_OPTION, self::VERSION, false );
	}
}
