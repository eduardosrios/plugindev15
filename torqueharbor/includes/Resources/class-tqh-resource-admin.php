<?php
/**
 * Native resource and schedule editors inside the shared Catalog destination.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses typed recursive controls and real relationship pickers, without JSON editing.
 *
 * @since 1.0.0
 */
final class TQH_Resource_Admin {
	/**
	 * Registers the separate Catalog section and its scoped enhancement.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'tqh_admin_render_catalog', array( __CLASS__, 'tqh_render' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'tqh_assets' ), 20 );
	}

	/**
	 * Enqueues the resource-specific conditional controls on the actual destination.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_assets(): void {
		try {
			$page = self::tqh_input( 'page', INPUT_GET );
		} catch ( TQH_Domain_Exception $failure ) {
			return;
		}
		if ( 'torqueharbor-catalog' === $page && ( current_user_can( 'tqh_manage_catalog' ) || current_user_can( 'tqh_manage_staff' ) ) ) {
			wp_enqueue_script( 'tqh-resources', plugins_url( 'assets/js/resources/resources.js', dirname( __DIR__, 2 ) . '/torqueharbor.php' ), array( 'jquery', 'tqh-catalog' ), '1.0.0', true );
		}
	}

	/**
	 * Returns only the sections allowed by the current actual account.
	 *
	 * @since 1.0.0
	 * @return array Fixed server-owned sections and command names.
	 */
	private static function tqh_sections(): array {
		$result = array(
			'resources' => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Resources', 'torqueharbor' ),
				'type'    => 'resource',
				'save'    => 'resources.save',
				'archive' => 'resources.archive',
			),
			'downtime'  => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Resource downtime', 'torqueharbor' ),
				'type'    => 'resource_downtime',
				'save'    => 'resources.downtime.save',
				'archive' => 'resources.downtime.archive',
			),
		);
		if ( current_user_can( 'tqh_manage_catalog' ) ) {
			foreach ( array(
				'service'  => TQH_Guarded_Messages::tqh_get( 'Service schedules', 'torqueharbor' ),
				'location' => TQH_Guarded_Messages::tqh_get( 'Location schedules', 'torqueharbor' ),
			) as $key => $label ) {
				$result[ $key ] = array(
					'label'   => $label,
					'type'    => 'schedule',
					'save'    => 'schedules.save',
					'archive' => 'schedules.archive',
				);
			}
		}
		if ( current_user_can( 'tqh_manage_staff' ) ) {
			$result['default'] = array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'New staff schedule default', 'torqueharbor' ),
				'type'    => 'staff_schedule_default',
				'save'    => 'resources.staff_default.save',
				'archive' => '',
			);
		}
		return $result;
	}

	/**
	 * Returns editable values from explicit columns and current typed policy.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed section key.
	 * @param array  $record Current actual record.
	 * @return array Typed form values.
	 */
	private static function tqh_values( string $section, array $record ): array {
		if ( 'resources' === $section ) {
			$values = TQH_Resources::tqh_values( $record );
			unset( $values['default_schedule_id'], $values['default_schedule_revision'] );
			return $values;
		}
		if ( 'downtime' === $section ) {
			return array(
				'label'       => $record['label'],
				'resource_id' => $record['parent_id'],
				'start_at'    => $record['start_at'],
				'end_at'      => $record['end_at'],
			);
		}
		return 'default' === $section ? $record['data'] : array(
			'subject_id' => $record['parent_id'],
			'schedule'   => $record['data']['schedule'],
		);
	}

	/**
	 * Renders a functional second Catalog section with independent request fields.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Current read and command services.
	 * @param string     $screen Actual shared screen identifier.
	 * @return void
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( 'catalog' !== $screen || ( ! current_user_can( 'tqh_manage_catalog' ) && ! current_user_can( 'tqh_manage_staff' ) ) ) {
			return;
		}
		echo '<section class="tqh-resources"><h2>' . esc_html__( 'Resources and schedules', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Schedules use local wall-clock times in the selected IANA time zone. Empty opening hours are closed. Closures override special openings. Overnight hours may continue into the next day. Capacity exceptions cannot exceed physical capacity.', 'torqueharbor' ) . '</p><p>' . esc_html__( 'Additional location schedules restrict base opening hours. The new-staff default is copied once; later default changes never update existing staff. Specialty labels are descriptive and do not certify qualifications. Downtime uses explicit UTC dates and times.', 'torqueharbor' ) . '</p>';
		try {
			$sections = self::tqh_sections();
			$key      = self::tqh_input( 'tqh_resource_section', INPUT_GET, 'resources' );
			TQH_Data::tqh_require( isset( $sections[ $key ] ) );
			$section = $sections[ $key ];
			$fields  = 'resources' === $key ? TQH_Resources::tqh_fields() : TQH_Resource_Schedules::tqh_fields( $key );
			if ( 'resources' === $key ) {
				$fields['role']['choices'] = array_values(
					array_filter(
						$fields['role']['choices'],
						static function ( string $role ): bool {
							return current_user_can( 'staff' === $role ? 'tqh_manage_staff' : 'tqh_manage_catalog' );
						}
					)
				);
				$fields['role']['default'] = $fields['role']['choices'][0];
			}
			$id     = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_resource_edit', INPUT_GET, '0' ) );
			$record = 0 < $id ? $plugin->tqh_records()->tqh_get_record( $section['type'], $id ) : null;
			if ( is_wp_error( $record ) || ( 0 < $id && null === $record ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_resource_missing', TQH_Guarded_Messages::tqh_get( 'The selected resource or schedule could not be read.', 'torqueharbor' ) );
			}
			if ( null !== $record && 'schedule' === $section['type'] ) {
				TQH_Data::tqh_require( $key === $record['data']['subject_type'] );
			}
			if ( null !== $record && 'resources' === $key ) {
				TQH_Resources::tqh_require_manager( TQH_Actor::tqh_current_user(), $record['data']['role'] );
			}
			if ( null === $record && 'resources' === $key ) {
				$defaults = $plugin->tqh_records()->tqh_find_records( 'staff_schedule_default', array( 'archived' => 0 ), 2 );
				if ( is_wp_error( $defaults ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_resource_default_read', TQH_Guarded_Messages::tqh_get( 'The current new-staff schedule default could not be read. Try again before saving.', 'torqueharbor' ) );
				}
				$fields['use_staff_default']['default'] = array() !== $defaults;
			}
			$values      = null === $record ? array() : self::tqh_values( $key, $record );
			$revision    = null === $record ? 0 : $record['revision'];
			$request_key = wp_generate_uuid4();
			$digest      = '';
			$action      = self::tqh_input( 'tqh_resource_action', INPUT_POST );
			if ( '' !== $action ) {
				check_admin_referer( 'tqh_resource_save', 'tqh_resource_nonce' );
				TQH_Data::tqh_require( in_array( $action, array( 'save', 'archive' ), true ) );
				$id          = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_resource_id', INPUT_POST, '0' ) );
				$revision    = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_resource_revision', INPUT_POST, '0' ) );
				$request_key = self::tqh_input( 'tqh_resource_key', INPUT_POST );
				TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $request_key ) );
				$payload = array();
				if ( 'save' === $action ) {
					TQH_Data::tqh_require( '1' === self::tqh_input( 'tqh_resource_complete', INPUT_POST ) );
					$raw = filter_input(
						INPUT_POST,
						'tqh_resource_values',
						FILTER_CALLBACK,
						array(
							'options' => array( 'TQH_Catalog_Admin', 'tqh_scalar' ),
							'flags'   => FILTER_REQUIRE_ARRAY,
						)
					);
					TQH_Data::tqh_require( is_array( $raw ) );
					$payload = TQH_Catalog_Form::tqh_parse( $raw, $fields );
					$values  = $payload;
					if ( in_array( $key, array( 'service', 'location' ), true ) ) {
						$payload['subject_type'] = $key;
					}
				}
				if ( 0 < $id ) {
					$payload['id']       = $id;
					$payload['revision'] = $revision;
				}
				$command = $section[ $action ];
				TQH_Data::tqh_require( '' !== $command );
				$digest   = hash( 'sha256', TQH_Data::tqh_json( array( $command, $payload ) ) );
				$previous = self::tqh_input( 'tqh_resource_digest', INPUT_POST );
				if ( '' !== $previous && ! hash_equals( $previous, $digest ) ) {
					$request_key = wp_generate_uuid4();
				}
				$saved = $plugin->tqh_commands()->tqh_execute( $command, $payload, TQH_Actor::tqh_current_user(), $request_key );
				if ( is_wp_error( $saved ) ) {
					echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $saved->get_error_message() ) . '</p></div>';
				} else {
					$record      = $saved;
					$id          = $saved['id'];
					$revision    = $saved['revision'];
					$values      = self::tqh_values( $key, $saved );
					$request_key = wp_generate_uuid4();
					$digest      = '';
					echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'Resource or schedule changes saved.', 'torqueharbor' ) . '</p></div>';
				}
			}
			echo '<nav class="tqh-tabs" aria-label="' . esc_attr__( 'Resource and schedule sections', 'torqueharbor' ) . '">';
			foreach ( $sections as $tab => $definition ) {
				echo '<a class="button" href="' . esc_url( self::tqh_url( $tab ) ) . '" ' . ( $key === $tab ? 'aria-current="page"' : '' ) . '>' . esc_html( $definition['label'] ) . '</a> ';
			}
			echo '</nav><div class="tqh-catalog-layout"><section class="tqh-panel"><h3>' . esc_html( $section['label'] ) . '</h3>';
			self::tqh_list( $plugin, $key, $section['type'] );
			echo '</section><section class="tqh-panel"><h3>' . esc_html( 0 < $id ? TQH_Guarded_Messages::tqh_get( 'Edit resource or schedule', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Add resource or schedule', 'torqueharbor' ) ) . '</h3><form method="post" class="tqh-resource-form" data-tqh-existing="' . esc_attr( 0 < $id ? '1' : '0' ) . '">';
			wp_nonce_field( 'tqh_resource_save', 'tqh_resource_nonce' );
			foreach ( array(
				'tqh_resource_id'       => (string) $id,
				'tqh_resource_revision' => (string) $revision,
				'tqh_resource_key'      => $request_key,
				'tqh_resource_digest'   => $digest,
			) as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
			TQH_Catalog_Form::tqh_render( $plugin, $fields, $values, 'tqh_resource_values' );
			echo '<input type="hidden" name="tqh_resource_complete" value="1"><p><button class="button button-primary" name="tqh_resource_action" value="save" type="submit">' . esc_html__( 'Save changes', 'torqueharbor' ) . '</button> ';
			if ( 0 < $id && '' !== $section['archive'] && ( null === $record || 0 === $record['archived'] ) ) {
				echo '<button class="button" name="tqh_resource_action" value="archive" type="submit" formnovalidate>' . esc_html__( 'Archive', 'torqueharbor' ) . '</button>';
			}
			echo '</p></form></section></div>';
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $failure->getMessage() ) . '</p></div>';
		}
		echo '</section>';
	}

	/**
	 * Renders a real searched and paginated definition list.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual read facade.
	 * @param string     $section Fixed section key.
	 * @param string     $type Fixed record type.
	 * @return void
	 */
	private static function tqh_list( TQH_Plugin $plugin, string $section, string $type ): void {
		$search  = self::tqh_input( 'tqh_resource_search', INPUT_GET );
		$offset  = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_resource_offset', INPUT_GET, '0' ) );
		$filters = array(
			'order_by' => 'label',
			'order'    => 'ASC',
		);
		if ( '' !== $search ) {
			$filters['search'] = $search;
		}
		if ( 'schedule' === $type ) {
			$filters['code'] = $section;
		}
		$page = $plugin->tqh_records()->tqh_query_records( $type, $filters, 20, $offset );
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p>';
			return;
		}
		echo '<form method="get"><input type="hidden" name="page" value="torqueharbor-catalog"><input type="hidden" name="tqh_resource_section" value="' . esc_attr( $section ) . '"><label for="tqh-resource-search">' . esc_html__( 'Search resources or schedules', 'torqueharbor' ) . '</label> <input id="tqh-resource-search" type="search" name="tqh_resource_search" value="' . esc_attr( $search ) . '"> <button class="button" type="submit">' . esc_html__( 'Search', 'torqueharbor' ) . '</button></form><p><a class="button" href="' . esc_url( self::tqh_url( $section ) ) . '">' . esc_html__( 'Add record', 'torqueharbor' ) . '</a></p><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Name', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'State', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $page['items'] as $item ) {
			echo '<tr><td><a href="' . esc_url( self::tqh_url( $section, array( 'tqh_resource_edit' => $item['id'] ) ) ) . '">' . esc_html( $item['label'] ) . '</a></td><td>' . esc_html( 0 === $item['archived'] ? TQH_Guarded_Messages::tqh_get( 'Active', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ) ) . '</td></tr>';
		}
		if ( array() === $page['items'] ) {
			echo '<tr><td colspan="2">' . esc_html__( 'No matching records.', 'torqueharbor' ) . '</td></tr>';
		}
		/* translators: %s: Number of matching resource definitions. */
		echo '</tbody></table><p>' . esc_html( sprintf( TQH_Guarded_Messages::tqh_get( '%s matching records', 'torqueharbor' ), number_format_i18n( $page['total'] ) ) ) . '</p>';
		foreach ( array(
			'previous' => max( 0, $offset - 20 ),
			'next'     => TQH_Money::tqh_add( $offset, 20, PHP_INT_MAX ),
		) as $direction => $target ) {
			if ( ( 'previous' === $direction && 0 < $offset ) || ( 'next' === $direction && $target < $page['total'] ) ) {
				echo '<a class="button" href="' . esc_url(
					self::tqh_url(
						$section,
						array(
							'tqh_resource_search' => $search,
							'tqh_resource_offset' => $target,
						)
					)
				) . '">' . esc_html( 'previous' === $direction ? TQH_Guarded_Messages::tqh_get( 'Previous', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Next', 'torqueharbor' ) ) . '</a> ';
			}
		}
	}

	/**
	 * Reads one bounded scalar using the existing strict native input boundary.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed input field.
	 * @param int    $source Native GET or POST source.
	 * @param string $fallback Optional. Missing value. Default empty.
	 * @return string Original validated scalar.
	 */
	private static function tqh_input( string $name, int $source, string $fallback = '' ): string {
		$value = filter_input( $source, $name, FILTER_CALLBACK, array( 'options' => array( 'TQH_Catalog_Admin', 'tqh_scalar' ) ) );
		TQH_Data::tqh_require( null === $value || is_string( $value ) );
		return null === $value ? $fallback : $value;
	}

	/**
	 * Builds only the actual Catalog destination and resource-owned query values.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed section key.
	 * @param array  $values Optional. Actual edit or paging values. Default empty.
	 * @return string Local administrative URL.
	 */
	private static function tqh_url( string $section, array $values = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'                 => 'torqueharbor-catalog',
					'tqh_resource_section' => $section,
				),
				$values
			),
			admin_url( 'admin.php' )
		);
	}
}
