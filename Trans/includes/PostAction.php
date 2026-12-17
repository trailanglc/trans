<?php
/**
 * Thao tác trên danh sách bài viết và trang.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hàng danh sách chỉ xếp job. Nonce và quyền được kiểm tra trên server.
 */
final class PostAction {

	/**
	 * @param array<string, string> $actions
	 * @return array<string, string>
	 */
	public static function row( array $actions, \WP_Post $post ): array {
		if ( ! in_array( $post->post_type, array( 'post', 'page', 'blocks' ), true ) ) {
			return $actions;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$map = Languages::resolve();
		if ( $map->readiness()['ok'] && SiteStatus::SOURCE_SLUG === $map->language( (int) $post->ID ) ) {
			$linked = $map->translation( (int) $post->ID, SiteStatus::TARGET_SLUG );
			if ( null !== $linked && get_post( $linked ) && current_user_can( 'edit_post', $linked ) ) {
				$actions['trans'] = '<a href="' . esc_url( (string) get_edit_post_link( $linked, 'raw' ) ) . '">' . esc_html__( 'Mở bản tiếng Anh', 'trans' ) . '</a>';
				$propose_url      = wp_nonce_url(
					admin_url( 'admin-post.php?action=trans_propose&post_id=' . (int) $post->ID ),
					'trans_propose_' . (int) $post->ID
				);
				$actions['trans_propose'] = '<a href="' . esc_url( $propose_url ) . '">' . esc_html__( 'Tạo đề xuất cập nhật bản Anh', 'trans' ) . '</a>';
				$parts = Warnings::read( (int) $linked );
				if ( array() !== $parts['block_missing'] ) {
					$actions['trans_block_warn'] = '<span style="color:#b32d2e">' . esc_html(
						sprintf(
							/* translators: %d: missing block warning count. */
							__( 'Trans: thiếu %d UX Block Anh', 'trans' ),
							count( $parts['block_missing'] )
						)
					) . '</span>';
				}
				$other = count( $parts['glossary'] ) + count( $parts['unsupported'] );
				if ( $other > 0 ) {
					$actions['trans_glossary'] = '<span>' . esc_html(
						sprintf(
							/* translators: %d: warning count. */
							__( 'Trans: %d cảnh báo glossary/shortcode', 'trans' ),
							$other
						)
					) . '</span>';
				}
				return $actions;
			}
		}

		$open = Jobs::open_for_source( (int) $post->ID );
		$latest = Jobs::latest_for_source( (int) $post->ID );
		if ( is_array( $latest ) && Jobs::FAILED === (string) $latest['status'] ) {
			$actions['trans_status'] = '<span>' . esc_html( self::failure_label( (string) ( $latest['result_code'] ?? '' ) ) ) . '</span>';
		}
		if ( is_array( $open ) ) {
			$actions['trans'] = '<span>' . esc_html(
				sprintf(
					/* translators: %s: job status. */
					__( 'Trans: job %s', 'trans' ),
					(string) $open['status']
				)
			) . '</span>';
			return $actions;
		}

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=trans_enqueue&post_id=' . (int) $post->ID ),
			'trans_enqueue_' . (int) $post->ID
		);
		$actions['trans'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Tạo bản tiếng Anh', 'trans' ) . '</a>';

		return $actions;
	}

	private static function failure_label( string $code ): string {
		$labels = array(
			'auth'                => __( 'Trans: API từ chối key hoặc quyền.', 'trans' ),
			'endpoint'            => __( 'Trans: endpoint không gửi được.', 'trans' ),
			'model'               => __( 'Trans: model không dùng được.', 'trans' ),
			'rate_limit'          => __( 'Trans: API giới hạn tần suất.', 'trans' ),
			'timeout'             => __( 'Trans: hết thời gian chờ, chi phí chưa rõ.', 'trans' ),
			'server'              => __( 'Trans: API lỗi máy chủ.', 'trans' ),
			'invalid_json'        => __( 'Trans: phản hồi JSON không hợp lệ.', 'trans' ),
			'response_format'     => __( 'Trans: endpoint/model không chấp nhận JSON mode.', 'trans' ),
			'missing_segment'     => __( 'Trans: thiếu segment, chưa ghi đè bản đích.', 'trans' ),
			'placeholder_changed' => __( 'Trans: placeholder bị đổi, chưa ghi đè bản đích.', 'trans' ),
			'provider_changed'    => __( 'Trans: cấu hình provider hoặc glossary đã đổi, hãy xếp lại job.', 'trans' ),
			'provider_blocked'    => __( 'Trans: host chưa được phép gửi.', 'trans' ),
			'provider_off'        => __( 'Trans: chưa đủ cấu hình API.', 'trans' ),
		);

		return $labels[ $code ] ?? __( 'Trans: lần dịch trước thất bại.', 'trans' );
	}

	public static function handle(): void {
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;
		check_admin_referer( 'trans_enqueue_' . $post_id );

		$result = Enqueue::attempt( $post_id, get_current_user_id() );
		$result = self::drain_after_enqueue( $post_id, $result );
		self::redirect_list( $post_id, $result );
	}

	public static function handle_propose(): void {
		$post_id = isset( $_REQUEST['post_id'] ) ? absint( wp_unslash( $_REQUEST['post_id'] ) ) : 0;
		check_admin_referer( 'trans_propose_' . $post_id );

		$result = Enqueue::propose( $post_id, get_current_user_id() );
		$result = self::drain_after_enqueue( $post_id, $result );
		self::redirect_list( $post_id, $result );
	}

	/**
	 * Chạy đúng job vừa xếp (và UX Block lồng bên trong run_job). Không quét hàng đợi chung.
	 *
	 * @param array{code: string, message: string, job_id: int, target_post_id: int, job_status: string} $result
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	private static function drain_after_enqueue( int $post_id, array $result ): array {
		if ( ! in_array( $result['code'], array( 'queued', 'in_progress' ), true ) ) {
			return $result;
		}
		$job_id = (int) ( $result['job_id'] ?? 0 );
		if ( $job_id <= 0 ) {
			return $result;
		}

		Worker::run_job( $job_id );

		$map    = Languages::resolve();
		$linked = $map->translation( $post_id, SiteStatus::TARGET_SLUG );
		$fresh  = Jobs::job( $job_id );
		$status = is_array( $fresh ) ? (string) ( $fresh['status'] ?? '' ) : '';
		$code   = is_array( $fresh ) ? (string) ( $fresh['result_code'] ?? '' ) : '';

		// Ưu tiên báo lỗi/stale của đúng job vừa chạy — kể cả khi đã có bản Anh (proposal thất bại).
		if ( is_array( $fresh ) && in_array( $status, array( Jobs::FAILED, Jobs::STALE, Jobs::CONFLICT, Jobs::RECONCILE ), true ) ) {
			$result['code']       = '' !== $code ? $code : $status;
			$result['job_id']     = $job_id;
			$result['job_status'] = $status;
			$result['message']    = is_string( $fresh['error_message'] ?? null ) && '' !== (string) $fresh['error_message']
				? (string) $fresh['error_message']
				: self::failure_label( $result['code'] );
			if ( null !== $linked && get_post( $linked ) ) {
				$result['target_post_id'] = (int) $linked;
			}

			return $result;
		}

		if ( null !== $linked && get_post( $linked ) ) {
			$result['target_post_id'] = (int) $linked;
			$pending                  = Proposals::pending_for_target( $linked );
			if ( is_array( $pending ) && (int) ( $pending['job_id'] ?? 0 ) === $job_id ) {
				$result['code']       = 'proposal_ready';
				$result['job_status'] = Proposals::PENDING;
				$result['message']    = __( 'Đã tạo đề xuất cập nhật bản Anh.', 'trans' );
			} elseif ( Jobs::COMPLETED === $status && 'proposal_created' === $code ) {
				$result['code']       = 'proposal_ready';
				$result['job_status'] = Jobs::COMPLETED;
				$result['message']    = __( 'Đã tạo đề xuất cập nhật bản Anh.', 'trans' );
			} elseif ( Jobs::COMPLETED === $status && 'draft_created' === $code ) {
				$result['code']       = 'linked';
				$result['job_status'] = Jobs::COMPLETED;
				$result['message']    = __( 'Đã tạo bản nháp tiếng Anh.', 'trans' );
			} else {
				$result['code']       = 'linked';
				$result['job_status'] = $status !== '' ? $status : Jobs::COMPLETED;
				$result['message']    = __( 'Đã có bản tiếng Anh.', 'trans' );
			}

			return $result;
		}

		$open = Jobs::open_for_source( $post_id );
		if ( is_array( $open ) ) {
			$result['code']       = 'in_progress';
			$result['job_id']     = (int) $open['id'];
			$result['job_status'] = (string) $open['status'];
		}

		return $result;
	}

	public static function handle_apply(): void {
		$proposal_id = isset( $_REQUEST['proposal_id'] ) ? absint( wp_unslash( $_REQUEST['proposal_id'] ) ) : 0;
		check_admin_referer( 'trans_apply_' . $proposal_id );

		$result   = Proposals::apply( $proposal_id, get_current_user_id() );
		$proposal = Proposals::get( $proposal_id );
		$target   = is_array( $proposal ) ? (int) $proposal['target_post_id'] : 0;
		$url      = $target > 0 && current_user_can( 'edit_post', $target )
			? (string) get_edit_post_link( $target, 'raw' )
			: admin_url( 'edit.php' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'trans_notice'   => $result['code'],
					'trans_proposal' => $proposal_id,
				),
				$url
			)
		);
		exit;
	}

	public static function handle_reject(): void {
		$proposal_id = isset( $_REQUEST['proposal_id'] ) ? absint( wp_unslash( $_REQUEST['proposal_id'] ) ) : 0;
		check_admin_referer( 'trans_reject_' . $proposal_id );

		$result   = Proposals::reject( $proposal_id, get_current_user_id() );
		$proposal = Proposals::get( $proposal_id );
		$target   = is_array( $proposal ) ? (int) $proposal['target_post_id'] : 0;
		$url      = $target > 0 && current_user_can( 'edit_post', $target )
			? (string) get_edit_post_link( $target, 'raw' )
			: admin_url( 'edit.php' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'trans_notice'   => $result['code'],
					'trans_proposal' => $proposal_id,
				),
				$url
			)
		);
		exit;
	}

	/**
	 * @param array{code: string, job_id: int, target_post_id: int} $result
	 */
	private static function redirect_list( int $post_id, array $result ): void {
		$post = get_post( $post_id );
		$type = $post instanceof \WP_Post ? $post->post_type : 'post';
		$url  = add_query_arg(
			array(
				'post_type'    => $type,
				'trans_notice' => $result['code'],
				'trans_job'    => $result['job_id'],
				'trans_target' => $result['target_post_id'],
			),
			admin_url( 'edit.php' )
		);

		wp_safe_redirect( $url );
		exit;
	}

	public static function review_box( \WP_Post $post ): void {
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$proposal = Proposals::pending_for_target( (int) $post->ID );
		if ( is_array( $proposal ) ) {
			self::render_proposal_box( $post, $proposal );
		}

		$usage = get_post_meta( $post->ID, '_trans_usage', true );
		$parts = Warnings::read( (int) $post->ID );
		$has_w = array() !== $parts['glossary'] || array() !== $parts['block_missing'] || array() !== $parts['unsupported'];
		if ( ( ! is_array( $usage ) || ! array_key_exists( 'http_requests', $usage ) ) && ! $has_w ) {
			return;
		}

		echo '<div class="notice notice-info inline"><p>';
		if ( is_array( $usage ) && array_key_exists( 'http_requests', $usage ) ) {
			echo esc_html(
				sprintf(
					/* translators: 1: segment count, 2: cache hits, 3: HTTP requests. */
					__( 'Trans: %1$d segment, %2$d cache hit, %3$d request HTTP.', 'trans' ),
					(int) ( $usage['segments'] ?? 0 ),
					(int) ( $usage['cache_hits'] ?? 0 ),
					(int) ( $usage['http_requests'] ?? 0 )
				)
			);
			if ( ! empty( $usage['prompt_tokens'] ) || ! empty( $usage['completion_tokens'] ) ) {
				echo ' ' . esc_html(
					sprintf(
						/* translators: 1: prompt tokens, 2: completion tokens. */
						__( 'Token: %1$d prompt, %2$d completion.', 'trans' ),
						(int) $usage['prompt_tokens'],
						(int) $usage['completion_tokens']
					)
				);
			}
		}
		echo '</p>';
		if ( array() !== $parts['block_missing'] ) {
			echo '<p><strong>' . esc_html__( 'UX Block thiếu bản Anh:', 'trans' ) . '</strong></p><ul>';
			foreach ( $parts['block_missing'] as $warning ) {
				echo '<li>' . esc_html( $warning ) . '</li>';
			}
			echo '</ul>';
		}
		if ( array() !== $parts['glossary'] ) {
			echo '<p><strong>' . esc_html__( 'Glossary:', 'trans' ) . '</strong></p><ul>';
			foreach ( $parts['glossary'] as $warning ) {
				echo '<li>' . esc_html( $warning ) . '</li>';
			}
			echo '</ul>';
		}
		if ( array() !== $parts['unsupported'] ) {
			echo '<p><strong>' . esc_html__( 'Shortcode / cấu trúc:', 'trans' ) . '</strong></p><ul>';
			foreach ( $parts['unsupported'] as $warning ) {
				echo '<li>' . esc_html( $warning ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $proposal
	 */
	private static function render_proposal_box( \WP_Post $post, array $proposal ): void {
		$fields = is_array( $proposal['fields'] ?? null ) ? $proposal['fields'] : array();
		$diffs  = Proposals::field_diffs( $post, $fields );
		$apply  = wp_nonce_url(
			admin_url( 'admin-post.php?action=trans_apply_proposal&proposal_id=' . (int) $proposal['id'] ),
			'trans_apply_' . (int) $proposal['id']
		);
		$reject = wp_nonce_url(
			admin_url( 'admin-post.php?action=trans_reject_proposal&proposal_id=' . (int) $proposal['id'] ),
			'trans_reject_' . (int) $proposal['id']
		);

		echo '<div class="notice notice-warning inline" style="padding:12px"><p><strong>';
		echo esc_html__( 'Trans: đề xuất cập nhật bản Anh đang chờ duyệt.', 'trans' );
		echo '</strong></p>';
		echo '<p>' . esc_html__( 'Áp dụng sẽ ghi đè tiêu đề, mô tả ngắn và nội dung trong diff (kể cả chỉnh tay đang hiện). ID, slug, URL, trạng thái xuất bản và SEO Rank Math tay được giữ nguyên.', 'trans' ) . '</p>';
		if ( array() === $diffs ) {
			echo '<p>' . esc_html__( 'Không có khác biệt trường so với bản hiện tại.', 'trans' ) . '</p>';
		} else {
			echo '<table class="widefat striped" style="max-width:960px"><thead><tr>';
			echo '<th>' . esc_html__( 'Trường', 'trans' ) . '</th>';
			echo '<th>' . esc_html__( 'Hiện tại', 'trans' ) . '</th>';
			echo '<th>' . esc_html__( 'Đề xuất', 'trans' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $diffs as $diff ) {
				echo '<tr>';
				echo '<td><code>' . esc_html( (string) $diff['field'] ) . '</code></td>';
				echo '<td><pre style="white-space:pre-wrap;max-height:160px;overflow:auto">' . esc_html( self::preview( (string) $diff['current'] ) ) . '</pre></td>';
				echo '<td><pre style="white-space:pre-wrap;max-height:160px;overflow:auto">' . esc_html( self::preview( (string) $diff['proposed'] ) ) . '</pre></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p style="margin-top:10px">';
		echo '<a class="button button-primary" href="' . esc_url( $apply ) . '">' . esc_html__( 'Áp dụng đề xuất', 'trans' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $reject ) . '">' . esc_html__( 'Bỏ đề xuất', 'trans' ) . '</a>';
		echo '</p></div>';
	}

	private static function preview( string $value ): string {
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		if ( strlen( $value ) > 800 ) {
			return substr( $value, 0, 800 ) . '…';
		}

		return $value;
	}

	public static function notice(): void {
		if ( ! is_admin() || ! isset( $_GET['trans_notice'] ) ) {
			return;
		}

		$raw  = wp_unslash( $_GET['trans_notice'] );
		$code = sanitize_key( is_string( $raw ) ? $raw : '' );
		// Notice EnLinkScan / chrome tự render.
		if ( str_starts_with( $code, 'en_link_' ) || 'nothing_selected' === $code ) {
			return;
		}
		$messages = array(
			'queued'              => __( 'Đã đưa bài vào hàng đợi. Bản tiếng Anh sẽ là nháp sau khi worker chạy.', 'trans' ),
			'in_progress'         => __( 'Job này đang được xử lý. Không tạo thêm bản dịch.', 'trans' ),
			'linked'              => __( 'Đã có bản nháp tiếng Anh (SEO Rank Math để biên tập tay).', 'trans' ),
			'proposal_ready'      => __( 'Đã tạo đề xuất cập nhật nội dung bản Anh. SEO tay không bị đụng.', 'trans' ),
			'not_ready'           => __( 'Chưa thể nhận job vì Polylang hoặc cặp slug vi/en chưa sẵn sàng.', 'trans' ),
			'wrong_language'      => __( 'Chỉ tạo bản tiếng Anh từ bài đã được gán tiếng Việt.', 'trans' ),
			'forbidden'           => __( 'Bạn không có quyền sửa bài nguồn hoặc tạo bài đích.', 'trans' ),
			'provider_off'        => __( 'Chưa đủ Base URL, model hoặc API key. Provider giả lập chỉ dùng khi môi trường kiểm thử đặt TRANS_USE_FAKE_PROVIDER=1.', 'trans' ),
			'provider_blocked'    => __( 'Host hoặc endpoint chưa được phép gửi. Xác nhận host và dùng HTTPS công khai.', 'trans' ),
			'invalid_post'        => __( 'Bài không nằm trong phạm vi post, page hoặc UX Block.', 'trans' ),
			'failed'              => __( 'Không xếp được job.', 'trans' ),
			'no_target'           => __( 'Chưa có bản tiếng Anh để tạo đề xuất.', 'trans' ),
			'proposal_pending'    => __( 'Đã có đề xuất chờ duyệt.', 'trans' ),
			'applied'             => __( 'Đã áp dụng đề xuất cập nhật nội dung. SEO tay được giữ.', 'trans' ),
			'rejected'            => __( 'Đã bỏ đề xuất.', 'trans' ),
			'conflict'            => __( 'Xung đột fingerprint nội dung: nguồn hoặc đích đã đổi. Hãy tạo lại đề xuất.', 'trans' ),
			'mapping_exists'      => __( 'Đã có bản tiếng Anh khác trong mapping.', 'trans' ),
			'mapping_changed'     => __( 'Mapping tiếng Anh đã đổi trong lúc chạy.', 'trans' ),
			'not_pending'         => __( 'Đề xuất không còn chờ duyệt (có thể đã áp dụng hoặc bỏ).', 'trans' ),
			'missing'             => __( 'Không tìm thấy đề xuất.', 'trans' ),
			'missing_posts'       => __( 'Thiếu bài nguồn hoặc đích.', 'trans' ),
			'apply_failed'        => __( 'Không áp dụng được đề xuất.', 'trans' ),
			'auth'                => __( 'API từ chối key hoặc quyền. Bản Anh hiện có (nếu có) không bị ghi đè.', 'trans' ),
			'endpoint'            => __( 'Endpoint không gửi được. Bản Anh hiện có (nếu có) không bị ghi đè.', 'trans' ),
			'model'               => __( 'Model không dùng được. Bản Anh hiện có (nếu có) không bị ghi đè.', 'trans' ),
			'rate_limit'          => __( 'API giới hạn tần suất. Hãy thử lại sau.', 'trans' ),
			'timeout'             => __( 'Hết thời gian chờ API. Chi phí có thể chưa rõ; bản Anh hiện có không bị ghi đè.', 'trans' ),
			'server'              => __( 'API lỗi máy chủ. Bản Anh hiện có (nếu có) không bị ghi đè.', 'trans' ),
			'invalid_json'        => __( 'Phản hồi JSON không hợp lệ. Chưa ghi đè bản đích.', 'trans' ),
			'response_format'     => __( 'Endpoint hoặc model không chấp nhận response_format JSON object. Không gửi lại request.', 'trans' ),
			'missing_segment'     => __( 'Thiếu segment trong kết quả dịch. Chưa ghi đè bản đích.', 'trans' ),
			'placeholder_changed' => __( 'Placeholder bị đổi sau dịch. Chưa ghi đè bản đích.', 'trans' ),
			'provider_changed'    => __( 'Cấu hình provider hoặc glossary đã đổi. Hãy xếp lại job.', 'trans' ),
			'source_changed'      => __( 'Nguồn đã đổi sau khi xếp hàng. Job quá hạn.', 'trans' ),
			'target_changed'      => __( 'Bản Anh đã đổi trong lúc dịch. Hãy tạo lại đề xuất.', 'trans' ),
			'proposal_failed'     => __( 'Không lưu được đề xuất cập nhật.', 'trans' ),
		);
		$text = $messages[ $code ] ?? ( '' !== $code ? self::failure_label( $code ) : '' );
		if ( '' === $text ) {
			return;
		}

		$is_error  = ! in_array( $code, array( 'queued', 'in_progress', 'linked', 'proposal_ready', 'applied', 'rejected', 'proposal_pending' ), true );
		$target_id = isset( $_GET['trans_target'] ) ? absint( wp_unslash( $_GET['trans_target'] ) ) : 0;
		echo '<div class="notice ' . ( $is_error ? 'notice-error' : 'notice-info' ) . ' is-dismissible"><p>' . esc_html( $text );
		if ( $target_id > 0 && current_user_can( 'edit_post', $target_id ) ) {
			$link = get_edit_post_link( $target_id, 'raw' );
			if ( is_string( $link ) && '' !== $link ) {
				echo ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Mở bản tiếng Anh', 'trans' ) . '</a>';
			}
		}
		echo '</p></div>';
	}
}
