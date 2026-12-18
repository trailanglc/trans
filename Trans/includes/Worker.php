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

		for ( $index = 0; $index < $limit; $index++ ) {
			if ( time() >= $deadline || Queue::paused() ) {
				break;
			}
			$job = Jobs::claim();
			if ( null === $job ) {
				break;
			}
			// wp-cron removes single events before executing them. Arm recovery before HTTP.
			if ( wp_doing_cron() && ! wp_next_scheduled( Queue::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + Jobs::lease_seconds() + 1, Queue::CRON_HOOK );
			}
			try {
				$results[] = self::process_claimed( $job );
			} catch ( WorkerInterrupt $interrupt ) {
				BatchExecution::end();
				$results[] = array(
					'id'     => (int) $job['id'],
					'status' => 'interrupted',
					'code'   => $interrupt->getMessage(),
				);
			}
		}

		Queue::schedule_if_needed();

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
			$done = self::process_claimed( $job );
			Queue::schedule_if_needed();

			return $done;
		} catch ( WorkerInterrupt $interrupt ) {
			BatchExecution::end();
			Queue::schedule_if_needed();

			return array(
				'id'     => (int) $job['id'],
				'status' => 'interrupted',
				'code'   => $interrupt->getMessage(),
			);
		}
	}

	/**
	 * @param array<string, mixed> $job
	 * @return array{id: int, status: string, code: string}
	 */
	private static function process_claimed( array $job ): array {
		return JobLog::track( $job, static fn() => self::run_claimed( $job ) );
	}

	private static function run_claimed( array $job ): array {
		$requester = (int) ( $job['requested_by'] ?? 0 );
		$batch_id  = (int) ( $job['batch_id'] ?? 0 );
		$pushed    = false;
		$prev_user = get_current_user_id();
		if ( $requester > 0 ) {
			BatchDispatch::push_context( $batch_id, $requester );
			$pushed = true;
			wp_set_current_user( $requester );
		}

		$gate = BatchExecution::begin( $job );
		if ( ! $gate['ok'] ) {
			$code = $gate['code'];
			if ( 'batch_cancelled' === $code ) {
				self::stop( $job, Jobs::FAILED, 'batch_cancelled', $gate['message'] );
				$done = self::done( $job, Jobs::FAILED, 'batch_cancelled' );
			} elseif ( 'batch_paused' === $code ) {
				Jobs::defer_retry( $job, 'batch_paused', $gate['message'], 120 );
				$done = self::done( $job, Jobs::RETRY, 'batch_paused' );
			} else {
				self::stop( $job, Jobs::FAILED, $code, $gate['message'] );
				$done = self::done( $job, Jobs::FAILED, $code );
			}
			BatchDispatch::sync_item_from_job( (int) $job['id'] );
			BatchExecution::end();
			self::restore_actor( $pushed, $prev_user );
			self::sync_group( $job );

			return $done;
		}
		try {
			if ( $requester > 0 && ! self::requester_may_run( $job, $requester ) ) {
				self::stop( $job, Jobs::FAILED, 'forbidden', __( 'Người yêu cầu không còn quyền trên nguồn/đích.', 'trans' ) );
				$done = self::done( $job, Jobs::FAILED, 'forbidden' );
			} else {
				$id = (int) $job['id'];
				self::$claims[ $id ] = (string) $job['claim_token'];
				try {
					$done = self::process( $job );
				} finally {
					unset( self::$claims[ $id ] );
				}
			}
			BatchDispatch::sync_item_from_job( (int) $job['id'] );
			if ( $batch_id > 0 ) {
				BatchDispatch::sync_counters( $batch_id );
				BatchDispatch::maybe_complete_public( $batch_id );
			}
			self::sync_group( $job );

			return $done;
		} finally {
			BatchExecution::end();
			self::restore_actor( $pushed, $prev_user );
		}
	}

	public static function cron(): void {
		$jobs = max( 1, min( 10, (int) apply_filters( 'trans_cron_job_limit', 3 ) ) );
		$results = self::run_with_budget( $jobs, (int) apply_filters( 'trans_worker_time_budget', 25 ) );
		if ( $results && wp_doing_cron() && Jobs::has_claimable_now() && apply_filters( 'trans_schedule_queue', true ) ) {
			// Core releases doing_cron after the hook. Hand off only after this pass made progress.
			add_action( 'shutdown', array( self::class, 'continue_cron' ), 99 );
		}
	}

	public static function continue_cron(): void {
		if ( Queue::paused() || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || get_transient( 'doing_cron' ) || ! Jobs::has_claimable_now() ) {
			return;
		}
		$url = site_url( 'wp-cron.php' );
		if ( 80 === (int) ( $_SERVER['SERVER_PORT'] ?? 0 ) ) {
			$url = Queue::filter_cron_request_loopback( array( 'url' => $url ) )['url'];
		}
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
		$target = Jobs::target( (int) $job['target_row_id'] );
		$source = $target ? get_post( (int) $target['source_id'] ) : null;
		if ( ! $target || ! $source instanceof \WP_Post ) {
			self::stop( $job, Jobs::FAILED, 'missing_source', __( 'Không còn bài nguồn.', 'trans' ) );
			return self::done( $job, Jobs::FAILED, 'missing_source' );
		}

		$token = (string) ( $job['run_token'] ?? '' );
		if ( '' === $token ) {
			$token = Jobs::token();
			if ( ! Jobs::set_run_token( $job, $token ) ) {
				$fresh = Jobs::job( (int) $job['id'] );
				$token = is_array( $fresh ) ? (string) ( $fresh['run_token'] ?? '' ) : '';
				if ( '' === $token ) {
					return self::done( $job, Jobs::RUNNING, 'lost_claim' );
				}
			}
			$job['run_token'] = $token;
		}
		self::checkpoint( 'after_run_token', $job );

		$map      = Languages::resolve();
		$existing = $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG );
		$stored   = (int) ( $target['target_id'] ?? 0 );
		if ( null !== $existing && $stored === $existing && get_post( $existing ) ) {
			return self::process_proposal( $job, $source, $existing );
		}

		$draft_ids = self::known_drafts( $target, $token );
		if ( count( $draft_ids ) > 1 ) {
			self::stop( $job, Jobs::RECONCILE, 'ambiguous_draft', __( 'Có nhiều hơn một nháp cùng mã phiên. Không tạo thêm bài.', 'trans' ) );
			return self::done( $job, Jobs::RECONCILE, 'ambiguous_draft' );
		}

		$draft_id = $draft_ids[0] ?? 0;
		if ( $draft_id <= 0 ) {
			$ready = $map->readiness();
			if ( ! $ready['ok'] ) {
				self::stop( $job, Jobs::FAILED, 'not_ready', implode( ' ', $ready['reasons'] ) );
				return self::done( $job, Jobs::FAILED, 'not_ready' );
			}
			if ( SiteStatus::SOURCE_SLUG !== $map->language( (int) $source->ID ) ) {
				self::stop( $job, Jobs::FAILED, 'wrong_language', __( 'Bài nguồn không còn là tiếng Việt.', 'trans' ) );
				return self::done( $job, Jobs::FAILED, 'wrong_language' );
			}
			if ( Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
				self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi sau khi xếp hàng. Job quá hạn.', 'trans' ) );
				return self::done( $job, Jobs::STALE, 'source_changed' );
			}

			if ( null !== $existing ) {
				self::stop( $job, Jobs::CONFLICT, 'mapping_exists', __( 'Đã có bản tiếng Anh khác trong mapping.', 'trans' ) );
				return self::done( $job, Jobs::CONFLICT, 'mapping_exists' );
			}

			$translated = self::translate_for_job( $job, $source );
			Jobs::remember_report( $job, (int) $translated['segments'], (int) $translated['cache_hits'], (int) $translated['http_requests'] );
			if ( ! $translated['ok'] ) {
				self::stop( $job, Jobs::FAILED, $translated['code'], $translated['message'] );
				return self::done( $job, Jobs::FAILED, $translated['code'] );
			}

			if ( ! self::renew_claims() ) {
				return self::done( $job, Jobs::RUNNING, 'lost_claim' );
			}
			$draft_id = self::insert_draft( $source, $token, $translated );
			if ( $draft_id <= 0 ) {
				self::stop( $job, Jobs::FAILED, 'insert_failed', __( 'Không tạo được bản nháp.', 'trans' ) );
				return self::done( $job, Jobs::FAILED, 'insert_failed' );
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
				)
			);
			// Glossary vs shortcode lạ — Relations bổ sung cảnh báo UX Block vào meta cấu trúc.
			Warnings::store( $draft_id, $translated_warnings );
			Relations::apply_after_draft( $source, $draft_id, $token );
			Jobs::remember_draft( (int) $target['id'], $draft_id );
		} else {
			// Nháp dở / resume: kiểm tra lại chất lượng trước khi liên kết.
			$mode  = FakeProvider::job_is_fake( $job ) ? Translator::MODE_FAKE : Translator::MODE_LIVE;
			$draft = get_post( $draft_id );
			if ( ! $draft instanceof \WP_Post ) {
				self::stop( $job, Jobs::FAILED, 'missing_draft', __( 'Không còn bản nháp để tiếp tục.', 'trans' ) );
				return self::done( $job, Jobs::FAILED, 'missing_draft' );
			}
			if ( Translator::MODE_FAKE === $mode && ! FakeProvider::enabled() ) {
				self::stop(
					$job,
					Jobs::FAILED,
					'fake_provider_blocked',
					__( 'Nháp FakeProvider nhưng worker vận hành không cho phép FakeProvider. Giữ nháp, không liên kết.', 'trans' )
				);
				return self::done( $job, Jobs::FAILED, 'fake_provider_blocked' );
			}
			$gate = TranslationQuality::check_draft_pair( $source, $draft, $mode );
			if ( ! $gate['ok'] ) {
				self::stop( $job, Jobs::FAILED, $gate['code'], $gate['message'] );
				return self::done( $job, Jobs::FAILED, $gate['code'] );
			}
			Jobs::remember_draft( (int) $target['id'], $draft_id );
		}

		self::checkpoint( 'after_insert', array( 'job' => $job, 'draft_id' => $draft_id ) );

		$source = get_post( (int) $source->ID );
		if ( ! $source instanceof \WP_Post || Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
			self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi trước khi ghi xong. Job quá hạn.', 'trans' ) );
			return self::done( $job, Jobs::STALE, 'source_changed' );
		}

		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			self::stop( $job, Jobs::RECONCILE, 'link_not_ready', __( 'Đã có nháp nhưng Polylang chưa sẵn sàng để liên kết.', 'trans' ) );
			return self::done( $job, Jobs::RECONCILE, 'link_not_ready' );
		}

		$mapped = $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG );
		if ( null !== $mapped && $mapped !== $draft_id ) {
			self::stop( $job, Jobs::CONFLICT, 'mapping_changed', __( 'Mapping tiếng Anh đã trỏ tới bài khác trong lúc chạy.', 'trans' ) );
			return self::done( $job, Jobs::CONFLICT, 'mapping_changed' );
		}

		if ( ! $map->link( (int) $source->ID, $draft_id ) ) {
			self::stop( $job, Jobs::RECONCILE, 'link_failed', __( 'Chưa liên kết được Polylang. Giữ nháp để đối chiếu, không tạo bài mới.', 'trans' ) );
			return self::done( $job, Jobs::RECONCILE, 'link_failed' );
		}
		self::checkpoint( 'after_link', array( 'job' => $job, 'draft_id' => $draft_id ) );

		$confirmed = $map->translation( (int) $source->ID, SiteStatus::TARGET_SLUG );
		if ( $confirmed !== $draft_id ) {
			self::stop( $job, Jobs::CONFLICT, 'mapping_changed', __( 'Mapping sau khi liên kết không còn trỏ tới nháp này.', 'trans' ) );
			return self::done( $job, Jobs::CONFLICT, 'mapping_changed' );
		}

		self::publish_slug( $draft_id, $token );
		$draft = get_post( $draft_id );
		Jobs::remember_hashes(
			(int) $target['id'],
			Fingerprint::of_source( $source ),
			$draft instanceof \WP_Post ? Fingerprint::of_target( $draft ) : ''
		);
		self::stop( $job, Jobs::COMPLETED, 'draft_created', '' );

		return self::done( $job, Jobs::COMPLETED, 'draft_created' );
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
			self::stop( $job, Jobs::FAILED, 'missing_target', __( 'Không còn bản tiếng Anh để đề xuất.', 'trans' ) );
			return self::done( $job, Jobs::FAILED, 'missing_target' );
		}

		$map = Languages::resolve();
		if ( ! $map->readiness()['ok'] ) {
			self::stop( $job, Jobs::FAILED, 'not_ready', implode( ' ', $map->readiness()['reasons'] ) );
			return self::done( $job, Jobs::FAILED, 'not_ready' );
		}
		if ( SiteStatus::SOURCE_SLUG !== $map->language( (int) $source->ID ) ) {
			self::stop( $job, Jobs::FAILED, 'wrong_language', __( 'Bài nguồn không còn là tiếng Việt.', 'trans' ) );
			return self::done( $job, Jobs::FAILED, 'wrong_language' );
		}
		if ( Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
			self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi sau khi xếp hàng. Job quá hạn.', 'trans' ) );
			return self::done( $job, Jobs::STALE, 'source_changed' );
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
			self::stop( $job, Jobs::FAILED, $translated['code'], $translated['message'] );
			return self::done( $job, Jobs::FAILED, $translated['code'] );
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

		$source = get_post( (int) $source->ID );
		$target_post = get_post( $target_post_id );
		if ( ! $source instanceof \WP_Post || ! $target_post instanceof \WP_Post ) {
			self::stop( $job, Jobs::FAILED, 'missing_source', __( 'Không còn bài nguồn hoặc đích.', 'trans' ) );
			return self::done( $job, Jobs::FAILED, 'missing_source' );
		}
		if ( Fingerprint::of_source( $source ) !== (string) $job['source_hash'] ) {
			self::stop( $job, Jobs::STALE, 'source_changed', __( 'Nguồn đã đổi trước khi ghi đề xuất. Job quá hạn.', 'trans' ) );
			return self::done( $job, Jobs::STALE, 'source_changed' );
		}
		// Đích đổi trong lúc gọi API → không ghi đè baseline cũ; yêu cầu tạo lại proposal.
		if ( ! hash_equals( $baseline_target_hash, Fingerprint::of_target( $target_post ) ) ) {
			self::stop( $job, Jobs::STALE, 'target_changed', __( 'Bản Anh đã đổi trong lúc dịch. Hãy tạo lại đề xuất.', 'trans' ) );
			return self::done( $job, Jobs::STALE, 'target_changed' );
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
			self::stop( $job, Jobs::FAILED, 'proposal_failed', __( 'Không lưu được đề xuất cập nhật.', 'trans' ) );
			return self::done( $job, Jobs::FAILED, 'proposal_failed' );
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
			)
		);
		Warnings::store( $target_post_id, $warnings );

		self::stop( $job, Jobs::COMPLETED, 'proposal_created', '' );

		return self::done( $job, Jobs::COMPLETED, 'proposal_created' );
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

	private static function publish_slug( int $post_id, string $token ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		$content = str_replace( Jobs::marker( $token ), '', (string) $post->post_content );
		$slug    = sanitize_title( (string) $post->post_title );
		self::without_kses(
			static function () use ( $post_id, $content, $slug ): void {
				wp_update_post(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
						'post_name'    => '' === $slug ? 'english-draft' : $slug,
					)
				);
			}
		);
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
	private static function stop( array $job, string $status, string $code, string $error ): void {
		if ( Jobs::COMPLETED !== $status ) {
			JobLog::note( array( 'message' => $error ) );
		}
		Jobs::finish( $job, $status, $code, $error );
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
