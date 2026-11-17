<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestExcludeAuthenticated extends BottleTestExcludeBase {
    public function get_code() : string {
        return 'Authenticated';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {
        return parent::should_run();
    }

    public function run() : BottleTestResult {

        if ( $this->should_run() ) {
            // only exclude a verified login; an unverifiable (possibly forged) login cookie is
            // handled by the pipeline deferring until init (see BottlePipeline::run_deferred)
            if ( $this->pipeline->verified_login_status() === true ) {

                BottleUtils::debug_log( '=========== skipping bottle (logged in) ===========> ' . $this->pipeline->req->logged_in_username . ' ' . $this->pipeline->req->path );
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