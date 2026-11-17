// Cloudflare Turnstile "Verify" helper for the Bottle settings page.
// Renders the Turnstile widget next to the site key / secret key fields using
// the values currently entered in the form (saved or not), and, if a secret key
// is entered, validates the resulting token server-side.
jQuery( document ).ready(function() {

    const siteKeyInput = jQuery('#pow_turnstile_site_key');
    const secretKeyInput = jQuery('#pow_turnstile_secret_key');
    if ( ! siteKeyInput.length || typeof bottleTurnstile === 'undefined' ) {
        return;
    }

    const i18n = bottleTurnstile.i18n;
    let widgetId = null;
    let scriptPromise = null;

    // A row of its own under the secret key, laid out like the other settings: the label in the
    // first column, the button under the key fields in the second. WordPress stacks form-table
    // cells on phones, so the same row works there too, and it never has to move (moving the
    // widget's iframe would reload and break it). The widget and status stay hidden until the
    // first click, so there's no empty space reserved under the fields before then.
    const row = jQuery('<tr class="bottle-turnstile-verify"></tr>');
    const label = jQuery('<th scope="row"></th>').text( i18n.test_label );
    const cell = jQuery('<td></td>');
    const button = jQuery('<button type="button" class="button"></button>').text( i18n.verify );
    const hint = jQuery('<p class="description"></p>').text( i18n.hint );
    const result = jQuery('<div class="bottle-turnstile-result" hidden></div>');
    const container = jQuery('<div class="bottle-turnstile-widget"></div>');
    const status = jQuery('<div class="bottle-turnstile-status" role="status"></div>');
    result.append( container, status );
    cell.append( button, hint, result );
    row.append( label, cell );
    secretKeyInput.closest('tr').after( row );

    function setStatus( message, color ) {
        result.prop( 'hidden', false );
        status.text( message ).css( 'color', color || '' );
    }

    // loads cloudflare's script only when "Verify" is first clicked, and only once: the promise is
    // kept, so later clicks reuse it (and it's cleared on failure so the next click can retry).
    // render=explicit stops it rendering widgets by itself; onload names the global function
    // it calls once it's ready, which resolves the promise.
    function loadTurnstile() {
        if ( window.turnstile ) {
            return Promise.resolve();
        }
        if ( ! scriptPromise ) {
            scriptPromise = new Promise(function( resolve, reject ) {
                window.bottleTurnstileOnload = function() { resolve(); };
                const script = document.createElement('script');
                script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=bottleTurnstileOnload';
                script.async = true;
                script.onerror = function() {
                    scriptPromise = null;
                    reject();
                };
                document.head.appendChild( script );
            });
        }
        return scriptPromise;
    }

    function verifyToken( token ) {
        const secret = secretKeyInput.val().trim();
        if ( ! secret ) {
            setStatus( i18n.no_secret, 'darkorange' );
            return;
        }
        setStatus( i18n.checking_secret );
        jQuery.ajax({
            type: 'post',
            dataType: 'json',
            url: ajaxurl,
            data: {
                action: 'bottle_turnstile_verify',
                nonce: jQuery('#bottle-nonce').val(),
                token: token,
                secret: secret
            },
            success: function( json ) {
                if ( json && json.success ) {
                    setStatus( i18n.success + ( json.hostname ? ' (' + json.hostname + ')' : '' ), 'green' );
                } else {
                    const codes = ( json && json['error-codes'] ) ? json['error-codes'].join(', ') : 'unknown';
                    setStatus( i18n.secret_failed + ' ' + codes, 'red' );
                }
            },
            error: function() {
                setStatus( i18n.request_failed, 'red' );
            }
        });
    }

    button.on('click', function() {
        const siteKey = siteKeyInput.val().trim();
        if ( ! siteKey ) {
            setStatus( i18n.no_site_key, 'red' );
            return;
        }
        setStatus( i18n.loading );

        loadTurnstile().then(function() {
            if ( widgetId !== null ) {
                turnstile.remove( widgetId );
                widgetId = null;
            }
            container.empty();
            try {
                widgetId = turnstile.render( container[0], {
                    sitekey: siteKey,
                    callback: verifyToken,
                    'error-callback': function( code ) {
                        setStatus( i18n.widget_error + ' ' + code, 'red' );
                        return true; // prevent turnstile from throwing / retrying silently
                    },
                    'expired-callback': function() {
                        setStatus( i18n.expired, 'darkorange' );
                    }
                });
                setStatus( i18n.rendered );
            } catch ( e ) {
                setStatus( i18n.widget_error + ' ' + e.message, 'red' );
            }
        }).catch(function() {
            setStatus( i18n.script_failed, 'red' );
        });
    });
});
