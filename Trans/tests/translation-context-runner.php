<?php
/** Offline Phase 7 regression. Real prompt, context, cache key, transport parser,
 * segmentation and translator; mocked WordPress storage and HTTP, no network. */
declare(strict_types=1);

namespace Trans {
	final class Schema {
		public static function migrate(): void {}
		public static function cache_table(): string { return 'test_cache'; }
	}
	final class FakeProvider { public static function enabled(): bool { return false; } }
	final class SiteStatus { public const SOURCE_SLUG = 'vi'; public const TARGET_SLUG = 'en'; }
	final class Credentials {
		public static function sending_block(): ?array { return null; }
		public static function key(): string { return 'fixture-only'; }
		public static function redact( string $value ): string { return $value; }
	}
	final class EndpointPolicy {
		public static function completions_url( string $base ): string { return $base . '/chat/completions'; }
		public static function uses_json_object_mode( string $base, string $model ): bool { return true; }
	}
	final class Worker { public static function renew_claims(): bool { return true; } }
	final class BatchBudget {
		public static function before_http( array $payload ): array { return array( 'ok' => true, 'attempt_id' => '' ); }
		public static function after_http( string $id, array $result ): void {}
	}
}

namespace {
	if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit( 1 ); }
	define( 'ABSPATH', __DIR__ );
	define( 'TRANS_POLICY_VERSION', 'm3.api.4' );
	$GLOBALS['options'] = array( 'trans_settings' => array( 'base_url' => 'https://fixture.invalid/v1', 'model' => 'fixture', 'confirmed_host' => 'fixture.invalid' ) );
	$GLOBALS['meta'] = array( 'rank_math_focus_keyword' => 'Thiết kế giao diện, giao diện, Thiết kế giao diện', 'rank_math_title' => '%title% – %sitename%', 'rank_math_description' => 'Hướng dẫn thiết kế.' );
	$GLOBALS['requests'] = array();
	$GLOBALS['response_mode'] = 'ok';

	function __( $value, $domain = '' ) { return $value; }
	function do_action( ...$args ) {}
	function apply_filters( $name, $value ) { return 'trans_rate_limit_enabled' === $name ? false : $value; }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
	function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $key ] ?? ''; }
	function get_term_meta( $id, $key, $single ) { return get_post_meta( $id, $key, $single ); }
	function current_time( ...$args ) { return '2026-01-01 00:00:00'; }
	function is_wp_error( $value ) { return false; }
	function wp_remote_retrieve_response_code( $response ) { return 200; }
	function wp_remote_retrieve_body( $response ) { return $response['body']; }
	function wp_remote_post( $url, $args ) {
		$payload = json_decode( $args['body'], true );
		$user = json_decode( $payload['messages'][1]['content'], true );
		$GLOBALS['requests'][] = array( 'system' => $payload['messages'][0]['content'], 'data' => $user );
		$items = array();
		foreach ( $user['segments'] as $segment ) {
			$map = array( 'Thiết kế giao diện' => 'Interface design', 'giao diện' => 'interface' );
			$text = $map[ $segment['text'] ] ?? ( 'Translated ' . $segment['text'] );
			if ( isset( $segment['draft'] ) ) {
				$text = $segment['draft'];
				if ( 'bad_review' === $GLOBALS['response_mode'] ) { $text = 'EN: ' . $text; }
			}
			$items[] = array( 'id' => $segment['id'], 'text' => $text );
		}
		return array( 'body' => json_encode( array( 'choices' => array( array( 'finish_reason' => 'stop', 'message' => array( 'content' => json_encode( array( 'segments' => $items ) ) ) ) ), 'usage' => array( 'prompt_tokens' => 5, 'completion_tokens' => 3 ) ) ) );
	}
	final class MemoryDB {
		public array $cache = array();
		public function prepare( $query, $key ) { return $key; }
		public function get_var( $key ) { return $this->cache[ $key ] ?? null; }
		public function replace( $table, $row, $format ) { $this->cache[ $row['cache_key'] ] = $row['translated']; }
	}
	$GLOBALS['wpdb'] = new MemoryDB();
	foreach ( array( 'Settings', 'Glossary', 'TranslationPrompt', 'TranslationContext', 'SegmentCache', 'ImageAlt', 'CaptionShortcode', 'ClassicHtml', 'FlatsomeShortcodes', 'Segments', 'TranslationQuality', 'JobLog', 'JsonDiagnostic', 'RateLimiter', 'ChatClient', 'Translator' ) as $class ) {
		require __DIR__ . '/../includes/' . $class . '.php';
	}

	function check( $pass, $message ) {
		if ( ! $pass ) { fwrite( STDERR, "FAIL $message\n" ); exit( 1 ); }
		echo "OK $message\n";
	}
	$fields = array( 'title' => 'Thiết kế giao diện', 'excerpt' => '', 'content' => '<h2>Thiết kế giao diện</h2><p>Một câu đầu tiên. Câu thứ hai có <strong>ngữ cảnh</strong>.</p>' );
	$seo = Trans\TranslationContext::rank_math( 1 );
	check( Trans\Settings::stored_values()['rank_math_context'] && 'standard' === Trans\Settings::stored_values()['quality_mode'], 'legacy settings default to Standard + read-only Rank Math' );
	$result = Trans\Translator::translate_fields( $fields, mode: 'live', seo: $seo, kind: 'post' );
	check( $result['ok'] && $result['http_requests'] === count( $GLOBALS['requests'] ) && $result['prompt_tokens'] === 5 * $result['http_requests'], 'successful translation includes all keyword request usage' );
	$requests = $GLOBALS['requests'];
	check( $requests[0]['data']['segments'][0]['role'] === 'seo_keyword' && count( $requests[0]['data']['segments'] ) === 2, 'keyword preparation uses unique ordered source keywords' );
	$seen_paragraph = false;
	foreach ( array_slice( $requests, 1 ) as $request ) {
		check( 'Interface design' === $request['data']['document']['preferred_terms'][0]['translation'], 'same keyword mapping in every content chunk' );
		check( 'Thiết kế giao diện' === $request['data']['document']['title'], 'document title sent as context' );
		foreach ( $request['data']['segments'] as $segment ) {
			if ( isset( $segment['paragraph_context'] ) && str_contains( $segment['paragraph_context'], 'Câu thứ hai' ) ) { $seen_paragraph = true; }
		}
	}
	check( $seen_paragraph && str_contains( $result['content'], '<strong>ngữ cảnh</strong>' ), 'paragraph context without mutating inline structure' );
	$again = Trans\Translator::translate_fields( $fields, mode: 'live', seo: $seo, kind: 'post' );
	check( $again['ok'] && 0 === $again['http_requests'] && $again['cache_hits'] === $again['segments'], 'same document and keyword mapping reuse every cache entry' );
	$updated = $seo;
	$updated['rank_math_description'] = 'Một chủ đề khác';
	$changed = Trans\Translator::translate_fields( $fields, mode: 'live', seo: $updated, kind: 'post' );
	check( $changed['ok'] && $changed['http_requests'] > 0, 'SEO context change cannot reuse old cache' );
	$GLOBALS['options']['trans_settings']['base_url'] = 'https://other.invalid/v1';
	$new_provider = Trans\Translator::translate_fields( $fields, mode: 'live', seo: $seo, kind: 'post' );
	check( $new_provider['http_requests'] > 0, 'different endpoint separates cache even with same model name' );
	$GLOBALS['options']['trans_settings']['rank_math_context'] = false;
	check( array() === Trans\TranslationContext::rank_math( 1 ), 'Rank Math opt-out ignores stored metadata' );
	unset( $GLOBALS['options']['trans_settings']['rank_math_context'] );
	$GLOBALS['options']['trans_settings']['quality_mode'] = 'high';
	$GLOBALS['requests'] = array();
	$reviewed = Trans\Translator::translate_fields( $fields, mode: 'live', seo: $seo, kind: 'post' );
	check( $reviewed['ok'] && 0 === $reviewed['http_requests'] % 2 && $reviewed['http_requests'] > 0, 'High Quality makes bounded second-pass review requests' );
	check( Trans\TranslationPrompt::REVIEW === $GLOBALS['requests'][1]['system'] && isset( $GLOBALS['requests'][1]['data']['segments'][0]['draft'] ), 'review gets both original and draft' );
	$GLOBALS['response_mode'] = 'bad_review';
	$failed = Trans\Translator::translate_fields( $fields, mode: 'live', fresh: true, seo: $seo, kind: 'post' );
	check( ! $failed['ok'] && 'fake_provider_output' === $failed['code'] && $failed['http_requests'] === 2, 'invalid review fails closed and includes both requests' );
	$vi = 'Đây là một đoạn văn chưa dịch.';
	check( Trans\TranslationQuality::check_segment( array( 'text' => $vi ), $vi )['ok'] && count( Trans\TranslationQuality::advisories( array( array( 'id' => 'v', 'text' => $vi ) ), array( 'v' => $vi ) ) ) === 1, 'unchanged Vietnamese warns but does not hard-fail' );
	check( array() === Trans\TranslationQuality::advisories( array( array( 'id' => 'e', 'text' => 'Already English' ) ), array( 'e' => 'Already English' ) ), 'valid unchanged English not warned' );
	$GLOBALS['options']['trans_settings']['quality_mode'] = 'standard';
	$GLOBALS['options']['trans_glossary'] = array( 'entries' => array( array( 'source' => 'Thiết kế giao diện', 'target' => 'User interface design', 'keep' => false ) ) );
	$GLOBALS['response_mode'] = 'ok';
	$GLOBALS['requests'] = array();
	$approved = Trans\Translator::translate_fields( $fields, mode: 'live', fresh: true, seo: $seo, kind: 'post' );
	check( $approved['ok'] && 'User interface design' === $approved['document_context']['preferred_terms'][0]['translation'] && count( $GLOBALS['requests'][0]['data']['segments'] ) === 1, 'approved glossary keyword is reused without its own API segment' );
	echo "PASS translation-context-runner\n";
}
