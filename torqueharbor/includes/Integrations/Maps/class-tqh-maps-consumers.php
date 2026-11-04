<?php
/**
 * Fixed Maps preparation envelopes for native and account quote consumers.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Retains exact prepared quote payloads without running provider work on retries.
 *
 * These helpers run outside units. Envelopes grant no domain authorization.
 *
 * @since 1.0.0
 */
final class TQH_Maps_Consumers {
	/**
	 * Prepares actual normalized choices outside the command guard.
	 *
	 * @since 1.0.0
	 * @param array     $selection Actual selected domain values.
	 * @param TQH_Actor $actor Actual current selecting actor.
	 * @return array|WP_Error Prepared selection/state or an actual refusal.
	 */
	public static function tqh_prepare( array $selection, TQH_Actor $actor ): array|WP_Error {
		return TQH_Quote_Maps::tqh_prepare_selection( $selection, $actor );
	}

	/**
	 * Seals one fixed form's original input and exact prepared command payload.
	 *
	 * No expiration blocks receipt replay; the actual quote proof expires normally.
	 *
	 * @since 1.0.0
	 * @param string    $operation Literal selected consumer operation.
	 * @param array     $original Original exact typed request values.
	 * @param array     $payload Exact prepared domain command payload.
	 * @param TQH_Actor $actor Actual current actor.
	 * @param string    $key Original operation identity.
	 * @return string Signed envelope, without any provider credential.
	 */
	public static function tqh_seal( string $operation, array $original, array $payload, TQH_Actor $actor, string $key ): string {
		self::tqh_operation( $operation );
		TQH_Data::tqh_require( 16 <= strlen( $key ) && 128 >= strlen( $key ) );
		$body = TQH_Data::tqh_json(
			array(
				'version'   => 1,
				'operation' => $operation,
				'original'  => hash( 'sha256', TQH_Data::tqh_json( $original ) ),
				'actor'     => hash( 'sha256', $actor->tqh_identity() ),
				'key'       => hash( 'sha256', $key ),
				'payload'   => $payload,
			)
		);
		TQH_Data::tqh_require( 262144 >= strlen( $body ) );
		return bin2hex( $body ) . '.' . hash_hmac( 'sha256', $body, wp_salt( 'auth' ) );
	}

	/**
	 * Opens only the same actor, input and operation's original prepared payload.
	 *
	 * @since 1.0.0
	 * @param string    $encoded Original signed preparation envelope.
	 * @param string    $operation Literal selected consumer operation.
	 * @param array     $original Original exact typed request values.
	 * @param TQH_Actor $actor Actual current actor.
	 * @param string    $key Original operation identity.
	 * @return array Exact original prepared command payload.
	 */
	public static function tqh_open( string $encoded, string $operation, array $original, TQH_Actor $actor, string $key ): array {
		self::tqh_operation( $operation );
		TQH_Data::tqh_require( 524353 >= strlen( $encoded ) && 1 === substr_count( $encoded, '.' ) );
		list( $body, $signature ) = explode( '.', $encoded, 2 );
		TQH_Data::tqh_require( 0 === strlen( $body ) % 2 && 1 === preg_match( '/^[a-f0-9]+$/D', $body ) );
		$body = hex2bin( $body );
		TQH_Data::tqh_require( is_string( $body ) && 262144 >= strlen( $body ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $signature ) && hash_equals( hash_hmac( 'sha256', $body, wp_salt( 'auth' ) ), $signature ) );
		$value = json_decode( $body, true, 32 );
		TQH_Data::tqh_require( JSON_ERROR_NONE === json_last_error() && is_array( $value ) && 6 === count( $value ) && 1 === ( $value['version'] ?? null ) && ( $value['operation'] ?? null ) === $operation && is_array( $value['payload'] ?? null ) );
		foreach ( array(
			'original' => TQH_Data::tqh_json( $original ),
			'actor'    => $actor->tqh_identity(),
			'key'      => $key,
		) as $field => $actual ) {
			TQH_Data::tqh_require( is_string( $value[ $field ] ?? null ) && hash_equals( hash( 'sha256', $actual ), $value[ $field ] ) );
		}
		return $value['payload'];
	}

	/**
	 * Refuses arbitrary command names or extension callbacks.
	 *
	 * @since 1.0.0
	 * @param string $operation Literal consumer purpose.
	 * @return void
	 */
	private static function tqh_operation( string $operation ): void {
		TQH_Data::tqh_require( in_array( $operation, array( 'native.booking.quote', 'native.rental.quote', 'portal.reschedule.quote', 'portal.rental.quote' ), true ) );
	}
	/**
	 * Reads only the two fixed opaque native preparation controls.
	 *
	 * Native controllers validate their existing role and nonce before this call.
	 *
	 * @since 1.0.0
	 * @param string $name Literal native envelope control.
	 * @return string Original signed bytes or an absent value.
	 */
	public static function tqh_native_token( string $name ): string {
		TQH_Data::tqh_require( in_array( $name, array( 'tqh_maps_prepared', 'tqh_rental_maps_prepared' ), true ) );
		$value = filter_input(
			INPUT_POST,
			$name,
			FILTER_VALIDATE_REGEXP,
			array(
				'options' => array( 'regexp' => '/^[a-f0-9]+\.[a-f0-9]{64}$/D' ),
				'flags'   => FILTER_REQUIRE_SCALAR,
			)
		);
		TQH_Data::tqh_require( null === $value || ( is_string( $value ) && 524353 >= strlen( $value ) ) );
		return $value ?? '';
	}
	/**
	 * Validates a bounded list of proof strings without invoking WordPress.
	 *
	 * @since 1.0.0
	 * @param array  $rows Exact ordinal or cart-item proof rows.
	 * @param string $identity Literal ordinal or item_id key.
	 * @return array Positive identity to proof string; no domain choices are accepted.
	 */
	public static function tqh_proof_rows( array $rows, string $identity ): array {
		TQH_Data::tqh_require( in_array( $identity, array( 'ordinal', 'item_id' ), true ) && array_is_list( $rows ) && 100 >= count( $rows ) );
		$result = array();
		foreach ( $rows as $row ) {
			TQH_Data::tqh_require( is_array( $row ) && 2 === count( $row ) && is_int( $row[ $identity ] ?? null ) && 0 < $row[ $identity ] && is_string( $row['proof'] ?? null ) && 8192 >= strlen( $row['proof'] ) && ! isset( $result[ $row[ $identity ] ] ) );
			$result[ $row[ $identity ] ] = $row['proof'];
		}
		return $result;
	}
	/**
	 * Prepares fixed selected grouped-visit inputs outside every domain unit.
	 *
	 * @since 1.0.0
	 * @param string    $operation Literal selected visit preview or command purpose.
	 * @param array     $input Original typed current record/choice input.
	 * @param TQH_Actor $actor Actual current owner or manager.
	 * @return array|WP_Error Exact proof-bearing payload for a separate preview/write.
	 */
	public static function tqh_prepare_visit( string $operation, array $input, TQH_Actor $actor ): array|WP_Error {
		try {
			TQH_Data::tqh_require( in_array( $operation, array( 'series-preview', 'compound-preview', 'compound-reschedule-preview', 'cart.discount.apply', 'waitlist.offer', 'waitlist.accept' ), true ) );
			if ( str_starts_with( $operation, 'compound-' ) && ( ! method_exists( 'TQH_Quotes', 'tqh_maps_seed_in_unit' ) || ! method_exists( 'TQH_Quote_Maps', 'tqh_prepare_compound_selection' ) ) ) {
				return new WP_Error( 'tqh_maps_consumer_dependency', __( 'Mobile visit review is unavailable. Contact the service team.', 'torqueharbor' ), array( 'status' => 503 ) );
			}
			$seeds = tqh_plugin()->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $operation, $input, $actor ): array {
					if ( 'series-preview' === $operation ) {
						TQH_Bookings::tqh_keys( $input, array( 'specification', 'selection', 'alternatives' ) );
						TQH_Data::tqh_require( is_array( $input['specification'] ) && is_array( $input['selection'] ) && is_array( $input['alternatives'] ) );
						return TQH_Recurrence::tqh_maps_seeds_in_unit( $unit, $input['specification'], $input['selection'], $input['alternatives'], $actor );
					}
					if ( in_array( $operation, array( 'compound-preview', 'compound-reschedule-preview' ), true ) ) {
						$replacement = 'compound-reschedule-preview' === $operation;
						TQH_Bookings::tqh_keys( $input, $replacement ? array( 'id', 'revision', 'definition_id', 'definition_revision', 'choices' ) : array( 'definition_id', 'definition_revision', 'choices' ) );
						TQH_Data::tqh_require( is_array( $input['choices'] ) );
						$context = $replacement ? TQH_Compound_Booking::tqh_maps_context_in_unit( $unit, TQH_Visit_Values::tqh_int( $input['id'] ), TQH_Visit_Values::tqh_int( $input['revision'] ), $actor ) : array(
							'booking'  => null,
							'capacity' => null,
						);
						return TQH_Compound_Visits::tqh_maps_seeds_in_unit( $unit, TQH_Visit_Values::tqh_int( $input['definition_id'] ), TQH_Visit_Values::tqh_int( $input['definition_revision'] ), $input['choices'], $actor, $context['booking'], $context['capacity'] );
					}
					if ( 'cart.discount.apply' === $operation ) {
						return TQH_Cart::tqh_maps_seeds_in_unit( $unit, $input, $actor );
					}
					return array( array( 'selection' => TQH_Waitlist::tqh_maps_seed_in_unit( $unit, $operation, $input, $actor ) ) );
				}
			);
			if ( $seeds instanceof WP_Error ) {
				return $seeds;
			}
			$proofs  = array();
			$choices = array();
			foreach ( $seeds as $seed ) {
				$prepared = isset( $seed['booking'] ) ? TQH_Quote_Maps::tqh_prepare_compound_selection( $seed['selection'], $actor, $seed['booking'], $seed['capacity'], $seed['key'] ) : self::tqh_prepare( $seed['selection'], $actor );
				if ( $prepared instanceof WP_Error ) {
					return $prepared;
				}
				$proof = $prepared['selection']['maps_proof'] ?? '';
				if ( str_starts_with( $operation, 'compound-' ) ) {
					$choices[] = array(
						'key'       => $seed['key'],
						'selection' => $prepared['selection'],
					);
				} elseif ( str_starts_with( $operation, 'waitlist.' ) ) {
					$input['maps_proof'] = $proof;
				} else {
					$identity = 'series-preview' === $operation ? 'ordinal' : 'item_id';
					$proofs[] = array(
						$identity => $seed[ $identity ],
						'proof'   => $proof,
					);
				}
			}
			if ( str_starts_with( $operation, 'compound-' ) ) {
				$input['choices'] = $choices;
			} elseif ( ! str_starts_with( $operation, 'waitlist.' ) ) {
				$input['maps_proofs'] = $proofs;
			}
			return $input;
		} catch ( TQH_Domain_Exception $failure ) {
			return $failure->tqh_error();
		}
	}
}
