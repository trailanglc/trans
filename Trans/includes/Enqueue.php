<?php
/**
 * Kiểm tra quyền và đưa một bài vào hàng đợi.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Nút admin chỉ enqueue. Worker mới ghi bản dịch.
 */
final class Enqueue {

	/**
	 * @return array{
	 *     code: string,
	 *     message: string,
	 *     job_id: int,
	 *     target_post_id: int,
	 *     job_status: string
	 * }
	 */
	public static function attempt( int $post_id, int $user_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! Capabilities::supports_post_type( $post->post_type ) ) {
			return self::result( 'invalid_post', __( 'Chỉ nhận bài viết, trang hoặc UX Block được hỗ trợ.', 'trans' ) );
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return self::result( 'invalid_post', __( 'Bài đang ở thùng rác hoặc chưa được lưu.', 'trans' ) );
		}

		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! user_can( $user_id, 'edit_post', $post_id ) || ! user_can( $user_id, $type->cap->create_posts ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bài nguồn hoặc tạo bài đích.', 'trans' ) );
		}

		$map   = Languages::resolve();
		$ready = $map->readiness();
		if ( ! $ready['ok'] ) {
			return self::result( 'not_ready', implode( ' ', $ready['reasons'] ) );
		}

		$language = $map->language( $post_id );
		if ( SiteStatus::SOURCE_SLUG !== $language ) {
			return self::result(
				'wrong_language',
				sprintf(
					/* translators: %s: source slug. */
					__( 'Bài chưa được gán tiếng Việt (slug %s).', 'trans' ),
					SiteStatus::SOURCE_SLUG
				)
			);
		}

		$linked = $map->translation( $post_id, SiteStatus::TARGET_SLUG );
		if ( null !== $linked && get_post( $linked ) ) {
			return self::result( 'linked', __( 'Bản tiếng Anh đã có. Dùng “Tạo đề xuất cập nhật bản Anh” khi nguồn đổi.', 'trans' ), 0, $linked, Jobs::COMPLETED );
		}

		$fingerprint = '';
		if ( ! FakeProvider::enabled() ) {
			$block = Credentials::sending_block();
			if ( null !== $block ) {
				return self::result( $block['code'], $block['message'] );
			}
			$fingerprint = Credentials::job_fingerprint();
		}

		$open = Jobs::open_for_source( $post_id );
		if ( is_array( $open ) ) {
			$target = Jobs::target( (int) $open['target_row_id'] );
			$stored = (string) ( $open['provider_fingerprint'] ?? '' );
			if ( '' !== $fingerprint && '' !== $stored && ! hash_equals( $stored, $fingerprint ) && in_array( (string) $open['status'], array( Jobs::PENDING, Jobs::RETRY ), true ) ) {
				Jobs::rebind( (int) $open['id'], $fingerprint );
				return self::result(
					'queued',
					__( 'Cấu hình provider đã đổi. Job được xếp lại với cấu hình mới và chưa gửi bằng cấu hình cũ.', 'trans' ),
					(int) $open['id'],
					(int) ( $target['target_id'] ?? 0 ),
					Jobs::PENDING
				);
			}
			return self::result(
				'in_progress',
				sprintf(
					/* translators: %s: job status. */
					__( 'Đã có job trạng thái %s. Không tạo thêm job.', 'trans' ),
					(string) $open['status']
				),
				(int) $open['id'],
				(int) ( $target['target_id'] ?? 0 ),
				(string) $open['status']
			);
		}

		$target_row_id = Jobs::ensure_target( $post->post_type, $post_id );
		if ( $target_row_id <= 0 ) {
			return self::result( 'failed', __( 'Không tạo được bản ghi điều phối.', 'trans' ) );
		}

		$job = Jobs::queue( $target_row_id, Fingerprint::of_source( $post ), $fingerprint );
		if ( ! is_array( $job ) ) {
			return self::result( 'failed', __( 'Không tạo được job.', 'trans' ) );
		}

		if ( Jobs::PENDING === $job['status'] && apply_filters( 'trans_schedule_queue', true ) && ! wp_next_scheduled( 'trans_process_queue' ) ) {
			wp_schedule_single_event( time() + 30, 'trans_process_queue' );
		}

		$code = Jobs::COMPLETED === $job['status'] ? 'linked' : ( Jobs::PENDING === $job['status'] ? 'queued' : 'in_progress' );
		$target = Jobs::target( $target_row_id );

		return self::result(
			$code,
			Jobs::PENDING === $job['status']
				? __( 'Đã đưa bài vào hàng đợi.', 'trans' )
				: sprintf(
					/* translators: %s: job status. */
					__( 'Job hiện ở trạng thái %s.', 'trans' ),
					(string) $job['status']
				),
			(int) $job['id'],
			(int) ( $target['target_id'] ?? 0 ),
			(string) $job['status']
		);
	}

	/**
	 * Xếp hàng dịch lại khi đã có bản Anh — worker tạo đề xuất, không đổi ID/URL đích.
	 *
	 * @return array{
	 *     code: string,
	 *     message: string,
	 *     job_id: int,
	 *     target_post_id: int,
	 *     job_status: string
	 * }
	 */
	public static function propose( int $post_id, int $user_id ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! Capabilities::supports_post_type( $post->post_type ) ) {
			return self::result( 'invalid_post', __( 'Chỉ nhận bài viết, trang hoặc UX Block được hỗ trợ.', 'trans' ) );
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return self::result( 'invalid_post', __( 'Bài đang ở thùng rác hoặc chưa được lưu.', 'trans' ) );
		}

		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! user_can( $user_id, 'edit_post', $post_id ) || ! user_can( $user_id, $type->cap->edit_posts ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bài nguồn hoặc bản đích.', 'trans' ) );
		}

		$map   = Languages::resolve();
		$ready = $map->readiness();
		if ( ! $ready['ok'] ) {
			return self::result( 'not_ready', implode( ' ', $ready['reasons'] ) );
		}
		if ( SiteStatus::SOURCE_SLUG !== $map->language( $post_id ) ) {
			return self::result( 'wrong_language', __( 'Chỉ tạo đề xuất từ bài tiếng Việt.', 'trans' ) );
		}

		$linked = $map->translation( $post_id, SiteStatus::TARGET_SLUG );
		if ( null === $linked || ! get_post( $linked ) ) {
			return self::result( 'no_target', __( 'Chưa có bản tiếng Anh. Hãy tạo bản dịch trước.', 'trans' ) );
		}
		if ( ! user_can( $user_id, 'edit_post', $linked ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bản tiếng Anh.', 'trans' ) );
		}

		$fingerprint = '';
		if ( ! FakeProvider::enabled() ) {
			$block = Credentials::sending_block();
			if ( null !== $block ) {
				return self::result( $block['code'], $block['message'] );
			}
			$fingerprint = Credentials::job_fingerprint();
		}

		$open = Jobs::open_for_source( $post_id );
		if ( is_array( $open ) ) {
			$target = Jobs::target( (int) $open['target_row_id'] );
			return self::result(
				'in_progress',
				sprintf(
					/* translators: %s: job status. */
					__( 'Đã có job trạng thái %s. Không tạo thêm đề xuất.', 'trans' ),
					(string) $open['status']
				),
				(int) $open['id'],
				(int) ( $target['target_id'] ?? $linked ),
				(string) $open['status']
			);
		}

		$pending = Proposals::pending_for_target( $linked );
		if ( null !== $pending ) {
			return self::result(
				'proposal_pending',
				__( 'Đã có đề xuất chờ duyệt. Hãy áp dụng hoặc bỏ trước khi tạo mới.', 'trans' ),
				(int) ( $pending['job_id'] ?? 0 ),
				$linked,
				Proposals::PENDING
			);
		}
		$busy = Proposals::busy_for_target( $linked );
		if ( null !== $busy ) {
			return self::result(
				'proposal_pending',
				__( 'Đề xuất đang được áp dụng. Hãy đợi rồi thử lại.', 'trans' ),
				(int) ( $busy['job_id'] ?? 0 ),
				$linked,
				Proposals::APPLYING
			);
		}

		$target_row_id = Jobs::ensure_target( $post->post_type, $post_id );
		if ( $target_row_id <= 0 ) {
			return self::result( 'failed', __( 'Không tạo được bản ghi điều phối.', 'trans' ) );
		}
		Jobs::remember_draft( $target_row_id, $linked );

		$job = Jobs::queue( $target_row_id, Fingerprint::of_source( $post ), $fingerprint, true );
		if ( ! is_array( $job ) ) {
			return self::result( 'failed', __( 'Không tạo được job đề xuất.', 'trans' ) );
		}

		if ( Jobs::PENDING === $job['status'] && apply_filters( 'trans_schedule_queue', true ) && ! wp_next_scheduled( 'trans_process_queue' ) ) {
			wp_schedule_single_event( time() + 30, 'trans_process_queue' );
		}

		return self::result(
			'queued',
			__( 'Đã xếp hàng tạo đề xuất cập nhật bản Anh.', 'trans' ),
			(int) $job['id'],
			$linked,
			(string) $job['status']
		);
	}

	/**
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	private static function result( string $code, string $message, int $job_id = 0, int $target_post_id = 0, string $job_status = '' ): array {
		return array(
			'code'           => $code,
			'message'        => $message,
			'job_id'         => $job_id,
			'target_post_id' => $target_post_id,
			'job_status'     => $job_status,
		);
	}
}
