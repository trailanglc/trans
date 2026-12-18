<?php
/** Verify the shared admin documentation link without HTTP or WordPress. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
function esc_url( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html__( string $value, string $domain ): string { return htmlspecialchars( $value, ENT_QUOTES ); }
function current_user_can( string $cap ): bool { return false; }
require __DIR__ . '/../includes/Plugin.php';

$expected = 'https://github.com/trailanglc/trans/wiki/Tài-Liệu-Hướng-Dẫn-Cài-Đặt-Và-Sử-Dụng';
if ( rawurldecode( \Trans\Plugin::DOCS_URL ) !== $expected ) {
	throw new RuntimeException( 'Wrong documentation URL' );
}
$plain = \Trans\Plugin::documentation_link();
$heading = \Trans\Plugin::documentation_link( true );
if ( ! str_contains( $plain, 'href="' . \Trans\Plugin::DOCS_URL . '"' ) || ! str_contains( $plain, 'target="_blank" rel="noopener noreferrer"' ) || ! str_contains( $heading, 'class="page-title-action"' ) || \Trans\Plugin::plugin_action_links( array( 'native' ) ) !== array( $plain, 'native' ) ) {
	throw new RuntimeException( 'Invalid documentation link markup' );
}
echo "OK: documentation URL and admin link markup\n";
