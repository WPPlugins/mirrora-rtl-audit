<?php
/**
 * Plugin Name:       Mirrora RTL Audit
 * Plugin URI:        https://github.com/SunnysApartment/mirrora-rtl-audit
 * Description:       Finds right-to-left layout bugs. Scans your theme and plugins for physical left/right CSS, suggests logical-property fixes, and audits live pages for bidi, font and icon problems.
 * Version:           0.1.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Khaled Omar
 * Author URI:        https://sunnysapartment.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       mirrora-rtl-audit
 *
 * @package Mirrora_RTL_Audit
 */

defined( 'ABSPATH' ) || exit;

define( 'RTLD_VERSION', '0.1.1' );
define( 'RTLD_FILE', __FILE__ );
define( 'RTLD_DIR', plugin_dir_path( __FILE__ ) );
define( 'RTLD_URL', plugin_dir_url( __FILE__ ) );

require_once RTLD_DIR . 'includes/class-rtld-rules.php';
require_once RTLD_DIR . 'includes/class-rtld-scanner.php';
require_once RTLD_DIR . 'includes/class-rtld-prefs.php';
require_once RTLD_DIR . 'includes/class-rtld-overlay.php';
require_once RTLD_DIR . 'includes/class-rtld-admin.php';

/**
 * Capability required to use Mirrora RTL Audit.
 *
 * @return string
 */
function rtld_capability() {
	/**
	 * Filters the capability required to run scans and use the overlay.
	 *
	 * @param string $capability Default 'manage_options'.
	 */
	return (string) apply_filters( 'rtld_capability', 'manage_options' );
}

/**
 * Whether the current user may use Mirrora RTL Audit.
 *
 * @return bool
 */
function rtld_current_user_can() {
	return is_user_logged_in() && current_user_can( rtld_capability() );
}

/**
 * Boot the plugin.
 */
function rtld_bootstrap() {
	RTLD_Overlay::init();
	if ( is_admin() ) {
		RTLD_Admin::init();
	}
}
add_action( 'plugins_loaded', 'rtld_bootstrap' );
