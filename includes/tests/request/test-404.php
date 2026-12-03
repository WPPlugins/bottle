<?php
defined( 'ABSPATH' ) or die( 'Error' );

/**
 * 404 limits. Every 404 counts towards a limit per IP and a limit per path, except paths in the
 * ignore list.
 *
 * WordPress only knows a request is a 404 once it has fully loaded (template_redirect), so the
 * counting happens there, in BottleTest404. BottleTest404Early runs at the start of
 * the pipeline and refuses an IP or path that is already over its limit before the rest of
 * WordPress loads, and refuses an IP outright on a request for an instant-block path.
 */
class BottleTest404 extends BottleTestRequestPost404 {

    // how many of an IP's latest counted 404s are kept, to show in the throttle log what led to a refusal
    const RECENT_PATHS = 5;

    // paths kept in the recent list (and in a refusal's detail) are cut to this many characters: they're
    // only shown in the throttle log, and a scan of long random paths shouldn't fill the cache
    const SHOWN_PATH_LENGTH = 200;

    public function get_code() : string {
        return '404';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

		if ( $this->pipeline->notfound_enabled ) {
            return parent::should_run();
		} else {
            $this->result->result = BOTTLE_RESULT_NOTRUN;
            $this->result->run_status = BOTTLE_RUN_DISABLED;
            return false;
        }

    }

    public static function ip_key( $pipeline ) : string {
        return $pipeline->prefix . '_ip_404_' . $pipeline->req->ip;
    }

    public static function recent_key( $pipeline ) : string {
        return $pipeline->prefix . '_ip_404_recent_' . $pipeline->req->ip;
    }

    // WordPress's own public query variables (WP::$public_query_vars), used until the site's full list,
    // with those plugins and post types add, has been seen on a 404 (remember_query_vars)
    const CORE_QUERY_VARS = [ 'm', 'p', 'posts', 'w', 'cat', 'withcomments', 'withoutcomments', 's', 'search',
        'exact', 'sentence', 'calendar', 'page', 'paged', 'more', 'tb', 'pb', 'author', 'order', 'orderby', 'year',
        'monthnum', 'day', 'hour', 'minute', 'second', 'name', 'category_name', 'tag', 'feed', 'author_name',
        'pagename', 'page_id', 'error', 'attachment', 'attachment_id', 'subpost', 'subpost_id', 'preview', 'robots',
        'favicon', 'taxonomy', 'term', 'cpage', 'post_type', 'embed', 'random' ];

    // the site's public query variables, saved from a 404 request (autoloaded: the early check reads it
    // on every request)
    const QUERY_VARS_OPTION = 'bottle_query_vars';

    /**
     * What the per-path limit counts: the path, plus the names of any WordPress query variables in the
     * query string, such as /?author=… or /about/?s=…. Query variables are what can turn a working
     * page into a 404 (/?p=99999, /?author=99, /about/?s=x), and the early check refuses every request
     * to an entry over the limit, from any IP: counted by path alone, a burst of those (a crawler
     * following an old /?post_type=x link) would shut the home page, or any page, out for everyone.
     *
     * Only the names count, not their values, and every other parameter is left out: WordPress
     * ignores parameters it doesn't know (utm_source, gclid, fbclid), so they can't make a page 404,
     * and a scan can't escape the count by adding a different one to each request. Shown in the log
     * as /?author=…&p=….
     */
    public static function target( $pipeline ) : string {
        $path = (string) $pipeline->req->path;
        $query = wp_parse_url( (string) $pipeline->req->url, PHP_URL_QUERY );
        if ( ! is_string( $query ) or $query === '' ) {
            return $path;
        }
        parse_str( $query, $args );
        $names = array_map( 'strval', array_keys( array_intersect_key( $args, self::query_vars() ) ) );
        if ( ! $names ) {
            return $path;
        }
        sort( $names, SORT_STRING );
        return $path . '?' . implode( '&', array_map( function( $name ) {
            return $name . '=…';
        }, $names ) );
    }

    // the query variable names target() keeps, as keys. The saved list, so the early check (which runs
    // before WordPress builds its list) and the 404 count always build the same key
    private static function query_vars() : array {
        static $vars = null;
        if ( $vars === null ) {
            $saved = get_option( self::QUERY_VARS_OPTION );
            $vars = array_flip( is_array( $saved ) && $saved ? $saved : self::CORE_QUERY_VARS );
        }
        return $vars;
    }

    // saves the site's public query variables when they change (a plugin added or removed one). Called
    // on a 404, when WordPress has built the list; a variable it adds counts from the next request
    public static function remember_query_vars() {
        global $wp;
        if ( ! ( $wp instanceof WP ) or ! is_array( $wp->public_query_vars ) ) {
            return;
        }
        $vars = array_values( array_unique( array_filter( $wp->public_query_vars, 'is_string' ) ) );
        sort( $vars, SORT_STRING );
        if ( $vars !== get_option( self::QUERY_VARS_OPTION ) ) {
            update_option( self::QUERY_VARS_OPTION, $vars, true );
        }
    }

    // hashed so every key has the same length: a path can be several KB long, which would fill the
    // object cache, and a transient name over 172 characters fails to save, so long paths would never
    // be counted. Two paths sharing a hash only share a count, which can't help anyone past a limit
    public static function path_key( $pipeline ) : string {
        return $pipeline->prefix . '_path_404_' . md5( self::target( $pipeline ) );
    }

    public static function shown_path( string $path ) : string {
        if ( strlen( $path ) <= self::SHOWN_PATH_LENGTH ) {
            return $path;
        }
        // mb_strcut doesn't split a multibyte character; paths are usually percent-encoded ASCII anyway
        $cut = function_exists( 'mb_strcut' ) ? mb_strcut( $path, 0, self::SHOWN_PATH_LENGTH, 'UTF-8' ) : substr( $path, 0, self::SHOWN_PATH_LENGTH );
        return $cut . '…';
    }

    // whether a 404 for this request's path counts towards the limits
    public static function counts( $pipeline ) : bool {
        $path = (string) $pipeline->req->path;
        return BottleUtils::path_list_match( $path, $pipeline->notfound_ignore_list ) === '';
    }

    public static function ip_over_limit( $pipeline, $ip_count ) : bool {
        return intval( $ip_count ) > intval( $pipeline->notfound_per_ip );
    }

    public static function path_over_limit( $pipeline, $path_count ) : bool {
        return intval( $path_count ) > intval( $pipeline->notfound_per_path );
    }

    /**
     * Marks $result as refused for too many 404s. Bots are blocked; people are throttled, so they
     * get the proof-of-work page when that is enabled (and a 429 when it isn't), and can get
     * through. $detail is logged with it to explain the refusal (BottleAdminUtils::format_404_detail):
     * 'recent' (the IP's latest 404 paths), 'ip' (the IP is over its limit, no recent paths kept),
     * 'path' (the path over its own limit, see target()) or 'instant' (the instant-block entry that matched).
     */
    public static function refuse( $pipeline, BottleTestResult $result, array $detail = [] ) {
        $result->reason = BOTTLE_REASON_HTTP_404s;
        $result->result = $pipeline->req->is_bot ? BOTTLE_RESULT_BLOCK : BOTTLE_RESULT_THROTTLE;
        $result->run_status = BOTTLE_RUN_COMPLETE;
        $result->uri = $pipeline->req->path;
        $result->detail = $detail ? (string) wp_json_encode( $detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
        $pipeline->skip_the_rest = true;
    }

    public function run() : BottleTestResult {

		if ( $this->should_run() ) {

            $this->result->result = BOTTLE_RESULT_OK;
            $this->result->run_status = BOTTLE_RUN_COMPLETE;

            if ( ! is_404() ) {
                // let's call this a skip because this isn't a 404
                $this->result->run_status = BOTTLE_RUN_SKIP;
                return $this->result;
            }

            $pipeline = $this->pipeline;
            $path = (string) $pipeline->req->path;

            if ( ! self::counts( $pipeline ) ) {
                BottleUtils::debug_log( 'ignoring this 404 ' . $path );
                return $this->result;
            }

            BottleUtils::debug_log( 'counting this 404 ' . $path . ' ip: ' . $pipeline->req->ip );
            self::remember_query_vars();

            $window = $pipeline->notfound_measurement_window;
            $ip_key = self::ip_key( $pipeline );
            $path_key = self::path_key( $pipeline );
            $recent_key = self::recent_key( $pipeline );
            [ $ip_count, $path_count, $recent ] = BottleUtils::data_get_multiple( [ $ip_key, $path_key, $recent_key ] );

            // count IP and path independently
            if ( $ip_count ) {
                $ip_count = intval( $ip_count ) + 1;
                BottleUtils::count_increment( $ip_key, $ip_count, $window );
            } else {
                $ip_count = 1;
                BottleUtils::count_reset( $ip_key, $ip_count, $window );
            }
            if ( $path_count ) {
                $path_count = intval( $path_count ) + 1;
                BottleUtils::count_increment( $path_key, $path_count, $window );
            } else {
                $path_count = 1;
                BottleUtils::count_reset( $path_key, $path_count, $window );
            }

            // the IP's latest counted 404s, newest last
            $recent = is_array( $recent ) ? $recent : [];
            $recent[] = self::shown_path( $path );
            $recent = array_slice( $recent, -self::RECENT_PATHS );
            BottleUtils::data_set( $recent_key, $recent, $window );

            if ( self::ip_over_limit( $pipeline, $ip_count ) ) {
                BottleUtils::debug_log( 'refusing: too many 404s from ip ' . $ip_count . ' / ' . $pipeline->notfound_per_ip . ' request: ' . $path . ' ip: ' . $pipeline->req->ip );
                self::refuse( $pipeline, $this->result, [ 'recent' => $recent ] );
            } else if ( self::path_over_limit( $pipeline, $path_count ) ) {
                $target = self::target( $pipeline );
                BottleUtils::debug_log( 'refusing: too many 404s for path ' . $path_count . ' / ' . $pipeline->notfound_per_path . ' request: ' . $target . ' ip: ' . $pipeline->req->ip );
                self::refuse( $pipeline, $this->result, [ 'path' => self::shown_path( $target ) ] );
            }
        }

        return $this->result;
    }

}

/**
 * Runs at the start of the pipeline, before the rest of WordPress loads. Whether this request is a
 * 404 isn't known yet, so nothing is counted here: an IP or path already over its limit is
 * refused, and a request for an instant-block path puts its IP over the limit and is refused.
 * The counts expire after the measurement time.
 */
class BottleTest404Early extends BottleTestRequestPre404 {
    public function get_code() : string {
        return '404 Early';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {
		if ( $this->pipeline->notfound_enabled ) {
            return parent::should_run();
		}
        $this->result->result = BOTTLE_RESULT_NOTRUN;
        $this->result->run_status = BOTTLE_RUN_DISABLED;
        return false;
    }

    public function run() : BottleTestResult {
		if ( ! $this->should_run() ) {
            return $this->result;
        }
        $this->result->result = BOTTLE_RESULT_OK;
        $this->result->run_status = BOTTLE_RUN_COMPLETE;

        $pipeline = $this->pipeline;
        $path = (string) $pipeline->req->path;

        // instant block: the ignore list still wins, so a false match can be undone there
        if ( $pipeline->notfound_instant_enabled ) {
            $entry = BottleUtils::path_list_match( $path, $pipeline->notfound_instant_list );
            if ( $entry !== '' and BottleUtils::path_list_match( $path, $pipeline->notfound_ignore_list ) === '' ) {
                BottleUtils::debug_log( 'refusing: instant-block path ' . $path . ' (' . $entry . ') ip: ' . $pipeline->req->ip );
                // over the limit for the rest of the measurement time
                BottleUtils::data_set( BottleTest404::ip_key( $pipeline ), intval( $pipeline->notfound_per_ip ) + 1, $pipeline->notfound_measurement_window );
                BottleTest404::refuse( $pipeline, $this->result, [ 'instant' => $entry ] );
                return $this->result;
            }
        }

        [ $ip_count, $path_count ] = BottleUtils::data_get_multiple( [
            BottleTest404::ip_key( $pipeline ),
            BottleTest404::path_key( $pipeline ),
        ] );

        if ( BottleTest404::ip_over_limit( $pipeline, $ip_count ) ) {
            BottleUtils::debug_log( 'refusing early, IP over the 404 limit: ' . intval( $ip_count ) . ' / ' . $pipeline->notfound_per_ip . ' request: ' . $path . ' ip: ' . $pipeline->req->ip );
            // the log says why, with the IP's latest 404s: an IP over its limit is refused on every
            // page, so the refused request is often one that would have worked, such as /. Read only
            // here, on a refusal, to keep the check on every other request to one round trip
            $recent = BottleUtils::data_get( BottleTest404::recent_key( $pipeline ) );
            BottleTest404::refuse( $pipeline, $this->result, is_array( $recent ) && $recent ? [ 'recent' => $recent ] : [ 'ip' => 1 ] );
        } else if ( BottleTest404::path_over_limit( $pipeline, $path_count ) ) {
            $target = BottleTest404::target( $pipeline );
            BottleUtils::debug_log( 'refusing early, path over the 404 limit: ' . intval( $path_count ) . ' / ' . $pipeline->notfound_per_path . ' request: ' . $target . ' ip: ' . $pipeline->req->ip );
            BottleTest404::refuse( $pipeline, $this->result, [ 'path' => BottleTest404::shown_path( $target ) ] );
        }
        return $this->result;
    }
}
