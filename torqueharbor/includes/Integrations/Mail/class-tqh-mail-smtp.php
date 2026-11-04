<?php
/**
 * Minimal WordPress-vendor SMTP extension that retains acceptance uncertainty.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tracks whether DATA was accepted without storing message bytes or credentials.
 *
 * @since 1.0.0
 */
class TQH_Mail_SMTP extends \PHPMailer\PHPMailer\SMTP {
	/**
	 * Actual message transmission phase.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private $tqh_phase = 'not_started';

	/**
	 * Last failed protocol response, retained before QUIT overwrites the reply.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private $tqh_failure_code = 0;

	/**
	 * Preserves a failed command's numeric response without credentials or text.
	 *
	 * The unprefixed method is the required PHPMailer override signature.
	 *
	 * @since 1.0.0
	 * @param string    $command Vendor command name.
	 * @param string    $commandstring Exact command bytes, never retained.
	 * @param int|array $expect Expected vendor response codes.
	 * @return bool Whether the expected response arrived.
	 */
	protected function sendCommand( $command, $commandstring, $expect ) {
		$accepted = parent::sendCommand( $command, $commandstring, $expect );
		if ( ! $accepted && ! in_array( $command, array( 'QUIT', 'RSET' ), true ) ) {
			$this->tqh_failure_code = (int) substr( $this->getLastReply(), 0, 3 );
		}
		return $accepted;
	}

	/**
	 * Returns only the last numeric failure before protocol cleanup.
	 *
	 * @since 1.0.0
	 * @return int SMTP rejection code, or zero without an established response.
	 */
	public function tqh_failure_code(): int {
		return $this->tqh_failure_code;
	}

	/**
	 * Sends DATA through the existing vendor implementation and tracks its outcome.
	 *
	 * The unprefixed method name is the required PHPMailer override signature.
	 *
	 * @since 1.0.0
	 * @param string $msg_data Exact vendor-generated MIME bytes, never retained.
	 * @return bool Whether the SMTP server explicitly accepted DATA.
	 */
	public function data( $msg_data ) {
		$this->tqh_phase = 'uncertain';
		$accepted        = parent::data( $msg_data );
		if ( $accepted ) {
			$this->tqh_phase = 'accepted';
		} elseif ( preg_match( '/^[45][0-9]{2}(?:[ -]|$)/D', $this->getLastReply() ) ) {
			$this->tqh_phase = 'rejected';
		}
		return $accepted;
	}

	/**
	 * Returns only the actual acceptance phase, excluding private SMTP details.
	 *
	 * @since 1.0.0
	 * @return string not_started, accepted, rejected or uncertain.
	 */
	public function tqh_phase(): string {
		return $this->tqh_phase;
	}
}
