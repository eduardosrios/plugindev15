<?php
/**
 * Native mapped import/export controls inside the existing shared shell.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps uploads, nonces, downloads and option producers outside transactions.
 *
 * @since 1.0.0
 */
final class TQH_Portability_Admin {
	/**
	 * Actual safe request feedback, never raw transport or database diagnostics.
	 *
	 * @var string
	 */
	private static $tqh_error = '';
	/**
	 * Submitted values preserved after a validation refusal.
	 *
	 * @var array
	 */
	private static $tqh_submitted = array();
	/**
	 * Current result retained for this same request.
	 *
	 * @var array|null
	 */
	private static $tqh_result = null;

	/**
	 * Registers actual fixed page/handler hooks.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'admin_init', array( __CLASS__, 'tqh_handle' ) );
		add_action( 'tqh_admin_render_export_import', array( __CLASS__, 'tqh_render' ) );
	}

	/**
	 * Returns an intentionally parsed scalar form value.
	 *
	 * @since 1.0.0
	 * @param array  $input Actual unslashed submitted fields.
	 * @param string $name Literal fixed field.
	 * @param string $fallback Optional. Empty default.
	 * @return string Exact bounded scalar string.
	 */
	private static function tqh_string( array $input, string $name, string $fallback = '' ): string {
		$value = $input[ $name ] ?? $fallback;
		TQH_Data::tqh_require( is_string( $value ) && 30000 >= strlen( $value ) );
		return $value;
	}

	/**
	 * Reads one genuine local uploaded file, never a posted arbitrary path.
	 *
	 * @since 1.0.0
	 * @return string Actual bounded uploaded bytes.
	 */
	private static function tqh_upload(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce is verified before this helper; exact scalar upload metadata and is_uploaded_file are validated below without corrupting the temporary path.
		$file = $_FILES['tqh_portability_file'] ?? null;
		TQH_Data::tqh_require( is_array( $file ) && UPLOAD_ERR_OK === ( $file['error'] ?? null ) && is_int( $file['size'] ?? null ) && 0 < $file['size'] && 1048576 >= $file['size'] && is_string( $file['tmp_name'] ?? null ) && is_uploaded_file( $file['tmp_name'] ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's verified uploaded temporary file is read once without persisting or accepting a client path.
		$bytes = file_get_contents( $file['tmp_name'] );
		TQH_Data::tqh_require( is_string( $bytes ) && 1048576 >= strlen( $bytes ) );
		return $bytes;
	}

	/**
	 * Executes fixed native actions with current authority and a verified nonce.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_handle(): void {
		if ( ! isset( $_POST['tqh_portability_action'] ) ) {
			return; }
		if ( ! current_user_can( 'tqh_manage_imports' ) ) {
			return; }
		check_admin_referer( 'tqh_portability' );
		try {
			$input               = wp_unslash( $_POST );
			self::$tqh_submitted = $input;
			$action              = self::tqh_string( $input, 'tqh_portability_action' );
			$key                 = self::tqh_string( $input, 'tqh_intent' );
			TQH_Data::tqh_require( 1 === preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) );
			$actor  = TQH_Actor::tqh_current_user();
			$bus    = tqh_plugin()->tqh_commands();
			$result = null;
			if ( 'stage' === $action ) {
				$kind      = self::tqh_string( $input, 'kind' );
				$delimiter = self::tqh_delimiter( self::tqh_string( $input, 'delimiter', 'comma' ) );
				$csv       = TQH_Portability_CSV::tqh_parse( self::tqh_upload(), $delimiter );
				$result    = $bus->tqh_execute(
					'portability.stage',
					array(
						'kind'  => $kind,
						'input' => $csv,
					),
					$actor,
					$key
				);
				if ( ! $result instanceof WP_Error ) {
					self::$tqh_submitted['stage_id'] = (string) $result['id']; }
			} elseif ( 'preview' === $action ) {
				$stage = TQH_Portability::tqh_source( TQH_Portability_Values::tqh_number( self::tqh_string( $input, 'stage_id' ), 1 ), $actor );
				if ( $stage instanceof WP_Error ) {
					$result = $stage; } else {
					$mapping = array();
					TQH_Data::tqh_require( is_array( $input['mapping'] ?? null ) );
					foreach ( $input['mapping'] as $field => $value ) {
						TQH_Data::tqh_require( is_string( $value ) );
						if ( '' !== $value ) {
							$mapping[ $field ] = TQH_Portability_Values::tqh_number( $value, 0, 63 ); }
					}
					$result = TQH_Portability::tqh_preview_request(
						array(
							'kind'    => $stage['code'],
							'input'   => $stage['data'],
							'mapping' => $mapping,
							'policy'  => array(
								'match'         => self::tqh_string( $input, 'match', 'skip' ),
								'creation_mail' => false,
								'reminders'     => self::tqh_string( $input, 'reminders', 'off' ),
							),
						),
						$actor,
						$key
					);
					}
			} elseif ( in_array( $action, array( 'review', 'apply', 'rollback', 'failure_csv', 'settings_apply' ), true ) ) {
				$id = TQH_Portability_Values::tqh_number( self::tqh_string( $input, 'batch_id' ), 1 );
				if ( 'review' === $action ) {
					$result = TQH_Portability::tqh_get( $id, $actor );
				} elseif ( 'apply' === $action ) {
					$result = TQH_Portability::tqh_apply( $id, $actor ); } elseif ( 'rollback' === $action ) {
					$result = TQH_Portability::tqh_rollback( $id, $actor ); } elseif ( 'failure_csv' === $action ) {
										$result = TQH_Portability_Export::tqh_failures( $id, $actor );
						if ( is_string( $result ) ) {
							self::tqh_download( $result, 'torqueharbor-import-failures.csv', 'text/csv; charset=UTF-8' ); }
					} else {
						$result = TQH_Portable_Settings::tqh_apply( $id, TQH_Portability_Values::tqh_number( self::tqh_string( $input, 'revision' ), 1 ), $actor ); }
			} elseif ( 'settings_preview' === $action ) {
				$result = TQH_Portable_Settings::tqh_preview( self::tqh_upload(), $actor, $key );
			} elseif ( 'settings_export' === $action ) {
				$result = TQH_Portable_Settings::tqh_export( $actor );
				if ( is_array( $result ) ) {
					self::tqh_download( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 'torqueharbor-settings-v1.json', 'application/json; charset=UTF-8' ); }
			} elseif ( 'export' === $action ) {
				TQH_Data::tqh_require( is_array( $input['columns'] ?? null ) );
				$columns = $input['columns'];
				foreach ( $columns as $column ) {
					TQH_Data::tqh_require( is_string( $column ) ); }
				$result = TQH_Portability_Export::tqh_export(
					array(
						'kind'      => self::tqh_string( $input, 'kind' ),
						'columns'   => $columns,
						'delimiter' => self::tqh_delimiter( self::tqh_string( $input, 'delimiter', 'comma' ) ),
						'limit'     => TQH_Portability_Values::tqh_number( self::tqh_string( $input, 'limit', '500' ), 1, 5000 ),
						'offset'    => TQH_Portability_Values::tqh_number( self::tqh_string( $input, 'offset', '0' ), 0, 1000000 ),
						'start_at'  => self::tqh_string( $input, 'start_at' ),
						'end_at'    => self::tqh_string( $input, 'end_at' ),
					),
					$actor
				);
				if ( is_array( $result ) ) {
					self::tqh_download( $result['csv'], 'torqueharbor-' . self::tqh_string( $input, 'kind' ) . '.csv', 'text/csv; charset=UTF-8' ); }
			} else {
				TQH_Data::tqh_require( false ); }
			if ( $result instanceof WP_Error ) {
				self::$tqh_error = $result->get_error_message(); } elseif ( is_array( $result ) && isset( $result['id'] ) && 'stage' !== $action ) {
				self::$tqh_result = isset( $result['rollback_refusals'] ) ? $result : TQH_Portability::tqh_get( $result['id'], $actor );
				if ( self::$tqh_result instanceof WP_Error ) {
					self::$tqh_error  = self::$tqh_result->get_error_message();
					self::$tqh_result = null; }
				}
		} catch ( TQH_Domain_Exception $error ) {
			self::$tqh_error = $error->getMessage(); }
	}

	/**
	 * Maps a fixed delimiter control to actual CSV syntax.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed comma, semicolon or tab.
	 * @return string Actual delimiter.
	 */
	private static function tqh_delimiter( string $name ): string {
		TQH_Data::tqh_require( in_array( $name, array( 'comma', 'semicolon', 'tab' ), true ) );
		return array(
			'comma'     => ',',
			'semicolon' => ';',
			'tab'       => "\t",
		)[ $name ];
	}

	/**
	 * Sends a previously authorized scoped export with a fixed safe filename.
	 *
	 * @since 1.0.0
	 * @param string $bytes Actual generated bytes.
	 * @param string $filename Fixed server-owned filename.
	 * @param string $mime Fixed response content type.
	 */
	private static function tqh_download( string $bytes, string $filename, string $mime ): never {
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized generated JSON/quoted CSV is the attachment body, never executable HTML.
		echo $bytes;
		exit;
	}

	/**
	 * Starts a real same-origin action form with fresh nonce and intent.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed server-owned native action.
	 * @param bool   $upload Optional. Genuine upload encoding.
	 */
	private static function tqh_form( string $action, bool $upload = false ): void {
		$read_only = in_array( $action, array( 'export', 'failure_csv', 'settings_export' ), true );
		echo '<form method="post"' . ( $upload ? ' enctype="multipart/form-data"' : '' ) . ( $read_only ? ' data-tqh-read-only="true"' : '' ) . '>';
		wp_nonce_field( 'tqh_portability' );
		echo '<input type="hidden" name="tqh_portability_action" value="' . esc_attr( $action ) . '"><input type="hidden" name="tqh_intent" value="' . esc_attr( wp_generate_uuid4() ) . '">';
	}

	/**
	 * Renders genuine import previews/results and useful safe exports.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_render(): void {
		if ( ! current_user_can( 'tqh_manage_imports' ) ) {
			return; }
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Move business settings and records', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Preview before applying. Imports run one row at a time and retain genuine partial results. Creation messages are always off; reminders require an explicit policy. Existing records and financial history are preserved.', 'torqueharbor' ) . '</p>';
		if ( '' !== self::$tqh_error ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( self::$tqh_error ) . '</p></div>'; }
		$history = TQH_Portability::tqh_history( TQH_Actor::tqh_current_user() );
		if ( is_array( $history ) && array() !== $history ) {
			self::tqh_form( 'review' );
			echo '<p><label>' . esc_html__( 'Recent previews and results', 'torqueharbor' ) . ' <select name="batch_id">';
			foreach ( $history as $batch ) {
				echo '<option value="' . esc_attr( (string) $batch['id'] ) . '">' . esc_html( $batch['created_at'] . ' / ' . $batch['label'] . ' #' . $batch['id'] ) . '</option>'; }
			echo '</select></label> <button class="tqh-button" type="submit">' . esc_html__( 'Open current preview or results', 'torqueharbor' ) . '</button></p></form>';
		}       if ( null !== self::$tqh_result ) {
			self::tqh_review( self::$tqh_result ); }
		$stage_id = self::$tqh_submitted['stage_id'] ?? '';
		if ( is_string( $stage_id ) && '' !== $stage_id ) {
			try {
				$source = TQH_Portability::tqh_source( TQH_Portability_Values::tqh_number( $stage_id, 1 ), TQH_Actor::tqh_current_user() );
				if ( is_array( $source ) ) {
					self::tqh_mapping( $source ); }
			} catch ( TQH_Domain_Exception $error ) {
				echo '<p role="alert">' . esc_html( $error->getMessage() ) . '</p>'; }
		}
		echo '</section><section class="tqh-panel"><h2>' . esc_html__( 'Import contacts or appointments', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'UTF-8 CSV, up to 1 MiB, 200 data rows and 64 columns. Map columns after upload. Appointment references are actual local IDs; duration and prices come from the selected current service. Start times use UTC. Agreements or required custom fields must be satisfied through the ordinary booking workflow.', 'torqueharbor' ) . '</p>';
		self::tqh_form( 'stage', true );
		echo '<p><label>' . esc_html__( 'Record type', 'torqueharbor' ) . ' <select name="kind"><option value="contacts">' . esc_html__( 'Contacts', 'torqueharbor' ) . '</option><option value="appointments">' . esc_html__( 'Appointments and sessions', 'torqueharbor' ) . '</option></select></label></p>';
		self::tqh_delimiter_control();
		echo '<p><label>' . esc_html__( 'CSV file', 'torqueharbor' ) . ' <input type="file" name="tqh_portability_file" accept=".csv,text/csv" required></label></p><button class="tqh-button tqh-button-primary" type="submit">' . esc_html__( 'Upload and map columns', 'torqueharbor' ) . '</button></form></section>';
		self::tqh_export_controls();
		if ( current_user_can( 'tqh_manage_settings' ) ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Business settings JSON', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Version 1 includes booking policy, rental policy, billing identity and portal sections. Posted sections replace their complete values after validation; omitted sections and every connection credential remain unchanged. No users, sessions, database dumps or financial migrations are included.', 'torqueharbor' ) . '</p>';
			self::tqh_form( 'settings_export' );
			echo '<button class="tqh-button" type="submit">' . esc_html__( 'Export settings JSON', 'torqueharbor' ) . '</button></form>';
			self::tqh_form( 'settings_preview', true );
			echo '<p><label>' . esc_html__( 'Settings JSON file', 'torqueharbor' ) . ' <input type="file" name="tqh_portability_file" accept=".json,application/json" required></label></p><button class="tqh-button tqh-button-primary" type="submit">' . esc_html__( 'Preview settings', 'torqueharbor' ) . '</button></form></section>';
		}
	}

	/**
	 * Renders fixed mapping controls with preserved submitted choices.
	 *
	 * @since 1.0.0
	 * @param array $source Actual protected current staged CSV.
	 */
	private static function tqh_mapping( array $source ): void {
		echo '<h3>' . esc_html__( 'Map CSV columns', 'torqueharbor' ) . '</h3>';
		self::tqh_form( 'preview' );
		echo '<input type="hidden" name="stage_id" value="' . esc_attr( (string) $source['id'] ) . '"><div class="tqh-table-wrap"><table class="widefat"><thead><tr><th>' . esc_html__( 'Destination field', 'torqueharbor' ) . '</th><th>' . esc_html__( 'CSV column', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( TQH_Portability_CSV::tqh_fields( $source['code'] ) as $field => $label ) {
			echo '<tr><td><label for="tqh-map-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label></td><td><select id="tqh-map-' . esc_attr( $field ) . '" name="mapping[' . esc_attr( $field ) . ']"><option value="">' . esc_html__( 'Do not import', 'torqueharbor' ) . '</option>';
			foreach ( $source['data']['headers'] as $index => $header ) {
				$value = self::$tqh_submitted['mapping'][ $field ] ?? ( $field === $header ? (string) $index : '' );
				echo '<option value="' . esc_attr( (string) $index ) . '"' . selected( (string) $value, (string) $index, false ) . '>' . esc_html( ( $index + 1 ) . ': ' . $header ) . '</option>';
			}
			echo '</select></td></tr>';
		}
		echo '</tbody></table></div><p>' . esc_html__( 'The first valid occurrence wins for duplicates within this file. Contact matching uses the explicitly mapped email; it never links or verifies a WordPress account.', 'torqueharbor' ) . '</p>';
		if ( 'contacts' === $source['code'] ) {
			echo '<p><label>' . esc_html__( 'Existing matching contact', 'torqueharbor' ) . ' <select name="match"><option value="skip">' . esc_html__( 'Skip', 'torqueharbor' ) . '</option><option value="overwrite"' . selected( self::$tqh_submitted['match'] ?? '', 'overwrite', false ) . '>' . esc_html__( 'Overwrite mapped fields after review', 'torqueharbor' ) . '</option></select></label></p>'; } else {
			echo '<input type="hidden" name="match" value="skip">'; }
			echo '<p><label>' . esc_html__( 'Reminders for imported appointments', 'torqueharbor' ) . ' <select name="reminders"><option value="off">' . esc_html__( 'Off', 'torqueharbor' ) . '</option><option value="future_only"' . selected( self::$tqh_submitted['reminders'] ?? '', 'future_only', false ) . '>' . esc_html__( 'Future reminders only, using current notification policy', 'torqueharbor' ) . '</option></select></label></p><button type="submit" class="tqh-button tqh-button-primary">' . esc_html__( 'Preview mapped rows', 'torqueharbor' ) . '</button></form>';
	}

	/**
	 * Renders actual safe per-row decisions or complete settings values.
	 *
	 * @since 1.0.0
	 * @param array $summary Actual current protected preview/results.
	 */
	private static function tqh_review( array $summary ): void {
		echo '<h3>' . esc_html__( 'Review current preview and results', 'torqueharbor' ) . '</h3><p>' . esc_html( $summary['status'] ) . '</p>';
		if ( 'settings' === $summary['kind'] ) {
			foreach ( $summary['sections'] as $name => $values ) {
				echo '<h4>' . esc_html( ucfirst( $name ) ) . '</h4><pre>' . esc_html( wp_json_encode( $values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) ) . '</pre>';
				if ( isset( $summary['results'][ $name ] ) ) {
					echo '<p>' . esc_html( $summary['results'][ $name ]['status'] . ': ' . ( $summary['results'][ $name ]['message'] ?? '' ) ) . '</p>'; }
			}
			self::tqh_form( 'settings_apply' );
			echo '<input type="hidden" name="batch_id" value="' . esc_attr( (string) $summary['id'] ) . '"><input type="hidden" name="revision" value="' . esc_attr( (string) $summary['revision'] ) . '"><button type="submit" class="tqh-button tqh-button-primary">' . esc_html__( 'Apply these reviewed sections', 'torqueharbor' ) . '</button></form>';
			return;
		}
		echo '<dl class="tqh-summary">';
		foreach ( $summary['counts'] as $name => $count ) {
			echo '<dt>' . esc_html( ucfirst( str_replace( '_', ' ', $name ) ) ) . '</dt><dd>' . esc_html( (string) $count ) . '</dd>'; }
		echo '</dl><div class="tqh-table-wrap"><table class="widefat"><thead><tr><th>' . esc_html__( 'Row', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Preview', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Actual result', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $summary['rows'] as $row ) {
			echo '<tr><td>' . esc_html( (string) $row['row_number'] ) . '</td><td>' . esc_html( $row['valid'] ? implode( ' | ', array_map( static fn( $value ): string => is_scalar( $value ) ? (string) $value : '', $row['review'] ) ) : $row['error'] ) . '</td><td>' . esc_html( null === $row['result'] ? __( 'Not applied', 'torqueharbor' ) : $row['result']['status'] . ' ' . ( $row['result']['message'] ?? '' ) . ( $row['result']['target_id'] ? ' #' . $row['result']['target_id'] : '' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		foreach ( array(
			'apply'       => __( 'Apply valid rows / resume', 'torqueharbor' ),
			'failure_csv' => __( 'Download failure rows', 'torqueharbor' ),
			'rollback'    => __( 'Cancel and archive unchanged new rows', 'torqueharbor' ),
		) as $action => $label ) {
			self::tqh_form( $action );
			echo '<input type="hidden" name="batch_id" value="' . esc_attr( (string) $summary['id'] ) . '"><p><button type="submit" class="tqh-button">' . esc_html( $label ) . '</button></p></form>';
		}
		foreach ( $summary['rollback_refusals'] ?? array() as $refusal ) {
			echo '<p role="alert">' . esc_html( (string) $refusal['row_number'] . ': ' . $refusal['message'] ) . '</p>';
		}       echo '<p>' . esc_html__( 'Rollback never restores overwritten contacts, deletes existing links, removes ledger history or refunds funds. Changed, paid, progressed, document-linked or job-linked targets are refused.', 'torqueharbor' ) . '</p>';
	}

	/**
	 * Renders useful fixed export columns and explicit page/range controls.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_export_controls(): void {
		foreach ( array(
			'contacts'     => __( 'Export contacts', 'torqueharbor' ),
			'appointments' => __( 'Export appointments', 'torqueharbor' ),
		) as $kind => $label ) {
			echo '<section class="tqh-panel"><h2>' . esc_html( $label ) . '</h2>';
			self::tqh_form( 'export' );
			echo '<input type="hidden" name="kind" value="' . esc_attr( $kind ) . '"><fieldset><legend>' . esc_html__( 'Columns', 'torqueharbor' ) . '</legend>';
			foreach ( TQH_Portability_Export::tqh_columns( $kind ) as $column ) {
				echo '<label><input type="checkbox" name="columns[]" value="' . esc_attr( $column ) . '" checked> ' . esc_html( ucfirst( str_replace( '_', ' ', $column ) ) ) . '</label> '; }
			echo '</fieldset>';
			self::tqh_delimiter_control();
			echo '<p><label>' . esc_html__( 'Maximum rows (1–5000)', 'torqueharbor' ) . ' <input type="number" name="limit" min="1" max="5000" value="500" required></label> <label>' . esc_html__( 'Skip rows', 'torqueharbor' ) . ' <input type="number" name="offset" min="0" max="1000000" value="0" required></label></p>';
			if ( 'appointments' === $kind ) {
				echo '<p><label>' . esc_html__( 'Start from UTC (inclusive)', 'torqueharbor' ) . ' <input name="start_at" placeholder="YYYY-MM-DD HH:MM:SS"></label> <label>' . esc_html__( 'Start before UTC (exclusive)', 'torqueharbor' ) . ' <input name="end_at" placeholder="YYYY-MM-DD HH:MM:SS"></label></p>'; }
			echo '<button type="submit" class="tqh-button">' . esc_html__( 'Download selected CSV columns', 'torqueharbor' ) . '</button></form></section>';
		}
	}

	/**
	 * Renders an actual delimiter choice with familiar labels.
	 *
	 * @since 1.0.0
	 */
	private static function tqh_delimiter_control(): void {
		echo '<p><label>' . esc_html__( 'CSV delimiter', 'torqueharbor' ) . ' <select name="delimiter"><option value="comma">' . esc_html__( 'Comma', 'torqueharbor' ) . '</option><option value="semicolon">' . esc_html__( 'Semicolon', 'torqueharbor' ) . '</option><option value="tab">' . esc_html__( 'Tab', 'torqueharbor' ) . '</option></select></label></p>';
	}
}
