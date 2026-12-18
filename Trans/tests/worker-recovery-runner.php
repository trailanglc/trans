<?php
/** Offline worker policy and claim-fencing regression. SQL execution is tested separately in m1-runner. */
declare(strict_types=1);
namespace Trans {
	final class RateLimiter {
		public static int $cooldown = 0;
		public static function cooldown_remaining(): int { return self::$cooldown; }
	}
	final class JobLog {
		public static array $notes = array();
		public static function note( array $fields ): void { self::$notes = array_replace( self::$notes, $fields ); }
	}
}
namespace {
	if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit; }
	define( 'ABSPATH', __DIR__ );
	define( 'ARRAY_A', 'ARRAY_A' );
	foreach ( array( 'Schema', 'Jobs', 'Worker', 'BatchExecution' ) as $class ) {
		require __DIR__ . '/../includes/' . $class . '.php';
	}
	function __( $value, $domain = '' ) { return $value; }
	function sanitize_key( $value ) { return strtolower( $value ); }
	function apply_filters( $hook, $value, ...$args ) { return $value; }
	use Trans\Jobs;
	use Trans\Worker;
	use Trans\BatchExecution;
	$failures = 0;
	function check( bool $ok, string $label ): void {
		echo ( $ok ? 'OK ' : 'FAIL ' ) . $label . PHP_EOL;
		if ( ! $ok ) { ++$GLOBALS['failures']; }
	}
	$wpdb = new class {
		public string $prefix = 'test_';
		public int|false $affected = 1;
		public array $row = array();
		public array $last = array();
		public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
		public function query( $query ) { $this->last = $query; return $this->affected; }
		public function get_row( $query, $format ) { return $this->row; }
	};
	$job = array( 'id' => 25, 'claim_token' => 'old-token', 'status' => Jobs::RUNNING, 'request_kind' => Jobs::KIND_TRANSLATE, 'auto_retries' => 0 );
	$delay = new ReflectionMethod( Worker::class, 'rate_limit_delay' );
	foreach ( array( 0 => 60, 1 => 120, 2 => 240, 3 => 0, 4 => 0 ) as $attempt => $expected ) {
		check( $delay->invoke( null, array_replace( $job, array( 'auto_retries' => $attempt ) ), 'rate_limit' ) === $expected, 'rate-limit backoff ' . $attempt );
	}
	\Trans\RateLimiter::$cooldown = 95;
	check( 95 === $delay->invoke( null, $job, 'rate_limit' ), 'provider cooldown extends retry backoff' );
	\Trans\RateLimiter::$cooldown = 0;
	foreach ( array( 'timeout', 'server', 'invalid_json', 'auth', 'placeholder_changed', 'lost_claim' ) as $code ) {
		check( 0 === $delay->invoke( null, $job, $code ), 'no queue-level automatic retry: ' . $code );
	}
	check( 0 === $delay->invoke( null, array_replace( $job, array( 'request_kind' => Jobs::KIND_PROPOSE ) ), 'rate_limit' ), 'no fresh proposal retry' );
	check( 0 === $delay->invoke( null, array_replace( $job, array( 'batch_id' => 2 ) ), 'rate_limit' ), 'no bulk budget bypass' );
	$direct = new ReflectionProperty( Worker::class, 'direct' );
	$direct->setValue( null, true );
	check( 0 === $delay->invoke( null, $job, 'rate_limit' ), 'manual translation never deferred' );
	$direct->setValue( null, false );
	$stop = new ReflectionMethod( Worker::class, 'stop' );
	$wpdb->affected = 0;
	$result = $stop->invoke( null, $job, Jobs::COMPLETED, 'draft_created', '' );
	check( 'lost_claim' === $result['code'] && Jobs::RUNNING === $result['status'], 'failed CAS never reports completion' );
	check( str_contains( $wpdb->last[0], 'claim_token = %s' ) && str_contains( $wpdb->last[0], 'lease_until >= %s' ), 'final state update is claim and lease fenced' );
	$wpdb->affected = 1;
	check( Jobs::COMPLETED === $stop->invoke( null, $job, Jobs::COMPLETED, 'draft_created', '' )['status'], 'successful CAS reports completion' );
	$wpdb->affected = 0;
	$wpdb->row = $job + array( 'lease_until' => '2000-01-01 00:00:00' );
	check( ! Jobs::renew_claim( 25, 'old-token' ), 'expired lease cannot resurrect' );
	$wpdb->row['lease_until'] = '2099-01-01 00:00:00';
	check( Jobs::renew_claim( 25, 'old-token' ), 'same-second renewal no-op still owns valid lease' );
	$wpdb->row['claim_token'] = 'new-token';
	check( ! Jobs::renew_claim( 25, 'old-token' ), 'old claim rejected after takeover' );
	$wpdb->affected = 1;
	check( Jobs::defer_retry( $job, 'rate_limit', 'retry', 60, true ) && str_contains( $wpdb->last[0], 'auto_retries = auto_retries + 1' ), 'counted retry persists limit counter' );
	check( Jobs::defer_retry( $job, 'batch_paused', 'paused', 120 ) && ! str_contains( $wpdb->last[0], 'auto_retries = auto_retries + 1' ), 'pause does not consume recovery budget' );
	$process = new ReflectionMethod( Worker::class, 'process' );
	check( 'recovery_limit' === $process->invoke( null, array_replace( $job, array( 'auto_retries' => 4 ) ) )['code'], 'exhausted recovery exits before source/API work' );
	check( 'proposal_interrupted' === $process->invoke( null, array_replace( $job, array( 'auto_retries' => 1, 'request_kind' => Jobs::KIND_PROPOSE ) ) )['code'], 'interrupted proposal exits before API work' );
	$current = new ReflectionProperty( BatchExecution::class, 'current' );
	$parent = array( 'job_id' => 10, 'batch_id' => 1, 'user_id' => 2 );
	$current->setValue( null, $parent );
	$suspended = BatchExecution::suspend();
	check( $suspended === $parent && null === BatchExecution::current(), 'nested execution suspends parent without destroying it' );
	BatchExecution::restore( $suspended );
	check( BatchExecution::current() === $parent, 'nested execution restores parent billing context' );
	exit( $failures ? 1 : 0 );
}
