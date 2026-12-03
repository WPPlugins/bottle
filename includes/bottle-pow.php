<?php
defined( 'ABSPATH' ) or die( 'Error' );

// https://dev.to/ratmd/simple-proof-of-work-in-javascript-3kgm
class BottlePow {
    
    private $cookie;
    private $prefix = '_bottle';
    private $pipeline;

    // the debug screen (/bottle-debug-pow) only: why verify_pow() refused the answer it was sent,
    // and the line it shows about that answer
    public $last_problem = '';
    public $debug_result = '';

    public function __construct( &$pipeline ) {

        $this->cookie = (isset($_COOKIE[$this->get_pow_key()])) ? sanitize_text_field(wp_unslash($_COOKIE[$this->get_pow_key()])) : false;
        $this->pipeline = &$pipeline;
    }

    private function get_pow_key() {
        $key = $this->prefix . '_pow';
        return $key;
    }

    public function has_pow_cookie_to_check() {
        if ( $this->cookie ) {
            return true;
        }
        return false;
    }

    // the debug screen checks the answer it was sent, not a verification the session already holds
    public function forget_session_verification() {
        $this->pipeline->session->unset_session_var( $this->prefix . '_pow_verified' );
    }

    public function try_to_reset_pow_data() {
        $time = $this->pipeline->session->get_session_var($this->prefix . '_pow_time');
        $data = $this->pipeline->session->get_session_var($this->prefix . '_pow_data');
        
        if ( ! $data ) {
            $data = $this->set_pow_data();
            BottleUtils::debug_log('created puzzle ' . $data);
        } elseif ( $time and $time + BOTTLE_POW_DATA_TIMEOUT < time() ) {
            $data = $this->set_pow_data();
            BottleUtils::debug_log('reset puzzle ' . $data);
        }
        return $data;
    }

    private function verify_pow_from_session() {
        // short-circuit to avoid running the hash again
        if ( $this->pipeline->session->get_session_var($this->prefix . '_pow_verified') ) {

            $time = $this->pipeline->session->get_session_var($this->prefix . '_pow_verified');
            if ( $time and $time + BOTTLE_POW_SESSION_TIMEOUT < time() ) {
                // time to reset
                $this->pipeline->session->unset_session_var($this->prefix . '_pow_verified');
                BottleUtils::debug_log('pow verification expired');
            } else {
                BottleUtils::debug_log('pow verification still good');
                return true;
            }
        }
    }

    public function verify_pow( $difficulty = 5 ) {

        // short circuit if session still contains proof of a verification
        if ( $this->verify_pow_from_session() ) {
            $this->pipeline->record_pow( 'Verified', false ); // throttle:false
            return true;
        }

        if ( $this->cookie ) {

            // NOTE: changed the overall approach here due to varnish issues
            // expire the cookie because it's no longer needed
            /////setcookie($this->get_pow_key(), '', -1, '/');

            // turnstile implementation
            if ( $this->pipeline->pow_turnstile_site_key and $this->pipeline->pow_turnstile_secret_key ) {
                
                // https://developers.cloudflare.com/turnstile/get-started/server-side-validation/#basic-validation-examples

                $secret = $this->pipeline->pow_turnstile_secret_key;
                
                // the request's validated public IP. req->ip can hold several (", " separated) when a
                // proxy adds X-Forwarded-For; turnstile takes one, and remoteip is optional
                $remoteip = trim( explode( ',', $this->pipeline->req->ip )[0] );

                BottleUtils::debug_log('checking turnstile... ' . $this->cookie);
                $validation = $this->validateTurnstile( $this->cookie, $secret, $remoteip );
                // Cloudflare only says the widget was solved somewhere with this site key; check it was
                // solved on this site, for this visitor's challenge (see turnstile_reply_problem)
                $problem = '';
                if ( $validation['success'] and ! in_array( $secret, self::TURNSTILE_TEST_SECRETS, true ) ) {
                    $problem = self::turnstile_reply_problem( $validation, $this->turnstile_cdata(), $this->turnstile_hosts() );
                    if ( $problem !== '' ) {
                        BottleUtils::debug_log( '* turnstile token rejected: ' . $problem . ' ip: ' . $this->pipeline->req->ip );
                    }
                }
                if ( $validation['success'] and $problem === '' ) {
                    // success
                    $this->pipeline->session->set_session_var($this->prefix . '_pow_verified', time());
                    $this->pipeline->record_pow( 'Solved', false ); // throttle:false
                    BottleUtils::debug_log('turnstile pow token verified for ip: ' . $this->pipeline->req->ip );
                    // all other logging occurs in the pipeline
                    BottleUtils::log( $this->pipeline->req->ip, $this->pipeline->req->user_agent, $this->pipeline->req->is_bot, $this->pipeline->req->is_verified_bot, $this->pipeline->req->is_verifiable_bot, BOTTLE_REASON_POW_SOLVED, $this->pipeline->req->path );
                    return true;
                } else {
                    // invalid token show error
                    $this->last_problem = $problem !== '' ? $problem : 'Cloudflare: ' . implode( ', ', (array) ( $validation['error-codes'] ?? [] ) );
                    BottleUtils::debug_log('* invalid turnstile token *');
                    $this->pipeline->record_pow( 'Failed', true ); // throttle:true
                    return false;
                }

            // default built-in PoW implementation
            } else {

                $arr = explode('|', $this->cookie);
                if (sizeof($arr) < 2) {
                    return false;
                }

                // current format: "v2|<nonce>.<nonce>...|<elapsed ms>", one nonce per small sha256 puzzle
                if ( $arr[0] === 'v2' ) {
                    // the puzzle data lives in the signed session cookie, so the visitor can't swap in
                    // a puzzle of their own; a new puzzle (try_to_reset_pow_data) invalidates old answers
                    $data = $this->pipeline->session->get_session_var($this->prefix . '_pow_data');
                    $elapsed = $arr[2] ?? '';
                    if ( $data and self::check_solution( $data, $arr[1], $this->get_bits(), $this->get_puzzles() ) ) {
                        $this->pipeline->session->set_session_var($this->prefix . '_pow_verified', time());
                        $this->pipeline->record_pow( 'Solved', false ); // throttle:false
                        BottleUtils::debug_log('pow verified for ip: ' . $this->pipeline->req->ip . ' elapsed: ' . $elapsed . ' ms');
                        // all other logging occurs in the pipeline
                        BottleUtils::log( $this->pipeline->req->ip, $this->pipeline->req->user_agent, $this->pipeline->req->is_bot, $this->pipeline->req->is_verified_bot, $this->pipeline->req->is_verifiable_bot, BOTTLE_REASON_POW_SOLVED, $this->pipeline->req->path );
                        return true;
                    }
                    BottleUtils::debug_log('* pow solution invalid or for an old puzzle *');
                    $this->pipeline->record_pow( 'Failed', true ); // throttle:true
                    return false;
                }

                // legacy format (pages served before this version): "<sha512 hex>|<nonce>|<elapsed ms>"
                // array_pad(): a cookie with only 2 parts would leave $elapsed undefined in list() below
                $arr = array_pad( $arr, 3, '' );
                list($hash, $nonce, $elapsed) = $arr;
                $data = $this->pipeline->session->get_session_var($this->prefix . '_pow_data');

                if ( $data and $nonce and $hash ) {
                    $str = $data . $nonce;
                    $test = hash('SHA512', $str);

                    // make sure the hash matches the desired difficulty
                    $difficult = substr($test,0,$difficulty);
                    BottleUtils::debug_log('checking... ' . $difficult);
                    foreach (str_split($difficult) as $char) {
                        if ( $char != '0' ) {
                            BottleUtils::debug_log('* old puzzle or invalid *');
                            $this->pipeline->record_pow( 'Failed', true ); // throttle:true
                            return false;
                        }
                    }

                    // make sure the client-computed hash matches ours
                    if ( $test == $hash ) {
                        $this->pipeline->session->set_session_var($this->prefix . '_pow_verified', time());
                        $this->pipeline->record_pow( 'Solved', false ); // throttle:false
                        BottleUtils::debug_log('pow verified for ip: ' . $this->pipeline->req->ip . ' elapsed: ' . $elapsed . ' ms');
                        // all other logging occurs in the pipeline
                        BottleUtils::log( $this->pipeline->req->ip, $this->pipeline->req->user_agent, $this->pipeline->req->is_bot, $this->pipeline->req->is_verified_bot, $this->pipeline->req->is_verifiable_bot, BOTTLE_REASON_POW_SOLVED, $this->pipeline->req->path );
                        return true;
                    } else {
                        BottleUtils::debug_log('not verified successfully: ' . $test . ' ' . $hash);
                        $this->pipeline->record_pow( 'Failed', true ); // throttle:true
                    }
                }
            }
        }

        return false;

    }

    // leading zero bits required per puzzle, and number of puzzles; clamped to sane ranges
    // `?:` falls back to the default when the constant is missing (false) or 0. The upper limit
    // of 32 bits is required: the javascript solver only checks the first 32-bit word of the hash.
    private function get_bits() {
        return max( 1, min( 32, (int) ( $this->pipeline->pow_bits ?: 16 ) ) );
    }

    private function get_puzzles() {
        return max( 1, min( 64, (int) ( $this->pipeline->pow_puzzles ?: 8 ) ) );
    }

    /**
     * Check a solution to the current puzzle format: for each puzzle i (0..$puzzles-1), the client
     * found a nonce such that sha256( "$data:$i:$nonce" ) starts with $bits zero bits.
     * $nonces is the dot-separated list of decimal nonces, in puzzle order.
     */
    public static function check_solution( $data, $nonces, $bits, $puzzles ) {
        $list = explode( '.', (string) $nonces );
        if ( count( $list ) !== (int) $puzzles ) {
            return false;
        }
        foreach ( $list as $i => $nonce ) {
            // each nonce must be plain decimal digits (ctype_digit rejects signs, spaces, "1e5"...)
            // and at most 12 of them, which is far more than any honest solve needs
            if ( $nonce === '' or strlen( $nonce ) > 12 or ! ctype_digit( $nonce ) ) {
                return false;
            }
            // the puzzle number $i is part of what's hashed, so one lucky nonce can't be reused for
            // every puzzle. `true` makes hash() return raw bytes rather than hex, for the bit check.
            if ( ! self::has_leading_zero_bits( hash( 'sha256', $data . ':' . $i . ':' . $nonce, true ), $bits ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * True when the first $bits bits of the raw hash are all zero. Example for 20 bits: the first
     * 2 whole bytes must be 0 ($full = 2), then the top 4 bits of byte 3 ($rest = 4): shifting
     * that byte right by 8 - 4 = 4 leaves just its top 4 bits, which must also be 0.
     */
    private static function has_leading_zero_bits( $binary, $bits ) {
        $full = intdiv( $bits, 8 );
        for ( $b = 0; $b < $full; $b++ ) {
            if ( ord( $binary[ $b ] ) !== 0 ) {
                return false;
            }
        }
        $rest = $bits % 8;
        return $rest === 0 or ( ord( $binary[ $full ] ) >> ( 8 - $rest ) ) === 0;
    }

    public function set_pow_data() {
        $data = BottleUtils::get_random_string( BOTTLE_POW_DATA_LENGTH );
        $this->pipeline->session->set_session_var($this->prefix . '_pow_data', $data);
        $this->pipeline->session->set_session_var($this->prefix . '_pow_time', time());
        return $data;
    }

    /**
     * Shared look for both challenge pages: a card centred in the viewport holding the ascii logo,
     * an optional button, a fixed-size "stage" for the checkbox or turnstile widget, and a status
     * line. Because the stage has a fixed size, the card's height doesn't change while the challenge
     * runs, so centring it can't make the logo move. (The status line has a minimum height rather
     * than a fixed one so the longer cookie message can wrap on phones.)
     * Note: this css is inside a single-quoted php string, so apostrophes are written as \'.
     */
    private function page_styles() {
        return '
        *, *::before, *::after { box-sizing: border-box; }
        html { background: #f0f2f4; }
        body { margin: 0; color: #101927; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        /* 100vh is the fallback; browsers that know dvh use the visible height, which on phones
           excludes the address bar, so the card is centred in what is actually on screen */
        .bottle-page { min-height: 100vh; min-height: 100dvh; display: flex; justify-content: center; align-items: center; padding: 24px 16px; }
        .bottle-card { width: 100%; max-width: 520px; padding: 32px 28px 26px; background: #fff; border: 1px solid #dfe3e8; border-radius: 12px; box-shadow: 0 1px 3px rgba(16,25,39,.06), 0 8px 24px rgba(16,25,39,.06); text-align: center; }
        /* clamp(min, preferred, max): the logo text scales with the screen width (vw) between 6.5px and 13px */
        .bottle-logo { margin: 0 auto; color: #276d27; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-size: clamp(6.5px, 2.55vw, 13px); line-height: 1.15; text-align: left; display: inline-block; }
        .bottle-divider { height: 1px; margin: 24px 0 20px; background: #eceff3; }
        .bottle-stage { display: flex; align-items: center; justify-content: center; margin: 0 auto 14px; }
        .bottle-status { min-height: 2.6em; font-size: 15px; line-height: 1.3; color: #3c4655; }
        .bottle-status a { color: #276d27; font-weight: 600; }
        /* the stage keeps a fixed 300x65 footprint (the turnstile widget\'s "normal" size) so nothing moves */
        .bottle-stage { width: 300px; max-width: 100%; height: 65px; }
        #turnstile-container { width: 300px; height: 65px; }
        /* built-in "verify you are human" box */
        .bottle-verify { position: relative; display: flex; align-items: center; justify-content: center; gap: 14px; width: 100%; height: 100%; padding: 0 18px; background: #fafbfc; border: 1px solid #dfe3e8; border-radius: 8px; font-size: 15px; color: #101927; text-align: left; cursor: pointer; user-select: none; }
        .bottle-verify:hover { border-color: #b9c7b9; }
        /* the real checkbox is invisible but still focusable and clickable through its label;
           .bottle-verify__box next to it draws the box, spinner and check mark */
        .bottle-verify__input { position: absolute; opacity: 0; width: 1px; height: 1px; margin: 0; }
        .bottle-verify__box { position: relative; flex: none; width: 26px; height: 26px; background: #fff; border: 2px solid #8c95a1; border-radius: 6px; transition: border-color .15s, background-color .15s; }
        .bottle-verify:hover .bottle-verify__box { border-color: #276d27; }
        .bottle-verify__input:focus-visible + .bottle-verify__box { outline: 2px solid #276d27; outline-offset: 3px; }
        .bottle-verify.is-running, .bottle-verify.is-done { cursor: default; }
        .bottle-verify.is-running .bottle-verify__box { border-radius: 50%; border-color: #dfe3e8; border-top-color: #276d27; animation: bottle-spin .8s linear infinite; }
        .bottle-verify.is-done .bottle-verify__box { background: #276d27; border-color: #276d27; }
        /* check mark: a rectangle with only right and bottom borders, rotated 45 degrees */
        .bottle-verify.is-done .bottle-verify__box::after { content: ""; position: absolute; left: 7px; top: 2px; width: 7px; height: 13px; border: solid #fff; border-width: 0 3px 3px 0; transform: rotate(45deg); }
        @keyframes bottle-spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .bottle-verify.is-running .bottle-verify__box { animation-duration: 2.4s; } }
        /* cookies blocked: the challenge can\'t be answered, so grey out whatever would start it */
        .is-blocked .bottle-verify, .is-blocked .bottle-verify:hover { cursor: not-allowed; opacity: .55; border-color: #dfe3e8; }
        .is-blocked .bottle-verify:hover .bottle-verify__box { border-color: #8c95a1; }
        .is-blocked .bottle-status { color: #a15c07; }
        /* the debug screen\'s result, centred on the divider line: it takes no height of its own */
        .bottle-divider--debug { position: relative; overflow: visible; }
        .bottle-divider--debug span { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); max-width: 100%; padding: 0 10px; background: #fff; font-size: 12px; line-height: 1.4; color: #5b6573; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        @media screen and (max-width: 420px) {
            .bottle-card { padding: 24px 16px 20px; }
        }
        /* phones: tighten the side padding so the 300px wide stage still fits inside the card */
        @media screen and (max-width: 380px) {
            .bottle-page { padding: 16px 12px; }
            .bottle-card { padding: 22px 10px 18px; }
        }
        /* too narrow for the normal turnstile widget: reserve the compact widget\'s 150x140 instead */
        @media screen and (max-width: 345px) {
            .bottle-stage--turnstile, #turnstile-container { width: 150px; height: 140px; }
        }
        ';
    }

    private function page_logo() {
        return '<pre class="bottle-logo" aria-hidden="true">
██████╗  ██████╗ ████████╗████████╗██╗     ███████╗
██╔══██╗██╔═══██╗╚══██╔══╝╚══██╔══╝██║     ██╔════╝
██████╔╝██║   ██║   ██║      ██║   ██║     █████╗  
██╔══██╗██║   ██║   ██║      ██║   ██║     ██╔══╝  
██████╔╝╚██████╔╝   ██║      ██║   ███████╗███████╗
╚═════╝  ╚═════╝    ╚═╝      ╚═╝   ╚══════╝╚══════╝
</pre>';
    }

    // translatable page text, html-escaped
    private function str( $key, $default ) {
        return esc_html( BottleUtils::safe_const( $key, $default ) );
    }

    /**
     * Renders the challenge page. One renderer for both challenge types: the card, logo, status line,
     * cookie helpers and cookie check are shared; only the "stage" differs:
     *  - built-in proof-of-work: a "verify you are human" checkbox that starts the solver when ticked
     *  - cloudflare turnstile (when both keys are set): the turnstile widget, rendered on load
     * Either way the answer is handed back in a cookie, so nothing starts unless cookies work.
     *
     * $debug: the debug screen (/bottle-debug-pow). It looks the same, but a solved challenge doesn't
     * reload the page by itself (that would start Turnstile again, in a loop): its Continue link
     * sends the answer, and the result of checking it shows on the divider ($debug_result).
     */
    public function write_page( $debug = false ) {

        // `&&`, not `and`: `and` binds more loosely than `=`, so `$x = $a and $b` would set $x to $a alone
        $turnstile = $this->pipeline->pow_turnstile_site_key && $this->pipeline->pow_turnstile_secret_key;
        $cookie    = esc_js( $this->get_pow_key() );
        $url       = esc_html( $this->pipeline->req->url );

        nocache_headers();

        ?>
<!DOCTYPE html>
<html lang="en">
    <head>
    <title><?php echo $this->str('BOTTLE_STR_CONFIRM', 'Confirming your humanity...'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html() ?></title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php if ( $turnstile ) { // phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent, WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Turnstile cannot be self-hosted, and this standalone page has no wp_head() to enqueue into ?>
    <link rel="preconnect" href="https://challenges.cloudflare.com" />
    <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php } // phpcs:enable PluginCheck.CodeAnalysis.Offloading.OffloadedContent, WordPress.WP.EnqueuedResources.NonEnqueuedScript ?>
    <style>
        <?php echo $this->page_styles(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static css ?>
    </style>
    </head>
    <body>
    <main class="bottle-page">
        <div class="bottle-card">
            <?php echo $this->page_logo(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup ?>

            <?php if ( $this->debug_result !== '' ) { // written on the divider line, so the card stays the same size ?>
            <div class="bottle-divider bottle-divider--debug"><span title="<?php echo esc_attr( 'Last answer: ' . $this->debug_result ); ?>"><?php echo esc_html( 'Last answer: ' . $this->debug_result ); ?></span></div>
            <?php } else { ?>
            <div class="bottle-divider"></div>
            <?php } ?>

            <div class="bottle-stage<?php echo $turnstile ? ' bottle-stage--turnstile' : '' ?>">
                <?php if ( $turnstile ) { ?>
                <div
                    id="turnstile-container"
                    data-sitekey="<?php echo esc_html($this->pipeline->pow_turnstile_site_key) ?>"
                    data-cdata="<?php echo esc_attr( $this->turnstile_cdata() ) ?>"
                    data-theme="light"
                    data-size="normal"
                    data-callback="onTurnstileSuccess"
                    data-error-callback="onTurnstileError"
                    data-expired-callback="onTurnstileExpired"
                ></div>
                <?php } else { ?>
                <label class="bottle-verify" data-verify>
                    <input type="checkbox" class="bottle-verify__input" data-process />
                    <span class="bottle-verify__box" aria-hidden="true"></span>
                    <span class="bottle-verify__label"><?php echo $this->str('BOTTLE_STR_VERIFY', 'Verify you are human'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html() ?></span>
                </label>
                <?php } ?>
            </div>

            <div class="bottle-status" role="status">
                <?php echo $this->str('BOTTLE_STR_STATUS', 'Status') ?>: <span data-status><?php echo $this->str('BOTTLE_STR_PENDING', 'Pending'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html() ?></span>
            </div>
        </div>
    </main>

    <script>

    const status = document.querySelector('[data-status]');
    const process = document.querySelector('[data-process]');

    function setCookie(name,value,minutes) {
        var expires = "";
        if (minutes) {
            var date = new Date();
            date.setTime(date.getTime() + (minutes*60*1000));
            expires = "; expires=" + date.toUTCString();
        }
        // SameSite=Lax: only sent with this site's own requests and top-level arrivals. Secure
        // whenever this page is on https (decided here, so it's right behind a proxy that ends tls)
        const secure = ( location.protocol === 'https:' ) ? "; Secure" : "";
        document.cookie = name + "=" + (value || "")  + expires + "; path=/; SameSite=Lax" + secure;
    }

    // document.cookie is one string, "a=1; b=2". Adding "; " to the front lets every cookie,
    // including the first, be found by splitting on "; name="
    function getCookie(name) {
        const value = `; ${document.cookie}`;
        const parts = value.split(`; ${name}=`);
        if (parts.length === 2) return parts.pop().split(';').shift();
    }

    // the answer goes back to the server in a cookie, so check a test cookie can be written and
    // read back before letting anyone start (navigator.cookieEnabled alone misses some blockers)
    function cookiesEnabled() {
        if ( ! navigator.cookieEnabled ) {
            return false;
        }
        // a random value (the digits after "0.") so an old leftover test cookie can't pass for a working one
        const name = '<?php echo $cookie; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_js() applied above ?>_test', value = String(Math.random()).slice(2);
        setCookie(name, value, 1);
        const ok = getCookie(name) === value;
        setCookie(name, '', -1);
        return ok;
    }

    function showStatus(html) {
        status.innerHTML = html;
    }

    const msgDone = `<?php echo $this->str('BOTTLE_STR_DONE', 'Done!') ?> <a href="<?php echo $url ?>"><?php echo $this->str('BOTTLE_STR_CONTINUE', 'Continue'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html(); $url is esc_html( home_url( sanitize_url() ) ) applied above ?></a>`;
    const msgConfirm = `<?php echo $this->str('BOTTLE_STR_CONFIRM', 'Confirming your humanity...'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html() ?>`;
    const msgError = `<?php echo $this->str('BOTTLE_STR_ERROR', 'An error occurred'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html() ?>`;
    const msgCookies = `<?php echo $this->str('BOTTLE_STR_COOKIES', 'Cookies are required. Please enable cookies and reload this page, or wait a little while and try again.'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- str() returns esc_html() ?>`;

    // hand the answer back to the server and carry on to the page that was asked for
    function finish(answer) {
        setCookie('<?php echo $cookie; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_js() applied above ?>', answer, 5);
        // read it back: if the browser refused or dropped the cookie (blocked, or too big),
        // going on would just show the challenge again
        if ( getCookie('<?php echo $cookie; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_js() applied above ?>') !== answer ) {
            showStatus(msgCookies);
            return false;
        }
        showStatus(msgDone);
<?php if ( $debug ) { ?>
        // the debug screen: the Continue link sends the answer, so a solve can't reload this page in a loop
        return true;
<?php } ?>
        location.href = `<?php echo $url; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_html( home_url( sanitize_url() ) ) applied above ?>`;
        return true;
    }

    // clear an answer left over from an earlier attempt
    if ( getCookie('<?php echo $cookie; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_js() applied above ?>') ) {
        // a negative lifetime sets an expiry date in the past, which deletes the cookie
        setCookie('<?php echo $cookie; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_js() applied above ?>', false, -1);
    }

    const canStart = cookiesEnabled();
    if ( ! canStart ) {
        document.querySelector('.bottle-card').classList.add('is-blocked');
        if ( process ) {
            process.disabled = true;
        }
        showStatus(msgCookies);
    }
<?php if ( $turnstile ) { ?>

    function onTurnstileSuccess( token ) {
        finish(token);
    }

    function onTurnstileError( errorCode ) {
        console.error("Turnstile error:", errorCode);
        showStatus(msgError);
    }

    function onTurnstileExpired() {
        console.warn("Turnstile token expired");
        showStatus(msgError);
    }

    function startTurnstile() {
        // same breakpoint as the css that reserves the widget's space
        const size = window.matchMedia('(max-width: 345px)').matches ? 'compact' : 'normal';
        // explicit render: the container has no "cf-turnstile" class, so turnstile doesn't render it on
        // its own; options passed here override the data-* attributes on the container
        turnstile.render("#turnstile-container", { size });
        showStatus(msgConfirm);
    }

    if ( canStart ) {
        window.addEventListener('load', startTurnstile);
    }
<?php } else { ?>

    // ---- proof-of-work solver ----
    // Body of each web worker. Solves one small puzzle at a time: find a nonce such that
    // sha256( prefix + nonce ) starts with `bits` zero bits, where prefix is "<data>:<puzzle>:".
    // Uses a synchronous pure-javascript sha256 (much faster than awaiting crypto.subtle for every
    // attempt), after a self-test against a known hash; if the self-test fails it falls back to
    // crypto.subtle so a visitor can never be locked out by a broken hash.
    function bottlePowWorker() {
        const K = new Uint32Array([
            0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
            0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
            0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
            0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
            0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
            0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
            0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
            0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
        ]);
        const W = new Uint32Array(64);
        const H = new Uint32Array(8);
        let buf = new Uint8Array(256);

        // sha256 of buf[0..len), result in H. Standard sha256 (FIPS 180-4); typed arrays and
        // the reused buffers avoid creating garbage on every one of the ~half a million attempts.
        // `| 0` keeps sums as 32-bit integers, `>>>` is an unsigned shift, and `(x >>> n) | (x << 32-n)`
        // is a 32-bit rotate right.
        function sha256(len) {
            // padded length: the message + a 0x80 byte + an 8-byte length, rounded up to 64-byte blocks
            const total = ((len + 9 + 63) >> 6) << 6;
            if (total > buf.length) {
                const bigger = new Uint8Array(total);
                bigger.set(buf.subarray(0, len));
                buf = bigger;
            }
            buf[len] = 0x80;
            buf.fill(0, len + 1, total);
            const bitLen = len * 8;
            buf[total - 4] = bitLen >>> 24; buf[total - 3] = bitLen >>> 16; buf[total - 2] = bitLen >>> 8; buf[total - 1] = bitLen;
            let h0 = 0x6a09e667, h1 = 0xbb67ae85, h2 = 0x3c6ef372, h3 = 0xa54ff53a,
                h4 = 0x510e527f, h5 = 0x9b05688c, h6 = 0x1f83d9ab, h7 = 0x5be0cd19;
            for (let off = 0; off < total; off += 64) {
                for (let i = 0; i < 16; i++) {
                    const j = off + i * 4;
                    W[i] = (buf[j] << 24) | (buf[j + 1] << 16) | (buf[j + 2] << 8) | buf[j + 3];
                }
                for (let i = 16; i < 64; i++) {
                    const w15 = W[i - 15], w2 = W[i - 2];
                    const s0 = ((w15 >>> 7) | (w15 << 25)) ^ ((w15 >>> 18) | (w15 << 14)) ^ (w15 >>> 3);
                    const s1 = ((w2 >>> 17) | (w2 << 15)) ^ ((w2 >>> 19) | (w2 << 13)) ^ (w2 >>> 10);
                    W[i] = (W[i - 16] + s0 + W[i - 7] + s1) | 0;
                }
                let a = h0, b = h1, c = h2, d = h3, e = h4, f = h5, g = h6, h = h7;
                for (let i = 0; i < 64; i++) {
                    const S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
                    const ch = (e & f) ^ (~e & g);
                    const t1 = (h + S1 + ch + K[i] + W[i]) | 0;
                    const S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
                    const maj = (a & b) ^ (a & c) ^ (b & c);
                    const t2 = (S0 + maj) | 0;
                    h = g; g = f; f = e; e = (d + t1) | 0; d = c; c = b; b = a; a = (t1 + t2) | 0;
                }
                h0 = (h0 + a) | 0; h1 = (h1 + b) | 0; h2 = (h2 + c) | 0; h3 = (h3 + d) | 0;
                h4 = (h4 + e) | 0; h5 = (h5 + f) | 0; h6 = (h6 + g) | 0; h7 = (h7 + h) | 0;
            }
            H[0] = h0; H[1] = h1; H[2] = h2; H[3] = h3; H[4] = h4; H[5] = h5; H[6] = h6; H[7] = h7;
        }

        // copies one-byte characters into buf at position `at`; the puzzle data and nonces are plain
        // ascii. Typed arrays silently ignore writes past their end, so grow buf first whenever the
        // text wouldn't fit (a long "random data string" setting); otherwise the bytes past the end
        // would be dropped and every hash would be of the wrong input
        function writeAscii(text, at) {
            const end = at + text.length;
            if (end > buf.length) {
                // double until it fits; keep what's already written before `at` (the prefix)
                let size = buf.length;
                while (size < end) {
                    size *= 2;
                }
                const bigger = new Uint8Array(size);
                bigger.set(buf.subarray(0, at));
                buf = bigger;
            }
            for (let i = 0; i < text.length; i++) {
                buf[at + i] = text.charCodeAt(i);
            }
            return at + text.length;
        }

        // known answer: sha256("abc")
        const fast = (function () {
            const want = [0xba7816bf, 0x8f01cfea, 0x414140de, 0x5dae2223, 0xb00361a3, 0x96177a9c, 0xb410ff61, 0xf20015ad];
            sha256(writeAscii('abc', 0));
            return want.every((w, i) => H[i] === w);
        })();

        function solveFast(prefix, bits) {
            // H[0] holds the first 32 bits of the hash; shifting right by 32 - bits leaves only the
            // leading `bits` bits, which must all be zero
            const shift = 32 - bits;
            // the prefix is written once; each attempt only rewrites the nonce after it
            const start = writeAscii(prefix, 0);
            for (let nonce = 0; ; nonce++) {
                sha256(writeAscii(String(nonce), start));
                if ((H[0] >>> shift) === 0) {
                    return nonce;
                }
            }
        }

        async function solveSubtle(prefix, bits) {
            const enc = new TextEncoder();
            const shift = 32 - bits;
            for (let nonce = 0; ; nonce++) {
                const d = new Uint8Array(await crypto.subtle.digest('SHA-256', enc.encode(prefix + nonce)));
                if ((((d[0] << 24) | (d[1] << 16) | (d[2] << 8) | d[3]) >>> shift) === 0) {
                    return nonce;
                }
            }
        }

        addEventListener('message', async (event) => {
            const { data, bits, index } = event.data;
            // must match what the server hashes in check_solution(): "<data>:<puzzle number>:<nonce>"
            const prefix = data + ':' + index + ':';
            const nonce = fast ? solveFast(prefix, bits) : await solveSubtle(prefix, bits);
            postMessage({ index, nonce });
        });
    }

    // solve all puzzles across one worker per cpu core (up to 8); resolves with the nonces in puzzle order
    function bottleSolve(data, bits, puzzles) {
        return new Promise((resolve, reject) => {
            // a worker normally loads a separate .js file. To keep this page self-contained, the
            // worker function's own source (toString) is wrapped as "(function ...)()" so it runs
            // straight away, and handed to the worker as an in-memory file (a blob url)
            const url = URL.createObjectURL(new Blob(['(' + bottlePowWorker.toString() + ')()'], { type: 'application/javascript' }));
            // one worker per cpu core (hardwareConcurrency), but never more than there are puzzles, or 8
            const count = Math.max(1, Math.min(navigator.hardwareConcurrency || 2, puzzles, 8));
            const workers = [];
            const nonces = new Array(puzzles);
            let next = 0, solved = 0, failed = false;

            const stop = () => workers.forEach((w) => w.terminate());
            // a simple work queue: each worker gets the next unsolved puzzle as soon as it finishes
            // one, so fast cores do more of the work instead of waiting on slow ones
            const give = (worker) => {
                if (next < puzzles) {
                    worker.postMessage({ data, bits, index: next++ });
                }
            };
            for (let i = 0; i < count; i++) {
                const worker = new Worker(url);
                worker.onmessage = (event) => {
                    // puzzles finish out of order, so store each answer at its puzzle number
                    nonces[event.data.index] = event.data.nonce;
                    if (++solved === puzzles) {
                        stop();
                        resolve(nonces);
                    } else {
                        give(worker);
                    }
                };
                worker.onerror = () => {
                    if (! failed) {
                        failed = true;
                        stop();
                        reject();
                    }
                };
                workers.push(worker);
                give(worker);
            }
            // the workers have already been created from the url, so it can be released now
            URL.revokeObjectURL(url);
        });
    }

    const verify = document.querySelector('[data-verify]');

    // the check only starts when a person ticks the box; nothing is solved automatically
    process.addEventListener('change', () => {
        if ( ! process.checked ) {
            return;
        }
        process.disabled = true;
        verify.classList.add('is-running');
        showStatus(msgConfirm);

        let timeStart = Date.now();
        // puzzle size comes from the server, which checks the answer against the same values
        bottleSolve('<?php echo esc_js( $this->pipeline->session->get_session_var($this->prefix . '_pow_data') ) ?>', <?php echo (int) $this->get_bits() ?>, <?php echo (int) $this->get_puzzles() ?>).then(
            nonces => {
                verify.classList.remove('is-running');
                // the cookie format verify_pow() expects: "v2|<nonce>.<nonce>...|<milliseconds taken>"
                if ( finish(`v2|${nonces.join('.')}|${Date.now()-timeStart}`) ) {
                    verify.classList.add('is-done');
                } else {
                    // the answer couldn't be stored, so there's no point trying again
                    process.checked = false;
                    document.querySelector('.bottle-card').classList.add('is-blocked');
                }
            },
            err => {
                // let the visitor try again
                verify.classList.remove('is-running');
                process.checked = false;
                process.disabled = false;
                showStatus(msgError);
            }
        );
    });
<?php } ?>
    </script>
    </body>
</html>
        <?php
    }

    // Cloudflare's test secret keys answer every token with hostname "example.com" and no cData,
    // so the hostname and cData checks are skipped for them
    const TURNSTILE_TEST_SECRETS = [
        '1x0000000000000000000000000000000AA', // always passes
        '2x0000000000000000000000000000000AA', // always fails
        '3x0000000000000000000000000000000AA', // yields a "token already spent" error
    ];

    /**
     * The cData given to this visitor's Turnstile widget, which Cloudflare returns with the answer:
     * a keyed hash of the Bottle session the challenge was shown to. An answer is only accepted
     * from that session, so a token solved elsewhere (a solving service, another visitor, a page
     * someone else was shown) is refused. Turnstile allows letters, digits, - and _ (up to 255).
     */
    private function turnstile_cdata() : string {
        $key = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . '|' . BottleUtils::safe_const( 'BOTTLE_POW_KEY', '' );
        return substr( hash_hmac( 'sha256', 'bottle-turnstile|' . (string) $this->pipeline->session_id, $key ), 0, 32 );
    }

    // this site's host names, lower case and without a :port: the request's own, and the home and
    // site urls' (which can differ, such as www.example.com and example.com)
    private function turnstile_hosts() : array {
        $hosts = [ (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared against Cloudflare's reply
        if ( function_exists( 'home_url' ) ) {
            $hosts[] = (string) wp_parse_url( home_url(), PHP_URL_HOST );
            $hosts[] = (string) wp_parse_url( site_url(), PHP_URL_HOST );
        }
        $hosts = array_map( function( $host ) {
            return strtolower( preg_replace( '/:\d+$/', '', trim( $host ) ) );
        }, $hosts );
        return array_values( array_unique( array_filter( $hosts, 'strlen' ) ) );
    }

    /**
     * Why a successful Turnstile reply doesn't count for this request, or '' when it does.
     * Cloudflare's siteverify only says the widget was solved with this site key. Its reply also
     * says where (hostname: the page the widget was on) and carries the cData the widget was given:
     *  - hostname must be this site; solving services often solve the widget on their own pages
     *  - cData must be the one made for this visitor's session (turnstile_cdata)
     */
    public static function turnstile_reply_problem( array $reply, string $cdata, array $hosts ) : string {
        $hostname = strtolower( (string) ( $reply['hostname'] ?? '' ) );
        if ( $hostname === '' or ! in_array( $hostname, $hosts, true ) ) {
            return 'solved on another host (' . ( $hostname !== '' ? $hostname : 'none given' ) . ')';
        }
        // hash_equals: compares in constant time
        if ( $cdata === '' or ! hash_equals( $cdata, (string) ( $reply['cdata'] ?? '' ) ) ) {
            return 'solved for another session';
        }
        return '';
    }

    private function validateTurnstile($token, $secret, $remoteip = null) {
        // a failed check runs again in the same request (the pipeline checks for an answer before
        // and after the throttles), and Cloudflare accepts a token only once, so the second call
        // would only fail with "already spent": reuse the first answer instead of calling again
        static $checked = [];
        $memo = md5( (string) $token );
        if ( isset( $checked[ $memo ] ) ) {
            return $checked[ $memo ];
        }
        $checked[ $memo ] = $this->call_siteverify( $token, $secret, $remoteip );
        return $checked[ $memo ];
    }

    private function call_siteverify($token, $secret, $remoteip = null) {
        $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

        $data = [
            'secret' => $secret,
            'response' => $token
        ];

        if ($remoteip) {
            $data['remoteip'] = $remoteip;
        }

        // the WordPress HTTP API is loaded before mu-plugins, so it is available this early
        $response = wp_remote_post( $url, [
            'timeout' => 10,
            'body'    => $data,
        ] );

        $result = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $result ) or ! array_key_exists( 'success', $result ) ) {
            return ['success' => false, 'error-codes' => ['internal-error']];
        }

        return $result;

    }

}