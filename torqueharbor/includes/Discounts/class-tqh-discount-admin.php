<?php
/**
 * Native coupon, corporate terms, loyalty and stored-value management.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses actual guarded producers, typed related pickers and retained form errors.
 *
 * @since 1.0.0
 */
final class TQH_Discount_Admin {
	/**
	 * Installs actual shell content and nonce-protected coupon CSV transport.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'tqh_admin_render_catalog', array( __CLASS__, 'tqh_render' ), 60, 2 );
		add_action( 'tqh_admin_render_overview', array( __CLASS__, 'tqh_render' ), 60, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'tqh_assets' ) );
		add_action( 'admin_post_tqh_coupon_csv', array( __CLASS__, 'tqh_csv' ) );
	}

	/**
	 * Loads existing real relation controls on the payment-manager Overview mount.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_assets(): void {
		if ( ! current_user_can( 'tqh_manage_payments' ) || 'torqueharbor' !== self::tqh_input( 'page', INPUT_GET ) ) {
			return;
		}
		$main = TQH_PATH . 'torqueharbor.php';
		wp_enqueue_style( 'tqh-catalog', plugins_url( 'assets/css/catalog/catalog.css', $main ), array( 'tqh-admin' ), '1.0.0' );
		wp_enqueue_script( 'tqh-catalog', plugins_url( 'assets/js/catalog/catalog.js', $main ), array( 'jquery' ), '1.0.0', true );
		wp_add_inline_script(
			'tqh-catalog',
			'window.tqhCatalog=' . wp_json_encode(
				array(
					'url'      => admin_url( 'admin-ajax.php' ),
					'nonce'    => wp_create_nonce( 'tqh_catalog_lookup' ),
					'empty'    => __( 'No matching records.', 'torqueharbor' ),
					'failed'   => __( 'Records could not be loaded. Try again.', 'torqueharbor' ),
					'limit'    => __( 'The configured row limit was reached.', 'torqueharbor' ),
					'selected' => __( 'Selected', 'torqueharbor' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Reads only a bounded native scalar, preserving meaningful original text.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed field name.
	 * @param int    $source INPUT_GET or INPUT_POST.
	 * @param string $fallback Optional. Missing value. Default empty.
	 * @return string Validated original scalar.
	 */
	public static function tqh_input( string $name, int $source, string $fallback = '' ): string {
		$value = filter_input( $source, $name, FILTER_CALLBACK, array( 'options' => array( 'TQH_Catalog_Admin', 'tqh_scalar' ) ) );
		TQH_Data::tqh_require( null === $value || is_string( $value ) );
		return null === $value ? $fallback : $value;
	}

	/**
	 * Resolves a fixed section, actual capability and typed producer fields.
	 *
	 * @since 1.0.0
	 * @param string $section Fixed section key.
	 * @return array Section label/type/command/capability/fields.
	 */
	private static function tqh_section( string $section ): array {
		$definitions = array(
			'coupon'  => array(
				'label'   => __( 'Coupons', 'torqueharbor' ),
				'command' => 'coupons.save',
				'cap'     => 'tqh_manage_catalog',
				'fields'  => TQH_Coupons::tqh_fields(),
				'type'    => 'coupon',
			),
			'fleet'   => array(
				'label'   => __( 'Corporate and fleet terms', 'torqueharbor' ),
				'command' => 'discounts.fleet.save',
				'cap'     => 'tqh_manage_catalog',
				'fields'  => TQH_Discounts::tqh_fleet_fields(),
				'type'    => 'fleet_terms',
			),
			'loyalty' => array(
				'label'   => __( 'Loyalty', 'torqueharbor' ),
				'command' => 'loyalty.policy.save',
				'cap'     => 'tqh_manage_catalog',
				'fields'  => TQH_Loyalty::tqh_fields(),
				'type'    => 'loyalty_policy',
			),
			'voucher' => array(
				'label'   => __( 'Stored-value vouchers', 'torqueharbor' ),
				'command' => 'vouchers.issue',
				'cap'     => 'tqh_manage_payments',
				'fields'  => array(),
				'type'    => 'voucher',
			),
		);
		TQH_Data::tqh_require( isset( $definitions[ $section ] ) );
		$result = $definitions[ $section ];
		if ( 'voucher' === $section ) {
			$result['fields'] = array(
				'customer_id' => array_merge(
					TQH_Catalog_Values::tqh_int( __( 'Customer', 'torqueharbor' ), 0, PHP_INT_MAX, 1 ),
					array(
						'record_type'  => 'customer',
						'lookup_scope' => 'voucher',
					)
				),
				'label'       => TQH_Catalog_Values::tqh_text( __( 'Voucher label', 'torqueharbor' ), 190, false, true ),
				'code'        => TQH_Catalog_Values::tqh_text( __( 'Private code; copy it securely for the customer', 'torqueharbor' ), 64, false, true ),
				'currency'    => TQH_Catalog_Values::tqh_text( __( 'ISO currency', 'torqueharbor' ), 3, false, true ),
				'value_minor' => array_merge( TQH_Catalog_Values::tqh_int( __( 'Issued value in the selected currency', 'torqueharbor' ), 0, TQH_Money::TQH_MAX_AMOUNT, 1 ), array( 'money' => true ) ),
				'expires_at'  => TQH_Catalog_Values::tqh_text( __( 'Expires in UTC: YYYY-MM-DD HH:MM:SS; blank has no expiry', 'torqueharbor' ), 19 ),
			);
		}
		return $result;
	}

	/**
	 * Converts human money/percentage values without float coercion.
	 *
	 * @since 1.0.0
	 * @param string $section Actual fixed editor.
	 * @param array  $raw Original validated native form tree.
	 * @param array  $fields Actual server-defined schema.
	 * @return array Typed domain values.
	 */
	public static function tqh_parse( string $section, array $raw, array $fields ): array {
		$discount = in_array( $section, array( 'coupon', 'fleet' ), true );
		$value    = $raw['value'] ?? null;
		if ( $discount ) {
			unset( $raw['value'], $fields['value'] );
		}
		$result = TQH_Catalog_Form::tqh_parse( $raw, $fields );
		if ( $discount ) {
			$exponent = 'percent' === $result['kind'] ? 2 : TQH_Pricing::tqh_known_currency_exponent( $result['currency'] );
			TQH_Data::tqh_require( null !== $exponent && is_string( $value ) );
			$result['value'] = TQH_Money::tqh_from_decimal( $value, $exponent, 'percent' === $result['kind'] ? 10000 : TQH_Money::TQH_MAX_AMOUNT );
		}
		foreach ( array( 'starts_at', 'expires_at' ) as $date ) {
			if ( array_key_exists( $date, $result ) && '' === $result[ $date ] ) {
				$result[ $date ] = null;
			}
		}
		return $result;
	}

	/**
	 * Reads actual manager rows in one coherent bounded page.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param array      $definition Fixed section definition.
	 * @param int        $offset Current page offset.
	 * @return array|WP_Error Actual records/total, never an invented empty pass.
	 */
	private static function tqh_page( TQH_Plugin $plugin, array $definition, int $offset ): array|WP_Error {
		$actor = TQH_Actor::tqh_current_user();
		return $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $definition, $actor, $offset ): array {
				TQH_Data::tqh_require( $actor->tqh_can( $definition['cap'] ) );
				$rows = TQH_Discount_Values::tqh_rows(
					$unit,
					$definition['type'],
					array(
						'order_by' => 'id',
						'order'    => 'DESC',
					)
				);
				return array(
					'items' => array_slice( $rows, $offset, 20 ),
					'total' => count( $rows ),
				);
			}
		);
	}

	/**
	 * Renders actual editors, stale-safe commands and paginated retained records.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param string     $screen Actual shell screen.
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( ! in_array( $screen, array( 'catalog', 'overview' ), true ) || ( 'overview' === $screen && ! current_user_can( 'tqh_manage_payments' ) ) ) {
			return;
		}
		try {
			$section    = self::tqh_input( 'tqh_discount', INPUT_GET, 'overview' === $screen ? 'voucher' : 'coupon' );
			$definition = self::tqh_section( $section );
			if ( ! current_user_can( $definition['cap'] ) || ( 'overview' === $screen && 'voucher' !== $section ) ) {
				return;
			}
			$id     = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_discount_edit', INPUT_GET, '0' ) );
			$record = 0 < $id ? $plugin->tqh_records()->tqh_get_record( $definition['type'], $id ) : null;
			TQH_Data::tqh_require( ! is_wp_error( $record ) && ( 0 === $id || null !== $record ) );
			if ( 'loyalty' === $section && null === $record ) {
				$policy = $plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => array( 'policy' => TQH_Loyalty::tqh_policy( $unit ) ) );
				TQH_Data::tqh_require( ! is_wp_error( $policy ) );
				$record = $policy['policy'];
				$id     = null === $record ? 0 : $record['id'];
			}
			$revision   = null === $record ? 0 : $record['revision'];
			$values     = null === $record || 'voucher' === $section ? array( 'currency' => 'USD' ) : $record['data'];
			$key        = wp_generate_uuid4();
			$digest     = '';
			$raw_values = false;
			if ( self::tqh_input( 'tqh_d11_section', INPUT_POST ) === $section ) {
				check_admin_referer( 'tqh_d11_save', 'tqh_d11_nonce' );
				try {
					TQH_Data::tqh_require( '1' === self::tqh_input( 'tqh_d11_complete', INPUT_POST ) );
					$id       = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_d11_id', INPUT_POST, '0' ) );
					$revision = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_d11_revision', INPUT_POST, '0' ) );
					$key      = self::tqh_input( 'tqh_d11_key', INPUT_POST );
					TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
					$action = self::tqh_input( 'tqh_d11_action', INPUT_POST );
					if ( 'archive' === $action ) {
						TQH_Data::tqh_require( in_array( $section, array( 'coupon', 'voucher' ), true ) );
						$payload = array(
							'id'       => $id,
							'revision' => $revision,
						);
						$command = 'coupon' === $section ? 'coupons.archive' : 'vouchers.archive';
					} else {
						TQH_Data::tqh_require( 'save' === $action );
						$raw = filter_input(
							INPUT_POST,
							'tqh_d11_values',
							FILTER_CALLBACK,
							array(
								'options' => array( 'TQH_Catalog_Admin', 'tqh_scalar' ),
								'flags'   => FILTER_REQUIRE_ARRAY,
							)
						);
						TQH_Data::tqh_require( is_array( $raw ) );
						$values     = $raw;
						$raw_values = true;
						$payload    = self::tqh_parse( $section, $raw, $definition['fields'] );
						if ( 'voucher' !== $section ) {
							$payload = array_merge(
								array(
									'id'       => $id,
									'revision' => $revision,
								),
								$payload
							);
						}
						$command = $definition['command'];
					}
					$digest = hash( 'sha256', TQH_Data::tqh_json( array( $command, $payload ) ) );
					$prior  = self::tqh_input( 'tqh_d11_digest', INPUT_POST );
					if ( '' !== $prior && ! hash_equals( $prior, $digest ) ) {
						$key = wp_generate_uuid4();
					}
					$saved = $plugin->tqh_commands()->tqh_execute( $command, $payload, TQH_Actor::tqh_current_user(), $key );
					if ( is_wp_error( $saved ) ) {
						echo '<p role="alert">' . esc_html( $saved->get_error_message() ) . '</p>';
					} else {
						echo '<p role="status">' . esc_html__( 'The actual record was saved. Review its current state below.', 'torqueharbor' ) . '</p>';
						$record = $plugin->tqh_records()->tqh_get_record( $definition['type'], $saved['id'] );
						TQH_Data::tqh_require( is_array( $record ) );
						$id         = $record['id'];
						$revision   = $record['revision'];
						$values     = 'voucher' === $section ? array( 'currency' => 'USD' ) : $record['data'];
						$raw_values = false;
						$key        = wp_generate_uuid4();
						$digest     = '';
					}
				} catch ( TQH_Domain_Exception $failure ) {
					echo '<p role="alert">' . esc_html( $failure->getMessage() ) . '</p>';
				}
			}
			echo '<section class="tqh-panel tqh-d11"><h2>' . esc_html( $definition['label'] ) . '</h2><nav aria-label="' . esc_attr__( 'Discount and value sections', 'torqueharbor' ) . '">';
			foreach ( array( 'coupon', 'fleet', 'loyalty', 'voucher' ) as $tab ) {
				$tab_definition = self::tqh_section( $tab );
				if ( current_user_can( $tab_definition['cap'] ) && ( 'catalog' === $screen || 'voucher' === $tab ) ) {
					echo '<a class="button" href="' . esc_url( self::tqh_url( $screen, $tab ) ) . '" ' . ( $tab === $section ? 'aria-current="page"' : '' ) . '>' . esc_html( $tab_definition['label'] ) . '</a> ';
				}
			}
			echo '</nav><p>' . esc_html__( 'Fixed discounts use the selected currency; percentages use 0 to 100 with up to two decimal places. Discounts apply to eligible charges before tax, never refundable security. Private coupons require permitted customers. Zero usage limits are unlimited. Turning loyalty off preserves existing rewards. Corporate catalog visibility still follows the service customer permissions.', 'torqueharbor' ) . '</p>';
			self::tqh_list( $plugin, $definition, $screen, $section );
			if ( 'voucher' === $section && null !== $record ) {
				self::tqh_voucher_detail( $record['id'] );
			}
			$fields = $definition['fields'];
			if ( isset( $fields['value'] ) ) {
				$fields['value'] = TQH_Catalog_Values::tqh_text( __( 'Discount amount, or percentage when kind is Percent', 'torqueharbor' ), 30, false, true );
				if ( ! $raw_values && isset( $values['value'] ) ) {
					$exponent        = 'percent' === $values['kind'] ? 2 : TQH_Pricing::tqh_known_currency_exponent( $values['currency'] );
					$values['value'] = TQH_Money::tqh_to_decimal( $values['value'], $exponent ?? 2 );
				}
			}
			if ( 'voucher' === $section && ! isset( $values['code'] ) ) {
				$values['code'] = strtoupper( bin2hex( random_bytes( 16 ) ) );
			}
			echo '<h3>' . esc_html( 'voucher' === $section ? __( 'Issue new stored value', 'torqueharbor' ) : __( 'Save definition', 'torqueharbor' ) ) . '</h3>';
			if ( 'voucher' === $section ) {
				echo '<p>' . esc_html__( 'Issue only value you authorize locally. This does not record a cash receipt. Copy the private code before saving; saved lists show only its suffix. Archiving or expiry preserves unused value and history. Refunds restore original stored value without renewing expired or archived vouchers.', 'torqueharbor' ) . '</p>';
			}
			echo '<form method="post" class="tqh-catalog-form">';
			wp_nonce_field( 'tqh_d11_save', 'tqh_d11_nonce' );
			foreach ( array(
				'tqh_d11_section'  => $section,
				'tqh_d11_id'       => (string) $id,
				'tqh_d11_revision' => (string) $revision,
				'tqh_d11_key'      => $key,
				'tqh_d11_digest'   => $digest,
			) as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
			TQH_Catalog_Form::tqh_render( $plugin, $fields, $values, 'tqh_d11_values' );
			echo '<input type="hidden" name="tqh_d11_complete" value="1"><p><button class="button button-primary" name="tqh_d11_action" value="save">' . esc_html__( 'Save', 'torqueharbor' ) . '</button>';
			if ( 0 < $id && in_array( $section, array( 'coupon', 'voucher' ), true ) && null !== $record && 0 === $record['archived'] ) {
				echo ' <button class="button" name="tqh_d11_action" value="archive" formnovalidate>' . esc_html__( 'Archive selected record', 'torqueharbor' ) . '</button>';
			}
			echo '</p></form>';
			if ( 'coupon' === $section ) {
				self::tqh_csv_form();
			}
			echo '</section>';
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<p role="alert">' . esc_html( $failure->getMessage() ) . '</p>';
		}
	}

	/**
	 * Renders an actual page with working selected-record and next/previous links.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param array      $definition Fixed server section.
	 * @param string     $screen Actual shell destination.
	 * @param string     $section Actual fixed section.
	 */
	private static function tqh_list( TQH_Plugin $plugin, array $definition, string $screen, string $section ): void {
		$offset = TQH_Catalog_Form::tqh_integer( self::tqh_input( 'tqh_discount_offset', INPUT_GET, '0' ) );
		$page   = self::tqh_page( $plugin, $definition, $offset );
		if ( is_wp_error( $page ) ) {
			echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p>';
			return;
		}
		echo '<p><a class="button" href="' . esc_url( self::tqh_url( $screen, $section ) ) . '">' . esc_html__( 'New definition', 'torqueharbor' ) . '</a></p><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Record', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Status', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Code or policy', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $page['items'] as $row ) {
			$description = 'voucher' === $section ? '•••• ' . $row['data']['suffix'] : ( 'coupon' === $section ? $row['data']['code'] : ( 'loyalty' === $section ? (string) $row['data']['approved_count'] : $row['data']['payment_mode'] ) );
			echo '<tr><td><a href="' . esc_url( self::tqh_url( $screen, $section, array( 'tqh_discount_edit' => $row['id'] ) ) ) . '">' . esc_html( $row['label'] ) . '</a></td><td>' . esc_html( $row['status'] ) . '</td><td>' . esc_html( $description ) . '</td></tr>';
		}
		echo '</tbody></table><p>' . esc_html( (string) $page['total'] ) . ' ' . esc_html__( 'actual records', 'torqueharbor' ) . '</p>';
		foreach ( array(
			'previous' => max( 0, $offset - 20 ),
			'next'     => $offset + 20,
		) as $direction => $next ) {
			if ( ( 'previous' === $direction && 0 < $offset ) || ( 'next' === $direction && $next < $page['total'] ) ) {
				echo '<a class="button" href="' . esc_url( self::tqh_url( $screen, $section, array( 'tqh_discount_offset' => $next ) ) ) . '">' . esc_html( 'previous' === $direction ? __( 'Previous', 'torqueharbor' ) : __( 'Next', 'torqueharbor' ) ) . '</a> ';
			}
		}
	}

	/**
	 * Shows actual remaining value and immutable partial spend/restoration facts.
	 *
	 * @since 1.0.0
	 * @param int $id Actual selected voucher.
	 */
	private static function tqh_voucher_detail( int $id ): void {
		$result = TQH_Vouchers::tqh_read( array( 'id' => $id ), TQH_Actor::tqh_current_user(), 1 );
		if ( is_wp_error( $result ) ) {
			echo '<p role="alert">' . esc_html( $result->get_error_message() ) . '</p>';
			return;
		}
		$item     = $result['items'][0];
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $item['currency'] );
		echo '<h3>' . esc_html__( 'Remaining value and history', 'torqueharbor' ) . '</h3><p>' . esc_html( $item['currency'] . ' ' . TQH_Money::tqh_to_decimal( $item['balance_minor'], $exponent ?? 2 ) ) . ' — ' . esc_html( $item['usable_now'] ? __( 'Currently usable', 'torqueharbor' ) : __( 'Currently unusable; check status, expiry and balance', 'torqueharbor' ) ) . '</p><ul>';
		foreach ( $item['history'] as $spend ) {
			echo '<li>' . esc_html( $spend['applied_at'] . ' UTC — ' . $item['currency'] . ' ' . TQH_Money::tqh_to_decimal( $spend['amount_minor'], $exponent ?? 2 ) ) . '<ul>';
			foreach ( $spend['restorations'] as $restore ) {
				echo '<li>' . esc_html__( 'Restored:', 'torqueharbor' ) . ' ' . esc_html( $restore['restored_at'] . ' UTC — ' . $item['currency'] . ' ' . TQH_Money::tqh_to_decimal( $restore['amount_minor'], $exponent ?? 2 ) ) . '</li>';
			}
			echo '</ul></li>';
		}
		echo '</ul>';
	}

	/**
	 * Builds only the local authorized shell destination.
	 *
	 * @since 1.0.0
	 * @param string $screen Actual catalog/overview.
	 * @param string $section Actual fixed section.
	 * @param array  $extra Optional. Current page/edit identities. Default empty.
	 * @return string Local native URL.
	 */
	private static function tqh_url( string $screen, string $section, array $extra = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'page'         => 'overview' === $screen ? 'torqueharbor' : 'torqueharbor-catalog',
					'tqh_discount' => $section,
				),
				$extra
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Lists actual customer-useful coupon CSV columns.
	 *
	 * @since 1.0.0
	 * @return array Fixed English source labels.
	 */
	public static function tqh_columns(): array {
		return array(
			'label'              => __( 'Name', 'torqueharbor' ),
			'code'               => __( 'Code', 'torqueharbor' ),
			'status'             => __( 'Status', 'torqueharbor' ),
			'visibility'         => __( 'Visibility', 'torqueharbor' ),
			'currency'           => __( 'Currency', 'torqueharbor' ),
			'kind'               => __( 'Kind', 'torqueharbor' ),
			'value'              => __( 'Value', 'torqueharbor' ),
			'starts_at'          => __( 'Starts in UTC', 'torqueharbor' ),
			'expires_at'         => __( 'Expires in UTC', 'torqueharbor' ),
			'global_limit'       => __( 'Total use limit', 'torqueharbor' ),
			'per_customer_limit' => __( 'Customer use limit', 'torqueharbor' ),
			'usage_count'        => __( 'Actual uses', 'torqueharbor' ),
			'scope'              => __( 'Eligible definitions', 'torqueharbor' ),
		);
	}

	/**
	 * Renders selected-column/delimiter export controls under their own nonce.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_csv_form(): void {
		echo '<h3>' . esc_html__( 'Export coupons', 'torqueharbor' ) . '</h3><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tqh_coupon_csv">';
		wp_nonce_field( 'tqh_coupon_csv', 'tqh_csv_nonce' );
		foreach ( self::tqh_columns() as $column => $label ) {
			echo '<p><label><input type="checkbox" name="tqh_columns[]" value="' . esc_attr( $column ) . '" checked> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<p><label>' . esc_html__( 'Delimiter', 'torqueharbor' ) . ' <select name="tqh_delimiter"><option value="comma">' . esc_html__( 'Comma', 'torqueharbor' ) . '</option><option value="semicolon">' . esc_html__( 'Semicolon', 'torqueharbor' ) . '</option><option value="tab">' . esc_html__( 'Tab', 'torqueharbor' ) . '</option></select></label></p><button class="button">' . esc_html__( 'Download actual coupon CSV', 'torqueharbor' ) . '</button></form>';
	}

	/**
	 * Streams one coherent actual manager export with formula-safe string values.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_csv(): void {
		check_admin_referer( 'tqh_coupon_csv', 'tqh_csv_nonce' );
		if ( ! current_user_can( 'tqh_manage_catalog' ) ) {
			wp_die( esc_html__( 'You cannot export coupons.', 'torqueharbor' ) );
		}
		try {
			$columns    = filter_input(
				INPUT_POST,
				'tqh_columns',
				FILTER_CALLBACK,
				array(
					'options' => array( 'TQH_Catalog_Admin', 'tqh_scalar' ),
					'flags'   => FILTER_REQUIRE_ARRAY,
				)
			);
			$delimiters = array(
				'comma'     => ',',
				'semicolon' => ';',
				'tab'       => "\t",
			);
			$delimiter  = self::tqh_input( 'tqh_delimiter', INPUT_POST );
			TQH_Data::tqh_require( is_array( $columns ) && array_is_list( $columns ) && 0 < count( $columns ) && ! array_diff( $columns, array_keys( self::tqh_columns() ) ) && count( array_unique( $columns ) ) === count( $columns ) && isset( $delimiters[ $delimiter ] ) );
			$actor = TQH_Actor::tqh_current_user();
			$data  = tqh_plugin()->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
					TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_catalog' ) );
					$items = array();
					foreach ( TQH_Discount_Values::tqh_rows(
						$unit,
						'coupon',
						array(
							'order_by' => 'id',
							'order'    => 'ASC',
						)
					) as $row ) {
						$item                = TQH_Coupons::tqh_projection( $row );
						$item['usage_count'] = $unit->tqh_count_records(
							'coupon_redemption',
							array(
								'parent_id' => $row['id'],
								'status'    => 'applied',
							)
						);
						$items[]             = $item;
					}
					return array( 'items' => $items );
				}
			);
			TQH_Data::tqh_require( ! is_wp_error( $data ) );
			nocache_headers();
			header( 'Content-Type: text/csv; charset=UTF-8' );
			header( 'Content-Disposition: attachment; filename="torqueharbor-coupons.csv"' );
			$stream = fopen( 'php://output', 'wb' );
			TQH_Data::tqh_require( false !== $stream );
			fputcsv( $stream, array_map( static fn( string $column ): string => self::tqh_columns()[ $column ], $columns ), $delimiters[ $delimiter ], '"', '' );
			foreach ( $data['items'] as $item ) {
				$values = array();
				foreach ( $columns as $column ) {
					$value = $item[ $column ] ?? '';
					if ( 'value' === $column ) {
						$value = TQH_Money::tqh_to_decimal( $value, 'percent' === $item['kind'] ? 2 : ( TQH_Pricing::tqh_known_currency_exponent( $item['currency'] ) ?? 2 ) );
					}
					$text     = (string) $value;
					$values[] = 1 === preg_match( '/^[\s]*[=+@-]/u', $text ) ? "'" . $text : $text;
				}
				fputcsv( $stream, $values, $delimiters[ $delimiter ], '"', '' );
			}
			exit;
		} catch ( TQH_Domain_Exception $failure ) {
			wp_die( esc_html( $failure->getMessage() ) );
		}
	}
}
