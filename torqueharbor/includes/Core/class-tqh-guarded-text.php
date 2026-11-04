<?php
/**
 * Callback-free bounded plain-text and email checks for guarded domain operations.
 *
 * Adapted from WordPress formatting.php default algorithms, WordPress contributors,
 * copyright WordPress contributors, licensed GPL-2.0-or-later.
 * See https://wordpress.org/about/license/ and wp-includes/formatting.php.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes established strings without running extensible sanitization callbacks.
 *
 * @since 1.0.0
 */
final class TQH_Guarded_Text {
	/**
	 * Normalizes at most one MiB of valid UTF-8 while preserving caller validation.
	 *
	 * This is storage normalization, not output-context escaping. Required fields
	 * and smaller domain limits must still be checked by the actual caller.
	 *
	 * @since 1.0.0
	 * @param string $value Already unslashed, shape-validated text.
	 * @param bool   $multiline Optional. Preserve internal newlines and tabs. Default false.
	 * @return string Plain text, or empty for invalid UTF-8/oversized input.
	 */
	public static function tqh_plain( string $value, bool $multiline = false ): string {
		if ( 1048576 < strlen( $value ) || 1 !== preg_match( '//u', $value ) ) {
			return '';
		}
		if ( str_contains( $value, '<' ) ) {
			$value = preg_replace_callback(
				'%<[^>]*?((?=<)|>|$)%',
				static function ( array $matches ): string {
					return str_contains( $matches[0], '>' ) ? $matches[0] : self::tqh_fragment( $matches[0] );
				},
				$value
			);
			if ( null === $value ) {
				return ''; }
			// Fail closed before the installed helper can pass a failed regex to strip_tags.
			if ( null === preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $value ) ) {
				return ''; }
			// The installed typed-string branch contains only native tag removal and trim.
			$value = wp_strip_all_tags( $value, false );
			$value = str_replace( "<\n", "&lt;\n", $value );
		}
		if ( ! $multiline ) {
			$value = preg_replace( '/[\r\n\t ]+/', ' ', $value );
			if ( null === $value ) {
				return ''; }
		}
		$value = trim( $value );
		if ( ! str_contains( $value, '%' ) ) {
			return $value; }
		// A reducing byte stack removes newly adjacent octets without repeated full scans.
		$buffer = '';
		$size   = 0;
		$found  = false;
		$length = strlen( $value );
		for ( $index = 0; $index < $length; ++$index ) {
			$buffer[ $size ] = $value[ $index ];
			++$size;
			if ( 3 <= $size && '%' === $buffer[ $size - 3 ] && 2 === strspn( $buffer[ $size - 2 ] . $buffer[ $size - 1 ], '0123456789abcdefABCDEF' ) ) {
				$size -= 3;
				$found = true;
			}
		}
		$buffer = substr( $buffer, 0, $size );
		if ( ! $found ) {
			return $buffer; }
		$buffer = preg_replace( '/ +/', ' ', $buffer );
		return null === $buffer ? '' : trim( $buffer );
	}

	/**
	 * Escapes a lone-less-than fragment with default numeric-entity normalization.
	 *
	 * @since 1.0.0
	 * @param string $fragment Valid UTF-8 fragment without a closing greater-than sign.
	 * @return string Native escaped fragment, or empty after a regex failure.
	 */
	private static function tqh_fragment( string $fragment ): string {
		$fragment = preg_replace_callback(
			'/&#(?:[xX]([0-9a-fA-F]+)|([0-9]+));/',
			static function ( array $matches ): string {
				$hex     = '' !== $matches[1];
				$digits  = $hex ? $matches[1] : $matches[2];
				$pattern = $hex ? '/^0*[1-9A-Fa-f][0-9A-Fa-f]{0,5}$/D' : '/^0*[1-9][0-9]{0,6}$/D';
				if ( 1 !== preg_match( $pattern, $digits ) ) {
					return '&amp;' . substr( $matches[0], 1 ); }
				$number = $hex ? (int) hexdec( $digits ) : (int) $digits;
				$valid  = in_array( $number, array( 9, 10, 13 ), true ) || ( 32 <= $number && 0xd7ff >= $number ) || ( 0xe000 <= $number && 0xfffd >= $number ) || ( 0x10000 <= $number && 0x10ffff >= $number );
				if ( ! $valid ) {
					return '&amp;#' . ( $hex ? 'x' : '' ) . $digits . ';'; }
				return $hex ? '&#x' . ltrim( $digits, '0' ) . ';' : '&#' . str_pad( ltrim( $digits, '0' ), 3, '0', STR_PAD_LEFT ) . ';';
			},
			$fragment
		);
		return null === $fragment ? '' : htmlspecialchars( $fragment, ENT_QUOTES | ENT_HTML401, 'UTF-8', false );
	}

	/**
	 * Checks the installed default WordPress email grammar without its filters.
	 *
	 * @since 1.0.0
	 * @param string $value Exact established address, without normalization.
	 * @return bool Whether the bounded ASCII address meets the default grammar.
	 */
	public static function tqh_email( string $value ): bool {
		$length = strlen( $value );
		if ( 6 > $length || 254 < $length || false === strpos( $value, '@', 1 ) ) {
			return false; }
		list( $local, $domain ) = explode( '@', $value, 2 );
		if ( 1 !== preg_match( '/^[a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]+$/D', $local ) || str_contains( $domain, '..' ) || trim( $domain, " \t\n\r\0\x0B." ) !== $domain ) {
			return false; }
		$labels = explode( '.', $domain );
		if ( 2 > count( $labels ) ) {
			return false; }
		foreach ( $labels as $label ) {
			if ( trim( $label, " \t\n\r\0\x0B-" ) !== $label || 1 !== preg_match( '/^[a-z0-9-]+$/iD', $label ) ) {
				return false; }
		}
		return true;
	}
}
