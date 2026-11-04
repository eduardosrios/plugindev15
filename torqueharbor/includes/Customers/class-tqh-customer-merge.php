<?php
/**
 * Explicit customer merge preview and guarded link reassignment.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Merges deliberately selected identities without changing issued financial facts.
 *
 * @since 1.0.0
 */
final class TQH_Customer_Merge {
	/**
	 * Active shared services.
	 *
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers the guarded operation and manager-only REST boundary.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Active shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_register_routes' ) );
	}

	/**
	 * Registers the sole merge mutation.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Guarded dispatcher.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'customers.merge', array( __CLASS__, 'tqh_merge' ), array( 'TQH_Customers', 'tqh_authorize_manage' ) );
	}

	/**
	 * Builds a consistent manager-only preview with an exact revision digest.
	 *
	 * @since 1.0.0
	 * @param int       $source_id Explicit duplicate to archive.
	 * @param int       $target_id Explicit surviving identity.
	 * @param TQH_Actor $actor Actual requesting actor.
	 * @return array|WP_Error Preview or safe refusal.
	 */
	public static function tqh_preview( $source_id, $target_id, TQH_Actor $actor ) {
		if ( ! $actor->tqh_can( 'tqh_manage_customers' ) ) {
			return new WP_Error( 'tqh_merge_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot merge customer profiles.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $source_id, $target_id ) {
				$plan = self::tqh_plan( $unit, $source_id, $target_id );
				return self::tqh_public_plan( $plan );
			}
		);
	}

	/**
	 * Validates selected identities and gathers every current indexed link.
	 *
	 * No email comparison selects a profile. Issued documents and ledger rows
	 * remain immutable; their originating business records keep the same IDs.
	 * A customer verification proof is revoked rather than transferred.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Snapshot or guarded unit.
	 * @param int              $source_id Explicit duplicate.
	 * @param int              $target_id Explicit survivor.
	 * @return array Current private plan.
	 * @throws TQH_Domain_Exception When selection or bounded operation is invalid.
	 */
	private static function tqh_plan( TQH_Unit_Of_Work $unit, $source_id, $target_id ) {
		if ( ! is_int( $source_id ) || ! is_int( $target_id ) || 0 >= $source_id || 0 >= $target_id || $source_id === $target_id ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_merge_selection', TQH_Guarded_Messages::tqh_get( 'Choose two different customer profiles.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$source = $unit->tqh_get_record( 'customer', $source_id );
		$target = $unit->tqh_get_record( 'customer', $target_id );
		if ( null === $source || null === $target || 1 === $source['archived'] || 1 === $target['archived'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_merge_missing', TQH_Guarded_Messages::tqh_get( 'Select two active customer profiles.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$links  = array();
		$counts = array();
		$offset = 0;
		do {
			$page = $unit->tqh_find_customer_records( $source_id, 500, $offset );
			foreach ( $page as $record ) {
				$links[]                   = $record;
				$counts[ $record['type'] ] = ( $counts[ $record['type'] ] ?? 0 ) + 1;
			}
			$page_count = count( $page );
			$offset    += $page_count;
			if ( 10000 < $offset ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_merge_size', TQH_Guarded_Messages::tqh_get( 'This profile has more than 10,000 linked records. No records were changed. Contact support for a supervised merge.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
		} while ( 500 === $page_count );
		ksort( $counts );
		$versions = array();
		foreach ( $links as $record ) {
			$versions[] = array( $record['id'], $record['type'], $record['revision'] );
		}
		$digest = hash( 'sha256', wp_json_encode( array( $source['id'], $source['revision'], $source['owner_id'], $target['id'], $target['revision'], $target['owner_id'], $versions ) ) );
		return array(
			'source' => $source,
			'target' => $target,
			'links'  => $links,
			'counts' => $counts,
			'digest' => $digest,
		);
	}

	/**
	 * Exposes the explicit identities, ownership outcome and link counts.
	 *
	 * @since 1.0.0
	 * @param array $plan Internal validated plan.
	 * @return array Safe manager preview without internal verification material.
	 */
	private static function tqh_public_plan( array $plan ) {
		return array(
			'source'               => array(
				'id'       => $plan['source']['id'],
				'name'     => $plan['source']['label'],
				'email'    => $plan['source']['data']['email'] ?? '',
				'owner_id' => $plan['source']['owner_id'],
				'revision' => $plan['source']['revision'],
			),
			'target'               => array(
				'id'       => $plan['target']['id'],
				'name'     => $plan['target']['label'],
				'email'    => $plan['target']['data']['email'] ?? '',
				'owner_id' => $plan['target']['owner_id'],
				'revision' => $plan['target']['revision'],
			),
			'linked_record_counts' => $plan['counts'],
			'linked_record_total'  => count( $plan['links'] ),
			'preview_digest'       => $plan['digest'],
			'profile_policy'       => 'keep_target',
			'verification_policy'  => 'revoke_source_proofs',
			'financial_policy'     => 'preserve_issued_snapshots_and_ledger',
		);
	}

	/**
	 * Rechecks the preview under the guard and transfers current business links.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded transaction.
	 * @param array            $payload Selection, preview digest and explicit target owner confirmation.
	 * @param TQH_Actor        $actor Authorized manager.
	 * @return array Minimal durable merge result.
	 * @throws TQH_Domain_Exception When authorization, preview or ownership changed.
	 */
	public static function tqh_merge( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		if ( ! $actor->tqh_can( 'tqh_manage_customers' ) || array_diff( array_keys( $payload ), array( 'source_id', 'target_id', 'preview_digest', 'target_owner_id', 'confirm' ) ) || ! isset( $payload['confirm'] ) || true !== $payload['confirm'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_merge_confirmation', TQH_Guarded_Messages::tqh_get( 'Review and explicitly confirm the customer merge.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$plan = self::tqh_plan( $unit, $payload['source_id'] ?? null, $payload['target_id'] ?? null );
		if ( ! isset( $payload['preview_digest'], $payload['target_owner_id'] ) || ! is_string( $payload['preview_digest'] ) || ! hash_equals( $plan['digest'], $payload['preview_digest'] ) || $plan['target']['owner_id'] !== $payload['target_owner_id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_merge_stale', TQH_Guarded_Messages::tqh_get( 'The profiles or their linked records changed. Review a fresh merge preview.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$moved   = 0;
		$revoked = 0;
		foreach ( $plan['links'] as $record ) {
			$change = array( 'id' => $record['id'] );
			if ( 'customer_verification' === $record['type'] ) {
				$data = $record['data'];
				unset( $data['code_hash'] );
				$change['data']   = $data;
				$change['status'] = 'revoked';
				++$revoked;
			} else {
				$change['customer_id'] = $plan['target']['id'];
				if ( 'vehicle' === $record['type'] ) {
					$change['owner_id'] = $plan['target']['owner_id'];
				}
				++$moved;
			}
			$unit->tqh_save_record( $record['type'], $change, $record['revision'] );
		}
		$data = $plan['source']['data'];
		unset( $data['intake_fingerprint'], $data['email_verified_contact_digest'], $data['email_verified_at'] );
		$data['email_verified'] = false;
		$data['merged_into']    = $plan['target']['id'];
		$data['merged_at']      = gmdate( 'Y-m-d H:i:s' );
		$data['merged_by']      = $actor->tqh_user_id();
		$unit->tqh_save_record(
			'customer',
			array(
				'id'       => $plan['source']['id'],
				'owner_id' => 0,
				'archived' => 1,
				'status'   => 'merged',
				'data'     => $data,
			),
			$plan['source']['revision']
		);
		if ( class_exists( 'TQH_Marketing', false ) ) {
			TQH_Marketing::tqh_sync_customer( $unit, $plan['target'] );
		}
		$result = array(
			'source_id'      => $plan['source']['id'],
			'target_id'      => $plan['target']['id'],
			'moved_links'    => $moved,
			'revoked_proofs' => $revoked,
		);
		$unit->tqh_enqueue( 'customer.merged', $result, 'customer-merge:' . $plan['source']['id'] . ':' . $plan['source']['revision'] );
		return $result;
	}

	/**
	 * Registers purpose-specific manager endpoints, never a generic command API.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_routes() {
		foreach ( array( 'preview', 'confirm' ) as $action ) {
			register_rest_route(
				'torqueharbor/v1',
				'/customers/merge/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => 'preview' === $action ? array( __CLASS__, 'tqh_rest_preview' ) : array( __CLASS__, 'tqh_rest_confirm' ),
					'permission_callback' => array( __CLASS__, 'tqh_permission' ),
				)
			);
		}
	}

	/**
	 * Requires the actual current customer's management capability.
	 *
	 * @since 1.0.0
	 * @return bool Whether this request may manage identities.
	 */
	public static function tqh_permission() {
		return current_user_can( 'tqh_manage_customers' );
	}

	/**
	 * Returns the manager's exact explicit preview.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated JSON request.
	 * @return array|WP_Error Preview or refusal.
	 */
	public static function tqh_rest_preview( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) || array_diff( array_keys( $payload ), array( 'source_id', 'target_id' ) ) ) {
			return new WP_Error( 'tqh_merge_request', TQH_Guarded_Messages::tqh_get( 'Select the two customer profiles to preview.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return self::tqh_preview( $payload['source_id'] ?? null, $payload['target_id'] ?? null, TQH_Actor::tqh_current_user() );
	}

	/**
	 * Dispatches the confirmed preview with a stable retry identifier.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated JSON request.
	 * @return array|WP_Error Guarded result or refusal.
	 */
	public static function tqh_rest_confirm( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		$key     = $request->get_header( 'x-tqh-idempotency-key' );
		if ( ! is_array( $payload ) || ! is_string( $key ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) ) {
			return new WP_Error( 'tqh_merge_request', TQH_Guarded_Messages::tqh_get( 'Submit the confirmed preview with its request identifier.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return self::$tqh_plugin->tqh_commands()->tqh_execute( 'customers.merge', $payload, TQH_Actor::tqh_current_user(), $key );
	}
}
