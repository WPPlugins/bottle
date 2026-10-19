let bottleIntervalId = 0;
jQuery( document ).ready(function() {

    // if tab in in url hash, pre-select it
    let tab = (window.location.hash) ? window.location.hash.substring(1) : false;
    if ( tab !== false ) {
        bottle_set_tab( tab );
    }

    // start refreshing data
    bottle_set_refresh();

    // establish latest throttle chart on status tab
    bottle_plot_latest_rate();

    // establish metrics
    if ( tab == 'metrics' ) {
        bottle_plot_metrics();
    }

    // set up tab clicks
    jQuery('.bottle-tabs__pills > .bottle-btn').click(function() { 
        bottle_refresh_log(); bottle_set_refresh();
        let tab = jQuery('.bottle-btn.active').attr('data-id');
        if (history.pushState) {
            history.pushState({tab: tab}, null, '#' + tab);
        }

        // hack to make sure plotly is correct size when we flip back to status tab
        if ( tab == 'status' ) {
            bottle_plot_latest_rate();
        }

        // apply ajax paging to data table links on tab
        bottle_set_paging( tab );
    });

    return false;
});

window.addEventListener("popstate", (event) => {
    // select one from history
    let tab = (event.state.tab) ? event.state.tab : 'status';
    bottle_set_tab( tab );
});

function bottle_set_tab( tab ) {
    // clear tabs and panels
    jQuery('.bottle-tabs__panels > div').removeClass('active');
    jQuery('.bottle-tabs__pills > .bottle-btn').removeClass('active');

    jQuery('.bottle-tabs__pills > .bottle-btn[data-id="' + tab + '"').addClass('active');
    jQuery('.bottle-tabs__panels > div#' + tab).addClass('active');

    bottle_set_paging( tab );
}

function bottle_set_paging ( tab ) {

    // override pagination links with ajax events
    jQuery('#' + tab + ' .tablenav-pages .pagination-links a').each( function() {
        jQuery(this).click( function() {
            var paged = new URL(this.href).searchParams.get('paged');
            bottle_do_ajax( tab, paged );
            return false;
        })
    });
}

function bottle_set_refresh() {
    if (bottleIntervalId) {
        clearInterval(bottleIntervalId);
    }
    bottleIntervalId = setInterval(bottle_refresh_log, 10000);
}

function bottle_plot_metrics() {
    if (typeof bottle_heatdata !== 'undefined') {
        Plotly.newPlot('bottle-heatmap', bottle_heatdata, bottle_layout, bottle_config);
    }
    if (typeof bottle_bot_heatdata !== 'undefined') {
        Plotly.newPlot('bottle-bot-heatmap', bottle_bot_heatdata, bottle_bot_layout, bottle_bot_config);
    }
}

function bottle_plot_latest_rate() {
    if ( typeof bottle_latest_rate_data !== 'undefined' && typeof bottle_config !== 'undefined' ) {
        Plotly.newPlot('bottle-latest-rate', bottle_latest_rate_data, bottle_latest_rate_layout, bottle_config);
    }
}

// get stats for status and settings tabs via ajax
function bottle_do_stats( tab ) {
    const elem = jQuery('#bottle-stats');
    if ( ! elem ) {
        return;
    }
    const nonce = jQuery('#bottle-nonce').val();
    jQuery('#bottle-' + tab + '-spinner').show();
    jQuery.ajax({
        type: "POST",
        url: ajaxurl,
        data: {
            action: "bottle_stats_refresh",
            nonce: nonce
        },
        success: function(data) {
            const json = JSON.parse(data);
            if (json && json.last) {
                jQuery('#bottle-stats').show();
                jQuery('#bottle-stats-last').html( json.last );
                jQuery('#bottle-stats-rate').html( json.rate );
                // highlight the current rate if it's higher than 24-hour average
                if ( typeof last_day_throttle_rate !== 'undefined' && parseFloat(json.rate_raw) > 2 * parseFloat(last_day_throttle_rate) ) {
                    jQuery('#bottle-stats-rate').css('color', '#990000');
                } else if ( typeof last_day_throttle_rate !== 'undefined' && parseFloat(json.rate_raw) > parseFloat(last_day_throttle_rate) ) {
                    jQuery('#bottle-stats-rate').css('color', '#b45f06');
                } else {
                    jQuery('#bottle-stats-rate').css('color', 'black');
                }
                jQuery('#bottle-stats-time').html( json.time );
                jQuery('#bottle-stats-timeframe').html( json.timeframe );
            }

            // inelegantly clear stats before we show them; this makes sure that if a stat clears, we clear it
            jQuery('.bottle-stat-tracker').each(function () {
                jQuery(this).html('');
                jQuery(this).hide();
            });

            if (json && json.categories) {
                json.categories.forEach(item => {
                    jQuery('#stats-' + item.key).html( item.val );
                    jQuery('#stats-' + item.key).show();
                });
            }
        }
    }).done(function() {
        jQuery('#bottle-' + tab + '-spinner').hide();
    });
}

// get filtered throttle log data and display in modal
function bottle_filter_stats(tab, type, filter) {
    const elem = jQuery('#bottle-stats');
    if ( ! elem ) {
        return;
    }
    const nonce = jQuery('#bottle-nonce').val();

    var el = jQuery('#bottle-filter-dialog-data');
    el.empty();                                                         // clear content
    jQuery('#bottle-' + tab + '-spinner').show();                       // tab spinner
    jQuery('#bottle-filter-spinner').parent().removeClass('hide');      // spinner in modal; used class to avoid display:flex jquery issue
    jQuery('#bottle-filter-spinner').show();                            // modal spinner
    jQuery('#bottle-filter-dialog')[0].showModal();                     // open modal
    jQuery.ajax({
        type: "POST",
        url: ajaxurl,
        data: {
            action: "bottle_stats_filter",
            type: type,
            filter: filter,
            nonce: nonce
        },
        success: function(data) {
            const json = JSON.parse(data);
            if (json.items) {
                var table = jQuery('<table class="bottle-modal-data">');
                var tr = jQuery('<tr>');
                // todo translate
                tr.append(`<th>${bottle_string_time}</th><th>${bottle_string_ip}</th><th>${bottle_string_reason}</th><th>${bottle_string_path}</th><th>${bottle_string_ua}</th>`);
                table.append(tr);
                for(let i = 0; i < json.items.length; i++) {
                    let row = json.items[i];
                    var tr = jQuery('<tr>');
                    tr.append(`
                        <td>${row[0]}</td>
                        <td>${row[1]}</td>
                        <td>${row[2]}</td>
                        <td><span title="${row[3]}">${row[3]}</span></td>
                        <td><span title="${row[4]}">${row[4]}</span></td>
                    `);
                    table.append(tr);
                }
                
                el.append(table);
                jQuery('#bottle-filter-dialog').scrollTop(0); // hack to get to top
            }
        }
    }).done(function() {
        jQuery('#bottle-' + tab + '-spinner').hide();
        jQuery('#bottle-filter-spinner').hide(); jQuery('#bottle-filter-spinner').parent().addClass('hide');
    });
}

// ajax data table with pagination
function bottle_do_ajax(tab, page = 1) {
    const nonce = jQuery('#bottle-nonce').val();
    jQuery('#bottle-' + tab + '-spinner').show();
    jQuery.ajax({
        type: "POST",
        url: ajaxurl,
        data: {
            action: "bottle_" + tab + "_list_refresh",
            paged: page,
            nonce: nonce
        },
        success: function(data) {
            if (data) {
                const json = JSON.parse(data);
                if (json && json.rows && json.rows.length) {
                    // sets table data
                    jQuery('#' + tab + ' #the-list').html( json.rows );

                    // sets table pagination
                    jQuery('#' + tab + ' .tablenav.top .tablenav-pages').replaceWith( json.pagination.top );
                    jQuery('#' + tab + ' .tablenav.bottom .tablenav-pages').replaceWith( json.pagination.bottom );

                    // re-set the override of pagination anchor tags with ajax
                    bottle_set_paging( tab );
                }
            }
        }
    }).done(function() {
        jQuery('#bottle-' + tab + '-spinner').hide();
    });
}
// get stats for a given tab's data table via ajax
function bottle_refresh_log() {

    let tab = jQuery('.bottle-btn.active').attr('data-id');
    
    // stop the ajax refresh when we have paginated so that our display isn't overwritten
    let page = jQuery('#' + tab + ' .current-page').val();
    if ( page > 1 ) {
        return;
    }

    // stop refresh when responsive row has been expanded
    const expanded = jQuery('#' + tab + ' .bottlelist tr.is-expanded');
    if ( expanded && expanded.length > 0 ) {
        return;
    }

    switch (tab) {
        case 'settings':
            bottle_do_stats(tab);
            break;
        case 'status':
            bottle_do_stats(tab);
            break;
        case 'log':
            bottle_do_ajax('log');
            break;
        case 'requests':
            bottle_do_ajax('requests');
            break;
        case 'paths':
            bottle_do_ajax('paths');
            break;
        case 'ips':
            bottle_do_ajax('ips');
            break;
        case 'uas':
            bottle_do_ajax('uas');
            break;
        case 'metrics':
            bottle_plot_metrics();
            break;

    }
}