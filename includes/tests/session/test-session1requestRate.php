<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestSessionRequestRate extends BottleTestSessionBase {
    public function get_code() : string {
        return 'Request Rate';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

		if ( $this->pipeline->excess_rate_enabled ) {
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

            $measurement = $this->pipeline->session->get_session_var($this->pipeline->prefix . '_measurement') ?? 0;

            // initialize these all to 0 to avoid warnings
            $rate = 0;
            $excess_rate = 0;
            $time = 0;
            $remaining = 0;
            $elapsed = 0;

            // if measurement is older than 10 minutes, expire it and start fresh
            if ($measurement + $this->pipeline->excess_measurement_window < time()) {
                $this->pipeline->session->set_session_var($this->pipeline->prefix . '_measurement', time());
                $this->pipeline->session->set_session_var($this->pipeline->prefix . '_request_count', 1);

                // tracking

            } else {
                $time = $this->pipeline->session->get_session_var($this->pipeline->prefix . '_start_time');
                $remaining = (intval($this->pipeline->session->get_session_var($this->pipeline->prefix . '_measurement')) + $this->pipeline->excess_measurement_window) - time();
                $elapsed = time() - $time;
                $count = intval($this->pipeline->session->get_session_var($this->pipeline->prefix . '_request_count'));
                
                $rate = 0;
                $measurement_time = $this->pipeline->excess_measurement_window - $remaining;
                if ($measurement_time > 0) { // fix division by 0
                    $rate = round( ($count / ($this->pipeline->excess_measurement_window - $remaining)), 3);
                }
                
                $excess_rate = $this->pipeline->excess_rate_public;
                
                if ( BottleUtils::is_logged_in() ) {
                    $excess_rate = $this->pipeline->excess_rate_user;
                    BottleUtils::debug_log( ' -- logged in' );
                } else {
                    BottleUtils::debug_log( ' -- NOT logged in' );
                }

                BottleUtils::debug_log( "session requests $count rate $rate / $excess_rate over $measurement_time with $remaining remaining" );

                // a little padding because each time the measurement period resets, the rate
                // will artifically be high.
                if ($count > 5 and $rate > $excess_rate) {
                    BottleUtils::debug_log('session excess request rate *************** ' . $this->pipeline->req->ip);
                    
                    BottleUtils::debug_log( 'session_rate ' . $this->pipeline->req->ip . ' ' . $this->pipeline->session_id );
                    
                    $this->result->reason = BOTTLE_REASON_SESSION_RATE;
                    $this->result->result = BOTTLE_RESULT_THROTTLE;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                    $this->pipeline->skip_the_rest = true;
                    
                    $this->result->uri = $this->pipeline->req->path;
                } else {
                    // tracking
                }

                if ($count) {
                    $count = $count + 1;
                } else {
                    $count = 1;
                }
                $this->pipeline->session->set_session_var($this->pipeline->prefix . '_request_count', $count);
            }
        }
        
        return $this->result;
    }

}