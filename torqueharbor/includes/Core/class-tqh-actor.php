<?php
/**
 * Authenticated internal command identities.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Represents an immutable identity established before a domain transaction.
 *
 * @since 1.0.0
 */
final class TQH_Actor {
	/**
	 * Actor kind.
	 *
	 * @var string
	 */
	private $tqh_actor_kind;
	/**
	 * WordPress user identifier, or zero.
	 *
	 * @var int
	 */
	private $tqh_actor_user;
	/**
	 * Verified internal context.
	 *
	 * @var array
	 */
	private $tqh_actor_context;
	/**
	 * Capability decisions captured before the transaction.
	 *
	 * @var array
	 */
	private $tqh_capabilities = array();

	/**
	 * Creates an internal identity.
	 *
	 * @since 1.0.0
	 *
	 * @param string $kind Actor kind.
	 * @param int    $user_id WordPress user identifier.
	 * @param array  $context Verified adapter context.
	 */
	private function __construct( $kind, $user_id, $context ) {
		$this->tqh_actor_kind    = $kind;
		$this->tqh_actor_user    = $user_id;
		$this->tqh_actor_context = $context;
		if ( 0 < $user_id ) {
			foreach ( array( 'tqh_manage_settings', 'tqh_manage_bookings', 'tqh_manage_customers', 'tqh_manage_vehicles', 'tqh_manage_work_orders', 'tqh_manage_rentals', 'tqh_view_reports', 'tqh_manage_catalog', 'tqh_manage_payments', 'tqh_manage_imports', 'tqh_manage_staff', 'tqh_view_own', 'tqh_edit_own_profile', 'tqh_edit_own_schedule', 'tqh_edit_own_special_days', 'tqh_edit_own_days_off', 'tqh_manage_own_bookings', 'tqh_view_own_customers' ) as $capability ) {
				$this->tqh_capabilities[ $capability ] = user_can( $user_id, $capability );
			}
		}
	}

	/**
	 * Captures the actual current WordPress identity.
	 *
	 * @since 1.0.0
	 *
	 * @return TQH_Actor Actual current user, with no client-selected identity.
	 */
	public static function tqh_current_user() {
		return new self( 'user', get_current_user_id(), array() );
	}

	/**
	 * Creates an unprivileged public identity.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token_fingerprint Optional. Verified token fingerprint. Default empty.
	 * @return TQH_Actor Unprivileged public actor.
	 */
	public static function tqh_public( $token_fingerprint = '' ) {
		TQH_Data::tqh_require( is_string( $token_fingerprint ) && 128 >= strlen( $token_fingerprint ) );
		return new self( 'public', 0, array( 'fingerprint' => $token_fingerprint ) );
	}

	/**
	 * Creates an internal scheduled-operation identity.
	 *
	 * @since 1.0.0
	 *
	 * @param string $purpose Allowlisted by the receiving command authorizer.
	 * @return TQH_Actor Internal actor without automatic user capabilities.
	 */
	public static function tqh_system( $purpose ) {
		return new self( 'system', 0, array( 'purpose' => TQH_Data::tqh_key( $purpose ) ) );
	}

	/**
	 * Captures an already authenticated provider event.
	 *
	 * @since 1.0.0
	 *
	 * @param string $provider Verified provider identifier.
	 * @param string $verified_reference Verified account or event scope.
	 * @return TQH_Actor Provider identity; caller must verify the protocol first.
	 */
	public static function tqh_provider( $provider, $verified_reference ) {
		TQH_Data::tqh_require( is_string( $verified_reference ) && 0 < strlen( $verified_reference ) && 255 >= strlen( $verified_reference ) );
		return new self(
			'provider',
			0,
			array(
				'provider'  => TQH_Data::tqh_key( $provider ),
				'reference' => $verified_reference,
			)
		);
	}

	/**
	 * Captures an authenticated installation-owned API credential.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $user_id Verified WordPress user identifier.
	 * @param string $credential_id Verified active credential identifier.
	 * @param array  $scopes Verified capability scopes.
	 * @return TQH_Actor Restricted API actor.
	 */
	public static function tqh_api( $user_id, $credential_id, $scopes ) {
		TQH_Data::tqh_require( is_int( $user_id ) && 0 < $user_id && is_array( $scopes ) );
		foreach ( $scopes as $scope ) {
			TQH_Data::tqh_key( $scope );
		}
		return new self(
			'api',
			$user_id,
			array(
				'credential' => TQH_Data::tqh_key( $credential_id ),
				'scopes'     => array_values( $scopes ),
			)
		);
	}

	/**
	 * Retrieves the actor kind.
	 *
	 * @since 1.0.0
	 *
	 * @return string Actor kind.
	 */
	public function tqh_kind() {
		return $this->tqh_actor_kind;
	}

	/**
	 * Retrieves the verified WordPress user identifier.
	 *
	 * @since 1.0.0
	 *
	 * @return int User identifier or zero.
	 */
	public function tqh_user_id() {
		return $this->tqh_actor_user;
	}

	/**
	 * Retrieves a stable receipt identity without retaining a secret token.
	 *
	 * @since 1.0.0
	 *
	 * @return string Actor identity digest.
	 */
	public function tqh_identity() {
		$identity_context = $this->tqh_actor_context;
		if ( 'api' === $this->tqh_actor_kind ) {
			unset( $identity_context['scopes'] );
		}
		return hash( 'sha256', TQH_Data::tqh_json( array( $this->tqh_actor_kind, $this->tqh_actor_user, $identity_context ) ) );
	}

	/**
	 * Checks a real user capability and an API credential's additional scope.
	 *
	 * @since 1.0.0
	 *
	 * @param string $capability Required plugin capability.
	 * @return bool Whether the actor has that capability.
	 */
	public function tqh_can( $capability ) {
		if ( true !== ( $this->tqh_capabilities[ $capability ] ?? false ) ) {
			return false;
		}
		return 'api' !== $this->tqh_actor_kind || in_array( $capability, $this->tqh_actor_context['scopes'], true );
	}

	/**
	 * Retrieves verified context for an internal command authorizer.
	 *
	 * @since 1.0.0
	 *
	 * @return array Verified context, without raw credentials.
	 */
	public function tqh_context() {
		return $this->tqh_actor_context;
	}
}
