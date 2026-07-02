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
        'bingbot'                       => ['bing'],
        'ccbot'                         => ['ccbot'],
        'google'                        => ['google-common', 'google-special', 'google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        'facebookexternal'              => ['meta'],
        'meta-external'                 => ['meta'],
        'meta-webindexer'               => ['meta'],

        // ai bots
        'gptbot'                        => ['oai-gptbot'],
        'chatgpt-user'                  => ['oai-chatgpt-user'],
        'oai-searchbot'                 => ['oai-searchbot'],
        
        // testing only
        'nark'                          => ['nark'],
    ];

    // key is token, value is friendly name of bot for display purposes
    private static $bots_list = [

        // crawler and ai bots
        'affsignalcrawler'              => 'AffsignalCrawler',                  // https://affsignal.com/bot
        'ahrefsbot'                     => 'Ahrefs Bot',
        'amazonbot'                     => 'Amazon Bot',
        'amzn-searchbot'                => 'Amazon Search Bot',
        'amzn-user'                     => 'Amazon User Bot',
        'applebot'                      => 'Apple Bot',
        'archive.org'                   => 'Archive.org Bot',
        'baiduspider'                   => 'Baidu Spider',
        'barkrowler'                    => 'Barkrowler',
        'bingbot'                       => 'Bing',
        'bitlybot'                      => 'bitly Bot',
        'bytedance'                     => 'Bytedance',
        'ccbot'                         => 'Common Crawl Bot',
        'censysinspect'                 => 'Censys Inspect',                    // https://docs.censys.com/docs/opt-out-of-data-collection

        // open ai
        'gptbot'                        => 'OpenAI ChatGPT Bot',
        'chatgpt-user'                  => 'OpenAI ChatGPT User',
        'oai-searchbot'                 => 'OpenAI SearchBot',

        'claudebot'                     => 'ClaudeBot',
        'cms-checker'                   => 'CMS Checker',
        'cortex-xpanse'                 => 'Cortex Xpanse',
        'dataforseo-bot'                => 'DataForSEO Link Bot',               // https://dataforseo.com/dataforseo-bot
        'dotbot'                        => 'DotBot',
        'duckduckgo'                    => 'DuckDuckGo',
        'facebookexternal'              => 'Facebook External',
        'genomecrawler'                 => 'Nokia Deepfield Genome Crawler',
        'google'                        => 'Google',
        'gptbot'                        => 'GPTBot',
        'linkcheck'                     => 'LinkCheck',
        'meta-external'                 => 'Meta External',
        'meta-webindexer'               => 'Meta Web Indexer',
        'msnbot'                        => 'MSN',
        'muckrack'                      => 'MuckRack',
        'oai-searchbot'                 => 'OpenAI',
        'ottokit'                       => 'Otto Kit',
        'perplexity'                    => 'PerplexityBot',
        'petalbot'                      => 'PetalBot',
        'pinterestbot'                  => 'Pinterestbot',
        'screaming frog'                => 'Screaming Frog SEO',
        'semrushbot'                    => 'SEM Rush',
        'slackbot'                      => 'SlackBot',
        'slack-imgproxy'                => 'SlackBot Image Proxy',
        'sleepbot'                      => 'Sleep Bot',
        'slurp'                         => 'Slurp',
        'sogou'                         => 'Sogou',
        'tiktokspider'                  => 'TikTok Spider',
        'visionheight'                  => 'Vision Height',
        'qwantbot'                      => 'Qwant Bot',
        'yandex'                        => 'Yandex Bot',
        'zgrab'                         => 'ZGrab',

        // software for making bots
        'curl'                          => 'curl',
        'go-http-client'                => 'Go HTTP Client',
        'python'                        => 'python',
        'wget'                          => 'Wget',

        // known malicious bots
        'libredtail-http'               => '',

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
            preg_match( "/{$string}/i", $ua_string, $matches );

            if ( $matches ) {
                if ( $identity !== '' ) {
                    return $identity;
                
                // if no name field specified in $bots_list, we assume it's a generic bot
                // that matches a fairly broad string condition.
                } else {
                    return "Generic ($string: $ua_string)";
                }
            }
        }
        return $ua_string;
    }
}