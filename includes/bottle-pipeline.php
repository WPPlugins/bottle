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
defined( 'BOTTLE_POW_DIFFICULTY' ) or define( 'BOTTLE_POW_DIFFICULTY', 5 ); // legacy puzzle format only: a sha512 hash with '00000----'
// built-in proof-of-work: BOTTLE_POW_PUZZLES small puzzles, each needing a sha256 hash with
// BOTTLE_POW_BITS leading zero bits (8 x 16 bits = about 524k hashes in total, on average)
defined( 'BOTTLE_POW_BITS' ) or define( 'BOTTLE_POW_BITS', 16 );
defined( 'BOTTLE_POW_PUZZLES' ) or define( 'BOTTLE_POW_PUZZLES', 8 );
define( 'BOTTLE_PIPELINE_LOADED', true );
define( 'BOTTLE_PREFIX', 'bottle' );

require 'bottle-session-jwt.php';
require 'bottle-utils.php';
require_once 'bottle-bot.php';

$bottle_settings_path = BottleUtils::get_settings_path();
if (file_exists( $bottle_settings_path . '/bottle_settings.php')) {
	include_once $bottle_settings_path . '/bottle_settings.php';
}

if ( ! defined('BOTTLE_INSTALL')) {
    return false;
}

// tests are defined in BottleUtils::get_all_classes_of_type and dynamically included as needed
require 'tests/test-base.php';

// initialize basic information about the request: ip address, path, bot, etc.
$bottle_request = new BottleRequest();
$bottle_request->init();

if ( 
	/* if this is a public website non-ajax request */
	( ! $bottle_request->is_ajax and ! $bottle_request->is_admin and ! $bottle_request->is_cron )
	or
	/* or an ajax request - such as someone spamming /wp-admin/admin-ajax.php. Requests with a login
	   cookie are included because the cookie can't be verified yet; the pipeline defers until init
	   and excludes verified users there. */
	( $bottle_request->is_ajax and $bottle_request->is_admin )
 ) {
	try {
		new BottlePipeline( $bottle_request );
	} catch (Exception $ex) {
		BottleUtils::debug_log( '!!! error starting bottle !!!' );
	}
} else {
	if ( BottleUtils::debug_enabled() ) {
		BottleUtils::debug_log( '=========== skipping bottle =========> ' . $bottle_request->url . ($bottle_request->is_logged_in ? sprintf(' user: %s', $bottle_request->logged_in_username) : '') );
	}
}

unset($bottle_request);

class BottlePipeline {

	public $prefix = '_bottle';

	public BottleRequest $req;

	public $session_id;
	public BottleSessionJWT $session;

	// throttle when 404s for a given IP exceed a specified threshold within a measurement window (for a specified uri)
	public $notfound_enabled = 					false;
    public $notfound_measurement_window =      	false; //MINUTE_IN_SECONDS;
	public $notfound_per_ip = 					false; //10;
	public $notfound_per_path = 				false; //10;
	public $notfound_ignore_list =				false; // 404s that never count
	public $notfound_instant_enabled =			false;
	public $notfound_instant_list =				false; // one request for these refuses the IP

	// request rate on a per-IP basis
	public $rate_per_ip_enabled =					false;
	public $rate_per_ip_measurement_window = 		false;
	public $rate_per_ip_throttle_request_limit = 	false;

	// throttle limit for bots (based on user agent)
	// verified bot rate based on user agent report + IP address verification
	public $rate_per_bot_enabled = 							false;
	public $rate_per_bot_measurement_window =				false;
	public $rate_per_bot_throttle_request_limit = 			false;
	public $rate_per_bot_verified_throttle_request_limit = 	false;

	// throttle limit window for the overall throttle
	public $overall_enabled =					false;
	public $overall_measurement_window = 		false; //MINUTE_IN_SECONDS * 2;
	public $overall_throttle_request_limit = 	false; //50;
    public $overall_uri_list =                 	false;
	public $overall_force_pow = 				false;
	public $overall_concurrent_limit =			0; // Page matching cap; 0 for no limit
	private $busy =								false; // refused by Page matching cap, for the requests log
	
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
	public $pow_bits = 							false; // hardcoded; not a setting
	public $pow_puzzles = 						false; // hardcoded; not a setting
	public $pow_turnstile_site_key =			false;
	public $pow_turnstile_secret_key = 			false;

	// Exclude
	public $exclude_matching_enabled = 			false;
	public $exclude_uri_list = 					false; // begins with
	public $exclude_uri_list_contains =			false;
	public $exclude_ips_list = 					false;
	public $exclude_infrastructure =			false;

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
	private $skip_session_tests; // session tests use cookies, so use this to track when we want to use the rest of bottle without writing cookies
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
		$this->notfound_per_path =				 	BottleUtils::safe_const('BOTTLE_NOTFOUND_REQUESTS_PER_PATH_COUNT'); //10;
		// the recommended entries the site uses, then its own (BottleDefaults)
		$this->notfound_ignore_list =				BottleDefaults::effective( BottleDefaults::NOTFOUND_IGNORE, BottleUtils::safe_const('BOTTLE_NOTFOUND_IGNORE_DEFAULTS', 1), BottleUtils::safe_const('BOTTLE_NOTFOUND_IGNORE_OFF', ''), BottleUtils::safe_const('BOTTLE_NOTFOUND_IGNORE_LIST', '') );
		$this->notfound_instant_enabled =			BottleUtils::safe_const('BOTTLE_NOTFOUND_INSTANT_ENABLED');
		$this->notfound_instant_list =				BottleDefaults::effective( BottleDefaults::NOTFOUND_INSTANT, BottleUtils::safe_const('BOTTLE_NOTFOUND_INSTANT_DEFAULTS', 1), BottleUtils::safe_const('BOTTLE_NOTFOUND_INSTANT_OFF', ''), BottleUtils::safe_const('BOTTLE_NOTFOUND_INSTANT_LIST', '') );

		$this->rate_per_ip_enabled =				BottleUtils::safe_const('BOTTLE_RATE_PER_IP_ENABLED');
		$this->rate_per_ip_measurement_window = 	BottleUtils::safe_const('BOTTLE_RATE_PER_IP_MEASUREMENT_TIME_SECONDS');
		$this->rate_per_ip_throttle_request_limit = BottleUtils::safe_const('BOTTLE_RATE_PER_IP_REQUESTS_COUNT');

		// throttle limit for bots
		$this->rate_per_bot_enabled = 							BottleUtils::safe_const('BOTTLE_RATE_PER_BOT_ENABLED');
		$this->rate_per_bot_measurement_window = 				BottleUtils::safe_const('BOTTLE_RATE_PER_BOT_MEASUREMENT_TIME_SECONDS');
		$this->rate_per_bot_throttle_request_limit = 			BottleUtils::safe_const('BOTTLE_RATE_PER_BOT_REQUESTS_COUNT');
		$this->rate_per_bot_verified_throttle_request_limit = 	BottleUtils::safe_const('BOTTLE_RATE_PER_BOT_VERIFIED_REQUESTS_COUNT');

		// throttle limit window for the overall throttle
		$this->overall_enabled =					BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_ENABLED');
		$this->overall_measurement_window = 		BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_MEASUREMENT_TIME_SECONDS'); //MINUTE_IN_SECONDS * 2;
		$this->overall_throttle_request_limit = 	BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_REQUESTS_COUNT'); //50;
		$this->overall_uri_list =                 	BottleUtils::safe_const('BOTTLE_OVERALL_MATCHING_URLS', ''); // see BottleUtils::path_list_match
		$this->overall_force_pow = 					BottleUtils::safe_const('BOTTLE_OVERALL_FORCE_POW'); //0
		$this->overall_concurrent_limit =			(int) BottleUtils::safe_const('BOTTLE_OVERALL_CONCURRENT_LIMIT', 0);
		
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
		$this->pow_bits = 							BottleUtils::safe_const('BOTTLE_POW_BITS'); // hardcoded; not a setting
		$this->pow_puzzles = 						BottleUtils::safe_const('BOTTLE_POW_PUZZLES'); // hardcoded; not a setting
		$this->pow_turnstile_site_key =				BottleUtils::safe_const('BOTTLE_POW_TURNSTILE_SITE_KEY');
		$this->pow_turnstile_secret_key =			BottleUtils::safe_const('BOTTLE_POW_TURNSTILE_SECRET_KEY');

		// Exclude
		$this->exclude_matching_enabled = 			BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_ENABLED');
		$this->exclude_uri_list = 					BottleUtils::pattern_list( BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_URLS', ''), true ); // begins with
		$this->exclude_uri_list_contains =			BottleUtils::pattern_list( BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_URLS_CONTAINS', '') );
		$this->exclude_ips_list = 					BottleUtils::safe_const('BOTTLE_EXCLUDE_MATCHING_IPS', ''); // see BottleUtils::ip_list_match
		$this->exclude_infrastructure =				BottleUtils::safe_const('BOTTLE_EXCLUDE_INFRASTRUCTURE');

		// Logging
		$this->logging_enabled = 					BottleUtils::safe_const('BOTTLE_LOGGING_ENABLED');
		$this->logging_requests_enabled = 			BottleUtils::safe_const('BOTTLE_LOGGING_REQUESTS_ENABLED');
		$this->logging_path = 						BottleUtils::safe_const('BOTTLE_LOGGING_PATH');
		$this->logging_keep_days = 					BottleUtils::safe_const('BOTTLE_LOGGING_KEEP_DAYS');
	}

	public function __construct( BottleRequest $request) {

		$this->req = $request;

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

		/* ---- perform tests to check for early exit ---- */

		// exit for localhost
		if ($this->req->ip == '') {
			BottleUtils::debug_log( 'xxxxxxx skipping localhost xxxxxxx' );
			return;
		}

		// look for special cases to skip
		preg_match('/^\/(wp-login.php)/', $this->req->path, $matches, PREG_OFFSET_CAPTURE);
		if ( $matches ) {
			// are we performing postpass action on wp-login.php?
			// we didn't want to blanket exclude wp-login.php due to its frequent attack
			preg_match('/(action=postpass)/', $this->req->query, $query_matches, PREG_OFFSET_CAPTURE);
			if ( $query_matches ) {
				BottleUtils::debug_log( 'xxxxxxx skipping login POSTPASS xxxxxxx' );
				// skip cookies
				// skip pow
				$this->skip_session_tests = true;
				// alternative is to return
			}
		}

		BottleUtils::debug_log( '=========== running bottle ----------> ' . $this->req->path . ' ip: ' . $this->req->ip . ' ua: ' . $this->req->user_agent . ' token: ' . $this->req->agent_token );

		// check built-in exclude conditions
		$exclude_tests = BottleUtils::get_all_classes_of_type('BottleTestExcludeBase');
		$this->run_tests( $exclude_tests );

		/* ---- end early early exit checks ---- */

		// A request that identifies as a bot is treated as logged out, so its login cookie isn't
		// checked: deferring would let any bot that sends a (possibly forged) cookie make WordPress
		// load fully before it's throttled. The exception is WordPress's own requests to this site
		// (they identify as the "WordPress" bot and can carry an admin's cookie), recognised by
		// Bottle's signature header; those are excluded outright by the Loopback exclude test above.
		if ( isset( $_SERVER['HTTP_X_BOTTLE_LOOPBACK'] ) ) {
			BottleUtils::debug_log( 'X-Bottle-Loopback header: ' . ( BottleUtils::is_signed_loopback() ? 'valid' : 'NOT valid' ) . ' ' . $this->req->path );
		}
		if ( $this->req->is_bot and $this->req->is_logged_in and ! BottleUtils::is_signed_loopback() ) {
			BottleUtils::debug_log( 'bot with a login cookie; treating as logged out ' . $this->req->path );
			$this->req->is_logged_in = false;
			$this->req->logged_in_username = '';
		}

		// The request carries a wordpress_logged_in cookie, but this early (before pluggable.php)
		// it cannot be validated, and it's trivially forged. Defer the rest of the pipeline to
		// init, where is_user_logged_in() can verify it. Genuine users are then excluded before
		// any counting (as before); forged cookies get the full pipeline.
		if ( ! $this->skip_the_rest and $this->verified_login_status() === null ) {
			BottleUtils::debug_log( 'deferring pipeline until login cookie can be verified' );
			add_action( 'init', [ $this, 'run_deferred' ], 0 );
			return;
		}

		$this->run_main();
	}

	/**
	 * true: verified logged-in user; false: not logged in; null: a login cookie is present
	 * but can't be verified yet because pluggable.php hasn't loaded.
	 */
	public function verified_login_status() {
		if ( ! $this->req->is_logged_in ) {
			return false;
		}
		if ( ! function_exists( 'is_user_logged_in' ) ) {
			return null;
		}
		return is_user_logged_in();
	}

	/**
	 * runs on init when the pipeline was deferred to verify a login cookie
	 */
	public function run_deferred() {
		if ( is_user_logged_in() ) {
			BottleUtils::debug_log( '=========== skipping bottle (verified logged in) ===========> ' . $this->req->path );
			// the Authenticated exclude test already ran in the constructor and recorded "not
			// excluded" (the cookie couldn't be verified then); correct its result for the requests log
			foreach ( $this->pipeline_exclude_results as $r ) {
				if ( $r->test == 'Authenticated' ) {
					$r->result = BOTTLE_RESULT_EXCLUDE;
					$r->run_status = BOTTLE_RUN_COMPLETE;
				}
			}
			$this->skip_the_rest = true;
		} else {
			BottleUtils::debug_log( '!!! login cookie present but not valid; running bottle ' . $this->req->path );
			$this->req->is_logged_in = false;
			$this->req->logged_in_username = '';
		}
		$this->run_main();
	}

	private function run_main() {

		if ( ! $this->skip_session_tests ) {
			$this->init_session();
		}

		/* ---- perform PoW if enabled ---- */
		if ( 
			! $this->req->is_bot and 			// never offer PoW to bots
			  $this->pow_enabled and 			// make sure PoW setting is enabled
			  $this->pow_session_timeout and 	// ...and timeout is configured
			! $this->skip_session_tests 		// skip PoW when we need to skip session-based tests, such as for wp-login.php postpass action
		) {
			require 'bottle-pow.php';
			preg_match('/^\/(bottle-debug-pow)(.*)/', $this->req->path, $matches, PREG_OFFSET_CAPTURE);
			if ( $matches ) {
				// the challenge page as visitors see it (Turnstile starts on load). A solved challenge
				// doesn't reload this page by itself; its Continue link sends the answer, which is
				// checked here and the result shown on the page (BottlePow::write_page)
				BottleUtils::debug_log('debug screen');
				$pow = new BottlePow( $this );
				$answer = $pow->has_pow_cookie_to_check();
				if ( $answer ) {
					$pow->forget_session_verification();
					$pow->debug_result = $pow->verify_pow( $this->pow_difficulty )
						? 'accepted'
						: 'refused: ' . ( $pow->last_problem !== '' ? $pow->last_problem : 'wrong or expired solution' );
				}
				$this->exit_pipeline_with_pow( $pow, true );
				exit();
			}

			$pow = new BottlePow( $this );
			if ( $pow->verify_pow( $this->pow_difficulty ) ) {
				BottleUtils::debug_log('pipeline pow verified');
				// past proof-of-work, so the page will run: count it against the cap
				$this->enter_matching_cap();
				$this->exit_pipeline_clean();
				return;
			}
		}
		/* ---- end PoW check ---- */

		if ( ! $this->skip_session_tests ) {
			$session_tests = BottleUtils::get_all_classes_of_type('BottleTestSessionBase');
			$this->run_tests( $session_tests );
		}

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

		// nothing refused it, so the page will run: count it against the cap
		$this->enter_matching_cap();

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
			// only a new session needs a start time. It used to be rewritten on every request, which
			// changed the token and forced a new Set-Cookie on every response; the value is only
			// read into an unused $elapsed in the session request-rate test
			$session->set_session_var($this->prefix . '_start_time', time());
		}
		
		$this->session_id = $session_id;
		$this->session = $session;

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

		// don't display the PoW for any request that identifies as a bot.
		// Instead, we'll always return 429 for bots that trigger a throttle, which is probably more helpful to them
		// to adjust their behavior than receiving a PoW page.
		if ( ! $this->req->is_bot and $this->pow_enabled and $this->pow_session_timeout ) {

			if ( $result->result == BOTTLE_RESULT_THROTTLE or $result->result == BOTTLE_RESULT_BLOCK ) {
				$pow = new BottlePow( $this );
				if ( ! $pow->has_pow_cookie_to_check() ) {
					//http_response_code(429); // this caused performance problem
					BottleUtils::log( $this->req->ip, $this->req->user_agent, $this->req->is_bot, $this->req->is_verified_bot, $this->req->is_verifiable_bot, $result->reason, $result->uri, $result->detail );
					$this->exit_pipeline_with_pow( $pow );
					exit();
				} else if ( $pow->verify_pow( $this->pow_difficulty )) {
					// override if the pow is confirmed and let the human pass
					BottleUtils::debug_log(' --->>> bottle humanity permitted <<<--- ' . $this->req->ip . ' ' . $this->session_id . ' ' . $this->req->path);
				} else {
					//http_response_code(429); // this caused performance problem
					BottleUtils::log( $this->req->ip, $this->req->user_agent, $this->req->is_bot, $this->req->is_verified_bot, $this->req->is_verifiable_bot, $result->reason, $result->uri, $result->detail );
					$this->exit_pipeline_with_pow( $pow );
					exit();
				}
			}
		}

		if ( $result->result == BOTTLE_RESULT_THROTTLE ) {
			BottleUtils::log( $this->req->ip, $this->req->user_agent, $this->req->is_bot, $this->req->is_verified_bot, $this->req->is_verifiable_bot, $result->reason, $result->uri, $result->detail );
			$this->exit_pipeline_with_throttle( $result->message );
			exit();
		} else if ( $result->result == BOTTLE_RESULT_BLOCK ) {
			BottleUtils::log( $this->req->ip, $this->req->user_agent, $this->req->is_bot, $this->req->is_verified_bot, $this->req->is_verifiable_bot, $result->reason, $result->uri, $result->detail );
			$this->exit_pipeline_abrupt();
			exit();
		} else {
			// don't persist session
			// continue
		}

		return true;
	}

	///////////////////////////////////////////////
	/////////////// friendly exists ///////////////
	///////////////////////////////////////////////

	public function exit_pipeline_no_persist() {
		$this->finish();
		return; // <------ let all of wordpress load
	}

	// clean exit allows wordpress ordinary processing to continue
	public function exit_pipeline_clean() {
		// the cron exits before session is created
		if ( ! isset($this->session) ) {
			return;
		}
		$this->session->persist_session();
		$this->finish();
		return; // <------ let all of wordpress load
	}

	//////////////////////////////////////////////
	/////////////// aborted exists ///////////////
	//////////////////////////////////////////////

	// aborted exits abort processing and full wordpress load, which 
	// is what saves cpu and allows us to handle higher traffic volume

	// present the PoW page:
	public function exit_pipeline_with_pow( $pow, $debug = false ) {

		// Prevent caching
		$this->nocache_headers();

		$data = $pow->try_to_reset_pow_data();
		$this->session->persist_session();
		$pow->write_page( $debug );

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

		// Prevent caching
		$this->nocache_headers();

		// set the status before any output. On the post-404 (template_redirect) path WordPress has
		// already sent a full "HTTP/1.1 404 Not Found" status line via status_header(), which
		// http_response_code() does not replace, so the throttle page went out as a 404.
		if ( function_exists('status_header') ) {
			status_header(429);
		} else {
			http_response_code(429);
		}

		//echo '<h1>Throttled, please try again in a few minutes</h1>';
		printf( '<h1>%s</h1>',
			esc_html( BottleUtils::safe_const('BOTTLE_STR_THROTTLED', 'Throttled, please try again in a few minutes') )
		);
		if ($message) {
			echo esc_html($message);
		}
		$this->session->persist_session();
		$this->finish();
		exit(); // <------ abort
	}

	/**
	 * Page matching cap: a request for an Overall matching URL that's about to run the page
	 * (it got past the throttle or proof-of-work) is counted while it runs, and refused with the
	 * busy page when the cap is already reached. Requests Bottle excludes (logged-in users, the
	 * exclusion lists) aren't counted, and neither are refusals or the proof-of-work page, which
	 * exit before this. Needs a persistent object cache; see BottleUtils::concurrent_enter().
	 */
	private function enter_matching_cap() {
		if ( ! $this->overall_enabled or $this->overall_concurrent_limit <= 0 or $this->is_excluded() ) {
			return;
		}
		if ( BottleUtils::path_list_match( (string) $this->req->path, $this->overall_uri_list, false ) === '' ) {
			return;
		}
		$counted = BottleUtils::concurrent_enter( $this->prefix . '_overall_running', $this->overall_concurrent_limit );
		if ( $counted === false ) {
			BottleUtils::debug_log( 'busy: ' . $this->overall_concurrent_limit . ' matching pages already running ' . $this->req->path );
			BottleUtils::log( $this->req->ip, $this->req->user_agent, $this->req->is_bot, $this->req->is_verified_bot, $this->req->is_verifiable_bot, BOTTLE_REASON_BUSY, $this->req->path );
			$this->exit_pipeline_busy();
			exit();
		}
		if ( $counted !== '' ) {
			// a shutdown function runs however the request ends: normally, exit(), or a fatal error
			register_shutdown_function( [ 'BottleUtils', 'concurrent_leave' ], $counted );
		}
	}

	// whether an exclude test (or the verified login, see run_deferred) excluded this request
	private function is_excluded() : bool {
		foreach ( $this->pipeline_exclude_results as $r ) {
			if ( $r->result == BOTTLE_RESULT_EXCLUDE ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The busy page for Page matching cap: 503 with Retry-After, which tells crawlers (search
	 * engines included) it's temporary, and a page that reloads itself for people. Sent before
	 * WordPress loads the theme and plugins, so it costs next to nothing.
	 */
	public function exit_pipeline_busy() {
		$this->busy = true;
		$this->nocache_headers();
		if ( function_exists('status_header') ) {
			status_header(503);
		} else {
			http_response_code(503);
		}
		header( 'Retry-After: 30' );
		printf(
			'<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><meta name="viewport" content="width=device-width, initial-scale=1"><meta http-equiv="refresh" content="30"><title>%1$s</title></head><body style="font-family: sans-serif; text-align: center; padding: 3em 1em;"><h1>%1$s</h1><p>%2$s</p></body></html>',
			esc_html( BottleUtils::safe_const('BOTTLE_STR_BUSY', 'This page is busy right now') ),
			esc_html( BottleUtils::safe_const('BOTTLE_STR_BUSY_RETRY', 'Try again in a moment. It reloads by itself in 30 seconds.') )
		);
		// a typed property: isset(), not a plain read, while it may not be set yet (no session tests)
		if ( isset( $this->session ) ) {
			$this->session->persist_session();
		}
		$this->finish();
		exit(); // <------ abort
	}

	// abruptly exit due to block
	public function exit_pipeline_abrupt() {

		// Prevent caching
		$this->nocache_headers();
		
		$this->session->persist_session();
		$this->finish();
		exit(); // <------ abort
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

		if ($this->req->is_bot) {
			BottleUtils::log_bot( $this->req->ip, $this->req->user_agent, $this->req->is_verified_bot, $this->req->is_verifiable_bot, $this->req->path );
		}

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
						case BOTTLE_RESULT_VERIFIED:
							$test_result = 'verified';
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

			// refused by Page matching cap, after every test passed
			if ( $this->busy ) {
				$all_results = [];
				$action = 'busy';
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
						} else if ($this->req->is_verified_bot) {
							$action = 'verified';
						} else if ($this->req->is_bot and $this->req->is_verifiable_bot) {
							$action = 'unverified';
						} else {
							$action = 'pass';
						}
				}
			}

			BottleUtils::write_line_fixed_length($path, implode('|', [$nowstr, BottleUtils::log_field($this->req->ip), $action, BottleUtils::log_field($this->req->path), BottleUtils::log_field($this->req->user_agent), $exclude_str, $session_str, $request_str, $pow_str]), 25); // 25: one full page on the Requests tab
		}

		// idea: track avg load time and if it increases, or exceeds a certain reasonable threshold, throttle

		BottleUtils::debug_log( 'finished ' . number_format(floatval(microtime(true) - $this->start) * 1000, 4) . ' ms ' . BottleUtils::mem_convert(memory_get_usage() - $this->start_memory) );
		
		BottleUtils::debug_log( '--------------------------------------' );
	}

	/** outputs nocache headers so that varnish - if configured - won't mistakenly cache the throttle output **/
	private function nocache_headers() {
		// Prevent caching
		header('Cache-Control: no-cache, no-store, must-revalidate'); // HTTP 1.1
		//header('Pragma: no-cache'); // HTTP 1.0
		header('Expires: 0'); // Proxies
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

		unset($this->session);
		unset($this->req);
	}
}

