<?php
/**
 * Authorized native report filters, CSV and printable HTML.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders useful report facts only after the read-only snapshot closes.
 *
 * @since 1.0.0
 */
final class TQH_Report_UI {

	/**
	 * Returns fixed report-family titles outside guarded operations.
	 *
	 * @since 1.0.0
	 * @return array Customer-facing report titles.
	 */
	private static function tqh_titles(): array {
		return array(
			'income'          => __( 'Cash and billed income', 'torqueharbor' ),
			'cash'            => __( 'Payment and refund history', 'torqueharbor' ),
			'payment_methods' => __( 'Payment methods and providers', 'torqueharbor' ),
			'costs'           => __( 'Completed labor and parts variance', 'torqueharbor' ),
			'popularity'      => __( 'Service popularity', 'torqueharbor' ),
			'resources'       => __( 'Staff and resource reservations', 'torqueharbor' ),
			'repeat'          => __( 'Repeat customers', 'torqueharbor' ),
			'downtime'        => __( 'Downtime overlap', 'torqueharbor' ),
			'rentals'         => __( 'Individual vehicle utilization', 'torqueharbor' ),
			'pricing'         => __( 'Pricing and rate diagnostics', 'torqueharbor' ),
			'pricing_lines'   => __( 'Saved quote rates, discounts and tax', 'torqueharbor' ),
			'visits'          => __( 'Booking and rental dates', 'torqueharbor' ),
		);
	}

	/**
	 * Reads a nonce-protected request using fixed scalar report fields.
	 *
	 * @since 1.0.0
	 * @param array $request Verified request array.
	 * @return array Sanitized scalar input; canonical validation remains authoritative.
	 */
	private static function tqh_input( array $request ): array {
		$result = array();
		foreach ( array( 'from', 'to', 'timezone', 'basis', 'overlap', 'location_id', 'resource_id', 'service_id', 'status', 'currency', 'pricing_mode', 'price_rule_id', 'rental_overlap' ) as $key ) {
			if ( isset( $request[ $key ] ) && is_string( $request[ $key ] ) ) {
				$result[ $key ] = sanitize_text_field( wp_unslash( $request[ $key ] ) );
				if ( str_ends_with( $key, '_id' ) && '' === $result[ $key ] ) {
					$result[ $key ] = '0';
				}
			}
		}
		return $result;
	}

	/**
	 * Renders the existing Reports screen inner content.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_render(): void {
		if ( ! current_user_can( 'tqh_view_reports' ) ) {
			return;
		}
		$input = array( 'timezone' => wp_timezone_string() );
		if ( isset( $_GET['tqh_report'] ) ) {
			check_admin_referer( 'tqh_reports' );
			$input = self::tqh_input( $_GET );
		}
		$result = TQH_Reports::tqh_read( $input );
		$values = is_wp_error( $result ) ? $input : $result['filters'];
		echo '<div class="tqh-reports">';
		echo '<h2>' . esc_html__( 'Operational reports', 'torqueharbor' ) . '</h2>';
		echo '<p>' . esc_html__( 'Choose the period and date basis. Cash always uses the ledger posting date. Amounts remain separated by currency.', 'torqueharbor' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="torqueharbor-reports"><input type="hidden" name="tqh_report" value="1">';
		wp_nonce_field( 'tqh_reports' );
		echo '<table class="form-table"><tbody>';
		foreach ( array(
			'from'          => __( 'From date, inclusive', 'torqueharbor' ),
			'to'            => __( 'To date, inclusive', 'torqueharbor' ),
			'timezone'      => __( 'Time zone', 'torqueharbor' ),
			'location_id'   => __( 'Location ID, 0 for all', 'torqueharbor' ),
			'resource_id'   => __( 'Staff or resource ID, 0 for all', 'torqueharbor' ),
			'service_id'    => __( 'Service ID, 0 for all', 'torqueharbor' ),
			'status'        => __( 'Current status, blank for all', 'torqueharbor' ),
			'currency'      => __( 'Currency, blank for all', 'torqueharbor' ),
			'pricing_mode'  => __( 'Current pricing mode, blank for all', 'torqueharbor' ),
			'price_rule_id' => __( 'Referenced price rule ID, 0 for all', 'torqueharbor' ),
		) as $key => $label ) {
			$type = in_array( $key, array( 'from', 'to' ), true ) ? 'date' : ( str_ends_with( $key, '_id' ) ? 'number' : 'text' );
			echo '<tr><th scope="row"><label for="tqh-report-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input id="tqh-report-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" type="' . esc_attr( $type ) . '" value="' . esc_attr( (string) ( $values[ $key ] ?? ( 'number' === $type ? 0 : '' ) ) ) . '"' . ( 'number' === $type ? ' min="0"' : '' ) . '></td></tr>';
		}
		self::tqh_select(
			'basis',
			__( 'Operational date basis', 'torqueharbor' ),
			array(
				'created'   => __( 'Created date', 'torqueharbor' ),
				'scheduled' => __( 'Scheduled date', 'torqueharbor' ),
				'performed' => __( 'Completed work or returned rental', 'torqueharbor' ),
			),
			$values['basis'] ?? 'scheduled'
		);
		self::tqh_select(
			'overlap',
			__( 'Scheduled interval match', 'torqueharbor' ),
			array(
				'starts'   => __( 'Starts within period', 'torqueharbor' ),
				'overlaps' => __( 'Any overlap with period', 'torqueharbor' ),
			),
			$values['overlap'] ?? 'starts'
		);
		self::tqh_select(
			'rental_overlap',
			__( 'Rental conflicts', 'torqueharbor' ),
			array(
				'all'      => __( 'All matching records', 'torqueharbor' ),
				'conflict' => __( 'Only same-vehicle overlaps', 'torqueharbor' ),
			),
			$values['rental_overlap'] ?? 'all'
		);
		echo '</tbody></table>';
		submit_button( __( 'Run reports', 'torqueharbor' ) );
		echo '</form>';
		if ( is_wp_error( $result ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div></div>';
			return;
		}
		echo '<form method="post" data-tqh-read-only="true" rel="noopener" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tqh_reports_export">';
		wp_nonce_field( 'tqh_reports_export' );
		foreach ( self::tqh_input( array_map( 'strval', array_intersect_key( $result['filters'], array_flip( array( 'from', 'to', 'timezone', 'basis', 'overlap', 'location_id', 'resource_id', 'service_id', 'status', 'currency', 'pricing_mode', 'price_rule_id', 'rental_overlap' ) ) ) ) ) as $key => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<p><label for="tqh-report-table">' . esc_html__( 'CSV report', 'torqueharbor' ) . '</label> <select id="tqh-report-table" name="table">';
		foreach ( self::tqh_titles() as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select> <button class="button" name="format" value="csv">' . esc_html__( 'Download CSV', 'torqueharbor' ) . '</button> <button class="button" name="format" value="print" formtarget="_blank">' . esc_html__( 'Print all reports (opens a new tab)', 'torqueharbor' ) . '</button></p></form>';
		self::tqh_result( $result );
		echo '</div>';
	}

	/**
	 * Renders a labeled native select inside the filter table.
	 *
	 * @since 1.0.0
	 * @param string $key Fixed field key.
	 * @param string $label Translated label.
	 * @param array  $options Fixed choices.
	 * @param string $value Current choice.
	 * @return void
	 */
	private static function tqh_select( string $key, string $label, array $options, string $value ): void {
		echo '<tr><th scope="row"><label for="tqh-report-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><select id="tqh-report-' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '">';
		foreach ( $options as $option => $text ) {
			echo '<option value="' . esc_attr( $option ) . '" ' . selected( $value, $option, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></td></tr>';
	}

	/**
	 * Renders the shared safe result and explicit metric definitions.
	 *
	 * @since 1.0.0
	 * @param array $result Actual snapshot report.
	 * @param bool  $printing Optional. Render every bounded row for printing. Default false.
	 * @return void
	 */
	private static function tqh_result( array $result, bool $printing = false ): void {
		echo '<h2>' . esc_html__( 'Report scope and definitions', 'torqueharbor' ) . '</h2>';
		self::tqh_table( array( $result['filters'] ) );
		echo '<p>' . esc_html__( 'Local dates include both selected dates; UTC end is exclusive. Stored date columns are UTC. On screen, money includes its currency, elapsed time uses hours:minutes:seconds, and ratios use percentages. CSV money remains integer currency minor units, time remains elapsed seconds, and bps are hundredths of one percent. Blank ratios mean no denominator. Exports re-run the same criteria against a fresh consistent snapshot.', 'torqueharbor' ) . '</p>';
		echo '<p>' . esc_html__( 'Income shows gross billed ledger movement and net cash receipts separately, including applicable tax. It is not tax-exclusive earned revenue. Cash excludes security, voucher redemption and security transfers. Tips and entitlement coverage are separate; cash itself is not split into earned tip and tax allocations.', 'torqueharbor' ) . '</p>';
		echo '<p>' . esc_html__( 'Costs use immutable completed job reports and the completion date regardless of booking date basis. Popularity counts service occurrences, including separate compound components; performed popularity counts verified completed service histories. Repeat means at least two distinct qualifying booking or rental transactions before period end, with one in this period; qualifying current statuses are scheduled, started, completed or returned. Assessment requests do not count as repeat transactions.', 'torqueharbor' ) . '</p>';
		echo '<p>' . esc_html__( 'Resource utilization is reserved unit-seconds divided by available unit-seconds under current calendars, with current date capacity and unioned downtime. It is not measured technician hands-on time. Retained completed/returned reservations count; canceled or expired holds do not. Resource types stay separate. Resource and pricing filters select the numerator; the eligible physical capacity denominator remains the whole selected resource.', 'torqueharbor' ) . '</p>';
		echo '<p>' . esc_html__( 'Vehicle utilization uses individual fleet units and recorded ready-state history through the captured as-of time. Its numerator is actual hired time inside available time; scheduled time and actual time outside current availability are separate diagnostics. Missing state history is unavailable evidence. Rental desk hours do not limit whole vehicle hire time. Current resource mapping, location and calendars are used; historical schedule revisions are not stored. Archived resource downtime is excluded because its historical activation interval is unavailable. Cleared rental maintenance uses its recorded clear time.', 'torqueharbor' ) . '</p>';
		echo '<p>' . esc_html__( 'Status, location and pricing mode filters refer to current records. Pricing diagnostics show current catalog mode beside actual quote amounts, rental rate unit and referenced rule revisions; a reference alone does not prove a rule changed the price. Resource filtering follows retained assignments, including cash for older bookings. No customer contacts, private notes or file evidence are exported.', 'torqueharbor' ) . '</p>';
		self::tqh_table( array( $result['summary'] ) );
		foreach ( self::tqh_titles() as $key => $title ) {
			echo '<h2>' . esc_html( $title ) . '</h2>';
			self::tqh_table( $result['tables'][ $key ], $printing ? 20000 : 200 );
		}
	}

	/**
	 * Renders safe scalar rows with honest empty state and accessible headers.
	 *
	 * @since 1.0.0
	 * @param array $rows Safe fixed-shape report rows.
	 * @param int   $limit Optional. Maximum visible rows, without changing totals. Default 200.
	 * @return void
	 */
	private static function tqh_table( array $rows, int $limit = 200 ): void {
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No matching persisted facts for this report.', 'torqueharbor' ) . '</p>';
			return;
		}
		$count = count( $rows );
		if ( $count > $limit ) {
			/* translators: 1: visible rows, 2: all matching rows. */
			echo '<p>' . esc_html( sprintf( __( 'Showing %1$d of %2$d rows. Download CSV for every row.', 'torqueharbor' ), $limit, $count ) ) . '</p>';
			$rows = array_slice( $rows, 0, $limit );
		}
		$labels = TQH_Report_Labels::tqh_columns();
		echo '<div class="tqh-report-table" tabindex="0" role="region" aria-label="' . esc_attr__( 'Report table', 'torqueharbor' ) . '"><table class="widefat striped"><thead><tr>';
		foreach ( array_keys( $rows[0] ) as $key ) {
			echo '<th scope="col">' . esc_html( $labels[ $key ] ?? $key ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $key => $value ) {
				echo '<td>' . esc_html( self::tqh_value( $key, $value, $row ) ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * Presents integer money, elapsed hours and percentages without float rounding.
	 *
	 * @since 1.0.0
	 * @param string $key Fixed column key.
	 * @param mixed  $value Safe scalar or undefined value.
	 * @param array  $row Safe current row.
	 * @return string Customer-readable exact value.
	 */
	private static function tqh_value( string $key, $value, array $row ): string {
		if ( null === $value ) {
			return '—';
		}
		if ( is_int( $value ) && str_ends_with( $key, '_minor' ) && isset( $row['currency'] ) ) {
			$exponent = TQH_Pricing::tqh_known_currency_exponent( $row['currency'] );
			if ( null !== $exponent ) {
				$digits = str_pad( (string) abs( $value ), $exponent + 1, '0', STR_PAD_LEFT );
				$amount = 0 === $exponent ? $digits : substr( $digits, 0, -$exponent ) . '.' . substr( $digits, -$exponent );
				return $row['currency'] . ' ' . ( 0 > $value ? '-' : '' ) . $amount;
			}
		}
		if ( is_int( $value ) && str_ends_with( $key, '_seconds' ) ) {
			return sprintf( '%d:%02d:%02d', intdiv( $value, 3600 ), intdiv( $value % 3600, 60 ), $value % 60 );
		}
		if ( is_int( $value ) && str_ends_with( $key, '_bps' ) ) {
			return intdiv( $value, 100 ) . '.' . str_pad( (string) ( $value % 100 ), 2, '0', STR_PAD_LEFT ) . '%';
		}
		if ( is_int( $value ) && in_array( $key, array( 'start', 'end', 'as_of' ), true ) ) {
			return gmdate( 'Y-m-d H:i:s', $value );
		}
		return (string) $value;
	}

	/**
	 * Serves a nonce-protected CSV or standalone printable result.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_export(): void {
		if ( ! current_user_can( 'tqh_view_reports' ) ) {
			wp_die( esc_html__( 'You cannot export these reports.', 'torqueharbor' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'tqh_reports_export' );
		$result = TQH_Reports::tqh_read( self::tqh_input( $_POST ) );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => 400 ) );
		}
		$format = isset( $_POST['format'] ) && is_string( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : '';
		$table  = isset( $_POST['table'] ) && is_string( $_POST['table'] ) ? sanitize_key( wp_unslash( $_POST['table'] ) ) : '';
		if ( ! in_array( $format, array( 'csv', 'print' ), true ) || ! array_key_exists( $table, self::tqh_titles() ) ) {
			wp_die( esc_html__( 'Choose an available report export.', 'torqueharbor' ), '', array( 'response' => 400 ) );
		}
		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		if ( 'print' === $format ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
			echo '<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
			wp_enqueue_style( 'tqh-reports', TQH_URL . 'assets/css/reports/tqh-reports.css', array(), TQH_VERSION );
			wp_print_styles( 'tqh-reports' );
			echo '<title>' . esc_html__( 'TorqueHarbor reports', 'torqueharbor' ) . '</title></head><body class="tqh-report-print"><h1>' . esc_html__( 'TorqueHarbor reports', 'torqueharbor' ) . '</h1><p>' . esc_html__( 'Use your browser Print command to print or save this complete report.', 'torqueharbor' ) . '</p>';
			self::tqh_result( $result, true );
			echo '</body></html>';
			exit;
		}
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="torqueharbor-report-' . $table . '.csv"' );
		$stream = fopen( 'php://output', 'w' );
		if ( false === $stream ) {
			wp_die( esc_html__( 'The report output stream is unavailable.', 'torqueharbor' ) );
		}
		foreach ( $result['filters'] as $key => $value ) {
			fputcsv( $stream, array( $key, TQH_Report_Values::tqh_cell( $value ) ), ',', '"', '' );
		}
		fputcsv( $stream, array( 'money_unit', 'integer currency minor units; currencies are never combined' ), ',', '"', '' );
		fputcsv( $stream, array( 'time_unit', 'elapsed seconds; stored dates UTC; bps = 0.01 percent' ), ',', '"', '' );
		fputcsv( $stream, array( 'cash_basis', 'ledger.created_at; security and voucher/security-transfer settlement excluded from cash; gross receipts include tax' ), ',', '"', '' );
		fputcsv( $stream, array( 'cost_basis', 'immutable job completion reports; actual minus estimated; shared half-up labor and parts cost arithmetic' ), ',', '"', '' );
		fputcsv( $stream, array( 'popularity_denominator', 'selected actual service occurrences; performed counts reciprocal completed service histories' ), ',', '"', '' );
		fputcsv( $stream, array( 'repeat_denominator', 'distinct qualifying customers in period; repeat is at least two distinct booking/rental transactions before period end; current scheduled/started/completed/returned statuses' ), ',', '"', '' );
		fputcsv( $stream, array( 'resource_denominator', 'available resource unit-seconds under current calendars/date capacity less unioned downtime; numerator retained eligible reservation unit-seconds' ), ',', '"', '' );
		fputcsv( $stream, array( 'rental_denominator', 'individual vehicle recorded-ready seconds within current resource calendar, less blocks/downtime, through as_of; numerator actual hired seconds inside availability; partial history explicitly marked' ), ',', '"', '' );
		$rows = $result['tables'][ $table ];
		fputcsv( $stream, $rows ? array_keys( $rows[0] ) : array( 'no_matching_persisted_facts' ), ',', '"', '' );
		foreach ( $rows as $row ) {
			fputcsv( $stream, array_map( array( 'TQH_Report_Values', 'tqh_cell' ), array_values( $row ) ), ',', '"', '' );
		}
		exit;
	}
}
