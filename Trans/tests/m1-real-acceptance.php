<?php
/**
 * Nghiệm thu M1 bằng provider thật: tạo fixture Classic, enqueue, chạy worker, báo cáo.
 * Không in API key. Giữ bài 334 và cặp 578↔579.
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit( 1 );
}

$keep = array( 334, 578, 579, 97 );
foreach ( $keep as $id ) {
	if ( ! get_post( $id ) ) {
		echo "missing_required={$id}\n";
		exit( 1 );
	}
}

$block = \Trans\Credentials::sending_block();
if ( null !== $block ) {
	echo 'blocked=' . $block['code'] . ' message=' . $block['message'] . "\n";
	exit( 1 );
}

$content = <<<'HTML'
<!-- TOC -->
<ul>
<li><a href="#xả-kèo-là-gì">Xả kèo là gì?</a></li>
<li><a href="#cách-xả-kèo-an-toàn">Cách xả kèo an toàn</a></li>
<li><a href="#checklist-58win">Checklist 58WIN</a></li>
</ul>
<p>Bài hướng dẫn <strong>cách xả kèo</strong> giúp người chơi mới hiểu khi nào nên <strong>xả kèo</strong> để giữ lợi thế.</p>
<h2 id="xả-kèo-là-gì">Xả kèo là gì?</h2>
<p>Trong cá cược, <a href="http://localhost:8080/cach-xa-keo/">cách xả kèo</a> nghĩa là chốt một phần hoặc toàn bộ vị thế trước khi trận kết thúc.</p>
<p><img class="alignnone size-medium" src="http://localhost:8080/wp-content/uploads/2024/01/sample.jpg" alt="Minh họa xả kèo" width="300" height="200" /></p>
<h2 id="cách-xả-kèo-an-toàn">Cách xả kèo an toàn</h2>
<p>Hãy ghi lại tỷ lệ, mức stake và thời điểm. Không đổi chiến lược giữa chừng chỉ vì cảm xúc.</p>
<h3 id="checklist-58win">Checklist 58WIN</h3>
<p>Thương hiệu 58WIN giữ nguyên. Mục tiêu là hedge the bet đúng lúc, không đuổi lỗ.</p>
<script type="application/ld+json">{"@context":"https://schema.org","@type":"Article","name":"Cách xả kèo"}</script>
HTML;

$source_id = wp_insert_post(
	array(
		'post_type'    => 'post',
		'post_status'  => 'publish',
		'post_title'   => 'Cách xả kèo chuẩn tại 58WIN cho người mới',
		'post_excerpt' => 'Tóm tắt cách xả kèo và giữ vốn tại 58WIN.',
		'post_content' => $content,
		'post_name'    => 'trans-m1-real-cach-xa-keo',
	),
	true
);
if ( is_wp_error( $source_id ) ) {
	echo 'insert_failed=' . $source_id->get_error_message() . "\n";
	exit( 1 );
}
$source_id = (int) $source_id;
if ( function_exists( 'pll_set_post_language' ) ) {
	pll_set_post_language( $source_id, 'vi' );
}

$admin = get_user_by( 'login', 'admin' );
$user_id = $admin instanceof WP_User ? (int) $admin->ID : 1;
$result = \Trans\Enqueue::attempt( $source_id, $user_id );
echo 'enqueue_code=' . $result['code'] . "\n";
echo 'job_id=' . $result['job_id'] . "\n";
if ( 'queued' !== $result['code'] && 'in_progress' !== $result['code'] ) {
	echo 'enqueue_message=' . $result['message'] . "\n";
	exit( 1 );
}

$worked = \Trans\Worker::run( 1 );
echo 'worker=' . wp_json_encode( $worked ) . "\n";
$job = \Trans\Jobs::job( (int) $result['job_id'] );
$target = is_array( $job ) ? \Trans\Jobs::target( (int) $job['target_row_id'] ) : null;
$draft_id = is_array( $target ) ? (int) ( $target['target_id'] ?? 0 ) : 0;
$draft = $draft_id > 0 ? get_post( $draft_id ) : null;

echo 'source_id=' . $source_id . "\n";
echo 'draft_id=' . $draft_id . "\n";
echo 'job_status=' . ( is_array( $job ) ? (string) $job['status'] : '' ) . "\n";
echo 'result_code=' . ( is_array( $job ) ? (string) $job['result_code'] : '' ) . "\n";
echo 'segments=' . ( is_array( $job ) ? (string) ( $job['report_segments'] ?? '' ) : '' ) . "\n";
echo 'cache_hits=' . ( is_array( $job ) ? (string) ( $job['report_cache_hits'] ?? '' ) : '' ) . "\n";
echo 'http_requests=' . ( is_array( $job ) ? (string) ( $job['report_http_requests'] ?? '' ) : '' ) . "\n";

if ( $draft instanceof WP_Post ) {
	$usage = get_post_meta( $draft_id, '_trans_usage', true );
	if ( is_array( $usage ) ) {
		echo 'prompt_tokens=' . (int) ( $usage['prompt_tokens'] ?? 0 ) . "\n";
		echo 'completion_tokens=' . (int) ( $usage['completion_tokens'] ?? 0 ) . "\n";
		echo 'model_saved=' . ( isset( $usage['model'] ) && is_string( $usage['model'] ) ? $usage['model'] : '' ) . "\n";
	}
	echo 'draft_status=' . $draft->post_status . "\n";
	echo 'draft_lang=' . ( function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $draft_id ) : '' ) . "\n";
	echo 'source_lang=' . ( function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $source_id ) : '' ) . "\n";
	echo 'title_en=' . $draft->post_title . "\n";
	echo 'has_h2=' . ( false !== stripos( $draft->post_content, '<h2' ) ? 'yes' : 'no' ) . "\n";
	echo 'has_strong=' . ( false !== stripos( $draft->post_content, '<strong' ) ? 'yes' : 'no' ) . "\n";
	echo 'has_img=' . ( false !== stripos( $draft->post_content, '<img' ) ? 'yes' : 'no' ) . "\n";
	echo 'has_script=' . ( false !== stripos( $draft->post_content, '<script' ) ? 'yes' : 'no' ) . "\n";
	echo 'keeps_58win=' . ( false !== strpos( $draft->post_content, '58WIN' ) || false !== strpos( $draft->post_title, '58WIN' ) ? 'yes' : 'no' ) . "\n";
	echo 'has_hedge=' . ( false !== stripos( $draft->post_content, 'hedge' ) ? 'yes' : 'no' ) . "\n";
	echo 'preview_url=' . get_preview_post_link( $draft_id ) . "\n";
	echo 'permalink=' . get_permalink( $draft_id ) . "\n";
}

echo 'keep_334=' . ( get_post( 334 ) ? 'yes' : 'no' ) . "\n";
echo 'keep_578=' . ( get_post( 578 ) ? 'yes' : 'no' ) . "\n";
echo 'keep_579=' . ( get_post( 579 ) ? 'yes' : 'no' ) . "\n";
echo 'home_97=' . ( (int) get_option( 'page_on_front' ) === 97 ? 'yes' : 'no' ) . "\n";
