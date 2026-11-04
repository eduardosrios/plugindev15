<?php
/**
 * Revocable privacy-scoped local calendar subscriptions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lets calendar clients subscribe to this installation without external sync.
 *
 * @since 1.0.0
 */
final class TQH_Calendar_Feeds {

	/**
	 * Prepares a secret outside the guard and returns its URL only once.
	 *
	 * @since 1.0.0
	 * @param array     $input Exact scope, subject_id, expires_at and label.
	 * @param TQH_Actor $actor Actual signed-in feed owner.
	 * @param string    $key Stable exact-intent idempotency key.
	 * @return array|WP_Error Safe identity with once-only private subscription URL.
	 */
	public static function tqh_issue( array $input, TQH_Actor $actor, string $key ): array|WP_Error {
		try {
			TQH_API_Values::tqh_shape( $input, array( 'scope', 'subject_id', 'expires_at', 'label' ) );
			$public = bin2hex( random_bytes( 16 ) );
			$secret = bin2hex( random_bytes( 32 ) );
			$result = tqh_plugin()->tqh_commands()->tqh_execute(
				'calendar.feed.issue',
				$input + array(
					'public_id'  => $public,
					'token_hash' => hash( 'sha256', $secret ),
				),
				$actor,
				$key
			);
			if ( $result instanceof WP_Error ) {
				return $result;
			}
			$result['url'] = rest_url( 'torqueharbor/v1/calendar/feed/' . $public . '/' . $secret );
			return $result;
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_calendar_secret', __( 'A secure subscription could not be created.', 'torqueharbor' ) );
		}
	}

	/**
	 * Stores only a random feed-secret hash and its current scope ceiling.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact prepared metadata and hash.
	 * @param TQH_Actor        $actor Actual signed-in feed owner.
	 * @return array Safe current subscription identity without its secret.
	 */
	public static function tqh_issue_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) );
		TQH_API_Values::tqh_shape( $payload, array( 'scope', 'subject_id', 'expires_at', 'label', 'public_id', 'token_hash' ) );
		$expires = TQH_API_Values::tqh_instant( $payload['expires_at'] );
		TQH_Data::tqh_require( $expires > gmdate( 'Y-m-d H:i:s' ) && $expires <= gmdate( 'Y-m-d H:i:s', time() + 366 * 86400 ) && is_string( $payload['scope'] ) && is_string( $payload['public_id'] ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $payload['public_id'] ) && is_string( $payload['token_hash'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['token_hash'] ) && array() === $unit->tqh_find_records( 'calendar_feed', array( 'code' => $payload['public_id'] ), 1 ) );
		$subject = TQH_API_Values::tqh_integer( $payload['subject_id'] );
		TQH_Calendar::tqh_events_in_unit( $unit, $actor, $payload['scope'], $subject, gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s', time() + 86400 ) );
		$capabilities = array();
		foreach ( array( 'tqh_view_own', 'tqh_manage_bookings', 'tqh_manage_rentals', 'tqh_manage_vehicles', 'tqh_manage_staff', 'tqh_manage_own_bookings', 'tqh_view_own_customers' ) as $capability ) {
			if ( $actor->tqh_can( $capability ) ) {
				$capabilities[] = $capability;
			}
		}
		$row = $unit->tqh_save_record(
			'calendar_feed',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'code'     => $payload['public_id'],
				'label'    => TQH_API_Values::tqh_text( $payload['label'] ),
				'status'   => 'active',
				'end_at'   => $expires,
				'data'     => array(
					'scope'        => $payload['scope'],
					'subject_id'   => $subject,
					'token_hash'   => $payload['token_hash'],
					'capabilities' => $capabilities,
				),
			)
		);
		return self::tqh_projection( $row );
	}

	/**
	 * Returns subscription management metadata without its URL or token hash.
	 *
	 * @since 1.0.0
	 * @param array $row Actual authorized subscription.
	 * @return array Safe subscription identity.
	 */
	public static function tqh_projection( array $row ): array {
		return array(
			'id'         => $row['id'],
			'revision'   => $row['revision'],
			'label'      => $row['label'],
			'status'     => $row['status'],
			'expires_at' => $row['end_at'],
			'scope'      => $row['data']['scope'],
			'subject_id' => $row['data']['subject_id'],
		);
	}

	/**
	 * Revokes only the actual current owner's exact subscription revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact id and revision.
	 * @param TQH_Actor        $actor Actual signed-in feed owner.
	 * @return array Safe revoked identity.
	 */
	public static function tqh_revoke( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_API_Values::tqh_shape( $payload, array( 'id', 'revision' ) );
		$row = TQH_API_Values::tqh_record( $unit, 'calendar_feed', TQH_API_Values::tqh_integer( $payload['id'], 1 ) );
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && $actor->tqh_user_id() === $row['owner_id'] && TQH_API_Values::tqh_integer( $payload['revision'], 1 ) === $row['revision'] );
		return self::tqh_projection(
			$unit->tqh_save_record(
				'calendar_feed',
				array(
					'id'     => $row['id'],
					'status' => 'revoked',
				),
				$row['revision']
			)
		);
	}

	/**
	 * Rechecks hash, expiry, owner, role and actual scope on every subscription read.
	 *
	 * @since 1.0.0
	 * @param string $identifier Actual random public subscription identity.
	 * @param string $secret Actual random secret from the private subscription URL.
	 * @return string|WP_Error Current authorized ICS bytes or generic refusal.
	 */
	public static function tqh_fetch( string $identifier, #[SensitiveParameter] string $secret ): string|WP_Error {
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/D', $identifier ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $secret ) ) {
			return new WP_Error( 'tqh_calendar_feed', __( 'This subscription is unavailable or expired.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$lookup = tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => array( 'feed' => self::tqh_current( $unit, $identifier, $secret ) ) );
		if ( $lookup instanceof WP_Error ) {
			return $lookup;
		}
		clean_user_cache( $lookup['feed']['owner_id'] );
		if ( false === get_userdata( $lookup['feed']['owner_id'] ) ) {
			return new WP_Error( 'tqh_calendar_feed', __( 'This subscription is unavailable or expired.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$actor  = TQH_Actor::tqh_api( $lookup['feed']['owner_id'], 'calendar.' . $identifier, $lookup['feed']['data']['capabilities'] );
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $identifier, $secret, $actor, $lookup ): array {
				$feed = self::tqh_current( $unit, $identifier, $secret );
				TQH_Data::tqh_require( $feed['revision'] === $lookup['feed']['revision'] && $feed['owner_id'] === $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) );
				return array( 'events' => TQH_Calendar::tqh_events_in_unit( $unit, $actor, $feed['data']['scope'], $feed['data']['subject_id'], gmdate( 'Y-m-d H:i:s', time() - 30 * 86400 ), gmdate( 'Y-m-d H:i:s', time() + 366 * 86400 ) ) );
			}
		);
		return $result instanceof WP_Error ? $result : TQH_ICalendar::tqh_write( $result['events'] );
	}

	/**
	 * Resolves one current active subscription without leaking why it was refused.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param string           $identifier Validated random identity.
	 * @param string           $secret Validated random secret.
	 * @return array Current authorized hash-verified subscription.
	 */
	private static function tqh_current( TQH_Unit_Of_Work $unit, string $identifier, #[SensitiveParameter] string $secret ): array {
		$rows = $unit->tqh_find_records(
			'calendar_feed',
			array(
				'code'     => $identifier,
				'archived' => 0,
				'status'   => 'active',
			),
			2
		);
		if ( ! TQH_Protocol_Policy::tqh_current( $unit )['data']['calendar_enabled'] || 1 !== count( $rows ) || $rows[0]['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || ! hash_equals( $rows[0]['data']['token_hash'], hash( 'sha256', $secret ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_calendar_feed', TQH_Guarded_Messages::tqh_get( 'This subscription is unavailable or expired.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return $rows[0];
	}
}
