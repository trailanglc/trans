<?php
/** Run twice: php tests/cron-portability-runner.php [opt-in] */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
$opt_in = ( $argv[1] ?? '' ) === 'opt-in';
if ( $opt_in ) { define( 'TRANS_CRON_LOOPBACK_PORT', 8081 ); }
function wp_parse_url( $url ) { return parse_url( $url ); }
require __DIR__ . '/../includes/Queue.php';
$cases = array(
	'http://localhost:8080/wp-cron.php?doing_wp_cron=1' => $opt_in ? 'http://127.0.0.1:8081/wp-cron.php?doing_wp_cron=1' : 'http://localhost:8080/wp-cron.php?doing_wp_cron=1',
	'http://localhost:9000/blog/wp-cron.php?doing_wp_cron=2' => $opt_in ? 'http://127.0.0.1:8081/blog/wp-cron.php?doing_wp_cron=2' : 'http://localhost:9000/blog/wp-cron.php?doing_wp_cron=2',
	'https://localhost:8443/wp-cron.php' => 'https://localhost:8443/wp-cron.php',
	'https://site.example/wp-cron.php' => 'https://site.example/wp-cron.php',
	'http://localhost:9000/custom.php' => 'http://localhost:9000/custom.php',
);
foreach ( $cases as $url => $expected ) {
	$result = \Trans\Queue::filter_cron_request_loopback( array( 'url' => $url, 'key' => 1 ) );
	if ( $result !== array( 'url' => $expected, 'key' => 1 ) ) { throw new RuntimeException( 'FAIL ' . $url ); }
	echo 'OK ' . $url . PHP_EOL;
}

define( 'DB_NAME', 'fixture_database' );
$wpdb = (object) array( 'prefix' => 'first_' );
$first = \Trans\Queue::lock_name();
$wpdb->prefix = 'second_';
$second = \Trans\Queue::lock_name();
if ( $first === $second || strlen( $first ) > 64 || strlen( $second ) > 64 ) { throw new RuntimeException( 'FAIL site lock scope' ); }
$wpdb->prefix = 'first_';
if ( \Trans\Queue::lock_name() !== $first ) { throw new RuntimeException( 'FAIL stable site lock' ); }
echo 'OK site-scoped stable enqueue lock' . PHP_EOL;
