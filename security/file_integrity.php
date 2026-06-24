<?php
/**
 * File Integrity Monitor — engine.
 *
 * Pure functions: collect the watched files, hash them into a snapshot, persist
 * a baseline, and diff a fresh snapshot against it. No side effects on include;
 * no email/logging here (that lives in fim-scan.php).
 */

/** Absolute path to the project root (parent of security/). */
function fim_root(): string
{
    return dirname(__DIR__);
}

/** True if $relPath matches any of the exclude substrings. */
function fim_is_excluded(string $relPath, array $cfg): bool
{
    $needle = str_replace('\\', '/', $relPath);
    foreach ($cfg['exclude'] ?? [] as $frag) {
        if (strpos($needle, $frag) !== false) {
            return true;
        }
    }
    return false;
}

/** Normalise an absolute path to a forward-slash path relative to the root. */
function fim_rel(string $absPath): string
{
    $root = str_replace('\\', '/', fim_root());
    $abs  = str_replace('\\', '/', $absPath);
    if (strpos($abs, $root) === 0) {
        return ltrim(substr($abs, strlen($root)), '/');
    }
    return $abs;
}

/**
 * Build the list of relative file paths to hash, from watch_dirs (recursive,
 * pattern-filtered) and watch_files.
 */
function fim_collect_files(array $cfg): array
{
    $root  = fim_root();
    $found = [];

    // Recursive directory watches.
    foreach ($cfg['watch_dirs'] ?? [] as $dir => $patterns) {
        $base = $root . '/' . $dir;
        if (!is_dir($base)) {
            continue;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }
            $name = $fileInfo->getFilename();
            $rel  = fim_rel($fileInfo->getPathname());
            if (fim_is_excluded($rel, $cfg)) {
                continue;
            }
            foreach ((array)$patterns as $pat) {
                if (fnmatch($pat, $name)) {
                    $found[$rel] = true;
                    break;
                }
            }
        }
    }

    // Individual files.
    foreach ($cfg['watch_files'] ?? [] as $rel) {
        $abs = $root . '/' . $rel;
        if (is_file($abs) && !fim_is_excluded($rel, $cfg)) {
            $found[fim_rel($abs)] = true;
        }
    }

    $list = array_keys($found);
    sort($list);
    return $list;
}

/**
 * Hash one file. Returns ['hash','size','mtime'] or null if unreadable / skipped.
 * When $maxBytes > 0, files larger than it are skipped WITHOUT being read, so a
 * huge file never costs scan time or memory (it's still tracked by path elsewhere).
 */
function fim_hash_file(string $absPath, string $algo, int $maxBytes = 0): ?array
{
    if (!is_readable($absPath)) {
        return null;
    }
    $size = filesize($absPath);
    if ($maxBytes > 0 && ($size === false || $size > $maxBytes)) {
        return null; // oversized — skip hashing (checked before any read)
    }
    $hash = @hash_file($algo, $absPath);
    if ($hash === false) {
        return null;
    }
    return [
        'hash'  => $hash,
        'size'  => $size,
        'mtime' => filemtime($absPath),
    ];
}

/** Build a snapshot: key => ['hash','size','mtime'] (key may be 'label::rel' for extra roots). */
function fim_snapshot(array $cfg): array
{
    $algo = $cfg['algo'] ?? 'sha256';
    $max  = (int)($cfg['max_hash_bytes'] ?? 0);
    $snap = [];

    // Primary app: the configured watch_dirs / watch_files.
    foreach (fim_collect_files($cfg) as $rel) {
        $info = fim_hash_file(fim_root() . '/' . $rel, $algo, $max);
        if ($info !== null) {
            $snap[$rel] = $info;
        }
    }

    // Hashed extra roots (e.g. V2 with 'hash' => true): full modified/missing
    // detection there too, restricted to code/markup extensions so media churn
    // doesn't create noise.
    foreach (fim_hashed_roots($cfg) as $label => $meta) {
        foreach (fim_collect_hashed_files($label, $meta['path'], $meta['ext'], $cfg) as $key => $abs) {
            $info = fim_hash_file($abs, $algo, $max);
            if ($info !== null) {
                $snap[$key] = $info;
            }
        }
    }

    return $snap;
}

/**
 * The set of roots to scan: '' => the primary project root, plus any configured
 * extra_roots (e.g. a second site under "V2"). Each extra root may be an absolute
 * path or a path relative to the project root; non-existent dirs are skipped.
 * Returns label => absolute-root-path  (label '' = primary, no key prefix).
 */
function fim_roots(array $cfg): array
{
    $roots = ['' => str_replace('\\', '/', fim_root())];
    foreach (($cfg['extra_roots'] ?? []) as $label => $def) {
        $label = trim((string)$label);
        if ($label === '' || strpos($label, '::') !== false) {
            continue; // a clean, unique label is required
        }
        // A root may be a plain path string, or ['path' => ..., 'hash' => bool, ...].
        $path = is_array($def) ? ($def['path'] ?? '') : $def;
        $resolved = is_dir($path)
            ? $path
            : (is_dir(fim_root() . '/' . $path) ? fim_root() . '/' . $path : null);
        if ($resolved !== null) {
            $roots[$label] = rtrim(str_replace('\\', '/', $resolved), '/');
        }
    }
    return $roots;
}

/**
 * Extra roots marked 'hash' => true — these also get hash-based modified/missing
 * detection (not just new-file). Returns label => ['path' => ..., 'ext' => [...]].
 * Defaults to code/markup extensions so the target app's media uploads (which
 * legitimately churn) aren't hashed and don't cause false "modified" alerts.
 */
function fim_hashed_roots(array $cfg): array
{
    $defaultExt = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'pht', 'phar',
                   'html', 'htm', 'js', 'css', 'json', 'xml', 'htaccess',
                   'twig', 'tpl', 'inc', 'env', 'ini'];
    $resolved = fim_roots($cfg);
    $out = [];

    foreach (($cfg['extra_roots'] ?? []) as $label => $def) {
        $label = trim((string)$label);
        if (!is_array($def) || empty($def['hash']) || !isset($resolved[$label])) {
            continue;
        }
        $ext = $def['hash_ext'] ?? $cfg['extra_hash_ext'] ?? $defaultExt;
        $out[$label] = ['path' => $resolved[$label], 'ext' => array_map('strtolower', $ext)];
    }
    return $out;
}

/** Walk a root and return [key => absPath] for files whose extension is in $exts. */
function fim_collect_hashed_files(string $label, string $rootPath, array $exts, array $cfg): array
{
    $excludes = $cfg['fulltree']['exclude'] ?? [];
    $out = [];

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootPath, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $key  = fim_key($fileInfo->getPathname(), $label, $rootPath);
        $keyN = str_replace('\\', '/', $key);
        $skip = false;
        foreach ($excludes as $frag) {
            if (strpos($keyN, $frag) !== false) {
                $skip = true;
                break;
            }
        }
        if ($skip) {
            continue;
        }
        // extension match (handle dotfiles like ".htaccess"/".env" too)
        $name = strtolower($fileInfo->getFilename());
        $ext  = strtolower($fileInfo->getExtension());
        if ($ext === '' && $name !== '' && $name[0] === '.') {
            $ext = ltrim($name, '.');
        }
        if (in_array($ext, $exts, true)) {
            $out[$key] = $fileInfo->getPathname();
        }
    }
    return $out;
}

/** A file's key: 'sub/file' under the primary root, 'label::sub/file' under an extra root. */
function fim_key(string $absPath, string $label, string $rootPath): string
{
    $abs = str_replace('\\', '/', $absPath);
    $rel = ltrim(substr($abs, strlen($rootPath)), '/');
    return $label === '' ? $rel : $label . '::' . $rel;
}

/** The within-root relative part of a key (strips any 'label::' prefix). */
function fim_key_rel(string $key): string
{
    $pos = strpos($key, '::');
    return $pos === false ? $key : substr($key, $pos + 2);
}

/**
 * Canary scan: any forbidden script file under the forbidden dirs, across ALL
 * roots (primary + extra_roots). Returns a list of keys (empty = clean).
 */
function fim_scan_forbidden(array $cfg): array
{
    $rules = $cfg['forbidden'] ?? [];
    $exts  = array_map('strtolower', $rules['extensions'] ?? []);
    $allow = array_flip($rules['allow'] ?? []);
    $hits  = [];

    foreach (fim_roots($cfg) as $label => $rootPath) {
        foreach ($rules['dirs'] ?? [] as $dir) {
            $base = $rootPath . '/' . $dir;
            if (!is_dir($base)) {
                continue;
            }
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $fileInfo) {
                if (!$fileInfo->isFile()) {
                    continue;
                }
                $key = fim_key($fileInfo->getPathname(), $label, $rootPath);
                if (isset($allow[$key]) || isset($allow[fim_key_rel($key)])) {
                    continue;
                }
                // extension check (handle dotfiles like ".htaccess" too)
                $name = strtolower($fileInfo->getFilename());
                $ext  = strtolower($fileInfo->getExtension());
                $isDotFile = ($name !== '' && $name[0] === '.' && $ext === '');
                $checkExt  = $isDotFile ? ltrim($name, '.') : $ext;
                if (in_array($checkExt, $exts, true)) {
                    $hits[] = $key;
                }
            }
        }
    }
    sort($hits);
    return $hits;
}

/**
 * FULL-TREE inventory: every file path under the web root (relative), minus the
 * fulltree excludes. Paths only — no hashing — so it's cheap and upload churn
 * doesn't thrash it. Used to detect brand-new files appearing anywhere.
 */
function fim_full_inventory(array $cfg): array
{
    $excludes = $cfg['fulltree']['exclude'] ?? [];
    $paths    = [];

    foreach (fim_roots($cfg) as $label => $rootPath) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootPath, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($it as $fileInfo) {
            if (!$fileInfo->isFile()) {
                continue;
            }
            $key  = fim_key($fileInfo->getPathname(), $label, $rootPath);
            $keyN = str_replace('\\', '/', $key);
            $skip = false;
            foreach ($excludes as $frag) {
                if (strpos($keyN, $frag) !== false) {
                    $skip = true;
                    break;
                }
            }
            if (!$skip) {
                $paths[$key] = true;
            }
        }
    }
    $list = array_keys($paths);
    sort($list);
    return $list;
}

/**
 * Given the baseline inventory and a fresh one, return the new paths — filtered
 * so that expected upload churn (benign media inside churn_dirs) is ignored, but
 * any new script/markup file (doorway page, webshell, rogue .htaccess) is kept.
 */
function fim_inventory_new(array $baselineInv, array $currentInv, array $cfg): array
{
    $base      = array_flip($baselineInv);
    $churnDirs = $cfg['fulltree']['churn_dirs'] ?? [];
    $benign    = array_map('strtolower', $cfg['fulltree']['churn_benign_ext'] ?? []);
    $new       = [];

    foreach ($currentInv as $key) {
        if (isset($base[$key])) {
            continue; // already known
        }
        // Churn matching uses the within-root path (so 'uploads' matches under
        // both the primary root and an extra root like 'v2::uploads/...').
        $rel = str_replace('\\', '/', fim_key_rel($key));

        $inChurn = false;
        foreach ($churnDirs as $d) {
            if (strpos($rel, rtrim($d, '/') . '/') === 0) {
                $inChurn = true;
                break;
            }
        }
        if ($inChurn) {
            $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
            if (in_array($ext, $benign, true)) {
                continue;
            }
        }
        $new[] = $key;
    }
    sort($new);
    return $new;
}

/** True if a path's extension is one of the "always suspicious" types. */
function fim_is_suspicious_ext(string $rel, array $cfg): bool
{
    $susp = array_map('strtolower', $cfg['fulltree']['suspicious_ext'] ?? []);
    $name = strtolower(basename($rel));
    $ext  = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    if ($ext === '' && $name !== '' && $name[0] === '.') {
        $ext = ltrim($name, '.'); // dotfiles like .htaccess
    }
    return in_array($ext, $susp, true);
}

/** Load the saved baseline, or null if none exists / unreadable. */
function fim_load_baseline(array $cfg): ?array
{
    $path = $cfg['baseline_file'];
    if (!is_file($path)) {
        return null;
    }
    $json = @file_get_contents($path);
    if ($json === false) {
        return null;
    }
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

/** Persist a baseline (snapshot + optional full-tree inventory). Returns true on success. */
function fim_save_baseline(array $cfg, array $snapshot, ?array $inventory = null): bool
{
    $payload = [
        'created_at' => date('c'),
        'algo'       => $cfg['algo'] ?? 'sha256',
        'count'      => count($snapshot),
        'files'      => $snapshot,
    ];
    if ($inventory !== null) {
        $payload['inventory']       = $inventory;
        $payload['inventory_count'] = count($inventory);
    }
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $ok = @file_put_contents($cfg['baseline_file'], $json, LOCK_EX) !== false;
    if ($ok) {
        @chmod($cfg['baseline_file'], 0600);
    }
    return $ok;
}

/**
 * Diff a fresh snapshot against the baseline's file map.
 * Returns ['modified'=>[rel=>['from','to']], 'new'=>[rel], 'missing'=>[rel]].
 */
function fim_diff(array $baselineFiles, array $current): array
{
    $modified = [];
    $new      = [];
    $missing  = [];

    foreach ($current as $rel => $info) {
        if (!isset($baselineFiles[$rel])) {
            $new[] = $rel;
        } elseif ($baselineFiles[$rel]['hash'] !== $info['hash']) {
            $modified[$rel] = [
                'from' => substr($baselineFiles[$rel]['hash'], 0, 12),
                'to'   => substr($info['hash'], 0, 12),
                'mtime'=> date('Y-m-d H:i:s', $info['mtime']),
            ];
        }
    }
    foreach ($baselineFiles as $rel => $info) {
        if (!isset($current[$rel])) {
            $missing[] = $rel;
        }
    }

    sort($new);
    sort($missing);
    return ['modified' => $modified, 'new' => $new, 'missing' => $missing];
}
