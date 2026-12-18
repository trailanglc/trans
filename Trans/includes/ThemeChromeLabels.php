<?php
/**
 * Nhãn chrome theo ngôn ngữ: CTA Flatsome header + tiêu đề Easy TOC.
 *
 * Chỉ đổi khi Polylang = EN. Không gọi API trên request khách.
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
 * Option + filter theme_mod / ez_toc.
 */
final class ThemeChromeLabels {

	public const OPTION = 'trans_chrome_labels';

	public const TOC_DEFAULT_EN = 'Table of Contents';

	/** @var list<string> */
	private const ELEMENT_MODS = array(
		'header_elements_left',
		'header_elements_right',
		'header_elements_center',
		'header_mobile_elements_left',
		'header_mobile_elements_right',
		'header_mobile_elements_top',
		'header_mobile_elements_bottom',
		'mobile_sidebar',
	);

	/** @var bool */
	private static bool $filtering = false;

	public static function register(): void {
		add_filter( 'theme_mod_header_button_1', array( self::class, 'filter_button_label' ), 20, 1 );
		add_filter( 'theme_mod_header_button_2', array( self::class, 'filter_button_label' ), 20, 1 );
		add_filter( 'theme_mod_header_button_1_link', array( self::class, 'filter_button_link' ), 20 );
		add_filter( 'theme_mod_header_button_2_link', array( self::class, 'filter_button_link' ), 20 );
		add_filter( 'ez_toc_get_option_heading_text', array( self::class, 'filter_toc_heading' ), 20, 3 );
		foreach ( self::ELEMENT_MODS as $mod ) {
			add_filter( 'theme_mod_' . $mod, array( self::class, 'filter_header_elements' ), 20 );
		}
	}

	/**
	 * @return array{
	 *     header_button_1: string,
	 *     header_button_2: string,
	 *     toc_heading: string
	 * }
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return array(
			'header_button_1' => self::as_string( $stored['header_button_1'] ?? '' ),
			'header_button_2' => self::as_string( $stored['header_button_2'] ?? '' ),
			'toc_heading'     => self::as_string( $stored['toc_heading'] ?? '' ),
		);
	}

	/**
	 * Nhãn EN điền sẵn trên form admin khi chưa lưu / chưa có đề xuất.
	 * Không ghi option — guest vẫn giữ VI cho đến khi bấm Lưu.
	 *
	 * @return array{
	 *     header_button_1: string,
	 *     header_button_2: string,
	 *     toc_heading: string
	 * }
	 */
	public static function draft_defaults(): array {
		return array(
			'header_button_1' => '',
			'header_button_2' => '',
			'toc_heading'     => self::TOC_DEFAULT_EN,
		);
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array{ok: bool, code: string, message: string, labels: array<string, string>}
	 */
	public static function save( array $input ): array {
		$labels = array(
			'header_button_1' => sanitize_text_field( self::as_string( $input['header_button_1'] ?? '' ) ),
			'header_button_2' => sanitize_text_field( self::as_string( $input['header_button_2'] ?? '' ) ),
			'toc_heading'     => self::sanitize_toc( self::as_string( $input['toc_heading'] ?? '' ) ),
		);
		update_option( self::OPTION, $labels, false );
		delete_transient( self::preview_key() );

		return array(
			'ok'      => true,
			'code'    => 'saved',
			'message' => __( 'Đã lưu nhãn EN cho header CTA và Easy TOC.', 'trans' ),
			'labels'  => $labels,
		);
	}

	/**
	 * Chỉ tạo bản xem trước — không ghi option. Frontend giữ nhãn đã lưu.
	 *
	 * @return array{ok: bool, code: string, message: string, labels: array<string, string>, preview: array<string, string>}
	 */
	public static function suggest(): array {
		$current = self::get();
		$vi_button_1 = self::raw_theme_mod( 'header_button_1', '' );
		$vi_button_2 = self::raw_theme_mod( 'header_button_2', '' );
		$vi_toc      = self::raw_toc_heading();

		$sources = array_values(
			array_unique(
				array_filter(
					array( $vi_button_1, $vi_button_2, $vi_toc ),
					static fn( string $t ): bool => '' !== trim( $t )
				)
			)
		);

		$result = Translator::translate_plain_texts( $sources, 'interface_label', 'theme_chrome' );
		if ( ! $result['ok'] ) {
			return array(
				'ok'      => false,
				'code'    => (string) $result['code'],
				'message' => (string) $result['message'],
				'labels'  => $current,
				'preview' => array(),
			);
		}

		$map      = is_array( $result['texts'] ) ? $result['texts'] : array();
		$defaults = self::draft_defaults();
		$preview  = array(
			'header_button_1' => self::map_or_fallback( $vi_button_1, $map, $defaults['header_button_1'] ),
			'header_button_2' => self::map_or_fallback( $vi_button_2, $map, $defaults['header_button_2'] ),
			'toc_heading'     => self::preserve_toc_placeholders(
				$vi_toc,
				self::sanitize_toc( self::map_or_fallback( $vi_toc, $map, $defaults['toc_heading'] ) )
			),
		);
		set_transient( self::preview_key(), $preview, 30 * MINUTE_IN_SECONDS );

		return array(
			'ok'      => true,
			'code'    => 'preview',
			'message' => __( 'Đã tạo đề xuất (chưa lưu). Chỉnh ô bên dưới rồi bấm Lưu nhãn EN.', 'trans' ),
			'labels'  => $current,
			'preview' => $preview,
		);
	}

	public static function dismiss_preview(): void {
		delete_transient( self::preview_key() );
	}

	/**
	 * @return array<string, string>|null
	 */
	public static function preview(): ?array {
		$stored = get_transient( self::preview_key() );
		if ( ! is_array( $stored ) ) {
			return null;
		}

		return array(
			'header_button_1' => self::as_string( $stored['header_button_1'] ?? '' ),
			'header_button_2' => self::as_string( $stored['header_button_2'] ?? '' ),
			'toc_heading'     => self::as_string( $stored['toc_heading'] ?? '' ),
		);
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_button_label( $value ) {
		if ( self::$filtering || is_admin() || ! self::is_en_frontend() ) {
			return $value;
		}

		$which = 'theme_mod_header_button_1' === current_filter() ? 1 : 2;
		$status = self::cta_status( $which );
		if ( ! $status['show'] ) {
			return $value;
		}
		$en = self::get()[ 'header_button_' . $which ];
		if ( '' === $en ) {
			return $value;
		}

		return $en;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_button_link( $value ) {
		if ( self::$filtering || is_admin() || ! self::is_en_frontend() ) {
			return $value;
		}
		$which  = 'theme_mod_header_button_1_link' === current_filter() ? 1 : 2;
		$status = self::cta_status( $which );
		if ( ! $status['show'] ) {
			// Also clear the link if a theme renders the button outside the
			// supported header-element arrays.
			return '';
		}
		// For an external destination EnNav returns the original VI URL.
		// Do not return the already-translated theme_mod value: Polylang may
		// retain an older CTA string after the source was edited or cleared.
		return $status['en_url'];
	}

	/**
	 * Ẩn button-1/2 khỏi mọi vị trí header khi đích EN không dùng được.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function filter_header_elements( $value ) {
		if ( self::$filtering || is_admin() || ! self::is_en_frontend() || ! is_array( $value ) ) {
			return $value;
		}
		$hide1 = ! self::cta_status( 1 )['show'];
		$hide2 = ! self::cta_status( 2 )['show'];
		if ( ! $hide1 && ! $hide2 ) {
			return $value;
		}
		$out = array();
		foreach ( $value as $item ) {
			$item = (string) $item;
			if ( $hide1 && 'button-1' === $item ) {
				continue;
			}
			if ( $hide2 && 'button-2' === $item ) {
				continue;
			}
			$out[] = $item;
		}

		return $out;
	}

	/**
	 * @param mixed  $value
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public static function filter_toc_heading( $value, $key = 'heading_text', $default = '' ) {
		unset( $key, $default );
		if ( self::$filtering || is_admin() || ! self::is_en_frontend() ) {
			return $value;
		}

		$en = self::get()['toc_heading'];
		if ( '' === $en ) {
			$en = self::TOC_DEFAULT_EN;
		}

		return self::preserve_toc_placeholders( self::as_string( $value ), $en );
	}

	/**
	 * @return array{button_1: string, button_2: string, toc: string, button_1_link: string, button_2_link: string}
	 */
	public static function inspect_vi(): array {
		return array(
			'button_1'      => self::raw_theme_mod( 'header_button_1', '' ),
			'button_2'      => self::raw_theme_mod( 'header_button_2', '' ),
			'toc'           => self::raw_toc_heading(),
			'button_1_link' => self::raw_theme_mod( 'header_button_1_link', '' ),
			'button_2_link' => self::raw_theme_mod( 'header_button_2_link', '' ),
		);
	}

	/**
	 * Trạng thái CTA cho admin + frontend.
	 *
	 * @return array{
	 *     show: bool,
	 *     external: bool,
	 *     status: string,
	 *     reason: string,
	 *     vi_url: string,
	 *     en_url: string
	 * }
	 */
	public static function cta_status( int $which ): array {
		$which = 1 === $which ? 1 : 2;
		$url   = self::raw_theme_mod( 'header_button_' . $which . '_link', '' );
		$empty = array(
			'show'     => true,
			'external' => false,
			'status'   => 'ok',
			'reason'   => '',
			'vi_url'   => $url,
			'en_url'   => '',
		);
		if ( '' === $url ) {
			$empty['reason'] = __( 'Không có URL CTA.', 'trans' );

			return $empty;
		}

		$resolved = EnNav::resolve_url( $url );
		$status   = (string) $resolved['status'];
		if ( in_array( $status, array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_ANCHOR, EnNav::STATUS_SWITCHER ), true ) ) {
			return array(
				'show'     => true,
				'external' => true,
				'status'   => $status,
				'reason'   => __( 'Link ngoài / neo — giữ nguyên URL.', 'trans' ),
				'vi_url'   => $url,
				'en_url'   => $url,
			);
		}
		if ( $resolved['usable'] && '' !== $resolved['url'] ) {
			return array(
				'show'     => true,
				'external' => false,
				'status'   => $status,
				'reason'   => __( 'Đã remap sang permalink EN công khai.', 'trans' ),
				'vi_url'   => $url,
				'en_url'   => (string) $resolved['url'],
			);
		}

		$reason = match ( $status ) {
			EnNav::STATUS_DRAFT => __( 'Bản Anh còn nháp — ẩn CTA trên EN.', 'trans' ),
			EnNav::STATUS_WRONG_LANG => __( 'Đích không phải EN — ẩn CTA trên EN.', 'trans' ),
			default => __( 'Thiếu bản Anh công khai — ẩn CTA trên EN.', 'trans' ),
		};

		return array(
			'show'     => false,
			'external' => false,
			'status'   => $status !== '' ? $status : EnNav::STATUS_MISSING,
			'reason'   => $reason,
			'vi_url'   => $url,
			'en_url'   => '',
		);
	}

	/**
	 * @return array{1: array<string, mixed>, 2: array<string, mixed>}
	 */
	public static function cta_report(): array {
		return array(
			1 => self::cta_status( 1 ),
			2 => self::cta_status( 2 ),
		);
	}

	private static function is_en_frontend(): bool {
		if ( ! function_exists( 'pll_current_language' ) ) {
			return false;
		}

		return SiteStatus::TARGET_SLUG === pll_current_language( 'slug' );
	}

	private static function raw_theme_mod( string $name, string $default ): string {
		$previous = self::$filtering;
		self::$filtering = true;
		// Flatsome can register theme_mods as Polylang string translations.
		// Its option filter reads the currently loaded PLL_MO catalogue and
		// can preserve a historical EN value when the VI setting changes.
		// Trans owns CTA mapping: read the original setting for this one
		// synchronous call, without altering the language, options, other
		// translations, or theme-specific theme_mod filters.
		$catalogue = $GLOBALS['l10n']['pll_string'] ?? null;
		$suspend = class_exists( 'PLL_MO', false ) && $catalogue instanceof \PLL_MO;
		if ( $suspend ) {
			unset( $GLOBALS['l10n']['pll_string'] );
		}
		try {
			$value = get_theme_mod( $name, $default );
		} finally {
			if ( $suspend ) {
				$GLOBALS['l10n']['pll_string'] = $catalogue;
			}
			self::$filtering = $previous;
		}

		return self::as_string( $value );
	}

	private static function raw_toc_heading(): string {
		self::$filtering = true;
		try {
			if ( class_exists( 'ezTOC_Option' ) && method_exists( 'ezTOC_Option', 'get' ) ) {
				$value = \ezTOC_Option::get( 'heading_text', 'Table of Contents' );
			} else {
				$opts  = get_option( 'ez-toc-settings', array() );
				$value = is_array( $opts ) ? ( $opts['heading_text'] ?? 'Table of Contents' ) : 'Table of Contents';
			}
		} finally {
			self::$filtering = false;
		}

		return self::as_string( $value );
	}

	/**
	 * @param array<string, string> $map
	 */
	private static function map_or_fallback( string $vi, array $map, string $fallback ): string {
		if ( '' !== $vi && isset( $map[ $vi ] ) && '' !== trim( (string) $map[ $vi ] ) ) {
			return sanitize_text_field( (string) $map[ $vi ] );
		}

		return $fallback;
	}

	private static function preserve_toc_placeholders( string $source, string $target ): string {
		foreach ( array( '%PAGE_TITLE%', '%PAGE_NAME%' ) as $token ) {
			if ( str_contains( $source, $token ) && ! str_contains( $target, $token ) ) {
				$target = trim( $target . ' ' . $token );
			}
		}

		return $target;
	}

	private static function sanitize_toc( string $value ): string {
		$value = sanitize_text_field( $value );
		$value = str_replace(
			array( '%page_title%', '%page_name%' ),
			array( '%PAGE_TITLE%', '%PAGE_NAME%' ),
			$value
		);

		return $value;
	}

	private static function as_string( mixed $value ): string {
		if ( is_string( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	private static function preview_key(): string {
		return 'trans_chrome_label_preview_' . get_current_user_id();
	}
}
