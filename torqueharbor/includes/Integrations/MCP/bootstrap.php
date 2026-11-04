<?php
/**
 * Installation-owned MCP module integration candidate.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-mcp-server.php';

/**
 * Exposes the CLI protocol class without starting a process or network listener.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized plugin.
 * @return void
 */
function tqh_mcp_bootstrap( TQH_Plugin $plugin ): void {
	// The installation owner starts stdio.php explicitly from the local client.
}
