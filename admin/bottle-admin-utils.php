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

	/**
	 * Replaced with * in bot user agents so one bot is one metrics row across versions.
	 *
	 *   (?<![A-Za-z0-9])   not preceded by a letter or digit, so numbers inside words are
	 *                      left alone (Win64, x64, X11, MJ12bot, urllib3)
	 *   (?<!\d_)           not preceded by digit + underscore, so the 64 in x86_64 is left alone
	 *                      (version_1.4 still matches)
	 *   (?:
	 *     [A-Za-z0-9]*\d{5,}[A-Za-z0-9]*
	 *                      either: a whole token with five or more digits in a row, i.e. an ID
	 *                      (BHq03412867n14z, 20100101)
	 *   |
	 *     (?:(?i:v|alpha|beta|rc|dev|pre)[.-]?\K)?
	 *                      or: an optional version prefix, kept in the output by \K
	 *                      (v1.4.8 => v*.*.*, 7.2-beta3 => *.*-beta*)
	 *     \d+(?:_\d+)*     a number; underscore-joined numbers count as one (10_15_7 => *)
	 *     (?:[A-Za-z]+\d+)* further letter+digit runs, for hex-like versions
	 *                      (l9scan 33a3a3132..., 15E148)
	 *     [a-z]?           an optional trailing lowercase letter (2.0a); uppercase is not
	 *                      matched, so Nexus 5X is left alone
	 *   )
	 *   (?![A-Za-z0-9])    not followed by a letter or digit
	 *
	 * Samples to try changes against are in test-cases/test.php.
	 */
	const VERSION_REGEX = '/(?<![A-Za-z0-9])(?<!\d_)(?:[A-Za-z0-9]*\d{5,}[A-Za-z0-9]*|(?:(?i:v|alpha|beta|rc|dev|pre)[.-]?\K)?\d+(?:_\d+)*(?:[A-Za-z]+\d+)*[a-z]?)(?![A-Za-z0-9])/';

    /**
     * Build a clickable filter link. Log values are attacker-controlled (user agent, path, etc.),
     * so they are passed via escaped data-* attributes and handled by a delegated click handler
     * in bottle-ajax.js rather than being interpolated into an inline onClick handler.
     *
     * @param string $label_html already-escaped HTML for the link body
     */
    public static function filter_link( $tab, $type, $value, $label_html, $title = null ) {
        return sprintf(
            // role/tabindex: reachable and usable from the keyboard like a button (see bottle-ajax.js)
            '<span class="bottle-filter-link" role="button" tabindex="0" data-tab="%s" data-type="%s" data-filter="%s"%s>%s</span>',
            esc_attr( $tab ),
            esc_attr( $type ),
            esc_attr( $value ),
            ( $title !== null ) ? ' title="' . esc_attr( $title ) . '"' : '',
            $label_html
        );
    }

    /**
     * Bot categories for the admin: key => [ short label for the tag, label for the filter ].
     * Keys and their order come from BottleBot's $bot_groups.
     */
    public static function bot_category_labels() : array {
        $labels = [
            'ai'        => [ __('AI', 'bottle'),        __('AI crawlers and assistants', 'bottle') ],
            'search'    => [ __('Search', 'bottle'),    __('Search engines', 'bottle') ],
            'preview'   => [ __('Preview', 'bottle'),   __('Link previews', 'bottle') ],
            'seo'       => [ __('SEO', 'bottle'),       __('SEO and marketing', 'bottle') ],
            'security'  => [ __('Scanner', 'bottle'),   __('Security scanners', 'bottle') ],
            'malicious' => [ __('Malicious', 'bottle'), __('Malicious tools', 'bottle') ],
            'tool'      => [ __('Tool', 'bottle'),      __('HTTP tools and libraries', 'bottle') ],
            'service'   => [ __('Service', 'bottle'),   __('Services', 'bottle') ],
            'other'     => [ __('Other', 'bottle'),     __('Other bots', 'bottle') ],
            'generic'   => [ __('Bot', 'bottle'),       __('Unclassified bots', 'bottle') ],
        ];
        $ordered = [];
        foreach ( BottleBot::bot_category_keys() as $key ) {
            $ordered[ $key ] = $labels[ $key ] ?? [ $key, $key ];
        }
        return $ordered;
    }

    // 16x16 line icons for the category tags; inline so they need no extra requests and take the
    // tag's text colour (currentColor)
    private static function bot_category_icon( $key ) {
        $paths = [
            'ai'        => '<path d="M8 1.8l1.6 4.6L14.2 8l-4.6 1.6L8 14.2 6.4 9.6 1.8 8l4.6-1.6z" fill="currentColor" stroke="none"/>',
            'search'    => '<circle cx="7" cy="7" r="4.3"/><path d="M10.2 10.2l3.6 3.6"/>',
            'preview'   => '<path d="M3 3h10a1 1 0 0 1 1 1v6.5a1 1 0 0 1-1 1H7.5L4.5 14v-2.5H3a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1z"/>',
            'seo'       => '<path d="M3 13.5V9.5M8 13.5V5.5M13 13.5V2.5"/>',
            'security'  => '<circle cx="8" cy="8" r="5.8"/><circle cx="8" cy="8" r="2.3"/>',
            'malicious' => '<path d="M8 2.2l6.2 11.3H1.8z"/><path d="M8 6.6v3.2M8 11.8v.1"/>',
            'tool'      => '<path d="M2.8 4l4 4-4 4M8.5 12.5h4.7"/>',
            'service'   => '<circle cx="8" cy="8" r="2.3"/><path d="M8 1.8v2M8 12.2v2M1.8 8h2M12.2 8h2M3.6 3.6L5 5M11 11l1.4 1.4M3.6 12.4L5 11M11 5l1.4-1.4"/>',
            'other'     => '<circle cx="3.5" cy="8" r="1.3" fill="currentColor" stroke="none"/><circle cx="8" cy="8" r="1.3" fill="currentColor" stroke="none"/><circle cx="12.5" cy="8" r="1.3" fill="currentColor" stroke="none"/>',
            'generic'   => '<rect x="3" y="5.5" width="10" height="8" rx="2.2"/><path d="M8 5.5V2.6"/><circle cx="6" cy="9.5" r=".9" fill="currentColor" stroke="none"/><circle cx="10" cy="9.5" r=".9" fill="currentColor" stroke="none"/>',
        ];
        return '<svg class="bottle-bot-tag__icon" viewBox="0 0 16 16" width="12" height="12" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">'
            . ( $paths[ $key ] ?? $paths['generic'] ) . '</svg>';
    }

    /**
     * The category tag without its label, as an image (svg data uri): the icon on the tag's tinted
     * pill, in the colours of .bottle-bot-tag. For the heatmap row labels, which plotly draws as svg
     * text and so can't hold the html tag. 28x20: a 24px pill and a 4px gap to its right.
     * '' for an unknown key.
     */
    public static function category_icon_uri( $key ) : string {
        if ( $key === '' or ! in_array( $key, BottleBot::bot_category_keys(), true ) ) {
            return '';
        }
        // background, icon: keep in step with .bottle-bot-tag and its --low/--caution/--high variants
        $colors = [
            'low'     => [ '#e8f4ee', '#1f7a4d' ],
            'caution' => [ '#fdf3e2', '#a15c07' ],
            'high'    => [ '#fdecea', '#b42318' ],
            'neutral' => [ '#eef1f4', '#3c4655' ],
        ];
        [ $bg, $fg ] = $colors[ self::bot_category_concern( $key ) ] ?? $colors['neutral'];
        // a stand-alone image has no "currentColor" to inherit, so the colour is written in
        $icon = str_replace(
            [ 'currentColor', 'class="bottle-bot-tag__icon" ', 'width="12" height="12"' ],
            [ $fg, '', 'x="5" y="3" width="14" height="14"' ],
            self::bot_category_icon( $key )
        );
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 28 20" width="28" height="20" preserveAspectRatio="xMaxYMid meet">'
            . '<rect width="24" height="20" rx="10" fill="' . $bg . '"/>' . $icon . '</svg>';
        return 'data:image/svg+xml;base64,' . base64_encode( $svg );
    }

    /**
     * How worrying a category is, which sets the tag's colour:
     *   low (green):     search engines, link previews, known services
     *   neutral (grey):  AI crawlers, SEO and marketing, other known bots
     *   caution (amber): unclassified bots, HTTP tools and libraries, security scanners
     *   high (red):      malicious tools
     */
    public static function bot_category_concern( $key ) : string {
        switch ( $key ) {
            case 'search':
            case 'preview':
            case 'service':
                return 'low';
            case 'generic':
            case 'tool':
            case 'security':
                return 'caution';
            case 'malicious':
                return 'high';
            default:
                return 'neutral';
        }
    }

    /**
     * The category tag shown in the Bot column: icon + short label, coloured by concern, with
     * the full category name as its tooltip. Clicking it filters the table by that category. '' when the user agent matches no bot token.
     * Only fixed markup and escaped labels, never the user agent itself.
     */
    public static function bot_tag( $ua, $clickable = true ) {
        return self::category_tag( BottleBot::bot_category( $ua ), $clickable );
    }

    /**
     * The tag for a bot type key (see BottleBot::bot_category_keys), or '' for an unknown key.
     * $clickable false gives a plain tag (no popup, no hover ring, not focusable): for the
     * Requests tab, whose rows mostly aren't in the throttle log the popup shows.
     */
    public static function category_tag( $key, $clickable = true ) {
        if ( $key === '' or ! in_array( $key, BottleBot::bot_category_keys(), true ) ) {
            return '';
        }
        $labels = self::bot_category_labels();
        [ $short, $long ] = $labels[ $key ] ?? [ $key, $key ];
        if ( ! $clickable ) {
            return sprintf(
                '<span class="bottle-bot-tag bottle-bot-tag--%s bottle-bot-tag--%s" title="%s">%s<span>%s</span></span>',
                esc_attr( $key ),
                esc_attr( self::bot_category_concern( $key ) ),
                esc_attr( $long ),
                self::bot_category_icon( $key ),
                esc_html( $short )
            );
        }
        return sprintf(
            // clickable (bottle-ajax.js): in a table it opens the popup with the log entries of this
            // bot type; in the popup it closes it and sets the bot type filter on the open tab's
            // table (see bottle_apply_popup_filter). data-label is the popup's title
            '<span class="bottle-bot-tag bottle-bot-tag--%s bottle-bot-tag--%s bottle-popup-filter" role="button" tabindex="0" data-filter-key="category" data-filter-value="%s" data-label="%s" title="%s">%s<span>%s</span></span>',
            esc_attr( $key ),
            esc_attr( self::bot_category_concern( $key ) ),
            esc_attr( $key ),
            esc_attr( $long ),
            esc_attr( $long ),
            self::bot_category_icon( $key ),
            esc_html( $short )
        );
    }

    /**
     * The Bot column cell: category tag, then the bot's name and whether its IP was verified.
     * $verified: 'verified', 'unverified', or '' when the bot can't be verified by IP.
     * The name is left out when it's just the generic match (the tag already says "Bot").
     * $with_tag false leaves the tag out (the filter popup shows it in a column of its own).
     * $clickable false makes the tag plain (see category_tag). Returns escaped html.
     */
    public static function bot_cell( $ua, $verified = '', $with_tag = true, $clickable = true ) {
        $name = BottleBot::bot_friendly_name( $ua );
        if ( $name === $ua or str_contains( (string) $name, 'Generic' ) ) {
            $name = '';
        }
        $tag = self::bot_tag( $ua, $clickable );
        $html = $with_tag ? $tag : '';
        if ( $name !== '' ) {
            $html .= '<span class="bottle-bot-name">' . esc_html( $name ) . '</span>';
        } elseif ( $tag === '' ) {
            // only when there's no pill anywhere to say it's a bot
            $html .= esc_html__( 'Bot', 'bottle' );
        }
        if ( $name !== '' and $verified === 'verified' ) {
            $html .= ' <span class="bottle-bot-verified is-verified">' . esc_html__( 'Verified', 'bottle' ) . '</span>';
        } elseif ( $name !== '' and $verified !== '' ) {
            $html .= ' <span class="bottle-bot-verified is-unverified">' . esc_html__( 'Not Verified', 'bottle' ) . '</span>';
        }
        return $html;
    }

    // the log's verified field ('verified', 'unverified' or '') as bot_cell() expects it
    public static function verified_state( $field ) {
        $field = (string) $field;
        return $field === 'verified' ? 'verified' : ( $field !== '' ? 'unverified' : '' );
    }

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

        do_action( 'qm/start', 'tail' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's own hook name

        if ( ! file_exists( $filepath ) ) return false;

		// Open file
		$f = @fopen($filepath, "rb"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
		if ($f === false) return false;

		// Sets buffer size, according to the number of lines to retrieve.
		// This gives a performance boost when reading a few lines from the file.
		if (!$adaptive) $buffer = 4096;
		else $buffer = ($lines < 2 ? 64 : ($lines < 10 ? 512 : 4096));

		// Jump to last character
		fseek($f, -1, SEEK_END);

		// Read it and adjust line number if necessary
		// (Otherwise the result would be wrong if file doesn't end with a blank line)
		if (fread($f, 1) != "\n") $lines -= 1; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
		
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
			$output = ($chunk = fread($f, $seek)) . $output; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- logs are locked, seeked and streamed, which WP_Filesystem cannot do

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
		fclose($f); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
		$output = trim($output);

        $output_array = explode("\n", $output);
        do_action( 'qm/stop', 'tail' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's own hook name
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
            $file = fopen($path, 'r'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- logs are locked, seeked and streamed, which WP_Filesystem cannot do

            if (!$file) {
                return;
            }    
            while (($line = fgets($file)) !== false) {
                yield $line;
            }

            fclose($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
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

        // bot name for each user agent, worked out once: the same user agent appears in many hours
        // (on this site ~1,600 lookups for ~70 user agents), and each lookup tries every bot pattern
        $friendly_names = [];
        // bot type only: the real version numbers behind each row, which the row's key loses (they're
        // collapsed to "*"): key => [ version => requests ]. Worked out once per user agent
        $versions = [];
        $version_of = [];
        // bot type only: each row's bot type (BottleBot::bot_category), taken from the user agent
        // because a named bot's row key is its friendly name, which the type lookup can't match
        $types = [];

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

                                    if ( ! array_key_exists( $newinterval, $friendly_names ) ) {
                                        $friendly_names[ $newinterval ] = BottleBot::bot_friendly_name( $newinterval );
                                    }
                                    $friendly = $friendly_names[ $newinterval ];
                                    if ( ! array_key_exists( $interval, $version_of ) ) {
                                        $version_of[ $interval ] = self::bot_version( $interval );
                                    }
                                    $version = $version_of[ $interval ];
                                    // Collapse version numbers to * so one bot is one row across versions.
                                    // A number only counts when it stands on its own (not inside a word such as
                                    // Win64, x86_64, X11, MJ12bot, urllib3), optionally after v/alpha/beta/rc/dev/pre
                                    // (7.2-beta3 => *.*-beta*). 10_15_7 and hex-like blobs (l9scan 33a3a31...) are one number.
                                    // Any token with five or more digits in a row is an ID (BHq03412867n14z) and collapses whole.
                                    $newinterval = preg_replace( self::VERSION_REGEX, '*', $newinterval );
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

                                if ( $type == 'bot' and ! array_key_exists( $newinterval, $types ) ) {
                                    $flag = strpos( $interval, '::' );
                                    $types[ $newinterval ] = BottleBot::bot_category( $flag === false ? $interval : substr( $interval, 0, $flag ) );
                                }
                                if ( $type == 'bot' and $version !== '' ) {
                                    $versions[ $newinterval ][ $version ] = ( $versions[ $newinterval ][ $version ] ?? 0 ) + $value;
                                }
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

        // most used version first
        foreach ( $versions as &$list ) {
            arsort( $list );
        }
        unset( $list );

        return [
            $categories,
            $intervals_array,
            $hours,
            $versions,
            $types,
        ];
    }

    /**
     * The version a named bot's user agent gives right after its name, e.g. "7.2-beta3" from
     * "WordPress/7.2-beta3; https://example.com", "2.31.0" from "python-requests/2.31.0", "1.4" from
     * "Pingdom.com_bot_version_1.4_(...)". The search stays inside the word holding the bot's name
     * (it stops at a space, ";" or brackets), so a later product's version isn't picked up.
     * '' for an unnamed (generic) bot or when no version follows the name.
     */
    public static function bot_version( $ua ) {
        $ua = (string) $ua;
        $pos = strpos( $ua, '::' );
        if ( $pos !== false ) {
            $ua = substr( $ua, 0, $pos );   // drop the ::verified / ::unverified flag
        }
        $token = BottleBot::identify_bot( $ua );
        $name = BottleBot::bot_friendly_name( $ua );
        if ( ! $token or $name === $ua or str_starts_with( $name, 'Generic' ) ) {
            return '';
        }
        $at = stripos( $ua, $token );
        if ( $at === false or ! preg_match( '/^[^\s;()]*?[\/_ ]v?(\d+(?:\.\d+)*[\w\-+]*)/', substr( $ua, $at ), $m ) ) {
            return '';
        }
        return substr( rtrim( $m[1], '._-' ), 0, 24 );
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
                            $path = $upload_base . "/ips-{$service}.php";

                            // these lists rarely change. Leaving an unchanged file alone keeps its
                            // modification time, which is part of the key for cached bot verdicts
                            // (BottleUtils::test_ip_against_list), so those stay valid across runs
                            if ( is_readable( $path ) and file_get_contents( $path ) === $str ) {
                                BottleUtils::debug_log('ip list unchanged for ' . $service);
                                continue;
                            }

                            // write to a temporary file, then rename it over the old one: a rename
                            // is atomic, so a request never sees a missing or half-written list
                            $tmp = $path . '.tmp';
                            if ( @file_put_contents( $tmp, $str, LOCK_EX ) !== false and @rename( $tmp, $path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- rename() is atomic, WP_Filesystem::move() is not
                                BottleUtils::debug_log('writing ip log for ' . $service);
                            } else {
                                @wp_delete_file( $tmp );
                                BottleUtils::debug_log('error: could not write ip list for ' . $service);
                            }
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
     * Byte position in a log file of the first line of each hour, so the Log tab can jump straight
     * to a point in time rather than read the file from the top.
     *
     * Reads $num_lines lines starting at byte $start_byte and returns
     *   'offsets'     => [ 'Y-m-d H' (log timezone, as written in the log) => byte position ]
     *   'byte_offset' => byte position just after the last line read (where the next scan starts)
     * $offsets holds the hours already found by earlier scans; an hour keeps its first position.
     */
    private static function scan_log_offsets( $file, $start_byte, $num_lines, $offsets = [] ) {
        $pos = max( 0, (int) $start_byte );
        $f = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
        if ( $f ) {
            fseek( $f, $pos );
            // fgets() returns the line with its newline, so strlen() is exactly the bytes consumed
            for ( $i = 0; $i < $num_lines and ( $line = fgets( $f ) ) !== false; $i++ ) {
                if ( preg_match( '/^\d{4}-\d\d-\d\d \d\d(?=:\d\d:\d\d\|)/', $line, $m ) and ! isset( $offsets[ $m[0] ] ) ) {
                    $offsets[ $m[0] ] = $pos;
                }
                $pos += strlen( $line );
            }
            fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
        }
        return [ 'offsets' => $offsets, 'byte_offset' => $pos ];
    }

    /**
     * Throttle log lines for one site-local day, or one hour of it, found through the byte
     * positions stored in the sidecars rather than by reading whole log files.
     *
     * @param string   $date  'Y-m-d' in the site timezone
     * @param int|null $hour  0-23 in the site timezone, or null for the whole day
     * @return string[] raw log lines, oldest first, without their newlines
     */
    public static function read_log_lines_for_time( $date, $hour = null, $max_lines = 20000 ) {
        $utc = new DateTimeZone( date_default_timezone_get() ); // the timezone log lines are written in
        try {
            $start = new DateTime( $date . ' ' . sprintf( '%02d', (int) $hour ) . ':00:00', wp_timezone() );
        } catch ( Exception $e ) {
            return [];
        }
        $end = clone $start;
        $end->modify( $hour === null ? '+1 day' : '+1 hour' );
        $start->setTimezone( $utc );
        $end->setTimezone( $utc );
        $from = $start->format( 'Y-m-d H:i:s' );
        $to = $end->format( 'Y-m-d H:i:s' );
        // lines are appended by many requests at once, so a few land slightly out of order;
        // keep reading this long past the end of the range before stopping
        $stop = ( clone $end )->modify( '+120 seconds' )->format( 'Y-m-d H:i:s' );
        $from_hour = substr( $from, 0, 13 );

        $base = ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) ? BOTTLE_LOGGING_PATH : BottleUtils::get_settings_path();
        $out = [];
        // a site-local day or hour can span two log files, as log files are split by log-timezone day
        $last_day = ( clone $end )->modify( '-1 second' )->format( 'Ymd' );
        for ( $day = clone $start; $day->format( 'Ymd' ) <= $last_day; $day->modify( '+1 day' ) ) {
            $file = $base . '/wordpress-bottle-' . $day->format( 'Ymd' ) . '.log';
            $f = file_exists( $file ) ? @fopen( $file, 'rb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
            if ( ! $f ) {
                continue;
            }

            // where to start: the first line of the first hour wanted. If that hour has no entry,
            // the next later hour's position (nothing was logged in between), else the end of
            // what the sidecar has covered so far (the hour is newer than the last cron run).
            $seek = 0;
            $obj = self::get_sidecar_from_log_file( $file );
            if ( $obj and isset( $obj['offsets'], $obj['byte_offset'] ) and is_array( $obj['offsets'] ) ) {
                $seek = (int) $obj['byte_offset'];
                ksort( $obj['offsets'] );
                foreach ( $obj['offsets'] as $key => $offset ) {
                    if ( $key >= $from_hour ) {
                        $seek = (int) $offset;
                        break;
                    }
                }
            }
            // a position is only good if it is the start of a line; otherwise read from the top
            if ( $seek > 0 ) {
                fseek( $f, $seek - 1 );
                if ( fread( $f, 1 ) !== "\n" ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
                    $seek = 0;
                }
            }
            fseek( $f, $seek );

            while ( ( $line = fgets( $f ) ) !== false ) {
                if ( ! self::is_valid_log_line( $line ) ) {
                    continue;
                }
                $time = substr( $line, 0, 19 );
                if ( $time >= $stop ) {
                    break;
                }
                if ( $time >= $from and $time < $to ) {
                    $out[] = rtrim( $line, "\r\n" );
                    if ( sizeof( $out ) >= $max_lines ) {
                        break;
                    }
                }
            }
            fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
            if ( sizeof( $out ) >= $max_lines ) {
                break;
            }
        }
        return $out;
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

            // hourly byte positions, for the lines counted above
            if ( isset( $obj['byte_offset'], $obj['offsets'] ) and is_array( $obj['offsets'] ) ) {
                if ( $result ) {
                    $scan = self::scan_log_offsets( $file, (int) $obj['byte_offset'], $result['line_number'] - $obj['line_number'], $obj['offsets'] );
                }
            } else {
                // a sidecar from before byte positions were stored: add them for the lines it has
                // already counted (the counts themselves are left as they are)
                if ( ! $result ) {
                    $result = $obj;
                }
                $scan = self::scan_log_offsets( $file, 0, (int) $result['line_number'] );
            }
        } else {
            $out = self::read_file_from_line( $file, 1, BOTTLE_MAX_LINES_TO_PROCESS );
            $lines = $out['lines'];
            $result = self::process_data_for_sidecar( $lines );
            $result['line_number'] = $out['count'];
            $scan = self::scan_log_offsets( $file, 0, (int) $result['line_number'] );
        }

        if ( $result and isset( $scan ) ) {
            $result['offsets'] = $scan['offsets'];
            $result['byte_offset'] = $scan['byte_offset'];
        }

        if ( $file and $result ) {
            self::write_sidecar_from_log_file( $file, $result );
        }

        unset($obj);
        unset($result);
        unset($out);
    }

    /**
     * A log line is usable when it starts with a timestamp, has at least date|IP|category|path,
     * and holds no second timestamp. A second timestamp means an entry was cut short and the
     * next one was appended to the same line, which shifts the columns.
     */
    public static function is_valid_log_line( $line ) : bool {
        if ( ! is_string( $line ) or substr_count( $line, '|' ) < 3 ) {
            return false;
        }
        if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\|/', $line ) ) {
            return false;
        }
        return ! preg_match( '/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\|/', $line, $m, 0, 20 );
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

        // leave out damaged lines so they don't become rows of their own
        $data = array_values( array_filter( $data, [ __CLASS__, 'is_valid_log_line' ] ) );
        if ( sizeof($data) == 0 ) {
            // nothing usable in this batch: keep what we have so the caller still advances line_number
            return [
                'categories' => $categories,
                'intervals' => $intervals_array,
            ];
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
    // The site-timezone days (Y-m-d, newest first) that the throttle log files cover. The files are
    // split by UTC day, so one file can reach into two site days; nothing later than today is listed.
    public static function get_log_days() {
        $days = [];
        $tz = wp_timezone();
        $today = wp_date('Y-m-d');
        foreach ( self::get_log_files() as $file ) {
            if ( ! preg_match( '/(\d{4})(\d\d)(\d\d)\.log$/', $file, $m ) ) {
                continue;
            }
            $start = gmmktime( 0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] );
            foreach ( [ $start, $start + DAY_IN_SECONDS - 1 ] as $ts ) {
                $day = wp_date( 'Y-m-d', $ts, $tz );
                if ( $day <= $today ) {
                    $days[ $day ] = true;
                }
            }
        }
        krsort( $days );
        return array_keys( $days );
    }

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
                return esc_html($action); // raw log data; must be escaped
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
                return esc_html($data); // raw log data; must be escaped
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
                return esc_html($test_name); // raw log data; must be escaped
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
                return esc_html($result_string); // raw log data; must be escaped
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
                        $newstr .= '<div class="bottle-check-line" style="color: green;">' . $concat . '</div>';
                        break;
                    case 'exclude':
                    case 'solved':
                    case 'verified':
                        $newstr .= '<div class="bottle-check-line" style="color: blue;">' . $concat . '</div>';
                        break;                        
                    case 'skipped':
                    case 'disabled':
                        $newstr .= '<div class="bottle-check-line" style="color: grey;">' . $concat . '</div>';
                        break;
                    case 'requested':
                    case 'throttle':
                    case 'unverified':
                        $newstr .= '<div class="bottle-check-line" style="color: darkorange;">' . $concat . '</div>';
                        break;
                    case 'block':
                        $newstr .= '<div class="bottle-check-line" style="color: red;">' . $concat . '</div>';
                        break;
                    default:
                        $newstr .= '<div class="bottle-check-line">' . $concat . '</div>';
                }
            }
        }

        // one line per check. They used to be held on one line (nowrap), which overflowed into the
        // next column when the table is narrow; now a long one wraps under itself (see
        // .bottle-check-line). Below 1500px each line is cut off with an ellipsis instead
        return '<div class="bottle-check-lines">' . $newstr . '</div>';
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
                            
                            // category tag (icon + label) for bots; '' for everything else. Not
                            // clickable here: its popup lists throttle log entries, and most
                            // requests in this log were never throttled, so it would usually be empty
                            $bot_image = self::bot_tag( $items[4], false );

                            // truncate for tooltip
                            $host = $fqdn;
                            $host = self::truncate_string_right( $host, 25 );                            

                            // note: ip, user agent, path, and reverse DNS (PTR) hostnames are all
                            // attacker-controlled and must be escaped.
                            $newitem = [
                                'time'      => '<nobr>' . esc_html($dt->format("Y-m-d")) . '</nobr> <nobr>' . esc_html($dt->format("H:i:s")) . '</nobr>',
                                'req_ip'    => esc_html($items[1]) . '<br />' . '<span style="white-space: nowrap;" title="' . esc_attr($fqdn) . '">' . esc_html($host) . '</span>',
                                // bot (type tag + name), then the full user agent: the same order as
                                // the other tables. This log has no IP verification field, so the bot
                                // name is shown without Verified / Not Verified
                                'bot'       => $bot_image !== '' ? self::bot_cell( $items[4], '', true, false ) : '',
                                'ua'        => esc_html( $items[4] ),
                                'action'    => self::format_action_cell($items[2]),
                                'path'      => esc_html($items[3]),
                                'exclude'   => self::format_cell($items[5]), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a table column key, not a query argument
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
                                'time'      => '<span style="white-space: nowrap;">' . esc_html($dt->format("Y-m-d H:i:s")) . '</span>',
                                'req_ip'    => esc_html($items[1]),
                                'action'    => self::format_action_cell($items[2]),
                                'path'      => esc_html($items[3]),
                                'exclude'   => self::format_cell($items[4]), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a table column key, not a query argument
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
                                'time'      => '<span style="white-space: nowrap;">' . esc_html($dt->format("Y-m-d H:i:s")) . '</span>',
                                'ip'        => esc_html($items[1]),
                                'action'    => self::format_for_reason($items[2]),
                                'path'      => esc_html($items[3]),
                            ];
                            break;

                        // new throttle log format
                        case 7:
                            $dt = new DateTime( $items[0] );
                            $dt->setTimezone( wp_timezone() );
                            $ua = $items[4];

                            $newitem = [
                                'time'      => '<span style="white-space: nowrap;">' . esc_html($dt->format("Y-m-d H:i:s")) . '</span>',
                                'ip'        => self::filter_link( 'log', 'ip', $items[1], esc_html($items[1]) ),
                                'ua'        => self::filter_link( 'log', 'ua', $ua, esc_html($ua), $ua ),
                                'bot'       => $items[5] === 'bot' ? self::bot_cell( $ua, self::verified_state( $items[6] ) ) : '',
                                'action'    => self::filter_link( 'log', 'action', $items[2], self::format_for_reason($items[2]) ),
                                'path'      => self::filter_link( 'log', 'path', $items[3], esc_html($items[3]) ),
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