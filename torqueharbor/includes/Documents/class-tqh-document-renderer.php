<?php
/**
 * Offline genuine PDF and schema-validated XML document rendering.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders only server-authored escaped snapshots after transaction closure.
 *
 * @since 1.0.0
 */
final class TQH_Document_Renderer {

	/**
	 * Escapes original UTF-8 text for the fixed PDF HTML template.
	 *
	 * @since 1.0.0
	 * @param mixed $value Snapshot scalar text or integer.
	 * @return string Escaped text preserving valid original Unicode.
	 */
	public static function tqh_escape( $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Formats signed document amounts without floating-point conversion.
	 *
	 * @since 1.0.0
	 * @param int    $amount Nonnegative exact integer minor units.
	 * @param int    $exponent Actual authoritative currency exponent.
	 * @param string $direction Optional. Ledger debit or credit. Default debit.
	 * @return string Exact signed decimal text for display only.
	 */
	public static function tqh_amount( int $amount, int $exponent, string $direction = 'debit' ): string {
		return ( 'credit' === $direction && 0 < $amount ? '-' : '' ) . TQH_Money::tqh_to_decimal( $amount, $exponent );
	}

	/**
	 * Builds one escaped immutable document using a fixed local layout.
	 *
	 * @since 1.0.0
	 * @param array $document Actual issued number, dates and immutable snapshot.
	 * @return string Server-authored HTML with no user-supplied markup or resources.
	 */
	public static function tqh_html( array $document ): string {
		$snapshot = $document['snapshot'];
		$escape   = array( __CLASS__, 'tqh_escape' );
		$exponent = $snapshot['exponent'];
		$proposed = 'proposed_repair' === ( $snapshot['document_scope'] ?? '' );
		$kinds    = array(
			'invoice'  => __( 'Invoice', 'torqueharbor' ),
			'estimate' => __( 'Estimate', 'torqueharbor' ),
			'contract' => __( 'Contract', 'torqueharbor' ),
		);
		$html     = '<section class="tqh-document"><header><h1>' . $escape( $kinds[ $document['kind'] ] ) . '</h1><p class="tqh-number">' . $escape( $document['number'] ) . '</p><p>' . $escape( $document['issued_at'] ) . ' UTC</p></header><table class="tqh-parties"><tr><td><h2>' . $escape( $snapshot['seller']['seller_name'] ) . '</h2><p>' . nl2br( $escape( $snapshot['seller']['seller_address'] ) ) . '</p><p>' . $escape( $snapshot['seller']['seller_tax_id'] ) . '</p><p>' . $escape( $snapshot['seller']['seller_email'] ) . '</p></td><td><h2>' . $escape( $snapshot['customer']['name'] ) . '</h2><p>' . $escape( $snapshot['customer']['company'] ) . '</p><p>' . nl2br( $escape( $snapshot['customer']['billing_address'] ) ) . '</p><p>' . $escape( $snapshot['customer']['email'] ) . '<br>' . $escape( $snapshot['customer']['phone'] ) . '</p></td></tr></table><h2>' . $escape( $snapshot['target']['label'] ) . '</h2>';
		$html    .= is_array( $snapshot['vehicle'] ) ? '<p>' . $escape( $snapshot['vehicle']['label'] ) . ' | ' . $escape( $snapshot['vehicle']['plate'] ) . ' | ' . $escape( $snapshot['vehicle']['vin'] ) . '</p>' : '<p>' . $escape( __( 'This purchase does not select a vehicle.', 'torqueharbor' ) ) . '</p>';
		if ( isset( $snapshot['agreement']['definition_id'], $snapshot['agreement']['definition_revision'] ) ) {
			$html .= '<p>' . $escape( __( 'Package definition', 'torqueharbor' ) ) . ': ' . $escape( $snapshot['agreement']['definition_id'] ) . ' | ' . $escape( __( 'Definition revision', 'torqueharbor' ) ) . ': ' . $escape( $snapshot['agreement']['definition_revision'] ) . '</p>';
		}
		if ( null !== $snapshot['target']['start_at'] ) {
			$html .= '<p>' . $escape( $snapshot['target']['start_at'] ) . ' - ' . $escape( $snapshot['target']['end_at'] ) . ' UTC</p>';
		}
		if ( 0 < $snapshot['corrects'] ) {
			$html .= '<p class="tqh-correction">' . $escape( __( 'Correction of', 'torqueharbor' ) ) . ' ' . $escape( $snapshot['correction_number'] ) . ': ' . $escape( $snapshot['note'] ) . '</p>';
		}
		if ( $proposed ) {
			$decisions = array(
				'issued'   => __( 'Awaiting a decision', 'torqueharbor' ),
				'approved' => __( 'Approved', 'torqueharbor' ),
				'rejected' => __( 'Rejected', 'torqueharbor' ),
			);
			$html     .= '<p>' . $escape( __( 'This proposal covers additional repair work only. Original booking or assessment charges remain separate. Issuing this estimate creates no charge or payment demand.', 'torqueharbor' ) ) . '</p><p>' . $escape( __( 'Decision', 'torqueharbor' ) ) . ': ' . $escape( $decisions[ $snapshot['estimate']['status'] ] ) . '</p>';
		}
		$html .= '<table class="tqh-lines"><thead><tr><th>' . $escape( __( 'Description', 'torqueharbor' ) ) . '</th><th>' . $escape( __( 'Net', 'torqueharbor' ) ) . '</th><th>' . $escape( __( 'Tax', 'torqueharbor' ) ) . '</th><th>' . $escape( __( 'Total', 'torqueharbor' ) ) . ' (' . $escape( $snapshot['currency'] ) . ')</th></tr></thead><tbody>';
		foreach ( $snapshot['charge_lines'] as $line ) {
			$html .= '<tr><td>' . $escape( $line['label'] ?? $line['id'] );
			foreach ( $line['taxes'] as $tax ) {
				$html .= '<br><small>' . $escape( $tax['label'] ) . ' (' . $escape( TQH_Money::tqh_to_decimal( $tax['rate_bps'], 2 ) ) . '%): ' . $escape( self::tqh_amount( $tax['amount_minor'], $exponent, $line['direction'] ) ) . '</small>';
			}
			$html .= '</td>';
			foreach ( array( 'net_minor', 'tax_minor', 'gross_minor' ) as $field ) {
				$html .= '<td class="tqh-money">' . $escape( self::tqh_amount( $line[ $field ], $exponent, $line['direction'] ) ) . '</td>';
			}
			$html .= '</tr>';
		}
		$html  .= '</tbody></table><table class="tqh-totals">';
		$totals = $proposed ? array( 'estimated_total_minor' => __( 'Estimated additional repairs', 'torqueharbor' ) ) : array(
			'charges_minor'                => __( 'Charges including taxes', 'torqueharbor' ),
			'tip_minor'                    => __( 'Separate tip', 'torqueharbor' ),
			'total_minor'                  => __( 'Total', 'torqueharbor' ),
			'paid_minor'                   => __( 'Paid after refunds', 'torqueharbor' ),
			'due_minor'                    => __( 'Amount due', 'torqueharbor' ),
			'credit_minor'                 => __( 'Customer credit', 'torqueharbor' ),
			'prepayment_due_minor'         => __( 'Prepayment still due', 'torqueharbor' ),
			'security_liability_minor'     => __( 'Refundable security held separately', 'torqueharbor' ),
			'security_authorization_minor' => __( 'Security authorized - not cash', 'torqueharbor' ),
		);
		foreach ( $totals as $field => $label ) {
			$html .= '<tr><th>' . $escape( $label ) . '</th><td>' . $escape( self::tqh_amount( $snapshot['balance'][ $field ], $exponent ) ) . ' ' . $escape( $snapshot['currency'] ) . '</td></tr>';
		}
		$html .= '</table>';
		if ( 'estimate_required' === $snapshot['pricing']['state'] && array() === $snapshot['approved_estimates'] ) {
			$html .= '<p>' . $escape( __( 'Repair price requires a separate approved estimate. The charges above cover only the known assessment and selected items.', 'torqueharbor' ) ) . '</p>';
		}
		if ( ( 'contract' === $document['kind'] || $proposed ) && isset( $snapshot['agreement']['text'], $snapshot['agreement']['revision'], $snapshot['agreement']['accepted'] ) ) {
			$html .= '<h2>' . $escape( __( 'Agreement', 'torqueharbor' ) ) . '</h2><p>' . nl2br( $escape( $snapshot['agreement']['text'] ) ) . '</p><p>' . $escape( __( 'Agreement revision', 'torqueharbor' ) ) . ': ' . $escape( $snapshot['agreement']['revision'] ) . '. ' . $escape( __( 'Accepted', 'torqueharbor' ) ) . ': ' . $escape( $snapshot['agreement']['accepted'] ? __( 'Yes', 'torqueharbor' ) : __( 'No', 'torqueharbor' ) ) . '.</p>';
			if ( is_array( $snapshot['pricing']['rental_terms'] ) ) {
				$html .= '<h2>' . $escape( __( 'Rental conditions', 'torqueharbor' ) ) . '</h2><table>';
				foreach ( self::tqh_rental_terms( $snapshot['pricing']['rental_terms'], $exponent, $snapshot['currency'] ) as $label => $value ) {
					$html .= '<tr><th>' . $escape( $label ) . '</th><td>' . $escape( $value ) . '</td></tr>';
				}
				$html .= '</table>';
			}
		}
		if ( 'contract' === $document['kind'] && is_array( $snapshot['rental'] ?? null ) ) {
			TQH_Data::tqh_require( class_exists( 'TQH_Rental_Documents', false ) );
			$html .= TQH_Rental_Documents::tqh_html( $snapshot['rental'] );
		}
		$html .= '<footer><p>' . nl2br( $escape( $snapshot['seller']['document_footer'] ) ) . '</p><small>' . $escape( __( 'Issued revision', 'torqueharbor' ) ) . ' ' . $escape( $document['revision'] ) . ' | ' . $escape( __( 'Snapshot', 'torqueharbor' ) ) . ' ' . $escape( $snapshot['digest'] ) . '</small></footer></section>';
		return $html;
	}

	/**
	 * Formats the selected rental conditions using customer-facing labels.
	 *
	 * @since 1.0.0
	 * @param array  $terms Immutable selected rental conditions.
	 * @param int    $exponent Actual currency exponent.
	 * @param string $currency Actual charged currency.
	 * @return array Translated labels and plain formatted values.
	 */
	private static function tqh_rental_terms( array $terms, int $exponent, string $currency ): array {
		$rows    = array();
		$labels  = array(
			'rate_unit'             => __( 'Rate period', 'torqueharbor' ),
			'period_seconds'        => __( 'Rental period (minutes)', 'torqueharbor' ),
			'grace_seconds'         => __( 'Return grace period (minutes)', 'torqueharbor' ),
			'included_distance'     => __( 'Included distance', 'torqueharbor' ),
			'distance_unit'         => __( 'Distance unit', 'torqueharbor' ),
			'excess_distance_minor' => __( 'Price per excess distance unit', 'torqueharbor' ),
			'distance_charge_state' => __( 'Excess distance charge', 'torqueharbor' ),
			'insurance'             => __( 'Insurance selected', 'torqueharbor' ),
			'pickup_after_hours'    => __( 'Pickup outside opening hours', 'torqueharbor' ),
			'return_after_hours'    => __( 'Return outside opening hours', 'torqueharbor' ),
		);
		$periods = array(
			'hour'  => __( 'Hourly', 'torqueharbor' ),
			'day'   => __( 'Daily', 'torqueharbor' ),
			'week'  => __( 'Weekly', 'torqueharbor' ),
			'month' => __( 'Monthly', 'torqueharbor' ),
		);
		foreach ( $labels as $key => $label ) {
			if ( ! array_key_exists( $key, $terms ) || ! is_scalar( $terms[ $key ] ) ) {
				continue;
			}
			$value = $terms[ $key ];
			if ( is_bool( $value ) ) {
				$value = $value ? __( 'Yes', 'torqueharbor' ) : __( 'No', 'torqueharbor' );
			} elseif ( in_array( $key, array( 'period_seconds', 'grace_seconds' ), true ) ) {
				$value = (string) intdiv( $value, 60 ) . ( 0 < $value % 60 ? ':' . str_pad( (string) ( $value % 60 ), 2, '0', STR_PAD_LEFT ) : '' );
			} elseif ( 'excess_distance_minor' === $key ) {
				$value = self::tqh_amount( $value, $exponent ) . ' ' . $currency;
			} elseif ( 'rate_unit' === $key ) {
				$value = $periods[ $value ] ?? $value;
			} elseif ( 'distance_charge_state' === $key && 'measured_on_return' === $value ) {
				$value = __( 'Calculated from the return reading', 'torqueharbor' );
			}
			$rows[ $label ] = $value;
		}
		return $rows;
	}

	/**
	 * Generates genuine binary PDF entirely locally, outside all guarded units.
	 *
	 * @since 1.0.0
	 * @param array $documents Authorized immutable documents; bounded selection upstream.
	 * @return string|WP_Error Actual PDF bytes or an explicit rendering failure.
	 * @throws RuntimeException Internally for unavailable fonts or invalid PDF bytes; caught and returned as WP_Error.
	 */
	public static function tqh_pdf( array $documents ): string|WP_Error {
		if ( array() === $documents || 25 < count( $documents ) ) {
			return new WP_Error( 'tqh_pdf_selection', TQH_Guarded_Messages::tqh_get( 'Select one to twenty-five issued documents.', 'torqueharbor' ) );
		}
		require_once __DIR__ . '/vendor/autoload.php';
		try {
			$options = new \TorqueHarborVendor\Dompdf\Options();
			$options->setIsRemoteEnabled( false );
			$options->setIsPhpEnabled( false );
			$options->setIsJavascriptEnabled( false );
			$options->setAllowedProtocols( array() );
			$options->setChroot( __DIR__ . '/vendor/dompdf/dompdf/lib/fonts' );
			$options->setDefaultFont( 'DejaVu Sans' );
			$options->setDefaultPaperSize( 'a4' );
			$options->setFontCache( get_temp_dir() );
			$options->setTempDir( get_temp_dir() );
			$pdf = new \TorqueHarborVendor\Dompdf\Dompdf( $options );
			foreach ( array( 'normal', 'bold' ) as $weight ) {
				$font = $pdf->getFontMetrics()->getFont( 'DejaVu Sans', $weight );
				if ( ! is_string( $font ) || '' === $font || ! is_file( $font . '.ttf' ) || ! is_readable( $font . '.ttf' ) || ! is_file( $font . '.ufm' ) || ! is_readable( $font . '.ufm' ) ) {
					throw new RuntimeException( 'Required local PDF font is unavailable.' );
				}
			}
			$html = '<!doctype html><html lang="en"><head><meta charset="UTF-8"><style>@page{margin:20mm 18mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#15283d}h1{font-size:24pt;color:#1047dc;margin:0}h2{font-size:13pt;margin:10pt 0 5pt}h2,h3{page-break-after:avoid}p{margin:4pt 0;word-wrap:break-word}.tqh-number{font-size:13pt}table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{padding:5pt;text-align:left;vertical-align:top;word-wrap:break-word}.tqh-parties td{width:50%;padding:8pt 6pt}.tqh-lines th{background:#1047dc;color:#fff}.tqh-lines td{border-bottom:1pt solid #d9e2ef}.tqh-lines th:first-child{width:49%}.tqh-money{text-align:right}.tqh-totals{margin-top:10pt}.tqh-totals th{width:70%;font-weight:normal}.tqh-totals td{text-align:right}.tqh-totals th,.tqh-totals td{padding:4pt}small{font-size:8pt;color:#4c6075}footer{margin-top:12pt;border-top:1pt solid #d9e2ef;padding-top:6pt;page-break-inside:avoid}.tqh-document{page-break-after:always}.tqh-document:last-child{page-break-after:auto}tr{page-break-inside:avoid}</style></head><body>';
			foreach ( $documents as $document ) {
				$html .= self::tqh_html( $document );
			}
			$pdf->loadHtml( $html . '</body></html>', 'UTF-8' );
			$pdf->render();
			$bytes = $pdf->output();
			if ( ! str_starts_with( $bytes, '%PDF-' ) || ! str_contains( substr( $bytes, -1024 ), '%%EOF' ) ) {
				throw new RuntimeException( 'Invalid PDF output.' );
			}
			return $bytes;
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_pdf_render', TQH_Guarded_Messages::tqh_get( 'The local PDF could not be generated. The immutable issued document remains available.', 'torqueharbor' ) );
		}
	}

	/**
	 * Appends text through DOM, preserving original data without executable markup.
	 *
	 * @since 1.0.0
	 * @param DOMDocument $xml Local in-memory XML document.
	 * @param DOMElement  $container Actual local parent element.
	 * @param string      $name Fixed schema element name.
	 * @param mixed       $value Original scalar snapshot value.
	 * @return DOMElement Appended fixed element.
	 */
	private static function tqh_element( DOMDocument $xml, DOMElement $container, string $name, $value ): DOMElement {
		$element = $xml->createElementNS( 'urn:torqueharbor:financial-document:1', $name );
		$element->appendChild( $xml->createTextNode( (string) $value ) );
		$container->appendChild( $element );
		return $element;
	}

	/**
	 * Combines one authorized bounded selection in the bundled interchange schema.
	 *
	 * @since 1.0.0
	 * @param array $documents One to twenty-five authorized immutable documents.
	 * @return string|WP_Error Validated UTF-8 batch or an explicit failure.
	 */
	public static function tqh_xml_batch( array $documents ): string|WP_Error {
		if ( array() === $documents || 25 < count( $documents ) ) {
			return new WP_Error( 'tqh_xml_selection', __( 'Select one to twenty-five issued documents.', 'torqueharbor' ) );
		}
		$xml  = new DOMDocument( '1.0', 'UTF-8' );
		$root = $xml->createElementNS( 'urn:torqueharbor:financial-document:1', 'FinancialDocumentBatch' );
		$xml->appendChild( $root );
		foreach ( $documents as $document ) {
			$bytes = self::tqh_xml( $document );
			if ( $bytes instanceof WP_Error ) {
				return $bytes;
			}
			$part = new DOMDocument();
			if ( ! $part->loadXML( $bytes, LIBXML_NONET ) ) {
				return new WP_Error( 'tqh_xml_batch', __( 'The financial XML selection could not be generated.', 'torqueharbor' ) );
			}
			$element = $part->getElementsByTagNameNS( 'urn:torqueharbor:financial-document:1', 'FinancialDocument' )->item( 0 );
			if ( ! $element instanceof DOMElement ) {
				return new WP_Error( 'tqh_xml_batch', __( 'The financial XML selection could not be generated.', 'torqueharbor' ) );
			}
			$root->appendChild( $xml->importNode( $element, true ) );
		}
		return $xml->schemaValidate( __DIR__ . '/schemas/financial-document-v1.xsd' ) ? $xml->saveXML() : new WP_Error( 'tqh_xml_batch', __( 'The financial XML selection could not be generated.', 'torqueharbor' ) );
	}

	/**
	 * Generates the selected TorqueHarbor financial XML against its bundled schema.
	 *
	 * This explicit local interchange format makes no statutory e-invoicing claim.
	 * No DTD, external entity or remotely supplied schema is read.
	 *
	 * @since 1.0.0
	 * @param array $document Actual authorized immutable issued snapshot.
	 * @return string|WP_Error Actual validated UTF-8 XML or an explicit failure.
	 */
	public static function tqh_xml( array $document ): string|WP_Error {
		$xml  = new DOMDocument( '1.0', 'UTF-8' );
		$root = $xml->createElementNS( 'urn:torqueharbor:financial-document:1', 'FinancialDocument' );
		$xml->appendChild( $root );
		$snapshot = $document['snapshot'];
		foreach ( array(
			'Number'   => $document['number'],
			'Kind'     => $document['kind'],
			'Scope'    => $snapshot['document_scope'] ?? 'financial_account',
			'IssuedAt' => str_replace( ' ', 'T', $document['issued_at'] ) . 'Z',
			'Revision' => $document['revision'],
			'Currency' => $snapshot['currency'],
			'Exponent' => $snapshot['exponent'],
		) as $key => $value ) {
			self::tqh_element( $xml, $root, $key, $value );
		}
		foreach ( array(
			'Seller'   => $snapshot['seller'],
			'Customer' => $snapshot['customer'],
			'Vehicle'  => $snapshot['vehicle'] ?? array( 'status' => 'not_applicable' ),
		) as $group => $values ) {
			$element = self::tqh_element( $xml, $root, $group, '' );
			foreach ( $values as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$field = self::tqh_element( $xml, $element, 'Field', $value );
					$field->setAttribute( 'name', $key );
				}
			}
		}
		if ( isset( $snapshot['estimate'] ) ) {
			$proposal = self::tqh_element( $xml, $root, 'Proposal', '' );
			$metadata = $snapshot['estimate'];
			if ( is_array( $metadata['approval'] ?? null ) ) {
				foreach ( $metadata['approval'] as $key => $value ) {
					$metadata[ 'approval_' . $key ] = $value;
				}
			}
			foreach ( $metadata as $key => $value ) {
				if ( is_scalar( $value ) ) {
					$field = self::tqh_element( $xml, $proposal, 'Field', $value );
					$field->setAttribute( 'name', $key );
				}
			}
		}
		$lines = self::tqh_element( $xml, $root, 'Lines', '' );
		foreach ( $snapshot['charge_lines'] as $line ) {
			$element = self::tqh_element( $xml, $lines, 'Line', '' );
			$element->setAttribute( 'id', $line['id'] );
			$element->setAttribute( 'direction', $line['direction'] );
			foreach ( array(
				'Description'   => $line['label'] ?? $line['id'],
				'TaxMode'       => $line['tax_mode'],
				'SubtotalMinor' => $line['subtotal_minor'],
				'DiscountMinor' => $line['discount_minor'],
				'NetMinor'      => $line['net_minor'],
				'TaxMinor'      => $line['tax_minor'],
				'GrossMinor'    => $line['gross_minor'],
			) as $key => $value ) {
				self::tqh_element( $xml, $element, $key, $value );
			}
			$taxes = self::tqh_element( $xml, $element, 'Taxes', '' );
			foreach ( $line['taxes'] as $tax ) {
				$row = self::tqh_element( $xml, $taxes, 'Tax', '' );
				foreach ( array(
					'Code'        => $tax['code'],
					'Label'       => $tax['label'],
					'RateBps'     => $tax['rate_bps'],
					'AmountMinor' => $tax['amount_minor'],
				) as $key => $value ) {
					self::tqh_element( $xml, $row, $key, $value );
				}
			}
		}
		$balance = self::tqh_element( $xml, $root, 'Balance', '' );
		foreach ( $snapshot['balance'] as $key => $value ) {
			if ( str_ends_with( $key, '_minor' ) ) {
				$amount = self::tqh_element( $xml, $balance, 'Amount', $value );
				$amount->setAttribute( 'name', $key );
			}
		}
		self::tqh_element( $xml, $root, 'Agreement', $snapshot['agreement']['text'] ?? '' );
		self::tqh_element( $xml, $root, 'AgreementRevision', $snapshot['agreement']['revision'] ?? 0 );
		self::tqh_element( $xml, $root, 'AgreementAccepted', ( $snapshot['agreement']['accepted'] ?? false ) ? 'true' : 'false' );
		if ( isset( $snapshot['agreement']['definition_id'], $snapshot['agreement']['definition_revision'] ) ) {
			$provenance = self::tqh_element( $xml, $root, 'AgreementProvenance', '' );
			foreach ( array( 'definition_id', 'definition_revision' ) as $key ) {
				$field = self::tqh_element( $xml, $provenance, 'Field', $snapshot['agreement'][ $key ] );
				$field->setAttribute( 'name', $key );
			}
		}
		self::tqh_element( $xml, $root, 'Corrects', $snapshot['correction_number'] );
		self::tqh_element( $xml, $root, 'Note', $snapshot['note'] );
		self::tqh_element( $xml, $root, 'SnapshotDigest', $snapshot['digest'] );
		$previous = libxml_use_internal_errors( true );
		try {
			if ( ! $xml->schemaValidate( __DIR__ . '/schemas/financial-document-v1.xsd' ) ) {
				return new WP_Error( 'tqh_xml_schema', TQH_Guarded_Messages::tqh_get( 'The issued document could not be exported as valid financial XML.', 'torqueharbor' ) );
			}
			return $xml->saveXML();
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
	}
}
