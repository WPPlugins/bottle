<?php
defined( 'ABSPATH' ) or die( 'Error' );

if (file_exists(BottleUtils::get_settings_path() . '/bottle_settings.php')) {
    include_once( BottleUtils::get_settings_path() . '/bottle_settings.php' );
} else {
    BottleUtils::debug_log('settings file path not found');
}

class BottleSettings {

    // settings that no longer exist, removed from the saved options on upgrade. The settings file
    // is rewritten from the current settings right after, so their constants go with them
    const RETIRED_OPTIONS = [
        'notfound_uri_list', // the 404 "URLs for matching" list, before 0.5.1. Decided to replace this with an ignore list due to the sheer volume of 404 scans from bots.
    ];

    public static function remove_retired_options() {
        $options = get_option( 'bottle-settings' );
        if ( ! is_array( $options ) ) {
            return;
        }
        $remaining = array_diff_key( $options, array_flip( self::RETIRED_OPTIONS ) );
        if ( count( $remaining ) !== count( $options ) ) {
            update_option( 'bottle-settings', $remaining );
        }
    }

    // help for "Page matching cap", which counts with the persistent object cache: without
    // one there's no shared, atomic counter, so the setting has no effect
    private static function concurrent_limit_help() : string {
        $help = __( 'The most matching pages that can run at the same time, from any IP, once they are past the throttle or proof-of-work. Past it, a request gets a short "busy" page (503) instead, so a wave of requests can\'t take every PHP worker. Set it well below the number of requests your server can handle at once (such as PHP-FPM\'s pm.max_children, or Apache\'s MaxRequestWorkers when PHP runs inside Apache). 0 turns it off.', 'bottle' );
        if ( function_exists( 'wp_using_ext_object_cache' ) and ! wp_using_ext_object_cache() ) {
            $help .= ' ' . __( 'Needs a persistent object cache (such as Redis or Memcached), which this site doesn\'t have, so it has no effect here.', 'bottle' );
        }
        return $help;
    }

    public $settings; // stores the array of Bottle's settings
    private $loaded_options; // stores the loaded options pulled from wordpress get_option() function via $this->load_settings()
    
    public function __construct() {

        $this->settings = [
            'session_ips' => [
                'name'                                          => esc_html__('Sessions per IP Throttle', 'bottle'),
                'description'                                   => esc_html__('Many bots don\'t handle cookies, so measuring session creation per IP can be an effective way to identify abusive IPs. This setting measures how many sessions are created per IP address. When too many sessions are created too quickly (within the measurement time window), it can indicate a bot. Note that legitimate NAT users can get mistakenly throttled.', 'bottle'),
                'settings'                                      => [
                    'session_per_ip_enabled'                    => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'session_per_ip_count'                      => ['default' => 5, 'name' => esc_html__('Sessions per IP' , 'bottle'), 'type' => 'number'],
                    'session_per_ip_measurement_time_seconds'   => ['default' => 180, 'name' => esc_html__('Measurement time (seconds)', 'bottle'), 'type' => 'number'],
                ]
            ],
            'session_rate' => [
                'name'                                          => esc_html__('Session Rate Throttle', 'bottle'),
                'description'                                   => esc_html__('Calculates a page request rate per second per session and provides a throttle rate limiter. For bots that don\'t process cookies, this throttle is ineffective. It is more useful for abusive users.', 'bottle'),
                'settings'                                      => [
                    'rate_per_session_enabled'                  => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'rate_per_session_public'                   => ['default' => 0.125, 'name' => esc_html__('Public session request rate (per second)', 'bottle'), 'type' => 'number'],
                    'rate_per_session_user'                     => ['default' => 1.5, 'name' => esc_html__('User session request rate (per second)', 'bottle'), 'type' => 'number'],
                    'rate_per_session_measurement_time_seconds' => ['default' => 300, 'name' => esc_html__('Measurement time (seconds)', 'bottle'), 'type' => 'number'],
                ]
            ],
            'request_rate' => [
                'name'                                          => esc_html__('Request Rate per IP', 'bottle'),
                'description'                                   => esc_html__('Calculates a page request rate per second per IP address and provides a throttle rate limiter. This should be layered with the session rate throttle. For bots that don\'t process cookies, this is a backup throttle. Set this to a high value so that legitimate NAT clients are not mistakenly throttled.', 'bottle'),
                'settings'                                      => [
                    'rate_per_ip_enabled'                       => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'rate_per_ip_requests_count'                => ['default' => 2, 'name' => esc_html__('Rate per IP (req / second)', 'bottle'), 'type' => 'number'],
                    'rate_per_ip_measurement_time_seconds'      => ['default' => 180, 'name' => esc_html__('Measurement time (seconds)', 'bottle'), 'type' => 'number'],
                ]
            ],
            'bot_rate' => [
                'name'                                          => esc_html__('Request Rate per Bot Type', 'bottle'),
                'description'                                   => esc_html__('Calculates a page request rate per second per bot type and provides a throttle rate limiter. Since malicious bots will likely not report a valid user agent, this is only useful to catch misconfigured bots.', 'bottle'),
                'settings'                                      => [
                    'rate_per_bot_enabled'                      => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'rate_per_bot_requests_count'               => ['default' => .125, 'name' => esc_html__('Rate per IP (req / second)', 'bottle'), 'type' => 'number'],
                    'rate_per_bot_verified_requests_count'      => ['default' => 1, 'name' => esc_html__('Rate per Verified IP (req / second)', 'bottle'), 'type' => 'number'],
                    'rate_per_bot_measurement_time_seconds'     => ['default' => 180, 'name' => esc_html__('Measurement time (seconds)', 'bottle'), 'type' => 'number'],
                ]
            ],
            'overall_throttle' => [
                'name'                                          => esc_html__('Overall Page Matching Throttle', 'bottle'),
                'description'                                   => esc_html__('Measures a page request rate for a matching URL. This setting is effective when a particular section of a large website (identifable by URL structure) is being scraped by a bot network with rotating IPs. All requests to matching URLs are blocked for all users when this throttle is in effect. We recommend using the Proof-of-Work setting to allow legitimate users to pass. If a site is being heavily scraped, it is possible to force the PoW for all matching requests.', 'bottle'),
                'settings'                                      => [
                    'overall_matching_enabled'                  => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle'],
                    'overall_matching_urls'                     => ['default' => '', 'name' => esc_html__('Overall matching URLs (one per line)', 'bottle'), 'type' => 'patternlist', 'help' => esc_html__('/path matches the start, * matches anything, other text matches anywhere.', 'bottle')],
                    'overall_matching_requests_count'           => ['default' => 50, 'name' => esc_html__('Matching requests count', 'bottle'), 'type' => 'number'],
                    'overall_matching_measurement_time_seconds' => ['default' => 120, 'name' => esc_html__('Measurement time (seconds)', 'bottle'), 'type' => 'number'],
                    'overall_force_pow'                         => ['default' => 0, 'name' => esc_html__('Force PoW for all matching requests (overrides count and measurement time)', 'bottle'), 'type' => 'toggle'],
                    'overall_concurrent_limit'                  => ['default' => 0, 'name' => esc_html__('Page matching cap', 'bottle'), 'type' => 'number', 'help' => self::concurrent_limit_help()],
                ]
            ],
            '404s' => [
                'name'                                          => esc_html__('404s', 'bottle'),
                'description'                                   => esc_html__('Stops scans for files that don\'t exist, such as backups and config files. Every 404 counts towards a limit per IP and a limit per URL, except those in the ignore list. An IP over its limit is refused at the start of each request, before the rest of WordPress loads, until the measurement time has passed. Instant-block paths refuse an IP on its first request for them. List entries go one per line: an entry starting with / matches the start of the path, one starting with . matches the end (a file type), * matches anything, and any other entry matches anywhere in the path.', 'bottle'),
                'settings'                                      => [
                    'notfound_enabled'                          => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'notfound_requests_per_ip_count'            => ['default' => 10, 'name' => esc_html__('404 requests per IP', 'bottle'), 'type' => 'number'],
                    'notfound_requests_per_path_count'          => ['default' => 20, 'name' => esc_html__('404 requests per URL', 'bottle'), 'type' => 'number'],
                    'notfound_measurement_time_seconds'         => ['default' => 60, 'name' => esc_html__('Measurement time (seconds)', 'bottle'), 'type' => 'number'],
                    // the ignore list is the recommended entries (BottleDefaults) the site uses, then its own.
                    // 'internal' settings are saved by the list's field, not shown as fields of their own
                    'notfound_ignore_list'                      => ['default' => '', 'name' => esc_html__('Ignore these 404s', 'bottle'), 'type' => 'defaultslist', 'defaults' => 'notfound_ignore'],
                    'notfound_ignore_defaults'                  => ['default' => 1, 'type' => 'internal'],
                    'notfound_ignore_off'                       => ['default' => '', 'type' => 'internal'],
                    'notfound_ignore_seen'                      => ['default' => '', 'type' => 'internal', 'file' => false],
                    'notfound_instant_enabled'                  => ['default' => 0, 'name' => esc_html__('Instant-block paths enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'notfound_instant_list'                     => ['default' => '', 'name' => esc_html__('Instant-block paths', 'bottle'), 'type' => 'defaultslist', 'defaults' => 'notfound_instant'],
                    'notfound_instant_defaults'                 => ['default' => 1, 'type' => 'internal'],
                    'notfound_instant_off'                      => ['default' => '', 'type' => 'internal'],
                    'notfound_instant_seen'                     => ['default' => '', 'type' => 'internal', 'file' => false],
                ]
            ],
            'exclusion' => [
                'name'                                          => esc_html__('Exclude', 'bottle'),
                'description'                                   => esc_html__('Exclusions to prevent false positives or other problems.', 'bottle'),
                'settings'                                      => [
                    'exclude_matching_enabled'                  => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'exclude_matching_urls'                     => ['default' => 'wp-json', 'name' => esc_html__('Exclude URLs (begins with; one per line)', 'bottle'), 'type' => 'patternlist', 'help' => esc_html__('Matches the start of the path, for example wp-json. Regular expressions are allowed.', 'bottle')],
                    'exclude_matching_urls_contains'            => ['default' => '', 'name' => esc_html__('Exclude URLs (contains; one per line)', 'bottle'), 'type' => 'patternlist', 'help' => esc_html__('Matches anywhere in the path. Regular expressions are allowed.', 'bottle')],
                    'exclude_matching_ips'                      => ['default' => '', 'name' => esc_html__('Exclude matching IP addresses (one per line)', 'bottle'), 'type' => 'patternlist', 'help' => esc_html__('An IP address, or a range in CIDR notation, such as 192.168.0.0/24 or 2001:db8::/32.', 'bottle')],
                    'exclude_infrastructure'                    => ['default' => 0, 'name' => esc_html__('Exclude Infrastructure IPs (Stripe, Pingdom)', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                ]
            ],
            'PoW_solved' => [
                'name'                                          => esc_html__('Proof-of-Work', 'bottle'),
                'description'                                   => esc_html__('A JavaScript-based proof-of-work. When a session or IP hits a throttle condition, Bottle displays a page with a JavaScript proof-of-work process. It will take several seconds for the browser to run the hash functions to solve the puzzle, and the client then stores the solution in a cookie that can be verified by the server. The length of random data string dictates the difficulty of the puzzle, and thus, the amount of delay encountered by visitors to solve the puzzle. Optionally, you can use Cloudflare Turnstile as an alternative to the built-in PoW. To enable Turnstile, enter the site key and secret key.', 'bottle'),
                'settings'                                      => [
                    'pow_enabled'                               => ['default' => 0, 'name' => esc_html__('Enabled', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'pow_session_timeout'                       => ['default' => 1200, 'name' => esc_html__('Proof-of-work solution expiration time (seconds)', 'bottle'), 'type' => 'number'],
                    'pow_data_timeout'                          => ['default' => 120, 'name' => esc_html__('Proof-of-work data timeout (seconds)', 'bottle'), 'type' => 'number'],
                    'pow_data_length'                           => ['default' => 4, 'name' => esc_html__('Length of random data string.', 'bottle'), 'type' => 'number'],
                    'pow_turnstile_site_key'                    => ['default' => '', 'name' => esc_html__('Cloudflare Turnstile Site Key (optional)', 'bottle'), 'type' => 'string'],
                    'pow_turnstile_secret_key'                  => ['default' => '', 'name' => esc_html__('Cloudflare Turnstile Secret Key (optional)', 'bottle'), 'type' => 'string'],
                ]
            ],
            'logging' => [
                'name'                                          => esc_html__('Logging', 'bottle'),
                'description'                                   => esc_html__('Logging settings. "Throttle Logging Enabled" is recommended, as this logs all throttle-related actions. Note that the "Request Logging Enabled" will log all requests to WordPress. It\'s useful for initial configuration and debugging, but you should leave this off for maximum performance.', 'bottle'),
                'settings'                                      => [
                    'logging_enabled'                           => ['default' => 0, 'name' => esc_html__('Throttle Logging Enabled (recommended)', 'bottle'), 'type' => 'toggle', 'recommended' => true],
                    'logging_requests_enabled'                  => ['default' => 0, 'name' => esc_html__('Request Logging Enabled. Leave disabled after setup.', 'bottle'), 'type' => 'toggle'],
                    'logging_path'                              => ['default' => '', 'name' => esc_html__('Logging path. Leave blank for default path.', 'bottle'), 'type' => 'pathstring'],
                    'logging_keep_days'                         => ['default' => 7, 'name' => esc_html__('Number of days to keep log files.', 'bottle'), 'type' => 'number'],
                    'debug_logging_enabled'                     => ['default' => 0, 'name' => esc_html__('Debug Logging Enabled', 'bottle'), 'type' => 'toggle'],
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

    // a setting's display name, or the key itself when it isn't a known setting
    public function get_field_name( $key ) {
        foreach( $this->settings as $group => $group_settings ) {
            if ( isset( $group_settings['settings'][ $key ]['name'] ) ) {
                return $group_settings['settings'][ $key ]['name'];
            }
        }
        return $key;
    }

    // toggles flagged 'recommended' => true, enabled by the "Enable Recommended Defaults" button
    public function get_recommended_settings() {
        $recommended = [];
        foreach( $this->settings as $group => $group_settings ) {
            foreach ( $group_settings['settings'] as $setting => $setting_data ) {
                if ( ! empty( $setting_data['recommended'] ) ) {
                    $recommended[] = $setting;
                }
            }
        }
        return $recommended;
    }

    public function load_settings() {
        $this->loaded_options = get_option('bottle-settings');
    }

    // used to determine if we should warn user that bottle is enabled but not running
    public function get_enabled_settings() {
        $enabled = [];
        if ( $this->loaded_options ) {
            foreach ($this->loaded_options as $option => $value) {
                if (str_ends_with($option, '_enabled') and $value == 1 and $option != 'debug_logging_enabled') {
                    $enabled[] = $option;
                }
            }
        }
        return (sizeof($enabled) > 0) ? $enabled : false;
    }

    public function write_settings() {

        $options = get_option('bottle-settings');

        $upload_base = BottleUtils::get_settings_path();
        if ( ! $upload_base ) {
            return false;
        }

        if ( ! BottleUtils::test_filesystem_direct() ) {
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
            if ( ! wp_delete_file($upload_base . '/bottle_settings.php') ) {
                return false;
            }
        }
        // prepare a $str of the php settings to write
        // an extra safeguard to make sure no file before we start writing
        if ( ! file_exists($upload_base . '/bottle_settings.php')) {
            $str = '<?php' . PHP_EOL;
            foreach ($this->settings as $group => $group_settings) {
                foreach ($group_settings['settings'] as $setting => $setting_data) {
                    // only used on the settings page
                    if ( isset( $setting_data['file'] ) and ! $setting_data['file'] ) {
                        continue;
                    }
                    $upper = strtoupper($setting);
                    $value = 0;
                    if ( isset($options[$setting]) ) {
                        $value = $options[$setting];
                    } else {
                        $value = $setting_data['default'];
                    }
                    // phpcs:disable WordPress.PHP.DevelopmentFunctions.error_log_var_export -- not debug output: writes safely escaped literals into the settings file
                    // var_export produces a correctly escaped PHP literal; never interpolate
                    // option values into the generated PHP source directly (code injection).
                    if ( is_int($value) or is_float($value) ) {
                        $value = var_export( $value, true );
                    } else if ( is_numeric($value) ) {
                        $value = var_export( $value + 0, true );
                    } else {
                        $value = var_export( (string) $value, true );
                    }
                    $line = "define(" . var_export( 'BOTTLE_' . $upper, true ) . ", {$value});";
                    $str .= $line . PHP_EOL;
                }
            }

            /**
             * Bottle PoW key generation
             */
            $key = false;
            if ( defined('BOTTLE_POW_KEY')) {
                $key = BOTTLE_POW_KEY;
            } else {
                $key = BottleUtils::get_random_string(10);
            }

            $str .= "define('BOTTLE_POW_KEY', " . var_export( (string) $key, true ) . ");" . PHP_EOL;

            /**
             * Strings used on the PoW screen; displayed before wordpress loads translations,
             * so saving these to php is a workaround.
             */
            $language_strings = [
                'BOTTLE_STR_VERIFY' =>       esc_html__("Verify you are human", 'bottle'),
                'BOTTLE_STR_STATUS' =>       esc_html__("Status", 'bottle'),
                'BOTTLE_STR_PENDING' =>      esc_html__("Pending", 'bottle'),
                'BOTTLE_STR_CONFIRM' =>      esc_html__("Confirming your humanity...", 'bottle'),
                'BOTTLE_STR_DONE' =>         esc_html__("Done!", 'bottle'),
                'BOTTLE_STR_CONTINUE' =>     esc_html__("Continue", 'bottle'),
                'BOTTLE_STR_ERROR' =>        esc_html__("An error occurred", 'bottle'),
                'BOTTLE_STR_COOKIES' =>      esc_html__("Cookies are required. Please enable cookies and reload this page, or wait a little while and try again.", 'bottle'),
                'BOTTLE_STR_THROTTLED' =>    esc_html__("Throttled, please try again in a few minutes", 'bottle'), // for the 429 message
                'BOTTLE_STR_BUSY' =>         esc_html__("This page is busy right now", 'bottle'), // for the 503 page (Page matching cap)
                'BOTTLE_STR_BUSY_RETRY' =>   esc_html__("Try again in a moment. It reloads by itself in 30 seconds.", 'bottle'),
            ];
            
            foreach ( $language_strings as $lang_key => $lang_text ) {
                $str .= "define(" . var_export( $lang_key, true ) . ", " . var_export( (string) $lang_text, true ) . ");" . PHP_EOL;
            }
            
            $str .= "define('BOTTLE_INSTALL', true);" . PHP_EOL;
            $str .= "define('BOTTLE_SETTINGS_VERSION', " . var_export( BOTTLE_VERSION, true ) . ");" . PHP_EOL;
            // phpcs:enable WordPress.PHP.DevelopmentFunctions.error_log_var_export

            // one-shot exclusive write of php settings file
            if ( ! @file_put_contents($upload_base . '/bottle_settings.php', $str, LOCK_EX) ) {
                return false;
            }

            // if file was written, we are successful
            return true;
        }

        // couldn't delete the file or it was somehow already written, so we fail
        return false;
    }
}