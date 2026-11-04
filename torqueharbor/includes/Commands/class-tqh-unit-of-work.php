<?php
/**
 * Bounded persistence inside one owned transaction.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Persists domain records through the dedicated connection and permanent guard.
 *
 * @since 1.0.0
 */
final class TQH_Unit_Of_Work {
	/**
	 * Dedicated attempt connection.
	 *
	 * @var TQH_Connection
	 */
	private $tqh_db;
	/**
	 * Whether guarded writes are permitted.
	 *
	 * @var bool
	 */
	private $tqh_writable;
	/**
	 * Whether this unit remains within its owning attempt.
	 *
	 * @var bool
	 */
	private $tqh_active = true;

	/**
	 * Immutable command context supplied only by the dispatcher.
	 *
	 * @var string
	 */
	private $tqh_command;

	/**
	 * One validated original-payment refund context, never supplied by a request.
	 *
	 * @var array|null
	 */
	private $tqh_privacy_refund = null;

	/**
	 * Initializes a bounded persistence unit.
	 *
	 * @since 1.0.0
	 *
	 * @param TQH_Connection $connection Dedicated connection.
	 * @param bool           $writable Optional. Whether the guard is held. Default false.
	 * @param string         $command Optional. Dispatcher-owned command context. Default empty.
	 */
	public function __construct( TQH_Connection $connection, $writable = false, $command = '' ) {
		$this->tqh_db       = $connection;
		$this->tqh_writable = $writable;
		$this->tqh_command  = $command;
	}

	/**
	 * Ends access to a completed attempt.
	 *
	 * @since 1.0.0
	 */
	public function tqh_close() {
		$this->tqh_active = false;
	}

	/**
	 * Requires an active read or guarded write context.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $write Optional. Whether a write is required. Default false.
	 * @throws TQH_Domain_Exception When the unit cannot perform the operation.
	 */
	private function tqh_assert( $write = false ) {
		if ( ! $this->tqh_active || TQH_Command_Bus::tqh_is_poisoned() || ( $write && ( ! $this->tqh_writable || ! $this->tqh_db->tqh_is_guarded() ) ) ) {
			$this->tqh_active = false;
			TQH_Domain_Exception::tqh_raise( 'tqh_invalid_transaction', TQH_Guarded_Messages::tqh_get( 'This action requires an active guarded operation.', 'torqueharbor' ) );
		}
	}

	/**
	 * Verifies that a trusted reader did not conceal a failed operation.
	 *
	 * @since 1.0.0
	 */
	public function tqh_verify_read() {
		$this->tqh_assert();
		$this->tqh_db->query( 'SELECT 1' );
	}

	/**
	 * Reads indexed customer links across all domain record types.
	 *
	 * @since 1.0.0
	 *
	 * @param int $customer_id Positive customer identifier.
	 * @param int $limit Optional. Page size. Default 50.
	 * @param int $offset Optional. Page offset. Default 0.
	 * @return array Typed linked records ordered by identifier.
	 */
	public function tqh_find_customer_records( $customer_id, $limit = 50, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		TQH_Data::tqh_require( is_int( $customer_id ) && 0 < $customer_id );
		$sql = $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'records' ) . ' FROM %i WHERE customer_id = %d ORDER BY id LIMIT %d OFFSET %d', $this->tqh_db->tqh_table( 'records' ), $customer_id, $limit, $offset );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $sql, ARRAY_A ) );
	}


	/**
	 * Returns every persisted column for a fixed owned table.
	 *
	 * Privacy readers retain the complete original rows and their existing bounds.
	 *
	 * @since 1.0.0
	 *
	 * @param string $table Fixed owned table suffix.
	 * @return string Authored column projection without request-selected identifiers.
	 */
	private function tqh_columns( string $table ): string {
		$columns = array(
			'records'     => 'id,type,owner_id,customer_id,vehicle_id,parent_id,location_id,staff_id,status,code,label,start_at,end_at,amount_minor,cost_minor,currency,quantity,sort_order,revision,archived,data,created_at,updated_at',
			'allocations' => 'id,record_id,resource_type,resource_id,group_key,start_at,end_at,units,state,expires_at,revision',
			'ledger'      => 'id,record_id,kind,direction,amount_minor,currency,provider,provider_reference,operation_key,payload_digest,data,created_at',
			'documents'   => 'id,record_id,kind,sequence,number,revision,currency,total_minor,snapshot,issued_at',
			'receipts'    => 'id,command_identity,actor_identity,command,key_digest,payload_digest,result,created_at',
			'outbox'      => 'id,event,dedupe_key,payload,payload_digest,status,attempts,available_at,worker,locked_until,last_error,result,created_at,updated_at',
		);
		TQH_Data::tqh_require( isset( $columns[ $table ] ) );
		return $columns[ $table ];
	}

	/**
	 * Decodes persisted values to their documented PHP types.
	 *
	 * @since 1.0.0
	 *
	 * @param array|null $row Stored row or null.
	 * @return array|null Typed row or null.
	 */
	private function tqh_decode_row( $row ) {
		if ( null === $row ) {
			return null;
		}
		foreach ( array( 'id', 'owner_id', 'customer_id', 'vehicle_id', 'parent_id', 'location_id', 'staff_id', 'record_id', 'resource_id', 'amount_minor', 'cost_minor', 'total_minor', 'quantity', 'sort_order', 'revision', 'archived', 'units', 'sequence', 'attempts' ) as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$row[ $column ] = (int) $row[ $column ];
			}
		}
		foreach ( array( 'data', 'snapshot', 'payload', 'result' ) as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$row[ $column ] = TQH_Data::tqh_decode( $row[ $column ] );
			}
		}
		unset( $row['payload_digest'] );
		ksort( $row, SORT_STRING );
		return $row;
	}

	/**
	 * Validates bounded page limits.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Requested page size, 1 through 500.
	 * @param int $offset Nonnegative offset.
	 */
	private function tqh_page( $limit, $offset ) {
		$this->tqh_assert();
		TQH_Data::tqh_require( is_int( $limit ) && 1 <= $limit && 500 >= $limit && is_int( $offset ) && 0 <= $offset );
	}

	/**
	 * Builds only allowlisted exact, interval and text predicates.
	 *
	 * @since 1.0.0
	 *
	 * @param array $filters Validated filter representation.
	 * @param array $columns Allowed exact-match columns.
	 * @return string Prepared SQL predicates.
	 */
	private function tqh_where( $filters, $columns ) {
		$parts = array( '1=1' );
		foreach ( $filters as $column => $value ) {
			if ( in_array( $column, array( 'order_by', 'order' ), true ) ) {
				continue;
			}
			if ( in_array( $column, $columns, true ) ) {
				$values = is_array( $value ) ? $value : array( $value );
				TQH_Data::tqh_require( 0 < count( $values ) && 100 >= count( $values ) );
				$choices = array();
				foreach ( $values as $choice ) {
					TQH_Data::tqh_require( is_string( $choice ) || is_int( $choice ) );
					$choices[] = $this->tqh_db->prepare( '%i = %s', $column, $choice );
				}
				$parts[] = '(' . implode( ' OR ', $choices ) . ')';
			} elseif ( 'start_before' === $column ) {
				TQH_Data::tqh_date( $value );
				$parts[] = $this->tqh_db->prepare( 'start_at < %s', $value );
			} elseif ( 'start_after' === $column ) {
				TQH_Data::tqh_date( $value );
				$parts[] = $this->tqh_db->prepare( 'start_at > %s', $value );
			} elseif ( 'end_after' === $column ) {
				TQH_Data::tqh_date( $value );
				$parts[] = $this->tqh_db->prepare( 'end_at > %s', $value );
			} elseif ( 'available_before' === $column ) {
				TQH_Data::tqh_date( $value );
				$parts[] = $this->tqh_db->prepare( 'available_at <= %s', $value );
			} elseif ( 'expires_before' === $column && in_array( 'resource_type', $columns, true ) ) {
				TQH_Data::tqh_date( $value );
				$parts[] = $this->tqh_db->prepare( 'expires_at IS NOT NULL AND expires_at <= %s', $value );
			} elseif ( 'rental_service' === $column && in_array( 'label', $columns, true ) ) {
				TQH_Data::tqh_require( true === $value && 'service' === ( $filters['type'] ?? '' ) );
				$parts[] = "BINARY JSON_UNQUOTE(JSON_EXTRACT(data, '$.mode')) = 'rental'";
			} elseif ( 'rental_resource' === $column && in_array( 'label', $columns, true ) ) {
				TQH_Data::tqh_require( true === $value && 'resource' === ( $filters['type'] ?? '' ) );
				$parts[] = "quantity = 1 AND vehicle_id > 0 AND BINARY JSON_UNQUOTE(JSON_EXTRACT(data, '$.role')) = 'rental_unit'";
				$parts[] = $this->tqh_db->prepare( "vehicle_id IN (SELECT tqh_vehicle.id FROM %i AS tqh_vehicle WHERE tqh_vehicle.type = 'vehicle' AND tqh_vehicle.archived = 0 AND tqh_vehicle.status = 'active' AND tqh_vehicle.customer_id = 0 AND BINARY JSON_UNQUOTE(JSON_EXTRACT(tqh_vehicle.data, '$.ownership')) = 'company' AND JSON_TYPE(JSON_EXTRACT(tqh_vehicle.data, '$.rentable')) = 'BOOLEAN' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(tqh_vehicle.data, '$.rentable')) = 'true')", $this->tqh_db->tqh_table( 'records' ) );
			} elseif ( 'company_rentable' === $column && in_array( 'label', $columns, true ) ) {
				TQH_Data::tqh_require( true === $value && 'vehicle' === ( $filters['type'] ?? '' ) );
				$parts[] = "customer_id = 0 AND BINARY JSON_UNQUOTE(JSON_EXTRACT(data, '$.ownership')) = 'company' AND JSON_TYPE(JSON_EXTRACT(data, '$.rentable')) = 'BOOLEAN' AND BINARY JSON_UNQUOTE(JSON_EXTRACT(data, '$.rentable')) = 'true'";
			} elseif ( 'search' === $column && in_array( 'label', $columns, true ) ) {
				TQH_Data::tqh_require( is_string( $value ) && 255 >= strlen( $value ) );
				$search  = '%' . $this->tqh_db->esc_like( $value ) . '%';
				$parts[] = $this->tqh_db->prepare( '(label LIKE %s OR code LIKE %s)', $search, $search );
			} else {
				TQH_Data::tqh_require( false );
			}
		}
		return implode( ' AND ', $parts );
	}

	/**
	 * Retrieves one record of the required type.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Internal domain type.
	 * @param int    $id Positive record identifier.
	 * @return array|null Typed record, or null when absent.
	 */
	public function tqh_get_record( $type, $id ) {
		$this->tqh_assert();
		TQH_Data::tqh_key( $type );
		TQH_Data::tqh_require( is_int( $id ) && 0 < $id );
		return $this->tqh_decode_row( $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'records' ) . ' FROM %i WHERE type = %s AND id = %d', $this->tqh_db->tqh_table( 'records' ), $type, $id ), ARRAY_A ) );
	}

	/**
	 * Retrieves a stable page of records.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param array  $filters Optional. Allowlisted predicates and ordering. Default empty.
	 * @param int    $limit Optional. Page size. Default 50.
	 * @param int    $offset Optional. Page offset. Default 0.
	 * @return array Typed record list.
	 */
	public function tqh_find_records( $type, $filters = array(), $limit = 50, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		TQH_Data::tqh_key( $type );
		$filters['type'] = $type;
		$where           = $this->tqh_where( $filters, array( 'id', 'type', 'owner_id', 'customer_id', 'vehicle_id', 'parent_id', 'location_id', 'staff_id', 'status', 'code', 'label', 'archived', 'start_at', 'end_at' ) );
		$order_by        = $filters['order_by'] ?? 'id';
		$order           = $filters['order'] ?? 'ASC';
		TQH_Data::tqh_require( in_array( $order_by, array( 'id', 'label', 'code', 'start_at', 'end_at', 'created_at', 'updated_at', 'sort_order', 'amount_minor' ), true ) && in_array( $order, array( 'ASC', 'DESC' ), true ) );
		$sql  = $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'records' ) . ' FROM %i WHERE ', $this->tqh_db->tqh_table( 'records' ) ) . $where . $this->tqh_db->prepare( ' ORDER BY %i ', $order_by ) . $order . $this->tqh_db->prepare( ', id ASC LIMIT %d OFFSET %d', $limit, $offset );
		$rows = $this->tqh_db->get_results( $sql, ARRAY_A );
		return array_map( array( $this, 'tqh_decode_row' ), $rows );
	}

	/**
	 * Counts the same records independently of page ordering.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param array  $filters Optional. Same predicates as record search. Default empty.
	 * @return int Matching record count.
	 */
	public function tqh_count_records( $type, $filters = array() ) {
		$this->tqh_assert();
		TQH_Data::tqh_key( $type );
		$filters['type'] = $type;
		$where           = $this->tqh_where( $filters, array( 'id', 'type', 'owner_id', 'customer_id', 'vehicle_id', 'parent_id', 'location_id', 'staff_id', 'status', 'code', 'label', 'archived', 'start_at', 'end_at' ) );
		return (int) $this->tqh_db->get_var( $this->tqh_db->prepare( 'SELECT COUNT(*) FROM %i WHERE ', $this->tqh_db->tqh_table( 'records' ) ) . $where );
	}

	/**
	 * Returns a count and stable record page from the owning snapshot.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param array  $filters Optional. Allowlisted predicates. Default empty.
	 * @param int    $limit Optional. Page size. Default 50.
	 * @param int    $offset Optional. Page offset. Default 0.
	 * @return array Items, total, limit and offset.
	 */
	public function tqh_query_records( $type, $filters = array(), $limit = 50, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		return array(
			'items'  => $this->tqh_find_records( $type, $filters, $limit, $offset ),
			'total'  => $this->tqh_count_records( $type, $filters ),
			'limit'  => $limit,
			'offset' => $offset,
		);
	}

	/**
	 * Saves a record with optimistic revision checks under the permanent guard.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $type Domain type.
	 * @param array    $data New or changed fields; omitted fields remain unchanged.
	 * @param int|null $expected_revision Optional. Required on updates. Default null.
	 * @return array Saved typed record.
	 * @throws TQH_Domain_Exception When a revision is stale.
	 */
	public function tqh_save_record( $type, $data, $expected_revision = null ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_key( $type );
		$defaults = array(
			'owner_id'     => 0,
			'customer_id'  => 0,
			'vehicle_id'   => 0,
			'parent_id'    => 0,
			'location_id'  => 0,
			'staff_id'     => 0,
			'status'       => 'draft',
			'code'         => '',
			'label'        => '',
			'start_at'     => null,
			'end_at'       => null,
			'amount_minor' => 0,
			'cost_minor'   => 0,
			'currency'     => '',
			'quantity'     => 0,
			'sort_order'   => 0,
			'archived'     => 0,
			'data'         => array(),
		);
		$id       = $data['id'] ?? null;
		unset( $data['id'] );
		TQH_Data::tqh_require( is_array( $data ) && array() === array_diff( array_keys( $data ), array_keys( $defaults ) ) );
		$existing = null;
		if ( null !== $id ) {
			$existing = $this->tqh_get_record( $type, $id );
			if ( null === $existing || ! is_int( $expected_revision ) || $existing['revision'] !== $expected_revision ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_stale_revision', TQH_Guarded_Messages::tqh_get( 'This record changed. Reload it before saving again.', 'torqueharbor' ) );
			}
			$defaults = array_intersect_key( $existing, $defaults );
		} else {
			TQH_Data::tqh_require( null === $expected_revision );
		}
		$values = array_replace( $defaults, $data );
		$this->tqh_privacy_write( $type, $id, $existing, $values );
		foreach ( array( 'owner_id', 'customer_id', 'vehicle_id', 'parent_id', 'location_id', 'staff_id', 'quantity', 'archived' ) as $column ) {
			TQH_Data::tqh_require( is_int( $values[ $column ] ) && 0 <= $values[ $column ] );
		}
		TQH_Data::tqh_require( 1 >= $values['archived'] );
		foreach ( array( 'amount_minor', 'cost_minor', 'sort_order' ) as $column ) {
			TQH_Data::tqh_require( is_int( $values[ $column ] ) );
		}
		TQH_Data::tqh_key( $values['status'] );
		TQH_Data::tqh_require( is_string( $values['label'] ) && 255 >= mb_strlen( $values['label'] ) && is_string( $values['code'] ) && 191 >= mb_strlen( $values['code'] ) );
		TQH_Data::tqh_require( is_string( $values['currency'] ) && ( '' === $values['currency'] || 1 === preg_match( '/^[A-Z]{3}$/D', $values['currency'] ) ) && is_array( $values['data'] ) );
		$values['start_at'] = TQH_Data::tqh_date( $values['start_at'] );
		$values['end_at']   = TQH_Data::tqh_date( $values['end_at'] );
		TQH_Data::tqh_require( null === $values['start_at'] || null === $values['end_at'] || $values['start_at'] < $values['end_at'] );
		$values['data']       = TQH_Data::tqh_json( $values['data'] );
		$values['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$values['revision']   = null === $existing ? 1 : $existing['revision'] + 1;
		if ( null === $existing ) {
			$values['type']       = $type;
			$values['created_at'] = $values['updated_at'];
			$this->tqh_db->insert( $this->tqh_db->tqh_table( 'records' ), $values );
			$id = (int) $this->tqh_db->insert_id;
		} else {
			$this->tqh_db->update(
				$this->tqh_db->tqh_table( 'records' ),
				$values,
				array(
					'id'       => $id,
					'type'     => $type,
					'revision' => $expected_revision,
				)
			);
		}
		return $this->tqh_get_record( $type, $id );
	}

	/**
	 * Deletes a deliberately selected record after a revision check.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Domain type.
	 * @param int    $id Record identifier.
	 * @param int    $expected_revision Expected current revision.
	 * @return bool Whether the record was deleted.
	 */
	public function tqh_delete_record( $type, $id, $expected_revision ) {
		$this->tqh_assert( true );
		$existing = $this->tqh_get_record( $type, $id );
		TQH_Data::tqh_require( null !== $existing && is_int( $expected_revision ) && $existing['revision'] === $expected_revision );
		$this->tqh_privacy_write( $type, $id, $existing, $existing );
		return 1 === $this->tqh_db->delete(
			$this->tqh_db->tqh_table( 'records' ),
			array(
				'id'       => $id,
				'type'     => $type,
				'revision' => $expected_revision,
			)
		);
	}

	/**
	 * Reads allocation intervals without treating query failure as availability.
	 *
	 * @since 1.0.0
	 *
	 * @param array $filters Optional. Resource/record/group/state and interval predicates. Default empty.
	 * @param int   $limit Optional. Page size. Default 100.
	 * @param int   $offset Optional. Page offset. Default 0.
	 * @return array Typed allocations.
	 */
	public function tqh_find_allocations( $filters = array(), $limit = 100, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		$where = $this->tqh_where( $filters, array( 'id', 'record_id', 'resource_type', 'resource_id', 'group_key', 'state' ) );
		$sql   = $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'allocations' ) . ' FROM %i WHERE ', $this->tqh_db->tqh_table( 'allocations' ) ) . $where . $this->tqh_db->prepare( ' ORDER BY start_at, id LIMIT %d OFFSET %d', $limit, $offset );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $sql, ARRAY_A ) );
	}

	/**
	 * Persists a validated allocation under the scheduler guard.
	 *
	 * @since 1.0.0
	 *
	 * @param array    $allocation Complete allocation fields; D04 validates capacity.
	 * @param int|null $expected_revision Optional. Required for an update. Default null.
	 * @return array Saved allocation.
	 */
	public function tqh_save_allocation( $allocation, $expected_revision = null ) {
		$this->tqh_assert( true );
		$id = $allocation['id'] ?? null;
		unset( $allocation['id'] );
		$required = array( 'record_id', 'resource_type', 'resource_id', 'group_key', 'start_at', 'end_at', 'units', 'state' );
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $allocation ) ) && array() === array_diff( array_keys( $allocation ), array_merge( $required, array( 'expires_at' ) ) ) );
		foreach ( array( 'record_id', 'resource_id', 'units' ) as $column ) {
			TQH_Data::tqh_require( is_int( $allocation[ $column ] ) && 0 < $allocation[ $column ] );
		}
		foreach ( array( 'resource_type', 'group_key', 'state' ) as $column ) {
			TQH_Data::tqh_key( $allocation[ $column ] );
		}
		TQH_Data::tqh_date( $allocation['start_at'] );
		TQH_Data::tqh_date( $allocation['end_at'] );
		TQH_Data::tqh_require( is_string( $allocation['start_at'] ) && is_string( $allocation['end_at'] ) && $allocation['start_at'] < $allocation['end_at'] );
		$allocation['expires_at'] = TQH_Data::tqh_date( $allocation['expires_at'] ?? null );
		$allocation['revision']   = 1;
		if ( null === $id ) {
			TQH_Data::tqh_require( null === $expected_revision );
			$this->tqh_db->insert( $this->tqh_db->tqh_table( 'allocations' ), $allocation );
			$id = (int) $this->tqh_db->insert_id;
		} else {
			$rows = $this->tqh_find_allocations( array( 'id' => $id ) );
			TQH_Data::tqh_require( 1 === count( $rows ) && is_int( $expected_revision ) && $rows[0]['revision'] === $expected_revision );
			$allocation['revision'] = $expected_revision + 1;
			$this->tqh_db->update(
				$this->tqh_db->tqh_table( 'allocations' ),
				$allocation,
				array(
					'id'       => $id,
					'revision' => $expected_revision,
				)
			);
		}
		$rows = $this->tqh_find_allocations( array( 'id' => $id ) );
		return $rows[0];
	}

	/**
	 * Deletes one owned allocation after a revision check.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Allocation identifier.
	 * @param int $expected_revision Current expected revision.
	 * @return bool Whether one allocation was removed.
	 */
	public function tqh_delete_allocation( $id, $expected_revision ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( is_int( $id ) && 0 < $id && is_int( $expected_revision ) && 0 < $expected_revision );
		$deleted = $this->tqh_db->delete(
			$this->tqh_db->tqh_table( 'allocations' ),
			array(
				'id'       => $id,
				'revision' => $expected_revision,
			)
		);
		TQH_Data::tqh_require( 1 === $deleted );
		return true;
	}

	/**
	 * Appends one immutable idempotent financial fact.
	 *
	 * @since 1.0.0
	 *
	 * @param array $entry Positive integer amount, currency, record, kind and operation identity.
	 * @return array Persisted immutable entry.
	 * @throws TQH_Domain_Exception When an operation key is reused differently.
	 */
	public function tqh_append_ledger( $entry ) {
		$this->tqh_assert( true );
		$required = array( 'record_id', 'kind', 'direction', 'amount_minor', 'currency', 'operation_key' );
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $entry ) ) && array() === array_diff( array_keys( $entry ), array_merge( $required, array( 'provider', 'provider_reference', 'data' ) ) ) );
		TQH_Data::tqh_require( is_int( $entry['record_id'] ) && 0 < $entry['record_id'] && is_int( $entry['amount_minor'] ) && 0 < $entry['amount_minor'] );
		TQH_Data::tqh_key( $entry['kind'] );
		TQH_Data::tqh_require( in_array( $entry['direction'], array( 'debit', 'credit' ), true ) && is_string( $entry['currency'] ) && 1 === preg_match( '/^[A-Z]{3}$/D', $entry['currency'] ) );
		$entry['provider']           = $entry['provider'] ?? '';
		$entry['provider_reference'] = $entry['provider_reference'] ?? '';
		$entry['data']               = $entry['data'] ?? array();
		TQH_Data::tqh_require( is_string( $entry['operation_key'] ) && 0 < strlen( $entry['operation_key'] ) && 255 >= strlen( $entry['operation_key'] ) && is_string( $entry['provider'] ) && 80 >= strlen( $entry['provider'] ) && is_string( $entry['provider_reference'] ) && 191 >= strlen( $entry['provider_reference'] ) && is_array( $entry['data'] ) );
		$digest                 = hash( 'sha256', TQH_Data::tqh_json( $entry ) );
		$entry['operation_key'] = hash( 'sha256', $entry['operation_key'] );
		$existing               = $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'ledger' ) . ' FROM %i WHERE operation_key = %s', $this->tqh_db->tqh_table( 'ledger' ), $entry['operation_key'] ), ARRAY_A );
		if ( null !== $existing ) {
			if ( ! hash_equals( $existing['payload_digest'], $digest ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_operation_mismatch', TQH_Guarded_Messages::tqh_get( 'This operation identifier was already used with different values.', 'torqueharbor' ) );
			}
			return $this->tqh_decode_row( $existing );
		}
		$entry['payload_digest'] = $digest;
		$entry['data']           = TQH_Data::tqh_json( $entry['data'] );
		$entry['created_at']     = gmdate( 'Y-m-d H:i:s' );
		$this->tqh_db->insert( $this->tqh_db->tqh_table( 'ledger' ), $entry );
		return $this->tqh_decode_row( $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'ledger' ) . ' FROM %i WHERE id = %d', $this->tqh_db->tqh_table( 'ledger' ), $this->tqh_db->insert_id ), ARRAY_A ) );
	}

	/**
	 * Lists immutable financial facts for one domain record.
	 *
	 * @since 1.0.0
	 *
	 * @param int $record_id Positive domain record identifier.
	 * @param int $limit Optional. Page size. Default 100.
	 * @param int $offset Optional. Page offset. Default 0.
	 * @return array Immutable ledger entries.
	 */
	public function tqh_find_ledger( $record_id, $limit = 100, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		TQH_Data::tqh_require( is_int( $record_id ) && 0 < $record_id );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'ledger' ) . ' FROM %i WHERE record_id = %d ORDER BY id LIMIT %d OFFSET %d', $this->tqh_db->tqh_table( 'ledger' ), $record_id, $limit, $offset ), ARRAY_A ) );
	}

	/**
	 * Issues an immutable numbered document snapshot.
	 *
	 * @since 1.0.0
	 *
	 * @param array $document Record, kind, revision, currency, total_minor and snapshot.
	 * @return array Issued document; rendering occurs after commit.
	 */
	public function tqh_issue_document( $document ) {
		$this->tqh_assert( true );
		$required = array( 'record_id', 'kind', 'currency', 'total_minor', 'snapshot' );
		TQH_Data::tqh_require( array() === array_diff( $required, array_keys( $document ) ) && array() === array_diff( array_keys( $document ), array_merge( $required, array( 'revision' ) ) ) );
		TQH_Data::tqh_key( $document['kind'] );
		$document['revision'] = $document['revision'] ?? 1;
		TQH_Data::tqh_require( is_int( $document['record_id'] ) && 0 < $document['record_id'] && is_int( $document['revision'] ) && 0 < $document['revision'] && is_int( $document['total_minor'] ) && is_array( $document['snapshot'] ) && is_string( $document['currency'] ) && 1 === preg_match( '/^[A-Z]{3}$/D', $document['currency'] ) );
		$this->tqh_db->query( $this->tqh_db->prepare( 'INSERT IGNORE INTO %i (kind,next_value) VALUES (%s,1)', $this->tqh_db->tqh_table( 'sequences' ), $document['kind'] ) );
		$sequence = (int) $this->tqh_db->get_var( $this->tqh_db->prepare( 'SELECT next_value FROM %i WHERE kind = %s FOR UPDATE', $this->tqh_db->tqh_table( 'sequences' ), $document['kind'] ) );
		TQH_Data::tqh_require( 0 < $sequence && PHP_INT_MAX > $sequence );
		$this->tqh_db->update( $this->tqh_db->tqh_table( 'sequences' ), array( 'next_value' => $sequence + 1 ), array( 'kind' => $document['kind'] ) );
		$document['sequence']  = $sequence;
		$document['number']    = strtoupper( $document['kind'] ) . '-' . str_pad( (string) $sequence, 6, '0', STR_PAD_LEFT );
		$document['snapshot']  = TQH_Data::tqh_json( $document['snapshot'] );
		$document['issued_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->tqh_db->insert( $this->tqh_db->tqh_table( 'documents' ), $document );
		return $this->tqh_get_document( (int) $this->tqh_db->insert_id );
	}

	/**
	 * Retrieves a stored issued snapshot.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Positive document identifier.
	 * @return array|null Issued document or null.
	 */
	public function tqh_get_document( $id ) {
		$this->tqh_assert();
		TQH_Data::tqh_require( is_int( $id ) && 0 < $id );
		return $this->tqh_decode_row( $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'documents' ) . ' FROM %i WHERE id = %d', $this->tqh_db->tqh_table( 'documents' ), $id ), ARRAY_A ) );
	}

	/**
	 * Lists issued documents for one record.
	 *
	 * @since 1.0.0
	 *
	 * @param int $record_id Positive record identifier.
	 * @param int $limit Optional. Page size. Default 100.
	 * @param int $offset Optional. Page offset. Default 0.
	 * @return array Issued snapshots.
	 */
	public function tqh_find_documents( $record_id, $limit = 100, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		TQH_Data::tqh_require( is_int( $record_id ) && 0 < $record_id );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'documents' ) . ' FROM %i WHERE record_id = %d ORDER BY id LIMIT %d OFFSET %d', $this->tqh_db->tqh_table( 'documents' ), $record_id, $limit, $offset ), ARRAY_A ) );
	}

	/**
	 * Persists an idempotent after-commit delivery intent.
	 *
	 * @since 1.0.0
	 *
	 * @param string      $event Event identifier.
	 * @param array       $payload Versioned event payload without credentials.
	 * @param string      $dedupe_key Stable logical delivery identity.
	 * @param string|null $available_at Optional. First eligible UTC time; null means immediate. Default null.
	 * @return int Existing identical or newly created intent identifier.
	 */
	public function tqh_enqueue( $event, $payload, $dedupe_key, $available_at = null ) {
		$this->tqh_assert( true );
		foreach ( $this->tqh_privacy_subjects( $payload ) as $subject ) {
			if ( ! $this->tqh_privacy_event( $event, $payload, $subject ) ) {
				$this->tqh_privacy_write( 'outbox', null, null, array( 'customer_id' => $subject ) );
			}
		}
		TQH_Data::tqh_key( $event );
		TQH_Data::tqh_require( is_string( $dedupe_key ) && 0 < strlen( $dedupe_key ) && 255 >= strlen( $dedupe_key ) );
		$scheduled = TQH_Data::tqh_date( $available_at );
		$json      = TQH_Data::tqh_json( $payload );
		$digest    = hash( 'sha256', $event . ':' . $json . ( null === $scheduled ? '' : ':' . $scheduled ) );
		$key       = hash( 'sha256', $dedupe_key );
		$existing  = $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT id,payload_digest FROM %i WHERE dedupe_key = %s', $this->tqh_db->tqh_table( 'outbox' ), $key ), ARRAY_A );
		if ( null !== $existing ) {
			TQH_Data::tqh_require( hash_equals( $existing['payload_digest'], $digest ) );
			return (int) $existing['id'];
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->tqh_db->insert(
			$this->tqh_db->tqh_table( 'outbox' ),
			array(
				'event'          => $event,
				'dedupe_key'     => $key,
				'payload'        => $json,
				'payload_digest' => $digest,
				'status'         => 'pending',
				'attempts'       => 0,
				'available_at'   => $scheduled ?? $now,
				'worker'         => '',
				'locked_until'   => null,
				'last_error'     => '',
				'result'         => '[]',
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		return (int) $this->tqh_db->insert_id;
	}

	/**
	 * Reads delivery intents for an authorized notification operator.
	 *
	 * @since 1.0.0
	 *
	 * @param array $filters Optional. Exact event/status/dedupe key or availability. Default empty.
	 * @param int   $limit Optional. Page size. Default 50.
	 * @param int   $offset Optional. Page offset. Default 0.
	 * @return array Typed delivery intents.
	 */
	public function tqh_find_outbox( $filters = array(), $limit = 50, $offset = 0 ) {
		$this->tqh_page( $limit, $offset );
		$where = $this->tqh_where( $filters, array( 'id', 'event', 'status', 'dedupe_key', 'worker' ) );
		$sql   = $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'outbox' ) . ' FROM %i WHERE ', $this->tqh_db->tqh_table( 'outbox' ) ) . $where . $this->tqh_db->prepare( ' ORDER BY id LIMIT %d OFFSET %d', $limit, $offset );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $sql, ARRAY_A ) );
	}

	/**
	 * Returns the earliest actual delivery eligibility or expired-lease check.
	 *
	 * Failed manual-only and uncertain work never schedules an automatic retry.
	 *
	 * @since 1.0.0
	 * @return string|null Strict UTC due time, or null when no eligible work exists.
	 */
	public function tqh_next_outbox_at() {
		$this->tqh_assert();
		$value = $this->tqh_db->get_var( $this->tqh_db->prepare( "SELECT MIN(CASE WHEN status = 'pending' THEN COALESCE(available_at,%s) WHEN status = 'failed' THEN available_at WHEN status = 'processing' THEN locked_until END) FROM %i WHERE status IN ('pending','failed','processing')", gmdate( 'Y-m-d H:i:s' ), $this->tqh_db->tqh_table( 'outbox' ) ) );
		return TQH_Data::tqh_date( $value );
	}

	/**
	 * Refuses renewed profile data or link transfers after erasure begins.
	 *
	 * @since 1.0.0
	 * @param string     $type Actual domain type.
	 * @param int|null   $id Current identifier, or null for a new record.
	 * @param array|null $existing Current record, if present.
	 * @param array      $values Proposed complete values.
	 */
	private function tqh_privacy_write( $type, $id, $existing, array $values ) {
		if ( in_array( $this->tqh_command, array( 'privacy.start', 'privacy.step', 'privacy.cleanup' ), true ) ) {
			return;
		}
		if ( $this->tqh_privacy_financial_write( $type, $existing, $values ) || $this->tqh_privacy_marketing_write( $type, $existing, $values ) ) {
			return;
		}
		if ( null !== $existing && true === ( $existing['data']['privacy_redacted'] ?? false ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_privacy_locked', TQH_Guarded_Messages::tqh_get( 'An anonymized record cannot be restored or supplied with new personal data.', 'torqueharbor' ), array( 'status' => 409 ) );
		}
		$subjects = array( $values['customer_id'], $existing['customer_id'] ?? 0 );
		if ( 'customer' === $type && null !== $id ) {
			$subjects[] = $id;
		}
		foreach ( array_unique( $subjects ) as $subject ) {
			$customer = 0 < $subject ? $this->tqh_get_record( 'customer', $subject ) : null;
			if ( null !== $customer && in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) ) {
				TQH_Domain_Exception::tqh_raise( 'tqh_privacy_locked', TQH_Guarded_Messages::tqh_get( 'This customer is undergoing erasure or has been anonymized. New personal data cannot be saved to this identity.', 'torqueharbor' ), array( 'status' => 409 ) );
			}
		}
	}

	/**
	 * Binds minimal restoration to an actual original voucher payment and refund.
	 *
	 * @since 1.0.0
	 * @param int $account_id Actual original financial account.
	 * @param int $refund_ledger_id Actual newly appended refund debit.
	 * @return bool Whether an erased subject needs this narrowly validated context.
	 */
	public function tqh_prepare_privacy_refund( int $account_id, int $refund_ledger_id ): bool {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( 'finance.offline.refund' === $this->tqh_command && 0 < $account_id && 0 < $refund_ledger_id );
		$account  = $this->tqh_get_record( 'financial_account', $account_id );
		$customer = null === $account ? null : $this->tqh_get_record( 'customer', $account['customer_id'] );
		TQH_Data::tqh_require( null !== $account && null !== $customer );
		if ( ! in_array( $customer['status'], array( 'erasure_pending', 'redacted' ), true ) && true !== ( $customer['data']['privacy_redacted'] ?? false ) ) {
			return false;
		}
		if ( null !== $this->tqh_privacy_refund ) {
			TQH_Data::tqh_require( $this->tqh_privacy_refund['account_id'] === $account_id && $this->tqh_privacy_refund['refund_id'] === $refund_ledger_id );
			return true;
		}
		$refund = $this->tqh_privacy_ledger( $account_id, $refund_ledger_id );
		TQH_Data::tqh_require( null !== $refund && 'refund' === $refund['kind'] && 'debit' === $refund['direction'] && 'voucher' === ( $refund['data']['method'] ?? null ) && $refund['currency'] === $account['currency'] && '' === ( $refund['data']['reference'] ?? null ) && 'Stored-value restoration after identity erasure.' === ( $refund['data']['note'] ?? null ) );
		$payment_id = $refund['data']['payment_entry_id'] ?? 0;
		TQH_Data::tqh_require( is_int( $payment_id ) && 0 < $payment_id );
		$payment    = $this->tqh_privacy_ledger( $account_id, $payment_id );
		$spend_id   = $refund['data']['voucher_spend_id'] ?? 0;
		$voucher_id = $refund['data']['voucher_id'] ?? 0;
		TQH_Data::tqh_require( is_int( $spend_id ) && 0 < $spend_id && is_int( $voucher_id ) && 0 < $voucher_id );
		$spend   = $this->tqh_get_record( 'voucher_spend', $spend_id );
		$voucher = $this->tqh_get_record( 'voucher', $voucher_id );
		TQH_Data::tqh_require( null !== $payment && null !== $spend && null !== $voucher && 'payment' === $payment['kind'] && 'credit' === $payment['direction'] && 'voucher' === ( $payment['data']['method'] ?? null ) && ( $payment['data']['voucher_id'] ?? null ) === $voucher_id && ( $payment['data']['voucher_spend_id'] ?? null ) === $spend_id && $payment['currency'] === $account['currency'] && 'applied' === $spend['status'] && $spend['parent_id'] === $voucher_id && $spend['customer_id'] === $account['customer_id'] && $voucher['customer_id'] === $account['customer_id'] && $spend['currency'] === $account['currency'] && $voucher['currency'] === $account['currency'] && ( $spend['data']['account_id'] ?? null ) === $account_id && ( $spend['data']['ledger_id'] ?? null ) === $payment_id && $payment['amount_minor'] === $spend['amount_minor'] && 0 < $refund['amount_minor'] && $refund['amount_minor'] <= $payment['amount_minor'] );
		$this->tqh_privacy_refund = array(
			'account_id'      => $account_id,
			'customer_id'     => $account['customer_id'],
			'refund_id'       => $refund_ledger_id,
			'voucher_id'      => $voucher_id,
			'spend_id'        => $spend_id,
			'amount_minor'    => $refund['amount_minor'],
			'actor_user_id'   => $refund['data']['actor_user_id'],
			'voucher_written' => false,
			'restore_written' => false,
		);
		return true;
	}

	/**
	 * Reads one exact immutable ledger identity without accepting query text.
	 *
	 * @since 1.0.0
	 * @param int $account_id Actual ledger account.
	 * @param int $id Actual ledger identifier.
	 * @return array|null Typed fact when the exact account owns it.
	 */
	private function tqh_privacy_ledger( int $account_id, int $id ): ?array {
		$row = $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( 'ledger' ) . ' FROM %i WHERE id = %d AND record_id = %d', $this->tqh_db->tqh_table( 'ledger' ), $id, $account_id ), ARRAY_A );
		return null === $row ? null : $this->tqh_decode_row( $row );
	}

	/**
	 * Compares complete stored values while allowing only named mutable fields.
	 *
	 * @since 1.0.0
	 * @param array $existing Current typed record.
	 * @param array $values Complete proposed persisted values.
	 * @param array $columns Allowed ordinary columns.
	 * @param array $data_keys Allowed keys inside data.
	 * @return bool Whether every other value remains byte/typed equivalent.
	 */
	private function tqh_privacy_same( array $existing, array $values, array $columns = array(), array $data_keys = array() ): bool {
		$before = array_intersect_key( $existing, $values );
		foreach ( $columns as $column ) {
			unset( $before[ $column ], $values[ $column ] );
		}
		foreach ( $data_keys as $key ) {
			unset( $before['data'][ $key ], $values['data'][ $key ] );
		}
		return TQH_Data::tqh_json( $before ) === TQH_Data::tqh_json( $values );
	}

	/**
	 * Restricts new reconciliation rows to declared fields and empty defaults.
	 *
	 * @since 1.0.0
	 * @param array $values Complete new persisted values.
	 * @param array $allowed Exact nondefault fields.
	 * @return bool Whether all remaining fields are empty defaults.
	 */
	private function tqh_privacy_empty( array $values, array $allowed ): bool {
		$zero = array( 'owner_id', 'customer_id', 'vehicle_id', 'parent_id', 'location_id', 'staff_id', 'amount_minor', 'cost_minor', 'quantity', 'sort_order', 'archived' );
		foreach ( $values as $key => $value ) {
			if ( in_array( $key, $allowed, true ) ) {
				continue;
			}
			$empty = in_array( $key, $zero, true ) ? 0 : ( in_array( $key, array( 'start_at', 'end_at' ), true ) ? null : ( 'data' === $key ? array() : '' ) );
			if ( $value !== $empty ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Checks the root account or a genuine package-funded booking account.
	 *
	 * @since 1.0.0
	 * @param array $account Actual existing financial account.
	 * @return bool Whether this refund may reconcile this exact account.
	 */
	private function tqh_privacy_refund_account( array $account ): bool {
		$context = $this->tqh_privacy_refund;
		if ( null === $context || $account['customer_id'] !== $context['customer_id'] ) {
			return false;
		}
		if ( $account['id'] === $context['account_id'] ) {
			return true;
		}
		$root = $this->tqh_get_record( 'financial_account', $context['account_id'] );
		if ( 'package_purchase' !== ( $root['data']['target_type'] ?? null ) || 'booking' !== ( $account['data']['target_type'] ?? null ) ) {
			return false;
		}
		$purchase   = $this->tqh_get_record( 'package_purchase', $root['parent_id'] );
		$booking    = $this->tqh_get_record( 'booking', $account['parent_id'] );
		$id         = $booking['data']['package_redemption_id'] ?? 0;
		$redemption = is_int( $id ) && 0 < $id ? $this->tqh_get_record( 'package_redemption', $id ) : null;
		return null !== $purchase && null !== $booking && null !== $redemption && $purchase['customer_id'] === $context['customer_id'] && ( $purchase['data']['financial_account_id'] ?? null ) === $root['id'] && $booking['customer_id'] === $context['customer_id'] && ( $booking['data']['financial_account_id'] ?? null ) === $account['id'] && $redemption['customer_id'] === $context['customer_id'] && $redemption['parent_id'] === $purchase['id'] && ( $redemption['data']['financial_account_id'] ?? null ) === $account['id'] && ( $redemption['data']['booking_id'] ?? null ) === $booking['id'] && ( $redemption['data']['purchase_id'] ?? null ) === $purchase['id'] && $account['currency'] === $root['currency'] && $redemption['currency'] === $root['currency'];
	}

	/**
	 * Permits only minimal writes backed by the actual current voucher refund.
	 *
	 * @since 1.0.0
	 * @param string     $type Actual domain type.
	 * @param array|null $existing Actual existing record.
	 * @param array      $values Complete proposed values.
	 * @return bool Whether the exact financial reconciliation is permitted.
	 */
	private function tqh_privacy_financial_write( string $type, ?array $existing, array $values ): bool {
		$context = $this->tqh_privacy_refund;
		if ( 'finance.offline.refund' !== $this->tqh_command || null === $context || $values['customer_id'] !== $context['customer_id'] ) {
			return false;
		}
		if ( null !== $existing && 'financial_account' === $type ) {
			return $this->tqh_privacy_refund_account( $existing ) && in_array( $values['status'], array( 'open', 'paid' ), true ) && 0 <= $values['amount_minor'] && $this->tqh_privacy_same( $existing, $values, array( 'status', 'amount_minor' ) );
		}
		if ( null !== $existing && 'voucher' === $type && $existing['id'] === $context['voucher_id'] && ! $context['voucher_written'] ) {
			$before                                      = $existing['data']['balance_minor'] ?? null;
			$after                                       = $values['data']['balance_minor'] ?? null;
			$valid                                       = is_int( $before ) && is_int( $after ) && $after > $before && $after - $before === $context['amount_minor'] && $after <= $existing['amount_minor'] && $this->tqh_privacy_same( $existing, $values, array(), array( 'balance_minor' ) );
			$this->tqh_privacy_refund['voucher_written'] = $valid;
			return $valid;
		}
		if ( null === $existing && 'voucher_restore' === $type && $context['voucher_written'] && ! $context['restore_written'] ) {
			$spend                                       = $this->tqh_get_record( 'voucher_spend', $context['spend_id'] );
			$data                                        = $values['data'];
			$valid                                       = $this->tqh_privacy_empty( $values, array( 'parent_id', 'customer_id', 'vehicle_id', 'status', 'currency', 'amount_minor', 'data' ) ) && $values['parent_id'] === $context['spend_id'] && 'applied' === $values['status'] && $values['vehicle_id'] === $spend['vehicle_id'] && $values['currency'] === $spend['currency'] && $values['amount_minor'] === $context['amount_minor'] && 5 === count( $data ) && ( $data['voucher_id'] ?? null ) === $context['voucher_id'] && ( $data['account_id'] ?? null ) === $context['account_id'] && ( $data['refund_ledger_id'] ?? null ) === $context['refund_id'] && ( $data['restored_by'] ?? null ) === $context['actor_user_id'] && is_string( $data['restored_at'] ?? null ) && TQH_Data::tqh_date( $data['restored_at'] ) === $data['restored_at'];
			$this->tqh_privacy_refund['restore_written'] = $valid;
			return $valid;
		}
		if ( null !== $existing && 'package_purchase' === $type ) {
			$root     = $this->tqh_get_record( 'financial_account', $context['account_id'] );
			$expired  = in_array( $existing['status'], array( 'active', 'awaiting_payment' ), true ) && 'expired' === $values['status'] && is_string( $existing['data']['expires_at'] ?? null ) && $existing['data']['expires_at'] <= gmdate( 'Y-m-d H:i:s' );
			$unfunded = 'active' === $existing['status'] && 'awaiting_payment' === $values['status'] && 'open' === $root['status'];
			return 'package_purchase' === ( $root['data']['target_type'] ?? null ) && $root['parent_id'] === $existing['id'] && ( $existing['data']['financial_account_id'] ?? null ) === $root['id'] && ( $expired || $unfunded ) && $this->tqh_privacy_same( $existing, $values, array( 'status' ) );
		}
		return false;
	}

	/**
	 * Allows only fixed identifier events for actual financial or removal reconciliation.
	 *
	 * @since 1.0.0
	 * @param string $event Fixed event name.
	 * @param array  $payload Proposed identifier-only payload.
	 * @param int    $subject Actual resolved customer.
	 * @return bool Whether an erased subject may retain this necessary intent.
	 */
	private function tqh_privacy_event( string $event, array $payload, int $subject ): bool {
		if ( 'finance.changed' === $event && null !== $this->tqh_privacy_refund && 'finance.offline.refund' === $this->tqh_command && 4 === count( $payload ) && 1 === ( $payload['version'] ?? null ) && ( $payload['customer_id'] ?? null ) === $subject && is_int( $payload['account_id'] ?? null ) ) {
			$account = $this->tqh_get_record( 'financial_account', $payload['account_id'] );
			return null !== $account && ( $payload['revision'] ?? null ) === $account['revision'] && $this->tqh_privacy_refund_account( $account );
		}
		if ( 'marketing.mailchimp' === $event && 'marketing.finish' === $this->tqh_command && 2 === count( $payload ) && ( $payload['customer_id'] ?? null ) === $subject && is_int( $payload['contact_id'] ?? null ) ) {
			$contact = $this->tqh_get_record( 'marketing_contact', $payload['contact_id'] );
			return null !== $contact && $contact['customer_id'] === $subject && 'remove' === ( $contact['data']['desired'] ?? null ) && 'remove' === $contact['status'] && ! isset( $contact['data']['email'] );
		}
		return false;
	}

	/**
	 * Limits removal transport to existing correlation and fixed state facts.
	 *
	 * @since 1.0.0
	 * @param string     $type Actual domain type.
	 * @param array|null $existing Actual existing row.
	 * @param array      $values Complete proposed values.
	 * @return bool Whether this is exact removal or a pre-erasure flight result.
	 */
	private function tqh_privacy_marketing_write( string $type, ?array $existing, array $values ): bool {
		if ( ! in_array( $this->tqh_command, array( 'marketing.claim', 'marketing.finish' ), true ) ) {
			return false;
		}
		if ( null !== $existing && ( 0 !== $existing['archived'] || true === ( $existing['data']['privacy_redacted'] ?? false ) ) ) {
			return false;
		}
		if ( 'marketing_contact' === $type && null !== $existing ) {
			$account = $existing['data']['account'] ?? null;
			return 'remove' === ( $values['data']['desired'] ?? null ) && ! isset( $values['data']['email'] ) && in_array( $values['status'], array( 'remove', 'removed' ), true ) && ( null === $account || ( $values['data']['account'] ?? null ) === $account ) && $this->tqh_privacy_same( $existing, $values, array( 'status' ), array( 'desired', 'email', 'account', 'flight_nonce', 'flight_until', 'provider_status' ) );
		}
		if ( 'marketing_attempt' === $type && null === $existing && 'marketing.claim' === $this->tqh_command ) {
			$contact = $this->tqh_get_record( 'marketing_contact', $values['parent_id'] );
			return null !== $contact && 0 === $contact['archived'] && true !== ( $contact['data']['privacy_redacted'] ?? false ) && $contact['customer_id'] === $values['customer_id'] && 'remove' === ( $contact['data']['desired'] ?? null ) && 'sending' === $values['status'] && 'Promotion contact synchronization' === $values['label'] && 1 === preg_match( '/^[a-f0-9]{64}$/D', $values['code'] ) && 2 === count( $values['data'] ) && 'remove' === ( $values['data']['desired'] ?? null ) && ( $values['data']['nonce'] ?? null ) === ( $contact['data']['flight_nonce'] ?? null ) && $this->tqh_privacy_empty( $values, array( 'customer_id', 'parent_id', 'code', 'status', 'label', 'data' ) );
		}
		return 'marketing_attempt' === $type && null !== $existing && 'marketing.finish' === $this->tqh_command && 'sending' === $existing['status'] && in_array( $values['status'], array( 'accepted', 'failed', 'uncertain' ), true ) && in_array( $values['data']['reason'] ?? null, array( 'mailchimp_acceptance_unconfirmed', 'contact_archived', 'contact_state_recorded', 'mailchimp_rate_limited', 'mailchimp_rejected' ), true ) && $this->tqh_privacy_same( $existing, $values, array( 'status' ), array( 'reason' ) );
	}

	/**
	 * Captures finite upper bounds before a staged erasure starts.
	 *
	 * @since 1.0.0
	 * @return array Last existing records, receipt and outbox identifiers.
	 */
	public function tqh_privacy_bounds() {
		$this->tqh_assert();
		$result = array();
		foreach ( array( 'records', 'receipts', 'outbox' ) as $table ) {
			$result[ $table ] = (int) $this->tqh_db->get_var( $this->tqh_db->prepare( 'SELECT MAX(id) FROM %i', $this->tqh_db->tqh_table( $table ) ) );
		}
		return $result;
	}

	/**
	 * Reads a bounded internal privacy cursor from fixed owned tables.
	 *
	 * Callers must authorize and filter current subject ownership before export.
	 *
	 * @since 1.0.0
	 * @param string   $table Fixed records, ledger, documents, outbox or receipts suffix.
	 * @param int      $cursor Last consumed identifier, zero initially.
	 * @param int      $limit Optional. Maximum rows, at most 100. Default 100.
	 * @param int|null $through Optional. Captured inclusive upper bound. Default null.
	 * @return array Typed rows with identifiers greater than the cursor.
	 */
	public function tqh_privacy_rows( $table, $cursor, $limit = 100, $through = null ) {
		$this->tqh_assert();
		TQH_Data::tqh_require( in_array( $table, array( 'records', 'ledger', 'documents', 'outbox', 'receipts' ), true ) && is_int( $cursor ) && 0 <= $cursor && is_int( $limit ) && 0 < $limit && 100 >= $limit && ( null === $through || ( is_int( $through ) && 0 <= $through ) ) );
		$sql = $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( $table ) . ' FROM %i WHERE id > %d', $this->tqh_db->tqh_table( $table ), $cursor );
		if ( null !== $through ) {
			$sql .= $this->tqh_db->prepare( ' AND id <= %d', $through );
		}
		$sql .= $this->tqh_db->prepare( ' ORDER BY id LIMIT %d', $limit );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $sql, ARRAY_A ) );
	}

	/**
	 * Reads one fixed-size native privacy export page without storing private session data.
	 *
	 * @since 1.0.0
	 * @param string $table Fixed records, ledger, documents, outbox or receipts suffix.
	 * @param int    $page One-based native privacy exporter page.
	 * @return array At most one hundred typed rows; the caller must filter ownership.
	 */
	public function tqh_privacy_page( $table, $page ) {
		$this->tqh_assert();
		TQH_Data::tqh_require( in_array( $table, array( 'records', 'ledger', 'documents', 'outbox', 'receipts' ), true ) && is_int( $page ) && 0 < $page && 1000000 >= $page );
		return array_map( array( $this, 'tqh_decode_row' ), $this->tqh_db->get_results( $this->tqh_db->prepare( 'SELECT ' . $this->tqh_columns( $table ) . ' FROM %i ORDER BY id LIMIT 100 OFFSET %d', $this->tqh_db->tqh_table( $table ), ( $page - 1 ) * 100 ), ARRAY_A ) );
	}

	/**
	 * Resolves historical result references while original ownership links exist.
	 *
	 * @since 1.0.0
	 * @param array $values Validated result or legacy nested receipt/outbox data.
	 * @return array Distinct actual customer identifiers, sorted numerically.
	 */
	public function tqh_privacy_subjects( array $values ) {
		$this->tqh_assert();
		$subjects = array();
		$pending  = array( $values );
		while ( array() !== $pending ) {
			$current  = array_pop( $pending );
			$captured = TQH_Command_Bus::tqh_receipt_subjects( $current );
			if ( null !== $captured ) {
				$subjects = array_merge( $subjects, $captured );
				if ( isset( $current['tqh_receipt_v1']['value_json'] ) ) {
					$pending[] = TQH_Data::tqh_decode( $current['tqh_receipt_v1']['value_json'] );
				}
				continue;
			}
			if ( 'coupon' === ( $current['type'] ?? null ) && is_array( $current['data'] ?? null ) ) {
				$subjects = array_merge( $subjects, $this->tqh_privacy_coupon_subjects( $current['data'] ) );
			}
			foreach ( array(
				'feedback_id'      => 'feedback_request',
				'reward_id'        => 'loyalty_reward',
				'link_id'          => 'access_link',
				'contact_id'       => 'marketing_contact',
				'binding_id'       => 'wc_binding',
				'spend_id'         => 'voucher_spend',
				'voucher_spend_id' => 'voucher_spend',
				'voucher_id'       => 'voucher',
			) as $key => $type ) {
				if ( isset( $current[ $key ] ) && is_int( $current[ $key ] ) && 0 < $current[ $key ] ) {
					$linked = $this->tqh_get_record( $type, $current[ $key ] );
					if ( null !== $linked && 0 < $linked['customer_id'] ) {
						$subjects[] = $linked['customer_id'];
					}
				}
			}
			if ( isset( $current['customer_id'] ) && is_int( $current['customer_id'] ) && 0 < $current['customer_id'] ) {
				$subjects[] = $current['customer_id'];
			}
			$id = $current['record_id'] ?? ( isset( $current['type'], $current['id'] ) ? $current['id'] : 0 );
			if ( is_int( $id ) && 0 < $id ) {
				$record = $this->tqh_db->get_row( $this->tqh_db->prepare( 'SELECT id,type,customer_id FROM %i WHERE id = %d', $this->tqh_db->tqh_table( 'records' ), $id ), ARRAY_A );
				if ( null !== $record ) {
					if ( 'coupon' === $record['type'] ) {
						$coupon   = $this->tqh_get_record( 'coupon', (int) $record['id'] );
						$subjects = array_merge( $subjects, $this->tqh_privacy_coupon_subjects( $coupon['data'] ) );
					}
					$subject = 'customer' === $record['type'] ? (int) $record['id'] : (int) $record['customer_id'];
					if ( 0 < $subject ) {
						$subjects[] = $subject;
					}
				}
			}
			foreach ( $current as $value ) {
				if ( is_array( $value ) ) {
					$pending[] = $value;
				}
			}
		}
		$subjects = array_values( array_unique( $subjects ) );
		sort( $subjects, SORT_NUMERIC );
		return $subjects;
	}

	/**
	 * Resolves only typed coupon eligibility against actual current customers.
	 *
	 * @since 1.0.0
	 * @param array $data Actual coupon data or an explicitly typed historical coupon snapshot.
	 * @return array Valid current customer identities, or empty for a malformed list.
	 */
	private function tqh_privacy_coupon_subjects( array $data ): array {
		$ids = $data['customer_ids'] ?? array();
		if ( ! is_array( $ids ) || ! array_is_list( $ids ) || 500 < count( $ids ) ) {
			return array();
		}
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || 0 >= $id || null === $this->tqh_get_record( 'customer', $id ) ) {
				return array();
			}
		}
		return count( array_unique( $ids ) ) === count( $ids ) ? $ids : array();
	}

	/**
	 * Redacts bounded historical command results without removing replay tombstones.
	 *
	 * @since 1.0.0
	 * @param int $customer_id Exact current subject identifier.
	 * @param int $cursor Last examined receipt identifier.
	 * @param int $through Captured upper receipt identifier.
	 * @return array Cursor, redacted count and batch completion indication.
	 */
	public function tqh_privacy_receipts( $customer_id, $cursor, $through ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( is_int( $customer_id ) && 0 < $customer_id );
		$rows     = $this->tqh_privacy_rows( 'receipts', $cursor, 100, $through );
		$redacted = 0;
		foreach ( $rows as $row ) {
			$cursor   = $row['id'];
			$subjects = TQH_Command_Bus::tqh_receipt_subjects( $row['result'] );
			$subjects = array_merge( $subjects ?? array(), $this->tqh_privacy_subjects( $row['result'] ) );
			if ( in_array( $customer_id, $subjects, true ) ) {
				$this->tqh_db->update(
					$this->tqh_db->tqh_table( 'receipts' ),
					array(
						'result' => TQH_Data::tqh_json(
							array(
								'tqh_receipt_v1' => array(
									'version'  => 1,
									'redacted' => true,
								),
							)
						),
					),
					array( 'id' => $row['id'] )
				);
				++$redacted;
			}
		}
		return array(
			'cursor'   => $cursor,
			'redacted' => $redacted,
			'done'     => 100 > count( $rows ) || $cursor >= $through,
		);
	}

	/**
	 * Redacts committed responses owned by one confirmed native account request.
	 *
	 * @since 1.0.0
	 * @param int $account_id Exact confirmed WordPress account identifier.
	 * @param int $cursor Last examined receipt identifier.
	 * @param int $through Captured finite upper receipt identifier.
	 * @return array Cursor, completion and redacted/retained counts.
	 */
	public function tqh_privacy_account_receipts( int $account_id, int $cursor, int $through ): array {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( 0 < $account_id );
		$identity = hash( 'sha256', TQH_Data::tqh_json( array( 'user', $account_id, array() ) ) );
		$rows     = $this->tqh_privacy_rows( 'receipts', $cursor, 100, $through );
		$redacted = 0;
		$retained = 0;
		foreach ( $rows as $row ) {
			$cursor = $row['id'];
			if ( true === ( $row['result']['tqh_receipt_v1']['redacted'] ?? false ) ) {
				continue;
			}
			$owned = hash_equals( $identity, $row['actor_identity'] ) || $this->tqh_privacy_account_reference( $row['result'], $account_id );
			if ( ! $owned ) {
				++$retained;
				continue;
			}
			$this->tqh_db->update(
				$this->tqh_db->tqh_table( 'receipts' ),
				array(
					'result' => TQH_Data::tqh_json(
						array(
							'tqh_receipt_v1' => array(
								'version'  => 1,
								'redacted' => true,
							),
						)
					),
				),
				array( 'id' => $row['id'] )
			);
			++$redacted;
		}
		return array(
			'cursor'   => $cursor,
			'done'     => 100 > count( $rows ) || $cursor >= $through,
			'redacted' => $redacted,
			'retained' => $retained,
		);
	}

	/**
	 * Resolves only actual account-owned personal records in legacy responses.
	 *
	 * @since 1.0.0
	 * @param array $values Actual historical result, never request-selected types.
	 * @param int   $account_id Confirmed exact account identifier.
	 * @return bool Whether a fixed personal record still belongs to that account.
	 */
	private function tqh_privacy_account_reference( array $values, int $account_id ): bool {
		if ( null !== TQH_Command_Bus::tqh_receipt_subjects( $values ) && isset( $values['tqh_receipt_v1']['value_json'] ) ) {
			$values = TQH_Data::tqh_decode( $values['tqh_receipt_v1']['value_json'] );
		}
		$pending = array( $values );
		while ( $pending ) {
			$current = array_pop( $pending );
			$type    = $current['type'] ?? '';
			$id      = $current['id'] ?? 0;
			if ( in_array( $type, array( 'access_profile', 'external_identity', 'identity_intent' ), true ) && is_int( $id ) && 0 < $id ) {
				$row = $this->tqh_get_record( $type, $id );
				if ( null !== $row && $row['owner_id'] === $account_id && 0 === $row['customer_id'] ) {
					return true;
				}
			}
			foreach ( $current as $value ) {
				if ( is_array( $value ) ) {
					$pending[] = $value;
				}
			}
		}
		return false;
	}

	/**
	 * Cancels safe unsent work while retaining uncertain or financial reconciliation.
	 *
	 * @since 1.0.0
	 * @param int $customer_id Exact current subject identifier.
	 * @param int $cursor Last examined outbox identifier.
	 * @param int $through Captured upper outbox identifier.
	 * @return array Cursor, redacted/retained counts and completion indication.
	 */
	public function tqh_privacy_outbox( $customer_id, $cursor, $through ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( is_int( $customer_id ) && 0 < $customer_id );
		$rows     = $this->tqh_privacy_rows( 'outbox', $cursor, 100, $through );
		$redacted = 0;
		$retained = 0;
		foreach ( $rows as $row ) {
			$cursor = $row['id'];
			if ( ! in_array( $customer_id, $this->tqh_privacy_subjects( array( $row['payload'], $row['result'] ) ), true ) ) {
				continue;
			}
			$removal = false;
			if ( 'marketing.mailchimp' === $row['event'] && is_int( $row['payload']['contact_id'] ?? null ) && in_array( $row['status'], array( 'pending', 'failed' ), true ) ) {
				$contact = $this->tqh_get_record( 'marketing_contact', $row['payload']['contact_id'] );
				$removal = null !== $contact && $contact['customer_id'] === $customer_id && 'remove' === ( $contact['data']['desired'] ?? null );
			}
			if ( $removal || in_array( $row['status'], array( 'processing', 'uncertain' ), true ) || 1 === preg_match( '/payment|refund|reconcil|security[._-]hold|gateway|stripe|paypal|woocommerce/i', $row['event'] ) ) {
				++$retained;
				continue;
			}
			$this->tqh_db->update(
				$this->tqh_db->tqh_table( 'outbox' ),
				array(
					'status'       => 'sent' === $row['status'] ? 'sent' : 'discarded',
					'payload'      => TQH_Data::tqh_json( array( 'redacted' => true ) ),
					'result'       => TQH_Data::tqh_json( array( 'redacted' => true ) ),
					'available_at' => null,
					'locked_until' => null,
					'worker'       => '',
					'last_error'   => '',
					'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $row['id'] )
			);
			++$redacted;
		}
		return array(
			'cursor'   => $cursor,
			'redacted' => $redacted,
			'retained' => $retained,
			'done'     => 100 > count( $rows ) || $cursor >= $through,
		);
	}

	/**
	 * Finds live metadata still referencing one exact server-owned ciphertext locator.
	 *
	 * @since 1.0.0
	 * @param string $locator Fixed-length hexadecimal storage locator.
	 * @return bool Whether an active file prevents physical deletion.
	 */
	public function tqh_privacy_storage_referenced( $locator ) {
		$this->tqh_assert();
		TQH_Data::tqh_require( is_string( $locator ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $locator ) );
		return null !== $this->tqh_db->get_var( $this->tqh_db->prepare( "SELECT id FROM %i WHERE type = 'private_file' AND archived = 0 AND data LIKE %s LIMIT 1", $this->tqh_db->tqh_table( 'records' ), '%' . $this->tqh_db->esc_like( $locator ) . '%' ) );
	}

	/**
	 * Expires old non-financial response copies while keeping permanent deduplication.
	 *
	 * Pending finance evidence is retained for deliberate reconciliation. Current
	 * domain data is unaffected; this retention applies only to historical copies.
	 *
	 * @since 1.0.0
	 * @param string $before Strict UTC cutoff, at least thirty days in the past.
	 * @param int    $cursor Last examined receipt identifier.
	 * @param int    $through Captured upper receipt identifier.
	 * @return array Cursor, retired count and completion indication.
	 */
	public function tqh_privacy_retire_receipts( $before, $cursor, $through ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( is_string( $before ) && TQH_Data::tqh_date( $before ) === $before && $before <= gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) );
		$rows    = $this->tqh_privacy_rows( 'receipts', $cursor, 100, $through );
		$retired = 0;
		foreach ( $rows as $row ) {
			$cursor = $row['id'];
			if ( $row['created_at'] >= $before || 1 === preg_match( '/payment|refund|reconcil|security[._-]hold|gateway|stripe|paypal|woocommerce/i', $row['command'] ) || ( array() === TQH_Command_Bus::tqh_receipt_subjects( $row['result'] ) && true === ( $row['result']['tqh_receipt_v1']['redacted'] ?? false ) ) ) {
				continue;
			}
			$this->tqh_db->update(
				$this->tqh_db->tqh_table( 'receipts' ),
				array(
					'result' => TQH_Data::tqh_json(
						array(
							'tqh_receipt_v1' => array(
								'version'  => 1,
								'redacted' => true,
							),
						)
					),
				),
				array( 'id' => $row['id'] )
			);
			++$retired;
		}
		return array(
			'cursor'  => $cursor,
			'retired' => $retired,
			'done'    => 100 > count( $rows ) || $cursor >= $through,
		);
	}

	/**
	 * Claims bounded eligible work without resending uncertain attempts.
	 *
	 * @since 1.0.0
	 *
	 * @param string $worker Internal worker identifier.
	 * @param int    $limit Number of intents, 1 through 100.
	 * @param int    $lease_seconds Claim duration, 10 through 3600 seconds.
	 * @return array Newly claimed delivery intents.
	 */
	public function tqh_claim_outbox( $worker, $limit, $lease_seconds ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_key( $worker );
		TQH_Data::tqh_require( is_int( $limit ) && 0 < $limit && 100 >= $limit && is_int( $lease_seconds ) && 10 <= $lease_seconds && 3600 >= $lease_seconds );
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->tqh_db->query( $this->tqh_db->prepare( "UPDATE %i SET status = 'uncertain',updated_at = %s WHERE status = 'processing' AND locked_until <= %s", $this->tqh_db->tqh_table( 'outbox' ), $now, $now ) );
		$rows    = $this->tqh_db->get_results( $this->tqh_db->prepare( "SELECT id FROM %i WHERE status IN ('pending','failed') AND available_at IS NOT NULL AND available_at <= %s ORDER BY id LIMIT %d", $this->tqh_db->tqh_table( 'outbox' ), $now, $limit ), ARRAY_A );
		$claimed = array();
		foreach ( $rows as $row ) {
			$this->tqh_db->query( $this->tqh_db->prepare( "UPDATE %i SET status = 'processing',attempts = attempts + 1,worker = %s,locked_until = %s,updated_at = %s WHERE id = %d", $this->tqh_db->tqh_table( 'outbox' ), $worker, gmdate( 'Y-m-d H:i:s', time() + $lease_seconds ), $now, $row['id'] ) );
			$items     = $this->tqh_find_outbox( array( 'id' => (int) $row['id'] ) );
			$claimed[] = $items[0];
		}
		return $claimed;
	}

	/**
	 * Records a worker's real outcome while retaining attempt history.
	 *
	 * @since 1.0.0
	 *
	 * @param array $payload Intent id, worker, status, error, result and optional next_attempt_at.
	 * @return array Updated delivery intent.
	 */
	public function tqh_finish_outbox( $payload ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( isset( $payload['id'], $payload['worker'], $payload['status'], $payload['error'], $payload['result'] ) && is_int( $payload['id'] ) && 0 < $payload['id'] );
		TQH_Data::tqh_key( $payload['worker'] );
		$rows = $this->tqh_find_outbox( array( 'id' => $payload['id'] ) );
		TQH_Data::tqh_require( 1 === count( $rows ) && hash_equals( $rows[0]['worker'], $payload['worker'] ) && in_array( $rows[0]['status'], array( 'processing', 'uncertain' ), true ) && in_array( $payload['status'], array( 'sent', 'failed', 'uncertain' ), true ) );
		TQH_Data::tqh_require( is_string( $payload['error'] ) && 1000 >= mb_strlen( $payload['error'] ) && is_array( $payload['result'] ) );
		$history   = $rows[0]['result']['history'] ?? array();
		$history[] = array(
			'attempt' => $rows[0]['attempts'],
			'status'  => $payload['status'],
			'at'      => gmdate( 'Y-m-d H:i:s' ),
			'error'   => $payload['error'],
			'result'  => $payload['result'],
		);
		$next      = TQH_Data::tqh_date( $payload['next_attempt_at'] );
		TQH_Data::tqh_require( 'failed' === $payload['status'] || null === $next );
		$this->tqh_db->update(
			$this->tqh_db->tqh_table( 'outbox' ),
			array(
				'status'       => $payload['status'],
				'available_at' => $next,
				'locked_until' => null,
				'last_error'   => $payload['error'],
				'result'       => TQH_Data::tqh_json( array( 'history' => $history ) ),
				'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $payload['id'] )
		);
		$rows = $this->tqh_find_outbox( array( 'id' => $payload['id'] ) );
		return $rows[0];
	}

	/**
	 * Explicitly makes selected unsent intents eligible again.
	 *
	 * @since 1.0.0
	 *
	 * @param array       $ids Positive delivery intent identifiers, at most 100.
	 * @param string|null $available_at Optional. UTC retry time; null means now.
	 * @return array Updated or already sent intents.
	 */
	public function tqh_retry_outbox( $ids, $available_at = null ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( is_array( $ids ) && 0 < count( $ids ) && 100 >= count( $ids ) );
		$when    = TQH_Data::tqh_date( $available_at ) ?? gmdate( 'Y-m-d H:i:s' );
		$results = array();
		foreach ( array_unique( $ids ) as $id ) {
			TQH_Data::tqh_require( is_int( $id ) && 0 < $id );
			$rows = $this->tqh_find_outbox( array( 'id' => $id ) );
			TQH_Data::tqh_require( 1 === count( $rows ) && ! in_array( $rows[0]['status'], array( 'processing', 'discarded' ), true ) );
			if ( 'sent' !== $rows[0]['status'] ) {
				$history   = $rows[0]['result']['history'] ?? array();
				$history[] = array(
					'action'       => 'retry_requested',
					'attempt'      => $rows[0]['attempts'],
					'status'       => $rows[0]['status'],
					'at'           => gmdate( 'Y-m-d H:i:s' ),
					'worker'       => $rows[0]['worker'],
					'locked_until' => $rows[0]['locked_until'],
					'error'        => $rows[0]['last_error'],
				);
				$this->tqh_db->update(
					$this->tqh_db->tqh_table( 'outbox' ),
					array(
						'status'       => 'pending',
						'available_at' => $when,
						'worker'       => '',
						'locked_until' => null,
						'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
						'result'       => TQH_Data::tqh_json( array( 'history' => $history ) ),
					),
					array( 'id' => $id )
				);
			}
			$rows      = $this->tqh_find_outbox( array( 'id' => $id ) );
			$results[] = $rows[0];
		}
		return $results;
	}

	/**
	 * Redacts bounded old terminal delivery details without losing deduplication.
	 *
	 * Sent tombstones remain sent. Expired failed work becomes discarded and
	 * cannot be claimed or deliberately retried. Uncertain, processing and
	 * pending work is untouched; its actual outcome still needs resolution.
	 *
	 * @since 1.0.0
	 * @param string $before Strict UTC cutoff, at least one day in the past.
	 * @param int    $limit Maximum terminal rows, from one through one hundred.
	 * @return array Retired count and whether more eligible rows remain.
	 */
	public function tqh_retire_outbox( $before, $limit = 100 ) {
		$this->tqh_assert( true );
		TQH_Data::tqh_require( is_string( $before ) && TQH_Data::tqh_date( $before ) === $before && $before <= gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) && is_int( $limit ) && 0 < $limit && 100 >= $limit );
		$tombstone = TQH_Data::tqh_json( array( 'redacted' => true ) );
		$rows      = $this->tqh_db->get_results(
			$this->tqh_db->prepare(
				"SELECT id,status FROM %i WHERE status IN ('sent','failed') AND NOT (status = 'failed' AND (event = 'marketing.mailchimp' OR event REGEXP 'payment|refund|reconcil|security[._-]hold|gateway|stripe|paypal|woocommerce|finance[.]changed')) AND updated_at < %s AND payload <> %s ORDER BY id LIMIT %d",
				$this->tqh_db->tqh_table( 'outbox' ),
				$before,
				$tombstone,
				$limit + 1
			),
			ARRAY_A
		);
		$more      = count( $rows ) > $limit;
		$rows      = array_slice( $rows, 0, $limit );
		$now       = gmdate( 'Y-m-d H:i:s' );
		foreach ( $rows as $row ) {
			$this->tqh_db->update(
				$this->tqh_db->tqh_table( 'outbox' ),
				array(
					'status'       => 'sent' === $row['status'] ? 'sent' : 'discarded',
					'payload'      => $tombstone,
					'available_at' => null,
					'worker'       => '',
					'locked_until' => null,
					'last_error'   => '',
					'result'       => TQH_Data::tqh_json(
						array(
							'redacted'        => true,
							'previous_status' => $row['status'],
							'redacted_at'     => $now,
						)
					),
					'updated_at'   => $now,
				),
				array( 'id' => (int) $row['id'] )
			);
		}
		return array(
			'retired'  => count( $rows ),
			'has_more' => $more,
		);
	}

	/**
	 * Reads the earliest retained hold deadline for outside-unit scheduling.
	 *
	 * @since 1.0.0
	 * @return string|null Exact UTC deadline, or no expiring held allocations.
	 */
	public function tqh_next_allocation_expiry(): ?string {
		$this->tqh_assert();
		$value = $this->tqh_db->get_var( $this->tqh_db->prepare( 'SELECT MIN(expires_at) FROM %i WHERE state = %s AND expires_at IS NOT NULL', $this->tqh_db->tqh_table( 'allocations' ), 'held' ) );
		return TQH_Data::tqh_date( $value );
	}
}
