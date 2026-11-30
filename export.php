<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
require_once 'config.php';
require_once 'service_auth.php';   // actor_spaces_filter(), wiki_path_space()
require_once 'remember_me.php';
require_once __DIR__ . '/lists.php';   // lookup fields export as their targets' titles
session_start();
wiki_remember_restore();

// If authentication is enabled and no user is in the session, deny access.
if (AUTHENTICATION_ENABLED && !isset($_SESSION['user'])) {
    header("HTTP/1.1 401 Unauthorized");
    echo "Authentication Required";
    exit;
}

if (!isset($_GET['path']) || !isset($_GET['format'])) {
    header("HTTP/1.1 400 Bad Request");
    echo "Missing required parameters.";
    exit;
}

$requested_path = $_GET['path'];
$format = strtolower($_GET['format']);

// Basic path sanitization
$sanitized_path = str_replace('..', '', $requested_path);

// Resolve against PAGES_DIR, and against the Space when one is named. This used to be a
// hardcoded relative 'pages/', which is only the content directory on an install that
// happens to keep it inside the web root — everywhere else this endpoint 404s. It also
// meant any .list in any Space was one `path` away, with no ACL between.
$base_dir = rtrim(PAGES_DIR, '/');
$_sp = trim($_GET['space'] ?? '');
if ($_sp !== '') {
    $_sp_safe = basename($_sp);
    if ($_sp_safe === '' || $_sp_safe[0] === '.') {
        header("HTTP/1.1 403 Forbidden");
        echo "Access Denied";
        exit;
    }
    if (is_dir($base_dir . '/' . $_sp_safe)) $base_dir .= '/' . $_sp_safe;
}
$full_path = $base_dir . '/' . ltrim($sanitized_path, '/');

if (!file_exists($full_path) || pathinfo($full_path, PATHINFO_EXTENSION) !== 'list') {
    header("HTTP/1.1 404 Not Found");
    echo "List file not found.";
    exit;
}

// Same rule as api.php and getfile.php: the Space is decided by the resolved path, not by
// the parameter, so a path that reaches into a Space without naming it is still caught.
$allowed_spaces = AUTHENTICATION_ENABLED
    ? actor_spaces_filter($_SESSION['user']['role'] ?? 'reader', null)
    : null;
if (!wiki_space_allowed($allowed_spaces, wiki_path_space(realpath($full_path)))) {
    header("HTTP/1.1 403 Forbidden");
    echo "Access Denied";
    exit;
}

$json_content = file_get_contents($full_path);
$list_data = json_decode($json_content, true);
// Every value as the text it shows — a lookup's titles rather than its item ids, resolved
// in this Space only.
$list_raw  = is_array($list_data) ? $list_data : [];
$list_data = wiki_list_flatten($list_raw, $base_dir);
$items = $list_data['items'] ?? [];
$columns = $list_data['columns'] ?? [];
$filename_base = basename($sanitized_path, '.list');

// --- Export Logic ---

switch ($format) {
    case 'csv':
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $filename_base . '.csv"');
        
        $output = fopen('php://output', 'w');
        
        // Headers
        // The items' comments as a last column, when any item has some (lists.php).
        $raw_by_id = [];
        foreach (($list_raw['items'] ?? []) as $raw_item) if (isset($raw_item['id'])) $raw_by_id[(string)$raw_item['id']] = $raw_item;
        $with_comments = false;
        foreach ($raw_by_id as $raw_item) if (wiki_list_comment_entries($raw_item[WIKI_LIST_COMMENTS] ?? null)) { $with_comments = true; break; }
        $headers = array_map(function($col) { return $col['name']; }, $columns);
        if ($with_comments) $headers[] = 'Comments';
        // Who created and last changed each item, when the list tracks it (lists.php).
        $with_tracking = wiki_list_tracking_on($list_raw);
        if ($with_tracking) array_push($headers, 'Created', 'Created by', 'Modified', 'Modified by');
        fputcsv($output, $headers);
        
        // Rows
        foreach ($items as $item) {
            $row = [];
            foreach ($columns as $col) {
                $row[] = $item[$col['id']] ?? '';
            }
            if ($with_comments) $row[] = wiki_list_comments_text($raw_by_id[(string)($item['id'] ?? '')] ?? []);
            if ($with_tracking) {
                $ri = $raw_by_id[(string)($item['id'] ?? '')] ?? [];
                foreach (['created', 'updated'] as $k) {
                    $row[] = is_string($ri['_' . $k] ?? null) ? wiki_list_comment_time($ri['_' . $k]) : '';
                    $row[] = (string)($ri['_' . $k . 'By']['name'] ?? '');
                }
            }
            fputcsv($output, $row);
        }
        fclose($output);
        break;

    case 'xml':
        header('Content-Type: application/xml; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename_base . '.xml"');
        
        // A Group of fields is written as nested elements; see wiki_list_xml().
        echo wiki_list_xml($list_raw, $list_data);
        break;

    default:
        header("HTTP/1.1 400 Bad Request");
        echo "Invalid format specified.";
        break;
}

exit;