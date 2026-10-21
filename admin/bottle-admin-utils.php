<?php
defined( 'ABSPATH' ) or die( 'Error' );

define('BOTTLE_MAX_LINES_TO_PROCESS', 100000);

// memory caching method to prevent file from being read again multiple times in succession
class DataSingleton {
    private static $obj = [];
    private final function __construct() {}
    public static function get_instance( $file, $lines ) {
        if ( isset(self::$obj) ) {
            $key = "$file-$lines";
            if ( ! array_key_exists($key, self::$obj) ) {
                self::$obj[$key] = BottleAdminUtils::tail( $file, $lines );
            }
            return self::$obj[$key];
        }
        return false;
    }
}

class BottleAdminUtils {

    public static function read_file( $file, $lines ) {
        //return self::tail( $file, $lines );
        return DataSingleton::get_instance( $file, $lines );
    }

    public static function read_n_lines_from_files( $files, $lines ) {
        $output = [];
        if ( is_array($files) and sizeof($files) > 0 ) {
            foreach ($files as $file) {
                $data = self::read_file( $file, $lines );
                $lines_retrieved = sizeof($data);

                // decrement number of lines remaining to retrieve from other files
                $lines = $lines - $lines_retrieved;
                BottleUtils::debug_log(' read n lines: ' . $file . ' ' . $lines_retrieved . ' remaining: ' . $lines);

                $output = array_merge( $data, $output );

                // stop when we have enough lines (no lines remaining)
                if ( $data and is_array($data) and $lines <= 0 ) {
                    break;
                }
            }
        }
        return $output;
    }

    /**
	 * Slightly modified version of http://www.geekality.net/2011/05/28/php-tail-tackling-large-files/
     * Using this instead of WP_Filesystem_Direct for performance reasons when log file is large.
     * https://stackoverflow.com/questions/15025875/what-is-the-best-way-to-read-last-lines-i-e-tail-from-a-file-using-php
	 * @author Torleif Berger, Lorenzo Stanco
	 * @link http://stackoverflow.com/a/15025877/995958
	 * @license http://creativecommons.org/licenses/by/3.0/
	 */
	public static function tail($filepath, $lines = 1, $adaptive = true) {

        do_action( 'qm/start', 'tail' );

        if ( ! file_exists( $filepath ) ) return false;

		// Open file
		$f = @fopen($filepath, "rb");
		if ($f === false) return false;

		// Sets buffer size, according to the number of lines to retrieve.
		// This gives a performance boost when reading a few lines from the file.
		if (!$adaptive) $buffer = 4096;
		else $buffer = ($lines < 2 ? 64 : ($lines < 10 ? 512 : 4096));

		// Jump to last character
		fseek($f, -1, SEEK_END);

		// Read it and adjust line number if necessary
		// (Otherwise the result would be wrong if file doesn't end with a blank line)
		if (fread($f, 1) != "\n") $lines -= 1;
		
		// Start reading
		$output = '';
		$chunk = '';

		// While we would like more
		while (ftell($f) > 0 && $lines >= 0) {

			// Figure out how far back we should jump
			$seek = min(ftell($f), $buffer);

			// Do the jump (backwards, relative to where we are)
			fseek($f, -$seek, SEEK_CUR);

			// Read a chunk and prepend it to our output
			$output = ($chunk = fread($f, $seek)) . $output;

			// Jump back to where we started reading
			fseek($f, -mb_strlen($chunk, '8bit'), SEEK_CUR);

			// Decrease our line counter
			$lines -= substr_count($chunk, "\n");

		}

		// While we have too many lines
		// (Because of buffer size we might have read too many)
		while ($lines++ < 0) {

			// Find first newline and remove all text before that
			$output = substr($output, strpos($output, "\n") + 1);

		}      

		// Close file and return
		fclose($f);
		$output = trim($output);

        $output_array = explode("\n", $output);
        do_action( 'qm/stop', 'tail' );
        return $output_array;
	}

    /**
     * efficient method to read from a given line in a file
     */
    private static function read_file_from_line($filePath, $startLine = 1, $maxLines = -1) {

        /**
         * @return Generator
         * https://stackoverflow.com/questions/13246597/how-to-read-a-large-file-line-by-line
         */
        $fileData = function( $path ) {
            $file = fopen($path, 'r');

            if (!$file) {
                return;
            }    
            while (($line = fgets($file)) !== false) {
                yield $line;
            }

            fclose($file);
        };

        $count = 1;
        $final = [];
        foreach ($fileData( $filePath ) as $line) {

            if ( $maxLines > -1 and $count > $startLine + $maxLines) {
                break;
            }

            // this breaks us out when we've exceeded a "page"
            if ( $maxLines > 0 and $count >= $startLine + $maxLines ) {
                break;
            }
            
            if  ( 
                    $count >= $startLine and
                    (
                        $maxLines == -1
                        or
                        $count < $startLine + $maxLines
                    )
                )
            {
                $final[] = $line;
            }

            $count++;
            
        }
        return [
            'count' => $count - 1,
            'lines' => $final
        ];

    }

    /**
     * this method is used by the UI to build the metrics tab and chart using plotly
     * 
     * It returns both categories and intervals with stats.
     * 
     * type parameter allows this to filter, such as 'bot' sidecars only.
     */
    public static function get_stats_for_metrics( $type = '' ) {
        $files = self::get_log_files( $type ); // returns [] if none
                
        $categories = [];
        $intervals_array = [];
        $hours = [];

        if ( $files and is_array($files) and sizeof($files) > 0 ) {
            
            asort($files); // not sure if this is necessary, but we do need the dates to be properly sorted

            // cap the chart at 7 days for now
            $max = 7;
            $end = sizeof($files) - 1;
            $start = $end - $max + 1;
            $start = ($start < 0) ? 0 : $start;

            for ( $i = $start; $i <= $end; $i++ ) {
                $file = $files[$i];

                $data_obj = self::get_sidecar_from_log_file( $file );
                $obj = [];
                
                // reprocess data to collapse version numbers
                if ( $data_obj and array_key_exists('intervals', $data_obj) and array_key_exists('categories', $data_obj) ) {
                    $reprocess_obj = [];
                    $reprocess_categories = [];
                    foreach ($data_obj['intervals'] as $date => $intervals) {
                        $reprocess_intervals = [];
                        foreach ($intervals as $interval => $value) {
                            // preserve count and adjusted date
                            if ( $interval === 'count' or $interval === 'adj_date' ) {
                                $reprocess_intervals[$interval] = $value;
                            
                            // collapse all other categories by simplifying version numbers
                            } else {
                                
                                // todo better way to distinguish that 404 isn't a version number
                                $newinterval = $interval;
                                // added \b word boundary to regex to support bots named with numbers such as mj12
                                // Mozilla/5.0 (compatible; MJ12bot/v1.4.8; http://mj12bot.com/)
                                // only run the regex for bot log, not regular throttle log type
                                if ( $type == 'bot' ) {

                                    $friendly = BottleBot::bot_friendly_name($newinterval);
                                    $newinterval = preg_replace('/(?<!\(X|X1)(\d+|(\d?[a-z]?\d+)+)(\b|_|\.)/', '*', $newinterval);
                                    if ( $friendly and $friendly !== $newinterval ) {
                                        // named bot
                                        $pos = strpos($newinterval, '::');
                                        if ($pos) {
                                            $verified = substr($newinterval, $pos);
                                            // instead of using the full user agent as the search key,
                                            // we instead collapse known bots so that we reduce the
                                            // number of rows in the bot metrics heatmap
                                            $newinterval = $friendly . $verified;
                                        }
                                    }
                                }

                                if ( ! array_key_exists($newinterval, $reprocess_intervals)) {
                                    $reprocess_intervals[$newinterval] = 0;
                                }
                                $reprocess_intervals[$newinterval] += $value;
                            
                                if ( ! array_key_exists($newinterval, $reprocess_categories)) {
                                    $reprocess_categories[$newinterval] = 0;
                                }
                                $reprocess_categories[$newinterval] += $value;
                            }
                        }

                        $reprocess_obj[$date] = $reprocess_intervals;
                    }

                    $obj = [
                        'categories'    =>  $reprocess_categories,
                        'intervals'     =>  $reprocess_obj,
                    ];                    
                }

                if ( $obj and array_key_exists('intervals', $obj) ) {
                    $intervals_array = array_merge( $intervals_array, $obj['intervals']);
                }
                if ( $obj and array_key_exists('categories', $obj) ) {
                    foreach( $obj['categories'] as $cat => $count ) {
                        if ( ! array_key_exists($cat, $categories) ) {
                            $categories[$cat] = 0;
                        }
                        $categories[$cat] += $count;
                    }
                }
                unset($data_obj);
            }

            asort($categories);

            $now = new DateTime('now');
            $now_format = $now->format('Y-m-d H') . ':00';

            // remove any future elements so we don't plot a big blank space
            $located = array_search( $now_format, array_keys( $intervals_array ) );
            if ( $located !== false ) {
                $removed = array_splice( $intervals_array, $located + 1 );
            }

            $hours = array_keys( $intervals_array );
        }

        return [
            $categories,
            $intervals_array,
            $hours,
        ];
    }

    // derive the sidecar path from the log file path
    private static function sidecar_path_from_log_path( $file ) {
        preg_match( '/wordpress-bottle-(.*)(\d{8})\.log/', $file, $matches );
        if ( $matches and sizeof($matches) == 3 ) {

            $base = '';
            if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
                $base = BOTTLE_LOGGING_PATH;
            } else {
                $base = BottleUtils::get_settings_path();
            }

            $path = $base . '/wordpress-bottle-' . $matches[1] . $matches[2] . '.php';
            return $path;
        }
        return false;
    }

    // get the sidecar object by unserializing the string
    private static function get_sidecar_from_log_file( $file ) {
        $path = self::sidecar_path_from_log_path( $file );
        if ($path and file_exists($path)) {
            $out = self::read_file_from_line( $path, 2, 1 ); // exclude the php line
            $obj = unserialize(trim($out['lines'][0])); // trim fixes warning in php 8.3
            unset($out);
            return $obj;
        }
        return false;
    }

    // add the php header to block access
    private static function write_sidecar_from_log_file( $file, $unserialized_data ) {
        $path = self::sidecar_path_from_log_path( $file );
        if ($path) {
            $str = '<?php exit(); ?>' . PHP_EOL;
            $str .= serialize( $unserialized_data ) . PHP_EOL;
            @file_put_contents($path, $str, LOCK_EX);

        }
    }

    public static function build_ip_lists() {
        $lists = BottleBot::get_bot_verification_lists();

        $upload_base = BottleUtils::get_settings_path();
        if ( BottleUtils::test_filesystem_direct() ) {
            foreach ($lists as $service => $obj) {
                if ( ! array_key_exists('url', $obj) or ! array_key_exists('type', $obj) ) {
                    continue;
                }
                $response = wp_remote_get( $obj['url'], [ 'timeout' => 3 ] );
                if ( ! is_wp_error($response)) {
                    $code = wp_remote_retrieve_response_code( $response );
                    if ( $code == 200 ) {
                        $body = wp_remote_retrieve_body( $response );

                        if ( $obj['type'] == 'json' ) {
                            $converted = '';
                            $json = json_decode( $body );
                            foreach ( $json->prefixes as $line ) {
                                if (property_exists( $line, 'ipv4Prefix' )) {
                                    // todo validate IP
                                    $converted .= $line->ipv4Prefix . PHP_EOL;
                                }
                            }
                            $body = $converted;

                        // seranking uses data instead of prefex
                        // https://help.seranking.com/hc/en-us/articles/23020353159964-SERankingBacklinksBot-Crawler
                        } else if ( $obj['type'] == 'json-data' ) {
                            $converted = '';
                            $json = json_decode( $body );
                            foreach ( $json->data as $line ) {
                                // todo validate IP
                                $converted .= $line . PHP_EOL;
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
                                        // todo validate IP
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
                                    // todo validate ip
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
                        BottleUtils::debug_log('error retrieving IP log data for ' . $service . ' response code: ' . $code);
                    }
                } else {
                    $error_message = $response->get_error_message();
                    BottleUtils::debug_log('error retrieving IP log data for ' . $service . ' error message: ' . $error_message);
                }
            }
        }
    }

    /**
     * called by the cron to build sidecars progressively
     */
    public static function build_log_sidecar( $file ) {

        $out = null;
        $result = false;
        $obj = self::get_sidecar_from_log_file( $file );

        if ($obj) {
            // if sidecar was loaded, identify where we left off from and process up to max lines (or eof)
            $left_off = $obj['line_number'] + 1;

            $out = self::read_file_from_line( $file, $left_off, BOTTLE_MAX_LINES_TO_PROCESS );
            $lines = $out['lines'];

            // only process when we need to
            if ( sizeof($lines) > 0 ) {
                // start with existing sidecar and pick up where we left off
                $result = self::process_data_for_sidecar( $lines, $obj['categories'], $obj['intervals'] );
                $result['line_number'] = $out['count'];
            }
        } else {
            $out = self::read_file_from_line( $file, 1, BOTTLE_MAX_LINES_TO_PROCESS );
            $lines = $out['lines'];
            $result = self::process_data_for_sidecar( $lines );
            $result['line_number'] = $out['count'];
        }

        if ( $file and $result ) {
            self::write_sidecar_from_log_file( $file, $result );
        }

        unset($obj);
        unset($result);
        unset($out);
    }

    /**
     * processes array of logfile entry lines
     * log file entries are stored in format:
     * throttle: date|IP|reason|path
     * bot: date|IP|User Agent|path|verified
     * 
     * For efficiency, this will explode lines individually.
     */
    private static function process_data_for_sidecar( $data, $categories = [], $intervals_array = [], $increment = 'hour' ) {

        if ( ! is_array($data) or sizeof($data) == 0 ) {
            return false;
        }

        // calculate the overall total categories of throttle reasons logged
        foreach ( $data as $line ) {
            $item = explode('|', $line);
            $cat = $item[2]; // reason in position 3
            if ( array_key_exists($cat, $categories ) ) {
                $categories[$cat] = $categories[$cat] + 1;
            } else {
                $categories[$cat] = 1;
            }
        }
        arsort($categories);

        // pick a date in the log
        $item = explode('|', $data[0]);
        $a_date = new DateTime($item[0]);

        $first_dt = new DateTime( $a_date->format('Y-m-d 00:00') );
        $last_dt = new DateTime( $a_date->format('Y-m-d 23:59') );

        // calculate the intervals - should be a full 24 hours
        $interval = $last_dt->diff($first_dt);

        // group data by the hour
        $interval_count = ($interval->d * 24) + ($interval->h) + 1;
        $interval_format = 'Y-m-d H';
        $interval_start_format = $interval_format . ':00:00';
        $interval_append = ':00';
        // for supporting grouping data by minute - currently unused
        if ( $increment == 'minute' ) {
            $interval_count = ($interval->d * 24 * 60) + ($interval->h * 60) + $interval->i;
            $interval_format = 'Y-m-d H:i';
            $interval_start_format = $interval_format . ':00';
            $interval_append = '';
        }
                
        $starting_point = new DateTime( $first_dt->format($interval_start_format));

        // calculate and initialize all of the intervals, unless they already exist from the sidecar
        for ( $i = 1; $i <= $interval_count + 1; $i++ ) {

            // key off of the date in format Y-m-d H:00
            $key = $starting_point->format($interval_format) . $interval_append;

            // initialize if it doesn't exist
            if ( ! array_key_exists($key, $intervals_array) ) {
                $intervals_array[$key] = ['count' => 0];

                foreach ($categories as $cat => $qty) {
                    $intervals_array[$key][$cat] = 0;
                }

                $adj_date = clone $starting_point;
                $adj_date->setTimezone(wp_timezone());
                
                $adj_date_strip = DateTime::createFromFormat($interval_format, $adj_date->format($interval_format));
                $intervals_array[$key]['adj_date'] = $adj_date_strip->format($interval_format . $interval_append);
            }

            if ($increment == 'hour') {
                $starting_point->modify('+1 hour');
            } elseif ( $increment == 'minute' ) {
                $starting_point->modify('+1 minute');
            }
        }

        // process all of the log items
        foreach ( $data as $line ) {
            $item = explode('|', $line);
            $date = DateTime::createFromFormat('Y-m-d H:i:s', $item[0]);
            // if the date is not valid, the line is malformed.
            if ( $date ) {
                $key = $date->format($interval_format) . $interval_append;
                $category = $item[2]; // reason in position 3

                if (!isset($intervals_array[$key][$category])) {
                    $intervals_array[$key][$category] = 0; // initialize missing element
                }
                $intervals_array[$key][$category]++; // increment the category count

                if (!isset($intervals_array[$key]['count'])) {
                    $intervals_array[$key]['count'] = 0;
                }
                $intervals_array[$key]['count']++; // increment the total
            }
        }

        return [
            'categories' => $categories,
            'intervals' => $intervals_array,
        ];

    }

    public static function log_to_array($data) {
        $output = [];
        if ($data and is_array($data)) {
            foreach ( $data as $line ) {
                if ($line) {
                    $items = explode('|', $line);
                    array_push( $output, $items );
                }
            }
        }
        return $output;
    }

    /**
     * Identify the log files
     * 
     * Note: doesn't filter based on type
     */
    public static function get_log_files( $type = '' ) {
        if ( defined('BOTTLE_LOGGING_ENABLED') and BOTTLE_LOGGING_ENABLED ) {
            $files_array = [];
            $base = '';
            if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
                $base = BOTTLE_LOGGING_PATH;
            } else {
                $base = BottleUtils::get_settings_path();
            }
            $files = glob( $base . '/wordpress-bottle-*.log' );
            foreach ( $files as $file ) {
                $filename = basename( $file );
                preg_match( '/wordpress-bottle-([A-Za-z]*)-?(\d{8})\.log/', $filename, $matches );
                if ( $matches and sizeof( $matches ) == 3 ) {
                    if ( $type === $matches[1] ) {
                        array_push( $files_array, $file);
                    }
                }
            }
            return $files_array;
        }
        return [];
    }

    // https://stackoverflow.com/questions/6589693/using-pre-tag-to-display-data-in-columns#6589806
    public static function format_for_pre($data) {
        $output = [];
        if ($data and is_array($data)) {
            foreach ( $data as $line ) {
                if ($line) {
                    $items = explode('|', $line);
                    $newline = false;
                    // support various log formats
                    switch( sizeof($items) ) {
                        case 5:
                            $newline = sprintf("%-20s\t%-20s\t%-20s\t%-100s", $items[0], $items[1], $items[2], $items[3]);
                            break;
                        case 4:
                            // ip|reason|path|date
                            $newline = sprintf("%-20s\t%-20s\t%-20s\t%-100s", $items[0], $items[1], $items[2], $items[3]);
                            break;
                        case 3:
                            // ip|reason|date
                            $newline = sprintf("%-20s\t%-20s\t%-25s", $items[0], $items[1], $items[2]);
                            break;
                        case 2:
                            // ip|reason
                            $newline = sprintf("%-20s\t%-20s", $items[0], $items[1]);
                            break;
                        default:
                            $newline = implode("\t",$items);
                    }
                    if ($newline) {
                        array_push( $output, $newline );
                    }
                }
            }
        }
        return $output;
    }

    private static function format_action_cell($action) {
        switch (strtolower($action)) {
            case 'pass':
                return '<span style="color: green;"><span class="dashicons dashicons-yes"></span> ' . esc_html__('Pass', 'bottle') . '</span>';
                break;
            case 'pow_solved':
                return '<span style="color: blue;"><span class="dashicons dashicons-calculator"></span> ' . esc_html__('PoW Exclude', 'bottle') . '</span>';
                break;
            case 'verified':
                return '<span style="color: blue;"><span class="dashicons dashicons-yes-alt"></span> ' . esc_html__('Bot Verified', 'bottle') . '</span>';
                break;
            case 'unverified':
                return '<span style="color: darkorange;"><span class="dashicons dashicons-no-alt"></span> ' . esc_html__('Bot Not Verified', 'bottle') . '</span>';
                break;
            case 'exclude':
                return '<span style="color: blue;"><span class="dashicons dashicons-minus"></span> ' . esc_html__('Exclude', 'bottle') . '</span>';
                break;
            case 'throttle':
                return '<span style="color: darkorange;"><span class="dashicons dashicons-filter"></span> ' . esc_html__('Throttle', 'bottle') . '</span>';
                break;
            case 'block':
                return '<span style="color: red;"><span class="dashicons dashicons-no"></span> ' . esc_html__('Block', 'bottle') . '</span>';
                break;
            default:
                return $action;
        }
    }

    public static function format_for_reason($data) {

        // concern is that the reason is not enough; need to understand if we decided to throttle or block

        switch ($data) {
            case BOTTLE_REASON_HTTP_404s:
                return '<span style="color: red;">' . esc_html__('Block', 'bottle') . ': ' . esc_html__('Request 404s', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_HTTP_RATE:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('IP Request Rate', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_HTTP_BOT_RATE:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('Bot Rate', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_SESSION_IPS:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('Session IPs', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_SESSION_RATE:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('Session Rate', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_OVERALL:
                return '<span style="color: red;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('Session Overall', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_POW_SOLVED:
                return '<span style="color: blue;">' . esc_html__('PoW', 'bottle') . ': ' . esc_html__('Solved', 'bottle') . '</span>';
                break;
            default:
                return $data;
        }
    }

    private static function format_test_name($test_name) {
        switch ($test_name) {
            case 'IP':
                return esc_html__('IP', 'bottle');
                break;
            case 'URL':
                return esc_html__('URL', 'bottle');
                break;
            case 'Authenticated':
                return esc_html__('Authenticated', 'bottle');
                break;
            case 'Per IP':
                return esc_html__('Per IP', 'bottle');
                break;
            case 'Request Rate':
                return esc_html__('Request Rate', 'bottle');
                break;
            case 'Overall':
                return esc_html__('Overall', 'bottle');
                break;
            case 'Rate Per IP':
                return esc_html__('Rate Per IP', 'bottle');
                break;
            case 'Static 404':
                return esc_html__('Static 404', 'bottle');
                break;
            default:
                return $test_name;
        }
    }

    public static function format_test_result($result_string) {
        switch ($result_string) {
            case 'disabled':
                return esc_html__('disabled', 'bottle');
                break;
            case 'skipped':
                return esc_html__('skipped', 'bottle');
                break;
            case 'throttle':
                return esc_html__('throttle', 'bottle');
                break;
            case 'block':
                return esc_html__('block', 'bottle');
                break;
            case 'exclude':
                return esc_html__('exclude', 'bottle');
                break;
            case 'pass':
                return esc_html__('pass', 'bottle');
                break;
            default:
                return $result_string;
        }
    }

    private static function format_cell($data) {
        $items = explode(';', $data);
        $newstr = '';
        foreach ($items as $item) {
            $steps = explode(':', $item);
            if (sizeof($steps) > 1) {
                $concat = self::format_test_name($steps[0]) . ': ' . self::format_test_result($steps[1]);
                switch (strtolower($steps[1])) {
                    case 'pass':
                        $newstr .= '<span style="color: green;">' . $concat . '</span><br />';
                        break;
                    case 'exclude':
                    case 'solved':
                    case 'verified':
                        $newstr .= '<span style="color: blue;">' . $concat . '</span><br />';
                        break;                        
                    case 'skipped':
                    case 'disabled':
                        $newstr .= '<span style="color: grey;">' . $concat . '</span><br />';
                        break;
                    case 'requested':
                    case 'throttle':
                    case 'unverified':
                        $newstr .= '<span style="color: darkorange;">' . $concat . '</span><br />';
                        break;
                    case 'block':
                        $newstr .= '<span style="color: red;">' . $concat . '</span><br />';
                        break;
                    default:
                        $newstr .= $concat . '<br />';
                }
            }
        }

        return '<div style="white-space: nowrap;">' . $newstr . '</div>';
    }

    // https://web-performance.ch/web/php-gethostbyaddrip-too-slow/
    // php's gethostbyaddr() can be too slow, so we do a reverse DNS lookup using dns_get_record() instead
    // added some object caching support as well
    public static function get_host_reverse_loopup_and_cache($ip, $retries = 3) {
        $hostnames = []; // Initialize the variable at the start of the function

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            // IPv4 Reverse Lookup
            $reverseIp = implode('.', array_reverse(explode('.', $ip))) . '.in-addr.arpa';
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // IPv6 Reverse Lookup
            $uncompressed = implode('', unpack('H*hex', inet_pton($ip)));
            $reverseIp = '';
            $strlen = strlen($uncompressed); // perf opt
            for ($i = $strlen - 1; $i >= 0; $i--) {
                $reverseIp .= $uncompressed[$i] . '.';
            }
            $reverseIp .= 'ip6.arpa';
        } else {
            return false; // Not a valid IP address
        }

        $records = false;
        $cache_key = false;

        if (wp_using_ext_object_cache()) {
            // Check if the result is already cached
            $cache_key = 'bottle_reverse_dns_' . md5($reverseIp);
            $cached_result = wp_cache_get($cache_key, BOTTLE_PREFIX);
            if ($cached_result !== false) {
                BottleUtils::debug_log('Using cached reverse DNS result for ' . $ip . ': ' . implode(', ', array_column($cached_result, 'target')));
                $records = $cached_result; // Use cached result for further processing
            }
        }

        $attempt = 0;
        while ($attempt < $retries) {
            try {

                if (!$records) {
                    BottleUtils::debug_log('Performing reverse DNS lookup for ' . $ip . ': ' . $reverseIp);
                    $records = @dns_get_record($reverseIp, DNS_PTR);
                    if (wp_using_ext_object_cache() && $cache_key && $records) {
                        wp_cache_set($cache_key, $records, BOTTLE_PREFIX, MINUTE_IN_SECONDS * 5);
                    }
                }

                if ($records) {
                    foreach ($records as $record) {
                        if (isset($record['target'])) {
                            $hostnames[] = $record['target'];
                        }
                    }
                }
                return (!empty($hostnames)) ? $hostnames : false;
            } catch (Exception $e) {
                // Increment the attempt counter and retry if the limit is not reached
                $attempt++;
                if ($attempt >= $retries) {
                    return false; // Return false if all retries are exhausted
                }
            }
        }
    }

    // todo pass in a "format" or table type parameter so we can switch on that instead of this
    // hack with the number of split items.
    public static function format_for_table($data) {

        $start = microtime(true);

        $output = [];
        if ($data and is_array($data)) {
            foreach ( $data as $line ) {
                if ($line) {
                    $newitem = false;
                    $items = explode('|', $line);
                    switch( sizeof($items) ) {

                        // new version of reqeusts tab format as of 0.2.8
                        case 9:
                            $dt = new DateTime( $items[0] );
                            $dt->setTimezone( wp_timezone() );
                            $fqdn = '';
                            
                            // don't do lookup unless ajax due to possible initial load performance hit
                            if (wp_doing_ajax()) {
                                // don't perform host lookup if we got multiple IPs back
                                if (strpos($items[1], ',') === false) {
                                    $reverse_lookup = self::get_host_reverse_loopup_and_cache($items[1]);
                                    if ($reverse_lookup) {
                                        $fqdn = implode(', ', $reverse_lookup);
                                    }
                                }
                            }
                            
                            $agent = BottleBot::bot_friendly_name($items[4]);
                            
                            $bot_image = false;
                            // hack to determine if we found a bot identify or not, since bot_friendly_name returns the original user agent string if no match
                            if ( $agent != $items[4] ) {
                                $bot_image = '<img src="' . plugin_dir_url( __FILE__ ) . 'images/bot.png' . '" width="16" height="16" style="padding-right: 5px;">';                                
                            }                            

                            $agent = self::truncate_string_left( $agent, 20 );
                            if ( str_contains( $agent, 'Generic') ) {
                                $agent = 'Generic';
                            }
                            
                            // truncate for tooltip
                            $host = $fqdn;
                            $host = self::truncate_string_right( $host, 25 );                            

                            $newitem = [
                                'time'      => '<nobr>' . $dt->format("Y-m-d") . '</nobr> <nobr>' . $dt->format("H:i:s") . '</nobr>',
                                'req_ip'    => $items[1] . '<br />' . '<span style="white-space: nowrap;" title="' . $fqdn . '">' . $host . '</span>',
                                'agent'     => '<span title="' . $items[4] . '">' . $bot_image . $agent . '</span>',
                                'action'    => self::format_action_cell($items[2]),
                                'path'      => $items[3],
                                'exclude'   => self::format_cell($items[5]),
                                'session'   => self::format_cell($items[6]),
                                'request'   => self::format_cell($items[7]),
                                'pow'       => self::format_cell($items[8]),
                            ];
                            break;
                        
                        // temporarily preserving old format used for the requests tab; remove this
                        case 8:
                            $dt = new DateTime( $items[0] );
                            $dt->setTimezone( wp_timezone() );
                            $newitem = [
                                'time'      => '<span style="white-space: nowrap;">' . $dt->format("Y-m-d H:i:s") . '</span>',
                                'req_ip'    => $items[1],
                                'action'    => self::format_action_cell($items[2]),
                                'path'      => $items[3],
                                'exclude'   => self::format_cell($items[4]),
                                'session'   => self::format_cell($items[5]),
                                'request'   => self::format_cell($items[6]),
                                'pow'       => self::format_cell($items[7]),
                            ];
                            break;
                        
                        // old throttle log format
                        case 4:
                            $dt = new DateTime( $items[0] );
                            $dt->setTimezone( wp_timezone() );
                            $newitem = [
                                'time'      => '<span style="white-space: nowrap;">' . $dt->format("Y-m-d H:i:s") . '</span>',
                                'ip'        => $items[1],
                                'action'    => self::format_for_reason($items[2]),
                                'path'      => $items[3],
                            ];
                            break;

                        // new throttle log format
                        case 7:
                            $dt = new DateTime( $items[0] );
                            $dt->setTimezone( wp_timezone() );
                            $botstr = '';
                            if ($items[5]) {
                                $botstr = (($items[5] === 'bot') ? 'Bot' : '');
                            }
                            $ua = $items[4];
                            $verified = $items[6];
                            $friendly = BottleBot::bot_friendly_name($ua);
                            if ( $friendly == $ua ) {
                                $friendly = '';
                            } else if ( str_contains( $friendly, 'Generic') ) {
                                $friendly = ' (Generic)';
                            } else {
                                if ( $verified == 'verified' ) {
                                    $friendly = ' (' . $friendly . (($verified) ? ' - <span style="color: blue">' . esc_html__('Verified', 'bottle') . '</span>' : '') . ')';
                                } else {
                                    $friendly = ' (' . $friendly . (($verified) ? ' - <span style="color: darkorange">' . esc_html__('Not Verified', 'bottle') . '</span>' : '') . ')';
                                }
                            }

                            $items[4] = htmlspecialchars($items[4]); // strip double quotes

                            $newitem = [
                                'time'      => '<span style="white-space: nowrap;">' . $dt->format("Y-m-d H:i:s") . '</span>',
                                'ip'        => "<span class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('log', 'ip', '{$items[1]}');\">{$items[1]}</span>",
                                'ua'        => "<span title=\"{$items[4]}\" class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('log', 'ua', '{$items[4]}');\">{$ua}</span>",
                                'bot'       => $botstr . $friendly,
                                'action'    => "<span class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('log', 'action', '{$items[2]}');\">" . self::format_for_reason($items[2]) . "</span>",
                                'path'      => "<span class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('log', 'path', '{$items[3]}');\">{$items[3]}</span>",
                            ];
                            break;

                    }
                    if ($newitem) {
                        array_push( $output, $newitem );
                    }
                }
            }
        }
        BottleUtils::debug_log( 'Format table data elapsed: ' . floor(floatval(microtime(true) - $start) * 1000) . ' ms ' );
        return $output;
    }

    public static function truncate_string_right( $string, $max ) {
        $len = strlen($string);
        if ( $len > $max ) {
            $string = '...' . substr($string, $len - $max);
        }
        return $string;
    }

    public static function truncate_string_left( $string, $max ) {
        $len = strlen($string);
        if ( $len > $max ) {
            $string = substr($string, 0, $max) . '...';
        }
        return $string;
    }
}