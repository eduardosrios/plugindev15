<?php
/**
 * Administration quick reference.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<section class="tqh-panel">
	<h2><?php esc_html_e( 'Quick reference', 'torqueharbor' ); ?></h2>
	<p><?php esc_html_e( 'Use the navigation above to open the workflows available to your role. Your permissions also determine which records and actions you can use.', 'torqueharbor' ); ?></p>
	<?php if ( is_file( TQH_PATH . 'documentation/index.html' ) ) : ?>
	<p><a href="<?php echo esc_url( $this->tqh_url( 'documentation/index.html' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Access Documentation for the full guide (opens in a new tab)', 'torqueharbor' ); ?></a></p>
	<?php endif; ?>
	<h3><?php esc_html_e( 'Set up your shop', 'torqueharbor' ); ?></h3>
	<ol>
		<li><?php esc_html_e( 'Use Catalog to prepare the services, resources and availability your shop offers. Use Settings for the registered booking, finance, maintenance and notification policies.', 'torqueharbor' ); ?></li>
		<li><?php esc_html_e( 'Create or review the customer and vehicle before scheduling work. Use Calendar for reservations, Work Orders for vehicle work and Rentals for individual-vehicle hire.', 'torqueharbor' ); ?></li>
		<li><?php esc_html_e( 'Review the saved record and its actual status after an action. A booking status, work order status and payment status describe different outcomes.', 'torqueharbor' ); ?></li>
	</ol>
	<dl class="tqh-reference">
		<dt><?php esc_html_e( 'Settings', 'torqueharbor' ); ?></dt><dd><?php esc_html_e( 'Save each section separately. Integration credentials stay private. A blank saved password field keeps its current secret; select its clear control to remove it.', 'torqueharbor' ); ?></dd>
		<dt><?php esc_html_e( 'Integration status', 'torqueharbor' ); ?></dt><dd><?php esc_html_e( 'For payments, Off prevents new checkout. Existing payments can still receive authenticated reconciliation, cancellation, refunds and signed receipts.', 'torqueharbor' ); ?> <?php esc_html_e( 'Configured credentials do not establish a verified connection. Review the stated missing setup and complete the provider checks before relying on live delivery or payments.', 'torqueharbor' ); ?></dd>
		<dt><?php esc_html_e( 'Advanced', 'torqueharbor' ); ?></dt><dd><?php esc_html_e( 'Category tabs keep unsaved values while you switch sections. Switching categories does not save changes.', 'torqueharbor' ); ?></dd>
		<dt><?php esc_html_e( 'Tools', 'torqueharbor' ); ?></dt><dd><?php esc_html_e( 'Read the affected scope before confirming an operation. If its result is unresolved, review the current records before retrying.', 'torqueharbor' ); ?></dd>
		<dt><?php esc_html_e( 'Help', 'torqueharbor' ); ?></dt><dd><?php esc_html_e( 'Docs and Support open in a new tab. Include the affected workflow and visible error when requesting help; never share passwords, private keys or customer data.', 'torqueharbor' ); ?></dd>
	</dl>
	<h3><?php esc_html_e( 'Continue after an interruption', 'torqueharbor' ); ?></h3>
	<p><?php esc_html_e( 'Reopen the affected record and review its current status before submitting the action again. A pending or unresolved result does not prove success or failure. Keep the operation reference when requesting help; do not create a new payment merely because a response was interrupted.', 'torqueharbor' ); ?></p>
	<p><a href="https://www.flaticon.com/free-icon/car-repair_226308"><?php esc_html_e( 'Car repair icon created by Smashicons - Flaticon', 'torqueharbor' ); ?></a></p>
</section>
