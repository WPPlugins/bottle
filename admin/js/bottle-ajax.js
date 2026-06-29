let bottleIntervalId = 0;
jQuery( document ).ready(function() {
    set_refresh();
    jQuery('#bottle-tabs > .nav-item').click(function() { refresh_log(); set_refresh(); }) 
});

function set_refresh() {
    if (bottleIntervalId) {
        clearInterval(bottleIntervalId);
    }
    bottleIntervalId = setInterval(refresh_log, 10000);
}

function do_stats() {
    const elem = jQuery('#bottle-stats');
    if ( ! elem ) {
        return;
    }
    const nonce = jQuery('#bottle-nonce').val();
    jQuery('#bottle-settings-spinner').show();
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
        jQuery('#bottle-settings-spinner').hide();
    });
}

function do_ajax(tab) {
    const nonce = jQuery('#bottle-nonce').val();
    jQuery('#bottle-' + tab + '-spinner').show();
    jQuery.ajax({
        type: "POST",
        url: ajaxurl,
        data: {
            action: "bottle_" + tab + "_list_refresh",
            nonce: nonce
        },
        success: function(data) {
            if (data) {
                const json = JSON.parse(data);
                if (json && json.rows && json.rows.length) {
                    jQuery('#' + tab + ' #the-list').html( json.rows );
                }
            }
        }
    }).done(function() {
        jQuery('#bottle-' + tab + '-spinner').hide();
    });
}

function refresh_log() {

    let tab = jQuery('.bottle.nav-tabs .active').attr('id');

    switch (tab) {
        case 'settings-tab':
            do_stats();
            break;
        case 'log-tab':
            do_ajax('log');
            break;
        case 'requests-tab':
            do_ajax('requests');
            break;
        case 'paths-tab':
            do_ajax('paths');
            break;
        case 'ips-tab':
            do_ajax('ips');
            break;
        case 'uas-tab':
            do_ajax('uas');
            break;
        case 'metrics-tab':
            if (typeof heatdata !== 'undefined') {
                Plotly.newPlot('bottle-heatmap', heatdata, layout, config);
            }
            if (typeof bot_heatdata !== 'undefined') {
                Plotly.newPlot('bottle-bot-heatmap', bot_heatdata, bot_layout, bot_config);
            }
            break;

    }
}