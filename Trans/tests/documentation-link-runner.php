<?php
/** Verify the shared admin documentation link without HTTP or WordPress. */
declare(strict_types=1);
if ( PHP_SAPI !== 'cli' ) { exit; }
define( 'ABSPATH', __DIR__ );
define( 'TRANS_FILE', '/plugins/Trans/trans.php' );
function plugin_basename( string $file ): string { return 'Trans/trans.php'; }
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
if ( ! str_contains( $plain, 'href="' . \Trans\Plugin::DOCS_URL . '"' ) || ! str_contains( $plain, 'target="_blank" rel="noopener noreferrer"' ) || ! str_contains( $plain, '>Tài liệu</a>' ) || ! str_contains( $heading, 'class="page-title-action"' ) ) {
	throw new RuntimeException( 'Invalid documentation link markup' );
}
if ( \Trans\Plugin::plugin_action_links( array( 'native' ) ) !== array( 'native' ) || \Trans\Plugin::plugin_row_meta( array( 'native' ), 'Trans/trans.php' ) !== array( 'native', $plain ) || \Trans\Plugin::plugin_row_meta( array( 'native' ), 'other/plugin.php' ) !== array( 'native' ) ) {
	throw new RuntimeException( 'Documentation must appear only in Trans plugin description metadata' );
}
echo "OK: documentation URL and admin link markup\n";
