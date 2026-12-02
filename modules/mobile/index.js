// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
// Mobile layout controller.
//
// One signal drives everything: `state.isMobile` + a `body.mobile` class.
// It's computed from the user's display-mode override ('auto' | 'desktop' |
// 'mobile') and, when 'auto', the viewport width via matchMedia. All mobile
// styling keys off `body.mobile` (NOT a bare @media query) so a manual override
// works on any screen — a phone user can force the full desktop UI and a desktop
// user can preview mobile.
import { state } from '../core/state.js';
import { showToast } from '../core/utils.js';
import { t } from '../i18n/index.js';
import { isBigFolder, findItemsByPath } from '../file_tree/index.js';

const MOBILE_MQ = window.matchMedia('(max-width: 768px)');
const MODES = ['auto', 'desktop', 'mobile'];

const computeIsMobile = () => {
    if (state.displayMode === 'mobile')  return true;
    if (state.displayMode === 'desktop') return false;
    return MOBILE_MQ.matches; // 'auto'
};

const closeDrawer = () => {
    document.querySelector('.app-container')?.classList.remove('sidebar-mobile-open');
};

// Apply the current effective mode to the DOM. Mobile and desktop keep
// independent sidebar states: entering mobile drops the desktop "collapsed"
// class (the drawer has its own open/close), leaving mobile restores it.
const apply = () => {
    const isMobile  = computeIsMobile();
    state.isMobile  = isMobile;
    const container = document.querySelector('.app-container');
    document.body.classList.toggle('mobile', isMobile);

    if (isMobile) {
        container?.classList.remove('sidebar-collapsed');
        // Mobile editing uses the classic textarea editor only (the inline
        // block editor is desktop-oriented). Force classic in memory without
        // touching the persisted desktop preference.
        state.editMode = 'classic';
    } else {
        closeDrawer();
        state.editMode = localStorage.getItem('wiki_editMode') || 'classic';
        if (localStorage.getItem('sidebarCollapsed') === 'true') {
            container?.classList.add('sidebar-collapsed');
        }
    }
};

const setMode = (mode) => {
    state.displayMode = mode;
    localStorage.setItem('wiki_displayMode', mode);
    apply();
};

export const init = () => {
    apply();

    // Re-evaluate on viewport changes (only affects 'auto').
    MOBILE_MQ.addEventListener('change', apply);

    // Hamburger opens the off-canvas drawer; backdrop / picking a page closes it.
    const container   = document.querySelector('.app-container');
    const menuBtn     = document.getElementById('mobile-menu-btn');
    const backdrop    = document.getElementById('mobile-sidebar-backdrop');
    menuBtn?.addEventListener('click', () => container?.classList.toggle('sidebar-mobile-open'));
    backdrop?.addEventListener('click', closeDrawer);

    // Close the drawer when something opens in the main area — folders (and the
    // folder-browse "up" row) just expand/navigate, so keep the menu open. A files
    // library looks like a folder in the tree but opens its listing in the main area,
    // like a page, so it closes the drawer too; left open, it covers the listing.
    // So does a folder of more than TREE_FOLDER_CAP pages clicked in the *tree*: its pages
    // are not drawn there, so the click opens its listing in the main area too. In the
    // browse pane the same folder opens inside the pane, so the drawer stays.
    const FOLDER_TYPES = new Set(['folder', 'up']);
    const closeOnPageSelect = (e) => {
        if (!state.isMobile) return;
        const item = e.target.closest('.file-item-content, .browse-item-content');
        if (!item) return;
        const type = item.dataset.type;
        const bigInTree = type === 'folder' && item.classList.contains('file-item-content')
            && isBigFolder(findItemsByPath(item.dataset.path));
        if (!FOLDER_TYPES.has(type) || bigInTree) closeDrawer();
    };
    document.getElementById('file-navigator')?.addEventListener('click', closeOnPageSelect);
    document.getElementById('file-browser')?.addEventListener('click', closeOnPageSelect);

    // Display-mode toggle: cycles auto → desktop → mobile → auto.
    document.getElementById('display-mode-btn')?.addEventListener('click', () => {
        const next = MODES[(MODES.indexOf(state.displayMode) + 1) % MODES.length];
        setMode(next);
        showToast(t('mobile.mode-' + next), 'info');
    });
};
