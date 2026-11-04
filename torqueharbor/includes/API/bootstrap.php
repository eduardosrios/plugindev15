<?php
/**
 * Local API module load-safe integration candidate.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-api-values.php';
require_once __DIR__ . '/class-tqh-protocol-policy.php';
require_once __DIR__ . '/class-tqh-api-operations.php';
require_once __DIR__ . '/class-tqh-api-credentials.php';
require_once __DIR__ . '/class-tqh-api-payments.php';
require_once __DIR__ . '/class-tqh-local-api.php';
require_once __DIR__ . '/class-tqh-api-rest.php';
require_once __DIR__ . '/class-tqh-protocol-admin.php';
require_once __DIR__ . '/class-tqh-protocol-tools.php';

/**
 * Registers the actual credential guard and fixed transports outside units.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized plugin.
 * @return void
 */
function tqh_api_bootstrap( TQH_Plugin $plugin ): void {
	$plugin->tqh_commands()->tqh_register_actor_guard( 'api', array( 'TQH_API_Credentials', 'tqh_guard' ) );
	add_action(
		'tqh_register_commands',
		static function ( TQH_Command_Bus $bus ): void {
			$bus->tqh_register( 'protocol.policy.save', array( 'TQH_Protocol_Policy', 'tqh_save' ), static fn( array $payload, TQH_Actor $actor ): bool => 'user' === $actor->tqh_kind() && $actor->tqh_can( 'tqh_manage_settings' ) );
			$authorize = static fn( array $payload, TQH_Actor $actor ): bool => 'user' === $actor->tqh_kind() && $actor->tqh_can( 'tqh_view_own' );
			$bus->tqh_register( 'api.credentials.issue', array( 'TQH_API_Credentials', 'tqh_issue_in_unit' ), $authorize );
			$bus->tqh_register( 'api.credentials.revoke', array( 'TQH_API_Credentials', 'tqh_revoke' ), $authorize );
		}
	);
	add_action( 'init', array( 'TQH_Protocol_Admin', 'tqh_register_settings' ), 6 );
	add_action( 'admin_init', array( 'TQH_Protocol_Admin', 'tqh_handle' ) );
	add_action( 'admin_notices', array( 'TQH_Protocol_Admin', 'tqh_notice' ) );
	add_action( 'tqh_admin_render_tools', array( 'TQH_Protocol_Tools', 'tqh_render' ) );
	add_action( 'rest_api_init', array( 'TQH_API_REST', 'tqh_register' ) );
}
