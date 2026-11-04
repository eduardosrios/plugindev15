<?php
/**
 * Strict read facade and guarded outbox persistence service.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Provides bounded reads without exposing the dedicated raw connection.
 *
 * @since 1.0.0
 */
final class TQH_Records {
	/**
	 * Guarded command service.
	 *
	 * @var TQH_Command_Bus
	 */
	private $tqh_bus;
	/**
	 * Dedicated internal read connection factory.
	 *
	 * @var callable
	 */
	private $tqh_factory;

	/**
	 * Registers internal outbox persistence commands.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Command_Bus $bus Shared command bus.
	 * @param callable|null   $connection_factory Optional. Trusted internal read connection factory. Default null uses TQH_Connection.
	 */
	public function __construct( TQH_Command_Bus $bus, $connection_factory = null ) {
		$this->tqh_bus     = $bus;
		$this->tqh_factory = $connection_factory ?? static function () {
			return new TQH_Connection();
		};
		TQH_Data::tqh_require( is_callable( $this->tqh_factory ) );
		$bus->tqh_register( 'outbox.claim', array( $this, 'tqh_handle_claim' ), array( $this, 'tqh_authorize_worker' ) );
		$bus->tqh_register( 'outbox.finish', array( $this, 'tqh_handle_finish' ), array( $this, 'tqh_authorize_worker' ) );
		$bus->tqh_register( 'outbox.retry', array( $this, 'tqh_handle_retry' ), array( $this, 'tqh_authorize_retry' ) );
		$bus->tqh_register( 'outbox.retire', array( $this, 'tqh_handle_retire' ), array( $this, 'tqh_authorize_retire' ) );
	}

	/**
	 * Performs a strict bounded read and always discards its connection.
	 *
	 * @since 1.0.0
	 *
	 * @param string $method Internal allowlisted unit read method.
	 * @param array  $arguments Method arguments.
	 * @param bool   $snapshot Optional. Whether count/page require one snapshot. Default false.
	 * @return mixed|WP_Error Typed result or safe database failure.
	 */
	private function tqh_read( $method, $arguments, $snapshot = false ) {
		$connection = null;
		$unit       = null;
		try {
			$connection = call_user_func( $this->tqh_factory );
			TQH_Data::tqh_require( $connection instanceof TQH_Connection );
			if ( $snapshot ) {
				$connection->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
				$connection->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' );
			}
			$unit = new TQH_Unit_Of_Work( $connection );
			return call_user_func_array( array( $unit, $method ), $arguments );
		} catch ( TQH_Domain_Exception $error ) {
			$this->tqh_release( $unit, $connection, $snapshot );
			return $error->tqh_error();
		} catch ( Throwable $error ) {
			$this->tqh_release( $unit, $connection, $snapshot );
			return new WP_Error( 'tqh_read_failed', TQH_Guarded_Messages::tqh_get( 'The requested records could not be read safely.', 'torqueharbor' ) );
		} finally {
			if ( $unit instanceof TQH_Unit_Of_Work ) {
				$unit->tqh_close();
			}
			if ( $connection instanceof TQH_Connection ) {
				if ( $snapshot ) {
					$connection->tqh_abort();
				} else {
					$connection->tqh_close();
				}
			}
		}
	}

	/**
	 * Reads an individual domain record; callers enforce ownership.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param int    $id Record identifier.
	 * @return array|null|WP_Error Record, absent result or strict failure.
	 */
	public function tqh_get_record( $type, $id ) {
		return $this->tqh_read( 'tqh_get_record', array( $type, $id ) );
	}

	/**
	 * Reads a bounded items-only record page.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param array  $filters Optional. Allowlisted predicates. Default empty.
	 * @param int    $limit Optional. Page size. Default 50.
	 * @param int    $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Typed records or failure.
	 */
	public function tqh_find_records( $type, $filters = array(), $limit = 50, $offset = 0 ) {
		return $this->tqh_read( 'tqh_find_records', array( $type, $filters, $limit, $offset ) );
	}

	/**
	 * Counts matching records without pagination.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param array  $filters Optional. Allowlisted predicates. Default empty.
	 * @return int|WP_Error Matching count or strict failure.
	 */
	public function tqh_count_records( $type, $filters = array() ) {
		return $this->tqh_read( 'tqh_count_records', array( $type, $filters ) );
	}

	/**
	 * Reads a total and stable page from one consistent snapshot.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param array  $filters Optional. Allowlisted predicates. Default empty.
	 * @param int    $limit Optional. Page size. Default 50.
	 * @param int    $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Items, total, limit and offset, or failure.
	 */
	public function tqh_query_records( $type, $filters = array(), $limit = 50, $offset = 0 ) {
		return $this->tqh_read( 'tqh_query_records', array( $type, $filters, $limit, $offset ), true );
	}

	/**
	 * Runs trusted domain filtering within one strict read-only snapshot.
	 *
	 * The fixed internal callback may only read its supplied unit. It must not
	 * perform writes, external requests, hooks or accept executable client input.
	 *
	 * @since 1.0.0
	 *
	 * @param callable $reader Trusted domain reader returning an array.
	 * @return array|WP_Error Snapshot result or strict failure.
	 */
	public function tqh_snapshot( callable $reader ) {
		$connection = null;
		$unit       = null;
		try {
			$connection = call_user_func( $this->tqh_factory );
			TQH_Data::tqh_require( $connection instanceof TQH_Connection );
			$connection->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' );
			$connection->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' );
			$unit   = new TQH_Unit_Of_Work( $connection );
			$result = $reader( $unit );
			$unit->tqh_verify_read();
			TQH_Data::tqh_require( is_array( $result ) );
			return $result;
		} catch ( TQH_Domain_Exception $error ) {
			$this->tqh_release( $unit, $connection, true );
			return $error->tqh_error();
		} catch ( Throwable $error ) {
			$this->tqh_release( $unit, $connection, true );
			return new WP_Error( 'tqh_read_failed', TQH_Guarded_Messages::tqh_get( 'The requested records could not be read safely.', 'torqueharbor' ) );
		} finally {
			if ( $unit instanceof TQH_Unit_Of_Work ) {
				$unit->tqh_close();
			}
			if ( $connection instanceof TQH_Connection ) {
				$connection->tqh_abort();
			}
		}
	}

	/**
	 * Reads indexed customer links across all domain record types.
	 *
	 * @since 1.0.0
	 *
	 * @param int $customer_id Positive customer identifier.
	 * @param int $limit Optional. Page size. Default 50.
	 * @param int $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Linked records or strict failure.
	 */
	public function tqh_find_customer_records( $customer_id, $limit = 50, $offset = 0 ) {
		return $this->tqh_read( 'tqh_find_customer_records', array( $customer_id, $limit, $offset ) );
	}

	/**
	 * Reads allocation intervals for actual domain availability clients.
	 *
	 * @since 1.0.0
	 *
	 * @param array $filters Optional. Resource/record/group/state and interval predicates. Default empty.
	 * @param int   $limit Optional. Page size. Default 100.
	 * @param int   $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Allocations or strict failure.
	 */
	public function tqh_find_allocations( $filters = array(), $limit = 100, $offset = 0 ) {
		return $this->tqh_read( 'tqh_find_allocations', array( $filters, $limit, $offset ) );
	}

	/**
	 * Reads immutable ledger entries for a record.
	 *
	 * @since 1.0.0
	 *
	 * @param int $record_id Domain record identifier.
	 * @param int $limit Optional. Page size. Default 100.
	 * @param int $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Ledger entries or strict failure.
	 */
	public function tqh_find_ledger( $record_id, $limit = 100, $offset = 0 ) {
		return $this->tqh_read( 'tqh_find_ledger', array( $record_id, $limit, $offset ) );
	}

	/**
	 * Reads an issued document snapshot.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Document identifier.
	 * @return array|null|WP_Error Document, absent result or strict failure.
	 */
	public function tqh_get_document( $id ) {
		return $this->tqh_read( 'tqh_get_document', array( $id ) );
	}

	/**
	 * Reads issued documents for a record.
	 *
	 * @since 1.0.0
	 *
	 * @param int $record_id Domain record identifier.
	 * @param int $limit Optional. Page size. Default 100.
	 * @param int $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Issued snapshots or strict failure.
	 */
	public function tqh_find_documents( $record_id, $limit = 100, $offset = 0 ) {
		return $this->tqh_read( 'tqh_find_documents', array( $record_id, $limit, $offset ) );
	}

	/**
	 * Reads notification intent state for an authorized caller.
	 *
	 * @since 1.0.0
	 *
	 * @param array $filters Optional. Allowlisted event/status predicates. Default empty.
	 * @param int   $limit Optional. Page size. Default 50.
	 * @param int   $offset Optional. Page offset. Default 0.
	 * @return array|WP_Error Delivery intents or strict failure.
	 */
	public function tqh_find_outbox( $filters = array(), $limit = 50, $offset = 0 ) {
		return $this->tqh_read( 'tqh_find_outbox', array( $filters, $limit, $offset ) );
	}

	/**
	 * Reads the earliest due-intent or lease time without scanning intent pages.
	 *
	 * Manual-only failures, uncertain acceptance and terminal states do not
	 * create automatic retries. A null result means no automatic work remains.
	 *
	 * @since 1.0.0
	 * @return string|null|WP_Error Strict UTC eligibility, no work or database failure.
	 */
	public function tqh_next_outbox_at() {
		return $this->tqh_read( 'tqh_next_outbox_at', array(), true );
	}
	/**
	 * Claims work using an internal identity and stable operation key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $worker Worker identifier.
	 * @param string $key Stable claim command key.
	 * @param int    $limit Optional. Maximum intents. Default 10.
	 * @param int    $lease_seconds Optional. Lease duration. Default 60.
	 * @return array|WP_Error Claimed intents or failure.
	 */
	public function tqh_claim_outbox( $worker, $key, $limit = 10, $lease_seconds = 60 ) {
		return $this->tqh_bus->tqh_execute(
			'outbox.claim',
			array(
				'worker'        => $worker,
				'limit'         => $limit,
				'lease_seconds' => $lease_seconds,
			),
			TQH_Actor::tqh_system( 'outbox.worker' ),
			$key
		);
	}

	/**
	 * Records a delivery result for the owning worker.
	 *
	 * @since 1.0.0
	 *
	 * @param int         $id Intent identifier.
	 * @param string      $worker Owning worker identifier.
	 * @param string      $status Actual sent, failed or uncertain outcome.
	 * @param string      $key Stable outcome command key.
	 * @param string      $error Optional. Safe redacted failure explanation. Default empty.
	 * @param array       $result Optional. Safe delivery result. Default empty.
	 * @param string|null $next_attempt_at Optional. Scheduled failed retry time. Default null.
	 * @return array|WP_Error Recorded intent or failure.
	 */
	public function tqh_finish_outbox( $id, $worker, $status, $key, $error = '', $result = array(), $next_attempt_at = null ) {
		return $this->tqh_bus->tqh_execute(
			'outbox.finish',
			array(
				'id'              => $id,
				'worker'          => $worker,
				'status'          => $status,
				'error'           => $error,
				'result'          => $result,
				'next_attempt_at' => $next_attempt_at,
			),
			TQH_Actor::tqh_system( 'outbox.worker' ),
			$key
		);
	}

	/**
	 * Explicitly retries eligible selected notification intents.
	 *
	 * @since 1.0.0
	 *
	 * @param array       $ids Selected intent identifiers, at most 100.
	 * @param TQH_Actor   $actor Authorized operator or designated internal retry actor.
	 * @param string      $key Stable retry command key.
	 * @param string|null $available_at Optional. Retry time; null means now.
	 * @return array|WP_Error Current selected intents or failure.
	 */
	public function tqh_retry_outbox( $ids, TQH_Actor $actor, $key, $available_at = null ) {
		return $this->tqh_bus->tqh_execute(
			'outbox.retry',
			array(
				'ids'          => $ids,
				'available_at' => $available_at,
			),
			$actor,
			$key
		);
	}

	/**
	 * Authorizes only designated internal outbox worker commands.
	 *
	 * @since 1.0.0
	 *
	 * @param array     $payload Command payload; validated by its handler.
	 * @param TQH_Actor $actor Verified internal actor.
	 * @return bool Whether this is the designated internal worker.
	 */
	public function tqh_authorize_worker( $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return 'system' === $actor->tqh_kind() && 'outbox.worker' === ( $context['purpose'] ?? null );
	}

	/**
	 * Authorizes deliberate operator or policy-driven notification retry.
	 *
	 * @since 1.0.0
	 *
	 * @param array     $payload Retry payload.
	 * @param TQH_Actor $actor Verified operator or internal actor.
	 * @return bool Whether retry is authorized.
	 */
	public function tqh_authorize_retry( $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return $actor->tqh_can( 'tqh_manage_settings' ) || ( 'system' === $actor->tqh_kind() && 'notifications.retry' === ( $context['purpose'] ?? null ) );
	}

	/**
	 * Runs the guarded claim persistence operation.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Unit_Of_Work $unit Guarded persistence unit.
	 * @param array            $payload Worker and lease request.
	 * @param TQH_Actor        $actor Verified internal actor.
	 * @return array Claimed intents.
	 */
	public function tqh_handle_claim( TQH_Unit_Of_Work $unit, $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_authorize_worker( $payload, $actor ) );
		return $unit->tqh_claim_outbox( $payload['worker'], $payload['limit'], $payload['lease_seconds'] );
	}

	/**
	 * Runs the guarded outcome persistence operation.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Unit_Of_Work $unit Guarded persistence unit.
	 * @param array            $payload Actual delivery outcome.
	 * @param TQH_Actor        $actor Verified internal actor.
	 * @return array Updated intent.
	 */
	public function tqh_handle_finish( TQH_Unit_Of_Work $unit, $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_authorize_worker( $payload, $actor ) );
		return $unit->tqh_finish_outbox( $payload );
	}

	/**
	 * Runs the guarded explicit retry operation.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Unit_Of_Work $unit Guarded persistence unit.
	 * @param array            $payload Selected intents and retry time.
	 * @param TQH_Actor        $actor Authorized operator or retry actor.
	 * @return array Updated selected intents.
	 */
	public function tqh_handle_retry( TQH_Unit_Of_Work $unit, $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_authorize_retry( $payload, $actor ) );
		return $unit->tqh_retry_outbox( $payload['ids'], $payload['available_at'] );
	}

	/**
	 * Applies the notification policy's bounded terminal-detail retention.
	 *
	 * @since 1.0.0
	 * @param string    $before Strict UTC cutoff, at least one day old.
	 * @param TQH_Actor $actor Settings operator or notification-retention worker.
	 * @param string    $key Stable guarded operation identity.
	 * @param int       $limit Optional. Maximum rows, one through one hundred. Default100.
	 * @return array|WP_Error Retired count and continuation flag, or refusal.
	 */
	public function tqh_retire_outbox( $before, TQH_Actor $actor, $key, $limit = 100 ) {
		return $this->tqh_bus->tqh_execute(
			'outbox.retire',
			array(
				'before' => $before,
				'limit'  => $limit,
			),
			$actor,
			$key
		);
	}

	/**
	 * Limits retention to actual settings operators or its internal purpose.
	 *
	 * @since 1.0.0
	 * @param array     $payload Retention request, validated by the handler.
	 * @param TQH_Actor $actor Trusted requesting identity.
	 * @return bool Whether this actor may apply terminal delivery retention.
	 */
	public function tqh_authorize_retire( $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return $actor->tqh_can( 'tqh_manage_settings' ) || ( 'system' === $actor->tqh_kind() && 'notification_retention' === ( $context['purpose'] ?? null ) );
	}

	/**
	 * Rechecks retention authorization inside the guarded operation.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded unit.
	 * @param array            $payload Exact cutoff and bounded count.
	 * @param TQH_Actor        $actor Trusted requesting identity.
	 * @return array Retired count and continuation flag.
	 */
	public function tqh_handle_retire( TQH_Unit_Of_Work $unit, $payload, TQH_Actor $actor ) {
		TQH_Data::tqh_require( $this->tqh_authorize_retire( $payload, $actor ) && ! array_diff( array_keys( $payload ), array( 'before', 'limit' ) ) && isset( $payload['before'], $payload['limit'] ) );
		return $unit->tqh_retire_outbox( $payload['before'], $payload['limit'] );
	}
	/**
	 * Releases all live read resources before constructing a WordPress error.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Unit_Of_Work|null $unit Unit reference, cleared after release.
	 * @param TQH_Connection|null   $connection Connection reference, cleared after release.
	 * @param bool                  $snapshot Whether the connection has a read transaction.
	 * @return void
	 */
	private function tqh_release( &$unit, &$connection, $snapshot ): void {
		if ( $unit instanceof TQH_Unit_Of_Work ) {
			$unit->tqh_close();
			$unit = null;
		}
		if ( $connection instanceof TQH_Connection ) {
			if ( $snapshot ) {
				$connection->tqh_abort();
			} else {
				$connection->tqh_close();
			}
			$connection = null;
		}
	}

	/**
	 * Reads the next capacity hold deadline without exposing database access.
	 *
	 * @since 1.0.0
	 * @return string|null|WP_Error UTC deadline, no pending holds, or safe read error.
	 */
	public function tqh_next_allocation_expiry() {
		return $this->tqh_read( 'tqh_next_allocation_expiry', array() );
	}
}
