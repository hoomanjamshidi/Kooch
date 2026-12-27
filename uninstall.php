<?php
/**
 * Deleting the plugin deletes its packages too: they hold customer data.
 *
 * @package Kooch
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/shared/class-kooch-util.php';
require_once __DIR__ . '/includes/class-kooch-builder.php';

Kooch_Builder::purge();
delete_option( 'kooch_closed' );
delete_option( 'kooch_failed' );
