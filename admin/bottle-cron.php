<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleCron {

    private $prefix = '_bottle';
    private $schedule_name;
    private $cron_name;

    /**
     * Cron constructor.
     */
    public function __construct() {

        $this->schedule_name = $this->prefix . '_cron';
        $this->cron_name = $this->prefix . '_cron';

        add_filter( 'cron_schedules', [ $this, 'callback_setup_cron_schedule' ]);
        add_action( $this->cron_name, [ $this, 'callback_cron' ]);

    }

    public function is_cron_scheduled() {
        return wp_next_scheduled( $this->schedule_name );
    }

    public function callback_setup_cron_schedule( $schedules ) {
        $schedules[$this->schedule_name] = array(
            'interval'  => 60 * 60 * 1, // time in seconds
            'display'   => 'Every 1 Hour'
        );
        return $schedules;
    }

    public function cron_activation() {
        // make sure this isn't already scheduled
        if ( ! wp_next_scheduled( $this->schedule_name ) ) {
            wp_schedule_event( time(), $this->schedule_name, $this->cron_name );
        }
    }

    public function cron_deactivation() {
        wp_unschedule_event( time(), $this->schedule_name, $this->cron_name );
        wp_clear_scheduled_hook( $this->schedule_name );
    }

    public function callback_cron() {
        BottleUtils::debug_log('cron action called');
        BottleUtils::cleanup_logs();

        $files = array_merge( BottleAdminUtils::get_log_files(), BottleAdminUtils::get_log_files('bot') );
        $time = time();
        foreach ($files as $file) {
            BottleUtils::debug_log('building sidecar for ' . $file);
            BottleAdminUtils::build_log_sidecar($file);
        }

        // get IP lists
        BottleAdminUtils::build_ip_lists();

        $elapsed = time() - $time;
        BottleUtils::debug_log('elapsed time ' . $elapsed);
    }
}