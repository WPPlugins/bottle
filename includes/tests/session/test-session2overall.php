<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestSessionOverall extends BottleTestSessionBase {
    public function get_code() : string {
        return 'Overall';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

		if ( $this->pipeline->overall_enabled and !empty($this->pipeline->overall_uri_list) ) {

			// /path matches the start, * anything, other text anywhere (no extension matching)
			if ( BottleUtils::path_list_match( (string) $this->pipeline->req->path, $this->pipeline->overall_uri_list, false ) !== '' ) {
                return parent::should_run();
            } else {
                $this->result->result = BOTTLE_RESULT_OK;
                $this->result->run_status = BOTTLE_RUN_SKIP;
                return false;
            }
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

            if ( $this->pipeline->overall_force_pow ) {
                BottleUtils::debug_log('force PoW throttle in effect ***************');
                
                $this->result->reason = BOTTLE_REASON_OVERALL;
                $this->result->result = BOTTLE_RESULT_THROTTLE;
                $this->result->run_status = BOTTLE_RUN_COMPLETE;
                $this->pipeline->skip_the_rest = true;                    
                
                $this->result->uri = $this->pipeline->req->path;
            } else {

                // both fetched together in one cache round trip
                [ $overall_time, $overall_count ] = BottleUtils::data_get_multiple( [
                    $this->pipeline->prefix . '_overall_requests_time',
                    $this->pipeline->prefix . '_overall_requests_count',
                ] );
                // don't throttle for logged in users
                if ($overall_time and $overall_count and $overall_time + $this->pipeline->overall_measurement_window > time()) {
                    
                    if ($overall_count > $this->pipeline->overall_throttle_request_limit) {
                        
                        BottleUtils::debug_log('throttle in effect ***************');
                        
                        $this->result->reason = BOTTLE_REASON_OVERALL;
                        $this->result->result = BOTTLE_RESULT_THROTTLE;
                        $this->result->run_status = BOTTLE_RUN_COMPLETE;
                        $this->pipeline->skip_the_rest = true;                    
                        
                        $this->result->uri = $this->pipeline->req->path;
                    }
                    $overall_count = intval($overall_count) + 1;
                    // tracking
                    BottleUtils::count_increment( $this->pipeline->prefix . '_overall_requests_count', $overall_count, $this->pipeline->overall_measurement_window );
                    
                } else {
                    // reset to 1 when this measurement window expires
                    BottleUtils::debug_log('resetting throttle');
                    BottleUtils::time_set( $this->pipeline->prefix . '_overall_requests_time', time(), $this->pipeline->overall_measurement_window );
                    BottleUtils::count_reset( $this->pipeline->prefix . '_overall_requests_count', 1, $this->pipeline->overall_measurement_window );
                    // tracking
                }
            }
            
        }
        
        return $this->result;
    }
}