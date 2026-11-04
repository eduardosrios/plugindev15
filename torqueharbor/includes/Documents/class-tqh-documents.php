<?php
/**
 * Immutable sequential financial document snapshots and owned retrieval.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Issues real snapshots under the guard and renders files after it closes.
 *
 * @since 1.0.0
 */
final class TQH_Documents {

	/**
	 * Initialized read/command services.
	 *
	 * @var TQH_Plugin|null
	 */
	private static ?TQH_Plugin $tqh_plugin = null;

	/**
	 * Typed seller identity captured outside any guarded unit.
	 *
	 * @var array
	 */
	private static array $tqh_seller = array();

	/**
	 * Registers issuance and authenticated download handlers without rendering.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized application services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		if ( did_action( 'init' ) ) {
			self::tqh_refresh_seller();
		} else {
			add_action( 'init', array( __CLASS__, 'tqh_refresh_seller' ), 5 );
		}
		$register = static function () use ( $plugin ): void {
			$plugin->tqh_commands()->tqh_register( 'documents.issue', array( __CLASS__, 'tqh_issue' ), array( 'TQH_Finance', 'tqh_authorize_manager' ) );
			$plugin->tqh_commands()->tqh_register( 'documents.estimate.issue', array( 'TQH_Document_Estimates', 'tqh_issue' ), array( 'TQH_Finance', 'tqh_authorize_manager' ) );
		};
		if ( did_action( 'tqh_register_commands' ) ) {
			$register();
		} else {
			add_action( 'tqh_register_commands', $register );
		}
		add_action( 'admin_post_tqh_document_download', array( __CLASS__, 'tqh_download' ) );
		add_action( 'admin_post_tqh_document_bulk', array( __CLASS__, 'tqh_download_bulk' ) );
	}

	/**
	 * Captures typed seller settings before financial command entry.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_refresh_seller(): void {
		$settings         = tqh_finance_settings();
		self::$tqh_seller = $settings instanceof WP_Error ? array() : array_intersect_key( $settings, array_flip( array( 'seller_name', 'seller_address', 'seller_tax_id', 'seller_email', 'document_footer', '_revision' ) ) );
	}

	/**
	 * Returns the already captured seller snapshot without options or callbacks.
	 *
	 * @since 1.0.0
	 * @return array Typed request-local seller values captured before command entry.
	 */
	public static function tqh_seller_snapshot(): array {
		return self::$tqh_seller;
	}

	/**
	 * Issues an immutable original or explicit linked correction snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded write unit.
	 * @param array            $payload Exact account/revision/kind/corrects/note values.
	 * @param TQH_Actor        $actor Actual financial manager.
	 * @return array Actual immutable issued document identity and number.
	 */
	public static function tqh_issue( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Finance::tqh_shape( $payload, array( 'account_id', 'revision', 'kind', 'corrects', 'note' ) );
		$account = TQH_Finance::tqh_for_update( $unit, $payload, $actor );
		if ( ! in_array( $payload['kind'], array( 'invoice', 'estimate', 'contract' ), true ) || '' === ( self::$tqh_seller['seller_name'] ?? '' ) || '' === ( self::$tqh_seller['seller_address'] ?? '' ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_setup', TQH_Guarded_Messages::tqh_get( 'Choose a financial document kind and complete the seller identity in Settings.', 'torqueharbor' ) );
		}
		$corrects = TQH_Money::tqh_integer( $payload['corrects'], PHP_INT_MAX );
		$previous = 0 < $corrects ? $unit->tqh_get_document( $corrects ) : null;
		$note     = TQH_Finance::tqh_text( $payload['note'], 2000, 0 < $corrects );
		if ( 0 < $corrects && ( null === $previous || $previous['record_id'] !== $account['id'] || $previous['kind'] !== $payload['kind'] || 'proposed_repair' === ( $previous['snapshot']['document_scope'] ?? '' ) ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_correction', TQH_Guarded_Messages::tqh_get( 'A correction must reference an issued document of this account and kind.', 'torqueharbor' ) );
		}
		$customer = $unit->tqh_get_record( 'customer', $account['customer_id'] );
		$vehicle  = 0 < $account['vehicle_id'] ? $unit->tqh_get_record( 'vehicle', $account['vehicle_id'] ) : null;
		$target   = $unit->tqh_get_record( $account['data']['target_type'], $account['parent_id'] );
		if ( null === $customer || 0 !== $customer['archived'] || null === $target || $target['vehicle_id'] !== $account['vehicle_id'] || $customer['id'] !== $target['customer_id'] || $target['currency'] !== $account['currency'] || ( $target['data']['financial_account_id'] ?? 0 ) !== $account['id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_subject', TQH_Guarded_Messages::tqh_get( 'The actual customer, vehicle or financial target is unavailable.', 'torqueharbor' ) );
		}
		if ( 'package_purchase' === $target['type'] ) {
			$definition = $unit->tqh_get_record( 'package_definition', $target['parent_id'] );
			$agreement  = $account['data']['agreement'];
			TQH_Data::tqh_require( null !== $definition && 0 === $account['vehicle_id'] && $target['parent_id'] === $target['data']['definition_id'] && $agreement['definition_id'] === $target['data']['definition_id'] && $agreement['definition_revision'] === $target['data']['definition_revision'] && $agreement['definition_snapshot'] === $target['data']['definition_snapshot'] && $account['data']['pricing']['known_charges'] === $target['data']['pricing'] );
		} elseif ( null === $vehicle || $vehicle['id'] !== $target['vehicle_id'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_subject', TQH_Guarded_Messages::tqh_get( 'The actual customer, vehicle or financial target is unavailable.', 'torqueharbor' ) );
		}
		$entries           = TQH_Finance::tqh_entries( $unit, $account['id'] );
		$balance           = TQH_Financial_State::tqh_balance( $account, $entries );
		$customer_snapshot = array(
			'id'       => $customer['id'],
			'revision' => $customer['revision'],
			'name'     => $customer['label'],
		);
		foreach ( array( 'email', 'phone', 'company', 'billing_address' ) as $field ) {
			$customer_snapshot[ $field ] = $customer['data'][ $field ] ?? '';
		}
		$vehicle_snapshot = null === $vehicle ? null : array(
			'id'       => $vehicle['id'],
			'revision' => $vehicle['revision'],
			'label'    => $vehicle['label'],
		);
		foreach ( array( 'plate', 'vin', 'make', 'model', 'year' ) as $field ) {
			if ( null !== $vehicle_snapshot ) {
				$vehicle_snapshot[ $field ] = $vehicle['data'][ $field ] ?? '';
			}
		}
		$lines              = array();
		$approved_snapshots = array();
		$facts              = array();
		foreach ( $entries as $entry ) {
			if ( isset( $entry['data']['estimate_revision_id'] ) ) {
				$approved_snapshots[] = array_intersect_key( $entry['data'], array_flip( array( 'estimate_id', 'estimate_revision_id', 'estimate_revision', 'customer_snapshot', 'approval', 'lines' ) ) );
			}
			if ( in_array( $entry['kind'], array( 'charge', 'adjustment' ), true ) ) {
				foreach ( $entry['data']['lines']['lines'] ?? array() as $line ) {
					$line['id']        = 'ledger:' . $entry['id'] . ':' . $line['id'];
					$line['direction'] = $entry['direction'];
					$lines[]           = $line;
				}
			}
			$fact = array_intersect_key( $entry, array_flip( array( 'id', 'kind', 'direction', 'amount_minor', 'currency', 'created_at' ) ) );
			foreach ( array( 'method', 'reference' ) as $field ) {
				if ( is_string( $entry['data'][ $field ] ?? null ) ) {
					$fact[ $field ] = $entry['data'][ $field ];
				}
			}
			$facts[] = $fact;
		}
		$financial_revisions = array();
		foreach ( $account['data']['financial_revisions'] ?? array() as $revision_id ) {
			$revision = $unit->tqh_get_record( 'financial_revision', $revision_id );
			if ( null === $revision || $revision['parent_id'] !== $account['id'] || 1 !== $revision['revision'] || 'issued' !== $revision['status'] || $revision['currency'] !== $account['currency'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_document_financial_revision', TQH_Guarded_Messages::tqh_get( 'An immutable financial line revision is unavailable.', 'torqueharbor' ) );
			}
			$original = $revision['data'];
			$digest   = $original['digest'];
			unset( $original['digest'] );
			if ( ! hash_equals( $digest, TQH_Financial_State::tqh_digest( $original ) ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_document_revision_digest', TQH_Guarded_Messages::tqh_get( 'The immutable financial revision does not match its original snapshot.', 'torqueharbor' ) );
			}
			foreach ( $revision['data']['lines'] as $line ) {
				$line['id'] = 'revision:' . $revision_id . ':' . $line['direction'] . ':' . $line['id'];
				$lines[]    = $line;
			}
			$financial_revisions[] = $revision;
		}
		if ( array() === $lines && 0 === $balance['charges_minor'] ) {
			$lines = self::tqh_zero_scope( $account['data']['pricing']['known_charges'] );
		}
		$debits  = 0;
		$credits = 0;
		foreach ( $lines as $line ) {
			if ( TQH_Money::tqh_add( $line['net_minor'], $line['tax_minor'] ) !== $line['gross_minor'] ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_document_line_totals', TQH_Guarded_Messages::tqh_get( 'The issued line totals do not reconcile.', 'torqueharbor' ) );
			}
			if ( 'debit' === $line['direction'] ) {
				$debits = TQH_Money::tqh_add( $debits, $line['gross_minor'], PHP_INT_MAX );
			} else {
				$credits = TQH_Money::tqh_add( $credits, $line['gross_minor'], PHP_INT_MAX );
			}
		}
		if ( $credits > $debits || $debits - $credits !== $balance['charges_minor'] ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_document_charge_totals', TQH_Guarded_Messages::tqh_get( 'The immutable document lines do not match the actual charges.', 'torqueharbor' ) );
		}
		$snapshot                        = array(
			'version'            => 1,
			'account_id'         => $account['id'],
			'account_revision'   => $account['revision'],
			'target'             => array(
				'type'     => $account['data']['target_type'],
				'id'       => $target['id'],
				'revision' => $target['revision'],
				'label'    => $target['label'],
				'start_at' => $target['start_at'],
				'end_at'   => $target['end_at'],
			),
			'seller'             => self::$tqh_seller,
			'customer'           => $customer_snapshot,
			'vehicle'            => $vehicle_snapshot,
			'currency'           => $account['currency'],
			'exponent'           => $balance['exponent'],
			'charge_lines'       => $lines,
			'pricing'            => $account['data']['pricing'],
			'agreement'          => $account['data']['agreement'],
			'approved_estimates' => $account['data']['approved_estimates'] ?? array(),
			'policy'             => $account['data']['policy'],
			'balance'            => $balance,
			'facts'              => $facts,
			'corrects'           => $corrects,
			'correction_number'  => null === $previous ? '' : $previous['number'],
			'note'               => $note,
			'issuer_user_id'     => $actor->tqh_user_id(),
			'issuer_digest'      => $actor->tqh_identity(),
		);
		$snapshot['financial_revisions'] = $financial_revisions;
		$snapshot['approved_snapshots']  = $approved_snapshots;
		if ( 'contract' === $payload['kind'] && 'rental' === $account['data']['target_type'] ) {
			TQH_Data::tqh_require( class_exists( 'TQH_Rental_Documents', false ) );
			$snapshot['rental'] = TQH_Rental_Documents::tqh_snapshot_in_unit( $unit, $target );
		}
		$snapshot['digest'] = TQH_Financial_State::tqh_digest( $snapshot );
		$document           = $unit->tqh_issue_document(
			array(
				'record_id'   => $account['id'],
				'kind'        => $payload['kind'],
				'currency'    => $account['currency'],
				'total_minor' => $balance['total_minor'],
				'revision'    => null === $previous ? 1 : $previous['revision'] + 1,
				'snapshot'    => $snapshot,
			)
		);
		$unit->tqh_enqueue(
			'document.issued',
			array(
				'version'     => 1,
				'document_id' => $document['id'],
				'account_id'  => $account['id'],
				'customer_id' => $account['customer_id'],
			),
			'document:' . $document['id']
		);
		return array(
			'id'       => $document['id'],
			'number'   => $document['number'],
			'kind'     => $document['kind'],
			'revision' => $document['revision'],
		);
	}

	/**
	 * Retains checked free scope without inventing a ledger charge or payment.
	 *
	 * @since 1.0.0
	 * @param array $pricing Original server-issued shared pricing output.
	 * @return array Original zero-gross lines with explicit quote provenance.
	 */
	private static function tqh_zero_scope( array $pricing ): array {
		$inputs = array();
		foreach ( $pricing['lines'] as $line ) {
			$line['amount_minor'] = $line['subtotal_minor'];
			unset( $line['subtotal_minor'], $line['net_minor'], $line['tax_minor'], $line['gross_minor'] );
			foreach ( $line['taxes'] as &$tax ) {
				unset( $tax['amount_minor'] );
			}
			unset( $tax );
			$inputs[] = $line;
		}
		$checked = TQH_Quote_Math::tqh_totals( $inputs );
		TQH_Data::tqh_require( 0 === $checked['gross_minor'] && TQH_Financial_State::tqh_digest( $checked ) === TQH_Financial_State::tqh_digest( $pricing ) );
		$lines = $checked['lines'];
		foreach ( $lines as &$line ) {
			$line['id']        = 'quote-zero:' . $line['id'];
			$line['direction'] = 'debit';
		}
		unset( $line );
		return $lines;
	}

	/**
	 * Reads a document only after current account/customer ownership is checked.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual issued document identifier.
	 * @param TQH_Actor $actor Trusted actual manager/customer identity.
	 * @return array|WP_Error Immutable authorized snapshot, never arbitrary file paths.
	 */
	public static function tqh_get( int $id, TQH_Actor $actor ): array|WP_Error {
		if ( null === self::$tqh_plugin ) {
			return new WP_Error( 'tqh_document_unavailable', TQH_Guarded_Messages::tqh_get( 'Documents are unavailable.', 'torqueharbor' ) );
		}
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $id, $actor ): array {
				$document = $unit->tqh_get_document( TQH_Finance::tqh_positive( $id ) );
				if ( null === $document ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_document_missing', TQH_Guarded_Messages::tqh_get( 'This issued document is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
				}
				TQH_Finance::tqh_access( $unit, $document['record_id'], $actor );
				return $document;
			}
		);
	}

	/**
	 * Resolves a bounded selection atomically before any file rendering.
	 *
	 * @since 1.0.0
	 * @param array     $ids One to twenty-five unique real integer document IDs.
	 * @param TQH_Actor $actor Actual owner or financial manager.
	 * @return array|WP_Error Every authorized immutable selected document, or no documents.
	 */
	public static function tqh_bulk( array $ids, TQH_Actor $actor ): array|WP_Error {
		if ( null === self::$tqh_plugin || ! array_is_list( $ids ) || array() === $ids || 25 < count( $ids ) || count( $ids ) !== count( array_unique( $ids, SORT_REGULAR ) ) ) {
			return new WP_Error( 'tqh_document_selection', TQH_Guarded_Messages::tqh_get( 'Select one to twenty-five distinct issued documents.', 'torqueharbor' ) );
		}
		return self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $ids, $actor ): array {
				$documents = array();
				foreach ( $ids as $id ) {
					$document = $unit->tqh_get_document( TQH_Finance::tqh_positive( $id ) );
					if ( null === $document ) {
						TQH_Domain_Exception::tqh_raise( 'tqh_document_selection', TQH_Guarded_Messages::tqh_get( 'One selected issued document is unavailable.', 'torqueharbor' ) );
					}
					TQH_Finance::tqh_access( $unit, $document['record_id'], $actor );
					$documents[] = $document;
				}
				return $documents;
			}
		);
	}

	/**
	 * Renders an actual PDF or validated selected XML after ownership read closes.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual issued document identifier.
	 * @param string    $format pdf or xml.
	 * @param TQH_Actor $actor Actual current manager/customer identity.
	 * @return string|WP_Error Real file bytes, with no publicly stored invoice files.
	 */
	public static function tqh_file( int $id, string $format, TQH_Actor $actor ): string|WP_Error {
		$document = self::tqh_get( $id, $actor );
		if ( $document instanceof WP_Error ) {
			return $document;
		}
		return 'pdf' === $format ? TQH_Document_Renderer::tqh_pdf( array( $document ) ) : ( 'xml' === $format ? TQH_Document_Renderer::tqh_xml( $document ) : new WP_Error( 'tqh_document_format', TQH_Guarded_Messages::tqh_get( 'Choose PDF or XML.', 'torqueharbor' ) ) );
	}

	/**
	 * Delivers actual authorized file bytes through a scoped WordPress action.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_download(): void {
		check_admin_referer( 'tqh_document_download' );
		$id     = filter_input( INPUT_GET, 'document_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$format = filter_input( INPUT_GET, 'format', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		if ( ! is_int( $id ) || ! in_array( $format, array( 'pdf', 'xml' ), true ) ) {
			wp_die( esc_html__( 'Choose an issued document and valid file format.', 'torqueharbor' ), '', array( 'response' => 400 ) );
		}
		$bytes = self::tqh_file( $id, $format, TQH_Actor::tqh_current_user() );
		if ( $bytes instanceof WP_Error ) {
			wp_die( esc_html( $bytes->get_error_message() ), '', array( 'response' => 403 ) );
		}
		self::tqh_send( $bytes, $format, 'torqueharbor-document-' . $id );
	}

	/**
	 * Authorizes every selected document before rendering a combined local file.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_download_bulk(): void {
		check_admin_referer( 'tqh_document_bulk' );
		$ids    = filter_input( INPUT_POST, 'documents', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
		$format = filter_input( INPUT_POST, 'format', FILTER_UNSAFE_RAW, FILTER_REQUIRE_SCALAR );
		if ( ! is_array( $ids ) || ! array_is_list( $ids ) || ! in_array( $format, array( 'pdf', 'xml' ), true ) ) {
			wp_die( esc_html__( 'Select issued documents and a valid file format.', 'torqueharbor' ), '', array( 'response' => 400 ) );
		}
		$typed = array();
		foreach ( $ids as $id ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) || (string) (int) $id !== $id ) {
				wp_die( esc_html__( 'Choose valid issued documents.', 'torqueharbor' ), '', array( 'response' => 400 ) );
			}
			$typed[] = (int) $id;
		}
		$documents = self::tqh_bulk( $typed, TQH_Actor::tqh_current_user() );
		$bytes     = $documents instanceof WP_Error ? $documents : ( 'pdf' === $format ? TQH_Document_Renderer::tqh_pdf( $documents ) : TQH_Document_Renderer::tqh_xml_batch( $documents ) );
		if ( $bytes instanceof WP_Error ) {
			wp_die( esc_html( $bytes->get_error_message() ), '', array( 'response' => 403 ) );
		}
		self::tqh_send( $bytes, $format, 'torqueharbor-documents' );
	}

	/**
	 * Sends already authorized generated bytes, never a caller-selected path.
	 *
	 * @since 1.0.0
	 * @param string $bytes Actual local PDF or XML output.
	 * @param string $format Fixed validated pdf or xml format.
	 * @param string $name Server-generated safe download basename.
	 */
	private static function tqh_send( string $bytes, string $format, string $name ): never {
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Type: ' . ( 'pdf' === $format ? 'application/pdf' : 'application/xml; charset=UTF-8' ) );
		header( 'Content-Disposition: attachment; filename="' . $name . '.' . $format . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new WP_Filesystem_Direct( null );
		$filesystem->put_contents( 'php://output', $bytes );
		exit;
	}
}
