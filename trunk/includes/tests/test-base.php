<?php
defined( 'ABSPATH' ) or die( 'Error' );

abstract class BottleTestBase {

    protected $pipeline;
    protected $result;
    public function __construct( &$pipeline ) {
        $this->pipeline = &$pipeline;
        $this->result = new BottleTestResult();
        $this->result->test = $this->get_code();
        $this->result->type = $this->get_type();
    }

    private function record_result( BottleTestResult $result ) {
        $this->result = $result;
    }

    abstract public function get_code() : string;

    abstract public function get_type() : string;

    abstract public function is_enabled() : bool;

    /**
     * instead of returning true, each extended class should return parent::should_run() to determine if the test should be skipped.
     */
    public function should_run() : bool {
        if ($this->pipeline->skip_the_rest) {
            $this->result->result = BOTTLE_RESULT_NOTRUN;
            $this->result->run_status = BOTTLE_RUN_SKIP;
            return false;
        }
        return true;
    }

    abstract public function run() : BottleTestResult;

    abstract public function finish() : BottleTestResult;

}

abstract class BottleTestRequestBase extends BottleTestBase {
    public function get_type() : string { return 'request'; }
    public function finish() : BottleTestResult {
        $this->pipeline->pipeline_request_results[] = $this->result;
        return $this->result;
    }
}

abstract class BottleTestRequestPre404 extends BottleTestRequestBase {

}

abstract class BottleTestRequestPost404 extends BottleTestRequestBase {
    
}

abstract class BottleTestSessionBase extends BottleTestBase {
    public function get_type() : string { return 'session'; }
    public function finish() : BottleTestResult {
        $this->pipeline->pipeline_session_results[] = $this->result;
        return $this->result;
    }
}

abstract class BottleTestExcludeBase extends BottleTestBase {
    public function get_type() : string { return 'exclude'; }
    public function finish() : BottleTestResult {
        $this->pipeline->pipeline_exclude_results[] = $this->result;
        return $this->result;
    }
}