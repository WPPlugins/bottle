<?php
defined( 'ABSPATH' ) or die( 'Error' );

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