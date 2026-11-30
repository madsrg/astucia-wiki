// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
//
// A page's chat in a folder listing: not a row of its own, a badge on the page.
//
// `Notes/Plan.chat` *is* `Notes/Plan.md`'s thread (page_chat.php) — moved with the page,
// deleted with it, opened from its chat button — so listing it as a separate file only
// showed something nobody handles separately. Every listing of a folder (the sidebar tree,
// the collapsed sidebar's browse pane, the folder view in the main area) runs its items
// through here, so the three cannot disagree about which threads are hidden.
//
// The rule is the convention itself: a `.chat` is a page chat when a `.md` of the same
// name sits in the same folder. A thread with no page beside it — New → Chat — is a
// thread in its own right and keeps its row.

const MD = /\.md$/i;
const CHAT = /\.chat$/i;

/** The page a page chat belongs to (`a/b.chat` → `a/b.md`), or null for anything else. */
export const pageOfChat = (path) => CHAT.test(path || '') ? path.replace(CHAT, '.md') : null;

/** The paths of the page chats among one folder's items (siblings). */
export const pageChatPaths = (items) => {
    const pages = new Set();
    for (const i of items || []) if (MD.test(i.path || '') && i.type !== 'folder') pages.add(i.path.toLowerCase());
    const chats = new Set();
    for (const i of items || []) {
        const page = pageOfChat(i.path);
        if (page && pages.has(page.toLowerCase())) chats.add(i.path);
    }
    return chats;
};

/**
 * One folder's items without its page chats, each page that has one marked `hasChat`.
 * Copies: the tree data in state is left as it is, since other code (treeEntry, the
 * chat's own page) still looks the thread up there.
 */
export const foldPageChats = (items) => {
    const chats = pageChatPaths(items);
    if (!chats.size) return items || [];
    const withChat = new Set([...chats].map(c => pageOfChat(c).toLowerCase()));
    return (items || [])
        .filter(i => !chats.has(i.path))
        .map(i => withChat.has((i.path || '').toLowerCase()) ? { ...i, hasChat: true } : i);
};

/** The badge drawn on a page's icon when it has a chat. Decorative: the row's title says it. */
export const chatBadgeHtml = () =>
    `<span class="page-chat-badge" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z" fill="currentColor" stroke-width="2.5" stroke-linejoin="round"/></svg></span>`;
