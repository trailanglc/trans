<?php
declare(strict_types=1);
namespace Trans;
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class TermAdmin {
    public static function register(): void {
        add_action( 'admin_post_trans_term_translate', array( self::class, 'handle' ) );
        add_action( 'wp_ajax_trans_term_translate', array( self::class, 'ajax_enqueue' ) );
        add_action( 'wp_ajax_trans_term_poll', array( self::class, 'ajax_poll' ) );
        add_action( 'admin_post_trans_term_assign_vi', array( self::class, 'assign_vi' ) );
        add_action( 'admin_post_trans_term_cancel', array( self::class, 'cancel' ) );
        add_action( 'wp_ajax_trans_term_assist', array( self::class, 'assist' ) );
        add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
        foreach ( array( 'category', 'post_tag', 'block_category', 'block_categories' ) as $tax ) {
            add_action( $tax . '_edit_form_fields', array( self::class, 'edit_fields' ), 20 );
        }
    }

    public static function url( array $extra = array() ): string {
        return QueueAdmin::tab_url( 'terms', $extra );
    }

    public static function enqueue( string $hook ): void {
        if ( ! str_contains( $hook, QueueAdmin::PAGE ) || 'terms' !== QueueAdmin::current_tab() ) { return; }
        wp_enqueue_script( 'trans-term-admin', plugins_url( 'assets/term-admin.js', TRANS_FILE ), array(), (string) filemtime( dirname( TRANS_FILE ) . '/assets/term-admin.js' ), true );
        wp_localize_script( 'trans-term-admin', 'transTerms', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'trans_term_assist' ), 'pollNonce' => wp_create_nonce( 'trans_term_poll' ) ) );
    }

    public static function edit_fields( \WP_Term $term ): void {
        if ( ! TermJobs::ready() || ! TermJobs::allowed( $term->taxonomy, get_current_user_id() ) ) { return; }
        $lang = pll_get_term_language( $term->term_id, 'slug' );
        if ( ! in_array( $lang, array( 'vi', 'en' ), true ) ) { return; }
        $id = 'vi' === $lang ? $term->term_id : (int) pll_get_term( $term->term_id, 'vi' );
        echo '<tr class="form-field"><th>Trans</th><td>';
        echo '<a class="button button-secondary" href="' . esc_url( self::url( array( 'taxonomy' => $term->taxonomy, 'focus' => $id ?: null ) ) ) . '">' . ( $id && 'vi' === $lang ? 'Dịch sang tiếng Anh' : 'Quản lý bản dịch danh mục' ) . '</a>';
        if ( 'en' === $lang && ! $id ) { echo '<p class="description">Chưa liên kết bản Việt. Chọn danh mục Việt và bản Anh này trong trang Trans để sửa đúng ID.</p>'; }
        echo '</td></tr>';
    }

    private static function label( string $code ): string {
        return array(
            'queued' => 'Đã xếp hàng', 'ok' => 'Đã dịch', 'already_queued' => 'Đã có job chờ/chạy',
            'choose_existing_en' => 'Chọn bản Anh hiện có để tránh trùng',
            'translate_parent_first' => 'Cần dịch danh mục cha trước',
            'empty_vi_description_check_language' => 'Nguồn Việt thiếu mô tả; kiểm tra ngôn ngữ',
            'source_or_target_changed' => 'Nguồn/đích đã thay đổi; hãy xếp lại',
            'worker_busy' => 'Đang có tác vụ danh mục khác; thử lại',
            'term_interrupted_review' => 'Lần dịch bị gián đoạn; kiểm tra bản Anh hiện có trước khi xếp lại',
            'direct_interrupted' => 'Dịch trực tiếp chưa bắt đầu; có thể thử lại',
            'term_checkpoint_failed' => 'Chưa lưu được tiến độ; kiểm tra bản Anh hiện có',
            'queue_full' => 'Hàng chờ đã đầy', 'provider_not_ready_or_changed' => 'Cấu hình API chưa sẵn sàng hoặc đã thay đổi',
        )[$code] ?? $code;
    }

    /** Queue and direct form share the same validation and enqueue implementation. */
    private static function request( array $input, bool $direct ): array {
        $taxonomy = sanitize_key( wp_unslash( $input['taxonomy'] ?? '' ) );
        if ( ! TermJobs::ready() ) {
            return array( 'error' => 'Trans/Polylang chưa sẵn sàng.' );
        }
        if ( ! TermJobs::allowed( $taxonomy, get_current_user_id() ) ) {
            return array( 'error' => 'Không có quyền.' );
        }
        $single = absint( $input['single'] ?? 0 );
        $ids = $single ? array( $single ) : array_slice( array_unique( array_filter( array_map( 'absint', (array) ( $input['ids'] ?? array() ) ) ) ), 0, 200 );
        if ( ! $ids || ( $direct && count( $ids ) !== 1 ) ) {
            return array( 'error' => 'Chọn mục cần dịch (dịch trực tiếp chỉ một mục).' );
        }
        $targets = (array) ( $input['targets'] ?? array() );
        $results = array();
        foreach ( $ids as $id ) {
            $fresh = ! empty( $input['fresh'] ) && $single > 0;
            $one = TermJobs::enqueue( $id, $taxonomy, get_current_user_id(), absint( $targets[$id] ?? 0 ), $fresh, $direct );
            $results[] = array( 'source_id' => $id, 'job_id' => $one['id'], 'code' => $one['code'], 'message' => self::label( $one['code'] ) );
        }
        return array( 'taxonomy' => $taxonomy, 'single' => $single, 'results' => $results );
    }

    public static function handle(): void {
        check_admin_referer( 'trans_term_translate' );
        $direct = 'direct' === ( $_POST['command'] ?? '' );
        $result = self::request( $_POST, $direct );
        if ( isset( $result['error'] ) ) { wp_die( esc_html( $result['error'] ) ); }
        $messages = array_map( static fn( $r ) => '#' . $r['source_id'] . ': ' . $r['message'], $result['results'] );
        set_transient( 'trans_term_notice_' . get_current_user_id(), $messages, 120 );
        wp_safe_redirect( self::url( array( 'taxonomy' => $result['taxonomy'], 'focus' => $result['single'] ?: null ) ) ); exit;
    }

    public static function ajax_enqueue(): void {
        check_ajax_referer( 'trans_term_translate' );
        // Never call the translation provider from this enqueue endpoint.
        $result = self::request( $_POST, false );
        if ( isset( $result['error'] ) ) {
            wp_send_json_error( array( 'message' => $result['error'] ), 400 );
        }
        wp_send_json_success( $result );
    }

    private static function snapshot( string $tax ): array {
        global $wpdb;
        $table = Schema::term_jobs_table();
        $jobs = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE taxonomy=%s ORDER BY id DESC LIMIT 50", $tax ), ARRAY_A );
        $active = $wpdb->get_results( "SELECT source_id,taxonomy,status FROM {$table} WHERE status IN ('pending','direct_pending','running','mapping')", ARRAY_A );
        $paused = Queue::paused();
        $statuses = array();
        foreach ( (array) $active as $job ) {
            if ( $tax === $job['taxonomy'] ) { $statuses[(int) $job['source_id']] = $job['status']; }
        }
        return array(
            'history' => self::history_html( $tax, (array) $jobs ),
            'count' => count( (array) $active ),
            'paused' => $paused,
            'active' => (object) $statuses,
        );
    }

    private static function summary( int $count, bool $paused ): string {
        return ( $paused ? 'Worker đang tạm dừng. Có thể dịch trực tiếp từng mục.' : 'Worker đã bật.' )
            . ' · ' . $count . ' job đang chờ/chạy. Bản Anh của danh mục có hiệu lực ngay sau khi lưu.';
    }

    public static function ajax_poll(): void {
        check_ajax_referer( 'trans_term_poll', 'nonce' );
        $tax = sanitize_key( wp_unslash( $_POST['taxonomy'] ?? '' ) );
        if ( ! TermJobs::ready() || ! TermJobs::allowed( $tax, get_current_user_id() ) ) {
            wp_send_json_error( array( 'message' => 'Không có quyền hoặc hệ thống chưa sẵn sàng.' ), 403 );
        }
        $snapshot = self::snapshot( $tax );
        $snapshot['summary'] = self::summary( $snapshot['count'], $snapshot['paused'] );
        $snapshot['links'] = array();
        // Restrict lookups to displayed rows so updating the history never scans all terms.
        $ids = array_slice( array_unique( array_filter( array_map( 'absint', (array) ( $_POST['sources'] ?? array() ) ) ) ), 0, 30 );
        foreach ( $ids as $id ) {
            $source = TermJobs::term( $id, $tax, 'vi' );
            if ( ! $source ) { continue; }
            $target = TermJobs::linked( $id, $tax );
            if ( ! $target || ! ( $en = TermJobs::term( $target, $tax, 'en' ) ) ) { continue; }
            $snapshot['links'][] = array(
                'source_id' => $id, 'id' => $target, 'name' => $en->name,
                'url' => esc_url_raw( get_edit_term_link( $target, $tax ) ),
                'description' => sprintf( 'VI: %d ký tự · EN: %d ký tự', mb_strlen( $source->description ), mb_strlen( $en->description ) ),
                'translated' => (bool) get_term_meta( $target, '_trans_term_source_hash', true ),
                'blocked' => '' === trim( $source->description ) && '' !== trim( $en->description ),
            );
        }
        // Only return the history markup on a change. No full-page render, no worker execution.
        $snapshot['revision'] = hash( 'sha256', $snapshot['history'] );
        if ( hash_equals( $snapshot['revision'], (string) ( $_POST['revision'] ?? '' ) ) ) {
            unset( $snapshot['history'] );
        }
        wp_send_json_success( $snapshot );
    }

    public static function assign_vi(): void {
        check_admin_referer( 'trans_term_assign_vi' );
        $tax = sanitize_key( wp_unslash( $_POST['taxonomy'] ?? '' ) );
        $id = absint( $_POST['term_id'] ?? 0 );
        if ( ! TermJobs::ready() || ! TermJobs::allowed( $tax, get_current_user_id() ) ) { wp_die( 'Không có quyền.' ); }
        $term = get_term( $id, $tax );
        if ( ! $term instanceof \WP_Term || pll_get_term_language( $id, 'slug' ) ) { wp_die( 'Danh mục đã có ngôn ngữ hoặc không tồn tại.' ); }
        pll_set_term_language( $id, 'vi' );
        if ( pll_get_term_language( $id, 'slug' ) !== 'vi' ) { wp_die( 'Không lưu được ngôn ngữ.' ); }
        wp_safe_redirect( self::url( array( 'taxonomy' => $tax, 'focus' => $id ) ) ); exit;
    }

    public static function cancel(): void {
        global $wpdb;
        check_admin_referer( 'trans_term_cancel' );
        $id = absint( $_POST['job'] ?? 0 );
        $table = Schema::term_jobs_table();
        $job = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d", $id ), ARRAY_A );
        if ( ! $job || ! TermJobs::allowed( $job['taxonomy'], get_current_user_id() ) ) { wp_die( 'Không có quyền.' ); }
        $wpdb->update( $table, array( 'status' => 'cancelled', 'active_source' => null, 'code' => 'cancelled', 'updated_at' => Jobs::now() ), array( 'id' => $id, 'status' => 'pending' ) );
        wp_safe_redirect( self::url( array( 'taxonomy' => $job['taxonomy'] ) ) ); exit;
    }

    public static function assist(): void {
        check_ajax_referer( 'trans_term_assist', 'nonce' );
        if ( ! current_user_can( 'manage_categories' ) ) { wp_send_json_error( null, 403 ); }
        ignore_user_abort( true );
        TermJobs::run();
        wp_send_json_success();
    }

    public static function render(): void {
        global $wpdb;
        if ( ! TermJobs::ready() ) { echo '<p>Chưa sẵn sàng (schema/Polylang).</p>'; return; }
        $tax = sanitize_key( wp_unslash( $_GET['taxonomy'] ?? 'category' ) );
        $types = array_filter( array( 'category' => 'Danh mục', 'post_tag' => 'Thẻ', 'block_category' => 'Danh mục UX Block', 'block_categories' => 'Danh mục UX Block' ), static fn( $t ) => TermJobs::allowed( $t, get_current_user_id() ), ARRAY_FILTER_USE_KEY );
        if ( ! isset( $types[$tax] ) ) { echo '<p>Không có quyền hoặc taxonomy chưa hỗ trợ đa ngôn ngữ.</p>'; return; }
        $notice = get_transient( 'trans_term_notice_' . get_current_user_id() );
        if ( $notice ) {
            delete_transient( 'trans_term_notice_' . get_current_user_id() );
            echo '<div class="notice notice-info"><p>' . esc_html( implode( ' · ', $notice ) ) . '</p></div>';
        }
        $filter = sanitize_key( wp_unslash( $_GET['filter'] ?? 'all' ) );
        $search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
        $focus = absint( $_GET['focus'] ?? 0 );
        $page = max( 1, absint( $_GET['paged'] ?? 1 ) );
        // Server-side pagination. Missing/repair filter is applied to current page, not an expensive full-site scan.
        $args = array( 'taxonomy' => $tax, 'lang' => 'vi', 'hide_empty' => false, 'number' => 31, 'offset' => ( $page - 1 ) * 30, 'search' => $search );
        if ( $focus ) { $args['include'] = array( $focus ); $args['offset'] = 0; }
        $terms = get_terms( $args );
        $terms = is_array( $terms ) ? $terms : array();
        $english = get_terms( array( 'taxonomy' => $tax, 'lang' => 'en', 'hide_empty' => false, 'number' => 200 ) );
        $english = is_array( $english ) ? $english : array();
        $orphans = array_filter( $english, static fn( $t ) => pll_get_term_language( $t->term_id, 'slug' ) === 'en' && ! pll_get_term( $t->term_id, 'vi' ) );
        $snapshot = self::snapshot( $tax );
        echo '<p data-term-summary>' . esc_html( self::summary( $snapshot['count'], $snapshot['paused'] ) ) . '</p>';
        echo '<div data-term-notice role="status" aria-live="polite" hidden></div>';
        echo '<form method="get"><input type="hidden" name="page" value="trans-queue"><input type="hidden" name="tab" value="terms"><select name="taxonomy">';
        foreach ( $types as $key => $label ) { echo '<option value="' . esc_attr( $key ) . '" ' . selected( $tax, $key, false ) . '>' . esc_html( $label ) . '</option>'; }
        echo '</select> <input name="s" placeholder="Tìm danh mục Việt" value="' . esc_attr( $search ) . '"> <select name="filter"><option value="all">Tất cả</option><option value="missing" ' . selected( $filter, 'missing', false ) . '>Chưa liên kết (trang này)</option></select> <button class="button">Lọc</button> <a class="button" href="' . esc_url( self::url( array( 'taxonomy' => $tax ) ) ) . '">Làm mới</a></form>';
        echo '<p class="description">Danh mục đã liên kết có thể dịch lại. Nếu bản Anh đã bị tạo sai và chưa liên kết, hãy chọn đúng bản Anh hiện có trước khi dịch. Slug của bản Anh hiện có được giữ nguyên.</p>';
        echo '<form data-term-queue method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="trans_term_translate"><input type="hidden" name="taxonomy" value="' . esc_attr( $tax ) . '">';
        wp_nonce_field( 'trans_term_translate' );
        echo '<table class="widefat striped"><thead><tr><th style="width:32px"><input type="checkbox" data-term-all aria-label="Chọn trang này"></th><th>Nguồn VI</th><th>Bản Anh / liên kết</th><th>Mô tả</th><th>Thao tác</th></tr></thead><tbody>';
        foreach ( array_slice( $terms, 0, 30 ) as $term ) {
            $id = (int) $term->term_id;
            if ( pll_get_term_language( $id, 'slug' ) !== 'vi' ) { continue; }
            $en = TermJobs::linked( $id, $tax );
            if ( 'missing' === $filter && $en ) { continue; }
            $target = $en ? get_term( $en, $tax ) : null;
            $candidate = TermJobs::candidates( $term );
            $blocked = $target instanceof \WP_Term && '' === trim( $term->description ) && '' !== trim( $target->description );
            $status = $target instanceof \WP_Term ? ( $blocked ? 'VI thiếu mô tả — kiểm tra lại ngôn ngữ nguồn' : ( '' !== $term->description && $target->description === $term->description ? 'Mô tả trùng nguồn — cần dịch' : ( get_term_meta( $en, '_trans_term_source_hash', true ) ? 'Đã dịch bằng Trans' : 'Đã liên kết · chưa xác minh nội dung' ) ) ) : 'Chưa liên kết';
            echo '<tr data-term-source="' . $id . '"><td><input type="checkbox" name="ids[]" value="' . $id . '"' . disabled( $blocked, true, false ) . '></td><td><a href="' . esc_url( get_edit_term_link( $id, $tax ) ) . '">' . esc_html( $term->name ) . '</a><div class="description">#' . $id . ' · ' . esc_html( $term->slug ) . '</div></td><td data-term-target> ';
            if ( $target instanceof \WP_Term ) {
                echo '<a href="' . esc_url( get_edit_term_link( $en, $tax ) ) . '">' . esc_html( $target->name ) . '</a> #' . $en . '<div class="description">' . esc_html( $status ) . '</div>';
            } else {
                echo '<select name="targets[' . $id . ']"><option value="0">Tạo bản Anh mới</option>';
                foreach ( $orphans as $o ) {
                    $hint = in_array( $o->term_id, array_column( $candidate, 'term_id' ), true ) ? ' (có thể là bản cũ)' : '';
                    echo '<option value="' . (int) $o->term_id . '">' . esc_html( $o->name . ' #' . $o->term_id . $hint ) . '</option>';
                }
                echo '</select>';
                if ( $candidate ) { echo '<div class="description">Có bản Anh khả nghi; cần chọn thủ công.</div>'; }
            }
            echo '</td><td data-term-description>' . esc_html( sprintf( 'VI: %d ký tự · EN: %d ký tự', mb_strlen( $term->description ), $target instanceof \WP_Term ? mb_strlen( $target->description ) : 0 ) ) . '</td><td>';
            // Separate per-row form submits through the same bulk form, without nesting forms.
            if ( $blocked ) { echo '<span class="description">Kiểm tra bản Việt trước</span></td></tr>'; continue; }
            echo '<button type="submit" name="single" value="' . $id . '" class="button" data-term-enqueue>' . ( $en ? 'Xếp dịch lại' : 'Xếp dịch' ) . '</button> <button type="button" class="button" data-term-direct="' . $id . '">Dịch ngay</button><span data-term-row-status></span></td></tr>';
        }
        echo '</tbody></table><p><label><input type="checkbox" name="fresh" value="1"> Bỏ cache khi dịch từng mục</label></p><input type="hidden" name="command" value="queue"><p><button class="button button-primary" data-term-bulk>Xếp mục đã chọn vào hàng đợi</button></p></form>';
        if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( self::url( array( 'taxonomy' => $tax, 'filter' => $filter, 's' => $search, 'paged' => $page - 1 ) ) ) . '">Trang trước</a> '; }
        if ( count( $terms ) > 30 ) { echo '<a class="button" href="' . esc_url( self::url( array( 'taxonomy' => $tax, 'filter' => $filter, 's' => $search, 'paged' => $page + 1 ) ) ) . '">Trang sau</a>'; }
        if ( $orphans ) {
            echo '<h2>Bản Anh chưa liên kết với tiếng Việt</h2><p class="description">Kiểm tra ngôn ngữ và nội dung gốc trong Polylang trước khi chọn ghép; không tự động đổi ngôn ngữ.</p><table class="widefat striped"><thead><tr><th>Danh mục EN</th><th>Slug</th><th>Mô tả</th></tr></thead><tbody>';
            foreach ( $orphans as $o ) {
                echo '<tr><td><a href="' . esc_url( get_edit_term_link( $o->term_id, $tax ) ) . '">' . esc_html( $o->name ) . '</a> #' . (int) $o->term_id . '</td><td>' . esc_html( $o->slug ) . '</td><td>' . mb_strlen( $o->description ) . ' ký tự</td></tr>';
            }
            echo '</tbody></table>';
        }
        $unassigned = get_terms( array( 'taxonomy' => $tax, 'lang' => '', 'hide_empty' => false, 'number' => 200 ) );
        $unassigned = array_filter( is_array( $unassigned ) ? $unassigned : array(), static fn( $t ) => ! pll_get_term_language( $t->term_id, 'slug' ) );
        if ( $unassigned ) {
            echo '<h2>Danh mục chưa gán ngôn ngữ</h2><p class="description">Nếu đây là nội dung Việt gốc, xác nhận gán tiếng Việt để tiếp tục dịch hoặc ghép với bản Anh đã có. Giữ nguyên ID, slug và nội dung.</p><table class="widefat striped"><thead><tr><th>Danh mục</th><th>Slug</th><th>Mô tả</th><th>Thao tác</th></tr></thead><tbody>';
            foreach ( $unassigned as $t ) {
                echo '<tr><td><a href="' . esc_url( get_edit_term_link( $t->term_id, $tax ) ) . '">' . esc_html( $t->name ) . '</a> #' . (int) $t->term_id . '</td><td>' . esc_html( $t->slug ) . '</td><td>' . mb_strlen( $t->description ) . ' ký tự</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="trans_term_assign_vi"><input type="hidden" name="taxonomy" value="' . esc_attr( $tax ) . '"><input type="hidden" name="term_id" value="' . (int) $t->term_id . '">';
                wp_nonce_field( 'trans_term_assign_vi' );
                echo '<button type="submit" class="button" data-assign-vi>Gán tiếng Việt</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '<h2>Lịch sử dịch danh mục &amp; thẻ</h2>';
        echo $snapshot['history'];
        echo '<div data-term-active="' . ( ! $snapshot['paused'] && $snapshot['count'] ? '1' : '0' ) . '" data-term-count="' . $snapshot['count'] . '" data-term-paused="' . ( $snapshot['paused'] ? '1' : '0' ) . '" data-term-revision="' . esc_attr( hash( 'sha256', $snapshot['history'] ) ) . '" data-term-sources="' . esc_attr( wp_json_encode( $snapshot['active'] ) ) . '"></div>';
    }

    private static function history_html( string $tax, array $jobs ): string {
        ob_start();
        echo '<table id="trans-term-history" class="widefat striped"><thead><tr><th>Job</th><th>Nguồn</th><th>Bản Anh</th><th>Trạng thái</th><th>Cập nhật (UTC)</th><th>Nhật ký</th></tr></thead><tbody>';
        foreach ( $jobs as $job ) {
            $source = get_term( (int) $job['source_id'], $tax );
            $status = (string) $job['status'];
            $label = array( 'pending'=>'Đang chờ','direct_pending'=>'Đang chuẩn bị dịch trực tiếp','running'=>'Đang dịch','mapping'=>'Đang gắn danh mục','completed'=>'Đã dịch','failed'=>'Thất bại','cancelled'=>'Đã hủy' )[$status] ?? $status;
            $style = in_array( $status, array( 'mapping', 'direct_pending' ), true ) ? 'running' : sanitize_html_class( $status );
            echo '<tr data-term-job="' . (int) $job['id'] . '"><td>#' . (int) $job['id'] . '</td><td>' . esc_html( $source instanceof \WP_Term ? $source->name : '#' . $job['source_id'] ) . '</td><td>' . (int) $job['target_id'] . '</td><td><span class="trans-queue-badge is-' . esc_attr( $style ) . '">' . esc_html( $label ) . '</span></td><td>' . esc_html( $job['updated_at'] ) . '</td><td>';
            echo '<details><summary>' . esc_html( self::label( $job['code'] ?: 'Chi tiết' ) ) . '</summary><pre style="max-width:420px;white-space:pre-wrap">' . esc_html( $job['details'] ) . '</pre></details>';
            if ( 'pending' === $status ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="trans_term_cancel"><input type="hidden" name="job" value="' . (int) $job['id'] . '">';
                wp_nonce_field( 'trans_term_cancel' ); echo '<button class="button">Hủy</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        return (string) ob_get_clean();
    }
}
