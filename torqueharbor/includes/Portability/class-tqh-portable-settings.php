<?php
/**
 * Versioned portable business settings without connection or identity secrets.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses existing policy producers and preserves every unposted setting/secret.
 *
 * @since 1.0.0
 */
final class TQH_Portable_Settings {
	/**
	 * Exports the explicitly selected safe business sections.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Current import/settings manager.
	 * @return array|WP_Error Versioned portable document, never credentials.
	 */
	public static function tqh_export( TQH_Actor $actor ): array|WP_Error {
		try {
			TQH_Portability_Values::tqh_authority( $actor );
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) );
			$result = tqh_plugin()->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ): array {
					return array(
						'booking' => TQH_Booking_Policy::tqh_current( $unit )['data'],
						'rental'  => TQH_Rental_Policy::tqh_current( $unit )['data'],
					);
				}
			);
			if ( $result instanceof WP_Error ) {
				return $result; }
			$billing = tqh_finance_settings();
			if ( $billing instanceof WP_Error ) {
				return $billing; }
			unset( $billing['_revision'] );
			$portal = TQH_Portal_Settings::tqh_read();
			unset( $portal['_revision'] );
			return array(
				'format'   => 'torqueharbor-settings',
				'version'  => 1,
				'sections' => self::tqh_validate(
					$result + array(
						'billing' => $billing,
						'portal'  => $portal,
					)
				),
			);
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error(); }
	}

	/**
	 * Validates a local JSON document and binds current destination revisions.
	 *
	 * @since 1.0.0
	 * @param string    $bytes Actual bounded uploaded JSON bytes.
	 * @param TQH_Actor $actor Actual authorized settings/import manager.
	 * @param string    $key Stable exact preview intent.
	 * @return array|WP_Error Protected actual preview identity and section names.
	 */
	public static function tqh_preview( string $bytes, TQH_Actor $actor, string $key ): array|WP_Error {
		try {
			TQH_Portability_Values::tqh_authority( $actor );
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) && 1048576 >= strlen( $bytes ) && mb_check_encoding( $bytes, 'UTF-8' ) );
			$document = json_decode( $bytes, true, 32, JSON_THROW_ON_ERROR );
			TQH_Data::tqh_require( is_array( $document ) );
			TQH_Portability_Values::tqh_shape( $document, array( 'format', 'version', 'sections' ) );
			TQH_Data::tqh_require( 'torqueharbor-settings' === $document['format'] && 1 === $document['version'] && is_array( $document['sections'] ) );
			$sections = self::tqh_validate( $document['sections'] );
			$billing  = tqh_finance_settings();
			if ( $billing instanceof WP_Error ) {
				return $billing; }
			$portal = TQH_Portal_Settings::tqh_read();
			return tqh_plugin()->tqh_commands()->tqh_execute(
				'portability.settings.preview',
				array(
					'sections'           => $sections,
					'ordinary_revisions' => array(
						'billing' => $billing['_revision'],
						'portal'  => $portal['_revision'],
					),
				),
				$actor,
				$key
			);
		} catch ( JsonException $error ) {
			return new WP_Error( 'tqh_portability_json', __( 'Upload a valid TorqueHarbor settings JSON document with version 1.', 'torqueharbor' ) );
		} catch ( TQH_Domain_Exception $error ) {
			return $error->tqh_error(); }
	}

	/**
	 * Refuses unknown sections/fields and validates the actual native schemas.
	 *
	 * @since 1.0.0
	 * @param array $sections Submitted portable business values, without identities.
	 * @return array Complete typed values for each posted section only.
	 */
	public static function tqh_validate( array $sections ): array {
		TQH_Data::tqh_require( array() !== $sections && array() === array_diff( array_keys( $sections ), array( 'booking', 'rental', 'billing', 'portal' ) ) );
		foreach ( $sections as $name => $values ) {
			TQH_Data::tqh_require( is_array( $values ) );
			if ( 'booking' === $name ) {
				$sections[ $name ] = TQH_Catalog_Values::tqh_validate( $values, TQH_Booking_Policy::tqh_fields() );
				$policy            = $sections[ $name ];
				TQH_Data::tqh_require( null !== TQH_Pricing::tqh_known_currency_exponent( $policy['prepayment_currency'] ) && ( 'none' !== $policy['prepayment_kind'] || 0 === $policy['prepayment_value'] ) && ( 'percent' !== $policy['prepayment_kind'] || 10000 >= $policy['prepayment_value'] ) );
			} elseif ( 'rental' === $name ) {
				$sections[ $name ] = TQH_Rental_Policy::tqh_validate( $values );
			} elseif ( 'billing' === $name ) {
				$limits = array(
					'seller_name'     => 200,
					'seller_address'  => 2000,
					'seller_tax_id'   => 100,
					'seller_email'    => 254,
					'document_footer' => 2000,
				);
				TQH_Portability_Values::tqh_shape( $values, array_keys( $limits ) );
				foreach ( $limits as $field => $limit ) {
					TQH_Data::tqh_require( TQH_Portability_Values::tqh_text( $values[ $field ], $limit, true ) === $values[ $field ] );
				}
				TQH_Data::tqh_require( '' === $values['seller_email'] || TQH_Guarded_Text::tqh_email( $values['seller_email'] ) );
			} else {
				$fields = array( 'vehicles', 'appointments', 'jobs', 'maintenance', 'rentals', 'entitlements', 'documents', 'balances', 'staff' );
				TQH_Portability_Values::tqh_shape( $values, $fields );
				foreach ( $values as $value ) {
					TQH_Data::tqh_require( is_bool( $value ) ); }
			}
			self::tqh_no_paths( $sections[ $name ] );
		}
		return $sections;
	}

	/**
	 * Rejects host filesystem locations instead of moving them between installs.
	 *
	 * @since 1.0.0
	 * @param array $values Explicit safe settings values.
	 */
	private static function tqh_no_paths( array $values ): void {
		foreach ( $values as $value ) {
			if ( is_array( $value ) ) {
				self::tqh_no_paths( $value ); }
			if ( is_string( $value ) ) {
				foreach ( preg_split( '/\r\n|\r|\n/', $value ) as $line ) {
					TQH_Data::tqh_require( ! str_starts_with( $line, '/' ) && ! str_starts_with( $line, chr( 92 ) . chr( 92 ) ) && 1 !== preg_match( '/^[A-Za-z]:/', $line ) );
				}
			}
		}
	}
	/**
	 * Saves one expiring server-owned destination-bound settings preview.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Validated sections and outside-unit option revisions.
	 * @param TQH_Actor        $actor Actual import/settings manager.
	 * @return array Safe batch identity and actual preview details.
	 */
	public static function tqh_store_preview( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_authority( $actor );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) );
		TQH_Portability_Values::tqh_shape( $payload, array( 'sections', 'ordinary_revisions' ) );
		TQH_Data::tqh_require( is_array( $payload['sections'] ) && is_array( $payload['ordinary_revisions'] ) );
		$sections = self::tqh_validate( $payload['sections'] );
		$bindings = array();
		foreach ( $sections as $name => $values ) {
			if ( in_array( $name, array( 'booking', 'rental' ), true ) ) {
				$current           = 'booking' === $name ? TQH_Booking_Policy::tqh_current( $unit ) : TQH_Rental_Policy::tqh_current( $unit );
				$bindings[ $name ] = array(
					'id'       => $current['id'],
					'revision' => $current['revision'],
				);
			} else {
				$bindings[ $name ] = array( 'revision' => TQH_Portability_Values::tqh_integer( $payload['ordinary_revisions'][ $name ] ?? null ) );
			}
		}
		$row = $unit->tqh_save_record(
			'portability_batch',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'status'   => 'preview',
				'code'     => 'settings',
				'label'    => TQH_Guarded_Messages::tqh_get( 'Business settings import', 'torqueharbor' ),
				'end_at'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'data'     => array(
					'sections' => $sections,
					'bindings' => $bindings,
					'results'  => array(),
				),
			)
		);
		return array(
			'id'         => $row['id'],
			'revision'   => $row['revision'],
			'expires_at' => $row['end_at'],
			'sections'   => array_keys( $sections ),
			'bindings'   => $bindings,
		);
	}

	/**
	 * Applies guarded business policies atomically and leaves options outside units.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded unit.
	 * @param array            $payload Exact batch identity/revision.
	 * @param TQH_Actor        $actor Actual import/settings manager.
	 * @return array Safe current batch identity and actual section results.
	 */
	public static function tqh_apply_policies( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_shape( $payload, array( 'batch_id', 'revision' ) );
		$row = TQH_Portability::tqh_batch( $unit, TQH_Portability_Values::tqh_integer( $payload['batch_id'], 1 ), $actor, 'settings' );
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) && TQH_Portability_Values::tqh_integer( $payload['revision'], 1 ) === $row['revision'] );
		$data = $row['data'];
		foreach ( $data['sections'] as $name => $values ) {
			if ( isset( $data['results'][ $name ] ) || ! in_array( $name, array( 'booking', 'rental' ), true ) ) {
				continue; }
			$binding = $data['bindings'][ $name ];
			if ( 'booking' === $name ) {
				$input = $values;
				if ( 0 < $binding['id'] ) {
					$input += $binding; }
				$saved = TQH_Booking_Policy::tqh_save( $unit, $input, $actor );
			} else {
				$saved = TQH_Rental_Policy::tqh_save( $unit, $binding + array( 'policy' => $values ), $actor );
			}
			$data['results'][ $name ] = array(
				'status'   => 'applied',
				'revision' => $saved['revision'],
			);
		}
		if ( $data === $row['data'] ) {
			return array(
				'id'       => $row['id'],
				'revision' => $row['revision'],
				'results'  => $data['results'],
			);
		}       $row = $unit->tqh_save_record(
			'portability_batch',
			array(
				'id'     => $row['id'],
				'status' => 'applying',
				'data'   => $data,
			),
			$row['revision']
		);
		return array(
			'id'       => $row['id'],
			'revision' => $row['revision'],
			'results'  => $data['results'],
		);
	}

	/**
	 * Applies ordinary native options individually with explicit partial results.
	 *
	 * @since 1.0.0
	 * @param int       $batch_id Actual protected settings preview.
	 * @param int       $revision Actual current batch revision.
	 * @param TQH_Actor $actor Actual import/settings manager.
	 * @return array|WP_Error Genuine applied/failed section outcomes.
	 */
	public static function tqh_apply( int $batch_id, int $revision, TQH_Actor $actor ): array|WP_Error {
		$result = tqh_plugin()->tqh_commands()->tqh_execute(
			'portability.settings.apply',
			array(
				'batch_id' => $batch_id,
				'revision' => $revision,
			),
			$actor,
			'settings-policies-' . $batch_id . '-' . $revision
		);
		if ( $result instanceof WP_Error ) {
			return $result; }
		$batch = tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => TQH_Portability::tqh_batch( $unit, $batch_id, $actor, 'settings' ) );
		if ( $batch instanceof WP_Error ) {
			return $batch; }
		foreach ( $batch['data']['sections'] as $name => $values ) {
			if ( 'applied' === ( $batch['data']['results'][ $name ]['status'] ?? '' ) ) {
				continue;
			}
			if ( ! in_array( $name, array( 'billing', 'portal' ), true ) ) {
				continue; }
			$current = 'billing' === $name ? tqh_finance_settings() : TQH_Portal_Settings::tqh_read();
			if ( $current instanceof WP_Error ) {
				$result['results'][ $name ] = array(
					'status'  => 'failed',
					'message' => $current->get_error_message(),
				);
				continue; }
			$expected       = $batch['data']['bindings'][ $name ]['revision'];
			$current_values = $current;
			unset( $current_values['_revision'] );
			if ( TQH_Data::tqh_json( $current_values ) === TQH_Data::tqh_json( $values ) && $current['_revision'] > $expected ) {
				$saved = array( 'status' => 'complete' ); } elseif ( $current['_revision'] !== $expected ) {
				$saved = new WP_Error( 'tqh_portability_stale', __( 'These settings changed after preview. Create a new preview.', 'torqueharbor' ) ); } else {
								$values['_revision'] = $expected;
								$key                 = 'settings-option-' . $batch_id . '-' . $name;
								$saved               = 'billing' === $name ? tqh_finance_save_settings( $values, $actor, $key ) : TQH_Portal_Settings::tqh_save( $values, $actor, $key );
				}
				$result['results'][ $name ] = $saved instanceof WP_Error ? array(
					'status'  => 'failed',
					'message' => $saved->get_error_message(),
				) : array( 'status' => 'applied' );
		}
		return tqh_plugin()->tqh_commands()->tqh_execute(
			'portability.settings.result',
			array(
				'batch_id' => $batch_id,
				'results'  => $result['results'],
			),
			$actor,
			'settings-results-' . $batch_id . '-' . hash( 'sha256', TQH_Data::tqh_json( $result['results'] ) )
		);
	}

	/**
	 * Retains actual ordinary-option outcomes after their outside-unit producers.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current outcome unit.
	 * @param array            $payload Protected batch and fixed per-section outcomes.
	 * @param TQH_Actor        $actor Current import/settings manager.
	 * @return array Actual durable section results.
	 */
	public static function tqh_result( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_shape( $payload, array( 'batch_id', 'results' ) );
		$row = TQH_Portability::tqh_batch( $unit, TQH_Portability_Values::tqh_integer( $payload['batch_id'], 1 ), $actor, 'settings' );
		TQH_Data::tqh_require( is_array( $payload['results'] ) && array() === array_diff( array_keys( $payload['results'] ), array_keys( $row['data']['sections'] ) ) );
		$data = $row['data'];
		foreach ( $payload['results'] as $name => $result ) {
			TQH_Data::tqh_require( is_array( $result ) && in_array( $result['status'] ?? '', array( 'applied', 'failed' ), true ) );
			if ( in_array( $name, array( 'billing', 'portal' ), true ) ) {
				$data['results'][ $name ] = array(
					'status'  => $result['status'],
					'message' => TQH_Portability_Values::tqh_text( $result['message'] ?? '', 1000, true ),
				);
			}
		}
		$status = count( $data['results'] ) === count( $data['sections'] ) ? 'finished' : 'partial';
		if ( $status !== $row['status'] || TQH_Data::tqh_json( $data ) !== TQH_Data::tqh_json( $row['data'] ) ) {
			$row = $unit->tqh_save_record(
				'portability_batch',
				array(
					'id'     => $row['id'],
					'status' => $status,
					'data'   => $data,
				),
				$row['revision']
			);
		}
		return array(
			'id'       => $row['id'],
			'revision' => $row['revision'],
			'status'   => $status,
			'results'  => $data['results'],
		);
	}
}
