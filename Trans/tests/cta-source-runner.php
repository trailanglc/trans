<?php
/** Standalone regression for the CTA source-option boundary. No database/API. */
declare(strict_types=1);
namespace Trans {
    final class SiteStatus { public const TARGET_SLUG = 'en'; }
    // Resolver behavior is separately covered by the actual WP integration tests.
    final class EnNav {
        public const STATUS_EXTERNAL = 'external', STATUS_MAILTO_TEL = 'mailto_tel', STATUS_ANCHOR = 'anchor', STATUS_SWITCHER = 'switcher', STATUS_MISSING = 'missing_en', STATUS_DRAFT = 'draft_en', STATUS_WRONG_LANG = 'wrong_lang';
        public static function resolve_url( string $url ): array {
            return match ( $url ) {
                'https://example.test/new-destination' => ['status' => self::STATUS_EXTERNAL, 'url' => $url, 'usable' => true],
                'https://fixture.test/vi/page' => ['status' => 'confirmed_en', 'url' => 'https://fixture.test/en/page', 'usable' => true],
                'https://fixture.test/vi/draft' => ['status' => self::STATUS_DRAFT, 'url' => '', 'usable' => false],
                default => ['status' => self::STATUS_MISSING, 'url' => '', 'usable' => false],
            };
        }
    }
}
namespace {
    if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit(1); }
    define( 'ABSPATH', __DIR__ );
    // Model the specific PLL_Translate_Option contract: loaded PLL_MO means
    // translated option value; absent catalogue means original value.
    class PLL_MO {}
    $catalogue = new PLL_MO();
    $GLOBALS['l10n'] = ['pll_string' => $catalogue, 'other' => new stdClass()];
    $other = $GLOBALS['l10n']['other'];
    $lang = 'en'; $admin = false; $hook = 'theme_mod_header_button_1_link';
    $stored = ['header_button_1_link' => 'https://fixture.test/vi/page', 'header_button_2_link' => '', 'header_button_1' => 'VI CTA'];
    $translated = ['header_button_1_link' => 'https://fixture.test/vi/old', 'header_button_1' => 'Old CTA'];
    $throw = false;
    function __( $value, $domain = '' ) { return $value; }
    function pll_current_language( $field = '' ) { return $GLOBALS['lang']; }
    function is_admin() { return $GLOBALS['admin']; }
    function current_filter() { return $GLOBALS['hook']; }
    function get_theme_mod( $name, $default = false ) {
        if ( $GLOBALS['throw'] ) { throw new RuntimeException('test exception'); }
        if ( isset($GLOBALS['l10n']['pll_string']) && $GLOBALS['lang'] === 'en' ) {
            return $GLOBALS['translated'][$name] ?? $GLOBALS['stored'][$name] ?? $default;
        }
        return $GLOBALS['stored'][$name] ?? $default;
    }
    function get_option( $name, $default = false ) { return $default; }
    require __DIR__ . '/../includes/ThemeChromeLabels.php';
    $failures = 0;
    function check( bool $ok, string $label ): void {
        echo ($ok ? 'OK ' : 'FAIL ') . $label . PHP_EOL;
        if (!$ok) { ++$GLOBALS['failures']; }
    }
    $class = \Trans\ThemeChromeLabels::class;
    check( $class::filter_button_link(get_theme_mod('header_button_1_link')) === 'https://fixture.test/en/page', 'current VI internal link resolved rather than historic string' );
    $stored['header_button_1_link'] = 'https://example.test/new-destination';
    check( $class::filter_button_link(get_theme_mod('header_button_1_link')) === $stored['header_button_1_link'], 'current external URL preserved despite historic translation' );
    $stored['header_button_1_link'] = 'https://fixture.test/vi/missing';
    check( !$class::cta_status(1)['show'] && $class::filter_header_elements(['button-1','nav','button-2']) === ['nav','button-2'] && $class::filter_button_link(get_theme_mod('header_button_1_link')) === '', 'missing destination hides only affected button' );
    $stored['header_button_1_link'] = 'https://fixture.test/vi/draft';
    check( !$class::cta_status(1)['show'] && $class::cta_status(1)['status'] === 'draft_en', 'draft destination hidden' );
    $stored['header_button_1_link'] = '';
    check( $class::filter_button_link(get_theme_mod('header_button_1_link')) === '', 'cleared VI destination cannot resurrect old EN link' );
    check( $GLOBALS['l10n']['pll_string'] === $catalogue && $GLOBALS['l10n']['other'] === $other, 'catalogue and unrelated translations preserved' );
    $throw = true;
    try { $class::cta_status(1); check(false, 'expected exception'); } catch (RuntimeException $e) { check($e->getMessage() === 'test exception' && $GLOBALS['l10n']['pll_string'] === $catalogue, 'catalogue restored on exception'); }
    $throw = false;
    $stored['header_button_1_link'] = 'https://fixture.test/vi/page';
    check( $class::filter_button_link(get_theme_mod('header_button_1_link')) === 'https://fixture.test/en/page', 'guard restored on exception' );
    $lang = 'vi';
    check( $class::filter_button_link('original-vi') === 'original-vi', 'VI filter leaves input untouched' );
    $lang = 'en'; $admin = true;
    check( $class::filter_button_link('admin-value') === 'admin-value', 'admin filter leaves input untouched' );
    $admin = false;
    unset($GLOBALS['l10n']['pll_string']);
    check( $class::filter_button_link(get_theme_mod('header_button_1_link')) === 'https://fixture.test/en/page' && !isset($GLOBALS['l10n']['pll_string']), 'works without loaded Polylang catalogue' );
    exit( $failures ? 1 : 0 );
}
