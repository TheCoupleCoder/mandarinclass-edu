<?php
/**
 * Staging site (2026-12). The staging site runs the same code on the same
 * domain with its OWN database. It is marked by one line in its own
 * config/app.php (never uploaded from git):
 *
 *     define('APP_ENV', 'staging');
 *
 * Without that line the site is production and nothing here changes anything.
 *
 * On staging:
 *  - a "Staging" bar shows on every page;
 *  - send_email() sends nothing (logged as SKIPPED instead);
 *  - the Owner can load production data into the staging database
 *    (modules/admin/staging/index.php), either straight from the live
 *    database set up in config/staging.php (From / To), or from a .sql
 *    file downloaded from Backup.
 */

function app_is_staging(): bool
{
    return defined('APP_ENV') && strtolower((string)APP_ENV) === 'staging';
}

/** The thin bar shown at the top of every staging page. */
function staging_banner_html(): string
{
    if (!app_is_staging()) {
        return '';
    }
    return '<div style="position:sticky;top:0;z-index:10000;background:#b45309;color:#fff;text-align:center;'
        . 'padding:5px 12px;font-size:13px;font-weight:600;letter-spacing:.02em;">'
        . 'STAGING — test copy. Changes here do not touch the real portal, and no emails are sent.</div>';
}

/** Largest file PHP will accept in an upload here, in bytes. */
function staging_upload_limit(): int
{
    $toBytes = static function ($v): int {
        $v = trim((string)$v);
        if ($v === '') {
            return 0;
        }
        $n = (float)$v;
        switch (strtolower(substr($v, -1))) {
            case 'g': $n *= 1024;
            // no break
            case 'm': $n *= 1024;
            // no break
            case 'k': $n *= 1024;
        }
        return (int)$n;
    };
    $limits = array_filter([$toBytes(ini_get('upload_max_filesize')), $toBytes(ini_get('post_max_size'))]);
    return $limits ? min($limits) : 0;
}

/**
 * Reads a .sql file (plain or .gz) and hands each complete statement to
 * $onStatement. Understands quotes, backticks, backslash escapes, "-- " and
 * "#" line comments (dropped) and /* *\/ comments (kept, so MySQL's
 * /*!40101 ... *\/ lines from phpMyAdmin still run). Throws when the file
 * ends inside a quote or a statement, i.e. a cut-off download.
 */
function staging_read_sql(string $path, callable $onStatement): int
{
    $fh = @gzopen($path, 'rb');
    if (!$fh) {
        throw new RuntimeException('Could not open the uploaded file.');
    }
    $count = 0;
    $buf = '';
    $state = 'code';        // code | sq | dq | bt | line | block
    $atLineStart = true;
    $carry = '';
    try {
        while (!gzeof($fh)) {
            $chunk = $carry . gzread($fh, 1 << 20);
            $carry = '';
            $len = strlen($chunk);
            for ($i = 0; $i < $len; $i++) {
                $c = $chunk[$i];
                // Keep a lone backslash or comment opener for the next chunk.
                if ($i === $len - 1 && !gzeof($fh) && ($c === '\\' || $c === '-' || $c === '/' || $c === '*')) {
                    $carry = $c;
                    break;
                }
                switch ($state) {
                    case 'line':
                        if ($c === "\n") {
                            $state = 'code';
                            $atLineStart = true;
                        }
                        continue 2;
                    case 'block':
                        $buf .= $c;
                        if ($c === '*' && ($chunk[$i + 1] ?? '') === '/') {
                            $buf .= '/';
                            $i++;
                            $state = 'code';
                        }
                        continue 2;
                    case 'sq':
                    case 'dq':
                    case 'bt':
                        $buf .= $c;
                        if ($c === '\\' && $state !== 'bt') {
                            $buf .= $chunk[++$i] ?? '';
                        } elseif (($state === 'sq' && $c === "'") || ($state === 'dq' && $c === '"') || ($state === 'bt' && $c === '`')) {
                            $state = 'code';
                        }
                        continue 2;
                }
                // Plain SQL.
                if ($c === '#' || ($c === '-' && ($chunk[$i + 1] ?? '') === '-' && in_array($chunk[$i + 2] ?? "\n", [' ', "\t", "\n", "\r"], true))) {
                    $state = 'line';
                    continue;
                }
                if ($c === '/' && ($chunk[$i + 1] ?? '') === '*') {
                    $buf .= '/*';
                    $i++;
                    $state = 'block';
                    continue;
                }
                if ($c === "'") {
                    $state = 'sq';
                } elseif ($c === '"') {
                    $state = 'dq';
                } elseif ($c === '`') {
                    $state = 'bt';
                } elseif ($c === ';') {
                    $stmt = trim($buf);
                    $buf = '';
                    if ($stmt !== '') {
                        if (preg_match('/^DELIMITER\b/i', $stmt)) {
                            throw new RuntimeException('This file uses DELIMITER (stored procedures or triggers), which the staging import does not support.');
                        }
                        $onStatement($stmt);
                        $count++;
                    }
                    continue;
                }
                $atLineStart = ($c === "\n");
                $buf .= $c;
            }
        }
    } finally {
        gzclose($fh);
    }
    if ($state === 'sq' || $state === 'dq' || $state === 'bt' || $state === 'block') {
        throw new RuntimeException('The file ends in the middle of a value. It looks cut off; download the backup again.');
    }
    if (trim($buf) !== '') {
        throw new RuntimeException('The file ends in the middle of a statement. It looks cut off; download the backup again.');
    }
    return $count;
}

/**
 * Checks a file before anything is deleted: it must parse to the end, create
 * tables and contain the portal's users table. Returns [statements, tables, inserts].
 */
function staging_check_sql(string $path): array
{
    $tables = [];
    $inserts = 0;
    $n = staging_read_sql($path, function (string $s) use (&$tables, &$inserts) {
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $s, $m)) {
            $tables[strtolower($m[1])] = true;
        } elseif (preg_match('/^INSERT\s/i', $s)) {
            $inserts++;
        }
    });
    if (!$tables) {
        throw new RuntimeException('This file creates no tables. Use the .sql file from Backup on the live portal.');
    }
    foreach (['users', 'students', 'audit_logs'] as $must) {
        if (!isset($tables[$must])) {
            throw new RuntimeException('This file has no `' . $must . '` table, so it is not a backup of this portal.');
        }
    }
    return [$n, count($tables), $inserts];
}

/**
 * Empties THIS site's database and loads the file into it. Only ever runs on
 * a site marked as staging. Returns [statements, tables].
 */
function staging_import_sql(PDO $pdo, string $path): array
{
    if (!app_is_staging()) {
        throw new RuntimeException('This is not the staging site. Nothing was changed.');
    }
    @set_time_limit(0);
    @ignore_user_abort(true);

    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'");
    // Start clean, so tables the live portal no longer has don't linger.
    staging_empty_database($pdo);
    $tables = 0;
    $n = staging_read_sql($path, function (string $s) use ($pdo, &$tables) {
        if (preg_match('/^(CREATE|ALTER)\s+DATABASE\b|^USE\s/i', $s)) {
            return; // stay in this site's own database
        }
        $pdo->exec($s);
        if (preg_match('/^CREATE\s+TABLE/i', $s)) {
            $tables++;
        }
    });
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    return [$n, $tables];
}

/** `name` quoted for MySQL. */
function staging_qi(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/** Drops every table and view in the database $pdo is connected to. */
function staging_empty_database(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $t) {
        $kind = strtoupper((string)($t[1] ?? 'BASE TABLE')) === 'VIEW' ? 'VIEW' : 'TABLE';
        $pdo->exec('DROP ' . $kind . ' IF EXISTS ' . staging_qi((string)$t[0]));
    }
}

/* ---------------------------------------------------------------------------
 * Direct copy: live database -> staging database, set up in config/staging.php
 * (see config/staging.sample.php). Nothing is ever written to "from".
 * ------------------------------------------------------------------------- */

/**
 * The From / To settings. Returns null when config/staging.php is missing.
 * 'to' is null when its dbName is empty, meaning "this site's own database".
 */
function staging_config(): ?array
{
    $file = __DIR__ . '/../config/staging.php';
    if (!is_file($file)) {
        return null;
    }
    $cfg = require $file;
    if (!is_array($cfg)) {
        return null;
    }
    $clean = static function ($c): ?array {
        if (!is_array($c) || trim((string)($c['dbName'] ?? '')) === '') {
            return null;
        }
        return [
            'host'     => trim((string)($c['host'] ?? '')) ?: 'localhost',
            'dbName'   => trim((string)$c['dbName']),
            'username' => (string)($c['username'] ?? ''),
            'password' => (string)($c['password'] ?? ''),
        ];
    };
    return ['from' => $clean($cfg['from'] ?? null), 'to' => $clean($cfg['to'] ?? null)];
}

/** Opens a connection from a From / To block. Throws RuntimeException with a readable reason. */
function staging_connect(array $c, string $which): PDO
{
    try {
        $pdo = new PDO(
            'mysql:host=' . $c['host'] . ';dbname=' . $c['dbName'] . ';charset=utf8mb4',
            $c['username'],
            $c['password'],
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        return $pdo;
    } catch (PDOException $e) {
        throw new RuntimeException('Could not connect to the ' . $which . ' database "' . $c['dbName'] . '" on '
            . $c['host'] . ': ' . $e->getMessage() . ' Check config/staging.php.');
    }
}

/**
 * Which server + database a connection really points at, so "localhost" and
 * "127.0.0.1" for the same database are still seen as the same one.
 */
function staging_db_identity(PDO $pdo): string
{
    $r = $pdo->query('SELECT @@hostname AS h, @@port AS p, DATABASE() AS d')->fetch(PDO::FETCH_ASSOC);
    return strtolower($r['h'] . ':' . $r['p'] . '/' . $r['d']);
}

/** Tables and views of a database: ['tables' => [...], 'views' => [...]]. */
function staging_list_objects(PDO $pdo): array
{
    $out = ['tables' => [], 'views' => []];
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as $t) {
        $out[strtoupper((string)$t[1]) === 'VIEW' ? 'views' : 'tables'][] = (string)$t[0];
    }
    return $out;
}

/**
 * Empties "to" and copies every table (structure + rows) and view from
 * "from" into it. "from" is read inside one read-only snapshot, so the copy
 * is consistent even while the live portal is in use. Only runs on staging.
 * Returns ['tables' => n, 'views' => n, 'rows' => n].
 */
function staging_copy_database(PDO $from, PDO $to): array
{
    if (!app_is_staging()) {
        throw new RuntimeException('This is not the staging site. Nothing was changed.');
    }
    if (staging_db_identity($from) === staging_db_identity($to)) {
        throw new RuntimeException('From and To are the same database. Nothing was changed; check config/staging.php.');
    }
    @set_time_limit(0);
    @ignore_user_abort(true);

    // Read-only, consistent view of the live database.
    $from->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $from->exec('SET SESSION TRANSACTION READ ONLY');
    $from->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

    $objects = staging_list_objects($from);
    $have = array_flip(array_map('strtolower', $objects['tables']));
    foreach (['users', 'students', 'audit_logs'] as $must) {
        if (!isset($have[$must])) {
            $from->exec('ROLLBACK');
            throw new RuntimeException('The From database has no `' . $must . '` table, so it is not the portal database. Nothing was changed.');
        }
    }

    $to->exec('SET FOREIGN_KEY_CHECKS = 0');
    $to->exec('SET UNIQUE_CHECKS = 0');
    $to->exec("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'");
    staging_empty_database($to);

    $rows = 0;
    foreach ($objects['tables'] as $table) {
        $create = $from->query('SHOW CREATE TABLE ' . staging_qi($table))->fetch(PDO::FETCH_NUM)[1];
        $to->exec($create);

        // Generated columns can't be inserted into; copy the others.
        $cols = [];
        foreach ($from->query('SHOW COLUMNS FROM ' . staging_qi($table))->fetchAll(PDO::FETCH_ASSOC) as $c) {
            if (stripos((string)$c['Extra'], 'GENERATED') === false) {
                $cols[] = (string)$c['Field'];
            }
        }
        if (!$cols) {
            continue;
        }
        $colSql = implode(',', array_map('staging_qi', $cols));
        $head = 'INSERT INTO ' . staging_qi($table) . ' (' . $colSql . ') VALUES ';

        // Stream rows instead of loading the whole table into memory.
        $from->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $st = $from->query('SELECT ' . $colSql . ' FROM ' . staging_qi($table));
        $batch = [];
        $bytes = 0;
        while (($r = $st->fetch(PDO::FETCH_NUM)) !== false) {
            $vals = [];
            foreach ($r as $v) {
                $vals[] = $v === null ? 'NULL' : $to->quote((string)$v);
            }
            $line = '(' . implode(',', $vals) . ')';
            $batch[] = $line;
            $bytes += strlen($line);
            $rows++;
            // Stay well under max_allowed_packet (1 MB on a default XAMPP).
            if ($bytes > 400000 || count($batch) >= 1000) {
                $to->exec($head . implode(',', $batch));
                $batch = [];
                $bytes = 0;
            }
        }
        $st->closeCursor();
        $from->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        if ($batch) {
            $to->exec($head . implode(',', $batch));
        }
    }

    // Views last, without the live DEFINER (that user may not exist here).
    // A view can use another view, so retry the ones that fail.
    $pending = $objects['views'];
    $views = 0;
    $lastError = '';
    for ($pass = 0; $pending && $pass < 5; $pass++) {
        $left = [];
        foreach ($pending as $view) {
            $sql = $from->query('SHOW CREATE VIEW ' . staging_qi($view))->fetch(PDO::FETCH_NUM)[1];
            $sql = preg_replace('/\sDEFINER=`[^`]*`@`[^`]*`/', '', $sql);
            $sql = preg_replace('/\sSQL SECURITY DEFINER/', '', $sql);
            try {
                $to->exec($sql);
                $views++;
            } catch (PDOException $e) {
                $left[] = $view;
                $lastError = $e->getMessage();
            }
        }
        $pending = $left;
    }
    $from->exec('COMMIT');
    $to->exec('SET UNIQUE_CHECKS = 1');
    $to->exec('SET FOREIGN_KEY_CHECKS = 1');
    if ($pending) {
        throw new RuntimeException('All tables were copied, but these views could not be created: '
            . implode(', ', $pending) . ' (' . $lastError . ').');
    }
    return ['tables' => count($objects['tables']), 'views' => $views, 'rows' => $rows];
}
