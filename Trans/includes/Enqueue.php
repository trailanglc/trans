<?php
/**
 * Kiểm tra quyền và đưa một bài vào hàng đợi.
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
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

	/** Manual actions run inline. Only the execution record is shared with the queue. */
	public static function direct( int $post_id, int $user_id, bool $proposal = false ): array {
		$options = array( 'direct' => true );
		return $proposal ? self::propose( $post_id, $user_id, $options ) : self::attempt( $post_id, $user_id, $options );
	}

	/**
	 * @param array{bypass_limit?: bool, group_id?: int} $opts
	 * @return array{
	 *     code: string,
	 *     message: string,
	 *     job_id: int,
	 *     target_post_id: int,
	 *     job_status: string
	 * }
	 */
	public static function attempt( int $post_id, int $user_id, array $opts = array() ): array {
		$gate = self::gate_source( $post_id, $user_id, false );
		if ( null !== $gate ) {
			return $gate;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return self::result( 'invalid_post', __( 'Chỉ nhận bài viết, trang hoặc UX Block được hỗ trợ.', 'trans' ) );
		}

		$map    = Languages::resolve();
		$linked = $map->translation( $post_id, SiteStatus::TARGET_SLUG );
		if ( null !== $linked ) {
			$target_post = get_post( $linked );
			if ( ! $target_post || 'trash' === $target_post->post_status ) {
				return self::result( 'review_required', __( 'Bản Anh đang trong thùng rác hoặc liên kết không còn hợp lệ. Hãy kiểm tra Polylang, khôi phục hoặc xóa hẳn bản Anh trước khi tạo lại.', 'trans' ), 0, $linked );
			}
			return self::result( 'linked', __( 'Bản tiếng Anh đã có. Dùng “Tạo đề xuất cập nhật bản Anh” khi nguồn đổi.', 'trans' ), 0, $linked, Jobs::COMPLETED );
		}

		$fingerprint = self::fingerprint_or_block();
		if ( is_array( $fingerprint ) ) {
			return $fingerprint;
		}

		$open = Jobs::open_for_source( $post_id );
		if ( is_array( $open ) ) {
			if ( ! empty( $opts['direct'] ) ) {
				return self::result( 'in_progress', __( 'Nguồn đã có tác vụ mở. Hãy kiểm tra trạng thái trước khi dịch tiếp.', 'trans' ), (int) $open['id'] );
			}
			return self::open_job_result( $open, __( 'Đã có job trạng thái %s. Không tạo thêm job.', 'trans' ) );
		}

		if ( ! empty( $opts['direct'] ) ) {
			return self::run_direct( $post, $fingerprint, $user_id, 0 );
		}

		$bypass = ! empty( $opts['bypass_limit'] ) || null !== BatchDispatch::active_batch_id();
		$group  = isset( $opts['group_id'] ) ? (int) $opts['group_id'] : 0;
		if ( ! $bypass ) {
			$locked = Queue::with_lock(
				static function () use ( $post, $fingerprint, $user_id, $group ) {
					$waiting = Queue::query_waiting_count();
					if ( ! $waiting['ok'] ) {
						return self::result( (string) $waiting['code'], (string) $waiting['message'] );
					}
					if ( Queue::max_waiting() - (int) $waiting['count'] < 1 ) {
						return self::result(
							'queue_full',
							sprintf(
								/* translators: 1: waiting count, 2: max waiting. */
								__( 'Hàng chờ đã đầy (%1$d/%2$d). Hãy đợi job xong hoặc tăng giới hạn.', 'trans' ),
								(int) $waiting['count'],
								Queue::max_waiting()
							)
						);
					}

					return self::create_job( $post, (string) $fingerprint, $user_id, false, $group );
				}
			);
			if ( isset( $locked['ok'] ) && false === $locked['ok'] ) {
				return self::result( (string) $locked['code'], (string) $locked['message'] );
			}

			return $locked;
		}

		return self::create_job( $post, (string) $fingerprint, $user_id, false, $group );
	}

	/**
	 * @param array{bypass_limit?: bool, group_id?: int} $opts
	 * @return array{
	 *     code: string,
	 *     message: string,
	 *     job_id: int,
	 *     target_post_id: int,
	 *     job_status: string
	 * }
	 */
	public static function propose( int $post_id, int $user_id, array $opts = array() ): array {
		$gate = self::gate_source( $post_id, $user_id, true );
		if ( null !== $gate ) {
			return $gate;
		}

		$map    = Languages::resolve();
		$linked = $map->translation( $post_id, SiteStatus::TARGET_SLUG );
		if ( null === $linked || ! get_post( $linked ) ) {
			return self::result( 'no_target', __( 'Chưa có bản tiếng Anh. Hãy tạo bản dịch trước.', 'trans' ) );
		}
		if ( ! user_can( $user_id, 'edit_post', $linked ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bản tiếng Anh.', 'trans' ) );
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return self::result( 'invalid_post', __( 'Chỉ nhận bài viết, trang hoặc UX Block được hỗ trợ.', 'trans' ) );
		}

		$fingerprint = self::fingerprint_or_block();
		if ( is_array( $fingerprint ) ) {
			return $fingerprint;
		}

		$open = Jobs::open_for_source( $post_id );
		if ( is_array( $open ) ) {
			if ( ! empty( $opts['direct'] ) ) {
				return self::result( 'in_progress', __( 'Nguồn đã có tác vụ mở. Hãy kiểm tra trạng thái trước khi dịch tiếp.', 'trans' ), (int) $open['id'] );
			}
			return self::open_job_result( $open, __( 'Đã có job trạng thái %s. Không tạo thêm đề xuất.', 'trans' ), $linked );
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

		if ( ! empty( $opts['direct'] ) ) {
			return self::run_direct( $post, $fingerprint, $user_id, $linked );
		}

		$bypass = ! empty( $opts['bypass_limit'] ) || null !== BatchDispatch::active_batch_id();
		$group  = isset( $opts['group_id'] ) ? (int) $opts['group_id'] : 0;
		$run    = static function () use ( $post, $fingerprint, $user_id, $group, $linked ) {
			Jobs::remember_draft( Jobs::ensure_target( $post->post_type, (int) $post->ID ), $linked );

			return self::create_job( $post, (string) $fingerprint, $user_id, true, $group, $linked );
		};

		if ( ! $bypass ) {
			$locked = Queue::with_lock(
				static function () use ( $run ) {
					$waiting = Queue::query_waiting_count();
					if ( ! $waiting['ok'] ) {
						return self::result( (string) $waiting['code'], (string) $waiting['message'] );
					}
					if ( Queue::max_waiting() - (int) $waiting['count'] < 1 ) {
						return self::result(
							'queue_full',
							sprintf(
								/* translators: 1: waiting count, 2: max waiting. */
								__( 'Hàng chờ đã đầy (%1$d/%2$d). Hãy đợi job xong hoặc tăng giới hạn.', 'trans' ),
								(int) $waiting['count'],
								Queue::max_waiting()
							)
						);
					}

					return $run();
				}
			);
			if ( isset( $locked['ok'] ) && false === $locked['ok'] ) {
				return self::result( (string) $locked['code'], (string) $locked['message'] );
			}

			return $locked;
		}

		return $run();
	}

	/**
	 * Enqueue nhóm: tất cả hoặc không — không enqueue một phần khi thiếu chỗ.
	 *
	 * @param list<int> $post_ids
	 * @return array{
	 *     ok: bool,
	 *     code: string,
	 *     message: string,
	 *     group_id: int,
	 *     queued: list<array<string, mixed>>,
	 *     skipped: list<array<string, mixed>>,
	 *     slots_free: int,
	 *     need_slots: int
	 * }
	 */
	public static function attempt_group( array $post_ids, int $user_id, string $mode = QueueGroups::MODE_MISSING ): array {
		$mode = QueueGroups::MODE_PROPOSE === $mode ? QueueGroups::MODE_PROPOSE : QueueGroups::MODE_MISSING;
		$ids  = array();
		foreach ( $post_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );
		if ( array() === $ids ) {
			return self::group_fail( 'empty', __( 'Chưa chọn bài nào.', 'trans' ) );
		}

		$locked = Queue::with_lock(
			static function () use ( $ids, $user_id, $mode ) {
				$skipped   = array();
				$to_create = array();
				foreach ( $ids as $post_id ) {
					$plan = self::plan_group_item( $post_id, $user_id, $mode );
					if ( 'enqueue' === $plan['action'] ) {
						$to_create[] = $plan;
					} else {
						$skipped[] = $plan;
					}
				}

				$need    = count( $to_create );
				$waiting = Queue::query_waiting_count();
				if ( ! $waiting['ok'] ) {
					return self::group_fail( (string) $waiting['code'], (string) $waiting['message'], $skipped );
				}
				$free = max( 0, Queue::max_waiting() - (int) $waiting['count'] );
				if ( $need > $free ) {
					return array(
						'ok'         => false,
						'code'       => 'need_slots',
						'message'    => sprintf(
							/* translators: 1: jobs needed, 2: free slots. */
							__( 'Nhóm cần %1$d chỗ trống nhưng chỉ còn %2$d. Hãy chọn lại hoặc đợi hàng chờ giảm.', 'trans' ),
							$need,
							$free
						),
						'group_id'   => 0,
						'queued'     => array(),
						'skipped'    => $skipped,
						'slots_free' => $free,
						'need_slots' => $need,
					);
				}

				$group = QueueGroups::create( $user_id, $mode, count( $skipped ) );
				if ( null === $group ) {
					return self::group_fail( 'group_failed', __( 'Không tạo được nhóm hàng đợi.', 'trans' ), $skipped, $free, $need );
				}
				$group_id = (int) $group['id'];
				$queued   = array();
				foreach ( $to_create as $plan ) {
					$post_id = (int) $plan['post_id'];
					$result  = QueueGroups::MODE_PROPOSE === $mode
						? self::propose( $post_id, $user_id, array( 'bypass_limit' => true, 'group_id' => $group_id ) )
						: self::attempt( $post_id, $user_id, array( 'bypass_limit' => true, 'group_id' => $group_id ) );
					if ( in_array( $result['code'], array( 'queued', 'queued_no_schedule', 'in_progress' ), true ) && $result['job_id'] > 0 ) {
						$queued[] = array_merge( $plan, $result );
					} elseif ( 'linked' === $result['code'] || 'proposal_pending' === $result['code'] ) {
						$skipped[] = array(
							'post_id' => $post_id,
							'action'  => 'skip',
							'code'    => $result['code'],
							'message' => $result['message'],
							'job_id'  => $result['job_id'],
						);
					} else {
						$skipped[] = array(
							'post_id' => $post_id,
							'action'  => 'skip',
							'code'    => $result['code'],
							'message' => $result['message'],
							'job_id'  => $result['job_id'],
						);
					}
				}
				QueueGroups::sync_counters( $group_id );
				$code    = 'queued';
				$message = sprintf(
					/* translators: 1: queued count, 2: skipped count. */
					__( 'Đã xếp %1$d job; bỏ qua %2$d mục.', 'trans' ),
					count( $queued ),
					count( $skipped )
				);

				return array(
					'ok'         => true,
					'code'       => $code,
					'message'    => $message,
					'group_id'   => $group_id,
					'queued'     => $queued,
					'skipped'    => $skipped,
					'slots_free' => Queue::slots_free(),
					'need_slots' => 0,
				);
			}
		);

		if ( isset( $locked['ok'] ) && false === $locked['ok'] && ! isset( $locked['skipped'] ) ) {
			return self::group_fail( (string) $locked['code'], (string) $locked['message'] );
		}

		// Kích worker một lần sau khi giải phóng khóa xếp hàng (không spawn trong lock).
		if ( ! empty( $locked['ok'] ) && is_array( $locked['queued'] ?? null ) && array() !== $locked['queued'] ) {
			$schedule = Queue::activate_worker();
			if ( empty( $schedule['ok'] ) && 'schedule_failed' === (string) ( $schedule['code'] ?? '' ) ) {
				$locked['code']    = 'queued_no_schedule';
				$locked['message'] = __( 'Đã xếp hàng, chưa hẹn được worker. Job vẫn trong hàng đợi; có thể xử lý bằng WP-CLI: wp trans work --limit=5. Không cần bấm dịch lại.', 'trans' );
			}
		}

		return $locked;
	}

	/**
	 * Hủy job đang chờ (pending/retry). Không hủy job đang chạy.
	 *
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	public static function cancel( int $job_id, int $user_id ): array {
		$job = Jobs::job( $job_id );
		if ( ! is_array( $job ) ) {
			return self::result( 'missing', __( 'Không tìm thấy job.', 'trans' ) );
		}
		$target = Jobs::target( (int) $job['target_row_id'] );
		if ( ! is_array( $target ) ) {
			return self::result( 'missing_source', __( 'Không còn bài nguồn.', 'trans' ), $job_id );
		}
		$source_id = (int) $target['source_id'];
		if ( $source_id <= 0 || ! user_can( $user_id, 'edit_post', $source_id ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền hủy job này.', 'trans' ), $job_id );
		}
		if ( Jobs::RUNNING === (string) $job['status'] ) {
			return self::result(
				'running',
				__( 'Job đang chạy — không hủy được. Hãy đợi xong hoặc xem kết quả trên Hàng đợi.', 'trans' ),
				$job_id,
				(int) ( $target['target_id'] ?? 0 ),
				Jobs::RUNNING
			);
		}
		if ( ! Jobs::is_cancellable( $job ) ) {
			return self::result(
				'not_cancellable',
				__( 'Chỉ hủy được job đang chờ hoặc chờ thử lại.', 'trans' ),
				$job_id,
				(int) ( $target['target_id'] ?? 0 ),
				(string) $job['status']
			);
		}
		if ( ! Jobs::cancel_waiting( $job_id ) ) {
			$fresh = Jobs::job( $job_id );
			$status = is_array( $fresh ) ? (string) $fresh['status'] : '';
			if ( Jobs::RUNNING === $status ) {
				return self::result(
					'running',
					__( 'Job vừa được worker nhận — không hủy kịp.', 'trans' ),
					$job_id,
					(int) ( $target['target_id'] ?? 0 ),
					Jobs::RUNNING
				);
			}

			return self::result( 'cancel_failed', __( 'Không hủy được job. Hãy làm mới trang.', 'trans' ), $job_id );
		}
		$group_id = (int) ( $job['group_id'] ?? 0 );
		if ( $group_id > 0 ) {
			QueueGroups::sync_counters( $group_id );
		}

		return self::result(
			'cancelled',
			__( 'Đã hủy job. Có thể xếp lại từ tab Chưa có bản Anh.', 'trans' ),
			$job_id,
			(int) ( $target['target_id'] ?? 0 ),
			Jobs::FAILED
		);
	}

	/**
	 * Thử lại thủ công — không watchdog. Đi qua giới hạn hàng chờ.
	 *
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	public static function manual_retry( int $job_id, int $user_id ): array {
		$job = Jobs::job( $job_id );
		if ( ! is_array( $job ) ) {
			return self::result( 'missing', __( 'Không tìm thấy job.', 'trans' ) );
		}

		$target = Jobs::target( (int) $job['target_row_id'] );
		if ( ! is_array( $target ) ) {
			return self::result( 'missing_source', __( 'Không còn bài nguồn.', 'trans' ), $job_id );
		}
		$source_id = (int) $target['source_id'];

		// Chống double-click: đã có job mở (kể cả vừa thử lại) → trả job hiện tại.
		$open = Jobs::open_for_source( $source_id );
		if ( is_array( $open ) ) {
			if ( (int) $open['id'] !== $job_id || ! in_array( $open['status'], array( Jobs::CONFLICT, Jobs::RECONCILE ), true ) ) {
				return self::open_job_result( $open, __( 'Đã có job trạng thái %s.', 'trans' ) );
			}
			// An explicit retry is not permission to discard or adopt an ambiguous draft.
			$linked = Languages::resolve()->translation( $source_id, SiteStatus::TARGET_SLUG );
			$has_link = null !== $linked && get_post( $linked );
			$gate = self::gate_source( $source_id, $user_id, (bool) $has_link );
			if ( null !== $gate ) { return $gate; }
			if ( $has_link && ! user_can( $user_id, 'edit_post', $linked ) ) {
				return self::result( 'forbidden', __( 'Bạn không có quyền sửa bản Anh.', 'trans' ), $job_id );
			}
			if ( ! $has_link ) {
				$source = get_post( $source_id );
				$token = (string) ( $open['run_token'] ?? '' );
				$ids = '' === $token ? array() : Jobs::posts_for_run( $token );
				$stored = (int) ( $target['target_id'] ?? 0 );
				if ( $stored && get_post( $stored ) ) { $ids[] = $stored; }
				$ids = array_values( array_unique( $ids ) );
				$draft = $ids[0] ?? 0;
				if ( ! $source instanceof \WP_Post || TRANS_POLICY_VERSION !== $open['policy_version'] || ! hash_equals( (string) $open['source_hash'], Fingerprint::of_source( $source ) )
					|| count( $ids ) > 1 || ( $draft && ( '' === $token
						|| (int) get_post_meta( $draft, '_trans_source_id', true ) !== $source_id
						|| (string) get_post_meta( $draft, '_trans_relations_done', true ) !== $token ) ) ) {
					return self::result( 'review_required', __( 'Cần kiểm tra nháp hiện có và liên kết đúng trong Polylang trước khi thử lại. Không tạo bản trùng.', 'trans' ), $job_id, $draft, $open['status'] );
				}
			}
			if ( ! Jobs::release_review( $open ) ) {
				return self::result( 'in_progress', __( 'Trạng thái job vừa thay đổi. Hãy làm mới.', 'trans' ), $job_id );
			}
			$job = Jobs::job( $job_id ) ?? $job;
		}

		if ( Jobs::can_recreate_completed( $job, $target ) ) {
			return self::attempt( $source_id, $user_id );
		}

		if ( ! Jobs::is_manual_retryable( $job ) ) {
			return self::result( 'not_retryable', __( 'Chỉ thử lại job đã kết thúc lỗi hoặc tạo lại khi bản Anh đã bị xóa hẳn.', 'trans' ), $job_id, 0, (string) $job['status'] );
		}

		$map    = Languages::resolve();
		$linked = $map->translation( $source_id, SiteStatus::TARGET_SLUG );
		if ( null !== $linked && get_post( $linked ) ) {
			return self::propose( $source_id, $user_id );
		}

		return self::attempt( $source_id, $user_id );
	}

	/**
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}|null
	 */
	private static function gate_source( int $post_id, int $user_id, bool $for_propose ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! Capabilities::supports_post_type( $post->post_type ) ) {
			return self::result( 'invalid_post', __( 'Chỉ nhận bài viết, trang hoặc UX Block được hỗ trợ.', 'trans' ) );
		}
		if ( in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			return self::result( 'invalid_post', __( 'Bài đang ở thùng rác hoặc chưa được lưu.', 'trans' ) );
		}

		$type = get_post_type_object( $post->post_type );
		if ( ! $type || ! user_can( $user_id, 'edit_post', $post_id ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bài nguồn hoặc tạo bài đích.', 'trans' ) );
		}
		if ( $for_propose ) {
			if ( ! user_can( $user_id, $type->cap->edit_posts ) ) {
				return self::result( 'forbidden', __( 'Bạn không có quyền sửa bài nguồn hoặc bản đích.', 'trans' ) );
			}
		} elseif ( ! user_can( $user_id, $type->cap->create_posts ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bài nguồn hoặc tạo bài đích.', 'trans' ) );
		}

		$map   = Languages::resolve();
		$ready = $map->readiness();
		if ( ! $ready['ok'] ) {
			return self::result( 'not_ready', implode( ' ', $ready['reasons'] ) );
		}
		if ( SiteStatus::SOURCE_SLUG !== $map->language( $post_id ) ) {
			return self::result(
				'wrong_language',
				$for_propose
					? __( 'Chỉ tạo đề xuất từ bài tiếng Việt.', 'trans' )
					: sprintf(
						/* translators: %s: source slug. */
						__( 'Bài chưa được gán tiếng Việt (slug %s).', 'trans' ),
						SiteStatus::SOURCE_SLUG
					)
			);
		}

		return null;
	}

	/**
	 * @return string|array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	private static function fingerprint_or_block() {
		if ( FakeProvider::enabled() ) {
			return FakeProvider::JOB_FINGERPRINT;
		}
		$block = Credentials::configuration_block();
		if ( null !== $block ) {
			return self::result( $block['code'], $block['message'] );
		}

		return Credentials::job_fingerprint();
	}

	/**
	 * @param array<string, mixed> $open
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	private static function open_job_result( array $open, string $template, int $fallback_target = 0 ): array {
		$target = Jobs::target( (int) $open['target_row_id'] );
		$stored = (string) ( $open['provider_fingerprint'] ?? '' );
		$fp     = FakeProvider::enabled() ? FakeProvider::JOB_FINGERPRINT : Credentials::job_fingerprint();
		if ( FakeProvider::JOB_FINGERPRINT !== $fp && '' !== $fp && '' !== $stored && FakeProvider::JOB_FINGERPRINT !== $stored && ! hash_equals( $stored, $fp ) && in_array( (string) $open['status'], array( Jobs::PENDING, Jobs::RETRY ), true ) ) {
			Jobs::rebind( (int) $open['id'], $fp );
			return self::result(
				'queued',
				__( 'Cấu hình provider đã đổi. Job được xếp lại với cấu hình mới và chưa gửi bằng cấu hình cũ.', 'trans' ),
				(int) $open['id'],
				(int) ( $target['target_id'] ?? $fallback_target ),
				Jobs::PENDING
			);
		}

		return self::result(
			'in_progress',
			sprintf( $template, (string) $open['status'] ),
			(int) $open['id'],
			(int) ( $target['target_id'] ?? $fallback_target ),
			(string) $open['status']
		);
	}

	private static function run_direct( \WP_Post $post, string $fingerprint, int $user_id, int $linked ): array {
		$source_id = (int) $post->ID;
		$target_id = Jobs::ensure_target( $post->post_type, $source_id );
		if ( $target_id <= 0 ) {
			return self::result( 'failed', __( 'Không tạo được bản ghi điều phối.', 'trans' ) );
		}
		$kind = $linked ? Jobs::KIND_PROPOSE : Jobs::KIND_TRANSLATE;
		$job  = Jobs::start_direct( $target_id, Fingerprint::of_source( $post ), $fingerprint, $user_id, $kind );
		if ( ! $job ) {
			return self::result( 'failed', __( 'Không thể bắt đầu dịch trực tiếp. Kiểm tra tác vụ hiện có.', 'trans' ) );
		}
		if ( $linked > 0 ) {
			Jobs::remember_draft( $target_id, $linked );
		}
		$done = Worker::execute_direct( $job );
		$fresh = Jobs::job( (int) $job['id'] );
		$target = Languages::resolve()->translation( $source_id, SiteStatus::TARGET_SLUG );
		return self::result( $done['code'], (string) ( $fresh['error_message'] ?? '' ), (int) $job['id'], (int) $target, $done['status'] );
	}

	/**
	 * @return array{code: string, message: string, job_id: int, target_post_id: int, job_status: string}
	 */
	private static function create_job( \WP_Post $post, string $fingerprint, int $user_id, bool $reopen_terminal, int $group_id = 0, int $linked = 0 ): array {
		$target_row_id = Jobs::ensure_target( $post->post_type, (int) $post->ID );
		if ( $target_row_id <= 0 ) {
			return self::result( 'failed', __( 'Không tạo được bản ghi điều phối.', 'trans' ) );
		}
		if ( $linked > 0 ) {
			Jobs::remember_draft( $target_row_id, $linked );
		}

		$job = Jobs::queue(
			$target_row_id,
			Fingerprint::of_source( $post ),
			$fingerprint,
			$reopen_terminal,
			array(
				'requested_by' => $user_id,
				'group_id'     => $group_id,
				'request_kind' => $reopen_terminal ? Jobs::KIND_PROPOSE : Jobs::KIND_TRANSLATE,
			)
		);
		if ( ! is_array( $job ) ) {
			return self::result( 'failed', $reopen_terminal ? __( 'Không tạo được job đề xuất.', 'trans' ) : __( 'Không tạo được job.', 'trans' ) );
		}

		$schedule = null;
		// Nhóm: trì hoãn activate đến sau unlock (attempt_group). Lẻ: kích ngay, không chạy Worker inline.
		if ( 0 === $group_id && ( Jobs::PENDING === $job['status'] || Jobs::RETRY === $job['status'] ) ) {
			$schedule = Queue::activate_worker();
		}
		if ( $group_id > 0 ) {
			QueueGroups::sync_counters( $group_id );
		}

		if ( ! $reopen_terminal && Jobs::COMPLETED === $job['status'] ) {
			$linked_now = Languages::resolve()->translation( (int) $post->ID, SiteStatus::TARGET_SLUG );
			if ( ! $linked_now || ! get_post( $linked_now ) || 'trash' === get_post_status( $linked_now ) ) {
				return self::result( 'review_required', __( 'Job cũ đã hoàn thành nhưng chưa xác nhận được bản Anh đã xóa hẳn. Kiểm tra liên kết Polylang trước khi tạo lại.', 'trans' ), (int) $job['id'] );
			}
		}

		$code = Jobs::COMPLETED === $job['status']
			? 'linked'
			: ( in_array( (string) $job['status'], array( Jobs::PENDING, Jobs::RETRY ), true ) ? 'queued' : 'in_progress' );
		$target = Jobs::target( $target_row_id );

		$message = $reopen_terminal
			? __( 'Đã xếp hàng tạo đề xuất cập nhật bản Anh.', 'trans' )
			: ( Jobs::PENDING === $job['status']
				? __( 'Đã đưa bài vào hàng đợi.', 'trans' )
				: sprintf(
					/* translators: %s: job status. */
					__( 'Job hiện ở trạng thái %s.', 'trans' ),
					(string) $job['status']
				) );

		// Job đã lưu nhưng hẹn lịch lỗi — không yêu cầu bấm dịch lại.
		if (
			'queued' === $code
			&& is_array( $schedule )
			&& empty( $schedule['ok'] )
			&& 'schedule_failed' === (string) ( $schedule['code'] ?? '' )
		) {
			$code    = 'queued_no_schedule';
			$message = __( 'Đã xếp hàng, chưa hẹn được worker. Job vẫn trong hàng đợi; có thể xử lý bằng WP-CLI: wp trans work --limit=5. Không cần bấm dịch lại.', 'trans' );
		}

		return self::result(
			$code,
			$message,
			(int) $job['id'],
			$linked > 0 ? $linked : ( ( ! empty( $target['target_id'] ) && get_post( (int) $target['target_id'] ) ) ? (int) $target['target_id'] : 0 ),
			(string) $job['status']
		);
	}

	/**
	 * @return array{post_id: int, action: string, code: string, message: string, job_id: int}
	 */
	private static function plan_group_item( int $post_id, int $user_id, string $mode ): array {
		$base = array(
			'post_id' => $post_id,
			'action'  => 'skip',
			'code'    => '',
			'message' => '',
			'job_id'  => 0,
		);
		$gate = self::gate_source( $post_id, $user_id, QueueGroups::MODE_PROPOSE === $mode );
		if ( null !== $gate ) {
			return array_merge( $base, array(
				'code'    => $gate['code'],
				'message' => $gate['message'],
				'job_id'  => $gate['job_id'],
			) );
		}

		$map    = Languages::resolve();
		$linked = $map->translation( $post_id, SiteStatus::TARGET_SLUG );
		$open   = Jobs::open_for_source( $post_id );
		if ( is_array( $open ) ) {
			return array_merge( $base, array(
				'code'    => 'in_progress',
				'message' => sprintf(
					/* translators: %s: job status. */
					__( 'Đã có job trạng thái %s.', 'trans' ),
					(string) $open['status']
				),
				'job_id'  => (int) $open['id'],
			) );
		}

		if ( QueueGroups::MODE_MISSING === $mode ) {
			if ( null !== $linked ) {
				$linked_post = get_post( $linked );
				$blocked = ! $linked_post || 'trash' === $linked_post->post_status;
				return array_merge( $base, array(
					'code'    => $blocked ? 'review_required' : 'already_translated',
					'message' => $blocked
						? __( 'Bản Anh đang trong thùng rác hoặc liên kết không hợp lệ. Kiểm tra trước khi tạo lại.', 'trans' )
						: __( 'Đã có bản tiếng Anh.', 'trans' ),
				) );
			}

			return array(
				'post_id' => $post_id,
				'action'  => 'enqueue',
				'code'    => 'enqueue',
				'message' => '',
				'job_id'  => 0,
			);
		}

		if ( null === $linked || ! get_post( $linked ) ) {
			return array_merge( $base, array(
				'code'    => 'no_target',
				'message' => __( 'Chưa có bản tiếng Anh để đề xuất.', 'trans' ),
			) );
		}
		$pending = Proposals::pending_for_target( $linked );
		if ( null !== $pending ) {
			return array_merge( $base, array(
				'code'    => 'proposal_pending',
				'message' => __( 'Đã có đề xuất chờ duyệt.', 'trans' ),
				'job_id'  => (int) ( $pending['job_id'] ?? 0 ),
			) );
		}

		return array(
			'post_id' => $post_id,
			'action'  => 'enqueue',
			'code'    => 'enqueue',
			'message' => '',
			'job_id'  => 0,
		);
	}

	/**
	 * @param list<array<string, mixed>> $skipped
	 * @return array{ok: bool, code: string, message: string, group_id: int, queued: list<array<string, mixed>>, skipped: list<array<string, mixed>>, slots_free: int, need_slots: int}
	 */
	private static function group_fail( string $code, string $message, array $skipped = array(), int $free = 0, int $need = 0 ): array {
		return array(
			'ok'         => false,
			'code'       => $code,
			'message'    => $message,
			'group_id'   => 0,
			'queued'     => array(),
			'skipped'    => $skipped,
			'slots_free' => $free > 0 ? $free : Queue::slots_free(),
			'need_slots' => $need,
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
