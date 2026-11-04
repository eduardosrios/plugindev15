<?php
/**
 * Local calendar module load-safe integration candidate.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/class-tqh-icalendar.php';
require_once __DIR__ . '/class-tqh-calendar-parser.php';
require_once __DIR__ . '/class-tqh-calendar.php';
require_once __DIR__ . '/class-tqh-calendar-feeds.php';
require_once __DIR__ . '/class-tqh-calendar-import.php';
require_once __DIR__ . '/class-tqh-calendar-rest.php';

/**
 * Registers only local calendar handlers without fetching external services.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized plugin.
 * @return void
 */
function tqh_calendar_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Calendar::tqh_configure( hash( 'sha256', home_url( '/' ) ) );
	add_action(
		'tqh_register_commands',
		static function ( TQH_Command_Bus $bus ) use ( $plugin ): void {
			TQH_Data::tqh_require( $bus === $plugin->tqh_commands() );
			$authorize = static fn( array $payload, TQH_Actor $actor ): bool => 'user' === $actor->tqh_kind() && $actor->tqh_can( 'tqh_view_own' );
			$bus->tqh_register( 'calendar.feed.issue', array( 'TQH_Calendar_Feeds', 'tqh_issue_in_unit' ), $authorize );
			$bus->tqh_register( 'calendar.feed.revoke', array( 'TQH_Calendar_Feeds', 'tqh_revoke' ), $authorize );
			$manager = static fn( array $payload, TQH_Actor $actor ): bool => 'user' === $actor->tqh_kind() && ( $actor->tqh_can( 'tqh_manage_catalog' ) || $actor->tqh_can( 'tqh_manage_staff' ) );
			$bus->tqh_register( 'calendar.import.preview', array( 'TQH_Calendar_Import', 'tqh_preview' ), $manager );
			$bus->tqh_register( 'calendar.import.apply', array( 'TQH_Calendar_Import', 'tqh_apply' ), $manager );
		}
	);
	add_action( 'rest_api_init', array( 'TQH_Calendar_REST', 'tqh_register' ) );
	add_filter( 'rest_pre_serve_request', array( 'TQH_Calendar_REST', 'tqh_serve' ), 10, 3 );
	add_action( 'admin_post_tqh_calendar_download', array( 'TQH_Calendar_REST', 'tqh_native_download' ) );
}
