<?php
/**
 * Ownership-safe personal exports and resumable guarded erasure.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers native privacy tools and deliberately preserves financial evidence.
 *
 * @since 1.0.0
 */
final class TQH_Privacy {
	/**
	 * Initialized shared services.
	 *
	 * @var TQH_Plugin
	 */
	private $tqh_plugin;

	/**
	 * Connects commands, native adapters and post-commit cleanup without running them.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized shared services.
	 */
	public function __construct( TQH_Plugin $plugin ) {
		$this->tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( $this, 'tqh_register' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'tqh_exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'tqh_erasers' ) );
		add_action( 'tqh_lead_retention', array( $this, 'tqh_cleanup_files' ) );
		add_action( 'tqh_lead_retention', array( $this, 'tqh_retention' ) );
	}

	/**
	 * Registers fixed manager-only guarded erasure handlers.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Shared dispatcher.
	 */
	public function tqh_register( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'privacy.start', array( $this, 'tqh_start' ), array( $this, 'tqh_authorize' ) );
		$bus->tqh_register( 'privacy.step', array( $this, 'tqh_step' ), array( $this, 'tqh_authorize' ) );
		$bus->tqh_register( 'privacy.cleanup', array( $this, 'tqh_cleanup_finish' ), array( $this, 'tqh_authorize_cleanup' ) );
		$bus->tqh_register( 'privacy.retain', array( $this, 'tqh_retain' ), array( $this, 'tqh_authorize_cleanup' ) );
	}

	/**
	 * Requires actual customer-management authority and validates native request context.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed manager or native request values.
	 * @param TQH_Actor $actor Trusted current actor.
	 * @return true|WP_Error Initial authorization; guarded handlers check it again.
	 */
	public function tqh_authorize( array $payload, TQH_Actor $actor ) {
		if ( ! $actor->tqh_can( 'tqh_manage_customers' ) ) {
			return new WP_Error( 'tqh_privacy_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot manage customer privacy requests.', 'torqueharbor' ) );
		}
		if ( isset( $payload['native_request'] ) ) {
			$context = $this->tqh_request( $payload['email'] ?? '', 'remove_personal_data' );
			if ( is_wp_error( $context ) || $context['id'] !== $payload['native_request'] || ( $payload['account_id'] ?? null ) !== $context['account_id'] ) {
				return new WP_Error( 'tqh_privacy_request', TQH_Guarded_Messages::tqh_get( 'Use a confirmed WordPress privacy request for this identity.', 'torqueharbor' ) );
			}
		}
		return true;
	}

	/**
	 * Starts an explicit customer erasure or advances one native request batch.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Exact customer id/revision, or confirmed native request context.
	 * @param TQH_Actor        $actor Trusted manager.
	 * @return array Non-personal job progress; no historical profile values enter the receipt.
	 */
	public function tqh_start( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_customers' ) );
		if ( isset( $payload['native_request'] ) ) {
			return $this->tqh_native_batch( $unit, $payload, $actor );
		}
		TQH_Data::tqh_require( array() === array_diff( array_keys( $payload ), array( 'id', 'revision' ) ) && isset( $payload['id'], $payload['revision'] ) && is_int( $payload['id'] ) && 0 < $payload['id'] );
		$customer = $unit->tqh_get_record( 'customer', $payload['id'] );
		TQH_Data::tqh_require( null !== $customer );
		$jobs = $unit->tqh_find_records(
			'privacy_erasure',
			array(
				'customer_id' => $customer['id'],
				'status'      => 'active',
			),
			1
		);
		if ( array() !== $jobs ) {
			return $this->tqh_progress( $jobs[0] );
		}
		TQH_Customers::tqh_revision( $payload, $customer );
		$job                       = $unit->tqh_save_record(
			'privacy_erasure',
			array(
				'customer_id' => $customer['id'],
				'owner_id'    => $actor->tqh_user_id(),
				'status'      => 'active',
				'data'        => array(
					'stage'    => 'receipts',
					'cursor'   => 0,
					'bounds'   => $unit->tqh_privacy_bounds(),
					'redacted' => 0,
					'retained' => 0,
					'files'    => 0,
				),
			)
		);
		$data                      = $customer['data'];
		$data['privacy_job']       = $job['id'];
		$data['consent_marketing'] = false;
		$unit->tqh_save_record(
			'customer',
			array(
				'id'       => $customer['id'],
				'status'   => 'erasure_pending',
				'archived' => 1,
				'data'     => $data,
			),
			$customer['revision']
		);
		return $this->tqh_progress( $job );
	}

	/**
	 * Advances at most one hundred historical rows under the permanent guard.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Job id and current revision.
	 * @param TQH_Actor        $actor Trusted manager.
	 * @return array Job progress with truthful retained-data counts.
	 */
	public function tqh_step( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $actor->tqh_can( 'tqh_manage_customers' ) && array() === array_diff( array_keys( $payload ), array( 'id', 'revision' ) ) && isset( $payload['id'], $payload['revision'] ) && is_int( $payload['id'] ) && 0 < $payload['id'] );
		$job = $unit->tqh_get_record( 'privacy_erasure', $payload['id'] );
		TQH_Data::tqh_require( null !== $job );
		TQH_Customers::tqh_revision( $payload, $job );
		if ( 'completed' === $job['status'] ) {
			return $this->tqh_progress( $job );
		}
		$customer = $unit->tqh_get_record( 'customer', $job['customer_id'] );
		TQH_Data::tqh_require( null !== $customer && 'erasure_pending' === $customer['status'] && ( $customer['data']['privacy_job'] ?? null ) === $job['id'] );
		$data = $job['data'];
		if ( in_array( $data['stage'], array( 'receipts', 'outbox' ), true ) ) {
			$batch             = 'receipts' === $data['stage'] ? $unit->tqh_privacy_receipts( $customer['id'], $data['cursor'], $data['bounds']['receipts'] ) : $unit->tqh_privacy_outbox( $customer['id'], $data['cursor'], $data['bounds']['outbox'] );
			$data['cursor']    = $batch['cursor'];
			$data['redacted'] += $batch['redacted'];
			$data['retained'] += $batch['retained'] ?? 0;
			if ( $batch['done'] ) {
				$data['stage']  = 'receipts' === $data['stage'] ? 'outbox' : 'records';
				$data['cursor'] = 0;
			}
		} elseif ( 'records' === $data['stage'] ) {
			$rows = $unit->tqh_privacy_rows( 'records', $data['cursor'], 100, $data['bounds']['records'] );
			foreach ( $rows as $row ) {
				$data['cursor'] = $row['id'];
				if ( 'coupon' === $row['type'] && $row['customer_id'] !== $customer['id'] ) {
					$data['redacted'] += $this->tqh_remove_recipient( $unit, $row, $customer['id'] ) ? 1 : 0;
				}
				if ( $row['customer_id'] !== $customer['id'] ) {
					continue;
				}
				if ( 'marketing_contact' === $row['type'] && ! $this->tqh_marketing_removal( $unit, $row ) ) {
					++$data['retained'];
					continue;
				}
				if ( 'marketing_attempt' === $row['type'] && in_array( $row['status'], array( 'sending', 'uncertain' ), true ) ) {
					++$data['retained'];
					continue;
				}
				$financial   = $this->tqh_has_financial( $unit, $row );
				$disposition = TQH_Privacy_Policy::tqh_disposition( $row, $financial );
				if ( in_array( $row['type'], array( 'marketing_contact', 'marketing_attempt' ), true ) && ! $financial ) {
					$disposition = 'erase';
				}
				if ( 'minimize' === $disposition ) {
					$unit->tqh_save_record( $row['type'], TQH_Privacy_Policy::tqh_retained_values( $row ), $row['revision'] );
					++$data['redacted'];
					++$data['retained'];
					continue;
				}
				if ( 'retain' === $disposition ) {
					++$data['retained'];
					continue;
				}
				if ( 'skip' === $disposition ) {
					continue;
				}
				if ( 'file' === $disposition && isset( $row['data']['storage_id'] ) ) {
					$unit->tqh_save_record(
						'privacy_file_cleanup',
						array(
							'customer_id' => $customer['id'],
							'parent_id'   => $row['id'],
							'code'        => $row['data']['storage_id'],
							'status'      => 'pending',
							'data'        => array(),
						)
					);
					++$data['files'];
				}
				$unit->tqh_save_record(
					$row['type'],
					array(
						'id'          => $row['id'],
						'owner_id'    => 0,
						'customer_id' => 0,
						'label'       => TQH_Guarded_Messages::tqh_get( 'Anonymized record', 'torqueharbor' ),
						'code'        => 'vehicle_reading' === $row['type'] ? $row['code'] : '',
						'status'      => 'erased',
						'archived'    => 1,
						'data'        => TQH_Privacy_Policy::tqh_anonymized_data( $row ),
					),
					$row['revision']
				);
				++$data['redacted'];
			}
			if ( 100 > count( $rows ) || $data['cursor'] >= $data['bounds']['records'] ) {
				$data['stage'] = 'final';
			}
		} else {
			TQH_Data::tqh_require( 'final' === $data['stage'] );
			$financial         = array() !== $unit->tqh_find_ledger( $customer['id'], 1 ) || array() !== $unit->tqh_find_documents( $customer['id'], 1 );
			$data['retained'] += $financial ? 1 : 0;
			$unit->tqh_save_record(
				'customer',
				array(
					'id'       => $customer['id'],
					'owner_id' => 0 < $data['retained'] ? $customer['owner_id'] : 0,
					'label'    => TQH_Guarded_Messages::tqh_get( 'Anonymized customer', 'torqueharbor' ),
					'code'     => '',
					'status'   => 'redacted',
					'archived' => 1,
					'data'     => array(
						'privacy_redacted' => true,
						'privacy_job'      => $job['id'],
					),
				),
				$customer['revision']
			);
			++$data['redacted'];
			$data['stage'] = 'completed';
		}
		$saved = $unit->tqh_save_record(
			'privacy_erasure',
			array(
				'id'     => $job['id'],
				'status' => 'completed' === $data['stage'] ? 'completed' : 'active',
				'data'   => $data,
			),
			$job['revision']
		);
		return $this->tqh_progress( $saved );
	}

	/**
	 * Removes one erased customer from a shared coupon without broadening its recipients.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $row Actual shared coupon.
	 * @param int              $customer_id Actual erased subject.
	 */
	private function tqh_remove_recipient( TQH_Unit_Of_Work $unit, array $row, int $customer_id ): bool {
		$data = $row['data'];
		if ( ! is_array( $data['customer_ids'] ?? null ) || ! in_array( $customer_id, $data['customer_ids'], true ) ) {
			return false;
		}
		$data['customer_ids'] = array_values( array_diff( $data['customer_ids'], array( $customer_id ) ) );
		$values               = array(
			'id'   => $row['id'],
			'data' => $data,
		);
		if ( array() === $data['customer_ids'] ) {
			$values['data']['active'] = false;
			$values['status']         = 'inactive';
		}
		$unit->tqh_save_record( 'coupon', $values, $row['revision'] );
		return true;
	}

	/**
	 * Preserves actual financial producers even when their ledger is indexed by account.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $row Actual subject-linked record.
	 * @return bool Whether immutable facts or a reciprocal financial account require retention.
	 */
	private function tqh_has_financial( TQH_Unit_Of_Work $unit, array $row ): bool {
		if ( $unit->tqh_find_ledger( $row['id'], 1 ) || $unit->tqh_find_documents( $row['id'], 1 ) ) {
			return true;
		}
		if ( in_array( $row['type'], array( 'booking', 'rental', 'assessment_request', 'package_purchase' ), true ) ) {
			foreach ( $unit->tqh_find_records(
				'financial_account',
				array(
					'parent_id'   => $row['id'],
					'customer_id' => $row['customer_id'],
				),
				2
			) as $account ) {
				if ( ( $account['data']['target_type'] ?? null ) === $row['type'] ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Queues exact consent removal or permits cleanup after confirmed provider removal.
	 *
	 * No provider request occurs here. Correlation remains until accepted removal and
	 * the absence of a sending or uncertain transmission have both been established.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $row Actual contact linked to the erased subject.
	 * @return bool Whether this contact can now be locally anonymized.
	 */
	private function tqh_marketing_removal( TQH_Unit_Of_Work $unit, array $row ): bool {
		if ( 'removed' === $row['status'] && ! isset( $row['data']['flight_nonce'] ) && ! isset( $row['data']['flight_until'] ) ) {
			foreach ( array( 'sending', 'uncertain' ) as $status ) {
				if ( $unit->tqh_find_records(
					'marketing_attempt',
					array(
						'parent_id' => $row['id'],
						'status'    => $status,
					),
					1
				) ) {
					return false;
				}
			}
			return true;
		}
		if ( 'remove' !== ( $row['data']['desired'] ?? '' ) || ! in_array( $row['status'], array( 'remove', 'removed' ), true ) ) {
			$data            = $row['data'];
			$data['desired'] = 'remove';
			unset( $data['email'] );
			$row = $unit->tqh_save_record(
				'marketing_contact',
				array(
					'id'     => $row['id'],
					'status' => 'remove',
					'data'   => $data,
				),
				$row['revision']
			);
			$unit->tqh_enqueue(
				'marketing.mailchimp',
				array(
					'customer_id' => $row['customer_id'],
					'contact_id'  => $row['id'],
				),
				'mailchimp:' . $row['id'] . ':' . $row['revision']
			);
		}
		return false;
	}

	/**
	 * Projects job identity and counts without copying personal source records.
	 *
	 * @since 1.0.0
	 * @param array $job Current erasure job.
	 * @return array Manager-visible progress and retained-data indication.
	 */
	private function tqh_progress( array $job ) {
		return array(
			'id'       => $job['id'],
			'revision' => $job['revision'],
			'stage'    => $job['data']['stage'],
			'redacted' => $job['data']['redacted'],
			'retained' => $job['data']['retained'],
			'files'    => $job['data']['files'],
			'done'     => 'completed' === $job['status'],
		);
	}

	/**
	 * Registers the bounded native WordPress personal-data exporter.
	 *
	 * @since 1.0.0
	 * @param array $exporters Existing native exporters.
	 * @return array Exporters including TorqueHarbor.
	 */
	public function tqh_exporters( array $exporters ) {
		$exporters['tqh-customers'] = array(
			'exporter_friendly_name' => TQH_Guarded_Messages::tqh_get( 'TorqueHarbor customer records', 'torqueharbor' ),
			'callback'               => array( $this, 'tqh_native_export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the resumable native WordPress personal-data eraser.
	 *
	 * @since 1.0.0
	 * @param array $erasers Existing native erasers.
	 * @return array Erasers including TorqueHarbor.
	 */
	public function tqh_erasers( array $erasers ) {
		$erasers['tqh-customers'] = array(
			'eraser_friendly_name' => TQH_Guarded_Messages::tqh_get( 'TorqueHarbor customer records', 'torqueharbor' ),
			'callback'             => array( $this, 'tqh_native_erase' ),
		);
		return $erasers;
	}

	/**
	 * Resolves a confirmed native request and its actual owner account outside a transaction.
	 *
	 * @since 1.0.0
	 * @param string $email Native request email.
	 * @param string $action Fixed export_personal_data or remove_personal_data action.
	 * @return array|WP_Error Confirmed request and actual account identity, or a safe refusal.
	 */
	private function tqh_request( $email, $action ) {
		$capability = 'export_personal_data' === $action ? 'export_others_personal_data' : 'erase_others_personal_data';
		if ( ! is_string( $email ) || ! is_email( $email ) || ! current_user_can( $capability ) || ! current_user_can( 'tqh_manage_customers' ) ) {
			return new WP_Error( 'tqh_privacy_forbidden', TQH_Guarded_Messages::tqh_get( 'Use the authorized WordPress privacy tools for this request.', 'torqueharbor' ) );
		}
		$ids     = get_posts(
			array(
				'post_type'      => 'user_request',
				'post_status'    => array( 'request-confirmed', 'request-completed' ),
				'name'           => $action,
				'title'          => $email,
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
			)
		);
		$request = array() !== $ids ? wp_get_user_request( $ids[0] ) : false;
		if ( ! $request || $action !== $request->action_name || 0 !== strcasecmp( $request->email, $email ) || ! in_array( $request->status, array( 'request-confirmed', 'request-completed' ), true ) ) {
			return new WP_Error( 'tqh_privacy_request', TQH_Guarded_Messages::tqh_get( 'Confirm the exact WordPress privacy request before continuing.', 'torqueharbor' ) );
		}
		$account = get_user_by( 'email', $email );
		return array(
			'id'         => (int) $request->ID,
			'account_id' => $account ? (int) $account->ID : 0,
		);
	}

	/**
	 * Exports only currently owned or unchanged verified records from one bounded page.
	 *
	 * @since 1.0.0
	 * @param string $email Confirmed native request email.
	 * @param int    $page Optional. One-based native page. Default 1.
	 * @return array|WP_Error Native data/done response or a safe authorization/database error.
	 */
	public function tqh_native_export( $email, $page = 1 ) {
		$context = $this->tqh_request( $email, 'export_personal_data' );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		return $this->tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $email, $page, $context ) {
				TQH_Data::tqh_require( is_int( $page ) && 0 < $page );
				$items = array();
				$done  = true;
				foreach ( array( 'records', 'ledger', 'documents', 'outbox', 'receipts' ) as $table ) {
					$rows = $unit->tqh_privacy_page( $table, $page );
					$done = $done && 100 > count( $rows );
					foreach ( $rows as $row ) {
						if ( 'records' === $table && in_array( $row['type'], array( 'privacy_erasure', 'privacy_file_cleanup', 'privacy_native_request' ), true ) ) {
							continue;
						}
						$subjects = 'receipts' === $table ? TQH_Command_Bus::tqh_receipt_subjects( $row['result'] ) : null;
						$subjects = null === $subjects ? $unit->tqh_privacy_subjects( $row ) : $subjects;
						$owned    = array();
						foreach ( $subjects as $subject ) {
							$customer = $unit->tqh_get_record( 'customer', $subject );
							if ( null !== $customer && TQH_Privacy_Policy::tqh_matches( $customer, $email, $context['account_id'] ) ) {
								$owned[] = $subject;
							}
						}
						// Mixed-customer batch receipts must not disclose other customers' answers.
						$owned_unconverted_lead = 'records' === $table && 'lead' === $row['type'] && 0 === $row['customer_id'] && 0 < $context['account_id'] && $context['account_id'] === $row['owner_id'];
						$owned_account_record   = 'records' === $table && TQH_Privacy_Policy::tqh_account_owned( $row, $context['account_id'] );
						if ( ! $owned_unconverted_lead && ! $owned_account_record && ( array() === $owned || count( $owned ) !== count( $subjects ) ) ) {
							continue;
						}
						$items[] = array(
							'group_id'    => 'torqueharbor',
							'group_label' => TQH_Guarded_Messages::tqh_get( 'TorqueHarbor customer records', 'torqueharbor' ),
							'item_id'     => 'tqh-' . $table . '-' . $row['id'],
							'data'        => array(
								array(
									'name'  => TQH_Guarded_Messages::tqh_get( 'Record data', 'torqueharbor' ),
									'value' => TQH_Data::tqh_json( TQH_Privacy_Policy::tqh_export_values( $row ) ),
								),
							),
						);
					}
				}
				return array(
					'data' => $items,
					'done' => $done,
				);
			}
		);
	}

	/**
	 * Advances a confirmed native erasure while preserving exact same-page retry identity.
	 *
	 * @since 1.0.0
	 * @param string $email Confirmed native request email.
	 * @param int    $page Optional. One-based native page. Default 1.
	 * @return array|WP_Error Native erasure progress or a safe refusal.
	 */
	public function tqh_native_erase( $email, $page = 1 ) {
		$context = $this->tqh_request( $email, 'remove_personal_data' );
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		if ( ! is_int( $page ) || 0 >= $page ) {
			return new WP_Error( 'tqh_privacy_page', TQH_Guarded_Messages::tqh_get( 'Choose a valid privacy request page.', 'torqueharbor' ) );
		}
		$result = $this->tqh_plugin->tqh_commands()->tqh_execute(
			'privacy.start',
			array(
				'native_request' => $context['id'],
				'email'          => $email,
				'account_id'     => $context['account_id'],
				'page'           => $page,
			),
			TQH_Actor::tqh_current_user(),
			'privacy-native-' . $context['id'] . '-' . $page
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$cleanup  = $this->tqh_cleanup_files();
		$messages = 0 < $result['retained'] ? array( TQH_Guarded_Messages::tqh_get( 'Financial evidence, agreements, unfinished operations, ownership-linked unconverted leads under their 30-day retention policy, or uncertain deliveries remain for authorized review. Existing account links needed to retrieve retained evidence may remain. This tool does not establish legal compliance.', 'torqueharbor' ) ) : array();
		if ( 0 < $cleanup['pending'] ) {
			$messages[] = TQH_Guarded_Messages::tqh_get( 'Some protected ciphertext cleanup remains unconfirmed. Authorized storage cleanup must finish before those files can be considered removed.', 'torqueharbor' );
		}
		return array(
			'items_removed'  => 0 < $result['redacted'],
			'items_retained' => 0 < $result['retained'] || 0 < $cleanup['pending'],
			'messages'       => $messages,
			'done'           => $result['done'],
		);
	}

	/**
	 * Keeps a native request cursor durable across WordPress callback pages.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Pre-authorized native identity and page.
	 * @param TQH_Actor        $actor Trusted manager.
	 * @return array Bounded progress without entered email or profile details.
	 */
	private function tqh_native_batch( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( array() === array_diff( array_keys( $payload ), array( 'native_request', 'email', 'account_id', 'page' ) ) && is_int( $payload['native_request'] ) && 0 < $payload['native_request'] && is_string( $payload['email'] ) && is_int( $payload['account_id'] ) && 0 <= $payload['account_id'] && is_int( $payload['page'] ) && 0 < $payload['page'] );
		$code     = 'request-' . $payload['native_request'];
		$requests = $unit->tqh_find_records( 'privacy_native_request', array( 'code' => $code ), 1 );
		$request  = array() === $requests ? $unit->tqh_save_record(
			'privacy_native_request',
			array(
				'code'   => $code,
				'status' => 'active',
				'data'   => array(
					'cursor'          => 0,
					'job'             => 0,
					'redacted'        => 0,
					'retained'        => 0,
					'through'         => $unit->tqh_privacy_bounds()['records'],
					'account_cursor'  => 0,
					'account_through' => $unit->tqh_privacy_bounds()['receipts'],
					'account_done'    => false,
				),
			)
		) : $requests[0];
		$data     = $request['data'];
		$done     = 'completed' === $request['status'];
		if ( ! $done && 0 < $payload['account_id'] && ! ( $data['account_done'] ?? false ) ) {
			$data['account_through'] = $data['account_through'] ?? $unit->tqh_privacy_bounds()['receipts'];
			$batch                   = $unit->tqh_privacy_account_receipts( $payload['account_id'], $data['account_cursor'] ?? 0, $data['account_through'] );
			$data['account_cursor']  = $batch['cursor'];
			$data['account_done']    = $batch['done'];
			$data['redacted']       += $batch['redacted'];
		} elseif ( ! $done && 0 < $data['job'] ) {
			$job = $unit->tqh_get_record( 'privacy_erasure', $data['job'] );
			TQH_Data::tqh_require( null !== $job );
			$progress = $this->tqh_step(
				$unit,
				array(
					'id'       => $job['id'],
					'revision' => $job['revision'],
				),
				$actor
			);
			if ( $progress['done'] ) {
				$data['redacted'] += $progress['redacted'];
				$data['retained'] += $progress['retained'];
				$data['job']       = 0;
			}
		} elseif ( ! $done ) {
			$rows = $unit->tqh_privacy_rows( 'records', $data['cursor'], 100, $data['through'] );
			foreach ( $rows as $row ) {
				$data['cursor'] = $row['id'];
				if ( TQH_Privacy_Policy::tqh_account_owned( $row, $payload['account_id'] ) ) {
					if ( 'access_permission' === $row['type'] ) {
						++$data['retained'];
					} else {
						$unit->tqh_save_record(
							$row['type'],
							array(
								'id'       => $row['id'],
								'owner_id' => 0,
								'code'     => '',
								'label'    => TQH_Guarded_Messages::tqh_get( 'Anonymized account record', 'torqueharbor' ),
								'status'   => 'erased',
								'archived' => 1,
								'data'     => array( 'privacy_redacted' => true ),
							),
							$row['revision']
						);
						++$data['redacted'];
					}
					continue;
				}
				if ( 'lead' === $row['type'] && 0 === $row['customer_id'] && 'anonymized' !== $row['status'] && 0 < $payload['account_id'] && $row['owner_id'] === $payload['account_id'] ) {
					++$data['retained'];
					continue;
				}
				if ( 'customer' !== $row['type'] || 'redacted' === $row['status'] || ! TQH_Privacy_Policy::tqh_matches( $row, $payload['email'], $payload['account_id'] ) ) {
					continue;
				}
				$progress    = $this->tqh_start(
					$unit,
					array(
						'id'       => $row['id'],
						'revision' => $row['revision'],
					),
					$actor
				);
				$data['job'] = $progress['id'];
				break;
			}
			$done = 0 === $data['job'] && ( 100 > count( $rows ) || $data['cursor'] >= $data['through'] );
		}
		$unit->tqh_save_record(
			'privacy_native_request',
			array(
				'id'     => $request['id'],
				'status' => $done ? 'completed' : 'active',
				'data'   => $data,
			),
			$request['revision']
		);
		return array(
			'redacted' => $data['redacted'],
			'retained' => $data['retained'],
			'done'     => $done,
		);
	}

	/**
	 * Exports a bounded page for an actual owner or verified scoped form caller.
	 *
	 * The enclosing route must establish its actor and CSRF/token contract. This
	 * helper never accepts a client-selected internal-access flag or email proof.
	 *
	 * @since 1.0.0
	 * @param int       $customer_id Explicit current customer identity.
	 * @param TQH_Actor $actor Trusted caller identity.
	 * @param int       $page Optional. One-based page. Default 1.
	 * @return array|WP_Error Safe exported records or a non-disclosing refusal.
	 */
	public function tqh_export_owned( $customer_id, TQH_Actor $actor, $page = 1 ) {
		return $this->tqh_plugin->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $customer_id, $actor, $page ) {
				$customer = $unit->tqh_get_record( 'customer', $customer_id );
				$context  = $actor->tqh_context();
				$owner    = null !== $customer && 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'];
				$form     = null !== $customer && 0 === $customer['owner_id'] && 'public' === $actor->tqh_kind() && isset( $context['fingerprint'], $customer['data']['intake_fingerprint'], $customer['data']['email'] ) && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] ) && TQH_Privacy_Policy::tqh_matches( $customer, $customer['data']['email'], 0 );
				if ( null === $customer || ( ! $actor->tqh_can( 'tqh_manage_customers' ) && ( 1 === $customer['archived'] || ( ! $owner && ! $form ) ) ) ) {
					TQH_Domain_Exception::tqh_raise( 'tqh_privacy_forbidden', TQH_Guarded_Messages::tqh_get( 'This customer export is unavailable.', 'torqueharbor' ) );
				}
				$items = array();
				$done  = true;
				foreach ( array( 'records', 'ledger', 'documents', 'outbox', 'receipts' ) as $table ) {
					$rows = $unit->tqh_privacy_page( $table, $page );
					$done = $done && 100 > count( $rows );
					foreach ( $rows as $row ) {
						if ( 'records' === $table && in_array( $row['type'], array( 'privacy_erasure', 'privacy_file_cleanup', 'privacy_native_request' ), true ) ) {
							continue;
						}
						$subjects = 'receipts' === $table ? TQH_Command_Bus::tqh_receipt_subjects( $row['result'] ) : null;
						$subjects = null === $subjects ? $unit->tqh_privacy_subjects( $row ) : $subjects;
						if ( array( $customer_id ) === $subjects ) {
							$items[] = array(
								'kind' => $table,
								'id'   => $row['id'],
								'data' => TQH_Privacy_Policy::tqh_export_values( $row ),
							);
						}
					}
				}
				return array(
					'items' => $items,
					'done'  => $done,
				);
			}
		);
	}

	/**
	 * Allows managers or the exact scheduled cleanup purpose, without client flags.
	 *
	 * @since 1.0.0
	 * @param array     $payload Typed cleanup/retention request.
	 * @param TQH_Actor $actor Trusted current or system actor.
	 * @return true|WP_Error Initial authorization result.
	 */
	public function tqh_authorize_cleanup( array $payload, TQH_Actor $actor ) {
		return $this->tqh_can_cleanup( $actor ) ? true : new WP_Error( 'tqh_privacy_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot run privacy cleanup.', 'torqueharbor' ) );
	}

	/**
	 * Repeats cleanup authority using only captured actor facts inside a unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual captured actor.
	 * @return bool Whether the exact cleanup purpose or manager authority is present.
	 */
	private function tqh_can_cleanup( TQH_Actor $actor ): bool {
		return $actor->tqh_can( 'tqh_manage_customers' ) || ( 'system' === $actor->tqh_kind() && 'privacy_cleanup' === ( $actor->tqh_context()['purpose'] ?? null ) );
	}

	/**
	 * Confirms one physically deleted ciphertext locator after commit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Cleanup record id, revision and exact locator.
	 * @param TQH_Actor        $actor Trusted cleanup actor.
	 * @return array Non-personal completion marker.
	 */
	public function tqh_cleanup_finish( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_can_cleanup( $actor ) && isset( $payload['id'], $payload['revision'], $payload['locator'] ) && array() === array_diff( array_keys( $payload ), array( 'id', 'revision', 'locator' ) ) );
		$record = $unit->tqh_get_record( 'privacy_file_cleanup', $payload['id'] );
		TQH_Data::tqh_require( null !== $record && hash_equals( $record['code'], $payload['locator'] ) );
		TQH_Customers::tqh_revision( $payload, $record );
		$unit->tqh_save_record(
			'privacy_file_cleanup',
			array(
				'id'     => $record['id'],
				'code'   => '',
				'status' => 'completed',
				'data'   => array(),
			),
			$record['revision']
		);
		return array(
			'id'      => $record['id'],
			'deleted' => true,
		);
	}

	/**
	 * Deletes at most twenty committed, unreferenced ciphertext files outside a transaction.
	 *
	 * Failed cleanup remains pending and visible; absent bytes are a successful retry.
	 *
	 * @since 1.0.0
	 * @return array Deleted and pending cleanup counts for this batch.
	 */
	public function tqh_cleanup_files() {
		$rows = $this->tqh_plugin->tqh_records()->tqh_find_records( 'privacy_file_cleanup', array( 'status' => 'pending' ), 20 );
		if ( is_wp_error( $rows ) ) {
			return array(
				'deleted' => 0,
				'pending' => 1,
			);
		}
		$uploads = wp_upload_dir( null, false );
		$deleted = 0;
		foreach ( $rows as $row ) {
			if ( ! empty( $uploads['error'] ) || ! isset( $uploads['basedir'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $row['code'] ) ) {
				continue;
			}
			$check = $this->tqh_plugin->tqh_records()->tqh_snapshot(
				static function ( TQH_Unit_Of_Work $unit ) use ( $row ) {
					$job  = $unit->tqh_get_record( 'privacy_file_cleanup', $row['id'] );
					$file = $unit->tqh_get_record( 'private_file', $row['parent_id'] );
					return array( 'safe' => null !== $job && 'pending' === $job['status'] && $row['revision'] === $job['revision'] && $row['code'] === $job['code'] && null !== $file && 'erased' === $file['status'] && 1 === $file['archived'] && ! $unit->tqh_privacy_storage_referenced( $row['code'] ) );
				}
			);
			if ( is_wp_error( $check ) || ! $check['safe'] ) {
				continue;
			}
			$base      = realpath( $uploads['basedir'] );
			$directory = realpath( $uploads['basedir'] . '/torqueharbor-evidence' );
			if ( false === $base || ! is_readable( $base ) || ( false === $directory && ( file_exists( $uploads['basedir'] . '/torqueharbor-evidence' ) || is_link( $uploads['basedir'] . '/torqueharbor-evidence' ) ) ) ) {
				continue;
			}
			if ( false !== $directory && ( false === $base || wp_normalize_path( dirname( $directory ) ) !== wp_normalize_path( $base ) ) ) {
				continue;
			}
			$path = false === $directory ? null : $directory . '/' . $row['code'] . '.tqh';
			if ( null !== $path && is_link( $path ) ) {
				continue;
			}
			if ( null !== $path && file_exists( $path ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
				$filesystem = new WP_Filesystem_Direct( null );
				if ( ! $filesystem->delete( $path, false, 'f' ) ) {
					continue;
				}
			}
			$result   = $this->tqh_plugin->tqh_commands()->tqh_execute(
				'privacy.cleanup',
				array(
					'id'       => $row['id'],
					'revision' => $row['revision'],
					'locator'  => $row['code'],
				),
				TQH_Actor::tqh_system( 'privacy_cleanup' ),
				'privacy-file-' . $row['id']
			);
			$deleted += is_wp_error( $result ) ? 0 : 1;
		}
		return array(
			'deleted' => $deleted,
			'pending' => count( $rows ) - $deleted,
		);
	}

	/**
	 * Runs one bounded historical-copy retention batch through the normal command bus.
	 *
	 * @since 1.0.0
	 */
	public function tqh_retention() {
		$result = $this->tqh_plugin->tqh_commands()->tqh_execute( 'privacy.retain', array(), TQH_Actor::tqh_system( 'privacy_cleanup' ), wp_generate_uuid4() );
		if ( ! is_wp_error( $result ) && $result['has_more'] && ! wp_next_scheduled( 'tqh_lead_retention', array( 'continuation' ) ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'tqh_lead_retention', array( 'continuation' ) );
		}
	}

	/**
	 * Retires old response copies using a durable finite cursor and terminal outbox policy.
	 *
	 * Existing lead retention anonymizes unconverted leads after thirty days and
	 * stores no raw visitor IP. This companion removes their historical copies.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Empty internal retention request.
	 * @param TQH_Actor        $actor Trusted manager or cleanup actor.
	 * @return array Counts and continuation indication; no personal response copies.
	 */
	public function tqh_retain( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( array() === $payload && $this->tqh_can_cleanup( $actor ) );
		$rows           = $unit->tqh_find_records( 'privacy_retention', array( 'code' => 'historical-copies' ), 1 );
		$record         = array() === $rows ? null : $rows[0];
		$data           = null !== $record && 'active' === $record['status'] ? $record['data'] : array(
			'cursor'  => 0,
			'through' => $unit->tqh_privacy_bounds()['receipts'],
			'before'  => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ),
		);
		$batch          = $unit->tqh_privacy_retire_receipts( $data['before'], $data['cursor'], $data['through'] );
		$data['cursor'] = $batch['cursor'];
		$values         = array(
			'code'   => 'historical-copies',
			'status' => $batch['done'] ? 'completed' : 'active',
			'data'   => $data,
		);
		if ( null !== $record ) {
			$values['id'] = $record['id'];
		}
		$unit->tqh_save_record( 'privacy_retention', $values, null === $record ? null : $record['revision'] );
		$outbox = $unit->tqh_retire_outbox( $data['before'] );
		return array(
			'retired_receipts' => $batch['retired'],
			'retired_outbox'   => $outbox['retired'],
			'has_more'         => ! $batch['done'] || $outbox['has_more'],
		);
	}
}
