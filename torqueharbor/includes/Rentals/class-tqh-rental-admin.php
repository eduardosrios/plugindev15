<?php
/**
 * Native rental calendar, manual range booking and fleet operations.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes inner content only; shared administration owns every destination.
 *
 * @since 1.0.0
 */
final class TQH_Rental_Admin {
	/**
	 * Original mobile preparation retained without provider work during retries.
	 *
	 * @var string
	 */
	private static string $tqh_maps_prepared = '';

	/**
	 * Initialized shared services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;
	/**
	 * Request-local submitted values preserved after failure.
	 *
	 * @since 1.0.0
	 * @var array
	 */
	private static array $tqh_raw = array();
	/**
	 * Actual request failure.
	 *
	 * @since 1.0.0
	 * @var WP_Error|null
	 */
	private static ?WP_Error $tqh_error = null;
	/**
	 * Actual issued quote review.
	 *
	 * @since 1.0.0
	 * @var array|null
	 */
	private static ?array $tqh_quote = null;
	/**
	 * Actual selected rental identity.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private static int $tqh_id = 0;
	/**
	 * Whether a command committed this request.
	 *
	 * @since 1.0.0
	 * @var bool
	 */
	private static bool $tqh_saved = false;

	/**
	 * Registers request handling outside rendering and guards all native access.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized application.
	 * @return void
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		add_action( 'admin_init', array( __CLASS__, 'tqh_post' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'tqh_assets' ) );
		add_action( 'tqh_admin_render_rentals', array( __CLASS__, 'tqh_render' ) );
	}

	/**
	 * Loads only scoped inspection transport on its actual authorized screen.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_assets(): void {
		if ( 'torqueharbor-rentals' !== filter_input( INPUT_GET, 'page', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR ) || ! current_user_can( 'tqh_manage_rentals' ) ) {
			return;
		}
		wp_enqueue_script( 'tqh-rentals', TQH_URL . 'assets/js/rentals/rentals.js', array( 'jquery', 'tqh-catalog' ), TQH_VERSION, true );
		wp_localize_script(
			'tqh-rentals',
			'tqhRentals',
			array(
				'url'         => rest_url( 'torqueharbor/v1/private-files' ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'choose'      => __( 'Choose a JPEG, PNG or WebP photograph no larger than 4 MiB.', 'torqueharbor' ),
				'sending'     => __( 'Protecting the inspection photograph…', 'torqueharbor' ),
				'failed'      => __( 'The upload outcome is unconfirmed. Retry the same file before choosing another.', 'torqueharbor' ),
				'saved'       => __( 'Photograph uploaded. Save this inspection to link it.', 'torqueharbor' ),
				'pending'     => __( 'Wait for the protected upload before saving.', 'torqueharbor' ),
				'limit'       => __( 'An inspection permits at most twenty-five photographs.', 'torqueharbor' ),
				'unavailable' => __( 'Secure request identifiers are unavailable. Reload in a secure browser context.', 'torqueharbor' ),
			)
		);
	}

	/**
	 * Handles only this module's fixed nonce-protected native form.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_post(): void {
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'torqueharbor-rentals' !== filter_input( INPUT_GET, 'page', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR ) || 'POST' !== $request_method || ! current_user_can( 'tqh_manage_rentals' ) ) {
			return;
		}
		$raw = filter_input( INPUT_POST, 'tqh_rental', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		if ( null === $raw ) {
			return;
		}
		check_admin_referer( 'tqh_rental_action' );
		try {
			TQH_Data::tqh_require( is_array( $raw ) );
			self::$tqh_raw = TQH_Rental_Form::tqh_tree( $raw );
			foreach ( array( 'booking', 'driver' ) as $scope ) {
				$answers                              = filter_input( INPUT_POST, 'tqh_' . $scope . '_answers', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
				self::$tqh_raw[ $scope . '_answers' ] = TQH_Rental_Form::tqh_tree( null === $answers ? array() : $answers );
			}
			self::tqh_dispatch( TQH_Actor::tqh_current_user() );
		} catch ( TQH_Domain_Exception $error ) {
			self::$tqh_error = new WP_Error( 'tqh_rental_form', $error->getMessage() );
		}
	}

	/**
	 * Converts only allowlisted form operations into real typed commands.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual manager captured before a guard.
	 * @return void
	 */
	private static function tqh_dispatch( TQH_Actor $actor ): void {
		$raw = self::$tqh_raw;
		$op  = TQH_Rental_Form::tqh_scalar( $raw['operation'] ?? null );
		$key = TQH_Rental_Form::tqh_scalar( $raw['key'] ?? null );
		TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
		self::$tqh_id = TQH_Catalog_Form::tqh_integer( $raw['id'] ?? '0' );
		if ( 'select' === $op ) {
			return;
		}
		if ( 'quote' === $op ) {
			TQH_Data::tqh_require( is_array( $raw['selection'] ?? null ) );
			$selection                       = TQH_Catalog_Form::tqh_parse( $raw['selection'], TQH_Rental_Form::tqh_selection_fields() );
			$selection['agreement_revision'] = TQH_Catalog_Form::tqh_integer( $raw['service_revision'] ?? '0' );
			$service                         = self::$tqh_plugin->tqh_records()->tqh_get_record( 'service', $selection['service_id'] );
			TQH_Data::tqh_require( is_array( $service ) && 'rental' === $service['data']['mode'] );
			if ( 0 < self::$tqh_id ) {
				$selection['reschedule_rental_id']       = self::$tqh_id;
				$selection['reschedule_rental_revision'] = TQH_Catalog_Form::tqh_integer( $raw['revision'] ?? null );
			}
			$payload = array( 'selection' => $selection );
			if ( 'mobile' === ( $selection['fulfillment'] ?? 'shop' ) ) {
				TQH_Data::tqh_require( class_exists( 'TQH_Maps_Consumers', false ) );
				self::$tqh_maps_prepared = TQH_Maps_Consumers::tqh_native_token( 'tqh_rental_maps_prepared' );
				if ( '' === self::$tqh_maps_prepared ) {
					$prepared = TQH_Maps_Consumers::tqh_prepare( $selection, $actor );
					if ( $prepared instanceof WP_Error ) {
						self::$tqh_error = $prepared;
						return;
					}
					self::$tqh_maps_prepared = TQH_Maps_Consumers::tqh_seal( 'native.rental.quote', $payload, array( 'selection' => $prepared['selection'] ), $actor, $key );
					return;
				}
				$payload = TQH_Maps_Consumers::tqh_open( self::$tqh_maps_prepared, 'native.rental.quote', $payload, $actor, $key );
			}
			$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'quotes.create', $payload, $actor, $key );
			if ( $result instanceof WP_Error ) {
				self::$tqh_error = $result;
			} else {
				self::$tqh_quote         = $result;
				self::$tqh_maps_prepared = '';
			}
			return;
		}
		if ( 'confirm' === $op ) {
			$quote_id = TQH_Catalog_Form::tqh_integer( $raw['quote_id'] ?? null );
			$quote    = self::$tqh_plugin->tqh_records()->tqh_get_record( 'quote', $quote_id );
			TQH_Data::tqh_require( is_array( $quote ) && $quote['owner_id'] === $actor->tqh_user_id() && is_array( $quote['data']['pricing']['rental_terms'] ?? null ) );
			self::$tqh_quote = TQH_Quotes::tqh_projection( $quote );
			$payload         = array(
				'quote_id'        => $quote_id,
				'quote_revision'  => TQH_Catalog_Form::tqh_integer( $raw['quote_revision'] ?? null ),
				'booking_answers' => self::tqh_answers( 'booking', $raw['booking_answers'] ),
				'driver_answers'  => self::tqh_answers( 'driver', $raw['driver_answers'] ),
			);
			$command         = 'rentals.create';
			if ( 0 < self::$tqh_id ) {
				$command  = 'rentals.reschedule';
				$payload += array(
					'id'       => self::$tqh_id,
					'revision' => TQH_Catalog_Form::tqh_integer( $raw['revision'] ?? null ),
					'reason'   => TQH_Rental_Form::tqh_scalar( $raw['reason'] ?? '' ),
				);
			} else {
				$payload['tip_minor'] = TQH_Money::tqh_from_decimal( TQH_Rental_Form::tqh_scalar( $raw['tip'] ?? '0' ), TQH_Pricing::tqh_known_currency_exponent( $quote['currency'] ) );
			}
		} elseif ( in_array( $op, array( 'model', 'unit' ), true ) ) {
			TQH_Data::tqh_require( is_array( $raw['values'] ?? null ) );
			$payload             = TQH_Catalog_Form::tqh_parse( $raw['values'], 'model' === $op ? TQH_Rental_Form::tqh_model_fields() : TQH_Rental_Form::tqh_unit_fields() );
			$payload['id']       = TQH_Catalog_Form::tqh_integer( $raw['entity_id'] ?? '0' );
			$payload['revision'] = TQH_Catalog_Form::tqh_integer( $raw['entity_revision'] ?? '0' );
			$command             = 'rentals.models.save';
			if ( 'unit' === $op ) {
				$vehicle = self::$tqh_plugin->tqh_records()->tqh_get_record( 'vehicle', $payload['vehicle_id'] );
				TQH_Data::tqh_require( is_array( $vehicle ) );
				$payload['vehicle_revision'] = $vehicle['revision'];
				$command                     = 'rentals.units.save';
			}
		} elseif ( 'policy' === $op ) {
			TQH_Data::tqh_require( is_array( $raw['policy'] ?? null ) );
			$payload = array(
				'id'       => TQH_Catalog_Form::tqh_integer( $raw['entity_id'] ?? '0' ),
				'revision' => TQH_Catalog_Form::tqh_integer( $raw['entity_revision'] ?? '0' ),
				'policy'   => TQH_Rental_Form::tqh_policy( $raw['policy'] ),
			);
			$command = 'rentals.policy.save';
		} else {
			$payload = array(
				'id'       => self::$tqh_id,
				'revision' => TQH_Catalog_Form::tqh_integer( $raw['revision'] ?? null ),
			);
			$command = 'rentals.' . $op;
			if ( in_array( $op, array( 'cancel', 'no_show', 'approval' ), true ) ) {
				$payload['reason'] = TQH_Rental_Form::tqh_scalar( $raw['reason'] ?? '' );
				if ( 'approval' === $op ) {
					$payload['decision'] = TQH_Rental_Form::tqh_scalar( $raw['decision'] ?? '' );
				}
			} elseif ( in_array( $op, array( 'pickup', 'return' ), true ) ) {
				TQH_Data::tqh_require( is_array( $raw['inspection'] ?? null ) );
				$payload += TQH_Rental_Form::tqh_observation(
					array_merge(
						array(
							'checklist' => array(),
							'damage'    => array(),
							'photo_ids' => array(),
						),
						$raw['inspection']
					)
				);
				if ( 'return' === $op ) {
					TQH_Data::tqh_require( in_array( $raw['maintenance_required'] ?? null, array( '0', '1' ), true ) );
					$payload['maintenance_required'] = '1' === $raw['maintenance_required'];
					$payload['maintenance_reason']   = TQH_Rental_Form::tqh_scalar( $raw['maintenance_reason'] ?? '' );
				}
			} elseif ( 'charges.apply' === $op ) {
				$rental = TQH_Rental_Query::tqh_get( self::$tqh_id, $actor );
				TQH_Data::tqh_require( is_array( $rental ) );
				$payload += array(
					'return_inspection_id'      => TQH_Catalog_Form::tqh_integer( $raw['return_inspection_id'] ?? null ),
					'damage_amount_minor'       => TQH_Money::tqh_from_decimal( TQH_Rental_Form::tqh_scalar( $raw['damage_amount'] ?? '' ), $rental['rental']['balance']['exponent'] ),
					'damage_reason'             => TQH_Rental_Form::tqh_scalar( $raw['damage_reason'] ?? '' ),
					'damage_tax_source_line_id' => TQH_Rental_Form::tqh_scalar( $raw['damage_tax_source_line_id'] ?? '' ),
				);
			} elseif ( in_array( $op, array( 'maintenance.clear', 'relocate' ), true ) ) {
				$payload = array(
					'unit_id'  => TQH_Catalog_Form::tqh_integer( $raw['unit_id'] ?? null ),
					'revision' => TQH_Catalog_Form::tqh_integer( $raw['revision'] ?? null ),
					'reason'   => TQH_Rental_Form::tqh_scalar( $raw['reason'] ?? '' ),
				);
				if ( 'maintenance.clear' === $op ) {
					$payload['block_id']       = TQH_Catalog_Form::tqh_integer( $raw['block_id'] ?? null );
					$payload['block_revision'] = TQH_Catalog_Form::tqh_integer( $raw['block_revision'] ?? null );
				} else {
					$payload['location_id'] = TQH_Catalog_Form::tqh_integer( $raw['location_id'] ?? null );
				}
			} else {
				TQH_Data::tqh_require( 'contract.issue' === $op );
			}
		}
		$result = self::$tqh_plugin->tqh_commands()->tqh_execute( $command, $payload, $actor, $key );
		if ( $result instanceof WP_Error ) {
			self::$tqh_error = $result;
		} else {
			self::$tqh_saved = true;
			self::$tqh_quote = null;
			if ( 'confirm' === $op ) {
				self::$tqh_id = $result['id'];
			}
		}
	}

	/**
	 * Parses only saved file answer identities; guarded shared field rules remain final.
	 *
	 * @since 1.0.0
	 * @param string $scope Fixed booking or driver scope.
	 * @param array  $raw Original native answers.
	 * @return array Typed field answers.
	 */
	private static function tqh_answers( string $scope, array $raw ): array {
		$definitions = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Fields::tqh_definitions( $unit, $scope ) );
		TQH_Data::tqh_require( is_array( $definitions ) );
		foreach ( $definitions as $field ) {
			if ( 'file' === $field['type'] && isset( $raw[ $field['key'] ] ) ) {
				$raw[ $field['key'] ] = '' === $raw[ $field['key'] ] ? null : TQH_Catalog_Form::tqh_integer( $raw[ $field['key'] ] );
			}
		}
		return $raw;
	}

	/**
	 * Renders real operation sections in the shared shell.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services supplied by shell.
	 * @return void
	 */
	public static function tqh_render( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		$actor            = TQH_Actor::tqh_current_user();
		if ( ! $actor->tqh_can( 'tqh_manage_rentals' ) ) {
			return;
		}
		try {
			if ( 0 === self::$tqh_id ) {
				$id           = filter_input( INPUT_GET, 'tqh_rental_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
				self::$tqh_id = is_int( $id ) ? $id : 0;
			}
			echo '<div class="tqh-rentals"><p>' . esc_html__( 'Reserve an individual company vehicle for its real pickup and return range. Approval, capacity, physical custody and refundable security are separate.', 'torqueharbor' ) . '</p>';
			if ( null !== self::$tqh_error ) {
				echo '<div class="notice notice-error" role="alert"><p>' . esc_html( self::$tqh_error->get_error_message() ) . '</p></div>';
			} elseif ( self::$tqh_saved ) {
				echo '<div class="notice notice-success" role="status"><p>' . esc_html__( 'The rental action was recorded.', 'torqueharbor' ) . '</p></div>';
			}
			self::tqh_calendar( $actor );
			$record = 0 < self::$tqh_id ? $plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Rentals::tqh_access( $unit, self::$tqh_id, $actor ) ) : null;
			if ( $record instanceof WP_Error ) {
				echo '<p role="alert">' . esc_html( $record->get_error_message() ) . '</p>';
				$record = null;
			}
			self::tqh_editor( $record );
			self::tqh_maps_review( $record );
			if ( null !== self::$tqh_quote ) {
				self::tqh_review( $record );
			}
			if ( is_array( $record ) ) {
				TQH_Rental_Panels::tqh_detail( $plugin, $record, $actor );
			}
			TQH_Rental_Panels::tqh_fleet( $plugin, $actor );
			if ( $actor->tqh_can( 'tqh_manage_settings' ) ) {
				TQH_Rental_Panels::tqh_policy( $plugin );
			}
			echo '</div>';
		} catch ( TQH_Domain_Exception $error ) {
			echo '<p role="alert">' . esc_html( $error->getMessage() ) . '</p>';
		}
	}

	/**
	 * Displays actual overlapping ranges and truthful current independent states.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual rental manager.
	 * @return void
	 */
	private static function tqh_calendar( TQH_Actor $actor ): void {
		$from    = filter_input( INPUT_GET, 'tqh_from', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		$through = filter_input( INPUT_GET, 'tqh_through', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		$from    = null === $from ? gmdate( 'Y-m-d' ) : TQH_Rental_Form::tqh_scalar( $from );
		$through = null === $through ? gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ) : TQH_Rental_Form::tqh_scalar( $through );
		$offset  = filter_input( INPUT_GET, 'tqh_rental_offset', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		$offset  = is_int( $offset ) ? $offset : 0;
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Rental calendar', 'torqueharbor' ) . '</h2><form method="get">';
		self::tqh_hidden( 'page', 'torqueharbor-rentals' );
		self::tqh_input( 'tqh_from', __( 'From date (UTC)', 'torqueharbor' ), $from, 'date' );
		self::tqh_input( 'tqh_through', __( 'Through date (UTC)', 'torqueharbor' ), $through, 'date' );
		echo '<button class="button" type="submit">' . esc_html__( 'Show ranges', 'torqueharbor' ) . '</button></form>';
		$start = TQH_Rental_Values::tqh_instant( $from . ' 00:00:00' );
		$end   = TQH_Catalog_Selection::tqh_instant( TQH_Rental_Values::tqh_instant( $through . ' 00:00:00' ) )->modify( '+1 day' )->format( 'Y-m-d H:i:s' );
		$page  = TQH_Rental_Query::tqh_page(
			array(
				'start_at' => $start,
				'end_at'   => $end,
			),
			$actor,
			25,
			$offset
		);
		if ( $page instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p></section>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Vehicle / customer', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Pickup → return (UTC)', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Operation / approval / capacity', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $page['items'] as $item ) {
			echo '<tr><td><a href="' . esc_url( add_query_arg( 'tqh_rental_id', $item['id'] ) ) . '">' . esc_html( $item['vehicle_label'] ) . '</a><br>' . esc_html( $item['customer_label'] ) . '</td><td>' . esc_html( $item['start_at'] . ' → ' . $item['end_at'] ) . '</td><td>' . esc_html( self::tqh_label( $item['status'] ) . ' / ' . self::tqh_label( $item['approval'] ) . ' / ' . self::tqh_label( $item['occupancy'] ) ) . '</td></tr>';
		}
		/* translators: %d: Exact matching rental count from one snapshot. */
		echo '</tbody></table><p>' . esc_html( sprintf( __( '%d rentals overlap this range.', 'torqueharbor' ), $page['total'] ) ) . '</p>';
		if ( 0 < $offset ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'tqh_rental_offset', max( 0, $offset - 25 ) ) ) . '">' . esc_html__( 'Previous rentals', 'torqueharbor' ) . '</a> ';
		}
		if ( $offset + 25 < $page['total'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'tqh_rental_offset', $offset + 25 ) ) . '">' . esc_html__( 'Next rentals', 'torqueharbor' ) . '</a>';
		}
		echo '<h3>' . esc_html__( 'Recorded unavailability', 'torqueharbor' ) . '</h3><p>' . esc_html__( 'These are actual downtime, return buffers, maintenance holds and current fleet restrictions. Opening hours and all allocation rules are checked again for every quote and confirmation.', 'torqueharbor' ) . '</p><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Vehicle / restriction', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Recorded interval (UTC)', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Reason', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $page['blocks'] as $block ) {
			$interval = null === $block['start_at'] ? __( 'Current fleet state; no historical interval asserted', 'torqueharbor' ) : $block['start_at'] . ' → ' . ( $block['end_at'] ?? __( 'Until explicitly cleared', 'torqueharbor' ) );
			echo '<tr><td>' . esc_html( $block['vehicle_label'] . ' / ' . self::tqh_label( $block['kind'] ) ) . '</td><td>' . esc_html( $interval ) . '</td><td>' . esc_html( $block['reason'] ) . '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	/**
	 * Presents the actual selected service terms before issuing a range quote.
	 *
	 * @since 1.0.0
	 * @param array|null $record Optional actual rescheduled rental.
	 * @return void
	 */
	private static function tqh_editor( ?array $record ): void {
		$changing = null !== $record && 'scheduled' === $record['status'];
		if ( null !== $record && ! $changing ) {
			return;
		}
		$values = self::$tqh_raw['selection'] ?? array();
		if ( array() === $values && $changing ) {
			$old                          = self::$tqh_plugin->tqh_records()->tqh_get_record( 'quote', $record['data']['quote_id'] );
			$values                       = is_array( $old ) ? array_intersect_key( $old['data']['selection'], TQH_Rental_Form::tqh_selection_fields() ) : array();
			$values['agreement_accepted'] = false;
		}
		$service_id = is_scalar( $values['service_id'] ?? null ) ? filter_var( $values['service_id'], FILTER_VALIDATE_INT ) : false;
		$service    = is_int( $service_id ) && 0 < $service_id ? self::$tqh_plugin->tqh_records()->tqh_get_record( 'service', $service_id ) : null;
		$service    = is_array( $service ) && 'rental' === ( $service['data']['mode'] ?? '' ) && 'active' === $service['status'] && 0 === $service['archived'] ? $service : null;
		echo '<section class="tqh-panel tqh-catalog" id="tqh-rental-editor"><h2>' . esc_html( $changing ? __( 'Change this rental range', 'torqueharbor' ) : __( 'Create a manual rental', 'torqueharbor' ) ) . '</h2><p>' . esc_html__( 'Enter exact pickup and return times as YYYY-MM-DD HH:MM:SS in UTC. Opening hours, return breaks, prices, extras, maintenance and individual vehicle capacity are rechecked on confirmation. Reviewing configured mobile travel sends the entered address to Google to check the service area and travel charge.', 'torqueharbor' ) . '</p>';
		self::tqh_open( 'select', $record );
		$fields = TQH_Rental_Form::tqh_selection_fields();
		unset( $fields['agreement_accepted'], $fields['maps_proof'] );
		if ( $changing ) {
			unset( $fields['customer_id'], $fields['vehicle_id'] );
			self::tqh_hidden( 'tqh_rental[selection][customer_id]', $record['customer_id'] );
			self::tqh_hidden( 'tqh_rental[selection][vehicle_id]', $record['vehicle_id'] );
		}
		TQH_Catalog_Form::tqh_render( self::$tqh_plugin, $fields, $values, 'tqh_rental[selection]' );
		self::tqh_hidden( 'tqh_rental[service_revision]', null === $service ? 0 : $service['revision'] );
		if ( null !== $service ) {
			echo '<h3>' . esc_html( $service['label'] ) . '</h3><p>' . nl2br( esc_html( $service['data']['agreement'] ) ) . '</p>';
			TQH_Catalog_Form::tqh_render( self::$tqh_plugin, array( 'agreement_accepted' => TQH_Rental_Form::tqh_selection_fields()['agreement_accepted'] ), $values, 'tqh_rental[selection]' );
		}
		echo '<button class="button" type="submit" name="tqh_rental[operation]" value="select">' . esc_html__( 'Load service terms', 'torqueharbor' ) . '</button> ';
		if ( null !== $service ) {
			echo '<button class="button button-primary" type="submit" name="tqh_rental[operation]" value="quote">' . esc_html__( 'Review this rental quote', 'torqueharbor' ) . '</button>';
		}
		echo '</form></section>';
	}

	/**
	 * Shows authoritative quote amounts and actual conditional intake controls.
	 *
	 * @since 1.0.0
	 * @param array|null $record Actual rescheduled rental, otherwise null.
	 * @return void
	 */
	private static function tqh_review( ?array $record ): void {
		$quote    = self::$tqh_quote;
		$pricing  = $quote['pricing'];
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $pricing['currency'] );
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Review rental', 'torqueharbor' ) . '</h2><p>' . esc_html( $quote['selection']['start_at'] . ' → ' . $quote['end_at'] . ' UTC' ) . '</p><ul>';
		foreach ( $pricing['known_charges']['lines'] as $line ) {
			echo '<li>' . esc_html( $line['label'] . ' — ' . TQH_Money::tqh_to_decimal( $line['gross_minor'], $exponent ) . ' ' . $pricing['currency'] ) . '</li>';
		}
		echo '</ul><p>' . esc_html__( 'Refundable security, separate from rental charges', 'torqueharbor' ) . ': ' . esc_html( TQH_Money::tqh_to_decimal( $pricing['security_minor'], $exponent ) . ' ' . $pricing['currency'] ) . '</p><p>' . esc_html__( 'Required prepayment', 'torqueharbor' ) . ': ' . esc_html( TQH_Money::tqh_to_decimal( $quote['checkout']['prepayment_minor'], $exponent ) . ' ' . $pricing['currency'] ) . '</p><p>' . esc_html( $quote['agreement']['text'] ) . '</p>';
		self::tqh_open( 'confirm', $record );
		self::tqh_hidden( 'tqh_rental[quote_id]', $quote['id'] );
		self::tqh_hidden( 'tqh_rental[quote_revision]', $quote['revision'] );
		if ( null === $record && $quote['checkout']['allow_tips'] ) {
			self::tqh_input( 'tqh_rental[tip]', __( 'Optional tip', 'torqueharbor' ), self::tqh_value( 'confirm', 'tip', '0' ) );
		}
		if ( null !== $record ) {
			self::tqh_input( 'tqh_rental[reason]', __( 'Reason for changing the rental', 'torqueharbor' ), self::tqh_value( 'confirm', 'reason' ) );
		}
		foreach ( array( 'booking', 'driver' ) as $scope ) {
			$definitions = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Fields::tqh_definitions( $unit, $scope ) );
			TQH_Data::tqh_require( is_array( $definitions ) );
			$existing = 'confirm' === ( self::$tqh_raw['operation'] ?? '' ) ? ( self::$tqh_raw[ $scope . '_answers' ] ?? array() ) : ( null !== $record ? $record['data'][ 'driver' === $scope ? 'driver_fields' : 'custom_fields' ] : array() );
			TQH_Field_Form::tqh_render(
				$definitions,
				$scope,
				array( $quote['selection']['service_id'] ),
				$existing,
				'tqh_' . $scope . '_answers',
				true,
				false,
				static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $quote ): void {
					TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $quote['selection']['customer_id'], $quote['selection']['vehicle_id'] );
				}
			);
		}
		self::tqh_close( __( 'Confirm this rental', 'torqueharbor' ) );
		echo '</section>';
	}

	/**
	 * Opens a real command form retaining its original failed revision/key.
	 *
	 * @since 1.0.0
	 * @param string     $operation Fixed native action.
	 * @param array|null $record Optional. Actual current rental.
	 * @return void
	 */
	public static function tqh_open( string $operation, ?array $record = null ): void {
		echo '<form method="post">';
		wp_nonce_field( 'tqh_rental_action' );
		self::tqh_hidden( 'tqh_rental[operation]', $operation );
		self::tqh_hidden( 'tqh_rental[key]', self::tqh_value( $operation, 'key', wp_generate_uuid4() ) );
		self::tqh_hidden( 'tqh_rental[id]', null === $record ? 0 : $record['id'] );
		if ( null !== $record ) {
			self::tqh_hidden( 'tqh_rental[revision]', self::tqh_value( $operation, 'revision', (string) $record['revision'] ) );
		}
	}

	/**
	 * Closes an actual action with a visible submit label.
	 *
	 * @since 1.0.0
	 * @param string $label Translated actual action.
	 * @return void
	 */
	public static function tqh_close( string $label ): void {
		echo '<p><button class="button button-primary" type="submit">' . esc_html( $label ) . '</button></p></form>';
	}

	/**
	 * Outputs a bounded scalar control with an explicit associated label.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed form field name.
	 * @param string $label Customer label.
	 * @param string $value Exact scalar current value.
	 * @param string $type Optional. Fixed input type. Default text.
	 * @return void
	 */
	public static function tqh_input( string $name, string $label, string $value, string $type = 'text' ): void {
		$id = wp_unique_id( 'tqh-rental-' );
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br><input id="' . esc_attr( $id ) . '" type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"></p>';
	}

	/**
	 * Outputs one typed trusted hidden context value.
	 *
	 * @since 1.0.0
	 * @param string     $name Fixed field name.
	 * @param int|string $value Actual scalar identity or form context.
	 * @return void
	 */
	public static function tqh_hidden( string $name, int|string $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
	}

	/**
	 * Returns rejected exact scalar values only for their own form.
	 *
	 * @since 1.0.0
	 * @param string $operation Fixed matching action.
	 * @param string $key Fixed scalar key.
	 * @param string $fallback Optional. Current value. Default empty.
	 * @return string Submitted exact scalar or current value.
	 */
	public static function tqh_value( string $operation, string $key, string $fallback = '' ): string {
		return null !== self::$tqh_error && ( self::$tqh_raw['operation'] ?? '' ) === $operation && is_string( self::$tqh_raw[ $key ] ?? null ) ? self::$tqh_raw[ $key ] : $fallback;
	}

	/**
	 * Returns a rejected structured form tree without casting arrays to text.
	 *
	 * @since 1.0.0
	 * @param string $operation Fixed action.
	 * @param string $key Fixed tree key.
	 * @param array  $fallback Optional. Current tree. Default empty.
	 * @return array Rejected or current structured values.
	 */
	public static function tqh_values( string $operation, string $key, array $fallback = array() ): array {
		return null !== self::$tqh_error && ( self::$tqh_raw['operation'] ?? '' ) === $operation && is_array( self::$tqh_raw[ $key ] ?? null ) ? self::$tqh_raw[ $key ] : $fallback;
	}

	/**
	 * Returns familiar operational labels without exposing internal purpose strings.
	 *
	 * @since 1.0.0
	 * @param string $state Server-fixed actual state.
	 * @return string Human operational label.
	 */
	public static function tqh_label( string $state ): string {
		return array(
			'scheduled'         => __( 'Scheduled', 'torqueharbor' ),
			'started'           => __( 'Picked up', 'torqueharbor' ),
			'returned'          => __( 'Returned', 'torqueharbor' ),
			'canceled'          => __( 'Canceled', 'torqueharbor' ),
			'expired'           => __( 'Expired', 'torqueharbor' ),
			'no_show'           => __( 'No-show', 'torqueharbor' ),
			'pending'           => __( 'Pending approval', 'torqueharbor' ),
			'approved'          => __( 'Approved', 'torqueharbor' ),
			'rejected'          => __( 'Rejected', 'torqueharbor' ),
			'held'              => __( 'Temporary hold', 'torqueharbor' ),
			'confirmed'         => __( 'Confirmed', 'torqueharbor' ),
			'released'          => __( 'Released', 'torqueharbor' ),
			'ready'             => __( 'Ready', 'torqueharbor' ),
			'maintenance'       => __( 'Maintenance hold', 'torqueharbor' ),
			'resource_downtime' => __( 'Resource downtime', 'torqueharbor' ),
			'inactive'          => __( 'Inactive', 'torqueharbor' ),
			'none'              => __( 'No capacity', 'torqueharbor' ),
		)[ $state ] ?? __( 'Requires review', 'torqueharbor' );
	}
	/**
	 * Presents the exact prepared mobile payload before its quote command.
	 *
	 * @since 1.0.0
	 * @param array|null $record Actual rescheduled rental or new rental.
	 * @return void
	 */
	private static function tqh_maps_review( ?array $record ): void {
		if ( '' === self::$tqh_maps_prepared ) {
			return;
		}
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Review mobile travel', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'The address review is prepared. Request the current quote below. Keep this exact form when retrying an uncertain result.', 'torqueharbor' ) . '</p>';
		self::tqh_open( 'quote', $record );
		self::tqh_hidden( 'tqh_rental_maps_prepared', self::$tqh_maps_prepared );
		self::tqh_hidden( 'tqh_rental[service_revision]', TQH_Rental_Form::tqh_scalar( self::$tqh_raw['service_revision'] ?? '0' ) );
		self::tqh_maps_fields( 'tqh_rental[selection]', self::$tqh_raw['selection'] );
		self::tqh_close( __( 'Show current rental quote', 'torqueharbor' ) );
		echo '<p><a href="' . esc_url(
			add_query_arg(
				array(
					'page'          => 'torqueharbor-rentals',
					'tqh_rental_id' => null === $record ? 0 : $record['id'],
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html__( 'Start a new review', 'torqueharbor' ) . '</a></p>';
		echo '</section>';
	}

	/**
	 * Retains only the existing bounded native selection tree as escaped controls.
	 *
	 * @since 1.0.0
	 * @param string $prefix Fixed selected form name.
	 * @param array  $values Original sanitized form values.
	 * @return void
	 */
	private static function tqh_maps_fields( string $prefix, array $values ): void {
		foreach ( $values as $key => $value ) {
			$name = $prefix . '[' . $key . ']';
			if ( is_array( $value ) ) {
				self::tqh_maps_fields( $name, $value );
			} elseif ( is_scalar( $value ) ) {
				self::tqh_hidden( $name, (string) $value );
			}
		}
	}
}
