<?php
/**
 * Explicit granular staff grants with durable outside-transaction application.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Limits account changes to six plugin capabilities and preserves unknown attempts.
 *
 * @since 1.0.0
 */
final class TQH_Access_Permissions {
	/**
	 * Actual initialized shared services.
	 *
	 * @var TQH_Plugin
	 */
	private static TQH_Plugin $tqh_plugin;
	/**
	 * Trusted observations prepared outside the guarded completion command.
	 *
	 * @var array
	 */
	private static array $tqh_observed = array();

	/**
	 * Returns the exact selected grants without global manager capability aliases.
	 *
	 * @since 1.0.0
	 * @return array<string,string> Fixed capability names and translated labels.
	 */
	public static function tqh_capabilities(): array {
		return array(
			'tqh_edit_own_profile'      => TQH_Guarded_Messages::tqh_get( 'Edit own portal profile', 'torqueharbor' ),
			'tqh_edit_own_schedule'     => TQH_Guarded_Messages::tqh_get( 'Edit own weekly hours and breaks', 'torqueharbor' ),
			'tqh_edit_own_special_days' => TQH_Guarded_Messages::tqh_get( 'Edit own special dates and breaks', 'torqueharbor' ),
			'tqh_edit_own_days_off'     => TQH_Guarded_Messages::tqh_get( 'Edit own days off and annual closures', 'torqueharbor' ),
			'tqh_manage_own_bookings'   => TQH_Guarded_Messages::tqh_get( 'Manage currently assigned appointments', 'torqueharbor' ),
			'tqh_view_own_customers'    => TQH_Guarded_Messages::tqh_get( 'View currently assigned customer contact details', 'torqueharbor' ),
		);
	}

	/**
	 * Registers local fixed commands; actual role defaults remain Core-owned.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register' ) );
	}

	/**
	 * Registers explicit prepare, claim, observation and close transitions.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array( 'prepare', 'claim', 'finish', 'close' ) as $name ) {
			$bus->tqh_register( 'access.permissions.' . $name, array( __CLASS__, 'tqh_' . $name ), array( __CLASS__, 'tqh_authorize' ) );
		}
	}

	/**
	 * Checks actual staff-management authority and account existence outside units.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed fixed command values.
	 * @param TQH_Actor $actor Actual captured account.
	 * @return true|WP_Error Initial authority and optional target-account preflight.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): true|WP_Error {
		$target = isset( $payload['user_id'] ) && is_int( $payload['user_id'] ) && 0 < $payload['user_id'] ? get_userdata( $payload['user_id'] ) : false;
		if ( ! $actor->tqh_can( 'tqh_manage_staff' ) || ( isset( $payload['user_id'] ) && ( false === $target || ! user_can( $target, 'tqh_view_own' ) ) ) ) {
			return new WP_Error( 'tqh_access_permissions', TQH_Guarded_Messages::tqh_get( 'Only a staff manager can change an existing account permission.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		return true;
	}

	/**
	 * Rechecks the exact manager authority and requested durable operation revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Exact positive id and revision.
	 * @param TQH_Actor        $actor Actual staff manager.
	 * @return array Current durable permission intent.
	 */
	private static function tqh_operation( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_staff' ) && is_int( $payload['id'] ?? null ) && 0 < $payload['id'] && is_int( $payload['revision'] ?? null ) );
		$record = $unit->tqh_get_record( 'access_permission', $payload['id'] );
		TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && $record['revision'] === $payload['revision'] );
		return $record;
	}

	/**
	 * Persists a complete boolean grant set before any WordPress account mutation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact user_id and all six grants.
	 * @param TQH_Actor        $actor Actual staff manager.
	 * @return array Prepared durable operation, never a capability-application claim.
	 */
	public static function tqh_prepare( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Access::tqh_shape( $payload, array( 'user_id', 'grants' ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_staff' ) && is_int( $payload['user_id'] ) && 0 < $payload['user_id'] && is_array( $payload['grants'] ) );
		TQH_Access::tqh_shape( $payload['grants'], array_keys( self::tqh_capabilities() ) );
		foreach ( $payload['grants'] as $grant ) {
			TQH_Data::tqh_require( is_bool( $grant ) );
		}
		ksort( $payload['grants'], SORT_STRING );
		$staff = $unit->tqh_find_records(
			'resource',
			array(
				'staff_id' => $payload['user_id'],
				'code'     => 'staff',
				'archived' => 0,
				'status'   => 'active',
			),
			2
		);
		TQH_Data::tqh_require( 1 === count( $staff ) && 'staff' === ( $staff[0]['data']['role'] ?? null ) );
		$offset = 0;
		do {
			$rows = $unit->tqh_find_records(
				'access_permission',
				array(
					'owner_id' => $payload['user_id'],
					'archived' => 0,
				),
				100,
				$offset
			);
			foreach ( $rows as $row ) {
				if ( in_array( $row['status'], array( 'prepared', 'processing', 'uncertain' ), true ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_access_pending', TQH_Guarded_Messages::tqh_get( 'Reconcile or explicitly close the pending permission change before preparing another.', 'torqueharbor' ) );
				}
			}
			$count  = count( $rows );
			$offset = TQH_Money::tqh_add( $offset, $count, PHP_INT_MAX );
		} while ( 100 === $count );
		return $unit->tqh_save_record(
			'access_permission',
			array(
				'owner_id' => $payload['user_id'],
				'label'    => TQH_Guarded_Messages::tqh_get( 'Staff permission change', 'torqueharbor' ),
				'code'     => 'staff_grants',
				'status'   => 'prepared',
				'data'     => array(
					'grants'       => $payload['grants'],
					'requested_by' => $actor->tqh_user_id(),
					'requested_at' => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
	}

	/**
	 * Claims a prepared intent exactly once before touching WordPress metadata.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id/revision and server-created attempt.
	 * @param TQH_Actor        $actor Actual staff manager.
	 * @return array Dispatch decision and current record.
	 */
	public static function tqh_claim( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Access::tqh_shape( $payload, array( 'id', 'revision', 'attempt' ) );
		$record = self::tqh_operation( $unit, $payload, $actor );
		TQH_Data::tqh_require( is_string( $payload['attempt'] ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $payload['attempt'] ) );
		if ( 'prepared' !== $record['status'] ) {
			return array(
				'dispatch' => false,
				'record'   => $record,
			);
		}
		$staff = $unit->tqh_find_records(
			'resource',
			array(
				'staff_id' => $record['owner_id'],
				'code'     => 'staff',
				'archived' => 0,
				'status'   => 'active',
			),
			2
		);
		TQH_Data::tqh_require( 1 === count( $staff ) && 'staff' === ( $staff[0]['data']['role'] ?? null ) );
		$data = array_merge(
			$record['data'],
			array(
				'attempt'    => $payload['attempt'],
				'executor'   => $actor->tqh_identity(),
				'claimed_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		return array(
			'dispatch' => true,
			'record'   => $unit->tqh_save_record(
				'access_permission',
				array(
					'id'     => $record['id'],
					'status' => 'processing',
					'data'   => $data,
				),
				$record['revision']
			),
		);
	}

	/**
	 * Commits only an observation prepared by this trusted outside-unit executor.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id/revision and opaque observation proof.
	 * @param TQH_Actor        $actor Actual observing staff manager.
	 * @return array Applied or uncertain operation with actual observed grants.
	 */
	public static function tqh_finish( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Access::tqh_shape( $payload, array( 'id', 'revision', 'proof' ) );
		$record = self::tqh_operation( $unit, $payload, $actor );
		TQH_Data::tqh_require( is_string( $payload['proof'] ) && isset( self::$tqh_observed[ $payload['proof'] ] ) && in_array( $record['status'], array( 'processing', 'uncertain' ), true ) );
		$proof = self::$tqh_observed[ $payload['proof'] ];
		TQH_Data::tqh_require( $proof['operation_id'] === $record['id'] && $proof['actor'] === $actor->tqh_identity() );
		$matches = $proof['observed'] === $record['data']['grants'];
		$data    = array_merge(
			$record['data'],
			array(
				'observed'          => $proof['observed'],
				'observed_at'       => gmdate( 'Y-m-d H:i:s' ),
				'observation_error' => $proof['error'],
			)
		);
		return $unit->tqh_save_record(
			'access_permission',
			array(
				'id'     => $record['id'],
				'status' => $matches ? 'applied' : 'uncertain',
				'data'   => $data,
			),
			$record['revision']
		);
	}

	/**
	 * Explicitly closes an unresolved attempt while preserving its actual observations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id/revision and nonempty reason.
	 * @param TQH_Actor        $actor Actual staff manager.
	 * @return array Closed audit record; no account operation or rollback is implied.
	 */
	public static function tqh_close( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Access::tqh_shape( $payload, array( 'id', 'revision', 'reason' ) );
		$record = self::tqh_operation( $unit, $payload, $actor );
		TQH_Data::tqh_require( in_array( $record['status'], array( 'prepared', 'uncertain' ), true ) && is_string( $payload['reason'] ) && '' !== trim( $payload['reason'] ) && 1000 >= strlen( $payload['reason'] ) );
		$reason = TQH_Guarded_Text::tqh_plain( $payload['reason'], true );
		TQH_Data::tqh_require( '' !== trim( $reason ) );
		$data = array_merge(
			$record['data'],
			array(
				'closed_by' => $actor->tqh_user_id(),
				'closed_at' => gmdate( 'Y-m-d H:i:s' ),
				'reason'    => $reason,
			)
		);
		return $unit->tqh_save_record(
			'access_permission',
			array(
				'id'     => $record['id'],
				'status' => 'closed',
				'data'   => $data,
			),
			$record['revision']
		);
	}

	/**
	 * Applies only a freshly claimed intent, or observes an interrupted one safely.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual prepared operation identity.
	 * @param TQH_Actor $actor Actual staff manager.
	 * @param bool      $reconcile Optional. Read actual grants only; never apply. Default false.
	 * @return array|WP_Error Current truthful operation; no blind claim-receipt replay.
	 */
	public static function tqh_run( int $id, TQH_Actor $actor, bool $reconcile = false ): array|WP_Error {
		if ( ! $actor->tqh_can( 'tqh_manage_staff' ) ) {
			return new WP_Error( 'tqh_access_permissions', __( 'You cannot manage staff permissions.', 'torqueharbor' ) );
		}
		$record = self::$tqh_plugin->tqh_records()->tqh_get_record( 'access_permission', $id );
		if ( ! is_array( $record ) ) {
			return new WP_Error( 'tqh_access_operation', __( 'This permission change is unavailable.', 'torqueharbor' ) );
		}
		if ( ! $reconcile ) {
			$attempt = bin2hex( random_bytes( 16 ) );
			$claim   = self::$tqh_plugin->tqh_commands()->tqh_execute(
				'access.permissions.claim',
				array(
					'id'       => $id,
					'revision' => $record['revision'],
					'attempt'  => $attempt,
				),
				$actor,
				'access_claim_' . $id . '_' . $attempt
			);
			if ( is_wp_error( $claim ) || ! $claim['dispatch'] ) {
				return is_wp_error( $claim ) ? $claim : $claim['record'];
			}
			$record = $claim['record'];
		}
		if ( ! in_array( $record['status'], array( 'processing', 'uncertain' ), true ) ) {
			return $record;
		}
		$error = '';
		try {
			$user = get_userdata( $record['owner_id'] );
			if ( false === $user ) {
				$error = 'account_missing';
			} elseif ( ! $reconcile ) {
				foreach ( $record['data']['grants'] as $capability => $grant ) {
					if ( ! array_key_exists( $capability, $user->caps ) || $grant !== $user->caps[ $capability ] ) {
						$user->add_cap( $capability, $grant );
					}
				}
			}
		} catch ( Throwable $failure ) {
			$error = 'account_update_uncertain';
		}
		clean_user_cache( $record['owner_id'] );
		$current  = get_userdata( $record['owner_id'] );
		$observed = array();
		foreach ( array_keys( self::tqh_capabilities() ) as $capability ) {
			$observed[ $capability ] = false === $current ? null : ( $current->caps[ $capability ] ?? null );
		}
		// Normalize key order because equal grant maps need not share insertion order.
		ksort( $observed, SORT_STRING );
		$proof                        = bin2hex( random_bytes( 16 ) );
		self::$tqh_observed[ $proof ] = array(
			'operation_id' => $id,
			'actor'        => $actor->tqh_identity(),
			'observed'     => $observed,
			'error'        => $error,
		);
		$result                       = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'access.permissions.finish',
			array(
				'id'       => $id,
				'revision' => $record['revision'],
				'proof'    => $proof,
			),
			$actor,
			'access_observe_' . $id . '_' . $proof
		);
		unset( self::$tqh_observed[ $proof ] );
		return $result;
	}
}
