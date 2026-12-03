<?php

/**
 * Plugin Name:       Bottle
 * Plugin URI:        https://www.tecture.com
 * Description:       A simple bot throttling plugin
 * Version:           0.5.1
 * Author:            benrowland
 * Author URI:        https://www.tecture.com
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

define('BOTTLE_VERSION', '0.5.1');
define('BOTTLE_PLUGIN_FILE', __FILE__);
define('BOTTLE_PLUGIN_ABSPATH', dirname( BOTTLE_PLUGIN_FILE ));
define('BOTTLE_PLUGIN_BASE', plugin_basename( BOTTLE_PLUGIN_FILE ));

// this only happens if mu plugin is not in place and thus bottle-pipeline doesn't load first
defined( 'BOTTLE_PREFIX' ) or define( 'BOTTLE_PREFIX', 'bottle' );

require_once plugin_dir_path( __FILE__ ) . 'includes/bottle-utils.php'; // also included via mu-plugin
require plugin_dir_path( __FILE__ ) . 'admin/bottle-cron.php';

// is_admin() is also true for every admin-ajax.php request, logged in or not: other plugins'
// front-end ajax, bots and the Heartbeat. Bottle's own ajax actions are all bottle_*, so the
// admin code is only loaded for those
$bottle_is_admin = is_admin() && (
	! wp_doing_ajax()
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which files to load; each bottle_ action checks its own nonce
	|| strpos( sanitize_key( wp_unslash( $_REQUEST['action'] ?? '' ) ), 'bottle_' ) === 0
);

if ( $bottle_is_admin or wp_doing_cron() or PHP_SAPI == 'cli' ) {
	// the settings registry, and admin utils (cron builds the log sidecars and IP lists with them).
	// Front-end requests load the registry only to upgrade or activate (Bottle::load_settings_class)
	require_once plugin_dir_path( __FILE__ ) . 'admin/class-settings.php';
	require plugin_dir_path( __FILE__ ) . 'admin/bottle-admin-utils.php';
	require_once plugin_dir_path( __FILE__ ) . 'includes/bottle-bot.php';
}

if ( $bottle_is_admin ) {
    require plugin_dir_path( __FILE__ ) . 'admin/ui-settings.php';
    new BottleSettingsUI();
}
unset( $bottle_is_admin );

class Bottle {
    public function __construct() {

		wp_cache_add_global_groups( BOTTLE_PREFIX );

        register_activation_hook( __FILE__, 		[ $this, 'activate'] );
        register_deactivation_hook( __FILE__, 		[ $this, 'deactivate'] );
		add_action( 'plugins_loaded', 				[ $this, 'update_runner'] );

		add_filter( 'plugin_action_links', 			[ $this, 'plugin_action_links'], 10, 2 );
		add_filter( 'plugin_row_meta', 				[ $this, 'plugin_row_meta'], 10, 2 );

		// sign WordPress's requests to its own site; see BottleUtils::is_signed_loopback()
		add_filter( 'http_request_args', 			[ $this, 'sign_loopback_request'], 10, 2 );

        $cron = new BottleCron();
        register_activation_hook( __FILE__, 		[ $cron, 'cron_activation' ] );
        register_deactivation_hook( __FILE__, 		[ $cron, 'cron_deactivation' ] );

    }

    /**
     * Add the X-Bottle-Loopback signature to an outgoing request when it's going to this site's
     * own host (home or site url). Requests to any other host are left untouched, so the
     * signature never leaves the site.
     */
    public function sign_loopback_request( $args, $url ) {
        $host = wp_parse_url( $url, PHP_URL_HOST );
        if ( ! $host or ! is_array( $args['headers'] ?? [] ) ) {
            return $args;
        }
        $own = [
            strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
            strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) ),
        ];
        if ( ! in_array( strtolower( $host ), $own, true ) ) {
            return $args;
        }
        $value = BottleUtils::loopback_header_value( $host );
        if ( $value !== '' ) {
            $args['headers'] = $args['headers'] ?? [];
            $args['headers'][ BottleUtils::LOOPBACK_HEADER ] = $value;
        }
        return $args;
    }

    public function activate() {

        BottleUtils::debug_log('activate bottle plugin - start');
        
		$this->update_settings_file();

		BottleAdminUtils::build_ip_lists();

		/* possible alternative to trigger_error: https://stackoverflow.com/questions/38233751/show-message-after-activating-wordpress-plugin#38319760 */

		if ( ! BottleUtils::test_filesystem_direct() ) {
			BottleUtils::debug_log( 'Error: cannot instantiate WP_Filesystem_Direct.' );
			trigger_error( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- reports a setup failure to the administrator
				'Cannot instantiate WP_Filesystem_Direct',
				E_USER_ERROR
			);
		}
		
		if( ! file_exists(WPMU_PLUGIN_DIR)) {
			$fs = new WP_Filesystem_Direct( null );
			if( ! $fs->mkdir(WPMU_PLUGIN_DIR)) {
				BottleUtils::debug_log( 'Error: could not create mu-plugin directory.' );
				trigger_error( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- reports a setup failure to the administrator
					'Directory for mu-plugins does not exist and could not be created', 
					E_USER_ERROR
				);
			}
		}
        
		$target_file = WPMU_PLUGIN_DIR . '/__bottle-mu.php';
		if( ! copy(plugin_dir_path(__FILE__) . '/includes/__bottle-mu.php', $target_file)) {
			BottleUtils::debug_log( 'Error: could not copy mu-plugin file.' );
			trigger_error( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- reports a setup failure to the administrator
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
				trigger_error( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- reports a setup failure to the administrator
					'Could not delete mu-plugin file', 
					E_USER_WARNING
				);
			}
		}

		BottleUtils::debug_log('deactivate bottle plugin - done');
    }

	// https://wordpress.org/support/topic/perform-action-after-plugin-update-using-updated-plugin/
	// this function is hooked on plugins_loaded so runs for every request. Refactored so it won't pull from db.
	public function update_runner() {

		$has_settings_file = false;

		// code version. We can be confident this is defined so no defined check.
		$code_version = BOTTLE_VERSION;

		// refactored so we don't pull from the db
		//$last_plugin_version = get_option('bottle_plugin_version');
		$settings_file_version = false;

		// the request pipeline (mu-plugin) has normally loaded the settings file already; without
		// it, load it here, so a settings file that's there isn't taken as lost and rewritten
		if ( ! defined('BOTTLE_INSTALL') and file_exists( BottleUtils::get_settings_path() . '/bottle_settings.php' ) ) {
			include_once BottleUtils::get_settings_path() . '/bottle_settings.php';
		}

		// If we lose the bottle settings, attempt to restore them
		if ( defined('BOTTLE_INSTALL')) {
			$has_settings_file = true;
			$settings_file_version = defined('BOTTLE_SETTINGS_VERSION') ? BOTTLE_SETTINGS_VERSION : false;
		}

		// if we lose the settings file, or if code version and settings file version don't match
		// then write the settings file.
		if (
			! $has_settings_file
			or
			version_compare( $code_version, $settings_file_version, '>' )
		) {
			
			self::load_settings_class();
			BottleSettings::remove_retired_options();

			if ( $this->update_settings_file() ) {

				BottleUtils::debug_log('update runner ' . $settings_file_version . ' -> ' . $code_version );

				// save new plugin-version in DB.
				// adding false to prevent autoload, which possibly fixes options caching problem
				update_option( 'bottle_plugin_version', $code_version, false ); // don't allow autoload
				
				// build IP list only if settings update works so this won't happen
				// for every request if there is a settings file write error.

				// Also, test for is_admin because a non-admin request could trigger this and bomb
				// without access to the admin utils class (and we don't want to make users
				// wait for all the http calls, anyway).
				if ( is_admin() ) {
					BottleAdminUtils::build_ip_lists();
				}
			}
		}
	}

	public function plugin_action_links ( $plugin_links, $plugin_file ) {
		if ( $plugin_file == BOTTLE_PLUGIN_BASE ) {
			$settings_link = "<a href='options-general.php?page=bottle-settings'>" . esc_html__('Settings', 'bottle') . "</a>";
			array_unshift( $plugin_links, $settings_link );
		}
		return $plugin_links;

	}

	public function plugin_row_meta ( $plugin_meta, $plugin_file ) {
		if ( $plugin_file == BOTTLE_PLUGIN_BASE ) {
			$support_link = "<a href='https://wordpress.org/support/plugin/bottle/' target='_blank'>" . esc_html__('Support', 'bottle') . "</a>";
			$review_link = "<a href='https://wordpress.org/support/plugin/bottle/reviews/#new-post' target='_blank'>" . esc_html__('Write a review', 'bottle') . "</a>";
			$plugin_meta = array_merge( $plugin_meta, [
				'support' => $support_link,
				'review' => $review_link,
			]);
		}
		return $plugin_meta;
	}

	// the settings registry: front-end requests don't load it, except to upgrade or activate
	private static function load_settings_class() {
		require_once plugin_dir_path( __FILE__ ) . 'admin/class-settings.php';
	}

	/**
	 * write settings upon activation or upgrade
	 */
	private function update_settings_file() {
		self::load_settings_class();
        $settings = new BottleSettings();
        if($settings->write_settings()) {
			return true;
		} else {
            trigger_error( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- reports a setup failure to the administrator
                'Error creating or writing settings file', 
                E_USER_ERROR
            );
			return false;
        }
	}
}

new Bottle();
