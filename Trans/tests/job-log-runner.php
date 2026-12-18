<?php
/** Standalone, offline regression test. Run with php tests/job-log-runner.php. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) {
	exit;
}
define( 'ABSPATH', __DIR__ );
define( 'TRANS_VERSION', 'test' );
define( 'TRANS_API_KEY', 'test-private-value' );
define( 'ARRAY_A', 'ARRAY_A' );
foreach ( array( 'Credentials', 'Schema', 'Jobs', 'Worker', 'JobLog', 'JsonDiagnostic', 'ChatClient' ) as $class ) {
	require_once dirname( __DIR__ ) . '/includes/' . $class . '.php';
}
function wp_doing_ajax() { return false; }
function wp_doing_cron() { return true; }
function sanitize_key( $key ) { return $key; }
function wp_html_excerpt( $text, $limit, $suffix ) { return substr( strip_tags( $text ), 0, $limit ); }
function wp_json_encode( $data, $flags ) { return json_encode( $data, $flags | JSON_THROW_ON_ERROR ); }
function map_deep( $value, $callback ) {
	return is_array( $value ) ? array_map( static fn( $v ) => map_deep( $v, $callback ), $value ) : $callback( $value );
}
$wpdb = new class {
	public $prefix = 'test_';
	public $rows = array();
	public function prepare( $sql, ...$params ) { return $sql; }
	public function get_row( $sql, $type ) { return array( 'source_id' => 353 ); }
	public function insert( $table, $row ) { $this->rows[] = $row; return 1; }
};
$check = static function ( $ok, $label ) {
	if ( ! $ok ) {
		throw new RuntimeException( $label );
	}
	echo "OK $label\n";
};
$job = array( 'id' => 19, 'attempts' => 1, 'target_row_id' => 10, 'claim_token' => 'secret-claim' );
$decode = new ReflectionMethod( Trans\ChatClient::class, 'decode_segments' );
Trans\JobLog::track( $job, static function () use ( $decode, $job ) {
	Trans\JobLog::start_chunk( 2, array( array( 'id' => 'content-16', 'text' => 'private-source' ) ) );
	Trans\JobLog::http( 1, 200, 'ok', microtime( true ) );
	$decode->invoke( null, '{"segments":[{"id":"a","text":"private-output"},{"id":"a","text":"x"}]}' );
	Trans\JobLog::note( array( 'message' => TRANS_API_KEY . ' Bearer hidden-token https://example.test/secret' ) );
	Trans\JobLog::track( array_replace( $job, array( 'id' => 12 ) ), static function () {
		Trans\JobLog::placeholder( array( 'id' => 'content-8', 'placeholders' => array( '<a>', '</a>' ) ), '[[t0]][[t0]][[t3]]', 'api' );
		return array( 'status' => 'failed', 'code' => 'placeholder_changed' );
	} );
	return array( 'status' => 'failed', 'code' => 'invalid_json' );
} );
$details = static fn( $index ) => json_decode( $wpdb->rows[ $index ]['details'], true );
$child = $details( 0 );
$parent = $details( 1 );
$check( $child['missing'] === array( '[[t1]]' ) && $child['duplicates']['[[t0]]'] === 2 && $child['unexpected'] === array( '[[t3]]' ), 'placeholder diff' );
$check( ! isset( $child['http'] ) && $parent['http'][0]['status'] === 200 && $parent['reason'] === 'duplicate_id' && $parent['row'] === 2, 'nested job isolation + JSON reason' );
$check( ! preg_match( '/private-|secret|hidden-token/', json_encode( $wpdb->rows ) ), 'redaction' );
$job['attempts']++;
Trans\JobLog::track( $job, static fn() => array( 'status' => 'completed', 'code' => 'draft_created' ) );
$check( count( $wpdb->rows ) === 2, 'success keeps earlier failures' );
try {
	Trans\JobLog::track( $job, static function () { throw new RuntimeException( 'private-error' ); } );
} catch ( RuntimeException $e ) {
	$check( $e->getMessage() === 'private-error', 'exception propagates' );
}
$check( $wpdb->rows[2]['attempt'] === 2 && ! str_contains( $wpdb->rows[2]['details'], 'private-error' ), 'retry appends sanitized exception' );

$diagnose = static function ( $input ) use ( $wpdb, $decode, $job, $details ) {
	Trans\JobLog::track( $job, static function () use ( $decode, $input ) {
		$decode->invoke( null, $input );
		return array( 'status' => 'failed', 'code' => 'invalid_json' );
	} );
	return $details( count( $wpdb->rows ) - 1 );
};
$input = '{"segments":[{"id":"a","text":"ok"},' . "\n" . '{"id":"b","text":"private-tail';
$d = $diagnose( $input );
$check( 'unterminated_string' === $d['reason'] && '$.segments[1].text' === $d['path'] && 2 === $d['line'] && strlen( $input ) === $d['offset_bytes'], 'truncation after complete row' );
$check( ! str_contains( json_encode( $d ), 'private' ) && str_contains( $d['structure'], '⟦HERE⟧' ), 'masked context' );
$check( 'invalid_escape' === $diagnose( '{"segments":[{"text":"a\q"}]}' )['reason'], 'bad escape' );
$check( 'trailing_comma' === $diagnose( '{"segments":[],}' )['reason'], 'trailing comma' );
$check( 'expected_comma_or_end' === $diagnose( '{"segments":[true false]}' )['reason'], 'missing separator' );
$d = $diagnose( '{"segments":[{"id":"b","text":null}]}' );
$check( 'null' === $d['actual'] && '$.segments[0].text' === $d['path'], 'schema null field' );
$check( 'missing' === $diagnose( '{"segments":[{}]}' )['actual'], 'schema missing field' );
$check( 1 === $parent['first_row'], 'first duplicate position' );

Trans\JobLog::track( $job, static function () {
	Trans\JobLog::placeholder( array( 'id' => 'content-1', 'placeholders' => array( '<b>', '</b>' ) ), '[[t1]]Text[[t0]]', 'api' );
	return array( 'status' => 'failed', 'code' => 'placeholder_changed' );
} );
$d = $details( count( $wpdb->rows ) - 1 );
$check( true === $d['order_changed'] && array() === $d['missing'] && array() === $d['unexpected'], 'order-only placeholder error is diagnosable' );

function __( $value, $domain = '' ) { return $value; }
function is_wp_error( $response ) { return false; }
function wp_remote_retrieve_response_code( $response ) { return 200; }
function wp_remote_retrieve_body( $response ) { return $response; }
$interpret = new ReflectionMethod( Trans\ChatClient::class, 'interpret' );
foreach ( array( 'length', 'content_filter', 'tool_calls', 'stop', null ) as $finish ) {
	$response = json_encode( array(
		'choices' => array( array( 'finish_reason' => $finish, 'message' => array( 'content' => '{"segments":[]}' ) ) ),
		'usage' => array( 'prompt_tokens' => 20, 'completion_tokens' => 10 ),
	) );
	$out = $interpret->invoke( null, $response );
	$check( $out['ok'] === in_array( $finish, array( 'stop', null ), true ) && $out['prompt_tokens'] === 20 && $out['completion_tokens'] === 10, 'finish handling and usage: ' . ( $finish ?? 'omitted' ) );
}

[$term_result, $term_diagnostic] = Trans\JobLog::capture( static function () {
	Trans\JobLog::start_chunk( 3, array( array( 'id' => 'description-1' ) ) );
	Trans\JobLog::http( 1, 200, 'ok', microtime( true ) );
	throw new RuntimeException( 'private-term-data' );
} );
$check( 'exception' === $term_result['code'] && 3 === $term_diagnostic['chunk'] && 200 === $term_diagnostic['http'][0]['status'] && ! str_contains( json_encode( $term_diagnostic ), 'private-term-data' ), 'term exception retains earlier diagnostic context without private message' );
