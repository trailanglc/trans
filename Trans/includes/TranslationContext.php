<?php
/** Bounded, read-only source document context. No site-specific terms. */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TranslationContext {
	public static function rank_math( int $id, bool $term = false ): array {
		if ( $id <= 0 || empty( Settings::stored_values()['rank_math_context'] ) ) { return array(); }
		$get = $term ? 'get_term_meta' : 'get_post_meta';
		$seo = array();
		foreach ( array( 'rank_math_focus_keyword', 'rank_math_title', 'rank_math_description' ) as $key ) {
			$value = $get( $id, $key, true );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$seo[ $key ] = self::plain( $value, 650 );
			}
		}
		return $seo;
	}

	public static function document( array $segments, array $seo = array(), string $kind = 'content' ): array {
		$headings = array();
		$intro = array();
		$title = array();
		$excerpt = array();
		foreach ( $segments as $segment ) {
			if ( str_starts_with( $segment['id'], 'title-' ) ) {
				$title[] = self::plain( $segment['text'], 300 );
			} elseif ( str_starts_with( $segment['id'], 'excerpt-' ) ) {
				$excerpt[] = self::plain( $segment['text'], 400 );
			} elseif ( 'heading' === $segment['role'] && count( $headings ) < 12 ) {
				$headings[] = self::plain( $segment['text'], 140 );
			} elseif ( 'body' === $segment['role'] && str_starts_with( $segment['id'], 'content-' ) && count( $intro ) < 3
				&& ! in_array( $segment['context'], array( 'img_alt', 'caption_attr', 'caption_body' ), true )
				&& ! str_starts_with( $segment['context'], 'shortcode_attr:' ) ) {
				$intro[] = self::plain( $segment['text'], 220 );
			}
		}
		$keywords = array();
		foreach ( explode( ',', (string) ( $seo['rank_math_focus_keyword'] ?? '' ) ) as $keyword ) {
			$keyword = self::plain( $keyword, 150 );
			if ( '' !== $keyword && ! in_array( $keyword, $keywords, true ) && count( $keywords ) < 8 ) { $keywords[] = $keyword; }
		}
		unset( $seo['rank_math_focus_keyword'] );
		return array(
			'kind' => $kind,
			'title' => self::plain( implode( ' ', $title ), 300 ),
			'excerpt' => self::plain( implode( ' ', $excerpt ), 400 ),
			'headings' => $headings,
			'intro' => $intro,
			'seo' => $seo,
			'keywords' => $keywords,
		);
	}

	public static function plain( string $text, int $limit ): string {
		$text = preg_replace( '~<(script|style)\b[^>]*>.*?</\1\s*>~is', ' ', $text ) ?? $text;
		$text = html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/%[a-z0-9_]+%|\[\[t\d+\]\]/i', ' ', $text ) ?? $text;
		$text = preg_replace( '/\s+/u', ' ', $text ) ?? $text;
		return mb_substr( trim( $text ), 0, $limit, 'UTF-8' );
	}

	public static function keyword_segments( array $document ): array {
		$out = array();
		foreach ( $document['keywords'] ?? array() as $i => $keyword ) {
			$out[] = array( 'id' => 'keyword-' . $i, 'text' => $keyword, 'role' => 'seo_keyword', 'context' => 'document_keyword', 'placeholders' => array() );
		}
		return $out;
	}

	public static function cache_key( array $segment, array $document ): string {
		return SegmentCache::key( $segment['role'], $segment['context'], $segment['text'], $document, (string) ( $segment['paragraph_context'] ?? '' ) );
	}
}
