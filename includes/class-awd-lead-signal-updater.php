<?php
/**
 * Updates from the AWD Digital GitHub repository.
 *
 * New versions appear on the WordPress Plugins screen like any other plugin
 * update. Each GitHub release has an "awd-lead-signal.zip" asset built by the
 * release workflow, and that zip is what gets installed.
 *
 * The repository is public, so no token or licence is needed. Optional
 * wp-config.php constants:
 *   AWD_LEAD_SIGNAL_GITHUB_TOKEN     Read-only token, only if the repository is ever made private.
 *   AWD_LEAD_SIGNAL_DISABLE_UPDATES  Set to true to turn update checks off on a site.
 *
 * Uses Plugin Update Checker by Janis Elsts (MIT licence), bundled in lib/.
 *
 * @package AWD_Lead_Signal
 */

defined( 'ABSPATH' ) || exit;

class AWD_Lead_Signal_Updater {

	const REPO = 'https://github.com/AwesomeWebDesigns/awd-lead-signal/';

	/** @var object|null The Plugin Update Checker instance. */
	public static $checker = null;

	public static function init() {
		if ( defined( 'AWD_LEAD_SIGNAL_DISABLE_UPDATES' ) && AWD_LEAD_SIGNAL_DISABLE_UPDATES ) {
			return;
		}

		$library = AWD_LEAD_SIGNAL_DIR . 'lib/plugin-update-checker/plugin-update-checker.php';
		if ( ! file_exists( $library ) ) {
			return;
		}
		require_once $library;

		if ( ! class_exists( '\YahnisElsts\PluginUpdateChecker\v6\PucFactory' ) ) {
			return;
		}

		$checker = \YahnisElsts\PluginUpdateChecker\v6\PucFactory::buildUpdateChecker(
			apply_filters( 'awd_lead_signal_update_repository', self::REPO ),
			AWD_LEAD_SIGNAL_FILE,
			'awd-lead-signal'
		);

		$checker->setBranch( 'main' );

		if ( defined( 'AWD_LEAD_SIGNAL_GITHUB_TOKEN' ) && AWD_LEAD_SIGNAL_GITHUB_TOKEN ) {
			$checker->setAuthentication( AWD_LEAD_SIGNAL_GITHUB_TOKEN );
		}

		// Install the zip built by the release workflow, not GitHub's source archive.
		$checker->getVcsApi()->enableReleaseAssets( '/awd-lead-signal\.zip($|[?&#])/i' );

		self::$checker = $checker;
	}
}
