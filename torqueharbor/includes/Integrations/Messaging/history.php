<?php
/**
 * Authorized minimal delivery facts for the actual notification history renderer.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the latest five actual attempt summaries without exposing contact or content.
 *
 * @since 1.0.0
 * @param int       $outbox_id Actual persisted notification identity.
 * @param TQH_Actor $actor Actual current settings operator.
 * @return array|WP_Error Safe provider/acceptance/delivery summaries from one snapshot.
 */
function tqh_messaging_delivery_status( int $outbox_id, TQH_Actor $actor ) {
	if ( 1 > $outbox_id || ! $actor->tqh_can( 'tqh_manage_settings' ) ) {
		return tqh_messaging_error( 'history_access', 403 ); }
	return tqh_plugin()->tqh_records()->tqh_snapshot(
		static function ( TQH_Unit_Of_Work $unit ) use ( $outbox_id ): array {
			$rows = $unit->tqh_find_outbox( array( 'id' => $outbox_id ), 1 );
			if ( ! $rows ) {
				return array(
					'attempts' => array(),
					'limited'  => false,
				); }
			$attempts = array();
			for ( $attempt = max( 1, $rows[0]['attempts'] - 4 ); $attempt <= $rows[0]['attempts']; ++$attempt ) {
				foreach ( array( 'twilio', 'vonage', 'whatsapp', 'telegram' ) as $provider ) {
					$code     = hash( 'sha256', $provider . '|' . $outbox_id . '|' . $attempt );
					$bindings = $unit->tqh_find_records( 'message_delivery', array( 'code' => $code ), 1 );
					if ( ! $bindings ) {
						continue; }
					$binding = $bindings[0];
					$states  = array();
					foreach ( $unit->tqh_find_records( 'message_reference', array( 'parent_id' => $binding['id'] ), 10 ) as $reference ) {
						$states[] = $reference['data']['state'];
					}
					$attempts[] = array(
						'attempt'         => $attempt,
						'provider'        => $provider,
						'acceptance'      => $binding['status'],
						'delivery_states' => $states,
						'updated_at'      => $binding['updated_at'],
					);
				}
			}
			return array(
				'attempts' => $attempts,
				'limited'  => 5 < $rows[0]['attempts'],
			);
		}
	);
}
