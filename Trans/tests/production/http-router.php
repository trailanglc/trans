<?php
/** Isolated PHP HTTP router. Routes guest requests through real WordPress frontend. */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli-server' || ! is_file( '/fixture/wp-config.php' ) ) {
    http_response_code( 404 );
    exit;
}
// Do not start a competing WP-Cron consumer in the HTTP access test. The CLI
// fixtures are still free to exercise queue scheduling in their own processes.
define( 'DISABLE_WP_CRON', true );
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = '/fixture/index.php';
// Always use the WordPress front controller (including /en/?p=...). Never
// expose arbitrary files from the isolated volume through PHP's static server.
require '/fixture/index.php';
