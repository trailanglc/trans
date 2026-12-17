<?php
/**
 * Provider giả lập, chỉ bật khi kiểm thử yêu cầu rõ.
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tiền tố cố định để test biết trước đầu ra. Không gọi mạng.
 */
final class FakeProvider {

	public const MARKER = 'EN: ';

	public static function enabled(): bool {
		if ( defined( 'TRANS_USE_FAKE_PROVIDER' ) && TRANS_USE_FAKE_PROVIDER ) {
			return true;
		}

		$env = getenv( 'TRANS_USE_FAKE_PROVIDER' );

		return '1' === $env || 'true' === $env;
	}

	public static function translate( string $text ): string {
		return self::MARKER . $text;
	}
}
