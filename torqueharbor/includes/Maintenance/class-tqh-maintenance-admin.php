<?php
/**
 * Native maintenance configuration and current facts on the selected vehicle.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps native vehicle controls on the existing guarded maintenance commands.
 *
 * @since 1.0.0
 */
final class TQH_Maintenance_Admin {
	/**
	 * Actual installation services.
	 *
	 * @var TQH_Plugin
	 */
	private TQH_Plugin $tqh_plugin;

	/**
	 * Original refused form scalars, including its durable identity.
	 *
	 * @var array<string,string>
	 */
	private array $tqh_submitted = array();

	/**
	 * Safe current error message.
	 *
	 * @var string
	 */
	private string $tqh_error = '';

	/**
	 * Current response's successfully saved schedule selection.
	 *
	 * @var int
	 */
	private int $tqh_saved_id = 0;

	/**
	 * Whether an actual command succeeded in this response.
	 *
	 * @var bool
	 */
	private bool $tqh_saved = false;

	/**
	 * Captures the real installation without replacing its singleton.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Current installation services.
	 */
	private function __construct( TQH_Plugin $plugin ) {
		$this->tqh_plugin = $plugin;
	}

	/**
	 * Attaches a section after the existing selected vehicle editor.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual installation services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		$controller = new self( $plugin );
		add_action( 'admin_init', array( $controller, 'tqh_post' ), 12 );
		add_action( 'tqh_admin_render_vehicles', array( $controller, 'tqh_render' ), 20, 2 );
	}

	/**
	 * Reads only a bounded original native scalar.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed field name.
	 * @param int    $source Optional. Native source. Default INPUT_GET.
	 * @param string $fallback Optional. Missing value. Default empty.
	 * @return string Original scalar for strict parsing or escaped redisplay.
	 */
	private function tqh_input( string $name, int $source = INPUT_GET, string $fallback = '' ): string {
		$value = filter_input( $source, $name, FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		if ( null === $value ) {
			return $fallback;
		}
		TQH_Data::tqh_require( is_string( $value ) && 4096 >= strlen( $value ) );
		return $value;
	}

	/**
	 * Builds the existing vehicle destination with an owned section anchor.
	 *
	 * @since 1.0.0
	 * @param int   $vehicle_id Actual vehicle.
	 * @param array $args Optional. Owned query arguments. Default empty.
	 * @return string Native WordPress admin destination.
	 */
	private function tqh_url( int $vehicle_id, array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'     => 'torqueharbor-vehicles',
					'tqh_edit' => $vehicle_id,
				),
				$args
			),
			admin_url( 'admin.php' )
		) . '#tqh-vehicle-maintenance';
	}

	/**
	 * Reads all matching scoped rows through stable storage pages.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual read boundary.
	 * @param string           $type Fixed caller-owned record type.
	 * @param array            $filters Selected vehicle or resource filters.
	 * @return array Complete matching rows.
	 */
	private function tqh_rows( TQH_Unit_Of_Work $unit, string $type, array $filters ): array {
		$result = array();
		$offset = 0;
		do {
			$rows    = $unit->tqh_find_records(
				$type,
				$filters + array(
					'order_by' => 'id',
					'order'    => 'ASC',
				),
				100,
				$offset
			);
			$result  = array_merge( $result, $rows );
			$count   = count( $rows );
			$offset += $count;
		} while ( 100 === $count );
		return $result;
	}

	/**
	 * Checks actual vehicle authority and reads current related facts without writes.
	 *
	 * @since 1.0.0
	 * @param int $vehicle_id Actual selected vehicle.
	 * @param int $schedule_id Optional. Schedule selection. Default zero.
	 * @param int $service_id Optional. New schedule service. Default zero.
	 * @return array|WP_Error Authorized current context or refusal.
	 */
	private function tqh_context( int $vehicle_id, int $schedule_id = 0, int $service_id = 0 ): array|WP_Error {
		$actor = TQH_Actor::tqh_current_user();
		return $this->tqh_plugin->tqh_records()->tqh_snapshot(
			function ( TQH_Unit_Of_Work $unit ) use ( $vehicle_id, $schedule_id, $service_id, $actor ): array {
				TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_vehicles' ) );
				$vehicle = TQH_Maintenance::tqh_vehicle( $unit, $vehicle_id );
				TQH_Maintenance::tqh_assert_owner( $unit, $vehicle, $actor );
				$schedule = 0 < $schedule_id ? $unit->tqh_get_record( 'maintenance_schedule', $schedule_id ) : null;
				TQH_Data::tqh_require( 0 === $schedule_id || ( null !== $schedule && $vehicle_id === $schedule['vehicle_id'] ) );
				$service_id = null === $schedule ? $service_id : $schedule['data']['service_id'];
				$now        = gmdate( 'Y-m-d H:i:s' );
				$holds      = $this->tqh_rows(
					$unit,
					'rental_block',
					array(
						'vehicle_id' => $vehicle_id,
						'archived'   => 0,
						'status'     => 'active',
					)
				);
				foreach ( $this->tqh_rows(
					$unit,
					'resource',
					array(
						'vehicle_id' => $vehicle_id,
						'archived'   => 0,
					)
				) as $resource ) {
					$holds = array_merge(
						$holds,
						$this->tqh_rows(
							$unit,
							'resource_downtime',
							array(
								'parent_id' => $resource['id'],
								'archived'  => 0,
								'status'    => 'active',
							)
						)
					);
				}
				return array(
					'vehicle'  => $vehicle,
					'schedule' => $schedule,
					'service'  => 0 < $service_id ? $unit->tqh_get_record( 'service', $service_id ) : null,
					'gate'     => TQH_Maintenance::tqh_rental_block_in_unit( $unit, $vehicle_id, $now ),
					'holds'    => array_values( array_filter( $holds, static fn( array $row ): bool => null === $row['end_at'] || $now < $row['end_at'] ) ),
				);
			}
		);
	}

	/**
	 * Dispatches only fixed complete, authorized and nonce-protected native intents.
	 *
	 * @since 1.0.0
	 */
	public function tqh_post(): void {
		try {
			if ( 'torqueharbor-vehicles' !== $this->tqh_input( 'page' ) || '' === $this->tqh_input( 'tqh_maintenance_action', INPUT_POST ) ) {
				return;
			}
			$raw = filter_input( INPUT_POST, 'tqh_maintenance', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
			TQH_Data::tqh_require( is_array( $raw ) );
			$keys = array( 'vehicle_id', 'id', 'revision', 'key', 'digest', 'vehicle_revision', 'service_id', 'service_revision', 'label', 'enabled', 'block_rentals', 'notify_owner', 'notify_days_before', 'timezone', 'date_due_on', 'date_repeat_days', 'elapsed_seconds', 'elapsed_unit', 'baseline_at', 'odometer_due_milli', 'odometer_interval_milli', 'engine_due_milli', 'engine_interval_milli', 'note', 'clear_rental_block' );
			TQH_Data::tqh_require( ! array_diff( array_keys( $raw ), $keys ) );
			foreach ( $raw as $value ) {
				TQH_Data::tqh_require( is_string( $value ) && 4096 >= strlen( $value ) );
			}
			$this->tqh_submitted = $raw;
			TQH_Data::tqh_require( current_user_can( 'tqh_manage_vehicles' ) && '1' === $this->tqh_input( 'tqh_maintenance_complete', INPUT_POST ) );
			if ( ! wp_verify_nonce( $this->tqh_input( 'tqh_maintenance_nonce', INPUT_POST ), 'tqh_vehicle_maintenance' ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_maintenance_nonce', __( 'This maintenance form has expired. Reload the vehicle before saving.', 'torqueharbor' ) );
			}
			$vehicle_id = TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_edit' ) );
			TQH_Data::tqh_require( TQH_Catalog_Form::tqh_integer( $raw['vehicle_id'] ?? '' ) === $vehicle_id );
			$operation = $this->tqh_input( 'tqh_maintenance_action', INPUT_POST );
			TQH_Data::tqh_require( in_array( $operation, array( 'save', 'archive', 'restore', 'evaluate', 'handled', 'dismissed' ), true ) );
			$id       = TQH_Catalog_Form::tqh_integer( $raw['id'] ?? '' );
			$revision = TQH_Catalog_Form::tqh_integer( $raw['revision'] ?? '' );
			$key      = $raw['key'] ?? '';
			TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
			$context = $this->tqh_context( $vehicle_id, in_array( $operation, array( 'handled', 'dismissed' ), true ) ? 0 : $id );
			if ( is_wp_error( $context ) ) {
				$this->tqh_error = $context->get_error_message();
				return;
			}
			$payload = array(
				'id'       => $id,
				'revision' => $revision,
			);
			$command = 'maintenance.schedule.archive';
			if ( 'save' === $operation ) {
				$payload += array(
					'vehicle_id'       => $vehicle_id,
					'vehicle_revision' => TQH_Catalog_Form::tqh_integer( $raw['vehicle_revision'] ?? '' ),
					'service_id'       => TQH_Catalog_Form::tqh_integer( $raw['service_id'] ?? '' ),
					'service_revision' => TQH_Catalog_Form::tqh_integer( $raw['service_revision'] ?? '' ),
					'label'            => $raw['label'] ?? '',
					'config'           => $this->tqh_config( $raw ),
				);
				$command  = 'maintenance.schedule.save';
			} elseif ( 'evaluate' === $operation ) {
				TQH_Data::tqh_require( is_array( $context['schedule'] ) && $revision === $context['schedule']['revision'] );
				$payload = array( 'schedule_id' => $id );
				$command = 'maintenance.evaluate';
			} elseif ( in_array( $operation, array( 'handled', 'dismissed' ), true ) ) {
				$due = $this->tqh_plugin->tqh_records()->tqh_get_record( 'maintenance_due', $id );
				TQH_Data::tqh_require( is_array( $due ) && $vehicle_id === $due['vehicle_id'] );
				$payload = array(
					'due_id'             => $id,
					'revision'           => $revision,
					'action'             => $operation,
					'note'               => $raw['note'] ?? '',
					'clear_rental_block' => $this->tqh_boolean( $raw, 'clear_rental_block' ),
				);
				$command = 'maintenance.due.resolve';
			} else {
				$payload['archived'] = 'archive' === $operation;
			}
			$digest = hash( 'sha256', TQH_Data::tqh_json( array( $command, $payload ) ) );
			if ( '' !== ( $raw['digest'] ?? '' ) && ! hash_equals( $raw['digest'], $digest ) ) {
				$key = wp_generate_uuid4();
			}
			$this->tqh_submitted['key']    = $key;
			$this->tqh_submitted['digest'] = $digest;
			$result                        = $this->tqh_plugin->tqh_commands()->tqh_execute( $command, $payload, TQH_Actor::tqh_current_user(), $key );
			if ( is_wp_error( $result ) ) {
				$this->tqh_error = $result->get_error_message();
				return;
			}
			$this->tqh_saved     = true;
			$this->tqh_saved_id  = 'save' === $operation ? $result['schedule']['id'] : 0;
			$this->tqh_submitted = array();
		} catch ( TQH_Domain_Exception $failure ) {
			$this->tqh_error = $failure->getMessage();
		}
	}

	/**
	 * Parses an explicit native boolean instead of coercing arbitrary input.
	 *
	 * @since 1.0.0
	 * @param array  $raw Original scalar fields.
	 * @param string $key Fixed checkbox name.
	 * @return bool Selected checkbox value.
	 */
	private function tqh_boolean( array $raw, string $key ): bool {
		$value = $raw[ $key ] ?? '0';
		TQH_Data::tqh_require( in_array( $value, array( '0', '1' ), true ) );
		return '1' === $value;
	}

	/**
	 * Converts human input to the existing thirteen exact configuration values.
	 *
	 * @since 1.0.0
	 * @param array $raw Original bounded scalar fields.
	 * @return array Validated existing domain configuration.
	 */
	private function tqh_config( array $raw ): array {
		$config = array();
		foreach ( array( 'enabled', 'block_rentals', 'notify_owner' ) as $key ) {
			$config[ $key ] = $this->tqh_boolean( $raw, $key );
		}
		foreach ( array( 'notify_days_before', 'date_repeat_days' ) as $key ) {
			$config[ $key ] = TQH_Catalog_Form::tqh_integer( $raw[ $key ] ?? '' );
		}
		$units  = array(
			'seconds' => 1,
			'minutes' => 60,
			'hours'   => 3600,
			'days'    => 86400,
			'weeks'   => 604800,
		);
		$unit   = $raw['elapsed_unit'] ?? '';
		$amount = TQH_Catalog_Form::tqh_integer( $raw['elapsed_seconds'] ?? '' );
		TQH_Data::tqh_require( isset( $units[ $unit ] ) && $amount <= intdiv( 3153600000, $units[ $unit ] ) );
		$config['elapsed_seconds'] = $amount * $units[ $unit ];
		$config['timezone']        = $raw['timezone'] ?? '';
		foreach ( array( 'date_due_on', 'baseline_at' ) as $key ) {
			$config[ $key ] = '' === ( $raw[ $key ] ?? '' ) ? null : $raw[ $key ];
		}
		foreach ( array( 'odometer_due_milli', 'odometer_interval_milli', 'engine_due_milli', 'engine_interval_milli' ) as $key ) {
			$value          = $raw[ $key ] ?? '';
			$config[ $key ] = '' === $value && str_contains( $key, '_due_' ) ? null : TQH_Money::tqh_from_decimal( '' === $value ? '0' : $value, 3, 9000000000000 );
		}
		return TQH_Maintenance_Values::tqh_config( $config );
	}

	/**
	 * Renders only the selected, actually authorized vehicle's workspace.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual installation services.
	 * @param string     $screen Current destination.
	 */
	public function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( 'vehicles' !== $screen || ! current_user_can( 'tqh_manage_vehicles' ) ) {
			return;
		}
		try {
			$vehicle_id = TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_edit', INPUT_GET, '0' ) );
			if ( 0 === $vehicle_id ) {
				return;
			}
			$schedule_id = 0 < $this->tqh_saved_id ? $this->tqh_saved_id : TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_maintenance_schedule', INPUT_GET, '0' ) );
			$service_id  = TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_maintenance_service', INPUT_GET, '0' ) );
			if ( $this->tqh_submitted && 'save' === $this->tqh_input( 'tqh_maintenance_action', INPUT_POST ) ) {
				$schedule_id = TQH_Catalog_Form::tqh_integer( $this->tqh_submitted['id'] ?? '0' );
				$service_id  = TQH_Catalog_Form::tqh_integer( $this->tqh_submitted['service_id'] ?? '0' );
			}
			$context = $this->tqh_context( $vehicle_id, $schedule_id, $service_id );
			if ( is_wp_error( $context ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_maintenance_view', $context->get_error_message() );
			}
			echo '<section id="tqh-vehicle-maintenance"><h2>' . esc_html__( 'Vehicle maintenance', 'torqueharbor' ) . '</h2><p>' . esc_html( $context['vehicle']['label'] ) . '</p>';
			if ( '' !== $this->tqh_error ) {
				echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $this->tqh_error ) . '</p><p>' . esc_html__( 'Your entries remain below. Retry an unchanged uncertain operation before starting another. Reload current details after a revision conflict.', 'torqueharbor' ) . '</p></div>';
			} elseif ( $this->tqh_saved ) {
				echo '<div class="notice notice-success inline" role="status"><p>' . esc_html__( 'Maintenance changes recorded. Handling a reminder does not record a completed service.', 'torqueharbor' ) . '</p></div>';
			}
			$this->tqh_restrictions( $context );
			$this->tqh_schedules( $vehicle_id, $context['vehicle']['data']['odometer_unit'] );
			$this->tqh_service_choice( $vehicle_id );
			if ( is_array( $context['service'] ) ) {
				$this->tqh_editor( $context );
			}
			$this->tqh_history( $vehicle_id );
			echo '</section>';
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $failure->getMessage() ) . '</p></div>';
		}
	}

	/**
	 * Distinguishes current threshold safety from recorded physical hold intervals.
	 *
	 * @since 1.0.0
	 * @param array $context Current actual selected vehicle facts.
	 */
	private function tqh_restrictions( array $context ): void {
		echo '<section class="tqh-panel"><h3>' . esc_html__( 'Maintenance and rental restrictions', 'torqueharbor' ) . '</h3><p>' . esc_html( $context['gate']['blocked'] ? ( $context['gate']['unknown'] ? __( 'Maintenance safety rule blocks rentals: a required reading is unknown.', 'torqueharbor' ) : __( 'Maintenance safety rule blocks rentals: a configured threshold is due.', 'torqueharbor' ) ) : __( 'No current maintenance safety rule blocks rentals. Other availability rules still apply.', 'torqueharbor' ) ) . '</p>';
		$offset = TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_maintenance_hold_offset', INPUT_GET, '0' ) );
		foreach ( array_slice( $context['holds'], $offset, 20 ) as $hold ) {
			echo '<p><strong>' . esc_html( 'resource_downtime' === $hold['type'] ? __( 'Resource downtime', 'torqueharbor' ) : ( 'maintenance' === $hold['code'] ? __( 'Physical return maintenance hold', 'torqueharbor' ) : __( 'Recorded rental restriction', 'torqueharbor' ) ) ) . '</strong>: ' . esc_html( ( $hold['start_at'] ?? '' ) . ' → ' . ( $hold['end_at'] ?? __( 'Until explicitly cleared', 'torqueharbor' ) ) . ' (UTC). ' . ( $hold['data']['reason'] ?? $hold['label'] ) ) . '</p>';
		}
		if ( ! $context['holds'] ) {
			echo '<p>' . esc_html__( 'No current or future recorded physical hold or linked resource downtime.', 'torqueharbor' ) . '</p>';
		}
		$this->tqh_paging( $context['vehicle']['id'], 'tqh_maintenance_hold_offset', $offset, count( $context['holds'] ) );
		if ( current_user_can( 'tqh_manage_rentals' ) ) {
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=torqueharbor-rentals' ) ) . '">' . esc_html__( 'Review rental holds', 'torqueharbor' ) . '</a></p>';
		}
		echo '</section>';
	}

	/**
	 * Shows a real scoped schedule page and its current threshold facts.
	 *
	 * @since 1.0.0
	 * @param int    $vehicle_id Actual vehicle.
	 * @param string $odometer_unit Actual saved vehicle distance unit.
	 */
	private function tqh_schedules( int $vehicle_id, string $odometer_unit ): void {
		$offset = TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_maintenance_offset', INPUT_GET, '0' ) );
		$page   = TQH_Maintenance::tqh_page( $vehicle_id, 'maintenance_schedule', TQH_Actor::tqh_current_user(), 20, $offset );
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p>';
			return;
		}
		echo '<section class="tqh-panel"><h3>' . esc_html__( 'Maintenance schedules', 'torqueharbor' ) . '</h3>';
		foreach ( $page['items'] as $schedule ) {
			$state = $schedule['current_state'];
			echo '<article><h4><a href="' . esc_url( $this->tqh_url( $vehicle_id, array( 'tqh_maintenance_schedule' => $schedule['id'] ) ) ) . '">' . esc_html( $schedule['label'] ) . '</a></h4><p>' . esc_html( $schedule['archived'] ? __( 'Archived', 'torqueharbor' ) : ( ! $schedule['data']['config']['enabled'] ? __( 'Disabled', 'torqueharbor' ) : ( $state['due'] ? __( 'Due now', 'torqueharbor' ) : ( $state['unknown'] ? __( 'Required reading unknown', 'torqueharbor' ) : __( 'Not currently due', 'torqueharbor' ) ) ) ) ) . '</p>';
			foreach ( $state['triggers'] as $kind => $trigger ) {
				$labels = array(
					'date'     => __( 'Calendar date', 'torqueharbor' ),
					'elapsed'  => __( 'Elapsed time', 'torqueharbor' ),
					'odometer' => __( 'Odometer', 'torqueharbor' ),
					'engine'   => __( 'Engine hours', 'torqueharbor' ),
				);
				if ( isset( $trigger['at'] ) ) {
					$value = $trigger['at'] . ' UTC';
				} else {
					$unit      = 'odometer' === $kind ? $odometer_unit : __( 'hours', 'torqueharbor' );
					$threshold = TQH_Money::tqh_to_decimal( $trigger['threshold_milli'], 3 ) . ' ' . $unit;
					$actual    = null === $trigger['actual_milli'] ? __( 'Reading unknown', 'torqueharbor' ) : TQH_Money::tqh_to_decimal( $trigger['actual_milli'], 3 ) . ' ' . $unit;
					/* translators: 1: configured threshold with its actual unit, 2: latest actual reading or unknown. */
					$value = sprintf( __( 'Due at %1$s; latest reading: %2$s', 'torqueharbor' ), $threshold, $actual );
				}
				echo '<p>' . esc_html( $labels[ $kind ] . ': ' . $value ) . '</p>';
			}
			$this->tqh_open( $vehicle_id, $schedule['id'], $schedule['revision'], 'schedule' );
			$actions = $schedule['archived'] ? array( 'restore' => __( 'Restore schedule', 'torqueharbor' ) ) : array(
				'archive'  => __( 'Archive schedule', 'torqueharbor' ),
				'evaluate' => __( 'Recalculate reminder state', 'torqueharbor' ),
			);
			$this->tqh_close( $actions );
			echo '</article>';
		}
		if ( ! $page['items'] ) {
			echo '<p>' . esc_html__( 'No maintenance schedules on this page.', 'torqueharbor' ) . '</p>';
		}
		$this->tqh_paging( $vehicle_id, 'tqh_maintenance_offset', $offset, $page['total'] );
		echo '</section>';
	}

	/**
	 * Offers a bounded actual service search before configuring a new schedule.
	 *
	 * @since 1.0.0
	 * @param int $vehicle_id Actual selected vehicle.
	 */
	private function tqh_service_choice( int $vehicle_id ): void {
		$search  = $this->tqh_input( 'tqh_maintenance_search' );
		$offset  = TQH_Catalog_Form::tqh_integer( $this->tqh_input( 'tqh_maintenance_service_offset', INPUT_GET, '0' ) );
		$filters = array(
			'archived' => 0,
			'status'   => 'active',
			'order_by' => 'label',
			'order'    => 'ASC',
		);
		if ( '' !== $search ) {
			$filters['search'] = $search;
		}
		$page = $this->tqh_plugin->tqh_records()->tqh_query_records( 'service', $filters, 20, $offset );
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p>';
			return;
		}
		echo '<section class="tqh-panel"><h3>' . esc_html__( 'Add a maintenance schedule', 'torqueharbor' ) . '</h3><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '#tqh-vehicle-maintenance">';
		$this->tqh_hidden( 'page', 'torqueharbor-vehicles' );
		$this->tqh_hidden( 'tqh_edit', $vehicle_id );
		$this->tqh_control( 'tqh_maintenance_search', __( 'Search services', 'torqueharbor' ), $search, 'search' );
		echo '<p><button class="button">' . esc_html__( 'Search services', 'torqueharbor' ) . '</button></p><label for="tqh-maintenance-service">' . esc_html__( 'Service for the new schedule', 'torqueharbor' ) . '</label><select id="tqh-maintenance-service" name="tqh_maintenance_service"><option value="0">' . esc_html__( 'Choose an active non-rental service', 'torqueharbor' ) . '</option>';
		foreach ( $page['items'] as $service ) {
			if ( 'rental' !== $service['data']['mode'] ) {
				echo '<option value="' . esc_attr( (string) $service['id'] ) . '">' . esc_html( $service['label'] ) . '</option>';
			}
		}
		echo '</select><p><button class="button">' . esc_html__( 'Configure selected service', 'torqueharbor' ) . '</button></p></form>';
		$this->tqh_paging( $vehicle_id, 'tqh_maintenance_service_offset', $offset, $page['total'], array( 'tqh_maintenance_search' => $search ) );
		echo '</section>';
	}

	/**
	 * Presents the existing thresholds in human units with exact nullable semantics.
	 *
	 * @since 1.0.0
	 * @param array $context Current authorized selection.
	 */
	private function tqh_editor( array $context ): void {
		$schedule = $context['schedule'];
		$service  = $context['service'];
		if ( 'rental' === $service['data']['mode'] || $service['archived'] || 'active' !== $service['status'] ) {
			echo '<p role="alert">' . esc_html__( 'Choose an active non-rental service before configuring maintenance.', 'torqueharbor' ) . '</p>';
			return;
		}
		$config = null === $schedule ? array(
			'enabled'                 => true,
			'block_rentals'           => false,
			'notify_owner'            => false,
			'notify_days_before'      => 0,
			'timezone'                => 'UTC',
			'date_due_on'             => null,
			'date_repeat_days'        => 0,
			'elapsed_seconds'         => 0,
			'baseline_at'             => null,
			'odometer_due_milli'      => null,
			'odometer_interval_milli' => 0,
			'engine_due_milli'        => null,
			'engine_interval_milli'   => 0,
		) : $schedule['data']['config'];
		$values = array(
			'label'        => null === $schedule ? $service['label'] : $schedule['label'],
			'elapsed_unit' => 'seconds',
		);
		foreach ( $config as $key => $value ) {
			$values[ $key ] = is_bool( $value ) ? ( $value ? '1' : '0' ) : ( null === $value ? '' : ( str_ends_with( $key, '_milli' ) ? TQH_Money::tqh_to_decimal( $value, 3 ) : (string) $value ) );
		}
		$retry = $this->tqh_submitted && 'save' === $this->tqh_input( 'tqh_maintenance_action', INPUT_POST );
		if ( $retry ) {
			foreach ( $values as $key => $value ) {
				$values[ $key ] = $this->tqh_submitted[ $key ] ?? ( in_array( $key, array( 'enabled', 'block_rentals', 'notify_owner' ), true ) ? '0' : $value );
			}
		}
		echo '<section class="tqh-panel"><h3>' . esc_html( null === $schedule ? __( 'Configure maintenance', 'torqueharbor' ) : __( 'Edit maintenance schedule', 'torqueharbor' ) ) . '</h3><p>' . esc_html( $service['label'] ) . '</p><p>' . esc_html__( 'The first reached threshold makes this schedule due. Leave unused dates, baselines or usage thresholds blank. Zero repeat intervals do not repeat that trigger. A linked completed service advances only its matching schedule.', 'torqueharbor' ) . '</p>';
		$this->tqh_open( $context['vehicle']['id'], null === $schedule ? 0 : $schedule['id'], null === $schedule ? 0 : $schedule['revision'], 'save' );
		foreach ( array(
			'vehicle_revision' => $context['vehicle']['revision'],
			'service_id'       => $service['id'],
			'service_revision' => $service['revision'],
		) as $key => $value ) {
			$this->tqh_hidden( 'tqh_maintenance[' . $key . ']', $retry ? ( $this->tqh_submitted[ $key ] ?? $value ) : $value );
		}
		$this->tqh_control( 'tqh_maintenance[label]', __( 'Schedule name', 'torqueharbor' ), $values['label'] );
		foreach ( array(
			'enabled'       => __( 'Enable this schedule', 'torqueharbor' ),
			'block_rentals' => __( 'Block rentals while this safety threshold is due or its required reading is unknown', 'torqueharbor' ),
			'notify_owner'  => __( 'Send configured maintenance reminders to the vehicle owner', 'torqueharbor' ),
		) as $key => $label ) {
			$this->tqh_control( 'tqh_maintenance[' . $key . ']', $label, $values[ $key ], 'checkbox' );
		}
		$unit = $context['vehicle']['data']['odometer_unit'];
		foreach ( array(
			'timezone'                => array( __( 'Maintenance time zone (IANA name)', 'torqueharbor' ), 'text' ),
			'notify_days_before'      => array( __( 'Reminder lead time (days, 0–365)', 'torqueharbor' ), 'number' ),
			'date_due_on'             => array( __( 'Due date in the maintenance time zone', 'torqueharbor' ), 'date' ),
			'date_repeat_days'        => array( __( 'Date repeat interval (days)', 'torqueharbor' ), 'number' ),
			'baseline_at'             => array( __( 'Elapsed-time baseline (UTC, YYYY-MM-DD HH:MM:SS)', 'torqueharbor' ), 'text' ),
			'elapsed_seconds'         => array( __( 'Elapsed interval', 'torqueharbor' ), 'number' ),
			/* translators: %s: Actual saved odometer unit, km or mi. */
			'odometer_due_milli'      => array( sprintf( __( 'Odometer due (%s)', 'torqueharbor' ), $unit ), 'text' ),
			/* translators: %s: Actual saved odometer unit, km or mi. */
			'odometer_interval_milli' => array( sprintf( __( 'Odometer repeat interval (%s)', 'torqueharbor' ), $unit ), 'text' ),
			'engine_due_milli'        => array( __( 'Engine hours due', 'torqueharbor' ), 'text' ),
			'engine_interval_milli'   => array( __( 'Engine hours repeat interval', 'torqueharbor' ), 'text' ),
		) as $key => $definition ) {
			$this->tqh_control( 'tqh_maintenance[' . $key . ']', $definition[0], $values[ $key ], $definition[1] );
			if ( 'elapsed_seconds' === $key ) {
				$id = wp_unique_id( 'tqh-maintenance-' );
				echo '<div class="tqh-field"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Elapsed interval unit', 'torqueharbor' ) . '</label><select id="' . esc_attr( $id ) . '" name="tqh_maintenance[elapsed_unit]">';
				foreach ( array(
					'seconds' => __( 'Seconds', 'torqueharbor' ),
					'minutes' => __( 'Minutes', 'torqueharbor' ),
					'hours'   => __( 'Hours', 'torqueharbor' ),
					'days'    => __( 'Days', 'torqueharbor' ),
					'weeks'   => __( 'Weeks', 'torqueharbor' ),
				) as $choice => $label ) {
					echo '<option value="' . esc_attr( $choice ) . '" ' . selected( $choice, $values['elapsed_unit'], false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select></div>';
			}
		}
		$this->tqh_close( array( 'save' => __( 'Save maintenance schedule', 'torqueharbor' ) ) );
		echo '</section>';
	}

	/**
	 * Makes actual due and resolution history inspectable with existing actions.
	 *
	 * @since 1.0.0
	 * @param int $vehicle_id Actual selected vehicle.
	 */
	private function tqh_history( int $vehicle_id ): void {
		foreach ( array(
			'maintenance_due'     => __( 'Reminder history', 'torqueharbor' ),
			'maintenance_history' => __( 'Handling and dismissal history', 'torqueharbor' ),
		) as $type => $title ) {
			$key    = 'maintenance_due' === $type ? 'tqh_maintenance_due_offset' : 'tqh_maintenance_history_offset';
			$offset = TQH_Catalog_Form::tqh_integer( $this->tqh_input( $key, INPUT_GET, '0' ) );
			$page   = TQH_Maintenance::tqh_page( $vehicle_id, $type, TQH_Actor::tqh_current_user(), 20, $offset );
			echo '<section class="tqh-panel"><h3>' . esc_html( $title ) . '</h3>';
			if ( is_wp_error( $page ) ) {
				echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p></section>';
				continue;
			}
			foreach ( $page['items'] as $record ) {
				$labels = array(
					'open'       => __( 'Open', 'torqueharbor' ),
					'handled'    => __( 'Handled', 'torqueharbor' ),
					'dismissed'  => __( 'Dismissed', 'torqueharbor' ),
					'superseded' => __( 'Superseded', 'torqueharbor' ),
					'resolved'   => __( 'Resolved', 'torqueharbor' ),
				);
				echo '<article><p>' . esc_html( ( '' !== $record['label'] ? $record['label'] : $title ) . ' · ' . ( $labels[ $record['status'] ] ?? $record['status'] ) . ' · ' . $record['created_at'] . ' UTC' ) . '</p>';
				if ( 'maintenance_history' === $type ) {
					echo '<p>' . esc_html( $record['data']['note'] ) . '</p><p>' . esc_html( $record['data']['clear_rental_block'] ? __( 'Explicit maintenance safety clearance recorded.', 'torqueharbor' ) : __( 'No maintenance safety clearance recorded.', 'torqueharbor' ) ) . '</p>';
				} elseif ( in_array( $record['status'], array( 'open', 'handled', 'dismissed' ), true ) ) {
					$this->tqh_open( $vehicle_id, $record['id'], $record['revision'], 'due' );
					$id_text = (string) $record['id'];
					$retry   = $this->tqh_submitted && ( $this->tqh_submitted['id'] ?? '' ) === $id_text;
					$this->tqh_control( 'tqh_maintenance[note]', __( 'Handling or dismissal note', 'torqueharbor' ), $retry ? ( $this->tqh_submitted['note'] ?? '' ) : '' );
					$this->tqh_control( 'tqh_maintenance[clear_rental_block]', __( 'Explicitly clear this maintenance safety rule; separate physical return holds remain unchanged', 'torqueharbor' ), $retry ? ( $this->tqh_submitted['clear_rental_block'] ?? '0' ) : '0', 'checkbox' );
					$this->tqh_close(
						array(
							'handled'   => __( 'Mark handled', 'torqueharbor' ),
							'dismissed' => __( 'Dismiss reminder', 'torqueharbor' ),
						)
					);
				}
				echo '</article>';
			}
			if ( ! $page['items'] ) {
				echo '<p>' . esc_html__( 'No reminder history on this page.', 'torqueharbor' ) . '</p>';
			}
			$this->tqh_paging( $vehicle_id, $key, $offset, $page['total'] );
			echo '</section>';
		}
	}

	/**
	 * Opens one form and retains only that form's refused intent and revision.
	 *
	 * @since 1.0.0
	 * @param int    $vehicle_id Actual selected vehicle.
	 * @param int    $id Actual schedule or due ID; zero for creation.
	 * @param int    $revision Actual expected revision.
	 * @param string $kind Fixed save, schedule or due form kind.
	 */
	private function tqh_open( int $vehicle_id, int $id, int $revision, string $kind ): void {
		$operation = $this->tqh_input( 'tqh_maintenance_action', INPUT_POST );
		$id_text   = (string) $id;
		$matches   = $this->tqh_submitted && ( $this->tqh_submitted['id'] ?? '' ) === $id_text && ( 'save' === $kind ? 'save' === $operation : ( 'due' === $kind ? in_array( $operation, array( 'handled', 'dismissed' ), true ) : in_array( $operation, array( 'archive', 'restore', 'evaluate' ), true ) ) );
		echo '<form method="post" action="' . esc_url( $this->tqh_url( $vehicle_id, 'save' === $kind ? array( 'tqh_maintenance_schedule' => $id ) : array() ) ) . '">';
		wp_nonce_field( 'tqh_vehicle_maintenance', 'tqh_maintenance_nonce' );
		foreach ( array(
			'vehicle_id' => $vehicle_id,
			'id'         => $id,
			'revision'   => $revision,
			'key'        => wp_generate_uuid4(),
			'digest'     => '',
		) as $key => $value ) {
			$this->tqh_hidden( 'tqh_maintenance[' . $key . ']', $matches ? ( $this->tqh_submitted[ $key ] ?? $value ) : $value );
		}
	}

	/**
	 * Ends business input with a complete sentinel and explicit native submit actions.
	 *
	 * @since 1.0.0
	 * @param array $actions Fixed operation names and translated labels.
	 */
	private function tqh_close( array $actions ): void {
		$this->tqh_hidden( 'tqh_maintenance_complete', '1' );
		echo '<p>';
		foreach ( $actions as $operation => $label ) {
			echo '<button type="submit" class="button" name="tqh_maintenance_action" value="' . esc_attr( $operation ) . '">' . esc_html( $label ) . '</button> ';
		}
		echo '</p></form>';
	}

	/**
	 * Outputs one escaped field with an explicit unique label.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed input name.
	 * @param string $label Translated customer label.
	 * @param string $value Original bounded scalar for redisplay.
	 * @param string $type Optional. Fixed input type. Default text.
	 */
	private function tqh_control( string $name, string $label, string $value, string $type = 'text' ): void {
		$id = wp_unique_id( 'tqh-maintenance-' );
		echo '<div class="tqh-field"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( 'checkbox' === $type ? '1' : $value ) . '"' . ( 'checkbox' === $type ? checked( '1', $value, false ) : ' maxlength="4000"' ) . ( 'number' === $type ? ' min="0" step="1"' : '' ) . '></div>';
	}

	/**
	 * Emits escaped fixed native metadata.
	 *
	 * @since 1.0.0
	 * @param string     $name Fixed field name.
	 * @param string|int $value Actual metadata.
	 */
	private function tqh_hidden( string $name, string|int $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
	}

	/**
	 * Renders bounded real pages while preserving the selected vehicle and search.
	 *
	 * @since 1.0.0
	 * @param int    $vehicle_id Actual vehicle.
	 * @param string $key Fixed offset parameter.
	 * @param int    $offset Current offset.
	 * @param int    $total Exact matching count.
	 * @param array  $args Optional. Preserved scoped search. Default empty.
	 */
	private function tqh_paging( int $vehicle_id, string $key, int $offset, int $total, array $args = array() ): void {
		/* translators: 1: current page, 2: matching record count. */
		echo '<p>' . esc_html( sprintf( __( 'Page %1$d · %2$d records', 'torqueharbor' ), 1 + intdiv( $offset, 20 ), $total ) ) . '</p><nav aria-label="' . esc_attr__( 'Maintenance pages', 'torqueharbor' ) . '">';
		if ( 0 < $offset ) {
			echo '<a class="button" href="' . esc_url( $this->tqh_url( $vehicle_id, $args + array( $key => max( 0, $offset - 20 ) ) ) ) . '">' . esc_html__( 'Previous', 'torqueharbor' ) . '</a> ';
		}
		if ( $offset + 20 < $total ) {
			echo '<a class="button" href="' . esc_url( $this->tqh_url( $vehicle_id, $args + array( $key => $offset + 20 ) ) ) . '">' . esc_html__( 'Next', 'torqueharbor' ) . '</a>';
		}
		echo '</nav>';
	}
}
