<?php
/**
 * Same-unit lifecycle producers and bounded reminder reconciliation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queues existing outbox intents without delivering or invoking hooks.
 *
 * @since 1.0.0
 */
final class TQH_Domain_Notification_Intents {

	/**
	 * Enumerates meaningful lifecycle changes, excluding private notes and evidence.
	 *
	 * @since 1.0.0
	 * @param string $event Actual producer event.
	 * @return bool Whether selected customer/staff notices apply.
	 */
	public static function tqh_immediate( string $event ): bool {
		return in_array( $event, array( 'created', 'scheduled', 'approved', 'rejected', 'approval_approved', 'approval_rejected', 'canceled', 'rescheduled', 'started', 'completed', 'picked_up', 'returned', 'ready', 'payment_confirmed', 'status_changed', 'no_show', 'expired' ), true );
	}

	/**
	 * Builds fixed identity-only channel intents with stable duplicate prevention.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param array            $row Exact current target.
	 * @param string           $event Actual selected event.
	 * @param string           $kind Fixed notice kind.
	 * @param string|null      $anchor Actual reminder anchor, or null.
	 * @param string|null      $due_at Actual scheduled instant, or null.
	 * @param array            $policy Current typed choices.
	 */
	private static function tqh_enqueue( TQH_Unit_Of_Work $unit, array $row, string $event, string $kind, ?string $anchor, ?string $due_at, array $policy ): void {
		$channels  = array();
		$email_key = 'immediate' === $kind ? 'email_immediate' : 'email_reminders';
		if ( 'maintenance' !== $kind && $policy[ $email_key ] ) {
			$channels[] = 'email';
		}
		if ( 'none' !== $policy['sms'] ) {
			$channels[] = $policy['sms'];
		}
		foreach ( array( 'whatsapp', 'telegram' ) as $channel ) {
			if ( $policy[ $channel ] ) {
				$channels[] = $channel;
			}
		}
		foreach ( $channels as $channel ) {
			$payload = array(
				'type'     => $row['type'],
				'id'       => $row['id'],
				'revision' => 'immediate' === $kind ? $row['revision'] : 0,
				'event'    => $event,
				'kind'     => $kind,
				'anchor'   => $anchor,
				'due_at'   => $due_at,
				'channel'  => $channel,
				'scope'    => TQH_Domain_Notification_Values::tqh_scope( $row ),
			);
			TQH_Domain_Notification_Values::tqh_payload( $payload );
			$key = 'domain:' . hash( 'sha256', TQH_Data::tqh_json( $payload ) );
			tqh_notifications_enqueue( $unit, 'domain.' . $channel, $payload, $key, $due_at );
		}
	}

	/**
	 * Queues notices only for the exact final current row from a trusted producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer write unit.
	 * @param string           $type Fixed selected domain type.
	 * @param array            $current Actual final saved row.
	 * @param string           $event Actual fixed producer event, or scan.
	 */
	public static function tqh_changed( TQH_Unit_Of_Work $unit, string $type, array $current, string $event ): void {
		TQH_Data::tqh_require( in_array( $type, TQH_Domain_Notification_Values::tqh_types(), true ) && is_int( $current['id'] ?? null ) && 0 < $current['id'] && is_string( $event ) && 1 === preg_match( '/^[a-z_]{1,40}$/D', $event ) );
		$row = $unit->tqh_get_record( $type, $current['id'] );
		TQH_Data::tqh_require( null !== $row && $row === $current );
		$facts = TQH_Domain_Notification_Model::tqh_facts( $unit, $type, $row['id'] );
		if ( isset( $facts['outcome'] ) ) {
			return;
		}
		$policy = $facts['policy']['data'];
		$now    = gmdate( 'Y-m-d H:i:s' );
		if ( 'maintenance_due' === $type ) {
			self::tqh_enqueue( $unit, $row, 'due', 'maintenance', $row['start_at'], null, $policy );
			return;
		}
		if ( self::tqh_immediate( $event ) && '' === TQH_Domain_Notification_Values::tqh_portability( $row, 'immediate', null, $event ) && '' === TQH_Domain_Notification_Values::tqh_portability( $facts['source'], 'immediate', null, $event ) && ! isset( $facts['customer']['data']['portability']['demo_key'] ) ) {
			self::tqh_enqueue( $unit, $row, $event, 'immediate', null, null, $policy );
		}
		if ( ! in_array( $type, array( 'booking', 'assessment_request', 'rental' ), true ) || ! in_array( $row['status'], array( 'scheduled', 'started' ), true ) ) {
			return;
		}
		$anchors = 'rental' === $type ? array(
			'pickup' => $row['start_at'],
			'return' => $row['end_at'],
		) : array( 'start' => $row['start_at'] );
		foreach ( $anchors as $kind => $anchor ) {
			if ( ! tqh_notifications_is_date( $anchor ) || $anchor <= $now || ( 'started' === $row['status'] && 'return' !== $kind ) ) {
				continue;
			}
			$due = gmdate( 'Y-m-d H:i:s', strtotime( $anchor . ' UTC' ) - 60 * $policy['reminder_minutes'] );
			if ( ! tqh_notifications_is_date( $row['created_at'] ?? null ) || $due <= $row['created_at'] || '' !== TQH_Domain_Notification_Values::tqh_portability( $row, $kind, $due ) || isset( $facts['customer']['data']['portability']['demo_key'] ) ) {
				continue;
			}
			self::tqh_enqueue( $unit, $row, 'reminder', $kind, $anchor, $due, $policy );
		}
	}

	/**
	 * Checks the manager or narrowly scoped internal scan purpose before a guard.
	 *
	 * @since 1.0.0
	 * @param array     $payload Supplied bounded command payload.
	 * @param TQH_Actor $actor Actual command actor.
	 * @return bool Whether the command may enter its own guarded validation.
	 */
	public static function tqh_authorize_scan( array $payload, TQH_Actor $actor ): bool {
		return $actor->tqh_can( 'tqh_manage_settings' ) || ( 'system' === $actor->tqh_kind() && 'notification_domain' === ( $actor->tqh_context()['purpose'] ?? '' ) );
	}

	/**
	 * Reconciles at most 25 rows and advances one durable per-type scan cursor.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded write unit.
	 * @param array            $payload Exact fixed type.
	 * @param TQH_Actor        $actor Actual manager or scheduler actor.
	 * @return array Actual scanned count and continuation state.
	 */
	public static function tqh_scan( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( self::tqh_authorize_scan( $payload, $actor ) && 1 === count( $payload ) && in_array( $payload['type'] ?? null, TQH_Domain_Notification_Values::tqh_types(), true ) );
		$type    = $payload['type'];
		$cursors = $unit->tqh_find_records( 'notification_scan_cursor', array( 'code' => $type ), 2 );
		TQH_Data::tqh_require( 1 >= count( $cursors ) );
		$cursor = $cursors[0] ?? null;
		$offset = null === $cursor ? 0 : $cursor['data']['offset'];
		TQH_Data::tqh_require( is_int( $offset ) && 0 <= $offset && 1000000 >= $offset );
		$rows = $unit->tqh_find_records( $type, array( 'archived' => 0 ), 25, $offset );
		foreach ( $rows as $row ) {
			self::tqh_changed( $unit, $type, $row, 'scan' );
		}
		$more   = 25 === count( $rows ) && 1000000 > $offset + 25;
		$values = array(
			'code'   => $type,
			'status' => 'active',
			'data'   => array( 'offset' => $more ? $offset + 25 : 0 ),
		);
		if ( null !== $cursor ) {
			$values['id'] = $cursor['id'];
		}
		$unit->tqh_save_record( 'notification_scan_cursor', $values, null === $cursor ? null : $cursor['revision'] );
		return array(
			'scanned'  => count( $rows ),
			'has_more' => $more,
		);
	}
}
