<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestExcludeInfrastructure extends BottleTestExcludeBase {
    public function get_code() : string {
        return 'Infrastructure';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {
        
        if ( $this->pipeline->exclude_infrastructure ) {
            
            return parent::should_run();
        } else {
            $this->result->result = BOTTLE_RESULT_NOTRUN;
            $this->result->run_status = BOTTLE_RUN_DISABLED;
            return false;
        }
    }

    public function run() : BottleTestResult {

		if ( $this->should_run() ) {

            // does this request identify itself as a bot?
            if ( $this->pipeline->req->is_bot ) {

                BottleUtils::debug_log( 'running exclude infrastructure test' );

                // any bot in the 'service' group (Stripe, Pingdom, UptimeRobot, Sentry Uptime, ...)
                // whose IP is in that service's published list. A service without a list can't be
                // verified, so it's never excluded here
                $exclude = $this->pipeline->req->is_verified_bot
                    && BottleBot::is_service_token( $this->pipeline->req->agent_token );

                if ($exclude) {
                    BottleUtils::debug_log( '=========== skipping bottle (exclude Infrastructure) ===========> ' . $this->pipeline->req->ip . ' ' . $this->pipeline->req->agent_token );
                    $this->result->result = BOTTLE_RESULT_EXCLUDE;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                    $this->pipeline->skip_the_rest = true;
                } else {
                    $this->result->result = BOTTLE_RESULT_OK;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                }
            } else {
                // not ideantified as a bot, so it's a skip
                $this->result->run_status = BOTTLE_RUN_SKIP;
            }

        }
        
        return $this->result;
    }

}