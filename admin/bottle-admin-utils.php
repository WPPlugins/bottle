<?php
defined( 'ABSPATH' ) or die( 'Error' );

define('BOTTLE_MAX_LINES_TO_PROCESS', 100000);

class BottleAdminUtils {

    public static function read_file( $file, $lines ) {
        return self::tail( $file, $lines );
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

        $count = 0;
        $final = [];
        foreach ($fileData( $filePath ) as $line) {
            $count++;    
            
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

            if ( $maxLines > 0 and $count >= $startLine + $maxLines ) {
                break;
            }
            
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
     * todo: revise this to get all sidecars
     */
    public static function get_stats_for_metrics() {
        $files = self::get_log_files();
                
        $categories = [];
        $intervals_array = [];

        if ( $files ) {
            
            asort($files); // not sure if this is necessary, but we do need the dates to be properly sorted

            // cap the chart at 7 days for now
            $max = 7;
            $end = sizeof($files) - 1;
            $start = $end - $max + 1;
            $start = ($start < 0) ? 0 : $start;

            for ( $i = $start; $i <= $end; $i++ ) {
                $file = $files[$i];
                $obj = self::get_sidecar_from_log_file( $file );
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
            }
        }

        return [
            $categories,
            $intervals_array,
        ];
    }

    // derive the sidecar path from the log file path
    private static function sidecar_path_from_log_path( $file ) {
        preg_match( '/wordpress-bottle-(\d{8})\.log/', $file, $matches );
        if ( $matches and sizeof($matches) == 2 ) {

            $base = '';
            if ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) {
                $base = BOTTLE_LOGGING_PATH;
            } else {
                $base = BottleUtils::get_settings_path();
            }

            $path = $base . '/wordpress-bottle-' . $matches[1] . '.php';
            return $path;
        }
        return false;
    }

    // get the sidecar object by unserializing the string
    private static function get_sidecar_from_log_file( $file ) {
        $path = self::sidecar_path_from_log_path( $file );
        if ($path and file_exists($path)) {
            $out = self::read_file_from_line( $path, 2, 1 ); // exclude the php line
            $obj = unserialize($out['lines'][0]);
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

    /**
     * called by the cron to build sidecars progressively
     */
    public static function build_log_sidecar( $file ) {

        $result = false;
        $obj = self::get_sidecar_from_log_file( $file );

        if ($obj) {
            // if sidecar was loaded, identify where we left off from and process up to max lines (or eof)
            $left_off = $obj['line_number'] + 1;

            $out = self::read_file_from_line( $file, $left_off, BOTTLE_MAX_LINES_TO_PROCESS );
            $lines = $out['lines'];

            // start with existing sidecar and pick up where we left off
            $result = self::process_data_for_sidecar( $lines, $obj['categories'], $obj['intervals'] );
            $result['line_number'] = $out['count'];
        } else {
            $out = self::read_file_from_line( $file, 1, BOTTLE_MAX_LINES_TO_PROCESS );
            $lines = $out['lines'];
            $result = self::process_data_for_sidecar( $lines );
            $result['line_number'] = $out['count'];
        }

        if ( $file and $result ) {
            self::write_sidecar_from_log_file( $file, $result );
        }
    }

    /**
     * processes array of logfile entry lines
     * log file entries are stored in format:
     * date|IP|reason|path
     * For efficiency, this will explode lines individually.
     */
    private static function process_data_for_sidecar( $data, $categories = [], $intervals_array = [], $increment = 'hour' ) {

        if ( ! is_array($data) and sizeof($data) > 0 ) {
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
     * identify the log files
     */
    public static function get_log_files() {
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
                preg_match( '/wordpress-bottle-(\d{8})\.log/', $filename, $matches );
                if ( $matches and sizeof( $matches ) == 2 ) {
                    array_push( $files_array, $file);
                }
            }
            return $files_array;
        }
        return false;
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
                return '<span style="color: green;"><span class="dashicons dashicons-saved"></span> ' . esc_html__('Pass', 'bottle') . '</span>';
                break;
            case 'pow_solved':
                return '<span style="color: blue;"><span class="dashicons dashicons-calculator"></span> ' . esc_html__('PoW Exclude', 'bottle') . '</span>';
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

    private static function format_for_reason($data) {

        switch ($data) {
            case BOTTLE_REASON_HTTP_404s:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('Request 404s', 'bottle') . '</span>';
                break;
            case BOTTLE_REASON_HTTP_RATE:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . esc_html__('IP Request Rate', 'bottle') . '</span>';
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
            case 'disabled';
                return esc_html__('disabled', 'bottle');
                break;
            case 'skipped';
                return esc_html__('skipped', 'bottle');
                break;
            case 'throttle';
                return esc_html__('throttle', 'bottle');
                break;
            case 'block';
                return esc_html__('block', 'bottle');
                break;
            case 'exclude';
                return esc_html__('exclude', 'bottle');
                break;
            case 'pass';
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

    // todo pass in a "format" or table type parameter so we can switch on that instead of this
    // hack with the number of split items.
    public static function format_for_table($data) {
        $output = [];
        if ($data and is_array($data)) {
            foreach ( $data as $line ) {
                if ($line) {
                    $newitem = false;
                    $items = explode('|', $line);
                    switch( sizeof($items) ) {
                        case 8:
                            $dt = new DateTime( $items[0] );
                            $dt->setTimezone( wp_timezone() );
                            $newitem = [
                                'time'      => '<span style="white-space: nowrap;">' . $dt->format("Y-m-d H:i:s") . '</span>',
                                'ip'        => $items[1],
                                'action'    => self::format_action_cell($items[2]),
                                'path'      => $items[3],
                                'exclude'   => self::format_cell($items[4]),
                                'session'   => self::format_cell($items[5]),
                                'request'   => self::format_cell($items[6]),
                                'pow'       => self::format_cell($items[7]),
                            ];
                            break;
                        case 5:
                            $newitem = [
                                'time'      => $items[0],
                                'ip'        => $items[1],
                                'action'    => $items[2],
                                'path'      => $items[3],
                                'steps'     => '<div style="white-space: nowrap;">' . preg_replace('/;/', '<br>', $items[4]) . '</div>',
                            ];
                            break;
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

                    }
                    if ($newitem) {
                        array_push( $output, $newitem );
                    }
                }
            }
        }
        return $output;
    }
}