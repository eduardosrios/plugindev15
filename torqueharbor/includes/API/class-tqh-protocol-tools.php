<?php
/**
 * Native actionable calendar and local automation management.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Uses real records and selected controls without developer JSON/ID editors.
 *
 * @since 1.0.0
 */
final class TQH_Protocol_Tools {

	/**
	 * Renders the actual manager workflow in the shared Tools destination.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function tqh_render(): void {
		if ( ! current_user_can( 'tqh_manage_settings' ) ) {
			return;
		}
		$actor = TQH_Actor::tqh_current_user();
		$state = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $actor ): array {
				$result = array(
					'policy'      => TQH_Protocol_Policy::tqh_current( $unit ),
					'credentials' => array(),
					'feeds'       => array(),
					'resources'   => array(),
					'assets'      => array(),
					'previews'    => array(),
					'events'      => array(),
				);
				foreach ( TQH_API_Values::tqh_rows(
					$unit,
					'api_credential',
					array(
						'owner_id' => $actor->tqh_user_id(),
						'archived' => 0,
					)
				) as $row ) {
					$result['credentials'][] = TQH_API_Credentials::tqh_projection( $row );
				}
				foreach ( TQH_API_Values::tqh_rows(
					$unit,
					'calendar_feed',
					array(
						'owner_id' => $actor->tqh_user_id(),
						'archived' => 0,
					)
				) as $row ) {
					$result['feeds'][] = TQH_Calendar_Feeds::tqh_projection( $row );
				}
				foreach ( TQH_API_Values::tqh_rows(
					$unit,
					'resource',
					array(
						'archived' => 0,
						'status'   => 'active',
					)
				) as $row ) {
					if ( $actor->tqh_can( 'staff' === ( $row['data']['role'] ?? '' ) ? 'tqh_manage_staff' : 'tqh_manage_catalog' ) ) {
						$result['resources'][] = array_intersect_key( $row, array_flip( array( 'id', 'revision', 'label', 'code' ) ) );
					}
				}
				foreach ( TQH_API_Values::tqh_rows(
					$unit,
					'vehicle',
					array(
						'archived' => 0,
						'status'   => 'active',
					)
				) as $row ) {
					if ( TQH_Local_API::tqh_visible( $unit, $row, $actor ) ) {
						$result['assets'][] = array(
							'id'    => $row['id'],
							'label' => $row['label'],
						);
					}
				}
				if ( $result['policy']['data']['calendar_enabled'] ) {
					foreach ( array( 'booking', 'assessment_request', 'rental' ) as $type ) {
						foreach ( TQH_API_Values::tqh_rows( $unit, $type, array( 'archived' => 0 ) ) as $row ) {
							if ( is_string( $row['start_at'] ) && is_string( $row['end_at'] ) && TQH_Local_API::tqh_visible( $unit, $row, $actor ) ) {
								$result['events'][] = array(
									'id'       => $row['id'],
									'type'     => $type,
									'start_at' => $row['start_at'],
									'label'    => $row['label'],
								);
							}
						}
					}
				}
				$previews = TQH_API_Values::tqh_rows(
					$unit,
					'calendar_import',
					array(
						'owner_id' => $actor->tqh_user_id(),
						'status'   => 'preview',
						'archived' => 0,
					)
				);
				foreach ( array_slice( $previews, -10 ) as $row ) {
					if ( $row['end_at'] > gmdate( 'Y-m-d H:i:s' ) ) {
						$result['previews'][] = TQH_Calendar_Import::tqh_projection( $unit, $row );
					}
				}
				return $result;
			}
		);
		if ( $state instanceof WP_Error ) {
			echo '<div class="tqh-feedback" role="status">' . esc_html( $state->get_error_message() ) . '</div>';
			return;
		}
		echo '<section class="tqh-panel" id="tqh-local-protocols"><h2>' . esc_html__( 'Calendars and local automation', 'torqueharbor' ) . '</h2>';
		$result = TQH_Protocol_Admin::tqh_result();
		if ( array() !== $result ) {
			echo '<div class="tqh-feedback" role="status"><p>' . esc_html( $result['error'] ?? __( 'The selected local action was saved.', 'torqueharbor' ) ) . '</p></div>';
			foreach ( array(
				'token' => __( 'Copy this API credential now. It will not be shown again.', 'torqueharbor' ),
				'url'   => __( 'Copy this private subscription URL now. It will not be shown again.', 'torqueharbor' ),
			) as $field => $label ) {
				if ( isset( $result[ $field ] ) ) {
					echo '<p><label>' . esc_html( $label ) . '<br><input type="text" readonly autocomplete="off" spellcheck="false" class="large-text" value="' . esc_attr( $result[ $field ] ) . '"></label></p>';
				}
			}
		}
		echo '<p>' . esc_html__( 'All protocol switches start Off. Current authority, ownership and revisions apply to every read or mutation. Secrets are shown once, never saved in exports or operation receipts. If a response is lost, review existing credentials and revoke the uncertain entry before creating a replacement.', 'torqueharbor' ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=torqueharbor-advanced' ) ) . '">' . esc_html__( 'Open protocol switches in Advanced', 'torqueharbor' ) . '</a></p>';
		self::tqh_credentials( $state );
		self::tqh_feeds( $state );
		self::tqh_import( $state );
		self::tqh_events( $state );
		self::tqh_mcp( $state );
		echo '</section>';
	}

	/**
	 * Renders scoped issue and current-revision revoke controls.
	 *
	 * @since 1.0.0
	 * @param array $state Actual safe current management projection.
	 * @return void
	 */
	private static function tqh_credentials( array $state ): void {
		echo '<h3>' . esc_html__( 'Local API credentials', 'torqueharbor' ) . '</h3>';
		TQH_Protocol_Admin::tqh_form( 'credential_issue' );
		TQH_Protocol_Admin::tqh_input( 'label', __( 'Credential name', 'torqueharbor' ) );
		TQH_Protocol_Admin::tqh_input( 'expires_at', __( 'Expires at (UTC, at most 366 days)', 'torqueharbor' ), gmdate( 'Y-m-d\TH:i', time() + 30 * 86400 ), 'datetime-local' );
		echo '<fieldset><legend>' . esc_html__( 'Allow only the required operations', 'torqueharbor' ) . '</legend>';
		foreach ( array_keys( TQH_API_Operations::tqh_scopes() ) as $scope ) {
			echo '<p><label><input type="checkbox" name="scopes[]" value="' . esc_attr( $scope ) . '"> ' . esc_html( $scope ) . '</label></p>';
		}
		echo '</fieldset>';
		submit_button( __( 'Create credential and show once', 'torqueharbor' ), 'secondary' );
		echo '</form>';
		self::tqh_list( $state['credentials'], 'credential_revoke' );
	}

	/**
	 * Renders current authorized feed choices without raw subscription tokens.
	 *
	 * @since 1.0.0
	 * @param array $state Actual safe current management projection.
	 * @return void
	 */
	private static function tqh_feeds( array $state ): void {
		echo '<h3>' . esc_html__( 'Private calendar subscriptions', 'torqueharbor' ) . '</h3><p>' . esc_html__( 'Your calendar client subscribes to this local installation. This does not import or synchronize a Google, Outlook or Apple account. Anyone with the private URL can read its scoped minimal event data until expiry or revocation.', 'torqueharbor' ) . '</p>';
		TQH_Protocol_Admin::tqh_form( 'feed_issue' );
		TQH_Protocol_Admin::tqh_input( 'label', __( 'Subscription name', 'torqueharbor' ) );
		TQH_Protocol_Admin::tqh_input( 'expires_at', __( 'Expires at (UTC, at most 366 days)', 'torqueharbor' ), gmdate( 'Y-m-d\TH:i', time() + 90 * 86400 ), 'datetime-local' );
		echo '<p><label>' . esc_html__( 'Calendar scope', 'torqueharbor' ) . '<br><select name="subject"><option value="all:0">' . esc_html__( 'All appointments this account may view', 'torqueharbor' ) . '</option>';
		foreach ( $state['assets'] as $asset ) {
			echo '<option value="asset:' . esc_attr( (string) $asset['id'] ) . '">' . esc_html__( 'Vehicle:', 'torqueharbor' ) . ' ' . esc_html( $asset['label'] ) . '</option>';
		}
		foreach ( $state['resources'] as $resource ) {
			if ( 'staff' === $resource['code'] ) {
				echo '<option value="staff:' . esc_attr( (string) $resource['id'] ) . '">' . esc_html__( 'Staff:', 'torqueharbor' ) . ' ' . esc_html( $resource['label'] ) . '</option>';
			}
		}
		echo '</select></label></p>';
		submit_button( __( 'Create private subscription', 'torqueharbor' ), 'secondary' );
		echo '</form>';
		self::tqh_list( $state['feeds'], 'feed_revoke' );
	}

	/**
	 * Displays safe metadata and real revocation for owned credentials or feeds.
	 *
	 * @since 1.0.0
	 * @param array  $rows Actual safe owned identities.
	 * @param string $action Trusted fixed revocation action.
	 * @return void
	 */
	private static function tqh_list( array $rows, string $action ): void {
		if ( array() === $rows ) {
			echo '<p>' . esc_html__( 'No entries yet.', 'torqueharbor' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Status / expiry (UTC)', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Scope', 'torqueharbor' ) . '</th><th>' . esc_html__( 'Action', 'torqueharbor' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row['label'] ) . '</td><td>' . esc_html( $row['status'] . ' / ' . $row['expires_at'] ) . '</td><td>' . esc_html( isset( $row['scopes'] ) ? implode( ', ', $row['scopes'] ) : $row['scope'] ) . '</td><td>';
			if ( 'active' === $row['status'] ) {
				TQH_Protocol_Admin::tqh_form( $action );
				echo '<input type="hidden" name="id" value="' . esc_attr( (string) $row['id'] ) . '"><input type="hidden" name="revision" value="' . esc_attr( (string) $row['revision'] ) . '">';
				submit_button( __( 'Revoke', 'torqueharbor' ), 'secondary', 'submit', false );
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Renders real local upload, conflict preview and explicit selected apply.
	 *
	 * @since 1.0.0
	 * @param array $state Actual safe current management projection.
	 * @return void
	 */
	private static function tqh_import( array $state ): void {
		echo '<h3>' . esc_html__( 'Import calendar availability', 'torqueharbor' ) . '</h3><p>' . esc_html__( 'Upload a local ICS file up to 1 MiB. Choose the floating/all-day timezone and a UTC review window up to 366 days. At most 1,000 components and busy occurrences are accepted; recurrence scanning is bounded at 5,000. Unsupported or ambiguous input is refused. Existing reservations remain intact. Overlapping busy periods may be combined; an existing reservation or identical prior import prevents that occurrence from being applied.', 'torqueharbor' ) . '</p>';
		TQH_Protocol_Admin::tqh_form( 'import_preview', true );
		echo '<p><label>' . esc_html__( 'Resource', 'torqueharbor' ) . '<br><select required name="resource"><option value="">' . esc_html__( 'Select an actual resource', 'torqueharbor' ) . '</option>';
		foreach ( $state['resources'] as $resource ) {
			echo '<option value="' . esc_attr( $resource['id'] . ':' . $resource['revision'] ) . '">' . esc_html( $resource['label'] ) . '</option>';
		}
		echo '</select></label></p><p><label>' . esc_html__( 'Local iCalendar file', 'torqueharbor' ) . '<br><input required type="file" name="tqh_calendar_file" accept=".ics,text/calendar"></label></p>';
		TQH_Protocol_Admin::tqh_input( 'timezone', __( 'Timezone for floating and all-day values', 'torqueharbor' ), wp_timezone_string() );
		TQH_Protocol_Admin::tqh_input( 'from', __( 'Review from (UTC)', 'torqueharbor' ), gmdate( 'Y-m-d\TH:i' ), 'datetime-local' );
		TQH_Protocol_Admin::tqh_input( 'until', __( 'Review until (UTC)', 'torqueharbor' ), gmdate( 'Y-m-d\TH:i', time() + 30 * 86400 ), 'datetime-local' );
		submit_button( __( 'Preview busy times and conflicts', 'torqueharbor' ), 'secondary' );
		echo '</form>';
		foreach ( $state['previews'] as $preview ) {
			TQH_Protocol_Admin::tqh_form( 'import_apply' );
			echo '<h4>' . esc_html__( 'Select conflict-free busy times', 'torqueharbor' ) . '</h4><p>' . esc_html__( 'Preview expires (UTC):', 'torqueharbor' ) . ' ' . esc_html( $preview['expires_at'] ) . '</p><input type="hidden" name="id" value="' . esc_attr( (string) $preview['id'] ) . '"><input type="hidden" name="revision" value="' . esc_attr( (string) $preview['revision'] ) . '"><ul>';
			foreach ( $preview['events'] as $event ) {
				$labels   = array(
					'already_imported'     => __( 'Already imported', 'torqueharbor' ),
					'existing_reservation' => __( 'Conflicts with an existing reservation', 'torqueharbor' ),
					'existing_busy_time'   => __( 'Overlaps existing busy time; availability remains blocked', 'torqueharbor' ),
				);
				$blocking = array_diff( $event['conflicts'], array( 'existing_busy_time' ) );
				echo '<li><label><input type="checkbox" name="selected_indices[]" value="' . esc_attr( (string) $event['index'] ) . '" ' . disabled( array() !== $blocking, true, false ) . '> ' . esc_html( TQH_Time::tqh_label( $event['start_at'], 'UTC' ) . ' — ' . TQH_Time::tqh_label( $event['end_at'], 'UTC' ) . ' UTC' ) . '</label> ' . esc_html( implode( ', ', array_intersect_key( $labels, array_flip( $event['conflicts'] ) ) ) ) . '</li>';
			}
			echo '</ul>';
			submit_button( __( 'Apply selected busy times', 'torqueharbor' ), 'secondary' );
			echo '</form>';
		}
	}

	/**
	 * Links actual scheduled events to protected ICS and actual-data QR downloads.
	 *
	 * @since 1.0.0
	 * @param array $state Actual safe current management projection.
	 * @return void
	 */
	private static function tqh_events( array $state ): void {
		echo '<h3>' . esc_html__( 'Individual appointment calendars', 'torqueharbor' ) . '</h3><ul>';
		foreach ( $state['events'] as $event ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action' => 'tqh_calendar_download',
						'type'   => $event['type'],
						'id'     => $event['id'],
					),
					admin_url( 'admin-post.php' )
				),
				'tqh_calendar_download'
			);
			echo '<li>' . esc_html( $event['label'] . ' — ' . TQH_Time::tqh_label( $event['start_at'], 'UTC' ) . ' UTC' ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Download ICS', 'torqueharbor' ) . '</a>';
			if ( $state['policy']['data']['qr_enabled'] ) {
				echo ' · <a href="' . esc_url( add_query_arg( 'format', 'qr', $url ) ) . '">' . esc_html__( 'Download appointment QR', 'torqueharbor' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Supplies actual local setup directions without claiming a Claude session pass.
	 *
	 * @since 1.0.0
	 * @param array $state Actual safe current management projection.
	 * @return void
	 */
	private static function tqh_mcp( array $state ): void {
		echo '<h3>' . esc_html__( 'Claude Desktop / MCP setup', 'torqueharbor' ) . '</h3><p>' . esc_html( $state['policy']['data']['mcp_enabled'] ? __( 'On — local client setup and an actual Claude Desktop session remain unverified.', 'torqueharbor' ) : __( 'Off — no local MCP actions are authorized.', 'torqueharbor' ) ) . '</p><p>' . esc_html__( 'Use the verified PHP 8.3 CLI executable as the Claude Desktop command. Add the installed stdio.php path as its only argument. Supply TQH_WORDPRESS_ROOT and TQH_MCP_TOKEN through the private local environment. Create a credential with mcp and only the needed operation scopes. Keep the local client configuration private. Restart the client after changing its configuration; revoke the credential to stop later access.', 'torqueharbor' ) . '</p><dl><dt>' . esc_html__( 'Local stdio entrypoint', 'torqueharbor' ) . '</dt><dd><code>' . esc_html( dirname( __DIR__ ) . '/Integrations/MCP/stdio.php' ) . '</code></dd><dt>' . esc_html__( 'WordPress root environment value', 'torqueharbor' ) . '</dt><dd><code>' . esc_html( untrailingslashit( ABSPATH ) ) . '</code></dd></dl><p>' . esc_html__( 'The installation guide documents exact envelopes and supported operations. A local protocol probe is separate from actual Claude Desktop configuration and live client validation.', 'torqueharbor' ) . '</p>';
	}
}
