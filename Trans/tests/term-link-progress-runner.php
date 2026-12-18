<?php
/** Standalone regression of scan-generation coordination and recovery. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
$options = array( 'trans_schema_verified' => 14 );
function get_option( $name, $default = false ) { return $GLOBALS['options'][$name] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][$name] = $value; return true; }
function pll_get_term_language() {}
function pll_save_term_translations() {}
function wp_generate_uuid4() { static $id = 0; return 'generation-' . ++$id; }
require __DIR__ . '/../includes/TermJobs.php';
require __DIR__ . '/../includes/LinkSync.php';
use Trans\TermJobs;
use Trans\LinkSync;
$failures = 0;
function check( bool $ok, string $label ): void {
	echo ( $ok ? 'OK ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) { ++$GLOBALS['failures']; }
}
check( ! TermJobs::links_due(), 'no generation no term scan' );
LinkSync::request_scan( LinkSync::MANUAL );
$request = get_option( LinkSync::OPTION_REQUEST );
check( TermJobs::links_pending() && TermJobs::links_due(), 'manual scan pending and due' );
update_option( LinkSync::OPTION_PROGRESS, array( 'token' => $request['token'], 'finished' => time() ) );
LinkSync::request_auto_scan();
check( get_option( LinkSync::OPTION_REQUEST ) === $request, 'auto trigger preserves unfinished manual term pass' );
LinkSync::request_scan( LinkSync::SCAN );
check( get_option( LinkSync::OPTION_REQUEST ) === $request, 'read-only scan preserves unfinished manual term pass' );
TermJobs::link_scan_failed( 'term_query_failed' );
check( TermJobs::links_pending() && ! TermJobs::links_due(), 'error keeps work pending with backoff' );
$error = get_option( TermJobs::LINK_ERROR );
$error['retry_at'] = time() - 1;
update_option( TermJobs::LINK_ERROR, $error );
check( TermJobs::links_due(), 'failed pass due after backoff' );
update_option( TermJobs::LINK_PROGRESS, array( 'token' => $request['token'], 'finished' => time() ) );
check( ! TermJobs::links_pending() && ! TermJobs::links_due(), 'finished term pass no longer pending' );
LinkSync::request_scan( LinkSync::SCAN );
check( get_option( LinkSync::OPTION_REQUEST )['mode'] === LinkSync::SCAN && TermJobs::links_due(), 'new scan allowed and stale retry ignored' );
update_option( 'trans_schema_verified', 12 );
check( ! TermJobs::links_pending(), 'missing term schema safely skipped' );
exit( $failures ? 1 : 0 );
