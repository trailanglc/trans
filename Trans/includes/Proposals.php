<?php
/**
 * Đề xuất cập nhật bản Anh khi nguồn đổi (M3).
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
 * Lưu và duyệt đề xuất theo fingerprint nguồn/đích.
 * Apply/Reject dùng chuyển trạng thái có điều kiện (CAS) để chống song song.
 */
final class Proposals {

	public const PENDING  = 'pending';
	public const APPLYING = 'applying';
	public const APPLIED  = 'applied';
	public const REJECTED = 'rejected';
	public const STALE    = 'stale';

	/** Giây tối đa giữ trạng thái applying trước khi thu hồi. */
	public const APPLYING_LEASE = 120;

	/**
	 * @param array{title: string, excerpt: string, content: string} $fields
	 * @param list<string>                                          $warnings
	 * @return array<string, mixed>|null
	 */
	public static function create(
		int $job_id,
		int $target_row_id,
		int $target_post_id,
		string $source_hash,
		string $target_hash,
		array $fields,
		array $warnings = array()
	): ?array {
		Schema::migrate();
		self::stale_open_for_target( $target_post_id );

		global $wpdb;

		$now = Jobs::now();
		$ok  = $wpdb->insert(
			Schema::proposals_table(),
			array(
				'job_id'         => $job_id,
				'target_row_id'  => $target_row_id,
				'target_post_id' => $target_post_id,
				'source_hash'    => $source_hash,
				'target_hash'    => $target_hash,
				'payload'        => wp_json_encode( $fields ),
				'warnings'       => wp_json_encode( array_values( $warnings ) ),
				'status'         => self::PENDING,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( false === $ok ) {
			return null;
		}

		$id = (int) $wpdb->insert_id;
		self::stale_other_pending( $target_post_id, $id );

		return self::get( $id );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . Schema::proposals_table() . ' WHERE id = %d', $id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function for_job( int $job_id ): ?array {
		if ( $job_id <= 0 ) {
			return null;
		}
		$map = self::map_for_job_ids( array( $job_id ) );

		return $map[ $job_id ] ?? null;
	}

	/**
	 * Một truy vấn cho nhiều job (trang hàng đợi / polling).
	 *
	 * @param list<int> $job_ids
	 * @return array<int, array<string, mixed>>
	 */
	public static function map_for_job_ids( array $job_ids, bool $summary_only = false ): array {
		$ids = array();
		foreach ( $job_ids as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		$ids = array_values( $ids );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$columns = $summary_only ? 'id, job_id, target_post_id, status' : '*';
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$columns} FROM " . Schema::proposals_table() . " WHERE job_id IN ({$placeholders}) ORDER BY id DESC",
				...$ids
			),
			ARRAY_A
		);
		$out = array();
		if ( ! is_array( $rows ) ) {
			return $out;
		}
		foreach ( $rows as $row ) {
			$jid = (int) ( $row['job_id'] ?? 0 );
			if ( $jid <= 0 || isset( $out[ $jid ] ) ) {
				continue;
			}
			$hydrated = $summary_only ? $row : self::hydrate( $row );
			if ( is_array( $hydrated ) ) {
				$out[ $jid ] = $hydrated;
			}
		}

		return $out;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function pending_for_target( int $target_post_id ): ?array {
		self::recover_stuck_applying( $target_post_id );

		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::proposals_table() . ' WHERE target_post_id = %d AND status = %s ORDER BY id DESC LIMIT 1',
				$target_post_id,
				self::PENDING
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function busy_for_target( int $target_post_id ): ?array {
		self::recover_stuck_applying( $target_post_id );

		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Schema::proposals_table() . ' WHERE target_post_id = %d AND status = %s ORDER BY id DESC LIMIT 1',
				$target_post_id,
				self::APPLYING
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * @return array{code: string, message: string, proposal_id: int}
	 */
	public static function apply( int $proposal_id, int $user_id ): array {
		self::recover_stuck_applying_by_id( $proposal_id );

		$proposal = self::get( $proposal_id );
		if ( null === $proposal ) {
			return self::result( 'missing', __( 'Không tìm thấy đề xuất.', 'trans' ) );
		}
		if ( self::PENDING !== (string) $proposal['status'] ) {
			return self::result( 'not_pending', __( 'Đề xuất không còn chờ duyệt.', 'trans' ), $proposal_id );
		}

		$target = get_post( (int) $proposal['target_post_id'] );
		$source_id = 0;
		$row       = Jobs::target( (int) $proposal['target_row_id'] );
		if ( is_array( $row ) ) {
			$source_id = (int) $row['source_id'];
		}
		$source = $source_id > 0 ? get_post( $source_id ) : null;
		if ( ! $target instanceof \WP_Post || ! $source instanceof \WP_Post ) {
			self::transition( $proposal_id, self::PENDING, self::STALE, $user_id );
			return self::result( 'missing_posts', __( 'Thiếu bài nguồn hoặc đích. Hãy tạo lại đề xuất.', 'trans' ), $proposal_id );
		}
		if ( ! user_can( $user_id, 'edit_post', (int) $target->ID ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền sửa bản tiếng Anh.', 'trans' ), $proposal_id );
		}

		if ( ! self::transition( $proposal_id, self::PENDING, self::APPLYING, $user_id ) ) {
			return self::result( 'not_pending', __( 'Đề xuất không còn chờ duyệt (có request khác đang xử lý).', 'trans' ), $proposal_id );
		}

		$source = get_post( $source_id );
		$target = get_post( (int) $proposal['target_post_id'] );
		if ( ! $source instanceof \WP_Post || ! $target instanceof \WP_Post ) {
			self::transition( $proposal_id, self::APPLYING, self::STALE, $user_id );
			return self::result( 'missing_posts', __( 'Thiếu bài nguồn hoặc đích. Hãy tạo lại đề xuất.', 'trans' ), $proposal_id );
		}

		$source_hash = Fingerprint::of_source( $source );
		$target_hash = Fingerprint::of_target( $target );
		if ( ! hash_equals( (string) $proposal['source_hash'], $source_hash )
			|| ! hash_equals( (string) $proposal['target_hash'], $target_hash ) ) {
			self::transition( $proposal_id, self::APPLYING, self::STALE, $user_id );
			return self::result(
				'conflict',
				__( 'Nguồn hoặc bản Anh đã đổi kể từ lúc tạo đề xuất. Hãy tạo lại diff.', 'trans' ),
				$proposal_id
			);
		}

		$fields  = is_array( $proposal['fields'] ) ? $proposal['fields'] : array();
		$title   = isset( $fields['title'] ) && is_string( $fields['title'] ) ? $fields['title'] : (string) $target->post_title;
		$excerpt = isset( $fields['excerpt'] ) && is_string( $fields['excerpt'] ) ? $fields['excerpt'] : (string) $target->post_excerpt;
		$content = isset( $fields['content'] ) && is_string( $fields['content'] ) ? $fields['content'] : (string) $target->post_content;
		$status  = (string) $target->post_status;
		$slug    = (string) $target->post_name;

		$mode = isset( $fields['mode'] ) && Translator::MODE_FAKE === $fields['mode']
			? Translator::MODE_FAKE
			: Translator::MODE_LIVE;
		if ( Translator::MODE_FAKE === $mode && ! FakeProvider::enabled() ) {
			self::transition( $proposal_id, self::APPLYING, self::PENDING, $user_id );
			return self::result(
				'fake_provider_blocked',
				__( 'Đề xuất FakeProvider nhưng môi trường vận hành không cho phép FakeProvider. Không áp dụng.', 'trans' ),
				$proposal_id
			);
		}
		$gate = TranslationQuality::check_fields_against_source(
			$source,
			array(
				'title'           => $title,
				'excerpt'         => $excerpt,
				'content'         => $content,
				'attachment_alts' => isset( $fields['attachment_alts'] ) && is_array( $fields['attachment_alts'] ) ? $fields['attachment_alts'] : array(),
			),
			$mode
		);
		if ( ! $gate['ok'] ) {
			self::transition( $proposal_id, self::APPLYING, self::PENDING, $user_id );
			return self::result( $gate['code'], $gate['message'], $proposal_id );
		}

		$updated = Worker::without_kses_public(
			static function () use ( $target, $title, $excerpt, $content, $status, $slug ) {
				return wp_update_post(
					array(
						'ID'           => (int) $target->ID,
						'post_title'   => $title,
						'post_excerpt' => $excerpt,
						'post_content' => $content,
						'post_status'  => $status,
						'post_name'    => $slug,
					),
					true
				);
			}
		);
		if ( is_wp_error( $updated ) || ! $updated ) {
			self::transition( $proposal_id, self::APPLYING, self::PENDING, $user_id );
			return self::result( 'apply_failed', __( 'Không áp dụng được đề xuất. Đề xuất vẫn chờ duyệt.', 'trans' ), $proposal_id );
		}

		if ( isset( $fields['attachment_alts'] ) && is_array( $fields['attachment_alts'] ) ) {
			ImageAlt::store_on_post( (int) $target->ID, $fields['attachment_alts'] );
		}

		// Không ghi Rank Math: SEO trên bản Anh do biên tập viên nhập tay, giữ nguyên khi áp dụng nội dung.

		$fresh = get_post( (int) $target->ID );
		if ( $fresh instanceof \WP_Post ) {
			Jobs::remember_hashes(
				(int) $proposal['target_row_id'],
				$source_hash,
				Fingerprint::of_target( $fresh )
			);
		}

		if ( ! self::transition( $proposal_id, self::APPLYING, self::APPLIED, $user_id ) ) {
			// Nội dung đã ghi; cố đánh dấu applied không điều kiện để tránh apply lại.
			self::force_status( $proposal_id, self::APPLIED, $user_id );
			return self::result( 'applied', __( 'Đã áp dụng đề xuất cập nhật bản Anh.', 'trans' ), $proposal_id );
		}

		return self::result( 'applied', __( 'Đã áp dụng đề xuất cập nhật bản Anh.', 'trans' ), $proposal_id );
	}

	/**
	 * @return array{code: string, message: string, proposal_id: int}
	 */
	public static function reject( int $proposal_id, int $user_id ): array {
		self::recover_stuck_applying_by_id( $proposal_id );

		$proposal = self::get( $proposal_id );
		if ( null === $proposal ) {
			return self::result( 'missing', __( 'Không tìm thấy đề xuất.', 'trans' ) );
		}
		if ( self::PENDING !== (string) $proposal['status'] ) {
			return self::result( 'not_pending', __( 'Đề xuất không còn chờ duyệt.', 'trans' ), $proposal_id );
		}
		$target_id = (int) $proposal['target_post_id'];
		if ( ! user_can( $user_id, 'edit_post', $target_id ) ) {
			return self::result( 'forbidden', __( 'Bạn không có quyền bỏ đề xuất này.', 'trans' ), $proposal_id );
		}
		if ( ! self::transition( $proposal_id, self::PENDING, self::REJECTED, $user_id ) ) {
			return self::result( 'not_pending', __( 'Đề xuất không còn chờ duyệt.', 'trans' ), $proposal_id );
		}

		return self::result( 'rejected', __( 'Đã bỏ đề xuất cập nhật.', 'trans' ), $proposal_id );
	}

	/**
	 * @param array{title?: string, excerpt?: string, content?: string} $fields
	 * @return list<array{field: string, current: string, proposed: string}>
	 */
	public static function field_diffs( \WP_Post $current, array $fields ): array {
		$diffs = array();
		$map   = array(
			'title'   => (string) $current->post_title,
			'excerpt' => (string) $current->post_excerpt,
			'content' => (string) $current->post_content,
		);
		foreach ( $map as $field => $value ) {
			$proposed = isset( $fields[ $field ] ) && is_string( $fields[ $field ] ) ? $fields[ $field ] : $value;
			if ( $proposed !== $value ) {
				$diffs[] = array(
					'field'    => $field,
					'current'  => $value,
					'proposed' => $proposed,
				);
			}
		}

		return $diffs;
	}

	/**
	 * So khớp nội dung hiện tại với payload đề xuất (dùng recovery). Không so Rank Math.
	 */
	public static function content_matches_proposal( \WP_Post $post, array $fields ): bool {
		$title   = isset( $fields['title'] ) && is_string( $fields['title'] ) ? $fields['title'] : (string) $post->post_title;
		$excerpt = isset( $fields['excerpt'] ) && is_string( $fields['excerpt'] ) ? $fields['excerpt'] : (string) $post->post_excerpt;
		$content = isset( $fields['content'] ) && is_string( $fields['content'] ) ? $fields['content'] : (string) $post->post_content;

		return (string) $post->post_title === $title
			&& (string) $post->post_excerpt === $excerpt
			&& (string) $post->post_content === $content;
	}

	private static function stale_open_for_target( int $target_post_id ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::proposals_table() . ' SET status = %s, updated_at = %s WHERE target_post_id = %d AND status IN (%s, %s)',
				self::STALE,
				Jobs::now(),
				$target_post_id,
				self::PENDING,
				self::APPLYING
			)
		);
	}

	private static function stale_other_pending( int $target_post_id, int $keep_id ): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::proposals_table() . ' SET status = %s, updated_at = %s WHERE target_post_id = %d AND id <> %d AND status = %s',
				self::STALE,
				Jobs::now(),
				$target_post_id,
				$keep_id,
				self::PENDING
			)
		);
	}

	private static function transition( int $id, string $from, string $to, int $user_id ): bool {
		global $wpdb;

		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Schema::proposals_table() . ' SET status = %s, reviewed_by = %d, reviewed_at = %s, updated_at = %s WHERE id = %d AND status = %s',
				$to,
				$user_id > 0 ? $user_id : 0,
				Jobs::now(),
				Jobs::now(),
				$id,
				$from
			)
		);

		return 1 === (int) $updated;
	}

	private static function force_status( int $id, string $status, int $user_id ): void {
		global $wpdb;

		$wpdb->update(
			Schema::proposals_table(),
			array(
				'status'      => $status,
				'reviewed_by' => $user_id > 0 ? $user_id : null,
				'reviewed_at' => Jobs::now(),
				'updated_at'  => Jobs::now(),
			),
			array( 'id' => $id ),
			array( '%s', '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	private static function recover_stuck_applying( int $target_post_id ): void {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id FROM ' . Schema::proposals_table() . ' WHERE target_post_id = %d AND status = %s',
				$target_post_id,
				self::APPLYING
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return;
		}
		foreach ( $rows as $row ) {
			self::recover_stuck_applying_by_id( (int) $row['id'] );
		}
	}

	private static function recover_stuck_applying_by_id( int $proposal_id ): void {
		$proposal = self::get( $proposal_id );
		if ( null === $proposal || self::APPLYING !== (string) $proposal['status'] ) {
			return;
		}

		$updated = strtotime( (string) ( $proposal['updated_at'] ?? '' ) . ' UTC' );
		if ( false === $updated || ( time() - $updated ) < self::APPLYING_LEASE ) {
			return;
		}

		$target = get_post( (int) $proposal['target_post_id'] );
		$fields = is_array( $proposal['fields'] ) ? $proposal['fields'] : array();
		if ( $target instanceof \WP_Post && self::content_matches_proposal( $target, $fields ) ) {
			self::transition( $proposal_id, self::APPLYING, self::APPLIED, (int) ( $proposal['reviewed_by'] ?? 0 ) );
			return;
		}

		$source_id = 0;
		$row       = Jobs::target( (int) $proposal['target_row_id'] );
		if ( is_array( $row ) ) {
			$source_id = (int) $row['source_id'];
		}
		$source = $source_id > 0 ? get_post( $source_id ) : null;
		if ( $target instanceof \WP_Post && $source instanceof \WP_Post
			&& hash_equals( (string) $proposal['source_hash'], Fingerprint::of_source( $source ) )
			&& hash_equals( (string) $proposal['target_hash'], Fingerprint::of_target( $target ) ) ) {
			self::transition( $proposal_id, self::APPLYING, self::PENDING, (int) ( $proposal['reviewed_by'] ?? 0 ) );
			return;
		}

		self::transition( $proposal_id, self::APPLYING, self::STALE, (int) ( $proposal['reviewed_by'] ?? 0 ) );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function hydrate( array $row ): array {
		$payload  = json_decode( (string) ( $row['payload'] ?? '' ), true );
		$warnings = json_decode( (string) ( $row['warnings'] ?? '' ), true );
		$row['fields']   = is_array( $payload ) ? $payload : array();
		$row['warnings'] = is_array( $warnings ) ? $warnings : array();

		return $row;
	}

	/**
	 * @return array{code: string, message: string, proposal_id: int}
	 */
	private static function result( string $code, string $message, int $proposal_id = 0 ): array {
		return array(
			'code'        => $code,
			'message'     => $message,
			'proposal_id' => $proposal_id,
		);
	}
}
