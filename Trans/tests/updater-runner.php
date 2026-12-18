<?php
/** Standalone checks; no HTTP, no database or real WordPress installation. */
declare(strict_types=1);
define( 'ABSPATH', __DIR__ . '/' );
define( 'TRANS_FILE', '/plugins/Trans/trans.php' );
define( 'TRANS_VERSION', '0.5.4-rc.1' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
function plugin_basename($file) { return 'Trans/trans.php'; }
function is_multisite() { return false; }
function get_option($name) { return $GLOBALS['channel'] ?? false; }
function get_site_transient($name) { return $GLOBALS['cache'] ?? false; }
function set_site_transient($name, $data, $ttl) { $GLOBALS['cache'] = $data; $GLOBALS['ttl'] = $ttl; }
function wp_safe_remote_get($url, $args) { ++$GLOBALS['calls']; return $GLOBALS['http']; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function is_wp_error($value) { return $value instanceof WP_Error; }
function __($message, $domain = '') { return $message; }
function esc_html__($message, $domain = '') { return $message; }
class WP_Error { public function __construct(public string $code, public string $message) {} }
class TestQueue {
    public static bool $paused = false;
    public static array $running = ['ok' => true, 'count' => 0];
    public static function paused(): bool { return self::$paused; }
    public static function query_running_count(): array { return self::$running; }
}
class TestSchema { public static function term_jobs_table(): string { return 'fixture_term_jobs'; } }
class_alias(TestQueue::class, 'Trans\\Queue');
class_alias(TestSchema::class, 'Trans\\Schema');
require __DIR__ . '/../includes/Updater.php';
use Trans\Updater;
function check($condition, $label) { if (!$condition) { throw new RuntimeException($label); } echo "OK: $label\n"; }
function release($tag, $rc = false, $digest = null) {
    return ['tag_name' => $tag, 'draft' => false, 'prerelease' => $rc, 'assets' => [[
        'name' => 'Trans.zip', 'state' => 'uploaded', 'browser_download_url' => Updater::REPO . "/releases/download/$tag/Trans.zip",
        'digest' => $digest ?? 'sha256:' . hash('sha256', 'fixture'), 'size' => 7,
    ]]];
}
$stable = release('v0.5.4');
$rc = release('v0.5.5-rc.2', true);
$draft = release('v9.0.0'); $draft['draft'] = true;
$wrong_url = release('v8.0.0'); $wrong_url['assets'][0]['browser_download_url'] = 'https://example.invalid/Trans.zip';
$missing = release('v7.0.0'); unset($missing['assets'][0]['digest']);
$invalid = release('v6.0.0-beta.1', true);
$oversize = release('v5.0.0'); $oversize['assets'][0]['size'] = 100000000;
$mismatch = release('v4.0.0-rc.1', false);
$list = [$rc, $stable, $draft, $wrong_url, $missing, $invalid, $oversize, $mismatch];
check(Updater::select($list, 'production')['version'] === '0.5.4', 'production excludes RC/draft/unverified releases');
check(Updater::select($list, 'staging')['version'] === '0.5.5-rc.2', 'staging selects newest valid RC');
check(Updater::select([$missing, $wrong_url], 'staging') === null, 'missing digest / foreign URL refused');
check(Updater::select([$stable, release('v0.5.4-rc.9', true)], 'staging')['version'] === '0.5.4', 'final supersedes RC');
check(Updater::auto_update(true, (object)['plugin' => 'Trans/trans.php']) === false, 'no unattended installation');
check(Updater::auto_update(true, (object)['plugin' => 'other/main.php']) === true, 'other plugin auto-updates untouched');
$GLOBALS['http'] = ['code' => 200, 'body' => json_encode($list)];
$GLOBALS['calls'] = 0;
check(Updater::update(false, [], 'other/main.php') === false && $GLOBALS['calls'] === 0, 'other GitHub plugins do not trigger network');
check(Updater::update(false, [], 'Trans/trans.php')['version'] === '0.5.4', 'native update response');
$GLOBALS['channel'] = 'staging';
check(Updater::update(false, [], 'Trans/trans.php')['version'] === '0.5.5-rc.2', 'switch channel uses same cache');
check($GLOBALS['calls'] === 1 && $GLOBALS['ttl'] === 43200, '12h cache shared between channels');
$GLOBALS['cache'] = false; $GLOBALS['http'] = ['code' => 429, 'body' => '{}'];
check(Updater::update(false, [], 'Trans/trans.php') === false && $GLOBALS['ttl'] === 900, 'API failure backs off, no update offered');
$GLOBALS['cache'] = false; $GLOBALS['http'] = ['code' => 200, 'body' => json_encode([release('v0.5.3')])];
check(Updater::update(false, [], 'Trans/trans.php') === false, 'no downgrade');
$path = tempnam(sys_get_temp_dir(), 'trans-updater-');
try {
    file_put_contents($path, 'fixture');
    $selected = Updater::select([$stable], 'production');
    check(Updater::matches_file($path, $selected), 'valid size and SHA-256');
    file_put_contents($path, 'changed');
    check(!Updater::matches_file($path, $selected), 'same-size tampered ZIP rejected');
} finally { unlink($path); }
$GLOBALS['cache'] = ['staging' => Updater::select([$stable], 'staging')];
$wpdb = new class {
    public string $last_error = '';
    public ?string $count = '0';
    public function get_var($sql) { return $this->count; }
};
$package = $stable['assets'][0]['browser_download_url'];
$extra = ['plugin' => 'Trans/trans.php'];
check(Updater::download(false, $package, null, $extra)->code === 'trans_update_busy', 'unpaused worker blocks download');
TestQueue::$paused = true; TestQueue::$running = ['ok' => true, 'count' => 1];
check(Updater::download(false, $package, null, $extra)->code === 'trans_update_busy', 'active post job blocks download');
TestQueue::$running = ['ok' => false, 'count' => null];
check(Updater::download(false, $package, null, $extra)->code === 'trans_update_busy', 'database query failure blocks download');
TestQueue::$running = ['ok' => true, 'count' => 0]; $wpdb->count = '1';
check(Updater::download(false, $package, null, $extra)->code === 'trans_update_busy', 'active term job blocks download');
check(Updater::auto_update_label('native', 'other/main.php') === 'native', 'other auto-update controls untouched');
check(Updater::download(false, 'https://example.invalid/trans.zip', null, ['plugin' => 'Trans/trans.php'])->code === 'trans_update_source', 'foreign update package rejected');
check(Updater::download(false, 'https://example.invalid/other.zip', null, ['plugin' => 'other/main.php']) === false, 'other downloads untouched');
echo "PASS updater\n";
