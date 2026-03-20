<?php
/**
 * Plugin Name: Bottle
 * 
 * ██████╗  ██████╗ ████████╗████████╗██╗     ███████╗
 * ██╔══██╗██╔═══██╗╚══██╔══╝╚══██╔══╝██║     ██╔════╝
 * ██████╔╝██║   ██║   ██║      ██║   ██║     █████╗  
 * ██╔══██╗██║   ██║   ██║      ██║   ██║     ██╔══╝  
 * ██████╔╝╚██████╔╝   ██║      ██║   ███████╗███████╗
 * ╚═════╝  ╚═════╝    ╚═╝      ╚═╝   ╚══════╝╚══════╝
 */
defined( 'ABSPATH' ) or die( 'Error' );
defined( 'BOTTLE_POW_DIFFICULTY' ) or define( 'BOTTLE_POW_DIFFICULTY', 5 ); // look for a hash with '00000----'

require 'bottle-session-jwt.php';
require 'bottle-utils.php';

if (file_exists(BottleUtils::get_settings_path() . '/bottle_settings.php')) {
	include_once BottleUtils::get_settings_path() . '/bottle_settings.php';
}

if ( ! defined('BOTTLE_INSTALL')) {
    return false;
}

require 'bottle-pow.php';

require 'tests/test-base.php';

//require 'tests/exclude/test-exclude0Localhost.php';
require 'tests/exclude/test-exclude1IP.php';
require 'tests/exclude/test-exclude2URL.php';
require 'tests/exclude/test-excludeAuthenticated.php';

require 'tests/session/test-session0perIP.php';
require 'tests/session/test-session1requestRate.php';
require 'tests/session/test-session2overall.php';

require 'tests/request/test-static404.php';
require 'tests/request/test-requestRatePerIP.php';

$bottle_is_user = BottleUtils::is_logged_in();
if( 
	/* if this is a public website non-ajax request */
	( ! wp_doing_ajax() and ! is_admin() and ! wp_doing_cron() )
	or
	/* or a non-authenticated ajax request - such as someone spamming /wp-admin/admin-ajax.php */
	( wp_doing_ajax() and is_admin() and ! $bottle_is_user )
 ) {
	try {
		new BottlePipeline();
	} catch (Exception $ex) {
		BottleUtils::debug_log( '!!! error starting bottle !!!' );
	}
} else {
	if ( ! defined('BOTTLE_DEBUG_LOGGING_ENABLED') or BOTTLE_DEBUG_LOGGING_ENABLED ) {
		$bottle_skip_url = array_key_exists('REQUEST_URI', $_SERVER) ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) : '';
		BottleUtils::debug_log( '=========== skipping bottle =========> ' . $bottle_skip_url . ($bottle_is_user ? sprintf(' user: %s', $bottle_is_user) : '') );
	}
}

class BottlePipeline {

	public $prefix = '_bottle';

	public $ip;
	public $req_url;
	public $req_path;
	public $session_id;
	public $session;

	// throttle when 404s for a given IP exceed a specified threshold within a measurement window (for a specified uri)
	public $notfound_enabled = 					false;
    public $notfound_measurement_window =      	false; //MINUTE_IN_SECONDS;
	public $notfound_per_ip = 					false; //10;
    public $notfound_uri_list =                	false; //'.gif|.jpg|.png|.css|.php';

	// request rate on a per-IP basis
	public $rate_per_ip_enabled =				false;
	public $rate_per_ip_measurement_window = 	false;
	public $rate_per_ip_throttle_request_limit = false;

	// throttle limit window for the overall throttle
	public $overall_enabled =					false;
	public $overall_measurement_window = 		false; //MINUTE_IN_SECONDS * 2;
	public $overall_throttle_request_limit = 	false; //50;
    public $overall_uri_list =                 	false;
	
	// throttle when number of requests exceeds session per IP count within a specified timeframe
	public $session_per_ip_enabled = 			false;
	public $session_measurement_window =		false; //MINUTE_IN_SECONDS * 3; // 2 minutes
    public $sessions_per_ip =					false; //5;

	// throttle when request rate for a given session exceeds specified thresholds (for logged out and logged in users)
	public $excess_rate_enabled = 				false;
	public $excess_measurement_window = 		false; //MINUTE_IN_SECONDS * 5; // 10 minutes
	public $excess_rate_public = 				false; //0.125;
	public $excess_rate_user = 					false; //1.5;

	// proof-of-work "human" bypass
	public $pow_enabled = 						false;
	public $pow_session_timeout =				false;
	public $pow_data_timeout =					false;
	public $pow_data_length = 					false;
	public $pow_difficulty = 					false; // hardcoded; not a setting

	// Exclude
	public $exclude_matching_enabled = 			false;
	public $exclude_uri_list = 					false; // begins with
	public $exclude_uri_list_contains =			false;
	public $exclude_ips_list = 					false;

	// Logging
	public $logging_enabled = 					false;
	public $logging_requests_enabled =			false;
	public $logging_path = 						false;
	public $logging_keep_days = 				false;

	// Track time elapsed and memory
	private $start;
	private $start_memory;

	// Track the pipeline process
	public $skip_the_rest;
	private $is_finished;

	public $pipeline_exclude_results;
	public $pipeline_pow_results;
	public $pipeline_session_results;
	public $pipeline_request_results;

	/**
	 * Initialize the settings for bottle
	 */
	private function init_consts() {
		// throttle when 404s for a given IP exceed a specified threshold within a measurement window (for a specified uri)
		$this->notfound_enabled = 					BottleUtils::safe_const('BOTTLE_NOTFOUND_ENABLED');
		$this->notfound_measurement_window =    	BottleUtils::safe_const('BOTTLE_NOTFOUND_MEASUREMENT_TIME_SECONDS'); //MINUTE_IN_SECONDS;
		$this->notfound_per_ip = 					BottleUtils::safe_const('BOTTLE_NOTFOUND_REQUESTS_PER_IP_COUNT'); //10;
		$this->notfound_uri_list =              	BottleUtils::safe_const('BOTTLE_NOTFOUND_URI_LIST'); //'.gif|.jpg|.png|.css|.php';

		$this->rate_per_ip_enabled =				BottleUtils::safe_const('BOTTLE_RATE_PER_IP_ENABLED');
		$this->rate_per_ip_measurement_window = 	BottleUtils::safe_const('BOTTLE_RATE_PER_IP_MEASUREMENT_TIME_SECONDS');
		$this->rate_per_ip_throttle_request_limit = BottleUtils::safe_const('BOTTLE_RATE_PER_IP_REQUESTS_COUNT');

		// throttle limit window for the overall throttle
		$this->overall_enabled =					BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_ENABLED');
		$this->overall_measurement_window = 		BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_MEASUREMENT_TIME_SECONDS'); //MINUTE_IN_SECONDS * 2;
		$this->overall_throttle_request_limit = 	BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_REQUESTS_COUNT'); //50;
		$this->overall_uri_list =                 	BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_URLS');
		
		// throttle when number of requests exceeds session per IP count within a specified timeframe
		$this->session_per_ip_enabled = 			BottleUtils::safe_const('BOTTLE_SESSION_PER_IP_ENABLED');
		$this->session_measurement_window =			BottleUtils::safe_const('BOTTLE_SESSION_PER_IP_MEASUREMENT_TIME_SECONDS'); //MINUTE_IN_SECONDS * 3; // 2 minutes
		$this->sessions_per_ip =					BottleUtils::safe_const('BOTTLE_SESSION_PER_IP_COUNT'); //5;

		// throttle when request rate for a given session exceeds specified thresholds (for logged out and logged in users)
		$this->excess_rate_enabled = 				BottleUtils::safe_const('BOTTLE_RATE_PER_SESSION_ENABLED');
		$this->excess_measurement_window = 			BottleUtils::safe_const('BOTTLE_RATE_PER_SESSION_MEASUREMENT_TIME_SECONDS'); //MINUTE_IN_SECONDS * 5; // 10 minutes
		$this->excess_rate_public = 				BottleUtils::safe_const('BOTTLE_RATE_PER_SESSION_PUBLIC'); //0.125;
		$this->excess_rate_user = 					BottleUtils::safe_const('BOTTLE_RATE_PER_SESSION_USER'); //1.5;

		// proof-of-work "human" bypass
		$this->pow_enabled = 						BottleUtils::safe_const('BOTTLE_POW_ENABLED');
		$this->pow_session_timeout =				BottleUtils::safe_const('BOTTLE_POW_SESSION_TIMEOUT');
		$this->pow_data_timeout =					BottleUtils::safe_const('BOTTLE_POW_DATA_TIMEOUT');
		$this->pow_data_length = 					BottleUtils::safe_const('BOTTLE_POW_DATA_LENGTH');
		$this->pow_difficulty = 					BottleUtils::safe_const('BOTTLE_POW_DIFFICULTY'); // hardcoded; not a setting

		// Exclude
		$this->exclude_matching_enabled = 			BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_ENABLED');
		$this->exclude_uri_list = 					BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_URLS'); // begins with
		$this->exclude_uri_list_contains =			BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_URLS_CONTAINS');
		$this->exclude_ips_list = 					BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_IPS');

		// Logging
		$this->logging_enabled = 					BottleUtils::safe_const('BOTTLE_LOGGING_ENABLED');
		$this->logging_requests_enabled = 			BottleUtils::safe_const('BOTTLE_LOGGING_REQUESTS_ENABLED');
		$this->logging_path = 						BottleUtils::safe_const('BOTTLE_LOGGING_PATH');
		$this->logging_keep_days = 					BottleUtils::safe_const('BOTTLE_LOGGING_KEEP_DAYS');
	}

	public function __construct() {

		// used to determine if we need to exit the pipeline. Some plugins might block template_redirect
		// from happening, so this is a backstop in the destructor.
		$this->is_finished = false;

		$this->skip_the_rest = false;

		// safely initialize constants
		$this->init_consts();

		// logs the results of all pipeline tests that run
		$this->pipeline_exclude_results = [];
		$this->pipeline_pow_results		= [];
		$this->pipeline_session_results = [];
		$this->pipeline_request_results = [];

		$this->start = microtime(true);
		$this->start_memory = memory_get_usage();

		$this->ip = BottleUtils::get_the_user_ip();
		if ($this->ip == '') {
			return; // exit for localhost
		}

		$this->req_url = home_url(array_key_exists('REQUEST_URI', $_SERVER) ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) : '');

		$this->req_path = wp_parse_url( $this->req_url, PHP_URL_PATH );

		BottleUtils::debug_log( '=========== running bottle ----------> ' . $this->req_path . ' ip: ' . $this->ip );

		/* ---- perform tests to check for early exit ---- */

		$exclude_tests = BottleUtils::get_all_classes_of_type('BottleTestExcludeBase');
		$this->run_tests( $exclude_tests );

		/* ---- end early early exit checks ---- */

		$this->init_session();

		/* ---- perform PoW if enabled ---- */
		if ( $this->pow_enabled and $this->pow_session_timeout ) {
			preg_match('/^\/(bottle-debug-pow)(.*)/', $this->req_path, $matches, PREG_OFFSET_CAPTURE);
			if ( $matches ) {
				BottleUtils::debug_log('debug screen');
				$pow = new BottlePow( $this );
				$pow->verify_pow( $this->session_id, $this->ip, $this->pow_difficulty );
				$this->exit_pipeline_with_pow( $pow, false );
				exit();
			}

			$pow = new BottlePow( $this );
			if ( $pow->verify_pow( $this->session_id, $this->ip, $this->pow_difficulty ) ) {
				BottleUtils::debug_log('pipeline pow verified');
				$this->exit_pipeline_clean();
				return;
			}
		}
		/* ---- end PoW check ---- */

		$session_tests = BottleUtils::get_all_classes_of_type('BottleTestSessionBase');
		$this->run_tests( $session_tests );

		$request_tests = BottleUtils::get_all_classes_of_type('BottleTestRequestPre404');
		$this->run_tests( $request_tests );

		foreach ($this->pipeline_exclude_results as $r) {
			$this->process_result($r);
		}
		foreach ($this->pipeline_session_results as $r) {
			$this->process_result($r);
		}
		foreach ($this->pipeline_request_results as $r) {
			$this->process_result($r);
		}

		add_action('template_redirect', [$this, 'do_http_test']);

	}

    public function do_http_test() {

		$request_tests = BottleUtils::get_all_classes_of_type('BottleTestRequestPost404');

		$this->run_tests( $request_tests );

		foreach ($this->pipeline_request_results as $r) {
			$this->process_result($r);
		}

		// needs to end and send cookie as early as possible and not wait
		// for the destructor; WordPress will start sending output, which
		// prevents us from pushing the cookie in the headers.
		$this->exit_pipeline_clean();
		return;

    }

	private function init_session() {
	
		$session = new BottleSessionJWT();

		if ( $session->instantiate_existing_session() ) {
			$session_id = $session->get_session_var('session_id');
			BottleUtils::debug_log(' -> existing session id: ' . $session_id);
		} else {
			$session_id = $session->create_new_session();
			BottleUtils::debug_log(' * new session id: ' . $session_id);
		}
		
		$this->session_id = $session_id;
		$this->session = $session;
		$this->session->set_session_var("{$this->prefix}_start_time", time());

		return;
	}

	private function run_tests( $test_arr ) {
		foreach ($test_arr as $test) {
			$obj = new $test( $this );
			if ($obj->is_enabled() and $obj->should_run()) {
				$obj->run();
			}
			$r = $obj->finish();
		}
	}

	private function process_result( BottleTestResult $result ) {

		if ( $this->pow_enabled and $this->pow_session_timeout ) {

			if ( $result->result == BOTTLE_RESULT_THROTTLE or $result->result == BOTTLE_RESULT_BLOCK ) {
				$pow = new BottlePow( $this );
				if ( ! $pow->has_pow_cookie_to_check() ) {
					//http_response_code(429); // this caused performance problem
					BottleUtils::log( $this->ip, $result->reason, $result->uri );
					$this->exit_pipeline_with_pow( $pow );
					exit();
				} else if ( $pow->verify_pow( $this->session_id, $this->ip, $this->pow_difficulty )) {
					// override if the pow is confirmed and let the human pass
					BottleUtils::debug_log(' --->>> bottle humanity permitted <<<--- ' . $this->ip . ' ' . $this->session_id . ' ' . $this->req_path);
				} else {
					//http_response_code(429); // this caused performance problem
					BottleUtils::log( $this->ip, $result->reason, $result->uri );
					$this->exit_pipeline_with_pow( $pow );
					exit();
				}
			}
		}

		if ( $result->result == BOTTLE_RESULT_THROTTLE ) {
			BottleUtils::log( $this->ip, $result->reason, $result->uri );
			$this->exit_pipeline_with_throttle( $result->message );
			exit();
		} else if ( $result->result == BOTTLE_RESULT_BLOCK ) {
			BottleUtils::log( $this->ip, $result->reason, $result->uri );
			$this->exit_pipeline_abrupt();
			exit();
		} else {
			// don't persist session
			// continue
		}

		return true;
	}

	public function exit_pipeline_no_persist() {
		$this->finish();
	}

	// clean exit allows wordpress ordinary processing to continue
	public function exit_pipeline_clean() {
		// the cron exits before session is created
		if ( ! $this->session ) {
			return;
		}
		$this->session->persist_session();
		$this->finish();
	}

	// other exits abort processing and full wordpress load, which is what saves cpu and allows us to handle higher traffic volume

	// present the PoW page:
	public function exit_pipeline_with_pow( $pow, $auto = true ) {
		$data = $pow->try_to_reset_pow_data();
		$this->session->persist_session();
		$pow->write_page( $this->session_id, $this->req_url, $auto );

		/**
		 * note that record_pow with throttle:true will display the overall action in the requests log as "Throttle".
		 * This is because when PoW is enabled, it never truly performs request blocking. So while the 404 test
		 * might trigger a block at the test level. when PoW is enabled, it will act as a throttle by presenting
		 * the PoW.
		 */
		$this->record_pow( 'Requested', true ); // throttle:true
		
		$this->finish();
		exit(); // <------ abort
	}

	// display a throttle and 429
	public function exit_pipeline_with_throttle( $message ) {

		//echo '<h1>Throttled, please try again in a few minutes</h1>';
		printf( '<h1>%s</h1>',
			esc_html( BottleUtils::safe_const('BOTTLE_STR_THROTTLED', 'Throttled, please try again in a few minutes') )
		);
		if ($message) {
			echo esc_html($message);
		}
		$this->session->persist_session();
		http_response_code(429);
		$this->finish();
		exit(); // <------ abort
	}

	// abruptly exit due to block
	public function exit_pipeline_abrupt() {
		$this->session->persist_session();
		$this->finish();
		exit(); // <------ abort
	}

	public function exit_pipeline_with_skip() {
		$this->finish();
		return; // <------ let all of big, bad wordpress load, baby!
	}

	/**
	 * helper function because pow doesn't fit neatly into tests at the moment
	 */
	public function record_pow( $test, $throttle = true ) {
		$result = new BottleTestResult();
		$result->test = $test;
		$result->type = 'pow';
		$result->result = ($throttle) ? BOTTLE_RESULT_THROTTLE : BOTTLE_RESULT_OK;
        $result->run_status = BOTTLE_RUN_COMPLETE;
		if ( ! $throttle ) {
			$this->skip_the_rest = true;
			$result->pow_solved = true;
		}
		$this->pipeline_pow_results[] = $result;
	}

	private function finish() {
		$this->is_finished = true;

		if ($this->logging_requests_enabled) {

			$path = BottleUtils::get_request_tracking_log_file_path();
			$now = new DateTime('now');
			$nowstr = $now->format('Y-m-d H:i:s');
			$stepstr = '';
			$action = 'pass';

			$all_results = array_merge(
				$this->pipeline_exclude_results, 
				$this->pipeline_pow_results,
				$this->pipeline_session_results, 
				$this->pipeline_request_results
			);
			
			$exclude_str = '';
			$session_str = '';
			$request_str = '';
			$pow_str = '';

			// first, process all results to build strings showing each test performed
			foreach ($all_results as $r) {

				$test_result = '';
				switch ($r->run_status) {
					case BOTTLE_RUN_DISABLED:
						$test_result = 'disabled';
						break;
					case BOTTLE_RUN_SKIP:
						$test_result = 'skipped';
						break;

				}
				if (!$test_result) {
					switch ($r->result) {
						case BOTTLE_RESULT_BLOCK:
							$test_result = 'block';
							break;
						case BOTTLE_RESULT_THROTTLE:
							$test_result = 'throttle';
							break;
						case BOTTLE_RESULT_EXCLUDE:
							$test_result = 'exclude';
							break;
						default:
							$test_result = 'pass';
					}
				}

				$str = $r->test . ':' . $test_result . ';';
				switch ($r->type) {
					case 'exclude':
						$exclude_str .= $str;
						break;
					case 'session':
						$session_str .= $str;
						break;
					case 'request':
						$request_str .= $str;
						break;
					case 'pow':
						$pow_str .= $str;
						break;
				}
			}

			// next, determine the overall reseult by doing this again
			// note that we do this again because we use a break 2 here
			// to break out of the foreach loop when we identify a throttle.
			foreach ($all_results as $r) {

				switch ($r->result) {
					case BOTTLE_RESULT_BLOCK:
						$action = 'block';
						break 2; // break out of the foreach
					case BOTTLE_RESULT_THROTTLE:
						$action = 'throttle';
						break 2; // break out of the foreach
					case BOTTLE_RESULT_EXCLUDE:
						$action = 'exclude';
						break 2; // break out of the foreach
					default:
						if ($r->pow_solved) {
							$action = 'pow_solved';
						} else {
							$action = 'pass';
						}
				}
			}

			BottleUtils::write_line_fixed_length($path, implode('|', [$nowstr, $this->ip, $action, $this->req_path, $exclude_str, $session_str, $request_str, $pow_str]), 10);
		}
		BottleUtils::debug_log( 'finished ' . floor(floatval(microtime(true) - $this->start) * 1000) . ' ms ' . BottleUtils::mem_convert(memory_get_usage() - $this->start_memory) );
		
		BottleUtils::debug_log( '--------------------------------------' );
	}

	public function __destruct() {
		// backstop to make sure pipeline ends once and for all
		if ( ! $this->is_finished ) {
			
			if ( ! headers_sent() ) {
				$this->exit_pipeline_clean();
			
			// if other plugins modify output, we can't persist our session
			} else {
				$this->exit_pipeline_no_persist();
			}
		}
	}
}

