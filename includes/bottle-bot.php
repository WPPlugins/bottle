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

        // Anthropic: ClaudeBot, Claude-User and Claude-SearchBot share one list
        'anthropic'                     =>  [
                                            'url'   => 'https://claude.com/crawling/bots.json',
                                            'type'  => 'json'
                                        ],
        // Perplexity: PerplexityBot and Perplexity-User publish separate lists
        'perplexity-bot'                =>  [
                                            'url'   => 'https://www.perplexity.ai/perplexitybot.json',
                                            'type'  => 'json'
                                        ],
        'perplexity-user'               =>  [
                                            'url'   => 'https://www.perplexity.ai/perplexity-user.json',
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
        // IPv4 only: the address check (BottleUtils::checkip) doesn't read IPv6 yet, so UptimeRobot's
        // https://uptimerobot.com/inc/files/ips/IPv6.txt isn't fetched
        'uptimerobot'                   =>  [
                                            'url'   => 'https://uptimerobot.com/inc/files/ips/IPv4.txt',
                                            'type'  => 'text'
                                        ],
        'sentry-uptime'                 =>  [
                                            'url'   => 'https://sentry.io/api/0/uptime-ips/',
                                            'type'  => 'text'
                                        ],

        // testing only
        'nark'                          =>  [],
    ];

    // key is bot token, value is array of lists to check
    private static $bots_to_list_map = [
        // infrastructure
        'stripe'                        => ['stripe'],
        'uptimerobot'                   => ['uptimerobot'],
        'sentryuptimebot'               => ['sentry-uptime'],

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
        'googleassociationservice'      => ['google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],

        // google catchall
        'google-'                       => ['google-common', 'google-special', 'google-user-triggered', 'google-user-triggered-google', 'google-user-triggered-agents'],
        
        'facebookexternal'              => ['meta'],
        'facebookcatalog'               => ['meta'],
        'meta-external'                 => ['meta'],
        'meta-webindexer'               => ['meta'],

        // ai bots
        'gptbot'                        => ['oai-gptbot'],
        'chatgpt-user'                  => ['oai-chatgpt-user'],
        'oai-searchbot'                 => ['oai-searchbot'],

        'claudebot'                     => ['anthropic'],
        'claude-user'                   => ['anthropic'],
        'claude-searchbot'              => ['anthropic'],
        'claude-web'                    => ['anthropic'],
        // one token matches both PerplexityBot and Perplexity-User
        'perplexity'                    => ['perplexity-bot', 'perplexity-user'],

        'seranking'                     => ['seranking'],
        
        // testing only
        'nark'                          => ['nark'],
    ];

    /**
     * Known bots by category. Key: a case-insensitive piece of the user agent (token); value: the
     * name shown in the admin (empty: shown as "Generic (token: user agent)").
     *
     * Order matters. A user agent gets the name and category of the first token that matches,
     * reading the categories in this order and the tokens in order within each, so specific
     * tokens must come before shorter ones they contain, and the generic catch-alls stay last.
     * Category labels and icons are in bot_categories() / the admin.
     */
    private static $bot_groups = [
        'ai' => [
            // AI crawlers, assistants and dataset builders. First, so an AI agent whose user agent also
            // mentions its parent search engine (DuckAssistBot's mentions duckduckgo) gets the AI name
            'amazonbot'                     => 'Amazon Bot',
            'amzn-user'                     => 'Amazon User Bot',
            'bytedance'                     => 'Bytedance',
            'bytespider'                    => 'Bytedance',
            'ccbot'                         => 'Common Crawl Bot',
            'gptbot'                        => 'OpenAI ChatGPT Bot',
            'chatgpt-user'                  => 'OpenAI ChatGPT User',
            'oai-searchbot'                 => 'OpenAI SearchBot',
            'claude-code'                   => 'Claude Code',
            'claude-user'                   => 'Claude User',
            'claude-searchbot'              => 'Claude SearchBot',
            'claudebot'                     => 'ClaudeBot',                             // https://platform.claude.com/docs/en/api/ip-addresses
            'duckassistbot'                 => 'DuckAssistBot',                         // https://duckduckgo.com/duckduckgo-help-pages/results/duckassistbot
            'google-cloudvertexbot'         => 'Google Cloud Vertex Bot',
            'google-extended'               => 'Google Extended',
            'google-agent'                  => 'Google Agent',
            'meta-external'                 => 'Meta External',
            'meta-webindexer'               => 'Meta Web Indexer',
            'perplexity'                    => 'PerplexityBot',
            'xai-searchbot'                 => 'SpaceX xAI Grok SearchBot',
            'anthropic-ai'                  => 'Anthropic AI',                          // older Anthropic crawler token
            'claude-web'                    => 'Claude Web',                            // older Anthropic crawler token
            'claude-agent'                  => 'Claude Agent',
            'cohere-ai'                     => 'Cohere AI',
            'mistralai-user'                => 'Mistral AI User',
            'firecrawl'                     => 'Firecrawl',                             // https://www.firecrawl.dev
            'img2dataset'                   => 'img2dataset',                           // https://github.com/rom1504/img2dataset
            'omgili'                        => 'Webz.io Omgili',                        // https://webz.io/bot.html
            'webzio-extended'               => 'Webz.io Extended',
            'hunyuan'                       => 'Tencent Hunyuan',                       // https://hunyuan.tencent.com/
            'universalmcp'                  => 'UniversalMCP',                          // API discovery for MCP servers, https://universalmcp.app
        ],
        'search' => [
            // search engines and their other crawlers. 'google-' (any other Google fetcher) stays last here
            'amzn-searchbot'                => 'Amazon Search Bot',
            'applebot'                      => 'Apple Bot',
            'baiduspider'                   => 'Baidu Spider',
            'bingbot'                       => 'Bing',
            'coccocbot-web'                 => 'Cốc Cốc Robot',                         // https://coccoc.com/search/console/en/handle-overload-of-website-due-to-coc-coc-robot
            'duckduckgo'                    => 'DuckDuckGo',
            'googlebot'                     => 'Googlebot',
            'storebot-google'               => 'Google StoreBot',
            'google-inspectiontool'         => 'Googlebot Inspection Tool',
            'googleother'                   => 'Googlebot Other',
            'apis-google'                   => 'Google APIs',
            'adsbot-google'                 => 'Google AdsBot',
            'mediapartners-google'          => 'Google Mediapartners',
            'google-safety'                 => 'Google Safety',
            'google-cws'                    => 'Google Chrome Web Store',
            'feedfetcher-google'            => 'Google Feedfetcher',
            'googleproducer'                => 'Google Publisher Center',
            'google-site-verification'      => 'Google Site Verification',
            'google-speakr'                 => 'Google Read Aloud',
            'googleassociationservice'      => 'Google Association Service',            // app-link association files
            'google-'                       => 'Google Other',
            'linkupbot'                     => 'LinkUpBot',                             // https://www.linkup.com/linkup-bot
            'msnbot'                        => 'MSN',
            'petalbot'                      => 'PetalBot',
            'qwantbot'                      => 'Qwant Bot',
            'slurp'                         => 'Slurp',
            'sogou'                         => 'Sogou',
            'tiktokspider'                  => 'TikTok Spider',
            'yandex'                        => 'Yandex Bot',
            'yeti'                          => 'Naver Yeti',                            // https://naver.me/spd
            'daum'                          => 'Daum',
        ],
        'preview' => [
            // link previews: chat apps and social networks fetching a page to show a card
            // iMessage previews send "facebookexternalhit/1.1 Facebot Twitterbot/1.0". The key starts where
            // facebookexternal does and comes before it, so the regex picks it there; a shorter key
            // starting at "facebot" loses to facebookexternal and gets checked against Meta's IPs.
            'facebookexternalhit/1.1 facebot twitterbot' => 'Apple iMessenger',        // https://medium.com/design-bootcamp/apples-imessage-preview-feature-camouflages-as-facebook-and-twitter-crawl-bots-df4f87ffc645
            'bitlybot'                      => 'bitly Bot',
            'facebookexternal'              => 'Facebook External',
            'facebookcatalog'               => 'Facebook Catalog',                      // Meta's product-catalog fetcher
            'googlemessages'                => 'Google Messages',
            'pinterestbot'                  => 'Pinterestbot',
            'slackbot'                      => 'SlackBot',
            'slack-imgproxy'                => 'SlackBot Image Proxy',
            'whatsapp'                      => 'WhatsApp Preview',
            'skypeuripreview'               => 'Skype URI Preview',
            'iframely'                      => 'Iframely',                              // https://iframely.com/docs/about
            'mastodon'                      => 'Mastodon',
            'misskey'                       => 'Misskey',
            'pleroma'                       => 'Pleroma',
            'cardyb'                        => 'Bluesky Cardyb',
            'vkshare'                       => 'VK Share',
            'snap url preview'              => 'Snapchat URL Preview',
            'yahoomailproxy'                => 'Yahoo Mail Proxy',                      // https://help.yahoo.com/kb/yahoo-mail-proxy-SLN28749.html
        ],
        'seo' => [
            // SEO, backlink, marketing and business-data crawlers
            'affsignalcrawler'              => 'AffsignalCrawler',                      // https://affsignal.com/bot
            'ahrefsbot'                     => 'Ahrefs Bot',                            // https://ahrefs.com/robot
            'ahrefssiteaudit'               => 'Ahrefs Site Audit',
            'barkrowler'                    => 'Barkrowler',
            'dataforseo-bot'                => 'DataForSEO Link Bot',                   // https://dataforseo.com/dataforseo-bot
            'dotbot'                        => 'DotBot',
            'dnbcrawler-analytics'          => 'DNB Crawler',                           // https://www.dnb.com/dnb-crawler.html
            'linkcheck'                     => 'LinkCheck',
            'mapleads'                      => 'MapLeads',                              // https://mapleads.ai
            'mj12bot'                       => 'Majestic MJ12Bot',                      // https://mj12bot.com/
            'muckrack'                      => 'MuckRack',
            'pipericbot'                    => 'PipericBot',                            // https://piperic.com/bot
            'screaming frog'                => 'Screaming Frog SEO',
            'seranking'                     => 'SERankingBacklinksBot',                 // https://seranking.com/backlinks-crawler
            'semrushbot'                    => 'SEM Rush',
            'semrush'                       => 'SEM Rush',                              // https://www.semrush.com/bot/
            'seojuice'                      => 'SEO Juice SearchBot',                   // https://seojuice.com/bot
            'sitebulb'                      => 'Sitebulb',
            'oncrawl'                       => 'OnCrawl',
            'deepcrawl'                     => 'Lumar (DeepCrawl)',
            'contentking'                   => 'ContentKing',
            'dataprovider'                  => 'Dataprovider.com',                      // https://www.dataprovider.com
        ],
        'security' => [
            // internet-wide scanners and security research
            'censysinspect'                 => 'Censys Inspect',                        // https://docs.censys.com/docs/opt-out-of-data-collection
            'cms-checker'                   => 'CMS Checker',
            'cortex-xpanse'                 => 'Cortex Xpanse',
            'ecoresearchcrawler'            => 'ECOresearch Crawler',                   // https://ecoresearch.net/
            'genomecrawler'                 => 'Nokia Deepfield Genome Crawler',
            'zgrab'                         => 'ZGrab',
            'software security research'    => 'Ruhr-Uni Bochum Security Research',     // https://softsec.ruhr-uni-bochum.de
            'zoomeye'                       => 'ZoomEye',                               // https://www.zoomeye.org
            'getodin'                       => 'Odin',                                  // https://docs.getodin.com
            'netcraft'                      => 'Netcraft',
            'infrawatch'                    => 'Infrawatch',                            // https://infrawat.ch
            'internet-measurement'          => 'Internet Measurement',                  // https://internet-measurement.com
            'tchelebi'                      => 'Tchelebi',                              // http://tchelebi.io
            'nmap'                          => 'Nmap',                                  // https://nmap.org/book/nse.html
        ],
        'malicious' => [
            // attack and vulnerability scanning tools; no name, so they show as Generic
            'crusader-worker'               => '',                                      // https://crusaderproxy.com/
            'feroxbuster'                   => '',                                      // https://github.com/epi052/feroxbuster
            'libredtail-http'               => '',                                      // https://github.com/libredtail/libredtail-http
            'opendirme-credhunt'            => '',                                      // https://github.com/opendirme/credhunt
            'rootevidence'                  => '',                                      // https://github.com/rootevidence/rootevidence
            'masscan'                       => '',                                      // https://github.com/robertdavidgraham/masscan
            'nuclei'                        => '',                                      // https://github.com/projectdiscovery/nuclei
            'sqlmap'                        => '',                                      // https://sqlmap.org
            'nikto'                         => '',                                      // https://github.com/sullo/nikto
            'gobuster'                      => '',                                      // https://github.com/OJ/gobuster
            'dirbuster'                     => '',
            'acunetix'                      => '',
            'bxss.me'                       => '',                                      // Acunetix's callback domain, in its injection payloads
            'netsparker'                    => '',
            // wp2shell: WordPress core RCE chain (CVE-2026-63030 + CVE-2026-60137). "wp2shell" also
            // matches the variants seen in the wild: rezwp2shell, wp2shell-scan, wp2shell-uploader,
            // ReconX-WP2Shell. https://github.com/0xsha/wp2shell
            'wp2shell'                      => '',
            'cve-2026-63030'                => '',
            // a harvesting toolkit: harvest-phpinfo (exposed phpinfo pages), harvest-xmlrpc-multicall
            // (xmlrpc.php system.multicall, many logins per request). Other harvesters are generic
            'harvest-'                      => '',
        ],
        'tool' => [
            // http libraries, command-line tools and headless browsers: real browsers never send these.
            // note okhttp is also the default for some legitimate android apps
            'curl'                          => 'curl',
            'faraday'                       => 'Faraday',                               // https://lostisland.github.io/faraday/#/
            'go-http-client'                => 'Go HTTP Client',
            'python'                        => 'python',
            'wget'                          => 'Wget',
            'httpclient'                    => 'HTTP Client',
            'websiphon'                     => 'WebSiphon',                             // https://github.com/ArmandIsCoding/WebSiphon
            'headlesschrome'                => 'Headless Chrome',
            'phantomjs'                     => 'PhantomJS',
            'lightpanda'                    => 'Lightpanda',                            // https://lightpanda.io (headless browser for agents)
            'scrapy'                        => 'Scrapy',                                // https://scrapy.org
            'libwww-perl'                   => 'libwww-perl',
            'okhttp'                        => 'OkHttp',
            'axios'                         => 'Axios',
            'node-fetch'                    => 'node-fetch',
            'undici'                        => 'Undici',
            'aiohttp'                       => 'aiohttp',
            'guzzlehttp'                    => 'Guzzle',
            'postmanruntime'                => 'Postman',
        ],
        'service' => [
            // infrastructure and services the site uses (wordpress is the site's own background requests)
            'ottokit'                       => 'Otto Kit',
            'photon'                        => 'Jetpack Photon',                        // WordPress.com image CDN (Photon/1.0)
            'pingdom'                       => 'Pingdom',
            'sentryuptimebot'               => 'Sentry Uptime',                         // https://sentry.io/api/0/uptime-ips/
            'stripe'                        => 'Stripe',
            'uptimerobot'                   => 'UptimeRobot',                           // https://uptimerobot.com/inc/files/ips/IPv4.txt
            'wordpress'                     => 'WordPress',
        ],
        'other' => [
            // identified, but none of the above (nark is for testing only)
            'archive.org'                   => 'Archive.org Bot',
            'netapi'                        => 'NetAPI Bot',                            // https://netapi.com/bot.html
            'sleepbot'                      => 'Sleep Bot',
            'tineye'                        => 'TinEye',                                // https://www.tineye.com/crawler
            'turnitin'                      => 'Turnitin',
            'visionheight'                  => 'Vision Height',
            'nark'                          => 'NarkBot',
        ],
        'generic' => [
            // catch-alls for anything else that admits to being automated. Must stay last: they're
            // substrings of many of the names above
            'bot'                           => '',
            'check'                         => '',
            'crawler'                       => '',
            'spider'                        => '',
            'fetch'                         => '',
            'feed'                          => '',
            'scrape'                        => '',
            'scan'                          => '',
            'research'                      => '',
            'heritrix'                      => '',                                      // the Internet Archive's crawler engine, run by many others
            'panscient'                     => '',
            'prospector'                    => '',
            'harvest'                       => '',                                      // PlaceHarvester, MCPHarvest, domain-harvester and the like
        ],
    ];

    // used by cron to identify the lists to grab
    public static function get_bot_verification_lists() {
        return self::$bot_verification_lists;
    }

    // used when initializing a bottle request to identify a list to check for bot verification
    public static function get_bot_lists_by_token( $token ) {
        // `?? []`: tokens without ip verification lists aren't in the map; return "no lists"
        // instead of a php warning for the missing key
        return self::$bots_to_list_map[ $token ] ?? [];
    }

    /**
     * Every token => name in matching order: the $bot_groups categories, one after another.
     * Built once per request.
     */
    private static function bots_list() : array {
        static $list = null;
        if ( $list === null ) {
            $list = [];
            foreach ( self::$bot_groups as $tokens ) {
                $list += $tokens;   // `+` keeps the first occurrence and the order
            }
        }
        return $list;
    }

    /**
     * True when a bot token (from identify_bot) belongs to the 'service' group: infrastructure and
     * services the site uses, which the Infrastructure exclude test lets through once verified.
     */
    public static function is_service_token( $token ) : bool {
        return isset( self::$bot_groups['service'][ (string) $token ] );
    }

    /**
     * Category keys, in the order the admin lists them. Labels and icons live in the admin
     * (BottleAdminUtils::bot_category_labels), which can translate them.
     */
    public static function bot_category_keys() : array {
        return array_keys( self::$bot_groups );
    }

    /**
     * The category of a bot user agent: the group of the first token that matches, read in the
     * same order as bot_friendly_name(), so the name and the category always agree. '' when no
     * token matches. Bottle logs an empty user agent as "[Blank]" and counts it as a bot, so
     * that's generic. Remembered per user agent, as the admin tables ask for the same ones often.
     */
    public static function bot_category( $ua_string ) : string {
        static $seen = [];
        $ua_string = (string) $ua_string;
        if ( isset( $seen[ $ua_string ] ) ) {
            return $seen[ $ua_string ];
        }
        $category = '';
        if ( $ua_string === '' or $ua_string === '[Blank]' ) {
            $category = 'generic';
        } else {
            foreach ( self::$bot_groups as $group => $tokens ) {
                foreach ( $tokens as $token => $name ) {
                    // stripos: a case-insensitive literal "contains", the same test as the regex
                    // in bot_friendly_name()
                    if ( stripos( $ua_string, (string) $token ) !== false ) {
                        $category = $group;
                        break 2;
                    }
                }
            }
        }
        return $seen[ $ua_string ] = $category;
    }

    // One case-insensitive alternation of every bot token. Tokens are matched literally:
    // preg_quote() escapes the "/" delimiter and regex characters (an unescaped "/" in a key
    // would make preg_match fail, and then no request would be identified as a bot).
    private static function bots_regex() {
        // a static local keeps its value between calls, so the pattern is built once per request
        static $regex = null;
        if ( $regex === null ) {
            $regex = '/(' . implode( '|', array_map( function( $key ) {
                return preg_quote( $key, '/' );
            }, array_keys( self::bots_list() ) ) ) . ')/i';
        }
        return $regex;
    }

    // Identify if the request identifies itself as a bot based on Bottle's internal lookup list.
    // This will not capture those bots that are masquerading as legitimate humans, but our other
    // tests are sufficient to block those.
    public static function identify_bot( $user_agent_string ) {

        preg_match( self::bots_regex(), $user_agent_string, $matches, PREG_OFFSET_CAPTURE );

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

        foreach ( self::bots_list() as $string => $identity ) {
            preg_match( '/' . preg_quote( $string, '/' ) . '/i', $ua_string, $matches );

            if ( $matches ) {
                if ( $identity !== '' ) {
                    return $identity;
                
                // if no name field specified in $bot_groups, we assume it's a generic bot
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