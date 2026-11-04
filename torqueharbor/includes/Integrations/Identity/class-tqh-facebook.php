<?php
/**
 * Explicit Facebook account links and login through existing verified identities.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Never derives WordPress ownership from a provider or browser email address.
 *
 * @since 1.0.0
 */
final class TQH_Facebook {
	/**
	 * Shared initialized services.
	 *
	 * @var TQH_Plugin
	 */
	private static $tqh_plugin;
	/**
	 * Request-local server-verified account, never supplied by a browser.
	 *
	 * @var WP_User|null
	 */
	private static $tqh_auth_user = null;
	/**
	 * One-use request-local authentication secret, never persisted or exposed.
	 *
	 * @var string
	 */
	private static $tqh_auth_nonce = '';
	/**
	 * Domain failure translated outside transactions.
	 *
	 * @var string
	 */
	private static $tqh_failure = 'The Facebook identity or linking request is invalid or expired.';

	/**
	 * Registers fixed native routes and guarded identity commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'init', array( __CLASS__, 'tqh_initialize' ), 5 );
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register' ) );
		foreach ( array( 'admin_post_', 'admin_post_nopriv_' ) as $prefix ) {
			add_action( $prefix . 'tqh_facebook_begin', array( __CLASS__, 'tqh_begin_route' ) );
			add_action( $prefix . 'tqh_facebook_callback', array( __CLASS__, 'tqh_callback_route' ) );
		}
		add_action( 'admin_post_tqh_facebook_unlink', array( __CLASS__, 'tqh_unlink_route' ) );
		add_action( 'tqh_notifications_retention', array( __CLASS__, 'tqh_cleanup' ) );
	}

	/**
	 * Prepares human failure text before guarded operations.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_initialize(): void {
		self::$tqh_failure = __( 'The Facebook identity or linking request is invalid or expired.', 'torqueharbor' );
	}

	/**
	 * Raises a typed plain error at the shared non-output boundary.
	 *
	 * @since 1.0.0
	 * @param bool $valid Required current invariant.
	 */
	private static function tqh_require( bool $valid ): void {
		if ( ! $valid ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_facebook_identity', self::$tqh_failure );
		}
	}

	/**
	 * Registers exact begin/complete/unlink/retention operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual guarded dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array( 'begin', 'complete', 'unlink', 'retain' ) as $operation ) {
			$bus->tqh_register( 'identity.facebook.' . $operation, array( __CLASS__, 'tqh_' . $operation ), array( __CLASS__, 'tqh_authorize' ) );
		}
	}

	/**
	 * Allows only established actor kinds; each handler verifies its exact purpose.
	 *
	 * @since 1.0.0
	 * @param array     $payload Current typed operation.
	 * @param TQH_Actor $actor Established caller, never a request boolean.
	 * @return true|WP_Error Preliminary access result.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ) {
		return $payload && in_array( $actor->tqh_kind(), array( 'user', 'public', 'provider', 'system' ), true ) ? true : tqh_d18_error( 'identity_access' );
	}

	/**
	 * Stores only a hashed, expiring browser/session-bound explicit OAuth intent.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload mode, state_hash and session_hash prepared by native route.
	 * @param TQH_Actor        $actor Actual current account or unprivileged login visitor.
	 * @return array Safe intent identity.
	 */
	public static function tqh_begin( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( in_array( $payload['mode'] ?? null, array( 'login', 'link' ), true ) && is_string( $payload['state_hash'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $payload['state_hash'] ) && is_string( $payload['session_hash'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $payload['session_hash'] ) && in_array( $actor->tqh_kind(), array( 'user', 'public' ), true ) );
		self::tqh_require( 'link' !== $payload['mode'] || ( 'user' === $actor->tqh_kind() && 0 < $actor->tqh_user_id() ) );
		$row = $unit->tqh_save_record(
			'identity_intent',
			array(
				'owner_id' => 'link' === $payload['mode'] ? $actor->tqh_user_id() : 0,
				'code'     => $payload['state_hash'],
				'status'   => 'pending',
				'label'    => 'Explicit Facebook access request',
				'start_at' => gmdate( 'Y-m-d H:i:s' ),
				'end_at'   => gmdate( 'Y-m-d H:i:s', time() + 600 ),
				'data'     => array(
					'mode'         => $payload['mode'],
					'session_hash' => $payload['session_hash'],
				),
			)
		);
		return array( 'intent_id' => $row['id'] );
	}

	/**
	 * Resolves an authenticated subject once, without email matching or user creation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current identities and intent.
	 * @param array            $payload Server-verified subject digest and browser/session binding.
	 * @param TQH_Actor        $actor Actual server-verified Facebook provider actor.
	 * @return array Linked existing WordPress owner and mode.
	 */
	public static function tqh_complete( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$context = $actor->tqh_context();
		self::tqh_require( is_int( $payload['verified_until'] ?? null ) && $payload['verified_until'] > time() );
		self::tqh_require( 'provider' === $actor->tqh_kind() && 'facebook' === ( $context['provider'] ?? '' ) && ( $context['reference'] ?? null ) === ( $payload['subject_code'] ?? null ) && is_string( $payload['subject_code'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $payload['subject_code'] ) );
		$intent = $unit->tqh_get_record( 'identity_intent', $payload['intent_id'] );
		self::tqh_require( null !== $intent && 'pending' === $intent['status'] && $intent['end_at'] > gmdate( 'Y-m-d H:i:s' ) && hash_equals( $intent['code'], $payload['state_hash'] ) && hash_equals( $intent['data']['session_hash'], $payload['session_hash'] ) );
		$links    = $unit->tqh_find_records( 'external_identity', array( 'code' => $payload['subject_code'] ), 1 );
		$link     = $links[0] ?? null;
		$owner_id = null !== $link && 0 === $link['archived'] && 'active' === $link['status'] ? $link['owner_id'] : 0;
		if ( 'link' === $intent['data']['mode'] ) {
			self::tqh_require( 0 < $intent['owner_id'] && $intent['owner_id'] === $payload['current_user_id'] && ( 0 === $owner_id || $owner_id === $intent['owner_id'] ) );
			$values = array(
				'owner_id' => $intent['owner_id'],
				'code'     => $payload['subject_code'],
				'status'   => 'active',
				'archived' => 0,
				'label'    => 'Explicit Facebook account link',
				'data'     => array(
					'provider' => 'facebook',
					'app_id'   => $payload['app_id'],
				),
			);
			if ( null !== $link ) {
				$values['id'] = $link['id'];
			}
			$unit->tqh_save_record( 'external_identity', $values, $link['revision'] ?? null );
			$owner_id = $intent['owner_id'];
		} else {
			self::tqh_require( 0 < $owner_id );
		}
		$unit->tqh_save_record(
			'identity_intent',
			array(
				'id'     => $intent['id'],
				'status' => 'completed',
			),
			$intent['revision']
		);
		return array(
			'owner_id' => $owner_id,
			'mode'     => $intent['data']['mode'],
		);
	}

	/**
	 * Revokes only the actual current account's exact link revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Exact link ID and revision.
	 * @param TQH_Actor        $actor Actual signed-in account.
	 * @return array Safe revoked identity.
	 */
	public static function tqh_unlink( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'user' === $actor->tqh_kind() && 0 < $actor->tqh_user_id() && is_int( $payload['id'] ?? null ) && is_int( $payload['revision'] ?? null ) );
		$row = $unit->tqh_get_record( 'external_identity', $payload['id'] );
		self::tqh_require( null !== $row && $row['owner_id'] === $actor->tqh_user_id() && 'facebook' === ( $row['data']['provider'] ?? '' ) && $payload['revision'] === $row['revision'] );
		$row = $unit->tqh_save_record(
			'external_identity',
			array(
				'id'       => $row['id'],
				'archived' => 1,
				'status'   => 'unlinked',
			),
			$row['revision']
		);
		return array(
			'id'       => $row['id'],
			'revision' => $row['revision'],
		);
	}

	/**
	 * Removes expired temporary intents in bounded indexed batches.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Fixed cleanup marker.
	 * @param TQH_Actor        $actor Installation retention identity.
	 * @return array Number retired; the daily fallback continues subsequent batches.
	 */
	public static function tqh_retain( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		self::tqh_require( 'system' === $actor->tqh_kind() && 'identity_retention' === ( $actor->tqh_context()['purpose'] ?? '' ) && true === ( $payload['cleanup'] ?? false ) );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$rows    = $unit->tqh_find_records(
			'identity_intent',
			array(
				'start_before' => $now,
				'order_by'     => 'end_at',
				'order'        => 'ASC',
			),
			100
		);
		$retired = 0;
		foreach ( $rows as $row ) {
			if ( null !== $row['end_at'] && $row['end_at'] <= $now ) {
				$unit->tqh_delete_record( 'identity_intent', $row['id'], $row['revision'] );
				++$retired;
			}
		}
		return array( 'retired' => $retired );
	}

	/**
	 * Runs actual bounded intent retention outside delivery or provider verification.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_cleanup(): void {
		self::$tqh_plugin->tqh_commands()->tqh_execute( 'identity.facebook.retain', array( 'cleanup' => true ), TQH_Actor::tqh_system( 'identity_retention' ), wp_generate_uuid4() );
	}

	/**
	 * Begins an explicit native OAuth redirect only after current configuration/intent checks.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_begin_route(): void {
		$mode   = filter_input( INPUT_GET, 'mode', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^(login|link)$/D' ) ) );
		$config = tqh_d18_config( 'facebook' );
		if ( is_wp_error( $config ) || ! is_string( $mode ) || ( 'link' === $mode && ! is_user_logged_in() ) ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		if ( 'link' === $mode ) {
			check_admin_referer( 'tqh_facebook_link' );
		}
		$state   = bin2hex( random_bytes( 32 ) );
		$session = 'link' === $mode ? hash( 'sha256', wp_get_session_token() ) : hash( 'sha256', $state );
		$intent  = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'identity.facebook.begin',
			array(
				'mode'         => $mode,
				'state_hash'   => hash( 'sha256', $state ),
				'session_hash' => $session,
			),
			'link' === $mode ? TQH_Actor::tqh_current_user() : TQH_Actor::tqh_public(),
			wp_generate_uuid4()
		);
		if ( is_wp_error( $intent ) || ! setcookie(
			'tqh_facebook_state',
			$state . '.' . $intent['intent_id'],
			array(
				'expires'  => time() + 600,
				'path'     => (string) wp_parse_url( admin_url( 'admin-post.php' ), PHP_URL_PATH ),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		) ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		$url = 'https://www.facebook.com/' . $config['api_version'] . '/dialog/oauth?' . http_build_query(
			array(
				'client_id'     => $config['app_id'],
				'redirect_uri'  => tqh_identity_facebook_callback_url(),
				'state'         => $state,
				'response_type' => 'code',
				'scope'         => 'public_profile',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'tqh_redirect_hosts' ) );
		wp_safe_redirect( $url );
		remove_filter( 'allowed_redirect_hosts', array( __CLASS__, 'tqh_redirect_hosts' ) );
		exit;
	}

	/**
	 * Validates the native OAuth callback and signs in only a previously linked account.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_callback_route(): void {
		$state  = filter_input( INPUT_GET, 'state', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[a-f0-9]{64}$/D' ) ) );
		$cookie = filter_input( INPUT_COOKIE, 'tqh_facebook_state', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[a-f0-9]{64}\.[1-9][0-9]{0,18}$/D' ) ) );
		$code   = filter_input( INPUT_GET, 'code', FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[\x21-\x7e]{1,4096}$/D' ) ) );
		if ( ! is_string( $state ) || ! is_string( $cookie ) || ! is_string( $code ) || ! hash_equals( explode( '.', $cookie )[0], $state ) ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		setcookie(
			'tqh_facebook_state',
			'',
			array(
				'expires'  => time() - 3600,
				'path'     => (string) wp_parse_url( admin_url( 'admin-post.php' ), PHP_URL_PATH ),
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
		$intent_id = (int) explode( '.', $cookie )[1];
		$intent    = self::$tqh_plugin->tqh_records()->tqh_get_record( 'identity_intent', $intent_id );
		if ( is_wp_error( $intent ) || null === $intent || 'pending' !== $intent['status'] || $intent['end_at'] <= gmdate( 'Y-m-d H:i:s' ) || ! hash_equals( $intent['code'], hash( 'sha256', $state ) ) || ( 'link' === $intent['data']['mode'] && ( get_current_user_id() !== $intent['owner_id'] || ! hash_equals( $intent['data']['session_hash'], hash( 'sha256', wp_get_session_token() ) ) ) ) ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		$config  = tqh_d18_config( 'facebook' );
		$subject = is_wp_error( $config ) ? $config : tqh_identity_facebook_verify( $config, $code );
		if ( is_wp_error( $subject ) ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'identity.facebook.complete',
			array(
				'intent_id'       => $intent_id,
				'state_hash'      => hash( 'sha256', $state ),
				'session_hash'    => 'link' === $intent['data']['mode'] ? hash( 'sha256', wp_get_session_token() ) : hash( 'sha256', $state ),
				'current_user_id' => get_current_user_id(),
				'subject_code'    => $subject['code'],
				'app_id'          => $config['app_id'],
				'verified_until'  => $subject['verified_until'],
			),
			TQH_Actor::tqh_provider( 'facebook', $subject['code'] ),
			hash( 'sha256', 'facebook-complete|' . $state )
		);
		$user   = ! is_wp_error( $result ) ? get_user_by( 'id', $result['owner_id'] ) : false;
		if ( false === $user ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		if ( 'login' === $result['mode'] ) {
			$user = self::tqh_signin( $user );
			if ( is_wp_error( $user ) ) {
				wp_die( esc_html( self::$tqh_failure ) );
			}
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * Processes actual nonce-checked current-owner unlink forms.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_unlink_route(): void {
		check_admin_referer( 'tqh_facebook_unlink' );
		$id       = filter_input( INPUT_POST, 'id', FILTER_VALIDATE_INT );
		$revision = filter_input( INPUT_POST, 'revision', FILTER_VALIDATE_INT );
		$result   = self::$tqh_plugin->tqh_commands()->tqh_execute(
			'identity.facebook.unlink',
			array(
				'id'       => $id,
				'revision' => $revision,
			),
			TQH_Actor::tqh_current_user(),
			wp_generate_uuid4()
		);
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( self::$tqh_failure ) );
		}
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * Allows only the fixed official authorization host for this one native redirect.
	 *
	 * @since 1.0.0
	 * @param array $hosts Existing WordPress-approved hosts.
	 * @return array Existing hosts plus the fixed official login host.
	 */
	public static function tqh_redirect_hosts( array $hosts ): array {
		$hosts[] = 'www.facebook.com';
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * Uses native sign-on so WordPress owns authentication filters, cookies and login hooks.
	 *
	 * @since 1.0.0
	 * @param WP_User $user Actual existing owner resolved from the verified provider link.
	 * @return WP_User|WP_Error Native sign-on result.
	 */
	public static function tqh_signin( WP_User $user ) {
		self::$tqh_auth_user  = $user;
		self::$tqh_auth_nonce = bin2hex( random_bytes( 32 ) );
		add_filter( 'authenticate', array( __CLASS__, 'tqh_authenticate' ), 30, 3 );
		try {
			return wp_signon(
				array(
					'user_login'    => $user->user_login,
					'user_password' => self::$tqh_auth_nonce,
					'remember'      => false,
				),
				is_ssl()
			);
		} finally {
			remove_filter( 'authenticate', array( __CLASS__, 'tqh_authenticate' ), 30 );
			self::$tqh_auth_user  = null;
			self::$tqh_auth_nonce = '';
		}
	}

	/**
	 * Replaces only a core password mismatch for this one server-verified OAuth sign-on.
	 *
	 * Core checks wp_authenticate_user before its password comparison. Other failures
	 * remain failures, and later authenticate filters can still deny the account.
	 *
	 * @since 1.0.0
	 * @param WP_User|WP_Error|null $user Current native authentication decision.
	 * @param string                $username Exact actual account login.
	 * @param string                $password Request-local one-use secret.
	 * @return WP_User|WP_Error|null Existing decision or the verified exact account.
	 */
	public static function tqh_authenticate( $user, string $username, string $password ) {
		$verified = self::$tqh_auth_user;
		if ( ! $verified instanceof WP_User || '' === self::$tqh_auth_nonce || $username !== $verified->user_login || ! hash_equals( self::$tqh_auth_nonce, $password ) ) {
			return $user;
		}
		self::$tqh_auth_nonce = '';
		if ( is_wp_error( $user ) && array( 'incorrect_password' ) !== $user->get_error_codes() ) {
			return $user;
		}
		if ( $user instanceof WP_User && $user->ID !== $verified->ID ) {
			return tqh_d18_error( 'facebook_authentication' );
		}
		return $verified;
	}
}
