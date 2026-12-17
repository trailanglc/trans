<?php
/**
 * Migration cho bảng điều phối.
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
 * Tạo/cập nhật bảng Trans. Chạy lại được.
 */
final class Schema {

	public const VERSION = 9;

	public const OPTION = 'trans_schema_version';

	public static function targets_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_targets';
	}

	public static function jobs_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_jobs';
	}

	public static function cache_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_segment_cache';
	}

	public static function proposals_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_proposals';
	}

	public static function batches_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_batches';
	}

	public static function batch_items_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_batch_items';
	}

	public static function http_attempts_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_http_attempts';
	}

	public static function queue_groups_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'trans_queue_groups';
	}

	public static function migrate(): void {
		$installed = (int) get_option( self::OPTION, 0 );
		global $wpdb;

		$jobs = self::jobs_table();
		if ( $installed >= self::VERSION ) {
			// Idempotent: bảo đảm cột v8/v9 có mặt kể cả khi lần migrate trước chỉ kịp bump version.
			self::ensure_column( $jobs, 'requested_by', 'bigint(20) unsigned NULL', 'error_message' );
			self::ensure_column( $jobs, 'group_id', 'bigint(20) unsigned NULL', 'requested_by' );
			self::ensure_column( $jobs, 'request_kind', 'varchar(24) NULL', 'group_id' );
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$groups  = self::queue_groups_table();
			$charset = $wpdb->get_charset_collate();
			dbDelta(
				"CREATE TABLE {$groups} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_by bigint(20) unsigned NOT NULL,
				mode varchar(24) NOT NULL,
				status varchar(24) NOT NULL,
				waiting int(11) NOT NULL DEFAULT 0,
				running int(11) NOT NULL DEFAULT 0,
				done_ok int(11) NOT NULL DEFAULT 0,
				done_failed int(11) NOT NULL DEFAULT 0,
				skipped int(11) NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY status_updated (status,updated_at),
				KEY created_by_created (created_by,created_at)
			) {$charset};"
			);

			return;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset    = $wpdb->get_charset_collate();
		$targets    = self::targets_table();
		$cache      = self::cache_table();
		$proposals  = self::proposals_table();
		$batches     = self::batches_table();
		$batch_items = self::batch_items_table();
		$attempts    = self::http_attempts_table();
		$groups      = self::queue_groups_table();

		$sql = "CREATE TABLE {$targets} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(20) NOT NULL,
			source_id bigint(20) unsigned NOT NULL,
			target_lang varchar(20) NOT NULL,
			target_id bigint(20) unsigned NULL,
			applied_source_hash char(64) NULL,
			applied_target_hash char(64) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY object_source_lang (object_type,source_id,target_lang)
		) {$charset};
		CREATE TABLE {$jobs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			target_row_id bigint(20) unsigned NOT NULL,
			batch_id bigint(20) unsigned NULL,
			source_hash char(64) NOT NULL,
			policy_version varchar(32) NOT NULL,
			status varchar(20) NOT NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			available_at datetime NOT NULL,
			lease_until datetime NULL,
			claim_token char(32) NULL,
			run_token char(32) NULL,
			provider_fingerprint char(64) NULL,
			report_segments smallint(5) unsigned NULL,
			report_cache_hits smallint(5) unsigned NULL,
			report_http_requests smallint(5) unsigned NULL,
			result_code varchar(40) NULL,
			error_message varchar(255) NULL,
			requested_by bigint(20) unsigned NULL,
			group_id bigint(20) unsigned NULL,
			request_kind varchar(24) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_available (status,available_at),
			KEY batch_id (batch_id),
			KEY group_id (group_id),
			KEY requested_by (requested_by),
			UNIQUE KEY job_snapshot (target_row_id,source_hash,policy_version)
		) {$charset};
		CREATE TABLE {$groups} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_by bigint(20) unsigned NOT NULL,
			mode varchar(24) NOT NULL,
			status varchar(24) NOT NULL,
			waiting int(11) NOT NULL DEFAULT 0,
			running int(11) NOT NULL DEFAULT 0,
			done_ok int(11) NOT NULL DEFAULT 0,
			done_failed int(11) NOT NULL DEFAULT 0,
			skipped int(11) NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status_updated (status,updated_at),
			KEY created_by_created (created_by,created_at)
		) {$charset};
		CREATE TABLE {$cache} (
			cache_key char(64) NOT NULL,
			translated longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (cache_key)
		) {$charset};
		CREATE TABLE {$proposals} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			job_id bigint(20) unsigned NOT NULL,
			target_row_id bigint(20) unsigned NOT NULL,
			target_post_id bigint(20) unsigned NOT NULL,
			source_hash char(64) NOT NULL,
			target_hash char(64) NULL,
			payload longtext NOT NULL,
			warnings longtext NULL,
			status varchar(20) NOT NULL,
			reviewed_by bigint(20) unsigned NULL,
			reviewed_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY target_status (target_post_id,status),
			KEY job_id (job_id)
		) {$charset};
		CREATE TABLE {$batches} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uuid char(36) NOT NULL,
			created_by bigint(20) unsigned NOT NULL,
			mode varchar(32) NOT NULL,
			status varchar(32) NOT NULL,
			filter_json longtext NOT NULL,
			selection_mode varchar(16) NOT NULL,
			exclude_ids longtext NULL,
			id_cutoff bigint(20) unsigned NOT NULL DEFAULT 0,
			snapshot_cursor bigint(20) unsigned NOT NULL DEFAULT 0,
			estimate_cursor bigint(20) unsigned NOT NULL DEFAULT 0,
			config_json longtext NULL,
			price_snapshot_json longtext NULL,
			budget_cap_micros bigint(20) NULL,
			budget_reserved_micros bigint(20) NOT NULL DEFAULT 0,
			budget_spent_micros bigint(20) NOT NULL DEFAULT 0,
			budget_unknown_requests int(11) NOT NULL DEFAULT 0,
			total_items int(11) NOT NULL DEFAULT 0,
			planned_translate int(11) NOT NULL DEFAULT 0,
			planned_propose int(11) NOT NULL DEFAULT 0,
			planned_skip int(11) NOT NULL DEFAULT 0,
			done_ok int(11) NOT NULL DEFAULT 0,
			done_skip int(11) NOT NULL DEFAULT 0,
			done_failed int(11) NOT NULL DEFAULT 0,
			done_cancelled int(11) NOT NULL DEFAULT 0,
			segments_est int(11) NOT NULL DEFAULT 0,
			cache_hits_est int(11) NOT NULL DEFAULT 0,
			tokens_in_est int(11) NOT NULL DEFAULT 0,
			tokens_out_est int(11) NOT NULL DEFAULT 0,
			cost_est_micros bigint(20) NULL,
			estimate_confidence varchar(16) NOT NULL DEFAULT 'low',
			segments_act int(11) NOT NULL DEFAULT 0,
			cache_hits_act int(11) NOT NULL DEFAULT 0,
			tokens_in_act int(11) NOT NULL DEFAULT 0,
			tokens_out_act int(11) NOT NULL DEFAULT 0,
			cost_act_micros bigint(20) NULL,
			http_act int(11) NOT NULL DEFAULT 0,
			concurrency smallint(5) unsigned NOT NULL DEFAULT 1,
			pause_requested tinyint(1) NOT NULL DEFAULT 0,
			cancel_requested tinyint(1) NOT NULL DEFAULT 0,
			runner_lease_owner varchar(64) NULL,
			runner_lease_until datetime NULL,
			last_runner_at datetime NULL,
			error_code varchar(40) NULL,
			error_message varchar(255) NULL,
			started_at datetime NULL,
			finished_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY status_updated (status,updated_at),
			KEY created_by_created (created_by,created_at)
		) {$charset};
		CREATE TABLE {$batch_items} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			batch_id bigint(20) unsigned NOT NULL,
			object_type varchar(20) NOT NULL,
			source_id bigint(20) unsigned NOT NULL,
			planned_action varchar(24) NOT NULL,
			status varchar(24) NOT NULL,
			skip_code varchar(40) NULL,
			result_code varchar(40) NULL,
			source_hash char(64) NULL,
			target_id bigint(20) unsigned NULL,
			job_id bigint(20) unsigned NULL,
			proposal_id bigint(20) unsigned NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			usage_json longtext NULL,
			error_message varchar(255) NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY batch_source (batch_id,object_type,source_id),
			KEY batch_status_id (batch_id,status,id),
			KEY source_status (source_id,status),
			KEY job_id (job_id),
			KEY proposal_id (proposal_id)
		) {$charset};
		CREATE TABLE {$attempts} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			attempt_id char(36) NOT NULL,
			batch_id bigint(20) unsigned NOT NULL,
			job_id bigint(20) unsigned NULL,
			status varchar(20) NOT NULL,
			reserved_micros bigint(20) NOT NULL DEFAULT 0,
			spent_micros bigint(20) NULL,
			prompt_tokens int(11) NULL,
			completion_tokens int(11) NULL,
			usage_state varchar(24) NOT NULL,
			http_code varchar(40) NULL,
			created_at datetime NOT NULL,
			settled_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY attempt_id (attempt_id),
			KEY batch_status (batch_id,status),
			KEY job_id (job_id)
		) {$charset};";

		dbDelta( $sql );

		// Tương thích v5 → v6: estimate_cursor.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$col = $wpdb->get_results( "SHOW COLUMNS FROM {$batches} LIKE 'estimate_cursor'" );
		if ( ! is_array( $col ) || array() === $col ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$batches} ADD COLUMN estimate_cursor bigint(20) unsigned NOT NULL DEFAULT 0 AFTER snapshot_cursor" );
		}

		// v7 → v8: người yêu cầu + nhóm hàng chờ trên jobs.
		self::ensure_column( $jobs, 'requested_by', 'bigint(20) unsigned NULL', 'error_message' );
		self::ensure_column( $jobs, 'group_id', 'bigint(20) unsigned NULL', 'requested_by' );
		// v8 → v9: loại yêu cầu lúc enqueue (translate|propose), không suy từ target_id sau khi xong.
		self::ensure_column( $jobs, 'request_kind', 'varchar(24) NULL', 'group_id' );

		update_option( self::OPTION, self::VERSION, false );
	}

	private static function ensure_column( string $table, string $column, string $definition, string $after ): void {
		global $wpdb;

		$safe_col = preg_replace( '/[^a-z0-9_]/i', '', $column );
		if ( ! is_string( $safe_col ) || '' === $safe_col ) {
			return;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$col = $wpdb->get_results( "SHOW COLUMNS FROM {$table} LIKE '{$safe_col}'" );
		if ( is_array( $col ) && array() !== $col ) {
			return;
		}
		$after_sql = '';
		if ( '' !== $after ) {
			$safe_after = preg_replace( '/[^a-z0-9_]/i', '', $after );
			if ( is_string( $safe_after ) && '' !== $safe_after ) {
				$after_sql = " AFTER {$safe_after}";
			}
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "ALTER TABLE {$table} ADD COLUMN {$safe_col} {$definition}{$after_sql}" );
	}
}
