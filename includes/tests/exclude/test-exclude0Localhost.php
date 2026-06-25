<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestExcludeLocalhost extends BottleTestExcludeBase {
    public function get_code() : string {
        return 'Localhost';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {
        return parent::should_run();
    }

    public function run() : BottleTestResult {

		if ($this->pipeline->req->ip == 'default' or $this->pipeline->req->ip == '127.0.0.1') {
            $this->result->result = BOTTLE_RESULT_EXCLUDE;
            $this->result->run_status = BOTTLE_RUN_COMPLETE;
            $this->pipeline->skip_the_rest = true;
		} else {
            $this->result->result = BOTTLE_RESULT_OK;
            $this->result->run_status = BOTTLE_RUN_COMPLETE;
        }
        
        return $this->result;
    }

}