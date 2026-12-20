# Chat module

Notes for working on `Pluggin-Software/chat`, checked out at
`web/modules-added/Chat` (`estuaries_modules\Chat`, core requirement
2.102.0). Read the main repo's `CLAUDE.md` first — this file only adds what
is specific to Chat.

## What Chat is

Rooms, direct messages and small groups for any Estuaries site: one page
(`/chat`, full-page module), kept current by polling rather than a
real-time server. Message bodies and attachment original names are sealed
with the server's own `secrets.key`, never written in the clear. A Records
Officer (a table, not a role) can export any conversation, direct messages
included, for a legal hold. 

## Files and classes

- `Chat.php` — the request surface. Every `ajax_`/`submit_` handler and the
  page routes (`rout_index`, `rout_c`, `rout_file`, `rout_gif_preview`); the
  private memoized factories for every collaborator below.
- `Concerns/ManageScreens.php` — the manage screens (rooms, settings,
  reports, mutes, records, log, officers): drawing them, `may_manage()`,
  their `ListView` fragments.
- `Concerns/Guide.php` — the user guide (`guide_html()`,
  `role_guide_html()`), shared by the welcome email and the on-screen Help
  page.
- `Access.php` — every rule about who may read, post, moderate and message
  whom. `Access::NOT_THERE` is the one refusal text for a conversation that
  cannot be read or does not exist.
- `Conversations.php` — creating rooms/DMs/groups, the side list,
  membership, the read position, leave/rejoin.
- `Messages.php` — send, edit, delete, history, the change poll, threads.
- `Online.php` — who's online (1.1.0): core's `Presence` narrowed to the
  people I could message; see "Who's online" below.
- `Typing.php` — "Ada is typing…" (1.2.0), carried by the poll; see
  "Typing" below.
- `Presenter.php` — turns chat rows into JSON-ready arrays: names, opened
  bodies, rendered mentions.
- `Sealer.php` — seals/opens bodies and files with `Secrets`; builds the
  search word hashes. The only class that touches encryption.
- `ChatSearch.php` — whole-word AND search over the hash index.
- `Attachments.php` — stores sealed files under `uploads/chat/`; serves
  them through `rout_file`.
- `Reactions.php` — the fixed eight emoji; one row per person per emoji per
  message. `chat_reactions.emoji` is `utf8mb4_bin` on purpose: under the
  table's `utf8mb4_unicode_ci` MySQL compares seven of the eight as equal
  (`PackageTest::testReactionEmojiColumnIsBinary`; SQLite compares bytes,
  so no other test can see it).
- `GifProvider.php` (interface) + `GiphyProvider.php` — GIPHY's search API
  and media, called from the server only.
- `Gifs.php` — GIF search in the composer: signed preview/pick tokens, the
  on/off switch, the rating.
- `Moderation.php` — blocks, reports, removal from a room/group, site-wide
  mutes.
- `Exports.php` — room/personal/records exports (CSV or PDF) and the
  append-only `chat_export_log`.
- `Manage.php` — what the manage screens read and validate (settings
  defaults, `ListView` sort maps).
- `Retention.php` — the nightly sweep.
- `Notifier.php` — who a sent message rings (the bell).
- `FormBuilder.php` — `estuaries\Forms` held off `Chat` so its methods
  are not public request-surface methods.
- `assets/js/chat.js` — the page client. `assets/js/manage.js` — the manage
  screens' client, loaded only there.
- `assets/templates/*.twig` — `page.twig` (the chat page), `manage-*.twig`,
  `guide.twig` + `guide-chat.twig` + `guide-chat-admin.twig` (the user
  guide), `widget.twig`.

## Tables

`chat_conversations`, `chat_members`, `chat_messages`, `chat_tokens`,
`chat_mentions`, `chat_reactions`, `chat_attachments`, `chat_blocks`,
`chat_mutes`, `chat_reports`, `chat_export_log`, `chat_records_officers`,
`chat_typing` (1.2.0).
Every one has exactly one `assets/install/{table}.sql` file and an entry in
`config.php`'s `db_tables` (`PackageTest` enforces both directions, plus
that the SQLite mirror in `ChatSchema` carries the same columns).

## Sealing and search, and why not `estuaries\Search`

`chat_messages.body`, `chat_attachments.original_name` and
`chat_reports.snapshot` are declared in config.php's `sealed` key
(`SealedColumnsTest`, `DevSnapshot`) and sealed with `Sealer`, which is the
only class in the module that calls `Secrets::encrypt_with()`/`decrypt()`.
Nothing here ever writes plain text.

Search does not use `estuaries\Search`: that class builds `LIKE` clauses
over a plaintext column (or a table's `_text` sibling for one holding
HTML), and there is no plaintext column to point it at — a sealed body has
none. Instead, `chat_tokens` holds 16-byte HMAC-SHA256 digests of the
message's lowercased, punctuation-stripped, de-duplicated words (3+
characters), keyed from an HMAC of the site's own `secrets.key` under a
fixed label — the key itself is never stored. `ChatSearch` hashes the
query's own words the same way and matches with `=`/`IN`, never `LIKE`, so
the plaintext dictionary is never read, stored or compared. `SearchTest`
and `SearchRuleTest` (core) both hold this.

## Access rules

Every endpoint asks `Access`, never re-derives a rule. `Access::NOT_THERE`
is the one refusal text for a conversation that cannot be read or does not
exist, so a refusal never confirms a private conversation's existence.
**Readability first**: when a request names a row (a message, an
attachment, a report…), decide whether the conversation is readable
*before* revealing anything else about it (deleted, wrong state, already
handled) — a deleted message in a conversation I cannot read still answers
`NOT_THERE`, never "deleted".

A room is readable by anyone whose roles satisfy `read_roles` (empty means
every signed-in user) and postable the same way through `post_roles`, or by
whoever moderates it; a `chat_members` row for a room holds only read
position, mute and who administers it. A DM or group is readable and
postable only through a live `chat_members` row. "Core admins administer
every module" holds here too: role 1 and role 2 pass `is_chat_admin()`.

A room with no `chat_members` row for me counts as read up to its newest
message — the row is made lazily, the first time I read, mute or leave it.
**Leaving a room hides it** (`hidden = 1`; the row, its role and its mute
are kept) rather than deleting anything; opening it again, or `rejoin()`,
brings it back.

**A DM whose partner has left answers a refusal, not silence**: the
conversation still exists, but a partner no longer in it cannot be posted
to. Starting a DM with that person again **revives** the same conversation
rather than creating a second one.

## Polling

The open page asks `ajax_poll` on an interval (`chat_poll_seconds`, default
3s, clamped 2–30) for messages newer than the newest id it holds and
changes (edits, deletes, reactions) since its last answer, plus the side
list. A failure backs off 3 → 6 → 12 → 30s and shows "Reconnecting…"; the
first success resets it and, because the poll always asks from the newest
id held, catches up. `Messages::changes()` caps what one answer returns
(`MAX_CHANGES`); the client asks again for the rest.

## Typing (1.2.0)

"Ada is typing…" rides the poll; there is no request of its own.
`Typing.php` holds it. While a composer took text within one poll interval
plus 2 s, the poll posts `typing` = `main` or `thread`, and `Typing::mark()`
writes one `chat_typing` row (PK conversation + person, `thread_id` 0 for the
main composer) with `REPLACE INTO`, which works on MySQL and the tests'
SQLite alike. Once it no longer is, the next poll posts `stop`. `ajax_send`
clears the mark too, and so does choosing Appear offline. Every answer for
an open conversation carries `typing` (names, at most `Typing::NAMED`; the
page says "Several people" at that many), and an asked thread carries
`thread.typing`. A mark lapses after two polls plus 2 s (8 s at the
default), so a closed tab stops showing by itself.

**Nobody appearing offline ever shows as typing** (Kevin, 2026-12-20):
`mark()` writes nothing for them, and `who()` leaves out anyone hidden in
`core_presence` while presence is on. Only someone who may post is marked
(`Access::can_post()`). There is no setting; it is on everywhere. The line
under each composer (`.chat-typing`) always keeps its height, so the log
never jumps. `TypingTest` pins all of it.

## Who's online (1.1.0)

Built on core 2.102.0's `estuaries\Presence` (`docs/architecture/presence.md`
in the main repo). **Chat stamps nobody**: core's bell poll calls
`Presence::touch()` on every signed-in page every 30 s, well inside
`Presence::WINDOW` (90 s), so `ajax_poll` and `ajax_bootstrap` only read.
Both answer `online`, a list of `{id, name}` (by name) from
`Online::people()`. **It starts from who is online**, not from a candidate
list: `Presence::online_ids()` with no `$among` (hidden people and closed
accounts already dropped — a small set however many accounts the site
has), then `Online::visible_online_ids()` keeps only the people I may see —
my live DM and group partners, or anyone the DM rule lets me message
(`anyone`: all of them; `shared`: those who can read a room I can read and
were not removed from it, `Access::may_dm()`'s rule asked for the whole
online set in one query through `Access::readable_rooms()`) — drops anyone
blocked either way and me, and only then caps at `Online::CANDIDATE_LIMIT`
(50), cut in a stable order — partners, then newest `last_seen`, then user
id — so the same people stay listed poll to poll. Each entry is
`{id, name, can_dm}`: `can_dm` is the DM rule's answer, and **Online now
lists only `can_dm` people** (`testEveryOnlineNowEntryCanBeStarted`), since
clicking a name opens a DM through `ajax_start`. (1.1.0's first cut capped the candidates *before*
asking who was online, which on a site with more than 50 accounts hid
everyone past the 50 lowest ids — `testAnOnlinePersonWithAHighIdShowsOnABigSite`.)
A group partner the DM rule excludes is still in `online` with `can_dm`
false: a green dot where I already see them, never an Online now name.

**The cost is fixed however many accounts or online people there are**
(`PresenceTest::testThePollCostsTheSameQueriesHoweverManyCandidates`, with
hundreds of accounts in it): online_ids, blocks, partners, the rooms (two
queries), the room sharers among the online, and the names with `last_seen` — one query
each, and fewer only when nobody is online at all. `Chat::online()` builds
a new `Online` for each handler call (one request), whose memo lasts that
request only.

**Presence off** (core Settings `presence` = `off`): boot `presence_on`
false, `online: []` everywhere, and the page shows none of it (no Online
now, no dots, no menu item). **Appear offline**: the list's ⋯ menu item
(`data-list-menu="presence"`, drawn only when presence is on, labeled from
boot `me_hidden`) posts `ajax_presence_hidden` (`hidden` 0|1), which calls
`Presence::set_hidden()` for me only and answers `{ok, hidden}`; while
presence is off it answers ok false with `Chat::PRESENCE_OFF` (409).

In `chat.js`, `applyOnline(people)` takes each answer's `online` before the
list is drawn: it fills `state.online`, redraws **Online now** (above
Rooms, at most 8, hidden when empty; diffed by `data-online-user`, never
rebuilt, each name a button through `startConversation()`, the same path
as the + dialog) and calls `setDot()` on every `[data-presence-user]` name
on the page — the DM list (a presented DM carries `partner_id`), the
members panel and the new-message picker. `setDot()` keeps a `.chat-online`
dot (screen-reader text "online") as the name's next sibling, never inside
it, since the members panel and the picker read the name's `textContent`.

## Bells

`Notifier` rings the core bell for a DM or group message, an @mention and
a thread reply. **A bell never carries the message**: core's
`CoreNotifications` keeps title and content in the clear, and the body is
sealed, so a bell names only who wrote and where — content is
"New message from {Name}" (DM), "{Name} wrote in {group}" (group),
"{Name} mentioned you in {room}" (mention) or "{Name} replied in a
thread" (thread reply), markup-escaped with quotes left alone
(`ENT_NOQUOTES`). `NotifierTest::testNoBellCarriesTheMessageBody` holds
it. A report's bell carries the reporter's own reason, escaped the same
way. An edit is a post: `Messages::edit()` refuses whatever
`Access::can_post()` refuses, in `why_not_post()`'s words.

## Attachments

A file is sealed (`Sealer::seal_bytes()`) and written under
`{uploads}/chat/` with a random name and no extension, through a temp file
and rename. `Attachments::FAMILIES` maps each extension the site allows and
Chat knows how to check to the mime family `finfo` must report for it — an
extension not in that map is refused outright, and nothing that runs or
renders as a page (php, html, svg, js) is ever accepted under any family.
`rout_file` streams the response `Attachments::response()` builds: a plain
404 for a file I may not have or that does not exist (same as `rout_404`'s
own wording — never a reason), inline with `X-Content-Type-Options: nosniff`
and a restrictive `Content-Security-Policy` for an image, `Content-
Disposition: attachment` otherwise. Uploads are flood-limited
(`Attachments::FLOOD_EVENT = 'chat_upload'`, 30 per 600s).

## GIFs

Off by default (`chat_gifs` setting) and only on once a GIPHY key is also
saved under Admin → Integrations. **The browser never contacts GIPHY**:
search runs on the server (`ajax_gif_search`); each result's preview is
drawn through `rout_gif_preview`, itself fetched from GIPHY on the server;
a pick (`ajax_gif_pick`) is fetched on the server and stored as a sealed
attachment, so viewing it later contacts nobody and it survives GIPHY
removing the original. The browser only ever sees **signed tokens** —
base64url of `"{purpose}|{unix time}|{url}"` plus its HMAC under a key
derived from the site's `secrets.key` — never a GIPHY address; a token
names its purpose (preview or full), expires after `TOKEN_TTL`, and its url
must pass `GiphyProvider::is_media_url()` both when minted and when used.
Search and preview fetches are each flood-limited
(`Gifs::SEARCH_FLOOD_*`, `Gifs::PREVIEW_FLOOD_*`).

**GIPHY terms caveat**: a production GIPHY key requires their official
"Powered by GIPHY" attribution wherever results are shown (and may come
with other conditions on storing picked GIFs). Check GIPHY's own terms
before applying for one — the Settings screen's own help text repeats
this.

## Moderation

A report is a disclosure the reporter consents to: the reported message's
body at report time is sealed into the report's own `snapshot` column, and
**every chat admin hears about every report**, in any conversation, even
one they cannot otherwise read — a DM or group whose only admin wrote the
reported message would otherwise reach nobody who could act on it.
**If nobody holds `[Chat] Admin`, the bell escalates to every active Super
User instead** (`Moderation::report_recipients()`'s `$escalation`, backed
by `super_user_ids()`) — a site with the role not yet granted still has
somebody to act on a report. Handling a report (remove or dismiss) closes
every other open report on the same message too and clears their bells.

`Messages::delete_as_moderator()` is narrow on purpose: it is called **only
from `Moderation::handle_report()`**, never directly from a handler — a
moderator's own general delete still goes through the same
sign-in/role/existence checks as anyone else's.

## Exports and the Records Officer

Three kinds: **room** (a room's moderators, rooms only — a group or DM is
never a room export), **personal** (anyone,
their own readable conversations), **records** (a Records Officer, any
conversation including DMs, with a required reason and, ticked by default,
a bell to each participant).

A Records Officer is a row in `chat_records_officers`, granted and revoked
only by a Super User (`Manage`'s officer screen). It is the **one
exception** to "core admins administer every module": no role implies it,
so a Super User or Admin who is not an officer is refused a records export
like anyone else. Each grant is its own row (a **stint**, keyed by
`chat_records_officers_id`); a revoke closes the open stint (`revoked_at`,
`revoked_by`) rather than deleting it, and granting the same person again
inserts a new stint, so the Past officers screen lists every closed stint
— a person granted twice shows twice. `is_officer()` asks for an open
stint.

`chat_export_log` is **append-only**: every export writes its log row
*before* the file is built (so a failed insert means no file), and nothing
anywhere in the module updates or deletes a row —
`ExportsTest::testOnlyExportsInsertsOrSelectsTheLog` enforces this by
scanning every non-test file in the module and asserting the table's name
appears only in `Exports.php`, its config.php entry and its install SQL
(nowhere else names it, which is what keeps the scan meaningful), and that
every mention inside `Exports.php` itself is a whole `INSERT INTO` or
`SELECT` — never an `UPDATE` or `DELETE`. `submit_export` and
`submit_records_export`
are plain POST **forms**, not AJAX: the answer is the file itself, and a
GET would let a cross-site link forge an audit-log row.

## Retention

The nightly Core Cron job (`cron_retention`, `chat_retention_days`, blank =
forever) deletes messages past the cutoff with everything that hangs off
them (files, reactions, mentions, hashes, report bells). It runs with no
signed-in user and asks `Access` nothing — a row is old enough or it is
not. Every batch (`Retention::BATCH` rows) is its own transaction, and
`confirm_progress()` re-reads the batch's own ids after every purge and
throws if a whole batch made no progress — `DB::delete()`/`update()` report
whether the statement *executed*, never whether a row matched, so trusting
that alone could spin forever against a stuck table.

## Settings (core `Settings`, on Chat's Settings screen)

| Key | Default | Meaning |
|---|---|---|
| `chat_dm_rule` | `shared` | who may start a DM: people who share a room, or `anyone` signed in |
| `chat_retention_days` | `` (blank) | keep forever unless set |
| `chat_poll_seconds` | `3` | clamped 2–30 |
| `chat_max_upload_mb` | `10` | also capped by PHP's own `upload_max_filesize`/`post_max_size` |
| `chat_gifs` | `0` | GIF search in the composer |
| `chat_gif_rating` | `g` | `g` or `pg` |

## The test harness

No real `Core` (`NoRealCoreInTestsTest`): `Tests/Support/ChatHarness.php`
(trait) gives `$this->db` (a real in-memory `Tests\Support\SqliteDB` — a
test here needs to see a `UNIQUE` key and a real join, not just a recorded
statement), `$this->core` (constructorless, with a fresh `secrets.key` in
its scratch `config_root`), `$this->chat` (constructorless), and
`$this->scratch`, removed in `tearDownChat()`. `Tests/Support/ChatParts.php`
(trait) builds Chat's collaborators wired to shared recording doubles
(`RecordingBells`, `MemoryFlood`) and a fixed php.ini reader (`wireChat()`),
so a test's assertions about who was told, how many sends were counted, or
what the upload limit reports never depend on the machine running it.
`Tests/Support/ChatSchema.php` is the SQLite mirror of every install table
plus the core tables Chat joins against (`core_pages`, `users`,
`user_registry`, `user_roles_lu`, `CoreNotifications`(+`_lu`),
`core_settings`, `core_presence`) — **keep it in step with `assets/install/`**;
`Tests/PackageTest.php` enforces this both ways, plus that `module.json`
and `config.php` agree on the version and nothing hardcodes
`web/modules/Chat` (it only ever runs from `web/modules-added/`).
`Tests/Support/LyingDB.php` is a `DB` that reports a `DELETE` against
`chat_messages` as having succeeded without running it — `RetentionTest`'s
fixture for the exact failure shape `confirm_progress()` exists to catch.

**No `php.ini` dependency**: `ChatParts::fixedIni()` hands every test a
fixed 64 MB `upload_max_filesize`/`post_max_size`, well above Chat's 10 MB
default, so what a test asserts about the upload limit never depends on
the box running it.

**Every test file must pass alone, with no output.** Mid-test session
state (`Guest::is_active()` starting a PHP session, `Settings::$cache`)
leaks between tests that do not reset it (so does `Presence`'s per-request
memo of whether `core_presence` exists — `ChatHarness` calls
`Presence::forget()` on the way in and out); `ChatHarness`/`ChatParts`
already do, but a new test file still needs its own `setUp()`/`tearDown()`
calling `setUpChat()`/`tearDownChat()` and `Settings::forget()`. Run each
file alone before committing:

```bash
for f in web/modules-added/Chat/Tests/*.php; do
    ddev exec vendor/bin/phpunit --no-coverage "$f"
done
```

## `chat.js` structure

**Core prints module scripts in `<head>`**, before the page body exists, so `chat.js` and `manage.js` each start from a named function run on `DOMContentLoaded` (or at once if the page has loaded); a script that looks for its page as it loads finds nothing and quits — 1.0.0 shipped that way (`ScriptStartTest`). No framework, `'use strict'`; everything the server sends is put
on the page with `textContent`/`createTextNode`, never `innerHTML`. `state`
holds `gen` (bumped on every open/close of the main conversation) and
`threadGen` (the same, for the thread pane): an AJAX answer that arrives
after its conversation or thread has since closed or reopened is dropped by
comparing the generation it was asked under, rather than racing a stale
answer into the DOM. `makeComposer(opts)` is the **one** composer factory —
`mainComposer` and `threadComposer` are its two instances — so a composer
feature (mentions, uploads, GIFs, edit) is written once and both get it.
`messageNode(m, opts)` builds a message's markup wherever it is drawn (main
log or thread pane); `updateMessageEverywhere(m)` redraws one message by id
in both places at once. There is no JS test runner here: after editing
`chat.js`, re-read the functions touched for identifiers renamed or removed,
then run `node --check web/modules-added/Chat/assets/js/chat.js` on the
host (syntax only, not undeclared identifiers).

## The page

Core draws a module page through `process()` (`Core::run_module_class_process`), never `rout_index()` directly; `Chat::process()` hands over to `view()`. 1.0.0's `process()` was the scaffold stub returning `''`, which left `/chat` blank (`PageRenderTest::testCoreDrawsThePageThroughProcess`).

## Core requirement

`module.json`'s `"core": "2.102.0"` is load-bearing: 1.1.0's who's online
needs `estuaries\Presence` (2.102.0), and Chat's own page is
created once on install through `Modules::ensure_page()` (`updates.php`'s
`chat_1_0_0_1_create_page`), which core 2.101.0 added. When it cannot
make the page (no `ensure_page()`, or no site loaded — a CLI run without
`--host`) the function **throws**: `run_updates()` records any version
whose function returned, whatever its log line said, while a throw is
shown in red and leaves 1.0.0.1 unrecorded. Fix the cause, then run it
again with Run Updates on the site or
`bin/estuaries migrate --host=H` (`UpdatesTest`).

## Schema changes

Chat is installed (1.0.0 on DDEV, 2026-11-28), so **every column change
now gets a migration** in `updates.php` alongside the install SQL and
`ChatSchema`, like any other module (the root `CLAUDE.md`'s
self-installing schema rules apply in full).
