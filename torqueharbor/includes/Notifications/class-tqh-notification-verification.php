<?php
/**
 * Current-scope customer verification email resolver.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Resolves only the actual still-pending proof for unchanged active contact details.
 *
 * @since 1.0.0
 */
final class TQH_Notification_Verification {
	/**
	 * Installation secret obtained outside the read transaction.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private static $tqh_secret = '';

	/**
	 * Translated content prepared outside the read transaction.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private static $tqh_templates = array();

	/**
	 * Registers the actual emitted event after translations may safely initialize.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		self::$tqh_secret = wp_salt( 'auth' );
		add_action( 'init', array( __CLASS__, 'tqh_register' ), 5 );
	}

	/**
	 * Prepares trusted content and installs the fixed current-state resolver.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register(): void {
		self::$tqh_templates = array(
			'subject' => TQH_Guarded_Messages::tqh_get( 'Verify your contact details', 'torqueharbor' ),
			/* translators: 1: six-digit verification code, 2: expiry in UTC. */
			'text'    => TQH_Guarded_Messages::tqh_get( 'Your verification code is %1$s. It expires at %2$s UTC. Use it only in the customer form that requested it. If you did not request this code, you can ignore this email.', 'torqueharbor' ),
		);
		tqh_notifications_register_event( 'customer.verification', array( __CLASS__, 'tqh_resolve' ) );
	}

	/**
	 * Returns the first matching scope while scanning newest proofs first.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param int              $customer_id Actual customer identity.
	 * @param string           $scope Exact token's server-established operation scope.
	 * @return array|null Latest proof in this scope, including revoked or expired proofs.
	 */
	private static function tqh_latest( TQH_Unit_Of_Work $unit, int $customer_id, string $scope ): ?array {
		$offset = 0;
		do {
			$tokens = $unit->tqh_find_records(
				'customer_verification',
				array(
					'customer_id' => $customer_id,
					'order_by'    => 'id',
					'order'       => 'DESC',
				),
				100,
				$offset
			);
			foreach ( $tokens as $token ) {
				if ( ( $token['data']['scope'] ?? null ) === $scope ) {
					return $token;
				}
			}
			$count   = count( $tokens );
			$offset += $count;
		} while ( 100 === $count );
		return null;
	}

	/**
	 * Performs only pure validation and current reads inside the dispatcher snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param array            $payload Exact committed customer verification intent.
	 * @return array Ready email or an explicit safe suppression reason.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload ): array {
		$suppressed = array(
			'outcome' => 'suppressed',
			'reason'  => 'verification_ineligible',
		);
		if ( 5 !== count( $payload ) || array_diff( array_keys( $payload ), array( 'customer_id', 'verification_id', 'to', 'code', 'expires_at' ) ) || ! is_int( $payload['customer_id'] ?? null ) || 0 >= $payload['customer_id'] || ! is_int( $payload['verification_id'] ?? null ) || 0 >= $payload['verification_id'] || ! is_string( $payload['to'] ?? null ) || ! is_string( $payload['code'] ?? null ) || ! preg_match( '/^[0-9]{6}$/D', $payload['code'] ) || ! tqh_notifications_is_date( $payload['expires_at'] ?? null ) || '' === self::$tqh_secret || ! self::$tqh_templates ) {
			return $suppressed;
		}
		$customer = $unit->tqh_get_record( 'customer', $payload['customer_id'] );
		$token    = $unit->tqh_get_record( 'customer_verification', $payload['verification_id'] );
		if ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || null === $token || 0 !== $token['archived'] || 'pending' !== $token['status'] || $token['customer_id'] !== $customer['id'] || $token['end_at'] !== $payload['expires_at'] || $token['end_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
			return $suppressed;
		}
		$data = $token['data'];
		if ( ! is_string( $data['scope'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $data['scope'] ) || ! is_string( $data['email'] ?? null ) || ! is_string( $customer['data']['email'] ?? null ) || ! is_string( $customer['data']['name'] ?? null ) || $payload['to'] !== $data['email'] || $data['email'] !== $customer['data']['email'] || ! is_int( $data['attempts'] ?? null ) || 0 > $data['attempts'] || 5 <= $data['attempts'] || ! is_string( $data['code_hash'] ?? null ) || ! is_string( $data['contact_digest'] ?? null ) ) {
			return $suppressed;
		}
		$digest = hash(
			'sha256',
			TQH_Data::tqh_json(
				array(
					'name'  => $customer['data']['name'],
					'email' => $customer['data']['email'],
					'phone' => $customer['data']['phone'] ?? '',
				)
			)
		);
		$hash   = hash_hmac( 'sha256', $customer['id'] . "\n" . $data['scope'] . "\n" . $digest . "\n" . $payload['code'], self::$tqh_secret );
		$latest = self::tqh_latest( $unit, $customer['id'], $data['scope'] );
		if ( ! hash_equals( $data['contact_digest'], $digest ) || ! hash_equals( $data['code_hash'], $hash ) || null === $latest || $latest['id'] !== $token['id'] ) {
			return $suppressed;
		}
		return array(
			'outcome'         => 'ready',
			'current_version' => $customer['id'] . ':' . $customer['revision'] . ':' . $token['id'] . ':' . $token['revision'],
			'message'         => array(
				'to'          => $payload['to'],
				'subject'     => self::$tqh_templates['subject'],
				'text'        => sprintf( self::$tqh_templates['text'], $payload['code'], $payload['expires_at'] ),
				'attachments' => array(),
			),
		);
	}
}
