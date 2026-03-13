<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              https://www.tecture.com
 * @since             0.1
 * @package           Bottle
 *
 * @wordpress-plugin
 * Plugin Name:       Bottle
 * Plugin URI:        https://www.tecture.com
 * Description:       A simple bot throttling plugin
 * Version:           0.2.2
 * Author:            benrowland
 * Author URI:        
 * License:           GPLv3 or later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       bottle
 * Domain Path:       /languages
 * Requires PHP:      7.4
 */

// If this file is called directly, abort.
if ( ! defined( 'ABSPATH' ) ) {
	die;
}

define('BOTTLE_VERSION', '0.2.2');

require_once plugin_dir_path( __FILE__ ) . 'includes/bottle-utils.php'; // also included via mu-plugin
require plugin_dir_path( __FILE__ ) . 'admin/class-settings.php';
require plugin_dir_path( __FILE__ ) . 'admin/bottle-cron.php';

if ( is_admin() ) {	
	require plugin_dir_path( __FILE__ ) . 'admin/bottle-admin-utils.php';
    require plugin_dir_path( __FILE__ ) . 'admin/ui-settings.php';
    new BottleSettingsUI();
}

class Bottle {
    public function __construct() {
        register_activation_hook( __FILE__, [$this, 'activate'] );
        register_deactivation_hook( __FILE__, [$this, 'deactivate'] );
		add_action( 'plugins_loaded', [$this, 'update_runner']);

        $cron = new BottleCron();
        register_activation_hook( __FILE__, [ $cron, 'cron_activation' ]);
        register_deactivation_hook( __FILE__, [ $cron, 'cron_deactivation' ]);
    }

    public function activate() {

        BottleUtils::debug_log('activate bottle plugin - start');

		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php' );	
			require_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php' );
		}
        
		$this->update_settings_file();

		/* possible alternative to trigger_error: https://stackoverflow.com/questions/38233751/show-message-after-activating-wordpress-plugin#38319760 */

		if( ! file_exists(WPMU_PLUGIN_DIR)) {
			$fs = new WP_Filesystem_Direct( null );
			if( ! $fs->mkdir(WPMU_PLUGIN_DIR)) {
				trigger_error(
					'Directory for mu-plugins does not exist and could not be created', 
					E_USER_ERROR
				);
			}
		}
        
		$target_file = WPMU_PLUGIN_DIR . '/__bottle-mu.php';
		if( ! copy(plugin_dir_path(__FILE__) . '/includes/__bottle-mu.php', $target_file)) {
			trigger_error(
				'Could not copy mu-plugin file', 
				E_USER_ERROR
			);
		}

		BottleUtils::debug_log('activate bottle plugin - done');
    }

    public function deactivate() {

		BottleUtils::debug_log('deactivate bottle plugin - start');

        $target_file = WPMU_PLUGIN_DIR . '/__bottle-mu.php';
		if( ! empty($target_file)) {
			if(file_exists($target_file) && ! wp_delete_file($target_file)) {
				trigger_error(
					'Could not delete mu-plugin file', 
					E_USER_WARNING
				);
			}
		}

		BottleUtils::debug_log('deactivate bottle plugin - done');
    }

	// https://wordpress.org/support/topic/perform-action-after-plugin-update-using-updated-plugin/
	public function update_runner() {
		$installed_plugin_version = BOTTLE_VERSION;
		$last_plugin_version = get_option('bottle_plugin_version');

		// If we lose the bottle settings, attempt to restore them
		if ( ! defined('BOTTLE_INSTALL')) {
			$last_plugin_version = '0';
		}		

		// compare version if we are not in development-mode.
		if (
				(
					( function_exists( 'wp_is_development_mode' ) and false === wp_is_development_mode( 'plugin' ) )
					or ! function_exists( 'wp_is_development_mode' )
				)
				and version_compare( $installed_plugin_version, $last_plugin_version, '>' )
			) {
			
				if ( $this->update_settings_file() ) {

					BottleUtils::debug_log('update runner ' . $last_plugin_version . ' -> ' . $installed_plugin_version );

					// save new plugin-version in DB.
					update_option( 'bottle_plugin_version', $installed_plugin_version );
				}
		}
	}

	/**
	 * write settings upon activation or upgrade
	 */
	private function update_settings_file() {
        $settings = new BottleSettings();
        if($settings->write_settings()) {
			return true;
		} else {
            trigger_error(
                'Error creating or writing settings file', 
                E_USER_ERROR
            );
			return false;
        }
	}
}

new Bottle();
