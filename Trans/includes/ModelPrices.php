<?php
/**
 * Giá model theo provider + model (USD / 1M token).
 *
 * @package Trans
 */

declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Không hardcode giá. Snapshot vào batch lúc tạo/estimate.
 */
final class ModelPrices {

	public const OPTION = 'trans_model_prices';

	/**
	 * @return list<array{provider: string, model: string, input_per_mtok: float, output_per_mtok: float, cached_input_per_mtok: float|null}>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, array() );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$provider = isset( $row['provider'] ) ? sanitize_text_field( (string) $row['provider'] ) : '';
			$model    = isset( $row['model'] ) ? sanitize_text_field( (string) $row['model'] ) : '';
			if ( '' === $provider || '' === $model ) {
				continue;
			}
			$cached = null;
			if ( isset( $row['cached_input_per_mtok'] ) && '' !== (string) $row['cached_input_per_mtok'] && is_numeric( $row['cached_input_per_mtok'] ) ) {
				$cached = (float) $row['cached_input_per_mtok'];
			}
			$out[] = array(
				'provider'              => $provider,
				'model'                 => $model,
				'input_per_mtok'        => isset( $row['input_per_mtok'] ) ? (float) $row['input_per_mtok'] : 0.0,
				'output_per_mtok'       => isset( $row['output_per_mtok'] ) ? (float) $row['output_per_mtok'] : 0.0,
				'cached_input_per_mtok' => $cached,
			);
		}

		return $out;
	}

	/**
	 * @return array{provider: string, model: string, input_per_mtok: float, output_per_mtok: float, cached_input_per_mtok: float|null}|null
	 */
	public static function for_current(): ?array {
		$host  = EndpointPolicy::host( Settings::stored_values()['base_url'] );
		$model = Settings::stored_values()['model'];
		if ( '' === $host || '' === $model ) {
			return null;
		}
		foreach ( self::all() as $row ) {
			if ( 0 === strcasecmp( $row['provider'], $host ) && $row['model'] === $model ) {
				return $row;
			}
		}

		return null;
	}

	public static function has_usable_price(): bool {
		$row = self::for_current();
		if ( null === $row ) {
			return false;
		}

		return self::is_positive( $row );
	}

	/**
	 * @param array{input_per_mtok?: float, output_per_mtok?: float} $price
	 */
	public static function is_positive( array $price ): bool {
		return (float) ( $price['input_per_mtok'] ?? 0 ) > 0 || (float) ( $price['output_per_mtok'] ?? 0 ) > 0;
	}

	/**
	 * Snapshot tồn tại nhưng cả hai mặt = 0 (cấu hình rõ ràng, khác thiếu giá).
	 *
	 * @param array{input_per_mtok?: float, output_per_mtok?: float}|null $price
	 */
	public static function is_explicit_zero( ?array $price ): bool {
		if ( null === $price ) {
			return false;
		}

		return ! self::is_positive( $price );
	}

	/**
	 * @param list<array{provider?: mixed, model?: mixed, input_per_mtok?: mixed, output_per_mtok?: mixed, cached_input_per_mtok?: mixed}> $rows
	 */
	public static function save( array $rows ): void {
		$clean = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$provider = isset( $row['provider'] ) ? sanitize_text_field( (string) $row['provider'] ) : '';
			$model    = isset( $row['model'] ) ? sanitize_text_field( (string) $row['model'] ) : '';
			if ( '' === $provider || '' === $model ) {
				continue;
			}
			$cached = null;
			if ( isset( $row['cached_input_per_mtok'] ) && '' !== trim( (string) $row['cached_input_per_mtok'] ) && is_numeric( $row['cached_input_per_mtok'] ) ) {
				$cached = max( 0, (float) $row['cached_input_per_mtok'] );
			}
			$clean[] = array(
				'provider'              => $provider,
				'model'                 => $model,
				'input_per_mtok'        => max( 0, (float) ( $row['input_per_mtok'] ?? 0 ) ),
				'output_per_mtok'       => max( 0, (float) ( $row['output_per_mtok'] ?? 0 ) ),
				'cached_input_per_mtok' => $cached,
			);
		}
		update_option( self::OPTION, $clean, false );
	}

	/**
	 * Micros USD từ token ước tính.
	 *
	 * @param array{input_per_mtok: float, output_per_mtok: float, cached_input_per_mtok?: float|null} $price
	 */
	public static function cost_micros( array $price, int $tokens_in, int $tokens_out, int $tokens_cached_in = 0 ): int {
		$in_rate  = (float) $price['input_per_mtok'];
		$out_rate = (float) $price['output_per_mtok'];
		$cached_rate = isset( $price['cached_input_per_mtok'] ) && null !== $price['cached_input_per_mtok']
			? (float) $price['cached_input_per_mtok']
			: $in_rate;
		$billable_in = max( 0, $tokens_in - $tokens_cached_in );
		$usd         = ( $billable_in / 1_000_000 ) * $in_rate
			+ ( $tokens_cached_in / 1_000_000 ) * $cached_rate
			+ ( $tokens_out / 1_000_000 ) * $out_rate;

		return (int) round( $usd * 1_000_000 );
	}
}
