<?php
/**
 * Deliberate manager privacy actions in the existing customer screen.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides useful resumable erasure controls and native export destinations.
 *
 * @since 1.0.0
 */
final class TQH_Privacy_Admin {
	/**
	 * Shared plugin services.
	 *
	 * @var TQH_Plugin
	 */
	private $tqh_plugin;
	/**
	 * Privacy operations outside request rendering.
	 *
	 * @var TQH_Privacy
	 */
	private $tqh_privacy;
	/**
	 * Current request feedback.
	 *
	 * @var string
	 */
	private $tqh_feedback = '';
	/**
	 * Original unconfirmed operation, retained for an exact-key retry.
	 *
	 * @var array
	 */
	private $tqh_retry = array();

	/**
	 * Registers module-local rendering and CSRF-protected handlers.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin  $plugin Shared services.
	 * @param TQH_Privacy $privacy Initialized privacy service.
	 */
	public function __construct( TQH_Plugin $plugin, TQH_Privacy $privacy ) {
		$this->tqh_plugin  = $plugin;
		$this->tqh_privacy = $privacy;
		add_action( 'tqh_admin_render_customers', array( $this, 'tqh_render' ), 30 );
		add_action( 'admin_init', array( $this, 'tqh_handle' ), 14 );
	}

	/**
	 * Reads already native-unslashed plain form strings at their actual boundary.
	 *
	 * @since 1.0.0
	 * @param string $key Fixed POST input name.
	 * @return string Sanitized scalar, empty only when absent or invalid.
	 */
	private function tqh_input( $key ) {
		$value = filter_input( INPUT_POST, $key, FILTER_CALLBACK, array( 'options' => 'sanitize_text_field' ) );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Checks actual manager authority, nonce and explicit irreversible confirmation.
	 *
	 * @since 1.0.0
	 */
	public function tqh_handle() {
		$action = $this->tqh_input( 'tqh_privacy_action' );
		if ( '' === $action ) {
			return;
		}
		if ( ! current_user_can( 'tqh_manage_customers' ) || ! in_array( $action, array( 'start', 'step', 'cleanup' ), true ) ) {
			$this->tqh_feedback = TQH_Guarded_Messages::tqh_get( 'You cannot perform this privacy action.', 'torqueharbor' );
			return;
		}
		check_admin_referer( 'tqh_privacy_' . $action, 'tqh_privacy_nonce' );
		if ( 'cleanup' === $action ) {
			$result = $this->tqh_privacy->tqh_cleanup_files();
			/* translators: 1: removed ciphertext files, 2: pending cleanup files. */
			$this->tqh_feedback = sprintf( TQH_Guarded_Messages::tqh_get( 'Private file cleanup: %1$d removed; %2$d still pending in this batch.', 'torqueharbor' ), $result['deleted'], $result['pending'] );
			return;
		}
		$id       = $this->tqh_input( 'tqh_privacy_id' );
		$revision = $this->tqh_input( 'tqh_privacy_revision' );
		$key      = $this->tqh_input( 'tqh_privacy_key' );
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $id ) || 1 !== preg_match( '/^[1-9][0-9]{0,17}$/D', $revision ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) || ( 'start' === $action && 'yes' !== $this->tqh_input( 'tqh_privacy_confirm' ) ) ) {
			$this->tqh_feedback = TQH_Guarded_Messages::tqh_get( 'Choose a current identity, confirm erasure and submit a valid action.', 'torqueharbor' );
			return;
		}
		$payload = array(
			'id'       => (int) $id,
			'revision' => (int) $revision,
		);
		$result  = $this->tqh_plugin->tqh_commands()->tqh_execute( 'privacy.' . $action, $payload, TQH_Actor::tqh_current_user(), $key );
		if ( is_wp_error( $result ) ) {
			$this->tqh_feedback = $result->get_error_message();
			$this->tqh_retry    = array(
				'action'   => $action,
				'id'       => $payload['id'],
				'revision' => $payload['revision'],
				'key'      => $key,
			);
			return;
		}
		$this->tqh_feedback = $result['done'] ? TQH_Guarded_Messages::tqh_get( 'Selected personal data was anonymized. Review retained evidence and private file cleanup below.', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'The privacy batch was saved. Continue the request below.', 'torqueharbor' );
		$this->tqh_privacy->tqh_cleanup_files();
	}

	/**
	 * Renders a real native form with stable action identity and current revision.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed start, step or cleanup action.
	 * @param int    $id Optional. Selected customer/job identifier. Default 0.
	 * @param int    $revision Optional. Exact record revision. Default 0.
	 * @param string $key Optional. Original unresolved key. Default empty creates a new action.
	 */
	private function tqh_form( $action, $id = 0, $revision = 0, $key = '' ) {
		echo '<form method="post">';
		echo '<input type="hidden" name="tqh_privacy_nonce" value="' . esc_attr( wp_create_nonce( 'tqh_privacy_' . $action ) ) . '">';
		echo '<input type="hidden" name="tqh_privacy_action" value="' . esc_attr( $action ) . '">';
		if ( 'cleanup' !== $action ) {
			echo '<input type="hidden" name="tqh_privacy_id" value="' . esc_attr( $id ) . '"><input type="hidden" name="tqh_privacy_revision" value="' . esc_attr( $revision ) . '"><input type="hidden" name="tqh_privacy_key" value="' . esc_attr( '' === $key ? wp_generate_uuid4() : $key ) . '">';
		}
		if ( 'start' === $action ) {
			echo '<p><label><input type="checkbox" name="tqh_privacy_confirm" value="yes" required> ' . esc_html__( 'I verified the selected identity and understand that anonymization cannot be undone. Financial and unresolved operational evidence may remain.', 'torqueharbor' ) . '</label></p>';
		}
		$label = 'start' === $action ? TQH_Guarded_Messages::tqh_get( 'Start personal data erasure', 'torqueharbor' ) : ( 'step' === $action ? TQH_Guarded_Messages::tqh_get( 'Continue privacy request', 'torqueharbor' ) : TQH_Guarded_Messages::tqh_get( 'Retry private file cleanup', 'torqueharbor' ) );
		echo '<button class="tqh-button" type="submit">' . esc_html( '' === $key ? $label : TQH_Guarded_Messages::tqh_get( 'Retry the same privacy action', 'torqueharbor' ) ) . '</button></form>';
	}

	/**
	 * Shows deliberate erasure, resumable progress and actual native export links.
	 *
	 * @since 1.0.0
	 */
	public function tqh_render() {
		if ( ! current_user_can( 'tqh_manage_customers' ) ) {
			return;
		}
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Customer privacy', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Export personal data through a confirmed WordPress request. An unverified profile email does not establish ownership. Erasure locks the selected identity, removes eligible personal details in bounded batches, and preserves financial documents, agreements and unresolved work for review.', 'torqueharbor' ) . '</p>';
		echo '<p><a class="tqh-button tqh-button-secondary" href="' . esc_url( admin_url( 'export-personal-data.php' ) ) . '">' . esc_html__( 'Open personal data exports', 'torqueharbor' ) . '</a> <a class="tqh-button tqh-button-secondary" href="' . esc_url( admin_url( 'erase-personal-data.php' ) ) . '">' . esc_html__( 'Open confirmed erasure requests', 'torqueharbor' ) . '</a></p>';
		if ( '' !== $this->tqh_feedback ) {
			echo '<p role="status">' . esc_html( $this->tqh_feedback ) . '</p>';
		}
		if ( array() !== $this->tqh_retry ) {
			echo '<p>' . esc_html__( 'Resolve this original action before starting another privacy mutation.', 'torqueharbor' ) . '</p>';
			$this->tqh_form( $this->tqh_retry['action'], $this->tqh_retry['id'], $this->tqh_retry['revision'], $this->tqh_retry['key'] );
			echo '</section>';
			return;
		}
		$id       = filter_input( INPUT_GET, 'tqh_edit', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$customer = is_int( $id ) ? $this->tqh_plugin->tqh_records()->tqh_get_record( 'customer', $id ) : null;
		if ( is_wp_error( $customer ) ) {
			echo '<p role="alert">' . esc_html( $customer->get_error_message() ) . '</p>';
		} elseif ( null !== $customer && 'erasure_pending' !== $customer['status'] ) {
			echo '<h3>' . esc_html( $customer['label'] ) . '</h3>';
			if ( 'redacted' === $customer['status'] ) {
				echo '<p>' . esc_html__( 'Run another bounded reconciliation after a retained provider removal is confirmed. The erased identity stays locked and financial evidence remains retained.', 'torqueharbor' ) . '</p>';
			}
			$this->tqh_form( 'start', $customer['id'], $customer['revision'] );
		} else {
			echo '<p>' . esc_html__( 'Open a customer in the list above to start a deliberate identity erasure.', 'torqueharbor' ) . '</p>';
		}
		$page = filter_input(
			INPUT_GET,
			'privacy_page',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 1000000,
				),
			)
		);
		$page = is_int( $page ) ? $page : 1;
		$jobs = $this->tqh_plugin->tqh_records()->tqh_query_records( 'privacy_erasure', array( 'order' => 'DESC' ), 10, ( $page - 1 ) * 10 );
		if ( is_wp_error( $jobs ) ) {
			echo '<p role="alert">' . esc_html( $jobs->get_error_message() ) . '</p>';
		} else {
			foreach ( $jobs['items'] as $job ) {
				/* translators: 1: privacy request number, 2: redacted records, 3: retained records or delivery intents. */
				echo '<h3>' . esc_html( sprintf( TQH_Guarded_Messages::tqh_get( 'Request %1$d: %2$d redacted; %3$d retained', 'torqueharbor' ), $job['id'], $job['data']['redacted'], $job['data']['retained'] ) ) . '</h3>';
				if ( 'active' === $job['status'] ) {
					$this->tqh_form( 'step', $job['id'], $job['revision'] );
				} elseif ( 0 < $job['data']['retained'] ) {
					$subject = $this->tqh_plugin->tqh_records()->tqh_get_record( 'customer', $job['customer_id'] );
					if ( ! is_wp_error( $subject ) && null !== $subject && 'redacted' === $subject['status'] ) {
						echo '<p>' . esc_html__( 'After a retained provider removal is confirmed, reconcile this erased identity again. Financial evidence stays retained.', 'torqueharbor' ) . '</p>';
						$this->tqh_form( 'start', $subject['id'], $subject['revision'] );
					}
				}
				echo '<p><a href="' . esc_url(
					add_query_arg(
						array(
							'tqh_privacy_review'  => $job['id'],
							'privacy_record_page' => 1,
						)
					)
				) . '">' . esc_html__( 'Review retained records', 'torqueharbor' ) . '</a></p>';
			}
			if ( 1 < $page ) {
				echo '<a href="' . esc_url( add_query_arg( 'privacy_page', $page - 1 ) ) . '">' . esc_html__( 'Previous requests', 'torqueharbor' ) . '</a> ';
			}
			if ( $page * 10 < $jobs['total'] ) {
				echo '<a href="' . esc_url( add_query_arg( 'privacy_page', $page + 1 ) ) . '">' . esc_html__( 'Next requests', 'torqueharbor' ) . '</a>';
			}
		}
		$this->tqh_review();
		$pending = $this->tqh_plugin->tqh_records()->tqh_count_records( 'privacy_file_cleanup', array( 'status' => 'pending' ) );
		if ( is_wp_error( $pending ) || 0 < $pending ) {
			echo '<p role="alert">' . esc_html__( 'Some protected ciphertext cleanup remains unconfirmed. Retry cleanup after restoring local storage access; metadata anonymization does not prove physical file removal.', 'torqueharbor' ) . '</p>';
			$this->tqh_form( 'cleanup' );
		}
		echo '<p class="tqh-help">' . esc_html__( 'Unconverted leads expire after 30 days; raw visitor IP addresses are not stored by lead intake. Old non-financial response copies expire in bounded batches. Consent removal is queued for the configured provider; unavailable setup and uncertain requests remain for review. Confirmed WordPress account requests also cover plugin account profiles and explicit external login links. Financial and staff-permission evidence is retained. This tool does not promise legal compliance or erase WordPress accounts, backups or server logs.', 'torqueharbor' ) . '</p></section>';
	}

	/**
	 * Lists the selected request's still-linked retained records without exposing private bytes.
	 *
	 * @since 1.0.0
	 */
	private function tqh_review() {
		$id = filter_input( INPUT_GET, 'tqh_privacy_review', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( ! is_int( $id ) ) {
			return;
		}
		$job = $this->tqh_plugin->tqh_records()->tqh_get_record( 'privacy_erasure', $id );
		if ( is_wp_error( $job ) || null === $job ) {
			echo '<p role="alert">' . esc_html__( 'The selected privacy request is unavailable.', 'torqueharbor' ) . '</p>';
			return;
		}
		$page = filter_input(
			INPUT_GET,
			'privacy_record_page',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 1000000,
				),
			)
		);
		$page = is_int( $page ) ? $page : 1;
		$rows = $this->tqh_plugin->tqh_records()->tqh_find_customer_records( $job['customer_id'], 21, ( $page - 1 ) * 20 );
		if ( is_wp_error( $rows ) ) {
			echo '<p role="alert">' . esc_html( $rows->get_error_message() ) . '</p>';
			return;
		}
		echo '<h3>' . esc_html__( 'Retained record review', 'torqueharbor' ) . '</h3><p>' . esc_html__( 'These links remain for financial, agreement, unfinished-operation or cleanup review. Immutable financial facts and issued snapshots are preserved. Uncertain delivery evidence remains in notification delivery tools; do not retry a payment merely to remove its data.', 'torqueharbor' ) . '</p><ul>';
		foreach ( array_slice( $rows, 0, 20 ) as $row ) {
			if ( str_starts_with( $row['type'], 'privacy_' ) ) {
				continue;
			}
			/* translators: 1: retained record number, 2: current record label. */
			echo '<li>' . esc_html( sprintf( TQH_Guarded_Messages::tqh_get( 'Record %1$d: %2$s', 'torqueharbor' ), $row['id'], $row['label'] ) ) . '</li>';
		}
		echo '</ul>';
		if ( 1 < $page ) {
			echo '<a href="' . esc_url( add_query_arg( 'privacy_record_page', $page - 1 ) ) . '">' . esc_html__( 'Previous retained records', 'torqueharbor' ) . '</a> ';
		}
		if ( 20 < count( $rows ) ) {
			echo '<a href="' . esc_url( add_query_arg( 'privacy_record_page', $page + 1 ) ) . '">' . esc_html__( 'Next retained records', 'torqueharbor' ) . '</a>';
		}
	}
}
