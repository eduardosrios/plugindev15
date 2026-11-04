<?php
/**
 * Native work-order task forms and immutable repair report presentation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Presents actual command controls without an editable JSON console.
 *
 * @since 1.0.0
 */
final class TQH_Work_Order_Admin {
	/**
	 * Starts a nonce-protected fixed operation form.
	 *
	 * @since 1.0.0
	 * @param string $operation Fixed action.
	 * @param array  $job Actual job, or empty for create.
	 */
	private static function tqh_form( string $operation, array $job = array() ): void {
		echo '<form method="post" class="tqh-workorder-form">';
		wp_nonce_field( 'tqh_workorder_save', 'tqh_workorder_nonce' );
		echo '<input type="hidden" name="tqh_workorder[operation]" value="' . esc_attr( $operation ) . '"><input type="hidden" name="tqh_workorder[key]" value="' . esc_attr( wp_generate_uuid4() ) . '">';
		if ( $job ) {
			echo '<input type="hidden" name="tqh_workorder[id]" value="' . esc_attr( (string) $job['id'] ) . '"><input type="hidden" name="tqh_workorder[revision]" value="' . esc_attr( (string) $job['revision'] ) . '">';
		}
	}

	/**
	 * Closes a form with a clear real action.
	 *
	 * @since 1.0.0
	 * @param string $label Translated customer action.
	 */
	private static function tqh_end( string $label ): void {
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	/**
	 * Renders a safely escaped native text or numeric control.
	 *
	 * @since 1.0.0
	 * @param string $label Translated field label.
	 * @param string $name Actual control name.
	 * @param string $value Actual plain scalar value.
	 * @param string $type Native text, number or checkbox control.
	 */
	public static function tqh_field( string $label, string $name, string $value = '', string $type = 'text' ): void {
		echo '<label>' . esc_html( $label ) . ' <input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( 'number' === $type ? ' min="0" step="1"' : '' ) . '></label> ';
	}

	/**
	 * Renders a plain-text multiline control.
	 *
	 * @since 1.0.0
	 * @param string $label Translated label.
	 * @param string $name Native control name.
	 * @param string $value Current plain text.
	 */
	private static function tqh_area( string $label, string $name, string $value = '' ): void {
		echo '<p><label>' . esc_html( $label ) . '<br><textarea name="' . esc_attr( $name ) . '" rows="4" class="large-text">' . esc_textarea( $value ) . '</textarea></label></p>';
	}

	/**
	 * Reads only current safe manager choices inside one consistent snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Captured actual reader.
	 * @param array     $job Current job or empty.
	 * @return array|WP_Error Actual choices and scoped job list.
	 */
	private static function tqh_choices( TQH_Actor $actor, array $job ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor, $job ): array {
				TQH_Data::tqh_require( TQH_Work_Orders::tqh_authorize_staff( array(), $actor ) );
				$jobs    = $unit->tqh_find_records(
					'work_order',
					array(
						'archived' => 0,
						'order_by' => 'id',
						'order'    => 'DESC',
					),
					100
				);
				$visible = array();
				foreach ( $jobs as $row ) {
					if ( $actor->tqh_can( 'tqh_manage_work_orders' ) || TQH_Work_Orders::tqh_assigned( $unit, $row, $actor ) ) {
						$visible[] = array(
							'id'         => $row['id'],
							'label'      => $row['label'],
							'status'     => $row['status'],
							'vehicle_id' => $row['vehicle_id'],
						);
					}
				}
				$result = array(
					'jobs'      => $visible,
					'services'  => array(),
					'resources' => array(),
					'bookings'  => array(),
					'requests'  => array(),
					'files'     => array(),
					'readings'  => array(),
					'estimate'  => null,
				);
				if ( $actor->tqh_can( 'tqh_manage_work_orders' ) ) {
					$result['services']  = $unit->tqh_find_records(
						'service',
						array(
							'status'   => 'active',
							'archived' => 0,
						),
						100
					);
					$result['resources'] = $unit->tqh_find_records(
						'resource',
						array(
							'status'   => 'active',
							'archived' => 0,
							'code'     => 'staff',
						),
						100
					);
					$result['bookings']  = $unit->tqh_find_records(
						'booking',
						array(
							'archived' => 0,
							'status'   => array( 'scheduled', 'in_progress' ),
							'order_by' => 'id',
							'order'    => 'DESC',
						),
						100
					);
					$result['requests']  = $unit->tqh_find_records(
						'assessment_request',
						array(
							'archived' => 0,
							'status'   => array( 'requested', 'scheduled' ),
							'order_by' => 'id',
							'order'    => 'DESC',
						),
						100
					);
				}
				if ( $job ) {
					TQH_Work_Orders::tqh_access( $unit, $job['id'], $actor, true );
					$result['files']    = $unit->tqh_find_records(
						'private_file',
						array(
							'customer_id' => $job['customer_id'],
							'vehicle_id'  => $job['vehicle_id'],
							'status'      => 'active',
							'archived'    => 0,
							'code'        => array( 'diagnostic', 'vehicle_photo' ),
						),
						100
					);
					$result['readings'] = $unit->tqh_find_records(
						'vehicle_reading',
						array(
							'vehicle_id' => $job['vehicle_id'],
							'status'     => 'recorded',
							'archived'   => 0,
							'order_by'   => 'start_at',
							'order'      => 'DESC',
						),
						100
					);
					if ( 0 < $job['data']['estimate_id'] ) {
						$root               = $unit->tqh_get_record( 'estimate', $job['data']['estimate_id'] );
						$result['estimate'] = null === $root ? null : $unit->tqh_get_record( 'estimate_revision', $root['data']['current_revision_id'] );
					}
				}
				return $result;
			}
		);
	}

	/**
	 * Renders safe source choices using actual record revisions.
	 *
	 * @since 1.0.0
	 * @param array  $rows Actual records.
	 * @param string $name Native control name.
	 * @param array  $selected Selected actual IDs.
	 * @param bool   $multiple Whether multiple selections are allowed.
	 */
	private static function tqh_select( array $rows, string $name, array $selected = array(), bool $multiple = false ): void {
		echo '<select name="' . esc_attr( $name ) . '"' . ( $multiple ? ' multiple size="5"' : '' ) . '>';
		foreach ( $rows as $row ) {
			echo '<option value="' . esc_attr( $row['id'] . ':' . $row['revision'] ) . '"' . selected( in_array( $row['id'], $selected, true ), true, false ) . '>' . esc_html( '#' . $row['id'] . ' ' . $row['label'] ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Renders useful labor and part controls with separate charges and internal costs.
	 *
	 * @since 1.0.0
	 * @param array  $lines Current normalized scope.
	 * @param array  $services Actual allowed service snapshots.
	 * @param int    $exponent Actual inherited currency precision.
	 * @param string $group Native line group.
	 */
	private static function tqh_lines( array $lines, array $services, int $exponent, string $group = 'lines' ): void {
		echo '<div data-tqh-workorder-repeater><div data-tqh-workorder-rows>';
		$lines[] = array(
			'id'                => 'line-' . ( count( $lines ) + 1 ),
			'kind'              => 'labor',
			'label'             => '',
			'service_id'        => $services[0]['id'] ?? 0,
			'service_revision'  => $services[0]['revision'] ?? 0,
			'quantity_milli'    => 1000,
			'seconds'           => 3600,
			'charge_rate_minor' => 0,
			'cost_rate_minor'   => 0,
			'tax_mode'          => 'exclusive',
			'taxes'             => array(),
		);
		foreach ( $lines as $index => $line ) {
			$name = 'tqh_workorder[' . $group . '][' . $index . ']';
			echo '<fieldset data-tqh-workorder-row><legend>' . esc_html__( 'Labor or part', 'torqueharbor' ) . ' ' . esc_html( (string) ( $index + 1 ) ) . '</legend><label><input type="checkbox" name="' . esc_attr( $name . '[include]' ) . '" value="1"' . checked( '' !== $line['label'], true, false ) . '> ' . esc_html__( 'Include this line', 'torqueharbor' ) . '</label> ';
			self::tqh_field( __( 'Line reference', 'torqueharbor' ), $name . '[id]', $line['id'] );
			echo '<label>' . esc_html__( 'Type', 'torqueharbor' ) . ' <select name="' . esc_attr( $name . '[kind]' ) . '"><option value="labor"' . selected( $line['kind'], 'labor', false ) . '>' . esc_html__( 'Labor', 'torqueharbor' ) . '</option><option value="part"' . selected( $line['kind'], 'part', false ) . '>' . esc_html__( 'Part', 'torqueharbor' ) . '</option></select></label> ';
			self::tqh_field( __( 'Description', 'torqueharbor' ), $name . '[label]', $line['label'] );
			echo '<label>' . esc_html__( 'Service', 'torqueharbor' ) . ' ';
			self::tqh_select( $services, $name . '[service]', array( $line['service_id'] ) );
			echo '</label><p>';
			self::tqh_field( __( 'Part quantity', 'torqueharbor' ), $name . '[quantity]', TQH_Money::tqh_to_decimal( $line['quantity_milli'], 3 ) );
			self::tqh_field( __( 'Labor time (minutes)', 'torqueharbor' ), $name . '[minutes]', (string) intdiv( $line['seconds'], 60 ), 'number' );
			self::tqh_field( __( 'Additional seconds (0–59)', 'torqueharbor' ), $name . '[seconds_remainder]', (string) ( $line['seconds'] % 60 ), 'number' );
			self::tqh_field( __( 'Customer rate per hour or unit', 'torqueharbor' ), $name . '[charge_rate]', TQH_Money::tqh_to_decimal( $line['charge_rate_minor'], $exponent ) );
			self::tqh_field( __( 'Internal cost per hour or unit', 'torqueharbor' ), $name . '[cost_rate]', TQH_Money::tqh_to_decimal( $line['cost_rate_minor'], $exponent ) );
			echo '</p><p>';
			echo '</p><div data-tqh-workorder-repeater data-tqh-workorder-level="1"><div data-tqh-workorder-rows>';
			$taxes   = $line['taxes'];
			$taxes[] = array(
				'code'     => '',
				'label'    => '',
				'rate_bps' => 0,
			);
			foreach ( $taxes as $tax_index => $tax ) {
				$tax_name = $name . '[taxes][' . $tax_index . ']';
				echo '<div data-tqh-workorder-row><label><input type="checkbox" name="' . esc_attr( $tax_name . '[include]' ) . '" value="1"' . checked( '' !== $tax['code'], true, false ) . '> ' . esc_html__( 'Apply this tax', 'torqueharbor' ) . '</label> ';
				self::tqh_field( __( 'Tax code', 'torqueharbor' ), $tax_name . '[code]', $tax['code'] );
				self::tqh_field( __( 'Tax label', 'torqueharbor' ), $tax_name . '[label]', $tax['label'] );
				self::tqh_field( __( 'Tax rate (%)', 'torqueharbor' ), $tax_name . '[rate]', TQH_Money::tqh_to_decimal( $tax['rate_bps'], 2 ) );
				echo '</div>';
			}
			echo '</div><button type="button" class="button" data-tqh-workorder-add>' . esc_html__( 'Add tax', 'torqueharbor' ) . '</button></div><p>';
			echo '<label>' . esc_html__( 'Tax treatment', 'torqueharbor' ) . ' <select name="' . esc_attr( $name . '[tax_mode]' ) . '"><option value="exclusive"' . selected( $line['tax_mode'], 'exclusive', false ) . '>' . esc_html__( 'Added to rate', 'torqueharbor' ) . '</option><option value="inclusive"' . selected( $line['tax_mode'], 'inclusive', false ) . '>' . esc_html__( 'Included in rate', 'torqueharbor' ) . '</option></select></label></p></fieldset>';
		}
		echo '</div><button type="button" class="button" data-tqh-workorder-add>' . esc_html__( 'Add labor or part', 'torqueharbor' ) . '</button></div>';
	}

	/**
	 * Renders actual checklist definitions and retained completion flags.
	 *
	 * @since 1.0.0
	 * @param array $items Actual checklist.
	 * @param bool  $definitions Whether manager definitions can change.
	 */
	private static function tqh_checklist( array $items, bool $definitions ): void {
		echo '<h4>' . esc_html__( 'Checklist', 'torqueharbor' ) . '</h4><div data-tqh-workorder-repeater><div data-tqh-workorder-rows>';
		if ( $definitions ) {
			$items[] = array(
				'id'       => 'check-' . ( count( $items ) + 1 ),
				'label'    => '',
				'required' => true,
				'done'     => false,
			);
		}
		foreach ( $items as $index => $item ) {
			$name = 'tqh_workorder[checklist][' . $index . ']';
			echo '<div data-tqh-workorder-row><input type="hidden" name="' . esc_attr( $name . '[id]' ) . '" value="' . esc_attr( $item['id'] ) . '">';
			self::tqh_field( __( 'Check', 'torqueharbor' ), $name . '[label]', $item['label'], $definitions ? 'text' : 'hidden' );
			if ( ! $definitions ) {
				echo esc_html( $item['label'] ) . ' ';
			}
			echo '<label><input type="checkbox" name="' . esc_attr( $name . '[required]' ) . '" value="1"' . checked( $item['required'], true, false ) . ( $definitions ? '' : ' disabled' ) . '> ' . esc_html__( 'Required', 'torqueharbor' ) . '</label> <label><input type="checkbox" name="' . esc_attr( $name . '[done]' ) . '" value="1"' . checked( $item['done'], true, false ) . '> ' . esc_html__( 'Completed', 'torqueharbor' ) . '</label>';
			if ( ! $definitions && $item['required'] ) {
				echo '<input type="hidden" name="' . esc_attr( $name . '[required]' ) . '" value="1">';
			}
			echo '</div>';
		}
		echo '</div>';
		if ( $definitions ) {
			echo '<button type="button" class="button" data-tqh-workorder-add>' . esc_html__( 'Add check', 'torqueharbor' ) . '</button>';
		}
		echo '</div>';
	}

	/**
	 * Renders the actual immutable completion report with customer-safe projections.
	 *
	 * @since 1.0.0
	 * @param array $report Actual scoped report projection.
	 */
	public static function tqh_report( array $report ): void {
		echo '<article class="tqh-workorder-report"><h3>' . esc_html__( 'Completion report', 'torqueharbor' ) . ' #' . esc_html( (string) $report['id'] ) . '</h3><p>' . esc_html( $report['data']['completed_at'] . ' UTC' ) . '</p><p>' . nl2br( esc_html( $report['data']['report'] ) ) . '</p><h4>' . esc_html__( 'Diagnosis and performed work', 'torqueharbor' ) . '</h4><p>' . nl2br( esc_html( $report['data']['diagnosis'] ) ) . '</p>';
		foreach ( $report['data']['actual']['lines'] as $line ) {
			echo '<p>' . esc_html( $line['label'] . ' — ' . $line['kind'] . ( 'labor' === $line['kind'] ? ' ' . $line['seconds'] . ' s' : ' ' . TQH_Money::tqh_to_decimal( $line['quantity_milli'], 3 ) ) ) . '</p>';
		}
		echo '<h4>' . esc_html__( 'Replaced parts and warranty', 'torqueharbor' ) . '</h4>';
		foreach ( $report['data']['replaced_parts'] as $part ) {
			echo '<p>' . esc_html( $part['removed'] . ' → ' . $part['installed'] . ' ' . $part['serial'] ) . '<br>' . nl2br( esc_html( $part['warranty_terms'] ) ) . '</p>';
		}
		echo '<p>' . nl2br( esc_html( $report['data']['warranty_terms'] ) ) . '</p><ul>';
		foreach ( $report['data']['checklist'] as $item ) {
			echo '<li>' . esc_html( $item['label'] ) . ' — ' . esc_html( $item['done'] ? __( 'Completed', 'torqueharbor' ) : __( 'Not completed', 'torqueharbor' ) ) . '</li>';
		}
		echo '</ul></article>';
	}

	/**
	 * Presents the native manager and assigned-technician workflow.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual installation services.
	 * @param string     $screen Actual shared shell screen.
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		$actor = TQH_Actor::tqh_current_user();
		if ( 'work_orders' !== $screen || ! TQH_Work_Orders::tqh_authorize_staff( array(), $actor ) ) {
			return;
		}
		$selected_id = 0;
		if ( isset( $_POST['tqh_workorder'] ) ) {
			check_admin_referer( 'tqh_workorder_save', 'tqh_workorder_nonce' );
			$raw    = map_deep( wp_unslash( $_POST['tqh_workorder'] ), 'sanitize_textarea_field' );
			$result = is_array( $raw ) ? TQH_Work_Order_Forms::tqh_submit( $plugin, $raw, $actor ) : new WP_Error( 'tqh_work_order_form', __( 'Submit a valid work-order form.', 'torqueharbor' ) );
			echo '<div role="status" class="notice ' . ( $result instanceof WP_Error ? 'notice-error' : 'notice-success' ) . '"><p>' . esc_html( $result instanceof WP_Error ? $result->get_error_message() : __( 'The work-order action was saved.', 'torqueharbor' ) ) . '</p></div>';
			if ( ! $result instanceof WP_Error ) {
				$selected_id = $result['job']['id'] ?? $result['id'] ?? 0;
			} elseif ( is_array( $raw ) && isset( $raw['id'] ) && is_string( $raw['id'] ) && ctype_digit( $raw['id'] ) ) {
				$selected_id = (int) $raw['id'];
			}
		}
		$job_control = isset( $_GET['tqh_job'] ) && is_string( $_GET['tqh_job'] ) ? sanitize_text_field( wp_unslash( $_GET['tqh_job'] ) ) : '';
		if ( 0 === $selected_id && ctype_digit( $job_control ) ) {
			$selected_id = (int) $job_control;
		}
		$event_offset = filter_input( INPUT_GET, 'tqh_event_offset', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		$detail       = 0 < $selected_id ? TQH_Work_Orders::tqh_get( $selected_id, $actor, is_int( $event_offset ) ? $event_offset : 0 ) : array( 'job' => array() );
		if ( $detail instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $detail->get_error_message() ) . '</p>';
			return;
		}
		$job     = $detail['job'];
		$choices = self::tqh_choices( $actor, $job );
		if ( $choices instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $choices->get_error_message() ) . '</p>';
			return;
		}
		echo '<section class="tqh-workorders"><h2>' . esc_html__( 'Work orders', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Track diagnosis, authorized repairs, labor, parts and actual completion. Booking occupancy and payments have their own explicit actions.', 'torqueharbor' ) . '</p><ul>';
		foreach ( $choices['jobs'] as $row ) {
			$url = add_query_arg(
				array(
					'page'    => 'torqueharbor-work-orders',
					'tqh_job' => $row['id'],
				),
				admin_url( 'admin.php' )
			);
			echo '<li><a href="' . esc_url( $url ) . '">#' . esc_html( (string) $row['id'] . ' ' . $row['label'] ) . '</a> — ' . esc_html( $row['status'] ) . '</li>';
		}
		echo '</ul>';
		if ( $actor->tqh_can( 'tqh_manage_work_orders' ) ) {
			foreach ( array(
				'booking'            => $choices['bookings'],
				'assessment_request' => $choices['requests'],
			) as $type => $rows ) {
				if ( ! $rows ) {
					continue;
				}
				echo '<details><summary>' . esc_html( 'booking' === $type ? __( 'Create from an appointment', 'torqueharbor' ) : __( 'Create from an assessment request', 'torqueharbor' ) ) . '</summary>';
				self::tqh_form( 'create' );
				echo '<input type="hidden" name="tqh_workorder[source_type]" value="' . esc_attr( $type ) . '"><label>' . esc_html__( 'Actual source', 'torqueharbor' ) . ' ';
				self::tqh_select( $rows, 'tqh_workorder[source]' );
				echo '</label> ';
				self::tqh_end( __( 'Create work order', 'torqueharbor' ) );
				echo '</details>';
			}
		}
		if ( $job ) {
			self::tqh_detail( $job, $detail, $choices, $actor );
		}
		echo '</section>';
	}

	/**
	 * Renders real bounded history paging without exposing generic record access.
	 *
	 * @since 1.0.0
	 * @param array  $page Actual authorized page.
	 * @param int    $job_id Actual current job.
	 * @param string $parameter Owned query parameter.
	 */
	private static function tqh_pager( array $page, int $job_id, string $parameter ): void {
		echo '<li>';
		foreach ( array(
			-1 => __( 'Newer entries', 'torqueharbor' ),
			1  => __( 'Older entries', 'torqueharbor' ),
		) as $direction => $label ) {
			$offset = $page['offset'] + $direction * $page['limit'];
			if ( 0 <= $offset && $offset < $page['total'] ) {
				$url = add_query_arg(
					array(
						'page'     => 'torqueharbor-work-orders',
						'tqh_job'  => $job_id,
						$parameter => $offset,
					),
					admin_url( 'admin.php' )
				);
				echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
			}
		}
		echo '</li>';
	}

	/**
	 * Presents exact current job forms and preserved actual reports.
	 *
	 * @since 1.0.0
	 * @param array     $job Actual job.
	 * @param array     $detail Scoped detail.
	 * @param array     $choices Actual native choices.
	 * @param TQH_Actor $actor Captured staff identity.
	 */
	private static function tqh_detail( array $job, array $detail, array $choices, TQH_Actor $actor ): void {
		echo '<h3>#' . esc_html( (string) $job['id'] . ' ' . $job['label'] ) . '</h3><p>' . esc_html( $job['status'] . ' — ' . $job['currency'] ) . '</p>';
		$exponent = TQH_Pricing::tqh_currency_exponent( $job['currency'] );
		if ( $exponent instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $exponent->get_error_message() ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'Estimated charges / actual charges:', 'torqueharbor' ) . ' ' . esc_html( TQH_Money::tqh_to_decimal( $job['data']['planned']['pricing']['gross_minor'], $exponent ) . ' / ' . TQH_Money::tqh_to_decimal( $job['data']['actual']['pricing']['gross_minor'], $exponent ) ) . '</p><p>' . esc_html__( 'Estimated internal cost / actual internal cost:', 'torqueharbor' ) . ' ' . esc_html( TQH_Money::tqh_to_decimal( $job['data']['planned']['cost_minor'], $exponent ) . ' / ' . TQH_Money::tqh_to_decimal( $job['data']['actual']['cost_minor'], $exponent ) ) . '</p>';
		foreach ( $detail['reports'] as $report ) {
			self::tqh_report( $report );
		}
		if ( isset( $detail['events'] ) ) {
			echo '<details><summary>' . esc_html__( 'Repair status and change history', 'torqueharbor' ) . '</summary><ul>';
			self::tqh_pager( $detail['events'], $job['id'], 'tqh_event_offset' );
			foreach ( $detail['events']['items'] as $event ) {
				echo '<li>' . esc_html( $event['start_at'] . ' UTC — ' . $event['code'] . ' — #' . $event['data']['job_revision'] . ' ' . ( $event['data']['details']['reason'] ?? '' ) ) . '</li>';
			}
			echo '</ul></details>';
		}
		$history_offset = filter_input( INPUT_GET, 'tqh_estimate_offset', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		$history        = TQH_Estimates::tqh_history( $job['id'], $actor, is_int( $history_offset ) ? $history_offset : 0 );
		if ( ! $history instanceof WP_Error && $history['items'] ) {
			echo '<details><summary>' . esc_html__( 'Retained estimates and decisions', 'torqueharbor' ) . '</summary><ul>';
			self::tqh_pager( $history, $job['id'], 'tqh_estimate_offset' );
			foreach ( $history['items'] as $proposal ) {
				echo '<li>#' . esc_html( (string) $proposal['id'] . ' — ' . $proposal['status'] . ' — ' . $proposal['data']['issued_at'] ) . '<ul>';
				foreach ( $proposal['decisions'] as $decision ) {
					echo '<li>' . esc_html( $decision['start_at'] . ' UTC — ' . $decision['status'] . ' — ' . $decision['data']['note'] ) . '</li>';
				}
				echo '</ul></li>';
			}
			echo '</ul></details>';
		}
		if ( in_array( $job['status'], array( 'completed', 'canceled' ), true ) ) {
			return;
		}
		if ( $actor->tqh_can( 'tqh_manage_work_orders' ) ) {
			echo '<details><summary>' . esc_html__( 'Repair plan and technician assignments', 'torqueharbor' ) . '</summary>';
			self::tqh_form( 'plan', $job );
			self::tqh_area( __( 'Diagnosis', 'torqueharbor' ), 'tqh_workorder[diagnosis]', $job['data']['diagnosis'] );
			echo '<label>' . esc_html__( 'Planned services', 'torqueharbor' ) . ' ';
			self::tqh_select(
				array_values(
					array_filter(
						$choices['services'],
						static function ( array $row ): bool {
							return 'rental' !== $row['data']['mode'];
						}
					)
				),
				'tqh_workorder[services][]',
				array_column( $job['data']['services'], 'id' ),
				true
			);
			echo '</label> <label>' . esc_html__( 'Assigned technicians', 'torqueharbor' ) . ' <select name="tqh_workorder[technicians][]" multiple size="5">';
			foreach ( $choices['resources'] as $resource ) {
				echo '<option value="' . esc_attr( (string) $resource['id'] ) . '"' . selected( in_array( $resource['id'], $job['data']['technician_resource_ids'], true ), true, false ) . '>' . esc_html( $resource['label'] ) . '</option>';
			}
			echo '</select></label>';
			self::tqh_lines( $job['data']['planned']['lines'], $choices['services'], $exponent );
			self::tqh_checklist( $job['data']['checklist'], true );
			self::tqh_end( __( 'Save repair plan', 'torqueharbor' ) );
			echo '</details>';
			if ( 0 === $job['data']['booking_id'] ) {
				echo '<details><summary>' . esc_html__( 'Link the actual scheduled assessment appointment', 'torqueharbor' ) . '</summary>';
				self::tqh_form( 'link', $job );
				self::tqh_select( $choices['bookings'], 'tqh_workorder[booking]' );
				self::tqh_end( __( 'Link appointment', 'torqueharbor' ) );
				echo '</details>';
			}
			echo '<details><summary>' . esc_html__( 'Issue revised repair estimate', 'torqueharbor' ) . '</summary>';
			self::tqh_form( 'issue', $job );
			self::tqh_field( __( 'Agreement revision', 'torqueharbor' ), 'tqh_workorder[agreement_revision]', '1', 'number' );
			self::tqh_area( __( 'Customer repair agreement', 'torqueharbor' ), 'tqh_workorder[agreement_text]' );
			foreach ( $detail['evidence'] as $evidence ) {
				echo '<label><input type="checkbox" name="tqh_workorder[evidence_ids][]" value="' . esc_attr( (string) $evidence['id'] ) . '"> ' . esc_html( $evidence['label'] . ' ' . $evidence['data']['stage'] ) . '</label> ';
			}
			self::tqh_end( __( 'Issue exact current estimate', 'torqueharbor' ) );
			echo '</details>';
		}
		self::tqh_estimate( $choices['estimate'], $job, $actor );
		echo '<details><summary>' . esc_html__( 'Actual labor, parts and inspection', 'torqueharbor' ) . '</summary>';
		self::tqh_form( 'progress', $job );
		self::tqh_area( __( 'Diagnosis and inspection', 'torqueharbor' ), 'tqh_workorder[diagnosis]', $job['data']['diagnosis'] );
		self::tqh_area( __( 'Internal staff notes', 'torqueharbor' ), 'tqh_workorder[staff_notes]', $job['data']['staff_notes'] );
		self::tqh_lines( $job['data']['actual']['lines'], $job['data']['services'], $exponent );
		self::tqh_checklist( $job['data']['checklist'], false );
		echo '<h4>' . esc_html__( 'Replaced parts', 'torqueharbor' ) . '</h4><div data-tqh-workorder-repeater><div data-tqh-workorder-rows>';
		$parts   = $job['data']['replaced_parts'];
		$parts[] = array(
			'line_id'        => '',
			'removed'        => '',
			'installed'      => '',
			'serial'         => '',
			'warranty_terms' => '',
		);
		foreach ( $parts as $index => $part ) {
			echo '<div data-tqh-workorder-row>';
			foreach ( array(
				'line_id'        => __( 'Actual part line reference', 'torqueharbor' ),
				'removed'        => __( 'Removed part', 'torqueharbor' ),
				'installed'      => __( 'Installed part', 'torqueharbor' ),
				'serial'         => __( 'Serial or batch', 'torqueharbor' ),
				'warranty_terms' => __( 'Part warranty terms', 'torqueharbor' ),
			) as $key => $label ) {
				self::tqh_field( $label, 'tqh_workorder[replaced_parts][' . $index . '][' . $key . ']', $part[ $key ] );
			}
			echo '</div>';
		}
		echo '</div><button type="button" class="button" data-tqh-workorder-add>' . esc_html__( 'Add replaced part', 'torqueharbor' ) . '</button></div>';
		self::tqh_area( __( 'Repair warranty terms', 'torqueharbor' ), 'tqh_workorder[warranty_terms]', $job['data']['warranty_terms'] );
		self::tqh_end( __( 'Save actual work', 'torqueharbor' ) );
		echo '</details><details><summary>' . esc_html__( 'Before and after evidence', 'torqueharbor' ) . '</summary><ul>';
		foreach ( $detail['evidence'] as $evidence ) {
			echo '<li>' . esc_html( $evidence['data']['stage'] . ' — ' . $evidence['label'] ) . ' <a href="' . esc_url( TQH_Private_Files::tqh_download_url( $evidence['data']['file_id'] ) ) . '">' . esc_html__( 'Open protected evidence', 'torqueharbor' ) . '</a></li>';
		}
		echo '</ul>';
		echo '<div data-tqh-workorder-upload-root data-tqh-customer="' . esc_attr( (string) $job['customer_id'] ) . '" data-tqh-vehicle="' . esc_attr( (string) $job['vehicle_id'] ) . '" data-tqh-job="' . esc_attr( (string) $job['id'] ) . '" data-tqh-upload-url="' . esc_url( rest_url( 'torqueharbor/v1/private-files' ) ) . '" data-tqh-nonce="' . esc_attr( wp_create_nonce( 'wp_rest' ) ) . '" data-tqh-upload-error="' . esc_attr__( 'Choose a PDF, JPEG, PNG or WebP file up to 4 MB. The upload must belong to this actual job.', 'torqueharbor' ) . '" data-tqh-uploaded="' . esc_attr__( 'The protected file was saved. Attach it to the appropriate before or after stage.', 'torqueharbor' ) . '"><label>' . esc_html__( 'Evidence purpose', 'torqueharbor' ) . ' <select data-tqh-workorder-purpose><option value="diagnostic">' . esc_html__( 'Diagnostic evidence', 'torqueharbor' ) . '</option><option value="vehicle_photo">' . esc_html__( 'Vehicle photo', 'torqueharbor' ) . '</option></select></label> <label>' . esc_html__( 'Upload protected job evidence', 'torqueharbor' ) . ' <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" data-tqh-workorder-upload></label><p role="status"></p></div>';
		self::tqh_form( 'evidence', $job );
		echo '<label>' . esc_html__( 'Existing protected diagnostic/photo file', 'torqueharbor' ) . ' ';
		self::tqh_select( $choices['files'], 'tqh_workorder[file]' );
		echo '</label> <label>' . esc_html__( 'Stage', 'torqueharbor' ) . ' <select name="tqh_workorder[stage]"><option value="before">' . esc_html__( 'Before', 'torqueharbor' ) . '</option><option value="after">' . esc_html__( 'After', 'torqueharbor' ) . '</option></select></label> ';
		self::tqh_field( __( 'Caption', 'torqueharbor' ), 'tqh_workorder[caption]' );
		self::tqh_end( __( 'Attach protected evidence', 'torqueharbor' ) );
		echo '</details><details><summary>' . esc_html__( 'Change repair status', 'torqueharbor' ) . '</summary>';
		self::tqh_form( 'transition', $job );
		echo '<label>' . esc_html__( 'Next repair status', 'torqueharbor' ) . ' <select name="tqh_workorder[status]">';
		foreach ( array(
			'diagnosing'        => __( 'Diagnosing', 'torqueharbor' ),
			'awaiting_approval' => __( 'Awaiting approval', 'torqueharbor' ),
			'authorized'        => __( 'Authorized', 'torqueharbor' ),
			'in_progress'       => __( 'In progress', 'torqueharbor' ),
			'waiting_parts'     => __( 'Waiting for parts', 'torqueharbor' ),
			'quality_check'     => __( 'Quality check', 'torqueharbor' ),
			'ready'             => __( 'Ready', 'torqueharbor' ),
			'canceled'          => __( 'Canceled', 'torqueharbor' ),
		) as $value => $label ) {
			if ( ! in_array( $value, TQH_Work_Orders::tqh_next_statuses( $job['status'] ), true ) || ( 'canceled' === $value && ! $actor->tqh_can( 'tqh_manage_work_orders' ) ) ) {
				continue; }
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label> ';
		self::tqh_field( __( 'Reason', 'torqueharbor' ), 'tqh_workorder[reason]' );
		self::tqh_end( __( 'Apply status transition', 'torqueharbor' ) );
		echo '</details>';
		if ( 'ready' === $job['status'] ) {
			echo '<details><summary>' . esc_html__( 'Complete actual performed services', 'torqueharbor' ) . '</summary>';
			self::tqh_form( 'complete', $job );
			foreach ( $job['data']['services'] as $service ) {
				echo '<label><input type="checkbox" name="tqh_workorder[performed_service_ids][]" value="' . esc_attr( (string) $service['id'] ) . '"> ' . esc_html( $service['label'] ) . '</label> ';
			}
			foreach ( array(
				'odometer'     => 'odometer_reading_id',
				'engine_hours' => 'engine_hours_reading_id',
			) as $kind => $name ) {
				echo '<p><label>' . esc_html( 'odometer' === $kind ? __( 'Actual odometer reading at completion', 'torqueharbor' ) : __( 'Actual engine-hour reading at completion', 'torqueharbor' ) ) . ' <select name="tqh_workorder[' . esc_attr( $name ) . ']"><option value="0">' . esc_html__( 'Not recorded', 'torqueharbor' ) . '</option>';
				foreach ( $choices['readings'] as $reading ) {
					if ( $reading['code'] === $kind ) {
						echo '<option value="' . esc_attr( (string) $reading['id'] ) . '">' . esc_html( $reading['start_at'] . ' — ' . TQH_Money::tqh_to_decimal( $reading['quantity'], 3 ) . ' ' . $reading['data']['unit'] ) . '</option>';
					}
				}
				echo '</select></label></p>';
			}
			self::tqh_area( __( 'Completion report', 'torqueharbor' ), 'tqh_workorder[report]' );
			self::tqh_end( __( 'Complete and retain service history', 'torqueharbor' ) );
			echo '</details>';
		}
	}

	/**
	 * Presents the exact current proposed estimate and permitted staff decision.
	 *
	 * @since 1.0.0
	 * @param array|null $revision Actual current estimate revision.
	 * @param array      $job Actual current job.
	 * @param TQH_Actor  $actor Captured identity.
	 */
	private static function tqh_estimate( ?array $revision, array $job, TQH_Actor $actor ): void {
		if ( null === $revision ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Current repair estimate', 'torqueharbor' ) . ' #' . esc_html( (string) $revision['id'] ) . '</h4><p>' . esc_html( $revision['status'] ) . '</p><p>' . nl2br( esc_html( $revision['data']['agreement_text'] ) ) . '</p><p>' . esc_html__( 'Estimate approval authorizes this exact repair scope. Apply approved charges and issue the proposal PDF using the financial account controls.', 'torqueharbor' ) . '</p>';
		$exponent = TQH_Pricing::tqh_currency_exponent( $revision['currency'] );
		if ( ! $exponent instanceof WP_Error ) {
			echo '<table class="widefat"><caption>' . esc_html__( 'Immutable additional repair scope', 'torqueharbor' ) . '</caption><thead><tr><th>' . esc_html__( 'Item', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Net', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Tax', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Total', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $revision['data']['pricing']['lines'] as $line ) {
				echo '<tr><td>' . esc_html( $line['label'] ) . '</td>';
				foreach ( array( 'net_minor', 'tax_minor', 'gross_minor' ) as $field ) {
					echo '<td>' . esc_html( $revision['currency'] . ' ' . TQH_Money::tqh_to_decimal( $line[ $field ], $exponent ) ) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table><p>' . esc_html__( 'Additional repair total:', 'torqueharbor' ) . ' ' . esc_html( $revision['currency'] . ' ' . TQH_Money::tqh_to_decimal( $revision['amount_minor'], $exponent ) ) . '</p>';
		}
		echo '<p><a href="' . esc_url(
			add_query_arg(
				array(
					'page'        => 'torqueharbor-work-orders',
					'tqh_job'     => $job['id'],
					'tqh_account' => $job['data']['financial_account_id'],
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html__( 'Open the actual financial account and proposal documents', 'torqueharbor' ) . '</a></p>';
		if ( 'issued' !== $revision['status'] || ! $actor->tqh_can( 'tqh_manage_work_orders' ) ) {
			return;
		}
		self::tqh_form( 'decide', $job );
		foreach ( array(
			'estimate_revision_id' => $revision['id'],
			'estimate_revision'    => $revision['revision'],
			'agreement_revision'   => $revision['data']['agreement_revision'],
		) as $key => $value ) {
			echo '<input type="hidden" name="tqh_workorder[' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '">';
		}
		echo '<label>' . esc_html__( 'Permitted staff decision', 'torqueharbor' ) . ' <select name="tqh_workorder[decision]"><option value="approved">' . esc_html__( 'Approve', 'torqueharbor' ) . '</option><option value="rejected">' . esc_html__( 'Reject', 'torqueharbor' ) . '</option></select></label> <label><input type="checkbox" name="tqh_workorder[accepted]" value="1"> ' . esc_html__( 'I authorize the exact itemized scope and agreement shown.', 'torqueharbor' ) . '</label>';
		self::tqh_area( __( 'Decision note', 'torqueharbor' ), 'tqh_workorder[note]' );
		self::tqh_end( __( 'Record exact estimate decision', 'torqueharbor' ) );
	}
}
