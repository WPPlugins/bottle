<?php
defined( 'ABSPATH' ) or die( 'Error' );

if (file_exists(BottleUtils::get_settings_path() . '/bottle_settings.php')) {
    include_once( BottleUtils::get_settings_path() . '/bottle_settings.php' );
} else {
    BottleUtils::debug_log('settings file path not found');
}

class BottleSettings {

    public $settings;
    public function __construct() {

        $this->settings = [
            'session_ips' => [
                'name'                                          => 'Session IP Throttle',
                'description'                                   => 'Many bots don\'t handle cookies, so measuring session creation per IP can be an effective way to identify abusive IPs. This setting measures how many sessions are created per IP address. When too many sessions are created too quickly (within the measurement time window), it can indicate a bot. Note that legitimate NAT users can get mistakenly throttled.',
                'settings'                                      => [
                    'session_per_ip_enabled'                    => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'session_per_ip_count'                      => ['default' => 5, 'name' => 'Sessions per IP', 'type' => 'number'],
                    'session_per_ip_measurement_time_seconds'   => ['default' => 180, 'name' => 'Measurement time (seconds)', 'type' => 'number'],
                ]
            ],
            'session_rate' => [
                'name'                                          => 'Session Rate Throttle',
                'description'                                   => 'Calculates a page request rate per second per session and provides a throttle rate limiter. For bots that don\'t process cookies, this throttle is ineffective. It is more useful for abusive users.',
                'settings'                                      => [
                    'rate_per_session_enabled'                  => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'rate_per_session_public'                   => ['default' => 0.125, 'name' => 'Public session request rate (per second)', 'type' => 'number'],
                    'rate_per_session_user'                     => ['default' => 1.5, 'name' => 'User session request rate (per second)', 'type' => 'number'],
                    'rate_per_session_measurement_time_seconds' => ['default' => 300, 'name' => 'Measurement time (seconds)', 'type' => 'number'],
                ]
            ],
            'request_rate' => [
                'name'                                          => 'Request Rate per IP',
                'description'                                   => 'Calculates a page request rate per second per IP address and provides a throttle rate limiter. This should be layered with the session rate throttle. For bots that don\'t process cookies, this is a backup throttle. Set this a high value so that legitimate NAT clients are not mistakenly throttled.',
                'settings'                                      => [
                    'rate_per_ip_enabled'                       => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'rate_per_ip_requests_count'                => ['default' => 2, 'name' => 'Rate per IP (req / second)', 'type' => 'number'],
                    'rate_per_ip_measurement_time_seconds'      => ['default' => 180, 'name' => 'Measurement time (seconds)', 'type' => 'number'],
                ]
            ],
            'overall_throttle' => [
                'name'                                          => 'Overall Page Matching Throttle',
                'description'                                   => 'Measures a page request rate for a matching URL. This setting is effective when a particular section of a large website (identifable by URL structure) is being scraped by a bot network with rotating IPs. All requests to matching URLs are blocked for all users when this throttle is in effect. We recommend using the Proof-of-Work setting to allow legitimate users to pass.',
                'settings'                                      => [
                    'overall_matching_enabled'                  => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'overall_matching_urls'                     => ['default' => '', 'name' => 'Overall matching URLs (separated by |)', 'type' => 'pipestring'],
                    'overall_matching_requests_count'           => ['default' => 50, 'name' => 'Matching requests count', 'type' => 'number'],
                    'overall_matching_measurement_time_seconds' => ['default' => 120, 'name' => 'Measurement time (seconds)', 'type' => 'number'],
                ]
            ],
            '404s' => [
                'name'                                          => '404s',
                'description'                                   => '404s of static files can be time-consuming for WordPress to process. This setting blocks IPs of clients that make too many requests for non-existent static resources, and throttles IPs of clients that make too many 404 page requests. This can be restricted to matching URLs only if the "URLs for matching" setting is specified; otherwise, leave the setting blank for this to apply to all 404s.',
                'settings'                                      => [
                    'notfound_enabled'                          => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'notfound_requests_per_ip_count'            => ['default' => 10, 'name' => '404 requests per IP', 'type' => 'number'],
                    'notfound_measurement_time_seconds'         => ['default' => 60, 'name' => 'Measurement time (seconds)', 'type' => 'number'],
                    'notfound_uri_list'                         => ['default' => '.gif|.jpg|.png|.css|.php', 'name' => 'URLs for matching (separated by |)', 'type' => 'pipestring'],
                ]
            ],
            'exclusion' => [
                'name'                                          => 'Exclude',
                'description'                                   => 'Exclusions to prevent false positives or other problems.',
                'settings'                                      => [
                    'exclude_matching_enabled'                  => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'exclude_matching_urls'                     => ['default' => 'wp-json', 'name' => 'Exclude URLs (begins with; separated by |)', 'type' => 'pipestring'],
                    'exclude_matching_urls_contains'            => ['default' => '', 'name' => 'Exclude URLs (contains; separated by |)', 'type' => 'pipestring'],
                    'exclude_matching_ips'                      => ['default' => '', 'name' => 'Exclude matching IP addresses (separated by |)', 'type' => 'pipestring'],
                ]
            ],
            'PoW_solved' => [
                'name'                                          => 'Proof-of-Work',
                'description'                                   => 'A JavaScript-based proof-of-work. When a session or IP hits a throttle condition, Bottle displays a page with a JavaScript proof-of-work process. It will take several seconds for the browser to run the hash functions to solve the puzzle, and the client then stores the solution in a cookie that can be verified by the server. The length of random data string dictates the difficulty of the puzzle, and thus, the amount of delay encountered by visitors to solve the puzzle.',
                'settings'                                      => [
                    'pow_enabled'                               => ['default' => 0, 'name' => 'Enabled', 'type' => 'toggle'],
                    'pow_session_timeout'                       => ['default' => 1200, 'name' => 'Proof-of-work solution expiration time (seconds)', 'type' => 'number'],
                    'pow_data_timeout'                          => ['default' => 120, 'name' => 'Proof-of-work data timeout (seconds)', 'type' => 'number'],
                    'pow_data_length'                           => ['default' => 4, 'name' => 'Length of random data string.', 'type' => 'number'],
                ]
            ],
            'logging' => [
                'name'                                          => 'Logging',
                'description'                                   => 'Logging settings. "Throttle Logging Enabled" is recommended, as this logs all throttle-related actions. Note that the "Request Logging Enabled" will log all requests to WordPress. It\'s useful for initial configuration and debugging, but you should leave this off for maximum performance.',
                'settings'                                      => [
                    'logging_enabled'                           => ['default' => 0, 'name' => 'Throttle Logging Enabled (recommended)', 'type' => 'toggle'],
                    'logging_requests_enabled'                  => ['default' => 0, 'name' => 'Request Logging Enabled. Leave disabled after setup.', 'type' => 'toggle'],
                    'logging_path'                              => ['default' => '', 'name' => 'Logging path. Leave blank for default path.', 'type' => 'pathstring'],
                    'logging_keep_days'                         => ['default' => 7, 'name' => 'Number of days to keep log files.', 'type' => 'number'],
                    'debug_logging_enabled'                     => ['default' => 0, 'name' => 'Debug Logging Enabled', 'type' => 'toggle'],
                ]
            ],
        ];
    }

    public function get_field_type( $key ) {
        foreach( $this->settings as $group => $group_settings ) {
            foreach ( $group_settings['settings'] as $setting => $setting_data ) {
                if ( $key == $setting ) {
                    return $setting_data['type'];
                }
            }
        }
        return false;
    }

    public function write_settings() {

        $options = get_option('bottle-settings');

        $upload_base = BottleUtils::get_settings_path();
        if ( ! $upload_base ) {
            return false;
        }

        if ( ! file_exists($upload_base)) {
            $fs = new WP_Filesystem_Direct( null );
            if ( ! @$fs->mkdir($upload_base, 0755) ) {
                return false;
            }
            @$fs->touch($upload_base . '/index.html');
            @file_put_contents($upload_base . '/.htaccess', "Deny from all", LOCK_EX);
        }
        if (file_exists($upload_base . '/bottle_settings.php')) {
            wp_delete_file($upload_base . '/bottle_settings.php');
        }
        $str = '<?php' . PHP_EOL;
        if ( ! @file_put_contents($upload_base . '/bottle_settings.php', $str, FILE_APPEND | LOCK_EX) ) {
            return false;
        }
        foreach ($this->settings as $group => $group_settings) {
            foreach ($group_settings['settings'] as $setting => $setting_data) {
                $upper = strtoupper($setting);
                $value = 0;
                if ( isset($options[$setting]) ) {
                    $value = $options[$setting];
                } else {
                    $value = $setting_data['default'];
                }
                if ( ! is_numeric($value) ) {
                    $value = "'{$value}'";
                }
                $line = "define('BOTTLE_{$upper}', {$value});";
                if ( ! @file_put_contents($upload_base . '/bottle_settings.php', $line . PHP_EOL , FILE_APPEND | LOCK_EX) ) {
                    return false;
                }
            }
        }

        $key = false;
        if ( defined('BOTTLE_POW_KEY')) {
            $key = BOTTLE_POW_KEY;
        } else {
            $key = BottleUtils::get_random_string(10);
        }

        $str = "define('BOTTLE_POW_KEY', '{$key}');" . PHP_EOL;
        $str .= "define('BOTTLE_INSTALL', true);" . PHP_EOL;
        if ( ! @file_put_contents($upload_base . '/bottle_settings.php', $str, FILE_APPEND | LOCK_EX) ) {
            return false;
        }

        return true;
    }
}