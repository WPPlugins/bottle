<?php
defined( 'ABSPATH' ) or die( 'Error' );

/**
 * Excludes WordPress's own requests to this site (cron, Site Health, the plugin/theme editor's
 * check after a save, REST loopbacks). They are recognised by the X-Bottle-Loopback header,
 * which Bottle adds to outgoing self-requests and signs with an HMAC of the site's secret keys
 * (see BottleUtils::is_signed_loopback), so a client can't claim it by setting the header itself.
 * Runs first so these requests are never counted or throttled.
 */
class BottleTestExcludeLoopback extends BottleTestExcludeBase {
    public function get_code() : string {
        return 'Loopback';
    }

    public function is_enabled() : bool {
        return true;
    }

    public function should_run() : bool {
        return parent::should_run();
    }

    public function run() : BottleTestResult {

        if ( $this->should_run() ) {
            if ( BottleUtils::is_signed_loopback() ) {
                BottleUtils::debug_log( '=========== skipping bottle (signed loopback) ===========> ' . $this->pipeline->req->path );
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
