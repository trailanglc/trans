<?php
/**
 * Trang Settings → Trans.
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
 * Cấu hình Base URL, model và trạng thái kết nối. Key nằm ở option riêng.
 */
final class Settings {

	public const OPTION = 'trans_settings';

	public const CONNECTION = 'trans_connection';

	public const GROUP = 'trans_settings';

	public const PAGE = 'trans';

	private const MAX_URL_LENGTH = 255;

	private const MAX_MODEL_LENGTH = 100;

	/**
	 * @return array{base_url: string, model: string, confirmed_host: string}
	 */
	public static function defaults(): array {
		return array(
			'base_url'       => '',
			'model'          => '',
			'confirmed_host' => '',
			'rank_math_context' => true,
			'quality_mode' => 'standard',
			'rate_limit_enabled' => true,
			'rate_limit_rpm' => 30,
			'rate_limit_gap' => 1.5,
		);
	}

	public static function register_page(): void {
		add_options_page(
			__( 'Trans', 'trans' ),
			__( 'Trans', 'trans' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' )
		);
	}

	public static function register(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'show_in_rest'      => false,
			)
		);

		add_action( 'add_option_' . self::OPTION, array( self::class, 'disable_autoload' ) );
		add_action( 'update_option_' . self::OPTION, array( self::class, 'disable_autoload' ) );
		add_action( 'add_option_' . self::CONNECTION, array( self::class, 'disable_connection_autoload' ) );
		add_action( 'update_option_' . self::CONNECTION, array( self::class, 'disable_connection_autoload' ) );
		add_action( 'add_option_' . Glossary::OPTION, array( Glossary::class, 'disable_autoload' ) );
		add_action( 'update_option_' . Glossary::OPTION, array( Glossary::class, 'disable_autoload' ) );
	}

	/**
	 * Option chỉ dùng trong admin, không nạp cùng mọi request frontend.
	 */
	public static function disable_autoload(): void {
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array( self::OPTION => false ) );
		}
	}

	public static function disable_connection_autoload(): void {
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array( self::CONNECTION => false ) );
		}
	}

	/**
	 * Giữ các trường đã hợp lệ. Trường sai bị loại và báo lỗi.
	 *
	 * @param mixed $input Giá trị gửi từ options.php.
	 * @return array{base_url: string, model: string, confirmed_host: string}
	 */
	public static function sanitize( $input ): array {
		$current = self::stored();
		$next    = null === $current ? self::defaults() : $current;

		if ( ! is_array( $input ) ) {
			add_settings_error(
				self::OPTION,
				'trans_invalid_payload',
				__( 'Dữ liệu gửi lên không đúng định dạng. Cấu hình chưa đổi.', 'trans' )
			);
			return $next;
		}

		$base_url = isset( $input['base_url'] ) ? trim( (string) $input['base_url'] ) : '';
		$model    = isset( $input['model'] ) ? trim( (string) $input['model'] ) : '';
		$api_key  = isset( $input['api_key'] ) ? trim( (string) $input['api_key'] ) : '';
		$confirm  = isset( $input['confirm_host'] ) && '1' === (string) $input['confirm_host'];

		if ( '' === $base_url ) {
			$next['base_url'] = '';
		} elseif ( self::is_valid_base_url( $base_url ) ) {
			$next['base_url'] = untrailingslashit( $base_url );
		} else {
			add_settings_error(
				self::OPTION,
				'trans_invalid_base_url',
				__( 'Base URL không hợp lệ. Nhập URL http hoặc https, không kèm tài khoản, query hay fragment. Giá trị cũ được giữ lại.', 'trans' )
			);
		}

		if ( '' === $model ) {
			$next['model'] = '';
		} elseif ( self::is_valid_model( $model ) ) {
			$next['model'] = $model;
		} else {
			add_settings_error(
				self::OPTION,
				'trans_invalid_model',
				__( 'Model không hợp lệ. Dùng tối đa 100 ký tự, bắt đầu bằng chữ hoặc số, và chỉ gồm chữ, số, dấu chấm, gạch dưới, gạch ngang, dấu hai chấm hoặc dấu gạch chéo. Giá trị cũ được giữ lại.', 'trans' )
			);
		}

		$previous      = null === $current ? self::defaults() : $current;
		$previous_host = EndpointPolicy::host( $previous['base_url'] );
		$next_host     = EndpointPolicy::host( $next['base_url'] );
		$host_changed  = '' !== $next_host && 0 !== strcasecmp( $previous_host, $next_host );
		$host_pending  = '' !== $next_host && (
			'' === $next['confirmed_host']
			|| 0 !== strcasecmp( $next['confirmed_host'], $next_host )
		);
		// options.php có thể gọi sanitize hai lần: lần 2 chỉ còn base_url/model/confirmed_host.
		$from_form = array_key_exists( 'api_key', $input ) || array_key_exists( 'confirm_host', $input );
		if ( '' !== $api_key ) {
			if ( ! Credentials::save( $api_key ) ) {
				add_settings_error(
					self::OPTION,
					'trans_invalid_key',
					__( 'API key không hợp lệ. Key cũ được giữ lại.', 'trans' )
				);
			} elseif ( $host_changed || $host_pending ) {
				// Một lần lưu: nhập lại key là đủ để xác nhận host hiện tại.
				$next['confirmed_host'] = $next_host;
			}
		} elseif ( $confirm && '' !== $next_host ) {
			// Một lần lưu: tick xác nhận (kể cả lúc đang pending sau lần lưu trước).
			$next['confirmed_host'] = $next_host;
		} elseif ( $host_changed && $from_form ) {
			$next['confirmed_host'] = '';
			add_settings_error(
				self::OPTION,
				'trans_host_unconfirmed',
				__( 'Host đã đổi — chưa cho gửi. Tick «Xác nhận gửi API key…» hoặc nhập lại API key, rồi Lưu (cùng một lần là đủ).', 'trans' )
			);
		} elseif ( $host_changed && ! $from_form ) {
			// Lần sanitize lại: giữ confirmed_host đã xác nhận ở lần 1 (cùng request).
			$prior = isset( $input['confirmed_host'] ) && is_string( $input['confirmed_host'] )
				? $input['confirmed_host']
				: '';
			if ( '' !== $prior && 0 === strcasecmp( $prior, $next_host ) ) {
				$next['confirmed_host'] = $next_host;
			}
		} elseif ( '' === $next_host ) {
			$next['confirmed_host'] = '';
		}

		if ( array_key_exists( 'glossary', $input ) ) {
			$parsed = Glossary::parse( (string) $input['glossary'] );
			if ( ! $parsed['ok'] ) {
				add_settings_error( self::OPTION, 'trans_invalid_glossary', $parsed['message'] );
			} else {
				Glossary::save_entries( $parsed['entries'] );
			}
		}

		if ( array_key_exists( 'rank_math_context', $input ) ) { $next['rank_math_context'] = '1' === (string) $input['rank_math_context']; }
		if ( isset( $input['quality_mode'] ) && in_array( $input['quality_mode'], array( 'standard', 'high' ), true ) ) { $next['quality_mode'] = $input['quality_mode']; }
		if ( array_key_exists( 'rate_limit_enabled', $input ) ) { $next['rate_limit_enabled'] = ! empty( $input['rate_limit_enabled'] ); }
		foreach ( array( 'rate_limit_rpm' => array( 1, 600 ), 'rate_limit_gap' => array( 0, 60 ) ) as $field => $bounds ) {
			if ( ! array_key_exists( $field, $input ) ) { continue; }
			$v = $input[$field];
			if ( ! is_numeric( $v ) || (float) $v < $bounds[0] || (float) $v > $bounds[1] || ( 'rate_limit_rpm' === $field && floor( (float) $v ) !== (float) $v ) ) {
				add_settings_error( self::OPTION, 'trans_invalid_rate', __( 'Giới hạn API không hợp lệ; giữ giá trị cũ.', 'trans' ) );
				continue;
			}
			$next[$field] = 'rate_limit_rpm' === $field ? (int) $v : round( (float) $v, 1 );
		}
		return array(
			'base_url'       => $next['base_url'],
			'model'          => $next['model'],
			'confirmed_host' => $next['confirmed_host'],
			'rank_math_context' => $next['rank_math_context'],
			'quality_mode' => $next['quality_mode'],
			'rate_limit_enabled' => $next['rate_limit_enabled'],
			'rate_limit_rpm' => $next['rate_limit_rpm'],
			'rate_limit_gap' => $next['rate_limit_gap'],
		);
	}

	public static function enqueue( string $hook ): void {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}

		$style = dirname( TRANS_FILE ) . '/assets/settings.css';
		$script = dirname( TRANS_FILE ) . '/assets/settings.js';
		wp_enqueue_style(
			'trans-settings',
			plugins_url( 'assets/settings.css', TRANS_FILE ),
			array(),
			(string) filemtime( $style )
		);
		wp_enqueue_script(
			'trans-settings',
			plugins_url( 'assets/settings.js', TRANS_FILE ),
			array(),
			(string) filemtime( $script ),
			true
		);
	}

	public static function render_base_url_field(): void {
		$values    = self::values();
		$host      = EndpointPolicy::host( $values['base_url'] );
		$confirmed = $values['confirmed_host'];
		$pending   = '' !== $host && 0 !== strcasecmp( $confirmed, $host );
		echo '<input name="' . esc_attr( self::OPTION . '[base_url]' ) . '" id="trans-base-url" type="url" class="regular-text" value="' . esc_attr( $values['base_url'] ) . '" autocomplete="off" spellcheck="false" aria-describedby="trans-base-url-desc" data-saved-host="' . esc_attr( $host ) . '" data-confirmed-host="' . esc_attr( $confirmed ) . '" />';
		echo '<p id="trans-base-url-desc" class="description">' . esc_html__( 'Lúc gửi, Trans chỉ dùng HTTPS công khai và không đi theo redirect.', 'trans' ) . '</p>';
		if ( $pending ) {
			echo '<p id="trans-host-status" class="trans-note is-warning">' . esc_html__( 'Host chưa được xác nhận. Nhập lại API key hoặc chọn xác nhận rồi lưu.', 'trans' ) . '</p>';
		} elseif ( '' !== $confirmed ) {
			echo '<p id="trans-host-status" class="description">' . esc_html( sprintf(
				/* translators: %s: confirmed API host. */
				__( 'Host đã xác nhận: %s.', 'trans' ),
				$confirmed
			) ) . '</p>';
		}
		echo '<p id="trans-host-draft" class="trans-note is-warning" hidden>' . esc_html__( 'Host đã đổi. Tick xác nhận bên dưới (hoặc nhập lại API key) rồi Lưu một lần.', 'trans' ) . '</p>';
		$confirmed_now = ! $pending && '' !== $host;
		echo '<p class="trans-check"><input type="checkbox" id="trans-confirm-host" name="' . esc_attr( self::OPTION . '[confirm_host]' ) . '" value="1"' . checked( $confirmed_now, true, false ) . ' /> <label for="trans-confirm-host">' . esc_html__( 'Xác nhận gửi API key hiện tại tới host trong Base URL.', 'trans' ) . '</label></p>';
		echo '<p id="trans-host-submit-hint" class="trans-note is-warning" hidden>' . esc_html__( 'Chưa xác nhận host mới: hãy tick ô trên hoặc nhập lại API key trước khi Lưu.', 'trans' ) . '</p>';
	}

	public static function render_key_field(): void {
		echo '<input name="' . esc_attr( self::OPTION . '[api_key]' ) . '" id="trans-api-key" type="password" class="regular-text" value="" autocomplete="new-password" spellcheck="false" aria-describedby="trans-key-status" />';
		echo '<div class="trans-key-status">';
		echo '<p id="trans-key-status" class="description">' . esc_html( self::key_status_text() ) . '</p>';
		if ( Credentials::has_saved_key() ) {
			echo '<button type="submit" class="button button-link-delete" form="trans-delete-key">' . esc_html__( 'Xóa API key đã lưu', 'trans' ) . '</button>';
		}
		echo '</div>';
		echo '<p id="trans-key-notice" class="trans-note" hidden></p>';
	}

	public static function render_glossary_field(): void {
		echo '<textarea name="' . esc_attr( self::OPTION . '[glossary]' ) . '" id="trans-glossary" class="large-text code" rows="6" spellcheck="false" aria-describedby="trans-glossary-desc">' . esc_textarea( Glossary::text() ) . '</textarea>';
		echo '<p id="trans-glossary-desc" class="description">' . esc_html__( 'Mỗi dòng một cụm. Ví dụ: từ nguồn => bản dịch. Tên thương hiệu => =. Đổi glossary tạo khóa cache mới.', 'trans' ) . '</p>';
	}

	public static function render_model_field(): void {
		$stored_model = self::values()['model'];
		echo '<input name="' . esc_attr( self::OPTION . '[model]' ) . '" id="trans-model" list="trans-model-options" type="text" class="regular-text" value="' . esc_attr( $stored_model ) . '" maxlength="100" autocomplete="off" spellcheck="false" aria-describedby="trans-model-desc" />';
		echo '<button type="submit" class="button" form="trans-load-models">' . esc_html__( 'Tải danh sách model', 'trans' ) . '</button>';
		$models  = self::catalog_models();
		$listing = get_transient( self::model_list_key() );
		echo '<datalist id="trans-model-options">';
		foreach ( $models as $model ) {
			echo '<option value="' . esc_attr( $model ) . '"></option>';
		}
		echo '</datalist>';
		echo '<p id="trans-model-desc" class="description">' . esc_html__( 'Nhập tay hoặc chọn gợi ý. Nút này dùng Base URL và API key đã lưu, và không ghi đè model cho đến khi lưu.', 'trans' ) . '</p>';
		$message = is_array( $listing ) && isset( $listing['message'] ) && is_string( $listing['message'] ) ? Credentials::redact( $listing['message'] ) : '';
		$visible = self::catalog_is_current() && '' !== $message;
		echo '<p id="trans-model-status" class="trans-note" role="status"' . ( $visible ? '' : ' hidden' ) . '>' . esc_html( $visible ? $message : '' ) . '</p>';
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Bạn không có quyền xem trang này.', 'trans' ) );
		}

		$status = SiteStatus::collect();
		$groups = self::grouped_notices();

		echo '<div class="wrap trans-settings">';
		echo '<h1>' . esc_html__( 'Trans', 'trans' ) . '</h1>';
		echo Plugin::documentation_link( true );
		echo '<div class="trans-layout">';
		echo '<div class="trans-main">';
		echo '<form id="trans-settings-form" action="options.php" method="post">';
		settings_fields( self::GROUP );

		echo '<section class="trans-card" aria-labelledby="trans-ai-heading">';
		echo '<h2 id="trans-ai-heading">' . esc_html__( 'Kết nối AI', 'trans' ) . '</h2>';
		self::render_notices( $groups['ai'] );
		echo '<p class="trans-note is-warning">' . esc_html__( 'Lưu ý: nội dung được chọn dịch, thuật ngữ và ngữ cảnh SEO (nếu bật) có thể được gửi tới nhà cung cấp AI đã cấu hình. Việc gọi API có thể phát sinh chi phí. Chỉ sử dụng với dữ liệu được phép gửi; kiểm tra bản dịch trước khi xuất bản.', 'trans' ) . '</p>';
		echo '<div class="trans-field"><label for="trans-base-url">' . esc_html__( 'Base URL', 'trans' ) . '</label>';
		self::render_base_url_field();
		echo '</div>';
		echo '<div class="trans-field"><label for="trans-api-key">' . esc_html__( 'API key', 'trans' ) . '</label>';
		self::render_key_field();
		echo '</div>';
		echo '<div class="trans-field"><label for="trans-model">' . esc_html__( 'Model', 'trans' ) . '</label><div class="trans-inline">';
		self::render_model_field();
		echo '</div></div>';
		echo '</section>';

		echo '<section class="trans-card" aria-labelledby="trans-glossary-heading">';
		echo '<h2 id="trans-glossary-heading">' . esc_html__( 'Thuật ngữ dịch', 'trans' ) . '</h2>';
		self::render_notices( $groups['glossary'] );
		echo '<div class="trans-field">';
		echo '<label for="trans-glossary">' . esc_html__( 'Glossary', 'trans' ) . '</label>';
		self::render_glossary_field();
		echo '</div></section>';
		$translation = self::stored_values();
		echo '<section class="trans-card"><h2>' . esc_html__( 'Chất lượng dịch', 'trans' ) . '</h2>';
		echo '<input type="hidden" name="trans_settings[rank_math_context]" value="0">';
		echo '<p><label><input type="checkbox" name="trans_settings[rank_math_context]" value="1" ' . checked( $translation['rank_math_context'], true, false ) . '> ' . esc_html__( 'Dùng Rank Math làm ngữ cảnh dịch (chỉ đọc SEO nguồn)', 'trans' ) . '</label></p>';
		echo '<p><label for="trans-quality-mode">' . esc_html__( 'Chế độ dịch', 'trans' ) . '</label> <select id="trans-quality-mode" name="trans_settings[quality_mode]">';
		echo '<option value="standard" ' . selected( $translation['quality_mode'], 'standard', false ) . '>Standard</option>';
		echo '<option value="high" ' . selected( $translation['quality_mode'], 'high', false ) . '>High Quality</option></select></p>';
		echo '<p class="description">' . esc_html__( 'High Quality gọi AI thêm một lượt rà soát mỗi nhóm segment chưa có cache. Có thể tốn thêm token và thời gian. Không tự ghi SEO bài viết hoặc dịch lại bản đã xuất bản.', 'trans' ) . '</p></section>';


		echo '<section class="trans-card"><h2>' . esc_html__( 'Giới hạn tốc độ API', 'trans' ) . '</h2>';
		echo '<input type="hidden" name="trans_settings[rate_limit_enabled]" value="0">';
		echo '<p><label><input type="checkbox" name="trans_settings[rate_limit_enabled]" value="1" ' . checked( $translation['rate_limit_enabled'], true, false ) . '> ' . esc_html__( 'Bật giới hạn và tự lùi khi gặp 429', 'trans' ) . '</label></p>';
		echo '<p><label for="trans-rate-rpm">' . esc_html__( 'Request tối đa / phút', 'trans' ) . '</label> <input id="trans-rate-rpm" type="number" min="1" max="600" step="1" name="trans_settings[rate_limit_rpm]" value="' . esc_attr( (string) $translation['rate_limit_rpm'] ) . '"></p>';
		echo '<p><label for="trans-rate-gap">' . esc_html__( 'Khoảng cách tối thiểu (giây)', 'trans' ) . '</label> <input id="trans-rate-gap" type="number" min="0" max="60" step="0.1" name="trans_settings[rate_limit_gap]" value="' . esc_attr( (string) $translation['rate_limit_gap'] ) . '"></p>';
		echo '<p class="description">' . esc_html__( 'Dùng chung toàn website, gồm worker, dịch trực tiếp, kiểm tra kết nối và tải model. Không chia sẻ giữa các website; không bảo đảm quota token của provider.', 'trans' ) . '</p>';
		$rate_stats = RateLimiter::snapshot();
		if ( null !== $rate_stats ) {
			echo '<p class="description">' . esc_html( sprintf( __( 'Lượt cấp phép gọi API trong 60 giây: %1$d · Tổng HTTP 429 ghi nhận: %2$d', 'trans' ), $rate_stats['minute'], $rate_stats['total_429'] ) ) . '</p>';
		}
		$cooldown = RateLimiter::cooldown_remaining();
		if ( $cooldown > 0 ) { echo '<p class="trans-note is-warning">' . esc_html( sprintf( __( 'API đang tạm nghỉ: khoảng %d giây.', 'trans' ), $cooldown ) ) . '</p>'; }
		echo '</section>';
		echo '<div class="trans-actions">';
		submit_button( __( 'Lưu cấu hình', 'trans' ), 'primary', 'submit', false );
		if ( $groups['saved'] ) {
			echo '<p class="trans-note" role="status">' . esc_html__( 'Đã lưu cấu hình.', 'trans' ) . '</p>';
		}
		echo '</div>';
		echo '<p id="trans-unsaved-config" class="description" hidden>' . esc_html__( 'Form còn thay đổi chưa lưu. Tải danh sách và kiểm tra kết nối vẫn dùng cấu hình đã lưu.', 'trans' ) . '</p>';
		echo '</form>';
		echo '</div>';

		echo '<aside class="trans-side">';
		self::render_connection_card();
		Updater::render();
		echo '<section class="trans-card"><h2>' . esc_html__( 'Menu & Footer', 'trans' ) . '</h2>';
		echo '<p><a class="button" href="' . esc_url( admin_url( 'options-general.php?page=' . ThemeChromeAdmin::PAGE ) ) . '">' . esc_html__( 'Tạo menu / footer tiếng Anh', 'trans' ) . '</a></p>';
		echo '</section>';
		self::render_environment( $status );
		echo '<section class="trans-card"><h2>' . esc_html__( 'Thông tin plugin', 'trans' ) . '</h2>';
		echo '<p>' . esc_html( sprintf( __( 'Trans %s · GPL-2.0-or-later', 'trans' ), TRANS_VERSION ) ) . '</p>';
		echo '<p>' . esc_html__( 'Tác giả: Thạch Thần Thánh', 'trans' ) . ' · <a href="https://t.me/xie_shi" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Liên hệ', 'trans' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Sao lưu trước khi nâng cấp. Tạm dừng worker và chờ tác vụ đang chạy hoàn tất trước khi tắt hoặc thay thế plugin. Thông tin giấy phép và vận hành nằm trong gói cài đặt.', 'trans' ) . '</p></section>';
		echo '</aside>';
		echo '</div>';
		self::render_remote_forms();
		echo '</div>';
	}

	public static function delete_key(): void {
		self::authorize_action( 'trans_delete_api_key', __( 'Bạn không có quyền xóa API key.', 'trans' ) );
		Credentials::delete_saved();
		self::remember_notice( __( 'Đã xóa API key lưu trong site. Key từ cấu hình máy chủ, nếu có, vẫn được dùng.', 'trans' ) );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	public static function ajax_delete_key(): void {
		self::authorize_ajax( 'trans_delete_api_key', __( 'Bạn không có quyền xóa API key.', 'trans' ) );
		Credentials::delete_saved();
		wp_send_json_success(
			array(
				'message'   => __( 'Đã xóa API key lưu trong site. Key từ cấu hình máy chủ, nếu có, vẫn được dùng.', 'trans' ),
				'has_saved' => Credentials::has_saved_key(),
				'status'    => self::key_status_text(),
			)
		);
	}

	public static function load_models(): void {
		self::authorize_action( 'trans_load_models', __( 'Bạn không có quyền tải danh sách model.', 'trans' ) );
		self::store_catalog();
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	public static function ajax_load_models(): void {
		self::authorize_ajax( 'trans_load_models', __( 'Bạn không có quyền tải danh sách model.', 'trans' ) );
		$result = self::store_catalog();
		wp_send_json_success(
			array(
				'message' => Credentials::redact( $result['message'] ),
				'models'  => self::catalog_models(),
			)
		);
	}

	private static function model_list_key(): string {
		return 'trans_models_' . get_current_user_id();
	}

	public static function check_connection(): void {
		self::authorize_action( 'trans_check_connection', __( 'Bạn không có quyền kiểm tra kết nối.', 'trans' ) );
		self::run_connection_check();
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::PAGE ) );
		exit;
	}

	public static function ajax_check_connection(): void {
		self::authorize_ajax( 'trans_check_connection', __( 'Bạn không có quyền kiểm tra kết nối.', 'trans' ) );
		self::run_connection_check();
		wp_send_json_success( self::connection_view() );
	}

	/**
	 * @param array{
	 *     wordpress: string,
	 *     php: string,
	 *     theme: array<string, mixed>,
	 *     polylang: array<string, mixed>,
	 *     rank_math: array<string, mixed>
	 * } $status
	 */
	private static function render_environment( array $status ): void {
		echo '<section class="trans-card" aria-labelledby="trans-env-heading">';
		echo '<h2 id="trans-env-heading">' . esc_html__( 'Ngôn ngữ và môi trường', 'trans' ) . '</h2>';
		echo '<p class="trans-lang">' . esc_html__( 'Tiếng Việt → English', 'trans' ) . '</p>';
		echo '<dl class="trans-facts">';
		self::fact( __( 'Polylang', 'trans' ), self::polylang_label( $status['polylang'] ) );
		self::fact( __( 'Flatsome', 'trans' ), self::flatsome_label( $status['theme'] ) );
		self::fact( __( 'Rank Math', 'trans' ), self::rank_math_label( $status['rank_math'] ) );
		echo '</dl>';
		echo '<details>';
		echo '<summary>' . esc_html__( 'Chi tiết môi trường', 'trans' ) . '</summary>';
		echo '<p>' . esc_html( sprintf(
			/* translators: 1: WordPress version, 2: PHP version. */
			__( 'WordPress %1$s, PHP %2$s.', 'trans' ),
			$status['wordpress'],
			$status['php']
		) ) . '</p>';
		echo '<p>' . esc_html( self::theme_label( $status['theme'] ) ) . '</p>';
		echo '<p>' . esc_html( self::slug_label( $status['polylang'] ) ) . '</p>';
		echo '</details>';
		echo '</section>';
	}

	/**
	 * @param array<string, mixed> $theme
	 */
	private static function theme_label( array $theme ): string {
		$label = sprintf( '%s %s', (string) $theme['name'], (string) $theme['version'] );
		if ( ! empty( $theme['is_child'] ) ) {
			$label .= sprintf(
				/* translators: 1: parent theme name, 2: parent theme version. */
				__( ' (child theme, cha: %1$s %2$s)', 'trans' ),
				(string) $theme['parent_name'],
				(string) $theme['parent_version']
			);
		}
		return $label;
	}

	/**
	 * @param array<string, mixed> $theme
	 */
	private static function flatsome_label( array $theme ): string {
		if ( ! empty( $theme['is_flatsome'] ) ) {
			return __( 'Có. Template là flatsome.', 'trans' );
		}
		return __( 'Không. Theme đang chạy không phải Flatsome.', 'trans' );
	}

	/**
	 * @param array<string, mixed> $polylang
	 */
	private static function polylang_label( array $polylang ): string {
		if ( empty( $polylang['active'] ) ) {
			return __( 'Chưa kích hoạt.', 'trans' );
		}
		if ( '' !== (string) $polylang['version'] ) {
			return sprintf(
				/* translators: %s: Polylang version. */
				__( 'Đang chạy, phiên bản %s.', 'trans' ),
				(string) $polylang['version']
			);
		}
		return __( 'Đang chạy.', 'trans' );
	}

	/**
	 * @param array<string, mixed> $rank_math
	 */
	private static function rank_math_label( array $rank_math ): string {
		if ( empty( $rank_math['active'] ) ) {
			return __( 'Chưa kích hoạt.', 'trans' );
		}
		if ( '' !== (string) $rank_math['version'] ) {
			return sprintf(
				/* translators: %s: Rank Math version. */
				__( 'Đang chạy, phiên bản %s.', 'trans' ),
				(string) $rank_math['version']
			);
		}
		return __( 'Đang chạy.', 'trans' );
	}

	/**
	 * @param array<string, mixed> $polylang
	 */
	private static function slug_label( array $polylang ): string {
		if ( empty( $polylang['active'] ) ) {
			return sprintf(
				/* translators: 1: source slug, 2: target slug. */
				__( 'Chưa kiểm tra được. Polylang chưa có, nên slug %1$s và %2$s chưa được cấu hình.', 'trans' ),
				SiteStatus::SOURCE_SLUG,
				SiteStatus::TARGET_SLUG
			);
		}
		if ( empty( $polylang['slugs_readable'] ) ) {
			return __( 'Polylang đang chạy nhưng Trans chưa đọc được danh sách slug.', 'trans' );
		}

		$source = ! empty( $polylang['source_ready'] )
			? sprintf(
				/* translators: %s: source slug. */
				__( 'Slug %s đã có.', 'trans' ),
				SiteStatus::SOURCE_SLUG
			)
			: sprintf(
				/* translators: %s: source slug. */
				__( 'Slug %s chưa có.', 'trans' ),
				SiteStatus::SOURCE_SLUG
			);
		$target = ! empty( $polylang['target_ready'] )
			? sprintf(
				/* translators: %s: target slug. */
				__( 'Slug %s đã có.', 'trans' ),
				SiteStatus::TARGET_SLUG
			)
			: sprintf(
				/* translators: %s: target slug. */
				__( 'Slug %s chưa có.', 'trans' ),
				SiteStatus::TARGET_SLUG
			);

		return $source . ' ' . $target;
	}

	/**
	 * @param list<string> $messages
	 */
	private static function render_notices( array $messages ): void {
		foreach ( $messages as $message ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/**
	 * @return array{ai: list<string>, glossary: list<string>, saved: bool}
	 */
	private static function grouped_notices(): array {
		$groups = array(
			'ai'       => array(),
			'glossary' => array(),
			'saved'    => false,
		);
		foreach ( get_settings_errors() as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$code = isset( $error['code'] ) ? (string) $error['code'] : '';
			if ( 'settings_updated' === $code ) {
				$groups['saved'] = true;
				continue;
			}
			$message = isset( $error['message'] ) ? (string) $error['message'] : '';
			if ( '' === $message || ! str_starts_with( $code, 'trans_' ) ) {
				continue;
			}
			if ( 'trans_invalid_glossary' === $code ) {
				$groups['glossary'][] = $message;
			} else {
				$groups['ai'][] = $message;
			}
		}

		return $groups;
	}

	private static function render_connection_card(): void {
		$view  = self::connection_view();
		$flash = get_transient( self::notice_key() );
		echo '<section id="trans-connection" class="trans-card" data-state="' . esc_attr( $view['state'] ) . '" aria-labelledby="trans-connection-heading">';
		echo '<h2 id="trans-connection-heading">' . esc_html__( 'Trạng thái kết nối', 'trans' ) . '</h2>';
		echo '<div class="trans-status-row">';
		echo '<p id="trans-connection-title" class="trans-status-title">' . esc_html( $view['title'] ) . '</p>';
		echo '<button type="submit" class="button" form="trans-check-connection">' . esc_html__( 'Kiểm tra kết nối', 'trans' ) . '</button>';
		echo '</div>';
		echo '<p id="trans-connection-detail" class="description">' . esc_html( $view['detail'] ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Hiển thị kết quả lần kiểm tra gần nhất với cấu hình đã lưu.', 'trans' ) . '</p>';
		if ( is_string( $flash ) && '' !== $flash ) {
			delete_transient( self::notice_key() );
			echo '<p class="trans-note" role="status">' . esc_html( $flash ) . '</p>';
		}
		echo '</section>';
	}

	private static function render_remote_forms(): void {
		echo '<form id="trans-load-models" class="trans-remote" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-status="trans-model-status">';
		wp_nonce_field( 'trans_load_models' );
		echo '<input type="hidden" name="action" value="trans_load_models" />';
		echo '</form>';
		echo '<form id="trans-check-connection" class="trans-remote" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-status="trans-connection-detail">';
		wp_nonce_field( 'trans_check_connection' );
		echo '<input type="hidden" name="action" value="trans_check_connection" />';
		echo '</form>';
		echo '<form id="trans-delete-key" class="trans-remote" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-status="trans-key-notice" data-confirm="' . esc_attr__( 'Xóa API key đã lưu trên site? Key từ cấu hình máy chủ, nếu có, vẫn được dùng.', 'trans' ) . '">';
		wp_nonce_field( 'trans_delete_api_key' );
		echo '<input type="hidden" name="action" value="trans_delete_api_key" />';
		echo '</form>';
	}

	private static function key_status_text(): string {
		if ( ! Credentials::configured() ) {
			return __( 'Chưa cấu hình API key. Key lưu trong admin không hiện lại trên form.', 'trans' );
		}
		$where = 'server' === Credentials::source()
			? __( 'Đang dùng API key từ cấu hình máy chủ.', 'trans' )
			: __( 'Đã cấu hình API key.', 'trans' );

		return $where . ' ' . __( 'Để trống ô này khi lưu để giữ key cũ.', 'trans' );
	}

	/**
	 * @return array{state: string, title: string, detail: string}
	 */
	private static function connection_view(): array {
		$block = Credentials::configuration_block();
		if ( null !== $block && 'provider_blocked' === $block['code'] ) {
			return array(
				'state'  => 'error',
				'title'  => __( 'Cấu hình chưa hợp lệ', 'trans' ),
				'detail' => $block['message'],
			);
		}
		if ( null !== $block && 'provider_off' === $block['code'] ) {
			return array(
				'state'  => 'off',
				'title'  => __( 'Chưa cấu hình', 'trans' ),
				'detail' => $block['message'],
			);
		}

		$record = get_option( self::CONNECTION, null );
		if ( ! is_array( $record ) || empty( $record['checked_at'] ) ) {
			return array(
				'state'  => 'unchecked',
				'title'  => __( 'Chưa kiểm tra', 'trans' ),
				'detail' => __( 'Chưa có kết quả kiểm tra cho cấu hình đã lưu.', 'trans' ),
			);
		}

		$fingerprint = isset( $record['fingerprint'] ) && is_string( $record['fingerprint'] ) ? $record['fingerprint'] : '';
		$current     = Credentials::fingerprint();
		if ( strlen( $fingerprint ) !== strlen( $current ) || ! hash_equals( $fingerprint, $current ) ) {
			return array(
				'state'  => 'stale',
				'title'  => __( 'Chưa kiểm tra', 'trans' ),
				'detail' => __( 'Kết quả kiểm tra cũ hết hiệu lực vì endpoint, model hoặc key đã đổi.', 'trans' ),
			);
		}

		if ( 'ok' === ( $record['code'] ?? '' ) ) {
			return array(
				'state'  => 'ok',
				'title'  => __( 'Thành công', 'trans' ),
				'detail' => __( 'Kết nối Chat Completions thành công.', 'trans' ),
			);
		}

		$message = isset( $record['message'] ) && is_string( $record['message'] ) ? $record['message'] : '';

		return array(
			'state'  => 'error',
			'title'  => __( 'Lỗi', 'trans' ),
			'detail' => $message,
		);
	}

	private static function run_connection_check(): void {
		$block = Credentials::sending_block();
		if ( null !== $block ) {
			self::store_connection( $block['code'], $block['message'], 0, 0 );
			return;
		}

		$result = ChatClient::probe();
		self::store_connection( $result['ok'] ? 'ok' : $result['code'], $result['message'], $result['prompt_tokens'], $result['completion_tokens'] );
	}

	/**
	 * @return array{models: list<string>, message: string}
	 */
	private static function store_catalog(): array {
		$result = ChatClient::list_models();
		set_transient(
			self::model_list_key(),
			array(
				'fingerprint' => Credentials::catalog_fingerprint(),
				'models'      => $result['models'],
				'message'     => $result['message'],
			),
			5 * MINUTE_IN_SECONDS
		);

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private static function catalog_models(): array {
		if ( ! self::catalog_is_current() ) {
			return array();
		}
		$listing = get_transient( self::model_list_key() );
		if ( ! is_array( $listing ) || ! isset( $listing['models'] ) || ! is_array( $listing['models'] ) ) {
			return array();
		}

		$key    = Credentials::key();
		$models = array();
		foreach ( $listing['models'] as $model ) {
			if ( ! is_string( $model ) || ! self::is_valid_model( $model ) ) {
				continue;
			}
			if ( '' !== $key && false !== stripos( $model, $key ) ) {
				continue;
			}
			$models[] = $model;
		}

		return $models;
	}

	private static function catalog_is_current(): bool {
		$listing    = get_transient( self::model_list_key() );
		$stored_fp  = is_array( $listing ) && isset( $listing['fingerprint'] ) && is_string( $listing['fingerprint'] ) ? $listing['fingerprint'] : '';
		$current_fp = Credentials::catalog_fingerprint();

		return '' !== $stored_fp && strlen( $stored_fp ) === strlen( $current_fp ) && hash_equals( $stored_fp, $current_fp );
	}

	private static function authorize_action( string $action, string $denied ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html( $denied ) );
		}
		check_admin_referer( $action );
	}

	private static function authorize_ajax( string $action, string $denied ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => $denied ), 403 );
		}
		check_ajax_referer( $action );
	}

	private static function fact( string $label, string $value ): void {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
	}

	/**
	 * @return array{base_url: string, model: string, confirmed_host: string}
	 */
	public static function stored_values(): array {
		return self::values();
	}

	private static function store_connection( string $code, string $message, int $prompt, int $completion ): void {
		update_option(
			self::CONNECTION,
			array(
				'fingerprint'       => Credentials::fingerprint(),
				'code'              => $code,
				'message'           => Credentials::redact( $message ),
				'checked_at'        => gmdate( 'Y-m-d H:i:s' ),
				'prompt_tokens'     => $prompt,
				'completion_tokens' => $completion,
			),
			false
		);
		self::disable_connection_autoload();
	}

	private static function remember_notice( string $message ): void {
		set_transient( self::notice_key(), Credentials::redact( $message ), MINUTE_IN_SECONDS );
	}

	private static function notice_key(): string {
		return 'trans_notice_' . get_current_user_id();
	}

	/**
	 * @return array{base_url: string, model: string, confirmed_host: string}|null Null khi option chưa tồn tại.
	 */
	private static function stored(): ?array {
		$stored = get_option( self::OPTION, null );
		if ( null === $stored || false === $stored ) {
			return null;
		}
		if ( ! is_array( $stored ) ) {
			return self::defaults();
		}

		return array(
			'base_url'       => isset( $stored['base_url'] ) && is_string( $stored['base_url'] ) ? $stored['base_url'] : '',
			'model'          => isset( $stored['model'] ) && is_string( $stored['model'] ) ? $stored['model'] : '',
			'confirmed_host' => isset( $stored['confirmed_host'] ) && is_string( $stored['confirmed_host'] ) ? $stored['confirmed_host'] : '',
			'rank_math_context' => ! array_key_exists( 'rank_math_context', $stored ) || ! empty( $stored['rank_math_context'] ),
			'quality_mode' => 'high' === ( $stored['quality_mode'] ?? '' ) ? 'high' : 'standard',
			'rate_limit_enabled' => ! array_key_exists( 'rate_limit_enabled', $stored ) || ! empty( $stored['rate_limit_enabled'] ),
			'rate_limit_rpm' => max( 1, min( 600, (int) ( $stored['rate_limit_rpm'] ?? 30 ) ) ),
			'rate_limit_gap' => max( 0.0, min( 60.0, (float) ( $stored['rate_limit_gap'] ?? 1.5 ) ) ),
		);
	}

	/**
	 * @return array{base_url: string, model: string, confirmed_host: string}
	 */
	private static function values(): array {
		$stored = self::stored();
		return null === $stored ? self::defaults() : $stored;
	}

	public static function is_valid_base_url( string $url ): bool {
		if ( '' === $url || strlen( $url ) > self::MAX_URL_LENGTH ) {
			return false;
		}
		if ( str_contains( $url, ' ' ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && ( $parts['port'] < 1 || $parts['port'] > 65535 ) ) {
			return false;
		}

		return self::is_valid_host( (string) $parts['host'] );
	}

	private static function is_valid_host( string $host ): bool {
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return true;
		}

		return 1 === preg_match( '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i', $host );
	}

	public static function is_valid_model( string $model ): bool {
		if ( '' === $model || strlen( $model ) > self::MAX_MODEL_LENGTH ) {
			return false;
		}

		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,99}$/', $model );
	}
}
