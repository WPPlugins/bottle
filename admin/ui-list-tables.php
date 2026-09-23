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
        esc_html_e('No items', 'bottle');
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
            'agent'     => esc_html__('User Agent', 'bottle'),
            'action'    => esc_html__('Action', 'bottle'),
            'path'      => esc_html__('Path', 'bottle'),
            'exclude'   => esc_html__('Exclude', 'bottle'),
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

    function get_columns() {
        return [
            'time'      => esc_html__('Time', 'bottle'),
            'ip'        => esc_html__('IP', 'bottle'),
            'ua'        => esc_html__('User Agent', 'bottle'),
            'bot'       => esc_html__('Bot', 'bottle'),
            'action'    => esc_html__('Action', 'bottle'),
            'path'      => esc_html__('Path', 'bottle'),
        ];
    }

    function get_data() : array {
        $data = BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000);
        if ($data) {
            arsort($data);
            $items = BottleAdminUtils::format_for_table( $data );
            return $items;
        } else {
            return [];
        }
    }
}

class Bottle_Paths_List extends Bottle_List {

    function get_columns() {
        return [
            'count'     => esc_html__('Count', 'bottle'),
            'path'      => esc_html__('Path', 'bottle'),
        ];
    }

    function get_data() : array {
        $data = BottleAdminUtils::log_to_array(
            BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000)
        );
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
                'path'      => "<span class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('paths', 'path', '{$path}');\">{$path}</span>",
            ];
        }
        return $items;
    }
}

class Bottle_IPs_List extends Bottle_List {

    function get_columns() {
        return [
            'count'     => esc_html__('Count', 'bottle'),
            'ip'        => esc_html__('IP', 'bottle'),
        ];
    }

    function get_data() : array {
        $data = BottleAdminUtils::log_to_array(
            BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000)
        );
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
                'ip'        => "<span class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('ips', 'ip', '{$ip}');\">{$ip}</span>",
            ];
        }
        return $items;
    }
}

class Bottle_UAs_List extends Bottle_List {

    function get_columns() {
        return [
            'count'     => esc_html__('Count', 'bottle'),
            'ua'        => esc_html__('User Agent', 'bottle'),
            'bot'       => esc_html__('Bot', 'bottle'),
        ];
    }

    function get_data() : array {
        $data = BottleAdminUtils::log_to_array(
            BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000)
        );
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
            $friendly = '';
            if ($pos) {
                $ua = substr($ua, 0, $pos);
                $friendly = BottleBot::bot_friendly_name($ua);
                if ( $friendly == $ua ) {
                    $friendly = '';
                } else if ( str_contains( $friendly, 'Generic') ) {
                    $friendly = ' (Generic)';
                } else if ( $verified ) {
                    $friendly = ' (' . $friendly . (($verified) ? ' - <span style="color: blue">' . esc_html__('Verified', 'bottle') . '</span>' : '') . ')';
                } else if ( $unverified ) {
                    $friendly = ' (' . $friendly . (($unverified) ? ' - <span style="color: darkorange">' . esc_html__('Not Verified', 'bottle') . '</span>' : '') . ')';
                } else {
                    $friendly = ' (' . $friendly . ')';
                }
            }

            $ua = htmlspecialchars($ua); // strip double quotes
            
            $items[] = [
                'count'     => $count, 
                'ua'        => "<span class=\"bottle-filter-link\" onClick=\"bottle_filter_stats('uas', 'ua', '{$ua}');\">{$ua}</span>",
                'bot'       => ($bot) ? 'Bot' . $friendly : '',
            ];
        }
        return $items;
    }
}