<?php
declare(strict_types=1);

namespace Trans;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Best-effort location after json_decode fails. Never used to accept or repair input. */
final class JsonDiagnostic {
	private int $pos = 0;
	private string $path = '$';

	private function __construct( private string $input ) {}

	public static function inspect( string $input ): array {
		$info = array( 'json_bytes' => strlen( $input ), 'parser_error' => json_last_error_msg() );
		if ( strlen( $input ) > 1048576 ) {
			return $info + array( 'reason' => 'scan_size_limit' );
		}
		$scan = new self( $input );
		try {
			$scan->value( '$', 0 );
			$reason = '' === $scan->peek() ? 'unclassified_json' : 'trailing_data';
		} catch ( \UnexpectedValueException $e ) {
			$reason = $e->getMessage();
		}
		$p = $scan->pos;
		$before = substr( $input, 0, $p );
		$last = strrpos( $before, "\n" );
		$mask = static fn( $s ) => preg_replace( '/[^{}\[\],:"\x20\r\n\t]+/', '…', $s );
		return $info + array(
			'reason' => $reason,
			'path' => $scan->path,
			'offset_bytes' => $p,
			'line' => 1 + substr_count( $before, "\n" ),
			'column_bytes' => $p - ( false === $last ? -1 : $last ),
			'structure' => $mask( substr( $before, -64 ) ) . '⟦HERE⟧' . $mask( substr( $input, $p, 64 ) ),
		);
	}

	private function peek(): string {
		$this->pos += strspn( $this->input, " \t\r\n", $this->pos );
		return $this->input[ $this->pos ] ?? '';
	}

	private function quoted(): string {
		$start = $this->pos++;
		while ( isset( $this->input[ $this->pos ] ) ) {
			$c = $this->input[ $this->pos ];
			if ( '"' === $c ) {
				$token = substr( $this->input, $start, ++$this->pos - $start );
				$value = json_decode( $token );
				if ( ! is_string( $value ) ) {
					$this->pos = $start;
					throw new \UnexpectedValueException( 'invalid_string_encoding' );
				}
				return $value;
			}
			if ( ord( $c ) < 32 ) {
				throw new \UnexpectedValueException( 'control_character' );
			}
			if ( '\\' === $c ) {
				$escape = $this->input[ ++$this->pos ] ?? '';
				if ( 'u' === $escape ) {
					if ( 4 !== strspn( $this->input, 'abcdefABCDEF0123456789', $this->pos + 1, 4 ) ) {
						throw new \UnexpectedValueException( 'invalid_escape' );
					}
					$this->pos += 4;
				} elseif ( '' === $escape || ! str_contains( '"\\/bfnrt', $escape ) ) {
					throw new \UnexpectedValueException( 'invalid_escape' );
				}
			}
			++$this->pos;
		}
		throw new \UnexpectedValueException( 'unterminated_string' );
	}

	private function value( string $path, int $depth ): void {
		$this->path = $path;
		if ( $depth > 96 ) {
			throw new \UnexpectedValueException( 'scan_depth_limit' );
		}
		$c = $this->peek();
		if ( '"' === $c ) {
			$this->quoted();
			return;
		}
		if ( '{' !== $c && '[' !== $c ) {
			if ( ! preg_match( '/\G(?:true|false|null|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?)/', $this->input, $m, 0, $this->pos ) ) {
				throw new \UnexpectedValueException( '' === $c ? 'unexpected_eof' : 'unexpected_token' );
			}
			$this->pos += strlen( $m[0] );
			return;
		}
		$end = '{' === $c ? '}' : ']';
		++$this->pos;
		if ( $end === $this->peek() ) {
			++$this->pos;
			return;
		}
		for ( $i = 0; ; ++$i ) {
			$key = "[$i]";
			if ( '{' === $c ) {
				if ( '"' !== $this->peek() ) {
					throw new \UnexpectedValueException( '' === $this->peek() ? 'unexpected_eof' : 'expected_key' );
				}
				$name = $this->quoted();
				$key = in_array( $name, array( 'segments','id','text','choices','message','content','usage' ), true ) ? '.' . $name : '.*';
				$this->path = $path . $key;
				if ( ':' !== $this->peek() ) {
					throw new \UnexpectedValueException( 'expected_colon' );
				}
				++$this->pos;
			}
			$this->value( $path . $key, $depth + 1 );
			$this->path = $path;
			$next = $this->peek();
			if ( $end === $next ) {
				++$this->pos;
				return;
			}
			if ( ',' !== $next ) {
				throw new \UnexpectedValueException( '' === $next ? 'unexpected_eof' : 'expected_comma_or_end' );
			}
			++$this->pos;
			if ( $end === $this->peek() ) {
				throw new \UnexpectedValueException( 'trailing_comma' );
			}
		}
	}
}
