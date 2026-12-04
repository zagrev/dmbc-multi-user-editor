<?php
/**
 * Plugin Name: dmbc-multi-user-editor
 * Plugin URI: https://github.com/zagrev/dmbc-multi-user-editor
 * Description: Experimental Gutenberg collaboration using a custom WebSocket sync provider.
 * Version: 0.2.0
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Author: Steve Betts
 * Author URI: https://github.com/zagrev
 * License: Apache-2.0
 * License URI: https://www.apache.org/licenses/LICENSE-2.0
 * Text Domain: dmbc-multi-user-editor
 * Update URI: https://github.com/zagrev/dmbc-multi-user-editor
 *
 * @package DmbcMultiUserEditor
 */

declare(strict_types=1);

namespace Dmbc\MultiUserEditor;

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;
use YahnisElsts\PluginUpdateChecker\v5p7\Vcs\Api;

if ( ! \defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! \is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	\add_action(
		'admin_notices',
		static function (): void {
			if ( ! \current_user_can( 'activate_plugins' ) ) {
				return;
			}

			echo '<div class="notice notice-error"><p>';
			echo \esc_html__(
				'dmbc-multi-user-editor is not initialized: Composer dependencies are missing. Run composer install in the plugin directory or install a release ZIP that includes vendor/.',
				'dmbc-multi-user-editor'
			);
			echo '</p></div>';
		}
	);
	return;
}

require_once __DIR__ . '/vendor/autoload.php';

require_once __DIR__ . '/includes/class-plugin.php';
require_once __DIR__ . '/includes/class-wal-store.php';

\register_activation_hook( __FILE__, array( Plugin::class, 'activate' ) );
Plugin::register();
Wal_Store::register();

\add_action(
	'plugins_loaded',
	static function (): void {
		$update_checker = PucFactory::buildUpdateChecker(
			'https://github.com/zagrev/dmbc-multi-user-editor',
			__FILE__,
			'dmbc-multi-user-editor'
		);
		$update_checker->setBranch( 'main' );
		$update_checker->getVcsApi()->enableReleaseAssets(
			'/^dmbc-multi-user-editor.*\.zip$/',
			Api::REQUIRE_RELEASE_ASSETS
		);
		// Tags and branches use source archives that omit Composer dependencies.
		$update_checker->addFilter(
			'vcs_update_detection_strategies',
			static function ( array $strategies ): array {
			return \array_intersect_key(
				$strategies,
				array( Api::STRATEGY_LATEST_RELEASE => true )
			);
		}
		);
	}
);