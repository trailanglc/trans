<?php
/**
 * Provider giả lập, chỉ bật khi kiểm thử bootstrap rõ ràng.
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
 * Tiền tố cố định để test biết trước đầu ra. Không gọi mạng.
 *
 * TRANS_USE_FAKE_PROVIDER (hằng/env) đứng riêng không đủ để bật trên Admin,
 * WP-Cron hoặc CLI vận hành — cần bootstrap_tests() hoặc filter trans_allow_fake_provider.
 */
final class FakeProvider {

	public const MARKER = 'EN: ';

	/** Fingerprint lưu trên job fake (khác chuỗi rỗng mơ hồ). */
	public const JOB_FINGERPRINT = 'fake';

	private static bool $bootstrapped = false;

	/**
	 * Chỉ gọi từ script kiểm thử / fixture (eval-file, PHPUnit).
	 */
	public static function bootstrap_tests(): void {
		self::$bootstrapped = true;
		if ( ! defined( 'TRANS_USE_FAKE_PROVIDER' ) ) {
			define( 'TRANS_USE_FAKE_PROVIDER', true );
		}
	}

	public static function reset_bootstrap(): void {
		self::$bootstrapped = false;
	}

	public static function bootstrapped(): bool {
		return self::$bootstrapped || true === apply_filters( 'trans_allow_fake_provider', false );
	}

	public static function enabled(): bool {
		if ( ! self::bootstrapped() ) {
			return false;
		}
		if ( defined( 'TRANS_USE_FAKE_PROVIDER' ) && TRANS_USE_FAKE_PROVIDER ) {
			return true;
		}

		$env = getenv( 'TRANS_USE_FAKE_PROVIDER' );

		return '1' === $env || 'true' === $env;
	}

	public static function translate( string $text ): string {
		return self::MARKER . $text;
	}

	/**
	 * Job được xếp với FakeProvider (fingerprint sentinel).
	 *
	 * @param array<string, mixed> $job
	 */
	public static function job_is_fake( array $job ): bool {
		$fp = (string) ( $job['provider_fingerprint'] ?? '' );

		return '' === $fp || self::JOB_FINGERPRINT === $fp;
	}
}
