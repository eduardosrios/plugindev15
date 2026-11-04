<?php
/**
 * Prepared locale-specific messages with callback-free guarded lookup.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prepares translations outside units and serves only cached established messages inside.
 *
 * @since 1.0.0
 */
final class TQH_Guarded_Messages {
	/**
	 * In-process maps keyed by prepared WordPress locale.
	 *
	 * @since 1.0.0
	 * @var array<string,array<string,string>>
	 */
	private static $tqh_locales = array();
	/**
	 * Current prepared locale's plain translated strings.
	 *
	 * @since 1.0.0
	 * @var array<string,string>
	 */
	private static $tqh_messages = array();

	/**
	 * Reads cached translation without invoking any WordPress API or callback.
	 *
	 * @since 1.0.0
	 * @param string $literal Exact extraction-compatible English literal.
	 * @param string $domain Optional. Actual supported domain. Default torqueharbor.
	 * @return string Prepared translation or exact literal-English fallback.
	 */
	public static function tqh_get( string $literal, string $domain = 'torqueharbor' ): string {
		return 'torqueharbor' === $domain ? ( self::$tqh_messages[ $literal ] ?? $literal ) : $literal;
	}

	/**
	 * Prepares the explicit build catalog once per current locale outside transactions.
	 *
	 * The parent invokes this at init and before command authorization/guard entry.
	 * An early call never loads translations. Locale switches require another
	 * outside-unit prime before guarded work uses that locale's translated text.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_prime(): void {
		if ( ! did_action( 'init' ) ) {
			return; }
		$locale = determine_locale();
		if ( ! is_string( $locale ) || '' === $locale || 100 < strlen( $locale ) ) {
			self::$tqh_messages = array();
			return;
		}
		if ( ! isset( self::$tqh_locales[ $locale ] ) ) {
			$prepared = array();
			foreach ( tqh_guarded_message_catalog() as $literal => $translated ) {
				$prepared[ $literal ] = is_string( $translated ) ? $translated : $literal;
			}
			self::$tqh_locales[ $locale ] = $prepared;
		}
		self::$tqh_messages = self::$tqh_locales[ $locale ];
	}
}
