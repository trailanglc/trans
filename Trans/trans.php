<?php
/**
 * Plugin Name: Trans
 * Description: Dịch nội dung WordPress từ tiếng Việt sang tiếng Anh với Polylang và AI; hỗ trợ hàng đợi, UX Blocks, danh mục, menu, footer và đồng bộ link nội bộ.
 * Version: 0.5.5
 * Update URI: https://github.com/trailanglc/trans
 * Requires at least: 6.8
 * Requires PHP: 8.3
 * Author: Thạch Thần Thánh
 * Author URI: https://t.me/xie_shi
 * Text Domain: trans
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 *
 * @package Trans
 * @author Thạch Thần Thánh
 * @link https://t.me/xie_shi
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TRANS_VERSION', '0.5.5' );
define( 'TRANS_FILE', __FILE__ );
define( 'TRANS_POLICY_VERSION', 'm3.api.4' );

require_once __DIR__ . '/includes/SiteStatus.php';
require_once __DIR__ . '/includes/Settings.php';
require_once __DIR__ . '/includes/EndpointPolicy.php';
require_once __DIR__ . '/includes/Credentials.php';
require_once __DIR__ . '/includes/Glossary.php';
require_once __DIR__ . '/includes/TranslationPrompt.php';
require_once __DIR__ . '/includes/TranslationContext.php';
require_once __DIR__ . '/includes/SegmentCache.php';
require_once __DIR__ . '/includes/Schema.php';
require_once __DIR__ . '/includes/JsonDiagnostic.php';
require_once __DIR__ . '/includes/JobLog.php';
require_once __DIR__ . '/includes/Fingerprint.php';
require_once __DIR__ . '/includes/ClassicHtml.php';
require_once __DIR__ . '/includes/CaptionShortcode.php';
require_once __DIR__ . '/includes/FlatsomeShortcodes.php';
require_once __DIR__ . '/includes/FakeProvider.php';
require_once __DIR__ . '/includes/TranslationQuality.php';
require_once __DIR__ . '/includes/ImageAlt.php';
require_once __DIR__ . '/includes/Segments.php';
require_once __DIR__ . '/includes/RateLimiter.php';
require_once __DIR__ . '/includes/ChatClient.php';
require_once __DIR__ . '/includes/Translator.php';
require_once __DIR__ . '/includes/InterfaceLabelTranslator.php';
require_once __DIR__ . '/includes/RankMath.php';
require_once __DIR__ . '/includes/Languages.php';
require_once __DIR__ . '/includes/Jobs.php';
require_once __DIR__ . '/includes/Proposals.php';
require_once __DIR__ . '/includes/Enqueue.php';
require_once __DIR__ . '/includes/Queue.php';
require_once __DIR__ . '/includes/QueueGroups.php';
require_once __DIR__ . '/includes/MissingEnQuery.php';
require_once __DIR__ . '/includes/QueueAdmin.php';
require_once __DIR__ . '/includes/Warnings.php';
require_once __DIR__ . '/includes/Relations.php';
require_once __DIR__ . '/includes/Worker.php';
require_once __DIR__ . '/includes/PostAction.php';
require_once __DIR__ . '/includes/Capabilities.php';
require_once __DIR__ . '/includes/Batch.php';
require_once __DIR__ . '/includes/BatchItems.php';
require_once __DIR__ . '/includes/BatchQuery.php';
require_once __DIR__ . '/includes/BatchEstimate.php';
require_once __DIR__ . '/includes/BatchDispatch.php';
require_once __DIR__ . '/includes/BatchExecution.php';
require_once __DIR__ . '/includes/BatchBudget.php';
require_once __DIR__ . '/includes/EnNav.php';
require_once __DIR__ . '/includes/Canonical.php';
require_once __DIR__ . '/includes/CategoryPermalinks.php';
require_once __DIR__ . '/includes/EnLinkScan.php';
require_once __DIR__ . '/includes/LinkContent.php';
require_once __DIR__ . '/includes/LinkSync.php';
require_once __DIR__ . '/includes/LinkAdmin.php';
require_once __DIR__ . '/includes/TermJobs.php';
require_once __DIR__ . '/includes/TermAdmin.php';
require_once __DIR__ . '/includes/MenuSync.php';
require_once __DIR__ . '/includes/MenuFrontend.php';
require_once __DIR__ . '/includes/LanguageSwitcher.php';
require_once __DIR__ . '/includes/FooterSync.php';
require_once __DIR__ . '/includes/ThemeChromeLabels.php';
require_once __DIR__ . '/includes/FrontendLabels.php';
require_once __DIR__ . '/includes/ThemeChromeAdmin.php';
require_once __DIR__ . '/includes/Cli.php';
require_once __DIR__ . '/includes/Updater.php';
require_once __DIR__ . '/includes/Plugin.php';

Trans\Plugin::boot();
