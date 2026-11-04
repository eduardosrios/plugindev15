<?php
/**
 * Expiring verified-contact claims into an already authenticated account.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Links one actual profile without email matching or password persistence.
 *
 * @since 1.0.0
 */
final class TQH_Account_Links {
	/**
	 * Initialized services outside guarded attempts.
	 *
	 * @var TQH_Plugin
	 */
	private static TQH_Plugin $tqh_plugin;
	/**
	 * Installation-only token derivation secret captured before transactions.
	 *
	 * @var string
	 */
	private static string $tqh_secret = '';
	/**
	 * Trusted local delivery destination captured outside transactions.
	 *
	 * @var string
	 */
	private static string $tqh_base = '';

	/**
	 * Installs only local hooks; initialization never sends a message.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		self::$tqh_secret = wp_salt( 'auth' );
		self::$tqh_base   = admin_url( 'admin-post.php' );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register' ) );
		add_action( 'init', array( __CLASS__, 'tqh_notification' ), 6 );
		add_action( 'admin_post_tqh_account_claim', array( __CLASS__, 'tqh_page' ) );
		add_action( 'admin_post_nopriv_tqh_account_claim', array( __CLASS__, 'tqh_page' ) );
	}

	/**
	 * Registers the fixed issue and consume operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded command bus.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'access.links.issue', array( __CLASS__, 'tqh_issue_command' ), array( __CLASS__, 'tqh_authorize' ) );
		$bus->tqh_register( 'access.links.consume', array( __CLASS__, 'tqh_consume' ), array( __CLASS__, 'tqh_authorize_account' ) );
	}

	/**
	 * Requires an actual account or enclosing verified public session.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed input, checked under the guard.
	 * @param TQH_Actor $actor Server-established identity.
	 * @return true|WP_Error Initial authority, never an email lookup.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): true|WP_Error {
		$context = $actor->tqh_context();
		return 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && is_string( $context['fingerprint'] ?? null ) && '' !== $context['fingerprint'] ) ? true : new WP_Error( 'tqh_access_session', TQH_Guarded_Messages::tqh_get( 'Restart the verified customer form before requesting an account link.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Requires an actually authenticated account, including before own-view grant.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed claim, checked under the guard.
	 * @param TQH_Actor $actor Actual authenticated account.
	 * @return true|WP_Error Initial positive-account boundary.
	 */
	public static function tqh_authorize_account( array $payload, TQH_Actor $actor ): true|WP_Error {
		return 0 < $actor->tqh_user_id() && 'user' === $actor->tqh_kind() ? true : new WP_Error( 'tqh_access_login', TQH_Guarded_Messages::tqh_get( 'Sign in to the account that should own this customer profile.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Reproduces the exact existing D02 contact identity without presentation data.
	 *
	 * @since 1.0.0
	 * @param array $customer Actual current customer record.
	 * @return string Same name/email/phone digest used by D02 verification.
	 */
	public static function tqh_contact_digest( array $customer ): string {
		return hash(
			'sha256',
			TQH_Data::tqh_json(
				array(
					'name'  => $customer['data']['name'],
					'email' => $customer['data']['email'],
					'phone' => $customer['data']['phone'] ?? '',
				)
			)
		);
	}

	/**
	 * Checks proof of these exact current contact details rather than email syntax.
	 *
	 * @since 1.0.0
	 * @param array $customer Actual current profile.
	 * @return bool Whether D02 actually verified this unchanged contact snapshot.
	 */
	public static function tqh_verified( array $customer ): bool {
		return true === ( $customer['data']['email_verified'] ?? false ) && is_string( $customer['data']['email_verified_contact_digest'] ?? null ) && hash_equals( self::tqh_contact_digest( $customer ), $customer['data']['email_verified_contact_digest'] );
	}

	/**
	 * Derives a secret from a server secret and a saved nonsecret operation identity.
	 *
	 * @since 1.0.0
	 * @param array $data Saved actor_digest and nonce.
	 * @param int   $customer_id Exact actual customer identity.
	 * @return string Unpredictable retry-stable token, never an account password.
	 */
	private static function tqh_token( array $data, int $customer_id ): string {
		TQH_Data::tqh_require( '' !== self::$tqh_secret );
		return hash_hmac( 'sha256', TQH_Data::tqh_json( array( 'tqh_account_claim_v1', $customer_id, $data['actor_digest'], $data['nonce'] ) ), self::$tqh_secret );
	}

	/**
	 * Requests the actual fixed claim without exposing its secret to the requester.
	 *
	 * @since 1.0.0
	 * @param int       $customer_id Actual owned or session-bound customer.
	 * @param TQH_Actor $actor Trusted enclosing identity.
	 * @param string    $key Stable command identity.
	 * @return array|WP_Error Queued reference or a current-ownership/proof error.
	 */
	public static function tqh_issue( int $customer_id, TQH_Actor $actor, string $key ): array|WP_Error {
		return self::$tqh_plugin->tqh_commands()->tqh_execute(
			'access.links.issue',
			array(
				'customer_id' => $customer_id,
				'nonce'       => $key,
			),
			$actor,
			$key
		);
	}

	/**
	 * Issues a fifteen-minute claim after actual ownership, proof and rate checks.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact customer_id and operation nonce.
	 * @param TQH_Actor        $actor Real owner or verified enclosing guest session.
	 * @return array Public queued reference without token or recipient details.
	 */
	public static function tqh_issue_command( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Access::tqh_shape( $payload, array( 'customer_id', 'nonce' ) );
		TQH_Data::tqh_require( is_int( $payload['customer_id'] ) && is_string( $payload['nonce'] ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $payload['nonce'] ) );
		$customer = TQH_Access::tqh_customer( $unit, $payload['customer_id'], $actor );
		if ( ! self::tqh_verified( $customer ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_access_verify', TQH_Guarded_Messages::tqh_get( 'Verify your current contact details before requesting an account link.', 'torqueharbor' ) );
		}
		$now    = gmdate( 'Y-m-d H:i:s' );
		$recent = $unit->tqh_find_records(
			'access_link',
			array(
				'customer_id' => $customer['id'],
				'start_after' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			),
			1
		);
		$hourly = $unit->tqh_count_records(
			'access_link',
			array(
				'customer_id' => $customer['id'],
				'start_after' => gmdate( 'Y-m-d H:i:s', time() - 3600 ),
			)
		);
		if ( array() !== $recent || 5 <= $hourly ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_access_rate', TQH_Guarded_Messages::tqh_get( 'Wait before requesting another account link.', 'torqueharbor' ), array( 'status' => 429 ) );
		}
		$pending = $unit->tqh_find_records(
			'access_link',
			array(
				'customer_id' => $customer['id'],
				'status'      => 'pending',
				'end_after'   => $now,
			),
			100
		);
		foreach ( $pending as $old ) {
			$unit->tqh_save_record(
				'access_link',
				array(
					'id'     => $old['id'],
					'status' => 'revoked',
				),
				$old['revision']
			);
		}
		$data               = array(
			'actor_digest'      => $actor->tqh_identity(),
			'nonce'             => $payload['nonce'],
			'contact_digest'    => self::tqh_contact_digest( $customer ),
			'original_owner_id' => $customer['owner_id'],
		);
		$data['token_hash'] = hash( 'sha256', self::tqh_token( $data, $customer['id'] ) );
		$link               = $unit->tqh_save_record(
			'access_link',
			array(
				'customer_id' => $customer['id'],
				'owner_id'    => $customer['owner_id'],
				'code'        => 'claim_customer',
				'label'       => TQH_Guarded_Messages::tqh_get( 'Customer account claim', 'torqueharbor' ),
				'status'      => 'pending',
				'start_at'    => $now,
				'end_at'      => gmdate( 'Y-m-d H:i:s', time() + 900 ),
				'data'        => $data,
			)
		);
		$unit->tqh_enqueue(
			'access.account_link',
			array(
				'customer_id' => $customer['id'],
				'link_id'     => $link['id'],
			),
			'access-account-link:' . $link['id']
		);
		return array(
			'status'     => 'queued',
			'link_id'    => $link['id'],
			'expires_at' => $link['end_at'],
		);
	}

	/**
	 * Consumes a claim exactly once into the actual authenticated account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded writable unit.
	 * @param array            $payload Exact id and entered token.
	 * @param TQH_Actor        $actor Actual authenticated account, not a selected user ID.
	 * @return array Committed identity link, without secrets or password data.
	 */
	public static function tqh_consume( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Access::tqh_shape( $payload, array( 'id', 'token' ) );
		TQH_Data::tqh_require( 0 < $actor->tqh_user_id() && 'user' === $actor->tqh_kind() && is_int( $payload['id'] ) && 0 < $payload['id'] && is_string( $payload['token'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['token'] ) );
		$link     = $unit->tqh_get_record( 'access_link', $payload['id'] );
		$customer = null === $link ? null : $unit->tqh_get_record( 'customer', $link['customer_id'] );
		if ( null === $link || null === $customer || 0 !== $link['archived'] || 'pending' !== $link['status'] || 'claim_customer' !== $link['code'] || $link['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ! self::tqh_verified( $customer ) || ! hash_equals( $link['data']['contact_digest'], self::tqh_contact_digest( $customer ) ) || ! hash_equals( $link['data']['token_hash'], hash( 'sha256', $payload['token'] ) ) || $customer['owner_id'] !== $link['data']['original_owner_id'] || ( 0 !== $customer['owner_id'] && $actor->tqh_user_id() !== $customer['owner_id'] ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_access_link', TQH_Guarded_Messages::tqh_get( 'This account link is invalid, expired or already used.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$data = $customer['data'];
		unset( $data['intake_fingerprint'] );
		$saved = $unit->tqh_save_record(
			'customer',
			array(
				'id'       => $customer['id'],
				'owner_id' => $actor->tqh_user_id(),
				'data'     => $data,
			),
			$customer['revision']
		);
		$unit->tqh_enqueue(
			'customer.changed',
			array(
				'customer_id' => $saved['id'],
				'revision'    => $saved['revision'],
			),
			'customer:' . $saved['id'] . ':' . $saved['revision']
		);
		$proof = array(
			'claimed_by'     => $actor->tqh_user_id(),
			'claimed_at'     => gmdate( 'Y-m-d H:i:s' ),
			'contact_digest' => $link['data']['contact_digest'],
			'token_hash'     => $link['data']['token_hash'],
		);
		$unit->tqh_save_record(
			'access_link',
			array(
				'id'       => $link['id'],
				'owner_id' => $actor->tqh_user_id(),
				'status'   => 'used',
				'data'     => $proof,
			),
			$link['revision']
		);
		return array(
			'status'      => 'linked',
			'customer_id' => $customer['id'],
			'owner_id'    => $actor->tqh_user_id(),
		);
	}

	/**
	 * Registers the actual after-commit email resolver without sending during setup.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_notification(): void {
		if ( function_exists( 'tqh_notifications_register_event' ) ) {
			tqh_notifications_register_event( 'access.account_link', array( __CLASS__, 'tqh_resolve' ) );
		}
	}

	/**
	 * Resolves only a still-pending link for unchanged currently verified contact.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read-only notification snapshot.
	 * @param array            $payload Exact actual link/customer identities.
	 * @return array Actual ready message or suppressed disposition; no transport call.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload ): array {
		TQH_Access::tqh_shape( $payload, array( 'customer_id', 'link_id' ) );
		TQH_Data::tqh_require( is_int( $payload['customer_id'] ) && is_int( $payload['link_id'] ) );
		$link     = $unit->tqh_get_record( 'access_link', $payload['link_id'] );
		$customer = $unit->tqh_get_record( 'customer', $payload['customer_id'] );
		if ( null === $link || null === $customer || $link['customer_id'] !== $customer['id'] || 0 !== $link['archived'] || 'pending' !== $link['status'] || $link['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ! self::tqh_verified( $customer ) || $customer['owner_id'] !== $link['data']['original_owner_id'] || ! hash_equals( $link['data']['contact_digest'], self::tqh_contact_digest( $customer ) ) ) {
			return array(
				'outcome' => 'suppressed',
				'reason'  => 'account_link_inactive',
			);
		}
		$token = self::tqh_token( $link['data'], $customer['id'] );
		TQH_Data::tqh_require( hash_equals( $link['data']['token_hash'], hash( 'sha256', $token ) ) );
		$url = self::$tqh_base . '?action=tqh_account_claim&link_id=' . $link['id'] . '&token=' . $token;
		/* translators: 1: Exact local claim URL, 2: Expiry time in UTC. */
		$text = TQH_Guarded_Messages::tqh_get( 'To connect your customer profile to your signed-in account, open %1$s. This link expires at %2$s UTC and can be used once. It does not reset your password. If you did not request it, ignore this message.', 'torqueharbor' );
		return array(
			'outcome'         => 'ready',
			'current_version' => $link['id'] . ':' . $link['revision'] . ':' . $customer['revision'],
			'message'         => array(
				'to'          => $customer['data']['email'],
				'subject'     => TQH_Guarded_Messages::tqh_get( 'Connect your customer profile', 'torqueharbor' ),
				'text'        => sprintf( $text, $url, $link['end_at'] ),
				'attachments' => array(),
			),
		);
	}

	/**
	 * Reads only an exact hexadecimal token through the native filter boundary.
	 *
	 * @since 1.0.0
	 * @param mixed $value Native scalar token.
	 * @return string Valid secret token or empty refusal.
	 */
	public static function tqh_filter_token( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $value ) ? $value : '';
	}

	/**
	 * Validates a native retry key without depending on an admin module.
	 *
	 * @since 1.0.0
	 * @param mixed $value Native scalar operation identity.
	 * @return string Exact bounded key or empty refusal.
	 */
	public static function tqh_filter_key( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $value ) ? $value : '';
	}

	/**
	 * Presents confirmation on GET and consumes only a nonce-protected account POST.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_page(): void {
		$posted = null !== filter_input( INPUT_POST, 'tqh_claim_complete', FILTER_VALIDATE_INT );
		$source = $posted ? INPUT_POST : INPUT_GET;
		$id     = filter_input( $source, 'link_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$token  = filter_input( $source, 'token', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_filter_token' ) ) );
		if ( ! is_int( $id ) || ! is_string( $token ) || '' === $token ) {
			wp_die( esc_html__( 'This account link is invalid or incomplete.', 'torqueharbor' ), '', array( 'response' => 400 ) );
		}
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		$url = add_query_arg(
			array(
				'action'  => 'tqh_account_claim',
				'link_id' => $id,
				'token'   => $token,
			),
			self::$tqh_base
		);
		if ( ! is_user_logged_in() ) {
			wp_die( '<p>' . esc_html__( 'Sign in before connecting this customer profile. This link does not choose an account by email.', 'torqueharbor' ) . '</p><p><a href="' . esc_url( wp_login_url( $url ) ) . '">' . esc_html__( 'Sign in', 'torqueharbor' ) . '</a></p>', esc_html__( 'Connect your customer profile', 'torqueharbor' ), array( 'response' => 200 ) );
		}
		if ( $posted ) {
			check_admin_referer( 'tqh_account_claim', 'tqh_claim_nonce' );
			$key = filter_input( INPUT_POST, 'tqh_claim_key', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_filter_key' ) ) );
			if ( ! is_string( $key ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) ) {
				wp_die( esc_html__( 'Reload this account confirmation before continuing.', 'torqueharbor' ) );
			}
			$actor  = TQH_Actor::tqh_current_user();
			$result = self::$tqh_plugin->tqh_commands()->tqh_execute(
				'access.links.consume',
				array(
					'id'    => $id,
					'token' => $token,
				),
				$actor,
				$key
			);
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ) );
			}
			$current = self::$tqh_plugin->tqh_records()->tqh_get_record( 'customer', $result['customer_id'] );
			if ( ! is_array( $current ) || 0 !== $current['archived'] || 'active' !== $current['status'] || $actor->tqh_user_id() !== $current['owner_id'] ) {
				wp_die( esc_html__( 'This customer profile is no longer linked to your account.', 'torqueharbor' ) );
			}
			// The sole WordPress capability operation occurs after the guarded commit.
			$user = get_userdata( $actor->tqh_user_id() );
			if ( false === $user ) {
				wp_die( esc_html__( 'The profile was linked, but its WordPress account is unavailable. Contact support before retrying.', 'torqueharbor' ) );
			}
			$user->add_cap( 'tqh_view_own' );
			clean_user_cache( $actor->tqh_user_id() );
			$confirmed = get_userdata( $actor->tqh_user_id() );
			if ( false === $confirmed || true !== ( $confirmed->caps['tqh_view_own'] ?? false ) ) {
				wp_die( esc_html__( 'The profile was linked, but account permission could not be confirmed. Keep this request reference and contact support.', 'torqueharbor' ) );
			}
			wp_die( esc_html__( 'Your customer profile is linked. Return to the customer portal to view your records.', 'torqueharbor' ), esc_html__( 'Account connected', 'torqueharbor' ), array( 'response' => 200 ) );
		}
		ob_start();
		echo '<p>' . esc_html__( 'Confirm that this signed-in account should own the customer profile from the verified link. A profile already owned by another account cannot be transferred here.', 'torqueharbor' ) . '</p><form method="post" action="' . esc_url( self::$tqh_base ) . '">';
		wp_nonce_field( 'tqh_account_claim', 'tqh_claim_nonce' );
		foreach ( array(
			'action'             => 'tqh_account_claim',
			'link_id'            => (string) $id,
			'token'              => $token,
			'tqh_claim_key'      => wp_generate_uuid4(),
			'tqh_claim_complete' => '1',
		) as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<p><button type="submit">' . esc_html__( 'Connect this profile to my account', 'torqueharbor' ) . '</button></p></form>';
		$html = ob_get_clean();
		wp_die(
			wp_kses(
				$html,
				array(
					'p'      => array(),
					'form'   => array(
						'method' => true,
						'action' => true,
					),
					'input'  => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
						'id'    => true,
					),
					'button' => array( 'type' => true ),
				)
			),
			esc_html__( 'Connect your customer profile', 'torqueharbor' ),
			array( 'response' => 200 )
		);
	}
}
