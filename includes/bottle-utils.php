<?php
defined( 'ABSPATH' ) or die( 'Error' );

require_once __DIR__ . '/bottle-defaults.php';

class BottleUtils {

	/**
	 * Safely get the value of a constant and prevent errors if the constant has not yet been defined.
	 * This keeps logs clean when performing an upgrade and establishing new settings.
	 */
	public static function safe_const($name, $val = false) {
		if ( ! defined($name) ) {
			BottleUtils::debug_log( 'undefined const ' . $name );
			return $val;
		} else {
            //BottleUtils::debug_log( 'const ' . $name . ' ' . constant($name));
			return constant($name);
		}
	}

    /**
     * increment will ignore the new value when object cache is being used,
     * since the object cache supports an increment function.
     */
    public static function count_increment( $key, $new_value, $expire ) {
        $key = str_replace( ' ', '_', $key );
        if ( wp_using_ext_object_cache() ) {
            // todo return $r; refactor
            $r = wp_cache_incr( $key, 1, BOTTLE_PREFIX );
        } else {
            // keep the expiry the count started with, as the object cache does: set_transient() alone
            // would push it to a full $expire from now on every increment, so a steady trickle (one
            // event every 30 seconds against a 60-second window) would never let the count expire
            // Both options were just read by count_get(), so these get_option() calls cost no query.
            // While the window is open only the value is written: set_transient() would also rewrite
            // the expiry row, even unchanged (it's stored as a string and compared to an integer),
            // so this saves a SELECT and an UPDATE per increment
            $until = (int) get_option( '_transient_timeout_' . $key );
            if ( $until > time() and get_option( '_transient_' . $key ) !== false ) {
                update_option( '_transient_' . $key, $new_value );
            } else {
                // no window yet, or it has just ended
                set_transient( $key, $new_value, $until ? 1 : $expire );
            }

            // formerly had a bug resetting the expiry:
            // set_transient( $key, $new_value, $expire );      // sets expiry to now + $expire again
        }
    }

    /**
     * get will pull either from persistent object cache or transient
     * todo: return a valid number
     */
    public static function count_get( $key ) {
        return self::data_get( $key );
    }

    /**
     * get will pull either from persistent object cache or transient
     * todo: return a valid time
     */
    public static function time_get( $key ) {
        return self::data_get( $key );
    }

    /**
     * set will set either persistent object cache or transitent
     * todo: validate value is a valid time
     */
    public static function time_set( $key, $value, $expire ) {
        self::data_set( $key, $value, $expire );
    }

    /**
     * get will pull either from persistent object cache or transient
     */
    public static function data_get( $key ) {
        $key = str_replace( ' ', '_', $key );
        if ( wp_using_ext_object_cache() ) {
            return wp_cache_get( $key, BOTTLE_PREFIX );
        } else {
            return get_transient( $key );
        }
    }

    /**
     * Several keys in one call, returned as a list in the same order as $keys (false for a missing
     * key). With a persistent object cache this is one round trip (a single MGET with redis) instead
     * of one per key; with transients there is no batch api, so each key is read in turn.
     */
    public static function data_get_multiple( array $keys ) : array {
        $keys = str_replace( ' ', '_', $keys );
        if ( wp_using_ext_object_cache() and function_exists( 'wp_cache_get_multiple' ) ) {
            $found = wp_cache_get_multiple( $keys, BOTTLE_PREFIX );
            return array_map( function( $key ) use ( $found ) {
                return $found[ $key ] ?? false;
            }, $keys );
        }
        return array_map( [ __CLASS__, 'data_get' ], $keys );
    }

    /**
     * set will set either persistent object cache or transitent
     * todo: validate value is an array
     */
    public static function data_set( $key, $value, $expire ) {
        $key = str_replace( ' ', '_', $key );
        if ( wp_using_ext_object_cache() ) {
            wp_cache_set( $key, $value, BOTTLE_PREFIX, $expire );
        } else {
            set_transient( $key, $value, $expire );
        }
    }

    /**
     * Start one of at most $limit things running at once (Page matching cap), counted in the
     * persistent object cache so every PHP worker shares the count. Returns the key to pass to
     * concurrent_leave() when done; false when $limit are already running (nothing is counted);
     * or '' when it can't be counted (no persistent object cache, or the cache refused), which
     * callers treat as allowed.
     *
     * A worker that's killed never calls concurrent_leave(), so a count could only grow. To keep
     * that from shrinking the cap for good, the count is kept per minute: a request adds to this
     * minute's key and takes away from the same key when done, and the total is this minute's key
     * plus the last one's. A count left behind stops mattering within two minutes, without relying
     * on how a cache backend handles expiry on increments. A page running longer than that stops
     * being counted, so the cap can only be generous, never stuck.
     */
    public static function concurrent_enter( string $key, int $limit ) {
        if ( $limit <= 0 or ! wp_using_ext_object_cache() ) {
            return '';
        }
        $minute = intdiv( time(), 60 );
        $now = $key . '_' . $minute;
        // add() only creates it, so the expiry (just for cleanup) is set once
        wp_cache_add( $now, 0, BOTTLE_PREFIX, 3 * MINUTE_IN_SECONDS );
        $count = wp_cache_incr( $now, 1, BOTTLE_PREFIX );
        if ( $count === false ) {
            return '';
        }
        $before = (int) wp_cache_get( $key . '_' . ( $minute - 1 ), BOTTLE_PREFIX );
        if ( (int) $count + max( 0, $before ) > $limit ) {
            wp_cache_decr( $now, 1, BOTTLE_PREFIX );
            return false;
        }
        return $now;
    }

    // the end of something concurrent_enter() started: $counted is the key it returned
    public static function concurrent_leave( string $counted ) {
        if ( $counted !== '' ) {
            wp_cache_decr( $counted, 1, BOTTLE_PREFIX );
        }
    }

    /**
     * reset will ignore the new value
     */
    public static function count_reset( $key, $new_value, $expire ) {
        self::data_set( $key, 1, $expire );
    }

	public static function mem_convert($size)
	{
		$unit= ['b','kb','mb','gb','tb','pb'];
		return @round($size/pow(1024,($i=floor(log($size,1024)))),2).' '.$unit[$i];
	}

    public static function get_settings_path() {
        $upload_dir = wp_upload_dir();
        $upload_base = false;
        if ($upload_dir) {
            $upload_base = $upload_dir['basedir'] . '/bottle';
        }

        if ( ! $upload_base ) {
            return false;
        }
        return $upload_base;
    }

    private static function get_log_base() {
        $base = '';
        if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
            $base = BOTTLE_LOGGING_PATH;
        } else {
            $base = self::get_settings_path();
        }
        return $base;
    }

    public static function get_log_files_path_for_last_n_days( $n = 10 ) {
        $base = self::get_log_base();
        $files = [];
        $now = new DateTime('now');
        for ($i = 0; $i < $n; $i++) {
            $day = clone $now;
            $day->modify('-' . $i . ' days');
            $daystr = $day->format('Ymd');
            $path = $base . '/wordpress-bottle-' . $daystr . '.log';
            if ( file_exists( $path ) ) {
                array_push( $files, $path );
            }
        }
        return $files;
    }

    public static function get_log_file_path() {
		$now = new DateTime('now');
		$nowstr = $now->format('Ymd');
        $base = self::get_log_base();
		$path = $base . '/wordpress-bottle-' . $nowstr . '.log';
        return $path;
    }

    public static function get_bot_log_file_path() {
		$now = new DateTime('now');
		$nowstr = $now->format('Ymd');
        $base = self::get_log_base();
		$path = $base . '/wordpress-bottle-bot-' . $nowstr . '.log';
        return $path;
    }

    public static function get_request_tracking_log_file_path() {
        $base = self::get_log_base();
		$path = $base . '/wordpress-bottle-tracking.log';
        return $path;
    }

    // performance: eliminates using get_declared_classes function
    // performance: dynamically include php only when needed
    public static function get_all_classes_of_type($type) {
        switch ($type) {
            case 'BottleTestExcludeBase':
                require 'tests/exclude/test-exclude0Loopback.php';
                require 'tests/exclude/test-exclude1IP.php';
                require 'tests/exclude/test-exclude2URL.php';
                require 'tests/exclude/test-excludeAuthenticated.php';
                require 'tests/exclude/test-excludeInfrastructure.php';
                return ['BottleTestExcludeLoopback', 'BottleTestExcludeIP', 'BottleTestExcludeURL', 'BottleTestExcludeAuthenticated', 'BottleTestExcludeInfrastructure'];
                break;
            case 'BottleTestSessionBase':
                require 'tests/session/test-session0perIP.php';
                require 'tests/session/test-session1requestRate.php';
                require 'tests/session/test-session2overall.php';
                return ['BottleTestSessionPerIP', 'BottleTestSessionRequestRate', 'BottleTestSessionOverall'];
                break;
            case 'BottleTestRequestPre404':
                require 'tests/request/test-requestRatePerIP.php';
                require 'tests/request/test-requestRatePerBot.php';
                require_once 'tests/request/test-404.php'; // holds both 404 tests
                // the early 404 check goes first: an IP already over its 404 limit is refused
                // without touching the rate counters
                return ['BottleTest404Early', 'BottleTestRequestPerBotRequestRate', 'BottleTestRequestPerIPRequestRate'];
                break;
            case 'BottleTestRequestPost404':
                require_once 'tests/request/test-404.php';
                return ['BottleTest404'];
                break;
        }
        return [];
        /*
        $children = [];
        foreach( get_declared_classes() as $class ) {
            if( is_subclass_of( $class, $type ) ) {
                $children[] = $class;
            }
        }
        return $children;
        */
    }

    public static function test_filesystem_direct() {
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php' );	
			require_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php' );
		}

        // make sure proper fs constants are defined so plugin can activate properly
        if ( ! defined('FS_CHMOD_DIR') ) {
            define('FS_CHMOD_DIR', (0755 & ~umask()));
        }
        if ( ! defined('FS_CHMOD_FILE') ) {
            define('FS_CHMOD_FILE', (0644 & ~umask()));
        }

        return class_exists( 'WP_Filesystem_Direct' );
    }

    public static function test_file_path( $path ) {
        if ( self::test_filesystem_direct() ) {
            $fs = new WP_Filesystem_Direct( null );
            $writeable = @$fs->is_writable($path);
            $write_string = ($writeable) ? 'writeable' : 'not writeable';
            BottleUtils::debug_log('testing path ' . $path . ' ' . $write_string);
            return $writeable;
        }
    }

    /**
     * Logs are pipe-delimited, so strip the delimiter (and line breaks) from untrusted values
     * such as the user agent and path; otherwise a request can shift or forge log columns.
     */
    public static function log_field( $value ) {
        return str_replace( ['|', "\r", "\n"], ['', '', ''], (string) $value );
    }

    /**
     * Throttle log line: time|ip|reason|path|ua|bot|verified, plus an optional eighth field of
     * details. Only 404 refusals write it (a JSON object saying which 404s or instant-block entry
     * caused the refusal); BottleAdminUtils::format_for_table() shows it under the path.
     */
    public static function log( $ip, $ua, $bot, $verified, $verifiable, $reason, $path, $detail = '' ) {
        if ( defined('BOTTLE_LOGGING_ENABLED') and BOTTLE_LOGGING_ENABLED ) {
            $fields = [ $ip, $reason, $path, $ua, ($bot) ? 'bot' : '', ($verified) ? 'verified' : (($verifiable) ? 'unverified' : '') ];
            if ( $detail !== '' ) {
                $fields[] = $detail;
            }
            $str = implode('|', array_map( [ __CLASS__, 'log_field' ], $fields ));
            $logpath = self::get_log_file_path();
            self::log_string( $str, $logpath );
        }
    }

    /**
     * The URL and IP pattern settings (exclusions): regular expressions, one per
     * line (or separated by |, as saved before 0.5.1), joined into one alternation for preg_match
     * with / delimiters. Blank lines are dropped, and unescaped slashes are escaped so an entry
     * like blog/2024 doesn't end the expression. $strip_leading_slash: for lists matched after
     * ^\/, so an entry written as /wp-json works the same as wp-json.
     */
    public static function pattern_list( $value, bool $strip_leading_slash = false ) : string {
        $entries = [];
        foreach ( preg_split( '/[\r\n|]+/', (string) $value ) as $entry ) {
            $entry = trim( $entry );
            if ( $strip_leading_slash ) {
                $entry = ltrim( $entry, '/' );
            }
            if ( $entry !== '' ) {
                $entries[] = preg_replace( '~(?<!\\\\)/~', '\\/', $entry );
            }
        }
        return implode( '|', $entries );
    }

    /**
     * Whether an entry is an IP address (IPv4 or IPv6) or a CIDR range (192.168.0.0/24,
     * 2001:db8::/32), the forms the excluded IP list takes.
     */
    public static function is_ip_or_cidr( string $entry ) : bool {
        return self::ip_range( $entry ) !== null;
    }

    // [ packed network address, prefix bits ] for an IP or CIDR entry, or null for anything else
    private static function ip_range( string $entry ) {
        $entry = trim( $entry );
        $bits = null;
        if ( strpos( $entry, '/' ) !== false ) {
            [ $entry, $bits ] = explode( '/', $entry, 2 );
            if ( ! ctype_digit( $bits ) ) {
                return null;
            }
            $bits = (int) $bits;
        }
        if ( filter_var( $entry, FILTER_VALIDATE_IP ) === false ) {
            return null;
        }
        $packed = inet_pton( $entry );
        $max = strlen( $packed ) * 8;   // 32 for IPv4, 128 for IPv6
        if ( $bits === null ) {
            $bits = $max;
        } else if ( $bits > $max ) {
            return null;
        }
        return [ $packed, $bits ];
    }

    /**
     * The excluded IP list: one entry per line (or |-separated, as stored). An IP address matches
     * only itself; a CIDR range (192.168.0.0/24, 2001:db8::/32) matches every address in it.
     * Entries saved before 0.5.1 in other forms still work as they did: the start of an address
     * (192.0.2.) matches addresses beginning with it, and anything else is a regular expression
     * matched anywhere in the address. Returns the first entry that matches, or '' for none.
     */
    public static function ip_list_match( string $ip, $list ) : string {
        static $parsed = [];
        $list = (string) $list;
        $packed_ip = filter_var( $ip, FILTER_VALIDATE_IP ) !== false ? inet_pton( $ip ) : false;
        if ( trim( $list ) === '' ) {
            return '';
        }
        if ( ! isset( $parsed[ $list ] ) ) {
            $parsed[ $list ] = [];
            foreach ( preg_split( '/[\r\n|]+/', $list ) as $entry ) {
                $entry = trim( $entry );
                if ( $entry !== '' ) {
                    $parsed[ $list ][] = [ $entry, self::ip_range( $entry ) ];
                }
            }
        }
        foreach ( $parsed[ $list ] as [ $entry, $range ] ) {
            if ( $range !== null ) {
                [ $net, $bits ] = $range;
                if ( $packed_ip === false or strlen( $packed_ip ) !== strlen( $net ) ) {
                    continue;   // IPv4 never matches an IPv6 range, and the reverse
                }
                $bytes = intdiv( $bits, 8 );
                if ( substr( $packed_ip, 0, $bytes ) !== substr( $net, 0, $bytes ) ) {
                    continue;
                }
                $rest = $bits % 8;
                if ( $rest ) {
                    $mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
                    if ( ( ord( $packed_ip[ $bytes ] ) & $mask ) !== ( ord( $net[ $bytes ] ) & $mask ) ) {
                        continue;
                    }
                }
                return $entry;
            }
            // older entries: the start of an address, or a regular expression
            if ( preg_match( '/^[0-9a-f.:]+$/i', $entry ) ) {
                if ( stripos( $ip, $entry ) === 0 ) {
                    return $entry;
                }
            } else if ( @preg_match( '/' . str_replace( '/', '\/', $entry ) . '/', $ip ) ) {
                return $entry;
            }
        }
        return '';
    }

    /**
     * Path lists, as used by the 404 settings: one entry per line (or separated by |), matched
     * against the request path ignoring case. An entry that starts with "/" matches the start of
     * the path, one that starts with "." matches the end (a file extension), and anything else
     * matches anywhere in it. "*" matches any run of characters. Entries are plain text, not
     * regular expressions. $extensions false: no end matching, so ".ext" matches anywhere like any
     * other text (Overall matching URLs).
     *
     * Returns the first entry that matches, or '' for none.
     */
    public static function path_list_match( string $path, $list, bool $extensions = true ) : string {
        static $compiled = [];
        $list = (string) $list;
        if ( trim( $list ) === '' ) {
            return '';
        }
        $cache_key = ( $extensions ? 'e:' : 'n:' ) . $list;
        if ( ! isset( $compiled[ $cache_key ] ) ) {
            $compiled[ $cache_key ] = [];
            foreach ( preg_split( '/[\r\n|]+/', $list ) as $entry ) {
                $entry = trim( $entry );
                if ( $entry === '' ) {
                    continue;
                }
                $body = str_replace( '\*', '.*', preg_quote( strtolower( $entry ), '#' ) );
                if ( $entry[0] === '/' ) {
                    $regex = '#^' . $body . '#';
                } else if ( $extensions and $entry[0] === '.' ) {
                    $regex = '#' . $body . '$#';
                } else {
                    $regex = '#' . $body . '#';
                }
                $compiled[ $cache_key ][ $entry ] = $regex;
            }
        }
        $path = strtolower( $path );
        foreach ( $compiled[ $cache_key ] as $entry => $regex ) {
            if ( preg_match( $regex, $path ) ) {
                return (string) $entry;
            }
        }
        return '';
    }

    public static function log_bot( $ip, $ua, $verified, $is_verifiable_bot, $path ) {
        if ( defined('BOTTLE_LOGGING_ENABLED') and BOTTLE_LOGGING_ENABLED ) {
            $verified_str = '';
            if ( $is_verifiable_bot and $verified ) {
                $verified_str = '::verified';
            } else if ( $is_verifiable_bot and ! $verified ) {
                $verified_str = '::unverified';
            }
            $str = implode('|', [ self::log_field( $ip ), self::log_field( $ua ) . $verified_str, self::log_field( $path ) ]);
            $logpath = self::get_bot_log_file_path();
            self::log_string( $str, $logpath );
        }
    }

	public static function log_string( $txt, $path ) {        
        $now = new DateTime('now');
        $nowstr = $now->format('Y-m-d H:i:s');
        file_put_contents($path, $nowstr . '|' . $txt . PHP_EOL , FILE_APPEND | LOCK_EX);
	}

    /**
     * Debug logging is off unless BOTTLE_DEBUG_LOGGING_ENABLED is set and true. (It used to be on
     * whenever the constant was missing, e.g. before the settings were first saved.)
     * Callers that build expensive messages can check this first.
     */
    public static function debug_enabled() : bool {
        return defined( 'BOTTLE_DEBUG_LOGGING_ENABLED' ) and BOTTLE_DEBUG_LOGGING_ENABLED;
    }

    public static function debug_log( $txt ) {
        if ( self::debug_enabled() ) {
            error_log( 'bottle debug: ' . $txt ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the debug logger, off unless BOTTLE_DEBUG_LOGGING_ENABLED
        }
    }

    public static function cleanup_logs() {
        if ( defined('BOTTLE_LOGGING_ENABLED') and BOTTLE_LOGGING_ENABLED ) {
            $base = '';
            if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
                $base = BOTTLE_LOGGING_PATH;
            } else {
                $base = self::get_settings_path();
            }
            $files = glob( $base . '/wordpress-bottle-*.log' );
            $now = new DateTime('now');
            foreach ( $files as $file ) {
                $filename = basename( $file );
                preg_match( '/wordpress-bottle-([A-Za-z]*)-?(\d{8})\.log/', $filename, $matches );
                if ( $matches and sizeof( $matches ) == 3 ) {
                    $datestr = $matches[2];
                    $filedate = DateTime::createFromFormat( 'Ymd', $datestr );
                    $interval = $now->diff( $filedate );
                    BottleUtils::debug_log( 'cron - log file ' . $file . ' date ' . $filedate->format('Y-m-d') . ' is ' . $interval->days . ' days old' );
                    if ( $interval->days > BOTTLE_LOGGING_KEEP_DAYS ) {
                        BottleUtils::debug_log( 'cron - deleting old log file ' . $file );
                        wp_delete_file( $file );
                    }
                }
            }
        }
    }

    /**
     * Append a line to a small rolling log, keeping at least the last $max_lines lines.
     *
     * It used to count every line and shift the whole file up by one line on every call, under an
     * exclusive lock, so concurrent requests queued on this one file. Now the file is allowed to
     * grow to a size budget and is trimmed back to the last $max_lines lines only when it passes
     * it. Readers take the last lines with tail(), so the extra lines in between are never shown.
     */
    public static function write_line_fixed_length($filepath, $string, int $max_lines = 10) {

        file_put_contents($filepath, $string . PHP_EOL , FILE_APPEND | LOCK_EX);

        // filesize() is cached per request by php; clear it so we see the line just written
        clearstatcache( true, $filepath );
        if ( @filesize( $filepath ) < $max_lines * 2048 ) {
            return;
        }

        $handle = fopen( $filepath, 'c+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
        if ( ! $handle ) {
            return;
        }
        if ( flock( $handle, LOCK_EX ) ) {
            // another request may have trimmed it while we waited for the lock; check again
            clearstatcache( true, $filepath );
            if ( filesize( $filepath ) >= $max_lines * 2048 ) {
                $lines = explode( PHP_EOL, rtrim( (string) stream_get_contents( $handle ), PHP_EOL ) );
                ftruncate( $handle, 0 );
                rewind( $handle );
                fwrite( $handle, implode( PHP_EOL, array_slice( $lines, -$max_lines ) ) . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
                fflush( $handle );
            }
            flock( $handle, LOCK_UN );
        }
        fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
    }

    public static function is_logged_in() {
        if (function_exists('is_user_logged_in')) {
            return is_user_logged_in();
        }
        // is_user_logged_in won't be accessible until wordpress starts, so use a backup method
        // we don't know how to validate the cookie so this could be tampered with
        // also reports as logged in after the user has logged out for some reason
        // overall, an imperfect method of identifying logged in users, but we need a method
        // that performs better than waiting for is_user_logged_in to be available to us
        // because too much of wordpress must be loaded before that function is available.
        foreach ($_COOKIE as $x=>$y) {
            preg_match('/^(wordpress_logged_in)(.*)/', sanitize_text_field($x), $matches, PREG_OFFSET_CAPTURE);
            if ($matches) {
                $parts = preg_split("/[|]+/", sanitize_text_field($y), -1, PREG_SPLIT_DELIM_CAPTURE);
                if ($parts and sizeof($parts) == 4) {
                    return $parts[0];
                }
            }
        }

        return false;
    }

    /**
     * Signed requests from WordPress to its own site ("loopback" requests: the file editor's check
     * after a save, Site Health's tests). Their user agent is "WordPress/x.y; https://site", which
     * Bottle classes as a bot, and anyone can send that user agent. The Bottle plugin adds an
     * X-Bottle-Loopback header to every request WordPress makes to its own host (see
     * Bottle::sign_loopback_request) and the pipeline checks it here, so a real self-request can
     * be told apart from a bot that only claims to be WordPress.
     *
     * Header value: "<unix time>.<hmac>". The hmac covers the time and the host, keyed with
     * wp-config's AUTH_KEY and Bottle's own random key, neither of which leaves the server.
     */
    const LOOPBACK_HEADER = 'X-Bottle-Loopback';
    const LOOPBACK_MAX_AGE = 300; // seconds either side of now, to allow for clock drift

    private static function loopback_key() {
        // Bottle's key is generated per site when the settings are saved; without it, don't sign
        if ( ! defined( 'BOTTLE_POW_KEY' ) or BOTTLE_POW_KEY === '' ) {
            return '';
        }
        return ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . '|' . BOTTLE_POW_KEY;
    }

    // lower case, without a :port, so the sending url and the receiving Host header compare equal
    private static function loopback_host( $host ) {
        return strtolower( preg_replace( '/:\d+$/', '', (string) $host ) );
    }

    private static function loopback_signature( $timestamp, $host ) {
        return hash_hmac( 'sha256', 'bottle-loopback|' . $timestamp . '|' . self::loopback_host( $host ), self::loopback_key() );
    }

    // the header value for a request to $host, or '' when there's no key to sign with
    public static function loopback_header_value( $host ) {
        if ( self::loopback_key() === '' ) {
            return '';
        }
        $now = time();
        return $now . '.' . self::loopback_signature( $now, $host );
    }

    // true when this request carries a valid, current signature for the host it was sent to
    public static function is_signed_loopback() : bool {
        $value = $_SERVER['HTTP_X_BOTTLE_LOOPBACK'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- pattern-checked below, then only used in a hash_equals() comparison
        if ( ! is_string( $value ) or self::loopback_key() === '' ) {
            return false;
        }
        if ( ! preg_match( '/^(\d{1,12})\.([0-9a-f]{64})$/', $value, $m ) ) {
            return false;
        }
        if ( abs( time() - (int) $m[1] ) > self::LOOPBACK_MAX_AGE ) {
            return false;
        }
        $host = $_SERVER['HTTP_HOST'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only used in a hash_equals() comparison
        // hash_equals: compares in constant time, so the signature can't be guessed byte by byte
        return hash_equals( self::loopback_signature( $m[1], $host ), $m[2] );
    }

    public static function get_random_string($length) {
        $characters = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $randomString = '';
        
        for ($i = 0; $i < $length; $i++) {
            $index = random_int(0, strlen($characters) - 1);
            $randomString .= $characters[$index];
        }
        
        return $randomString;
    }

    public static function get_the_user_ip() {
		return self::get_ips_string(); // anti-spoofing solution
    }

    /**
     * We want an IP address solution that both prevents spoofing and works with a proxy such as varnish.
     * The idea behind this function is that it strips all private IPs and returns an array of only
     * public IPs.
     * 
     * A malicious user could get around Bottle by rotating spoofed IPs rapidly, as Bottle uses this as
     * the key for measuring IP-based thresholds.
     * 
     * Following advice found on this thread:
     * https://stackoverflow.com/questions/3003145/how-to-get-the-client-ip-address-in-php
     * ...indicating that if we take HTTP_X_FORWARDED_FOR (which can be easily spoofed), we also must 
     * take REMOTE_ADDR. Tested this with and without varnish (which modifies HTTP_X_FORWARDED_FOR)
     * and with spoofed requests, both with public and private IPs.
     */
    private static function get_ips_string() {
        $ips = [];
        $keys = ['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR'];
        foreach ($keys as $key) {
            if (array_key_exists($key, $_SERVER)) {
                foreach (explode(',', sanitize_text_field(wp_unslash($_SERVER[$key]))) as $ip_candidate) {
                    $ip = trim($ip_candidate);
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                        if ( ! in_array( $ip, $ips ) ) {
                            array_push( $ips, $ip );
                        }
                    }
                }
            }
        }
        return implode(', ', $ips);
    }

    // if the IP exists in a bots list, returns true. If unknown in the list, return false.
    public static function test_ip_against_list( $ip, $bot_list ) {

        // verify that $bot_list is a valid list
        $bot_lists = BottleBot::get_bot_verification_lists();
        if ( ! array_key_exists($bot_list, $bot_lists) ) {
            return false;
        }

        if ( ! $bot_list ) {
            return false;
        }

        // A crawler sends many requests from a few IPs, and each check reads and parses the whole
        // list file, so the verdict is cached for an hour, the same as the cron's refresh interval. The
        // list file's modification time is part of the key, so when the cron writes a changed list the
        // old verdicts are ignored straight away (the cron leaves the file alone when nothing changed).
        // Only with a persistent object cache: as transients, every new IP would add database rows.
        $file = self::get_settings_path() . '/ips-' . $bot_list . '.php';
        $use_cache = wp_using_ext_object_cache();
        $cache_key = BOTTLE_PREFIX . '_ipv_' . $bot_list . '_' . (int) @filemtime( $file ) . '_' . md5( $ip );
        if ( $use_cache ) {
            $cached = self::data_get( $cache_key );
            if ( $cached === 'y' or $cached === 'n' ) {
                return $cached === 'y';
            }
        }

        $result = (bool) self::checkip( $ip, $file );
        BottleUtils::debug_log('checking ip list ' . $bot_list . ' ' . $ip . ' result: ' . ( $result ? 'found' : 'not found' ));

        if ( $use_cache ) {
            self::data_set( $cache_key, $result ? 'y' : 'n', HOUR_IN_SECONDS );
        }
        return $result;
    }

    // https://stackoverflow.com/questions/79170648/how-can-i-check-if-incoming-ip-is-within-a-subnet-mask-using-php
    // https://stackoverflow.com/questions/594112/check-whether-or-not-a-cidr-subnet-contains-an-ip-address
    // https://github.com/sefinek/known-bots-ip-whitelist <-- list is from here
    // https://github.com/arcjet/well-known-bots
    private static function checkip ( $ip, $file_path = '' )
    {
        if ( ! $ip or $ip == '127.0.0.1' ) {
            return;
        }

        if ( $file_path == '' ) {
            return false;
        }

        // a plain read: loading wp-admin's filesystem classes on every bot request just to read a
        // small local file cost more than the read itself
        if ( ! is_readable( $file_path ) ) {
            return false;
        }
        $whitelist = file( $file_path );

        // handle some conditions where the data may not be available
        if ( ! $whitelist or ! is_array( $whitelist ) ) {
            return false;
        } else if ( is_array( $whitelist ) and sizeof( $whitelist ) == 0 ) {
            return false;
        }
        
        BottleUtils::debug_log( 'checking ip ' . $ip . ' against file ' . $file_path );

        //--- convert whilelist to a data structure for faster checks
        $reflist = [];
        $found = false;
        foreach ( $whitelist as $allow )
        {
            $allow = trim($allow);

            // skip the first line
            if ($allow == '<?php exit(); ?>') {
                continue;
            }
            
            $p = strpos($allow,'/');
            if ( $p === false )
            {
                $num = ip2long($allow);
                $bits = 32;
            }
            else
            {
                $num = ip2long(substr($allow,0,$p));
                $bits = intval(substr($allow,$p+1));
            }
            if ( $num !== false && $bits > 0 && $bits <= 32 )
            {
                $mask = ( 0xffffffff<<(32-$bits) ) & 0xffffffff;
                $reflist[] = [$num&$mask,$mask];
            }
        }

        //---check ipv4
        $ip = ip2long($ip);
        if ( $ip !== false )
        {
            foreach ( $reflist as $d )
                if ( $d[0] == ( $ip & $d[1] )) {
                    BottleUtils::debug_log(' -> found match for ip ' . long2ip($ip) . ' in list ' . long2ip($d[0]) . '/' . $d[1] );
                    $found = true;
                    break;
                }
        }

        unset($whitelist);
        return $found;
    }
}

// Removing enums for now to improve php compatibility
/*enum BottleCode: int {
	case Ok = 1;
	case Throttle = 2;
	case Block = 3;
}*/

// Reason enum
define('BOTTLE_REASON_HTTP_404s',       '404s');
define('BOTTLE_REASON_HTTP_RATE',       'request_rate');
define('BOTTLE_REASON_HTTP_BOT_RATE',   'bot_rate');
define('BOTTLE_REASON_SESSION_IPS',     'session_ips');
define('BOTTLE_REASON_SESSION_RATE',    'session_rate');
define('BOTTLE_REASON_OVERALL',         'overall_throttle');
define('BOTTLE_REASON_POW_SOLVED',      'PoW_solved');
define('BOTTLE_REASON_BUSY',           'overall_busy'); // Page matching cap: over the cap, sent the busy page

define('BOTTLE_RESULT_NOTRUN',          0);
define('BOTTLE_RESULT_OK',              1);
define('BOTTLE_RESULT_THROTTLE',        2);
define('BOTTLE_RESULT_BLOCK',           3);
define('BOTTLE_RESULT_EXCLUDE',         4);
define('BOTTLE_RESULT_VERIFIED',        99);

define('BOTTLE_RUN_DISABLED',           0);
define('BOTTLE_RUN_SKIP',               1);
define('BOTTLE_RUN_COMPLETE',           2);

class BottleRequest {
	public string $ip;
	public string $url;
	public string $path;
	public string $query; // querystring
	public string $method; // method: get, post, etc.
	public string $user_agent; // full user agent
	public string $agent_token; // token only (for logging)

    public bool $is_ajax;
    public bool $is_admin;
    public bool $is_cron;
    public bool $is_logged_in;
    public string $logged_in_username;

	public bool $is_bot;
    public bool $is_verified_bot;
    public bool $is_verifiable_bot;
    
    //public string $session_id;
	//public BottleSessionJWT $session;

    public function __construct() {
        $this->ip = '';
        $this->url = '';
        $this->path = '';
        $this->query = '';
        $this->method = '';
        $this->user_agent = '';
        $this->agent_token = '';

        $this->is_ajax = false;
        $this->is_admin = false;
        $this->is_cron = false;
        $this->is_logged_in = false;
        $this->logged_in_username = '';

        $this->is_bot = false;
        $this->is_verified_bot = false;
        $this->is_verifiable_bot = false;
    }

    public function init() {

        $this->is_ajax = wp_doing_ajax();
        $this->is_admin = is_admin();
        $this->is_cron = wp_doing_cron();

        $logged_in_username = BottleUtils::is_logged_in();
        $this->is_logged_in = ($logged_in_username !== false) ? true : false;
        if ($logged_in_username) {
            $this->logged_in_username = $logged_in_username;
        }

		// IP address
		$this->ip = BottleUtils::get_the_user_ip();
		if ($this->ip == '') {
			return; // exit for localhost
		}

		// Path
		$this->url = home_url(array_key_exists('REQUEST_URI', $_SERVER) ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) : '');
		
        // since sanitize_url can return null, we need to check for that before parsing the URL
        // https://developer.wordpress.org/reference/functions/sanitize_url/
        if ( ! is_null($this->url) ) {
            $this->path = wp_parse_url( $this->url, PHP_URL_PATH );
        } else {
            $this->path = '';
        }
		$this->method = array_key_exists('REQUEST_METHOD', $_SERVER) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
		$this->query = array_key_exists('QUERY_STRING', $_SERVER) ? sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING'])) : '';

		// User agent
		$this->user_agent = array_key_exists('HTTP_USER_AGENT', $_SERVER) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';

		// See if this matches a list of our known bots
		// At this stage, we're identify self-reporting bots based stricly on user agent. So they could be impersonators.
		$bot = BottleBot::identify_bot( $this->user_agent );
		if ( $bot ) {
			// mark that this request has identified itself as a bot
            $this->is_bot = true;
            
            // set the matching bot token for loggging
            $this->agent_token = $bot;

            $lists_to_check = BottleBot::get_bot_lists_by_token( $this->agent_token );
            if ( $lists_to_check and sizeof($lists_to_check) > 0 ) {
                $this->is_verifiable_bot = true;
                foreach ($lists_to_check as $list) {
                    $this->is_verified_bot = BottleUtils::test_ip_against_list( $this->ip, $list );
                    if ($this->is_verified_bot) {
                        break;
                    }
                }
            }
            unset($lists_to_check);
		}

        // if a user agent is blank, we assume it's a bot
        if ( $this->user_agent === '' ) {
            $this->user_agent = '[Blank]';
            $this->is_bot = true;
            $this->agent_token = '[blank]';
        }

        return true;
    }
}

class BottleTestResult {
    public string $test;
    public string $type;
    public int $result;
    public int $run_status;
    public string $reason;
	public string $message;
    public string $uri;
    public bool $pow_solved;
    public string $detail; // extra throttle log field; see BottleUtils::log()

	public function __construct() {
        $this->test = '';
        $this->type = '';
        $this->result = BOTTLE_RESULT_OK;
        $this->run_status = BOTTLE_RUN_DISABLED;
        $this->reason = false;
		$this->message = false;
        $this->uri = false;
        $this->pow_solved = false;
        $this->detail = '';
	}
}