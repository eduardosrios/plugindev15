<?php
/**
 * Explicit native training loader and real due-time lifecycle actions.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loads only after deliberate consent and never during activation/bootstrap.
 *
 * @since 1.0.0
 */
final class TQH_Demo_Admin {
	/**
	 * Genuine per-example request results retained for native feedback.
	 *
	 * @var array
	 */
	private static $tqh_feedback = array();

	/**
	 * Registers actual Tools rendering and fixed protected POST actions.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'admin_init', array( __CLASS__, 'tqh_handle' ) );
		add_action( 'tqh_admin_render_tools', array( __CLASS__, 'tqh_render' ) );
	}

	/**
	 * Handles opt-in load/advance with nonce, current authority and stable intent.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_handle(): void {
		if ( ! isset( $_POST['tqh_demo_action'] ) || ! current_user_can( 'tqh_manage_imports' ) ) {
			return; }
		check_admin_referer( 'tqh_demo' );
		try {
			$input = wp_unslash( $_POST );
			TQH_Data::tqh_require( is_string( $input['tqh_demo_action'] ) && 'yes' === ( $input['consent'] ?? '' ) );
			$actor = TQH_Actor::tqh_current_user();
			TQH_Demo::tqh_authority( $actor );
			if ( 'load' === $input['tqh_demo_action'] ) {
				foreach ( TQH_Demo_Definitions::tqh_examples() as $key => $definition ) {
					$result               = tqh_plugin()->tqh_commands()->tqh_execute(
						'demo.load',
						array(
							'demo_key' => $key,
							'consent'  => true,
						),
						$actor,
						'torqueharbor-demo-v1-' . $key
					);
					self::$tqh_feedback[] = array(
						'label'   => $definition['label'],
						'message' => $result instanceof WP_Error ? $result->get_error_message() : __( 'Actual linked example is available. Review its current state below.', 'torqueharbor' ),
					);
				}
			} elseif ( 'advance' === $input['tqh_demo_action'] ) {
				$id                   = TQH_Portability_Values::tqh_number( $input['demo_id'] ?? null, 1 );
				$revision             = TQH_Portability_Values::tqh_number( $input['revision'] ?? null, 1 );
				$result               = tqh_plugin()->tqh_commands()->tqh_execute(
					'demo.advance',
					array(
						'id'       => $id,
						'revision' => $revision,
						'consent'  => true,
					),
					$actor,
					'torqueharbor-demo-advance-' . $id . '-' . $revision
				);
				self::$tqh_feedback[] = array(
					'label'   => __( 'Training workflow', 'torqueharbor' ),
					'message' => $result instanceof WP_Error ? $result->get_error_message() : __( 'Actual training workflow advanced. The current recorded outcome appears below.', 'torqueharbor' ),
				);
			} else {
				TQH_Data::tqh_require( false ); }
		} catch ( TQH_Domain_Exception $error ) {
			self::$tqh_feedback[] = array(
				'label'   => __( 'Demonstrations', 'torqueharbor' ),
				'message' => $error->getMessage(),
			); }
	}

	/**
	 * Renders exact current examples and normal-time training actions.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_render(): void {
		if ( ! current_user_can( 'tqh_manage_imports' ) ) {
			return; }
		$items = TQH_Demo::tqh_list( TQH_Actor::tqh_current_user() );
		if ( $items instanceof WP_Error ) {
			echo '<section class="tqh-panel"><h2>' . esc_html__( 'Functional demonstrations', 'torqueharbor' ) . '</h2><p>' . esc_html( $items->get_error_message() ) . '</p></section>';
			return; }
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Functional demonstrations', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Create two clearly marked Demo – examples for each appointment, session, diagnostic request and rental mode. Each uses new linked training customers, vehicles, services, locations and actual capacity where applicable. Repeated loads reuse the same eight examples. Existing business data and policies stay intact.', 'torqueharbor' ) . '</p><p>' . esc_html__( 'All demonstration communications are off. Prices and refundable security are zero; no external collection or real customer work is claimed. Advance explicitly records simulated training observations through the ordinary domain rules. Rental pickup becomes available at its displayed UTC start, never before it.', 'torqueharbor' ) . '</p>';
		foreach ( self::$tqh_feedback as $feedback ) {
			echo '<p role="status"><strong>' . esc_html( $feedback['label'] ) . ':</strong> ' . esc_html( $feedback['message'] ) . '</p>'; }
		echo '<form method="post">';
		wp_nonce_field( 'tqh_demo' );
		echo '<input type="hidden" name="tqh_demo_action" value="load"><p><label><input type="checkbox" name="consent" value="yes" required> ' . esc_html__( 'Create these eight training examples in this installation, with all messages off.', 'torqueharbor' ) . '</label></p><button type="submit" class="tqh-button tqh-button-primary">' . esc_html__( 'Load functional demonstrations', 'torqueharbor' ) . '</button></form>';
		if ( array() !== $items ) {
			echo '<div class="tqh-table-wrap"><table class="widefat"><thead><tr><th>' . esc_html__( 'Example', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Current actual state', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Planned UTC range', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Training workflow', 'torqueharbor' ) . '</th></tr></thead><tbody>';
			foreach ( $items as $item ) {
				$page = 'rental' === $item['mode'] ? 'torqueharbor-rentals' : 'torqueharbor-calendar';
				$url  = add_query_arg(
					array(
						'page' => $page,
						'rental' === $item['mode'] ? 'tqh_rental_id' : 'tqh_booking' => $item['target_id'],
					),
					admin_url( 'admin.php' )
				);
				echo '<tr><td><a href="' . esc_url( $url ) . '">' . esc_html( $item['label'] ) . '</a><br>' . esc_html( $item['mode'] . ' #' . $item['target_id'] ) . '</td><td>' . esc_html( $item['state'] . ' / ' . $item['target_status'] );
				if ( 0 < $item['work_order_id'] ) {
					echo '<br><a href="' . esc_url(
						add_query_arg(
							array(
								'page'    => 'torqueharbor-work-orders',
								'tqh_job' => $item['work_order_id'],
							),
							admin_url( 'admin.php' )
						)
					) . '">' . esc_html__( 'Work order', 'torqueharbor' ) . ' #' . esc_html( (string) $item['work_order_id'] ) . '</a>: ' . esc_html( $item['work_order_status'] ); }
				if ( 0 < $item['pickup_inspection_id'] ) {
					echo '<br>' . esc_html__( 'Pickup inspection', 'torqueharbor' ) . ' #' . esc_html( (string) $item['pickup_inspection_id'] ) . ' / ' . esc_html__( 'Return inspection', 'torqueharbor' ) . ' #' . esc_html( (string) $item['return_inspection_id'] ); }
				echo '</td><td>' . esc_html( ( $item['start_at'] ?? __( 'Unoccupied request', 'torqueharbor' ) ) . ' – ' . ( $item['end_at'] ?? '' ) ) . '</td><td>';
				if ( 'planned' === $item['state'] && ! in_array( $item['target_status'], array( 'missing', 'archived' ), true ) ) {
					echo '<form method="post">';
					wp_nonce_field( 'tqh_demo' );
					echo '<input type="hidden" name="tqh_demo_action" value="advance"><input type="hidden" name="demo_id" value="' . esc_attr( (string) $item['id'] ) . '"><input type="hidden" name="revision" value="' . esc_attr( (string) $item['revision'] ) . '"><label><input type="checkbox" name="consent" value="yes" required> ' . esc_html__( 'Record the simulated training workflow', 'torqueharbor' ) . '</label><p><button type="submit" class="tqh-button"' . disabled( 'rental' === $item['mode'] && ! $item['due'], true, false ) . '>' . esc_html__( 'Advance demonstration', 'torqueharbor' ) . '</button></p></form>';
					if ( 'rental' === $item['mode'] && ! $item['due'] ) {
						echo '<p>' . esc_html__( 'Not due yet. Reload after the displayed UTC start to enable pickup and return.', 'torqueharbor' ) . '</p>'; }
				} else {
					echo esc_html__( 'Recorded state retained; repeated load does not reset it.', 'torqueharbor' ); }
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</section>';
	}
}
