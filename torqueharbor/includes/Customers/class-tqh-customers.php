<?php
/**
 * Customer records and ownership boundaries.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Maintains customer identity without linking unverified email addresses.
 *
 * @since 1.0.0
 */
final class TQH_Customers {
	/**
	 * Active shared services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers callbacks outside transactional domain handlers.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Plugin $plugin Active plugin services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_register_routes' ) );
	}

	/**
	 * Registers guarded customer mutations.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Command_Bus $bus Shared command dispatcher.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'customers.save', array( __CLASS__, 'tqh_save' ), array( __CLASS__, 'tqh_authorize_save' ) );
		$bus->tqh_register( 'customers.archive', array( __CLASS__, 'tqh_archive' ), array( __CLASS__, 'tqh_authorize_manage' ) );
	}

	/**
	 * Requires a manager or a signed-in actor editing an existing owned profile.
	 *
	 * @since 1.0.0
	 *
	 * @param array     $payload Validated command representation.
	 * @param TQH_Actor $actor Trusted actor, never a client-supplied array.
	 * @return true|WP_Error Authorization result; current ownership is checked under the guard.
	 */
	public static function tqh_authorize_save( array $payload, TQH_Actor $actor ) {
		if ( $actor->tqh_can( 'tqh_manage_customers' ) ) {
			if ( isset( $payload['owner_id'] ) && ( ! is_int( $payload['owner_id'] ) || 0 > $payload['owner_id'] || ( 0 < $payload['owner_id'] && false === get_userdata( $payload['owner_id'] ) ) ) ) {
				return new WP_Error( 'tqh_invalid_owner', TQH_Guarded_Messages::tqh_get( 'Select an existing customer account or leave the profile unassigned.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			return true;
		}
		if ( 0 < $actor->tqh_user_id() && isset( $payload['id'] ) && is_int( $payload['id'] ) && 0 < $payload['id'] ) {
			return true;
		}
		return new WP_Error( 'tqh_customer_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change this customer profile.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Requires customer-management privileges for administrative operations.
	 *
	 * @since 1.0.0
	 *
	 * @param array     $payload Command values, reserved for operation-specific checks.
	 * @param TQH_Actor $actor Trusted requesting actor.
	 * @return true|WP_Error Whether the actor may manage customer records.
	 */
	public static function tqh_authorize_manage( array $payload, TQH_Actor $actor ) {
		if ( $actor->tqh_can( 'tqh_manage_customers' ) ) {
			return true;
		}
		return new WP_Error( 'tqh_customer_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot manage customer profiles.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Saves one explicit customer identity with revision and ownership checks.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Unit_Of_Work $unit Guarded database unit.
	 * @param array            $payload Customer fields; existing records require id and revision.
	 * @param TQH_Actor        $actor Authorized requesting actor.
	 * @return array Saved customer record.
	 * @throws TQH_Domain_Exception When fields, ownership or revision are invalid.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		$id       = self::tqh_optional_id( $payload, 'id' );
		$existing = 0 < $id ? $unit->tqh_get_record( 'customer', $id ) : null;
		if ( 0 < $id && null === $existing ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_customer_missing', TQH_Guarded_Messages::tqh_get( 'The customer profile is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$is_manager = $actor->tqh_can( 'tqh_manage_customers' );
		if ( ! $is_manager && ( null === $existing || 0 >= $actor->tqh_user_id() || $actor->tqh_user_id() !== $existing['owner_id'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_customer_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot change this customer profile.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$allowed = array( 'id', 'revision', 'name', 'email', 'phone', 'company', 'billing_address', 'consent_marketing', 'custom_fields' );
		if ( $is_manager ) {
			$allowed[] = 'owner_id';
			$allowed[] = 'notes';
		}
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_customer_field', TQH_Guarded_Messages::tqh_get( 'The customer form contains an unsupported field.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
		}
		$revision = self::tqh_revision( $payload, $existing );
		$data     = null === $existing ? array(
			'email_verified'    => false,
			'consent_marketing' => false,
		) : $existing['data'];
		$limits   = array(
			'name'            => 200,
			'email'           => 254,
			'phone'           => 64,
			'company'         => 200,
			'billing_address' => 2000,
			'notes'           => 20000,
		);
		foreach ( $limits as $field => $limit ) {
			if ( array_key_exists( $field, $payload ) ) {
				$data[ $field ] = self::tqh_text( $payload[ $field ], $limit, in_array( $field, array( 'billing_address', 'notes' ), true ) );
			}
		}
		if ( ! isset( $data['name'] ) || '' === $data['name'] || ! isset( $data['email'] ) || ! TQH_Guarded_Text::tqh_email( $data['email'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_customer_identity', TQH_Guarded_Messages::tqh_get( 'Enter a customer name and a valid email address.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( null === $existing || ! isset( $existing['data']['email'] ) || $data['email'] !== $existing['data']['email'] ) {
			$data['email_verified'] = false;
			unset( $data['email_verified_at'], $data['email_verified_contact_digest'] );
		}
		if ( array_key_exists( 'consent_marketing', $payload ) ) {
			if ( ! is_bool( $payload['consent_marketing'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_customer_consent', TQH_Guarded_Messages::tqh_get( 'Choose a valid marketing consent value.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			$data['consent_marketing'] = $payload['consent_marketing'];
		}
		if ( array_key_exists( 'custom_fields', $payload ) ) {
			TQH_Data::tqh_require( is_array( $payload['custom_fields'] ) );
			$validated             = TQH_Fields::tqh_validate( $unit, 'profile', array(), $payload['custom_fields'], $existing['data']['custom_fields'] ?? array(), $actor, $id );
			$data['custom_fields'] = $validated['values'];
		}
		$record = array(
			'label' => $data['name'],
			'data'  => $data,
		);
		if ( null !== $existing ) {
			$record['id'] = $id;
		} else {
			$record['status'] = 'active';
		}
		if ( array_key_exists( 'owner_id', $payload ) ) {
			$record['owner_id'] = $payload['owner_id'];
		}
		$saved = $unit->tqh_save_record( 'customer', $record, $revision );
		if ( class_exists( 'TQH_Marketing', false ) ) {
			TQH_Marketing::tqh_sync_customer( $unit, $saved );
		}
		$unit->tqh_enqueue(
			'customer.changed',
			array(
				'customer_id' => $saved['id'],
				'revision'    => $saved['revision'],
			),
			'customer:' . $saved['id'] . ':' . $saved['revision']
		);
		return $saved;
	}

	/**
	 * Archives or restores a customer without deleting linked history.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Unit_Of_Work $unit Guarded database unit.
	 * @param array            $payload Positive id, current revision and boolean archived value.
	 * @param TQH_Actor        $actor Authorized manager.
	 * @return array Updated customer record.
	 * @throws TQH_Domain_Exception When the operation is invalid.
	 */
	public static function tqh_archive( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		if ( ! $actor->tqh_can( 'tqh_manage_customers' ) || ! isset( $payload['archived'] ) || ! is_bool( $payload['archived'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_customer_archive', TQH_Guarded_Messages::tqh_get( 'Choose a valid customer archive action.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$id     = self::tqh_optional_id( $payload, 'id' );
		$record = 0 < $id ? $unit->tqh_get_record( 'customer', $id ) : null;
		if ( null === $record ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_customer_missing', TQH_Guarded_Messages::tqh_get( 'The customer profile is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$revision = self::tqh_revision( $payload, $record );
		$saved    = $unit->tqh_save_record(
			'customer',
			array(
				'id'       => $id,
				'archived' => $payload['archived'] ? 1 : 0,
				'status'   => $payload['archived'] ? 'archived' : 'active',
			),
			$revision
		);
		if ( class_exists( 'TQH_Marketing', false ) ) {
			TQH_Marketing::tqh_sync_customer( $unit, $saved );
		}
		return $saved;
	}

	/**
	 * Reads a strictly positive optional identifier.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $payload Command values.
	 * @param string $key Identifier field.
	 * @return int Identifier, or zero when absent.
	 * @throws TQH_Domain_Exception When a supplied identifier is invalid.
	 */
	public static function tqh_optional_id( array $payload, $key ) {
		if ( ! array_key_exists( $key, $payload ) ) {
			return 0;
		}
		if ( ! is_int( $payload[ $key ] ) || 0 >= $payload[ $key ] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_invalid_id', TQH_Guarded_Messages::tqh_get( 'Choose a valid record.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return $payload[ $key ];
	}

	/**
	 * Requires the actual revision on updates and rejects it on new records.
	 *
	 * @since 1.0.0
	 *
	 * @param array      $payload Command values.
	 * @param array|null $existing Current record, or null when creating.
	 * @return int|null Expected revision, or null for a new record.
	 * @throws TQH_Domain_Exception When the revision is missing or invalid.
	 */
	public static function tqh_revision( array $payload, $existing ) {
		if ( null === $existing ) {
			if ( array_key_exists( 'revision', $payload ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_invalid_revision', TQH_Guarded_Messages::tqh_get( 'A new record cannot reuse an existing revision.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			return null;
		}
		if ( ! isset( $payload['revision'] ) || ! is_int( $payload['revision'] ) || $payload['revision'] !== $existing['revision'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_stale_revision', TQH_Guarded_Messages::tqh_get( 'This record changed. Reopen it before saving your changes.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		return $payload['revision'];
	}

	/**
	 * Validates and sanitizes plain customer text without flattening arrays.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $value Submitted value.
	 * @param int   $limit Maximum number of characters.
	 * @param bool  $multiline Optional. Whether newlines are meaningful. Default false.
	 * @return string Sanitized UTF-8 text.
	 * @throws TQH_Domain_Exception When the shape, encoding or length is invalid.
	 */
	public static function tqh_text( $value, $limit, $multiline = false ) {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) || $limit < mb_strlen( $value, 'UTF-8' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_invalid_text', TQH_Guarded_Messages::tqh_get( 'Enter valid text within the field limit.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return TQH_Guarded_Text::tqh_plain( $value, $multiline );
	}

	/**
	 * Validates bounded persistent custom values while retaining their types.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $fields Submitted field map, separate from booking answers.
	 * @return array Typed field values.
	 * @throws TQH_Domain_Exception When a field shape is invalid.
	 */
	public static function tqh_custom_fields( $fields ) {
		if ( ! is_array( $fields ) || 50 < count( $fields ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_custom_fields', TQH_Guarded_Messages::tqh_get( 'Enter a valid set of customer fields.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$result = array();
		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_custom_field_key', TQH_Guarded_Messages::tqh_get( 'A customer field identifier is invalid.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
			if ( is_bool( $value ) || is_int( $value ) ) {
				$result[ $key ] = $value;
			} elseif ( is_array( $value ) && 20 >= count( $value ) ) {
				$result[ $key ] = array();
				foreach ( $value as $choice ) {
					$result[ $key ][] = self::tqh_text( $choice, 2000 );
				}
			} else {
				$result[ $key ] = self::tqh_text( $value, 2000 );
			}
		}
		return $result;
	}

	/**
	 * Registers authenticated customer routes with explicit permission checks.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_routes() {
		register_rest_route(
			'torqueharbor/v1',
			'/customers/(?P<id>[1-9][0-9]*)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'tqh_rest_get' ),
				'permission_callback' => array( __CLASS__, 'tqh_rest_permission' ),
			)
		);
		register_rest_route(
			'torqueharbor/v1',
			'/customers',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'tqh_rest_save' ),
				'permission_callback' => array( __CLASS__, 'tqh_rest_permission' ),
			)
		);
	}

	/**
	 * Requires an authenticated WordPress session at this HTTP boundary.
	 *
	 * @since 1.0.0
	 *
	 * @return bool Whether a real WordPress user is authenticated.
	 */
	public static function tqh_rest_permission() {
		return is_user_logged_in();
	}

	/**
	 * Returns an owned customer projection without private staff notes.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Validated route request.
	 * @return array|WP_Error Authorized customer or a non-disclosing error.
	 */
	public static function tqh_rest_get( WP_REST_Request $request ) {
		$id     = (int) $request['id'];
		$actor  = TQH_Actor::tqh_current_user();
		$result = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$record   = $unit->tqh_get_record( 'customer', $id );
				$full     = null !== $record && ( $actor->tqh_can( 'tqh_manage_customers' ) || ( 0 === $record['archived'] && 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $record['owner_id'] ) );
				$assigned = null !== $record && class_exists( 'TQH_Access', false ) && TQH_Access::tqh_staff_customer( $unit, $id, $actor );
				if ( ! $full && ! $assigned ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_customer_missing', TQH_Guarded_Messages::tqh_get( 'The customer profile is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
				}
				return $full ? array( 'record' => $record ) : array(
					'contact' => array(
						'id'       => $record['id'],
						'revision' => $record['revision'],
						'label'    => $record['label'],
						'data'     => array_intersect_key( $record['data'], array_flip( array( 'name', 'email', 'phone', 'company' ) ) ),
					),
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return isset( $result['contact'] ) ? $result['contact'] : self::tqh_projection( $result['record'] );
	}

	/**
	 * Dispatches a typed customer change with an explicit retry identity.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request JSON request; WordPress authenticates cookie nonces.
	 * @return array|WP_Error Saved customer or an authorization/validation error.
	 */
	public static function tqh_rest_save( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$key     = $request->get_header( 'x-tqh-idempotency-key' );
		if ( ! is_array( $payload ) || ! is_string( $key ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) ) {
			return new WP_Error( 'tqh_customer_request', TQH_Guarded_Messages::tqh_get( 'Submit a valid customer form with its request identifier.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'customers.save', $payload, TQH_Actor::tqh_current_user(), $key );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		// A durable replay must still satisfy current object ownership.
		$current = self::$tqh_plugin->tqh_records()->tqh_get_record( 'customer', $result['id'] );
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( null === $current || ( ! current_user_can( 'tqh_manage_customers' ) && ( 1 === $current['archived'] || get_current_user_id() !== $current['owner_id'] ) ) ) {
			return new WP_Error( 'tqh_customer_missing', TQH_Guarded_Messages::tqh_get( 'The customer profile is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return self::tqh_projection( $current );
	}

	/**
	 * Removes internal notes from non-manager HTTP responses.
	 *
	 * @since 1.0.0
	 *
	 * @param array $record Saved customer record.
	 * @return array Capability-appropriate representation.
	 */
	private static function tqh_projection( array $record ) {
		unset( $record['data']['intake_fingerprint'], $record['data']['email_verified_contact_digest'] );
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			unset( $record['data']['notes'] );
			if ( isset( $record['data']['custom_fields'] ) ) {
				$public                          = self::$tqh_plugin->tqh_records()->tqh_snapshot(
					static function ( TQH_Unit_Of_Work $unit ) {
						$keys = array();
						foreach ( TQH_Fields::tqh_definitions( $unit, 'profile' ) as $field ) {
							if ( ! $field['internal'] ) {
								$keys[ $field['key'] ] = true;
							}
						}
						return $keys;
					}
				);
				$record['data']['custom_fields'] = is_wp_error( $public ) ? array() : array_intersect_key( $record['data']['custom_fields'], $public );
			}
		}
		return $record;
	}
}
