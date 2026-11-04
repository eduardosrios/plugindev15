<?php
/**
 * Native dynamic booking, catalog and portal Gutenberg blocks.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers dynamic blocks and leaves every public workflow in the shared renderer.
 *
 * @since 1.0.0
 */
final class TQH_Blocks {
	/**
	 * Registers all three dynamic blocks and their native editor assets.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		add_action( 'enqueue_block_assets', array( __CLASS__, 'tqh_content_assets' ) );
		wp_register_script( 'tqh-embed-editor', plugins_url( 'assets/editor.js', __FILE__ ), array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-api-fetch' ), '1.0.0', true );
		wp_set_script_translations( 'tqh-embed-editor', 'torqueharbor' );
		$fields = TQH_Embed::tqh_fields();
		foreach ( $fields as $key => &$field ) {
			if ( 'integer' === $field['type'] ) {
				$field['options'] = TQH_Embed::tqh_choices( $key );
			}
		}
		unset( $field );
		wp_localize_script( 'tqh-embed-editor', 'tqhEmbedEditor', array( 'fields' => $fields ) );
		foreach ( array( 'booking', 'catalog', 'portal' ) as $view ) {
			$schema = array();
			foreach ( $fields as $key => $field ) {
				$schema[ $key ] = array(
					'type'    => $field['type'],
					'default' => 'view' === $key ? $view : $field['default'],
				);
			}
			register_block_type(
				'torqueharbor/' . $view,
				array(
					'api_version'     => 3,
					'attributes'      => $schema,
					'editor_script'   => 'tqh-embed-editor',
					'render_callback' => array( __CLASS__, 'tqh_render' ),
					'supports'        => array( 'html' => false ),
				)
			);
		}
	}

	/**
	 * Loads the shared live preview inside the block editor's content iframe.
	 *
	 * The editor-chrome asset hook does not supply the isolated content document.
	 * Frontend assets remain owned by the actual rendered public view.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_content_assets(): void {
		if ( ! is_admin() ) {
			return;
		}
		TQH_Builders::tqh_preview_assets();
	}

	/**
	 * Routes a native dynamic block to the exact shared live renderer.
	 *
	 * @since 1.0.0
	 * @param array    $attributes Native block attributes.
	 * @param string   $content Unused saved inner content; these blocks save no HTML.
	 * @param WP_Block $block Actual registered block, binding its fixed view.
	 * @return string Actual shared rendered workflow.
	 */
	public static function tqh_render( array $attributes, string $content, WP_Block $block ): string {
		$attributes['view'] = substr( $block->name, strlen( 'torqueharbor/' ) );
		return TQH_Embed::tqh_render( $attributes );
	}
}
