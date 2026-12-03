<?php
defined( 'ABSPATH' ) or die( 'Error' );

// perf opt
//require_once plugin_dir_path( __FILE__ ) . '../vendor/autoload.php';
require plugin_dir_path( __FILE__ ) . '../vendor/adhocore/jwt/src/JWTException.php';
require plugin_dir_path( __FILE__ ) . '../vendor/adhocore/jwt/src/ValidatesJWT.php';
require plugin_dir_path( __FILE__ ) . '../vendor/adhocore/jwt/src/JWT.php';

use Ahc\Jwt\JWT;

class BottleSessionJWT {
    
    private $jwt;
    private $payload = [];
    private $prefix = '_bottle';

    // true once the payload differs from the token the browser sent, so persist_session() only
    // signs and sends a new cookie when something actually changed. Sending Set-Cookie on every
    // response also stops a proxy cache (varnish, a cdn) from caching the page.
    private $dirty = false;

    public function __construct() {

        // Instantiate with key, algo, maxAge and leeway.
        $key = 'b0ttl3-fa11b&c*!';
        if (defined('BOTTLE_POW_KEY')) {
            $key = BOTTLE_POW_KEY;
        }
        $this->jwt = new JWT($key, 'HS256', 3600, 10);

    }

    public function instantiate_existing_session() {
        $existing_token = (isset($_COOKIE[$this->prefix . '_token'])) ? sanitize_text_field(wp_unslash($_COOKIE[$this->prefix . '_token'])) : false;
        if ( $existing_token and $this->decode_jwt( $existing_token )) {
            return true;
        } else {
            return false;
        }
    }

    public function create_new_session() {
        // not a true unique id, but hopefully good enough
        $uuid = uniqid('', true);
        $this->set_session_var( 'session_id', $uuid );
        return $uuid;
    }

    public function set_session_var( $key, $val ) {
        if ( ! array_key_exists( $key, $this->payload ) or $this->payload[ $key ] !== $val ) {
            $this->payload[ $key ] = $val;
            $this->dirty = true;
        }
    }

    public function get_session_var( $key ) {
        if ( array_key_exists( $key, $this->payload ) ) {
            return $this->payload[$key];
        }
        return false;
    }

    public function unset_session_var( $key ) {
        if ( array_key_exists( $key, $this->payload ) ) {
            unset( $this->payload[$key]);
            $this->dirty = true;
            return true;
        }
        return false;
    }

	public function persist_session() {
        if ( ! $this->dirty ) {
            // the browser already holds this exact token. Session lifetime is unaffected: the token
            // keeps the exp claim it was first issued with, so re-signing it never extended it
            return;
        }
        if ( ! headers_sent() ) {
            if ( BottleUtils::debug_enabled() ) {
                BottleUtils::debug_log('persisting session');
                foreach ( $this->payload as $key => $val ) {
                    BottleUtils::debug_log( sprintf( '   %s => %s', $key, $val ) );
                }
            }
            $token = $this->create_jwt();
            // HttpOnly: no script needs it (the proof-of-work page sets its own cookie). Secure on https
            // sites only, or http sites would never get it back. SameSite=Lax, not Strict: a visitor
            // arriving from a link on another site must keep their session, or each arrival would
            // count as a new session for the Sessions per IP limit
            setcookie( $this->prefix . '_token', $token, [
                'expires'  => time() + DAY_IN_SECONDS,
                'path'     => '/',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ] );
            $this->dirty = false;
        } else {
            // if something started output before us, prevent improper output
            BottleUtils::debug_log('###### error persisting session: headers already sent ######');
            /*foreach (headers_list() as $header) {
                BottleUtils::debug_log('header: ' . $header);
            }*/
        }

        // FAKE the php session to bust cache - experimental
        // possibly a feature that could be added if someone can't
        // figure out the varnish vcl modifications.
        //setcookie("PHPSESSID", 'bust-varnish', time() + (86400 * 30), "/"); // 86400 = 1 day
	}

    /** Internal to JWT session only **/

    private function create_jwt() {

        $token = $this->jwt->encode( $this->payload );
        return $token;
    }

    private function decode_jwt( $token ) {
        
        try {
            $decoded_payload = $this->jwt->decode($token);
            $this->payload = $decoded_payload;
        } catch( Ahc\Jwt\JWTException $ex ) {
            $decoded_payload = false;
        }
        return $decoded_payload;
    }
}