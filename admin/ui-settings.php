<?php
defined( 'ABSPATH' ) or die( 'Error' );

require_once( 'ui-list-tables.php' );


// https://rudrastyh.com/wordpress/creating-options-pages.html

class BottleSettingsUI {
    
    private $options;

    private $page = 'bottle-settings';

    private $option_name = 'bottle-settings';
    private $option_group = 'bottle-settings-group';

    private $logging_enabled;
    private $requests_enabled;
    private $object_cache_enabled;

    // throttle
    private $cats;
    private $intervals;
    private $hours;
    private $intervals_vals;

    // bot stats
    private $bot_uas;
    private $bot_intervals;
    private $bot_hours;
    private $bot_intervals_vals;
    private $bot_versions = [];   // row key => [ version => requests ], see get_stats_for_metrics()
    private $bot_types = [];      // row key => bot type key (BottleBot::bot_category), see get_stats_for_metrics()

    private $last_day_throttle_rate;

    // set once load_metrics() has run for this request
    private $metrics_loaded = false;

    public function __construct() {
        add_action( 'admin_menu',       [$this, 'add_plugin_page']);
        add_action( 'admin_init',       [$this, 'page_init'] );
        add_action( 'admin_notices',    [$this, 'page_notice'] );

        // Help Page
        // https://jeroensormani.com/how-to-add-help-tabs-in-wordpress/
        // somewhat contorted hook: prefix the page slug ('bottle-settings') with 'settings_page'
        add_action( 'admin_head-settings_page_bottle-settings',       [$this, 'add_admin_help']);

        add_action( 'admin_enqueue_scripts', [$this, 'enqueue_scripts'] );

        add_action( 'wp_ajax_bottle_requests_list_refresh',     [$this, 'ajax_requests_list_refresh'] );
        add_action( 'wp_ajax_bottle_log_list_refresh',          [$this, 'ajax_log_list_refresh'] );
        add_action( 'wp_ajax_bottle_paths_list_refresh',        [$this, 'ajax_paths_list_refresh'] );
        add_action( 'wp_ajax_bottle_ips_list_refresh',          [$this, 'ajax_ips_list_refresh'] );
        add_action( 'wp_ajax_bottle_uas_list_refresh',          [$this, 'ajax_uas_list_refresh'] );
        add_action( 'wp_ajax_bottle_stats_refresh',             [$this, 'ajax_stats_refresh'] );
        add_action( 'wp_ajax_bottle_turnstile_verify',          [$this, 'ajax_turnstile_verify'] );
        add_action( 'wp_ajax_bottle_enable_recommended',        [$this, 'ajax_enable_recommended'] );

        add_action( 'wp_ajax_bottle_stats_filter',              [$this, 'ajax_stats_filter'] );
        add_action( 'wp_ajax_bottle_reverse_lookup',            [$this, 'ajax_reverse_lookup'] );

        // dashboard widget
        add_action( 'wp_dashboard_setup', [$this, 'add_dashboard_widget'] );

        $this->init_stats();
    }

    private function init_stats() {
        // Set class property
        $this->options = get_option( $this->option_name );

        $this->logging_enabled = ($this->options) ? (array_key_exists('logging_enabled', $this->options) ? $this->options['logging_enabled'] : false) : false;
        $this->requests_enabled = ($this->options) ? (array_key_exists('logging_requests_enabled', $this->options) ? $this->options['logging_requests_enabled'] : false) : false;

        $this->object_cache_enabled = wp_using_ext_object_cache();

        // the chart data is loaded later, by load_metrics(), only where it's shown
    }

    /**
     * Load the metrics (throttle and bot activity per hour) from the hourly summary files.
     *
     * This used to run in the constructor, and this class is created on every wp-admin request:
     * every admin page, every admin-ajax.php call (other plugins, the heartbeat, and Bottle's own
     * 10-second table refresh). It costs ~100 ms and the data is only shown on Bottle's settings
     * page and in the dashboard widget, so those two call this instead. Safe to call twice.
     */
    private function load_metrics() {
        if ( $this->metrics_loaded ) {
            return;
        }
        $this->metrics_loaded = true;

        // empty defaults, so the page and widget render when logging is off or there's no data yet
        $this->cats = $this->intervals = $this->hours = $this->intervals_vals = [];
        $this->bot_uas = $this->bot_intervals = $this->bot_hours = $this->bot_intervals_vals = [];
        $this->last_day_throttle_rate = 0;

        // get metrics tab data
        if ( $this->logging_enabled ) {
            // get data for the throttle metrics
            list( $this->cats, $this->intervals, $this->hours ) = BottleAdminUtils::get_stats_for_metrics();

            // get data for the bot metrics
            list( $this->bot_uas, $this->bot_intervals, $this->bot_hours, $this->bot_versions, $this->bot_types ) = BottleAdminUtils::get_stats_for_metrics( 'bot' );

            // convert to index-based arrays
            $this->intervals_vals = array_values($this->intervals);
            $this->bot_intervals_vals = array_values($this->bot_intervals);

            // calculate last 24 hour throttle rate so we can color-code the recent throttle rate
            $total_throttled = 0;
            if ( sizeof($this->intervals_vals) >= 24 ) {
                for ( $i = sizeof($this->intervals_vals)-24; $i < sizeof($this->intervals_vals); $i++) {
                    $total_throttled += intval($this->intervals_vals[$i]['count']);
                }
            }
            $this->last_day_throttle_rate = round($total_throttled / (60*60*24),4);
        }
    }

    public function add_dashboard_widget() {
        if ( $this->logging_enabled ) {
            wp_add_dashboard_widget(
                'bottle_dashboard_widget',                          // Widget slug
                esc_html__('Bottle Throttle Metrics', 'bottle'),    // Title
                [$this, 'dashboard_widget_display_callback']        // Display function
            );
        }
    }

    public function dashboard_widget_display_callback() {
        $this->load_metrics();
        echo "
        <script>
        jQuery( document ).ready(function() {
            if ( typeof bottle_latest_rate_data !== 'undefined' ) {
                Plotly.newPlot('bottle-latest-rate', bottle_latest_rate_data, bottle_latest_rate_layout, bottle_latest_rate_config);
                bottle_bind_latest_rate_readout();
            }
        });
        </script>
        ";
        
        $this->output_throttle_actions_box();

        echo '<ul style="display: flex; flex-direction: row; gap: 10px; padding-left: 0;">';
        echo '<li>' . esc_html('View', 'bottle') . ':</li>';
        echo '<li><a href="' . esc_url(admin_url('options-general.php?page=bottle-settings#status')) . '">' . esc_html__('Status', 'bottle') . '</a></li>';
        echo '<li><a href="' . esc_url(admin_url('options-general.php?page=bottle-settings#metrics')) . '">' . esc_html__('Metrics', 'bottle') . '</a></li>';
        echo '<li><a href="' . esc_url(admin_url('options-general.php?page=bottle-settings#log')) . '">' . esc_html__('Throttle Log', 'bottle') . '</a></li>';
        echo '<li style="margin-left: auto;"><a href="' . esc_url(admin_url('options-general.php?page=bottle-settings#settings')) . '">' . esc_html__('Settings', 'bottle') . '</a></li>';
        echo '</ul>';
    }

    /**
     * Add options page
     */
    public function add_plugin_page()
    {
        // This page will be under "Settings"
        add_options_page(
            'Settings Admin', 
            esc_html__('Bottle Settings', 'bottle'), 
            'manage_options', 
            $this->page, 
            [ $this, 'create_admin_page' ]
        );
    }

    // plugin version plus the file's modification time, so browsers pick up
    // changed admin assets without waiting for a version bump
    private function asset_version( $relative_path ) {
        // @ silences the warning if the file is missing; it then falls back to the version alone
        $mtime = @filemtime( plugin_dir_path( __FILE__ ) . $relative_path );
        return $mtime ? BOTTLE_VERSION . '.' . $mtime : BOTTLE_VERSION;
    }

    public function enqueue_scripts( $hook_suffix ) {

        // avoid clobbering wordpress by checking hook suffix

        // load for dashboard and bottle settings pages only
        if ( $hook_suffix == 'index.php' or str_ends_with( $hook_suffix, 'bottle-settings' ) ) {
            wp_enqueue_style(  'bottle-style',  plugin_dir_url( __FILE__ ) . 'css/bottle-admin-style.css',  [],         $this->asset_version( 'css/bottle-admin-style.css' ) );
            wp_enqueue_script( 'bottle-plotly', plugin_dir_url( __FILE__ ) . 'js/plotly-4.1.1.min.js',      ['jquery'], BOTTLE_VERSION, ['in_footer' => true] );
        }

        // load for bottle settings page only
        if ( str_ends_with( $hook_suffix, 'bottle-settings' ) ) {
            wp_enqueue_script( 'bottle-js',     plugin_dir_url( __FILE__ ) . 'js/bottle-admin.js',          ['jquery'], $this->asset_version( 'js/bottle-admin.js' ), ['in_footer' => true] );
            wp_enqueue_script( 'bottle-ajax',   plugin_dir_url( __FILE__ ) . 'js/bottle-ajax.js',           ['jquery'], $this->asset_version( 'js/bottle-ajax.js' ), ['in_footer' => true] );
            wp_enqueue_script( 'bottle-turnstile', plugin_dir_url( __FILE__ ) . 'js/bottle-turnstile.js', ['jquery'], $this->asset_version( 'js/bottle-turnstile.js' ), ['in_footer' => true] );
            wp_localize_script( 'bottle-turnstile', 'bottleTurnstile', [
                'i18n' => [
                    'verify'          => __('Verify Turnstile', 'bottle'),
                    'loading'         => __('Loading Turnstile...', 'bottle'),
                    'rendered'        => __('Widget rendered. Waiting for the challenge to complete...', 'bottle'),
                    'no_site_key'     => __('Enter a site key first.', 'bottle'),
                    'no_secret'       => __('Site key works. Enter a secret key to verify it as well.', 'bottle'),
                    'checking_secret' => __('Site key works. Checking secret key...', 'bottle'),
                    'success'         => __('Success: the site key and secret key are valid.', 'bottle'),
                    'secret_failed'   => __('Secret key verification failed:', 'bottle'),
                    'widget_error'    => __('Turnstile widget error:', 'bottle'),
                    'expired'         => __('Token expired. Click verify to try again.', 'bottle'),
                    'script_failed'   => __('Could not load the Turnstile script from Cloudflare.', 'bottle'),
                    'request_failed'  => __('The verification request failed.', 'bottle'),
                    'test_label'      => __('Test keys', 'bottle'),
                    'hint'            => __('Checks the keys entered above with Cloudflare, before saving.', 'bottle'),
                ],
            ] );
            wp_localize_script( 'bottle-ajax', 'bottleRecommended', [
                'confirm' => __('This will enable the recommended settings (Sessions per IP Throttle, Session Rate Throttle, Request Rate per IP, Request Rate per Bot Type, 404s, Exclusions, Exclude Infrastructure IPs, Proof-of-Work, and Throttle Logging) and save them immediately. Values you have not saved yet will not be applied. Continue?', 'bottle'),
                'failed'  => __('Error: the recommended settings could not be saved.', 'bottle'),
            ] );
            wp_localize_script( 'bottle-ajax', 'bottleValueMenu', [
                'menu'          => __('Actions for this value', 'bottle'),
                'preview'       => [
                    'ip'       => __('Show throttles for this IP', 'bottle'),
                    'path'     => __('Show throttles for this path', 'bottle'),
                    'ua'       => __('Show throttles for this user agent', 'bottle'),
                    'action'   => __('Show throttles for this reason', 'bottle'),
                    'category' => __('Show throttles for this bot type', 'bottle'),
                ],
                'bot_requests'  => __('Show all requests from this bot', 'bottle'),
                'filter_here'   => __('Filter this table by it', 'bottle'),
                'filter_log'    => __('Filter the Log by it', 'bottle'),
                'copy'          => __('Copy', 'bottle'),
                'copied'        => __('Copied', 'bottle'),
                'lookup'        => [
                    'item'    => __('Look up host name', 'bottle'),
                    'busy'    => __('Looking up…', 'bottle'),
                    /* translators: %s: the host name(s) an IP address's reverse DNS gives, such as crawl-66-249-66-1.googlebot.com */
                    'found'   => __('Host name: %s', 'bottle'),
                    'none'    => __('This IP address has no host name.', 'bottle'),
                    'failed'  => __('No answer from DNS for this IP address.', 'bottle'),
                ],
                'ignore_404'    => __('Add to the 404 ignore list', 'bottle'),
                'exclude_ip'    => __('Add to excluded IP addresses', 'bottle'),
                'source'        => [
                    'throttle' => __('Throttles', 'bottle'),
                    'bots'     => __('All bot requests', 'bottle'),
                ],
                'source_title'  => [
                    'throttle' => __('Only requests Bottle throttled or blocked (the throttle log)', 'bottle'),
                    'bots'     => __('Every bot request, throttled or not (the bot log)', 'bottle'),
                ],
                'exclude'       => [ // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- a strings key, not a query argument
                    'added'   => __('Added to the excluded IP addresses. Save the settings to apply it; exclusions must be enabled.', 'bottle'),
                    'already' => __('This IP address is already excluded.', 'bottle'),
                    'missing' => __('The excluded IP addresses are not on the Settings tab.', 'bottle'),
                ],
            ] );
            wp_localize_script( 'bottle-ajax', 'bottleIgnore404', [
                'added'   => __('Added to the 404 ignore list. Save the settings to apply it.', 'bottle'),
                'already' => __('This path is already in the 404 ignore list.', 'bottle'),
                'missing' => __('The 404 ignore list is not on the Settings tab.', 'bottle'),
            ] );
        }
    }

    /**
     * Register and add settings
     */
    public function page_init()
    {

        // action=rebuild to manually rebuild the sidecars from the settings page
        // and action=ip to manually refresh the IP address lists
        // admin_init also fires for unauthenticated admin-ajax.php requests, so these expensive
        // actions are restricted to administrators on Bottle's own settings page, and need the
        // nonce carried by the links in the Maintenance help tab so another site can't trigger them.
        $action = ( isset( $_GET['action'] ) and is_string( $_GET['action'] ) ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
        if (
            in_array( $action, ['rebuild', 'ip'], true )
            and ! wp_doing_ajax()
            and isset( $_GET['page'] ) and $_GET['page'] === $this->page
            and current_user_can( 'manage_options' )
        ) {
            check_admin_referer( 'bottle-maintenance' );
            switch( $action ) {
                case 'rebuild':
                    $files = array_merge( BottleAdminUtils::get_log_files(), BottleAdminUtils::get_log_files('bot') );
                    foreach ($files as $file) {
                        BottleUtils::debug_log('building sidecar for ' . $file);
                        BottleAdminUtils::build_log_sidecar($file);
                    }
                    break;
                case 'ip':
                    BottleAdminUtils::build_ip_lists();
                    break;
            }
        }

        $s = new BottleSettings();

        register_setting(
            $this->option_group,
            $this->option_name,
            [ $this, 'sanitize' ]
        );
        
        foreach ($s->settings as $group => $group_settings) {
            add_settings_section(
                'bottle_settings_section_' . $group,    // ID
                $group_settings['name'],                // Title
                [ $this, 'print_section_info' ],        // Callback
                $this->page,                            // Page
                [
                    'description' => $group_settings['description'],
                    'key' => $group,
                    'before_section' => '<div class="bottle-settings-box"><div class="bottle-flex-header">', // note: the flex div is closed in print_section_info()
                    'after_section' => '</div>'
                ]
            );

            foreach ($group_settings['settings'] as $setting => $setting_data) {
                // saved by another setting's field (a defaultslist), not shown on its own
                if ( $setting_data['type'] === 'internal' ) {
                    continue;
                }
                add_settings_field(
                    $setting,                                       // ID
                    $setting_data['name'],                          // Title 
                    [ $this, $setting_data['type'] . '_callback' ], // Callback
                    $this->page,                                    // Page
                    'bottle_settings_section_' . $group,            // Section
                    [
                        'id' => $setting,
                        'default' => $setting_data['default'],
                        'help' => $setting_data['help'] ?? '',
                        'defaults' => $setting_data['defaults'] ?? '',
                    ]
                );
            }
        }
    }

    /**
     * a tiny helper function that allows us to keep the .pot file free of html and apply the <code></code>
     * to the string after the fact
     */
    private function format_tags($string) {
        $pattern = '/get_transient|set_transient|wp_cache_incr|REMOTE_ADDR|HTTP_X_FORWARDED_FOR/';
        return preg_replace_callback($pattern, function($match) {
            return '<code>' . $match[0] . '</code>';
        }, $string);
    }

    /**
     * Options page callback
     */
    public function create_admin_page()
    {
        // prevent errors in UI before upgrade process has completed
        defined('BOTTLE_LOGGING_ENABLED') or define('BOTTLE_LOGGING_ENABLED', false);
        defined('BOTTLE_LOGGING_REQUESTS_ENABLED') or define ('BOTTLE_LOGGING_REQUESTS_ENABLED', false);

        $this->load_metrics();

        $nonce = wp_create_nonce('bottle_nonce');
        ?>
        <div class="wrap">
            <?php if ( $this->logging_enabled ) { ?>
            <!-- log entries popup: opened by clicking an IP, user agent, reason or path in the log tables.
                 Its header stays put while the body scrolls; bottle_filter_stats() in bottle-ajax.js fills it -->
            <dialog id="bottle-filter-dialog" class="bottle-dialog" aria-labelledby="bottle-filter-dialog-title">
                <div class="bottle-dialog__inner">
                    <header class="bottle-dialog__header">
                        <?php // back to the previous preview, after previewing a value from inside the popup ?>
                        <button type="button" class="bottle-dialog__back" id="bottle-filter-dialog-back" hidden aria-label="<?php esc_attr_e('Back', 'bottle') ?>" title="<?php esc_attr_e('Back', 'bottle') ?>">
                            <span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span>
                        </button>
                        <div class="bottle-dialog__titles">
                            <?php // what the popup lists: throttles, or all bot requests (set by bottle_filter_stats) ?>
                            <span class="bottle-source" id="bottle-filter-dialog-source"></span>
                            <h2 class="bottle-dialog__title" id="bottle-filter-dialog-title"></h2>
                            <p class="bottle-dialog__meta" id="bottle-filter-dialog-meta" aria-live="polite"></p>
                            <?php // time range buttons, filled in by bottle_filter_stats() ?>
                            <div class="bottle-dialog__ranges" id="bottle-filter-dialog-ranges" role="group" aria-label="<?php esc_attr_e('Time range', 'bottle') ?>"></div>
                        </div>
                        <button type="button" class="bottle-dialog__close" data-bottle-dialog-close aria-label="<?php esc_attr_e('Close', 'bottle') ?>">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </header>
                    <div class="bottle-dialog__body">
                        <div class="bottle-dialog__state" id="bottle-filter-dialog-loading">
                            <span class="bottle-spinner large" aria-hidden="true"></span>
                            <span><?php esc_html_e('Searching the log…', 'bottle') ?></span>
                        </div>
                        <p class="bottle-dialog__state" id="bottle-filter-dialog-empty" hidden><?php esc_html_e('No matches in this time range. Try a wider one.', 'bottle') ?></p>
                        <div id="bottle-filter-dialog-data"></div>
                        <?php // shown when the search stopped before the start of the range ?>
                        <p class="bottle-dialog__more" id="bottle-filter-dialog-more" hidden>
                            <button type="button" class="button"><?php esc_html_e('Search further back', 'bottle') ?></button>
                        </p>
                    </div>
                </div>
            </dialog>
            <script type="text/javascript">
                // popup text, translated in php; wp_json_encode makes each a safe javascript string
                const bottle_filter_strings = <?php echo wp_json_encode( [
                    'time'      => __('Time', 'bottle'),
                    'ip'        => __('IP', 'bottle'),
                    'reason'    => __('Reason', 'bottle'),
                    'path'      => __('Path', 'bottle'),
                    'ua'        => __('User Agent', 'bottle'),
                    'bot'       => __('Bot', 'bottle'),
                    'bot_type'  => __('Bot type', 'bottle'),
                    'category'  => __('Bot type', 'bottle'),
                    'botrow'    => __('Bot', 'bottle'),
                    'botua'     => __('User Agent', 'bottle'),
                    'view_log'  => __('View in log', 'bottle'),
                    'throttled' => __('Throttled', 'bottle'),
                    /* translators: %s: how many of the bot requests listed were throttled */
                    'n_throttled' => __('%s throttled', 'bottle'),
                    /* translators: %s: number of matching log entries */
                    'one'       => __('%s match', 'bottle'),
                    /* translators: %s: number of matching log entries */
                    'many'      => __('%s matches', 'bottle'),
                    /* translators: %s: number of matching log entries found so far, newest first */
                    'newest'    => __('newest %s matches', 'bottle'),
                    /* translators: %s: the oldest date and time searched so far, e.g. "Nov 12, 3:14 pm" */
                    'reached'   => __('searched back to %s', 'bottle'),
                    'range_hour' => __('This hour', 'bottle'),
                    'range_day'  => __('Today', 'bottle'),
                    'range_week' => __('Last 7 days', 'bottle'),
                    'range_all'  => __('All', 'bottle'),
                    'error'     => __('The log entries could not be loaded. Close this and try again.', 'bottle'),
                ] ) ?>;
            </script>
            <?php } ?>
            <?php
            if ( $this->logging_enabled and $this->cats and $this->intervals and $this->hours ) {
            ?>
            <script type="text/javascript">

                const bottle_last_day_throttle_rate = <?php echo esc_attr($this->last_day_throttle_rate) ?>;

                // the log's own names for the rows of bottle_categories and bottle_pow_categories, in
                // the same order: a click on a heatmap cell sets the Log tab's action filter to one
                const bottle_category_actions = <?php echo wp_json_encode( array_values( array_filter( array_map( 'strval', array_keys( $this->cats ) ), function( $cat ) { return $cat != 'PoW_solved'; } ) ) ) ?>;
                const bottle_pow_category_actions = <?php echo wp_json_encode( array_values( array_filter( array_map( 'strval', array_keys( $this->cats ) ), function( $cat ) { return $cat == 'PoW_solved'; } ) ) ) ?>;

                const bottle_categories = [
                    <?php
                    $filtered = array_filter($this->cats, function($cat) {
                        return $cat != 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        // the reason's name, as on the Log tab without its action (every row here is a
                        // throttle, and 404s can be either). A code without a name is shown capitalized
                        $new = BottleAdminUtils::reason_name( $cat );
                        if ( $new === '' ) {
                            $new = ucwords( str_replace( '_', ' ', (string) $cat ) );
                        }
                        echo wp_json_encode( esc_html($new) ) . ',';
                    }
                    ?>
                ];

                const bottle_pow_categories = [
                    <?php
                    $filtered = array_filter($this->cats, function($cat) {
                        return $cat == 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        $new = str_replace('_', ' ', $cat);
                        // two layers of escaping: esc_html() because plotly draws labels as html, then
                        // wp_json_encode() turns the result into a safe, quoted javascript string
                        echo wp_json_encode( esc_html($new) ) . ',';
                    }
                    ?>
                ];

                const bottle_interval_data = [
                    <?php
                    foreach ($this->hours as $hour) {
                        echo wp_json_encode( esc_html($this->intervals[$hour]['adj_date']) ) . ',';
                    }
                    ?>
                ];

                const bottle_multi = [
<?php
                    $filtered = array_filter($this->cats, function($cat) {
                        return $cat != 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        echo '[';
                        foreach ($this->intervals as $item) {
                            if (array_key_exists($cat, $item)) {
                                // (int): the counts go straight into javascript, so only ever print a number
                                echo (int) $item[$cat] . ",";
                            } else {
                                echo "0,";
                            }
                        }
                        echo '],' . PHP_EOL;
                    }
                    ?>
                ];
                const bottle_pow_multi = [
                    <?php
                    $filtered = array_filter($this->cats, function($cat) {
                        return $cat == 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        echo '[';
                        foreach ($this->intervals as $item) {
                            if (array_key_exists($cat, $item)) {
                                echo (int) $item[$cat] . ",";
                            } else {
                                echo "0,";
                            }
                        }
                        echo '],' . PHP_EOL;
                    }
                    ?>
                ];

                <?php // array_search() returns the position (which can be 0) or false, so it's tested with `!== false`
                $show_pow_chart = array_search( 'PoW_solved', array_keys($this->cats) ); ?>
                // drawn by bottle_draw_heatmap() in bottle-ajax.js: binned one-hue scales with an html legend
                const bottle_heatmap_spec = {
                    el: 'bottle-heatmap',
                    legend: 'bottle-heatmap-legend',
                    x: bottle_interval_data,
                    rows: [
                        <?php if ( $show_pow_chart !== false ) { ?>
                        {
                            y: bottle_pow_categories,
                            z: bottle_pow_multi,
                            ramp: 'green',
                            label: <?php echo wp_json_encode( __('Proof-of-work solved per hour', 'bottle') ) ?>,
                            noun: <?php echo wp_json_encode( __('solved', 'bottle') ) ?>,
                            actions: bottle_pow_category_actions,
                            log: true,
                        },
                        <?php } ?>
                        {
                            y: bottle_categories,
                            z: bottle_multi,
                            ramp: 'fiery',
                            label: <?php echo wp_json_encode( __('Throttle actions per hour', 'bottle') ) ?>,
                            noun: <?php echo wp_json_encode( __('throttle actions', 'bottle') ) ?>,
                            actions: bottle_category_actions,
                            log: true, // a click on a cell opens the Log tab at that hour and action
                        },
                    ],
                };
                const bottle_config = {
                    responsive: true,
                    displayModeBar: false,
                }
            </script>
            <?php
            } /* end metrics */

            if ( $this->logging_enabled and $this->bot_uas and $this->bot_intervals and $this->bot_hours ) {
            ?>
            <script type="text/javascript">

                // used for hover
                const bottle_bot_categories = [
                    <?php
                    foreach ($this->bot_uas as $cat => $count) {
                        $new = str_replace('_', ' ', $cat);
                        $vpos = strpos($new, '::verified');
                        $upos = strpos($new, '::unverified');
                        // the real versions behind the row (its key shows them as "*"), with requests each
                        $versions = '';
                        if ( ! empty( $this->bot_versions[ $cat ] ) ) {
                            $list = [];
                            foreach ( $this->bot_versions[ $cat ] as $version => $n ) {
                                $list[] = $version . ' (' . number_format_i18n( $n ) . ')';
                            }
                            /* translators: %s: list of version numbers, each with its request count */
                            $versions = ' · ' . sprintf( _n( 'version %s', 'versions %s', count( $list ), 'bottle' ), implode( ', ', $list ) );
                        }
                        if ( $vpos !== false ) {
                            echo wp_json_encode( esc_html__('Verified', 'bottle') . ': ' . esc_html(substr($new, 0, $vpos) . $versions) ) . ',';
                        } else if ( $upos !== false ) {
                            echo wp_json_encode( esc_html__('Not Verified', 'bottle') . ': ' . esc_html(substr($new, 0, $upos) . $versions) ) . ',';
                        } else {
                            echo wp_json_encode( esc_html($new . $versions) ) . ',';
                        }
                    }
                    ?>
                ];

                // used for shorter y axis labels
                const bottle_bot_ticktext = [
                    <?php
                    foreach ($this->bot_uas as $cat => $count) {
                        $new = $cat;

                        // get_stats_for_metrics was modified to collapse UAs of known bots
                        // so we could reduce the number of bot metrics chart rows
                        // thus friendly name may be passed through already, and if so,
                        // no need to call it again. If so, we need to remove 
                        // the trailing ::[un]verified bit.
                        $pos = strpos($new, '::');
                        if ($pos) {
                            $new = substr($new, 0, $pos);
                        } else {
                            $new = BottleBot::bot_friendly_name($cat);
                        }

                        $new = (strlen($new) > 30) ? substr($new,0,30) . '...' : $new;
                        // the most used version after the name ("WordPress 7.2-beta3"), and "+2" when
                        // the row has more; all of them are in the tooltip
                        if ( ! empty( $this->bot_versions[ $cat ] ) ) {
                            $list = array_keys( $this->bot_versions[ $cat ] );
                            $new .= ' ' . $list[0] . ( count( $list ) > 1 ? ' +' . ( count( $list ) - 1 ) : '' );
                        }
                        // the bot name is escaped; the coloured "verified"/"unverified" markup around
                        // it is fixed html that plotly renders in the row label
                        if ( str_ends_with($cat, '::verified') ) {
                            echo wp_json_encode( esc_html($new) . ' <span style="color:#5b6573">&#183;</span> <span style="color:#276d27"><b>' . esc_html__('verified', 'bottle') . '</b></span>' ) . ',';
                        } else if ( str_ends_with($cat, '::unverified') ) {
                            echo wp_json_encode( esc_html($new) . ' <span style="color:#5b6573">&#183;</span> <span style="color:darkorange"><b>' . esc_html__('unverified', 'bottle') . '</b></span>' ) . ',';
                        } else {
                            echo wp_json_encode( esc_html($new) ) . ',';
                        }
                    }
                    ?>
                ];

                <?php
                // the bot type of each row: its icon beside the row label, and the full tag in the
                // tooltip. Both are fixed markup built from the type key, never the user agent
                $bottle_row_icons = $bottle_row_tags = [];
                foreach ( $this->bot_uas as $cat => $count ) {
                    $bottle_type = (string) ( $this->bot_types[ $cat ] ?? '' );
                    $bottle_row_icons[] = BottleAdminUtils::category_icon_uri( $bottle_type );
                    $bottle_row_tags[]  = BottleAdminUtils::category_tag( $bottle_type, false );
                }
                ?>
                const bottle_bot_row_icons = <?php echo wp_json_encode( $bottle_row_icons ) ?>;
                const bottle_bot_row_tags = <?php echo wp_json_encode( $bottle_row_tags ) ?>;

                const bottle_bot_interval_data = [
                    <?php
                    foreach ($this->bot_hours as $hour) {
                        echo wp_json_encode( esc_html($this->bot_intervals[$hour]['adj_date']) ) . ',';
                    }
                    ?>
                ];

                const bottle_bot_multi = [
<?php
                    foreach ($this->bot_uas as $cat => $count) {
                        echo '[';
                        foreach ($this->bot_intervals as $item) {
                            if (array_key_exists($cat, $item)) {
                                echo (int) $item[$cat] . ",";
                            } else {
                                echo "0,";
                            }
                        }
                        echo '],' . PHP_EOL;
                    }
                    ?>
                ];

                // drawn by bottle_draw_heatmap() in bottle-ajax.js
                const bottle_bot_heatmap_spec = {
                    el: 'bottle-bot-heatmap',
                    legend: 'bottle-bot-heatmap-legend',
                    x: bottle_bot_interval_data,
                    rows: [
                        {
                            y: bottle_bot_categories,
                            ticktext: bottle_bot_ticktext,
                            icons: bottle_bot_row_icons,
                            tags: bottle_bot_row_tags,
                            z: bottle_bot_multi,
                            ramp: 'blue',
                            label: <?php echo wp_json_encode( __('Bot requests per hour', 'bottle') ) ?>,
                            noun: <?php echo wp_json_encode( __('bot requests', 'bottle') ) ?>,
                            // each row's key (BottleAdminUtils::bot_row_key): a click on a cell lists
                            // that row's requests in that hour, from the bot log
                            keys: <?php echo wp_json_encode( array_map( 'strval', array_keys( $this->bot_uas ) ), JSON_HEX_TAG | JSON_HEX_AMP ) ?>,
                            popup: true,
                        },
                    ],
                };
            </script>
            <?php
            } /* end bot metrics */
            ?>
            <header class="bottle-header">
                <div class="bottle-header__brand">
                    <h1 class="screen-reader-text"><?php esc_html_e('Bottle', 'bottle') ?></h1>
                    <pre class="bottle-logo" aria-hidden="true">
██████╗  ██████╗ ████████╗████████╗██╗     ███████╗
██╔══██╗██╔═══██╗╚══██╔══╝╚══██╔══╝██║     ██╔════╝
██████╔╝██║   ██║   ██║      ██║   ██║     █████╗  
██╔══██╗██║   ██║   ██║      ██║   ██║     ██╔══╝  
██████╔╝╚██████╔╝   ██║      ██║   ███████╗███████╗
╚═════╝  ╚═════╝    ╚═╝      ╚═╝   ╚══════╝╚══════╝
                    </pre>
                    <div class="bottle-header__tagline"><?php esc_html_e('Bot throttling and request protection for WordPress', 'bottle') ?></div>
                </div>

                <nav class="bottle-tabs" aria-label="<?php esc_attr_e('Bottle sections', 'bottle') ?>">
                    <div class="bottle-tabs__pills">
                        <button class="bottle-btn active" data-id="status"><?php esc_html_e('Status', 'bottle') ?></button>
                        <button class="bottle-btn" data-id="settings"><?php esc_html_e('Settings', 'bottle') ?></button>
                        <?php if ( $this->requests_enabled ) { ?>
                        <button class="bottle-btn" data-id="requests"><?php esc_html_e('Requests', 'bottle') ?></button>
                        <?php } ?>
                        <?php if ( $this->logging_enabled ) { ?>
                        <button class="bottle-btn" data-id="metrics"><?php esc_html_e('Metrics', 'bottle') ?></button>
                        <button class="bottle-btn" data-id="log"><?php esc_html_e('Log', 'bottle') ?></button>
                        <button class="bottle-btn" data-id="uas"><?php esc_html_e('UAs', 'bottle') ?></button>
                        <button class="bottle-btn" data-id="paths"><?php esc_html_e('Paths', 'bottle') ?></button>
                        <button class="bottle-btn" data-id="ips"><?php esc_html_e('IPs', 'bottle') ?></button>
                        <?php } ?>
                        <button class="bottle-btn" data-id="docs"><?php esc_html_e('Docs', 'bottle') ?></button>
                    </div>
                </nav>
            </header>
            <hr class="wp-header-end">

            <div class="bottle-tabs__panels">

                <div class="active" id="status">

                    <?php
                    $s = new BottleSettings();
                    $s->load_settings();
                    $enabled = $s->get_enabled_settings();

                    // protections are the enabled throttle tests; logging and exclusions are not protections
                    $protections = $enabled ? array_values( array_filter( $enabled, function( $option ) {
                        return ! str_starts_with( $option, 'logging_' ) and $option != 'exclude_matching_enabled';
                    } ) ) : [];

                    $mu_loaded = defined('BOTTLE_PIPELINE_LOADED');

                    $cron = new BottleCron();
                    $cron_restarted = false;
                    if ( ! $cron->is_cron_scheduled() ) {
                        // a backstop in case the cron is accidentally deleted or
                        // scheduling fails
                        $cron->cron_activation();
                        $cron_restarted = true;
                    }
                    $cron_ok = $cron->is_cron_scheduled();

                    $client_ip = BottleUtils::get_the_user_ip();

                    // overall posture: critical problems stop protection, warnings reduce it
                    if ( ! $mu_loaded or ! $protections or ! $client_ip ) {
                        $posture = 'critical';
                    } elseif ( ! $cron_ok or ! $this->object_cache_enabled ) {
                        $posture = 'warning';
                    } else {
                        $posture = 'ok';
                    }

                    $posture_title = [
                        'ok'       => esc_html__('Protection active', 'bottle'),
                        'warning'  => esc_html__('Protection active, attention needed', 'bottle'),
                        'critical' => esc_html__('Site not protected', 'bottle'),
                    ];
                    $posture_desc = [
                        'ok'       => esc_html__('Bottle is inspecting incoming requests and throttling abusive traffic. All system checks passed.', 'bottle'),
                        'warning'  => esc_html__('Bottle is throttling traffic, but one or more system checks need attention. Review the system checks below.', 'bottle'),
                        'critical' => $protections
                            ? esc_html__('Bottle cannot protect this site until the failed system checks below are resolved.', 'bottle')
                            : esc_html__('Bottle is not running. Please configure some settings.', 'bottle'),
                    ];
                    ?>

                    <section class="bottle-hero is-<?php echo esc_attr($posture) ?>" aria-labelledby="bottle-hero-title">
                        <div class="bottle-hero__icon" aria-hidden="true">
                            <?php if ( $posture == 'critical' ) { ?>
                            <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M12 8v5"/><path d="M12 16.5v.01"/></svg>
                            <?php } else { ?>
                            <svg viewBox="0 0 24 24" width="30" height="30" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l8 3v6c0 4.5-3.4 8.3-8 9-4.6-.7-8-4.5-8-9V6l8-3z"/><path d="M8.5 12.2l2.4 2.4 4.6-4.8"/></svg>
                            <?php } ?>
                        </div>
                        <div class="bottle-hero__body">
                            <div class="bottle-eyebrow">
                                <?php esc_html_e('Bottle Status', 'bottle') ?>
                                <div id="bottle-status-spinner" class="bottle-spinner" style="display: none;"></div>
                            </div>
                            <h2 id="bottle-hero-title" class="bottle-hero__title"><?php echo $posture_title[$posture]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html__() above ?></h2>
                            <p class="bottle-hero__desc"><?php echo $posture_desc[$posture]; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html__() above ?></p>
                        </div>
                        <dl class="bottle-hero__meta">
                            <div>
                                <dt><?php esc_html_e('Active protections', 'bottle') ?></dt>
                                <dd><?php echo esc_html( number_format_i18n( sizeof($protections) ) ) ?></dd>
                            </div>
                            <div>
                                <dt><?php esc_html_e('Activity logging', 'bottle') ?></dt>
                                <dd><?php $this->logging_enabled ? esc_html_e('On', 'bottle') : esc_html_e('Off', 'bottle') ?></dd>
                            </div>
                            <div>
                                <dt><?php esc_html_e('Version', 'bottle') ?></dt>
                                <dd><?php echo esc_html(BOTTLE_VERSION) ?></dd>
                            </div>
                        </dl>
                    </section>

                    <?php if ( $this->logging_enabled ) {
                        $this->output_throttle_actions_box( true );
                    } else { ?>
                    <section class="bottle-card bottle-card--muted">
                        <div class="bottle-card__header">
                            <h3 class="bottle-card__title"><?php esc_html_e('Throttle activity', 'bottle') ?></h3>
                        </div>
                        <p class="bottle-card__note">
                            <?php esc_html_e('Activity monitoring is off. Enable "Logging Enabled" on the Settings tab to see live throttle metrics here.', 'bottle') ?>
                        </p>
                    </section>
                    <?php } ?>

                    <section class="bottle-card" aria-labelledby="bottle-checks-title">
                        <div class="bottle-card__header">
                            <h3 id="bottle-checks-title" class="bottle-card__title"><?php esc_html_e('System checks', 'bottle') ?></h3>
                        </div>
                        <ul class="bottle-checks">

                            <li class="bottle-check">
                                <div class="bottle-check__main">
                                    <div class="bottle-check__label"><?php esc_html_e('Must-Use Plugin', 'bottle') ?></div>
                                    <div class="bottle-check__detail">
                                        <?php if ( $mu_loaded ) {
                                            esc_html_e('Request pipeline loads before other plugins, so throttling happens as early as possible.', 'bottle');
                                        } else {
                                            esc_html_e('Important: Bottle is not installed properly. The Bottle Must-Use Plugin is not running.', 'bottle');
                                            if ( ! file_exists( WPMU_PLUGIN_DIR ) ) {
                                                echo '<br />';
                                                esc_html_e('The Must-Use plugin directory does not exist: ', 'bottle');
                                                echo '<code>' . esc_html(WPMU_PLUGIN_DIR) . '</code>';
                                            }
                                            if ( ! file_exists( WPMU_PLUGIN_DIR . '/__bottle-mu.php' ) ) {
                                                echo '<br />';
                                                esc_html_e('The Bottle Must-Use plugin file does not exist: ', 'bottle');
                                                echo '<code>' . esc_html(WPMU_PLUGIN_DIR) . '/__bottle-mu.php' . '</code>';
                                            }
                                        } ?>
                                    </div>
                                </div>
                                <?php if ( $mu_loaded ) { ?>
                                <span class="bottle-pill is-ok"><?php esc_html_e('Loaded', 'bottle') ?></span>
                                <?php } else { ?>
                                <span class="bottle-pill is-critical"><?php esc_html_e('Not Loaded', 'bottle') ?></span>
                                <?php } ?>
                            </li>

                            <li class="bottle-check">
                                <div class="bottle-check__main">
                                    <div class="bottle-check__label"><?php esc_html_e('Object Cache', 'bottle') ?></div>
                                    <div class="bottle-check__detail">
                                        <?php if ( $this->object_cache_enabled ) {
                                            esc_html_e('A persistent object cache is in use for fast, atomic request counting.', 'bottle');
                                        } else {
                                            esc_html_e('Important: an object cache such as Redis is recommended for performance.', 'bottle');
                                        } ?>
                                    </div>
                                </div>
                                <?php if ( $this->object_cache_enabled ) { ?>
                                <span class="bottle-pill is-ok"><?php esc_html_e('Enabled', 'bottle') ?></span>
                                <?php } else { ?>
                                <span class="bottle-pill is-warning"><?php esc_html_e('Disabled', 'bottle') ?></span>
                                <?php } ?>
                            </li>

                            <li class="bottle-check">
                                <div class="bottle-check__main">
                                    <div class="bottle-check__label"><?php esc_html_e('Cron Status', 'bottle') ?></div>
                                    <div class="bottle-check__detail">
                                        <?php if ( $cron_ok and $cron_restarted ) {
                                            esc_html_e('Bottle cron was not running and has been re-enabled.', 'bottle');
                                        } elseif ( $cron_ok ) {
                                            esc_html_e('Scheduled maintenance is running.', 'bottle');
                                        } else {
                                            esc_html_e('Important: the Bottle cron is not enabled.', 'bottle');
                                        } ?>
                                    </div>
                                </div>
                                <?php if ( $cron_ok ) { ?>
                                <span class="bottle-pill is-ok"><?php esc_html_e('Enabled', 'bottle') ?></span>
                                <?php } else { ?>
                                <span class="bottle-pill is-warning"><?php esc_html_e('Disabled', 'bottle') ?></span>
                                <?php } ?>
                            </li>

                            <li class="bottle-check">
                                <div class="bottle-check__main">
                                    <div class="bottle-check__label">
                                        <?php esc_html_e('Client IP Address', 'bottle') ?>
                                        <code class="bottle-check__ip"><?php echo $client_ip ? esc_html($client_ip) : '&mdash;'; ?></code>
                                    </div>
                                    <div class="bottle-check__detail">
                                        <?php echo $this->format_tags( esc_html__( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_tags() only wraps fixed words in <code> around the escaped text
                                            "The client IP address is displayed to make sure Bottle can appropriately perform its measurement on the correct IP. When a website is configured behind a proxy, Bottle relies on both REMOTE_ADDR and HTTP_X_FORWARDED_FOR to identify a connecting client's IP address. If this IP address is blank or incorrect, do not enable Bottle, and please review your site's configuration. Bottle does not rely solely on HTTP_X_FORWARDED_FOR because it can be easily spoofed."
                                        , 'bottle')) ?>
                                    </div>
                                </div>
                                <?php if ( $client_ip ) { ?>
                                <span class="bottle-pill is-neutral"><?php esc_html_e('Verify', 'bottle') ?></span>
                                <?php } else { ?>
                                <span class="bottle-pill is-critical"><?php esc_html_e('Not Detected', 'bottle') ?></span>
                                <?php } ?>
                            </li>

                        </ul>
                    </section>

                </div>

                <div class="" id="settings">
                    <?php $this->output_panel_header( [
                        'tab'     => 'settings',
                        'eyebrow' => __('Configuration', 'bottle'),
                        'title'   => __('Bottle Settings', 'bottle'),
                        'desc'    => __('Enable and tune each throttle below. Changes take effect for new requests as soon as they are saved.', 'bottle'),
                        'actions' => '<button type="button" class="button button-secondary" id="bottle-enable-recommended">' . esc_html__('Enable Recommended Defaults', 'bottle') . '</button>',
                    ] ); ?>

                    <form method="post" action="options.php">
                    <?php
                        // This prints out all hidden setting fields
                        wp_nonce_field( 'bottle-nonce', 'bottle-nonce' );
                        // no settings_errors() here: WordPress already shows every settings message
                        // (wp-admin/options-head.php) at the top of each page under Settings, so
                        // showing this page's messages again here listed each error twice
                        settings_fields( $this->option_group );
                        do_settings_sections( $this->page );
                        submit_button(); 
                    ?>
                    </form>
                </div>

                <div class="" id="docs">
                    <?php $this->output_panel_header( [
                        'tab'     => 'docs',
                        'eyebrow' => __('Reference', 'bottle'),
                        'title'   => __('Documentation', 'bottle'),
                        'desc'    => __('Notes for running Bottle alongside caching layers and other infrastructure.', 'bottle'),
                    ] ); ?>
                    <div class="bottle-settings-box">
                        <h2>Varnish</h2>
                        <p>
                        <?php esc_html_e(
                            "To use Bottle in a varnish cache configuration, adjustments must be made to the vcl to pass the bottle cookies to and from the backend without impacting the hash algorithm so that varnish will continue to cache static pages. Without implementing this, every static page request made to a varnish-cached site will break through the cache due to the set-cookie being performed on each response. While this provides the throttling benefits of Bottle, it negates the benefits of using varnish. With this adjustment, we allow varnish to take on all traffic, and only requests for non-cached pages will head to the backend and will filter through Bottle. This is useful in a situation where a large volume of 404 requests are being made, or when a site has a very large number of uncached pages."
                        , 'bottle') ?>
                        </p>
                        <p>
                            <a href="https://www.varnish-software.com/developers/tutorials/configuring-varnish-wordpress\" target="_blank">Sample WordPress VCL</a>
                        </p>
<pre>
sub vcl_recv {

    #### additional rules above ####

<mark>    # -- preserve cookies for bottle

    # clear any non-bottle cookies
    set req.http.Cookie = ";" + req.http.Cookie;
    set req.http.Cookie = regsuball(req.http.Cookie, "; +", ";");
    set req.http.Cookie = regsuball(req.http.Cookie, ";(_bottle_token|_bottle_pow)=", "; \1=");
    set req.http.Cookie = regsuball(req.http.Cookie, ";[^ ][^;]*", "");
    set req.http.Cookie = regsuball(req.http.Cookie, "^[; ]+|[; ]+$", "");

    # save the cookies before the built-in vcl_recv
    set req.http.Cookie-Backup = req.http.Cookie;
    unset req.http.Cookie;

    # -- end preserve for bottle
</mark>

    # Remove any cookies left
    unset req.http.Cookie;
    return(hash);
}

sub vcl_hash {

<mark>    # -- restore bottle backed up cookie

    if (req.http.Cookie-Backup) {
      # restore the cookies before the lookup if any
      set req.http.Cookie = req.http.Cookie-Backup;
      unset req.http.Cookie-Backup;
    }

    # -- end bottle restore
</mark>

    if(req.http.X-Forwarded-Proto) {
        # Create cache variations depending on the request protocol       
        hash_data(req.http.X-Forwarded-Proto);
    }
}

sub vcl_backend_response {

    #### additional rules above ####

<mark>    # -- preserve set cookie for bottle

    if (beresp.http.Set-Cookie) {

      # case insentive match (?i)
      if (beresp.http.Set-Cookie ~ "((?i)^|;[\s]+)((?!_bottle_token|_bottle_pow|expires|max-age|domain|path|secure|httponly|samesite).*?)=") {
        # non-bottle set cookies found, so cannot cache
        set beresp.http.x-bottle = "false"; # debug
      } else {
        # exclusively bottle found
        set beresp.http.x-bottle = "true"; # debug
        set beresp.http.Set-Backup = beresp.http.Set-Cookie;
        unset beresp.http.Set-Cookie;
      }
      
    }

    # -- end preserve set cookie for bottle

</mark>

    if (beresp.http.Set-Cookie) {
        set beresp.http.X-Cacheable = "NO:Got Cookies";
    } elseif(beresp.http.Cache-Control ~ "private") {
        set beresp.http.X-Cacheable = "NO:Cache-Control=private";
    }
}

sub vcl_deliver {

<mark>    # -- bottle restore set cookie

    set resp.http.Obj-Hits = obj.hits; # debug
    set resp.http.Seen-Cookie = req.http.Cookie; # debug
    if (resp.http.Set-Backup) {
      set resp.http.Set-Cookie = resp.http.Set-Backup;
      unset resp.http.Set-Backup;
    }

    # -- end bottle restore
</mark>

    # Debug header
    if(req.http.X-Cacheable) {
        set resp.http.X-Cacheable = req.http.X-Cacheable;    
    } elseif(obj.uncacheable) {
        if(!resp.http.X-Cacheable) {
            set resp.http.X-Cacheable = "NO:UNCACHEABLE";        
        }
    } elseif(!resp.http.X-Cacheable) {
        set resp.http.X-Cacheable = "YES";
    }
    
    # Cleanup of headers
    unset resp.http.x-url;
    unset resp.http.x-host;    
}
</pre>
                    </div>
                </div>

                <div class="" id="requests">
                    <?php $this->output_panel_header( [
                        'tab'     => 'requests',
                        'eyebrow' => __('Debugging', 'bottle'),
                        'title'   => __('Requests', 'bottle'),
                        'source'  => 'traffic',
                        'desc'    => __(
                            "This is a live view of all requests to WordPress. Its purpose is to help you to configure Bottle's throttle settings. Once configured, please disable the \"Request Logging Enabled\" setting, as this feature writes each request to a log file. Each of the tests under Exclude, Session, and Request correspond to settings. Each can be enabled or disabled."
                        , 'bottle'),
                        'live'    => true,
                    ] ); ?>
                    <?php
                    if ( $this->requests_enabled ) {
                        $table = new Bottle_Requests_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

                <div class="" id="metrics">
                    <?php $this->output_panel_header( [
                        'tab'     => 'metrics',
                        'eyebrow' => __('Activity', 'bottle'),
                        'title'   => __('Metrics', 'bottle'),
                        'desc'    => __('Hourly heatmaps of what Bottle throttled (from the throttle log) and of all bot requests, throttled or not (from the bot log).', 'bottle'),
                    ] ); ?>

                    <div class="bottle-settings-box">
                        <h2>
                            <?php esc_html_e('Throttle Metrics', 'bottle') ?><?php echo self::source_badge( 'throttle' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup, escaped in source_badge() ?>
                            <!--<div id="bottle-metrics-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>-->
                        </h2>
                        <p>
                            <?php esc_html_e(
                                "This is a heatmap showing the throttle actions performed by Bottle, grouped hourly."
                            , 'bottle') ?>
                        </p>
                        <div class="bottle-heat-legend" id="bottle-heatmap-legend"></div>
                        <div id="bottle-heatmap"></div>
                    </div>

                    <div class="bottle-settings-box">
                        <h2>
                            <?php esc_html_e('Bot Metrics', 'bottle') ?><?php echo self::source_badge( 'bots' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup, escaped in source_badge() ?>
                        </h2>
                        <p>
                            <?php esc_html_e(
                                "This is a heatmap showing all bot requests, throttled or not, grouped hourly. Note that malicious bots will likely forge their user agent. Bots for which Bottle has verified the IP address will be indicated as \"Verified\". Those indicated as \"Not Verified\" are bots which may be forging their user agent."
                            , 'bottle') ?>
                        </p>
                        <div class="bottle-heat-legend" id="bottle-bot-heatmap-legend"></div>
                        <div id="bottle-bot-heatmap"></div>
                    </div>
                </div>

                <div class="" id="log">
                    <?php $this->output_panel_header( [
                        'tab'     => 'log',
                        'eyebrow' => __('Activity', 'bottle'),
                        'title'   => __('Throttle Log', 'bottle'),
                        'source'  => 'throttle',
                        'desc'    => __(
                            "This is a live view of all throttle-related actions taken by Bottle (last 1000 throttle log entries). It is not a view of all requests. An all requests view can be enabled for configuration/debugging purposes by enabling \"Request Logging Enabled.\" The actions logged here are Throttle or proof-of-work (PoW), if enabled."
                        , 'bottle'),
                        'live'    => true,
                    ] ); ?>
                    <?php
                    if ( $this->logging_enabled ) {
                        $table = new Bottle_Throttle_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

                <div class="" id="uas">
                    <?php $this->output_panel_header( [
                        'tab'     => 'uas',
                        'eyebrow' => __('Activity', 'bottle'),
                        'title'   => __('Throttled UAs', 'bottle'),
                        'source'  => 'throttle',
                        'desc'    => __("This is a live view of all throttled User Agents (last 1000 throttle log entries).", 'bottle'),
                        'live'    => true,
                    ] ); ?>
                    <?php
                    if ( $this->logging_enabled ) {
                        $table = new Bottle_UAs_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

                <div class="" id="paths">
                    <?php $this->output_panel_header( [
                        'tab'     => 'paths',
                        'eyebrow' => __('Activity', 'bottle'),
                        'title'   => __('Throttled Paths', 'bottle'),
                        'source'  => 'throttle',
                        'desc'    => __("This is a live view of all throttled paths (last 1000 throttle log entries).", 'bottle'),
                        'live'    => true,
                    ] ); ?>
                    <?php
                    if ( $this->logging_enabled ) {
                        $table = new Bottle_Paths_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>
                
                <div class="" id="ips">
                    <?php $this->output_panel_header( [
                        'tab'     => 'ips',
                        'eyebrow' => __('Activity', 'bottle'),
                        'title'   => __('Throttled IPs', 'bottle'),
                        'source'  => 'throttle',
                        'desc'    => __("This is a live view of all throttled IPs (last 1000 throttle log entries).", 'bottle'),
                        'live'    => true,
                    ] ); ?>
                    <?php
                    if ( $this->logging_enabled ) {
                        $table = new Bottle_IPs_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

            </div>
        </div>
        <?php
    }

    /**
     * Shared heading for each tab panel: a label row (holding the tab's ajax spinner at a
     * fixed height so it never shifts the layout), title, description, and an optional
     * right-hand area for a "Live" indicator or action buttons.
     *
     * $args: tab (spinner id suffix), eyebrow, title, desc (plain text), live (bool),
     *        actions (trusted, pre-escaped html)
     */
    /**
     * Which data a panel shows: 'throttle' (only what Bottle throttled or blocked: the throttle
     * log), 'traffic' (every request: the request tracking log) or 'bots' (every bot request: the
     * bot log). Throttle data is orange, informational traffic data blue, everywhere it appears.
     */
    private static function source_badge( $source ) {
        $sources = [
            'throttle' => [ __('Throttles', 'bottle'), __('Only requests Bottle throttled or blocked (the throttle log)', 'bottle') ],
            'traffic'  => [ __('All requests', 'bottle'), __('Every request, throttled or not (the request tracking log)', 'bottle') ],
            'bots'     => [ __('All bot requests', 'bottle'), __('Every bot request, throttled or not (the bot log)', 'bottle') ],
        ];
        if ( ! isset( $sources[ $source ] ) ) {
            return '';
        }
        return sprintf(
            '<span class="bottle-source bottle-source--%s" title="%s">%s</span>',
            esc_attr( $source ),
            esc_attr( $sources[ $source ][1] ),
            esc_html( $sources[ $source ][0] )
        );
    }

    private function output_panel_header( $args ) {
        $args = wp_parse_args( $args, [ 'tab' => '', 'eyebrow' => '', 'title' => '', 'desc' => '', 'live' => false, 'actions' => '', 'source' => '' ] );
        $title_id = 'bottle-' . $args['tab'] . '-title';
        ?>
        <header class="bottle-panel-header" aria-labelledby="<?php echo esc_attr($title_id) ?>">
            <div class="bottle-panel-header__text">
                <div class="bottle-eyebrow">
                    <?php echo esc_html( $args['eyebrow'] ) ?>
                    <?php if ( $args['tab'] ) { ?>
                    <div id="bottle-<?php echo esc_attr($args['tab']) ?>-spinner" class="bottle-spinner" style="display: none;"></div>
                    <?php } ?>
                </div>
                <h2 id="<?php echo esc_attr($title_id) ?>" class="bottle-panel-header__title"><?php echo esc_html( $args['title'] ) ?><?php echo self::source_badge( $args['source'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup, escaped in source_badge() ?></h2>
                <?php if ( $args['desc'] ) { ?>
                <p class="bottle-panel-header__desc"><?php echo esc_html( $args['desc'] ) ?></p>
                <?php } ?>
            </div>
            <?php if ( $args['live'] or $args['actions'] ) { ?>
            <div class="bottle-panel-header__actions">
                <?php if ( $args['live'] ) { ?>
                <span class="bottle-live" role="status"
                    title="<?php esc_attr_e('Refreshes every 10 seconds', 'bottle') ?>"
                    data-live="<?php esc_attr_e('Live', 'bottle') ?>"
                    data-live-title="<?php esc_attr_e('Refreshes every 10 seconds', 'bottle') ?>"
                    data-paused="<?php esc_attr_e('Paused', 'bottle') ?>"
                    data-paused-title="<?php esc_attr_e('Auto-refresh is paused while viewing another page or an expanded row. Click Resume to go back to the live view.', 'bottle') ?>"
                    data-paused-manual-title="<?php esc_attr_e('Auto-refresh is paused. Click Resume to start it again.', 'bottle') ?>"
                ><?php esc_html_e('Live', 'bottle') ?></span>
                <?php // pauses this tab's auto-refresh so the rows hold still while being read (bottle-ajax.js) ?>
                <button type="button" class="button button-small bottle-live-toggle" aria-pressed="false"
                    data-pause="<?php esc_attr_e('Pause', 'bottle') ?>"
                    data-resume="<?php esc_attr_e('Resume', 'bottle') ?>"
                    data-pause-title="<?php esc_attr_e('Pause auto-refresh', 'bottle') ?>"
                    data-resume-title="<?php esc_attr_e('Resume auto-refresh', 'bottle') ?>"
                    title="<?php esc_attr_e('Pause auto-refresh', 'bottle') ?>"
                ><span class="dashicons dashicons-controls-pause" aria-hidden="true"></span><span class="bottle-live-toggle__label"><?php esc_html_e('Pause', 'bottle') ?></span></button>
                <?php } ?>
                <?php echo $args['actions']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup built by the caller with escaped values ?>
            </div>
            <?php } ?>
        </header>
        <?php
    }

    public function output_throttle_actions_box( $is_settings = false ) {
        if ( $this->logging_enabled ) {
            $stats_arr = $this->get_stats();
            $display_stats = ($stats_arr['last']) ? '' : 'none';
            $this->output_js_latest_rate();
        ?>

        <?php if ( $is_settings ) { ?>
        <section class="bottle-card" aria-labelledby="bottle-activity-title">
            <div class="bottle-card__header">
                <h3 id="bottle-activity-title" class="bottle-card__title"><?php esc_html_e('Throttle activity', 'bottle') ?></h3>
                <span class="bottle-live" title="<?php esc_attr_e('Refreshes every 10 seconds', 'bottle') ?>"><?php esc_html_e('Live', 'bottle') ?></span>
            </div>

            <?php if ( ! $stats_arr['last'] ) { ?>
            <p class="bottle-card__note" id="bottle-stats-empty"><?php esc_html_e('No throttle actions have been recorded yet.', 'bottle') ?></p>
            <?php } ?>

            <div id="bottle-stats" class="bottle-kpis" style="display: <?php echo esc_html($display_stats) ?>">
                <div class="bottle-kpi">
                    <div class="bottle-kpi__label"><?php esc_html_e('Latest Activity', 'bottle') ?></div>
                    <div class="bottle-kpi__value" id="bottle-stats-last"><?php echo esc_html($stats_arr['last']) ?></div>
                </div>
                <div class="bottle-kpi">
                    <div class="bottle-kpi__label"><?php esc_html_e('Current Rate', 'bottle') ?></div>
                    <div class="bottle-kpi__value" id="bottle-stats-rate"><?php echo esc_html($stats_arr['rate']) ?></div>
                </div>
                <div class="bottle-kpi">
                    <div class="bottle-kpi__label"><?php esc_html_e('24-Hour Average', 'bottle') ?></div>
                    <div class="bottle-kpi__value">
                        <?php
                        /* translators: number of throttled requests per second. Example: 12 throttle requests/second. */
                        echo esc_html( sprintf( __('%s throttle requests/second', 'bottle'), $this->last_day_throttle_rate ) );
                        ?>
                    </div>
                </div>
                <div class="bottle-kpi">
                    <div class="bottle-kpi__label"><?php esc_html_e('Current Time', 'bottle') ?></div>
                    <div class="bottle-kpi__value bottle-kpi__value--mono" id="bottle-stats-time"><?php echo esc_html($stats_arr['time']) ?></div>
                </div>
            </div>
            <div id="bottle-stats-timeframe" class="bottle-card__note"><?php echo esc_html($stats_arr['timeframe']) ?></div>

            <div class="bottle-chart" style="display: <?php echo esc_html($display_stats) ?>">
                <div class="bottle-chart__label"><?php esc_html_e('Throttle actions per hour, last 24 hours', 'bottle') ?></div>
                <div id="bottle-latest-rate"></div>
                <div id="bottle-latest-rate-readout" class="bottle-chart__readout" aria-live="polite"></div>
            </div>
        </section>
        <?php } else { ?>

        <div class="bottle-settings-box" style="display: <?php echo esc_html($display_stats) ?>">
            <?php esc_html_e('Throttle actions per hour, last 24 hours:', 'bottle') ?> (<?php echo esc_html($this->last_day_throttle_rate) ?> / <?php esc_html_e('second', 'bottle') ?>)<br />
            <div id="bottle-latest-rate" style="display: <?php echo esc_html($display_stats) ?>"></div>
            <div id="bottle-latest-rate-readout" class="bottle-chart__readout" aria-live="polite"></div>
        </div>
        <?php } ?>

        <?php 
        }
    }

    private function output_js_latest_rate() {
        ?>
            <script>
                // these loops chart the last 24 hourly buckets. max(0, ...) starts at 0 when there are
                // fewer than 24 hours of data, instead of at a negative index.
                const bottle_latest_rate_data_hours = [
                    <?php
                    for ( $i = max(0, sizeof($this->intervals_vals)-24); $i < sizeof($this->intervals_vals); $i++) {
                        echo "'" . esc_attr($this->intervals_vals[$i]['adj_date']) . "',";
                    }
                    ?>
                ];
                const bottle_latest_rate_count_data_vals = [
                    <?php
                    for ( $i = max(0, sizeof($this->intervals_vals)-24); $i < sizeof($this->intervals_vals); $i++) {
                        echo "'" . esc_attr(intval($this->intervals_vals[$i]['count'])) . "',";
                    }
                    ?>
                ];
                const bottle_latest_rate_rate_data_vals = [
                    <?php
                    for ( $i = max(0, sizeof($this->intervals_vals)-24); $i < sizeof($this->intervals_vals); $i++) {
                        echo "'" . esc_attr(round(intval($this->intervals_vals[$i]['count']) / (60*60),4)) . "',";
                    }
                    ?>
                ];
                const bottle_latest_rate_bot_vals = [
                    <?php
                    for ( $i = max(0, sizeof($this->bot_intervals_vals)-24); $i < sizeof($this->bot_intervals_vals); $i++) {
                        echo "'" . esc_attr(intval($this->bot_intervals_vals[$i]['count'])) . "',";
                    }
                    ?>
                ];
                // hourly average over the charted 24 hours (same basis as the 24-hour average rate);
                // points above it are amber, points above twice it are red
                const bottle_latest_rate_avg = bottle_latest_rate_count_data_vals.length
                    ? bottle_latest_rate_count_data_vals.reduce( (sum, v) => sum + Number(v), 0 ) / bottle_latest_rate_count_data_vals.length
                    : 0;
                function bottle_latest_rate_level( count ) {
                    count = Number( count );
                    if ( bottle_latest_rate_avg > 0 && count > 2 * bottle_latest_rate_avg ) {
                        return 'high';
                    }
                    if ( bottle_latest_rate_avg > 0 && count > bottle_latest_rate_avg ) {
                        return 'elevated';
                    }
                    return 'normal';
                }
                const bottle_latest_rate_level_style = {
                    normal:   { color: '#2f5d8a', size: 4 },
                    elevated: { color: '#d97706', size: 7 },
                    high:     { color: '#b42318', size: 8 },
                };
                const bottle_latest_rate_levels = bottle_latest_rate_count_data_vals.map( bottle_latest_rate_level );

                const bottle_latest_rate_trace = {
                    x: bottle_latest_rate_data_hours,
                    y: bottle_latest_rate_count_data_vals,
                    customdata: bottle_latest_rate_rate_data_vals,
                    mode: 'lines+markers',
                    name: 'Throttle Rate',
                    line: {shape: 'spline', color: '#2f5d8a', width: 2},
                    marker: {
                        size: bottle_latest_rate_levels.map( (l) => bottle_latest_rate_level_style[l].size ),
                        color: bottle_latest_rate_levels.map( (l) => bottle_latest_rate_level_style[l].color ),
                        line: { width: 1, color: '#ffffff' },
                    },
                    type: 'scatter',
                    fill: 'tozeroy',
                    fillcolor: 'rgba(47, 93, 138, 0.10)',
                    hoverinfo: 'none', // values are shown in #bottle-latest-rate-readout instead
                };
                const bottle_latest_bot_rate_trace = {
                    x: bottle_latest_rate_data_hours,
                    y: bottle_latest_rate_bot_vals,
                    mode: 'lines+markers',
                    name: 'Bot Rate',
                    line: {shape: 'spline', color: 'darkgrey'},
                    type: 'scatter',
                    hovertemplate: 'Bot Rate: %{y} / hr<extra></extra>',
                };

                const bottle_latest_rate_data = [ bottle_latest_rate_trace ];
                const bottle_latest_rate_layout = {
                    // dashed reference line at the 24-hour hourly average
                    shapes: bottle_latest_rate_avg > 0 ? [ {
                        type: 'line', xref: 'paper', x0: 0, x1: 1, yref: 'y',
                        y0: bottle_latest_rate_avg, y1: bottle_latest_rate_avg,
                        line: { color: '#d97706', width: 1, dash: 'dot' },
                        layer: 'below',
                    } ] : [],
                    annotations: bottle_latest_rate_avg > 0 ? [ {
                        xref: 'paper', x: 0, xanchor: 'left', yref: 'y', y: bottle_latest_rate_avg, yanchor: 'bottom',
                        text: <?php echo wp_json_encode( __('24h avg', 'bottle') ) ?> + ' ' + Math.round( bottle_latest_rate_avg ).toLocaleString() + '/hr',
                        showarrow: false,
                        font: { size: 10, color: '#a15c07' },
                    } ] : [],
                    margin: { t: 4, b: 35, l: 5, r: 5 },
                    height: 140,
                    showlegend: false,
                    paper_bgcolor: 'rgba(0,0,0,0)',
                    plot_bgcolor: 'rgba(0,0,0,0)',
                    font: { family: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif', size: 11, color: '#5b6573' },
                    yaxis: {
                        showticklabels: false,
                        fixedrange: true,
                        gridcolor: '#eceff3',
                        zeroline: false,
                    },
                    xaxis: {
                        fixedrange: true,
                        showgrid: false,
                        linecolor: '#d8dde4',
                        showspikes: true,
                        spikemode: 'across',
                        spikesnap: 'data',
                        spikethickness: 1,
                        spikedash: 'solid',
                        spikecolor: '#9aa5b1',
                    },
                    hovermode: 'x',
                    hoverdistance: -1,
                };
                const bottle_latest_rate_config = {
                    responsive: true,
                    displayModeBar: false,
                };
                const bottle_latest_rate_strings = <?php echo wp_json_encode( [
                    'latest'    => __('Latest hour', 'bottle'),
                    'per_hour'  => __('throttle actions / hour', 'bottle'),
                    'per_sec'   => __('/ second', 'bottle'),
                ] ) ?>;
                // the settings page, for the dashboard widget to open its Log tab; '' with logging off
                const bottle_latest_rate_log_url = <?php echo wp_json_encode( $this->logging_enabled ? admin_url('options-general.php?page=bottle-settings') : '' ) ?>;

                // true when the Log tab is on this page (bottle_heat_open_log() in bottle-ajax.js
                // can show one hour of it); false on the dashboard widget, or with logging off
                function bottle_latest_rate_log_here() {
                    return typeof bottle_heat_open_log === 'function' && !! document.getElementById('bottle-log-filters');
                }
                function bottle_latest_rate_can_open_log() {
                    return bottle_latest_rate_log_here() || !! bottle_latest_rate_log_url;
                }
                // Show one hour ("2026-11-07 14:00") in the Log tab. From the dashboard widget that
                // means going to the settings page, which applies bottle_log_hour as it loads
                function bottle_latest_rate_open_log( time ) {
                    if ( bottle_latest_rate_log_here() ) {
                        bottle_heat_open_log( time );
                    } else if ( bottle_latest_rate_log_url ) {
                        window.location.href = bottle_latest_rate_log_url + '&bottle_log_hour=' + encodeURIComponent( time ) + '#log';
                    }
                }

                // show the hovered hour (or the latest hour) in a fixed readout below the chart
                function bottle_latest_rate_readout( i, hovering ) {
                    const el = document.getElementById('bottle-latest-rate-readout');
                    if ( ! el || ! bottle_latest_rate_data_hours.length ) {
                        return;
                    }
                    if ( i === undefined || i < 0 || i >= bottle_latest_rate_data_hours.length ) {
                        i = bottle_latest_rate_data_hours.length - 1;
                    }
                    const time = String( bottle_latest_rate_data_hours[i] );
                    const parts = [
                        [ 'bottle-readout__time', hovering ? time : bottle_latest_rate_strings.latest + ' \u00b7 ' + time ],
                        [ 'bottle-readout__value', Number( bottle_latest_rate_count_data_vals[i] ).toLocaleString() ],
                        [ 'bottle-readout__unit', bottle_latest_rate_strings.per_hour ],
                        [ 'bottle-readout__sub', bottle_latest_rate_rate_data_vals[i] + ' ' + bottle_latest_rate_strings.per_sec ],
                    ];
                    const spans = parts.map( ([cls, text]) => {
                        const span = document.createElement('span');
                        span.className = cls;
                        span.textContent = text;
                        return span;
                    } );
                    // the time, then the numbers as one group: when the readout is too narrow for
                    // one line (the dashboard widget), the whole group moves to a second line
                    // instead of breaking between a number and its unit
                    const values = document.createElement('span');
                    values.className = 'bottle-readout__values';
                    values.append( ...spans.slice( 1 ) );
                    el.replaceChildren( spans[0], values );
                    el.classList.toggle('is-hovering', !! hovering);
                    el.classList.remove('is-elevated', 'is-high');
                    const level = bottle_latest_rate_levels[i];
                    if ( level !== 'normal' ) {
                        el.classList.add('is-' + level);
                    }
                }

                // call after every Plotly.newPlot on #bottle-latest-rate, since newPlot drops listeners
                function bottle_bind_latest_rate_readout() {
                    const gd = document.getElementById('bottle-latest-rate');
                    if ( ! gd || typeof gd.on !== 'function' ) {
                        return;
                    }
                    // a touch screen has no hover: a tap selects a point (plotly reports it as a click)
                    // and the point stays selected, because plotly fires unhover right after the tap
                    const touch = !! ( window.matchMedia && window.matchMedia('(hover: none)').matches );
                    let pinned = -1;
                    const show = (ev) => {
                        if ( ! ev || ! ev.points || ! ev.points.length ) {
                            return;
                        }
                        const i = ev.points[0].pointIndex;
                        if ( touch ) {
                            pinned = i;
                        }
                        gd._bottleHovered = i; // the hour under the pointer, for the click below
                        bottle_latest_rate_readout( i, true );
                    };
                    gd.on('plotly_hover', show);
                    gd.on('plotly_click', show);
                    gd.on('plotly_unhover', () => {
                        gd._bottleHovered = -1;
                        pinned >= 0 ? bottle_latest_rate_readout( pinned, true ) : bottle_latest_rate_readout();
                    });
                    // a mouse click on the chart shows the hovered hour in the Log tab. A plain dom
                    // listener, which newPlot keeps, so it is added once
                    const can_open = bottle_latest_rate_can_open_log();
                    gd.classList.toggle( 'bottle-chart--clickable', can_open && ! touch );
                    if ( can_open && ! touch && ! gd.dataset.bottleLogClick ) {
                        gd.dataset.bottleLogClick = '1';
                        gd.addEventListener( 'click', () => {
                            if ( gd._bottleHovered >= 0 && gd._bottleHovered < bottle_latest_rate_data_hours.length ) {
                                bottle_latest_rate_open_log( bottle_latest_rate_data_hours[ gd._bottleHovered ] );
                            }
                        } );
                    }
                    bottle_latest_rate_readout();
                }
            </script>
        <?php
    }

    public function add_admin_help() {
        $screen = get_current_screen();

        ob_start();
        ?>
        <div>
            <h2><?php esc_html_e('About Bottle', 'bottle') ?></h2>
            <p>
                <?php echo $this->format_tags( esc_html__( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- format_tags() only wraps fixed words in <code> around the escaped text
                    "Bottle is a bot throttle that can help protect WordPress sites from attacks. Bottle uses a JWT-based session as one measure of bot activity, and uses cache/transients to track other activity. When a persistent object cache is available, Bottle will use its wp_cache_incr method. Otherwise, Bottle will fall back to use get_transient and set_transient functions, which reduces its performance. Bottle is not a firewall and will not block or sanitize malicious attacks. However, since such attacks are typically performed in large quantities, Bottle can be effective at slowing them. All Bottle throttles are temporary and are released after their respective measurement time windows."
                , 'bottle')) ?>
            </p>
        </div>
        <?php
        $content = ob_get_clean();
        $screen->add_help_tab( [
            'id'        => 'bottle-help',
            'title'     => __( 'Bottle', 'bottle' ),
            'content'   => $content,
            'priority'  => 10,
        ]);

        ob_start();
        ?>
        <div>
            <h2><?php esc_html_e('Requests', 'bottle') ?></h2>
            <p>
                <ul style="font-size: 13px; line-height: 1.1em;">
                    <?php /** Note: these strings match to BottleAdminUtils::format_test_result() */ ?>
                    <li><span style="color: grey;"><?php esc_html_e('disabled', 'bottle') ?>:</span> <?php esc_html_e("indicates that a test has been disabled in settings", 'bottle') ?></li>
                    <li><span style="color: green;"><?php esc_html_e('pass', 'bottle') ?>:</span> <?php esc_html_e("indicates that the test has run and Bottle is measuring the request, but it hasn't triggered a threshold that would cause throttling", 'bottle') ?></li>
                    <li><span style="color: blue;"><?php esc_html_e('exclude', 'bottle') ?>:</span> <?php esc_html_e("indicates that the request matches exclusion criteria and Bottle did not process it", 'bottle') ?></li>
                    <li><span style="color: darkorange;"><?php esc_html_e('throttle', 'bottle') ?>:</span> <?php esc_html_e("indicates that the request exceeded the throttle criteria for a test", 'bottle') ?></li>
                    <li><span style="color: red;"><?php esc_html_e('block', 'bottle') ?>:</span> <?php esc_html_e("indicates that the request has been blocked by Bottle", 'bottle') ?></li>
                    <li><span style="color: grey;"><?php esc_html_e('skipped', 'bottle') ?>:</span> <?php esc_html_e("indicates that the test was skipped due to a prior test being triggered (either exclude or throttle)", 'bottle') ?></li>
                    <li><span style="color: blue;"><?php esc_html_e('solved', 'bottle') ?>/<?php esc_html_e('verified', 'bottle') ?>:</span> <?php esc_html_e("indicates that the proof-of-work (PoW) has been solved (or verified from the user's session), allowing the request to pass through without throttling or measurement", 'bottle') ?></li>
                    <li><span style="color: blue;"><?php esc_html_e('bot verified', 'bottle') ?>:</span> <?php esc_html_e("indicates that the bot request's IP address was verified against an authoritative list of bot IPs", 'bottle') ?></li>
                    <li><span style="color: blue;"><?php esc_html_e('bot not verified', 'bottle') ?>:</span> <?php esc_html_e("indicates that the bot request's IP address count not be verified against an authoritative list of bot IPs; user agent may be forged, or the IP list may be out-of-date", 'bottle') ?></li>
                </ul>
            </p>
        </div>
        <?php
        $content = ob_get_clean();
        $screen->add_help_tab( [
            'id'        => 'bottle-requests-help',
            'title'     => __( 'Requests', 'bottle' ),
            'content'   => $content,
            'priority'  => 20,
        ]);

        ob_start();
        ?>
        <div>
            <h2><?php esc_html_e('PoW', 'bottle') ?></h2>
            <p>
                <?php echo esc_html__(
                    "Bottle provides options for a built-in Proof-of-Work (PoW) puzzle and Cloudflare Turnstile."
                , 'bottle') ?>
            </p>
            <p>
                <?php echo esc_html__(
                    "To enable Turnstile, create a Cloudflare account and create a Turnstile widget. Select \"Add widget manually,\" add the host name of the website it will be installed on, and click \"Create.\" Then, copy and paste the site key and secret key into the Bottle Settings tab under \"Proof-of-Work.\" After configuring Turnstile, click the \"Test Proof-of-Work\" link below to confirm that the Turnstile widget appears and passes. Then click \"Continue\": the page shows whether Bottle accepted the answer."
                , 'bottle') ?>
            </p>
            <p>
                <a href="https://www.cloudflare.com/products/turnstile/" target="_blank"><?php echo esc_html__("Learn more about Cloudflare Turnstile", 'bottle') ?></a>
            </p>
            <p>
                <a href="<?php echo esc_url( home_url( 'bottle-debug-pow' ) ) ?>" target="_blank"><?php echo esc_html__("Test Proof-of-Work", 'bottle') ?></a>
            </p>
        </div>
        <?php
        $content = ob_get_clean();
        $screen->add_help_tab( [
            'id'        => 'bottle-pow-help',
            'title'     => __( 'PoW', 'bottle' ),
            'content'   => $content,
            'priority'  => 10,
        ]);

        // the manual maintenance actions handled in page_init(); the links carry its nonce
        if ( current_user_can( 'manage_options' ) ) {
            $maintenance_url = admin_url( 'options-general.php?page=' . $this->page );
            ob_start();
            ?>
            <div>
                <h2><?php esc_html_e('Maintenance', 'bottle') ?></h2>
                <p><?php esc_html_e("Bottle does both of these on its own schedule. Run them by hand only when something looks out of date.", 'bottle') ?></p>
                <p>
                    <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', 'rebuild', $maintenance_url ), 'bottle-maintenance' ) ) ?>"><?php esc_html_e("Rebuild the log summaries", 'bottle') ?></a>
                </p>
                <p>
                    <a href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', 'ip', $maintenance_url ), 'bottle-maintenance' ) ) ?>"><?php esc_html_e("Refresh the bot IP address lists", 'bottle') ?></a>
                </p>
            </div>
            <?php
            $content = ob_get_clean();
            $screen->add_help_tab( [
                'id'        => 'bottle-maintenance-help',
                'title'     => __( 'Maintenance', 'bottle' ),
                'content'   => $content,
                'priority'  => 30,
            ]);
        }
    }

    /**
     * Sanitize each setting field as needed
     *
     * @param array $input Contains all settings fields as array keys
     */
    public function sanitize( $input ) {
        $s = new BottleSettings();
        if ( ! is_array( $input ) ) {
            return $input;
        }
        // lists with recommended entries (defaultslist_callback): the form sends the recommended
        // entries left on as <name>_on. Saved are the ones turned off, and the recommended entries
        // as of this save, so the page can mark the ones a later release adds as new. Saves that
        // don't come from the form (Enable Recommended Defaults) pass <name>_off and _seen as saved
        foreach ( BottleDefaults::lists() as $name => $recommended ) {
            if ( isset( $input[ $name . '_on' ] ) ) {
                $on = array_map( function( $entry ) { return trim( sanitize_text_field( wp_unslash( $entry ) ) ); }, (array) $input[ $name . '_on' ] );
                $input[ $name . '_off' ] = implode( "\n", array_diff( $recommended, $on ) );
                $input[ $name . '_seen' ] = implode( "\n", $recommended );
                unset( $input[ $name . '_on' ] );
            }
        }
        foreach ( $input as $key => $value ) {
            
            $key = sanitize_text_field(wp_unslash( $key ));
            $type = $s->get_field_type( $key );
            // a list's own entries are a list like any other; its 0/1 setting is a toggle
            if ( $type === 'defaultslist' ) {
                $type = 'linelist';
            } else if ( $type === 'internal' ) {
                $type = str_ends_with( $key, '_defaults' ) ? 'toggle' : 'linelist';
            }
            // lists keep their line breaks; everything else is a single line
            if ( $type === 'linelist' or $type === 'patternlist' ) {
                $value = sanitize_textarea_field( wp_unslash( $value ) );
            } else {
                $value = sanitize_text_field( wp_unslash( $value ) );
            }
            BottleUtils::debug_log( sprintf('%s (%s) => %s', $key, $type, $value ) );

            // list fields take one entry per line; | separates entries in storage, so it can't be
            // typed into an entry. A value that comes back exactly as stored (as when "Enable
            // Recommended Defaults" re-saves every option) is fine. Otherwise the field keeps its
            // saved value, and the rest of the form is still saved
            if ( ( $type === 'linelist' or $type === 'patternlist' ) and strpos( $value, '|' ) !== false ) {
                $saved = get_option( $this->option_name );
                $saved = ( is_array( $saved ) and isset( $saved[ $key ] ) ) ? (string) $saved[ $key ] : null;
                if ( $saved !== $value ) {
                    add_settings_error(
                        $this->page . '_errors',
                        'pipe-in-list-' . $key,
                        sprintf(
                            /* translators: %s: the name of a settings field */
                            esc_html__( '%s: the | character isn\'t allowed. Put each entry on its own line. This field was not changed.', 'bottle' ),
                            esc_html( wp_strip_all_tags( $s->get_field_name( $key ) ) )
                        ),
                        'error'
                    );
                    if ( $saved === null ) {
                        unset( $input[ $key ] );
                    } else {
                        $input[ $key ] = $saved;
                    }
                    continue;
                }
            }

            switch( $type ) {
                case 'number':
                    if ( ! is_numeric($value) ) {
                        $input[$key] = '';
                        add_settings_error(
                            $this->page . '_errors',
                            'not-numeric', // part of error message ID id="setting-error-not-enough"
                            esc_html__('Not numeric', 'bottle'),
                            'error' // success, warning, info
                        );
                    }
                    break;
                case 'patternlist':
                    // overall matching URLs are plain paths (BottleUtils::path_list_match), not
                    // regular expressions; an entry written as one would silently stop matching
                    if ( $key === 'overall_matching_urls' and preg_match( '/[\^$\\()\[\]{}+?]/', $value ) ) {
                        $saved = get_option( $this->option_name );
                        $saved = ( is_array( $saved ) and isset( $saved[ $key ] ) ) ? (string) $saved[ $key ] : null;
                        if ( $saved !== $value ) {
                            add_settings_error(
                                $this->page . '_errors',
                                'regex-in-list-' . $key,
                                sprintf(
                                    /* translators: %s: the name of a settings field */
                                    esc_html__( '%s: entries are paths, not regular expressions, so ^ $ \\ ( ) [ ] { } + and ? aren\'t allowed. Use /path to match the start and * to match anything. This field was not changed.', 'bottle' ),
                                    esc_html( wp_strip_all_tags( $s->get_field_name( $key ) ) )
                                ),
                                'error'
                            );
                            if ( $saved === null ) {
                                unset( $input[ $key ] );
                            } else {
                                $input[ $key ] = $saved;
                            }
                            break;
                        }
                    }
                    // excluded IPs: each entry an IP address or a CIDR range (BottleUtils::ip_list_match)
                    if ( $key === 'exclude_matching_ips' ) {
                        $bad = array_values( array_filter(
                            array_filter( array_map( 'trim', preg_split( '/[\r\n|]+/', $value ) ), 'strlen' ),
                            function( $entry ) { return ! BottleUtils::is_ip_or_cidr( $entry ); }
                        ) );
                        $saved = get_option( $this->option_name );
                        $saved = ( is_array( $saved ) and isset( $saved[ $key ] ) ) ? (string) $saved[ $key ] : null;
                        if ( $bad and $saved !== $value ) {
                            add_settings_error(
                                $this->page . '_errors',
                                'not-ip-' . $key,
                                sprintf(
                                    /* translators: 1: the name of a settings field, 2: the entries that aren't valid */
                                    esc_html__( '%1$s: %2$s isn\'t an IP address or a CIDR range (such as 192.168.0.0/24). This field was not changed.', 'bottle' ),
                                    esc_html( wp_strip_all_tags( $s->get_field_name( $key ) ) ),
                                    esc_html( implode( ', ', array_slice( $bad, 0, 3 ) ) . ( count( $bad ) > 3 ? ', …' : '' ) )
                                ),
                                'error'
                            );
                            if ( $saved === null ) {
                                unset( $input[ $key ] );
                            } else {
                                $input[ $key ] = $saved;
                            }
                            break;
                        }
                    }
                    // edited one per line, but stored |-separated as before 0.5.1, so older versions
                    // still read them after a downgrade. Trimmed, without blanks. Not de-duplicated:
                    // the entries form one regular expression, so an entry can be part of a group
                    $lines = array_map( 'trim', preg_split( '/[\r\n|]+/', $value ) );
                    if ( $key === 'exclude_matching_urls' ) {
                        // matched after ^\/, so /wp-json is saved as wp-json
                        $lines = array_map( function( $line ) { return ltrim( $line, '/' ); }, $lines );
                    }
                    $input[$key] = implode( '|', array_filter( $lines, 'strlen' ) );
                    break;
                case 'linelist':
                    // one entry per line: trimmed, without blanks or repeats
                    $lines = array_unique( array_filter( array_map( 'trim', preg_split( '/[\r\n|]+/', $value ) ), 'strlen' ) );
                    $input[$key] = implode( "\n", $lines );
                    break;
                case 'pathstring':
                    // allow a blank path
                    if ( ! $value ) {
                        $input[$key] = '';
                    } else {

                        /**
                         * block user from specifying a location inside the WP_CONTENT_DIR folder.
                         */
                        preg_match('/' . preg_quote(WP_CONTENT_DIR, '/') . '/', $value, $matches, PREG_OFFSET_CAPTURE);
                        if ( $matches ) {
                            add_settings_error(
                                $this->page . '_errors',
                                'path-error',
                                esc_html__( 'Error: please specify a path outside of wp-content directory', 'bottle' ),
                                'error'
                            );
                            BottleUtils::debug_log('wp-content path error!');
                            break;
                        }

                        if ( BottleUtils::test_file_path( $value ) ) {
                            $input[$key] = $value;
                        } else {
                            BottleUtils::debug_log('path error!');
                            $input[$key] = '';
                            add_settings_error(
                                $this->page . '_errors',
                                'path-error',
                                esc_html__( 'Path error', 'bottle' ),
                                'error'
                            );
                        }
                    }
                    break;                    
                case 'string':
                    $input[$key] = $value;
                    break;
                case 'toggle':
                    $input[$key] = intval( $value );
                    break;
                default:
                    $input[$key] = '';
                    break;
            }
        }
        return $input;
    }

    /** 
     * Print the Section text
     */
    public function print_section_info( $args )
    {
        $color = 'darkorange';
        switch($args['key']) {
            case 'PoW_solved':
                $color = 'blue';
                break;
            case 'overall_throttle':
                $color = 'red';
                break;
            default:
                $color = 'darkorange';
        }
        // note: closes the flex box div from before_section.
        // The count is a value like the ones in the tables: the section key is also the action code
        // in the throttle log, so clicking it opens the value menu for that reason (preview its
        // throttles, or filter the Log by it; see bottle-ajax.js)
        printf(
            '   <div id="%s" class="bottle-flex-header__aside">
                    <p style="color: %s; display: none;" id="stats-%s" class="bottle-stat-tracker bottle-value" role="button" tabindex="0" aria-haspopup="menu" data-type="action" data-value="%s" data-label="%s" title="%s"></p>
                </div>
            </div>
            <p class="bottle-settings-box__desc">%s</p>',
            esc_attr( $args['key'] ),
            esc_attr( $color ),
            esc_attr( $args['key'] ),
            esc_attr( $args['key'] ),
            esc_attr( wp_strip_all_tags( BottleAdminUtils::format_for_reason( $args['key'] ) ) ),
            esc_attr__( 'Throttles for this setting', 'bottle' ),
            esc_html( $args['description'] )
        );
    }

    /** 
     * Get the settings option array and print one of its values
     */
    public function field_callback( $args )
    {
        $value = esc_attr( $args['default'] );
        if ( $this->options and isset($this->options[$args['id']]) ) {
            $value = esc_attr( stripslashes( $this->options[$args['id']] ) );
        }
        printf(
            '<input type="text" id="%s" name="%s[%s]" value="%s" />',
            esc_attr($args['id']),
            esc_attr($this->option_name),
            esc_attr($args['id']),
            esc_attr($value)
        );
        if ( $args['default'] ) {
            printf(
                '<span style="margin-left: 1em; font-size: .8em; color: #555;">' . esc_html__('Default', 'bottle') . ': %s</span>',
                esc_html( $args['default'] )
            );
        }
        if ( ( $args['help'] ?? '' ) !== '' ) {
            printf( '<p class="description bottle-field__help">%s</p>', esc_html( $args['help'] ) );
        }
    }
    public function number_callback( $args ) {
        $this->field_callback( $args );
    }
    // regular expressions, shown one per line and stored |-separated; see BottleUtils::pattern_list
    public function patternlist_callback( $args ) {
        $this->linelist_callback( $args );
    }
    public function string_callback( $args ) {
        $this->field_callback( $args );
    }
    public function pathstring_callback( $args ) {
        $this->field_callback( $args );
    }
    // a list with one entry per line
    public function linelist_callback( $args ) {
        $value = $args['default'];
        if ( $this->options and isset( $this->options[ $args['id'] ] ) ) {
            $value = stripslashes( $this->options[ $args['id'] ] );
        }
        // one entry per line, including lists saved |-separated before 0.5.1
        $value = implode( "\n", array_filter( array_map( 'trim', preg_split( '/[\r\n|]+/', (string) $value ) ), 'strlen' ) );
        printf(
            '<textarea id="%s" name="%s[%s]" rows="%d" cols="40" class="bottle-linelist" spellcheck="false" autocomplete="off">%s</textarea>',
            esc_attr( $args['id'] ),
            esc_attr( $this->option_name ),
            esc_attr( $args['id'] ),
            absint( max( 4, min( 12, substr_count( (string) $value, "\n" ) + 2 ) ) ),
            esc_textarea( (string) $value )
        );
        printf(
            '<p class="bottle-linelist__help">%s</p>',
            $args['help'] !== '' ? esc_html( $args['help'] ) : esc_html__( '/path matches the start, .ext matches the end, * matches anything, other text matches anywhere.', 'bottle' )
        );
    }

    /**
     * A list with recommended entries (BottleDefaults): a switch to use them, the entries
     * themselves, each with a checkbox to turn it off for this site (collapsed unless some are new
     * since the last save), and the site's own entries. sanitize() turns the checked entries,
     * sent as <name>_on, into the saved <name>_off.
     */
    public function defaultslist_callback( $args ) {
        $name = $args['defaults'];
        $lists = BottleDefaults::lists();
        $recommended = $lists[ $name ] ?? [];
        $option = function( $key, $default ) {
            return ( $this->options and isset( $this->options[ $key ] ) ) ? $this->options[ $key ] : $default;
        };
        $use = (int) $option( $name . '_defaults', 1 ) === 1;
        $off = BottleDefaults::entries( stripslashes( (string) $option( $name . '_off', '' ) ) );
        // nothing is new before the first save: the site hasn't seen any of them yet
        $seen = $option( $name . '_seen', null );
        $new = $seen === null ? [] : array_diff( $recommended, BottleDefaults::entries( $seen ) );
        $field = $this->option_name . '[' . $name;
        $entries_id = $name . '_entries';

        echo '<div class="bottle-defaults"><div class="bottle-defaults__head">';
        printf(
            '<input type="hidden" name="%1$s_defaults]" value="0"><label class="bottle-defaults__use"><span class="bottle-switch"><input type="checkbox" name="%1$s_defaults]" class="bottle-toggle" value="1" %2$s><span class="bottle-slider"></span><span class="bottle-card-side"></span></span>%3$s</label>',
            esc_attr( $field ),
            checked( $use, true, false ),
            esc_html__( 'Use Bottle\'s recommended entries', 'bottle' )
        );
        $show = sprintf(
            /* translators: %d: the number of recommended entries */
            _n( 'Show the %d entry', 'Show the %d entries', count( $recommended ), 'bottle' ),
            count( $recommended )
        );
        $notes = [];
        if ( $off ) {
            /* translators: %d: the number of recommended entries turned off for this site */
            $notes[] = sprintf( _n( '%d turned off', '%d turned off', count( array_intersect( $recommended, $off ) ), 'bottle' ), count( array_intersect( $recommended, $off ) ) );
        }
        if ( $new ) {
            /* translators: %d: the number of recommended entries added since the settings were last saved */
            $notes[] = sprintf( _n( '%d new', '%d new', count( $new ), 'bottle' ), count( $new ) );
        }
        printf(
            ' <button type="button" class="button-link bottle-defaults__toggle" aria-controls="%1$s" aria-expanded="%2$s" data-show="%3$s" data-hide="%4$s">%5$s</button>%6$s',
            esc_attr( $entries_id ),
            $new ? 'true' : 'false',
            esc_attr( $show ),
            esc_attr__( 'Hide the entries', 'bottle' ),
            esc_html( $new ? __( 'Hide the entries', 'bottle' ) : $show ),
            $notes ? ' <span class="bottle-defaults__notes">(' . esc_html( implode( ', ', $notes ) ) . ')</span>' : ''
        );
        echo '</div>';
        printf( '<div class="bottle-defaults__entries" id="%s"%s>', esc_attr( $entries_id ), $new ? '' : ' hidden' );
        // so the form sends <name>_on even with every entry turned off
        printf( '<input type="hidden" name="%s_on][]" value="">', esc_attr( $field ) );
        foreach ( $recommended as $entry ) {
            printf(
                '<label class="bottle-defaults__entry"><input type="checkbox" name="%s_on][]" value="%s" %s><code>%s</code>%s</label>',
                esc_attr( $field ),
                esc_attr( $entry ),
                checked( in_array( $entry, $off, true ), false, false ),
                esc_html( $entry ),
                in_array( $entry, $new, true ) ? '<span class="bottle-defaults__new">' . esc_html__( 'new', 'bottle' ) . '</span>' : ''
            );
        }
        echo '</div>';
        printf(
            '<label class="bottle-defaults__own" for="%s">%s</label>',
            esc_attr( $args['id'] ),
            esc_html__( 'Your entries (one per line)', 'bottle' )
        );
        $this->linelist_callback( $args );
        echo '</div>';
    }

    public function toggle_callback( $args ) {

        $value = esc_attr( $args['default'] );
        if ( $this->options and isset($this->options[$args['id']]) ) {
            $value = esc_attr( stripslashes( $this->options[$args['id']] ) );
        }
        $checked = '';
        if ($value == 1) {
            $checked = 'checked';
        }

        // https://uiverse.io/zl306/shy-falcon-59
        printf('
            <label class="bottle-switch"><input type="checkbox" name="%s[%s]" class="bottle-toggle" %s value="1"><span class="bottle-slider"></span><span class="bottle-card-side"></span>',
            esc_attr($this->option_name),
            esc_attr($args['id']),
            esc_attr($checked)
        );
    }

    public function page_notice() {

        if(
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only to decide whether to show a notice
            isset( $_GET[ 'page' ] ) 
            && $this->page == $_GET[ 'page' ]
            && isset( $_GET[ 'settings-updated' ] ) 
            && true == $_GET[ 'settings-updated' ]
        ) {
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

            $settings_errors = get_settings_errors( $this->page . '_errors' );
            // if we have any errors, exit
            if ( ! empty( $settings_errors ) ) {
                return;
            }

            $settings = new BottleSettings();
            if ( ! $settings->write_settings() ) {
                add_settings_error($this->page, 'settings-error', esc_html__('Error writing Bottle settings file; mu-plugin will not function', 'bottle'), 'error');
            }

        }

        $s = new BottleSettings();
        $s->load_settings();
        $enabled = $s->get_enabled_settings();
        if ( ! $enabled ) {
            $enable_bottle_str = esc_html__('The Bottle plugin is activated but is not running until settings are enabled and configured.', 'bottle');
            $enable_bottle_link_str = esc_html__('Enable Settings', 'bottle');
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- both variables come from esc_html__() above
            echo "
                <div class=\"notice notice-info is-dismissible\">
                    <p>
                        $enable_bottle_str
                        <a href='options-general.php?page=bottle-settings'>$enable_bottle_link_str</a>
                    </p>
                </div>
            ";
        }
    }

    private function get_stats() {
        do_action( 'qm/start', 'get_stats' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's own hook name

        $entries = array_values( BottleAdminUtils::parse_log_entries(
            BottleAdminUtils::read_n_lines_from_files(BottleUtils::get_log_files_path_for_last_n_days(7), 1000),
            BottleAdminUtils::LOG_ENTRY_THROTTLE
        ) );

        $categories = array_count_values( array_column( $entries, 'reason' ) );
        arsort($categories);

        // the time span and rate: entries in the current layouts (the oldest has no user agent)
        $new = array_values( array_filter( $entries, function( $e ) { return ! $e['legacy']; } ) );
        
        $stats = [
            'categories' => [],
            'last' => '',
            'rate' => '',
            'time' => '',
            'timeframe' => '',
        ];

        // exit early if no logs yet
        if (sizeof($new) == 0) {
            return $stats;
        }

        $first = $new[0];
        $last = $new[sizeof($new)-1];

        $total = sizeof($new);
        $start = $first['time'];
        $end = $last['time'];

        $start_dt = new DateTime($start);
        $start_dt->setTimezone( wp_timezone() );
        $end_dt = new DateTime($end);
        $end_dt->setTimezone( wp_timezone() );
        $interval = $end_dt->diff($start_dt);
        $elapsed_seconds = $end_dt->getTimestamp() - $start_dt->getTimestamp();

        $string = '';

        if ( $elapsed_seconds ) {

            $now = new DateTime();
            $now->setTimezone(wp_timezone());

            /* translators: number of total throttle actions logged. Example: 12 throttle actions. */
            $stats['last'] = sprintf( esc_html__('%s throttle actions', 'bottle'), esc_html($total) );

            /* translators: number of throttled requests per second. Example: 12 throttle requests/second. */
            $stats['rate'] = sprintf( esc_html__('%s throttle requests/second', 'bottle'), esc_html(round($total / $elapsed_seconds,4)) );
            $stats['rate_raw'] = esc_html(round($total / $elapsed_seconds,4));

            $stats['time'] = sprintf( '%s', esc_html($now->format('Y-m-d H:i:s T')) );

            // %h is only the hours left over after whole days, so whole days (%a) must be shown separately
            $interval_string = '';
            $interval_days = intval( $interval->format('%a') );
            if ( $interval_days > 0 ) {
                /* translators: day or days elapsed */
                $interval_string = sprintf( _n( '%s day', '%s days', $interval_days, 'bottle'), number_format_i18n( $interval_days ) ) . ', ';
            }
            /* translators: hour or hours elapsed */
            $interval_string .= sprintf( _n( '%s hour', '%s hours', $interval->format('%h'), 'bottle'), number_format_i18n( $interval->format('%h') ) );
            /* translators: minute or minutes elapsed */
            $interval_string .= ', ' . sprintf( _n( '%s minute', '%s minutes', $interval->format('%i'), 'bottle'), number_format_i18n( $interval->format('%i') ) );
            /* translators: second or seconds elapsed */
            $interval_string .= ', ' . sprintf( _n( '%s second', '%s seconds', $interval->format('%s'), 'bottle'), number_format_i18n( $interval->format('%s') ) );

            $stats['timeframe'] = sprintf( 
                /* translators: 1: last number of throttle actions recorded over a timeframe, 2: timeframe, 3: start date, 4: end date */
                esc_html__('Last %1$s throttle actions over %2$s (%3$s - %4$s)', 'bottle'), 
                esc_html($total), 
                $interval_string,
                esc_html($start_dt->format('Y-m-d H:i:s')), 
                esc_html($end_dt->format('Y-m-d H:i:s'))
            );

            if ($categories) {
                foreach ($categories as $cat => $count) {
                    /* translators: number of requests displayed in a list */
                    $count_string = sprintf( _n( '%s request', '%s requests', $count, 'bottle' ), number_format_i18n( $count ) );

                    array_push($stats['categories'], [
                        'key' => esc_html($cat),
                        'val' => esc_html($count_string)
                    ]);
                }
            }

        }
        do_action( 'qm/stop', 'get_stats' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Query Monitor's own hook name
        return $stats;
    }

    // ajax function to filter log file data for the modals
    /**
     * The popup's time range in the log timezone, from its range button and the table's day and
     * hour filters (site timezone). 'hour' is exactly that hour, 9:00:00 up to (not including)
     * 10:00:00, the same as the heatmap cells and the table's hour filter. Returns [ from, to,
     * label ]; from and to are 'Y-m-d H:i:s' or null.
     */
    private function filter_popup_range( $range, $date, $hour ) : array {
        $site = wp_timezone();
        $log = new DateTimeZone( date_default_timezone_get() ); // the timezone log lines are written in
        $now = new DateTime( 'now', $site );
        if ( ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m ) or ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            // no day chosen in the table: this hour and today
            $date = $now->format( 'Y-m-d' );
            if ( $hour === '' ) {
                $hour = $now->format( 'G' );
            }
        }
        $hour = ( preg_match( '/^\d{1,2}$/', $hour ) and (int) $hour < 24 ) ? (int) $hour : (int) $now->format( 'G' );
        $to_log = function( DateTime $d ) use ( $log ) {
            return ( clone $d )->setTimezone( $log )->format( 'Y-m-d H:i:s' );
        };
        $time_format = get_option( 'time_format' );

        switch ( $range ) {
            case 'hour':
                $start = new DateTime( $date . ' ' . sprintf( '%02d', $hour ) . ':00:00', $site );
                $end = ( clone $start )->modify( '+60 minutes' );
                /* translators: 1: day, 2: start time, 3: end time, e.g. "Wed, Nov 18, 9:00 am – 10:00 am" */
                $label = sprintf( __( '%1$s, %2$s – %3$s', 'bottle' ), wp_date( 'D, M j', $start->getTimestamp() ), wp_date( $time_format, $start->getTimestamp() ), wp_date( $time_format, $end->getTimestamp() ) );
                return [ $to_log( $start ), $to_log( $end ), $label ];
            case 'day':
                $start = new DateTime( $date . ' 00:00:00', $site );
                $end = ( clone $start )->modify( '+1 day' );
                return [ $to_log( $start ), $to_log( $end ), wp_date( 'D, M j', $start->getTimestamp() ) ];
            case 'all':
                return [ null, null, __( 'all saved logs', 'bottle' ) ];
            default: // 'week'
                $start = ( clone $now )->modify( '-7 days' );
                /* translators: %s: date and time, e.g. "Nov 11, 10:05 am" */
                return [ $to_log( $start ), null, sprintf( __( 'since %s', 'bottle' ), wp_date( 'M j, ' . $time_format, $start->getTimestamp() ) ) ];
        }
    }

    /**
     * The popup for a row of the bot metrics heatmap: that row's entries in the bot log, which
     * records every bot request (the throttle log has only the ones Bottle throttled). $row is
     * the row's key, as BottleAdminUtils::bot_row_key() makes it, so the popup lists exactly the
     * requests the heatmap counted in that row. Bot log lines are time|ip|ua[::verified]|path;
     * they're returned in the throttle log's field order, with no reason, for the popup's table.
     * $by_ua: $row is a user agent instead (the value menu's "all requests from this bot"), and
     * every bot log entry with exactly that user agent is listed, verified or not.
     */
    private function get_bot_row_stats( $row, $from, $to, $range, $range_label, $cursor, bool $by_ua = false ) {
        $search = [ 'lines' => [], 'complete' => true, 'cursor' => '', 'reached' => '' ];
        if ( $row !== '' ) {
            $match = function( $line ) use ( $row, $by_ua ) {
                $e = BottleAdminUtils::parse_log_entry( $line, BottleAdminUtils::LOG_ENTRY_BOT );
                if ( ! $e ) {
                    return false;
                }
                if ( $by_ua ) {
                    return $e['ua'] === $row;
                }
                // heatmap rows are keyed on the user agent with its verification flag
                return BottleAdminUtils::bot_row_key( $e['ua'] . ( $e['verified'] !== '' ? '::' . $e['verified'] : '' ) ) === $row;
            };
            $search = BottleAdminUtils::search_log( $match, $from, $to, 500, 1.5, $cursor, 'bot' );
        }

        $entries = BottleAdminUtils::parse_log_entries( $search['lines'], BottleAdminUtils::LOG_ENTRY_BOT );
        $throttled = $this->bot_lines_throttled( $entries );

        $items = [];
        $codes = [];
        $ua = '';
        foreach ( $entries as $n => $e ) {
            $ua = $e['ua'];
            // the reason is the throttle log's, for a request Bottle throttled, and '' for one it
            // let through
            $code = $throttled[ $n ] ?? '';
            $codes[] = $code;
            $items[] = BottleAdminUtils::popup_row( $e, $code !== '' ? BottleAdminUtils::format_for_reason( $code, true ) : '' );
        }

        // the bot type pill for the title, from a user agent in the row (or the row key itself)
        if ( $ua === '' ) {
            $ua = preg_replace( '/::(verified|unverified)$/', '', $row );
        }
        $category = BottleBot::bot_category( $ua );

        $reached = '';
        if ( ! $search['complete'] and $search['reached'] !== '' ) {
            $ts = strtotime( $search['reached'] . ' ' . date_default_timezone_get() );
            $reached = wp_date( 'M j, ' . get_option( 'time_format' ), $ts );
        }

        $none = array_fill( 0, sizeof( $items ), '' );
        return [
            'items'     => $items,
            'codes'     => $codes,
            'throttled' => sizeof( array_filter( $codes, 'strlen' ) ),
            'bots'      => $none,
            'bot_types' => $none,
            // by user agent, the bot's tag and name follow the user agent in the title (as for a
            // ua popup); for a heatmap row, its tag goes before the row's name
            'title_bot' => $by_ua ? BottleAdminUtils::bot_cell( $row, '', true, false ) : ( $category !== '' ? BottleAdminUtils::category_tag( $category, false ) : '' ),
            'range'     => $range,
            'span'      => $range_label,
            'complete'  => $search['complete'],
            'cursor'    => $search['cursor'],
            'reached'   => $reached,
        ];
    }

    /**
     * Which of these bot log lines were requests Bottle throttled, and why: for each line's index,
     * the reason code from the throttle log (bot_rate, session_ips...), or nothing.
     *
     * The bot log has every bot request and the throttle log only the throttled ones, with no id
     * shared between them. But a throttled request writes both, one after the other: its throttle
     * line as it's stopped, then its bot line as the request finishes (BottlePipeline::finish),
     * so the two carry the same ip and user agent and times at most a second or two apart. Each
     * bot line is paired with an unused throttle line from the same ip and user agent written up
     * to 2 seconds before it, preferring one for the same path; one throttle line is never
     * paired twice. A bot making several requests in the same second, only some of them
     * throttled, could rarely be paired with the wrong one of them.
     *
     * @param array[] $entries parsed bot log entries (parse_log_entry()), newest first
     */
    private function bot_lines_throttled( array $entries ) : array {
        if ( ! $entries ) {
            return [];
        }
        // the bot entries by ip and user agent, and the time span the throttle lines can be in
        $want = [];
        $first = $last = null;
        foreach ( $entries as $e ) {
            $want[ $e['ip'] . '|' . $e['ua'] ] = true;
            $time = $e['time'];
            $first = ( $first === null or $time < $first ) ? $time : $first;
            $last = ( $last === null or $time > $last ) ? $time : $last;
        }
        $from = gmdate( 'Y-m-d H:i:s', strtotime( $first . ' UTC' ) - 2 );
        $to = gmdate( 'Y-m-d H:i:s', strtotime( $last . ' UTC' ) + 1 );

        $match = function( $line ) use ( $want ) {
            $e = BottleAdminUtils::parse_log_entry( $line, BottleAdminUtils::LOG_ENTRY_THROTTLE );
            return $e and isset( $want[ $e['ip'] . '|' . $e['ua'] ] );
        };
        $search = BottleAdminUtils::search_log( $match, $from, $to, 20000, 1.0 );
        $pool = [];   // ip|ua => [ [ timestamp, path, reason, used ], ... ]
        foreach ( BottleAdminUtils::parse_log_entries( $search['lines'], BottleAdminUtils::LOG_ENTRY_THROTTLE ) as $t ) {
            $pool[ $t['ip'] . '|' . $t['ua'] ][] = [ strtotime( $t['time'] . ' UTC' ), $t['path'], $t['reason'], false ];
        }

        $out = [];
        // oldest first, so an earlier throttle line goes to the earlier bot line
        foreach ( array_reverse( $entries, true ) as $n => $e ) {
            $key = $e['ip'] . '|' . $e['ua'];
            if ( empty( $pool[ $key ] ) ) {
                continue;
            }
            $ts = strtotime( $e['time'] . ' UTC' );
            $path = $e['path'];
            $pick = null;
            foreach ( $pool[ $key ] as $i => [ $t, $p, $reason, $used ] ) {
                if ( $used or $t > $ts or $t < $ts - 2 ) {
                    continue;
                }
                if ( $pick === null or ( $p === $path and $pool[ $key ][ $pick ][1] !== $path ) ) {
                    $pick = $i;
                }
            }
            if ( $pick !== null ) {
                $pool[ $key ][ $pick ][3] = true;
                $out[ $n ] = $pool[ $key ][ $pick ][2];
            }
        }
        return $out;
    }

    private function get_filtered_stats( $type, $filter, $args = [] ) {
        $range = in_array( $args['range'] ?? '', [ 'hour', 'day', 'week', 'all' ], true ) ? $args['range'] : 'week';
        [ $from, $to, $range_label ] = $this->filter_popup_range( $range, (string) ( $args['date'] ?? '' ), (string) ( $args['hour'] ?? '' ) );

        if ( $type === 'botrow' or $type === 'botua' ) {
            return $this->get_bot_row_stats( $filter, $from, $to, $range, $range_label, (string) ( $args['cursor'] ?? '' ), $type === 'botua' );
        }

        // the entry field each popup type matches. A bot type (category) is matched on the user
        // agent below, through BottleBot::bot_category
        $fields = [ 'ua' => 'ua', 'ip' => 'ip', 'path' => 'path', 'action' => 'reason', 'category' => 'ua' ];
        $field = $fields[ $type ] ?? false;
        if ( $type === 'category' and ! in_array( $filter, BottleBot::bot_category_keys(), true ) ) {
            $field = false;
        }

        // Search the chosen time range newest first. The search is bounded, so a traffic surge
        // can't make it slow: it stops at 500 matches or after about 1.5 seconds, and the popup
        // offers to carry on from where it stopped (see BottleAdminUtils::search_log).
        $entries = [];
        $search = [ 'lines' => [], 'complete' => true, 'cursor' => '', 'reached' => '' ];
        if ( $field and $filter !== '' ) {
            $match = function( $line ) use ( $type, $filter, $field ) {
                // quick tests before parsing: most lines don't contain the value at all
                if ( strpos( $line, $type === 'category' ? '|bot' : $filter ) === false ) {
                    return false;
                }
                $e = BottleAdminUtils::parse_log_entry( $line, BottleAdminUtils::LOG_ENTRY_THROTTLE );
                if ( ! $e ) {
                    return false;
                }
                if ( $type === 'category' ) {
                    // logged as a bot, and of this type (bot_category remembers each user agent)
                    return $e['is_bot'] and BottleBot::bot_category( $e['ua'] ) === $filter;
                }
                return $e[ $field ] === $filter;
            };
            $search = BottleAdminUtils::search_log( $match, $from, $to, 500, 1.5, (string) ( $args['cursor'] ?? '' ) );
            $entries = array_values( BottleAdminUtils::parse_log_entries( $search['lines'], BottleAdminUtils::LOG_ENTRY_THROTTLE ) );
        }
        // the rows, with a friendly name for each reason
        $items = array_map( function( $e ) {
            return BottleAdminUtils::popup_row( $e, BottleAdminUtils::format_for_reason( $e['reason'], $e['is_bot'] ) );
        }, $entries );
        // the raw reason codes (session_ips, bot_rate...); clicking a reason in the popup sets the
        // table's Action filter to this code
        $codes = array_column( $entries, 'reason' );
        // the Bot column: server-built markup (category tag, name, verification), '' for non-bots.
        // bot_types: the tag alone, for the pill column beside it. On desktop the pill shows only in
        // that column, so the names line up; phone cards have no columns and show it with the name
        $bots = array_map( function( $e ) {
            return $e['is_bot'] ? BottleAdminUtils::bot_cell( $e['ua'], $e['verified'] ) : '';
        }, $entries );
        $bot_types = array_map( function( $e ) {
            return $e['is_bot'] ? BottleAdminUtils::bot_tag( $e['ua'] ) : '';
        }, $entries );
        // filtering by user agent: every row is the same bot, so it goes in the title instead
        // (tag + name, without verification, which can differ per IP)
        $title_bot = '';
        if ( $type === 'ua' and $filter !== '' and ( $entries ? $entries[0]['is_bot'] : BottleBot::bot_category( $filter ) !== '' ) ) {
            $title_bot = BottleAdminUtils::bot_cell( $filter );
        } elseif ( $type === 'category' ) {
            // filtering by bot type: its pill goes before the type's name in the title
            $title_bot = BottleAdminUtils::category_tag( $filter );
        }

        // when the search stopped early: the oldest time it reached, in the site's timezone
        $reached = '';
        if ( ! $search['complete'] and $search['reached'] !== '' ) {
            $ts = strtotime( $search['reached'] . ' ' . date_default_timezone_get() );
            $reached = wp_date( 'M j, ' . get_option( 'time_format' ), $ts );
        }

        // already newest first; codes[i], bots[i] and bot_types[i] belong to items[i]
        return [
            'items'     => $items,
            'codes'     => $codes,
            'bots'      => $bots,
            'bot_types' => $bot_types,
            'title_bot' => $title_bot,
            'range'     => $range,
            'span'      => $range_label,
            'complete'  => $search['complete'],
            'cursor'    => $search['cursor'],
            'reached'   => $reached,
        ];
    }

    private function verify_ajax_refresh() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if ( 
            ! array_key_exists('nonce', $_REQUEST)
            or
            ! wp_verify_nonce( sanitize_text_field(wp_unslash($_REQUEST['nonce'])), "bottle-nonce")
        ) {
            die(json_encode('error'));
        }

        return true;
    }

    public function ajax_requests_list_refresh() {

        if ( $this->verify_ajax_refresh() ) {
            $table = new Bottle_Requests_List();
            $table->ajax_response();
        }
        exit();
    }

    public function ajax_log_list_refresh() {

        if ( $this->verify_ajax_refresh() ) {
            $table = new Bottle_Throttle_List();
            $table->ajax_response();
        }
        exit();
    }

    public function ajax_paths_list_refresh() {
        if ( $this->verify_ajax_refresh() ) {
            $table = new Bottle_Paths_List();
            $table->ajax_response();
        }
        exit();
    }

    public function ajax_ips_list_refresh() {
        if ( $this->verify_ajax_refresh() ) {
            $table = new Bottle_IPs_List();
            $table->ajax_response();
        }
        exit();
    }

    public function ajax_uas_list_refresh() {
        if ( $this->verify_ajax_refresh() ) {
            $table = new Bottle_UAs_List();
            $table->ajax_response();
        }
        exit();
    }

    public function ajax_stats_refresh() {
        if ( $this->verify_ajax_refresh() ) {
            echo json_encode( $this->get_stats() );
        }
        exit();
    }

    // validates a turnstile token rendered on the settings page against the
    // secret key entered in the form (which may not be saved yet)
    public function ajax_turnstile_verify() {
        if ( $this->verify_ajax_refresh() ) {
            $token  = (array_key_exists( 'token', $_REQUEST ))  ? sanitize_text_field(wp_unslash($_REQUEST['token']))  : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verify_ajax_refresh()
            $secret = (array_key_exists( 'secret', $_REQUEST )) ? sanitize_text_field(wp_unslash($_REQUEST['secret'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verify_ajax_refresh()

            if ( ! $token or ! $secret ) {
                echo json_encode( ['success' => false, 'error-codes' => ['missing-input']] );
                exit();
            }

            $response = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'timeout' => 10,
                'body'    => [
                    'secret'   => $secret,
                    'response' => $token,
                    'remoteip' => BottleUtils::get_the_user_ip(),
                ],
            ] );

            if ( is_wp_error( $response ) ) {
                echo json_encode( ['success' => false, 'error-codes' => ['internal-error: ' . $response->get_error_message()]] );
                exit();
            }

            $result = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( ! is_array( $result ) ) {
                $result = ['success' => false, 'error-codes' => ['invalid-response']];
            }

            echo json_encode( [
                'success'     => ! empty( $result['success'] ),
                'hostname'    => isset( $result['hostname'] ) ? $result['hostname'] : '',
                'error-codes' => isset( $result['error-codes'] ) ? $result['error-codes'] : [],
            ] );
        }
        exit();
    }

    // turns on the settings flagged as recommended, saves them, and rewrites the
    // settings file used by the must-use plugin
    public function ajax_enable_recommended() {
        if ( $this->verify_ajax_refresh() ) {
            $s = new BottleSettings();
            $options = get_option( $this->option_name );
            if ( ! is_array( $options ) ) {
                $options = [];
            }
            foreach ( $s->get_recommended_settings() as $setting ) {
                $options[$setting] = 1;
            }

            // update_option() runs the registered sanitize() callback, which unslashes
            // every value; slash first so that saved values are not altered
            update_option( $this->option_name, wp_slash( $options ) );

            $settings_errors = get_settings_errors( $this->page . '_errors' );
            if ( ! empty( $settings_errors ) or ! $s->write_settings() ) {
                echo json_encode( ['success' => false] );
                exit();
            }

            // same as wp-admin/options.php: queue the standard "Settings saved." notice,
            // which is displayed after the page reloads with settings-updated=true
            // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- deliberately core's own "Settings saved." string
            add_settings_error( 'general', 'settings_updated', __( 'Settings saved.' ), 'success' );
            set_transient( 'settings_errors', get_settings_errors(), 30 );

            echo json_encode( ['success' => true] );
        }
        exit();
    }

    // the value menu's "Look up host name": the reverse DNS (PTR) host names of one IP address
    public function ajax_reverse_lookup() {
        if ( $this->verify_ajax_refresh() ) {
            $ip = ( isset( $_REQUEST['ip'] ) and is_string( $_REQUEST['ip'] ) ) ? trim( sanitize_text_field( wp_unslash( $_REQUEST['ip'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verify_ajax_refresh()
            echo wp_json_encode( BottleAdminUtils::reverse_lookup( $ip ) );
        }
        exit();
    }

    public function ajax_stats_filter() {
        if ( $this->verify_ajax_refresh() ) {
            
            $type = (array_key_exists( 'type', $_REQUEST )) ? sanitize_text_field(wp_unslash($_REQUEST['type'])) : false; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verify_ajax_refresh()
            // not sanitize_text_field(): it strips percent-encoded octets (%20) and anything that looks
            // like a tag, and collapses spaces, so paths and user agents containing those could never
            // match the log exactly. The value is only compared against log lines, never output.
            $filter = '';
            if ( isset( $_REQUEST['filter'] ) and is_string( $_REQUEST['filter'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verify_ajax_refresh()
                $filter = wp_check_invalid_utf8( wp_unslash( $_REQUEST['filter'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in verify_ajax_refresh(); sanitized by hand below, sanitize_text_field() would corrupt paths
                $filter = mb_substr( preg_replace( '/[\x00-\x1F\x7F]/', '', $filter ), 0, 2048, 'UTF-8' );
            }

            // the time range to search, and where the table's own day and hour filters point
            // (the popup starts on the table's range). Each is checked in get_filtered_stats()
            $args = [];
            foreach ( [ 'range', 'date', 'hour', 'cursor' ] as $key ) {
                $args[ $key ] = ( isset( $_REQUEST[ $key ] ) and is_string( $_REQUEST[ $key ] ) ) ? sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verify_ajax_refresh()
            }

            echo json_encode( $this->get_filtered_stats( $type, $filter, $args ) );
        }
        exit();
    }
}