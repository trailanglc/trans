<?php
/**
 * Kiểm tra chất lượng segment trước cache và trước khi ghi nháp/đề xuất.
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

final class TranslationQuality {

	public const EMPTY           = 'empty_translation';
	public const FAKE_MARKER     = 'fake_provider_output';
	public const PLACEHOLDER     = 'placeholder_changed';
	public const MISSING         = 'missing_segment';

	/**
	 * @param array{id?: string, text: string, placeholders?: list<string>, role?: string, context?: string} $segment
	 * @return array{ok: bool, code: string, message: string, segment_id: string}
	 */
	public static function check_segment( array $segment, string $output, string $mode = 'live' ): array {
		$id   = (string) ( $segment['id'] ?? '' );
		$text = (string) ( $segment['text'] ?? '' );
		$placeholders = isset( $segment['placeholders'] ) && is_array( $segment['placeholders'] )
			? $segment['placeholders']
			: array();

		if ( null === Segments::restore( $output, $placeholders ) ) {
			return self::fail( self::PLACEHOLDER, __( 'Placeholder trong kết quả dịch bị đổi. Chưa ghi đè bản đích.', 'trans' ), $id );
		}

		$src_plain = self::normalize( self::strip_placeholders( $text ) );
		$out_plain = self::normalize( self::strip_placeholders( $output ) );

		if ( '' !== $src_plain && '' === $out_plain ) {
			return self::fail(
				self::EMPTY,
				sprintf(
					/* translators: %s: segment id. */
					__( 'Segment %s trả về bản dịch rỗng.', 'trans' ),
					'' !== $id ? $id : '(unknown)'
				),
				$id
			);
		}

		if ( 'fake' === $mode ) {
			return self::ok( $id );
		}

		return self::check_marker( $output, $id );
	}

	private static function check_marker( string $output, string $id ): array {
		$text = self::normalize( self::strip_placeholders( $output ) );
		if ( preg_match( '/(?<![\p{L}\p{N}_])en\s*:/iu', $text ) ) {
			return self::fail(
				self::FAKE_MARKER,
				sprintf( __( 'Segment %s chứa tiền tố EN: trong bản dịch.', 'trans' ), $id ),
				$id
			);
		}
		return self::ok( $id );
	}

	/**
	 * @param list<array{id: string, text: string, placeholders: list<string>, role: string, context: string}> $batch
	 * @param array<string, string>                                                                             $resolved
	 * @return array{ok: bool, code: string, message: string, segment_id: string}
	 */
	public static function check_resolved( array $batch, array $resolved, string $mode = 'live' ): array {
		foreach ( $batch as $segment ) {
			$id = (string) ( $segment['id'] ?? '' );
			if ( ! isset( $resolved[ $id ] ) ) {
				return self::fail( self::MISSING, __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ), $id );
			}
			$one = self::check_segment( $segment, (string) $resolved[ $id ], $mode );
			if ( ! $one['ok'] ) {
				return $one;
			}
		}

		return self::ok( '' );
	}

	/**
	 * Kiểm tra lại nháp/đề xuất so với nguồn (resume / apply).
	 *
	 * @param array{title?: string, excerpt?: string, content?: string} $fields
	 * @return array{ok: bool, code: string, message: string, segment_id: string}
	 */
	public static function check_fields_against_source( \WP_Post $source, array $fields, string $mode = 'live' ): array {
		$title   = isset( $fields['title'] ) && is_string( $fields['title'] ) ? $fields['title'] : '';
		$excerpt = isset( $fields['excerpt'] ) && is_string( $fields['excerpt'] ) ? $fields['excerpt'] : '';
		$content = isset( $fields['content'] ) && is_string( $fields['content'] ) ? $fields['content'] : '';
		if ( 'fake' === $mode ) {
			return self::ok( '' );
		}
		foreach ( Segments::collect( $title, $excerpt, $content ) as $segment ) {
			$gate = self::check_marker( $segment['text'], $segment['id'] );
			if ( ! $gate['ok'] ) {
				return $gate;
			}
		}
		foreach ( (array) ( $fields['attachment_alts'] ?? array() ) as $id => $alt ) {
			$gate = self::check_marker( (string) $alt, 'alt-' . $id );
			if ( ! $gate['ok'] ) {
				return $gate;
			}
		}

		return self::ok( '' );
	}

	/**
	 * @return array{ok: bool, code: string, message: string, segment_id: string}
	 */
	public static function check_draft_pair( \WP_Post $source, \WP_Post $draft, string $mode = 'live' ): array {
		return self::check_fields_against_source(
			$source,
			array(
				'title'   => (string) $draft->post_title,
				'excerpt' => (string) $draft->post_excerpt,
				'content' => (string) $draft->post_content,
				'attachment_alts' => get_post_meta( $draft->ID, ImageAlt::META, true ),
			),
			$mode
		);
	}

	public static function normalize( string $value ): string {
		$value = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$value = str_replace( "\0", '', $value );
		$value = preg_replace( '/\s+/u', ' ', $value ) ?? $value;

		return trim( $value );
	}

	public static function strip_placeholders( string $value ): string {
		return preg_replace( '/\[\[t\d+\]\]/', '', $value ) ?? $value;
	}

	/**
	 * @return array{ok: bool, code: string, message: string, segment_id: string}
	 */
	private static function ok( string $segment_id ): array {
		return array(
			'ok'         => true,
			'code'       => 'ok',
			'message'    => '',
			'segment_id' => $segment_id,
		);
	}

	/**
	 * @return array{ok: bool, code: string, message: string, segment_id: string}
	 */
	private static function fail( string $code, string $message, string $segment_id ): array {
		return array(
			'ok'         => false,
			'code'       => $code,
			'message'    => $message,
			'segment_id' => $segment_id,
		);
	}
}
