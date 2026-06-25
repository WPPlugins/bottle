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

        $this->schedule_name = "{$this->prefix}_cron";
        $this->cron_name = "{$this->prefix}_cron";

        add_filter( 'cron_schedules', [ $this, 'callback_setup_cron_schedule' ]);
        add_action( $this->cron_name, [ $this, 'callback_cron' ]);

    }

    public function callback_setup_cron_schedule( $schedules ) {
        $schedules[$this->schedule_name] = array(
            'interval'  => 60 * 60 * 1, // time in seconds
            'display'   => 'Every 1 Hour'
        );
        return $schedules;
    }

    public function cron_activation() {
        // make sure this isn't already scheduled (should go in the plugin activate)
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

        $files = BottleAdminUtils::get_log_files();
        $time = time();
        foreach ($files as $file) {
            BottleUtils::debug_log('building sidecar for ' . $file);
            BottleAdminUtils::build_log_sidecar($file);
        }

        // get IP lists
        $lists = BottleBot::get_bot_verification_lists();

        $upload_base = BottleUtils::get_settings_path();
        if ( BottleUtils::test_filesystem_direct() ) {
            foreach ($lists as $service => $obj) {
                if ( ! array_key_exists('url', $obj) or ! array_key_exists('type', $obj) ) {
                    continue;
                }
                $response = wp_remote_get( $obj['url'] );
                $code = wp_remote_retrieve_response_code( $response );
                if ( $code == 200 ) {
                    $body = wp_remote_retrieve_body( $response );

                    if ( $obj['type'] == 'json' ) {
                        $converted = '';
                        $json = json_decode( $body );
                        foreach ( $json->prefixes as $line ) {
                            if (property_exists( $line, 'ipv4Prefix' )) {
                                $converted .= $line->ipv4Prefix . PHP_EOL;
                            }
                        }
                        $body = $converted;

                    // meta is csv: ip,country,region,city
                    } else if ( $obj['type'] == 'csv' ) {
                        $converted = '';
                        foreach(preg_split("/((\r?\n)|(\r\n?))/", $body) as $line){
                            if ( ! str_starts_with( $line, '#' ) ) {
                                $comma_pos = strpos( $line, ',' );
                                $ip = substr( $line, 0, $comma_pos );
                                // only want ipv4 for now
                                if ( ! strpos($ip, ':') ) {
                                    $converted .= $ip . PHP_EOL;
                                }
                            }
                        }
                        $body = $converted;

                    } else if ( $obj['type'] == 'text' ) {
                        $converted = '';
                        foreach(preg_split("/((\r?\n)|(\r\n?))/", $body) as $line){
                            if ( ! str_starts_with( $line, '#' ) ) {
                                $ip = trim($line);
                                $converted .= $ip . PHP_EOL;
                            }
                        }
                        $body = $converted;
                    }

                    if ( $body !== '' ) {
                        $str = '<?php exit(); ?>' . PHP_EOL . $body;
                        @wp_delete_file($upload_base . "/ips-{$service}.php");
                        @file_put_contents($upload_base . "/ips-{$service}.php", $str, LOCK_EX);
                        BottleUtils::debug_log('writing ip log for ' . $service);
                    } else {
                        BottleUtils::debug_log('error: no IP log data and for ' . $service);
                    }
                } else {
                    BottleUtils::debug_log('error retrieving IP log data for ' . $service);
                }
            }
        }

        $elapsed = time() - $time;
        BottleUtils::debug_log('elapsed time ' . $elapsed);
    }
}