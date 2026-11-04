<?php
/**
 * Revocable once-displayed installation-owned API credentials.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rechecks durable authority in the same unit as reads, effects and replay.
 *
 * @since 1.0.0
 */
final class TQH_API_Credentials {

	/**
	 * Creates a random secret outside the guard and never persists its raw value.
	 *
	 * The immediate caller must display the successful raw credential once and
	 * discard it. An uncertain response never fabricates a recoverable secret.
	 *
	 * @since 1.0.0
	 * @param array     $input Exact label, scopes and expires_at.
	 * @param TQH_Actor $actor Actual signed-in issuing account.
	 * @param string    $key Stable operation key for this exact prepared intent.
	 * @return array|WP_Error Safe identity plus once-only secret, or refusal.
	 */
	public static function tqh_issue( array $input, TQH_Actor $actor, string $key ): array|WP_Error {
		try {
			TQH_API_Values::tqh_shape( $input, array( 'label', 'scopes', 'expires_at' ) );
			$public  = bin2hex( random_bytes( 16 ) );
			$secret  = bin2hex( random_bytes( 32 ) );
			$payload = $input + array(
				'public_id'  => $public,
				'token_hash' => hash( 'sha256', $secret ),
			);
			$result  = tqh_plugin()->tqh_commands()->tqh_execute( 'api.credentials.issue', $payload, $actor, $key );
			if ( $result instanceof WP_Error ) {
				return $result;
			}
			$result['token'] = 'tqh_' . $public . '_' . $secret;
			return $result;
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_api_secret', __( 'A secure credential could not be created.', 'torqueharbor' ) );
		}
	}

	/**
	 * Persists only random-token hash and current explicit scope ownership.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing command guard.
	 * @param array            $payload Exact prepared credential metadata and secret hash.
	 * @param TQH_Actor        $actor Actual signed-in owner with plugin access.
	 * @return array Safe persisted identity without token or hash.
	 */
	public static function tqh_issue_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && 0 < $actor->tqh_user_id() && $actor->tqh_can( 'tqh_view_own' ) );
		TQH_API_Values::tqh_shape( $payload, array( 'label', 'scopes', 'expires_at', 'public_id', 'token_hash' ) );
		$label   = TQH_API_Values::tqh_text( $payload['label'] );
		$expires = TQH_API_Values::tqh_instant( $payload['expires_at'] );
		TQH_Data::tqh_require( $expires > gmdate( 'Y-m-d H:i:s' ) && $expires <= gmdate( 'Y-m-d H:i:s', time() + 366 * 86400 ) && is_array( $payload['scopes'] ) && array_is_list( $payload['scopes'] ) && 0 < count( $payload['scopes'] ) && 13 >= count( $payload['scopes'] ) && is_string( $payload['public_id'] ) && 1 === preg_match( '/^[a-f0-9]{32}$/D', $payload['public_id'] ) && is_string( $payload['token_hash'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['token_hash'] ) );
		$known        = TQH_API_Operations::tqh_scopes();
		$capabilities = array();
		foreach ( $payload['scopes'] as $scope ) {
			TQH_Data::tqh_require( is_string( $scope ) && isset( $known[ $scope ] ) );
			$granted = false;
			foreach ( $known[ $scope ] as $capability ) {
				if ( $actor->tqh_can( $capability ) ) {
					$capabilities[] = $capability;
					$granted        = true;
				}
			}
			TQH_Data::tqh_require( $granted );
		}
		$scopes = array_values( array_unique( $payload['scopes'] ) );
		TQH_Data::tqh_require( count( $scopes ) === count( $payload['scopes'] ) && array() === $unit->tqh_find_records( 'api_credential', array( 'code' => $payload['public_id'] ), 1 ) );
		sort( $scopes, SORT_STRING );
		$capabilities = array_values( array_unique( $capabilities ) );
		sort( $capabilities, SORT_STRING );
		$row = $unit->tqh_save_record(
			'api_credential',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'code'     => $payload['public_id'],
				'label'    => $label,
				'status'   => 'active',
				'end_at'   => $expires,
				'data'     => array(
					'scopes'       => $scopes,
					'capabilities' => $capabilities,
					'token_hash'   => $payload['token_hash'],
					'issued_at'    => gmdate( 'Y-m-d H:i:s' ),
				),
			)
		);
		return self::tqh_projection( $row );
	}

	/**
	 * Returns safe management metadata without secret hashes or raw credentials.
	 *
	 * @since 1.0.0
	 * @param array $row Actual authorized credential.
	 * @return array Safe management identity.
	 */
	public static function tqh_projection( array $row ): array {
		return array(
			'id'         => $row['id'],
			'revision'   => $row['revision'],
			'public_id'  => $row['code'],
			'label'      => $row['label'],
			'status'     => $row['status'],
			'expires_at' => $row['end_at'],
			'scopes'     => $row['data']['scopes'],
		);
	}

	/**
	 * Revokes only the actual current owner's credential and preserves its audit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing command guard.
	 * @param array            $payload Exact id/revision.
	 * @param TQH_Actor        $actor Actual signed-in owner.
	 * @return array Safe current revoked identity.
	 */
	public static function tqh_revoke( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_API_Values::tqh_shape( $payload, array( 'id', 'revision' ) );
		$row = TQH_API_Values::tqh_record( $unit, 'api_credential', TQH_API_Values::tqh_integer( $payload['id'], 1 ) );
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && $actor->tqh_user_id() === $row['owner_id'] && TQH_API_Values::tqh_integer( $payload['revision'], 1 ) === $row['revision'] );
		$data               = $row['data'];
		$data['revoked_at'] = gmdate( 'Y-m-d H:i:s' );
		$row                = $unit->tqh_save_record(
			'api_credential',
			array(
				'id'     => $row['id'],
				'status' => 'revoked',
				'data'   => $data,
			),
			$row['revision']
		);
		return self::tqh_projection( $row );
	}

	/**
	 * Authenticates a random bearer without accepting client-selected identities.
	 *
	 * @since 1.0.0
	 * @param string $bearer Complete strict credential.
	 * @param bool   $mcp Optional. Bind this actor to additional MCP policy/scope. Default false.
	 * @return TQH_Actor|WP_Error Current scoped user actor or generic refusal.
	 */
	public static function tqh_authenticate( #[SensitiveParameter] string $bearer, bool $mcp = false ): TQH_Actor|WP_Error {
		if ( 1 !== preg_match( '/^tqh_([a-f0-9]{32})_([a-f0-9]{64})$/D', $bearer, $parts ) ) {
			return new WP_Error( 'tqh_api_auth', __( 'This local credential is unavailable or expired.', 'torqueharbor' ), array( 'status' => 401 ) );
		}
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $parts ): array {
				$rows = $unit->tqh_find_records(
					'api_credential',
					array(
						'code'     => $parts[1],
						'archived' => 0,
						'status'   => 'active',
					),
					2
				);
				if ( 1 !== count( $rows ) || $rows[0]['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || ! hash_equals( $rows[0]['data']['token_hash'], hash( 'sha256', $parts[2] ) ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_api_auth', TQH_Guarded_Messages::tqh_get( 'This local credential is unavailable or expired.', 'torqueharbor' ), array( 'status' => 401 ) );
				}
				return array(
					'user_id'      => $rows[0]['owner_id'],
					'public_id'    => $rows[0]['code'],
					'capabilities' => $rows[0]['data']['capabilities'],
				);
			}
		);
		if ( ! ( $result instanceof WP_Error ) ) {
			clean_user_cache( $result['user_id'] );
		}
		if ( $result instanceof WP_Error || false === get_userdata( $result['user_id'] ) ) {
			return new WP_Error( 'tqh_api_auth', __( 'This local credential is unavailable or expired.', 'torqueharbor' ), array( 'status' => 401 ) );
		}
		return TQH_Actor::tqh_api( $result['user_id'], $result['public_id'] . ( $mcp ? '.mcp' : '' ), $result['capabilities'] );
	}

	/**
	 * Rechecks current credential authority before effects and receipt replay.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Same actual guarded/read snapshot unit.
	 * @param TQH_Actor        $actor Actual authenticated API actor.
	 * @param string           $command Fixed actual command/read purpose.
	 * @return void
	 * @throws TQH_Domain_Exception When current scope, owner, policy or expiry refuses access.
	 */
	public static function tqh_guard( TQH_Unit_Of_Work $unit, TQH_Actor $actor, string $command ): void {
		$context    = $actor->tqh_context();
		$credential = $context['credential'] ?? '';
		$valid      = 'api' === $actor->tqh_kind() && is_string( $credential ) && 1 === preg_match( '/^([a-f0-9]{32})(\.mcp)?$/D', $credential, $parts );
		$rows       = $valid ? $unit->tqh_find_records(
			'api_credential',
			array(
				'code'     => $parts[1],
				'archived' => 0,
				'status'   => 'active',
			),
			2
		) : array();
		$required   = TQH_API_Operations::tqh_required( $command );
		$policy     = TQH_Protocol_Policy::tqh_current( $unit )['data'];
		$mcp        = $valid && isset( $parts[2] );
		$authorized = false;
		foreach ( array_intersect( $required, $rows[0]['data']['scopes'] ?? array() ) as $scope ) {
			foreach ( TQH_API_Operations::tqh_scopes()[ $scope ] ?? array() as $capability ) {
				if ( $actor->tqh_can( $capability ) ) {
					$authorized = true;
				}
			}
		}
		if ( ! $authorized || ! $policy['api_enabled'] || 1 !== count( $rows ) || $actor->tqh_user_id() !== $rows[0]['owner_id'] || $rows[0]['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || ( $context['scopes'] ?? array() ) !== $rows[0]['data']['capabilities'] || array() === array_intersect( $required, $rows[0]['data']['scopes'] ) || ( $mcp && ( ! $policy['mcp_enabled'] || ! in_array( 'mcp', $rows[0]['data']['scopes'], true ) ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_api_scope', TQH_Guarded_Messages::tqh_get( 'The current local credential does not permit this operation.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
	}
}
