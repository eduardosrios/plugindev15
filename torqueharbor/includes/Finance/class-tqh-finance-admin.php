<?php
/**
 * Native financial account actions and immutable document delivery controls.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Presents real accounts without exposing generic commands or editable JSON.
 *
 * @since 1.0.0
 */
final class TQH_Finance_Admin {

	/**
	 * Registers inner panels; the shared shell continues to own navigation.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_bootstrap(): void {
		add_action( 'tqh_admin_render_work_orders', array( __CLASS__, 'tqh_render' ), 30 );
		add_action( 'tqh_admin_render_rentals', array( __CLASS__, 'tqh_render' ), 30 );
	}

	/**
	 * Parses a real integer form value without coercion or silent overflow.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual scalar request value.
	 * @return int Parsed nonnegative integer.
	 */
	private static function tqh_number( $value ): int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(0|[1-9][0-9]{0,17})$/D', $value ) || (string) (int) $value !== $value ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_finance_form_number', __( 'Choose a current account, payment or document.', 'torqueharbor' ) );
		}
		return (int) $value;
	}

	/**
	 * Applies a fixed real form action using the current captured manager identity.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized services.
	 * @param TQH_Actor  $actor Actual financial manager captured before entry.
	 * @param array      $raw Original scalar form fields.
	 * @return array|WP_Error Actual committed action or precise failure.
	 */
	private static function tqh_submit( TQH_Plugin $plugin, TQH_Actor $actor, array $raw ): array|WP_Error {
		try {
			foreach ( $raw as $value ) {
				if ( ! is_string( $value ) || 4000 < strlen( $value ) ) {
					return new WP_Error( 'tqh_finance_form', __( 'Submit valid financial form values.', 'torqueharbor' ) );
				}
			}
			$action = $raw['action'] ?? '';
			$key    = $raw['key'] ?? '';
			if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{16,128}$/D', $key ) ) {
				return new WP_Error( 'tqh_finance_form_key', __( 'Reload this form before saving.', 'torqueharbor' ) );
			}
			$id      = self::tqh_number( $raw['account_id'] ?? null );
			$account = TQH_Finance::tqh_get( $id, $actor );
			if ( $account instanceof WP_Error ) {
				return $account;
			}
			$payload  = array(
				'account_id' => $id,
				'revision'   => self::tqh_number( $raw['revision'] ?? null ),
			);
			$commands = array(
				'apply'           => 'finance.estimate.apply',
				'estimate_issue'  => 'documents.estimate.issue',
				'payment'         => 'finance.offline.record',
				'refund'          => 'finance.offline.refund',
				'security'        => 'finance.security.record',
				'security_refund' => 'finance.security.refund',
				'retain'          => 'finance.security.retain',
				'adjust'          => 'finance.adjust',
				'issue'           => 'documents.issue',
				'online'          => 'finance.online.prepare',
				'online_action'   => 'finance.online.prepare_action',
			);
			if ( ! isset( $commands[ $action ] ) ) {
				return new WP_Error( 'tqh_finance_form_action', __( 'Choose an available financial action.', 'torqueharbor' ) );
			}
			if ( in_array( $action, array( 'apply', 'estimate_issue' ), true ) ) {
				if ( ! is_string( $raw['estimate_choice'] ?? null ) || 1 !== preg_match( '/^([1-9][0-9]{0,17}):([1-9][0-9]{0,17})$/D', $raw['estimate_choice'], $matches ) ) {
					return new WP_Error( 'tqh_finance_proposal', __( 'Choose an actual current repair proposal.', 'torqueharbor' ) );
				}
				$payload += array(
					'estimate_revision_id' => self::tqh_number( $matches[1] ),
					'estimate_revision'    => self::tqh_number( $matches[2] ),
				);
				if ( 'estimate_issue' === $action ) {
					$payload += array(
						'corrects' => self::tqh_number( $raw['corrects'] ?? '0' ),
						'note'     => $raw['note'] ?? '',
					);
				}
			} elseif ( 'issue' === $action ) {
				$payload += array(
					'kind'     => $raw['kind'] ?? '',
					'corrects' => self::tqh_number( $raw['corrects'] ?? '0' ),
					'note'     => $raw['note'] ?? '',
				);
			} else {
				$payload['amount_minor'] = TQH_Money::tqh_from_decimal( $raw['amount'] ?? '', $account['balance']['exponent'] );
				if ( in_array( $action, array( 'payment', 'security', 'refund', 'security_refund' ), true ) ) {
					$payload += array(
						'reference' => $raw['reference'] ?? '',
						'note'      => $raw['note'] ?? '',
					);
				}
				if ( in_array( $action, array( 'payment', 'security' ), true ) ) {
					$payload['method'] = $raw['method'] ?? '';
				} elseif ( 'refund' === $action ) {
					$payload['payment_entry_id'] = self::tqh_number( $raw['payment_entry_id'] ?? null );
				} elseif ( 'retain' === $action ) {
					$payload['reason'] = $raw['reason'] ?? '';
				} elseif ( 'adjust' === $action ) {
					$payload += array(
						'reason'             => $raw['reason'] ?? '',
						'direction'          => $raw['direction'] ?? '',
						'tax_source_line_id' => $raw['tax_source_line_id'] ?? '',
					);
				} elseif ( 'online' === $action ) {
					$provider = $raw['provider'] ?? '';
					$config   = TQH_Payment_Operations::tqh_configure( $provider );
					if ( $config instanceof WP_Error ) {
						return $config;
					}
					$payload += array(
						'provider' => $provider,
						'purpose'  => $raw['purpose'] ?? '',
						'intent'   => $raw['intent'] ?? '',
					);
				} elseif ( 'online_action' === $action ) {
					$payload += array(
						'operation_id' => self::tqh_number( $raw['operation_id'] ?? null ),
						'action'       => $raw['provider_action'] ?? '',
					);
				}
			}
			$result = $plugin->tqh_commands()->tqh_execute( $commands[ $action ], $payload, $actor, $key );
			if ( ! $result instanceof WP_Error && in_array( $action, array( 'online', 'online_action' ), true ) ) {
				$return = admin_url( 'admin.php?page=torqueharbor-work-orders&tqh_account=' . $id );
				return TQH_Payment_Operations::tqh_run(
					$result['operation_id'],
					$actor,
					'online' === $action ? array(
						'return_url' => $return,
						'cancel_url' => $return,
					) : array()
				);
			}
			return $result;
		} catch ( TQH_Domain_Exception $error ) {
			return new WP_Error( 'tqh_finance_form', $error->getMessage() );
		}
	}

	/**
	 * Renders the current account list, balances, audit facts and real actions.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Actual initialized shared services.
	 */
	public static function tqh_render( TQH_Plugin $plugin ): void {
		$actor = TQH_Actor::tqh_current_user();
		if ( ! $actor->tqh_can( 'tqh_manage_payments' ) ) {
			return;
		}
		$raw            = array();
		$result         = null;
		$request_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( 'POST' === $request_method && isset( $_POST['tqh_finance'] ) ) {
			check_admin_referer( 'tqh_finance_action' );
			$raw    = filter_input( INPUT_POST, 'tqh_finance', FILTER_UNSAFE_RAW, FILTER_REQUIRE_ARRAY );
			$result = is_array( $raw ) ? self::tqh_submit( $plugin, $actor, $raw ) : new WP_Error( 'tqh_finance_form', __( 'Submit valid financial form values.', 'torqueharbor' ) );
			$raw    = is_array( $raw ) ? array_filter( $raw, 'is_string' ) : array();
		}
		$page          = filter_input(
			INPUT_GET,
			'tqh_finance_page',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 100000,
				),
			)
		);
		$page          = is_int( $page ) ? $page : 1;
		$id            = filter_input( INPUT_GET, 'tqh_account', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$id            = is_int( $id ) ? $id : 0;
		$document_page = filter_input(
			INPUT_GET,
			'tqh_documents_page',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 100000,
				),
			)
		);
		$document_page = is_int( $document_page ) ? $document_page : 1;
		$view          = $plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor, $page, $id, $document_page ): array {
				$rows  = $unit->tqh_find_records( 'financial_account', array(), 26, ( $page - 1 ) * 25 );
				$items = array();
				foreach ( array_slice( $rows, 0, 25 ) as $row ) {
					$customer = $unit->tqh_get_record( 'customer', $row['customer_id'] );
					$items[]  = array(
						'id'       => $row['id'],
						'label'    => $row['label'],
						'customer' => $customer['label'] ?? '',
						'currency' => $row['currency'],
					);
				}
				if ( 0 === $id ) {
					return array(
						'items' => $items,
						'more'  => 25 < count( $rows ),
					);
				}
				$account = TQH_Finance::tqh_access( $unit, $id, $actor, true );
				return array(
					'items'         => $items,
					'more'          => 25 < count( $rows ),
					'account'       => $account,
					'balance'       => TQH_Finance::tqh_balance_in_unit( $unit, $id ),
					'entries'       => TQH_Finance::tqh_entries( $unit, $id ),
					'operations'    => TQH_Financial_Reservations::tqh_operations( $unit, $id ),
					'estimates'     => TQH_Document_Estimates::tqh_choices_in_unit( $unit, $account ),
					'documents'     => $unit->tqh_find_documents( $id, 26, ( $document_page - 1 ) * 25 ),
					'document_page' => $document_page,
				);
			}
		);
		echo '<section class="tqh-panel"><h2>' . esc_html__( 'Payments and documents', 'torqueharbor' ) . '</h2><p>' . esc_html__( 'Use a real booking, rental or assessment account. Payments, refunds and security remain separate audited facts.', 'torqueharbor' ) . '</p>';
		if ( $result instanceof WP_Error ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
		} elseif ( null !== $result ) {
			echo '<div class="notice notice-success" role="status"><p>' . esc_html__( 'The financial action was recorded.', 'torqueharbor' ) . '</p></div>';
			self::tqh_payment_instructions( $result['payment'] ?? array() );
			$raw = array();
		}
		if ( $view instanceof WP_Error ) {
			echo '<p role="alert">' . esc_html( $view->get_error_message() ) . '</p></section>';
			return;
		}
		echo '<ul>';
		foreach ( $view['items'] as $item ) {
			echo '<li><a href="' . esc_url( add_query_arg( 'tqh_account', $item['id'] ) ) . '">' . esc_html( $item['label'] . ' — ' . $item['customer'] . ' (' . $item['currency'] . ')' ) . '</a></li>';
		}
		echo '</ul>';
		if ( array() === $view['items'] ) {
			echo '<p>' . esc_html__( 'No financial accounts have been created by the booking, rental or assessment workflows.', 'torqueharbor' ) . '</p>';
		}
		if ( 1 < $page ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'tqh_finance_page', $page - 1 ) ) . '">' . esc_html__( 'Previous accounts', 'torqueharbor' ) . '</a> ';
		}
		if ( $view['more'] ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'tqh_finance_page', $page + 1 ) ) . '">' . esc_html__( 'Next accounts', 'torqueharbor' ) . '</a>';
		}
		if ( isset( $view['account'] ) ) {
			self::tqh_account( $view, $raw );
		}
		echo '</section>';
	}

	/**
	 * Displays actual transient hosted instructions without persisting tokens.
	 *
	 * @since 1.0.0
	 * @param array $payment Actual trusted adapter result.
	 */
	private static function tqh_payment_instructions( array $payment ): void {
		if ( is_string( $payment['redirect_url'] ?? null ) && '' !== $payment['redirect_url'] ) {
			echo '<p><a class="button button-primary" rel="noopener noreferrer" href="' . esc_url( $payment['redirect_url'] ) . '">' . esc_html__( 'Continue secure payment', 'torqueharbor' ) . '</a></p>';
		}
		if ( is_string( $payment['form_fields']['token'] ?? null ) && is_string( $payment['form_action'] ?? null ) ) {
			echo '<form method="post" action="' . esc_url( $payment['form_action'] ) . '"><input type="hidden" name="token" value="' . esc_attr( $payment['form_fields']['token'] ) . '"><button class="button button-primary" type="submit">' . esc_html__( 'Continue secure payment', 'torqueharbor' ) . '</button></form>';
		}
	}

	/**
	 * Renders separate truthful balances, immutable history and fixed action forms.
	 *
	 * @since 1.0.0
	 * @param array $view Authorized consistent account view.
	 * @param array $raw Rejected submitted values, request-local only.
	 */
	private static function tqh_account( array $view, array $raw ): void {
		$account = $view['account'];
		$balance = $view['balance'];
		echo '<h3>' . esc_html( $account['label'] ) . '</h3><dl>';
		foreach ( array(
			'charges_minor'                => __( 'Charges including taxes', 'torqueharbor' ),
			'tip_minor'                    => __( 'Separate tip', 'torqueharbor' ),
			'paid_minor'                   => __( 'Paid after refunds', 'torqueharbor' ),
			'due_minor'                    => __( 'Amount due', 'torqueharbor' ),
			'credit_minor'                 => __( 'Customer credit', 'torqueharbor' ),
			'prepayment_due_minor'         => __( 'Prepayment still due', 'torqueharbor' ),
			'security_liability_minor'     => __( 'Refundable security held', 'torqueharbor' ),
			'security_authorization_minor' => __( 'Security authorized, not cash', 'torqueharbor' ),
		) as $field => $label ) {
			echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( TQH_Money::tqh_to_decimal( $balance[ $field ], $balance['exponent'] ) . ' ' . $account['currency'] ) . '</dd>';
		}
		echo '</dl><details><summary>' . esc_html__( 'Payment and adjustment history', 'torqueharbor' ) . '</summary><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Recorded (UTC)', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Action', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Amount', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		$labels = array(
			'charge'                 => __( 'Charge', 'torqueharbor' ),
			'adjustment'             => __( 'Charge adjustment', 'torqueharbor' ),
			'payment'                => __( 'Payment', 'torqueharbor' ),
			'refund'                 => __( 'Refund', 'torqueharbor' ),
			'tip'                    => __( 'Tip', 'torqueharbor' ),
			'security_cash'          => __( 'Security received', 'torqueharbor' ),
			'security_refund'        => __( 'Security returned', 'torqueharbor' ),
			'security_retained'      => __( 'Security applied to charges', 'torqueharbor' ),
			'security_authorization' => __( 'Security authorization', 'torqueharbor' ),
			'security_release'       => __( 'Authorization released', 'torqueharbor' ),
		);
		foreach ( $view['entries'] as $entry ) {
			$action_label = 'adjustment' === $entry['kind'] ? ( 'credit' === $entry['direction'] ? __( 'Charge reduction', 'torqueharbor' ) : __( 'Additional charge', 'torqueharbor' ) ) : ( $labels[ $entry['kind'] ] ?? $entry['kind'] );
			echo '<tr><td>' . esc_html( $entry['created_at'] ) . '</td><td>' . esc_html( $action_label ) . '</td><td>' . esc_html( TQH_Money::tqh_to_decimal( $entry['amount_minor'], $balance['exponent'] ) . ' ' . $account['currency'] ) . '</td></tr>';
		}
		echo '</tbody></table></details>';
		$operation_states         = array(
			'prepared'   => __( 'Ready to send', 'torqueharbor' ),
			'dispatched' => __( 'Sent; awaiting confirmation', 'torqueharbor' ),
			'pending'    => __( 'Awaiting provider confirmation', 'torqueharbor' ),
			'review'     => __( 'Needs review', 'torqueharbor' ),
			'completed'  => __( 'Confirmed', 'torqueharbor' ),
			'failed'     => __( 'Rejected', 'torqueharbor' ),
		);
		$view['operation_states'] = $operation_states;
		if ( array() !== $view['operations'] ) {
			echo '<h4>' . esc_html__( 'Online payment requests', 'torqueharbor' ) . '</h4><ul>';
			foreach ( $view['operations'] as $operation ) {
				echo '<li>' . esc_html( $operation['data']['provider'] . ' — ' . ( $operation_states[ $operation['status'] ] ?? __( 'Needs review', 'torqueharbor' ) ) . ' — ' . $operation['data']['reference'] ) . '</li>';
			}
			echo '</ul><p>' . esc_html__( 'An unconfirmed sent request remains reserved. Reconcile its existing transaction before collecting again. If no transaction is known locally, use the receiving provider account and this request reference to investigate; a valid correlated provider receipt can still settle it.', 'torqueharbor' ) . '</p>';
		}
		foreach ( array(
			'apply'           => __( 'Record approved additional repairs as charges', 'torqueharbor' ),
			'estimate_issue'  => __( 'Issue a repair proposal document', 'torqueharbor' ),
			'payment'         => __( 'Record payment received', 'torqueharbor' ),
			'refund'          => __( 'Record an outside refund', 'torqueharbor' ),
			'security'        => __( 'Record refundable security received', 'torqueharbor' ),
			'security_refund' => __( 'Record security returned', 'torqueharbor' ),
			'retain'          => __( 'Apply held security to charges', 'torqueharbor' ),
			'adjust'          => __( 'Adjust authorized charges', 'torqueharbor' ),
			'online'          => __( 'Start hosted payment', 'torqueharbor' ),
			'online_action'   => __( 'Manage existing online payment', 'torqueharbor' ),
			'issue'           => __( 'Issue a financial document', 'torqueharbor' ),
		) as $action => $label ) {
			if ( in_array( $action, array( 'apply', 'estimate_issue' ), true ) && array() === $view['estimates'] ) {
				continue;
			}
			self::tqh_form( $action, $label, $view, ( $raw['action'] ?? '' ) === $action ? $raw : array() );
		}
		self::tqh_documents( $view['documents'], $view['document_page'] );
	}

	/**
	 * Renders one fixed action with typed choices from the actual current account.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed action identifier.
	 * @param string $label Translated customer action label.
	 * @param array  $view Authorized account, ledger, operations and documents.
	 * @param array  $raw Rejected values for this form only.
	 */
	private static function tqh_form( string $action, string $label, array $view, array $raw ): void {
		$account = $view['account'];
		echo '<details' . ( array() !== $raw ? ' open' : '' ) . '><summary>' . esc_html( $label ) . '</summary><form method="post">';
		wp_nonce_field( 'tqh_finance_action' );
		foreach ( array(
			'action'     => $action,
			'account_id' => $account['id'],
			'revision'   => $raw['revision'] ?? $account['revision'],
			'key'        => $raw['key'] ?? wp_generate_uuid4(),
		) as $field => $value ) {
			echo '<input type="hidden" name="tqh_finance[' . esc_attr( $field ) . ']" value="' . esc_attr( $value ) . '">';
		}
		if ( in_array( $action, array( 'apply', 'estimate_issue' ), true ) ) {
			$choices = array();
			foreach ( $view['estimates'] as $estimate ) {
				if ( 'apply' !== $action || 'approved' === $estimate['status'] ) {
					$choices[ $estimate['id'] . ':' . $estimate['revision'] ] = $estimate['data']['issued_at'] . ' — ' . TQH_Money::tqh_to_decimal( $estimate['amount_minor'], $view['balance']['exponent'] ) . ' ' . $account['currency'];
				}
			}
			self::tqh_select( $action, 'estimate_choice', __( 'Current repair proposal', 'torqueharbor' ), $choices, $raw );
			if ( 'estimate_issue' === $action ) {
				$documents = array( 0 => __( 'Original proposal document', 'torqueharbor' ) );
				foreach ( $view['documents'] as $document ) {
					if ( 'proposed_repair' === ( $document['snapshot']['document_scope'] ?? '' ) ) {
						$documents[ $document['id'] ] = $document['number'];
					}
				}
				self::tqh_select( $action, 'corrects', __( 'Correct an issued proposal document', 'torqueharbor' ), $documents, $raw );
				self::tqh_input( $action, 'note', __( 'Note or required correction reason', 'torqueharbor' ), $raw );
				echo '<p>' . esc_html__( 'This document shows the proposed additional repair price. It creates no charge or payment demand.', 'torqueharbor' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'Only an actual approved proposal can add repair charges. Original booking or assessment charges remain separate.', 'torqueharbor' ) . '</p>';
			}
		} elseif ( 'issue' === $action ) {
			self::tqh_select(
				$action,
				'kind',
				__( 'Document', 'torqueharbor' ),
				array(
					'invoice'  => __( 'Invoice', 'torqueharbor' ),
					'contract' => __( 'Contract', 'torqueharbor' ),
				),
				$raw
			);
			$choices = array( 0 => __( 'Original document', 'torqueharbor' ) );
			foreach ( $view['documents'] as $document ) {
				$choices[ $document['id'] ] = $document['number'];
			}
			self::tqh_select( $action, 'corrects', __( 'Correct an issued document', 'torqueharbor' ), $choices, $raw );
			self::tqh_input( $action, 'note', __( 'Note or required correction reason', 'torqueharbor' ), $raw );
		} else {
			self::tqh_input( $action, 'amount', __( 'Amount', 'torqueharbor' ) . ' (' . $account['currency'] . ')', $raw );
			if ( in_array( $action, array( 'payment', 'security' ), true ) ) {
				self::tqh_select(
					$action,
					'method',
					__( 'Received through', 'torqueharbor' ),
					array(
						'cash'    => __( 'Cash', 'torqueharbor' ),
						'bank'    => __( 'Bank transfer', 'torqueharbor' ),
						'outside' => __( 'Other outside payment', 'torqueharbor' ),
					),
					$raw
				);
			}
			if ( 'refund' === $action ) {
				$choices = array();
				foreach ( $view['entries'] as $entry ) {
					if ( 'payment' === $entry['kind'] && in_array( $entry['data']['method'] ?? '', array( 'cash', 'bank', 'outside' ), true ) ) {
						$choices[ $entry['id'] ] = $entry['created_at'] . ' — ' . TQH_Money::tqh_to_decimal( $entry['amount_minor'], $view['balance']['exponent'] ) . ' ' . $account['currency'];
					}
				}
				self::tqh_select( $action, 'payment_entry_id', __( 'Original payment', 'torqueharbor' ), $choices, $raw );
			}
			if ( in_array( $action, array( 'payment', 'refund', 'security', 'security_refund' ), true ) ) {
				self::tqh_input( $action, 'reference', __( 'Receipt or bank reference', 'torqueharbor' ), $raw );
				self::tqh_input( $action, 'note', __( 'Note', 'torqueharbor' ), $raw );
			} elseif ( in_array( $action, array( 'retain', 'adjust' ), true ) ) {
				self::tqh_input( $action, 'reason', __( 'Required reason', 'torqueharbor' ), $raw );
			}
			if ( 'adjust' === $action ) {
				self::tqh_select(
					$action,
					'direction',
					__( 'Change', 'torqueharbor' ),
					array(
						'increase' => __( 'Increase charges', 'torqueharbor' ),
						'decrease' => __( 'Decrease charges', 'torqueharbor' ),
					),
					$raw
				);
				$choices = array( 'none' => __( 'No tax', 'torqueharbor' ) );
				foreach ( $account['data']['pricing']['known_charges']['lines'] as $line ) {
					$choices[ $line['id'] ] = $line['label'];
				}
				self::tqh_select( $action, 'tax_source_line_id', __( 'Use tax treatment from', 'torqueharbor' ), $choices, $raw );
				echo '<p>' . esc_html__( 'For exclusive tax, enter the price before tax. For inclusive tax, enter the price including tax. Existing quoted rates are retained.', 'torqueharbor' ) . '</p>';
			} elseif ( 'online' === $action ) {
				self::tqh_select(
					$action,
					'provider',
					__( 'Hosted payment provider', 'torqueharbor' ),
					array(
						'stripe'        => 'Stripe',
						'paypal'        => 'PayPal',
						'authorize_net' => 'Authorize.net',
					),
					$raw
				);
				self::tqh_select(
					$action,
					'purpose',
					__( 'Collect for', 'torqueharbor' ),
					array(
						'payment'  => __( 'Charges and optional tip', 'torqueharbor' ),
						'security' => __( 'Refundable security', 'torqueharbor' ),
					),
					$raw
				);
				self::tqh_select(
					$action,
					'intent',
					__( 'Payment action', 'torqueharbor' ),
					array(
						'collect'   => __( 'Collect now', 'torqueharbor' ),
						'authorize' => __( 'Authorize security only', 'torqueharbor' ),
					),
					$raw
				);
				echo '<p>' . esc_html__( 'If security authorization is unavailable or definitively rejected, choose another configured provider or use Collect now for refundable security. Use Record refundable security received only after receiving it outside this checkout. Reconcile an unconfirmed request before starting a replacement.', 'torqueharbor' ) . '</p>';
			} elseif ( 'online_action' === $action ) {
				$choices = array();
				foreach ( $view['operations'] as $operation ) {
					if ( '' !== $operation['data']['object_id'] ) {
						$choices[ $operation['id'] ] = $operation['data']['provider'] . ' — ' . $operation['data']['object_id'] . ' (' . ( $view['operation_states'][ $operation['status'] ] ?? __( 'Needs review', 'torqueharbor' ) ) . ')';
					}
				}
				self::tqh_select( $action, 'operation_id', __( 'Existing online transaction', 'torqueharbor' ), $choices, $raw );
				self::tqh_select(
					$action,
					'provider_action',
					__( 'Action', 'torqueharbor' ),
					array(
						'retrieve'  => __( 'Reconcile current status', 'torqueharbor' ),
						'authorize' => __( 'Authorize approved PayPal order', 'torqueharbor' ),
						'capture'   => __( 'Capture existing authorization', 'torqueharbor' ),
						'cancel'    => __( 'Cancel authorization', 'torqueharbor' ),
						'refund'    => __( 'Refund captured funds', 'torqueharbor' ),
					),
					$raw
				);
				echo '<p>' . esc_html__( 'Enter 0 for reconciliation or cancellation. An uncertain dispatched request remains reserved until its existing transaction is reconciled.', 'torqueharbor' ) . '</p>';
			}
		}
		echo '<p><button class="button button-primary" type="submit">' . esc_html( $label ) . '</button></p></form></details>';
	}

	/**
	 * Renders a bounded plain input preserving rejected scalar values.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed form identifier.
	 * @param string $field Fixed field identifier.
	 * @param string $label Translated label.
	 * @param array  $raw Request-local scalar values.
	 */
	private static function tqh_input( string $action, string $field, string $label, array $raw ): void {
		$value = is_string( $raw[ $field ] ?? null ) ? $raw[ $field ] : '';
		echo '<p><label for="tqh-finance-' . esc_attr( $action . '-' . $field ) . '">' . esc_html( $label ) . '</label><br><input class="regular-text" type="text" maxlength="2000" id="tqh-finance-' . esc_attr( $action . '-' . $field ) . '" name="tqh_finance[' . esc_attr( $field ) . ']" value="' . esc_attr( $value ) . '"></p>';
	}

	/**
	 * Renders actual allowlisted choices, never an arbitrary identifier editor.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed form identifier.
	 * @param string $field Fixed field identifier.
	 * @param string $label Translated label.
	 * @param array  $choices Actual authorized options.
	 * @param array  $raw Request-local scalar values.
	 */
	private static function tqh_select( string $action, string $field, string $label, array $choices, array $raw ): void {
		echo '<p><label for="tqh-finance-' . esc_attr( $action . '-' . $field ) . '">' . esc_html( $label ) . '</label><br><select id="tqh-finance-' . esc_attr( $action . '-' . $field ) . '" name="tqh_finance[' . esc_attr( $field ) . ']" required>';
		foreach ( $choices as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '" ' . selected( $raw[ $field ] ?? '', (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * Lists issued documents with real scoped individual and bulk downloads.
	 *
	 * @since 1.0.0
	 * @param array $documents Actual immutable documents for the selected account.
	 * @param int   $page Actual bounded document page.
	 */
	private static function tqh_documents( array $documents, int $page ): void {
		echo '<h3>' . esc_html__( 'Issued documents', 'torqueharbor' ) . '</h3><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="tqh_document_bulk">';
		wp_nonce_field( 'tqh_document_bulk' );
		foreach ( array_slice( $documents, 0, 25 ) as $document ) {
			echo '<p><label><input type="checkbox" name="documents[]" value="' . esc_attr( $document['id'] ) . '"> ' . esc_html( $document['number'] ) . '</label> ';
			foreach ( array(
				'pdf' => 'PDF',
				'xml' => 'XML',
			) as $format => $label ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action'      => 'tqh_document_download',
							'document_id' => $document['id'],
							'format'      => $format,
						),
						admin_url( 'admin-post.php' )
					),
					'tqh_document_download'
				);
				echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
			}
			echo '</p>';
		}
		if ( array() === $documents ) {
			echo '<p>' . esc_html__( 'No documents have been issued for this account.', 'torqueharbor' ) . '</p>';
		} else {
			echo '<p><label>' . esc_html__( 'Selected download format', 'torqueharbor' ) . ' <select name="format"><option value="pdf">PDF</option><option value="xml">XML</option></select></label> <button class="button" type="submit">' . esc_html__( 'Download selected documents', 'torqueharbor' ) . '</button></p>';
		}
		echo '</form>';
		if ( 1 < $page ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'tqh_documents_page', $page - 1 ) ) . '">' . esc_html__( 'Previous documents', 'torqueharbor' ) . '</a> ';
		}
		if ( 25 < count( $documents ) ) {
			echo '<a class="button" href="' . esc_url( add_query_arg( 'tqh_documents_page', $page + 1 ) ) . '">' . esc_html__( 'Next documents', 'torqueharbor' ) . '</a>';
		}
	}
}
