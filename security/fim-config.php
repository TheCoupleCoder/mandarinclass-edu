<?php
/**
 * File Integrity Monitor — configuration.
 *
 * Edit the watch lists below. Paths are relative to the project root
 * (the parent of this security/ folder). After changing this file, or after a
 * legitimate deploy, re-baseline with:
 *
 *     php security/fim-scan.php update
 *
 * Then schedule the scan in cPanel cron (e.g. every 15 minutes):
 *
 *     php /home/USER/public_html/portal/security/fim-scan.php scan
 */

return [

    /* Where alerts go when a change is detected. Add as many as you like. */
    'alert_emails' => [
        'henryying6001@gmail.com',
    ],

    /* Storage (kept on the server, gitignored — environment specific). */
    'baseline_file' => __DIR__ . '/baseline.json',
    'log_file'      => __DIR__ . '/fim.log',

    /* Hash algorithm. sha256 is the right default. */
    'algo' => 'sha256',

    /*
     * Skip hashing any file larger than this (bytes). Oversized files are NOT read
     * (so a giant video/zip/DB-dump never slows a scan or uses memory) — they are
     * still tracked by path for new-file / missing detection. 0 = no limit.
     */
    'max_hash_bytes' => 25 * 1024 * 1024, // 25 MB

    /*
     * ADDITIONAL web roots to monitor (e.g. a second site under "V2").
     *
     * Key   = short unique label (shown as "label::path" in reports).
     * Value = either:
     *   - a path string  → new-file detection + uploads canary only, OR
     *   - ['path' => ..., 'hash' => true]  → ALSO hash-based modified/missing
     *     detection on that root (catches spam injected into EXISTING files).
     *
     * Path may be absolute or relative to this project root. When 'hash' is on,
     * only code/markup files are hashed by default (php/html/js/css/htaccess/...),
     * so the other app's media uploads don't trigger false "modified" alerts.
     * Override with 'hash_ext' => ['php','html',...] per root if needed.
     *
     * Examples (uncomment + set the real path on production):
     */
    'extra_roots' => [
        // 'v2' => '/home/USER/public_html/v2',                       // new-file + canary only
        // 'v2' => ['path' => '/home/USER/public_html/v2', 'hash' => true],  // + modified/missing
    ],

    /*
     * Directories watched recursively. For each, list the filename patterns to
     * include (fnmatch globs). Every matching file is hashed; a change, a new
     * file, or a deleted file is reported.
     */
    'watch_dirs' => [
        'includes' => ['*.php'],
        'config'   => ['*.php', '.htaccess'],
        'modules'  => ['*.php'],
        'assets/js'=> ['*.js'],   // JS is served to browsers — tampering = stored XSS
    ],

    /* Individual high-value files (relative to project root). */
    'watch_files' => [
        'index.php',
        'login.php',
        'logout.php',
        '.htaccess',
        'config/.htaccess',
        'database/.htaccess',
        'includes/.htaccess',
        'uploads/.htaccess',
        'deployemnt_folder/.htaccess',
    ],

    /*
     * CANARY: directories that must NEVER contain executable/script files.
     * Any match here is an INSTANT CRITICAL alert (classic webshell-upload sign),
     * independent of the baseline.
     */
    'forbidden' => [
        'dirs'       => ['uploads'],
        'extensions' => ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'pht',
                         'phar', 'phps', 'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'sh', 'htaccess'],
        // .htaccess in uploads is allowed ONLY if it's the known no-exec guard,
        // so we exclude that exact file from the canary by relative path:
        'allow' => ['uploads/.htaccess'],
    ],

    /*
     * FULL-TREE new-file detection. Inventories EVERY file under the web root and
     * flags anything that appears after the baseline — the core defence against
     * "Slot Injection" / SEO-spam doorway pages, which drop new .html/.php files
     * (often in new directories) to abuse your domain's search ranking.
     *
     * Legitimate user uploads churn constantly, so a NEW *benign media* file in a
     * churn_dir is expected and ignored — but a NEW .html/.php/.htaccess there is
     * still flagged (that's a doorway/webshell, not an avatar).
     */
    'fulltree' => [
        'enabled' => true,
        'churn_dirs' => ['uploads'],
        'churn_benign_ext' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'ico',
                               'pdf', 'mp4', 'webm', 'mov', 'm4v'],
        // Extensions that are ALWAYS suspicious as new files anywhere (incl. churn dirs).
        'suspicious_ext' => ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'pht',
                             'phar', 'phps', 'html', 'htm', 'htaccess', 'js', 'xml',
                             'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'sh'],
        // Skip dev/tooling dirs from the sweep (absent on production anyway).
        'exclude' => [
            '.git/', 'node_modules/', 'vendor/', 'graphify-out/', '_brain/',
            '.obsidian/', '.claude/', '.claudian/', '.gitnexus/', 'reference/', 'docs/',
            'security/baseline.json', 'security/fim.log',
        ],
    ],

    /* Substrings; any watched path containing one of these is skipped. */
    'exclude' => [
        '/cache/', '/.git/', '/node_modules/', '/vendor/',
        'security/baseline.json', 'security/fim.log',
    ],
];
