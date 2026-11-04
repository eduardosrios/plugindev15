<?php
/**
 * Native Elementor widgets backed by the actual shared public renderer.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Supplies native controls and dynamic server previews for three concrete views.
 *
 * @since 1.0.0
 */
abstract class TQH_Elementor_Embed extends \Elementor\Widget_Base {
	/**
	 * Concrete immutable workflow selected by the native widget type.
	 *
	 * @var string
	 */
	protected $tqh_view = 'booking';

	/**
	 * Gets the native stable widget key.
	 *
	 * @since 1.0.0
	 * @return string Native widget key.
	 */
	public function get_name() {
		return 'tqh_' . $this->tqh_view;
	}

	/**
	 * Gets the current translated view title.
	 *
	 * @since 1.0.0
	 * @return string Native panel title.
	 */
	public function get_title() {
		return 'TorqueHarbor ' . TQH_Embed::tqh_fields()['view']['options'][ $this->tqh_view ];
	}

	/**
	 * Uses Elementor's existing icon set.
	 *
	 * @since 1.0.0
	 * @return string Native Elementor icon class.
	 */
	public function get_icon() {
		return 'eicon-calendar';
	}

	/**
	 * Uses the native general widget category.
	 *
	 * @since 1.0.0
	 * @return array Native widget category identities.
	 */
	public function get_categories() {
		return array( 'general' );
	}

	/**
	 * Loads the idempotent native preview mount bridge.
	 *
	 * @since 1.0.0
	 * @return array Actual registered script dependencies.
	 */
	public function get_script_depends() {
		return array( 'tqh-embed-hosts' );
	}

	/**
	 * Prevents personalized portal or availability markup being cached as static.
	 *
	 * @since 1.0.0
	 * @return bool Always dynamic.
	 */
	protected function is_dynamic_content(): bool {
		return true;
	}

	/**
	 * Registers actual shared choices with native Elementor field types.
	 *
	 * @since 1.0.0
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'tqh_view',
			array(
				'label' => __( 'View settings', 'torqueharbor' ),
				'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
			)
		);
		foreach ( TQH_Embed::tqh_fields() as $key => $field ) {
			if ( 'view' === $key ) {
				continue;
			}
			$control = array(
				'label'   => $field['label'],
				'default' => $field['default'],
				'type'    => \Elementor\Controls_Manager::TEXT,
			);
			if ( 'boolean' === $field['type'] ) {
				$control['type']         = \Elementor\Controls_Manager::SWITCHER;
				$control['return_value'] = 'yes';
				$control['default']      = $field['default'] ? 'yes' : '';
			} elseif ( 'integer' === $field['type'] ) {
				$options            = TQH_Embed::tqh_choices( $key );
				$control['type']    = 1 < count( $options ) ? \Elementor\Controls_Manager::SELECT2 : \Elementor\Controls_Manager::NUMBER;
				$control['options'] = $options;
				$control['min']     = 0;
				$control['step']    = 1;
			}
			$this->add_control( $key, $control );
		}
		$this->end_controls_section();
	}

	/**
	 * Renders the same live workflow in frontend and Elementor's native PHP preview.
	 *
	 * @since 1.0.0
	 */
	protected function render() {
		$settings         = $this->get_settings_for_display();
		$settings['view'] = $this->tqh_view;
		TQH_Embed::tqh_output( $settings );
	}
}
