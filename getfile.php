<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
// =================================================================
// PHP WIKI - SECURE FILE GATEWAY
// =================================================================

require_once 'config.php';
require_once 'service_auth.php';   // actor_spaces_filter(), wiki_path_space()
require_once 'remember_me.php';

session_start();
wiki_remember_restore();

// Who is asking: the signed-in person, or — with no session — an AI user's or API account's
// service token (`Authorization: Bearer wk_…`). A token can already read and write every page
// it may reach through api.php and mcp.php; refusing it the same pages' attachments protected
// nothing and left a script unable to fetch an image it could see linked. A switched-off AI
// user's token is refused by resolve_service_token_auth() itself.
$token_actor = null;
if (AUTHENTICATION_ENABLED && !isset($_SESSION['user'])) {
    $token_actor = resolve_service_token_auth();
    if (!$token_actor) {
        header("HTTP/1.1 401 Unauthorized");
        echo "Authentication Required";
        exit;
    }
    // "Pause all AI users" holds here as it does in api.php.
    if (!empty($token_actor['is_ai']) && wiki_ai_paused()) {
        header("HTTP/1.1 503 Service Unavailable");
        echo wiki_ai_paused_text();
        exit;
    }
    // So does the REST switch: an AI user's token fetches files here only when allowed
    // (wiki_fetch_file on mcp.php is its way to a library file otherwise).
    if (!wiki_ai_rest_allowed($token_actor)) {
        header("HTTP/1.1 403 Forbidden");
        echo wiki_ai_rest_refused_text();
        exit;
    }
}

// Which Spaces this reader may see — the same rule as api.php: the session user's grant, or
// the token's own. With authentication off there is one local user and no restriction.
$allowed_spaces = AUTHENTICATION_ENABLED
    ? ($token_actor
        ? actor_spaces_filter($token_actor['role'] ?? 'reader', $token_actor)
        : actor_spaces_filter($_SESSION['user']['role'] ?? 'reader', null))
    : null;

function deny_403() {
    header("HTTP/1.1 403 Forbidden");
    echo "Access Denied";
    exit;
}


if (isset($_GET['path'])) {
    $requested_path = $_GET['path'];

    // --- CRUCIAL SECURITY CHECK ---
    // This prevents directory traversal attacks (e.g., ../../secret.txt)

    // 1. Get the absolute, canonical path of the allowed base directory.
    //    If a space param is provided, scope to PAGES_DIR/<space>.
    $base_path = realpath(PAGES_DIR);
    $_sp = trim($_GET['space'] ?? '');
    if ($_sp !== '') {
        $_sp_safe = basename($_sp);
        // Dot-prefixed names are not Spaces. Without this, ?space=.git serves the content
        // repository's internals — including remote URLs with credentials in them. api.php
        // has refused these since it grew Spaces; this gateway never did.
        if ($_sp_safe === '' || $_sp_safe[0] === '.') deny_403();
        $_sp_candidate = PAGES_DIR . '/' . $_sp_safe;
        if (is_dir($_sp_candidate)) {
            $base_path = realpath($_sp_candidate);
        }
    }

    // 2. Construct the full path to the requested file.
    $full_path = $base_path . '/' . $requested_path;

    // 3. Get the absolute, canonical path of the requested file.
    $real_file_path = realpath($full_path);

    // 4. Check the resolved file is really inside the base directory. The trailing
    //    separator matters: without it a base of "…/Alpha" also matches "…/Alpha2/leak",
    //    a different Space one directory up.
    $base_prefix = rtrim($base_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($real_file_path === false || strpos($real_file_path, $base_prefix) !== 0) {
        deny_403();
    }

    // 5. …and that the reader is allowed the Space it landed in. This is asked of the
    //    *resolved path*, not of the ?space= parameter, because the parameter is optional:
    //    with no space the base is PAGES_DIR and "Bravo/notes.md.uploads/plan.txt" reaches
    //    Bravo without ever naming it. Checking the parameter alone would leave that open.
    if (!wiki_space_allowed($allowed_spaces, wiki_path_space($real_file_path))) {
        deny_403();
    }

    // 6. No dot-folder or dot-file anywhere below the base. Step 1 refuses a dot-prefixed
    //    *Space*, but `path=.git/config` with no Space — or inside a Space that is its own
    //    repository — served git's internals, remote URLs with credentials included. Nothing
    //    the wiki serves lives under a dot-name (attachments are `Page.md.uploads/`).
    foreach (explode(DIRECTORY_SEPARATOR, substr($real_file_path, strlen($base_prefix))) as $seg) {
        if ($seg !== '' && $seg[0] === '.') deny_403();
    }

    if (is_file($real_file_path)) {
        $mime = mime_content_type($real_file_path) ?: 'application/octet-stream';
        $name = basename($real_file_path);

        // `download=1` is the files library's Download action: save, whatever the type.
        // Without it the browser shows what it can and downloads the rest (Open).
        $disposition = !empty($_GET['download']) ? 'attachment' : 'inline';
        // The name is user-chosen, so it is never pasted into the header raw: a `"` or a
        // line break would end the header early. An ASCII fallback, plus RFC 5987 for the
        // real name.
        $ascii = preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $name);
        $size = filesize($real_file_path);
        // Nothing below writes to the session, and a file can take minutes to stream — a
        // video in the files library's viewer above all. PHP's session lock would hold
        // every other request from this person (the app's own polls included) until it
        // finished.
        session_write_close();

        // One byte range (`Range: bytes=a-b`, `a-`, `-n`), which is what a <video> asks for
        // to seek, and what Safari needs to play a video at all. Anything else — several
        // ranges, a malformed header — gets the whole file, which the RFC allows.
        $start = 0; $end = $size - 1; $partial = false;
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim((string)($_SERVER['HTTP_RANGE'] ?? '')), $rm) && ($rm[1] !== '' || $rm[2] !== '')) {
            if ($rm[1] === '') {                       // the last n bytes
                $start = max(0, $size - (int)$rm[2]);
            } else {
                $start = (int)$rm[1];
                if ($rm[2] !== '') $end = min($end, (int)$rm[2]);
            }
            if ($start > $end || $start >= $size) {
                header('HTTP/1.1 416 Range Not Satisfiable');
                header('Content-Range: bytes */' . $size);
                exit;
            }
            $partial = true;
        }

        header('Content-Type: ' . $mime);
        header('Content-Disposition: ' . $disposition . '; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Accept-Ranges: bytes');
        if ($partial) {
            header('HTTP/1.1 206 Partial Content');
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        header('Content-Length: ' . ($end - $start + 1));
        header('X-Content-Type-Options: nosniff');
        // A document the browser would *run* — HTML, SVG, XML — is opened in a sandbox, as
        // an opaque origin with scripts off. Shown inline unsandboxed, an uploaded file
        // would run with this wiki's session. Only these types: Chrome's PDF viewer refuses
        // to render under `sandbox`, and an <img> embed ignores the header anyway.
        if ($disposition === 'inline' && preg_match('#^(text/html|application/xhtml\+xml|image/svg\+xml|text/xml|application/xml)#i', $mime)) {
            header('Content-Security-Policy: sandbox');
        }
        
        if (!$partial) { readfile($real_file_path); exit; }
        $fh = fopen($real_file_path, 'rb');
        fseek($fh, $start);
        for ($left = $end - $start + 1; $left > 0 && !feof($fh); $left -= strlen($chunk)) {
            $chunk = fread($fh, min(1 << 20, $left));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            flush();
        }
        fclose($fh);
        exit;
    }
}

// If the path is missing or the file doesn't exist, return a 404 error.
header("HTTP/1.1 404 Not Found");
echo "File Not Found";
exit;
