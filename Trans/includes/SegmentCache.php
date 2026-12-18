<?php
/**
 * Bản dịch segment đã qua kiểm tra.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Khóa gồm cặp ngôn ngữ, segment, ngữ cảnh, glossary và model.
 */
final class SegmentCache {

	/** @var list<string> */
	private static array $written = array();

	public static function key( string $role, string $context, string $text, array $document = array(), string $paragraph = '' ): string {
		$settings = Settings::stored_values();
		$model = $settings['model'];
		// Tách namespace fake/live để bản dịch thật không làm hỏng test FakeProvider và ngược lại.
		$mode  = FakeProvider::enabled() ? 'fake' : 'live';

		return hash(
			'sha256',
			implode(
				"\n",
				array(
					SiteStatus::SOURCE_SLUG,
					SiteStatus::TARGET_SLUG,
					$role,
					$context,
					$text,
					Glossary::fingerprint(),
					$model,
					$mode,
					defined( 'TRANS_POLICY_VERSION' ) ? (string) TRANS_POLICY_VERSION : '',
					Glossary::PROMPT,
					TranslationPrompt::fingerprint(),
					$settings['base_url'],
					$settings['quality_mode'] ?? 'standard',
					(string) wp_json_encode( $document ),
					$paragraph,
				)
			)
		);
	}

	public static function get( string $key ): ?string {
		global $wpdb;

		$value = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT translated FROM ' . Schema::cache_table() . ' WHERE cache_key = %s',
				$key
			)
		);

		return is_string( $value ) ? $value : null;
	}

	public static function put( string $key, string $translated ): void {
		global $wpdb;

		$wpdb->replace(
			Schema::cache_table(),
			array(
				'cache_key'  => $key,
				'translated' => $translated,
				'created_at' => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s' )
		);
		self::$written[] = $key;
	}

	public static function purge_written(): void {
		global $wpdb;

		foreach ( array_unique( self::$written ) as $key ) {
			$wpdb->delete( Schema::cache_table(), array( 'cache_key' => $key ), array( '%s' ) );
		}
		self::$written = array();
	}
}
