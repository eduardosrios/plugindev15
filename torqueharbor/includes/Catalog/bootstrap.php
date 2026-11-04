<?php
/**
 * Loads the complete Catalog definition and administration module.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-tqh-catalog-values.php';
require_once __DIR__ . '/class-tqh-catalog-definitions.php';
require_once __DIR__ . '/class-tqh-catalog-selection.php';
require_once __DIR__ . '/class-tqh-catalog-form.php';
require_once __DIR__ . '/class-tqh-catalog-admin.php';
require_once __DIR__ . '/class-tqh-catalog.php';

/**
 * Registers real catalog commands and the shared-shell renderer.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Initialized shared services.
 * @return void
 */
function tqh_catalog_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Catalog::tqh_bootstrap( $plugin );
	TQH_Catalog_Admin::tqh_bootstrap();
}

/**
 * Reads only fixed public catalog filters using the actual trusted actor.
 *
 * @since 1.0.0
 * @param array     $filters Fixed scalar catalog filters.
 * @param mixed     $limit Page size from one to one hundred.
 * @param mixed     $offset Nonnegative filtered-result offset.
 * @param TQH_Actor $actor Server-created current actor, never client identity.
 * @return array|WP_Error Customer-safe items and exact filtered pagination.
 */
function tqh_catalog_query( array $filters, $limit, $offset, TQH_Actor $actor ): array|WP_Error {
	return TQH_Catalog::tqh_query( $filters, $limit, $offset, $actor );
}
