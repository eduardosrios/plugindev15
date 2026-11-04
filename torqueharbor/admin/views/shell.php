<?php
/**
 * Shared TorqueHarbor administration shell.
 *
 * @package TorqueHarbor
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap tqh-admin">
	<header class="tqh-header">
		<div class="tqh-brand">
			<img src="<?php echo esc_url( $this->tqh_url( 'assets/images/torqueharbor-mark.png' ) ); ?>" width="44" height="44" alt="" />
			<div><p class="tqh-brand-name">TorqueHarbor</p><p><?php esc_html_e( 'Vehicle maintenance, reservations and rentals', 'torqueharbor' ); ?></p></div>
		</div>
		<div class="tqh-header-actions">
			<a class="tqh-header-button" href="<?php echo esc_url( is_file( TQH_PATH . 'documentation/index.html' ) ? $this->tqh_url( 'documentation/index.html' ) : admin_url( 'admin.php?page=torqueharbor-instructions' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Docs', 'torqueharbor' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'torqueharbor' ); ?></span></a>
			<a class="tqh-header-button" href="https://codecanyon.net/user/webdesigntrade" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Support', 'torqueharbor' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'torqueharbor' ); ?></span></a>
		</div>
	</header>
	<nav class="tqh-navigation" aria-label="<?php esc_attr_e( 'TorqueHarbor', 'torqueharbor' ); ?>">
		<?php foreach ( $this->tqh_pages() as $tqh_key => $tqh_page ) : ?>
			<?php
			if ( ! current_user_can( $tqh_page[2] ) || ! $this->tqh_has_screen( $tqh_key ) ) {
				continue; }
			?>
			<a href="<?php echo esc_url( 'support' === $tqh_key ? 'https://codecanyon.net/user/webdesigntrade' : admin_url( 'admin.php?page=' . $tqh_page[1] ) ); ?>"<?php echo $screen === $tqh_key ? ' aria-current="page"' : ''; ?>
			<?php
			if ( 'support' === $tqh_key ) :
				?>
				target="_blank" rel="noopener noreferrer"<?php endif; ?>><?php echo esc_html( $tqh_page[0] ); ?>
				<?php
				if ( 'support' === $tqh_key ) :
					?>
				<span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'torqueharbor' ); ?></span><?php endif; ?></a>
		<?php endforeach; ?>
	</nav>
	<main class="tqh-content">
		<h1><?php echo esc_html( $title ); ?></h1>
		<?php $this->tqh_render_feedback(); ?>
		<?php $this->tqh_render_content( $screen ); ?>
	</main>
	<div class="tqh-modal" hidden>
		<div class="tqh-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="tqh-confirm-title" aria-describedby="tqh-confirm-description" tabindex="-1">
			<div class="tqh-modal-header"><h2 id="tqh-confirm-title"><?php esc_html_e( 'Confirm operation', 'torqueharbor' ); ?></h2><button type="button" class="tqh-modal-close" aria-label="<?php esc_attr_e( 'Close confirmation', 'torqueharbor' ); ?>">&times;</button></div>
			<div class="tqh-modal-body"><p id="tqh-confirm-description"></p></div>
			<div class="tqh-modal-footer"><button type="button" class="button tqh-modal-cancel"><?php esc_html_e( 'Cancel', 'torqueharbor' ); ?></button><button type="button" class="button button-primary tqh-modal-confirm"><?php esc_html_e( 'Continue', 'torqueharbor' ); ?></button></div>
		</div>
	</div>
</div>
