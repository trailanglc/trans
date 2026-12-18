<?php
/** Standalone translation structure regression (no WordPress database or API). */
declare(strict_types=1);

if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit; }
define( 'ABSPATH', __DIR__ );
function __( $value, $domain = '' ) { return $value; }
function do_action( ...$args ) {}
foreach ( array( 'Glossary', 'ImageAlt', 'CaptionShortcode', 'ClassicHtml', 'FlatsomeShortcodes', 'Segments', 'TranslationQuality', 'JobLog' ) as $class ) {
	require __DIR__ . '/../includes/' . $class . '.php';
}
use Trans\Segments;
use Trans\TranslationQuality;
use Trans\FlatsomeShortcodes;
use Trans\ImageAlt;
$failures = 0;
function check( bool $ok, string $label ): void {
	echo ( $ok ? 'OK ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $ok ) { ++$GLOBALS['failures']; }
}
function translated( string $input, callable $fn ): array {
	$map = array();
	foreach ( Segments::collect( '', '', $input ) as $seg ) {
		$map[ $seg['id'] ] = $fn( $seg );
	}
	return Segments::apply( $input, 'content', $map );
}
$identity = static fn( $s ) => $s['text'];
$input = '[section][row][col][title style=center text = \'Xin chào\'/][button text="Bấm" link="https://example.test/"]<p>Đoạn <strong>văn</strong>.</p>[/col][/row][/section]';
$result = translated( $input, static fn( $s ) => match ( $s['context'] ) {
	'shortcode_attr:title.text' => 'It\'s "good" [tip] & more',
	'shortcode_attr:button.text' => 'Click "here"',
	default => str_replace( array( 'Đoạn', 'văn' ), array( 'A', 'paragraph' ), $s['text'] ),
} );
check( $result['ok'] && $result['text'] === '[section][row][col][title style=center text = \'It&#39;s "good" &#91;tip&#93; &amp; more\'/][button text="Click &quot;here&quot;" link="https://example.test/"]<p>A <strong>paragraph</strong>.</p>[/col][/row][/section]', 'isolated attribute translation, unquoted layout attr, quotes, brackets, URL and wrappers' );
$wp = getenv( 'WP_ROOT' ) ?: dirname( __DIR__, 2 ) . '/site';
if ( is_file( $wp . '/wp-includes/shortcodes.php' ) ) {
	require_once $wp . '/wp-includes/shortcodes.php';
	preg_match( '/' . get_shortcode_regex( array( 'title' ) ) . '/s', $result['text'], $m );
	$atts = shortcode_parse_atts( $m[3] ?? '' );
	check( html_entity_decode( $atts['text'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) === 'It\'s "good" [tip] & more' && $atts['style'] === 'center', 'actual WordPress shortcode parser preserves translated attribute' );
} else {
	echo "SKIP actual WordPress shortcode parser (set WP_ROOT)\n";
}
check( translated( $input, $identity )['text'] === $input, 'identity round trip' );
check( null === Segments::restore( '[[t1]]Text[[t0]]', array( '<b>', '</b>' ) ), 'reordered placeholder rejected' );
check( null === Segments::restore( '[[t0]] [[t0]]', array( '<br>' ) ), 'duplicate placeholder rejected' );
check( null === Segments::restore( '[[t0]] [[tbad]]', array( '<br>' ) ), 'malformed placeholder rejected' );
check( Segments::restore( '[[t0]][[t1]]', array( '<b data-x="[[t1]]">', '</b>' ) ) === '<b data-x="[[t1]]"></b>', 'placeholder restoration is nonrecursive' );
check( translated( '<p>Text. <br><strong></strong></p>', $identity )['text'] === '<p>Text. <br><strong></strong></p>', 'marker-only sentence tail restored' );
$protected = '<pre>Code [title text="Vietnamese"]</pre><code>x < y</code><script>let x = 3;</script>[[title text="Không dịch"]][unknown x="y"]<p>Xin chào.</p>';
$out = translated( $protected, static fn( $s ) => str_replace( 'Xin chào', 'Hello', $s['text'] ) );
check( $out['ok'] && $out['text'] === str_replace( 'Xin chào.', 'Hello.', $protected ), 'protected code escaped shortcode and unknown standalone; following prose translated' );
$paired = '[other_plugin]Giữ nguyên <b>nội dung</b>[/other_plugin]<p>Xin chào</p>';
check( translated( $paired, static fn( $s ) => 'Hello' )['text'] === '[other_plugin]Giữ nguyên <b>nội dung</b>[/other_plugin]<p>Hello</p>', 'unknown paired shortcode preserved' );
$nested = '[section][section/]<p>Xin chào</p>[/section]';
check( translated( $nested, static fn( $s ) => 'Hello' )['text'] === '[section][section/]<p>Hello</p>[/section]', 'nested self-closing wrapper does not break parent' );
$address = '<p>Liên hệ mail@example.test hoặc https://example.test/?a=1&b=2.</p>';
$segments = Segments::collect( '', '', $address );
check( count( $segments ) === 1 && $segments[0]['placeholders'] === array( 'mail@example.test', 'https://example.test/?a=1&b=2' ), 'plain email and URL are protected data' );
check( translated( $address, static fn( $s ) => 'Contact [[t0]] or [[t1]].' )['text'] === '<p>Contact mail@example.test or https://example.test/?a=1&b=2.</p>', 'plain URL and email restored byte-for-byte' );
$caption = '[caption id="attachment_5" caption="" width="300"]<img src="x" alt=""/>[/caption]';
check( translated( $caption, $identity )['text'] === $caption, 'empty caption and decorative alt preserved' );
$caption_attr = '[caption data-x=\'caption="not a real caption"\' caption="Chú thích" width="300"]<img src="x">[/caption]';
check( translated( $caption_attr, static fn( $s ) => 'Caption' )['text'] === '[caption data-x=\'caption="not a real caption"\' caption="Caption" width="300"]<img src="x">[/caption]', 'only true caption attribute translated' );
$img = '<img data-title=\'example alt="other"\' src="x" alt="Ảnh" width=100>';
$out = translated( $img, static fn( $s ) => 'Photo "one" & two' );
check( $out['ok'] && $out['text'] === '<img data-title=\'example alt="other"\' src="x" alt="Photo &quot;one&quot; &amp; two" width=100>', 'only true img alt changed' );
check( ImageAlt::translate_tag( '<img alt=Photo src=x>', static fn( $s ) => 'Picture' ) === '<img alt="Picture" src=x>', 'unquoted alt safely translated' );
check( ImageAlt::translate_tag( '<img title=\'alt="x"\' src="x">', static fn( $s ) => 'No' ) === '<img title=\'alt="x"\' src="x">', 'absent alt not invented' );
check( FlatsomeShortcodes::translate( '[title text="Test"]', static fn( $s ) => 'A "quote"' ) === '[title text="A &quot;quote&quot;"]', 'classic/fake path escapes attribute' );
$switcher = '[trans_language_switcher style="dropdown" flags="yes"]';
FlatsomeShortcodes::reset_warnings();
check( FlatsomeShortcodes::translate( $switcher, static fn( $s ) => 'Unexpected' ) === $switcher && FlatsomeShortcodes::warnings() === array(), 'language switcher shortcode preserved without AI or warning' );
foreach ( array( 'Brand', '#hashtag', 'mail@example.test', 'Already English' ) as $plain ) {
	check( TranslationQuality::check_segment( array( 'text' => $plain ), $plain )['ok'], 'unchanged allowed: ' . $plain );
}
check( ! TranslationQuality::check_segment( array( 'text' => 'Vietnamese' ), 'EN: Vietnamese' )['ok'], 'live EN marker rejected' );
class WP_Post { public function __construct( public int $ID ) {} }
class WP_Term { public function __construct( public int $term_id ) {} }
$lang = 'en'; $post_language = 'en'; $term_language = 'en'; $term = null;
function pll_current_language( $field ) { return $GLOBALS['lang']; }
function pll_get_post_language( $id, $field ) { return $GLOBALS['post_language']; }
function pll_get_term_language( $id, $field ) { return $GLOBALS['term_language']; }
function is_admin() { return false; }
function get_post() { return new WP_Post( 22 ); }
function get_queried_object() { return $GLOBALS['term']; }
function get_post_meta( $id, $key, $single ) { return array( 8 => 'EN image' ); }
function get_term_meta( $id, $key, $single ) { return array( 8 => 'EN term image' ); }
$attachment = new WP_Post( 8 );
$attr = array( 'alt' => 'VI image', 'src' => 'example.test/a.jpg' );
check( ImageAlt::filter_attachment_image_attributes( $attr, $attachment, 'full' )['alt'] === 'EN image', 'English post alt overlay' );
$lang = 'vi';
check( ImageAlt::filter_attachment_image_attributes( $attr, $attachment, 'full' ) === $attr, 'VI frontend never gets EN overlay from stale post' );
$lang = 'en'; $post_language = false;
check( ImageAlt::filter_attachment_image_attributes( $attr, $attachment, 'full' ) === $attr, 'unassigned post cannot leak EN overlay' );
$term = new WP_Term( 6 );
check( ImageAlt::filter_attachment_image_attributes( $attr, $attachment, 'full' )['alt'] === 'EN term image', 'English taxonomy alt overlay' );
exit( $failures ? 1 : 0 );
