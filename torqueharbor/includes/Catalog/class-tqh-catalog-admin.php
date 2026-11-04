<?php
/**
 * Functional Catalog editor and capability-bound related-record search.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders catalog content inside the shared administrative shell.
 *
 * @since 1.0.0
 */
final class TQH_Catalog_Admin {
	/**
	 * Registers assets and the fixed authenticated lookup route.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'tqh_assets' ) );
		add_action( 'wp_ajax_tqh_catalog_lookup', array( __CLASS__, 'tqh_lookup' ) );
	}

	/**
	 * Enqueues only Catalog assets on its actual destination.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_assets(): void {
		try {
			$page = self::tqh_input( 'page', INPUT_GET );
		} catch ( TQH_Domain_Exception $failure ) {
			return;
		}
		if ( ! ( ( 'torqueharbor-catalog' === $page && ( current_user_can( 'tqh_manage_catalog' ) || current_user_can( 'tqh_manage_staff' ) ) ) || ( 'torqueharbor-calendar' === $page && current_user_can( 'tqh_manage_bookings' ) ) || ( 'torqueharbor-rentals' === $page && current_user_can( 'tqh_manage_rentals' ) ) ) ) {
			return;
		}
		$main = dirname( __DIR__, 2 ) . '/torqueharbor.php';
		wp_enqueue_style( 'tqh-catalog', plugins_url( 'assets/css/catalog/catalog.css', $main ), array( 'tqh-admin' ), '1.0.0' );
		wp_enqueue_script( 'tqh-catalog', plugins_url( 'assets/js/catalog/catalog.js', $main ), array( 'jquery' ), '1.0.0', true );
		wp_add_inline_script(
			'tqh-catalog',
			'window.tqhCatalog = ' . wp_json_encode(
				array(
					'url'      => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'tqh_catalog_lookup' ),
					'empty'    => TQH_Guarded_Messages::tqh_get( 'No matching records.', 'torqueharbor' ),
					'failed'   => TQH_Guarded_Messages::tqh_get( 'The records could not be loaded. Try again.', 'torqueharbor' ),
					'limit'    => TQH_Guarded_Messages::tqh_get( 'The configured row limit has been reached.', 'torqueharbor' ),
					'selected' => TQH_Guarded_Messages::tqh_get( 'Selected', 'torqueharbor' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Returns actual fixed Catalog sections and their guarded command names.
	 *
	 * @since 1.0.0
	 * @return array Fixed labels, record types and commands.
	 */
	private static function tqh_sections(): array {
		return array(
			'services'   => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Services', 'torqueharbor' ),
				'type'    => 'service',
				'command' => 'catalog.service.save',
			),
			'categories' => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Categories', 'torqueharbor' ),
				'type'    => 'service_category',
				'command' => 'catalog.category.save',
			),
			'tags'       => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Tags', 'torqueharbor' ),
				'type'    => 'service_tag',
				'command' => 'catalog.tag.save',
			),
			'extras'     => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Extras', 'torqueharbor' ),
				'type'    => 'service_extra',
				'command' => 'catalog.extra.save',
			),
			'locations'  => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Locations', 'torqueharbor' ),
				'type'    => 'location',
				'command' => 'locations.save',
			),
			'pricing'    => array(
				'label'   => TQH_Guarded_Messages::tqh_get( 'Pricing rules', 'torqueharbor' ),
				'type'    => 'price_rule',
				'command' => 'pricing.rule.save',
			),
		);
	}

	/**
	 * Resolves fixed field definitions; the browser cannot choose a schema file.
	 *
	 * @since 1.0.0
	 * @param string $type Fixed section record type.
	 * @return array Typed fields.
	 */
	private static function tqh_fields( string $type ): array {
		if ( 'location' === $type ) {
			return TQH_Locations::tqh_fields();
		}
		return 'price_rule' === $type ? TQH_Price_Rules::tqh_fields() : TQH_Catalog_Definitions::tqh_fields( $type );
	}

	/**
	 * Renders actual records and typed save controls within the shared shell.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Active plugin services.
	 * @param string     $screen Shared shell destination.
	 * @return void
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( 'catalog' !== $screen ) {
			return;
		}
		if ( ! current_user_can( 'tqh_manage_catalog' ) ) {
			if ( ! current_user_can( 'tqh_manage_staff' ) ) {
				echo '<p>' . esc_html__( 'You cannot manage the catalog.', 'torqueharbor' ) . '</p>';
			}
			return;
		}
		try {
			$sections    = self::tqh_sections();
			$section_key = self::tqh_input( 'tqh_section', INPUT_GET, 'services' );
			if ( ! isset( $sections[ $section_key ] ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_catalog_section', TQH_Guarded_Messages::tqh_get( 'Choose an available Catalog section.', 'torqueharbor' ) );
			}
			$section = $sections[ $section_key ];
			$fields  = self::tqh_fields( $section['type'] );
			$id      = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_edit', INPUT_GET, '0' ) );
			$record  = 0 < $id ? $plugin->tqh_records()->tqh_get_record( $section['type'], $id ) : null;
			if ( is_wp_error( $record ) || ( 0 < $id && null === $record ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_catalog_missing', TQH_Guarded_Messages::tqh_get( 'The selected Catalog record could not be read.', 'torqueharbor' ) );
			}
			$values   = null === $record ? array() : $record['data'];
			$revision = null === $record ? 0 : $record['revision'];
			$key      = wp_generate_uuid4();
			$digest   = '';
			$notice   = '';
			$error    = null;
			if ( 'save' === self::tqh_input( 'tqh_catalog_action', INPUT_POST ) ) {
				check_admin_referer( 'tqh_catalog_save', 'tqh_catalog_nonce' );
				try {
					if ( '1' !== self::tqh_input( 'tqh_catalog_complete', INPUT_POST ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_catalog_truncated', TQH_Guarded_Messages::tqh_get( 'The form was incomplete. Reopen it before saving; the server may have limited the number of fields.', 'torqueharbor' ) );
					}
					$raw = filter_input(
						INPUT_POST,
						'tqh_values',
						FILTER_CALLBACK,
						array(
							'options' => array( __CLASS__, 'tqh_scalar' ),
							'flags'   => FILTER_REQUIRE_ARRAY,
						)
					);
					if ( ! is_array( $raw ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_catalog_form', TQH_Guarded_Messages::tqh_get( 'The Catalog form is missing or malformed.', 'torqueharbor' ) );
					}
					$values   = $raw;
					$id       = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_catalog_id', INPUT_POST, '0' ) );
					$revision = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_catalog_revision', INPUT_POST, '0' ) );
					$key      = self::tqh_input( 'tqh_catalog_key', INPUT_POST );
					if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_catalog_key', TQH_Guarded_Messages::tqh_get( 'Reopen the form to obtain its request identifier.', 'torqueharbor' ) );
					}
					$payload = TQH_Catalog_Form::tqh_parse( $raw, $fields );
					if ( 0 < $id ) {
						$payload['id']       = $id;
						$payload['revision'] = $revision;
					}
					$encoded = wp_json_encode( $payload );
					if ( ! is_string( $encoded ) ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_catalog_encoding', TQH_Guarded_Messages::tqh_get( 'The Catalog values could not be encoded safely.', 'torqueharbor' ) );
					}
					$digest          = hash( 'sha256', $encoded );
					$previous_digest = self::tqh_input( 'tqh_catalog_digest', INPUT_POST );
					if ( '' !== $previous_digest && ! hash_equals( $previous_digest, $digest ) ) {
						$key = wp_generate_uuid4();
					}
					$saved = $plugin->tqh_commands()->tqh_execute( $section['command'], $payload, TQH_Actor::tqh_current_user(), $key );
					if ( is_wp_error( $saved ) ) {
						$error = $saved;
					} else {
						$id       = $saved['id'];
						$revision = $saved['revision'];
						$values   = $saved['data'];
						$key      = wp_generate_uuid4();
						$digest   = '';
						$notice   = TQH_Guarded_Messages::tqh_get( 'Catalog changes saved.', 'torqueharbor' );
					}
				} catch ( TQH_Domain_Exception $failure ) {
					$error = $failure->tqh_error();
				}
			}
			echo '<nav class="tqh-tabs" aria-label="' . esc_attr__( 'Catalog sections', 'torqueharbor' ) . '">';
			foreach ( $sections as $tab => $definition ) {
				echo '<a class="button" href="' . esc_url( self::tqh_url( $tab ) ) . '" ' . ( $tab === $section_key ? 'aria-current="page"' : '' ) . '>' . esc_html( $definition['label'] ) . '</a>';
			}
			echo '</nav>';
			if ( null !== $error ) {
				echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $error->get_error_message() ) . '</p></div>';
			} elseif ( '' !== $notice ) {
				echo '<div class="notice notice-success inline" role="status"><p>' . esc_html( $notice ) . '</p></div>';
			}
			echo '<div class="tqh-catalog-layout"><section class="tqh-panel"><h2>' . esc_html( $section['label'] ) . '</h2>';
			self::tqh_list( $plugin, $section_key, $section['type'] );
			echo '</section><section class="tqh-panel"><h2>' . esc_html( 0 < $id ? TQH_Guarded_Messages::tqh_get( 'Edit record', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Add record', 'torqueharbor' ) ) . '</h2><p>' . esc_html__( 'Empty eligibility lists allow all active records of that kind. Zero optional maxima and charge caps add no upper restriction. Prices use the selected currency. Save location, category and extra definitions before linking them to a service.', 'torqueharbor' ) . '</p>';
			echo '<p>' . esc_html__( 'Diagnostic requests require Estimate required pricing, zero duration and zero base price. Their separate assessment fee never represents the completed repair price. Managed stock at zero is unavailable; unmanaged stock is explicit.', 'torqueharbor' ) . '</p><form method="post" class="tqh-catalog-form">';
			wp_nonce_field( 'tqh_catalog_save', 'tqh_catalog_nonce' );
			foreach ( array(
				'tqh_catalog_action'   => 'save',
				'tqh_catalog_id'       => (string) $id,
				'tqh_catalog_revision' => (string) $revision,
				'tqh_catalog_key'      => $key,
				'tqh_catalog_digest'   => $digest,
			) as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
			TQH_Catalog_Form::tqh_render( $plugin, $fields, $values );
			echo '<input type="hidden" name="tqh_catalog_complete" value="1">';
			submit_button( TQH_Guarded_Messages::tqh_get( 'Save changes', 'torqueharbor' ) );
			echo '</form></section></div>';
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $failure->getMessage() ) . '</p></div>';
		}
	}

	/**
	 * Renders an actual stable record page with search, edit and create links.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Active read services.
	 * @param string     $section Fixed current section.
	 * @param string     $type Fixed section record type.
	 * @return void
	 */
	private static function tqh_list( TQH_Plugin $plugin, string $section, string $type ): void {
		$search  = self::tqh_input( 'tqh_search', INPUT_GET );
		$offset  = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_offset', INPUT_GET, '0' ) );
		$filters = array(
			'order_by' => 'label',
			'order'    => 'ASC',
		);
		if ( '' !== $search ) {
			$filters['search'] = $search;
		}
		$page = $plugin->tqh_records()->tqh_query_records( $type, $filters, 20, $offset );
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p>';
			return;
		}
		echo '<form method="get"><input type="hidden" name="page" value="torqueharbor-catalog"><input type="hidden" name="tqh_section" value="' . esc_attr( $section ) . '"><label for="tqh-catalog-list-search">' . esc_html__( 'Search records', 'torqueharbor' ) . '</label> <input id="tqh-catalog-list-search" type="search" name="tqh_search" value="' . esc_attr( $search ) . '"> <button class="button" type="submit">' . esc_html__( 'Search', 'torqueharbor' ) . '</button></form><p><a class="button" href="' . esc_url( self::tqh_url( $section ) ) . '">' . esc_html__( 'Add record', 'torqueharbor' ) . '</a></p><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Name', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'State', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $page['items'] as $record ) {
			echo '<tr><td><a href="' . esc_url( self::tqh_url( $section, array( 'tqh_edit' => $record['id'] ) ) ) . '">' . esc_html( $record['label'] ) . '</a></td><td>' . esc_html( 0 !== $record['archived'] ? TQH_Guarded_Messages::tqh_get( 'Archived', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Active', 'torqueharbor' ) ) . '</td></tr>';
		}
		if ( array() === $page['items'] ) {
			echo '<tr><td colspan="2">' . esc_html__( 'No matching records.', 'torqueharbor' ) . '</td></tr>';
		}
		/* translators: %s: Number of matching catalog records. */
		echo '</tbody></table><p>' . esc_html( sprintf( TQH_Guarded_Messages::tqh_get( '%s matching records', 'torqueharbor' ), number_format_i18n( $page['total'] ) ) ) . '</p><div class="tqh-catalog-pagination">';
		if ( 0 < $offset ) {
			echo '<a class="button" href="' . esc_url(
				self::tqh_url(
					$section,
					array(
						'tqh_search' => $search,
						'tqh_offset' => max( 0, $offset - 20 ),
					)
				)
			) . '">' . esc_html__( 'Previous', 'torqueharbor' ) . '</a> ';
		}
		$next = TQH_Money::tqh_add( $offset, 20, PHP_INT_MAX );
		if ( $next < $page['total'] ) {
			echo '<a class="button" href="' . esc_url(
				self::tqh_url(
					$section,
					array(
						'tqh_search' => $search,
						'tqh_offset' => $next,
					)
				)
			) . '">' . esc_html__( 'Next', 'torqueharbor' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Returns a private capability-bound page of fixed related record types.
	 *
	 * @since 1.0.0
	 * @return void Sends an authenticated JSON result and terminates.
	 */
	public static function tqh_lookup(): void {
		check_ajax_referer( 'tqh_catalog_lookup', 'nonce' );
		$catalog = current_user_can( 'tqh_manage_catalog' );
		$staff   = current_user_can( 'tqh_manage_staff' );
		try {
			$scope   = self::tqh_input( 'scope', INPUT_POST, 'catalog' );
			$booking = 'booking' === $scope && current_user_can( 'tqh_manage_bookings' );
			$rental  = 'rental' === $scope && current_user_can( 'tqh_manage_rentals' );
			$voucher = 'voucher' === $scope && current_user_can( 'tqh_manage_payments' );
			if ( ! in_array( $scope, array( 'catalog', 'booking', 'rental', 'voucher' ), true ) || ( 'booking' === $scope ? ! $booking : ( 'rental' === $scope ? ! $rental : ( 'voucher' === $scope ? ! $voucher : ( ! $catalog && ! $staff ) ) ) ) ) {
				wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'You cannot use these record selections.', 'torqueharbor' ) ), 403 );
			}
			$type = self::tqh_input( 'record_type', INPUT_POST );
			if ( ! in_array( $type, array( 'service', 'service_category', 'service_tag', 'service_extra', 'location', 'vehicle_category', 'customer', 'resource', 'vehicle', 'wp_user', 'rental_model', 'rental_fleet_unit', 'coupon', 'package_definition', 'financial_account' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_catalog_lookup_type', TQH_Guarded_Messages::tqh_get( 'This record selection is unavailable.', 'torqueharbor' ) );
			}
			$allowed = array( 'service', 'service_category', 'service_tag', 'service_extra', 'location', 'vehicle_category', 'customer', 'resource', 'vehicle', 'coupon', 'package_definition' );
			if ( $staff ) {
				$allowed[] = 'wp_user';
			}
			if ( $voucher ) {
				$allowed = array( 'customer', 'financial_account' );
			} elseif ( $rental ) {
				$allowed = array( 'service', 'service_extra', 'location', 'vehicle_category', 'customer', 'resource', 'vehicle', 'rental_model', 'rental_fleet_unit' );
			} elseif ( $booking ) {
				$allowed = array( 'service', 'service_extra', 'location', 'vehicle_category', 'customer', 'resource', 'vehicle' );
			} elseif ( ! $catalog ) {
				$allowed = array( 'wp_user', 'service', 'location', 'resource' );
			}
			if ( ! in_array( $type, $allowed, true ) ) {
				wp_send_json_error( array( 'message' => TQH_Guarded_Messages::tqh_get( 'You cannot manage these resource selections.', 'torqueharbor' ) ), 403 );
			}
			$offset = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'offset', INPUT_POST, '0' ) );
			$search = self::tqh_input( 'search', INPUT_POST );
			TQH_Data::tqh_require( 255 >= strlen( $search ) );
			if ( 'wp_user' === $type ) {
				$arguments = array(
					'number'      => 20,
					'offset'      => $offset,
					'orderby'     => array(
						'display_name' => 'ASC',
						'ID'           => 'ASC',
					),
					'count_total' => true,
					'fields'      => array( 'ID', 'display_name', 'user_login' ),
				);
				if ( '' !== $search ) {
					$arguments['search']         = '*' . $search . '*';
					$arguments['search_columns'] = array( 'user_login', 'display_name' );
				}
				$users = new WP_User_Query( $arguments );
				$items = array();
				foreach ( $users->get_results() as $user ) {
					$items[] = array(
						'id'    => (int) $user->ID,
						'label' => self::tqh_user_label( $user ),
					);
				}
				$total = (int) $users->get_total();
			} else {
				$filters = array(
					'archived' => 0,
					'status'   => 'financial_account' === $type ? 'open' : 'active',
					'order_by' => 'label',
					'order'    => 'ASC',
				);
				if ( '' !== $search ) {
					$filters['search'] = $search;
				}
				if ( $rental && in_array( $type, array( 'service', 'resource' ), true ) ) {
					$filters[ 'service' === $type ? 'rental_service' : 'rental_resource' ] = true;
				}
				if ( 'vehicle' === $type && ! $booking ) {
					$filters['company_rentable'] = true;
				}
				$page = tqh_plugin()->tqh_records()->tqh_query_records( $type, $filters, 20, $offset );
				if ( is_wp_error( $page ) ) {
					wp_send_json_error( array( 'message' => $page->get_error_message() ), 503 );
				}
				$items = array();
				foreach ( $page['items'] as $record ) {
					$items[] = array(
						'id'    => $record['id'],
						'label' => 'financial_account' === $type ? $record['label'] . ' (#' . $record['id'] . ')' : $record['label'],
					);
				}
				$total = $page['total'];
			}
			wp_send_json_success(
				array(
					'items'  => $items,
					'total'  => $total,
					'offset' => $offset,
					'limit'  => 20,
				)
			);
		} catch ( TQH_Domain_Exception $failure ) {
			wp_send_json_error( array( 'message' => $failure->getMessage() ), 400 );
		}
	}

	/**
	 * Formats a current account without exposing its email or credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User|stdClass $user Actual current account.
	 * @return string Human-readable account choice.
	 */
	public static function tqh_user_label( $user ): string {
		return $user->display_name . ' (' . $user->user_login . ')';
	}

	/**
	 * Validates a bounded original form scalar before field-specific parsing.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original scalar input.
	 * @return string Uncoerced UTF-8 scalar.
	 * @throws TQH_Domain_Exception When shape, encoding or length is invalid.
	 */
	public static function tqh_scalar( $value ): string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) || 30000 < mb_strlen( $value, 'UTF-8' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_input', TQH_Guarded_Messages::tqh_get( 'The request contains an invalid Catalog field.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Reads a scalar without accepting an array as a string or a number.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed field name.
	 * @param int    $input Native input source.
	 * @param string $fallback Optional. Missing-field value. Default empty.
	 * @return string Original bounded field value.
	 */
	private static function tqh_input( string $name, int $input, string $fallback = '' ): string {
		$value = filter_input( $input, $name, FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_scalar' ) ) );
		if ( null === $value ) {
			return $fallback;
		}
		if ( ! is_string( $value ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_catalog_input', TQH_Guarded_Messages::tqh_get( 'The request contains an invalid Catalog field.', 'torqueharbor' ) );
		}
		return $value;
	}

	/**
	 * Builds only the actual Catalog destination with fixed caller-owned values.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed section key.
	 * @param array  $values Optional. Pagination or edit parameters. Default empty.
	 * @return string Local administrative URL.
	 */
	private static function tqh_url( string $section, array $values = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'        => 'torqueharbor-catalog',
					'tqh_section' => $section,
				),
				$values
			),
			admin_url( 'admin.php' )
		);
	}
}
