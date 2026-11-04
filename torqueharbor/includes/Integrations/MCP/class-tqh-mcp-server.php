<?php
/**
 * Installation-owned MCP stdio protocol dispatcher.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Exposes fixed local tools without model inference or arbitrary execution.
 *
 * @since 1.0.0
 */
final class TQH_MCP_Server {

	/**
	 * Whether initialize completed.
	 *
	 * @var bool
	 */
	private bool $tqh_initialized = false;
	/**
	 * Whether the client sent initialized.
	 *
	 * @var bool
	 */
	private bool $tqh_ready = false;

	/**
	 * Handles one bounded JSON-RPC message without writing any transport output.
	 *
	 * @since 1.0.0
	 * @param array  $message Decoded complete JSON-RPC object.
	 * @param string $token Environment-supplied private credential.
	 * @return array|null Protocol response; notifications produce no response.
	 */
	public function tqh_message( array $message, #[SensitiveParameter] string $token ): ?array {
		$id = $message['id'] ?? null;
		if ( '2.0' !== ( $message['jsonrpc'] ?? null ) || ! is_string( $message['method'] ?? null ) || ( isset( $message['id'] ) && ! is_int( $id ) && ! is_string( $id ) ) || ( isset( $message['params'] ) && ! is_array( $message['params'] ) ) ) {
			return self::tqh_error( $id, -32600, 'Invalid request.' );
		}
		$method = $message['method'];
		$params = $message['params'] ?? array();
		if ( 'notifications/initialized' === $method ) {
			$this->tqh_ready = $this->tqh_initialized;
			return null;
		}
		if ( ! array_key_exists( 'id', $message ) ) {
			return null;
		}
		if ( 'ping' === $method ) {
			return array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => new stdClass(),
			);
		}
		if ( 'initialize' === $method ) {
			if ( $this->tqh_initialized || ! is_string( $params['protocolVersion'] ?? null ) || ! is_array( $params['clientInfo'] ?? null ) ) {
				return self::tqh_error( $id, -32602, 'Invalid initialization.' );
			}
			$actor = TQH_API_Credentials::tqh_authenticate( $token, true );
			if ( $actor instanceof WP_Error || self::tqh_authorized( $actor ) instanceof WP_Error ) {
				return self::tqh_error( $id, -32001, 'The current local MCP credential is unavailable.' );
			}
			$this->tqh_initialized = true;
			return array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => array(
					'protocolVersion' => in_array( $params['protocolVersion'], array( '2025-11-25', '2025-06-18' ), true ) ? $params['protocolVersion'] : '2025-11-25',
					'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
					'serverInfo'      => array(
						'name'    => 'TorqueHarbor local tools',
						'version' => '1.0.0',
					),
					'instructions'    => 'Use only this installation account. Review exact quotes and revisions before mutations. Stable idempotency keys identify one intent. Payment does not imply approval or occupancy.',
				),
			);
		}
		if ( ! $this->tqh_ready ) {
			return self::tqh_error( $id, -32002, 'Initialize this local session first.' );
		}
		$actor = TQH_API_Credentials::tqh_authenticate( $token, true );
		if ( $actor instanceof WP_Error || self::tqh_authorized( $actor ) instanceof WP_Error ) {
			return self::tqh_error( $id, -32001, 'The current local MCP credential is unavailable.' );
		}
		if ( 'tools/list' === $method ) {
			return array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => array( 'tools' => self::tqh_tools() ),
			);
		}
		if ( 'tools/call' !== $method ) {
			return self::tqh_error( $id, -32601, 'Method not found.' );
		}
		$name      = $params['name'] ?? '';
		$arguments = $params['arguments'] ?? array();
		$tools     = array_column( self::tqh_tools(), null, 'name' );
		if ( ! is_string( $name ) || ! isset( $tools[ $name ] ) || ! is_array( $arguments ) || ! is_array( $arguments['input'] ?? null ) ) {
			return self::tqh_error( $id, -32602, 'Use a listed tool and its exact input schema.' );
		}
		$write = isset( TQH_API_Operations::tqh_writes()[ $name ] );
		if ( array_diff( array_keys( $arguments ), $write ? array( 'input', 'key' ) : array( 'input' ) ) || ( $write && ( ! is_string( $arguments['key'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9._:-]{16,128}$/D', $arguments['key'] ) ) ) ) {
			return self::tqh_error( $id, -32602, 'A write requires its stable exact-intent key.' );
		}
		$result = $write ? TQH_Local_API::tqh_write( $name, $arguments['input'], $actor, $arguments['key'] ) : TQH_Local_API::tqh_read( $name, $arguments['input'], $actor );
		$failed = $result instanceof WP_Error;
		$text   = wp_json_encode(
			$failed ? array(
				'code'    => $result->get_error_code(),
				'message' => 'The current domain operation was refused. Review current authority, input and revision in TorqueHarbor.',
			) : $result,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'result'  => array(
				'content' => array(
					array(
						'type' => 'text',
						'text' => $text,
					),
				),
				'isError' => $failed,
			),
		);
	}

	/**
	 * Rechecks current MCP policy and credential even when only listing tools.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual current local MCP actor.
	 * @return array|WP_Error Current authorization or refusal.
	 */
	private static function tqh_authorized( TQH_Actor $actor ): array|WP_Error {
		return tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
				TQH_API_Credentials::tqh_guard( $unit, $actor, 'mcp.tools' );
				return array( 'authorized' => true );
			}
		);
	}

	/**
	 * Defines real fixed tools; current scopes and domains may still refuse them.
	 *
	 * @since 1.0.0
	 * @return array MCP tool definitions with honest mutation annotations.
	 */
	public static function tqh_tools(): array {
		$tools = array();
		$reads = array_keys( TQH_API_Operations::tqh_reads() );
		foreach ( array_merge( $reads, array_keys( TQH_API_Operations::tqh_writes() ) ) as $name ) {
			$read       = in_array( $name, $reads, true );
			$properties = array(
				'input' => array(
					'type'        => 'object',
					'description' => 'Exact typed domain fields documented in the installation protocol guide. Prices, actors, callbacks and SQL are never accepted as authority.',
				),
			);
			if ( ! $read ) {
				$properties['key'] = array(
					'type'      => 'string',
					'minLength' => 16,
					'maxLength' => 128,
					'pattern'   => '^[A-Za-z0-9._:-]+$',
				);
			}
			if ( 'quotes.prepare' === $name ) {
				$properties['input'] = array(
					'type'                 => 'object',
					'properties'           => array(
						'selection' => array(
							'type'        => 'object',
							'description' => 'Exact current service, customer, vehicle, location, address and time choices. Actor, prices and provider credentials are never accepted.',
						),
					),
					'required'             => array( 'selection' ),
					'additionalProperties' => false,
				);
			}
			if ( 'payments.run' === $name ) {
				$properties['input'] = array(
					'type'                 => 'object',
					'properties'           => array(
						'operation_id' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'return_url'   => array(
							'type'   => 'string',
							'format' => 'uri',
						),
						'cancel_url'   => array(
							'type'   => 'string',
							'format' => 'uri',
						),
					),
					'required'             => array( 'operation_id', 'return_url' ),
					'additionalProperties' => false,
				);
			}
			$tools[] = array(
				'name'        => $name,
				'description' => 'quotes.prepare' === $name ? 'Prepare current mobile address and travel pricing outside transactions. May send the selected address to the configured Maps provider. Then call quotes.create with the exact returned payload and keep that payload and create key unchanged on uncertain retries. Preparation itself reserves no time or money.' : ( $read ? 'Read authorized current ' : 'Execute the existing guarded ' ) . $name . ' operation. Actual account capabilities, ownership, current revisions and credential scopes are mandatory.',
				'inputSchema' => array(
					'type'                 => 'object',
					'properties'           => $properties,
					'required'             => $read ? array( 'input' ) : array( 'input', 'key' ),
					'additionalProperties' => false,
				),
				'annotations' => array(
					'readOnlyHint'    => $read,
					'destructiveHint' => ! $read,
					'idempotentHint'  => ! in_array( $name, array( 'payments.run', 'quotes.prepare' ), true ),
					'openWorldHint'   => 'quotes.prepare' === $name,
				),
			);
		}
		return $tools;
	}

	/**
	 * Constructs a safe protocol error without paths, tokens or exception data.
	 *
	 * @since 1.0.0
	 * @param mixed  $id Valid request identity or null.
	 * @param int    $code Protocol error number.
	 * @param string $message Fixed safe protocol message.
	 * @return array JSON-RPC error response.
	 */
	private static function tqh_error( mixed $id, int $code, string $message ): array {
		return array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'error'   => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}
}
