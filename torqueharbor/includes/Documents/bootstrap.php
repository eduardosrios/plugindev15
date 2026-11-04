<?php
/**
 * Immutable financial snapshots and local PDF/XML delivery.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/Finance/settings.php';
require_once __DIR__ . '/class-tqh-documents.php';
require_once __DIR__ . '/class-tqh-document-estimates.php';
require_once __DIR__ . '/class-tqh-document-renderer.php';

/**
 * Initializes complete document commands and scoped real download handlers.
 *
 * @since 1.0.0
 * @param TQH_Plugin $plugin Actual initialized application services.
 */
function tqh_documents_bootstrap( TQH_Plugin $plugin ): void {
	TQH_Documents::tqh_bootstrap( $plugin );
	if ( did_action( 'init' ) ) {
		tqh_finance_register_settings();
	} elseif ( false === has_action( 'init', 'tqh_finance_register_settings' ) ) {
		add_action( 'init', 'tqh_finance_register_settings', 10 );
	}
}
