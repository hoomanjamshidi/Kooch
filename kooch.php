<?php
/**
 * Plugin Name:       کوچ
 * Description:       کل سایت را در یک فایل زیپ و یک اینستالر می‌گذارد تا روی دامنه و هاست تازه، با همهٔ اطلاعات و نشانی‌های درست بالا بیاید.
 * Version:           1.4.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Hooman Jamshidi
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kooch
 *
 * @package Kooch
 */

defined( 'ABSPATH' ) || exit;

define( 'KOOCH_VERSION', '1.4.0' );
define( 'KOOCH_FILE', __FILE__ );
define( 'KOOCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'KOOCH_URL', plugin_dir_url( __FILE__ ) );

require_once KOOCH_DIR . 'shared/class-kooch-util.php';
require_once KOOCH_DIR . 'shared/class-kooch-page.php';
require_once KOOCH_DIR . 'includes/class-kooch-builder.php';
require_once KOOCH_DIR . 'includes/class-kooch-background.php';
require_once KOOCH_DIR . 'includes/class-kooch-moved.php';

Kooch_Moved::hooks();
Kooch_Background::hooks();
add_action( Kooch_Builder::CRON, array( 'Kooch_Builder', 'expire' ) );

register_activation_hook(
	__FILE__,
	static function (): void {
		if ( ! wp_next_scheduled( Kooch_Builder::CRON ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', Kooch_Builder::CRON );
		}
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		wp_clear_scheduled_hook( Kooch_Builder::CRON );
		wp_clear_scheduled_hook( Kooch_Background::CRON );
	}
);

/**
 * Load the classes that pack a site. Visitors never need them.
 */
function kooch_load(): void {
	require_once KOOCH_DIR . 'shared/class-kooch-pace.php';
	require_once KOOCH_DIR . 'shared/class-kooch-cipher.php';
	require_once KOOCH_DIR . 'shared/class-kooch-zip.php';
	require_once KOOCH_DIR . 'includes/class-kooch-dump.php';
	require_once KOOCH_DIR . 'includes/class-kooch-site.php';
}

if ( is_admin() ) {
	kooch_load();
	require_once KOOCH_DIR . 'includes/class-kooch-installer-file.php';
	require_once KOOCH_DIR . 'includes/class-kooch-admin.php';
	Kooch_Admin::hooks();
}

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);
