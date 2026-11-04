<?php
/**
 * Expiring, exact-revision booking cancellation and staff decision links.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps signed email actions within the existing guarded booking lifecycle.
 *
 * @since 1.0.0
 */
final class TQH_Booking_Action_Links {

	/**
	 * Actual shared service container.
	 *
	 * @var TQH_Plugin
	 */
	private static TQH_Plugin $tqh_plugin;
	/**
	 * Installation signing secret captured outside guarded work.
	 *
	 * @var string
	 */
	private static string $tqh_secret = '';
	/**
	 * Trusted local confirmation destination.
	 *
	 * @var string
	 */
	private static string $tqh_base = '';
	/**
	 * Current staff recipient observations captured before resolver snapshots.
	 *
	 * @var array<int,array>
	 */
	private static array $tqh_recipients = array();
	/**
	 * Exact request-local capacity release capability established by a valid bearer.
	 *
	 * @var array
	 */
	private static array $tqh_cancel_scope = array();

	/**
	 * Registers only fixed commands, native confirmation and notification handling.
	 *
	 * @since 1.0.0
	 * @param TQH_Plugin $plugin Initialized actual services.
	 */
	public static function tqh_bootstrap( TQH_Plugin $plugin ): void {
		self::$tqh_plugin = $plugin;
		self::$tqh_secret = wp_salt( 'auth' );
		self::$tqh_base   = admin_url( 'admin-post.php' );
		$plugin->tqh_commands()->tqh_register( 'bookings.links.issue', array( __CLASS__, 'tqh_issue' ), array( 'TQH_Bookings', 'tqh_authorize' ) );
		$plugin->tqh_commands()->tqh_register( 'bookings.links.consume', array( __CLASS__, 'tqh_consume' ), array( __CLASS__, 'tqh_authorize' ) );
		add_action( 'tqh_notifications_ready', array( __CLASS__, 'tqh_register_notification' ) );
		add_action( 'admin_post_tqh_booking_action', array( __CLASS__, 'tqh_page' ) );
		add_action( 'admin_post_nopriv_tqh_booking_action', array( __CLASS__, 'tqh_page' ) );
	}

	/**
	 * Registers the existing durable dispatcher's fixed current-state consumer.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_register_notification(): void {
		tqh_notifications_register_event( 'booking.action_link', array( __CLASS__, 'tqh_resolve' ) );
	}

	/**
	 * Derives a retry-stable bearer without persisting its plaintext.
	 *
	 * @since 1.0.0
	 * @param array $link Actual saved link and immutable binding.
	 * @return string Exact installation-signed secret.
	 */
	private static function tqh_token( array $link ): string {
		TQH_Data::tqh_require( '' !== self::$tqh_secret );
		return hash_hmac( 'sha256', TQH_Data::tqh_json( array( 'booking_action_v1', $link['id'], $link['parent_id'], $link['code'], $link['owner_id'], $link['end_at'], $link['data']['binding'] ) ), self::$tqh_secret );
	}

	/**
	 * Finds the exact current owner/contact binding independently of old snapshots.
	 *
	 * @since 1.0.0
	 * @param array $customer Current actual customer.
	 * @return string Owner/contact identity digest.
	 */
	private static function tqh_contact( array $customer ): string {
		return hash( 'sha256', TQH_Data::tqh_json( array( $customer['id'], $customer['owner_id'], $customer['data']['name'], $customer['data']['email'], $customer['data']['phone'] ?? '' ) ) );
	}

	/**
	 * Returns a translated customer label while preserving fixed machine operations.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed validated action identifier.
	 * @return string Readable action label without invoking translation hooks.
	 */
	private static function tqh_label( string $action ): string {
		return match ( $action ) {
			'cancel' => TQH_Guarded_Messages::tqh_get( 'Cancel booking', 'torqueharbor' ),
			'approve' => TQH_Guarded_Messages::tqh_get( 'Approve booking', 'torqueharbor' ),
			'reject' => TQH_Guarded_Messages::tqh_get( 'Reject booking', 'torqueharbor' ),
			default => TQH_Guarded_Messages::tqh_get( 'Booking action', 'torqueharbor' ),
		};
	}

	/**
	 * Issues one deduplicated signed action within its actual producer's unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded writable unit.
	 * @param array            $record Current booking or diagnostic request.
	 * @param array            $customer Current actual customer.
	 * @param string           $action Fixed cancel, approve or reject action.
	 * @param int              $recipient Exact account, or zero for an accountless owner.
	 * @return array Actual saved link without its plaintext bearer.
	 */
	private static function tqh_save( TQH_Unit_Of_Work $unit, array $record, array $customer, string $action, int $recipient ): array {
		$binding = array(
			'target_type'     => $record['type'],
			'target_revision' => $record['revision'],
			'customer_owner'  => $customer['owner_id'],
			'contact_digest'  => self::tqh_contact( $customer ),
		);
		$code    = $action . '_' . $recipient . '_' . $record['revision'];
		$found   = $unit->tqh_find_records(
			'booking_action_link',
			array(
				'parent_id' => $record['id'],
				'code'      => $code,
				'status'    => 'pending',
				'end_after' => gmdate( 'Y-m-d H:i:s' ),
			),
			2
		);
		TQH_Data::tqh_require( 1 >= count( $found ) );
		if ( array() !== $found ) {
			TQH_Data::tqh_require( TQH_Data::tqh_json( $binding ) === TQH_Data::tqh_json( $found[0]['data']['binding'] ) );
			return $found[0];
		}
		$deadline = time() + 86400;
		if ( 'cancel' === $action && null !== $record['start_at'] ) {
			$deadline = min( $deadline, TQH_Resource_Promises::tqh_time( $record['start_at'] ) - $record['data']['policy']['cancel_cutoff_seconds'] );
		}
		if ( 'booking' === $record['type'] ) {
			$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $record );
			if ( 'held' === $capacity['status'] && 'cancel' !== $action ) {
				$deadline = min( $deadline, TQH_Resource_Promises::tqh_time( $capacity['data']['expires_at'] ) );
			}
		}
		TQH_Data::tqh_require( time() < $deadline );
		$link = $unit->tqh_save_record(
			'booking_action_link',
			array(
				'parent_id'   => $record['id'],
				'customer_id' => $customer['id'],
				'vehicle_id'  => $record['vehicle_id'],
				'owner_id'    => $recipient,
				'code'        => $code,
				'label'       => $record['label'],
				'status'      => 'pending',
				'start_at'    => gmdate( 'Y-m-d H:i:s' ),
				'end_at'      => gmdate( 'Y-m-d H:i:s', $deadline ),
				'data'        => array(
					'binding' => $binding,
					'action'  => $action,
				),
			)
		);
		$unit->tqh_enqueue( 'booking.action_link', array( 'link_id' => $link['id'] ), 'booking-action-link:' . $link['id'] );
		return $link;
	}

	/**
	 * Checks current email and import/demo policy before creating actionable notices.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $record Actual target.
	 * @return array|null Current eligible customer, otherwise no notice.
	 */
	private static function tqh_customer( TQH_Unit_Of_Work $unit, array $record ): ?array {
		$facts = TQH_Domain_Notification_Model::tqh_facts( $unit, $record['type'], $record['id'] );
		if ( isset( $facts['outcome'] ) || ! $facts['policy']['data']['email_immediate'] || isset( $facts['customer']['data']['portability']['demo_key'] ) || '' !== TQH_Domain_Notification_Values::tqh_portability( $record, 'immediate', null, 'created' ) || ! TQH_Guarded_Text::tqh_email( $facts['customer']['data']['email'] ) ) {
			return null;
		}
		return $facts['customer'];
	}

	/**
	 * Queues only currently usable exact-revision actions after genuine transitions.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing producer unit.
	 * @param array            $record Actual final target.
	 * @param TQH_Actor        $actor Actual transition actor.
	 */
	public static function tqh_changed( TQH_Unit_Of_Work $unit, array $record, TQH_Actor $actor ): void {
		if ( ! in_array( $record['status'], array( 'requested', 'scheduled' ), true ) || $record !== $unit->tqh_get_record( $record['type'], $record['id'] ) ) {
			return;
		}
		$customer = self::tqh_customer( $unit, $record );
		if ( null === $customer ) {
			return;
		}
		if ( null === $record['start_at'] || time() < TQH_Resource_Promises::tqh_time( $record['start_at'] ) - $record['data']['policy']['cancel_cutoff_seconds'] ) {
			self::tqh_save( $unit, $record, $customer, 'cancel', $customer['owner_id'] );
		}
		if ( 'pending' !== $record['data']['approval'] ) {
			return;
		}
		if ( 'booking' === $record['type'] ) {
			$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $record );
			if ( ! in_array( $capacity['status'], array( 'held', 'confirmed' ), true ) || ( 'held' === $capacity['status'] && $capacity['data']['expires_at'] <= gmdate( 'Y-m-d H:i:s' ) ) ) {
				return;
			}
		}
		$recipients = array();
		if ( $actor->tqh_can( 'tqh_manage_bookings' ) ) {
			$recipients[] = $actor->tqh_user_id();
		}
		$staff_id = $record['data']['staff_id'] ?? 0;
		$resource = 0 < $staff_id ? $unit->tqh_get_record( 'resource', $staff_id ) : null;
		if ( null !== $resource && 0 === $resource['archived'] && 'active' === $resource['status'] && 'staff' === $resource['code'] && 0 < $resource['staff_id'] ) {
			$recipients[] = $resource['staff_id'];
		}
		foreach ( array_unique( $recipients ) as $recipient ) {
			foreach ( array( 'approve', 'reject' ) as $action ) {
				self::tqh_save( $unit, $record, $customer, $action, $recipient );
			}
		}
	}

	/**
	 * Lets current authorized staff request their own actual decision links.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded writable unit.
	 * @param array            $payload Exact type, id and revision.
	 * @param TQH_Actor        $actor Current authenticated staff.
	 * @return array Queued references without bearer secrets.
	 */
	public static function tqh_issue( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'type', 'id', 'revision' ) );
		$record = TQH_Bookings::tqh_access( $unit, $payload['type'], TQH_Bookings::tqh_id( $payload['id'] ), $actor );
		TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && TQH_Bookings::tqh_id( $payload['revision'] ) === $record['revision'] && in_array( $record['status'], array( 'requested', 'scheduled' ), true ) && 'pending' === $record['data']['approval'] && ( $actor->tqh_can( 'tqh_manage_bookings' ) || TQH_Access::tqh_staff_booking( $unit, $record, $actor ) ) );
		$customer = self::tqh_customer( $unit, $record );
		TQH_Data::tqh_require( null !== $customer );
		$links = array();
		foreach ( array( 'approve', 'reject' ) as $action ) {
			$links[] = self::tqh_save( $unit, $record, $customer, $action, $actor->tqh_user_id() )['id'];
		}
		return array(
			'status'   => 'queued',
			'link_ids' => $links,
		);
	}

	/**
	 * Validates the bearer, current identity and binding, including receipt retries.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current consistent unit.
	 * @param array            $payload Exact id, token and intended operation.
	 * @param TQH_Actor        $actor Actual current account or unprivileged browser.
	 * @return array Current link, target, customer and narrowly authorized actor.
	 */
	private static function tqh_current( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'id', 'token', 'operation' ) );
		TQH_Data::tqh_require( is_int( $payload['id'] ) && 0 < $payload['id'] && is_string( $payload['token'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $payload['token'] ) && in_array( $payload['operation'], array( 'cancel', 'approve', 'reject' ), true ) );
		$link = $unit->tqh_get_record( 'booking_action_link', $payload['id'] );
		TQH_Data::tqh_require( null !== $link && 0 === $link['archived'] && in_array( $link['status'], array( 'pending', 'used' ), true ) && $payload['operation'] === $link['data']['action'] && hash_equals( self::tqh_token( $link ), $payload['token'] ) );
		$binding  = $link['data']['binding'];
		$record   = $unit->tqh_get_record( $binding['target_type'], $link['parent_id'] );
		$customer = $unit->tqh_get_record( 'customer', $link['customer_id'] );
		TQH_Data::tqh_require( null !== $record && 0 === $record['archived'] && null !== $customer && 0 === $customer['archived'] && 'active' === $customer['status'] && $record['customer_id'] === $customer['id'] && $record['vehicle_id'] === $link['vehicle_id'] && $customer['owner_id'] === $binding['customer_owner'] && hash_equals( $binding['contact_digest'], self::tqh_contact( $customer ) ) );
		if ( 'cancel' === $link['data']['action'] ) {
			TQH_Data::tqh_require( $link['owner_id'] === $customer['owner_id'] );
			if ( 0 < $customer['owner_id'] ) {
				TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && $actor->tqh_user_id() === $customer['owner_id'] );
			} else {
				// The bearer grants this private cancellation path, without general ownership.
				$actor = TQH_Actor::tqh_public( 'booking_action_cancel' );
			}
		} else {
			TQH_Data::tqh_require( 'user' === $actor->tqh_kind() && 0 < $link['owner_id'] && $actor->tqh_user_id() === $link['owner_id'] && ( $actor->tqh_can( 'tqh_manage_bookings' ) || TQH_Access::tqh_staff_booking( $unit, $record, $actor ) ) );
		}
		if ( 'pending' === $link['status'] ) {
			TQH_Data::tqh_require( $link['end_at'] > gmdate( 'Y-m-d H:i:s' ) && $record['revision'] === $binding['target_revision'] && in_array( $record['status'], array( 'requested', 'scheduled' ), true ) );
		}
		return array(
			'link'     => $link,
			'record'   => $record,
			'customer' => $customer,
			'actor'    => $actor,
		);
	}

	/**
	 * Supplies only an exact pending signed cancellation to its private lifecycle path.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing guarded writable unit.
	 * @param array            $payload Exact link id, token and operation.
	 * @param TQH_Actor        $actor Actual current browser identity.
	 * @return array Current verified cancellation context, never general authority.
	 */
	public static function tqh_cancel_context( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$current = self::tqh_current( $unit, $payload, $actor );
		TQH_Data::tqh_require( 'cancel' === $current['link']['data']['action'] && 'pending' === $current['link']['status'] );
		return $current;
	}

	/**
	 * Allows only the exact accountless cancellation's capacity release while active.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Existing cancellation transaction.
	 * @param array            $capacity Actual current reciprocal capacity owner.
	 * @param TQH_Actor        $actor Private unprivileged cancellation actor.
	 * @return bool False outside the fully validated exact cancellation scope.
	 */
	public static function tqh_can_release( TQH_Unit_Of_Work $unit, array $capacity, TQH_Actor $actor ): bool {
		$scope = self::$tqh_cancel_scope;
		if ( array() === $scope || $scope['unit'] !== $unit || 'public' !== $actor->tqh_kind() || 0 !== $actor->tqh_user_id() || 'booking_action_cancel' !== ( $actor->tqh_context()['fingerprint'] ?? '' ) || ! hash_equals( $scope['actor_identity'], $actor->tqh_identity() ) || $capacity['id'] !== $scope['capacity_id'] || $capacity['parent_id'] !== $scope['booking_id'] || 'booking' !== ( $capacity['data']['owner_type'] ?? '' ) || $capacity['customer_id'] !== $scope['customer_id'] || $capacity['vehicle_id'] !== $scope['vehicle_id'] ) {
			return false;
		}
		$booking  = $unit->tqh_get_record( 'booking', $scope['booking_id'] );
		$customer = $unit->tqh_get_record( 'customer', $scope['customer_id'] );
		return null !== $booking && null !== $customer && 0 === $customer['owner_id'] && $booking['revision'] === $scope['target_revision'] && $booking['data']['capacity_reservation_id'] === $capacity['id'] && $booking['customer_id'] === $capacity['customer_id'] && $booking['vehicle_id'] === $capacity['vehicle_id'];
	}

	/**
	 * Rechecks current access before the command bus may return a stored receipt.
	 *
	 * @since 1.0.0
	 * @param array     $payload Exact signed action.
	 * @param TQH_Actor $actor Actual current identity.
	 * @return bool Whether current access and the exact bearer remain valid.
	 */
	public static function tqh_authorize( array $payload, TQH_Actor $actor ): bool {
		$result = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_current( $unit, $payload, $actor ) );
		return ! is_wp_error( $result );
	}

	/**
	 * Consumes only the signed intended action in the existing lifecycle unit.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current guarded writable unit.
	 * @param array            $payload Exact signed action.
	 * @param TQH_Actor        $actor Actual current browser identity.
	 * @return array Original recorded outcome, without bearer or private customer data.
	 */
	public static function tqh_consume( TQH_Unit_Of_Work $unit, array $payload, TQH_Actor $actor ): array {
		$current = self::tqh_current( $unit, $payload, $actor );
		$link    = $current['link'];
		if ( 'used' === $link['status'] ) {
			return $link['data']['result'];
		}
		$record = $current['record'];
		$input  = array(
			'type'     => $record['type'],
			'id'       => $record['id'],
			'revision' => $record['revision'],
			'reason'   => TQH_Guarded_Messages::tqh_get( 'Confirmed through the signed booking action link.', 'torqueharbor' ),
		);
		if ( 'cancel' === $link['data']['action'] ) {
			$previous = self::$tqh_cancel_scope;
			if ( 0 === $current['customer']['owner_id'] && 'booking' === $record['type'] ) {
				self::$tqh_cancel_scope = array(
					'unit'            => $unit,
					'booking_id'      => $record['id'],
					'target_revision' => $record['revision'],
					'capacity_id'     => $record['data']['capacity_reservation_id'],
					'customer_id'     => $record['customer_id'],
					'vehicle_id'      => $record['vehicle_id'],
					'actor_identity'  => $current['actor']->tqh_identity(),
				);
			}
			try {
				$saved = TQH_Booking_Lifecycle::tqh_cancel_from_link( $unit, $payload, $actor );
			} finally {
				self::$tqh_cancel_scope = $previous;
			}
		} else {
			$input['decision'] = 'approve' === $link['data']['action'] ? 'approved' : 'rejected';
			$saved             = TQH_Booking_Lifecycle::tqh_decision( $unit, $input, $current['actor'] );
		}
		$result = array(
			'status'      => 'recorded',
			'action'      => $link['data']['action'],
			'target_type' => $record['type'],
			'target_id'   => $record['id'],
			'revision'    => $saved['revision'],
		);
		$data   = $link['data'] + array(
			'result'       => $result,
			'used_at'      => gmdate( 'Y-m-d H:i:s' ),
			'actor_digest' => $current['actor']->tqh_identity(),
		);
		$unit->tqh_save_record(
			'booking_action_link',
			array(
				'id'     => $link['id'],
				'status' => 'used',
				'data'   => $data,
			),
			$link['revision']
		);
		return $result;
	}

	/**
	 * Captures a current WordPress recipient before the notification's snapshot.
	 *
	 * @since 1.0.0
	 * @param array $payload Committed link identity only.
	 */
	public static function tqh_prepare_recipient( array $payload ): void {
		self::$tqh_recipients = array();
		$id                   = $payload['link_id'] ?? 0;
		$link                 = is_int( $id ) && 0 < $id ? self::$tqh_plugin->tqh_records()->tqh_get_record( 'booking_action_link', $id ) : null;
		if ( ! is_array( $link ) || 'cancel' === ( $link['data']['action'] ?? '' ) || 0 >= $link['owner_id'] ) {
			return;
		}
		$user = get_userdata( $link['owner_id'] );
		if ( false === $user ) {
			return;
		}
		self::$tqh_recipients[ $link['owner_id'] ] = array(
			'email'   => $user->user_email,
			'manager' => user_can( $user, 'tqh_manage_bookings' ),
			'own'     => user_can( $user, 'tqh_manage_own_bookings' ),
		);
	}

	/**
	 * Rechecks an email recipient against actual current staff capacity allocations.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read-only snapshot.
	 * @param array            $record Actual current target.
	 * @param int              $user_id Current recipient's actual WordPress identity.
	 * @return bool Whether a live staff resource is actually allocated to this booking.
	 */
	private static function tqh_staff_assigned( TQH_Unit_Of_Work $unit, array $record, int $user_id ): bool {
		if ( 'booking' !== $record['type'] ) {
			return false;
		}
		$capacity = TQH_Booking_Lifecycle::tqh_capacity( $unit, $record );
		$staff    = $unit->tqh_find_records(
			'resource',
			array(
				'staff_id' => $user_id,
				'code'     => 'staff',
				'archived' => 0,
				'status'   => 'active',
			),
			100
		);
		foreach ( $staff as $resource ) {
			$rows = $unit->tqh_find_allocations(
				array(
					'record_id'     => $capacity['id'],
					'resource_type' => 'resource',
					'resource_id'   => $resource['id'],
				),
				1
			);
			if ( array() !== $rows ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resolves only currently actionable links to their current actual recipient.
	 *
	 * @since 1.0.0
	 * @param TQH_Unit_Of_Work $unit Current read-only notification snapshot.
	 * @param array            $payload Committed link identity only.
	 * @return array Ready email or explicit safe suppression.
	 */
	public static function tqh_resolve( TQH_Unit_Of_Work $unit, array $payload ): array {
		TQH_Bookings::tqh_keys( $payload, array( 'link_id' ) );
		$link = $unit->tqh_get_record( 'booking_action_link', TQH_Bookings::tqh_id( $payload['link_id'] ) );
		if ( null === $link || 0 !== $link['archived'] || 'pending' !== $link['status'] || $link['end_at'] <= gmdate( 'Y-m-d H:i:s' ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'booking_link_inactive' );
		}
		$record   = $unit->tqh_get_record( $link['data']['binding']['target_type'], $link['parent_id'] );
		$customer = null === $record ? null : self::tqh_customer( $unit, $record );
		if ( null === $record || null === $customer || $record['revision'] !== $link['data']['binding']['target_revision'] || ! in_array( $record['status'], array( 'requested', 'scheduled' ), true ) || $customer['id'] !== $link['customer_id'] || $customer['owner_id'] !== $link['data']['binding']['customer_owner'] || ! hash_equals( self::tqh_contact( $customer ), $link['data']['binding']['contact_digest'] ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'booking_link_scope_changed' );
		}
		$email = $customer['data']['email'];
		if ( 'cancel' !== $link['data']['action'] ) {
			$recipient = self::$tqh_recipients[ $link['owner_id'] ] ?? null;
			$assigned  = self::tqh_staff_assigned( $unit, $record, $link['owner_id'] );
			if ( null === $recipient || ( ! $recipient['manager'] && ( ! $recipient['own'] || ! $assigned ) ) || 'pending' !== $record['data']['approval'] ) {
				return TQH_Domain_Notification_Values::tqh_suppressed( 'booking_link_staff_unavailable' );
			}
			$email = $recipient['email'];
		}
		if ( ! TQH_Guarded_Text::tqh_email( $email ) ) {
			return TQH_Domain_Notification_Values::tqh_suppressed( 'current_email_unavailable' );
		}
		$url = self::$tqh_base . '?action=tqh_booking_action&link_id=' . $link['id'] . '&operation=' . $link['data']['action'] . '&token=' . self::tqh_token( $link );
		/* translators: 1: Booking label, 2: Fixed requested action, 3: Confirmation URL, 4: UTC expiry. */
		$text = TQH_Guarded_Messages::tqh_get( 'Booking: %1$s. Requested action: %2$s. Review and explicitly confirm at %3$s before %4$s UTC. Opening this link does not change the booking. Cancellation does not create a refund. Account-owned bookings and staff decisions require the matching signed-in account.', 'torqueharbor' );
		return array(
			'outcome'         => 'ready',
			'current_version' => hash( 'sha256', TQH_Data::tqh_json( array( $link, $record['revision'], $customer['revision'], $email, self::$tqh_recipients ) ) ),
			'message'         => array(
				'to'          => $email,
				'subject'     => TQH_Guarded_Messages::tqh_get( 'Review your booking action', 'torqueharbor' ),
				'text'        => sprintf( $text, $record['label'], self::tqh_label( $link['data']['action'] ), $url, $link['end_at'] ),
				'attachments' => array(),
			),
		);
	}

	/**
	 * Reads one bounded native scalar, rejecting arrays and malformed UTF-8.
	 *
	 * @since 1.0.0
	 * @param mixed $value Actual native input leaf.
	 * @return string Bounded plain input or empty refusal.
	 */
	public static function tqh_scalar( mixed $value ): string {
		return is_string( $value ) && 256 >= strlen( $value ) && mb_check_encoding( $value, 'UTF-8' ) ? $value : '';
	}

	/**
	 * Reviews without writes and consumes only an explicit nonce-protected POST.
	 *
	 * @since 1.0.0
	 */
	public static function tqh_page(): void {
		$post   = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
		$source = $post ? INPUT_POST : INPUT_GET;
		$id     = filter_input( $source, 'link_id', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$token  = filter_input( $source, 'token', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_scalar' ) ) );
		$action = filter_input( $source, 'operation', FILTER_CALLBACK, array( 'options' => array( __CLASS__, 'tqh_scalar' ) ) );
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( "Content-Security-Policy: frame-ancestors 'none'" );
		if ( ! is_int( $id ) || ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! in_array( $action, array( 'cancel', 'approve', 'reject' ), true ) ) {
			wp_die( esc_html__( 'This booking action link is invalid or incomplete.', 'torqueharbor' ), '', array( 'response' => 400 ) );
		}
		$payload = array(
			'id'        => $id,
			'token'     => $token,
			'operation' => $action,
		);
		$actor   = TQH_Actor::tqh_current_user();
		$review  = self::$tqh_plugin->tqh_records()->tqh_snapshot( static fn( TQH_Unit_Of_Work $unit ): array => self::tqh_current( $unit, $payload, $actor ) );
		if ( is_wp_error( $review ) ) {
			$message = '<p>' . esc_html__( 'This booking action is unavailable, expired, already superseded or requires the matching signed-in account.', 'torqueharbor' ) . '</p>';
			if ( ! is_user_logged_in() ) {
				$url      = add_query_arg(
					array(
						'action'    => 'tqh_booking_action',
						'link_id'   => $id,
						'operation' => $action,
						'token'     => $token,
					),
					self::$tqh_base
				);
				$message .= '<p><a href="' . esc_url( wp_login_url( $url ) ) . '">' . esc_html__( 'Sign in', 'torqueharbor' ) . '</a></p>';
			}
			wp_die(
				wp_kses(
					$message,
					array(
						'p' => array(),
						'a' => array( 'href' => true ),
					)
				),
				esc_html__( 'Booking action unavailable', 'torqueharbor' ),
				array( 'response' => 403 )
			);
		}
		if ( $post ) {
			check_admin_referer( 'tqh_booking_action_' . $id, 'tqh_booking_action_nonce' );
			$result = self::$tqh_plugin->tqh_commands()->tqh_execute( 'bookings.links.consume', $payload, $actor, 'booking-link:' . $id . ':' . hash( 'sha256', $token ) );
			if ( is_wp_error( $result ) ) {
				wp_die( esc_html( $result->get_error_message() ), esc_html__( 'Booking action unavailable', 'torqueharbor' ), array( 'response' => 409 ) );
			}
			wp_die( esc_html__( 'This booking action was recorded. Repeating this confirmation does not repeat the action. Cancellation does not create a refund.', 'torqueharbor' ), esc_html__( 'Booking action recorded', 'torqueharbor' ), array( 'response' => 200 ) );
		}
		if ( 'used' === $review['link']['status'] ) {
			wp_die( esc_html__( 'This booking action was already recorded. No further change was made.', 'torqueharbor' ), esc_html__( 'Booking action recorded', 'torqueharbor' ), array( 'response' => 200 ) );
		}
		ob_start();
		echo '<p>' . esc_html( $review['record']['label'] ) . '</p><p>' . esc_html__( 'Review the action below. It applies only to this booking revision. Cancellation does not create a refund.', 'torqueharbor' ) . '</p><p>' . esc_html__( 'Starts at (UTC)', 'torqueharbor' ) . ': ' . esc_html( $review['record']['start_at'] ?? __( 'Unscheduled', 'torqueharbor' ) ) . '</p><p>' . esc_html( self::tqh_label( $action ) . ' · ' . $review['link']['end_at'] . ' UTC' ) . '</p><form method="post" action="' . esc_url( self::$tqh_base ) . '">';
		wp_nonce_field( 'tqh_booking_action_' . $id, 'tqh_booking_action_nonce' );
		foreach ( array(
			'action'    => 'tqh_booking_action',
			'link_id'   => (string) $id,
			'token'     => $token,
			'operation' => $action,
		) as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		echo '<p><button type="submit">' . esc_html__( 'Confirm this booking action', 'torqueharbor' ) . '</button></p></form>';
		$html = ob_get_clean();
		wp_die(
			wp_kses(
				$html,
				array(
					'p'      => array(),
					'form'   => array(
						'method' => true,
						'action' => true,
					),
					'input'  => array(
						'type'  => true,
						'name'  => true,
						'value' => true,
						'id'    => true,
					),
					'button' => array( 'type' => true ),
				)
			),
			esc_html__( 'Review booking action', 'torqueharbor' ),
			array( 'response' => 200 )
		);
	}
}
