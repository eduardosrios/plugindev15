<?php
/**
 * Current location policy and signed travel-charge boundary.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Separates external address lookup from authoritative guarded quote decisions.
 *
 * @since 1.0.0
 */
final class TQH_Maps {
	/**
	 * Installation secret resolved only outside guarded units.
	 *
	 * @var string
	 */
	private static $tqh_key = '';
	/**
	 * Current request's setup snapshot, resolved outside guarded units.
	 *
	 * @var array|null
	 */
	private static $tqh_configuration = null;

	/**
	 * Actual initialized plugin for owned settings commands.
	 *
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers fixed lifecycle handlers without loading a provider script.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Current initialized plugin.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'init', array( __CLASS__, 'tqh_initialize' ), 5 );
	}

	/**
	 * Resolves the signing secret and registers settings outside transactions.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_initialize(): void {
		self::$tqh_key = hash_hmac( 'sha256', 'torqueharbor:maps:quote:v1', wp_salt( 'auth' ) );
		tqh_maps_register_settings();
		self::tqh_refresh_configuration();
	}

	/**
	 * Captures current enablement and revision without retaining credential values.
	 *
	 * @since 1.0.0
	 * @return array Current request's factual readiness and option revision.
	 */
	public static function tqh_refresh_configuration(): array {
		$config                  = tqh_admin_get_service_config( 'google_maps' );
		self::$tqh_configuration = array(
			'state'    => ! $config instanceof WP_Error && ! empty( $config['enabled'] ) && ! tqh_maps_validate_config( $config ) instanceof WP_Error && ! tqh_maps_status( $config )['missing'] ? 'ready' : 'manual',
			'revision' => ! $config instanceof WP_Error && is_int( $config['_revision'] ?? null ) ? $config['_revision'] : 0,
		);
		return self::$tqh_configuration;
	}

	/**
	 * Reads only the already resolved setup snapshot inside a quote unit.
	 *
	 * @since 1.0.0
	 * @return array Current attempt-start readiness and option revision.
	 */
	public static function tqh_configuration_in_unit(): array {
		TQH_Maps_Values::tqh_require( is_array( self::$tqh_configuration ) );
		return self::$tqh_configuration;
	}

	/**
	 * Registers the only owned policy mutation through the existing command bus.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual command registry.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ): void {
		$bus->tqh_register( 'maps.policy.save', array( __CLASS__, 'tqh_save_policy' ), array( __CLASS__, 'tqh_authorize' ) );
	}

	/**
	 * Checks actual catalog management authority before the unit opens.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed save payload.
	 * @param TQH_Actor $actor Actual established actor.
	 * @return true|WP_Error Actual capability decision.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ) {
		return $payload && $actor->tqh_can( 'tqh_manage_catalog' ) ? true : tqh_maps_error( 'access' );
	}

	/**
	 * Saves business-impacting policy with current location and policy revisions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded write unit.
	 * @param array            $payload Exact location_id,location_revision,revision,policy.
	 * @param TQH_Actor        $actor Authorized current manager.
	 * @return array Current persisted policy identity and revision.
	 */
	public static function tqh_save_policy( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Maps_Values::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) && 4 === count( $payload ) && ! array_diff( array( 'location_id', 'location_revision', 'revision', 'policy' ), array_keys( $payload ) ) );
		TQH_Maps_Values::tqh_require( is_int( $payload['location_id'] ) && 0 < $payload['location_id'] && is_int( $payload['location_revision'] ) && is_int( $payload['revision'] ) && 0 <= $payload['revision'] && is_array( $payload['policy'] ) );
		$policy   = TQH_Maps_Values::tqh_policy( $payload['policy'] );
		$location = $unit->tqh_get_record( 'location', $payload['location_id'] );
		TQH_Maps_Values::tqh_require( null !== $location && 0 === $location['archived'] && 'active' === $location['status'] && $payload['location_revision'] === $location['revision'] && ( ! $policy['enabled'] || ! empty( $location['data']['mobile_enabled'] ) ) );
		$prior = $unit->tqh_find_records( 'maps_policy', array( 'code' => 'maps-location-' . $location['id'] ), 2 );
		TQH_Maps_Values::tqh_require( 1 >= count( $prior ) && ( $prior ? $prior[0]['revision'] === $payload['revision'] : 0 === $payload['revision'] ) );
		$values = array(
			'location_id' => $location['id'],
			'code'        => 'maps-location-' . $location['id'],
			'label'       => 'Mobile service area and travel fee',
			'status'      => 'active',
			'data'        => $policy,
		);
		if ( $prior ) {
			$values['id'] = $prior[0]['id'];
		}
		$row = $unit->tqh_save_record( 'maps_policy', $values, $prior ? $payload['revision'] : null );
		return array(
			'id'          => $row['id'],
			'revision'    => $row['revision'],
			'location_id' => $location['id'],
		);
	}

	/**
	 * Validates actual current record identity shared by preparation and consumption.
	 *
	 * @since 1.0.0
	 * @param array $location Actual current location record.
	 * @param array $policy Actual current owned Maps policy record.
	 */
	private static function tqh_records( array $location, array $policy ): void {
		TQH_Maps_Values::tqh_require( 'location' === ( $location['type'] ?? '' ) && is_int( $location['id'] ?? null ) && 0 < $location['id'] && is_int( $location['revision'] ?? null ) && 0 < $location['revision'] && 0 === ( $location['archived'] ?? null ) && 'active' === ( $location['status'] ?? null ) && true === ( $location['data']['mobile_enabled'] ?? null ) );
		TQH_Maps_Values::tqh_require( 'maps_policy' === ( $policy['type'] ?? '' ) && is_int( $policy['id'] ?? null ) && 0 < $policy['id'] && is_int( $policy['revision'] ?? null ) && 0 < $policy['revision'] && 0 === ( $policy['archived'] ?? null ) && 'active' === ( $policy['status'] ?? null ) && ( $policy['location_id'] ?? null ) === $location['id'] && ( $policy['code'] ?? null ) === 'maps-location-' . $location['id'] && is_array( $policy['data'] ?? null ) );
		TQH_Maps_Values::tqh_policy( $policy['data'] );
		TQH_Maps_Values::tqh_require( $policy['data']['enabled'] );
	}

	/**
	 * Obtains real provider facts outside units and signs only derived business facts.
	 *
	 * @since 1.0.0
	 * @param array      $context Actual server-established selection and address context.
	 * @param array      $location Actual current location snapshot.
	 * @param array|null $policy Actual policy snapshot or null when absent.
	 * @param int        $now Current Unix timestamp supplied by trusted controller.
	 * @return array|WP_Error Manual fallback or actual signed travel quote.
	 */
	public static function tqh_prepare( array $context, array $location, ?array $policy, int $now ) {
		self::tqh_refresh_configuration();
		$config = tqh_admin_get_service_config( 'google_maps' );
		if ( $config instanceof WP_Error || empty( $config['enabled'] ) || tqh_maps_validate_config( $config ) instanceof WP_Error || tqh_maps_status( $config )['missing'] || null === $policy || empty( $policy['data']['enabled'] ) ) {
			return array(
				'state' => 'manual',
				'proof' => null,
			);
		}
		try {
			TQH_Maps_Values::tqh_require( 32 <= strlen( self::$tqh_key ) && 0 < $now && PHP_INT_MAX - 300 >= $now && 0 < $config['_revision'] );
			TQH_Maps_Values::tqh_context( $context );
			self::tqh_records( $location, $policy );
			TQH_Maps_Values::tqh_require( $context['currency'] === $policy['data']['currency'] );
			$point = tqh_maps_geocode( $context['manual_address'], $config );
			if ( $point instanceof WP_Error ) {
				return $point;
			}
			TQH_Maps_Values::tqh_require( TQH_Maps_Values::tqh_inside( $policy['data'], $point ) );
			$origin = array(
				'latitude'  => $policy['data']['latitude_e7'] / 10000000,
				'longitude' => $policy['data']['longitude_e7'] / 10000000,
			);
			$first  = tqh_maps_route( $origin, $point, $config );
			if ( $first instanceof WP_Error ) {
				return $first;
			}
			$legs = array( $first['metres'] );
			if ( $policy['data']['round_trip'] ) {
				$second = tqh_maps_route( $point, $origin, $config );
				if ( $second instanceof WP_Error ) {
					return $second;
				}
				$legs[] = $second['metres'];
			}
			$proof              = array(
				'version'           => 1,
				'selection'         => $context['selection'],
				'actor'             => hash( 'sha256', $context['actor'] ),
				'address'           => hash( 'sha256', $context['manual_address'] ),
				'location_id'       => $location['id'],
				'location_revision' => $location['revision'],
				'policy_id'         => $policy['id'],
				'policy_revision'   => $policy['revision'],
				'currency'          => $context['currency'],
				'amount_minor'      => TQH_Maps_Values::tqh_fee( $policy['data'], $legs ),
				'issued_at'         => $now,
				'expires_at'        => $now + 300,
				'config_revision'   => $config['_revision'],
			);
			$proof['signature'] = hash_hmac( 'sha256', TQH_Data::tqh_json( $proof ), self::$tqh_key );
			return array(
				'state' => 'ready',
				'proof' => $proof,
			);
		} catch ( TQH_Domain_Exception $error ) {
			return tqh_maps_error( 'address_or_policy' );
		}
	}

	/**
	 * Checks present provider enablement and revision outside the consuming unit.
	 *
	 * @since 1.0.0
	 * @param array $proof Untrusted submitted proof.
	 * @return bool Whether current setup still matches preparation.
	 */
	public static function tqh_configuration_matches( array $proof ): bool {
		$config = self::tqh_refresh_configuration();
		return 'ready' === $config['state'] && ( $proof['config_revision'] ?? null ) === $config['revision'] && is_string( $proof['signature'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $proof['signature'] );
	}

	/**
	 * Accepts a signed amount only against the actual current guarded domain records.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual consuming quote unit.
	 * @param array            $proof Untrusted submitted signed proof.
	 * @param array            $context Current server-established complete selection context.
	 * @param int              $now Actual current Unix timestamp.
	 * @return array Exact authoritative travel line for the quote owner.
	 */
	public static function tqh_quote_in_unit( TQH_Unit_Of_Work $unit, array $proof, array $context, int $now ): array {
		TQH_Maps_Values::tqh_context( $context );
		TQH_Maps_Values::tqh_require( 14 === count( $proof ) && is_string( $proof['signature'] ?? null ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $proof['signature'] ) && 32 <= strlen( self::$tqh_key ) );
		$signature = $proof['signature'];
		$config    = self::tqh_configuration_in_unit();
		TQH_Maps_Values::tqh_require( 'ready' === $config['state'] && ( $proof['config_revision'] ?? null ) === $config['revision'] );
		unset( $proof['signature'] );
		TQH_Maps_Values::tqh_require( hash_equals( hash_hmac( 'sha256', TQH_Data::tqh_json( $proof ), self::$tqh_key ), $signature ) );
		TQH_Maps_Values::tqh_require( 1 === ( $proof['version'] ?? null ) && ( $proof['selection'] ?? null ) === $context['selection'] && hash( 'sha256', $context['actor'] ) === ( $proof['actor'] ?? null ) && hash( 'sha256', $context['manual_address'] ) === ( $proof['address'] ?? null ) && ( $proof['currency'] ?? null ) === $context['currency'] );
		foreach ( array( 'location_id', 'location_revision', 'policy_id', 'policy_revision', 'issued_at', 'expires_at', 'config_revision' ) as $key ) {
			TQH_Maps_Values::tqh_require( is_int( $proof[ $key ] ?? null ) && 0 < $proof[ $key ] );
		}
		TQH_Maps_Values::tqh_require( 0 < $now && $proof['issued_at'] <= $now && $now < $proof['expires_at'] && 300 === $proof['expires_at'] - $proof['issued_at'] );
		TQH_Money::tqh_integer( $proof['amount_minor'] ?? null );
		$location = $unit->tqh_get_record( 'location', $proof['location_id'] );
		$policy   = $unit->tqh_get_record( 'maps_policy', $proof['policy_id'] );
		TQH_Maps_Values::tqh_require( null !== $location && null !== $policy );
		self::tqh_records( $location, $policy );
		TQH_Maps_Values::tqh_require( $proof['location_revision'] === $location['revision'] && $proof['policy_revision'] === $policy['revision'] && $proof['currency'] === $policy['data']['currency'] );
		return array(
			'id'                   => 'mobile_travel',
			'amount_minor'         => $proof['amount_minor'],
			'currency'             => $proof['currency'],
			'maps_policy_id'       => $policy['id'],
			'maps_policy_revision' => $policy['revision'],
		);
	}

	/**
	 * Returns the actual plugin only to the owned external settings layer.
	 *
	 * @since 1.0.0
	 * @return TQH_Plugin|null Initialized shared services.
	 */
	public static function tqh_plugin(): ?TQH_Plugin {
		return self::$tqh_plugin;
	}
}
