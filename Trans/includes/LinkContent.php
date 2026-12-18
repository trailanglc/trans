<?php
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Scan real anchors and supported Flatsome shortcode URL attributes without altering other bytes. */
final class LinkContent {
	private const SHORTCODES = array(
		'button', 'title', 'ux_image', 'ux_banner', 'ux_image_box', 'featured_box', 'ux_hotspot',
		'ux_logo', 'ux_menu_link', 'ux_lottie', 'ux_payment_icons', 'team_member', 'team_members',
		'section', 'row', 'col', 'text_box', 'page_header', 'message_box',
	);

	/**
	 * @param callable(string):array $resolve
	 * @return array{content:string,links:array,changes:array}
	 */
	public static function scan( string $content, callable $resolve, bool $apply ): array {
		$links = array();
		$changes = array();
		$visit = static function ( string $url ) use ( &$links, &$changes, $resolve, $apply ): ?string {
			if ( '' === trim( $url ) || strlen( $url ) > 2048 ) {
				return null;
			}
			$key = hash( 'sha256', $url );
			if ( ! isset( $links[ $key ] ) ) {
				$res = $resolve( $url );
				if ( in_array( $res['status'], array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ), true ) ) {
					return null;
				}
				$next = (string) $res['url'];
				$change = ! empty( $res['usable'] ) && '' !== $next && $url !== $next;
				$status = ! empty( $res['usable'] ) ? ( $change ? 'ready' : 'correct' ) : (string) $res['status'];
				if ( EnNav::STATUS_MISSING === $status && empty( $res['source_id'] ) ) {
					$status = 'unknown';
				}
				$links[ $key ] = array(
					'url' => $url, 'suggested_url' => $next, 'status' => $status, 'reason' => (string) ( $res['label_hint'] ?? '' ),
					'object_type' => (string) $res['object_type'], 'source_id' => (int) $res['source_id'],
					'target_id' => (int) $res['object_id'], 'occurrences' => 0,
				);
			}
			++$links[ $key ]['occurrences'];
			if ( $apply && 'ready' === $links[ $key ]['status'] ) {
				$changes[ $key ] = array( 'from' => $url, 'to' => $links[ $key ]['suggested_url'], 'count' => $links[ $key ]['occurrences'] );
				return $links[ $key ]['suggested_url'];
			}
			return null;
		};

		// Consume quoted attributes as a unit, and skip comments, raw-text and code regions.
		// An escaped [[shortcode]] or a shortcode inside an HTML attribute is never processed.
		$pattern = <<<'REGEX'
~<!--.*?(?:-->|$)|<(script|style|textarea|pre|code|template|xmp)\b(?:"[^"]*"|'[^']*'|[^'"<>])*?>(?:.*?</\1\s*>|.*$)|<(?:"[^"]*"|'[^']*'|[^'"<>])+> |\[\[?(?:[a-z][\w-]*)(?=\s|/|\])(?:"[^"]*"|'[^']*'|[^'"\[\]])*\]\]?~isx
REGEX;
		$result = preg_replace_callback( $pattern, static function ( array $m ) use ( $visit ): string {
			$tag = $m[0];
			if ( preg_match( '/^<a\s/i', $tag ) ) {
				$html = new \WP_HTML_Tag_Processor( $tag );
				if ( $html->next_tag( 'A' ) ) {
					if ( $html->has_class( 'trans-language-link' ) ) { return $tag; }
					$url = $html->get_attribute( 'href' );
					if ( is_string( $url ) ) {
						$next = $visit( $url );
						if ( null !== $next ) {
							$html->set_attribute( 'href', $next );
							return $html->get_updated_html();
						}
					}
				}
			} elseif ( preg_match( '/^\[([a-z][\w-]*)(?=\s|\/|\])/i', $tag, $name )
				&& in_array( strtolower( $name[1] ), self::SHORTCODES, true ) && ! str_ends_with( $tag, ']]' ) ) {
				return self::shortcode( $tag, strlen( $name[0] ), $visit );
			}
			return $tag;
		}, $content );

		if ( null === $result ) {
			throw new \RuntimeException( 'link_content_parse' );
		}
		return array( 'content' => $result, 'links' => $links, 'changes' => array_values( $changes ) );
	}

	private static function shortcode( string $tag, int $offset, callable $visit ): string {
		$attrs = array();
		$pattern = <<<'REGEX'
~\G\s+([\w-]+)\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>\]]+))~
REGEX;
		// Validate the entire attribute list before changing any URL, including duplicate keys.
		while ( ! preg_match( '~^\s*/?\]$~', substr( $tag, $offset ) ) ) {
			if ( ! preg_match( $pattern, $tag, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset ) ) {
				return $tag;
			}
			$key = strtolower( $m[1][0] );
			if ( isset( $attrs[ $key ] ) ) {
				return $tag;
			}
			$attrs[ $key ] = null !== $m[2][0] ? $m[2] : ( null !== $m[3][0] ? $m[3] : $m[4] );
			$offset += strlen( $m[0][0] );
		}
		$edits = array();
		foreach ( array( 'link', 'href' ) as $key ) {
			if ( ! isset( $attrs[ $key ] ) ) {
				continue;
			}
			[$raw, $pos] = $attrs[ $key ];
			$next = $visit( html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( null !== $next ) {
				$edits[ $pos ] = array( strlen( $raw ), htmlspecialchars( $next, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
		}
		krsort( $edits );
		foreach ( $edits as $pos => [$length, $value] ) {
			$tag = substr_replace( $tag, $value, $pos, $length );
		}
		return $tag;
	}
}
