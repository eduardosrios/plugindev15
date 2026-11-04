<?php
/**
 * Diagnostic lead context, explicit conversion and bounded personal-data retention.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps intake context linked through a deliberate conversion.
 *
 * @since 1.0.0
 */
final class TQH_Leads {
	/**
	 * Unconverted lead personal-data retention in days.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const TQH_RETENTION_DAYS = 30;

	/**
	 * Initialized shared services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers actual lead commands and the bounded retention job.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'init', array( __CLASS__, 'tqh_schedule_retention' ) );
		add_action( 'tqh_lead_retention', array( __CLASS__, 'tqh_run_retention' ) );
	}

	/**
	 * Registers lead-specific guarded mutations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared dispatcher.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'leads.save', array( __CLASS__, 'tqh_save' ), array( __CLASS__, 'tqh_authorize_intake' ) );
		$bus->tqh_register( 'leads.convert', array( __CLASS__, 'tqh_convert' ), array( 'TQH_Customers', 'tqh_authorize_manage' ) );
		$bus->tqh_register( 'leads.archive', array( __CLASS__, 'tqh_archive' ), array( 'TQH_Customers', 'tqh_authorize_manage' ) );
		$bus->tqh_register( 'leads.retain', array( __CLASS__, 'tqh_retain' ), array( __CLASS__, 'tqh_authorize_retention' ) );
	}

	/**
	 * Allows managers, authenticated customer intake or an internally verified form actor.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed intake fields.
	 * @param TQH_Actor $actor Trusted identity supplied by the actual boundary.
	 * @return true|WP_Error Initial authorization; current linked ownership is checked in the command.
	 */
	public static function tqh_authorize_intake( array $payload, TQH_Actor $actor ) {
		if ( $actor->tqh_can( 'tqh_manage_customers' ) ) {
			return true;
		}
		$context = $actor->tqh_context();
		if ( ! isset( $payload['id'] ) && ( 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && isset( $context['fingerprint'] ) && '' !== $context['fingerprint'] ) ) ) {
			return true;
		}
		return new WP_Error( 'tqh_lead_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change this lead.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Saves diagnostic context without accepting another customer's identifiers from guests.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Typed contact, symptoms and optional selected service/owned vehicle.
	 * @param TQH_Actor        $actor Trusted requesting identity.
	 * @return array Saved lead, retaining original context on partial updates.
	 * @throws TQH_Domain_Exception When contact, link, revision or actor values are invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id       = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( 'lead', $id ) : null;
		$manager  = $actor->tqh_can( 'tqh_manage_customers' );
		if ( ( 0 < $id && null === $existing ) || ( null !== $existing && ( ! $manager || in_array( $existing['status'], array( 'converted', 'anonymized' ), true ) ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_unavailable', TQH_Guarded_Messages::tqh_get( 'The lead cannot be changed.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$allowed = array( 'id', 'revision', 'name', 'email', 'phone', 'symptoms', 'service_id', 'customer_id', 'vehicle_id', 'consent_marketing', 'booking_answers' );
		if ( $manager ) {
			$allowed[] = 'notes';
			$allowed[] = 'status';
		}
		if ( array_diff( array_keys( $payload ), $allowed ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_field', TQH_Guarded_Messages::tqh_get( 'The lead form contains an unsupported field.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$authorization = self::tqh_authorize_intake( $payload, $actor );
		if ( is_wp_error( $authorization ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change this lead.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$data = null === $existing ? array( 'consent_marketing' => false ) : $existing['data'];
		foreach ( array(
			'name'     => 200,
			'email'    => 254,
			'phone'    => 64,
			'symptoms' => 10000,
			'notes'    => 20000,
		) as $field => $limit ) {
			if ( array_key_exists( $field, $payload ) ) {
				$data[ $field ] = TQH_Customers::tqh_text( $payload[ $field ], $limit, in_array( $field, array( 'symptoms', 'notes' ), true ) );
			}
		}
		if ( ! isset( $data['name'] ) || '' === $data['name'] || ( empty( $data['email'] ) && empty( $data['phone'] ) ) || ( isset( $data['email'] ) && '' !== $data['email'] && ! TQH_Guarded_Text::tqh_email( $data['email'] ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_contact', TQH_Guarded_Messages::tqh_get( 'Enter a name and a valid email address or phone number.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( array_key_exists( 'consent_marketing', $payload ) ) {
			if ( ! is_bool( $payload['consent_marketing'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_lead_consent', TQH_Guarded_Messages::tqh_get( 'Choose a valid marketing consent value.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['consent_marketing'] = $payload['consent_marketing'];
		}
		if ( array_key_exists( 'booking_answers', $payload ) ) {
			$data['booking_answers'] = TQH_Customers::tqh_custom_fields( $payload['booking_answers'] );
		}
		$customer_id = array_key_exists( 'customer_id', $payload ) ? TQH_Customers::tqh_optional_id( $payload, 'customer_id' ) : ( null === $existing ? 0 : $existing['customer_id'] );
		$vehicle_id  = array_key_exists( 'vehicle_id', $payload ) ? TQH_Customers::tqh_optional_id( $payload, 'vehicle_id' ) : ( null === $existing ? 0 : $existing['vehicle_id'] );
		$customer    = 0 < $customer_id ? $unit->tqh_get_record( 'customer', $customer_id ) : null;
		if ( 0 < $customer_id && ( null === $customer || 1 === $customer['archived'] || ( ! $manager && ( 0 >= $actor->tqh_user_id() || $customer['owner_id'] !== $actor->tqh_user_id() ) ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_customer', TQH_Guarded_Messages::tqh_get( 'Choose an active customer profile that you can manage.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		if ( 0 < $vehicle_id ) {
			$vehicle = $unit->tqh_get_record( 'vehicle', $vehicle_id );
			if ( null === $vehicle || 1 === $vehicle['archived'] || 0 === $customer_id || $vehicle['customer_id'] !== $customer_id ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_lead_vehicle', TQH_Guarded_Messages::tqh_get( 'Choose a vehicle owned by the selected customer.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
		}
		if ( array_key_exists( 'service_id', $payload ) ) {
			$service_id = TQH_Customers::tqh_optional_id( $payload, 'service_id' );
			$service    = 0 < $service_id ? $unit->tqh_get_record( 'service', $service_id ) : null;
			if ( null === $service || 1 === $service['archived'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_lead_service', TQH_Guarded_Messages::tqh_get( 'Choose an available service.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['service_id'] = $service_id;
		}
		$status = null === $existing ? 'new' : $existing['status'];
		if ( array_key_exists( 'status', $payload ) ) {
			if ( ! in_array( $payload['status'], array( 'new', 'contacted', 'qualified', 'closed' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_lead_status', TQH_Guarded_Messages::tqh_get( 'Choose a valid lead status.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$status = $payload['status'];
		}
		if ( null === $existing && 'public' === $actor->tqh_kind() ) {
			$context                    = $actor->tqh_context();
			$data['intake_fingerprint'] = $context['fingerprint'];
		}
		$record = array(
			'customer_id' => $customer_id,
			'vehicle_id'  => $vehicle_id,
			'owner_id'    => null === $customer ? $actor->tqh_user_id() : $customer['owner_id'],
			'label'       => $data['name'],
			'status'      => $status,
			'data'        => $data,
		);
		if ( null === $existing ) {
			$record['start_at'] = gmdate( 'Y-m-d H:i:s' );
		} else {
			$record['id'] = $id;
		}
		$saved = $unit->tqh_save_record( 'lead', $record, TQH_Customers::tqh_revision( $payload, $existing ) );
		$unit->tqh_enqueue(
			'lead.changed',
			array(
				'lead_id'  => $saved['id'],
				'revision' => $saved['revision'],
			),
			'lead:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}

	/**
	 * Converts to an explicitly chosen or newly created customer without email matching.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Lead id/revision and optional selected customer_id/customer_revision.
	 * @param TQH_Actor        $actor Authorized customer manager.
	 * @return array Linked lead and customer, committed atomically.
	 * @throws TQH_Domain_Exception When selection or current revisions are invalid.
	 */
	public static function tqh_convert( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id   = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$lead = 0 < $id ? $unit->tqh_get_record( 'lead', $id ) : null;
		if ( ! $actor->tqh_can( 'tqh_manage_customers' ) || null === $lead || 1 === $lead['archived'] || in_array( $lead['status'], array( 'converted', 'anonymized' ), true ) || array_diff( array_keys( $payload ), array( 'id', 'revision', 'customer_id', 'customer_revision' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_conversion', TQH_Guarded_Messages::tqh_get( 'Choose an active unconverted lead.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$revision = TQH_Customers::tqh_revision( $payload, $lead );
		$target   = TQH_Customers::tqh_optional_id( $payload, 'customer_id' );
		if ( 0 < $target ) {
			$customer = $unit->tqh_get_record( 'customer', $target );
			if ( null === $customer || 1 === $customer['archived'] || ! isset( $payload['customer_revision'] ) || ! is_int( $payload['customer_revision'] ) || $payload['customer_revision'] !== $customer['revision'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_lead_target', TQH_Guarded_Messages::tqh_get( 'Reopen the chosen customer profile before converting this lead.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
		} else {
			if ( isset( $payload['customer_revision'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_lead_target', TQH_Guarded_Messages::tqh_get( 'A new customer cannot reuse an existing customer revision.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$customer = TQH_Customers::tqh_save(
				$unit,
				array(
					'name'              => $lead['data']['name'],
					'email'             => isset( $lead['data']['email'] ) ? $lead['data']['email'] : '',
					'phone'             => isset( $lead['data']['phone'] ) ? $lead['data']['phone'] : '',
					'consent_marketing' => $lead['data']['consent_marketing'],
				),
				$actor
			);
		}
		if ( 0 < $lead['customer_id'] && $lead['customer_id'] !== $customer['id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_owner_conflict', TQH_Guarded_Messages::tqh_get( 'Keep the customer already linked to this lead.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$data                          = $lead['data'];
		$data['converted_at']          = gmdate( 'Y-m-d H:i:s' );
		$data['converted_by']          = $actor->tqh_user_id();
		$data['converted_customer_id'] = $customer['id'];
		$saved                         = $unit->tqh_save_record(
			'lead',
			array(
				'id'          => $id,
				'customer_id' => $customer['id'],
				'owner_id'    => $customer['owner_id'],
				'status'      => 'converted',
				'data'        => $data,
			),
			$revision
		);
		$unit->tqh_enqueue(
			'lead.converted',
			array(
				'lead_id'     => $id,
				'customer_id' => $customer['id'],
			),
			'lead-converted:' . $id
		);
		return array(
			'lead'     => $saved,
			'customer' => $customer,
		);
	}

	/**
	 * Archives/restores a lead without losing its linked conversion or context.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Lead id, revision and archived boolean.
	 * @param TQH_Actor        $actor Authorized manager.
	 * @return array Saved lead.
	 * @throws TQH_Domain_Exception When values or current revision are invalid.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id   = TQH_Customers::tqh_optional_id( $payload, 'id' );
		$lead = 0 < $id ? $unit->tqh_get_record( 'lead', $id ) : null;
		if ( ! $actor->tqh_can( 'tqh_manage_customers' ) || null === $lead || ! isset( $payload['archived'] ) || ! is_bool( $payload['archived'] ) || array_diff( array_keys( $payload ), array( 'id', 'revision', 'archived' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_archive', TQH_Guarded_Messages::tqh_get( 'Choose a valid lead archive action.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return $unit->tqh_save_record(
			'lead',
			array(
				'id'       => $id,
				'archived' => $payload['archived'] ? 1 : 0,
			),
			TQH_Customers::tqh_revision( $payload, $lead )
		);
	}

	/**
	 * Allows only a manager or the specific internal retention actor.
	 *
	 * @since 1.0.0
	 * @param array     $payload Bounded retention request.
	 * @param TQH_Actor $actor Trusted requester.
	 * @return true|WP_Error Initial authorization result.
	 */
	public static function tqh_authorize_retention( array $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return $actor->tqh_can( 'tqh_manage_customers' ) || ( 'system' === $actor->tqh_kind() && isset( $context['purpose'] ) && 'lead_retention' === $context['purpose'] ) ? true : new WP_Error( 'tqh_lead_retention_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot run lead retention.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Anonymizes at most one hundred old unconverted leads without touching financial links.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Explicit UTC cutoff no newer than the retention window.
	 * @param TQH_Actor        $actor Authorized manager or dedicated internal actor.
	 * @return array Count and continuation indication for the bounded batch.
	 * @throws TQH_Domain_Exception When cutoff or trusted actor scope is invalid.
	 */
	public static function tqh_retain( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$authorized = self::tqh_authorize_retention( $payload, $actor );
		$date       = isset( $payload['before'] ) && is_string( $payload['before'] ) ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $payload['before'], new DateTimeZone( 'UTC' ) ) : false;
		if ( is_wp_error( $authorized ) || array_diff( array_keys( $payload ), array( 'before' ) ) || false === $date || $date->format( 'Y-m-d H:i:s' ) !== $payload['before'] || $date->getTimestamp() > time() - self::TQH_RETENTION_DAYS * DAY_IN_SECONDS ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_lead_retention', TQH_Guarded_Messages::tqh_get( 'Choose a valid lead retention window.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$rows = $unit->tqh_find_records(
			'lead',
			array(
				'status'       => array( 'new', 'contacted', 'qualified', 'closed' ),
				'parent_id'    => 0,
				'start_before' => $payload['before'],
				'order_by'     => 'id',
				'order'        => 'ASC',
			),
			100
		);
		foreach ( $rows as $row ) {
			$unit->tqh_save_record(
				'lead',
				array(
					'id'          => $row['id'],
					'customer_id' => 0,
					'vehicle_id'  => 0,
					'owner_id'    => 0,
					'label'       => TQH_Guarded_Messages::tqh_get( 'Expired lead', 'torqueharbor' ),
					'status'      => 'anonymized',
					'archived'    => 1,
					'data'        => array( 'anonymized_at' => gmdate( 'Y-m-d H:i:s' ) ),
				),
				$row['revision']
			);
		}
		return array(
			'anonymized' => count( $rows ),
			'has_more'   => 100 === count( $rows ),
		);
	}

	/**
	 * Schedules one daily retention event without storing visitor IP addresses.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_schedule_retention() {
		if ( ! wp_next_scheduled( 'tqh_lead_retention' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'tqh_lead_retention' );
		}
	}

	/**
	 * Runs one bounded batch and schedules a continuation only when necessary.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_run_retention() {
		$before = gmdate( 'Y-m-d H:i:s', time() - self::TQH_RETENTION_DAYS * DAY_IN_SECONDS );
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'leads.retain', array( 'before' => $before ), TQH_Actor::tqh_system( 'lead_retention' ), wp_generate_uuid4() );
		if ( ! is_wp_error( $result ) && ! empty( $result['has_more'] ) && ! wp_next_scheduled( 'tqh_lead_retention', array( 'continuation' ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'tqh_lead_retention', array( 'continuation' ) );
		}
	}
}
