<?php
/**
 * Owned transactional domain schema.
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Installs the initial versioned InnoDB schema without erasing user data.
 *
 * @since 1.0.0
 */
final class TQH_Schema {
	/**
	 * Lists every table participating in domain commands.
	 *
	 * @since 1.0.0
	 *
	 * @return array Owned table suffixes.
	 */
	public static function tqh_tables() {
		return array( 'records', 'allocations', 'ledger', 'documents', 'sequences', 'scheduler_guard', 'receipts', 'outbox' );
	}

	/**
	 * Creates the initial tables and verifies their transactional preconditions.
	 *
	 * @since 1.0.0
	 *
	 * @return true|WP_Error True after verified installation, otherwise a safe failure.
	 */
	public static function tqh_install() {
		$connection = null;
		try {
			$connection  = new TQH_Connection();
			$definitions = array(
				'records'         => "id bigint unsigned NOT NULL AUTO_INCREMENT,
					type varchar(80) NOT NULL, owner_id bigint unsigned NOT NULL DEFAULT 0, customer_id bigint unsigned NOT NULL DEFAULT 0,
					vehicle_id bigint unsigned NOT NULL DEFAULT 0, parent_id bigint unsigned NOT NULL DEFAULT 0,
					location_id bigint unsigned NOT NULL DEFAULT 0, staff_id bigint unsigned NOT NULL DEFAULT 0,
					status varchar(80) NOT NULL DEFAULT 'draft', code varchar(191) NOT NULL DEFAULT '', label varchar(255) NOT NULL DEFAULT '',
					start_at datetime NULL, end_at datetime NULL, amount_minor bigint NOT NULL DEFAULT 0, cost_minor bigint NOT NULL DEFAULT 0,
					currency char(3) NOT NULL DEFAULT '', quantity bigint unsigned NOT NULL DEFAULT 0, sort_order bigint NOT NULL DEFAULT 0,
					revision bigint unsigned NOT NULL DEFAULT 1, archived tinyint unsigned NOT NULL DEFAULT 0,
					data longtext NOT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL,
					PRIMARY KEY (id), KEY type_owner (type,owner_id), KEY customer (customer_id,type), KEY vehicle (vehicle_id), KEY parent (parent_id),
					KEY type_status (type,status), KEY location_time (location_id,start_at,end_at), KEY staff_time (staff_id,start_at,end_at), KEY record_code (type,code)",
				'allocations'     => 'id bigint unsigned NOT NULL AUTO_INCREMENT, record_id bigint unsigned NOT NULL,
					resource_type varchar(80) NOT NULL, resource_id bigint unsigned NOT NULL, group_key varchar(80) NOT NULL,
					start_at datetime NOT NULL, end_at datetime NOT NULL, units bigint unsigned NOT NULL, state varchar(80) NOT NULL,
					expires_at datetime NULL, revision bigint unsigned NOT NULL DEFAULT 1,
					PRIMARY KEY (id), KEY resource_interval (resource_type,resource_id,start_at,end_at), KEY record_id (record_id), KEY allocation_group (group_key), KEY state_expiry (state,expires_at)',
				'ledger'          => "id bigint unsigned NOT NULL AUTO_INCREMENT, record_id bigint unsigned NOT NULL, kind varchar(80) NOT NULL,
					direction varchar(8) NOT NULL, amount_minor bigint unsigned NOT NULL, currency char(3) NOT NULL,
					provider varchar(80) NOT NULL DEFAULT '', provider_reference varchar(191) NOT NULL DEFAULT '',
					operation_key char(64) NOT NULL, payload_digest char(64) NOT NULL, data longtext NOT NULL, created_at datetime NOT NULL,
					PRIMARY KEY (id), UNIQUE KEY operation_identity (operation_key), KEY record_id (record_id), KEY provider_reference (provider,provider_reference)",
				'documents'       => 'id bigint unsigned NOT NULL AUTO_INCREMENT, record_id bigint unsigned NOT NULL, kind varchar(80) NOT NULL,
					sequence bigint unsigned NOT NULL, number varchar(191) NOT NULL, revision bigint unsigned NOT NULL DEFAULT 1,
					currency char(3) NOT NULL, total_minor bigint NOT NULL, snapshot longtext NOT NULL, issued_at datetime NOT NULL,
					PRIMARY KEY (id), UNIQUE KEY document_sequence (kind,sequence), UNIQUE KEY document_number (number), KEY record_id (record_id)',
				'sequences'       => 'kind varchar(80) NOT NULL, next_value bigint unsigned NOT NULL DEFAULT 1, PRIMARY KEY (kind)',
				'scheduler_guard' => 'id tinyint unsigned NOT NULL, PRIMARY KEY (id)',
				'receipts'        => 'id bigint unsigned NOT NULL AUTO_INCREMENT, command_identity char(64) NOT NULL,
					actor_identity char(64) NOT NULL, command varchar(80) NOT NULL, key_digest char(64) NOT NULL,
					payload_digest char(64) NOT NULL, result longtext NOT NULL, created_at datetime NOT NULL,
					PRIMARY KEY (id), UNIQUE KEY command_identity (command_identity)',
				'outbox'          => "id bigint unsigned NOT NULL AUTO_INCREMENT, event varchar(80) NOT NULL, dedupe_key char(64) NOT NULL,
					payload longtext NOT NULL, payload_digest char(64) NOT NULL, status varchar(20) NOT NULL DEFAULT 'pending',
					attempts bigint unsigned NOT NULL DEFAULT 0, available_at datetime NULL, worker varchar(80) NOT NULL DEFAULT '',
					locked_until datetime NULL, last_error text NOT NULL, result longtext NOT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL,
					PRIMARY KEY (id), UNIQUE KEY event_identity (dedupe_key), KEY dispatch (status,available_at), KEY lease (locked_until)",
			);
			foreach ( $definitions as $suffix => $definition ) {
				// Definitions are fixed authored DDL; only the owned table identifier varies.
				$statement = $connection->prepare( 'CREATE TABLE IF NOT EXISTS %i ', $connection->tqh_table( $suffix ) );
				$connection->query( $statement . '(' . $definition . ') ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
			}
			$connection->query( $connection->prepare( 'INSERT IGNORE INTO %i (id) VALUES (1)', $connection->tqh_table( 'scheduler_guard' ) ) );
			$connection->tqh_verify_schema();
			$connection->tqh_begin();
			$connection->query( 'COMMIT' );
			update_option( 'tqh_schema_version', TQH_VERSION, false );
			return true;
		} catch ( TQH_Domain_Exception $error ) {
			if ( $connection instanceof TQH_Connection ) {
				$connection->tqh_abort();
			}
			return new WP_Error( $error->tqh_category(), $error->getMessage() );
		} finally {
			if ( $connection instanceof TQH_Connection ) {
				$connection->tqh_close();
			}
		}
	}
}
