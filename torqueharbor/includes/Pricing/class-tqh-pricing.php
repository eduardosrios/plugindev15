<?php
/**
 * Authoritative pricing entry points shared with financial adapters.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Supplies server-side pricing contracts.
 *
 * @since 1.0.0
 */
final class TQH_Pricing {
	/**
	 * Initialized shared services, available on admin and public requests.
	 *
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;

	/**
	 * Retains initialized services outside guarded units.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Shared initialized services.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
	}

	/**
	 * Resolves only canonical uppercase codes with numeric ISO minor units.
	 *
	 * This factual lookup does not assert that a payment provider accepts the
	 * currency. It performs no database access, network access or output.
	 *
	 * @since 1.0.0
	 * @param string $code Canonical uppercase ISO 4217 code.
	 * @return int|WP_Error Currency exponent or explicit unsupported-code error.
	 */
	public static function tqh_currency_exponent( string $code ): int|WP_Error {
		return TQH_Currencies::tqh_exponent( $code );
	}

	/**
	 * Resolves a currency inside guarded code without constructing core errors.
	 *
	 * @since 1.0.0
	 * @param string $code Canonical uppercase ISO 4217 code.
	 * @return int|null Numeric exponent or explicit unsupported-code sentinel.
	 */
	public static function tqh_known_currency_exponent( string $code ): ?int {
		return TQH_Currencies::tqh_known_exponent( $code );
	}

	/**
	 * Installs one trusted internal read-only availability evaluator at bootstrap.
	 *
	 * @since 1.0.0
	 * @param callable $checker Evaluator receiving unit, canonical request and actor.
	 * @return void
	 */
	public static function tqh_register_availability_checker( callable $checker ): void {
		TQH_Quote_Availability::tqh_register( $checker );
	}

	/**
	 * Previews server-priced choices in one consistent read-only snapshot.
	 *
	 * This does not issue a persistent quote, hold stock or allocate resources.
	 * It accepts typed selection values only, never prices or actor identity.
	 *
	 * @since 1.0.0
	 * @param array     $selection Strict customer choices.
	 * @param TQH_Actor $actor Actual trusted selecting actor.
	 * @return array|WP_Error Customer-safe pricing and eligibility, or safe rejection.
	 */
	public static function tqh_quote( array $selection, TQH_Actor $actor ): array|WP_Error {
		if ( null === self::$tqh_plugin ) {
			return new WP_Error( 'tqh_pricing_unavailable', TQH_Guarded_Messages::tqh_get( 'Pricing is unavailable.', 'torqueharbor' ) );
		}
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $selection, $actor, $now ): array {
				$result = self::tqh_quote_in_unit( $unit, $selection, $actor, $now );
				$data   = $result['snapshot'];
				return array(
					'selection'        => $data['selection'],
					'duration_seconds' => $data['effective_duration_seconds'],
					'end_at'           => $data['effective_end_at'],
					'pricing'          => $data['pricing'],
					'agreement'        => $data['agreement'],
					'availability'     => array(
						'state'  => $data['availability']['state'],
						'reason' => $data['availability']['reason'],
					),
				);
			}
		);
	}

	/**
	 * Reuses the caller's unit without opening another read connection or guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work  $unit Existing consistent unit.
	 * @param array             $selection Strict customer choices.
	 * @param TQH_Actor         $actor Actual trusted selecting actor.
	 * @param DateTimeImmutable $now Server UTC calculation instant.
	 * @return array Internal snapshot and domain records; never serialize directly.
	 */
	public static function tqh_quote_in_unit( TQH_Unit_Of_Work $unit, array $selection, TQH_Actor $actor, DateTimeImmutable $now ): array {
		return TQH_Quotes::tqh_evaluate( $unit, $selection, $actor, $now );
	}
}
