<?php
/**
 * Kiểm kê shortcode Flatsome, UX Block và Rank Math trên staging.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$blocks = get_posts(
	array(
		'post_type'   => 'blocks',
		'post_status' => 'any',
		'numberposts' => 30,
	)
);
echo 'blocks_count=' . count( $blocks ) . PHP_EOL;
foreach ( array_slice( $blocks, 0, 15 ) as $block ) {
	$lang = function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $block->ID ) : '?';
	echo "block id={$block->ID} name={$block->post_name} status={$block->post_status} lang={$lang}" . PHP_EOL;
}

$pages = get_posts(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'numberposts' => 80,
	)
);
$shortcodes = array();
$block_refs = array();
$candidates = array();
foreach ( $pages as $page ) {
	if ( function_exists( 'pll_get_post_language' ) && 'vi' !== pll_get_post_language( $page->ID ) ) {
		continue;
	}
	$content = (string) $page->post_content;
	if ( '' === $content ) {
		continue;
	}
	if ( preg_match_all( '/\[([a-zA-Z][\w-]*)/', $content, $matches ) ) {
		foreach ( $matches[1] as $tag ) {
			$shortcodes[ $tag ] = ( $shortcodes[ $tag ] ?? 0 ) + 1;
		}
	}
	if ( preg_match_all( '/\[block[^\]]*(?:id|ids)=["\']?(\d+)/', $content, $refs ) ) {
		foreach ( $refs[1] as $block_id ) {
			$block_refs[ $block_id ] = ( $block_refs[ $block_id ] ?? 0 ) + 1;
		}
	}
	if ( preg_match( '/\[(ux_banner|row|col|button|block|section|text_box|ux_image|ux_text)/', $content ) ) {
		$candidates[] = array(
			'id'   => (int) $page->ID,
			'name' => (string) $page->post_name,
			'snip' => substr( preg_replace( '/\s+/', ' ', $content ), 0, 100 ),
		);
	}
}
arsort( $shortcodes );
echo "shortcodes_top:\n";
foreach ( array_slice( $shortcodes, 0, 30, true ) as $tag => $count ) {
	echo "  {$tag}={$count}\n";
}
echo "block_refs:\n";
foreach ( $block_refs as $block_id => $count ) {
	echo "  {$block_id}={$count}\n";
}
echo 'flatsome_pages=' . count( $candidates ) . PHP_EOL;
foreach ( array_slice( $candidates, 0, 10 ) as $row ) {
	echo "  {$row['id']}:{$row['name']}:{$row['snip']}\n";
}

$home = get_post( 97 );
if ( $home instanceof WP_Post ) {
	echo 'home97_len=' . strlen( (string) $home->post_content ) . PHP_EOL;
	if ( preg_match_all( '/\[([a-zA-Z][\w-]*)/', (string) $home->post_content, $home_matches ) ) {
		$counts = array_count_values( $home_matches[1] );
		arsort( $counts );
		echo 'home97_sc=' . implode( ',', array_keys( array_slice( $counts, 0, 25, true ) ) ) . PHP_EOL;
	}
	if ( preg_match_all( '/\[block[^\]]*\]/', (string) $home->post_content, $home_blocks ) ) {
		echo 'home97_blocks=' . implode( ' | ', $home_blocks[0] ) . PHP_EOL;
	}
}

$meta = get_post_meta( 334 );
$rank = array();
foreach ( $meta as $key => $values ) {
	if ( str_starts_with( (string) $key, 'rank_math' ) ) {
		$rank[ (string) $key ] = isset( $values[0] ) ? substr( (string) $values[0], 0, 80 ) : '';
	}
}
ksort( $rank );
echo "rank_math_334:\n";
foreach ( $rank as $key => $value ) {
	echo "  {$key}={$value}\n";
}

$settings = get_option( 'trans_settings' );
$key      = get_option( 'trans_api_key' );
echo 'model=' . ( is_array( $settings ) ? (string) ( $settings['model'] ?? '' ) : '' ) . PHP_EOL;
echo 'key_shape=' . ( is_array( $key ) ? implode( ',', array_keys( $key ) ) : 'none' ) . PHP_EOL;
echo 'fixtures 334/578/579 exist=' . ( get_post( 334 ) && get_post( 578 ) && get_post( 579 ) ? 'yes' : 'no' ) . PHP_EOL;
