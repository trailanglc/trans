<?php
/**
 * Admin: Tạo menu / footer tiếng Anh (Flatsome) — bố cục tab.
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
 * Trang Settings → Trans Menu & Footer.
 */
final class ThemeChromeAdmin {

	public const PAGE = 'trans-chrome';

	public const TAB_MENU   = 'menu';
	public const TAB_FOOTER = 'footer';
	public const TAB_LINKS  = 'links';
	public const TAB_LABELS = 'labels';
	public const TAB_LANGUAGE = 'language';

	public static function register_page(): void {
		add_options_page(
			__( 'Trans Menu & Footer', 'trans' ),
			__( 'Trans Menu & Footer', 'trans' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	public static function enqueue( string $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}
		$base = dirname( TRANS_FILE ) . '/assets/';
		wp_enqueue_style(
			'trans-chrome-admin',
			plugins_url( 'assets/chrome-admin.css', TRANS_FILE ),
			array(),
			(string) filemtime( $base . 'chrome-admin.css' )
		);
		wp_enqueue_script(
			'trans-chrome-admin',
			plugins_url( 'assets/chrome-admin.js', TRANS_FILE ),
			array(),
			(string) filemtime( $base . 'chrome-admin.js' ),
			true
		);
	}

	public static function handle_preview_menu(): void {
		self::authorize( 'trans_chrome_preview_menu' );
		$source = isset( $_POST['source_menu'] ) ? absint( wp_unslash( $_POST['source_menu'] ) ) : 0;
		$locs   = self::posted_locations();
		$data   = MenuSync::preview( $source, $locs );
		if ( is_array( $data ) ) {
			$data['source_menu'] = $source;
			$data['locations']   = $locs;
		}
		set_transient( self::preview_key(), $data, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_MENU,
			array(
				'source_menu'  => $source,
				'locations'    => implode( ',', $locs ),
				'trans_chrome' => 'preview',
			)
		);
	}

	public static function handle_sync_menu(): void {
		self::authorize( 'trans_chrome_sync_menu' );
		$source = isset( $_POST['source_menu'] ) ? absint( wp_unslash( $_POST['source_menu'] ) ) : 0;
		$locs   = self::posted_locations();
		$assign = ! empty( $_POST['assign_locations'] );
		$result = MenuSync::sync( $source, $locs, $assign );
		set_transient( self::result_key( 'menu' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_MENU,
			array(
				'source_menu'  => $source,
				'locations'    => implode( ',', $locs ),
				'trans_chrome' => $result['ok'] ? 'menu_ok' : 'menu_fail',
			)
		);
	}

	public static function handle_assign_menu(): void {
		self::authorize( 'trans_chrome_assign_menu' );
		$source = isset( $_POST['source_menu'] ) ? absint( wp_unslash( $_POST['source_menu'] ) ) : 0;
		$locs   = self::posted_locations();
		$result = MenuSync::assign_existing( $locs );
		set_transient( self::result_key( 'menu' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_MENU,
			array(
				'source_menu'  => $source,
				'locations'    => implode( ',', $locs ),
				'trans_chrome' => $result['ok'] ? 'assign_ok' : 'assign_fail',
			)
		);
	}

	public static function handle_preview_relabel(): void {
		self::authorize( 'trans_chrome_preview_relabel' );
		$menu_id = isset( $_POST['en_menu_id'] ) ? absint( wp_unslash( $_POST['en_menu_id'] ) ) : 0;
		$ids     = self::posted_item_ids();
		$result  = MenuSync::preview_relabel_from_objects( $menu_id, $ids );
		set_transient( self::result_key( 'relabel' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_MENU,
			array(
				'en_menu_id'   => $menu_id,
				'trans_chrome' => $result['ok'] ? 'relabel_preview' : 'relabel_fail',
			)
		);
	}

	public static function handle_apply_relabel(): void {
		self::authorize( 'trans_chrome_apply_relabel' );
		$menu_id = isset( $_POST['en_menu_id'] ) ? absint( wp_unslash( $_POST['en_menu_id'] ) ) : 0;
		$ids     = self::posted_item_ids();
		$result  = MenuSync::apply_relabel_from_objects( $menu_id, $ids );
		set_transient( self::result_key( 'relabel' ), $result, 10 * MINUTE_IN_SECONDS );
		delete_transient( self::result_key( 'relabel_preview' ) );
		self::redirect(
			self::TAB_MENU,
			array(
				'en_menu_id'   => $menu_id,
				'trans_chrome' => $result['ok'] ? 'relabel_ok' : 'relabel_fail',
			)
		);
	}

	public static function handle_footer(): void {
		self::authorize( 'trans_chrome_footer' );
		$result = FooterSync::create_english( get_current_user_id() );
		set_transient( self::result_key( 'footer' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_FOOTER,
			array(
				'trans_chrome' => $result['ok'] ? 'footer_ok' : 'footer_fail',
			)
		);
	}

	public static function handle_publish_footer(): void {
		self::authorize( 'trans_chrome_publish_footer' );
		$result = FooterSync::publish_english( get_current_user_id() );
		set_transient( self::result_key( 'footer' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_FOOTER,
			array(
				'trans_chrome' => $result['ok'] ? 'footer_publish_ok' : 'footer_publish_fail',
			)
		);
	}

	public static function handle_refresh_links(): void {
		self::authorize( 'trans_chrome_refresh_links' );
		$source = isset( $_POST['source_menu'] ) ? absint( wp_unslash( $_POST['source_menu'] ) ) : 0;
		$result = MenuSync::refresh_links( $source );
		set_transient( self::result_key( 'refresh' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_LINKS,
			array(
				'source_menu'  => $source,
				'trans_chrome' => $result['ok'] ? 'refresh_ok' : 'refresh_fail',
			)
		);
	}

	public static function handle_audit_links(): void {
		self::authorize( 'trans_chrome_audit_links' );
		$source = isset( $_POST['source_menu'] ) ? absint( wp_unslash( $_POST['source_menu'] ) ) : 0;
		$locs   = self::posted_locations();
		$follow = ! empty( $_POST['follow_redirects'] );
		$rows   = MenuSync::audit_links( $source, $locs, $follow );
		set_transient( self::result_key( 'audit' ), $rows, HOUR_IN_SECONDS );
		self::redirect(
			self::TAB_LINKS,
			array(
				'source_menu'  => $source,
				'locations'    => implode( ',', $locs ),
				'trans_chrome' => 'audit',
			)
		);
	}

	public static function handle_save_labels(): void {
		self::authorize( 'trans_chrome_save_labels' );
		$result = ThemeChromeLabels::save(
			array(
				'header_button_1' => isset( $_POST['header_button_1'] ) ? wp_unslash( (string) $_POST['header_button_1'] ) : '',
				'header_button_2' => isset( $_POST['header_button_2'] ) ? wp_unslash( (string) $_POST['header_button_2'] ) : '',
				'toc_heading'     => isset( $_POST['toc_heading'] ) ? wp_unslash( (string) $_POST['toc_heading'] ) : '',
			)
		);
		set_transient( self::result_key( 'labels' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_LABELS,
			array(
				'trans_chrome' => $result['ok'] ? 'labels_ok' : 'labels_fail',
			)
		);
	}

	public static function handle_suggest_labels(): void {
		self::authorize( 'trans_chrome_suggest_labels' );
		$result = ThemeChromeLabels::suggest();
		set_transient( self::result_key( 'labels' ), $result, 10 * MINUTE_IN_SECONDS );
		self::redirect(
			self::TAB_LABELS,
			array(
				'trans_chrome' => $result['ok'] ? 'labels_preview' : 'labels_fail',
			)
		);
	}

	public static function handle_dismiss_labels_preview(): void {
		self::authorize( 'trans_chrome_dismiss_labels_preview' );
		ThemeChromeLabels::dismiss_preview();
		self::redirect(
			self::TAB_LABELS,
			array(
				'trans_chrome' => 'labels_dismissed',
			)
		);
	}

	public static function handle_save_language_switcher(): void {
		self::authorize( 'trans_chrome_save_language_switcher' );
		$input = isset( $_POST['switcher'] ) && is_array( $_POST['switcher'] ) ? wp_unslash( $_POST['switcher'] ) : array();
		$config = LanguageSwitcher::normalize( $input );
		$config['locations'] = array_values( array_intersect( $config['locations'], array_keys( get_registered_nav_menus() ) ) );
		if ( $config !== LanguageSwitcher::settings() ) {
			update_option( LanguageSwitcher::OPTION, $config, true );
			do_action( 'litespeed_purge_all' );
		}
		self::redirect( self::TAB_LANGUAGE, array( 'trans_chrome' => 'language_saved' ) );
	}

	private static function render_tab_language(): void {
		$config = LanguageSwitcher::settings();
		if ( isset( $_GET['trans_chrome'] ) && 'language_saved' === $_GET['trans_chrome'] ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Đã lưu cấu hình chuyển ngôn ngữ.', 'trans' ) . '</p></div>';
		}
		if ( ! function_exists( 'pll_the_languages' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Cần bật Polylang và cấu hình tiếng Việt, tiếng Anh.', 'trans' ) . '</p></div>';
		}
		echo '<div class="trans-chrome-panel"><h2>' . esc_html__( 'Chuyển ngôn ngữ cho khách', 'trans' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'trans_chrome_save_language_switcher' );
		echo '<input type="hidden" name="action" value="trans_chrome_save_language_switcher">';
		echo '<p><label><input type="checkbox" name="switcher[enabled]" value="1" ' . checked( $config['enabled'], true, false ) . '> ' . esc_html__( 'Hiển thị tự động', 'trans' ) . '</label></p>';
		echo '<fieldset><legend><strong>' . esc_html__( 'Vị trí', 'trans' ) . '</strong></legend>';
		foreach ( array( 'footer' => 'Cuối trang / Footer (mặc định)', 'header' => 'Menu header', 'floating' => 'Nút nổi góc màn hình', 'manual' => 'Chỉ dùng shortcode' ) as $value => $label ) {
			echo '<p><label><input type="radio" name="switcher[position]" value="' . esc_attr( $value ) . '" ' . checked( $config['position'], $value, false ) . '> ' . esc_html__( $label, 'trans' ) . '</label></p>';
		}
		echo '</fieldset><fieldset><legend><strong>' . esc_html__( 'Vị trí menu header (tùy chọn)', 'trans' ) . '</strong></legend><p class="description">' . esc_html__( 'Không chọn: tự nhận diện menu chính/mobile. Nếu không có menu phù hợp, hiện ở cuối trang.', 'trans' ) . '</p>';
		foreach ( get_registered_nav_menus() as $value => $label ) {
			echo '<p><label><input type="checkbox" name="switcher[locations][]" value="' . esc_attr( $value ) . '" ' . checked( in_array( $value, $config['locations'], true ), true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '</fieldset><fieldset><legend><strong>' . esc_html__( 'Kiểu hiển thị', 'trans' ) . '</strong></legend>';
		foreach ( array( 'inline' => 'Danh sách ngang', 'dropdown' => 'Menu xổ xuống', 'compact' => 'Mã VI / EN' ) as $value => $label ) {
			echo '<p><label><input type="radio" name="switcher[style]" value="' . esc_attr( $value ) . '" ' . checked( $config['style'], $value, false ) . '> ' . esc_html__( $label, 'trans' ) . '</label></p>';
		}
		echo '</fieldset><p><label><input type="checkbox" name="switcher[flags]" value="1" ' . checked( $config['flags'], true, false ) . '> ' . esc_html__( 'Hiển thị quốc kỳ', 'trans' ) . '</label></p>';
		submit_button( __( 'Lưu cấu hình', 'trans' ) );
		echo '</form></div><div class="trans-chrome-panel"><h2>Shortcode</h2><p><code>[trans_language_switcher]</code></p><p><code>[trans_language_switcher style="dropdown" flags="yes"]</code></p><p><code>[trans_language_switcher style="compact" flags="no"]</code></p><p>' . esc_html__( 'Chèn shortcode vào UX Block, widget hoặc nội dung. Tắt hiển thị tự động hoặc chọn Chỉ dùng shortcode nếu muốn tự bố trí. Shortcode vẫn hoạt động khi tắt tự động. Link chưa có bản dịch công khai sẽ không bấm được.', 'trans' ) . '</p><p>' . esc_html__( 'Nếu website có cache trang, xóa cache sau khi thay đổi bố cục hoặc vị trí. Menu Polylang hiện có được ưu tiên.', 'trans' ) . '</p></div>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền xem trang này.', 'trans' ) );
		}

		$tab             = self::current_tab();
		if ( self::TAB_LANGUAGE === $tab ) {
			echo '<div class="wrap trans-chrome-wrap" id="trans-chrome-root"><h1>' . esc_html__( 'Trans — Menu & Footer', 'trans' ) . '</h1>';
			echo Plugin::documentation_link( true );
			self::render_tabs( $tab, 0, array() );
			self::render_tab_language();
			echo '</div>';
			return;
		}
		$source_selected = isset( $_GET['source_menu'] ) ? absint( wp_unslash( $_GET['source_menu'] ) ) : 0;
		$loc_query       = isset( $_GET['locations'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['locations'] ) ) : '';
		$selected_locs   = array_values( array_filter( array_map( 'sanitize_key', explode( ',', $loc_query ) ) ) );
		if ( array() === $selected_locs ) {
			$selected_locs = array( 'primary', 'primary_mobile' );
		}

		$preview         = self::TAB_MENU === $tab ? get_transient( self::preview_key() ) : null;
		$menu_result     = self::TAB_MENU === $tab ? get_transient( self::result_key( 'menu' ) ) : null;
		$relabel_result  = self::TAB_MENU === $tab ? get_transient( self::result_key( 'relabel' ) ) : null;
		$footer_result   = self::TAB_FOOTER === $tab ? get_transient( self::result_key( 'footer' ) ) : null;
		$refresh_result  = self::TAB_LINKS === $tab ? get_transient( self::result_key( 'refresh' ) ) : null;
		$labels_result   = self::TAB_LABELS === $tab ? get_transient( self::result_key( 'labels' ) ) : null;
		$audit_rows      = get_transient( self::result_key( 'audit' ) );
		$footer_info     = FooterSync::inspect();
		$locations       = self::display_locations();
		$all_locations   = MenuSync::locations();
		$preview_stale   = self::is_preview_stale( $preview, $source_selected, $selected_locs );
		$loc_assignment  = self::location_assignment_rows( array_keys( $locations ) );

		$stale_attr = $preview_stale ? '1' : '0';
		echo '<div class="wrap trans-chrome-wrap" id="trans-chrome-root" data-preview-stale="' . esc_attr( $stale_attr ) . '">';
		echo '<h1>' . esc_html__( 'Trans — Menu & Footer', 'trans' ) . '</h1>';
		echo Plugin::documentation_link( true );


		self::render_summary( $loc_assignment, $footer_info, $audit_rows );
		self::render_tabs( $tab, $source_selected, $selected_locs );
		self::render_flash( $tab, $menu_result, $footer_result, $refresh_result, $labels_result, $relabel_result );

		if ( self::TAB_MENU === $tab ) {
			self::render_tab_menu(
				MenuSync::source_menus(),
				$locations,
				$all_locations,
				$loc_assignment,
				$source_selected,
				$selected_locs,
				$preview,
				$preview_stale,
				$relabel_result
			);
		} elseif ( self::TAB_FOOTER === $tab ) {
			self::render_tab_footer( $footer_info );
		} elseif ( self::TAB_LINKS === $tab ) {
			self::render_tab_links( $source_selected, $selected_locs, $locations, $audit_rows );
		} else {
			self::render_tab_labels(
				ThemeChromeLabels::inspect_vi(),
				ThemeChromeLabels::get(),
				ThemeChromeLabels::preview(),
				ThemeChromeLabels::cta_report()
			);
		}

		echo '</div>';
	}

	/**
	 * @param list<array<string, mixed>>|false|mixed $audit_rows
	 * @param array<string, array<string, mixed>>    $loc_assignment
	 * @param array<string, mixed>                   $footer_info
	 */
	private static function render_summary( array $loc_assignment, array $footer_info, $audit_rows ): void {
		$en_bits = array();
		foreach ( $loc_assignment as $row ) {
			if ( ! empty( $row['en_menu_id'] ) ) {
				$en_bits[] = (string) $row['friendly'] . ' #' . (int) $row['en_menu_id'];
			}
		}
		$menu_text = array() !== $en_bits
			? implode( ' · ', $en_bits )
			: __( 'Chưa gán menu EN', 'trans' );

		$guest = self::footer_guest_label( $footer_info );
		$links = __( 'Chưa kiểm tra', 'trans' );
		if ( is_array( $audit_rows ) ) {
			$needs = self::count_audit_needs( $audit_rows );
			$links = sprintf(
				/* translators: 1: needs action, 2: total rows. */
				__( '%1$d cần xử lý / %2$d mục', 'trans' ),
				$needs,
				count( $audit_rows )
			);
		}

		echo '<div class="trans-chrome-summary" role="status">';
		echo '<p class="trans-chrome-summary__item"><strong>' . esc_html__( 'Menu EN', 'trans' ) . '</strong> ' . esc_html( $menu_text ) . '</p>';
		echo '<p class="trans-chrome-summary__item"><strong>' . esc_html__( 'Footer EN', 'trans' ) . '</strong> ' . esc_html( $guest ) . '</p>';
		echo '<p class="trans-chrome-summary__item"><strong>' . esc_html__( 'Link', 'trans' ) . '</strong> ' . esc_html( $links ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param list<string> $selected_locs
	 */
	private static function render_tabs( string $tab, int $source, array $selected_locs ): void {
		$tabs = array(
			self::TAB_MENU   => __( 'Menu', 'trans' ),
			self::TAB_FOOTER => __( 'Footer', 'trans' ),
			self::TAB_LINKS  => __( 'Kiểm tra link', 'trans' ),
			self::TAB_LABELS => __( 'Nhãn giao diện', 'trans' ),
			self::TAB_LANGUAGE => __( 'Chuyển ngôn ngữ', 'trans' ),
		);
		$base = array(
			'page'        => self::PAGE,
			'source_menu' => $source > 0 ? $source : null,
			'locations'   => array() !== $selected_locs ? implode( ',', $selected_locs ) : null,
		);
		echo '<nav class="trans-chrome-tabs" aria-label="' . esc_attr__( 'Phần Trans Menu & Footer', 'trans' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			$args       = array_filter(
				array_merge(
					$base,
					array( 'trans_tab' => $slug )
				),
				static fn( $v ) => null !== $v && '' !== $v && 0 !== $v
			);
			$url        = add_query_arg( $args, admin_url( 'options-general.php' ) );
			$active     = $tab === $slug ? ' is-active' : '';
			$aria       = $tab === $slug ? ' aria-current="page"' : '';
			echo '<a class="' . esc_attr( trim( $active ) ) . '" href="' . esc_url( $url ) . '"' . $aria . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * @param list<array{id: int, name: string, count: int}> $menus
	 * @param array<string, string>                          $locations
	 * @param array<string, string>                          $all_locations
	 * @param array<string, array<string, mixed>>            $loc_assignment
	 * @param list<string>                                   $selected_locs
	 * @param array<string, mixed>|false|mixed               $preview
	 */
	private static function render_tab_menu(
		array $menus,
		array $locations,
		array $all_locations,
		array $loc_assignment,
		int $source_selected,
		array $selected_locs,
		$preview,
		bool $preview_stale,
		$relabel_result = null
	): void {
		echo '<div class="trans-chrome-panel" role="region" aria-label="' . esc_attr__( 'Menu', 'trans' ) . '">';
		echo '<h2>' . esc_html__( 'Menu theo ngôn ngữ', 'trans' ) . '</h2>';


		$fallback_locs = array();
		foreach ( $loc_assignment as $row ) {
			if ( ! empty( $row['fallback'] ) ) {
				$fallback_locs[] = (string) ( $row['friendly'] ?? $row['loc'] ?? '' );
			}
		}
		if ( array() !== $fallback_locs ) {
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: %s: location names. */
					__( 'Các vị trí đang dùng menu Việt tạm trên bản Anh: %s.', 'trans' ),
					implode( ', ', $fallback_locs )
				)
			) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="trans-chrome-menu-form">';
		echo '<input type="hidden" name="action" value="trans_chrome_preview_menu" />';
		wp_nonce_field( 'trans_chrome_preview_menu' );

		echo '<div class="trans-chrome-menu-grid"><section class="trans-chrome-menu-source"><h3>' . esc_html__( 'Menu nguồn', 'trans' ) . '</h3>';
		echo '<label for="trans-source-menu">' . esc_html__( 'Chọn menu tiếng Việt', 'trans' ) . '</label>';
		echo '<select name="source_menu" id="trans-source-menu" required>';
		echo '<option value="">' . esc_html__( '— Chọn —', 'trans' ) . '</option>';
		foreach ( $menus as $menu ) {
			printf(
				'<option value="%d"%s>%s (#%d, %d mục)</option>',
				(int) $menu['id'],
				selected( $source_selected, (int) $menu['id'], false ),
				esc_html( $menu['name'] ),
				(int) $menu['id'],
				(int) $menu['count']
			);
		}
		echo '</select></section><section class="trans-chrome-menu-positions"><h3>' . esc_html__( 'Vị trí menu tiếng Anh', 'trans' ) . '</h3>';
		echo '<ul class="trans-chrome-loc-list">';
		foreach ( $locations as $loc => $label ) {
			$row     = $loc_assignment[ $loc ] ?? array();
			$checked = in_array( $loc, $selected_locs, true );
			echo '<li>';
			echo '<label><input type="checkbox" name="locations[]" value="' . esc_attr( $loc ) . '"' . checked( $checked, true, false ) . ' /> ';
			echo esc_html( $label ) . '</label>';
			echo '<div class="trans-chrome-loc-status">';
			echo self::format_location_status_html( $row );
			echo '</div></li>';
		}
		echo '</ul>';
		echo '</section></div>';

		echo '<details class="trans-chrome-details"><summary>' . esc_html__( 'Chi tiết kỹ thuật', 'trans' ) . '</summary>';
		echo '<ul>';
		foreach ( $all_locations as $loc => $label ) {
			echo '<li><code>' . esc_html( $loc ) . '</code> — ' . esc_html( $label ) . '</li>';
		}
		echo '</ul></details>';

		echo '<div class="trans-chrome-actions">';
		submit_button( __( 'Xem trước menu', 'trans' ), 'primary', 'submit', false );
		echo '</div></form>';


		if ( is_array( $preview ) && ! empty( $preview['ok'] ) && is_array( $preview['items'] ) ) {
			if ( $preview_stale ) {
				echo '<div class="notice notice-warning trans-chrome-stale"><p>' . esc_html__(
					'Lựa chọn menu/vị trí đã đổi sau lần xem trước. Hãy xem trước lại trước khi tạo hoặc cập nhật EN.',
					'trans'
				) . '</p></div>';
			}
			self::render_preview_block( $preview, $source_selected, $selected_locs, $preview_stale );
		} elseif ( is_array( $preview ) && empty( $preview['ok'] ) ) {
			echo '<div class="notice notice-error trans-chrome-flash"><p>' . esc_html( (string) ( $preview['message'] ?? '' ) ) . '</p></div>';
		}

		$managed_en = MenuSync::find_managed_en_menu_for_locations( array_keys( $locations ) );
		if ( $managed_en > 0 ) {
			echo '<details class="trans-chrome-details trans-chrome-menu-tools"' . ( false !== $relabel_result && null !== $relabel_result ? ' open' : '' ) . '><summary>' . esc_html__( 'Quản lý menu Anh đã có', 'trans' ) . '</summary>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="trans-chrome-actions">';
			echo '<input type="hidden" name="action" value="trans_chrome_assign_menu" />';
			wp_nonce_field( 'trans_chrome_assign_menu' );
			echo '<input type="hidden" name="source_menu" value="' . esc_attr( (string) $source_selected ) . '" />';
			foreach ( $selected_locs as $loc ) {
				echo '<input type="hidden" name="locations[]" value="' . esc_attr( $loc ) . '" />';
			}
			submit_button(
				sprintf(
					/* translators: %d: EN menu ID. */
					__( 'Gán menu EN hiện có (#%d) — không dịch lại', 'trans' ),
					$managed_en
				),
				'secondary',
				'submit',
				false
			);
			echo '<p class="description">' . esc_html__( 'Chỉ ghi Polylang nav_menus cho vị trí đã tick. Bỏ qua vị trí đã có menu EN chỉnh tay.', 'trans' ) . '</p>';
			echo '</form>';

			self::render_relabel_block( $managed_en, $relabel_result );
			echo '</details>';
		}

		echo '</div>';
	}

	/**
	 * @param array<string, mixed>|false|mixed $relabel_result
	 */
	private static function render_relabel_block( int $en_menu_id, $relabel_result ): void {
		$items = wp_get_nav_menu_items( $en_menu_id, array( 'post_status' => 'any' ) );
		if ( ! is_array( $items ) || array() === $items ) {
			return;
		}

		echo '<div class="trans-chrome-relabel">';
		echo '<h3>' . esc_html__( 'Nhãn menu EN từ đối tượng', 'trans' ) . '</h3>';
		echo '<p class="description">' . esc_html__(
			'Khi mục EN còn nhãn Việt đã lưu: chọn mục → xem trước nhãn mới từ trang/term EN → lưu. Không gọi API. Giữ URL / thứ tự / icon.',
			'trans'
		) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="trans_chrome_preview_relabel" />';
		wp_nonce_field( 'trans_chrome_preview_relabel' );
		echo '<input type="hidden" name="en_menu_id" value="' . esc_attr( (string) $en_menu_id ) . '" />';
		echo '<ul class="trans-chrome-loc-list">';
		foreach ( $items as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}
			$id = (int) $item->ID;
			echo '<li><label><input type="checkbox" name="item_ids[]" value="' . esc_attr( (string) $id ) . '" /> ';
			echo esc_html( (string) ( $item->title ?? '' ) ) . ' <code>#' . esc_html( (string) $id ) . '</code></label></li>';
		}
		echo '</ul>';
		echo '<div class="trans-chrome-actions">';
		submit_button( __( 'Xem trước nhãn từ đối tượng EN', 'trans' ), 'secondary', 'submit', false );
		echo '</div></form>';

		if ( is_array( $relabel_result ) && ! empty( $relabel_result['ok'] ) && isset( $relabel_result['rows'] ) && is_array( $relabel_result['rows'] ) ) {
			$changed = array();
			echo '<div class="trans-chrome-table-wrap"><table class="widefat striped"><thead><tr>';
			echo '<th>' . esc_html__( 'Nhãn cũ', 'trans' ) . '</th><th>' . esc_html__( 'Nhãn mới', 'trans' ) . '</th><th>' . esc_html__( 'Đổi?', 'trans' ) . '</th>';
			echo '</tr></thead><tbody>';
			foreach ( $relabel_result['rows'] as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$is_changed = ! empty( $row['changed'] );
				if ( $is_changed ) {
					$changed[] = (int) ( $row['item_id'] ?? 0 );
				}
				echo '<tr>';
				echo '<td>' . esc_html( (string) ( $row['old_title'] ?? '' ) ) . '</td>';
				echo '<td>' . esc_html( '' !== (string) ( $row['new_title'] ?? '' ) ? (string) $row['new_title'] : '—' ) . '</td>';
				echo '<td>' . esc_html( $is_changed ? __( 'Có', 'trans' ) : __( 'Không', 'trans' ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
			if ( array() !== $changed ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="trans-chrome-actions">';
				echo '<input type="hidden" name="action" value="trans_chrome_apply_relabel" />';
				wp_nonce_field( 'trans_chrome_apply_relabel' );
				echo '<input type="hidden" name="en_menu_id" value="' . esc_attr( (string) $en_menu_id ) . '" />';
				foreach ( $changed as $cid ) {
					echo '<input type="hidden" name="item_ids[]" value="' . esc_attr( (string) $cid ) . '" />';
				}
				submit_button( __( 'Lưu nhãn đã chọn', 'trans' ), 'primary', 'submit', false );
				echo '</form>';
			}
		} elseif ( is_array( $relabel_result ) && empty( $relabel_result['ok'] ) && ! empty( $relabel_result['message'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) $relabel_result['message'] ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $footer_info
	 */
	private static function render_tab_footer( array $footer_info ): void {
		echo '<div class="trans-chrome-panel" role="region" aria-label="' . esc_attr__( 'Footer', 'trans' ) . '">';
		echo '<h2>' . esc_html__( 'Footer Flatsome', 'trans' ) . '</h2>';
		echo '<p class="description">' . esc_html__(
			'Footer UX Block (Theme Options) khác với vị trí Footer Menu. Location footer trống vẫn có thể hiện footer từ UX Block.',
			'trans'
		) . '</p>';

		$guest = self::footer_guest_label( $footer_info );
		echo '<p><strong>' . esc_html__( 'Khách bản Anh đang thấy:', 'trans' ) . '</strong> ' . esc_html( $guest ) . '</p>';

		$source_id = (int) ( $footer_info['source_block_id'] ?? 0 );
		$target_id = (int) ( $footer_info['target_block_id'] ?? 0 );
		$status    = (string) ( $footer_info['target_status'] ?? '' );
		$source    = $source_id > 0 ? get_post( $source_id ) : null;
		$target    = $target_id > 0 ? get_post( $target_id ) : null;

		echo '<div class="trans-chrome-card-grid">';
		echo '<div class="trans-chrome-card"><h3>' . esc_html__( 'Nguồn Việt', 'trans' ) . '</h3>';
		if ( $source instanceof \WP_Post ) {
			echo '<p><strong>' . esc_html( $source->post_title ) . '</strong></p>';
			echo '<p class="trans-chrome-card__meta">' . esc_html__( 'Trạng thái:', 'trans' ) . ' ' . esc_html( $source->post_status ) . '</p>';
			$edit = get_edit_post_link( $source_id, 'raw' );
			if ( is_string( $edit ) && '' !== $edit ) {
				echo '<p><a class="button button-secondary" href="' . esc_url( $edit ) . '">' . esc_html__( 'Mở footer Việt', 'trans' ) . '</a></p>';
			}
		} else {
			echo '<p>' . esc_html__( 'Chưa xác định UX Block nguồn.', 'trans' ) . '</p>';
		}
		echo '</div>';

		echo '<div class="trans-chrome-card"><h3>' . esc_html__( 'Bản Anh', 'trans' ) . '</h3>';
		if ( $target instanceof \WP_Post ) {
			echo '<p><strong>' . esc_html( $target->post_title ) . '</strong></p>';
			echo '<p class="trans-chrome-card__meta">' . esc_html__( 'Trạng thái:', 'trans' ) . ' ';
			echo '<span class="trans-chrome-badge ' . esc_attr( 'publish' === $status ? 'trans-chrome-badge--ok' : 'trans-chrome-badge--warn' ) . '">';
			echo esc_html( 'publish' === $status ? __( 'Đã xuất bản', 'trans' ) : __( 'Nháp', 'trans' ) );
			echo '</span></p>';
			if ( 'publish' !== $status ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 0.5rem 0.5rem 0">';
				echo '<input type="hidden" name="action" value="trans_chrome_publish_footer" />';
				wp_nonce_field( 'trans_chrome_publish_footer' );
				submit_button( __( 'Xuất bản footer tiếng Anh', 'trans' ), 'primary', 'submit', false );
				echo '</form>';
			}
			$edit = get_edit_post_link( $target_id, 'raw' );
			if ( is_string( $edit ) && '' !== $edit ) {
				$btn = 'publish' === $status
					? __( 'Mở footer tiếng Anh', 'trans' )
					: __( 'Mở bản nháp (tuỳ chọn)', 'trans' );
				$class = 'publish' === $status ? 'button button-primary' : 'button button-secondary';
				echo '<p style="display:inline-block;margin:0"><a class="' . esc_attr( $class ) . '" href="' . esc_url( $edit ) . '">' . esc_html( $btn ) . '</a></p>';
			}
		} else {
			echo '<p>' . esc_html__( 'Chưa có bản Anh.', 'trans' ) . '</p>';
		}
		echo '</div></div>';

		if ( 'ux_block' === ( $footer_info['mode'] ?? '' ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="trans-chrome-actions">';
			echo '<input type="hidden" name="action" value="trans_chrome_footer" />';
			wp_nonce_field( 'trans_chrome_footer' );
			$label = $target_id > 0
				? __( 'Cập nhật / đồng bộ footer tiếng Anh', 'trans' )
				: __( 'Tạo footer tiếng Anh', 'trans' );
			$primary = $target_id > 0 ? 'secondary' : 'primary';
			submit_button( $label, $primary, 'submit', false );
			echo '</form>';
			echo '<p class="description">' . esc_html__(
				'Nháp Anh → bản Anh vẫn thấy footer Việt. Bấm Xuất bản footer tiếng Anh trên thẻ Bản Anh (không cần vào UX Builder). Bản Việt giữ footer Việt.',
				'trans'
			) . '</p>';
		}

		echo '<details class="trans-chrome-details"><summary>' . esc_html__( 'Chi tiết kỹ thuật', 'trans' ) . '</summary>';
		echo '<ul>';
		echo '<li>' . esc_html__( 'Nguồn', 'trans' ) . ': <code>' . esc_html( (string) ( $footer_info['mode'] ?? '' ) ) . '</code></li>';
		echo '<li>footer_block: <code>' . esc_html( (string) ( $footer_info['theme_ref'] ?? '' ) ) . '</code></li>';
		echo '<li>' . esc_html__( 'UX Block nguồn', 'trans' ) . ': ' . ( $source_id > 0 ? '#' . $source_id : '—' ) . '</li>';
		echo '<li>' . esc_html__( 'UX Block Anh', 'trans' ) . ': ' . ( $target_id > 0 ? '#' . $target_id . ' (' . esc_html( $status ) . ')' : '—' ) . '</li>';
		foreach ( (array) ( $footer_info['notes'] ?? array() ) as $note ) {
			echo '<li>' . esc_html( (string) $note ) . '</li>';
		}
		echo '</ul></details>';
		echo '</div>';
	}

	/**
	 * @param list<string>                     $selected_locs
	 * @param array<string, string>            $locations
	 * @param list<array<string, mixed>>|mixed $audit_rows
	 */
	private static function render_tab_links( int $source_selected, array $selected_locs, array $locations, $audit_rows ): void {
		echo '<div class="trans-chrome-panel" role="region" aria-label="' . esc_attr__( 'Kiểm tra link', 'trans' ) . '">';
		echo '<h2>' . esc_html__( 'Link điều hướng tiếng Anh', 'trans' ) . '</h2>';

		echo '<div class="trans-chrome-card-grid">';
		echo '<div class="trans-chrome-card"><h3>' . esc_html__( 'Kiểm tra link EN', 'trans' ) . '</h3>';
		echo '<p>' . esc_html__( 'Chẩn đoán — không đổi mapping. Chỉ chạy khi bấm.', 'trans' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="trans_chrome_audit_links" />';
		wp_nonce_field( 'trans_chrome_audit_links' );
		echo '<input type="hidden" name="source_menu" value="' . esc_attr( (string) $source_selected ) . '" />';
		foreach ( $selected_locs as $loc ) {
			echo '<input type="hidden" name="locations[]" value="' . esc_attr( $loc ) . '" />';
		}
		echo '<p><label><input type="checkbox" name="follow_redirects" value="1" /> ';
		echo esc_html__( 'Lần theo redirect (cùng site)', 'trans' ) . '</label></p>';
		submit_button( __( 'Kiểm tra link EN', 'trans' ), 'primary', 'submit', false );
		echo '</form></div>';

		echo '<div class="trans-chrome-card"><h3>' . esc_html__( 'Làm mới đích link', 'trans' ) . '</h3>';
		echo '<p>' . esc_html__( 'Cập nhật URL trên menu EN theo EnNav. Không dịch lại nhãn.', 'trans' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="trans_chrome_refresh_links" />';
		wp_nonce_field( 'trans_chrome_refresh_links' );
		echo '<input type="hidden" name="source_menu" value="' . esc_attr( (string) $source_selected ) . '" />';
		submit_button( __( 'Làm mới đích link', 'trans' ), 'secondary', 'submit', false );
		echo '</form></div></div>';

		if ( $source_selected <= 0 ) {
			echo '<p class="description">' . esc_html__( 'Chọn menu Việt ở tab Menu (và xem trước) để kiểm tra đúng nguồn.', 'trans' ) . '</p>';
		}

		if ( is_array( $audit_rows ) ) {
			self::render_audit_block( $audit_rows, $locations );
		} else {
			echo '<p class="description">' . esc_html__( 'Chưa có kết quả kiểm tra trong phiên này.', 'trans' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * @param array<string, string>             $vi_labels
	 * @param array<string, string>             $en_labels
	 * @param array<string, string>|null|mixed  $label_preview
	 * @param array<int, array<string, mixed>>  $cta_report
	 */
	private static function render_tab_labels( array $vi_labels, array $en_labels, $label_preview, array $cta_report ): void {
		echo '<div class="trans-chrome-panel" role="region" aria-label="' . esc_attr__( 'Nhãn giao diện', 'trans' ) . '">';
		echo '<h2>' . esc_html__( 'Nhãn CTA & Easy TOC (EN)', 'trans' ) . '</h2>';
		echo '<p class="description">' . esc_html__(
			'Nút 1 và Nút 2 tương ứng với vị trí trong Flatsome. Nhập nhãn tiếng Anh hoặc tạo đề xuất dịch, sau đó bấm Lưu để áp dụng cho giao diện tiếng Anh.',
			'trans'
		) . '</p>';

		$defaults    = ThemeChromeLabels::draft_defaults();
		$form_values = $en_labels;
		if ( is_array( $label_preview ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html__(
				'Đang có đề xuất chưa lưu. Guest vẫn dùng nhãn đã lưu.',
				'trans'
			) . '</p></div>';
			$form_values = array(
				'header_button_1' => $label_preview['header_button_1'] !== '' ? $label_preview['header_button_1'] : $en_labels['header_button_1'],
				'header_button_2' => $label_preview['header_button_2'] !== '' ? $label_preview['header_button_2'] : $en_labels['header_button_2'],
				'toc_heading'     => $label_preview['toc_heading'] !== '' ? $label_preview['toc_heading'] : $en_labels['toc_heading'],
			);
		}
		foreach ( array( 'header_button_1', 'header_button_2', 'toc_heading' ) as $fill_key ) {
			if ( '' === (string) ( $form_values[ $fill_key ] ?? '' ) ) {
				$form_values[ $fill_key ] = $defaults[ $fill_key ];
			}
		}

		$cards = array(
			array(
				'key'   => 'header_button_1',
				'title' => __( 'Nút 1', 'trans' ),
				'vi'    => $vi_labels['button_1'] ?? '',
				'cta'   => 1,
			),
			array(
				'key'   => 'header_button_2',
				'title' => __( 'Nút 2', 'trans' ),
				'vi'    => $vi_labels['button_2'] ?? '',
				'cta'   => 2,
			),
			array(
				'key'   => 'toc_heading',
				'title' => __( 'Tiêu đề mục lục', 'trans' ),
				'vi'    => $vi_labels['toc'] ?? '',
				'cta'   => 0,
			),
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="trans_chrome_save_labels" />';
		wp_nonce_field( 'trans_chrome_save_labels' );
		echo '<div class="trans-chrome-label-row">';
		foreach ( $cards as $card ) {
			$key    = $card['key'];
			$saved  = (string) ( $en_labels[ $key ] ?? '' );
			$suggest = is_array( $label_preview ) ? (string) ( $label_preview[ $key ] ?? '' ) : '';
			echo '<div class="trans-chrome-card trans-chrome-label-card">';
			echo '<h3>' . esc_html( (string) $card['title'] ) . '</h3>';
			echo '<p><span class="description">' . esc_html__( 'VI', 'trans' ) . '</span><br /><strong>' . esc_html( (string) $card['vi'] ) . '</strong></p>';
			echo '<p><span class="description">' . esc_html__( 'EN đang hiển thị (đã lưu)', 'trans' ) . '</span><br />';
			echo esc_html( '' !== $saved ? $saved : __( 'Mặc định / trống', 'trans' ) ) . '</p>';
			if ( '' !== $suggest && $suggest !== $saved ) {
				echo '<p><span class="description">' . esc_html__( 'Đề xuất chưa lưu', 'trans' ) . '</span><br /><code>' . esc_html( $suggest ) . '</code></p>';
			}
			if ( $card['cta'] > 0 ) {
				$row = $cta_report[ (int) $card['cta'] ] ?? array();
				echo '<p>' . self::format_cta_status_html( $row ) . '</p>';
				$vi_url = (string) ( $row['vi_url'] ?? '' );
				$en_url = (string) ( $row['en_url'] ?? '' );
				if ( '' !== $vi_url || '' !== $en_url ) {
					echo '<details class="trans-chrome-details"><summary>' . esc_html__( 'URL đầy đủ', 'trans' ) . '</summary>';
					if ( $vi_url === $en_url || ( ! empty( $row['external'] ) && '' === $en_url ) ) {
						echo '<p class="trans-chrome-url"><code>' . esc_html( $vi_url ) . '</code></p>';
					} else {
						echo '<p>VI: <code class="trans-chrome-url">' . esc_html( $vi_url ) . '</code></p>';
						echo '<p>EN: <code class="trans-chrome-url">' . esc_html( '' !== $en_url ? $en_url : '—' ) . '</code></p>';
					}
					echo '</details>';
				}
			}
			echo '<div class="trans-chrome-label-fields"><label for="trans-' . esc_attr( $key ) . '">' . esc_html__( 'Nhãn EN đang chỉnh', 'trans' ) . '</label>';
			echo '<input type="text" id="trans-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) ( $form_values[ $key ] ?? '' ) ) . '" />';
			echo '</div></div>';
		}
		echo '</div>';

		echo '<div class="trans-chrome-actions">';
		submit_button( __( 'Lưu nhãn EN', 'trans' ), 'primary', 'submit', false );
		echo '</div></form>';

		echo '<div class="trans-chrome-actions">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="trans_chrome_suggest_labels" />';
		wp_nonce_field( 'trans_chrome_suggest_labels' );
		submit_button( __( 'Tạo đề xuất dịch', 'trans' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( is_array( $label_preview ) ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="trans_chrome_dismiss_labels_preview" />';
			wp_nonce_field( 'trans_chrome_dismiss_labels_preview' );
			submit_button( __( 'Bỏ đề xuất', 'trans' ), 'delete', 'submit', false );
			echo '</form>';
		}
		echo '</div>';
		echo '<p class="description">' . esc_html__( 'Đề xuất không ghi option. Lưu mới áp dụng lên guest.', 'trans' ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param array<string, mixed> $preview
	 * @param list<string>         $selected_locs
	 */
	private static function render_preview_block( array $preview, int $source_selected, array $selected_locs, bool $stale ): void {
		$source = wp_get_nav_menu_object( $source_selected );
		$name   = $source ? (string) $source->name : '#' . $source_selected;
		$locs   = array_map( array( self::class, 'friendly_location' ), $selected_locs );
		echo '<section class="trans-chrome-menu-review" aria-labelledby="trans-chrome-menu-review-title">';
		echo '<h3 id="trans-chrome-menu-review-title">' . esc_html__( 'Xem trước menu', 'trans' ) . '</h3>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: menu name, 2: locations. */
				__( 'Nguồn: %1$s · Vị trí: %2$s', 'trans' ),
				$name,
				implode( ', ', $locs )
			)
		) . '</p>';

		if ( ! empty( $preview['manual_locations'] ) && is_array( $preview['manual_locations'] ) ) {
			$manual = array();
			foreach ( array_keys( $preview['manual_locations'] ) as $loc ) {
				$manual[] = self::friendly_location( (string) $loc );
			}
			echo '<p><span class="trans-chrome-badge trans-chrome-badge--warn">' . esc_html__( 'Menu EN chỉnh tay — bỏ qua khi gán', 'trans' ) . '</span> ';
			echo esc_html( implode( ', ', $manual ) ) . '</p>';
		}
		$will = array();
		foreach ( $selected_locs as $loc ) {
			if ( ! empty( $preview['manual_locations'][ $loc ] ) ) {
				continue;
			}
			$will[] = self::friendly_location( $loc );
		}
		if ( array() !== $will ) {
			echo '<p>' . esc_html__( 'Sẽ gán (nếu tick bên dưới):', 'trans' ) . ' ' . esc_html( implode( ', ', $will ) ) . '</p>';
		}
		if ( ! empty( $preview['existing_target'] ) ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %d: menu ID. */
					__( 'Cập nhật menu EN #%d do Trans quản lý (không tạo trùng).', 'trans' ),
					(int) $preview['existing_target']
				)
			) . '</p>';
		}

		$items = is_array( $preview['items'] ?? null ) ? $preview['items'] : array();
		$depth = self::item_depths( $items );

		echo '<div class="trans-chrome-toolbar">';
		echo '<label><input type="checkbox" data-trans-filter="preview" /> ' . esc_html__( 'Chỉ hiện mục cần xử lý', 'trans' ) . '</label>';
		echo '</div>';

		echo '<div class="trans-chrome-table-wrap trans-chrome-table-desktop">';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Nhãn Việt', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Nhãn Anh', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Đích EN', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Trạng thái', 'trans' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			self::echo_preview_row( $item, $depth, false );
		}
		echo '</tbody></table></div>';

		echo '<div class="trans-chrome-cards" data-trans-filter-scope="preview">';
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			self::echo_preview_row( $item, $depth, true );
		}
		echo '</div>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="trans-chrome-sync-form" class="trans-chrome-actions">';
		echo '<input type="hidden" name="action" value="trans_chrome_sync_menu" />';
		wp_nonce_field( 'trans_chrome_sync_menu' );
		echo '<input type="hidden" name="source_menu" value="' . esc_attr( (string) $source_selected ) . '" />';
		foreach ( $selected_locs as $loc ) {
			echo '<input type="hidden" name="locations[]" value="' . esc_attr( $loc ) . '" />';
		}
		echo '<label><input type="checkbox" name="assign_locations" value="1" checked' . disabled( $stale, true, false ) . ' /> ';
		echo esc_html__( 'Gán vào vị trí EN (bỏ qua vị trí đã có menu biên tập tay)', 'trans' ) . '</label>';
		submit_button( __( 'Tạo / cập nhật menu tiếng Anh', 'trans' ), 'primary', 'submit', false );
		echo '</form></section>';
	}

	/**
	 * @param array<string, mixed>   $item
	 * @param array<int, int>        $depth
	 */
	private static function echo_preview_row( array $item, array $depth, bool $card ): void {
		$id       = (int) ( $item['source_item_id'] ?? 0 );
		$level    = $depth[ $id ] ?? 0;
		$flag     = (string) ( $item['flag'] ?? '' );
		$nav      = (string) ( $item['nav_status'] ?? '' );
		$status   = self::short_status_label( $flag, $nav, (string) ( $item['note'] ?? '' ) );
		$needs    = self::status_needs_action( $flag, $nav );
		$title_en = (string) ( $item['title_en'] ?? '' );
		$title_vi = (string) ( $item['title'] ?? '' );
		if ( '' === $title_en || $title_en === $title_vi ) {
			$title_en = __( 'Chưa dịch', 'trans' );
		}
		$dest = '—';
		if ( ! in_array( $flag, array( 'missing_translation' ), true )
			&& ! in_array( $nav, array( EnNav::STATUS_MISSING, EnNav::STATUS_DRAFT, EnNav::STATUS_WRONG_LANG ), true ) ) {
			$url = (string) ( $item['url'] ?? '' );
			$dest = '' !== $url ? $url : '—';
		}
		$badge = $needs ? 'trans-chrome-badge--bad' : 'trans-chrome-badge--ok';
		if ( in_array( $nav, array( EnNav::STATUS_EXTERNAL, EnNav::STATUS_ANCHOR, EnNav::STATUS_MAILTO_TEL, EnNav::STATUS_SWITCHER ), true )
			|| 'lang_switcher' === $flag ) {
			$badge = 'trans-chrome-badge--muted';
			$needs = false;
		}

		$indent = str_repeat('— ', max( 0, $level ) );

		if ( $card ) {
			$nested = $level > 0 ? ' is-nested' : '';
			echo '<article class="trans-chrome-item-card' . esc_attr( $nested ) . '" data-trans-filter-row="preview" data-needs-action="' . ( $needs ? '1' : '0' ) . '">';
			echo '<strong>' . esc_html( $indent . $title_vi ) . '</strong> ';
			echo '<span class="trans-chrome-badge ' . esc_attr( $badge ) . '">' . esc_html( $status ) . '</span>';
			echo '<dl>';
			echo '<dt>' . esc_html__( 'Nhãn Anh', 'trans' ) . '</dt><dd>' . esc_html( $title_en ) . '</dd>';
			echo '<dt>' . esc_html__( 'Đích EN', 'trans' ) . '</dt><dd class="trans-chrome-url">' . esc_html( $dest ) . '</dd>';
			echo '</dl></article>';
			return;
		}

		echo '<tr data-trans-filter-row="preview" data-needs-action="' . ( $needs ? '1' : '0' ) . '">';
		echo '<td><span class="trans-chrome-depth" aria-hidden="true">' . esc_html( $indent ) . '</span>' . esc_html( $title_vi ) . '</td>';
		echo '<td>' . esc_html( $title_en ) . '</td>';
		echo '<td class="trans-chrome-url">' . esc_html( $dest ) . '</td>';
		echo '<td><span class="trans-chrome-badge ' . esc_attr( $badge ) . '">' . esc_html( $status ) . '</span></td>';
		echo '</tr>';
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @param array<string, string>      $locations
	 */
	private static function render_audit_block( array $rows, array $locations ): void {
		echo '<h3>' . esc_html__( 'Kết quả kiểm tra', 'trans' ) . '</h3>';
		echo '<div class="trans-chrome-toolbar">';
		echo '<label><input type="checkbox" data-trans-filter="audit" /> ' . esc_html__( 'Chỉ hiện mục cần xử lý', 'trans' ) . '</label>';
		echo '</div>';

		$by_loc = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$loc = (string) ( $row['location'] ?? '' );
			$by_loc[ $loc ][] = $row;
		}

		echo '<div class="trans-chrome-table-wrap trans-chrome-table-desktop">';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__( 'Vị trí', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Nhãn', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'URL đích', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'URL cuối', 'trans' ) . '</th>';
		echo '<th>' . esc_html__( 'Trạng thái', 'trans' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $by_loc as $loc => $group ) {
			foreach ( $group as $row ) {
				self::echo_audit_row( $row, $locations, false );
			}
		}
		echo '</tbody></table></div>';

		echo '<div class="trans-chrome-cards">';
		foreach ( $by_loc as $loc => $group ) {
			foreach ( $group as $row ) {
				self::echo_audit_row( $row, $locations, true );
			}
		}
		echo '</div>';
	}

	/**
	 * @param array<string, mixed>  $row
	 * @param array<string, string> $locations
	 */
	private static function echo_audit_row( array $row, array $locations, bool $card ): void {
		$status = (string) ( $row['status'] ?? '' );
		$needs  = in_array( $status, array( EnNav::STATUS_MISSING, EnNav::STATUS_DRAFT, EnNav::STATUS_WRONG_LANG, 'bad_redirect' ), true );
		$label  = (string) ( $row['status_label'] ?? EnNav::status_label( $status ) );
		if ( 'bad_redirect' === $status ) {
			$label = __( 'Redirect sai', 'trans' );
		}
		$loc      = (string) ( $row['location'] ?? '' );
		$friendly = $locations[ $loc ] ?? self::friendly_location( $loc );
		if ( 'footer_block' === $loc ) {
			$friendly = __( 'Footer UX Block', 'trans' );
		}
		$current = (string) ( $row['current_url'] ?? '' );
		$final   = '';
		if ( isset( $row['redirect'] ) && is_array( $row['redirect'] ) && ! empty( $row['redirect']['final_url'] ) ) {
			$final = (string) $row['redirect']['final_url'];
		} elseif ( ! empty( $row['resolved_url'] ) ) {
			$final = (string) $row['resolved_url'];
		}
		if ( '' === $final ) {
			$final = '—';
		}
		$badge = $needs ? 'trans-chrome-badge--bad' : 'trans-chrome-badge--ok';

		if ( $card ) {
			echo '<article class="trans-chrome-item-card" data-trans-filter-row="audit" data-needs-action="' . ( $needs ? '1' : '0' ) . '">';
			echo '<strong>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</strong> ';
			echo '<span class="trans-chrome-badge ' . esc_attr( $badge ) . '">' . esc_html( $label ) . '</span>';
			echo '<dl>';
			echo '<dt>' . esc_html__( 'Vị trí', 'trans' ) . '</dt><dd>' . esc_html( $friendly ) . '</dd>';
			echo '<dt>' . esc_html__( 'URL đích', 'trans' ) . '</dt><dd class="trans-chrome-url">' . esc_html( '' !== $current ? $current : '—' ) . '</dd>';
			echo '<dt>' . esc_html__( 'URL cuối', 'trans' ) . '</dt><dd class="trans-chrome-url">' . esc_html( $final ) . '</dd>';
			echo '</dl></article>';
			return;
		}

		echo '<tr data-trans-filter-row="audit" data-needs-action="' . ( $needs ? '1' : '0' ) . '">';
		echo '<td>' . esc_html( $friendly ) . '</td>';
		echo '<td>' . esc_html( (string) ( $row['label'] ?? '' ) ) . '</td>';
		echo '<td class="trans-chrome-url">' . esc_html( '' !== $current ? $current : '—' ) . '</td>';
		echo '<td class="trans-chrome-url">' . esc_html( $final ) . '</td>';
		echo '<td><span class="trans-chrome-badge ' . esc_attr( $badge ) . '">' . esc_html( $label ) . '</span></td>';
		echo '</tr>';
	}

	/**
	 * @param mixed $menu_result
	 * @param mixed $footer_result
	 * @param mixed $refresh_result
	 * @param mixed $labels_result
	 */
	private static function render_flash( string $tab, $menu_result, $footer_result, $refresh_result = null, $labels_result = null, $relabel_result = null ): void {
		$code = isset( $_GET['trans_chrome'] ) ? sanitize_key( (string) wp_unslash( $_GET['trans_chrome'] ) ) : '';
		if ( '' === $code || 'preview' === $code || 'relabel_preview' === $code ) {
			return;
		}

		echo '<div class="trans-chrome-flash">';
		if ( self::TAB_MENU === $tab && 'menu_ok' === $code && is_array( $menu_result ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) ( $menu_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'menu' ) );
		}
		if ( self::TAB_MENU === $tab && 'menu_fail' === $code && is_array( $menu_result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $menu_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'menu' ) );
		}
		if ( self::TAB_MENU === $tab && 'assign_ok' === $code && is_array( $menu_result ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) ( $menu_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'menu' ) );
		}
		if ( self::TAB_MENU === $tab && 'assign_fail' === $code && is_array( $menu_result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $menu_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'menu' ) );
		}
		if ( self::TAB_MENU === $tab && 'relabel_ok' === $code && is_array( $relabel_result ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) ( $relabel_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'relabel' ) );
		}
		if ( self::TAB_MENU === $tab && 'relabel_fail' === $code && is_array( $relabel_result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $relabel_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'relabel' ) );
		}
		if ( self::TAB_FOOTER === $tab && in_array( $code, array( 'footer_ok', 'footer_publish_ok' ), true ) && is_array( $footer_result ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) ( $footer_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'footer' ) );
		}
		if ( self::TAB_FOOTER === $tab && in_array( $code, array( 'footer_fail', 'footer_publish_fail' ), true ) && is_array( $footer_result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $footer_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'footer' ) );
		}
		if ( self::TAB_LINKS === $tab && 'refresh_ok' === $code && is_array( $refresh_result ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) ( $refresh_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'refresh' ) );
		}
		if ( self::TAB_LINKS === $tab && 'refresh_fail' === $code && is_array( $refresh_result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $refresh_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'refresh' ) );
		}
		if ( self::TAB_LINKS === $tab && 'audit' === $code ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Đã kiểm tra link EN.', 'trans' ) . '</p></div>';
		}
		if ( self::TAB_LABELS === $tab && in_array( $code, array( 'labels_ok', 'labels_preview' ), true ) && is_array( $labels_result ) ) {
			$class = 'labels_preview' === $code ? 'notice-info' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( (string) ( $labels_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'labels' ) );
		}
		if ( self::TAB_LABELS === $tab && 'labels_fail' === $code && is_array( $labels_result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( (string) ( $labels_result['message'] ?? '' ) ) . '</p></div>';
			delete_transient( self::result_key( 'labels' ) );
		}
		if ( self::TAB_LABELS === $tab && 'labels_dismissed' === $code ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Đã bỏ đề xuất. Nhãn đã lưu không đổi.', 'trans' ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * @return array<string, string>
	 */
	private static function display_locations(): array {
		$out = array();
		foreach ( MenuSync::locations() as $loc => $label ) {
			if ( str_contains( $loc, '___' ) ) {
				continue;
			}
			$out[ $loc ] = self::friendly_location( $loc, (string) $label );
		}

		return $out;
	}

	private static function friendly_location( string $loc, string $fallback = '' ): string {
		$map = array(
			'primary'        => __( 'Menu chính', 'trans' ),
			'primary_mobile' => __( 'Menu di động', 'trans' ),
			'footer'         => __( 'Menu chân trang', 'trans' ),
		);
		if ( isset( $map[ $loc ] ) ) {
			return $map[ $loc ];
		}
		if ( 'cta' === $loc ) {
			return __( 'CTA header', 'trans' );
		}

		return '' !== $fallback ? $fallback : $loc;
	}

	/**
	 * @param list<string> $locs
	 * @return array<string, array<string, mixed>>
	 */
	private static function location_assignment_rows( array $locs ): array {
		$rows = array();
		foreach ( $locs as $loc ) {
			$en_id   = MenuSync::polylang_location_menu( $loc, SiteStatus::TARGET_SLUG );
			$vi_id   = MenuSync::fallback_source_for_location( $loc );
			$managed = $en_id > 0 && MenuSync::is_trans_managed_menu( $en_id );
			$manual  = $en_id > 0 && ! $managed;
			$fallback = $en_id <= 0 && $vi_id > 0;
			$name    = '';
			if ( $en_id > 0 ) {
				$obj  = wp_get_nav_menu_object( $en_id );
				$name = $obj ? (string) $obj->name : '';
			}
			$rows[ $loc ] = array(
				'loc'           => $loc,
				'friendly'      => self::friendly_location( $loc ),
				'en_menu_id'    => $en_id,
				'vi_menu_id'    => $vi_id,
				'en_name'       => $name,
				'trans_managed' => $managed,
				'manual'        => $manual,
				'fallback'      => $fallback,
			);
		}

		return $rows;
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function format_location_status_html( array $row ): string {
		$id = (int) ( $row['en_menu_id'] ?? 0 );
		if ( $id <= 0 ) {
			$vi = (int) ( $row['vi_menu_id'] ?? 0 );
			$html = '<span class="trans-chrome-badge trans-chrome-badge--muted">' . esc_html__( 'Chưa gán EN', 'trans' ) . '</span>';
			if ( $vi > 0 ) {
				$html .= ' <span class="trans-chrome-badge trans-chrome-badge--warn">' . esc_html__(
					'Fallback VI trên bản Anh',
					'trans'
				) . '</span> #' . esc_html( (string) $vi );
			}

			return $html;
		}
		$name = (string) ( $row['en_name'] ?? '' );
		if ( ! empty( $row['trans_managed'] ) ) {
			return '<span class="trans-chrome-badge trans-chrome-badge--ok">' . esc_html__( 'Trans quản lý', 'trans' ) . '</span> '
				. esc_html( $name . ' (#' . $id . ')' );
		}

		return '<span class="trans-chrome-badge trans-chrome-badge--warn">' . esc_html__( 'Menu EN chỉnh tay', 'trans' ) . '</span> '
			. esc_html( $name . ' (#' . $id . ')' );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function format_cta_status_html( array $row ): string {
		$reason = (string) ( $row['reason'] ?? '' );
		if ( ! empty( $row['external'] ) ) {
			return '<span class="trans-chrome-badge trans-chrome-badge--muted">' . esc_html__( 'Link ngoài', 'trans' ) . '</span>';
		}
		if ( ! empty( $row['show'] ) ) {
			return '<span class="trans-chrome-badge trans-chrome-badge--ok">' . esc_html( '' !== $reason ? $reason : __( 'Hiện trên EN', 'trans' ) ) . '</span>';
		}

		return '<span class="trans-chrome-badge trans-chrome-badge--bad">' . esc_html( '' !== $reason ? $reason : __( 'Ẩn trên EN', 'trans' ) ) . '</span>';
	}

	/**
	 * @param array<string, mixed> $footer_info
	 */
	private static function footer_guest_label( array $footer_info ): string {
		$tid    = (int) ( $footer_info['target_block_id'] ?? 0 );
		$status = (string) ( $footer_info['target_status'] ?? '' );
		if ( $tid > 0 && 'publish' === $status ) {
			return __( 'Footer UX Block Anh (đã xuất bản)', 'trans' );
		}
		if ( $tid > 0 ) {
			return __( 'Footer Việt (bản Anh còn nháp)', 'trans' );
		}
		if ( 'ux_block' === ( $footer_info['mode'] ?? '' ) ) {
			return __( 'Footer UX Block Việt', 'trans' );
		}

		return __( 'Template / widget (không phải UX Block)', 'trans' );
	}

	private static function short_status_label( string $flag, string $nav, string $note ): string {
		if ( 'bad_redirect' === $nav || 'bad_redirect' === $flag ) {
			return __( 'Redirect sai', 'trans' );
		}
		if ( 'lang_switcher' === $flag || EnNav::STATUS_SWITCHER === $nav ) {
			return __( 'Chuyển ngôn ngữ', 'trans' );
		}
		if ( EnNav::STATUS_EXTERNAL === $nav ) {
			return __( 'Link ngoài', 'trans' );
		}
		if ( EnNav::STATUS_DRAFT === $nav ) {
			return __( 'Bản Anh còn nháp', 'trans' );
		}
		if ( 'missing_translation' === $flag || EnNav::STATUS_MISSING === $nav || EnNav::STATUS_WRONG_LANG === $nav ) {
			return __( 'Thiếu bản Anh', 'trans' );
		}
		if ( EnNav::STATUS_HOME === $nav || EnNav::STATUS_CONFIRMED === $nav ) {
			return __( 'Đã xác nhận EN', 'trans' );
		}
		if ( '' !== $note && strlen( $note ) < 40 ) {
			return $note;
		}

		return EnNav::status_label( '' !== $nav ? $nav : $flag );
	}

	private static function status_needs_action( string $flag, string $nav ): bool {
		return 'missing_translation' === $flag
			|| in_array( $nav, array( EnNav::STATUS_MISSING, EnNav::STATUS_DRAFT, EnNav::STATUS_WRONG_LANG, 'bad_redirect' ), true );
	}

	/**
	 * @param list<array<string, mixed>> $items
	 * @return array<int, int>
	 */
	private static function item_depths( array $items ): array {
		$parents = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$parents[ (int) ( $item['source_item_id'] ?? 0 ) ] = (int) ( $item['parent'] ?? 0 );
		}
		$depths = array();
		foreach ( array_keys( $parents ) as $id ) {
			$d    = 0;
			$cur  = $parents[ $id ] ?? 0;
			$guard = 0;
			while ( $cur > 0 && $guard < 20 ) {
				++$d;
				$cur = $parents[ $cur ] ?? 0;
				++$guard;
			}
			$depths[ $id ] = $d;
		}

		return $depths;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 */
	private static function count_audit_needs( array $rows ): int {
		$n = 0;
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$status = (string) ( $row['status'] ?? '' );
			if ( in_array( $status, array( EnNav::STATUS_MISSING, EnNav::STATUS_DRAFT, EnNav::STATUS_WRONG_LANG, 'bad_redirect' ), true ) ) {
				++$n;
			}
		}

		return $n;
	}

	/**
	 * @param mixed        $preview
	 * @param list<string> $locs
	 */
	private static function is_preview_stale( $preview, int $source, array $locs ): bool {
		if ( ! is_array( $preview ) || empty( $preview['ok'] ) ) {
			return false;
		}
		$ps = (int) ( $preview['source_menu'] ?? 0 );
		$pl = array_values( array_map( 'strval', (array) ( $preview['locations'] ?? array() ) ) );
		sort( $pl );
		$cl = array_values( array_map( 'strval', $locs ) );
		sort( $cl );

		return $ps !== $source || $pl !== $cl;
	}

	private static function current_tab(): string {
		$raw = isset( $_GET['trans_tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['trans_tab'] ) ) : '';
		$allowed = array( self::TAB_MENU, self::TAB_FOOTER, self::TAB_LINKS, self::TAB_LABELS, self::TAB_LANGUAGE );
		if ( in_array( $raw, $allowed, true ) ) {
			return $raw;
		}
		$code = isset( $_GET['trans_chrome'] ) ? sanitize_key( (string) wp_unslash( $_GET['trans_chrome'] ) ) : '';
		if ( in_array( $code, array( 'footer_ok', 'footer_fail', 'footer_publish_ok', 'footer_publish_fail' ), true ) ) {
			return self::TAB_FOOTER;
		}
		if ( in_array( $code, array( 'refresh_ok', 'refresh_fail', 'audit' ), true ) ) {
			return self::TAB_LINKS;
		}
		if ( in_array( $code, array( 'labels_ok', 'labels_fail', 'labels_preview', 'labels_dismissed' ), true ) ) {
			return self::TAB_LABELS;
		}

		return self::TAB_MENU;
	}

	/**
	 * @param array<string, scalar> $extra
	 */
	private static function redirect( string $tab, array $extra = array() ): void {
		$args = array_merge(
			array(
				'page'      => self::PAGE,
				'trans_tab' => $tab,
			),
			$extra
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		exit;
	}

	/**
	 * @return list<string>
	 */
	private static function posted_locations(): array {
		$raw = isset( $_POST['locations'] ) && is_array( $_POST['locations'] )
			? wp_unslash( $_POST['locations'] )
			: array();
		$out = array();
		foreach ( $raw as $loc ) {
			$loc = sanitize_key( (string) $loc );
			if ( '' !== $loc ) {
				$out[] = $loc;
			}
		}

		return $out;
	}

	/**
	 * @return list<int>
	 */
	private static function posted_item_ids(): array {
		$raw = isset( $_POST['item_ids'] ) && is_array( $_POST['item_ids'] )
			? wp_unslash( $_POST['item_ids'] )
			: array();
		$out = array();
		foreach ( $raw as $id ) {
			$id = absint( $id );
			if ( $id > 0 ) {
				$out[] = $id;
			}
		}

		return $out;
	}

	private static function authorize( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền.', 'trans' ) );
		}
		check_admin_referer( $action );
	}

	private static function preview_key(): string {
		return 'trans_chrome_preview_' . get_current_user_id();
	}

	private static function result_key( string $which ): string {
		return 'trans_chrome_result_' . $which . '_' . get_current_user_id();
	}
}
