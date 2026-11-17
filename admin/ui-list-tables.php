<?php
defined( 'ABSPATH' ) or die( 'Error' );

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once( ABSPATH . 'wp-admin/includes/class-wp-list-table.php' );
}

define('BOTTLE_LIST_PAGE_SIZE', 25);

/**
 * https://www.sitepoint.com/using-wp-list-table-to-create-wordpress-admin-tables/
 * 
 * Any classes that extend Bottle_List must implement a get_data() method
 * and the get_columns method. get_data() is part of Bottle_List that allows
 * us to repurpose this class for delivering many lists of similar data on
 * several screens.
 */
abstract class Bottle_List extends WP_List_Table {

    public function __construct() {
        parent::__construct( [
            'singular' => esc_html__('Bottle List', 'bottle'),
            'plural' => esc_html__('Bottle List', 'bottle'),
            'ajax' => true,
        ]);
    }

    public function no_items() {
        // array_filter() with no callback drops empty strings, so this is "is any filter set?"
        if ( array_filter( self::get_filters(), 'strlen' ) ) {
            esc_html_e('No log entries match these filters.', 'bottle');
        } else {
            esc_html_e('No items', 'bottle');
        }
    }

    public function column_default( $item, $column_name ) {
        if (array_key_exists($column_name, $item)) {
            return $item[ $column_name ];
        } else {
            return '';
        }
    }

    function column_name( $item ) {
        return $item['name'];
    }

    function get_columns() {
        return [];
    }

    function get_sortable_columns() {
        return [];
    }

    function get_bulk_actions() {
        return [];
    }

    /**
     * Tab id (log, uas, paths, ips) for tables that offer filters, or '' for none. The filters are
     * sent as filter_* params with that tab's ajax refresh; see get_filters().
     */
    protected $filter_tab = '';

    /**
     * Filters go in the table's own top navigation, beside the pagination, the same place core
     * list tables put theirs. The ajax refresh only replaces the rows, headers and pagination, so
     * these controls (and what's typed in them) survive each live refresh.
     */
    protected function extra_tablenav( $which ) {
        if ( 'top' !== $which or '' === $this->filter_tab ) {
            return;
        }
        $tab = $this->filter_tab;
        $labels = [
            'log'   => __('Filter the throttle log', 'bottle'),
            'uas'   => __('Filter user agents', 'bottle'),
            'paths' => __('Filter paths', 'bottle'),
            'ips'   => __('Filter IPs', 'bottle'),
        ];
        $fields = [
            'ip'   => [ __('Filter by IP address', 'bottle'), __('IP address', 'bottle') ],
            'ua'   => [ __('Filter by user agent', 'bottle'), __('User agent', 'bottle') ],
            'path' => [ __('Filter by path', 'bottle'),       __('Path', 'bottle') ],
        ];
        $selects = [
            'bot'      => [ __('Filter by bot status', 'bottle'),   self::bot_filter_options() ],
            'category' => [ __('Filter by bot type', 'bottle'),     self::category_filter_options() ],
            'action'   => [ __('Filter by action', 'bottle'),       self::action_filter_options() ],
        ];
        ?>
        <div class="alignleft actions bottle-filters" id="bottle-<?php echo esc_attr($tab) ?>-filters" data-tab="<?php echo esc_attr($tab) ?>" role="search" aria-label="<?php echo esc_attr( $labels[ $tab ] ?? $labels['log'] ) ?>">
            <?php // `as $key => [ $a, $b ]` unpacks each two-item array above into two variables
            foreach ( $fields as $key => [ $label, $placeholder ] ) {
                $id = 'bottle-' . $tab . '-filter-' . $key; ?>
            <label for="<?php echo esc_attr($id) ?>" class="screen-reader-text"><?php echo esc_html($label) ?></label>
            <input type="search" id="<?php echo esc_attr($id) ?>" class="bottle-filters__text bottle-filters__text--<?php echo esc_attr($key) ?>" data-filter="<?php echo esc_attr($key) ?>" placeholder="<?php echo esc_attr($placeholder) ?>" autocomplete="off" spellcheck="false" />
            <?php } ?>
            <?php // the Log tab can also show one day, or one hour of it (site timezone); a click on
                  // the throttle chart sets these two. The other tabs are summaries with no time.
            if ( 'log' === $tab ) { ?>
            <label for="bottle-log-filter-date" class="screen-reader-text"><?php esc_html_e('Filter by date', 'bottle') ?></label>
            <?php // a list rather than a calendar field: it offers only the days that have a log file ?>
            <select id="bottle-log-filter-date" class="bottle-filters__date" data-filter="date">
                <option value=""><?php esc_html_e('Any day', 'bottle') ?></option>
                <?php foreach ( BottleAdminUtils::get_log_days() as $day ) {
                    // noon keeps the label on the same day in any timezone
                    $day_label = date_i18n( 'D, M j', strtotime( $day . ' 12:00:00 UTC' ), true ); ?>
                <option value="<?php echo esc_attr($day) ?>"><?php echo esc_html($day_label) ?></option>
                <?php } ?>
            </select>
            <label for="bottle-log-filter-hour" class="screen-reader-text"><?php esc_html_e('Filter by hour', 'bottle') ?></label>
            <select id="bottle-log-filter-hour" class="bottle-filters__hour" data-filter="hour">
                <option value=""><?php esc_html_e('Any hour', 'bottle') ?></option>
                <?php for ( $h = 0; $h < 24; $h++ ) {
                    // labelled in the site's own time format, e.g. "2:00 pm" or "14:00"
                    $hour_label = date_i18n( get_option('time_format'), gmmktime( $h, 0, 0, 1, 1, 2000 ) ); ?>
                <option value="<?php echo esc_attr($h) ?>"><?php echo esc_html($hour_label) ?></option>
                <?php } ?>
            </select>
            <?php } ?>
            <?php foreach ( $selects as $key => [ $label, $options ] ) {
                $id = 'bottle-' . $tab . '-filter-' . $key; ?>
            <label for="<?php echo esc_attr($id) ?>" class="screen-reader-text"><?php echo esc_html($label) ?></label>
            <select id="<?php echo esc_attr($id) ?>" data-filter="<?php echo esc_attr($key) ?>">
                <?php foreach ( $options as $value => $option_label ) { ?>
                <option value="<?php echo esc_attr($value) ?>"><?php echo esc_html($option_label) ?></option>
                <?php } ?>
            </select>
            <?php } ?>
            <button type="button" class="button bottle-filters__apply" data-tab="<?php echo esc_attr($tab) ?>"><?php esc_html_e('Filter', 'bottle') ?></button>
            <?php // type="button": a plain button never submits a form; bottle-ajax.js applies the filters.
                  // "Clear filters" starts hidden and bottle-ajax.js shows it once any filter has a value ?>
            <button type="button" class="button-link bottle-filters__clear" data-tab="<?php echo esc_attr($tab) ?>" hidden><?php esc_html_e('Clear filters', 'bottle') ?></button>
        </div>
        <?php
    }


    /**
     * Filter values for the Log, UAs, Paths and IPs tabs, sent with their ajax refresh as filter_ip, filter_ua, etc.
     * Values are only ever compared against log lines, never output.
     */
    public static function get_filters() : array {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read-only list filters; every value is validated below, and ajax refreshes are nonce-checked by the caller
        $filters = [];
        foreach ( ['ip', 'ua', 'bot', 'category', 'action', 'path'] as $key ) {
            $value = '';
            // is_string(): a request can send filter_ip[]=x, which php turns into an array; ignore that
            if ( isset( $_REQUEST[ 'filter_' . $key ] ) and is_string( $_REQUEST[ 'filter_' . $key ] ) ) {
                // not sanitize_text_field: it strips percent-encoded octets, which paths need.
                // wp_unslash() undoes the backslashes wordpress adds to all request data;
                // wp_check_invalid_utf8() returns '' for malformed utf-8 rather than passing it on.
                $value = trim( wp_check_invalid_utf8( wp_unslash( $_REQUEST[ 'filter_' . $key ] ) ) );
                // remove control characters (bytes 0-31 and 127: null, tab, newline, DEL...), which
                // never appear in a log field, then cap the length so a huge value can't be compared
                // against every log line. mb_substr() counts characters, not bytes, so a multi-byte
                // character (é, emoji) at the cut is kept whole rather than split into invalid utf-8.
                // (wordpress supplies mb_substr() itself if php's mbstring extension is missing.)
                $value = mb_substr( preg_replace( '/[\x00-\x1F\x7F]/', '', $value ), 0, 256, 'UTF-8' );
            }
            $filters[ $key ] = $value;
        }
        // a bot category must be one of the known keys
        if ( ! in_array( $filters['category'], BottleBot::bot_category_keys(), true ) ) {
            $filters['category'] = '';
        }
        // Log tab only: a day (Y-m-d) and optionally an hour of it (0-23), in the site timezone.
        // An hour means nothing without a day. '0' is a real hour, so these are kept as strings
        // and tested against '' rather than for truthiness.
        $filters['date'] = '';
        $filters['hour'] = '';
        $date = isset( $_REQUEST['filter_date'] ) && is_string( $_REQUEST['filter_date'] ) ? $_REQUEST['filter_date'] : '';
        if ( preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m ) and checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            $filters['date'] = $date;
            $hour = isset( $_REQUEST['filter_hour'] ) && is_string( $_REQUEST['filter_hour'] ) ? $_REQUEST['filter_hour'] : '';
            if ( preg_match( '/^\d{1,2}$/', $hour ) and (int) $hour < 24 ) {
                $filters['hour'] = (string) (int) $hour;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
            }
        }
        return $filters;
    }

    /** Bot filter choices: value => label */
    public static function bot_filter_options() : array {
        return [
            ''           => __('All visitors', 'bottle'),
            'bot'        => __('Bots', 'bottle'),
            'verified'   => __('Verified bots', 'bottle'),
            'unverified' => __('Unverified bots', 'bottle'),
            'human'      => __('Not bots', 'bottle'),
        ];
    }

    /** Bot category filter choices: category key => label */
    public static function category_filter_options() : array {
        $options = [ '' => __('All bot types', 'bottle') ];
        foreach ( BottleAdminUtils::bot_category_labels() as $key => $labels ) {
            $options[ $key ] = $labels[1];
        }
        return $options;
    }

    /** Action filter choices: log reason code => plain-text label */
    public static function action_filter_options() : array {
        $options = [ '' => __('All actions', 'bottle') ];
        foreach ( [
            BOTTLE_REASON_HTTP_404s, BOTTLE_REASON_HTTP_RATE, BOTTLE_REASON_HTTP_BOT_RATE,
            BOTTLE_REASON_SESSION_IPS, BOTTLE_REASON_SESSION_RATE, BOTTLE_REASON_OVERALL, BOTTLE_REASON_POW_SOLVED,
        ] as $reason ) {
            $options[ $reason ] = wp_strip_all_tags( BottleAdminUtils::format_for_reason( $reason ) );
        }
        return $options;
    }

    /**
     * Keep raw log lines matching every active filter. Text filters (ip, ua, path) are
     * case-insensitive "contains" matches; bot and action are exact choices.
     * Log line fields: time|ip|action|path|ua|bot|verified (older 4-field lines have no ua/bot).
     */
    public static function filter_lines( array $lines, array $filters ) : array {
        // date and hour are not line filters: they choose which lines are read in the first place
        unset( $filters['date'], $filters['hour'] );
        if ( ! array_filter( $filters ) ) {
            return $lines;
        }
        // array_filter() keeps the lines whose callback returns true (and keeps their array keys)
        return array_filter( $lines, function( $line ) use ( $filters ) {
            $f = explode( '|', (string) $line );
            // `?? ''`: older, shorter log lines are missing the trailing fields
            $ip     = $f[1] ?? '';
            $action = $f[2] ?? '';
            $path   = $f[3] ?? '';
            $ua     = $f[4] ?? '';
            $is_bot = ( ( $f[5] ?? '' ) === 'bot' );
            $verified = ( ( $f[6] ?? '' ) === 'verified' );

            // stripos() is a case-insensitive "contains". It returns the match position, and a
            // match at the very start is position 0, so test for `=== false`, never for falsy.
            if ( $filters['ip'] !== '' and stripos( $ip, $filters['ip'] ) === false ) {
                return false;
            }
            if ( $filters['ua'] !== '' and stripos( $ua, $filters['ua'] ) === false ) {
                return false;
            }
            if ( $filters['path'] !== '' and stripos( $path, $filters['path'] ) === false ) {
                return false;
            }
            if ( $filters['action'] !== '' and $action !== $filters['action'] ) {
                return false;
            }
            // bot category: only lines logged as bots, whose user agent is in that category
            // (BottleBot::bot_category remembers each user agent, so repeats cost nothing)
            if ( $filters['category'] !== '' and ( ! $is_bot or BottleBot::bot_category( $ua ) !== $filters['category'] ) ) {
                return false;
            }
            // the last filter decides: each case returns, and '' (all visitors) falls through to true
            switch ( $filters['bot'] ) {
                case 'bot':        return $is_bot;
                case 'verified':   return $is_bot and $verified;
                case 'unverified': return $is_bot and ! $verified;
                case 'human':      return ! $is_bot;
            }
            return true;
        } );
    }

	private $hidden_columns = [];

    abstract function get_data() : array;

    function prepare_items() {
        $this->_column_headers = [$this->get_columns(), $this->hidden_columns, $this->get_sortable_columns()];

        // this calls the get_data() method implemented by the class extending Bottle_List
        $data = $this->get_data();

        $per_page = BOTTLE_LIST_PAGE_SIZE;
        $current_page = $this->get_pagenum();
        $total_items = sizeof( $data );

        $this->set_pagination_args([
            'total_items' => $total_items,
            'per_page' => $per_page,
        ]);

        $sliced = array_slice( $data, (($current_page - 1) * $per_page), $per_page );
        $this->items = $sliced;
    }    

    function display() {
        wp_nonce_field( 'bottle-nonce', 'bottle-nonce' );
        parent::display();
    }

    function ajax_response() {

        if (
            array_key_exists('nonce', $_REQUEST)
            and
            wp_verify_nonce( sanitize_text_field(wp_unslash($_REQUEST['nonce'])), "bottle-nonce")
        ) {
            $this->prepare_items();
        
            extract( $this->_args );
            extract( $this->_pagination_args, EXTR_SKIP );
        
            ob_start();
            if ( ! empty( $_REQUEST['no_placeholder'] ) )
                $this->display_rows();
            else
                $this->display_rows_or_placeholder();
            $rows = ob_get_clean();
        
            ob_start();
            $this->print_column_headers();
            $headers = ob_get_clean();
        
            ob_start();
            $this->pagination('top');
            $pagination_top = ob_get_clean();
        
            ob_start();
            $this->pagination('bottom');
            $pagination_bottom = ob_get_clean();
        
            $response = array( 'rows' => $rows );
            $response['pagination']['top'] = $pagination_top;
            $response['pagination']['bottom'] = $pagination_bottom;
            $response['column_headers'] = $headers;
        
            if ( isset( $total_items ) )
                /* translators: number of items displayed in list */
                $response['total_items_i18n'] = sprintf( _n( '%s item', '%s items', $total_items, 'bottle' ), number_format_i18n( $total_items ) );
        
            if ( isset( $total_pages ) ) {
                $response['total_pages'] = $total_pages;
                $response['total_pages_i18n'] = number_format_i18n( $total_pages );
            }
        
            die( json_encode( $response ) );
        }
        die(json_encode('error'));
    }
}

class Bottle_Requests_List extends Bottle_List {

    function get_columns() {
        return [
            'time'      => esc_html__('Time', 'bottle'),
            'req_ip'    => esc_html__('IP', 'bottle'), // changed from ip so we can target column size explicitly in css
            'bot'       => esc_html__('Bot', 'bottle'),
            'ua'        => esc_html__('User Agent', 'bottle'),
            'action'    => esc_html__('Action', 'bottle'),
            'path'      => esc_html__('Path', 'bottle'),
            'exclude'   => esc_html__('Exclude', 'bottle'), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a table column key, not a query argument
            'session'   => esc_html__('Session', 'bottle'),
            'request'   => esc_html__('Request', 'bottle'),
            'pow'       => esc_html__('PoW', 'bottle'),
        ];
    }

    function get_data() : array {
        $data = BottleAdminUtils::tail( BottleUtils::get_request_tracking_log_file_path(), BOTTLE_LIST_PAGE_SIZE );
        if ($data) {
            arsort($data);
            $items = BottleAdminUtils::format_for_table( $data );
            return $items;
        } else {
            return [];
        }
    }
}

class Bottle_Throttle_List extends Bottle_List {

    protected $filter_tab = 'log';

    function get_columns() {
        return [
            'time'      => esc_html__('Time', 'bottle'),
            'ip'        => esc_html__('IP', 'bottle'),
            // bot (type tag + name), user agent: the same order on every tab and in the filter popup
            'bot'       => esc_html__('Bot', 'bottle'),
            'ua'        => esc_html__('User Agent', 'bottle'),
            'action'    => esc_html__('Action', 'bottle'),
            'path'      => esc_html__('Path', 'bottle'),
        ];
    }

    function get_data() : array {
        $filters = self::get_filters();
        if ( $filters['date'] !== '' ) {
            // a day or an hour was chosen: read every entry in it, located by the hourly byte
            // positions kept in the log summaries rather than by reading the log from the top
            $data = BottleAdminUtils::read_log_lines_for_time( $filters['date'], $filters['hour'] === '' ? null : (int) $filters['hour'] );
        } else {
            $data = BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000);
        }
        if ($data) {
            // filters apply to the 1000 lines just read, so they search the latest 1000 log
            // entries, not the whole 7 days of log files
            $data = self::filter_lines( $data, self::get_filters() );
            arsort($data);
            $items = BottleAdminUtils::format_for_table( $data );
            return $items;
        } else {
            return [];
        }
    }
}

class Bottle_Paths_List extends Bottle_List {

    protected $filter_tab = 'paths';

    function get_columns() {
        return [
            'count'     => esc_html__('Count', 'bottle'),
            'path'      => esc_html__('Path', 'bottle'),
        ];
    }

    function get_data() : array {
        // filter the raw log lines before log_to_array() groups and counts them, so the counts only
        // include matching entries. (array): filter_lines() requires an array.
        $data = BottleAdminUtils::log_to_array( self::filter_lines(
            (array) BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000),
            self::get_filters()
        ) );
        $new = [];
        for ( $i = 0; $i < sizeof($data); $i++ ) {
            if (is_array($data[$i]) and 
                (
                    sizeof($data[$i]) == 7
                    or
                    sizeof($data[$i]) == 4 // todo remove in future
                )
            ) {
                array_push( $new, $data[$i] );
            }
        }

        $paths = array_column($new,3);
        $path_counts = array_count_values( $paths );
        arsort( $path_counts );
        $items = [];
        foreach ( $path_counts as $path => $count ) {
            $items[] = [
                'count'     => $count,
                'path'      => BottleAdminUtils::filter_link( 'paths', 'path', $path, esc_html( $path ) ),
            ];
        }
        return $items;
    }
}

class Bottle_IPs_List extends Bottle_List {

    protected $filter_tab = 'ips';

    function get_columns() {
        return [
            'count'     => esc_html__('Count', 'bottle'),
            'ip'        => esc_html__('IP', 'bottle'),
        ];
    }

    function get_data() : array {
        // filter the raw log lines before log_to_array() groups and counts them, so the counts only
        // include matching entries. (array): filter_lines() requires an array.
        $data = BottleAdminUtils::log_to_array( self::filter_lines(
            (array) BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000),
            self::get_filters()
        ) );
        $new = [];
        for ( $i = 0; $i < sizeof($data); $i++ ) {
            if (is_array($data[$i]) and 
                (
                    sizeof($data[$i]) == 7
                    or
                    sizeof($data[$i]) == 4 // todo remove in future
                )
            ) {
                array_push( $new, $data[$i] );
            }
        }

        $ips = array_column($new,1);
        $ip_counts = array_count_values( $ips );
        arsort( $ip_counts );
        $items = [];
        foreach ( $ip_counts as $ip => $count ) {
            $items[] = [
                'count'     => $count,
                'ip'        => BottleAdminUtils::filter_link( 'ips', 'ip', $ip, esc_html( $ip ) ),
            ];
        }
        return $items;
    }
}

class Bottle_UAs_List extends Bottle_List {

    protected $filter_tab = 'uas';

    function get_columns() {
        return [
            'count'     => esc_html__('Count', 'bottle'),
            'bot'       => esc_html__('Bot', 'bottle'),
            'ua'        => esc_html__('User Agent', 'bottle'),
        ];
    }

    function get_data() : array {
        // filter the raw log lines before log_to_array() groups and counts them, so the counts only
        // include matching entries. (array): filter_lines() requires an array.
        $data = BottleAdminUtils::log_to_array( self::filter_lines(
            (array) BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000),
            self::get_filters()
        ) );
        $new = [];
        for ( $i = 0; $i < sizeof($data); $i++ ) {
            if (is_array($data[$i]) and sizeof($data[$i]) == 7) {
                // simple grouping technique to build a data key
                // that we can later split based on the ::
                $bot = $data[$i][5];
                $verified = $data[$i][6];
                $data[$i][4] = $data[$i][4] . "::{$bot}::{$verified}";
                array_push( $new, $data[$i] );
            }
        }

        $uas = array_column($new,4);
        $ua_counts = array_count_values( $uas );
        arsort( $ua_counts );
        $items = [];
        foreach ( $ua_counts as $ua => $count ) {
            $bot = str_contains($ua, '::bot');
            $verified = str_contains($ua, '::verified');
            $unverified = str_contains($ua, '::unverified');
            $pos = strpos($ua, '::');
            if ($pos) {
                $ua = substr($ua, 0, $pos);
            }

            $items[] = [
                'count'     => $count,
                'ua'        => BottleAdminUtils::filter_link( 'uas', 'ua', $ua, esc_html( $ua ) ),
                'bot'       => $bot ? BottleAdminUtils::bot_cell( $ua, $verified ? 'verified' : ( $unverified ? 'unverified' : '' ) ) : '',
            ];
        }
        return $items;
    }
}