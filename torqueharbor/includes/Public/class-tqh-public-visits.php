<?php
/**
 * Session-bound public consumers of actual grouped visit commands.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps current ownership, previews and contact proofs on the server.
 *
 * @since 1.0.0
 */
final class TQH_Public_Visits {

	/**
	 * Actual services, captured during bootstrap outside guarded commands.
	 *
	 * @var TQH_Plugin
	 */
	private static TQH_Plugin $tqh_plugin;

	/**
	 * Fixed customer operations; no administrative command is exposed.
	 *
	 * @var array<string,string>
	 */
	private const TQH_COMMANDS = array(
		'package-purchase' => 'packages.purchase',
		'package-redeem'   => 'packages.redeem',
		'package-refresh'  => 'packages.refresh',
		'package-cancel'   => 'packages.cancel',
		'cart-create'      => 'cart.create',
		'cart-save-item'   => 'cart.item.save',
		'cart-remove-item' => 'cart.item.remove',
		'cart-checkout'    => 'cart.checkout',
		'cart-refresh'     => 'cart.discount.apply',
		'series-prepare'   => 'recurrence.prepare',
		'series-commit'    => 'recurrence.commit',
		'series-cancel'    => 'recurrence.cancel',
		'compound-commit'  => 'compound.commit',
		'waitlist-join'    => 'waitlist.join',
		'waitlist-cancel'  => 'waitlist.cancel',
		'waitlist-accept'  => 'waitlist.accept',
	);

	/**
	 * Captures the initialized actual domain services.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
	}

	/**
	 * Dispatches only fixed actions after the shared session and challenge checks.
	 *
	 * @since 1.0.0
	 * @param string    $action Fixed public route action.
	 * @param array     $payload Typed public input.
	 * @param TQH_Actor $actor Actual session identity.
	 * @param string    $key Stable operation identity, empty for reads.
	 * @return array|WP_Error Actual safe result.
	 */
	public static function tqh_request( string $action, array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		if ( 'visits-read' === $action ) {
			TQH_Bookings::tqh_keys( $payload, array( 'section', 'filters', 'limit', 'offset' ) );
			TQH_Data::tqh_require( is_string( $payload['section'] ) && is_array( $payload['filters'] ) && is_int( $payload['limit'] ) && is_int( $payload['offset'] ) );
			return self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_page( $unit, $payload, $actor ) );
		}
		TQH_Bookings::tqh_keys( $payload, array( 'operation', 'input' ), 'visits-verification' === $action ? array( 'action', 'code' ) : array() );
		TQH_Data::tqh_require( is_string( $payload['operation'] ) && is_array( $payload['input'] ) );
		if ( 'visits-preview' === $action ) {
			return self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_preview( $unit, $payload['operation'], $payload['input'], $actor ) );
		}
		if ( 'visits-verification' === $action ) {
			return self::tqh_verification( $payload, $actor, $key );
		}
		TQH_Data::tqh_require( 'visits-mutate' === $action && isset( self::TQH_COMMANDS[ $payload['operation'] ] ) );
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( self::TQH_COMMANDS[ $payload['operation'] ], $payload['input'], $actor, $key );
		return $result instanceof WP_Error ? $result : self::tqh_receipt( $result, $actor );
	}

	/**
	 * Reads only actual current owned appointments or the fixed visit families.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Consistent snapshot.
	 * @param array            $payload Exact section, filters and page.
	 * @param TQH_Actor        $actor Actual current reader.
	 * @return array Safe current page.
	 */
	private static function tqh_page( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		if ( 'bookings' !== $payload['section'] ) {
			$page = TQH_Visit_Model::tqh_page( $unit, $payload['section'], $payload['filters'], $actor, $payload['limit'], $payload['offset'] );
			foreach ( $page['items'] as &$item ) {
				if ( isset( $item['currency'] ) && '' !== $item['currency'] ) {
					$item['currency_exponent'] = TQH_Pricing::tqh_known_currency_exponent( $item['currency'] );
				}
			}
			unset( $item );
			return $page;
		}
		TQH_Bookings::tqh_keys( $payload['filters'], array( 'customer_id' ) );
		$customer = TQH_Visit_Values::tqh_customer( $unit, TQH_Visit_Values::tqh_int( $payload['filters']['customer_id'] ), $actor );
		TQH_Visit_Values::tqh_int( $payload['limit'], 1, 100 );
		TQH_Visit_Values::tqh_int( $payload['offset'], 0, 100000 );
		$filters = array(
			'customer_id' => $customer['id'],
			'status'      => 'scheduled',
			'archived'    => 0,
			'order_by'    => 'id',
			'order'       => 'DESC',
		);
		$items   = array();
		foreach ( $unit->tqh_find_records( 'booking', $filters, $payload['limit'], $payload['offset'] ) as $row ) {
			$item               = TQH_Bookings::tqh_projection( $unit, TQH_Bookings::tqh_access( $unit, 'booking', $row['id'], $actor ) );
			$item['service_id'] = $row['data']['service_id'];
			$item['staff_id']   = $row['data']['staff_id'];
			$item['redemption'] = $row['data']['package_redemption_id'] ?? 0;
			$items[]            = $item;
		}
		return array(
			'items'  => $items,
			'limit'  => $payload['limit'],
			'offset' => $payload['offset'],
			'total'  => $unit->tqh_count_records( 'booking', $filters ),
		);
	}

	/**
	 * Reuses the actual current compilers without accepting caller totals.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Consistent snapshot.
	 * @param string           $operation Fixed preview operation.
	 * @param array            $input Actual strict choices.
	 * @param TQH_Actor        $actor Actual selecting identity.
	 * @return array Actual complete review.
	 */
	private static function tqh_preview( TQH_Unit_Of_Work $unit, string $operation, array $input, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( in_array( $operation, array( 'cart-review', 'series-preview', 'compound-preview' ), true ) );
		return TQH_Visit_API::tqh_preview( $unit, $operation, $input, $actor );
	}

	/**
	 * Derives a verification scope only from a fresh actual complete group review.
	 *
	 * @since 1.0.0
	 * @param array     $payload Fixed review operation, input and verification action.
	 * @param TQH_Actor $actor Actual current owner.
	 * @param string    $key Stable issue/check identity.
	 * @return array|WP_Error Actual required status, queued code or verified proof.
	 */
	private static function tqh_verification( array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		TQH_Data::tqh_require( in_array( $payload['action'] ?? '', array( 'status', 'issue', 'check' ), true ) );
		$context = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $payload, $actor ): array {
				$review     = self::tqh_preview( $unit, $payload['operation'], $payload['input'], $actor );
				$selections = match ( $payload['operation'] ) {
					'cart-review' => array_column( array_column( $review['items'], 'quote' ), 'selection' ),
					'series-preview' => array_column( $review['occurrences'], 'selection' ),
					'compound-preview' => array_column( $review['compiled']['components'], 'selection' ),
				};
				TQH_Data::tqh_require( array() !== $selections );
				$customer = TQH_Visit_Values::tqh_customer( $unit, $selections[0]['customer_id'], $actor );
				$scope    = TQH_Booking_Policy::tqh_group_verification_scope( $selections, $actor );
				$policy   = TQH_Booking_Policy::tqh_current( $unit );
				return array(
					'customer_id' => $customer['id'],
					'scope'       => $scope,
					'required'    => TQH_Customer_Verification::tqh_required( $unit, $customer, $policy['data']['email_verification'], $scope ),
				);
			}
		);
		if ( $context instanceof WP_Error || 'status' === $payload['action'] || ! $context['required'] ) {
			return $context instanceof WP_Error ? $context : array( 'required' => $context['required'] );
		}
		if ( 'issue' === $payload['action'] ) {
			return TQH_Customer_Verification::tqh_issue( $context['customer_id'], $context['scope'], $actor, $key );
		}
		TQH_Data::tqh_require( is_string( $payload['code'] ?? null ) );
		return TQH_Customer_Verification::tqh_verify( $context['customer_id'], $context['scope'], $payload['code'], $actor, $key );
	}

	/**
	 * Adds current authorized booking/payment facts to a committed receipt.
	 *
	 * Read failure cannot turn an already committed mutation into a failed save.
	 *
	 * @since 1.0.0
	 * @param array     $result Actual committed domain result.
	 * @param TQH_Actor $actor Actual current owner.
	 * @return array Safe receipt and actual account collection scope.
	 */
	private static function tqh_receipt( array $result, TQH_Actor $actor ): array {
		$receipt                     = TQH_Visit_API::tqh_receipt( $result );
		$details                     = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $receipt, $actor ): array {
				$bookings = array();
				foreach ( $receipt['records'] as $row ) {
					if ( 'booking' === $row['type'] ) {
						$bookings[] = TQH_Bookings::tqh_projection( $unit, TQH_Bookings::tqh_access( $unit, 'booking', $row['id'], $actor ) );
					}
				}
				return array( 'bookings' => $bookings );
			}
		);
		$receipt['bookings']         = $details instanceof WP_Error ? array() : $details['bookings'];
		$receipt['refresh_required'] = $details instanceof WP_Error;
		return $receipt;
	}
}
