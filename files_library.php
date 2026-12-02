<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// Files libraries: the rules a person's upload in api.php and an AI user's tools share.
//
// A files library is a directory carrying a `.filesfolder` marker. It holds arbitrary
// files and, below it, plain subfolders (no marker of their own). It is not wiki content:
// nothing in it is indexed, searched or rendered (see wiki_inside_files_library() in
// indexer.php). Loaded by indexer.php, so api.php, mcp.php and the cron runner all have it.

/** Marker file that makes a directory a files library. */
const WIKI_LIB_MARKER = '.filesfolder';

/**
 * A name of one path segment inside a library, or '' when it cannot be one: separators
 * and control characters are removed, and a dot-name is refused — it would be hidden from
 * the listing, and would let an upload replace the library's own marker or drop an
 * .htaccess.
 */
function wiki_lib_clean_name(string $name): string {
    $name = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', str_replace(['/', '\\'], '', $name)));
    return ($name === '' || $name[0] === '.') ? '' : $name;
}

/**
 * The files library $abs is in — $abs itself, or the nearest ancestor carrying the
 * marker, never above PAGES_DIR — or null when it is in none. Lexical, so it works for a
 * folder that does not exist yet; callers have already stripped `..`.
 */
function wiki_lib_root(string $abs): ?string {
    $root = rtrim(PAGES_DIR, '/');
    $dir  = rtrim($abs, '/');
    while ($dir !== '' && strlen($dir) > strlen($root) && strpos($dir . '/', $root . '/') === 0) {
        if (is_dir($dir) && is_file($dir . '/' . WIKI_LIB_MARKER)) return $dir;
        $parent = dirname($dir);
        if ($parent === $dir) break;
        $dir = $parent;
    }
    return null;
}

/**
 * A name in $dir that nothing has yet: `$name`, else `base (1).ext`, `base (2).ext` …
 * Uploads never overwrite — the convention page drops and the space merge use too.
 */
function wiki_lib_unique_name(string $dir, string $name): string {
    $final = $name;
    $base  = pathinfo($name, PATHINFO_FILENAME);
    $ext   = pathinfo($name, PATHINFO_EXTENSION);
    for ($n = 1; file_exists($dir . '/' . $final); $n++) {
        $final = $base . ' (' . $n . ')' . ($ext !== '' ? '.' . $ext : '');
    }
    return $final;
}

/** Where a person opens a file: getfile.php takes a PAGES_DIR-relative path. */
function wiki_lib_file_url(string $abs): string {
    $rel = ltrim(substr($abs, strlen(rtrim(PAGES_DIR, '/'))), '/');
    return 'getfile.php?path=' . rawurlencode($rel);
}

/** A file's type for a listing: from its extension, since the content is never read. */
function wiki_lib_mime(string $name): string {
    static $map = [
        'pdf' => 'application/pdf', 'txt' => 'text/plain', 'md' => 'text/markdown', 'csv' => 'text/csv',
        'json' => 'application/json', 'xml' => 'application/xml', 'html' => 'text/html', 'htm' => 'text/html',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'zip' => 'application/zip',
        'doc' => 'application/msword', 'xls' => 'application/vnd.ms-excel', 'ppt' => 'application/vnd.ms-powerpoint',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4', 'yaml' => 'application/yaml', 'yml' => 'application/yaml',
    ];
    return $map[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
}

/**
 * The files libraries in a Space, as Space-relative paths. A library is a leaf here as in
 * the tree: its subfolders are its own business, and dot-folders and `*.uploads` (a page's
 * attachments) are never looked into.
 */
function wiki_lib_find(string $space_dir, int $limit = 200): array {
    $base  = rtrim($space_dir, '/');
    $found = [];
    $walk  = function (string $dir, string $rel) use (&$walk, &$found, $limit): void {
        foreach (@scandir($dir) ?: [] as $e) {
            if (count($found) >= $limit) return;
            if ($e === '.' || $e === '..' || $e[0] === '.' || str_ends_with($e, '.uploads')) continue;
            $abs = $dir . '/' . $e;
            if (!is_dir($abs) || is_link($abs)) continue;
            $r = $rel === '' ? $e : $rel . '/' . $e;
            if (is_file($abs . '/' . WIKI_LIB_MARKER)) { $found[] = $r; continue; }
            $walk($abs, $r);
        }
    };
    $walk($base, '');
    sort($found, SORT_NATURAL | SORT_FLAG_CASE);
    return $found;
}
