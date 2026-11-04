<?php
/**
 * Protected local Unicode condition reports with original vector diagrams.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders immutable event observations outside every transaction.
 *
 * @since 1.0.0
 */
final class TQH_Condition_PDF {

	/**
	 * Registers only the authenticated protected download endpoint.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'admin_post_tqh_rental_condition', array( __CLASS__, 'tqh_download' ) );
	}

	/**
	 * Rechecks actual rental access and reciprocal event identity before output.
	 *
	 * @since 1.0.0
	 * @param int       $inspection_id Actual immutable event record.
	 * @param TQH_Actor $actor Actual renter or rental manager.
	 * @return string|WP_Error Real PDF bytes or an explicit failure.
	 */
	public static function tqh_file( int $inspection_id, TQH_Actor $actor ): string|WP_Error {
		$inspection = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $inspection_id, $actor ): array {
				$event  = TQH_Rental_Values::tqh_active( $unit, 'rental_inspection', $inspection_id );
				$rental = TQH_Rentals::tqh_access( $unit, $event['parent_id'], $actor );
				TQH_Data::tqh_require( in_array( $event['code'], array( 'pickup', 'return' ), true ) && $rental['data'][ $event['code'] . '_inspection_id' ] === $event['id'] && $event['customer_id'] === $rental['customer_id'] && $event['vehicle_id'] === $rental['vehicle_id'] );
				return $event;
			}
		);
		return $inspection instanceof WP_Error ? $inspection : self::tqh_render( $inspection );
	}

	/**
	 * Renders original plain data and bounded coordinates, without external media.
	 *
	 * @since 1.0.0
	 * @param array $inspection Actual immutable validated event snapshot.
	 * @return string|WP_Error PDF bytes with event detail and original vector page.
	 * @throws RuntimeException Internally when output is invalid; caught and returned as WP_Error.
	 */
	public static function tqh_render( array $inspection ): string|WP_Error {
		try {
			require_once dirname( __DIR__ ) . '/Documents/vendor/autoload.php';
			$event    = $inspection['data'];
			$snapshot = $event['rental_snapshot'];
			$escape   = static fn( mixed $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
			$title    = 'pickup' === $inspection['code'] ? __( 'Pickup condition report', 'torqueharbor' ) : __( 'Return condition report', 'torqueharbor' );
			$options  = new \TorqueHarborVendor\Dompdf\Options();
			$options->setIsRemoteEnabled( false );
			$options->setIsPhpEnabled( false );
			$options->setIsJavascriptEnabled( false );
			$options->setAllowedProtocols( array() );
			$options->setChroot( dirname( __DIR__ ) . '/Documents/vendor/dompdf/dompdf/lib/fonts' );
			$options->setDefaultFont( 'DejaVu Sans' );
			$options->setDefaultPaperSize( 'a4' );
			$options->setFontCache( get_temp_dir() );
			$options->setTempDir( get_temp_dir() );
			$pdf     = new \TorqueHarborVendor\Dompdf\Dompdf( $options );
			$html    = '<!doctype html><html lang="en"><head><meta charset="UTF-8"><style>@page{margin:20mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#15283d}h1{color:#1047dc;font-size:22pt}h2{font-size:13pt}p,td{word-wrap:break-word}table{width:100%;border-collapse:collapse;table-layout:fixed}td,th{text-align:left;padding:5pt;border-bottom:1pt solid #d9e2ef}tr{page-break-inside:avoid}</style></head><body><h1>' . $escape( $title ) . '</h1>';
			$vehicle = $snapshot['vehicle'];
			foreach ( array(
				__( 'Rental / inspection', 'torqueharbor' ) => $snapshot['id'] . ' / ' . $inspection['id'],
				__( 'Customer', 'torqueharbor' )          => $snapshot['customer']['name'] ?? '',
				__( 'Vehicle', 'torqueharbor' )           => trim( ( $vehicle['make'] ?? '' ) . ' ' . ( $vehicle['model'] ?? '' ) . ' ' . ( $vehicle['plate'] ?? '' ) ),
				__( 'VIN', 'torqueharbor' )               => $vehicle['vin'] ?? '',
				__( 'Planned range (UTC)', 'torqueharbor' ) => $snapshot['start_at'] . ' — ' . $snapshot['end_at'],
				__( 'Observed at (UTC)', 'torqueharbor' ) => $inspection['start_at'],
				__( 'Recorded at (UTC)', 'torqueharbor' ) => $event['recorded_at'],
				__( 'Odometer', 'torqueharbor' )          => TQH_Money::tqh_to_decimal( $event['odometer_milli'], 3 ) . ' ' . $event['odometer_unit'],
				__( 'Fuel level', 'torqueharbor' )        => TQH_Money::tqh_to_decimal( $event['fuel_milli'], 1 ) . '%',
				__( 'Linked contract document', 'torqueharbor' ) => 0 < $snapshot['contract_document_id'] ? $snapshot['contract_document_id'] : __( 'Not issued at this event', 'torqueharbor' ),
			) as $label => $value ) {
				$html .= '<p><strong>' . $escape( $label ) . ':</strong> ' . $escape( $value ) . '</p>';
			}
			$html .= '<h2>' . $escape( __( 'Recorded checklist', 'torqueharbor' ) ) . '</h2><table>';
			foreach ( $event['checklist'] as $answer ) {
				$status = null === $answer['result'] ? __( 'Not recorded', 'torqueharbor' ) : ( $answer['result'] ? __( 'Yes', 'torqueharbor' ) : __( 'No', 'torqueharbor' ) );
				$html  .= '<tr><td>' . $escape( $answer['label'] ) . '</td><td>' . $escape( $status ) . '</td></tr>';
			}
			$html .= '</table><h2>' . $escape( __( 'Condition marks', 'torqueharbor' ) ) . '</h2><ol>';
			foreach ( $event['damage'] as $mark ) {
				$html .= '<li>' . $escape( self::tqh_area_label( $mark['area'] ) . ' — ' . $mark['description'] ) . '</li>';
			}
			$html .= '</ol><h2>' . $escape( __( 'Protected photograph references', 'torqueharbor' ) ) . '</h2><ul>';
			foreach ( $event['photos'] as $photo ) {
				$html .= '<li>' . $escape( $photo['filename'] . ' · ' . $photo['id'] . ' · SHA-256 ' . $photo['sha256'] ) . '</li>';
			}
			$html .= '</ul><p>' . $escape( __( 'Photographs remain available through the protected rental record. This report records condition; it does not authorize a damage charge or security settlement.', 'torqueharbor' ) ) . '</p></body></html>';
			$pdf->loadHtml( $html, 'UTF-8' );
			$pdf->render();
			self::tqh_diagram( $pdf, $inspection, $title );
			$bytes = $pdf->output();
			if ( ! str_starts_with( $bytes, '%PDF-' ) || ! str_contains( substr( $bytes, -1024 ), '%%EOF' ) ) {
				throw new RuntimeException( 'Invalid condition PDF output.' );
			}
			return $bytes;
		} catch ( Throwable $error ) {
			return new WP_Error( 'tqh_condition_pdf', __( 'The condition PDF could not be generated. The recorded inspection remains available.', 'torqueharbor' ) );
		}
	}

	/**
	 * Returns familiar translatable labels for a fixed condition area.
	 *
	 * @since 1.0.0
	 * @param string $area Server-validated area.
	 * @return string Customer label.
	 */
	public static function tqh_area_label( string $area ): string {
		return array(
			'front'    => __( 'Front', 'torqueharbor' ),
			'rear'     => __( 'Rear', 'torqueharbor' ),
			'left'     => __( 'Left side', 'torqueharbor' ),
			'right'    => __( 'Right side', 'torqueharbor' ),
			'roof'     => __( 'Roof', 'torqueharbor' ),
			'interior' => __( 'Interior', 'torqueharbor' ),
			'wheels'   => __( 'Wheels', 'torqueharbor' ),
		)[ $area ] ?? '';
	}

	/**
	 * Draws original schematic panels through local canvas primitives only.
	 *
	 * @since 1.0.0
	 * @param TorqueHarborVendor\Dompdf\Dompdf $pdf Already rendered local document.
	 * @param array                            $inspection Actual immutable event with bounded marks.
	 * @param string                           $title Prepared translated report title.
	 * @return void
	 */
	private static function tqh_diagram( TorqueHarborVendor\Dompdf\Dompdf $pdf, array $inspection, string $title ): void {
		$canvas = $pdf->getCanvas();
		$canvas->new_page();
		$font = $pdf->getFontMetrics()->getFont( 'DejaVu Sans' );
		$blue = array( 0.063, 0.278, 0.863 );
		$ink  = array( 0.08, 0.16, 0.24 );
		$canvas->text( 48, 42, $title, $font, 18, $blue );
		$canvas->text( 48, 70, $inspection['start_at'] . ' UTC · ' . $inspection['parent_id'] . ' / ' . $inspection['id'], $font, 10, $ink );
		$areas = array( 'front', 'rear', 'left', 'right', 'roof', 'interior', 'wheels' );
		foreach ( $areas as $index => $area ) {
			$x = 48 + ( $index % 2 ) * 260;
			$y = 112 + intdiv( $index, 2 ) * 162;
			$canvas->text( $x, $y, self::tqh_area_label( $area ), $font, 10, $ink );
			$canvas->rectangle( $x, $y + 20, 230, 116, array( 0.72, 0.78, 0.85 ), 0.5 );
			// This original schematic is an observation grid, never a vehicle blueprint.
			$canvas->rectangle( $x + 28, $y + 40, 174, 72, $blue, 1 );
			$canvas->rectangle( $x + 70, $y + 52, 88, 48, $blue, 0.6 );
			foreach ( array( 52, 178 ) as $wheel ) {
				$canvas->circle( $x + $wheel, $y + 116, 7, $ink, 1 );
			}
			foreach ( $inspection['data']['damage'] as $number => $mark ) {
				if ( $area !== $mark['area'] ) {
					continue;
				}
				$mx = $x + 8 + ( 214 * $mark['x_milli'] / 1000 );
				$my = $y + 28 + ( 100 * $mark['y_milli'] / 1000 );
				$canvas->circle( $mx, $my, 7, array( 0.75, 0.12, 0.12 ), 1 );
				$canvas->text( $mx + 8, $my - 5, (string) ( $number + 1 ), $font, 9, $ink );
			}
		}
		$canvas->text( 48, 790, __( 'Mark numbers correspond to the recorded condition notes. Schematic positions are illustrative.', 'torqueharbor' ), $font, 8, $ink );
	}

	/**
	 * Sends only an authorized genuine PDF without cache or path disclosure.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_download(): void {
		check_admin_referer( 'tqh_rental_condition' );
		$id    = filter_input( INPUT_GET, 'inspection_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$bytes = is_int( $id ) ? self::tqh_file( $id, TQH_Actor::tqh_current_user() ) : new WP_Error( 'tqh_condition_id', __( 'Choose an actual inspection.', 'torqueharbor' ), array( 'status' => 400 ) );
		if ( $bytes instanceof WP_Error ) {
			$data   = $bytes->get_error_data();
			$status = is_array( $data ) ? absint( $data['status'] ?? 403 ) : 403;
			wp_die( esc_html( $bytes->get_error_message() ), '', array( 'response' => absint( 400 <= $status && 599 >= $status ? $status : 403 ) ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="torqueharbor-condition-' . $id . '.pdf"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new WP_Filesystem_Direct( null );
		$filesystem->put_contents( 'php://output', $bytes );
		exit;
	}
}
