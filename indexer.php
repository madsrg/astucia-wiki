<?php
// Astucia Wiki — Copyright (C) 2026 Mads Rotwitt
// Free software under the GNU GPL v3 or later. See LICENSE for the full notice,
// or <https://www.gnu.org/licenses/>. Distributed WITHOUT ANY WARRANTY.
// =================================================================
// PHP WIKI - PAGE INDEXER
// Manages the mapping of persistent IDs to file paths and tags.
// =================================================================

// The announce() hooks below degrade to no-ops when this is absent, but the cron runner and
// the CLI reindex both write content and both have subscribers waiting on the result.
if (is_file(__DIR__ . '/realtime.php')) require_once __DIR__ . '/realtime.php';
// Workflows hook the same funnel, for the same reason: every content write already comes
// through here, so a trigger cannot miss a write path. See workflows.php.
if (is_file(__DIR__ . '/workflows.php')) require_once __DIR__ . '/workflows.php';
// The files-library rules, shared by api.php's library actions and the AI tools.
require_once __DIR__ . '/files_library.php';
// The tag policy lives on the same funnel: updateTags() is where every tag write arrives.
require_once __DIR__ . '/taxonomy.php';
// …and the per-Space front-matter `tags:` sync, which follows every tag change.
require_once __DIR__ . '/space_settings.php';
require_once __DIR__ . '/frontmatter.php';

/**
 * Does a path lie inside a files library (a directory carrying `.filesfolder`)? Walks up
 * from $abs — or from its parent, unless $self — to PAGES_DIR. Lexical rather than
 * realpath(), because the path being created does not exist yet; callers have already
 * stripped `..`. A library holds uploaded files, never wiki content, so api.php refuses
 * creating anything at such a path and execute_ai_tool() refuses an AI the same; the
 * scan below skips libraries for the same reason.
 */
function wiki_inside_files_library(string $abs, bool $self = false): bool {
    $root = rtrim(PAGES_DIR, '/');
    $dir  = rtrim($self ? $abs : dirname($abs), '/');
    while ($dir !== '' && strlen($dir) > strlen($root) && strpos($dir . '/', $root . '/') === 0) {
        if (is_file($dir . '/.filesfolder')) return true;
        $parent = dirname($dir);
        if ($parent === $dir) break;
        $dir = $parent;
    }
    return false;
}

class PageIndexer {
    // Content types that get a stable page id. Defined once because two paths walk the
    // tree — rebuildIndex() behind ?action=indexfiles, and index_sync.php's automatic
    // external-change detection — and if the two sets disagreed, one would index what
    // the other then deleted on its next pass.
    const CONTENT_EXTS = ['md', 'drawio', 'list', 'chat', 'search', 'json'];

    /**
     * One recursive pass over a space's content tree.
     *
     * Exclusions match SearchIndex::scanAndInsert() and the `list` action:
     *  - dot-entries (`.git`, `.gitignore`, `.filesfolder`)
     *  - `index.json` / `graph.json` at the space root — the indexer's own sidecar and
     *    the graph cache. Essential now that `.json` is indexed, or the index would
     *    contain an entry for itself.
     *  - `*.uploads` directories (per-page attachments, not pages)
 *  - files libraries (a directory carrying `.filesfolder`): they hold arbitrary uploaded
 *    files, and a `.md` or `.json` among them is a file somebody stored, not a page — the
 *    tree never shows it, so an id would only make it surface in search and the graph
     * `templates/` is deliberately NOT excluded: template pages have always had ids,
     * and the search layers filter them out separately via wiki_is_template_path().
     *
     * @return array [relative path => mtime] for every indexable file.
     */
    public static function scanContent($directory) {
        $root = rtrim($directory, '/');
        // Every immediate subdirectory of PAGES_DIR is a space with its own index.json
        // (see list_spaces), so a root-level scan stays flat — recursing would give the
        // same file an id in two different indexes.
        $isPagesRoot = defined('PAGES_DIR') && $root === rtrim(PAGES_DIR, '/');
        $found = [];

        $walk = function ($dir, $prefix, $descend) use (&$walk, &$found, $root) {
            $entries = @scandir($dir);
            if ($entries === false) return;
            foreach ($entries as $e) {
                if ($e === '.' || $e === '..' || $e[0] === '.') continue;
                if ($dir === $root && ($e === 'index.json' || $e === 'graph.json')) continue;
                // The wiki-wide taxonomy sits at the root of PAGES_DIR; it is not a page.
                if ($dir === $root && $e === WIKI_TAX_FILE && $root === rtrim(PAGES_DIR, '/')) continue;
                $abs = $dir . '/' . $e;
                $rel = $prefix === '' ? $e : $prefix . '/' . $e;
                if (is_dir($abs)) {
                    if ($descend && substr($e, -8) !== '.uploads' && !file_exists($abs . '/.filesfolder')) $walk($abs, $rel, true);
                    continue;
                }
                if (!in_array(strtolower(pathinfo($e, PATHINFO_EXTENSION)), self::CONTENT_EXTS, true)) continue;
                $found[$rel] = (int)@filemtime($abs);
            }
        };
        $walk($root, '', !$isPagesRoot);
        return $found;
    }

    private $indexFile;
    private $indexData;
    // path → id, built on first lookup. getId() used to scan the whole index, and `list`
    // calls it once per file: 10,000 pages took 1.2 s (100M comparisons) where 2,000 took
    // 55 ms. Kept in step by every write below that adds a page or changes a path, and
    // getId() checks a hit against indexData anyway, so a stale entry costs a rebuild,
    // never a wrong answer.
    private $pathIndex = null;
    private $space;      // which Space this index belongs to; '' is PAGES_DIR itself

    public function __construct($pagesDirectory) {
        $this->indexFile = $pagesDirectory . '/index.json';
        $this->space     = self::spaceOfDir($pagesDirectory);
        $this->loadIndex();
    }

    /**
     * The Space name a content directory belongs to, '' for PAGES_DIR itself.
     *
     * Every immediate subdirectory of PAGES_DIR is a Space, so this is a basename — but it
     * is resolved through realpath() first, because callers pass the directory in several
     * shapes (with and without a trailing slash, occasionally relative).
     */
    private static function spaceOfDir($dir) {
        if (!defined('PAGES_DIR')) return '';
        $root = rtrim(realpath(PAGES_DIR) ?: PAGES_DIR, '/\\');
        $real = rtrim(realpath($dir) ?: $dir, '/\\');
        if ($real === $root || $real === '') return '';
        return basename($real);
    }

    /**
     * Announce a change to subscribers. Hooking the indexer rather than the ~25 call sites
     * is deliberate: keeping the index in step with the filesystem is already a hard
     * invariant of this codebase (see CLAUDE.md), so anything that writes content has
     * necessarily been through here. A publish call bolted onto each action would drift
     * from that set the first time someone added an action and forgot one line.
     *
     * Bulk methods announce the tree **once** rather than once per file — but they still
     * announce the individual pages, because the two topics answer different questions and
     * different subscribers listen to them. Only the tree used to be announced after a
     * reconcile, which meant a page edited outside the wiki produced no `page/<path>` event
     * at all: the file tree refreshed while the open page, which subscribes per path, was
     * never told and sat there stale until its own slow fallback poll.
     */
    /**
     * How many individual page events one reconcile will publish before it stops and
     * leaves the rest to the tree event and the clients' fallback polls.
     */
    const RECONCILE_ANNOUNCE_CAP = 50;

    private function announce($path, $change, $with_tree = true) {
        if (!function_exists('wiki_realtime_publish_path')) return;
        wiki_realtime_publish_path($this->space, (string)$path, $change, $with_tree);
    }

    /**
     * Tell the workflows what happened to one page. Only the per-page methods call this —
     * not applyReconcile() (a `git pull` is not somebody editing a page) and not the bulk
     * moves, which do not announce individual pages either. See workflows.php.
     */
    private function workflowEvent($event, $path, array $info = []) {
        if (function_exists('wiki_workflow_event')) {
            wiki_workflow_event($this->space, $event, (string)$path, $info);
        }
        // Page generators listen on the same calls: a save of a template or of a list a
        // generator reads marks it dirty. Renames are not news to them — they hold ids.
        if ($event !== 'rename' && $event !== 'tags' && function_exists('wiki_gen_on_event')) {
            wiki_gen_on_event((string)$this->space, (string)$event, (string)$path, (int)($info['id'] ?? 0));
        }
    }

    private function announceTree() {
        if (!function_exists('wiki_realtime_publish_tree')) return;
        wiki_realtime_publish_tree($this->space);
    }

    private function loadIndex() {
        if (file_exists($this->indexFile)) {
            $json = file_get_contents($this->indexFile);
            $this->indexData = json_decode($json, true) ?: [];
        } else {
            $this->indexData = [];
        }
        $this->pathIndex = null;
    }

    // Record a path the index has just gained, if the map has been built. The *first* id
    // for a path wins, as it did when getId() scanned in order.
    private function notePath($path, $id) {
        if ($this->pathIndex !== null && !isset($this->pathIndex[$path])) $this->pathIndex[$path] = $id;
    }

    private function saveIndex() {
        file_put_contents($this->indexFile, json_encode($this->indexData, JSON_PRETTY_PRINT));
    }

    private function generateUniqueId() {
        do {
            $id = mt_rand(100000, 999999);
        } while (isset($this->indexData[$id]));
        return $id;
    }

    /**
     * @param bool $adopt  The file already existed and is only being given an id (the
     *                     `list` and `get_start_page` bookkeeping). Still announced to
     *                     realtime — a new id is news to the tree — but it is not a page
     *                     being *created*, so no workflow fires on it.
     */
    public function addPage($path, $uid = null, $userName = null, $adopt = false) {
        if ($this->getId($path) === null) {
            $id  = $this->generateUniqueId();
            $now = time();
            $entry = ['path' => $path, 'tags' => [], 'created' => $now, 'updated' => $now];
            if ($uid !== null) {
                $entry['createdBy'] = ['uid' => (int)$uid, 'name' => $userName];
                $entry['updatedBy'] = ['uid' => (int)$uid, 'name' => $userName];
            }
            $this->indexData[$id] = $entry;
            $this->notePath($path, $id);
            $this->saveIndex();
            $this->announce($path, 'create');
            if (!$adopt) $this->workflowEvent('create', $path, ['id' => $id, 'tags' => []]);
            return $id;
        }
        return null;
    }

    public function updateModified($path, $uid = null, $userName = null) {
        $id = $this->getId($path);
        if ($id !== null) {
            $this->indexData[$id]['updated'] = time();
            if ($uid !== null) {
                $this->indexData[$id]['updatedBy'] = ['uid' => (int)$uid, 'name' => $userName];
            }
            $this->saveIndex();
            $this->announce($path, 'update');
            $this->workflowEvent('update', $path, ['id' => $id, 'tags' => $this->indexData[$id]['tags'] ?? []]);
        }
    }

    /**
     * Apply a batch of filesystem drift in a single index write.
     *
     * addPage/removePage/updateModified each rewrite the whole index.json, so applying
     * a bulk external change (someone rsyncs in 500 pages) one call at a time is
     * quadratic. Used by index_sync.php; ids of existing pages are never reassigned,
     * so ?pageid= links survive.
     *
     * Timestamps come from the FILE, never from the clock. Stamping "now" would claim a
     * month-old page had just changed, which the daily digest reads and reports as a
     * change in the last 24 hours. It is also what makes the touched-check stable: with
     * 'updated' set to the file's mtime, `mtime > updated` is false on the next pass.
     *
     * @param string[] $addPaths    Paths on disk with no index entry.
     * @param string[] $removePaths Indexed paths no longer on disk.
     * @param string[] $touchPaths  Indexed paths whose file is newer than 'updated'.
     * @param array    $mtimes      [path => mtime] from the scan; falls back to now.
     * @return array{added:int,removed:int,touched:int}
     */
    public function applyReconcile(array $addPaths, array $removePaths, array $touchPaths, array $mtimes = []) {
        $now = time();
        $stamp = fn($path) => (int)($mtimes[$path] ?? 0) ?: $now;
        $added = 0;
        foreach ($addPaths as $path) {
            if ($this->getId($path) !== null) continue;
            $ts = $stamp($path);
            $newId = $this->generateUniqueId();
            $this->indexData[$newId] = ['path' => $path, 'tags' => [], 'created' => $ts, 'updated' => $ts];
            $this->notePath($path, $newId);
            $added++;
        }
        $removed = 0;
        foreach ($removePaths as $path) {
            $id = $this->getId($path);
            if ($id === null) continue;
            unset($this->indexData[$id]);
            $removed++;
        }
        $touched = 0;
        foreach ($touchPaths as $path) {
            $id = $this->getId($path);
            if ($id === null) continue;
            $this->indexData[$id]['updated'] = $stamp($path);
            $touched++;
        }
        if ($added || $removed || $touched) {
            $this->saveIndex();
            $this->announceTree();
            // One page event per file that actually changed, so an open page hears about an
            // edit made outside the wiki. Capped: a `git pull` can touch hundreds of files
            // and each publish is a synchronous POST to the hub inside the request that
            // happened to trigger the reconcile. Past the cap the tree event and the
            // clients' own fallback polls carry it, which is the behaviour this had for
            // every file before.
            $announced = 0;
            foreach ([[$addPaths, 'create'], [$touchPaths, 'update'], [$removePaths, 'delete']] as [$paths, $change]) {
                foreach ($paths as $path) {
                    if ($announced >= self::RECONCILE_ANNOUNCE_CAP) break 2;
                    // No tree event per file: this method announced it once above.
                    $this->announce($path, $change, false);
                    $announced++;
                }
            }
        }
        return ['added' => $added, 'removed' => $removed, 'touched' => $touched];
    }

    /**
     * Adopt index entries from another space's index, in a single write.
     *
     * Used by the space merge. Each entry keeps its **id** whenever that number is
     * still free here — ids are random 6-digit integers scoped to one index, so most
     * of a space's pages keep theirs, and with them every `?pageid=` link,
     * `{include:ID}` tag and wikilink href pointing into the merged space. The whole
     * record travels (tags, created, createdBy, updated, updatedBy); reusing addPage()
     * would reset all of that as well as the id.
     *
     * @param array $entries [oldId => entry] where entry['path'] is already the path
     *                       the file now has *in this space*.
     * @return array [oldId => newId] for every entry adopted.
     */
    public function importPages(array $entries) {
        $map = [];
        foreach ($entries as $oldId => $entry) {
            $path = $entry['path'] ?? '';
            if ($path === '' || $this->getId($path) !== null) continue;
            $oldId = (int)$oldId;
            $newId = ($oldId > 0 && !isset($this->indexData[$oldId])) ? $oldId : $this->generateUniqueId();
            if (!isset($entry['tags']) || !is_array($entry['tags'])) $entry['tags'] = [];
            $this->indexData[$newId] = $entry;
            $this->notePath($path, $newId);
            $map[$oldId] = $newId;
        }
        if ($map) { $this->saveIndex(); $this->announceTree(); }
        return $map;
    }

    public function removePage($path) {
        $id = $this->getId($path);
        if ($id !== null) {
            $tags = $this->indexData[$id]['tags'] ?? [];
            unset($this->indexData[$id]);
            $this->saveIndex();
            $this->announce($path, 'delete');
            $this->workflowEvent('delete', $path, ['id' => $id, 'tags' => $tags]);
        }
    }

    public function updatePath($oldPath, $newPath) {
        $id = $this->getId($oldPath);
        if ($id !== null) {
            $this->indexData[$id]['path'] = $newPath;
            $this->pathIndex = null;
            $this->saveIndex();
            // Both ends: a client with the old path open is the one that most needs to know,
            // and it is not subscribed to the new topic.
            $this->announce($oldPath, 'delete');
            $this->announce($newPath, 'create');
            // One rename, not a delete and a create: a "page deleted" workflow must not
            // fire every time somebody moves a page.
            $this->workflowEvent('rename', $newPath, ['id' => $id, 'old_path' => (string)$oldPath,
                                                       'tags' => $this->indexData[$id]['tags'] ?? []]);
        }
        // The 'else' block that called addPage() was removed.
        // This prevents creating a new page with a new ID and empty tags
        // if the old path wasn't found, thus preserving data integrity.
    }

    public function updateFolderPath($oldFolderPath, $newFolderPath) {
        foreach ($this->indexData as $id => $data) {
            // Check if the page path starts with the old folder path
            if (strpos($data['path'], $oldFolderPath . '/') === 0) {
                // Replace the old folder part with the new one
                $this->indexData[$id]['path'] = str_replace($oldFolderPath . '/', $newFolderPath . '/', $data['path']);
            }
        }
        $this->pathIndex = null;
        $this->saveIndex();
        // A folder rename can move hundreds of pages. One tree event, and each client
        // refetches the tree it was going to refetch anyway.
        $this->announceTree();
    }

    /**
     * @param bool $policy Apply the taxonomy (taxonomy.php): spelling, headings, and the
     *                     mode's rule for new tags. Off only for AI memory, whose tags are
     *                     the model's own filing, and for a copy, which carries tags that
     *                     were already accepted.
     * @throws WikiTaxonomyException when the policy refuses a tag; nothing is written.
     */
    public function updateTags($id, $tags, bool $policy = true) {
        if (isset($this->indexData[$id])) {
            $oldTags = $this->indexData[$id]['tags'] ?? [];
            // Ensure tags are unique and clean
            $cleanedTags = array_unique(array_filter(array_map('trim', $tags)));
            if ($policy) $cleanedTags = wiki_tax_apply($cleanedTags, $oldTags);
            $this->indexData[$id]['tags'] = array_values($cleanedTags); // Re-index array
            $this->saveIndex();
            $this->announce($this->indexData[$id]['path'] ?? '', 'update');
            // Tags live in the tree data (`list` returns them per node), not in the page
            // file — so the page event alone reaches nobody who shows them. Without the
            // tree event another browser waits for its slow safety poll (5 minutes while
            // push is live) before its tree, tag cloud or open page hear of the change.
            $this->announceTree();
            // Its own event, not an 'update': a tag is index data, and "page updated" must
            // not fire because somebody tagged a page.
            $added   = array_values(array_diff($this->indexData[$id]['tags'], $oldTags));
            $removed = array_values(array_diff($oldTags, $this->indexData[$id]['tags']));
            if ($added || $removed) $this->syncFmTags($this->indexData[$id]['path'] ?? '', $added, $removed);
            if ($added || $removed) {
                $this->workflowEvent('tags', $this->indexData[$id]['path'] ?? '',
                    ['id' => $id, 'tags' => $this->indexData[$id]['tags'], 'added' => $added, 'removed' => $removed]);
            }
            return true;
        }
        return false;
    }

    /**
     * Map every tag on every page through $fn, deduplicating case-insensitively, in one
     * write. For taxonomy renames and merges: no workflow events (a vocabulary change is
     * not somebody tagging a page) and one tree event rather than one per page.
     *
     * @return int pages whose tags changed
     */
    public function rewriteTags(callable $fn): int {
        $changed = 0;
        $synced = [];
        foreach ($this->indexData as $id => &$entry) {
            $old = $entry['tags'] ?? [];
            if (!$old) continue;
            $next = []; $seen = [];
            foreach ($old as $t) {
                $m = (string)$fn((string)$t);
                $lc = wiki_tax_lc($m);
                if ($m === '' || isset($seen[$lc])) continue;
                $seen[$lc] = true;
                $next[] = $m;
            }
            if ($next !== array_values($old)) {
                $entry['tags'] = $next;
                $changed++;
                $synced[] = [$entry['path'] ?? '', array_values(array_diff($next, $old)), array_values(array_diff($old, $next))];
            }
        }
        unset($entry);
        if ($changed) { $this->saveIndex(); $this->announceTree(); }
        // A frozen Space's index follows a renamed term (see taxonomy.php), but its files
        // are content and stay as they are; syncFmTags() checks that itself.
        foreach ($synced ?? [] as [$p, $a, $r]) $this->syncFmTags($p, $a, $r, false);
        return $changed;
    }

    /**
     * Mirror a tag change into the page's front-matter `tags:` when its Space syncs them
     * (space_settings.php). A delta, never an overwrite, and mtime is kept — see
     * wiki_fm_tags_apply(). Committed with the page's own git setting when $commit.
     */
    private function syncFmTags(string $path, array $added, array $removed, bool $commit = true): void {
        if ($path === '' || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'md') return;
        $dir = dirname($this->indexFile);
        if (wiki_space_dir_fm_tags_sync($dir) !== 'on' || wiki_space_dir_is_readonly($dir)) return;
        $abs = $dir . '/' . ltrim($path, '/');
        if (wiki_fm_tags_apply($abs, $added, $removed) === null) return;
        if ($commit && function_exists('git_auto_commit') && $this->getGitCommit($path, true)) {
            $actor = function_exists('get_current_actor') ? get_current_actor() : [];
            $email = !empty($_SESSION['user']['email']) ? $_SESSION['user']['email'] : 'wiki@localhost';
            git_auto_commit($abs, $actor['name'] ?? 'Wiki', $email, 'Tags: ' . $path, $dir);
        }
    }

    public function getPageData($id) {
        return isset($this->indexData[$id]) ? $this->indexData[$id] : null;
    }

    public function getPath($id) {
        return isset($this->indexData[$id]['path']) ? $this->indexData[$id]['path'] : null;
    }
    
    public function getTags($id) {
        return isset($this->indexData[$id]['tags']) ? $this->indexData[$id]['tags'] : [];
    }

    public function getId($path) {
        if ($this->pathIndex === null) $this->buildPathIndex();
        $id = $this->pathIndex[$path] ?? null;
        if ($id === null) return null;
        // A removed page or a rewritten path leaves a stale entry; rebuild and ask again.
        if (($this->indexData[$id]['path'] ?? null) !== $path) {
            $this->buildPathIndex();
            $id = $this->pathIndex[$path] ?? null;
        }
        return $id;
    }

    private function buildPathIndex() {
        $this->pathIndex = [];
        foreach ($this->indexData as $id => $data) {
            if (isset($data['path']) && !isset($this->pathIndex[$data['path']])) {
                $this->pathIndex[$data['path']] = $id;
            }
        }
    }

    public function getAllPages() {
        return $this->indexData;
    }

    public function getGitCommit($path, $default = true) {
        $id = $this->getId($path);
        if ($id !== null && array_key_exists('git_commit', $this->indexData[$id])) {
            return (bool)$this->indexData[$id]['git_commit'];
        }
        return $default;
    }

    public function setGitCommit($path, $enabled) {
        $id = $this->getId($path);
        if ($id !== null) {
            $this->indexData[$id]['git_commit'] = (bool)$enabled;
            $this->saveIndex();
            return true;
        }
        return false;
    }

    public function rebuildIndex($directory) {
        // Shares scanContent() with index_sync.php so both paths agree on what counts as
        // content. Existing ids are never reassigned, so ?pageid= links survive a rebuild.
        $scan       = self::scanContent($directory);
        $foundPaths = array_keys($scan);

        $indexedPaths = [];
        foreach($this->indexData as $data) {
            if(isset($data['path'])) {
                $indexedPaths[] = $data['path'];
            }
        }

        $this->applyReconcile(
            array_values(array_diff($foundPaths, $indexedPaths)),
            array_values(array_diff($indexedPaths, $foundPaths)),
            [],
            $scan
        );
        return count($foundPaths);
    }
}

// Page generators hook workflowEvent() above. Loaded here, after the class, because every
// entry point that writes content loads this file — and page_generators.php needs the
// class to exist (it requires this file in turn, which require_once makes harmless).
if (is_file(__DIR__ . '/page_generators.php')) require_once __DIR__ . '/page_generators.php';
