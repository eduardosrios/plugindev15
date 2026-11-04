<?php
/**
 * Owned customer payment controls over the actual shared financial engine.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps customer session authority separate from authenticated provider facts.
 *
 * @since 1.0.0
 */
final class TQH_Public_Payments {
	/**
	 * Registers fixed payment routes and the unstarted-operation cancellation.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized application.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		$plugin->tqh_commands()->tqh_register( 'public.payment.cancel', array( __CLASS__, 'tqh_cancel' ), array( 'TQH_Payment_Operations', 'tqh_authorize_customer' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_routes' ) );
	}

	/**
	 * Registers no generic dispatcher or browser-supplied paid facts.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_routes(): void {
		foreach ( array( 'read', 'prepare', 'run', 'cancel', 'woocommerce', 'woocommerce-reconcile' ) as $action ) {
			register_rest_route(
				'torqueharbor/v1',
				'/public/payments/' . $action,
				array(
					'methods'             => 'POST',
					'permission_callback' => array( 'TQH_Public_Session', 'tqh_permission' ),
					'callback'            => static fn( WP_REST_Request $request ): WP_REST_Response => self::tqh_request( $action, $request ),
				)
			);
		}
	}

	/**
	 * Reads current ownership, balance and reservations in one actual snapshot.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual account identifier.
	 * @param TQH_Actor $actor Actual session actor.
	 * @return array|WP_Error Safe current customer projection.
	 */
	public static function tqh_read( int $id, TQH_Actor $actor ): array|WP_Error {
		$result = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$account    = TQH_Finance::tqh_access( $unit, $id, $actor );
				$balance    = TQH_Finance::tqh_balance_in_unit( $unit, $id );
				$operations = array();
				foreach ( TQH_Financial_Reservations::tqh_operations( $unit, $id ) as $operation ) {
					if ( in_array( $operation['data']['provider'] ?? '', array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) && 'checkout' === ( $operation['data']['action'] ?? '' ) && in_array( $operation['status'], array( 'prepared', 'dispatched', 'pending', 'review' ), true ) ) {
						$operations[] = array(
							'id'           => $operation['id'],
							'provider'     => $operation['data']['provider'],
							'status'       => $operation['status'],
							'purpose'      => $operation['data']['purpose'],
							'amount_minor' => $operation['amount_minor'],
						);
					}
				}
				$woo    = array();
				$offset = 0;
				do {
					$bindings = $unit->tqh_find_records(
						'wc_binding',
						array(
							'parent_id' => $id,
							'archived'  => 0,
						),
						100,
						$offset
					);
					foreach ( $bindings as $binding ) {
						$woo[] = array(
							'id'           => $binding['id'],
							'status'       => $binding['status'],
							'amount_minor' => $binding['amount_minor'],
							'order_id'     => $binding['data']['order_id'],
						);
					}
					$count   = count( $bindings );
					$offset += 100;
				} while ( 100 === $count );
				return array(
					'id'                       => $id,
					'woocommerce'              => $woo,
					'invoice_due_at'           => $account['data']['invoice_due_at'] ?? null,
					'revision'                 => $account['revision'],
					'balance'                  => $balance,
					'online'                   => 'online' === $account['data']['policy']['payment_mode'],
					'payment_available_minor'  => max( 0, $balance['due_minor'] - TQH_Financial_Reservations::tqh_reserved( $unit, $id, 'payment', 'incoming' ) ),
					'security_available_minor' => max( 0, $account['data']['pricing']['security_minor'] - $balance['security_liability_minor'] - $balance['security_authorization_minor'] - TQH_Financial_Reservations::tqh_reserved( $unit, $id, 'security', 'incoming' ) ),
					'operations'               => $operations,
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result; }
		$result['providers'] = array();
		if ( ! $result['online'] ) {
			return $result; }
		foreach ( tqh_payments_definitions() as $provider => $definition ) {
			$config = tqh_payments_config( $provider );
			if ( is_wp_error( $config ) ) {
				continue; }
			$item = array(
				'id'    => $provider,
				'label' => $definition['label'],
			);
			if ( 'square' === $provider ) {
				if ( $config['currency'] !== $result['balance']['currency'] ) {
					continue; }
				$item['card'] = array(
					'applicationId' => $config['application_id'],
					'locationId'    => $config['location_id'],
					'environment'   => $config['environment'],
				);
			}
			if ( 'authorize_net' === $provider && $config['currency'] !== $result['balance']['currency'] ) {
				continue; }
			$result['providers'][] = $item;
		}
		if ( class_exists( 'TQH_WooCommerce', false ) ) {
			$woo = TQH_WooCommerce::tqh_configuration();
			if ( $woo['enabled'] && $woo['host_available'] && 0 < $result['payment_available_minor'] ) {
				$result['providers'][] = array(
					'id'    => 'woocommerce',
					'label' => __( 'WooCommerce checkout', 'torqueharbor' ),
				);
			}
		}
		return $result;
	}

	/**
	 * Releases only an owned direct operation which never reached dispatch.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact original operation identifier.
	 * @param TQH_Actor        $actor Actual session identity.
	 * @return array Actual account financial state.
	 */
	public static function tqh_cancel( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'operation_id' ) );
		$operation = $unit->tqh_get_record( 'payment_operation', TQH_Finance::tqh_positive( $payload['operation_id'] ) );
		TQH_Data::tqh_require( null !== $operation && 0 === $operation['archived'] && in_array( $operation['data']['provider'] ?? '', array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) && 'checkout' === ( $operation['data']['action'] ?? '' ) );
		$account = TQH_Finance::tqh_access( $unit, $operation['parent_id'], $actor );
		TQH_Data::tqh_require( in_array( $operation['status'], array( 'prepared', 'canceled' ), true ) && '' === $operation['data']['object_id'] && 0 === $operation['data']['captured_minor'] && 0 === $operation['data']['authorized_minor'] );
		if ( 'prepared' === $operation['status'] ) {
			$unit->tqh_save_record(
				'payment_operation',
				array(
					'id'     => $operation['id'],
					'status' => 'canceled',
				),
				$operation['revision']
			);
			return TQH_Finance::tqh_finish( $unit, $account, $actor );
		}
		return array(
			'id'       => $account['id'],
			'revision' => $account['revision'],
			'balance'  => TQH_Finance::tqh_balance_in_unit( $unit, $account['id'] ),
		);
	}

	/**
	 * Validates a local return URL without trusting a browser payment result.
	 *
	 * @since 1.0.0
	 * @param mixed $url Submitted current product page URL.
	 * @return string Exact same-installation URL.
	 */
	private static function tqh_return_url( $url ): string {
		TQH_Data::tqh_require( is_string( $url ) && 4096 >= strlen( $url ) && ! preg_match( '/[\x00-\x20\x7F]/', $url ) );
		$actual = wp_parse_url( $url );
		$home   = wp_parse_url( home_url( '/' ) );
		TQH_Data::tqh_require( is_array( $actual ) && ! isset( $actual['user'] ) && ! isset( $actual['pass'] ) && ( $actual['scheme'] ?? '' ) === $home['scheme'] && ( $actual['host'] ?? '' ) === $home['host'] && ( $actual['port'] ?? null ) === ( $home['port'] ?? null ) && str_starts_with( $actual['path'] ?? '/', $home['path'] ?? '/' ) );
		return $url;
	}

	/**
	 * Parses fixed customer actions and runs transport only outside the unit.
	 *
	 * @since 1.0.0
	 * @param string          $action Fixed registered action.
	 * @param WP_REST_Request $request Actual authorized JSON request.
	 * @return WP_REST_Response Private current result or safe refusal.
	 */
	public static function tqh_request( string $action, WP_REST_Request $request ): WP_REST_Response {
		try {
			TQH_Data::tqh_require( $request->is_json_content_type() && 8192 >= strlen( $request->get_body() ) );
			$payload = $request->get_json_params();
			TQH_Data::tqh_require( is_array( $payload ) );
			$actor = TQH_Public_Session::tqh_actor();
			if ( 'read' === $action ) {
				TQH_Finance::tqh_shape( $payload, array( 'account_id' ) );
				$result = self::tqh_read( TQH_Finance::tqh_positive( $payload['account_id'] ), $actor );
			} elseif ( 'run' === $action ) {
				TQH_Finance::tqh_shape( $payload, array( 'operation_id', 'return_url' ), array( 'source_token' ) );
				$url       = self::tqh_return_url( $payload['return_url'] );
				$transient = array(
					'return_url' => $url,
					'cancel_url' => $url,
				);
				if ( isset( $payload['source_token'] ) ) {
					TQH_Data::tqh_require( is_string( $payload['source_token'] ) && 2048 >= strlen( $payload['source_token'] ) );
					$transient['source_token'] = $payload['source_token']; }
				$operation_id = TQH_Finance::tqh_positive( $payload['operation_id'] );
				$allowed      = tqh_plugin()->tqh_records()->tqh_snapshot(
					static function ( TQH_Unit_Of_Work $unit ) use ( $operation_id, $actor ): array {
						$operation = $unit->tqh_get_record( 'payment_operation', $operation_id );
						TQH_Data::tqh_require( null !== $operation && in_array( $operation['data']['provider'] ?? '', array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) && 'checkout' === ( $operation['data']['action'] ?? '' ) );
						TQH_Finance::tqh_access( $unit, $operation['parent_id'], $actor );
						return array( 'allowed' => true );
					}
				);
				$result       = is_wp_error( $allowed ) ? $allowed : TQH_Payment_Operations::tqh_run( $operation_id, $actor, $transient );
			} else {
				$key = $request->get_header( 'x-tqh-key' );
				TQH_Data::tqh_require( is_string( $key ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) );
				if ( 'woocommerce' === $action ) {
					TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'amount_minor' ) );
					$woo    = TQH_WooCommerce::tqh_configuration();
					$result = $woo['enabled'] && $woo['host_available'] ? TQH_WooCommerce::tqh_checkout( $payload, $actor, $key ) : new WP_Error(
						'tqh_woocommerce_off',
						__( 'WooCommerce checkout is unavailable. Choose another payment method.', 'torqueharbor' ),
						array(
							'status'     => 503,
							'retry_safe' => true,
						)
					);
				} elseif ( 'woocommerce-reconcile' === $action ) {
					TQH_Finance::tqh_shape( $payload, array( 'binding_id' ) );
					$result = TQH_WooCommerce::tqh_reconcile( TQH_Finance::tqh_positive( $payload['binding_id'] ), $actor );
				} elseif ( 'prepare' === $action ) {
					TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'provider', 'purpose', 'amount_minor', 'intent' ) );
					TQH_Data::tqh_require( is_string( $payload['provider'] ) && in_array( $payload['provider'], array( 'stripe', 'paypal', 'authorize_net', 'square' ), true ) );
					$config = TQH_Payment_Operations::tqh_configure( $payload['provider'] );
					$result = is_wp_error( $config ) ? $config : tqh_plugin()->tqh_commands()->tqh_execute( 'finance.online.prepare', $payload, $actor, $key );
				} else {
					$result = tqh_plugin()->tqh_commands()->tqh_execute( 'public.payment.cancel', $payload, $actor, $key );
				}
			}
			return TQH_Public_API::tqh_response( $result );
		} catch ( TQH_Domain_Exception $failure ) {
			return TQH_Public_API::tqh_response( $failure->tqh_error() );
		}
	}
}
