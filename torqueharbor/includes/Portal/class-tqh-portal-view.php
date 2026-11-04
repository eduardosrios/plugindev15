<?php
/**
 * Native protected account fragments, forms and authoritative quote review.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders escaped customer tasks without a raw record or JSON editor.
 *
 * @since 1.0.0
 */
final class TQH_Portal_View {

	/**
	 * Emits one native text control with a real label.
	 *
	 * @since 1.0.0
	 * @param string $name Fixed field name.
	 * @param string $label Translated customer label.
	 * @param string $value Current authorized or preserved value.
	 * @param string $type Optional. Native input type. Default text.
	 */
	private static function tqh_control( string $name, string $label, string $value = '', string $type = 'text' ): void {
		echo '<label class="tqh-portal-control">' . esc_html( $label ) . '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"></label>';
	}

	/**
	 * Opens a fixed-action native form with its displayed record revision.
	 *
	 * @since 1.0.0
	 * @param string $action Fixed portal action.
	 * @param array  $hidden Optional. Actual displayed identities and revisions.
	 */
	public static function tqh_open( string $action, array $hidden = array() ): void {
		echo '<form class="tqh-portal-form" data-tqh-action="' . esc_attr( $action ) . '">';
		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
	}

	/**
	 * Closes a native form with useful per-form feedback.
	 *
	 * @since 1.0.0
	 * @param string $label Translated real action label.
	 */
	public static function tqh_close( string $label ): void {
		echo '<button type="submit">' . esc_html( $label ) . '</button><p class="tqh-portal-form-status" role="status"></p></form>';
	}

	/**
	 * Formats integer minor money using the actual currency exponent.
	 *
	 * @since 1.0.0
	 * @param int    $minor Actual integer amount.
	 * @param string $currency Actual ISO currency.
	 * @return string Exact human amount without floating point arithmetic.
	 */
	public static function tqh_money( int $minor, string $currency ): string {
		$exponent = TQH_Pricing::tqh_known_currency_exponent( $currency );
		return null === $exponent ? __( 'Unsupported currency', 'torqueharbor' ) : $currency . ' ' . TQH_Money::tqh_to_decimal( $minor, $exponent );
	}

	/**
	 * Renders a protected coherent page after actual server authority checks.
	 *
	 * @since 1.0.0
	 * @param array     $page Current safe model page.
	 * @param TQH_Actor $actor Actual captured enclosing actor.
	 * @return string Escaped native fragment for the private REST response.
	 */
	public static function tqh_render( array $page, TQH_Actor $actor ): string {
		ob_start();
		echo '<h2 tabindex="-1">' . esc_html( TQH_Portal_Model::tqh_sections()[ $page['section'] ] ) . '</h2>';
		if ( ! $page['available'] ) {
			echo '<p role="status">' . esc_html( $page['context']['message'] ) . '</p>';
			return (string) ob_get_clean();
		}
		if ( ! empty( $page['context']['display_name'] ) ) {
			echo '<p>' . esc_html( $page['context']['display_name'] ) . '</p>';
		}
		if ( 'profile' === $page['section'] && ! empty( $page['context']['can_edit_account_profile'] ) ) {
			$profile = $page['context']['account_profile'];
			echo '<section class="tqh-portal-card"><h3>' . esc_html__( 'Portal display and time zone', 'torqueharbor' ) . '</h3>';
			self::tqh_open(
				'profile.save',
				array(
					'id'       => $profile['id'],
					'revision' => $profile['revision'],
				)
			);
			TQH_Catalog_Form::tqh_render( tqh_plugin(), TQH_Access::tqh_profile_fields(), array_intersect_key( $profile, TQH_Access::tqh_profile_fields() ), 'profile' );
			self::tqh_close( __( 'Save my portal profile', 'torqueharbor' ) );
			echo '</section>';
		}
		if ( 'staff' === $page['section'] ) {
			self::tqh_operations( $actor );
		}
		if ( ! $page['items'] ) {
			echo '<p>' . esc_html__( 'No matching records are currently available to this account.', 'torqueharbor' ) . '</p>';
		}
		foreach ( $page['items'] as $item ) {
			echo '<article class="tqh-portal-card"><h3>' . esc_html( $item['label'] ?? __( 'Account record', 'torqueharbor' ) ) . '</h3><p class="tqh-portal-state">' . esc_html( ucfirst( str_replace( '_', ' ', $item['status'] ?? '' ) ) ) . '</p>';
			if ( 'profile' === $page['section'] ) {
				self::tqh_contact( $item, ! empty( $page['context']['signed_in'] ) );
			} elseif ( 'staff' === $page['section'] ) {
				self::tqh_schedule( $item );
			} else {
				self::tqh_record( $item, $page['section'], $actor, $page['context']['timezone'] ?? 'UTC' );
			}
			echo '</article>';
		}
		if ( 'staff' === $page['section'] ) {
			foreach ( array(
				'appointments' => __( 'Assigned appointments', 'torqueharbor' ),
				'jobs'         => __( 'Assigned work orders', 'torqueharbor' ),
				'customers'    => __( 'Assigned customer contacts', 'torqueharbor' ),
			) as $section => $label ) {
				echo '<h3>' . esc_html( $label ) . '</h3>';
				foreach ( $page['context'][ $section ] as $item ) {
					echo '<article class="tqh-portal-card"><h4>' . esc_html( $item['label'] ) . '</h4>';
					self::tqh_record( $item, $section, $actor, $page['context']['timezone'] ?? 'UTC' );
					echo '</article>';
				}
				echo '<p>' . esc_html__( 'Matching assigned records:', 'torqueharbor' ) . ' ' . esc_html( (string) $page['context'][ $section . '_total' ] ) . '</p>';
			}
		}
		if ( 'profile' === $page['section'] ) {
			echo '<p><a href="' . esc_url( wp_lostpassword_url() ) . '">' . esc_html__( 'Request a WordPress password reset', 'torqueharbor' ) . '</a></p><p>' . esc_html__( 'Password reset and verification emails depend on the configured mail service. A queued message does not confirm delivery.', 'torqueharbor' ) . '</p>';
			if ( function_exists( 'tqh_identity_facebook_render' ) && 0 < $actor->tqh_user_id() ) {
				tqh_identity_facebook_render();
			}
		}
		echo '<p>' . esc_html__( 'Matching records:', 'torqueharbor' ) . ' ' . esc_html( (string) $page['total'] ) . '</p><div class="tqh-portal-pagination">';
		if ( 0 < $page['offset'] ) {
			echo '<button type="button" data-tqh-page="' . esc_attr( (string) max( 0, $page['offset'] - $page['limit'] ) ) . '">' . esc_html__( 'Previous', 'torqueharbor' ) . '</button>';
		}
		$more = $page['offset'] + $page['limit'] < $page['total'];
		if ( 'staff' === $page['section'] ) {
			foreach ( array( 'appointments', 'jobs', 'customers' ) as $section ) {
				$more = $more || $page['offset'] + $page['limit'] < $page['context'][ $section . '_total' ];
			}
		}
		if ( $more ) {
			echo '<button type="button" data-tqh-page="' . esc_attr( (string) ( $page['offset'] + $page['limit'] ) ) . '">' . esc_html__( 'Next', 'torqueharbor' ) . '</button>';
		}
		echo '</div>';
		return (string) ob_get_clean();
	}

	/**
	 * Links current operational managers to their existing native workspaces.
	 *
	 * @since 1.0.0
	 * @param TQH_Actor $actor Actual account whose capabilities govern each destination.
	 */
	private static function tqh_operations( TQH_Actor $actor ): void {
		$destinations = array(
			'tqh_manage_bookings'    => array( __( 'Calendar', 'torqueharbor' ), 'torqueharbor-calendar' ),
			'tqh_manage_customers'   => array( __( 'Customers', 'torqueharbor' ), 'torqueharbor-customers' ),
			'tqh_manage_vehicles'    => array( __( 'Vehicles', 'torqueharbor' ), 'torqueharbor-vehicles' ),
			'tqh_manage_work_orders' => array( $actor->tqh_can( 'tqh_manage_payments' ) ? __( 'Work orders and payments', 'torqueharbor' ) : __( 'Work orders', 'torqueharbor' ), 'torqueharbor-work-orders' ),
			'tqh_manage_rentals'     => array( __( 'Rentals', 'torqueharbor' ), 'torqueharbor-rentals' ),
			'tqh_view_reports'       => array( __( 'Reports', 'torqueharbor' ), 'torqueharbor-reports' ),
		);
		$links        = array();
		foreach ( $destinations as $capability => $destination ) {
			if ( $actor->tqh_can( $capability ) ) {
				$links[] = $destination;
			}
		}
		if ( ! $links ) {
			return;
		}
		echo '<section class="tqh-portal-card"><h3>' . esc_html__( 'Operational workspace', 'torqueharbor' ) . '</h3><ul>';
		foreach ( $links as $link ) {
			echo '<li><a href="' . esc_url( add_query_arg( 'page', $link[1], admin_url( 'admin.php' ) ) ) . '">' . esc_html( $link[0] ) . '</a></li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Renders actual business contact fields, verified linking and consent preference.
	 *
	 * @since 1.0.0
	 * @param array $item Safe current customer profile.
	 * @param bool  $signed_in Whether contact editing has a positive account context.
	 */
	private static function tqh_contact( array $item, bool $signed_in ): void {
		if ( $signed_in ) {
			self::tqh_open(
				'contact.save',
				array(
					'id'       => $item['id'],
					'revision' => $item['revision'],
				)
			);
			foreach ( array(
				'name'            => __( 'Name', 'torqueharbor' ),
				'email'           => __( 'Email', 'torqueharbor' ),
				'phone'           => __( 'Phone', 'torqueharbor' ),
				'company'         => __( 'Company', 'torqueharbor' ),
				'billing_address' => __( 'Billing address', 'torqueharbor' ),
			) as $name => $label ) {
				self::tqh_control( $name, $label, $item['contact'][ $name ] ?? '', 'email' === $name ? 'email' : 'text' );
			}
			TQH_Field_Form::tqh_render(
				$item['definitions'],
				'profile',
				array(),
				$item['custom_fields'],
				'tqh_answers',
				false,
				false,
				static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $item ): void {
					TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $item['id'], 0, true );
				}
			);
			self::tqh_close( __( 'Save contact details', 'torqueharbor' ) );
		}
		echo '<p>' . esc_html( $item['email_verified'] ? __( 'Current contact verified.', 'torqueharbor' ) : __( 'Verify the current contact before requesting an account link.', 'torqueharbor' ) ) . '</p>';
		if ( ! $item['email_verified'] ) {
			self::tqh_open( 'verification.issue', array( 'customer_id' => $item['id'] ) );
			self::tqh_close( __( 'Send contact verification code', 'torqueharbor' ) );
			self::tqh_open( 'verification.check', array( 'customer_id' => $item['id'] ) );
			self::tqh_control( 'code', __( 'Six-digit email code', 'torqueharbor' ) );
			self::tqh_close( __( 'Verify current contact', 'torqueharbor' ) );
		} else {
			self::tqh_open( 'link.issue', array( 'customer_id' => $item['id'] ) );
			self::tqh_close( __( 'Email an expiring account claim link', 'torqueharbor' ) );
		}
		if ( $signed_in && function_exists( 'tqh_marketing_render_preference' ) ) {
			tqh_marketing_render_preference( $item['id'] );
		}
	}

	/**
	 * Renders only the granted own schedule sections, preserving other policy fields.
	 *
	 * @since 1.0.0
	 * @param array $item Current actual staff resource and exact allowed sections.
	 */
	private static function tqh_schedule( array $item ): void {
		echo '<p>' . esc_html__( 'Hours use this resource time zone. Enter local HH:MM times; 24:00 closes at midnight. Existing appointments must remain supported.', 'torqueharbor' ) . '</p>';
		foreach ( $item['sections'] as $section ) {
			$schema = TQH_Access::tqh_schedule_section( $section );
			$fields = array_intersect_key( TQH_Resource_Policy::tqh_fields(), array_flip( $schema['fields'] ) );
			echo '<details><summary>' . esc_html( ucfirst( str_replace( '_', ' ', $section ) ) ) . '</summary>';
			self::tqh_open(
				'schedule.save',
				array(
					'resource_id' => $item['id'],
					'revision'    => $item['revision'],
					'section'     => $section,
				)
			);
			TQH_Catalog_Form::tqh_render( tqh_plugin(), $fields, array_intersect_key( $item['schedule'], $fields ), 'values' );
			self::tqh_close( __( 'Save this schedule section', 'torqueharbor' ) );
			echo '</details>';
		}
	}

	/**
	 * Renders the actual safe record facts and supported current actions.
	 *
	 * @since 1.0.0
	 * @param array     $item Authorized current projection.
	 * @param string    $section Fixed current destination.
	 * @param TQH_Actor $actor Actual enclosing identity.
	 * @param string    $timezone Optional. Actual saved display time zone. Default UTC.
	 */
	private static function tqh_record( array $item, string $section, TQH_Actor $actor, string $timezone = 'UTC' ): void {
		if ( 'entitlements' === $section ) {
			echo '<p>' . esc_html( $item['usable_now'] ? __( 'This entitlement is currently usable.', 'torqueharbor' ) : __( 'This entitlement is not currently usable. Remaining units alone do not confirm active status, payment or validity.', 'torqueharbor' ) ) . '</p>';
			echo '<p>' . esc_html__( 'Purchase amount', 'torqueharbor' ) . ': ' . esc_html( self::tqh_money( $item['amount_minor'], $item['currency'] ) ) . '</p>';
			if ( null !== $item['expires_at'] ) {
				$expires = TQH_Catalog_Selection::tqh_instant( $item['expires_at'] )->setTimezone( new DateTimeZone( $timezone ) )->format( 'Y-m-d H:i:s P' );
				echo '<p>' . esc_html__( 'Expires', 'torqueharbor' ) . ': ' . esc_html( $expires . ' (' . $timezone . ')' ) . '</p>';
			}
			foreach ( $item['pools'] as $pool ) {
				echo '<p>' . esc_html( $pool['label'] ) . ': ' . esc_html( (string) $item['remaining'][ $pool['key'] ] ) . ' ' . esc_html__( 'units remaining', 'torqueharbor' ) . '</p>';
			}
			echo '<button type="button" data-tqh-section="balances">' . esc_html__( 'Review actual account balances', 'torqueharbor' ) . '</button>';
		}
		if ( isset( $item['state']['triggers'] ) ) {
			echo '<p>' . esc_html( $item['state']['due'] ? __( 'Maintenance is due.', 'torqueharbor' ) : ( $item['state']['upcoming'] ? __( 'Maintenance is upcoming.', 'torqueharbor' ) : __( 'No configured threshold is currently due.', 'torqueharbor' ) ) ) . '</p>';
			if ( $item['state']['unknown'] ) {
				echo '<p>' . esc_html__( 'A required current reading is unknown. This does not confirm that maintenance is clear.', 'torqueharbor' ) . '</p>';
			}
			foreach ( $item['state']['triggers'] as $kind => $trigger ) {
				if ( isset( $trigger['at'] ) ) {
					$at = TQH_Catalog_Selection::tqh_instant( $trigger['at'] )->setTimezone( new DateTimeZone( $timezone ) )->format( 'Y-m-d H:i:s P' );
					echo '<p>' . esc_html__( 'Scheduled threshold', 'torqueharbor' ) . ': ' . esc_html( $at . ' (' . $timezone . ')' ) . '</p>';
				} elseif ( isset( $trigger['threshold_milli'] ) ) {
					$unit   = 'engine' === $kind ? 'h' : $item['odometer_unit'];
					$actual = null === $trigger['actual_milli'] ? __( 'Unknown', 'torqueharbor' ) : TQH_Money::tqh_to_decimal( $trigger['actual_milli'], 3 );
					echo '<p>' . esc_html( 'engine' === $kind ? __( 'Engine hours', 'torqueharbor' ) : __( 'Odometer', 'torqueharbor' ) ) . ': ' . esc_html( $actual . ' / ' . TQH_Money::tqh_to_decimal( $trigger['threshold_milli'], 3 ) . ' ' . $unit ) . '</p>';
				}
			}
		}
		if ( 'rentals' === $section ) {
			self::tqh_open( 'rental.detail', array( 'id' => $item['id'] ) );
			self::tqh_close( __( 'View rental agreement and recorded conditions', 'torqueharbor' ) );
			echo '<div class="tqh-portal-rental-detail"></div>';
			if ( 'scheduled' === $item['status'] ) {
				self::tqh_open(
					'rental.cancel',
					array(
						'id'       => $item['id'],
						'revision' => $item['revision'],
					)
				);
				self::tqh_control( 'reason', __( 'Reason for rental cancellation', 'torqueharbor' ) );
				self::tqh_close( __( 'Cancel this rental', 'torqueharbor' ) );
				echo '<details><summary>' . esc_html__( 'Review a different rental interval', 'torqueharbor' ) . '</summary>';
				self::tqh_open(
					'rental.quote',
					array(
						'id'       => $item['id'],
						'revision' => $item['revision'],
					)
				);
				self::tqh_control( 'start_at', __( 'New pickup in UTC: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), $item['start_at'] );
				self::tqh_control( 'end_at', __( 'New return in UTC: YYYY-MM-DD HH:MM:SS', 'torqueharbor' ), $item['end_at'] );
				self::tqh_close( __( 'Check actual rental price and availability', 'torqueharbor' ) );
				echo '<div class="tqh-portal-quote"></div></details>';
			}
		}
		foreach ( array(
			'start_at' => __( 'Starts', 'torqueharbor' ),
			'end_at'   => __( 'Ends', 'torqueharbor' ),
		) as $name => $label ) {
			if ( ! empty( $item[ $name ] ) ) {
				$local = TQH_Catalog_Selection::tqh_instant( $item[ $name ] )->setTimezone( new DateTimeZone( $timezone ) )->format( 'Y-m-d H:i:s P' );
				echo '<p>' . esc_html( $label ) . ': <time datetime="' . esc_attr( str_replace( ' ', 'T', $item[ $name ] ) . 'Z' ) . '">' . esc_html( $local . ' (' . $timezone . ')' ) . '</time></p>';
			}
		}
		foreach ( array_merge( $item['contact'] ?? array(), $item['details'] ?? array() ) as $name => $value ) {
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				echo '<p><strong>' . esc_html( ucfirst( str_replace( '_', ' ', $name ) ) ) . ':</strong> ' . esc_html( (string) $value ) . '</p>';
			}
		}
		if ( isset( $item['balance'] ) ) {
			foreach ( array(
				'due_minor'            => __( 'Due', 'torqueharbor' ),
				'paid_minor'           => __( 'Paid', 'torqueharbor' ),
				'prepayment_due_minor' => __( 'Required prepayment still due', 'torqueharbor' ),
			) as $name => $label ) {
				if ( isset( $item['balance'][ $name ] ) ) {
					echo '<p>' . esc_html( $label ) . ': ' . esc_html( self::tqh_money( $item['balance'][ $name ], $item['currency'] ?? $item['balance']['currency'] ) ) . '</p>';
				}
			}
			echo '<p>' . esc_html__( 'Payment, approval and reserved capacity are separate. No payment has been inferred from this page.', 'torqueharbor' ) . '</p>';
			if ( 'balances' === $section ) {
				echo '<div data-tqh-account-payment="' . esc_attr( (string) $item['id'] ) . '" data-tqh-account-revision="' . esc_attr( (string) $item['revision'] ) . '"></div>';
			}
		}
		if ( 'appointments' === $section ) {
			$hidden = array(
				'id'       => $item['id'],
				'revision' => $item['revision'],
			);
			if ( ! empty( $item['can_cancel'] ) || ! empty( $item['can_manage'] ) ) {
				self::tqh_open( 'booking.cancel', array_merge( $hidden, array( 'type' => $item['type'] ) ) );
				self::tqh_control( 'reason', __( 'Reason for cancellation', 'torqueharbor' ) );
				self::tqh_close( __( 'Cancel this appointment or request', 'torqueharbor' ) );
			}
			if ( ! empty( $item['can_reschedule'] ) || ! empty( $item['can_manage'] ) ) {
				echo '<details class="tqh-portal-reschedule"><summary>' . esc_html__( 'Choose a new appointment time', 'torqueharbor' ) . '</summary>';
				echo '<p>' . esc_html__( 'Reviewing a mobile visit sends its address to Google Maps only when the service provider has enabled and configured travel pricing.', 'torqueharbor' ) . '</p>';
				self::tqh_open( 'reschedule.slots', $hidden );
				self::tqh_control( 'date', __( 'Date in the service location time zone', 'torqueharbor' ), '', 'date' );
				self::tqh_close( __( 'Find actual available times', 'torqueharbor' ) );
				echo '<div class="tqh-portal-slots"></div><div class="tqh-portal-quote"></div></details>';
			}
			if ( ! empty( $item['can_manage'] ) ) {
				foreach ( array(
					'start'    => __( 'Start assigned appointment', 'torqueharbor' ),
					'no_show'  => __( 'Record no-show', 'torqueharbor' ),
					'complete' => __( 'Complete assigned appointment', 'torqueharbor' ),
				) as $operation => $label ) {
					self::tqh_open( 'booking.' . $operation, $hidden );
					self::tqh_control( 'reason', __( 'Operational note', 'torqueharbor' ) );
					self::tqh_close( $label );
				}
			}
		}
		if ( ! empty( $item['can_resolve'] ) ) {
			self::tqh_open(
				'maintenance.resolve',
				array(
					'due_id'   => $item['id'],
					'revision' => $item['revision'],
				)
			);
			echo '<label>' . esc_html__( 'Reminder decision', 'torqueharbor' ) . '<select name="action"><option value="handled">' . esc_html__( 'Handled', 'torqueharbor' ) . '</option><option value="dismissed">' . esc_html__( 'Dismiss', 'torqueharbor' ) . '</option></select></label>';
			self::tqh_control( 'note', __( 'Reminder note', 'torqueharbor' ) );
			self::tqh_close( __( 'Save reminder decision', 'torqueharbor' ) );
			echo '<p>' . esc_html__( 'This records your reminder decision. It does not record a performed service or clear a rental safety block.', 'torqueharbor' ) . '</p>';
		}
		if ( 'documents' === $section ) {
			foreach ( array(
				'pdf' => __( 'Download protected PDF', 'torqueharbor' ),
				'xml' => __( 'Download protected XML', 'torqueharbor' ),
			) as $format => $label ) {
				$url = wp_nonce_url(
					add_query_arg(
						array(
							'action'      => 'tqh_document_download',
							'document_id' => $item['id'],
							'format'      => $format,
						),
						admin_url( 'admin-post.php' )
					),
					'tqh_document_download'
				);
				echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a> ';
			}
		}
		if ( 'jobs' === $section && 0 < ( $item['estimate_revision_id'] ?? 0 ) && function_exists( 'tqh_estimates_render' ) ) {
			$estimate = TQH_Estimates::tqh_get( $item['estimate_revision_id'], $actor );
			if ( ! is_wp_error( $estimate ) ) {
				self::tqh_estimate_mount( $item['estimate_revision_id'] );
			}
		}
	}

	/**
	 * Emits the existing safe approval mount through a narrow explicit HTML allowlist.
	 *
	 * @since 1.0.0
	 * @param int $revision_id Actual currently authorized immutable proposal revision.
	 */
	private static function tqh_estimate_mount( int $revision_id ): void {
		$allowed = array();
		foreach ( array( 'section', 'div', 'p', 'h3', 'table', 'caption', 'thead', 'tbody', 'tr', 'th', 'td', 'form', 'label', 'input', 'button', 'textarea' ) as $tag ) {
			$allowed[ $tag ] = array(
				'class'        => true,
				'role'         => true,
				'data-*'       => true,
				'hidden'       => true,
				'type'         => true,
				'inputmode'    => true,
				'autocomplete' => true,
				'maxlength'    => true,
				'pattern'      => true,
				'value'        => true,
			);
		}
		echo wp_kses( tqh_estimates_render( $revision_id ), $allowed );
	}

	/**
	 * Renders the exact authoritative replacement quote and current booking answers.
	 *
	 * @since 1.0.0
	 * @param array     $quote Actual safe quote DTO returned by the guarded producer.
	 * @param TQH_Actor $actor Actual customer or currently assigned authorized staff.
	 * @return string|WP_Error Native price review or current authority failure.
	 */
	public static function tqh_quote( array $quote, TQH_Actor $actor ): string|WP_Error {
		$selection = $quote['selection'];
		$rental    = 0 < ( $selection['reschedule_rental_id'] ?? 0 );
		$context   = tqh_plugin()->tqh_records()->tqh_snapshot(
			static function ( TQH_Unit_Of_Work $unit ) use ( $selection, $actor, $rental ): array {
				$booking  = $rental ? TQH_Rentals::tqh_access( $unit, $selection['reschedule_rental_id'], $actor ) : TQH_Bookings::tqh_access( $unit, 'booking', $selection['reschedule_booking_id'], $actor );
				$revision = $rental ? $selection['reschedule_rental_revision'] : $selection['reschedule_booking_revision'];
				TQH_Data::tqh_require( $booking['revision'] === $revision );
				$location = $unit->tqh_get_record( 'location', $booking['location_id'] );
				TQH_Data::tqh_require( null !== $location && 0 === $location['archived'] );
				return array(
					'booking'       => $booking,
					'timezone'      => $location['data']['timezone'],
					'fields'        => TQH_Fields::tqh_definitions( $unit, 'booking' ),
					'driver_fields' => $rental ? TQH_Fields::tqh_definitions( $unit, 'driver' ) : array(),
				);
			}
		);
		if ( is_wp_error( $context ) ) {
			return $context;
		}
		ob_start();
		$zone  = new DateTimeZone( $context['timezone'] );
		$start = TQH_Catalog_Selection::tqh_instant( $selection['start_at'] )->setTimezone( $zone )->format( 'Y-m-d H:i:s P' );
		$end   = TQH_Catalog_Selection::tqh_instant( $quote['end_at'] )->setTimezone( $zone )->format( 'Y-m-d H:i:s P' );
		echo '<h4>' . esc_html__( 'Review this exact replacement quote', 'torqueharbor' ) . '</h4><p>' . esc_html( $context['booking']['label'] . ': ' . $start . ' – ' . $end . ' (' . $context['timezone'] . ')' ) . '</p>';
		$pricing = $quote['pricing'];
		foreach ( array(
			'net_minor'   => __( 'Net charges', 'torqueharbor' ),
			'tax_minor'   => __( 'Taxes', 'torqueharbor' ),
			'gross_minor' => __( 'Total charges', 'torqueharbor' ),
		) as $key => $label ) {
			echo '<p>' . esc_html( $label ) . ': ' . esc_html( self::tqh_money( $pricing['known_charges'][ $key ], $pricing['currency'] ) ) . '</p>';
		}
		echo '<p>' . esc_html( $quote['agreement']['text'] ) . '</p><p>' . esc_html__( 'The quote expires at', 'torqueharbor' ) . ' ' . esc_html( $quote['expires_at'] . ' UTC' ) . '</p>';
		if ( 'available' === $quote['availability']['state'] ) {
			self::tqh_open(
				$rental ? 'rental.reschedule' : 'reschedule.confirm',
				array(
					'id'             => $context['booking']['id'],
					'revision'       => $context['booking']['revision'],
					'quote_id'       => $quote['id'],
					'quote_revision' => $quote['revision'],
				)
			);
			self::tqh_control( 'reason', __( 'Reason for rescheduling', 'torqueharbor' ) );
			echo '<div class="tqh-portal-booking-answers">';
			TQH_Field_Form::tqh_render(
				$context['fields'],
				'booking',
				array( $selection['service_id'] ),
				$context['booking']['data']['custom_fields'] ?? array(),
				'tqh_answers',
				false,
				false,
				static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $selection ): void {
					TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $selection['customer_id'], $selection['vehicle_id'], true );
				}
			);
			echo '</div>';
			if ( $rental ) {
				echo '<div class="tqh-portal-driver-answers">';
				TQH_Field_Form::tqh_render(
					$context['driver_fields'],
					'driver',
					array( $selection['service_id'] ),
					$context['booking']['data']['driver_fields'] ?? array(),
					'tqh_driver_answers',
					false,
					false,
					static function ( array $field, string $name, mixed $value, bool $disabled ) use ( $selection ): void {
						TQH_Private_Files::tqh_render_control( $field, $name, $value, $disabled, $selection['customer_id'], $selection['vehicle_id'], true );
					}
				);
				echo '</div>';
			}
			echo '<label><input type="checkbox" name="accepted" value="1" required> ' . esc_html__( 'I accept this exact replacement quote and its displayed agreement.', 'torqueharbor' ) . '</label>';
			self::tqh_close( __( 'Confirm this exact replacement quote', 'torqueharbor' ) );
		} else {
			echo '<p role="alert">' . esc_html__( 'This replacement is unavailable. Choose another current time before confirming.', 'torqueharbor' ) . '</p>';
		}
		return (string) ob_get_clean();
	}

	/**
	 * Renders recorded rental facts and protected immutable condition documents.
	 *
	 * @since 1.0.0
	 * @param array $item Actual ownership-checked D06 detail DTO.
	 * @return string Safe native detail; no raw driver or storage information.
	 */
	public static function tqh_rental_detail( array $item ): string {
		ob_start();
		$agreement = '' !== $item['agreement']['text'] ? $item['agreement']['text'] : __( 'No agreement text was configured for this reservation.', 'torqueharbor' );
		echo '<h4>' . esc_html__( 'Rental agreement and recorded conditions', 'torqueharbor' ) . '</h4><p>' . esc_html( $agreement ) . '</p>';
		if ( ! $item['inspections'] ) {
			echo '<p>' . esc_html__( 'No pickup or return inspection has been recorded.', 'torqueharbor' ) . '</p>';
		}
		foreach ( $item['inspections'] as $inspection ) {
			echo '<h5>' . esc_html( ucfirst( $inspection['event'] ) ) . '</h5><p>' . esc_html( $inspection['occurred_at'] . ' UTC' ) . '</p><p>' . esc_html__( 'Recorded odometer', 'torqueharbor' ) . ': ' . esc_html( TQH_Money::tqh_to_decimal( $inspection['odometer_milli'], 3 ) . ' ' . $inspection['odometer_unit'] ) . '</p><p>' . esc_html__( 'Recorded fuel', 'torqueharbor' ) . ': ' . esc_html( TQH_Money::tqh_to_decimal( $inspection['fuel_milli'], 3 ) ) . '</p>';
			foreach ( $inspection['checklist'] as $check ) {
				$result = null === $check['result'] ? __( 'Not recorded', 'torqueharbor' ) : ( $check['result'] ? __( 'Yes', 'torqueharbor' ) : __( 'No', 'torqueharbor' ) );
				echo '<p>' . esc_html( $check['label'] ) . ': ' . esc_html( $result ) . '</p>';
			}
			foreach ( $inspection['damage'] as $damage ) {
				echo '<p>' . esc_html( ucfirst( $damage['area'] ) . ': ' . $damage['description'] ) . ' (' . esc_html__( 'Area position X/Y', 'torqueharbor' ) . ': ' . esc_html( TQH_Money::tqh_to_decimal( $damage['x_milli'], 1 ) . '% / ' . TQH_Money::tqh_to_decimal( $damage['y_milli'], 1 ) . '%' ) . ')</p>';
			}
			foreach ( $inspection['photos'] as $photo ) {
				echo '<button type="button" data-tqh-private-download="' . esc_attr( (string) $photo['id'] ) . '">' . esc_html( $photo['label'] ) . '</button> ';
			}
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'        => 'tqh_rental_condition',
						'inspection_id' => $inspection['id'],
					),
					admin_url( 'admin-post.php' )
				),
				'tqh_rental_condition'
			);
			echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Download protected condition PDF', 'torqueharbor' ) . '</a></p>';
		}
		foreach ( $item['contract_documents'] as $document ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'      => 'tqh_document_download',
						'document_id' => $document['id'],
						'format'      => 'pdf',
					),
					admin_url( 'admin-post.php' )
				),
				'tqh_document_download'
			);
			echo '<p><a href="' . esc_url( $url ) . '">' . esc_html( $document['number'] ) . '</a></p>';
		}
		return (string) ob_get_clean();
	}
}
