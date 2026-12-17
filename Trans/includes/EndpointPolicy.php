<?php
/**
 * Chính sách đích HTTP lúc gửi request.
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
 * HTTPS công khai. Chặn loopback, link-local và mạng nội bộ trừ allowlist máy chủ.
 */
final class EndpointPolicy {

	/**
	 * @return array{ok: bool, code: string, message: string}
	 */
	public static function check_configuration( string $url ): array {
		if ( ! Settings::is_valid_base_url( $url ) ) {
			return self::deny( 'endpoint', __( 'Base URL không hợp lệ nên Trans không gửi request.', 'trans' ) );
		}

		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = self::host( $url );
		if ( '' === $host ) {
			return self::deny( 'endpoint', __( 'Base URL không có host nên Trans không gửi request.', 'trans' ) );
		}

		if ( self::is_forbidden_name( $host ) ) {
			return self::deny( 'endpoint', __( 'Host này thuộc địa chỉ nội bộ hoặc loopback. Trans không gửi request.', 'trans' ) );
		}

		$allowed = self::allowlisted( $host );
		if ( 'https' !== $scheme && ! $allowed ) {
			return self::deny( 'endpoint', __( 'Cấu hình mặc định chỉ gửi HTTPS tới host công khai.', 'trans' ) );
		}

		return array( 'ok' => true, 'code' => '', 'message' => '' );
	}

	/** Resolve the host before sending. A local configuration check alone never authorizes HTTP. */
	public static function assess( string $url ): array {
		$local = self::check_configuration( $url );
		if ( ! $local['ok'] ) {
			return $local;
		}

		$host = self::host( $url );
		if ( self::allowlisted( $host ) ) {
			return array(
				'ok'      => true,
				'code'    => '',
				'message' => '',
			);
		}

		$addresses = self::addresses( $host );
		foreach ( $addresses as $address ) {
			if ( self::is_blocked_address( $address ) ) {
				return self::deny( 'endpoint', __( 'Host phân giải về địa chỉ nội bộ, loopback hoặc link-local. Trans không gửi request.', 'trans' ) );
			}
		}

		if ( array() === $addresses && false === filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::deny( 'endpoint', __( 'Không phân giải được host. Trans không gửi request.', 'trans' ) );
		}

		return array(
			'ok'      => true,
			'code'    => '',
			'message' => '',
		);
	}

	public static function host( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( trim( (string) $parts['host'], " \t\n\r\0\x0B." ) );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$host = substr( $host, 1, -1 );
		}

		return $host;
	}

	public static function completions_url( string $base_url ): string {
		return untrailingslashit( $base_url ) . '/chat/completions';
	}

	public static function models_url( string $base_url ): string {
		return untrailingslashit( $base_url ) . '/models';
	}

	/**
	 * JSON mode đã xác minh trên API thật (Agnes 3.0 Flash @ apihub).
	 * Không suy ra từ tên model/provider khác.
	 */
	public static function uses_json_object_mode( string $base_url, string $model ): bool {
		return 'apihub.agnes-ai.com' === self::host( $base_url )
			&& 'agnes-3.0-flash' === $model;
	}

	/**
	 * @return list<string>
	 */
	private static function addresses( string $host ): array {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return array( $host );
		}

		$filtered = apply_filters( 'trans_host_addresses', null, $host );
		if ( is_array( $filtered ) ) {
			$addresses = array();
			foreach ( $filtered as $address ) {
				if ( is_string( $address ) && '' !== $address ) {
					$addresses[] = $address;
				}
			}

			return $addresses;
		}

		$found = array();
		$ipv4  = gethostbynamel( $host );
		if ( is_array( $ipv4 ) ) {
			foreach ( $ipv4 as $address ) {
				$found[] = (string) $address;
			}
		}
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
						$found[] = $record['ipv6'];
					}
				}
			}
		}

		return array_values( array_unique( $found ) );
	}

	private static function allowlisted( string $host ): bool {
		if ( ! defined( 'TRANS_HTTP_ALLOW_HOSTS' ) || ! is_string( TRANS_HTTP_ALLOW_HOSTS ) ) {
			return false;
		}

		foreach ( explode( ',', TRANS_HTTP_ALLOW_HOSTS ) as $allowed ) {
			if ( 0 === strcasecmp( $host, trim( $allowed ) ) ) {
				return true;
			}
		}

		return false;
	}

	private static function is_forbidden_name( string $host ): bool {
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || 'metadata.google.internal' === $host ) {
			return true;
		}

		return false !== filter_var( $host, FILTER_VALIDATE_IP ) && self::is_blocked_address( $host );
	}

	private static function is_blocked_address( string $address ): bool {
		if ( false === filter_var( $address, FILTER_VALIDATE_IP ) ) {
			return true;
		}

		$public = filter_var(
			$address,
			FILTER_VALIDATE_IP,
			FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
		);
		if ( false === $public ) {
			return true;
		}

		$packed = inet_pton( $address );
		if ( false === $packed ) {
			return true;
		}
		if ( 16 === strlen( $packed ) ) {
			$first = ord( $packed[0] );
			if ( 0xfe === $first && ( ord( $packed[1] ) & 0xc0 ) === 0x80 ) {
				return true;
			}
			if ( 0xfc === ( $first & 0xfe ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array{ok: bool, code: string, message: string}
	 */
	private static function deny( string $code, string $message ): array {
		return array(
			'ok'      => false,
			'code'    => $code,
			'message' => $message,
		);
	}
}
