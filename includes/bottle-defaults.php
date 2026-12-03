<?php
defined( 'ABSPATH' ) or die( 'Error' );

/**
 * Recommended entries Bottle ships for the 404 lists. They live here, in the code, rather than in
 * the saved settings, so each release's entries apply as soon as the plugin is updated. A site
 * saves only its own changes: whether it uses the recommended entries at all (<name>_defaults),
 * the ones it turned off (<name>_off) and its own entries (<name>_list). The list a request is
 * checked against is put together from those by effective().
 *
 * Loaded by BottleUtils, so the request pipeline (before WordPress loads the admin) has it too.
 */
class BottleDefaults {

    // requests that browsers, crawlers and well-behaved tools make by themselves, so a missing one is
    // no sign of a scan: browser and password-manager checks (passkey-endpoints, Chrome's
    // resource-that-should-not-exist probe before change-password, Safari's private-click-measurement,
    // gpc.json), Meta's link-preview crawler (/meta.json) and AI crawlers (llms.txt, ai.txt, tdmrep.json).
    // Exact, narrow entries: a path that matches the ignore list is never counted or instant-blocked,
    // so a broad entry (/sitemap, /.well-known/) would let a scan hide behind it (/sitemaps/.env)
    const NOTFOUND_IGNORE = [
        '/favicon.', '/apple-touch-icon', '/robots.txt', '/ads.txt', '/app-ads.txt', '/security.txt',
        '/sitemap.xml', '/sitemap_index.xml', '/manifest.json', '/site.webmanifest', '/browserconfig.xml',
        '/.well-known/security.txt', '/.well-known/traffic-advice', '/.well-known/assetlinks.json',
        '/.well-known/apple-app-site-association', '/.well-known/change-password',
        '/.well-known/resource-that-should-not-exist', '/.well-known/passkey-endpoints',
        '/.well-known/private-click-measurement/', '/.well-known/gpc.json', '/.well-known/tdmrep.json',
        '/meta.json', '/llms.txt', '/ai.txt', '.map',
    ];

    // files no visitor ever asks a WordPress site for, so a request for one is a scan: the probes
    // scanners send most (.env files in any folder, with any suffix or name, git and AWS
    // credentials, phpinfo, database and site backups), other source-control, editor and credential
    // dotfiles, server config (.ini, web.config, .htpasswd), Java (WEB-INF, .jsp), database files,
    // YAML configs, log files and /proc/self/ traversal. "*/" matches the folder anywhere in the path.
    // .zip and config.json are common probes too, but a broken link to a real file can match them,
    // so they're left to the per-IP limit
    const NOTFOUND_INSTANT = [
        '*/.env', '.env', '*/.git/', '*/.aws/', 'phpinfo.php', 'wp-config.php.', 'wp-config.php~',
        '.sql', '.sql.gz', '.sql.zip', '.bak', '.7z', '.tar.gz', '.tgz',
        '*/.svn/', '*/.hg/', '*/.ssh/', '*/.vscode/', '*/.idea/',
        '.s3cfg', '.npmrc', '.ds_store', '.htpasswd', '.ini', 'web.config', 'web-inf/', '.jsp',
        '.sqlite', '.db', '.yml', '.yaml', '.log', '*/proc/self/',
    ];

    // the setting name prefix of each list with recommended entries
    public static function lists() : array {
        return [
            'notfound_ignore'  => self::NOTFOUND_IGNORE,
            'notfound_instant' => self::NOTFOUND_INSTANT,
        ];
    }

    // a saved list (one entry per line, or |-separated) as entries: trimmed, without blanks or repeats
    public static function entries( $list ) : array {
        return array_values( array_unique( array_filter( array_map( 'trim', preg_split( '/[\r\n|]+/', (string) $list ) ), 'strlen' ) ) );
    }

    /**
     * The list a request is checked against: the recommended entries the site uses (all of them
     * but those it turned off, or none), then its own entries.
     */
    public static function effective( array $recommended, $use_recommended, $off, $own ) : string {
        $entries = $use_recommended ? array_diff( $recommended, self::entries( $off ) ) : [];
        return implode( "\n", array_unique( array_merge( $entries, self::entries( $own ) ) ) );
    }
}
