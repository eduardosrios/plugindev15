<?php
/**
 * Independent multi-visit carts using actual shared quote and booking producers.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Commits all reviewed visits or lets the shared guard roll the attempt back.
 *
 * @since 1.0.0
 */
final class TQH_Cart {
	/**
	 * Trusted D11 preparation/consumption, registered outside every unit.
	 *
	 * @var array|null
	 */
	private static ?array $tqh_discount = null;

	/**
	 * Registers the actual D11 same-unit discount adapter once.
	 *
	 * Preparation returns items plus an opaque typed receipt; consumption occurs
	 * after every booking succeeds. Both callbacks must be callback-free domain
	 * code using the supplied unit. No browser can register executable code.
	 *
	 * @since 1.0.0
	 * @param callable $prepare Actual quote/discount preparation.
	 * @param callable $consume Actual guarded counter/voucher consumption.
	 * @return void
	 * @throws LogicException When a consumer was already registered.
	 */
	public static function tqh_register_discount( callable $prepare, callable $consume ): void {
		if ( null !== self::$tqh_discount ) {
			throw new LogicException( 'Register the actual cart discount consumer once.' );
		}
		self::$tqh_discount = array(
			'prepare' => $prepare,
			'consume' => $consume,
		);
	}

	/**
	 * Registers fixed cart operations.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared dispatcher.
	 * @return void
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array(
			'create'         => 'tqh_create',
			'item.save'      => 'tqh_save_item',
			'item.remove'    => 'tqh_remove_item',
			'discount.apply' => 'tqh_apply_discount',
			'checkout'       => 'tqh_checkout',
		) as $command => $method ) {
			$bus->tqh_register( 'cart.' . $command, array( __CLASS__, $method ), array( 'TQH_Visit_Values', 'tqh_authorize' ) );
		}
	}

	/**
	 * Creates one distinct owned draft; creation alone never holds capacity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact customer_id.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Persisted empty draft.
	 */
	public static function tqh_create( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'customer_id' ) );
		$customer = TQH_Visit_Values::tqh_customer( $unit, TQH_Visit_Values::tqh_int( $payload['customer_id'] ), $actor );
		return $unit->tqh_save_record(
			'visit_cart',
			array(
				'owner_id'    => $customer['owner_id'],
				'customer_id' => $customer['id'],
				'label'       => TQH_Guarded_Messages::tqh_get( 'Service visits', 'torqueharbor' ),
				'status'      => 'draft',
				'data'        => array(
					'item_ids'      => array(),
					'review_digest' => null,
				),
			)
		);
	}

	/**
	 * Stores an actual quoted item with independent intake and current identity.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact cart/item revisions and quoted booking payload.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Refreshed draft and exact item.
	 */
	public static function tqh_save_item( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'item_id', 'item_revision', 'booking' ) );
		$cart = self::tqh_draft( $unit, $payload, $actor );
		TQH_Data::tqh_require( is_array( $payload['booking'] ) );
		$item_id       = TQH_Visit_Values::tqh_int( $payload['item_id'], 0 );
		$item_revision = TQH_Visit_Values::tqh_int( $payload['item_revision'], 0 );
		$current       = self::tqh_item_quote( $unit, $payload['booking'], $actor );
		TQH_Data::tqh_require( $current['quote']['customer_id'] === $cart['customer_id'] );
		$old = 0 < $item_id ? $unit->tqh_get_record( 'cart_item', $item_id ) : null;
		TQH_Data::tqh_require( 0 === $item_id ? 0 === $item_revision && 100 > count( $cart['data']['item_ids'] ) : null !== $old && $item_revision === $old['revision'] && $old['parent_id'] === $cart['id'] && 'draft' === $old['status'] && in_array( $item_id, $cart['data']['item_ids'], true ) );
		$values = array(
			'parent_id'    => $cart['id'],
			'owner_id'     => $cart['owner_id'],
			'customer_id'  => $cart['customer_id'],
			'vehicle_id'   => $current['quote']['vehicle_id'],
			'location_id'  => $current['quote']['location_id'],
			'staff_id'     => $current['snapshot']['selection']['staff_id'],
			'label'        => $current['quote']['label'],
			'currency'     => $current['quote']['currency'],
			'amount_minor' => $current['quote']['amount_minor'],
			'start_at'     => $current['quote']['start_at'],
			'end_at'       => $current['quote']['end_at'],
			'status'       => 'draft',
			'data'         => array(
				'booking'    => $payload['booking'],
				'selection'  => $current['snapshot']['selection'],
				'service_id' => $current['snapshot']['selection']['service_id'],
				'pricing'    => $current['snapshot']['pricing'],
				'checkout'   => $current['snapshot']['checkout'],
				'agreement'  => $current['snapshot']['agreement'],
				'booking_id' => 0,
			),
		);
		if ( 0 < $item_id ) {
			$values['id'] = $item_id;
		}
		$item = $unit->tqh_save_record( 'cart_item', $values, 0 < $item_id ? $item_revision : null );
		$data = $cart['data'];
		if ( 0 === $item_id ) {
			$data['item_ids'][] = $item['id'];
		}
		$data['review_digest'] = null;
		$cart                  = $unit->tqh_save_record(
			'visit_cart',
			array(
				'id'   => $cart['id'],
				'data' => $data,
			),
			$cart['revision']
		);
		return array(
			'cart' => $cart,
			'item' => $item,
		);
	}

	/**
	 * Removes one exact draft item without destroying its retained history.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact draft and item revisions.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Updated cart.
	 */
	public static function tqh_remove_item( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'item_id', 'item_revision' ) );
		$cart = self::tqh_draft( $unit, $payload, $actor );
		$item = $unit->tqh_get_record( 'cart_item', TQH_Visit_Values::tqh_int( $payload['item_id'] ) );
		TQH_Data::tqh_require( null !== $item && TQH_Visit_Values::tqh_int( $payload['item_revision'] ) === $item['revision'] && $item['parent_id'] === $cart['id'] && 'draft' === $item['status'] && in_array( $item['id'], $cart['data']['item_ids'], true ) );
		$unit->tqh_save_record(
			'cart_item',
			array(
				'id'     => $item['id'],
				'status' => 'removed',
			),
			$item['revision']
		);
		$data                  = $cart['data'];
		$data['item_ids']      = array_values( array_diff( $data['item_ids'], array( $item['id'] ) ) );
		$data['review_digest'] = null;
		return $unit->tqh_save_record(
			'visit_cart',
			array(
				'id'   => $cart['id'],
				'data' => $data,
			),
			$cart['revision']
		);
	}

	/**
	 * Resolves one strict current draft.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $payload Actual id/revision.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Actual draft.
	 */
	private static function tqh_draft( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$cart = TQH_Visit_Values::tqh_owned( $unit, 'visit_cart', TQH_Visit_Values::tqh_int( $payload['id'] ), $actor, TQH_Visit_Values::tqh_int( $payload['revision'] ) );
		TQH_Data::tqh_require( 'draft' === $cart['status'] );
		return $cart;
	}

	/**
	 * Reissues real current quotes before a cart coupon can enter its review.
	 *
	 * Each child retains its original intake, tip, symptoms and agreement choices.
	 * All children change together or the existing guard rolls everything back.
	 * Old issued quotes remain historical intents; this operation reserves nothing.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded cart update.
	 * @param array            $payload Exact id, revision and optional empty discount_code.
	 * @param TQH_Actor        $actor Actual current owner or manager.
	 * @return array Current draft and genuinely refreshed child records.
	 */
	public static function tqh_apply_discount( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'discount_code' ), array( 'maps_proofs' ) );
		TQH_Data::tqh_require( is_array( $payload['maps_proofs'] ?? array() ) );
		$proofs = TQH_Maps_Consumers::tqh_proof_rows( $payload['maps_proofs'] ?? array(), 'item_id' );
		$cart   = self::tqh_draft( $unit, $payload, $actor );
		$code   = $payload['discount_code'];
		TQH_Data::tqh_require( array() === array_diff( array_keys( $proofs ), $cart['data']['item_ids'] ) );
		TQH_Data::tqh_require( is_string( $code ) && ( '' === $code || 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $code ) ) && 0 < count( $cart['data']['item_ids'] ) && 100 >= count( $cart['data']['item_ids'] ) );
		$items = array();
		foreach ( $cart['data']['item_ids'] as $id ) {
			$item = $unit->tqh_get_record( 'cart_item', $id );
			TQH_Data::tqh_require( null !== $item && 0 === $item['archived'] && 'draft' === $item['status'] && $item['parent_id'] === $cart['id'] && $item['customer_id'] === $cart['customer_id'] );
			$booking  = $item['data']['booking'];
			$original = $unit->tqh_get_record( 'quote', $booking['quote_id'] );
			TQH_Data::tqh_require( null !== $original && 0 === $original['archived'] && 'issued' === $original['status'] && $original['revision'] === $booking['quote_revision'] && $original['customer_id'] === $cart['customer_id'] && hash_equals( $original['data']['actor_digest'], $actor->tqh_identity() ) );
			$selection                 = $original['data']['selection'];
			$selection['coupon_code']  = $code;
			$selection['maps_proof']   = $proofs[ $id ] ?? ( $selection['maps_proof'] ?? '' );
			$quote                     = TQH_Quotes::tqh_create( $unit, array( 'selection' => $selection ), $actor );
			$booking['quote_id']       = $quote['id'];
			$booking['quote_revision'] = $quote['revision'];
			$saved                     = self::tqh_save_item(
				$unit,
				array(
					'id'            => $cart['id'],
					'revision'      => $cart['revision'],
					'item_id'       => $item['id'],
					'item_revision' => $item['revision'],
					'booking'       => $booking,
				),
				$actor
			);
			$cart                      = $saved['cart'];
			$items[]                   = $saved['item'];
		}
		return array(
			'cart'  => $cart,
			'items' => $items,
		);
	}

	/**
	 * Validates an exact child booking payload using the actual shared quote.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing unit.
	 * @param array            $item Typed child payload.
	 * @param TQH_Actor        $actor Actual identity.
	 * @return array Current quote evaluation.
	 */
	public static function tqh_item_quote( TQH_Unit_Of_Work $unit, array $item, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $item, array( 'quote_id', 'quote_revision' ), array( 'tip_minor', 'booking_answers', 'symptoms' ) );
		$current = TQH_Quotes::tqh_assert_current( $unit, TQH_Visit_Values::tqh_int( $item['quote_id'] ), TQH_Visit_Values::tqh_int( $item['quote_revision'] ), $actor );
		TQH_Data::tqh_require( in_array( $current['evaluation']['service']['data']['mode'], array( 'appointment', 'session' ), true ) && is_array( $item['booking_answers'] ?? array() ) );
		TQH_Money::tqh_integer( $item['tip_minor'] ?? 0 );
		TQH_Visit_Values::tqh_text( $item['symptoms'] ?? '' );
		return $current;
	}

	/**
	 * Reviews exact item totals without rounding the combined taxes again.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing current read/write unit.
	 * @param array            $cart Actual owned draft.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @param string           $code Explicit code whose actual resulting prices must be reviewed.
	 * @return array Safe itemized totals, exact digest and joint availability.
	 */
	public static function tqh_review_in_unit( TQH_Unit_Of_Work $unit, array $cart, TQH_Actor $actor, string $code = '' ): array {
		TQH_Data::tqh_require( 'draft' === $cart['status'] && 0 < count( $cart['data']['item_ids'] ) && 100 >= count( $cart['data']['item_ids'] ) );
		TQH_Visit_Values::tqh_customer( $unit, $cart['customer_id'], $actor );
		$items     = array();
		$requests  = array();
		$totals    = array(
			'subtotal_minor'   => 0,
			'discount_minor'   => 0,
			'net_minor'        => 0,
			'tax_minor'        => 0,
			'gross_minor'      => 0,
			'prepayment_minor' => 0,
			'tip_minor'        => 0,
		);
		$currency  = null;
		$methods   = array( 'offline', 'online' );
		$quote_ids = array();
		$code      = TQH_Visit_Values::tqh_text( $code, 190 );
		$originals = array();
		foreach ( $cart['data']['item_ids'] as $id ) {
			$item = $unit->tqh_get_record( 'cart_item', $id );
			TQH_Data::tqh_require( null !== $item && $item['parent_id'] === $cart['id'] && $item['customer_id'] === $cart['customer_id'] && 'draft' === $item['status'] );
			$originals[] = $item['data']['booking'];
		}
		$prepared = $originals;
		$receipt  = null;
		if ( '' !== $code ) {
			if ( null === self::$tqh_discount ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_cart_discount', TQH_Guarded_Messages::tqh_get( 'Discount validation is unavailable. No code was applied.', 'torqueharbor' ) );
			}
			$discount = ( self::$tqh_discount['prepare'] )( $unit, $originals, $code, $actor );
			TQH_Data::tqh_require( is_array( $discount ) && is_array( $discount['items'] ?? null ) && array_is_list( $discount['items'] ) && count( $discount['items'] ) === count( $originals ) && is_array( $discount['receipt'] ?? null ) );
			$prepared = $discount['items'];
			$receipt  = $discount['receipt'];
		}
		foreach ( $cart['data']['item_ids'] as $index => $id ) {
			$item = $unit->tqh_get_record( 'cart_item', $id );
			TQH_Data::tqh_require( null !== $item && $item['parent_id'] === $cart['id'] && $item['customer_id'] === $cart['customer_id'] && 'draft' === $item['status'] );
			$original = self::tqh_item_quote( $unit, $item['data']['booking'], $actor );
			$current  = self::tqh_item_quote( $unit, $prepared[ $index ], $actor );
			TQH_Data::tqh_require( $original['snapshot']['selection'] === $current['snapshot']['selection'] && $original['snapshot']['checkout']['payment_mode'] === $current['snapshot']['checkout']['payment_mode'] );
			foreach ( array(
				'booking_answers' => array(),
				'symptoms'        => '',
				'tip_minor'       => 0,
			) as $key => $default ) {
				TQH_Data::tqh_require( ( $originals[ $index ][ $key ] ?? $default ) === ( $prepared[ $index ][ $key ] ?? $default ) );
			}
			TQH_Data::tqh_require( $current['quote']['customer_id'] === $cart['customer_id'] && ! in_array( $current['quote']['id'], $quote_ids, true ) );
			$quote_ids[] = $current['quote']['id'];
			$snapshot    = $current['snapshot'];
			$currency  ??= $current['quote']['currency'];
			TQH_Data::tqh_require( $currency === $current['quote']['currency'] );
			foreach ( array( 'subtotal_minor', 'discount_minor', 'net_minor', 'tax_minor', 'gross_minor' ) as $key ) {
				$totals[ $key ] = TQH_Money::tqh_add( $totals[ $key ], $snapshot['pricing']['known_charges'][ $key ] );
			}
			$totals['prepayment_minor'] = TQH_Money::tqh_add( $totals['prepayment_minor'], $snapshot['checkout']['prepayment_minor'] );
			$totals['tip_minor']        = TQH_Money::tqh_add( $totals['tip_minor'], $item['data']['booking']['tip_minor'] ?? 0 );
			$allowed                    = $current['evaluation']['service']['data']['payment_methods'] ?? array( $snapshot['checkout']['payment_mode'] );
			TQH_Data::tqh_require( is_array( $allowed ) && array_is_list( $allowed ) && array() === array_diff( $allowed, array( 'offline', 'online' ) ) && in_array( $snapshot['checkout']['payment_mode'], $allowed, true ) );
			$methods    = array_values( array_intersect( $methods, $allowed, array( $snapshot['checkout']['payment_mode'] ) ) );
			$requests[] = TQH_Quote_Availability::tqh_request( $current['evaluation'] );
			$items[]    = array(
				'id'       => $item['id'],
				'revision' => $item['revision'],
				'booking'  => $prepared[ $index ],
				'quote'    => TQH_Quotes::tqh_projection( $current['quote'] ),
			);
		}
		$plan             = TQH_Availability_Planner::tqh_plan( $unit, $requests, gmdate( 'Y-m-d H:i:s' ) );
		$review           = array(
			'cart_id'                 => $cart['id'],
			'cart_revision'           => $cart['revision'],
			'items'                   => $items,
			'currency'                => $currency,
			'totals'                  => $totals,
			'payment_methods'         => $methods,
			'discount_code'           => $code,
			'verification_scope'      => TQH_Booking_Policy::tqh_group_verification_scope( array_column( array_column( $items, 'quote' ), 'selection' ), $actor ),
			'discount_receipt_digest' => null === $receipt ? null : TQH_Visit_Values::tqh_digest( $receipt ),
			'availability'            => array(
				'state'  => $plan['state'],
				'reason' => $plan['reason'],
			),
		);
		$review['digest'] = TQH_Visit_Values::tqh_digest( $review );
		return $review;
	}

	/**
	 * Commits the reviewed complete selection through the actual D05 producer.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $payload Exact draft id/revision, review digest, mode and code.
	 * @param TQH_Actor        $actor Actual owner/manager.
	 * @return array Submitted cart and actual child booking projections.
	 */
	public static function tqh_checkout( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'review_digest', 'payment_method', 'discount_code' ) );
		$cart   = self::tqh_draft( $unit, $payload, $actor );
		$code   = TQH_Visit_Values::tqh_text( $payload['discount_code'], 190 );
		$review = self::tqh_review_in_unit( $unit, $cart, $actor, $code );
		TQH_Data::tqh_require( is_string( $payload['review_digest'] ) && hash_equals( $review['digest'], $payload['review_digest'] ) && 'available' === $review['availability']['state'] && in_array( $payload['payment_method'], $review['payment_methods'], true ) );
		$items    = array_column( $review['items'], 'booking' );
		$discount = null;
		if ( '' !== $code ) {
			if ( null === self::$tqh_discount ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_cart_discount', TQH_Guarded_Messages::tqh_get( 'Discount validation is unavailable. No code was applied.', 'torqueharbor' ) );
			}
			$originals = array();
			foreach ( $cart['data']['item_ids'] as $id ) {
				$originals[] = $unit->tqh_get_record( 'cart_item', $id )['data']['booking'];
			}
			$discount = ( self::$tqh_discount['prepare'] )( $unit, $originals, $code, $actor );
			TQH_Data::tqh_require( is_array( $discount ) && ( $discount['items'] ?? null ) === $items && is_array( $discount['receipt'] ?? null ) && hash_equals( $review['discount_receipt_digest'], TQH_Visit_Values::tqh_digest( $discount['receipt'] ) ) );
		}
		$bookings = self::tqh_book_group_in_unit( $unit, $items, $actor );
		if ( null !== $discount ) {
			( self::$tqh_discount['consume'] )( $unit, $discount['receipt'], $bookings, $actor );
		}
		foreach ( $review['items'] as $index => $reviewed ) {
			$item               = $unit->tqh_get_record( 'cart_item', $reviewed['id'] );
			$data               = $item['data'];
			$data['booking_id'] = $bookings[ $index ]['id'];
			$unit->tqh_save_record(
				'cart_item',
				array(
					'id'     => $item['id'],
					'status' => 'submitted',
					'data'   => $data,
				),
				$item['revision']
			);
		}
		$data                   = $cart['data'];
		$data['review_digest']  = $review['digest'];
		$data['payment_method'] = $payload['payment_method'];
		$data['booking_ids']    = array_column( $bookings, 'id' );
		$data['review']         = $review;
		$cart                   = $unit->tqh_save_record(
			'visit_cart',
			array(
				'id'           => $cart['id'],
				'status'       => 'submitted',
				'currency'     => $review['currency'],
				'amount_minor' => $review['totals']['gross_minor'],
				'data'         => $data,
			),
			$cart['revision']
		);
		TQH_Visit_Values::tqh_event( $unit, $cart, 'cart.submitted', $actor );
		return array(
			'cart'     => $cart,
			'bookings' => array_map( static fn( array $booking ): array => TQH_Bookings::tqh_projection( $unit, $booking ), $bookings ),
		);
	}

	/**
	 * Calls the real group producer and verifies ordered actual persisted rows.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guard.
	 * @param array            $items Exact child booking payloads.
	 * @param TQH_Actor        $actor Actual identity, never elevated.
	 * @return array Actual current booking records.
	 */
	public static function tqh_book_group_in_unit( TQH_Unit_Of_Work $unit, array $items, TQH_Actor $actor ): array {
		if ( ! method_exists( 'TQH_Bookings', 'tqh_create_group_in_unit' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_visit_group', TQH_Guarded_Messages::tqh_get( 'Grouped booking verification is unavailable. No visit was accepted.', 'torqueharbor' ) );
		}
		TQH_Data::tqh_require( array_is_list( $items ) && 0 < count( $items ) && 100 >= count( $items ) );
		$bookings = TQH_Bookings::tqh_create_group_in_unit( $unit, $items, $actor );
		TQH_Data::tqh_require( array_is_list( $bookings ) && count( $items ) === count( $bookings ) );
		foreach ( $bookings as $index => $booking ) {
			TQH_Data::tqh_require( 'booking' === $booking['type'] && $booking === $unit->tqh_get_record( 'booking', $booking['id'] ) && $items[ $index ]['quote_id'] === $booking['data']['quote_id'] );
		}
		return $bookings;
	}
	/**
	 * Reads exact current cart selections for a newly requested coupon review.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual current read unit.
	 * @param array            $payload Exact original id/revision/discount_code input.
	 * @param TQH_Actor        $actor Actual current owner or manager.
	 * @return array Actual item identities and changed selections, without prices.
	 */
	public static function tqh_maps_seeds_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'revision', 'discount_code' ) );
		$cart = self::tqh_draft( $unit, $payload, $actor );
		$code = $payload['discount_code'];
		TQH_Data::tqh_require( is_string( $code ) && ( '' === $code || 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $code ) ) && 0 < count( $cart['data']['item_ids'] ) && 100 >= count( $cart['data']['item_ids'] ) );
		$result = array();
		foreach ( $cart['data']['item_ids'] as $id ) {
			$item = $unit->tqh_get_record( 'cart_item', $id );
			TQH_Data::tqh_require( null !== $item && 0 === $item['archived'] && 'draft' === $item['status'] && $item['parent_id'] === $cart['id'] && $item['customer_id'] === $cart['customer_id'] );
			$booking  = $item['data']['booking'];
			$original = $unit->tqh_get_record( 'quote', $booking['quote_id'] );
			TQH_Data::tqh_require( null !== $original && 0 === $original['archived'] && 'issued' === $original['status'] && $original['revision'] === $booking['quote_revision'] && $original['customer_id'] === $cart['customer_id'] && hash_equals( $original['data']['actor_digest'], $actor->tqh_identity() ) );
			$selection                = $original['data']['selection'];
			$selection['coupon_code'] = $code;
			$result[]                 = array(
				'item_id'   => $id,
				'selection' => $selection,
			);
		}
		return $result;
	}
}
