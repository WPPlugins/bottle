<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestRequestPerIPRequestRate extends BottleTestRequestPre404 {
    public function get_code() : string {
        return 'Rate Per IP';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

		if ( $this->pipeline->rate_per_ip_enabled ) {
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

            BottleUtils::debug_log( 'request rate per ip');

            // initialize these all to 0 to avoid warnings
            $rate = 0;
            $excess_rate = 0;
            $time = 0;
            $remaining = 0;
            $elapsed = 0;

            // the count and the time its window started, fetched together in one cache round trip
            $key = $this->pipeline->prefix . '_ip_rate_' . $this->pipeline->req->ip;
            [ $count, $start ] = BottleUtils::data_get_multiple( [ $key, $key . '_measurement' ] );

            $remaining = (intval($start) + $this->pipeline->rate_per_ip_measurement_window) - time();

            // reset when remaining goes negative
            if ($count and $remaining > 0) {

                $count = intval($count) + 1;				
                BottleUtils::count_increment( $this->pipeline->prefix . '_ip_rate_' . $this->pipeline->req->ip, $count, $this->pipeline->rate_per_ip_measurement_window );

                // perform rate measurement calculation                
                $elapsed = time() - $time;
                
                $rate = 0;
                $measurement_time = $this->pipeline->rate_per_ip_measurement_window - $remaining;
                if ($measurement_time > 0) { // fix division by 0
                    $rate = round( ($count / ($this->pipeline->rate_per_ip_measurement_window - $remaining)), 3);
                }
                $excess_rate = $this->pipeline->rate_per_ip_throttle_request_limit;
                

                // provide a small buffer before calculating the rate
                if ($count > 5 and $rate > $excess_rate) {

                    BottleUtils::debug_log( 'throttling IP requests ' . $count . ' rate: ' . $rate . ' session: ' . $this->pipeline->session_id . ' request: ' . $this->pipeline->req->path . ' ip: ' . $this->pipeline->req->ip );

                    $this->result->reason = BOTTLE_REASON_HTTP_RATE;
                    $this->result->result = BOTTLE_RESULT_THROTTLE;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                    $this->pipeline->skip_the_rest = true;

                    $this->result->uri = $this->pipeline->req->path;

                } else {
                    BottleUtils::debug_log( "measuring IP requests $count rate $rate / $excess_rate over $measurement_time with $remaining remaining" );
                }
    
            } else {
                // start
                $count = 1;
                BottleUtils::count_reset( $this->pipeline->prefix . '_ip_rate_' . $this->pipeline->req->ip, $count, $this->pipeline->rate_per_ip_measurement_window );
                BottleUtils::time_set( $this->pipeline->prefix . '_ip_rate_' . $this->pipeline->req->ip . '_measurement', time(), $this->pipeline->rate_per_ip_measurement_window );
            }

        }
        
        return $this->result;
    }

}