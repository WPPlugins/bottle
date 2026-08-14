<?php
defined( 'ABSPATH' ) or die( 'Error' );

require_once( 'ui-list-tables.php' );


// https://rudrastyh.com/wordpress/creating-options-pages.html

class BottleSettingsUI {
    
    private $options;

    private $page = 'bottle-settings';

    private $option_name = 'bottle-settings';
    private $option_group = 'bottle-settings-group';

    public function __construct() {
        add_action( 'admin_menu',       [$this, 'add_plugin_page']);
        add_action( 'admin_init',       [$this, 'page_init'] );
        add_action( 'admin_notices',    [$this, 'page_notice'] );

        add_action( 'admin_enqueue_scripts', [$this, 'enqueue_scripts'] );

        add_action( 'wp_ajax_bottle_requests_list_refresh',     [$this, 'ajax_requests_list_refresh'] );
        add_action( 'wp_ajax_bottle_log_list_refresh',          [$this, 'ajax_log_list_refresh'] );
        add_action( 'wp_ajax_bottle_paths_list_refresh',        [$this, 'ajax_paths_list_refresh'] );
        add_action( 'wp_ajax_bottle_ips_list_refresh',          [$this, 'ajax_ips_list_refresh'] );
        add_action( 'wp_ajax_bottle_uas_list_refresh',          [$this, 'ajax_uas_list_refresh'] );
        add_action( 'wp_ajax_bottle_stats_refresh',             [$this, 'ajax_stats_refresh'] );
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

    public function enqueue_scripts( $hook_suffix ) {

        // avoid clobbering wordpress
        if ( str_ends_with( $hook_suffix, 'bottle-settings' ) ) {
            wp_enqueue_style( 'bootstrap-css', plugin_dir_url( __FILE__ ) . '../assets/css/bootstrap.min.css', [], BOTTLE_VERSION );
            wp_enqueue_script( 'bootstrap-js', plugin_dir_url( __FILE__ ) . '../assets/js/bootstrap.bundle.min.js', ['jquery'], BOTTLE_VERSION, ['in_footer' => true] );

            wp_enqueue_script( 'bottle-plotly', plugin_dir_url( __FILE__ ) . 'js/plotly-3.7.0.min.js', ['jquery'], BOTTLE_VERSION, ['in_footer' => true] );

            wp_enqueue_style( 'bottle-style', plugin_dir_url( __FILE__ ) . 'css/bottle-admin-style.css', ['bootstrap-css'], BOTTLE_VERSION );
            wp_enqueue_script( 'bottle-ajax', plugin_dir_url( __FILE__ ) . 'js/bottle-ajax.js', ['jquery'], BOTTLE_VERSION, ['in_footer' => true] );
        }
    }

    /**
     * Register and add settings
     */
    public function page_init()
    {

        // back door action=rebuild to manually rebuild the sidecars from the settings page
        // and action=ip to manually refresh the IP address lists
        $query = array_key_exists('QUERY_STRING', $_SERVER) ? sanitize_text_field(wp_unslash($_SERVER['QUERY_STRING'])) : '';
        preg_match('/action=(rebuild|ip)/', $query, $query_matches, PREG_OFFSET_CAPTURE);
        if ( $query_matches and sizeof($query_matches) == 2 ) {
            switch($query_matches[1][0]) {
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
                add_settings_field(
                    $setting,                                       // ID
                    $setting_data['name'],                          // Title 
                    [ $this, $setting_data['type'] . '_callback' ], // Callback
                    $this->page,                                    // Page
                    'bottle_settings_section_' . $group,            // Section
                    [
                        'id' => $setting,
                        'default' => $setting_data['default'],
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

        // Set class property
        $this->options = get_option( $this->option_name );

        $logging_enabled = ($this->options) ? (array_key_exists('logging_enabled', $this->options) ? $this->options['logging_enabled'] : false) : false;
        $requests_enabled = ($this->options) ? (array_key_exists('logging_requests_enabled', $this->options) ? $this->options['logging_requests_enabled'] : false) : false;

        $object_cache_enabled = wp_using_ext_object_cache();

        // get metrics tab data
        if ( $logging_enabled ) {
            // get data for the throttle metrics
            list( $cats, $intervals, $hours ) = BottleAdminUtils::get_stats_for_metrics();

            // get data for the bot metrics
            list( $bot_uas, $bot_intervals, $bot_hours ) = BottleAdminUtils::get_stats_for_metrics( 'bot' );
        }

        $nonce = wp_create_nonce('bottle_nonce');
        ?>
        <div class="wrap">
            <?php
            if ( $logging_enabled and $cats and $intervals and $hours ) {
            ?>
            <script type="text/javascript">

                const categories = [
                    <?php
                    $filtered = array_filter($cats, function($cat) {
                        return $cat != 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        // hack to capitalize "IP"
                        if ($cat == BOTTLE_REASON_SESSION_IPS) {
                            $cat = 'session_IPs';
                        }
                        // hack to capitalize words
                        $new = ucwords(str_replace('_', ' ', $cat));
                        echo "'" . esc_attr($new) . "',";
                    }
                    ?>
                ];

                const pow_categories = [
                    <?php
                    $filtered = array_filter($cats, function($cat) {
                        return $cat == 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        $new = str_replace('_', ' ', $cat);
                        echo "'" . esc_attr($new) . "',";
                    }
                    ?>
                ];

                const interval_data = [
                    <?php
                    foreach ($hours as $hour) {
                        echo "'" . esc_attr($intervals[$hour]['adj_date']) . "',";
                    }
                    ?>
                ];

                const multi = [
                    <?php
                    $filtered = array_filter($cats, function($cat) {
                        return $cat != 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    foreach ($filtered as $cat => $count) {
                        echo '[';
                        foreach ($intervals as $item) {
                            if (array_key_exists($cat, $item)) {
                                echo esc_attr($item[$cat]) . ",";
                            } else {
                                echo "0,";
                            }
                        }
                        echo '],';
                    }
                    ?>
                ];
                const pow_multi = [
                    <?php
                    $filtered = array_filter($cats, function($cat) {
                        return $cat == 'PoW_solved';
                    }, ARRAY_FILTER_USE_KEY);
                    $max_pow_solved = 0; // for setting dtick on the colorbar
                    foreach ($filtered as $cat => $count) {
                        echo '[';
                        foreach ($intervals as $item) {
                            if (array_key_exists($cat, $item)) {
                                if ($item[$cat] > $max_pow_solved) {
                                    $max_pow_solved = $item[$cat];
                                }
                                echo esc_attr($item[$cat]) . ",";
                            } else {
                                echo "0,";
                            }
                        }
                        echo '],';
                    }
                    ?>
                ];

                const fierycolors = [
                    [0, 'rgb(240, 240, 240)'],
                    [0.01, 'rgb(255, 255, 0)'],
                    [0.5, 'rgb(255, 0, 0)'],
                    [1, 'rgb(0, 0, 0)'],
                ];

                const happycolors = [
                    [0, 'rgb(228, 228, 228)'],
                    [1, 'rgb(0, 0, 255)'],
                ]

                const heatdata = [
                    {
                        z: multi,
                        x: interval_data,
                        y: categories,
                        type: 'heatmap',
                        yaxis: 'y1',
                        hoverongaps: false,
                        autocolorscale: false,
                        colorscale: fierycolors,
                        colorbar: {len: 1, xanchor: 'right', ypad: 0, xpad: 10},
                        xgap: 1,
                        ygap: 1,
                        hovertemplate:  '<i>Throttle</i>: %{y}<br />' +
                                        '<b>Qty</b>: %{z}<br />' +
                                        '<b>Date</b>: %{x}',
                        name: '',
                    },
                    <?php
                    // hide pow chart if unused
                    if ( array_search( 'PoW_solved', array_keys($cats) ) !== false ) {
                    ?>
                    {
                        z: pow_multi,
                        x: interval_data,
                        y: pow_categories,
                        type: 'heatmap',
                        yaxis: 'y2',
                        hoverongaps: false,
                        autocolorscale: false,
                        colorscale: happycolors,
                        colorbar: {len: 0.5, xanchor: 'left'<?php if ($max_pow_solved <= 5) { echo ', dtick: 1'; } ?>},
                        xgap: 1,
                        ygap: 1,
                        hovertemplate:  '<i>PoW</i>: %{y}<br />' +
                                        '<b>Qty</b>: %{z}<br />' +
                                        '<b>Date</b>: %{x}',
                        name: '',
                    }
                    <?php
                    }
                    ?>

                ];

                const layout = {
                    xaxis:  {domain: [0.02, 0.94]},
                    yaxis:  {domain: [0, 0.75], automargin: true,},
                    yaxis2: {domain: [0.75, 1.0]},
                    height: (categories.length * 30) > 500 ? categories.length * 30 : 500,
                }

                const config = {
                    responsive: true,
                    displayModeBar: false,
                }
                
            </script>
            <?php
            } /* end metrics */

            if ( $logging_enabled and $bot_uas and $bot_intervals and $bot_hours ) {
            ?>
            <script type="text/javascript">

                // used for hover
                const bot_categories = [
                    <?php
                    foreach ($bot_uas as $cat => $count) {
                        $new = str_replace('_', ' ', $cat);
                        $vpos = strpos($new, '::verified');
                        $upos = strpos($new, '::unverified');
                        if ( $vpos !== false ) {
                            echo "'" . esc_attr__('Verified', 'bottle') . ': ' . esc_attr(substr($new, 0, $vpos)) . "',";
                        } else if ( $upos !== false ) {
                            echo "'" . esc_attr__('Not Verified', 'bottle') . ': ' . esc_attr(substr($new, 0, $upos)) . "',";
                        } else {
                            echo "'" . esc_attr($new) . "',";
                        }
                    }
                    ?>
                ];

                // used for shorter y axis labels
                const bot_ticktext = [
                    <?php
                    foreach ($bot_uas as $cat => $count) {
                        $new = BottleBot::bot_friendly_name($cat);
                        $new = (strlen($new) > 30) ? substr($new,0,30) . '...' : $new;
                        if ( str_ends_with($cat, '::verified') ) {
                            echo "'<span style=\"color:blue\">" . esc_attr__('Verified', 'bottle') . ": " . esc_attr($new) . "</span>',";
                        } else if ( str_ends_with($cat, '::unverified') ) {
                            echo "'<span style=\"color:darkorange\">" . esc_attr__('Not Verified', 'bottle') . ": " . esc_attr($new) . "</span>',";
                        } else {
                            echo "'" . esc_attr($new) . "',";
                        }
                    }
                    ?>
                ];

                const bot_interval_data = [
                    <?php
                    foreach ($bot_hours as $hour) {
                        echo "'" . esc_attr($bot_intervals[$hour]['adj_date']) . "',";
                    }
                    ?>
                ];

                const bot_multi = [
                    <?php
                    foreach ($bot_uas as $cat => $count) {
                        echo '[';
                        foreach ($bot_intervals as $item) {
                            if (array_key_exists($cat, $item)) {
                                echo esc_attr($item[$cat]) . ",";
                            } else {
                                echo "0,";
                            }
                        }
                        echo '],';
                    }
                    ?>
                ];

                const bot_fierycolors = [
                    [0, 'rgb(240, 240, 240)'],
                    [0.01, 'rgb(255, 255, 0)'],
                    [0.5, 'rgb(255, 0, 0)'],
                    [1, 'rgb(0, 0, 0)'],
                ];

                const bot_heatdata = [
                    {
                        z: bot_multi,
                        x: bot_interval_data,
                        y: bot_categories,
                        type: 'heatmap',
                        yaxis: 'y1',
                        hoverongaps: false,
                        autocolorscale: false,
                        colorscale: bot_fierycolors,
                        colorbar: {len: (bot_categories.length <= 25) ? 1 : 0.5, lenmode: 'fraction', xanchor: 'right', ypad: 0, xpad: 10},
                        xgap: 1,
                        ygap: 1,
                        hovertemplate:  '<i>Bot</i>: %{y}<br />' +
                                        '<b>Qty</b>: %{z}<br />' +
                                        '<b>Date</b>: %{x}',
                        name: '',
                    },

                ];

                const bot_layout = {
                    xaxis: {domain: [0.1, 0.94]},
                    yaxis: {
                        automargin: true, 
                        domain: [0, 1.0],
                        ticktext: bot_ticktext,
                        tickmode: 'array',
                        tickvals: bot_categories,
                    },
                    height: (bot_categories.length * 30) > 500 ? bot_categories.length * 30 : 500,
                }

                const bot_config = {
                    responsive: true,
                    displayModeBar: false,
                }
                
            </script>
            <?php
            } /* end bot metrics */
            ?>
            <pre style="color: #276d27;">
██████╗  ██████╗ ████████╗████████╗██╗     ███████╗
██╔══██╗██╔═══██╗╚══██╔══╝╚══██╔══╝██║     ██╔════╝
██████╔╝██║   ██║   ██║      ██║   ██║     █████╗  
██╔══██╗██║   ██║   ██║      ██║   ██║     ██╔══╝  
██████╔╝╚██████╔╝   ██║      ██║   ███████╗███████╗
╚═════╝  ╚═════╝    ╚═╝      ╚═╝   ╚══════╝╚══════╝
            </pre>

            <ul class="bottle nav nav-tabs" id="bottle-tabs" role="tablist">
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link active" id="settings-tab" data-bs-toggle="tab" data-bs-target="#settings" type="button" role="tab" aria-controls="settings" aria-selected="true"><?php esc_html_e('Settings', 'bottle') ?></button>
                </li>
                <?php if ( $requests_enabled ) { ?>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="requests-tab" data-bs-toggle="tab" data-bs-target="#requests" type="button" role="tab" aria-controls="requests" aria-selected="false"><?php esc_html_e('Requests', 'bottle') ?></button>
                </li>
                <?php } ?>
                <?php if ( $logging_enabled ) { ?>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="metrics-tab" data-bs-toggle="tab" data-bs-target="#metrics" type="button" role="tab" aria-controls="metrics" aria-selected="false"><?php esc_html_e('Metrics', 'bottle') ?></button>
                </li>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="log-tab" data-bs-toggle="tab" data-bs-target="#log" type="button" role="tab" aria-controls="log" aria-selected="false"><?php esc_html_e('Log', 'bottle') ?></button>
                </li>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="uas-tab" data-bs-toggle="tab" data-bs-target="#uas" type="button" role="tab" aria-controls="uas" aria-selected="false"><?php esc_html_e('UAs', 'bottle') ?></button>
                </li>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="paths-tab" data-bs-toggle="tab" data-bs-target="#paths" type="button" role="tab" aria-controls="paths" aria-selected="false"><?php esc_html_e('Paths', 'bottle') ?></button>
                </li>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="ips-tab" data-bs-toggle="tab" data-bs-target="#ips" type="button" role="tab" aria-controls="ips" aria-selected="false"><?php esc_html_e('IPs', 'bottle') ?></button>
                </li>
                <?php } ?>
                <li class="bottle nav-item" role="presentation">
                    <button class="nav-link" id="docs-tab" data-bs-toggle="tab" data-bs-target="#docs" type="button" role="tab" aria-controls="docs" aria-selected="false"><?php esc_html_e('Docs', 'bottle') ?></button>
                </li>
            </ul>
            <div class="tab-content" id="bottle-tab-content">

                <div class="tab-pane fade show active" id="settings" role="tabpanel" aria-labelledby="settings-tab">
                    <h2>
                        <?php esc_html_e('Bottle Settings', 'bottle') ?>
                        <div id="bottle-settings-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>
                    </h2>
                    <div>
                        <p>
                            <?php echo $this->format_tags( esc_html__(
                                "Bottle is a bot throttle that can help protect WordPress sites from attacks. Bottle uses a JWT-based session as one measure of bot activity, and uses cache/transients to track other activity. When a persistent object cache is available, Bottle will use its wp_cache_incr method. Otherwise, Bottle will fall back to use get_transient and set_transient functions, which reduces its performance. Bottle is not a firewall and will not block or sanitize malicious attacks. However, since such attacks are typically performed in large quantities, Bottle can be effective at slowing them. All Bottle throttles are temporary and are released after their respective measurement time windows."
                            , 'bottle')) ?>
                        </p>
                    </div>
                    <div>
                        <?php
                        if ( $logging_enabled ) { 
                            $display_stats = ($this->get_stats()['last']) ? '' : 'none';
                        ?>
                        <div id="bottle-stats" class="bottle-stats-flex container" style="display: <?php echo esc_html($display_stats) ?>">
                            <div class="row">
                                <div class="col"><div class="p-3 bottle-stats-box"><?php esc_html_e('Latest Activity:', 'bottle') ?><br /><span id="bottle-stats-last"><?php echo esc_html($this->get_stats()['last']) ?></span></div></div>
                                <div class="col"><div class="p-3 bottle-stats-box"><?php esc_html_e('Rate:', 'bottle') ?><br /><span id="bottle-stats-rate"><?php echo esc_html($this->get_stats()['rate']) ?><span></div></div>
                                <div class="col"><div class="p-3 bottle-stats-box"><?php esc_html_e('Current Time', 'bottle') ?><br /><span id="bottle-stats-time"><?php echo esc_html($this->get_stats()['time']) ?></span></div></div>
                            </div>
                            <div id="bottle-stats-timeframe"><?php echo esc_html($this->get_stats()['timeframe']) ?></div>
                        </div>
                        <?php 
                        } 
                        ?>
                        <p>
                            <?php esc_html_e('Client IP Address:', 'bottle') ?>
                            <?php echo esc_html(BottleUtils::get_the_user_ip()); ?><br />
                            <?php echo $this->format_tags( esc_html__(
                                "The client IP address is displayed to make sure Bottle can appropriately perform its measurement on the correct IP. When a website is configured behind a proxy, Bottle relies on both REMOTE_ADDR and HTTP_X_FORWARDED_FOR to identify a connecting client's IP address. If this IP address is blank or incorrect, do not enable Bottle, and please review your site's configuration. Bottle does not rely solely on HTTP_X_FORWARDED_FOR because it can be easily spoofed."
                            , 'bottle')) ?>
                        </p>
                        <p>
                            <?php esc_html_e('Object Cache:', 'bottle') ?>
                            <?php if ( $object_cache_enabled ) { ?>
                                <span style="color: green;">
                                    <?php esc_html_e('Enabled', 'bottle'); ?>
                                </span>
                            <?php } else { ?>
                                <span style="color: darkorange;">
                                    <?php esc_html_e('Disabled', 'bottle'); ?>
                                </span>
                                <br />
                                <?php esc_html_e('Important: an object cache such as Redis is recommended for performance.', 'bottle'); ?>
                            <?php } ?>
                        </p>
                    </div>
                    <br />
                    <form method="post" action="options.php">
                    <?php
                        // This prints out all hidden setting fields
                        wp_nonce_field( 'bottle-nonce', 'bottle-nonce' );
                        settings_errors( $this->page . '_errors' );
                        settings_fields( $this->option_group );
                        do_settings_sections( $this->page );
                        submit_button(); 
                    ?>
                    </form>
                </div>

                <div class="tab-pane fade" id="docs" role="tabpanel" aria-labelledby="docs-tab">
                    <div>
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

                <div class="tab-pane fade" id="requests" role="tabpanel" aria-labelledby="requests-tab">
                    <h2>
                        <?php esc_html_e('Requests', 'bottle') ?>
                        <div id="bottle-requests-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>
                    </h2>
                    <p>
                        <?php esc_html_e(
                            "This is a live view of all requests to WordPress. Its purpose is to help you to configure Bottle's throttle settings. Once configured, please disable the \"Request Logging Enabled\" setting, as this feature writes each request to a log file. Each of the tests under Exclude, Session, and Request correspond to settings. Each can be enabled or disabled."
                        , 'bottle') ?>
                    </p>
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
                    <?php
                    if ( $requests_enabled ) {
                        $table = new Bottle_Requests_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

                <div class="tab-pane fade" id="metrics" role="tabpanel" aria-labelledby="metrics-tab">
                    <div class="bottle-settings-box">
                        <h2>
                            <?php esc_html_e('Throttle Metrics', 'bottle') ?>
                            <!--<div id="bottle-metrics-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>-->
                        </h2>
                        <p>
                            <?php esc_html_e(
                                "This is a heatmap showing the throttle actions performed by Bottle, grouped hourly."
                            , 'bottle') ?>
                        </p>
                        <div id="bottle-heatmap"></div>
                    </div>

                    <div class="bottle-settings-box">
                        <h2>
                            <?php esc_html_e('Bot Metrics', 'bottle') ?>
                        </h2>
                        <p>
                            <?php esc_html_e(
                                "This is a heatmap showing bot activity, grouped hourly. Note that malicious bots will likely forge their user agent. Bots for which Bottle has verified the IP address will be indicated as \"Verified\". Those indicated as \"Not Verified\" are bots which may be forging their user agent."
                            , 'bottle') ?>
                        </p>
                        <div id="bottle-bot-heatmap"></div>
                    </div>
                </div>

                <div class="tab-pane fade" id="log" role="tabpanel" aria-labelledby="log-tab">
                    <h2>
                        <?php esc_html_e('Throttle Log', 'bottle') ?>
                        <div id="bottle-log-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>
                    </h2>
                    <p>
                        <?php esc_html_e(
                            "This is a live view of all throttle-related actions taken by Bottle. It is not a view of all requests. An all requests view can be enabled for configuration/debugging purposes by enabling \"Request Logging Enabled.\" The actions logged here are Throttle or proof-of-work (PoW), if enabled."
                        , 'bottle') ?>
                    </p>
                    <?php
                    if ( $logging_enabled ) {
                        $table = new Bottle_Throttle_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

                <div class="tab-pane fade" id="uas" role="tabpanel" aria-labelledby="uas-tab">
                    <h2>
                        <?php esc_html_e('UAs', 'bottle') ?>
                        <div id="bottle-uas-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>
                    </h2>
                    <p>
                        <?php esc_html_e("This is a live view of all throttled User Agents (last 1000 throttle log entries).", 'bottle') ?>
                    </p>
                    <?php
                    if ( $logging_enabled ) {
                        $table = new Bottle_UAs_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>

                <div class="tab-pane fade" id="paths" role="tabpanel" aria-labelledby="paths-tab">
                    <h2>
                        <?php esc_html_e('Paths', 'bottle') ?>
                        <div id="bottle-paths-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>
                    </h2>
                    <p>
                        <?php esc_html_e("This is a live view of all throttled paths (last 1000 throttle log entries).", 'bottle') ?>
                    </p>
                    <?php
                    if ( $logging_enabled ) {
                        $table = new Bottle_Paths_List();
                        $table->prepare_items();
                        $table->display();
                    }
                    ?>
                </div>
                
                <div class="tab-pane fade" id="ips" role="tabpanel" aria-labelledby="ips-tab">
                    <h2>
                        <?php esc_html_e('IPs', 'bottle') ?>
                        <div id="bottle-ips-spinner" class="spinner-grow spinner-grow-sm text-secondary ms-auto" style="display: none; margin-bottom: 0.2em;" role="status" aria-hidden="true"></div>
                    </h2>
                    <p>
                        <?php esc_html_e("This is a live view of all throttled IPs (last 1000 throttle log entries).", 'bottle') ?>
                    </p>
                    <?php
                    if ( $logging_enabled ) {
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
     * Sanitize each setting field as needed
     *
     * @param array $input Contains all settings fields as array keys
     */
    public function sanitize( $input ) {
        BottleUtils::debug_log(print_r($input,true));
        $s = new BottleSettings();
        foreach ( $input as $key => $value ) {
            
            $key = sanitize_text_field(wp_unslash( $key ));
            $value = sanitize_text_field(wp_unslash( $value ));

            $type = $s->get_field_type( $key );
            BottleUtils::debug_log( sprintf('%s (%s) => %s', $key, $type, $value ) );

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
                case 'pipestring':
                    $input[$key] = $value;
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
        // note: closes the flex box div from before_section
        printf(
            '   <div id="%s" style="margin-left: auto; padding-top: 10px;">
                    <p style="color: %s; display: none;" id="stats-%s" class="bottle-stat-tracker"></p>
                </div>
            </div>
            <p>%s</p>',
            esc_attr( $args['key'] ),
            esc_attr( $color ),
            esc_attr( $args['key'] ),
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
        printf(
            '<span style="margin-left: 1em; font-size: .8em; color: #555;">' . esc_html__('Default', 'bottle') . ': %s</span>',
            esc_html( $args['default'] )
        );
    }
    public function number_callback( $args ) {
        $this->field_callback( $args );
    }
    public function pipestring_callback( $args ) {
        $this->field_callback( $args );
    }
    public function string_callback( $args ) {
        $this->field_callback( $args );
    }
    public function pathstring_callback( $args ) {
        $this->field_callback( $args );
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
            isset( $_GET[ 'page' ] ) 
            && $this->page == $_GET[ 'page' ]
            && isset( $_GET[ 'settings-updated' ] ) 
            && true == $_GET[ 'settings-updated' ]
        ) {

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
        $data = BottleAdminUtils::log_to_array( BottleAdminUtils::read_file( BottleUtils::get_log_file_path(), 1000 ) );

        $categories = [];
        foreach ( $data as $item ) {
            $cat = $item[2];
            if ( array_key_exists($cat, $categories ) ) {
                $categories[$cat] = $categories[$cat] + 1;
            } else {
                $categories[$cat] = 1;
            }
        }
        arsort($categories);

        $new = [];
        for ( $i = 0; $i < sizeof($data); $i++ ) {
            if (is_array($data[$i]) and sizeof($data[$i]) == 7) {
                array_push( $new, $data[$i] );
            }
        }
        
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
        $start = $first[0];
        $end = $last[0];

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

            $stats['time'] = sprintf( '%s', esc_html($now->format('Y-m-d H:i:s T')) );

            /* translators: hour or hours elapsed */
            $interval_string = sprintf( _n( '%s hour', '%s hours', $interval->format('%h'), 'bottle'), number_format_i18n( $interval->format('%h') ) );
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
        return $stats;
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
            echo json_encode($this->get_stats());
        }
        exit();
    }
}