<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
require_once 'config.php';
require_once 'mailer.php';
require_once 'remember_me.php';
require_once __DIR__ . '/maps.php';   // window.WIKI_MAPS below
require_once __DIR__ . '/setup.php';  // window.WIKI_SETUP_AUTOSHOW below
session_start();
wiki_remember_restore();

// Anonymous access: allow unauthenticated visitors as readers when the option is enabled.
$isAnonymous = AUTHENTICATION_ENABLED && defined('ANONYMOUS_ACCESS_ENABLED') && ANONYMOUS_ACCESS_ENABLED && !isset($_SESSION['user']);

if (AUTHENTICATION_ENABLED && !$isAnonymous && !isset($_SESSION['user'])) {
    $_SESSION['login_redirect'] = $_SERVER['REQUEST_URI'];
    header('Location: login.php');
    exit;
}

$userRole     = $isAnonymous ? 'reader' : ((AUTHENTICATION_ENABLED && isset($_SESSION['user'])) ? ($_SESSION['user']['role']  ?? 'editor') : 'admin');
// Font and the two sizes (accounts.php → wiki_display_prefs); defaults without a session.
$userDisplay  = wiki_display_prefs((AUTHENTICATION_ENABLED && isset($_SESSION['user'])) ? $_SESSION['user'] : null);
$userFont     = $userDisplay['font'];
$mailConfigured = is_mail_configured() ? '1' : '0';
$currentUserUid  = (AUTHENTICATION_ENABLED && isset($_SESSION['user'])) ? (int)($_SESSION['user']['uid'] ?? 0) : 0;
$currentUserName = (AUTHENTICATION_ENABLED && isset($_SESSION['user'])) ? htmlspecialchars($_SESSION['user']['name'] ?? '') : '';
// The setup checklist opens by itself only for an administrator, and only while something is left (setup.php).
$setupAutoshow = $userRole === 'admin' && !$isAnonymous && wiki_setup_autoshow();
?>
<!DOCTYPE html>
<html lang="en" data-font="<?php echo htmlspecialchars($userFont); ?>" style="--ui-scale:<?php echo $userDisplay['ui'] / 100; ?>;--text-scale:<?php echo $userDisplay['text'] / 100; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo APP_TITLE; ?></title>
    
    <link rel="icon" type="image/x-icon" href="favicon.ico">
    <link rel="stylesheet" href="styles.css?v=<?php echo filemtime(__DIR__ . '/styles.css'); ?>">

    <?php
    // Cache-busting for ES modules: build an import map that versions every JS
    // file under modules/ by its mtime. script.js gets ?v via its <script src>,
    // but its imports (and their nested imports) are hardcoded relative paths
    // with no version — so edited modules would otherwise be served stale.
    // Import-map matching resolves specifiers to absolute URLs before comparing,
    // so both './modules/...' (from script.js) and '../core/...' (nested) match
    // these keys. Static and dynamic import() are both covered.
    $moduleImports = [];
    $rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/modules', FilesystemIterator::SKIP_DOTS));
    foreach ($rii as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'js') continue;
        $rel = str_replace('\\', '/', substr($file->getPathname(), strlen(__DIR__) + 1)); // modules/core/icons.js
        $moduleImports['./' . $rel] = './' . $rel . '?v=' . $file->getMTime();
    }
    ?>
    <script type="importmap"><?php echo json_encode(['imports' => $moduleImports], JSON_UNESCAPED_SLASHES); ?></script>
</head>
<body class="<?php echo $userRole === 'commenter' ? 'role-reader role-commenter' : 'role-' . htmlspecialchars($userRole); ?>" data-mail-configured="<?php echo $mailConfigured; ?>" data-user-uid="<?php echo $currentUserUid; ?>" data-user-name="<?php echo $currentUserName; ?>">

    <?php if (defined('ENVIRONMENT') && ENVIRONMENT !== 'production'): ?>
    <div class="env-banner env-banner-<?php echo htmlspecialchars(ENVIRONMENT); ?>">
        <?php echo strtoupper(htmlspecialchars(ENVIRONMENT)); ?> <span data-i18n="env.banner">ENVIRONMENT — changes here are not live</span>
    </div>
    <?php endif; ?>

    <div class="app-container">
        <div id="toc-panel" class="toc-panel">
            <div class="toc-panel-header">
                <span class="toc-panel-title" data-i18n="toc.panel-title">Contents</span>
                <button id="toc-panel-close-btn" class="toc-panel-close-btn">&times;</button>
            </div>
            <nav id="toc-panel-nav" class="toc-panel-nav"></nav>
        </div>
        <div id="page-chat-panel" class="page-chat-panel">
            <div class="pc-panel-header">
                <span class="pc-panel-title" id="pc-panel-title" data-i18n="page-chat.panel-title">Page Chat</span>
                <span class="pc-panel-actions">
                    <button id="pc-purge-btn" class="pc-panel-btn" type="button" aria-haspopup="menu" aria-expanded="false" data-i18n-title="page-chat.purge-btn" title="Purge messages">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 20H8l-4.3-4.3a1 1 0 0 1 0-1.4l10-10a1 1 0 0 1 1.4 0l5.6 5.6a1 1 0 0 1 0 1.4L12.4 20"/><line x1="8.5" y1="9.5" x2="14.5" y2="15.5"/></svg>
                    </button>
                    <div id="pc-purge-menu" class="file-actions-menu pc-purge-menu hidden" role="menu"></div>
                    <button id="pc-delete-btn" class="pc-panel-btn pc-delete-btn" data-i18n-title="page-chat.delete-btn" title="Delete page chat">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6"/><path d="M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                    </button>
                    <button id="pc-expand-btn" class="pc-panel-btn" data-i18n-title="page-chat.expand-btn" title="Open as a page">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/><path d="M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"/></svg>
                    </button>
                    <button id="pc-close-btn" class="pc-close-btn" title="Close">&times;</button>
                </span>
            </div>
            <div id="pc-messages" class="pc-messages"></div>
        </div>
        <aside class="sidebar">
            <button id="sidebar-toggle-btn" class="sidebar-toggle-btn" data-i18n-title="nav.collapse" title="Collapse sidebar">&#x2039;</button>
            <div class="sidebar-header">
                <div class="logo-wrapper" id="logo-btn" title="Go to start page" style="cursor:pointer;">
                    <img src="logo3.svg" alt="Wiki Logo" class="sidebar-logo">
                </div>
                <div class="title-bar">
                    <h1><?php echo APP_TITLE; ?></h1>
                </div>
                <div class="sidebar-actions">
                    <div class="dropdown-container">
                        <button id="new-item-btn" class="btn btn-blue" data-i18n="nav.new-btn">New …</button>
                        <div id="new-item-dropdown" class="dropdown-content hidden">
                            <a href="#" id="dropdown-new-page"></a>
                            <a href="#" id="dropdown-new-folder"></a>
                            <a href="#" id="dropdown-new-filesfolder"></a>
                            <a href="#" id="dropdown-new-diagram"></a>
                            <a href="#" id="dropdown-new-list"></a>
                            <a href="#" id="dropdown-new-json"></a>
                            <a href="#" id="dropdown-new-chat"></a>
                            <a href="#" id="dropdown-new-search"></a>
                        </div>
                    </div>
                </div>
            </div>
            <div class="sidebar-panes">
                <div class="pane-tabs">
                    <button class="pane-tab active" data-pane="pages" data-nav="tree" data-i18n="nav.pane-tree">Tree</button>
                    <button class="pane-tab" data-pane="tags" data-i18n="nav.pane-search">Search</button>
                    <button class="pane-tab" data-pane="recent" data-i18n-title="nav.pane-recent" title="Recent">Recent</button>
                    <button class="pane-tab" data-pane="saved" data-i18n="nav.pane-saved">★</button>
                </div>
                <div id="pages-pane" class="pane-content active">
                    <nav id="file-navigator"></nav>
                    <nav id="file-browser" class="hidden"></nav>
                </div>
                <div id="tags-pane" class="pane-content">
                    <div class="search-form">
                        <input type="text" id="search-query-input" data-i18n-placeholder="nav.search-ph" placeholder="Search pages…">
                        <button id="search-query-btn" class="btn btn-sm btn-secondary" data-i18n="nav.search-btn">Search</button>
                    </div>
                    <div id="search-all-spaces-row" class="search-all-spaces-row hidden">
                        <label class="search-all-spaces-label">
                            <input type="checkbox" id="search-all-spaces-chk">
                            <span data-i18n="search.all-spaces">All spaces</span>
                        </label>
                    </div>
                    <div id="tag-cloud"></div>
                </div>
                <div id="recent-pane" class="pane-content"></div>
                <div id="saved-pane" class="pane-content"></div>
            </div>
            <div class="sidebar-footer">
                <div id="space-switcher" class="space-switcher"></div>
                <?php if ($isAnonymous): ?>
                <div class="user-info">
                    <a href="auth.php" class="btn btn-sm btn-secondary" data-i18n="nav.login">Login</a>
                </div>
                <?php elseif (AUTHENTICATION_ENABLED && isset($_SESSION['user'])): ?>
                <div class="user-info">
                    <span class="user-info-name"><?php echo htmlspecialchars($_SESSION['user']['name']); ?></span>
                    <span class="user-role-badge role-badge-<?php echo htmlspecialchars($userRole); ?>"><?php echo htmlspecialchars($userRole); ?></span>
                    <a href="auth.php?action=logout" class="btn btn-sm btn-secondary" data-i18n="nav.logout">Logout</a>
                </div>
                <?php endif; ?>
                <div class="sidebar-footer-icons">
                    <?php if (AUTHENTICATION_ENABLED && isset($_SESSION['user'])): ?>
                    <button id="preferences-btn" class="sidebar-icon-btn" data-i18n-title="nav.prefs-title" title="My Preferences">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    </button>
                    <?php endif; ?>
                    <?php /* Wiki Pulse: My Mentions and My Comments for a signed-in person, Content Health
                           for editors and admins — one dialog behind one icon (modules/pulse). It carries the
                           unread-mentions badge, so it is rendered whenever either half applies. */
                    $pulseMine   = AUTHENTICATION_ENABLED && isset($_SESSION['user']);
                    $pulseHealth = $userRole === 'admin' || $userRole === 'editor'; ?>
                    <?php if ($pulseMine || $pulseHealth): ?>
                    <button id="pulse-btn" class="sidebar-icon-btn" data-i18n-title="pulse.btn-title" title="Wiki Pulse" data-mine="<?php echo $pulseMine ? 1 : 0; ?>" data-health="<?php echo $pulseHealth ? 1 : 0; ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>
                    </button>
                    <?php endif; ?>
                    <?php if ($userRole === 'admin' || $userRole === 'editor'): ?>
                    <button id="mcp-explorer-btn" class="sidebar-icon-btn" data-i18n-title="explorer.btn-title" title="MCP Tool Explorer">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="6" height="6" rx="1"/><rect x="14" y="4" width="6" height="6" rx="1"/><rect x="9" y="14" width="6" height="6" rx="1"/><path d="M7 10v2a2 2 0 0 0 2 2h1"/><path d="M17 10v2a2 2 0 0 1-2 2h-1"/></svg>
                    </button>
                    <?php endif; ?>
                    <?php if ($userRole === 'admin'): ?>
                    <button id="setup-btn" class="sidebar-icon-btn" data-i18n-title="setup.btn-title" title="Set up Astucia Wiki">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/></svg>
                    </button>
                    <button id="admin-btn" class="sidebar-icon-btn" data-i18n-title="nav.admin-title" title="Administration">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg>
                    </button>
                    <?php endif; ?>
                    <button id="graph-btn" class="sidebar-icon-btn" data-i18n-title="graph.btn-title" title="Knowledge Graph">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="5" cy="6" r="2"/><circle cx="19" cy="6" r="2"/><circle cx="12" cy="18" r="2"/><line x1="6.7" y1="7.4" x2="10.5" y2="16.4"/><line x1="17.3" y1="7.4" x2="13.5" y2="16.4"/><line x1="7" y1="6" x2="17" y2="6"/></svg>
                    </button>
                    <button id="display-mode-btn" class="sidebar-icon-btn" data-i18n-title="mobile.toggle-title" title="Desktop / mobile view">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="14" height="10" rx="1"/><line x1="2" y1="17" x2="12" y2="17"/><rect x="17" y="9" width="5" height="11" rx="1"/></svg>
                    </button>
                    <?php /* Help: the keyboard shortcuts and a button to the online documentation (modules/help).
                           Alt+H opens the same dialog from anywhere. */ ?>
                    <button id="help-btn" class="sidebar-icon-btn" data-i18n-title="nav.help-title" title="Help — keyboard shortcuts and documentation (Alt+H)">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    </button>
                    <?php if (!(AUTHENTICATION_ENABLED && isset($_SESSION['user']))): ?>
                    <?php /* No preferences dialog for anonymous / no-auth visitors — keep a sidebar language selector so they can still switch language. */ ?>
                    <div class="lang-selector-wrapper">
                        <button id="lang-btn" class="sidebar-icon-btn" data-i18n-title="nav.lang-title" title="Language">
                            <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                        </button>
                        <div id="lang-dropdown" class="lang-dropdown hidden">
                            <button class="lang-option" data-lang="en">🇬🇧 English</button>
                            <button class="lang-option" data-lang="da">🇩🇰 Dansk</button>
                            <button class="lang-option" data-lang="sv">🇸🇪 Svenska</button>
                            <button class="lang-option" data-lang="es">🇪🇸 Español</button>
                            <button class="lang-option" data-lang="fr">🇫🇷 Français</button>
                            <button class="lang-option" data-lang="de">🇩🇪 Deutsch</button>
                            <button class="lang-option" data-lang="zh">🇨🇳 简体中文</button>
                            <button class="lang-option" data-lang="hi">🇮🇳 हिन्दी</button>
                            <button class="lang-option" data-lang="ja">🇯🇵 日本語</button>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php /* Collapsed only: the rail hides .user-info, and with it the one way out.
                            The expanded footer already has the text link, so this must not double it. */ ?>
                    <?php if ($isAnonymous): ?>
                    <a href="auth.php" class="sidebar-icon-btn sidebar-rail-only" data-i18n-title="nav.login" title="Login">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                    </a>
                    <?php elseif (AUTHENTICATION_ENABLED && isset($_SESSION['user'])): ?>
                    <a href="auth.php?action=logout" class="sidebar-icon-btn sidebar-rail-only" data-i18n-title="nav.logout" title="Logout">
                        <svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </aside>

        <div id="mobile-sidebar-backdrop" class="mobile-sidebar-backdrop"></div>

        <main class="main-content">
            <header class="main-header">
                <button id="mobile-menu-btn" class="mobile-menu-btn" data-i18n-title="mobile.menu" title="Menu" aria-label="Menu">
                    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="page-title-wrapper">
                    <nav id="page-breadcrumb" class="page-breadcrumb hidden"></nav>
                    <div class="page-title-row">
                        <h2 id="current-page-title" data-i18n="header.select-page">Select a page to start</h2>
                        <button id="favorite-btn" class="btn btn-icon btn-fav hidden" title="Add to saved">
                            <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                        </button>
                        <span id="page-id-display" class="page-id-badge hidden"></span>
                    </div>
                </div>
                <div class="header-actions">
                    <div id="page-actions-group" class="page-actions-group hidden">
                        <button id="frontmatter-badge" class="btn btn-icon btn-secondary hidden" type="button">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V4h16v3"/><path d="M9 20h6"/><path d="M12 4v16"/></svg>
                        </button>
                        <div class="file-actions-dropdown">
                            <button id="file-actions-menu-btn" class="btn btn-icon btn-secondary" title="File actions">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="5" cy="12" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/></svg>
                            </button>
                            <div id="file-actions-menu" class="file-actions-menu hidden">
                                <button id="copy-btn" class="file-actions-menu-item" data-i18n-title="header.copy">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
                                    <span data-i18n="header.copy">Copy</span>
                                </button>
                                <button id="move-btn" class="file-actions-menu-item" data-i18n-title="header.move">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="5 9 2 12 5 15"/><polyline points="9 5 12 2 15 5"/><line x1="2" y1="12" x2="22" y2="12"/><line x1="12" y1="2" x2="12" y2="22"/></svg>
                                    <span data-i18n="header.move">Move</span>
                                </button>
                                <button id="rename-btn" class="file-actions-menu-item" data-i18n-title="header.rename">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                    <span data-i18n="header.rename">Rename</span>
                                </button>
                                <button id="backlinks-btn" class="file-actions-menu-item" data-i18n-title="header.backlinks">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                                    <span data-i18n="header.backlinks">Backlinks</span>
                                </button>
                                <button id="metadata-btn" class="file-actions-menu-item" data-i18n-title="header.metadata">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V4h16v3"/><path d="M9 20h6"/><path d="M12 4v16"/></svg>
                                    <span data-i18n="header.metadata">Metadata</span>
                                </button>
                                <button id="print-btn" class="file-actions-menu-item" data-i18n-title="header.print">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                                    <span data-i18n="header.print">Print</span>
                                </button>
                                <button id="chat-purge-btn" class="file-actions-menu-item hidden" type="button" aria-expanded="false" data-i18n-title="chat.purge-menu">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 20H8l-4.3-4.3a1 1 0 0 1 0-1.4l10-10a1 1 0 0 1 1.4 0l5.6 5.6a1 1 0 0 1 0 1.4L12.4 20"/><line x1="8.5" y1="9.5" x2="14.5" y2="15.5"/></svg>
                                    <span data-i18n="chat.purge-menu">Purge</span><span class="file-actions-menu-caret" aria-hidden="true">›</span>
                                </button>
                                <div id="chat-purge-sub" class="file-actions-submenu hidden"></div>
                                <div class="file-actions-menu-sep"></div>
                                <button id="delete-btn" class="file-actions-menu-item file-actions-menu-item-danger" data-i18n-title="header.delete">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
                                    <span data-i18n="header.delete">Delete</span>
                                </button>
                            </div>
                        </div>
                        <button id="git-history-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="header.history" title="Version History">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        </button>
                        <button id="git-commit-toggle-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="git.tracking-off" title="Git tracking OFF — click to enable">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="6" y1="3" x2="6" y2="15"/><circle cx="18" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M18 9a9 9 0 0 1-9 9"/></svg>
                        </button>
                        <button id="git-snapshot-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="git.snapshot-title" title="Commit snapshot">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><line x1="2" y1="12" x2="8" y2="12"/><line x1="16" y1="12" x2="22" y2="12"/></svg>
                        </button>
                    </div>
                    <button id="search-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="header.search-replace" title="Search & Replace (Alt+F)">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                    </button>
                    <button id="chat-topic-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="header.chat-topic" title="Chat settings">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14M4.93 4.93a10 10 0 0 0 0 14.14"/><path d="M12 2v2m0 16v2M2 12h2m16 0h2"/></svg>
                    </button>
                    <button id="chat-dock-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="page-chat.dock-btn" title="Show beside its page">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/></svg>
                    </button>
                    <button id="diagram-edit-btn" class="btn btn-icon btn-blue hidden" data-i18n-title="header.diagram-edit" title="Edit diagram">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"></path></svg>
                    </button>
                    <button id="page-chat-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="page-chat.open-btn" title="Page Chat">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                    </button>
                    <button id="toc-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="toc.show-btn" title="Table of Contents">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="3" y1="5" x2="21" y2="5"/><line x1="7" y1="9" x2="21" y2="9"/><line x1="7" y1="13" x2="21" y2="13"/><line x1="3" y1="17" x2="21" y2="17"/><line x1="7" y1="21" x2="21" y2="21"/></svg>
                    </button>
                    <button id="graph-focus-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="graph.focus-title" title="Show this page in the knowledge graph">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="5" cy="6" r="2"/><circle cx="19" cy="6" r="2"/><circle cx="12" cy="18" r="2"/><line x1="6.7" y1="7.4" x2="10.5" y2="16.4"/><line x1="17.3" y1="7.4" x2="13.5" y2="16.4"/><line x1="7" y1="6" x2="17" y2="6"/></svg>
                    </button>
                    <?php if ($mailConfigured === '1'): ?>
                    <button id="share-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="header.share" title="Share page">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
                    </button>
                    <?php endif; ?>
                    <button id="edit-btn" class="btn btn-icon btn-blue" data-i18n-title="header.edit" title="Edit (e)" disabled>
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 3a2.828 2.828 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5L17 3z"></path></svg>
                    </button>
                    <button id="cancel-btn" class="btn btn-icon btn-secondary hidden" data-i18n-title="header.cancel" title="Cancel">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                    </button>
                    <button id="save-btn" class="btn btn-icon btn-green hidden" data-i18n-title="header.save" title="Save (Alt+S)" disabled>
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                    </button>
                </div>
            </header>
            <div class="editor-wrapper">
                <div id="viewer-container" class="viewer-wrapper">
                    <div id="viewer-content"></div>
                    <div id="diagram-viewer" class="hidden"></div>
                    <div id="page-meta-row" class="page-meta-row hidden">
                        <div id="attachments-section" class="attachments-section">
                            <div id="attachment-list"></div>
                            <button id="attach-file-btn" class="btn btn-secondary btn-sm">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"></path></svg>
                                <span data-i18n="attach.attach-file">Attach File</span>
                            </button>
                            <input type="file" id="file-upload-input" class="hidden">
                        </div>
                        <div id="tags-container" class="tags-section">
                            <div id="tags-display"></div>
                            <div class="tag-input-wrap">
                                <input type="text" id="tag-input" data-i18n-placeholder="tags.placeholder" placeholder="Add a tag…" />
                            </div>
                            <button type="button" id="tag-picker-btn" class="btn btn-sm btn-secondary tag-picker-btn" data-i18n-title="tags.picker-btn" title="Choose tags from the taxonomy"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="10" width="6" height="5" rx="1"/><rect x="15" y="17" width="6" height="5" rx="1"/><path d="M6 9v10h9"/><path d="M6 12.5h9"/></svg></button>
                        </div>
                    </div>
                    <div id="pc-page-input-area" class="chat-input-area hidden">
                        <div id="pc-emoji-picker" class="chat-emoji-picker hidden"></div>
                        <div id="pc-mention-popup" class="chat-mention-popup hidden"></div>
                        <div class="chat-emoji-col">
                            <label class="chat-newtopic-label" data-i18n-title="chat.new-topic-toggle-title" title="Start a new topic (Alt+C) — resets the AI's context for the next message">
                                <input type="checkbox" id="pc-newtopic-chk">
                                <span data-i18n="chat.new-topic-toggle">New Topic</span>
                            </label>
                            <button id="pc-emoji-btn" class="btn btn-icon btn-secondary chat-emoji-btn" data-i18n-title="chat.emoji-title" title="Emoji">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
                            </button>
                        </div>
                        <textarea id="pc-input" class="chat-input" rows="1" data-i18n-placeholder="chat.placeholder" placeholder="Type a message… (Enter to send, Shift+Enter for new line, @ for people, # for AI)"></textarea>
                        <button id="pc-send-btn" class="btn btn-blue chat-send-btn" data-i18n="chat.send">Send</button>
                    </div>
                </div>
                <div class="editor-container-wrapper hidden">
                    <div id="editor-toolbar"></div>
                    <div id="mobile-editor-toolbar" class="mobile-editor-toolbar"></div>
                    <div class="editor-area">
                        <div id="line-indicator"></div><textarea id="editor-container"></textarea>
                    </div>
                    <div id="search-replace-bar" class="search-replace-bar hidden">
                        <input type="text" id="search-input" data-i18n-placeholder="search.find-ph" placeholder="Find">
                        <input type="text" id="replace-input" data-i18n-placeholder="search.replace-ph" placeholder="Replace">
                        <button id="replace-btn" class="btn btn-secondary btn-sm" data-i18n="search.replace-btn">Replace</button>
                        <button id="replace-all-btn" class="btn btn-secondary btn-sm" data-i18n="search.replace-all">Replace All</button>
                        <button id="search-close-btn" class="search-close-btn">&times;</button>
                    </div>
                </div>
                <div id="files-folder-container" class="viewer-wrapper hidden">
                    <div class="ff-actions">
                        <button id="ff-upload-btn" class="btn btn-blue btn-sm">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                            <span data-i18n="files.upload-btn">Upload</span>
                        </button>
                        <button id="ff-newfolder-btn" class="btn btn-secondary btn-sm">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h16a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.93a2 2 0 0 1-1.66-.9l-.82-1.2A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13c0 1.1.9 2 2 2Z"></path><line x1="12" y1="10" x2="12" y2="16"/><line x1="9" y1="13" x2="15" y2="13"/></svg>
                            <span data-i18n="files.new-folder">New folder</span>
                        </button>
                        <input type="file" id="ff-upload-input" class="hidden" multiple>
                        <?php /* Files library only: what to do with the marked files. A click on a file marks it;
                               the action is chosen here. Disabled until something is marked (see syncSelection). */ ?>
                        <div id="ff-selection" class="ff-selection" role="toolbar">
                            <button id="ff-open-btn" class="btn btn-secondary btn-sm" disabled data-i18n-title="files.open-title" title="Open — images and videos are shown here; other files open in a new tab, where the browser shows what it can and downloads the rest">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                                <span data-i18n="files.open">Open</span>
                            </button>
                            <button id="ff-download-btn" class="btn btn-secondary btn-sm" disabled data-i18n-title="files.download-title" title="Save to this computer">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                <span data-i18n="files.download">Download</span>
                            </button>
                            <button id="ff-rename-btn" class="btn btn-secondary btn-sm" disabled data-i18n-title="files.rename-title" title="Rename the file">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                                <span data-i18n="files.rename">Rename</span>
                            </button>
                            <button id="ff-copylink-btn" class="btn btn-secondary btn-sm" disabled data-i18n-title="files.copy-link-title" title="Copy a link to the file, to use in a page of this wiki">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
                                <span data-i18n="files.copy-link">Copy link</span>
                            </button>
                            <button id="ff-delete-sel-btn" class="btn btn-secondary btn-sm ff-delete-sel" disabled>
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                <span data-i18n="btn.delete">Delete</span>
                            </button>
                            <span id="ff-sel-count" class="ff-sel-count" aria-live="polite"></span>
                            <button id="ff-sel-clear" class="btn btn-sm ff-sel-clear hidden" data-i18n-title="files.clear-selection" title="Clear selection">&times;</button>
                        </div>
                        <div class="ff-actions-right">
                        <?php /* Folder-listing only. Both of these hand off to the sidebar's own
                               controls rather than reimplementing them: the search box writes into
                               the sidebar input and clicks its button, and the New menu clicks the
                               sidebar dropdown's entries. One implementation of each, either way. */ ?>
                        <div id="ff-search" class="ff-search hidden">
                            <input type="text" id="ff-search-input" data-i18n-placeholder="folder.filter-ph" placeholder="Filter this folder &mdash; Enter searches the wiki">
                            <button id="ff-search-btn" class="btn btn-sm btn-secondary" data-i18n="nav.search-btn">Search</button>
                        </div>
                        <button id="ff-upload-pages-btn" class="btn btn-secondary btn-sm hidden">
                            <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
                            <span data-i18n="files.upload-btn">Upload</span>
                        </button>
                        <input type="file" id="ff-upload-pages-input" class="hidden" accept=".md,text/markdown" multiple>
                        <div id="ff-new" class="ff-new dropdown-container hidden">
                            <button id="ff-new-btn" class="btn btn-blue btn-sm" data-i18n="nav.new-btn">New &hellip;</button>
                            <div id="ff-new-dropdown" class="dropdown-content hidden"></div>
                        </div>
                        <div class="ff-view-modes">
                            <button id="ff-view-simple" class="btn btn-sm btn-blue" data-i18n-title="files.view-simple" title="Simple list">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                            </button>
                            <button id="ff-view-detailed" class="btn btn-sm btn-secondary" data-i18n-title="files.view-detailed" title="Detailed list">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="4" rx="1"/><rect x="3" y="10" width="18" height="4" rx="1"/><rect x="3" y="17" width="18" height="4" rx="1"/></svg>
                            </button>
                            <button id="ff-view-icons" class="btn btn-sm btn-secondary" data-i18n-title="files.view-icons" title="Icon grid">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
                            </button>
                        </div>
                        <?php /* Folder actions, outermost right. A proxy for the header menu:
                               its rows click #rename-btn / #move-btn / #delete-btn, so the
                               handlers stay in modules/file_ops. */ ?>
                        <div id="ff-folder-actions" class="ff-folder-actions dropdown-container hidden">
                            <button id="ff-folder-actions-btn" class="btn btn-icon btn-secondary" data-i18n-title="header.folder-actions" title="Folder actions">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/></svg>
                            </button>
                            <div id="ff-folder-actions-menu" class="file-actions-menu hidden"></div>
                        </div>
                        </div>
                    </div>
                    <div id="ff-file-list"></div>
                    <?php /* Folder listing only: pages of FOLDER_PAGE_SIZE once a folder (or the
                           filter over it) holds more than that. Filled in by modules/files_folder. */ ?>
                    <div id="ff-pager" class="ff-pager hidden">
                        <button id="ff-pager-prev" class="btn btn-sm btn-secondary" data-i18n-title="folder.page-prev" title="Previous page">&lsaquo;</button>
                        <span id="ff-pager-label" class="ff-pager-label"></span>
                        <button id="ff-pager-next" class="btn btn-sm btn-secondary" data-i18n-title="folder.page-next" title="Next page">&rsaquo;</button>
                    </div>
                </div>
                <div id="list-view-container" class="viewer-wrapper hidden">
                    <div class="list-actions">
                        <button id="add-item-btn" class="btn btn-icon btn-blue" data-i18n-title="list.add-item" title="Add Item">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                        </button>
                        <button id="view-settings-btn" class="btn btn-icon btn-secondary" data-i18n-title="list.view-settings" title="View Settings">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="18" x2="20" y2="18"/><circle cx="8" cy="6" r="2" fill="currentColor" stroke="none"/><circle cx="16" cy="12" r="2" fill="currentColor" stroke="none"/><circle cx="10" cy="18" r="2" fill="currentColor" stroke="none"/></svg>
                        </button>
                        <button id="list-props-btn" class="btn btn-icon btn-secondary" data-i18n-title="list.props-btn" title="List Properties">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.6a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                        </button>
                         <div class="dropdown-container" id="export-dropdown-container">
                            <button id="export-btn" class="btn btn-icon btn-secondary" data-i18n-title="list.export" title="Export List">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                            </button>
                            <div id="export-dropdown" class="dropdown-content hidden">
                                <a href="#" id="export-json" data-i18n="list.export-json">as JSON</a>
                                <a href="#" id="export-xml" data-i18n="list.export-xml">as XML</a>
                                <a href="#" id="export-csv" data-i18n="list.export-csv">as CSV</a>
                            </div>
                        </div>
                    </div>
                    <div id="view-tabs" class="view-tabs hidden"></div>
                    <div id="list-items-table" class="list-table-wrapper"></div>
                </div>
                <div id="chat-view-container" class="viewer-wrapper hidden">
                    <div id="chat-topic-bar" class="chat-topic-bar hidden">
                        <span id="chat-topic-text"></span>
                    </div>
                    <div id="chat-sticky-area" class="chat-sticky-area hidden"></div>
                    <div id="chat-messages" class="chat-messages"></div>
                    <div class="chat-input-area">
                        <div id="chat-emoji-picker" class="chat-emoji-picker hidden"></div>
                        <div id="chat-mention-popup" class="chat-mention-popup hidden"></div>
                        <div class="chat-emoji-col">
                            <label class="chat-newtopic-label" data-i18n-title="chat.new-topic-toggle-title" title="Start a new topic (Alt+C) — resets the AI's context for the next message">
                                <input type="checkbox" id="chat-newtopic-chk">
                                <span data-i18n="chat.new-topic-toggle">New Topic</span>
                            </label>
                            <button id="chat-emoji-btn" class="btn btn-icon btn-secondary chat-emoji-btn" data-i18n-title="chat.emoji-title" title="Emoji">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
                            </button>
                        </div>
                        <textarea id="chat-input" class="chat-input" data-i18n-placeholder="chat.placeholder" placeholder="Type a message… (Enter to send, Shift+Enter for new line, @ for people, # for AI)" rows="1"></textarea>
                        <button id="chat-send-btn" class="btn btn-blue chat-send-btn" data-i18n="chat.send">Send</button>
                    </div>
                </div>
                <div id="search-view-container" class="viewer-wrapper hidden">
                    <div id="adv-search-results" class="adv-search-results"></div>
                    <div class="adv-search-input-area">
                        <div id="adv-search-help" class="adv-search-help hidden"></div>
                        <div id="adv-search-mention-popup" class="chat-mention-popup hidden"></div>
                        <div class="adv-search-controls">
                            <div id="adv-search-sources" class="adv-search-sources"></div>
                            <button id="adv-search-help-btn" class="btn btn-icon btn-secondary" data-i18n-title="asearch.help-title" title="Query syntax help">
                                <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17" stroke-width="3"/></svg>
                            </button>
                        </div>
                        <div class="adv-search-input-row">
                            <textarea id="adv-search-input" class="chat-input" data-i18n-placeholder="asearch.placeholder" placeholder="Search… e.g. onboarding tag:hr updated:30d" rows="1"></textarea>
                            <button id="adv-search-run-btn" class="btn btn-blue" data-i18n="asearch.run">Search</button>
                        </div>
                    </div>
                </div>
                <div id="json-view-container" class="viewer-wrapper hidden">
                    <div id="json-view-content" class="json-view"></div>
                </div>
            </div>
        </main>
    </div>

    <div id="mcp-explorer-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content mcp-explorer-content">
            <button id="mcp-explorer-close" class="lightbox-close">&times;</button>
            <h3 style="margin:0 0 .25rem"><span data-i18n="explorer.title">MCP Tool Explorer</span></h3>
            <p class="form-hint" style="margin:0 0 .75rem" data-i18n="explorer.subtitle">Browse and invoke tools on a registered MCP server.</p>
            <div id="mcp-explorer-results" class="mcp-explorer-results"></div>
            <div class="mcp-explorer-input-area">
                <div class="adv-search-controls">
                    <select id="mcp-explorer-server" class="form-control"></select>
                    <input id="mcp-explorer-tool-filter" class="form-control mcp-tool-filter" type="text" data-i18n-placeholder="explorer.filter-placeholder" placeholder="Filter tools…">
                    <select id="mcp-explorer-tool" class="form-control"></select>
                </div>
                <div id="mcp-explorer-help" class="mcp-explorer-help"></div>
                <div id="mcp-explorer-args" class="mcp-explorer-args"></div>
                <div class="adv-search-input-row" style="justify-content:flex-end">
                    <button id="mcp-explorer-clear" class="btn btn-secondary" data-i18n="explorer.clear">Clear</button>
                    <button id="mcp-explorer-run" class="btn btn-blue" data-i18n="explorer.invoke">Invoke</button>
                </div>
            </div>
        </div>
    </div>

    <div id="mcp-save-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content input-modal-content">
            <div class="input-modal-header">
                <h3 data-i18n="explorer.save-title">Save result as page</h3>
            </div>
            <div class="form-group">
                <label class="mcp-save-label" for="mcp-save-folder" data-i18n="explorer.save-folder">Folder</label>
                <select id="mcp-save-folder" class="form-control"></select>
            </div>
            <div class="form-group">
                <label class="mcp-save-label" for="mcp-save-name" data-i18n="explorer.save-name">Page name</label>
                <input type="text" id="mcp-save-name" class="form-control" autocomplete="off">
            </div>
            <div class="lightbox-footer">
                <button id="mcp-save-close" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="mcp-save-confirm" class="btn btn-blue" data-i18n="explorer.save-confirm">Save</button>
            </div>
        </div>
    </div>

    <div id="adv-remote-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content adv-remote-content">
            <button id="adv-remote-close" class="lightbox-close">&times;</button>
            <div class="adv-remote-header">
                <span id="adv-remote-source" class="adv-turn-source"></span>
                <h3 id="adv-remote-title" style="margin:0"></h3>
            </div>
            <div id="adv-remote-body" class="adv-remote-body"></div>
            <div class="lightbox-footer">
                <button id="adv-remote-save" class="btn btn-blue" data-i18n="asearch.save-copy">Save local copy</button>
            </div>
        </div>
    </div>

    <div id="save-page-picker" class="lightbox-overlay hidden">
        <div class="lightbox-content input-modal-content">
            <div class="input-modal-header">
                <h3 id="save-page-picker-title" data-i18n="savepage.title">Save local copy</h3>
            </div>
            <div class="form-group">
                <label class="mcp-save-label" for="save-page-picker-folder" data-i18n="savepage.folder">Folder</label>
                <select id="save-page-picker-folder" class="form-control"></select>
            </div>
            <div class="form-group">
                <label class="mcp-save-label" for="save-page-picker-name" data-i18n="savepage.name">Page name</label>
                <input type="text" id="save-page-picker-name" class="form-control" autocomplete="off">
            </div>
            <div class="lightbox-footer">
                <button id="save-page-picker-cancel" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="save-page-picker-ok" class="btn btn-blue" data-i18n="savepage.save">Save</button>
            </div>
        </div>
    </div>

    <div id="page-chat-confirm-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm" style="padding:1.5rem">
            <button id="pcl-close-btn" class="lightbox-close">&times;</button>
            <h3 style="margin:0 0 1rem" data-i18n="page-chat.create-title">Create Page Chat</h3>
            <p id="pcl-message" style="margin:0 0 .65rem">A chat named <strong id="pcl-chat-name"></strong> will be created in the same folder as this page.</p>
            <p style="margin:0 0 1.5rem;font-size:.85rem;color:var(--text-muted)" data-i18n="page-chat.create-hint">When you mention an AI user in this chat, the linked page content is automatically used as context for its reply.</p>
            <div class="lightbox-footer">
                <button id="pcl-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="pcl-confirm-btn" class="btn btn-blue" data-i18n="page-chat.create-confirm">Create Chat</button>
            </div>
        </div>
    </div>

    <div id="backlinks-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="backlinks-lightbox-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="backlinks.title">Backlinks</h3>
            <p id="backlinks-lightbox-subtitle" class="backlinks-subtitle"></p>
            <div id="backlinks-list" class="backlinks-list"></div>
        </div>
    </div>

    <div id="print-lightbox" class="print-lightbox hidden">
        <div class="print-lightbox-bar">
            <span id="print-lightbox-title" class="print-lightbox-title"></span>
            <div class="print-lightbox-actions">
                <button id="print-lightbox-print-btn" class="btn btn-secondary">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                    Print
                </button>
                <button id="print-lightbox-close-btn" class="lightbox-close" style="position:static;font-size:1.2rem;">&times;</button>
            </div>
        </div>
        <div id="print-lightbox-body" class="print-lightbox-body"></div>
    </div>

    <div id="link-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="link-lightbox-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="link.title">Link to Page</h3>
            <div class="form-group" id="link-space-group">
                <label for="link-space-select" data-i18n="link.space-label">Space:</label>
                <select id="link-space-select" class="form-control"></select>
            </div>
            <div class="form-group" id="link-folder-group">
                <div id="link-file-tree" class="link-file-tree"></div>
            </div>
        </div>
    </div>

    <div id="external-link-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="external-link-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="ext-link.title">External Link</h3>
            <div class="form-group">
                <label for="external-link-url" data-i18n="ext-link.url-label">URL:</label>
                <input type="url" id="external-link-url" class="form-control" placeholder="https://example.com">
            </div>
            <div class="form-group">
                <label for="external-link-text" data-i18n="ext-link.text-label">Link Text:</label>
                <input type="text" id="external-link-text" class="form-control" data-i18n-placeholder="ext-link.text-ph" placeholder="Link text">
            </div>
            <div class="lightbox-footer">
                <button id="external-link-insert-btn" class="btn btn-green" data-i18n="ext-link.insert-btn">Insert Link</button>
            </div>
        </div>
    </div>

    <div id="copy-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="copy-lightbox-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="copy.title">Copy Page</h3>
            <div class="form-group">
                <label for="copy-new-name" data-i18n="copy.name-label">New Page Name:</label>
                <input type="text" id="copy-new-name" class="form-control">
            </div>
            <div class="form-group" id="copy-space-group">
                <label for="copy-space-select" data-i18n="copy.space-label">Destination Space:</label>
                <select id="copy-space-select" class="form-control"></select>
            </div>
            <div class="form-group" id="copy-folder-group">
                <label data-i18n="copy.folder-label">Destination Folder:</label>
                <div id="copy-file-tree" class="link-file-tree"></div>
            </div>
            <div class="lightbox-footer">
                <button id="copy-confirm-btn" class="btn btn-green" data-i18n="copy.confirm-btn">Copy Page</button>
            </div>
        </div>
    </div>

    <div id="move-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="move-lightbox-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="move.title">Move Item</h3>
            <div class="form-group" id="move-space-group">
                <label for="move-space-select" data-i18n="move.space-label">Destination Space:</label>
                <select id="move-space-select" class="form-control"></select>
            </div>
            <div class="form-group" id="move-folder-group">
                <label data-i18n="move.folder-label">Select Destination Folder:</label>
                <div id="move-file-tree" class="link-file-tree"></div>
            </div>
            <div class="lightbox-footer">
                <button id="move-confirm-btn" class="btn btn-blue" data-i18n="move.confirm-btn">Move Item</button>
            </div>
        </div>
    </div>

    <div id="save-msg-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="save-msg-close-btn" class="lightbox-close">&times;</button>
            <h3 id="save-msg-title" data-i18n="chat.save.title-save">Save as Markdown Page</h3>
            <div class="form-group" id="save-msg-name-group">
                <label for="save-msg-name" data-i18n="chat.save.name-label">Filename:</label>
                <input type="text" id="save-msg-name" class="form-control">
            </div>
            <div class="form-group">
                <label for="save-msg-space-select" data-i18n="chat.save.space-label">Space:</label>
                <select id="save-msg-space-select" class="form-control"></select>
            </div>
            <div class="form-group">
                <label id="save-msg-tree-label" data-i18n="chat.save.folder-label">Folder:</label>
                <div id="save-msg-file-tree" class="link-file-tree"></div>
            </div>
            <div class="lightbox-footer">
                <button id="save-msg-confirm-btn" class="btn btn-green" data-i18n="chat.save.confirm">Save</button>
            </div>
        </div>
    </div>

    <div id="diagram-editor-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content full-screen">
            <button id="diagram-editor-close-btn" class="lightbox-close">&times;</button>
            <iframe id="diagram-editor-iframe" src="about:blank"></iframe>
        </div>
    </div>

    <div id="item-modal" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="item-modal-close-btn" class="lightbox-close">&times;</button>
            <h3 id="item-modal-title" data-i18n="list.add-item">Add Item</h3>
            <form id="item-modal-form" class="modal-form"></form>
            <div class="lightbox-footer">
                <button id="item-modal-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="item-modal-save-btn" class="btn btn-green" data-i18n="list.save-item">Save Item</button>
            </div>
        </div>
    </div>

    <div id="item-view-modal" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="item-view-modal-close-btn" class="lightbox-close">&times;</button>
            <h3 id="item-view-modal-title" data-i18n="item-view.title">Item Details</h3>
            <div id="item-view-modal-content" class="modal-form"></div>
            <div class="lightbox-footer">
                <button id="item-view-modal-delete-btn" class="btn btn-danger" data-i18n="btn.delete">Delete</button>
                <button id="item-view-modal-edit-btn" class="btn btn-blue" data-i18n="item-view.edit-btn">Edit Item</button>
            </div>
        </div>
    </div>

    <div id="view-settings-modal" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="view-settings-close-btn" class="lightbox-close">&times;</button>
            <h3 id="view-settings-title" data-i18n="view-settings.title">All Items</h3>
            <div id="view-settings-form" class="modal-form settings-column-list"></div>
            <div id="view-filters-section" class="hidden"></div>
            <div class="lightbox-footer">
                <button id="delete-view-btn" class="btn btn-danger btn-sm hidden" data-i18n="view-settings.del-view">Delete View</button>
                <button id="view-settings-save-btn" class="btn btn-green" data-i18n="view-settings.save-btn">Save</button>
            </div>
        </div>
    </div>

    <div id="list-props-modal" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="list-props-modal-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="list-props.title">List Properties</h3>
            <div id="list-props-columns" class="modal-form list-props-columns"></div>
            <div class="lightbox-footer">
                <button id="list-props-add-btn" class="btn btn-secondary list-props-add-btn" data-i18n="list.add-field-btn">+ Add field</button>
                <button id="list-props-save-btn" class="btn btn-green" data-i18n="list-props.save-btn">Save Changes</button>
            </div>
        </div>
    </div>

    <!-- Include Page lightbox -->
    <div id="include-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="include-lightbox-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="include.title">Include Page</h3>
            <div id="include-file-tree" class="link-file-tree"></div>
        </div>
    </div>

    <!-- Insert Image lightbox -->
    <div id="insert-image-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="insert-image-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="img.title">Insert Image</h3>
            <div id="image-attachment-list" class="image-attachment-list"></div>
            <div class="insert-image-upload">
                <button id="upload-image-btn" class="btn btn-sm btn-secondary" data-i18n="img.upload-btn">Upload New Image</button>
                <input type="file" id="image-upload-input" accept="image/*" class="hidden">
            </div>
            <div id="insert-image-selected" class="insert-image-selected hidden">
                <div class="insert-image-selected-name"><span data-i18n="img.selected">Selected: </span><strong id="selected-image-name"></strong></div>
                <div class="insert-image-dims">
                    <label><span data-i18n="img.width">Width: </span><input type="number" id="insert-image-width" placeholder="auto" min="1" class="form-control insert-dim-input"></label>
                    <label><span data-i18n="img.height">Height: </span><input type="number" id="insert-image-height" placeholder="auto" min="1" class="form-control insert-dim-input"></label>
                </div>
            </div>
            <div class="lightbox-footer">
                <button id="insert-image-confirm-btn" class="btn btn-blue" data-i18n="img.insert-btn" disabled>Insert Image</button>
            </div>
        </div>
    </div>

    <!-- Insert Diagram lightbox -->
    <div id="insert-diagram-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="insert-diagram-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="insert-diagram.title">Insert Diagram</h3>
            <div id="insert-diagram-tree" class="link-file-tree"></div>
        </div>
    </div>

    <!-- Insert List lightbox -->
    <div id="insert-list-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="insert-list-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="insert-list.title">Insert List</h3>
            <div id="insert-list-step-1">
                <p class="lightbox-hint" data-i18n="insert-list.hint1">Select a list to embed:</p>
                <div id="insert-list-tree" class="link-file-tree"></div>
            </div>
            <div id="insert-list-step-2" class="hidden">
                <p class="lightbox-hint" data-i18n="insert-list.hint2">Select view to display:</p>
                <div id="insert-list-views" class="insert-list-views"></div>
                <div class="lightbox-footer">
                    <button id="insert-list-back-btn" class="btn btn-secondary" data-i18n="insert-list.back-btn">&#8592; Back</button>
                    <button id="insert-list-confirm-btn" class="btn btn-blue" data-i18n="insert-list.insert-btn">Insert List</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Insert Comment lightbox -->
    <div id="comment-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-comment">
            <button id="comment-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="comment.title">Insert Comment</h3>
            <div class="comment-compose-area">
                <div class="comment-input-wrap">
                    <textarea id="comment-input" class="comment-input-textarea" data-i18n-placeholder="comment.placeholder" placeholder="Write a comment… use @ to mention someone" rows="4"></textarea>
                    <div id="comment-mention-popup" class="chat-mention-popup comment-mention-popup hidden"></div>
                </div>
                <div class="comment-compose-toolbar">
                    <div class="comment-emoji-wrap">
                        <button id="comment-emoji-btn" class="btn btn-sm btn-secondary" type="button">😊</button>
                        <div id="comment-emoji-picker" class="chat-emoji-picker comment-emoji-picker hidden"></div>
                    </div>
                    <span class="comment-compose-hint" data-i18n="comment.hint">Ctrl+Enter to insert</span>
                </div>
            </div>
            <div class="lightbox-footer">
                <button id="comment-cancel-btn" class="btn btn-secondary" data-i18n="comment.cancel-btn">Cancel</button>
                <button id="comment-confirm-btn" class="btn btn-blue" data-i18n="comment.insert-btn">Insert</button>
            </div>
        </div>
    </div>

    <!-- Confirm modal -->
    <div id="confirm-modal" class="lightbox-overlay hidden">
        <div class="lightbox-content input-modal-content">
            <div class="input-modal-header">
                <span id="confirm-modal-icon" class="input-modal-icon hidden"></span>
                <h3 id="confirm-modal-title"></h3>
            </div>
            <p id="confirm-modal-message" class="confirm-modal-message hidden"></p>
            <div class="lightbox-footer">
                <button id="confirm-modal-cancel" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="confirm-modal-ok" class="btn btn-danger" data-i18n="btn.confirm">Confirm</button>
            </div>
        </div>
    </div>

    <!-- Input prompt modal -->
    <div id="input-modal" class="lightbox-overlay hidden">
        <div class="lightbox-content input-modal-content">
            <div class="input-modal-header">
                <span id="input-modal-icon" class="input-modal-icon hidden"></span>
                <h3 id="input-modal-title"></h3>
            </div>
            <div class="form-group">
                <input type="text" id="input-modal-input" class="form-control" autocomplete="off">
            </div>
            <div class="lightbox-footer">
                <button id="input-modal-cancel" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="input-modal-ok" class="btn btn-blue" data-i18n="btn.ok">OK</button>
            </div>
        </div>
    </div>

    <!-- Git version history lightbox -->
    <div id="git-history-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content">
            <button id="git-history-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="git.title">Version History</h3>
            <p id="git-history-filename" class="git-history-subtitle"></p>
            <div id="git-history-list" class="git-history-list"></div>
            <div id="git-diff-view" class="git-diff-view hidden">
                <div class="git-diff-header">
                    <button id="git-diff-back-btn" class="btn btn-sm btn-secondary" data-i18n="git.diff-back">← Back</button>
                    <span id="git-diff-meta" class="git-diff-meta-label"></span>
                </div>
                <pre id="git-diff-content" class="git-diff-content"></pre>
            </div>
        </div>
    </div>

    <!-- New Chat lightbox -->
    <div id="new-chat-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="new-chat-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="new.chat-dialog-title">New Chat</h3>
            <div class="form-group">
                <label class="form-label" data-i18n="new.chat-name-label">Name</label>
                <input id="new-chat-name" type="text" class="form-control" data-i18n-placeholder="new.untitled-chat" placeholder="Untitled Chat">
            </div>
            <div class="form-group">
                <label class="form-label" data-i18n="new.chat-topic-label">Topic (optional)</label>
                <textarea id="new-chat-topic" class="form-control" rows="2" data-i18n-placeholder="new.topic-ph" placeholder="What is this chat about?"></textarea>
            </div>
            <div class="lightbox-footer">
                <button id="new-chat-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="new-chat-create-btn" class="btn btn-green" data-i18n="btn.create">Create</button>
            </div>
        </div>
    </div>

    <!-- AI Agent Instructions lightbox -->
    <div id="agent-instructions-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content" style="max-width:680px;height:auto;max-height:80vh">
            <button id="agent-instructions-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="admin.ai.agent-instructions-title" style="margin:0 0 0.75rem">API Agent Instructions</h3>
            <p style="font-size:0.8rem;color:var(--accent-gray);margin:0 0 0.75rem" data-i18n="admin.ai.agent-instructions-hint">For an external agent that calls this wiki over the API with this user’s token — copy it into that agent’s own system prompt. When this AI user answers inside the wiki, it is sent its instructions automatically and needs none of this.</p>
            <textarea id="agent-instructions-text" class="agent-instructions-textarea" readonly></textarea>
            <div class="lightbox-footer">
                <button id="agent-instructions-copy-btn" class="btn btn-blue" data-i18n="admin.ai.agent-instructions-copy">Copy to Clipboard</button>
            </div>
        </div>
    </div>

    <!-- API Account help lightbox -->
    <div id="api-account-help-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content" style="max-width:640px;height:auto;max-height:82vh;overflow-y:auto">
            <button id="api-account-help-close-btn" class="lightbox-close">&times;</button>
            <h3 style="margin:0 0 0.9rem" data-i18n="admin.api.help-title">API Accounts — How to use</h3>
            <div style="font-size:0.88rem;line-height:1.6;color:var(--text-color)">
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.api.help-h1">What is an API Account?</h4>
                <p style="margin:0 0 0.75rem" data-i18n="admin.api.help-p1">An API Account is a headless service account used to authenticate scripts, CI/CD pipelines, or any automation that needs to read or write wiki content via the HTTP API — without a human login.</p>
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.api.help-h2">How to authenticate</h4>
                <p style="margin:0 0 0.4rem" data-i18n="admin.api.help-p2">Pass the service token in the <code>Authorization</code> header:</p>
                <pre style="background:var(--bg-alt);border:1px solid var(--border-color);border-radius:4px;padding:0.6rem 0.8rem;font-size:0.8rem;margin:0 0 0.75rem;overflow-x:auto">Authorization: Bearer wk_sys_&lt;token&gt;</pre>
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.api.help-h3">API Accounts vs. AI Users</h4>
                <table style="width:100%;border-collapse:collapse;font-size:0.82rem;margin:0 0 0.75rem">
                    <thead><tr style="border-bottom:2px solid var(--border-color)">
                        <th style="padding:0.3rem 0.5rem;text-align:left"></th>
                        <th style="padding:0.3rem 0.5rem;text-align:left" data-i18n="admin.api.help-col-api">API Account</th>
                        <th style="padding:0.3rem 0.5rem;text-align:left" data-i18n="admin.api.help-col-ai">AI User</th>
                    </tr></thead>
                    <tbody>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-token">Token prefix</td><td style="padding:0.3rem 0.5rem"><code>wk_sys_…</code></td><td style="padding:0.3rem 0.5rem"><code>wk_ai_…</code></td></tr>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-ai">AI / LLM config</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-no">No</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td></tr>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-chat">Chat / Agent Jobs</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-no">No</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td></tr>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-read">Read/write pages</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td></tr>
                        <tr><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-admin">Admin actions</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-blocked">Always blocked</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-blocked">Always blocked</td></tr>
                    </tbody>
                </table>
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.api.help-h4">When to use which</h4>
                <ul style="margin:0 0 0 1.1rem;padding:0">
                    <li style="margin-bottom:0.3rem" data-i18n="admin.api.help-use-api">Use an <strong>API Account</strong> when a script or tool needs to read or write wiki pages — no AI features required.</li>
                    <li data-i18n="admin.api.help-use-ai">Use an <strong>AI User</strong> when you need the wiki to chat, respond in a conversation, or run scheduled Agent Jobs using a language model.</li>
                </ul>
            </div>
        </div>
    </div>

    <!-- AI User help lightbox -->
    <div id="ai-user-help-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content" style="max-width:640px;height:auto;max-height:82vh;overflow-y:auto">
            <button id="ai-user-help-close-btn" class="lightbox-close">&times;</button>
            <h3 style="margin:0 0 0.9rem" data-i18n="admin.ai.help-title">AI Users — How to use</h3>
            <div style="font-size:0.88rem;line-height:1.6;color:var(--text-color)">
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.ai.help-h1">What is an AI User?</h4>
                <p style="margin:0 0 0.75rem" data-i18n="admin.ai.help-p1">An AI User is an account backed by a language model (OpenAI, Anthropic, or any compatible API). It can participate in chat conversations, respond to messages, and run scheduled Agent Jobs — all using its configured model and system prompt.</p>
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.ai.help-h2">How to authenticate</h4>
                <p style="margin:0 0 0.4rem" data-i18n="admin.ai.help-p2">Pass the service token in the <code>Authorization</code> header:</p>
                <pre style="background:var(--bg-alt);border:1px solid var(--border-color);border-radius:4px;padding:0.6rem 0.8rem;font-size:0.8rem;margin:0 0 0.75rem;overflow-x:auto">Authorization: Bearer wk_ai_&lt;token&gt;</pre>
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.ai.help-h3">AI Users vs. API Accounts</h4>
                <table style="width:100%;border-collapse:collapse;font-size:0.82rem;margin:0 0 0.75rem">
                    <thead><tr style="border-bottom:2px solid var(--border-color)">
                        <th style="padding:0.3rem 0.5rem;text-align:left"></th>
                        <th style="padding:0.3rem 0.5rem;text-align:left" data-i18n="admin.api.help-col-ai">AI User</th>
                        <th style="padding:0.3rem 0.5rem;text-align:left" data-i18n="admin.api.help-col-api">API Account</th>
                    </tr></thead>
                    <tbody>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-token">Token prefix</td><td style="padding:0.3rem 0.5rem"><code>wk_ai_…</code></td><td style="padding:0.3rem 0.5rem"><code>wk_sys_…</code></td></tr>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-ai">AI / LLM config</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-no">No</td></tr>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-chat">Chat / Agent Jobs</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-no">No</td></tr>
                        <tr style="border-bottom:1px solid var(--border-color)"><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-read">Read/write pages</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-yes">Yes</td></tr>
                        <tr><td style="padding:0.3rem 0.5rem;color:var(--text-muted)" data-i18n="admin.api.help-row-admin">Admin actions</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-blocked">Always blocked</td><td style="padding:0.3rem 0.5rem" data-i18n="admin.api.help-blocked">Always blocked</td></tr>
                    </tbody>
                </table>
                <h4 style="margin:0 0 0.35rem;font-size:0.9rem" data-i18n="admin.ai.help-h4">When to use an AI User</h4>
                <ul style="margin:0 0 0 1.1rem;padding:0">
                    <li style="margin-bottom:0.3rem" data-i18n="admin.ai.help-use-ai">Use an <strong>AI User</strong> when you want the wiki to respond in chat, run scheduled Agent Jobs, or call the API with AI capabilities.</li>
                    <li data-i18n="admin.ai.help-use-api">Use an <strong>API Account</strong> instead when you only need read/write access from a script — no language model required.</li>
                </ul>
            </div>
        </div>
    </div>

    <!-- Clone AI User lightbox -->
    <div id="clone-ai-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content" style="max-width:520px;height:auto;max-height:82vh;overflow-y:auto">
            <button id="clone-ai-close-btn" class="lightbox-close">&times;</button>
            <h3 style="margin:0 0 0.9rem" data-i18n="admin.ai.clone-title">Clone AI User</h3>
            <div style="font-size:0.85rem;line-height:1.6;color:var(--text-muted);background:var(--bg-alt);border:1px solid var(--border-color);border-radius:6px;padding:0.75rem 0.9rem;margin-bottom:1rem">
                <p style="margin:0 0 0.5rem"><strong style="color:var(--text-color)" data-i18n="admin.ai.clone-why">Why clone an AI User?</strong></p>
                <p style="margin:0 0 0.5rem" data-i18n-html="admin.ai.clone-p1">Cloning lets you create multiple AI Users backed by the same model, each with a different <em>System Prompt</em> that defines a specific role or area of expertise. That way, the AI already knows its job the moment you #mention it — no need to re-explain in every message.</p>
                <p style="margin:0 0 0.4rem" data-i18n="admin.ai.clone-examples">Examples:</p>
                <ul style="margin:0 0 0 1.1rem;padding:0">
                    <li style="margin-bottom:0.25rem" data-i18n-html="admin.ai.clone-ex-po"><strong>#botPO</strong> — <em>"Think like a Product Owner. Focus on user value, acceptance criteria and backlog priorities. Stay within the product domain."</em></li>
                    <li style="margin-bottom:0.25rem" data-i18n-html="admin.ai.clone-ex-dev"><strong>#botDev</strong> — <em>"You are a senior backend developer. Prefer code over prose. Be concise."</em></li>
                    <li data-i18n-html="admin.ai.clone-ex-qa"><strong>#botQA</strong> — <em>"You are a QA engineer. Think in test cases, edge cases and failure modes."</em></li>
                </ul>
            </div>
            <div class="form-group" style="margin-bottom:1.1rem">
                <label style="font-size:0.85rem;font-weight:600;display:block;margin-bottom:0.35rem" data-i18n="admin.ai.clone-name-label">Name for the new AI User</label>
                <input type="text" id="clone-ai-name" class="form-control" placeholder="e.g. botPO" data-i18n-placeholder="admin.ai.clone-name-ph" autocomplete="off">
            </div>
            <div style="display:flex;justify-content:flex-end;gap:0.5rem">
                <button id="clone-ai-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="clone-ai-confirm-btn" class="btn btn-green" data-i18n="admin.ai.clone-confirm">Clone</button>
            </div>
        </div>
    </div>

    <!-- New Page lightbox -->
    <div id="new-page-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="new-page-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="new.page-dialog-title">New Page</h3>
            <div class="form-group">
                <label class="form-label" data-i18n="new.page-name-label">Name</label>
                <input id="new-page-name" type="text" class="form-control" data-i18n-placeholder="new.untitled-page" placeholder="Untitled Page">
            </div>
            <div id="new-page-template-group" class="form-group hidden">
                <label class="form-label" data-i18n="new.page-template-label">Template</label>
                <div id="new-page-template-list" class="new-page-template-list"></div>
            </div>
            <div class="lightbox-footer">
                <button id="new-page-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="new-page-create-btn" class="btn btn-green" data-i18n="btn.create">Create</button>
            </div>
        </div>
    </div>

    <?php if ($mailConfigured === '1'): ?>
    <div id="share-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="share-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="share.dialog-title">Share Page</h3>
            <div class="share-form-grid">
                <label class="share-grid-label" data-i18n="share.subject-label">Subject</label>
                <input id="share-subject" type="text" class="form-control">

                <label class="share-grid-label" data-i18n="share.to-label">To</label>
                <div class="share-to-col">
                    <div class="share-to-options">
                        <label class="share-to-option">
                            <input type="radio" name="share-to" value="everyone" checked>
                            <span data-i18n="share.to-everyone">Everyone</span>
                        </label>
                        <label class="share-to-option">
                            <input type="radio" name="share-to" value="specific">
                            <span data-i18n="share.to-specific">Specific recipients</span>
                        </label>
                    </div>
                    <div id="share-recipient-wrap" class="share-recipient-wrap hidden">
                        <div id="share-chips-input" class="share-chips-input">
                            <input id="share-typeahead" type="text" class="share-typeahead" placeholder="Type a name…" autocomplete="off">
                        </div>
                        <ul id="share-suggestions" class="share-suggestions hidden"></ul>
                    </div>
                </div>

                <div class="share-message-section">
                    <label class="form-label" data-i18n="share.message-label">Message</label>
                    <textarea id="share-message" class="form-control share-message"></textarea>
                </div>
            </div>
            <div class="lightbox-footer">
                <button id="share-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="share-send-btn" class="btn btn-green" data-i18n="share.send-btn">Send e-mail</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div id="new-diagram-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="new-diagram-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="new.diagram-dialog-title">New Diagram</h3>
            <div class="form-group">
                <label class="form-label" data-i18n="new.diagram-name-label">Name</label>
                <input id="new-diagram-name" type="text" class="form-control" data-i18n-placeholder="new.untitled-diagram" placeholder="Untitled Diagram">
            </div>
            <div id="new-diagram-template-group" class="form-group hidden">
                <label class="form-label" data-i18n="new.diagram-template-label">Template</label>
                <div id="new-diagram-template-list" class="new-page-template-list"></div>
            </div>
            <div class="lightbox-footer">
                <button id="new-diagram-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="new-diagram-create-btn" class="btn btn-green" data-i18n="btn.create">Create</button>
            </div>
        </div>
    </div>

    <!-- Chat topic edit lightbox -->
    <div id="chat-topic-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content lightbox-content-sm">
            <button id="chat-topic-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="chat-topic.title">Chat Settings</h3>
            <label class="form-label" data-i18n="chat-topic.topic-label">Topic</label>
            <div class="form-group chat-topic-input-group">
                <textarea id="chat-topic-input" class="form-control" rows="3" data-i18n-placeholder="chat-topic.ph" placeholder="What is this chat about?"></textarea>
                <div id="chat-topic-emoji-picker" class="chat-emoji-picker hidden"></div>
            </div>
            <?php /* Auto-purge. One select rather than a checkbox plus two groups: a thread has
                     one retention rule, and half-configured controls are how a thread gets
                     trimmed in a way nobody intended. */ ?>
            <div class="chat-settings-section">
                <label class="form-label" for="chat-retention-select" data-i18n="chat-topic.retention-label">Auto-purge</label>
                <select id="chat-retention-select" class="form-control"></select>
                <p id="chat-retention-effect" class="pref-hint"></p>
            </div>
            <div class="lightbox-footer">
                <button id="chat-topic-emoji-btn" class="btn btn-icon btn-secondary chat-emoji-btn" title="Emoji" style="margin-right:auto">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2"/><line x1="9" y1="9" x2="9.01" y2="9"/><line x1="15" y1="9" x2="15.01" y2="9"/></svg>
                </button>
                <button id="chat-topic-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
                <button id="chat-topic-save-btn" class="btn btn-green" data-i18n="btn.save">Save</button>
            </div>
        </div>
    </div>

    <div id="ai-processing-modal" class="lightbox-overlay hidden" style="z-index:1100">
        <div class="lightbox-content lightbox-content-sm ai-processing-content">
            <div class="ai-processing-spinner"></div>
            <p id="ai-processing-label" class="ai-processing-label"><span class="ai-processing-icon">🤖</span><span id="ai-processing-name">AI</span> is thinking…</p>
            <div id="ai-status-panel" class="ai-status-panel hidden">
                <div id="ai-status-step" class="ai-status-step"></div>
                <div id="ai-status-meta" class="ai-status-meta"></div>
                <div id="ai-status-timer" class="ai-status-timer">0s</div>
            </div>
            <button id="ai-processing-cancel-btn" class="btn btn-secondary" data-i18n="btn.cancel">Cancel</button>
        </div>
    </div>

    <div id="toast"><span id="toast-message"></span></div>
    <?php /* Sticky notifications, stacked above the transient toast so the two never
           overlap. Emptied only by the reader clicking a close button. */ ?>
    <div id="toast-stack" class="toast-stack"></div>

    <?php if (AUTHENTICATION_ENABLED && isset($_SESSION['user'])): ?>
    <div id="preferences-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content prefs-content">
            <button id="preferences-lightbox-close-btn" class="lightbox-close">&times;</button>
            <h3 data-i18n="prefs.title">My Preferences</h3>
            <!-- The body scrolls and the header and footer do not: the settings have
                 outgrown a fixed box once already, and Save must stay reachable. -->
            <div class="prefs-body">
            <div class="form-group">
                <label data-i18n="prefs.name-label">Name</label>
                <input type="text" class="form-control" value="<?php echo htmlspecialchars($_SESSION['user']['name'] ?? ''); ?>" readonly>
            </div>
            <div class="form-group">
                <label data-i18n="prefs.avatar-label">Avatar</label>
                <!-- Filled by modules/preferences once the options have loaded. -->
                <div id="pref-avatar-slot"></div>
                <p class="pref-hint pref-hint-flush" data-i18n="prefs.avatar-hint">Shown beside your chat messages and comments. Without one it is your initial.</p>
            </div>
            <div class="form-group">
                <label for="pref-email" data-i18n="prefs.email-label">Email</label>
                <input type="email" id="pref-email" class="form-control" data-i18n-placeholder="prefs.email-ph" placeholder="your@email.com">
                <p class="pref-hint" data-i18n="prefs.email-hint">Where notifications are sent. Leave blank to use your login address.</p>
            </div>
            <!-- Shown by modules/preferences when this wiki offers both ways of signing in,
                 or the account already has both (so one can be removed). -->
            <div class="form-group hidden" id="pref-signin-group">
                <label data-i18n="prefs.signin-label">Sign-in methods</label>
                <div id="pref-signin" class="pref-signin"></div>
                <p class="pref-hint pref-hint-flush" data-i18n="prefs.signin-hint">Either way reaches this same account, with your pages, chats and mentions.</p>
            </div>
            <div class="form-group">
                <label data-i18n="prefs.font-label">Font</label>
                <div style="display:flex;gap:0.5rem;margin-top:0.25rem">
                    <button class="btn btn-sm" data-font-val="sans" data-i18n="prefs.font-system">System</button>
                    <button class="btn btn-sm" data-font-val="source" data-i18n="prefs.font-source">Source Sans</button>
                    <button class="btn btn-sm" data-font-val="serif" data-i18n="prefs.font-serif">Serif</button>
                    <button class="btn btn-sm" data-font-val="mono" data-i18n="prefs.font-mono">Mono</button>
                </div>
            </div>
            <!-- Two sizes, applied live while a slider moves (modules/preferences); Cancel
                 puts back what was there. Interface = the root size; Text = content, on top. -->
            <div class="form-group">
                <label for="pref-ui-scale" data-i18n="prefs.ui-size-label">Interface size</label>
                <div class="pref-slider-row">
                    <input type="range" id="pref-ui-scale" class="pref-slider" min="80" max="150" step="5" value="100">
                    <output id="pref-ui-scale-val" class="pref-slider-val" for="pref-ui-scale">100%</output>
                    <button type="button" class="btn btn-sm btn-secondary" data-scale-reset="ui" data-i18n="prefs.size-reset">Reset</button>
                </div>
                <p class="pref-hint pref-hint-flush" data-i18n="prefs.ui-size-hint">The sidebar, labels, buttons and dialogs.</p>
            </div>
            <div class="form-group">
                <label for="pref-text-scale" data-i18n="prefs.size-label">Text size</label>
                <div class="pref-slider-row">
                    <input type="range" id="pref-text-scale" class="pref-slider" min="70" max="150" step="5" value="90">
                    <output id="pref-text-scale-val" class="pref-slider-val" for="pref-text-scale">90%</output>
                    <button type="button" class="btn btn-sm btn-secondary" data-scale-reset="text" data-i18n="prefs.size-reset">Reset</button>
                </div>
                <p class="pref-text-sample" data-i18n="prefs.text-sample">Pages, lists, chat and the editor show their text at this size.</p>
                <p class="pref-hint pref-hint-flush" data-i18n="prefs.text-size-hint">Relative to the interface size, so making the interface larger makes the text larger too.</p>
            </div>
            <div class="form-group">
                <label data-i18n="prefs.lang-label">Language</label>
                <div class="pref-lang-options">
                    <button class="lang-option" data-lang="en">🇬🇧 English</button>
                    <button class="lang-option" data-lang="da">🇩🇰 Dansk</button>
                    <button class="lang-option" data-lang="sv">🇸🇪 Svenska</button>
                    <button class="lang-option" data-lang="es">🇪🇸 Español</button>
                    <button class="lang-option" data-lang="fr">🇫🇷 Français</button>
                    <button class="lang-option" data-lang="de">🇩🇪 Deutsch</button>
                    <button class="lang-option" data-lang="zh">🇨🇳 简体中文</button>
                    <button class="lang-option" data-lang="hi">🇮🇳 हिन्दी</button>
                    <button class="lang-option" data-lang="ja">🇯🇵 日本語</button>
                </div>
            </div>
            <?php if ($mailConfigured === '1'): ?>
            <div class="form-group">
                <label class="pref-check"><input type="checkbox" id="pref-daily-digest"> <span data-i18n="prefs.digest-label">Subscribe to daily updates</span></label>
                <p class="pref-hint" data-i18n="prefs.digest-hint">One email a day summarising pages created or updated in the last 24 hours.</p>
            </div>
            <?php if (in_array($userRole, ['admin', 'editor'], true)): ?>
            <div class="form-group">
                <label class="pref-check"><input type="checkbox" id="pref-notify-agent-jobs"> <span data-i18n="prefs.job-notify-label">Email me when my AI jobs finish</span></label>
                <p class="pref-hint" data-i18n="prefs.job-notify-hint">For /aiJob requests, which run in the background. The result is always posted back into the chat thread as well.</p>
            </div>
            <?php endif; ?>
            <?php endif; ?>
            </div>
            <div class="lightbox-footer">
                <button id="preferences-save-btn" class="btn btn-blue" data-i18n="prefs.save-btn">Save</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($userRole === 'admin'): ?>
    <div id="admin-lightbox" class="lightbox-overlay hidden">
        <div class="lightbox-content admin-lightbox-content">
            <button id="admin-lightbox-close-btn" class="lightbox-close">&times;</button>

            <div class="admin-header">
                <h3 data-i18n="admin.title">Admin</h3>
                <div class="admin-group-bar">
                    <button class="admin-group active" data-group="users"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg><span data-i18n="admin.group.users">Users</span></button>
                    <button class="admin-group" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="2"/><rect x="9" y="9" width="6" height="6"/><line x1="9" y1="1" x2="9" y2="4"/><line x1="15" y1="1" x2="15" y2="4"/><line x1="9" y1="20" x2="9" y2="23"/><line x1="15" y1="20" x2="15" y2="23"/><line x1="20" y1="9" x2="23" y2="9"/><line x1="20" y1="14" x2="23" y2="14"/><line x1="1" y1="9" x2="4" y2="9"/><line x1="1" y1="14" x2="4" y2="14"/></svg><span data-i18n="admin.group.ai">AI</span></button>
                    <button class="admin-group" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg><span data-i18n="admin.group.monitoring">Monitoring</span></button>
                    <button class="admin-group" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"/></svg><span data-i18n="admin.group.content">Content</span></button>
                </div>
            </div>
            <div class="admin-tab-bar">
                <button class="admin-tab active" data-tab="users" data-group="users"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg><span data-i18n="admin.tab.users">Users</span></button>
                <button class="admin-tab" data-tab="requests" data-group="users"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><line x1="20" y1="8" x2="20" y2="14"/><line x1="23" y1="11" x2="17" y2="11"/></svg><span data-i18n="admin.tab.requests">Requests</span> <span id="admin-requests-badge" class="admin-badge hidden"></span></button>
                <button class="admin-tab" data-tab="api" data-group="users"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.78 7.78 5.5 5.5 0 0 1 7.78-7.78zm0 0L15.5 7.5m0 0l3 3L22 7l-3-3m-3.5 3.5L19 4"/></svg><span data-i18n="admin.tab.api">API Accounts</span></button>
                <button class="admin-tab hidden" data-tab="ai" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="8" width="18" height="12" rx="2"/><path d="M12 8V4"/><circle cx="12" cy="3" r="1"/><circle cx="9" cy="14" r="1"/><circle cx="15" cy="14" r="1"/></svg><span data-i18n="admin.tab.ai">AI Users</span></button>
                <button class="admin-tab hidden" data-tab="llm" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/></svg><span data-i18n="admin.tab.llm">LLM Providers</span></button>
                <button class="admin-tab hidden" data-tab="jobs" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg><span data-i18n="admin.tab.jobs">Agent Jobs</span></button>
                <button class="admin-tab hidden" data-tab="oneoff" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg><span data-i18n="admin.tab.oneoff">One-off Jobs</span></button>
                <button class="admin-tab hidden" data-tab="mcp" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22v-5"/><path d="M9 8V2"/><path d="M15 8V2"/><path d="M18 8v5a4 4 0 0 1-4 4h-4a4 4 0 0 1-4-4V8z"/></svg><span data-i18n="admin.tab.mcp">MCP Servers</span></button>
                <button class="admin-tab hidden" data-tab="skills" data-group="ai"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg><span data-i18n="admin.tab.skills">Skills</span></button>
                <button class="admin-tab hidden" data-tab="logs" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg><span data-i18n="admin.tab.logs">Access Log</span></button>
                <button class="admin-tab hidden" data-tab="errorlog" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg><span data-i18n="admin.tab.errorlog">Error Log</span></button>
                <button class="admin-tab hidden" data-tab="audit" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><polyline points="9 12 11 14 15 10"/></svg><span data-i18n="admin.tab.audit">Audit Log</span></button>
                <button class="admin-tab hidden" data-tab="diagnostics" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg><span data-i18n="admin.tab.diag">Diagnostics</span></button>
                <button class="admin-tab hidden" data-tab="realtime" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/></svg><span data-i18n="admin.tab.realtime">Mercure</span></button>
                <button class="admin-tab hidden" data-tab="sysinfo" data-group="monitoring"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg><span data-i18n="admin.tab.sysinfo">Wiki Info</span></button>
                <button class="admin-tab hidden" data-tab="reindex" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg><span data-i18n="admin.tab.reindex">Index</span></button>
                <button class="admin-tab hidden" data-tab="deleted" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" y1="11" x2="10" y2="17"/><line x1="14" y1="11" x2="14" y2="17"/></svg><span data-i18n="admin.tab.deleted">Deleted</span></button>
                <button class="admin-tab hidden" data-tab="retention" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/></svg><span data-i18n="admin.tab.retention">Retention</span></button>
                <button class="admin-tab hidden" data-tab="metadata" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg><span data-i18n="admin.tab.metadata">Metadata</span></button>
                <button class="admin-tab hidden" data-tab="maps" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg><span data-i18n="admin.tab.maps">Maps</span></button>
                <button class="admin-tab hidden" data-tab="taxonomy" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="10" width="6" height="5" rx="1"/><rect x="15" y="17" width="6" height="5" rx="1"/><path d="M6 9v10h9"/><path d="M6 12.5h9"/></svg><span data-i18n="admin.tab.taxonomy">Taxonomy</span></button>
                <button class="admin-tab hidden" data-tab="workflows" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="6" height="6" rx="1"/><rect x="15" y="15" width="6" height="6" rx="1"/><path d="M9 6h5a3 3 0 0 1 3 3v6"/><polyline points="14 12 17 15 20 12"/></svg><span data-i18n="admin.tab.workflows">Workflows</span></button>
                <button class="admin-tab hidden" data-tab="generators" data-group="content"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/></svg><span data-i18n="admin.tab.generators">Generators</span></button>
            </div>

            <!-- Users pane -->
            <div id="admin-pane-users" class="admin-pane">
                <div id="admin-users-table" class="admin-scroll-area"></div>
                <?php /* One hint per mode: the data-i18n key is chosen here, since the i18n pass replaces
                       the text with whatever its key says — a single key read "added via the
                       Requests tab" on wikis that have no Requests tab. */
                $hintKey = wiki_auth_offers('password') ? 'admin.role-hint-password'
                         : (wiki_auth_mode() === 'sso+email' ? 'admin.role-hint-mixed'
                         : (wiki_auth_offers('email') ? 'admin.role-hint-email' : 'admin.role-hint')); ?>
                <p class="admin-role-hint" data-i18n="<?php echo $hintKey; ?>" style="margin-top:0.75rem"></p>
            </div>

            <!-- Requests pane -->
            <div id="admin-pane-requests" class="admin-pane hidden">
                <div id="admin-provisioning"></div>
                <div id="admin-requests-table" class="admin-scroll-area"></div>
            </div>

            <!-- Logs pane -->
            <div id="admin-pane-logs" class="admin-pane hidden">
                <div class="admin-log-toolbar">
                    <select id="admin-log-date" class="form-control admin-log-date-select"></select>
                    <button id="admin-log-refresh-btn" class="btn btn-sm btn-secondary" data-i18n="btn.refresh">&#8635; Refresh</button>
                </div>
                <div id="admin-log-entries" class="admin-scroll-area"></div>
            </div>

            <!-- Audit Log pane -->
            <div id="admin-pane-audit" class="admin-pane hidden">
                <div class="admin-log-toolbar">
                    <label class="admin-ai-switch-row" style="margin-right:auto">
                        <input type="checkbox" id="admin-audit-enabled" class="space-settings-switch">
                        <span data-i18n="admin.audit.enable">Record page changes</span>
                    </label>
                    <select id="admin-audit-date" class="form-control admin-log-date-select"></select>
                    <select id="admin-audit-user" class="form-control admin-log-date-select"></select>
                    <button id="admin-audit-refresh-btn" class="btn btn-sm btn-secondary" data-i18n="btn.refresh">&#8635; Refresh</button>
                </div>
                <p id="admin-audit-hint" class="form-hint" data-i18n="admin.audit.hint">Off by default. When on, page creates, updates, deletes, renames, attachments and tag changes are appended to LOG_DIR/audit/ as JSON Lines — including attempts that were refused.</p>
                <div id="admin-audit-entries" class="admin-scroll-area"></div>
            </div>

            <!-- Error Log pane -->
            <div id="admin-pane-errorlog" class="admin-pane hidden">
                <div class="admin-log-toolbar">
                    <select id="admin-diag-error-log-select" class="form-control admin-log-date-select"></select>
                    <button id="admin-diag-error-log-refresh-btn" class="btn btn-sm btn-secondary" data-i18n="btn.refresh">&#8635; Refresh</button>
                </div>
                <div id="admin-diag-error-log-output" class="admin-scroll-area"></div>
            </div>

            <!-- AI Users pane -->
            <div id="admin-pane-ai" class="admin-pane hidden">
                <div id="admin-ai-list" class="admin-scroll-area"></div>
            </div>

            <!-- API Accounts pane -->
            <div id="admin-pane-api" class="admin-pane hidden">
                <div id="admin-api-list" class="admin-scroll-area"></div>
            </div>

            <!-- Agent Jobs pane -->
            <div id="admin-pane-jobs" class="admin-pane hidden">
                <div id="admin-jobs-list" class="admin-scroll-area"></div>
            </div>

            <!-- One-off jobs pane: /aiJob and background AI replies, read-only (modules/admin) -->
            <div id="admin-pane-oneoff" class="admin-pane hidden">
                <div id="admin-oneoff-list" class="admin-scroll-area"></div>
            </div>

            <!-- LLM Providers pane -->
            <div id="admin-pane-llm" class="admin-pane hidden">
                <div id="admin-llm-list" class="admin-scroll-area"></div>
            </div>

            <!-- MCP Servers pane -->
            <div id="admin-pane-mcp" class="admin-pane hidden">
                <div id="admin-mcp-list" class="admin-scroll-area"></div>
            </div>

            <!-- Deleted Pages pane -->
            <div id="admin-pane-deleted" class="admin-pane hidden">
                <div id="admin-deleted-list" class="admin-scroll-area"></div>
            </div>

            <!-- Index Pages pane -->
            <!-- Retention policies pane: chat, mentions, logs and run histories (built in modules/admin/retention.js) -->
            <div id="admin-pane-retention" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div id="admin-retention-body" class="admin-reindex-body admin-retention-body"></div>
                </div>
            </div>

            <div id="admin-pane-skills" class="admin-pane hidden">
                <div id="admin-skills-list" class="admin-scroll-area"></div>
            </div>

            <div id="admin-pane-workflows" class="admin-pane hidden">
                <div id="admin-workflows-list" class="admin-scroll-area"></div>
            </div>

            <!-- Page generators: every template in the wiki (built in modules/admin/generators.js) -->
            <div id="admin-pane-generators" class="admin-pane hidden">
                <div id="admin-generators-list" class="admin-scroll-area"></div>
            </div>

            <!-- Page metadata (front matter) pane -->
            <div id="admin-pane-metadata" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div class="admin-reindex-body">
                        <p class="admin-reindex-desc" data-i18n="admin.metadata.desc"></p>
                        <div class="form-group">
                            <label class="admin-ai-switch-boxed" for="admin-fm-expose-ai">
                                <input type="checkbox" id="admin-fm-expose-ai">
                                <span data-i18n="admin.metadata.expose-ai">Show front matter to AI users and MCP clients</span>
                            </label>
                            <p class="pref-hint" data-i18n="admin.metadata.expose-ai-hint"></p>
                        </div>
                        <button id="admin-fm-save" class="btn btn-blue" data-i18n="btn.save">Save</button>
                    </div>
                </div>
            </div>

            <!-- Maps pane (maps.php): the ```map blocks in pages -->
            <div id="admin-pane-maps" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div class="admin-reindex-body">
                        <p class="admin-reindex-desc" data-i18n="admin.maps.desc"></p>
                        <div class="form-group">
                            <label class="admin-ai-switch-boxed" for="admin-maps-enabled">
                                <input type="checkbox" id="admin-maps-enabled">
                                <span data-i18n="admin.maps.enabled">Draw maps in pages</span>
                            </label>
                            <p class="pref-hint" data-i18n="admin.maps.enabled-hint"></p>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="admin-maps-geocoder" data-i18n="admin.maps.geocoder">Address lookup service</label>
                            <input type="text" id="admin-maps-geocoder" class="form-control" spellcheck="false">
                            <p class="pref-hint" data-i18n="admin.maps.geocoder-hint"></p>
                        </div>
                        <div id="admin-maps-tiles"></div>
                        <button id="admin-maps-save" class="btn btn-blue" data-i18n="btn.save">Save</button>
                    </div>
                </div>
            </div>

            <div id="admin-pane-taxonomy" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div class="admin-taxonomy-body">
                        <p class="admin-reindex-desc" data-i18n="admin.tax.desc"></p>
                        <div id="admin-taxonomy-root"></div>
                    </div>
                </div>
            </div>

            <div id="admin-pane-reindex" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div class="admin-reindex-body">
                        <p class="admin-reindex-desc" data-i18n="admin.reindex.desc"></p>
                        <div class="admin-reindex-controls">
                            <label class="admin-reindex-label" data-i18n="admin.reindex.space-label"></label>
                            <select id="admin-reindex-space" class="form-control admin-reindex-select"></select>
                            <button id="admin-reindex-btn" class="btn btn-blue" data-i18n="admin.reindex.btn">Rebuild Index</button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Mercure / realtime pane -->
            <div id="admin-pane-realtime" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div id="admin-rt-body"></div>
                </div>
            </div>

            <!-- Wiki Info pane -->
            <div id="admin-pane-sysinfo" class="admin-pane hidden">
                <div class="admin-scroll-area">
                    <div id="admin-sysinfo-body"></div>
                </div>
            </div>

            <!-- Diagnostics pane -->
            <div id="admin-pane-diagnostics" class="admin-pane hidden">
            <div class="admin-scroll-area admin-diag-scroll">
                <div class="admin-diag-section">
                    <div class="admin-diag-header">
                        <strong data-i18n="admin.diag.email-section">Test Email</strong>
                        <button id="admin-diag-email-btn" class="btn btn-sm btn-secondary" data-i18n="admin.diag.email-btn">Send test email to my address</button>
                    </div>
                    <div id="admin-diag-email-status" class="admin-diag-status"></div>
                </div>
                <div class="admin-diag-section">
                    <div class="admin-diag-header">
                        <strong data-i18n="admin.diag.php-log">PHP Error Log</strong>
                        <button class="btn btn-sm btn-secondary admin-diag-refresh-btn" data-log-type="php" data-output="admin-diag-php-output" data-i18n="btn.refresh">&#8635; Refresh</button>
                    </div>
                    <div id="admin-diag-php-output" class="admin-diag-output"></div>
                </div>
                <div class="admin-diag-section">
                    <div class="admin-diag-header">
                        <strong data-i18n="admin.diag.nginx-error">NGINX Error Log</strong>
                        <button class="btn btn-sm btn-secondary admin-diag-refresh-btn" data-log-type="nginx_error" data-output="admin-diag-nginx-error-output" data-i18n="btn.refresh">&#8635; Refresh</button>
                    </div>
                    <div id="admin-diag-nginx-error-output" class="admin-diag-output"></div>
                </div>
                <div class="admin-diag-section">
                    <div class="admin-diag-header">
                        <strong data-i18n="admin.diag.nginx-access">NGINX Access Log</strong>
                        <button class="btn btn-sm btn-secondary admin-diag-refresh-btn" data-log-type="nginx_access" data-output="admin-diag-nginx-access-output" data-i18n="btn.refresh">&#8635; Refresh</button>
                    </div>
                    <div id="admin-diag-nginx-access-output" class="admin-diag-output"></div>
                </div>
            </div><!-- end admin-diag-scroll -->
            </div>

            <!-- Footer (context-sensitive per tab) -->
            <div class="lightbox-footer">
                <div id="admin-footer-users" class="admin-footer-pane">
                    <span id="admin-dirty-notice" class="admin-dirty-notice hidden" data-i18n="admin.unsaved">Unsaved changes</span>
                    <?php $addKey = wiki_auth_offers('password') ? 'admin.users.add-user-btn' : 'admin.users.add-otp-btn'; ?>
                    <button id="admin-otp-add-btn" class="btn btn-blue btn-sm hidden" data-i18n="<?php echo $addKey; ?>"><?php echo wiki_auth_offers('password') ? '+ Add User' : '+ Add OTP User'; ?></button>
                    <button id="admin-save-btn" class="btn btn-green" data-i18n="admin.save-btn" disabled>Save Changes</button>
                </div>
                <div id="admin-footer-requests" class="admin-footer-pane hidden">
                    <span id="admin-requests-count" class="admin-log-count"></span>
                </div>
                <div id="admin-footer-logs" class="admin-footer-pane hidden">
                    <span id="admin-log-count" class="admin-log-count"></span>
                </div>
                <div id="admin-footer-errorlog" class="admin-footer-pane hidden"></div>
                <div id="admin-footer-diagnostics" class="admin-footer-pane hidden"></div>
                <div id="admin-footer-ai" class="admin-footer-pane hidden">
                    <button id="admin-ai-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.new-ai-btn">+ New AI User</button>
                </div>
                <div id="admin-footer-api" class="admin-footer-pane hidden">
                    <button id="admin-api-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.new-api-btn">+ New API Account</button>
                </div>
                <div id="admin-footer-jobs" class="admin-footer-pane hidden">
                    <button id="admin-jobs-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.jobs.add-btn">+ New Agent Job</button>
                </div>
                <div id="admin-footer-oneoff" class="admin-footer-pane hidden">
                    <button id="admin-oneoff-refresh-btn" class="btn btn-secondary btn-sm" data-i18n="btn.refresh">&#8635; Refresh</button>
                </div>
                <div id="admin-footer-llm" class="admin-footer-pane hidden">
                    <button id="admin-llm-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.llm.new-btn">+ New LLM Provider</button>
                    <button id="admin-llm-quick-btn" class="btn btn-secondary btn-sm" data-i18n="setup.llm.quick-btn">Quick setup…</button>
                </div>
                <div id="admin-footer-skills" class="admin-footer-pane hidden">
                    <button id="admin-skills-import-btn" class="btn btn-secondary btn-sm" data-i18n="admin.skills.import-btn">Import…</button>
                    <button id="admin-skills-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.skills.new-btn">+ New Skill</button>
                </div>
                <div id="admin-footer-mcp" class="admin-footer-pane hidden">
                    <button id="admin-mcp-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.mcp.new-btn">+ New MCP Server</button>
                </div>
                <div id="admin-footer-deleted" class="admin-footer-pane hidden">
                    <span id="admin-deleted-count" class="admin-log-count"></span>
                </div>
                <div id="admin-footer-reindex" class="admin-footer-pane hidden"></div>
                <div id="admin-footer-workflows" class="admin-footer-pane hidden">
                    <button id="admin-workflows-add-btn" class="btn btn-blue btn-sm" data-i18n="admin.wf.add-btn">+ New Workflow</button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
    <script>
        window.WIKI_ROLE       = '<?php echo htmlspecialchars($userRole); ?>';
        window.WIKI_USER_EMAIL = '<?php echo htmlspecialchars($_SESSION['user']['email'] ?? ''); ?>';
        window.WIKI_USER_SUB   = '<?php echo htmlspecialchars($_SESSION['user']['sub']   ?? ''); ?>';
        window.WIKI_USER_UID   = <?php echo (int)($_SESSION['user']['uid'] ?? 0); ?>;
        window.WIKI_USER_NAME  = '<?php echo htmlspecialchars($_SESSION['user']['name']  ?? ''); ?>';
        window.WIKI_USER_FONT      = '<?php echo htmlspecialchars($userFont); ?>';
        window.WIKI_USER_UI_SCALE   = <?php echo (int)$userDisplay['ui']; ?>;
        window.WIKI_USER_TEXT_SCALE = <?php echo (int)$userDisplay['text']; ?>;
        window.WIKI_USER_SPACES  = <?php echo json_encode($_SESSION['user']['spaces'] ?? null); ?>; // null = all spaces
        window.WIKI_SETUP_AUTOSHOW = <?php echo $setupAutoshow ? 'true' : 'false'; ?>; // open the setup checklist on load (setup.php)
        // Whether ```map blocks are drawn, and the tile layer for each map type (maps.php).
        window.WIKI_MAPS = <?php echo json_encode(wiki_map_client_config(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES); ?>;
        // The largest upload PHP will accept: the smaller of upload_max_filesize and post_max_size.
        // A web server or proxy in front can be stricter still; that answers 413, which api.js names.
        window.WIKI_MAX_UPLOAD = <?php echo (int)(function () {
            $bytes = function ($v) { $v = trim((string)$v); if ($v === '') return 0; $n = (float)$v;
                switch (strtolower(substr($v, -1))) { case 'g': $n *= 1024; case 'm': $n *= 1024; case 'k': $n *= 1024; }
                return (int)$n; };
            $u = $bytes(ini_get('upload_max_filesize')); $p = $bytes(ini_get('post_max_size'));
            return ($p > 0 && $p < $u) ? $p : $u;
        })(); ?>;
        window.WIKI_SESSION_TIMEOUT = <?php echo (AUTHENTICATION_ENABLED && defined('SESSION_TIMEOUT') && empty($_SESSION['remembered'])) ? (int)SESSION_TIMEOUT : 0; ?>;
        window.WIKI_AUTH_MODE = '<?php echo wiki_auth_mode(); ?>';   // off | sso | sso+email | email | password | invalid
        window.WIKI_SEARCH_ENGINE = '<?php echo defined('SEARCH_ENGINE') ? SEARCH_ENGINE : 'basic'; ?>';
    </script>
    <script src="script.js?v=<?php echo filemtime(__DIR__ . '/script.js'); ?>" type="module"></script>

    <?php if (AUTHENTICATION_ENABLED && isset($_SESSION['user'])): ?>
    <div id="session-warning" class="session-warning hidden">
        <span id="session-warning-text"></span>
        <button id="session-stay-btn" class="btn btn-sm btn-blue" data-i18n="session.stay">Stay logged in</button>
    </div>
    <?php endif; ?>
</body>
</html>