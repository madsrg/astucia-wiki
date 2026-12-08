# Astucia Wiki

If you like Astucia Wiki, please consider giving it a star on
[github](https://github.com/madsrg/astucia-wiki)!

**What each version contains** is in the
[release notes](https://github.com/madsrg/astucia-wiki/releases) — one entry per release,
newest first. This page describes the current image.

A flat-file, self-hosted team wiki with AI assistants and an MCP server. **No database** —
every page is a file on disk, so a backup is an archive of one directory.

**Content** — Markdown pages with **Mermaid** and draw.io diagrams · structured lists and
JSON data pages · **YAML front matter** · page and diagram templates · attachments, and
**files libraries** with subfolders, drag-and-drop upload, **a viewer for images and video**,
rename, copy link and **drag-and-drop moves** · **Empty folder** and **Purge** a chat from a menu · **paste a
screenshot or drag images straight into a page**, at the size you choose · copy buttons on code blocks · wikilinks and transclusion · full-text search with saved searches · a knowledge
graph · **Wiki Pulse**: your mentions, your comments and each Space's broken links, stale
and empty pages in one place · a **Help** dialog with every keyboard shortcut (Alt+H) ·
optional git version history.

**Page generators** — one template turns every row of a list into a page of its own, kept up
to date as the list changes: a customer page per customer, in Markdown or HTML, with cards for
the groups and linked items each row holds. An edit button on the page opens the row's item,
comments can be added in place, and the page shows the change as soon as it is saved. Lists
have text, number, Yes/No, date, choice, lookup and group fields — a choice can take its values
from a folder of the taxonomy — and a comment log on every item.

**Tags with a taxonomy** — one tree of tags for the whole wiki: folders group, items are the
tags pages carry (`Department/Finance`). A tree editor to rename, move and merge — every page
using a tag follows — a tag picker beside the tag field, and a tagging mode from *free* to
*controlled* for organisations that need consistent classification. Export and import the
tree as JSON. The tag cloud groups nested tags by branch and stays manageable however many
tags you have.

**Page metadata that travels with the file** — a page may open with a `---` block of YAML,
as Obsidian, Hugo and Jekyll write it. The wiki keeps it out of the editor and out of
search, shows it on request, and puts it back byte-for-byte when the page is saved — so an
imported note keeps its metadata, and a page copied out of the wiki takes its own with it.
Per Space you can also let people **edit** those fields, have the wiki **maintain**
`created`, `createdBy`, `updated` and `updatedBy` itself, or keep a page's **tags** in its
`tags:`. A folder of the taxonomy can define a field's allowed values — `department:` takes
one of the items in Department — chosen from a dropdown and searchable as
`department:Finance`. All off by default: on a Space that mirrors somebody's vault, the
wiki does not touch the block at all.

**AI** — AI users that read and write wiki pages, **create lists and add items to them**, and
**hand a conversation on to each other** by mentioning another AI user, or **ask each other**
with `wiki_ask_ai_user` · **cancel a request** and get your message back to edit, even a queued
job · one-off agent jobs, and scheduled ones
that run from every few minutes to once a year, or on any **cron expression** · team and
per-page chat · **AI memory**, so an AI keeps what it learns as ordinary pages you can read
and correct · **AI skills** — procedures an administrator writes once, in the open Agent
Skills format, for every AI user to follow · **LLM providers** set up once and shared by every AI user, so a key lives
in one place · avatars for AI users and people · an **MCP server** so other tools can use your wiki, and an **MCP client**
so your AI users can use theirs · **governance**: choose which wiki tools each AI user may
use, set **daily token limits** for all AI users and for each one, **pause every AI user
at once** with one switch, and let an AI user read token usage and job status for
scheduled reports · AI users can **list, fetch and save files in files libraries** · run logs
that show each call's tokens, time and the tools it used.

**Workflows** — "when this happens to a page, do that", set up by administrators: when a
page is created, updated, renamed, deleted or tagged, or a front-matter field such as
`status` changes, send an email, give an AI user an instruction, post in a chat, or update
tags and fields. One workflow can listen for several of these at once — and an AI's reply
can go straight into the **page's own chat**, so every page gets its review where it is
discussed. Test one without acting, or run it for real on a chosen page first; a run that
fails tells the administrators at once, with a link to its log.

**Teams** — Spaces with per-user access control, including read-only Spaces · four roles:
admin, editor, reader, and **commenter**, who takes part in chats without changing content · **one
security level per site**: single sign-on (Entra ID, AD FS, Google, Keycloak…), email
codes, both, or username and password · **automatic access** for SSO sign-ins by rules on
their claims · mentions, page comments and a daily digest email · an optional audit log · **retention
policies** for chat, mentions and every log the wiki writes · a REST API
with service tokens, stored only as a hash — an AI user's token reaches it only when an
administrator allows it · UI in nine languages.

**A setup checklist** shows administrators what is set up and what is left, with wizards that
connect an LLM provider or an email service in a minute — each tested before it is saved.

**Live updates** — a **Mercure** hub ships inside the image and is **on by default**, so
chats, pages, the file tree, mentions and job results arrive by push instead of polling.
`ENABLE_REALTIME=false` turns it off and every view falls back to its own timer — slower,
never broken. All tabs of a browser share **one** connection, held by the tab you are
using, so a dozen open tabs cost what one does. **Admin → Monitoring → Mercure** tells you
whether it is working, and **Wiki Info** lists every version this install is running.

**HTTPS with HTTP/2, built in** — behind a reverse proxy, enable HTTP/2 there and port 80 is
all you need. Without one, put `cert.pem` and `key.pem` in `/data/tls/` (or set
`TLS_SELF_SIGNED=true`) and publish port 443: the image serves HTTPS with HTTP/2 itself.

> **This image bundles Mercure 1.1.8**, the current release, and runs on **PHP 8.5.13**
> (19 November 2026). 1.1.8 makes publishing faster and no longer contains the go-jose v3
> library container scanners flag (the hub never used it to check tokens); 1.1.7 fixes
> thirteen vulnerabilities in the hub, several of them
> reachable by a signed-in user through the wiki — stalling the hub, exhausting its memory, or
> holding connections open; 1.1.6 is built on Caddy 2.11.8, which fixes its idle
> write timeouts; 1.1.5 is built with a Go release that stops trusting
> compromised intermediate certificates; 1.1.4 closed two authorization gaps in the hub; 1.1.0 fixed a request any signed-in user could send to make the hub
> allocate about 1 GiB of memory, on top of the earlier fixes in 1.0.2 (ten
> vulnerabilities, four high) and 1.0.3 (hardening against slow-connection attacks). The hub runs inside the image, so updating the image is the
> fix. The live update stream is never compressed.

## Quick start

```bash
docker run -d \
    --name astucia-wiki \
    --restart=always \
    -p 8080:80 \
    -v /srv/astucia-wiki/data:/data \
    madsrotwitt/astucia-wiki:2026.12.3
```

Open <http://localhost:8080>. A fresh install creates a Space called **Main** with a start
page in it — no setup wizard, no migrations.

> **`AUTHENTICATION` defaults to `off`, which means every visitor has full admin rights.**
> Fine on a private network; set `AUTHENTICATION` to `sso`, `email` or `password` before exposing it.

## All settings in one file

Rather than accumulating `-e` flags, download the annotated sample and edit it. It documents
every variable with its default, so it doubles as the configuration reference:

```bash
mkdir -p /srv/astucia-wiki
curl -o /srv/astucia-wiki/wiki.env \
  https://raw.githubusercontent.com/madsrg/astucia-wiki/main/docker/wiki.env.example
$EDITOR /srv/astucia-wiki/wiki.env

docker run -d \
    --name astucia-wiki \
    --restart=always \
    -p 8080:80 \
    -v /srv/astucia-wiki/data:/data \
    --env-file /srv/astucia-wiki/wiki.env \
    madsrotwitt/astucia-wiki:2026.12.3
```

Docker parses that file itself, not a shell: **do not quote values** (`APP_TITLE=My Wiki`, not
`APP_TITLE="My Wiki"`), and there are no inline comments — everything after the first `=` is the
value. Back the file up separately from the data volume; it may hold mail credentials.

## Podman

The same image runs under Podman — name the registry in full,
`docker.io/madsrotwitt/astucia-wiki:2026.12.3`. For a rootless install with a host
directory, add `--userns=keep-id:uid=82,gid=82 --user 0` so your files stay yours. The
repository ships a ready-made Quadlet unit, `docker/astucia-wiki.container`, for running it
as a systemd service with `podman auto-update`; see *With Podman* in `DOCKER.md`.

## Tags

| Tag | Mutability |
|-----|-----------|
| `sha-<commit>` | **immutable** — one commit, one image. Pin this in production |
| `2026.11.5` | moves only if that release is rebuilt |
| `latest` | moves on every release |

The image carries OCI labels, so a running container can always tell you what it is:

```bash
docker inspect <container> --format '{{index .Config.Labels "org.opencontainers.image.revision"}}'
```

## Configuration

Everything is an environment variable; the container writes its own config on first start.

| Variable | Default | Notes |
|----------|---------|-------|
| `APP_TITLE` | `Astucia Wiki` | Shown in the header |
| `TZ` | `UTC` | **Set this.** Drives the clock, PHP *and* cron — otherwise scheduled AI jobs fire at the wrong hour |
| `AUTHENTICATION` | `off` | `sso` / `sso+email` / `email` / `password` / `off` (older `oidc` / `otp` / `both` still work). An unknown value signs nobody in |
| `ANONYMOUS_ACCESS_ENABLED` | `false` | Read-only browsing when auth is on |
| `OTP_REMEMBER_DAYS` | `30` | How long "Keep me signed in" lasts for email-code and password logins; `0` turns it off |
| `WEB_REQUEST_ALLOW_PRIVATE` | `false` | Let workflow *Web request* actions reach the server's own network (LAN, Docker network) |
| `APP_BASE_URL` | — | Public URL, so login redirects and share links are right behind a proxy |
| `SEARCH_ENGINE` | `sqlite` | FTS5 full-text index |
| `INDEX_SYNC_INTERVAL_SECONDS` | `30` | How quickly content changed on the host is noticed |
| `AGENT_JOB_RUNNER_INTERVAL_MINUTES` | `2` | Cron interval for AI agent jobs; also the ETA users are shown |
| `AGENT_JOB_RUNNER_SLOTS` | `2` | How many job runs may overlap, so one slow job does not block the queue |
| `DAILY_DIGEST_HOUR` | `7` | When the digest email is sent |
| `ENABLE_CRON` | `true` | `false` to run the two PHP cron scripts from the host |
| `ENABLE_REALTIME` | `true` | The built-in Mercure hub. `false` falls back to polling — slower, never broken |
| `REALTIME_TICKET_TTL` | `3600` | Seconds a subscriber ticket lives; revoking a Space takes effect within one TTL |
| `TLS_SELF_SIGNED` | `false` | `true` serves **HTTPS with HTTP/2 on port 443** with a generated certificate. Or put your own `cert.pem` / `key.pem` in `/data/tls/` |
| `TLS_CERT_FILE` / `TLS_KEY_FILE` | `/data/tls/cert.pem` / `key.pem` | Certificate (full chain) and key for port 443; HTTPS is on whenever both exist |

AI provider API keys are **not** set here — they are entered once in
**Admin → LLM Providers**, shared by every AI user, and stored in the data volume.

## Data

```
/data/pages    your content
/data/system   users, AI job queue, search index — never web-reachable
/data/logs     nginx, PHP and cron logs
```

Back it up with `tar czf wiki.tar.gz -C /srv/astucia-wiki/data .`, and restore by unpacking
it and starting a container. Page IDs survive, so links and bookmarks keep working.

**Editing content from the host is supported.** Bind-mount `/data/pages`, and the container
adopts that directory's ownership so your files stay yours. Add or change files with any
tool — `rsync`, `git pull`, your editor — and the wiki reconciles its index, search and file
tree on its own; the page you are reading reloads itself.

## Inside the image

One container: **nginx**, **PHP-FPM**, **cron** and the **Mercure hub** under supervisord, on
`php:8.5-fpm-alpine`. PHP-FPM specifically, because AI replies answer the browser and then
keep working in the background.

The hub is the [Mercure](https://mercure.rocks) reference server, shipped unmodified and
**AGPL-3.0** — its licence and copyright notice are in `/usr/share/licenses/mercure/`. It
listens on loopback only and is reached through nginx at `/.well-known/mercure`, so there is
no extra port to open and no CORS. Its signing key is generated into the data volume on first
start, never baked into a layer, so no two installations share one. Set
`ENABLE_REALTIME=false` and it is never started.

- **Docs:** [DOCKER.md](https://github.com/madsrg/astucia-wiki/blob/main/DOCKER.md) —
  configuration, cron, backup/restore, upgrades, nginx with Let's Encrypt, hardening
- **Source:** <https://github.com/madsrg/astucia-wiki>
- **Website:** <https://astucia.wiki>
- **Licence:** GPL-3.0-or-later. Copyright (C) 2026 Mads Rotwitt

Published for **linux/amd64** and **linux/arm64** — the same command works on an Intel
server, an Apple Silicon Mac or a Raspberry Pi.
