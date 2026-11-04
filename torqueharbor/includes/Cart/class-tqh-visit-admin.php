<?php
/**
 * Native Catalog and Calendar controls for packages and grouped service visits.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reuses actual related-record controls and guarded commands in the existing shell.
 *
 * @since 1.0.0
 */
final class TQH_Visit_Admin {
	/**
	 * Mounts owned content without replacing shared navigation or styles.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'tqh_admin_render_catalog', array( __CLASS__, 'tqh_render_catalog' ), 20, 2 );
		add_action( 'tqh_admin_render_calendar', array( __CLASS__, 'tqh_render_calendar' ), 20, 2 );
	}

	/**
	 * Reads current safe manager choices in one consistent snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @param TQH_Actor  $actor Actual current manager.
	 * @return array|WP_Error Current records; never customer-facing source data.
	 */
	private static function tqh_context( TQH_Plugin $plugin, TQH_Actor $actor ): array|WP_Error {
		return $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
				$result = array();
				foreach ( array( 'package_definition', 'package_purchase', 'visit_cart', 'cart_item', 'recurrence_series', 'compound_definition', 'waitlist_entry', 'waitlist_offer', 'waitlist_policy', 'service', 'booking', 'quote' ) as $type ) {
					$result[ $type ] = array();
					$rows            = $unit->tqh_find_records(
						$type,
						array(
							'archived' => 0,
							'order_by' => 'id',
							'order'    => 'DESC',
						),
						100
					);
					foreach ( $rows as $row ) {
						if ( 'quote' === $type && ( 'issued' !== $row['status'] || $row['data']['actor_digest'] !== $actor->tqh_identity() ) ) {
							continue;
						}
						if ( 0 < $row['customer_id'] ) {
							$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
							if ( null === $customer || 0 !== $customer['archived'] || 'active' !== $customer['status'] || ! $actor->tqh_can( 'tqh_manage_bookings' ) ) {
								continue;
							}
						}
						$result[ $type ][ self::tqh_token( $row ) ] = $row;
					}
				}
				return $result;
			}
		);
	}

	/**
	 * Binds one readable choice to its exact displayed revision.
	 *
	 * @since 1.0.0
	 * @param array $row Actual current source row.
	 * @return string Human-readable exact revision choice.
	 */
	private static function tqh_token( array $row ): string {
		if ( 'waitlist_offer' === $row['type'] ) {
			return $row['id'] . ':' . $row['revision'] . ' ' . $row['label'] . ' (' . $row['status'] . ') ' . $row['data']['snapshot']['selection']['start_at'] . ' UTC';
		}
		return $row['id'] . ':' . $row['revision'] . ' ' . $row['label'] . ' (' . $row['status'] . ')';
	}

	/**
	 * Defines one current record selector, preserving a useful label.
	 *
	 * @since 1.0.0
	 * @param string $label Visible field label.
	 * @param array  $rows Exact current token-to-record map.
	 * @param bool   $optional Whether a new/empty selection is allowed.
	 * @return array Fixed actual-choice field.
	 */
	private static function tqh_choice( string $label, array $rows, bool $optional = false ): array {
		$choices = array_keys( $rows );
		if ( $optional ) {
			array_unshift( $choices, '' );
		}
		return TQH_Catalog_Values::tqh_enum( $label, $choices, $choices[0] ?? '' );
	}

	/**
	 * Builds fixed useful form fields from actual current records.
	 *
	 * @since 1.0.0
	 * @param array $context Actual coherent manager choices.
	 * @param bool  $catalog Whether to show definition rather than operational forms.
	 * @return array Fixed forms, labels and schemas.
	 */
	private static function tqh_forms( array $context, bool $catalog ): array {
		$integer                  = static fn( string $label, int $initial = 0, int $maximum = PHP_INT_MAX, int $minimum = 0 ): array => TQH_Catalog_Values::tqh_int( $label, $initial, $maximum, $minimum );
		$text                     = static fn( string $label, int $max = 190 ): array => TQH_Catalog_Values::tqh_text( $label, $max );
		$customer                 = $integer( __( 'Customer', 'torqueharbor' ) );
		$customer['record_type']  = 'customer';
		$customer['lookup_scope'] = 'booking';
		$quote                    = self::tqh_choice( __( 'Current quote created by your account', 'torqueharbor' ), $context['quote'] );
		$cart                     = self::tqh_choice( __( 'Service visit cart', 'torqueharbor' ), $context['visit_cart'] );
		$series                   = self::tqh_choice( __( 'Recurring visits', 'torqueharbor' ), $context['recurrence_series'] );
		$purchase                 = self::tqh_choice( __( 'Package purchase', 'torqueharbor' ), $context['package_purchase'] );
		$tip                      = $integer( __( 'Optional tip', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT );
		$tip['money']             = true;
		$entry                    = self::tqh_choice( __( 'Waitlist entry', 'torqueharbor' ), $context['waitlist_entry'] );
		if ( $catalog ) {
			$price          = $integer( __( 'Package price', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT );
			$price['money'] = true;
			$taxes          = TQH_Catalog_Values::tqh_rows(
				__( 'Taxes', 'torqueharbor' ),
				array(
					'code'     => $text( __( 'Tax code', 'torqueharbor' ), 40 ),
					'label'    => $text( __( 'Tax name', 'torqueharbor' ) ),
					'rate_bps' => $integer( __( 'Tax percentage', 'torqueharbor' ), 0, 100000 ),
				),
				30
			);
			$pools          = TQH_Catalog_Values::tqh_rows(
				__( 'Shared entitlement pools', 'torqueharbor' ),
				array(
					'key'          => $text( __( 'Pool key', 'torqueharbor' ), 40 ),
					'label'        => $text( __( 'Pool name', 'torqueharbor' ) ),
					'quantity'     => $integer( __( 'Included visits', 'torqueharbor' ), 1, 10000, 1 ),
					'service_ids'  => TQH_Catalog_Values::tqh_ids( __( 'Eligible services', 'torqueharbor' ), 'service' ),
					'provider_ids' => TQH_Catalog_Values::tqh_ids( __( 'Eligible staff; leave empty for any eligible staff', 'torqueharbor' ), 'resource' ),
				),
				30
			);
			$component      = array(
				'key'               => $text( __( 'Component key', 'torqueharbor' ), 40 ),
				'service'           => self::tqh_choice( __( 'Current service', 'torqueharbor' ), $context['service'] ),
				'mode'              => TQH_Catalog_Values::tqh_enum( __( 'Timing', 'torqueharbor' ), array( 'sequential', 'simultaneous' ), 'sequential' ),
				'after_key'         => $text( __( 'Previous component key; empty for first component', 'torqueharbor' ), 40 ),
				'gap_seconds'       => $integer( __( 'Processing gap', 'torqueharbor' ), 0, 604800 ),
				'hold_resource_ids' => TQH_Catalog_Values::tqh_ids( __( 'Resources occupied during processing', 'torqueharbor' ), 'resource' ),
			);
			return array(
				'packages.definition.save' => array(
					'label'  => __( 'Save a package', 'torqueharbor' ),
					'fields' => array(
						'target'           => self::tqh_choice( __( 'Existing package; empty creates a new package', 'torqueharbor' ), $context['package_definition'], true ),
						'label'            => $text( __( 'Package name', 'torqueharbor' ) ),
						'active'           => TQH_Catalog_Values::tqh_bool( __( 'Available for purchase', 'torqueharbor' ), false ),
						'currency'         => $text( __( 'Currency code', 'torqueharbor' ), 3 ),
						'price_minor'      => $price,
						'tax_mode'         => TQH_Catalog_Values::tqh_enum( __( 'Tax treatment', 'torqueharbor' ), array( 'none', 'exclusive', 'inclusive' ), 'none' ),
						'taxes'            => $taxes,
						'validity_seconds' => $integer( __( 'Validity after actual activation', 'torqueharbor' ), 2592000, 315360000, 60 ),
						'minimum_bookings' => $integer( __( 'Minimum visits selected when purchasing', 'torqueharbor' ), 0, 100 ),
						'maximum_bookings' => $integer( __( 'Maximum visits selected when purchasing', 'torqueharbor' ), 0, 100 ),
						'pools'            => $pools,
						'payment_mode'     => TQH_Catalog_Values::tqh_enum( __( 'Payment method', 'torqueharbor' ), array( 'offline', 'online' ), 'offline' ),
					),
				),
				'compound.definition.save' => array(
					'label'  => __( 'Save a compound service visit', 'torqueharbor' ),
					'fields' => array(
						'target'     => self::tqh_choice( __( 'Existing definition; empty creates a new definition', 'torqueharbor' ), $context['compound_definition'], true ),
						'label'      => $text( __( 'Visit name', 'torqueharbor' ) ),
						'active'     => TQH_Catalog_Values::tqh_bool( __( 'Available for selection', 'torqueharbor' ), false ),
						'components' => TQH_Catalog_Values::tqh_rows( __( 'Ordered service components', 'torqueharbor' ), $component, 30 ),
					),
				),
			);
		}
		return array(
			'compound-preview'            => array(
				'label'  => __( 'Review a complete compound visit', 'torqueharbor' ),
				'fields' => array(
					'definition' => self::tqh_choice( __( 'Compound visit definition', 'torqueharbor' ), $context['compound_definition'] ),
					'choices'    => TQH_Catalog_Values::tqh_rows(
						__( 'Every component in definition order', 'torqueharbor' ),
						array(
							'key'      => $text( __( 'Component key', 'torqueharbor' ), 40 ),
							'quote'    => $quote,
							'symptoms' => $text( __( 'Component symptoms', 'torqueharbor' ), 2000 ),
						),
						30
					),
				),
			),
			'compound-reschedule-preview' => array(
				'label'  => __( 'Review all components of a rescheduled visit', 'torqueharbor' ),
				'fields' => array(
					'target'     => self::tqh_choice( __( 'Existing complete visit', 'torqueharbor' ), $context['booking'] ),
					'definition' => self::tqh_choice( __( 'Original compound definition', 'torqueharbor' ), $context['compound_definition'] ),
					'choices'    => TQH_Catalog_Values::tqh_rows(
						__( 'Every original component in order', 'torqueharbor' ),
						array(
							'key'      => $text( __( 'Component key', 'torqueharbor' ), 40 ),
							'quote'    => $quote,
							'symptoms' => $text( __( 'Component symptoms', 'torqueharbor' ), 2000 ),
						),
						30
					),
					'reason'     => $text( __( 'Reason for the complete reschedule', 'torqueharbor' ), 2000 ),
				),
			),
			'waitlist.accept'             => array(
				'label'  => __( 'Review and accept a current waitlist offer', 'torqueharbor' ),
				'fields' => array(
					'target'   => self::tqh_choice( __( 'Actual offered time', 'torqueharbor' ), $context['waitlist_offer'] ),
					'accepted' => TQH_Catalog_Values::tqh_bool( __( 'The customer accepts the current offer and agreement', 'torqueharbor' ), false ),
					'symptoms' => $text( __( 'Symptoms', 'torqueharbor' ), 2000 ),
				),
			),
			'packages.purchase'           => array(
				'label'  => __( 'Purchase a package', 'torqueharbor' ),
				'fields' => array(
					'coupon_code' => $text( __( 'Coupon code; leave empty when unused', 'torqueharbor' ), 64 ),
					'definition'  => self::tqh_choice( __( 'Current package', 'torqueharbor' ), $context['package_definition'] ),
					'customer_id' => $customer,
					'bookings'    => TQH_Catalog_Values::tqh_rows(
						__( 'Existing visits selected for this purchase', 'torqueharbor' ),
						array(
							'booking'  => self::tqh_choice( __( 'Actual visit', 'torqueharbor' ), $context['booking'] ),
							'pool_key' => $text( __( 'Purchased pool key', 'torqueharbor' ), 40 ),
						),
						100
					),
				),
			),
			'packages.redeem'             => array(
				'label'  => __( 'Redeem one purchased visit', 'torqueharbor' ),
				'fields' => array(
					'purchase' => $purchase,
					'pool_key' => $text( __( 'Purchased pool key', 'torqueharbor' ), 40 ),
					'booking'  => self::tqh_choice( __( 'Actual visit', 'torqueharbor' ), $context['booking'] ),
				),
			),
			'packages.refresh'            => array(
				'label'  => __( 'Refresh package payment and remaining visits', 'torqueharbor' ),
				'fields' => array( 'target' => $purchase ),
			),
			'packages.cancel'             => array(
				'label'  => __( 'Cancel future package use', 'torqueharbor' ),
				'fields' => array(
					'target' => $purchase,
					'reason' => $text( __( 'Reason; this does not issue a refund', 'torqueharbor' ), 2000 ),
				),
			),
			'cart.create'                 => array(
				'label'  => __( 'Create a service visit cart', 'torqueharbor' ),
				'fields' => array( 'customer_id' => $customer ),
			),
			'cart.item.save'              => array(
				'label'  => __( 'Add or replace an independently quoted visit', 'torqueharbor' ),
				'fields' => array(
					'target'    => $cart,
					'item'      => self::tqh_choice( __( 'Existing cart item; empty adds a new item', 'torqueharbor' ), $context['cart_item'], true ),
					'quote'     => $quote,
					'tip_minor' => $tip,
					'symptoms'  => TQH_Catalog_Values::tqh_text( __( 'Symptoms', 'torqueharbor' ), 2000, true ),
				),
			),
			'cart.item.remove'            => array(
				'label'  => __( 'Remove one draft visit', 'torqueharbor' ),
				'fields' => array(
					'target' => $cart,
					'item'   => self::tqh_choice( __( 'Actual cart item', 'torqueharbor' ), $context['cart_item'] ),
				),
			),
			'cart.discount.apply'         => array(
				'label'  => __( 'Apply or clear a cart coupon before review', 'torqueharbor' ),
				'fields' => array(
					'target'        => $cart,
					'discount_code' => $text( __( 'Coupon code; leave empty to clear it from every visit', 'torqueharbor' ), 64 ),
				),
			),
			'cart-review'                 => array(
				'label'  => __( 'Review a complete cart before checkout', 'torqueharbor' ),
				'fields' => array(
					'target'         => $cart,
					'discount_code'  => $text( __( 'Discount code; leave empty when unused', 'torqueharbor' ) ),
					'payment_method' => TQH_Catalog_Values::tqh_enum( __( 'Payment method', 'torqueharbor' ), array( 'offline', 'online' ), 'offline' ),
				),
			),
			'series-preview'              => array(
				'label'  => __( 'Preview finite recurring visits', 'torqueharbor' ),
				'fields' => array(
					'quote'             => $quote,
					'timezone'          => $text( __( 'Location IANA timezone', 'torqueharbor' ), 100 ),
					'local_start'       => $text( __( 'First local time: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19 ),
					'frequency'         => TQH_Catalog_Values::tqh_enum( __( 'Repeat', 'torqueharbor' ), array( 'daily', 'weekly', 'monthly' ), 'weekly' ),
					'interval'          => $integer( __( 'Every N days, weeks or months', 'torqueharbor' ), 1, 52, 1 ),
					'count'             => $integer( __( 'Number of calendar positions; zero uses end date', 'torqueharbor' ), 2, 100 ),
					'until'             => $text( __( 'Inclusive end date when count is zero: YYYY-MM-DD', 'torqueharbor' ), 10 ),
					'ambiguous'         => TQH_Catalog_Values::tqh_enum( __( 'Repeated DST wall time', 'torqueharbor' ), array( 'first', 'second' ), 'first' ),
					'nonexistent'       => TQH_Catalog_Values::tqh_enum( __( 'Missing DST wall time', 'torqueharbor' ), array( 'reject', 'skip' ), 'reject' ),
					'invalid_month_day' => TQH_Catalog_Values::tqh_enum( __( 'Missing day of month', 'torqueharbor' ), array( 'reject', 'skip' ), 'reject' ),
					'payment_scope'     => TQH_Catalog_Values::tqh_enum( __( 'Collection scope', 'torqueharbor' ), array( 'per_occurrence', 'first_only', 'all_upfront' ), 'per_occurrence' ),
					'alternatives'      => TQH_Catalog_Values::tqh_rows(
						__( 'Explicit alternative UTC times', 'torqueharbor' ),
						array(
							'ordinal'  => $integer( __( 'Occurrence number', 'torqueharbor' ), 1, 100, 1 ),
							'start_at' => $text( __( 'Alternative UTC: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19 ),
						),
						100
					),
				),
			),
			'recurrence.commit'           => array(
				'label'  => __( 'Accept every prepared recurring visit together', 'torqueharbor' ),
				'fields' => array( 'target' => $series ),
			),
			'recurrence.cancel'           => array(
				'label'  => __( 'Cancel recurring visits', 'torqueharbor' ),
				'fields' => array(
					'target'  => $series,
					'ordinal' => $integer( __( 'Occurrence number', 'torqueharbor' ), 1, 100, 1 ),
					'scope'   => TQH_Catalog_Values::tqh_enum( __( 'Cancellation scope', 'torqueharbor' ), array( 'single', 'from_here' ), 'single' ),
					'reason'  => $text( __( 'Reason', 'torqueharbor' ), 2000 ),
				),
			),
			'waitlist.policy.save'        => array(
				'label'  => __( 'Save an independent service waitlist limit', 'torqueharbor' ),
				'fields' => array(
					'service'       => self::tqh_choice( __( 'Current service', 'torqueharbor' ), $context['service'] ),
					'policy'        => self::tqh_choice( __( 'Existing policy; empty creates a new service policy', 'torqueharbor' ), $context['waitlist_policy'], true ),
					'enabled'       => TQH_Catalog_Values::tqh_bool( __( 'Allow joining this waitlist', 'torqueharbor' ), false ),
					'limit'         => $integer( __( 'Waiting entries', 'torqueharbor' ), 20, 10000, 1 ),
					'offer_seconds' => $integer( __( 'Offer acceptance period', 'torqueharbor' ), 600, 1800, 60 ),
				),
			),
			'waitlist.join'               => array(
				'label'  => __( 'Join a service waitlist from an actual quote', 'torqueharbor' ),
				'fields' => array(
					'quote'        => $quote,
					'window_start' => $text( __( 'Earliest desired UTC start: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19 ),
					'window_end'   => $text( __( 'Latest desired UTC start: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19 ),
				),
			),
			'waitlist.offer'              => array(
				'label'  => __( 'Offer an actual available time', 'torqueharbor' ),
				'fields' => array(
					'target'   => $entry,
					'start_at' => $text( __( 'Available UTC start: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), 19 ),
				),
			),
			'waitlist.cancel'             => array(
				'label'  => __( 'Cancel a waitlist entry', 'torqueharbor' ),
				'fields' => array( 'target' => $entry ),
			),
		);
	}

	/**
	 * Resolves a posted displayed token; newer revisions never replace it silently.
	 *
	 * @since 1.0.0
	 * @param array  $context Current source choices.
	 * @param string $type Fixed source type.
	 * @param mixed  $token Exact selected display token.
	 * @return array Exact current selected source.
	 */
	private static function tqh_row( array $context, string $type, mixed $token ): array {
		TQH_Data::tqh_require( is_string( $token ) && isset( $context[ $type ][ $token ] ) );
		return $context[ $type ][ $token ];
	}

	/**
	 * Uses the selected package or quote currency for native decimal input.
	 *
	 * @since 1.0.0
	 * @param string $operation Actual fixed form action.
	 * @param array  $raw Current native values.
	 * @param array  $context Actual revision-bound quote choices.
	 * @param bool   $strict Whether invalid submitted currency must fail instead of preserving the form.
	 * @return string Actual known currency, or harmless empty-form USD display default.
	 */
	private static function tqh_currency( string $operation, array $raw, array $context, bool $strict = true ): string {
		if ( ! $strict ) {
			try {
				return self::tqh_currency( $operation, $raw, $context, true );
			} catch ( TQH_Domain_Exception $error ) {
				return 'USD';
			}
		}
		$currency = 'USD';
		if ( 'packages.definition.save' === $operation && isset( $raw['currency'] ) ) {
			TQH_Data::tqh_require( is_string( $raw['currency'] ) );
			$currency = $raw['currency'];
		} elseif ( 'cart.item.save' === $operation && isset( $raw['quote'] ) ) {
			$currency = self::tqh_row( $context, 'quote', $raw['quote'] )['currency'];
		}
		TQH_Data::tqh_require( null !== TQH_Pricing::tqh_known_currency_exponent( $currency ) );
		return $currency;
	}
	/**
	 * Converts human choices to exact existing domain payloads outside guards.
	 *
	 * @since 1.0.0
	 * @param string $operation Fixed form action.
	 * @param array  $values Typed parsed form.
	 * @param array  $context Current revision-bound source choices.
	 * @param array  $answers Ordered actual per-visit field answers.
	 * @return array Exact existing domain payload.
	 */
	private static function tqh_payload( string $operation, array $values, array $context, array $answers = array() ): array {
		$targets = array(
			'packages.definition.save'    => 'package_definition',
			'compound.definition.save'    => 'compound_definition',
			'packages.refresh'            => 'package_purchase',
			'packages.cancel'             => 'package_purchase',
			'cart.item.save'              => 'visit_cart',
			'cart.item.remove'            => 'visit_cart',
			'cart.discount.apply'         => 'visit_cart',
			'cart-review'                 => 'visit_cart',
			'recurrence.commit'           => 'recurrence_series',
			'recurrence.cancel'           => 'recurrence_series',
			'waitlist.offer'              => 'waitlist_entry',
			'waitlist.cancel'             => 'waitlist_entry',
			'waitlist.accept'             => 'waitlist_offer',
			'compound-reschedule-preview' => 'booking',
		);
		if ( isset( $targets[ $operation ] ) ) {
			$row = '' === $values['target'] && in_array( $operation, array( 'packages.definition.save', 'compound.definition.save' ), true ) ? null : self::tqh_row( $context, $targets[ $operation ], $values['target'] );
			unset( $values['target'] );
			$values['id']       = $row['id'] ?? 0;
			$values['revision'] = $row['revision'] ?? 0;
			if ( 'recurrence.commit' === $operation ) {
				$values['review_digest'] = $row['data']['review']['digest'];
			}
		}
		if ( 'packages.definition.save' === $operation ) {
			foreach ( $values['pools'] as &$pool ) {
				$pool['cover_extras'] = false;
				$pool['cover_taxes']  = false;
			}
			unset( $pool );
		} elseif ( 'compound.definition.save' === $operation ) {
			foreach ( $values['components'] as &$component ) {
				$service = self::tqh_row( $context, 'service', $component['service'] );
				unset( $component['service'] );
				$component['service_id']       = $service['id'];
				$component['service_revision'] = $service['revision'];
			}
			unset( $component );
		} elseif ( 'packages.purchase' === $operation ) {
			$row = self::tqh_row( $context, 'package_definition', $values['definition'] );
			unset( $values['definition'] );
			$values['definition_id']       = $row['id'];
			$values['definition_revision'] = $row['revision'];
			foreach ( $values['bookings'] as &$selected ) {
				$booking = self::tqh_row( $context, 'booking', $selected['booking'] );
				unset( $selected['booking'] );
				$selected['id']       = $booking['id'];
				$selected['revision'] = $booking['revision'];
			}
			unset( $selected );
		} elseif ( 'packages.redeem' === $operation ) {
			foreach ( array(
				'purchase' => 'package_purchase',
				'booking'  => 'booking',
			) as $key => $type ) {
				$row = self::tqh_row( $context, $type, $values[ $key ] );
				unset( $values[ $key ] );
				$values[ $key . '_id' ]       = $row['id'];
				$values[ $key . '_revision' ] = $row['revision'];
			}
		} elseif ( in_array( $operation, array( 'cart.item.save', 'cart.item.remove' ), true ) ) {
			$item = '' === $values['item'] ? null : self::tqh_row( $context, 'cart_item', $values['item'] );
			unset( $values['item'] );
			$values['item_id']       = $item['id'] ?? 0;
			$values['item_revision'] = $item['revision'] ?? 0;
		}
		if ( isset( $values['quote'] ) ) {
			$quote = self::tqh_row( $context, 'quote', $values['quote'] );
			unset( $values['quote'] );
			$snapshot = $quote['data'];
			TQH_Data::tqh_require( is_array( $snapshot ) );
			if ( 'cart.item.save' === $operation ) {
				$values['booking'] = array(
					'quote_id'        => $quote['id'],
					'quote_revision'  => $quote['revision'],
					'booking_answers' => $answers[0] ?? array(),
					'symptoms'        => $values['symptoms'],
					'tip_minor'       => $values['tip_minor'],
				);
				unset( $values['symptoms'], $values['tip_minor'] );
			} elseif ( 'waitlist.join' === $operation ) {
				$values['selection'] = $snapshot['selection'];
			} elseif ( 'series-preview' === $operation ) {
				$spec   = array_intersect_key( $values, array_flip( array( 'timezone', 'local_start', 'frequency', 'interval', 'count', 'until', 'ambiguous', 'nonexistent', 'invalid_month_day' ) ) );
				$values = array(
					'specification'   => $spec,
					'selection'       => $snapshot['selection'],
					'alternatives'    => $values['alternatives'],
					'payment_scope'   => $values['payment_scope'],
					'booking_answers' => $answers[0] ?? array(),
					'symptoms'        => '',
				);
			}
		}
		if ( in_array( $operation, array( 'compound-preview', 'compound-reschedule-preview' ), true ) ) {
			$definition = self::tqh_row( $context, 'compound_definition', $values['definition'] );
			unset( $values['definition'] );
			$values['definition_id']       = $definition['id'];
			$values['definition_revision'] = $definition['revision'];
			$values['items']               = array();
			foreach ( $values['choices'] as $index => &$choice ) {
				$quote             = self::tqh_row( $context, 'quote', $choice['quote'] );
				$values['items'][] = array(
					'booking_answers' => $answers[ $index ] ?? array(),
					'symptoms'        => $choice['symptoms'],
				);
				$choice            = array(
					'key'       => $choice['key'],
					'selection' => $quote['data']['selection'],
				);
				if ( 0 < $index ) {
					$choice['selection']['start_at'] = '';
				}
			}
			unset( $choice );
		}
		if ( 'waitlist.accept' === $operation ) {
			$offer                        = $row;
			$values['review_digest']      = $offer['data']['digest'];
			$values['agreement_revision'] = $offer['data']['snapshot']['agreement']['revision'];
			$values['booking_answers']    = $answers[0] ?? array();
		}       if ( 'waitlist.policy.save' === $operation ) {
			$service = self::tqh_row( $context, 'service', $values['service'] );
			unset( $values['service'] );
			$policy = '' === $values['policy'] ? null : self::tqh_row( $context, 'waitlist_policy', $values['policy'] );
			TQH_Data::tqh_require( null === $policy || $policy['parent_id'] === $service['id'] );
			unset( $values['policy'] );
			$values['service_id']       = $service['id'];
			$values['service_revision'] = $service['revision'];
			$values['revision']         = $policy['revision'] ?? 0;
		}
		return $values;
	}

	/**
	 * Mounts actual definition controls within the existing Catalog destination.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @param string     $screen Actual shell screen key.
	 * @return void
	 */
	public static function tqh_render_catalog( TQH_Plugin $plugin, string $screen ): void {
		if ( '' !== $screen ) {
			self::tqh_render( $plugin, true ); }
	}

	/**
	 * Mounts operational controls within the actual Calendar destination.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @param string     $screen Actual shell screen key.
	 * @return void
	 */
	public static function tqh_render_calendar( TQH_Plugin $plugin, string $screen ): void {
		if ( '' !== $screen ) {
			self::tqh_render( $plugin, false ); }
	}

	/**
	 * Processes only nonce-protected fixed forms and preserves failed input.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual services.
	 * @param bool       $catalog Definition or operational destination.
	 * @return void
	 * @throws TQH_Domain_Exception When preparation is refused; caught for safe form feedback.
	 */
	private static function tqh_render( TQH_Plugin $plugin, bool $catalog ): void {
		$capability = $catalog ? 'tqh_manage_catalog' : 'tqh_manage_bookings';
		if ( ! current_user_can( $capability ) ) {
			return;
		}
		$actor   = TQH_Actor::tqh_current_user();
		$context = self::tqh_context( $plugin, $actor );
		if ( $context instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $context->get_error_message() ) . '</p>';
			return;
		}
		$forms                = self::tqh_forms( $context, $catalog );
		$operation            = filter_input( INPUT_POST, 'tqh_visit_operation', FILTER_UNSAFE_RAW );
		$raw                  = array();
		$review               = null;
		$confirmation         = null;
		$intake               = null;
		$posted_key           = filter_input( INPUT_POST, 'tqh_visit_key', FILTER_UNSAFE_RAW );
		$failed               = true;
		$encoded_confirmation = filter_input( INPUT_POST, 'tqh_visit_confirm', FILTER_UNSAFE_RAW );
		try {
			if ( is_string( $operation ) && isset( $forms[ $operation ] ) && null === $encoded_confirmation ) {
				check_admin_referer( 'tqh_visit_' . $operation );
				$raw = filter_input( INPUT_POST, 'tqh_visit_values', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
				TQH_Data::tqh_require( is_array( $raw ) );
				$values       = TQH_Catalog_Form::tqh_parse( $raw, $forms[ $operation ]['fields'], self::tqh_currency( $operation, $raw, $context ) );
				$values       = TQH_Catalog_Values::tqh_validate( $values, $forms[ $operation ]['fields'] );
				$answer_input = filter_input( INPUT_POST, 'tqh_visit_answers', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
				$answer_input = is_array( $answer_input ) ? $answer_input : array();
				$answers      = TQH_Visit_Intake::tqh_answers( $plugin, $answer_input );
				$payload      = self::tqh_payload( $operation, $values, $context, $answers );
				$needs_intake = in_array( $operation, array( 'cart.item.save', 'series-preview', 'compound-preview', 'compound-reschedule-preview', 'waitlist.accept' ), true );
				if ( $needs_intake ) {
					if ( isset( $values['quote'] ) ) {
						$intake = array( self::tqh_row( $context, 'quote', $values['quote'] )['data']['selection'] );
					} elseif ( isset( $payload['selection'] ) ) {
						$intake = array( $payload['selection'] );
					} elseif ( isset( $payload['choices'] ) ) {
						$intake = array_column( $payload['choices'], 'selection' );
					} else {
						$intake = array( self::tqh_row( $context, 'waitlist_offer', $values['target'] )['data']['snapshot']['selection'] );
					}
				}
				if ( null !== $intake && '1' !== filter_input( INPUT_POST, 'tqh_visit_intake_ready', FILTER_UNSAFE_RAW ) ) {
					// Preserve the original key while collecting current service-specific intake before writing.
					$failed = true;
				} elseif ( in_array( $operation, array( 'cart-review', 'series-preview', 'compound-preview', 'compound-reschedule-preview' ), true ) ) {
					$input = 'cart-review' === $operation ? array_diff_key( $payload, array( 'payment_method' => true ) ) : ( 'series-preview' === $operation ? array_intersect_key( $payload, array_flip( array( 'specification', 'selection', 'alternatives' ) ) ) : array_diff_key(
						$payload,
						array(
							'items'  => true,
							'reason' => true,
						)
					) );
					if ( 'cart-review' !== $operation ) {
						$prepared = TQH_Maps_Consumers::tqh_prepare_visit( $operation, $input, $actor );
						if ( $prepared instanceof WP_Error ) {
							throw new TQH_Domain_Exception( $prepared->get_error_code(), $prepared->get_error_message() );
						}
						$input   = $prepared;
						$payload = array_replace( $payload, $prepared );
					}
					$review = $plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Visit_API::tqh_preview( $unit, $operation, $input, $actor ) );
					if ( is_array( $review ) && ( $review['available'] ?? ( 'available' === ( $review['availability']['state'] ?? '' ) ) ) ) {
						$confirmation = array(
							'operation' => array(
								'cart-review'      => 'cart.checkout',
								'series-preview'   => 'recurrence.prepare',
								'compound-preview' => 'compound.commit',
								'compound-reschedule-preview' => 'compound.reschedule',
							)[ $operation ],
							'payload'   => $payload + array( 'review_digest' => $review['digest'] ?? $review['compiled']['digest'] ),
							'key'       => wp_generate_uuid4(),
						);
					}
				} elseif ( in_array( $operation, array( 'cart.discount.apply', 'waitlist.offer', 'waitlist.accept' ), true ) ) {
					$key = filter_input( INPUT_POST, 'tqh_visit_key', FILTER_UNSAFE_RAW );
					TQH_Data::tqh_require( is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
					$prepared = TQH_Maps_Consumers::tqh_prepare_visit( $operation, $payload, $actor );
					if ( $prepared instanceof WP_Error ) {
						throw new TQH_Domain_Exception( $prepared->get_error_code(), $prepared->get_error_message() );
					}
					$confirmation = array(
						'operation' => $operation,
						'payload'   => $prepared,
						'key'       => $key,
					);
				} else {
					$key = filter_input( INPUT_POST, 'tqh_visit_key', FILTER_UNSAFE_RAW );
					TQH_Data::tqh_require( is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
					$review = $plugin->tqh_commands()->tqh_execute( $operation, $payload, $actor, $key );
					$failed = ! is_array( $review );
				}
			} elseif ( in_array( $operation, array( 'cart.checkout', 'recurrence.prepare', 'compound.commit', 'compound.reschedule', 'cart.discount.apply', 'waitlist.offer', 'waitlist.accept' ), true ) ) {
				check_admin_referer( 'tqh_visit_' . $operation );
				$encoded = $encoded_confirmation;
				$key     = filter_input( INPUT_POST, 'tqh_visit_key', FILTER_UNSAFE_RAW );
				TQH_Data::tqh_require( is_string( $encoded ) && 1048576 >= strlen( $encoded ) && is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
				$payload      = json_decode( $encoded, true, 32, JSON_THROW_ON_ERROR );
				$confirmation = array(
					'operation' => $operation,
					'payload'   => $payload,
					'key'       => $key,
				);
				TQH_Data::tqh_require( is_array( $payload ) );
				$review = $plugin->tqh_commands()->tqh_execute( $operation, $payload, $actor, $key );
				$failed = ! is_array( $review );
			}
		} catch ( TQH_Domain_Exception | JsonException $error ) {
			echo '<p role="alert">' . esc_html( $error->getMessage() ) . '</p>';
		}
		echo '<section class="tqh-catalog-section tqh-visit-admin"><h2>' . esc_html( $catalog ? __( 'Packages and compound visits', 'torqueharbor' ) : __( 'Packages, recurring visits, carts and waitlists', 'torqueharbor' ) ) . '</h2><p>' . esc_html__( 'Choices show the latest 100 records and bind the displayed revision. Each visit keeps its own price, intake, tax, payment restrictions and capacity checks. A package purchase is separate from an appointment and from cash payment.', 'torqueharbor' ) . '</p>';
		echo '<p>' . esc_html__( 'Reviewing a mobile visit sends its address to Google Maps only when the service provider has enabled and configured travel pricing. Confirm the reviewed selection separately. Retry an uncertain confirmation with its original selection and key.', 'torqueharbor' ) . '</p>';
		if ( $review instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $review->get_error_message() ) . '</p>';
		} elseif ( is_array( $review ) ) {
			self::tqh_review( $review, $failed ? $confirmation : null );
		}
		if ( $failed && null !== $confirmation && ! is_array( $review ) ) {
			self::tqh_confirmation( $confirmation );
		}
		foreach ( $forms as $name => $form ) {
			echo '<details><summary>' . esc_html( $form['label'] ) . '</summary><form method="post">';
			wp_nonce_field( 'tqh_visit_' . $name );
			echo '<input type="hidden" name="tqh_visit_operation" value="' . esc_attr( $name ) . '"><input type="hidden" name="tqh_visit_key" value="' . esc_attr( $failed && $name === $operation && is_string( $posted_key ) ? $posted_key : wp_generate_uuid4() ) . '">';
			TQH_Catalog_Form::tqh_render( $plugin, $form['fields'], $name === $operation ? $raw : array(), 'tqh_visit_values', self::tqh_currency( $name, $name === $operation ? $raw : array(), $context, false ) );
			if ( $name === $operation && null !== $intake ) {
				if ( 'waitlist.accept' === $operation ) {
					$offer = self::tqh_row( $context, 'waitlist_offer', $values['target'] );
					echo '<p>' . esc_html( $offer['data']['snapshot']['agreement']['text'] ) . '</p>';
				}
				echo '<input type="hidden" name="tqh_visit_intake_ready" value="1"><p>' . esc_html__( 'Complete the current service-specific intake, then review the exact selection.', 'torqueharbor' ) . '</p>';
				foreach ( $intake as $index => $selection ) {
					TQH_Visit_Intake::tqh_render( $plugin, $selection, $index, $answer_input[ $index ] ?? array() );
				}
			}
			echo '<p><button class="button button-primary" type="submit">' . esc_html( $form['label'] ) . '</button></p></form></details>';
		}
		echo '</section>';
	}

	/**
	 * Presents meaningful prices/conflicts and an explicit reviewed confirmation.
	 *
	 * @since 1.0.0
	 * @param array      $review Actual review or committed domain result.
	 * @param array|null $confirmation Exact reviewed mutation, when available.
	 * @return void
	 */
	private static function tqh_review( array $review, ?array $confirmation ): void {
		if ( isset( $review['occurrences'] ) ) {
			echo '<table class="widefat"><thead><tr><th>' . esc_html__( 'Occurrence', 'torqueharbor' ) . '</th><th>' . esc_html__( 'UTC time', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Price', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Availability', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $review['occurrences'] as $occurrence ) {
				echo '<tr><td>' . esc_html( (string) $occurrence['ordinal'] ) . '</td><td>' . esc_html( $occurrence['selection']['start_at'] ) . '</td><td>' . esc_html( null === $occurrence['pricing'] ? __( 'Unavailable', 'torqueharbor' ) : self::tqh_money( $occurrence['pricing']['currency'], $occurrence['pricing']['known_charges']['gross_minor'] ) ) . '</td><td>' . esc_html( $occurrence['availability']['state'] . ' ' . $occurrence['availability']['reason'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
			foreach ( $review['skipped'] as $skipped ) {
				echo '<p>' . esc_html( $skipped['ordinal'] . ': ' . $skipped['local'] . ' — ' . $skipped['reason'] ) . '</p>';
			}
		} elseif ( isset( $review['compiled'] ) ) {
			echo '<table class="widefat"><thead><tr><th>' . esc_html__( 'Component', 'torqueharbor' ) . '</th><th>' . esc_html__( 'UTC time', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Price', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $review['compiled']['components'] as $component ) {
				$snapshot = $component['snapshot'];
				echo '<tr><td>' . esc_html( $component['key'] ) . '</td><td>' . esc_html( $component['selection']['start_at'] . ' / ' . $snapshot['effective_end_at'] ) . '</td><td>' . esc_html( self::tqh_money( $snapshot['pricing']['currency'], $snapshot['pricing']['known_charges']['gross_minor'] ) ) . '</td></tr>';
			}
			echo '</tbody></table><p>' . esc_html( self::tqh_money( $review['compiled']['pricing']['currency'], $review['compiled']['pricing']['known_charges']['gross_minor'] ) . ' — ' . $review['availability']['state'] . ' ' . $review['availability']['reason'] ) . '</p>';
		} elseif ( isset( $review['totals'] ) ) {
			// translators: 1: number of visits, 2: total price, 3: included tax, 4: requested prepayment.
			echo '<p>' . esc_html( sprintf( __( 'Review %1$d visits. Total %2$s; tax %3$s; requested prepayment %4$s. Payment restrictions apply to every item.', 'torqueharbor' ), count( $review['items'] ), self::tqh_money( $review['currency'], $review['totals']['gross_minor'] ), self::tqh_money( $review['currency'], $review['totals']['tax_minor'] ), self::tqh_money( $review['currency'], $review['totals']['prepayment_minor'] ) ) ) . '</p>';
			echo '<table class="widefat"><thead><tr><th>' . esc_html__( 'Visit', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Price', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Requested prepayment', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $review['items'] as $index => $item ) {
				$quote = $item['quote'];
				echo '<tr><td>' . esc_html( (string) ( $index + 1 ) ) . '</td><td>' . esc_html( self::tqh_money( $review['currency'], $quote['pricing']['known_charges']['gross_minor'] ) ) . '</td><td>' . esc_html( self::tqh_money( $review['currency'], $quote['checkout']['prepayment_minor'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p>' . esc_html( $review['availability']['state'] . ' ' . $review['availability']['reason'] ) . '</p>';
		} else {
			$receipt = TQH_Visit_API::tqh_receipt( $review );
			echo '<p role="status">' . esc_html__( 'The command committed. Payment and capacity retain their separate actual states.', 'torqueharbor' ) . '</p><ul>';
			foreach ( $receipt['records'] as $record ) {
				echo '<li>' . esc_html( ( $record['label'] ?? $record['type'] ) . ' #' . $record['id'] . ': ' . ( $record['status'] ?? '' ) ) . '</li>';
			}
			echo '</ul>';
		}
		if ( null !== $confirmation ) {
			self::tqh_confirmation( $confirmation );
		}
	}
	/**
	 * Formats exact current currency amounts without floats.
	 *
	 * @since 1.0.0
	 * @param string $currency Actual uppercase quote currency.
	 * @param int    $minor Exact integer amount.
	 * @return string Readable currency and decimal amount.
	 */
	private static function tqh_money( string $currency, int $minor ): string {
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $currency );
		TQH_Data::tqh_require( null !== $exponent );
		return $currency . ' ' . TQH_Money::tqh_to_decimal( $minor, $exponent );
	}

	/**
	 * Preserves exact reviewed input and mutation identity across an uncertain retry.
	 *
	 * @since 1.0.0
	 * @param array $confirmation Actual fixed command, typed payload and original key.
	 * @return void
	 */
	private static function tqh_confirmation( array $confirmation ): void {
		echo '<form method="post">';
		wp_nonce_field( 'tqh_visit_' . $confirmation['operation'] );
		echo '<input type="hidden" name="tqh_visit_operation" value="' . esc_attr( $confirmation['operation'] ) . '"><input type="hidden" name="tqh_visit_key" value="' . esc_attr( $confirmation['key'] ) . '"><input type="hidden" name="tqh_visit_confirm" value="' . esc_attr( wp_json_encode( $confirmation['payload'], JSON_THROW_ON_ERROR ) ) . '"><p><button class="button button-primary" type="submit">' . esc_html__( 'Accept this complete reviewed selection', 'torqueharbor' ) . '</button></p></form>';
	}
}
