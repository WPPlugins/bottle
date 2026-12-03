<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestExcludeIP extends BottleTestExcludeBase {
    public function get_code() : string {
        return 'IP';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {
        
        if ( $this->pipeline->exclude_matching_enabled and !empty($this->pipeline->exclude_ips_list) ) {
            return parent::should_run();
        } else {
            $this->result->result = BOTTLE_RESULT_NOTRUN;
            $this->result->run_status = BOTTLE_RUN_DISABLED;
            return false;
        }
    }

    public function run() : BottleTestResult {

		if ( $this->should_run() ) {
			// an IP address or CIDR range (see BottleUtils::ip_list_match)
			if ( BottleUtils::ip_list_match( (string) $this->pipeline->req->ip, $this->pipeline->exclude_ips_list ) !== '' ) {
				BottleUtils::debug_log( '=========== skipping bottle (exclude IP) ===========> ' . $this->pipeline->req->ip );
                $this->result->result = BOTTLE_RESULT_EXCLUDE;
                $this->result->run_status = BOTTLE_RUN_COMPLETE;
                $this->pipeline->skip_the_rest = true;
				
			} else {
                $this->result->result = BOTTLE_RESULT_OK;
                $this->result->run_status = BOTTLE_RUN_COMPLETE;
            }
        }
        
        return $this->result;
    }

}