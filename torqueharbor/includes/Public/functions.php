<?php
/**
 * Shared public rendering function.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the same current public workflow for every selected host.
 *
 * @since 1.0.0
 * @param array $attributes Fixed public display and preselection choices.
 * @return string Escaped shared public markup.
 */
function tqh_public_render( array $attributes ): string {
	return TQH_Public::tqh_render( $attributes );
}
