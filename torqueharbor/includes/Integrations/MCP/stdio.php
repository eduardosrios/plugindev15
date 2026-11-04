<?php
/**
 * CLI-only installation-owned MCP stdio entrypoint.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit;
}

/**
 * Runs newline-delimited JSON-RPC without printing bootstrap or error details.
 *
 * @since 1.0.0
 * @return int Process exit status.
 */
function tqh_mcp_stdio(): int {
	$root  = getenv( 'TQH_WORDPRESS_ROOT' );
	$token = getenv( 'TQH_MCP_TOKEN' );
	if ( 80300 > PHP_VERSION_ID || 80400 <= PHP_VERSION_ID || ! is_string( $root ) || ! is_string( $token ) || 1 !== preg_match( '/^tqh_[a-f0-9]{32}_[a-f0-9]{64}$/D', $token ) || false === realpath( $root ) || ! is_file( realpath( $root ) . DIRECTORY_SEPARATOR . 'wp-load.php' ) ) {
		tqh_mcp_emit( "TorqueHarbor MCP requires PHP 8.3, the local WordPress root and a private scoped MCP credential.\n", true );
		return 1;
	}
	$buffer = ob_get_level();
	ob_start();
	try {
		// The installation owner supplies this local path, never a tool argument.
		require realpath( $root ) . DIRECTORY_SEPARATOR . 'wp-load.php';
	} catch ( Throwable $error ) {
		while ( ob_get_level() > $buffer ) {
			ob_end_clean();
		}
		tqh_mcp_emit( "The local TorqueHarbor installation could not be loaded.\n", true );
		return 1;
	}
	while ( ob_get_level() > $buffer ) {
		ob_end_clean();
	}
	defined( 'ABSPATH' ) || exit( 1 );
	if ( ! class_exists( 'TQH_MCP_Server' ) || ! class_exists( 'TQH_API_Credentials' ) ) {
		tqh_mcp_emit( "Enable the installed TorqueHarbor local API and MCP modules before connecting.\n", true );
		return 1;
	}
	$server = new TQH_MCP_Server();
	$line   = fgets( STDIN, 1048578 );
	while ( false !== $line ) {
		if ( 1048576 < strlen( $line ) || ( ! str_ends_with( $line, "\n" ) && ! feof( STDIN ) ) ) {
			tqh_mcp_emit( "{\"jsonrpc\":\"2.0\",\"id\":null,\"error\":{\"code\":-32600,\"message\":\"Message exceeds the local limit.\"}}\n" );
			return 1;
		}
		if ( '' === trim( $line ) ) {
			$line = fgets( STDIN, 1048578 );
			continue;
		}
		ob_start();
		try {
			$message = json_decode( $line, true, 64, JSON_THROW_ON_ERROR );
			if ( ! is_array( $message ) || array_is_list( $message ) ) {
				$response = array(
					'jsonrpc' => '2.0',
					'id'      => null,
					'error'   => array(
						'code'    => -32600,
						'message' => 'Invalid request.',
					),
				);
			} else {
				$response = $server->tqh_message( $message, $token );
			}
		} catch ( JsonException $error ) {
			$response = array(
				'jsonrpc' => '2.0',
				'id'      => null,
				'error'   => array(
					'code'    => -32700,
					'message' => 'Parse error.',
				),
			);
		} catch ( Throwable $error ) {
			$response = array(
				'jsonrpc' => '2.0',
				'id'      => null,
				'error'   => array(
					'code'    => -32603,
					'message' => 'The local operation could not be completed. Review the installation status.',
				),
			);
		}
		while ( ob_get_level() > $buffer ) {
			ob_end_clean();
		}
		if ( null !== $response ) {
			tqh_mcp_emit( wp_json_encode( $response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
			fflush( STDOUT );
		}
		$line = fgets( STDIN, 1048578 );
	}
	return 0;
}

/**
 * Writes only to the explicit local stdio protocol pipes.
 *
 * @since 1.0.0
 * @param string $bytes Safe protocol or fixed setup message bytes.
 * @param bool   $stderr Whether this is a fixed setup error.
 * @return void
 */
function tqh_mcp_emit( string $bytes, bool $stderr = false ): void {
	fprintf( $stderr ? STDERR : STDOUT, '%s', $bytes );
}

exit( (int) tqh_mcp_stdio() );
