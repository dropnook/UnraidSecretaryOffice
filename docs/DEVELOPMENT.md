# Developing the Unraid Secretary Office

What the office does for its users is in the [README](../README.md) and, desk by desk, the [guide](GUIDE.md). This file is the overview for contributors: how
it works inside, where everything lies, how a desk or a language is added, how to test and release.
[CLAUDE.md](../CLAUDE.md) holds the rules in short — the map, the hard rules and the checklist for a change; «The rules
in detail» at the end of this file has them in full (each desk, the words, the UI conventions, the server facts).
The detailed build notes up to 1.60.0 (every helper and test by name) are in that file's earlier shape: `git show v1.60.0:CLAUDE.md`. The backup engine has its own document:
[backup/README.md](../backup/README.md).

## How it works

```
 browser ──▶ Unraid's web server (nginx + PHP, behind the Unraid login)
               │  the office's page: /plugins/unraid-secretary-office/
               │  data/mailbox/<id>.request   ▲  <id>.response
               ▼                             │
             agent (a service of the plugin, on Unraid's own PHP)
               └─ zfs, btrfs, docker, virsh, /boot/config …
```

* **A plugin.** The code lies in RAM under `/usr/local/emhttp/plugins/unraid-secretary-office/`, unpacked from the
  package on the flash at every boot. `SecretaryOffice.page` puts the office into Unraid's menu bar (or, as chosen
  under *⋯ → Entry in Unraid*, under *Settings → User Utilities* or as a header button —
  `SecretaryOfficeButton.page`); `SecretaryOfficeDashboard.page` is the Dashboard tile. Unraid's nginx and php-fpm
  serve it behind Unraid's login.
* **The page only shows.** The **agent** (in the UI: the messenger) does the work on the host. It only accepts the
  actions the desks define and checks every request against a fresh look at the system; commands run without a shell.
* **The mailbox.** Page and agent talk through a folder in the data folder — deliberately no unix socket: a bound
  socket in the pool would keep it busy and Unraid could not stop the array. After dropping a request the page rings
  the agent's **doorbell** (a FIFO in RAM), so a request costs a few milliseconds on top of the agent's own work.
  Secrets the user types for the agent (the Consultant's Kopia setup) never go into the mailbox: they wait in a 0600
  file in RAM, and the request carries only its name.
* **The heartbeat lives in RAM** (`/var/run/unraid-secretary-office/agent.json`, its mtime the pulse every 20 s), so
  nothing of the office lands on the pool every few seconds and a pool of hard disks can spin down.
* **The data folder** is `DATA_DIR` from `/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cfg`
  (default `<appdata>/UnraidSecretaryOffice/data`). When it lies in an exclusive share the office reaches it on the pool
  directly, past Unraid's user share layer — many times faster for every look.
* **Answers go out gzip-compressed** (`api.php`, from 1 KB): what counts over a VPN or Unraid Connect.
* **Array start and stop.** The agent starts with the array (`event/started`) and stops within seconds when it stops
  (`event/stopping`) — it never holds the array up. One exception: `event/starting` waits while Dr. Hippocrash is writing on a disk (60 s at most). While the array isn't started (after a stop; from boot until the
  first start) `scripts/agent.sh` runs the Night Watchman's **night shift** instead: RAM and the flash only, never
  anything under `/mnt`. The page and the Dashboard tile say so. Whatever `agent.sh` starts (both supervisors, the USO
  network's check, atd's `--recover`) goes through `CLEAN_ENV`, and `job.sh` and the `.plg`'s install unset the same list:
  an agent restarted over SSH never hands on the login's `XDG_RUNTIME_DIR` (pam removes `/run/user/0` at the logout and
  every `docker exec` fails from then on) or `SSH_*` (`testCleanEnv`).
* **Long jobs outlive the agent.** Backup runs, restores, the drill, Jack Streamer's and Ms. Moverelli's runs go to the host's `atd`, never
  as children of the agent (`agent.sh stop` ends the agent's whole session). The restore drill plays dumps — also ones
  read back from Kopia into RAM — in throwaway containers without network and writes a certificate
  (`agent/desks/restore-drill.php`; what an interrupted one left, Ms. Dustdevil removes through the drill's sweeper).
* **Schedules** (the nightly backup, Ms. Snapshotini's plans, MediaCache, the gather, the Smart Mover, Ms. Dustdevil's and Ms.
  Protocolli's tours) are lines in the plugin's cron file
  `/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cron`, calling `scripts/job.sh <job>`, which runs
  only while the array is started. `agent-watch.cron` next to it looks at the heartbeat every 5 minutes.
* **The backup engine** (`backup/`: `backup.sh`, `setup.sh`, `lib/common.sh`, bash) runs on its own from the cron file.
  Mr. Backupsy uses only its interface: `backup.sh --about`, `state/status.json` and its siblings, `setup.sh --plan` /
  `--apply`. Reasons go out as codes the office translates; the office never parses log lines for anything new.
* **Sleeping disks** are never woken unless the user asks (`sleepingDisks()`, `disks.ini`).

## Where things are

| What | Where |
|---|---|
| The code (RAM, unpacked at every boot) | `/usr/local/emhttp/plugins/unraid-secretary-office/` |
| The package and the one setting (`DATA_DIR`; also the menu entry's `MENU_NAME`, `MENU_PLACE`) | `/boot/config/plugins/unraid-secretary-office/` |
| The schedules · the look at the agent every 5 minutes | `…/unraid-secretary-office.cron` · `…/agent-watch.cron` next to it |
| The Night Watchman's baseline for the night shift after a reboot (addresses, names, fingerprints — no passwords; at most hourly) | `…/watchman-mirror.json` next to it; in RAM under `/var/run/unraid-secretary-office/` |
| Uploaded container pictures (Ms. Dustdevil) | `…/icons/<container>.png` next to it |
| State, logs, the backup engine's settings | the data folder, `appdata/UnraidSecretaryOffice/data/` (comes with the array) |
| The agent's sign of life, its doorbell, locks, the secrets' inbox (RAM, root only) | `/var/run/unraid-secretary-office/` |
| Mr. Backupsy's packages per app and VM | the backup place, e.g. the share `UnraidSecretaryOffice`, folder `backup/`; their history in that share's snapshots |
| Snapshot mounts for Kopia (during a run) | `/mnt/addons/UnraidSecretaryOffice/snapshots/` |
| The office's numbers for Prometheus (a few KB, every minute) | `/mnt/addons/UnraidSecretaryOffice/metrics/` |
| Partner offices: this server's key per partner, the partner's pinned host key | `/boot/config/plugins/unraid-secretary-office/partners/` |
| Partner offices: the line that lets a partner in (only lines ending `uso-partner:<id>`) | `/boot/config/ssh/root/authorized_keys` (Unraid's file; other lines untouched) |
| A partner's copies kept here | `<pool>/UnraidSecretaryOffice-partners/<id>/…` (datasets, never mounted, never shared) |
| A restore ticket given here (a gone server's copies for a new server, 7 days) | its line in `authorized_keys` (ending `uso-ticket:<id>`), `data/partner/tickets.json` |
| What Mr. Restori pulled back from a partner | a new dataset beside the original (`<dataset>.restored-<time>`; on a new server `<pool>/UnraidSecretaryOffice-restored/<unit>`), mounted read-only under `/mnt/addons/UnraidSecretaryOffice/restored/` |
| Ms. Dustdevil's storeroom | `.UnraidSecretaryOffice-trash` (hidden; up to issue #7 `_UnraidSecretaryOffice-trash`, still read and moved over once) on the same disk or pool as what was put away |
| What Mr. Restori replaced on the flash or in libvirt.img | `/boot/config/.UnraidSecretaryOffice-restore/<time>/`, `/etc/libvirt/.UnraidSecretaryOffice-restore/<time>/` (hidden; formerly `_UnraidSecretaryOffice-restore`) |
| A share he swapped for a partner's pull; libvirt.img he replaced whole | `<pool>/.UnraidSecretaryOffice-restore-<time>-<share>` (a dataset, hidden: no share), `<libvirt.img>.aside-<time>` beside the image — kept until the user removes them |

## The data folder

Runtime only, never in the repository (the repository's `data/` is what the tests use).

```
data/
├── office.json            the version marker: which version runs here, since when, which migrations are done
├── agent.json, agent.log  the agent's record (written at start and stop only) and its log (⋯ → Agent log)
├── <desk>.json            each desk's state; <desk>-<part>.json an extra part (desk.json "parts")
├── logs-mine.json, logs-filters.json   Ms. Protocolli's own rules and hide words, her saved filters
├── mailbox/               requests from the page, answers from the agent
├── office/                who is hired and in which order, the language for notifications, the notification centre
│                          (notify.json settings, notify-held.json what waits for a summary, notify-log.json history),
│                          skip-places.json the places the user left out (agent/lib/skipplaces.php)
├── unraid-backup/         the backup engine: settings.ini, state/, logs/ (root only)
├── partner/               the Team Lead's pairs, tickets, the door's log (root only)
├── restore/, restore-drill/   Mr. Restori's journals, the drill's runs, certificates and its record of throwaways
├── mediacache/, gather/   Jack Streamer's tools: their settings, lists and status files (embycache.before-1.65.0: the old one, kept)
├── moverelli/             Ms. Moverelli's Smart Mover: smart_mover.ini, excludes/, its log and status, her runs
├── hippocrash-memory.json, hippocrash-map.json   what Dr. Hippocrash saw of the disks before, which shares lie where
├── hippocrash-ops.json    the log of his operations (the flash has the original)
├── hippocrash-file.json, hippocrash-heads/, hippocrash-tests.json   his disk record (tables, places, marks; a copy on the flash beside config.json), headers of encrypted disks (0600, only here), the disks' self-tests
└── advisor/, caretaker/, cleanup/, snapshot/, watchman/   the desks' own folders
```

## Updates and migrations

Users update through Unraid's plugin manager and read no notes, so every version starts on any older version's data
folder. The agent keeps `data/office.json` and runs the migrations at its start, before any desk reads state:
`officeMigrateSteps()` in `agent/lib/migrate.php` is **the one place** for them — each step idempotent, logged, never
deleting (what it rewrites goes aside as `<name>.before-<version>`), tried again at the next start when it failed. New
keys are additive and read with a default; keys a reader doesn't know are kept; no rename of a key, file, path or name
without a step that rewrites it. The `.plg` refuses an update or a removal while a backup run or setup, a restore or
drill, one of Jack Streamer's runs or one of Ms. Moverelli's is active; it unpacks the new version beside the running one, checks it, then swaps
the folders (`testPlgGuard`, `testPlgInstall`, `testPlgRemove`). Details: CLAUDE.md «Updates».

## Adding a desk

A desk is a set of files; nothing in the core needs to change.

```
agent/desks/<id>.php            what it does on the host
public/desks/<id>/desk.json     {"order": 40, "icon": "🧹", "refresh_after": 300}
                                ("order": its place in a fresh office; the user may set another at the reception;
                                "with": "<id>" names a colleague it needs — «Hire together with …»)
public/desks/<id>/desk.js       its desk in the web UI
public/desks/<id>/desk.css      optional, its rules nested in #sso{ … } like office.css
public/desks/<id>/avatar.svg    optional, its picture (64×64, readable on dark and light; else the emoji)
public/desks/<id>/lang/en.json  its strings ("name", "role", …), and the same keys in de, it, fr, es
public/desks/<id>/places.json   the lang keys of its places for the search, and of their texts
```

On the agent side it registers its actions:

```php
desk('cleaner', [
    'start'   => fn () => cleanerScan(),          // once, when the agent starts
    'tick'    => fn () => null,                   // every ~150 ms, keep it cheap
    'actions' => [
        'refresh' => fn (array $r) => ['ok' => true, 'state' => cleanerScan()],
    ],
]);
```

Its state goes to `data/<id>.json` (`writeAtomic(deskFile('cleaner'), …)`); the office serves it at
`api.php?a=state&desk=cleaner` at once and, when it is older than `refresh_after`, asks for `cleaner.refresh` in the
background (`fresh=1` waits for it; the reception only reads what is kept). An extra state file
`data/<id>-<part>.json` (`?a=part&desk=<id>&part=<part>`) is kept fresh the same way when desk.json names it:
`"parts": {"<part>": {"refresh_after": 600, "action": "<action>"}}`. Errors are thrown as `new Problem('key', [...])`
and translated in the UI (`errors.<key>`). Request fields are read with `textField()`, `boolField()` and their
siblings in `agent/lib/util.php`, never cast. A desk can tell the Team Lead what it needs (`'checks' => fn () => [...]`,
built with `finding()` from `agent/lib/house.php`, texts `check.<id>` and `check.<id>_how`) and report numbers for
Prometheus (`'metrics' => …`, see below).

Only a hired desk acts: for one that isn't (or is still in training) the agent answers `refresh` and refuses every
other action with `not_hired` (`agentDeskMayAct()`), the web side too.

On the web side it registers with `Office.desk({ id, mount(root), poll(), reception() })` and uses `Office.api`,
`Office.dialog`, `Office.menu`, `Office.toast`, `Office.fmt` and `Office.scope('<id>')` for its strings. It reads its
state with `Office.loadState(id, { fresh }, took)` and asks `await Office.freshState(id)` before it acts on what its
page shows. A desk that can clear away what it kept when it is let go adds `letGo(box)` to its registration: the
let-go dialog (`Office.fireDialog()`) hands it a box and calls its `before()` while the desk is still hired — Mr.
Backupsy's «Also clear away what he kept here» (`agent/desks/backup-letgo.php`).

**For the search** it lists its places beside `Office.desk()` — `Office.places(id, [{ kind: 'section', key: 'history' },
{ kind: 'tile', key: 'tile.apps', route: '#/<id>/apps' }, { kind: 'help', key: 'help.x', text: 'help.x_text' }, …])` —
marks them on the page (`Office.place('<anchor>', node)`, or `{ place: '<anchor>' }` among `Office.sectionHead()`'s
extras) and lists the same keys in `places.json` (`{"keys": […], "texts": […]}`). A place drawn only in some states
says so (`shown: () => …`, `part: '<anchor>'`). What its state holds worth finding it names with one provider —
`Office.placesFrom(id, (state, part) => [{ text, sub, route, anchor }, …])`, called with every state
`Office.loadState()` brings (≤ 200 items, its own words, never a log line, a secret or a path the page doesn't show).
`php tests/run.php testSearchPlaces testSearchItems testSearchGuides` says what is missing. See the existing desks.

## Tiles and lists

Every desk's tiles and lists behave the same way, and they are built with core.js's helpers — never with filter code
or tile markup of the desk's own. **A tile is a section**: the row of tiles is the page's table of
contents, each tile stands for one section under it and carries its summary (a number, a state). A click shows that
section alone under the row; a second click shows the whole page again, every section in the row's order. A tile can
also *filter* its section (a number tile that counts what it shows: «VMs» shows the protection list with only the VMs).
The active tile glows and says «Open» or «Filter on»; after the click its section is in view (a phone scrolls its head to
the top, sticky, with «◂ All»). `Office.sections()` does all of that — the desk only says which tiles and which sections
there are. A list gets one `Office.filterBar` under its section head — the filter words, maybe an «only …» switch and a
select — and the bar's note line is the one place that says what is filtered («The list shows only: [Empty ×] · 3 of 12
fit — Show all»). What the user chose (a section tile, a corner, a pool, a select) is kept per browser; filter words,
«only …» switches and filter tiles never are — a new visit starts with the whole list. A tile is also a place of the
search with a sub-route (`#/<desk>/<tile>`) that sets it exactly like a click. A desk with two pages (its setup) shows
them as two tabs in its head (`Office.deskHead(desk, {…, pages})`) — two at most: everything else is a section. «UI conventions
in full» below has the whole rule.

A minimal desk with a list of boxes and three tiles — «Boxes» shows the list, «Empty» shows it filtered to the empty
boxes, «Labels» shows a short section of its own (the shape of Mr. Backupsy's protection tiles):

```js
const ID = 'shelf';
const T = Office.scope(ID);
const { el } = Office;
let state = { boxes: [] };
let view = null;
let bar = null;                     // the list's bar: built once per visit, held across renders (it keeps its text and focus)

const boxes = () => state.boxes || [];
const sw = Office.sections({
  id: ID,                           // kept as shelf.tile, routes #/shelf/<tile>, places tile.<tile>
  grid: 'stats',
  default: '',                      // the start tile: '' = the whole page
  tiles: [
    { id: 'boxes', key: 'stat.boxes', section: 'list',
      tile: (a) => Office.stat({ label: T('stat.boxes'), value: String(boxes().length), ...a }) },
    { id: 'empty', key: 'stat.empty', section: 'list', filters: T('stat.empty'),        // a filter tile: never kept
      tile: (a) => Office.stat({ label: T('stat.empty'), value: String(boxes().filter((b) => !b.items).length), ...a }) },
    { id: 'labels', key: 'stat.labels', section: () => labels(),
      tile: (a) => Office.stat({ label: T('stat.labels'), value: String(boxes().filter((b) => b.label).length), ...a }) },
  ],
  sections: { list: () => list() }, // shared by «Boxes» and «Empty»: once on the whole page
});

function listBar() {
  bar = bar || Office.filterBar({ key: 'shelf.list', label: T('list.filter_label'),
    only: { text: T('list.only_labelled') }, onChange: () => sw.render() });
  return bar;
}

function list() {
  const s = el('section', 'section');
  const f = listBar().read();
  s.append(Office.sectionHead(T('list.title'), T('list.sub'), { place: 'list.title' }), bar.el);
  const emptyOnly = sw.active() === 'empty';
  const fits = boxes().filter((b) => (!emptyOnly || !b.items) && (!f.only || b.label)
    && Office.fits(f.words, [b.name, b.label ? T('chip.labelled') : '']));
  fits.forEach((b) => s.appendChild(el('div', 'row', b.name)));
  bar.done(fits.length, boxes().length, { ...sw.note('list'), onlyAvail: boxes().some((b) => b.label) });
  return s;
}

function labels() {
  const s = el('section', 'section');
  s.appendChild(Office.sectionHead(T('labels.title'), T('labels.sub'), { place: 'labels.title' }));
  boxes().filter((b) => b.label).forEach((b) => s.appendChild(el('div', 'row', `${b.name} · ${b.label}`)));
  return s;
}

function render() {
  const { head } = Office.deskHead(Office.desks.get(ID), { bubble: T('bubble') });
  view.replaceChildren(head, sw.el);  // hints (callouts) above the row; nothing of a section outside sw
  sw.render();
}

Office.desk({
  id: ID,
  mount(root, sub) {
    view = root;
    listBar().reset();                // a new visit: no words, no switch
    sw.mount(sub);                    // #/shelf/empty (the search) picks the tile like a click, the address back to #/shelf
    render();
    Office.loadState(ID, {}, (j) => { if (j.ok && j.state) state = j.state; if (view) render(); });
  },
  unmount() { view = null; },
});

Office.places(ID, [
  { kind: 'section', key: 'list.title', route: '#/shelf/boxes' },
  { kind: 'section', key: 'labels.title', route: '#/shelf/labels' },
  ...sw.places(),                     // a kind 'tile' place per tile with a key
]);
```

`places.json` beside it lists the same keys (each in all five `lang/*.json`):

```json
{ "keys": ["labels.title", "list.title", "stat.boxes", "stat.empty", "stat.labels"], "texts": [] }
```

A new tile or list, checked off:

* a tile is a section: it hangs on `Office.sections()` with the section it shows (`section`), a filter tile with
  `filters` (the words of the note line); nothing of a section is drawn outside the switcher, nothing is `hidden`;
* the builder spreads the helper's attributes (`tile: (a) => Office.stat({…, ...a})`) — the click, `aria-pressed`,
  `aria-controls`, `data-filters`, the mark; never a `div` with `role="button"`;
* the desk's filter state comes from `sw.active()` (or `onPick`), the bar's note line from `sw.note('<section>')`; the
  bar's `onChange` draws with `sw.render()`;
* no `scrollIntoView` and no jump of the desk's own — the switcher keeps the row in place and makes the one move (a jump
  a link asks for — to a row, a dialog's error line — carries `/* reveal */` on its line);
* the list's words matched with `Office.fits(f.words, …)` — no folding of the desk's own; `bar.done()` after the rows;
* every tile a place with a sub-route (`sw.places()`, the keys in all five languages and in `places.json`);
* `Office.store` keeps a choice (the section tile, a select's `<key>.pick`), never a filter: `mount()` empties the bar
  with `bar.reset()`;
* `bash tools/ui-clicks.sh --only <desk>` clicks every tile twice (a stub state in `tests/ui/states/` that gives each tile
  something to show) and checks the glow, the section alone and in the window, the whole page when off;
  `bash tools/ui-tiles.sh --only <desk>` makes the before/after pictures (1440 and 390) to look at;
  `php tests/run.php testTilesConvention` reads every desk for the rules above (a desk on the switcher goes into
  `SECTIONS_DESKS` in tests/run.php).
- A switch inside a section that changes a tile's line (hide, sort): call `sw.row()` after the section's redraw — the
  row alone, at once; `sw.render()` would draw the section a second time.

**The schedule tile** (1.78): a desk whose work runs on a schedule says so with ONE tile, the same everywhere —
`Office.scheduleTile(ID, {…})` gives a whole entry of the switcher's `tiles` (id `schedule`, place `tile.schedule`, route
`#/<desk>/schedule`; its section the desk's schedule settings). The value is when it runs next («03:30», «Tomorrow, 03:30»,
a weekday, a date; «due now» once past; «Off» without a line), under it the cron line in words, the last run and how it
ended («Last: 3 hours ago · done» — `last.how` ok | failed | stopped | partly | refused | skipped | running), then the
desk's own lines; alert by default when the last run failed or went partly. Options: `schedule` (officeJobSchedule() as
the state carries it: `enabled`, `custom`, `next`), `every` + `next` for work that goes by itself (the Night Watchman's
rounds — never «Off»), `last`, `sub`, `value` (the desk's words instead of the next run: none set up, paused, nothing
runs them), `alert`, `card` (a `.card` for a row of cards, `chip` its warn label), `key` (the desk's lang key of the
name, default `tile.schedule`, in `places.json`), `section`. `Office.scheduleDialog(ID, {schedule, intro, time, after})`
is the dialog that goes with it for a desk without one of its own (every day at a time / a cron line / not on its own →
`<desk>.schedule {cron}`, read with `cronField()`, set with `officeJobSetSchedule()`). Texts `office.schedule.*`. On it:
Ms. Dustdevil, Ms. Protocolli, Ms. Snapshotini (her plans as a whole, `key: 'plans'`, a card; `#/snapshot/plans` still
lands there), the Night Watchman, Ms. Moverelli (`key: 'schedule'`), and since wave 4 (2026-10-30):
- **Mr. Backupsy** (`key: 'stat.schedule'`) — `overviewTiles()` stays pure: its `schedule` entry carries the tile's options
  (`scheduleOpts()`: his schedule, the last backup and how it ended — `warnings`/`errors` partly, an array stop stopped, a
  backup going on «Running now», a tour none of it —, «A run took about … — done around …» while the next time lies ahead,
  «click to set it» while off, «not scheduled» as the value before the setup; alert while no line runs it), `tileList()`
  hands them to `Office.scheduleTile()`; tests/backuptiles.js reads the options. His «Last backup» tile keeps the rest of
  that run (the missed scheduled backup T25 among it); the section is his own `scheduleSection()` with «Change…».
- **Jack Streamer** (`key: 'schedules'`) — `plansSchedule()`: his two schedules as a whole (the next of either; no cron
  line of its own — a line each: «Lay out: in the joint run, daily at 05:15 · Consolidate: every Sunday at 03:00», laying
  out in Ms. Moverelli's words for the joint run), the newest run a schedule started (`by` schedule or night) and how it
  ended, a run of his going on «Running now»; neither on: «Off», alert. Before his first look only the tile's name (the
  search, a route). `#/jack/plans` (the tile's old id) and the Team Lead's `#/jack/schedule`, `#/jack/gather-schedule`
  land on it; the section «Schedules» stays.


## Adding a language

Copy `public/lang/en.json` to `public/lang/<code>.json` and translate it (set `_meta.name` and `_meta.locale`), and do
the same for each desk's `lang/en.json`. Anything not translated falls back to English (en, de, it, fr and es must
always have the same keys). Plurals use `{"one": …, "other": …}` and whatever categories your language has; dates and
"3 hours ago" come from the browser. Unraid's own labels stay as tokens `⟦Settings⟧` (the English label, exactly as in
`en.json`): the office shows them as Unraid does in the language Unraid runs in, from `public/lang/unraid/<code>.json`
— taken from Unraid's language pack (github.com/unraid/lang-…); a language Unraid runs in without such a file shows
them in English. Details in «Words» below.

## Development

No build step, no dependencies: plain PHP 8.4 (Unraid's own), vanilla JS, one CSS file — one exception (owner's decision D3 of the
USO network concept): the USO network's helper `helper/` is a small Go module, built reproducibly
(`bash helper/build.sh --check`: Go and `tailscale.com` pinned in `go.mod`, `-trimpath -buildvcs=false`, no build id,
`ts_omit_logtail`), checked in CI against the SHA-256 the office pins (`helper/uso-net.sha256` = `USONET_HELPER` in
`agent/lib/usonet.php` = `HELPER_SHA256` in `scripts/usonet.sh`, `testUsoNetPin`) and published by a tag
`uso-net-<version>` as a prerelease of its own (never «latest»). It is never in the package: the agent fetches it only
on *Join*, by the pinned URL (a test server may name another with `USONET_URL="…"` in the plugin's .cfg — the
SHA-256 is checked either way). A new helper = a new `Version` in `helper/main.go`, a new pin, a new office version. Work in a git clone and put it
into the installed plugin with `bash plugin/dev-sync.sh` on the host: it copies the working copy into the plugin in RAM —
live until the next reboot or plugin update; the page reads its files on every request, and the agent restarts itself
(after `php -l`) when one of its files changes ("Agent code changed" in `data/agent.log`). While a backup run is
active, `backup/` is left alone.

* **Agent log:** `data/agent.log` (also under *⋯ → Agent log*).
* **Running the agent by hand:** stop the service
  (`bash /usr/local/emhttp/plugins/unraid-secretary-office/scripts/agent.sh stop`), then
  `php /usr/local/emhttp/plugins/unraid-secretary-office/agent/agent.php run` — never two agents.
* **Tests:** on an Unraid host, `php tests/run.php` in a copy of the clone — must end with 0 failed. Parts `logic`,
  `strings`, `hardening`, or single tests by name (`php tests/run.php testStrings`). They use the clone's `data/` and
  `public/`, a RAM folder of their own and stand-ins for zfs, docker, ssh and Kopia — never the plugin's data folder,
  never the live agent. Several tests run side by side in as many worker processes as the host has CPUs (`--jobs N`;
  `--jobs 1`: one process, test after test, as before): each worker its own temp folder (TMPDIR) and data folder, the
  longest tests first, one sum; a test that must not share the host goes into `TESTS_ALONE` (with why). PHP syntax with `php -l`, shell with `bash -n`; JS syntax goes through `osascript -l JavaScript`
  (CLAUDE.md, «Checklist for a change») — Node is needed only for the browser tools below.
* **PHPStan:** `bash tools/phpstan.sh` on the Mac (bash, curl, php 8.4; ≈ 1 min, then seconds from its cache; not on an
  Unraid host — its PHP lacks the phar and tokenizer extensions) — static analysis of
  `agent/`, `src/`, `public/*.php` and `tests/run.php` at the level in `phpstan.neon`. It fetches one pinned
  `phpstan.phar` (its SHA-256 checked) into `~/.cache/uso-phpstan/` — no composer, no `vendor/`, never in the package.
  `tools/phpstan-bootstrap.php` names the constants the office defines at runtime from a call (`RUN_DIR`, `OFFICE_DIR` …;
  a new one goes there and into `dynamicConstantNames`). `phpstan-baseline.neon` holds what was there when it came (false
  positives, loose array shapes): it must end with no finding — a new one is fixed, not added. Regenerate the baseline
  (`bash tools/phpstan.sh --generate-baseline`) only to drop entries a change made obsolete (PHPStan names them as
  «Ignored error pattern … was not matched»), never to swallow a new finding unread. The Action
  `.github/workflows/phpstan.yml` runs the same on every push to main and every pull request.
* **Click test:** `bash tools/ui-clicks.sh` on the Mac (node, playwright-core and a Chrome; a headless browser with a
  throwaway profile, never one with your sign-ins) builds every desk page from the clone's files with stub states
  (`tests/ui/`) and clicks every section, row, group and tile that opens or closes — both themes, 1440 and 375 px; it
  must stay as clicked, no console error, no horizontal scrolling. ≈ 2 min, exit ≠ 0 on any fault; `--only <route>,…`.
* **Screenshots:** `bash tools/ui-shots.sh` — the same harness with invented family data (`tests/ui/demo/`, never a
  real server's names) inside Unraid's look; `--moments` makes the product page's moments (black, 1280 px, de/en) with
  a contact sheet, `--moments --themes black,white` each of them in Unraid's black and white theme. The README's
  and the guide's pictures in `docs/screenshots/` are the English moments (the team picture `team-*.webp` comes from the product page), `<name>-dark.png` and `<name>-light.png` in a `<picture>`
  that follows the reader's theme (the names without a theme are the dark ones, for the Community Applications listing).
* **Reports to the makers** (*⋯ → Report a problem or a wish…*): the inbox is `OFFICE_FEEDBACK_URL` in
  `src/place.php` (shared by the web side and the agent; `''` hides the feature), a Cloudflare Worker in the maintainer's private
  repository (`feedback/`, its SETUP.md has the request's exact shape) that opens an issue in
  a private inbox repository. To test against a Worker of your own (e.g. `wrangler dev` on your machine) put
  `FEEDBACK_URL="http://<host>:<port>"` into `/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cfg`
  (scheme, host and port only; read at every send, no restart) and remove the line afterwards. The dialog's other ways:
  `OFFICE_ISSUES_URL` and `OFFICE_FORUM_URL` (`''` = not shown) in `src/bootstrap.php`. **The makers' news** (2026-11-22):
  the Team Lead's tick starts `php agent.php job report-watch` through atd when `reportWatchDue()` says so — ONE
  `GET /api/status` for the whole office at most every 6 hours (`watched` in reports.json), for the reports not done and
  not older than 30 days; what changed (answered, a public issue, done) is told once (`told` per report, seeded silently
  for older ones) by `officeNotify()` (caretaker, `report_answer`, normal); the notice links `#/reports` (the dialog at
  «Your reports»). Tests: `testReportWatch`. Tests: `testReport` (scrubber,
  label map, a stand-in inbox with `php -S`), `testReportDialog` (node). **Unraid's diagnostics** (a tick in the dialog,
  never pre-ticked or remembered): the preview runs `/usr/local/sbin/diagnostics <zip>` — exactly Tools → Diagnostics
  with «Anonymize» (never `-a`) — through atd into RAM (`office.report_diag` polled; a sleeping disk refuses without the
  user's «wake»; Unraid's copy in `/boot/logs` removed). In the same atd job the office's own pass
  (`php agent.php job report-diag-scrub <folder>`, `reportDiagScrub()`): every text file and file name of the zip through
  the scrubber's names (shares — also Unraid's masks `F-----------e` —, pools and their further devices `hive2` →
  `‹pool-1›-2`, users, the Connect account, the server's name and domains, devices, `/mnt` paths below a share, secrets,
  mails, public addresses; local IPs and disk serials stay, binary files untouched) into `<name>.clean.zip` in RAM,
  Unraid's zip deleted; a failed pass (`scrub.json`) is `failed {why: scrub}` and never sent. After the report the clean
  zip goes to `<inbox>/api/diag` (headers X-Office, X-Rid) — the inbox keeps it at most 10 days behind an unguessable link
  in the private issue; an older or switched-off inbox answers 404/`off` and the report stands. What stays (local IPs,
  serials, the rest of the logs) the dialog says. Tests: `testReportDiagnostics`, `testReportDiagScrub`, `testReportSlots`,
  `testReportDialogDiagnostics`.
* **The package:** `bash plugin/build.sh <office-version>` builds `dist/unraid-secretary-office-<date>.txz` and
  `dist/unraid-secretary-office.plg`; it refuses when `OFFICE_VERSION` (src/bootstrap.php) and `AGENT_VERSION`
  (agent/agent.php) don't match the version. The plugin's own version is a date (Unraid compares with `strcmp`).
* **A release** is a tag `v<version>` on `main` with English notes for users; publishing it runs
  `.github/workflows/plugin.yml`, which builds and attaches the `.plg` and the `.txz`. Maintainers make it with
  `tools/release.sh <version> --dry`, then without `--dry` — bump, build, then side by side the click test (a red page
  gets one retry: green alone = «flaky», named), the scenarios of the touched desks on Tower (tools/scenarios/README.md
  «Before a release and every week») and the suite on a test server; a step green in an earlier run of the same version
  with the same inputs is taken from its state file, not run again (`--fresh` runs all; the table in its head); then the test «server dead» when backup, restore or what all desks share changed
  (tools/scenarios/README.md «Server dead»; from 2.0.0 on also with the copies on a USB disk, encrypted and plain; a passed run with the same inputs is taken); then
  the commit, `gh release create`, the Action, the release's assets, then the servers one after another (the partner
  test server as the canary, watched 5 min, then the test server, then the main one), stopping at the first red step
  (a red build, click test, scenario, suite or «server dead», or Ctrl-C before the commit, puts the version lines back). `--no-main` stops
  before the main server, `--servers-only` does only the server part of a release that is out already. If the
  release's Action run fails, run it by hand for the tag — `gh workflow run plugin.yml -f tag=v<version>` — and go on
  with `--servers-only` once it is green. The checklist around it is the release playbook (`release-playbook.md` in the
  maintainers' notes). The engine's own version lives in
  `backup.sh`, `setup.sh`, `lib/common.sh` and `backup/README.md`.

## Monitoring

Once a minute the agent writes the office's numbers as small text files to `/mnt/addons/UnraidSecretaryOffice/metrics`
(RAM): `uso_<desk>.prom` per hired desk that reports any, plus `uso_office.prom`, all together at most 48 KB (the
families with the most series go first, counted in `uso_metrics_dropped_families`). That folder lies on a small RAM file
system that is not the office's alone (with Unassigned Devices its 1 MB tmpfs, where the backup engine makes its mount
points too), so before each write the agent looks at the room there and keeps at least 256 KB free (`METRICS_ROOM_FLOOR`):
with less, families go in the same order; with too little for even its own file it writes none (and removes its files).
Each is said once in the agent log («Metrics: over 48 KB — left out …», «Metrics: only … KB free in …»), and the Team
Lead says it where a Node Exporter or Prometheus runs (`metrics_room`, `metrics_size`). A Node Exporter's textfile
collector serves them along with its own. What is there: Mr. Backupsy's last run (when it ended, how it went,
downtime, duration, Kopia sources, package sizes), the last one that went well, a run going on, runs skipped because
the engine was busy; Ms. Snapshotini's snapshots per pool and her plans; the Team Lead's open points; Mr. Restori's
last drill; the Night Watchman's findings and the data flow (bytes per file service, written per ZFS share, the
router's lines per sender); Ms. Protocolli's last tour, MediaCache and Ms. Dustdevil's storeroom; Fanboy's zones (the
warmest place, the level), his fans' speeds, who steers and his alarm — all named `uso_…`.

[`monitoring/grafana-dashboard.json`](../monitoring/grafana-dashboard.json) is a ready dashboard (Grafana:
*Dashboards → New → Import*, choose the Prometheus data source); the Consultant provisions it when he installs
Grafana. Where a Node Exporter or Prometheus runs, the Team Lead follows the chain: the numbers are fresh, the Node
Exporter reads their folder, Prometheus answers and fetches the Node Exporter. A desk adds its own families with
`'metrics' => fn (): array => [...]` (`agent/lib/metrics.php`): state files only, like `tick`; renaming a metric means
changing the dashboard too. Change Grafana's default admin/admin before it can be reached from outside.

## Notifications in detail

Everything goes through `officeNotify()` (agent/lib/house.php) as the event *Unraid Secretary Office*; `warning` for
something to fix, `alert` only when something is at risk now. Line breaks in `notify -m` are a literal `\n`; never a real
newline in `-d`.

**The notification centre** (the Team Lead's tiles «Notification centre», «Waiting for the summary», «Notification history») is ONE gate in front of every sender of the office's own (never Unraid's or another plugin's: nothing reads
or filters a notification the office didn't send; Unraid's notification settings are only read): `officeNotify()`
(the agent, its jobs, the night shift), the engine's `ub_notify()` and `agent.sh tell` ask the same decision — send now ·
hold for the summary · count only. PHP side `agent/lib/notifycenter.php`, bash side `backup/lib/notifygate.sh` (sourced
by the engine and agent.sh; `testNotifyCenter` runs both over the same cases and compares the numbers). The desks send
as before and only name themselves and the event (`officeNotify(…, $link, 'jack', 'run_failed')`, the engine's `ub_tell`
code, `TELL_EVENT`). Files: the settings `data/office/notify.json` (tolerant; the page writes them through the agent:
`caretaker.notify_save|notify_silent|notify_test`, his part `notify`); the senders' copy `RUN_DIR/notify.cfg` key=value
(and on the flash for a night shift after a reboot; none = everything goes, as before); the flood guard's lines
`RUN_DIR/notify-guard` read and written only under the flock of `notify.second`; each decision a JSON in
`RUN_DIR/notify-in/`, folded once a minute by the agent into `data/office/notify-held.json` (its RAM copy for the night
shift) and `data/office/notify-log.json` (30 days). Alerts are never held and never folded into «the same» (the truth
review T01): an alert's key also covers its description, and only the very same alert within `NOTIFY_ALERT_SAME` (60 s)
is counted — except a backup run's failure (`OFFICE_NOTIFY_FAIL_SAME`: backup `failed`/`refused`, engine 2.80): the very
same one again within `NOTIFY_FAILED_SAME` (20 h), no success between, is counted with how many times (`times`, in every
sender's drop — `officeNotifyDrop()`, `ung_drop` — and the history entry; the Team Lead's chip says the 20 h and the
count, `nc.tip.failed_same`); another cause always goes. Held only while the agent's heartbeat is fresh (else it goes now). The summary goes from the agent's minute or the night shift's loop (RAM only; its summary is a
decision that covers what it sent). A new sender passes its desk and event; a new success or resolving event goes into
`OFFICE_NOTIFY_SUCCESS` / `OFFICE_NOTIFY_RESOLVES` and `ung_is_success` / `ung_resolves` alike. The Team Lead's and the
Night Watchman's old switches and the engine's `notify_success` no longer decide (kept for an older version; migration
step `notify-center`). The office's texts come in the language the office was
last used in (`data/office/lang.json`; until then Unraid's), Unraid's menus in them in Unraid's language; the engine
and the plugin's look at the agent write English.

* **Mr. Backupsy** (the engine): a run failed or ended with errors (alert) or warnings (warning), or went well (normal,
  «successes too» at the Team Lead's); a VM not resumed or started, a container not started, Nextcloud stuck in
  maintenance mode (alert); maintenance mode already on, space running out, Kopia incomplete, an aborted run repaired,
  a run skipped because the engine was busy (warning); a new folder that stays local until you decide (normal, once
  per folder); a run the array stop ended (normal) and what it left stopped brought back after the array start
  (normal); a partner office that got nothing or not all of a run — unreachable, its array stopped, a refusal, a
  failed transfer — said in that same run, no nights of grace (part of the run's warning, and in his bubble); a share left out 7 nights in a row because its pool slept (warning, once).
  A run's warning or error names its coded items (engine 2.83, `ub_run_items`): the description «{counts}: {items}.
  {summary}» (`notify.warnings_items`/`errors_items`) — errors first, three in short words (`notify_item.<code>` ×5, one
  for every code `warn_code`/`err_code` can say; none: the first sentence of `warn_code.<code>`), «and n more»
  (`notify.items_more`), never a bare code —, the long text each item in the page's words (`warn_code.<code>`). A new
  coded warning needs both texts (`testBackupNotifyItems`).
* **Ms. Snapshotini:** a schedule had problems (warning); a schedule's target is gone — once per target (warning).
* **Jack Streamer:** a real MediaCache or gather run failed or had problems (warning) — reports and dry runs stay quiet.
* **Ms. Moverelli:** a real Smart Mover run failed or had problems (warning); one stopped because Unraid's mover started
  (normal) — lists, dry runs and a stop asked on her page stay quiet.
* **Mr. Restori:** a drill couldn't prove that everything comes back (warning), once per drill; a restore or drill without
  a sign of life for 30 minutes (warning), once per job.
* **Ms. Protocolli:** /var/log is 90 % full (warning) — which file fills it, with what, who is behind it; once, again only
  after it was below 80 %.
* **The Team Lead:** something new under *Still to do* that stayed for half an hour (warning), once — again only if it
  was solved and came back. He looks every 30 minutes, also with the office closed.
  A notification Unraid didn't take is tried again at the next tours, three times in all.
  A partner office silent for 6 hours (warning), once per silence and again every 24 hours.
* **The Night Watchman:** every new entry of his watch book that matters (warning), per kind at most once an hour —
  also from the night shift (the watch book keeps them). One Unraid didn't take is tried at the next rounds, three times in all.
* **The plugin:** the agent hasn't checked in for 10 minutes while the array runs (alert), and once it is back
  (normal).

## Partner offices inside

Two offices are **partners**: each keeps copies of the other's ZFS snapshots with a retention and quota of its own; the
sender can never delete them there. No master, no automatic failover. **Pairing** is at the Team Lead: *Add a
partner…* gives a block to paste at the other office, its *Accept a partner…* answers with a block and a **safety
code** — the same code on both pages means nobody changed a block on its way; no block carries a secret. The partner
then writes one line into `authorized_keys`: a key that can only reach the office's **door** (`restrict`, `from=` the
partner's address, a forced command — `agent/partner-door.php`): it may receive into its own datasets, list and send
back its own copies and say how the office is; it can't browse the server, run a command or delete the history kept of
its copies. The door's verbs (the head of `agent/partner-door.php`): `ping`, `status`, `quota`, `list <unit>` (the snapshots
kept of that unit), `list` alone, `resume`, `recv`, `offer` (an older sender's), `send-back`. Since 1.75 the bare `list`
answers `{"ok":true,"units":[…]}`, the units the caller may read now: a pair's are every unit received of it
(`received/<id>.json`); a restore ticket's are what its pair holds now plus the units it was given for, so a unit that
arrived after the ticket was written comes along (the ticket's own `units` stay as written). An older door refuses the
bare form as malformed; the caller keeps to what it knew (Mr. Restori's look: the ticket's units).
The way is always SSH; the copies at the partner are plain (for a friend, Kopia is the encrypted way).
Units are datasets only: a share that is a dataset of its own, a VM with one, the backup place. **The Team Lead only
pairs**: the receiver's consent is the pairing — its rules (pool, quota, retention, wake) at *Accept a
partner…*, its door takes any unit of the pair up to the quota, at any time; what a server sends is the level
*local + partner* per share and VM in Mr. Backupsy's setup (settings.ini `partner = <id>`). **The backup place goes along**
(2.0.1, `placeFollow()` in his desk.js): the first unit for a partner sets `partner_place` in the draft when the place can travel,
seen in the setup and in the review. «Stays here» is kept per partner (`declined.json`, the place's key: a list of ids, the shape
2.0.0 wrote) and stored with Apply (`place_local`) once the engine wrote the settings (`backupPlaceLocalSettle()`: a refused Apply leaves
nothing), never by the click (`setup.placeWords` until then): one more
unit is no new question, a new partner is one, a pair made anew carries it over (`plan.partner_now`). The whole share goes, so a
share that holds other things (`place_other`) is only proposed. Saved settings are never changed: `place_home`
(`backupPlaceHome()`) is the overview's line, with the reason when the place can't travel (put to rest per partner: `notice|place_cannot`). An app is «at the
partner» only where its package is (its `inside` folders of a unit there, or the place): else `partners_data`. The receiver's
Mr. Restori reads the newest moment of a kept place (`rspPeekPlace()`) and names per database folder without a package what the
place holds of it (`units[].bare`). A unit the receiver never
saw before is chipped «new» on its card; one nothing came of for 30 days «no longer comes» (Ms. Dustdevil offers to put
it away — never one on its way: the door receiving it, or never received yet and its dataset younger than 30 days,
`clPartnerUnitUnderway()`; a first transfer that never finished for longer is listed). Every 15 minutes each office asks its partners how they are; a partner office up to 1.59 keeps only what its
Team Lead agreed to, so the mutual watch offers it the units through its door until it is updated.

**What a copy lacks** (2.0.2, RT1): a dataset inside a unit doesn't travel. The one source is what the engine sent: `partner.left_out` of
the runs → `backupPartnerRun()` `left` → `backupTruth()` `partner[id][unit].left` (a later failed try changes nothing) → `lacks` beside
`partners` in every protection note (`backupProtectionTruth()`, `Office.backupChip`: never green, on every desk), the run's row, the tiles,
the count in all, Mr. Restori's unit row. Never guessed from names. The run that first goes without one is «with warnings» (engine
2.99.10, `partner_left`, once per dataset and partner), later ones are ok with the folder named; the overview's callout
(`partner_left`, `backupPartnerLeft()`) stays until «I know, thanks» (`notice|partner_left` in declined.json, a list of
`<pair>|<share>/<folder>`), a new one speaks up again. In the setup by the draft (`unitLeft()`, from the plan's `children`): before, a
share put onto its first partner said nothing until the next plan. Local snapshots, Kopia (mounted with the share) and the
unencrypted USB copies (`files_holes`) hold such datasets. **How full it is** (M11): `partners[].space` = the partner's own last word
(`backupPartnerSpace()`), always with its time; the Team Lead asks anew within a minute after a run that sent
(`caretakerPartnersSent()`). **Kopia's cache** on its way (F26): `backupKopiaCache()`, one `du` on an awake place per run, in a job of its own
(`backup-kopia-cache` → RUN_DIR, marker `cache.open`: the array stop ends it and its `du`), never in the agent.

**Kopia's own keys** (2.1.2, J1; `agent/lib/kopiakeys.php`): `repository.config` and `*.kopia-password` lie in Kopia's config folder, usually a plain
folder of `appdata`. `zfs send` knows no rules, so they went to a partner readable, and up to 2.1.1 the setup said the folder is never backed up. No change of
the engine: what stays here is a dataset of its own. **Looked for by what lies there**, not by where Kopia's container points: `kopiaKeysSearch()` finds both file
names in every share that goes (`kopiaKeysShares()`), on its awake pools and disks, 4 levels deep (the storeroom 8), never in `.zfs`, at most 2 minutes a search - so also a folder from
before a move, a `.before-dataset-…`, a removed or second Kopia, with Docker off. Deeper ones are known from the mounts of every Kopia container (`kopiaKeysFind()`, its
`--config-file` before `KOPIA_CONFIG_PATH`), then looked at one by one until their files are gone (`kopiaKeysDeep()`). The words claim no more than that: «found no keys …», with
the depth in the chip's hint and the setup's help. The way back stands in Kopia's own row (`keysTarget(plan, true)`; `mfKopiaOwner()` tells the job whose folder it is). The template: names of variables and arguments with a value (`kopiaKeysNames()`), from
the container and from every Kopia template on the flash (`kopiaKeysTemplates()`). **Nothing is over or safe unless all of it was looked at** (`sure`, `looked`, `env_sure`):
a sleeping pool, Docker off or a search out of time leave what was found before (`DATA_DIR/backup/kopia-keys.json`) and the page says «not known».
**The look is a job of its own**, after the pattern of `backup-kopia-cache`: `backup-kopia-keys` (`kopiaKeysJob()`, atd) looks (`kopiaKeysLook()`) and is the only writer of
that file; `backupScan()`, the setup and the Night Watchman only read it against the settings as they stand (`kopiaKeysKept()`) and touch no disk. `kopiaKeysDue()` says when:
once a day, after a run, when what goes or its datasets changed, after one of Ms. Dustdevil's purges, when Docker answers again or the disks it waited for are awake, when
somebody opens the setup (not twice in 10 minutes); never while the engine holds its lock. The job looks at that lock itself, right before it begins, and takes `RUN_DIR/keys.lock`
(one look at a time); can it not begin, it leaves `RUN_DIR/keys.waits` and the agent's tick hands it over once more when the way is free (`kopiaKeysWaited()`). Asked for twice, the second finds nothing due. **«Make it
a dataset of its own…» and the way back** end with it (`rsDatasetTold()` in `rsJob()`): the engine is told while the job still holds its lock (`kopiaKeysMade()`, from the last look and the datasets as they are now), so a
run right after it is right before anybody looked; then the look is asked for. A share out of time is noted with its day (`looks`) and left alone for it. `find` runs
in `poolRead()` with the marker `RUN_DIR/keys.open`, so the array stop ends it like the cache's `du`; then nothing is written. The Night Watchman asks for no look. Mr. Backupsy's let-go
keeps the file, as it keeps what «I know, thanks» was said to: both belong to settings.ini. **Compose** (`kopiaKeysStacks()`): a container that is away while its stack's files are there
(Compose Manager's folder, or the files its labels named) is still Kopia; names with a value in the compose file, its env files and the stack's `.env` count, never the value; a variable
nobody here knows: not known. Each way by itself (`ways`, `keysKnown()`: «I know, thanks» holds for that one). `sent` in the same file: where a transfer really brought them (`backupTruth()` `arrived`,
whatever newer tries did) and since when they no longer go; «change the keys, let the old copies be deleted» (`kopiaKeysPast()`) waits for a run that began
after that and arrived. A pair made anew is the same partner by its name; two that are both paired stay two. All of this share by share (`unsure`): one nobody could look at holds up no other. A way over for certain
leaves «I know, thanks» too (`kopiaKeysKnown()`). Kopia's own folder as a dataset stays here on purpose (`kopiaKeysStays()`; not a dataset it only lies in): `backupTruth()` `left`
names it like anything a partner lacks, and so do Mr. Restori and Dr. Hippocrash; only the callout (`backupPartnerLeft()` `$stays`) and the setup's chip leave it out, and `kopiaKeysEngine()` puts it into the engine's `state/partner-left.json`, where the engine notes what it said once - so the next run doesn't end «with warnings» for it
(the lock looked at before reading and right before writing, the file compared: a run's newer note is never overwritten). USB disks of plain
files follow the share's rules, or an app's own source and its rules; `/<kopia>/` doesn't fit the other folders' names; the setup judges them by the draft (`keysOnDisk()`). The Night Watchman adds a line to `partner_friend`; its signature names the
ways; they are kept with «I know, thanks» too (`parts`), so fewer of them is no news (`watchmanPostureLess()`). Files are looked for by name, never read, never on a sleeping disk.

The nightly sending is the engine's phase `partner` (backup/README.md, «Partner offices»). Since 1.72 (engine 2.73) a
run may send several datasets of one partner side by side, but only while that clearly moves more: one first, one more
while the total rate rises by more than 15 %, up to 4 and what the partner's door says it takes (`ping` → `streams`; an
older door says nothing: one). The door receives up to `DOOR_RECV_STREAMS` units of a pair at once — the pair's lock
shared (a send-back takes it alone), each unit's lock alone (never one unit twice), a slot each; the parents, the count
of units (the ones on their way included) and `received/<id>.json` under the pair's write lock. **The base** of an
incremental stream is a snapshot the copy has not changed since (ZFS takes it onto the most recent one, or an older one
with nothing written after it): the engine asks `list` (as the door lists it, each with its `guid`; never sorted
there) and builds on the newest of its own the partner has too — or, when the partner has a newer one that is gone
here, on the bookmark of the last one sent when it is that one; else it offers the common one all the same and sends
whole in the same run when the copy can't take it (`base_not_newest`; the door then puts its copy aside) — but only
when the partner's quota has room for a new copy beside that one (`pu_whole_room`: asked with `quota`; what it takes is
the larger of zfs's estimate and the snapshot's own `referenced`, capped by the `referenced` of the partner's newest;
else `no_room`, nothing sent, the copy stays; in doubt it is sent). An interrupted transfer whose snapshot is gone here
(`pu_snap_gone`) is let go and the unit sent anew. The door looks before a byte is read (`written@<from>` 0, else
`base_not_newest`) and never rolls back: a copy that holds anything beyond its most recent snapshot is `copy_changed`,
its log names the one command that discards it — HARDENING.md. **Bringing it back:** Mr.
Restori's tile *At <partner>* lists per unit the partner's snapshots — and, 2.0.2, those of the door's **earlier copies**
(`<unit>.old-<stamp>`, put aside by a whole send, e.g. the first after a loss here): the bare `list` names them (`aside`
[{unit, stamp, time, bytes}], also to a ticket, for its units), `list` and `send-back` take `<unit>.old-<stamp>` as their unit
(`PARTNER_OLD_UNIT_RE`; no other verb does). They are foreign data (`partnerOldList()`), kept in held.json as `old` (null: the door
doesn't say; a pair's door is asked only from 1.75 on, by its last ping), a pull carries the stamp (`old` in the request, the step and
the journal; only one the last look named), never a dataset's name; *Bring back…* pulls one through the door into a
new dataset beside the original, mounted read-only for his restores; an interrupted pull continues; *Remove what was
pulled…* destroys exactly that dataset. **When a server is gone**, a new one starts at the Team Lead with *Start from
a partner's copy…*; the partner answers with a **ticket** — a door line for 7 days that only lists and sends back the
gone server's copies — and Mr. Restori's *Onto a new server* pulls the backup place first, then the shares and VMs.
The Night Watchman knows the door's line and its refusals, Ms. Snapshotini deletes single snapshots of a partner's copies only on the user's tick and never renames or holds them, Ms.
Dustdevil puts away what an ended partnership left (Ms. Snapshotini's panel and dataset head of such a copy link to her room
«What partners left», `cleanupWay()`; she not hired: to the Team Lead), Ms. Protocolli reads the door's log. The security of the door:
[HARDENING.md](../HARDENING.md).

**Pairing anew:** the accept and finish looks name the pairs of the same address or server key
(`partnerKnownAs()`); `replace` in the do step ends those after the new pair is stored (`partnerReplace()`: their
`uso-partner:` line and the `uso-ticket:` lines of tickets given for them out, key and known_hosts off the flash, the
record whole into `data/partner/replaced.json` and into `ended.json`; `received/<id>.json`, the datasets and the copies
there never touched). A pair not heard since a newer one of the same partner was made (`partnerSupersededBy()`) is not
told as silent; the Team Lead's check says `partner_superseded`, its card `partner_replace`. **A gone partner of
namesakes:** the engine names partners by id and hands a gone pair's units to the first pair of its address or key, or
to the only pair of its name (`partner_anew_match`); when several pairs this office sends to carry the name,
`partnerAnewChoice()` lists them, the setup's plan carries `partner_choose` (`backupPlanPartnerChoice()`), the page
asks which (or none), puts that id into the units' partner lists and holds Apply until each is chosen — the decisions
carry the id, which the engine keeps as it is paired.

## The USO network (the office's own Tailscale node)

Underneath the partner offices only (concept `uso-partner-tunnel`, owner's decisions D1–D10). The pairing
doesn't change — blocks, safety code, the door line with its `from=`, keys, the door: two or more offices join one tailnet
as tagged devices (`tag:uso`) and pair over the node's 100.x address like over any other network.

* **The host side** (`plugin/scripts/usonet.sh check|stop|leave|status`): the namespace `uso-net` holds only the helper's
  device `uso0` (the node's addresses, routes to `100.64.0.0/10` and `fd7a:115c:a1e0::/48` only) and the office's own
  sshd on those addresses, port `PORTSSH` — Unraid's `/usr/sbin/sshd` started as `uso-sshd` (a link: Unraid's `rc.sshd`
  stops sshd by name and counts it by path, never this one), Unraid's ed25519 host key (what partners pinned),
  `AuthorizedKeysFile none`, `AuthorizedKeysCommand scripts/usonet-keys.sh` (only `uso-partner:`/`uso-ticket:` lines of
  Unraid's authorized_keys, as written), forced commands only. The helper's device is born inside the namespace (tsnet
  with a TUN of its own, `setns` while it is opened), so sshd there sees each partner's real tailnet address and `from=`
  holds as written; its UDP (41642, not the user's Tailscale's 41641) and control traffic leave the normal way. `check`
  runs every minute from `usonet.cron` (independent of the array), at `agent.sh start` and after a join; the helper is
  checked by its pinned SHA-256 on the flash and again in RAM before every start; nothing is opened under `/mnt`.
* **The office's side** (`agent/lib/usonet.php`): the Team Lead's `usonet_join` (the auth key a secret — RAM inbox, then
  `usonet/authkey` 0600 on the flash only until the node is in; `OFFICE_SECRET_ACTIONS`), `usonet_leave`, `usonet_look`;
  their atd jobs (fetch and check, start, wait ≤ 90 s; a failed join leaves nothing); `usonetPublic()` (his state's
  `usonet`, never a key); `usonetChecks()` (tagged, only `tag:uso` peers — the tailnet's policy, shown and never edited
  —, the helper pinned and running, contact).
* **The one rule the partner code asks:** a pair whose address is a peer of this node (the node's own peer list in
  `RUN_DIR/usonet/status.json` — never the 100.64/10 range, which the user's own tailnet uses too) is called from inside
  the namespace: `partnerSshArgs()` → `usonetWrap()`, the engine's `partner_ssh_cmd` → `usonet_peer` (2.71). Not joined:
  as before. `partnerMyAddresses()` lists the node's IPv4 («USO network» in the picker; never a tailnet's fd7a).
* **Pairing over it is a pick**: both dialogs get `usonet` from `partnerUsonet()` — in the
  network, «Add a partner…» lists the online USO peers (`usonetPeersToPick()`, one radio, the pick only names the partner
  in the log and the texts) and gives this server's own USO IPv4 and door port without a choice (the old picker folded
  under «Another address…», the WireGuard hint only outside the network); «Accept a partner…» takes them by itself when
  the block's address is a peer of the node or of a tailnet's range (`usonetAddressRange()`; not in the network: a
  callout to join first). The trust question is gone — one sentence, every new pair `trust: 'mine'` (`partnerTrustFrom()`,
  an explicit value still taken); the blocks carry `trust` as before, so 1.71.0 reads them. The protocol, the door and
  pairs.json are unchanged.
* **The address is the USO one:** in the network (or joining) `myAddress()` gives the USO address, waits with the wave and the button off
  while it isn't known, the fold is the only other way and says so (`other: true`); `partnerAddressChosen()` refuses
  anything else (`partner_address_usonet` — an old page; `partner_usonet_wait`). A block from outside the network is
  said; the online peer of the partner's name (`usonetPeerNamed()`, `usonetNodeName()` of the block's name) is offered
  and taken with `their_address` (pair, known_hosts, from=). *Change the address…* (`partner_address` try/look/save,
  job `partner-address`): the new address looked at first — the pair's pinned host keys there (a door saying no counts
  as found), then pairs.json, known_hosts and the door line's from= (only in exactly its shape); its record stays in
  RAM (`address-<id>.json`, «saved») and the Night Watchman takes that from= change as the office's own
  (`partnerLookMoved()`, `watchmanPartnerMovedLine()`). The card: `usonet_match` (the partner online elsewhere in the
  network — outside it, or an earlier node of it). The run takes the address from pairs.json (engine 2.72
  `partner_addr`), so no Apply is needed; Mr. Backupsy's Apply list doesn't count it as a change. The restore tickets the same way: *Start from a
  partner's copy…* and *Hand … to a new server…* give `myAddress()` and the agent's `partnerAddressChosen()` guard; a
  BLOCK-N from outside the network is said, the new server's USO address offered (`their_address`, `line_match`); *Paste
  the ticket* says to join when the holder gave a USO address. Tests: `testPartnerAddress`, `testWatchmanPartner`, ui-clicks
  «pair address».
* **Several nodes of one name** (each leave and join anew leaves a node behind — the leave logs the node out, but
  Tailscale keeps the machine listed, expired, until it is removed in its console, Headscale never expires a tagged one,
  and an old node may even stay «online»): one rule everywhere a peer is matched by
  name — the add picker, the accept offer (`usonetPeerNamed()`), *Change the address…* and the card — the live node
  (`usonetNodeRank()`: online, then answered the office's probe lately, then direct, then seen last; `usonetProbe()`
  pings every online node of a name listed twice, `usonet.sh probe` marks an answer in `RUN_DIR/usonet/probe/<ip>.ok`).
  The pair's hint (`partnerUsonetMatch()`) never shows while the pair answers at its stored address. The card lists each
  name once, its earlier nodes (and this server's own) folded and faded with how to remove them in the console; the
  office never removes one itself (that would need a key to the tailnet's API).
* **The card while it is busy:** the job's mark (`usonetJob()`: what, start, step, the job's pid — a dead job is seen and
  ends as `job_gone`) gives the page the wave, the step and the time; after `USONET_SLOW_AFTER` the logs' last lines
  (`usonetLogTail()`, scrubbed; a failed join keeps them in join.json since its leave takes the logs). The page's
  `netWatch()` only arms one look (every 4 s while joining/leaving/starting/down/no_contact) and never renders (that would
  recurse); `netTook()` renders. His kept state follows the network between tours
  (`caretakerUsonetFollow()`, every 5 s, only the `usonet` key); the page draws the newer of its own last look and the kept
  state. A relayed peer gets three pings in the background (`usonetProbe()`, once per 3 min) so the path goes direct — the
  relay chip is plain, never a warning. Live check: `tools/ui-clicks.mjs` «USO network card».
* **Files:** `/boot/config/plugins/unraid-secretary-office/usonet/` (usonet.cfg, the helper, `state/` — the node's key,
  written at its login), `…/usonet.cron`; RAM `RUN_DIR/usonet/` (status.json every 10–30 s, logs, sshd_config) and
  `/usr/local/lib/unraid-secretary-office/` (the helper's and sshd's runnable copies). `usonet.sh leave` (the page's
  *Leave*, the `.plg`'s remove) logs the node out and removes all of them; `agent.sh release` (array stop) leaves the
  network up — a partner's ping reaches the door with the array stopped.
* **Tests:** `testUsoNetPin`, `testUsoNetRule`, `testUsoNetStatus`, `testUsoNetKeys`, `testUsoNetScript`, `testUsoNetJoin`,
  `testPlgRemove`; scenarios `caretaker-un-*` (tools/scenarios).

## The network

The Night Watchman can read what a router says about this server — UniFi gateways and MikroTik routers (RouterOS 7). The office never listens
itself: the router sends its log to Unraid's own syslog server (*Settings → Network Services → Syslog Server*, one file
per sender in a share of its own on a pool that never sleeps), and he reads those files each round — never while the
array is stopped, never a disk woken, nothing written there, no router password, never a word to the router. The
Consultant shows the setting and the router's side. Only what concerns this server becomes an entry in the group *The
network*: a new sender, a device never seen on the LAN, someone using the server's name or address with another MAC, a
router or VPN login not seen before, a change to the firewall, NAT or port forwarding, intrusion detections against this
server or from it, the router's log going silent — and from a MikroTik bursts of failed router logins, a port losing
its link (told when it flaps), the internet away (told when long) and a restart without proper shutdown (with the
server's own start: a power loss). Another device's address or name appears only in an entry about that device. The Team Lead checks the syslog server's setup, Ms. Protocolli reads the routers' files, Mr. Backupsy proposes
their share «not backed up». The lines are untrusted input: see HARDENING.md.

## The rules in detail

[CLAUDE.md](../CLAUDE.md) keeps the rules a change must know in short; here they are in full — each desk's rules, the words
table, the UI conventions, the engine's guarantees, the server facts and how several chats work together. Both hold;
where one seems to say less, the fuller one here is meant.

### The desks

Desks know each other only through shared libraries (`backupProtection()`, `finding()`, `partnerlook.php`, `nightrun.php`,
`nightorder.php`, `poollevel.php`) and links (`#/<desk>`) — each must work on its own. Entry tests: `testSnapshot*`, `testPlanGone`,
`testSleepingPools`, `testBackup*`, `testSetup*`, `testJack*`, `testMoverelli*`, `testNight*`, `testPoolLevel`, `testHireNeeds`,
`testLogs*`, `testWatchman*`, `testParityWhy`, `testCleanup*`, `testWhere*`, `testHiddenStoreroom`, `testAdvisor*`,
`testRestore*`, `testHippo*`, `testCaretaker*`, `testAckContent`, `testPartner*`, `testFanboy*` (part `fanboy`), `testAlwaysOn*` (part `alwayson`).

* **`snapshot` — Ms. Snapshotini.** ZFS/btrfs/VM snapshots and plans (lib/snapshotplans.php, `uso-plan-<plan>-…`; retention
  touches only those, never the engine's; plans read only via `snapPlans()`; a gone target is no failure). Lists awake ZFS pools
  only; **an action on a sleeping pool refuses unless the request carries `wake`** (the page asks). The tour's «wake» switch
  *reads* the sleeping ones too («can wake them» — ZFS often answers from memory, a btrfs read spins the disk up); the answer's
  `slept` says per pool/disk whether it still sleeps (disks.ini after the read), one still asleep stays marked so. A partner's
  copies are never a target, never renamed or held while the pair exists; deleted only one at a time (below, «Partners»). Ids only in her scans' shape. **«dataset is
  busy»:** where a ZFS snapshot is mounted comes from `snapshotMountsEverywhere()` (lib/mounts.php: /proc/1, each running
  container's main process, then every other mount namespace in /proc — `SNAPSHOT_WALK_PIDS` pids at most, /proc only); one
  inside a container or another process's namespace is named before `zfs destroy` (`busy_in_container`, `busy_in_process` with
  the process's `comm` and pid; a container's wording first, then a process's, then the host's), the busy ones of zfs's answer
  after it (`busy_on_host`, `busy_unknown`) and the rest of the batch asked again (one destroy is all or nothing); zfs's text
  only in the log. `free_mounts` unmounts only automounts (`<something>/.zfs/snapshot/<name>`) — inside a container or process
  `nsenter --mount=/proc/<pid>/ns/mnt umount`, the pid the reader's, the mount looked up again right before
  (`container_gone`; a process that ended is no failure); plain umount, never -f/-l; recorded (`freed`).
  **«Am I covered?»** (agent/desks/snapshot-cover.php, her state's `cover`): per user share and per place its folder lies
  on, whether her ENABLED plans hold it. **✓ is a promise:** only when every place is known, mounted, taken by a plan and
  has a snapshot of hers — a place never looked at (`unseen`) or not mounted now (`away`) keeps the share from it. A ZFS
  dataset counts by where it is mounted (the mount table), never by its name, and every dataset inside needs a snapshot of
  its own (`without`: no plan takes it, `waits`: no snapshot yet); btrfs snapshots are whole disks, without the subvolumes
  inside (`subs`, the device's list from her scan, kept while it sleeps; `subs_unread`: not known), any other file system is
  «nofs». A place taken by a plan that has made no snapshot there yet is «wait», never «yes». A share is «yes» only when
  every place is, «part» when a plan takes some of it, else «no» — nothing of hers holds it, a plain folder nobody holds
  included: the owner's choice, shown grey, never named on the Dashboard. `gap` says what of it the owner can change (part,
  wait, look); null for one whose rest lies on disks without snapshots (the usual server: ZFS pool, XFS array), in btrfs
  subvolumes (a VM's folder: her plans can't take those) or maybe on a sleeping disk written to since her look — counted as
  `far`, never named and no reason against «Tutto a posto»; with nothing open but that last one (`since`) it still counts
  as held in all three places (Dashboard, greeting, tile) — else every night of the mover would change them; only its row
  says it. **A plain folder** (a share's folder on ZFS without a dataset) is
  «yes» only while a plan takes the place's root dataset, else «plain»: `cover.plain` per place — empty for a place whose
  root a plan takes, so the pool card's ⚠, the Team Lead's hint `plain_folder` (`snapshotCoverFindings()`, from her state
  file alone) and the Dashboard's line (`officeDashSnapshot()`, state only) all fall silent together. **The look**
  (`snapshotCoverLook()`: one `is_dir()` per share of shares.ini and place of disks.ini) runs in her scan only, never in the
  tick and **never on a sleeping place** (it keeps its answer with `looked`): only the tour the person ticked wakes for it,
  and never a disk that can't have snapshots; a light scan asks again only when there is a share she never asked for there,
  when a place's mounted datasets or its write counter changed (the mover was there) or after `SNAPSHOT_COVER_EVERY`.
  **What a kept answer is worth:** it speaks only of the shares asked for (`unasked`: the others, «unseen» there), only of
  the file system it was given for, and «not there» on a sleeping place holds only while `writes` (numWrites of disks.ini,
  RAM; 7.4: counts writes, not reads, kept up to date every few seconds, no page open) is the look's, or Unraid's settings
  keep the share off it (`snapshotCoverMay()`) and its `/boot/config/shares/<name>.cfg` is older than the last scan (what it
  was in between nobody knows); else the place is in the share's `since`: no ✓ in its row. A counter missing or 0 counts as
  changed; a place not mounted now is judged the same. A new share that may not write there is trusted only while no share that
  was there has gone from Unraid's list (renamed). `fresh`: a new share waits for a snapshot later than the look that found it. Every scan starts from what was known before
  (`snapshotKept()`: memory or the state file, the later) — her schedules and the bulk deletion run in processes of their
  own. The office's own share and the backup place aren't listed (his). The fix she names (`way`, `snapshotCoverWay()`) is
  Unraid's mover, the share away from the place and back — proved on 7.4 for a pool and for a ZFS array disk (there
  ⟦Included disk(s)⟧ must name the ZFS disks first, else Unraid may put the share on an XFS one) — or only the
  whole place in a schedule: a name ZFS doesn't take, Docker's and libvirt's images, no array or no pool for the other
  side. `testSnapshotCover*`.
  **The panel of one snapshot** (agent/desks/snapshot-panel.php; `panelOf()`/`panelBox()` in desk.js) unfolds under its row or,
  by a mark of the strip, under the group's head. Opening it asks nothing: the scan puts all of it on the snapshot. `goes`
  `{t, by: keep|days}` = the run whose retention (`snapPlanDoomed()`) removes it — only where that is known: none for a paused
  or gone plan, another line in the cron file, a place that is no target now, a last run with problems, `skip_asleep` with a
  disk that can sleep, a held, cloned or mounted one. `without` `{n, names ≤ 3}` = what lay inside already and isn't in it: ZFS
  by the datasets' `creation` (`born`) and a snapshot of the same name, btrfs (hers only) by generations (`subs_at`, `cgen`).
  `note` = the user's words, `snapshot.note` → `data/snapshot/notes.json` (root's, at most `SNAPSHOT_NOTES_MAX`), ZFS by guid,
  btrfs by path + time; unknown keys stay, a file of another `v` is left alone; opened by «New Permissions» it is made hers
  again and read on. An entry goes only once its disk, or every pool its guid was seen in (`pools`: a copy keeps the guid), was
  read and the snapshot wasn't there. **`seen`** `{id: guid | btrfs creation time}` goes with every action on a snapshot: another
  one under the same name (a script's `@latest`) is refused, `snapshot_other` (`snapshotIsOther()`; none sent: by the name, as
  older pages do). `testSnapshotOther`, `testSnapshotGoes`, `testSnapshotWithout`, `testSnapshotNotes`, `testSnapshotPanel*`.
  **Single files out of it** are Mr. Restori's: the panel and the ⋯ menu link to `#/restore/browse?zsnap=<ds>@<name>&guid=<guid>`
  (`filesBack()`), a root dataset with `&share=<plain folder>`, asked for first. Offered by the dataset's `files`
  (`snapshotFilesMark()`, from the mount table: `true`, or a root dataset's plain folders): none for the office's share, the
  backup place, a dataset that isn't mounted, a zvol, a partner's copy. btrfs: one line without a link, for those his page lists.
  He isn't hired: two lines and the way to the Team Lead; the panel opens again when her page is shown next (session storage,
  `remember()`/`reopen()`, once). `testSnapshotFilesMark`, tests/snappanel.js.
  **The time axis** (`axis…()` in desk.js) is the list's fourth grouping: the list's filters, switches and tiles act on it, a
  lane per dataset or disk, and all of it comes from her state — opening it, a step (week, month, year), an arrow or a mark asks
  nothing. A cell of a lane with one snapshot is a dot (hers filled, anyone else's a ring, held a lock; three sizes by
  `written`), with more their number: a click goes to the closest step that takes it apart, else it opens their rows. A dot's
  panel stands under its lane and only together with its mark. Shift+click selects from the mark clicked last in that lane and
  in view to this one, only `bulkable()` ones. Only what is drawn is ever selected (`onPage()`): «All» takes the time shown, a step,
  an arrow or a narrower window drops what goes out of it. «120 MB new» = the dataset's own `written`, a column of the `zfs list` she runs
  anyway (none from an older agent: no number). Narrower than 560 px: the marks under the name, 14 days, no steps.
  tests/snappanel.js, the click test's «snap axis» (2,000 snapshots on a slow phone included).
  **Whose a snapshot is** is ONE table, `snapshotSource()` (agent/desks/snapshot-lanes.php): hers (a living plan's names, or
  made on her page — her record `data/snapshot/made.json`, ZFS by guid and dataset (a copy sent elsewhere keeps the guid and is not hers), btrfs
  by path + time) · backup (the engine's names; btrfs only in `<disk>/.btrfs-snap` and his `btrfs_snap_dir`; every ZFS name with
  the prefix reserved for the USB targets' own snapshots, `uso-usb-`, on a USB disk's pool too — `BACKUP_SNAP_PREFIX_USB`) ·
  tool (Sanoid, Syncoid, zfs-auto-snapshot) · unknown · partner · vm · docker. Her state carries it (`src` on every snapshot,
  `newest` on one of Mr. Backupsy's that stays); the page offers by it (an older agent's state: by the names, as before) and
  **every action asks it again** (`snapshotLaneRefusal()` — a request straight to the agent is refused the same):
  several at once only her own (`bulk_not_mine`); Mr. Backupsy's one at a time, never while the engine's lock is held
  (`engine_running`), never his newest — by creation time, as his retention counts — per dataset / btrfs folder while he is
  hired (`engine_newest`; free only where he isn't hired or settings.ini says so: the share with mode off, a VM's own
  dataset with that VM off; a dataset his settings don't name as a share, the flash's included, stays), never renamed or held
  by her (`engine_owns`; a hold she put there before is still released), and she never gives a snapshot one of his names
  (create, rename: `engine_name`); another tool's and unknown ones one at a time, never renamed (`foreign_tool`). Every
  such key carries an English `detail` (an older page shows it through `errors.unknown`). **Several at once = a job**
  (`snapshot.bulk_delete` → atd → `job snapshot-bulk`; at most `SNAPSHOT_BULK_MAX`, one at a time, pieces of
  `SNAPSHOT_BULK_CHUNK`; ends at once when the array stops or she is let go — her let-go's clearing waits for its lock
  (`bulk_running`), and during the job her record takes a line only while she is hired; `data/snapshot/bulk.json`, her
  state's `bulk`, `snapshot.bulk_status` without a scan, `bulk_clear` puts the result away; «interrupted» = the file says
  running and nobody holds `snapshot-bulk.lock` — looked up with `flockHeld()`, never by taking the lock — or queued for
  more than `SNAPSHOT_BULK_QUEUED`: a job atd starts later than that, or starts anew after it was killed while «running», deletes nothing; **«Stop»** = `snapshot.bulk_stop` writes the job's id into `data/snapshot/bulk.stop`,
  the job looks before every piece and ends `stopped` with `why: user`; the .plg's update/remove guard knows
  `job snapshot-bulk`). The page says how much deleting frees only when it is known (`sizeKnown()`), else no line at all. **Her record says «deleting» before every destroy** and «kept» after one that failed — only for what is still listed
  (single deletes, her plans' retention, the job): the Night Watchman counts «deleting» like «deleted»
  (`watchmanSnapRecord()`), so a job killed halfway never makes him report `snap_gone`. A ZFS snapshot's path under `.zfs`
  is offered nowhere on her page (a look into it mounts it). `testSnapshotLanes`, `testSnapshotBulkJob`,
  `testWatchmanSnapIntent`, tests/snaplanes.js.
  **Partners** (snapshot-lanes.php): a partner's copy here (its pair still there) goes one at a time and only with the
  request's `partner_ok` (the dialog's tick «Delete it anyway»; without it `partner_copy`) — never the last of the engine's
  snapshots in its dataset (`partner_last`: a copy without one takes no transfer, the next comes whole and the emptied
  dataset is put aside, which the Team Lead's «Let go…» doesn't take; another tool's snapshot there never counts), never
  while a transfer of that unit runs or waits to go on (`partner_transfer`: she takes the door's own locks without
  waiting — the unit's alone, the pair's shared —, looks for a living door process on the dataset (a ticket's send-back
  holds another lock) and asks for a resume token, right before the destroy; the locks are held through it), never while
  a restore ticket for the pair is open (`partner_ticket`: tickets.json, up to 7 days or until it is taken back), never
  held, cloned or mounted (a mount is never taken off by her); the newest goes too, but only from a clean
  read-only copy (`snapshotPartnerHead()`: `written` 0, `readonly=on`, no ZFS bookmark in the way — else
  `partner_changed`, `partner_writable`, `partner_bookmark`, `partner_unread`), and she puts the copy's head back to the one before at
  once, behind the same gate (`snapshotPartnerHeadBack()`: the office's one rollback on a partner's copy; refused by
  zfs: `partner_head`; another snapshot made in between: `partner_head_newer`). The estimate for it is what the dataset holds beyond the one before (`written@<it>`): free at once. Her state says `src.del` (ok | last) and `newest` (of the
  engine's). The dialog for the newest says both things that can follow (larger; or whole anew with the old copy put
  aside when the sender no longer has the one before) — which of the two depends on what the sender still holds, and
  the partner is never asked. **The one a partner's next transfer builds on**
  among Mr. Backupsy's is read from the engine's `state/partner-sent.json` for the partners and units settings.ini still
  sends (`snapshotSharedRead()` — the partner is never asked, no pool touched): `src.shared` (the partners' names), a chip
  and a line in its panel, never in bulk (it is his), deleted only with `partner_ok` (else `partner_base`); the dialog asks
  `snapshot.base` first — one `zfs get guid <ds>#uso-partner-<id>` per partner on an awake pool — and says what follows:
  the bookmark is that snapshot (the transfer goes on), it isn't (everything anew), or not checked (the pool sleeps).
  `testSnapshotPartnerCopies`, tests/snaplanes.js, the click test's «snap partner».
* **`backup` — Mr. Backupsy.** The engine through its interface only. A real backup asked within the minute of the last is
  queued for the next; a tour, dry run or setup never waits. **Setup:** a level per share/VM/app (off · local · local + partner
  · local + offsite · local + partner + offsite; partner levels only with a pair and a dataset of its own); an app's further
  shares never ticked unasked; a re-plan keeps hand changes. **No backup place (none chosen, or gone) → the setup is ONE
  step**: the five points, «Create UnraidSecretaryOffice…», the way in Unraid, the fitting shares to choose; no
  start cards, tiles, other steps, bar or Apply until it stands (the overview's tiles say «the backup place first»). **The
  office never makes a share — but this one, only on that click:** the office's own share UnraidSecretaryOffice, never another
  name, where the agent proposes (`backupPlaceOffer()`: a ZFS pool appdata doesn't lie on first, only on it, no secondary
  storage; why when second best), after a confirmation that shows exactly what Unraid makes (export: Unraid's default,
  no), by Unraid's own «Add Share» (`backupPlaceMake()` → lib/firsthome.php `homeMake()`); refused when the share is there
  or Unraid knew it, the pool unknown or asleep (never woken). Place facts warn, never block. Apply sends only what was chosen and lists exactly what
  changes; a plan older than settings.ini is refused; **decisions that lack something set up and still there are refused by
  name** (`setup_incomplete`, `backupSetupMissing()`: setup.sh writes [app], [dump], [nextcloud] and the VMs' own sources from
  the decisions alone; `dropped` names what goes on purpose, only lines its dialog shows, `setupShown()`; without that field it is a
  page from before 2.0.4: `stale_page`, a word it has). A stack set up for
  offsite whose containers all have new names counts as new, but is never lowered by itself (`savedOut()`). **What is new can be
  left open** («Decide later» on its row: `share|<name>|decide_later` … in declined.json, ended by `backupLaterStill()`; up to
  2.0.3 the whole list of `docker|known`, read on by `saidNo()`): nothing of it is sent, and the engine leaves it new, also in a
  share that goes offsite for the first time (`openHere()`, setup.sh `share_open_dirs`) — in one that went out
  before without a record of its folders it goes on (`wentOut()`, `share_went_out`); its drift is a note, and after 30 days
  one word, once (`backupLaterTick()`). The overview's box asks only about what nobody answered: `waiting.open` (`backupWaitingOpen()`) says what
  was left open, a quiet line names it. **«No, for good»** (2.1.1, `noSet()`) beside it is only a draft of what the steps have: level «off» (known, skip),
  share `off`, a `kopia_ignore` rule for a folder; nothing is remembered besides, Apply makes it no longer new. Not for one more container of an app that
  is backed up (`noForApp()`): the level is the whole app's. To all at once: `noAll(fits)`, over the steps (`setupNewHead()`), over the new apps and in the dialog,
  there for what was left open too (2.1.2, K25). It leaves out and doesn't count what was set by hand (`noRows()`). An answer takes the note `decide_later` off on the page alone (`noteTake()`, `setup.laterWas`); Apply sends it as `answered`, and the agent
  drops it once the engine wrote the settings (`backupAnsweredSettle()`): the tab closed, «Discard» or a refused Apply leave it as it was, `time` and `told` too. A draft made anew carries over what the user added to and took out of a list
  (`listKeep()`), never the list as a whole, and the level he gave a share beneath an app's (`setup.under`). **Before anything goes offsite for the first time** the dialog and the switch list it with sizes and
  their sum (`firstOut()`). **New ignore rules are counted** before Apply can be clicked (`backup.ignore_look`,
  agent/desks/backup-ignore.php: names and sizes only, 12 s, nothing woken); a failed plan shows its errors. **Warns about Kopia autostart, never
  starts Kopia.** **«Is everything protected?» goes by results, never settings alone**: a row
  is offsite only with a good Kopia copy and the repository not held (`kopia_held`; storage taking nothing or unreachable:
  said beside it), local only where a run took a snapshot (drift `share_snapshot_no_fs` / the plan's method live: not
  backed up), «+ partner» only for units the partner received (`unit_last`; skipped, failed, never: said); a new share is a
  row «not backed up» until the setup takes it. **A part that isn't there (engine 2.87, `backup/lib/parts.sh`)** — a dataset
  locked or not mounted, a pool or disk away, a new one of the old name without the noted files, or (engine 2.87.2) one covered
  by another dataset mounted at its place (why `covered`, `over` the one on top) — the rule (engine 2.87.3): what the last good run had
  at a place, by id, must be there tonight, else hold until it is back or the user clicks («had»: a file of the share in it; a
  dataset that held none and is away is the warning `part_empty_away`; a copy made with `zfs send` costs one click): the engine holds what it
  belongs to (no upload, no transfer, nothing thinned, an error) instead of backing up the rest; `state/parts-held.json` →
  `state.parts_held` (`backupPartsHeld()`), one callout per part with «That's intended…» (`backup.part_accept`; none for one
  that can't be read), the rows and the Team Lead's finding
  say `part_missing` — never «changed since the setup». While one is held `backupPartsTick()` has the engine look again once the
  mounts or settings.ini changed (`--part-look`), so the page says when it is solved. **A folder no snapshot can hold (engine
  2.86.3, `unheld_scan` in `backup/lib/common.sh`)** — a btrfs subvolume inside a share: in no backup, so never shown as
  protected (`not_held`; what it lies in: `held_partly`), also while its share is held for a missing part (then both are
  said). **The flash's or libvirt's archive left out by a rule (engine 2.87.2)** — drift `flash_archive_out` /
  `libvirt_archive_out` → `backupTruth()['archive_out']`: /boot or /etc/libvirt `local`, why `archive_out`, never offsite.
  `state/unheld.json` → `state.truth.unheld`, one callout for all, the Team Lead's finding `not_held`; a warning of its
  own in the run (`not_held_subvol`), never «changed since the setup» either. «That's intended…» there too (`backup.unheld_accept`,
  taken back with `backup.unheld_undo` in the share's details; the engine's `--part-accept`/`--part-undo` with `sub:<pool or
  disk>:<uuid>`, kept in `parts.json` with the VMs and apps that use the folder then — one that comes later ends the yes, `later`,
  the callout says who; one that goes changes nothing): only the warning, the callout and the finding end, the levels stay. An app whose folder is a dataset of its own keeps `[app] folder` while its
  share goes to a partner (else the engine sends the share nowhere, `children`). **Settings gone (B42, engine 2.82):** a
  scheduled start runs nothing (`backup.sh --scheduled` from job.sh; the night order doesn't wait for her run then) — one
  «skipped» history line `settings_missing` that counts on (`count`, `first`), no alert; the Team Lead's must «set up» says
  it. **The backup place has ONE rule for its readers** (`backupPlaceShare()`, lib/backupscript.php: settings.ini, else where
  the last runs wrote, else the office's share — `from`; never set up and never run: none, unless an engine's `server/run.json`
  lies in the office's share, `from` packages — a new server whose share came back from offsite, `backupPlaceHere()`, awake
  pools and disks only): his packages tile («found without settings», read only: nothing set
  aside from there), Mr. Restori's place, the shares that aren't the place, Ms. Dustdevil's kept names, the Night Watchman's
  office shares; what writes there, and what describes the setup (`backupProtectionSet()`, the partner units), go by the
  settings alone. **Found packages (1.99.8, engine 2.87.3):** the engine's first real run at a place it never wrote moves
  what lies there (server/, flash/, apps/, vms/, run folders before 2.18) aside whole into `found-<day>/` before writing;
  nothing touches `found-*` again (no swap, retention or tidying). «Its own» goes by this server's identity (hashes of
  var.ini's regGUID/flashGUID): `state/place-own` keeps one line per place it wrote, the history's `packages.server` the
  same; a note without one (an engine before 2.87.3) counts only while no note carries another server's — so a data
  folder that came back on a new server makes the old packages «own» only when it was written by engines before 2.87.3
  alone (no identity anywhere): then nothing moves and the first run's swaps replace those packages of the same apps and
  VMs (take what is needed from the place before that run). `backupFoundSets()`: Mr. Backupsy names the
  sets (`packages.found_aside`), Mr. Restori offers their apps and VMs (`rsPackages(…, true)`), not their flash or libvirt
  archive. **«Is everything protected?» is the agent's** (`backupProtectionRows()` → `state.protection`, one place with
  `backupProtectionTruth()`); desk.js only draws it. **Parts:** an older engine's notes' `copies` (1.99.7 let a copy made
  with `zfs send` through while its original was mounted) are taken as «That's intended…» once, said in the log.
  **A new share at once** (1.89.0): `backupTruth()`'s `new` also takes the shares Unraid lists (shares.ini) that settings.ini has
  no section for, and his tick (`backupSharesTick()`, the share files' stamp once a second) looks again when that list changes — never
  a disk woken, never the engine asked; its drift check keeps its day.
  **Retention at a glance** (2026-10-30): his state's `retention` (`backupRetention()`: settings.ini, the partners' last
  answers in partner/state.json and pairs.json only — never a disk, a command or Kopia; the scan's `shares` and `vms`) =
  `{local: {d, w, m, set}, btrfs_days, kopia: {on, keep: [six; null = Kopia's own], set}, units: [{kind share|vm|app|flash,
  name, local ({d,w,m} | {days} | null), local_how own|inherited|btrfs|none|off, local_from global|share:<s>|place:<s>|null,
  kopia (six | null), kopia_how own|inherited|not_offsite|off, kopia_from, partners: [{id, name, holds (copies at its last
  answer | null), at}], partner_from, differs}], differ, keep_theirs: [{id, name, retention}]}` — the engine's rules (a
  share's own else [zfs] retention, «7 4 6» unset; btrfs [btrfs] keep_days; a VM its own else its share's; an app its first
  folder's share; the flash a package of the backup place or a Kopia source; Kopia per field own else [kopia] keep_*). A
  partner's rule for our copies is its door's and never said to this office: the row names the partner and its copies;
  `keep_theirs` is what this office keeps of a partner's (the pairs' receive). The tile `retention` beside the schedule
  (`retentionTile()`, pure: the rule for all, Kopia's keeps, a label while units differ), its section `retentionSection()`
  read only (a filter bar with «only those with their own»; «Where set» → the unit's setup row by `setup.focus`, an app by
  `app:name:<n>`); an older agent's state without it: no tile.
* **`jack` — Jack Streamer (the intern).** MediaCache (Emby, Jellyfin, Plex — several servers at once; 1.65.0, before EmbyCache:
  step `mediacache` moved data/embycache, the job id stays `embycache`) + «Consolidate folders». Settings via MediaCache's own `save_config()`;
  **the API key never leaves the server. Rsync both ways, always** (`JACK_RSYNC_ARGS`). **He works only under Ms. Moverelli**
  (desk.json `"needs"`: hired only with/after her, she leaves only after him; real runs only her way, `jackMoverRule()`).
  Unraid's mover schedule is switched off only through Unraid's form via `emcmd` (tests: `OFFICE_EMCMD_BIN`); **he never writes
  into Mover Tuning.** A mover at work stops his run after the current file; never side by side with her. **Never a real gather
  while someone watches Emby** (`jackWatching()`; dry runs never ask). Let go: both his schedules off, Unraid's mover stays off.
  Import: the user types the folder, he never searches, preview without API key, copies aside first. «Last run» from his runs,
  not status.json. **His setup: a normal «Set up» tab with tiles, GB budget only** (the total = the hard cap, ≥ 20 GB a person,
  counts are defaults inside it; the rule in plain sentences); without a budget «not set up yet» (`jackConfigured()`, no
  migration) and not in the night run. **Every server can be removed** (the last one too, after a confirm): with none
  saved he is not set up, runs refuse `jack_no_server`, his list keeps what lies on the pool — nothing moves by the
  click; MediaCache itself refuses to run without a server. **A lost list is never «keep nothing»**: once
  it held films (a real run, an import, his look saw entries — `office-list.json`), a list gone or emptied outside his runs
  is written anew from what of his shares lies on his pool (his look; his run and release before MediaCache reads it — an
  incomplete plan keeps «the list as it was»); can't be read → nothing written, his runs refuse `jack_list_lost`, Smart
  Mover leaves the shares naming it; the Team Lead's `list_lost` / `list_rebuilt`.
  **«theme.mp3 stays on the pool»** (setup `themes`, a real boolean, off by default; 2026-10-29): MediaCache's collector
  (`Themes` in jack-run.php) works only in a real run's fetch step (never a dry run, «What's next», `--release` or
  the joint run's `--nofill` step, never after a stop, never when the list won't be written). It reads the media servers'
  databases (Emby/Jellyfin `/Items` Movie,Series in pages with `CollapseBoxSetItems=false` — else Jellyfin gives a
  collection in place of its films —, then the same with `HasThemeSong=true`; Plex's sections, whose films in collections
  are listed anyway, its `theme`; a Plex series' folder only when needed). **The server says which titles have a theme
  (2026-12-04):** `Theme` true/false/null per item — Emby/Jellyfin true or false (null when the filter is ignored: every
  title named and the `HasThemeSong=false` half names one too), Plex true or null (a theme.mp3 added later shows there only
  after the item's metadata refresh, not after a scan). For every item due, the item's folder: the pool first (there: the
  array is never looked at), else the array (`/mnt/user0`); a theme on the array is moved the fill's way (rsync, size
  check, source gone, free space, share root, `MEDIACACHE_STOP`), its disk from `system.LOCATION`. State
  `mediacache_themes.json` (per server item `[path, folder, pool|none|flat|wait|miss, looked at, bytes when fetched]` —
  the size is never compared with the pool's again; the owner's tools rewrite theme.mp3 there). Due (`decide()`): not
  known, another path, waiting, or no longer on the pool — unless the server says it has none; a «none» the server now
  names; a «miss» (named, but none in the folder: a theme-music folder …) or a «none» the server can't speak for only when
  `DateCreated` is newer than its look. «Has none» = never a disk look, however long ago. The **safety net**, only for
  «none»/«miss» the server can't speak for: the folder looked at on the array disks spinning right now (disks.ini via
  `diskAsleep()`, `/mnt/diskN` directly — never one asleep, never through `/mnt/user0`; `JACK_RUN_DISKS_INI` for the
  tests). «What's next» and a dry run say it beforehand: `named` (theme.mp3 the server names that aren't on the pool,
  fetched: each wakes the disk it lies on once), `to_look` (folders read for titles it can't speak for; the first time
  every one). A flat film (in the library's root) has no theme of its own; a server that doesn't answer keeps its state,
  an item it no longer names drops out. The themes stand in their own section of his list (after `# USO themes…`; comments are no entries for Smart
  Mover, the gather, `jackListRead()`), never given back by the cleanup, the budget or `--release`, never in a person's
  budget (theme.mp3 no longer travels with its film); the rebuild from the pool and the import keep the section; only
  his let-go's release (`MEDIACACHE_RELEASE_THEMES=1`) or the switch off (the next run gives them back, the state reset)
  brings them back. His page: the pool tile's «n themes on the pool · x MB» (the list's section), the run summary, a row
  in the live panel (phase `themes`).
  **Room first, beyond the limit** (2026-12-05: a pool held at X by the joint run had left them crumbs — 1053, 177, 34
  fetched, 2154 waiting): a real run collects them after the give-back and before the fill (phases plan, back, themes,
  fill, done); `min_free_percent` / X is the fill's — a theme.mp3 waits only below `min(min_free_percent,
  JACK_RUN_THEME_FLOOR)` (10 %) free after it. Below that floor before any look: no disk read (a «wait» stays «wait»,
  anything else as it was). The result's `themes.floor` counts the ones waiting there (not the share root's): his job tells
  it ONCE (`jackThemesFloorTell()`, warning `themes_floor`, mark `themes-floor.json` in his data folder, gone once a
  collecting run has none waiting there). The joint run's verdicts (`nightOverX()`, nightPlan's `over`/`why`) leave his
  theme.mp3 out (`poolLevel()`'s `jack_themes`, the physical bytes of the list's theme.mp3); its targets still count them;
  his pool tile's alert too (`poolShort()`).
  **«live»** (agent/desks/jack-live.php, GitHub #24; 2026-12-02): setup «More» `live`, `live_wait` (1–30 min, 2),
  `live_switch` — booleans/int checked by `jackLiveSaveCheck()`, all off. His tick starts one look a minute (`job jack-playing`,
  a child) while on and nothing of his at work: the servers' sessions (play method: Jellyfin/Emby transcode while ffmpeg
  holds the file, Plex while a TranscodeSession or a part's decision «transcode»), first seen per session+item in RAM; a
  playback of his people in his shares, unpaused for the whole wait, on the array (`system.LOCATION` only), not on the pool,
  with room (min free after it, the budget in total) goes to `job embycache live` (hostLaunch; the .plg guard covers it):
  the run's refusals plus his list pending/lost, a RAM marker that `jackAnyRunning()` sees, then `jack-run.php --live`
  with the session's item: what a run takes for it (round 6: `JackPlanner::liveGroups()` — the film folder or same-stem
  files + trickplay, the next episodes as `episodeCap()`; never a second copy of those rules), the playing file first, the
  switch as soon as the run's result says it is done (`jackLiveFetch()` polls), the rest after; a next episode read from
  another disk is said on the page with «Consolidate folders».
  The next run keeps it while it plays (protected) or as «resume», else gives it back as any other file.
  **The switch (round 8, the owner 2026-12-04: gdb only)** — `live_switch` (shown only with `live`; round 7's `live_gdb`
  is read by nothing): after a fetch whose size check passed, `jackLiveSwitch()` → `jackGdbSwitch()` (agent/desks/jack-gdb.php):
  gdb attaches to Unraid's shfs of /mnt/user and moves every fd it holds on the unlinked array copy (« (deleted)») onto the
  pool copy (open O_RDONLY, lseek to the old position, dup2, close — never O_CREAT; argv through proc_open, no shell) —
  nothing interrupted, every player, every server, direct play and conversion alike. Results in live.json: `unraid`
  (switched; `plays` pool), `not_needed` (shfs holds nothing on the array copy), `none` (why: settings or a refusal —
  size, gdb_missing, gdb_runs_not, no_shfs, …), `failed` (after gdb ran: timeout | gdb | not_moved | shfs_gone |
  mount_gone; the last two one alert `live_shfs_gone`, «stop and start the array»), `off` (switch off). Without the switch
  nothing else is tried: the running playback reads the array copy to its end, the next one reads the pool (`plays` array,
  said on his page). Round 7's ways are gone for good: no connection cut (`ss -K`), no conversion ended (SIGTERM ffmpeg), no
  segment removed, no player list / «don't interrupt» / player notifications (live-players.json is left as it is, read by nothing).
  **gdb, our own copy** (decision «a», 2026-12-04): the official Slackware packages gdb-18.1 and python3-3.12.16 (only
  `libpython3.12.so.1.0` is unpacked) are assets of every USO GitHub release, the source tarballs and SlackBuilds beside
  them (THIRD-PARTY.md); `JACK_GDB_PKGS` / `JACK_GDB_SOURCES` pin size + sha256, one asset per line (tools/release-lib.sh
  `rl_gdb_assets()` reads exactly these lines). The plugin downloads from
  `https://github.com/dropnook/UnraidSecretaryOffice/releases/download/v<version>/<file>` (`jackGdbUrl()`; https only, redirects
  https only; `OFFICE_GDB_URL` the tests' stand-in) — Slackware is never contacted. Flash `gdb/` + marker `on`, RAM
  `/usr/local/lib/unraid-secretary-office/gdb`; the .plg unpacks at install while `on`. tools/release.sh attaches the six
  assets in step 9 (`rl_gdb_attach`: name + size compared, `--clobber`, a second run uploads nothing; cache
  `gdb_assets_dir`, else the pinned source URL, else an earlier release) and checks them in step 11.
  **Unraid 7.3** (glibc): gdb-18.1 needs glibc ≥ 2.42 and GLIBCXX_3.4.31.
  Measured 2026-12-04 on 7.3.4 (USOPartner, glibc 2.44): the same set downloads, unpacks and runs (`gdb --version` 18.1),
  300 switches through a share with 5 readers checking every byte and share load: 0 errors, 0 wrong bytes, gdb median 39 ms,
  max 81 ms — so no «7.3» caveat and no second set. A 7.3.x with an older glibc (not verified which, if any): `gdb --version`
  fails → `gdb_runs_not`, the page says gdb doesn't run on this Unraid, nothing is switched. Round 8 also measured: Tower 7.4.0
  2100 switches (0 errors, median 38 / p95 80 / max 141 ms), test3 7.4.0 Jellyfin/Emby/Plex direct + conversion each switched
  (63–330 ms), the players ran on, the array disk read 0 MB afterwards.
  **Room for live in the budget** (1.97.4, the owner 2026-12-05): `live_reserve`, a whole percent 5–50 (10), checked as
  `live_wait` is; shown under the switch only while «live» is on, with the size it means («10 % · 200 GB»; no budget: a line,
  nothing held back). With «live» on the regular run plans to (100 − it) % of `cache_budget` and of a person's own budget —
  `jackPlanRunBudget()` the one place (the planner's applyBudget(), its log, the report's «Budget: … für N aktive Benutzer»);
  the fetch checks the whole budget (`jackLiveRoom()`, the run's `fetchLive()`). The joint run keeps making room for the
  whole budget (the reserve needs pool room too). A fetched film counts on his list until the next real run keeps it (it
  plays, or the plan wants it — inside the run's share then) or gives it back: the reserve never fills for good.
  With reconstruct write when his fetch began (⟦Tunable (md_write_method)⟧ 1, `jackLiveTurbo()`; «auto» is read/modify/write) the live fetch's sleep
  also puts to sleep the data disks that were asleep when his fetch began and woke since (`jackLiveSleepStart()`, `woke`), with the
  same checks; one awake before the fetch is never touched.
  **After the run, the disks back to sleep** (`run_sleep`, on unless a real false; 1.97.4): after a real run (exit 0, result
  ok) that moved something, the disks it read from or wrote to (the run's result `array`) and parity go through
  `jackLiveSleep()` with every guard of the live sleep, plus a live fetch at work or starting (`jackRunSleep()`); his own run
  after its record and his hold, the joint run after it has finished and let its locks go (nightrun.php `jack_sleep`; not
  stopped). The outcome on his run's entry (`sleep`); a failing sleep never turns the run red. `testJackReserveSleep`.
  **What he remembers of a playback ends with it** (GitHub #28, 2.0.3; `jackLivePlaying()`): `jack-playing-tried.json` (a fetch
  attempted) and `jack-playing-said.json` (reasons said, a Plex file asked for) hold only while the title stands in that session in
  the server's VALID answer — Jellyfin's session number is the same for every playback on a device. Paused counts as going on; one
  answer without it (a server that just started), none, or one in no known shape forgets nothing, 6 h without a look ends it; a failed attempt may be made again after 30 min.
  The same «not fetched» in another playback: one entry, `times` and the last `time`. **Plex names no file while it converts**, also
  with video and audio «copy» (measured on Tower, 2026-12-23; direct play has `Part.file`): `/library/metadata/<ratingKey>` is asked
  once per playback, the Part with the session's Media and Part ids taken, never a guess; else `no_path` is said. Live TV: nothing.
  The runs leave every file of a playing Plex title where it lies, all versions and parts (`JackPlanPlex::sessions()`; a session may
  name the version that doesn't play). The title's answer not to be had: nothing goes back in that run (`playing_unnamed`, said on
  his page with the title); nothing of it is kept, the next run asks anew.
  Refusals because something else was at work leave the playback a candidate (`jack-playing-tried.json` only for attempted
  fetches); the refusals are asked inside the movers' start lock; waits on the monotonic clock. His page: under his runs (live.json ≤ 20).
  **A run due while a fetch copies waits** (round 5, 2b; `jackLiveHold()`): his runs that move files (`jackJob()`), the
  joint run (`nightRun()`, host key `live_hold`) and a backup — on schedule (`nightOrderBackupJob()`) and by hand
  (`backupStart()` → `job backup-live` before backup.sh) — wait, never skipped, on the monotonic clock. At 60 min the
  stop file `jack-playing-stop.json` (MEDIACACHE_STOP: the fetch ends after its current file, the rest stays on the array);
  at 90 min the copy in flight is ended hard (the stop file says `"hard": true`; jack-run.php ends rsync as at an array stop —
  its temporary file gone, the source on the array, nothing on his list; the fetch's why `run_next`), then the run waits up
  to 60 s for the fetch to end and starts. Still there (stuck in the kernel): the run is not started — never beside a copy —
  his record `jack_live_stuck`, hers `moverelli_live_stuck`, the backup a warning (`notify.live_stuck`). The waiting job holds `jack-live-hold-<who>.lock` (RAM): no new fetch meanwhile
  (`jackLiveHolder()`). The run's record: `live_wait` {seconds, stopped}; the backup's: engine 2.86 `order` `waited_live`.
  While it waits the pages show it (`jack-<tool>-wait.json` why `live`; the backup's `live_wait`). The page starts no
  longer refuse because of a fetch alone (`jackAnyRunning(false)`); a second start while one waits is refused. Nothing relies on the page cache. `testJackLive`, `testJackLiveGdb`.
  **«Check the structure…»** (agent/desks/jack-structure.php, under his shares; 2026-11-07): only on the user's click, one job
  `jack-structure` started from his tick, only the media servers' API (never a stat on /mnt, nothing moved or renamed):
  `flat_movie`, `shared_folder` (one finding per folder), `flat_series`, a path no mapping covers `unmapped` (counted, not
  judged); `JACK_DATA/structure.json` (at most 500 findings, `found` says how many), the list by the part «structure», the
  Team Lead's hint `structure` only after a check that found something. Flat episodes make no Series item on Jellyfin and
  Emby and no folder on Plex, so the job reads the episodes' paths too.
  **MediaCache in PHP** (no Python since 1.95.6: Python 3 for Unraid loses its maintainer's support on 2026-11-30). **The plan**
  (agent/desks/jack-plan.php; 2026-11-07): a port of MediaCache's planning (settings, `MediaServerApi`/`PlexApi`, `Locations`, `Planner`, the dry
  run's decisions for give-back, cleanup and fill, `MEDIACACHE_NO_FILL`, `--release`; helmi1987's, GPL-3, named at its head and in
  mediacache/README.md; **fixes come over by hand**). It never copies, moves, deletes or writes (a test greps it). The Unicode tables
  (`jack-plan-names.txt`) are Python 3.11's (Unicode 14), kept as data so the same people stay one person. **The run**
  (agent/desks/jack-run.php; 2026-11-09): MediaCache's doing half ported (Runner, Progress, Themes, Status, the lib's helpers that act; GPL-3,
  named at its head and in mediacache/README.md). jackJob() starts `php jack-run.php` — MediaCache's modes and flags, environment, output file
  and exit codes (0 ok, 3 stopped, 1 failed, 2 a bad call); it asks the servers itself and plans with jack-plan.php (jackPlanDecide()); only
  the fill measures the pool again after the cleanup. The same files in the same shapes as MediaCache's Python had (status.json, the progress
  file, the list and its themes section, the themes state, the flock on mediacache.lock, logs/mediacache.log in its line format — its
  warnings and errors are the result's counts): a data folder a Python run left goes on as it was. Beyond the Python: the array stopping
  (var.ini Stopping/Stopped, looked at once a second) ends an rsync at once (SIGTERM: it removes its temporary file) and lets Unraid's move
  binary finish only the file in work (it writes `<name>.partial` and renames it when whole; on SIGTERM it finishes that file and stops —
  tried on Tower; never SIGKILL mid-file before JACK_RUN_MOVE_FINISH), result stopped, `stopped_by: array` (his run list: «the array is being
  stopped»); right before acting it asks the servers once more what plays and only adds that to what stays; a file name that is no UTF-8
  stays on the array and out of the list; a run that ends in an error never writes an empty list. **A copy is synced before its source
  goes** (2026-12-07, `syncStart()`/`syncEnd()`): the file and its folders by name, never a global sync, on the storage itself (through
  /mnt/user0 the disk's own path, `syncPlace()`); confirmed and neither changed since the copy (`asCopied()`: inode, size, mtime
  to the ns) — the source goes; changed — both stay, a failed file; not confirmed, or an array stop or hard stop during it — the source stays
  and the unconfirmed copy goes (`dropCopy()`, only if neither changed); a stop never waits for a sync, also not for one that outlives its
  SIGKILL (an fsync does). The gather: a copy bears its real name only once synced, and no duplicate goes before the kept file is
  synced (gather/README.md); after the move binary each file is synced where it
  went (`syncMoved()`); the tests' stand-in is `MEDIACACHE_SYNC` (mediacache/README.md). The footer names PHP; the Night Watchman
  names jack-run.php as Jack Streamer's run. The tests feed both recorded answers (`--tape`, JackPlanTape) and read the plan acted on
  (`--plan-out`): `testJackPlan`, `testJackRun` (rsync for real: GNU rsync, as on Unraid — macOS's openrsync lacks `-A`).
  **No disk woken for nothing** (2026-12-05): the plan never reads /mnt/user0 or /mnt/diskN — what is not on the pool is sized by
  what a fill found it holds (`mediacache_sizes.json`) or its server (MediaSources / Plex Part size; none: never at 0 B), its files
  listed only when the fill copies it (`jackPlanExpand()`, the budget checked again with their real sizes), a disk named only by
  `system.LOCATION`. `testJackNoWake` counts every look PHP makes at the array per disk (`JackFileSpy`, a stand-in `file` wrapper).
  **Until 1.95.6** (1.92.0–1.95.5): the comparison planned each real run twice, Python dry beside PHP (jack-shadow.php, the flag files
  `JACK_DATA/shadow.json` or `php.json`, results in `JACK_DATA/shadow/`, a tile «The plan in PHP»), and `JACK_DATA/python.json` let
  Python act again. Users' servers may still hold these files: nothing reads them any more — left where they are (never deleted:
  their data), ignored; the comparison's old RAM folder `RUN_DIR/jack-shadow` goes at the agent's sweep (rundir.php, `legacy`). The gather
  stays bash.
* **`moverelli` — Ms. Moverelli.** Smart Mover beside Unraid's mover (7.3.2+; her ini, every value checked). **Unraid's own
  mover goes off with her setup:** refused unless the page's consent `mover_off: true` comes along; the old schedule noted once,
  **her let-go puts it back** through the same form (only `MOVERELLI_UNRAID_CRON` shapes). **Never a hand-written cron line.**
  Real runs only while no other mover has a schedule of its own (other scripts' mover calls named, never changed); never beside
  Unraid's mover or Jack Streamer's runs. While he is hired her ini keeps MediaCache's list out for his shares; a named list not
  yet created refuses her own real run (scheduled refusals: one counted line, never notified) — the joint run lets him go
  first and his run writes it (a look never makes it empty, 2026-10-29); her setup proposes his list for all
  shares in the form only. Import: an unreadable protecting list blocks it, never silently disappears. **The night run**
  (agent/lib/nightrun.php): he and she = ONE run on ONE schedule (her cron line → `nightRun()`): check → reckon (`nightPlan()`)
  → free (his watched, then her oldest) → recheck (≤ 3 rounds) → fill (him last, only up to X) → tell; one lock `night.lock`;
  «Stop after this file» stops the night; both pages show `Office.nightCard()` — its highlight follows the work (night.json
  `phase` + `who`: measure · his give-back · measure again · her part · his fetch, `Office.nightSteps()`), his panel real by the
  night's word (`jackNightProgress()`); night.json `picture` = the live graphic's numbers; his refusal never stops her part (reason shown).
  **The order with the backup** (agent/lib/nightorder.php): never the same minute (saving either schedule on
  the other's minute is refused; a collision from before is a quiet hint); whoever starts first runs to its end — the
  scheduled backup waits for her whole run (`job backup-order`, `UB_ORDER` → status.json `order`), her scheduled run waits
  while a real backup's `phase` is not past its local part (`partner`, `mounting`, `kopia`, `unmounting`, `cleanup`,
  `done`; the whole run with a live share she moves); started by hand: refused while the other runs. **The pool** (agent/lib/poollevel.php): **one limit X**, nothing
  else. He gives back only what was watched (`MEDIACACHE_WATCHED_ONLY`, never by rank); **his GB come first**: she moves the
  other caching shares' files oldest first across the pool (age = the younger of birth/ctime and mtime, `age_stat=newest`; never
  an excluded file, his list never) until his fetch ends at X (`--fill-until` = X − fetch), the age rule always; pool-only
  shares and whatever never moves are never pushed (they and what he keeps reach X → he fetches nothing new). Too big a budget
  or unwatched over X: told. **Every file left says why** (Smart Mover's `left_codes`: a name ending in whitespace, its copy,
  the binary's words, a stop, else «in use or already there» — her share lines and run summary); files whose time lies more
  than a day ahead (a clock put right) are counted (`future`) and said once under her last run — never notified.
  **Two ages by size** (2.0.3, wish 24; `testMoverelliSize*`): ini keys `age_by_size=yes`, `size_limit_bytes`, `min_age_small`,
  `min_age_large` (days or `never`), GLOBAL and per share, never applied to a prefer share; off = none of the keys (her ini and
  Smart Mover's find and sort calls are those of 2.0.2). `min_age` goes along as the older of the two ages («never» = 3650): an office before 2.0.3
  then moves less, never more, and it is the age that stands there once they are switched off. A share:
  its own rule, else its own `min_age`, else the rule for all. The size tests never go into `AGE_ARGS` (its length switches the
  one age's own checks): `size_tests`/`size_sift`. The fill goes by date + own days (`FILL_DUE`) only while a share there has two
  different ages or a «never»; its texts then end in `_turn`. **What always stays** (`keep_ext`, `keep_names`, GLOBAL only, never
  a prefer share): find tests behind the excludes, matched in bytes whatever the run's language (`kfind`: `LC_ALL=C`; the office asks for
  `C.UTF-8`, which Unraid doesn't have): an entry of plain letters is an `-iname`, any other a `-regex` that spells out each letter
  small, capital and with its mark in or beside it (`keep_regex` = `poolLevelKeepRegex()`, `KEEP_MARKS` = `POOL_MARKS`; a letter with
  two marks only as typed). Numbers of the ini go through `big_int` («08» is 8, a huge one stays huge). `poolLevelKeep()` builds the same
  tests for `kept` — its bytes count as never moving (`poolLevelKept()`: measured by the `pool-du` job at most once a day, and once in
  a joint run; a look that doesn't get through keeps the last value). Not known at all: `kept_unknown` — said on the page, and
  `nightPlan()` counts on none of the others going for his fetch. **His list goes before all of it** (`EXCL_ARGS` prunes before any size or age test, in the fill too; his theme.mp3 on it — the
  owner: never compromised; `testMoverelliSizeJackList`, scenario `jack-jk-themes-collect-run`). **Why** each file goes: Smart
  Mover's `why` (`age:N`, `small:N`, `large:N`, `room`) → `nightFiles()` → desk.js `whyText()`. A page from before 2.0.3 sends none
  of the keys: `moverelliCheck()` then keeps what is saved.
  **Unraid 7.4's own mover** (⟦Mover Progress⟧ on): its mover.ini only read, trusted only while MoverPid is the live
  mover's pid (`moverelliUnraidProgress()`, moverelli-unraid.php — the format in its comment, real files in
  tests/fixtures/unraid-mover/); her run card shows it named as Unraid's mover, never her stop or log; off on 7.4: one sentence
  where to switch it on; before 7.4 nothing.
* **`logs` — Ms. Protocolli.** Reads logs from a fixed source list (ids only, never paths); lines into the page as text only;
  nothing read until chosen; routers' files only while their disks are awake. **Read only.** **Her tour on schedule**
  (1.78, off by default): job `logs` in the plugin's cron file (`<desk>.schedule` {cron} → `officeJobSetSchedule()`);
  `job.sh logs` → `job logs-tour-due` leaves a mark in RAM, her tick starts the tour as «Tour» does (`logs-tour scheduled`;
  one going: none more; a mark older than 6 h: dropped); on schedule `logsTourAsleep()` leaves out her files on a sleeping
  disk or pool (`watchnetBases()` by the share's storage) and Docker's logs while the disk under its image sleeps — their
  places in the tour's memory kept; the last one in `logs-schedule.json` (`schedule.last`: at, how, asleep). No notification
  of its own (her /var/log watch sends the one she has). Unraid's syslog (and
  `syslog.1`) also by her syslog rules (`agent/desks/logs-rules/syslog_match.conf`, Enhanced Log's by dlandon and Derek Kaser,
  GPL-3.0-or-later, kept unchanged with its origin in the header): case-insensitive, the first rule that fits decides (as
  upstream); `skip` = neither error nor warning, `error` makes an error, `minor`/`warning` at least a warning, never lower
  than her words (`logsSyslogLevel()`, desk.js `syslogLevel()` from the rules in her state — `testLogsRules`). The tour keeps
  per category the lines read (`cats`) and its newest `LOGS_RULE_KINDS` kinds (`sorted`, found or not; never skip or no
  rule); her fifth tile «Syslog» (`#/logs/syslog`) shows them with a chip per category in its own bar, colours
  `--logs-cat-*` (office.css, no two alike — `testLogsMine`). The credit to Enhanced Log's authors stands under all.
  Without a tour of the last hour (or one older than her own rules) «Syslog» sorts the syslog's newest `LOGS_SORT_LINES`
  lines at once (`sort`, RAM only, the tour's shape). Her second page «Set up» (`#/logs/setup`, data/logs-mine.json): her own
  rules (regex + category, checked by `logsMineRuleWhy()`, applied **before** the shipped ones, as Enhanced Log applies its
  custom rules) and hide words (in the message, case-sensitive: noise, before every rule — the line stays in the syslog).
  **No take-over from another plugin's settings** (owner's decision: no migration path, no responsibility for a wrong
  take-over): the user types her rules; what an earlier version took over stays hers (its `from`/`el` keys kept, never
  read); her texts name Enhanced Log only in the thanks and the rules' credit.
  Every list of hers has its bar with a time filter where its rows have a time (presets, «From … to …» with day and 24-hour
  time; a «×n» kind by its newest line, files and containers' logs by their last write, the reader's lines by their own —
  in the note line, a chip with its ×, core.js `bar.done({parts})`). **Saved filters** (data/logs-filters.json,
  agent/desks/logs-filters.php): what a bar has set under a name, per list — a preset stays relative; a click applies one,
  **never by itself** (desk.js `APPLY_ON_OPEN = false`; the entry's `open` is kept, never set); tolerant reader and writer.
  «Who fills /var/log?» (agent/desks/logs-flood.php, RAM `RUN_DIR/logs-flood.json`): in her tick every
  `LOGS_FLOOD_EVERY` s statvfs and the sizes under /var/log (lstat only); from 80 % the case — the file growing fastest, its
  newest `LOGS_FLOOD_TAIL` bytes by kind (`logsNormalize()`), nginx's lines of a client on this server itself with the paths
  asked for (never a query) and a known poller by them (`LOGS_FLOOD_POLLERS`; «what helps» only where sure: Netdata) —; the
  program behind them from the job `logs-flood-catch` (a minute of /proc/net/tcp* → socket inode → /proc/<pid>/fd → cgroup →
  docker's name; «not caught» said plainly); at 90 % one notification (`logs`, `varlog_full`, warning) after the catch,
  again only after it was below 80 %; the Team Lead's hint `varlog_flood`. Lines on the page scrubbed (`logsFloodScrub()`).
  «Syslog», «Errors & warnings» and the reader sort newest / oldest first or by service (a syslog line's program,
  desk.js `SERVICE`) — a choice kept per browser (`logs.<list>.sort`), named in the note line only when not the list's own
  (core.js `bar.done({order})`); a click on a line's service filters to exactly it, and a saved filter keeps it (`svc`).
* **`watchman` — The Night Watchman.** **The office's security department — no other desk gives security advice. Read only,
  never a command that changes anything.** Snapshot automounts he counts per place (`uso_watchman_snapshot_automounts{where}`
  host/container/process, «What holds the array?»: `arrayholdSnaps()`, /proc only, `snapshotMountsEverywhere()`). Posture tips (never in the book or notified) and the watch book (what differs from
  normal; the office's own installs/drills adopted, never told). API keys: id, name, roles, a fingerprint — **never the key**;
  night mirror without passwords or key values. **Unraid's own services by name** (2.0.3, watchman-services.php; measured:
  `tests/fixtures/watchman-services/`): `svc:<nfs|smb|telnet|ftp|web>` is one entry (kind `listen_new`, `p.svc`) — only when
  the switch, the program (`/usr/sbin/<name>` in process 1's mount namespace; the kernel's ports by nfsd's portlist and
  `rpcinfo` without `-p`) and the port agree, helpers only beside their main port; else program and port as before (what can't
  be told apart now after one round's grace). Telnet or the web UI on another port is told again. SSH only as `door_new`, the VMs' network a quiet line. The baseline keeps the ports' own keys for 2.0.2;
  `host.listen_by` marks those known only through their service (never a word about another kernel port). NFS switched off
  leaves rpcbind and rpc.statd running. The night shift reads the same settings (`svc_share_cfg` …), so a key never changes.
  A WireGuard tunnel is open only while up (`up`); a known one going down and up is no news. **Failed logins from an address
  you answered** are told again over `WATCH_FAIL_MORE` × its usual day (`rate`, never under a burst: measured in the day
  that begins with the first failure after the answer, bounded by the entry's own `pace`; from 2.0.2's `quiet` a day, and measured
  too), the answer goes after 30 quiet days that held over a day of
  rounds (`watchmanFailMore()`, `watchmanFailUsual()`, `watchmanFailForget()`; the router's likewise). **Privacy rule:** another client's address/MAC/name only in
  `net_new_device`/`net_spoof`. Every kind has a MITRE technique. **Data flow** (`watchmanFlowAdd()`): a round's bytes
  go into the hours they came in — spread from when those counters were taken (a part not looked at meanwhile keeps its
  counters and their time, `at` in the RAM counters; a container counted anew from Docker's StartedAt) — and a pull ends
  at a pause (`WATCH_FLOW_GOING`) or a trickle (under 1/16 of the floor per hour); the hours of the pull going on never
  count as normal for judging it (its last `WATCH_FLOW_OWN` hours and all a long-spread pull fills — a pull that starts
  slowly is told too; one going on for days is the normal), a pull that has ended does. An entry says what tripped (`watchmanFlowShape()`, `entry.<kind>`, `_hour`, `_span`): the pull in its
  minutes (up to 3 h, holding the hour), else the hour (`hour`), or so much in so long (`gap`); «I know, thanks» makes an
  hour normal (`peak`), never a pull's sum. Ms. Dustdevil emptying her storeroom is no loss — by her rm in /proc and by
  her own record `RUN_DIR/cleanup-purges.json` (her `clPurgeNote()`, his `watchmanFlowPurges()`: root's plain file, paths
  in a storeroom under /mnt only; a purge between two rounds leaves no rm to see — nostromo 2026-12-19). Her purge runs
  `rm -rfv | awk` (`clPurgeJob()`): the names it removed so far (files and folders, as ZFS's nunlinks and XFS count them)
  and the bytes her tour measured go into the record; an unfinished line counts only while its pid's cmdline is rm of
  exactly that path, a line not written for a day goes. He takes only that much off, like the let-go's (`$letgoTake`,
  key `zpool:<pool>:<share>` or `disk:<name>`), only on that pool or disk, never writing; «always tell» on what is left;
  what a purge at work removed beyond her last count waits one round (`purge_owed`).
  **Who moved data** (`clients`, `gone.who_clients`): only a client that sent and received `WATCH_FLOW_ACTIVE` (1 MB) or
  more in the round; one only connected is `near` (`gone.who_near`), said beside «the server itself» and its guess.
  «Who woke my disks?» (agent/desks/watchman-diskwakes.php, data/watchman/wakes.json; Ms. Protocolli's up to 1.95 — the
  step `wakes-watchman` moved her logs-wakes.json; who a process is: agent/lib/procwho.php, shared with «What holds the
  array?»): in his tick, only while hired and
  the array runs — disks.ini every `WATCH_WAKE_INI` s (a rotating disk asleep → awake is a wake), `/proc/diskstats` every
  `WATCH_WAKE_LOOK` s only while an HDD sleeps (moved counters = asked for → a capture of /proc's state-D tasks, capped by
  time and count; never a stat or walk under /mnt, no getfattr); names (docker ps, smbstatus), cron lines due and
  Unraid's «read SMART» time come later from the job `watchman-wake-name`, whose answer only his tick writes into the file;
  the tile always — without a rotating disk it says there is none (all flash); machine names and paths on his page
  only, never in the agent's log. **Unraid's own look after a wake** (emhttpd's smartctl/hdparm, `hdparm -C`,
  smartctl in standby mode; `sensors` unless a `drivetemp` hwmon exists: `watchmanWakeReaction()`) is never a
  cause, only said apart (`unraid`; 1.68.0's records read the same way). Who reads only what never reaches a rotating
  disk is left out, said nowhere (`watchmanWakeBystander()`: Fanboy's control unless a drivetemp hwmon exists — a slow
  NVMe sensor keeps it in state D —, the `nvme` tool; older records too); somebody merely waiting (`maybe`) never hides
  shfs or the open-files fallback, it ranks last. Writes don't wait (page cache, the kernel's
  flush): a writers' list while a disk sleeps (files open for writing there, every `WATCH_WAKE_HOLD` s, budgeted; their
  write counters every look) gives «wrote to it»; a user share's file by the disk shfs holds it on; a plain program by who
  started it (`by`: Unraid, its web page, a plugin, a user script, a terminal); a capture that found nobody looks again
  `WATCH_WAKE_AGAIN_LOOK` s later. **The trail** (`trail`, `watchmanWakeTrail()`, only in the job `watchman-wake-name`, never the
  tick): what was written on the woken disk itself around the wake, by folder (count, bytes, first/last time; at most
  `WATCH_WAKE_TRAIL_DIRS`) — a hint, not a cause; only on a disk awake now (a pool: every member), for a wake of the last
  `WATCH_WAKE_TRAIL_LATE` s. btrfs: the tick notes each disk's generation from `/sys/fs/btrfs/<fsid>/generation` when it
  falls asleep (RAM), the job asks `btrfs subvolume find-new` after it (the mounted tree and every writable subvolume that
  changed; read-only snapshots and `.btrfs-snap` left out); XFS/ZFS: `find -xdev` over the disk's own mounts for folders
  changed since it slept (`.zfs` pruned), then their files — bounded (`WATCH_WAKE_TRAIL_*`), `cut` said. The office's data
  folder is left out. Folders only on his page.
  **Expected wakes** (2026-12-04, the owner: what is wanted isn't reported): a wake whose time falls inside a run of the
  office's own moving — Jack Streamer's live fetch (its RAM marker `jack-playing-run.json`, kept in his memory with when
  it began and was last seen; then `mediacache/live.json`), his EmbyCache or gather run, Ms. Moverelli's Smart Mover or
  joint run (`watchmanFlowOfficeRuns()`, the data flow's records: real runs only, process still there) — or up to
  `WATCH_WAKE_LIVE_TAIL` s after it is kept with `expected` (`jack_live`, `jack_run`, `moverelli_run`; additive): not in
  `totals` (the metric), the warning light or the tile, never told; in «Every wake» one quiet line «expected: <desk>».
  Unraid's own mover and a wake before the run (the playback's own) stay wakes. `testWatchmanWakeExpected`.
  **His page (1.96 «einfacher», Fable's nw196-einfacher.md):** 12 tiles over the 19 areas (`WATCH_TILES`,
  `WATCH_TILE_KINDS` in watchman-cats.php; page state `tiles`, each entry/tip/rule/answer its `tile`) + «Watch book»
  (everything done, «Only incidents») + «Schedule». One meaning per colour (`WATCH_TILE_WHY`: red/yellow what waits,
  green «!» an advice, green learning, grey can't look); «Only what waits for you» = red and yellow. Each thing in one
  place: what waits, advice and «Known: …» in its tile; what is always in order and what you had him remember in the
  setup of its tile; done in the watch book. Answers: «All right, remember this» / «… this time» · «Something like this
  is always all right …» (one button, a choice) · «That was an incident …», each followed by an undo line (`ack_undo`,
  `rule_remove` undo, `serious_undo`). A tile's switch and re-learn act on all its areas (`tile_off`, `relearn {tile}`).
  Old routes redirect (`TILE_ROUTE`).
  **Areas, settings, exceptions (1.96, the concept «Der Nachtwächter in 1.96»).** Every kind and posture tip has exactly one
  of 19 areas (`WATCH_CATS`, agent/desks/watchman-cats.php; `watchmanCats()` makes each area's light from his state — level,
  reasons `cat.why.*`); the page: `Office.light()` tiles in `Office.sections({filter})`, an area's section, a second page
  «Setup» (`#/watchman/setup/<area>`). **data/watchman/rules.json** (agent/desks/watchman-rules.php; written only by the
  user's clicks, tolerant — unknown keys and rules kept, only exactly-shaped ones applied): `set` (only what differs from
  `WATCH_SETTINGS`: numbers with bounds and unit, switches, choices — a choice with `kinds` makes new entries told or normal at
  once), `rules` (≤ 300, ≤ 50 an area; `on` in one of its shapes — key, ip, net, user+net, machine, source, file, cmd,
  share, disk, open, prog, tunnel, pair/admin + ip|net, vpn, sender (+iface), network, series (+dataset), dataset, vm, script,
  cause, thing (+max_c: the new abilities' thing across days and boots, below), like (a container's name with a placeholder, with its
  `rights`, below); `opt` makes it a threshold where the data flow is judged), `off` (areas switched off: what comes there is made
  normal; listed in «Everything changed» — since 1.96 the Team Lead shows nothing of his book but the router's log gone
  silent and the posture tips' count: no «n open incidents», no areas off), `known` (your lasting answers, a fingerprint each, 3.4). **Re-learn** (step 17,
  agent/desks/watchman-relearn.php, actions `relearn` {cat|all, rules, settings} and `relearn_back` {name}): a take-over in
  small, never keys simply deleted — what it takes is written to `data/watchman/aside/<Ymd-His>-<area|all>/relearn.json`
  first (never deleted; brought back within 7 days, then renamed `…-back`); open entries of the area noted `by: relearn`
  (they stay in the book, `WATCH_JOURNAL_HUMAN`); what needs a look is learned by the round it starts (`state.relearn_pending`
  → `watchmanRelearnApply()` before anything is compared: logins from the syslog's start plus the partner doors' addresses,
  the containers, the flash cut from the server itself's ld.so.preload, the host by sub-part …); the data flow's series and
  marks, the router files' positions (read again in learning mode), the hardware (its round as at a take-over) by the action;
  `state.relearn[cat].at` is each flow area's own learning start (its light `relearn_flow`), the mirror goes to the flash at
  once (`by: relearn` counts like an ack). **One place lets
  through:** `watchmanRulesApply()` in the round after the serious incidents, before anything is told — only new entries,
  never one with `again` older than the decision, never one of a chain forming, never `_must` («always tell»: half a share,
  200 000 files in an hour, `WATCH_FLOW_MUST_PART`/`WATCH_FILES_MUST`); a rule's line counts up (a state met again unchanged:
  no hit). Where an entry joins many things the rule works at the source instead: thresholds in `watchmanFlowCompare(…,
  &$judge)` (the six judge sites), snapshots in `watchmanSnapRuled()`, a network's new devices and the router's settings in
  watchnet.php (`watchnetSet()`/`watchnetHits()`), hold and wakes by side kinds (`WATCH_RULE_SIDE`, their lights only). Offers
  (`watchmanRuleOffers()`) are computed by the messenger and looked up anew on `rule_add` — the page never sends a net or a
  name (but a placeholder, next paragraph); the narrow ones only, broader ones by hand (`WATCH_HAND`; the dialog suggests the names he already has — page
  state `hand_names`, `watchmanHandNames()`: no new read), more clearly asked for `WATCH_RULE_ASK` and
  `watchmanRuleAskThis()`. Hits in state.json `rule_hits` (the night's added at the handover). The night shift reads a copy
  (`RUN_DIR/watchman-rules.json`, the flash's after a reboot). An older office doesn't read rules.json: it tells again
  (louder, never quieter); entries noted by a rule stay noted. **His history** (agent/desks/watchman-journal.php): lines
  noted by himself or a rule go after a quiet week (or while the book is over its bound) into
  `data/watchman/journal/YYYY-MM.jsonl` (append only, 13 months, 8 MB a month — what doesn't fit is counted and said); the
  book keeps what is open and what a person answered; the page reads it on demand (action `journal`). No migration step:
  everything new is a new file or key with a default.
  **Containers whose names change (2.1.1, agent/desks/watchman-like.php):** `on.like` is a name with a `*` the user typed
  (`watchmanLikeClean()`: ≥ `WATCH_LIKE_MIN` fixed characters first, only a container name's characters; `watchmanLikeMatch()`: string
  functions, never a regular expression; desk.js `likeClean()`/`likeFits()` answer the same, `testWatchmanLikeName`), nothing is
  recognised by itself — `watchmanLikeGuess()` only fills the field. All six container kinds; `rights` = the container's flags
  (`watchmanContainerTokens()`) there at the yes: at an entry that container's, by hand those of the open entries it fits (none: no
  right). The page sends back what it showed, else `watch_like_changed`. It lets through what has no right beyond them; one with more
  is told, its entry says so (`p.like`, `p.more`). The same placeholder again widens the rule (`was` for the undo). **Nothing grows with
  the names** (`testWatchmanLikeYear`): one line of the book per placeholder (`watchmanLikeNote()`), the baseline marks what a rule
  let in (`like`, `new`), forgets it once gone and — the rule lifted — tells it again (`watchmanLikeSettle()`), the data flow after a
  day. The image isn't compared; data flow, vulnerabilities and wakes of such containers aren't covered. 2.1.0 keeps the rule
  unread and tells the containers again.
  **The new abilities (1.96, the concept's 11):** each in a file of its own — watchman-hw.php (B the hardware's counters:
  hw_mce, hw_ecc, hw_aer, hw_throttle, hw_kernel from /proc and /sys, this boot's counts in `RUN_DIR/watchman-hw.json`
  shared by day and night; C known CPU faults: watchman-cpu-faults.json, tips cpu_fault, old_microcode; E the disks' wear:
  hw_wear from Unraid's SMART files via `waSmart()`, data/watchman/hw.json a point a day, 90 days), watchman-heat.php (D
  hw_hot), agent/lib/logsigns.php + watchman-signs.php (H: host_oom, host_crash, host_flood, hw_io; a USB disk waking up —
  one READ error at sector 0, emhttpd's «online» for it within `WATCH_SIGN_WAKE` s, nothing else of it near — is a plain line
  done by himself, `by` usb_wake, its own key: `watchmanSignWakes()`; from the `WATCH_SIGN_WAKE_DAY`-th wake of a day
  told as hw_io; only a USB disk's error waits a round for its «online»; the same one error at most `WATCH_SIGN_RESET` s
  after the kernel reset, lost or found the disk's own USB port or a hub above it — `watchmanSignUsbPorts()` from
  /sys/block — is `by` usb_reset, same key and count; in the watch book both fold as `hw_io_quiet`, never with real errors), watchman-disks.php
  (2.0.4, next paragraph), watchman-boot.php (F
  flash_boot, ld_preload) and watchnet.php (G net_gateway, net_dns), watchman-vuln.php (A vuln_known, tips unraid_newer (2026-11-28: Unraid's own update check, /tmp/unraidcheck/result.json — releases.unraid.net is never fetched, its site terms forbid automated access),
  software_eol; off until switched on; «maybe» is never an entry since 2026-11-23 — the page's list `vuln.unsure`, a CVE
  record's ADP ranges read when its CNA named none; then NVD's CPE ranges (CVE API 2.0, no key, only the unsure CVEs, 40 a
  day, one every 6.5 s: watchmanVulnNvdReduce(); one timeout is noted and the next id asked, two in a row or a 429/403/5xx
  end the day's part, none starts past WATCH_VULN_NVD_TIME; 2026-11-26 the home server's software in the name table: a
  product's version from its image's ENV (`env`, `image` to restrict it) or, for the images its `oci` names, the OCI version
  label in its `oci_form` — cache `vuln_images` v 2; Synology DSM in virtual-dsm by its storage's dsm.ver (`file`,
  watchmanVulnFiles(): every disk behind it awake, no link, state.json `vuln_files`), judged by build numbers; `self`: a
  lower bound, never «affected» — unsure, reason `lower`; 2026-11-26 a second source in its own part file
  watchman-vuln-advisories.php: the projects' GitHub repository advisories (api.github.com, no key, source `ghsa` with its
  own status/back-off), asked only for the products found in a container here whose name table entry has `ghsa` (repo —
  WATCH_VULN_GHSA_REPO before any URL —, package names, `unnamed`, `skip`), sorted by publication, at most
  WATCH_VULN_GHSA_PAGES pages by the Link header's cursor (2026-11-28: with the CVE records at most WATCH_VULN_GH_HOUR GitHub
  requests in any hour, status.json `github`; a 403/429 or x-ratelimit-remaining 0 ends the day's GitHub part), kept in feeds/ghsa/<product>.json (`v` 1: high and critical only,
  at most WATCH_VULN_GHSA_KEEP; `cut` + `floor`: a version below it is «older than what he kept»), «only when newer» for a
  one-page list, WATCH_VULN_GHSA_TIME; the maintainers' range read as one lower and one upper bound or a version alone
  (`after` in watchmanVulnRange() for «> X»), anything else unsure (reason `ghsa`) unless past every fix; affected rows the
  tip `software_vuln` (advice) and the fold `vuln.ghsa`, unsure rows join `vuln.unsure`; state.json vuln_look `ghsa`,
  `ghsa_here` (additive); a CVE CISA's list has for the product is left to it. Round 2: «and below/above», «=>» read as
  operators; a list with one bound per release line read per line (watchmanVulnGhsaLines(); line = major.minor, or the
  one line the list names for the version's major); words still not comparable with a CVE decided by its CVE record, then
  NVD (watchmanVulnGhsaByCve(); the job wants those CVEs after the exploited list's — watchmanVulnGhsaCves(), judged anew
  from the files so a settled one stays wanted —, NVD after the list's unsure); the page shows one row per advisory,
  program and version naming its containers. Same day: the CVE records' part bounded by
  WATCH_VULN_CVE_TIME, status.json written at the job's start and after each part, a record that came in the job (`pending`
  in the last look) asked of NVD the same day; the page shows a container's version as judged (`shown`, look rows `clean`)
  and a `build` product's value as «Build …»); «long fixed» below WATCH_VULN_FLOOR — the kernel line of the .plg's min
  Unraid; an older office's open vuln_maybe lines close quietly). Their entries live in **book-more.json** (`WATCH_KINDS_MORE`, every kind
  newer than 1.95 — an older office never reads it, so never drops them; `watchmanLoad()`/`watchmanSave()` treat both as one
  book). The hardware has no ATT&CK technique and never joins a chain. Settings (`WATCH_SETTINGS` hw, host, lan.dns,
  vuln.maybe — kept in the file's shape, no longer shown or read; the defaults the constants the steps hard-coded — the heat reads its keys of set.hw itself); the rule shape
  `{thing}` names what an entry is about across days and boots (`watchmanRuleThings()`: a sensor, disk, program, port,
  module, device, the CPU, a CVE, a product), `{thing, max_c}` a sensor up to so many °C; asked more clearly: flash_boot,
  ld_preload, net_gateway, vuln_known, hw_mce, hw_ecc, a whole product.
  **Disks and pools that fail** (2.0.4, watchman-disks.php on `agent/lib/diskstate.php`, the look and its memory in `agent/lib/disklook.php` (2.1.0, shared with Dr. Hippocrash), tests/diskstate-tests.php on what Unraid 7.4 and OpenZFS
  2.4.4 really showed: tests/fixtures/diskstate/). **No disk is ever read for it.** `hw_unmount`: `fsStatus` «Unmountable…» — Unraid's `monitor` never
  reads it. Its texts are the same for a new empty disk and a broken one, so what counts is what ran there before (`state.json` `disks`: `mounted`
  by disk id, `places` by name — a rebuilt disk is new and holds the old one's data; at his very first look also the pool's `uuid` and the backup
  engine's disks-seen.json). Situations: lost, lost_place, emulated (told at once), retyped — another type chosen, encrypted or not: a line, told after
  `DISKSTATE_WAIT` —, unsure — nobody saw it, nothing ran there: a line after ten minutes, told after a day (`DISKSTATE_UNSURE`) —, locked (a line).
  A pool whose disk is gone stays his while its section is in disks.ini. `hw_member`: a pool's device that doesn't work, whatever the pool calls
  itself: **with OpenZFS 2.4 a device that fails while in use is FAULTED under a mirror and a pool that both stay ONLINE** (only one missing
  at the import makes them DEGRADED), and Unraid's own status leaves special devices out. DEGRADED where nothing else may fail = maybe the only good
  copy: `bare`, never «replace it». OFFLINE counts like any failure (Unraid sets it itself). A device that is gone is never called by the
  letter it had (`former`; its name from `members`, else the pool's one empty place). btrfs: its chunks and what it is doing from /sys/fs/btrfs (RAM), its
  devices by `btrfs --format json device stats <mount>` (ioctls only, awake pools, once a round). An encrypted disk of the array is «mapper/md2p1» in disks.ini and
  `dm-1` in /sys: `diskstateHolds()` asks the kernel for the name (never looked at before 2.1.0; what its counters hold at the first look is no news). **Only agent/lib/btrfssys.php reads in /sys/fs/btrfs, and only what is on
  its lists — never below `<uuid>/devinfo/`**: after a missing device was removed, Linux up to 6.18 at least leaves its folder there without what it stands for, and one read
  is a kernel oops that kills the reader and may keep the array from stopping (2026-12-24; `testNothingReadsDevinfo` is red for any other place in the code that names the folder;
  `btrfs filesystem usage` (space.php) reads there by itself, only for devices the kernel still knows; not `btrfs filesystem show <uuid>` either: it reads
  every disk when it doesn't find the UUID). `missing`; back but
  behind (`returned`: the kernel shows nothing of it, only who saw it missing knows) until a scrub begun after that found nothing at all — a read-only one
  writes «corrected» as well (`diskstateScrubClean()`, /var/lib/btrfs); growth of read/write and of checksum errors (`errors`, `checksums`); nothing new
  while `exclusive_operation` says that the user replaces or removes one. **What Unraid does itself at an array start without a pool device** (recorded, 7.4.1):
  raidz: `zpool offline`, its place emptied — plugged in again it stays out until it is assigned again, then wiped and filled anew; btrfs mirror: made «single», the
  device and its place removed; ZFS mirror: `zpool detach` — all looks healthy after that. So a pool that bears less than before because a device left it is told
  (`shrunk`, `diskLookPool()`, memory `built`): an alert when the disk isn't connected any more, else a warning, nothing when each of them has another place in Unraid; who left goes
  by the serial (a ZFS half left alone takes its mirror's guid). **He never says which disk is the old one, and never sends anybody to erase one** (the review of 2.0.4): the
  one that is missing may just as well hold the newer files (a half fails, the other goes on for days, and at the next start it is that one that is missing). `split` — «may show an old
  state», the only thing said of the pool then — when its generation (ZFS: the status' `txg`, the last change of its make-up) is more than `DISKSTATE_SLACK` below the highest seen, when it runs only on
  disks that had missed something without one that hadn't, or when a member is missing though its disk is connected; until such a disk is back or the user answers. A btrfs that can't be mounted
  while a disk that once belonged to it is connected (recorded: «cannot import with misplaced devices»): its board names that disk (`old`, `diskLookOld()`; whoever is a member again is off the
  list), keep all, ask. `idle`: a disk in a pool's place, green in Unraid, and not in the file system (a replace btrfs gave up, a device it wouldn't add). Reserve = built for minus failed, over data, special and dedup, btrfs over
  every kind of chunk there is; null = not known: a resilver or rebuild runs, or a btrfs device's writes failed or it was away. Judged only while
  `diskstateReady()` (started, not maintenance mode); `zpool status -j` of Unraid's awake pools, 15 s. Told once and again when it gets worse than ever, healed
  and broken again (`known`), at once and as an alert from rank 2 (`DISKSTATE_RANK`); an answer is «this time» (`WATCH_ACK_EVENTS`), never an
  exception. **The stop boards** (`disk.stop.*` in public/lang: the office's own words, any desk may show them; which sentences: `diskstateBoard()`,
  the page gets them as `stop`): the diagnostics (`disk.stop.diag`) right before the first step (`diskstateBoardText()`, his page's `stopWords()`); **whoever does literally what one says never loses data** (`testDiskstateBoards`). ⟦Format⟧ is one button for all unmountable
  disks at once — every board near it says so. A new sentence needs its source beside it. Not looked at: an internal boot pool, pools that aren't Unraid's.
* **`hippocrash` — Dr. Hippocrash** (2.1.0; the same name in all five languages, without Mr. or Ms.). Two pages: the consultation, and the operating table (`#/hippocrash/table`, below), which has one operation and
  announces no other (`testHippoWords` looks for announcements in all five languages). **He writes to a disk in one place alone, the operating table (hippocrash-op.php), and reads one only when the user says so — a click, or the
  user's own schedule** (`HIPPO_ASKS`, below); no notification, no finding, no job for a colleague; a colleague is a plain link. hippocrash-look.php reads
  (disks.ini, var.ini, Unraid's own SMART readings, `diskLook()`, `waPoolRedundancy(…, known:, ask:)` — awake ZFS pools only), hippocrash-cases.php judges and
  hippocrash-loss.php reckons the loss, both pure (tests/hippocrash-tests.php on tests/fixtures/diskstate/). **One judgement with the Night Watchman:** the look and its memory are
  agent/lib/disklook.php; while he works here his memory is used through `diskLookKnown()` (what the user answered him counts), else the desk's own
  (hippocrash-memory.json: `diskRemember()`). **An answer** at the Night Watchman's is read through disklook.php alone (`hippoKnown()`): a pool that `shrunk` is then a quiet line on its card
  (`fewer`: «running with one disk less since …»), without an answer after `HIPPO_SPLIT` days — an answer holds for the disks it was given for: another one gone, or one more, begins anew (`hippoCovers()`, `hippoAnswered()`); a `split` — «may show an old state» — **never goes by itself**: red, after `HIPPO_SPLIT` days yellow with
  its date and a board of its own (`@split_old`), until it is answered or a disk that had everything is back. A Night Watchman hired later is shown it at his first look (`diskLookSeed()`: only he takes answers; `ans` in his memory says that he got one), and until then the desk's own memory counts. **He knows only what 2.0.4 knows and
  what was recorded;** everything else Unraid or ZFS reports is the situation `unknown` (`disk.stop.unknown`): an array disk in a state that isn't in
  `DISKSTATE_ARRAY_TRIED` (each entry names its recording in unraid.json, `testDiskstateArrayDisk`; not recorded: two parity disks, trouble while something is being built, truly broken sectors: `unknown`, the same on every card it concerns), a pool without a disk, ZFS counting errors on a device that works or knowing of damaged files
  (`diskstateZfsErrors()`). **The boards are the office's** (`diskstateBoard()`); `DISKSTATE_PARTS` says per sentence whether it forbids, explains or is a step, so his page puts «leave
  alone» and «next step» apart without a second text (`testDiskstateParts`: as many letters as sentences in all five languages; a name goes in after the text was taken apart). His own
  sentences (`board.*`, `HIPPO_PARTS`) are for counters and the old state alone; the diagnostics are the first step of every board (`disk.stop.diag`, `diskstateBoardParts()`). **Growth, never the count** (`hippoCount()`: steps of 30 days per serial or btrfs device; a value that fell starts
  anew; a clean scrub ends btrfs'; the list is `WA_SMART_GROWS` in agent/lib/where.php, the Night Watchman's too) — but sectors a disk can't read right now (`HIPPO_PENDING`: 197) are a suspicion at any number. Unraid's own count at his first look
  is «since the array was last started», never «in 30 days» (`found`). **An array disk that fails** (`diskstateArrayDisk()`, recorded on uso-test4, 7.4.1, 2026-12-24): `disabled`, `unbuilt` (a rebuild stopped before its end), `parity_off` — all three only while no other array disk
  shows a fault (`hippoFaults()`), for they send to a rebuild —, `overrun`, and `exposed`: **without a reserve Unraid leaves a dead disk DISK_OK, green and Mounted, only `numErrors` grows** (from 0 at every array start:
  `hippoErrors()` adds the runs up). `exposed` only for errors that came between two looks since the array was started (`fresh`, for `HIPPO_FRESH`) or a disk that is gone — an old count never turns anybody red —, and never while Unraid is
  building; whoever is out beside it is `beside` and has no board of its own. **Gone:** `disks.ini` still names a device that /sys/class/block no longer has (`hippoGoneDevices()`): never «nothing stood out». Started without its failed disk, a data place has no device, id or idSb left (`diskstateAssigned()`: DISK_NP_DSBL on a data place is never an empty one; 2.0.4 counted it so and
  promised one more failure). A parity disk that was there within 30 days and isn't any more: `parity_gone`. Verdicts: bad, look, wait, unseen, asleep, ok — never «healthy» (`testHippoWords`). **Loss:** `one` none | all | gone | held (failed, computed from parity; `last`:
  one failure more takes it) | unknown, `why` a code (lang `loss.why.*`), null and unread are `unknown`, never a protection — nor is a reserve that needs a disk with faults: with as many of them as there is spare reserve it is `unknown` (`hippoLossSick()`, `doubt`; parity itself: `hippoParitySick()`; pools: `hippoPoolFaults()`). Shares: `is_dir` and one entry of the top folders of a disk (an empty
  folder is no loss), at the end of an examination only, by a process of its own for each place (`job hippocrash-map`, ended after `HIPPO_MAP_WAIT` s: a dying disk may hold it, never the agent); before the first one «not known»;
  never on a disk that can't be mounted, has errors, is computed from parity (that would wake the others) or lies in a left-out place; hippocrash-map.json, an entry of another disk
  doesn't hold (`hippoMapNow()`). Saved: `backupProtectionInfo()` with the copy's own time; local snapshots and copies on this server don't count, folders the copy doesn't hold are named (`less`: `hippoLess()`, at a partner `lacks`) and such a share is not saved whole (`hippoWhole()`).
  **No backup set up at Mr. Backupsy's** (no settings.ini, or he was let go and his settings stayed for Mr. Restori: `hippoSavedAll()`) is `unset`: not known, never «none», never red, said once a place without a number (`loss.unset`), and of the
  record's own place too (`hippoHome()`: `unset`) — whoever backs up in another way is told nothing that isn't so (the owner, 2026-12-30; 2.1.1; `testHippoUnset`, tools/ui-clicks.mjs `unsetDoctor()`: the whole page, the sheet, the search, in five languages). **The look is a process of its own** (`job hippocrash-look`): `refresh` answers at once with the
  last state and `looking`, the page asks again; one that takes longer than `HIPPO_MAP_WAIT` s is left behind (`trouble`: hung), one that ends without a result — its exit code, or for the page no state newer than its start — is `failed`: the page then says
  so above everything, and nothing on it is green. A data folder that is full or read-only: the state goes to RAM (`hippoRamFile()`, `unsaved`), his memory stays as it was; a pool that gave no answer isn't asked twice in one look. The agent never waits for a disk.
  **The examination** (hippocrash-exam.php, `job hippocrash-exam`): «Examine now», or the user's line in office.cron (`scripts/job.sh hippocrash` only sets a mark in RAM, his tick starts it when nothing is in the way; off until the user sets one; a mark older than
  `HIPPO_DUE_WAIT` is left out and said). Disk after disk, each written down at once: SMART values and what it knows of self-tests, table, mark, header, then the shares — not of a place whose disk was left in peace. Everything he may ask a disk is `HIPPO_ASKS`, one list, every line of it reading (`testHippoReadsOnly`: no other way to a disk in his
  files, nothing opened for writing). Left in peace: a disk with a fault (`hippoExamIll()`; that it can't be mounted or opened is none by itself, `HIPPO_CLOSED`, as long as the record has its table: that examination finds the cause), a sleeping one unless the user wants it woken (also one that went to sleep by itself: `-n standby` first), one whose serial isn't sure (`hippoSureName()`: twice there, or none). It doesn't begin, and ends before the next disk and the next folder, while the array is built or
  checked, the mover moves or a job of the office runs (`hippoHolds()`), or when the user cancels it (`exam_stop`: a mark in RAM, `hippoExamStop()`): never in the middle of a disk, so nothing half gets into the record. Why it ended or never began stands in `last.why`, each with a sentence (`exam.why.*`). The page itself reads RAM and `/sys` alone; what the user
  asked for is said where the click was, before the agent answers (`begin()`, `workLine()`), and its end once as a toast (`ended()`).
  **«Investigate»** (hippocrash-why.php, `job hippocrash-why <place>`, action `why`, under the examination's lock, ended after `HIPPO_WHY_WAIT` s): why a place can't be mounted, only on the click. Its head lists what he knows (`HIPPO_WHY`) and by which signs; everything else is `unknown` with a `code`, each with its
  sentence (`found.code.*`, `testHippoWhyWords`). **An answer needs two signs that don't come from one another, and nothing may speak against it:** a foreign mark (`hippoWhySigns()`: of any kind, a second copy too), a line of the kernel's on this file system (for `mark` any of XFS's, even of a mount that went well: `tried`), the type set in
  Unraid, the disk's record or what the place was mounted with before (`hippoWhyNamed()`, `hippoWhyBacked()`) each make it `unknown`. Better «I don't know» once too often than advice that costs files (`testHippoWhyAgainst`). `HIPPO_WHY_HOLD`: the codes whose board warns of a step the office would else advise.
  Two boards rest on a lab, and their sentences say what it means for the user, never what was measured (2027-01-01, a virtual server, Unraid 7.4.1): `mark`: the place's type from «auto» to «xfs» mounted the disk, every file the same, and changing it writes nothing onto the disk; were it a ZFS after all, Unraid says «wrong or no file system», so back to «auto». `log`: deleting btrfs's log cost up to 695 files that had been confirmed as written; read only and without the log all the others can be copied first. The encrypted type wasn't tried, so its sentence doesn't say so.
  `hippoWhyRead()` reads the disk itself (sdX, `start` and `spot` of `HIPPO_ASKS`), never mdXp1 nor what is open on top of it: those ask all other disks for what they can't read. It stops at the first question without an answer; a disk with counted errors isn't read. The pure part (`hippoWhyStands()`, `hippoWhyJudge()`,
  `hippoWhyAll()` for a pool) checks XFS's, ZFS's, btrfs's and LUKS's own checksums and XFS's root folder: **two marks side by side say nothing** — on a real ZFS disk an old XFS mark can stand in front, so only the one that is alive counts, and both alive is `unknown`. Before a disk is called empty the places of second copies are read (`hippoWhyCopies()`), and he never says
  that formatting is right. A table that fits another sector size or a longer disk isn't missing (`hippoWhyOdd()`: an adapter). Where the disk has lost the layout the server works with, `/sys` is the last place that knows it: it goes into the evidence, and no restart is advised. `zpool status` only when ZFS's own list in RAM (kstat) has that pool's number and no disk that could be in it sleeps. Nothing is
  mounted and no `zdb`, `sgdisk` or btrfs tool started: a few bytes say the same. The answer lies in RAM (`hippoWhyFile()`) and holds for that serial, type, message and start of the array (`hippoWhyStart()`) only. Measured on a virtual server (Unraid 7.4.1, 2027-01-01, a real array disk behind md): a clean stop and start leaves `sbEvents` and `sbUpdated` as they were, so the last line of `array-events` tells one start from the next; the beginning and the end of a parity check move both on, and the answer goes then too. Looking read from that one disk alone (sdX), not from md, parity or another disk. An unfinished one is there from the start (`hung`), so a disk that never answers isn't «nothing found». It is kept before the disk's record is brought up to date
  (`hippoWhyRecord()`, `testHippoWhyRecord`): that reads an array disk as itself as well (`hippoRawMarks()`, no `wipefs`), and neither the table nor the mark of a disk nobody has seen mounted here ever goes into the record as the good one (`hippoFileTake()`: `blind`, the page says so); a whole header is copied all the same where the switch is on, it may be the only one. The other way round the record counts as a second sign only when he saw the disk mounted himself (`ran`, since 2.1.2).
  After `kernel` and `adapter` the record isn't touched: the table on the disk is a good one there, and an examination would call it gone. **An encrypted disk that is still open while neither copy of its header is whole** (`held`) goes before everything else: once closed it never opens again. One of LUKS2's two copies is enough to open it (`half`). He offers no repair, and no text may hint at one.
  New signs: record them on loop images on a test server (tests/fixtures/hippowhy/disks.json: how, at the top of tests/hippowhy-tests.php) and test what looks alike.
  **The disk record** (hippocrash-file.php: format and rules at its top): place, size, partition table as raw bytes of both ends and in `sfdisk`'s words, the marks of its own file system, `besides`: what else stood there when all was well, `[uuid, type, t]` each (`t`: since when, 0: from the beginning; what comes beside a running disk later is taken in and shown as new, page and row); data folder and flash. Whose a mark is say the server's uuid, the type the disk runs with and the record, never `wipefs`'s order (`hippoOwnUuid()`: an LVM's comes before an XFS's). A mark in `besides` is known but never missed and never written back: whoever wipes an old signature on purpose hears nothing of it. An entry from before 2.1.2 has all marks in one list; whose each is say its bytes, but the other one's uuid is nowhere in it (`hippoOwn()`: uuid null) — until the running disk is examined once more the blocks would stop, and page and sheet say so beforehand (`hippoSheetBeside()`). Back on 2.1.1 and forth again is the same: that one puts all marks into one list and leaves `besides` as it was, so its own and somebody else's together there count as not known. **What is good is replaced only by what is whole and surely belongs there** — the same disk, the same uuid, or «That was me»: a table or a mark that is gone or
  another stands beside it; a table that is provably meant (`hippoTableIs()`) or 30 days old takes over, a mark never by itself, and nothing at all from a disk that can't be mounted (no table, mark, file system or header, and a mirror's half stays one); the last three tables are kept. What the data folder lost comes back from the flash, and the headers' switch is then unknown, not off; whatever writes the record takes along a disk only the flash knows (`hippoFile(true)`: the folder may have come back from an old backup). A button is for the disk that was shown (`hippoMeant()`: place and serial). **Headers** of encrypted disks
  only with the switch on, never on the flash, never on the sheet, off = deleted; looked at in every examination. One that is broken, another disk's or has other key slots never replaces the good one; the one before it stays until the new one proved itself (`hippoHeadTake()`), and one put aside because the disk is another one by now until the server was started since and works without it (`hippoAsideOver()`): time alone deletes none. As long as the disk is open with the header the record knows (`hippoHeld()`: the dm device's uuid, RAM), nobody made it anew: the kept one stays the good one and «That was me» isn't taken for its mark. One place aside: with another header in it, the one that is over stays where it is (`over`: no alarm, no block). LUKS2 keeps two copies: one of them broken is no alarm (`head_half`). Whole but for its mark (`hippoMarksBack()`: the record's put back in memory, on zeros only) is the mark's case, not the header's: the sheet has that way back without a kept header. LUKS1 has no checksum: there what no new password changes (`mk`, bytes 8 to 207) has to be the kept one's too. A header's download goes through the mailbox like every answer, so it lies in `mailbox/` in the data folder for a moment, next to the headers themselves. Before going back to 2.0.4 and removing the plugin there: switch the headers off, for 2.0.4 doesn't know `hippocrash-heads/` and leaves it. A header is judged only where the good table has its partition (`hippoThere()`). Nothing of the record
  goes into a report: report.php takes no state files, Unraid's own diagnostics (7.4.0) no plugin's files. `hippoHome()` says where the file lies and whether a backup has it: only what the settings and the engine's results show.
  **One advice a disk:** a table, mark or header that is gone explains why a disk can't be mounted or is missing in its pool, so those cases become a sentence of it (`hippoOneAdvice()`); its board is put together by `hippoFileBoard()` in one order: leave alone, the sheet and the header, the diagnostics, copy what matters, only then write back. A way back is promised only
  where the sheet has one (`way`).
  **The sheet** (`hippoSheet()`, `hippoSheetMarks()`, `hippoSheetHead()`) is all there is of a way back: he runs none of it. Lay out the good bytes, save what is there, write, compare; each block names its disk itself, is one command that ends with `OK` or `STOP`, and forgets its names at its end (`unset`) — a block left out or a slip in its first line must never write
  onto the disk before it. Its rules: no number in a block says where or how much (sizes come from the files laid out and from the disk itself); what is saved is what is written over; by serial (`/dev/disk/by-id`), an array disk's mark and header through `/dev/mdNp1` after the serial was asked of that place, or parity wouldn't know of it; marks only where zeros
  stand. **Before it writes, every block asks what is there today** (`hippoSheetKnown()`: `blkid -p` after `blockdev --flushbufs`, **and always `wipefs -n` as well**: blkid gives one answer, and not always the one that counts. 2 isn't «nothing»: it says the same over two file systems at once. 0 without a word stands over a partition table, a virtual machine's disk in the partition for one, even with an XFS beside it. One uuid alone may have another file system behind it, blkid stops at the first RAID, LVM or LUKS. Until 2.1.1 the blocks wrote over the first two. wipefs can't be asked about a piece of a disk, so the table's block lays both its ends into a file with a hole between, `hippoSheetCopy()`: each piece is read once, its length looked at, and what is in the file compared with that piece — a line lost on the way would leave a hole, and a hole says «nothing». **Never with the disk again, and no block asks that two looks at a disk be alike**: it may be running, and its file system writes into those very places (`testHippoSheetRuns`, a writer beside the blocks). The table's block asks at the good partition's place, at every one of today's and over the disk's first half: what an old RAID or ZFS left at its end is no reason to stop; a partition table is allowed at the beginning of the whole disk only. No block reads from the keyboard (`</dev/null`), but the header's last one for cryptsetup's question): nothing, or what the record knows by its uuid, its own or one in `besides` — a wipefs that fails or is missing, something without a uuid, anything else came there since: STOP. **And before it asks, it tries to read** (`hippoSheetReads()`): blkid and `sfdisk -d` answer a place they can't read as if nothing were there. blkid reads up to 2 MiB from the
  beginning and from 1.5 MiB before the end of what it is asked about, however big that is; so `dd iflag=direct` reads 4 MiB at both ends of the partition, for the table of the whole disk and of every place it asks about, and a byte too few is a STOP. A partition of today's table that reaches past the disk's end is asked as far as there is a disk (asked for more, blkid says «nothing» even over an ext4). For the table blkid and sfdisk must have the same name for what is there, or blkid none (`PMBR`, a GPT's first sector alone, counts as none): else there may be partitions nobody asked about. No line of a block ends with a backslash or inside quotes that an empty line would change: pasted with CR LF an empty one follows each (`testHippoSheetReads` pastes every block that way into a terminal of its own, with LF, CR and CR LF, bracketed or not). Zeros alone are no proof: an old btrfs
  mark fits into a new XFS and breaks it. The uuid stands in the pattern itself (`[0-9A-Za-z-]` only, else no block). Seen by the examination already: no blocks at all (`hippoStranger()`, `sheet.no_other`). A header is for the uuid the record goes by; when that became another one, it is put aside (`hippoHeadOver()`). For an encrypted disk the sheet says the mark first, then the header — but a header he calls broken at once: the mark alone before a broken header has a type for blkid and no uuid, and the header's block stops at that. **cryptsetup writes even when it only reads** (LUKS2, one copy broken: `isLuks`, `luksDump`, `luksHeaderRestore` before its own question): the header's block asks a copy in /tmp alone and compares uuid and the main key's checksum — after `reencrypt` the uuid is the same and the old header would lose everything; `testHippoHeadBlock` runs it with the real
  cryptsetup, and nothing in agent/ or plugin/ starts one. Raw bytes, never `sfdisk <table`: it asks, may wipe a mark, refuses a disk in use and writes an MBR other than it was. No blocks for a parity disk, a pool of several disks (in the lab a btrfs mirror gave wrong data afterwards, without an error, even after a scrub), a disk that moved since the examination: named with the reason. In the file broken by `Office.paperCommands()`, on paper and in a PDF left out (of a PDF's text layer not one block came out as it was); the downloaded sheet has a
  script of its own for its copy buttons (`COPY`), no address in it. `testHippoSheet` runs every block, as on the page and as on paper, on images. **A change to a block needs the lab again.**
  **An old sheet** (`hippoOldSheet()`, 2.1.3): the browser makes the file, so nobody knows who has one. Where a version of `HIPPO_OLD_SHEET` ran (office.json `updated_from`) and the record is older than its end, his page says to replace it, first with *Examine now*, then with the way to the sheet, until «I know, thanks» (`sheet_known` in hippocrash-file.json: when it was said, good for every version that had ended by then; 2.1.3 wrote `true`, which counts for 2.1.0 and 2.1.1 alone). 2.2.0 added 2.1.2 and 2.1.3: their sheet writes the table from before over a partition that was moved. A block that turns out dangerous again: its versions into that list and into the text, nothing else.
  **What a slip may do** (`testHippoSheetLines`; each of these ended in an OK over a broken disk): `if … ; then`, on a line of its own `echo OK; else echo STOP; fi`, never `&& echo OK || echo STOP` — after a line that makes no sense a terminal reads on, and says the OK alone. The `; then` ends the last step's own line: there twice, a last line without it ran again whatever had failed before (a write without a question asked, or an OK by its own success). `conv=fdatasync`, never `conv=fsync`: one letter less is `sync`, and fills up with zeros. `zcat`, never `gunzip` with a file: `-d` for `-c`
  puts the only copy of the header away. The mark is written from a file that was read again (`.new`), after what stood there was laid beside it (`.old`: exactly those bytes, keys lie right behind), and at the end blkid, asked for that type alone (`-n`: another's mark may stand beside it), has to name the record's uuid — so without one there is no mark block. It looks at XFS's and btrfs's checksum, which wipefs doesn't: a mark put back before a broken superblock is a STOP, not an OK. LUKS and ZFS it takes at their word. The header is compared with the disk but for its file's last 4 KiB: LUKS1 rounds the file up,
  cryptsetup writes back to the last key slot only. **Parity:** what an accident did past the array (`wipefs /dev/sdX1`) stays wrong in parity when the good bytes come back through md the normal way; so those two blocks set `reconstruct` around the writing (`hippoSheetParity()`: `mdcmd set md_write_method 1`, and a `trap` gives back what `mdcmd dump` said it was). The driver does so only
  while no other array disk works, a parity check included, and spins all of them up; with another disk missing it would reckon that one's bytes wrong: the sheet says both (`sheet.a1`, `a2`).
  **The lab** (2026-12-28, Tower, Unraid 7.4.0, util-linux 2.42.4, loop images; the blocks pasted into a real terminal, not a character changed): XFS, btrfs, ZFS, LUKS1 and LUKS2, each laid out as in the array (MBR, 512) and as in a pool (GPT, 4096) × 5 accidents (`wipefs -a`, the first 32 KiB zeroed, `sgdisk --zap-all`, a foreign GPT, a foreign MBR),
  running and after a restart: tables 100 of 100, marks 20 of 20, headers (gone, half, only their key slots) 10 of 10, 20 files the same each time. A second partition beside the data: 12 of 12. **A disk Unraid starts from too (7.3) was never in the lab:** disks.ini names it twice, as the pool's and as «flash» (type Boot), with one serial and one device — one disk, not twins (`hippoFileDisks()`, `boots`); it is in the record by its pool's partition, and has no block (`hippoSheetOf()`: `way`). Which partition a pool's data lies in is never guessed (`hippoDataPart()`): Unraid's word while it is mounted, else the record's as long as that partition begins where it did, else the only one there is; `part` 0 = nobody knows: no mark, no header, no block. Partition, marks and uuid of the record go together: from a disk that isn't mounted none of them is replaced by what was read in another partition (`hippoElsewhere()`), and nothing is read through partitions the kernel has from another table than the disk's (`hippoKernelHas()`). A foreign table seen since is no reason to withhold the table's block: it asks each of today's partitions with blkid. **Formatted since**, each file system over each, in the same layout and another: 144 blocks, all STOP, not a byte changed; `reencrypt` begun or done: 3 of 3 STOP. The question alone: 464 accidents, none
  refused; it writes nothing (the loop device's own counter; md, disk and parity on the virtual server). Outside an examination 0 reads on the array's disks (`/proc/diskstats`, look and page). Slips in the table's blocks (a letter, a line, the order): 20686 runs, never an OK over a disk that isn't whole. A virtual server, Unraid 7.4.1, a real md driver: written back while running and after a
  restart, accepted by Unraid; with the array stopped the mark's block says STOP; an old sheet on a disk formatted since or at another place: STOP; the mark and the header (LUKS2, encrypted by Unraid itself) with `reconstruct`, whatever way was set before: 20 of 20 without a parity error, the way as before also after a no, Ctrl-C, a closed window and a failed write; with other disks reading hard
  or a parity check running the errors stay, nothing gets worse. **Places that can't be read** (2026-12-30, a virtual server, util-linux 2.42.4; loop images behind the device mapper's `error` target, 4 KiB each; the blocks before and after the change side by side): XFS, btrfs, ZFS and LUKS2, each as GPT and MBR with 512 bytes a sector and as GPT with 4096.
  189 disks with one or two such places (at the disk's or the partition's beginning and end, 2 MiB into it, at the mark, in the header, where a new partition with ext4 begins): the blocks before wrote onto 124 of them, now 189 STOP, not a byte changed. The accidents without such a place, and one with a place nobody looks at: as before, and the disk afterwards byte for byte what it was with the old block.
  The table's block reads 8 MiB a place it asks about and 8 for the disk (32 MiB with one partition), the mark's and the header's 8 MiB. Known gap: a Mac's table over a GPT with 512 bytes a sector: the end of the first sector (55 aa) is still there, blkid and sfdisk both call it an empty MBR, and the block goes on (it writes the table's places only). The same for a GPT made with another sector size (4096 on a disk that now says 512): both see its first sector only, nobody asks its partitions. **Two file systems at once** (2027-01-01, Tower, util-linux 2.42.4, loop disks with 512 and 4096 bytes a sector, whole blocks, the disk's checksum before and after): an XFS over an old ZFS signature and a real ZFS with XFS's first 4 KiB in front, where the record knows a btrfs, another XFS or (the first of them) a LUKS2: the blocks of 2.1.1 say OK and write, table and header alike; now STOP, not a byte changed. The right disk, a zeroed table, an empty disk, a record with `besides`: OK as before. The same way, with the record of a btrfs, an XFS and a LUKS2: a GPT or an MBR in the partition (the blocks of 2.1.1 write over both, header included), a fresh XFS over a LUKS2, the second half of a LUKS2 alone, ext4, exFAT, swap, LVM, a RAID superblock, its own XFS with an LVM, a RAID or an MBR beside it: STOP, not a byte changed (over LVM and RAID blkid alone had stopped too: it names those first). With an old ZFS signature in `besides` and its own gone: OK. A 16 TB disk (sparse): the copy takes 12 MiB in `/tmp` and a tenth of a second. **The right disk while it runs** (XFS, btrfs, ZFS, an XFS in a LUKS2; a writer with `sync` every half second, each read from the disk 45 ms slower): table, mark and header 20 of 20 OK each. A header put back differs from the one before only in key slots nobody uses: they are zeros then (`hippoHeadLean()`).
  Seen once and never again (0 of 420 repeats): a btrfs mark written, the block's last question to blkid not answered with the uuid, so STOP.
  **With the blocks as they were before the question:** MBR with XFS in the array, GPT with btrfs in the array and as a pool;
  marks of XFS and ZFS and a LUKS2 header through md, parity without an error. Without its table a pool disk is «Unmountable» after a restart, an array disk went on (Unraid tells md where the partition begins): the page says so for 7.4.1 only. **Not tested:** another array disk missing meanwhile (from the driver's source); Unraid 7.3's bash, other versions of blkid and sfdisk; a pool with an MBR in Unraid;
  real disks; a self-test on a real disk; whether the look's `btrfs device stats` reads from an awake pool. **Doesn't come back:** a disk formatted anew; what a foreign GPT wrote over in the last 33 sectors of an MBR disk whose partition reaches the end; anything overwritten beyond the first 32 KiB; a header when the switch was off;
  a password newer than the header. **Known gap:** formatted anew, then that table deleted too, and its partition began elsewhere: nobody knows of it, the table's block says OK and changes some 80 bytes before that partition (block 2 has saved them).
  **SMART** (hippocrash-smart.php): disks without a place (`hippoFreeDisks()`, devs.ini) get their values (an examination reads them too) and self-tests, nothing else: no patient, never in the disk file. Unraid gives the names dev1 … anew, and its reading bears only the name: only his own readings count for them (`hippoSmartFile()`), by the serial — and only while `sure`: two in a dock may have one serial, and devs.ini may be older than the last plug pulled. An NVMe's temperature limits come with its self-test answer (`heat`). The rest: from the readings Unraid keeps in RAM, or his own from the last examination, whichever is newer; how smartctl reaches a disk is Unraid's own setting (`hippoSmartType()`). An SSD's remaining life only by its own word (`hippoLeft()`), an NVMe's limits only where the user set some. A replacement's size: `hippoNeed()`, for a disk that is gone by
  the record. **Self-tests** are the disk's own (`smartctl -t`, `-X`): one click, one start; followed every few minutes with `-n standby` (never wakes a disk); a result counts only for the test that was begun, one that vanished is never called passed, errors found stand until a thorough test passes (`hippoTestSeen()`); the date only when he saw it end, else «so many running
  hours ago». The fixtures are written after smartmontools' JSON, **not recorded from a real disk**.
  **The server** (hippocrash-server.php, `state.server`): from /sys, /proc, `dmidecode -q -t 16,17` and pci.ids, at every look, also with the array stopped; never `lspci` (it reads each card's config, and
  the kernel wakes one that sleeps for it), a suspended card's link isn't read. A card's speed is judged against the narrowest place on its way up (`hippoCardLink()`), a graphics or network card never by its speed now: they take it down by themselves; of a graphics card behind a switch (often its own: Radeon, Arc) and of a case outside nothing is said. Noticeable are
  only `HIPPO_SERVER_ODD`: `max_link_*` is what a chip could do, not how its card or slot is wired, and memory runs as fast as the CPU lets it, so a lower speed is said (`below`, `slow`) and never counted. A virtual machine (the CPU's flag `hypervisor`) shows what it was given. Read on a real Z890 board (2026-12-31); weak battery, slow memory, a card on fewer lanes, ECC, AMD, Radeon and Arc: made-up files only.
  **The operating table** (hippocrash-op.php, src/hippocrash-stopped.php; the owner, 2027-01-01) writes the partition table from the disk record back onto one disk: `hippoSheet()`'s four blocks `table`, `save`, `write`, `look`, **run exactly as they stand on
  the sheet**, the next one only after OK; only `write` and the way back have one step more, right before their first byte (`hippoOpGuard()`, below). Never a second version of their checks: a block that has to change changes for the sheet too. Nothing else is ever written (no mark, no header, no log: after the lab of 2027-01-01 only the table stayed). `testHippoOpCode` holds the code to that.
  *Only with the array stopped*, so there is no data folder, no mailbox and no agent: the record is the flash's copy, the night shift stays on for him (`hippoOpNight()`, his desk's `night`) and keeps the page's state in `RUN_DIR/hippocrash-op/state.json`; the web side hands it
  out, and a click is a wish in `ask.json`, taken within a second and started as `agent.php ramjob hippocrash-op look | write <place> <serial> <seen> | undo <operation>` — a process of its own (`setsid`): it survives the night shift, which ends when the array starts. In core.js
  `still[].page` and `Office.stillOpen()` let this one page open without the data folder.
  *Before the blocks* everything speaking against it is asked: `hippoOpNo()` from Unraid's files and the kernel (array stopped for sure: `hippoOpStopped()`, below; `hippoSheetOf()`, serial, size, errors; an array disk that a foreign table made `DISK_WRONG` is allowed only when `id` is `idSb`), `hippoOpHeld()` (mounted in any
  process's view, swap, holders, btrfs, loop, iSCSI target, ZFS, open by any process), a self-test, and the disk itself (`hippoOpRead()`: the record's file system with its uuid must stand where the good table says, by hippoWhyStands(); what stands there today must be what the page showed, `seen`). **All but the file system's own proof once more right before `write`**, after the entry in the log: a flash may take its time;
  the block itself takes about a tenth of a second and looks at the disk again. In doubt no; a new reason needs `op.no.<code>` ×5, and a way in `hippoWay()`. What he would say with the array stopped he says while it runs (`file.disks[].cant`): every examination makes the operation's own proof too, on well and on ill disks (`hippoProof()`, kept as the entry's `proof`).
  **Nobody asks the array's driver** (`/proc/mdstat`, `mdcmd`), not once and not with a time limit: with the array stopped Unraid loads `md-mod` anew whenever something about a disk changes (so after every operation here, at every assignment and at the start), and whoever reads `/proc/mdstat` in that moment crashes the
  kernel (`kernel BUG`, `md_seq_show`, Unraid 7.4.1, 2027-01-02): `rmmod` and emhttpd hang from then on, and no array starts before the server was restarted. `testHippoNoDriver` is red for either word outside the sheet's blocks for the running array; those ask the array's own device first, which isn't there with the array stopped.
  Instead: `var.ini` (Unraid writes `Starting` at once, 2 s before it touches a disk; an exclusive open still works then, so it says it too late), `/sys/class/block/md*`, and both again in the block itself as the step before the first byte. From there on the start waits: Unraid runs `event/starting` first and waits for it, and that hook waits for his job's lock, 60 s at most (`testHippoOpStart`).
  **While he works nothing allows the start:** from the click (`ask.json`, `step.json`: `officeHippoStopped()` looks at both, for the state may be from before) to the look that ends the job, `hippoMayStart()` says `wait`; a job that never said how it ended: `look` (`testHippoOpWaits`).
  *The table must not be an old one:* a file system that grew since the last examination doesn't fit into the record's partition, and with the old table back XFS and btrfs don't mount. The `write` block asks for itself (`hippoSheetFits()`: blkid's `FSLASTBLOCK` × `FSBLOCKSIZE`, for ZFS `zdb -l`'s asize plus 4.5 MiB; not said: STOP), so a sheet
  has it too (one printed before doesn't, and stays valid), and the operation asks before the block (`hippoWhyBytes()`, `long`). **Nor may it lead to where the file system was:** a partition editor moves it whole and leaves its old beginning standing, which looks as alive as the new one; the same file system at any other beginning today, by the table, a GPT's second copy or the kernel, is a no (`hippoProof()`'s `moved`) and a STOP (`hippoSheetMoved()`).
  Moved, then every table lost and the server started again, nobody tells of the new place any more: so a second sign of the file system must stand where it belongs (`hippoSecond()`, and the sheet's `hippoSheetFits()`): the superblock of XFS's second allocation group, btrfs's copy at 64 MiB (if it is that long), ZFS's third label; moving it overwrites or shifts them. Missing: `torn`, STOP. An XFS of a single allocation group has none, and isn't refused for it.
  **Nor over what somebody made since:** where no GPT begins the disk, but a whole second copy of one ends it that isn't the record's, the disk was divided anew and only its beginning got lost: `newer`, so `other`, and a STOP (one line before the `write` block's loop: it compares the last sector, no more). An MBR's entry keeps which GPT stood at the end when all was well (`over`); an entry without it refuses nothing for that. A sign of another file system in a foreign table's partition is a stranger (FAT, LVM and swap too); where the record's own stands whole and fits, only one that begins there is (`hippoWhyBegins()`): a label or a second copy farther in is what is left of an old one.
  *Known gap:* both copies of the new GPT lost as well, and nothing tells of a file system made anew, neither him nor the sheet: what stood there before shows through whole, and the record's table comes back over it. The same for an MBR's entry from before 2.2.0 (it has no `over`) on a disk that got a GPT since. So the question before the operation says it, with the day that table was first examined (`op.ask_since`): the flash keeps no later one, it would be written at every examination.
  *What stays unknown there:* moved farther than that sign lies from the beginning, both stand; LUKS and ext2 to ext4 have none that is asked for, nor has a btrfs under 64 MiB. LUKS says nowhere how long it is: a longer partition at the same place counts as grown, whether today's table has it, the second copy of a GPT whose first is lost, or the kernel that still works with the partitions from before; with none of them left nobody can know, and the page and the sheet say that (the `write` block itself sees today's table alone). With the file system's mark gone too the block can't ask, and goes on: there is nothing to mount then. Another table whose partition holds the same
  file system whole is no accident (`mine`, the state `alike`).
  **One state a disk, one way from it** (hippocrash-stand.php): the consultation's board, the record, the sheet, the operating table, the reception and the notice at the top all take `state` (`hippoFileStands()` while the array runs, `hippoOpStands()` while it is stopped, the same words) and `todo` (`hippoWay()`) from the agent; **no page works out advice of its own**. Nobody is asked what he can look up:
  where a table that isn't the record's leads (`hippoProof()`: `same`, `else`, `nowhere`) decides, and only `else` (formatted anew) and a lost partition ask «that was me». `hippoMayStart()` is the one answer to «may I start the array», for all disks together. An operation that went well is younger than what an examination found before it, so it ends `gone` and `changed` (`hippoOpLast()`); what comes next stands with the operation
  (`hippoOpPublic()`: `holds`, `steps`), beside every other board, and only while it is the last one on that disk. The advice at every place, each state with the array running and stopped: `testHippoAdvice`, rendered by the real page: consultation, record, sheet, operating table and the notice above every page (`officeHippoStoppedNotice()`).
  A new sentence there has to be put into `HIPPO_SAYS` or `HIPPO_QUIET`, and every sentence that allows or forbids the start is held word for word in five languages (`HIPPO_START`): a «not» more or less shows in no key. At `forum` the sheet keeps its blocks, for whoever helps there needs them, and says above them and at the disk that nothing is to be written back. An operation that went wrong, and the array started since: `examine` comes before every other advice (`hippoOpOpen()`).
  **The yes is proven, never left over:** `hippoMayStart()` ends in a list (`$proven`), every line of it has to hold for `start`, and its `default` is `unknown`. No job runs and none died, somebody looked since this stop; `mdState` is exactly `STOPPED`; every place of disks.ini, the empty ones too, has the disk Unraid expects there (`idSb`; `hippoOpPlaces()`, pools are judged by their places, `mdState` doesn't count them);
  every disk with a record has its table **and** its file system **and** a key area not known to be damaged (`hippoProofLess()`, the state `mark`). Disks he never examined are no reason against it, and are named. What Unraid itself would change (`empties`, `emulated`, `rebuilds`) is «is that meant?», anything else it says sends to ⟦Main⟧. Of a pool of several disks «longer than its partition» is no finding: each says how long the whole pool is.
  **One answer to «restart the server once»**, running or stopped (`hippoRestartFirst()`): only while no other disk speaks against it, for after a restart the kernel no longer knows the partitions of a disk that lost its table; else `later` with that disk's name. The same answer running and stopped but for two cases, whose reasons stand at `hippoRestartRuns()`.
  **Every no has a way out** (`else`): a disk that is missing or was replaced may be dead, or that may be meant — `hippoStartElse()` says what then, «start without it» only where Unraid says so itself (`DISABLE_DISK`, enough working parity disks); a restart that has to wait names the examination only when it can settle it (`hippoRestartWay()`; one with read errors is left out every time), else the forum with the diagnostics. `hippoPairOut()` asks it of every pair, and examines once more to see that the step leads on.
  *A server with pools alone* has no array places (`SYS_ARRAY_SLOTS` 0); stopped, 7.4.1 writes `STOPPED` there as well (seen on a real one); Unraid's own page (ArrayOperation.page) takes `STARTED` too, so there fsState and the missing devices decide (`hippoOpNoArray()`). Unraid's automatic start is said beside every «restart once».
  **`testHippoPairs` holds both:** every situation on one disk, alone and beside a second one, from the raw files to the sentences of all places; what has to come out stands in its own table (`HIPPO_PAIRS`) and is never taken from the code; `testHippoPlaces` has every word Unraid writes for a place.
  **Right after an operation** Unraid still says of that disk what was true before (about 10 s in the lab): for `HIPPO_OP_SETTLE` seconds its `main`, `absent` and `unknown` are `settle`, «one moment», no yes either.
  **The notice at the top** (`officeHippoStoppedLine()`; core.js `stillLines()`): `first` puts his sentence in bold with its button before everything else, `stop` (he speaks against the start) leaves out what works again once the array runs.
  **An examination that was refused, or left nothing behind,** says so beside its button until the next one (desk.js `unheard`), never a toast alone. Of two ill disks the one nothing runs on any more stands first (`hippoStands()`) — but one whose board says to leave the array running or to copy first (`HIPPO_HOLDS`) comes before every one whose way is to stop it (`HIPPO_STOPS`), and that one's board says so before the stop (`hippoTurn()`, `hippoCopyFirst()`). A new sentence about copying or stopping belongs into one of the two lists (`testHippoUrgent`). What is left to hope for where only the forum helps: `hippoHope()`, and only there. No answer of the night shift for 20 s (`TABLE_QUIET`): the page takes back every yes and every button that writes.
  `hippoStartSays()` names an answer for every state and every reason, and whatever it doesn't know is `unsure`; `testHippoMayStart` reads the states, reasons and Unraid's words for a place out of the code and is red for a new one. Only a disk looked at since the array was stopped counts as well. What he found on one that has no place now stays found through every further look, and on the flash (`hurt`, `hippoOpHurt()`), until it is back and looked at.
  **Another table with the same files is taken over in silence only when every partition of the record is still in it** (`hippoLost()`): else it stays `alike` with what it lost, `table_less` says so (red where Unraid starts from that disk), and «that was me» decides. Written down by a version that didn't ask where it leads: `asked`, examined first. The record keeps `HIPPO_WAS` earlier tables beside the good one.
  **One bad place costs one disk at most:** every disk is examined and looked at in a `try` of its own; where only the proof can't be read its table and marks are written down all the same, with the proof `unread`.
  *What he says afterwards is what stands on the disk*, not what the block or the log said: `half`, `astray` (the block said OK and this disk didn't change), `block` (nothing written), `log: false` beside a good end; an entry left at `writing` is judged by the next look (`hippoOpIs()`). How it ended, when the flash takes that no more, stays in RAM (`late.json`, `hippoOpNoted()`): no finished operation is called broken off while the server runs. An entry left at `undoing` carries the disk's look once taken back (`to`): a look that finds exactly that ends it as `undone`. A write broken off in the middle counts as done once a look finds the good table there. A way back broken off doesn't by his own look right after it (`own`), for as long as nothing of it was written the good table stands there anyway: the user's next look settles it, and until then it is «look first». Times alone never decide that: both can lie in one second or in two, and the answer was once the one and once the other.
  What was still to be done is asked anew whenever a page asks (`hippoOpPublic()`): restart once, the parity check (`hippoOpChecked()`). What he saw, and why he did nothing, count until the server or the array is started (`hippoOpLooked()`, `hippoWhyStart()`). With the array running the steps are `files`, `examine` and `parity` (or `restart`), with it stopped the first one is `hippoMayStart()`'s answer. After a start of the array his state is from before (`old`, `hippoRun()`): until the first look, which comes at once, nobody says «nothing stood out».
  *A restart with Unraid's auto start on* (7.4.1, seen 2027-01-01): a pool disk without its table: the array starts, that pool is «Unmountable», nothing is written. An array disk without its table: Unraid reckons its size as if it had laid the disk out itself (the same for 3 TB with and without its GPT),
  so the array starts and the disk runs (real 16 TB disks with Unraid's GPT wiped too, no parity). Only where that size or the place differs (a foreign table, a GPT on a small disk) it stays stopped: «Autostart disabled (device configuration change)», and a start by hand may rebuild the disk. Hence «may start by itself» (`op.auto`), said only while a disk is still ill.
  *The backup* lies in `/boot` under the sheet's name, is read back past the cache and compared before anything is written; a name that is taken stops the block. *The log* (`hippocrash-ops.json`, flash; `hippoOpTick()` copies it into the data folder) has the entry before the disk is touched, so a broken-off operation is known: it is repeated from the page,
  and its way back still leads to what stood there first (`hippoOpFirst()`). **Both are written down by the stick itself before the disk is touched** (`hippoOpFromFlash()`): `sync -f` alone leaves them in the stick's own memory, on FAT only an fsync sends the flush (a power cut took the entry; `testHippoOpFlush` counts on a real FAT). A backup no entry tells of is named on the page (`hippoOpLeft()`). *Undo* only while the boot, the array's start, the kernel's count of writes to the disk and both its ends are what he left. `blockdev --rereadpt` is asked a few times (udev has the disk open right after a write), then «restart once», never written again.
  *Known:* the start waits for a mere look too, 60 s at most. Of the `write` block's several `dd` only the first asks `hippoOpGuard()`: on a disk that takes more than 60 s for them the table's end may still be written after the start — the right table, on the right disk.
  *What remains:* nobody can keep Unraid from starting the array in the moment he writes; the job isn't stopped then, and the array's start finds either table. Tested on image files with every refusal (tests/hippoop-tests.php), in a real Unraid on virtual SCSI disks (LIO). Its demo states: `node tools/hippocrash/demo-op.mjs` (shape: `testHippoOpDemo`).
  Demo states come from his own code: `php tools/hippocrash/demo-states.php` in a copy on a test server.
* **`cleanup` — Ms. Dustdevil.** «Where is what» (operational advice, **never security**; read only) and «Tidying up» (what a
  drill or restore left: only what his journals name). **Reserve is what is left, not how it was built** (2.0.4): `waPoolRedundancy()`
  (`tolerates` now, `plan` as built, `out` what failed, null = not known, `unread` = asleep or no answer) and `waParity()` (`works`, `off`, `emulated`, `left`; `present` only
  counts the disks), both on agent/lib/diskstate.php. **Her tour on schedule** (1.78, off by default): job `cleanup`
  (`job.sh cleanup` → `job cleanup-tour-due`, a mark in RAM); her tick (`clScheduledTick()`) tours as «Tour» does —
  `whereTour(false)`, then `clScan(false, true, true)`, never with wake: what sleeps is left out and named
  (`clTourAsleep()`); the last one in `cleanup/schedule.json`; her tile «Schedule» at the end of her rooms
  (`#/cleanup/schedule` → `tidy/schedule`). No notification (she sends none). No advice on ZFS's ARC or VM RAM (owner 2026-10-25). **«Storage»** (2026-11-04, a section with its tile `#/cleanup/where/space`, no third tab): agent/lib/space.php, the
  part «space» (`cleanup-space.json`, action `space_refresh`, the tour brings it too, her tick looks every `SPACE_EVERY` — as a process of its own, `php agent.php job cleanup-space-look`, read back when over)
  and its history `cleanup-space-history.jsonl` (a point a day per pool, the array, data disk and boot device, 400 days);
  read only and only what is awake — disks.ini for a sleeping disk, `zfs list -r` of the awake pools, btrfs usage of an awake
  pool, Docker's build cache (below) while its place is awake, Ms. Moverelli's split and Ms. Snapshotini's counts from
  their state files; a share without a ZFS dataset or a du is «not measured» (null, hatched), never 0. Inline SVG. **One treemap, levels by click** (`spaceStage()`, `cl-map-*`): `mapView` null = the shares, each with what its map knows drawn inside (fetched after the first draw, the largest first, in `mapTrees`); inside a share `mapView.path`; every level the same stage, `squarify()` and 3 000 inner rectangles, 360 high at the top, 480 inside, 400 on a phone. Files (never folders, rests or strips) carry a relief: one gradient a stage, a second rectangle over each from 4 units, switch `map_relief` (browser). A share sized by ZFS with snapshots: its content over the walked part, the snapshots a hatched strip by their share of the cell (a walk never sees them, a du's size doesn't hold them). What's inside (agent/lib/wheremap.php): a scan only on the user's click or «Scan all…», after the wake question (action `where_map`; the job `cleanup-map-scan`, one at a time, a child polled by `whereMapTick()`, dropped from the queue at a restart), `cleanup-where-map.json` (part «where-map»: queue, running, per share at, took, nodes, bytes) and `cleanup-map/<share>.json` (`?a=part&desk=cleanup&part=where-map&share=`); lstat only, no symlink, no `.zfs`, no mount but a ZFS child dataset of the share's own; a folder keeps its 48 largest files and 500 largest folders and folds the rest («… n folders and m files», drawn hatched with those counts and its total, never as an empty area; `d` in `r` = folders among them, 0 when a map has none), a file under 1 MB **and** under 0.2 % of the share goes into the rest, at most 30 000 nodes (then the largest alone, by a size floor over the tree; many of one size over it: those ties folded or 24 children a folder, whichever keeps more); the total goes into the sizes store like a du's. «Where is what» never
  paints red what comes back at every start: /etc/cron.d, Docker's own data without volumes carry their source's protection
  (`waCronPlace()`, `waDockerImage()`); «not backed up» only for what a restart loses (lines added to root's crontab, a
  cron.d file no plugin writes); the cron place counts job lines in its head and RAM rows, files on the flash row. **Never deletes right
  away:** renames into the hidden `.UnraidSecretaryOffice-trash` on the same filesystem (datasets via `zfs rename`),
  `manifest.json` per run, put back or empty; Docker images/build cache can only be removed; nothing while a backup runs; things
  in use can't be chosen. Old `_…-trash`/`_…-restore` names read for good, never written (`storeroomIn()`, `officeHiddenNow()`).
  **Can an image be downloaded again?** (2.1.2, K27; `clImagePull()`, the entry's `pull`): by `RepoDigests` of `docker image inspect`:
  one there = yes, none = built or loaded here (`false`). Docker's containerd image store writes a digest next to every name, a built
  image's too, and it is the image's own id: then `null`, «I don't know». The page says «can be pulled again» only for `true`
  (`imageLines()`). **What holds the lock** (`busy_what`, `clBusyWhat()`): a drill, a restore or a folder made a dataset (`convert`) is never called a backup, nor each other. **A build cache
  nobody asked Docker about yet** (the record of 2.1.0 doesn't count) is said, with a button (`unknownCache()`).
  **What Docker says its data takes** (2.1.1, K22; agent/lib/dockerdisk.php, the ONE place that asks): never `docker system df` —
  it walks every container's layer and every volume, minutes on a server with many layers, and dockerd goes on counting after
  the asker gave up (measured on 29.8.2: the whole question's CPU, twice when asked again at once). The API is asked per part, `GET /system/df?type=…`
  (API 1.42 on; both answer shapes read), through `houseDockerApi()` (houseDocker()'s wait and quiet time, B15). **No expensive
  Docker question repeats itself while nobody looks (2026-12-31):** the build cache (quick, Docker's own records) is asked
  when someone opens or renews her page and after images or the cache were removed — never at the agent's start, from a tick or
  by her schedule (`clScan(ask:)`, `clBuildAsk()`); images, volumes and containers only on «Ask Docker» in «Storage»
  (`clDfAsk()`, a process each, one after the other, `CL_DF_WAIT`). **No answer is unknown, never 0:** said, the value before
  stays with its age, and only a click asks again — not the next visit, not a restart. Offered is what `/build/prune` without
  `all` takes: not `InUse`, not `Shared` (images hold it too), not BuildKit's `internal`/`frontend`. Cleared in the background
  (`clPruneBegin()`: a POST to the same socket, not `docker builder prune`, which takes the builder chosen in buildx; the
  daemon stops soon after the asker goes), once at a time; `RUN_DIR/cleanup-cache-prune.json` lets a new agent see it to its end.
  Removed images only free their space once the build cache lets go of their layers (`images_gone`): her page says so, with the
  way to its row, only while there is a build cache; «free» is never claimed, only Docker's own numbers.
  Other desks list storerooms as what they are; **only she writes there.** Her room «On the flash» (share .cfg files) also
  marks a cfg whose pool is gone (`pool_gone` against `/boot/config/pools/*.cfg`; writes fail with ENOMEDIUM) — checks
  `office_share_pool` (required) and `share_pool`; the cfg is never changed by her.
  **Leave places out** (1.95.0, agent/lib/skipplaces.php): the user's one list of shares, pools and the array
  (`data/office/skip-places.json`, read with defaults — none = the office as before; written only by her `skip_set`, unknown
  keys kept; a name no longer there stays on it). `officeSkipWhy()` is the ONE rule, every reader asks it (or
  `officeShareSkipped()`, `officeRootSkipped()`, `officeDiskSkipped()`): her du and map queues (also at their turn), the
  folder lists, her rooms (`clSharePlaces()`: `skipped`), the stray search (left-out pools not walked, shares pruned), her
  `measure:` finds, her snapshot hint, entries in a left-out place (`why` «skipped», never put away), waking (the tour's and
  her rooms'; the parity disks go with the array) and the wake switch's count. A share partly on a left-out place
  (`waShareSkip()`: `on`) is walked only on its one pool left (`measure` that path, «at least»), never through /mnt/user. Kept:
  the share's line, ZFS's numbers, Unraid's fullness, a stat of each share's top folder on an awake disk, her storerooms
  there (not measured). The Night Watchman reads counters only (no place walked) and doesn't ask it; nor do the other desks.
  A share whose folder on a ZFS pool is empty while its snapshots still hold ≥ 100 MB: hint `snap_only` (recommended,
  awake pools only, never the office's share, the partners' copies or a backup place), linked to Ms. Snapshotini's datasets.
  One Ms. Moverelli's run left standing because snapshots hold it (Smart Mover's status `kept`, `moverelliKept()`; she is hired):
  hint `snap_kept` (never a must — an empty dataset may be wanted), still there and empty by the same look; her next run
  removes it once the snapshots are gone. **The one thing emptied on its own:** Mr. Restori's drill copies (owner's decision) —
  an entry with his `drill` record (names, sizes, sha256 of the verified copies) whose folder holds exactly those, CL_DRILL_DAYS
  (7) after it went in, by her tick (sha256 read anew; never while a backup runs, on a sleeping disk, with neither desk hired);
  changed/added/unverifiable stays as plain content; an older drill's without sums is marked «empty it yourself».
* **`advisor` — The Consultant.** Whether the needed tools are there (unbalanced never suggested); monitoring stack (keeps only
  the office's dashboard file current). Plugins via `plugin install <url>` (pinned) as atd job; containers via Unraid's Add
  Container form — **the user clicks Apply**; refused while one of that kind/name exists; recorded for the watchman. An old
  `my-<Name>.xml` without its container: «Use the old one» (the form from it, `xmlTemplate=user:`, only his external's image)
  or «Prepare anew» (that file into Ms. Dustdevil's storeroom first, her manifest entry) — never written over. Object Lock
  probe HTTPS only. Kopia secrets only after explicit confirmation, through RAM to `docker exec -i` stdin; recovery sheet only
  in the browser, its steps in the order of «Onto a new server» (the old read-only path last). «After a total loss» in his
  Kopia guide (`lostGuide()`) is core.js's `Office.kopiaBack` with placeholders: this Kopia's own values would be the new
  server's. **Never logs into a web UI or HTTP API.** Network settings he explains, never changes.
* **`restore` — Mr. Restori.** **Never over something still there without asking; everything replaced is put aside first, never
  deleted.** Planned against a fresh look, confirmed with the plan's token, run by atd under the engine's lock, journaled, stops
  at the first failed step; «Put back» = the recorded undo only — a copy he started and never finished (an array stop, a
  power cut) is noted, and «Put back» then removes it into Ms. Dustdevil's storeroom through her helpers (never deleted); a
  program holding a file open blocks a replace (he never ends one). Lists only awake ZFS pools. **A snapshot counts for a folder
  only when it holds it** (`rsLocate()`, W4-1: a share on two pools, the folder on one): ZFS's `.zfs/snapshot/<name>/<rel>`
  (a dataset's own top always), the btrfs moment's folder, looked into on awake places only (a ZFS snapshot always through a
  read-only mount of the office's own, never `.zfs`: restore-mounts.php, «Snapshot automounts») — his count, «newest», each
  place's latest and the dialog's moments come from that one list; a sleeping ZFS pool shows what held the folder at his
  last look (`held` in his file), never a look now. **His kept look marked `outdated`** (`rsRunTick()`, only while he is hired
  and the engine's data folder is awake; `apiLook()` then takes his look anew at the page's next ask, never the tick): every
  `RS_RUN_EVERY` 30 s, settings.ini or last-run.json changed (a run ended, the setup applied) and the engine's lock free; and
  (2.0.0 round 6, the restore tester's N6) every `RS_HELD_EVERY` 5 s while his look saw the lock held — `engine.busy` or a
  `engine.holder` named (round 7: `rsEngine()` asks the lock twice, a plan or a check can come between) — as soon as it is free:
  a plan, check or dry run of Mr. Backupsy's changes neither file. The browse dialog with a pick and a grey button asks for his
  kept look every `HELD_ASK` 4 s (`heldAnew()`: `stored`, never `freshState`, nothing red), takes it anew only when the server
  calls it `stale` (at most every 10 s), and asks also while the agent is away (round 7): that answer is the only one that says
  he is back while a dialog is open (the page's beat rests). The button is grey only with its reason beside it
  (`restoreWhyNot()`). A missing share blocks; never a
  folder holding a running VM's disks; never starts containers; credentials only as variable names; partner pulls into a NEW
  dataset beside, never a `zfs clone`. **A whole share into an empty share** (agent/desks/restore-fill.php, USB piece F3): one
  copy step `fill` from the moment's top straight into the share, any number of entries (`RS_ENTRIES_MAX` holds only where
  each entry is moved, beside or from a choice); his own and Ms. Dustdevil's leftovers stay out, the copy leaves the share's root
  as it is and the step `share_root` right after gives it the moment's owner and mode (below), what uses the share stops until the copy is done, the room is asked before (per disk: the most on one). «Put back»
  only up to 60 entries — said in the plan; beyond that a broken-off one's only starts what was stopped (row key `starts`, the
  button says so) and the share stays «not complete». **Broken off** (killed, array stop, power cut) it is never «back»: `officeFillOpen()`
  (agent/lib/house.php) is the one answer for his journal, the share's row, a new plan (`fill_open`) and Mr. Backupsy's setup
  (`filling`). «Continue copying…» = kind `continue`, a new journal (`continue_of`, the old one `continued`), its step from the old `plan.json`
  (the journal names a mount that is gone), refused while the old rsync still writes or its source is gone — never from another
  moment. **Nothing anyone saves there meanwhile is written over or left out without its name**: rsync never touches a name that is
  there (`--ignore-existing`, every run). It looks at all names first and gets to them later, so a file saved in between would
  still be replaced: `--backup-dir=.uso-saved-<journal>` in the share, and `rsFillBack()` puts it back. Only the copy's own rsync is
  waited for before that (`rsFillWriter()`: the one with this `--backup-dir`, never somebody's own rsync into the share); whatever still lies in
  that folder when the step ends is named (`rsFillSide()`) and the step is never `ok` with it; after a server that went down the open fill names
  it (`officeFillOpen()` `saved`) and «Continue copying…» brings it back. **Emptied by hand, a broken-off fill is over** (`officeFillLook()`: every
  place of the share awake, listed and without an entry; asleep or unreadable = still open, never woken to find out) — for good:
  seen so by `officeOpenFills()`, the journal notes it (`fill_emptied`), so a share used again isn't «not complete» once more. rsync names a file only
  once it is whole, so what is there counts; its half files (`.<name>.XXXXXX`) go first, but only when they hold nothing but the
  beginning of `<name>` (`rsFillPart()`: the name alone proves nothing). After **another boot** (`begun.doubt`) everything since
  the last checkpoint (`begun.check`, every 2 min a `sync -f` in the background, none while in doubt) is compared by content
  (`--sparse` leaves a file with the right size and time and nothing in it), and only then can a shorter file be the copy's own.
  After the copy a second look (`rsFillTheirs()`) names what isn't as in the source: `copy_kept` (saved, changed, removed
  meanwhile), `copy_kept_dirs` (something else lies where a folder goes: all of it is missing), `copy_unsure` (in doubt, and the
  source can't be read any more); several of them: the first is the step's `note`, the others in `more`. Every name has a line in
  the log; the journal holds 50, its entry on the page gets up to 4000 (`rsStepNames()`). **rsync's exit 23** is a failed copy — except for a step with `target: true` (a copy that lies on a backup target; nobody sets it
  before piece F4): then the copy ended with the files it names (`rsMissed()`: every error line a read error rsync names, the source still there, a
  second dry run finds nothing else missing), note `copy_missed`, the list in `missed-<step>` (as `kept-`, `kept_dirs-`, `unsure-`); a VM whose disk is among them is not
  defined. Tests: tests/restore-fill-tests.php. **An empty folder in a state is not always a state** (2.0.1, F18; agent/desks/restore-gap.php): a parent's
  snapshot holds only the empty mountpoint of a dataset below it. `rsGapWhy()` says so by facts: the pool's history (`zpool history -i`:
  a dataset of that name lived at the snapshot's txg), the last run's `server/zfs-list.txt` — for the state of that very run, told by its name (`server/run.json`, the snapshot's name),
  never by the clock: the engine writes the list before it takes its snapshots; for another run's state it is only a hint
  (`rsGapHint()`, `note.files_empty_listed`) —, or a VM's folder without its disk; such a
  moment is no source (`gaps`, `gaps_why` on the folder; `ds` in a share's plan), a folder that really was empty stays one («empty here»).
  A step whose source held something at the plan (`holds`) and brings nothing is `copy_nothing`, failed. Answers are remembered in
  holds.json (`|gap`, `|empty`). «Swap it in…» names them too (`rsGapSwapNotes()`), a whole share's result repeats them (`rsGapAfter()`); an entry of a share that is
  empty in the state while something is here isn't ticked, and named (`note.files_empty_kept`); datasets deeper in a folder (`rsGapInside()`, from history, list and the live ones)
  are named in the plan and by the copy (`ds_gaps`). An entry that is a dataset here now and has no snapshot of that moment is listed with `none`: never to be
  ticked. The dialog waits only for sizes the agent has in `queue` or `running` (`sizesWanted()`, `sizesLost()`): one nobody measures is asked for once more, then said.
  Gone here, and a partner keeps a newer state than any offered: `newer_at` (`rspNewerThan()`, from the last look, nobody asked); what a partner's copy lacks by the last
  run's list is said before it is fetched (`rspUnitGaps()`, `note.partner_gaps`). A **ticket whose door lets this server in no more** is over (`rspTicketEnded()`: `ended`,
  `living` in his state's partners, no units): a partner that merely doesn't answer keeps its «as of». An empty folder left on one pool while its dataset lives on
  another is no gap. An app's or VM's own Kopia source has a share split over pools only where its snapshot's `uso-split` names it (kept in the restore's `target.split`,
  `rsKopiaCand()`): never guessed from the folders there. A history that can't be read in 5 s isn't asked again for an hour. **A share's top folder** (F34; `rsShareRoot()`): owner and mode from the moment, given back on an empty share
  (Kopia's «I don't know it», root 0555 of 1970, never, nor any root:root out of Kopia or a USB disk: the engine's `mkdir`; «Put back» does it as its very
  last step, so 2.0.0 has done the rest before it stops there), only said with the command on one with content; a foreign copy never brings set-uid.
  **What an app needs besides its data** (restore-again.php): its own Docker networks (F35; from the package's inspect; one a stack makes
  itself left out, by its own compose files: `rsaStackNets()`; the address range in the command only with a fixed address in it, and no command at all when that range
  is in use here (`rsaTaken()`, the kernel's routes): a macvlan network made again as a bridge takes the router's address), and for containers without
  template and compose file the facts to make them again (F39) — variables by name only, never a value. State key `networks`.
  **A Nextcloud brought back in maintenance mode** (F17; restore-nextcloud.php): the step `maintenance_off` stays open in its journal
  (`RSN_OPEN` notes) for 7 days; `rsnTick()` reads the journals only at the start and when a restore ended, and starts the job
  `restore-nextcloud` only while the container runs; it never touches one whose start script, `occ upgrade` or a backup run is at work, and
  only says `occ upgrade` when the image is newer. **A pull's place** (`rspPlacePath()`, F19) comes from the nearest dataset above that is
  here, so a copy whose dataset is gone can go home; **a Kopia restore's** `holds`/`lacks` (`rsKopiaHolds()`, F32, F16) from what lies there, never
  from settings a new server hasn't. **Only the partner left** (F44): `notAtTicket()` in desk.js names what the old settings had and the ticket hasn't; a share only its VMs or apps of which are there comes back in
  part (`unitsByShare()`, the same as step 7's `moveFacts()`); nothing once the settings in the place are this server's own.
  **What a unit's copy holds** (2.0.2): one source, `rspUnitMark()` (restore-partner.php) → `copiesHold()` (desk.js), for steps 2, 3 and 7, the
  share row's label and `rspUnitGaps()`. An app's or VM's unit is one dataset, as the engine sends it (`app_own_ds`, `partner_unit_dataset`):
  `unit_holds` (its folders in the copy; null: not known, the page says so) and `unit_ds` beside each app and VM; `own_ds` and `ds_in` beside each
  folder and old share, by the last run's `server/zfs-list.txt`: datasets of their own, in no copy around them. Never count an app's `folders` or
  `shares` as carried by its unit. Kopia and a USB disk are asked per folder (`offsite`, `taken`, the disk's own list).
  `unit_ds` is also the place of a fetched app or VM (`rspUnitFolder()`, «Now to its place…»); a share's copy of the run `ds_run` doesn't offer
  a folder that was a dataset of its own then: only its empty place is in it.
  **Sent, not looked at yet** (2.0.2, F10): his tick asks the partners when a run that sent something ended after the last look (also the very first
  one, or one while the agent was away); until the answer `partners[].units[].sent` is the engine's record - never «nothing there yet».
  **Only an earlier copy left** (2.0.2): a lost share is sent whole, the good copy goes aside, the new one doesn't get through. Then a unit has
  no `snaps`, only `old`: it is there (`rspChips()` with `n` 0; the page: `partnerNewest()` falls back to `oldNewest()`), named as what it
  is. Never ask `snaps.length` alone. A pull belongs to its moment (`pulledOf()`: snap and `old`), never to the unit. Swapping one in is
  allowed: nothing in common with the partner's present copy, so the next run sends whole (`pu_send`) or, without room, nothing
  (`pu_whole_room`). **What the ticket's partner answered beats the old settings** (`bySettings()`; `set.partners`, by name). **A look**
  that gets no answer to any question ends there and leaves `held.json` as it was but for `reachable`, `why`, `tried`.
  **What each state lacks** (2.0.2): a snapshot is named after its run, so `backupPartnerLeftRuns()` (history.jsonl, `left_out` per run) says it for
  every state, an earlier copy's too (`rspUnitGaps()`, one function for the dialog and the row, `rspSnapLacks()`). `left_out` names only what went to
  the partner in no way: an app's or VM's own dataset that travelled as its unit, or one set to off, is known from that run's `done` and its
  list. No record of that run: what other runs knew, as «perhaps», or that it isn't known. `rsKnownDatasets()` joins it with the last run's list for every empty folder on its way back (after a loss the last run knows
  nothing of what was lost). A restore with such a gap ends `warnings` (`RS_GAP_NOTES`).
  A name ZFS refuses blocks with the command that makes the folder (`rsZfsName()`, F8). Tests: tests/restore-gone-tests.php.
  **What never came back** (2.0.4; agent/desks/restore-old.php): steps 3 and 7 are made of the old server's settings, and with the first run here those
  are this server's own. `rsoKeep()` keeps what the page makes the list of (`data/restore/old-server.json`, root only) at each of his looks
  while nothing was ever set up here (`place.from` settings | packages, as `neverSet()`: with only the settings lost, the place holds this server's own); set
  up, his state carries it (`old_server`, a list per backup of an old server) and `oldLeft()` makes the same list with the same functions on that
  state (`withOld()` - never a second logic), above the steps, a tick per line (`restore.old_done`). A ticket that ended before the set-up keeps what it
  had answered, a USB disk of plain files taken over since what its list said (`rsoDisksKept()`). A list belongs to one backup of one server (`host` and `run_time`: a
  server replaced twice mostly keeps its name); one in use (`used`) is never replaced by another's, that one comes beside it. **One rule for «is it here
  again»** (`rsoHere()`), for every kind of line: a share, dataset or folder - something lies in it (what a Mac, Windows or Samba leaves at its top is nothing: `RSO_LITTER_RE`); a VM - defined; an app - its container or template and something in
  each of its folders (one empty or not there while another has data = `part`, `hollow`/`absent` name it: Docker makes a missing folder at a container's start, and one
  that always was empty looks the same - said, no alarm); a share or dataset that is here and empty = `empty`: on the list, no alarm - the office installed anew on the same server
  has them too -, but `missing` when its last moment at a partner held 1 MB or more (`rsoHeld()`; no size known: `empty`); a disk asleep, Docker or the VM service silent = `asleep`: not looked, neither here nor missing. What lay in no copy stands there until ticked, with
  what is here beside it; what had a copy only while it isn't here. Once it was (`back`) it is folded under the list by name (`seen`: nobody knows whether it is the
  old state), until that is ticked too. An app says «was at X» only when all its folders are there, else which (`paths`). A list whose server has this one's name never says
  «the old server». The overview speaks up only for what is surely missing. A ticket its partner never answered proves nothing (`moveFacts()` `unasked`, `had`: `ask`). A file that can't be read is said and put
  aside, never written over. `rsoNoApp()`: `no_app` beside a finished fetch of appdata: folders of no app in the last package, without the office's own.
  Printing looks anew first, and prints nothing when no new look came about. Tests: tests/restore-old-tests.php.
  **Shares and Kopia paths** (agent/desks/restore-paths.php): every share is a row (never
  the office's share or the backup place), step 4 with the share as owner; one path out of Kopia goes into a folder of its own
  in the restore folder first (`kopia show <root>/<path>` to browse, one directory per request, never in the tick; only
  `snapshot list`, `show`, `snapshot restore` — never `maintenance` or a policy), then beside or swapped like step 4; what lies
  in the office's share is only staged; a package Kopia brought back is an earlier version (`kopia:<journal>`). **Split or
not** he reads from the snapshot's tags (engine 2.80, `rsKopiaLayout()`): `tag:uso-layout` split (its parts in
`tag:uso-parts`, the part's name first in the path) or single | overlay | live (not split), an own source's
`tag:uso-split` (those shares as `<share>/<part>/…`); only an untagged, older snapshot is guessed from the folder names at
its top — then never swapped in (`restore_kopia_split_guess`); the drill finds a package and its local file the same way.
«When a Kopia source last went well» (`rsKopiaLast()`) comes from the engine's result file (`backupResults()`, its `good`),
the last 60 history lines only for a source the file has none for. **Onto a new server**
  (agent/desks/restore-offsite.php, state `offsite`): not set up here, he fetches nothing from Kopia himself — the page has
  ready commands. Their values come from this server's settings, on the new one from the old settings.ini and packages in the
  backup place (what was set, never what Kopia really copied); not known = a placeholder, never a guess, never a secret. Set up here with Kopia off,
  its parts are only a question to unfold (no partner either: the place is lost with the server, said so); open where a copy
  lies there or nothing is known. **A backup disk (USB, Kopia mode) is the one thing he reads himself there** (2.0.0, «Backup
  targets» in the Offsite tile, `targetsBlock()`; `kg.unset_disk` says the exception): like the partner's way, the office comes
  first (`move.s3_target`, by this server's own USB targets that got a copy — `state.targets.rows`, `rstLastCopy()`; nothing known:
  `move.s3_target_ask`). A copy on such a disk means the backup place is never «only here» (`onlyHere`, `s3_local_usb`,
  `s3_never_usb`), and a share or VM whose only copy outside is on a USB disk is never «no copy outside»: `moveFacts()` names
  them apart (`usbShares`, `usbVms`, `usbApps`, `move.s7_usb` — here by the level «USB disk» a run made, on a new server by the old
  settings). There each target in the old `server/targets.ini` (`rsPackageSettings()` `targets`) counts as having got what the
  engine copies to every one of them, «main» on or off: the shares in mode kopia and the apps and VMs with a source of their own
  (`taken` on each folder, `rsOffsiteTaken()`; a VM with every disk, `rsVmDiskTaken()`, `disks_else` — a disk that an ignore rule
  could leave out: null, not called saved). An offsite target keeps them like «main», a target in a folder of that server keeps nothing; a
  disk of plain files connected here is asked by its own list instead (`usb`, `rsfMark()`), not by the settings. An unencrypted disk (files mode): «Mr. Restori reads a USB disk of plain files» below. The
  words and commands are one block for his page and the Consultant (`Office.kopiaBack`, strings `kback.*`): every word quoted,
  `--mode=local` and the three `--no-overwrite-…` flags always, nothing that deletes; docs/GUIDE.md says the same way with
  example values. Tried with Kopia 0.23.1 on Unraid 7.4.1: a folder inside a source goes by the ID of the newest whole snapshot (by the
  source's name that folder itself comes as root, r-xr-xr-x, 1970; `list --json` also has the ones that broke off), a VM's disk gets `--write-sparse-files` only on XFS and Btrfs
  (`keepsHoles()`: on ZFS's 128 KiB blocks Kopia panics and leaves an empty disk). Data before the first start: `firstBack()`, `appFirst()`, the plan's `after.data_first`; never `appdata` as a
  whole, never the Kopia app. `rsFirstTick()` (every 3 s hired, 60 s not) and Mr. Backupsy's `backupFirstTick()` look for
  packages that come, on awake pools and disks only (`backupPlaceStamp()`), and end once he is set up; with packages here he says
  `setup_after` (to Mr. Restori) instead of `setup`. On paper `data-print-open` opens a fold and an element marked
  `data-cmd` (its text a command, nothing else) stands in lines a shell takes: broken only between two of its words, with « \» at the
  end, smaller letters for a word longer than the line (core.js, beforeprint: `Office.paperCommands()`); afterwards the page is as it
  was, and «Copy» always gives the one line. A sheet with a document of its own (the Consultant's, a file to download) calls
  `Office.paperCommands(root)` once when it is built. A value in a command goes through `Office.kopiaBack.word()` (single quotes only when
  a shell would read something in it), one the user fills in stands between them (`--access-key='<access key>'`: a key with + / = $
  stays one word). In print the office's colours are mixed from black on white (office.css). Tests:
  tests/newserver-tests.php, tests/newserver.js. **The file
  browser** (agent/desks/restore-browse.php, the restore matrix's gap 4): one folder of a moment per request (never in the tick),
  paged, searched; a link shown, never followed (no folder of the path may be one); a sleeping disk said, with «wake»; picks
  next to it, swapped in or into `UnraidSecretaryOffice/restore/files/<…>-<time>` (the share never made here); a partner's kept
  moment mounted read-only in RAM (`restore-peek-*`, unmounted at the job's end in any case) and only into that folder; my
  copy at a partner comes over whole first (the door sends units, never a path). **One named ZFS snapshot** (`zsnap`,
  `share`, `guid`: Ms. Snapshotini's link; `rsNamedFrom()`, `rsNamedMoment()`): asked by its name alone — none of the caps
  (`RS_SNAPS_MAX` …), no look into the others, one mount per request, only its own place (a pool asleep, also a dataset's mounted inside: that one named, before ZFS is asked); where
  its dataset lies says the mount table. Every folder and the pick carry the link's three fields; another guid under the name is
  `restore_snapshot_other`, and the copy step asks once more under its mount (`guids` → `sn.snapshot_other`). A pick into the
  share still says its other parts asleep: writing may touch them. **A dataset mounted inside** (here and in the usual browser's
  `name:` moments): its snapshot of the same name counts only when it was taken with the other one (`rsSameMoment()`: the same
  `createtxg` in one pool, or at most `RS_SAME_RUN` = 60 s apart — Sanoid's `recursive = yes` takes one dataset after the other;
  the engine's by their run's stamp), and then its own time is shown and its own guid goes into the step. Else the folder as it
  lay in the named snapshot; only the empty mountpoint there, or another moment's: `own_dataset`
  (`restore_browse_own_dataset`). Two datasets on one mountpoint: refused. His page never offers a `.zfs/snapshot` path to copy (said as
  `<folder>@<snapshot>/…`, `snapAt()`). `testRestoreEntry*`. **The matrix's gaps 6–12**
  (agent/desks/restore-partner.php, restore-libvirt.php, task/restore-gaps): an app's or VM's row pulls the unit holding it
  (said first: the whole unit) and then opens step 4 on it (the page chains them; the journal of a pull or a staged Kopia
  restore offers «Now to its place…» too); a pulled whole share is swapped in (`partner_swap`: the share's dataset aside
  whole under `<pool>/.UnraidSecretaryOffice-restore-<time>-<share>`, never a share of its own, the pull renamed into its
  place; refused while in use, under a running VM or an image, for the office's folders or inner datasets; put back swaps
  them back, removing the pull waits meanwhile); libvirt.img whole (`libvirt`) only with the VM service off and the image
  attached nowhere — built in a copy, the old image aside; the boot pool's snapshots are only named. **A silent job**
  (`jobStale()`, 30 min, the process still there): said on his page, a `job_stale` or `job_stale_drill` hint, one warning (`stale_told`); never ended by the office. **The drill:**
  throwaway containers only via `drillContainerArgs()` + `drillArgsSafe()`
  (`--network none`, no ports/binds/caps; too big = «not checked», never failed); refused during a parity check; a failed drill
  = one warning. Partner look from his tick, never a page request. **The flash archive's «Download…»** (`restore.flash_download`)
  is the one exception to «the web side never touches the host»: read-only, one file — `src/api.php`
  `apiFlashFile()` hands out only the path his state names when it is exactly `<backup place>/flash/flash.tar.gz` of the
  engine's settings (or of the place fetched from a backup disk into the office's share, 2.0.0), a regular file, no link on
  the way, resolved inside the place; a POST like every request, streamed as
  it is (no gzip, no copy), never through the mailbox; the dialog says first that it holds the licence key and the password
  hashes. Single files of the flash are never restored — download and copy by hand (`testFlashDownload`). «Kept for
  <partner>» names the apps and VMs inside each copy: read by his look job once per moment (`rspKeptPeek()`), never in a
  tick, never on a pool asleep; its list has a filter bar of its own per partner (words, kind, «only with apps or VMs»),
  so has «At <partner>» (words, kind); «Restored» (`journalBarRows()`): words, the kind of record as the bar's pick, how it
  ended as a second pick of the desk's own (a `part` of the note line). A start of one app or VM carries `target.one`
  {kind, name, to}: its record reads «VM <name> ← <partner>» (`journalOne()` reads older records of one too).
  «Start here…» of a share's copy into a share that holds data (`rspPlanInto()`, 2026-11-20): only the ticked apps' and
  VMs' own folders that are absent or empty come — a `copy` each from the read-only copy (`within` the share, its undo
  aside) and a `start_from` of that folder alone; nothing else of the share (no loose file of its root, no unticked
  folder); a folder that is here stays, a VM of that name defined here is refused (its disks don't come either), each
  named in the dialog (`options.found[].here`) and the record (`after`, `target.came`/`stayed`); none can come = blocked,
  the ways out as before. The room is checked for what comes (measured in the copy, `rspPeekSizes()`; not measurable:
  the whole share, said as an upper bound), where the share puts it (`rspShareFree()`). From an app's or VM's own row
  (`pkg`, `rspPlanOne()`) that one alone comes, whatever the share holds: its folder (`copy`) and its set-up
  (`start_from` of that folder; the VM's definition from the `.uso-backup` in its folder — engine 2.44 writes it there, so
  the share's copy alone carries it; a VM folder without one isn't listed at all). Refused by name only for its folder
  here with content (beside as `<folder>.from-<partner>` on a click) or a VM of that name defined here; its XML's disks
  outside its folder (`rspPeekDisks()`) are said by path — an ISO taken from here when it is here, a disk image means the
  folder comes but the VM isn't defined (`start_vm_disk_outside`). Its share step (`sharefile`) brings one small file from the
  newest backup snapshot into a fresh `<share>/.uso-drill-<id>` on an awake pool or disk, compares it, and puts that folder into
  Ms. Dustdevil's storeroom of the share through her helpers (`drillScratchAway()`; she finds it by `drillTrashRoots()`), with
  the verified copy's name, size and sha256 (journal `made[].files`, manifest `drill`) — so it empties itself after 7 days.
* **`fanboy` — Fanboy** (the building services, his fans' biggest fan; the same name in all five languages). **A desk like the
  others** (since 2026-11-16; until then hidden behind a switch file, `<data folder>/fanboy/show.json`, which is now never
  read): listed, hired only on the user's click, steering nothing until his setup is done and the user hands the fans to him;
  his Dashboard tile «Off» until the user picks it. **One file writes fan outputs: `agent/desks/fanboy-write.php`**, only through `fanboyWriteFile()` (a
  `pwmN`/`pwmN_enable` directly in a hwmonN of the hwmon root, there already, really under /sys/devices — `testFanboyNoWrite`
  holds every other file of his to its own few write calls). His look
  (`agent/desks/fanboy-detect.php`, read only, a few ms): `/sys/class/hwmon` (chips by name + device path **without hwmonN**,
  module; outputs `pwmN` with `_enable` mode and the chip's own auto mode; tach inputs; temperatures with a kind — drivetemp's
  never read: they ask the disk), DMI board vendor + model (never a serial), Unraid's disks from disks.ini via `diskAsleep()`
  (never smartctl, nothing that wakes a disk), a BMC, FanControl Plus (`fanctrlplus/*.cfg` `service="1"` or its loop) and
  Dynamix Auto Fan, driver plugins whose module isn't loaded. Situations: ok · other (another controller: Fanboy steers
  nothing) · ipmi (no output Linux shows, a BMC: said honestly, the wish button) · driver_missing (only a known driver plugin
  installed with its module not loaded) · no_output (hint at the driver plugins). A graphics card's outputs are never offered.
  **Identity:** a fan = chip name + device address + output (`fanboyFanId()`: `it8696:it87.2624:pwm4`) + its tach input as
  fingerprint, resolved against a fresh look on every use (`fanboyResolve()`: here · moved — the address changed and exactly
  one chip of that name · ambiguous · missing · no_output); settings in `<data folder>/fanboy/settings.json` keyed by board
  (vendor | model) — another board's stay; **nothing is deleted or rewritten because it doesn't match** (the shape is documented
  at the top of `agent/desks/fanboy.php`). **The report** for the makers' wish form (`fanboyReportText()`): board model, chips
  and drivers, counts, sensor kinds, kernel, Unraid version, the situation, an IPMI board's BMC ids, firmware and fan sensor
  names — never the server's name, serials, disk ids or names, a device's address, a path (no «/» in it at all); the page puts
  it into the office's report form as a wish of his desk (the form's draft), the user sees and edits it and only «Send» sends.
  **Hints** («Why is this tricky?», the tile «Hints», a fold that opens by itself unless the situation is ok): what is there
  (the plugins he knows, `FANBOY_PLUGINS`: names and authors exactly as Community Applications lists them, checked against
  its public feed — installed by their `.plg`, a driver's module loaded, a controller steering), the start option
  `acpi_enforce_resources=lax` (read from /proc/cmdline, never set), the names given in Dynamix System Temp's
  `sensors.conf` (read, never written; shown as suggestions, never in the report), the plugins that fit (only with no
  output, only what isn't there, narrowed by a board maker's hint), each found by its name in ⟦Apps⟧ — **Fanboy installs
  nothing**; modprobe only on «Load drivers» (below). The suite's fake sysfs: `fanboyFakeTree()` in tests/run.php, fans that
  answer: tests/fanboy-responder.php, part 2's tests: tests/fanboy-control-tests.php.
  **Part 2, steering:** the write helper keeps a **journal in RAM** (`RUN_DIR/fanboy/journal.json`, a copy per board in
  `<data>/fanboy/initial.json`): each output's state before his first write this boot (value + the exact `pwmN_enable`
  number), its holder (the control or a setup step: pid + process start time + a beat on the monotonic clock) and what was
  written last; `fanboyGiveBack()` puts exactly the state before back and reads it back. **Who gives back:** the holder itself
  (every way it ends); the agent's tick every 5 s and the guard's cron line every minute (`agent/fanboy-guard.php watch`,
  in its own `fanboy-guard.cron` on the flash — there only while he is armed: written at «Take over», gone at «Hand back», put right at every agent start (`fanboyGuardCron()`); only when the journal names a holder — it needs only util.php and the write helper) for a holder
  gone or hung — a hung one is looked for and ended before the journal's write lock is taken (`fanboyEndHung()`: pid, start
  time and beat read without it; flock lets go at its death), so one hung inside that lock keeps no give-back out;
  `agent.sh stop` (stop, restart, update) and `release` (removal) through `fanboy_release` → `fanboy-guard.php release`; at the array's stop only `release-steps` (the control steers on: «Always
  on» below). The control (`php agent.php ramjob fanboy-control`, `fanboy-control.php`) runs
  in a session of its own (`setsid -f`): an agent restarting in place never touches it. It steers while
  he is hired, shown, set up and armed («take over») — whatever the array does —, and no known controller runs (FanCtrl Plus, its fork,
  Dynamix System Autofan, PWM Fan — WAZ Cooling Control steers shelf and IPMI fans: named as a hint only, `'hint_only'`, `fanboyBlocking()`); outputs looked up anew at every start through the identity;
  zones (fans + heat sources: disks only from disks.ini — asleep is asleep, never cold —, hwmon sensors; read: a CPU every
  round, every other sensor at most every `FANBOY_SLOW_EVERY` 15 s, its last value in between, at once when new, found
  again or silent — one NVMe takes a second a read, 2026-11-25 —, disks.ini every `FANBOY_DISKS_EVERY` 10 s) with a goal per
  kind of heat source (quiet/normal/cool from one table per kind, `FANBOY_SOURCE_DEFAULTS`, or the owner's own points;
  percent or rpm by the measured table with a correction); the source asking the most leads; **the curve decides alone —
  no limit puts a zone to full** (2026-11-20); how it reacts (`FANBOY_DOWN_PROFILES`): «slowly» (stored `balanced`: up 2 %
  a round, CPU/GPU 4; down 3 °C under the highest, after 30 s, 1 % a round, CPU/GPU 2) or «quickly» (`quick`: up at once,
  the kind's short way down); never under a fan's lowest steady value («off» only where allowed); alarms (a fan stands —
  his or a watched CPU cooler/pump —, a sensor silent): that zone's fans to 100 % until 2 minutes without a reason, the other zones steer on, told once per fan or
  sensor (its name in the subject — Unraid drops a second notification of the same subject); someone else's write (seen in
  every look for `FANBOY_FOREIGN_CONFIRM`, 3 s — one read can be wrong where ACPI or a BMC shares the chip; unreadable =
  «don't know»; a misread that goes away is a log line only): that output given back; the chip missing at the start (a boot): the BIOS has them — looked for every 5 s, then every minute,
  one notification after 15 minutes, then every 5 minutes, «Look now»; the chip gone **while he steers**: nobody steers
  (`who: nobody`, `chip_gone` — the fans stay on the values he wrote last), one alert at once with what to do, after 15
  minutes only «still missing». **Setup steps** (`fanboy-setup.php`, actions; the wizard's page is part 3): test up (which tach follows; none
  → «louder?»), roles (CPU cooler, pump, «don't know» stay the BIOS's for good), measure down (his fans with feedback only;
  a stall stops it, the start value found going back up), zones, a dry run, take over / hand back — each step in a process
  of its own, the page's lease (`step_alive`) or everything goes back. **Drivers** (`fanboy-drivers.php`, on the click):
  only Unraid's own in-kernel fan-chip drivers (`FANBOY_DRIVERS`, checked with modinfo), a useless one and whatever a try
  pulled in unloaded again, the ACPI refusal only explained, what helped loaded at every agent start, an undo; nothing
  downloaded, nothing on the flash.
  **Give back** for an output found on a fixed value something else set (enable 1): to the mainboard's automatic (the
  chip's own mode — shown now, kept from before, else its driver's: `FANBOY_AUTO_MODES`) by default (the owner,
  2026-11-14: `FANBOY_BACK_DEFAULT`), «this fixed value» the other choice in the setup (`back` action); a chip without an
  automatic: the fixed value, said on the page. Only the control's take carries it into the journal (`back`); a setup
  step always goes back exactly. **Part 3, the page** (desk.js + `fan-art.js`/`fan-art.css` beside it, loaded by desk.js
  — only his page needs them): two pages. **The overview is what is and what was — nothing on it changes a fan or a
  setting** (2026-11-17): «Now» (who steers, each zone's level and the source leading it, the fans' speeds, a disk near
  Unraid's warning; its section the server picture — zones as pieces of a case, fans turning by their speed, the warmest
  framed, sleeping disks marked, the BIOS's own watched, one picture kept across looks —, the fans and outputs as rows to
  read (a row unfolds the technical detail — the only place for `pwmN`, `hwmonN`, chip names), what happened lately; not
  steering: one plain line with the way to the setup), «History» (per zone one chart of the chosen period: the leading
  source's °C and the level; a marker — pointer, tap, arrow keys — at one moment in every zone's chart, its readout
  above the chart from the history point: time, level, rpm, the source that led by name, «warmest spot» for points
  without one; the part `history`, desk.json `"parts"`), «Sensors». Old routes land there (`who`, `fans`, `hottest` →
  `now`, `today` → `history`, `hints` → the setup's first step). What stays on it is state: the banner (alarm, the net,
  nobody / a fixed value, safety with its way back), the strip while something runs. The setup's five steps as tiles
  (detect — with «Why is this tricky?», drivers and BIOS hints under it —, test and assign, measure, zones, take over /
  hand back — the dry run is a preview inside it, 2026-11-16) and a sixth tile «Settings» (the Dashboard tile, watching
  the fans he doesn't steer); any step opens alone, so a curve, a zone or a fan's model changes without the wizard again.
  **A history point names the source that led** (2026-11-17): in RAM `[time, °C, level, rpm, source id]` (the fifth only
  when one led; a 5-minute span keeps the leader of its warmest moment), on file and in the part points of four as
  before with `src` (the ids once) and `leads` (per zone an index a point) beside them (`fanboyHistoryPack()` /
  `fanboyHistoryUnpack()`) — an older reader takes the points as they are. The Dashboard tile's curves carry the same
  marker: per span its words in the markup (`data-m`), the times from `data-from`/`data-span`, a script on the tile's
  own box only (no request, nothing while the pointer is elsewhere). **Every step is built from the same parts** (2026-11-15, the owner's tests on real hardware — cards
  jumped, a click was swallowed, nothing said what runs): ONE strip for the page (`stripMake()`: what runs now from
  `runNow()` — the step's `progress` phase full | pause | kick with its seconds, a show, the measuring, an output going
  back, one at 100 % for safety —, the last refusal, «Stop everything» = `stop_all`, «Back to the value before» =
  `safety_back`; above every step, sticky while anything runs, on the overview while it has something to say), a list of
  rows beside ONE panel for the row at hand and a next bar with one primary button (`listPanel()`: steps 2 and 3, built
  once and patched in place — a look replaces no node under a finger; the zones as a list and one zone's panel; rows to
  read in steps 1 and 6). Step 2's panel: «What is it?» as buttons, name, place, count, the CPU cooler's own block
  («Back to the BIOS» there), two folds named for what they hold (the look, «when giving back»); while an
  output runs «Found — next» / «Heard nothing — next» answer the louder-question (`step_next {fan, heard}`: the agent
  stores it with the verdict). Its actions go through `send()` (queued, never dropped; a refusal stays in the strip's second line;
  the clicked button carries the wave until the agent answers); selects and text fields via `inputEl()` (office.css
  `.input`). From the owner's live test (2026-11-15): ONE banner element for the page, moved to the page shown (a banner
  made anew at every visit stood twice); no control of the setup is silently disabled — a button that can't act is set
  back and a click says why (`offBtn()`), a choice the page can't take snaps back with its reason (`snapBack()`), «may
  stand still» is a box only where the measuring proved it (`standWhy()` from the fan's `stand`), else the words why;
  waiting is seen (`expect()`: the wave in the strip from the click until the state shows it, a look every second
  meanwhile); how a run ended is said only while it is news (`freshEnd()`), and an output «at 100 % for safety» only
  from the state's `safety`; a fan's name is its title once given, its output the small line under it (`fanName()`,
  `outName()`, `fanSay()` = «Name (Output 4)» in sentences). A running step is kept alive by the page (`step_alive` every 15 s, only while a page of his is shown);
  ended by the page gone it says so. **A fan's look** (2026-11-16): the model only proposes (`cat.look`); frame colour,
  blades' colour, blade shape and number of blades are the user's, each saved alone (`fan_look` frame | wheel | style |
  blades) and composed in `fanLook()`; the page's lists `LOOK_COLOURS` / `LOOK_STYLES` equal fan-art.js's (a test
  compares). **Heat sources no zone covers** (the agent's net): the zones step and «take over» say them from the
  state's `uncovered` (on an unsaved draft the same rule, `NET_KINDS` = `FANBOY_NET_KINDS`), `take_over` carries
  `uncovered_ok` only after the dialog's yes; the banner says `control.net`. **The curve** (`fan-art.js curve()`): each
  point's exact values as a label and as typed fields (`fields`, `texts.label`), a tick per degree; a given curve is
  drawn exactly and becomes whole numbers once changed (`whole()`). A preset's curve is only shown (`locked`: small plain dots, no handles, no fields — 1.96.1, a forum
  user dragged them and thought it broken); beside its goal «Eigene Kurve anpassen» (`curve.customise`) does what «Eigene Kurve»
  in the select does. **One chart per zone, a curve per kind** (round 13):
  the zone keeps its target; a kind follows it on its own degrees or has its own points (`zone.curves[kind]`, written
  on the first drag); the page's rule is the block «kind curves» in desk.js (`kindCurveOf()` = `fanboyKindCurve()`, a
  test runs both in node and compares); the other kinds' curves are faded (`others`), where each stands and who leads
  comes from the control's `by_kind` / `leader` (`live()`). **Disks outside array and pools** (round 13b): their own
  group among a zone's sources, named by `udLabel()` (never the id), «in use, temperature unknown» from `in_use`.
  **Several fans on one connector** (round 14): step 2 asks `alike`; the margin is the state's `hub.floor` / `hub.start`;
  step 3's block runs `hub_look` and answers its phases (`hub_turn`, `hub_stop`, `hub_start`) with `step_next {heard}`
  (`runNow().kind === 'hub'`). **No sentence of the
  page states a number or a behaviour that is not the state's or a tested agent path's**: sentences with numbers carry
  `data-nums` (value + the state's path), compared with the demo state by `tools/fanboy/desk.mjs` (`--no-nums` skips).
  Pictures and CPU: `tools/fanboy/desk.mjs` (`--only 'ux-*'` for the setup's states); demo states:
  `tools/fanboy/demo-states.mjs`.
  **Round 4:** an SSD/NVMe pool member is its own kind `ssd` (not the hard disks' scale); per zone «Temperaturen» per kind
  (`kinds`: low/high/limit, strict, low < high < limit per source) and the reaction (`react` balanced|quick: up at once,
  the way down by the leading kind's `FANBOY_DOWN_PROFILES`); the CPU cooler only on the owner's dated, ticked opt-in
  (`cpu_own`: a CPU temperature in its zone, the floor of every fan of his — measured lowest + margin, unmeasured the blind floor —; its curve decides when it stands, back to the automatic only).
  **Round 5:** texts name sources as the page does (`fanboySourceNames()`: «Board sensor 3», «Composite (cache)» — never a
  chip's id); a chip whose address moved maps the zones' sensors as the outputs (stored ids unchanged); the rpm correction
  and the «doesn't follow as measured» check wait while an alarm holds the zone at full; the guard logs in the agent's zone
  (`fanboyZone()` = `agentZone()`). From the forum: an output the BIOS keeps (a write changed back 2 s later, or a fan
  turning that no output moves) is `ignored`, one working the other way round `inverted` — both never steered; 10 s after
  a give-back the fan is compared with its rpm before his first take this boot (journal `rpm`): clearly slower and not
  rising → full speed fixed, one alert (`fanboyGivenCheck()`, agent tick and guard); rpm ≥ 20 000 and temperatures 0,
  −128, 127, ≥ 125 °C are no readings; three refused writes in a row → that output back, «the driver takes no values»;
  `poll_attributes` > 300 s, a VM, two drivers on one chip (not offered) as hints; controllers in containers
  (CoolerControl, fan2go, liquidctl, FanBridge) by their process; a board DMI says nothing about is keyed
  ` | <product> | <chip>@<address>` (the old ` | ` read). Tests: tests/fanboy-r5-tests.php.
  **Round 6:** every fan he doesn't steer is watched, notify only (`fanboy-watch.php`, his tick): a tach seen turning
  that stands while everything is cool is learned «stops when cool» (`<data>/fanboy/watch.json`, never told); while a
  place is at its warning value for 2 minutes one alert; CPU cooler/pump by round 4's rule; the setting «watch fans I
  don't steer» (`watch`). «Show me this fan» (`fanboy-show.php`, `show`): 100 % for 5 s, then exactly back — the control
  shows a fan it holds, any other a process of its own holds through the journal. Over 300 s of poll_attributes a
  disks.ini value counts +1 °C per started 10 minutes (≤ +3, `fanboyPollAllowance()`) in the zone logic, the measuring's
  «too warm» and the watch. IPMI thresholds and NVIDIA temperatures stay out (the owner, 2026-11-15: until a user asks).
  Tests: tests/fanboy-r6-tests.php.
  **Run-on and USB** (2026-12-11, the owner, corrected twice the same day): per zone `runon` minutes (0 off, the default;
  1–`FANBOY_RUNON_MAX` 20; zones_save reads it strictly, the control takes only 1–20, an older store none = off). It slows
  nothing down: Langsam/Schnell as before until a fan that may stand (`off_ok` in effect, a CPU cooler too) would stop by the
  settings (its zone at 0, a CPU cooler by its own rule); then it keeps turning at its level of the round before (at least its floor) for N minutes, then stops
  (`fanboyRunonFan()`, the fan's `runon_at`, memory only — carried over a zones save, ended by a new control). A rise ends
  it at once; a curve starting above 0 or a fan with a floor: never one. The status says `runon` / `runon_left` per zone.
  The page: a box «Nachlauf» and its minutes under «Wie er reagiert», only where a fan of the zone may stand
  (`zoneMayStand()`, `runonPart()`, `RUNON_MAX` = the agent's), the line under the buttons while ticked.
  A disk on USB (`fanboyDevUsb()`: `/sys/block/<dev>/device` resolving through a
  `usbN` segment — never a name or Unraid's `transport`) carries `usb` on the disk and the source; the page marks it
  «USB» with «probably an external USB disk» (zone chips, sensors, the line for heat sources in no zone, the take-over
  dialog). Tests: tests/fanboy-runon-tests.php.
  **Round 7** (the owner's Z890, it87): a fixed full that reads back «full on» (enable 0) obeys (`fanboyObeys()`, every
  read-back); outputs left on a fixed value someone left: «nobody steers» (who `nobody`, why `fixed`); a controller only by
  its own program and only while its plugin is installed (`fanboyProgram()`). **Round 8:** the test holds full for
  `FANBOY_UP_FOR` even when a tach follows; round 5's «unpaired → ignored» judged only once every output of the chip has
  a verdict. **The one exception to «never down»** (the owner, 2026-11-15): the quiet test — with «stop the other fans
  meanwhile» on, every other output (whatever its role — a CPU cooler and a pump too, 2026-11-20; never one found inverted)
  stands at a fixed 0 while one is tested (until the answer, at most `FANBOY_UP_HOLD_QUIET`), under temperature guards
  (refused while anything is warm or the CPU at 70 °C; back at once at 80 °C or 20 °C over its start, or a place at «full
  speed at»), then everything back exactly and a 5-s pause in which every fan that turned must turn again — else its output
  to full and an alert. **Step 2 is one output at a time** (2026-11-20): test, answer, every fan back, the form filled in
  without a request, ONE save (`fan_save`) that starts the next output's test. **The measuring's standstill part** has
  the guard of every fan (`fanboyStepWarm()`: a source at its limit less 5 °C — the CPU's 92 → 87; a CPU cooler's own only
  for no CPU reading); a cut is the fan's result (its table kept, `stops_safe` false, `stand_cut` with where its source
  began and ended and how long it stood), and the measuring goes on with the next output.
  **Settings saved while he steers** (2026-11-20, `fanboyControlReload()`): never a hand-over to the mainboard for the
  fans that stay — they keep their values, kicks, standing and their check; only fans that leave are given back. «Doesn't
  follow as measured» only after a fan stayed off its table at one value for `FANBOY_DRIFT_FOR` (a fan running down from
  the board's speed after a start is no drift). His guard's cron line is the office's own to the Night Watchman through
  his desk's `cron` (`desk(…, ['cron' => …])`, util.php) — the watchman never names him.
  **Always on** (2026-11-22, the owner's concept «immer da»: «taken over» means he steers for as long as the server runs —
  while the array runs, stops, is stopped and starts, and after a reboot before the array starts — without ever holding
  an array stop; the BIOS stays the net in every path). The control runs **without the data folder**: a RAM job (`agent/lib/ramjob.php`, `php agent.php ramjob
  <name>`, a desk's `ram_jobs` — in such a process `DATA_DIR` is a place that can never be there, `OFFICE_NO_DATA`, its
  `logLine()`s go to `RUN_DIR/ramjob-<name>.log` and the agent takes them into agent.log, `ramLogFold()`), started with
  nothing open that the agent has open (`fanboyLaunchCommand()`). All it knows of the data folder is **his mirror**
  (`fanboy-mirror.php`, `RUN_DIR/fanboy/mirror.json`: this board's entry of settings.json as written, hired, the kept
  states before him, the watch's switch, a sum) — only the agent derives it, as a reconciliation in his tick (the
  sources' times and sizes, the whole comparison once a minute, his own saves at once: a restore of appdata, a hand, the
  web side's hiring arrive too); readers take it only in exactly its shape for the board that is there; never migrated;
  no mirror: no control («no_mirror»). **Whoever adds a file the control reads from the data folder adds it to the
  mirror** (`fanboyRamMode()` — the readers: `fanboyBoardRaw()`, `fanboyHiredNow()`, `fanboyInitialKept()`,
  `fanboyControlStamp()`). What the control used to write there the agent carries over from RAM (`fanboyInitialSync()`,
  `fanboyHistorySync()`: after a reboot up to ten minutes of history are lost). **The look at itself** (`agent/lib/
  holdsnothing.php`, plain PHP over /proc and /sys): before its first write and every minute the control asks whether it
  or anything it started holds something on the array or a pool — what is barred comes from the mount table and the
  loop devices (every mount under /mnt that is no RAM filesystem; a loop mount whose image lies under /mnt: /etc/libvirt,
  /var/lib/docker), by mount point AND device, its mount namespace must be init's; a look that can't be made counts as
  held. Then **the brake** (`fanboyBrake()`): it ends, every fan back its usual way, `brake.json` in RAM keeps the agent
  from starting it again until the agent starts anew, «Take over» or «Look now», one warning. After every release
  (`fanboy_release`) the guard leaves one look behind (`check-back`: did the mainboard take the fans back? — RAM and /sys
  only, never `logLine()`; the agent tells what it found at its next start). The suite's own mount namespace on a server
  is exactly what the look finds: tests of the RAM mode name their own look (`$GLOBALS['fanboyHoldCheck']`), one runs the
  real one. **Through the array's stop:** `fanboyHoldReason()` knows no array state for a control without the data
  folder; `agent.sh array stopping` calls `fanboy-guard.php release-steps` — every holder but the control (a setup step,
  «show me this fan»: they work in the data folder) is asked to end, ended for good after 3 s, its outputs given back; a
  holder gone or hung likewise; then the control is looked at from outside with the same look, and one that holds
  something there (or can't be looked at) is ended like a full release, `brake.json` (`by: stop`) set, the agent's next
  start tells it. Every other stop of the office (`stop`, `restart`, the plugin's update and removal) still gives every
  output back, and so does the control on a TERM (Unraid's shutdown: TERM, 5 s, KILL). **Who looks after it:** the
  agent's tick while the array runs, the night shift while it doesn't (`fanboy-night.php`, a desk's `'night'` in
  `desk()` — `nightShift()` calls it every pass, stays on while a desk answers true, looks at itself every minute; in
  the night shift `fanboyRamMode()` holds and `FANBOY_DIR` names a place that can never be there), the guard's cron line
  under both; the control's deaths are counted in RAM for both (`crashes.json`); what is said in the night shift waits in
  `ramjob-night.log`, the guard's lines while the array isn't started in `ramjob-fanboy-guard.log`, for the agent's log.
  **Disks of unknown temperature** (`fanboyDisksUnknown()`: the array not started — Unraid 7.4 rewrites disks.ini for the
  last time about two minutes after a stop and never again, and the stop spins every drive up —, the file missing, or not
  rewritten for twice `poll_attributes` and 10 minutes): no value, not asleep, no alarm; the zone keeps its level (30
  minutes stopped, as long as it lasts while running), never lets a fan stand, keeps each fan's floor; the status says
  `disks_unknown` and `zones[].unknown`. **The one wish heard without the agent:** «give the fans back to the mainboard» —
  the mark `RUN_DIR/fanboy/handback.json` (the web side's `src/fanboy-stopped.php` writes it for the button on his
  Dashboard tile and in the office's «array stopped» notice — `agentInfo()`'s `still: [{desk, state?, ask?}]`, drawn by
  core.js `stillLines()` from the desk's own strings, no desk named there —, only while the array isn't started and no
  agent runs): the control ends within a round, nobody starts
  it, the night shift copies the mark to the flash, the agent's next start makes it true in his store and takes both
  away. **After a boot** (`fanboy-mirror.php` «the copy on the flash»): while hired and armed the agent keeps
  `<flash>/fanboy-mirror.json` (what the control reads, the states before him, the modules he loaded, Unraid version and
  kernel; made and removed at once, other changes at most once a minute); the night shift puts it into RAM as his
  mirror only when there is none, it is this board's in its shape, version and kernel are the same and emhttpd runs —
  else the BIOS keeps the fans until the array starts. The history from before the boot is handed to a control that
  started before the agent (`history-before.json`, once per boot). `fanboyInitialKeep()` never keeps a fixed value found
  at a boot's first take where the chip's automatic stood before him. The plugin's removal takes both flash files.
  **Not built:** maintenance mode (the control steers there too; nobody restarts it after a death). Tests:
  tests/always-on-tests.php (part `alwayson`).
  **A drive is judged by what it reports itself** (2026-11-27, a user's W680 board with two Kingston KC3000: «Sensor 2»
  at 77 °C, the drive's own Composite at 33 — the net held every fan at 60 % for good and mailed at every start): a
  drive's hwmon (`FANBOY_DRIVE_KINDS`: nvme — drivetemp is never read) has ONE main reading (`fanboyDriveMain()`: the
  sensor labelled «Composite», else its first temperature); the others are its further sensors (`further` on each
  source of `fanboySources()`). They are read and shown as before (the sensors' list says what they are: «weiterer
  Fühler», a line naming the main reading) and count in a zone the user put them into — never in the net
  (`$c['loose']`), `uncovered`, a proposal (`fanboyZonesPropose()`), the warmest spot (`fanboyHottest()`,
  `fanboyHottestKinds()`: `fanboyHotSkip()`), the measuring's guard (`fanboyStepWarm()`) or the watch's «something
  warm» (`fanboyWarmNow()`). The net's warm value and limit for a main reading: the kind's `high`/`limit`, Unraid's
  warning/critical where the id is a disk's, and the drive's own `tempN_max` / `tempN_crit` (`fanboyDriveLimits()`:
  the nvme driver's over-temperature threshold — WCTEMP unless set — and CCTEMP; 0 or outside `FANBOY_KIND_BOUNDS`
  ignored; read once per path, kept in the loose entry as `max`/`crit`/`lim_path`) — the lowest of each wins. A net
  whose source is still there but no longer the net's (`$c['net_out']`: put into a zone, a further sensor) ends at
  that round and its notification is untold; one whose source went away waits `FANBOY_NET_CLEAR` as before. A settings
  reload carries `net` and `loose` (before, a save dropped the net and its «told» stayed for good). Tests:
  `testFanboyDriveMain`.
  **«Nicht beachten»** (2026-11-27, the same user: no way to set a sensor aside): the heat sources the user set aside,
  by the ids the zones use (`fanboySourceId()` — no hwmonN — or a disk's name), in this board's entry of settings.json
  as `aside` [id…] (`fanboyAsideIds()`: only strings, at most `FANBOY_ASIDE_MAX`; additive — an older office keeps the
  key on rewrite and reads nothing of it, a store without it has nothing set aside; a zones save drops from it what the
  zones now hold and never adds the key). The mirror carries the entry whole (no new `v`): the control sees a change
  as it sees a zone saved (`fanboyControlStamp()` → `fanboyControlReload()`, `$c['aside']`), and a net the source held
  ends at the next round (`$c['net_out']`). Set aside: read and shown, greyed in the list with a line why — never the
  net's, never `uncovered`, never proposed, never the warmest spot (`fanboyScan()` recomputes `hottest`,
  `hottest_kinds`, `hottest_lead` without them), never «too warm» on the page; the measuring's guard and the watch still
  see it (their own «Start anyway» stays the way past a guard). The action `aside {source, on, from_zones?}`
  (`fanboyAside()`): on — only a source there now, one in a zone only with `from_zones` (the page's confirmation names
  the zones) and then out of them in the same save, never a zone's only heat source (`fanboy_aside_last`); off — any id
  on the list. The page: «Nicht beachten» / «Wieder beachten» in a sensor row's unfolded detail (fresh look first,
  `asideAsk()`), «Nicht beachten:» per source in the zones step's «in no zone» box (only those in no saved zone), and a
  set-aside chip in a zone's heat sources dashed — putting it into a zone and saving counts it again. Tests:
  `testFanboyAside`, `testFanboyAsideControl` (the RAM job takes it without a restart).
* **`caretaker` — The Team Lead** (id stays `caretaker`). Hires, fires (no «Hire» while a needed colleague can't come),
  suggests, collects all checks, reports new red findings once. «I know, thanks» puts aside recommended findings and hints —
  **never musts**; his notification history (`notify-log.json`) shows a counted decision's `times` and, for a run's very same
  failure, the 20 h fold (the gate above); params that grow on their own must be named `days`/`size`. **He only pairs partners**; what is sent is Mr.
  Backupsy's level.
  **«The office»** shows the running release's day and the last releases' notes from the installed .plg on the flash
  (`officeReleaseInfo()`: its `<CHANGES>`, never GitHub, text nodes only). **«Update automatically»** (caretaker-autoupdate.php)
  is off by default: once a day at its hour (default 04:00) Unraid's own `plugin check` + `plugin update` through atd — never
  while the .plg's own update guard would hold it up (its `jobs=` line read from the installed .plg), the mover, a parity
  check/sync, a rebuild, a stopped array or anyone's `plugin` process runs (the day skipped and logged); one try a day, its
  lock in RAM; «Updated from x to y» only when ticked (off by default), a failure always, once.
* **Partner offices** (agent/lib/partner.php; docs/DEVELOPMENT.md «Partner offices inside»): two offices keep each other's
  engine snapshots (ZFS datasets only) — never a master, never automatic failover. `pairs.json` read only in exactly its shape;
  its door always wakes the pool (`wake` written true, never asked); other desks read partner files read-only.
  **authorized_keys:** only lines commented `uso-partner:<id>` / `uso-ticket:<id>` are written or removed, every other byte
  stays, never through a link; missing/changed → «door closed/changed», never rewritten unasked. The door (`env -i`, verbs word
  by word) receives with `zfs recv -s -u`, never `-F`, never mounted; an existing unit is put aside, never destroyed by the door (only the
  Team Lead's confirmed «Let go…» destroys such a copy, after its name and ZFS shape are checked — HARDENING.md); several
  units of a pair at once (each its own ordered stream, at most `DOOR_RECV_STREAMS`), never one unit twice. `ping`
  reads RAM and flash only. Tickets never send or receive and are never in pairs.json. The .plg remove takes the lines and
  `partners/` out; copies stay.
* **Pictures:** each desk has `avatar.svg` (64×64, flat); **never an emoji where a drawing exists**.
* **Staff:** a fresh office has only the Team Lead; every desk declares `'fit'`. **Letting a desk go clears it away**
  (agent/lib/letgo.php, the owner 2026-12-10): its schedule's lines, settings, marks and state go — its `'letgo'` part
  (`busy`, `clear`, `files`, `data`) says what, its entries in the data folder by `LETGO_DATA` (folders whole, files,
  `*.before-*` copies; `testLetGoData`: every name the code writes there has exactly one owner). **Only a desk let go here, never one that just isn't hired**:
  office.fire leaves a note beside the staff list (`data/office/letgo-<desk>.json`, `officeLetGoNote()`, src/staff.php; a
  copy of it or another server's counts for nothing, a hire takes it away), without it the sweep leaves a desk alone; her
  storerooms go once per note, within `LETGO_DAYS` (`letGoStoreroomsDue()`, `testLetGoOnlyHere`). The Team Lead sweeps at his first look and whenever staff.json changes; the
  migration step `letgo-clear` once for desks let go before (no note then: settings, schedules and records as decided for 1.99.7, never storerooms,
  set-aside places or Mr. Restori's journals); only on a staff list read cleanly, never the Team Lead or a
  desk in training, a desk at work later (`testLetGoClears`). Everything of the desk goes (1.99.7, the owner's final
  rules), the one exception Mr. Backupsy's engine folder (settings.ini and its records: Mr. Restori finds the backups by
  them); Ms. Moverelli's let-go tries once more to put Unraid's mover schedule back (the log keeps what it was); Ms.
  Dustdevil's let-go deletes her storerooms for good (rule 7: `officeLetGoStoreroomsJob()`, the remove's
  `officeRemoveHidden()` with the storerooms' names only, in the background); Mr. Restori's deletes his set-aside places
  the same way (`officeLetGoAsidesJob()`: the set-aside names only, read from his journals first, then the journals and
  his records — kept while a place couldn't go or zfs couldn't say, or he was hired again; never the shares' tops, once per
  staff list in an agent, retried on the Team Lead's round), and since 1.99.8 his ordinary set-asides too (`.aside-`,
  `.putback-` & co., safety dumps), only those named in journals of restores that went through; an aside dataset carrying
  backup snapshots stays — so his let-go deletes more than the plugin's remove. His place on the flash and in libvirt.img
  goes per `<stamp>` folder, only one a finished restore's journal names (never one an unfinished restore names — every
  step's `to` counts: a cut between a rename and the journal's write); any other stays, named. The journals naming what
  his let-go keeps (maybe the only copy, backup snapshots, a held snapshot) and every journal of a restore that didn't
  finish stay, noted as ended (`officeAsidesKeptJournals()`, `officeAsidesEnded()`: no retry), so that a later let-go and
  the plugin's remove still know what stays; «Put back» works only while everything such a journal names is still there
  (a failed restore's journal: all its set-asides stayed). The let-go action itself notes the click
  (`officeStaffRestoreClick()`, src/staff.php, with the note's id: `officeAsidesLetGoHere()`); a
  hire deletes the click and the job's state (`officeStaffRestoreHired()`, `officeAsidesHiredAgain()`). A deletion the
  Night Watchman's record can't take stays (tried again) — the record covers only what he watches (shares, disks, pools),
  not the flash or libvirt.img; he excuses what it names while the job holds its lock exclusively (`watchmanLetGoBusy()`:
  a «Put back»'s shared hold doesn't count), then `WATCH_FLOW_LETGO` more. A retry not found on its day (gone, or its place
  not there) is no more tried, said. Jack Streamer's whole folder goes, his list
  too: Ms. Moverelli drops his entries from her settings right after his let-go (`moverelliJackDrop()`), so her runs carry
  what he laid out back to the array by her rules; her real run takes a list of his that is gone as empty while he isn't
  hired or set up (`CUSTOMMOVER_EXCLUDES_GONE_OK`). What isn't
  the desk's stays: snapshots, the backup copies, files on a pool, what the Consultant installed; the night watchman
  without Ms. Snapshotini's or the Consultant's record knows of nothing of theirs. A let-go's leftover sweep may wake a sleeping disk (one click of the owner's). **Unhired desks get no write actions** (web side and agent, `testAgentHired`) **and start nothing on
  their own**: every scheduled start and every look or launch from a tick asks `deskHired()` first (one log line, no history
  entry, no notification — `testLetGoStartsNothing`). Safety work stays on regardless (Fanboy's give-back, the drill's
  sweeper, the backup engine's recover/unmount at the array's start/stop). Tips: a share to helmi1987, beyond the
  work's cost to animal shelters.
* **Supporter key** (`src/supporter.php`): **nothing ever locked** — it only silences reminders. The GUID never leaves the
  server; the page never gets a key; one ask 7 days after first seen, **never a modal**; claims by the agent, never the browser;
  the private key only on the maintainer's Mac.
* **Reports** (`agent/lib/report.php`): **never a request without the user's click on «Send»**; the send takes only the preview
  kept in RAM; `reportScrub()` over every log line and param (the user's own words never scrubbed); https only; report ID ≠
  supporter ID; the page never gets the private inbox's number or link; pictures redrawn without metadata, tick «nothing private
  on them» required; Unraid's diagnostics only when ticked, only as the office's clean zip (`reportDiagScrub()`; a failed pass
  sends nothing of them), ≤ 10 MB, sent after the report, deleted here at once. `testReport*`.
* **Characters:** Frau Snapshotini (Italian); Herr Backupsi (nervous, checks three times — never «scatterbrained»); Jack
  Streamer (the intern, only under Frau Moverelli's eye, says so with a grin); Frau Protokolli (reads everything, understands
  nothing); Frau Putzteufel (dust everywhere, never throws away at once, knows every corner); der Teamchef (plain, friendly);
  Herr Restori (calm, white gloves, «Piano, piano»); der Berater (consultant speak); Frau Moverelli (removals lady, «Jack!
  Finger weg vom Pool»). Names per language = each desk's `name` key (Frau Moverelli: «tu» in it/fr, «tú» in es). **Always «Jack
  Streamer», never just «Jack»** (de genitive «Jack Streamers Liste»); what he prepares is never just «films» — «what Jack
  Streamer laid out (from his libraries)» / «was Jack Streamer bereitgelegt hat (aus seinen Bibliotheken)». Chatty bubbles may
  carry character, **warnings and errors stay plain**. Reception button via lang key `visit`, else «Visit {name}». Titles small
  in it/es running text, capitalised in fr.
* **Jack Streamer's id** is `jack` (desks/jack*.php, public/desks/jack/, `#/jack`, `JACK_*`; `#/emby…` leads there, step
  `jack-id`); MediaCache, gather, Smart Mover and `MEDIACACHE_*` keep their names (the job id `embycache` too). **The desks speak for themselves:** their
  tool names only in the thanks, the import of an earlier install and log titles — never the actor in a UI text.

### Words

The same thing has the same word on every desk and text; grammar follows the word (de *der* Rundgang, *das* Backup).

| Thing | en | de | it | fr | es |
|---|---|---|---|---|---|
| a desk's look around · toast | Tour · Tour done | Rundgang · Rundgang fertig | Giro · Giro finito | Tournée · Tournée terminée | Ronda · Ronda terminada |
| the watchman (1.96 «einfacher»): his check (only his bubble says «round») · button · watch book = everything done · array stopped | check · Check now · watch book · night shift | prüfen (die Prüfung; «Rundgang» nur in seiner Sprechblase) · Jetzt prüfen · das Wachbuch (alles Erledigte) · die Nachtschicht | controllare · Controlla ora · il registro di guardia · il turno di notte | vérifier · Vérifier maintenant · la main courante · le service de nuit | comprobar · Comprobar ahora · el libro de guardia · el turno de noche |
| the watchman's answers on an entry · on an advice · his five words | All right, remember this · All right, this time · Something like this is always all right … · That was an incident … · I know, thanks (advice only) · area, entry (open/done), known, advice, watch book | In Ordnung, merk dir das · In Ordnung, dieses Mal · So etwas ist immer in Ordnung … · Das war ein Vorfall … · Weiss ich, danke (nur am Hinweis) · Bereich, Eintrag (offen/erledigt), bekannt, Hinweis, Wachbuch | Va bene, ricordatelo · Va bene, per questa volta · Una cosa così va sempre bene … · Era un incidente … · Lo so, grazie · area, voce (aperta/sbrigata), noto, indicazione, registro di guardia | D'accord, retiens-le · D'accord, pour cette fois · Ce genre de chose est toujours en ordre … · C'était un incident … · Je sais, merci · zone, entrée (ouverte/réglée), connu, indication, main courante | De acuerdo, recuérdalo · De acuerdo, esta vez · Algo así siempre está en orden … · Fue un incidente … · Ya lo sé, gracias · área, entrada (abierta/resuelta), conocido, indicación, libro de guardia |
| a backup run · … in use | run · Start a run · last/next run · Stop the run · stopped | das Backup (verb sichern) · Backup starten · das letzte/nächste Backup · Backup abbrechen · abgebrochen | il backup · Avvia un backup · l'ultimo/il prossimo backup · Interrompi il backup · interrotto | la sauvegarde · Lancer une sauvegarde · la dernière/prochaine sauvegarde · Arrêter la sauvegarde · arrêtée | la copia de seguridad (la copia) · Iniciar una copia · la última/próxima copia · Detener la copia · detenida |
| nightly (only the default schedule) · any other time · one run or what it left (never «a night») | the nightly backup · the scheduled backup · a backup · earlier backups · {nights} backups in a row | das nächtliche · das geplante Backup · das Backup · frühere Stände · {nights} Backups in Folge | il backup notturno · pianificato · il backup · i backup precedenti · {nights} backup di fila | la sauvegarde nocturne · planifiée · la sauvegarde · les sauvegardes précédentes · {nights} sauvegardes d'affilée | la copia nocturna · programada · la copia · las copias anteriores · {nights} copias seguidas |
| per app / VM · ZFS/btrfs/VM · check mode (Tour button) · dry run · backup.sh & co. · where packages go | package · snapshot · tour · dry run · the (backup) engine · backup place | das Paket · der Snapshot · der Rundgang · der Probelauf · die (Backup-)Engine · die Backup-Ablage | il pacchetto · lo snapshot · il giro · la prova a secco · il motore (di backup) · il deposito dei backup | le paquet · le snapshot · la tournée · l'essai à blanc · le moteur (de sauvegarde) · l'emplacement des sauvegardes | el paquete · la instantánea · la ronda · la simulación · el motor (de copias) · el lugar de las copias |
| where a backup lies · levels · «main»'s switch (2.0.0: in «Targets») | offsite · off / local / USB disk / local + partner / local + offsite / local + partner + offsite · Back up to USB, NAS or cloud (Kopia) | ausser Haus · aus / lokal / USB-Disk / lokal + Partner / lokal + ausser Haus / lokal + Partner + ausser Haus · Auf USB, NAS oder Cloud sichern (Kopia) | fuori sede · off / locale / disco USB / locale + partner / locale + fuori sede / locale + partner + fuori sede · Backup su USB, NAS o cloud (Kopia) | hors site · off / local / disque USB / local + partenaire / local + hors site / local + partenaire + hors site · Sauvegarder sur USB, NAS ou cloud (Kopia) | fuera de casa · off / local / disco USB / local + socio / local + fuera de casa / local + socio + fuera de casa · Copiar a USB, NAS o la nube (Kopia) |
| where the copies go (2.0.0) · a USB disk on the server · its two modes · Kopia's page | target (Targets, Add target…) · USB disk · Kopia (encrypted) / unencrypted (files) · recovery sheet | das Ziel (Ziele, Ziel hinzufügen…) · die USB-Disk (not Platte) · Kopia (verschlüsselt) / unverschlüsselt (Dateien) · das Notfallblatt | la destinazione (Destinazioni) · il disco USB · Kopia (cifrato) / non cifrato (file) · il foglio di emergenza | la destination (Destinations) · le disque USB · Kopia (chiffré) / non chiffré (fichiers) · la fiche de secours | el destino (Destinos) · el disco USB · Kopia (cifrado) / sin cifrar (archivos) · la hoja de emergencia |
| the office · search · what it finds · the agent | the office · the search · place · the messenger (only the office's help adds «(agent)») | das Sekretariat (not Büro) · die Suche · der Ort · der Hausbote | la segreteria (not ufficio) · la ricerca · il luogo · il fattorino | le secrétariat (not bureau) · la recherche · l'endroit · le coursier | la secretaría (not oficina) · la búsqueda · el lugar · el mensajero |
| Mr. Backupsy's setup · `preset_new` · scope | the setup · «Set up…» · Apply · the default · Apply to everything now / Only to what is new — my settings stay | die Einrichtung · «Einrichten…» · Übernehmen · die Vorgabe · Auf alles anwenden / Nur auf Neues — meine Einstellungen bleiben | la configurazione · «Configura…» · Applica · l'impostazione predefinita · Applica a tutto adesso / Solo a ciò che è nuovo — le mie impostazioni restano | la configuration · «Configurer…» · Appliquer · le réglage par défaut · Appliquer à tout maintenant / Seulement à ce qui est nouveau — mes réglages restent | la configuración · «Configurar…» · Aplicar · el ajuste predeterminado · Aplicar a todo ahora / Solo a lo nuevo — mis ajustes se quedan |
| a restore · drill · button · what a drill writes · what it practises on | restore, bring back · drill · Practise now… · certificate · throwaway (container) | die Rückholung, zurückholen (dump: zurückspielen) · die Übung · Jetzt üben… · das Zeugnis · der Wegwerf-Container | il ripristino · l'esercitazione · Esercitati ora… · il certificato · il contenitore usa e getta | la restauration · l'exercice · S'exercer maintenant… · l'attestation · le conteneur jetable | la restauración · el simulacro · Practicar ahora… · el certificado · el contenedor desechable |
| Jack Streamer's run · Ms. Snapshotini's plan · its run | run · real run · dry run · schedule · run | der Lauf · echter Lauf · Probelauf · der Zeitplan · der Lauf | l'esecuzione · esecuzione vera · prova a secco · la pianificazione · l'esecuzione | l'exécution · exécution réelle · essai à blanc · la planification · l'exécution | la ejecución · ejecución real · simulación · la programación · la ejecución |
| a media server's conversion of a film for a player (the servers' «transcoding»; Jack Streamer's «live») | convert · conversion | umwandeln · die Umwandlung (not transkodieren) | convertire · la conversione | convertir · la conversion | convertir · la conversión |
| a ZFS hold | Hold · held · Release hold | Schützen · geschützt · Schutz aufheben | Proteggi · protetto · Togli la protezione | Protéger · protégé · Lever la protection | Proteger · protegida · Quitar la protección |
| a small coloured mark on a row or card (the UI's «chip»; never the word chip in a text) | label | das Schildchen | l'etichetta | l'étiquette | la etiqueta |
| the Night Watchman's area · its light · «always okay» · a threshold or switch · his second page · his history | area · light · exception · setting · Setup · history | der Bereich · die Ampel · die Ausnahme · die Einstellung · die Einrichtung · der Verlauf | l'area · il semaforo · l'eccezione · l'impostazione · Impostazioni · la cronologia | la zone · le feu · l'exception · le réglage · Réglages · l'historique | el área · el semáforo · la excepción · el ajuste · Ajustes · el historial |
| the `*` in a container's name (the watchman, 2.1.1) | wildcard | der Platzhalter | il carattere jolly | le joker | el comodín |
| Dr. Hippocrash's verdicts (never «healthy») · his page | needs you · stands out · being built · not examined · nothing stood out · Patients · What would I lose? | braucht dich · auffällig · im Aufbau · nicht untersucht · nichts Auffälliges · Patienten · Was verliere ich? | ha bisogno di te · sospetto · in costruzione · non visitato · nulla di particolare · Pazienti · Che cosa perderei? | a besoin de toi · suspect · en construction · non examiné · rien à signaler · Patients · Que perdrais-je ? | te necesita · llamativo · en construcción · sin examinar · nada llamativo · Pacientes · ¿Qué perdería? |
| Dr. Hippocrash's record · what fills it · what is printed · what a file system is known by · an encrypted disk's first bytes · the disk's own check · his second page · what he does there · what he saved before | disk record · examination · sheet · signature · header · self-test · operating table · operation · backup copy | die Disk-Akte · die Untersuchung · das Blatt · die Kennung · der Schlüsselbereich (not Kopf, not Header) · der Selbsttest · der Operationstisch · die Operation · die Sicherung | la scheda dei dischi · il controllo (not visita: his page is «Visite») · il foglio · la firma · l'header · l'autotest · il tavolo operatorio · l'operazione · la copia di sicurezza | la fiche des disques · l'examen · la feuille · la signature · l'en-tête · l'autotest · la table d'opération · l'opération · la copie de sécurité | la ficha de los discos · el examen · la hoja · la firma · la cabecera · el autotest · la mesa de operaciones · la operación · la copia de seguridad |
| Dr. Hippocrash's look at a disk that can't be mounted · what he judged by · he can't tell | Investigate (not Examine: that fills the record) · What I saw · I don't know the cause | Untersuchen · Was ich gesehen habe · ich kenne die Ursache nicht | Esamina · Che cosa ho visto · non conosco la causa | Examiner · Ce que j'ai vu · je ne connais pas la cause | Examinar · Lo que he visto · no conozco la causa |
| thank-you levels | a coffee for the team · a round for everyone · cake for the whole office · a pay rise and the donations | ein Kaffee fürs Team · eine Runde für alle · Kuchen fürs ganze Büro (deliberately) · Lohnerhöhung und Spenden | un caffè per il team · un giro per tutti · una torta per tutta la segreteria · un aumento e le donazioni | un café pour l'équipe · une tournée pour tout le monde · du gâteau pour tout le secrétariat · une augmentation et les dons | un café para el equipo · una ronda para todos · pastel para toda la secretaría · un aumento de sueldo y las donaciones |
| share · disk · /boot · Docker template · a log · dataset · Emby's key | share · disk · the flash (a physical stick stays a stick) · template · log · dataset · API key | der Share · die Disk (not Platte) · der Flash · das Template (not Vorlage) · das Protokoll (not Log) · das Dataset · der API-Schlüssel | la condivisione · il disco · l'unità flash · il template · il log (registro = watch book) · il dataset · la chiave API | le partage · le disque · la flash · le modèle · le journal · le dataset · la clé API | el recurso compartido · el disco · el flash · la plantilla · el registro · el dataset · la clave API |
| Unraid's bell · user → makers · menu item | notifications · report · Report a problem or a wish… | die Benachrichtigungen (one sent: eine Meldung) · die Rückmeldung · Problem oder Wunsch mitteilen… | le notifiche · la segnalazione · Segnala un problema o un desiderio… | les notifications · le signalement · Signaler un problème ou un souhait… | las notificaciones · el comentario · Contar un problema o un deseo… |
| the Team Lead's settings for them (1.68) · a summary · quiet hours · silent until · the flood guard | Notification centre · summary · quiet hours · Silent until… · flood guard | die Mitteilungszentrale (items stay «Meldung») · die Zusammenfassung · die Ruhezeit · Still bis… · der Schutz vor Meldungsfluten | il centro notifiche · il riepilogo · le ore di quiete · Silenzio fino a… · la protezione contro le raffiche | le centre de notifications · le résumé · les heures calmes · Silence jusqu'à… · la protection contre les rafales | el centro de notificaciones · el resumen · las horas de calma · Silencio hasta… · la protección contra avalanchas |
| partner · pair · its key line · code | partner office · pair · the door · safety code | das Partner-Sekretariat · verbinden · die Tür · der Sicherheitscode | la segreteria partner · abbinare · la porta · il codice di sicurezza | le secrétariat partenaire · appairer · la porte · le code de sécurité | la secretaría asociada (el socio) · emparejar · la puerta · el código de seguridad |
| the office's own tailnet node (Team Lead, under the partner offices) | USO network | das USO-Netz | la rete USO | le réseau USO | la red USO |
| kept at partner · pull back · new server's start · temp door | At <partner> · Bring back · Start from a partner's copy… · ticket | Beim Partner <name> · Vom Partner zurückholen · Von der Kopie eines Partners starten… · das Ticket | Presso <partner> · Recupera · Parti dalla copia di un partner… · il ticket | Chez <partenaire> · Rapatrier · Partir de la copie d'un partenaire… · le ticket | En <socio> · Traer · Empezar desde la copia de un socio… · el ticket |

* **Kopia** is the tool (container, repository, KopiaUI, policies, its errors), never the place — the place is «offsite». First
  time on a page: «offsite (encrypted with Kopia: S3, Backblaze B2, SFTP, WebDAV, a NAS …)»; partners are offsite too but say
  «to the partner». Internal keys (`mode = kopia`) stay.
* **Nights:** a backup can run any time, so «a night» never stands for one run or its snapshot/package. «Night» stays only
  in a name: the Night Watchman and his night shift; code names (`{nights}`, `night.json`, `--night`) and engine lines keep
  theirs. No other run happens «at night» (owner's decision): a run is **on schedule** (with its time when the text knows
  it) or **started here**; Ms. Moverelli's and Jack Streamer's run is **the joint run** (de «der gemeinsame Lauf»), «tonight»
  is «the next run», «Every day at» (not «Every night at»); the drill says its window (00:00–07:00) and its day
  (`testNoNightWords`). The role says «the backup», the drill never «nightly». German «Lauf» only for Jack Streamer's and plan
  runs; Mr. Restori's drill is «die Übung», never «Probelauf».
* **Unraid's own words:** every label of Unraid's UI a text names (menu tabs, tiles, buttons, fields, values, paths like
  `⟦Settings⟧ → ⟦User Utilities⟧ → Fix Common Problems`, «the ⟦Main⟧ page») is a token `⟦English label⟧` exactly as English
  Unraid shows it, **in all five languages**; it reads in Unraid's language (`unraid_lang`), resolved by `t()`,
  `officeNotifyText()`, `officeDashT()` via src/words.php. A placeholder never goes inside a token. Dictionaries
  `public/lang/unraid/<code>.json` from Unraid's language packs (the page's file where Unraid shows it; `_meta` names pack and
  commit; pack quirks kept; an untranslated label maps to itself). **Not tokens:** other software and untranslated plugins (Fix
  Common Problems, User Scripts, Compose Manager, Emby, Kopia, Grafana), the office's own words, values Unraid never translates,
  prose about the Docker page or the Dashboard. **Adding a label:** `⟦label⟧` in all five languages (words around it that still
  read when it stays English), then in each dictionary; `testUnraidWords` (none missing, none unused).

### UI conventions in full

* **Inside Unraid:** everything lives in `#sso` (always `.in-unraid`); all CSS nested in `#sso{ … }`; dialogs, menus, tips
  appended to `#sso`, **never `body`**; no Unraid `unapi` class; links into Unraid open in the same tab. Colours are tokens
  (`--ink`, `--surface` …) mixed from Unraid's theme variables — **never a hard-coded colour**. Theme/size switches:
  `Office.theme`, `Office.size` (a new small prose class goes into a `--floor` group in size-switch.css); `testThemeSwitch`,
  `testSizeSwitch`.
* **The wave** `el('span','spin')` (Unraid's loading mark) wherever something runs and the user needn't wait (still under
  `prefers-reduced-motion`) — **never a circle spinner or GIF**.
* **The wait** (core.js `busyPlace()`): every `Office.api.post()` that takes more than 400 ms (and `Office.busy()`) keeps clicks off the page and shows a wave by itself; a desk does nothing
  for it. Its place, best first: none of its own while the pressed control waves itself; beside that control (right, else left, else at the end of its line of buttons), found again when it was
  greyed out or drawn anew, in the selection bar too, and beside the button that opened a dialog that has closed; an open dialog's foot or title line; the top bar, the desk head. Never on words
  or controls (`busyFree()`). Nothing free: a pill of 44 px at the top in the middle, under Unraid's menu, never on an open dialog or the selection bar. `tools/ui-clicks.mjs` `busyMark()`, `savingWave()`.
* **Show first, then look:** state only via `Office.loadState(id, {fresh, part}, took)`, never `Office.api.get({a:'state'})`;
  only the shown desk looks. **An action on what a page shows** starts with `await Office.freshState(id)` and looks the thing up
  again by id — never acts on a stale list (`office.stale_refused`). `testApiLook`, `testLookPage`.
* **The public backup guide** (2.1.1): `Office.guideLine(question, chapter)` — a quiet `.guide-line`, text and one ordinary link in a new window (Mr. Backupsy's setup, Mr. Restori's page, his «Onto a new server» with `#k7`). Its address only in
  `src/bootstrap.php` `OFFICE_GUIDE_URLS`, per language; one without a page of its own opens the English one and `common.guide_link` says so. Nothing is loaded from there; not on paper. The search finds it by `guide.find` (tests/guide-tests.php, tools/ui-clicks.mjs `guideLines()`).
* **Head:** `Office.deskHead(desk, {bubble, actions, pages})` (no role line), then `Office.pageHelp()` for explanations — not
  repeated legends. **Two tabs = two pages, at most two**; everything else is a section/tile; no crumb, no «← Back».
  `testDeskPages`. **Sections:** `Office.sectionHead(title, explanation, ...extras)`; no explanatory text floating right.
* **Tiles — a tile is a section.** The row of tiles is the page's table of contents; a tile without a section goes. A click
  shows **that section alone** (others gone, not folded; a filter tile shows it filtered); **nothing active = whole page**;
  second click = nothing active; one start tile or none; active = `.tile-on` + `.tile-mark` + `aria-pressed`; the section is
  brought into view once (`keepInPlace(row)` first); `sw.pick(id, 'start')` (a desk's own opening) is never kept. Hints above
  the row stay. Tiles are real `<button>`s (`.stat`/`.card`). **What is filtered is said in one place:** the filter bar's note
  line (`bar.done()`), never in a section head. Every tile is a place with a sub-route `#/<desk>/<tile>`. A switch that changes
  what a tile says redraws the row (`sw.row()`). **Every desk uses the switcher** `Office.sections()` (`SECTIONS_DESKS`; no own
  `renderTiles`/`renderSection`, no `hidden` on a section); **every list's bar is `Office.filterBar`** (built once per visit).
  APIs: docs/DEVELOPMENT.md «Tiles and lists». Tests: `testSections`, `testFilterBar`, **`testTilesConvention`** (no
  `role="button"`, no `scrollIntoView(` without `/* reveal */`, no own folding, filter tiles are places, no filter keys stored),
  `tools/ui-clicks.sh`, `bash tools/ui-tiles.sh --only <route>` (before/after pictures — how a desk proves its tiles).
* **Remembered per browser** (`Office.store`, prefix `office.`): choices only (`<desk>.tile`, a pool, `<key>.pick`, favourites)
  — **never** filter words, «only …» switches or filter tiles. **Saved filters** (Ms. Protocolli's) are explicit,
  kept on the server in the desk's data, and never applied by themselves — only by a click on their button.
* **CSS names:** desk classes carry the desk's prefix (`bk-`, `lg-` …); never reuse an office.css name (`.empty`, `.card`,
  `.row`, `.hint` …); **never a level/state from data as a bare class**; a grid overriding `.kv` or row columns brings its own
  `@media (max-width:640px)` rule.
* **Search:** each desk lists its places with ONE `Office.places(ID, [...])` and marks them; every section head is a place (or
  in the test's `$notPlaces` with why); `places.json` lists the same keys; words fetched once on first open, never with the
  first paint or per keystroke. Items: ONE `Office.placesFrom()` (≤ 2 ms, ≤ 200, no request of its own); **never a raw log line,
  a secret or a path the page doesn't show**; every item's anchor is on the page or opens via its route.
  `testSearchPlaces/Items`.
* **Rows** with one main action: the whole row clicks (`.row.unfolds`) except own buttons/links/fields/`data-own`; tooltip on
  the name; every chip has its own `title`; «Unfold all»; the name takes Enter/Space (`testSetupUnfold`). Chip tips
  (`title`/`data-tip`) on hover or tap; that click never folds the row; chips that act themselves explain on hover only; ids go
  into `data-id`, not `data-tip`.
* **Folding never makes the page jump:** every fold/unfold/re-render after a toggle inside `Office.keepInPlace(anchor, change)`
  (selection lists: only the checkbox selects). **What the user opened stays open:** `<details>` via `keepFold()`, never a bare
  `el('details', …)` (`testDetailsKept`).
* Subheadings in a list = a tinted bar (`var(--surface2)`), rows indented — never just bold text. Long lists fold one kind and
  day into a counted row, «Show n more»; a deep link clears a filter that hides its entry.
* **Backup protection** always via `Office.backupChip(level, note)` from `backupProtection()` — what is really there, never
  settings.ini alone: local only where a run took a snapshot, offsite only with a Kopia copy
  and its repository not held, a partner only for the unit it received. The state carries `backupProtectionNote()` beside
  the level (set, why, partners, missed): the label then says «local + partner» and, beside it, why it is less than set.

### The backup engine: what holds

* **What holds** (details backup/README.md): one run at a time behind `state/lock` (`backupLockHolder()`; the office only looks
  via `flockHeld()`, never takes it; busy → `skipped.json`, exit 75). **One real backup a minute** (names carry the minute,
  `uso-backup-YYYYMMDD-HHMM`; old `unraidbackup-` recognised, exact — `backupIsEngineSnap()`); tours/dry runs/setups log by the
  second. **Backups never in appdata** (`dumps_share` = the office's share, else refuse). **Packages** (`apps/`, `vms/`,
  `server/`, `flash/`, each with `manifest.json`) never deleted; also inside `domains/<vm>/.uso-backup/` and the app's folders
  (`testBackupInside`). **Kopia** per app/VM; never a source under another's policy path, never `@` in a source path. **New
  things stay local until the user decides** (`preset_new`; only Apply makes a default so). **VMs**: `prepare =
  shutdown|freeze|pause|none`, never forced off, a late VM paused (warning). **Array stop ends a run at once** (`aborted`, exit
  3, shown as stopped, never failed); `--recover` at the next start. **Sleeping pools** `wake|skip` (skip = left out and said,
  never failed; backup place and data folder pools always woken). **The retention never thins a partner's copies or the
  storeroom** (`ub_prune_own`). **Partner phase:** one dataset per unit, `partner_ssh_cmd()` the one place for ssh options,
  never `zfs send -s`; several units of a partner at once only while that moves more (`UB_PARTNER_STREAMS`); what a partner
  didn't get is a warning in that run (`testPartnerAtOnce`). **Ignore rules are relative to the share in settings.ini and
  in the office, and have the source's shape in Kopia** (2.86.1): whoever hands a rule to Kopia goes through
  `kopia_want_ignores` (`rule_for_layout`: one per base when the share is one subfolder per base) — never `cfg_list
  … kopia_ignore` as written; the run sets them right before each upload (`layout_policy_align`) and never uploads a source
  whose rules Kopia refused (`testBackupLayoutRules`) — for every target: an extra target's policies are loaded again
  after `target_policies_align` changed them (the root's before the sources below it are looked at: a global rule changed counts the same night, `testBackupTargetGlobalRule`), the mark `layout-rules.json` is «main»'s alone. **What the engine itself
  leaves out of a share** (parts of apps and VMs with a source of their own, the backup place's working data —
  `kopia_engine_ignores`, `kopia_place_rules`) is part of `kopia_layout_ignores`: the drift check does not report it
  missing, the run sets it; a new folder the office writes into the backup place's share that is not for a new
  server goes into `kopia_place_rules`, never the packages, manifests or `server/`. Fixtures run on the tests' clock
  (checklist 3).
* **Extra targets** (engine 2.87, `lib/common.sh` section 14): `targets.ini` beside `settings.ini` — never a section of
  `settings.ini` (an older engine refuses unknown sections); read only by `targets_load` / `backupReadTargets()`, written by
  `backupTargetSet()` (tolerant). One Kopia container, a config file per extra target: **every Kopia call carries the
  context's config argument** (`KOPIA_CFG_ARGS` after `--no-progress`; PHP `...$cfg` after `'kopia'`; `testTargetsKopiaCalls`
  greps for any without it); its state in `state/target-<id>/`; the **uniqueIDHex guard** (engine `target_check`, Consultant
  `advisorKopiaGuard()`) before anything is written. «main» stays `[kopia]` with its old files and calls; no `targets.ini` =
  the run of 2.86 (`testBackupTargets`). The mount phase runs when «main» or any target runs; the backup place goes to every
  extra target (tagged `uso-place:1` there). **Around a target's step:** `targets_check` (plan; also check mode and dry runs)
  only looks; `target_begin <id>` right before the step takes `state/target-<id>/busy` (flock, fd 8, held for the step),
  opens the storage (`target_storage_open` — the seam for USB disks and folders; never called from the plan) and repeats the
  guard; `target_end <id>` gives both back, also from `targets_finish` on a stop. **Storage not ready = held back, never
  «emptied»** (`target_storage_there` before any «gone»/«emptied» word). A target speaks in its own codes (`target_held`,
  `target_gone`, `target_maint_owner`, `target_maint_stale`), never «main»'s `kopia_held`. «main»'s repository id is asked
  from Kopia itself when «main» doesn't run (`target_main_repo_load`; the Consultant's one call without `...$cfg`, marked
  `kopia-main`). **Maintenance** is the engine's (`target_maintenance`): owner checked, taken when there is none, run only
  as owner, never `--safety=none`; the Consultant's `advisorKopiaMaintOwner()` reports and, asked (`own_maintenance`),
  takes it. **«main» not running** (`new_main_runs`): `new_local_run` carries «main»'s notes and pending rules over
  unchanged and still gives the targets their rules.
* **A USB disk as a target, Kopia mode** (engine 2.88; agent `agent/lib/targetdisk.php` — the same rules on both sides):
  the office mounts the disk itself (plain XFS, by `fs_uuid`) at `/mnt/addons/UnraidSecretaryOffice/targets/<id>` for as
  long as it is used — the engine in `target_storage_open`/`_close` under the step's busy lock, the agent after
  `targetBusyTake()` — never Unassigned Devices' mount (mounted elsewhere = refused). **Identity = `fs_uuid` + the marker**
  `.uso-target.json` (target id + `server_id`, computed from Unraid's GUID each time, never kept in a file); device names,
  serials, by-id and `devs.ini` are hints only; «USB» = `TRAN=usb` (never HOTPLUG), no size-0 media, never the boot stick
  (`targetUsbDisks()`). The repository lies in the disk's folder `kopia/` — an unmounted disk is «cannot access storage
  path», never an empty repository. **The container's mapping** `/uso-targets` ← the targets' folder, Read/Write - Slave:
  the Consultant's template carries it; for a running container he only says what to add (`ad_target_mapping`,
  chip `usb_map_no`) — nothing of a running container is changed from here. **The RAM guard** before a repository is
  created and before every step: the marker with this id read from INSIDE the container (`target_storage_there`,
  `targetSeenInside()`). **Storage not there is never «gone» or «emptied»** (`kopia_storage_absent`, also for «main» in a
  folder on something unmounted). Not plugged in: `absent`, no warning, a message at once and every 7 days
  (`target_absent_note`, `notify.target_absent*`). Full and pulled end the step and keep what is there (`target_full` — 2.99.7: the line
  `target_free_low` looked at before each source and, `target_room_look` in `kopia_one`'s wait loop, every few seconds while Kopia
  uploads; below it `kopia_stop`, then `target_repo_check` reads the repository (`target_repo_unread`; Kopia silent: `target_repo_silent`),
  then `target_full_tidy` (Kopia's retention and maintenance, also below the line before the step) — a disk is never filled to the last byte;
  **On his page (2.1.1, `backupTargetFull()`, the target row's `full`):** since when, how much was free, what has no copy there, from result.json,
  history.jsonl and states.json alone, never a look at the disk; a run that never got to its room (not plugged in, stopped) changes nothing of it. The page asks
  `targetFull()` everywhere before it says «first copy» (`isFirstCopy()`): the estimate goes on without a full target, a number nobody measured is «unknown»;
  `target_yanked` — gone = the UUID no longer names the partition that is mounted AND (2.92) the kernel has no such
  partition any more in `/sys/class/block`; 2.91: looked at also WHILE Kopia
  uploads, `target_gone_look` in `kopia_one`'s wait loop — links and the mounts file only, never a read of the disk; gone
  for `UB_TGT_GONE_CONFIRM` s ends that target's upload through `kopia_stop`, which ends only the process of the Kopia
  context at work, and a stopped upload is failed whatever its client's exit code); mounted elsewhere when the step
  ends is never «may be unplugged» (the proof: «A slow, stalled, cloned or still used disk» below). **A disk is never let go under a Kopia still writing there** (Kopia makes a missing
  storage folder anew — in RAM): the engine ends every Kopia process with the target's config argument first
  (`target_kopia_end`; one that stays: the disk stays mounted), `agent.sh` `targets_release` leaves a target alone whose
  busy lock is held and detaches a busy one only when it is a Kopia target and no such process runs (an unencrypted one: never); after a detach the mount folder is never
  removed; files found in the mount folder with nothing mounted are never mounted over or deleted (`target_ram_files`,
  PHP `Problem('target_ram_files')`); a real run's start lets go what nobody holds (`targets_stale_release`). Notes: `state/target-<id>/disk.json` (`targetDiskState()`),
  `state/target-expected.json` (`watchmanTargetExpected()`: a pulled disk's I/O errors aren't booked — only from `last_ok` on, the
  last source that ended well; a disk that stayed plugged in is never excused). The recovery sheet names the target, the disk's label and the repository
  (`facts.target_name`, `target_kind`, `disk`). `testBackupTargets`, `testTargetDisk`, `testWatchmanTargetExpected`.
* **Each target its own Kopia cache — by the exec's environment** (engine 2.88, `KOPIA_ENV_ARGS`; agent `targetKopiaEnv()`,
  `agent/lib/targetkopia.php`). The imagegenius image sets `KOPIA_CACHE_DIRECTORY=/cache` for the whole container and
  Kopia 0.23 lets that variable win over the cache folder written in a config file and over `--cache-directory` (seen live
  on 0.23.1). Without the override every repository worked in `/cache`: the second one read the first one's cached format
  blob («invalid repository password» for «main»), and a failed create/connect or a disconnect removed the whole folder.
  So every `docker exec` for a target carries `-e KOPIA_CACHE_DIRECTORY=/cache/uso-<id>` (restore-only connections:
  `/cache/uso-ro-<id>`), right before the container's name; «main» is called without it. Tests grep both sides
  (`testTargetsKopiaCalls`: a config argument never without the cache).
* **Mr. Restori and the targets** (2.0.0 piece 3; `agent/desks/restore-targets.php`, `agent/lib/targetkopia.php`):
  **what a target holds is asked of the target** — `kopia snapshot list --all --json` through the target's config file,
  one row per `user@host:/path` (`rstSourcesParse()`: `<root>/.apps/<id>` an app's source, `.vms/<id>` a VM's, the one
  tagged `uso-place` the backup place, `_flash` the flash, else a share); a request names a source by `target` (`<id>`
  this server's, `ro-<id>` connected for restore) and `origin` exactly as listed (`rsKopiaAsk()`), «main» keeps `source`.
  A target's «last copy» is its own result file (`rstLastCopy()`: `state/target-<id>/result.json` + `disk.json`), never
  history.jsonl's «main». **«Connect for restore» is read-only and his alone:** `repository connect filesystem
  --readonly --persist-credentials` (Kopia 0.23.1: `clientOptions.readonly`, writes refused «storage is read-only»)
  into `/config/uso-ro-<id>.config`, the disk mounted `ro` by the office for as long as it is read, remembered in
  `data/restore/targets.json` (`{v: 1, connections, found, places, looked}`, exact shape, changed only through
  `rstChange()` under its own lock — the agent and a restore job both write it) — **never in targets.ini, so no backup
  run sees it**. A second connect of a connected disk is refused (`restore_target_connected`), never a working
  connection dropped for an unproven password. The password: `apiSecretStash()` → RAM → Kopia's stdin (`TARGET_KOPIA_SH`); kept only by Kopia beside
  its config file. **Before anything is believed** (`rstOpen()`): the target's lock shared (`targetBusyShare()` — readers
  together, never beside the engine's exclusive hold; the engine's `flock -n` sees them), the marker with this id at the
  mount and from inside the container, and the uniqueIDHex guard through this very config file (the recorded repository,
  read-only for `ro-`, at the disk's path). The last reader unmounts what a reader mounted read-only (no `sync` for a
  read-only mount). **A reader's mount is read-only, always** (`targetMountForRead()`, review S6): a read/write mount a
  killed engine step left is taken down and put up `ro` when the reader is the only holder (its shared hold upgraded
  for the moment), otherwise the request is refused (`restore_target_busy`). **Kept open between clicks** (S7): in the
  agent — never in a job, a tool or a test — `rstClose()` keeps the target (lock held, disk mounted) for `RST_KEEP`
  (45 s) after the last request, the desk's tick lets it go (`rstIdleTick()`); a kept one is reused only while its
  disk is still the one mounted, and `rstDrop()` lets it go before a disconnect, a connect or a take-over, before the
  Consultant takes the target, before the office starts a backup run itself (`rstDropIdle()`), and at the next tick
  once a backup run is going (the engine takes a target alone at its step and never waits — a run that reaches that
  step within the same tick still finds it busy and skips the target with its warning). The lock files are opened
  close-on-exec (`fopen(…, 'ce')`): on PHP 8.4 a plain handle reaches every `proc_open` child, and a job launched
  while a target was held would have kept the hold for its whole life. **A kept one goes at once when a restore job reads
  it** (review M3): the job is then the last reader and unmounts at its end - kept here, the job's end found the hold and
  left the disk mounted, and 45 s later the agent let go while the job still held it. **Nobody reading, still mounted**:
  every `RST_SWEEP_EVERY` (10 s) `rstSweep()` takes the lock of a files disk mounted read-only that no request of his, no
  restore job and no backup run holds, shared like any reader, and lets it go (unmounted when it is the last one). A USB
  row's `reading` is **the office's read-only mount** (`targetReadMounted()`, /proc/mounts) - on both desks, so they say
  the same, and never «being read» without a mount (K2); a Kopia target elsewhere keeps `rstReading()`. Through /mnt/user
  a reader's flock need not show in /proc/locks at all (shfs gave the busy file an inode without its backing one), so a
  lock seen there is no answer to «may it be unplugged?». `rstPlugTick()` (3 s): his USB targets' device links and mounts
  changed - his state looked at anew (K8: «not plugged in» here while Mr. Backupsy, who looks each time, said «plugged in»). **Plugged disks without a look** (S8): `targetPlugged()` reads the device links
  only (`/dev/disk/by-label/USO-xxxx` → `by-uuid`, USB by sysfs) — the state scan and `rsFit()` never run `lsblk`; the labels
  of those not known here yet are the state's `targets.plugged` (`targetPluggedLabels()`);
  `targetLookDisks()` runs on the four clicks alone (look, connect, take over, take over as this server's). «Look for backup
  disks» notes the marker of this server's own targets among them in `marker.json` (review M1: the foreign mark in the
  row at once, not after «States…» → «Read again»); each found disk keeps the marker's `target_name` (what its server
  called it, written by the office into the marker since 2.0.0) for the take-over dialog (K3). **A restore that is stopped** (S2):
  `docker exec` hands no signal on, so `rsDoKopia()` ends the Kopia process inside the container before the target is
  let go (`targetKopiaEnd()`: host pids from `docker top` by `--config-file=` and the restore's own folder; INT, TERM
  at 10 s, KILL at 15 s); one that will not end keeps the disk mounted (`rstClose($k, true)`), only the lock goes.
  A stop never counts as «ok»: `docker exec` ended by a signal leaves with 0 (seen live, USOTest4 2026-12-07 — a
  stopped fetch was noted as a backup place with a part of its files), so `rsDoKopiaRun()` fails the step whenever a
  stop is set and the container is asked for leftovers after every target step.
  The step opens its target before it makes anything and fails `target_not_ready` when the plan's container is not
  the one asked now. **Where a target's source lands** (S9, `rsKopiaLive()` with the row): its kind decides — the place
  and the flash are staged only, a share or an own source maps to a live path only from a root of one level, a share
  with a leading dot never. **The new-server
  path:** connect → «Fetch the backup place…» (the tagged source restored to `<restore folder>/<id>-place-<time>`) →
  the job notes it in `targets.json` (`places`: `{top, target, name, from, server, time, fetched}`, `rstPlaceNote()` — never
  derived from the journal list, which shows the newest `RS_KEEP` only; review S3) → `rsTargetPlaces()` makes it his
  backup place, the folder looked at each time (a place that lies there in parts, `uso-layout: split`, only when exactly
  one part holds the packages — the plan says so, `after.kopia_place_split`) (`rsPlacePulled()`'s second provider;
  treated as another server's word, `rsForeignPath()`: every noted top, taken or not) → packages, `server/settings.ini` and «Onto a new server» work as from a partner's pull; shares
  come back per source. No place in the repository: the enumeration alone, said on the page (`tg.no_place`). **«Take
  over…» is another step** (`targetAdopt()`): the tick + the password, the lock exclusive, a read/write connect into the
  engine's `uso-<id>.config`, the guard, then targets.ini (its bytes kept for the way back), then the marker rewritten
  with this server's id — the old server's runs refuse the disk from then on (marker ≠ its id) —, and LAST `maintenance
  set --owner` (review S1: the repository is touched only when the take-over stands). The marker refused: targets.ini
  put back as it was (`target_adopt_marker`); any failure after the connect disconnects a connection this call made;
  the owner not set: the take-over stands, `owner_set: false`, said on the page with the way out. **The pair of a
  Kopia call** — config argument and cache — comes from `targetKopiaArgs()` as one value; no helper defaults either to
  «main»'s (`rsKopiaCmd()`, `advisorKopiaLock()`, `advisorKopiaMaintOwner()` take both, `rsKopiaRun()` from its context
  alone), and an exec list never ends with `'kopia'` (`testTargetsKopiaCalls`). Tests never see the test server's own
  disks (`OFFICE_DEV_DISK`); `$ctx['bin']` names stand-ins for mount/umount/sync. `testRestoreTargets`,
  `testRestoreTargetsFlows` (a disk that comes and goes: each take-over failure and what it leaves, the stopped
  restore, the fetched place, the kept-open target).
* **Mr. Restori reads a USB disk of plain files** (2.0.0, USB piece F4; `agent/desks/restore-files.php`; for everybody since F6). His section and tile `usb`
  («USB disks», `#/restore/usb`, `targetsSection()`) holds the disks of both modes and «Look for backup disks»; `kopia` is the repository alone. **A disk is a stranger's**: nothing on it is believed before it was checked. **Opening** is `rstOpen()` with
  the files branch `rsfOpenChecks()` — the same shared lock, «kept open between clicks» and letting go as for Kopia targets
  (so: at the job's end, by the tick, at the array stop through `agent.sh targets_release`, at a let-go and the remove with
  the agent's end), but no container and no password: plugged in (`restore_files_absent`), not asleep unless `wake` or a
  job the user started (`rsfAsleep()`: devs.ini `spundown`, a state file — never a look; `restore_files_asleep`), mounted
  read-only by the office with every option of `TARGET_MOUNT_OPTS` and the mounts file saying so of exactly its partition
  (`restore_files_unsafe`), the marker the recorded one — id, `mode: files`, `folder`, `server_id` (this server's own id
  computed each time; a connection's as noted at the connecting) — and the server's folder a real folder of that disk
  (`restore_files_marker`). **This server's own target whose marker names another server** (same id, mode and folder, another
  `server_id`: a new USB stick here — the id goes with the flash's GUID — or another server took it over; only the user knows
  which) is read all the same, read-only, as that server's disk (its states and those of its `heir_of`), never written; the
  page says «another server's mark» and offers **«Take over as this server's…»** (`files_adopt` with `how: replace` only:
  marker written anew with this server's id, the old one its heir, targets.ini as it is; `restore_files_own_beside` for
  «beside»). The same for an own **Kopia** USB target (`target_adopt_own`, `rstAdoptOwn()`): only its marker written anew, its
  `repo` kept (one naming another repository than targets.ini: `restore_target_wrong_repo`), nothing of the repository touched. **Who decides it was seen**: `state/target-<id>/marker.json` {v, id, whose
  (mine | other_server | wrong_disk | no_marker), server_id (this server's id at that reading), name, time} — written by the
  engine's step whenever it really read the marker (`target_marker_note`, 2.99.6), by his own reading (`rsfOpenChecks()`) and by
  a take-over (`mine`); a step that never got to the marker (absent, busy, a disk that did not answer) leaves it, so the hint
  stays until the marker is read again (`targetMarkerWord()`, `targetOtherMark()`: only under this server's id now). Both desks
  go by it (`rsfOther()`, `backupTargetsState()` `other`); without the file (an engine before 2.99.6): the last look's `other`
  and result.json's `why`. A take-over notes `adopted` (its time) there, kept by every later reading that finds the disk this
  server's (`target_marker_note` too): the engine's next step finds another server's token on the disk and says why
  (review M2: «taken over here», a log line, never the «copy of another disk» warning) - only while the take-over is newer than
  `session.json`. A take-over from another server is read at once (K1), never an empty «States…». **Names come from listing folders, never from a JSON**; only real folders on the disk's device;
  a state = a dated folder and its record, a plain file ≤ 1 MiB in exactly the engine's shape for this folder, this state and
  this server (`rsfRecord()` = `UB_FILES_JUDGE`'s `good`). **Lists only show**: this server's target by the engine's
  `state/target-<id>/states.json` (or his own look when newer), a connected disk by his own look
  (`data/restore/files-<key>.json`, root only; `rsfLook()`, «Read anew») — both read through one bounded shape
  (`rsfListUnits()`), shown with nothing mounted (`targets.rows[].list`, action `target_states`). **What counts is read again
  when a state is picked** (`rsfStateOpen()`: folder, record, the running number the list showed) and once more by the job
  (`files_open`). **States are moments** «brought back elsewhere» (`rsFilesStates()`, beside `rsKopiaRestored()` and
  `rspRestored()`; id `usb:<key>:<s|a|v>:<state>`, `usb` carried through `rsMoments()`): the share's unit, and for an app's
  or VM's folder its own unit by package folder; `holds` is null while the disk isn't open — never mounted for a list. Picked
  (`rsfMomentOpen()`): the blocker («plug in the USB disk», asleep with «wake» offered, not as listed) or the plan's notes —
  `note.usb_from`, the files the backup could not read (`missed`, below this folder; `_old` when all are there from an earlier
  state), parts copied while running (`live`), a loss nobody confirmed, a run that did not end cleanly. **A plan that reads
  the disk** (`rsfPlanWrap()` in `rsPlan()`, by the steps' sources below a target's mount): those steps carry `target` = the
  key (so rsync's exit 23 names the missing files, and the row says «being read») and `foreign`, and the disk's own steps
  stand around all others: `files_open` (held for the whole job, each state looked at again; another running number =
  `files_state_changed`, nothing touched) and `files_close`; `rsJob()`'s end lets go in any case (`rsfReleaseAll()`).
  **Never a du on the disk**: `rsSizeOf()` asks `rsfSizeOf()` — the record's count for a whole state, a bounded walk inside
  (lstat only), else the whole state's size once as an upper bound (`note.usb_size_upper`, never an entry's own size);
  `rsDuQueue()` skips such paths. **Another server's word**: `rsForeignPath()` is true for every path on a target's mount
  (no device nodes, no set-uid bits, no file capabilities, VM XML and compose files as from a partner). **Connect for restore** (`files_connect`,
  `rsfConnect()`): no password; noted in `data/restore/files-targets.json` (his alone, root only — never targets.ini, never
  targets.json, whose older readers would drop it); refused for this server's own target, a connected one, and a disk
  carrying the id of one of this server's targets (`restore_files_twin`: one id is one mount point and one lock; this server's
  very disk whose marker names another server by now: `restore_files_taken` — read and taken over as its own target there —,
  or another server and another folder, taken over «beside»: `restore_files_taken_beside` — neither read nor taken over here,
  the way out is removing the target).
  **What comes from such a disk** (`rsfForeignOpts()`, every disk of plain files, this server's own too — its marker and
  records prove nothing about who wrote a file): no device nodes, FIFOs or sockets, no set-uid bit, no set-gid bit of a
  file; a FOLDER keeps its set-gid bit (`--chmod=u-s,Fg-s`: a share's folders carry it on purpose, and it gives nobody
  anything); never `security.capability` (from a partner's copy neither) — said in every plan (`note.usb_plain`) and in the
  restore's log, never silently less than a local restore.
  **A disk that goes away without being pulled out** (review F4): rsync then ends with 23, and listings, `is_dir()` and the
  marker still come from the cache. So before a copy that could not read everything counts, `rsfAnswers()` reads the marker
  past the cache (`dd iflag=direct`, through `targetApart()`): no answer = `copy_failed` — nothing is swapped in, the share
  stays «not complete» and can be continued, a place is not noted. One bad sector on a disk that answers stays a warning with
  the file's name. **Reads for a page** (browser, plans, sizes) go through `rsfRead()`: apart, all of a request's entries in
  one go, given up after `TARGET_MOUNT_WAIT` (`restore_files_silent`). The look at a whole disk (`rsfScan()`) says with every
  unit that it goes on (`runApartBeat()`): the limit is for silence, not for a slow disk with many states.
  **Folders of apps and VMs with their own unit** are not in their share's state (the engine). `rsfUnitsNote()` names those
  below what comes back and not in the picked state (`note.usb_units`, `after.usb_units`: the plan and the result), and when a
  folder around one is swapped in, where today's lies afterwards (`…_aside`). Nothing is fetched or moved back by itself.
  **In doubt**: the disk can't say it. `rsfDoubt()` keeps the engine's word for the same state and number when his own newer
  look is shown, and adds the runs its `session.json` holds as unclean or never closed (while no backup runs) - not those in `trusted` (their session said its
  clean end on the disk: compared by the next backup, never «in doubt» here).
  **Let go:** a reader's last close and the agent's sweep (`rstSweep()`, every 10 s: a disk mounted read-only that nobody of the office holds - a killed job,
  two readers that each left it to the other) unmount **never lazily**: a disk something outside the lock still stands on stays mounted, both desks say «being
  read», the sweep tries again (said in the log once). The sweep takes Kopia USB disks too (this server's target, a connection), never under a Kopia process
  still reading through its config in the container (docker top, at most once a minute). A restore job asks a target's lock again for up to `RST_JOB_WAIT`
  10 s: the agent holds it alone for the moment it unmounts what it kept for the page.
  **An unmount says what stopped it** (`targetUnmount()`'s `$why`, 2.0.0 round 6): `busy` (umount refused: something stands on
  the mount, it stays), `hangs` (a sync or umount not done in time — left behind waiting in the kernel or, round 7, killed at
  the limit; it stays), `held` (unmounted, the server still holds the filesystem), `write` (unmounted, the sync said an error).
  A sync or umount left behind is **remembered by the target's id** (`$GLOBALS['targetLeft']`, `targetLeftWaits()`: while that
  process still runs): a reader's next unmount (never `$lazy`) says `hangs` at once and starts nothing beside it — one click on a
  disk that hangs waits the still time once, the next ones not; forgotten once the command ends. Unknown after an agent restart
  and in a job's own process: there a new try is made and waited for, as before. The readers say `hangs` as `restore_files_silent`; the three take-overs (`rsfAdopt()`, `rstAdoptOwn()`,
  `targetAdopt()`, all through `targetAdoptUnheld()` before anything is written): `busy` → `target_adopt_held`, `hangs` →
  `restore_files_silent`, `held` → `target_adopt_released`. The sweep (`targetBusyShareFree()`) returns at once for a remembered
  hang. Callers with `$lazy` (the engine's end, formatting, the Consultant) only remember the hang; they still detach. «Look for backup disks» reads the states of his own disks of plain
  files anew (`rsfLook()`), and notes a marker as none only when the disk was really looked at (`seen`; a disk that did not answer leaves the note).
  **From «States…»** any unit's state is browsed (`rsfBrowse()`: a share this server doesn't have, an app's or VM's
  unit, the flash — a kept moment's shape, `usb` in the request) and picked into the restore folder only
  (`rsfPlanPick()`). **The backup place** (kind `usb_place`, `rsfPlanPlace()`): the place's share as it lay in a state,
  one ordinary copy into `<office's share>/restore/<id>-place-<time>`, then `files_place` notes it like a place fetched
  from a Kopia target (`rstPlaceNote()`, `from` = `files@<server id>`, `server` = its name, what the page says: `placeFrom()`) —
  `rsTargetPlaces()` makes it his backup place where this server has none; the flash's archive in it counts (`flashMode()`)
  and can be downloaded (`apiFlashFile()`, only below `<office's share>/restore/<id>-place-<time>`).
  **«Take this disk over…»** (`files_adopt`, `rsfAdopt()`): only with the tick AND the question answered — `replace`:
  the folder goes on (2.0.4: with the retention this server had for it, `backupTargetKeepWas()`: removed.json, states.json — only
  on a disk whose marker names this server and that no other wrote to since, `backupTargetUntouched()`: the marker's token is in
  session.json; else no run deletes a state there until it is said, `keep-ask.json`, `backupTargetKeepAsked()`, also for a target
  of this server's another one had taken over) and the old server's id goes into the marker as `heir_of` (`targetMarkerWrite()`'s `$heirs`; only
  that makes its states this server's: `rsfServers()`, the engine's `FL_IDS`; the last 16), `beside`: a folder of its own (a
  folder of that name that holds something is somebody's: `<name>-<4 hex>`; that one too: `restore_files_beside_taken`), the
  old one never this server's and from then on reached by hand only. targets.ini first (its bytes kept for the way
  back), then the marker; nothing copied, nothing deleted; his read-only connection goes. The move page names a found
  and a connected disk in step 3 (connect, fetch the place) and the take-over in step 7 (`filesMoveLines()`).
  **The way back on another server** (a whole trial, 2026-12-16; tests/usb-way-tests.php). A disk plugged in that isn't connected
  is the first notice, in the bubble and on the tile `usb`, by its label alone (nothing is mounted for it), and then nothing says «no
  packages»; connected, the same places say whose it is and how much is on it (`list.kinds`). `rsfMark()` adds to the state per share
  and per app's or VM's folder what connected disks hold of it (`usb`: n, newest, disks, present; a folder of an app's own unit
  only where the unit's record names it): the row's button. A share that isn't here: never a button, «create it first», and for a
  name ⟦Add Share⟧ refuses the command (`shareCommand()`; the office still never makes a share). **He comes alone** where a backup
  disk is the reason (`rsFit()`: `backup_disk` and `nothing` → `alone`), no setup asked of Mr. Backupsy. **The VM service off** blocks
  a VM's plan with that sentence alone, before the disk is opened (`rsfPlanStart()`); Docker off doesn't: folders and template
  land whole. **The move by such a disk** (`byDisk` in `moveSection()`: one connected and no place yet, or the place fetched from
  one): its way only, Kopia and the partner behind `move.s3_elsewhere`, no word of Kopia from step 4 on. **Dumps** are «play them
  back» only where the database's own folder didn't come whole (`rsDumpsSpare()`: the bind that holds its data folder, by image and
  PGDATA; anything unknown: no spare), in the plan, the result and a partner's copy. **Mounted `ro` without `norecovery`** (a disk
  pulled out while written must be readable): XFS may finish its journal, so no text claims that nothing is written — the files on
  it don't change; the look does mount `norecovery`.
  **Mr. Backupsy's page** shows of such a target what the engine notes (`backupTargetFiles()`): the unit whose newest state
  lies furthest back (`oldest_copy`, `oldest_unit`), and per unit the last run held for the user's word its «That's
  intended…» with the engine's key (`empty:<folder>` for `empty`/`gone`, `base:<disk>` for `disk_missing`;
  `backupPartAccept()` takes exactly those). Tests: tests/usb-files-restore-tests.php.
* **A new target on a USB disk: who is offered, what is empty, the formatting** (2.0.0 piece 4; `agent/lib/targetdisk.php`
  from `targetLsblk()` on, `agent/desks/backup-format.php`; `testTargetFormat`). **Never listed:** not `TRAN=usb`, size 0,
  the boot stick, a device of disks.ini. **Listed with `why`, never offered** (`targetDiskExcluded()`): `stick` (removable,
  also by devs.ini's word: removable and on USB — the rule of `fanboyUsbStick()`, repeated in the core because no core
  file names a desk), `small` (< 32 GB), `is_target`, `mounted` (lsblk, /proc/mounts, swap), `in_use` (a holder in sysfs,
  a child that is no partition, or **another process has the device open** — `/proc/<pid>/fd`, `why_params.by` names it:
  preclear, dd, a qemu given the disk as a plain file hold it without any lock), `in_pool` (`zpool status -P -L`),
  `vm_disk` (libvirt's own files, no command: every defined VM's disk sources — `dev=` and `file=` — by path or by-id;
  of running VMs also USB passthrough by vendor:product or bus/device), `no_id` (no by-id link), and `no_facts`
  (**fail closed:** disks.ini, /proc/mounts, /proc/swaps, a VM's file, /proc or a disk's `holders` not readable, `zpool`
  not answering while `/dev/zfs` exists → NO disk is offered; `why_params.what` names the source — «could not ask» is
  never «no»). A disk devs.ini calls spun down is not read without `wake`; `hint` wakes that one only.
  **The verdict** (`targetDiskVerdict()`, read only: `wipefs -n -J` and `blkid -p` on the disk and every partition —
  lsblk's FSTYPE is udev's memory —, `partx` for a table the kernel shows no partition of; **`blkid -p -O <offset>`
  where a first partition usually begins** — LBA 63, 64, 2048 on 512-byte and 4K sectors, `TARGET_OLD_STARTS`: a table
  that was zapped or whose partitions were deleted leaves the filesystem there, one rescue-tool run away —; the first
  16 MiB, 256 pieces of 64 KiB spread over the disk and the last MiB through a handle; no mount of anything but an XFS
  labelled `USO-xxxx`, read-only without log replay). **The rule (the owner's): «empty» means looked at and SEEN to be
  empty. A look that failed, timed out or could not mount is never `empty` and never `unfinished`** — those two are the
  only states formatted without a further word. Each disk is looked at apart (`runApart()`): one that does not answer is
  `unreadable` and keeps nobody waiting. The same for both modes:

  | What was seen | Verdict | What the wizard asks |
  |---|---|---|
  | no table, no signature, no filesystem at an old partition's start, zeros everywhere read | `empty` (`blank`) | nothing further |
  | GPT or MBR without a partition, no filesystem at the old starts, zeros from 1 to 16 MiB and in the pieces | `empty` (`table_empty`) | nothing further |
  | no partition, no signature, but not zeros somewhere (`wipefs -a`, a preclear, an encrypted volume without a header) | `leftover`, never shown as «empty» | the tick `leftover_ok` |
  | **own unfinished formatting** (see below), partition without a filesystem, read: nothing but zeros | `unfinished` | nothing further |
  | the same, not zeros | `leftover` | the tick `leftover_ok` |
  | own unfinished formatting, its XFS still «in progress» in the superblock (`sb_inprogress`: `mkfs` never ended, no kernel mounts it) | `unfinished` | nothing further |
  | own unfinished formatting, its XFS mounted and listed, its log clean (`xfs_logprint -t`), at the top nothing but that formatting's marker without a repository and its empty folders (`bare`) | `unfinished` | nothing further |
  | the same with its marker, but a file at the top, any other folder, anything inside, a marker that names a repository, a log not clean or not to be read | `uso` | the tick `wipe_uso`, naming server and last write |
  | the same without a readable marker | `foreign` | never formatted |
  | the office's disk of any server: one partition, XFS, the label of the marker's id | `uso` | the tick `wipe_uso`, naming server and last write |
  | the office's label, but the look could not mount it, list it, or got no answer in time | `unreadable` | never formatted |
  | the office's label without a marker, or with another id's | `foreign` | never formatted |
  | any other filesystem, partition, LUKS, BitLocker, RAID, LVM, ZFS; `old_fs` (a filesystem whose table is gone); `table` (a type nobody can count: aix, atari …) | `foreign` (`found` names it) | never formatted |
  | a tool did not answer, a malformed answer, kernel and lsblk disagree, sizes differ, a read failed | `unreadable` | never formatted |

  «Own unfinished formatting» = this server's journal says it wiped exactly this disk (by-id name, size) and never reached
  targets.ini, and the one partition carries the office's GPT name at sector 2048. The log is asked because the look
  mounts without replaying it: on a disk pulled while mounted a file may exist that only the log knows. What the pieces
  can't see: data on a disk whose table and ends are zeros and that lies between all 256 pieces of 64 KiB.
  **Formatting** = the atd job `backup-format` under the engine's lock (`{holder: backup, mode: format}`,
  `RUN_DIR/format.open` for the array stop; the plugin's install/remove guard knows the job). **The race guard:** the
  disk opened once by its by-id name, `flock`ed, the handle held to the end (the kernel gives its sdX to no other disk
  meanwhile); the node's device number compared with the handle's before every writing call (`backupFormatTool()` is
  the one door for `wipefs -a`, `sgdisk`, `mkfs.xfs`); exclusions and verdict asked again and the disk's `key` (by-id
  name, **USB port**, size, model, serial, every signature, the verdict, and of a disk that is not zeros **the hash of
  what was read** — enclosures report the bridge's serial, two drives must never share a key) must be the one the page
  sent — else `target_format_changed`/`_excluded`/`_gone`/`_busy`, nothing written. A job that starts more than
  `FORMAT_QUEUE_MAX` (5 min) after the click does nothing (`target_format_stale`). **TERM** (agent.sh at the array stop)
  ends the running tool (TERM, KILL after 2 s) and the job the ordinary way: journal `interrupted`, lock, note and marker
  given back; no tool inherits the lock file (`'ae'`). **Every step has a limit, and what SIGKILL does not end never keeps
  the engine's lock:** the job holds the locks and waits, the work on the disk is done in a child that gave both up
  (`backupFormatApart()`); a tool or child that waits in the kernel is left behind, the formatting has failed, the journal
  names the process (`left: [{pid, start, boot, tool}]`). **Why a left-behind `mkfs` can't do harm later:** it has the
  device open, not a name, and the kernel gives that device to no other disk while it is open; with SIGKILL pending it
  never returns to its own code, so it starts no further write, and the one it waits in ends with it; until that very
  process is gone its disk is not offered at any port (`in_use`, `held`), keeps its `flock` and is no target. No typed serial; the log names model, size, the serial's last
  four. Then GPT, one partition, XFS `USO-<first 4 of the id>` — **with a feature set said in full, never mkfs.xfs'
  defaults of the day** (`FORMAT_XFS_OPTS`: what was the default at Linux 5.15 — crc, finobt, sparse inodes, reflink,
  bigtime, inobtcount; no rmapbt, nrext64, exchange, parent, metadir: xfsprogs 7.3.0 makes all of those, kernel 6.18
  calls metadir EXPERIMENTAL at every mount, and the disk is for a restore on another, maybe older server). Switches,
  not a profile file; the ones an older mkfs.xfs does not know (`FORMAT_XFS_LATER`) left out on its refusal; the
  superblock's feature words read back (`backupFormatXfsOdd()`, `xfs_db -r`) and the disk handed over only with
  exactly `FORMAT_XFS_FEATURES` — a new feature needs a decision here, not a new xfsprogs. Then mounted through `targetMount()`, the marker, the folder
  `kopia/`, unmounted, and LAST the section in targets.ini (`kind = usb`, `mode = kopia`, `name`, `created`, `config`,
  `fs_uuid`, `disk_hint`) — it reads **`no_repo` until the Consultant's «create»** (`advisor.kopia_repo` with
  `target: <id>`): **the wizard must lead straight from «formatted» into creating the repository** — a target left at
  `no_repo` makes the engine warn at every run. A failure before leaves no target; the journal
  (`data/backup/format-<id>.json`, `wiped`) makes the half-made disk `unfinished` (as in the table). Mode `files`
  needs no repository: the disk is ready once formatted — «The unencrypted USB disk» below. Tests name their own disks (`OFFICE_LSBLK`,
  `OFFICE_DEV_DISK`, `$ctx`) and never reach a real tool. **The API (Mr. Backupsy's desk):**
  * `backup.target_disks {wake?: bool, hint?}` → `{ok, disks: [disk], modes: ['kopia', 'files'], min_bytes, leftover_allowed:
    bool, server: {known, name}, targets: {n, max}, job: view|null}`. `wake: true` reads sleeping disks — with `hint`
    only that one. `disk` = `{key: 32 hex|null, hint: 'usb-<12 hex>'|null, dev, vendor, model, size, serial,
    serial_tail, offered: bool, why: code|null, why_params: {path|pool|vm|by|what|name,id}, asleep: bool, parts:
    [{fstype, label, size}], verdict: null | {state, why, found: [{kind: fs|luks|bitlocker|raid|lvm|zfs|part_blank|
    data|old_fs|table, type, label, part (0 = the whole disk), size}], uso: null | {id, mode, whose: mine|other_target|
    other_server|unknown, server_name, created, repo: bool, label, fs_uuid, last_write: epoch|null}, unfinished:
    id|null}}`. Texts: `tdisk.why.<why>` (+ `asleep`), `tdisk.verdict.empty_blank|empty_table|leftover|unfinished|
    uso_mine` (whose mine or other_target) `|uso_other_server|uso_unknown|foreign|unreadable`, `tdisk.found.<kind>`.
    Calling it marks the plugged disks as seen.
  * **`leftover` on the page:** never listed under «empty»; its own row text (`tdisk.verdict.leftover`) and its own
    confirmation the user must tick (`tdisk.leftover.confirm`) before `leftover_ok: true` is sent. `leftover_allowed:
    false` (the ONE switch, `FORMAT_LEFTOVER` in backup-format.php; on — the owner's decision of 2026-12-07) = show such
    a disk as not formattable, no confirmation offered — the backend then refuses it whatever is sent.
  * `backup.target_format {disk: key, hint, mode: 'kopia', name, leftover_ok?: bool, wipe_uso?: bool}` → `{ok, id, job:
    view}`. **Always send the disk's `hint`:** without it no sleeping disk is read and a disk devs.ini still calls spun
    down is «not found»; with it only that disk is woken, never the other USB disks. `leftover` needs `leftover_ok:
    true`, `uso` needs `wipe_uso: true` (each the user's word for exactly that state — for `uso` the page names whose
    it is, the server and `last_write` first); without it: `target_format_confirm {state}`. Problems:
    `target_format_changed` (look again), `_not_empty {state}`, `_confirm {state}`, `_excluded {why}`, `_mode`, `_name`,
    `_name_taken {name}`, `_max {max}`, `_running`, `target_no_server_id`, `backup_running`/`setup_running`/
    `restore_running`, `atd_off`.
  * `backup.target_format_job {id}` → `{ok, job: view}`, polled until `result` leaves `queued`/`running`. `view` =
    `{id, result: queued|running|done|failed|refused|interrupted, stage: check|wipe|partition|mkfs|marker|target|null,
    reason, reason_params, mode, name, label, fs_uuid, created, started, finished, wiped, in_targets, disk: {hint, model,
    size, serial_tail}}`; `reason` is an `errors.<key>` (`target_format_failed {step}`, `target_format_write {path}`,
    `target_format_busy {by}`, `target_format_stale`, `target_format_interrupted {step}` …). `wiped: false` on a
    failure = nothing was written to the disk. On `done`: go on to the repository (above).
  * `backup.target_remove {id}` → `{ok, id, targets: [row]}` — takes the target's section out of targets.ini and
    **nothing else**: the disk (marker, repository, copies), its Kopia config file and `state/target-<id>/` stay; the
    office never wipes for a «remove». Works for every kind of target. Afterwards a USB target's disk is the office's
    own disk that is no target (`uso`, whose `mine`): Mr. Restori can take it over again, or it is formatted anew with
    `wipe_uso`. Refused while in use: `target_format_running`, `backup_running`/`setup_running`/`restore_running` (the
    engine's lock, which it holds for the write), `target_remove_busy {name}` (the target's own hold, or its disk's
    mount not letting go cleanly), `unknown_target`.
  * His state (`backup.json`, files and device links only): `targets: [{id, name, kind, mode, ok, problem, created,
    label, disk_hint, level: usb|offsite|local (backupTargetLevel()), reading: bool, present: bool|null, disk:
    targetDiskState()|null, last: {result, why, finished, first_done}|null}]`, `usb: {plugged: [{hint, model, size, new: bool, target: id|null}]}` (sysfs once a
    minute; the seen list `data/backup/devs-seen.json` — the first look takes everything as seen), `format`: the newest
    formatting's `view` or null. `reading`: a USB target while the office has its disk mounted read-only
    (`targetReadMounted()`, review M3 - what Mr. Restori's rows say); another target by `targetBeingRead()`, his shared hold
    seen as a READ flock in /proc/locks — never by taking the lock. A target without `disk_hint` (taken over at Mr. Restori)
    is matched to its plugged disk by its filesystem's device link: never offered as «newly plugged in» (K8).
  * **«local + USB disk» in the setup:** while every Kopia target that takes copies is a USB disk, «main» too (`onlyUsb()`), the keys of `USB_WORDS` (desk.js) are read from
    their twin `<key>_usb`: the level's name wherever it is picked or quoted, its hints, what travels with a share. A new text with «offsite» for that level gets a twin and its line there.
  * **Levels from what arrived (2.0.0):** `backupTargetLevel()` — `usb` for a USB disk (both modes) and a folder under
    `/mnt/disks/`, `offsite` for S3 and a folder under `/mnt/remotes/`, else `local`; `backupTruth()['targets'][id] =
    {name, level, good: {source: time}}` from the history's `targets[].done`; `backupProtectionInfo()` lists `targets`
    `{id, name, level, ok}` and raises the level only by a target that holds a good copy of the source (never «offsite»
    for a Kopia folder on a USB disk). **«main» by the same rule:** the engine (2.89) writes its repository's folder
    on the host into `kopia-count.json` (`path_host`), `backupMainLevel(storage, path_host)` → `truth.main: {level,
    storage}`; not known yet = `unknown` on its row (a share's level then as before 2.0.0: a folder `local`, else
    `offsite` — `backupMainProtLevel()`). A copy on a target older than it should be: the reason `target_old` with
    `since` (measured against `truth.last_start`). A folder or VM left out of Kopia is never raised by its share's
    copy. The page: `Office.backupChip('usb')` (`protect.usb`, `protect.partner_usb`), the rank none < local < usb <
    offsite on every desk (Mr. Restori's weakest folder, Ms. Dustdevil's places).
  * **«Something takes Kopia copies» = «main» on OR a Kopia target** (whole, or waiting for its repository) — a server
    with a USB disk alone backs its shares up to it: `kopia_copies` in setup.sh (2.89), `kopiaCopies()` on the page; the
    engine's run goes by `copies_any` (2.92; whole targets only, of either mode: an unencrypted disk alone plans the same units). `KOPIA_ENABLED` alone is asked only for what is «main»'s own
    (its container, policies, old sources). `testSetupUsbOnly`, `testBackupPresets`.
  * **The page (Mr. Backupsy):** the overview's tile `targets` («Targets», route `#/backup/targets`; `#/backup/kopia`
    stays its alias) — «n / m up to date», a line per target worst first; the setup's step `targets`
    (`#/backup/setup/targets`) — «main»'s switch and Kopia's facts (moved from «Basics»), a row per extra target
    (`Office.place('target:<id>')`), «Add target…» (USB disk = the wizard; partner → the Team Lead; no
    cloud or folder target yet — nothing creates one; «main» is the way there, with the Consultant). The wizard: `target_disks` → the disks (only `twFormattable()` ones as a choice) → name, mode, facts,
    the user's word → `target_format` → `target_format_job` polled → `#/advisor/repo/<id>`: the Consultant's
    `advisor.kopia_repo` with `target` (a USB disk: create only, the password alone; his state's
    `kopia.targets_waiting: [{id, name, kind}]`), then that target's recovery sheet. That route always asks his state
    afresh before it looks for the target: the kept one is older than the disk.
* **The unencrypted USB disk** (`kind = usb`, `mode = files`; engine 2.92: the ground, 2.93: the copies, 2.99.1: offered to everybody; `testLeftRun`, `testUsbFiles*` in `tests/usb-files-tests.php`, part `usbfiles`; `testUsbWrite*` in `tests/usb-write-tests.php`, part `usbwrite`: a real XFS in a loop file, root; `testUsbParts*` in `tests/usb-parts-tests.php`, part `usbparts`: whole runs on real ZFS pools of their own, with `lib/parts.sh`). The same disk as in Kopia mode (plain XFS,
  `fs_uuid` + marker, mounted by the office at `targets/<id>` only while it is used), plain files in this server's folder
  instead of a repository: no Docker, no container, no mapping, no Kopia context. **targets.ini:** `fs_uuid`, `folder` (ONE
  name, `UB_TGT_FOLDER_RE`/`TARGET_FOLDER_RE`, fixed at formatting), `keep` (`d w m`; none = `7 4 6`; unreadable = the target is
  `invalid`, never a guess), `keep_vms` (2.99.6: so many full copies of each VM, 1-999; none = `UB_TGT_KEEP_VMS`/`TARGET_KEEP_VMS` 2; unreadable = the same), `name`, `created`, `disk_hint`; no `config`, no `repo`. **Marker:** `mode: files` and `folder`, both
  equal to targets.ini's, one JSON object in a plain file of at most 4096 bytes. **The options** `UB_TGT_MOUNT_OPTS` =
  `TARGET_MOUNT_OPTS` (`noatime,nodev,nosuid,noexec,nosymfollow`) are on EVERY mount of a target's disk, of both modes (a new
  mount takes the constant, the test greps); an unencrypted disk is believed only when the mounts file shows them in force
  (`target_mount_safe`, `targetMountSafe()`) — it may be lent or edited by hand, and a link on it must never lead root's rsync
  or rm onto the server. **The one switch: `backup/lib/files.sh`.** Without it the engine (`declare -F target_files_phase`) calls such a
  target `unsupported` before any look at the disk — never mounted, never «not plugged in», a warning a run — and the office
  (`backupFilesWriter()`) shows `files_later`. The file exists = both believe it: it goes in only when it writes, prunes and
  guards. **Offered (F6):** `FORMAT_MODES` in
  backup-format.php = `kopia` (first, the default) and `files`; the job asks the list again.
  * **The writer (`backup/lib/files.sh`, sourced at the end of `common.sh`; its head comment is the long version):** `target_files_phase <id>`, called by
    `backup.sh`'s phase loop in `TGT_ORDER`, only with `TGT_OK = yes`, also without Kopia and with Docker off; the snapshots are mounted.
    In order: the writers' lock → `target_begin` → everything on the disk read and judged (`_fl_scan`, `UB_FILES_JUDGE`) → `session.json` opened →
    what was half deleted, the retention, and only then the room → the units (the place, flash, apps, VMs, shares; the smallest first) →
    `states.json` → `files_let_go` (one last sync, `target_end`, the session closed). `files_stop` (backup.sh `cleanup`) ends its
    writers and does the same. **One unit:** the source's guard → `cp -a --no-preserve=links --reflink=always` of the base into `.uso/neu` (a VM: an empty folder, never a base) → `sync -f` →
    3 s → the room it needs (`files_fits`) → one rsync over all layers (`FL_RS`, up to three passes: `files_pass`) → the guard again → what was missed put back → suspicion → commit.
  * **Nothing is patched (2.99.6; `testUsbWriteWhole`, `…VmOne`, `…CutFile`, `…RoomFirst`, `…Big`).** rsync runs with `--whole-file` and `--temp-dir` = `.uso/weg-teil`, never `--inplace`: a changed file is written
    beside the copy and renamed into it, so a file in `.uso/neu` is the base's or a finished one, never half. **A VM's state is a full copy of its own** (`full: true`, no `base`), each time; of a share, an app, the flash
    unchanged files are the base's blocks. **A copy cut off** goes on: what was finished stays; after an unclean end, or when written since the last checkpoint, it is read and compared with the source first (`files_verify`);
    the file being written begins again from its start — a single file that takes longer than the time between two stops never finishes. An unfinished copy of a VM with a `base` (an engine before) is dropped and begun anew.
    **Retention of a VM** (`keep_vm` in the judge): the newest `keep_vms` full copies; states of the engine before (no `full`) beside them by `keep`, less the days, weeks and months since — they run out.
    A state made by this very run never justifies deleting the one before it (the session isn't over) - except a VM's full copy: once it is committed (after `sync -f`) the copies beyond `keep_vms` go at once, so between runs exactly `keep_vms` lie there, while one is written one more. **Room first** (`files_need_from`): changed files as a whole without their
    holes; what doesn't fit isn't begun (`target_files_no_room`). A copy that goes on with a base isn't asked beforehand, the guard while it runs ends it. The mount has `allocsize=64k` beside the options below: what XFS takes ahead would stay in the holes of a VM disk.
  * **Never break:** no writer gets a dated path (cp and rsync write into `.uso/neu`, rm into `.uso/weg-…`; a dated folder is only ever renamed).
    `sync -f` says a lost write ONCE: never tried again, a failed one = no checkpoint, no commit, the end of the step. Never a global
    `sync`. The engine's own shell never touches the disk: questions through `files_do` (a limit), whatever writes or syncs through `files_write` (`ub_left_wait`:
    waited for while the disk moves, `UB_TGT_STILL`), long things through `files_job`; what can't be ended is remembered (`target_left`). `target_storage_there` limits its own
    reads and is called in the engine's shell, never in a child: what it left behind would be forgotten there.
  * **«May be unplugged» is said and recorded by `target_storage_close` alone.** A sync of the step may have taken the kernel's one answer about a lost write, or was ended
    before it answered (`FL_UNSURE`): `files_let_go` then sets `TGT_DISK[<id>|lost]`, and the close, whose own sync hears nothing any more, says nothing. The session stays open too.
    rsync needs `--filter=-xsr trusted.SGI_ACL_*`: with `--delete-excluded` a plain `-x` hides it on the sender only, and the ACLs are gone from the second night on (3.5.1).
  * **What the snapshot does not hold (`files_holes`, after rsync, before the commit):** a btrfs subvolume in the source, a dataset that is locked or not mounted, anything else
    mounted in a share is an empty folder in what the copy reads, and rsync copies that without a word. Asked of the mount table, `btrfs subvolume list` and `zfs list`, not of the inventory — but for a ZFS pool that sleeps and isn't the unit's: it is asked nothing (`files_zfs`), the inventory and the mount table answer for it. A dataset that should be mounted and isn't is one however small it is. A share:
    the folder is named in `missed` with `why`, its last copy is put back into every new state (so the retention can't take it). An app or a VM: no new state, `not_in_snapshot`; a share whose own dataset is
    locked too (with files before: held, `empty`). No hole: what the inventory mounted, an empty one, read-only subvolumes (other tools' snapshots), Docker's own folder (`docker.cfg`), overlay and RAM mounts, `exclude_dataset`, what an ignore rule leaves out (rsync
    itself is asked). Not seen: `canmount=noauto` that is not mounted, a pool with a filesystem the inventory doesn't know (exFAT, NTFS).
  * **What is missing tonight holds the unit** (no new state, said): two questions. `files_part` asks `lib/parts.sh` (engine 2.87: `PM_STATE`, `PART_SHARE`, `PART_ITEM`, `PART_NAME`, `PART_OK`) — its
    memory, its message, its «That's intended…»; nothing of that is kept here a second time. `files_disks_there`: every disk or pool Unraid has assigned, that is not mounted, **was once** (`FL_SEEN`) and that the share may use by its
    settings (`files_disk_may`), whether a file of it was ever seen there or not: the mover can have brought one yesterday. `value` names all of them, with commas. One that was never mounted (a new disk, not formatted yet) holds nothing up: a hint in the log. While `parts.sh` has no memory of one of the unit's shares (`files_parts` false; also one that was off for a while) the last state's `bases` speak as well:
    not mounted = held, no longer assigned and one file fewer = a suspicion (`disk`).
  * **Which disks this server ever had: `state/disks-seen.json`** `{v: 1, disks: {<name>: {ids: [filesystem UUID, or a ZFS pool's guid], since, by: mounted|status}}}` (`files_seen_look`). Written by every real run before anything can end it, by the step itself,
    and by the plugin when what is mounted has changed (`agent.sh disks_seen`, every 5 minutes, only Unraid's list in RAM is read → `backup.sh --seen`; no lock, exit 1 = ask again). Names never go again; a known id under a new name counts. `disks.ini`
    has a `uuid` for pools only (a ZFS pool's guid), none for array disks: theirs comes from udev's notes (`/run/udev/data`, nothing is woken), else from `blkid` while the disk is awake; without one the name alone counts. **Without the file** Unraid's words must do: never formatted is only «no file system»
    without a `uuid`, and a `deviceSb` that could be read and is blank (`blkid` finds nothing, the first 128 KB are zeros). `fsType` says nothing then: it is what the user chose for the disk, also before formatting. Without a `deviceSb`: an array disk counts as seen, a pool as new if no type was chosen. A disk that sleeps is not read for it: it counts as seen. Everything else counts as seen (`by: status`), also in the nights after. While a disk is neither `Mounted` nor `Unmountable…` the file isn't begun.
  * **rsync's «IO error encountered, skipping file deletion»:** a folder that can't be listed stops ALL deleting. For a share a second pass with `--ignore-errors` deletes; what it did not see is known by
    name and put back from the state before (`missed`). Still not deleted: no state (`not_deleted`). In the folder that can't be listed itself everything stays as in the base, also what a new ignore rule names.
  * **After an unclean end nothing written is believed.** Not only the states of that run (`doubt`), also its unfinished copy: its run stands in `session.json`'s `unclean`, and `files_continue` marks every file
    written into it since it was begun (`copy_from`), not since the last checkpoint — a checkpoint says «clean» only about what a working disk was asked. The base in doubt as well: dropped, begun anew.
  * **A unit that doesn't fit never stops the ones behind it** (`files_no_room`): its unfinished copy goes (a first one only when there are other units), the room is asked again, the next unit follows. `target_files_no_room`
    names it, what it needs (an upper bound: the changed files in full) and what is free. `state/target-<id>/noroom.json` `{<unit>: {need, free, at}}`: tried again when it needs less, with a tenth more room, or after a week
    (`UB_FILES_RETRY`) — not filled to the limit every night. Only a disk that is short without it ends the step (`TGT_OK = full`, `target_full`).
  * **Four lines on the disk**, after the retention: a copy stops below `UB_FILES_ROOM` (2 GB); a sixteenth above that the disk is **full**: nothing new is begun (`files_full`; `target_full` names the units without a new state, `missed`); below twice `UB_FILES_ROOM` it is **tight** (2.99.12): a unit is begun only when what it needs and the clone of its newest state are known to fit (`files_tight_fits`, asked before the clone); what doesn't fit is named in one warning for the disk (`files_tight_say`: `target_files_tight`), never an error for each unit (`target_files_no_room` stays for a unit too big for a disk that isn't tight); below 5 % of its size, at most 50 GB, it is **low** (`files_low`):
    `target_files_low`, a warning said once for each disk — again only after it had a tenth more than the line —, the copies go on and the target's result stays `ok`. `[general] min_free_gb` is the backup place's and says nothing about this disk. A Kopia disk keeps its one line (`target_free_low`).
    rsync's «No space left» can be lost on a full disk (3.5.2 then only says «Broken pipe»): an rsync that broke off with less than `UB_FILES_ROOM` or 16 MB free did not fit. No room for the copy's record: the same; «no space» from a `sync` is a lost write (`target_files_sync`).
  * **«That's intended…»:** `backup.sh --part-accept=<key>` (`--part-undo=<key>` takes it back), the same option as for `parts.sh`'s keys; one line of JSON, `{ok: true, key, name}` or `{ok: false, why}` (`key`, `busy`, `no_settings`, `not_missing`, `write`).
    `empty:<share or share/folder>`: emptied or deleted on purpose. Only for what the last run that reached it held as `empty` or `gone` (the path is `last.value` in `states.json`) and that still has nothing in it. `gone`: nowhere any more, and nobody said so — the share when nothing of it is left on any pool or disk (one yes for its own copy and for all that lay in it), else the app's or VM's folder. An app goes on without it, a share that is nowhere gets no state (`left_out`); out of the setup, nobody asks. Of `empty` the empty state is then made; of a share it carries `confirmed` with its own `seq`, so the older states age as ever. Over once
    something is in the folder again (`files_meant_look`, every real run; a sleeping disk isn't woken: then with the first state that has files of it, `files_meant_over`). `base:<disk or pool>`: assigned and not mounted, and nobody waits for it (also one by one out of `disk_missing`'s list). Over once it is mounted again, whoever sees it (`files_seen_look`).
    Its click is the yes too for what lay there alone, by `parts.sh`'s notes (`files_base_only`: shares, folders of apps and VMs), also when Unraid no longer knows the pool; taken back or over, these go with it.
    Kept in `state/meant-empty.json` `{v: 1, accepted: {<key>: time, or {at, with: <the base: key it came with>}}}`. One handler in `backup.sh` for every key; `base:` asks `parts.sh` and this file at once (`parts_base_accept`), a disk that can't be read is refused for both. **Two files on purpose** (why: `files.sh` above `UB_FILES_MEANT`).
    The page offers only keys of `parts-held.json` and `unheld.json` so far (`backupPartAccept`): `empty:` and a `base:` only this step waits for come with its pages.
  * **What `lib/parts.sh` says counts here as for Kopia:** a share, app or VM it holds gets no state (`files_part`), with its notes or without them; an app doesn't wait for the rest of the backup place's share. Nobody's loss, so no hole either: a dataset or subvolume the user accepted
    (`files_away`: `ds:`, `sub:`), a VM set to off (`files_sub_off`, `PARTS_OUT`), copies made with `zfs send`, one at whose mount point the original is mounted (`PARTS_LEFT`), the storeroom, a child whose place is in no snapshot (`child_in_gap`).
    An app's or VM's own folder that the user left out, with nothing at its place (`files_out`), is left out of its state. **Are all of them out, there is no state** (only the package would be in it, and the good ones would age behind it): `last.result` `left_out`, `value` the folder, neither copied nor failed. Something in the folder again: copied.
    One whose section names no folder at all (an exporter; a VM without a disk in a share) is whole with its package alone (2.97): copied as that, as in Kopia; `no_parts` only without a package too (or when no named folder can be used).
  * **A full disk must still delete:** XFS without a free block refuses the rename a delete begins with (measured: at 120 KB free). `<mount>/.uso-reserve`
    (16 MB) is made by every run with room; `files_rename` removes it when a rename says «No space left» and tries once more. `files_free` takes its 16 MB off while it
    isn't there: the room is the same number with it and without it. Ours is only a plain file of exactly that size (empty or without its blocks: made again); a link, a folder
    or another file of that name is never touched or followed — that disk has no reserve, the log says so.
  * **Two writers never in one `.uso/neu`:** `state/target-<id>/writer`, flock on fd 7, INHERITED by everything the step starts — held as long as one of
    them lives, also after the engine was killed. The next run ends those processes first; one that can't be ended: `target_files_held`, why `writer`. The disk itself is
    never detached (below).
  * **A state's record** `<unit>/.uso/<YYYY-MM-DD_HHMM>.json` (one line): `{v: 1, state, seq, unit: {kind: share|app|vm|flash, name, place: bool}, run, started, copy_from,
    finished, source_time, engine, base: state|null, files, bytes, parts: [rel], empty: [rel], bases: [disk or pool], missed: [{path, from: state|null, dir?: true, escaped?: true, why?: subvolume|dataset|mount}],
    hidden: [rel], clamped: null | {rules: sha256 of the unit's rules, files: [{path, size, mtime, ctime}]}, vanished: n, live: [rel], suspect: null | {why: [files|bytes|vm_disk|disk], against, files: [before, now], bytes: [before, now], disks: [rel]}, confirmed: seq|null, server_id, complete: true}`, a VM's (2.99.6) also `full: true, room: bytes` (what it takes on the disk), a share's `big: [{path, size, n}]` when there are some.
    `suspect`: `files` = fewer than half and at least 1000 gone; `bytes` = less than half and at least 100 MB gone (`UB_FILES_LOST`).
    Times are epoch seconds; `source_time` is when the snapshots were made. `parts` = an app's or a VM's folders and its package, as `<share>/<path>`; `empty` = those
    that are empty in the source. `missed`: not readable that night — `from` names the state its content really comes from, null = it isn't there.
    `hidden` (newer records; missing = none): folders of a later disk or pool that lie under the name of a file (or link) on an earlier one — the file is in the
    state, as /mnt/user and the overlay show it, the folder is not (rsync alone would keep the folder and drop the file without a word).
    `clamped` (newer records): files with a time XFS can't hold (1901-12-13 .. 2486-07-02), found the night after their first copy (sent for their time alone, the
    disk holding the nearest time; at most `UB_FILES_CLAMP_MAX` 1000 and 200 000 bytes of names); the next fresh clone with the same rules takes each as it is
    (rsync `H` + `P`) while the source has one name, the same size, mtime and ctime (to the ns) — never in a copy that goes on, is compared or is in doubt.
    `escaped`: bytes that are no text stand as `\#ooo`. **A dated folder counts only with a valid record** (`good` in `UB_FILES_JUDGE`, the one definition: the reader asks
    the same) whose `server_id` is ours or in the marker's `heir_of`; else it is `unclear`: never a base, never offered, never deleted.
    **Order is `seq`, never the name** (a night with a wrong clock). `.uso/neu.json`: `{v, name (2.99.2), phase: clone|copy, base, run, seq, started, copy_from, checkpoint, clean, tries, server_id}`.
    **Two names, one folder** (2.99.2, `files_items`, `testUsbWriteTwoNames`): of two apps or VMs whose names come out the same («Win 11», «Win_11») each keeps the folder whose states carry its name; only one without states
    gets the next free name (the hashed one). Kopia's sources and the packages go by the order of the names alone (`kopia_items`, `pkg_apps`): a unit's folder and its package's folder can differ — who looks for a unit on the disk goes by its `name`.
  * **On the server, `state/target-<id>/`** (0600, written beside and renamed): `states.json` = what is on the disk, for the pages while it lies in a drawer: `{v: 1, id, fs_uuid, folder, server_id,
    run, time, size, free, keep, keep_vms, odd: n, others: [folders of other servers on it], units: [{dir, kind, name, place, current: bool (still backed up), former: null | the name its states carry when ALL of them carry another one than the app or VM backed up into this folder now, and none of them one that is itself backed up (2.99.2), newest, confirmed,
    missed: [the newest state's, as above], hidden: [the newest state's], parts: [the newest state's] (2.97), unclear: [names], unfinished: null | {since, tries} (a unit's first copy is listed from its beginning on, the file written anew then: 2.99.2), last: null | {run, result: ok|held|failed|left_out, code, value, free? (only with `no_room`: `value` = what it needs, "" = not to be told)} — of the last run that REACHED the unit (`last.run`, not the file's `run`: that one may have ended before its turn, left its pool asleep or only deleted something); null for a unit no longer backed up,
    big: [{path, size, n}] (2.99.6, a share's: files from `UB_FILES_BIG` 1 GiB on that changed in the newest n states in a row; the page names them from `BACKUP_BIG_FROM` 3 on, nothing is ever left out for it),
    states: [newest first: {state, seq, run, finished, source_time, files, bytes, full: bool, room: bytes|null, missed: n, hidden: n, vanished, live, suspect, open, frozen, doubt}]}]}`.
    `session.json {v, fs_uuid, run, open, unclean: [runs], trusted: [runs], disks: {<disk_id>: {run, open, unclean, trusted, tokens, opens, seen}}}`: still open at the next begin = that run's states and its unfinished copies are in doubt, what they wrote is compared by content.
    **The end of a run, noted beside its states** (`<folder>/.uso-ended.json {v: 1, runs: [{run, server_id}]}`, 2.99.6 round 5, `files_ended_note`): a session
    whose last sync went through notes its run there - whatever else on the disk is still in doubt, and whichever server reads it next; runs with no state left
    go out of it. It **never stands in for comparing**: a disk opened without notes of its newest states (another server's, or after a take-over) has them
    compared as always, and the states before them kept for that run (`UB_FILES_JUDGE` `$safe`). It only says what they are: runs in doubt only for want of notes whose end is
    noted (by the server every state of that run names) go into `trusted` (a run this server's own notes hold in doubt stays so) - compared, but never called «in doubt» (`states.json` `doubt`, `rsfDoubt()`). Up to
    round 4 the marker's `closed` said it for the whole disk and was taken off by every session that wrote - after a take-over the next server saw the
    end of the one before only while nothing else was in doubt. `closed` is only taken off now (with the new token); a marker that can't be renewed no
    longer refuses a run or a delete. A note that can't be read (round 6) refuses nothing either: taken as none, one log line, written anew at the next
    clean end (with only that run: older runs in doubt for want of notes are called «in doubt» again - the display only).
    Kept **per disk** (`files_session_read`): the marker of a files disk carries `disk_id` (16 hex; made by `targetMarkerWrite()` when the office formats it,
    kept when it writes the marker again for the same target, else by the first run of this engine) and `token` (16 hex, new each time a run opens the disk: noted in
    `tokens` first, then written into the marker, then `tokens` = only the new one). A marker whose token is not in its disk's `tokens` is a block-by-block copy of
    that disk, or the server's notes were set back (the data folder restored, rolled back): it gets an id of its own, its newest states are in doubt, the other disk's entry is not touched
    (warning `target_files_twin {id, name, disk, was, why}`). `opens` (marker and notes, both optional) counts the openings and tells the two apart: the marker's lower = `why` `copy`, higher = `set_back`, equal or missing = `unknown` (the text then names both). An engine before it leaves the marker's count and drops the notes': the next one counts on from whichever has it.
    A disk the notes don't know gets its entry in `disks` (and the warning is said) only once its marker could be written: on a full one no new id is noted night after night.
    A disk without `disk_id` while another disk of the target has one: in doubt the same way. The top level is the last disk's (an older engine reads only that).
    `told.json` (when a loss was last said; again after a week; `low`: `{<disk id>: since}`, below). `states.json` also has `oldest: {unit, time}`: of the units still backed up, the one
    whose newest state is oldest, `time` its `source_time` (0 = no state there yet). Not among them, and no reason against «whole»: the units in `left` (2.97) — left out altogether, with or without
    a state there; carried into a run that gives a unit no word of its own only while settings.ini and meant-empty.json are older than that run's `started` (2.98), a share's only while nothing of it is anywhere (2.99); a share that was empty at its setup (no `id` in settings.ini) and still is counts as one; a flash that isn't on ZFS is no unit (its archive lies in the place). **A files target's «last copy»**: `disk.json` `last_copy` moves only
    when every unit got its state (not when one unit was copied and others were held or failed), and carries `oldest_copy`, `oldest_unit` (the same as `oldest`);
    `result.json` carries `whole: bool`, `oldest_copy`, `oldest_unit` for a files target. **The page should read `disk.json` `oldest_copy` / `oldest_unit` beside
    `last_copy`** (and `rstLastCopy()` should take a files target's `finished` only with `whole`).
    **`confirm.json` is the OFFICE's, the engine only reads it:** `{v: 1, units: {"Shares/Fotos": <seq>}}` — «that loss is right», for every loss up to that state's `seq`. Until then
    the states before it are `frozen`: no retention takes them — nor the first and the last state with an open loss (`UB_FILES_JUDGE`): only they say that something is frozen.
  * **`backup.sh --target-forget=<id> --unit=<Shares/x|Apps/x|VMs/x|Flash> [--states=<n>] [--folder=<another server's folder>]`** deletes a unit's states on the user's word (with `--folder`
    alone: all of that folder, its `.uso-ended.json` with it; one `--unit` of it keeps the folder and its note, round 6); only what is no longer backed up, or a renamed app's or VM's earlier states (`former`); with `--states` only when there are exactly that many (2.99.2). Behind the engine's lock, no run of its own. It can take long — start it through `atd`, poll
    `state/target-<id>/forget.json`: `{v: 1, id, unit, folder, state: running|done|failed, why, states, left, free_before, free_after, started, finished}` (from the click until the engine begins, at most 90 s: the agent's own, with `asked: true`); the same with `ok` as one line
    of JSON on stdout. `why`: `busy`, `target`, `no_settings`, `unit`, `folder`, `still_backed_up`, `unknown`, `states` (another number than `--states`; `states.json` is written anew), `left` (dated folders without a valid record stay), `yanked`, `disk_error`, `array_stopping`, `stopped`.
  * **Codes whose words are still to be written (F6; until then the engine's English shows):** errors `target_files_held {id, name, unit, why, value}` — why `not_mounted`, `disks_unknown`,
    `disk_missing`, `empty`, `gone`, `no_parts`, `part_missing`, `source_changed`, `rule`, `odd`, `other_name`, `stage`, `writer` (`part_missing` from `parts.sh` stands only in `states.json`: the run has said it); `target_files_incomplete {…the same}` — why `stopped`, `changed`,
    `sync`, `stuck`, `unreadable`, `unreadable_many`, `hidden_many`, `hidden`, `not_in_snapshot`, `not_deleted`, `vanished`, `room`, `rsync`, `disk`, `compare`, `clone`, `drop`, `folder`, `record`, `mark`, `links`, `putback`, `name`, `commit`
    (in `states.json`'s `last.code` also `yanked`, said once for the disk by `target_yanked`, and `no_room`);
    `target_files_no_room {id, name, unit, need, free, room, gone, frozen, ask}` (bytes; `gone`, `frozen`: units that could go; `ask=yes`, 2.99.12: taken over and its retention not said yet, so nothing is deleted there — the first way out); `target_files_sync {id, name}`. Warnings `target_files_missed {id, name, unit, state, n, path}`, `target_files_hidden {id, name, unit, state, n, path}` (folders behind a file, `hidden` above), `target_files_suspect {id, name, unit, state, was, files_before, files,
    bytes_before, bytes, frozen}`, `target_files_undeleted {id, name, unit}` (something old can't be deleted), `target_full` with `mode=files` and `gone`, `frozen` (what could go), `ask`,
    `target_files_tight {id, name, free, missed, room, gone, frozen, ask}` (nearly full: what no longer fitted in this run, 2.99.12),
    `target_files_low {id, name, free, size, full, gone, frozen, ask}` (said once; `full`: below that nothing new is begun).
  * **A disk refused by its marker after the mount** (both modes, `target_storage_open`, 2.99.6): `target_other_server {id, name}`
    (a warning: a new USB stick here, or another server took it over), errors `target_wrong_disk {id, name}` (another target's
    marker, another mode or folder, or this server's folder is no folder there), `target_no_marker {id, name}`, `target_disk_silent
    {id, name}` (the marker could not be read in `UB_TGT_MOUNT_TIMEOUT`). Each `skipped` with that `why` in result.json, the disk
    unmounted and may be unplugged; nothing was written, so `files_let_go` syncs nothing (`TGT_DISK[id|refused]`: a dying disk is
    not waited for). What the reading said goes to `marker.json` (see Mr. Restori above), never from a step that did not read it.
  * **A slow, stalled, cloned or still used disk** (both modes; engine `ub_left_wait`, `target_unmount`, `target_released`, `target_twins`; office
    `targetRunMoving()`, `targetUnmount()`, `targetReleased()`, `targetTwins()`; `testUsbFilesStalled`, `testUsbFilesOffice`):
    * **«Moves»** = another value in the COMPLETED counters of the partition's and its disk's `/sys/class/block/<x>/stat`: requests and sectors read, written,
      discarded, and flushes (those only at the disk). Looked at once a second, never a read of the disk. Not counted: `in_flight`, `io_ticks`,
      `time_in_queue`. A healthy slow disk completes something every second and is waited for. Behind a stalled bridge requests stay in flight, the times may
      grow, and nothing is completed. Given up after `UB_TGT_STILL`/`TARGET_STILL` = 300 s without a move (longer than the kernel's own five tries
      of 30 s and a reset of the bridge), after `UB_TGT_WRITE_MAX`/`TARGET_WRITE_MAX` = 3600 s in all, or at the array stop. Mounts and reads keep 60 s.
    * **«May be unplugged»** (`safe_to_unplug`, the log's words) only when ALL is proven: the sync ended without an error, the unmount ended, nothing this run left
      behind is alive (`target_left_any`), mounted nowhere, only one disk with that UUID, and `/sys/fs/xfs/<partition>` is gone (there as long as the
      filesystem lives: detached, in another namespace, with one file open). Anything else, also «can't be asked», also a disk that is away: false.
    * **A sync that reports an error** makes the copy `failed`, also where `target_result_write` had it as good.
    * **Never `umount -l` on an unencrypted disk** (engine and `agent.sh`): a writer a killed run left would go on in the detached mount beside the next run's. Busy when the
      step opens = nothing goes there, said; busy at the end = it stays mounted, said. The office's own short mounts (Consultant, formatting) still detach: they have no writer.
    * **Two disks with one UUID** (a clone: same marker, id and folder): state `twins`, `warn_code target_twins` / `Problem('target_twins', {disks})`, neither is
      touched; `lsblk` silent = not mounted either. Plugged in while the step runs: the mounted partition is still in sysfs, so it is not «unplugged» —
      `target_storage_there` fails, the disk is synced and unmounted.
  * `target_begin <id>` → 0: the target is held (fd 8), the disk mounted read/write at `target_mount_point <id>` with its options, the marker
    checked; `${TGT[$id|folder]}` is the server's folder there and a real one (made anew when it is missing; a file or a link: refused). 1: nothing may be written, `TGT_OK` says why (said). **The room is not
    looked at** — the writer prunes first, then looks (`files_full`). `target_end <id>` syncs, unmounts, writes
    `disk.json`, lets go; `targets_finish` calls it on a stop. **It knows only Kopia's processes:** the writer ends its own (rsync, cp, rm) before `target_end`, also
    in the run's `cleanup` — a disk is never detached under a writer. After `target_end` `TGT_RESULT` may have become `failed` (the last sync).
  * `target_storage_there <id>` → 0: still the same partition, mounted only there, options in force, the marker unchanged, the folder a real one. Silent (but for a disk that does
    not answer), leaves `TGT_OK` alone: before every clone, copy, rename and delete. It READS the disk, with a limit of `UB_TGT_MOUNT_TIMEOUT` for each read: while a copy
    runs use `target_gone_begin` / `target_gone_look <id>` (links and the mounts file only).
  * The units: `PLAN_KOPIA` (shares), `PLAN_TGT_PLACE` (the place when it is not among them), `kopia_items` (`kind|name|folder` of the apps and VMs of
    their own), `share_kopia_hostpath <share>` (where its snapshot is mounted), `SHARE_MOUNTED[share]`; left out: `NEW_RULES[share]` and
    `KEPT_RULES[share]` beside `kopia_want_ignores` — Kopia's rule syntax, its translation is the writer's. Reported: `TGT_DONE_L[id] += "<name>|<1|0>|<seconds>|<end>\n"`,
    `ST_TGT_ID`/`ST_TGT_CUR`/`ST_TGT_CUR_T` for «now», `TGT_DISK[id|last_ok]` after a good unit.
  * `ub_left_run <seconds> <output file> <command…>` → its exit code, 124 ended by the limit, 125 left behind (`UB_LEFT_PID`): for everything that touches the disk's kernel side
    (mount, umount, sync, `stat -f`). `timeout` waits for ever for a process SIGKILL can't end. Output is added to the file; the
    child gets neither stdin nor the locks (fd 8, 9). What is left behind on a target's disk is handed to `target_left <rc>` (right after the call): while it lives nothing is
    «may be unplugged» and no further sync is sent. For a sync or anything that only writes out: `ub_left_wait <partition> <output file> <command…>`. Not for a long copy: it looks ten times a second and knows no stop by hand.
    The agent: `run()`/`runAll()` do the same by themselves (exit 124, `runWasLeft()`); PHP's own reads of a mounted disk (`scandir`, `file_get_contents`) go through
    `targetApart($mount, fn, $lost)` (`runApart()`: a forked child with a limit; its lock handles in `$GLOBALS['runApartClose']`).
  * **For reading (F3 needs nothing from here; F4, `agent/desks/restore-files.php`):** `targetBusyShare()` → `targetMountForRead()` →
    `targetMountSafe($mount, true)` → `targetMarkerRead()` (`mode`, `folder` already one safe name; null = no marker) → `targetMarkerWhose()`;
    given back with `targetBusyShareFree()`. `targetLookContent($mount)` → `{seen, bare, marker, last_write, repo_files, copies}`: folders listed (at most 4096 entries each, 20000 in all), no link followed;
    `seen: false` = nothing is known of the disk. `rstOpen()`
    and `targetAdopt()` refuse mode files today (they are Kopia's) — the files provider is its own door, `nosymfollow` is no substitute for
    checking each path (a link is still a link to `readlink` and `lstat`).
  * **The setup (F6, `agent/desks/backup-target-files.php`, `testUsbFilesDesk`):** a target's row of the desk's state has `files` =
    `{keep, size, free, time, units: [{dir, current, former, former_on (2.99.2: that name is backed up, too, by settings.ini as it is now - nothing to delete), states, newest, missed, live, last, suspect}], held, forget}` — from what the engine
    noted under `data/backup/state/target-<id>/`, the disk itself is never touched for it. Actions: `target_keep {id, days, weeks, months}`
    (the section's `keep`, nothing else of it), `target_confirm {id, unit, from, seq}` («That's right»: one question for all open
    losses of the unit — `suspect` = the oldest one's and the newest one's number, the last state before the oldest one against the newest state; either number another
    than shown: `target_stale`; while the unit's states are being deleted: `target_forget_running`), `target_forget {id, unit, states}` + `target_forget_job` («Delete states…»: only a unit nobody backs
    up any more, or a renamed one's earlier states (`former`); its entry in `confirm.json` goes first, the number of states is handed to the engine; the engine's own `--target-forget` under the run's lock with the mode `target_forget`, which is no «running backup» anywhere).
  * **The level (F6, `testUsbFilesLevel`):** for a files disk `backupTargetHolds()` counts the complete states of the noted list, never a
    run's word. A state with an unconfirmed loss or one copied while in use counts, with the mark `target_suspect` / `target_live` in
    `why` — not when an undoubted copy lies at the same level. The stamp of `backupTruth()` includes `target-*/states.json` and `confirm.json`.
  * **The words (F6, `testUsbFilesWords`):** codes `target_files_held`, `_suspect`, `_missed`, `_incomplete`, `_sync`; `target_full`,
    `target_yanked` and the others carry `mode=files` and have a variant without Kopia (`*_files`). The sentences stand once, in
    `tests/usb-files-words.json`, and both sides are held against it. The page counts Kopia's copies with `kopiaCopies()`, all with `copyTargets()`.
* **Bash under pipefail:** a reader that stops early (`grep -q`, `break`) never reads a line-writing helper through a pipe or
  `< <( )` (SIGPIPE) — use `$( )` (`testBackupEpipe`); a `while … | jq … || fallback` loop never ends on `[[ … ]] && cmd`
  (use `if`).


### Server facts in full

* **Which disk a file is on:** `getfattr -n system.LOCATION` (`…LOCATIONS`: all) on a /mnt/user path — no look at other disks.
  `shareSplitLevel` in `/boot/config/shares/<share>.cfg` (top level only: files follow an existing, even empty folder —
  Jack Streamer keeps them as signposts).
* **ZFS:** a pool's top folder sees only its own dataset — fullness via `zfs list -Hp -o used,avail <pool>`. Every share and
  each VM folder in `domains` is a dataset: `rename()` can't move them, use `zfs rename`. `written` = since the latest snapshot.
  **Snapshot automounts:** every look into `<mountpoint>/.zfs/snapshot/<name>/…` (an `access()`, a `file_exists()`) mounts
  that snapshot; ZFS unmounts it again ~300 s later (`zfs_expire_snapshot`) through a taskq. OpenZFS 2.4.4 (Unraid 7.4.0
  and its rc.2) keeps every automounted snapshot in two kernel trees, by full name and by objset; its entry goes only when
  the snapshot's superblock dies. **The panic** (`VERIFY(avl_find(...) == NULL)` in `avl_add` ← `zfsctl_snapshot_mount`,
  Tower 2026-10-30/31 and 2026-11-14 on 7.4.0 final; the process stays in D until a reboot): a snapshot's full name changed
  (`zfs rename` of it or of its dataset) while the tree still held it under the old one (automounted, or its superblock kept
  alive by another mount — a container's copy of the mount, a hand mount, a file open in it), then a look under the new
  name: the automount adds the objset a second time (proven from the source and the 7.4.0 module, +0x88f = that add; no
  timing needed). A mount by hand (`mount -t zfs -o ro <ds>@<snap> <dir>`) never enters those trees. Fixed upstream only
  on master (`e8e3076927`, «rewrite snapshot automount facility», 2026-08: no trees, no helpers), in no 2.4.x.
  **Rule: the office never reads a snapshot through `.zfs`** — `agent/desks/restore-mounts.php` (`rsSnapReal()`) mounts it
  read-only under `/mnt/addons/UnraidSecretaryOffice/snapread/p<pid>-<hash>` for the look, the step or the plan and
  unmounts it again; swept after a killed job (agent start, job start, his tick), released by agent.sh at the array stop
  (`snapread_release`), never on a sleeping pool; the drill reads only the run's snapshot, found by name. **Before every
  `zfs rename`** of the office (Ms. Snapshotini's rename, Mr. Restori's aside/put-back/swap via `rsZfsRename()`, Ms.
  Dustdevil's storeroom and put-back) `zfsRenameFree()` (agent/lib/mounts.php, the same unmount as «Free and delete…»)
  takes every mount of the snapshots it renames down — automounts on the host and in every namespace, the office's own
  mounts; anything still mounted refuses the rename, naming the container or the path (`rename_held_container`,
  `rename_held`); the scenario base does the same in bash before its renames. A snapshot never
  changes, so «does it hold» answers stay remembered (holds.json); never a scan over all snapshots in a tick. The
  scenario harness refuses a run on a panicked server (`base.sh`: a process at `spl_panic`).
  **Automounts and mount namespaces** (test4, 7.3.4, OpenZFS
  2.4.4, 2026-11-03): ZFS mounts a snapshot at `<dataset's mountpoint>/.zfs/snapshot/<name>` in the host's namespace, also
  when the look came from inside a container (the container then sees an empty folder) — and `zfs destroy` can't unmount
  that one itself («dataset is busy»; a plain `umount` on the host can). A mount namespace made while an automount exists
  (a container started then — Docker's binds are recursive —, `unshare --mount`, the test suite's own guard) keeps a copy
  of it after the host's expired: visible only in that namespace, the snapshot busy until it is unmounted there or the
  namespace ends (nostromo 2026-10-31: an S3 container). Ms. Snapshotini's «Free and delete…» does the first two.
* **Share storage (cfg):** `shareUseCache` no = array, only = pool `shareCachePool`, yes/prefer = primary `shareCachePool` +
  secondary `shareCachePool2` (empty = array; mover primary→secondary for yes, back for prefer); `shareFloor` in KB.
  `/var/local/emhttp/shares.ini` lists every share (`exclusive`), `disks.ini` has `fsFree` (KB) without touching a disk,
  `sec.ini`/`sec_nfs.ini` the exports and security as applied.
* **Exclusive shares** (`shareUserExclusive`, changeable only with the array stopped): `/mnt/user/<share>` is a **symlink**
  `../<pool>/<share>` (primary a pool, no secondary, top folder on that one volume only; decided at array start). Code that
  refuses links must allow exactly this one, via `officeUnraidPath()`. /mnt/user costs ~50× the pool path per look.
* **shfs:** a flock through /mnt/user lies on the backing file (inode `(st_dev << 48) | st_ino`) — `flockHeld()` looks for both.
  `rename()` through /mnt/user renames on every part (no copy); new folders land on the primary; a dataset of its own is renamed
  with `zfs rename`, never through shfs.
* **Disk tunables** are read-only for the office (`md_write_method`, `zfs_arc_max`).
* **Web stack:** php-fpm as root; nginx `auth_request` guards everything incl. `/plugins/…`; `local_prepend.php` chdirs to
  `/usr/local/emhttp` and ends every POST without the right `csrf_token` (field or `X-CSRF-Token`, from var.ini) with an empty
  200; nginx doesn't gzip `.php`.
* **emhttp waits for event scripts** (`started`, `stopping`): a slow one holds up array start/stop. **Plugin manager:** `.plg`
  versions via `strcmp`, `min`/`max` via `version_compare`; a failing `Run` script aborts the install; every plugin is
  reinstalled at each boot (before the array); registered only after its install script (its cron file isn't picked up during a
  fresh install); icons from `<plugin>/images/`.
* **Header button pages** (`Menu="Buttons:…"`): body evaluated in `<head>` of every Unraid page — a line or two of
  `<style>`/`<script>` only. FA 4.7 has no bell: the office paints its bell as a CSS mask (fallback `building-o`); a Tasks
  page's sidebar glyph stays `f0f7` — never a bell (that's Unraid's notifications).
* **Cron:** `update_cron` builds root's crontab in RAM from `dynamix/*.cron` + installed plugins' `*.cron` (`crontab -e` edits
  vanish at reboot; no shebang — run via `bash`). dcron also reads `/var/spool/cron/crontabs/root`; plugins writing it with
  `crontab -l | … | crontab -` can duplicate the system crontab (jobs twice — `job.sh` skips a second start in the same minute).
  atd queue `/var/spool/atjobs`; notification agents in `/boot/config/plugins/dynamix/notifications/agents/`.
* **atd and the clock change:** in the autumn's repeated hour `at now` lands an hour ahead — the office runs `at` with `TZ=UTC`
  (`HOST_AT_ENV`, agent/lib/house.php; agent.sh alike), and each job's script puts the host's zone back (`unset TZ`).
* **VMs:** XML, NVRAM, TPM live in `libvirt.img` (`/etc/libvirt`); live state in `/var/run/libvirt/qemu/<vm>.xml`. Array stop:
  paused resumed, `virsh shutdown`, wait `TIMEOUT` (60 s), then `virsh destroy`.
* **Saving share settings resets a share's root to `0777 nobody:users`** unless its group is `users` (Nextcloud refuses `occ`;
  fix: `33:100`, `0750`).
* **7.3.2:** a container without icon makes the Dashboard/Docker page request a missing `question.png` endlessly (/var/log full
  in minutes) — keep the Dashboard open only briefly in tests, watch `df /var/log`.
* **Small ones:** scripts edited over SMB may be «Text file busy» — start them via `bash <script>`. `btrfs filesystem show`
  without args reads every device raw — use `--mounted`; a btrfs snapshot of a busy disk can take minutes (bash traps run after
  the current command). User Scripts' last run is known only since reboot (`/tmp/user.scripts/tmpScripts/<name>/`). Media pools:
  never search deeper than 3 levels, prune `*.sparsebundle`, never the array. Emby: a sleeping device can stay in `/Sessions`
  for hours — `LastActivityDate` tells. Grafana: provisioning via `GF_PATHS_PROVISIONING`, the admin password counts only at
  first start.
* **Docker:** digest-pinned images aren't in `docker image ls` (use `docker inspect`); `docker system df` takes seconds — not in
  a refresh; `docker top -eo` needs `pid`; log rotation applies only to new containers. Postgres' first start inits on the
  socket only — wait for TCP; a bind mount resolves at start (stop, swap, start).
  The house's 20 s of `docker ps` serve only the Docker that answered: dockerd's pid in `/var/run/dockerd.pid` and whether
  the socket is there (`houseDockerGeneration()`) — a stop or a start is seen at the next look.
  A saved look said silent and Docker answers again (`houseDockerBackLook()`): the ticks of Ms. Dustdevil, Mr. Restori (his
  whole look) and Jack Streamer (only his Docker part: his whole look can touch a sleeping pool) look again.
* **Kopia:** a full maintenance over S3 can run many hours and never resumes — **never `maintenance run --full --safety=none`
  while anything can write, never drop deleted contents by hand.** Sources are named by the **container path** (a new Container
  Path = new sources; a new repository = full upload). Upload progress = `rchar` of its process (a VM by apparent size).
  imagegenius: htpasswd only at first start; restart after a CLI connect. Object Lock only at `repository create`;
  `--extend-object-locks` needs the period > full interval + 1 day; probe: 200 on / 404 none / 501 unsupported / 403 bad keys.
* **Container pictures:** Unraid's downloader needs `file://` for local paths, sends no User-Agent, never looks again once a
  path is in `docker.json`. Compose Manager `labels_view_mode=advanced` = hands off. CA's `templates_new.json` (~30 MB,
  PHP-serialized): grep, never unserialize.
* `/mnt/addons` is Unassigned Devices' 1 MB tmpfs; without UD the office makes a plain folder; metrics there stay a few KB.
* **Data flow:** `ss -tin`, a container's `/proc/<pid>/net/dev`, `smbstatus -b --json`; no conntrack bytes, no file-access
  logging. Written into a ZFS share is told apart only per dataset; a share of one dataset gets a guess, marked as such
  (`watchmanFlowGuess()`: binds from `docker inspect` Mounts — never Env —, `virsh dumpxml`, Compose Manager's files on the
  flash; running + writing first, three named). XFS and btrfs disks: the filesystems' own counters in RAM
  (`watchmanFlowFs()`: `/sys/fs/xfs/<dev>/stats/stats` `dir` removes and `xpc` bytes; btrfs from `/proc/diskstats` of its
  devices — Unraid's `mdNp1` lines count nothing, so an array disk by its own device; statfs gives btrfs 0 inodes, so no
  deleted-file count there); ZFS files deleted from `/proc/spl/kstat/zfs/<pool>/objset-0x<objsetid>` `nunlinks`. Nothing
  under /mnt is opened for them, a sleeping disk's counters are carried. **Logins:** `webgui: (Un)successful login user <name> from <ip>` (`<name>` may be a typed password; 3 failures lock
  15 min); sshd as `sshd-session`. `/root/.ssh` → `/boot/config/ssh/root`.
* **Add Container form** (`?xmlTemplate=<type>:<file>`): Apply writes `my-<Name>.xml` and **removes an existing container of
  that name**; unknown path modes become rw (`ro,rslave` → rw!); `TemplateURL` updates are off in 7.3.2.
* **Unraid's mover (7.3.3):** «Disabled» = `shareMoverSchedule=""`, no `dynamix/mover.cron` (emhttpd removes it at each array
  start); the form sends only `shareMoverSchedule`, `shareMoverLogging`, `changeMover=Apply` (via emcmd). It moves everything
  (no list), `/var/run/mover.pid`. Mover Tuning has its own cron, but ⟦Move now⟧/Main's Move/⟦Apply⟧ run Unraid's; a share
  override counts only with `moverOverride="yes"`.

### Several chats at once (workers and coordinator)

One chat is the **coordinator**, the others **workers** — one per task (not per desk), at most two or three, closed when done.
* **Workers:** a git worktree of their own on a local disk, branch `task/<short-name>` (never the server share's copy); they
  commit and push their branch, run the checks they can, report what they did and what is untested — **never merge into
  `main`, run `dev-sync.sh`, release, start backup runs or apply settings** on nostromo. Fresh workers after a few rounds.
* **The coordinator** owns `main`, the working copy and the server: reviews, merges, full checklist, `dev-sync.sh`, releases —
  only it deploys, and **after every deploy clicks the real flows on nostromo itself** (first setup, «von vorn», every tab to
  the bottom also at ~1280×720, cancel/back, dialogs on dialogs) before telling the owner it is done.
* **Shared files** (`core.js`, `office.css`, `src/`, `agent/lib/`, `backup/`, CLAUDE.md): one chat at a time, as the
  coordinator says; a desk's own folder belongs to the task working on it.
* **Test servers** Tower, USOPartner, USOTest3VM, USOTest4 are throw-away (anything allowed); only nostromo is real. USOPartner stays on
  the last release (the canary) — only `tools/release.sh` updates it, never dev-sync.
* Tests that write (`setup.sh --apply`, runs) touch the real Kopia repository and containers even with another `UB_DATA`: only
  with Kopia off in the test decisions, and only by the coordinator.

### Remembered once, never done again

**Whatever is remembered and then holds something back needs a test «second time»** (2.0.3, GitHub #28): the same key, but the
world has changed — the file is back, a share's name given anew, the clock set right. Expected: it is done again, or the reason
is said. `SECOND_TIME` (tests/second-time-tests.php) lists every such memory: what it holds back, how it ends, its test, or why
there is none; `testSecondTimeAudit` finds them in the code by name (`told`, `tried`, `seen`, `last_run` …; one called otherwise it doesn't see) and fails for one
without a line. Three helpers of the same kind:

* `clockPast()` (house.php): a remembered wall-clock time in the future counts as none — the clock was ahead. Drill, Team Lead,
  Mr. Restori's look at the partners. A plan goes by its schedule (`snapPlanRan()`): due only when runs would be missed; this
  minute's name there already is no failure; a birth in the future is put to now (`snapPlansBornKeep()`).
* `max_days` never ends a whole series because the clock jumped: of the longest gap the schedule didn't make, at most a day counts
  as age, every other one in full (`snapPlanGaps()`; the panel's «goes» counts the same).
* A notification counts as told only once Unraid took it (or has its file though the script failed), for the guard's 20 hours too, after `OFFICE_NOTIFY_TRIES` tries at most. Fanboy's control tries once and
  leaves it to the agent (`fanboyTellAgain()`): a notify script that hangs in its loop would cost it the fans.
* `backupDeclineForget()`: a «Leave out» ends with its share, app or VM (an app or VM: at the second plan without it). A sleeping or missing pool, Docker, the VM service or the
  array switched off is no «gone».

### Tests on the clock

The checklist for a change, steps 3 and 8, in full:

3. **Suite** on the host: `php tests/run.php` — must end with 0 failed. `php tests/run.php <part|test> …` runs only those
   (unknown name: exit 2). Tests use their own RAM folder (a child with its own env gets `'OFFICE_RUN_DIR' => TESTS_RUN_DIR`) in
   a mount namespace — never the live agent's (`testLiveRunUntouched`). **Engine fixtures run on the tests' clock**
   (`testsClock($bin, $clock)`, starting 03:00 tomorrow): `testsClockRun()` before every run, `testsClockNight()` for a night
   later, `testsClockNow()` for the engine's «now» (never `time()`); a new `date` form → add it to `testsClock()`; end with
   `testsClockUnsupported($clock) === ''`, output through `testsClockRan()`. **Never remove logs between runs to dodge the
   minute.**
8. **Page changed?** `bash tools/ui-clicks.sh` on the Mac (headless Chrome with a throwaway profile — never a browser with
   sign-ins; stub states in `tests/ui/states/`, a new state shape goes there): every control clicked twice, both themes, 1440
   and 375 px; exit ≠ 0 on any failure; `--only <route>,…`, `-v`. `tools/release.sh` runs it beside the scenarios and the suite. **Screenshots**
   for product page/forum: `bash tools/ui-shots.sh` (demo data in `tests/ui/demo/` — invented family data only; `--moments`,
   `--themes black,white`); prepare steps stay language-neutral (`Office.t(…)`, not German selectors).
