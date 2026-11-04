<?php
/**
 * Native optional checkout/history actions and fixed authenticated customer routes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Presents real account selections and existing history without editable paid claims.
 *
 * @since 1.0.0
 */
final class TQH_WooCommerce_UI {
	/**
	 * Registers only fixed same-origin authenticated account-owner endpoints.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_routes(): void {
		foreach ( array( 'checkout', 'reconcile' ) as $action ) {
			register_rest_route(
				'torqueharbor/v1',
				'/woocommerce/' . $action,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( __CLASS__, 'tqh_permission' ),
					'callback'            => static function ( WP_REST_Request $request ) use ( $action ): array|WP_Error {
						return self::tqh_request( $request, $action );
					},
				)
			);
		}
	}

	/**
	 * Requires actual logged-in cookie identity and its matching REST CSRF nonce.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual same-origin request.
	 * @return bool Whether identity and CSRF checks pass; row ownership follows in domain.
	 */
	public static function tqh_permission( WP_REST_Request $request ): bool {
		return is_user_logged_in() && false !== wp_verify_nonce( $request->get_header( 'x-wp-nonce' ), 'wp_rest' );
	}

	/**
	 * Parses exact typed route fields; no arbitrary command, order ID or paid assertion.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual request.
	 * @param string          $action Fixed route action.
	 * @return array|WP_Error Actual durable checkout or recovery outcome.
	 */
	private static function tqh_request( WP_REST_Request $request, string $action ): array|WP_Error {
		$payload = $request->get_json_params();
		$key     = $request->get_header( 'x-tqh-idempotency-key' );
		if ( ! is_array( $payload ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) ) {
			return new WP_Error( 'tqh_woocommerce_request', __( 'Submit complete checkout fields with the original request key.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		try {
			$actor = TQH_Actor::tqh_current_user();
			if ( 'checkout' === $action ) {
				TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'amount_minor' ) );
				return TQH_WooCommerce::tqh_checkout( $payload, $actor, $key );
			}
			TQH_Finance::tqh_shape( $payload, array( 'binding_id' ) );
			return TQH_WooCommerce::tqh_reconcile( TQH_Finance::tqh_positive( $payload['binding_id'] ), $actor );
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error();
		}
	}

	/**
	 * Reads bounded native choices/history in one coherent authorized snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual application container.
	 * @param TQH_Actor  $actor Current financial manager.
	 * @return array|WP_Error Safe real account and order selections.
	 */
	private static function tqh_model( TQH_Plugin $plugin, TQH_Actor $actor ): array|WP_Error {
		return $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
				TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_payments' ) );
				$accounts = array();
				foreach ( $unit->tqh_find_records( 'financial_account', array( 'archived' => 0 ), 100, 0 ) as $account ) {
					$balance = TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] );
					if ( 0 < $balance['due_minor'] && 'online' === $balance['payment_mode'] ) {
						$accounts[] = array(
							'id'       => $account['id'],
							'revision' => $account['revision'],
							'label'    => $account['label'],
							'currency' => $account['currency'],
							'amount'   => TQH_Money::tqh_to_decimal( $balance['due_minor'], $balance['exponent'] ),
						);
					}
				}
				$history = array();
				foreach ( $unit->tqh_find_records( 'wc_binding', array( 'archived' => 0 ), 100, 0 ) as $row ) {
					$history[] = array(
						'id'         => $row['id'],
						'account_id' => $row['parent_id'],
						'order_id'   => $row['data']['order_id'],
						'status'     => $row['status'],
						'currency'   => $row['currency'],
						'amount'     => TQH_Money::tqh_to_decimal( $row['amount_minor'], TQH_Pricing::tqh_known_currency_exponent( $row['currency'] ) ),
					);
				}
				return array(
					'accounts' => $accounts,
					'history'  => $history,
				);
			}
		);
	}

	/**
	 * Renders real create/recovery controls within existing native product pages.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual container supplied by the shared admin shell.
	 * @param string     $screen Current real product screen.
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		$actor = TQH_Actor::tqh_current_user();
		if ( ! in_array( $screen, array( 'work_orders', 'rentals' ), true ) || ! $actor->tqh_can( 'tqh_manage_payments' ) ) {
			return;
		}
		$result = null;
		$key    = wp_generate_uuid4();
		if ( isset( $_POST['tqh_wc_nonce'] ) && is_string( $_POST['tqh_wc_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tqh_wc_nonce'] ) ), 'tqh_wc_action' ) ) {
			$raw = isset( $_POST['tqh_wc'] ) && is_array( $_POST['tqh_wc'] ) ? map_deep( wp_unslash( $_POST['tqh_wc'] ), 'sanitize_text_field' ) : array();
			try {
				$key = isset( $raw['key'] ) && is_string( $raw['key'] ) ? $raw['key'] : '';
				TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
				if ( 'recover' === ( $raw['action'] ?? '' ) ) {
					$result = TQH_WooCommerce::tqh_reconcile( self::tqh_number( $raw['binding_id'] ?? null ), $actor );
				} else {
					TQH_Data::tqh_require( is_string( $raw['account'] ?? null ) && 1 === preg_match( '/^([1-9][0-9]*):([1-9][0-9]*)$/D', $raw['account'], $match ) );
					$account = TQH_Finance::tqh_get( self::tqh_number( $match[1] ), $actor );
					if ( is_wp_error( $account ) ) {
						$result = $account;
					} else {
						$result = TQH_WooCommerce::tqh_checkout(
							array(
								'account_id'   => $account['id'],
								'revision'     => self::tqh_number( $match[2] ),
								'amount_minor' => TQH_Money::tqh_from_decimal( $raw['amount'] ?? '', $account['balance']['exponent'] ),
							),
							$actor,
							$key
						);
					}
				}
			} catch ( TQH_Domain_Exception $error ) {
				$result = $error->tqh_error();
			}
			if ( ! is_wp_error( $result ) || true === ( $result->get_error_data()['retry_safe'] ?? false ) ) {
				$key = wp_generate_uuid4();
			}
		}
		$model = self::tqh_model( $plugin, $actor );
		if ( is_wp_error( $model ) ) {
			echo '<p>' . esc_html( $model->get_error_message() ) . '</p>';
			return;
		}
		echo '<section><h2>' . esc_html__( 'WooCommerce checkout', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Create a checkout for an existing eligible account. This does not create another booking or approve repairs. When Off, existing orders and their history remain available.', 'torqueharbor' ) . '</p>';
		if ( null !== $result ) {
			echo '<p role="status">' . esc_html( is_wp_error( $result ) ? $result->get_error_message() : __( 'The original checkout action was recorded. Review its current order status.', 'torqueharbor' ) ) . '</p>';
			if ( is_array( $result ) && ! empty( $result['pay_url'] ) ) {
				echo '<p><a href="' . esc_url( $result['pay_url'] ) . '">' . esc_html__( 'Open original checkout', 'torqueharbor' ) . '</a></p>';
			}
		}
		echo '<form method="post">';
		wp_nonce_field( 'tqh_wc_action', 'tqh_wc_nonce' );
		echo '<input type="hidden" name="tqh_wc[key]" value="' . esc_attr( $key ) . '"><input type="hidden" name="tqh_wc[action]" value="create"><p><label>' . esc_html__( 'Existing online account', 'torqueharbor' ) . ' <select name="tqh_wc[account]" required><option value="">' . esc_html__( 'Choose account', 'torqueharbor' ) . '</option>';
		foreach ( $model['accounts'] as $account ) {
			echo '<option value="' . esc_attr( $account['id'] . ':' . $account['revision'] ) . '">' . esc_html( $account['label'] . ' #' . $account['id'] . ' — ' . $account['currency'] . ' ' . $account['amount'] ) . '</option>';
		}
		echo '</select></label></p><p><label>' . esc_html__( 'Amount to collect in the selected account currency', 'torqueharbor' ) . ' <input name="tqh_wc[amount]" inputmode="decimal" required></label></p><button class="button" type="submit">' . esc_html__( 'Create WooCommerce checkout', 'torqueharbor' ) . '</button></form><h3>' . esc_html__( 'Existing checkouts', 'torqueharbor' ) . '</h3><p>' . esc_html__( 'Up to 100 retained checkouts are shown. Recover the original order after an interruption. Recovery never creates another order.', 'torqueharbor' ) . '</p>';
		foreach ( $model['history'] as $row ) {
			echo '<form method="post"><p>' . esc_html( '#' . $row['id'] . ' / ' . __( 'Account', 'torqueharbor' ) . ' #' . $row['account_id'] . ' / ' . __( 'Order', 'torqueharbor' ) . ' #' . $row['order_id'] . ' / ' . $row['currency'] . ' ' . $row['amount'] . ' / ' . self::tqh_label( $row['status'] ) ) . ' ';
			wp_nonce_field( 'tqh_wc_action', 'tqh_wc_nonce' );
			echo '<input type="hidden" name="tqh_wc[key]" value="' . esc_attr( wp_generate_uuid4() ) . '"><input type="hidden" name="tqh_wc[action]" value="recover"><input type="hidden" name="tqh_wc[binding_id]" value="' . esc_attr( (string) $row['id'] ) . '"><button class="button" type="submit">' . esc_html__( 'Recover and reconcile original order', 'torqueharbor' ) . '</button></p></form>';
		}
		echo '</section>';
	}

	/**
	 * Parses native positive IDs without coercion, overflow or precision loss.
	 *
	 * @since 1.0.0
	 * @param mixed $value Raw scalar form selection.
	 * @return int Actual positive integer identifier.
	 */
	private static function tqh_number( $value ): int {
		TQH_Data::tqh_require( is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $value ) && (string) (int) $value === $value );
		return (int) $value;
	}

	/**
	 * Converts internal lifecycle states into familiar customer-facing labels.
	 *
	 * @since 1.0.0
	 * @param string $status Actual stored state.
	 * @return string Translated truthful lifecycle label.
	 */
	private static function tqh_label( string $status ): string {
		$labels = array(
			'prepared'           => __( 'Prepared', 'torqueharbor' ),
			'dispatched'         => __( 'Creating order', 'torqueharbor' ),
			'pending'            => __( 'Awaiting payment', 'torqueharbor' ),
			'uncertain'          => __( 'Needs recovery', 'torqueharbor' ),
			'paid'               => __( 'Payment accepted', 'torqueharbor' ),
			'partially_refunded' => __( 'Partially refunded', 'torqueharbor' ),
			'refunded'           => __( 'Refunded', 'torqueharbor' ),
			'canceled'           => __( 'Canceled', 'torqueharbor' ),
		);
		return $labels[ $status ] ?? __( 'Needs review', 'torqueharbor' );
	}
}
