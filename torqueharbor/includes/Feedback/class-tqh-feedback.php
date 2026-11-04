<?php
/**
 * Expiring completion-bound feedback and actual once-only persisted ratings.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps bearer authorization tied to the current actual completed customer record.
 *
 * @since 1.0.0
 */
final class TQH_Feedback {
	/**
	 * Installation secret captured outside guarded units.
	 *
	 * @var string
	 */
	private static string $tqh_secret = '';
	/**
	 * Local protected page URL captured outside guarded units.
	 *
	 * @var string
	 */
	private static string $tqh_base = '';

	/**
	 * Captures local configuration without any delivery or provider request.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		self::$tqh_secret = wp_salt( 'auth' );
		self::$tqh_base   = admin_url( 'admin-post.php?action=tqh_feedback' );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register' ) );
		add_action( 'init', array( __CLASS__, 'tqh_notifications' ), 6 );
	}

	/**
	 * Registers only fixed issue and submit operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared guarded dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'feedback.issue', array( __CLASS__, 'tqh_issue_command' ), array( 'TQH_Account_Links', 'tqh_authorize' ) );
		$bus->tqh_register( 'feedback.submit', array( __CLASS__, 'tqh_submit' ), array( 'TQH_Account_Links', 'tqh_authorize' ) );
	}

	/**
	 * Registers actual ID-only outbox event resolvers after all modules are loaded.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_notifications(): void {
		if ( function_exists( 'tqh_notifications_register_event' ) ) {
			tqh_notifications_register_event( 'feedback.request', array( __CLASS__, 'tqh_notice' ) );
			tqh_notifications_register_event( 'loyalty.reward', array( 'TQH_Loyalty', 'tqh_notice' ) );
		}
	}

	/**
	 * Requires a real current completed target and exact active customer link.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param string           $type Fixed booking/rental/work_order type.
	 * @param int              $id Actual target identity.
	 * @return array Actual target and customer.
	 */
	private static function tqh_target( TQH_Unit_Of_Work $unit, string $type, int $id ): array {
		TQH_Data::tqh_require( in_array( $type, array( 'booking', 'rental', 'work_order' ), true ) && 0 < $id );
		$target   = $unit->tqh_get_record( $type, $id );
		$customer = null === $target ? null : $unit->tqh_get_record( 'customer', $target['customer_id'] );
		TQH_Data::tqh_require( null !== $target && 0 === $target['archived'] && 'completed' === $target['status'] && null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] );
		return array( $target, $customer );
	}

	/**
	 * Derives a retry-stable private nonce before entering a command.
	 *
	 * @since 1.0.0
	 * @param string    $type Actual fixed completed type.
	 * @param int       $id Actual completed identity.
	 * @param TQH_Actor $actor Actual owner or corresponding manager.
	 * @param string    $key Stable command retry key.
	 * @return array|WP_Error Actual request/link or safe authorization failure.
	 */
	public static function tqh_issue( string $type, int $id, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( '' === self::$tqh_secret || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) ) {
			return new WP_Error( 'tqh_feedback_key', __( 'Reload this completed record before requesting feedback.', 'torqueharbor' ) );
		}
		$nonce  = hash_hmac( 'sha256', TQH_Data::tqh_json( array( $type, $id, $actor->tqh_identity(), $key ) ), self::$tqh_secret );
		$result = tqh_plugin()->tqh_commands()->tqh_execute(
			'feedback.issue',
			array(
				'type'  => $type,
				'id'    => $id,
				'nonce' => $nonce,
			),
			$actor,
			$key
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array_merge( $result, array( 'url' => self::tqh_url( $result['id'], self::tqh_token( $nonce ) ) ) );
	}

	/**
	 * Produces a bearer value only from installation-private derivation material.
	 *
	 * @since 1.0.0
	 * @param string $nonce Saved retry-stable nonce.
	 * @return string Opaque authorization secret.
	 */
	private static function tqh_token( string $nonce ): string {
		TQH_Data::tqh_require( '' !== self::$tqh_secret && 1 === preg_match( '/^[a-f0-9]{64}$/D', $nonce ) );
		return hash_hmac( 'sha256', 'feedback:' . $nonce, self::$tqh_secret );
	}

	/**
	 * Builds the fixed protected destination without a WordPress callback in a unit.
	 *
	 * @since 1.0.0
	 * @param int    $id Actual feedback request identity.
	 * @param string $token Actual opaque bearer.
	 * @return string Local URL with no user-selected redirect.
	 */
	private static function tqh_url( int $id, string $token ): string {
		return self::$tqh_base . '&id=' . $id . '&token=' . $token;
	}

	/**
	 * Issues a scoped expiring request after checking actual current object authority.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded writable unit.
	 * @param array            $payload Exact type/id/server-prepared nonce.
	 * @param TQH_Actor        $actor Actual owner or corresponding manager.
	 * @return array Safe saved identity without its bearer secret.
	 */
	public static function tqh_issue_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'type', 'id', 'nonce' ) );
		TQH_Data::tqh_require( is_string( $payload['type'] ) && is_string( $payload['nonce'] ) );
		list( $target, $customer ) = self::tqh_target( $unit, $payload['type'], TQH_Discount_Values::tqh_int( $payload['id'], 1, PHP_INT_MAX ) );
		$caps                      = array(
			'booking'    => 'tqh_manage_bookings',
			'rental'     => 'tqh_manage_rentals',
			'work_order' => 'tqh_manage_work_orders',
		);
		TQH_Data::tqh_require( $actor->tqh_can( $caps[ $target['type'] ] ) || TQH_Catalog::tqh_owns_customer( $customer, $actor ) );
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( TQH_Discount_Values::tqh_rows(
			$unit,
			'feedback_request',
			array(
				'parent_id' => $target['id'],
				'code'      => $target['type'],
				'archived'  => 0,
			)
		) as $old ) {
			if ( 'submitted' === $old['status'] || ( 'pending' === $old['status'] && $old['end_at'] > $now && $old['owner_id'] === $customer['owner_id'] && TQH_Account_Links::tqh_contact_digest( $customer ) === $old['data']['contact_digest'] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_feedback_exists', TQH_Guarded_Messages::tqh_get( 'A current feedback request or submitted rating already exists for this completed record.', 'torqueharbor' ) );
			}
		}
		$row = $unit->tqh_save_record(
			'feedback_request',
			array(
				'parent_id'   => $target['id'],
				'code'        => $target['type'],
				'customer_id' => $customer['id'],
				'vehicle_id'  => $target['vehicle_id'],
				'owner_id'    => $customer['owner_id'],
				'label'       => $target['label'],
				'status'      => 'pending',
				'start_at'    => $now,
				'end_at'      => gmdate( 'Y-m-d H:i:s', time() + 2592000 ),
				'data'        => array(
					'nonce'          => $payload['nonce'],
					'token_hash'     => hash( 'sha256', self::tqh_token( $payload['nonce'] ) ),
					'contact_digest' => TQH_Account_Links::tqh_contact_digest( $customer ),
					'rating'         => null,
					'comment'        => '',
					'submitted_at'   => null,
				),
			)
		);
		$unit->tqh_enqueue( 'feedback.request', array( 'feedback_id' => $row['id'] ), 'feedback:' . $row['id'] );
		return array(
			'id'         => $row['id'],
			'revision'   => $row['revision'],
			'expires_at' => $row['end_at'],
			'status'     => $row['status'],
		);
	}

	/**
	 * Rechecks the secret, current customer/contact and actual completed object.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current consistent unit.
	 * @param int              $id Actual feedback request identity.
	 * @param string           $token Supplied opaque bearer.
	 * @return array Actual authorized request.
	 */
	private static function tqh_access( TQH_Unit_Of_Work $unit, int $id, string $token ): array {
		TQH_Data::tqh_require( 0 < $id && 1 === preg_match( '/^[a-f0-9]{64}$/D', $token ) );
		$row = $unit->tqh_get_record( 'feedback_request', $id );
		TQH_Data::tqh_require( null !== $row && 0 === $row['archived'] && in_array( $row['status'], array( 'pending', 'submitted' ), true ) && $row['end_at'] > gmdate( 'Y-m-d H:i:s' ) && hash_equals( $row['data']['token_hash'], hash( 'sha256', $token ) ) );
		list( $target, $customer ) = self::tqh_target( $unit, $row['code'], $row['parent_id'] );
		TQH_Data::tqh_require( $target['customer_id'] === $row['customer_id'] && $target['vehicle_id'] === $row['vehicle_id'] && $customer['owner_id'] === $row['owner_id'] && hash_equals( $row['data']['contact_digest'], TQH_Account_Links::tqh_contact_digest( $customer ) ) );
		return $row;
	}

	/**
	 * Returns only facts authorized by this actual expiring bearer.
	 *
	 * @since 1.0.0
	 * @param int    $id Actual request identity.
	 * @param string $token Supplied opaque bearer.
	 * @return array|WP_Error Minimal safe request/rating facts.
	 */
	public static function tqh_read( int $id, string $token ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $token ): array {
				$row = self::tqh_access( $unit, $id, $token );
				return array(
					'id'           => $row['id'],
					'revision'     => $row['revision'],
					'label'        => $row['label'],
					'status'       => $row['status'],
					'expires_at'   => $row['end_at'],
					'rating'       => $row['data']['rating'],
					'comment'      => $row['data']['comment'],
					'submitted_at' => $row['data']['submitted_at'],
				);
			}
		);
	}

	/**
	 * Persists one actual rating; another command key cannot overwrite it.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded writable unit.
	 * @param array            $payload Exact id/token/rating/comment.
	 * @param TQH_Actor        $actor Actual enclosing authenticated or public session.
	 * @return array Actual immutable submitted rating identity.
	 */
	public static function tqh_submit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'id', 'token', 'rating', 'comment' ) );
		TQH_Data::tqh_require( is_string( $payload['token'] ) && ( 0 < $actor->tqh_user_id() || '' !== ( $actor->tqh_context()['fingerprint'] ?? '' ) ) );
		$row = self::tqh_access( $unit, TQH_Discount_Values::tqh_int( $payload['id'], 1, PHP_INT_MAX ), $payload['token'] );
		TQH_Data::tqh_require( 'pending' === $row['status'] );
		$data                 = $row['data'];
		$data['rating']       = TQH_Discount_Values::tqh_int( $payload['rating'], 1, 5 );
		$data['comment']      = TQH_Discount_Values::tqh_text( $payload['comment'], 2000, false );
		$data['submitted_at'] = gmdate( 'Y-m-d H:i:s' );
		$row                  = $unit->tqh_save_record(
			'feedback_request',
			array(
				'id'     => $row['id'],
				'status' => 'submitted',
				'data'   => $data,
			),
			$row['revision']
		);
		return array(
			'id'           => $row['id'],
			'revision'     => $row['revision'],
			'status'       => $row['status'],
			'rating'       => $data['rating'],
			'comment'      => $data['comment'],
			'submitted_at' => $data['submitted_at'],
		);
	}

	/**
	 * Resolves actual unchanged verified contact and never stores tokens in outbox.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Dispatcher current read unit.
	 * @param array            $payload Actual request identity only.
	 * @return array Actual message or explicit suppression.
	 */
	public static function tqh_notice( TQH_Unit_Of_Work $unit, array $payload ): array {
		TQH_Discount_Values::tqh_shape( $payload, array( 'feedback_id' ) );
		$row      = $unit->tqh_get_record( 'feedback_request', TQH_Discount_Values::tqh_int( $payload['feedback_id'], 1, PHP_INT_MAX ) );
		$customer = null === $row ? null : $unit->tqh_get_record( 'customer', $row['customer_id'] );
		$target   = null === $row ? null : $unit->tqh_get_record( $row['code'], $row['parent_id'] );
		if ( null === $row || 0 !== $row['archived'] || 'pending' !== $row['status'] || $row['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || $customer['owner_id'] !== $row['owner_id'] || ! TQH_Account_Links::tqh_verified( $customer ) || ! hash_equals( $row['data']['contact_digest'], TQH_Account_Links::tqh_contact_digest( $customer ) ) || null === $target || 0 !== $target['archived'] || 'completed' !== $target['status'] || $target['customer_id'] !== $row['customer_id'] || $target['vehicle_id'] !== $row['vehicle_id'] ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'feedback_or_verified_contact_unavailable',
			);
		}
		return array(
			'outcome'         => 'ready',
			'current_version' => $row['revision'] . ':' . $customer['revision'] . ':' . $target['revision'],
			'message'         => array(
				'to'          => $customer['data']['email'],
				'subject'     => TQH_Guarded_Messages::tqh_get( 'How was your visit?', 'torqueharbor' ),
				'text'        => TQH_Guarded_Messages::tqh_get( 'Rate your completed visit using this private link:', 'torqueharbor' ) . "\n" . self::tqh_url( $row['id'], self::tqh_token( $row['data']['nonce'] ) ),
				'attachments' => array(),
			),
		);
	}
}
