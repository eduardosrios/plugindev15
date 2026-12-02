<?php
/**
 * Plugin Name: TorqueHarbor
 * Description: Vehicle maintenance, service reservations, work orders and individual-vehicle rentals.
 * Version: 1.0.0
 * Requires at least: 7.1
 * Requires PHP: 8.3
 * Author: Eduardo Silveira Rios
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: torqueharbor
 * Domain Path: /languages
 *
 * @package TorqueHarbor
 */

defined( 'ABSPATH' ) || exit;

define( 'TQH_VERSION', '1.0.0' );
define( 'TQH_FILE', __FILE__ );
define( 'TQH_PATH', plugin_dir_path( __FILE__ ) );
define( 'TQH_URL', plugin_dir_url( __FILE__ ) );

require_once TQH_PATH . 'includes/Core/class-tqh-guarded-text.php';
require_once TQH_PATH . 'includes/Core/guarded-message-catalog.php';
require_once TQH_PATH . 'includes/Core/class-tqh-guarded-messages.php';
require_once TQH_PATH . 'includes/Core/class-tqh-domain-exception.php';
require_once TQH_PATH . 'includes/Core/class-tqh-data.php';
require_once TQH_PATH . 'includes/Core/class-tqh-time.php';
require_once TQH_PATH . 'includes/Core/class-tqh-actor.php';
require_once TQH_PATH . 'includes/Database/class-tqh-connection.php';
require_once TQH_PATH . 'includes/Database/class-tqh-schema.php';
require_once TQH_PATH . 'includes/Commands/class-tqh-unit-of-work.php';
require_once TQH_PATH . 'includes/Commands/class-tqh-command-bus.php';
require_once TQH_PATH . 'includes/Database/class-tqh-records.php';
require_once TQH_PATH . 'includes/Core/class-tqh-plugin.php';

/**
 * Retrieves the shared plugin services.
 *
 * @since 1.0.0
 *
 * @return TQH_Plugin Plugin service container.
 */
function tqh_plugin() {
	return TQH_Plugin::tqh_instance();
}

register_activation_hook( __FILE__, array( 'TQH_Plugin', 'tqh_activate' ) );
register_deactivation_hook( __FILE__, array( 'TQH_Plugin', 'tqh_deactivate' ) );
add_action( 'plugins_loaded', array( tqh_plugin(), 'tqh_bootstrap' ) );

/**
 * Registers bundled translations for WordPress just-in-time loading.
 *
 * @since 1.0.0
 * @global WP_Textdomain_Registry $wp_textdomain_registry Core translation paths.
 * @global array                 $l10n Loaded translation instances.
 */
function tqh_register_textdomain(): void {
	global $wp_textdomain_registry, $l10n;

	$wp_textdomain_registry->set_custom_path( 'torqueharbor', TQH_PATH . 'languages' );
	if ( isset( $l10n['torqueharbor'] ) && $l10n['torqueharbor'] instanceof NOOP_Translations ) {
		unset( $l10n['torqueharbor'] );
	}
}

add_action( 'init', 'tqh_register_textdomain', -1 );
add_action( 'init', array( 'TQH_Guarded_Messages', 'tqh_prime' ), 0 );
