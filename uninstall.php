<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * Scheduled jobs are always removed. Data is deleted only if "Delete all AlmostOut data
 * when the plugin is deleted" is ticked in AlmostOut → Settings.
 *
 * @package AlmostOut
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/autoload.php';

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $almostout_site_id ) {
		switch_to_blog( $almostout_site_id );
		\AlmostOut\Uninstall::run();
		restore_current_blog();
	}
} else {
	\AlmostOut\Uninstall::run();
}
