<?php
/**
 * Glossary thuật ngữ và tên thương hiệu.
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
 * Cụm nguồn map tới bản dịch chuẩn hoặc quy tắc giữ nguyên.
 */
final class Glossary {

	public const OPTION = 'trans_glossary';

	public const PROMPT = 'glossary.1';

	/**
	 * @return list<array{source: string, target: string, keep: bool}>
	 */
	public static function entries(): array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['entries'] ) || ! is_array( $stored['entries'] ) ) {
			return array();
		}

		$list = array();
		foreach ( $stored['entries'] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['source'], $entry['target'] ) ) {
				continue;
			}
			$source = trim( (string) $entry['source'] );
			$target = trim( (string) $entry['target'] );
			if ( '' === $source || '' === $target ) {
				continue;
			}
			$list[] = array(
				'source' => $source,
				'target' => $target,
				'keep'   => ! empty( $entry['keep'] ),
			);
		}

		return $list;
	}

	public static function text(): string {
		$stored = get_option( self::OPTION, null );
		if ( is_array( $stored ) && isset( $stored['text'] ) && is_string( $stored['text'] ) ) {
			return $stored['text'];
		}

		return self::export( self::entries() );
	}

	public static function fingerprint(): string {
		return hash( 'sha256', self::PROMPT . "\n" . self::export( self::entries() ) );
	}

	/**
	 * @param list<array{source: string, target: string, keep: bool}> $entries
	 */
	public static function save_entries( array $entries ): void {
		update_option(
			self::OPTION,
			array(
				'entries' => array_values( $entries ),
				'text'    => self::export( $entries ),
			),
			false
		);
		self::disable_autoload();
	}

	/**
	 * @return array{ok: bool, entries: list<array{source: string, target: string, keep: bool}>, message: string}
	 */
	public static function parse( string $text ): array {
		$entries = array();
		$invalid = array();
		$lines   = preg_split( '/\r\n|\n|\r/', $text );
		if ( ! is_array( $lines ) ) {
			$lines = array();
		}
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			if ( 1 !== preg_match( '/^(.+?)\s*=>\s*(.+)$/u', $line, $matches ) ) {
				$invalid[] = $line;
				continue;
			}
			$source = trim( $matches[1] );
			$target = trim( $matches[2] );
			if ( strlen( $source ) < 2 || strlen( $source ) > 200 || strlen( $target ) > 200 ) {
				$invalid[] = $line;
				continue;
			}
			$keep      = '=' === $target;
			$entries[] = array(
				'source' => $source,
				'target' => $keep ? $source : $target,
				'keep'   => $keep,
			);
		}
		if ( array() !== $invalid ) {
			return array(
				'ok'      => false,
				'entries' => array(),
				'message' => __( 'Có dòng glossary không đúng dạng “cụm => bản dịch” hoặc “cụm => =”. Glossary cũ được giữ.', 'trans' ),
			);
		}

		$unique = array();
		foreach ( $entries as $entry ) {
			$unique[ $entry['source'] ] = $entry;
		}

		return array(
			'ok'      => true,
			'entries' => array_values( $unique ),
			'message' => '',
		);
	}

	/**
	 * @param list<array{text: string, context: string}> $segments
	 * @return list<array{source: string, translation: string, keep: bool}>
	 */
	public static function relevant( array $segments ): array {
		$chosen = array();
		foreach ( self::entries() as $entry ) {
			foreach ( $segments as $segment ) {
				$plain = self::visible( (string) $segment['text'] . "\n" . (string) $segment['context'] );
				if ( self::contains_source( $plain, $entry['source'] ) ) {
					$chosen[] = array(
						'source'      => $entry['source'],
						'translation' => $entry['target'],
						'keep'        => $entry['keep'],
					);
					break;
				}
			}
		}

		return $chosen;
	}

	/**
	 * @param list<array{id: string, text: string}> $segments
	 * @param array<string, string>                $translated
	 * @return list<string>
	 */
	public static function warnings( array $segments, array $translated, ?array $entries = null ): array {
		$notes = array();
		$entries = $entries ?? self::entries();
		foreach ( $segments as $segment ) {
			$source_plain = self::visible( (string) $segment['text'] );
			$output       = $translated[ $segment['id'] ] ?? null;
			if ( ! is_string( $output ) ) {
				continue;
			}
			$output_plain = self::visible( $output );
			foreach ( $entries as $entry ) {
				if ( ! self::contains_source( $source_plain, $entry['source'] ) ) {
					continue;
				}
				$ok = $entry['keep']
					? str_contains( $output_plain, $entry['source'] )
					: self::has_variant( $output_plain, $entry['target'] );
				if ( $ok ) {
					continue;
				}
				$notes[] = sprintf(
					/* translators: 1: glossary source, 2: expected translation or keep marker, 3: short source excerpt. */
					__( 'Glossary: “%1$s” chưa thấy “%2$s” trong đoạn “%3$s”.', 'trans' ),
					$entry['source'],
					$entry['keep'] ? $entry['source'] : $entry['target'],
					self::excerpt( $source_plain )
				);
			}
		}

		return array_slice( $notes, 0, 30 );
	}

	public static function visible( string $text ): string {
		$plain = preg_replace( '/\[\[t\d+\]\]/', '', $text ) ?? $text;
		$plain = preg_replace( '/\s+/u', ' ', $plain ) ?? $plain;

		return trim( $plain );
	}

	/**
	 * @param list<array{source: string, target: string, keep: bool}> $entries
	 */
	private static function export( array $entries ): string {
		$lines = array();
		foreach ( $entries as $entry ) {
			$lines[] = $entry['source'] . ' => ' . ( $entry['keep'] ? '=' : $entry['target'] );
		}

		return implode( "\n", $lines );
	}

	private static function contains_source( string $plain, string $source ): bool {
		// Vietnamese headings often differ only by case from the stored term.
		return '' !== $source && 1 === preg_match( '/' . preg_quote( $source, '/' ) . '/iu', $plain );
	}

	private static function has_variant( string $translated, string $target ): bool {
		$hay   = mb_strtolower( $translated );
		$needle = mb_strtolower( $target );
		if ( '' === $needle ) {
			return false;
		}
		if ( str_contains( $hay, $needle ) ) {
			return true;
		}
		$words = preg_split( '/\s+/u', $needle );
		if ( ! is_array( $words ) || array() === $words ) {
			return false;
		}
		$last   = (string) array_pop( $words );
		$prefix = implode( ' ', $words );
		foreach ( array( 's', 'es', 'ed', 'ing' ) as $suffix ) {
			$candidate = trim( $prefix . ' ' . $last . $suffix );
			if ( str_contains( $hay, $candidate ) ) {
				return true;
			}
		}

		return false;
	}

	private static function excerpt( string $text ): string {
		if ( mb_strlen( $text ) <= 80 ) {
			return $text;
		}

		return mb_substr( $text, 0, 77 ) . '...';
	}

	public static function disable_autoload(): void {
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array( self::OPTION => false ) );
		}
	}
}
