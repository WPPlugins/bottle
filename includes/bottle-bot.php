<?php
defined( 'ABSPATH' ) or die( 'Error' );

class BottleBot {

    // Note: bot list name and UA token are separate and mapped together with intermediary data structure,
    // since one UA token can map to multiple lists of IPs.

    // key is bot list name, value is url and list type
    private static $bot_verification_lists = [
        // bots
        'apple'                         =>  [
                                            'url'   => 'https://search.developer.apple.com/applebot.json',
                                            'type'  => 'json'
                                        ],
        'meta'                          =>  [
                                            'url'   => 'https://www.facebook.com/peering/geofeed',
                                            'type'  => 'csv'
                                        ],

        // https://developers.google.com/crawling/docs/crawlers-fetchers/google-user-triggered-fetchers
        'google-common'                 =>  [
                                            'url'   => 'https://developers.google.com/static/crawling/ipranges/common-crawlers.json',
                                            'type'  => 'json'
                                        ],
        'google-special'                =>  [
                                            'url'   => 'https://developers.google.com/static/crawling/ipranges/special-crawlers.json',
                                            'type'  => 'json'
                                        ],
        'google-user-triggered'         =>  [
                                            'url'   => 'https://developers.google.com/static/crawling/ipranges/user-triggered-fetchers.json',
                                            'type'  => 'json'
                                        ],
        'google-user-triggered-google'  =>  [
                                            'url'   => 'https://developers.google.com/static/crawling/ipranges/user-triggered-fetchers-google.json',
                                            'type'  => 'json'
                                        ],
        'google-user-triggered-agents'  =>  [
                                            'url'   => 'https://developers.google.com/static/crawling/ipranges/user-triggered-agents.json',
                                            'type'  => 'json'
                                        ],
        'bing'                          =>  [
                                            'url'   => 'https://www.bing.com/toolbox/bingbot.json',
                                            'type'  => 'json'
                                        ],
        'ccbot'                         =>  [
                                            'url'   => 'https://index.commoncrawl.org/ccbot.json',
                                            'type'  => 'json'
                                        ],
        'ahrefs-bot'                    =>  [
                                            'url'   => 'https://api.ahrefs.com/v3/public/crawler-ip-ranges',
                                            'type'  => 'json'
                                        ],

        'duckduckgo'                    =>  [
                                            'url'   => 'https://duckduckgo.com/duckduckbot.json',
                                            'type'  => 'json'
                                        ],
        'duckassistbot'                 =>  [
                                            'url'   => 'https://duckduckgo.com/duckassistbot.json',
                                            'type'  => 'json'
                                        ],

        // ai bots
        'oai-gptbot'                    =>  [
                                            'url'   => 'https://openai.com/gptbot.json',
                                            'type'  => 'json'
                                        ],
        'oai-chatgpt-user'              =>  [
                                            'url'   => 'https://openai.com/chatgpt-user.json',
                                            'type'  => 'json'
                                        ],
        'oai-searchbot'                 =>  [
                                            'url'   => 'https://openai.com/searchbot.json',
                                            'type'  => 'json'
                                        ],

        'seranking'                     =>  [
                                            'url'   => 'https://api.seranking.com/backlinks-bot-ips',
                                            'type'  => 'json-data'
                                        ],
        // monitoring
        'pingdom'                       =>  [
                                            'url'   => 'https://my.pingdom.com/probes/ipv4',
                                            'type'  => 'text'
                                        ],

        // infrastructure
        'stripe'                        =>  [
                                            'url'   => 'https://stripe.com/files/ips/ips_webhooks.txt',
                                            'type'  => 'text'
                                        ],

        // testing only
        'nark'                          =>  [],
    ];

    // key is bot token, value is array of lists to check
    private static $bots_to_list_map = [
        // infrastructure
        'stripe'                        => ['stripe'],

        // monitoring
        'pingdom'                       => ['pingdom'],

        // bots
        'applebot'                      => ['apple'],
        'ahrefsbot'                     => ['ahrefs-bot'],
        'ahrefssiteaudit'               => ['ahrefs-bot'],
        'bingbot'                       => ['bing'],
        'ccbot'                         => ['ccbot'],

        'duckduckgo'                    => ['duckduckgo'],
        'duckassistbot'                 => ['duckassistbot'],

        // google - common
        'googlebot'                     => ['google-common'],
        'storebot-googlebot'            => ['google-common'],
        'google-inspectiontool'         => ['google-common'],
        'googleother'                   => ['google-common'],
        'google-cloudvertexbot'         => ['google-common'],
        'google-extended'               => ['google-common'],
        
        // google - special
        'apis-google'                   => ['google-special'],
        'adsbot-google'                 => ['google-special'],
        'mediapartners-google'          => ['google-special'],
        'google-safety'                 => ['google-special'],

        // google - user-triggered
        'google-cws'                    => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'feedfetcher-google'            => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'google-agent'                  => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'googlemessages'                => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'googleproducer'                => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'google-site-verification'      => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'google-speakr'                 => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],

        // google catchall
        'google-'                       => ['google-common', 'google-special', 'google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        
        'facebookexternal'              => ['meta'],
        'meta-external'                 => ['meta'],
        'meta-webindexer'               => ['meta'],

        // ai bots
        'gptbot'                        => ['oai-gptbot'],
        'chatgpt-user'                  => ['oai-chatgpt-user'],
        'oai-searchbot'                 => ['oai-searchbot'],

        'seranking'                     => ['seranking'],
        
        // testing only
        'nark'                          => ['nark'],
    ];

    // key is token, value is friendly name of bot for display purposes
    private static $bots_list = [

        // crawler and ai bots
        'affsignalcrawler'              => 'AffsignalCrawler',                  // https://affsignal.com/bot
        'ahrefsbot'                     => 'Ahrefs Bot',                        // https://ahrefs.com/robot
        'ahrefssiteaudit'               => 'Ahrefs Site Audit',
        'amazonbot'                     => 'Amazon Bot',
        'amzn-searchbot'                => 'Amazon Search Bot',
        'amzn-user'                     => 'Amazon User Bot',
        
        'applebot'                      => 'Apple Bot',
        'facebot twitterbot'            => 'Apple iMessenger',                  // https://medium.com/design-bootcamp/apples-imessage-preview-feature-camouflages-as-facebook-and-twitter-crawl-bots-df4f87ffc645

        'archive.org'                   => 'Archive.org Bot',
        'baiduspider'                   => 'Baidu Spider',
        'barkrowler'                    => 'Barkrowler',
        'bingbot'                       => 'Bing',
        'bitlybot'                      => 'bitly Bot',
        'bytedance'                     => 'Bytedance',
        'bytespider'                    => 'Bytedance',
        'ccbot'                         => 'Common Crawl Bot',
        'coccocbot-web'                 => 'Cốc Cốc Robot',                     // https://coccoc.com/search/console/en/handle-overload-of-website-due-to-coc-coc-robot
        'censysinspect'                 => 'Censys Inspect',                    // https://docs.censys.com/docs/opt-out-of-data-collection

        // open ai chatgpt
        'gptbot'                        => 'OpenAI ChatGPT Bot',
        'chatgpt-user'                  => 'OpenAI ChatGPT User',
        'oai-searchbot'                 => 'OpenAI SearchBot',

        // claude
        'claude-user'                   => 'Claude User',
        'claude-searchbot'              => 'Claude SearchBot',
        'claudebot'                     => 'ClaudeBot',                         // https://platform.claude.com/docs/en/api/ip-addresses

        'cms-checker'                   => 'CMS Checker',
        'cortex-xpanse'                 => 'Cortex Xpanse',
        'dataforseo-bot'                => 'DataForSEO Link Bot',               // https://dataforseo.com/dataforseo-bot
        'dotbot'                        => 'DotBot',
        'dnbcrawler-analytics'          => 'DNB Crawler',                       // https://www.dnb.com/dnb-crawler.html
        'duckduckgo'                    => 'DuckDuckGo',
        'duckassistbot'                 => 'DuckAssistBot',                     // https://duckduckgo.com/duckduckgo-help-pages/results/duckassistbot
        'ecoresearchcrawler'            => 'ECOresearch Crawler',               // https://ecoresearch.net/
        'facebookexternal'              => 'Facebook External',
        'genomecrawler'                 => 'Nokia Deepfield Genome Crawler',

        // google - common
        'googlebot'                     => 'Googlebot',
        'storebot-google'               => 'Google StoreBot',
        'google-inspectiontool'         => 'Googlebot Inspection Tool',
        'googleother'                   => 'Googlebot Other',
        'google-cloudvertexbot'         => 'Google Cloud Vertext Bot',
        'google-extended'               => 'Google Extended',

        // google - special case
        'apis-google'                   => 'Google APIs',
        'adsbot-google'                 => 'Google AdsBot',
        'mediapartners-google'          => 'Google Mediapartners',
        'google-safety'                 => 'Google Safety',

        // google - user
        'google-cws'                    => 'Google Chrome Web Store',
        'feedfetcher-google'            => 'Google Feedfetcher',
        'google-agent'                  => 'Google Agent',
        'googlemessages'                => 'Google Messages',
        'googleproducer'                => 'Google Publisher Center',
        'google-site-verification'      => 'Google Site Verification',
        'google-speakr'                 => 'Google Read Aloud',
        'google-'                       => 'Google Other',

        'linkcheck'                     => 'LinkCheck',
        'linkupbot'                     => 'LinkUpBot',                         // https://www.linkup.com/linkup-bot
        'mapleads'                      => 'MapLeads',                          // https://mapleads.ai
        'meta-external'                 => 'Meta External',
        'meta-webindexer'               => 'Meta Web Indexer',
        'mj12bot'                       => 'Majestic MJ12Bot',                  // https://mj12bot.com/
        'msnbot'                        => 'MSN',
        'muckrack'                      => 'MuckRack',
        'netapi'                        => 'NetAPI Bot',                        // https://netapi.com/bot.html
        'oai-searchbot'                 => 'OpenAI',
        'ottokit'                       => 'Otto Kit',
        'perplexity'                    => 'PerplexityBot',
        'petalbot'                      => 'PetalBot',
        'pinterestbot'                  => 'Pinterestbot',
        'pipericobt'                    => 'PipericBot',                        // https://piperic.com/bot
        'qwantbot'                      => 'Qwant Bot',
        'screaming frog'                => 'Screaming Frog SEO',
        'seranking'                     => 'SERankingBacklinksBot',             // https://seranking.com/backlinks-crawler
        'semrushbot'                    => 'SEM Rush',
        'semrush'                       => 'SEM Rush',                          // https://www.semrush.com/bot/
        'seojuice'                      => 'SEO Juice SearchBot',               // https://seojuice.com/bot
        'slackbot'                      => 'SlackBot',
        'slack-imgproxy'                => 'SlackBot Image Proxy',
        'sleepbot'                      => 'Sleep Bot',
        'slurp'                         => 'Slurp',
        'sogou'                         => 'Sogou',
        'tiktokspider'                  => 'TikTok Spider',
        'visionheight'                  => 'Vision Height',
        'xai-searchbot'                 => 'SpaceX xAI Grok SearchBot',
        'yandex'                        => 'Yandex Bot',
        'zgrab'                         => 'ZGrab',

        // software for making bots
        'curl'                          => 'curl',
        'faraday'                       => 'Faraday',                           // https://lostisland.github.io/faraday/#/
        'go-http-client'                => 'Go HTTP Client',
        'python'                        => 'python',
        'wget'                          => 'Wget',
        'nmap'                          => 'Nmap',                              // https://nmap.org/book/nse.html
        'httpclient'                    => 'HTTP Client',
        'websiphon'                     => 'WebSiphon',                         // https://github.com/ArmandIsCoding/WebSiphon

        // known malicious bots
        'crusader-worker'               => '',                                  // https://crusaderproxy.com/
        'feroxbuster'                   => '',                                  // https://github.com/epi052/feroxbuster
        'libredtail-http'               => '',                                  // https://github.com/libredtail/libredtail-http
        'opendirme-credhunt'            => '',                                  // https://github.com/opendirme/credhunt
        'rootevidence'                  => '',                                  // https://github.com/rootevidence/rootevidence

        // infrastructure bots that we want to exclude from processing
        'pingdom'                       => 'Pingdom',
        'stripe'                        => 'Stripe',

        // general stuff to catch other things
        'bot'                           => '',
        'check'                         => '',
        'crawler'                       => '',
        'spider'                        => '',
        'fetch'                         => '',
        'feed'                          => '',
        'scrape'                        => '',
        'scan'                          => '',

        // wordpress
        'wordpress'                     => 'WordPress',

        // testing only
        'nark'                          => 'NarkBot',

    ];

    // used by cron to identify the lists to grab
    public static function get_bot_verification_lists() {
        return self::$bot_verification_lists;
    }

    // used when initializing a bottle request to identify a list to check for bot verification
    public static function get_bot_lists_by_token( $token ) {
        return self::$bots_to_list_map[ $token ];
    }

    // Identify if the request identifies itself as a bot based on Bottle's internal lookup list.
    // This will not capture those bots that are masquerading as legitimate humans, but our other
    // tests are sufficient to block those.
    public static function identify_bot( $user_agent_string ) {

        preg_match('/(' . implode('|', array_keys(self::$bots_list)) . ')/i', $user_agent_string, $matches, PREG_OFFSET_CAPTURE);

        // does this request identify itself as a bot?
        if ( $matches ) {
            $bot = strtolower($matches[0][0]);
            BottleUtils::debug_log( 'identified bot ua: ' . $user_agent_string . ' bot id: ' . $bot );
            return $bot;
        }

        return false;
    }

    // return a known user agent friendly name
    public static function bot_friendly_name( $ua_string ) {

        foreach ( self::$bots_list as $string => $identity ) {
            preg_match( '/' . $string . '/i', $ua_string, $matches );

            if ( $matches ) {
                if ( $identity !== '' ) {
                    return $identity;
                
                // if no name field specified in $bots_list, we assume it's a generic bot
                // that matches a fairly broad string condition.
                } else {
                    // if the token we made for the bot happens to match exactly to its reported UA, no sense displaying both
                    if ( $string == $ua_string ) {
                        return 'Generic (' . $string . ')';
                    } else {
                        return 'Generic (' . $string . ': ' . $ua_string . ')';
                    }
                }
            }
        }
        return $ua_string;
    }
}