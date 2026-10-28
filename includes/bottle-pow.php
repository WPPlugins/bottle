<?php
defined( 'ABSPATH' ) or die( 'Error' );

// https://dev.to/ratmd/simple-proof-of-work-in-javascript-3kgm
class BottlePow {
    
    private $cookie;
    private $prefix = '_bottle';
    private $pipeline;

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
                
                // todo look at $this->pipeline->req->ip
                $remoteip = $_SERVER['HTTP_CF_CONNECTING_IP'] ??
                $_SERVER['HTTP_X_FORWARDED_FOR'] ??
                $_SERVER['REMOTE_ADDR'];

                BottleUtils::debug_log('checking turnstile... ' . $this->cookie);
                $validation = $this->validateTurnstile( $this->cookie, $secret, $remoteip );
                if ( $validation['success'] ) {
                    // success
                    $this->pipeline->session->set_session_var($this->prefix . '_pow_verified', time());
                    $this->pipeline->record_pow( 'Solved', false ); // throttle:false
                    BottleUtils::debug_log('turnstile pow token verified for ip: ' . $this->pipeline->req->ip );
                    // all other logging occurs in the pipeline
                    BottleUtils::log( $this->pipeline->req->ip, $this->pipeline->req->user_agent, $this->pipeline->req->is_bot, $this->pipeline->req->is_verified_bot, $this->req->is_verifiable_bot, BOTTLE_REASON_POW_SOLVED, $this->pipeline->req->path );
                    return true;
                } else {
                    // invalid token show error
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
                        BottleUtils::log( $this->pipeline->req->ip, $this->pipeline->req->user_agent, $this->pipeline->req->is_bot, $this->pipeline->req->is_verified_bot, $this->req->is_verifiable_bot, BOTTLE_REASON_POW_SOLVED, $this->pipeline->req->path );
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

    public function set_pow_data() {
        $data = BottleUtils::get_random_string( BOTTLE_POW_DATA_LENGTH );
        $this->pipeline->session->set_session_var($this->prefix . '_pow_data', $data);
        $this->pipeline->session->set_session_var($this->prefix . '_pow_time', time());
        return $data;
    }

    public function write_page( $auto = true ) {

        // test if turnstile is enabled, and if so,
        // render the turnstile page instead
        if ( $this->pipeline->pow_turnstile_site_key and $this->pipeline->pow_turnstile_secret_key ) {
            $this->write_page_turnstile( $auto );
            return;
        }

        nocache_headers();

        $data = $this->pipeline->session->get_session_var($this->prefix . '_pow_data');

        ?>
<!DOCTYPE html>
<html lang="en">
    <head>
    <title><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_CONFIRM', 'Confirming your humanity...') ) ?></title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        .bottle-logo { color: #276d27 }
        @media screen and (max-width: 420px) {
            .bottle-logo {
                font-size: .85em;
            }
        }
        .lds-grid{color:#276d27}.lds-grid,.lds-grid div{box-sizing:border-box}.lds-grid{display:inline-block;position:relative;width:80px;height:80px}.lds-grid div{position:absolute;width:16px;height:16px;border-radius:50%;background:currentColor;animation:lds-grid 1.2s linear infinite}.lds-grid div:nth-child(1){top:8px;left:8px;animation-delay:0s}.lds-grid div:nth-child(2){top:8px;left:32px;animation-delay:-0.4s}.lds-grid div:nth-child(3){top:8px;left:56px;animation-delay:-0.8s}.lds-grid div:nth-child(4){top:32px;left:8px;animation-delay:-0.4s}.lds-grid div:nth-child(5){top:32px;left:32px;animation-delay:-0.8s}.lds-grid div:nth-child(6){top:32px;left:56px;animation-delay:-1.2s}.lds-grid div:nth-child(7){top:56px;left:8px;animation-delay:-0.8s}.lds-grid div:nth-child(8){top:56px;left:32px;animation-delay:-1.2s}.lds-grid div:nth-child(9){top:56px;left:56px;animation-delay:-1.6s}@keyframes lds-grid{0%,100%{opacity:1}50%{opacity:.5}}
    </style>
    </head>
    <body>
    <div style="display: flex; align-items: center; justify-content: center; height: 100vh;">
        <div style="width: 100vw; margin: 0 auto; text-align: center;">
            <pre class="bottle-logo">
██████╗  ██████╗ ████████╗████████╗██╗     ███████╗
██╔══██╗██╔═══██╗╚══██╔══╝╚══██╔══╝██║     ██╔════╝
██████╔╝██║   ██║   ██║      ██║   ██║     █████╗  
██╔══██╗██║   ██║   ██║      ██║   ██║     ██╔══╝  
██████╔╝╚██████╔╝   ██║      ██║   ███████╗███████╗
╚═════╝  ╚═════╝    ╚═╝      ╚═╝   ╚══════╝╚══════╝
            </pre>

            <?php if ( ! $auto) { ?>
            <button type="button" data-process><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_ACCESS', 'Access Website') ) ?></button><br><br>
            <?php } ?>

            <div style="font-family: sans-serif;">
                <?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_STATUS', 'Status') ) ?>: <span data-status><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_PENDING', 'Pending') ) ?></span>
            </div>
        </div>
    </div>

    <script>

    function setCookie(name,value,minutes) {
        var expires = "";
        if (minutes) {
            var date = new Date();
            date.setTime(date.getTime() + (minutes*60*1000));
            expires = "; expires=" + date.toUTCString();
        }
        document.cookie = name + "=" + (value || "")  + expires + "; path=/";
    }

    function getCookie(name) {
        const value = `; ${document.cookie}`;
        const parts = value.split(`; ${name}=`);
        if (parts.length === 2) return parts.pop().split(';').shift();
    }

    function processTask() {
        return function () {
            function sha512(text) {
                return new Promise((resolve, reject) => {
                    let buffer = (new TextEncoder).encode(text);
                    crypto.subtle.digest('SHA-512', buffer.buffer).then(result => {
                        resolve(Array.from(new Uint8Array(result)).map(
                            c => c.toString(16).padStart(2, '0')
                        ).join(''));
                    }, reject);
                });
            }

            addEventListener('message', async (event) => {
                let data = event.data.data;
                let difficulty = event.data.difficulty;
                let hash;
                let nonce = 0;
                do {
                    hash = await sha512(data + nonce++);
                } while(hash.substr(0, difficulty) !== Array(difficulty + 1).join('0'));
                nonce--;
                postMessage({ 
                    hash,
                    data,
                    difficulty,
                    nonce
                });
            });
        }.toString();
    }

    function process(data, difficulty = 5) {
        return new Promise((resolve, reject) => {
            let webWorkerURL = URL.createObjectURL(new Blob([
                '(', processTask(), ')()'
            ], { type: 'application/javascript' }));

            // Create WebWorker
            let worker = new Worker(webWorkerURL);

            worker.onmessage = (event) => {
                worker.terminate();
                resolve(event.data);
            };

            worker.onerror = (event) => {
                worker.terminate();
                reject();
            };

            // Execute WebWorker Task
            worker.postMessage({
                data,
                difficulty
            });

            // Destroy URL Object
            URL.revokeObjectURL(webWorkerURL);
        });
    }

    const status = document.querySelector('[data-status]');
    if ( getCookie('<?php echo esc_html($this->get_pow_key()) ?>') ) {
        setCookie('<?php echo esc_html($this->get_pow_key()) ?>', false, -1);
    }
    <?php if ( $auto) { ?>
    document.addEventListener("DOMContentLoaded", function() {
    <?php } else { ?>
    
    document.querySelector('[data-process]').addEventListener('click', () => {
    <?php } ?>
        status.innerHTML = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_CONFIRM', 'Confirming your humanity...') ) ?><br><br>`;
        status.innerHTML += '<div class="lds-grid"><div></div><div></div><div></div><div></div><div></div><div></div><div></div><div></div><div></div></div>';
        
        let timeStart = Date.now();
        let hash = process('<?php echo esc_html($data) ?>', 5).then(
            response => {
                setCookie('<?php echo esc_html($this->get_pow_key()) ?>',`${response.hash}|${response.nonce}|${Date.now()-timeStart}`,5);
                //status.innerHTML = `Done in ${Date.now()-timeStart}ms<br>Result: ${response.hash}<br>Nonce: ${response.nonce}<br>`;
                status.innerHTML = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_DONE', 'Done!') ) ?> <a href="<?php echo esc_html($this->pipeline->req->url) ?>"><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_CONTINUE', 'Continue') ) ?></a>`;
                <?php if ( $auto) { ?>
                location.href = `<?php echo esc_html($this->pipeline->req->url) ?>`;
                <?php } ?>
            }, 
            err => status.innerText = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_ERROR', 'An error occurred') ) ?>`
        );
    });
    </script>
    </body>
</html>
        <?php
    }

    public function write_page_turnstile( $auto = true ) {

        nocache_headers();

        ?>
<!DOCTYPE html>
<html lang="en">
    <head>
    <title><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_CONFIRM', 'Confirming your humanity...') ) ?></title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="preconnect" href="https://challenges.cloudflare.com" />
    <script
        src="https://challenges.cloudflare.com/turnstile/v0/api.js"
        async
        defer
    ></script>
    <style>
        .bottle-logo { color: #276d27 }
        @media screen and (max-width: 420px) {
            .bottle-logo {
                font-size: .85em;
            }
        }
    </style>
    </head>
    <body>
    <div style="display: flex; align-items: center; justify-content: center; height: 100vh;">
        <div style="width: 100vw; margin: 0 auto; text-align: center;">
            <pre class="bottle-logo">
██████╗  ██████╗ ████████╗████████╗██╗     ███████╗
██╔══██╗██╔═══██╗╚══██╔══╝╚══██╔══╝██║     ██╔════╝
██████╔╝██║   ██║   ██║      ██║   ██║     █████╗  
██╔══██╗██║   ██║   ██║      ██║   ██║     ██╔══╝  
██████╔╝╚██████╔╝   ██║      ██║   ███████╗███████╗
╚═════╝  ╚═════╝    ╚═╝      ╚═╝   ╚══════╝╚══════╝
            </pre>

            <?php if ( ! $auto) { ?>
            <button type="button" data-process><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_ACCESS', 'Access Website') ) ?></button><br><br>
            <?php } ?>

            <div style="font-family: sans-serif;">
                <?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_STATUS', 'Status') ) ?>: <span data-status><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_PENDING', 'Pending') ) ?></span>
            </div>

            <div
                id="turnstile-container"
                data-sitekey="<?php echo esc_html($this->pipeline->pow_turnstile_site_key) ?>"
                data-theme="light"
                data-size="normal"
                data-callback="onTurnstileSuccess"
                data-error-callback="onTurnstileError"
                data-expired-callback="onTurnstileExpired"
            ></div>

        </div>
    </div>

    <script>

    const status = document.querySelector('[data-status]');

    function onTurnstileSuccess( token ) {
        status.innerHTML = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_DONE', 'Done!') ) ?> <a href="<?php echo esc_html($this->pipeline->req->url) ?>"><?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_CONTINUE', 'Continue') ) ?></a><br><br>`;
        console.log("Turnstile token received:", token);
        setCookie('<?php echo esc_html($this->get_pow_key()) ?>',`${token}`,5);
        location.href = `<?php echo esc_html($this->pipeline->req->url) ?>`;
    }

	function onTurnstileError( errorCode ) {
		console.error("Turnstile error:", errorCode);
        status.innerText = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_ERROR', 'An error occurred') ) ?>`;
	}

	function onTurnstileExpired() {
		console.warn("Turnstile token expired");
        status.innerText = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_ERROR', 'An error occurred') ) ?>`;
	}

    function setCookie(name,value,minutes) {
        var expires = "";
        if (minutes) {
            var date = new Date();
            date.setTime(date.getTime() + (minutes*60*1000));
            expires = "; expires=" + date.toUTCString();
        }
        document.cookie = name + "=" + (value || "")  + expires + "; path=/";
    }

    function getCookie(name) {
        const value = `; ${document.cookie}`;
        const parts = value.split(`; ${name}=`);
        if (parts.length === 2) return parts.pop().split(';').shift();
    }

    if ( getCookie('<?php echo esc_html($this->get_pow_key()) ?>') ) {
        setCookie('<?php echo esc_html($this->get_pow_key()) ?>', false, -1);
    }
    <?php if ( $auto) { ?>
    window.addEventListener('load', () => {
    <?php } else { ?>
    
    document.querySelector('[data-process]').addEventListener('click', () => {
    <?php } ?>
        const widgetId = turnstile.render("#turnstile-container");
        status.innerHTML = `<?php echo esc_html( BottleUtils::safe_const('BOTTLE_STR_CONFIRM', 'Confirming your humanity...') ) ?><br><br>`;
    });
    </script>
    </body>
</html>
        <?php
    }

    private function validateTurnstile($token, $secret, $remoteip = null) {
        $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

        $data = [
            'secret' => $secret,
            'response' => $token
        ];

        if ($remoteip) {
            $data['remoteip'] = $remoteip;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || $error !== '') {
            return ['success' => false, 'error-codes' => ['internal-error']];
        }

        return json_decode($response, true);

    }

}