<?php
/**
 * Plugin Name:       HC Side Rail
 * Plugin URI:        https://www.hesank.com/
 * Description:       A vertical side rail that gathers every contact entrance (live chat, quote, WhatsApp, email, WeChat) into one column. Standalone by design: it never modifies the live chat plugin, it only opens it through its public #chatdesk link.
 * Version:           0.2.6
 * Requires at least: 5.8
 * Requires PHP:      7.2
 * Author:            Hesank
 * Author URI:        https://www.hesank.com/
 * License:           GPL-2.0-or-later
 * Text Domain:       hc-side-rail
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HCR_VERSION', '0.2.6' );
define( 'HCR_FILE', __FILE__ );
define( 'HCR_PATH', plugin_dir_path( __FILE__ ) );
define( 'HCR_URL', plugin_dir_url( __FILE__ ) );

require_once HCR_PATH . 'includes/class-hcr-rail.php';

add_action( 'plugins_loaded', array( 'HCR_Rail', 'init' ) );
