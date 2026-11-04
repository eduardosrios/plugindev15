<?php
/**
 * Current-state owner email resolution and bounded maintenance reconciliation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses the durable notification dispatcher; this class never sends email itself.
 *
 * @since 1.0.0
 */
final class TQH_Maintenance_Reminders {
	/**
	 * Registers the single fixed owner-reminder event outside guarded units.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		tqh_notifications_register_event( 'maintenance.owner_due', array( __CLASS__, 'tqh_resolve' ) );
	}

	/**
	 * Resolves only a current unsuppressed episode and current actual owner contact.
	 *
	 * No user-supplied address, subject or transport is accepted. The current
	 * customer's operational contact is re-read; marketing is not selected.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual read-only notification snapshot.
	 * @param array            $payload Exact due_id and episode identifiers.
	 * @return array Ready email facts or explicit suppressed reason.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload ): array {
		TQH_Maintenance_Values::tqh_shape( $payload, array( 'due_id', 'episode' ) );
		TQH_Data::tqh_require( is_string( $payload['episode'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['episode'] ) );
		$reason = TQH_Domain_Notifications::tqh_maintenance_email_reason( $unit, $payload );
		if ( '' !== $reason ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => $reason,
			);
		}
		$due = $unit->tqh_get_record( 'maintenance_due', TQH_Maintenance_Values::tqh_integer( $payload['due_id'], 1 ) );
		if ( null === $due || 0 !== $due['archived'] || 'open' !== $due['status'] || ! hash_equals( $due['code'], $payload['episode'] ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'episode_resolved',
			);
		}
		$schedule = $unit->tqh_get_record( 'maintenance_schedule', $due['parent_id'] );
		$vehicle  = $unit->tqh_get_record( 'vehicle', $due['vehicle_id'] );
		if ( null === $schedule || null === $vehicle || $schedule['vehicle_id'] !== $vehicle['id'] || 0 !== $schedule['archived'] || 'active' !== $schedule['status'] || ! $schedule['data']['config']['enabled'] || ! $schedule['data']['config']['notify_owner'] || 0 !== $vehicle['archived'] || 'active' !== $vehicle['status'] || 'customer' !== $vehicle['data']['ownership'] || 0 >= $vehicle['customer_id'] || $due['customer_id'] !== $vehicle['customer_id'] || ! hash_equals( TQH_Maintenance_Values::tqh_episode( $schedule ), $due['code'] ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'scope_changed',
			);
		}
		$state = TQH_Maintenance::tqh_status_in_unit( $unit, $schedule, gmdate( 'Y-m-d H:i:s' ) );
		if ( ! $state['upcoming'] ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'threshold_not_reached',
			);
		}
		$customer = $unit->tqh_get_record( 'customer', $vehicle['customer_id'] );
		if ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ! is_string( $customer['data']['email'] ?? null ) || ! TQH_Guarded_Text::tqh_email( $customer['data']['email'] ) || 254 < strlen( $customer['data']['email'] ) || preg_match( '/[\x00-\x20\x7F]/', $customer['data']['email'] ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'owner_contact_unavailable',
			);
		}
		$subject = $state['due'] ? TQH_Guarded_Messages::tqh_get( 'Vehicle maintenance is due', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Upcoming vehicle maintenance', 'torqueharbor' );
		/* translators: 1: maintenance schedule label, 2: actual vehicle label. */
		$text = sprintf( TQH_Guarded_Messages::tqh_get( 'Maintenance: %1$s. Vehicle: %2$s. Review your current maintenance schedule or contact the service team.', 'torqueharbor' ), $schedule['label'], $vehicle['label'] );
		return array(
			'outcome'         => 'ready',
			'message'         => array(
				'to'      => $customer['data']['email'],
				'subject' => $subject,
				'text'    => $text,
			),
			'current_version' => hash( 'sha256', TQH_Data::tqh_json( array( $due['id'], $due['revision'], $schedule['revision'], $vehicle['revision'], $customer['revision'], $state ) ) ),
		);
	}

	/**
	 * Schedules one daily reconciliation only after explicit parent integration.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_schedule(): void {
		if ( false === wp_next_scheduled( 'tqh_maintenance_daily' ) ) {
			wp_schedule_event( time() + 60, 'daily', 'tqh_maintenance_daily' );
		}
	}

	/**
	 * Reconciles a bounded page using real guarded commands outside read snapshots.
	 *
	 * Current rental checks remain immediate even if WordPress cron is delayed.
	 * Each command receives a fresh request key; unchanged episodes themselves
	 * deduplicate effects. A failed command is not presented as evaluated.
	 *
	 * @since 1.0.0
	 * @param int $offset Optional. Internal continuation offset. Default zero.
	 * @return array Actual evaluated/failed counts, or safe page failure.
	 */
	public static function tqh_batch( int $offset = 0 ): array {
		if ( 0 > $offset ) {
			return array(
				'evaluated' => 0,
				'failed'    => 1,
			);
		}
		$plugin = tqh_plugin();
		$page   = $plugin->tqh_records()->tqh_query_records(
			'maintenance_schedule',
			array(
				'status'   => 'active',
				'archived' => 0,
				'order_by' => 'id',
				'order'    => 'ASC',
			),
			25,
			$offset
		);
		if ( is_wp_error( $page ) ) {
			return array(
				'evaluated' => 0,
				'failed'    => 1,
			);
		}
		$result = array(
			'evaluated' => 0,
			'failed'    => 0,
		);
		$actor  = TQH_Actor::tqh_system( 'maintenance_evaluation' );
		foreach ( $page['items'] as $schedule ) {
			$response = $plugin->tqh_commands()->tqh_execute( 'maintenance.evaluate', array( 'schedule_id' => $schedule['id'] ), $actor, 'maintenance:evaluate:' . wp_generate_uuid4() );
			++$result[ is_wp_error( $response ) ? 'failed' : 'evaluated' ];
		}
		if ( $offset + count( $page['items'] ) < $page['total'] ) {
			$args = array( $offset + count( $page['items'] ) );
			if ( false === wp_next_scheduled( 'tqh_maintenance_continue', $args ) ) {
				wp_schedule_single_event( time() + 10, 'tqh_maintenance_continue', $args );
			}
		}
		return $result;
	}
}
