<?php
/**
 * Native reviewed stored-value payment against an actual financial account.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps customer, currency, current account revision and remaining due visible.
 *
 * @since 1.0.0
 */
final class TQH_Voucher_Payment {
	/**
	 * Adds the functional tender control to the payment manager's Overview.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'tqh_admin_render_overview', array( __CLASS__, 'tqh_render' ), 65, 2 );
	}

	/**
	 * Reviews the actual current account before a nonce-protected explicit payment.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param string     $screen Actual Overview destination.
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( 'overview' !== $screen || ! current_user_can( 'tqh_manage_payments' ) ) {
			return;
		}
		try {
			$fields = array(
				'account_id' => array_merge(
					TQH_Catalog_Values::tqh_int( __( 'Actual financial account', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
					array(
						'record_type'  => 'financial_account',
						'lookup_scope' => 'voucher',
					)
				),
				'code'       => TQH_Catalog_Values::tqh_text( __( 'Customer-bound private voucher code', 'torqueharbor' ), 64, false, true ),
				'amount'     => TQH_Catalog_Values::tqh_text( __( 'Amount in the account currency', 'torqueharbor' ), 30, false, true ),
			);
			$values = array();
			$review = null;
			$key    = wp_generate_uuid4();
			$action = TQH_Discount_Admin::tqh_input( 'tqh_voucher_payment', INPUT_POST );
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Pay with stored-value voucher', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Choose the actual account and review its currency and due amount before applying local stored value. A voucher is customer-bound. It is not a tax discount, outside cash receipt or provider payment.', 'torqueharbor' ) . '</p>';
			if ( in_array( $action, array( 'review', 'confirm' ), true ) ) {
				check_admin_referer( 'tqh_voucher_payment', 'tqh_voucher_payment_nonce' );
				try {
					if ( 'review' === $action ) {
						$raw = filter_input(
							INPUT_POST,
							'tqh_voucher_values',
							FILTER_CALLBACK,
							array(
								'options' => array( 'TQH_Catalog_Admin', 'tqh_scalar' ),
								'flags'   => FILTER_REQUIRE_ARRAY,
							)
						);
						TQH_Data::tqh_require( is_array( $raw ) );
						$values  = $raw;
						$parsed  = TQH_Catalog_Form::tqh_parse( $raw, $fields );
						$actor   = TQH_Actor::tqh_current_user();
						$account = $plugin->tqh_records()->tqh_snapshot(
							static function ( TQH_Unit_Of_Work $unit ) use ( $parsed, $actor ): array {
								$row = TQH_Finance::tqh_access( $unit, $parsed['account_id'], $actor );
								return array(
									'account' => $row,
									'balance' => TQH_Finance::tqh_balance_in_unit( $unit, $row['id'] ),
								);
							}
						);
						TQH_Data::tqh_require( ! is_wp_error( $account ) );
						$exponent = TQH_Pricing::tqh_known_currency_exponent( $account['account']['currency'] );
						TQH_Data::tqh_require( null !== $exponent );
						$amount = TQH_Money::tqh_from_decimal( $parsed['amount'], $exponent );
						TQH_Data::tqh_require( 0 < $amount && $amount <= $account['balance']['due_minor'] );
						$review = array(
							'account_id'       => $parsed['account_id'],
							'account_revision' => $account['account']['revision'],
							'code'             => $parsed['code'],
							'amount_minor'     => $amount,
						);
						echo '<p role="status">' . esc_html( $account['account']['label'] . ' — ' . $account['account']['currency'] . ' ' . TQH_Money::tqh_to_decimal( $amount, $exponent ) ) . '</p><p>' . esc_html__( 'Current amount due:', 'torqueharbor' ) . ' ' . esc_html( $account['account']['currency'] . ' ' . TQH_Money::tqh_to_decimal( $account['balance']['due_minor'], $exponent ) ) . '</p>';
					} else {
						$review = array(
							'account_id'       => TQH_Catalog_Form::tqh_integer( TQH_Discount_Admin::tqh_input( 'tqh_voucher_account_id', INPUT_POST ) ),
							'account_revision' => TQH_Catalog_Form::tqh_integer( TQH_Discount_Admin::tqh_input( 'tqh_voucher_account_revision', INPUT_POST ) ),
							'code'             => TQH_Discount_Admin::tqh_input( 'tqh_voucher_code', INPUT_POST ),
							'amount_minor'     => TQH_Catalog_Form::tqh_integer( TQH_Discount_Admin::tqh_input( 'tqh_voucher_amount_minor', INPUT_POST ) ),
						);
						$key    = TQH_Discount_Admin::tqh_input( 'tqh_voucher_key', INPUT_POST );
						$result = $plugin->tqh_commands()->tqh_execute( 'vouchers.spend', $review, TQH_Actor::tqh_current_user(), $key );
						if ( is_wp_error( $result ) ) {
							echo '<p role="alert">' . esc_html( $result->get_error_message() ) . ' ' . esc_html__( 'Retry an uncertain result with this same confirmation before starting another payment.', 'torqueharbor' ) . '</p>';
						} else {
							$voucher  = $result['voucher'];
							$exponent = TQH_Pricing::tqh_known_currency_exponent( $voucher['currency'] );
							echo '<p role="status">' . esc_html__( 'Actual stored-value payment recorded. Voucher remaining:', 'torqueharbor' ) . ' ' . esc_html( $voucher['currency'] . ' ' . TQH_Money::tqh_to_decimal( $voucher['balance_minor'], $exponent ?? 2 ) ) . '</p>';
							$review = null;
						}
					}
				} catch ( TQH_Domain_Exception $failure ) {
					echo '<p role="alert">' . esc_html( $failure->getMessage() ) . '</p>';
				}
			}
			if ( null !== $review ) {
				echo '<form method="post">';
				wp_nonce_field( 'tqh_voucher_payment', 'tqh_voucher_payment_nonce' );
				foreach ( array(
					'tqh_voucher_account_id'       => $review['account_id'],
					'tqh_voucher_account_revision' => $review['account_revision'],
					'tqh_voucher_amount_minor'     => $review['amount_minor'],
					'tqh_voucher_code'             => $review['code'],
					'tqh_voucher_key'              => $key,
				) as $name => $value ) {
					echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
				}
				echo '<button class="button button-primary" name="tqh_voucher_payment" value="confirm">' . esc_html__( 'Confirm this actual voucher payment', 'torqueharbor' ) . '</button></form>';
			}
			echo '<form method="post" class="tqh-catalog-form">';
			wp_nonce_field( 'tqh_voucher_payment', 'tqh_voucher_payment_nonce' );
			TQH_Catalog_Form::tqh_render( $plugin, $fields, $values, 'tqh_voucher_values' );
			echo '<button class="button" name="tqh_voucher_payment" value="review">' . esc_html__( 'Review actual account and amount', 'torqueharbor' ) . '</button></form></section>';
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<p role="alert">' . esc_html( $failure->getMessage() ) . '</p>';
		}
	}
}
