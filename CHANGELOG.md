# Changelog

All notable changes to Astucia Wiki are documented here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Versions follow [CalVer](https://calver.org/) — `YYYY.M.MICRO`.

## [Unreleased]

## [2026.12.3] — 2026-12-08

**NB: Due to prolonged Christmas vacation the next release will not be until middle of January 2027. Merry Christmas everyone!**

### Added
- **Empty folder.** A folder's ⋯ menu has **Empty folder**, which deletes every file in it —
  pages, lists, chats, diagrams. It asks first ("Are you sure you want to delete all files in
  this folder?"), saying how many, with an **Include subfolders** checkbox: unticked, the
  subfolders and what is in them are kept; ticked, they are deleted as Delete deletes a
  folder. Each file goes through the ordinary delete, so a generated page refuses and is
  listed, and a page's chat goes with its page. Not offered to readers or commenters, nor in a read-only
  Space.
- **Purge from a menu.** A chat opened as a page has **Purge** in its ⋯ menu, and the Page
  Chat panel has a Purge button in its header: **All**, **Keep last 1**, **Keep last 5** or
  **Keep last 10**. It asks first and keeps pinned messages, like `/purge`, which still
  works. Not offered to readers or commenters, nor in a read-only Space.
- **A page's chat opened as a page no longer offers Copy, Move, Rename or Backlinks.** The
  thread goes wherever its page goes — moving or renaming the page moves it — so doing any
  of those to the thread alone only parted it from its page. A standalone chat keeps them.
- **A Commenter role: read, and take part in conversations.** Between Reader and Editor, for
  people who should discuss the content without changing it. A commenter can post in chats
  and Page Chat (and open a page's thread if it has none), @mention people, react, and
  delete their own messages. They cannot create or change pages, lists, diagrams, folders,
  tags or attachments, nor change a chat's topic, pin, clear or retention. **They cannot
  start an AI user:** a `#mention` of one posts the message as written, the AI does not
  answer, and a notice tells them why — an AI acting on their request would write what they
  may not. Set it in Admin → Users, when approving a request, in an automatic-access rule,
  or with `tools/set_password.php --role commenter`.
  **AI users and API accounts can be Commenters too**: of the writing tools they get only
  `wiki_post_chat` — not `wiki_ask_ai_user`, page, list, tag, file or memory tools — and on
  the REST API, when allowed, the same rules as a commenting person. A commenter AI user's
  reply that names another AI user does not hand the conversation on to it.
- **Rename a file in a files library, and copy its link.** With one file marked, the toolbar
  has **Rename**, which renames it where it is and never over another file, and **Copy
  link**, which copies the link a page of this wiki uses for it
  (`getfile.php?path=…&space=…`), ready to paste into a page. Renaming breaks links to the
  old name, and the wiki says so when you rename. Renames are in the audit log.
- **Insert → Image can use an image from a files library.** A *Files library* tab beside the
  page's own attachments browses the libraries of the Space — folders and images, with
  thumbnails — and inserts a link to the file where it is, so nothing is copied: replace the
  image in the library and the page shows the new one. The dialog remembers the tab and
  folder you used last.
- **Images and videos in a files library open in a viewer, not a new tab.** Open (or a
  double-click, or Enter) on a picture or a clip shows it over the listing; ← → step through
  the folder's other images and videos, and Esc or a click beside it goes back. The header
  keeps *Open in new tab* and *Download* for the file that needs them, and a clip the browser
  cannot play says so. Other files open in a new tab as before.
- **Videos can be seeked, and play in Safari.** Attachments and library files are now served
  in parts when the browser asks for them (HTTP range requests), and a long download no
  longer holds up the rest of the wiki for the person watching it.
- **A queued AI job can be cancelled before it starts.** While a job waits for the job
  runner — `/aiJob`, an AI user set to always run in the background, or a hand-off — its
  "Queued" bubble in the chat page and in Page Chat has a **Cancel** button, for the person
  who asked and for administrators. It asks first; confirming removes the job from the queue
  and takes the request back (below). Once the runner has started the job the button goes
  away, and a cancel that arrives just too late is refused rather than stopping the run
  half-way. `/jobs` lists the job as *cancelled*.
- **Cancelling a request to an AI user gives you the message back to edit.** The usual
  reason to cancel is to change what you asked, so your message and the AI's "working"
  bubble leave the chat and the text goes back into the message box — in the chat page and in
  Page Chat, from the *AI is working* box, the bubble's Cancel, or a queued job's Cancel.
  Anything you had typed since is kept. An administrator cancelling somebody else's request
  leaves it in the chat with a "cancelled" note, as before.
- **Outside agents are told the wiki's conventions when they connect over MCP.** The MCP
  handshake now carries instructions, which MCP clients give their model: how links,
  diagrams and callouts are written in this wiki, and the Space's own rules — the taxonomy,
  managed front-matter fields, a read-only Space. The same text the wiki's own AI users are
  given, so an outside agent writes pages the way they do.
- **An AI user's own instructions can go to the MCP clients using its token.** A switch on
  the AI user's *Instructions* tab, **Send these instructions to MCP clients using this AI
  user's token** (off unless ticked), adds its prompt — or its prompt page — to the
  handshake, after the wiki's own conventions, and lists it as the MCP prompt
  `ai_user_instructions`, so an outside agent working with that token works within the AI
  user's role and remit. Switching it is recorded in the audit log.
- **One AI user can ask another for its input — and so can an outside agent** — with the new
  tool `wiki_ask_ai_user` (US-0009). The question is posted in a chat thread (or a page's own
  chat) addressed to the other AI user, which answers there as a background job, with its own
  model, instructions and tools. It is governed like a hand-off: queued with the caller as
  requester (at most 3 waiting each), refused while AI users are paused, when the one asked is
  switched off, over its daily limit or not allowed in the Space — and two AI users that keep
  asking each other stop after 3 steps. A `#Name` written with any other tool, or posted over
  the REST API with a token, is still only text and starts nobody.
- **Move files and folders in a files library by drag and drop.** Drag a file onto a folder
  to move it there — or drag one of several marked files to move them all — or drag a whole
  folder, with everything in it. Drop on the **..** row to move up a level. The folder under
  the pointer lights up; a folder cannot be dropped into itself. Nothing is ever overwritten:
  a name already taken in the destination is refused and named in the message, and the other
  items still move. Editors and admins only, not in a read-only Space, and every move is in
  the audit log with where it went.
- **API accounts get API Agent Instructions too**, the same button an AI user's form has,
  and the instructions now name the account they are for: whether it is an AI user or an API
  account, its role and its Spaces.

### Changed
- **The realtime hub is Mercure 1.1.8**, in the Docker image and in `tools/install-mercure.sh`'s
  examples. Publishing is faster, and the hub no longer contains a library (go-jose v3) that
  container scanners flag; the hub never used it to check tokens. Nothing to change in
  `config.php`. On a bare install, re-run `sudo ./tools/install-mercure.sh 1.1.8` to upgrade —
  keys, ports and every instance's settings are kept. 1.1.7 stays the oldest version the
  installer accepts without a warning.
- **The API Agent Instructions and `api_schema` are up to date.** They now point an agent at
  the MCP endpoint first (same token; the tools describe themselves), explain Spaces and
  `list_spaces`, saving with `base` so an unseen change is not overwritten, files libraries,
  attachments, and what gets refused. A test runs every documented call with a real token.

### Security
- **An AI user's token no longer reaches the REST API unless an administrator allows it.**
  Through `mcp.php` every call an outside agent makes with an AI user's token passes that AI
  user's tool choice, the pause and every other check; `api.php` and `getfile.php` were a
  wider door with only the role in the way. They now answer 403 ("use the MCP endpoint") to
  an AI user's token, until **Allow REST API access with this token** is ticked in
  Admin → AI Users → Limits & access — **off for every AI user, existing ones included. If a
  script uses an AI user's token on the REST API, tick the box for it, or give the script an
  API account.** MCP, API accounts and the wiki's own AI runs are not affected. Allowing and
  refusing it is in the audit log.
- **With REST allowed, an AI user with no writing tool ticked is read-only there** — the tool
  choice meant read-only, and REST has no per-tool switch.

### Fixed
- **Insert → Image with a name in parentheses.** An image called `photo (1).png` — the name a
  files library gives a second upload of the same file — produced a broken Markdown link.
- **`tag:Mammal` finds pages tagged `Animal class/Mammal`.** A tag search compared from the
  top of the taxonomy, so a term had to be typed with its whole branch. It now also matches
  a term by its own name, and the terms below it, in Advanced Search, `wiki_search_pages`
  and over MCP. Whole names only: `tag:Mam` finds nothing. A name used in two branches finds
  both. Clicking a tag still shows exactly that tag.
- **The tag cloud shows the tags in a taxonomy folder.** A folder such as *Animal class* was
  drawn closed, so the Tags pane showed only the folder's name — which is not a tag — and
  none of the terms pages carry (*Mammal*, *Bird*). A folder now starts open, with its name
  as a heading over its tags; its arrow still closes it. A term with narrower terms
  (`Finance` › `Budget`) is a tag itself and still starts closed.
- **Cancel now stops the AI.** In the chat page, Cancel in the *AI is working* box only closed
  the box: the AI went on working and its answer appeared anyway. In Page Chat the bubble
  turned into "Request cancelled", but the answer still arrived later as a new message. A
  cancelled run now stops before its next call to the model and posts nothing. Anything it
  had already done with its tools (a page it wrote, say) stays done.
- **`/aiJob` shows what you typed.** The message in the chat included the whole recent
  conversation the AI is given, not just your request.
- **Insert → Link to page can link to a chat, list, diagram or saved search.** They were
  listed in the page picker, but clicking one did nothing. Include page now lists only
  Markdown pages, and the folders that hold one, since it pastes the page's text in.
- **With two AI users in one message, the first one mentioned answers.** The wiki started the
  one with the *longer name*, wherever it stood — so "#Writer draft it, then #Reviewer check
  it" started Reviewer — and the chat page and Page Chat took whichever came first in the list
  of users, so the browser could wait for one AI user while the other answered. Now both follow
  one rule: the first AI user mentioned answers; the others are only named in the message, which
  the one answering sees, and it can hand the conversation on by mentioning one in its reply.
- **Two documented API calls did not work as written.** `update_tags` takes the page `id` and
  a JSON list of tags (it was documented with `file=` and comma-separated tags, and refused
  that), and `get_path_from_id` takes `pageid`, not `id`. Search was documented with fields
  it does not return.
- **Creating a page in a folder that does not exist says so** — "The folder … does not exist.
  Create it first" — instead of "Could not create file.", so an agent or script can fix it.

## [2026.12.2] — 2026-12-02

### Added
- **AI users can work with files libraries.** Three new tools: `wiki_list_library` lists a
  Space's libraries and their folders and files (size, type, date, a link);
  `wiki_fetch_file` hands a file over exactly as stored — a text file as text, anything else
  base64-encoded only when asked (up to 1 MB), never converted or extracted; and
  `wiki_upload_file` saves a file into a library, text or base64, up to 5 MB. Uploads follow
  the rules a person's do: by default nothing is overwritten (a clash is saved as
  `name (1).ext`) — an AI replaces a file only with an explicit `overwrite: true`, and never a
  folder — no names starting with a dot, editor role only, refused in a read-only Space, recorded in
  the audit log. Like every tool they can be unticked per AI user, and MCP clients get them
  too.
- **AI run logs say how long each call to the model took.** The usage table in a job's log
  and in `/debug` has a time per call, the time spent waiting for the model against the
  whole run, and — new — a row for the call that failed, saying after how long and with
  what (`FAILED after 100.2 s (HTTP 504, not JSON)`). Before, the failed call was simply
  missing. With a model behind a proxy or tunnel, a failure at the same number of seconds
  every time points at the proxy's time limit rather than the model.
- **AI run logs list the tools each call asked for.** Under each call in a job's log, and in a
  Tools column in `/debug`: the tool, what it acted on (a page path, a search query, a chat),
  how long it took, and the error if it failed — plus a one-line summary such as
  `5 tool calls, 0.4 s — wiki_read_page ×3, wiki_write_page ×2 (1 failed)`. Page and message
  contents are never shown.
- **Page Chat on a phone.** On mobile a Markdown page shows the Page Chat button instead of
  the knowledge-graph one. It opens the page's thread full-screen in place of the page, and
  a button on the thread goes back to the page, so you can switch back and forth. Quote in
  chat and Ask AI from a selection land in that thread too. The side panel is not used on
  mobile, where it would cover the page.

### Security
- **Mercure 1.1.7** in the Docker image and as `install-mercure.sh`'s recommendation. It
  fixes 13 vulnerabilities in the realtime hub, several of them reachable through the wiki's
  proxy — a signed-in user could stall the hub or exhaust its memory, and requests could hold
  connections open. The installer now warns about anything older than 1.1.7. Verified
  against the real hub: Space isolation, the Caddyfiles, idle streams. **Bare-metal installs:
  re-run `sudo ./tools/install-mercure.sh 1.1.7`** — keys and ports are kept.

### Fixed
- **Opening a files library on a phone closes the menu**, as opening a page does, and so
  does tapping a folder of more than 100 pages in the tree, which opens its list of pages.
  The menu used to stay open over the list, so the files could not be browsed.
- **`wiki_read_page` no longer reads a file inside a files library.** It could read a `.md`
  or `.json` stored in one if the AI knew the exact path, while every writing tool already
  refused libraries. It now points at `wiki_fetch_file`.
- **Naming yourself is not a mention.** A page you saved yourself no longer appears in your
  My Mentions or the unread badge because it contains your own `@name`, and neither does
  your own chat message naming you. When somebody else saves the page, it counts as their
  mention of you, as before.
- **The workflow editor's "Post the reply in" box is full width again**, and says what it is
  for: where the AI user's reply is posted, and that leaving it empty keeps the reply only in
  the workflow's History. The box had been squeezed into the label column, cutting its text
  off. The chat action's thread box had the same problem.

## [2026.12.1] — 2026-12-01

### Added
- **AI users can read AI usage and job status.** Two new tools: `wiki_ai_usage` gives the
  tokens each AI user used per day (up to 31 days), the totals and the daily limits — what
  `/aiTokenUsage` shows — and `wiki_ai_jobs` gives the scheduled jobs with their last run,
  status and next run, the one-off queue and whether the job runner is alive. A scheduled job
  can now write a usage or status report. Editor-role AI users only; jobs are listed only from
  the Spaces the AI user can reach, and never with their prompts. Like every tool, they can be
  unticked per AI user.

### Fixed
- **A scheduled job's "Last run" is no longer lost.** While the job runner worked through the
  jobs that were due, anything else saved to the job list in the meantime was overwritten when
  it finished: a *Run now*'s Last run, a job switched off (which then ran anyway), an edit.
  And a job that crashed lost the Last run of every job run before it in the same round, so
  those could run again. Each job is now recorded as it finishes, the list is re-read before
  each job, and a crash is recorded as a failed run.
- **A daily job no longer runs over and over.** A job whose run was not recorded counted as
  not yet run, so it ran again on every round of the job runner — every two minutes — until a
  token limit stopped it. Besides the fix above, the runner now refuses to start scheduled jobs
  when it cannot save the job list (usually because cron runs it as a different user than the
  web server), and says so in its log.

## [2026.11.7] — 2026-11-30

### Added
- **Drag images onto a page.** Drop one or more images from your desktop onto a Markdown
  page. You are asked for a width and height first, as with Insert → Image (leave them blank
  for the original size; one answer for all the images in the drop). In edit mode the images
  go where the cursor is; in read mode they are added to the end of the page and saved.
  Each image becomes an attachment of the page under its own name — a second `photo.png`
  becomes `photo2.png` instead of replacing the first. Cancel uploads nothing. A drop next
  to the text while editing is refused instead of opening the image in the browser and
  losing the edit. Not offered to readers, in read-only Spaces or on generated pages.
- **A pasted image asks for its size too.** Pasting an image into the editor now asks for a
  width and height first, the same as Insert → Image and dragging. Leave them blank for the
  original size; Cancel pastes and uploads nothing.
- **API accounts and AI users can download attachments.** `getfile.php` accepts a service
  token (`Authorization: Bearer wk_…`), as the REST API and MCP server do, with the same
  Space restrictions. A script could read a page but not the images on it.

### Fixed
- **The sidebar keeps its place when pages change.** Whenever a page in the Space was created,
  renamed, deleted or tagged — by you or by anyone else — the sidebar's Folder view jumped
  back to the top of the Space, and the Tree view collapsed every open folder and lost the
  mark on the open page. Both now stay where they were; a folder you were browsing that was
  deleted falls back to its parent.
- **Files under a dot-folder are no longer served.** `getfile.php?path=.git/config` returned the
  content repository's git configuration — including a remote URL with credentials, if it had
  one — to anyone signed in, or to anyone when sign-in is off. Any path with a part starting
  with a dot is now refused.
- **Email through Mailgun works again.** Since v2026.11.5 every email sent through Mailgun —
  shared pages, the daily digest, sign-in codes, notifications, the setup wizard's test —
  was refused with "HTTP 400: from parameter is missing", because the request reached
  Mailgun without its fields. SendGrid, Postmark, Brevo and Resend were not affected.
- **A failed email says why.** Every email the wiki could not send is now recorded in
  Admin → Error Log, with the recipient, the subject and the email service's own reason.
  Sharing a page names each recipient it failed for and the reason, in a notification that
  stays until it is closed, instead of only counting them. An address that is not valid is
  refused before the email service is asked. Sharing that fails altogether now says so;
  before, nothing appeared.
- **The Error Log shows its entries as text.** A logged message containing HTML was inserted
  into the admin panel as markup.

## [2026.11.6] — 2026-11-30

### Added
- **Choose which wiki tools each AI user may use.** The Tools tab of an AI user's settings
  lists the wiki's tools in two groups, reading and writing, each with a tick box and a short
  description. The AI user is only told about the tools that are ticked, and a call to any
  other is refused, whether it comes from a chat, `/aiJob`, a scheduled job, a hand-off, a
  workflow or an outside agent on MCP. The refusal names the tool and is recorded in the
  audit log. A reader cannot be given a writing tool: that group is greyed out while the role
  is Reader. Every tool is ticked for existing AI users and new ones, so nothing changes
  until you untick something. The memory tools (`wiki_remember`, `wiki_recall`,
  `wiki_forget`) are in the list too, and still need memory to be on. Tools from MCP servers
  are still chosen per server, as before. Clone copies the choice.
- **Pause all AI users.** One switch in Admin → AI Users stops every AI run at once: chat
  mentions, hand-offs, `/aiJob`, scheduled jobs, workflow AI actions, Explain, and outside
  agents using an AI user's token on the API or MCP. It asks before pausing. A run already in
  progress stops at its next step and says so in its reply; anything it saved before that is
  kept. Queued `/aiJob` and background jobs wait in the queue and run once AI is resumed.
  Scheduled jobs whose time passed during the pause wait for their next time rather than
  catching up. Each AI user's own on/off switch is left as it was. While AI is paused, every
  administrator sees a banner at the top of the wiki saying who paused it and since when,
  with a Resume button. Pausing and resuming are recorded in the audit log. API accounts are
  not AI users and keep working.
- **Daily token limits for AI users.** Admin → AI Users has a daily limit for all AI users
  together, and each AI user's form has one of its own. Both count input and output tokens,
  from midnight server time, and are off until set. A limit stops a run from starting, never one
  that has started. A chat mention or a hand-off over the limit gets a notice in the thread
  saying which limit was reached; `/aiJob` is refused with the reason; a scheduled job waits
  for the next day; a workflow's AI action is skipped rather than failed. The administrator is
  emailed the first time a limit is reached each day. The AI Users list shows each AI user's
  usage today.
- **Switch scheduled jobs on and off from the list.** Admin → AI → Scheduled Jobs has a switch
  at the start of each row, as AI users and workflows do. The row is dimmed and its next run is
  cleared while it is off. Switched back on, a job waits for its next run rather than catching
  up on the ones it missed. The Enabled/Disabled badge is gone, since the switch shows the same.
- **Track changes on a list.** A new switch in List properties, off by default. When it is
  on, each item records who created it and who last changed it, and when. That includes
  changes an AI user makes with the list tools. The item view shows this at the bottom, and
  CSV and XML exports include it. The server records it, so it cannot be set by hand, and a
  comment alone doesn't count as a change. Turning the switch off hides the record without
  deleting it. Views can show Created, Created by, Modified and Modified by as columns (pick them in
  View settings), and you can sort and filter on them. The `{list:ID}` embed shows them too.
  Page generator templates get `{{_created}}`, `{{_createdBy}}`, `{{_updated}}` and
  `{{_updatedBy}}`, and a new template made from such a list includes a "Last changed" line.
- **`/aiTokenUsage`.** In any chat, editors and administrators get a table of the last seven
  days: tokens per AI user, today last, the totals, and the limits beside them.

### Changed
- **The AI user form has tabs.** General, Instructions, Model, Tools, and Limits & access
  replace one long page. The name, the on/off switch and Save stay at the top on every tab.
  Temperature, max tokens and context are folded under Advanced on the Model tab, with their
  values shown beside it. A tab missing something Save needs, a name or an LLM provider, is
  marked with a dot. The form reopens on the tab you last used.
- **A page's chat is a badge on the page, not a file of its own.** The sidebar tree, the
  collapsed sidebar's folder panes and the folder view no longer list `Plan.chat` beside
  `Plan.md`; the page's icon carries a small speech bubble instead ("Has a page chat"). A
  chat opened as a page marks its page in the tree. Threads made with New → Chat, with no page
  of their own, are listed as before.
- **Deleting a page deletes its chat.** The confirmation says so when the page has one.
- **Delete a page chat from its panel.** The Page Chat panel's header has a delete button beside
  *Open as a page*. It asks first, deletes the thread and all of its messages, and leaves the
  page. Not shown to readers or in a read-only Space.
- **The page's chat button shows when there is a chat.** On a Markdown page the chat button is a
  filled speech bubble when the page has a chat, with the tooltip "Page Chat — this page has a
  chat", and plain when it has none. It changes as soon as a chat is created, by anyone.

### Fixed
- **A message is sent once, however often Send or Enter is pressed.** Pressing again while a
  message was still on its way posted it twice, in a chat and in a page's chat. Each copy
  started its own AI run, which is easy to do with a background AI user, since no waiting
  dialog shows that the first send is underway.
- **A folder holding a page with attachments can be deleted.** It used to fail with "Could not
  delete item", after the page and its attachments were already gone.

## [2026.11.5] — 2026-11-25

### Added
- **AI users can hand off to each other.** When an AI user's chat reply mentions another AI
  user as `#Name`, that AI reads the thread and answers next — a writer asking a reviewer to
  check its draft, and the reviewer handing it back. Up to 3 hand-offs in a row, so two AI
  users mentioning each other cannot reply back and forth for ever; never to itself, never
  from an error, and not for a `#Name` inside code. AI users are told about it in their
  instructions. Queued hand-offs count against the queue limit of the person who started the
  conversation, and notify them.
- **AI users can create lists and add items to them.** Two new tools:
  - `wiki_create_list` creates a new, empty list with the fields the AI names: text, multi-line
    text, date, choice (its own options, or the items of a taxonomy folder), number (decimals and
    unit), Yes/No, and lookup (another list in the same Space). One text field is the Title. It
    never replaces anything: a path that already exists is refused, even when two creates race
    for it.
  - `wiki_add_list_item` adds an item to an existing list. Values are given by field name and
    only the Title is required. The checks are the item form's and `wiki_update_list_item`'s, so
    a wrong value names its field and adds nothing. It returns the new item's id, so the AI can
    comment on the item or point a lookup at it. Two adds at the same moment each get their own
    id and neither is lost. Pages generated from the list are re-rendered.

  Both are in the audit log and available to MCP clients. Reader AI users and read-only Spaces
  are refused. Removing items is not part of this.
- **Setup checklist.** Administrators get a new sidebar icon that opens a checklist of what is
  set up and what is left: LLM provider, AI users, email, taxonomy, workflows, the background
  runner and sign-in. A green check means it is really in place — every item is worked out from
  the configuration each time, so something undone later shows as undone again. An item that is
  not set up says what it brings, and its details have a **Set it up** button straight into the
  right place and a link to the documentation; for the background runner, the exact crontab line
  for this install. On a new wiki it opens by itself once per browser session while **Show at
  startup** is ticked — a choice each administrator makes for themselves — and stops once
  everything is done.
- **Connect an LLM provider in a minute.** A wizard in the checklist (and Admin → LLM Providers →
  *Quick setup…*): pick OpenAI, Anthropic, Google Gemini, Mistral, OpenRouter, Groq or Ollama,
  paste the API key, and *Test and save* — the provider is saved only once the model has
  answered, otherwise the service's own error is shown. Then create an AI user that uses it.
  The cards are presets in `llm_providers.json`.
- **Set up email from the wiki.** The checklist's email item opens a wizard: pick SendGrid,
  Mailgun, Postmark, Brevo or Resend — the last three new, and only set up this way — paste the
  API key and the sender address, and *Send test and save* — a test email
  goes to your address first, and the settings are saved only once the provider accepts it
  (otherwise its own error is shown, such as a wrong key or an unverified sender). *Change*
  and *Remove* later; the key never returns to the browser. The settings live in
  `mail_settings.json` beside the other system data; email set in `config.php` (or the
  container's environment) still takes precedence and is changed there.
- **Choice fields from the taxonomy.** A list's Choice field — and a Choice inside a group of
  fields — can take its values from a taxonomy folder instead of choices typed by hand: List
  properties → *Terms from the taxonomy*, then the folder. The item form lists the folder's
  items under their subfolders' headings, and *Allow several values* lets an item pick more
  than one (also for typed choices). The taxonomy stays in charge: renaming or merging a term
  renames it in every list that uses it, renaming or moving the folder keeps the field
  pointing at it, and deleting a term or folder a list uses is refused. Only items of the
  folder can be saved as new values — by people and by AI users alike — and a view filter
  naming a term or subfolder also finds the items below it. Admin → Taxonomy shows how often
  a term is used in lists and which list fields use a folder.
- **Interface size and text size, separately.** My Preferences replaces the five point sizes
  with two sliders, in steps of 5%: *Interface size* for the sidebar, labels, buttons and
  dialogs, and *Text size* for pages, lists, item details and the item form, chat, comments,
  JSON data, search results, folder listings and the editor — relative to the interface, so
  enlarging the interface enlarges both. Both preview live, and closing without saving puts
  them back. The defaults are 100% and 90%; an existing choice carries over (11pt is 100%).
- **Source Sans, the wiki's own font.** A new font choice, served by the wiki itself, so it
  looks the same on Windows, macOS and Linux — where the system font makes every size look
  larger. *System* (the former *Sans-serif*) stays the default.

### Changed
- **One-off jobs have their own tab.** Admin → AI → **One-off Jobs** lists the `/aiJob` queue, with a Refresh button; the tab that held them below the scheduled jobs is now **Scheduled Jobs**. Both show whether the background runner is running.
- **SendGrid outside the EU.** `SENDGRID_REGION` (`'eu'` by default, as before, or `'global'`)
  picks the API endpoint; until now every SendGrid account was sent to the EU one. The email
  wizard asks for the region.
- **A failed test email says why.** Admin → Diagnostics' test email reports the provider's own
  error instead of "check your API key".
- **Content always follows the text size.** List views, lookup pills, chat bubbles (the page
  chat panel's too), page comments, the editor, JSON data, search previews, folder listings
  and List Item details all had their own smaller fixed sizes; on a phone a page ignored the
  preference altogether. The item form is larger, and its labels and values match Item
  details.

### Fixed
- **Scheduled AI jobs use the AI user's Reasoning effort.** A scheduled job, its *Test run*
  and a workflow's AI action ran without extended reasoning whatever the AI user was set to —
  only chat replies and `/aiJob` used it. They now use it too, along with the longer per-call
  timeout and the 16,000-token minimum Max Tokens that reasoning runs get.
- **A high Max Tokens no longer times out after 120 seconds.** In a background run each call
  to the model is now allowed time in proportion to Max Tokens (about 40 tokens a second, from
  120 s up to 900 s), so raising Max Tokens to get past *Response truncated* doesn't just turn
  the failure into a timeout. A timeout now says how long the call was allowed at which
  Max Tokens setting.

## [2026.11.4] — 2026-11-22

### Added
- **One Space's settings, applied to others.** Space settings → Advanced → *Use these
  settings elsewhere* copies the Content and/or AI settings (page metadata, stamping, tags in
  front matter, AI memory, AI skills) onto the Spaces you tick, with a preview of what
  changes in each before anything is written. Read-only is never copied.
- **Defaults for new Spaces.** *Make default for new spaces* in the same section makes this
  Space's Content and AI settings what new Spaces start with: the New Space dialog opens with
  them filled in (and now offers AI skills to administrators), and the `Main` Space a fresh
  wiki creates gets them too. Both copy values — changing the defaults later never changes a
  Space that already exists.
- **Large folders.** A folder with more than 100 pages no longer lists every page in the
  sidebar: it shows its subfolders, its page count and one *browse…* row, which opens the
  folder in the main area 100 pages at a time, with a name filter (type to narrow, Enter
  still searches the wiki) and sorting by name or last modified. The page you have open
  stays marked in the tree.
- **Lookup fields in lists.** A field can now look up items in another list of the same
  Space: pick one or several with a type-ahead, show their Title (or another field) and tick
  more of their fields to show alongside, as in SharePoint. Each value is shown as its own
  pill, one per line, with its "also show" values level beside it, so each looked-up item
  reads across the row. Exports write the titles.
- **Maps in pages.** *Insert → Map* finds an address (or takes coordinates), previews the map
  and writes a ```` ```map ```` block: streets, satellite or topographic, with size, zoom,
  marker and label. Drawn with OpenStreetMap; the address is looked up once, when the map is
  inserted, so reading a page sends nothing anywhere but the map images. Admin → Content →
  Maps switches maps off or points them at your own servers. The static export links to the
  place.
- **List fields are managed in List properties** — adding one included (the toolbar's *Add
  column* is gone), as are a Choice field's choices. The UI now says *field*. Title can be
  renamed but not deleted, and an item needs one.
- **Field order in List properties**, with ↑ ↓ on each field: the order of the item form,
  the item's details, All Items and the exports.
- **Comments on list items**, as in SharePoint: not a field, but part of every item. Open an
  item and its comments are in a column beside its fields — add one there, saved at once,
  without editing the item. Every comment is saved with who wrote it and when, recorded by the
  server so nobody can post in someone else's name, and can be removed by its author or an
  administrator, never edited. The list shows a speech bubble with a count on items that have
  comments; a list can turn them off in List properties. In generated pages they are
  `{{#_comments}}…{{/_comments}}`, and `{{_comment_form}}` puts a box to add one on the page
  itself; a new HTML template shows the item and its comments side by side (two thirds and
  one third). Exports add a Comments column. The item form has a **Cancel** button.
- **Number and Yes/No fields in lists.** A Number has a set number of decimals and an
  optional unit (`1,250.50 kr`), sorts as a number, and a view can filter it with `> 100` or
  `<= 5`. Yes/No is a checkbox. Both reach generated pages: `{{price}}` with its unit,
  `{{#paid}}…{{/paid}}`.
- **The Markdown starter shows how to repeat.** A new Markdown page generator template gives
  each group that allows several entries, and each lookup, a section of its own:
  `{{#cards}} … {{/cards}}` repeated per entry (a heading and a list of its fields) and
  `{{^cards}}_None._{{/cards}}` when there are none — the plain fields stay in the table.
- **AI users can change a list item.** A new tool, `wiki_update_list_item`, sets fields of
  one item in a list and/or adds a comment to it, with the same checks as saving the item form:
  values must fit their field (a choice one of its options, a date a date, a lookup an item
  that exists), comments are stamped with the AI user's name, and read-only Spaces and reader
  AI users are refused. Pages generated from the list are re-rendered. Groups of fields,
  ItemId and "also show" fields are left to the form. Available to MCP clients too.
- **Lookups as cards in generated pages.** A lookup now reaches the items it points at, the
  way a group of fields does: inside `{{#contacts}}…{{/contacts}}` each item's own fields
  (`{{city}}`), `{{_title}}` and `{{_text}}`, repeated per item when the lookup allows several;
  a single one also reads `{{owner.city}}`. `{{contacts}}` alone prints what it always did.
  A new HTML template shows each lookup as a stack of cards, one per item, headed by what the
  lookup shows — and leaves its "also show" fields out of the main table, since the cards say
  it. `{{_edit}}` inside a lookup's item is a link icon that marks it as linked data and, for
  someone who may edit that list, opens the linked item in its own list's form; saved, the
  page shows the change at once.
- **Settings… on a page generator template.** Change where its pages go (picked from a list
  of the Space's folders) and what they are named after, from the template's header —
  without editing metadata, which a Space may not allow by hand. Existing pages move or are
  renamed and keep their page ids.
- **Help for template tags.** The **?** in a page generator template's header, and a
  **{{ }} ?** button in the editor while the template is edited, explain what a template can
  say — starting with the fields of its own list and the exact tag for each — then `{{_title}}`,
  `{{_edit}}`, shown-if / shown-unless sections, repeats, and the kinds of field.
- **Edit a row from its generated page.** `{{_edit}}` in a template puts a ✎ button on each
  generated page that opens the row's item in its list's form, over the page — even when the
  list is in another Space — and shows the re-generated page as soon as it is saved: the save
  renders the page before it returns, so there is no wait. Only people who
  can edit the list see it. New templates have it beside the title. `{{_add.cards}}` does the
  same for a group of fields that allows several entries: a **+** that opens the form with a
  new card already added to that group.
- **Selecting several pages in a folder.** The main-area folder listing has a checkbox on
  every page: tick some (Shift for a range, or all on the page — and then all in the
  folder), then **Move…**, **Add tag…** or **Delete** them together. The page names still
  open the pages. Anything that cannot be done — a generated page cannot be deleted, say —
  is listed afterwards and stays selected; a move asks once about updating `[[wikilinks]]`.
- **Generated pages in HTML.** A page generator can now write its pages in HTML — the
  default in New → Page Generator — for layouts Markdown cannot do: cards, label/value
  rows, a full-width card per entry of a group. The starter template does all three, styled by a
  few new classes (`wk-card`, `wk-grid`, `wk-fields`, `wk-muted`). Values from the list are
  escaped for where they land in the HTML: as text, in an attribute, or in a link, where only
  http, https, mailto and relative links are allowed and anything else (`javascript:`…) is
  blocked and reported. A template that puts a value somewhere no escaping makes safe — in a
  script, a style, an `on…` handler — is refused with the line and the reason. An HTML page is
  shown as written, edited in the classic editor, and searched by its text, not its markup.
  While editing one, the toolbar, its shortcuts and the link and image dialogs write HTML
  (`<strong>`, `<h2>`, `<a href>`, `<img>`, …) instead of Markdown, and what has no HTML form —
  the checklist, `{toc}`, the wiki's Insert blocks — is hidden.
  Each new HTML template starts with its own copy of those styles in a `<style>` block, to
  edit freely; it is copied to every page and applies only to the page, never the wiki around it.
- **Groups of fields in lists.** A field can now hold fields of its own — a customer's
  address — and, with *Allow several*, a list of entries such as its debit cards. The table
  shows a group as one line (the fields you choose, or the first two) and several entries as
  pills; the item form edits a group in place, with entries you can add, remove and reorder,
  each keeping its number for good. CSV exports the one-line summary, XML and JSON the
  structure. Changing a group is safe (a deleted field's values go with it; *Allow several*
  cannot be switched off while an item holds more than one entry), and a save that breaks a
  group is refused with the item and field named. In generated pages a template reaches
  inside a group — `{{address.city}}` — and repeats per entry: `{{#debit_cards}}…{{/debit_cards}}`.
- **A lookup's extra fields can show with each value** — "Beta Corp · Bergen · BC" in the
  lookup's own cell — instead of as columns of their own, chosen per lookup in List
  Properties. New lookups start this way; existing ones keep their columns. Either way the
  extra fields stay fields: filter, sort and export by them, or show one as a column.
- **List Properties shows one field at a time**: each field is a single line, and opening one
  shows its settings, so the dialog stays short however many fields a list has.
- **Generated pages.** A template page turns every row of a list into a page of its own —
  a customer, a project, a product — written from Markdown with `{{field}}` placeholders,
  `{{#field}}…{{/field}}` sections and a preview of any row. The list may live in another
  Space. The pages are real pages: searchable, linked, exported, readable by AI users. They
  stay in step by themselves: saving the list (or a list its lookup fields read) or the
  template updates them, changes made outside the wiki are picked up within minutes, a renamed
  row renames its page and keeps its address, and a row that is removed leaves its page
  behind, archived. A generated page cannot be edited directly — change the template or the
  list, or *Detach* the page to make it your own; its tags and other metadata stay editable.
  Start one from **New → Page Generator** — the Space's folders are listed under *Pages go
  in folder* to click; the template goes in the Space's `templates/`
  folder, has an icon of its own in the file tree, and is not offered as a New Page template.
  A generated page says so with an icon in its header; clicking it shows where the page comes
  from, with Detach. **Admin → Content → Generators** lists every
  generator in the wiki — its list, pages, owner and whether it is running or has stopped, and
  why — with Open and Re-render now.
  - Values from the list are shown as text: they cannot add HTML, links, includes or
    mentions to the page.
  - A template runs on behalf of whoever last saved it, and only while that person may edit
    its Space and read the list's. Someone without access to the list cannot use a template
    to publish more of it, and an AI user's edit pauses it until a person saves it again.

### Changed
- **New Spaces get one page template**, *meeting-notes*, instead of ten. Spaces that
  already exist keep the templates they have.
- **Shorter Content tabs in Admin**: *Index*, *Deleted*, *Retention* and *Metadata* (were Index
  Pages, Deleted Pages, Retention Policies and Page Metadata), to make room for Generators.
- **AI users in a generated page's chat know the page is generated.** They are no longer
  handed its path "to update it": they are told it cannot be edited and which list item and
  template it comes from — and, when the list is in the same Space, to change the item
  instead (below); otherwise to say what should change and point to the page's edit button.

### Deprecated
- **The static site export** (`export_static_site.php`) is no longer maintained and will probably
  be removed. It keeps working as it is, but new features — such as a list's groups of
  fields — are not added to it. It prints a notice when run.

### Fixed
- **A page generator made nothing for rows whose pages had been detached and then
  deleted.** A detached row now stays out only while its detached page exists; delete that
  page and the next render makes a fresh one. (Before, Re-render said "Nothing changed".)
- **A generated page's header came back unfolded.** Unfolding it, going to another page and
  coming back (by a link or a tab) showed it open; it starts folded every time now.
- **A new page generator wrote "Ann (1)" beside the pages a deleted one left.** Deleting a
  template and making a new one for the same list and folder found the archived pages on the
  names it wanted, so it wrote copies beside them (and Re-render then said "Nothing
  changed"). It now takes those pages over — same names, same page ids — when nobody has
  edited them since they were archived, and folds copies an earlier version made back into
  them. An archived page someone edited is left as it is.
- **A page generator that had stopped showed "Rendering…" for good** on its template, instead
  of why it stopped — a missing list, an owner without access, a broken template. It says why.
- **A list item's value could run script.** The item view and item form inserted values as
  HTML, so a value containing markup ran for anyone who opened the item. Values are shown
  as text now.
- **Deleting a list field left its values behind** in every item and in views that showed or
  filtered on it. They are removed with it.
- **Large Spaces loaded slowly.** Listing a Space's pages looked each one up by scanning the
  whole index, so the cost grew with the square of the page count: 10,000 pages took 1.2 s
  on every tree refresh. It is a lookup table now — 0.03 s.
- **A file too large to upload said only "HTTP error 413".** A files library now checks
  each file against the wiki's upload limit before sending it and names the file, its size
  and the limit. A 413 from the web server or a proxy in front of it (nginx's default is
  1 MB) now says what it means and which settings raise the limit.

## [2026.11.3] — 2026-11-12

Sign-in becomes one security level per site — single sign-on, single sign-on plus email
codes, email codes, or the new username/password mode — with one method per account, and
single sign-on can admit people automatically by rules on their claims. Wiki Pulse gathers
mentions, comments and content health behind one icon; a Help dialog (Alt+H) lists the
keyboard shortcuts; workflows can make web requests; and nothing can be created inside a
files library any more.

### Added
- **Username/password sign-in** (`AUTHENTICATION=password`). Hashes live in
  `credentials.json`, never `users.json`; one message for every failure and equal timing
  for unknown addresses; throttling per account and per address; set-password and reset
  links that work once and expire, built from `APP_BASE_URL` only; admins send a link or
  make a temporary password shown once; people change their own in My Preferences, which
  signs out their other sessions. `tools/set_password.php` makes the first admin.
- **Automatic access for single sign-on** (Admin → Requests). Rules on the provider's
  claims — for Entra ID typically the tenant (`tid`), `groups` or `roles`, or a verified
  email domain — give a first-time sign-in an account straight away as Reader or Editor in
  chosen Spaces, without an access request. People who match no rule file a request as
  before, or can be turned away with none. Rules never grant Admin, never change an
  existing account, and never admit someone whose address matches an existing account —
  that stays a request so it can be linked. Requests now show the claims the provider sent,
  and which rule would admit them. SSO sign-in reads claims from the ID token as well as
  userinfo, which AD FS needs, and falls back to the sign-in name when Entra sends no email.

- **Workflows can make a web request.** A new action sends GET, POST, PUT, PATCH or DELETE
  to an address, with headers and a JSON, form or text body. Values like `{{page}}` can be
  used in the path, query, headers and body, each encoded for where it lands, so a page
  name cannot change the request around it. The server part of the address is fixed when
  the workflow is saved. Addresses inside the server's own network — loopback, private
  ranges, link-local such as the cloud metadata service — are refused unless
  `WEB_REQUEST_ALLOW_PRIVATE` is set; redirects are not followed, and a non-2xx answer is a
  failure like any other. The query string and header values are kept out of the run
  history and logs.
### Changed
- **Nothing is created inside a files library.** The sidebar's *New …* is off while a
  library is open (its tooltip says why), and the server refuses creating, saving, moving,
  copying or dropping wiki content in or below a library — for AI users too. A library's
  own folders and files are unaffected.
- **Help: a ? icon in the sidebar, and Alt+H from anywhere.** It opens a dialog with the
  keyboard shortcuts in two groups — reading (S for the sidebar, E to edit, the tab keys)
  and editing Markdown (Alt+S to save, headings, links, find and replace, indentation…) —
  and a button to the online documentation at astucia.wiki/docs, in a new tab. Alt+H
  replaces the editor's Alt+A shortcut list, and works while reading too.
- **Wiki Pulse replaces three sidebar icons.** My Mentions, My Comments and Content Health
  are now the tabs of one dialog behind one pulse icon — Mentions · Comments · Broken links
  · Stale · Empty — and the unread-mentions count sits on that icon. Each tab says whether
  it covers the whole wiki (Mentions) or the current Space. It opens on Mentions when there
  are unread ones, otherwise on the tab you used last. Readers see only their own two
  tabs; with authentication off there are only the Content Health tabs.
- **`AUTHENTICATION` is now the site's one security level**: `sso`, `sso+email`, `email`,
  `password` or `off`. The old values still work (`oidc`, `otp`, `both`). In `sso+email`
  each account uses **one** method: an account with single sign-on no longer accepts email
  codes (a request for one mails "use single sign-on" instead), and people can only move
  their own account up to SSO — taking an email code or dropping SSO is an admin's call.
  Raising the level, or an admin removing a method, ends the sessions that came in the
  weaker way. Leaving `password` deletes every stored password.
- **New logo** (`logo3.svg`) in the sidebar, on the login page and in the static site export.
  It is white, drawn for the dark sidebar; the login page shows it on a tile of the
  sidebar's colour so it stays visible on the white card.

### Fixed
- **Retention Policies used a narrow column**, so the Log files table wrapped its last two
  columns. The tab now uses the full width of the admin area.
- **Three test suites could not fail** (`skills`, `code_copy_ui`, `tabs_ui`): they never
  returned a failing exit code, so the runner counted their failures as passes.
- **Admin → Users said "Add OTP User" in the password mode**, and its hint said new users
  arrive through the Requests tab on wikis that have none. The button and the hint now
  follow the sign-in mode. The Requests tab, hidden on wikis without single sign-on,
  also stays hidden now — switching to the Users group used to bring it back.

### Security
- **An unrecognised `AUTHENTICATION` in the Docker image opened the wiki.** Any value the
  image's config did not know became `off`, giving every visitor admin rights — a typo was
  enough. It now signs nobody in.

## [2026.11.2] — 2026-11-10

Files libraries grow up: subfolders, drag and drop of files and whole folders, a scrollbar
when they are long, and a mark-then-act toolbar with Open, Download and Delete. Content
Health drops its Orphans list. Three security fixes in the same area: deleting a library
file could reach any Space, uploads could overwrite or plant dot-files, and an uploaded HTML
or SVG file opened inline ran with the reader's session.

### Added
- **Files libraries have subfolders.** *New folder* in the library toolbar; a folder opens on
  click, a `..` row leads back out, and the title shows where you are. Folders can be deleted
  with everything in them (after a confirmation).
- **Open or Download, chosen in the toolbar.** In a files library a click marks a file
  (several can be marked) instead of following a link; the toolbar then offers **Open** (one
  file, in a new tab — the browser shows what it can and downloads the rest), **Download**
  (always saves) and **Delete**. Double-click or Enter opens a file directly.
- **Drag and drop into a files library.** Drop files — or whole folders, which keep their
  structure — anywhere on the library to upload them into the folder being shown.

### Fixed
- A long files library had no scrollbar: the list grew past its clipping pane.
- A `.md` or `.json` stored in a files library was given a page id and showed up in search
  and the knowledge graph, though never in the tree. Libraries are now skipped by the page
  index and the search index; ids left by older versions are dropped on the next sync.
- `upload_to_folder` no longer overwrites a file of the same name (it becomes `name (1).ext`,
  as for dropped pages) and refuses dot-names such as `.htaccess` or the library's marker.

### Security
- `getfile.php` served uploaded HTML, SVG and XML inline on the wiki's own origin, so
  opening one ran its scripts with the reader's session. These types are now served with
  `Content-Security-Policy: sandbox` when opened inline, every file gets
  `X-Content-Type-Options: nosniff`, and the file name in `Content-Disposition` is escaped
  (a `"` in a name used to end the header).
- `delete_folder_file` took a `PAGES_DIR`-relative path and deleted it with no Space or
  library check, so any editor could delete any file in any Space — another Space's pages
  and `index.json` included. It now takes the library and a path inside it, resolved through
  `sanitize_path()`, and refuses anything outside a library.

### Changed
- **AI users are told that `;` and `#` are Mermaid syntax.** Prose written into a diagram
  message or label used to break the whole diagram; the built-in instructions now say to
  write a comma or `#59;` / `#35;`, and to quote a flowchart label holding brackets.

### Removed
- Content Health no longer has an **Orphans** list (dialog tab, `content_health` response and
  `wiki_content_health` text). Every page is reachable from the tree, so a page nothing links
  to is not a problem in this wiki.

## [2026.11.1] — 2026-11-04

Saving no longer overwrites somebody else's change; Content Health lists the broken links,
orphans, stale and empty pages of a Space; AI users can be switched off; one realtime
connection per browser instead of one per tab, which stops many open tabs from hanging the
wiki; and the Docker image can serve HTTPS with HTTP/2 itself and bundles Mercure 1.1.6.

### Added
- **Switch an AI user off.** Admin → AI → AI Users has an on/off switch on each row and in
  the form. A switched-off AI user does not answer mentions — the thread gets the reply "AI User
  <name> is currently disabled" instead — is
  not offered in the `#` type-ahead or as a chat's focus, takes no `/aiJob`, skips its
  scheduled jobs and its workflow actions (skipped, not failed), ends any job already
  queued for it with a reason, and its token is refused over REST and MCP. Nothing is
  deleted: switching it back on restores everything. Each switch is audited.
- **Saving no longer overwrites somebody else's change.** If a page was changed while you
  were editing it — by another person, an AI user, a workflow or a sync — saving no longer
  silently replaces their version. A dialog shows what differs and asks: keep editing, load
  their version (your text is copied to the clipboard first), or overwrite. Changes to the
  page's front matter alone never count as a conflict. Data pages get the same dialog; a list
  shows the current rows and says your last change was not saved; a diagram asks before
  overwriting. A draft held in a background tab keeps the version it started from. Saves
  through the API, MCP and AI tools are unchanged unless they opt in with `base`.
- **Content Health.** A new sidebar button for editors and administrators lists what in the
  current Space needs attention: broken links (to pages that no longer exist, `[[wikilinks]]`
  no page answers to, embedded attachments that are missing), orphans no other page links
  to, stale pages (a front matter `review_by:` date has passed, or nothing changed for a
  chosen period, with the `owner:` shown), and empty pages. Click a row to open the page.
  Links into a Space you cannot read are left out. AI users and MCP clients get the same
  report as the `wiki_content_health` tool.
- **The Docker image serves HTTPS with HTTP/2 when it has a certificate.** Put `cert.pem`
  and `key.pem` in `/data/tls/`, or set `TLS_SELF_SIGNED=true` to have a pair generated,
  and publish port 443. Port 80 is unchanged, so a container behind a reverse proxy needs
  nothing new — enable HTTP/2 on the proxy. The startup log says which mode it is in.

### Changed
- **Mercure 1.1.6** in the Docker image and as `install-mercure.sh`'s recommendation. It is
  built on Caddy 2.11.8, which fixes the idle write timeout the image's hub config worked
  around, so that workaround is gone (the installer still writes it for an older hub).

### Fixed
- **Many open tabs no longer hang the wiki.** Each tab used to hold its own realtime
  connection, and over HTTP/1.1 a browser allows only about six per site — so with six tabs
  open, every other request from that browser waited forever. Now one tab, the one you are
  using, holds the connection and passes updates to the others; switching tabs moves it
  without losing an update. Serving the wiki over HTTP/2 is still recommended.
- **The editor's emoji picker has its background again.** Its box collapsed to nothing,
  leaving the emojis floating over the page with no panel behind them: two equally specific
  style rules pinned it to its button from above and below at once.
- **The knowledge graph sees a wikilink to a page created after the page that names it**
  at once, rather than once the linking page is next edited. A `?pageid=…&space=Other` link
  is no longer counted as an edge to a page in this Space, `{include:…}` now counts as a
  link, and links shown as examples inside code no longer count at all.

## [2026.10.8] — 2026-10-28

AI feedback where a page is discussed — a workflow can post an AI's review in the page's own
chat, creating it if needed, and AI users get a tool to do the same; failed workflow runs
announce themselves to administrators with a link to the log; one Retention Policies tab for
chat, mentions, and the wiki's own logs and run histories; Podman support; and fixes found
along the way.

**Upgrading:** nothing to do. Every log is kept forever until an administrator sets a limit
under Admin → Content → Retention Policies, so this release deletes no files. If a workflow's
AI action failed with "The AI user no longer exists", it was a person sharing the AI user's
id; it now works, though giving that person a new id is still worth doing.

### Added
- **Podman.** The published image already ran under Podman unchanged; now there is a
  ready-made Quadlet unit, `docker/astucia-wiki.container`, that runs it as a systemd
  service with health checks and `podman auto-update`, and a *With Podman* section in
  `DOCKER.md`. Rootless installs with a host directory need
  `--userns=keep-id:uid=82,gid=82 --user 0` — without it the entrypoint cannot tell your
  directory from a fresh volume and hands it to a subuid. The entrypoint now says so in
  its log when it sees rootless Podman.
- **AI feedback in a page's own chat.** A workflow's AI action — and its chat action — can
  now post in the chat of the page that triggered the run, creating that chat if nobody
  has opened it yet: *on every save, review the page and leave the review beside it*.
  The thread path of either action also takes `{{…}}` variables, and two new ones exist:
  `{{page_id}}` and `{{page_chat}}`. Feedback arrives once the page has been quiet for the
  workflow's delay and the runner has come round — a couple of minutes, not instantly.
- **`wiki_post_chat`**, a tool for AI users: post a message in a chat thread, or in a
  Markdown page's own chat, which is created if needed. It notifies nobody — that remains
  `wiki_mention_users` — and is a write tool like the others: editor role, not in a
  read-only Space, never beside a skill or a memory.
- **An AI is told the page's id.** In a page chat it learns the page's id and the thread's
  own, and a workflow's AI action learns the page's id, its page chat (and whether it
  exists yet) and where its reply will be posted — so it links the page by id, and does
  not post a reply the workflow is already posting for it.
- **A failed workflow run tells the administrators.** Any administrator with the wiki open
  gets a notification that stays until dismissed, naming the workflow and the error, with
  a link that opens the run's log. Every failed run now keeps a log — before, only a run
  with an AI action did — ending in what each action did. Failures from before the page
  was opened are not announced again. Instant with realtime on, within a minute without.
- **`MIRRORS` for `docker/build.sh`**: push the same build to further registries (e.g.
  GitHub Container Registry) under the same three tags, verified to share one digest.

- **Retention Policies.** Admin → Content → *Chat Retention* and *Mentions* are one tab now,
  joined by the wiki's own log files — access, error, AI-job run, workflow run and audit
  logs — and the AI-job and workflow run histories. Each log can be given an age limit, and
  each row shows what the log holds and what the limit you type would delete before you
  save. Old files are deleted once a day by the background runner — whole files only,
  never today's — or at once with *Clean up now*. **Every log is kept forever unless you
  set a limit, so upgrading deletes nothing**; the run histories keep their old limits
  (7 days / 100 jobs, 14 days / 1000 workflow runs), now adjustable. Shortening the audit
  log is itself recorded in it. Logs written by the web server, PHP or cron are not
  managed — use logrotate for those.

### Changed
- **A workflow run's History keeps at most 1 KB of an AI reply**, ending in "..." when
  longer. The whole reply is still posted to the thread and kept in the run's log.

### Fixed
- **A chat message no longer shows an older message's date.** Consecutive messages from
  one author are drawn under a single name and time; a message posted weeks after the same
  author's last one — such as a workflow's reply in a quiet page chat — sat under that old
  header and read as written on the old date. A new header now starts after a gap of five
  minutes, in the chat view and in the page chat panel alike.
- **A workflow's AI action no longer fails with "The AI user no longer exists" when a
  person has the same user id as the AI user.** Older account code could give a person and
  an AI user the same id, and the runner took whichever came first in the user list. It now
  looks for an AI user for an AI action and a person for the owner check and email
  recipients — where the same mix-up could switch an administrator's workflow off, or skip
  a recipient.
- **The container listens on IPv6 as well.** Under rootless Podman, `http://localhost:8080`
  resolved to `::1`, was accepted by Podman's port forwarder and then reset, because nginx
  listened on IPv4 only — and a browser does not retry on `127.0.0.1` after a reset. The
  entrypoint adds the IPv6 listener only when the kernel has IPv6, so a host booted with
  `ipv6.disable=1` still starts.

## [2026.10.7] — 2026-10-27

AI skills — procedures an administrator writes once for every AI user to follow; one
account that can sign in with both single sign-on and an email code; agent-job schedules
from every few minutes to yearly, or any cron expression; service tokens stored only as a
hash; and a set of fixes found while checking the documentation against the code.

**Upgrading:** check your `config.php` for `ANONYMOUS_ACCESS_ENABLED` — an install copied
from an earlier `config.php.txt` has it `true`. Existing service tokens are converted on
the first request and keep working, but can no longer be viewed: regenerate one you have
not stored.

### Added
- **Richer schedules for agent jobs.** Besides daily, weekly and monthly, a job can now run
  every N minutes or hours (optionally only between two times and on chosen days — "every
  30 minutes, 08:00–17:00, Mon–Fri"), every N days / weeks / months / years, on "the second
  Tuesday" or "the last weekday" of a month, within an optional start and end date — or on
  any **cron expression** (`*/30 8-17 * * 1-5`, `@weekly`, …). The form previews the next
  five runs as you edit it and flags a bad cron expression while you type; the job list
  gains a *Next Run* column. Existing jobs keep their schedules unchanged.
- **AI skills.** Procedures an administrator writes once, in the open Agent Skills format
  (a folder with a `SKILL.md` holding `name` and `description`), which AI users read when a
  request matches. Per Space in a `skills/` folder, and wiki-wide; a Space's skill replaces
  a wiki-wide one of the same name. Managed in the new **Admin → AI → Skills** tab, switched
  on per Space (Space settings → AI, off by default) and per AI user (on by default).
- **Only administrators can change skills, and no AI user can**, whatever its role — the
  `skills/` folder is refused to everyone else for every kind of write.
- **`/skill <name>` in a chat** makes an AI follow that skill for the request, with names
  completed as you type; it works for queued jobs too.
- **Import skills from a git repository or a zip file.** You choose which skills to keep and
  where before anything is written. Only text and images are imported — scripts are left
  out, and the import lists what was dropped.
- **Skills are MCP prompts**: `mcp.php` answers `prompts/list` and `prompts/get`.
- The Docker image includes PHP's `zip` extension.
- **One account can sign in with single sign-on and with an email code** (with
  `AUTHENTICATION = 'both'`). *My Preferences → Sign-in methods* adds the other method —
  through the identity provider, or with a code sent to the new address — and removes one
  as long as another remains. *Admin → Users* shows a badge per method and can give an SSO
  account an email-code address. Existing accounts need no migration.
- **A duplicate access request can be answered with a link.** When an email-code user signs
  in with SSO by mistake, the *Requests* tab says which account the address matches and
  offers *Link to …*. Nothing is linked on the address alone — it may have been typed by
  whoever asked — so the next SSO sign-in sends a code to the existing account's address,
  and only that code joins them. Approving such a request anyway asks first, and approving
  an identity that already belongs to an account is refused.

### Security
- **`config.php.txt` no longer turns anonymous access on.** Its comment said anonymous
  read-only browsing was off by default, but the line set `ANONYMOUS_ACCESS_ENABLED` to
  `true` — so a manual install copied from the template let anyone read the wiki without
  signing in. The Docker image was not affected. **Check your own `config.php`.**
- **Service tokens are stored only as a hash, and shown once.** AI-user (`wk_ai_…`) and
  API-account (`wk_sys_…`) tokens sat in `users.json` in plain text and came back in every
  admin listing, so a backup of that file — or any admin page load — handed out working
  credentials. Now only a SHA-256 hash and a short hint (`wk_ai_…3f9a`) are kept. A new or
  regenerated token is shown once, in a dialog that says to save it; lost tokens are
  regenerated. **Existing tokens keep working** — they are converted in place on the first
  request, with no backup copy left behind. The API Agent Instructions no longer send the
  token to the server.

### Fixed
- **My Preferences opened for email-code users again.** It looked the account up by an SSO
  identity those sessions do not have, and answered "Not authenticated."
- **Deleting a page is committed to git**, with its attachments, in one commit. Deletions
  were never committed, so *Admin → Content → Deleted Pages* — which reads them from git —
  did not list pages deleted in the wiki.
- **Deleted Pages looks in the right Space.** It checked whether a page still existed
  outside its Space, so it could list a page that still existed and miss one that was gone.
  JSON pages are listed too.
- **Moving a page to another Space keeps its tags and its creator.** Every tag was dropped,
  and a single page was credited to whoever moved it.
- **`/purge` keeps pinned messages and a queued job's placeholder**, as auto-purge always
  has. Without the placeholder, the answer to a queued `/aiJob` had nowhere to go.
- **The git tracking switch works on JSON pages.** It stored nothing for them, and the page
  reported tracking as off while every save was being committed.
- **"Blank diagram" is blank.** It used the Space's `default.drawio`, customised or not. A
  Space without `default.drawio` now gets an empty diagram instead of refusing, and a failed
  *New* shows why instead of doing nothing.
- **Access requests are mailed to `ADMIN_EMAIL`**, as `config.php.txt` says, rather than to
  the wiki's own sending address (still the fallback when `ADMIN_EMAIL` is unset).
- Readers no longer see *Save as page* / *Append to page* on chat messages, which the server
  refused. The MCP server URL hint, the env example and DOCKER.md no longer describe things
  that changed.

## [2026.10.6] — 2026-10-25

The tag cloud stays usable on a wiki with many tags and groups nested tags by branch, a
nested tag shows only its last part, and the Docker image moves to Mercure 1.1.5 and PHP
8.5.12.

### Changed
- **The tag cloud shows the 40 most-used tags**, alphabetically, with *Show all* for the
  rest. Typing in the sidebar search box narrows it to the matching tags while you type;
  Enter still searches the pages. The cloud scrolls instead of growing past half the
  window.
- **Nested tags are grouped by branch in the tag cloud.** `Department/Finance` and
  `Department/HR` appear under one *Department* chip, which counts the pages under it once
  each; its arrow opens the next level, and clicking the name lists every page under it.
- **A nested tag shows its last part** — *Finance* rather than `Department/Finance` — in
  the tag cloud and in a page's tag list. The full path is the tooltip.

### Security
- **The Docker image bundles Mercure 1.1.5**, built with Go 1.27.3, which distrusts
  compromised intermediate certificates (GO-2026-6809). Re-verified on the real hub:
  Space isolation, root and per-user topics, and refusal of a forged token.
  `tools/install-mercure.sh` and the README now recommend 1.1.5.
- **The Docker image is built on PHP 8.5.12**, the security release of 21 October 2026.

## [2026.10.5] — 2026-10-22

Tags get a wiki-wide taxonomy: a tree of folders and items, a tagging mode, a tag picker,
front-matter fields with fixed values, and tags kept in front matter where a Space wants
them. AI users are told how their Space behaves. Spaces can be deleted, the editor gets
an emoji button, and the bundled Mercure hub moves to 1.1.4.

### Added
- **A wiki-wide taxonomy for tags.** Tags can now be nested (`Department/Finance`), and
  one tree of terms, kept in `taxonomy.json` at the root of `PAGES_DIR`, organises them
  for every Space. **Folders** group (`Department`); **items** are the tags pages carry, and
  an item can hold narrower items (`Finance` and `Finance/Budget`). A folder sits at the
  top level or inside another folder, not inside an item. Admin → Content →
  **Taxonomy** opens a tree editor in its own large window: one toolbar for the selected folder or item, a details
  panel, inline rename, keyboard navigation and drag and drop to move. Renaming, moving or
  merging retags every page that uses it, in every Space. Tags pages already use can be
  added to the tree in one click. Matching is
  case-insensitive, and a parent finds the pages tagged with its children — in tag pages,
  advanced search (`tag:`) and AI search.
- **A tagging mode:** *Free* (any tag; a new one joins the tree), *Suggest* (a new tag
  joins the tree after the user confirms) or *Controlled* (only terms; tags pages already
  have are kept). It applies to every way a tag is written: the tag field, AI users and
  workflows. A workflow's tag action is checked when it is saved.
- **A tag picker** beside the tag field: the whole tree in a lightbox 80% of the window,
  with a filter, descriptions, usage counts and the page's tags that are not terms. The tag
  field's type-ahead now offers terms by any part of their path.
- **Taxonomy export and import.** Import checks the file first, lists every problem it
  finds, and asks before replacing the current tree.
- **Tags in front matter**, a per-Space setting (Space settings → Content, off by default).
  When on, a page's tags are also kept in `tags:` in its front matter, so the
  classification travels with the file. It applies to tag changes from then on. A tag only
  the front matter has is never removed by it, and the file's modification time is kept.
  Where a page's front matter and its tags disagree, the tag area offers to add the
  missing tags in either direction, or to ignore the difference.
- **Front-matter fields bound to the taxonomy.** A folder can be bound to a field,
  such as `department` on the Department folder, and then `department:` takes the name of
  an item inside it. The Metadata panel offers it as a dropdown (several values where the
  field allows a list) and refuses anything else, as do workflows. Renaming or merging a
  value updates every page that uses it. Advanced search filters on it
  (`department:Finance`, which also finds the items below Finance), and so can AI users.
  A value a page already had from outside the wiki is kept and marked as not in the
  taxonomy.
- **`wiki_get_taxonomy`**, an AI tool returning the tree and the mode, so AI users tag
  with existing terms.
- **AI users are told how the Space they work in behaves**: the tagging mode and taxonomy,
  the front-matter fields with fixed values (and those values), whether tags or dates are
  kept in front matter automatically, and whether the Space is read-only — each only when
  it applies. A page an AI writes is held to the bound fields' values.
- **Delete a Space** from Space settings → Advanced, after typing its name. The folder is
  moved to `WIKI_SYSTEM_DATA/deleted_spaces/`, not erased. The last Space and a read-only
  Space cannot be deleted. Access lists, scheduled jobs, queued jobs and workflows that
  named it are cleaned up.
- **An emoji button in the editor toolbar**, inserting at the cursor; Ctrl+Z removes it.

### Changed
- The New Space dialog asks about tags in front matter too, and is wider; on a short
  window its settings scroll, so the Create button stays on screen.
- **The Docker image no longer contains `.claude/` or `*.bak` files.** Images up to
  2026.10.4 shipped Claude Code's design notes and local settings in `/var/www/html`.
  Nothing sensitive was in them, and nginx refuses dot-paths, so they were not reachable
  over the web — but anyone who pulled the image could read them.

### Security
- **The bundled Mercure hub is 1.1.4** (`Dockerfile`, `tools/install-mercure.sh`). It closes
  two authorization gaps in the hub. Neither was reachable in this wiki's setup — it does
  not run the hub in compatibility mode and sets no per-token subscription limit — but
  there is no reason to stay behind. Space isolation on the push channel, the two-hub
  setup and the idle-stream workaround were re-verified against the real 1.1.4 binary.
  Bare-metal installs: `sudo ./tools/install-mercure.sh 1.1.4` upgrades every instance and
  keeps their keys. 1.1.3 was never released, and the installer says so.

### Fixed
- A browser left open on a Space that had been deleted, renamed or merged away saved its
  next page at the root of `PAGES_DIR`, where a folder could then appear as a new Space.
  Such writes are now refused.

## [2026.10.4] — 2026-10-11

The bundled realtime hub moves to Mercure 1.1.2, and the installer can now give each wiki
on a machine its own hub. Email-code users can stay signed in, a workflow can listen for
several events, and new Spaces get a new start page.

### Added
- **"Keep me signed in" for email-code (OTP) logins.** Ticked by default on the login
  page, it keeps you signed in on that device across idle timeouts and browser restarts.
  Before, every lost session meant asking for a new code. It lasts `OTP_REMEMBER_DAYS`
  (default 30; `0` removes the option). Signing out ends it. Removing an account, or
  changing its login address, ends every sign-in it had, and a role change applies at
  once. Only a hash of the token is stored, in `WIKI_SYSTEM_DATA/remember_tokens.json`.
- **A workflow can be started by several triggers**, for example "created or updated",
  instead of needing one workflow per event. A save that is both an update and a
  watched field change makes one run, named after the field change. Existing workflows
  keep working unchanged.
- **AI memory can be switched on when a Space is created.** The New Space dialog now asks
  about it alongside the two front-matter settings, unticked by default. Before, it could
  only be turned on afterwards in the Space settings. As there, AI users also need
  Learning switched on.
- **Several wikis on one machine can each have their own realtime hub.**
  `sudo MERCURE_INSTANCE=<name> ./tools/install-mercure.sh 1.1.2` installs a separate hub
  with its own service, key, port and identities, and prints the `config.php` lines for
  that wiki. Previously the installer supported one hub per machine, and two wikis sharing
  it received each other's live-update events, including page and Space names. Without
  `MERCURE_INSTANCE` nothing changes for a single-wiki install.

### Changed
- **Deleting a page keeps you where you were.** The next page in the same folder opens.
  When that empties the folder, the folder is selected instead. Before, every delete went
  back to the Space's start page.
- **A new start page for new installs and new Spaces.** The tour on `Main.md` is
  rewritten. Among other changes, it covers the Inline and Classic editors, custom
  instructions for AI users and MCP servers. Existing start pages are not touched.
- **`tools/install-mercure.sh` shows its plan and waits for a key press** before changing
  anything, and notes that one hub serves one wiki. Set `MERCURE_ASSUME_YES=1` to run it
  unattended.
- **Re-running the installer upgrades every hub on the machine**, since they share one
  binary. Each keeps its port, key and identities, and only the hubs that were running are
  restarted. A hub installed with a custom `MERCURE_PORT` no longer moves back to port
  3000 when it is upgraded without the variable.

### Fixed
- **A Space created with automatic front-matter stamping on now gets a stamped start
  page.** Its `Main.md` was the one page in the Space without `created`, `createdBy`,
  `updated` and `updatedBy`, because the Space's settings were saved only after the page
  was written. Existing start pages get the fields on their next save, as before.
- **Creating a Space with an invalid setting no longer leaves an empty Space behind.**
- **Admin → Wiki Info shows the hub version on bare-metal installs.** The installer wrote
  the version where the web server could not read it, so it showed as unknown. Re-run
  the installer to write it where the wiki looks.

### Security
- **The bundled Mercure hub is 1.1.2.** 1.1.0 closes gaps a second audit of the hub found.
  One of them affected this wiki: a signed-in user could send a live-update request that
  made the hub allocate about 1 GiB of memory. 1.1.1 updates the hub's HTTP/2 server. That
  part is not reachable in this wiki's setup, because the hub listens only on loopback
  behind nginx. 1.1.2 changes how a hub behind a reverse proxy works out its own address.
  That does not apply here either, because this wiki's hub configuration names its address
  explicitly. No configuration changes: the wiki's tokens and hub configuration work
  unchanged.
  - Space isolation on the push channel was re-verified end to end against the real 1.1.2
    hub, including between two hubs on one machine.
  - `tools/install-mercure.sh` now warns when installing anything older than 1.1.0.
  - **Docker installs:** update the image. **Bare-metal installs:** re-run
    `sudo ./tools/install-mercure.sh 1.1.2`.

## [2026.10.3] — 2026-10-06

The bundled realtime hub moves to Mercure 1.0.4, with upstream's advice for custom hub
configurations applied to ours.

### Security
- **The bundled Mercure hub is 1.0.4.** Upstream's release fixes its *default*
  configuration: since 1.0.3, compressing the live update stream cost several MiB of memory
  per connected browser, and compressing private updates alongside data an attacker can
  influence allows BREACH-style attacks. **This wiki was not affected** — its hub
  configuration never compressed anything, and the Docker image's nginx did not compress
  the stream — but the protection is now explicit rather than incidental:
  - nginx says `gzip off` for `/.well-known/mercure`, in the Docker image and in the nginx
    snippet `tools/install-mercure.sh` prints, so adding the stream's content type to the
    gzip list can no longer switch compression on.
  - Both hub configurations set upstream's `write_idle 5s` workaround, so a browser that
    stops reading cannot hold up delivery for a minute. Quiet connections are not affected:
    verified on 1.0.4 that a stream idle for 70 seconds still receives its next event.
  - Space isolation on the push channel was re-verified end to end against the real 1.0.4
    hub, and through the Docker image's nginx.
  - **Docker installs:** update the image. **Bare-metal installs:** re-run
    `sudo ./tools/install-mercure.sh 1.0.4`, and add `gzip off;` to the hub's nginx
    location if you copied the earlier snippet.

## [2026.10.2] — 2026-10-06

Workflows: the wiki can now act on its own when a page changes.

### Added
- **Workflows** — Admin → Content → Workflows. "When this happens to a page, do that",
  set up by administrators.
  - **Triggers:** a page created, saved, deleted, renamed or moved, a tag added or
    removed, or a front-matter field changing (optionally *to* a value, such as
    `status` → `approved`). Narrowed by space, folder, page type, a tag the page must
    have, and "ignore AI edits".
  - **Actions,** run in order: send an email, give an AI user an instruction (it gets the
    page's content, and its reply can be posted to a chat), post in a chat, add or remove
    tags, set a front-matter field. Text can use placeholders such as `{{page}}`,
    `{{url}}` and `{{actor}}`.
  - **An overview** with an on/off switch per workflow, its last result and a run history,
    and full logs for AI runs.
  - **Test** shows what a workflow would do for a page without doing it, including which
    filter would exclude the page. **Run now** performs the saved workflow for real on one
    page, so you can see it work before switching it on.
  - **Browse buttons** on every folder and page field, and an × to clear one.
  - Workflows run in the background, a couple of minutes after the change, through the
    existing `run_ai_agent_jobs.php` cron job; saving a page never waits for one. Changes
    made outside the wiki (git pull, file sync) do not trigger them.
  - **Safeguards:** a workflow never triggers itself and chains stop after three steps;
    repeated saves of a page within the quiet period become one run; each workflow has a
    runs-per-hour limit and switches itself off, emailing the administrator, after five
    failures in a row; read-only spaces skip every action that writes.

### Fixed
- **Restoring a deleted page from git history now indexes it correctly.** It was recorded
  under its absolute file path, so the restored page had no id until the next folder
  listing gave it a second one, the broken entry stayed in the index, and it was missing
  from SQLite search. It is now indexed under its own path, credited to whoever restored
  it, and searchable straight away.

## [2026.10.1] — 2026-10-05

LLM providers set up once and shared by every AI user, avatars for people and AI users,
and two dependency security upgrades.

### Security
- **The bundled Mercure hub is 1.0.3**, upstream's release of Caddy 2.11.7's security
  hardening: idle read/write timeouts against slowloris, a 16 KiB cap on request headers,
  and request headers containing `.` dropped. Everyone running the Docker image should
  update, since the hub ships inside it.
  - The protocol is unchanged, and Space isolation on the push channel was re-verified end
    to end against a real 1.0.3 hub. An idle subscription is not cut by the new stall
    timeout, because the hub's heartbeats count as activity.
  - **Bare-metal installs should re-run `sudo ./tools/install-mercure.sh 1.0.3`**, which
    now warns for anything older. Docker installs need nothing beyond the new image.
- **phpseclib is 3.0.57** (from 3.0.55), pulled in by the OpenID Connect client to verify
  login tokens. `composer audit` reports no remaining advisories.

### Added
- **LLM Providers — set up an endpoint and key once.** Admin → AI → LLM Providers holds
  the shared connection records (provider, URL, API key, extra headers); an AI user names
  one and keeps its own model, tuning and behaviour. Ten AI users on one account no longer
  mean ten copies of the key, and rotating it is one edit. The key never leaves the server,
  and a provider still in use cannot be deleted — the refusal names the AI users.
  - **Existing AI users are migrated automatically** on the first request (or cron tick)
    after the upgrade: AI users whose provider, URL, key and headers agree share one new
    provider; anything differing stays separate. `users.json` is backed up once to
    `users.json.pre-connections.bak` before the keys leave it.
- **Avatars.** An admin can give an AI user one of 100 icons (Admin → AI Users → Avatar),
  and anyone can choose their own in My Preferences. They appear in chat, page chat and
  rendered comments; "none" looks as it always did. The icons are Noto Emoji, vendored so
  that drawing a chat bubble never contacts anybody. A change shows at once in the browser
  that made it and on the next poll everywhere else.
- **New → JSON Data** creates a data page with a starter object, from the sidebar and from
  a folder listing's New menu.
- **Enter keeps the indentation** of the line you are on, so a nested list item continues
  at its level. Shift+Enter is still a plain line break.
- **Icons on every tab and group in the Admin panel.**

### Changed
- **Claude Opus 5.5 and Sonnet 5.5 are listed in the model rules** they already inherited
  from Opus 5 and Sonnet 5, so the table says which models it has been checked against.

### Fixed
- **A tag change reaches other browsers straight away.** Tags travel with the file tree,
  but changing one announced only the page — so another browser's tree, tag cloud and open
  page waited out the five-minute safety poll. The open page also no longer shows the tags
  it was opened with when the tree has newer ones, and two index writes within one second
  are no longer mistaken for one.

## [2026.9.12] — 2026-09-29

Notifications that reach you when you are not looking at the wiki, mentions that stop
piling up, and a run of fixes to things that looked like the wiki had eaten your input.

### Added
- **The tab title and favicon say when you have been mentioned.** A count appears in the
  browser tab while the window is not focused (`(3) Astucia Wiki`) and a dot on the
  favicon while anything is unread — so a mention arriving while you are in another
  application is visible without the window being brought forward. Deliberately the two
  mechanisms that need no permission and work over plain HTTP; a real OS notification is
  a separate decision, not built.
  - The mention badge **keeps checking while the tab is in the background**, at a slower
    rate. It used to stop entirely, which is exactly the case the tab title is for.
- **A mention now reaches you the moment it is written.** Posting a chat message or
  saving a page that names someone publishes a realtime event for that person, so the
  badge and the tab update at once instead of waiting for the next scan. Only the names
  a save *adds* are announced, so editing a page that has mentioned you since March does
  not notify you again every time anybody touches it.
- **My Mentions and My Comments open in a lightbox** instead of replacing the page you
  are reading. Close it and you are exactly where you were.
- **Mentions have an age limit** — Admin → Content → Mentions, 90 days by default, `0`
  for no limit. Nothing is deleted: a mention is found by reading pages and chats, so
  this only limits how far back the search looks, and raising it brings the older ones
  straight back. A shorter window also makes the list faster.
- **External links open in a new tab**, in pages and in chat. Links that stay inside the
  wiki — page-id links, wikilinks, attachments, in-page anchors — stay in the tab, as do
  `mailto:` links.

### Changed
- **AI users are told that a thread may have moved on.** Every message in the transcript
  now carries how long ago it was written (`Alice (3 days ago): …`), and the prompt says
  that earlier messages may be about unrelated topics, that the most recent one is the
  request, and that a long gap is strong evidence the subject has changed. This is for
  the common case of forgetting `/newTopic` before asking something unrelated.
- **The Space switcher lost its per-row rename pencil.** Renaming lives in Space settings
  → General, where the rest of a space's settings are.
- **Recent and Saved show the correct type icon**, and the name without its extension, for
  data pages and saved searches.

### Fixed
- **Renaming a page no longer breaks its header.** The page title showed the full path
  and lost its type icon until the next navigation.
- **Renaming or copying a `.json` or `.search` page no longer loses its extension.**
  Renaming wrote the typed name back with no extension at all, and copying produced a
  `.md` file holding JSON — in both cases silently changing what the page *is*.
- **A backspace can undo a mention completion.** Typing `@A` where only one person
  matches completes to `@Alice `, and backspacing over it used to put the name straight
  back on every keystroke, so it could not be deleted at all.
- **A page chat appears in the sidebar as soon as it is created.** It was absent until
  the file tree's own refresh came round — up to five minutes with the realtime hub
  running — and until then, opening the thread as a page gave it no page id.
- **A search run from a chat page no longer keeps that page's buttons.** The results view
  left the chat settings gear, the knowledge-graph button, share, search-and-replace and
  version history on screen, still wired to the page you had left.

## [2026.9.11] — 2026-09-25

A security upgrade of the realtime hub, AI users that can remember what they learn, and
several things that were enforced but never said out loud.

### Security
- **The bundled Mercure hub is 1.0.2**, which upstream released as a security fix after
  an audit found ten vulnerabilities, four of them high — including one hub in a
  multi-hub Caddy process receiving another's private updates, a subscriber able to crash
  the hub or make it retain gigabytes, and a publisher able to forge subscription events
  with a path-relative topic. Everyone running the Docker image should update, since the
  hub ships inside it.
  - The wiki now speaks the **Mercure 1.0 protocol**, which replaced the bespoke
    `mercure` JWT claim with an OAuth 2.0 access token (`typ: at+jwt`, `iss`, `aud`,
    `exp`, `authorization_details`) and URI Template selectors with WHATWG URL Patterns.
    A 0.x hub answers `401` to every publish, so `tools/install-mercure.sh` refuses one
    outright, warns for any 1.0.x below 1.0.2, and refuses 1.0.1 by name — it was tagged
    but never built.
  - **Bare-metal installs must re-run `sudo ./tools/install-mercure.sh 1.0.2`.** The
    three new constants it writes (`MERCURE_ISSUER`, `MERCURE_RESOURCE_ID`,
    `MERCURE_COOKIE_NAME`) default to the same values the installer uses, so an untouched
    `config.php` keeps working. Docker installs need nothing.
  - Space isolation on the push channel was re-verified end to end against a real 1.0.2
    hub: a Space-restricted ticket receives its own Spaces, root-level content and its own
    user topics, and is refused everything else.

### Added
- **AI memory.** An AI user can keep what it learns, as ordinary Markdown pages in a
  `memory/` folder inside the space — one fact per page, listed back to it on every run,
  and readable, correctable and deletable by anyone who can read the space. Switched on
  per space (Space settings → AI) and per AI user (Admin → AI Users → Learning, with a
  wiki-wide default). Memories never leave the space they were learned in, are kept out
  of ordinary search, the graph and mention notifications, and every write is audited.
  Replaces a five-step convention that routed the wiki back through its own MCP server.
- **Admin → Monitoring → Wiki Info.** Every version this install is actually running:
  the wiki, PHP, SQLite, the search engine, the Mercure hub, every Composer package, the
  PHP extensions each feature needs — and, from the browser, the CDN libraries with the
  pin each was asked for beside what it resolved to. Three of those float, so their
  version cannot be read from the source tree at all.
- **Tab indents in the Markdown editor**, Shift+Tab outdents, and a multi-line selection
  moves as a block. Esc then Tab moves the focus, so the editor is not a keyboard trap.
  A tab is four columns wide rather than the CSS default of eight.
- **A page chat can be swapped between its two presentations** — a panel beside its page,
  or the thread open as a page — with a button in each view. The button is absent for a
  thread that belongs to no page, which is also how you can tell the two apart.
- **Space settings is grouped into tabs** (General, Content, AI, Advanced), and the
  dialog is 200px shorter now that no pane has to hold every setting.

### Fixed
- **Renaming a page takes its chat thread with it.** Nothing records that `Notes.chat`
  belongs to `Notes.md` — the pairing is the filename — so renaming the page silently
  orphaned the conversation under the old name. The thread now moves with the page,
  keeping its id, its search entry and any queued job addressing it, in the same commit;
  a name collision refuses the whole rename rather than half-applying it. Covers both the
  UI and the `wiki_rename_page` tool.
- **Read-only spaces now say what they have always enforced.** Metadata editing and AI
  memory were already refused in a frozen space; the Content and AI tabs said nothing
  about it, so their settings read as though they still applied.
- The space settings sections lost their spacing when the dialog gained tabs.

### Changed
- `marked` now resolves to 18.x and `mermaid` to 11.17 — both verified to treat a leading
  tab as one level of list nesting, identically, for the new Tab behaviour.


## [2026.9.10] — 2026-09-23

Two ways the editor could appear to eat what you typed. Both were reported as "typing
`##` deletes a character", and they turned out to be unrelated — one a keyboard modifier
the shortcut handler read too loosely, the other the font.

### Fixed
- **Typing `##` no longer looks like it swallowed a character.** The editor, the inline
  editor, the sidebar search box and the tag box are set in a coding font, and a coding
  font ligates `##` into one joined glyph — which reads as a single hash with a gap in
  front of it. Nothing was ever changed in the text; the font was substituting a glyph,
  which is why it appeared in the search box as well and why copying the value out showed
  it was correct all along. Ligatures are now off in the four fields you type Markdown
  into, where `##`, `->` and `!=` are syntax rather than decoration.
  - It bites hardest where the webfont does *not* load — an offline install, a blocked
    `fonts.googleapis.com`, a privacy extension — because the stack then falls back to
    the reader's own default monospace, which is often Fira Code or Cascadia Code. Both
    ligate `##`; JetBrains Mono, which the wiki asks for, does not.
- **AltGr is no longer treated as Alt in the editor.** The editor's shortcuts are `Alt`
  plus a letter or digit, and the handler tested `e.altKey` alone. On Windows and Linux
  **AltGr arrives as Ctrl+Alt**, so on any layout that needs AltGr to type a character —
  and there are many — that character was swallowed and a heading or snippet inserted
  instead, for every key the editor claims (`1`–`3`, `b`, `i`, `k`, `l`, `c`, `n`, `t`,
  `s`, `f`, `a`). macOS had the mirror image: `Cmd+Alt+I`, which opens the browser's dev
  tools, was answered with a pair of italic markers and cancelled. The shortcuts
  themselves are unchanged on bare `Alt`.
  - `tests/editor_hotkeys_ui.test.sh` is the new guard. It has to drive a real browser:
    the whole behaviour is which keystrokes a document-level listener claims, and the
    evidence is a `defaultPrevented` flag that nothing black-box can see. Every denial is
    paired with a positive control, or a handler that had stopped firing altogether would
    pass the lot.

## [2026.9.9] — 2026-09-23

Three things the editor and the reader were missing: pasting a screenshot straight into a
page, copying a code block without selecting it, and a tab menu that can be opened when
nothing has overflowed. Plus the Metadata panel finally saying *why* it is read-only.

### Added
- **Paste an image into the Markdown editor.** Ctrl+V a screenshot — or any bitmap on the
  clipboard — while editing, and it is uploaded as an attachment of that page and linked
  at the caret. It becomes an ordinary attachment: same `.uploads` directory, same
  attachments list, same `getfile.php` URL, so nothing else in the product has to learn
  about it. A clipboard carrying no image is still pasted by the browser exactly as
  before, and a paste into a chat composer or a dialog is left alone.
  - The clipboard carries no filename, so every screenshot arrives as `image.png`.
    `upload_attachment` therefore takes `no_overwrite=1` and counts instead —
    `image.png`, `image2.png`, `image3.png` — and returns the name it actually wrote,
    which is what the link is built from. Without that, the second paste into a page
    silently replaced the first. The flag is opt-in, so the attach button and
    Insert → Image still replace a file on purpose.
  - The image is uploaded at the moment it is pasted, so cancelling the edit afterwards
    leaves it in the attachments list to delete.
- **A copy button on every fenced code block.** It appears in the block's top-right corner
  on hover, and unconditionally on a touch screen, which has none. It copies the source
  the author typed rather than the renderer's HTML-escaped version, and falls back to
  `execCommand` where `navigator.clipboard` does not exist — a wiki on plain HTTP on a LAN
  hostname is an ordinary install here, and copying is the one thing that must not be the
  feature broken on it. Mermaid blocks are skipped: that block becomes a diagram moments
  later.

### Changed
- **The tab overflow menu opens whenever more than one tab is open**, not only when
  something is hidden — it is also where *Close all but current* lives, which is most
  wanted exactly when nothing has overflowed. The count beside the `⌄` is what is hidden
  *from you*, so it is blank at zero rather than reading `⌄ 0`, and the hidden tabs scroll
  while the action beneath them stays in place.
- **The Metadata panel says why it is read-only, and where that is changed.** It stated a
  fact with no cause, so the only available reading was "this wiki cannot do it" when it
  is one per-Space setting. The explanation appears only where that setting is the single
  thing in the way — not to a reader, not in a frozen Space, not on a wiki with no Spaces,
  where it would point at a switch that would not help — and is worded for who is reading:
  Space settings is an admin-only dialog, so an editor is told who to ask. The intro
  dropped "the wiki does not write this block", which directly above a sentence offering
  to turn writing on read as a contradiction.

## [2026.9.8] — 2026-09-17

Page metadata as YAML front matter: read and preserved always, editable or maintained by
the wiki per Space. Plus the realtime half of the same story — a page edited outside the
wiki now tells the browser about itself.

### Added
- **A page's own `---` front matter block is read, preserved and shown.** A Markdown file
  may open with a block of YAML, as Obsidian, Hugo and Jekyll write it, and that metadata
  is what travels when the file is copied elsewhere or read by a tool that never talks to
  the API. The wiki keeps it out of everything that renders or indexes a page body, shows
  it on request (**Metadata** in the page's `…` menu, and an icon beside that menu when a
  page has one), and puts it back byte-for-byte when the page is saved. It does not author
  the block: `index.json` remains the wiki's own metadata.
  - The invariant is `block . body === the original bytes`. There is deliberately no
    serialiser, so the wiki cannot reformat somebody's YAML, reorder their keys or churn
    git.
  - A page whose body opens with a thematic break, or whose first line is a Setext heading,
    is still content — detection requires the enclosed text to look like YAML mappings, not
    merely to sit between two `---` lines.
- **Editing it, per Space** (`Page metadata` in the Space settings dialog): add, change and
  remove fields, including multi-value ones. Lists are written back in whichever style the
  file already used — block or flow, at its own indentation — because rewriting a block
  list as `[a, b]` is a reformat rather than an edit. A nested mapping is shown but not
  editable: there is no honest one-line editor for one. Off by default.
- **Maintaining dates and authors, per Space** (`Stamp dates and authors`): `created`,
  `createdBy`, `updated` and `updatedBy`, camelCase and full ISO-8601, added to the block
  as the page is saved and creating the block on a page that has none. `updated`/`updatedBy`
  are always rewritten; `created`/`createdBy` are filled only when the file claims neither,
  as a pair — an imported note's own `created` is real information, and attaching this
  wiki's author to that date would invent a combination that never existed. A save that
  changes nothing writes nothing, so the block cannot churn git on its own. Off by default.
  - `index.json` stays the source of truth, so a value typed by hand into one of those four
    is overwritten on the next save. The settings page says so, and the panel shows them
    read-only above the file's own fields.
- **Whether an LLM sees the block is a setting** (Admin → Content → Page Metadata), off by
  default. A front matter block can be written as instructions addressed to a model, which
  is useful when it is meant that way and prompt injection when it is not.
- A new Space is asked about both metadata settings in the same dialog as its name.

### Fixed
- **A page edited outside the wiki now reloads in the browser.** Reported from an install
  where the Mercure monitor's "Send test event" worked: the hub was fine, but the reconcile
  that notices external changes announced only the *tree*, so the file tree refreshed while
  the open page — which subscribes per path — was never told and sat stale. It now
  announces each changed file too, capped per reconcile so a `git pull` cannot turn into
  hundreds of publishes.
  - The open-page watcher's interval while push is live drops from five minutes to one.
    That poll is not only a safety net against a stalled stream: nothing on the server
    watches the filesystem, so with an otherwise idle browser it is the main thing that
    *triggers* external-change detection at all.
- **The Mercure monitor's "browser path to the hub" check could never verify TLS.** It
  probed `https://127.0.0.1`, and a public certificate is issued for the hostname — no CA
  will issue one for a loopback address — so the check failed on a subject-name mismatch
  ("no alternative certificate subject name matches target ipv4 address") and then blamed
  CA trust, which was the wrong diagnosis. It now keeps the real hostname, so the
  certificate matches, and pins that name's resolution to loopback with `CURLOPT_RESOLVE`,
  which is what made probing locally desirable in the first place: the published port the
  Host header carries is not listening inside a container. The target-building moved into
  `wiki_realtime_probe_targets()` so it has a test of its own, and the "could not verify"
  message now lists an address the certificate does not cover among its causes.

### Changed
- The editor toolbar's **Metadata** menu is now **Auto text**. Its items insert
  `{filename}`, `{lastUpdated}`, a table of contents and a hidden comment — none of which
  is metadata, and the word now means front matter everywhere else in the product.

## [2026.9.7] — 2026-09-14

Two realtime bugs that hid behind a healthy-looking monitor, and a reasoning model that
stopped one turn short of an answer. Both were reported from a production install where
every status check was green.

### Fixed
- **Realtime never pushed for any page or chat whose name contains a space.** A Mercure
  topic is a URI and a selector is a URI template, so `wiki/Main/page/Q3 report.md` is not
  a valid topic: the hub accepts the publish with 200 and then matches it against no
  subscriber's selectors, delivering it to nobody. Nothing reported an error — publishing
  is fire-and-forget, the stream stayed open and all three monitor checks passed — so the
  symptom was simply that the open page did not reload while the file tree did (the tree
  topic has no space in it). Topics and the subscribe selectors are now percent-encoded per
  segment, and the browser's encoding is asserted byte-identical to PHP's, because dispatch
  is string equality on the topic.
- **A reasoning model that stops after its analysis turn no longer fails the run.** At a
  high Reasoning effort a model can return `finish_reason: stop` with `content: null` and
  its text in `reasoning_content` — nothing about that looks like an error, and it is one
  turn short of an answer rather than a failure. The loop now asks once for the final
  answer, and if the model still will not produce one, hands over what it did produce
  (labelled) instead of losing the run. Previously it reported "The model returned
  reasoning but no answer" and advised lowering the effort setting.
- The inline chat path had no handling for this at all — the same model answering a chat
  mention showed "No response was generated."

## [2026.9.6] — 2026-09-11

A patch for v2026.9.5, entirely from building the image and running it: the container's own
defaults, the realtime monitor in a container, and log noise on PHP 8.5.

### Fixed
- **The Mercure monitor's end-to-end test never passed, even with the hub working.** It
  waited for a nonce in the event payload, but `modules/realtime` delivers a *hint* and
  nothing else — `fire()` calls handlers with no arguments, because an event says "topic X
  changed, re-read it" and never carries content. Every event that arrived was discarded.
  It also published before subscribing, and Mercure has no replay. The arrival is now the
  signal, and the subscription is registered first.
- **Every realtime publish logged a PHP deprecation** on the image's PHP 8.5:
  `curl_close()` has had no effect since 8.0 and is deprecated since 8.5, so a wiki with
  realtime on filled `php-error.log` at the rate of its own writes. Removed throughout
  (11 call sites), not only in the publish path.
- **The Docker image still defaulted the agent-job runner to 15 minutes.** `ENV
  AGENT_JOB_RUNNER_INTERVAL_MINUTES=15` in the Dockerfile is the image default and takes
  precedence over the entrypoint's shell fallback, so the generated crontab stayed
  `*/15` however the app was configured. Found by building the image and reading the
  crontab it wrote. `docker-compose.yml` set it explicitly too, and the entrypoint's
  fallbacks for a malformed value still said 15. `AGENT_JOB_RUNNER_SLOTS` is now declared
  alongside it, so `docker inspect` documents both.
- **The Mercure monitor reported "Nothing answered at the public URL" on every container.**
  It built the URL to probe from the `Host` header, which carries the *published* port —
  not listening inside the container behind a port mapping. It now asks over loopback on
  the port the web server is actually bound to (`SERVER_PORT`) when the public URL is a
  path, falling back to the Host-header form, and reports the URL it used.

## [2026.9.5] — 2026-09-11

Realtime push arrives, with a monitor for it. AI users gain a reasoning-effort setting
separate from how their answers are delivered, the job runner ticks every two minutes
instead of fifteen, and an AI whose name is a prefix of another's stops answering in its
place.

### Added
- **Realtime push over a Mercure hub** (`ENABLE_REALTIME`, off by default). An event is an
  invalidation hint, never a payload: the read still goes through api.php and its guards,
  so the hub never becomes a second content-serving path needing its own copy of Space
  filtering. Six pollers are demoted rather than suspended, so switching the feature off —
  or a stream going zombie behind a proxy — costs latency and never correctness. The
  subscribe JWT carries the Space allowlist, so isolation is enforced by the hub,
  declaratively. `tools/install-mercure.sh` does the bare-metal install; the Docker image
  ships and starts the hub.
- **Admin → Monitoring → Mercure.** Publishing is fire-and-forget by design, so a broken
  hub is silent and every view quietly falls back to its timer. The tab asks three
  questions separately, because they fail independently: can this server publish, does the
  browser's path to the hub resolve, and is this page actually receiving. Plus an
  end-to-end test that publishes a nonce to your own diagnostic topic and waits for this
  page to receive it — the only check covering PHP, the hub, nginx and the browser at once.
- **`ai_config.reasoning_effort`** (off/low/medium/high) — how hard a model thinks, on all
  three run paths. It used to be neither configurable nor separable: `/aiJob` and "always
  run in the background" each hardcoded maximum effort, which made the setting named for
  *where* work runs silently the most expensive mode in the product.
- **`AGENT_JOB_RUNNER_SLOTS`** (default 2) — how many runner processes may work the one-off
  queue at once. With one lock the queue was strictly serial, so a slow job delayed
  everything behind it however often cron fired.
- **Insert → Mermaid Diagram**, a submenu of nine starters (class, flowchart, gantt,
  kanban, mind map, pie, quadrant, sequence, xychart) carrying the examples from the
  mermaid documentation rather than invented syntax. **Insert → Callouts** groups the five
  callout entries the same way. Both open on hover.
- **A background AI's placeholder reports what the run is doing** — the step, the API call,
  the tool being executed — because that path shows no modal and the placeholder is the
  only thing on screen.
- **Shared instructions on an MCP server**, so guidance about a server is written once
  instead of copied onto every AI user that enables it. An AI user's own note appends to it.
- **`/jobs`, `/debug` and the AI tool set reach `.json` data pages.** `wiki_read_page`
  always could; nothing said so, and `wiki_search_pages` excluded them, so charting figures
  out of a stored dataset was unreachable in practice.

### Changed
- **The agent-job runner ticks every 2 minutes** (was 15), in `config.php.txt`, the Docker
  image, and the documented crontab. Two things had to change with it: the runner keeps its
  heartbeat fresh *during* a run, or a job longer than six minutes made a busy runner look
  dead and queued jobs behind it were destroyed; and slots stop one slow job blocking the
  queue.
- **"Always run in the background" is now "Answer as a queued job (never inline)"** and
  means only that. `/aiJob` is the same switch at message scope, and now carries the same
  context the background path always did: the attached page and the recent thread.
- Insert → "Diagram" is now "Draw.io Diagram", which is what it inserts.
- The mermaid types named in the AI system prompt now match what the pinned renderer
  supports, so a model can be asked for an xychart and know it exists.

### Fixed
- **`#Name` matched an AI user whose name was a prefix of the one addressed.** The boundary
  was `\b`, which sees one between "0" and "-", so `#gpt120-think` also matched an AI named
  `gpt120` — and the first match in `users.json` order won. The wrong AI answered, inline,
  ignoring the intended one's queued-job setting. One resolver now decides this for every
  server-side site, longest name first. The same boundary fixed My Mentions, where
  `@Alice-Smith` counted as a mention of `Alice`.
- **A drag-and-dropped page was audited without saying which page.** `upload_page` chooses
  its own final name — a collision makes it `name (1).md` — so nothing in the request could
  be recorded, and the entry carried no object and therefore no page id.
- **A queued job's placeholder in a Page Chat showed "Working…" and then falsely reported a
  timeout** while its job sat legitimately in the queue; that renderer had no job-backed
  branch at all.
- **A run that produced no answer blamed the wrong thing.** OpenAI chat-completions never
  checked `finish_reason: length`, so a truncated reply reported "No response was
  generated."; a phantom tool call broke out silently; and a run that did its work but
  wrote no closing sentence was reported as a flat failure. Each now names itself, and a
  reasoning model whose text lands in a field the reply is not read from says so.
- **A queued job read across `/newTopic`** while an inline reply did not — the same AI in
  the same thread seeing a different conversation depending only on how it was invoked.
- **AI-written pages were missing from search** until someone reindexed: the write tools
  updated the page index and git but never the FTS row.
- A tag/recency search excluded `.json` pages while a text search on an FTS install
  returned them, so a stored dataset was findable on one install and invisible on the next.

### Security
- Realtime publishes carry `private=on` without exception. Mercure only consults a
  subscriber's token for private updates, so omitting it hands every subscriber every
  Space's change stream — confirmed against a real hub, and asserted by the test suite.
- The `/debug` transcript and the Mercure monitor never disclose a credential: the hub key
  is reported as set or unset, and a model's dropped field is reported by name and size
  rather than quoted.

## [2026.9.4] — 2026-09-08

The wiki gets a test suite. Alongside it: chat threads can be told how long to keep their
messages, an AI user's system prompt can be started from a curated gallery, and a person's
login address and their notification address stop being the same field.

### Added
- **A black-box test suite** (`tests/`, run with `tests/run.sh`). It builds a throwaway wiki
  from the working tree — uncommitted changes included — with its own port, its own content
  directory and a generated `config.php`, then drives it over HTTP and tears it down. No
  framework and no new dependencies, because a wiki you can install by copying a directory
  should be testable the same way. CI runs it on PHP 8.3, 8.4 and 8.5: 8.3 is what the image
  shipped, 8.5 is where development happens, so a fix verified locally can no longer be
  broken in the published image without anyone noticing.
  - `security_spaces.test.sh` is the regression suite for the v2026.9.3 Space-isolation fix.
    It was validated by re-introducing the vulnerability in a copy and confirming that 13
    attack assertions go red while all 15 legitimate-access assertions stay green — a
    security test that passes against fixed code proves nothing on its own.
- **Chat auto-purge.** "Edit Topic" becomes **Chat Settings**, and a thread can now keep only
  its newest 100/200/300 messages, or only the last 1/3/6 months. An administrator sets a
  wiki-wide default in **Admin → Content → Chat Retention**, and a thread either follows it
  ("Use the wiki default", the option an unconfigured thread starts on) or overrides it —
  including overriding it with *off*, so raising a house policy can never quietly start
  trimming a thread somebody deliberately exempted.
  - The dialog previews exactly what a policy would remove before anything is saved, and
    enabling one applies it immediately rather than at the next message.
  - Pinned messages and the placeholders a queued background job writes its answer into are
    never purged, and a pinned message does not consume the count budget. A message whose
    timestamp cannot be read is kept: age cannot be established, and deleting on a guess is
    the wrong way to be wrong.
  - Trimming happens when a thread is written to, not on a timer — so a thread nobody posts
    to is never trimmed, which the dialog says plainly.
  - Bulk deletions are recorded in the audit log, covering the manual `/purge` too.
    Individual messages stay out of it, as before.
- **A system prompt gallery.** Admin → AI Users → **Choose from Gallery** offers a curated
  list of role prompts (Product Owner, Developer, QA, Scrum Master, …) to start from.
  Choosing one **copies its text** into the prompt box — a snapshot you then edit, never a
  live link, so an upstream change cannot alter how your AI user behaves without you
  touching it.
  - This is the only place the wiki contacts the vendor, so: the **server** fetches it, never
    the browser, so no reader's IP is disclosed and it works when the browser sits on an
    isolated network; it is fetched **only when the dialog is opened**, never on page load;
    a copy **ships with the wiki**, so an air-gapped install still has a gallery; and setting
    `SYSTEM_PROMPT_GALLERY_URL` to `''` makes **no outbound request at all**, which the test
    suite asserts by counting requests.
  - `tools/build_system_prompts.php` builds the published JSON from ordinary Markdown pages,
    so the gallery is authored and reviewed like any other content.
- **AI users have an android avatar** in chat threads and in Page Chat, instead of the first
  letter of their name.

### Changed
- **The Docker image is now built on `php:8.5-fpm-alpine`** (was 8.3). About 263 MB, up from
  226 MB.
- **A user's login address and their notification address are two fields.** `email` is the
  identity — what an OIDC provider asserts, and what an OTP login code is matched on.
  `notifyEmail` is a preference: where that person would rather be written to. Mail addressed
  to a *person* (daily digest, agent-job notifications, share-a-page) uses the preference and
  falls back to the identity; mail addressed to an *address* (an OTP login code, an
  access-request alert) does not.
  - A one-shot migration copies `email` → `notifyEmail` for OIDC records, whose identity
    field is about to be overwritten by the provider claim, and writes
    `users.json.pre-split.bak` once before its first change.
  - OTP login addresses are now **unique** across accounts. A duplicate made the lookup
    return whichever record came first, so one person could land in another's account with
    that account's role and Spaces.

### Fixed
- **Saving a notification preference no longer overwrites the login identity.** The two
  shared one field, so setting a preferred address in *My Preferences* erased which provider
  account an OIDC record belonged to — and on an OTP account, a preference could overwrite a
  credential. Existing OIDC records repair themselves on the next login, from the provider's
  own claim; nothing has to be edited by hand.

## [2026.9.3] — 2026-09-06

**Security release.** A reader restricted to one Space could read another Space's content.
Everyone should upgrade. Alongside it, the collapsed sidebar's folder view becomes a place
you can actually work — search, upload, create, and act on the folder — and a background
job now tells you when it has finished.

### Security
- **Space isolation is enforced on the resolved path, not on the `?space=` parameter.** The
  allowlist was checked when a request named a Space, and the check was skipped when it did
  not — but the parameter is optional, so a *path* of `Other/secret.md` reached another
  Space without ever naming it. Four entry points were affected: the attachment gateway
  (`getfile.php`, which never consulted the allowlist at all — reported by a user), the REST
  API, the `.list` export, and the tool set shared by AI users, MCP and the job runner,
  where it allowed writes as well as reads. Each now resolves the path first and asks which
  Space it lands in. Content that sits outside any Space, on a wiki predating the feature,
  stays readable as before.
- **`getfile.php` no longer serves `?space=.git`**, which exposed the content repository's
  internals, including remote URLs with credentials in them. The REST API has always refused
  dot-prefixed Space names; the gateway did not.
- **Containment checks compare against the directory, not its name as a prefix.** A base of
  `…/Alpha` also matched `…/Alpha2`, a different Space one level up.

### Added
- **A working toolbar in the collapsed folder view** — a search box, an Upload button for
  Markdown pages, `New …` with the same options as the sidebar, and the folder's own `…`
  actions (Rename, Move, Delete). The folder's name is in the breadcrumb, so the title row
  that repeated it is gone.
- **Markdown files can be dropped straight onto the folder listing**, not just onto the file
  tree. They land in the folder being browsed.
- **A finished background job raises a notification** with its status and a link back to the
  thread it was started from. Queueing a job means going elsewhere, so the answer used to
  land in a thread nobody was looking at, possibly an hour later.
- **Sticky toasts** — notifications that stay until dismissed, stacked clear of the ordinary
  three-second ones, for things you are meant to act on rather than just notice.
- **`/aiJob` works in Page Chat.** It was in the team-chat composer only; in Page Chat the
  line was posted as an ordinary message, which then drew an inline reply instead of queueing
  a job.

### Changed
- **`/jobs` opens a log inside the list** with a Back button, instead of closing the list to
  borrow the dialog — reading a second log took three clicks and a re-open.
- **List export works again.** `export.php` resolved paths against a relative `pages/`, which
  is the content directory only on an install that keeps it inside the web root; everywhere
  else every export returned 404. It uses `PAGES_DIR` now, and the client sends the Space.
- Sidebar icons and the collapse toggle were drawn in a grey meant for light backgrounds,
  under the contrast floor for a control against the dark sidebar. Both now share one value.

### Fixed
- **Search results left the folder listing on screen underneath them.** The same omission
  affected opening a Files Library from a chat, data or saved-search page.
- Opening a page from the folder listing did not mark it in the sidebar, so expanding the
  sidebar showed the previous selection.

## [2026.9.2] — 2026-09-03

The collapsed sidebar stops being a dead end. A breadcrumb folder now opens a real folder
listing in the main area, and the 48px rail keeps the controls you actually need — space
switcher, the footer icons, log out. Page tabs gained an overflow menu instead of a
scrollbar.

### Added
- **Browsing folders with the sidebar collapsed.** Clicking a folder in the breadcrumb used
  to point the sidebar's browse pane at it, which does nothing when that pane is off-screen.
  Collapsed, it now lists the folder in the main area: directories first, then pages, each
  sorted case-insensitively. It reuses the Files Library pane, so the same three view modes
  (simple, detailed, icons) and the same saved preference apply. `Root` is a crumb like any
  other there — it lists the space root rather than opening the start page, or nothing in
  the root would be reachable.
- **The sidebar toggle swaps between the two presentations** of a selected folder: the
  tree's empty viewer while the tree is on screen, the listing while it isn't.
- **The collapsed sidebar keeps its footer icons**, stacked and bottom-aligned in the rail —
  they are the only way into Preferences, My Mentions, the graph and Admin. The **space
  switcher** is the first of them, with its dropdown opening beside the rail, and **log out**
  is the last, with room below it.
- **An overflow menu for page tabs.** As many tabs as fit are shown at their natural width
  and the rest move into a `⌄ N` dropdown at the end of the row. The active tab is always on
  the strip, whatever its position — only the display moves, so dragging still means what it
  did.
- **`list` returns each page's `updated` stamp**, read off the index entry already in memory
  rather than stat-ing every file. It is what the folder listing's Modified column shows.

### Changed
- **Sidebar icons are legible.** They used `--accent-gray`, a mid grey meant for light
  surfaces, which lands at 2.9:1 against the dark sidebar — under the 3:1 floor for a UI
  control. The collapse/expand toggle was dimmer still, at `opacity: 0.6` over a third
  colour. Both now use one token at 8.1:1.
- **The README's Docker section points at Docker Hub** instead of carrying a `docker run`
  line pinned to a stale tag and an incomplete build-it-yourself recipe.

### Fixed
- **The favourites star no longer appears on My Mentions, My Comments or search results.**
  It carried over from whatever page was last open, still lit for that page, and clicking it
  did nothing.
- **Opening a files library from a chat, `.json` or search page left that page on screen**
  underneath it. The listing pane now hides every other content container, not just two of
  them; selecting a folder in the tree re-shows the viewer for the same reason.
- **Opening a page from the folder listing marks it in the sidebar**, even though the sidebar
  is off-screen at the time — it is what you see the instant you expand it.

## [2026.9.1] — 2026-09-02

Everything an AI user does here now leaves a record you can read. An optional audit log says
who changed which page; `/debug` writes the whole conversation with the model to a page;
`/jobs` shows you your own background work and the log when it fails. Alongside that, AI
users can rename pages and be told to always run in the background, and Markdown files can
be dropped straight onto the file tree.

### Added
- **Audit log**, off by default, turned on in Admin → Audit Log. JSON Lines in
  `LOG_DIR/audit/`, one file per day, with CIM Change field names so Splunk indexes it with
  `INDEXED_EXTRACTIONS=json` and no regex. One hook in the router covers every content
  action from a browser or a service token alike; denials are logged too, since "a reader
  tried to edit a frozen Space" is usually the line someone is looking for. AI writes are
  attributed to the AI user rather than to whoever's request they happened to run inside.
  Chat messages are out of scope — a busy thread is hundreds of entries a day and is already
  its own record. The viewer filters by user and date, and a row opens the full entry.
- **`/debug` writes the full LLM transcript** to `LLM debug.md` in a `debug/` folder beside
  the chat: every request and response, every tool call, every MCP round trip. Credentials
  are redacted at capture, not at render — the transcript becomes a page every editor can
  read.
- **`/jobs`** lists your own background jobs with their state and opens the log of any of
  them. Job failure used to be one line in a thread with an admin-only log behind it.
  Ownership is checked against the queue entry, so a job id is not a key to someone else's
  log.
- **A queued job nothing will ever start is now abandoned** with a visible message. It is
  the one failure the job runner cannot report, because it is not running to report it.
- **`wiki_rename_page`** — AI users can rename a page without breaking what points at it.
  The id is kept, attachments and the cached `.drawio.svg` follow, the FTS row moves, and
  wikilinks pointing at the old name are counted rather than rewritten unless asked.
- **"Always run in the background"** for an AI user: chat mentions are queued as one-off
  jobs instead of answered inline, for reasoning models that take longer than a chat
  request should. The job carries a transcript of the recent thread, and a page chat's page
  travels with it, so a background AI is not answering blind.
- **Drag and drop Markdown pages onto the file tree** or the browse pane. `.md` only, judged
  on the final name; nothing is ever overwritten, a collision becomes `name (1).md`.

### Changed
- **Type-ahead highlights the first match** as soon as the list appears, and takes it
  automatically once only one candidate is left. Enter and Tab already picked the first item;
  nothing showed you that.
- **A bare `/newTopic` straight after another one is ignored** — it resets a context that is
  already empty.
- **Code blocks wrap instead of scrolling.** One long line — a JSON string, a URL, a stack
  trace — used to give the whole block a page-wide horizontal scrollbar.
- **Opening the editor puts the caret at the first character** rather than the end of the
  page.

### Fixed
- **A long page name no longer pushes the header apart**, shoving the action icons off the
  right edge and giving the page a horizontal scrollbar. The title ellipsizes instead.
- **The header's two sides line up.** With a breadcrumb shown, the page title sat ~10px
  below the icons beside it.

## [2026.8.4] — 2026-08-31

Mentions grow up. `@Name` now addresses a person and `#Name` an AI user, My Mentions
notices things it used to miss, an unread badge tells you when someone named you, and AI
users can name you back. Along the way the three AI entry points stopped disagreeing about
what tools exist.

### Added
- **`@` for people, `#` for AI.** The two sigils were interchangeable — `[@#]Name` already
  triggered an AI and every composer inserted `#` for everyone — so a name in a thread told
  you nothing about who it would reach. Each type-ahead now offers one kind, which also
  retires the special case that stopped `/aiJob` offering humans for a slot only an AI can
  fill. Reading stays lenient: `@AiName` still triggers, since the REST API documented it,
  and `#Alice` still counts as a mention of Alice, since every chat and comment written
  before today used it.
- **My Mentions covers every space you can read, and chat threads.** It scanned `.md` files
  in the current space only, so a mention in a chat — where an agent job reports that it
  finished — was invisible, and switching space changed what you were told.
- **An unread badge on My Mentions**, counting what arrived since you last opened the panel
  (your last login the first time). It polls, because what produces a mention is often not a
  person typing, and toasts when the count rises, naming where it happened. A chat is judged
  per message, so a busy thread whose only mention of you is a year old is not new.
- **AI users can notify people** — `wiki_list_people` and `wiki_mention_users`. An AI could
  always type `@Alice`, but nothing told it who exists, so it could not spell the name; and a
  model does not reach for a capability it has not been told about. Both prompts now explain
  the sigils and the tools, and **"me" resolves**: a chat prompt states that messages carry
  their author's name, and a job prompt names its requester. `/aiJob … mention me when done`
  previously had no referent at all.
- **The daily digest reports mentions**, from its own 24-hour window rather than the panel's
  marker, and will send on mentions alone.
- **Admin can see what the wiki tells an AI user** — the chat context, the job context and
  the tool list, assembled by the same functions the live requests call rather than a copy
  that drifts.

### Changed
- **Agent jobs run the shared tool set.** `run_agent_job()` carried its own three-tool copy,
  so a job could not search, tag, write JSON, read the graph or notify anyone, and its
  `wiki_list_pages` returned bare paths where chat and MCP returned objects. All three entry
  points now offer the same ten tools. Two consequences for existing scheduled jobs:
  `wiki_list_pages` returns objects, and an editor-role job can now tag pages, write `.json`
  and post mentions — so a broad prompt has more reach than it did.
- **`find_git_root()` and `git_auto_commit()` take an optional explicit space.** They read
  `$space_dir` from global scope, which is correct in a web request and wrong under cron,
  where it holds whichever scheduled job ran last and nothing at all during a one-off. A file
  written by a job could be committed into another space's repository. Web callers are
  unchanged; `ai_core`'s three byte-identical private copies are gone with 132 lines.
- **The AI user instructions box says who it is for.** It is a REST guide for an *external*
  agent holding that user's token, but sat among the fields for the internal LLM saying "copy
  into the system prompt of your AI agent" — which reads as a description of what the wiki
  sends. Retitled *API Agent Instructions*, with the built-in view beside it.
- Move and copy no longer offer a read-only Space as a destination.

### Fixed
- **Saving a page reported itself as an external change.** Within ten seconds of a save,
  "Page changed on disk — reloaded" appeared and the page reloaded under the author: the
  watcher baselines from the load and `savePage` never updated it, so it read the author's own
  write as somebody else's. Present since the watcher shipped in 2026.7.39. The save response
  now reports what it wrote — after the `.json` re-encode, and after a `clearstatcache()`,
  since PHP would otherwise hand back the mtime from before the write.
- **A mermaid syntax error no longer takes over the bottom of the page**, and the inline
  message no longer quotes the whole diagram back at you when the source is right below it.
- A rename now carries its Space's settings and its external-change stamp; the stamp used to
  be left behind on every rename.


## [2026.8.3] — 2026-08-29

Space-level administration. A Space could be created and renamed, but not frozen and not
dissolved — so an archived project stayed exactly as editable as a live one, and a Space made
by mistake stayed forever. Both now sit behind a gear beside the Space selector, administrators
only. Japanese joins the interface languages, and the English string literals still scattered
through the UI were routed through the translation layer.

### Added
- **Space settings** — a gear beside the Space selector, for administrators only, holding the
  three operations that shape a wiki rather than edit it: rename, read-only, and merge into
  another Space. The per-row rename pencil in the switcher stays where it was, so editors keep
  the rename they already had.
- **Read-only Spaces.** A frozen Space cannot be changed by anyone — administrators, AI Users,
  API Accounts and MCP clients included. A mode that exempted the people most likely to edit by
  reflex would not be a freeze; turning it off in the dialog is the way back. Chat threads stay
  readable with the message box hidden, and a move or copy *into* a frozen Space is refused as
  the write it is. Scheduled and one-off agent jobs targeting one are skipped rather than run
  and discarded. The flag lives in `WIKI_SYSTEM_DATA/spaces.json` — configuration, not content,
  so it is never committed to a Space's git repository and never travels with an rsync of
  `PAGES_DIR`.
- **Merge a Space into another, then delete it.** The dialog shows the real plan before anything
  moves: how many pages travel, how many are renamed, how many identical duplicates are dropped.
  Same-named folders merge and only colliding *files* become `name (1).ext` — renaming the
  folder instead would split related content across two trees because one file inside it
  clashed. A colliding file identical to its twin is dropped rather than duplicated, which
  matters more than it sounds: every Space is scaffolded with the same `templates/` and start
  page, and the first real merge dropped twelve of them. Attachments and a cached `.drawio.svg`
  follow their page through a rename. Page ids are carried across when free in the target index,
  along with tags and authorship, so `?pageid=` links, `{include:ID}` transclusions and
  wikilinks pointing into the merged Space keep working.
- **A Space that is its own git repository refuses to be merged away**, because deleting it
  would take its history with it — remove the repository first. A repository at `PAGES_DIR` is
  fine: both Spaces already share that history, and the merge lands as a single commit.
- **Japanese (日本語)** — the ninth interface language, selectable from the sidebar globe and My
  Preferences.

### Changed
- **The interface is translated wherever it was still English.** Labels, placeholders, titles,
  confirm prompts and error fallbacks moved to `t()` across the admin panel, the login and auth
  pages, the editor toolbar and its insert menu, the list views and their modals, chat, the JSON
  viewer, the file-tree panes and the advanced-search builder. All nine locales are at key
  parity, so the fallback to English is a safety net rather than the plan.
- **A Space rename now carries the Space with it** — its settings entry and its
  external-change stamp, the latter of which was previously left behind on every rename.
- **Move and copy no longer offer a read-only Space as a destination**, rather than letting the
  write be refused after the fact.

### Fixed
- **A mermaid syntax error no longer takes over the bottom of the page.** Mermaid rendered its
  own "Syntax error in text" graphic into a container it appends to `<body>` and left it there,
  so a page with one bad diagram grew a detached bomb SVG and a leaked `<style>` block far from
  the block that caused it. The inline message beside the source — which is fixable in place —
  is unchanged.
- **A mermaid error no longer quotes the diagram back at you.** The message carried either the
  whole block after "…for text:" or a snippet with a caret ruler, both sitting directly above
  the same source in the page. The diagnosis is kept; the echo is not.


## [2026.8.2] — 2026-08-21

Obsidian compatibility. A vault could already be dropped into `PAGES_DIR` and be indexed, but
its pages rendered wrong; the syntax below is now understood, so moving notes in — or back out
— no longer means rewriting them. Nothing changes on disk: all of it is resolved while the page
renders, so a page keeps the exact text Obsidian wrote.

### Added
- **Callouts.** A blockquote beginning `> [!note] Title` renders as a coloured admonition box —
  14 types across 6 tones, all of Obsidian's aliases (`caution`, `tldr`, `check`, …) and
  GitHub's uppercase forms. `-` after the type starts it collapsed, `+` makes it foldable but
  open, and the unsaved-work dot and the fold chevron share the same click target. The syntax is
  identical in Obsidian, GitHub and GitLab, so a page carrying one displays correctly in all
  three. Five entries in the editor's **Insert** menu, and a plain blockquote or an unknown type
  is left exactly as it was rather than rendering a broken box.
- **Wikilinks and embeds** — `[[Page]]`, `[[Page|alias]]`, `[[Page#Heading]]`, `[[#Heading]]`,
  `![[Page]]`, `![[Page#Heading]]` and `![[image.png|300]]`. Names resolve by exact relative
  path, then by unique filename, then by shortest path, ignoring case and an optional extension;
  a name that matches nothing renders as a marked *unresolved* link instead of a dead one.
  Resolution uses the file tree the sidebar has already loaded, so a whole page of links costs
  no extra requests.
- **Embeds are framed like Obsidian's** — the embedded page's name as a clickable heading, with
  a rule down the left margin showing how far the transcluded content reaches. A hand-written
  `{include:ID}` deliberately keeps no chrome: that tag exists to quote a fragment as though it
  were part of the host page.
- **`![[Page#Heading]]` embeds one section**, from that heading to the next of the same or a
  higher level, reusing the existing transclusion machinery and its circular-reference guard.
- **Backlinks and the knowledge graph see wikilinks.** Both previously scanned page bodies for
  `pageid=`, so an imported vault would have rendered its links correctly and still shown no
  backlinks and nothing in the graph. A wikilink names its target instead of carrying its id, so
  the server resolves them the same way the renderer does.
- **A rename offers to update the wikilinks that named the page** — counted first, so the
  question says how many links in how many pages, and applied only if you agree. Aliases,
  headings and embed markers are preserved, a path-shaped target stays a path, and a link shown
  as an example inside a code fence is never touched. This is the one place wikilink source text
  is modified.

### Changed
- **Wikilinks are within-space only, and read-only.** `[[Space:Page]]` would look like Obsidian
  compatibility while being a dialect Obsidian shows as broken, which throws away the
  portability that is the whole point; cross-space links keep the `?pageid=ID&space=Name` form,
  which reaches another Space and survives a rename. For the same reason the editor keeps
  inserting that form: a wikilink is rendered faithfully but never propagated.
- **Page tabs: the "+" tab is gone** and long labels are abbreviated to 20 characters, keeping
  the end — the filename — and marking the cut with a leading ellipsis. The full relative path
  is on the tab's tooltip. Removing the button also retired the blank-tab handling it was the
  only entry point for, so the module is smaller than it was before the feature existed.
- **AI users are told about callouts and wikilinks** as well as the diagram, transclusion and
  placeholder syntax, and are told to keep all of it verbatim when editing a page that uses it —
  otherwise an AI asked to tidy a page has no reason to treat a mermaid block or a `[[link]]` as
  meaningful. The built-in instructions grew by about 70 tokens per request after trimming;
  `/debug` and the agent-job run logs price them under *Wiki instructions*.
- **The transcluded content of a page now renders its own wikilinks**, resolving image embeds
  against the *included* page's attachments rather than the page being viewed.

### Fixed
- **Insert put block constructs on the wrong line.** With the caret at the end of a line,
  `Insert → Callout` produced `Some text> [!note] Note`, which renders as literal text; the same
  applied to the mermaid skeletons, the `{toc}` tag, and — beyond the Insert menu — the code
  fence (`Alt+C`), table (`Alt+T`) and link-reference (`Alt+K`) shortcuts. Block insertions now
  add only the newlines that are actually missing, on both sides, so nothing is stacked up when
  the caret is already on an empty line and nothing is indented at the top of an empty page. The
  caret still lands inside the new block, ready to type.
- **The Blockquote button now prefixes every selected line**, like the list buttons beside it,
  instead of inserting a single `> ` wherever the caret happened to be.
- **A page link with a heading anchor could fail to switch Space.** `?pageid=5&space=Docs#intro`
  was parsed as a whole query string, so the Space came out as `Docs#intro` and did not match.


## [2026.8.1] — 2026-08-19

> **Version numbering:** the middle number is the month and the last resets with it, as it did
> from `2026.6.3` to `2026.7.1`. That rollover was missed on 1 August, so `2026.7.35`–`2026.7.45`
> were released during August under a July number. Those tags are left as published; numbering
> resumes tracking the month here.

### Added
- **Page tabs.** Open pages sit in a strip above the page header: click to switch, `×` or
  middle-click to close, drag to reorder, `+` for an empty tab, and right-click for close
  others / close to the right / close all. A plain click from the file tree reuses one italic
  *preview* tab so browsing does not leave fifteen tabs behind; editing it, double-clicking it,
  or opening with Ctrl/Cmd+click makes it permanent. Switching tabs never asks about unsaved
  work — the edit is held and put back, with the caret where you left it — and closing a tab is
  the only action that prompts. Tabs are per Space and kept in memory, so leaving a Space and
  returning restores that workspace; the open list is saved so a browser reload reopens where
  you were rather than the start page. Renaming or moving a page follows its tab, deleting one
  closes it. `Alt`+`1`–`9` jumps, `Ctrl`+`Alt`+`←`/`→` steps. Hidden in the mobile layout.

  *Inspired by the tabs in [Kai-Syuan Tseng's plugin bundle](https://github.com/kaisyuan-tseng/astucia-wiki-plugins),
  which is where the behaviour was worked out. Written independently rather than adopted: that
  version caches each tab's rendered DOM, which needs hand-maintained lists of every container,
  button and state field plus a bespoke rebuild path per content type. A tab here holds only
  identity plus a small resume record and re-renders through the normal page load, so new
  content types need no per-type handling and nothing has to be kept in step by hand.*

- **AI users are told which Markdown extensions this wiki has.** The built-in instructions now
  state that a ` ```mermaid ` block renders as a diagram, that `{include:ID}` embeds another
  page, that `{toc}` builds a table of contents, and that `{filename}` / `{lastUpdated}` are
  substituted on render — for chat replies, agent jobs and API accounts alike. Previously an AI
  asked for a sequence diagram produced ASCII art, because nothing told it the feature existed;
  worse, an AI asked to tidy a page containing a mermaid block or a transclusion had no reason
  to think either was meaningful and could remove it. The instructions now say to preserve them
  verbatim. Adds about 108 tokens to the built-in prompt, visible in `/debug` and in agent-job
  run logs under *Wiki instructions*.

### Fixed
- **Navigation no longer flickers.** Every page load hid the outgoing pane and revealed the
  incoming one *before* fetching the content, and that wait is a point at which the browser
  paints — so each navigation drew twice: an empty pane (Markdown → list, Markdown → data
  page), or the pane's previously rendered content (list → Markdown briefly showed the last
  Markdown page you had open), before the real page arrived. The content is now read first and
  the swap happens once. For the same reason `{include:ID}` transclusions are resolved before
  the swap, and a page that cannot be read leaves the current one on screen with a toast
  instead of half-switching to a page that is not there. This affected every way of opening a
  page, not only tabs; tabs made it obvious by making switching a single click.


## [2026.7.45] — 2026-08-18

### Added
- **The published image now runs on ARM as well as Intel** — `madsrotwitt/astucia-wiki` is a multi-architecture manifest for `linux/amd64` and `linux/arm64`, so `docker run` works unchanged on an Apple Silicon Mac, a Raspberry Pi or an ARM cloud instance instead of failing with "no matching manifest". Docker selects the right variant automatically; the tags are unchanged.

### Fixed
- **`.dockerignore` was shipped inside the image** — harmless (a list of filenames, no secrets) but it is build tooling that has no business in a runtime image. It, the `Dockerfile` and `docker-compose.yml` are now excluded from the build context outright rather than deleted afterwards. `docker/` stays in the context because the Dockerfile reads the container config template from it, and is still removed from the image after the copy.


## [2026.7.44] — 2026-08-18

### Added
- **The project's licence is now declared where tools and people look for it** — a `LICENSE` file with the verbatim GNU GPL v3 text, the copyright notice (`Copyright (C) 2026 Mads Rotwitt`) with the FSF's recommended wording in the README, a `license` field in `composer.json`, and a short notice at the top of all 94 source files: the copyright line plus a pointer to the full text, which is what the GPL's own "How to Apply These Terms" appendix asks for. Previously the licence was stated only on the website, so the repository showed none and a distributed copy carried no statement at all.
- **`docker/build.sh` — one command that builds and tags the image correctly.** It reads the version from `VERSION` and the revision from git, so a built image cannot claim to be something it is not, and it fails if a tag it was asked to create does not exist afterwards.
- **Multi-architecture images** — `PLATFORMS=linux/amd64,linux/arm64 IMAGE_NAME=you/astucia-wiki ./docker/build.sh` builds for Intel and ARM and pushes a manifest list, since a multi-platform image cannot exist in the local image store. The prerequisites (a container-driver buildx builder, QEMU registered for the non-native architecture) are checked before the build starts, with the one-time commands printed, rather than failing after several minutes of emulated compilation.

### Changed
- **Deployments pin an immutable image tag instead of `:latest`.** Each build now produces three tags with deliberately different mutability: `:sha-<commit>` never changes meaning and is the one to deploy; `:<version>` moves if a release is rebuilt; `:latest` moves on every build and exists for discovery. This was not theoretical — during development a single version tag came to name four different images, and a container started from `:latest` reported that tag while it had since moved to a different image, so nothing on the container said what was actually running. `build.sh` records the tag it produced and `create_container.sh` and `docker-compose.yml` deploy that, so a container names the exact build it runs. A build from a working tree with uncommitted changes gets no immutable tag at all, because those edits have no identity to name.


## [2026.7.43] — 2026-08-18

### Added
- **Image metadata for the Docker image** — the standard OCI labels (title, description, project URL, source repository, documentation, licence, version, revision), so a published or distributed image identifies itself and links back to where it came from. Version and revision are build arguments: `docker build --build-arg VERSION=$(cat VERSION) --build-arg REVISION=$(git rev-parse --short HEAD) .`. Left unset they read `dev` and `unknown` rather than a hardcoded number that would silently go stale; `/var/www/html/VERSION` inside the image remains authoritative either way. `DOCKER.md` documents the build and upgrade commands with the arguments included.


## [2026.7.42] — 2026-08-18

### Added
- **Docker support** — a `Dockerfile` and `docker-compose.yml` run the wiki as one container: nginx, PHP-FPM and cron under supervisord, on `php:8.3-fpm-alpine`, about 226 MB. PHP-FPM specifically, because AI replies call `fastcgi_finish_request()` to answer the browser and keep working in the background. Every piece of state — pages, users, the search index, logs — lives under a single `/data` mount, so a backup is an archive of one directory and replacing the container risks nothing. The build installs Composer dependencies in a separate stage and fails if a required PHP extension is missing, so a broken image is caught at build time rather than at runtime.
- **Configuration entirely from the environment** — the container writes its own `config.php` on first start from environment variables, or leaves a mounted `config.php` alone. `docker/wiki.env.example` documents all 36 settings for use with `--env-file` or Compose's `env_file:`. Every constant the application reads without a `defined()` guard is always declared, so a missing value cannot produce a half-rendered page. The container also adopts the ownership of a bind-mounted content directory, so editing pages from the host with your own tools keeps working instead of the directory being taken over by the image's web user; sets the timezone for the system, PHP *and* cron from one `TZ` variable, since a mismatch would fire scheduled jobs at the wrong hour; and generates the crontab from `AGENT_JOB_RUNNER_INTERVAL_MINUTES`, the same value the application reads for the "your job starts in about N minutes" estimate, so the two cannot disagree.
- **`DOCKER.md`** — configuring and managing the container: settings, data layout, backup and restore, day-to-day commands, cron management, upgrades, troubleshooting, and next steps covering nginx with Let's Encrypt, authentication, git history for content, hardening, monitoring and splitting the container. `docker/create_container.sh` is a ready-to-edit run script.
- **A fresh install starts in a Space** — a wiki with no Spaces now creates one called `Main` and selects it, instead of leaving the interface pointed at the content root. This matters because once any Space exists the root is no longer selectable, so a page written there would be unreachable. The check runs before the start-page check, so the start page is created inside the new Space. A wiki whose pages already sit at the root is deliberately left alone rather than having them hidden behind a directory the interface cannot open.


## [2026.7.41] — 2026-08-17

### Added
- **Diagrams written as text in Markdown pages** — a fenced ```` ```mermaid ```` block renders as a diagram when the page is read, and stays plain text in the editor: sequence diagrams, flowcharts, state charts, ER diagrams and gantt charts. Deliberately implemented as part of Markdown rather than as a separate content type, so a diagram lives in the page it documents — it is covered by that page's version history, its labels are searchable through the normal index, and editing it is just editing the page. A page containing only a diagram can be embedded anywhere with `{include:ID}`, which is how one diagram is reused in several places. Draw.io files remain the better choice for anything drawn by hand.
- **Starter blocks in the editor's Insert menu** — *Sequence Diagram* and *Flowchart* insert a skeleton that already renders, so the result is visible immediately and can be edited down instead of written from memory. With text selected, the selected lines become the body of the block.
- **Diagrams in exported static sites** — the export renders Markdown server-side, which leaves the block untouched, so exported pages now carry their own renderer and show the same diagrams as the live wiki.

### Changed
- **A diagram with a syntax error shows the error and keeps its source visible** rather than dropping the block, so the mistake can be found and fixed in place. The renderer itself (~1 MB) is loaded from CDN only when a page actually contains a diagram, so pages without one are unaffected, and it runs with strict sanitisation because page content is user-authored.


## [2026.7.40] — 2026-08-16

### Fixed
- **The daily digest reported pages as changed that had not been touched in months** — the digest reads the `updated` timestamp from the page index rather than the file itself, and the external-change reconcile added in 2026.7.37 was stamping that field with the current time instead of the file's own modification time. Any index entry that predated timestamping (no `updated` field at all) therefore compared as "modified" the first time its Space was reconciled, and a page last edited in June was recorded as having changed today. Both the reconcile and `?action=indexfiles` now take the timestamp from the file, so a page's recorded `created` and `updated` reflect when it actually changed. This also makes the check self-stabilising: with `updated` equal to the file's mtime, the same page cannot be re-detected as modified on the next pass. Timestamps already written incorrectly are left as they are — they fall outside the digest's 24-hour window and no longer affect it.


## [2026.7.39] — 2026-08-16

### Added
- **The page you are viewing reloads itself when its file changes on disk** — following on from external change detection in 2026.7.37, which kept the index and the file tree current but left the open page showing stale content. A Markdown page, list or data page now re-renders in place within about ten seconds of being changed underneath by a `git pull`, an `rsync`, a script, another person or an AI, with a brief notice. The reload is in-place rather than a full navigation, so scroll position, the table of contents and the open panels are preserved. `.chat` threads already poll themselves; `.drawio` and `.search` pages are deliberately left alone, since re-initialising the draw.io embed mid-view is disruptive and a saved search's results are computed rather than read from the file.
- **A warning instead of a reload while you are editing** — unsaved work is never touched. If the file changes while the editor is open (or a list or data page has unsaved changes), the page is left exactly as it is and a notice explains that the version on disk has changed and that saving will overwrite it. Until now nothing detected this at all: saving performs no concurrent-change check, so an external edit could be discarded silently. The reload happens as soon as the edit is saved or cancelled. Localized across all eight languages.

### Changed
- **`get` and `file_mtime` also report file size** — `filemtime` has one-second resolution, so a write landing in the same second as a page load cannot be distinguished by timestamp alone, which is exactly what happens when an AI finishes writing a page as it is being opened. Both actions now return the byte size as well, and the viewer baselines its change detection against the response that rendered the page rather than a separate stat call, which would otherwise race with a write arriving immediately after the load and hide that change indefinitely. Existing callers that read only `mtime` are unaffected.


## [2026.7.38] — 2026-08-13

### Fixed
- **"AI is working" no longer spins forever when `/debug` is on** — with context debugging enabled, an AI reply left the progress dialog running indefinitely and the reply text never appeared, even though the debug report was posted to the thread. The chat poll fetches only messages with ids newer than the last one it holds, but a reply is delivered by rewriting its own pending placeholder in place — same id — so only a full refetch can see it. That refetch is triggered by the file's mtime, and because the reply and the debug report are written together in one operation, the poll saw the report's new id, took the incremental append path, advanced its mtime marker and returned: the placeholder stayed pending with no later write left to correct it, and the dialog closes only once nothing is pending. While a placeholder is outstanding the poll now always takes the full refetch, in both team chat and page chat. Introduced in 2026.7.37.


## [2026.7.37] — 2026-08-13

### Added
- **Content changed outside the wiki is picked up automatically** — pages added, removed or edited directly on disk (an `rsync`, a `git pull` on the content repository, a script, a desktop editor over a network share) are now reconciled with the page index, the knowledge-graph cache and the SQLite search index without anyone pressing reindex, and the file tree refreshes on its own. There is no cron entry and no filesystem watcher to install: the check runs as part of ordinary requests, is skipped unless `INDEX_SYNC_INTERVAL_SECONDS` (default 30) has elapsed since the last look, and is serialised between simultaneous visitors so two of them can't corrupt the index between them. It also runs on the MCP endpoint, so an AI client reconciles before it reads instead of answering from a stale index. Existing pages keep their IDs, so `?pageid=` links and bookmarks survive; bulk drift (hundreds of files at once) is applied in a single index write.
- **Chats, saved searches and data pages get stable page IDs** — the index has only ever tracked `.md`, `.drawio` and `.list`, so a `.chat`, `.search` or `.json` page created outside the wiki never received an ID and could not be linked by `?pageid=`. All six content types are now indexed, by both the automatic reconcile and `?action=indexfiles`, from one shared definition so the two can never disagree about what counts as content.
- **Copy a chat message** — a Copy button in the message hover toolbar puts the full message text on the clipboard in one click, alongside Reply and the save-to-page actions.
- **`/debug` — see what a chat reply actually costs** — toggling it per thread appends a compact report after each AI reply: estimated tokens for every block of the request (built-in wiki instructions, the attached page injected by page chat, the AI User's own system prompt, MCP guidance, tool schemas, chat history), the AI User's Max Tokens ceiling, and the token counts the provider actually reported for every call in the agentic loop. The per-call figures make the real cost driver visible — each pass re-sends the whole payload plus every tool result so far — and a reply that lands exactly on the Max Tokens ceiling is flagged as probably truncated. Debug reports are excluded from the AI's own context window and don't consume a "last N messages" slot; turning debug off removes them from the thread.
- **Agent-job run logs report their context and token usage** — the same accounting is written to every scheduled and one-off `/aiJob` run log, unconditionally (a run log is read precisely when something looks wrong), including on failed runs, where the breakdown next to a context-length error is the useful part. Extended-reasoning runs report the ceiling actually sent and note that it was raised above the configured value.

### Fixed
- **AI Users no longer save new pages in unpredictable places** — the system prompt named the Space but never the folder, so "write this up as a page" produced a plausible-looking guess such as `Notes/…`. Chat replies now state the current folder (derived from the chat's own location) and one-off `/aiJob` runs derive it from the thread they were queued in; scheduled jobs fall back to the Space root. The `wiki_write_page` and `wiki_write_json` tool descriptions carry the same instruction, since that is the text in front of the model at the moment it picks a path — the old example path was itself inviting the invented `Notes/` folder.
- **Deleting a Space's start page no longer recreates it** — `Main.md` was silently rewritten on the next load, so deleting it appeared to do nothing. A Space without a start page now shows an empty page with a short hint instead.
- **Action buttons in Settings could disappear** — leaving the AI Users, API Accounts, Agent Jobs or MCP Servers tab with a form open (by switching tabs or closing Settings, rather than Cancel or Save) left "+ New …" hidden, with only a full page reload bringing it back. The button's visibility now belongs to the list view itself, so every path back to the list restores it.
- **Agent-job run logs wrap instead of scrolling sideways** — the log viewer forced a horizontal scrollbar through prompts and model output; long unbroken tokens such as URLs and JSON tool arguments now break too.


## [2026.7.36] — 2026-08-12

### Added
- **One-off AI Agent Jobs from the chat prompt** — `/aiJob #AiUser your request` queues a single long-running, reasoning-heavy job instead of waiting for an inline chat reply. Submitting only confirms acceptance ("job accepted — {name} starts it in about N minutes"); the request and a queued placeholder appear in the thread immediately, and the answer replaces the placeholder as a normal chat message when the job finishes. Use it for work that is too slow or too involved for a chat turn — the AI User is asked to reason at length, so a job can take many minutes. The AI User is mandatory and explicit (no fall back to the current chat focus, so an expensive background job never runs on a guess), and the `#` autocomplete narrows to AI Users on an `/aiJob` line. Editors and admins only; three queued jobs per person. Executed by the existing `run_ai_agent_jobs.php` cron runner — no second crontab entry — at most three jobs per tick so a burst can't overrun the cron window, with per-job logs under `LOG_DIR/agent-jobs/_oneoff/` and failures emailed to `ADMIN_EMAIL`. If the runner hasn't checked in, the estimate is replaced by an honest "the job runner does not appear to be running" rather than a time that will never come. Localized across all eight languages.
- **Email me when my AI jobs finish** — an opt-in in My Preferences (shown when email is configured) that mails the result of a `/aiJob` request. The result is always posted back into the chat thread as well; if that thread was renamed or deleted while the job was queued, the email is sent regardless of the opt-in so a completed job is never silently lost.
- **One-off jobs in Admin → AI** — a read-only table of recent `/aiJob` jobs (queued time, requester, AI User, request, state, elapsed) with an in-panel log viewer, a badge for a result that could only be delivered by email, and a job-runner health line that says plainly when the runner has never checked in or has gone stale.
- **Per-model LLM request rules** — `llm_providers.json` gains a `model_rules` section describing, per model rather than per provider, which tuning parameters it accepts: sampling (`temperature`/`top_p`/`top_k`), how to ask for extended thinking (adaptive vs. a fixed token budget), and effort/reasoning-effort support. One provider endpoint can serve models that disagree about all of these, so the decision belongs to the model. Matching ignores gateway prefixes and version tags, so `claude-opus-5`, `anthropic/claude-opus-5`, `us.anthropic.claude-opus-5` and `claude-opus-5@20260101` all resolve to the same rules. Adjusting or adding a model is a JSON edit, no code change; an unlisted model still works because every request also retries once without a parameter the API rejects.

### Fixed
- **Newer Anthropic and OpenAI reasoning models no longer fail outright** — Claude Opus/Sonnet 4.7 and later reject `temperature`, `top_p` and `top_k` with a 400, and OpenAI's o-series/GPT-5 accept only the default temperature, but every request built by the wiki sent a temperature unconditionally, and the "retry without it" recovery was explicitly skipped for the Anthropic family. Any AI User pointed at a current Claude model therefore failed on every chat reply, agent job, and "Explain selection". All three payload builders now share one model-aware helper, and the retry applies to every provider family. The error matcher also learned the phrasings these APIs actually use ("Extra inputs are not permitted", "does not match any of the expected tags") which the old one missed.
- **Fresh installs from `config.php.txt` crashed on the Admin → Users pane** — the template never defined `AUTHENTICATION`, which `index.php` and `auth.php` read unconditionally, so a new install following the documented setup hit `Undefined constant "AUTHENTICATION"` and a half-rendered page. The template now carries it with all four values documented (`off` / `oidc` / `otp` / `both`, defaulting to `off` to preserve the previous open-access behaviour) and derives the legacy `AUTHENTICATION_ENABLED` shim from it, so the two can no longer disagree.
- **Chat "Load older messages" failure showed a raw translation key** — `chat.load-older-failed` was referenced but never defined in any locale, so a failed load displayed the key itself instead of a message. Added in all eight languages.

### Changed
- **README documents agent jobs and their crontab requirement** — both scheduled and one-off jobs, the cron entry they depend on (without it, scheduled jobs never fire and one-off jobs are accepted but never start), and the fact that `AGENT_JOB_RUNNER_INTERVAL_MINUTES` must match the cron interval because the "starts in about N minutes" estimate is derived from it. The Authentication section now describes the four `AUTHENTICATION` modes instead of the derived shim, and the language list covers all eight interface languages.

## [2026.7.35] — 2026-08-03

### Fixed
- **MCP tool calls to stateful (Streamable HTTP) servers now work** — invoking a tool on an MCP server that requires a session (e.g. a Brave Search server) failed with `Bad Request: Server not initialized — code -32000`, even though listing its tools worked. The outbound MCP client was stateless: it never sent `initialize`, never captured the `Mcp-Session-Id` response header, and never carried it on the actual call. The client now performs the full Streamable HTTP handshake (initialize → capture session → `notifications/initialized` → the real call with the session header) for both tool listing and tool calls, and the admin "Test Connection" path uses the same logic. Stateless servers are unaffected — they return no session id, so no session header is added and the call proceeds as before; a server that doesn't support `initialize` falls back to a direct call. Fixes chat `#mention` tool calls, the MCP Tool Explorer, and advanced-search MCP sources.

## [2026.7.34] — 2026-07-30

### Added
- **Two new interface languages: Simplified Chinese (简体中文) and Hindi (हिन्दी)** — selectable from the sidebar language dropdown and My Preferences. Each covers the same ~440 UI strings as the other translated languages, with the remaining admin/help strings falling back to English, matching existing locale behaviour.

## [2026.7.33] — 2026-07-29

### Fixed
- **AI chat focus no longer silently stops working** — reopening a chat where an AI User was pre-selected (the "Chatting with {name}" focus chip is shown) could silently post plain messages that never reached the AI, so nothing happened. The chip is drawn from persisted focus state, while the send path re-resolved the name against the live user list and dropped the routing on a miss with no feedback. Two fixes: the user list is no longer cached as empty after a transient load failure (which had permanently broken AI-user lookups until an admin action refreshed it), and an unresolvable focus now surfaces a toast instead of quietly posting an un-routed message. Applies to both team chat and page chat.

## [2026.7.32] — 2026-07-26

### Added
- **AI User system prompt from a Markdown page** — an AI User's system prompt can optionally be sourced from an existing Markdown page instead of the inline textarea, so Editors (not just admins) can view and edit the AI's instructions as an ordinary, Git-versioned wiki page. Chosen via a Space → Folder → page picker lightbox (move/copy style); falls back to the inline text when unset, missing, or empty. Applies to agent jobs and team/page chat. Localized across all six languages.
- **Sidebar toggle hotkey** — press **`s`** to show/hide the sidebar while reading any page (suppressed in the Markdown editor and when typing in a field). The shortcut is shown in the toggle button's tooltip.

### Fixed
- **Chat hover-action toolbar no longer overlaps the first line of the message** — raised it 10px so it clears the text.

## [2026.7.31] — 2026-07-25

### Added
- **View Agent Job run logs in the admin panel** — the job edit form now has a "Run logs" section: a dropdown of recent runs (timestamp + size) and a log viewer, so per-run output is readable in the browser instead of only on disk. Backed by a new `admin_get_agent_job_logs` action that lists/reads files under `LOG_DIR/agent-jobs/<job>/` (path-constrained to the job's own directory; large logs tailed to the last 200 KB).

## [2026.7.30] — 2026-07-24

### Changed
- **Agent Job "Run now" runs detached instead of blocking the browser** — the run used to execute synchronously inside the admin request, so any job longer than the reverse proxy's timeout (typically 60s) returned a 504 in the UI and held the session lock. It now answers immediately, runs server-side (`fastcgi_finish_request` + `ignore_user_abort` + no time limit, session lock released), and the admin panel polls a new `admin_agent_job_status` endpoint for the result. The job survives closing the admin panel and no longer blocks editing or chatting; the poll caps at 15 minutes and a crash still records an error status.

### Added
- **Copy button for AI User service tokens** — a "Copy" button next to "Regenerate" copies the service token to the clipboard. Localized across all six languages.

## [2026.7.29] — 2026-07-22

### Added
- **Text-selection actions on read-mode Markdown pages** — selecting text in a rendered page now shows a floating toolbar with six actions: **Quote in chat** (insert the selection as a Markdown blockquote into the page chat, creating the chat if needed), **Ask AI** (prefill the composer with the quote + an AI @mention, ready for your question), **Copy**, **Search wiki** (run a full-text search for the selection), **New page** (create a page titled from the selection), and **Explain** (an ephemeral AI tooltip that explains/defines the selection in 2–4 sentences). Backed by a new synchronous `ai_explain` endpoint. Localized across all six languages.

### Fixed
- **Text-emitted tool calls no longer leak into chat** — when a model (e.g. Qwen via vLLM) returns a tool call as plain text instead of the structured `tool_calls` field, the agentic loop now detects a tool-call-shaped JSON (bare, ` ```json `-fenced, or Hermes `<tool_call>`-wrapped) whose name matches an advertised tool, executes it, and continues — instead of posting the raw JSON as the reply. Guarded so normal replies are never intercepted.
- **Chat message hover no longer shifts the layout** — the per-message action buttons (reply, save, pin, react) moved out of the in-flow reaction bar into a floated overlay toolbar, so revealing them on hover adds no jump and no reserved space.

### Changed
- **The admin panel closes only via its "×" button** — a stray click on the backdrop no longer dismisses it, protecting unsaved edits in its forms.

## [2026.7.28] — 2026-07-17

### Added
- **"New Topic" checkbox in the chat composer** — a checkbox stacked above the emoji button (in both team chat and the page-chat panel) that starts a new topic for the next message, so you don't have to remember to type `/newTopic`. It's consumed (unchecked) on send, and `Alt+C` toggles it while the chat input is focused. Localized across all six languages.
- **Raw AI error diagnostics** — a new `AI_DEBUG_RAW_ERRORS` config flag (default off) that appends the HTTP status and a truncated raw response body to technical errors from the model endpoint, making it possible to see what a reverse proxy actually returned (e.g. an nginx 502/504/413 HTML page) instead of an opaque "unreadable response".

### Changed
- **Starting a new topic keeps the current AI focus** — `/newTopic` (and the new checkbox) still reset the AI's message context, but no longer drop you out of the focused conversation, so plain follow-up messages keep going to the same AI user.
- **AI model requests now advertise gzip/deflate** (`CURLOPT_ENCODING`) and always surface the HTTP status in connection errors, matching the MCP client and improving diagnosability of self-hosted endpoints behind a proxy.

## [2026.7.27] — 2026-07-17

### Fixed
- **AI users no longer fail with "Stopped after too many tool calls without producing a response"** — when a model kept calling tools right up to the agentic-loop cap without ever writing a final reply, the request errored out. The final iteration now forbids tools (`tool_choice: none`) across all provider families, so the model is forced to produce a text answer instead of erroring. The per-request iteration caps were also raised (agent jobs 10→12, team/page chat 8→10) to give complex tasks more room.

## [2026.7.26] — 2026-07-17

### Added
- **Custom request headers for AI Users and MCP Servers** — both admin forms now have an "Extra request headers" editor (an editable list of name/value pairs) sent on every outbound request, on top of the provider/server auth. This covers gateways in front of a self-hosted model or MCP server, e.g. a Cloudflare Access tunnel needing `CF-Access-Client-Id` and `CF-Access-Client-Secret`. Headers are merged into every request site (agent jobs, team/page chat, saved searches, and the Test Connection buttons) across all provider families; CR/LF are stripped on save to prevent header injection.

## [2026.7.25] — 2026-07-15

### Changed
- **`/aiUsers` overview is now a table** — the chat command lists each AI user alongside the model it uses and the MCP servers enabled for it, instead of a plain comma-separated list of names. Backed by a new `get_ai_users_overview` action that returns non-secret config only (no endpoints, API keys, or tokens); the dialog is widened to fit the table.

## [2026.7.24] — 2026-07-14

### Fixed
- **System sidecars hidden from the file tree and search** — the `.json` content type added in 2026.7.23 had surfaced the space-root `index.json` (page index) and `graph.json` (knowledge-graph cache) sidecars in the file tree and full-text search. Both are now excluded at the space root, scoped so a real user file named `index.json` inside a subfolder is still shown and searchable.

## [2026.7.23] — 2026-07-14

### Added
- **JSON data pages (`.json`)** — a new content type for raw structured data (statistics, reports, query results) that doesn't fit the schema-based `.list` type. Rendered with an editable tree/table/text viewer (vanilla-jsoneditor); Save is role-gated (readers get a read-only view), with a full-screen toggle and a read-only fallback if the editor can't load. New `wiki_write_json` AI tool (validates JSON, editor-role gated); `.json` files are validated and pretty-printed on save, git-committed, full-text indexed, and shown in the file tree with their own icon. Toolbar strings localized across all six languages.

### Fixed
- **Non-text AI/MCP content no longer silently dropped** — image/binary/resource blocks returned by an LLM or MCP tool were discarded without a trace. All provider parsers (Anthropic, OpenAI Responses, OpenAI Chat) and the MCP client now append a visible note listing omitted blocks, and OpenAI chat replies with array content no longer risk a `trim()`-on-array error.

## [2026.7.22] — 2026-07-12

### Fixed
- **HTML entities mangled in AI chat replies** — the #mention highlighter matched digits inside numeric HTML entities (e.g. `&#39;`), so apostrophes rendered as a broken, highlighted `#39;`. The highlighter now skips entities via an alternation, leaving them intact (in both team chat and page chat).

## [2026.7.21] — 2026-07-12

### Added
- **OpenAI Responses API provider** — a new `openai-responses` provider (Admin → AI → Provider) that speaks the Responses shape (flat tools, instructions + input, `max_output_tokens`), working across chat/page-chat replies, agent jobs, and Test Connection.
- **Config-driven LLM provider registry** — `llm_providers.json` maps a provider id to its response family (openai-chat / openai-responses / anthropic), label, and default endpoint; adding a provider that speaks a known family is now a JSON edit. The Admin provider dropdown and endpoint auto-fill are built from the registry.

### Fixed
- **Reasoning-model requests (o-series / gpt-5)** — send `max_completion_tokens` for api.openai.com (else `max_tokens`) with a swap-and-retry, and drop an unsupported custom temperature and retry, across all call paths.

## [2026.7.20] — 2026-07-12

### Changed
- **Clearer MCP connection errors** — outbound MCP calls now surface the server's real error (message/detail, code, data/meta) instead of a generic "JSON-RPC error", and advertise gzip/deflate. A plain REST API misconfigured as an MCP URL now reports its actual validation message.
- **Neutral MCP auth-header example** — replaced the misleading "X-Subscription-Token for Brave" example in the Admin MCP form with a neutral `X-API-Key` one.

## [2026.7.19] — 2026-07-12

### Added
- **Custom outbound MCP auth header** — external MCP servers can use a custom header + scheme instead of the hardcoded `Authorization: Bearer <token>`; Admin → AI → MCP Servers gains Auth header / Auth scheme fields. Existing configs need no migration.
- **`/aiUsers` chat command** — lists the AI users you can #mention (team chat and page chat).

### Fixed
- **API accounts excluded from #mention autocomplete** — headless inbound tokens (`is_system`) no longer appear in chat, page chat, or comment mentions.

## [2026.7.18] — 2026-07-11

### Changed
- **Docs** — daily-digest setup now shows installing the cron entry as the web-server user (`sudo -u www-data crontab -e`), and notes the crontab lives in the cron spool.

## [2026.7.17] — 2026-07-11

### Added
- **Daily updates digest email** — opt-in per user: once a day, email a summary of pages created or updated in the last 24 hours across the spaces they can access (own edits excluded, capped at the 20 most-recent, grouped by space). Driven by a `run_daily_digest.php` CLI/cron runner; toggle in My Preferences (shown when email is configured).

## [2026.7.16] — 2026-07-11

### Added
- **Knowledge-graph zoom controls** — a −/Reset/+ button group in the graph toolbar; Reset re-fits with the clamped fit used on open.

## [2026.7.15] — 2026-07-11

### Fixed
- **Knowledge-graph initial zoom** — sparse graphs (notably the per-page focus view) no longer blow nodes up to fill the viewport; initial zoom is clamped to a readable level while manual zoom still works.

## [2026.7.14] — 2026-07-11

### Added
- **Knowledge graph view** — an interactive per-Space graph layering three relationship types: explicit `?pageid=` links (reference), folder hierarchy (containment), and shared tags (affinity). Whole-space map and per-page focus view via a scope toggle, with edge-type filters, colour-by-folder and size-by-degree (cytoscape, lazy-loaded from CDN). Backed by `graph.php`/`WikiGraph` with an mtime-cached outbound-link map.
- **`wiki_related_pages` AI tool** — lets AI/MCP clients traverse page relationships and ground answers in wiki structure.

### Changed
- **Language selector moved to My Preferences** — with a sidebar fallback for anonymous / no-auth visitors who have no preferences page.

## [2026.7.13] — 2026-07-10

### Fixed
- **ES module cache-busting** — edited JS modules could be served stale because only `script.js`/`styles.css` carried a `?v=<mtime>` query. An import map in `<head>` now maps every `modules/*.js` to a `?v=<mtime>` URL, covering both static and dynamic imports without changing any import statements.

## [2026.7.12] — 2026-07-10

### Fixed
- **Mobile editing keeps the header and toolbar fixed** — when editing a Markdown page on mobile, the page header and formatting toolbar now stay in place and only the textarea contents scroll (bounded the editor's flex height chain and pinned the header).

## [2026.7.11] — 2026-07-10

### Added
- **Simple Markdown editing on mobile** — Markdown pages can now be edited on a phone. A compact toolbar (H1/H2/H3, bold, italic, bulleted &amp; numbered lists, and delete-current-line) sits above the editor, reusing the classic textarea and the standard save flow. Mobile editing always uses the classic editor (the inline block editor stays desktop-only), and the line-number gutter is dropped for space.

## [2026.7.10] — 2026-07-10

### Changed
- **Mobile header is a single aligned row** — on a phone the page icon, title, and favorite button now line up vertically with the menu button; the folder breadcrumb is hidden on mobile (navigation is available from the drawer).

## [2026.7.9] — 2026-07-10

### Changed
- **Mobile drawer stays open when tapping a folder** — the navigation drawer now closes only when an actual page is opened; folders (and the folder-browse "up" row) keep it open so you can browse. Also fixed the folder-browse pane not closing the drawer on page selection.
- **More desktop-only chrome hidden in mobile view** — the Classic/Inline editor-mode toggle, Version History button, the `ID: <pageid>` badge, the page attachments + labels row, and the Administration and MCP Tool Explorer buttons are now hidden on mobile.

## [2026.7.8] — 2026-07-10

### Added
- **General Chat in the mobile view** — opening a `.chat` page on mobile now gives a fully usable chat: the topic control is available and per-message actions (reply, reaction, pin, save-as-page, append-to-page) are always shown instead of hidden behind hover, so they're reachable on touch.

### Changed
- **Mobile dialogs fit the screen** — lightboxes (save/append a message, copy, share, help, search results, etc.) are now near-full-width and content-height with internal scrolling on phones; full-screen dialogs go edge-to-edge.

## [2026.7.7] — 2026-07-10

### Added
- **Mobile view (view-focused)** — a responsive layout for phones: the sidebar becomes an off-canvas drawer opened from a header menu button, content goes full-width with larger type and horizontally-scrollable tables/code, and authoring controls (edit, new item, copy/move, chat, etc.) are hidden. A display-mode toggle in the sidebar footer cycles **Automatic → Desktop → Mobile** and is remembered, so a phone user can force the full desktop UI and a desktop user can preview mobile. Detection is viewport-based (no user-agent sniffing).
- **Chat focus mode** — after you `@mention` an AI User (or click its avatar/name), the chat "focuses" on it: a chip above the input shows who you're talking to and every following message is routed to that AI without re-mentioning. Exit with the chip's ✕, Esc on an empty input, `/newTopic`, or by mentioning someone else. Per-chat and remembered across reloads. Works in both General Chat and Page Chat.
- **Save a chat message as a page** — each chat message gains two actions: **Save as markdown page** (create a new page, choosing Space, folder, and filename) and **Append to markdown page** (pick an existing page from a tree and append the message to it). Both work across spaces and keep the page index, search index, and git history in sync.

### Fixed
- **Page scroll now resets to the top when switching pages** — scrolling down a long page and opening another no longer leaves you partway down the new one (Markdown, list, and saved-search views).
- **Space switcher — clicks near a row's top/bottom edge were ignored** — the whole space row is now clickable, not just the label text.

## [2026.7.6] — 2026-07-05

### Added
- **Open remote pages from a saved search** — clicking a result from a wiki-native MCP source now fetches that page and shows it in a lightbox with rendered Markdown and a **Save local copy** button (which writes it to a folder you choose in this wiki). Previously only this-wiki results were clickable.

### Changed
- **All wiki searches now ignore the `templates/` folder** — page templates no longer appear in the search pane, AI User / Page Chat searches, MCP `wiki_search_pages` results, or saved searches.

## [2026.7.5] — 2026-07-05

### Changed
- **Saved searches (`.search`) no longer run automatically on open** — opening a saved search restores its query and source but waits for you to run it (Search button or Enter), instead of firing the query every time the page is viewed.
- **Saved searches remember their last result** — running a search now stores the result and a timestamp in the `.search` file. Reopening the page shows that result under a **"Last run: ‹date/time›"** label (local page links still clickable); running again replaces the stored result.

## [2026.7.4] — 2026-07-05

### Added
- **MCP Tool Explorer — richer result view** — each invocation result now carries a toolbar: a metadata line (latency · size · line count), a **Raw ⇄ JSON** toggle (shown only when the payload parses as JSON, defaulting to formatted), and **Copy** / **Download** actions. A **Clear** button empties the results pane, and a tool-filter box appears once a server exposes more than 10 tools.
- **MCP Tool Explorer — save result as a page** — save any result as a Markdown page, choosing the destination folder (from the space's folder tree) and page name. The page is written with a metadata header (server, tool, arguments, timestamp) followed by the payload in a fenced block.
- **MCP Tool Explorer — re-run and recall** — past invocations are clickable to restore their server, tool, and arguments for tweaking; the last-used server and tool are remembered across opens; Enter in an argument field invokes and Esc closes the explorer.
- **Configurable search tool per MCP server** — saved searches (`.search`) against a generic (non-Astucia-Wiki) MCP source now resolve the tool to call using a hybrid strategy: the server's optionally-configured **Search tool** / **Query argument** (set in Admin → AI → MCP Servers) win, otherwise a name heuristic picks an exact `search` tool, then any tool named like `search`/`find`/`query`/`lookup`/`retrieve`, and routes the text to the configured argument, else `query`, else the tool's first parameter. Still fully deterministic — no LLM.

### Fixed
- The MCP server admin form had no "This server is an Astucia Wiki" toggle, so saving/editing a server silently reset its `wiki_native` flag to false — making `tag:`/`updated:` filters and native page results in saved searches unreachable. The toggle is now present and persisted.

## [2026.7.3] — 2026-07-05

### Added
- **Saved searches (`.search` content type)** — a new content file that stores a query and runs it deterministically (no LLM). Create one from the New menu; opening it auto-runs the saved query in a chat-like results view, and running persists the query back to the file. Supports a compact token language: free text for full-text search plus `tag:<name>` (repeatable, exact-match, quote for spaces), `updated:<N>d` for recency, and `src:<slug>` to route the search at a registered MCP source instead of this wiki.
- **`wiki_search_pages` tool** — full-text search across all Markdown pages in the current Space, available to chat/Page Chat AI Users and MCP clients alike (uses SQLite FTS5 when configured, with a plain-text fallback)
- **Date filtering in `wiki_search_pages`** — an `updated_within_days` parameter (with `query` now optional) lets AI Users answer prose like "pages updated in the last 7 days"; filtering uses the authoritative `index.json` timestamps, so it works with or without SQLite
- **Tag filtering in `wiki_search_pages`** — a `tags` parameter (all must match, exact) lets AI Users and MCP clients narrow searches to specific tags, combinable with `query` and `updated_within_days`.
- **MCP Tool Explorer** — an admin/editor lightbox (sidebar toolbar) to browse and invoke tools on any registered MCP server directly. Pick a server and tool, fill in typed argument fields derived from the tool's input schema, and invoke it (deterministic `tools/list` + `tools/call`, no LLM) — useful for testing and exploring an MCP server's capabilities.
- **MCP tool attribution** — the `MCP tools used: …` footer and the live AI status modal now prefix external MCP tool calls with their server name (e.g. `Microsoft Learn:search_docs`) instead of just the bare tool name, in chat, Page Chat, and Agent Jobs alike
- **Explicit MCP source invocation (`src:`)** — type `src:` in a chat or Page Chat message for a type-ahead of registered MCP servers (e.g. `src:astucia_projects`). When the addressed AI User has that server enabled, its reply is restricted to *only* that server's tools — no built-ins, no other MCP servers — as a deterministic alternative to the free-text per-server instructions. Also honored in Agent Job prompts.
- **Per-Space ACL for AI Users and API Accounts** — service tokens (`wk_ai_…`/`wk_sys_…`) can now be restricted to specific Spaces from their admin form, matching the existing restriction available to human users. Enforced everywhere a Space is resolved, including `mcp.php`.
- **Test Connection for AI Users** — a button on the AI User admin form sends a minimal completion request to verify the provider/URL/model/key actually work together before saving; shows the model's reply or the exact API error inline

### Fixed
- `get_path_from_id`'s cross-space fallback search had no Space ACL check at all (for any actor, not just service tokens) — it now respects the caller's Space restrictions
- MCP tools with a name identical to a built-in `wiki_*` tool (e.g. connecting one AstuciaWiki's MCP server to another's) were silently dropped in chat/Page Chat, and would have silently hijacked the built-in tool's calls in Agent Jobs — every external MCP tool is now namespaced under its server (e.g. `astucia_projects__wiki_list_pages`) so it can never collide
- MCP tools with no parameters (empty `inputSchema.properties`) caused the LLM API to reject the whole request with `input_schema.properties: Input should be an object` — `json_decode`'s empty-array-vs-object ambiguity is now corrected before the schema is sent

## [2026.7.2] — 2026-07-03

### Added
- **MCP server (`mcp.php`)** — the wiki now exposes its own MCP endpoint (JSON-RPC 2.0 / Streamable HTTP) so any MCP client (Claude Desktop, Claude Code, custom agents) can connect directly and call `wiki_list_pages`, `wiki_read_page`, `wiki_write_page`, `wiki_add_tags`, and `wiki_set_tags` using existing AI User / API Account bearer tokens

### Fixed
- Clicking a Recent or Favorites item did not switch the sidebar to the Tree tab
- Editor toolbar `?` help popup could overflow off-screen; now right-aligned
- Admin AI User form scroll area missing right padding

## [2026.7.1] — 2026-07-01

### Added
- **MCP server integration** — Admin → AI → MCP Servers tab to register HTTP/SSE MCP servers; AI Users can enable per-server tool access for both agent jobs and page chat
- **MCP tool guidance** — per-MCP-server instruction field on AI User form to steer the LLM on when and how to use each server's tools, injected into the system prompt at runtime
- **MCP tool visibility** — AI replies append a `MCP tools used: …` footer whenever an MCP tool is called, in both agent jobs and chat

### Fixed
- MCP tool calls returning a boolean instead of a string to the LLM (PHP `&&` operator does not return the right-hand value unlike JavaScript)
- MCP servers using JSON-RPC 2.0 / Streamable HTTP transport (e.g. Microsoft Learn) returned HTTP 400 — now POSTs JSON-RPC envelopes to the base URL instead of REST-style `/tools/list` paths
- Toasts displayed behind modal lightboxes — now always on top via `z-index: 9999`
- AI User could be saved without an API URL

## [2026.6.3] — 2026-06-30

### Fixed
- Release workflow updated to `actions/checkout@v5` for Node.js 24 compatibility

## [2026.6.2] — 2026-06-29

### Added
- **Tag type-ahead** — typing in the tag input suggests existing tags from all accessible Spaces, with substring matching, keyboard navigation (↑ ↓ Enter Tab Esc), and a per-session cache
- **Cross-Space tag cloud** — the Search pane tag cloud now shows tags from all accessible Spaces with total page counts; clicking a tag returns results across all Spaces with Space badges

### Fixed
- Stale space name in Recent/Favorites no longer triggers a broken space switch; the navigation guard validates against the live spaces list and self-heals the bad entry
- Space badge hidden in Recent/Favorites when the stored space name no longer exists (renamed or deleted)
- Tag type-ahead dropdown was transparent (CSS variable `--bg-primary` undefined); now solid white
- Tag type-ahead dropdown appeared below the input and outside the viewport; now opens upward
- Tag type-ahead cache could get permanently stuck as empty on any transient error; now only cached on a clean successful response
- Search pane layout: "All spaces" checkbox moved closer to the search input; more space added above the tag cloud
- Login page OIDC column label changed from "Personal account" to "Single Sign-On"

## [2026.6.1] — 2026-06-28

### Added
- **Admin → Index Pages** — rebuild the page index for a Space or all Spaces from the admin panel, with a per-Space progress modal showing file counts in real time
- **OTP email authentication** — one-time password login alongside existing OIDC, configurable via `config.php`
- **SQLite FTS5 full-text search** — fast keyword search across large Spaces with optional cross-Space search
- **Page Chat** — per-page AI assistant panel with threaded conversation and auto-refresh
- **Deleted Pages recovery** — Admin → Content → Deleted Pages lists git-tracked deletions with one-click restore
- **Diagram templates** — starter templates available when creating a new diagram
- **Share by email** — send a page link directly from the share lightbox
- **Deep-link redirect** — after login, users land on the page they originally requested
- **Search pagination** — results paginate at 50 per page
- **AI slash commands** — `/me`, `/topic`, `/purge`, `/summarize` in chat inputs with type-ahead picker
- **Live AI status panel** — shows AI thinking progress with real-time status updates during responses
- **Clone AI User** — duplicate an AI User configuration with a new name
- **wiki_add_tags AI tool** — AI Users can merge tags onto a page without replacing existing ones
- **wiki_set_tags AI tool** — AI Users can set the full tag list on a page
- **API Accounts** — headless service accounts for scripting and CI/CD integrations
- **Agent Jobs** — scheduled AI tasks that run on a cron-like schedule
- **Admin grouped tabs** — Admin panel reorganised into Users / AI / Monitoring / Content groups
- **Checkbox list toolbar button** — insert a GFM task list from the editor toolbar

### Fixed
- AI Page Chat writing to Space root instead of the page's subfolder
- AI thinking modal closing immediately when AI runs asynchronously
- Concurrent AI run collision when multiple placeholders exist simultaneously
- `confirmModal` swallowing the keystroke that triggered it
- Stale poll errors after a file is moved or renamed during an AI chat session
- Search input overflow and duplicate entries in recent pages list
- i18n `t()` helper now correctly calls function-valued translation keys

## [2026.6.0] — 2026-06-20

Initial public release.
