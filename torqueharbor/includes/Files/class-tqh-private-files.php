<?php
/**
 * Authenticated evidence storage with encrypted public-directory bytes.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores encrypted evidence and serves plaintext only after current ownership checks.
 *
 * @since 1.0.0
 */
final class TQH_Private_Files {
	/**
	 * Maximum individual evidence size, four mebibytes.
	 *
	 * @since 1.0.0
	 * @var int
	 */
	private const TQH_MAX_BYTES = 4194304;

	/**
	 * Initialized shared services.
	 *
	 * @since 1.0.0
	 * @var TQH_Plugin|null
	 */
	private static $tqh_plugin = null;

	/**
	 * Registers upload and authenticated delivery boundaries.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Active shared services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ) {
		self::$tqh_plugin = $plugin;
		add_action( 'tqh_register_commands', array( __CLASS__, 'tqh_register_commands' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'tqh_register_routes' ) );
		add_action( 'admin_post_tqh_private_file', array( __CLASS__, 'tqh_download' ) );
	}

	/**
	 * Registers only metadata attachment inside the guarded transaction.
	 *
	 * @since 1.0.0
	 * @param TQH_Command_Bus $bus Guarded dispatcher.
	 */
	public static function tqh_register_commands( TQH_Command_Bus $bus ) {
		$bus->tqh_register( 'files.attach', array( __CLASS__, 'tqh_attach' ), array( __CLASS__, 'tqh_authorize_actor' ) );
	}

	/**
	 * Validates current customer/vehicle ownership and attaches prepared ciphertext.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Guarded current state.
	 * @param array            $payload Internally prepared storage metadata, never raw file paths.
	 * @param TQH_Actor        $actor Trusted requesting identity.
	 * @return array Saved private evidence metadata.
	 * @throws TQH_Domain_Exception When the link, purpose or metadata is invalid.
	 */
	public static function tqh_attach( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ) {
		if ( array_diff( array_keys( $payload ), array( 'customer_id', 'vehicle_id', 'purpose', 'filename', 'mime', 'bytes', 'sha256', 'storage_id', 'field_scope', 'work_order_id', 'rental_id' ) ) || ! isset( $payload['filename'], $payload['mime'], $payload['bytes'], $payload['sha256'], $payload['storage_id'], $payload['purpose'] ) || ! is_int( $payload['bytes'] ) || 0 >= $payload['bytes'] || self::TQH_MAX_BYTES < $payload['bytes'] || ! is_string( $payload['sha256'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $payload['sha256'] ) || ! is_string( $payload['storage_id'] ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $payload['storage_id'] ) || ! in_array( $payload['mime'], array( 'application/pdf', 'image/jpeg', 'image/png', 'image/webp' ), true ) || ! in_array( $payload['purpose'], array( 'license', 'vehicle_photo', 'diagnostic', 'agreement', 'custom_field' ), true ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_file_metadata', TQH_Guarded_Messages::tqh_get( 'The prepared evidence file is invalid.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$customer_id = TQH_Customers::tqh_optional_id( $payload, 'customer_id' );
		$vehicle_id  = TQH_Customers::tqh_optional_id( $payload, 'vehicle_id' );
		$customer    = 0 < $customer_id ? $unit->tqh_get_record( 'customer', $customer_id ) : null;
		if ( null === $customer || ! self::tqh_can_upload_in_unit( $unit, $payload, $actor ) ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_file_customer', TQH_Guarded_Messages::tqh_get( 'Choose an active customer profile that you can manage.', 'torqueharbor' ), array( 'status' => 403 ) );
		}

		$filename = TQH_Customers::tqh_text( $payload['filename'], 200 );
		if ( '' === $filename ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_file_name', TQH_Guarded_Messages::tqh_get( 'The evidence filename is invalid.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		return $unit->tqh_save_record(
			'private_file',
			array(
				'customer_id' => $customer_id,
				'vehicle_id'  => $vehicle_id,
				'owner_id'    => $customer['owner_id'],
				'code'        => $payload['purpose'],
				'label'       => $filename,
				'status'      => 'active',
				'data'        => array(
					'filename'      => $filename,
					'mime'          => $payload['mime'],
					'bytes'         => $payload['bytes'],
					'sha256'        => $payload['sha256'],
					'storage_id'    => $payload['storage_id'],
					'uploaded_by'   => $actor->tqh_user_id(),
					'field_scope'   => $payload['field_scope'] ?? '',
					'work_order_id' => $payload['work_order_id'] ?? 0,
					'rental_id'     => $payload['rental_id'] ?? 0,
				),
			)
		);
	}

	/**
	 * Registers the authenticated multipart evidence endpoint.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_routes() {
		register_rest_route(
			'torqueharbor/v1',
			'/private-files',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'tqh_rest_upload' ),
				'permission_callback' => array( 'TQH_Customers', 'tqh_rest_permission' ),
			)
		);
	}

	/**
	 * Encrypts a validated real HTTP upload before attaching its metadata.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Authenticated multipart upload and link fields.
	 * @return array|WP_Error Public evidence metadata or safe upload failure.
	 */
	public static function tqh_rest_upload( WP_REST_Request $request ) {
		return self::tqh_upload_for_actor( $request, TQH_Actor::tqh_current_user() );
	}

	/**
	 * Processes a real upload for an enclosing server-authorized form actor.
	 *
	 * This helper has no separate public route. Guest callers must establish
	 * their expiring scoped token before constructing the trusted actor.
	 *
	 * @since 1.0.0
	 * @param WP_REST_Request $request Actual multipart upload request.
	 * @param TQH_Actor       $actor Actual user or server-verified guest-form actor.
	 * @return array|WP_Error Current linked metadata or safe upload failure.
	 */
	public static function tqh_upload_for_actor( WP_REST_Request $request, TQH_Actor $actor ) {
		$key    = $request->get_header( 'x-tqh-idempotency-key' );
		$files  = $request->get_file_params();
		$fields = $request->get_body_params();
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-zA-Z0-9_-]{16,128}$/D', $key ) || ! is_array( $fields ) || array_diff( array_keys( $fields ), array( 'customer_id', 'vehicle_id', 'purpose', 'field_scope', 'work_order_id', 'rental_id' ) ) || ! isset( $files['file'] ) || 1 !== count( $files ) || ! is_array( $files['file'] ) ) {
			return new WP_Error( 'tqh_file_request', TQH_Guarded_Messages::tqh_get( 'Choose one evidence file and a valid request identifier.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$file = $files['file'];
		if ( ! isset( $file['error'], $file['tmp_name'], $file['name'] ) || UPLOAD_ERR_OK !== $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_string( $file['name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'tqh_file_upload', TQH_Guarded_Messages::tqh_get( 'The file upload did not complete. Choose the file again.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$bytes = filesize( $file['tmp_name'] );
		if ( false === $bytes || 0 >= $bytes || self::TQH_MAX_BYTES < $bytes ) {
			return new WP_Error( 'tqh_file_size', TQH_Guarded_Messages::tqh_get( 'Choose a nonempty evidence file no larger than 4 MiB.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$mime     = ( new finfo( FILEINFO_MIME_TYPE ) )->file( $file['tmp_name'] );
		$filename = sanitize_file_name( $file['name'] );
		$checked  = wp_check_filetype_and_ext(
			$file['tmp_name'],
			$filename,
			array(
				'pdf'          => 'application/pdf',
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'webp'         => 'image/webp',
			)
		);
		if ( ! is_string( $mime ) || empty( $checked['type'] ) || $mime !== $checked['type'] || '' === $filename ) {
			return new WP_Error( 'tqh_file_type', TQH_Guarded_Messages::tqh_get( 'Choose a PDF, JPEG, PNG or WebP evidence file.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		if ( ! isset( $fields['purpose'] ) || ! in_array( $fields['purpose'], array( 'license', 'vehicle_photo', 'diagnostic', 'agreement', 'custom_field' ), true ) || ! mb_check_encoding( $filename, 'UTF-8' ) || 200 < mb_strlen( $filename, 'UTF-8' ) ) {
			return new WP_Error( 'tqh_file_purpose', TQH_Guarded_Messages::tqh_get( 'Choose an evidence purpose and a filename no longer than 200 characters.', 'torqueharbor' ), array( 'status' => 400 ) );
		}
		$payload = array(
			'purpose'     => isset( $fields['purpose'] ) ? $fields['purpose'] : '',
			'filename'    => $filename,
			'mime'        => $mime,
			'bytes'       => $bytes,
			'field_scope' => $fields['field_scope'] ?? '',
		);
		foreach ( array( 'customer_id', 'vehicle_id', 'work_order_id', 'rental_id' ) as $field ) {
			if ( isset( $fields[ $field ] ) && is_string( $fields[ $field ] ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', $fields[ $field ] ) ) {
				$payload[ $field ] = (int) $fields[ $field ];
			} elseif ( 'customer_id' === $field || isset( $fields[ $field ] ) ) {
				return new WP_Error( 'tqh_file_link', TQH_Guarded_Messages::tqh_get( 'Choose a valid customer and optional vehicle.', 'torqueharbor' ), array( 'status' => 400 ) );
			}
		}
		$allowed = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static fn( TQH_Unit_Of_Work $unit ): array => array( 'allowed' => self::tqh_can_upload_in_unit( $unit, $payload, $actor ) )
		);
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}
		if ( true !== ( $allowed['allowed'] ?? false ) ) {
			return new WP_Error( 'tqh_file_forbidden', TQH_Guarded_Messages::tqh_get( 'You cannot attach evidence to this customer.', 'torqueharbor' ), array( 'status' => 403 ) );
		}
		$plain = self::tqh_filesystem()->get_contents( $file['tmp_name'] );
		if ( false === $plain || strlen( $plain ) !== $bytes ) {
			return new WP_Error( 'tqh_file_read', TQH_Guarded_Messages::tqh_get( 'The uploaded evidence could not be read.', 'torqueharbor' ), array( 'status' => 500 ) );
		}
		$storage = self::tqh_store( $plain, $key, $payload, $actor );
		if ( is_wp_error( $storage ) ) {
			return $storage;
		}
		$payload['sha256']     = hash( 'sha256', $plain );
		$payload['storage_id'] = $storage;
		$result                = self::$tqh_plugin->tqh_commands()->tqh_execute( 'files.attach', $payload, $actor, $key );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		unset( $result['data']['storage_id'], $result['data']['sha256'] );
		if ( 0 < $actor->tqh_user_id() ) {
			$result['download_url'] = self::tqh_download_url( $result['id'] );
		}
		return $result;
	}

	/**
	 * Authorizes only the actual enclosing upload purpose and current links.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent or guarded unit.
	 * @param array            $payload Prepared customer, vehicle, scope and job metadata.
	 * @param TQH_Actor        $actor Actual requesting actor.
	 * @return bool Whether this exact evidence upload is currently authorized.
	 */
	private static function tqh_can_upload_in_unit( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): bool {
		$customer_id = TQH_Customers::tqh_optional_id( $payload, 'customer_id' );
		$vehicle_id  = TQH_Customers::tqh_optional_id( $payload, 'vehicle_id' );
		$job_id      = TQH_Customers::tqh_optional_id( $payload, 'work_order_id' );
		$rental_id   = TQH_Customers::tqh_optional_id( $payload, 'rental_id' );
		$scope       = $payload['field_scope'] ?? '';
		if ( ! in_array( $scope, array( '', 'profile', 'booking', 'driver' ), true ) || ( '' !== $scope && 'custom_field' !== $payload['purpose'] ) || ( 0 < $job_id && 0 < $rental_id ) ) {
			return false;
		}
		$customer = 0 < $customer_id ? $unit->tqh_get_record( 'customer', $customer_id ) : null;
		$vehicle  = 0 < $vehicle_id ? $unit->tqh_get_record( 'vehicle', $vehicle_id ) : null;
		$company  = null !== $vehicle && 0 === $vehicle['customer_id'] && 'company' === ( $vehicle['data']['ownership'] ?? '' );
		$staging  = 'driver' === $scope && 'custom_field' === $payload['purpose'] && $company && true === ( $vehicle['data']['rentable'] ?? false );
		if ( null === $customer || 0 !== $customer['archived'] || ( 0 < $vehicle_id && ( null === $vehicle || 0 !== $vehicle['archived'] || ( $vehicle['customer_id'] !== $customer_id && ! $staging && ! ( 0 < $rental_id && $company ) ) ) ) ) {
			return false;
		}
		if ( 0 < $rental_id ) {
			$rental = $unit->tqh_get_record( 'rental', $rental_id );
			return '' === $scope && $company && in_array( $payload['purpose'], array( 'vehicle_photo', 'diagnostic' ), true ) && in_array( $payload['mime'] ?? '', array( 'image/jpeg', 'image/png', 'image/webp' ), true ) && null !== $rental && 0 === $rental['archived'] && in_array( $rental['status'], array( 'scheduled', 'started', 'returned' ), true ) && $rental['customer_id'] === $customer_id && $rental['vehicle_id'] === $vehicle_id && ( self::tqh_owns_customer( $customer, $actor ) || $actor->tqh_can( 'tqh_manage_rentals' ) );
		}
		if ( 0 < $job_id ) {
			if ( '' !== $scope || ! in_array( $payload['purpose'], array( 'diagnostic', 'vehicle_photo' ), true ) || ! class_exists( 'TQH_Work_Orders', false ) || ! method_exists( 'TQH_Work_Orders', 'tqh_can_upload_evidence_in_unit' ) ) {
				return false;
			}
			$job = $unit->tqh_get_record( 'work_order', $job_id );
			return null !== $job && $job['customer_id'] === $customer_id && 0 < $vehicle_id && $job['vehicle_id'] === $vehicle_id && TQH_Work_Orders::tqh_can_upload_evidence_in_unit( $unit, $job, $actor );
		}
		return self::tqh_owns_customer( $customer, $actor ) || ( 'custom_field' === $payload['purpose'] && ( ( 'booking' === $scope && $actor->tqh_can( 'tqh_manage_bookings' ) ) || ( 'driver' === $scope && $actor->tqh_can( 'tqh_manage_rentals' ) ) ) );
	}

	/**
	 * Uses WordPress direct filesystem methods for local binary evidence operations.
	 *
	 * @since 1.0.0
	 * @return WP_Filesystem_Direct Local filesystem transport; no credential prompts.
	 */
	private static function tqh_filesystem() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		return new WP_Filesystem_Direct( null );
	}
	/**
	 * Creates or reads the persistent encryption key without silently rotating it.
	 *
	 * @since 1.0.0
	 * @return string|WP_Error Raw AES-256 key or a recoverable storage error.
	 */
	private static function tqh_key() {
		$value = get_option( 'tqh_private_file_key', null );
		if ( null === $value ) {
			add_option( 'tqh_private_file_key', bin2hex( random_bytes( 32 ) ), '', false );
			$value = get_option( 'tqh_private_file_key', null );
		}
		$key = is_string( $value ) && 64 === strlen( $value ) && ctype_xdigit( $value ) ? hex2bin( $value ) : false;
		return false !== $key && 32 === strlen( $key ) ? $key : new WP_Error( 'tqh_file_key', TQH_Guarded_Messages::tqh_get( 'Private evidence storage needs its original encryption key. Restore the site backup before retrying.', 'torqueharbor' ), array( 'status' => 503 ) );
	}

	/**
	 * Resolves the fixed encrypted-evidence directory without trusting client paths.
	 *
	 * @since 1.0.0
	 * @return string|WP_Error Absolute directory or upload-configuration failure.
	 */
	private static function tqh_directory() {
		$uploads = wp_upload_dir( null, false );
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return new WP_Error( 'tqh_file_directory', TQH_Guarded_Messages::tqh_get( 'Private evidence storage is unavailable. Check the WordPress uploads directory.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		$directory = trailingslashit( $uploads['basedir'] ) . 'torqueharbor-evidence';
		return is_dir( $directory ) || wp_mkdir_p( $directory ) ? $directory : new WP_Error( 'tqh_file_directory', TQH_Guarded_Messages::tqh_get( 'Private evidence storage could not be created.', 'torqueharbor' ), array( 'status' => 503 ) );
	}

	/**
	 * Stores authenticated ciphertext under a stable retry-bound opaque locator.
	 *
	 * @since 1.0.0
	 * @param string    $plain Validated file contents.
	 * @param string    $request_key Stable upload request identity.
	 * @param array     $metadata Validated customer link and file facts.
	 * @param TQH_Actor $actor Authenticated requesting identity.
	 * @return string|WP_Error Opaque storage locator or storage failure.
	 */
	private static function tqh_store( $plain, $request_key, array $metadata, TQH_Actor $actor ) {
		$key       = self::tqh_key();
		$directory = self::tqh_directory();
		if ( is_wp_error( $key ) || is_wp_error( $directory ) ) {
			return is_wp_error( $key ) ? $key : $directory;
		}
		$hash       = hash( 'sha256', $plain );
		$storage_id = hash_hmac( 'sha256', wp_json_encode( array( $actor->tqh_identity(), $request_key, $metadata, $hash ) ), $key );
		$path       = $directory . '/' . $storage_id . '.tqh';
		if ( is_file( $path ) ) {
			$existing = self::tqh_read( $storage_id );
			return is_string( $existing ) && hash_equals( $hash, hash( 'sha256', $existing ) ) ? $storage_id : new WP_Error( 'tqh_file_collision', TQH_Guarded_Messages::tqh_get( 'The saved evidence could not be verified. Restore the original file before retrying.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'TorqueHarbor evidence v1', 16 );
		if ( false === $cipher ) {
			return new WP_Error( 'tqh_file_encrypt', TQH_Guarded_Messages::tqh_get( 'The evidence file could not be protected.', 'torqueharbor' ), array( 'status' => 500 ) );
		}
		$filesystem = self::tqh_filesystem();
		$temporary  = $directory . '/' . $storage_id . '-' . bin2hex( random_bytes( 16 ) ) . '.tmp.tqh';
		$envelope   = 'TQH1' . $iv . $tag . $cipher;
		if ( ! $filesystem->put_contents( $temporary, $envelope, 0600 ) || $envelope !== $filesystem->get_contents( $temporary ) ) {
			$filesystem->delete( $temporary, false );
			return new WP_Error( 'tqh_file_write', TQH_Guarded_Messages::tqh_get( 'The protected evidence could not be saved completely. Restore storage space before retrying.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		$moved = $filesystem->move( $temporary, $path, false );
		if ( ! $moved ) {
			$filesystem->delete( $temporary, false );
		}
		$existing = self::tqh_read( $storage_id );
		return is_string( $existing ) && hash_equals( $hash, hash( 'sha256', $existing ) ) ? $storage_id : new WP_Error( 'tqh_file_write', TQH_Guarded_Messages::tqh_get( 'The protected evidence could not be verified. Retry the same request after checking storage.', 'torqueharbor' ), array( 'status' => 503 ) );
	}

	/**
	 * Authenticates and decrypts an owned file locator; never accepts a path.
	 *
	 * @since 1.0.0
	 * @param string $storage_id Internal fixed-length opaque locator.
	 * @return string|WP_Error Original file bytes or a safe integrity failure.
	 */
	private static function tqh_read( $storage_id ) {
		if ( ! is_string( $storage_id ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $storage_id ) ) {
			return new WP_Error( 'tqh_file_locator', TQH_Guarded_Messages::tqh_get( 'The evidence reference is invalid.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$key       = self::tqh_key();
		$directory = self::tqh_directory();
		if ( is_wp_error( $key ) || is_wp_error( $directory ) ) {
			return is_wp_error( $key ) ? $key : $directory;
		}
		$path = $directory . '/' . $storage_id . '.tqh';
		$size = is_file( $path ) ? filesize( $path ) : false;
		if ( false === $size || 32 >= $size || self::TQH_MAX_BYTES + 32 < $size ) {
			return new WP_Error( 'tqh_file_missing', TQH_Guarded_Messages::tqh_get( 'The protected evidence file is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$stored = self::tqh_filesystem()->get_contents( $path );
		$plain  = is_string( $stored ) && 'TQH1' === substr( $stored, 0, 4 ) ? openssl_decrypt( substr( $stored, 32 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $stored, 4, 12 ), substr( $stored, 16, 16 ), 'TorqueHarbor evidence v1' ) : false;
		return false !== $plain ? $plain : new WP_Error( 'tqh_file_integrity', TQH_Guarded_Messages::tqh_get( 'The protected evidence could not be authenticated. Restore the original site backup.', 'torqueharbor' ), array( 'status' => 503 ) );
	}

	/**
	 * Builds an authenticated download URL without exposing the storage locator.
	 *
	 * @since 1.0.0
	 * @param int $id Private evidence record identifier.
	 * @return string Current-user nonce-protected download URL.
	 */
	public static function tqh_download_url( $id ) {
		return add_query_arg(
			array(
				'action'   => 'tqh_private_file',
				'id'       => $id,
				'_wpnonce' => wp_create_nonce( 'tqh_private_file_' . $id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Serves original bytes after nonce, capability, ownership and integrity checks.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_download() {
		$id = filter_input( INPUT_GET, 'id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( ! is_int( $id ) || ! is_user_logged_in() ) {
			wp_die( esc_html__( 'The evidence file is unavailable.', 'torqueharbor' ), '', array( 'response' => 404 ) );
		}
		check_admin_referer( 'tqh_private_file_' . $id );
		$owned = self::tqh_read_owned( $id, TQH_Actor::tqh_current_user() );
		if ( is_wp_error( $owned ) ) {
			$data = $owned->get_error_data();
			wp_die( esc_html( $owned->get_error_message() ), '', array( 'response' => absint( $data['status'] ?? 404 ) ) );
		}
		self::tqh_stream( $owned );
	}

	/**
	 * Serves a file only after an enclosing route verifies its actual actor.
	 *
	 * The public caller must enforce same-origin session and CSRF permissions.
	 * No file locator or reusable guest download token is exposed.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual private evidence ID.
	 * @param TQH_Actor $actor Actual enclosing-route actor.
	 * @return WP_Error Current access or integrity refusal; success exits.
	 */
	public static function tqh_download_for_actor( int $id, TQH_Actor $actor ): WP_Error {
		$owned = self::tqh_read_owned( $id, $actor );
		if ( is_wp_error( $owned ) ) {
			return $owned;
		}
		self::tqh_stream( $owned );
	}

	/**
	 * Streams previously authorized original bytes with private response headers.
	 *
	 * @since 1.0.0
	 * @param array $owned Current authorized record and verified original bytes.
	 * @return void
	 */
	private static function tqh_stream( array $owned ): void {
		$record = $owned['record'];
		$plain  = $owned['bytes'];
		$id     = $record['id'];
		nocache_headers();
		header( 'Content-Type: ' . $record['data']['mime'] );
		header( 'Content-Disposition: attachment; filename="evidence-' . $id . '"; filename*=UTF-8\'\'' . rawurlencode( $record['data']['filename'] ) );
		header( 'Content-Length: ' . strlen( $plain ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: sandbox; default-src 'none'" );
		// Binary delivery preserves original bytes; HTML escaping would corrupt evidence.
		self::tqh_filesystem()->put_contents( 'php://output', $plain );
		exit;
	}
	/**
	 * Renders a protected upload control inside an already authorized customer form.
	 *
	 * @since 1.0.0
	 * @param array    $field Actual configured field definition.
	 * @param string   $name Enclosing native control name.
	 * @param int|null $value Saved private-file identifier.
	 * @param bool     $disabled Whether the enclosing condition currently hides the field.
	 * @param int      $customer_id Actual authorized customer identifier.
	 * @param int      $vehicle_id Optional. Actual constrained vehicle identifier. Default 0.
	 * @param bool     $public_control Optional. Use a session-protected download control. Default false.
	 */
	public static function tqh_render_control( array $field, $name, $value, $disabled, $customer_id, $vehicle_id = 0, $public_control = false ) {
		$id   = wp_unique_id( 'tqh-private-upload-' );
		$file = is_int( $value ) && 0 < $value ? self::$tqh_plugin->tqh_records()->tqh_get_record( 'private_file', $value ) : null;
		echo '<div class="tqh-private-upload" data-tqh-customer="' . esc_attr( $customer_id ) . '" data-tqh-vehicle="' . esc_attr( $vehicle_id ) . '" data-tqh-field-scope="' . esc_attr( $field['scope'] ?? 'profile' ) . '"><input type="hidden" data-tqh-private-file-id name="' . esc_attr( $name ) . '" value="' . esc_attr( is_int( $value ) ? $value : '' ) . '"><label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html( $field['label'] ) . '</label><input id="' . esc_attr( $id ) . '" type="file" accept="application/pdf,image/jpeg,image/png,image/webp"' . ( $disabled ? ' disabled' : '' ) . '><button type="button" class="tqh-button tqh-private-upload-send"' . ( $disabled ? ' disabled' : '' ) . '>' . esc_html__( 'Upload private file', 'torqueharbor' ) . '</button><p class="tqh-help">' . esc_html__( 'PDF, JPEG, PNG or WebP; maximum 4 MiB. Upload before saving the form.', 'torqueharbor' ) . '</p><p class="tqh-private-upload-status" role="status"></p><p class="tqh-private-upload-current">';
		if ( is_array( $file ) && $file['customer_id'] === $customer_id && ( 0 === $vehicle_id || $file['vehicle_id'] === $vehicle_id ) && 0 === $file['archived'] && 'active' === $file['status'] && 'custom_field' === $file['code'] ) {
			if ( $public_control ) {
				echo '<button type="button" data-tqh-private-download="' . esc_attr( $file['id'] ) . '">' . esc_html( $file['label'] ) . '</button>';
			} else {
				echo '<a href="' . esc_url( self::tqh_download_url( $file['id'] ) ) . '">' . esc_html( $file['label'] ) . '</a>';
			}
		} elseif ( null !== $value ) {
			echo esc_html__( 'The saved file is unavailable. Upload its replacement before saving.', 'torqueharbor' );
		}
		echo '</p></div>';
		wp_enqueue_script( 'tqh-private-files', TQH_URL . 'assets/js/files/private-files.js', array( 'jquery' ), TQH_VERSION, true );
		wp_localize_script(
			'tqh-private-files',
			'tqhPrivateFiles',
			array(
				'url'         => rest_url( 'torqueharbor/v1/private-files' ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'choose'      => TQH_Guarded_Messages::tqh_get( 'Choose one supported file no larger than 4 MiB.', 'torqueharbor' ),
				'sending'     => TQH_Guarded_Messages::tqh_get( 'Protecting and uploading the file…', 'torqueharbor' ),
				'saved'       => TQH_Guarded_Messages::tqh_get( 'Private file uploaded. Save the form to keep this answer.', 'torqueharbor' ),
				'failed'      => TQH_Guarded_Messages::tqh_get( 'The upload outcome is unconfirmed. Retry the same selected file before choosing another.', 'torqueharbor' ),
				'unavailable' => TQH_Guarded_Messages::tqh_get( 'Secure request identifiers are unavailable. Reload this form in a secure browser context.', 'torqueharbor' ),
			)
		);
	}
	/**
	 * Requires a real account or an already verified public form fingerprint.
	 *
	 * @since 1.0.0
	 * @param array     $payload Prepared attachment metadata.
	 * @param TQH_Actor $actor Trusted requester, never a client-selected array.
	 * @return bool Initial authorization; current ownership is rechecked under the guard.
	 */
	public static function tqh_authorize_actor( array $payload, TQH_Actor $actor ) {
		$context = $actor->tqh_context();
		return $actor->tqh_can( 'tqh_manage_customers' ) || 0 < $actor->tqh_user_id() || ( 'public' === $actor->tqh_kind() && isset( $context['fingerprint'] ) && is_string( $context['fingerprint'] ) && '' !== $context['fingerprint'] );
	}

	/**
	 * Checks current customer ownership without equating unassigned identities.
	 *
	 * @since 1.0.0
	 * @param array     $customer Actual current customer record.
	 * @param TQH_Actor $actor Actual user or verified form actor.
	 * @return bool Whether this actor may access this active customer's evidence.
	 */
	private static function tqh_owns_customer( array $customer, TQH_Actor $actor ) {
		if ( 1 === $customer['archived'] ) {
			return false;
		}
		$context = $actor->tqh_context();
		return $actor->tqh_can( 'tqh_manage_customers' ) || ( 0 < $actor->tqh_user_id() && $actor->tqh_user_id() === $customer['owner_id'] ) || ( 0 === $customer['owner_id'] && 'public' === $actor->tqh_kind() && isset( $context['fingerprint'], $customer['data']['intake_fingerprint'] ) && is_string( $context['fingerprint'] ) && '' !== $context['fingerprint'] && is_string( $customer['data']['intake_fingerprint'] ) && hash_equals( $customer['data']['intake_fingerprint'], $context['fingerprint'] ) );
	}

	/**
	 * Rechecks scoped file access inside one current read snapshot.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent read unit.
	 * @param int              $id Actual private evidence identifier.
	 * @param TQH_Actor        $actor Actual requesting identity.
	 * @return array Authorized current metadata; storage remains private.
	 */
	private static function tqh_read_metadata_in_unit( TQH_Unit_Of_Work $unit, int $id, TQH_Actor $actor ): array {
		$record  = $unit->tqh_get_record( 'private_file', $id );
		$allowed = false;
		if ( null !== $record && 0 === $record['archived'] && 'active' === $record['status'] ) {
			$customer = $unit->tqh_get_record( 'customer', $record['customer_id'] );
			if ( null !== $customer && 0 === $customer['archived'] ) {
				$scope     = $record['data']['field_scope'] ?? '';
				$allowed   = self::tqh_owns_customer( $customer, $actor ) || ( 'custom_field' === $record['code'] && ( ( 'booking' === $scope && $actor->tqh_can( 'tqh_manage_bookings' ) ) || ( 'driver' === $scope && $actor->tqh_can( 'tqh_manage_rentals' ) ) ) );
				$rental_id = $record['data']['rental_id'] ?? 0;
				if ( 0 < $rental_id ) {
					$rental  = $unit->tqh_get_record( 'rental', $rental_id );
					$allowed = null !== $rental && 0 === $rental['archived'] && $rental['customer_id'] === $record['customer_id'] && $rental['vehicle_id'] === $record['vehicle_id'] && ( self::tqh_owns_customer( $customer, $actor ) || $actor->tqh_can( 'tqh_manage_rentals' ) );
				}
				if ( ! $allowed && 0 === $rental_id && class_exists( 'TQH_Work_Orders', false ) && method_exists( 'TQH_Work_Orders', 'tqh_can_read_evidence_in_unit' ) ) {
					$allowed = TQH_Work_Orders::tqh_can_read_evidence_in_unit( $unit, $record, $actor );
				}
			}
		}
		if ( ! $allowed ) {
			TQH_Domain_Exception::tqh_raise( 'tqh_file_missing', TQH_Guarded_Messages::tqh_get( 'The evidence file is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		return $record;
	}

	/**
	 * Reads original evidence only for a currently authorized enclosing route.
	 *
	 * No independent guest URL is exposed. The caller verifies its purpose,
	 * expiry and token before supplying the actor and serving these bytes.
	 *
	 * @since 1.0.0
	 * @param int       $id Actual private evidence record identifier.
	 * @param TQH_Actor $actor Actual user or server-verified form actor.
	 * @return array|WP_Error Authorized record plus original bytes, or safe refusal.
	 */
	public static function tqh_read_owned( $id, TQH_Actor $actor ) {
		if ( ! is_int( $id ) || 0 >= $id ) {
			return new WP_Error( 'tqh_file_missing', TQH_Guarded_Messages::tqh_get( 'The evidence file is unavailable.', 'torqueharbor' ), array( 'status' => 404 ) );
		}
		$record = self::$tqh_plugin->tqh_records()->tqh_snapshot(
			static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_read_metadata_in_unit( $unit, $id, $actor )
		);
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		$plain = self::tqh_read( $record['data']['storage_id'] );
		if ( is_wp_error( $plain ) || ! hash_equals( $record['data']['sha256'], hash( 'sha256', $plain ) ) ) {
			return new WP_Error( 'tqh_file_integrity', TQH_Guarded_Messages::tqh_get( 'The protected evidence could not be verified. Restore the original site backup.', 'torqueharbor' ), array( 'status' => 503 ) );
		}
		return array(
			'record' => $record,
			'bytes'  => $plain,
		);
	}
}
