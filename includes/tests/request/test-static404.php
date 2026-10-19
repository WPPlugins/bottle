<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestStatic404 extends BottleTestRequestPost404 {
    public function get_code() : string {
        return 'Static 404';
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

    public function run() : BottleTestResult {

		if ( $this->should_run() ) {

            $this->result->result = BOTTLE_RESULT_OK;
            $this->result->run_status = BOTTLE_RUN_COMPLETE;

            if (is_404()) {

                // TEST: check how many static 404s there are per ip. If they exceed threshold, exit
                // to reduce processing duration.

                BottleUtils::debug_log( '404: session: ' . $this->pipeline->session_id . ' request: ' . $this->pipeline->req->path . ' ip: ' . $this->pipeline->req->ip );

                $count404 = false;
                // either we count all 404s, or only those that match our specified 404s list
                if ( !empty($this->pipeline->notfound_uri_list) ) {
                    preg_match('/(.*)(' . $this->pipeline->notfound_uri_list . ')(.*)/', $this->pipeline->req->path, $matches, PREG_OFFSET_CAPTURE);
                    if ($matches) {
                        // count it
                        $count404 = true;
                    }
                } else {
                    // count it
                    $count404 = true;
                }

                // if we are counting it, increment, and also check to see if we've exceeded the threshold
                if ( $count404 ) {
                    
                    BottleUtils::debug_log( 'counting this 404 ' . $this->pipeline->req->path . ' ip: ' . $this->pipeline->req->ip );

                    $ip_obj = BottleUtils::count_get( $this->pipeline->prefix . '_ip_404_' . $this->pipeline->req->ip );
                    $path_obj = BottleUtils::count_get( $this->pipeline->prefix . '_path_404_' . $this->pipeline->req->path );

                    // prepare for incrementing by making sure counts exist in cache. Refactored this to allow
                    // independent counting of IP and path.

                    if ( $ip_obj ) {
                        $ip_obj = intval($ip_obj) + 1;
                        BottleUtils::count_increment( $this->pipeline->prefix . '_ip_404_' . $this->pipeline->req->ip, $ip_obj, $this->pipeline->notfound_measurement_window );
                    } else {
                        $ip_obj = 1;
                        BottleUtils::count_reset( $this->pipeline->prefix . '_ip_404_' . $this->pipeline->req->ip, $ip_obj, $this->pipeline->notfound_measurement_window );
                    }

                    if ( $path_obj ) {
                        $path_obj = intval($path_obj) + 1;
                        BottleUtils::count_increment( $this->pipeline->prefix . '_path_404_' . $this->pipeline->req->path, $path_obj, $this->pipeline->notfound_measurement_window );
                    } else {
                        $path_obj = 1;
                        BottleUtils::count_reset( $this->pipeline->prefix . '_path_404_' . $this->pipeline->req->path, $path_obj, $this->pipeline->notfound_measurement_window );
                    }                    

                    if (
                        ( intval($ip_obj) > $this->pipeline->notfound_per_ip )
                        or
                        ( intval($path_obj) > $this->pipeline->notfound_per_path )
                    ) {
                        
                        if ( $this->pipeline->notfound_uri_list ) {

                            BottleUtils::debug_log( 'blocking static 404s: ' . $ip_obj . ' / ' . $this->pipeline->notfound_per_ip . '; ' . $path_obj . ' / ' . $this->pipeline->notfound_per_path . '; session: ' . $this->pipeline->session_id . ' request: ' . $this->pipeline->req->path . ' ip: ' . $this->pipeline->req->ip );

                            // outright clobber all processing when excessive 404s are hit for performance
                            $this->result->reason = BOTTLE_REASON_HTTP_404s;
                            $this->result->result = BOTTLE_RESULT_BLOCK;
                            $this->result->run_status = BOTTLE_RUN_COMPLETE;
                            $this->pipeline->skip_the_rest = true;

                            $this->result->uri = $this->pipeline->req->path;
                        } else {

                            BottleUtils::debug_log( 'throttling 404s: ' . $ip_obj . ' / ' . $this->pipeline->notfound_per_ip . '; ' . $path_obj . ' / ' . $this->pipeline->notfound_per_path . '; session: ' . $this->pipeline->session_id . ' request: ' . $this->pipeline->req->path . ' ip: ' . $this->pipeline->req->ip );

                            $this->result->reason = BOTTLE_REASON_HTTP_404s;
                            $this->result->result = BOTTLE_RESULT_THROTTLE;
                            $this->result->run_status = BOTTLE_RUN_COMPLETE;
                            $this->pipeline->skip_the_rest = true;

                            $this->result->uri = $this->pipeline->req->path;
                        }
                    }
                } else {
                    BottleUtils::debug_log( 'ignoring this 404');
                }
            } else {

                // let's call this a skip because this isn't a 404
                $this->result->run_status = BOTTLE_RUN_SKIP;

            }
            
        }
        
        return $this->result;
    }

}