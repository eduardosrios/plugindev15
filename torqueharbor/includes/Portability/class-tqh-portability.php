<?php
/**
 * Durable reviewed imports with explicit row transactions and partial outcomes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Coordinates selected native imports without replaying uncertain side effects.
 *
 * @since 1.0.0
 */
final class TQH_Portability {
	/**
	 * Registers actual fixed commands outside all guarded units.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Actual shared command dispatcher.
	 */
	public static function tqh_register( TQH_Command_Bus $bus ): void {
		foreach ( array(
			'portability.stage'            => array( __CLASS__, 'tqh_stage' ),
			'portability.settings.result'  => array( 'TQH_Portable_Settings', 'tqh_result' ),
			'portability.preview'          => array( __CLASS__, 'tqh_preview' ),
			'portability.row.apply'        => array( __CLASS__, 'tqh_apply_row' ),
			'portability.row.failure'      => array( __CLASS__, 'tqh_failure' ),
			'portability.row.rollback'     => array( 'TQH_Portability_Rollback', 'tqh_apply' ),
			'portability.settings.preview' => array( 'TQH_Portable_Settings', 'tqh_store_preview' ),
			'portability.settings.apply'   => array( 'TQH_Portable_Settings', 'tqh_apply_policies' ),
		) as $command => $handler ) {
			$bus->tqh_register( $command, $handler, static fn( array $payload, TQH_Actor $actor ): bool => self::tqh_authorize( $command, $payload, $actor ) );
		}
	}

	/**
	 * Rechecks current domain permission and ownership before cached receipts.
	 *
	 * @since 1.0.0
	 * @param string    $command Fixed registered command.
	 * @param array     $payload Actual command input.
	 * @param TQH_Actor $actor Current captured user authority.
	 * @return bool Whether the current operation remains authorized.
	 */
	public static function tqh_authorize( string $command, array $payload, TQH_Actor $actor ): bool {
		if ( 'user' !== $actor->tqh_kind() || ! $actor->tqh_can( 'tqh_manage_imports' ) ) {
			return false;
		}
		if ( str_starts_with( $command, 'portability.settings.' ) && ! $actor->tqh_can( 'tqh_manage_settings' ) ) {
			return false;
		}
		if ( in_array( $command, array( 'portability.stage', 'portability.preview' ), true ) ) {
			return in_array( $payload['kind'] ?? '', array( 'contacts', 'appointments' ), true ) && $actor->tqh_can( 'contacts' === $payload['kind'] ? 'tqh_manage_customers' : 'tqh_manage_bookings' );
		}
		if ( isset( $payload['batch_id'] ) ) {
			return is_int( $payload['batch_id'] ) && 0 < $payload['batch_id'] && ! self::tqh_get( $payload['batch_id'], $actor ) instanceof WP_Error;
		}
		return 'portability.settings.preview' === $command;
	}

	/**
	 * Classifies expected invalid rows in a read snapshot outside command execution.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read-only unit.
	 * @param array            $payload Fixed mapped preview input.
	 * @param TQH_Actor        $actor Current import and domain manager.
	 * @return array Logical row numbers to retain as invalid without creating effects.
	 */
	public static function tqh_invalid_rows_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_authority( $actor );
		TQH_Portability_Values::tqh_shape( $payload, array( 'kind', 'input', 'mapping', 'policy' ) );
		TQH_Data::tqh_require( in_array( $payload['kind'], array( 'contacts', 'appointments' ), true ) && is_array( $payload['input'] ) && is_array( $payload['mapping'] ) && is_array( $payload['policy'] ) && $actor->tqh_can( 'contacts' === $payload['kind'] ? 'tqh_manage_customers' : 'tqh_manage_bookings' ) );
		$csv = $payload['input'];
		TQH_Portability_Values::tqh_shape( $csv, array( 'headers', 'rows' ) );
		TQH_Data::tqh_require( is_array( $csv['headers'] ) && is_array( $csv['rows'] ) && array_is_list( $csv['rows'] ) && 0 < count( $csv['rows'] ) && 200 >= count( $csv['rows'] ) );
		$mapping = TQH_Portability_CSV::tqh_mapping( $payload['kind'], $payload['mapping'], count( $csv['headers'] ) );
		TQH_Portability_Values::tqh_shape( $payload['policy'], array( 'match', 'reminders', 'creation_mail' ) );
		TQH_Data::tqh_require( in_array( $payload['policy']['match'], array( 'skip', 'overwrite' ), true ) );
		$invalid = array();
		foreach ( $csv['rows'] as $position => $source ) {
			try {
				TQH_Data::tqh_require( is_array( $source ) );
				$raw = TQH_Portability_CSV::tqh_map( $source, $mapping );
				if ( 'contacts' === $payload['kind'] ) {
					TQH_Portability_Rows::tqh_contact( $unit, $raw, $payload['policy']['match'], $actor );
				} else {
					TQH_Portability_Rows::tqh_appointment( $unit, $raw, $actor );
				}
			} catch ( TQH_Domain_Exception $error ) {
				$invalid[] = $position + 2;
			}
		}
		return $invalid;
	}

	/**
	 * Prepares row failures outside the bus, then persists a guarded current preview.
	 *
	 * @since 1.0.0
	 * @param array     $payload Parsed bounded CSV and explicit mapping/policies.
	 * @param TQH_Actor $actor Current actual import manager.
	 * @param string    $key Stable preview intent.
	 * @return array|WP_Error Actual protected preview or current refusal.
	 */
	public static function tqh_preview_request( array $payload, TQH_Actor $actor, string $key ): array|WP_Error {
		$invalid = tqh_plugin()->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_invalid_rows_in_unit( $unit, $payload, $actor ) );
		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}
		return tqh_plugin()->tqh_commands()->tqh_execute( 'portability.preview', $payload + array( 'invalid_rows' => $invalid ), $actor, $key );
	}

	/**
	 * Stages only parsed bounded local CSV for the current import manager.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded unit.
	 * @param array            $payload Fixed kind and parsed CSV.
	 * @param TQH_Actor        $actor Current import manager.
	 * @return array Protected staging identity.
	 */
	public static function tqh_stage( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_authority( $actor );
		TQH_Portability_Values::tqh_shape( $payload, array( 'kind', 'input' ) );
		TQH_Data::tqh_require( in_array( $payload['kind'], array( 'contacts', 'appointments' ), true ) && is_array( $payload['input'] ) && $actor->tqh_can( 'contacts' === $payload['kind'] ? 'tqh_manage_customers' : 'tqh_manage_bookings' ) );
		$input = $payload['input'];
		TQH_Portability_Values::tqh_shape( $input, array( 'headers', 'rows' ) );
		TQH_Data::tqh_require( is_array( $input['headers'] ) && is_array( $input['rows'] ) && 64 >= count( $input['headers'] ) && 200 >= count( $input['rows'] ) && 2097152 >= strlen( TQH_Data::tqh_json( $input ) ) );
		$row = $unit->tqh_save_record(
			'portability_source',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'code'     => $payload['kind'],
				'status'   => 'staged',
				'end_at'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'data'     => $input,
			)
		);
		return array( 'id' => $row['id'] );
	}

	/**
	 * Reads a protected staged mapping source, never a filesystem path.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual staging identifier.
	 * @param TQH_Actor $actor Current import/domain manager.
	 * @return array|WP_Error Actual current staged CSV.
	 */
	public static function tqh_source( int $id, TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				TQH_Portability_Values::tqh_authority( $actor );
				$row = TQH_Portability_Values::tqh_record( $unit, 'portability_source', $id );
				TQH_Data::tqh_require( $row['owner_id'] === $actor->tqh_user_id() && $row['end_at'] > gmdate( 'Y-m-d H:i:s' ) && $actor->tqh_can( 'contacts' === $row['code'] ? 'tqh_manage_customers' : 'tqh_manage_bookings' ) );
				return $row;
			}
		);
	}

	/**
	 * Rolls back only actual unchanged new targets and reports each refusal.
	 *
	 * @since 1.0.0
	 * @param int       $batch_id Actual owned import batch.
	 * @param TQH_Actor $actor Current import and domain manager.
	 * @return array|WP_Error Actual summary and individual rollback refusals.
	 */
	public static function tqh_rollback( int $batch_id, TQH_Actor $actor ): array|WP_Error {
		$summary = self::tqh_get( $batch_id, $actor );
		if ( $summary instanceof WP_Error ) {
			return $summary; }
		$refused = array();
		foreach ( $summary['rows'] ?? array() as $row ) {
			if ( 'created' !== ( $row['result']['status'] ?? '' ) ) {
				continue; }
			$result = tqh_plugin()->tqh_commands()->tqh_execute(
				'portability.row.rollback',
				array(
					'batch_id'   => $batch_id,
					'row_number' => $row['row_number'],
				),
				$actor,
				'portability-rollback-' . $batch_id . '-' . $row['row_number']
			);
			if ( $result instanceof WP_Error ) {
				$refused[] = array(
					'row_number' => $row['row_number'],
					'message'    => __( 'Rollback refused: this target changed, progressed, or has protected financial/document/job links.', 'torqueharbor' ),
				); }
		}
		$current = self::tqh_get( $batch_id, $actor );
		return $current instanceof WP_Error ? $current : $current + array( 'rollback_refusals' => $refused );
	}
	/**
	 * Reads only an actual owned import batch with current permissions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read/write unit.
	 * @param int              $id Actual batch identifier.
	 * @param TQH_Actor        $actor Actual current import manager.
	 * @param string           $kind Optional. Expected fixed batch kind. Default empty.
	 * @param bool             $allow_expired Optional. Permit result/rollback reads after expiry. Default false.
	 * @return array Actual protected batch record.
	 */
	public static function tqh_batch( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor, string $kind = '', bool $allow_expired = false ): array {
		TQH_Portability_Values::tqh_authority( $actor );
		$row = TQH_Portability_Values::tqh_record( $unit, 'portability_batch', $id );
		TQH_Data::tqh_require( $row['owner_id'] === $actor->tqh_user_id() && ( '' === $kind || $kind === $row['code'] ) && ( $allow_expired || $row['end_at'] > gmdate( 'Y-m-d H:i:s' ) ) );
		if ( 'contacts' === $row['code'] ) {
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_customers' ) ); }
		if ( 'appointments' === $row['code'] ) {
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_bookings' ) ); }
		if ( 'settings' === $row['code'] ) {
			TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_settings' ) ); }
		return $row;
	}

	/**
	 * Previews mapped rows without creating customers, quotes or appointments.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded preview unit.
	 * @param array            $payload Exact parsed CSV, mapping and explicit policies.
	 * @param TQH_Actor        $actor Actual import and domain manager.
	 * @return array Safe actual preview identity/counts/row decisions.
	 */
	public static function tqh_preview( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_authority( $actor );
		TQH_Portability_Values::tqh_shape( $payload, array( 'kind', 'input', 'mapping', 'policy', 'invalid_rows' ) );
		TQH_Data::tqh_require( in_array( $payload['kind'], array( 'contacts', 'appointments' ), true ) && is_array( $payload['input'] ) && is_array( $payload['mapping'] ) && is_array( $payload['policy'] ) );
		$kind = $payload['kind'];
		$csv  = $payload['input'];
		TQH_Portability_Values::tqh_shape( $csv, array( 'headers', 'rows' ) );
		TQH_Data::tqh_require( is_array( $csv['headers'] ) && is_array( $csv['rows'] ) && array_is_list( $csv['rows'] ) && 0 < count( $csv['rows'] ) && 200 >= count( $csv['rows'] ) );
		$mapping = TQH_Portability_CSV::tqh_mapping( $kind, $payload['mapping'], count( $csv['headers'] ) );
		$policy  = $payload['policy'];
		TQH_Portability_Values::tqh_shape( $policy, array( 'match', 'reminders', 'creation_mail' ) );
		TQH_Data::tqh_require( in_array( $policy['match'], array( 'skip', 'overwrite' ), true ) && in_array( $policy['reminders'], array( 'off', 'future_only' ), true ) && false === $policy['creation_mail'] && ( 'contacts' === $kind || 'skip' === $policy['match'] ) );
		TQH_Data::tqh_require( $actor->tqh_can( 'contacts' === $kind ? 'tqh_manage_customers' : 'tqh_manage_bookings' ) );
		TQH_Data::tqh_require( is_array( $payload['invalid_rows'] ) && array_is_list( $payload['invalid_rows'] ) && 200 >= count( $payload['invalid_rows'] ) );
		foreach ( $payload['invalid_rows'] as $invalid ) {
			TQH_Portability_Values::tqh_integer( $invalid, 2, count( $csv['rows'] ) + 1 );
		}
		$rows = array();
		$seen = array();
		foreach ( $csv['rows'] as $position => $source ) {
			$number = $position + 2;
			$row    = array(
				'row_number' => $number,
				'valid'      => false,
				'raw'        => array(),
				'review'     => array(),
				'error'      => '',
			);
			if ( in_array( $number, $payload['invalid_rows'], true ) ) {
				$row['error'] = TQH_Guarded_Messages::tqh_get( 'This row is invalid or unavailable. Correct its mapped values and create a new preview.', 'torqueharbor' );
				$rows[]       = $row;
				continue;
			}
				TQH_Data::tqh_require( is_array( $source ) );
				TQH_Portability_Values::tqh_shape( $source, array( 'row_number', 'values', 'shape_valid' ) );
				TQH_Data::tqh_require( $number === $source['row_number'] && is_array( $source['values'] ) && array_is_list( $source['values'] ) );
				$raw             = TQH_Portability_CSV::tqh_map( $source, $mapping );
				$row['raw']      = $raw;
				$prepared        = 'contacts' === $kind ? TQH_Portability_Rows::tqh_contact( $unit, $raw, $policy['match'], $actor ) : TQH_Portability_Rows::tqh_appointment( $unit, $raw, $actor );
				$row['review']   = $prepared['review'];
				$row['prepared'] = $prepared;
			if ( isset( $seen[ $prepared['dedupe'] ] ) ) {
				$row['review']['action'] = 'duplicate_skipped';
				$row['duplicate_of']     = $seen[ $prepared['dedupe'] ];
			} else {
				$seen[ $prepared['dedupe'] ] = $number;
			}
				$row['valid'] = true;
			$rows[]           = $row;
		}
		$batch = $unit->tqh_save_record(
			'portability_batch',
			array(
				'owner_id' => $actor->tqh_user_id(),
				'code'     => $kind,
				'label'    => 'contacts' === $kind ? TQH_Guarded_Messages::tqh_get( 'Contact CSV import', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Appointment CSV import', 'torqueharbor' ),
				'status'   => 'preview',
				'end_at'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
				'data'     => array(
					'policy' => $policy,
					'rows'   => $rows,
				),
			)
		);
		return self::tqh_projection( $unit, $batch );
	}

	/**
	 * Projects actual preview rows/results without exporting internal snapshots.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $batch Actual authorized batch.
	 * @return array Safe summary with real row outcomes.
	 */
	public static function tqh_projection( TQH_Unit_Of_Work $unit, array $batch ): array {
		$results = array();
		foreach ( TQH_Portability_Values::tqh_rows( $unit, 'portability_row', array( 'parent_id' => $batch['id'] ) ) as $result ) {
			$results[ $result['code'] ] = array(
				'status'      => $result['status'],
				'target_type' => $result['data']['target_type'] ?? '',
				'target_id'   => $result['data']['target_id'] ?? 0,
				'message'     => $result['data']['message'] ?? '',
			); }
		$rows   = array();
		$counts = array(
			'valid'       => 0,
			'invalid'     => 0,
			'created'     => 0,
			'overwritten' => 0,
			'skipped'     => 0,
			'failed'      => 0,
			'rolled_back' => 0,
		);
		foreach ( $batch['data']['rows'] ?? array() as $source ) {
			$row = array_intersect_key( $source, array_flip( array( 'row_number', 'valid', 'review', 'error', 'duplicate_of' ) ) );
			++$counts[ $source['valid'] ? 'valid' : 'invalid' ];
			$row['result'] = $results[ (string) $source['row_number'] ] ?? null;
			if ( null !== $row['result'] && isset( $counts[ $row['result']['status'] ] ) ) {
				++$counts[ $row['result']['status'] ]; }
			$rows[] = $row;
		}
		$processed = $counts['created'] + $counts['overwritten'] + $counts['skipped'] + $counts['failed'] + $counts['rolled_back'];
		$status    = $processed === $counts['valid'] ? 'finished' : ( 0 < $processed ? 'partial' : 'preview' );
		return array(
			'id'         => $batch['id'],
			'revision'   => $batch['revision'],
			'kind'       => $batch['code'],
			'status'     => $status,
			'expires_at' => $batch['end_at'],
			'policy'     => $batch['data']['policy'] ?? array(),
			'rows'       => $rows,
			'counts'     => $counts,
		);
	}

	/**
	 * Lists recent protected previews for genuine reload/resume controls.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Current authenticated import manager.
	 * @return array|WP_Error Up to twenty actual accessible batch identities.
	 */
	public static function tqh_history( TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
				TQH_Portability_Values::tqh_authority( $actor );
				$items = array();
				foreach ( $unit->tqh_find_records(
					'portability_batch',
					array(
						'owner_id' => $actor->tqh_user_id(),
						'order'    => 'DESC',
					),
					500
				) as $row ) {
					$capabilities = array(
						'contacts'     => 'tqh_manage_customers',
						'appointments' => 'tqh_manage_bookings',
						'settings'     => 'tqh_manage_settings',
					);
					if ( ! isset( $capabilities[ $row['code'] ] ) || ! $actor->tqh_can( $capabilities[ $row['code'] ] ) ) {
						continue; }
					$items[] = array(
						'id'         => $row['id'],
						'kind'       => $row['code'],
						'label'      => $row['label'],
						'created_at' => $row['created_at'],
					);
					if ( 20 === count( $items ) ) {
						break; }
				}
				return $items;
			}
		);
	}
	/**
	 * Returns a protected current import summary after validating actual authority.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual owned batch.
	 * @param TQH_Actor $actor Current import/domain manager.
	 * @return array|WP_Error Actual current summary or refusal.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$batch = self::tqh_batch( $unit, $id, $actor, '', true );
				return 'settings' === $batch['code'] ? array(
					'id'       => $batch['id'],
					'revision' => $batch['revision'],
					'kind'     => 'settings',
					'status'   => $batch['status'],
					'sections' => $batch['data']['sections'],
					'bindings' => $batch['data']['bindings'],
					'results'  => $batch['data']['results'],
				) : self::tqh_projection( $unit, $batch );
			}
		);
	}

	/**
	 * Applies one actual row, rechecking current bindings inside its transaction.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Actual guarded row unit.
	 * @param array            $payload Fixed batch_id and row_number.
	 * @param TQH_Actor        $actor Current authorized manager.
	 * @return array Actual durable row identity/status.
	 */
	public static function tqh_apply_row( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_shape( $payload, array( 'batch_id', 'row_number' ) );
		$batch = self::tqh_batch( $unit, TQH_Portability_Values::tqh_integer( $payload['batch_id'], 1 ), $actor );
		TQH_Data::tqh_require( in_array( $batch['code'], array( 'contacts', 'appointments' ), true ) );
		$number   = TQH_Portability_Values::tqh_integer( $payload['row_number'], 2, count( $batch['data']['rows'] ) + 1 );
		$existing = self::tqh_result( $unit, $batch['id'], $number );
		if ( null !== $existing ) {
			return array(
				'id'     => $existing['id'],
				'status' => $existing['status'],
			); }
		$row = $batch['data']['rows'][ $number - 2 ];
		TQH_Data::tqh_require( true === $row['valid'] );
		if ( isset( $row['duplicate_of'] ) || 'skip' === ( $row['review']['action'] ?? '' ) ) {
			return self::tqh_save_result( $unit, $batch, $number, 'skipped', array() ); }
		if ( 'contacts' === $batch['code'] ) {
			$current = TQH_Portability_Rows::tqh_contact( $unit, $row['raw'], $batch['data']['policy']['match'], $actor );
			TQH_Data::tqh_require( $current['match'] === $row['prepared']['match'] );
			$input = $current['input'];
			if ( null !== $current['match'] ) {
				$input += $current['match']; }
			$target  = TQH_Customers::tqh_save( $unit, $input, $actor );
			$type    = 'customer';
			$created = null === $current['match'];
		} else {
			$current = TQH_Portability_Rows::tqh_appointment( $unit, $row['raw'], $actor );
			TQH_Data::tqh_require( $current['binding'] === $row['prepared']['binding'] );
			$target  = TQH_Portability_Rows::tqh_create_appointment(
				$unit,
				$current['input'],
				array(
					'batch_id'      => $batch['id'],
					'row_number'    => $number,
					'creation_mail' => false,
					'reminders'     => $batch['data']['policy']['reminders'],
				),
				$actor
			);
			$type    = 'booking';
			$created = true;
		}
		if ( $created && 'customer' === $type ) {
			$data                = $target['data'];
			$data['portability'] = array(
				'batch_id'      => $batch['id'],
				'row_number'    => $number,
				'creation_mail' => false,
				'reminders'     => 'off',
			);
			$target              = $unit->tqh_save_record(
				$type,
				array(
					'id'   => $target['id'],
					'data' => $data,
				),
				$target['revision']
			);
		}
		return self::tqh_save_result(
			$unit,
			$batch,
			$number,
			$created ? 'created' : 'overwritten',
			array(
				'target_type'     => $type,
				'target_id'       => $target['id'],
				'target_revision' => $target['revision'],
				'target_digest'   => hash( 'sha256', TQH_Data::tqh_json( $target ) ),
				'created'         => $created,
			)
		);
	}

	/**
	 * Finds the single durable outcome for an exact batch row.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current unit.
	 * @param int              $batch_id Actual batch.
	 * @param int              $number Actual logical CSV row number.
	 * @return array|null Actual outcome, or no committed result.
	 */
	public static function tqh_result( TQH_Unit_Of_Work $unit, int $batch_id, int $number ): ?array {
		$rows = $unit->tqh_find_records(
			'portability_row',
			array(
				'parent_id' => $batch_id,
				'code'      => (string) $number,
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $rows ) );
		return $rows[0] ?? null;
	}

	/**
	 * Persists only the actual row outcome and exact created-target evidence.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded row unit.
	 * @param array            $batch Actual authorized batch.
	 * @param int              $number Logical row number.
	 * @param string           $status Actual fixed outcome.
	 * @param array            $data Safe result and internal exact-target binding.
	 * @return array Saved identity/status, never a fake overall success.
	 */
	public static function tqh_save_result( TQH_Unit_Of_Work $unit, array $batch, int $number, string $status, array $data ): array {
		$row = $unit->tqh_save_record(
			'portability_row',
			array(
				'parent_id' => $batch['id'],
				'owner_id'  => $batch['owner_id'],
				'code'      => (string) $number,
				'status'    => $status,
				'label'     => $batch['label'],
				'data'      => $data,
			)
		);
		return array(
			'id'     => $row['id'],
			'status' => $status,
		);
	}

	/**
	 * Records a failed rolled-back row only if no real success was committed.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit New guarded outcome unit.
	 * @param array            $payload Actual batch/row plus safe failure message.
	 * @param TQH_Actor        $actor Current import/domain manager.
	 * @return array Actual durable existing/failed result.
	 */
	public static function tqh_failure( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Portability_Values::tqh_shape( $payload, array( 'batch_id', 'row_number', 'message' ) );
		$batch = self::tqh_batch( $unit, TQH_Portability_Values::tqh_integer( $payload['batch_id'], 1 ), $actor );
		TQH_Data::tqh_require( in_array( $batch['code'], array( 'contacts', 'appointments' ), true ) );
		$number   = TQH_Portability_Values::tqh_integer( $payload['row_number'], 2, count( $batch['data']['rows'] ) + 1 );
		$existing = self::tqh_result( $unit, $batch['id'], $number );
		return null === $existing ? self::tqh_save_result( $unit, $batch, $number, 'failed', array( 'message' => TQH_Portability_Values::tqh_text( $payload['message'], 1000, true ) ) ) : array(
			'id'     => $existing['id'],
			'status' => $existing['status'],
		);
	}

	/**
	 * Runs independent normal guarded row commands with honest partial outcomes.
	 *
	 * @since 1.0.0
	 * @param int       $batch_id Actual owned preview.
	 * @param TQH_Actor $actor Current import/domain manager.
	 * @return array|WP_Error Current committed summary or unavailable read.
	 */
	public static function tqh_apply( int $batch_id, TQH_Actor $actor ): array|WP_Error {
		$summary = self::tqh_get( $batch_id, $actor );
		if ( $summary instanceof WP_Error ) {
			return $summary; }
		if ( 'settings' === $summary['kind'] ) {
			return new WP_Error( 'tqh_import_kind', __( 'Use the reviewed settings apply action for this preview.', 'torqueharbor' ) ); }
		foreach ( $summary['rows'] as $row ) {
			if ( ! $row['valid'] || null !== $row['result'] ) {
				continue; }
			$payload = array(
				'batch_id'   => $batch_id,
				'row_number' => $row['row_number'],
			);
			$result  = tqh_plugin()->tqh_commands()->tqh_execute( 'portability.row.apply', $payload, $actor, 'portability-row-' . $batch_id . '-' . $row['row_number'] );
			if ( $result instanceof WP_Error ) {
				$message  = __( 'This row was not applied. Current data, capacity or permissions changed; create a new preview after review.', 'torqueharbor' );
				$recorded = tqh_plugin()->tqh_commands()->tqh_execute( 'portability.row.failure', $payload + array( 'message' => $message ), $actor, 'import-failure-' . $batch_id . '-' . $row['row_number'] );
				if ( $recorded instanceof WP_Error ) {
					return $recorded; }
			}
		}
		return self::tqh_get( $batch_id, $actor );
	}
}
