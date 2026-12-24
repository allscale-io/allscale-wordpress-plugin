<?php
/**
 * Plugin Name: AllScale Checkout
 * Plugin URI: https://github.com/allscale-io/allscale-wordpress-plugin
 * Description: Accept crypto payments — up to 1% standard fees (as low as 0.2% by volume), instant USDT settlement directly to your wallet. Non-custodial: your funds are never held by a third party. Requires an <a href="https://allscale.io">AllScale account</a>.
 * Version: 1.0.2
 * Author: AllScale community
 * Author URI: https://allscale.io
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: allscale-checkout
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * WC requires at least: 10.5
 * WC tested up to: 11.4
 *
 * @package Allscale\Checkout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ALLSCALE_CHECKOUT_VERSION', '1.0.2' );
define( 'ALLSCALE_CHECKOUT_FILE', __FILE__ );
define( 'ALLSCALE_CHECKOUT_PATH', plugin_dir_path( __FILE__ ) );

// Load all classes. No autoloader — the file count is small and explicit
// require_once is the most diagnosable path for a single-purpose plugin.
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-signer.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-currency.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-status-codes.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-logger.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-error-messages.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-api-result.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-api-client.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-atomic-lock.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-order-locker.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-status-mapper.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-webhook-handler.php';
// class-gateway.php is required lazily from Plugin::boot() because its class
// extends \WC_Payment_Gateway — a parent that may not be loaded if WordPress
// happens to load this plugin before WooCommerce (alphabetical order: a < w).
// If we require it here, the class declaration triggers a fatal error.
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-settings-validator.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-admin.php';
// class-blocks-integration.php is required lazily from Plugin::register_blocks_integration
// because its class extends a WC-Blocks parent that may not exist when this file loads.
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-migrations.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-setup-wizard.php';
require_once ALLSCALE_CHECKOUT_PATH . 'includes/class-plugin.php';

add_action(
	'plugins_loaded',
	static function () {
		\Allscale\Checkout\Plugin::instance()->boot();
	}
);

// Activation hook — flag a one-time redirect to the setup wizard.
register_activation_hook( __FILE__, array( '\Allscale\Checkout\Setup_Wizard', 'on_activation' ) );
