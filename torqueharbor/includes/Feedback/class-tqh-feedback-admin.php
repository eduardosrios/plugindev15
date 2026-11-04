<?php
/**
 * Actual completed-record feedback requests and retained manager review.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses paginated real completed objects rather than asking for raw identifiers.
 *
 * @since 1.0.0
 */
final class TQH_Feedback_Admin {
	/**
	 * Registers the manager section in the actual Overview shell.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'tqh_admin_render_overview', array( __CLASS__, 'tqh_render' ), 70, 2 );
	}

	/**
	 * Returns actual type-specific operational permissions.
	 *
	 * @since 1.0.0
	 * @return array Fixed type-to-capability map.
	 */
	private static function tqh_types(): array {
		return array(
			'booking'    => 'tqh_manage_bookings',
			'rental'     => 'tqh_manage_rentals',
			'work_order' => 'tqh_manage_work_orders',
		);
	}

	/**
	 * Reads real current completed objects and corresponding feedback coherently.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual shared services.
	 * @param string     $type Fixed actual target type.
	 * @param int        $offset Nonnegative page offset.
	 * @param string     $search Bounded current label search.
	 * @return array|WP_Error Actual completed choices and recorded feedback.
	 */
	private static function tqh_data( TQH_Plugin $plugin, string $type, int $offset, string $search ): array|WP_Error {
		$actor = TQH_Actor::tqh_current_user();
		return $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $type, $offset, $search, $actor ): array {
				TQH_Data::tqh_require( isset( self::tqh_types()[ $type ] ) && $actor->tqh_can( self::tqh_types()[ $type ] ) );
				$filters = array(
					'archived' => 0,
					'status'   => 'completed',
					'order_by' => 'id',
					'order'    => 'DESC',
				);
				if ( '' !== $search ) {
					$filters['search'] = $search;
				}
				$choices  = $unit->tqh_find_records( $type, $filters, 20, $offset );
				$feedback = $unit->tqh_find_records(
					'feedback_request',
					array(
						'code'     => $type,
						'archived' => 0,
						'order_by' => 'id',
						'order'    => 'DESC',
					),
					20,
					$offset
				);
				return array(
					'items'          => $choices,
					'total'          => $unit->tqh_count_records( $type, $filters ),
					'feedback'       => $feedback,
					'feedback_total' => $unit->tqh_count_records(
						'feedback_request',
						array(
							'code'     => $type,
							'archived' => 0,
						)
					),
				);
			}
		);
	}

	/**
	 * Renders useful completion choices, one-use links and actual saved ratings.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized services.
	 * @param string     $screen Actual Overview destination.
	 */
	public static function tqh_render( TQH_Plugin $plugin, string $screen ): void {
		if ( 'overview' !== $screen ) {
			return;
		}
		try {
			$allowed = array_filter( self::tqh_types(), static fn( string $cap ): bool => current_user_can( $cap ) );
			if ( ! $allowed ) {
				return;
			}
			$type = TQH_Discount_Admin::tqh_input( 'tqh_feedback_type', INPUT_GET, array_key_first( $allowed ) );
			TQH_Data::tqh_require( isset( $allowed[ $type ] ) );
			$offset   = TQH_Catalog_Form::tqh_integer( TQH_Discount_Admin::tqh_input( 'tqh_feedback_offset', INPUT_GET, '0' ) );
			$search   = TQH_Discount_Admin::tqh_input( 'tqh_feedback_search', INPUT_GET );
			$selected = '0';
			$key      = wp_generate_uuid4();
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Completed-visit feedback', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Choose a real completed record. The link expires after 30 days and stops working if its current customer, owner or contact details change. Ratings are submitted once. Delivery requires a configured notification channel and an actually verified unchanged contact; copying a link does not prove email delivery.', 'torqueharbor' ) . '</p>';
			if ( 'issue' === TQH_Discount_Admin::tqh_input( 'tqh_feedback_action', INPUT_POST ) ) {
				check_admin_referer( 'tqh_feedback_issue', 'tqh_feedback_nonce' );
				$selected = TQH_Discount_Admin::tqh_input( 'tqh_feedback_target', INPUT_POST );
				$key      = TQH_Discount_Admin::tqh_input( 'tqh_feedback_key', INPUT_POST );
				$result   = TQH_Feedback::tqh_issue( $type, TQH_Catalog_Form::tqh_integer( $selected ), TQH_Actor::tqh_current_user(), $key );
				if ( is_wp_error( $result ) ) {
					echo '<p role="alert">' . esc_html( $result->get_error_message() ) . '</p>';
				} else {
					echo '<p role="status">' . esc_html__( 'The request is saved. Share this private link only with the actual customer:', 'torqueharbor' ) . ' <a rel="noreferrer" href="' . esc_url( $result['url'] ) . '">' . esc_html__( 'Open private feedback form', 'torqueharbor' ) . '</a></p><label>' . esc_html__( 'Copy private feedback link', 'torqueharbor' ) . ' <input type="url" class="large-text" readonly value="' . esc_attr( $result['url'] ) . '"></label>';
					$key = wp_generate_uuid4();
				}
			}
			echo '<form method="get"><input type="hidden" name="page" value="torqueharbor"><label>' . esc_html__( 'Completed record type', 'torqueharbor' ) . ' <select name="tqh_feedback_type">';
			foreach ( $allowed as $choice => $cap ) {
				echo '<option value="' . esc_attr( $choice ) . '" ' . selected( $type, $choice, false ) . '>' . esc_html( TQH_Catalog_Form::tqh_choice_label( $choice ) ) . '</option>';
			}
			echo '</select></label> <label>' . esc_html__( 'Search completed labels', 'torqueharbor' ) . ' <input type="search" name="tqh_feedback_search" value="' . esc_attr( $search ) . '"></label> <button class="button">' . esc_html__( 'Find completed records', 'torqueharbor' ) . '</button></form>';
			$page = self::tqh_data( $plugin, $type, $offset, $search );
			if ( is_wp_error( $page ) ) {
				echo '<p role="alert">' . esc_html( $page->get_error_message() ) . '</p></section>';
				return;
			}
			echo '<form method="post">';
			wp_nonce_field( 'tqh_feedback_issue', 'tqh_feedback_nonce' );
			echo '<input type="hidden" name="tqh_feedback_action" value="issue"><input type="hidden" name="tqh_feedback_key" value="' . esc_attr( $key ) . '"><p><label>' . esc_html__( 'Actual completed record', 'torqueharbor' ) . ' <select name="tqh_feedback_target" required><option value="">' . esc_html__( 'Choose a completed record', 'torqueharbor' ) . '</option>';
			foreach ( $page['items'] as $row ) {
				echo '<option value="' . esc_attr( (string) $row['id'] ) . '" ' . selected( $selected, (string) $row['id'], false ) . '>' . esc_html( $row['label'] . ' #' . $row['id'] ) . '</option>';
			}
			echo '</select></label></p><button class="button button-primary" ' . disabled( ! $page['items'], true, false ) . '>' . esc_html__( 'Create private feedback request', 'torqueharbor' ) . '</button></form><h3>' . esc_html__( 'Actual feedback records', 'torqueharbor' ) . '</h3><table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Completed record', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Status', 'torqueharbor' ) . '</th><th scope="col">' . esc_html__( 'Rating and comment', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $page['feedback'] as $row ) {
				echo '<tr><td>' . esc_html( $row['label'] ) . '</td><td>' . esc_html( $row['status'] ) . '</td><td>' . esc_html( null === $row['data']['rating'] ? __( 'Not submitted', 'torqueharbor' ) : $row['data']['rating'] . ' / 5 — ' . $row['data']['comment'] ) . '</td></tr>';
			}
			echo '</tbody></table><p>' . esc_html( (string) $page['total'] ) . ' ' . esc_html__( 'matching completed records;', 'torqueharbor' ) . ' ' . esc_html( (string) $page['feedback_total'] ) . ' ' . esc_html__( 'feedback requests', 'torqueharbor' ) . '</p>';
			foreach ( array( max( 0, $offset - 20 ), $offset + 20 ) as $next ) {
				if ( $next !== $offset && ( $next < $offset || $next < max( $page['total'], $page['feedback_total'] ) ) ) {
					$url = add_query_arg(
						array(
							'page'                => 'torqueharbor',
							'tqh_feedback_type'   => $type,
							'tqh_feedback_offset' => $next,
							'tqh_feedback_search' => $search,
						),
						admin_url( 'admin.php' )
					);
					echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $next < $offset ? __( 'Previous', 'torqueharbor' ) : __( 'Next', 'torqueharbor' ) ) . '</a> ';
				}
			}
			echo '</section>';
		} catch ( TQH_Domain_Exception $failure ) {
			echo '<p role="alert">' . esc_html( $failure->getMessage() ) . '</p>';
		}
	}
}
