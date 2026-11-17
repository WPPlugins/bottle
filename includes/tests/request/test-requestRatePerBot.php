<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestRequestPerBotRequestRate extends BottleTestRequestPre404 {
    public function get_code() : string {
        return 'Rate Per Bot';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

		if ( $this->pipeline->rate_per_bot_enabled ) {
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

                $this->result->result = BOTTLE_RESULT_OK;

                if ($this->pipeline->req->is_verified_bot) {
                    $this->result->result = BOTTLE_RESULT_VERIFIED;
                }

                $this->result->run_status = BOTTLE_RUN_COMPLETE;

                BottleUtils::debug_log( 'request rate per bot ' . $this->pipeline->req->agent_token );

                // initialize these all to 0 to avoid warnings
                $rate = 0;
                $excess_rate = 0;
                $time = 0;
                $remaining = 0;
                $elapsed = 0;

                // the count and the time its window started, fetched together in one cache round trip
                $key = $this->pipeline->prefix . '_bot_rate_' . $this->pipeline->req->agent_token;
                [ $count, $start ] = BottleUtils::data_get_multiple( [ $key, $key . '_measurement' ] );

                $remaining = (intval($start) + $this->pipeline->rate_per_bot_measurement_window) - time();

                // reset when remaining goes negative
                if ($count and $remaining > 0) {

                    $count = intval($count) + 1;				
                    BottleUtils::count_increment( $this->pipeline->prefix . '_bot_rate_' . $this->pipeline->req->agent_token, $count, $this->pipeline->rate_per_bot_measurement_window );

                    // perform rate measurement calculation                
                    $elapsed = time() - $time;
                    
                    $rate = 0;
                    $measurement_time = $this->pipeline->rate_per_bot_measurement_window - $remaining;
                    if ($measurement_time > 0) { // fix division by 0
                        $rate = round( ($count / ($this->pipeline->rate_per_bot_measurement_window - $remaining)), 3);
                    }

                    // standard rate for non-verified bots
                    $excess_rate = $this->pipeline->rate_per_bot_throttle_request_limit;
                    
                    // boost the rate for a verified bot
                    if ($this->pipeline->req->is_verified_bot) {
                        $excess_rate = $this->pipeline->rate_per_bot_verified_throttle_request_limit;
                        BottleUtils::debug_log( '^^^^^ boosting rate for verified bot ^^^^^' );
                    }

                    // provide a small buffer before calculating the rate
                    if ($count > 5 and $rate > $excess_rate) {

                        BottleUtils::debug_log( 'throttling bot requests ' . $count . ' rate: ' . $rate . ' session: ' . $this->pipeline->session_id . ' request: ' . $this->pipeline->req->path . ' bot: ' . $this->pipeline->req->agent_token );

                        $this->result->reason = BOTTLE_REASON_HTTP_BOT_RATE;
                        $this->result->result = BOTTLE_RESULT_THROTTLE;
                        $this->result->run_status = BOTTLE_RUN_COMPLETE;
                        $this->pipeline->skip_the_rest = true;

                        $this->result->uri = $this->pipeline->req->path;

                    } else {
                        BottleUtils::debug_log( 'measuring bot ' . $this->pipeline->req->agent_token . ' requests ' . $count . ' rate ' . $rate . ' / ' . $excess_rate . ' over ' . $measurement_time . ' with ' . $remaining . ' remaining' );
                    }
        
                } else {
                    // start
                    $count = 1;
                    BottleUtils::count_reset( $this->pipeline->prefix . '_bot_rate_' . $this->pipeline->req->agent_token, $count, $this->pipeline->rate_per_bot_measurement_window );
                    BottleUtils::time_set( $this->pipeline->prefix . '_bot_rate_' . $this->pipeline->req->agent_token . '_measurement', time(), $this->pipeline->rate_per_bot_measurement_window );
                }
            } else {
                // not ideantified as a bot, so it's a skip
                $this->result->run_status = BOTTLE_RUN_SKIP;
            }

        }
        
        return $this->result;
    }

}