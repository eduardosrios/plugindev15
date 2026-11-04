<?php
/**
 * Deliberate customer merge selection, preview and confirmation.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides an authenticated manager workflow without inferring identity matches.
 *
 * @since 1.0.0
 */
final class TQH_Customer_Merge_Admin {
	/**
	 * Request-local workflow values; never a stored authorization grant.
	 *
	 * @var array
	 */
	private static $tqh_state = array();

	/**
	 * Registers the customer-page section and nonce-protected POST handler.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap() {
		add_action( 'admin_init', array( __CLASS__, 'tqh_handle' ), 12 );
		add_action( 'tqh_admin_render_customers', array( __CLASS__, 'tqh_render' ), 30 );
	}

	/**
	 * Preserves a bounded original scalar for subsequent explicit validation.
	 *
	 * @since 1.0.0
	 * @param mixed $value Original submitted scalar.
	 * @return string|false Valid UTF-8 string or rejection.
	 */
	public static function tqh_scalar( $value ) {
		return is_string( $value ) && 128 >= strlen( $value ) && mb_check_encoding( $value, 'UTF-8' ) && false === strpos( $value, "\0" ) ? $value : false;
	}

	/**
	 * Reads one strictly scalar POST value without coercing arrays.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed form field name.
	 * @return string Original value, or an empty string when absent/invalid.
	 */
	private static function tqh_input( $name ) {
		$value = filter_input( INPUT_POST, $name, FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_scalar' ) ) );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Dispatches an explicit preview or confirmed guarded merge.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_handle() {
		if ( ! isset( $_POST['tqh_merge_action'] ) ) {
			return;
		}
		check_admin_referer( 'tqh_customer_merge', 'tqh_merge_nonce' );
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			wp_die( esc_html__( 'You cannot merge customer profiles.', 'torqueharbor' ), '', array( 'response' => 403 ) );
		}
		$source          = filter_input( INPUT_POST, 'tqh_merge_source', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$target          = filter_input( INPUT_POST, 'tqh_merge_target', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		self::$tqh_state = array(
			'source' => is_int( $source ) ? $source : 0,
			'target' => is_int( $target ) ? $target : 0,
		);
		$actor           = TQH_Actor::tqh_current_user();
		if ( 'preview' === self::tqh_input( 'tqh_merge_action' ) ) {
			$result = TQH_Customer_Merge::tqh_preview( $source, $target, $actor );
			if ( ! is_wp_error( $result ) ) {
				self::$tqh_state['preview'] = $result;
				self::$tqh_state['key']     = wp_generate_uuid4();
			}
		} elseif ( 'confirm' === self::tqh_input( 'tqh_merge_action' ) ) {
			$key     = self::tqh_input( 'tqh_merge_key' );
			$digest  = self::tqh_input( 'tqh_merge_digest' );
			$owner   = filter_input( INPUT_POST, 'tqh_merge_owner', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			$payload = array(
				'source_id'       => $source,
				'target_id'       => $target,
				'preview_digest'  => $digest,
				'target_owner_id' => $owner,
				'confirm'         => '1' === self::tqh_input( 'tqh_merge_consent' ),
			);
			if ( ! wp_is_uuid( $key, 4 ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $digest ) || ! is_int( $source ) || ! is_int( $target ) || ! is_int( $owner ) ) {
				$result = new WP_Error( 'tqh_merge_form', TQH_Guarded_Messages::tqh_get( 'Reopen the customer merge preview before confirming.', 'torqueharbor' ) );
			} else {
				$result = tqh_plugin()->tqh_commands()->tqh_execute( 'customers.merge', $payload, $actor, $key );
				if ( is_wp_error( $result ) && ! empty( $result->get_error_data()['retry_same_key'] ) ) {
					self::$tqh_state['retry'] = $payload;
					self::$tqh_state['key']   = $key;
				}
			}
			if ( ! is_wp_error( $result ) ) {
				self::$tqh_state['success'] = TQH_Guarded_Messages::tqh_get( 'The selected duplicate was merged. Business links now belong to the surviving profile. Review its records below.', 'torqueharbor' );
			}
		} else {
			$result = new WP_Error( 'tqh_merge_form', TQH_Guarded_Messages::tqh_get( 'Choose a customer merge action.', 'torqueharbor' ) );
		}
		if ( is_wp_error( $result ) ) {
			self::$tqh_state['error'] = $result->get_error_message();
		}
	}

	/**
	 * Renders a real paginated lookup using the shared authenticated controller.
	 *
	 * @since 1.0.0
	 * @param string $side Fixed source or target selector.
	 * @param string $label Customer-facing selector label.
	 */
	private static function tqh_picker( $side, $label ) {
		$id     = self::$tqh_state[ $side ] ?? 0;
		$record = 0 < $id ? tqh_plugin()->tqh_records()->tqh_get_record( 'customer', $id ) : null;
		echo '<div class="tqh-field"><label for="tqh-merge-' . esc_attr( $side ) . '">' . esc_html( $label ) . '</label><div class="tqh-lookup" data-tqh-kind="customer"><select required id="tqh-merge-' . esc_attr( $side ) . '" name="tqh_merge_' . esc_attr( $side ) . '"><option value="">' . esc_html__( 'Select a customer', 'torqueharbor' ) . '</option>';
		if ( is_array( $record ) ) {
			echo '<option selected value="' . esc_attr( $id ) . '">' . esc_html( $record['label'] . ' — ' . ( $record['data']['email'] ?? '' ) ) . '</option>';
		}
		echo '</select><p><label class="screen-reader-text" for="tqh-merge-' . esc_attr( $side ) . '-search">' . esc_html__( 'Search customers by name', 'torqueharbor' ) . '</label><input class="tqh-lookup-search" type="search" maxlength="80" id="tqh-merge-' . esc_attr( $side ) . '-search"></p><p><button type="button" class="button tqh-lookup-run">' . esc_html__( 'Search', 'torqueharbor' ) . '</button> <button type="button" class="button tqh-lookup-previous" disabled>' . esc_html__( 'Previous', 'torqueharbor' ) . '</button> <button type="button" class="button tqh-lookup-next" disabled>' . esc_html__( 'Next', 'torqueharbor' ) . '</button></p><p class="tqh-help tqh-lookup-status" role="status"></p></div></div>';
	}

	/**
	 * Renders an explicit preview or unresolved retry confirmation.
	 *
	 * @since 1.0.0
	 * @param array $payload Exact preview-bound command values.
	 * @param bool  $retry Optional. Whether the previous outcome remains unresolved. Default false.
	 */
	private static function tqh_confirmation( array $payload, $retry = false ) {
		echo '<form method="post" data-tqh-confirm="' . esc_attr__( 'Merge these explicitly selected profiles? The duplicate will be archived, its access proofs revoked and its business links moved. Issued financial records remain unchanged.', 'torqueharbor' ) . '">';
		wp_nonce_field( 'tqh_customer_merge', 'tqh_merge_nonce' );
		echo '<input type="hidden" name="tqh_merge_action" value="confirm"><input type="hidden" name="tqh_merge_source" value="' . esc_attr( $payload['source_id'] ) . '"><input type="hidden" name="tqh_merge_target" value="' . esc_attr( $payload['target_id'] ) . '"><input type="hidden" name="tqh_merge_digest" value="' . esc_attr( $payload['preview_digest'] ) . '"><input type="hidden" name="tqh_merge_owner" value="' . esc_attr( $payload['target_owner_id'] ) . '"><input type="hidden" name="tqh_merge_key" value="' . esc_attr( self::$tqh_state['key'] ) . '"><p><label><input type="checkbox" required name="tqh_merge_consent" value="1"> ' . esc_html__( 'I reviewed both identities and the surviving account. Archive the duplicate and transfer its linked records.', 'torqueharbor' ) . '</label></p><button type="submit" class="tqh-button tqh-button-primary">' . esc_html( $retry ? TQH_Guarded_Messages::tqh_get( 'Resolve the same merge', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Confirm customer merge', 'torqueharbor' ) ) . '</button></form>';
	}

	/**
	 * Presents selection, exact identity/link preview and an explicit second step.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_render() {
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			return;
		}
		echo '<section class="tqh-panel" id="tqh-customer-merge"><h2>' . esc_html__( 'Merge duplicate customers', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Select both profiles deliberately. Matching email addresses never merge customers automatically. The surviving profile and its linked account are kept.', 'torqueharbor' ) . '</p>';
		foreach ( array( 'error', 'success' ) as $kind ) {
			if ( isset( self::$tqh_state[ $kind ] ) ) {
				echo '<div class="tqh-feedback tqh-feedback-' . esc_attr( $kind ) . '" role="status"><p>' . esc_html( self::$tqh_state[ $kind ] ) . '</p></div>';
			}
		}
		if ( isset( self::$tqh_state['preview'] ) ) {
			$preview = self::$tqh_state['preview'];
			echo '<h3>' . esc_html__( 'Review the selected identities', 'torqueharbor' ) . '</h3><dl class="tqh-reference">';
			foreach ( array(
				'source' => TQH_Guarded_Messages::tqh_get( 'Duplicate to archive', 'torqueharbor' ),
				'target' => TQH_Guarded_Messages::tqh_get( 'Surviving customer', 'torqueharbor' ),
			) as $side => $label ) {
				$identity = $preview[ $side ];
				$user     = 0 < $identity['owner_id'] ? get_userdata( $identity['owner_id'] ) : false;
				echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $identity['name'] . ' — ' . $identity['email'] ) . '<br>' . esc_html( $user ? $user->display_name . ' (' . $user->user_login . ')' : TQH_Guarded_Messages::tqh_get( 'No linked account', 'torqueharbor' ) ) . '</dd>';
			}
			echo '</dl><p>' . esc_html__( 'Linked records to transfer or revoke:', 'torqueharbor' ) . ' ' . esc_html( $preview['linked_record_total'] ) . '</p><ul>';
			foreach ( $preview['linked_record_counts'] as $type => $count ) {
				$labels = array(
					'vehicle'               => TQH_Guarded_Messages::tqh_get( 'Vehicles', 'torqueharbor' ),
					'vehicle_reading'       => TQH_Guarded_Messages::tqh_get( 'Vehicle readings', 'torqueharbor' ),
					'private_file'          => TQH_Guarded_Messages::tqh_get( 'Private evidence files', 'torqueharbor' ),
					'customer_verification' => TQH_Guarded_Messages::tqh_get( 'Verification proofs to revoke', 'torqueharbor' ),
					'lead'                  => TQH_Guarded_Messages::tqh_get( 'Diagnostic leads', 'torqueharbor' ),
					'booking'               => TQH_Guarded_Messages::tqh_get( 'Bookings', 'torqueharbor' ),
					'work_order'            => TQH_Guarded_Messages::tqh_get( 'Work orders', 'torqueharbor' ),
					'rental'                => TQH_Guarded_Messages::tqh_get( 'Rentals', 'torqueharbor' ),
					'payment'               => TQH_Guarded_Messages::tqh_get( 'Payments', 'torqueharbor' ),
				);
				echo '<li>' . esc_html( ( $labels[ $type ] ?? TQH_Guarded_Messages::tqh_get( 'Other linked records', 'torqueharbor' ) ) . ': ' . $count ) . '</li>';
			}
			echo '</ul><p>' . esc_html__( 'Source verification proofs are revoked. Issued document snapshots and financial ledger entries are preserved.', 'torqueharbor' ) . '</p>';
			self::tqh_confirmation(
				array(
					'source_id'       => $preview['source']['id'],
					'target_id'       => $preview['target']['id'],
					'preview_digest'  => $preview['preview_digest'],
					'target_owner_id' => $preview['target']['owner_id'],
				)
			);
		} elseif ( isset( self::$tqh_state['retry'] ) ) {
			self::tqh_confirmation( self::$tqh_state['retry'], true );
		}
		echo '<h3>' . esc_html__( 'Choose profiles for a new preview', 'torqueharbor' ) . '</h3><form method="post">';
		wp_nonce_field( 'tqh_customer_merge', 'tqh_merge_nonce' );
		echo '<input type="hidden" name="tqh_merge_action" value="preview">';
		self::tqh_picker( 'source', TQH_Guarded_Messages::tqh_get( 'Duplicate to archive', 'torqueharbor' ) );
		self::tqh_picker( 'target', TQH_Guarded_Messages::tqh_get( 'Surviving customer', 'torqueharbor' ) );
		echo '<button type="submit" class="tqh-button">' . esc_html__( 'Preview customer merge', 'torqueharbor' ) . '</button></form></section>';
	}
}
