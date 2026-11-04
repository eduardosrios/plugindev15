<?php
/**
 * Safe domain failure representation.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Carries a safe error identifier without exposing database statements.
 *
 * @since 1.0.0
 */
class TQH_Domain_Exception extends RuntimeException {
	/**
	 * Machine-readable failure category.
	 *
	 * @var string
	 */
	private $tqh_category;

	/**
	 * Safe domain details without SQL or credentials.
	 *
	 * @var array
	 */
	private $tqh_details;

	/**
	 * Initializes a safe domain failure.
	 *
	 * @since 1.0.0
	 *
	 * @param string $category Prefixed machine category.
	 * @param string $message Safe translated customer explanation.
	 * @param array  $data Optional. Safe domain details. Default empty.
	 */
	public function __construct( $category, $message, array $data = array() ) {
		$this->tqh_category = $category;
		$this->tqh_details  = $data;
		parent::__construct( $message );
	}

	/**
	 * Retrieves the failure category.
	 *
	 * @since 1.0.0
	 *
	 * @return string Machine category.
	 */
	public function tqh_category() {
		return $this->tqh_category;
	}

	/**
	 * Converts a safe domain failure to the WordPress result contract.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_Error Safe failure with preserved domain details.
	 */
	public function tqh_error() {
		return new WP_Error( $this->tqh_category, $this->getMessage(), $this->tqh_details );
	}

	/**
	 * Raises a typed plain-text failure for conversion at the application boundary.
	 *
	 * Error messages remain plain text for JSON responses. Renderers must escape
	 * the resulting WP_Error message for their actual HTML or attribute context.
	 *
	 * @since 1.0.0
	 *
	 * @param string $code Prefixed domain failure category.
	 * @param string $message Translated plain-text explanation without secrets.
	 * @param array  $data Optional. Safe structured domain details. Default empty.
	 * @return never This routine always throws the typed failure.
	 * @throws TQH_Domain_Exception Always, with the supplied safe domain values.
	 */
	public static function tqh_raise( $code, $message, array $data = array() ): never {
		if ( class_exists( 'TQH_Command_Bus', false ) ) {
			TQH_Command_Bus::tqh_poison_current();
		}
		$failure = new self( $code, $message, $data );
		throw $failure;
	}
}
