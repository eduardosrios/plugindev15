<?php
/**
 * Native manager scheduling, operational calendar and booking policy controls.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Presents real domain commands without accepting prices or creating another store.
 *
 * @since 1.0.0
 */
final class TQH_Booking_Admin {

	/**
	 * Actual shared services.
	 *
	 * @var TQH_Plugin
	 */
	private static TQH_Plugin $tqh_plugin;
	/**
	 * Retained selection form values for this request only.
	 *
	 * @var array
	 */
	private static array $tqh_values = array();
	/**
	 * Actual issued quote projection.
	 *
	 * @var array|null
	 */
	private static ?array $tqh_quote = null;
	/**
	 * Actual bounded slot page.
	 *
	 * @var array|null
	 */
	private static ?array $tqh_slots = null;
	/**
	 * Current safe boundary error.
	 *
	 * @var WP_Error|null
	 */
	private static ?WP_Error $tqh_error = null;
	/**
	 * Actual successful operation notice.
	 *
	 * @var string
	 */
	private static string $tqh_notice = '';
	/**
	 * Retained submitted operation.
	 *
	 * @var string
	 */
	private static string $tqh_operation = '';
	/**
	 * Original command key on a failed operation.
	 *
	 * @var string
	 */
	private static string $tqh_key = '';
	/**
	 * Original prepared mobile envelope retained through unchanged retries.
	 *
	 * @var string
	 */
	private static string $tqh_maps_prepared = '';
	/**
	 * Actual selected booking/request context.
	 *
	 * @var array
	 */
	private static array $tqh_context = array();
	/**
	 * Retained native booking answers.
	 *
	 * @var array
	 */
	private static array $tqh_answers = array();
	/**
	 * Effective validated calendar filters and position for native workflow links.
	 *
	 * @var array
	 */
	private static array $tqh_calendar_context = array();

	/**
	 * Registers source only when explicitly integrated by the parent bootstrap.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual active shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'admin_init', array( __CLASS__, 'tqh_post' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'tqh_assets' ) );
		add_action( 'tqh_admin_render_calendar', array( __CLASS__, 'tqh_render' ), 10, 2 );
		add_action( 'admin_post_tqh_booking_export', array( __CLASS__, 'tqh_export' ) );
	}

	/**
	 * Loads only the owned native workflow assets on the actual calendar screen.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_assets(): void {
		if ( 'torqueharbor-calendar' === self::tqh_input( 'page', INPUT_GET ) && current_user_can( 'tqh_manage_bookings' ) ) {
			wp_enqueue_style( 'tqh-booking-admin', TQH_URL . 'assets/css/tqh-booking-admin.css', array( 'tqh-admin' ), TQH_VERSION );
			wp_enqueue_script( 'tqh-booking-admin', TQH_URL . 'assets/js/tqh-booking-admin.js', array( 'jquery', 'tqh-catalog' ), TQH_VERSION, true );
		}
	}

	/**
	 * Reads a bounded native scalar through an actual sanitizing callback.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed native field name.
	 * @param int    $source INPUT_GET or INPUT_POST.
	 * @param string $fallback Optional. Value for an absent field.
	 * @return string Safe plain scalar; arrays are rejected.
	 */
	private static function tqh_input( string $name, int $source, string $fallback = '' ): string {
		$value = filter_input( $source, $name, FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_scalar' ) ) );
		return null === $value ? $fallback : ( is_string( $value ) ? $value : '' );
	}

	/**
	 * Sanitizes native scalar leaves without changing precision or Unicode identity.
	 *
	 * @since 1.0.0
	 * @param mixed $value Native scalar leaf.
	 * @return string Safe bounded plain text.
	 */
	public static function tqh_scalar( mixed $value ): string {
		if ( ! is_string( $value ) || 20000 < strlen( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_form', __( 'The booking form contains an invalid value.', 'torqueharbor' ) );
		}
		return TQH_Guarded_Text::tqh_plain( $value, true );
	}

	/**
	 * Reads the fixed native form tree with sanitized scalar leaves.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed form tree name.
	 * @param int    $source Optional. Native input source. Default INPUT_POST.
	 * @return array Native strings/arrays before typed schema conversion.
	 */
	private static function tqh_tree( string $name, int $source = INPUT_POST ): array {
		$value = filter_input(
			$source,
			$name,
			FILTER_CALLBACK,
			array(
				'options' => array( __CLASS__, 'tqh_scalar' ),
				'flags'   => FILTER_REQUIRE_ARRAY,
			)
		);
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Returns actual selected entities and trusted hidden rescheduling context.
	 *
	 * @since 1.0.0
	 * @param array $raw Native selection form tree.
	 * @return array Strict domain selection with no supplied prices.
	 */
	public static function tqh_selection( array $raw ): array {
		$selection = TQH_Catalog_Form::tqh_parse( $raw, self::tqh_selection_fields() );
		foreach ( array( 'start_at', 'end_at', 'reschedule_booking_id', 'reschedule_booking_revision', 'agreement_revision' ) as $key ) {
			$selection[ $key ] = in_array( $key, array( 'start_at', 'end_at' ), true ) ? '' : 0;
		}
		$service = self::$tqh_plugin->tqh_records()->tqh_get_record( 'service', $selection['service_id'] );
		if ( ! is_array( $service ) || 0 !== $service['archived'] || 'active' !== $service['status'] || ! in_array( $service['data']['mode'], array( 'appointment', 'session', 'request' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_service', __( 'Choose an active appointment, session or diagnostic service.', 'torqueharbor' ) );
		}
		$selection['agreement_revision'] = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_agreement_revision', INPUT_POST, '0' ) );
		$preferred                       = self::tqh_input( 'tqh_preferred_contact', INPUT_POST );
		if ( '' !== $preferred ) {
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/D', $preferred ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_booking_preferred', __( 'Enter the preferred contact time with its numeric UTC offset, or leave it empty.', 'torqueharbor' ) );
			}
			$instant = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:sP', $preferred );
			if ( false === $instant || $instant->format( 'Y-m-d\TH:i:sP' ) !== $preferred ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_booking_preferred', __( 'The preferred contact date or time is invalid.', 'torqueharbor' ) );
			}
			$selection['preferred_at'] = $instant->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}
		if ( isset( self::$tqh_context['record']['customer_id'] ) ) {
			$selection['customer_id'] = self::$tqh_context['record']['customer_id'];
			$selection['vehicle_id']  = self::$tqh_context['record']['vehicle_id'];
		}
		if ( 'reschedule' === ( self::$tqh_context['operation'] ?? '' ) ) {
			$selection['reschedule_booking_id']       = self::$tqh_context['record']['id'];
			$selection['reschedule_booking_revision'] = self::$tqh_context['expected_revision'] ?? self::$tqh_context['record']['revision'];
		}
		return $selection;
	}

	/**
	 * Builds native controls from the actual selection schema and fixed picker types.
	 *
	 * @since 1.0.0
	 * @return array Booking-relevant field definitions.
	 */
	private static function tqh_selection_fields(): array {
		$fields = TQH_Catalog_Selection::tqh_fields();
		foreach ( array( 'maps_proof', 'reschedule_rental_id', 'reschedule_rental_revision', 'reschedule_booking_id', 'reschedule_booking_revision', 'start_at', 'end_at', 'return_location_id', 'driver_age', 'insurance', 'agreement_revision', 'vehicle_category_id' ) as $key ) {
			unset( $fields[ $key ] );
		}
		foreach ( array(
			'service_id'  => 'service',
			'location_id' => 'location',
			'customer_id' => 'customer',
			'vehicle_id'  => 'vehicle',
			'staff_id'    => 'resource',
		) as $key => $type ) {
			$fields[ $key ]['record_type']  = $type;
			$fields[ $key ]['lookup_scope'] = 'booking';
		}
		$fields['extras']['fields']['extra_id']['record_type']  = 'service_extra';
		$fields['extras']['fields']['extra_id']['lookup_scope'] = 'booking';
		unset( $fields['preferred_at'] );
		return $fields;
	}

	/**
	 * Captures only an actual current booking/request as the operation context.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed booking or assessment_request type.
	 * @param int    $id Actual selected record identity.
	 * @param string $operation Fixed reschedule or schedule operation.
	 * @return array Current selected record; access is checked in one snapshot.
	 */
	private static function tqh_context( string $type, int $id, string $operation ): array {
		$actor  = TQH_Actor::tqh_current_user();
		$result = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Bookings::tqh_access( $unit, $type, $id, $actor ) );
		if ( is_wp_error( $result ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_context', $result->get_error_message() );
		}
		self::$tqh_context = array(
			'record'    => $result,
			'operation' => $operation,
		);
		return $result;
	}

	/**
	 * Handles the fixed same-page workflow before WordPress sends admin output.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_post(): void {
		if ( 'torqueharbor-calendar' !== self::tqh_input( 'page', INPUT_GET ) || '' === self::tqh_input( 'tqh_booking_op', INPUT_POST ) ) {
			return;
		}
		if ( ! current_user_can( 'tqh_manage_bookings' ) ) {
			wp_die( esc_html__( 'You cannot manage bookings.', 'torqueharbor' ) );
		}
		check_admin_referer( 'tqh_booking_admin', 'tqh_booking_nonce' );
		try {
			self::$tqh_operation = self::tqh_input( 'tqh_booking_op', INPUT_POST );
			self::$tqh_key       = self::tqh_input( 'tqh_booking_key', INPUT_POST );
			if ( '1' !== self::tqh_input( 'tqh_booking_complete', INPUT_POST ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', self::$tqh_key ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_booking_incomplete', __( 'The form was incomplete. Reload it before continuing.', 'torqueharbor' ) );
			}
			self::$tqh_values  = self::tqh_tree( 'tqh_selection' );
			self::$tqh_answers = self::tqh_tree( 'tqh_booking_answers' );
			$context_id        = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_context_id', INPUT_POST, '0' ) );
			$context_mode      = self::tqh_input( 'tqh_context_mode', INPUT_POST );
			if ( 0 < $context_id && in_array( $context_mode, array( 'schedule', 'reschedule' ), true ) ) {
				$record                                 = self::tqh_context( 'schedule' === $context_mode ? 'assessment_request' : 'booking', $context_id, $context_mode );
				self::$tqh_context['expected_revision'] = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_context_revision', INPUT_POST, '0' ) );
			}
			self::tqh_dispatch();
		} catch ( TQH_Domain_Exception $failure ) {
			self::$tqh_error = $failure->tqh_error();
		}
	}

	/**
	 * Dispatches only the explicitly supported native operations.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_dispatch(): void {
		$op    = self::$tqh_operation;
		$actor = TQH_Actor::tqh_current_user();
		if ( 'select' === $op ) {
			return;
		}
		if ( in_array( $op, array( 'slots', 'quote' ), true ) ) {
			$selection = self::tqh_selection( self::$tqh_values );
			if ( 'slots' === $op ) {
				$result = TQH_Available_Slots::tqh_find( $selection, self::tqh_input( 'tqh_slot_date', INPUT_POST ), $actor, self::tqh_input( 'tqh_slot_cursor', INPUT_POST ), 20 );
				if ( is_wp_error( $result ) ) {
					self::$tqh_error = $result;
				} else {
					self::$tqh_slots = $result;
				}
				return;
			}
			$selection['start_at'] = self::tqh_input( 'tqh_slot_start', INPUT_POST );
			$payload               = array( 'selection' => $selection );
			if ( 'mobile' === ( $selection['fulfillment'] ?? 'shop' ) ) {
				TQH_Data::tqh_require( class_exists( 'TQH_Maps_Consumers', false ) );
				self::$tqh_maps_prepared = TQH_Maps_Consumers::tqh_native_token( 'tqh_maps_prepared' );
				if ( '' === self::$tqh_maps_prepared ) {
					$prepared = TQH_Maps_Consumers::tqh_prepare( $selection, $actor );
					if ( $prepared instanceof WP_Error ) {
						self::$tqh_error = $prepared;
						return;
					}
					self::$tqh_maps_prepared = TQH_Maps_Consumers::tqh_seal( 'native.booking.quote', $payload, array( 'selection' => $prepared['selection'] ), $actor, self::$tqh_key );
					return;
				}
				$payload = TQH_Maps_Consumers::tqh_open( self::$tqh_maps_prepared, 'native.booking.quote', $payload, $actor, self::$tqh_key );
			}
			$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'quotes.create', $payload, $actor, self::$tqh_key );
			if ( is_wp_error( $result ) ) {
				self::$tqh_error = $result;
			} else {
				self::$tqh_quote         = $result;
				self::$tqh_maps_prepared = '';
			}
			return;
		}
		if ( 'confirm' === $op ) {
			$id    = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_quote_id', INPUT_POST, '0' ) );
			$quote = self::$tqh_plugin->tqh_records()->tqh_get_record( 'quote', $id );
			if ( ! is_array( $quote ) || $quote['owner_id'] !== $actor->tqh_user_id() ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_booking_quote', __( 'The current quote is unavailable. Obtain a fresh quote.', 'torqueharbor' ) );
			}
			self::$tqh_quote = TQH_Quotes::tqh_projection( $quote );
			$payload         = array(
				'quote_id'       => $id,
				'quote_revision' => TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_quote_revision', INPUT_POST, '0' ) ),
			);
			$mode            = self::$tqh_context['operation'] ?? '';
			$command         = 'bookings.create';
			if ( 'reschedule' === $mode ) {
				$command  = 'bookings.reschedule';
				$payload += array(
					'id'       => self::$tqh_context['record']['id'],
					'revision' => self::$tqh_context['expected_revision'],
					'reason'   => self::tqh_input( 'tqh_reason', INPUT_POST ),
				);
			} elseif ( 'schedule' === $mode ) {
				$command  = 'bookings.schedule_request';
				$payload += array(
					'request_id'      => self::$tqh_context['record']['id'],
					'revision'        => self::$tqh_context['expected_revision'],
					'booking_answers' => self::tqh_typed_answers( self::$tqh_answers ),
					'symptoms'        => self::tqh_input( 'tqh_symptoms', INPUT_POST ),
				);
			} else {
				$payload['booking_answers'] = self::tqh_typed_answers( self::$tqh_answers );
				$payload['symptoms']        = self::tqh_input( 'tqh_symptoms', INPUT_POST );
			}
			if ( 'reschedule' !== $mode ) {
				$payload['tip_minor'] = TQH_Money::tqh_from_decimal( self::tqh_input( 'tqh_tip', INPUT_POST, '0' ), TQH_Pricing::tqh_known_currency_exponent( $quote['currency'] ) );
			}
			self::tqh_result( self::$tqh_plugin->tqh_commands()->tqh_execute( $command, $payload, $actor, self::$tqh_key ) );
			return;
		}
		if ( 'policy' === $op ) {
			if ( ! $actor->tqh_can( 'tqh_manage_settings' ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_booking_policy', __( 'You cannot change booking policy.', 'torqueharbor' ) );
			}
			$payload  = self::tqh_policy_payload( self::tqh_tree( 'tqh_policy' ) );
			$id       = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_policy_id', INPUT_POST, '0' ) );
			$revision = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_policy_revision', INPUT_POST, '0' ) );
			TQH_Data::tqh_require( 0 < $id || 0 === $revision );
			if ( 0 < $id ) {
				$payload['id']       = $id;
				$payload['revision'] = $revision;
			}
			self::tqh_result( self::$tqh_plugin->tqh_commands()->tqh_execute( 'bookings.policy.save', $payload, $actor, self::$tqh_key ) );
			return;
		}
		if ( 'action_links' === $op ) {
			$payload = array(
				'type'     => self::tqh_input( 'tqh_record_type', INPUT_POST ),
				'id'       => TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_record_id', INPUT_POST ) ),
				'revision' => TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_record_revision', INPUT_POST ) ),
			);
			self::tqh_context( $payload['type'], $payload['id'], 'detail' );
			$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'bookings.links.issue', $payload, $actor, self::$tqh_key );
			if ( is_wp_error( $result ) ) {
				self::$tqh_error = $result;
			} else {
				self::$tqh_notice = __( 'Your approval and rejection links are queued for your current account email. Delivery remains subject to the current notification setup. Opening a link does not change the booking.', 'torqueharbor' );
			}
			return;
		}
		if ( in_array( $op, array( 'approve', 'reject', 'cancel', 'start', 'no_show', 'complete' ), true ) ) {
			$payload = array(
				'id'       => TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_record_id', INPUT_POST ) ),
				'revision' => TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_record_revision', INPUT_POST ) ),
				'reason'   => self::tqh_input( 'tqh_reason', INPUT_POST ),
			);
			$command = 'bookings.' . $op;
			if ( in_array( $op, array( 'approve', 'reject', 'cancel' ), true ) ) {
				$payload['type'] = self::tqh_input( 'tqh_record_type', INPUT_POST );
			}
			if ( in_array( $op, array( 'approve', 'reject' ), true ) ) {
				$command             = 'bookings.decision';
				$payload['decision'] = 'approve' === $op ? 'approved' : 'rejected';
			}
			self::tqh_context( $payload['type'] ?? 'booking', $payload['id'], 'detail' );
			self::tqh_result( self::$tqh_plugin->tqh_commands()->tqh_execute( $command, $payload, $actor, self::$tqh_key ) );
			return;
		}
		TQH_Domain_Exception::tqh_raise( 'tqh_booking_operation', __( 'Choose a supported booking operation.', 'torqueharbor' ) );
	}

	/**
	 * Keeps actual guarded errors and committed results distinct.
	 *
	 * @since 1.0.0
	 * @param array|WP_Error $result Actual command result.
	 */
	private static function tqh_result( array|WP_Error $result ): void {
		if ( is_wp_error( $result ) ) {
			self::$tqh_error = $result;
			return;
		}
		self::$tqh_notice = 'booking_policy' === ( $result['type'] ?? '' ) ? __( 'Booking policy saved. Existing bookings keep their saved policy.', 'torqueharbor' ) : __( 'The operation was recorded. Current booking details are shown below. Financial settlement and occupancy remain separate.', 'torqueharbor' );
		self::$tqh_quote  = null;
		self::$tqh_key    = '';
		$record           = $result['booking'] ?? $result;
		if ( in_array( $record['type'] ?? '', array( 'booking', 'assessment_request' ), true ) ) {
			self::$tqh_context = array(
				'record'    => $record,
				'operation' => 'detail',
			);
		}
	}

	/**
	 * Converts only native private-file answers; all other types remain exact.
	 *
	 * @since 1.0.0
	 * @param array $raw Sanitized native answer tree.
	 * @return array Strict answers for current guarded field validation.
	 */
	private static function tqh_typed_answers( array $raw ): array {
		$definitions = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Fields::tqh_definitions( $unit, 'booking' ) );
		if ( is_wp_error( $definitions ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_booking_fields', $definitions->get_error_message() );
		}
		foreach ( $definitions as $field ) {
			if ( 'file' === $field['type'] && isset( $raw[ $field['key'] ] ) ) {
				$raw[ $field['key'] ] = '' === $raw[ $field['key'] ] ? null : TQH_Catalog_Form::tqh_integer( $raw[ $field['key'] ] );
			}
		}
		return $raw;
	}

	/**
	 * Parses actual human policy amounts without floats or currency conversion.
	 *
	 * @since 1.0.0
	 * @param array $raw Native current policy form values.
	 * @return array Typed existing booking policy command fields.
	 */
	public static function tqh_policy_payload( array $raw ): array {
		$fields  = TQH_Booking_Policy::tqh_fields();
		$amount  = $raw['fixed_amount'] ?? '0';
		$percent = $raw['percent_amount'] ?? '0';
		unset( $raw['fixed_amount'], $raw['percent_amount'], $fields['prepayment_value'] );
		$data     = TQH_Catalog_Form::tqh_parse( $raw, $fields );
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $data['prepayment_currency'] );
		TQH_Data::tqh_require( null !== $exponent && is_string( $amount ) && is_string( $percent ) );
		$data['prepayment_value'] = 'fixed' === $data['prepayment_kind'] ? TQH_Money::tqh_from_decimal( $amount, $exponent ) : ( 'percent' === $data['prepayment_kind'] ? TQH_Money::tqh_from_decimal( $percent, 2, 10000 ) : 0 );
		return $data;
	}

	/**
	 * Renders current calendar, real workflow, request queue and authorized policy.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual active shared services.
	 * @param string     $screen Actual shared shell destination.
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( 'calendar' !== $screen || ! current_user_can( 'tqh_manage_bookings' ) ) {
			return;
		}
		self::$tqh_plugin = $plugin;
		echo '<div class="tqh-booking-admin">';
		if ( null !== self::$tqh_error ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( self::$tqh_error->get_error_message() ) . '</p><p>' . esc_html__( 'Your entered values remain below. Retry unchanged after an uncertain result; changing a committed request requires its current details and a new operation.', 'torqueharbor' ) . '</p></div>';
		} elseif ( '' !== self::$tqh_notice ) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html( self::$tqh_notice ) . '</p></div>';
		}
		try {
			if ( array() === self::$tqh_context ) {
				$id        = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_booking', INPUT_GET, '0' ) );
				$type      = self::tqh_input( 'tqh_type', INPUT_GET, 'booking' );
				$operation = self::tqh_input( 'tqh_workflow', INPUT_GET, 'detail' );
				if ( 0 < $id && in_array( $type, array( 'booking', 'assessment_request' ), true ) && in_array( $operation, array( 'detail', 'schedule', 'reschedule' ), true ) ) {
					self::tqh_context( $type, $id, $operation );
				}
			}
			self::tqh_calendar();
			self::tqh_details();
			self::tqh_editor();
			self::tqh_maps_review();
			self::tqh_review();
			self::tqh_requests();
			if ( current_user_can( 'tqh_manage_settings' ) ) {
				self::tqh_policy();
			}
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $failure->getMessage() ) . '</p></div>';
		}
		echo '</div>';
	}

	/**
	 * Creates a fixed same-page form with its own durable command identity.
	 *
	 * @since 1.0.0
	 * @param string $operation Fixed supported operation.
	 */
	private static function tqh_open( string $operation ): void {
		$same_operation = self::$tqh_operation === $operation || ( 'select' === $operation && in_array( self::$tqh_operation, array( 'select', 'slots', 'quote' ), true ) );
		$key            = ( ( $same_operation && null !== self::$tqh_error ) || ( 'quote' === $operation && '' !== self::$tqh_maps_prepared ) ) && '' !== self::$tqh_key ? self::$tqh_key : wp_generate_uuid4();
		echo '<form method="post" class="tqh-booking-form" action="' . esc_url( self::tqh_url() ) . '">';
		wp_nonce_field( 'tqh_booking_admin', 'tqh_booking_nonce' );
		if ( 'select' !== $operation ) {
			self::tqh_hidden( 'tqh_booking_op', $operation );
		}
		self::tqh_hidden( 'tqh_booking_key', $key );
		if ( isset( self::$tqh_context['record']['id'] ) && in_array( self::$tqh_context['operation'], array( 'schedule', 'reschedule' ), true ) ) {
			self::tqh_hidden( 'tqh_context_mode', self::$tqh_context['operation'] );
			self::tqh_hidden( 'tqh_context_id', self::$tqh_context['record']['id'] );
			self::tqh_hidden( 'tqh_context_revision', self::$tqh_context['expected_revision'] ?? self::$tqh_context['record']['revision'] );
		}
	}

	/**
	 * Emits a complete-form sentinel after all business inputs.
	 *
	 * @since 1.0.0
	 * @param string $label Actual submit action.
	 */
	private static function tqh_close( string $label ): void {
		self::tqh_hidden( 'tqh_booking_complete', '1' );
		echo '<p><button type="submit" class="button button-primary">' . esc_html( $label ) . '</button></p></form>';
	}

	/**
	 * Outputs one escaped native hidden value.
	 *
	 * @since 1.0.0
	 * @param string     $name Fixed input name.
	 * @param string|int $value Native hidden context value.
	 */
	private static function tqh_hidden( string $name, string|int $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
	}

	/**
	 * Builds the fixed calendar URL with escaped output left to its caller.
	 *
	 * @since 1.0.0
	 * @param array $args Optional. Actual navigation/filter parameters.
	 * @param bool  $preserve_context Optional. Retain the validated current calendar scope. Default true.
	 * @return string Native plugin-owned calendar destination.
	 */
	private static function tqh_url( array $args = array(), bool $preserve_context = true ): string {
		return add_query_arg( array_merge( array( 'page' => 'torqueharbor-calendar' ), $preserve_context ? self::$tqh_calendar_context : array(), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Displays the fixed exact monetary amount in its own currency.
	 *
	 * @since 1.0.0
	 * @param int    $minor Actual immutable integer amount.
	 * @param string $currency Actual ISO currency.
	 * @return string Human amount with no floating-point conversion.
	 */
	private static function tqh_money( int $minor, string $currency ): string {
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $currency );
		return null === $exponent ? __( 'Unsupported currency', 'torqueharbor' ) : $currency . ' ' . TQH_Money::tqh_to_decimal( $minor, $exponent );
	}

	/**
	 * Renders actual selection and bounded available-time pages.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_editor(): void {
		$values  = self::$tqh_values;
		$context = self::$tqh_context['record'] ?? null;
		if ( array() === $values && null !== $context && in_array( self::$tqh_context['operation'], array( 'schedule', 'reschedule' ), true ) ) {
			$old_quote = self::$tqh_plugin->tqh_records()->tqh_get_record( 'quote', $context['data']['quote_id'] );
			$values    = is_array( $old_quote ) ? $old_quote['data']['selection'] : array();
			$values    = array_intersect_key( $values, self::tqh_selection_fields() );
			foreach ( $values as $key => $value ) {
				if ( 'bool' === self::tqh_selection_fields()[ $key ]['type'] ) {
					$values[ $key ] = $value ? '1' : '0';
				}
			}
			$values['agreement_accepted'] = '0';
		}
		if ( null !== $context && in_array( self::$tqh_context['operation'], array( 'schedule', 'reschedule' ), true ) ) {
			$values['customer_id'] = $context['customer_id'];
			$values['vehicle_id']  = $context['vehicle_id'];
		}
		$service_id = isset( $values['service_id'] ) && is_scalar( $values['service_id'] ) ? filter_var( $values['service_id'], FILTER_VALIDATE_INT ) : 0;
		$service    = 0 < $service_id ? self::$tqh_plugin->tqh_records()->tqh_get_record( 'service', $service_id ) : null;
		$service    = is_array( $service ) && 0 === $service['archived'] && 'active' === $service['status'] ? $service : null;
		echo '<section class="tqh-panel tqh-booking-editor" id="tqh-booking-editor"><h2>' . esc_html__( 'Schedule a service', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Choose the actual customer, vehicle, service and location. Load service details after changing the service. Available times are previews; confirmation rechecks current prices and capacity. Reviewing configured mobile travel sends the entered address to Google to check the service area and travel charge.', 'torqueharbor' ) . '</p>';
		if ( null !== $context && 'schedule' === self::$tqh_context['operation'] ) {
			echo '<p>' . esc_html__( 'Scheduling this diagnostic request creates a separate service booking. Its original assessment fee remains on the request account.', 'torqueharbor' ) . '</p>';
		}
		self::tqh_open( 'select' );
		$fields    = self::tqh_selection_fields();
		$agreement = $fields['agreement_accepted'];
		unset( $fields['agreement_accepted'], $fields['duration_seconds'] );
		if ( null !== $context && in_array( self::$tqh_context['operation'], array( 'schedule', 'reschedule' ), true ) ) {
			unset( $fields['customer_id'], $fields['vehicle_id'] );
			self::tqh_hidden( 'tqh_selection[customer_id]', $context['customer_id'] );
			self::tqh_hidden( 'tqh_selection[vehicle_id]', $context['vehicle_id'] );
		}
		TQH_Catalog_Form::tqh_render( self::$tqh_plugin, $fields, $values, 'tqh_selection' );
		$choices  = null === $service ? array( 0 ) : ( array() !== $service['data']['duration_choices_seconds'] ? $service['data']['duration_choices_seconds'] : array( $service['data']['duration_seconds'] ) );
		$duration = $values['duration_seconds'] ?? 0;
		if ( is_array( $duration ) ) {
			$parsed   = TQH_Catalog_Form::tqh_parse( array( 'duration_seconds' => $duration ), array( 'duration_seconds' => TQH_Catalog_Selection::tqh_fields()['duration_seconds'] ) );
			$duration = $parsed['duration_seconds'];
		}
		echo '<p><label for="tqh-booking-duration">' . esc_html__( 'Configured service duration', 'torqueharbor' ) . '</label><br><select id="tqh-booking-duration" name="tqh_selection[duration_seconds][value]">';
		foreach ( $choices as $choice ) {
			echo '<option value="' . esc_attr( (string) $choice ) . '" ' . selected( (string) $duration, (string) $choice, false ) . '>' . esc_html( 0 === $choice ? __( 'No scheduled duration', 'torqueharbor' ) : self::tqh_duration_label( $choice ) ) . '</option>';
		}
		echo '</select></p>';
		self::tqh_hidden( 'tqh_selection[duration_seconds][unit]', 'seconds' );
		self::tqh_hidden( 'tqh_agreement_revision', null === $service ? 0 : $service['revision'] );
		if ( null !== $service ) {
			echo '<div class="tqh-booking-service-terms"><h3>' . esc_html( $service['label'] ) . '</h3><p>' . esc_html( $service['data']['agreement'] ) . '</p>';
			TQH_Catalog_Form::tqh_render( self::$tqh_plugin, array( 'agreement_accepted' => $agreement ), $values, 'tqh_selection' );
			echo '</div>';
		}
		self::tqh_control( 'tqh_slot_date', __( 'Find times on this location-local date', 'torqueharbor' ), self::tqh_input( 'tqh_slot_date', INPUT_POST, wp_date( 'Y-m-d' ) ), 'date' );
		if ( null !== $service && 'request' === $service['data']['mode'] ) {
			self::tqh_control( 'tqh_preferred_contact', __( 'Optional preferred contact time with offset (YYYY-MM-DDTHH:MM:SS±HH:MM)', 'torqueharbor' ), self::tqh_input( 'tqh_preferred_contact', INPUT_POST ) );
		}
		self::tqh_hidden( 'tqh_booking_complete', '1' );
		echo '<p class="tqh-booking-actions"><button type="submit" class="button" name="tqh_booking_op" value="select">' . esc_html__( 'Load service details', 'torqueharbor' ) . '</button> ';
		if ( null !== $service && 'request' === $service['data']['mode'] ) {
			echo '<button type="submit" class="button button-primary" name="tqh_booking_op" value="quote">' . esc_html__( 'Review diagnostic request', 'torqueharbor' ) . '</button><span>' . esc_html__( 'No appointment time or occupied slot is created for this request.', 'torqueharbor' ) . '</span>';
		} else {
			echo '<button type="submit" class="button button-primary" name="tqh_booking_op" value="slots">' . esc_html__( 'Find available times', 'torqueharbor' ) . '</button>';
		}
		echo '</p></form>';
		if ( null !== self::$tqh_slots ) {
			$page = self::$tqh_slots;
			echo '<h3>' . esc_html__( 'Available times', 'torqueharbor' ) . '</h3><p>' . esc_html( $page['date'] . ' — ' . $page['timezone'] ) . '</p>';
			if ( array() === $page['slots'] ) {
				echo '<p role="status">' . esc_html__( 'No available times in this checked page. Continue when another page is available, or choose another date.', 'torqueharbor' ) . '</p>';
			} else {
				self::tqh_open( 'quote' );
				self::tqh_hidden_tree( 'tqh_selection', self::$tqh_values );
				self::tqh_hidden( 'tqh_agreement_revision', self::tqh_input( 'tqh_agreement_revision', INPUT_POST, '0' ) );
				self::tqh_hidden( 'tqh_preferred_contact', self::tqh_input( 'tqh_preferred_contact', INPUT_POST ) );
				echo '<fieldset><legend>' . esc_html__( 'Choose a returned time', 'torqueharbor' ) . '</legend>';
				foreach ( $page['slots'] as $slot ) {
					echo '<label class="tqh-booking-slot"><input type="radio" required name="tqh_slot_start" value="' . esc_attr( $slot['start_at'] ) . '"> ' . esc_html( $slot['display_start'] . ' — ' . $slot['display_end'] . ' · ' . ( null === $slot['pricing'] ? __( 'Travel calculated at review', 'torqueharbor' ) : self::tqh_money( $slot['pricing']['known_charges']['gross_minor'], $slot['pricing']['currency'] ) ) ) . '</label>';
				}
				echo '</fieldset>';
				self::tqh_close( __( 'Review selected time', 'torqueharbor' ) );
			}
			if ( null !== $page['next_cursor'] ) {
				self::tqh_open( 'slots' );
				self::tqh_hidden_tree( 'tqh_selection', self::$tqh_values );
				self::tqh_hidden( 'tqh_agreement_revision', self::tqh_input( 'tqh_agreement_revision', INPUT_POST, '0' ) );
				self::tqh_hidden( 'tqh_preferred_contact', self::tqh_input( 'tqh_preferred_contact', INPUT_POST ) );
				self::tqh_hidden( 'tqh_slot_date', $page['date'] );
				self::tqh_hidden( 'tqh_slot_cursor', $page['next_cursor'] );
				self::tqh_close( __( 'Check more times', 'torqueharbor' ) );
			}
		}
		echo '</section>';
	}

	/**
	 * Outputs one labelled native scalar control.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed field name.
	 * @param string $label Translated visible label.
	 * @param string $value Current exact scalar.
	 * @param string $type Optional. Native HTML input type.
	 */
	private static function tqh_control( string $name, string $label, string $value, string $type = 'text' ): void {
		$id = wp_unique_id( 'tqh-booking-' );
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br><input id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( $value ) . '"></p>';
	}

	/**
	 * Retains a bounded typed form tree through actual slot/review submissions.
	 *
	 * @since 1.0.0
	 * @param string $prefix Fixed native name prefix.
	 * @param array  $values Original sanitized form values.
	 */
	private static function tqh_hidden_tree( string $prefix, array $values ): void {
		foreach ( $values as $key => $value ) {
			$name = $prefix . '[' . $key . ']';
			if ( is_array( $value ) ) {
				self::tqh_hidden_tree( $name, $value );
			} elseif ( is_scalar( $value ) ) {
				self::tqh_hidden( $name, (string) $value );
			}
		}
	}

	/**
	 * Presents immutable actual quote facts before a distinct confirmation command.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_review(): void {
		$quote = self::$tqh_quote;
		if ( null === $quote ) {
			return;
		}
		$selection = $quote['selection'];
		$currency  = $quote['pricing']['currency'];
		$location  = self::$tqh_plugin->tqh_records()->tqh_get_record( 'location', $selection['location_id'] );
		$zone      = is_array( $location ) ? $location['data']['timezone'] : 'UTC';
		echo '<section class="tqh-panel tqh-booking-review"><h2>' . esc_html__( 'Review before confirming', 'torqueharbor' ) . '</h2><dl>';
		foreach ( array(
			'customer_id' => 'customer',
			'vehicle_id'  => 'vehicle',
			'service_id'  => 'service',
			'location_id' => 'location',
			'staff_id'    => 'resource',
		) as $key => $type ) {
			$record = 0 < $selection[ $key ] ? self::$tqh_plugin->tqh_records()->tqh_get_record( $type, $selection[ $key ] ) : null;
			if ( is_array( $record ) ) {
				echo '<dt>' . esc_html( self::tqh_record_label( $type ) ) . '</dt><dd>' . esc_html( $record['label'] ) . '</dd>';
			}
		}
		echo '<dt>' . esc_html__( 'Time', 'torqueharbor' ) . '</dt><dd>' . esc_html( '' === $selection['start_at'] ? __( 'Unscheduled diagnostic request', 'torqueharbor' ) : self::tqh_local( $selection['start_at'], $zone ) . ' — ' . self::tqh_local( $quote['end_at'], $zone ) . ' · ' . $zone ) . '</dd><dt>' . esc_html__( 'Quote valid until (UTC)', 'torqueharbor' ) . '</dt><dd>' . esc_html( TQH_Time::tqh_label( $quote['expires_at'], 'UTC' ) ) . '</dd></dl>';
		echo '<table class="widefat striped"><caption>' . esc_html__( 'Current quoted charges', 'torqueharbor' ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'Charge', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Amount', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $quote['pricing']['known_charges']['lines'] as $line ) {
			echo '<tr><td>' . esc_html( $line['label'] ?? __( 'Service charge', 'torqueharbor' ) ) . '</td><td>' . esc_html( self::tqh_money( $line['gross_minor'], $currency ) ) . '</td></tr>';
		}
		echo '</tbody></table><p><strong>' . esc_html__( 'Known total', 'torqueharbor' ) . ': ' . esc_html( self::tqh_money( $quote['pricing']['known_charges']['gross_minor'], $currency ) ) . '</strong></p><p>' . esc_html__( 'For diagnostic requests this is the assessment charge, not the completed repair price. Availability is rechecked when confirming.', 'torqueharbor' ) . '</p>';
		$checkout = $quote['checkout'];
		if ( is_array( $checkout ) ) {
			echo '<p>' . esc_html__( 'Approval', 'torqueharbor' ) . ': ' . esc_html( self::tqh_state_label( $checkout['default_approval'] ) ) . ' · ' . esc_html__( 'Payment method', 'torqueharbor' ) . ': ' . esc_html( self::tqh_state_label( $checkout['payment_mode'] ) ) . ' · ' . esc_html__( 'Required prepayment', 'torqueharbor' ) . ': ' . esc_html( self::tqh_money( $checkout['prepayment_minor'], $currency ) ) . '</p>';
		}
		echo '<p>' . esc_html( $quote['agreement']['text'] ) . '</p>';
		if ( 'available' !== $quote['availability']['state'] && ! ( 'not_applicable' === $quote['availability']['state'] && '' === $selection['start_at'] ) ) {
			echo '<p role="alert">' . esc_html__( 'This quote is not currently available for confirmation. Choose new service details or another time.', 'torqueharbor' ) . '</p></section>';
			return;
		}
		self::tqh_open( 'confirm' );
		self::tqh_hidden( 'tqh_quote_id', $quote['id'] );
		self::tqh_hidden( 'tqh_quote_revision', 'confirm' === self::$tqh_operation && null !== self::$tqh_error ? self::tqh_input( 'tqh_quote_revision', INPUT_POST, '0' ) : $quote['revision'] );
		if ( 'reschedule' === ( self::$tqh_context['operation'] ?? '' ) ) {
			self::tqh_control( 'tqh_reason', __( 'Reason for rescheduling', 'torqueharbor' ), self::tqh_input( 'tqh_reason', INPUT_POST ) );
		} else {
			if ( ! empty( $checkout['allow_tips'] ) ) {
				self::tqh_control( 'tqh_tip', __( 'Optional tip', 'torqueharbor' ) . ' (' . $currency . ')', self::tqh_input( 'tqh_tip', INPUT_POST, '0' ) );
			}
			self::tqh_control( 'tqh_symptoms', __( 'Reported symptoms or assessment notes', 'torqueharbor' ), self::tqh_input( 'tqh_symptoms', INPUT_POST ) );
			$definitions = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Fields::tqh_definitions( $unit, 'booking' ) );
			if ( is_wp_error( $definitions ) ) {
				echo '<p role="alert">' . esc_html( $definitions->get_error_message() ) . '</p></form></section>';
				return;
			}
			TQH_Field_Form::tqh_render(
				$definitions,
				'booking',
				array( $selection['service_id'] ),
				self::$tqh_answers,
				'tqh_booking_answers',
				true,
				false,
				static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $selection ): void {
					TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $selection['customer_id'], $selection['vehicle_id'] );
				}
			);
		}
		self::tqh_close( __( 'Confirm this quote', 'torqueharbor' ) );
		echo '<p>' . esc_html__( 'A policy, price, contact, service or capacity change may require a fresh quote. Payment is not collected by this confirmation form.', 'torqueharbor' ) . '</p></section>';
	}

	/**
	 * Formats one actual UTC instant in an explicit location time zone and offset.
	 *
	 * @since 1.0.0
	 * @param string $utc Actual canonical UTC instant.
	 * @param string $zone Actual IANA location time zone.
	 * @return string Offset-bearing local time.
	 */
	private static function tqh_local( string $utc, string $zone ): string {
		return TQH_Time::tqh_label( $utc, $zone );
	}

	/**
	 * Labels an actual configured duration without changing its integer value.
	 *
	 * @since 1.0.0
	 * @param int $seconds Actual configured duration.
	 * @return string Human hours, minutes or seconds.
	 */
	private static function tqh_duration_label( int $seconds ): string {
		if ( 0 === $seconds % 3600 ) {
			$count = intdiv( $seconds, 3600 );
			/* translators: %d: Configured number of hours. */
			return sprintf( _n( '%d hour', '%d hours', $count, 'torqueharbor' ), $count );
		}
		if ( 0 === $seconds % 60 ) {
			$count = intdiv( $seconds, 60 );
			/* translators: %d: Configured number of minutes. */
			return sprintf( _n( '%d minute', '%d minutes', $count, 'torqueharbor' ), $count );
		}
		/* translators: %d: Configured number of seconds. */
		return sprintf( _n( '%d second', '%d seconds', $seconds, 'torqueharbor' ), $seconds );
	}

	/**
	 * Returns established translated labels for fixed relationship types.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed actual record type.
	 * @return string Customer-facing relationship label.
	 */
	private static function tqh_record_label( string $type ): string {
		$labels = array(
			'customer' => __( 'Customer', 'torqueharbor' ),
			'vehicle'  => __( 'Vehicle', 'torqueharbor' ),
			'service'  => __( 'Service', 'torqueharbor' ),
			'location' => __( 'Location', 'torqueharbor' ),
			'resource' => __( 'Staff or resource', 'torqueharbor' ),
		);
		return $labels[ $type ] ?? __( 'Record', 'torqueharbor' );
	}

	/**
	 * Translates the fixed domain states using established customer terminology.
	 *
	 * @since 1.0.0
	 * @param string $state Actual persisted domain state.
	 * @return string Human state label, with a truthful unknown fallback.
	 */
	private static function tqh_state_label( string $state ): string {
		$labels = array(
			'requested'   => __( 'Requested', 'torqueharbor' ),
			'scheduled'   => __( 'Scheduled', 'torqueharbor' ),
			'in_progress' => __( 'In progress', 'torqueharbor' ),
			'completed'   => __( 'Completed', 'torqueharbor' ),
			'canceled'    => __( 'Canceled', 'torqueharbor' ),
			'rejected'    => __( 'Rejected', 'torqueharbor' ),
			'expired'     => __( 'Expired', 'torqueharbor' ),
			'no_show'     => __( 'No-show', 'torqueharbor' ),
			'approved'    => __( 'Approved', 'torqueharbor' ),
			'pending'     => __( 'Pending approval', 'torqueharbor' ),
			'held'        => __( 'Temporary hold', 'torqueharbor' ),
			'confirmed'   => __( 'Confirmed', 'torqueharbor' ),
			'started'     => __( 'Started', 'torqueharbor' ),
			'released'    => __( 'Released', 'torqueharbor' ),
			'none'        => __( 'No capacity reserved', 'torqueharbor' ),
			'offline'     => __( 'Pay offline', 'torqueharbor' ),
			'online'      => __( 'Pay online', 'torqueharbor' ),
		);
		return $labels[ $state ] ?? __( 'Unknown state; review required', 'torqueharbor' );
	}
	/**
	 * Returns only the actual calendar's fixed native filter schema.
	 *
	 * @since 1.0.0
	 * @return array Typed date/view/location/resource/status/search controls.
	 */
	private static function tqh_filter_fields(): array {
		$zone  = wp_timezone_string();
		$zones = DateTimeZone::listIdentifiers();
		return array(
			'view'        => TQH_Catalog_Values::tqh_enum( __( 'Calendar view', 'torqueharbor' ), array( 'day', 'week', 'list' ), 'week' ),
			'date'        => array_merge( TQH_Catalog_Values::tqh_text( __( 'Starting date (YYYY-MM-DD)', 'torqueharbor' ), 10, false, true ), array( 'default' => wp_date( 'Y-m-d' ) ) ),
			'timezone'    => TQH_Catalog_Values::tqh_enum( __( 'Calendar time zone; a selected location uses its own time zone', 'torqueharbor' ), $zones, in_array( $zone, $zones, true ) ? $zone : 'UTC' ),
			'location_id' => array_merge(
				TQH_Catalog_Values::tqh_int( __( 'Location', 'torqueharbor' ), 0, PHP_INT_MAX ),
				array(
					'record_type'  => 'location',
					'lookup_scope' => 'booking',
				)
			),
			'resource_id' => array_merge(
				TQH_Catalog_Values::tqh_int( __( 'Resource', 'torqueharbor' ), 0, PHP_INT_MAX ),
				array(
					'record_type'  => 'resource',
					'lookup_scope' => 'booking',
				)
			),
			'staff_id'    => array_merge(
				TQH_Catalog_Values::tqh_int( __( 'Staff resource', 'torqueharbor' ), 0, PHP_INT_MAX ),
				array(
					'record_type'  => 'resource',
					'lookup_scope' => 'booking',
				)
			),
			'status'      => TQH_Catalog_Values::tqh_enum( __( 'Operational status', 'torqueharbor' ), array( 'all', 'scheduled', 'in_progress', 'completed', 'canceled', 'rejected', 'expired', 'no_show' ), 'all' ),
			'search'      => TQH_Catalog_Values::tqh_text( __( 'Search service, customer, vehicle, plate or VIN', 'torqueharbor' ), 200 ),
		);
	}

	/**
	 * Reads the exact same typed filters for screen, print and CSV.
	 *
	 * @since 1.0.0
	 * @return array Canonical validated calendar criteria.
	 */
	private static function tqh_filters(): array {
		return TQH_Catalog_Form::tqh_parse( self::tqh_tree( 'tqh_filters', INPUT_GET ), self::tqh_filter_fields() );
	}

	/**
	 * Displays actual current day/week/list results and unambiguous pagination.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_calendar(): void {
		$filters = self::tqh_filters();
		$offset  = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_offset', INPUT_GET, '0' ) );
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Operational calendar', 'torqueharbor' ) . '</h2><form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		self::tqh_hidden( 'page', 'torqueharbor-calendar' );
		TQH_Catalog_Form::tqh_render( self::$tqh_plugin, self::tqh_filter_fields(), $filters, 'tqh_filters' );
		echo '<p><button class="button button-primary" type="submit">' . esc_html__( 'Apply filters', 'torqueharbor' ) . '</button> <a class="button" href="' . esc_url( self::tqh_url( array(), false ) ) . '">' . esc_html__( 'Reset filters', 'torqueharbor' ) . '</a></p></form>';
		$page = TQH_Booking_Calendar::tqh_query( $filters, TQH_Actor::tqh_current_user(), 50, $offset );
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p></section>';
			return;
		}
		self::$tqh_calendar_context = array(
			'tqh_filters' => $page['filters'],
			'tqh_offset'  => $page['offset'],
		);
		/* translators: 1: Current page count, 2: Total matching bookings. */
		echo '<p>' . esc_html( TQH_Time::tqh_day( $page['days'][0] ) . ' — ' . TQH_Time::tqh_day( $page['days'][ count( $page['days'] ) - 1 ] ) . ' · ' . $page['filters']['timezone'] ) . '</p><p>' . esc_html( sprintf( __( 'Showing %1$d of %2$d matching bookings.', 'torqueharbor' ), count( $page['items'] ), $page['total'] ) ) . '</p>';
		self::tqh_table( $page, true );
		$args = array( 'tqh_filters' => $page['filters'] );
		if ( 0 < $offset ) {
			echo '<a class="button" href="' . esc_url( self::tqh_url( $args + array( 'tqh_offset' => max( 0, $offset - 50 ) ) ) ) . '">' . esc_html__( 'Previous page', 'torqueharbor' ) . '</a> ';
		}
		if ( $offset + 50 < $page['total'] ) {
			echo '<a class="button" href="' . esc_url( self::tqh_url( $args + array( 'tqh_offset' => TQH_Money::tqh_add( $offset, 50, PHP_INT_MAX ) ) ) ) . '">' . esc_html__( 'Next page', 'torqueharbor' ) . '</a> ';
		}
		foreach ( array(
			'print' => __( 'Print all matching bookings', 'torqueharbor' ),
			'csv'   => __( 'CSV all matching bookings', 'torqueharbor' ),
		) as $format => $label ) {
			$url = add_query_arg(
				array(
					'action'      => 'tqh_booking_export',
					'tqh_format'  => $format,
					'tqh_filters' => $page['filters'],
					'tqh_offset'  => $offset,
				),
				admin_url( 'admin-post.php' )
			);
			echo '<a class="button" href="' . esc_url( wp_nonce_url( $url, 'tqh_booking_export' ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '</section>';
	}

	/**
	 * Renders the same canonical page for the native screen and printable document.
	 *
	 * @since 1.0.0
	 * @param array $page Exact actual query result including days and effective filters.
	 * @param bool  $links Whether actual booking detail links are appropriate.
	 */
	private static function tqh_table( array $page, bool $links ): void {
		echo '<div class="tqh-booking-table"><table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Local time', 'torqueharbor' ), __( 'Service', 'torqueharbor' ), __( 'Customer', 'torqueharbor' ), __( 'Vehicle', 'torqueharbor' ), __( 'Operation', 'torqueharbor' ), __( 'Approval', 'torqueharbor' ), __( 'Occupancy', 'torqueharbor' ), __( 'Amount due', 'torqueharbor' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$groups = 'list' === $page['filters']['view'] ? array( '' ) : $page['days'];
		foreach ( $groups as $day ) {
			if ( '' !== $day ) {
				echo '<tr class="tqh-booking-day"><th colspan="8" scope="rowgroup">' . esc_html( TQH_Time::tqh_day( $day ) ) . '</th></tr>';
			}
			$shown = false;
			foreach ( $page['items'] as $item ) {
				$day_end = '' === $day ? '' : ( new DateTimeImmutable( $day, new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';
				if ( '' !== $day && ( substr( $item['local_start'], 0, 19 ) >= $day_end || substr( $item['local_end'], 0, 19 ) <= $day . ' 00:00:00' ) ) {
					continue;
				}
				$shown = true;
				echo '<tr><td>' . esc_html( $item['display_start'] . ' — ' . $item['display_end'] ) . '</td><td>';
				if ( $links ) {
					echo '<a href="' . esc_url(
						self::tqh_url(
							array(
								'tqh_booking' => $item['id'],
								'tqh_type'    => 'booking',
							)
						)
					) . '">' . esc_html( $item['label'] ) . '</a>';
				} else {
					echo esc_html( $item['label'] );
				}
				echo '</td><td>' . esc_html( $item['customer_label'] ) . '</td><td>' . esc_html( $item['vehicle_label'] ) . '</td><td>' . esc_html( self::tqh_state_label( $item['status'] ) ) . '</td><td>' . esc_html( self::tqh_state_label( $item['approval'] ) ) . '</td><td>' . esc_html( self::tqh_state_label( $item['occupancy'] ) ) . '</td><td>' . esc_html( self::tqh_money( $item['balance']['due_minor'], $item['balance']['currency'] ) ) . '</td></tr>';
			}
			if ( ! $shown ) {
				echo '<tr><td colspan="8">' . esc_html__( 'No matching bookings on this result page.', 'torqueharbor' ) . '</td></tr>';
			}
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Displays actual current record, financial facts and allowed operational actions.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_details(): void {
		$context = self::$tqh_context['record'] ?? null;
		if ( null === $context ) {
			return;
		}
		$actor   = TQH_Actor::tqh_current_user();
		$current = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $context, $actor ): array {
				$record = TQH_Bookings::tqh_access( $unit, $context['type'], $context['id'], $actor );
				return array(
					'record'     => $record,
					'customer'   => $unit->tqh_get_record( 'customer', $record['customer_id'] ),
					'vehicle'    => $unit->tqh_get_record( 'vehicle', $record['vehicle_id'] ),
					'projection' => TQH_Bookings::tqh_projection( $unit, $record ),
					'events'     => $unit->tqh_find_records(
						'booking_event',
						array(
							'parent_id' => $record['id'],
							'order_by'  => 'created_at',
							'order'     => 'DESC',
						),
						20
					),
				);
			}
		);
		if ( is_wp_error( $current ) ) {
			echo '<p role="alert">' . esc_html( $current->get_error_message() ) . '</p>';
			return;
		}
		$record  = $current['record'];
		$item    = $current['projection'];
		$balance = $item['balance'];
		echo '<section class="tqh-panel"><h2>' . esc_html( $record['label'] ) . '</h2><dl class="tqh-booking-state">';
		foreach ( array(
			__( 'Customer', 'torqueharbor' )             => $current['customer']['label'] ?? __( 'Unavailable customer', 'torqueharbor' ),
			__( 'Vehicle', 'torqueharbor' )              => $current['vehicle']['label'] ?? __( 'Unavailable vehicle', 'torqueharbor' ),
			__( 'Starts at (UTC)', 'torqueharbor' )      => null === $record['start_at'] ? __( 'Unscheduled', 'torqueharbor' ) : TQH_Time::tqh_label( $record['start_at'], 'UTC' ),
			__( 'Ends at (UTC)', 'torqueharbor' )        => null === $record['end_at'] ? __( 'Unscheduled', 'torqueharbor' ) : TQH_Time::tqh_label( $record['end_at'], 'UTC' ),
			__( 'Operation', 'torqueharbor' )            => self::tqh_state_label( $item['status'] ),
			__( 'Approval', 'torqueharbor' )             => self::tqh_state_label( $item['approval'] ),
			__( 'Occupancy', 'torqueharbor' )            => self::tqh_state_label( $item['occupancy'] ),
			__( 'Total', 'torqueharbor' )                => self::tqh_money( $balance['total_minor'], $balance['currency'] ),
			__( 'Paid', 'torqueharbor' )                 => self::tqh_money( $balance['paid_minor'], $balance['currency'] ),
			__( 'Amount due', 'torqueharbor' )           => self::tqh_money( $balance['due_minor'], $balance['currency'] ),
			__( 'Prepayment still due', 'torqueharbor' ) => self::tqh_money( $balance['prepayment_due_minor'], $balance['currency'] ),
		) as $label => $value ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>';
		}
		echo '</dl>';
		if ( '' !== ( $record['data']['symptoms'] ?? '' ) ) {
			echo '<h3>' . esc_html__( 'Reported symptoms or assessment notes', 'torqueharbor' ) . '</h3><p>' . nl2br( esc_html( $record['data']['symptoms'] ) ) . '</p>';
		}
		if ( null !== $item['hold_expires_at'] ) {
			echo '<p>' . esc_html__( 'Temporary hold expires at (UTC)', 'torqueharbor' ) . ': ' . esc_html( TQH_Time::tqh_label( $item['hold_expires_at'], 'UTC' ) ) . '</p>';
		}
		$actions = array();
		if ( in_array( $record['status'], array( 'requested', 'scheduled' ), true ) ) {
			$actions['cancel'] = __( 'Cancel', 'torqueharbor' );
			if ( 'pending' === $item['approval'] && 'expired' !== $item['occupancy'] ) {
				$actions += array(
					'approve' => __( 'Approve', 'torqueharbor' ),
					'reject'  => __( 'Reject', 'torqueharbor' ),
				);
			}
		}
		if ( 'booking' === $record['type'] && 'scheduled' === $item['status'] ) {
			if ( 'approved' === $item['approval'] && 'confirmed' === $item['occupancy'] && 0 === $balance['prepayment_due_minor'] ) {
				$actions['start'] = __( 'Start appointment', 'torqueharbor' );
			}
			if ( $record['start_at'] <= gmdate( 'Y-m-d H:i:s' ) && in_array( $item['occupancy'], array( 'held', 'confirmed' ), true ) ) {
				$actions['no_show'] = __( 'Record no-show', 'torqueharbor' );
			}
		}
		if ( 'in_progress' === $item['status'] ) {
			$actions['complete'] = __( 'Complete appointment', 'torqueharbor' );
		}
		foreach ( $actions as $operation => $label ) {
			self::tqh_open( $operation );
			self::tqh_hidden( 'tqh_record_id', $record['id'] );
			self::tqh_hidden( 'tqh_record_revision', null !== self::$tqh_error && self::$tqh_operation === $operation ? self::tqh_input( 'tqh_record_revision', INPUT_POST ) : $record['revision'] );
			self::tqh_hidden( 'tqh_record_type', $record['type'] );
			self::tqh_control( 'tqh_reason', __( 'Reason or operational note', 'torqueharbor' ), self::$tqh_operation === $operation ? self::tqh_input( 'tqh_reason', INPUT_POST ) : '' );
			self::tqh_close( $label );
		}
		if ( in_array( $record['status'], array( 'requested', 'scheduled' ), true ) && 'pending' === $item['approval'] && 'expired' !== $item['occupancy'] ) {
			self::tqh_open( 'action_links' );
			self::tqh_hidden( 'tqh_record_id', $record['id'] );
			self::tqh_hidden( 'tqh_record_revision', $record['revision'] );
			self::tqh_hidden( 'tqh_record_type', $record['type'] );
			self::tqh_close( __( 'Email approval and rejection links to me', 'torqueharbor' ) );
		}
		$workflow = 'assessment_request' === $record['type'] && 'requested' === $item['status'] ? 'schedule' : ( 'booking' === $record['type'] && 'scheduled' === $item['status'] ? 'reschedule' : '' );
		if ( '' !== $workflow ) {
			echo '<a class="button" href="' . esc_url(
				self::tqh_url(
					array(
						'tqh_booking'  => $record['id'],
						'tqh_type'     => $record['type'],
						'tqh_workflow' => $workflow,
					)
				) . '#tqh-booking-editor'
			) . '">' . esc_html( 'schedule' === $workflow ? __( 'Schedule this request', 'torqueharbor' ) : __( 'Choose a new time and quote', 'torqueharbor' ) ) . '</a>';
		}
		echo '<p>' . esc_html__( 'Canceling does not create a refund. Completing an appointment does not record a completed repair or maintenance history.', 'torqueharbor' ) . '</p><h3>' . esc_html__( 'Latest operational history', 'torqueharbor' ) . '</h3><ol>';
		foreach ( $current['events'] as $event ) {
			echo '<li>' . esc_html( TQH_Time::tqh_label( $event['start_at'], 'UTC' ) . ' UTC · ' . str_replace( '_', ' ', $event['code'] ) . ' · ' . ( $event['data']['details']['reason'] ?? '' ) ) . '</li>';
		}
		echo '</ol></section>';
	}

	/**
	 * Keeps unscheduled diagnostic requests in an actual paginated queue.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_requests(): void {
		$offset = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_request_offset', INPUT_GET, '0' ) );
		$page   = self::$tqh_plugin->tqh_records()->tqh_query_records(
			'assessment_request',
			array(
				'archived' => 0,
				'status'   => 'requested',
				'order_by' => 'created_at',
				'order'    => 'DESC',
			),
			20,
			$offset
		);
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Unscheduled diagnostic requests', 'torqueharbor' ) . '</h2>';
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p></section>';
			return;
		}
		echo '<ul>';
		foreach ( $page['items'] as $record ) {
			$customer = self::$tqh_plugin->tqh_records()->tqh_get_record( 'customer', $record['customer_id'] );
			echo '<li><a href="' . esc_url(
				self::tqh_url(
					array(
						'tqh_booking' => $record['id'],
						'tqh_type'    => 'assessment_request',
					)
				)
			) . '">' . esc_html( $record['label'] . ' · ' . ( is_array( $customer ) ? $customer['label'] : __( 'Unavailable customer', 'torqueharbor' ) ) . ' · ' . TQH_Time::tqh_label( $record['created_at'], 'UTC' ) . ' UTC' ) . '</a></li>';
		}
		/* translators: %d: Total current unscheduled requests. */
		echo '</ul><p>' . esc_html( sprintf( __( '%d unscheduled requests match this queue.', 'torqueharbor' ), $page['total'] ) ) . '</p>';
		if ( 0 < $offset ) {
			echo '<a class="button" href="' . esc_url( self::tqh_url( array( 'tqh_request_offset' => max( 0, $offset - 20 ) ) ) ) . '">' . esc_html__( 'Previous requests', 'torqueharbor' ) . '</a> ';
		}
		if ( $offset + 20 < $page['total'] ) {
			echo '<a class="button" href="' . esc_url( self::tqh_url( array( 'tqh_request_offset' => TQH_Money::tqh_add( $offset, 20, PHP_INT_MAX ) ) ) ) . '">' . esc_html__( 'Next requests', 'torqueharbor' ) . '</a>';
		}
		echo '</section>';
	}

	/**
	 * Renders actual policy choices in human duration, money and percentage units.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_policy(): void {
		$policy = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Booking_Policy::tqh_current( $unit ) );
		if ( is_wp_error( $policy ) ) {
			echo '<p role="alert">' . esc_html( $policy->get_error_message() ) . '</p>';
			return;
		}
		$values = 'policy' === self::$tqh_operation && null !== self::$tqh_error ? array_merge( $policy['data'], self::tqh_tree( 'tqh_policy' ) ) : $policy['data'];
		$fields = TQH_Booking_Policy::tqh_fields();
		unset( $fields['prepayment_value'] );
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $values['prepayment_currency'] );
		$fixed    = $values['fixed_amount'] ?? ( 'fixed' === $values['prepayment_kind'] && null !== $exponent ? TQH_Money::tqh_to_decimal( $policy['data']['prepayment_value'], $exponent ) : '0' );
		$percent  = $values['percent_amount'] ?? ( 'percent' === $values['prepayment_kind'] ? TQH_Money::tqh_to_decimal( $policy['data']['prepayment_value'], 2 ) : '0' );
		echo '<section class="tqh-panel tqh-booking-policy"><h2>' . esc_html__( 'Booking policy', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Defaults apply to new quotes and bookings. Existing bookings retain their saved policy. Changed contact details require verification; Always requires a fresh verification for each customer booking. Authorized staff can create bookings manually.', 'torqueharbor' ) . '</p>';
		self::tqh_open( 'policy' );
		self::tqh_hidden( 'tqh_policy_id', 'policy' === self::$tqh_operation && null !== self::$tqh_error ? self::tqh_input( 'tqh_policy_id', INPUT_POST, '0' ) : $policy['id'] );
		self::tqh_hidden( 'tqh_policy_revision', 'policy' === self::$tqh_operation && null !== self::$tqh_error ? self::tqh_input( 'tqh_policy_revision', INPUT_POST, '0' ) : $policy['revision'] );
		TQH_Catalog_Form::tqh_render( self::$tqh_plugin, $fields, $values, 'tqh_policy' );
		echo '<div data-tqh-prepayment="fixed">';
		self::tqh_control( 'tqh_policy[fixed_amount]', __( 'Fixed prepayment amount in the selected currency', 'torqueharbor' ), $fixed );
		echo '</div><div data-tqh-prepayment="percent">';
		self::tqh_control( 'tqh_policy[percent_amount]', __( 'Prepayment percentage (0–100)', 'torqueharbor' ), $percent );
		echo '</div><p>' . esc_html__( 'Fixed prepayment is not converted between currencies. It must match the actual quote currency. A zero customer limit is unlimited. Duration controls use the selected unit; the hold must remain between 1 and 30 minutes.', 'torqueharbor' ) . '</p>';
		self::tqh_close( __( 'Save booking policy', 'torqueharbor' ) );
		echo '</section>';
	}

	/**
	 * Exports all matching bookings through the canonical single-snapshot query.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_export(): void {
		if ( ! current_user_can( 'tqh_manage_bookings' ) ) {
			wp_die( esc_html__( 'You cannot export bookings.', 'torqueharbor' ) );
		}
		check_admin_referer( 'tqh_booking_export' );
		try {
			$format = self::tqh_input( 'tqh_format', INPUT_GET );
			$page   = TQH_Booking_Calendar::tqh_query_all( self::tqh_filters(), TQH_Actor::tqh_current_user() );
			if ( is_wp_error( $page ) || ! in_array( $format, array( 'csv', 'print' ), true ) ) {
				wp_die( esc_html__( 'The filtered booking page could not be exported.', 'torqueharbor' ) );
			}
			nocache_headers();
			if ( 'print' === $format ) {
				header( 'Content-Type: text/html; charset=UTF-8' );
				wp_enqueue_style( 'tqh-booking-print', TQH_URL . 'assets/css/tqh-booking-admin.css', array(), TQH_VERSION );
				echo '<!doctype html><html ';
				language_attributes();
				echo '><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>' . esc_html__( 'TorqueHarbor booking calendar', 'torqueharbor' ) . '</title>';
				wp_print_styles( 'tqh-booking-print' );
				/* translators: %d: Total bookings in this complete filtered export. */
				echo '</head><body class="tqh-booking-print"><main><h1>' . esc_html__( 'Booking calendar — all matching bookings', 'torqueharbor' ) . '</h1><p>' . esc_html( TQH_Time::tqh_day( $page['days'][0] ) . ' — ' . TQH_Time::tqh_day( $page['days'][ count( $page['days'] ) - 1 ] ) . ' · ' . $page['filters']['timezone'] ) . '</p><p>' . esc_html( sprintf( __( '%d matching bookings. Use your browser Print command.', 'torqueharbor' ), $page['total'] ) ) . '</p>';
				self::tqh_table( $page, false );
				echo '</main></body></html>';
				exit;
			}
			header( 'Content-Type: text/csv; charset=UTF-8' );
			header( 'Content-Disposition: attachment; filename="torqueharbor-bookings.csv"' );
			$stream = fopen( 'php://output', 'wb' );
			if ( false === $stream ) {
				wp_die( esc_html__( 'The CSV output could not be opened.', 'torqueharbor' ) );
			}
			fputcsv( $stream, array_map( array( __CLASS__, 'tqh_csv_cell' ), array( 'Scope', 'All matching bookings', 'Rows', count( $page['items'] ), 'Total matching', $page['total'], 'Time zone', $page['filters']['timezone'], 'From date', TQH_Time::tqh_day( $page['days'][0] ), 'Through date', TQH_Time::tqh_day( $page['days'][ count( $page['days'] ) - 1 ] ) ) ), ',', '"', '' );
			fputcsv( $stream, array( 'Start local', 'End local', 'Service', 'Customer', 'Vehicle', 'Operation', 'Approval', 'Occupancy', 'Currency', 'Due' ), ',', '"', '' );
			foreach ( $page['items'] as $item ) {
				$values = array( $item['display_start'], $item['display_end'], $item['label'], $item['customer_label'], $item['vehicle_label'], self::tqh_state_label( $item['status'] ), self::tqh_state_label( $item['approval'] ), self::tqh_state_label( $item['occupancy'] ), $item['balance']['currency'], TQH_Money::tqh_to_decimal( $item['balance']['due_minor'], $item['balance']['exponent'] ) );
				fputcsv( $stream, array_map( array( __CLASS__, 'tqh_csv_cell' ), $values ), ',', '"', '' );
			}
			// This response exits immediately; PHP closes its output stream at exit.
			exit;
		} catch ( TQH_Domain_Exception $failure ) {
			wp_die( esc_html( $failure->getMessage() ) );
		}
	}

	/**
	 * Prevents spreadsheet formula evaluation without altering normal labels.
	 *
	 * @since 1.0.0
	 * @param string $value Actual exported human label.
	 * @return string Safe CSV cell before native CSV quoting.
	 */
	public static function tqh_csv_cell( string $value ): string {
		return 1 === preg_match( '/^[\x00-\x20]*[=+@-]|^[\t\r\n]/', $value ) ? "'" . $value : $value;
	}
	/**
	 * Retains a prepared mobile request before executing its original command.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private static function tqh_maps_review(): void {
		if ( '' === self::$tqh_maps_prepared ) {
			return;
		}
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Review mobile travel', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'The address review is prepared. Request the current quote below. Retry this same form after an uncertain response; start a new review if the address or service choices change.', 'torqueharbor' ) . '</p>';
		self::tqh_open( 'quote' );
		self::tqh_hidden_tree( 'tqh_selection', self::$tqh_values );
		self::tqh_hidden( 'tqh_maps_prepared', self::$tqh_maps_prepared );
		foreach ( array( 'tqh_agreement_revision', 'tqh_slot_start', 'tqh_preferred_contact' ) as $field ) {
			self::tqh_hidden( $field, self::tqh_input( $field, INPUT_POST ) );
		}
		self::tqh_close( __( 'Show current quote', 'torqueharbor' ) );
		echo '<p><a href="' . esc_url( self::tqh_url() ) . '">' . esc_html__( 'Start a new review', 'torqueharbor' ) . '</a></p>';
		echo '</section>';
	}
}
