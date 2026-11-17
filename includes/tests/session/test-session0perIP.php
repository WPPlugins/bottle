<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleTestSessionPerIP extends BottleTestSessionBase {
    public function get_code() : string {
        return 'Per IP';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {

		if ( $this->pipeline->session_per_ip_enabled ) {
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

            $obj = BottleUtils::data_get( $this->pipeline->prefix . '_session_ips_' . $this->pipeline->req->ip );
            
            if ($obj and isset($obj['time']) and $obj['time'] + $this->pipeline->session_measurement_window > time()) {
                $ids = (array) $obj['ids'];
                $limit = (int) $this->pipeline->sessions_per_ip;

                // a client that drops the session cookie gets a new session id on every request.
                // once the list is past the limit this IP is throttled either way (count > limit), so
                // stop adding ids: otherwise the record keeps growing and is re-read and rewritten in
                // full on every request for the rest of the window
                if ( count( $ids ) <= $limit and ! in_array( $this->pipeline->session_id, $ids, true ) ) {
                    $ids[] = $this->pipeline->session_id;
                    $obj['ids'] = $ids;
                    BottleUtils::debug_log('adding session ip');
                    BottleUtils::data_set( $this->pipeline->prefix . '_session_ips_' . $this->pipeline->req->ip, $obj, $this->pipeline->session_measurement_window );
                }

                $session_count = count( $ids );
                if ($session_count > $this->pipeline->sessions_per_ip) {
                    BottleUtils::debug_log('session excess url: ' . $this->pipeline->req->path );
                    BottleUtils::debug_log('session excess sessions per IP *************** ' . $this->pipeline->req->ip);

                    $this->result->reason = BOTTLE_REASON_SESSION_IPS;
                    $this->result->result = BOTTLE_RESULT_THROTTLE;
                    $this->result->run_status = BOTTLE_RUN_COMPLETE;
                    $this->pipeline->skip_the_rest = true;

                    $this->result->uri = $this->pipeline->req->path;
                    
                    // todo internationalize
                    // no count: the session list stops growing once it passes the limit, so the
                    // number would always be the limit + 1
                    $this->result->message = 'Session limit exceeded for IP ' . $this->pipeline->req->ip;
                } else {
                    // tracking
                }

            // either $obj wasn't pulled or it's expired, so start/reset measurement
            } else {

                if ( $obj and isset($obj['time']) ) {
                    // reset
                    BottleUtils::debug_log('resetting session ips for ' . $this->pipeline->req->ip);
                } else {
                    // start
                    BottleUtils::debug_log('starting session ips for ' . $this->pipeline->req->ip);
                }
                                
                // tracking
                $obj = [
                    'time' => time(),
                    'ids' => [$this->pipeline->session_id],
                ];
                BottleUtils::data_set( $this->pipeline->prefix . '_session_ips_' . $this->pipeline->req->ip, $obj, $this->pipeline->session_measurement_window );
            }

        }
        
        return $this->result;
    }

}