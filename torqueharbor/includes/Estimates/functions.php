<?php
/**
 * Owned public approval surface using the real same-origin estimate API.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders actual owner approvals without duplicating domain authorization.
 *
 * @since 1.0.0
 * @param int $revision_id Actual immutable estimate revision ID.
 * @return string Safe mount markup; private details load only after authorization.
 */
function tqh_estimates_render( int $revision_id ): string {
	if ( 0 >= $revision_id ) {
		return '';
	}
	wp_enqueue_script( 'tqh-estimate-approval', plugin_dir_url( __FILE__ ) . 'assets/approval.js', array(), TQH_VERSION, true );
	ob_start();
	?>
	<section class="tqh-estimate-approval" data-tqh-estimate="<?php echo esc_attr( (string) $revision_id ); ?>" data-tqh-rest-nonce="<?php echo esc_attr( is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '' ); ?>" data-tqh-rest="<?php echo esc_url( rest_url( 'torqueharbor/v1/' ) ); ?>" data-tqh-error="<?php esc_attr_e( 'The estimate could not be loaded. Sign in as its owner or contact the service provider.', 'torqueharbor' ); ?>" data-tqh-saved="<?php esc_attr_e( 'Your exact estimate decision was recorded.', 'torqueharbor' ); ?>" data-tqh-code-sent="<?php esc_attr_e( 'A verification request was queued for your current email address.', 'torqueharbor' ); ?>" data-tqh-code-verified="<?php esc_attr_e( 'The current estimate verification code was accepted.', 'torqueharbor' ); ?>">
		<h3><?php esc_html_e( 'Review repair estimate', 'torqueharbor' ); ?></h3>
		<p role="status" data-tqh-estimate-status><?php esc_html_e( 'Loading your authorized estimate…', 'torqueharbor' ); ?></p>
		<div data-tqh-estimate-detail hidden>
			<p data-tqh-estimate-identity></p>
			<p data-tqh-estimate-agreement></p>
			<table>
				<caption><?php esc_html_e( 'Additional repair scope', 'torqueharbor' ); ?></caption>
				<thead><tr><th><?php esc_html_e( 'Item', 'torqueharbor' ); ?></th><th><?php esc_html_e( 'Net', 'torqueharbor' ); ?></th><th><?php esc_html_e( 'Tax', 'torqueharbor' ); ?></th><th><?php esc_html_e( 'Total', 'torqueharbor' ); ?></th></tr></thead>
				<tbody data-tqh-estimate-lines></tbody>
			</table>
			<p data-tqh-estimate-total></p>
			<p><?php esc_html_e( 'These are additional repair charges. Existing booking or assessment charges remain separate. Payment does not approve repair work.', 'torqueharbor' ); ?></p>
			<div data-tqh-estimate-proof hidden>
				<button type="button" data-tqh-estimate-issue><?php esc_html_e( 'Send verification code', 'torqueharbor' ); ?></button>
				<label><?php esc_html_e( 'Six-digit verification code', 'torqueharbor' ); ?> <input type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]{6}" data-tqh-estimate-code></label>
				<button type="button" data-tqh-estimate-verify><?php esc_html_e( 'Verify this estimate', 'torqueharbor' ); ?></button>
			</div>
			<form data-tqh-estimate-decision hidden>
				<p><label><input type="checkbox" data-tqh-estimate-accepted> <?php esc_html_e( 'I authorize this exact itemized repair scope and agreement.', 'torqueharbor' ); ?></label></p>
				<p><label><?php esc_html_e( 'Decision note', 'torqueharbor' ); ?> <textarea maxlength="2000" data-tqh-estimate-note></textarea></label></p>
				<button type="submit" value="approved"><?php esc_html_e( 'Approve this revision', 'torqueharbor' ); ?></button>
				<button type="submit" value="rejected"><?php esc_html_e( 'Reject this revision', 'torqueharbor' ); ?></button>
			</form>
		</div>
	</section>
	<?php
	return (string) ob_get_clean();
}
