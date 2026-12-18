<?php
/**
 * Worker dùng chung cho cron và WP-CLI.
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
 * Dừng có chủ đích giữa các bước khi test mô phỏng sự cố.
 */
final class WorkerInterrupt extends \RuntimeException {
}

/**
 * Claim một job, tạo tối đa một nháp, rồi liên kết ngôn ngữ.
 */
final class Worker {

	/** @var array<int,string> Active claims include the parent while translating nested blocks. */
	private static array $claims = array();

	public static function renew_claims(): bool {
		if ( class_exists( TermJobs::class ) && ! TermJobs::active_claim_valid() ) {
			return false;
		}
		foreach ( self::$claims as $id => $token ) {
			if ( ! Jobs::renew_claim( $id, $token ) ) {
				return false;
			}
		}
		return true;
	}

	private static bool $direct = false;

	public static function is_direct(): bool {
		return self::$direct;
	}

	/** Share the translation pipeline without polling, scheduling or marking a background runner. */
	public static function execute_direct( array $job ): array {
		$previous = self::$direct;
		self::$direct = true;
		try {
			return self::process_claimed( $job );
		} finally {
			self::$direct = $previous;
		}
	}

	/**
	 * @return list<array{id: int, status: string, code: string}>
	 */
	public static function run( int $limit ): array {
		$budget_jobs = max( 1, min( 20, $limit ) );
		$budget_sec  = max( 5, min( 120, (int) apply_filters( 'trans_worker_time_budget', 25 ) ) );

		return self::run_with_budget( $budget_jobs, $budget_sec );
	}

	/**
	 * @return list<array{id: int, status: string, code: string}>
	 */
	public static function run_with_budget( int $limit, int $seconds ): array {
		Schema::migrate();
		$limit     = max( 1, min( 20, $limit ) );
		$deadline  = time() + max( 5, $seconds );
		$results   = array();
		Queue::mark_runner( Queue::detect_runner_source() );

		try {
			for ( $index = 0; $index < $limit; $index++ ) {
				if ( time() >= $deadline || Queue::paused() || RateLimiter::cooldown_remaining() > 0 ) {
					break;
				}
				$job = Jobs::claim();
				if ( null === $job ) {
					break;
				}
				// wp-cron removes single events before executing them. Arm recovery before HTTP.
				self::arm_recovery();
				try {
					$results[] = self::process_claimed( $job );
				} catch ( WorkerInterrupt $interrupt ) {
					$results[] = array(
						'id'     => (int) $job['id'],
						'status' => 'interrupted',
						'code'   => $interrupt->getMessage(),
					);
				}
			}

		} finally {
			Queue::schedule_if_needed();
		}

		return $results;
	}

	/**
	 * Xử lý đúng một job theo ID (tránh claim nhầm job trang khi dịch UX Block lồng).
	 *
	 * @return array{id: int, status: string, code: string}|null
	 */
	public static function run_job( int $job_id ): ?array {
		Schema::migrate();
		$peek = Jobs::job( $job_id );
		if ( is_array( $peek ) && ! BatchExecution::may_run_nested( $peek ) ) {
			return null;
		}
		$job = Jobs::claim_id( $job_id );
		if ( null === $job ) {
			return null;
		}
		Queue::mark_runner( Queue::detect_runner_source() );
		try {
			self::arm_recovery();
			return self::process_claimed( $job );
		} catch ( WorkerInterrupt $interrupt ) {
			return array(
				'id'     => (int) $job['id'],
				'status' => 'interrupted',
				'code'   => $interrupt->getMessage(),
			);
		} finally {
			Queue::schedule_if_needed();
		}
	}

	private static function arm_recovery(): void {
		if ( apply_filters( 'trans_schedule_queue', true ) && ! wp_next_scheduled( Queue::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + Jobs::lease_seconds() + 1, Queue::CRON_HOOK );
		}
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array{id: int, status: string, code: string}
	 */
	private static function process_claimed( array $job ): array {
		try {
			return JobLog::track( $job, static fn() => self::run_claimed( $job ) );
		} catch ( WorkerInterrupt $interrupt ) {
			throw $interrupt;
		} catch ( \Throwable $e ) {
			// Even the failure handler can fail (for example, DB disconnect).
			// The durable lease handles recovery; don't abort the rest of the pass.
			error_log( 'Trans: claim interrupted (' . get_class( $e ) . ')' );
			return self::done( $job, 'interrupted', 'worker_exception' );
		}
	}

	private static function run_claimed( array $job ): array {
		$requester = (int) ( $job['requested_by'] ?? 0 );
		$batch_id  = (int) ( $job['batch_id'] ?? 0 );
		$pushed    = false;
		$prev_user = get_current_user_id();
		$parent    = BatchExecution::suspend();
		$id        = (int) $job['id'];
		try {
			if ( $requester > 0 ) {
				BatchDispatch::push_context( $batch_id, $requester );
				$pushed = true;
				wp_set_current_user( $requester );
			}
			$gate = BatchExecution::begin( $job );
			if ( ! $gate['ok'] ) {
				$code = $gate['code'];
				$done = 'batch_paused' === $code
					? self::defer( $job, $code, $gate['message'], 120 )
					: self::stop( $job, Jobs::FAILED, $code, $gate['message'] );
			} elseif ( $requester > 0 && ! self::requester_may_run( $job, $requester ) ) {
				$done = self::stop( $job, Jobs::FAILED, 'forbidden', __( 'Người yêu cầu không còn quyền trên nguồn/đích.', 'trans' ) );
			} else {
				self::$claims[ $id ] = (string) $job['claim_token'];
				try {
					$done = ! self::renew_claims()
						? self::done( $job, Jobs::RUNNING, 'lost_claim' )
						: self::process( $job );
				} finally {
					unset( self::$claims[ $id ] );
				}
			}
			self::sync_outcome( $job );
			return $done;
		} catch ( WorkerInterrupt $interrupt ) {
			throw $interrupt;
		} catch ( \Throwable $e ) {
			// Never replay a potentially billable request or partial write just because PHP threw.
			JobLog::exception( $e );
			$fresh = Jobs::job( $id );
			if ( $fresh && Jobs::RUNNING !== $fresh['status'] ) {
				return self::done( $job, $fresh['status'], (string) $fresh['result_code'] );
			}
			$done = self::stop( $job, Jobs::FAILED, 'worker_exception', __( 'Worker gặp lỗi. Kiểm tra nhật ký và bản đích trước khi thử lại.', 'trans' ) );
			try {
				self::sync_outcome( $job );
			} catch ( \Throwable $ignored ) {
				JobLog::note( array( 'counter_sync_failed' => true ) );
			}
			return $done;
		} finally {
			BatchExecution::end();
			self::restore_actor( $pushed, $prev_user );
			BatchExecution::restore( $parent );
		}
	}

	private static function sync_outcome( array $job ): void {
		BatchDispatch::sync_item_from_job( (int) $job['id'] );
		$batch_id = (int) ( $job['batch_id'] ?? 0 );
		if ( $batch_id > 0 ) {
			BatchDispatch::sync_counters( $batch_id );
			BatchDispatch::maybe_complete_public( $batch_id );
		}
		self::sync_group( $job );
	}

	private static function defer( array $job, string $code, string $message, int $delay, bool $count = false ): array {
		if ( ! Jobs::defer_retry( $job, $code, $message, $delay, $count ) ) {
			return self::done( $job, Jobs::RUNNING, 'lost_claim' );
		}
		JobLog::note( array( 'retry_delay_seconds' => $delay, 'message' => $message ) );
		return self::done( $job, Jobs::RETRY, $code );
	}

	private static function rate_limit_delay( array $job, string $code ): int {
		$retries = (int) ( $job['auto_retries'] ?? 0 );
		if ( 'rate_limit' !== $code || self::is_direct() || ! empty( $job['batch_id'] )
			|| Jobs::KIND_TRANSLATE !== Jobs::request_kind_of( $job ) || $retries >= Jobs::MAX_AUTO_RETRIES ) {
			return 0;
		}
		return max( 60 * ( 2 ** $retries ), RateLimiter::cooldown_remaining() );
	}

	public static function cron(): void {
		$jobs = max( 1, min( 10, (int) apply_filters( 'trans_cron_job_limit', 3 ) ) );
		$results = self::run_with_budget( $jobs, (int) apply_filters( 'trans_worker_time_budget', 25 ) );
		if ( $results && RateLimiter::cooldown_remaining() === 0 && wp_doing_cron() && Jobs::has_claimable_now() && apply_filters( 'trans_schedule_queue', true ) ) {
			// Core releases doing_cron after the hook. Hand off only after this pass made progress.
			add_action( 'shutdown', array( self::class, 'continue_cron' ), 99 );
		}
	}

	public static function continue_cron(): void {
		if ( Queue::paused() || RateLimiter::cooldown_remaining() > 0 || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || get_transient( 'doing_cron' ) || ! Jobs::has_claimable_now() ) {
			return;
		}
		$url = site_url( 'wp-cron.php' );
		$url = Queue::filter_cron_request_loopback( array( 'url' => $url ) )['url'];
		wp_remote_post( $url, array( 'blocking' => false, 'timeout' => 0.5, 'redirection' => 0 ) );
	}

	/**
	 * @param array<string, mixed> $job
	 */
	private static function requester_may_run( array $job, int $user_id ): bool {
		$target = Jobs::target( (int) $job['target_row_id'] );
		if ( ! is_array( $target ) ) {
			return false;
		}
		$source_id = (int) $target['source_id'];
		if ( $source_id <= 0 || ! user_can( $user_id, 'edit_post', $source_id ) ) {
			return false;
		}
		$map    = Languages::resolve();
		$linked = $map->translation( $source_id, SiteStatus::TARGET_SLUG );
		if ( null !== $linked && get_post( $linked ) && ! user_can( $user_id, 'edit_post', $linked ) ) {
			return false;
		}

		return true;
	}

	private static function restore_actor( bool $pushed, int $prev_user ): void {
		if ( $pushed ) {
			BatchDispatch::pop_context();
			wp_set_current_user( $prev_user );
		}
	}

	/**
	 * @param array<string, mixed> $job
	 */
	private static function sync_group( array $job ): void {
		$group_id = (int) ( $job['group_id'] ?? 0 );
		if ( $group_id > 0 ) {
			QueueGroups::sync_counters( $group_id );
		}
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array{id: int, status: string, code: string}
	 */
	private static function process( array $job ): array {
		if ( (int) ( $job['auto_retries'] ?? 0 ) > Jobs::MAX_AUTO_RETRIES ) {
			return self::stop( $job, Jobs::FAILED, 'recovery_limit', __( 'Đã hết số lần tự phục hồi. Kiểm tra bản đích và nhật ký trước khi thử lại.', 'trans' ) );
		}
		// Proposals deliberately bypass the cache. After a crash the API or proposal
		// may already have succeeded; never silently generate a second proposal.
		if ( (int) ( $job['auto_retries'] ?? 0 ) > 0 && Jobs::KIND_PROPOSE === Jobs::request_kind_of( $job ) ) {
			return self::stop( $job, Jobs::FAILED, 'proposal_interrupted', __( 'Lần dịch lại trước bị gián đoạn. Kiểm tra đề xuất đã lưu trước khi thử lại.', 'trans' ) );
		}
		$target = Jobs::target( (int) $job['target_row_id'] );
		$source = $target ? get_post( (int) $target['source_id'] ) : null;
		if ( ! $target || ! $source instanceof \WP_Post ) {
			return self::stop( $job, Jobs::FAILED, 'missing_source', __( 'Không còn bài nguồn.', 'trans' ) );
		}

		$token = (string) ( $job['run_token'] ?? '' );
		if ( '' === $token ) {
			$token = Jobs::token();
			if ( ! Jobs::set_run_token( $job, $token ) ) {
				return self::done( $job, Jobs::RUNNING, 'lost_claim' );
			}
			$job['run_token'] = $token;
		}
		self::checkpoint( 'after_run_token', $job );

		$map      = Languages::resolve();
		$existing = $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG );
		$stored   = (int) ( $target['target_id'] ?? 0 );
		if ( Jobs::KIND_PROPOSE === Jobs::request_kind_of( $job ) && null !== $existing && $stored === $existing && get_post( $existing ) ) {
			return self::process_proposal( $job, $source, $existing );
		}
		if ( Jobs::KIND_PROPOSE === Jobs::request_kind_of( $job ) ) {
			return self::stop( $job, Jobs::CONFLICT, 'mapping_changed', __( 'Đích của đề xuất không còn đúng mapping. Không tạo bản dịch thay thế.', 'trans' ) );
		}

		$draft_ids = self::known_drafts( $target, $token );
		if ( count( $draft_ids ) > 1 ) {
			return self::stop( $job, Jobs::RECONCILE, 'ambiguous_draft', __( 'Có nhiều hơn một nháp cùng mã phiên. Không tạo thêm bài.', 'trans' ) );
		}

		$draft_id = $draft_ids[0] ?? 0;
		if ( $draft_id <= 0 ) {
			$ready = $map->readiness();
			if ( ! $ready['ok'] ) {
				return self::stop( $job, Jobs::FAILED, 'not_ready', implode( ' ', $ready['reasons'] ) );
			}
			if ( SiteStatus::SOURCE_SLUG !== $map->language( (int) $source->ID ) ) {
				return self::stop( $job, Jobs::FAILED, 'wrong_language', __( 'Bài nguồn không còn là tiếng Việt.', 'trans' ) );
			}
			if ( Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
				return self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi sau khi xếp hàng. Job quá hạn.', 'trans' ) );
			}

			if ( null !== $existing ) {
				return self::stop( $job, Jobs::CONFLICT, 'mapping_exists', __( 'Đã có bản tiếng Anh khác trong mapping.', 'trans' ) );
			}

			$translated = self::translate_for_job( $job, $source );
			Jobs::remember_report( $job, (int) $translated['segments'], (int) $translated['cache_hits'], (int) $translated['http_requests'] );
			if ( ! $translated['ok'] ) {
				// Only an explicit rate limit, on a cacheable single queued translation,
				// merits another delayed job attempt. Other failures can be billable.
				if ( 'rate_wait' === $translated['code'] && ! self::is_direct() && empty( $job['batch_id'] ) && Jobs::KIND_TRANSLATE === Jobs::request_kind_of( $job ) ) {
					return self::defer( $job, 'rate_wait', $translated['message'], max( 5, RateLimiter::wait_remaining() ), false );
				}
				$delay = self::rate_limit_delay( $job, (string) $translated['code'] );
				if ( $delay > 0 ) {
					return self::defer( $job, 'rate_limit', $translated['message'], $delay, true );
				}
				return self::stop( $job, Jobs::FAILED, $translated['code'], $translated['message'] );
			}

			if ( ! self::renew_claims() ) {
				return self::done( $job, Jobs::RUNNING, 'lost_claim' );
			}
			wp_cache_delete( (int) $source->ID, 'posts' );
			$source = get_post( (int) $source->ID );
			if ( ! $source instanceof \WP_Post || Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
				return self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi trong lúc dịch. Chưa tạo nháp.', 'trans' ) );
			}
			$draft_id = self::insert_draft( $source, $token, $translated );
			if ( $draft_id <= 0 ) {
				return self::stop( $job, Jobs::FAILED, 'insert_failed', __( 'Không tạo được bản nháp.', 'trans' ) );
			}
			self::store_attachment_alts( $source, $draft_id, $translated );

			// Rank Math: biên tập tay — không dịch/ghi SEO trong luồng dịch lẻ.
			$prompt     = (int) $translated['prompt_tokens'];
			$completion = (int) $translated['completion_tokens'];
			$segments   = (int) $translated['segments'];
			$hits       = (int) $translated['cache_hits'];
			$requests   = (int) $translated['http_requests'];
			Jobs::remember_report( $job, $segments, $hits, $requests );

			$translated_warnings = is_array( $translated['warnings'] ?? null ) ? $translated['warnings'] : array();
			update_post_meta(
				$draft_id,
				'_trans_usage',
				array(
					'prompt_tokens'     => $prompt,
					'completion_tokens' => $completion,
					'model'             => Translator::MODE_FAKE === (string) ( $translated['mode'] ?? '' ) ? '' : Settings::stored_values()['model'],
					'segments'          => $segments,
					'cache_hits'        => $hits,
					'http_requests'     => $requests,
					'mode'              => (string) ( $translated['mode'] ?? '' ),
					'keyword_suggestions' => $translated['document_context']['preferred_terms'] ?? array(),
				)
			);
			// Glossary vs shortcode lạ — Relations bổ sung cảnh báo UX Block vào meta cấu trúc.
			Warnings::store( $draft_id, $translated_warnings );
			Relations::apply_after_draft( $source, $draft_id, $token );
			if ( ! self::renew_claims() ) {
				return self::done( $job, Jobs::RUNNING, 'lost_claim' );
			}
			update_post_meta( $draft_id, '_trans_relations_done', $token );
			Jobs::remember_draft( (int) $target['id'], $draft_id );
		} else {
			// Nháp dở / resume: kiểm tra lại chất lượng trước khi liên kết.
			$mode  = FakeProvider::job_is_fake( $job ) ? Translator::MODE_FAKE : Translator::MODE_LIVE;
			$draft = get_post( $draft_id );
			if ( ! $draft instanceof \WP_Post ) {
				return self::stop( $job, Jobs::FAILED, 'missing_draft', __( 'Không còn bản nháp để tiếp tục.', 'trans' ) );
			}
			if ( (int) get_post_meta( $draft_id, '_trans_source_id', true ) !== (int) $source->ID
				|| (string) get_post_meta( $draft_id, '_trans_run_token', true ) !== $token
				|| 'trash' === $draft->post_status ) {
				return self::stop( $job, Jobs::RECONCILE, 'draft_identity_changed', __( 'Không xác minh được nháp thuộc phiên dịch này. Giữ nguyên bản đích.', 'trans' ) );
			}
			if ( Translator::MODE_FAKE === $mode && ! FakeProvider::enabled() ) {
				return self::stop( $job,
					Jobs::FAILED,
					'fake_provider_blocked',
					__( 'Nháp FakeProvider nhưng worker vận hành không cho phép FakeProvider. Giữ nháp, không liên kết.', 'trans' ) );
			}
			$gate = TranslationQuality::check_draft_pair( $source, $draft, $mode );
			if ( ! $gate['ok'] ) {
				return self::stop( $job, Jobs::FAILED, $gate['code'], $gate['message'] );
			}
			if ( $existing !== $draft_id && (string) get_post_meta( $draft_id, '_trans_relations_done', true ) !== $token ) {
				// A crash before this checkpoint may have left a partially initialized draft.
				// Do not link it or rerun AI automatically.
				return self::stop( $job, Jobs::RECONCILE, 'draft_incomplete', __( 'Nháp chưa hoàn tất bước cấu trúc. Kiểm tra và hoàn tất thủ công.', 'trans' ) );
			}
			Jobs::remember_draft( (int) $target['id'], $draft_id );
		}

		self::checkpoint( 'after_insert', array( 'job' => $job, 'draft_id' => $draft_id ) );

		wp_cache_delete( (int) $source->ID, 'posts' );
		$source = get_post( (int) $source->ID );
		if ( ! $source instanceof \WP_Post || Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
			return self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi trước khi ghi xong. Job quá hạn.', 'trans' ) );
		}

		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			return self::stop( $job, Jobs::RECONCILE, 'link_not_ready', __( 'Đã có nháp nhưng Polylang chưa sẵn sàng để liên kết.', 'trans' ) );
		}
		if ( SiteStatus::SOURCE_SLUG !== $map->language( (int) $source->ID ) ) {
			return self::stop( $job, Jobs::FAILED, 'wrong_language', __( 'Bài nguồn không còn là tiếng Việt.', 'trans' ) );
		}

		$mapped = $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG );
		if ( null !== $mapped && $mapped !== $draft_id ) {
			return self::stop( $job, Jobs::CONFLICT, 'mapping_changed', __( 'Mapping tiếng Anh đã trỏ tới bài khác trong lúc chạy.', 'trans' ) );
		}

		if ( ! self::renew_claims() ) {
			return self::done( $job, Jobs::RUNNING, 'lost_claim' );
		}
		if ( $mapped !== $draft_id && ! $map->link( (int) $source->ID, $draft_id ) ) {
			return self::stop( $job, Jobs::RECONCILE, 'link_failed', __( 'Chưa liên kết được Polylang. Giữ nháp để đối chiếu, không tạo bài mới.', 'trans' ) );
		}
		self::checkpoint( 'after_link', array( 'job' => $job, 'draft_id' => $draft_id ) );

		$confirmed = $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG );
		if ( $confirmed !== $draft_id ) {
			return self::stop( $job, Jobs::CONFLICT, 'mapping_changed', __( 'Mapping sau khi liên kết không còn trỏ tới nháp này.', 'trans' ) );
		}
		if ( ! self::renew_claims() ) {
			return self::done( $job, Jobs::RUNNING, 'lost_claim' );
		}

		if ( ! self::publish_slug( $draft_id, $token ) ) {
			return self::stop( $job, Jobs::RECONCILE, 'draft_finalize_failed', __( 'Đã liên kết nháp nhưng chưa hoàn tất URL. Kiểm tra bản đích.', 'trans' ) );
		}
		$draft = get_post( $draft_id );
		Jobs::remember_hashes(
			(int) $target['id'],
			Fingerprint::of_source( $source ),
			$draft instanceof \WP_Post ? Fingerprint::of_target( $draft ) : ''
		);
		return self::stop( $job, Jobs::COMPLETED, 'draft_created', '' );
	}

	/**
	 * Dịch lại vào đề xuất — giữ nguyên ID/URL bản Anh.
	 *
	 * @param array<string, mixed> $job
	 * @return array{id: int, status: string, code: string}
	 */
	private static function process_proposal( array $job, \WP_Post $source, int $target_post_id ): array {
		$target_post = get_post( $target_post_id );
		if ( ! $target_post instanceof \WP_Post ) {
			return self::stop( $job, Jobs::FAILED, 'missing_target', __( 'Không còn bản tiếng Anh để đề xuất.', 'trans' ) );
		}

		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			return self::stop( $job, Jobs::FAILED, 'not_ready', implode( ' ', $map->readiness()['reasons'] ) );
		}
		if ( SiteStatus::SOURCE_SLUG !== $map->language( (int) $source->ID ) ) {
			return self::stop( $job, Jobs::FAILED, 'wrong_language', __( 'Bài nguồn không còn là tiếng Việt.', 'trans' ) );
		}
		if ( Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
			return self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi sau khi xếp hàng. Job quá hạn.', 'trans' ) );
		}

		$baseline_target_hash = Fingerprint::of_target( $target_post );
		self::checkpoint(
			'after_proposal_baseline',
			array(
				'job'            => $job,
				'target_post_id' => $target_post_id,
			)
		);

		$translated = self::translate_for_job( $job, $source );
		Jobs::remember_report( $job, (int) $translated['segments'], (int) $translated['cache_hits'], (int) $translated['http_requests'] );
		if ( ! $translated['ok'] ) {
			return self::stop( $job, Jobs::FAILED, $translated['code'], $translated['message'] );
		}

		$token  = (string) $job['run_token'];
		$fields = array(
			'title'           => (string) $translated['title'],
			'excerpt'         => (string) $translated['excerpt'],
			'content'         => (string) $translated['content'],
			'attachment_alts' => is_array( $translated['attachment_alts'] ?? null ) ? $translated['attachment_alts'] : array(),
			'mode'            => (string) ( $translated['mode'] ?? Translator::MODE_LIVE ),
		);
		$remapped = Relations::remap_blocks( $fields['content'], $token );
		$fields['content'] = $remapped['content'];
		$link_map          = Relations::remap_internal_links( $fields['content'] );
		$fields['content'] = $link_map['content'];

		wp_cache_delete( (int) $source->ID, 'posts' );
		wp_cache_delete( $target_post_id, 'posts' );
		$source = get_post( (int) $source->ID );
		$target_post = get_post( $target_post_id );
		if ( ! $source instanceof \WP_Post || ! $target_post instanceof \WP_Post ) {
			return self::stop( $job, Jobs::FAILED, 'missing_source', __( 'Không còn bài nguồn hoặc đích.', 'trans' ) );
		}
		if ( Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
			return self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi trước khi ghi đề xuất. Job quá hạn.', 'trans' ) );
		}
		// Đích đổi trong lúc gọi API → không ghi đè baseline cũ; yêu cầu tạo lại proposal.
		if ( ! hash_equals( $baseline_target_hash, Fingerprint::of_target( $target_post ) ) ) {
			return self::stop( $job, Jobs::STALE, 'target_changed', __( 'Bản Anh đã đổi trong lúc dịch. Hãy tạo lại đề xuất.', 'trans' ) );
		}
		$map = Languages::resolve();
		if ( $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG ) !== $target_post_id
			|| SiteStatus::SOURCE_SLUG !== $map->language( (int) $source->ID ) ) {
			return self::stop( $job, Jobs::CONFLICT, 'mapping_changed', __( 'Mapping/ngôn ngữ đã đổi trong lúc dịch. Không lưu đề xuất.', 'trans' ) );
		}

		$warnings = array_merge(
			is_array( $translated['warnings'] ?? null ) ? $translated['warnings'] : array(),
			$remapped['warnings'],
			$link_map['warnings'],
			FlatsomeShortcodes::warnings()
		);

		if ( ! self::renew_claims() ) {
			return self::done( $job, Jobs::RUNNING, 'lost_claim' );
		}
		$created = Proposals::create(
			(int) $job['id'],
			(int) $job['target_row_id'],
			$target_post_id,
			Fingerprint::of_source( $source ),
			Fingerprint::of_target( $target_post ),
			$fields,
			$warnings
		);
		if ( null === $created ) {
			return self::stop( $job, Jobs::FAILED, 'proposal_failed', __( 'Không lưu được đề xuất cập nhật.', 'trans' ) );
		}

		$prompt     = (int) $translated['prompt_tokens'];
		$completion = (int) $translated['completion_tokens'];
		$segments   = (int) $translated['segments'];
		$hits       = (int) $translated['cache_hits'];
		$requests   = (int) $translated['http_requests'];
		Jobs::remember_report( $job, $segments, $hits, $requests );
		update_post_meta(
			$target_post_id,
			'_trans_usage',
			array(
				'prompt_tokens'     => $prompt,
				'completion_tokens' => $completion,
				'model'             => Translator::MODE_FAKE === (string) ( $translated['mode'] ?? '' ) ? '' : Settings::stored_values()['model'],
				'segments'          => $segments,
				'cache_hits'        => $hits,
				'http_requests'     => $requests,
				'proposal_id'       => (int) $created['id'],
				'mode'              => (string) ( $translated['mode'] ?? '' ),
				'keyword_suggestions' => $translated['document_context']['preferred_terms'] ?? array(),
			)
		);
		Warnings::store( $target_post_id, $warnings );

		return self::stop( $job, Jobs::COMPLETED, 'proposal_created', '' );
	}

	/**
	 * Dịch theo mode gắn trên job — không suy từ env worker.
	 *
	 * @param array<string, mixed> $job
	 * @return array<string, mixed>
	 */
	private static function translate_for_job( array $job, \WP_Post $source ): array {
		if ( FakeProvider::job_is_fake( $job ) ) {
			if ( ! FakeProvider::enabled() ) {
				return array(
					'ok'                => false,
					'code'              => 'fake_provider_blocked',
					'message'           => __( 'Job được xếp với FakeProvider nhưng worker vận hành không cho phép FakeProvider. Không ghi nháp.', 'trans' ),
					'title'             => '',
					'excerpt'           => '',
					'content'           => '',
					'prompt_tokens'     => 0,
					'completion_tokens' => 0,
					'segments'          => 0,
					'cache_hits'        => 0,
					'http_requests'     => 0,
					'warnings'          => array(),
					'attachment_alts'   => array(),
					'mode'              => '',
				);
			}

			return Translator::translate_post( $source, Translator::MODE_FAKE );
		}

		$stored  = (string) ( $job['provider_fingerprint'] ?? '' );
		$current = Credentials::job_fingerprint();
		if ( '' === $stored || strlen( $stored ) !== strlen( $current ) || ! hash_equals( $stored, $current ) ) {
			return array(
				'ok'                => false,
				'code'              => 'provider_changed',
				'message'           => __( 'Cấu hình provider hoặc glossary đã đổi khi job đang chờ. Hãy xếp lại job để dùng cấu hình mới.', 'trans' ),
				'title'             => '',
				'excerpt'           => '',
				'content'           => '',
				'prompt_tokens'     => 0,
				'completion_tokens' => 0,
				'segments'          => 0,
				'cache_hits'        => 0,
				'http_requests'     => 0,
				'warnings'          => array(),
				'attachment_alts'   => array(),
				'mode'              => '',
			);
		}
		$block = Credentials::sending_block();
		if ( null !== $block ) {
			return array(
				'ok'                => false,
				'code'              => $block['code'],
				'message'           => $block['message'],
				'title'             => '',
				'excerpt'           => '',
				'content'           => '',
				'prompt_tokens'     => 0,
				'completion_tokens' => 0,
				'segments'          => 0,
				'cache_hits'        => 0,
				'http_requests'     => 0,
				'warnings'          => array(),
				'attachment_alts'   => array(),
				'mode'              => '',
			);
		}

		// A new proposal must not replay the translation the editor just rejected.
		return Translator::translate_post( $source, Translator::MODE_LIVE, Jobs::KIND_PROPOSE === Jobs::request_kind_of( $job ) );
	}

	/**
	 * @param array<string, mixed> $target
	 * @return list<int>
	 */
	private static function known_drafts( array $target, string $token ): array {
		$ids = array();
		$stored = (int) ( $target['target_id'] ?? 0 );
		if ( $stored > 0 && get_post( $stored ) ) {
			$ids[] = $stored;
		}
		foreach ( Jobs::posts_for_run( $token ) as $id ) {
			$ids[] = $id;
		}
		$ids = array_values( array_unique( $ids ) );

		return $ids;
	}

	/**
	 * Lưu alt EN theo attachment trên bài đích; không sửa Media Library.
	 *
	 * @param array<string, mixed> $translated
	 */
	private static function store_attachment_alts( \WP_Post $source, int $target_id, array $translated ): void {
		unset( $source );
		if ( $target_id <= 0 ) {
			return;
		}
		$alts = isset( $translated['attachment_alts'] ) && is_array( $translated['attachment_alts'] )
			? $translated['attachment_alts']
			: array();
		ImageAlt::store_on_post( $target_id, $alts );
	}

	/**
	 * @param array{title: string, excerpt: string, content: string} $translated
	 */
	private static function insert_draft( \WP_Post $source, string $token, array $translated ): int {
		$title   = (string) $translated['title'];
		$excerpt = (string) $translated['excerpt'];
		$content = Jobs::marker( $token ) . (string) $translated['content'];
		$created = self::without_kses(
			static function () use ( $source, $token, $title, $excerpt, $content ) {
				$post_id = wp_insert_post(
					array(
						'post_type'    => $source->post_type,
						'post_status'  => 'draft',
						'post_title'   => $title,
						'post_excerpt' => $excerpt,
						'post_content' => $content,
						'post_name'    => Jobs::run_slug( $token ),
						'post_author'  => (int) $source->post_author,
						'meta_input'   => array(
							'_trans_run_token' => $token,
							'_trans_source_id' => (int) $source->ID,
						),
					),
					true
				);

				return is_wp_error( $post_id ) ? 0 : (int) $post_id;
			}
		);

		return $created;
	}

	private static function publish_slug( int $post_id, string $token ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}
		$content = str_replace( Jobs::marker( $token ), '', (string) $post->post_content );
		$fields = array( 'ID' => $post_id );
		if ( $content !== $post->post_content ) {
			$fields['post_content'] = $content;
		}
		if ( 'draft' === $post->post_status && Jobs::run_slug( $token ) === $post->post_name ) {
			$slug = sanitize_title( (string) $post->post_title );
			$fields['post_name'] = '' === $slug ? 'english-draft' : $slug;
		}
		if ( count( $fields ) === 1 ) {
			return true;
		}
		$result = self::without_kses( static fn() => wp_update_post( $fields, true ) );
		return ! is_wp_error( $result ) && (int) $result === $post_id;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private static function checkpoint( string $name, array $context ): void {
		$action = apply_filters( 'trans_test_checkpoint', '', $name, $context );
		if ( 'abort' === $action ) {
			throw new WorkerInterrupt( $name );
		}
	}

	/**
	 * @param array<string, mixed> $job
	 */
	private static function stop( array $job, string $status, string $code, string $error ): array {
		if ( Jobs::COMPLETED !== $status ) {
			JobLog::note( array( 'message' => $error ) );
		}
		if ( ! Jobs::finish( $job, $status, $code, $error ) ) {
			JobLog::note( array( 'intended_status' => $status, 'intended_code' => $code ) );
			return self::done( $job, Jobs::RUNNING, 'lost_claim' );
		}
		return self::done( $job, $status, $code );
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array{id: int, status: string, code: string}
	 */
	private static function done( array $job, string $status, string $code ): array {
		return array(
			'id'     => (int) $job['id'],
			'status' => $status,
			'code'   => $code,
		);
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	public static function without_kses_public( callable $callback ) {
		return self::without_kses( $callback );
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private static function without_kses( callable $callback ) {
		$hooks   = array(
			array( 'content_save_pre', 'wp_filter_post_kses' ),
			array( 'content_filtered_save_pre', 'wp_filter_post_kses' ),
			array( 'excerpt_save_pre', 'wp_filter_post_kses' ),
			array( 'title_save_pre', 'wp_filter_kses' ),
		);
		$removed = array();
		foreach ( $hooks as $hook ) {
			if ( false !== has_filter( $hook[0], $hook[1] ) ) {
				remove_filter( $hook[0], $hook[1] );
				$removed[] = $hook;
			}
		}

		try {
			return $callback();
		} finally {
			foreach ( $removed as $hook ) {
				add_filter( $hook[0], $hook[1] );
			}
		}
	}
}
