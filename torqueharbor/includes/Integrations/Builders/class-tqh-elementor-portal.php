<?php
/**
 * Native Elementor portal widget.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Selects the actual shared portal workflow.
 *
 * @since 1.0.0
 */
final class TQH_Elementor_Portal extends TQH_Elementor_Embed {
	/**
	 * Fixed portal view.
	 *
	 * @var string
	 */
	protected $tqh_view = 'portal';
}
