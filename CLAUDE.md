# Working on Unraid Secretary Office

Read README.md (short), docs/GUIDE.md (each desk) and docs/DEVELOPMENT.md (architecture, adding a desk, tiles and lists,
partner offices inside). This file holds **rules only, in short** — the same rules in full (each desk, the words table, UI,
server facts): docs/DEVELOPMENT.md «The rules in detail»; details in code comments, `tests/run.php` and `backup/README.md`;
earlier versions: `git show v1.62.0:CLAUDE.md` (build notes: `v1.60.0`).

## Map: how it runs

* **Plugin only.** Code in RAM under `/usr/local/emhttp/plugins/unraid-secretary-office/` (built by `plugin/build.sh`), served
  by Unraid's nginx/php-fpm behind Unraid's login. `SecretaryOffice.page` (menu bar; or, by the ⋯ menu's `MENU_NAME`/
  `MENU_PLACE`, an icon under User Utilities or only `SecretaryOfficeButton.page` — loaded on every Unraid page: keep it a
  one-liner); `SecretaryOfficeDashboard.page` (src/dashboard.php: state files only).
* **The agent** (`scripts/agent.sh`; `event/started` starts, `event/stopping` stops) does everything that touches the host.
  `ARRAY_RUNNING` is defined in agent.sh, agent.php and the engine (a test compares them). Array not started → **night shift**
  (RAM and flash only, never both at once; detected by the pid in `WATCH_NIGHT_LOCK`, never the lock itself).
* **Data folder** `DATA_DIR` from `/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cfg` (tests:
  `OFFICE_DATA_DIR`, `OFFICE_WEB`); in an exclusive share the pool path (`officeUnraidPath()`). RAM folder `officeRunDir()` =
  `/var/run/unraid-secretary-office` (`RUN_DIR`; tests `OFFICE_RUN_DIR`, never the live one).

```
agent/agent.php        loop, mailbox + doorbell, heartbeat, desks, self-restart; partner-door.php the partners' forced command
agent/lib/*.php        shared: util (run, writeAtomic, Problem, request readers), mounts (diskAsleep), house (finding,
                       officeNotify, officeJobSchedule, hostLaunch), backupscript (backupProtection), migrate, metrics,
                       partner(look), usonet, notifycenter, where, report, nightrun (the joint run), nightorder, poollevel …
agent/desks/<id>.php   one desk each: desk('<id>', [...]) (+ parts as <id>-<part>.php: restore-paths, moverelli-unraid …)
src/*.php              web side: bootstrap (versions), place (paths, URLs, OFFICE_UNRAID_TESTED), api, staff, page, words
public/assets/core.js  Office: t(), routing, api, loadState, deskHead, sectionHead, sections, filterBar, places, keepInPlace
public/lang/ desks/    office strings ×5 (lang/unraid/: Unraid's words); desks/<id>/: desk.json, desk.js, places.json, lang/
backup/ mediacache/ gather/ smartmover/  the engine; Jack Streamer's tools; Ms. Moverelli's Smart Mover (data in data/<tool>)
plugin/                .plg template, build.sh, dev-sync.sh, scripts/ (agent.sh, job.sh, partner-door.sh), event/, *.page
tests/ tools/          run.php, node tests, ui/ (harness, stubs, demo/); release.sh, ui-*.sh — never in the package. monitoring/:
                       grafana-dashboard.json; data/: runtime, not in git. The support page lives in a private repository.
```

## Rules
### Language and texts
* **English** in code, comments, commits, README. Every UI string lives in `public/lang/<code>.json` or
  `public/desks/<id>/lang/<code>.json`; **`en de it fr es` always have the same keys**, placeholders `{…}` and plurals as in
  `en` (tests check). A new string needs all five. **Never hard-code UI text in JS or PHP.**
* **Counts are plurals** `{"one": …, "other": …}` chosen by param `n` (`t()`, `officeNotifyText()`, `officeDashT()`), never
  «file(s)»; several counts → compose from `count.<what>` keys (`nOf()`), keep only the glue. Counts that never reach 1 may stay
  plain. French `one` covers 0 and 1: write `{n}` there. `testStrings`.
* Desk lang keys `name` and `role` are the desk's title and subtitle — don't reuse them.
* **No internal script names on the page** (`setup.sh`, `backup.sh` …): say what the person does. `testNoScriptNames`. Engine
  log lines and admin docs may name them.
* **Say what is really there:** detect it (boot stick or pool, licence on stick or TPM, a VM disk on an overlay) instead of
  describing the common case. Restore texts complete and honest. Docker stopped = «Docker isn't running» (`common.docker_off`),
  never «0 of 0 running»; no VMs = «No VMs»; a missing share = «The share X is missing».
* **Results, not settings:** protection shows what a run made (offsite only after a Kopia copy, «+ partner» only for what
  arrived); what couldn't be checked is «not checked right now», never fine or a must; a failed or stopped job is never done.

### Build and code
* **No build step, no dependencies.** PHP 8.4 (Unraid's — nothing newer), vanilla JS, office.css + optional `desk.css`; look
  tokens in `office.css :root`. The only build is `plugin/build.sh` — one exception: the USO network's helper `helper/`
  (Go, reproducible, pinned by SHA-256 in usonet.php and usonet.sh, never in the package; docs/DEVELOPMENT.md).
* **The web side never touches the host** (php-fpm is root anyway). zfs, docker, /boot/config, /proc → the agent
  (`Office.api.post('<desk>.<action>')` → `agent/desks/<desk>.php`). Exceptions: night-shift RAM state; secrets typed for the
  agent go through `apiSecretStash()` (0600 file in the RAM inbox, never the mailbox on the pool; only `OFFICE_SECRET_ACTIONS`
  carry a `secret`); reading the heartbeat (`agentRecord()`); ringing the **doorbell** FIFO `RUN_DIR/doorbell` (`agentRing()`) —
  never a signal or a process; Mr. Restori's flash «Download…» (`apiFlashFile()`: read-only, exactly
  `<place>/flash/flash.tar.gz`, no link — HARDENING.md).
* **Agent safety:** commands via `run()`/`runAll()` (array form, no shell). Every action re-reads current state and validates
  ids against it. Errors: `throw new Problem('key', [...])` → UI `errors.<key>`. **Request fields are read, never cast:**
  `textField()`, `optText()`, `idList()`, `boolField()`, `optBool()`, `optInt()`, `cronField()` (web: `apiText()`) — never `(string) ($r['x'] ?? '')`; a
  missing key or wrong type never turns a setting «off». Agent runs `E_ALL`. `testRequestTypes`, `testStrictSettings`.
  **Deadlines and waits on the monotonic clock** (`hrtime(true)`), never `microtime()`/`time()`: a step of the wall clock
  (NTP after a boot, a clock set back) must never end a wait early or stretch it (1.81.0: `runAll()` killed a Kopia count).
* **Hardening:** files only via `writeAtomic()`/`writeNewFile()` (never through a symlink); mailbox read only while a real
  folder of the web user (`privateDirOk()`); validators feeding names/files/commands end with `$/D`; links from state files only
  via `Office.safeHref()`; manifests read back from shares trusted only in exactly the office's shape. HARDENING.md.
* **No lock of its own:** Unraid's login + `csrf_token` (+ `X-Office`/Origin) guard everything; whoever is logged in is root.
  Previews and confirmations yes — **never a PIN or second login**.
* **Keep `tick` cheap** (~150 ms); long work = a background process polled from `tick`.
* Every API answer goes through `answer()`/`answerThenLook()` (gzip done there, before `fastcgi_finish_request()`) — never echo
  JSON elsewhere. `testApiGzip`.

### Data, disks, shares
* **Never wake sleeping disks on your own.** Check `sleepingDisks()` before reading array disks; offer an explicit «wake».
  Exception (the owner): a let-go and the plugin remove may wake disks — including everything they start afterwards (the
  sweep, the holds, the storerooms, Mr. Restori's retries). The work needs the disks; a step that skips a sleeping disk is
  never done. Only a **rotating** disk counts as asleep (`diskAsleep()`, engine `ub_asleep_load`; `rotational` missing =
  rotating); a pool sleeps when any of its HDDs does (`cache`, `cache2` … in disks.ini; `disk1` is not `disk10`). Every
  reader of disks.ini goes through those helpers. A path through /mnt/user may touch every disk of the share — check all its parts first.
* **Nothing directly in /mnt** (Fix Common Problems): mounts under `/mnt/addons/UnraidSecretaryOffice/…` (RAM), desk data in the
  share `UnraidSecretaryOffice/<desk>/`. **The office never creates (or deletes) a share** — the user does (⟦Shares⟧); the
  office says which and why. Exceptions, only on the user's click, by Unraid's own «Add Share» (agent/lib/firsthome.php):
  appdata/system when never there, and the backup place UnraidSecretaryOffice (Mr. Backupsy's first step) — never another name.
* **Never block the array stop:** nothing kept open in the pool (doorbell, heartbeat in `RUN_DIR`); the night shift never opens
  anything under `/mnt` (cwd `/`).
* **Never delete right away** what the user may want back (storeroom, set-aside). Backups keep copies on purpose (the office's
  share, anything called «backup», `my-*.xml` in a backup's templates) — never leftovers.
* **Nothing private public:** demo data and every public picture invented — private home videos (Familienfilme/Familienserien),
  never a commercial title, real names, paths or addresses; public texts (site, README, forum) say what is, never its history;
  reports scrubbed (`reportScrub()`); API keys, passwords, key values never leave the server or land in state/logs.

### Agent services
* **Checks for the Team Lead:** a desk registers `'checks'` returning `finding()`s (house.php): `required` only when the desk
  can't work without it, else `recommended`; `hint` for things to know. `check.<id>` = how it should be, `check.<id>_how` = what
  the user does. Every 30 min without a browser: cheap, state files, never waking a disk (sleeping → `ok = null`). Change a
  check's text only when its meaning changed (acks hash it, `testAckContent`).
* **Metrics** (`agent/lib/metrics.php`): `'metrics' => fn (): array => [...]`, families `uso_<desk>_…`, gauge|counter, few label
  values, state files only, once a minute for hired desks, all ≤ `METRICS_MAX_BYTES`. Names unique over desks, times
  `…_timestamp_seconds`, no `_count/_sum/_bucket` on a gauge; renaming one changes `monitoring/grafana-dashboard.json` too.
* **Notifications** only via `officeNotify()` (naming its desk and event) — every sender behind the Team Lead's ONE gate
  (`notifycenter.php` = `notifygate.sh`, the same decision; alerts never held; settings only in his notification centre);
  `warning` = something to fix, `alert` only when something is at risk now; texts `notify.*` via `officeNotifyText()` in the
  office's last language (`officeNotifyLang()`); tests use `OFFICE_NOTIFY_BIN`. All senders share the stamp
  `RUN_DIR/notify.second` (Unraid drops a second one of the same event in the same second).
* **Heartbeat in RAM** (`RUN_DIR/agent.json`, every 20 s); `agentUp()` is the one rule for «at work»; a request waiting while
  the agent is away is answered `agent_away` after 4 s; action buttons disabled while `Office.agent.running` is false.
  `agent-watch.cron` alerts after 10 min of a stale heartbeat with the array started.
* **Jobs that must outlive the agent** (backup runs, restores, drills, let-gos, Jack Streamer's and Ms. Moverelli's runs) go
  through `atd` (`hostLaunch()`, `backupLaunch()`; `at` runs with `TZ=UTC`), never as the agent's child.
* **Schedules** only via `officeJobSchedule()`/`officeJobSetSchedule()`: a line in the plugin's cron file calling
  `scripts/job.sh <job>` (runs only with the array started). **Never User Scripts** for the office's jobs (they are the user's).
  Never «fix» root's crontab from the office.

### The backup engine (`backup/`, bash)
* Runs on its own via the plugin's cron file. **Mr. Backupsy uses only its interface** (`backup.sh --about`, `state/status.json`
  & co., `setup.sh --plan|--apply` with `setup-plan.json`/`setup-status.json`). **Never parse its log lines for anything new —
  extend the interface:** reasons as codes (`die_code`, `why` → `backup.message.<code>`), setup hints/warnings
  (`hint_as`/`wrn_as` → `setup.msg.<code>` ×5, `testSetupMessages`), drift notes (`drift_add` → `drift_code.<code>` ×5,
  `testDriftCodes`). Engine notifications and drift.txt stay English.
* Server name from ident.cfg (`ub_host_name()`), never settings.ini. Version: `UB_VERSION` (lib/common.sh), the headers of
  backup.sh and setup.sh, backup/README.md (top and a line under «Versions»).
* backup.sh and setup.sh are one `{ … }` block (code goes inside). **Replace files with a new file + `mv`, never write into
  them;** after a `mv` on the host compare md5 on both sides before committing (SMB may show old content).
* Under pipefail: a reader that stops early never reads a helper through a pipe or `< <( )` — use `$( )` (`testBackupEpipe`);
  a `while … | jq … || fallback` loop never ends on `[[ … ]] && cmd` (docs/DEVELOPMENT.md).
* **What holds** (in full: docs/DEVELOPMENT.md «The backup engine: what holds», backup/README.md): one run at a time behind
  `state/lock` (the office only looks via `flockHeld()`); one real backup a minute (`uso-backup-YYYYMMDD-HHMM`); backups never in
  appdata; packages never deleted; new things stay local until the user decides; VMs never forced off; array stop ends a run at
  once (stopped, never failed); the retention never thins a partner's copies or the storeroom; `partner_ssh_cmd()` the one place
  for ssh options. Fixtures run on the tests' clock (checklist 3).

### Jack Streamer's tools
MediaCache (helmi1987's: Emby, Jellyfin, Plex; job id still `embycache`) runs in PHP — `agent/desks/jack-plan.php` + `jack-run.php`,
no Python since 1.95.6; its README (our changes at the top) and licence in `mediacache/` — and `gather/` ships with the office;
their data apart (`MEDIACACHE_DIR`, `CONSOLIDATE_CONFIG`); they report through status files, never parsed log lines.
**MediaCache MOVES files** — test with report and dry runs. Runs via `php agent.php job embycache|gather <mode>`; a real run
holds the other tool's lock; the cleaner is left out on purpose. Smart Mover (`smartmover/`, helmi1987): hooks `CUSTOMMOVER_*`
in its README.md, changes marked `USO`.

### Versions and releases
`OFFICE_VERSION` (src/bootstrap.php) and `AGENT_VERSION` (agent/agent.php) move together; tag `v<version>`. The plugin's version
is a date (`2026.10.05`, a letter for a second one that day; `strcmp`), chosen by `.github/workflows/plugin.yml`; `build.sh`
refuses mismatching versions. Release only via `tools/release.sh <version>` from a clean main (runs click test + suite), English
notes for users; afterwards check the `.plg` got a new version. Tested Unraid = ONE constant `OFFICE_UNRAID_TESTED`
(src/place.php); .plg `max` = `<major>.99.99` of it, raised only once tested (`testUnraidTested`). Commits carry no
Co-Authored-By line. README.md stays short; the per-desk detail lives in docs/GUIDE.md.

### Updates
Users update through the plugin manager and read no notes: **every version starts on any older version's data folder, and an
older on a newer's.** `officeMigrateStart()` (agent/lib/migrate.php, before any desk reads state) is **the one place for
migrations**: steps `['id','version','run']`, idempotent, logged, never deleting (`<name>.before-<version>`). New keys additive,
read with a default (PHP and desk.js — the first state can be the old agent's); unknown keys kept on rewrite; **no rename** of a
key, file, path, cron command, door path, snapshot prefix, Kopia source path or desk id without a step and readers of both;
exact-shape files (pairs.json, the watchman's mirror, the drill's certificate, storeroom manifests) change only with a new
`v`/`interface`; engine defaults for settings.ini keys don't change. **Tolerant writers:** readers use only entries in exactly
their shape, writers keep entries they don't know (`testPartnerTolerant`). **Install swaps** (`testPlgInstall`): unpacked
beside, checked first; update/remove refused while a run, setup, restore, drill, Jack Streamer's/Ms. Moverelli's run or Ms. Snapshotini's bulk delete is active
(one `pgrep -f` pattern, `testPlgGuard`); remove deletes the cron files and the office's waiting atd jobs first, runs
`agent.sh release`, sweeps interrupted moves' leftovers, releases the office's snapshot holds, deletes storerooms and set-aside
folders (lib/leftovers.php: only Unraid's own disks and pools, a sleeping one too; only the office's own — never a received
tree, a dataset only when its records name it; with its snapshots, `zfs destroy -r` on exactly it), looks with the guard
again, then its authorized_keys lines, flash folder, RAM and in the data folder only the office's names (`known`,
`testDataKnown`); keeps snapshots and backup copies, the share only while not empty (never looked at through /mnt/user,
`testPlgRemove`). A new agent version → «Reload» offered, never forced (`testLookPage`).

## The desks

**Each desk's full rules: docs/DEVELOPMENT.md «The desks» — read your desk's entry before touching it.** Desks know each other
only through shared libraries (`backupProtection()`, `finding()`, `partnerlook.php`, `nightrun.php`, `nightorder.php`,
`poollevel.php`) and links (`#/<desk>`) — each must work on its own. The hardest rules:

* **`snapshot` Ms. Snapshotini:** retention touches only her plans' `uso-plan-…`, never the engine's; an action on a sleeping
  pool refuses without `wake`; a partner's copies are never a target, never renamed or held — deleted only one at a time
  with the page's tick (`partner_ok`), never the last of a dataset, never during a transfer of that unit or while a
  restore ticket for the pair is open.
* **`backup` Mr. Backupsy:** the engine through its interface only; setup levels per share/VM/app; no place → the setup
  is that one step; **the office never makes the share** but UnraidSecretaryOffice on its button; Apply sends only what was
  chosen; never starts Kopia.
* **`jack` Jack Streamer:** works only under Ms. Moverelli (`"needs"`); the API key never leaves the server; rsync both ways;
  never a real gather while someone watches Emby; never writes into Mover Tuning; Unraid's mover only via its form (`emcmd`).
* **`moverelli` Ms. Moverelli:** Unraid's mover off only with the page's consent `mover_off: true`, her let-go puts it back;
  never a hand-written cron line; the night run (nightrun.php) and the pool's **one limit X** (poollevel.php); never the backup's
  minute, whoever starts first goes first (nightorder.php).
* **`logs`, `watchman`, `cleanup`'s «Where is what»: read only.** Only the watchman gives security advice; API keys never shown.
* **`hippocrash` Dr. Hippocrash:** writes to a disk on his operating table alone: the partition table from the disk record, on a click, with the array stopped, by the sheet's own blocks, in doubt never (`testHippoOpCode`);
  reads one only on a click or the user's schedule (`HIPPO_ASKS`), tells nobody (no notification, no finding); knows only the situations of
  lib/diskstate.php, judged by the one look shared with the watchman (lib/disklook.php), else «That I don't know»; never «healthy»,
  never which half of a pool is old. «I don't know» rather than «nothing»: reserve and backups that aren't known, or need a disk with
  faults, are never a protection. His look is a process of its own: the agent never waits for a disk.
* **`cleanup` Ms. Dustdevil:** never deletes right away (hidden storeroom, `manifest.json`, put back); only she writes there.
* **`advisor` the Consultant:** the user clicks Apply in Unraid's form; never logs into a web UI or HTTP API; Kopia secrets only
  after explicit confirmation, through RAM.
* **`restore` Mr. Restori:** never over something still there without asking; what is replaced is put aside first; a Kopia path
  or package is staged in the restore folder first; the flash is download only; throwaway drill containers only via
  `drillContainerArgs()` + `drillArgsSafe()`.
* **`caretaker` the Team Lead:** hires/fires, collects checks; «I know, thanks» never for musts; he only pairs partners.
* **Partner offices:** only `uso-partner:`/`uso-ticket:` lines in authorized_keys are touched; the door receives with
  `zfs recv -s -u`, never `-F`; several units of a pair at once, never one unit twice; nothing destroyed — the one exception is the
  Team Lead's confirmed «Let go…» of the door's own earlier copies (`<unit>.old-<stamp>`, name and ZFS shape checked; HARDENING.md).
  The user's own «Delete…» of single snapshots of a copy is Ms. Snapshotini's (above). Wherever a unit is said to be «at the
  partner», the datasets inside it that stayed here are named too (`lacks`, by what the engine sent, never by the names).
  An incremental stream builds on a snapshot the copy has not changed since — the most recent one, or an older one with
  nothing written after it (the door: `written@<from>` 0, else `base_not_newest`; the engine then sends whole, but only
  with room for it beside the copy there: `pu_whole_room`). **The door never rolls back:** a copy that holds anything
  beyond its most recent snapshot is `copy_changed` and stays as it is. The office's ONE rollback on a partner's copy is
  Ms. Snapshotini's, at once after she deletes its most recent snapshot, behind the door's locks, only for a clean
  read-only copy (`snapshotPartnerHead()`/`snapshotPartnerHeadBack()`, never `-r`/`-R`) — never what a person wrote before or after.
* **USO network** (the office's own Tailscale node, agent/lib/usonet.php, scripts/usonet.sh): only the network underneath —
  the pairing unchanged, the partner code asks only `usonetWrap()`/`usonet_peer`; nothing of the host's network, the user's
  Tailscale or Unraid's sshd touched; the helper pinned by SHA-256; the auth key a secret; leave/remove leaves nothing.
* **Staff:** unhired desks get no write actions (`testAgentHired`) and start nothing on their own (`deskHired()`); letting a
  desk go clears away everything of it — only by the note office.fire leaves, never because a desk isn't hired (agent/lib/letgo.php: settings, schedules, at jobs, marks, RAM state; Jack
  Streamer's and Ms. Moverelli's leftovers of interrupted moves by the remove's sweep) — the one exception: Mr. Backupsy's
  settings.ini and records (Mr. Restori finds the backups by them); snapshots, backup copies stay; nothing of a let-go desk
  stays in the data folder (`LETGO_DATA`). Ms. Dustdevil's let-go deletes her storerooms, Mr. Restori's his set-aside places,
  his ordinary set-asides named in journals of restores that went through (an aside dataset carrying backup snapshots stays)
  and then his journals, for good — except the journals naming what stays (only copy, backup snapshots, a hold) and those
  of restores that didn't finish, so that a later let-go and the remove still know what stays («Put back» only while
  everything a journal names is still there) (lib/leftovers.php, the remove's code, each only its own names). **Supporter key:** nothing ever locked, never a modal. **Reports:** never a request without the user's click on «Send», `reportScrub()` over all.
* **Characters and names:** each desk's `name` key; **always «Jack Streamer», never just «Jack»**; chatty bubbles may carry
  character, warnings and errors stay plain; the desks speak for themselves (tool names only in thanks, import, log titles).

## Words

**The same thing has the same word on every desk** — the table (backup run, tour, package, offsite, restore, drill, hold,
partner …, ×5 languages) is in docs/DEVELOPMENT.md «Words»: **read it before writing any UI string.** In short: the office =
das Sekretariat / la segreteria / le secrétariat / la secretaría (never Büro); Kopia is the tool, the place is «offsite»; no
run happens «at night» (on schedule or started here; Ms. Moverelli and Jack Streamer: «the joint run»; only the Night Watchman
keeps the night); **Unraid's own labels** are tokens `⟦English label⟧` in all five languages, listed in
`public/lang/unraid/<code>.json` (`testUnraidWords`), never a placeholder inside a token.

## UI conventions (for all new code)

Full text: docs/DEVELOPMENT.md «UI conventions in full» and «Tiles and lists» (APIs).
* **Inside Unraid:** everything in `#sso`, CSS nested in `#sso{ … }`, dialogs/menus appended to `#sso` — **never `body`**;
  colours only as tokens (`--ink`, `--surface` …) — **never a hard-coded colour**; `testThemeSwitch`, `testSizeSwitch`.
* **The wave** `el('span','spin')` wherever something runs — **never a circle spinner or GIF**.
* **Show first, then look:** state only via `Office.loadState()`; an action starts with `await Office.freshState(id)` and looks
  the thing up again by id (`office.stale_refused`).
* **Head:** `Office.deskHead(desk, {bubble, actions, pages})`, `Office.pageHelp()`; **two tabs = two pages, at most two**;
  sections via `Office.sectionHead()`.
* **Tiles — a tile is a section.** Every desk uses `Office.sections()`, every list's bar is `Office.filterBar`; a click shows
  that section alone, second click = whole page; the filter bar's note line is the one place that says what is filtered; every
  tile is a place `#/<desk>/<tile>`. `testSections`, `testFilterBar`, `testTilesConvention`, `tools/ui-tiles.sh`.
* **Remembered per browser** (`Office.store`): choices only — never filter words, «only …» switches or filter tiles.
* **CSS names** carry the desk's prefix; never reuse an office.css name; never a level/state from data as a bare class.
* **Search:** every new tile, section, row or help term is in the search in the same commit, and it lands on it: `Office.places()` + `places.json`, `Office.placesFrom()` (ONE each per desk); never a log line, a secret or an unshown path.
* **Rows:** the whole row clicks (`.row.unfolds`), every chip its own `title`. **Folding never makes the page jump**
  (`Office.keepInPlace()`); `<details>` via `keepFold()`. Backup protection via `Office.backupChip(level, note)`.

## Server facts that bite

More (cron, VMs, Docker, Kopia, containers, data flow, logins, Add Container form): docs/DEVELOPMENT.md «Server facts in full».
* **Which disk a file is on:** `getfattr -n system.LOCATION` on a /mnt/user path — no look at other disks.
* **ZFS:** a pool's top folder sees only its own dataset (fullness via `zfs list -Hp -o used,avail <pool>`); every share and VM
  folder in `domains` is a dataset — `rename()` can't move them, use `zfs rename`. **Every look into
  `<mountpoint>/.zfs/snapshot/<name>/…` automounts that snapshot.** On Unraid 7.4.0 (OpenZFS 2.4.4) a snapshot renamed while
  still listed for its automount (kept alive by another mount: a container's copy, a hand mount) panics the kernel at the
  next look under the new name. So the office never reads through `.zfs` (restore-mounts.php) and frees every mount of what
  it renames first (`zfsRenameFree()`); docs/DEVELOPMENT.md «Snapshot automounts».
* **Shares:** `shareUseCache` no = array, only = pool, yes/prefer = primary + secondary; `/var/local/emhttp/shares.ini` lists
  every share, `disks.ini` has `fsFree` without touching a disk. **Exclusive shares:** `/mnt/user/<share>` is a symlink to the
  pool — code that refuses links allows exactly this one via `officeUnraidPath()`; /mnt/user costs ~50× the pool path.
* **shfs:** a flock through /mnt/user lies on the backing file — `flockHeld()` looks for both; `rename()` through /mnt/user
  renames on every part.
* **Disk tunables** are read-only for the office. **Web stack:** php-fpm as root; nginx `auth_request` guards everything; a POST
  without the right `csrf_token` ends with an empty 200; nginx doesn't gzip `.php`.
* **emhttp waits for event scripts** (`started`, `stopping`) — keep them fast. A failing `Run` script aborts a plugin install;
  `.plg` versions via `strcmp`. **Header button pages** run in every Unraid page's `<head>` — a line or two only.
* **Cron:** root's crontab is rebuilt in RAM from `*.cron` files (`crontab -e` edits vanish at reboot).
* **Kopia:** **never `maintenance run --full --safety=none` while anything can write, never drop deleted contents by hand.**
* **/run is a 128 MB tmpfs shared with Docker:** the RAM folder there holds small state only (pids, locks, heartbeats,
  bounded status) — each writer has its line and bound in `RUNDIR_FILES` (agent/lib/rundir.php, `testRunDirAudit`); what the
  server's content sizes is read through a pipe with a cap or goes to `officeTmpDir()`; `run()` keeps ≤ 32 MB (cut: exit 125).
* **7.3.2:** a container without icon makes the Dashboard/Docker page loop on `question.png` (/var/log full in minutes).
* **Unraid's mover:** «Disabled» = `shareMoverSchedule=""`; its form sends only `shareMoverSchedule`, `shareMoverLogging`,
  `changeMover=Apply` (via emcmd).

## Several chats at once

One **coordinator** owns `main`, the server and releases; **workers** (one per task) work in a worktree on `task/<name>`,
commit and push, never merge, dev-sync, release or apply settings on nostromo. Shared files (`core.js`, `office.css`, `src/`,
`agent/lib/`, `backup/`, CLAUDE.md) one chat at a time. **Test servers** Tower, USOPartner, USOTest3VM, USOTest4 are throw-away; only
nostromo is real; USOPartner stays on the last release (only `tools/release.sh` updates it). Full text: docs/DEVELOPMENT.md
«Several chats at once».

## Checklist for a change

1. **PHP syntax** on the host: `php -l` for every file in `agent/`, `src/`, `public/*.php`; `bash -n` for `plugin/scripts/*`,
   `plugin/event/*`, `backup/`.
2. **JS syntax:** `node --check <file>` (or `osascript -l JavaScript` with `new Function(src)`).
3. **Suite** on the host: `php tests/run.php` — must end with 0 failed; `php tests/run.php <part|test> …` runs only those.
   Between steps run only your topic: `--only letgo,remove` (name parts, any case; `--list` shows them); the full suite
   runs in release.sh. Tests run side by side in one worker per CPU (`--jobs N`; `--jobs 1` = one process). Each run
   prints its 15 slowest tests; all times (and checks per test) go to tests/.timing.json.
   Tests use their own RAM folder, never the live agent's. **Engine fixtures run on the tests' clock** (`testsClock()`,
   docs/DEVELOPMENT.md «Tests on the clock»); never `time()`, **never remove logs between runs to dodge the minute.**
4. On the server (coordinator): `bash plugin/dev-sync.sh`; the agent restarts itself on changed files (`data/agent.log`).
5. Reload the page for real. Phone width 375 px: no horizontal scrolling; check black and white themes (swap the theme CSS in a
   test tab — **never change the user's setting**).
6. Destructive actions only on throwaway objects, then clean up; never wake sleeping disks, start backup runs or apply settings
   on a real server just to test.
7. Plugin changed (paths, scripts, `.plg`)? `bash plugin/build.sh <version>` must pass.
8. **Page changed?** `bash tools/ui-clicks.sh` on the Mac (headless Chrome, throwaway profile; stub states in
   `tests/ui/states/`): exit ≠ 0 on any failure; `--only <route>,…`. Screenshots: `bash tools/ui-shots.sh` (invented demo data
   only; prepare steps language-neutral).
9. **PHP changed?** `bash tools/phpstan.sh` on the Mac (not on Unraid): no new findings — fix them, never add them to the baseline.
