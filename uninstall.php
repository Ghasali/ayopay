<?php
/**
 * Fired when the plugin is uninstalled.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Clean up global settings option on uninstall.
delete_option( 'ayopay_settings' );
