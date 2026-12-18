<?php
/**
 * GitHub Releases integration. No credentials or translation data sent.
 * @package Trans
 */
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Updater {
    public const REPO = 'https://github.com/trailanglc/trans';
    public const API = 'https://api.github.com/repos/trailanglc/trans/releases?per_page=30';
    public const OPTION = 'trans_update_channel';
    public const CACHE = 'trans_github_releases_v1';
    public const ASSET = 'Trans.zip';

    public static function register(): void {
        add_filter( 'update_plugins_github.com', array( self::class, 'update' ), 10, 3 );
        add_filter( 'plugins_api', array( self::class, 'details' ), 10, 3 );
        add_filter( 'upgrader_pre_download', array( self::class, 'download' ), 10, 4 );
        add_filter( 'auto_update_plugin', array( self::class, 'auto_update' ), 10, 2 );
        add_filter( 'plugin_auto_update_setting_html', array( self::class, 'auto_update_label' ), 10, 2 );
        add_action( 'admin_post_trans_update_check', array( self::class, 'handle_check' ) );
    }

    private static function supported(): bool {
        return ! is_multisite() && 'Trans/trans.php' === plugin_basename( TRANS_FILE );
    }

    public static function channel(): string {
        return 'staging' === get_option( self::OPTION ) ? 'staging' : 'production';
    }

    /** Select only final releases or explicit RCs, plus a matching immutable asset digest. */
    public static function select( array $releases, string $channel ): ?array {
        $best = null;
        foreach ( $releases as $release ) {
            if ( ! is_array( $release ) || false !== ( $release['draft'] ?? null ) ) { continue; }
            $tag = $release['tag_name'] ?? '';
            if ( ! is_string( $tag ) || ! preg_match( '/^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-rc\.([1-9][0-9]*))?$/D', $tag, $parts ) ) { continue; }
            $rc = isset( $parts[4] );
            if ( $rc !== ( $release['prerelease'] ?? null ) || ( $rc && 'staging' !== $channel ) ) { continue; }
            $version = substr( $tag, 1 );
            $url = self::REPO . '/releases/download/' . $tag . '/' . self::ASSET;
            $assets = $release['assets'] ?? null;
            if ( ! is_array( $assets ) ) { continue; }
            foreach ( $assets as $asset ) {
                if ( ! is_array( $asset ) || self::ASSET !== ( $asset['name'] ?? null ) || 'uploaded' !== ( $asset['state'] ?? null ) || $url !== ( $asset['browser_download_url'] ?? null ) ) { continue; }
                $digest = $asset['digest'] ?? '';
                $size = $asset['size'] ?? 0;
                if ( ! is_string( $digest ) || ! preg_match( '/^sha256:([a-f0-9]{64})$/D', $digest, $hash ) || ! is_int( $size ) || $size < 1 || $size > 50 * 1024 * 1024 ) { continue; }
                if ( null === $best || version_compare( $version, $best['version'], '>' ) ) {
                    $best = array(
                        'version' => $version, 'package' => $url, 'sha256' => $hash[1], 'size' => $size,
                        'url' => self::REPO . '/releases/tag/' . $tag,
                        'notes' => is_string( $release['body'] ?? null ) ? substr( $release['body'], 0, 12000 ) : '',
                    );
                }
            }
        }
        return $best;
    }

    /** Cache success (including empty releases) for 12h; failures back off 15 min. */
    private static function catalog( bool $force = false ): array {
        $cached = get_site_transient( self::CACHE );
        if ( ! $force && is_array( $cached ) ) { return $cached; }
        $response = wp_safe_remote_get( self::API, array(
            'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 1024 * 1024,
            'headers' => array( 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'Trans-WordPress-Updater' ),
        ) );
        $data = is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
        $ok = is_array( $data ) && array_is_list( $data );
        $result = array( 'ok' => $ok, 'checked' => time(), 'production' => $ok ? self::select( $data, 'production' ) : null, 'staging' => $ok ? self::select( $data, 'staging' ) : null );
        set_site_transient( self::CACHE, $result, $ok ? 12 * HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );
        return $result;
    }

    public static function update( $update, array $plugin_data, string $plugin_file ) {
        if ( plugin_basename( TRANS_FILE ) !== $plugin_file ) { return $update; }
        if ( ! self::supported() ) { return false; }
        $release = self::catalog()[ self::channel() ] ?? null;
        if ( ! is_array( $release ) || ! version_compare( $release['version'], TRANS_VERSION, '>' ) ) { return false; }
        return array(
            'id' => self::REPO, 'slug' => 'Trans', 'version' => $release['version'],
            'url' => $release['url'], 'package' => $release['package'], 'requires' => '6.8',
            'requires_php' => '8.3', 'autoupdate' => false,
        );
    }

    public static function details( $result, string $action, $args ) {
        if ( 'plugin_information' !== $action || 'Trans' !== ( $args->slug ?? '' ) || ! self::supported() ) { return $result; }
        $release = self::catalog()[ self::channel() ] ?? null;
        if ( ! is_array( $release ) ) { return $result; }
        $info = (object) array(
            'name' => 'Trans', 'slug' => 'Trans', 'version' => $release['version'],
            'author' => 'Thạch Thần Thánh', 'homepage' => self::REPO,
            'requires' => '6.8', 'requires_php' => '8.3',
            'sections' => array( 'description' => esc_html__( 'Dịch nội dung WordPress với Polylang và AI.', 'trans' ), 'changelog' => nl2br( esc_html( $release['notes'] ) ) ),
        );
        if ( version_compare( $release['version'], TRANS_VERSION, '>' ) ) { $info->download_link = $release['package']; }
        return $info;
    }

    /** First rollout is deliberately manual; background installs never interrupt a worker. */
    public static function auto_update( $update, $item ) {
        return plugin_basename( TRANS_FILE ) === ( $item->plugin ?? '' ) ? false : $update;
    }

    public static function auto_update_label( string $html, string $plugin_file ): string {
        return plugin_basename( TRANS_FILE ) === $plugin_file ? esc_html__( 'Cập nhật thủ công (bảo trì worker)', 'trans' ) : $html;
    }

    /** Refuse upgrades until the operator has paused workers and drained active jobs. */
    private static function maintenance_ready(): bool {
        global $wpdb;
        if ( ! Queue::paused() ) { return false; }
        $running = Queue::query_running_count();
        if ( ! $running['ok'] || 0 !== (int) $running['count'] ) { return false; }
        $table = Schema::term_jobs_table();
        $count = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ('running','mapping','direct_pending')" );
        return null !== $count && '' === (string) $wpdb->last_error && 0 === (int) $count;
    }

    /** Verify the bytes BEFORE WordPress unpacks or replaces a plugin directory. */
    public static function download( $reply, string $package, $upgrader, array $extra ) {
        $ours = plugin_basename( TRANS_FILE ) === ( $extra['plugin'] ?? '' );
        $github = str_starts_with( $package, self::REPO . '/releases/download/' );
        if ( ! $ours && ! $github ) { return $reply; }
        // Local ZIP replacements remain a separate administrator-controlled workflow.
        if ( ! $github && ! preg_match( '~^https?://~i', $package ) ) { return $reply; }
        if ( ! self::supported() || ! $github || false !== $reply ) {
            return new \WP_Error( 'trans_update_source', __( 'Nguồn cập nhật Trans không hợp lệ.', 'trans' ) );
        }
        $release = self::catalog()[ self::channel() ] ?? null;
        if ( ! is_array( $release ) || $package !== $release['package'] || ! version_compare( $release['version'], TRANS_VERSION, '>' ) ) {
            return new \WP_Error( 'trans_update_stale', __( 'Bản cập nhật đã thay đổi hoặc thiếu SHA-256. Kiểm tra lại trong Cài đặt > Trans.', 'trans' ) );
        }
        if ( ! self::maintenance_ready() ) {
            return new \WP_Error( 'trans_update_busy', __( 'Tạm dừng worker, dừng runner CLI và chờ mọi tác vụ dịch đang chạy hoàn tất trước khi cập nhật Trans.', 'trans' ) );
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $file = download_url( $package, 90 );
        if ( is_wp_error( $file ) ) { return $file; }
        if ( ! self::matches_file( $file, $release ) || ! self::maintenance_ready() ) {
            @unlink( $file );
            return new \WP_Error( 'trans_update_integrity', __( 'Gói tải về không đúng SHA-256/kích thước hoặc đã phát sinh job đang chạy. Chưa cài đặt.', 'trans' ) );
        }
        return $file;
    }

    public static function matches_file( string $file, array $release ): bool {
        return is_file( $file ) && filesize( $file ) === $release['size'] && hash_equals( $release['sha256'], (string) hash_file( 'sha256', $file ) );
    }

    public static function handle_check(): void {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'update_plugins' ) || ! self::supported() ) { wp_die( esc_html__( 'Không có quyền cập nhật Trans.', 'trans' ), '', array( 'response' => 403 ) ); }
        check_admin_referer( 'trans_update_check' );
        $channel = $_POST['channel'] ?? '';
        if ( ! is_string( $channel ) || ! in_array( $channel, array( 'production', 'staging' ), true ) ) { wp_die( esc_html__( 'Kênh cập nhật không hợp lệ.', 'trans' ) ); }
        update_option( self::OPTION, $channel, false );
        // No network on ordinary Settings page renders; only explicit or core checks.
        self::catalog( true );
        delete_site_transient( 'update_plugins' );
        wp_update_plugins();
        wp_safe_redirect( admin_url( 'options-general.php?page=trans#trans-updates' ) );
        exit;
    }

    public static function render(): void {
        echo '<section class="trans-card" id="trans-updates"><h2>' . esc_html__( 'Cập nhật Trans', 'trans' ) . '</h2>';
        echo '<p>' . esc_html( sprintf( __( 'Phiên bản hiện tại: %s', 'trans' ), TRANS_VERSION ) ) . '</p>';
        if ( ! self::supported() ) {
            echo '<p class="description">' . esc_html__( 'Updater chỉ hỗ trợ site đơn và thư mục plugin Trans chuẩn. Hãy nâng cấp ZIP thủ công.', 'trans' ) . '</p></section>';
            return;
        }
        $cached = get_site_transient( self::CACHE );
        $release = is_array( $cached ) ? ( $cached[ self::channel() ] ?? null ) : null;
        if ( is_array( $cached ) ) {
            $message = ! $cached['ok'] ? __( 'Không kiểm tra được GitHub. Thử lại sau.', 'trans' ) : ( is_array( $release ) && version_compare( $release['version'], TRANS_VERSION, '>' ) ? sprintf( __( 'Có bản mới: %s', 'trans' ), $release['version'] ) : __( 'Chưa có bản mới hợp lệ trong kênh này.', 'trans' ) );
            echo '<p role="status">' . esc_html( $message ) . '</p><p class="description">' . esc_html( wp_date( 'Y-m-d H:i:s', (int) $cached['checked'] ) ) . '</p>';
        }
        if ( current_user_can( 'update_plugins' ) ) {
            echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post"><input type="hidden" name="action" value="trans_update_check">';
            wp_nonce_field( 'trans_update_check' );
            echo '<label for="trans-update-channel">' . esc_html__( 'Kênh phát hành', 'trans' ) . '</label> <select id="trans-update-channel" name="channel">';
            echo '<option value="production"' . selected( self::channel(), 'production', false ) . '>Production</option><option value="staging"' . selected( self::channel(), 'staging', false ) . '>Staging</option></select>';
            echo '<p><button class="button">' . esc_html__( 'Lưu kênh và kiểm tra', 'trans' ) . '</button></p></form>';
            echo '<p><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Mở trang Plugins để cập nhật', 'trans' ) . '</a></p>';
        }
        echo '<p class="description">' . esc_html__( 'Kiểm tra tự động qua lịch WordPress; không tự cài. Sao lưu, dừng worker/CLI và không dịch thủ công trong thời gian nâng cấp.', 'trans' ) . '</p>';
        echo '<p><a href="' . esc_url( self::REPO . '/releases' ) . '" target="_blank" rel="noopener noreferrer">GitHub Releases</a></p></section>';
    }
}
