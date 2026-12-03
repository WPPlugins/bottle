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
    /**
     * A value in a data table or the popup (an IP, path, user agent, reason or bot type). Clicking
     * it opens the value menu (bottle-ajax.js): preview its throttles, filter the table by it, copy
     * it, and actions that fit the value. $type: ip, path, ua, action or category. $data: extra
     * data-* attributes for the menu: label (the reason's plain name), bot ('1' for a bot's user
     * agent, which can also list all its requests from the bot log), reason (the row's reason
     * code, e.g. 404s, which offers the 404 ignore list for its path). $tab is no longer used:
     * the menu acts on the tab that is open.
     */
    public static function filter_link( $tab, $type, $value, $label_html, $title = null, array $data = [] ) {
        $attrs = '';
        foreach ( $data as $key => $val ) {
            if ( $val !== '' and $val !== null and preg_match( '/^[a-z-]+$/', $key ) ) {
                $attrs .= sprintf( ' data-%s="%s"', $key, esc_attr( $val ) );
            }
        }
        return sprintf(
            // role/tabindex: reachable and usable from the keyboard like a button
            '<span class="bottle-value" role="button" tabindex="0" aria-haspopup="menu" data-type="%s" data-value="%s"%s%s>%s</span>',
            esc_attr( $type ),
            esc_attr( $value ),
            $attrs,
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
            // a value like any other (see filter_link): clicking it opens the value menu, to preview
            // the throttles of this bot type or filter the table by it. data-label names the type
            '<span class="bottle-bot-tag bottle-bot-tag--%s bottle-bot-tag--%s bottle-value" role="button" tabindex="0" aria-haspopup="menu" data-type="category" data-value="%s" data-label="%s" title="%s">%s<span>%s</span></span>',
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
     * The bot metrics heatmap row that a bot log entry is counted in, from its user agent field as
     * the bot log writes it ("<ua>::verified", "<ua>::unverified", or "<ua>" for bots that can't be
     * verified by IP). Version numbers are collapsed to "*", so one bot is one row across versions.
     * A number only counts when it stands on its own (not inside a word such as Win64, x86_64, X11,
     * MJ12bot, urllib3), optionally after v/alpha/beta/rc/dev/pre (7.2-beta3 => *.*-beta*).
     * 10_15_7 and hex-like blobs (l9scan 33a3a31...) are one number, and any token with five or
     * more digits in a row is an ID (BHq03412867n14z) and collapses whole. A named bot that can be
     * verified is collapsed further, to its friendly name and verification ("Pingdom::verified").
     *
     * The heatmap and its click-through popup both use this, so the popup lists exactly the
     * entries the clicked cell counted. Each user agent is worked out once per request: the same
     * few appear on thousands of lines, and each lookup tries every bot pattern.
     */
    public static function bot_row_key( string $interval ) : string {
        static $keys = [];
        if ( isset( $keys[ $interval ] ) ) {
            return $keys[ $interval ];
        }
        $friendly = BottleBot::bot_friendly_name( $interval );
        $key = (string) preg_replace( self::VERSION_REGEX, '*', $interval );
        if ( $friendly and $friendly !== $key ) {
            $pos = strpos( $key, '::' );
            if ( $pos ) {
                $key = $friendly . substr( $key, $pos );
            }
        }
        // a flood of made-up user agents can't grow this without limit
        if ( sizeof( $keys ) >= 5000 ) {
            $keys = [];
        }
        return $keys[ $interval ] = $key;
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
                                    if ( ! array_key_exists( $interval, $version_of ) ) {
                                        $version_of[ $interval ] = self::bot_version( $interval );
                                    }
                                    $version = $version_of[ $interval ];
                                    // one row per bot across versions; see bot_row_key()
                                    $newinterval = self::bot_row_key( $interval );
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
     * Throttle log lines for one site-local day, or one hour of it, that $match accepts, newest
     * first. It's search_log() over that time range, so the limits count matches, not lines read:
     * a busy hour's rare entries (one 404 among 20,000 throttles) are found wherever they are, and
     * without a filter the newest entries are the ones kept.
     *
     * @param string        $date  'Y-m-d' in the site timezone
     * @param int|null      $hour  0-23 in the site timezone, or null for the whole day
     * @param callable|null $match function( string $line ) : bool, or null for every line
     * @return array search_log()'s result: 'lines' (raw, newest first), 'complete', 'cursor', 'reached'
     */
    public static function read_log_lines_for_time( $date, $hour = null, $match = null, $max_lines = 20000, $time_budget = 4.0 ) {
        $log = new DateTimeZone( date_default_timezone_get() ); // the timezone log lines are written in
        try {
            $start = new DateTime( $date . ' ' . sprintf( '%02d', (int) $hour ) . ':00:00', wp_timezone() );
        } catch ( Exception $e ) {
            return [ 'lines' => [], 'complete' => true, 'cursor' => '', 'reached' => '' ];
        }
        $end = ( clone $start )->modify( $hour === null ? '+1 day' : '+1 hour' );
        $from = ( clone $start )->setTimezone( $log )->format( 'Y-m-d H:i:s' );
        $to = ( clone $end )->setTimezone( $log )->format( 'Y-m-d H:i:s' );
        return self::search_log( $match ?? '__return_true', $from, $to, $max_lines, $time_budget );
    }

    /**
     * Search the throttle log (or the bot log) newest first, for the log entries popup.
     *
     * Walks the log files from the newest day back, and each file one hour at a time from its
     * last hour back, using the hourly byte positions kept in the sidecars. The newest matches
     * are found first, and the search can stop whenever it has enough without reading older
     * entries. Each hour is read forward, so its matches are reversed before they're kept.
     *
     * It stops at whichever comes first: the start of the time range, $max_matches matches, or
     * $time_budget seconds (checked between hours, so one very large hour can run over). When it
     * stops early, 'cursor' says where it got to, and passing it back continues from there.
     *
     * @param callable    $match       function( string $line ) : bool, given each raw log line in range
     * @param string|null $from        oldest time wanted, 'Y-m-d H:i:s' in the log timezone, or null for no limit
     * @param string|null $to          time to stop before, the same format, or null for no limit
     * @param string      $cursor      '' to start at the newest entry, or a 'cursor' from an earlier search
     * @param string      $log         '' for the throttle log, 'bot' for the bot log (time|ip|ua[::verified]|path)
     * @return array 'lines'    raw log lines, newest first, without their newlines
     *               'complete' true when the whole range was searched
     *               'cursor'   where to continue from when not complete ('Ymd:byte'), else ''
     *               'reached'  the oldest log time searched ('Y-m-d H:i:s'), '' if nothing was read
     */
    public static function search_log( callable $match, $from = null, $to = null, $max_matches = 500, $time_budget = 1.5, $cursor = '', $log = '' ) {
        $started = microtime( true );
        $base = ( defined('BOTTLE_LOGGING_PATH') and BOTTLE_LOGGING_PATH != '' ) ? BOTTLE_LOGGING_PATH : BottleUtils::get_settings_path();

        // log files are named by the day they were written on, in the log timezone. A line is
        // written at (or a moment after) its own time, so no file older than the day of $from can
        // hold a line in range, and one written the day after $to can still hold a few.
        $from_day = $from ? gmdate( 'Ymd', strtotime( $from . ' UTC' ) ) : '00000000';
        $to_day = $to ? gmdate( 'Ymd', strtotime( $to . ' UTC' ) + DAY_IN_SECONDS ) : '99999999';

        // continuing: skip newer files, and in the cursor's file stop reading at its byte
        $cursor_day = '99999999';
        $cursor_byte = PHP_INT_MAX;
        if ( preg_match( '/^(\d{8}):(\d+)$/', (string) $cursor, $m ) ) {
            $cursor_day = $m[1];
            $cursor_byte = (int) $m[2];
        }

        $days = [];
        // the daily throttle logs, or with $log = 'bot' the daily bot logs (never the tracking log)
        $name = ( $log === 'bot' ) ? '/wordpress-bottle-bot-(\d{8})\.log$/' : '/wordpress-bottle-(\d{8})\.log$/';
        foreach ( (array) glob( $base . '/wordpress-bottle-*.log' ) as $file ) {
            if ( preg_match( $name, $file, $m ) and $m[1] >= $from_day and $m[1] <= $to_day and $m[1] <= $cursor_day ) {
                $days[ $m[1] ] = $file;
            }
        }
        krsort( $days );

        // hours are read with an hour's margin each side, as lines appended by many requests at
        // once land slightly out of order; the times on the lines decide what's in range
        $from_ts = $from ? strtotime( $from . ' UTC' ) : null;
        $to_ts = $to ? strtotime( $to . ' UTC' ) : null;

        $out = [];
        $reached = '';
        $result_cursor = '';
        $complete = true;
        $chunks_read = 0;

        foreach ( $days as $day => $file ) {
            // php turns a numeric string key like '20261116' into an integer; compare as text
            $day = (string) $day;
            $size = (int) @filesize( $file );
            $limit = ( $day === $cursor_day ) ? min( $cursor_byte, $size ) : $size;

            // this file's hours as [ start byte, end byte, 'Y-m-d H' or null when unknown ]
            $chunks = [];
            $obj = self::get_sidecar_from_log_file( $file );
            $offsets = ( $obj and isset( $obj['offsets'], $obj['byte_offset'] ) and is_array( $obj['offsets'] ) ) ? $obj['offsets'] : [];
            ksort( $offsets );
            $covered = $offsets ? (int) $obj['byte_offset'] : 0;
            // positions past the end of the file mean the sidecar doesn't belong to it any more
            if ( $covered > $size or ( $offsets and max( $offsets ) > $size ) ) {
                $offsets = [];
                $covered = 0;
            }
            $keys = array_keys( $offsets );
            foreach ( $keys as $i => $key ) {
                $end = isset( $keys[ $i + 1 ] ) ? (int) $offsets[ $keys[ $i + 1 ] ] : $covered;
                $chunks[] = [ (int) $offsets[ $key ], $end, (string) $key ];
            }
            // the part the sidecar hasn't scanned yet: the newest entries, since the last cron run
            $chunks[] = [ $covered, $size, null ];

            $f = @fopen( $file, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
            if ( ! $f ) {
                continue;
            }
            for ( $c = sizeof( $chunks ) - 1; $c >= 0; $c-- ) {
                [ $start, $end, $key ] = $chunks[ $c ];
                $end = min( $end, $limit );
                if ( $start >= $end ) {
                    continue;
                }
                if ( $key !== null ) {
                    $hour_ts = strtotime( $key . ':00:00 UTC' );
                    if ( $to_ts !== null and $hour_ts >= $to_ts + HOUR_IN_SECONDS ) {
                        continue; // newer than the range
                    }
                    if ( $from_ts !== null and $hour_ts + 2 * HOUR_IN_SECONDS <= $from_ts ) {
                        break 2; // older than the range, and so is everything after it
                    }
                }
                // out of time: stop before this hour, and continue from it next time
                if ( $chunks_read > 0 and microtime( true ) - $started > $time_budget ) {
                    $complete = false;
                    $result_cursor = $day . ':' . $end;
                    break 2;
                }

                // a position is only good if it is the start of a line; otherwise skip this part
                if ( $start > 0 ) {
                    fseek( $f, $start - 1 );
                    if ( fread( $f, 1 ) !== "\n" ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
                        continue;
                    }
                }
                fseek( $f, $start );
                $pos = $start;
                $found = [];   // [ byte position of the line, line ], oldest first
                $oldest = '';
                while ( $pos < $end and ( $line = fgets( $f ) ) !== false ) {
                    $line_pos = $pos;
                    $pos += strlen( $line );
                    if ( ! self::is_valid_log_line( $line ) ) {
                        continue;
                    }
                    $time = substr( $line, 0, 19 );
                    if ( ( $from !== null and $time < $from ) or ( $to !== null and $time >= $to ) ) {
                        continue;
                    }
                    if ( $oldest === '' or $time < $oldest ) {
                        $oldest = $time;
                    }
                    $line = rtrim( $line, "\r\n" );
                    if ( $match( $line ) ) {
                        $found[] = [ $line_pos, $line ];
                    }
                }
                $chunks_read++;
                if ( $oldest !== '' and ( $reached === '' or $oldest < $reached ) ) {
                    $reached = $oldest;
                }

                $need = $max_matches - sizeof( $out );
                if ( sizeof( $found ) >= $need ) {
                    // enough: keep the newest of this hour's matches, and continue from the oldest
                    // one kept, so the next search starts with the matches left out here
                    $kept = array_slice( array_reverse( $found ), 0, $need );
                    foreach ( $kept as [ $line_pos, $line ] ) {
                        $out[] = $line;
                    }
                    $last = end( $kept );
                    $reached = $last ? substr( $last[1], 0, 19 ) : $reached;
                    // complete only if nothing older is left anywhere in the range; checking that
                    // would mean reading on, so say there may be more
                    $complete = false;
                    $result_cursor = $day . ':' . ( $last ? $last[0] : $start );
                    break 2;
                }
                foreach ( array_reverse( $found ) as [ $line_pos, $line ] ) {
                    $out[] = $line;
                }
            }
            fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
        }
        if ( isset( $f ) and is_resource( $f ) ) {
            fclose( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- logs are locked, seeked and streamed, which WP_Filesystem cannot do
        }

        return [
            'lines'    => $out,
            'complete' => $complete,
            'cursor'   => $complete ? '' : $result_cursor,
            'reached'  => $reached,
        ];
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
            case 'busy':
                return '<span style="color: darkorange;"><span class="dashicons dashicons-clock"></span> ' . esc_html__('Busy', 'bottle') . '</span>';
            default:
                return esc_html($action); // raw log data; must be escaped
        }
    }

    /**
     * $is_bot: whether the logged request was from a bot, for reasons whose action depends on it
     * (null when unknown, as in the reason filter).
     */
    public static function format_for_reason($data, $is_bot = null) {

        // concern is that the reason is not enough; need to understand if we decided to throttle or block
        // (filter_link and the popup show it inside a value chip, so it has no links of its own)

        $name = esc_html( self::reason_name( $data ) );
        switch ($data) {
            case BOTTLE_REASON_HTTP_404s:
                // the log records only the reason, so the action is inferred: the 404 rule blocks bots and
                // throttles people. Lines from before 0.5.1, when the old 404 URI list decided, may show the wrong action
                if ( $is_bot === true ) {
                    return '<span style="color: red;">' . esc_html__('Block', 'bottle') . ': ' . $name . '</span>';
                } else if ( $is_bot === false ) {
                    return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . $name . '</span>';
                }
                return '<span style="color: darkorange;">' . $name . '</span>';
            case BOTTLE_REASON_HTTP_RATE:
            case BOTTLE_REASON_HTTP_BOT_RATE:
            case BOTTLE_REASON_SESSION_IPS:
            case BOTTLE_REASON_SESSION_RATE:
                return '<span style="color: darkorange;">' . esc_html__('Throttle', 'bottle') . ': ' . $name . '</span>';
            case BOTTLE_REASON_OVERALL:
                return '<span style="color: red;">' . esc_html__('Throttle', 'bottle') . ': ' . $name . '</span>';
            case BOTTLE_REASON_BUSY:
                return '<span style="color: darkorange;">' . esc_html__('Busy', 'bottle') . ': ' . $name . '</span>';
            case BOTTLE_REASON_POW_SOLVED:
                return '<span style="color: blue;">' . esc_html__('PoW', 'bottle') . ': ' . esc_html__('Solved', 'bottle') . '</span>';
            default:
                return esc_html($data); // raw log data; must be escaped
        }
    }

    /**
     * The name of a throttle reason (a throttle log reason code), without the action: the Log
     * tab's labels (format_for_reason) and the Throttle Metrics heatmap's rows. Not escaped.
     * '' for a code that isn't a throttle reason.
     */
    public static function reason_name( $code ) : string {
        switch ( (string) $code ) {
            case BOTTLE_REASON_HTTP_404s:       return __( 'Request 404s', 'bottle' );
            case BOTTLE_REASON_HTTP_RATE:       return __( 'IP Request Rate', 'bottle' );
            case BOTTLE_REASON_HTTP_BOT_RATE:   return __( 'Bot Rate', 'bottle' );
            case BOTTLE_REASON_SESSION_IPS:     return __( 'Sessions per IP', 'bottle' );
            case BOTTLE_REASON_SESSION_RATE:    return __( 'Session Rate', 'bottle' );
            case BOTTLE_REASON_OVERALL:         return __( 'Page Matching', 'bottle' );
            case BOTTLE_REASON_BUSY:            return __( 'Page Matching Cap', 'bottle' );
        }
        return '';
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
            case '404':
            case 'Static 404': // its name in logs from before 0.5.1
                return esc_html__('404', 'bottle');
                break;
            case '404 Early':
            case 'Static 404 Early':
                return esc_html__('404 Early', 'bottle');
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
        // next column when the table is narrow; now a long one wraps flush left (see .bottle-check-lines)
        return '<div class="bottle-check-lines">' . $newstr . '</div>';
    }

    // how long a reverse DNS answer is kept (see reverse_lookup())
    const REVERSE_DNS_CACHE_SECONDS = 5 * MINUTE_IN_SECONDS;
    const REVERSE_DNS_FAILED_CACHE_SECONDS = MINUTE_IN_SECONDS;   // a lookup that failed

    /**
     * The host names an IP address's reverse DNS (PTR) records give, for the Requests tab and the
     * value menu's "Look up host name". Returns [ 'hosts' => [...] ] when the IP has a host name,
     * or [ 'error' => ... ]: 'invalid' (not one IP address), 'none' (the lookup worked but the IP
     * has no host name) or 'failed' (the DNS lookup itself failed). The IP's owner controls its PTR
     * record, so a host name is only a hint, not proof of who the IP belongs to. Host names are
     * untrusted: escape them. Uses dns_get_record(), as gethostbyaddr() can be too slow
     * (https://web-performance.ch/web/php-gethostbyaddrip-too-slow/).
     */
    public static function reverse_lookup( $ip ) : array {
        $name = self::reverse_dns_name( (string) $ip );
        if ( $name === '' ) {
            return [ 'error' => 'invalid' ];
        }
        // every answer is cached, "no host name" too: most bots' IPs have none, and the Requests
        // tab looks up every row on each refresh. A failed lookup is cached for a minute only: a
        // DNS server that doesn't answer can take seconds each time, but may answer again soon.
        // Only with a persistent object cache: as transients, every IP would add database rows
        $cache = wp_using_ext_object_cache();
        $cache_key = 'bottle_rdns_' . md5( $name );
        if ( $cache ) {
            $cached = wp_cache_get( $cache_key, BOTTLE_PREFIX );
            if ( is_array( $cached ) and ( isset( $cached['hosts'] ) or isset( $cached['error'] ) ) ) {
                BottleUtils::debug_log( 'Using cached reverse DNS result for ' . $ip . ': ' . self::reverse_lookup_summary( $cached ) );
                return $cached;
            }
        }
        // false when the lookup fails; an empty list when the IP has no PTR record
        BottleUtils::debug_log( 'Performing reverse DNS lookup for ' . $ip . ': ' . $name );
        $records = @dns_get_record( $name, DNS_PTR );
        if ( $records === false ) {
            $result = [ 'error' => 'failed' ];
            BottleUtils::debug_log( 'Reverse DNS result for ' . $ip . ': ' . self::reverse_lookup_summary( $result ) );
            if ( $cache ) {
                wp_cache_set( $cache_key, $result, BOTTLE_PREFIX, self::REVERSE_DNS_FAILED_CACHE_SECONDS );
            }
            return $result;
        }
        $hosts = array_values( array_unique( array_filter( array_column( $records, 'target' ), 'is_string' ) ) );
        $result = $hosts ? [ 'hosts' => $hosts ] : [ 'error' => 'none' ];
        BottleUtils::debug_log( 'Reverse DNS result for ' . $ip . ': ' . self::reverse_lookup_summary( $result ) );
        if ( $cache ) {
            wp_cache_set( $cache_key, $result, BOTTLE_PREFIX, self::REVERSE_DNS_CACHE_SECONDS );
        }
        return $result;
    }

    // a reverse_lookup() result in words, for the debug log
    private static function reverse_lookup_summary( array $result ) : string {
        if ( ! empty( $result['hosts'] ) ) {
            return implode( ', ', $result['hosts'] );
        }
        $errors = [ 'none' => 'no host name', 'failed' => 'no answer from DNS', 'invalid' => 'not an IP address' ];
        return $errors[ $result['error'] ?? '' ] ?? 'unknown';
    }

    // the reverse DNS name to look up for an IP address (4.3.2.1.in-addr.arpa, or the nibbles of an
    // IPv6 address under ip6.arpa), or '' when it isn't one IP address
    private static function reverse_dns_name( string $ip ) : string {
        if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
            return implode( '.', array_reverse( explode( '.', $ip ) ) ) . '.in-addr.arpa';
        }
        if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
            return implode( '.', str_split( strrev( bin2hex( inet_pton( $ip ) ) ) ) ) . '.ip6.arpa';
        }
        return '';
    }

    // the host names for the Requests tab's IP column (see reverse_lookup()), or false for none
    public static function get_host_reverse_loopup_and_cache( $ip ) {
        $result = self::reverse_lookup( $ip );
        return $result['hosts'] ?? false;
    }

    // the kinds of log entry, one per log file
    const LOG_ENTRY_REQUEST = 'request';    // the request tracking log (Requests tab)
    const LOG_ENTRY_THROTTLE = 'throttle';  // the throttle log (Log, UAs, Paths and IPs tabs)
    const LOG_ENTRY_BOT = 'bot';            // the bot log (Bot Metrics)

    /**
     * One log line as named fields, or null for a line that isn't in any of its log's layouts.
     * Each log's older layouts are handled here, so callers never count fields. Values are the
     * raw logged text (ip, path and user agent are attacker-controlled: escape them for display);
     * 'time' is as logged, in UTC (site_time() converts it).
     *
     *   request:  time, ip, action, path, ua, exclude, session, request, pow
     *   throttle: time, ip, reason, path, ua, is_bot, verified, detail
     *   bot:      time, ip, ua, verified, path
     *
     * verified is 'verified', 'unverified' or '' (not a bot, or not known); detail is the JSON
     * explaining a 404 refusal, or ''. legacy is true for an older layout, missing fields:
     * request lines before 0.2.8 have no user agent, and the oldest throttle lines are only
     * time|ip|reason|path. The bot log's user agent field carries the verification as a
     * ::verified / ::unverified suffix, which is split off into verified.
     */
    public static function parse_log_entry( $line, string $type ) : ?array {
        $line = rtrim( (string) $line, "\r\n" );
        if ( $line === '' ) {
            return null;
        }
        $f = explode( '|', $line );
        $n = sizeof( $f );
        switch ( $type ) {
            case self::LOG_ENTRY_REQUEST:
                if ( $n == 9 ) {
                    return [ 'time' => $f[0], 'ip' => $f[1], 'action' => $f[2], 'path' => $f[3], 'ua' => $f[4], 'exclude' => $f[5], 'session' => $f[6], 'request' => $f[7], 'pow' => $f[8], 'legacy' => false ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a log field, not a query argument
                }
                // before 0.2.8, without the user agent; remove in future
                if ( $n == 8 ) {
                    return [ 'time' => $f[0], 'ip' => $f[1], 'action' => $f[2], 'path' => $f[3], 'ua' => '', 'exclude' => $f[4], 'session' => $f[5], 'request' => $f[6], 'pow' => $f[7], 'legacy' => true ]; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a log field, not a query argument
                }
                return null;

            case self::LOG_ENTRY_THROTTLE:
                if ( $n == 7 or $n == 8 ) {
                    return [ 'time' => $f[0], 'ip' => $f[1], 'reason' => $f[2], 'path' => $f[3], 'ua' => $f[4], 'is_bot' => $f[5] === 'bot', 'verified' => self::verified_state( $f[6] ), 'detail' => $f[7] ?? '', 'legacy' => false ];
                }
                // the oldest layout, without the user agent and bot fields; remove in future
                if ( $n == 4 ) {
                    return [ 'time' => $f[0], 'ip' => $f[1], 'reason' => $f[2], 'path' => $f[3], 'ua' => '', 'is_bot' => false, 'verified' => '', 'detail' => '', 'legacy' => true ];
                }
                return null;

            case self::LOG_ENTRY_BOT:
                if ( $n == 4 ) {
                    $ua = $f[2];
                    $verified = '';
                    if ( preg_match( '/::(verified|unverified)$/', $ua, $m ) ) {
                        $verified = $m[1];
                        $ua = substr( $ua, 0, -strlen( $m[0] ) );
                    }
                    return [ 'time' => $f[0], 'ip' => $f[1], 'ua' => $ua, 'verified' => $verified, 'path' => $f[3], 'legacy' => false ];
                }
                return null;
        }
        BottleUtils::debug_log( 'parse_log_entry: unknown log entry type ' . $type );
        return null;
    }

    /**
     * parse_log_entry() for each line, leaving out the lines it can't read. Keys are kept, so
     * callers can match entries back to their lines.
     */
    public static function parse_log_entries( $lines, string $type ) : array {
        $entries = [];
        foreach ( (array) $lines as $key => $line ) {
            $entry = self::parse_log_entry( $line, $type );
            if ( $entry !== null ) {
                $entries[ $key ] = $entry;
            }
        }
        return $entries;
    }

    // a log entry's time (UTC, as logged) in the site's timezone
    public static function site_time( string $time ) : DateTime {
        $dt = new DateTime( $time );
        $dt->setTimezone( wp_timezone() );
        return $dt;
    }

    /**
     * Table rows for log lines of one kind ($entry_type: LOG_ENTRY_REQUEST or LOG_ENTRY_THROTTLE).
     * Lines parse_log_entry() can't read are skipped.
     */
    public static function format_for_table( $data, string $entry_type ) {

        $start = microtime(true);

        $formatters = [
            self::LOG_ENTRY_REQUEST  => [ __CLASS__, 'format_request_entry' ],
            self::LOG_ENTRY_THROTTLE => [ __CLASS__, 'format_throttle_entry' ],
        ];
        if ( ! isset( $formatters[ $entry_type ] ) ) {
            BottleUtils::debug_log( 'format_for_table: unknown log entry type ' . $entry_type );
            return [];
        }

        $output = [];
        foreach ( self::parse_log_entries( $data, $entry_type ) as $entry ) {
            $output[] = call_user_func( $formatters[ $entry_type ], $entry );
        }
        BottleUtils::debug_log( 'Format table data elapsed: ' . floor(floatval(microtime(true) - $start) * 1000) . ' ms ' );
        return $output;
    }

    // a Requests tab row for a parsed request tracking log entry
    private static function format_request_entry( array $e ) : array {
        $dt = self::site_time( $e['time'] );

        // the layout before 0.2.8: no user agent, and plain cells; remove in future
        if ( $e['legacy'] ) {
            return [
                'time'      => '<span style="white-space: nowrap;">' . esc_html($dt->format("Y-m-d H:i:s")) . '</span>',
                'req_ip'    => esc_html($e['ip']),
                'action'    => self::format_action_cell($e['action']),
                'path'      => esc_html($e['path']),
                'exclude'   => self::format_cell($e['exclude']), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a table column key, not a query argument
                'session'   => self::format_cell($e['session']),
                'request'   => self::format_cell($e['request']),
                'pow'       => self::format_cell($e['pow']),
            ];
        }

        $fqdn = '';
        // don't do lookup unless ajax due to possible initial load performance hit
        if (wp_doing_ajax()) {
            // don't perform host lookup if we got multiple IPs back
            if (strpos($e['ip'], ',') === false) {
                $reverse_lookup = self::get_host_reverse_loopup_and_cache($e['ip']);
                if ($reverse_lookup) {
                    $fqdn = implode(', ', $reverse_lookup);
                }
            }
        }

        // category tag (icon + label) for bots; '' for everything else. Not
        // clickable here: its popup lists throttle log entries, and most
        // requests in this log were never throttled, so it would usually be empty
        $bot_image = self::bot_tag( $e['ua'], false );

        // truncate for tooltip
        $host = self::truncate_string_right( $fqdn, 25 );

        // note: ip, user agent, path, and reverse DNS (PTR) hostnames are all
        // attacker-controlled and must be escaped.
        return [
            'time'      => '<nobr>' . esc_html($dt->format("Y-m-d")) . '</nobr> <nobr>' . esc_html($dt->format("H:i:s")) . '</nobr>',
            // ip, user agent and path open the value menu, like the throttle
            // tables (filters go to the Log tab: this table has none)
            'req_ip'    => self::filter_link( 'requests', 'ip', $e['ip'], esc_html($e['ip']) ) . '<br />' . '<span style="white-space: nowrap;" title="' . esc_attr($fqdn) . '">' . esc_html($host) . '</span>',
            // bot (type tag + name), then the full user agent: the same order as
            // the other tables. This log has no IP verification field, so the bot
            // name is shown without Verified / Not Verified
            'bot'       => $bot_image !== '' ? self::bot_cell( $e['ua'], '' ) : '',
            'ua'        => self::filter_link( 'requests', 'ua', $e['ua'], esc_html( $e['ua'] ), null, [ 'bot' => $bot_image !== '' ? '1' : '' ] ),
            'action'    => self::format_action_cell($e['action']),
            'path'      => self::filter_link( 'requests', 'path', $e['path'], esc_html($e['path']) ),
            'exclude'   => self::format_cell($e['exclude']), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a table column key, not a query argument
            'session'   => self::format_cell($e['session']),
            'request'   => self::format_cell($e['request']),
            'pow'       => self::format_cell($e['pow']),
        ];
    }

    // a Log tab row for a parsed throttle log entry
    private static function format_throttle_entry( array $e ) : array {
        $time = '<span style="white-space: nowrap;">' . esc_html( self::site_time( $e['time'] )->format("Y-m-d H:i:s") ) . '</span>';

        // the oldest layout: no user agent or bot fields, and plain cells; remove in future
        if ( $e['legacy'] ) {
            return [
                'time'      => $time,
                'ip'        => esc_html($e['ip']),
                'action'    => self::format_for_reason($e['reason']),
                'path'      => esc_html($e['path']),
            ];
        }

        $reason = self::format_for_reason( $e['reason'], $e['is_bot'] );
        return [
            'time'      => $time,
            'ip'        => self::filter_link( 'log', 'ip', $e['ip'], esc_html($e['ip']) ),
            'ua'        => self::filter_link( 'log', 'ua', $e['ua'], esc_html($e['ua']), $e['ua'], [ 'bot' => $e['is_bot'] ? '1' : '' ] ),
            'bot'       => $e['is_bot'] ? self::bot_cell( $e['ua'], $e['verified'] ) : '',
            'action'    => self::filter_link( 'log', 'action', $e['reason'], $reason, null, [ 'label' => wp_strip_all_tags( $reason ) ] ),
            'path'      => self::filter_link( 'log', 'path', $e['path'], esc_html($e['path']), null, [ 'reason' => $e['reason'] ] )
                           . ( $e['detail'] !== '' ? self::format_404_detail( $e['detail'] ) : '' ),
        ];
    }

    /**
     * A row for the value popup's table, from a parsed throttle or bot log entry: time (site
     * timezone), ip, reason (display markup, or '' for none), path, user agent. bottle-ajax.js
     * reads the fields by position (BOTTLE_FILTER_COLUMNS).
     */
    public static function popup_row( array $e, string $reason_html ) : array {
        return [ self::site_time( $e['time'] )->format( 'Y-m-d H:i:s' ), $e['ip'], $reason_html, $e['path'], $e['ua'] ];
    }

    /**
     * What caused a 404 refusal, shown under its path on the Log tab: the IP's latest 404s (or just
     * that the IP is over its limit), the URL that was over its own limit, or the instant-block entry
     * that matched. The logged path has no query string, so a refusal logged on / is often for
     * /?p=99999 or similar: the URL shows which. The latest paths are value chips like the Path
     * column's: their menu adds a path to the 404 ignore list on the Settings tab (bottle-ajax.js),
     * as the row's own path does. Paths are attacker-controlled.
     */
    private static function format_404_detail( $json ) : string {
        $detail = json_decode( (string) $json, true );
        if ( ! is_array( $detail ) ) {
            return '';
        }
        $out = '';
        if ( isset( $detail['instant'] ) and is_string( $detail['instant'] ) ) {
            $out = sprintf(
                /* translators: %s: the instant-block list entry that matched, such as .sql */
                esc_html__( 'Instant block: %s', 'bottle' ),
                '<code>' . esc_html( $detail['instant'] ) . '</code>'
            );
        } else if ( isset( $detail['recent'] ) and is_array( $detail['recent'] ) ) {
            $paths = array_values( array_unique( array_filter( $detail['recent'], 'is_string' ) ) );
            $list = '';
            foreach ( array_reverse( $paths ) as $p ) {
                // a path cut short for the log (BottleTest404::shown_path) isn't the real path, so
                // filtering by it or ignoring it would match nothing: plain text
                $cut = substr( $p, -strlen( '…' ) ) === '…';
                $list .= '<li>' . ( $cut ? esc_html( $p ) : self::filter_link( 'log', 'path', $p, esc_html( $p ), null, [ 'reason' => BOTTLE_REASON_HTTP_404s ] ) ) . '</li>';
            }
            $out = esc_html__( 'Too many 404s from this IP. Latest:', 'bottle' ) . '<ul>' . $list . '</ul>';
        } else if ( isset( $detail['path'] ) and is_string( $detail['path'] ) ) {
            $out = sprintf(
                /* translators: %s: the URL (path and query string) that was refused, such as /?p=99999 */
                esc_html__( 'Too many 404s for this URL: %s', 'bottle' ),
                '<code>' . esc_html( $detail['path'] ) . '</code>'
            );
        } else if ( ! empty( $detail['ip'] ) ) {
            $out = esc_html__( 'This IP is over its 404 limit.', 'bottle' );
        }
        return $out !== '' ? '<div class="bottle-404-why">' . $out . '</div>' : '';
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