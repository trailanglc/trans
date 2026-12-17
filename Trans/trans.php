<?php
/**
 * Plugin Name: Trans
 * Description: Tạo bản nháp tiếng Anh cho bài Classic Editor qua Chat Completions hoặc provider giả lập khi kiểm thử bật TRANS_USE_FAKE_PROVIDER.
 * Version: 0.4.1
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * Author: Trans
 * Text Domain: trans
 * License: GPL-2.0-or-later
 *
 * @package Trans
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TRANS_VERSION', '0.4.1' );
define( 'TRANS_FILE', __FILE__ );
define( 'TRANS_POLICY_VERSION', 'm3.api.4' );

require_once __DIR__ . '/includes/SiteStatus.php';
require_once __DIR__ . '/includes/Settings.php';
require_once __DIR__ . '/includes/EndpointPolicy.php';
require_once __DIR__ . '/includes/Credentials.php';
require_once __DIR__ . '/includes/Glossary.php';
require_once __DIR__ . '/includes/SegmentCache.php';
require_once __DIR__ . '/includes/Schema.php';
require_once __DIR__ . '/includes/Fingerprint.php';
require_once __DIR__ . '/includes/ClassicHtml.php';
require_once __DIR__ . '/includes/CaptionShortcode.php';
require_once __DIR__ . '/includes/FlatsomeShortcodes.php';
require_once __DIR__ . '/includes/FakeProvider.php';
require_once __DIR__ . '/includes/Segments.php';
require_once __DIR__ . '/includes/ChatClient.php';
require_once __DIR__ . '/includes/Translator.php';
require_once __DIR__ . '/includes/RankMath.php';
require_once __DIR__ . '/includes/Languages.php';
require_once __DIR__ . '/includes/Jobs.php';
require_once __DIR__ . '/includes/Proposals.php';
require_once __DIR__ . '/includes/Enqueue.php';
require_once __DIR__ . '/includes/Warnings.php';
require_once __DIR__ . '/includes/Relations.php';
require_once __DIR__ . '/includes/Worker.php';
require_once __DIR__ . '/includes/PostAction.php';
require_once __DIR__ . '/includes/Capabilities.php';
require_once __DIR__ . '/includes/ModelPrices.php';
require_once __DIR__ . '/includes/Batch.php';
require_once __DIR__ . '/includes/BatchItems.php';
require_once __DIR__ . '/includes/BatchQuery.php';
require_once __DIR__ . '/includes/BatchEstimate.php';
require_once __DIR__ . '/includes/BatchDispatch.php';
require_once __DIR__ . '/includes/BatchExecution.php';
require_once __DIR__ . '/includes/BatchBudget.php';
require_once __DIR__ . '/includes/BatchAdmin.php';
require_once __DIR__ . '/includes/EnNav.php';
require_once __DIR__ . '/includes/Canonical.php';
require_once __DIR__ . '/includes/EnLinkScan.php';
require_once __DIR__ . '/includes/MenuSync.php';
require_once __DIR__ . '/includes/MenuFrontend.php';
require_once __DIR__ . '/includes/FooterSync.php';
require_once __DIR__ . '/includes/ThemeChromeLabels.php';
require_once __DIR__ . '/includes/ThemeChromeAdmin.php';
require_once __DIR__ . '/includes/Cli.php';
require_once __DIR__ . '/includes/Plugin.php';

Trans\Plugin::boot();
