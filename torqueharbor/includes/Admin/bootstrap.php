<?php
/**
 * Shared settings registration and administrative bootstrap.
 *
 * These server-side helpers are available on public requests as well.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-admin-registry.php';
require_once __DIR__ . '/class-tqh-admin.php';
require_once __DIR__ . '/class-tqh-admin-identities.php';
require_once __DIR__ . '/class-tqh-operational-overview.php';

/**
 * Returns the installation's shared admin/settings registry.
 *
 * @since 1.0.0
 * @return TQH_Admin_Registry The request-local registry, without a public endpoint.
 */
function tqh_admin_registry() {
	static $tqh_registry = null;
	if ( null === $tqh_registry ) {
		$tqh_registry = new TQH_Admin_Registry();
	}
	return $tqh_registry;
}

/**
 * Registers one actual installed integration and its settings/status contract.
 *
 * @since 1.0.0
 * @param string $id Stable lowercase integration identifier.
 * @param array  $definition Public labels, field schema and trusted callbacks.
 * @return true|WP_Error Registration success or a rejected definition.
 */
function tqh_admin_register_service( $id, $definition ) {
	return tqh_admin_registry()->tqh_register_service( $id, $definition );
}

/**
 * Reads validated private configuration for a registered integration.
 *
 * Never send this result to markup, logs, exports or a public response.
 *
 * @since 1.0.0
 * @param string $id Registered integration identifier.
 * @return array|WP_Error Typed configuration, including secrets, or a safe error.
 */
function tqh_admin_get_service_config( $id ) {
	return tqh_admin_registry()->tqh_get_service_config( $id );
}

/**
 * Returns public, secret-redacted connection/setup statuses.
 *
 * @since 1.0.0
 * @return array Indexed public service statuses; no credential values.
 */
function tqh_admin_get_service_statuses() {
	return tqh_admin_registry()->tqh_get_service_statuses();
}

/**
 * Registers an actual domain-owned settings form and persistence callbacks.
 *
 * @since 1.0.0
 * @param string $id Stable lowercase group identifier.
 * @param array  $definition Page/category, labels, capability and callbacks.
 * @return true|WP_Error Registration success or an invalid definition error.
 */
function tqh_admin_register_settings_group( $id, $definition ) {
	return tqh_admin_registry()->tqh_register_group( $id, $definition );
}

/**
 * Registers a real bounded operational tool.
 *
 * @since 1.0.0
 * @param string $id Stable lowercase tool identifier.
 * @param array  $definition Label, description, capability and execute callback.
 * @return true|WP_Error Registration success or an invalid definition error.
 */
function tqh_admin_register_tool( $id, $definition ) {
	return tqh_admin_registry()->tqh_register_tool( $id, $definition );
}

/**
 * Reads the selected bounded public presentation settings.
 *
 * @since 1.0.0
 * @return array|WP_Error Headings/accent and revision, or malformed-store error.
 */
function tqh_admin_get_presentation_settings() {
	return tqh_admin_registry()->tqh_get_presentation();
}

/**
 * Attaches admin hooks after the domain services have initialized.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized domain plugin.
 */
function tqh_admin_bootstrap( TQH_Plugin $plugin ) {
	static $tqh_admin = null;
	if ( null !== $tqh_admin ) {
		return;
	}
	$tqh_admin = new TQH_Admin( $plugin, tqh_admin_registry() );
	$tqh_admin->tqh_register_hooks();
	new TQH_Admin_Identities( $plugin );
	TQH_Operational_Overview::tqh_register();
	/**
	 * Registers real domain settings, integration configuration and tools.
	 *
	 * Runs on every request, outside domain transactions.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized plugin services.
	 */
	do_action( 'tqh_admin_ready', $plugin );
}
