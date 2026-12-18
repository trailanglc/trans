<?php
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Diagnostics are scoped to a claim, including nested UX Block translations. */
final class JobLog {
	private static ?array $context = null;

	public static function track( array $job, callable $run ): array {
		$parent = self::$context;
		$start = microtime( true );
		self::$context = array(
			'runner' => Worker::is_direct() ? 'direct' : ( defined( 'WP_CLI' ) && WP_CLI ? 'cli' : ( wp_doing_cron() ? 'cron' : ( wp_doing_ajax() ? 'ajax' : 'admin' ) ) ),
			'phase' => 'worker',
		);
		try {
			$result = $run();
			if ( Jobs::COMPLETED !== $result['status'] || isset( self::$context['exception'] ) ) {
				self::write( $job, $result['status'], $result['code'], $start );
			}
			return $result;
		} catch ( \Throwable $e ) {
			self::exception( $e );
			self::write( $job, 'interrupted', 'exception', $start );
			throw $e;
		} finally {
			self::$context = $parent;
		}
	}

	public static function exception( \Throwable $e ): void {
		$frames = array();
		foreach ( array_slice( $e->getTrace(), 0, 8 ) as $frame ) {
			$frames[] = basename( $frame['file'] ?? '' ) . ':' . ( $frame['line'] ?? 0 ) . ' ' . ( $frame['function'] ?? '' );
		}
		self::note( array( 'trace' => $frames, 'exception' => get_class( $e ), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() ) );
	}

    /** Capture diagnostics for taxonomy jobs without pretending they are post jobs. */
    public static function capture( callable $run ): array {
        $parent = self::$context;
        self::$context = array( 'runner' => 'term', 'phase' => 'translate' );
        try {
            $result = $run();
            return array( $result, self::$context );
        } catch ( \Throwable $e ) {
            self::exception( $e );
            return array( array( 'code' => 'exception' ), self::$context );
        } finally {
            self::$context = $parent;
        }
    }

	/** Only pass diagnostic metadata, never request bodies, URLs, prompts or headers. */
	public static function note( array $fields ): void {
		if ( null !== self::$context ) {
			self::$context = array_replace( self::$context, $fields );
		}
	}

	public static function http( int $attempt, int $status, string $code, float $start, array $result = array() ): void {
		if ( null !== self::$context ) {
			self::$context['http'][] = array(
				'chunk' => self::$context['chunk'] ?? null,
				'attempt' => $attempt,
				'finish_reason' => self::$context['finish_reason'] ?? null,
				'prompt_tokens' => ! empty( $result['prompt_tokens_known'] ) ? $result['prompt_tokens'] : null,
				'completion_tokens' => ! empty( $result['completion_tokens_known'] ) ? $result['completion_tokens'] : null,
				'content_bytes' => isset( $result['content'] ) ? strlen( $result['content'] ) : null,
				'status' => $status,
				'code' => $code,
				'duration_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
			);
			self::$context['http'] = array_slice( self::$context['http'], -20 );
		}
	}

	public static function start_chunk( int $number, array $chunk ): void {
		if ( null === self::$context ) {
			return;
		}
		self::$context = array(
			'runner' => self::$context['runner'],
			'http' => self::$context['http'] ?? array(),
			'cache_rejected' => self::$context['cache_rejected'] ?? null,
			'phase' => 'translate',
			'chunk' => $number,
			'segment_ids' => array_slice( array_column( $chunk, 'id' ), 0, 100 ),
			'chunk_size' => count( $chunk ),
		);
	}

	public static function placeholder( array $segment, string $text, string $origin ): void {
		if ( null === self::$context ) {
			return;
		}
		preg_match_all( '/\[\[t\d+\]\]/', $text, $matches );
		$expected = array_map( static fn( $n ) => "[[t{$n}]]", array_keys( $segment['placeholders'] ?? array() ) );
		$counts = array_count_values( $matches[0] );
		$missing = array_diff( $expected, $matches[0] );
		$extra = array_diff( $matches[0], $expected );
		$duplicates = array_filter( $counts, static fn( $n ) => $n > 1 );
		self::note( array(
			'phase' => 'restore_placeholder',
			'origin' => $origin,
			'segment_id' => $segment['id'] ?? '',
			'role' => $segment['role'] ?? '',
			'expected_count' => count( $expected ),
			'placeholder_count' => count( $matches[0] ),
			'missing' => array_slice( $missing, 0, 50 ),
			'unexpected' => array_slice( array_values( array_unique( $extra ) ), 0, 50 ),
			'duplicates' => array_slice( $duplicates, 0, 50, true ),
			'order_changed' => array() === $missing && array() === $extra && array() === $duplicates && $expected !== $matches[0],
			'angle_brackets' => strpbrk( $text, '<>' ) !== false,
			'malformed_marker' => str_contains( str_replace( $matches[0], '', $text ), '[[t' ),
			'output_bytes' => strlen( $text ),
		) );
	}

	private static function write( array $job, string $status, string $code, float $start ): void {
		global $wpdb;
		try {
			$target = Jobs::target( (int) $job['target_row_id'] );
			$details = self::$context + array(
				'elapsed_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'source_id' => (int) ( $target['source_id'] ?? 0 ),
				'target_id' => (int) ( $target['target_id'] ?? 0 ),
				'group_id' => (int) ( $job['group_id'] ?? 0 ),
				'batch_id' => (int) ( $job['batch_id'] ?? 0 ),
				'requested_by' => (int) ( $job['requested_by'] ?? 0 ),
				'kind' => Jobs::request_kind_of( $job ),
				'policy' => $job['policy_version'] ?? '',
				'source_hash' => $job['source_hash'] ?? '',
				'plugin_version' => TRANS_VERSION,
				'auto_retries' => (int) ( $job['auto_retries'] ?? 0 ),
			);
			$key = Credentials::key();
			$details = map_deep( $details, static function ( $value ) use ( $key ) {
				if ( ! is_string( $value ) ) {
					return $value;
				}
				$text = '' === $key ? $value : str_replace( $key, '[redacted]', $value );
				$text = preg_replace( '~Bearer\s+\S+~i', 'Bearer [redacted]', $text );
				$text = preg_replace( '~https?://\S+|sk-[\w-]+|[\w.+-]+@[\w.-]+|(?:api[_-]?key|authorization|token|password)\s*[:=]\s*\S+~i', '[redacted]', $text );
				return wp_html_excerpt( (string) $text, 500, '…' );
			} );
			$ok = $wpdb->insert( Schema::logs_table(), array(
				'job_id' => (int) $job['id'],
				'attempt' => (int) $job['attempts'],
				'status' => sanitize_key( $status ),
				'code' => substr( sanitize_key( $code ), 0, 64 ),
				'details' => wp_json_encode( $details, JSON_UNESCAPED_UNICODE ),
				'created_at' => Jobs::now(),
			) );
			if ( false === $ok ) {
				error_log( 'Trans: cannot persist diagnostics for job ' . (int) $job['id'] );
			}
		} catch ( \Throwable $ignored ) {
			error_log( 'Trans: diagnostic error for job ' . (int) $job['id'] );
		}
	}

	/** Recover failures from old workers that finished during deployment. */
	public static function import_previous(): void {
		global $wpdb;
		$logs = Schema::logs_table();
		$jobs = Schema::jobs_table();
		$targets = Schema::targets_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT j.id, j.status, j.result_code, j.attempts, j.updated_at, t.source_id,
				j.group_id, j.report_segments, j.report_cache_hits, j.report_http_requests
			FROM {$jobs} j LEFT JOIN {$targets} t ON t.id=j.target_row_id
			WHERE j.status IN ('failed','stale','conflict','reconcile','retry')
			AND COALESCE(j.result_code,'') <> 'cancelled' AND j.updated_at >= %s
			AND NOT EXISTS (SELECT 1 FROM {$logs} l WHERE l.job_id=j.id AND l.attempt=j.attempts)
			ORDER BY j.id DESC LIMIT 200", $cutoff
		), ARRAY_A );
		if ( ! is_array( $rows ) || $wpdb->last_error ) {
			return;
		}
		foreach ( $rows as $row ) {
			$ok = $wpdb->insert( $logs, array(
				'job_id' => $row['id'],
				'attempt' => $row['attempts'],
				'status' => $row['status'],
				'code' => $row['result_code'] ?: 'unknown',
				'created_at' => $row['updated_at'],
				'details' => wp_json_encode( array(
					'legacy' => true, 'source_id' => $row['source_id'], 'group_id' => $row['group_id'],
					'segments' => $row['report_segments'], 'cache_hits' => $row['report_cache_hits'],
					'http_requests' => $row['report_http_requests'],
				) ),
			) );
			if ( false === $ok ) {
				return;
			}
		}
		if ( count( $rows ) < 200 ) {
			update_option( 'trans_job_log_imported', 1, true );
		}
	}

	public static function prune(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::logs_table() . ' WHERE created_at < %s', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
	}

	public static function url( int $job_id = 0, int $page = 1 ): string {
		return add_query_arg( array( 'page' => 'trans-errors', 'job_id' => $job_id, 'paged' => $page ), admin_url( 'admin.php' ) );
	}

	public static function render(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		$id = absint( $_GET['job_id'] ?? 0 );
		$page = max( 1, absint( $_GET['paged'] ?? 1 ) );
		$where = $id ? $wpdb->prepare( ' WHERE job_id = %d', $id ) : '';
		$sql = 'SELECT * FROM ' . Schema::logs_table() . $where . ' ORDER BY id DESC LIMIT 21 OFFSET %d';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ( $page - 1 ) * 20 ), ARRAY_A );
		$query_error = $wpdb->last_error;
		echo '<div class="wrap"><h1>Nhật ký lỗi dịch</h1>' . Plugin::documentation_link( true ) . '<p>Lưu 30 ngày · Thời gian UTC · Chỉ quản trị viên xem được.</p>';
		echo '<p><a href="' . esc_url( QueueAdmin::tab_url( QueueAdmin::TAB_QUEUE ) ) . '">← Hàng đợi</a> · <a href="' . esc_url( self::url() ) . '">Tất cả lỗi</a></p>';
		echo '<form method="get"><input type="hidden" name="page" value="trans-errors"><label>Job <input type="number" min="1" name="job_id" value="' . ( $id ?: '' ) . '"></label> <button class="button">Lọc</button></form>';
		if ( $query_error ) {
			echo '<p>Không đọc được bảng nhật ký.</p></div>';
			return;
		}
		if ( ! $rows ) {
			echo '<p>Không có nhật ký lỗi trong khoảng lưu trữ.</p>';
		}
		foreach ( array_slice( $rows, 0, 20 ) as $i => $row ) {
			$data = json_decode( $row['details'], true ) ?: array();
			echo '<details class="card" style="max-width:960px"' . ( $id && ! $i ? ' open' : '' ) . '><summary style="cursor:pointer"><strong>';
			echo esc_html( sprintf( 'Job #%d · Lần %d · %s · %s · %s', $row['job_id'], $row['attempt'], $row['created_at'], $row['status'], $row['code'] ) );
			echo '</strong></summary>';
			if ( ! empty( $data['legacy'] ) ) {
				echo '<p>Lần chạy cũ chỉ còn số liệu tổng hợp. Không thể xác định vị trí lỗi. Nếu thử lại và lỗi tái diễn, hãy xem nhật ký của lần mới.</p>';
			}
			$summary = array(
				'invalid_json' => 'Phản hồi API không đúng định dạng JSON yêu cầu.',
				'placeholder_changed' => 'Kết quả dịch không khôi phục được ký hiệu giữ chỗ.',
			);
			echo '<p>' . esc_html( $data['message'] ?? $summary[ $row['code'] ] ?? '' ) . '</p>';
			if ( isset( $data['reason'] ) ) {
				$reason = match ( $data['reason'] ) {
					'unexpected_eof' => 'JSON kết thúc khi cấu trúc còn dang dở.',
					'unterminated_string' => 'Chuỗi chưa đóng dấu ngoặc kép.',
					'expected_comma_or_end' => 'Thiếu dấu phẩy hoặc dấu đóng mảng, đối tượng.',
					'expected_colon' => 'Thiếu dấu hai chấm sau tên trường.',
					'expected_key' => 'Thiếu tên trường trong dấu ngoặc kép.',
					'invalid_escape' => 'Ký tự escape không hợp lệ.',
					'control_character' => 'Chuỗi chứa ký tự điều khiển chưa escape.',
					'trailing_comma' => 'Thừa dấu phẩy ở cuối.',
					'unexpected_token' => 'Giá trị JSON không hợp lệ.',
					'duplicate_id' => isset( $data['first_row'] ) ? sprintf( 'Segment thứ %d trùng ID với segment thứ %d.', $data['row'], $data['first_row'] ) : 'Trùng ID segment.',
					'invalid_content', 'invalid_id_or_text', 'missing_or_invalid_segments_array' => isset( $data['expected'] ) ? sprintf( 'Cần %s, nhận được %s.', $data['expected'], $data['actual'] ) : 'Thiếu trường hoặc sai kiểu dữ liệu.',
					'unexpected_id' => 'ID trả về nằm ngoài danh sách gửi đi.',
					'missing_id' => 'Thiếu ID trong phản hồi.',
					default => $data['reason'],
				};
				$parts = array( 'http_json' === ( $data['phase'] ?? '' ) ? 'Phản hồi HTTP' : 'Nội dung dịch', $reason, $data['path'] ?? '', $data['segment_id'] ?? '' );
				if ( isset( $data['column_bytes'] ) ) {
					$parts[] = sprintf( 'Dòng %d, cột %d (tính theo byte)', $data['line'], $data['column_bytes'] );
				}
				if ( 'length' === ( $data['finish_reason'] ?? '' ) ) {
					$parts[] = 'API báo đã chạm giới hạn độ dài.';
				}
				echo '<p><strong>' . esc_html( implode( ' · ', array_filter( $parts ) ) ) . '</strong></p>';
			}
			echo '<pre style="white-space:pre-wrap;overflow-wrap:anywhere;user-select:all">' . esc_html( wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) . '</pre></details>';
		}
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( self::url( $id, $page - 1 ) ) . '">Trang trước</a> ';
		}
		if ( count( $rows ) > 20 ) {
			echo '<a class="button" href="' . esc_url( self::url( $id, $page + 1 ) ) . '">Trang sau</a>';
		}
		echo '</div>';
	}
}
