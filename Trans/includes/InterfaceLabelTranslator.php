<?php
/** Fresh, role-aware UI label proposals; never read or write the article cache. */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class InterfaceLabelTranslator {
	private const STANDARD = array(
		'cta_button' => array(
			'đăng ký' => 'Sign Up', 'đăng nhập' => 'Log In', 'đăng xuất' => 'Log Out',
			'liên hệ' => 'Contact Us', 'tìm kiếm' => 'Search', 'xem thêm' => 'Read More',
			'đọc thêm' => 'Read More', 'mua ngay' => 'Buy Now', 'tải xuống' => 'Download',
			'sign up' => 'Sign Up', 'log in' => 'Log In', 'log out' => 'Log Out',
		),
		'toc_heading' => array( 'mục lục' => 'Table of Contents', 'table of contents' => 'Table of Contents' ),
	);

	/** @param array<string, array{text:string, role:string}> $fields */
	public static function suggest( array $fields ): array {
		$out = array();
		$pending = array();
		$glossary = array();
		$stats = array( 'http_requests' => 0, 'cache_hits' => 0, 'standard_hits' => 0, 'fake_hits' => 0 );
		$fake = FakeProvider::enabled();
		foreach ( $fields as $id => $field ) {
			$source = trim( $field['text'] );
			$role = $field['role'];
			$out[ $id ] = '';
			if ( '' === $source ) { continue; }
			if ( $fake ) {
				$out[ $id ] = FakeProvider::translate( $source );
				++$stats['fake_hits'];
				continue;
			}
			$context = 'website_ui:' . $role;
			$terms = Glossary::relevant( array( array( 'text' => $source, 'context' => $context ) ) );
			$masked = self::mask( $source, $terms );
			$segment = array( 'id' => $id, 'text' => $masked['text'], 'placeholders' => $masked['placeholders'], 'role' => $role, 'context' => $context );
			// Respect user glossary before any built-in convention. The deterministic
			// dictionary matches whole labels, never substitutes fragments in sentences.
			$has_translation = array_filter( $terms, static fn( array $term ): bool => empty( $term['keep'] ) );
			$standard = ! $has_translation ? self::standard( $masked['text'], $role ) : null;
			if ( null !== $standard ) {
				$restored = Segments::restore( $standard, $masked['placeholders'] );
				if ( null !== $restored ) {
					$out[ $id ] = $restored;
					++$stats['standard_hits'];
					continue;
				}
			}
			// Pure protected tokens/symbols have nothing to translate.
			if ( ! preg_match( '/\p{L}/u', self::without_tokens( $masked['text'] ) ) ) {
				$out[ $id ] = $source;
				continue;
			}
			foreach ( $terms as $term ) { $glossary[ $term['source'] ] = $term; }
			$pending[] = $segment;
		}

		if ( array() !== $pending ) {
			$block = Credentials::sending_block();
			if ( null !== $block ) { return self::result( false, $block['code'], $block['message'], array(), $stats ); }
			// At most three current UI fields; preserve their distinct IDs and roles,
			// including identical source strings across roles. No old cache lookup.
			$result = ChatClient::translate( $pending, array_values( $glossary ), array( 'kind' => 'website_ui' ), array(), true );
			$stats['http_requests'] = (int) $result['requests'];
			if ( ! $result['ok'] ) { return self::result( false, $result['code'], $result['message'], array(), $stats ); }
			foreach ( $pending as $segment ) {
				$id = $segment['id'];
				if ( ! isset( $result['segments'][ $id ] ) || ! is_string( $result['segments'][ $id ] ) ) {
					return self::result( false, 'missing_segment', __( 'API trả thiếu nhãn giao diện. Chưa tạo đề xuất.', 'trans' ), array(), $stats );
				}
				$translated = trim( $result['segments'][ $id ] );
				$quality = TranslationQuality::check_segment( $segment, $translated );
				if ( ! $quality['ok'] ) { return self::result( false, $quality['code'], $quality['message'], array(), $stats ); }
				// A model must not introduce new numeric offers or multiline text.
				if ( preg_match( '/[\r\n]/', $translated ) || preg_match( '/\p{N}/u', self::without_tokens( $translated ) ) ) {
					return self::result( false, 'label_content_changed', __( 'API đã thêm số hoặc nhiều dòng vào nhãn giao diện. Chưa tạo đề xuất.', 'trans' ), array(), $stats );
				}
				$restored = Segments::restore( $translated, $segment['placeholders'] );
				if ( null === $restored ) { return self::result( false, 'placeholder_changed', __( 'Placeholder nhãn giao diện bị đổi.', 'trans' ), array(), $stats ); }
				$out[ $id ] = $restored;
			}
		}
		return self::result( true, 'ok', '', $out, $stats );
	}

	private static function result( bool $ok, string $code, string $message, array $texts, array $stats ): array {
		return array( 'ok' => $ok, 'code' => $code, 'message' => $message, 'texts' => $texts, 'stats' => $stats );
	}

	private static function without_tokens( string $text ): string {
		return preg_replace( '/\[\[t\d+\]\]/', '', $text ) ?? $text;
	}

	private static function standard( string $text, string $role ): ?string {
		foreach ( self::STANDARD[ $role ] ?? array() as $vi => $en ) {
			// Only an exact label + optional protected suffix/punctuation, e.g. a
			// numeric amount, brand identifier, TOC placeholder or a final colon.
			if ( preg_match( '/^' . preg_quote( $vi, '/' ) . '((?:\s|\[\[t\d+\]\]|[:!?])*)$/iuD', $text, $match ) ) {
				return $en . $match[1];
			}
		}
		return null;
	}

	private static function mask( string $text, array $terms ): array {
		$keep = array();
		foreach ( $terms as $term ) {
			if ( ! empty( $term['keep'] ) && ! empty( $term['source'] ) ) { $keep[] = preg_quote( $term['source'], '~' ); }
		}
		usort( $keep, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		$base = <<<'REGEX'
https?://[^\s<>]+|[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.[\p{L}]{2,}|#[\p{L}\p{N}_]+|%[A-Z_][A-Z0-9_]*%|%(?:\d+\$)?[sdif]|\{\{[^{}]+\}\}|\{[\p{L}\p{N}_.-]+\}|\[\[[^\[\]]+\]\]|(?<![\p{L}\p{N}_])(?:[A-Z]*\p{N}+(?:[.,]\p{N}+)*[\p{L}\p{N}]*)|[\p{S}%&]
REGEX;
		$pattern = '~(?:' . ( $keep ? '(?<![\p{L}\p{N}_])(?:' . implode( '|', $keep ) . ')(?![\p{L}\p{N}_])|' : '' ) . $base . ')~iu';
		$placeholders = array();
		$masked = preg_replace_callback( $pattern, static function ( array $match ) use ( &$placeholders ): string {
			$token = '[[t' . count( $placeholders ) . ']]';
			$placeholders[] = $match[0];
			return $token;
		}, $text );
		return array( 'text' => $masked ?? $text, 'placeholders' => $placeholders );
	}
}
