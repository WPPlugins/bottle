<?php
defined( 'ABSPATH' ) or die( 'Error' );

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
        if ( wp_using_ext_object_cache() ) {
            // todo return $r; refactor
            $r = wp_cache_incr( $key );
        } else {
            set_transient( $key, $new_value, $expire );
        }
    }

    /**
     * get will pull either from persistent object cache or transient
     */
    public static function count_get( $key ) {
        if ( wp_using_ext_object_cache() ) {
            return wp_cache_get( $key );
        } else {
            return get_transient( $key );
        }
    }

    /**
     * reset will ignore the new value
     */
    public static function count_reset( $key, $new_value, $expire ) {
        if ( wp_using_ext_object_cache() ) {
            wp_cache_set( $key, 1, '', $expire ); // group is empty
        } else {
            set_transient( $key, 1, $expire );
        }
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

    public static function get_log_file_path() {
		$now = new DateTime('now');
		$nowstr = $now->format('Ymd');
        $base = '';
        if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
            $base = BOTTLE_LOGGING_PATH;
        } else {
            $base = self::get_settings_path();
        }
		$path = $base . "/wordpress-bottle-{$nowstr}.log";
        return $path;
    }

    public static function get_request_tracking_log_file_path() {
        $base = '';
        if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
            $base = BOTTLE_LOGGING_PATH;
        } else {
            $base = self::get_settings_path();
        }
		$path = $base . "/wordpress-bottle-tracking.log";
        return $path;
    }

    public static function get_all_classes_of_type($type) {
        $children = [];
        foreach( get_declared_classes() as $class ) {
            if( is_subclass_of( $class, $type ) ) {
                $children[] = $class;
            }
        }
        return $children;
    }

    public static function test_filesystem_direct() {
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php' );	
			require_once( ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php' );
		}
        return class_exists( 'WP_Filesystem_Direct' );
    }

    public static function test_file_path( $path ) {
        $fs = new WP_Filesystem_Direct( null );
        $writeable = @$fs->is_writable($path);
        $write_string = ($writeable) ? 'writeable' : 'not writeable';
        BottleUtils::debug_log('testing path ' . $path . ' ' . $write_string);
        return $writeable;
    }

    public static function log( $ip, $reason, $path ) {
        if ( defined('BOTTLE_LOGGING_ENABLED') and BOTTLE_LOGGING_ENABLED ) {
            $str = implode('|', [ $ip, $reason, $path ]);
            $logpath = self::get_log_file_path();
            self::log_string( $str, $logpath );
        }
    }

	public static function log_string( $txt, $path ) {        
        $now = new DateTime('now');
        $nowstr = $now->format('Y-m-d H:i:s');
        file_put_contents($path, $nowstr . '|' . $txt . PHP_EOL , FILE_APPEND | LOCK_EX);
	}

    public static function debug_log( $txt ) {
        if ( ! defined('BOTTLE_DEBUG_LOGGING_ENABLED') or BOTTLE_DEBUG_LOGGING_ENABLED ) {
            error_log( 'bottle debug: ' . $txt );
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
                preg_match( '/wordpress-bottle-(\d{8})\.log/', $filename, $matches );
                if ( $matches and sizeof( $matches ) == 2 ) {
                    $datestr = $matches[1];
                    $filedate = DateTime::createFromFormat( 'Ymd', $datestr );
                    $interval = $now->diff( $filedate );
                    BottleUtils::debug_log( 'cron - log file date ' . $filedate->format('Y-m-d') . ' is ' . $interval->days . ' days old' );
                    if ( $interval->days > BOTTLE_LOGGING_KEEP_DAYS ) {
                        BottleUtils::debug_log( 'cron - deleting old log file ' . $file );
                        wp_delete_file( $file );
                    }
                }
            }
        }
    }

    /**
     * https://stackoverflow.com/questions/2162497/efficiently-counting-the-number-of-lines-of-a-text-file-200mb
     */
    private static function file_line_count($filepath) {
        $linecount = 0;
        $handle = fopen($filepath, "r");
        while (!feof($handle)) {
            $line = fgets($handle);
            if ($line) {
                $linecount++;
            }
        }
        fclose($handle);
        return $linecount;
    }

    /**
     * function to efficiently keep max number of lines in a log file - works by shifting lines
     */
    public static function write_line_fixed_length($filepath, $string, int $max_lines = 10) {

        file_put_contents($filepath, $string . PHP_EOL , FILE_APPEND | LOCK_EX);

        if ( self::file_line_count($filepath) <= $max_lines ) {
            return;
        }

        $firstline = false;
        if($handle = fopen($filepath,'c+')){
            if(!flock($handle,LOCK_EX)){fclose($handle);}
            $offset = 0;
            $len = filesize($filepath);
            while(($line = fgets($handle,4096)) !== false){
                if(!$firstline){$firstline = $line;$offset = strlen($firstline);continue;}
                $pos = ftell($handle);
                fseek($handle,$pos-strlen($line)-$offset);
                fputs($handle,$line);
                fseek($handle,$pos);
            }
            fflush($handle);
            ftruncate($handle,($len-$offset));
            flock($handle,LOCK_UN);
            fclose($handle);
        }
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

    /**
     * Retrieves the most likely originating IP address by checking standard proxy headers.
     * Returns the first valid, non-private/non-reserved IP found.
     * 
     * @return string|false The validated IP address or false if none found.
     */
    // https://sqlpey.com/php/php-client-ip-retrieval-techniques/
    /*
    public static function get_client_ip(){
        $ip_headers = array(
            'HTTP_CLIENT_IP', 
            'HTTP_X_FORWARDED_FOR', 
            'HTTP_X_FORWARDED', 
            'HTTP_X_CLUSTER_CLIENT_IP', 
            'HTTP_FORWARDED_FOR', 
            'HTTP_FORWARDED', 
            'REMOTE_ADDR'
        );

        foreach ($ip_headers as $key){
            if (array_key_exists($key, $_SERVER) === true){
                // Handle comma-separated lists common in X-Forwarded-For
                foreach (explode(',', sanitize_text_field(wp_unslash($_SERVER[$key]))) as $ip_candidate){
                    $ip = trim($ip_candidate); 

                    // Validate IP, excluding private (e.g., 192.168.x.x) and reserved ranges
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false){
                        return $ip;
                    }
                }
            }
        }
        return false; // No valid IP found in checked headers
    }
    */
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
define('BOTTLE_REASON_SESSION_IPS',     'session_ips');
define('BOTTLE_REASON_SESSION_RATE',    'session_rate');
define('BOTTLE_REASON_OVERALL',         'overall_throttle');
define('BOTTLE_REASON_POW_SOLVED',      'PoW_solved');

define('BOTTLE_RESULT_NOTRUN',          0);
define('BOTTLE_RESULT_OK',              1);
define('BOTTLE_RESULT_THROTTLE',        2);
define('BOTTLE_RESULT_BLOCK',           3);
define('BOTTLE_RESULT_EXCLUDE',         4);

define('BOTTLE_RUN_DISABLED',           0);
define('BOTTLE_RUN_SKIP',               1);
define('BOTTLE_RUN_COMPLETE',           2);

class BottleTestResult {
    public string $test;
    public string $type;
    public int $result;
    public int $run_status;
    public string $reason;
	public string $message;
    public string $uri;
    public bool $pow_solved;

	public function __construct() {
        $this->test = '';
        $this->type = '';
        $this->result = BOTTLE_RESULT_OK;
        $this->run_status = BOTTLE_RUN_DISABLED;
        $this->reason = false;
		$this->message = false;
        $this->uri = false;
        $this->pow_solved = false;
	}
}