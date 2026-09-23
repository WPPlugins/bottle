<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestExcludeURL extends BottleTestExcludeBase {
    public function get_code() : string {
        return 'URL';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

        if ( $this->pipeline->exclude_matching_enabled and ($this->pipeline->exclude_uri_list or $this->pipeline->exclude_uri_list_contains) ) {
            return parent::should_run();
        }
        return false;
    }

    public function run() : BottleTestResult {
		
        if ( $this->should_run() ) {
			$regex = [];
			// url starts with
			if ( !empty($this->pipeline->exclude_uri_list) ) {
				array_push($regex, '^\/(' . $this->pipeline->exclude_uri_list . ')');
			}
			// url contains
			if ( !empty($this->pipeline->exclude_uri_list_contains) ) {
				array_push($regex, '(' . $this->pipeline->exclude_uri_list_contains . ')');
			}
			if (sizeof($regex) > 0) {
				$regex_string = implode('|', $regex);
				BottleUtils::debug_log( 'regex ' . $regex_string );
				preg_match('/' . $regex_string . '/', $this->pipeline->req->path, $matches, PREG_OFFSET_CAPTURE);

                if ( $matches ) {
                    BottleUtils::debug_log( '=========== skipping bottle (exclude url) ===========> ' . $this->pipeline->req->path );
                    $this->result->result = BOTTLE_RESULT_EXCLUDE;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                    $this->pipeline->skip_the_rest = true;
                    
                } else {
                    $this->result->result = BOTTLE_RESULT_OK;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                }
			}
		}
        
        return $this->result;
    }

}