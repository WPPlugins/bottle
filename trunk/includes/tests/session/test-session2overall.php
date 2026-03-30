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

		if ( $this->pipeline->overall_enabled and $this->pipeline->overall_uri_list ) {

			preg_match('/(' . $this->pipeline->overall_uri_list . ')/', $this->pipeline->req_path, $matches, PREG_OFFSET_CAPTURE);
			if ( $matches ) {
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

            $overall = get_transient( "{$this->pipeline->prefix}_overall_requests" );
            
            // don't throttle for logged in users
            if ($overall and $overall['time'] + $this->pipeline->overall_measurement_window > time()) {
                
                if ($overall['count'] > $this->pipeline->overall_throttle_request_limit) {
                    
                    BottleUtils::debug_log('throttle in effect ***************');
                    
                    $this->result->reason = BOTTLE_REASON_OVERALL;
                    $this->result->result = BOTTLE_RESULT_THROTTLE;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                    $this->pipeline->skip_the_rest = true;                    
                    
                    $this->result->uri = $this->pipeline->req_path;
                } else {
                    $overall['count'] = intval($overall['count']) + 1;
                    // tracking
                    set_transient( "{$this->pipeline->prefix}_overall_requests", $overall, $this->pipeline->overall_measurement_window );
                }
            } else {
                // reset to 1 when this transient expires
                BottleUtils::debug_log('resetting throttle');
                $overall = [
                    'count'	=> 1,
                    'time' => time(),
                ];
                set_transient( "{$this->pipeline->prefix}_overall_requests", $overall, $this->pipeline->overall_measurement_window );
                // tracking
            }
            
        }
        
        return $this->result;
    }
}