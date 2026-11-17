let bottleIntervalId = 0;
jQuery( document ).ready(function() {

    // if tab in in url hash, pre-select it
    let tab = (window.location.hash) ? window.location.hash.substring(1) : false;
    if ( tab !== false ) {
        bottle_set_tab( tab );
    }

    // filter links carry their (untrusted) values in data-* attributes; use attr() rather
    // than data() so values are always passed as strings
    // Enter or Space on a focused link opens the popup too, the same as a click
    jQuery(document).on('keydown', '.bottle-filter-link', function( ev ) {
        if ( ev.key === 'Enter' || ev.key === ' ' ) {
            ev.preventDefault();
            jQuery(this).trigger('click');
        }
    });
    jQuery(document).on('click', '.bottle-filter-link', function() {
        const link = jQuery(this);
        bottle_filter_stats( link.attr('data-tab'), link.attr('data-type'), link.attr('data-filter'), link.attr('data-type') === 'action' ? link.text().trim() : '' );
    });

    // start refreshing data
    bottle_set_refresh();

    // establish latest throttle chart on status tab; it (re)draws itself whenever
    // its container becomes visible, e.g. switching tabs or after a settings save
    bottle_watch_latest_rate();

    // establish metrics
    if ( tab == 'metrics' ) {
        bottle_plot_metrics();
    }

    // enable recommended defaults: saves immediately, then reloads on the settings tab
    jQuery(document).on('click', '#bottle-enable-recommended', function() {
        const strings = ( typeof bottleRecommended !== 'undefined' ) ? bottleRecommended : {
            confirm: 'Enable and save the recommended Bottle settings?',
            failed: 'Error: the recommended settings could not be saved.'
        };
        if ( ! window.confirm( strings.confirm ) ) {
            return;
        }
        const button = jQuery(this).prop('disabled', true);
        jQuery('#bottle-settings-spinner').show();
        jQuery.ajax({
            type: 'post',
            dataType: 'json',
            url: ajaxurl,
            data: {
                action: 'bottle_enable_recommended',
                nonce: jQuery('#bottle-nonce').val()
            },
            success: function( json ) {
                if ( json && json.success ) {
                    // reload with settings-updated=true so wordpress shows its standard
                    // "Settings saved." notice, same as a normal save via the form
                    const url = new URL( window.location.href );
                    url.searchParams.set( 'settings-updated', 'true' );
                    url.hash = 'settings';
                    window.location.href = url.toString();
                } else {
                    alert( strings.failed );
                }
            },
            error: function() {
                alert( strings.failed );
            },
            complete: function() {
                button.prop('disabled', false);
                jQuery('#bottle-settings-spinner').hide();
            }
        });
    });

    // set up tab clicks
    jQuery('.bottle-tabs__pills > .bottle-btn').click(function() { 
        bottle_refresh_log(); bottle_set_refresh();
        let tab = jQuery('.bottle-btn.active').attr('data-id');
        if (history.pushState) {
            history.pushState({tab: tab}, null, '#' + tab);
        }

        // apply ajax paging to data table links on tab
        bottle_set_paging( tab );
    });

    // arriving from the dashboard widget's chart: ?bottle_log_hour=2026-11-07 14:00 shows that
    // hour in the Log tab. The parameter is then dropped from the address, so a reload or a
    // bookmark doesn't apply it again
    const url = new URL( window.location.href );
    const log_hour = url.searchParams.get( 'bottle_log_hour' );
    if ( log_hour ) {
        bottle_heat_open_log( log_hour );
        url.searchParams.delete( 'bottle_log_hour' );
        if ( history.replaceState ) {
            history.replaceState( history.state, '', url.toString() );
        }
    }

    return false;
});

window.addEventListener("popstate", (event) => {
    // select one from history. event.state is null when only the #hash changed (a typed or
    // linked #log, rather than a tab click), so fall back to the hash, then the status tab
    let tab = ( event.state && event.state.tab ) || window.location.hash.substring(1) || 'status';
    bottle_set_tab( tab );
});

function bottle_set_tab( tab ) {
    // clear tabs and panels
    jQuery('.bottle-tabs__panels > div').removeClass('active');
    jQuery('.bottle-tabs__pills > .bottle-btn').removeClass('active');

    jQuery('.bottle-tabs__pills > .bottle-btn[data-id="' + tab + '"]').addClass('active');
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
    if ( typeof bottle_heatmap_spec !== 'undefined' ) {
        bottle_draw_heatmap( bottle_heatmap_spec );
    }
    if ( typeof bottle_bot_heatmap_spec !== 'undefined' ) {
        bottle_draw_heatmap( bottle_bot_heatmap_spec );
    }
}

// below this width a heatmap is drawn without row labels, which otherwise take most of the width
// and leave the cells too narrow to use. The row's name is shown in the tooltip instead
const BOTTLE_HEAT_COMPACT_PX = 600;
function bottle_heat_is_compact( el ) {
    return el.offsetWidth > 0 && el.offsetWidth < BOTTLE_HEAT_COMPACT_PX;
}
// touch screens have no hover: a tap shows the tooltip and it stays until the next tap or a scroll
const bottle_is_touch = !! ( window.matchMedia && window.matchMedia('(hover: none)').matches );

// plotly resizes a chart itself, but the row labels are fixed when it's drawn: redraw a heatmap
// when its width crosses the compact breakpoint (rotating a phone, resizing the window)
let bottleHeatResizeTimer = null;
window.addEventListener( 'resize', () => {
    clearTimeout( bottleHeatResizeTimer );
    bottleHeatResizeTimer = setTimeout( () => {
        [ typeof bottle_heatmap_spec !== 'undefined' ? bottle_heatmap_spec : null,
          typeof bottle_bot_heatmap_spec !== 'undefined' ? bottle_bot_heatmap_spec : null ].forEach( ( spec ) => {
            const el = spec ? document.getElementById( spec.el ) : null;
            if ( el && el.offsetWidth > 0 && el.dataset.bottleCompact !== undefined
                 && ( el.dataset.bottleCompact === '1' ) !== bottle_heat_is_compact( el ) ) {
                bottle_draw_heatmap( spec );
            }
        } );
    }, 200 );
} );

function bottle_plot_latest_rate() {
    const el = document.getElementById('bottle-latest-rate');
    if ( ! el || typeof Plotly === 'undefined' || typeof bottle_latest_rate_data === 'undefined' ) {
        return;
    }
    // plotly sizes itself from its container, so drawing into a hidden tab gives a
    // broken chart; skip it and let the resize observer draw it once it's visible
    if ( el.offsetWidth === 0 ) {
        return;
    }
    const config = ( typeof bottle_latest_rate_config !== 'undefined' ) ? bottle_latest_rate_config : { responsive: true, displayModeBar: false };
    Plotly.newPlot( el, bottle_latest_rate_data, bottle_latest_rate_layout, config );
    if ( typeof bottle_bind_latest_rate_readout === 'function' ) {
        bottle_bind_latest_rate_readout();
    }
}

// draw the status chart now if visible, and again whenever its container goes
// from hidden to visible (tab switch, back/forward, stats appearing via ajax)
function bottle_watch_latest_rate() {
    const el = document.getElementById('bottle-latest-rate');
    if ( ! el ) {
        return;
    }
    bottle_plot_latest_rate();
    if ( typeof ResizeObserver === 'undefined' ) {
        return;
    }
    // a hidden element (display:none, e.g. an inactive tab) has offsetWidth 0. A ResizeObserver
    // fires whenever the element's size changes, including going from 0 wide to visible
    let wasVisible = el.offsetWidth > 0;
    new ResizeObserver( () => {
        const visible = el.offsetWidth > 0;
        if ( visible && ! wasVisible ) {
            bottle_plot_latest_rate();
        }
        wasVisible = visible;
    } ).observe( el );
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
                jQuery('#bottle-stats-empty').hide();
                jQuery('.bottle-chart, #bottle-latest-rate').show(); // the resize observer draws the chart
                jQuery('#bottle-stats-last').html( json.last );
                jQuery('#bottle-stats-rate').html( json.rate );
                // highlight the current rate if it's higher than 24-hour average
                const rateEl = jQuery('#bottle-stats-rate').removeClass('is-elevated is-high');
                if ( typeof bottle_last_day_throttle_rate !== 'undefined' ) {
                    const avg = parseFloat(bottle_last_day_throttle_rate);
                    const rate = parseFloat(json.rate_raw);
                    if ( rate > 2 * avg ) {
                        rateEl.addClass('is-high');
                    } else if ( rate > avg ) {
                        rateEl.addClass('is-elevated');
                    }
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

// -- log entries popup --
// opened by clicking an IP, user agent, reason or path in the log tables. The header (what was
// clicked, how many entries) stays put and only the body scrolls; the popup is as tall as its
// rows, up to the screen height. On phones the rows become stacked cards (see the css).
let bottleFilterSeq = 0;   // latest lookup, so a slow earlier response can't overwrite a newer one

const BOTTLE_FILTER_COLUMNS = [
    // key: the bottle_filter_strings label; the column for the clicked type is left out, because
    // every row would repeat the same value (it's shown in the title instead)
    { key: 'time',   type: null },
    { key: 'ip',     type: 'ip' },
    { key: 'reason', type: 'action' },
    { key: 'path',   type: 'path' },
    // bot: server-built markup (json.bots); left out when filtering by user agent, where every
    // row is the same bot and the title shows it instead
    // bot_type: the category pills in a column of their own (blank heading), so the bot names
    // beside them line up, as in the tables
    { key: 'bot_type', type: 'ua' },
    { key: 'bot',    type: 'ua' },
    { key: 'ua',     type: 'ua' },
];

// popup column -> the table filter field it fills (data-filter on the filter bar inputs)
const BOTTLE_POPUP_FILTERS = { ip: 'ip', path: 'path', ua: 'ua', reason: 'action' };

// Clicked an ip, path or user agent in the popup: close it, then filter the table in the tab that's
// open. Only the log, uas, paths and ips tabs have filters, so from any other tab it goes to the log.
// The other filters are cleared first, so the table shows everything for the clicked value.
// A bot type pill in a table opens the popup with the log entries of that type; everything else
// (and a pill inside the popup) filters the table, see bottle_apply_popup_filter
function bottle_popup_filter_clicked( el ) {
    if ( el.dataset.filterKey === 'category' && ! el.closest('#bottle-filter-dialog') ) {
        const tab = jQuery('.bottle-tabs__pills > .bottle-btn.active').attr('data-id') || 'log';
        bottle_filter_stats( tab, 'category', el.dataset.filterValue, el.dataset.label || '' );
        return;
    }
    bottle_apply_popup_filter( el.dataset.filterKey, el.dataset.filterValue );
}

function bottle_apply_popup_filter( key, value ) {
    const dialog = document.getElementById('bottle-filter-dialog');
    if ( dialog && dialog.open ) {
        dialog.close();
    }
    let tab = jQuery('.bottle-tabs__pills > .bottle-btn.active').attr('data-id');
    if ( ! jQuery('#bottle-' + tab + '-filters').length ) {
        tab = 'log';
        if ( ! jQuery('#bottle-log-filters').length ) {
            return; // logging is off, so there's no table to filter
        }
        // a native click, not jQuery's trigger(): trigger runs the jQuery tab handler (refresh, #hash)
        // before bottle-admin.js has switched the active tab, so it would act on the old tab
        const pill = document.querySelector('.bottle-tabs__pills > .bottle-btn[data-id="log"]');
        if ( pill ) {
            pill.click();
        }
    }
    const bar = jQuery('#bottle-' + tab + '-filters');
    const field = bar.find('[data-filter="' + key + '"]');
    // a dropdown (action) can only take one of its own options
    if ( field.is('select') && ! field.find('option').filter( function() { return this.value === value; } ).length ) {
        return;
    }
    bar.find('[data-filter]').val('');
    field.val( value );
    bottle_tab_filters_changed( tab );
    if ( field[0] ) {
        field[0].scrollIntoView( { block: 'center', behavior: 'smooth' } );
    }
}

jQuery( function() {
    jQuery(document).on( 'click', '.bottle-popup-filter', function() {
        bottle_popup_filter_clicked( this );
    } );
    // Enter or Space on a focused value does the same as a click
    jQuery(document).on( 'keydown', '.bottle-popup-filter', function( ev ) {
        if ( ev.key === 'Enter' || ev.key === ' ' ) {
            ev.preventDefault();
            bottle_popup_filter_clicked( this );
        }
    } );
} );

function bottle_filter_stats( tab, type, filter, label ) {
    const dialog = document.getElementById('bottle-filter-dialog');
    if ( ! dialog || typeof bottle_filter_strings === 'undefined' ) {
        return;
    }
    const strings = bottle_filter_strings;
    const seq = ++bottleFilterSeq;
    const titleKey = type === 'action' ? 'reason' : type;
    // a reason or bot type reads as a plain label; ips, paths and user agents as code
    const isLabel = ( type === 'action' || type === 'category' );

    // header: "Path: /0.gif"; the value is text, never html
    const title = document.getElementById('bottle-filter-dialog-title');
    const value = document.createElement('span');
    // ips, paths and user agents read best in monospace; a reason is a plain label
    value.className = 'bottle-dialog__value' + ( isLabel ? ' is-label' : '' );
    value.textContent = label || filter;
    title.replaceChildren( document.createTextNode( ( strings[ titleKey ] || '' ) + ': ' ), value );

    const meta = document.getElementById('bottle-filter-dialog-meta');
    const loading = document.getElementById('bottle-filter-dialog-loading');
    const empty = document.getElementById('bottle-filter-dialog-empty');
    const data = document.getElementById('bottle-filter-dialog-data');
    meta.textContent = '';
    data.replaceChildren();
    empty.hidden = true;
    loading.hidden = false;
    if ( ! dialog.open ) {
        dialog.showModal();
    }

    jQuery.ajax({
        type: 'POST',
        url: ajaxurl,
        data: {
            action: 'bottle_stats_filter',
            type: type,
            filter: filter,
            nonce: jQuery('#bottle-nonce').val()
        },
        success: function( response ) {
            if ( seq !== bottleFilterSeq ) {
                return;
            }
            let json = null;
            try {
                json = JSON.parse( response );
            } catch ( e ) {
                json = null;
            }
            loading.hidden = true;
            if ( ! json || ! Array.isArray( json.items ) ) {
                empty.textContent = strings.error;
                empty.hidden = false;
                return;
            }
            // filtering by bot type: its pill goes before the type's name. It's in the dialog, so
            // clicking it closes the popup and filters the open tab's table by that type
            if ( type === 'category' && json.title_bot ) {
                const pill = document.createElement('span');
                pill.className = 'bottle-dialog__type';
                pill.innerHTML = json.title_bot;   // server-built, escaped in php
                title.insertBefore( pill, value );
            }
            const items = json.items;
            if ( ! items.length ) {
                empty.textContent = empty.dataset.text || empty.textContent;
                empty.hidden = false;
                return;
            }
            const fmt = ( n ) => Number( n ).toLocaleString();
            meta.textContent = ( items.length === 1 ? strings.one : strings.many ).replace( '%s', fmt( items.length ) );

            const bots = Array.isArray( json.bots ) ? json.bots : [];
            const botTypes = Array.isArray( json.bot_types ) ? json.bot_types : [];
            // filtering by user agent: show the bot's tag and name after the value in the title
            if ( type === 'ua' && json.title_bot ) {
                const bot = document.createElement('span');
                bot.className = 'bottle-dialog__bot';
                bot.innerHTML = json.title_bot;   // server-built, escaped in php
                title.appendChild( bot );
            }

            // the row's log field for each column; the bot column has none (it reads json.bots)
            let field = 0;
            const columns = BOTTLE_FILTER_COLUMNS
                .map( ( col ) => Object.assign( { index: ( col.key === 'bot' || col.key === 'bot_type' ) ? -1 : field++ }, col ) )
                .filter( ( col ) => col.type !== type )
                // filtering by bot type: every row has the same pill (it's in the title instead)
                .filter( ( col ) => ! ( type === 'category' && col.key === 'bot_type' ) )
                // no bot columns when none of the matches is a bot
                .filter( ( col ) => ( col.key !== 'bot' && col.key !== 'bot_type' ) || bots.some( ( b ) => b ) );

            const table = document.createElement('table');
            table.className = 'bottle-dialog__table';
            const head = table.createTHead().insertRow();
            columns.forEach( ( col ) => {
                const th = document.createElement('th');
                th.scope = 'col';
                th.className = 'col-' + col.key;
                if ( col.key === 'bot_type' ) {
                    // blank on screen; screen readers still get the column's name
                    const label = document.createElement('span');
                    label.className = 'screen-reader-text';
                    label.textContent = strings.bot_type;
                    th.appendChild( label );
                } else {
                    th.textContent = strings[ col.key ];
                }
                head.appendChild( th );
            } );
            const body = table.createTBody();
            items.forEach( ( row, r ) => {
                const tr = body.insertRow();
                columns.forEach( ( col ) => {
                    const td = tr.insertCell();
                    td.className = 'col-' + col.key;
                    td.dataset.label = strings[ col.key ];   // shown as a label on phone cards
                    if ( col.key === 'bot_type' ) {
                        // server-built markup from BottleAdminUtils::bot_tag(); escaped in php
                        td.innerHTML = botTypes[ r ] || '';
                    } else if ( col.key === 'bot' ) {
                        // server-built markup from BottleAdminUtils::bot_cell(); escaped in php
                        td.innerHTML = bots[ r ] || '';
                    } else if ( col.key === 'reason' ) {
                        // server-built markup from format_for_reason(); its values are escaped in php.
                        // Clicking it sets the table's Action filter to the entry's reason code
                        const code = Array.isArray( json.codes ) ? json.codes[ r ] : '';
                        if ( code ) {
                            const link = document.createElement('span');
                            link.className = 'bottle-popup-filter';
                            link.setAttribute( 'role', 'button' );
                            link.tabIndex = 0;
                            link.dataset.filterKey = 'action';
                            link.dataset.filterValue = code;
                            link.innerHTML = row[ col.index ];
                            td.appendChild( link );
                        } else {
                            td.innerHTML = row[ col.index ];
                        }
                    } else if ( BOTTLE_POPUP_FILTERS[ col.key ] && row[ col.index ] ) {
                        // ip, path and user agent: clicking one closes the popup and filters the table
                        // by it (see bottle_apply_popup_filter). Text only: log values are untrusted
                        const link = document.createElement('span');
                        link.className = 'bottle-popup-filter';
                        link.setAttribute( 'role', 'button' );
                        link.tabIndex = 0;
                        link.dataset.filterKey = BOTTLE_POPUP_FILTERS[ col.key ];
                        link.dataset.filterValue = row[ col.index ];
                        link.textContent = row[ col.index ];
                        td.appendChild( link );
                    } else {
                        // log values are attacker-controlled: always inserted as text
                        td.textContent = row[ col.index ];
                    }
                } );
            } );
            data.replaceChildren( table );
            dialog.querySelector('.bottle-dialog__body').scrollTop = 0;
        },
        error: function() {
            if ( seq !== bottleFilterSeq ) {
                return;
            }
            loading.hidden = true;
            empty.textContent = strings.error;
            empty.hidden = false;
        }
    });
}

jQuery( function() {
    const dialog = document.getElementById('bottle-filter-dialog');
    if ( ! dialog ) {
        return;
    }
    const empty = document.getElementById('bottle-filter-dialog-empty');
    empty.dataset.text = empty.textContent;   // restored after an error message replaced it

    dialog.addEventListener( 'click', ( ev ) => {
        // a click on the dimmed backdrop reaches the dialog element itself; clicks inside the
        // popup land on its contents, so selecting text no longer closes it
        if ( ev.target === dialog || ev.target.closest('[data-bottle-dialog-close]') ) {
            dialog.close();
        }
    } );
    // close on Escape ourselves rather than relying on the browser's built-in handling: another
    // plugin's page-wide keydown handler (seen with Tin Canny LearnDash Reporting) cancels Escape,
    // which stops the browser closing the dialog. This listener runs first, on the dialog itself
    dialog.addEventListener( 'keydown', ( ev ) => {
        if ( ev.key === 'Escape' ) {
            ev.preventDefault();
            dialog.close();
        }
    } );
    dialog.addEventListener( 'close', () => {
        bottleFilterSeq++;   // ignore a lookup still in flight
    } );
} );

// ajax data table with pagination
// latest request number per tab, so a slow response can't overwrite a newer one
const bottleAjaxSeq = {};

// isRefresh: true for the timed auto-refresh. Its result is thrown away if the tab was paused
// while it was on its way (a row expanded, the Pause button), so it can't redraw the table under
// the user and close the row they just opened. Requests the user asked for (paging, filters,
// Resume) leave it false and always apply.
function bottle_do_ajax(tab, page = 1, isRefresh = false) {
    const nonce = jQuery('#bottle-nonce').val();
    // chained assignment: bumps this tab's request counter and keeps a copy of the new value
    // for this request, to compare against when the response arrives
    const seq = bottleAjaxSeq[tab] = ( bottleAjaxSeq[tab] || 0 ) + 1;
    const data = {
        action: "bottle_" + tab + "_list_refresh",
        paged: page,
        nonce: nonce
    };
    Object.assign( data, bottle_tab_filters( tab ) ); // empty for tabs without a filter bar
    jQuery('#bottle-' + tab + '-spinner').show();
    jQuery.ajax({
        type: "POST",
        url: ajaxurl,
        data: data,
        success: function(data) {
            if ( seq !== bottleAjaxSeq[tab] ) {
                return; // a newer request for this tab was sent after this one
            }
            if ( isRefresh && bottle_refresh_paused( tab ) ) {
                bottle_update_live_indicator( tab );
                return; // paused since the refresh was sent: keep what's on screen
            }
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
                    bottle_update_live_indicator( tab );
                }
            }
        }
    }).done(function() {
        jQuery('#bottle-' + tab + '-spinner').hide();
    });
}
// tabs whose auto-refresh the user paused with the Pause button: tab id => true. Kept in memory
// only, so a page reload starts live again
const bottleManualPause = {};

// get stats for a given tab's data table via ajax
// auto-refresh is paused by the Pause button, while a table is past page 1 (so the display
// isn't overwritten), or while a responsive row is expanded
function bottle_refresh_paused( tab ) {
    if ( bottleManualPause[ tab ] ) {
        return true;
    }
    // .current-page is wordpress's page-number box in the table's pagination
    const page = parseInt( jQuery('#' + tab + ' .current-page').val(), 10 );
    if ( page > 1 ) {
        return true;
    }
    return jQuery('#' + tab + ' .bottlelist tr.is-expanded').length > 0;
}

// switch a tab's header indicator between "Live" and "Paused"
function bottle_update_live_indicator( tab ) {
    const el = jQuery('#' + tab + ' .bottle-panel-header .bottle-live');
    if ( ! el.length ) {
        return;
    }
    const paused = bottle_refresh_paused( tab );
    const manual = !! bottleManualPause[ tab ];
    el.toggleClass( 'is-paused', paused )
      .text( el.attr( paused ? 'data-paused' : 'data-live' ) )
      .attr( 'title', el.attr( manual ? 'data-paused-manual-title' : ( paused ? 'data-paused-title' : 'data-live-title' ) ) );

    // the button follows the tab's paused state whatever paused it (the button, paging or an
    // expanded row), so it offers Resume whenever the indicator says Paused
    const btn = jQuery('#' + tab + ' .bottle-panel-header .bottle-live-toggle');
    btn.attr( 'aria-pressed', paused ? 'true' : 'false' )
       .attr( 'title', btn.attr( paused ? 'data-resume-title' : 'data-pause-title' ) );
    btn.find('.bottle-live-toggle__label').text( btn.attr( paused ? 'data-resume' : 'data-pause' ) );
    btn.find('.dashicons')
       .toggleClass( 'dashicons-controls-pause', ! paused )
       .toggleClass( 'dashicons-controls-play', paused );
}

// truncated table text: below 1500px wide the tables cut cells and check lines off with a css
// ellipsis. On hover, give an element that's actually cut off its full text as a tooltip, and take
// it away again once it fits (e.g. after a resize). Titles set by the server (hostname, bot type
// tag) are left alone; data-bottle-auto-title marks the ones set here. Delegated, so it covers
// rows loaded by the auto-refresh too. innerText, not textContent: only the text on screen, so a
// bot type tag's hidden label isn't run into the bot's name ("AIOpenAI SearchBot"). Set with
// setAttribute, so it's never parsed as html
jQuery(document).on( 'mouseenter', '.bottlelist td, .bottlelist td div', function() {
    const el = this;
    const auto = el.hasAttribute('data-bottle-auto-title');
    if ( el.scrollWidth > el.clientWidth ) {
        if ( auto || ! el.hasAttribute('title') ) {
            el.setAttribute( 'title', el.innerText.replace( /\s+/g, ' ' ).trim() );
            el.setAttribute( 'data-bottle-auto-title', '' );
        }
    } else if ( auto ) {
        el.removeAttribute('title');
        el.removeAttribute('data-bottle-auto-title');
    }
} );

// the Pause / Resume button beside a tab's Live indicator. Pause stops the tab's auto-refresh.
// Resume clears whatever paused it: the button's own pause, expanded rows (collapsed again) and
// paging (back to page 1), then refreshes straight away rather than waiting for the next tick
jQuery(document).on( 'click', '.bottle-live-toggle', function() {
    const tab = jQuery(this).closest('.bottle-tabs__panels > div').attr('id');
    if ( ! tab ) {
        return;
    }
    if ( ! bottle_refresh_paused( tab ) ) {
        bottleManualPause[ tab ] = true;
        bottle_update_live_indicator( tab );
        return;
    }
    bottleManualPause[ tab ] = false;
    // collapse expanded rows the way core's .toggle-row does
    jQuery('#' + tab + ' .bottlelist tr.is-expanded')
        .removeClass('is-expanded')
        .find('.toggle-row').attr( 'aria-expanded', 'false' );
    const page = parseInt( jQuery('#' + tab + ' .current-page').val(), 10 );
    if ( page > 1 ) {
        bottle_do_ajax( tab, 1 ); // updates the indicator once page 1 has loaded
    } else if ( jQuery('.bottle-btn.active').attr('data-id') === tab ) {
        bottle_refresh_log();
    }
    bottle_update_live_indicator( tab );
    bottle_set_refresh();
} );

function bottle_refresh_log() {

    let tab = jQuery('.bottle-btn.active').attr('data-id');

    bottle_update_live_indicator( tab );
    if ( bottle_refresh_paused( tab ) ) {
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
            bottle_do_ajax('log', 1, true);
            break;
        case 'requests':
            bottle_do_ajax('requests', 1, true);
            break;
        case 'paths':
            bottle_do_ajax('paths', 1, true);
            break;
        case 'ips':
            bottle_do_ajax('ips', 1, true);
            break;
        case 'uas':
            bottle_do_ajax('uas', 1, true);
            break;
        case 'metrics':
            bottle_plot_metrics();
            break;

    }
}
// -- table filters (log, uas, paths, ips tabs), in each table's top tablenav --

// a tab's current filter values as request params: filter_ip, filter_ua, filter_bot, filter_action, filter_path
function bottle_tab_filters( tab ) {
    const params = {};
    jQuery('#bottle-' + tab + '-filters [data-filter]').each( function() {
        const value = String( jQuery(this).val() || '' ).trim();
        if ( value !== '' ) {
            params[ 'filter_' + jQuery(this).attr('data-filter') ] = value;
        }
    } );
    return params;
}

function bottle_tab_filters_changed( tab ) {
    const bar = jQuery('#bottle-' + tab + '-filters');
    // Log tab: an hour needs a day to belong to, so an hour chosen on its own means the newest
    // day in the list (the first one after "Any day")
    const date = bar.find('[data-filter="date"]');
    if ( date.length && ! date.val() && bar.find('[data-filter="hour"]').val() ) {
        date.val( date.find('option[value!=""]').first().val() || '' );
    }
    const active = Object.keys( bottle_tab_filters( tab ) ).length > 0;
    bar.toggleClass( 'is-active', active );
    bar.find('.bottle-filters__clear').prop( 'hidden', ! active );
    bottle_do_ajax( tab, 1 ); // filters always start from the first page
}

jQuery( function() {
    const timers = {};
    // text fields wait for a pause in typing; selects apply at once
    jQuery(document).on( 'input', '.bottle-filters input[data-filter]', function() {
        const tab = jQuery(this).closest('.bottle-filters').attr('data-tab');
        clearTimeout( timers[tab] );
        timers[tab] = setTimeout( () => bottle_tab_filters_changed( tab ), 300 );
    } );
    jQuery(document).on( 'change', '.bottle-filters select[data-filter]', function() {
        const tab = jQuery(this).closest('.bottle-filters').attr('data-tab');
        clearTimeout( timers[tab] );
        bottle_tab_filters_changed( tab );
    } );
    // the filter button (and enter in a text field) applies straight away, without the typing pause
    jQuery(document).on( 'click', '.bottle-filters__apply', function() {
        const tab = jQuery(this).attr('data-tab');
        clearTimeout( timers[tab] );
        bottle_tab_filters_changed( tab );
    } );
    jQuery(document).on( 'keydown', '.bottle-filters input[data-filter]', function( ev ) {
        if ( ev.key === 'Enter' ) {
            ev.preventDefault();
            const tab = jQuery(this).closest('.bottle-filters').attr('data-tab');
            clearTimeout( timers[tab] );
            bottle_tab_filters_changed( tab );
        }
    } );
    jQuery(document).on( 'click', '.bottle-filters__clear', function() {
        const tab = jQuery(this).attr('data-tab');
        clearTimeout( timers[tab] );
        jQuery('#bottle-' + tab + '-filters [data-filter]').val('');
        bottle_tab_filters_changed( tab );
    } );
} );

// expanding/collapsing a responsive row pauses/resumes the refresh; wordpress toggles
// the row's is-expanded class in its own click handler, so check right after it runs
jQuery(document).on( 'click', '.bottlelist .toggle-row', function() {
    const tab = jQuery(this).closest('.bottle-tabs__panels > div').attr('id');
    setTimeout( () => bottle_update_live_indicator( tab ), 0 );
} );

// -- metrics heatmaps --
// One-hue sequential ramps (light -> dark). Counts are binned into a few readable steps
// (0, 1-2, 3-5, ...) instead of a continuous scale, so a single spike can't wash out
// every normal hour, and the scale is shown as an html step legend above the chart
// rather than a plotly colorbar.
const BOTTLE_HEAT_RAMPS = {
    blue:   ['#cde2fb', '#b7d3f6', '#9ec5f4', '#86b6ef', '#6da7ec', '#5598e7', '#3987e5', '#2a78d6', '#256abf', '#1c5cab', '#184f95', '#104281', '#0d366b'],
    orange: ['#fde4d8', '#fbcdb7', '#f8b394', '#f39770', '#ee7d4f', '#eb6834', '#d95926', '#bf4a1d', '#a23e18', '#843213', '#67270f'],
    // throttle actions: yellow -> orange -> red -> maroon, so heavier throttling looks worse
    fiery:  ['#fff1c2', '#ffe08a', '#fec95c', '#fdb042', '#fb9638', '#f6782d', '#ec5826', '#d93c20', '#c1241c', '#a31618', '#841017', '#650d14', '#470a0f'],
    // proof-of-work solved: a calm green, since solving is a good outcome
    green:  ['#e4f3e7', '#cbe7d1', '#afd9b8', '#92ca9e', '#74ba84', '#58a96c', '#409757', '#2e8447', '#24713c', '#1c5e32', '#164c29', '#103b20'],
    // (each ramp's perceptual lightness falls steadily from light to dark)
};
const BOTTLE_HEAT_ZERO = '#eef0f3';      // "none": neutral, distinct from the lightest ramp step

// readable count bins up to max, at most 7: [[lo, hi], ...]; the last is open-ended
// Tries the finest scale first (1, 2, 5, 10...) and moves to a coarser one when the finer
// one would need more than 7 bins to reach the busiest hour.
function bottle_heat_bins( max ) {
    const scales = [
        [1, 2, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000],
        [1, 5, 25, 100, 500, 2500, 10000, 50000],
        [1, 10, 100, 1000, 10000, 100000],
    ];
    for ( const uppers of scales ) {
        const bins = [];
        let lo = 1;
        for ( const hi of uppers ) {
            bins.push( [lo, hi] );
            if ( hi >= max ) {
                break;
            }
            lo = hi + 1;
        }
        if ( bins.length <= 7 && bins[bins.length - 1][1] >= max ) {
            return bins;
        }
    }
    return [[1, max]];
}

function bottle_heat_colors( ramp, n ) {
    // spread n bins across the ramp, skipping the very lightest step so "1" never
    // disappears into the zero colour
    const steps = BOTTLE_HEAT_RAMPS[ramp] || BOTTLE_HEAT_RAMPS.blue;
    const first = 1, last = steps.length - 1;
    if ( n === 1 ) {
        return [ steps[ Math.round( (first + last) / 2 ) ] ];
    }
    // pick n evenly spaced steps between index `first` and `last` of the ramp
    return Array.from( { length: n }, ( _, i ) => steps[ Math.round( first + i * (last - first) / (n - 1) ) ] );
}

function bottle_heat_label( bin, isLast ) {
    const [lo, hi] = bin;
    if ( isLast && lo !== hi ) {
        return lo.toLocaleString() + '+';
    }
    return lo === hi ? lo.toLocaleString() : lo.toLocaleString() + '–' + hi.toLocaleString();
}

// stepped plotly colorscale: bin k (0 = none) owns the band [k/(n+1), (k+1)/(n+1)].
// Plotly normally blends between colorscale stops; giving each colour two stops (start and end
// of its band) makes hard steps instead. The traces set zmin -0.5 and zmax n + 0.5, so each whole
// bin number lands in the middle of its own band.
function bottle_heat_colorscale( colors ) {
    const all = [ BOTTLE_HEAT_ZERO, ...colors ];
    const n = all.length;
    const scale = [];
    all.forEach( ( c, k ) => {
        scale.push( [ k / n, c ], [ (k + 1) / n, c ] );
    } );
    return scale;
}

// the hour labels are site-local wall-clock times ("2026-11-03 23:00"). Build Dates from the
// parts, never from the string: Date's string parser reads date-only values as UTC midnight,
// which shifted midnight cells back by the UTC offset (e.g. to 6 PM the previous day).
function bottle_heat_hour( label ) {
    const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec( String( label ) );
    // new Date(year, month, ...) uses the browser's local time; months count from 0, hence - 1.
    // unary + turns the matched text into numbers
    return m ? new Date( +m[1], m[2] - 1, +m[3], +m[4], +m[5] ) : null;
}

function bottle_draw_heatmap( spec ) {
    const el = document.getElementById( spec.el );
    if ( ! el || typeof Plotly === 'undefined' || el.offsetWidth === 0 ) {
        return;
    }
    const legend = document.getElementById( spec.legend );
    const compact = bottle_heat_is_compact( el );
    el.dataset.bottleCompact = compact ? '1' : '0';
    const rowPx = 26, gapPx = 18;
    const groups = spec.rows.filter( (r) => r.y && r.y.length );
    const totalRows = groups.reduce( (sum, r) => sum + r.y.length, 0 );
    const plotPx = totalRows * rowPx + gapPx * Math.max( 0, groups.length - 1 );
    const topPad = 8;                     // gutter between the top date axis and the first row
    const totalPx = plotPx + topPad;

    // a row can carry an icon (the bot type), drawn in its own column between the row labels and
    // the cells: 28px wide including a 4px gap before the cells (see category_icon_uri in php)
    const iconPx = 28, iconH = 20;
    // on a narrow screen the row labels are hidden, so every row gets an icon to tap for its
    // tooltip: its own where it has one, an (i) otherwise
    const hasIcons = compact || groups.some( (r) => r.icons && r.icons.some( Boolean ) );
    const traces = [], layout = {
        height: totalPx + 40,
        // with the row labels hidden nothing reserves the left margin, so make room for the icons
        margin: { t: 32, r: 8, b: 8, l: compact && hasIcons ? 8 + iconPx : 8 },
        images: [],
        paper_bgcolor: 'rgba(0,0,0,0)',
        plot_bgcolor: 'rgba(0,0,0,0)',
        font: { family: '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif', size: 11, color: '#5b6573' },
        // columns are plain positions (0..n-1), not dates: a repeated hour when the clocks fall
        // back can't stack two columns on top of each other, and nothing gets timezone-shifted.
        // dates along the top; tick marks hang down from the axis line toward the rows
        xaxis: { type: 'linear', range: [ -0.5, spec.x.length - 0.5 ], side: 'top', anchor: 'free', position: 1,
                 fixedrange: true, showgrid: false, zeroline: false,
                 ticks: 'inside', ticklen: 6, tickcolor: '#9aa5b1', linecolor: '#d8dde4',
                 tickmode: 'array', tickvals: [], ticktext: [] },
    };
    if ( legend ) {
        legend.replaceChildren();
    }
    // a day tick at each local midnight
    const columns = spec.x.map( ( _, i ) => i );
    spec.x.forEach( ( label, i ) => {
        const d = bottle_heat_hour( label );
        // the last check skips a repeated label, so a duplicated hour can't add a second tick
        if ( d && d.getHours() === 0 && d.getMinutes() === 0 && ! ( i > 0 && spec.x[ i - 1 ] === label ) ) {
            layout.xaxis.tickvals.push( i );
            layout.xaxis.ticktext.push( d.toLocaleDateString( undefined, { month: 'short', day: 'numeric' } ) );
        }
    } );

    // each group's rows as drawn (bottom row first), for the row tooltip: see bottle_heat_row_at()
    el._bottleRows = [];
    let top = plotPx;                     // walk down from the top of the plot area, in px
    groups.forEach( ( row, g ) => {
        // busiest rows at the top: sort by total, ascending, because plotly draws the
        // first category at the bottom
        const order = row.y.map( ( _, i ) => i );
        const totals = row.z.map( ( r ) => r.reduce( ( sum, v ) => sum + Number( v ), 0 ) );
        order.sort( ( a, b ) => totals[a] - totals[b] );
        const ys = order.map( ( i ) => row.y[i] );
        const zs = order.map( ( i ) => row.z[i] );
        const ticks = row.ticktext ? order.map( ( i ) => row.ticktext[i] ) : null;
        let icons = row.icons && row.icons.some( Boolean ) ? order.map( ( i ) => row.icons[i] ) : null;
        if ( compact ) {
            icons = order.map( ( i ) => ( row.icons && row.icons[i] ) || BOTTLE_HEAT_INFO_ICON );
        }
        const tags = row.tags ? order.map( ( i ) => row.tags[i] ) : null;
        const max = Math.max( 0, ...zs.flat().map( Number ) );
        const bins = bottle_heat_bins( Math.max( 1, max ) );
        const colors = bottle_heat_colors( row.ramp, bins.length );
        // count -> bin number: 0 for none, 1..bins.length otherwise. Plotly is given these bin
        // numbers as z (so it colours by bin); the real counts go in customdata for the tooltip
        const binOf = ( v ) => {
            v = Number( v );
            // `! (v > 0)` rather than `v <= 0` so a non-number (NaN) also counts as none
            if ( ! (v > 0) ) {
                return 0;
            }
            const k = bins.findIndex( ( b ) => v <= b[1] );
            return ( k < 0 ? bins.length - 1 : k ) + 1;
        };

        // each group (pow, throttle) gets its own y axis stacked in the same plot. Plotly places
        // axes by `domain`, a fraction (0 = bottom, 1 = top) of the plot height, so the pixel
        // positions worked out here are divided by the total height
        const axis = g === 0 ? 'y' : 'y' + (g + 1);
        const h = row.y.length * rowPx;
        const domain = [ (top - h) / totalPx, top / totalPx ];
        top -= h + gapPx;
        layout[ g === 0 ? 'yaxis' : 'yaxis' + (g + 1) ] = Object.assign( {
            domain: domain.map( (d) => Math.min( 1, Math.max( 0, d ) ) ),
            fixedrange: true, automargin: ! compact, showticklabels: ! compact, showgrid: false, zeroline: false, ticks: '',
            ticklabelstandoff: icons ? 8 + iconPx : 12,
            tickfont: { color: '#3c4655', size: 12 },
        }, ticks ? { tickmode: 'array', tickvals: ys, ticktext: ticks } : {} );

        if ( icons ) {
            icons.forEach( ( src, j ) => {
                if ( ! src ) {
                    return;
                }
                // right edge on the left edge of the cells, centred on row j. y is the row's
                // position on this group's axis and sizey is in rows, so iconH / rowPx rows is
                // iconH px tall. sizex is a share of the plot width, which isn't known until
                // plotly has laid the chart out: this is a first guess, and bottle_heat_size_icons()
                // sets the exact value after each draw
                layout.images.push( {
                    source: src, xref: 'paper', yref: axis,
                    x: 0, y: j, xanchor: 'right', yanchor: 'middle',
                    sizex: iconPx / Math.max( iconPx, el.offsetWidth * 0.7 ), sizey: iconH / rowPx,
                    sizing: 'contain', layer: 'above',
                } );
            } );
        }

        traces.push( {
            type: 'heatmap',
            x: columns,
            y: ys,
            z: zs.map( (r) => r.map( binOf ) ),
            customdata: zs.map( (r) => r.map( (v) => Number( v ).toLocaleString() ) ),
            yaxis: axis,
            zmin: -0.5,
            zmax: bins.length + 0.5,
            colorscale: bottle_heat_colorscale( colors ),
            showscale: false,
            xgap: 1,
            ygap: 3,
            hoverongaps: false,
            hoverinfo: 'none',       // shown in the html tooltip, see bottle_heat_tooltip()
            meta: { noun: row.noun, colors: colors, hours: spec.x, log: !! row.log, ticks: ticks ? Object.fromEntries( ys.map( ( y, i ) => [ y, ticks[i] ] ) ) : null,
                    tags: tags ? Object.fromEntries( ys.map( ( y, i ) => [ y, tags[i] ] ) ) : null },
        } );

        el._bottleRows.push( {
            axis: g === 0 ? 'yaxis' : 'yaxis' + (g + 1),
            names: ys, ticks: ticks, tags: tags, noun: row.noun, log: !! row.log, hours: spec.x,
            // the log's own name for each row's action, in drawn order (for the Log tab's action filter)
            actions: row.actions ? order.map( ( i ) => row.actions[i] ) : null,
            totals: order.map( ( i ) => totals[i] ),
        } );

        if ( legend ) {
            legend.appendChild( bottle_heat_legend( row.label, bins, colors ) );
        }
    } );

    const drawn = Plotly.newPlot( el, traces, layout, { responsive: true, displayModeBar: false } );
    // newPlot drops event listeners, so (re)bind on every draw
    if ( hasIcons ) {
        // once now, then after every redraw (plotly resizes the chart with the window)
        const size = () => bottle_heat_size_icons( el, iconPx );
        if ( drawn && drawn.then ) {
            drawn.then( size );
        }
        el.on( 'plotly_afterplot', size );
    }
    el.on( 'plotly_hover', ( ev ) => bottle_heat_tooltip( ev ) );
    // a tap on a touch screen arrives as a click, and only shows the tooltip. With a mouse, a
    // click on a throttle cell opens the Log tab at that hour and action: that is handled by the
    // plain click listener below, which doesn't depend on plotly's click event
    el.on( 'plotly_click', ( ev ) => {
        if ( bottle_is_touch ) {
            bottle_heat_tooltip( ev );
        }
    } );
    // plotly fires unhover right after a tap, which would hide the tooltip as soon as it's shown
    el.on( 'plotly_unhover', () => {
        if ( ! bottle_is_touch ) {
            bottle_heat_tooltip( null );
        }
    } );

    // the row tooltip: over a row's label or icon, left of the cells. These are plain dom
    // listeners, which newPlot keeps, so bind them once per chart
    if ( ! el.dataset.bottleRowTip ) {
        el.dataset.bottleRowTip = '1';
        const over = ( ev ) => {
            const row = bottle_heat_row_at( el, ev.clientX, ev.clientY );
            el.style.cursor = row ? 'help' : '';
            if ( row ) {
                bottle_heat_row_tooltip( row, ev );
            } else if ( bottle_heat_row_tip_on ) {
                bottle_heat_tooltip( null );
            }
        };
        el.addEventListener( 'mousemove', over );
        el.addEventListener( 'click', ( ev ) => {
            over( ev );                              // a tap, on a touch screen
            // a mouse click on a throttle cell: show that hour and action in the Log tab. Not on
            // a touch screen, where the tap is what shows the tooltip
            const cell = bottle_is_touch ? null : bottle_heat_log_hour_at( el, ev.clientX, ev.clientY );
            if ( cell ) {
                bottle_heat_open_log( cell.label, cell.action );
            }
        } );
        el.addEventListener( 'mouseleave', () => {
            if ( bottle_heat_row_tip_on && ! bottle_is_touch ) {
                bottle_heat_tooltip( null );
            }
        } );
    }
}

// true while the tooltip is showing a row (bottle_heat_row_tooltip) rather than a cell
let bottle_heat_row_tip_on = false;

// the row whose label or icon is at this point of the window, or null. Only the strip left of
// the cells counts: the cells have their own tooltip. Plotly keeps where it put each axis in
// _fullLayout: _size.l is the left edge of the cells, and an axis's _offset / _length are its
// top and height, all in px from the chart's top left corner
function bottle_heat_row_at( el, clientX, clientY ) {
    const fl = el._fullLayout;
    if ( ! fl || ! fl._size || ! el._bottleRows || typeof clientX !== 'number' ) {
        return null;
    }
    const box = el.getBoundingClientRect();
    const x = clientX - box.left, y = clientY - box.top;
    if ( x < 0 || x >= fl._size.l ) {
        return null;
    }
    for ( const group of el._bottleRows ) {
        const ya = fl[ group.axis ];
        const n = group.names.length;
        if ( ! ya || ! ( ya._length > 0 ) || ! n || y < ya._offset || y >= ya._offset + ya._length ) {
            continue;
        }
        // rows are counted from the bottom of the axis
        const j = Math.min( n - 1, Math.floor( ( ya._offset + ya._length - y ) / ( ya._length / n ) ) );
        return {
            name: group.names[j],
            tick: group.ticks ? group.ticks[j] : null,
            tag: group.tags ? group.tags[j] : null,
            total: group.totals[j],
            noun: group.noun,
        };
    }
    return null;
}

// The cell at this point of the window, as { label: its hour ("2026-11-07 14:00"), action: its
// row's action in the log, or '' }, if it is a cell of a group whose cells lead to the log (spec
// row `log: true`); otherwise null. Worked out from
// where plotly drew the axes, like bottle_heat_row_at(): the x axis runs from -0.5 to n - 0.5,
// so each of the n hour columns is _length / n px wide
function bottle_heat_log_hour_at( el, clientX, clientY ) {
    const fl = el._fullLayout;
    const xa = fl && fl.xaxis;
    if ( ! xa || ! ( xa._length > 0 ) || ! el._bottleRows || typeof clientX !== 'number' ) {
        return null;
    }
    const box = el.getBoundingClientRect();
    const x = clientX - box.left - xa._offset, y = clientY - box.top;
    for ( const group of el._bottleRows ) {
        const ya = fl[ group.axis ];
        const n = group.hours.length;
        if ( ! group.log || ! n || ! ya || y < ya._offset || y >= ya._offset + ya._length || x < 0 || x >= xa._length ) {
            continue;
        }
        const label = group.hours[ Math.min( n - 1, Math.floor( x / ( xa._length / n ) ) ) ];
        // rows are counted from the bottom of the axis, as in bottle_heat_row_at()
        const rows = group.names.length;
        const j = Math.min( rows - 1, Math.floor( ( ya._offset + ya._length - y ) / ( ya._length / rows ) ) );
        return label ? { label: label, action: ( group.actions && group.actions[j] ) || '' } : null;
    }
    return null;
}

// the tooltip for a row: its label, its bot type in full, its whole name (the label is cut
// short, and hidden altogether on a narrow screen) and its total over the charted hours
function bottle_heat_row_tooltip( row, ev ) {
    const tip = bottle_heat_tip_el();
    const title = document.createElement( 'div' );
    title.className = 'bottle-heat-tip__title';
    if ( row.tick ) {
        title.innerHTML = row.tick;                // server-built label, values escaped in php
    } else {
        title.textContent = row.name;
    }
    const parts = [ title ];
    if ( row.tag ) {
        const type = document.createElement( 'div' );
        type.className = 'bottle-heat-tip__type';
        type.innerHTML = row.tag;                  // fixed server-built markup
        // the tag only has room for the short name ("AI"); its title has the full one
        const tagEl = type.firstElementChild;
        const long = tagEl && tagEl.getAttribute ? tagEl.getAttribute( 'title' ) : '';
        if ( long ) {
            type.append( document.createTextNode( long ) );
        }
        parts.push( type );
    }
    if ( row.tick ) {
        const full = document.createElement( 'div' );
        full.className = 'bottle-heat-tip__full';
        full.innerHTML = row.name;                 // escaped in php, like the label
        parts.push( full );
    }
    const value = document.createElement( 'div' );
    value.className = 'bottle-heat-tip__value';
    const num = document.createElement( 'strong' );
    num.textContent = Number( row.total ).toLocaleString();
    const noun = document.createElement( 'span' );
    noun.textContent = row.noun || '';
    value.append( num, noun );
    parts.push( value );
    tip.replaceChildren( ...parts );
    tip.hidden = false;
    bottle_heat_tip_place( tip, ev );
    bottle_heat_row_tip_on = true;
}

// the tooltip element shared by the heatmaps, made on first use
function bottle_heat_tip_el() {
    let tip = document.getElementById( 'bottle-heat-tip' );
    if ( ! tip ) {
        tip = document.createElement( 'div' );
        tip.id = 'bottle-heat-tip';
        tip.className = 'bottle-heat-tip';
        tip.setAttribute( 'role', 'tooltip' );
        tip.hidden = true;
        document.body.appendChild( tip );
    }
    return tip;
}

// place the tooltip beside the cursor or finger, flipping to stay inside the window. A touch
// event has no clientX of its own: its position is on its first touch point
function bottle_heat_tip_place( tip, e ) {
    e = e || {};
    const at = ( e.changedTouches && e.changedTouches[0] ) || ( e.touches && e.touches[0] ) || e;
    const pad = 14;
    const w = tip.offsetWidth, h = tip.offsetHeight;
    if ( typeof at.clientX !== 'number' || typeof at.clientY !== 'number' ) {
        // no position to go on: centre it near the bottom of the window
        tip.style.left = Math.max( 8, ( window.innerWidth - w ) / 2 ) + 'px';
        tip.style.top = Math.max( 8, window.innerHeight - h - 24 ) + 'px';
        return;
    }
    let left = at.clientX + pad, top = at.clientY + pad;
    if ( left + w > window.innerWidth - 8 ) {
        left = at.clientX - w - pad;
    }
    if ( top + h > window.innerHeight - 8 ) {
        top = at.clientY - h - pad;
    }
    tip.style.left = Math.max( 8, left ) + 'px';
    tip.style.top = Math.max( 8, top ) + 'px';
}

// the (i) shown in place of a row's label on a narrow screen: the same 28x20 pill as the bot type
// icons (BottleAdminUtils::category_icon_uri in php), in the neutral tag colours
const BOTTLE_HEAT_INFO_ICON = 'data:image/svg+xml,' + encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 28 20" width="28" height="20" preserveAspectRatio="xMaxYMid meet">'
    + '<rect width="24" height="20" rx="10" fill="#eef1f4"/>'
    + '<g fill="none" stroke="#3c4655" stroke-width="1.6" stroke-linecap="round">'
    + '<circle cx="12" cy="10" r="6.2"/><path d="M12 9.6v3.4M12 6.9v.1"/></g></svg>' );

// make each row icon's box exactly iconPx wide. Plotly sizes an image as a share of the plot
// width and fits the picture inside that box; with a box wider than the picture, where the
// picture sits in it is up to the browser, and iOS Safari centres it (over the row labels)
// instead of keeping it against the cells. A box the picture's own shape leaves no slack
function bottle_heat_size_icons( el, iconPx ) {
    const size = el._fullLayout && el._fullLayout._size;
    const images = el.layout && el.layout.images;
    if ( ! size || ! ( size.w > 0 ) || ! images || ! images.length ) {
        return;
    }
    const sizex = iconPx / size.w;
    // already right: this also stops the relayout below from calling itself forever, since
    // it triggers plotly_afterplot again
    if ( Math.abs( images[0].sizex - sizex ) < 1e-5 ) {
        return;
    }
    Plotly.relayout( el, { images: images.map( ( im ) => Object.assign( {}, im, { sizex: sizex } ) ) } );
}

// html tooltip for the heatmaps: roomier and easier to read than plotly's hover label
// the hour column a heatmap point is in: its index and its label, "2026-11-07 14:00" (site time).
// for heatmaps plotly gives pointIndex as [row, column]; the column indexes meta.hours
function bottle_heat_point_hour( pt ) {
    const col = Array.isArray( pt.pointIndex ) ? pt.pointIndex[1] : Math.round( Number( pt.x ) );
    return { col: col, label: ( ( pt.data.meta || {} ).hours || [] )[ col ] };
}

// Show the Log tab filtered to one hour of the chart, and to one action when given (and the
// action filter offers it). Returns false when it can't (no Log tab
// because logging is off, or no usable hour), so the caller can fall back to the tooltip.
function bottle_heat_open_log( label, action ) {
    const m = /^(\d{4}-\d{2}-\d{2})[ T](\d{2})/.exec( String( label ) );
    const bar = jQuery('#bottle-log-filters');
    if ( ! m || ! bar.length ) {
        return false;
    }
    bottle_heat_tooltip( null );
    // a native click, as in bottle_apply_popup_filter(): bottle-admin.js switches the tab first
    const pill = document.querySelector('.bottle-tabs__pills > .bottle-btn[data-id="log"]');
    if ( pill && ! pill.classList.contains('active') ) {
        pill.click();
    }
    bar.find('[data-filter]').val('');
    // a day newer than the list (the page was loaded before midnight) is added to it
    const date = bar.find('[data-filter="date"]');
    if ( ! date.find('option').filter( function() { return this.value === m[1]; } ).length ) {
        date.find('option').first().after( jQuery('<option>').val( m[1] ).text( m[1] ) );
    }
    date.val( m[1] );
    bar.find('[data-filter="hour"]').val( String( +m[2] ) ); // "08" -> "8", the option's value
    const actions = bar.find('[data-filter="action"]');
    if ( action && actions.find('option').filter( function() { return this.value === action; } ).length ) {
        actions.val( action );
    }
    bottle_tab_filters_changed( 'log' );
    bar[0].scrollIntoView( { block: 'start', behavior: 'smooth' } );
    return true;
}

function bottle_heat_tooltip( ev ) {
    bottle_heat_row_tip_on = false;
    if ( ! ev || ! ev.points || ! ev.points.length ) {
        const shown = document.getElementById( 'bottle-heat-tip' );
        if ( shown ) {
            shown.hidden = true;
        }
        return;
    }
    const tip = bottle_heat_tip_el();
    const pt = ev.points[0];
    const meta = pt.data.meta || {};
    const bin = Number( pt.z );
    const color = bin > 0 ? meta.colors[ bin - 1 ] : BOTTLE_HEAT_ZERO;

    // "Fri, Nov 7 · 14:00 – 15:00" from the hovered column's hour label "2026-11-07 14:00"
    const hours = meta.hours || [];
    const { col, label } = bottle_heat_point_hour( pt );
    const start = bottle_heat_hour( label );
    let when = String( label ?? '' );
    if ( start ) {
        const end = new Date( start.getTime() + 3600000 ); // + 1 hour, in milliseconds
        const hm = ( d ) => d.toLocaleTimeString( undefined, { hour: '2-digit', minute: '2-digit' } );
        when = start.toLocaleDateString( undefined, { weekday: 'short', month: 'short', day: 'numeric' } )
            + ' \u00b7 ' + hm( start ) + ' \u2013 ' + hm( end );
        // the hour that repeats when clocks fall back
        if ( hours[ col - 1 ] === label || hours[ col + 1 ] === label ) {
            when += hours[ col - 1 ] === label ? ' (2nd, after the clock change)' : ' (1st, before the clock change)';
        }
    }

    const title = document.createElement( 'div' );
    title.className = 'bottle-heat-tip__title';
    if ( meta.ticks && meta.ticks[ pt.y ] ) {
        title.innerHTML = meta.ticks[ pt.y ];      // server-built label, values escaped in php
    } else {
        title.textContent = pt.y;
    }
    if ( meta.tags && meta.tags[ pt.y ] ) {
        // the row's bot type tag (fixed server-built markup), ahead of its name
        title.insertAdjacentHTML( 'afterbegin', meta.tags[ pt.y ] );
    }
    const time = document.createElement( 'div' );
    time.className = 'bottle-heat-tip__time';
    time.textContent = when;
    const value = document.createElement( 'div' );
    value.className = 'bottle-heat-tip__value';
    const sw = document.createElement( 'span' );
    sw.className = 'bottle-heat-legend__swatch';
    sw.style.background = color;
    const num = document.createElement( 'strong' );
    num.textContent = pt.customdata;
    const noun = document.createElement( 'span' );
    noun.textContent = meta.noun || '';
    value.append( sw, num, noun );
    tip.replaceChildren( title, time, value );
    // throttle cells lead to that hour of the Log tab by a click with a mouse. Not on a touch
    // screen, where a tap is what shows this tooltip
    if ( meta.log && ! bottle_is_touch && document.getElementById( 'bottle-log-filters' ) ) {
        const hint = document.createElement( 'div' );
        hint.className = 'bottle-heat-tip__hint';
        hint.textContent = 'Click to view this hour in the log';
        tip.append( hint );
    }
    tip.hidden = false;

    bottle_heat_tip_place( tip, ev.event );
}

// step legend: a label followed by one swatch per bin, "None" first
function bottle_heat_legend( label, bins, colors ) {
    const group = document.createElement( 'div' );
    group.className = 'bottle-heat-legend__group';
    const title = document.createElement( 'span' );
    title.className = 'bottle-heat-legend__label';
    title.textContent = label;
    const list = document.createElement( 'ul' );
    list.className = 'bottle-heat-legend__steps';
    const steps = [ [ BOTTLE_HEAT_ZERO, '0' ] ].concat( bins.map( ( b, i ) => [ colors[i], bottle_heat_label( b, i === bins.length - 1 ) ] ) );
    steps.forEach( ( [ color, text ] ) => {
        const li = document.createElement( 'li' );
        const sw = document.createElement( 'span' );
        sw.className = 'bottle-heat-legend__swatch';
        sw.style.background = color;
        li.append( sw, document.createTextNode( text ) );
        list.appendChild( li );
    } );
    group.append( title, list );
    return group;
}

// a scroll moves the page under a fixed tooltip, so hide it rather than leave it stranded
window.addEventListener( 'scroll', () => bottle_heat_tooltip( null ), { passive: true } );
// on a touch screen the tooltip stays up after a tap; a tap anywhere outside a heatmap closes it
document.addEventListener( 'pointerdown', ( ev ) => {
    if ( bottle_is_touch && ! ( ev.target.closest && ev.target.closest( '#bottle-heatmap, #bottle-bot-heatmap, #bottle-heat-tip' ) ) ) {
        bottle_heat_tooltip( null );
    }
}, { passive: true } );
