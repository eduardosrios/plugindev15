<?php
/**
 * Native granular staff-permission controls.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shows actual account grants and explicit durable permission operations.
 *
 * @since 1.0.0
 */
final class TQH_Access_Admin {

	/**
	 * Current request result, never persisted as a synthetic account success.
	 *
	 * @var array|WP_Error|null
	 */
	private static array|WP_Error|null $tqh_result = null;

	/**
	 * Registers a real section below Catalog resources and native POST handling.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'admin_init', array( __CLASS__, 'tqh_submit' ) );
		add_action( 'tqh_admin_render_catalog', array( __CLASS__, 'tqh_render' ), 30 );
	}

	/**
	 * Validates a fixed native operation without transforming an unknown action.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual native control value.
	 * @return string Fixed operation or empty invalid input.
	 */
	public static function tqh_operation( mixed $value ): string {
		return is_string( $value ) && in_array( $value, array( 'prepare', 'apply', 'reconcile', 'close' ), true ) ? $value : '';
	}

	/**
	 * Accepts only a bounded opaque native command identity.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual retry reference.
	 * @return string Exact valid reference or empty input.
	 */
	public static function tqh_key( mixed $value ): string {
		return is_string( $value ) && 1 === preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $value ) ? $value : '';
	}

	/**
	 * Reads a plain bounded control through an explicit validation callback.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual search or audit reason.
	 * @return string Plain control value with no executable markup.
	 */
	public static function tqh_text( mixed $value ): string {
		return is_string( $value ) && 1000 >= strlen( $value ) ? TQH_Guarded_Text::tqh_plain( $value ) : '';
	}

	/**
	 * Handles only this nonce-protected native manager form.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_submit(): void {
		$operation = filter_input( INPUT_POST, 'tqh_access_operation', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_operation' ) ) );
		if ( ! is_string( $operation ) || '' === $operation ) {
			return;
		}
		check_admin_referer( 'tqh_access_permissions' );
		$actor = TQH_Actor::tqh_current_user();
		$key   = filter_input( INPUT_POST, 'tqh_access_key', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_key' ) ) );
		if ( ! $actor->tqh_can( 'tqh_manage_staff' ) || ! is_string( $key ) || '' === $key ) {
			self::$tqh_result = new WP_Error( 'tqh_access_permissions', __( 'Use the current staff manager form before changing account permissions.', 'torqueharbor' ) );
			return;
		}
		try {
			if ( 'prepare' === $operation ) {
				$user_id = filter_input( INPUT_POST, 'tqh_staff_account', FILTER_VALIDATE_INT );
				$grants  = array();
				foreach ( array_keys( TQH_Access_Permissions::tqh_capabilities() ) as $capability ) {
					$grant = filter_input( INPUT_POST, $capability, FILTER_VALIDATE_INT );
					TQH_Data::tqh_require( in_array( $grant, array( 0, 1 ), true ) );
					$grants[ $capability ] = 1 === $grant;
				}
				TQH_Data::tqh_require( is_int( $user_id ) && 0 < $user_id );
				self::$tqh_result = tqh_plugin()->tqh_commands()->tqh_execute(
					'access.permissions.prepare',
					array(
						'user_id' => $user_id,
						'grants'  => $grants,
					),
					$actor,
					$key
				);
			} else {
				$id = filter_input( INPUT_POST, 'tqh_access_id', FILTER_VALIDATE_INT );
				TQH_Data::tqh_require( is_int( $id ) && 0 < $id );
				if ( 'close' === $operation ) {
					$revision = filter_input( INPUT_POST, 'tqh_access_revision', FILTER_VALIDATE_INT );
					$reason   = filter_input( INPUT_POST, 'tqh_access_reason', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_text' ) ) );
					TQH_Data::tqh_require( is_int( $revision ) && is_string( $reason ) );
					self::$tqh_result = tqh_plugin()->tqh_commands()->tqh_execute(
						'access.permissions.close',
						array(
							'id'       => $id,
							'revision' => $revision,
							'reason'   => $reason,
						),
						$actor,
						$key
					);
				} else {
					self::$tqh_result = TQH_Access_Permissions::tqh_run( $id, $actor, 'reconcile' === $operation );
				}
			}
		} catch ( TQH_Domain_Exception $failure ) {
			self::$tqh_result = $failure->tqh_error();
		}
	}

	/**
	 * Emits the real native nonce and stable operation reference.
	 *
	 * @since 1.0.0
	 * @param string $operation Fixed prepare, apply, reconcile or close action.
	 * @param array  $record Optional. Current durable operation. Default empty.
	 */
	private static function tqh_form( string $operation, array $record = array() ): void {
		echo '<form method="post" class="tqh-access-permissions-form">';
		wp_nonce_field( 'tqh_access_permissions' );
		$key              = filter_input( INPUT_POST, 'tqh_access_key', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_key' ) ) );
		$posted_operation = filter_input( INPUT_POST, 'tqh_access_operation', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_operation' ) ) );
		$posted_id        = filter_input( INPUT_POST, 'tqh_access_id', FILTER_VALIDATE_INT );
		$same_form        = $operation === $posted_operation && ( empty( $record ) ? 'prepare' === $operation : $record['id'] === $posted_id );
		$key              = $same_form && is_wp_error( self::$tqh_result ) && is_string( $key ) && '' !== $key ? $key : 'access_' . bin2hex( random_bytes( 16 ) );
		echo '<input type="hidden" name="tqh_access_operation" value="' . esc_attr( $operation ) . '"><input type="hidden" name="tqh_access_key" value="' . esc_attr( $key ) . '">';
		if ( $record ) {
			echo '<input type="hidden" name="tqh_staff_account" value="' . esc_attr( (string) $record['owner_id'] ) . '">';
			echo '<input type="hidden" name="tqh_access_id" value="' . esc_attr( (string) $record['id'] ) . '"><input type="hidden" name="tqh_access_revision" value="' . esc_attr( (string) $record['revision'] ) . '">';
		}
	}

	/**
	 * Renders real paginated WordPress account labels and observed permission states.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized services.
	 */
	public static function tqh_render( TQH_Plugin $plugin ): void {
		if ( ! current_user_can( 'tqh_manage_staff' ) ) {
			return;
		}
		$search   = filter_input( INPUT_GET, 'tqh_staff_search', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_text' ) ) ) ?? '';
		$offset   = filter_input( INPUT_GET, 'tqh_staff_offset', FILTER_VALIDATE_INT );
		$offset   = is_int( $offset ) ? $offset : 0;
		$offset   = max( 0, min( 100000, $offset ) );
		$selected = filter_input( INPUT_POST, 'tqh_staff_account', FILTER_VALIDATE_INT );
		$selected = is_int( $selected ) && 0 < $selected ? $selected : filter_input( INPUT_GET, 'tqh_staff_account', FILTER_VALIDATE_INT );
		$selected = is_int( $selected ) && 0 < $selected ? $selected : 0;
		$query    = new WP_User_Query(
			array(
				'number'         => 20,
				'offset'         => $offset,
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'count_total'    => true,
				'search'         => '' === $search ? '' : '*' . $search . '*',
				'search_columns' => array( 'user_login', 'display_name' ),
			)
		);
		echo '<section class="tqh-card tqh-access-permissions"><h2>' . esc_html__( 'Staff account permissions', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Choose an existing staff account, review its six own-workspace permissions, then prepare and apply the change. Existing roles and global manager permissions stay outside this control.', 'torqueharbor' ) . '</p>';
		if ( is_wp_error( self::$tqh_result ) ) {
			echo '<p role="alert">' . esc_html( self::$tqh_result->get_error_message() ) . '</p>';
		} elseif ( is_array( self::$tqh_result ) ) {
			echo '<p role="status">' . esc_html__( 'Current permission change status:', 'torqueharbor' ) . ' ' . esc_html( self::$tqh_result['status'] ?? '' ) . '</p>';
		}
		echo '<form method="get"><input type="hidden" name="page" value="torqueharbor-catalog"><label>' . esc_html__( 'Search staff accounts', 'torqueharbor' ) . ' <input type="search" name="tqh_staff_search" value="' . esc_attr( $search ) . '"></label> <button class="button" type="submit">' . esc_html__( 'Search', 'torqueharbor' ) . '</button></form><form method="get"><input type="hidden" name="page" value="torqueharbor-catalog"><label>' . esc_html__( 'Account', 'torqueharbor' ) . ' <select name="tqh_staff_account" required><option value="">' . esc_html__( 'Choose an account', 'torqueharbor' ) . '</option>';
		$shown = array();
		foreach ( $query->get_results() as $user ) {
			$shown[] = $user->ID;
			echo '<option value="' . esc_attr( (string) $user->ID ) . '" ' . selected( $selected, $user->ID, false ) . '>' . esc_html( $user->display_name . ' (' . $user->user_login . ')' ) . '</option>';
		}
		$user = 0 < $selected ? get_userdata( $selected ) : false;
		if ( false !== $user && ! in_array( $selected, $shown, true ) ) {
			echo '<option value="' . esc_attr( (string) $selected ) . '" selected>' . esc_html( $user->display_name . ' (' . $user->user_login . ')' ) . '</option>';
		}
		echo '</select></label> <button class="button" type="submit">' . esc_html__( 'Review permissions', 'torqueharbor' ) . '</button></form><p>' . esc_html__( 'Matching accounts:', 'torqueharbor' ) . ' ' . esc_html( (string) $query->get_total() ) . '</p>';
		foreach ( array(
			max( 0, $offset - 20 ) => __( 'Previous accounts', 'torqueharbor' ),
			$offset + 20           => __( 'Next accounts', 'torqueharbor' ),
		) as $next => $label ) {
			if ( $next !== $offset && $next < $query->get_total() ) {
				echo '<a class="button" href="' . esc_url(
					add_query_arg(
						array(
							'page'              => 'torqueharbor-catalog',
							'tqh_staff_search'  => $search,
							'tqh_staff_offset'  => $next,
							'tqh_staff_account' => $selected,
						),
						admin_url( 'admin.php' )
					)
				) . '">' . esc_html( $label ) . '</a> ';
			}
		}
		if ( false === $user ) {
			echo '</section>';
			return;
		}
		self::tqh_form( 'prepare' );
		echo '<input type="hidden" name="tqh_staff_account" value="' . esc_attr( (string) $selected ) . '">';
		foreach ( TQH_Access_Permissions::tqh_capabilities() as $capability => $label ) {
			$posted = filter_input( INPUT_POST, $capability, FILTER_VALIDATE_INT );
			$grant  = is_wp_error( self::$tqh_result ) && in_array( $posted, array( 0, 1 ), true ) ? 1 === $posted : user_can( $user, $capability );
			echo '<p><input type="hidden" name="' . esc_attr( $capability ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $capability ) . '" value="1" ' . checked( $grant, true, false ) . '> ' . esc_html( $label ) . '</label></p>';
		}
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Prepare permission change', 'torqueharbor' ) . '</button></form>';
		$operations = $plugin->tqh_records()->tqh_find_records(
			'access_permission',
			array(
				'owner_id' => $selected,
				'archived' => 0,
				'order_by' => 'id',
				'order'    => 'DESC',
			),
			20
		);
		if ( is_wp_error( $operations ) ) {
			echo '<p role="alert">' . esc_html( $operations->get_error_message() ) . '</p>';
		} else {
			foreach ( $operations as $record ) {
				echo '<h3>' . esc_html( $record['label'] ) . ' ' . esc_html( (string) $record['id'] ) . ': ' . esc_html( $record['status'] ) . '</h3>';
				if ( 'prepared' === $record['status'] ) {
					self::tqh_form( 'apply', $record );
					echo '<button type="submit" class="button">' . esc_html__( 'Apply prepared grants', 'torqueharbor' ) . '</button></form>';
				}
				if ( in_array( $record['status'], array( 'processing', 'uncertain' ), true ) ) {
					echo '<p>' . esc_html__( 'The previous application is unconfirmed. Reconcile current account grants without repeating the account update.', 'torqueharbor' ) . '</p>';
					self::tqh_form( 'reconcile', $record );
					echo '<button type="submit" class="button">' . esc_html__( 'Read current account grants', 'torqueharbor' ) . '</button></form>';
				}
				if ( in_array( $record['status'], array( 'prepared', 'uncertain' ), true ) ) {
					self::tqh_form( 'close', $record );
					echo '<label>' . esc_html__( 'Reason for closing this attempt', 'torqueharbor' ) . ' <input type="text" name="tqh_access_reason" maxlength="1000" required></label> <button type="submit" class="button">' . esc_html__( 'Close attempt without changing grants', 'torqueharbor' ) . '</button></form>';
				}
			}
		}
		echo '</section>';
	}
}
