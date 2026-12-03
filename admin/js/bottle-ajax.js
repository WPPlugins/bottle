let bottleIntervalId = 0;
jQuery( document ).ready(function() {

    // if tab in in url hash, pre-select it
    let tab = (window.location.hash) ? window.location.hash.substring(1) : false;
    if ( tab !== false ) {
        bottle_set_tab( tab );
    }

    // values in the tables and the popup open the value menu (see "value menu" below)

    // start refreshing data
    bottle_set_refresh();
    // the Status and Settings tabs get their throttle rate and counts by ajax: fetch them now,
    // rather than waiting for the first 10 second refresh (the other tabs arrive filled in)
    const firstTab = jQuery('.bottle-btn.active').attr('data-id');
    if ( firstTab === 'status' || firstTab === 'settings' ) {
        bottle_do_stats( firstTab );
    }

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

// -- value menu --
// Every value in the data tables, the popup and the settings sections (an IP, path, user agent,
// reason or bot type) is a .bottle-value chip (BottleAdminUtils::filter_link). Clicking one opens
// this menu, the same everywhere: preview the value's throttles (the popup), filter the open tab's
// table by it (or the Log, for a tab without filters), copy it, and actions that fit the value.
// Values come from the logs, so they're only ever handled as text.

// value type -> the filter bar field it fills (data-filter on the filter bar inputs)
const BOTTLE_VALUE_FILTERS = { ip: 'ip', path: 'path', ua: 'ua', action: 'action', category: 'category' };
let bottleOpenMenu = null;          // { el, chip } while a menu is open
let bottleFilterHistory = [];       // earlier previews in the open popup, for its Back button

function bottle_active_tab() {
    return jQuery('.bottle-tabs__pills > .bottle-btn.active').attr('data-id') || 'log';
}

// whether a tab's filter bar has a field for this value (and, for a dropdown, that option)
function bottle_value_fits_tab( tab, key, value ) {
    const field = jQuery('#bottle-' + tab + '-filters [data-filter="' + key + '"]');
    return field.length > 0 && ( ! field.is('select') || field.find('option').filter( function() { return this.value === value; } ).length > 0 );
}

// the tab a value filters: the open tab when its filter bar can take it, otherwise the Log tab;
// '' when neither can (logging off)
function bottle_value_filter_tab( key, value ) {
    const tab = bottle_active_tab();
    return bottle_value_fits_tab( tab, key, value ) ? tab : ( bottle_value_fits_tab( 'log', key, value ) ? 'log' : '' );
}

// a chip built in javascript (the popup's rows), the same as BottleAdminUtils::filter_link makes.
// html: server-built markup (a reason), else text is used. data: extra data-* values
function bottle_value_chip( type, value, text, html, data ) {
    const chip = document.createElement('span');
    chip.className = 'bottle-value';
    chip.setAttribute( 'role', 'button' );
    chip.setAttribute( 'aria-haspopup', 'menu' );
    chip.tabIndex = 0;
    chip.dataset.type = type;
    chip.dataset.value = value;
    Object.entries( data || {} ).forEach( ( [ k, v ] ) => { if ( v ) { chip.dataset[ k ] = v; } } );
    if ( html !== null && html !== undefined ) {
        chip.innerHTML = html;
    } else {
        chip.textContent = text;
    }
    return chip;
}

// the menu's icons (16px, drawn in the text colour): show = magnifying glass, filter = funnel,
// copy = two sheets, add = plus (the items that add the value to a setting)
const BOTTLE_MENU_ICONS = {
    show:   '<circle cx="7" cy="7" r="4.3"/><path d="M10.2 10.2l3.6 3.6"/>',
    filter: '<path d="M2.5 3.5h11l-4.2 5v4.3l-2.6-1.3v-3z"/>',
    copy:   '<rect x="5.5" y="5.5" width="8" height="8" rx="1.5"/><path d="M3.5 10.5h-.5a1 1 0 0 1-1-1v-6.5a1 1 0 0 1 1-1h6.5a1 1 0 0 1 1 1v.5"/>',
    add:    '<path d="M8 3v10M3 8h10"/>',
    lookup: '<circle cx="8" cy="8" r="5.5"/><path d="M2.5 8h11M8 2.5c1.7 1.5 2.5 3.4 2.5 5.5s-.8 4-2.5 5.5M8 2.5C6.3 4 5.5 5.9 5.5 8s.8 4 2.5 5.5"/>',
};
function bottle_menu_icon( name ) {
    const svg = document.createElementNS( 'http://www.w3.org/2000/svg', 'svg' );
    svg.setAttribute( 'class', 'bottle-menu__icon' );
    svg.setAttribute( 'viewBox', '0 0 16 16' );
    svg.setAttribute( 'width', '16' );
    svg.setAttribute( 'height', '16' );
    svg.setAttribute( 'aria-hidden', 'true' );
    svg.setAttribute( 'focusable', 'false' );
    svg.setAttribute( 'fill', 'none' );
    svg.setAttribute( 'stroke', 'currentColor' );
    svg.setAttribute( 'stroke-width', '1.6' );
    svg.setAttribute( 'stroke-linecap', 'round' );
    svg.setAttribute( 'stroke-linejoin', 'round' );
    svg.innerHTML = BOTTLE_MENU_ICONS[ name ] || '';   // fixed markup above, never log data
    return svg;
}

// what the menu offers for a chip: [ { icon, text, run } ]; run returns true to keep the menu open
function bottle_value_menu_items( chip ) {
    const s = ( typeof bottleValueMenu !== 'undefined' ) ? bottleValueMenu : null;
    if ( ! s ) {
        return [];
    }
    const type = chip.dataset.type || '';
    const value = chip.dataset.value || '';
    const label = chip.dataset.label || value;
    const hasPopup = !! document.getElementById('bottle-filter-dialog');
    const items = [];
    if ( hasPopup && s.preview[ type ] ) {
        items.push( { icon: 'show', text: s.preview[ type ], run: () => bottle_value_preview( chip, type, value, ( type === 'action' || type === 'category' ) ? label : '' ) } );
    }
    // a bot's user agent: every request it made, throttled or not, from the bot log
    if ( hasPopup && type === 'ua' && chip.dataset.bot === '1' ) {
        items.push( { icon: 'show', text: s.bot_requests, run: () => bottle_value_preview( chip, 'botua', value, '' ) } );
    }
    const key = BOTTLE_VALUE_FILTERS[ type ];
    const tab = key ? bottle_value_filter_tab( key, value ) : '';
    if ( tab ) {
        items.push( { icon: 'filter', text: tab === bottle_active_tab() ? s.filter_here : s.filter_log, run: () => bottle_apply_popup_filter( key, value, tab ) } );
        // on the UAs, Paths or IPs tab, the Log can be filtered by it as well
        if ( tab !== 'log' && bottle_value_fits_tab( 'log', key, value ) ) {
            items.push( { icon: 'filter', text: s.filter_log, run: () => bottle_apply_popup_filter( key, value, 'log' ) } );
        }
    }
    // a single IP: its host name from reverse DNS, shown in the menu
    if ( type === 'ip' && s.lookup && /^[0-9a-f.:]+$/i.test( value ) ) {
        items.push( { icon: 'lookup', text: s.lookup.item, run: ( btn ) => bottle_value_lookup( value, btn ) } );
    }
    items.push( { icon: 'copy', text: s.copy, run: ( btn ) => bottle_value_copy( ( type === 'action' || type === 'category' ) ? label : value, btn ) } );
    // a path a 404 refusal named: add it to the 404 ignore list (pre-filled, not saved)
    if ( type === 'path' && chip.dataset.reason === '404s' && document.getElementById('notfound_ignore_list') ) {
        items.push( { icon: 'add', text: s.ignore_404, run: () => bottle_prefill_list( 'notfound_ignore_list', value, ( typeof bottleIgnore404 !== 'undefined' ) ? bottleIgnore404 : s.exclude ) } );
    }
    // a single IP: add it to the excluded IPs as it is. A whole address matches only itself
    // (BottleUtils::pattern_list), so no regular expression is needed
    if ( type === 'ip' && /^[0-9a-f.:]+$/i.test( value ) && document.getElementById('exclude_matching_ips') ) {
        items.push( { icon: 'add', text: s.exclude_ip, run: () => bottle_prefill_list( 'exclude_matching_ips', value, s.exclude ) } );
    }
    return items;
}

// open the popup on a value. From inside the popup, the popup's current view goes on its Back
// list, and the new view keeps the popup's day or hour
function bottle_value_preview( chip, type, value, label ) {
    const dialog = document.getElementById('bottle-filter-dialog');
    let at;
    if ( dialog && dialog.open && dialog.contains( chip ) && bottleFilterState ) {
        const st = bottleFilterState;
        bottleFilterHistory.push( st.args );
        if ( st.date && ( st.range === 'hour' || st.range === 'day' ) ) {
            at = { date: st.date, hour: st.range === 'hour' ? st.hour : '', dayLabel: st.labels.day, hourLabel: st.labels.hour };
        }
    } else {
        bottleFilterHistory = [];
    }
    bottle_filter_stats( bottle_active_tab(), type, value, label, at );
}

// "Look up host name": a spinner on the item while the server looks up the IP's reverse DNS, then
// the host name, or why there isn't one, in a line under it. The menu stays open; another click
// on the item looks up again
function bottle_value_lookup( ip, btn ) {
    const s = bottleValueMenu.lookup;
    if ( btn.getAttribute( 'aria-busy' ) === 'true' ) {
        return true;
    }
    const menu = btn.closest('.bottle-menu');
    const text = btn.querySelector('.bottle-menu__text');
    const icon = btn.querySelector('.bottle-menu__icon');
    let status = menu.querySelector('.bottle-menu__status');
    if ( ! status ) {
        status = document.createElement('div');
        status.className = 'bottle-menu__status';
        status.setAttribute( 'role', 'status' );
        btn.after( status );
    }
    const spinner = document.createElement('span');
    spinner.className = 'bottle-spinner bottle-menu__spinner';
    spinner.setAttribute( 'aria-hidden', 'true' );
    if ( icon ) {
        icon.replaceWith( spinner );
    }
    text.textContent = s.busy;
    btn.setAttribute( 'aria-busy', 'true' );
    status.hidden = true;

    const done = ( json ) => {
        spinner.replaceWith( icon || document.createTextNode( '' ) );
        text.textContent = s.item;
        btn.removeAttribute( 'aria-busy' );
        const hosts = json && Array.isArray( json.hosts ) ? json.hosts.filter( ( h ) => typeof h === 'string' ) : [];
        status.classList.toggle( 'is-error', ! hosts.length );
        // host names come from the IP's owner: always inserted as text
        if ( hosts.length ) {
            status.textContent = s.found.replace( '%s', hosts.map( ( h ) => h.replace( /\.$/, '' ) ).join( ', ' ) );
        } else {
            status.textContent = ( json && json.error === 'none' ) ? s.none : s.failed;
        }
        status.hidden = false;
        // the menu grew: keep it on screen. Not if the chip is gone: a live table replaces its rows
        // every few seconds, and a removed chip has no position (the menu would jump to the corner)
        if ( bottleOpenMenu && bottleOpenMenu.el === menu && bottleOpenMenu.chip.isConnected ) {
            bottle_value_menu_place( menu, bottleOpenMenu.chip );
        }
    };
    jQuery.ajax( {
        type: 'POST',
        url: ajaxurl,
        data: { action: 'bottle_reverse_lookup', ip: ip, nonce: jQuery('#bottle-nonce').val() },
        dataType: 'json',
        timeout: 30000,
        success: done,
        error: () => done( null ),
    } );
    return true;
}

function bottle_value_copy( text, btn ) {
    const done = () => {
        const text = btn.querySelector('.bottle-menu__text');
        ( text || btn ).textContent = bottleValueMenu.copied;
        setTimeout( () => bottle_value_menu_close( true ), 700 );
    };
    if ( navigator.clipboard && window.isSecureContext ) {
        navigator.clipboard.writeText( text ).then( done, () => bottle_value_menu_close( true ) );
    } else {
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute( 'readonly', '' );
        area.style.position = 'fixed';
        area.style.opacity = '0';
        btn.parentNode.appendChild( area );
        area.select();
        try { document.execCommand( 'copy' ); } catch ( e ) { /* nothing to do */ }
        area.remove();
        done();
    }
    return true;
}

function bottle_value_menu_close( refocus ) {
    if ( ! bottleOpenMenu ) {
        return;
    }
    const { el, chip } = bottleOpenMenu;
    bottleOpenMenu = null;
    el.remove();
    chip.setAttribute( 'aria-expanded', 'false' );
    if ( refocus && chip.isConnected ) {
        chip.focus( { preventScroll: true } );
    }
}

// below the chip, or above it when there's no room below; kept on screen
function bottle_value_menu_place( menu, chip ) {
    const r = chip.getBoundingClientRect();
    menu.style.left = '0px';
    menu.style.top = '0px';
    // where (0, 0) lands: inside the popup that's not the corner of the screen
    const origin = menu.getBoundingClientRect();
    const w = menu.offsetWidth, h = menu.offsetHeight;
    const left = Math.max( 8, Math.min( r.left, window.innerWidth - w - 8 ) );
    let top = r.bottom + 4;
    if ( top + h > window.innerHeight - 8 && r.top - 4 - h > 8 ) {
        top = r.top - 4 - h;
    }
    menu.style.left = ( left - origin.left ) + 'px';
    menu.style.top = ( top - origin.top ) + 'px';
}

function bottle_value_menu_open( chip ) {
    const same = bottleOpenMenu && bottleOpenMenu.chip === chip;
    bottle_value_menu_close( false );
    if ( same ) {
        return;   // a second click on the chip closes its menu
    }
    const items = bottle_value_menu_items( chip );
    if ( ! items.length ) {
        return;
    }
    const menu = document.createElement('div');
    menu.className = 'bottle-menu';
    menu.setAttribute( 'role', 'menu' );
    menu.setAttribute( 'aria-label', bottleValueMenu.menu );
    items.forEach( ( item ) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'bottle-menu__item';
        btn.setAttribute( 'role', 'menuitem' );
        btn.tabIndex = -1;
        if ( item.icon ) {
            btn.appendChild( bottle_menu_icon( item.icon ) );
        }
        const text = document.createElement('span');
        text.className = 'bottle-menu__text';
        text.textContent = item.text;
        btn.appendChild( text );
        btn.addEventListener( 'click', ( ev ) => {
            ev.stopPropagation();
            if ( item.run( btn ) !== true ) {
                bottle_value_menu_close( false );
            }
        } );
        menu.appendChild( btn );
    } );
    menu.addEventListener( 'keydown', ( ev ) => {
        const buttons = Array.from( menu.querySelectorAll('.bottle-menu__item') );
        const at = buttons.indexOf( document.activeElement );
        if ( ev.key === 'Escape' ) {
            // only the menu: the popup's own Escape handler must not close the popup too
            ev.preventDefault();
            ev.stopPropagation();
            bottle_value_menu_close( true );
        } else if ( ev.key === 'ArrowDown' || ev.key === 'ArrowUp' ) {
            ev.preventDefault();
            const next = ( at + ( ev.key === 'ArrowDown' ? 1 : -1 ) + buttons.length ) % buttons.length;
            buttons[ next ].focus();
        } else if ( ev.key === 'Home' || ev.key === 'End' ) {
            ev.preventDefault();
            buttons[ ev.key === 'Home' ? 0 : buttons.length - 1 ].focus();
        } else if ( ev.key === 'Tab' ) {
            bottle_value_menu_close( false );
        }
    } );
    // inside the popup (a modal dialog) the menu has to be in the dialog too: anything outside it
    // sits under the popup
    ( chip.closest('dialog') || document.body ).appendChild( menu );
    bottleOpenMenu = { el: menu, chip };
    chip.setAttribute( 'aria-expanded', 'true' );
    bottle_value_menu_place( menu, chip );
    menu.querySelector('.bottle-menu__item').focus( { preventScroll: true } );
}

jQuery( function() {
    jQuery(document).on( 'click', '.bottle-value', function( ev ) {
        ev.preventDefault();
        ev.stopPropagation();   // not also a click on the row (expanding it on small screens)
        bottle_value_menu_open( this );
    } );
    // Enter, Space or Down arrow on a focused value opens its menu too
    jQuery(document).on( 'keydown', '.bottle-value', function( ev ) {
        if ( ev.key === 'Enter' || ev.key === ' ' || ev.key === 'ArrowDown' ) {
            ev.preventDefault();
            bottle_value_menu_open( this );
        }
    } );
    // a click or tap anywhere else, scrolling, or resizing closes it
    document.addEventListener( 'pointerdown', ( ev ) => {
        if ( bottleOpenMenu && ! bottleOpenMenu.el.contains( ev.target ) && ! bottleOpenMenu.chip.contains( ev.target ) ) {
            bottle_value_menu_close( false );
        }
    }, true );
    document.addEventListener( 'scroll', ( ev ) => {
        if ( bottleOpenMenu && ! bottleOpenMenu.el.contains( ev.target ) ) {
            bottle_value_menu_close( false );
        }
    }, { capture: true, passive: true } );
    window.addEventListener( 'resize', () => bottle_value_menu_close( false ) );
} );

// Filter a table by a value: close the popup, then filter the table in $target's tab (switching
// to it), or without $target in the tab that's open. Only the log, uas, paths and ips tabs have
// filters, so from any other tab it goes to the log. The other filters are cleared first, so the
// table shows everything for the value.
function bottle_apply_popup_filter( key, value, target ) {
    const dialog = document.getElementById('bottle-filter-dialog');
    // from inside the popup: the day (and hour) it was showing, which the table keeps
    const from = ( dialog && dialog.open && bottleFilterState && bottleFilterState.date && ( bottleFilterState.range === 'day' || bottleFilterState.range === 'hour' ) ) ? bottleFilterState : null;
    if ( dialog && dialog.open ) {
        dialog.close();
    }
    const active = jQuery('.bottle-tabs__pills > .bottle-btn.active').attr('data-id');
    let tab = target || active;
    if ( ! jQuery('#bottle-' + tab + '-filters').length ) {
        tab = 'log';
    }
    if ( tab !== active ) {
        if ( ! jQuery('#bottle-' + tab + '-filters').length ) {
            return; // logging is off, so there's no table to filter
        }
        // a native click, not jQuery's trigger(): trigger runs the jQuery tab handler (refresh, #hash)
        // before bottle-admin.js has switched the active tab, so it would act on the old tab
        const pill = document.querySelector('.bottle-tabs__pills > .bottle-btn[data-id="' + tab + '"]');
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
    if ( from ) {
        bar.find('[data-filter="date"]').val( from.date );
        if ( from.range === 'hour' ) {
            bar.find('[data-filter="hour"]').val( from.hour );
        }
    }
    field.val( value );
    bottle_tab_filters_changed( tab );
    if ( field[0] ) {
        field[0].scrollIntoView( { block: 'center', behavior: 'smooth' } );
    }
}

// What the popup is showing: the clicked value, its time range, and the matches loaded so far
// (more are added by "Search further back"). Kept between fetches of the same popup.
let bottleFilterState = null;

// at: the time to start on instead of the table's, as { date, hour, dayLabel, hourLabel } (a
// bot heatmap cell's hour)
function bottle_filter_stats( tab, type, filter, label, at ) {
    const dialog = document.getElementById('bottle-filter-dialog');
    if ( ! dialog || typeof bottle_filter_strings === 'undefined' ) {
        return;
    }
    const strings = bottle_filter_strings;
    const titleKey = type === 'action' ? 'reason' : type;
    // a reason or bot type reads as a plain label; ips, paths and user agents as code
    const isLabel = ( type === 'action' || type === 'category' || type === 'botrow' );
    // a fresh popup has nothing to go back to (see bottle_value_preview)
    if ( ! dialog.open ) {
        bottleFilterHistory = [];
    }
    const back = document.getElementById('bottle-filter-dialog-back');
    if ( back ) {
        back.hidden = ! bottleFilterHistory.length;
    }

    // what it lists: throttles (the throttle log), or every bot request (the bot log), the same
    // orange and blue badges as the panels
    const source = document.getElementById('bottle-filter-dialog-source');
    if ( source && typeof bottleValueMenu !== 'undefined' ) {
        const kind = ( type === 'botrow' || type === 'botua' ) ? 'bots' : 'throttle';
        source.className = 'bottle-source bottle-source--' + kind;
        source.textContent = bottleValueMenu.source[ kind ];
        source.title = bottleValueMenu.source_title[ kind ];
    }

    // header: "Path: /0.gif"; the value is text, never html
    const title = document.getElementById('bottle-filter-dialog-title');
    const value = document.createElement('span');
    // ips, paths and user agents read best in monospace; a reason is a plain label
    value.className = 'bottle-dialog__value' + ( isLabel ? ' is-label' : '' );
    value.textContent = label || filter;
    title.replaceChildren( document.createTextNode( ( strings[ titleKey ] || '' ) + ': ' ), value );

    // The popup starts on the time the table shows: its hour, else its day, else the last 7 days.
    // The range buttons are named after the table's own choices ("9:00 am", "Wed, Nov 18").
    const bar = jQuery('#bottle-' + tab + '-filters');
    const dateSel = bar.find('[data-filter="date"]');
    const hourSel = bar.find('[data-filter="hour"]');
    const date = at ? at.date : String( dateSel.val() || '' );
    const hour = at ? at.hour : ( date ? String( hourSel.val() || '' ) : '' );
    const optionText = ( sel ) => sel.find('option:selected').text().trim();

    bottleFilterState = {
        tab, type, filter, value, date, hour,
        // from a throttle row of the heatmap: a "View in log" link
        viewInLog: !! ( at && at.viewInLog ),
        range: hour !== '' ? 'hour' : ( date ? 'day' : 'week' ),
        labels: {
            hour: at ? at.hourLabel : ( hour !== '' ? optionText( hourSel ) : strings.range_hour ),
            day: at ? at.dayLabel : ( date ? optionText( dateSel ) : strings.range_day ),
            week: strings.range_week,
            all: strings.range_all,
        },
        titleDone: false,
        // how it was opened, for the Back button after previewing a value from inside it
        args: { tab, type, filter, label, at },
    };
    bottle_filter_ranges();
    if ( ! dialog.open ) {
        dialog.showModal();
    }
    bottle_filter_fetch( false );
}

// the range buttons in the popup header; the chosen one is pressed
function bottle_filter_ranges() {
    const state = bottleFilterState;
    const group = document.getElementById('bottle-filter-dialog-ranges');
    if ( ! state || ! group ) {
        return;
    }
    const buttons = [ 'hour', 'day', 'week', 'all' ].map( ( range ) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'bottle-dialog__range';
        btn.dataset.range = range;
        btn.textContent = state.labels[ range ];
        btn.setAttribute( 'aria-pressed', range === state.range ? 'true' : 'false' );
        return btn;
    } );
    // a throttle heatmap row: the same entries in the Log tab, with its filters set to match
    // (the action, and the day and hour when the popup shows one)
    if ( state.viewInLog && document.getElementById('bottle-log-filters') ) {
        const link = document.createElement('a');
        link.href = '#log';
        link.className = 'bottle-dialog__log';
        link.textContent = bottle_filter_strings.view_log;
        buttons.push( link );
    }
    group.replaceChildren( ...buttons );
}

// Load matches for the popup. more: add the next, older batch to the ones shown ("Search
// further back"); otherwise start again from the newest entry in the range.
function bottle_filter_fetch( more ) {
    const state = bottleFilterState;
    if ( ! state ) {
        return;
    }
    const strings = bottle_filter_strings;
    const seq = ++bottleFilterSeq;
    const meta = document.getElementById('bottle-filter-dialog-meta');
    const loading = document.getElementById('bottle-filter-dialog-loading');
    const empty = document.getElementById('bottle-filter-dialog-empty');
    const data = document.getElementById('bottle-filter-dialog-data');
    const moreBox = document.getElementById('bottle-filter-dialog-more');
    const moreBtn = moreBox.querySelector('button');

    if ( more ) {
        moreBtn.disabled = true;
        moreBtn.classList.add('updating-message'); // core's spinning icon on a button
    } else {
        state.items = []; state.codes = []; state.bots = []; state.botTypes = [];
        state.throttled = 0;
        state.cursor = '';
        meta.textContent = '';
        data.replaceChildren();
        moreBox.hidden = true;
        loading.hidden = false;
    }
    empty.hidden = true;

    jQuery.ajax({
        type: 'POST',
        url: ajaxurl,
        data: {
            action: 'bottle_stats_filter',
            type: state.type,
            filter: state.filter,
            range: state.range,
            date: state.date,
            hour: state.hour,
            cursor: more ? state.cursor : '',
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
            moreBtn.disabled = false;
            moreBtn.classList.remove('updating-message');
            if ( ! json || ! Array.isArray( json.items ) ) {
                empty.textContent = strings.error;
                empty.hidden = false;
                return;
            }
            const list = ( a ) => Array.isArray( a ) ? a : [];
            state.items = state.items.concat( json.items );
            state.codes = state.codes.concat( list( json.codes ) );
            state.bots = state.bots.concat( list( json.bots ) );
            state.botTypes = state.botTypes.concat( list( json.bot_types ) );
            state.throttled += Number( json.throttled ) || 0;
            state.cursor = json.complete ? '' : String( json.cursor || '' );

            // the title's pill or bot name, once per popup
            if ( ! state.titleDone ) {
                state.titleDone = true;
                const title = document.getElementById('bottle-filter-dialog-title');
                // filtering by bot type: its pill goes before the type's name. It's in the dialog,
                // so clicking it closes the popup and filters the open tab's table by that type
                if ( ( state.type === 'category' || state.type === 'botrow' ) && json.title_bot ) {
                    const pill = document.createElement('span');
                    pill.className = 'bottle-dialog__type';
                    pill.innerHTML = json.title_bot;   // server-built, escaped in php
                    title.insertBefore( pill, state.value );
                }
                // filtering by user agent: show the bot's tag and name after the value
                if ( ( state.type === 'ua' || state.type === 'botua' ) && json.title_bot ) {
                    const bot = document.createElement('span');
                    bot.className = 'bottle-dialog__bot';
                    bot.innerHTML = json.title_bot;   // server-built, escaped in php
                    title.appendChild( bot );
                }
            }

            // "12 matches · Wed, Nov 18", or when the search stopped early,
            // "newest 500 matches · Last 7 days · searched back to Nov 14, 3:14 pm"
            const fmt = ( n ) => Number( n ).toLocaleString();
            const n = state.items.length;
            const parts = [ state.cursor ? strings.newest.replace( '%s', fmt( n ) ) : ( n === 1 ? strings.one : strings.many ).replace( '%s', fmt( n ) ) ];
            // bot rows: how many of the requests listed were throttled
            if ( state.type === 'botrow' && state.throttled ) {
                parts.push( strings.n_throttled.replace( '%s', fmt( state.throttled ) ) );
            }
            if ( json.span ) {
                parts.push( json.span );
            }
            if ( state.cursor && json.reached ) {
                parts.push( strings.reached.replace( '%s', json.reached ) );
            }
            meta.textContent = parts.join( ' · ' );
            moreBox.hidden = ! state.cursor;

            if ( ! n ) {
                empty.textContent = empty.dataset.text || empty.textContent;
                empty.hidden = false;
                data.replaceChildren();
                return;
            }
            const body = bottle_filter_body();
            const keepScroll = more ? body.scrollTop : 0;
            bottle_filter_render();
            body.scrollTop = keepScroll;
        },
        error: function() {
            if ( seq !== bottleFilterSeq ) {
                return;
            }
            loading.hidden = true;
            moreBtn.disabled = false;
            moreBtn.classList.remove('updating-message');
            empty.textContent = strings.error;
            empty.hidden = false;
        }
    });
}

function bottle_filter_body() {
    return document.querySelector('#bottle-filter-dialog .bottle-dialog__body');
}

// draw the popup's table from every match loaded so far
function bottle_filter_render() {
    const state = bottleFilterState;
    const strings = bottle_filter_strings;
    const data = document.getElementById('bottle-filter-dialog-data');
    const type = state.type;
    const items = state.items;
    const bots = state.bots;
    const botTypes = state.botTypes;
    const json = { codes: state.codes };
    // every bot request (the bot log), not only throttles: its reason column says which were
    const traffic = ( type === 'botrow' || type === 'botua' );

    // the row's log field for each column; the bot column has none (it reads json.bots)
    let field = 0;
    const columns = BOTTLE_FILTER_COLUMNS
        .map( ( col ) => Object.assign( { index: ( col.key === 'bot' || col.key === 'bot_type' ) ? -1 : field++ }, col ) )
        .filter( ( col ) => col.type !== type )
        // filtering by bot type: every row has the same pill (it's in the title instead)
        .filter( ( col ) => ! ( type === 'category' && col.key === 'bot_type' ) )
        // a bot heatmap row: one bot, named in the title. Its reason column, headed "Throttled",
        // says why for the requests Bottle throttled, so it's only there when some were
        .filter( ( col ) => ! ( traffic && ( col.key === 'bot' || col.key === 'bot_type' ) ) )
        .filter( ( col ) => ! ( traffic && col.key === 'reason' && ! json.codes.some( ( c ) => c ) ) )
        // all requests from one user agent: it's in the title
        .filter( ( col ) => ! ( type === 'botua' && col.key === 'ua' ) )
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
            th.textContent = ( traffic && col.key === 'reason' ) ? strings.throttled : strings[ col.key ];
        }
        head.appendChild( th );
    } );
    const body = table.createTBody();
    items.forEach( ( row, r ) => {
        const tr = body.insertRow();
        columns.forEach( ( col ) => {
            const td = tr.insertCell();
            td.className = 'col-' + col.key;
            td.dataset.label = ( traffic && col.key === 'reason' ) ? strings.throttled : strings[ col.key ];   // shown as a label on phone cards
            if ( col.key === 'bot_type' ) {
                // server-built markup from BottleAdminUtils::bot_tag(); escaped in php
                td.innerHTML = botTypes[ r ] || '';
            } else if ( col.key === 'bot' ) {
                // server-built markup from BottleAdminUtils::bot_cell(); escaped in php
                td.innerHTML = bots[ r ] || '';
            } else if ( col.key === 'reason' ) {
                // server-built markup from format_for_reason(); its values are escaped in php. A
                // value chip, like the tables': its menu previews or filters by the reason code
                const code = Array.isArray( json.codes ) ? json.codes[ r ] : '';
                if ( code ) {
                    const chip = bottle_value_chip( 'action', code, '', row[ col.index ] );
                    chip.dataset.label = chip.textContent.trim();
                    td.appendChild( chip );
                } else {
                    td.innerHTML = row[ col.index ];
                }
            } else if ( BOTTLE_VALUE_FILTERS[ col.key ] && row[ col.index ] ) {
                // ip, path and user agent: value chips (text only: log values are untrusted). A
                // path keeps its row's reason (404s offers the ignore list); a user agent says
                // whether it's a bot's (which can list all its requests)
                const code = Array.isArray( json.codes ) ? ( json.codes[ r ] || '' ) : '';
                td.appendChild( bottle_value_chip( col.key, row[ col.index ], row[ col.index ], null, {
                    reason: col.key === 'path' ? code : '',
                    bot: col.key === 'ua' && ( traffic || ( bots[ r ] || '' ) !== '' ) ? '1' : '',
                } ) );
            } else {
                // log values are attacker-controlled: always inserted as text
                td.textContent = row[ col.index ];
            }
        } );
    } );
    data.replaceChildren( table );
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
        bottleFilterHistory = [];
        bottle_value_menu_close( false );
    } );
    // back to the view before the last value previewed from inside the popup
    const back = document.getElementById('bottle-filter-dialog-back');
    if ( back ) {
        back.addEventListener( 'click', () => {
            const prev = bottleFilterHistory.pop();
            if ( prev ) {
                bottle_filter_stats( prev.tab, prev.type, prev.filter, prev.label, prev.at );
            }
        } );
    }
    // a range button: search that range from its newest entry
    document.getElementById('bottle-filter-dialog-ranges').addEventListener( 'click', ( ev ) => {
        const state = bottleFilterState;
        if ( state && ev.target.closest('.bottle-dialog__log') ) {
            ev.preventDefault();
            const date = ( state.range === 'hour' || state.range === 'day' ) ? state.date : '';
            bottle_open_log_filtered( date, state.range === 'hour' ? state.hour : '', state.filter );
            return;
        }
        const btn = ev.target.closest('.bottle-dialog__range');
        if ( ! btn || ! bottleFilterState || btn.dataset.range === bottleFilterState.range ) {
            return;
        }
        bottleFilterState.range = btn.dataset.range;
        bottle_filter_ranges();
        bottle_filter_fetch( false );
    } );
    // carry on searching from where the last search stopped
    document.querySelector('#bottle-filter-dialog-more button').addEventListener( 'click', () => {
        bottle_filter_fetch( true );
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
    // the timed refresh swaps rows quietly; anything the user asked for (a filter, a page, a
    // click on the status chart) fades the table under a spinner until the new rows arrive
    if ( ! isRefresh ) {
        bottle_table_loading( tab, true );
    }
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
    }).always(function() {
        // only the newest request clears the overlay; an older one finishing first would
        // otherwise uncover the table while the rows the user asked for are still loading
        if ( seq === bottleAjaxSeq[tab] ) {
            jQuery('#bottle-' + tab + '-spinner').hide();
            bottle_table_loading( tab, false );
        }
    });
}

// Fade a tab's table and show a spinner over it while its rows load. The old rows stay visible
// (faded and not clickable) so the page doesn't jump. The layer is sized to the table each time,
// as the table's height changes with its rows; the spinner inside it is sticky, so it stays in
// view on a long table.
function bottle_table_loading( tab, on ) {
    const panel = document.getElementById( tab );
    const table = panel && panel.querySelector('table.bottlelist');
    if ( ! table ) {
        return;
    }
    let layer = panel.querySelector(':scope > .bottle-table-loading');
    if ( on ) {
        if ( ! layer ) {
            layer = document.createElement('div');
            layer.className = 'bottle-table-loading';
            layer.setAttribute( 'aria-hidden', 'true' );
            layer.innerHTML = '<span class="bottle-spinner large"></span>';
            panel.appendChild( layer );
        }
        layer.style.top = table.offsetTop + 'px';
        layer.style.left = table.offsetLeft + 'px';
        layer.style.width = table.offsetWidth + 'px';
        layer.style.height = table.offsetHeight + 'px';
        layer.classList.add('is-on');
    } else if ( layer ) {
        layer.classList.remove('is-on');
    }
    table.classList.toggle( 'is-loading', on );
    table.setAttribute( 'aria-busy', on ? 'true' : 'false' );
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
            meta: { noun: row.noun, colors: colors, hours: spec.x, log: !! row.log, popup: !! row.popup, ticks: ticks ? Object.fromEntries( ys.map( ( y, i ) => [ y, ticks[i] ] ) ) : null,
                    tags: tags ? Object.fromEntries( ys.map( ( y, i ) => [ y, tags[i] ] ) ) : null },
        } );

        el._bottleRows.push( {
            axis: g === 0 ? 'yaxis' : 'yaxis' + (g + 1),
            names: ys, ticks: ticks, tags: tags, noun: row.noun, log: !! row.log, hours: spec.x,
            // the log's own name for each row's action, in drawn order (for the Log tab's action filter)
            actions: row.actions ? order.map( ( i ) => row.actions[i] ) : null,
            // bot rows: each row's key, in drawn order, for the popup of its requests in an hour
            popup: !! ( row.popup && row.keys ),
            keys: row.keys ? order.map( ( i ) => row.keys[i] ) : null,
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
            // a mouse click on a cell: list that row's log entries in that hour, in the popup (a
            // throttle row's popup also offers to show them in the Log tab). Not on a touch
            // screen, where the tap is what shows the tooltip
            const cell = bottle_is_touch ? null : bottle_heat_log_hour_at( el, ev.clientX, ev.clientY );
            if ( cell ) {
                bottle_heat_open_popup( cell );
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

// The cell at this point of the window, if it is a cell of a group whose cells open the popup,
// otherwise null. For throttle rows (spec row `log: true`): { label: its hour ("2026-11-07
// 14:00"), action: its row's action in the log, tick: the row's label }. For bot rows (`popup:
// true`): { label, key: the row's key (BottleAdminUtils::bot_row_key), tick }. Worked out from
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
        if ( ! ( group.log || group.popup ) || ! n || ! ya || y < ya._offset || y >= ya._offset + ya._length || x < 0 || x >= xa._length ) {
            continue;
        }
        const label = group.hours[ Math.min( n - 1, Math.floor( x / ( xa._length / n ) ) ) ];
        // rows are counted from the bottom of the axis, as in bottle_heat_row_at()
        const rows = group.names.length;
        const j = Math.min( rows - 1, Math.floor( ( ya._offset + ya._length - y ) / ( ya._length / rows ) ) );
        if ( ! label ) {
            return null;
        }
        const tick = group.ticks ? group.ticks[j] : group.names[j];
        if ( group.popup ) {
            return { label: label, key: group.keys[j], tick: tick };
        }
        const action = ( group.actions && group.actions[j] ) || '';
        return action ? { label: label, action: action, tick: tick } : null;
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
    return m ? bottle_open_log_filtered( m[1], String( +m[2] ), action ) : false; // "08" -> "8", the option's value
}

// Show the Log tab with only these filters: a day ('Y-m-d', or '' for none), an hour of it
// ('0'-'23', or ''), and an action (or ''). Returns false when there's no Log tab (logging off)
function bottle_open_log_filtered( date, hour, action ) {
    const bar = jQuery('#bottle-log-filters');
    if ( ! bar.length ) {
        return false;
    }
    bottle_heat_tooltip( null );
    const dialog = document.getElementById('bottle-filter-dialog');
    if ( dialog && dialog.open ) {
        dialog.close();
    }
    // a native click, as in bottle_apply_popup_filter(): bottle-admin.js switches the tab first
    const pill = document.querySelector('.bottle-tabs__pills > .bottle-btn[data-id="log"]');
    if ( pill && ! pill.classList.contains('active') ) {
        pill.click();
    }
    bar.find('[data-filter]').val('');
    if ( date ) {
        // a day newer than the list (the page was loaded before midnight) is added to it
        const dates = bar.find('[data-filter="date"]');
        if ( ! dates.find('option').filter( function() { return this.value === date; } ).length ) {
            dates.find('option').first().after( jQuery('<option>').val( date ).text( date ) );
        }
        dates.val( date );
        if ( hour !== '' ) {
            bar.find('[data-filter="hour"]').val( hour );
        }
    }
    const actions = bar.find('[data-filter="action"]');
    if ( action && actions.find('option').filter( function() { return this.value === action; } ).length ) {
        actions.val( action );
    }
    bottle_tab_filters_changed( 'log' );
    bar[0].scrollIntoView( { block: 'start', behavior: 'smooth' } );
    return true;
}

// A heatmap cell: open the log entries popup with its row's entries in its hour. Bot rows are
// read from the bot log; throttle rows from the throttle log, by action. The popup's range
// buttons start on that hour and its day; the hour is exactly the cell's, so the count matches
function bottle_heat_open_popup( cell ) {
    const m = /^(\d{4}-\d{2}-\d{2})[ T](\d{2})/.exec( String( cell.label ) );
    const start = bottle_heat_hour( cell.label );
    if ( ! m || ! start ) {
        return;
    }
    bottle_heat_tooltip( null );
    // the row's label without its markup ("Pingdom · verified"); it is server-built and escaped,
    // and DOMParser doesn't run or load anything in it
    const name = new DOMParser().parseFromString( String( cell.tick || '' ), 'text/html' ).body.textContent.trim();
    const tab = jQuery('.bottle-tabs__pills > .bottle-btn.active').attr('data-id') || 'log';
    const at = {
        date: m[1],
        hour: String( +m[2] ),
        hourLabel: start.toLocaleTimeString( undefined, { hour: 'numeric', minute: '2-digit' } ),
        dayLabel: start.toLocaleDateString( undefined, { weekday: 'short', month: 'short', day: 'numeric' } ),
    };
    if ( cell.key ) {
        bottle_filter_stats( tab, 'botrow', cell.key, name || cell.key, at );
    } else {
        at.viewInLog = true;
        bottle_filter_stats( tab, 'action', cell.action, name || cell.action, at );
    }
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
    if ( ( meta.log || meta.popup ) && ! bottle_is_touch && document.getElementById( 'bottle-filter-dialog' ) ) {
        const hint = document.createElement( 'div' );
        hint.className = 'bottle-heat-tip__hint';
        hint.textContent = 'Click to list these requests';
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

// lists with recommended entries (404 settings): show or hide the entries
document.addEventListener( 'click', function( e ) {
    const button = e.target.closest( '.bottle-defaults__toggle' );
    if ( ! button ) {
        return;
    }
    const entries = document.getElementById( button.getAttribute( 'aria-controls' ) );
    if ( ! entries ) {
        return;
    }
    const open = entries.hidden;
    entries.hidden = ! open;
    button.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
    button.textContent = open ? button.dataset.hide : button.dataset.show;
} );

/**
 * Add an entry to one of the list settings (one entry per line) and show it: switch to the
 * Settings tab, append the entry unless it's already there (ignoring case), highlight the list
 * and say so under it. Nothing is saved; the note says to save the settings. strings: { added,
 * already, missing }. Entries come from the logs and are only ever handled as text.
 */
function bottle_prefill_list( id, entry, strings ) {
    const list = document.getElementById( id );
    entry = String( entry || '' ).trim();
    if ( ! entry ) {
        return;
    }
    if ( ! list ) {
        window.alert( strings.missing );
        return;
    }
    const dialog = document.getElementById('bottle-filter-dialog');
    if ( dialog && dialog.open ) {
        dialog.close();
    }
    const pill = document.querySelector('.bottle-tabs__pills > .bottle-btn[data-id="settings"]');
    if ( pill && ! pill.classList.contains('active') ) {
        pill.click();
    }
    // a list with recommended entries, used: one of those is turned back on rather than added
    // to the site's own entries. (With the recommended entries off as a whole, it's added there.)
    const box = list.closest('.bottle-defaults');
    const use = box ? box.querySelector('.bottle-defaults__use input[type="checkbox"]') : null;
    const recommended = ( use && use.checked ) ? Array.from( box.querySelectorAll('.bottle-defaults__entry input') ).find( ( c ) => c.value.toLowerCase() === entry.toLowerCase() ) : null;
    const lines = list.value.split(/\r?\n/).map( ( l ) => l.trim() ).filter( ( l ) => l !== '' );
    let added = ! lines.some( ( l ) => l.toLowerCase() === entry.toLowerCase() );
    if ( added && recommended ) {
        added = ! recommended.checked;
        recommended.checked = true;
        const toggle = box.querySelector('.bottle-defaults__toggle');
        if ( added && toggle && toggle.getAttribute('aria-expanded') !== 'true' ) {
            toggle.click();
        }
    } else if ( added ) {
        lines.push( entry );
        list.value = lines.join('\n');
        list.rows = Math.max( list.rows, Math.min( 12, lines.length + 1 ) );
        list.dispatchEvent( new Event( 'input', { bubbles: true } ) );
        list.dispatchEvent( new Event( 'change', { bubbles: true } ) );
    }
    const noteId = id + '-prefill-note';
    let note = document.getElementById( noteId );
    if ( ! note ) {
        note = document.createElement('p');
        note.id = noteId;
        note.className = 'bottle-linelist__help bottle-linelist__help--notice';
        note.setAttribute( 'role', 'status' );
        // after the field's help line, if it has one
        const help = list.nextElementSibling && list.nextElementSibling.classList.contains('bottle-linelist__help') ? list.nextElementSibling : list;
        help.insertAdjacentElement( 'afterend', note );
    }
    note.textContent = added ? strings.added : strings.already;
    list.classList.remove('bottle-linelist--flash');
    void list.offsetWidth; // restart the highlight animation
    list.classList.add('bottle-linelist--flash');
    list.scrollIntoView( { block: 'center', behavior: 'smooth' } );
    list.focus( { preventScroll: true } );
    list.setSelectionRange( list.value.length, list.value.length );
}

