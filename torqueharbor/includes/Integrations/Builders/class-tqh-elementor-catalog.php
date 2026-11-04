<?php
/**
 * Native Elementor catalog widget.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Selects the actual shared catalog workflow.
 *
 * @since 1.0.0
 */
final class TQH_Elementor_Catalog extends TQH_Elementor_Embed {
	/**
	 * Fixed catalog view.
	 *
	 * @var string
	 */
	protected $tqh_view = 'catalog';
}
