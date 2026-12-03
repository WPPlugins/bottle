=== Bottle ===
Contributors:           benrowland
Requires at least:      6.7
Requires PHP:           7.4
Tested up to:           7.1
Stable tag:             0.5.1
License:                GPLv3 or later
License URI:            https://www.gnu.org/licenses/gpl-3.0.html
Tags:                   bot, security, firewall, throttle

Throttle abusive bots and scrapers by session, IP, bot type, and URL pattern, with an optional proof-of-work or Cloudflare Turnstile challenge.

== Description ==

Bottle is a bot throttling plugin. It consists of a set of tools that can be used to reduce server load when excessive bot requests are made to a website.

It works by performing a variety of checks on each HTTP request made to WordPress, and throttling sessions or IPs when thresholds are exceeded. These include:

- **Too many sessions per IP.** Since some bots don't bother with cookies, Bottle sets a JWT session cookie for each request. If a single IP address creates too many new sessions within a given timeframe, it is likely a bot, and will be throttled.

- **Too many requests per session.** Bottle calculates a request rate for each session. Bots that exceed that rate will be throttled.

- **Too many requests per IP.** Bottle calculates a request rate per IP. For bots that don't process cookies (and therefore sessions), this can throttle abusive IPs.

- **Too many requests per bot.** Bottle calculates a request rate per bot (based on user agent reported). Since malicious bots forge user agents, this should be combined with other throttling mechanisms.

- **Bot verification check.** Bottle checks bots such as Google, Bing, Meta, etc. against authoritative lists of IP addresses, when possible. Bottle allows for a higher verified bot rate than non-verified rate with the idea that verified bots are likely better behaved.

- **Overall request rate.** Bottle can throttle specific sections of a website that are being abused by bots. (For instance, the courses catalog.) This is useful when a large website is being scraped by a bot network with rotating IPs.

- **Excessive 404s.** Scans for backups, config files and other files that don't exist are time-consuming for WordPress to process. Bottle counts 404s per IP and per URL, except those in an ignore list, and refuses an IP over its limit before the rest of WordPress loads. Optional instant-block paths (such as .sql or .env) refuse a scanner on its first request.

- **Exclusions.** Bottle can exclude certain URLs, IP addresses, or infrastructure (such as Stripe and Pingdom) from processing to prevent false positives.

When a client is throttled, Bottle can respond with a 429 (Too Many Requests) status, or can serve either a built-in JavaScript-based cryptographic puzzle, or a Cloudflare Turnstile widget. If a client is legitimate, it will automatically compute the puzzle's solution and submit it to the server for verification. After the client has proven its human-ness, Bottle will permit that user entry to the site. At the moment, some bots, but not all, will solve these puzzles.

When a throttle condition is reached, Bottle terminates WordPress processing, which substantially reduces server load when under attack. Throttles end automatically at the end of their respective measurement windows.

Bottle is not a firewall and will not block or sanitize malicious attacks. However, since such attacks are typically performed in large quantities, Bottle can be effective at slowing such attacks and reducing server load, keeping the website operational for legitimate users.

Overall, Bottle is a set of tools designed to reduce server load with minimal disruption to real users.

== Installation ==

Install and activate the plugin. It will create a mu-plugin automatically.

**Important:** We recommend the use of a persistent object cache such as Redis because Bottle uses cache/transients as a method of measuring bot activity. When a persistent object cache is available, Bottle will use its `wp_cache_incr` method. Otherwise, Bottle will fall back to use `get_transient` and `set_transient` functions, which reduces its performance.

After installation, all Bottle settings are initially disabled. Go to Settings -> Bottle Settings and configure the plugin as desired.

We recommend that you enable the "Request Logging Enabled" setting temporarily while configuring Bottle. This will show you a live view of all requests that come into WordPress, including the status of each test Bottle runs on each request. This can help you identify which ones need to be configured or adjusted.

== Frequently Asked Questions ==

= Does proof-of-work actually work? =

Yes. It's a somewhat controversial method, and we cannot claim credit for it; ours is a rather simple implementation inspired by Anubis. Is it ethical to offload the work to your users? We're not sure. Are there PoW-solving browser extensions that intercept and offload to GPU for faster processing? Sure. Does it stop all bots? Nope. We have found that some bots will solve this. However, at this time, and for the types of traffic we see on our sites, it significantly reduces server load while allowing users access to key sections of websites that would otherwise be blocked.

= Does Bottle work with Varnish? =

Yes, with proper configuration. We have provided Varnish VCL modifications that allow Varnish to continue caching pages while passing the JWT session cookie back and forth. When a page is cached by Varnish, it will never reach Bottle. This throttle is effective on the backend only. However, when a very large website is being scanned or attacked, and many of the pages are not cached, Bottle can be an effective deterrent without reducing the effectiveness of Varnish caching.

= Why did we create Bottle? =

We are a web software vendor that hosts many websites and applications for clients.

We observed many WordPress sites were being routinely attacked, and these attacks caused slowdowns and outages. Recently, with the uptick in AI bot traffic, sites began experiencing bot network attacks, in which clients rapidly rotate their IP addresses. One traffic pattern we identified was one in which large content sections of a website (such as /courses/*) were being scanned. Another involved dynamically constructed URLs (for instance, the following urls are all the same: /content/a-b-c /content/a-c-b /content/b-a-c /content/b-c-a /content/c-a-b /content/c-b-a). Such URLs can be easily identified with regular expressions that could block this type of traffic, and the idea for Bottle was born.

Today, we run it on all of our sites. We find it protects them while minimizing user disruption. Your experience may be different. We think of Bottle as a toolkit we can configure based on the specific sites and situation.

== External services ==

Bottle connects to the following third-party services. No visitor data is sent to any service other than Cloudflare Turnstile, and only when you enable it.

= Cloudflare Turnstile (optional) =

Turnstile is an optional alternative to the built-in proof-of-work challenge. It is used only when you enter a Turnstile site key and secret key in Bottle's settings.

* When a throttled visitor is shown the challenge page, their browser loads the Turnstile script from `https://challenges.cloudflare.com/turnstile/v0/api.js`. Cloudflare receives the visitor's IP address and browser information so it can decide whether the visitor is human.
* When the visitor completes the challenge, your server sends the Turnstile token, your secret key, and the visitor's IP address to `https://challenges.cloudflare.com/turnstile/v0/siteverify` to verify the result.

Cloudflare [Terms of Service](https://www.cloudflare.com/website-terms/) and [Privacy Policy](https://www.cloudflare.com/privacypolicy/).

= Published bot and infrastructure IP lists =

To verify that a request claiming to be from a known bot or service really comes from it, Bottle downloads the IP address lists that these organizations publish. The lists are downloaded when the plugin is activated or upgraded, once an hour by WP-Cron, and when you rebuild them from the settings page. These are plain downloads from your server: no visitor or site data is sent apart from the standard WordPress user agent, which includes your site's URL.

* Apple (Applebot): `https://search.developer.apple.com/applebot.json`, [Privacy Policy](https://www.apple.com/legal/privacy/)
* Meta: `https://www.facebook.com/peering/geofeed`, [Privacy Policy](https://www.facebook.com/privacy/policy/)
* Google: `https://developers.google.com/static/crawling/ipranges/`, [Terms](https://policies.google.com/terms), [Privacy Policy](https://policies.google.com/privacy)
* Microsoft Bing: `https://www.bing.com/toolbox/bingbot.json`, [Privacy Policy](https://www.microsoft.com/privacy/privacystatement)
* Common Crawl: `https://index.commoncrawl.org/ccbot.json`, [Terms of Use](https://commoncrawl.org/terms-of-use)
* Ahrefs: `https://api.ahrefs.com/v3/public/crawler-ip-ranges`, [Privacy Policy](https://ahrefs.com/legal/privacy-policy)
* DuckDuckGo: `https://duckduckgo.com/duckduckbot.json` and `duckassistbot.json`, [Privacy Policy](https://duckduckgo.com/privacy)
* OpenAI: `https://openai.com/gptbot.json`, `chatgpt-user.json` and `searchbot.json`, [Privacy Policy](https://openai.com/policies/privacy-policy/)
* Anthropic: `https://claude.com/crawling/bots.json`, [Privacy Policy](https://www.anthropic.com/legal/privacy)
* Perplexity: `https://www.perplexity.ai/perplexitybot.json` and `perplexity-user.json`, [Privacy Policy](https://www.perplexity.ai/hub/legal/privacy-policy)
* SE Ranking: `https://api.seranking.com/backlinks-bot-ips`, [Privacy Policy](https://seranking.com/privacy-policy.html)
* Pingdom: `https://my.pingdom.com/probes/ipv4`, [Privacy Policy](https://www.solarwinds.com/legal/privacy)
* Stripe: `https://stripe.com/files/ips/ips_webhooks.txt`, [Privacy Policy](https://stripe.com/privacy)
* UptimeRobot: `https://uptimerobot.com/inc/files/ips/IPv4.txt`, [Privacy Policy](https://uptimerobot.com/privacy/)
* Sentry: `https://sentry.io/api/0/uptime-ips/`, [Privacy Policy](https://sentry.io/privacy/)

= Reverse DNS lookups =

When Request Logging is enabled, the Requests tab looks up the host name of each logged IP address using your server's DNS resolver. The IP address is sent to whichever DNS servers your host uses.

== Screenshots ==

1. Bottle offers a range of configurable tools, stats, and logging.
2. A heatmap shows the level of throttle activity per throttle type, grouped hourly.
3. A bot heatmap indicates the level of website usage per bot. Note that some bots are verified by IP address. (Bots may forge their reported user agent.)
4. The Live Requests log shows all requests, including reverse DNS lookup, identified bot, bot IP verification status, and throttle action. Its purpose is to help you configure each of the throttle tools.
5. The Throttle log shows which requests were throttled and why, including IP, user agent, bot, and bot verification status. It also shows when the PoW is solved (which allows a client to bypass the throttle).
6. The User Agents log shows which user agents were throttled. This can be useful for identifying forged user agents, scrapers, security tools, and more.
7. The Paths log shows which URLs triggered throttles. This can be helpful if there are patterns of abuse, or if certain parts of the site are being scraped.
8. The IPs log shows which IPs triggered the throttles, and the number of throttles per IP.
9. Session throttle settings allow you to throttle IPs that create too many sessions too quickly, and throttle sessions that access too many pages too quickly.
10. Request rates by IP address and by bot type allow you to throttle abusers. Verified bots can be provided a higher rate.
11. Overall Page Matching Throttle is a tool that throttles a specific section of a website that is being abused by bots. (For instance, the courses catalog.) This is useful when a large website is being scraped by a bot network with rotating IPs. "Page matching cap" limits how many of those pages can run at the same time, so a wave of bots that solve the proof-of-work can't take every PHP worker; requests over it get a short "busy" page (it needs a persistent object cache such as Redis or Memcached).
12. 404s refuses IPs that request too many pages or files that don't exist: bots are blocked, and people are throttled (shown the proof-of-work check when it is enabled). Add paths that legitimately 404 on your site to the ignore list; the Log tab shows which 404s led to each refusal, with a link to ignore them.
13. Exclude is a tool that lets you configure overrides for the throttle tools (URL begins with, URL contains, and IP address). Known infrastructure services such as Stripe and Pingdom are verified by IP address and can be excluded from all throttles.
14. Proof-of-Work is a cryptographic puzzle displayed to users instead of an outright 429 HTTP code (throttle). Many bots do not process JavaScript and will not solve puzzles. The length is the complexity of the puzzle. A larger number generally takes longer to solve, so this is a measure of how long a delay your legitimate users will face when throttled.
15. Logging options include log location and rotation settings. We recommend using the Request Logging tool only for setup or debugging, and leaving it disabled the rest of the time.
16. The Proof-of-Work presented to throttled clients.
17. The optional alternative Cloudflare Turnstile presented to throttled clients.

== Changelog ==

= 0.5.1 =
* Redesigned 404 protection. Important note: if you have existing 404 configurations, please review those settings after performing this update.
    * Every 404 now counts towards the per-IP and per-URL limits, except paths in the new ignore list (by default favicons, robots.txt, sitemaps and similar).
    * Bots over a limit are blocked; people are throttled, and shown the proof-of-work check when it is enabled.
    * New feature: instant-block list that refuses an IP on its first request for files such as .sql, .env or wp-config.php backups. It's off until enabled, and "Enable Recommended Defaults" turns it on.
    * Both lists come with recommended entries. You can turn off any of them, or all of them, and add your own; your own entries and the ones you turn off are kept when the recommended entries change.
    * Removed the former 404 "URLs for matching" static file list; it is deleted from your settings on upgrade.
    * Added a "404 Early" pre-check, so an IP already over its limit is refused before WordPress loads.
    * The Log tab shows which 404s led to each refusal; each path's menu can add it to the ignore list.
    * The default limit of 404s per URL is now 20 (was 10).
* New feature: "Page matching cap" for the Overall Page Matching Throttle. It limits how many matching pages can run at the same time, from any IP, once they are past the throttle or proof-of-work. Requests over the limit get a short "busy" page (HTTP 503 with Retry-After) before WordPress loads, so a distributed botnet that solves the proof-of-work can't use up every PHP worker and take the whole site down. Off (0) by default, and it needs a persistent object cache such as Redis or Memcached. These requests show in the Log as "Busy".
* Cloudflare Turnstile answers are checked more strictly: the widget must have been solved on this site (the hostname Cloudflare reports) and for the visitor's own challenge (Bottle gives each challenge a value tied to the visitor's session, which Cloudflare returns with the answer). Answers solved elsewhere, such as by a solving service, are refused. A refused answer is no longer sent to Cloudflare a second time in the same request.
* Settings: URL and IP lists are now entered one per line.
    * Overall matching URLs use simple patterns: /path matches the start, * matches anything, and other text matches anywhere. Regular expressions are no longer accepted, so please review this setting if you used them.
    * Excluded IP addresses accept CIDR ranges, such as 192.168.0.0/24 or 2001:db8::/32
* Data tables: every IP, path, user agent and reason has a menu to preview its entries, filter the table by it, or copy it. IPs can be added to the exclude list, and 404 paths to the ignore list.
    * Tables and previews show where their data comes from: throttles, all requests, or all bot requests
    * New feature: list all requests from a bot, including those that weren't throttled.
* Fixed: the UAs, Paths and IPs tabs and the status totals left out 404 refusals
* Fixed: Apple iMessage link previews were checked against Meta's IP addresses
* Updated bots list: added wp2shell scanners, Acunetix injection payloads, Claude Agent, Tencent Hunyuan, Lightpanda, Jetpack Photon, Facebook Catalog, Yahoo Mail Proxy, Google Association Service, Dataprovider.com, TinEye, Turnitin, UniversalMCP, harvest-* scanners (harvest-phpinfo, harvest-xmlrpc-multicall) and other harvesters, Heritrix-based crawlers and others. Facebook Catalog and Google Association Service are verified by IP address

= 0.5.0 =
* Design improvements, bot classification icons, heatmap design improvements
* New feature: Added filtering to data tables
* New feature: Added loopback request signing to prevent Bottle from throttling WordPress requests
* Enhancement: Easily verify Turnstile configuration
* Enhancement: Easily enable recommended settings with single button
* Enhancement: Improved performance of built-in Proof-of-Work, added checkbox to prevent bots from auto-solving, improved design of screen
* Bug fixes, performance enhancements
* Updated bots list, added bot classifications, added more IP verifications, and added UptimeRobot and Sentry to verified Infrastructure

= 0.4.7 =
* New feature: Added support for Turnstile widget as an alternative to built-in PoW
* New feature: Added setting to force PoW for overall throttle (to help guard against particularly aggressive scrapers)

= 0.4.6 =
* Fixed php error when rebuilding IP address validation lists during upgrade

= 0.4.5 =
* Fixed php warnings

= 0.4.4 =
* New feature: Added path 404 tracking to guard against rotating IP requests for same 404
* New feature: Dashboard widget to display throttle rate for last 24 hours
* Updated bots list

= 0.4.3 =
* Minor performance optimizations
* New feature: Check to make sure mu-plugin is installed and operating correctly
* Enhancement: Minor metrics chart improvements

= 0.4.2 =
* Responsive mobile styling improvements

= 0.4.1 =
* Minor bug fix

= 0.4.0 =
* New feature: Data table pagination
* New feature: Filter throttle data by IP, user agent, path, or throttle action to better explore or diagnose abusive bots
* New feature: Status tab with last 24 hour throttle chart to illustrate trend
* Enhancement: Pulls latest log data from multiple log files, if necessary, so that log data doesn't blank out at the start of a new day
* Enhancement: Metrics chart improvements
* Enhancement: Admin performance improvements
* Enhancement: Restyled admin and added Help menu
* Enhancement: Attempt to reschedule the cron if it is mistakenly deleted
* Other minor bug fixes

= 0.3.8 =
* Updated bots list
* Bug fix and minor enhancements for heatmaps
* Tested WordPress 7.1

= 0.3.7 =
* Bug fix for malformed log files (can happen if server runs out of disk space)
* Added more bots and verifications

= 0.3.6 =
* Output nocache header under throttle conditions so 429s are not mistakenly cached by varnish

= 0.3.5 =
* Fixed issue with log cleanup cron

= 0.3.4 =
* Improvements to indicate when bot IP verification was attempted and succeeded or failed, both in logs and in the metrics heatmap
* Updates to bot list
* Minor log file handling improvements

= 0.3.3 =
* Improvements to display of bots on throttle log and user agents tabs
* Added more bots and verifications
* Improvements to Metrics bot chart labels
* Bug fixes

= 0.3.2 =
* Dashboard notice when Bottle is activated but not running
* Bug fix for missing throttle rate
* Performance improvement for Requests tab initial load time
* Requests tab table layout improvements
* Bug fixes

= 0.3.1 =
* Bug fix for logging bot when PoW is solved
* Added more user agents

= 0.3.0 =
* Added User Agents throttle log tab
* Bug fixes

= 0.2.9 =
* Added more user agents and IP lookups
* Added user agent to throttle log file
* Added user agent to Log tab
* Enhanced log displays with truncation of long FQDNs and user agents and tooltips
* Treat blank user agent as a bot
* Fixed metrics sorting
* Improved metrics colorscale to make small quantities more visible
* Improved metrics display by consolidating similar user agents with slightly different version numbers

= 0.2.8 =
* Added three new tests:
    * Added per-bot throttle rate feature
    * Added bot verification feature to look up bots against published lists of IP addresses to permit a higher request rate
    * Added exclusion for Stripe and Pingdom infrastructure IPs (including lookup against published lists of infrastructure IPs)
* Added new bot metrics heatmap
* Added reverse IP domain lookup and user agent display to requests screen for debugging purposes
* Changed behavior of PoW: will not serve puzzle to a request that identifies itself as a bot (will serve 429 throttled instead)
* Bug fix related to request rate per IP address measurement window
* Bug fix related to postpass wp-login.php action
* Bug fix related to timezone in throttle metrics
* Tested WordPress v7 compatibility

= 0.2.7 =
* Improved support for object caching by using wp_cache_incr method to increment counters

= 0.2.6 =
* Heatmap improvements and minor bug fixes / cleanup

= 0.2.4 =
* Added metrics tab and heatmap chart

= 0.2.3 =
* Created POT file for translators
* Enhancement: Requests log blocking display
* Enhancement: Added settings link to plugins list
* Bug: Fixed settings file upgrade error

= 0.2.2 =
* Initial release

== Upgrade Notice ==

= 0.5.1 =
404 protection is redesigned and Overall matching URLs no longer accept regular expressions. Please review your 404 and Overall settings after updating.
