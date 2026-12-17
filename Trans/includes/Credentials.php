<?php
/**
 * API key. Ưu tiên cấu hình máy chủ, không autoload key lưu trong admin.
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
 * Đọc và ghi key. Không đưa key ra log hay HTML.
 */
final class Credentials {

	public const OPTION = 'trans_api_key';

	public static function server_key(): string {
		if ( defined( 'TRANS_API_KEY' ) && is_string( TRANS_API_KEY ) ) {
			return self::normalize( TRANS_API_KEY );
		}

		$env = getenv( 'TRANS_API_KEY' );

		return is_string( $env ) ? self::normalize( $env ) : '';
	}

	public static function source(): string {
		if ( '' !== self::server_key() ) {
			return 'server';
		}
		if ( '' !== self::saved_key() ) {
			return 'option';
		}

		return '';
	}

	public static function key(): string {
		$server = self::server_key();
		if ( '' !== $server ) {
			return $server;
		}

		return self::saved_key();
	}

	public static function has_saved_key(): bool {
		return '' !== self::saved_key();
	}

	public static function configured(): bool {
		return '' !== self::key();
	}

	/**
	 * Lưu key nhập từ admin. Bản ghi trong database chỉ chứa bản mã.
	 */
	public static function save( string $key ): bool {
		$key = self::normalize( $key );
		if ( '' === $key || strlen( $key ) > 500 ) {
			return false;
		}
		if ( ! self::write( $key, self::generation() + 1 ) ) {
			return false;
		}

		return self::saved_key() === $key;
	}

	/**
	 * Mã hoá key plaintext còn sót từ phiên bản trước. Không tăng generation.
	 */
	public static function protect_stored(): void {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || isset( $stored['cipher'] ) || ! isset( $stored['secret'] ) || ! is_string( $stored['secret'] ) ) {
			return;
		}

		$plain = self::normalize( $stored['secret'] );
		if ( '' === $plain ) {
			return;
		}

		$generation = isset( $stored['generation'] ) ? max( 0, (int) $stored['generation'] ) : 0;
		self::write( $plain, $generation );
	}

	public static function delete_saved(): void {
		delete_option( self::OPTION );
	}

	public static function generation(): int {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) || ! isset( $stored['generation'] ) ) {
			return 0;
		}

		return max( 0, (int) $stored['generation'] );
	}

	/**
	 * Dấu nhận cấu hình để hủy kết quả kiểm tra cũ. Không phải API key.
	 */
	public static function fingerprint(): string {
		$settings = Settings::stored_values();
		$material = implode(
			"\n",
			array(
				$settings['base_url'],
				$settings['model'],
				$settings['confirmed_host'],
				self::source(),
				(string) self::generation(),
				hash( 'sha256', self::key() ),
			)
		);

		return hash( 'sha256', $material );
	}

	/**
	 * Dấu nhận danh sách model. Đổi Base URL hoặc key thì danh sách cũ hết hiệu lực.
	 */
	public static function catalog_fingerprint(): string {
		$settings = Settings::stored_values();
		$material = implode(
			"\n",
			array(
				$settings['base_url'],
				$settings['confirmed_host'],
				self::source(),
				(string) self::generation(),
				hash( 'sha256', self::key() ),
			)
		);

		return hash( 'sha256', $material );
	}

	/**
	 * Khóa job gồm endpoint và glossary. Đổi glossary tạo khóa mới.
	 */
	public static function job_fingerprint(): string {
		return hash( 'sha256', self::fingerprint() . "\n" . Glossary::fingerprint() );
	}

	/**
	 * @return array{code: string, message: string}|null
	 */
	public static function sending_block( bool $requires_model = true ): ?array {
		return self::provider_block( $requires_model, true );
	}

	/** Local checks only for displaying settings and accepting jobs. */
	public static function configuration_block(): ?array {
		return self::provider_block( true, false );
	}

	private static function provider_block( bool $requires_model, bool $sending ): ?array {
		$settings = Settings::stored_values();
		if ( '' === $settings['base_url'] || ( $requires_model && '' === $settings['model'] ) || ! self::configured() ) {
			return array(
				'code'    => 'provider_off',
				'message' => $requires_model
					? __( 'Chưa đủ Base URL, model hoặc API key để gọi provider.', 'trans' )
					: __( 'Hãy lưu Base URL và API key trước khi tải danh sách model.', 'trans' ),
			);
		}

		$host = EndpointPolicy::host( $settings['base_url'] );
		if ( '' === $settings['confirmed_host'] || 0 !== strcasecmp( $settings['confirmed_host'], $host ) ) {
			return array(
				'code'    => 'provider_blocked',
				'message' => __( 'Host này chưa được xác nhận. Nhập lại API key hoặc xác nhận host trước khi Trans gửi request.', 'trans' ),
			);
		}

		$decision = $sending
			? EndpointPolicy::assess( $settings['base_url'] )
			: EndpointPolicy::check_configuration( $settings['base_url'] );
		if ( ! $decision['ok'] ) {
			return array(
				'code'    => 'provider_blocked',
				'message' => $decision['message'],
			);
		}

		return null;
	}

	public static function redact( string $text ): string {
		$key = self::key();
		if ( '' !== $key && str_contains( $text, $key ) ) {
			$text = str_replace( $key, '[redacted]', $text );
		}

		$redacted = preg_replace( '/Bearer\s+\S+/i', 'Bearer [redacted]', $text );

		return is_string( $redacted ) ? $redacted : $text;
	}

	private static function saved_key(): string {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			return '';
		}
		if ( isset( $stored['cipher'] ) && is_string( $stored['cipher'] ) ) {
			return self::open( $stored['cipher'] );
		}
		if ( ! isset( $stored['secret'] ) || ! is_string( $stored['secret'] ) ) {
			return '';
		}

		$plain = self::normalize( $stored['secret'] );
		if ( '' !== $plain ) {
			$generation = isset( $stored['generation'] ) ? max( 0, (int) $stored['generation'] ) : 0;
			self::write( $plain, $generation );
		}

		return $plain;
	}

	private static function write( string $key, int $generation ): bool {
		$cipher = self::seal( $key );
		if ( '' === $cipher ) {
			return false;
		}

		$record = array(
			'version'    => 1,
			'cipher'     => $cipher,
			'generation' => $generation,
		);
		update_option( self::OPTION, $record, false );
		self::disable_autoload();
		$stored = get_option( self::OPTION, null );

		return is_array( $stored ) && isset( $stored['cipher'] ) && is_string( $stored['cipher'] ) && self::open( $stored['cipher'] ) === $key;
	}

	private static function seal( string $plain ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}

		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', self::seal_key(), OPENSSL_RAW_DATA, $iv, $tag, self::seal_aad(), 16 );
		if ( ! is_string( $cipher ) || ! is_string( $tag ) || 16 !== strlen( $tag ) ) {
			return '';
		}

		return base64_encode( $iv . $tag . $cipher );
	}

	private static function open( string $packed ): string {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}

		$raw = base64_decode( $packed, true );
		if ( ! is_string( $raw ) || strlen( $raw ) < 29 ) {
			return '';
		}

		$plain = openssl_decrypt(
			substr( $raw, 28 ),
			'aes-256-gcm',
			self::seal_key(),
			OPENSSL_RAW_DATA,
			substr( $raw, 0, 12 ),
			substr( $raw, 12, 16 ),
			self::seal_aad()
		);
		if ( ! is_string( $plain ) ) {
			return '';
		}

		return self::normalize( $plain );
	}

	private static function seal_key(): string {
		return hash( 'sha256', self::seal_aad() . '|' . wp_salt( 'auth' ), true );
	}

	private static function seal_aad(): string {
		return 'trans.api-key.v1';
	}

	private static function normalize( string $key ): string {
		$key = trim( $key );
		if ( '' === $key || str_contains( $key, "\n" ) || str_contains( $key, "\r" ) ) {
			return '';
		}

		return $key;
	}

	private static function disable_autoload(): void {
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array( self::OPTION => false ) );
		}
	}
}
