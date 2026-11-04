<?php
/**
 * Durable switches for the actual local calendar, API and MCP protocols.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads current switches in the same unit as protected data or mutations.
 *
 * @since 1.0.0
 */
final class TQH_Protocol_Policy {

	/**
	 * Returns the exact safe default policy.
	 *
	 * @since 1.0.0
	 * @return array Explicit disabled defaults.
	 */
	public static function tqh_defaults(): array {
		return array(
			'calendar_enabled'    => false,
			'api_enabled'         => false,
			'mcp_enabled'         => false,
			'attachments_enabled' => false,
			'qr_enabled'          => false,
		);
	}

	/**
	 * Resolves the actual current singleton without inventing a persisted row.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @return array Actual identity/revision and typed policy.
	 */
	public static function tqh_current( TQH_Unit_Of_Work $unit ): array {
		$rows = $unit->tqh_find_records(
			'protocol_policy',
			array(
				'code'     => 'default',
				'archived' => 0,
			),
			2
		);
		TQH_Data::tqh_require( 2 > count( $rows ) );
		if ( array() === $rows ) {
			return array(
				'id'       => 0,
				'revision' => 0,
				'data'     => self::tqh_defaults(),
			);
		}
		$row = $rows[0];
		self::tqh_validate( $row['data'] );
		return $row;
	}

	/**
	 * Validates exact real switches and their dependency relationships.
	 *
	 * @since 1.0.0
	 * @param array $data Typed complete policy.
	 * @return array Validated policy.
	 */
	public static function tqh_validate( array $data ): array {
		TQH_API_Values::tqh_shape( $data, array_keys( self::tqh_defaults() ) );
		foreach ( $data as $value ) {
			TQH_Data::tqh_require( is_bool( $value ) );
		}
		TQH_Data::tqh_require( ( ! $data['mcp_enabled'] || $data['api_enabled'] ) && ( $data['calendar_enabled'] || ( ! $data['qr_enabled'] && ! $data['attachments_enabled'] ) ) );
		return $data;
	}

	/**
	 * Saves switches only through actual settings authority and current revision.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing write guard.
	 * @param array            $payload Exact identity/revision/policy.
	 * @param TQH_Actor        $actor Actual plugin administrator.
	 * @return array Actual safe saved policy identity.
	 */
	public static function tqh_save( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && $actor->tqh_can( 'tqh_manage_settings' ) );
		TQH_API_Values::tqh_shape( $payload, array( 'id', 'revision', 'policy' ) );
		$current = self::tqh_current( $unit );
		TQH_Data::tqh_require( TQH_API_Values::tqh_integer( $payload['id'] ) === $current['id'] && TQH_API_Values::tqh_integer( $payload['revision'] ) === $current['revision'] && is_array( $payload['policy'] ) );
		$values = array(
			'code'   => 'default',
			'status' => 'active',
			'data'   => self::tqh_validate( $payload['policy'] ),
		);
		if ( 0 < $current['id'] ) {
			$values['id'] = $current['id'];
		}
		$row = $unit->tqh_save_record( 'protocol_policy', $values, 0 < $current['id'] ? $current['revision'] : null );
		return array(
			'id'       => $row['id'],
			'revision' => $row['revision'],
			'status'   => 'complete',
		);
	}
}
