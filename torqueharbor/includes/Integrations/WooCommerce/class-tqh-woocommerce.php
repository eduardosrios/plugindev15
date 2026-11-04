<?php
/**
 * Trusted optional host orchestration outside strict domain units.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Separates real Woo callbacks and CRUD from durable shared-domain commands.
 *
 * @since 1.0.0
 */
final class TQH_WooCommerce {
	/**
	 * Actual application services retained outside transactions.
	 *
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;
	/**
	 * Safe setup snapshot captured outside all transactions.
	 *
	 * @var array
	 */
	private static array $tqh_config = array(
		'enabled'        => false,
		'host_available' => false,
		'tax_rate_map'   => array(),
	);
	/**
	 * One synchronous server-only command scope; never request-selected authority.
	 *
	 * @var string|null
	 */
	private static ?string $tqh_scope = null;
	/**
	 * Private random host recovery key, captured only around actual preparation.
	 *
	 * @var string|null
	 */
	private static ?string $tqh_order_key = null;

	/**
	 * Installs optional host hooks without running CRUD, mail or provider requests.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual application container.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'init', array( __CLASS__, 'tqh_setup' ), 6 );
		add_action(
			'tqh_register_commands',
			static function () use ( $plugin ): void {
				TQH_WooCommerce_Bindings::tqh_register( $plugin->tqh_commands() );
			}
		);
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'tqh_payment_complete' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'tqh_refunded' ), 20, 2 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'tqh_canceled' ), 20 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'tqh_before_pay' ) );
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'tqh_gateways' ), 30 );
		add_filter( 'woocommerce_prevent_admin_access', array( __CLASS__, 'tqh_staff_admin_access' ) );
		add_action( 'rest_api_init', array( 'TQH_WooCommerce_UI', 'tqh_routes' ) );
		add_action( 'tqh_admin_render_work_orders', array( 'TQH_WooCommerce_UI', 'tqh_render' ), 40, 2 );
		add_action( 'tqh_admin_render_rentals', array( 'TQH_WooCommerce_UI', 'tqh_render' ), 40, 2 );
	}

	/**
	 * Keeps authorized plugin destinations reachable with WooCommerce installed.
	 *
	 * The shared navigation checks the exact registered page, real renderer and
	 * current capability. Unrelated WordPress administration remains restricted.
	 *
	 * @since 1.0.0
	 * @param bool $prevent Existing WooCommerce administration access decision.
	 * @return bool Existing restriction or an authorized plugin-page exception.
	 */
	public static function tqh_staff_admin_access( bool $prevent ): bool {
		$page = filter_input( INPUT_GET, 'page', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		if ( ! $prevent || ! is_string( $page ) || null === self::$tqh_plugin || ! class_exists( 'TQH_Admin', false ) ) {
			return $prevent;
		}
		$admin = new TQH_Admin( self::$tqh_plugin, tqh_admin_registry() );
		return $admin->tqh_can_access_page( $page ) ? false : $prevent;
	}

	/**
	 * Registers translated real settings and captures safe immutable local setup.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_setup(): void {
		tqh_woocommerce_settings();
		$config = tqh_admin_get_service_config( 'woocommerce' );
		if ( ! is_wp_error( $config ) ) {
			$map              = json_decode( $config['tax_rate_map'] ?? '{}', true );
			self::$tqh_config = array(
				'enabled'        => true === $config['enabled'],
				'host_available' => TQH_WooCommerce_Host::tqh_available(),
				'tax_rate_map'   => is_array( $map ) ? $map : array(),
			);
		}
	}

	/**
	 * Returns only the previously captured pure setup snapshot.
	 *
	 * @since 1.0.0
	 * @return array Safe enabled, host-presence and tax mapping values.
	 */
	public static function tqh_configuration(): array {
		return self::$tqh_config;
	}

	/**
	 * Returns the server-generated private key without I/O inside a guarded prepare.
	 *
	 * @since 1.0.0
	 * @return string Actual private order key, never a caller-supplied identifier.
	 */
	public static function tqh_order_key(): string {
		TQH_Data::tqh_require( null !== self::$tqh_order_key );
		return self::$tqh_order_key;
	}

	/**
	 * Authorizes only this controller's exact captured synchronous payload and actor.
	 *
	 * @since 1.0.0
	 * @param array     $payload Actual command object.
	 * @param TQH_Actor $actor Captured authenticated actor.
	 * @return true|WP_Error Exact trusted controller scope decision outside the guard.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): true|WP_Error {
		$digest = hash( 'sha256', TQH_Data::tqh_json( $payload ) . $actor->tqh_identity() );
		return null !== self::$tqh_scope && hash_equals( self::$tqh_scope, $digest ) ? true : new WP_Error( 'tqh_woocommerce_scope', __( 'Use the verified WooCommerce checkout action.', 'torqueharbor' ), array( 'status' => 403 ) );
	}

	/**
	 * Executes a fixed internal command under one nonreentrant trusted scope.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed bridge action.
	 * @param array     $payload Typed server-captured command fields.
	 * @param TQH_Actor $actor Actual owner, manager or verified host identity.
	 * @param string    $key Stable caller key.
	 * @return array|WP_Error Actual durable command result.
	 */
	private static function tqh_execute( string $action, array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( null !== self::$tqh_scope || null === self::$tqh_plugin ) {
			return new WP_Error( 'tqh_woocommerce_busy', __( 'This checkout action is already running.', 'torqueharbor' ) );
		}
		self::$tqh_scope = hash( 'sha256', TQH_Data::tqh_json( $payload ) . $actor->tqh_identity() );
		try {
			return self::$tqh_plugin->tqh_commands()->tqh_execute( 'woocommerce.' . $action, $payload, $actor, $key );
		} finally {
			self::$tqh_scope = null;
		}
	}

	/**
	 * Reads actual binding ownership in a coherent read-only snapshot.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual binding identifier.
	 * @param TQH_Actor $actor Captured owner or manager.
	 * @return array|WP_Error Actual authorized current binding.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor ): array|WP_Error {
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				return TQH_WooCommerce_Bindings::tqh_access( $unit, $id, $actor );
			}
		);
	}

	/**
	 * Creates a real selected checkout after the durable shared reservation commits.
	 *
	 * @since 1.0.0
	 * @param array     $payload Actual account/revision/amount selection.
	 * @param TQH_Actor $actor Captured owner or manager.
	 * @param string    $key Original stable initiation key.
	 * @return array|WP_Error Actual binding/order/pay URL or truthful uncertainty.
	 * @throws RuntimeException Caught internally when original host outcome is uncertain.
	 */
	public static function tqh_checkout( array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( ! self::$tqh_config['enabled'] || ! self::$tqh_config['host_available'] ) {
			return new WP_Error( 'tqh_woocommerce_off', __( 'WooCommerce checkout is unavailable. Use the local payment options.', 'torqueharbor' ) );
		}
		self::$tqh_order_key = wp_generate_password( 22, false, false );
		try {
			$result = self::tqh_execute( 'prepare', $payload, $actor, $key );
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_woocommerce_setup', __( 'Configure matching WooCommerce tax rates and current account checkout before creating this order.', 'torqueharbor' ) );
		} finally {
			self::$tqh_order_key = null;
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$id      = $result['binding_id'];
		$binding = self::tqh_get( $id, $actor );
		if ( is_wp_error( $binding ) ) {
			return $binding;
		}
		if ( 'canceled' === $binding['status'] ) {
			return new WP_Error(
				'tqh_woocommerce_canceled',
				__( 'This original checkout was canceled. Review the current account before preparing a new checkout.', 'torqueharbor' ),
				array(
					'binding_id' => $id,
					'retry_safe' => true,
				)
			);
		}
		if ( 'prepared' === $binding['status'] ) {
			try {
				$exponent = TQH_Pricing::tqh_known_currency_exponent( $binding['currency'] );
				if ( null === $exponent || wc_get_price_decimals() !== $exponent ) {
					throw new RuntimeException( 'WooCommerce currency precision does not match.' );
				}
				TQH_WooCommerce_Host::tqh_taxes( $binding['data']['collection_lines'], $binding['data']['tax_map'] );
			} catch ( Throwable $error ) {
				$abandoned = self::tqh_execute( 'abandon', array( 'binding_id' => $id ), $actor, wp_generate_uuid4() );
				return is_wp_error( $abandoned ) ? $abandoned : new WP_Error(
					'tqh_woocommerce_setup',
					__( 'Configure matching WooCommerce currency precision and tax rates. No host order was created.', 'torqueharbor' ),
					array(
						'binding_id' => $id,
						'retry_safe' => true,
					)
				);
			}
		}
		// Each attempt gets a fresh command key: only the row transition grants dispatch.
		$claim = self::tqh_execute( 'claim', array( 'binding_id' => $id ), $actor, wp_generate_uuid4() );
		if ( is_wp_error( $claim ) ) {
			return $claim;
		}
		if ( ! $claim['dispatch'] && 0 < $claim['binding']['data']['order_id'] ) {
			return self::tqh_reconcile( $id, $actor );
		}
		try {
			$order = $claim['dispatch'] ? TQH_WooCommerce_Host::tqh_create( $claim['binding'] ) : TQH_WooCommerce_Host::tqh_recover( $claim['binding'] );
			if ( null === $order ) {
				throw new RuntimeException( 'Recover the original checkout before starting another payment.' );
			}
			$attached = self::tqh_execute(
				'attach',
				array(
					'binding_id' => $id,
					'order_id'   => $order->get_id(),
				),
				$actor,
				wp_generate_uuid4()
			);
			return is_wp_error( $attached ) ? $attached : array(
				'binding_id' => $id,
				'order_id'   => $order->get_id(),
				'pay_url'    => $order->get_checkout_payment_url(),
				'status'     => 'pending',
			);
		} catch ( Throwable $error ) {
			self::tqh_execute( 'review', array( 'binding_id' => $id ), $actor, wp_generate_uuid4() );
			return new WP_Error(
				'tqh_woocommerce_uncertain',
				__( 'The original checkout outcome needs recovery. Do not start another payment.', 'torqueharbor' ),
				array(
					'binding_id' => $id,
					'status'     => 409,
				)
			);
		}
	}

	/**
	 * Reads a host-linked binding without trusting client-selected object relations.
	 *
	 * @since 1.0.0
	 * @param object $order Actual current Woo order read outside the transaction.
	 * @return array|null Actual binding or no bridge ownership.
	 */
	private static function tqh_linked( object $order ): ?array {
		$id = (int) $order->get_meta( '_tqh_binding_id', true, 'edit' );
		if ( 0 >= $id ) {
			return null;
		}
		$row = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id ): array {
				return $unit->tqh_get_record( 'wc_binding', $id ) ?? array();
			}
		);
		return is_array( $row ) && isset( $row['id'] ) ? $row : null;
	}

	/**
	 * Records only actual installed-gateway payment_complete lifecycle evidence.
	 *
	 * @since 1.0.0
	 * @param int    $order_id Actual Woo order identifier supplied by the host hook.
	 * @param string $transaction_id Actual host transaction identifier.
	 * @throws RuntimeException Caught internally when actual gateway evidence is absent.
	 */
	public static function tqh_payment_complete( int $order_id, string $transaction_id = '' ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$binding = self::tqh_linked( $order );
		if ( null === $binding ) {
			return;
		}
		try {
			$receipt = TQH_WooCommerce_Host::tqh_receipt( $binding, $order );
			if ( '' === $transaction_id || $receipt['transaction_id'] !== $transaction_id || ! isset( WC()->payment_gateways()->payment_gateways()[ $receipt['gateway_id'] ] ) ) {
				throw new RuntimeException( 'This order has no matching actual installed gateway payment identity.' );
			}
			$receipt['payment_complete'] = true;
			// Persist verified local lifecycle evidence for recovery after a domain failure.
			$order->update_meta_data(
				'_tqh_payment_receipt',
				array(
					'receipt'   => $receipt,
					'signature' => hash_hmac( 'sha256', TQH_Data::tqh_json( $receipt ), wp_salt( 'auth' ) ),
				)
			);
			$order->save_meta_data();
			self::tqh_apply_receipt( $binding, 'payment', $receipt );
		} catch ( Throwable $error ) {
			$order->add_order_note( __( 'TorqueHarbor has not accepted this payment. Review the original checkout mapping and payment identity.', 'torqueharbor' ) );
		}
	}

	/**
	 * Applies one host receipt and retains errors in actual order history.
	 *
	 * @since 1.0.0
	 * @param array  $binding Current binding.
	 * @param string $kind Actual payment or refund.
	 * @param array  $receipt Checked server-captured host fact.
	 * @return array|WP_Error Actual financial disposition.
	 */
	private static function tqh_apply_receipt( array $binding, string $kind, array $receipt ): array|WP_Error {
		$actor  = TQH_Actor::tqh_provider( 'woocommerce', $binding['data']['reference'] );
		$result = self::tqh_execute(
			'fact',
			array(
				'binding_id' => $binding['id'],
				'kind'       => $kind,
				'receipt'    => $receipt,
			),
			$actor,
			hash( 'sha256', 'wc|' . $binding['id'] . '|' . $kind . '|' . TQH_Data::tqh_json( $receipt ) )
		);
		if ( is_wp_error( $result ) ) {
			$order = wc_get_order( $binding['data']['order_id'] );
			if ( $order instanceof WC_Order ) {
				$order->add_order_note( __( 'TorqueHarbor reconciliation is pending. Existing money must not be collected again.', 'torqueharbor' ) );
			}
		}
		return $result;
	}

	/**
	 * Reconciles a genuine gateway-refunded child independently from the enabled toggle.
	 *
	 * @since 1.0.0
	 * @param int $order_id Actual parent order.
	 * @param int $refund_id Actual child refund.
	 */
	public static function tqh_refunded( int $order_id, int $refund_id ): void {
		$order   = wc_get_order( $order_id );
		$refund  = wc_get_order( $refund_id );
		$binding = $order instanceof WC_Order ? self::tqh_linked( $order ) : null;
		if ( null === $binding || ! $refund instanceof WC_Order_Refund || $refund->get_parent_id( 'edit' ) !== $order_id ) {
			return;
		}
		try {
			$receipt                 = TQH_WooCommerce_Host::tqh_receipt( $binding, $order );
			$receipt['amount_minor'] = TQH_WooCommerce_Map::tqh_minor( $refund->get_amount( 'edit' ), TQH_Pricing::tqh_known_currency_exponent( $binding['currency'] ) );
			$receipt['refund_id']    = $refund_id;
			$receipt['api_refunded'] = true === $refund->get_refunded_payment( 'edit' );
			self::tqh_apply_receipt( $binding, 'refund', $receipt );
		} catch ( Throwable $error ) {
			$order->add_order_note( __( 'TorqueHarbor has not accepted this refund as processor-refunded money. Review its actual gateway result.', 'torqueharbor' ) );
		}
	}

	/**
	 * Validates actual current payable domain facts before Woo gateway execution.
	 *
	 * @since 1.0.0
	 * @param object $order Actual order selected by Woo's authenticated order-pay form.
	 * @throws RuntimeException Caught internally when the current domain scope is invalid.
	 */
	public static function tqh_before_pay( object $order ): void {
		$binding = self::tqh_linked( $order );
		if ( null === $binding ) {
			return;
		}
		try {
			TQH_WooCommerce_Host::tqh_assert( $binding, $order );
			if ( '' !== $order->get_transaction_id( 'edit' ) || $order->get_meta( '_tqh_payment_receipt', true, 'edit' ) ) {
				throw new RuntimeException( 'Recover existing payment evidence before any new gateway attempt.' );
			}
			$result = self::tqh_execute( 'attempt', array( 'binding_id' => $binding['id'] ), TQH_Actor::tqh_provider( 'woocommerce', $binding['data']['reference'] ), wp_generate_uuid4() );
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( 'The original booking or financial scope changed.' );
			}
		} catch ( Throwable $error ) {
			wc_add_notice( __( 'This original checkout is no longer payable. Review the booking and local balance before paying.', 'torqueharbor' ), 'error' );
		}
	}

	/**
	 * Restricts bridge order-pay to actual online gateways; ordinary Woo carts stay unchanged.
	 *
	 * @since 1.0.0
	 * @param array $gateways Actual current Woo available gateway objects.
	 * @return array Eligible existing gateways for the current actual bridge order.
	 */
	public static function tqh_gateways( array $gateways ): array {
		$id = absint( get_query_var( 'order-pay' ) );
		if ( 0 < $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order && null !== self::tqh_linked( $order ) ) {
				foreach ( array( 'bacs', 'cod', 'cheque' ) as $method ) {
					unset( $gateways[ $method ] );
				}
			}
		}
		return $gateways;
	}

	/**
	 * Releases only a checked canceled original order with no accepted payment evidence.
	 *
	 * @since 1.0.0
	 * @param int $order_id Actual canceled order ID.
	 */
	public static function tqh_canceled( int $order_id ): void {
		$order   = wc_get_order( $order_id );
		$binding = $order instanceof WC_Order ? self::tqh_linked( $order ) : null;
		if ( null === $binding ) {
			return;
		}
		try {
			TQH_WooCommerce_Host::tqh_assert( $binding, $order );
			if ( false === $binding['data']['payment_started'] && 'cancelled' === $order->get_status( 'edit' ) && '' === $order->get_transaction_id( 'edit' ) && ! $order->get_meta( '_tqh_payment_receipt', true, 'edit' ) ) {
				self::tqh_execute(
					'cancel',
					array(
						'binding_id' => $binding['id'],
						'order_id'   => $order_id,
						'reference'  => $binding['data']['reference'],
					),
					TQH_Actor::tqh_provider( 'woocommerce', $binding['data']['reference'] ),
					wp_generate_uuid4()
				);
			}
		} catch ( Throwable $error ) {
			$order->add_order_note( __( 'The original TorqueHarbor payment reservation remains held for review.', 'torqueharbor' ) );
		}
	}

	/**
	 * Recovers the exact original order and previously authenticated host facts.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual binding ID selected by its owner or manager.
	 * @param TQH_Actor $actor Captured current account authority.
	 * @return array|WP_Error Truthful recovered order and reconciliation disposition.
	 * @throws RuntimeException Caught internally when stored lifecycle evidence changed.
	 */
	public static function tqh_reconcile( int $id, TQH_Actor $actor ): array|WP_Error {
		$binding = self::tqh_get( $id, $actor );
		if ( is_wp_error( $binding ) ) {
			return $binding;
		}
		if ( ! TQH_WooCommerce_Host::tqh_available() ) {
			return new WP_Error( 'tqh_woocommerce_host', __( 'Reactivate WooCommerce to service this existing order. Its local history remains available.', 'torqueharbor' ) );
		}
		try {
			$order = TQH_WooCommerce_Host::tqh_recover( $binding );
			if ( null === $order ) {
				return new WP_Error( 'tqh_woocommerce_not_found', __( 'No original order was found. Keep this checkout reserved for review; do not recreate it.', 'torqueharbor' ) );
			}
			if ( 0 === $binding['data']['order_id'] ) {
				$result = self::tqh_execute(
					'attach',
					array(
						'binding_id' => $id,
						'order_id'   => $order->get_id(),
					),
					$actor,
					wp_generate_uuid4()
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$binding = self::tqh_get( $id, $actor );
				if ( is_wp_error( $binding ) ) {
					return $binding;
				}
			}
			$evidence = $order->get_meta( '_tqh_payment_receipt', true, 'edit' );
			if ( $evidence ) {
				if ( ! is_array( $evidence ) || ! is_array( $evidence['receipt'] ?? null ) || ! is_string( $evidence['signature'] ?? null ) || ! hash_equals( hash_hmac( 'sha256', TQH_Data::tqh_json( $evidence['receipt'] ), wp_salt( 'auth' ) ), $evidence['signature'] ) ) {
					throw new RuntimeException( 'The original stored payment evidence is not authentic. Review this order without retrying.' );
				}
				$current = TQH_WooCommerce_Host::tqh_receipt( $binding, $order );
				foreach ( $current as $field => $value ) {
					if ( ( $evidence['receipt'][ $field ] ?? null ) !== $value ) {
						throw new RuntimeException( 'Stored host lifecycle proof no longer matches the current order.' );
					}
				}
				$result = self::tqh_apply_receipt( $binding, 'payment', $evidence['receipt'] );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				foreach ( $order->get_refunds() as $refund ) {
					self::tqh_refunded( $order->get_id(), $refund->get_id() );
				}
			} elseif ( '' !== $order->get_transaction_id( 'edit' ) && ! in_array( $binding['status'], array( 'paid', 'partially_refunded', 'refunded' ), true ) ) {
				throw new RuntimeException( 'Existing transaction identity needs actual gateway lifecycle reconciliation before retrying.' );
			}
			self::tqh_canceled( $order->get_id() );
			$fresh = self::tqh_get( $id, $actor );
			return is_wp_error( $fresh ) ? $fresh : array(
				'binding_id' => $id,
				'order_id'   => $order->get_id(),
				'status'     => $fresh['status'],
				'pay_url'    => 'pending' === $fresh['status'] && false === $fresh['data']['payment_started'] ? $order->get_checkout_payment_url() : '',
			);
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_woocommerce_reconcile', __( 'The original order needs review. No new order or payment was created.', 'torqueharbor' ) );
		}
	}
}
