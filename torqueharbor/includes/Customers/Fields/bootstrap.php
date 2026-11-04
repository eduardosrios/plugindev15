<?php
/**
 * Customer-field module, explicitly loaded by its parent customer module.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-field-values.php';
require_once __DIR__ . '/class-tqh-fields.php';
require_once __DIR__ . '/class-tqh-field-form.php';
require_once __DIR__ . '/class-tqh-fields-admin.php';

/**
 * Registers guarded definitions and scoped manager UI once per request.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized application.
 * @return TQH_Fields Shared definition service.
 */
function tqh_fields_bootstrap( TQH_Plugin $plugin ) {
	static $tqh_fields = null;
	if ( null === $tqh_fields ) {
		$tqh_fields = new TQH_Fields( $plugin );
		new TQH_Fields_Admin( $plugin );
	}
	return $tqh_fields;
}
