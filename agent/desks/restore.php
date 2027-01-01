<?php
declare(strict_types=1);

/*
 * Mr. Restori — brings back what is gone, from what Mr. Backupsy's engine keeps:
 *
 *   packages   the backup place (backupDumpsPath()): per app apps/<app>/ (templates or compose
 *              files, database dumps, a media server's database copies, docker inspect of its
 *              containers) and per VM vms/<vm>/ (XML, NVRAM, TPM state), each with a
 *              manifest.json (engine 2.18+). Older nights' packages lie in the snapshots of the
 *              backup place's own share.
 *   snapshots  the local ZFS and btrfs snapshots holding an app's or a VM's folders: ZFS
 *              <dataset mountpoint>/.zfs/snapshot/<snap>/…, btrfs /mnt/<disk>/<btrfs_snap_dir>/<snap>/<share>/…
 *   Kopia      the offsite copies: per share, and per app or VM with a source of its own
 *              (<container path>/.apps/<app>, .vms/<vm>)
 *
 * His page is organised by app and VM: what can come back from where, with dates. He reads
 * his own packages (rsPackages) — desks know each other only through shared libraries.
 *
 * Never on a sleeping disk: a share whose disk sleeps is not looked into (its snapshots are
 * named "asleep"), the backup place on a sleeping disk keeps what was read before.
 *
 * And he brings things back himself (steps 2-6): a database from its dump, a media server's
 * database copies, templates and compose files, a folder from a local snapshot, a VM's
 * configuration, a Kopia snapshot into a writable folder. Every restore is planned here against
 * a fresh look at the server (rsPlan), shown as a preview, confirmed with the plan's token and
 * handed to the host's atd as "php agent.php job restore <id>" (rsJob) — never a child of the
 * agent. The job holds the engine's lock (state/lock: one restore at a time, no backup, check
 * or setup meanwhile — a backup run then is skipped visibly, engine 2.20) and notes itself in
 * state/lock-holder.json. Every step goes into data/restore/<id>/journal.json (+ log.txt), the
 * page polls data/restore-job.json. What a restore replaces is put aside first, never deleted;
 * «Put back» undoes a finished or failed restore from its journal, as a job of its own.
 */

const RS_TEMPLATES    = '/boot/config/plugins/dockerMan/templates-user';
const RS_COMPOSE_CFG  = '/boot/config/plugins/compose.manager/compose.manager.cfg';
const RS_COMPOSE_DEF  = '/boot/config/plugins/compose.manager/projects';
const RS_LIBVIRT      = '/etc/libvirt';
const RS_SNAPS_MAX    = 60;          // snapshots kept per place (newest first)
const RS_SNAPS_LOOK   = 120;         // a place's snapshots looked into for one folder (does it hold it? — each look mounts a ZFS snapshot)
const RS_NOT_BASES    = ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'];
const RS_DB_TYPES     = ['mariadb', 'postgres', 'mongodb'];
const RS_UUID         = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

// restoring
const RS_ID_PATTERN   = '/^\d{8}-\d{6}-[0-9a-f]{4}$/D';      // a restore: <time>-<random>
const RS_STAMP        = '/^\d{8}-\d{6}$/D';                   // the time in what he puts aside: <folder>.aside-<stamp>
const RS_NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D';   // apps (package folders), containers, databases
// the only variables a command in a database container may name (credentials stay in the container, never here)
const RS_ENV_VARS     = ['MARIADB_ROOT_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'MARIADB_USER', 'MARIADB_PASSWORD', 'MYSQL_USER', 'MYSQL_PASSWORD',
                         'POSTGRES_USER', 'POSTGRES_PASSWORD', 'MONGO_INITDB_ROOT_USERNAME', 'MONGO_INITDB_ROOT_PASSWORD'];
const RS_FLASH_ASIDE  = '/boot/config/' . OFFICE_ASIDE;   // templates and compose files he replaces (flash; a hidden folder, issue #7)
const RS_LIBVIRT_ASIDE = OFFICE_ASIDE;                     // a VM's configuration he replaces, inside /etc/libvirt
const RS_KEEP         = 60;          // journals listed (the folders stay)
const RS_DU_PARALLEL  = 2;
// a share's parts and moments (several pools or disks, snapshots taken on all at once — or only on some)
const RS_SHARES_INI   = '/var/local/emhttp/shares.ini';   // emhttp's shares: which exist, exclusive or not
const RS_DISKS_INI    = '/var/local/emhttp/disks.ini';    // free space per pool and disk, read without touching a disk
const RS_SAME_RUN     = 60;          // seconds between two datasets' snapshots of one run (one command each): the same moment
const RS_MOMENTS_MAX  = 80;          // moments offered for one folder or share
const RS_HOLDS_CHECK  = 24;          // moments looked into (does it hold the folder?) — each look mounts a ZFS snapshot
const RS_HOLDS_KEEP   = 50000;       // answers of rsHoldsIn() remembered in holds.json at most (snapshot@path => holds it)
const RS_ENTRIES_MAX  = 60;          // entries at the top of a share he brings back at once
const RS_STOREROOM    = OFFICE_STOREROOM;   // Ms. Dustdevil's: never a share's own folder (nor one of its old name — storeroomName())
// what a restore didn't bring because it isn't in the copy: the folder that was a dataset of its own (2.0.2: said in the result, too)
const RS_GAP_NOTES    = ['note.files_ds_gaps', 'note.files_ds_gaps_part', 'note.files_inner_gaps', 'note.files_empty_listed', 'note.swap_ds_gaps', 'note.partner_gaps'];
const RS_OWN_LEFTOVER = '/\.(restored|aside|putback)-\d{8}-\d{6}$/D';   // what he left next to a folder himself
const RS_NAME_MAX     = 255;         // bytes a file's name may have (NAME_MAX): what he leaves beside is cut to it (rsBeside())
const RS_WAKE_TIMEOUT = 90;          // seconds a sleeping disk gets to spin up when «wake» is ticked
const RS_STALE_EVERY = 60;            // s: how often his tick looks whether a job went silent (rsStaleTell())
const RS_FIRST_EVERY  = 3.0;         // s: while Mr. Backupsy was never set up here, how often his tick looks for packages (hired) …
const RS_FIRST_SLOW   = 60.0;        // s: … and not hired (the Team Lead's sentence about him)
const RS_FIRST_PAUSE  = 10.0;        // s: between two looks of that tick (a long copy from offsite changes the place all the time)
const RS_SERVICES_PAUSE = 60.0;      // s: … once he is set up: between two looks for that, and how long a container must be there or gone to count
const RS_SERVICES_HELD  = 30.0;      // s: … how often a look that waits for the engine's lock or a sleeping disk asks again
const RS_DOCKER_DIR   = '/var/lib/docker/containers';        // a folder per container: its time changes when one comes or goes
const RS_LIBVIRT_SOCK = '/var/run/libvirt/libvirt-sock';     // there while the VM service runs (RAM)
const RS_SHARES_EVERY = 1.0;         // s: how often his tick compares the share files' stamp (officeSharesStamp(), lib/house.php)
const RS_RUN_EVERY    = 30.0;        // s: how often his tick looks whether a backup run ended or the setup was applied (rsRunTick())
const RS_HELD_EVERY   = 5.0;         // s: … and, while his look says the engine's lock is held, whether it is free again (rsRunTick())

define('RS_DATA', DATA_DIR . '/restore');
define('RS_JOB_FILE', DATA_DIR . '/restore-job.json');       // the running (or last) restore, polled by the page (api part "job")
define('RS_SIZES_FILE', DATA_DIR . '/restore-sizes.json');   // sizes measured in the background (api part "sizes")

$GLOBALS['rs'] = ['state' => null, 'du' => ['queue' => [], 'running' => []]];

// his drill (the restore drill, stage 1): functions only, in a file of its own — the agent's desk glob has loaded it already
require_once __DIR__ . '/restore-drill.php';
// across servers (partner offices, stage 3): «At <partner>», «Bring back from <partner>», a new server's pulls — likewise
require_once __DIR__ . '/restore-partner.php';
require_once __DIR__ . '/restore-dataset.php';      // «Make it a dataset of its own…» (1.60.1, asked from Mr. Backupsy's setup)
require_once __DIR__ . '/restore-paths.php';        // 1.72: every share, one path out of Kopia, Kopia's packages as earlier versions
require_once __DIR__ . '/restore-browse.php';       // files and folders at any depth of a moment, local or kept for a partner (matrix gap 4)
require_once __DIR__ . '/restore-libvirt.php';      // all of libvirt.img back from its archive, the VM service off (matrix gap 7)
require_once __DIR__ . '/restore-offsite.php';      // what «Onto a new server» knows of Kopia: from this server's settings or the old one's packages
require_once __DIR__ . '/restore-mounts.php';       // a ZFS snapshot read through a mount of the office's own, never .zfs (the 7.4.0 panic)
require_once __DIR__ . '/restore-targets.php';      // 2.0.0: the backup targets read from themselves, connect for restore only, take over
require_once __DIR__ . '/restore-fill.php';         // a whole share into an empty share, continued after a break; rsync's exit 23 read by name
require_once __DIR__ . '/restore-gap.php';          // 2.0.1: an empty folder in a state that is only the place of what isn't in it (a dataset of its own)
require_once __DIR__ . '/restore-again.php';        // 2.0.1: an app's own Docker networks, and the facts to make a container again that has no template
require_once __DIR__ . '/restore-old.php';          // 2.0.4: what the gone server had that didn't come back, kept beyond this one's own set-up
require_once __DIR__ . '/restore-nextcloud.php';    // 2.0.1: a Nextcloud brought back in maintenance mode, switched off once its container runs
require_once __DIR__ . '/restore-files.php';        // 2.0.0, USB piece F4: a USB disk of plain files read - no Kopia, no password; its states as moments

function rsSizesFile(): string
{
    return $GLOBALS['rs']['sizes_file'] ?? RS_SIZES_FILE;
}

/** Where his restores, the job file and the engine's lock live — tests point them to a temporary folder */
function rsData(): string
{
    return $GLOBALS['rs']['data'] ?? RS_DATA;
}

function rsJobFile(): string
{
    return $GLOBALS['rs']['job_file'] ?? RS_JOB_FILE;
}

function rsUbData(): string
{
    return $GLOBALS['rs']['ub_data'] ?? BACKUP_DATA_DIR;
}

/** The ZFS pools as he last saw them (rsContextZfs: a sleeping pool keeps its list from here); written by his scan only */
function rsKeptFile(): string
{
    return $GLOBALS['rs']['kept_file'] ?? DATA_DIR . '/restore-zfs.json';
}

function rsKeptWrite(array $pools): void
{
    writeAtomic(rsKeptFile(), jsonEncode(['time' => time(), 'pools' => $pools]));
}

desk('restore', [
    'fit'     => fn (): array => rsFit(),
    'start'   => function (): void {
        $GLOBALS['rs']['state'] = readJson(deskFile('restore'));
        rsScan();
        try {
            drillSweep(drillRunning()['id'] ?? null, true);     // what a drill left (a crash, a reboot): gone at every agent start
        } catch (Throwable $e) {
            logLine('Mr. Restori: the drill\'s sweeper: ' . $e->getMessage());
        }
        try {
            rsSnapReadSweep();      // snapshot mounts a killed job or the agent before left (restore-mounts.php)
        } catch (Throwable $e) {
            logLine('Mr. Restori: the snapshot mounts\' sweeper: ' . $e->getMessage());
        }
        try {
            rspRemount();           // what he pulled from a partner: mounted again (read-only) at every agent start
        } catch (Throwable $e) {
            logLine('Mr. Restori: mounting what was pulled: ' . $e->getMessage());
        }
    },
    'tick'    => function (): void {
        rsSharesTick();         // a share changed in Unraid (its cfg on the flash, shares.ini): his state looked at again at once
        rsFirstTick();          // Mr. Backupsy never set up here: packages that come are seen within seconds
        rsServicesTick();       // … set up: the VM service or a container that came or went, seen within seconds too
        rsDockerBackTick();     // his look said Docker was silent and it answers again: his state looked at again at once
        rsRunTick();            // a backup run ended or the setup was applied: his page looks anew when it is opened
        rsDuTick();
        drillTick();
        rspTick();
        rsStaleTick();          // a job of his gone silent: one warning, never more
        rsSnapReadTick();       // snapshot mounts a killed job left: taken down (once a minute, a look at a RAM folder)
        rsSnapReadRelease();    // a look's mounts never kept between rounds
        rstIdleTick();          // a backup target kept open for the next click: let go once nobody asked for RST_KEEP seconds
        rsnTick();              // a Nextcloud brought back in maintenance mode: off once its container runs (nothing open: nothing done)
        rstPlugTick();          // a USB disk of his plugged in or out, mounted or let go: his state looked at anew (review K8)
    },
    'checks'  => fn (): array => array_merge(drillChecks(), rsStaleChecks()),
    'metrics' => fn (): array => drillMetrics(),
    'actions' => [
        'refresh'    => fn (array $r) => ['ok' => true, 'state' => rsDockerBackScan()],      // a click: never the 20 s cache (a Kopia installed just now)
        'versions'   => fn (array $r) => rsVersions(textField($r, 'kind'), textField($r, 'id')),
        'preview'    => fn (array $r) => ['ok' => true, 'preview' => rsPlan($r)],
        'start'      => fn (array $r) => rsStart($r),
        'journal'    => fn (array $r) => rsJournalGet(textField($r, 'id')),
        'kopia_list' => fn (array $r) => rsKopiaList($r),
        // 2.0.0: the backup targets themselves - what is on them (whatever this server's settings say), a USB disk of
        // another server connected for restore only (read-only, his own state - never targets.ini), and taking one over
        'targets_look'      => fn (array $r) => rstLook() + ['state' => rsScan()],
        'target_sources'    => fn (array $r) => rstSources(textField($r, 'target')),
        'target_connect'    => fn (array $r) => rstConnect($r) + ['state' => rsScan()],
        'target_disconnect' => fn (array $r) => rstDisconnect(textField($r, 'target')) + ['state' => rsScan()],
        // ... a disk of plain files (restore-files.php): its units and states as known with nothing mounted (`read`: looked at anew),
        // and such a disk of another server connected for restore - read-only, no password, his own note
        'target_states'     => fn (array $r) => rsfStates($r),
        'files_connect'     => fn (array $r) => rsfConnect($r) + ['state' => rsScan()],
        'files_adopt'       => fn (array $r) => rsfAdopt($r) + ['state' => rsScan()],
        'target_adopt'      => fn (array $r) => rstAdopt($r) + ['state' => rsScan()],
        'target_adopt_own'  => fn (array $r) => rstAdoptOwn($r) + ['state' => rsScan()],          // review W1: a Kopia target after a new USB stick
        'kopia_ls'   => fn (array $r) => rsKopiaLs($r),
        'browse'     => fn (array $r) => rsBrowse($r),
        'versions_kopia' => fn (array $r) => rsVersionsKopia(textField($r, 'kind'), textField($r, 'id')),
        'drill_state' => fn (array $r) => drillState($r),
        'drill_plan'  => fn (array $r) => drillPlan($r),
        'drill_start' => fn (array $r) => drillStart($r),
        'drill_set'   => fn (array $r) => drillSet($r),
        'partner_look' => fn (array $r) => rspWantLook(),
        'old_done'     => fn (array $r) => rsoDone($r),         // a line of the old server's list ticked off, or open again
        'stack_create' => fn (array $r) => rspStackLater(textField($r, 'id'), textField($r, 'name')),   // 1.60.1: «Create the stack now»
        'share_folder' => fn (array $r) => rspShareFolder($r) + ['state' => rsScan()],   // a share off Unraid's list after a put back: its empty folder
    ],
    'jobs'    => ['restore' => fn (array $args) => rsJob($args), 'restore-drill' => fn (array $args) => drillJob($args),
                  'restore-partner-look' => fn (array $args) => rspLookJob($args), 'restore-nextcloud' => fn (array $args) => rsnJob(), 'letgo-asides' => fn (array $args) => officeLetGoAsidesJob(['quiet' => in_array('--quiet', $args, true),
                                                                                       'retry' => in_array('--retry', $args, true)])],
    // let go (agent/lib/letgo.php): everything of his goes (1.99.7, the owner) — his drill's settings (the only schedule he
    // has), his caches and the partners' «look again» mark at once; his set-aside places for good (folders, datasets with
    // their snapshots), what he left beside what he brought back (1.99.8: <x>.aside-/.putback-/.restored-aside-/.before-
    // dataset-<time>, his safety dumps — only what his journals name, exactly so) and then his journals, records and the
    // drill's in the background (lib/leftovers.php: the journals name the places — read first, deleted last), started
    // while his journals are there — not while a restore or a drill runs; what couldn't go is tried again on the Team
    // Lead's round (caretakerLetGoRetry()). What he put back is the user's now
    'letgo'   => [
        'busy'  => fn (): ?string => rsRunningJob() !== null ? 'restore_running' : (drillRunning() !== null ? 'drill_running' : null),
        'clear' => function (): array {
            rstDropIdle();          // a backup target kept open for the next click (its lock, its read-only mount): let go at once
            return letGoDataPaths('restore') && !officeAsidesHired() && !officeAsidesEnded(RS_DATA) ? officeAsidesLetGo() : [];
        },
        'data'  => false,
        'files' => fn (): array => [drillData() . '/settings.json', drillData() . '/auto.json', DATA_DIR . '/restore-zfs.json',
                                    DATA_DIR . '/restore-sizes.json', RUN_DIR . '/restore-partner.want'],
    ],
]);

// ===================================================================== the server, once per look

/**
 * What every look needs: the file system of each pool and disk, the ZFS datasets with their
 * mountpoints and snapshots (the awake pools only — rsContextZfs(); $zfs false: not asked, for a look at one named
 * snapshot), which disks sleep, the engine's settings.
 */
function rsContext(array $settings, bool $zfs = true): array
{
    $fs = $GLOBALS['rs']['fs'] ?? null;             // tests name the bases themselves
    if ($fs === null) {
        $fs = [];
        foreach (mountTable() as $m) {
            if (preg_match('#^/mnt/([^/]+)$#', $m['mount'], $x) && !in_array($x[1], RS_NOT_BASES, true)) {
                $fs[$x[1]] = $m['fs'];
            }
        }
    }
    $ctx = [
        'fs'        => $fs,
        'zfs'       => [],                      // mountpoint => dataset (the awake pools)
        'snaps'     => [],                      // dataset => [{name, time}] oldest first (the awake pools)
        'zfs_kept'  => [],                      // pool => what he last saw of it (looked, mounts, snaps) — the sleeping ones from his file (rsKeptFile)
        'pools_asleep' => [],                   // pool => when he last looked at it (null: never since the agent started)
        'asleep'    => sleepingDisks(),
        'prefixes'  => backupSnapPrefixes(backupSetting($settings, 'general', 'snap_prefix')),   // the engine's, old names too
        'btrfs_dir' => (string) backupSetting($settings, 'general', 'btrfs_snap_dir', '.btrfs-snap'),
        'settings'  => $settings,
        'cfg'       => [],
        'mnt'       => '/mnt',                  // where the pools and disks are mounted (tests: a temporary folder)
        'user'      => '/mnt/user',             // the user shares (shfs): where restores go, so Unraid places them
        'disks'     => readCfg(RS_DISKS_INI, true),
        'shares_ini' => readCfg(RS_SHARES_INI, true) ?: null,   // null: unknown (then the flash and the folders tell)
        'old_shares' => null,                   // <backup place>/server/shares: the shares' settings as the last run found them
        'now'       => [],                      // rsShareNow() per share, once per look
    ];
    if ($zfs) {
        rsContextZfs($ctx);
    }
    return $ctx;
}

/**
 * The ZFS datasets (mountpoint => dataset) and snapshots (dataset => [{name, time}], oldest first) of the ZFS
 * pools and array disks under /mnt — the AWAKE ones only: `zfs list … -r <pool>` (a pool sleeps when any of its
 * disks does, `poolsBySleep()`). A sleeping pool is never asked — whether zfs would read its disks depends on
 * what the ARC still holds, and the office never risks waking one. What he last saw of it stays in a file of his
 * own (rsKeptFile(), written by his scan: per pool `looked`, `mounts`, `snaps`), apart from the live lists: rsLocate() names a sleeping
 * place's dataset and how many snapshots held it then, never a path into it (a restore from it needs «wake»).
 * $pools: only these — after rsWake() the woken ones, listed fresh into the live lists.
 */
function rsContextZfs(array &$ctx, ?array $pools = null): void
{
    $zfs = $GLOBALS['rs']['zfs_bin'] ?? (bin('zfs') ? 'zfs' : null);
    $names = $pools ?? array_keys(array_filter($ctx['fs'], fn ($t) => $t === 'zfs'));
    if ($zfs === null || !$names) {
        return;
    }
    $split = poolsBySleep($names, $ctx['asleep'] ?? []);
    if ($split['awake']) {
        $r = runAll([
            'ds'    => [$zfs, 'list', '-H', '-o', 'name,mountpoint', '-t', 'filesystem', '-r', ...$split['awake']],
            'snaps' => [$zfs, 'list', '-Hp', '-t', 'snapshot', '-o', 'name,creation', '-s', 'creation', '-r', ...$split['awake']],
        ], 60);
        $now = time();
        $fresh = [];
        foreach ($split['awake'] as $p) {
            $fresh[$p] = ['looked' => $now, 'mounts' => [], 'snaps' => [], 'held' => []];
            unset($ctx['pools_asleep'][$p]);
        }
        foreach (rows($r['ds'][1]) as $f) {
            if (count($f) >= 2 && str_starts_with($f[1], '/mnt/')) {
                $mp = rtrim($f[1], '/');
                $ctx['zfs'][$mp] = $f[0];
                $pool = explode('/', $f[0])[0];
                if (isset($fresh[$pool])) {
                    $fresh[$pool]['mounts'][$mp] = $f[0];
                }
            }
        }
        foreach (rows($r['snaps'][1]) as $f) {
            if (count($f) >= 2 && str_contains($f[0], '@')) {
                [$ds, $name] = explode('@', $f[0], 2);
                $ctx['snaps'][$ds][] = ['name' => $name, 'time' => num($f[1])];
                $pool = explode('/', $ds)[0];
                if (isset($fresh[$pool])) {
                    $fresh[$pool]['snaps'][$ds][] = [$name, num($f[1])];
                }
            }
        }
        foreach ($fresh as $p => $v) {
            $ctx['zfs_kept'][$p] = $v;
        }
    }
    // the sleeping ones: as last seen, from his own file (rsKeptFile) — only in the shape he writes
    $kept = (array) ((readJson(rsKeptFile()) ?? [])['pools'] ?? []);
    foreach ($split['asleep'] as $p) {
        $k = is_array($kept[$p] ?? null) ? $kept[$p] : [];
        $v = ['looked' => is_int($k['looked'] ?? null) && $k['looked'] > 0 ? $k['looked'] : null, 'mounts' => [], 'snaps' => [], 'held' => []];
        foreach ((array) ($k['mounts'] ?? []) as $mp => $ds) {
            if (is_string($mp) && is_string($ds) && str_starts_with($mp, '/mnt/') && (str_starts_with($ds, "$p/") || $ds === $p)) {
                $v['mounts'][$mp] = $ds;
            }
        }
        foreach ((array) ($k['snaps'] ?? []) as $ds => $list) {
            if (is_string($ds) && (str_starts_with($ds, "$p/") || $ds === $p)) {
                foreach ((array) $list as $x) {
                    if (is_array($x) && is_string($x[0] ?? null) && is_int($x[1] ?? null)) {
                        $v['snaps'][$ds][] = [$x[0], $x[1]];
                    }
                }
            }
        }
        // per folder he located then: how many of its snapshots held it, the newest's time (W4-1; an older file has none)
        foreach ((array) ($k['held'] ?? []) as $live => $x) {
            if (is_string($live) && str_starts_with($live, '/') && is_array($x) && count($x) === 2 && is_int($x[0] ?? null) && (is_int($x[1]) || $x[1] === null)) {
                $v['held'][$live] = [$x[0], $x[1]];
            }
        }
        $ctx['zfs_kept'][$p] = $v;
        $ctx['pools_asleep'][$p] = $v['looked'];
    }
}

/**
 * What he last saw of a path on a sleeping ZFS pool (rsContextZfs: his state, never a look now): the dataset
 * holding it then, how many of its snapshots held the path and the newest one's time, and when that was — the count
 * his look then wrote for the path (`held`), or the dataset's when the path is the dataset's own top (every snapshot
 * of it holds that). Null when he never looked at the pool since the agent started, or never at this path inside a
 * dataset (W4-1: a dataset's snapshots are not the folder's — then the page says «asleep» alone, not looked).
 *
 * @return array{dataset: ?string, count: int, newest: ?int, looked: int}|null
 */
function rsKeptLook(string $live, string $base, array $ctx): ?array
{
    $k = $ctx['zfs_kept'][$base] ?? null;
    if (!is_array($k) || !is_int($k['looked'] ?? null)) {
        return null;
    }
    $best = null;
    foreach ($k['mounts'] as $mp => $ds) {
        if (under($live, (string) $mp) && ($best === null || strlen((string) $mp) > strlen($best))) {
            $best = (string) $mp;
        }
    }
    $ds = $best !== null ? (string) $k['mounts'][$best] : null;
    if (isset($k['held'][$live])) {
        return ['dataset' => $ds, 'count' => $k['held'][$live][0], 'newest' => $k['held'][$live][1], 'looked' => $k['looked']];
    }
    if ($ds !== null && $best !== $live) {
        return null;
    }
    $times = $ds !== null ? array_map(fn ($s) => $s[1], (array) ($k['snaps'][$ds] ?? [])) : [];
    return ['dataset' => $ds, 'count' => count($times), 'newest' => $times ? max($times) : null, 'looked' => $k['looked']];
}

/**
 * A share's settings as Unraid's cfg keeps them, in words the page can show: primary and secondary storage (a pool's
 * name or "array"), which way the mover goes, allocation, split level, minimum free space, disks, exports — and which of
 * the named pools this server doesn't have. Values are only taken in a plain shape (the cfg may come from a package).
 */
function rsShareSettings(array $cfg, array $ctx): array
{
    $word = fn (string $k, string $re = '/^[\w.-]{1,64}$/D'): string => preg_match($re, (string) ($cfg[$k] ?? '')) ? (string) ($cfg[$k] ?? '') : '';
    $p1 = $word('shareCachePool') ?: 'cache';
    $p2 = $word('shareCachePool2') ?: 'array';
    [$primary, $secondary, $mover] = match ($word('shareUseCache')) {
        'only'   => [$p1, null, null],
        'yes'    => [$p1, $p2, 'to_secondary'],
        'prefer' => [$p1, $p2, 'to_primary'],
        default  => ['array', null, null],
    };
    $list = fn (string $k): array => array_values(array_filter(array_map('trim', explode(',', $word($k, '/^[\w.,\s-]{0,400}$/D'))), fn ($x) => $x !== ''));
    $split = $word('shareSplitLevel', '/^\d{0,2}$/D');
    $floor = $word('shareFloor', '/^\d{1,15}$/D');
    return [
        'primary'   => $primary,
        'secondary' => $secondary,
        'mover'     => $mover,
        'allocator' => $word('shareAllocator') ?: 'highwater',
        'split'     => $split === '' ? 'any' : ($split === '0' ? 'manual' : $split),
        'floor'     => $floor !== '' ? (int) $floor * 1024 : null,          // Unraid keeps KB
        'include'   => $list('shareInclude'),
        'exclude'   => $list('shareExclude'),
        'smb'       => ['e' => 'yes', 'eh' => 'hidden'][$word('shareExport')] ?? 'no',
        'security'  => in_array($word('shareSecurity'), ['public', 'secure', 'private'], true) ? $word('shareSecurity') : 'public',
        'nfs'       => $word('shareExportNFS') === 'e' ? 'yes' : 'no',
        'missing_pools' => array_values(array_filter([$primary, $secondary], fn ($p) => $p !== null && $p !== 'array' && !isset($ctx['fs'][$p]))),
    ];
}

/** A share's settings as the last backup run found them (the package's server/shares/<share>.cfg), or null */
function rsShareOld(string $share, array $ctx): ?array
{
    $dir = $ctx['old_shares'] ?? null;
    if (!is_string($dir) || !preg_match(RS_SHARE_NAME, $share)) {
        return null;
    }
    $file = "$dir/$share.cfg";
    clearstatcache(true, $file);
    if (!is_file($file) || is_link($file) || (int) @filesize($file) > 65536) {
        return null;
    }
    return rsShareSettings(readCfg($file), $ctx);
}

/** Does a folder hold anything (Ms. Dustdevil's storeroom doesn't count, nor what $skip says)? Read only until the first entry */
function rsDirHasEntries(string $dir, ?callable $skip = null): bool
{
    $h = is_dir($dir) ? @opendir($dir) : false;
    if (!$h) {
        return false;
    }
    try {
        while (($n = readdir($h)) !== false) {
            if ($n !== '.' && $n !== '..' && $n !== '.zfs' && $n !== RS_STOREROOM && $n !== OFFICE_STOREROOM_OLD      // .zfs: a snapshot folder made visible
                && !rsSubvolGap("$dir/$n") && !($skip && $skip($n, "$dir/$n"))) {
                return true;
            }
        }
        return false;
    } finally {
        closedir($h);
    }
}

/**
 * A share whose name ZFS refuses (an umlaut, a slash …), its first storage a ZFS pool, no folder there yet (F8): Unraid makes
 * a dataset at the first write, ZFS says no, and every write into the share fails. The blocker with the way out: a plain
 * folder of that name, made once by hand - Unraid writes into it from then on. Null: no such case.
 */
function rsZfsName(string $share, ?array $space, array $ctx): ?array
{
    $pool = (string) ($space['primary'] ?? '');
    $path = ($ctx['mnt'] ?? '/mnt') . "/$pool/$share";
    if ($pool === '' || ($ctx['fs'][$pool] ?? '') !== 'zfs' || preg_match('/^[A-Za-z0-9_.: -]+$/D', $share) || file_exists($path) || is_link($path)) {
        return null;
    }
    $q = shellQuote("/mnt/$pool/$share");
    return ['key' => 'restore_share_zfs_name', 'params' => ['share' => $share, 'pool' => $pool, 'command' => "mkdir -m 777 $q && chown nobody:users $q"]];
}

/**
 * Is a share there, and does it hold anything — from emhttp's list of shares and a look at the top folder on
 * each of its awake pools and disks (never through /mnt/user, never on a sleeping disk):
 *   data | empty | missing | unknown (nothing on the awake parts, but some sleep).
 * A missing one carries its settings from the package, as information: Mr. Restori never creates a share.
 */
function rsShareNow(string $share, array &$ctx): array
{
    if (isset($ctx['now'][$share])) {
        return $ctx['now'][$share];
    }
    $mnt = $ctx['mnt'] ?? '/mnt';
    $ini = $ctx['shares_ini'] ?? null;
    if (is_array($ini)) {
        $exists = isset($ini[$share]);
        // not on Unraid's list yet (up to five minutes, a share just swapped in: F13): its settings and its folder are there
        if (!$exists && preg_match(RS_SHARE_NAME, $share) && is_file(rspSharesCfgDir() . "/$share.cfg")) {
            foreach (array_keys($ctx['fs']) as $base) {
                $exists = $exists || (!baseAsleep((string) $base, $ctx['asleep'] ?? []) && is_dir("$mnt/$base/$share"));
            }
        }
    } else {
        $exists = is_file("/boot/config/shares/$share.cfg");
        foreach (array_keys($ctx['fs']) as $base) {
            $exists = $exists || (!baseAsleep((string) $base, $ctx['asleep'] ?? []) && is_dir("$mnt/$base/$share"));
        }
    }
    $out = ['share' => $share, 'state' => 'missing', 'exclusive' => ($ini[$share]['exclusive'] ?? '') === 'yes', 'asleep' => [], 'old' => null, 'old_known' => false];
    if (!$exists) {
        $out['old'] = rsShareOld($share, $ctx);
        $out['old_known'] = is_string($ctx['old_shares'] ?? null);
        return $ctx['now'][$share] = $out;
    }
    $data = false;
    foreach (rsShareBases($share, $ctx) as $base) {
        if (baseAsleep($base, $ctx['asleep'] ?? [])) {
            $out['asleep'][] = $base;
        } elseif (!$data && rsDirHasEntries("$mnt/$base/$share")) {
            $data = true;
        }
    }
    $out['state'] = $data ? 'data' : ($out['asleep'] ? 'unknown' : 'empty');
    return $ctx['now'][$share] = $out;
}

/**
 * Where Unraid puts something new in a share, and how much room is there: its primary storage, then the
 * secondary one (an exclusive share: its pool only) — the free space emhttp keeps per pool and disk
 * (disks.ini, no disk touched), less the share's minimum free space. Bytes, null when not known. A share without a
 * settings file on the flash (a folder made by hand, as for a name ⟦Add Share⟧ refuses): where shares.ini says it lies -
 * else the plan spoke of the array while the share was on a pool (2026-12-16).
 */
function rsShareSpace(string $share, array &$ctx): array
{
    $cfg = rsShareCfg($share, $ctx);
    foreach ($cfg ? [] : (array) ($ctx['shares_ini'][$share] ?? []) as $k => $v) {
        if (in_array($k, ['useCache', 'cachePool', 'cachePool2', 'floor', 'include', 'exclude'], true)) {
            $cfg['share' . ucfirst($k)] = $v;
        }
    }
    $set = rsShareSettings($cfg, $ctx);
    $now = rsShareNow($share, $ctx);
    $free = fn (string $name): ?int => ($d = rsShareFrees($name, $set, $ctx)) ? array_sum($d) : null;
    $secondary = $now['exclusive'] ? null : $set['secondary'];
    $a1 = $free($set['primary']);
    $a2 = $secondary !== null ? $free($secondary) : null;
    return ['primary' => $set['primary'], 'secondary' => $secondary, 'primary_free' => $a1, 'secondary_free' => $a2,
            'free' => $a1 === null && $a2 === null ? null : (int) ($a1 ?? 0) + (int) ($a2 ?? 0)];
}

/** The room a share has on a pool — or on each array disk it may use («array») —, less its minimum free space: name => bytes */
function rsShareFrees(string $name, array $set, array $ctx): array
{
    $names = [$name];
    if ($name === 'array') {
        $names = [];
        foreach ($ctx['disks'] ?? [] as $sec => $d) {
            $n = (string) ($d['name'] ?? $sec);
            if (preg_match('/^disk\d+$/D', $n) && (!$set['include'] || in_array($n, $set['include'], true)) && !in_array($n, $set['exclude'], true)) {
                $names[] = $n;
            }
        }
    }
    $out = [];
    foreach ($names as $n) {
        $kb = $ctx['disks'][$n]['fsFree'] ?? null;
        if (is_string($kb) && ctype_digit($kb)) {
            $out[$n] = max(0, (int) $kb * 1024 - ($set['floor'] ?? 0));
        }
    }
    return $out;
}

/** Unraid's settings of a share (on the flash) */
function rsShareCfg(string $share, array &$ctx): array
{
    if (!preg_match('/^[\w .-]+$/uD', $share)) {
        return [];
    }
    return $ctx['cfg'][$share] ??= readCfg("/boot/config/shares/$share.cfg");
}

/**
 * The pools and disks a share may lie on: its pools, the array disks it may use (Unraid's share
 * config), and what the engine noted at the setup — looked up, never read from the disks. The
 * primary storage first: shfs shows its copy when a name lies on two of them, and so does a restore.
 */
function rsShareBases(string $share, array &$ctx): array
{
    $bases = [];
    $cfg = rsShareCfg($share, $ctx);
    foreach (['shareCachePool', 'shareCachePool2'] as $k) {
        if (($cfg[$k] ?? '') !== '' && ($cfg['shareUseCache'] ?? 'no') !== 'no') {
            $bases[] = $cfg[$k];
        }
    }
    // the array: primary storage (no cache) or secondary — not when the share is pool only or its secondary is a pool
    $use = $cfg['shareUseCache'] ?? 'no';
    if (!$cfg || $use === 'no' || (in_array($use, ['yes', 'prefer'], true) && ($cfg['shareCachePool2'] ?? '') === '')) {
        $include = array_filter(array_map('trim', explode(',', (string) ($cfg['shareInclude'] ?? ''))));
        $exclude = array_filter(array_map('trim', explode(',', (string) ($cfg['shareExclude'] ?? ''))));
        $disks = $include ?: array_filter(array_keys($ctx['fs']), fn ($d) => preg_match('/^disk\d+$/', (string) $d));
        $bases = array_merge($bases, array_diff($disks, $exclude));
    }
    $bases = array_merge($bases, array_filter(array_map('trim', explode(',', (string) backupSetting($ctx['settings'], "share|$share", 'locations', '')))));
    return array_values(array_unique(array_filter($bases, fn ($b) => isset($ctx['fs'][$b]))));
}

/**
 * Wakes sleeping pools and disks — only ever because the user ticked «wake»: one block read straight from each of
 * their disks (a pool: all of them, cache, cache2 …), in parallel, waiting until each answers (≤ RS_WAKE_TIMEOUT s),
 * the way the other desks wake disks. Unraid's bookkeeping lags behind: the disks that answered are marked awake in
 * $ctx['asleep']; one that didn't stays asleep. A base without a known device is left to the read that follows.
 *
 * @return array{woken: list<string>, failed: list<string>}  the bases
 */
function rsWake(array $bases, array &$ctx): array
{
    $out = ['woken' => [], 'failed' => []];
    $disksOf = [];
    $commands = [];
    foreach ($bases as $base) {
        $base = (string) $base;
        $disksOf[$base] = [];
        foreach ($ctx['disks'] ?? [] as $sec => $d) {
            $name = (string) ($d['name'] ?? $sec);
            $mine = preg_match('/^disk\d+$/D', $base) ? $name === $base : (bool) preg_match('/^' . preg_quote($base, '/') . '\d*$/D', $name);
            $dev = (string) ($d['device'] ?? '');
            if ($mine && preg_match('/^[a-z0-9]{1,32}$/D', $dev) && file_exists("/dev/$dev")) {
                $disksOf[$base][] = $name;
                $commands[$name] = ['dd', "if=/dev/$dev", 'of=/dev/null', 'bs=4096', 'count=1', 'iflag=direct'];
            }
        }
    }
    $results = !$commands ? [] : (isset($GLOBALS['rs']['wake_run']) ? ($GLOBALS['rs']['wake_run'])($commands) : runAll($commands, RS_WAKE_TIMEOUT));
    foreach ($disksOf as $base => $disks) {
        $ok = !array_filter($disks, fn ($n) => ($results[$n][0] ?? 1) !== 0);
        $out[$ok ? 'woken' : 'failed'][] = $base;
        if ($ok) {
            foreach (array_keys($ctx['asleep'] ?? []) as $n) {
                if ($n === $base || (!preg_match('/^disk\d+$/D', $base) && preg_match('/^' . preg_quote($base, '/') . '\d*$/D', (string) $n))) {
                    $ctx['asleep'][$n] = false;
                }
            }
        }
    }
    if ($commands && !isset($GLOBALS['rs']['wake_run'])) {
        logLine('Mr. Restori woke ' . implode(', ', $bases) . ' («wake» ticked) to read its snapshots'
            . ($out['failed'] ? ' — did not answer: ' . implode(', ', $out['failed']) : ''));
    }
    return $out;
}

/** A path under /mnt as [share, rel] (/mnt/user/<share>/<rel> or /mnt/<pool or disk>/<share>/<rel>), null otherwise */
function rsSharePath(string $path, array $ctx): ?array
{
    if (!preg_match('#^/mnt/([^/]+)/([^/]+)(?:/(.*))?$#', rtrim($path, '/'), $m)) {
        return null;
    }
    if (!in_array($m[1], ['user', 'user0'], true) && !isset($ctx['fs'][$m[1]])) {
        return null;
    }
    $rel = trim($m[3] ?? '', '/');
    if ($m[2] === '' || $m[2][0] === '.' || str_contains("/$rel/", '/../') || str_contains("/$rel/", '/./')) {
        return null;
    }
    return [$m[2], $rel, in_array($m[1], ['user', 'user0'], true) ? null : $m[1]];
}

/**
 * As rsSharePath(), for a path out of another server's package ($ctx old_bases): a pool that server had and this one
 * doesn't is a pool all the same - without it an app bound to /mnt/<pool>/appdata/<app> would seem to keep no data. The
 * fourth value names that pool. Only to say where the data belongs, never to write there.
 *
 * @return array{0: string, 1: string, 2: ?string, 3?: string}|null
 */
function rsOldSharePath(string $path, array $ctx): ?array
{
    $sp = rsSharePath($path, $ctx);
    if ($sp || empty($ctx['old_bases']) || !preg_match('#^/mnt/([A-Za-z][\w.-]{0,62})/#D', $path, $m) || in_array($m[1], RS_NOT_BASES, true)) {
        return $sp;
    }
    $sp = rsSharePath($path, ['fs' => [$m[1] => '']]);
    return $sp ? [$sp[0], $sp[1], null, $m[1]] : null;
}

/**
 * Where a share path really lies and which local snapshots hold it: per pool or disk the live
 * path (/mnt/<base>/<share>/<rel>), whether it is there, and its snapshots, newest first. ZFS:
 * the dataset holding it (a folder may be a dataset of its own; datasets inside it are named —
 * a copy from the parent's snapshot would miss them); btrfs: the disk's snapshot folders that
 * hold it. A sleeping base is named, never looked into.
 */
function rsLocate(string $path, array &$ctx, bool $snaps = true): array
{
    $sp = rsSharePath($path, $ctx);
    if (!$sp) {
        return [];
    }
    $places = rsLocateIn($sp, $ctx, $snaps);
    rsHoldsFlush();
    rsSnapReadRelease();            // the looks' mounts of the office's own (rsHoldsIn) taken down again
    return $places;
}

/**
 * rsLocate()'s look; $snaps false: the places only (where it lies, its dataset, datasets inside) — no snapshot touched
 * (review 1.81.0, S2: a pick's guard and swap look need only the places)
 */
function rsLocateIn(array $sp, array &$ctx, bool $snaps): array
{
    [$share, $rel, $only] = $sp;
    $mnt = $ctx['mnt'] ?? '/mnt';
    $bases = $only !== null ? [$only] : rsShareBases($share, $ctx);
    $places = [];
    foreach ($bases as $base) {
        $live = "$mnt/$base/$share" . ($rel !== '' ? "/$rel" : '');
        $p = ['base' => $base, 'fs' => $ctx['fs'][$base] ?? '', 'live' => $live, 'asleep' => baseAsleep($base, $ctx['asleep']),
              'exists' => false, 'dataset' => null, 'own_dataset' => false, 'inner' => [], 'snaps' => [], 'gaps' => [], 'gap_times' => []];
        if ($p['asleep']) {
            // never looked into now — on ZFS what he last saw of it (his state): the dataset, its snapshots then, as of when
            $p['kept'] = $p['fs'] === 'zfs' ? rsKeptLook($live, $base, $ctx) : null;
            $places[] = $p;
            continue;
        }
        clearstatcache(true, $live);
        $p['exists'] = file_exists($live) || is_link($live);
        if (!$p['exists'] && !is_dir("$mnt/$base/$share")) {
            continue;                                   // the share doesn't lie there at all
        }
        if ($p['fs'] === 'zfs') {
            $best = null;
            foreach ($ctx['zfs'] as $mp => $ds) {
                if (under($live, $mp) && ($best === null || strlen($mp) > strlen($best))) {
                    $best = $mp;
                }
            }
            if ($best !== null) {
                $ds = $ctx['zfs'][$best];
                $p['dataset'] = $ds;
                $p['own_dataset'] = $best === $live;
                foreach ($ctx['zfs'] as $mp => $child) {
                    if ($mp !== $live && under($mp, $live)) {
                        $p['inner'][] = $child;
                    }
                }
                // a snapshot counts for the folder only when it holds it (W4-1: a share on two pools, the folder on one —
                // the other pool's snapshots were counted for it): the dataset's own top always, a folder inside it looked
                // into (the pool is awake: a sleeping one never comes here), the newest RS_SNAPS_LOOK at most — each
                // answer remembered, so a snapshot is touched once (S2); never through a link inside the snapshot (S1)
                $inside = substr($live, strlen($best));
                // … and never one where it is only the empty place of a dataset of its own (rsGapWhy(): 2.0.1, F18). Whether it
                // was empty is known from the same look; for one remembered before that it is asked only from the newest on
                $path = "/mnt/user/$share/$rel";
                $ask = true;
                foreach ($snaps ? array_slice(array_reverse($ctx['snaps'][$ds] ?? []), 0, $inside === '' ? null : RS_SNAPS_LOOK) : [] as $s) {
                    $top = "$best/.zfs/snapshot/{$s['name']}";
                    $in = $top . $inside;
                    if ($inside !== '' && !rsHoldsIn("$ds@{$s['name']}|$in", $top, $in)) {
                        continue;
                    }
                    $ask = $inside !== '' && rsHeldEmpty("$ds@{$s['name']}|$in", $top, $in, $ask || isset($ctx['vm_dirs'][$path]));
                    $why = $ask ? rsGapWhy($ctx, $path, ['ds' => $ds, 'name' => (string) $s['name'], 'inside' => $inside],
                        rsGapRun($ctx, ['snap' => "$ds@{$s['name']}", 'name' => $s['name'], 'path' => $in, 'top' => $top])) : null;
                    if ($why !== null) {
                        $key = rsMomentKey(['name' => $s['name'], 'ours' => backupIsEngineSnap($s['name'], $ctx['prefixes'])]);
                        $p['gaps'][$key] = $why;
                        $p['gap_times'][$key] = (int) $s['time'];
                        continue;
                    }
                    $p['snaps'][] = ['id' => "$ds@{$s['name']}", 'name' => $s['name'], 'time' => $s['time'],
                                     'path' => $in, 'top' => $top, 'ours' => backupIsEngineSnap($s['name'], $ctx['prefixes'])];
                    if (count($p['snaps']) >= RS_SNAPS_MAX) {
                        break;
                    }
                }
            }
            // a dataset of its own he put aside (<folder>.aside-<time>, zfs rename) took its snapshots along: still
            // offered for this folder, as what they are — found by their mountpoint next to it. Only those taken
            // before it went aside: later ones (a backup run snapshots it too) hold the leftover, not the folder
            $aside = [];
            foreach ($snaps ? $ctx['zfs'] : [] as $mp => $ads) {
                if (preg_match('/^' . preg_quote($live, '/') . '\.aside-(\d{8}-\d{6})$/D', (string) $mp, $am)) {
                    $asideAt = DateTimeImmutable::createFromFormat('!Ymd-His', $am[1]);
                    foreach (array_reverse($ctx['snaps'][$ads] ?? []) as $s) {
                        if ($asideAt && $s['time'] > $asideAt->getTimestamp()) {
                            continue;
                        }
                        $aside[] = ['id' => "$ads@{$s['name']}", 'name' => $s['name'], 'time' => $s['time'], 'path' => "$mp/.zfs/snapshot/{$s['name']}",
                                    'top' => "$mp/.zfs/snapshot/{$s['name']}", 'ours' => backupIsEngineSnap($s['name'], $ctx['prefixes']), 'aside' => (string) $mp];
                    }
                }
            }
            if ($aside) {
                $p['snaps'] = array_merge($p['snaps'], $aside);
                // newest first; at the same time the folder's own snapshot before the one of the folder put aside
                usort($p['snaps'], fn ($a, $b) => [$b['time'], isset($a['aside'])] <=> [$a['time'], isset($b['aside'])]);
                $p['snaps'] = array_slice($p['snaps'], 0, RS_SNAPS_MAX);
            }
        } elseif ($p['fs'] === 'btrfs') {
            // a snapshot of the whole disk: it counts for the folder when the folder is in it (W4-1; the share's folder alone
            // is not enough — a folder of the share made after the moment, or lying on another disk then, isn't in it)
            $dir = "$mnt/$base/" . $ctx['btrfs_dir'];
            $names = $snaps ? array_filter(@scandir($dir, SCANDIR_SORT_DESCENDING) ?: [], fn ($n) => $n[0] !== '.') : [];
            foreach (array_slice(array_values($names), 0, RS_SNAPS_LOOK) as $n) {
                $in = "$dir/$n/$share" . ($rel !== '' ? "/$rel" : '');
                // the share's folder in the moment no link, nothing on the way to the folder either (S1)
                if (!is_dir("$dir/$n/$share") || rsLinkBelow("$dir/$n", "$dir/$n/$share") || ($rel !== '' && !rsHoldsIn(null, "$dir/$n", $in))) {
                    continue;
                }
                $t = preg_match('/(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)/', $n, $z)
                    ? (int) mktime((int) $z[4], (int) $z[5], 0, (int) $z[2], (int) $z[3], (int) $z[1]) : (int) @filemtime("$dir/$n");
                $p['snaps'][] = ['id' => "$base:$n", 'name' => $n, 'time' => $t, 'path' => $in, 'top' => "$dir/$n", 'ours' => backupIsEngineSnap($n, $ctx['prefixes'], 'btrfs')];
                if (count($p['snaps']) >= RS_SNAPS_MAX) {
                    break;
                }
            }
            usort($p['snaps'], fn ($a, $b) => $b['time'] <=> $a['time']);
        }
        if ($p['fs'] === 'zfs' && $p['dataset'] !== null && isset($ctx['zfs_kept'][$base])) {
            // what held it, for the look while the pool sleeps (rsKeptLook; written with his scan's file)
            $ctx['zfs_kept'][$base]['held'][$live] = [count($p['snaps']), $p['snaps'] ? max(array_column($p['snaps'], 'time')) : null];
        }
        $places[] = $p;
    }
    // a VM's empty folder on one pool or disk while the same moment has its disk on another: nothing is missing (the review, R11)
    foreach ($places as $i => $p) {
        foreach (array_keys($p['gaps'], 'vm', true) as $key) {
            foreach ($places as $o) {
                if (in_array((string) $key, array_map('rsMomentKey', $o['snaps']), true)) {
                    unset($places[$i]['gaps'][$key]);
                }
            }
        }
        // … nor is an empty folder left on one pool while the dataset itself lives on another: its snapshots are all there (second look, B)
        if (array_filter($places, fn ($o) => $o['own_dataset'] || isset($ctx['zfs_kept'][$o['base']]['mounts'][$o['live']]))) {
            $places[$i]['gaps'] = array_filter($places[$i]['gaps'], fn ($why) => $why !== 'dataset');
        }
    }
    return $places;
}

/**
 * Is a path in a snapshot there (a file, a folder, a link)? $real: where it is read (a ZFS snapshot under a mount of the
 * office's own, rsSnapReal()); $path the place as his lists name it (tests: the looks counted by it)
 */
function rsHolds(string $path, ?string $real = null): bool
{
    if (isset($GLOBALS['rs']['holds_look'])) {
        return ($GLOBALS['rs']['holds_look'])($path);          // tests: the looks counted
    }
    $real ??= $path;
    clearstatcache(true, $real);
    return rsThere($real);
}

/** Is something there to bring back: a file, a folder, a link — never the empty place of a btrfs subvolume (rsSubvolGap()) */
function rsThere(string $real): bool
{
    return (file_exists($real) || is_link($real)) && !rsSubvolGap($real);
}

/**
 * The place of a btrfs subvolume in a snapshot of what lies around it: an empty folder, what was in it is not in the
 * snapshot. btrfs gives such a folder the inode number 2, which no other folder has there (an ordinary one starts at 257,
 * a subvolume is 256). Only on btrfs: elsewhere the number means nothing (on ZFS a dataset's first folder has it). Unraid
 * makes the folder of a new VM such a subvolume (engine 2.86.3: state/unheld.json).
 */
function rsSubvolGap(string $real): bool
{
    $st = @lstat($real);
    if ($st === false || ($st['mode'] & 0170000) !== 0040000) {
        return false;
    }
    $ino = isset($GLOBALS['rs']['inode']) ? ($GLOBALS['rs']['inode'])($real, $st['ino']) : $st['ino'];      // tests: no btrfs there
    return $ino === 2 && count(@scandir($real) ?: []) === 2 && rsOnBtrfs($real);
}

/** Does a path lie on btrfs? The kernel's answer for the path itself; no answer: no */
function rsOnBtrfs(string $path): bool
{
    if (isset($GLOBALS['rs']['fs_type'])) {
        return ($GLOBALS['rs']['fs_type'])($path) === 'btrfs';      // tests: no btrfs there
    }
    [$exit, $type] = run(['stat', '-f', '-c', '%t', '--', $path], 15);
    return $exit === 0 && trim((string) $type) === '9123683e';
}

/**
 * Does a moment hold a path (rsHolds()), with no link on the way to it inside the moment (from the snapshot's top $top
 * down to the path's folder — review 1.81.0, S1: the way to a folder inside a dataset was never lstat'ed)? A ZFS
 * snapshot never changes, so the answer is remembered per snapshot and path ($key: <dataset>@<snapshot>|<the path>,
 * data/restore/holds.json — additive, read with a default): every snapshot is touched once (S2: every look into
 * .zfs/snapshot/<name>/… automounts it; the look goes through a mount of the office's own instead, rsSnapReal()). $key null: looked at,
 * not remembered (btrfs: a folder, no automount).
 */
function rsHoldsIn(?string $key, string $top, string $path): bool
{
    $holds = &rsHoldsMemo();
    if ($key !== null && is_bool($holds['holds'][$key] ?? null)) {
        return $holds['holds'][$key];
    }
    // a ZFS snapshot looked into through a read-only mount of the office's own, never its automount (restore-mounts.php:
    // a look at a renamed snapshot through .zfs panicked Unraid 7.4.0); a btrfs moment's folder as it is
    [$realTop, $real] = [$top, $path];
    if (!isset($GLOBALS['rs']['holds_look']) && under($path, $top)) {
        $realTop = rsSnapReal($top);
        if ($realTop === null) {
            return false;               // can't be looked into now (its pool asleep, the snapshot gone): no answer remembered
        }
        $real = $realTop . substr($path, strlen($top));
    }
    $v = rsHolds($path, $real) && !rsLinkBelow($realTop, dirname($real));
    $empty = $v && rsEmptyPlace($real);
    if ($realTop !== $top) {
        rsSnapReadRelease();            // one snapshot mounted at a time: a look of up to RS_SNAPS_LOOK of them never piles up
    }
    // remembered for good, so only what is certain: a «no» only while the snapshot itself can be read
    if ($key !== null && ($v || isset($GLOBALS['rs']['holds_look']) || is_readable($realTop))) {
        $holds['holds'][$key] = $v;
        if ($v && !isset($GLOBALS['rs']['holds_look'])) {
            $holds['holds']["$key|empty"] = $empty;
        }
        $holds['dirty'] = true;
    }
    return $v;
}

/**
 * Was a folder a snapshot holds (rsHoldsIn() said so) empty there? Remembered with that answer; one remembered by an older
 * version doesn't say: looked at again when $look, else false
 */
function rsHeldEmpty(string $key, string $top, string $path, bool $look): bool
{
    $holds = &rsHoldsMemo();
    if (!isset($holds['holds']["$key|empty"]) && $look && !isset($GLOBALS['rs']['holds_look'])) {
        unset($holds['holds'][$key]);
        rsHoldsIn($key, $top, $path);
    }
    return $holds['holds']["$key|empty"] ?? false;
}

/** What he remembers of snapshots holding paths (holds.json, read once per process; only bools in exactly its shape) */
function &rsHoldsMemo(): array
{
    static $memo = null;
    if ($memo === null) {
        $read = readJson(rsHoldsFile());
        $memo = ['holds' => [], 'dirty' => false];
        foreach (is_array($read['holds'] ?? null) ? $read['holds'] : [] as $k => $v) {
            if (is_string($k) && is_bool($v)) {
                $memo['holds'][$k] = $v;
            }
        }
    }
    return $memo;
}

function rsHoldsFile(): string
{
    return rsData() . '/holds.json';
}

/**
 * New answers written to holds.json (after a look: rsLocate()) — merged with what another process wrote meanwhile (his
 * job looks too); never more than RS_HOLDS_KEEP, the oldest let go first. A failed write costs nothing but a later look.
 */
function rsHoldsFlush(): void
{
    $holds = &rsHoldsMemo();
    if (empty($holds['dirty'])) {
        return;
    }
    $holds['dirty'] = false;
    $read = readJson(rsHoldsFile());
    $all = [];
    foreach (is_array($read['holds'] ?? null) ? $read['holds'] : [] as $k => $v) {
        if (is_string($k) && is_bool($v)) {
            $all[$k] = $v;
        }
    }
    $all = array_merge($all, $holds['holds']);
    if (count($all) > RS_HOLDS_KEEP) {
        $all = array_slice($all, -RS_HOLDS_KEEP, null, true);
    }
    $holds['holds'] = $all;
    try {
        if (is_dir(rsData()) || @mkdir(rsData(), 0700, true)) {
            writeAtomic(rsHoldsFile(), jsonEncode(['v' => 1, 'time' => time(), 'holds' => $all]), 0600, 0, 0);
        }
    } catch (Throwable) {
        // looked at again next time
    }
}

/**
 * A link on the way from a moment's top down to $path (review 1.81.0, S1): every folder of $path below $top, and $path
 * itself, lstat'ed — true when one is a link, or $path doesn't lie under $top at all. The top itself isn't looked at
 * (a snapshot's folder, Kopia's host folder, a pull's mount, a kept moment's: his own places).
 */
function rsLinkBelow(string $top, string $path): bool
{
    $top = rtrim($top, '/');
    $path = rtrim($path, '/');
    if ($path === $top) {
        return false;
    }
    if ($top === '' || !under($path, $top)) {
        return true;
    }
    $cur = $top;
    foreach (explode('/', substr($path, strlen($top) + 1)) as $part) {
        $cur .= "/$part";
        clearstatcache(true, $cur);
        if (is_link($cur)) {
            return true;
        }
    }
    return false;
}

/**
 * Which moment a snapshot belongs to: the engine's are taken on every pool and disk of a run at once (ZFS
 * <prefix>YYYYMMDD-HHMM, btrfs YYYYMMDD-HHMM — the run), anybody else's by their name (Ms. Snapshotini's
 * uso-plan-…, a manual one) — those may be taken on some parts only. A snapshot of a dataset he put aside is a
 * moment of its own (that folder's state, not the share's): aside:<the folder put aside>@<name>.
 */
function rsMomentKey(array $s): string
{
    if (!empty($s['aside'])) {
        return 'aside:' . basename((string) $s['aside']) . '@' . $s['name'];
    }
    return !empty($s['ours']) && preg_match('/(\d{8}-\d{4})$/D', (string) $s['name'], $m) ? "run:$m[1]" : 'name:' . $s['name'];
}

/**
 * A share's content is the union of its parts on all its pools and disks; so is a snapshot of it. The moments
 * of a folder (or a whole share), newest first: per moment the parts it covers (base => that part's path in the
 * snapshot), its time (the newest part's), whether it is the engine's. Folders Kopia brought back are moments of
 * their own (one part, "kopia"); so are the snapshots of a dataset he put aside (aside: its folder).
 *
 * @return list<array{id:string, key:string, name:string, time:int, ours:bool, kopia:bool, aside:?string, parts:array<string, array{path:string, snap:string, name:string, time:int}>}>
 */
function rsMoments(array $places, array $kopia = []): array
{
    $m = [];
    foreach ($places as $p) {
        foreach ($p['asleep'] ? [] : $p['snaps'] as $s) {
            $key = rsMomentKey($s);
            $m[$key] ??= ['id' => $key, 'key' => $key, 'name' => $s['name'], 'time' => 0, 'ours' => false, 'kopia' => false, 'parts' => [],
                          'aside' => $s['aside'] ?? null];
            if (!isset($m[$key]['parts'][$p['base']])) {
                $m[$key]['parts'][$p['base']] = ['path' => $s['path'], 'snap' => $s['id'], 'name' => $s['name'], 'time' => (int) $s['time'], 'top' => $s['top'] ?? null];
                $m[$key]['time'] = max($m[$key]['time'], (int) $s['time']);
                $m[$key]['ours'] = $m[$key]['ours'] || !empty($s['ours']);
                if (str_starts_with($key, 'run:') && ($p['fs'] ?? '') === 'zfs') {
                    $m[$key]['name'] = $s['name'];          // the ZFS name says whose it is (btrfs only the run)
                }
            }
        }
    }
    foreach ($kopia as $k) {
        // a folder brought back elsewhere — by Kopia, or pulled from a partner office (`partner`: its name)
        $m[$k['id']] = ['id' => $k['id'], 'key' => $k['id'], 'name' => $k['name'], 'time' => (int) $k['time'], 'ours' => false, 'kopia' => true, 'aside' => null,
                        'partner' => $k['partner'] ?? null, 'usb' => $k['usb'] ?? null,        // usb: a state on a disk of plain files (rsFilesStates())
                        'parts' => ['kopia' => ['path' => $k['path'], 'snap' => $k['id'], 'name' => $k['name'], 'time' => (int) $k['time'], 'top' => $k['top'] ?? null]]];
    }
    $m = array_values($m);
    usort($m, fn ($a, $b) => [$b['time'], $a['id']] <=> [$a['time'], $b['id']]);
    return array_slice($m, 0, RS_MOMENTS_MAX);
}

/**
 * Which parts of a moment hold the folder (for a whole share: anything at its top) — looked into for the newest
 * RS_HOLDS_CHECK moments only (each look mounts a ZFS snapshot); 'holds' stays null for the others. `empty`: a folder that
 * is there and has nothing in it (null: not looked). $gap: is a folder found empty only the place of what isn't in the state
 * (rsGapWhy())? — for a whole share per entry (rsGapEntry()), else for the folder itself; such a part holds nothing, and
 * `gap` says so.
 */
function rsMomentHolds(array &$moments, bool $whole, ?callable $gap = null): void
{
    foreach ($moments as $i => &$mo) {
        if (isset($mo['usb'])) {
            $mo['holds'] = rsfMomentHolds($mo, $whole);         // a state on a USB disk: looked into only while the disk is open, never mounted for a list
            if ($mo['holds'] && !$whole) {
                $part = $mo['parts']['kopia'];
                $mo['empty'] = rsfRead((string) $part['path'], fn (): bool => rsEmptyPlace((string) $part['path']));
                if ($mo['empty'] && $gap && $gap('', (string) $part['path'], $part)) {
                    $mo = ['gap' => true, 'holds' => [], 'empty' => false] + $mo;
                }
            }
            continue;
        }
        if ($i >= RS_HOLDS_CHECK) {
            $mo['holds'] = null;
            continue;
        }
        $mo['holds'] = [];
        $full = false;
        foreach ($mo['parts'] as $base => $part) {
            $real = rsSnapReal((string) $part['path']);           // a ZFS snapshot: under a mount of the office's own
            if ($real === null) {
                continue;
            }
            clearstatcache(true, $real);
            if ($whole ? rsDirHasEntries($real, $gap ? fn (string $n, string $at): bool => (bool) $gap($n, $at, $part) : null) : rsThere($real)) {
                if (!$whole && rsEmptyPlace($real)) {
                    if ($gap && $gap('', $real, $part)) {
                        $mo['gap'] = true;
                        continue;
                    }
                } else {
                    $full = true;
                }
                $mo['holds'][] = (string) $base;
            }
        }
        $mo['empty'] = $mo['holds'] && !$full;
        rsSnapReadRelease();
    }
    unset($mo);
}

/**
 * What lies at the top of a share in a moment: the union of its parts' top folders (Ms. Dustdevil's storeroom and
 * what he left next to folders himself left out), name => {kind, bases}; count = how many there are in all. A name
 * with a tab comes back like any other; one with another control character (a line break …) is not offered — it
 * would break the lines of his log and journal — but named in `left` (escaped, as `ls -b` shows it), never dropped
 * unsaid (scenario batch C, R1); `own`: the names of his and Ms. Dustdevil's left out. A btrfs subvolume's empty place (rsSubvolGap()) isn't offered either, but named in `gaps` — unless
 * another part has the name: then that comes back, and what is missing is named in `gaps_part` as «name (pool)». The same for
 * the empty place of a dataset of its own ($gap: rsGapEntry()); `ds`: which of those names are such.
 */
function rsMomentEntries(array $moment, array $roots = [], array $guard = [], ?callable $gap = null): array
{
    $names = $left = $office = $gaps = $seen = $own = $ds = [];
    $count = 0;
    foreach ($moment['parts'] as $base => $part) {
        // a ZFS snapshot read under a mount of the office's own (restore-mounts.php), let go after this part
        $real = rsSnapReal((string) $part['path'], 'entries');
        foreach ($real !== null ? (@scandir($real, SCANDIR_SORT_ASCENDING) ?: []) : [] as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            if ($n === '.zfs' || $n === RS_STOREROOM || $n === OFFICE_STOREROOM_OLD || preg_match(RS_OWN_LEFTOVER, $n)) {
                $own[$n] = true;
                continue;
            }
            if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $n)) {
                $left[rsNameShown($n)] = true;
                continue;
            }
            $isDs = $gap !== null ? $gap($n, "$real/$n", $part) : null;
            if ($isDs) {
                $ds[$n][(string) $base] = $isDs;
            }
            if ($isDs || rsSubvolGap("$real/$n")) {
                $gaps[$n][] = (string) $base;
                continue;
            }
            // the office's own folders (its data folder, the engine's, Kopia's restore folder) or one holding them: never
            // put aside or replaced as an entry of the share — named in `office` (review 1.72.0, H4)
            foreach (isset($office[$n]) || isset($names[$n]) ? [] : $roots as $root) {
                $office[$n] ??= rsGuardHit("$root/$n", $guard);
            }
            if (isset($office[$n])) {
                continue;
            }
            unset($office[$n]);
            if (!isset($seen[$n])) {
                $seen[$n] = true;                  // a name on two parts is one, also beyond those listed
                $count++;
                if (count($names) >= RS_ENTRIES_MAX * 4) {
                    continue;                      // counted, not listed
                }
                $names[$n] = ['kind' => is_dir("$real/$n") && !is_link("$real/$n") ? 'dir' : 'file', 'bases' => []];
            }
            if (isset($names[$n])) {
                $names[$n]['bases'][] = (string) $base;
            }
        }
        rsSnapReadRelease('entries');
    }
    uksort($names, 'strnatcasecmp');
    $left = array_keys($left);
    sort($left, SORT_STRING);
    $office = array_filter($office, 'is_string');
    ksort($office, SORT_STRING);
    // (a VM's empty folder here, its disk in the other part: nothing of it is missing — the review, R11)
    $part = [];
    foreach (array_intersect_key($gaps, $names) as $n => $bases) {
        $part[$n] = array_values(array_filter($bases, fn ($b) => ($ds[$n][$b] ?? null) !== 'vm'));
    }
    $part = array_filter($part);
    ksort($part, SORT_STRING);
    $gaps = array_map('strval', array_keys(array_diff_key($gaps, $names)));
    sort($gaps, SORT_STRING);
    return ['names' => $names, 'count' => $count, 'left' => $left, 'office' => $office, 'gaps' => $gaps, 'own' => array_map('strval', array_keys($own)), 'ds' => array_map('strval', array_keys($ds)),
            'gaps_part' => array_map(fn ($n, $bases) => "$n (" . implode(', ', $bases) . ')', array_keys($part), $part)];
}

/** A name with control characters as `ls -b` shows it (\n, \t, \x1b …): for the page, never a path to use */
function rsNameShown(string $n): string
{
    return (string) preg_replace_callback('/[\x00-\x1f\x7f\\\\]/', fn ($m) => match ($m[0]) {
        "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', '\\' => '\\\\', default => sprintf('\\x%02x', ord($m[0])),
    }, $n);
}

/**
 * The places of one entry at the top of a share, from the share's places: its live path and its paths in the
 * snapshots. A ZFS dataset at or inside it (one of its own) is located on its own instead — its content lies in its
 * own snapshots, not in the share's.
 */
function rsItemPlaces(array $rootPlaces, string $share, string $name, array &$ctx): array
{
    foreach ($rootPlaces as $p) {
        foreach (array_keys($ctx['zfs']) as $mp) {
            if (!$p['asleep'] && under((string) $mp, "{$p['live']}/$name")) {
                return rsLocate("/mnt/user/$share/$name", $ctx);
            }
        }
    }
    $out = [];
    foreach ($rootPlaces as $p) {
        $q = $p;
        $q['live'] = "{$p['live']}/$name";
        if (!$p['asleep']) {
            clearstatcache(true, $q['live']);
            $q['exists'] = file_exists($q['live']) || is_link($q['live']);
        }
        $q['own_dataset'] = false;
        $q['inner'] = [];
        $q['snaps'] = array_map(fn ($s) => ['path' => "{$s['path']}/$name"] + $s, $p['snaps']);
        $out[] = $q;
    }
    return $out;
}

/**
 * Where a moment holds one item: per part that has the moment's snapshot and the item in it (the union, primary
 * storage first, as the places come); a Kopia moment's folder plus $kopiaSub. Also which parts the moment covers at all.
 *
 * @return array{0: list<array{base:string, path:string, snap:?string}>, 1: list<string>}  snap: the ZFS snapshot (dataset@name) it lies in
 */
function rsItemSources(array $moment, array $places, string $kopiaSub = ''): array
{
    if ($moment['kopia']) {
        $p = $moment['parts']['kopia']['path'] . $kopiaSub;
        clearstatcache(true, $p);
        return [file_exists($p) || is_link($p) ? [['base' => 'kopia', 'path' => $p, 'snap' => null, 'top' => $moment['parts']['kopia']['top'] ?? null]] : [], ['kopia']];
    }
    $sources = $covered = [];
    foreach ($places as $p) {
        foreach ($p['asleep'] ? [] : $p['snaps'] as $s) {
            if (rsMomentKey($s) === $moment['key']) {
                $real = rsSnapReal((string) $s['path']);          // a ZFS snapshot: under a mount of the office's own
                clearstatcache();
                if ($real !== null && rsSubvolGap($real)) {
                    break;                                        // the snapshot says nothing about what is in it: not covered
                }
                $covered[] = $p['base'];
                if ($real !== null && rsThere($real)) {
                    $sources[] = ['base' => $p['base'], 'path' => $s['path'], 'snap' => ($p['fs'] ?? '') === 'zfs' && str_contains((string) $s['id'], '@') ? (string) $s['id'] : null,
                                  'top' => $s['top'] ?? null];
                }
                break;
            }
        }
    }
    return [$sources, $covered];
}

/**
 * An item $sub below a moment's start, from the moment's parts (located for the start already): each part's path plus
 * $sub, where it is there — no other snapshot looked into (review 1.81.0, S2: a browse ran rsLocate() for every folder
 * clicked, touching up to RS_SNAPS_LOOK snapshots per part each time)
 *
 * @return list<array{base:string, path:string, snap:?string, top:?string}>
 */
function rsMomentItem(array $moment, string $sub): array
{
    $out = [];
    foreach ($moment['parts'] as $base => $part) {
        $p = $part['path'] . $sub;
        $real = rsSnapReal($p);                                   // a ZFS snapshot: under a mount of the office's own
        clearstatcache();
        if ($real !== null && rsThere($real)) {
            $out[] = ['base' => (string) $base, 'path' => $p, 'snap' => $base !== 'kopia' && str_contains((string) $part['snap'], '@') ? (string) $part['snap'] : null, 'top' => $part['top'] ?? null];
        }
    }
    return $out;
}

// ===================================================================== the engine and its place

/** The engine: there at all, set up, busy (a run or its setup hold its lock), its Kopia */
function rsEngine(array $settings): array
{
    $data = BACKUP_DATA_DIR;
    $kopia = in_array(strtolower((string) backupSetting($settings, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    return [
        'found'    => is_file(BACKUP_SCRIPT_DIR . '/backup.sh'),
        'settings' => is_file("$data/settings.ini"),
        'busy'     => flockHeld("$data/state/lock"),
        'holder'   => backupLockHolder(),     // who holds it: a backup run, its check or dry run, the setup, one of his restores
        'kopia'    => $kopia,
        'kopia_container' => (string) backupSetting($settings, 'kopia', 'container', ''),
        'mount_root' => (string) backupSetting($settings, 'general', 'mount_root', '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/snapshots'),
        'view_root'  => (string) backupSetting($settings, 'general', 'view_root', '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/btrfs-snap'),
        'prefix'     => backupSnapPrefixes(backupSetting($settings, 'general', 'snap_prefix'))[0],
        'flash'      => (string) backupSetting($settings, 'flash', 'mode', 'off'),
    ];
}

/**
 * The backup place: where, whether its disk sleeps, and the local snapshots of its share (older packages); `from` says
 * whether the settings named it or — they are gone — the engine's last runs or the office's share (rsPlaceShare()). Never
 * set up, only packages found there (`packages`): read only — his safety dumps go to his own folder, as with a pulled one
 */
function rsPlace(array $settings, array &$ctx): array
{
    ['share' => $share, 'from' => $from] = rsPlaceShare($settings);
    $base = backupDumpsPath($share);
    $out = ['share' => $share, 'base' => $base, 'asleep' => false, 'found' => false, 'places' => [], 'from' => $from]
        + ($from === 'packages' ? ['safety' => rsData() . '/safety'] : []);
    if ($base === null) {
        return rsPlacePulled($out);
    }
    $out['places'] = rsLocate($base, $ctx);
    $out['asleep'] = (bool) array_filter($out['places'], fn ($p) => $p['asleep']);
    $out['found'] = !$out['asleep'] && (is_dir("$base/apps") || is_dir("$base/vms") || is_file("$base/server/run.json") || backupFoundSets($base) !== []);
    return rsPlacePulled($out);
}

/**
 * No backup place here (a new server), but one pulled from a partner office: its packages are his (read-only, the
 * newest pull). Safety dumps then go to his own folder (data/restore/safety), never into the read-only mount.
 */
function rsPlacePulled(array $out): array
{
    if ($out['found'] || $out['asleep']) {
        return $out;
    }
    // ... or fetched from a backup target (2.0.0, rsTargetPlaces(): a USB disk, Kopia): the newer of the two
    $pulled = rspPlaceSnaps()[0] ?? null;
    $fetched = rsTargetPlaces()[0] ?? null;
    if ($fetched !== null && ($pulled === null || $fetched['time'] >= $pulled['time'])) {
        return ['share' => $out['share'], 'base' => $fetched['path'], 'asleep' => false, 'found' => true, 'places' => [],
                'target' => ['id' => $fetched['target'], 'name' => $fetched['name'], 'from' => $fetched['from'], 'server' => $fetched['server'], 'time' => $fetched['time'], 'top' => $fetched['top']],
                'safety' => rsData() . '/safety', 'from' => $out['from'] ?? 'settings'];
    }
    if ($pulled === null) {
        return $out;
    }
    return ['share' => $out['share'], 'base' => $pulled['path'], 'asleep' => false, 'found' => true, 'places' => [],
            'partner' => ['name' => $pulled['partner'], 'time' => $pulled['time']], 'safety' => rsData() . '/safety', 'from' => $out['from'] ?? 'settings'];
}

/**
 * Per Kopia source when it last went well: the engine's result file first (2.80, backupResults(): each source's newest
 * good one, also one older than the history's runs) — the history (history.jsonl, its last 60 runs) only for a source
 * the file has no good one for (an older engine's, or before its first run with the file)
 */
function rsKopiaLast(): array
{
    $last = [];
    $lines = @file(rsUbData() . '/state/history.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach (array_slice($lines, -60) as $line) {
        $j = json_decode($line, true);
        foreach (is_array($j) ? (array) ($j['kopia']['done'] ?? []) : [] as $k) {
            if (is_array($k) && !empty($k['ok']) && is_string($k['name'] ?? null)) {
                $last[$k['name']] = max($last[$k['name']] ?? 0, (int) ($k['finished'] ?? 0) ?: (int) ($j['started'] ?? 0));
            }
        }
    }
    foreach (backupResults(rsUbData())['kopia'] ?? [] as $name => $r) {
        if ($r['good'] > 0) {
            $last[$name] = $r['good'];
        }
    }
    return $last;
}

/**
 * The Kopia container and where it sees the snapshots: the container path of mount_root (Kopia
 * names its sources after it), and a writable folder mapped for restores, if there is one.
 */
function rsKopia(array $engine, array $settings): array
{
    $out = ['enabled' => $engine['kopia'], 'container' => null, 'running' => false, 'root' => null, 'restore' => null, 'repo' => null];
    if (!$engine['kopia']) {
        return $out;
    }
    $known = houseContainersKnown();
    $out['docker'] = houseDockerState();     // 'off' / 'silent': its container can't be looked for — never «no Kopia container» (P3)
    $all = $known ?? [];
    $name = $engine['kopia_container'];
    if ($known === null) {
        return $out;
    }
    if ($name === '' || !isset($all[$name])) {
        $name = '';
        foreach ($all as $c) {
            if (stripos($c['image'], 'kopia') !== false) {
                $name = $c['name'];
                break;
            }
        }
    }
    foreach ((array) (readJson(BACKUP_DATA_DIR . '/state/drift.json')['policies'] ?? []) as $p) {
        if (is_array($p) && ($p['kind'] ?? '') === 'root' && is_string($p['path'] ?? null) && $p['path'] !== '') {
            $out['root'] = rtrim($p['path'], '/');
        }
    }
    if ($name === '') {
        return $out;
    }
    $out['container'] = $name;
    $out['running'] = !empty($all[$name]['running']);
    $inspect = houseInspect($name);
    $out['targets'] = is_array($inspect) ? targetMapping($inspect) : null;     // the USB targets' folder as the container sees it (2.88)
    foreach ((array) ($inspect['Mounts'] ?? []) as $m) {
        $src = rtrim((string) ($m['Source'] ?? ''), '/');
        $dst = rtrim((string) ($m['Destination'] ?? ''), '/');
        if ($dst === '/config' && ($m['Type'] ?? '') === 'bind') {
            $out['config'] = $src;                   // Kopia's config folder on the host: where a backup target's config file lies
        }
        if ($dst === '/config' && $out['running']) {
            $out['repo'] = kopiaRepoFacts("$src/repository.config");        // its storage without the secrets, for the printed «Onto a new server»;
        }                                                                   // only while it runs: then its folder is awake (it writes its log there)
        if ($src === rtrim($engine['mount_root'], '/')) {
            $out['root'] ??= $dst;
        } elseif (!empty($m['RW']) && ($m['Type'] ?? '') === 'bind' && str_starts_with($src, '/mnt/')
            && (stripos($dst, 'restore') !== false || stripos(basename($src), 'restore') !== false)) {
            $out['restore'] = ['source' => $src, 'dest' => $dst];
        }
    }
    return $out;                 // root null: not known (the page shows an example)
}

// ===================================================================== the packages

/**
 * The server a backup place belongs to, as its last backup run left it (server/shares/*.cfg, server/settings.ini — read
 * only, every name in the shape of a share): its shares, each with how the engine kept it (mode off|snapshot|kopia,
 * partner: a partner office set), its VMs set to go to a partner or with an offsite source of their own, the host. For «Onto
 * a new server» where this office has no settings of its own — a new server that pulled the gone one's backup place. Settings, not results: said so there.
 * `targets` (2.0.0): that server's extra backup targets as its server/targets.ini names them (no secret in it; only whole
 * ones) — its id, where its copies lie (backupTargetLevel(): usb | offsite | local) and its mode. Whatever was set to go offsite
 * went to each of them, whatever «main» was set to: which folder that is, rsOffsiteMark() says (`taken`).
 *
 * @param list<array> $packages the place's VM packages (rsVmPackage()): an offsite source counts only for a VM whose disks are all in it
 * @return array{host: ?string, place: ?string, kopia: bool, shares: list<array{name: string, mode: string, partner: bool, partners: list<string>}>, vm_partner: list<string>, vm_partners: object, partners: list<string>, vm_kopia: list<string>, targets: list<array{id: string, name: string, level: string, mode: string}>}|null
 */
function rsPackageSettings(string $dir, array $packages = []): ?array
{
    $names = [];
    foreach (glob("$dir/shares/*.cfg") ?: [] as $f) {
        $names[basename($f, '.cfg')] = true;
    }
    $set = is_file("$dir/settings.ini") && !is_link("$dir/settings.ini") ? backupReadSettings("$dir/settings.ini") : [];
    if (!$names && !$set) {
        return null;
    }
    foreach (array_keys($set) as $key) {
        if (str_starts_with((string) $key, 'share|')) {
            $names[substr((string) $key, 6)] = true;
        }
    }
    // 2.0.2: to which partners, by their names there: one that answers here (a restore ticket's) knows better than these settings
    $called = array_column(backupPartnersFromSettings($set), 'name', 'id');
    $to = fn (string $key): array => array_values(array_intersect_key($called, array_flip(array_filter((array) ($set[$key]['partner'] ?? []), 'is_string'))));
    $vmTo = [];
    $shares = [];
    foreach (array_keys($names) as $n) {
        $n = (string) $n;
        if (!preg_match(RS_SHARE_NAME, $n) || $n[0] === '.') {
            continue;
        }
        $mode = (string) backupSetting($set, "share|$n", 'mode', 'off');
        $shares[] = ['name' => $n, 'mode' => in_array($mode, ['off', 'snapshot', 'kopia'], true) ? $mode : 'off',
                     'partner' => trim((string) backupSetting($set, "share|$n", 'partner', '')) !== '', 'partners' => $to("share|$n")];
    }
    usort($shares, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    $kopia = in_array(strtolower((string) backupSetting($set, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    $vms = $vmKopia = [];
    foreach (array_keys($set) as $key) {
        $key = (string) $key;
        if (!str_starts_with($key, 'vm|') || !preg_match('/^[^\x00-\x1f\/]{1,128}$/uD', substr($key, 3))) {
            continue;
        }
        if (trim((string) backupSetting($set, $key, 'partner', '')) !== '') {
            $vms[] = substr($key, 3);
            $vmTo[substr($key, 3)] = $to($key);
        }
        // a Kopia source of its own (.vms/<vm>): its folders are offsite also when their share is only local - not a folder in
        // a share without snapshots, with mode = off only its package goes there, and not with a disk elsewhere or left out by a rule
        // (only while «main» was on, as ever: what each extra target has is on the folders themselves, rsOffsiteMark() `taken`)
        $disks = array_merge(...array_column(array_filter($packages, fn ($p) => $p['name'] === substr($key, 3)), 'disks'));
        if ($kopia && ($set[$key]['folder'] ?? []) && backupSetting($set, $key, 'kopia', 'no') === 'yes'
            && $disks && !array_filter($disks, fn ($d) => rsVmDiskTaken(substr($key, 3), (string) $d['source'], $set) !== true)) {
            $vmKopia[] = substr($key, 3);
        }
    }
    $host = readJson("$dir/run.json")['host'] ?? null;
    $place = (string) backupSetting($set, 'general', 'dumps_share', '');
    $targets = [];
    $ini = "$dir/targets.ini";
    clearstatcache(true, $ini);
    foreach (is_file($ini) && !is_link($ini) && (int) @filesize($ini) <= 1 << 20 ? backupReadTargets($ini) : [] as $id => $t) {
        if (!empty($t['ok']) && in_array($t['mode'] ?? '', ['kopia', 'files'], true)) {
            $targets[] = ['id' => (string) $id, 'name' => rsStr((string) $t['name']), 'level' => backupTargetLevel($t), 'mode' => (string) $t['mode']];
        }
    }
    return ['host' => is_string($host) && preg_match(RS_NAME_PATTERN, $host) ? $host : null, 'place' => preg_match(RS_SHARE_NAME, $place) ? $place : null,
            'kopia' => $kopia, 'shares' => $shares, 'vm_partner' => $vms, 'vm_partners' => (object) $vmTo, 'partners' => array_values(array_unique($called)), 'vm_kopia' => $vmKopia, 'targets' => $targets];
}

/**
 * Does a VM's disk go offsite by a server's settings - to «main» and to each extra target alike, for each gets the same (the
 * engine's kopia_items and PLAN_KOPIA; the owner's rule)? By the reader every desk asks (backupProtectionSet(): the source that
 * takes a path, whether «main» is on or not): the VM's own source (.vms/<vm>) or another unit's that holds its folder - not with
 * mode = off (only its package goes there), nor with a folder in a share without snapshots -, else its share's. Null: something
 * takes it, but an ignore rule could leave it out (rsRulesLeaveOut()).
 */
function rsVmDiskTaken(string $vm, string $source, array $set, ?array $appShares = null): ?bool
{
    if (!preg_match('#^/mnt/([^/]+)/([^/]+)/(.+)$#D', $source, $m) || in_array($m[1], ['disks', 'remotes', 'addons', 'rootshare'], true) || backupSetting($set, "vm|$vm", 'mode', 'snapshot') === 'off') {
        return false;
    }
    [, , $share, $rel] = $m;
    $at = [];
    backupProtectionSet("/mnt/user/$share/$rel", 0, $set, $appShares, $at);
    $src = (string) ($at['source'] ?? '');
    $own = preg_match('/^(app|vm):(.+)$/sD', $src, $x) ? "$x[1]|$x[2]" : null;
    if ($own !== null) {
        $in = array_map(fn ($f) => explode('/', (string) $f)[0], $set[$own]['folder'] ?? []);
        if (backupSetting($set, $own, 'mode', 'snapshot') === 'off' || array_filter($in, fn ($s) => backupSetting($set, "share|$s", 'mode', 'off') === 'off')) {
            return false;
        }
    } elseif (backupSetting($set, "share|$share", 'mode', 'off') !== 'kopia') {
        return false;
    } elseif ($src !== $share) {
        return null;            // its share goes, this folder not: a rule leaves it out, or it was new and nobody had decided
    }
    $top = $own !== null ? "$share/" : '';                                     // an own source holds <share>/<folder>, a share's the share's own
    $on = array_values(array_filter(array_map('trim', explode(',', (string) backupSetting($set, "share|$share", 'locations', '')))));
    $perPool = count($on) > 1 ? array_map(fn ($b) => "$top$b/$rel", $on) : [];
    return rsRulesLeaveOut("$top$rel", $perPool, [...$set[$own ?? "share|$share"]['kopia_ignore'] ?? [], ...$set['kopia']['ignore'] ?? []]) ? null : true;
}

/**
 * Could an ignore rule leave a file out of its source (read generously: «*» over folders too; a rule with «[» or «\» might)?
 * In doubt yes. A share on several pools can be one subfolder per pool in the source ($perPool, «domains/cache/Win 11/…»): a
 * rule «cache/» fits that one too. A rule read from the top is read as the engine does since 2.87.2 (1.99.6): from the share's
 * top only - «/domains/cache/Win 11/» is a folder of that path, not the pool cache's «Win 11».
 *
 * @param list<string> $perPool
 */
function rsRulesLeaveOut(string $path, array $perPool, array $rules): bool
{
    foreach ($rules as $r) {
        $x = trim((string) $r, '/');
        if ($x === '' || $x[0] === '!') {
            continue;
        }
        $top = (str_contains($x, '/') || str_starts_with((string) $r, '/')) && !str_starts_with($x, '**/');    // read from the top (engine rule_anchored)
        $re = '#' . ($top ? '^' : '(^|/)') . strtr(preg_quote($x, '#'), ['\*\*/' => '(.*/)?', '\*' => '.*', '\?' => '.{1,4}']) . '(/|$)#s';
        if (strpbrk($x, '[\\') !== false || preg_match($re, $path) || (!$top && preg_grep($re, $perPool))) {
            return true;
        }
    }
    return false;
}

/**
 * The packages of a backup place (engine 2.18+), the way Mr. Restori needs them: per app its
 * containers with the folders they bind, files, dumps with the credentials' variable names,
 * templates, compose files; per VM its XML, NVRAM, TPM state and disks. Cached by mtimes.
 */
function rsPackages(string $base, bool $found = false, bool $coming = false): array
{
    static $cache = [];
    $sets = $found ? backupFoundSets($base) : [];
    // $coming: packages found, never written here - a copy from offsite may still be running (backupPackagesStamp())
    $stamp = ($coming ? backupPackagesStamp($base) . '#' : '')
        . implode(':', array_map(fn ($p) => (int) @filemtime("$base/$p"), ['', 'apps', 'vms', 'server', 'server/run.json', 'flash',
        ...array_merge(...array_map(fn ($n) => [$n, "$n/apps", "$n/vms", "$n/server/run.json"], $sets))])) . '|' . implode(',', $sets);
    if (($cache["$base|$found"][0] ?? null) === $stamp) {
        return $cache["$base|$found"][1];
    }
    $out = rsPackagesRead($base);
    // 1.99.8 (F1): what Mr. Backupsy's first run here found and moved aside whole (found-<day>/) - offered beside his own: an
    // app or VM that has no package of his here comes from the newest set that holds it (`found`: the set's name); the
    // same app's or VM's in a set is an earlier version (rsVersionList()). The sets' server/ and flash/ stay where they
    // are (the flash's «Download…» hands out only the place's own archive)
    foreach ($sets as $n) {
        $f = rsPackagesRead("$base/$n");
        foreach (['apps', 'vms'] as $sub) {
            $have = array_column($out[$sub], 'id');
            foreach ($f[$sub] as $p) {
                if (!in_array($p['id'], $have, true)) {
                    $out[$sub][] = $p + ['found' => $n];
                }
            }
        }
    }
    usort($out['apps'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    usort($out['vms'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    $cache = ["$base|$found" => [$stamp, $out]];
    return $out;
}

/** The packages in one folder of the engine's shape (apps/, vms/, server/, flash/) — rsPackages() */
function rsPackagesRead(string $base): array
{
    $server = readJson("$base/server/run.json");
    $last = is_string($server['run'] ?? null) ? $server['run'] : '';
    $out = ['run' => $last ?: null, 'time' => rsRunTime($last), 'apps' => [], 'vms' => [], 'server' => null, 'flash' => null];
    $raw = [];
    foreach (['apps', 'vms'] as $sub) {
        foreach (@scandir("$base/$sub") ?: [] as $folder) {
            if ($folder[0] === '.' || !is_dir("$base/$sub/$folder")) {
                continue;
            }
            $m = readJson("$base/$sub/$folder/manifest.json");
            if (!$m) {
                continue;
            }
            $p = $sub === 'apps' ? rsAppPackage($m, $folder, "$base/$sub/$folder") : rsVmPackage($m, $folder, "$base/$sub/$folder");
            $p['stale'] = $last !== '' && $p['run'] !== '' && strcmp($p['run'], $last) < 0;
            $out[$sub][] = $p;
            $raw += $sub === 'apps' ? [$p['id'] => $m] : [];
        }
    }
    // 2.0.4: an app whose database is another app (Nextcloud and its MariaDB): its row names whose dump brings that back
    foreach ($out['apps'] as $i => $a) {
        foreach ($a['dumps'] ? [] : $out['apps'] as $b) {
            if ($b['id'] !== $a['id'] && array_filter(array_unique(array_column($b['dumps'], 'container')), fn ($c) => $c !== '' && rspNamesDatabase($raw[$a['id']], $c))) {
                $out['apps'][$i]['db_in'][] = ['id' => $b['id'], 'name' => $b['name']];
            }
        }
    }
    if ($server) {
        $files = rsFiles($server);
        $lv = array_values(array_filter($files, fn ($f) => $f['path'] === 'libvirt.tar.gz'))[0] ?? null;
        $out['server'] = [
            'path'      => "$base/server",
            'libvirt'   => $lv && is_file("$base/server/libvirt.tar.gz") ? "$base/server/libvirt.tar.gz" : null,
            'libvirt_time' => $lv['time'] ?? null,
            'libvirt_bytes' => $lv['bytes'] ?? null,
            'templates' => count(array_filter($files, fn ($f) => str_starts_with($f['path'], 'docker-templates/'))),
            'compose'   => array_values(array_unique(array_filter(array_map(fn ($f) => explode('/', $f['path'])[1] ?? '',
                               array_filter($files, fn ($f) => str_starts_with($f['path'], 'compose/')))))),
            'shares'    => is_dir("$base/server/shares") ? "$base/server/shares" : null,
            // «Onto a new server» on a server without settings of its own (a pulled place): the shares as that server had them
            'set'       => rsPackageSettings("$base/server", $out['vms']),
        ];
    }
    $flash = readJson("$base/flash/manifest.json");
    if ($flash && is_file("$base/flash/flash.tar.gz")) {
        $f = array_values(array_filter(rsFiles($flash), fn ($x) => $x['path'] === 'flash.tar.gz'))[0] ?? null;
        $out['flash'] = ['path' => "$base/flash/flash.tar.gz", 'time' => $f['time'] ?? rsRunTime((string) ($flash['run'] ?? '')),
                         'bytes' => (int) @filesize("$base/flash/flash.tar.gz")];
    }
    return $out;
}

/**
 * How the flash is kept (the engine's [flash] mode): tar — an archive in the backup place (state `flash`: its path, time,
 * size), protected as the place is; snapshot — the boot pool's own snapshots (Kopia source «flash»); off. The protection
 * as every desk says it: what is really there, with its note (backupProtectionInfo(): the place's partners, Kopia's copy).
 */
function rsFlashBackup(array $engine): array
{
    $info = backupProtectionInfo('/boot/config');
    return ['mode' => $engine['flash'], 'protection' => $info['level'], 'protection_note' => backupProtectionNote($info),
            'boot' => rsBootSnaps()];
}

/**
 * The boot pool's own snapshots (a flash on ZFS, Unraid 7.3's internal boot — the engine's in snapshot mode, Ms.
 * Snapshotini's plans, the user's): the dataset mounted at /boot, how many snapshots of it alone, the newest — named on
 * «The flash» as one more place it lives, read-only under /boot/.zfs/snapshot/<name> (the restore matrix's gap 12). Only
 * named: single files are copied by hand, the boot pool never rolled back here. A pool asleep is never asked. Null: the
 * flash isn't on ZFS (a stick).
 *
 * @return array{dataset: string, count: ?int, newest: ?array{name: string, time: int}, oldest: ?int, path: string, asleep: bool}|null
 */
function rsBootSnaps(?array $asleep = null): ?array
{
    $ds = $GLOBALS['rs']['boot_ds'] ?? null;             // tests: the dataset (false: none)
    if ($ds === null) {
        foreach (mountTable() as $m) {
            $ds = $m['mount'] === '/boot' && $m['fs'] === 'zfs' ? $m['source'] : $ds;
        }
    }
    if (!is_string($ds) || !preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,63}(?:\/[A-Za-z0-9_.:-]{1,200}){0,8}$/D', $ds)) {
        return null;
    }
    $out = ['dataset' => $ds, 'count' => null, 'newest' => null, 'oldest' => null, 'path' => '/boot/.zfs/snapshot', 'asleep' => false];
    if (baseAsleep(explode('/', $ds)[0], $asleep ?? sleepingDisks())) {
        $out['asleep'] = true;
        return $out;
    }
    $zfs = $GLOBALS['rs']['zfs_bin'] ?? (bin('zfs') ? 'zfs' : null);
    if ($zfs === null) {
        return null;
    }
    [$exit, $text] = run([$zfs, 'list', '-Hp', '-t', 'snapshot', '-o', 'name,creation', '-s', 'creation', '-d', '1', $ds], 30);
    if ($exit !== 0) {
        return $out;                                    // not looked at: no count, never «none»
    }
    $snaps = [];
    foreach (rows($text) as $f) {
        if (count($f) >= 2 && str_starts_with($f[0], "$ds@") && ctype_digit($f[1])) {
            $snaps[] = ['name' => substr($f[0], strlen($ds) + 1), 'time' => (int) $f[1]];
        }
    }
    $out['count'] = count($snaps);
    $out['newest'] = $snaps ? end($snaps) : null;
    $out['oldest'] = $snaps ? $snaps[0]['time'] : null;
    return $out;
}

function rsRunTime(string $run): ?int
{
    return preg_match('/^\d{8}-\d{4}$/', $run) ? ((DateTime::createFromFormat('Ymd-Hi', $run)?->getTimestamp()) ?: null) : null;
}

function rsStr(mixed $v): string
{
    return is_scalar($v) ? (string) $v : '';
}

/** The files of a manifest: path, bytes, which run wrote it (a kept dump keeps its run), what it is */
function rsFiles(array $m): array
{
    $out = [];
    foreach ((array) ($m['files'] ?? []) as $f) {
        if (!is_array($f) || !is_string($f['path'] ?? null) || str_contains('/' . $f['path'] . '/', '/../')) {
            continue;
        }
        $run = rsStr($f['run'] ?? '');
        $out[] = ['path' => $f['path'], 'bytes' => (int) ($f['bytes'] ?? 0), 'run' => $run, 'time' => rsRunTime($run),
                  'what' => rsStr($f['what'] ?? ''), 'container' => rsStr($f['container'] ?? '')];
    }
    return $out;
}

/** The database type of a container, from its image and its environment (as the engine's setup reads it) */
function rsDbType(array $c): ?string
{
    $env = implode("\n", array_filter((array) ($c['inspect']['Config']['Env'] ?? []), 'is_string'));
    $image = strtolower(rsStr($c['image'] ?? ''));
    if (preg_match('/^(MARIADB_VERSION|MYSQL_VERSION|MARIADB_MAJOR|MYSQL_MAJOR)=/m', $env) || preg_match('#(^|/)(mariadb|mysql|percona)#', $image)) {
        return 'mariadb';
    }
    if (preg_match('/^(PG_MAJOR|PG_VERSION)=/m', $env) || preg_match('#(postgres|pgvecto|vectorchord|postgis|timescale)#', $image)) {
        return 'postgres';
    }
    if (preg_match('/^MONGO_VERSION=/m', $env) || preg_match('#(^|/)mongo#', $image)) {
        return 'mongodb';
    }
    if (preg_match('/^(REDIS_VERSION|VALKEY_VERSION)=/m', $env) || preg_match('#(^|/)(redis|valkey|keydb|memcached)#', $image)) {
        return 'cache';
    }
    return null;
}

function rsAppPackage(array $m, string $folder, string $path): array
{
    $files = rsFiles($m);
    $containers = [];
    foreach ((array) ($m['containers'] ?? []) as $c) {
        if (!is_array($c) || rsStr($c['name'] ?? '') === '') {
            continue;
        }
        $binds = [];
        foreach ((array) ($c['inspect']['Mounts'] ?? []) as $b) {
            if (is_array($b) && ($b['Type'] ?? '') === 'bind' && is_string($b['Source'] ?? null)) {
                $binds[] = ['source' => rtrim($b['Source'], '/'), 'dest' => rsStr($b['Destination'] ?? ''), 'rw' => !empty($b['RW'])];
            }
        }
        $containers[] = [
            'name'     => rsStr($c['name']),
            'image'    => rsStr($c['image'] ?? ''),
            'digest'   => rsStr(((array) ($c['digests'] ?? []))[0] ?? ''),
            'template' => rsStr($c['template'] ?? ''),
            'service'  => rsStr($c['service'] ?? ''),
            'db'       => rsDbType($c),
            'binds'    => $binds,
            'nets'     => rsaNets((array) ($c['inspect'] ?? [])),
        ];
    }
    // no template and no compose file in the package: what it knows to make them again (2.0.1, F39)
    // … or a template only for others of its containers: the one without is made by hand all the same
    $tpl = (bool) array_filter($files, fn ($f) => $f['what'] === 'template' && !str_contains($f['path'], '/'));
    if (!array_filter($files, fn ($f) => str_starts_with($f['path'], 'compose/')) && (!$tpl || array_filter($containers, fn ($c) => $c['template'] !== ''))) {
        $raw = array_values(array_filter((array) ($m['containers'] ?? []), fn ($c) => is_array($c) && rsStr($c['name'] ?? '') !== ''));
        foreach ($containers as $k => $c) {
            if (!$tpl || $c['template'] === '') {
                $containers[$k]['again'] = rsaFacts($raw[$k]);
            }
        }
    }
    $containers = is_array($m['compose'] ?? null) ? rsaOwnNets($containers, $path, array_column($files, 'path')) : $containers;
    $byPath = [];
    foreach ($files as $f) {
        $byPath[$f['path']] = $f;
    }
    $dumps = [];
    foreach ((array) ($m['dumps'] ?? []) as $d) {
        if (!is_array($d) || !in_array($d['type'] ?? '', RS_DB_TYPES, true)) {
            continue;
        }
        $c = rsStr($d['container'] ?? '');
        foreach ($files as $f) {
            if ($f['what'] === 'dump' && $f['container'] === $c) {
                $dumps[] = ['file' => $f['path'], 'container' => $c, 'type' => $d['type'], 'bytes' => $f['bytes'], 'run' => $f['run'],
                            'time' => $f['time'], 'kept' => $f['run'] !== '' && $f['run'] !== rsStr($m['run'] ?? ''),
                            'state' => rsStr($d['state'] ?? ''), 'login' => rsStr($d['login'] ?? ''), 'user_var' => rsStr($d['user_var'] ?? ''),
                            'password_var' => rsStr($d['password_var'] ?? ''), 'client' => rsStr($d['client'] ?? ''),
                            'db' => $d['type'] === 'mariadb' && preg_match('/^db\/mariadb_' . preg_quote($c, '/') . '_(.+)\.sql\.gz$/', $f['path'], $x) ? $x[1] : null];
            }
        }
    }
    $compose = is_array($m['compose'] ?? null) ? [
        'project'      => rsStr($m['compose']['project'] ?? ''),
        'dir'          => rsStr($m['compose']['manager_dir'] ?? ''),
        'working_dir'  => rsStr($m['compose']['working_dir'] ?? ''),
        'config_files' => array_values(array_filter((array) ($m['compose']['config_files'] ?? []), 'is_string')),
        'files'        => array_values(array_map(fn ($f) => substr($f['path'], 8), array_filter($files, fn ($f) => str_starts_with($f['path'], 'compose/')))),
        'indirect'     => (bool) array_filter($files, fn ($f) => str_starts_with($f['path'], 'compose-files/')),
    ] : null;
    $run = rsStr($m['run'] ?? '');
    return [
        'id'         => $folder,
        'name'       => rsStr($m['name'] ?? '') ?: $folder,
        'type'       => rsStr($m['type'] ?? ''),
        'run'        => $run,
        'time'       => rsRunTime($run),
        'result'     => rsStr($m['result'] ?? ''),
        'path'       => $path,
        'containers' => $containers,
        'files'      => $files,
        'dumps'      => $dumps,
        'templates'  => array_values(array_map(fn ($f) => $f['path'], array_filter($files, fn ($f) => $f['what'] === 'template' && !str_contains($f['path'], '/')))),
        'compose'    => $compose,
        'nextcloud'  => array_values(array_map(fn ($n) => ['container' => rsStr($n['container'] ?? ''), 'occ' => rsStr($n['occ'] ?? '') ?: '/var/www/html/occ',
                            'user' => rsStr($n['user'] ?? '') ?: 'www-data', 'same_as' => rsStr($n['same_as'] ?? '')],
                            array_filter((array) ($m['nextcloud'] ?? []), 'is_array'))),
        'sqlite'     => array_values(array_map(fn ($q) => ['container' => rsStr($q['container'] ?? ''), 'file' => rsStr($q['file'] ?? ''),
                            'source' => rsStr($q['source'] ?? ''), 'check' => rsStr($q['check'] ?? ''),
                            'bytes' => (int) ($byPath[rsStr($q['file'] ?? '')]['bytes'] ?? 0), 'time' => $byPath[rsStr($q['file'] ?? '')]['time'] ?? null,
                            'kept' => ($byPath[rsStr($q['file'] ?? '')]['run'] ?? $run) !== $run],
                            array_filter((array) ($m['sqlite'] ?? []), fn ($q) => is_array($q) && !empty($q['present'])))),
        'own_backups' => array_values(array_map(fn ($o) => ['kind' => rsStr($o['kind'] ?? ''), 'container' => rsStr($o['container'] ?? ''),
                            'path' => rsStr($o['path'] ?? ''), 'files' => (int) ($o['files'] ?? 0), 'newest' => (int) ($o['newest'] ?? 0), 'asleep' => !empty($o['asleep'])],
                            array_filter((array) ($m['own_backups'] ?? []), fn ($o) => is_array($o) && in_array($o['kind'] ?? '', ['emby', 'jellyfin', 'plex', 'immich'], true)))),
    ];
}

/**
 * May this VM's name go to libvirt - and from there to every script that reads libvirt's list? What libvirt takes and Unraid's own VM
 * names use passes: blanks, quotes, brackets, umlauts. Not: a slash, a control character, no UTF-8, a leading «-» (an option to virsh).
 * $foreign (the package came from outside: a partner, Kopia, a USB disk): nor signs in a row that only a shell gives a meaning.
 */
function rsVmNameOk(string $name, bool $foreign = false): bool
{
    return $name !== '.' && $name !== '..' && strlen($name) <= 255 && preg_match('#^(?!-)[^/\x00-\x1f\x7f]+$#Du', $name) === 1
        && !($foreign && preg_match('/`|\$[({\[]/', $name));
}

function rsVmPackage(array $m, string $folder, string $path): array
{
    $files = rsFiles($m);
    $run = rsStr($m['run'] ?? '');
    $uuid = preg_match('/^' . RS_UUID . '$/i', rsStr($m['uuid'] ?? '')) ? strtolower(rsStr($m['uuid'])) : '';
    $xml = rsStr($m['xml'] ?? '');
    $xml = $xml !== '' && !str_contains($xml, '/') && is_file("$path/$xml") ? $xml : '';
    return [
        'id'        => $folder,
        'name'      => rsStr($m['name'] ?? '') ?: $folder,
        'run'       => $run,
        'time'      => rsRunTime($run),
        'result'    => rsStr($m['result'] ?? ''),
        'path'      => $path,
        'xml'       => $xml,
        'uuid'      => $uuid,
        'autostart' => !empty($m['autostart']),
        'prepare'   => rsStr($m['prepare'] ?? ''),
        'nvram'     => array_values(array_map(fn ($f) => basename($f['path']), array_filter($files, fn ($f) => $f['what'] === 'nvram' && substr_count($f['path'], '/') === 1))),
        'tpm'       => $uuid !== '' && is_dir("$path/tpm/$uuid"),
        'snapshotdb' => (bool) array_filter($files, fn ($f) => $f['path'] === 'snapshotdb/snapshots.db'),
        'hostdev'   => $xml !== '' ? substr_count((string) @file_get_contents("$path/$xml", false, null, 0, 1 << 20), '<hostdev') : 0,
        'disks'     => array_values(array_map(fn ($d) => ['target' => rsStr($d['target'] ?? ''), 'source' => rsStr($d['source'] ?? ''),
                           'snapshot' => rsStr($d['snapshot'] ?? ''), 'bytes' => isset($d['bytes']) ? (int) $d['bytes'] : null, 'share' => rsStr($d['share'] ?? '')],
                           array_filter((array) ($m['disks'] ?? []), 'is_array'))),
        'files'     => $files,
    ];
}

// ===================================================================== what is on the server now

/** The compose manager's projects folder */
function rsComposeRoot(): string
{
    $v = trim((string) (readCfg(RS_COMPOSE_CFG)['PROJECTS_FOLDER'] ?? ''));
    return rtrim($v !== '' ? $v : RS_COMPOSE_DEF, '/');
}

/** Is a file in place, and the same as the package's? same | differs | missing */
function rsCompare(string $package, string $live): string
{
    clearstatcache(true, $live);
    if (!is_file($live)) {
        return file_exists($live) ? 'differs' : 'missing';
    }
    return @filesize($package) === @filesize($live) && @md5_file($package) === @md5_file($live) ? 'same' : 'differs';
}

/** The VMs libvirt knows right now: name => state ('running', 'shut off' …); null while the VM service is off */
function rsVmStates(): ?array
{
    if (!is_dir(RS_LIBVIRT . '/qemu') || !bin('virsh')) {
        return null;
    }
    [$exit, $out] = run(['virsh', 'list', '--all'], 20);
    if ($exit !== 0) {
        return null;
    }
    $states = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^\s*(\d+|-)\s+(.+?)\s{2,}(\S.*?)\s*$/', $line, $m) && $m[2] !== 'Name') {
            $states[$m[2]] = $m[3];
        }
    }
    return $states;
}

/**
 * Is a snapshot a package names (the engine's: `<dataset>@<name>`, on btrfs the folder of its run) still there, by the lists of this
 * look? null: can't be told - its pool sleeps, isn't here or didn't answer. Nothing woken, no snapshot looked into.
 */
function rsSnapStill(string $snapshot, array $ctx): ?bool
{
    if (preg_match('#^(([^/@]+)(?:/[^@]*)?)@([^@]+)$#D', $snapshot, $m)) {
        $of = fn (string $name): bool => $name === $m[2] || str_starts_with($name, "$m[2]/");
        // a pool without a single snapshot in the list is a list that didn't come, never «all gone»
        if (!array_filter($ctx['zfs'] ?? [], fn ($ds) => $of((string) $ds)) || !array_filter(array_keys(array_filter($ctx['snaps'] ?? [])), fn ($ds) => $of((string) $ds)) || ($ctx['fs'][$m[2]] ?? '') !== 'zfs' || baseAsleep($m[2], $ctx['asleep'] ?? [])) {
            return null;
        }
        return in_array($m[3], array_column($ctx['snaps'][$m[1]] ?? [], 'name'), true);
    }
    $mnt = $ctx['mnt'] ?? '/mnt';
    if (!preg_match('#^' . preg_quote($mnt, '#') . '/([^/]+)/[^/]+/[^/]+$#D', $snapshot, $m) || ($ctx['fs'][$m[1]] ?? '') !== 'btrfs' || baseAsleep($m[1], $ctx['asleep'] ?? [])) {
        return null;
    }
    clearstatcache(true, $snapshot);
    return is_dir($snapshot);
}

/**
 * The folders of an app as restore units: the first folder below a share that one of its
 * containers binds (appdata/<app>, a photo folder in another share …), and a whole share bound as
 * it is (drop's data, a media library) — that one comes back as a whole or by chosen folders at its top.
 */
function rsAppFolders(array $app, array &$ctx): array
{
    $units = [];
    $shares = [];
    $pools = [];            // path => the old server's pools a container looks for it on, which this server doesn't have
    $gone = function (array $on): array {
        $g = array_values(array_filter(array_map('strval', array_keys($on))));
        return $g ? ['old_pools' => $g] : [];
    };
    $placeShare = rsPlaceShare($ctx['settings'])['share'];
    foreach ($app['containers'] as $c) {
        foreach ($c['binds'] as $b) {
            $sp = rsOldSharePath($b['source'], $ctx);
            if (!$sp || $sp[0] === $placeShare || $sp[0] === BACKUP_OFFICE_SHARE) {
                continue;                           // not in a share, or the backup place's / the office's own share
            }
            [$share, $rel] = $sp;
            if ($rel === '') {
                $shares[$share][$c['name']] = true;
                $pools["/mnt/user/$share"][$sp[3] ?? ''] = true;
                continue;
            }
            $first = explode('/', $rel)[0];
            $key = "/mnt/user/$share/$first";
            $units[$key] ??= ['path' => $key, 'share' => $share, 'rel' => $first, 'containers' => []];
            $units[$key]['containers'][$c['name']] = true;
            $pools[$key][$sp[3] ?? ''] = true;
        }
    }
    $out = [];
    foreach ($units as $u) {
        $out[] = rsFolder($u['path'], array_keys($u['containers']), $ctx) + ['share' => $u['share'], 'whole' => false] + $gone($pools[$u['path']] ?? []);
    }
    usort($out, fn ($a, $b) => strnatcasecmp($a['path'], $b['path']));
    $whole = [];
    ksort($shares, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($shares as $share => $cts) {
        $whole[] = rsFolder("/mnt/user/$share", array_keys($cts), $ctx) + ['share' => (string) $share, 'whole' => true] + $gone($pools["/mnt/user/$share"] ?? []);
    }
    return [$out, $whole];
}

/**
 * Where a Nextcloud keeps its config.php on the host, as /mnt/user/<share>/<…> (null: not bound from a share): the
 * folder next to its occ (the official image: /var/www/html/config; linuxserver's /app/www/public/config links to
 * /config/www/nextcloud/config), through the container's deepest bind that holds it. The engine switches the
 * maintenance mode on in that config.php before the snapshots — a files restore of the folder holding it brings it
 * back on (rsNcBack).
 */
function rsNcConfigDir(string $occ, array $binds, array $ctx): ?string
{
    $dir = dirname($occ);
    $wanted = ["$dir/config"];
    if ($dir === '/app/www/public') {
        $wanted[] = '/config/www/nextcloud/config';
    }
    foreach ($wanted as $w) {
        $best = null;
        foreach ($binds as $b) {
            $d = rtrim((string) ($b['dest'] ?? ''), '/');
            if ($d !== '' && is_string($b['source'] ?? null) && under($w, $d) && ($best === null || strlen($d) > strlen($best[0]))) {
                $best = [$d, rtrim($b['source'], '/')];
            }
        }
        $sp = $best !== null ? rsSharePath($best[1] . substr($w, strlen($best[0])), $ctx) : null;
        if ($sp) {
            return rtrim("/mnt/user/{$sp[0]}/{$sp[1]}", '/');
        }
    }
    return null;
}

/**
 * The Nextclouds (an app's `nextcloud` entries with their `config`) whose config folder lies in one of $paths
 * (/mnt/user/<share>/…) — one per instance: a sibling of the same config.php (same_as) only when its first isn't hit.
 */
function rsNcBack(array $ncs, array $paths): array
{
    $hit = array_values(array_filter($ncs, fn ($n) => is_array($n) && is_string($n['config'] ?? null) && $n['config'] !== ''
        && array_filter($paths, fn ($p) => under((string) $n['config'], (string) $p))));
    $names = array_column($hit, 'container');
    return array_values(array_filter($hit, fn ($n) => ($n['same_as'] ?? '') === '' || !in_array($n['same_as'], $names, true)));
}

/**
 * The shares an app or VM keeps its data in, as they are now (rsShareNow): before data comes back they must be
 * there — a missing one the user creates in Unraid himself (its old settings shown as information).
 */
function rsNeeds(array $folders, array $whole, array &$ctx): array
{
    $shares = array_unique(array_merge(array_column($folders, 'share'), array_column($whole, 'share')));
    natcasesort($shares);
    return array_values(array_map(fn ($s) => rsShareNow((string) $s, $ctx), $shares));
}

/**
 * A VM's folders when no snapshot can hold its disks (the engine's plan: snap block, live, missing or none — its disk a
 * whole device, on a file system without snapshots, not found, none): not backed up, said why (`vm_no_snap`), as Mr.
 * Backupsy's row says it (desk.js vmLevel()) — the folder's own snapshots hold the rest of it, never the disk (INV-TRUTH
 * 2026-10-27, backup-vm-disk-missing-run: «only local» on a VM whose disk file was gone). Its local snapshots stay listed:
 * an older one may hold the disk.
 */
function rsVmNoSnap(array $folders, ?string $snap): array
{
    if ($snap === null || $snap === 'yes') {
        return $folders;
    }
    foreach ($folders as &$f) {
        if (in_array($f['protection'] ?? null, [null, 'none'], true)) {
            continue;
        }
        $note = is_array($f['protection_note'] ?? null) ? $f['protection_note'] : ['set' => $f['protection'], 'why' => [], 'since' => null, 'partners' => [], 'missed' => []];
        $note['why'][] = 'vm_no_snap';
        $note['partners'] = [];
        unset($note['lacks']);
        $f['protection'] = 'none';
        $f['protection_note'] = $note;
    }
    unset($f);
    return $folders;
}

/** A folder as the page shows it: where it lies, its protection, its local snapshots */
function rsFolder(string $path, array $containers, array &$ctx): array
{
    $places = rsLocate($path, $ctx);
    $snaps = array_merge(...array_map(fn ($p) => $p['snaps'], $places) ?: [[]]);
    $prot = backupProtectionInfo($path);
    return [
        'path'       => $path,
        'containers' => $containers,
        'protection' => $prot['level'],       // what is really there (backupProtection()), its reasons beside it
        'protection_note' => backupProtectionNote($prot),
        'exists'     => (bool) array_filter($places, fn ($p) => $p['exists']),
        'asleep'     => (bool) array_filter($places, fn ($p) => $p['asleep']),
        'places'     => array_map(fn ($p) => array_diff_key($p, ['snaps' => 0, 'gaps' => 0]) + ['count' => count($p['snaps']), 'latest' => $p['snaps'][0] ?? null], $places),
        'snaps'      => count($snaps),
        'gaps'       => count($gaps = array_merge(...array_map('array_values', array_column($places, 'gaps')) ?: [[]])),      // snapshots where it is only an empty place (rsGapWhy())
        'gaps_why'   => $gaps ? (in_array('dataset', $gaps, true) ? 'dataset' : 'vm') : null,
        'newest'     => $snaps ? max(array_column($snaps, 'time')) : null,
        'oldest'     => $snaps ? min(array_column($snaps, 'time')) : null,
    ];
}

// ===================================================================== state

function rsScan(): array
{
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = rsContext($settings);
    rsKeptWrite($ctx['zfs_kept']);          // the ZFS pools as seen now — a pool that sleeps at a later look keeps its list from here
    $engine = rsEngine($settings);
    $place = rsPlace($settings, $ctx);
    $old = $GLOBALS['rs']['state'] ?? [];
    $state = [
        'time'     => time(),
        'host'     => hostname(),
        'engine'   => $engine,
        'place'    => ['share' => $place['share'], 'base' => $place['base'], 'asleep' => $place['asleep'], 'found' => $place['found'], 'partner' => $place['partner'] ?? null,
                       'target' => isset($place['target']) ? array_diff_key($place['target'], ['top' => true]) : null,      // fetched from a backup target (2.0.0)
                       'from' => $place['from'] ?? 'settings',      // B42: not «settings» — the settings are gone, the place as the last runs had it;
                                                                    // «packages»: never set up here, found in the office's share
                       'snaps' => array_sum(array_map(fn ($p) => count($p['snaps']), $place['places']))],
        'unseen'   => !$engine['settings'] && in_array($place['from'] ?? 'settings', ['settings', 'packages'], true)     // never set up here: the
                      ? backupPlaceSpots()['asleep'] : [],                                                                  // disks he didn't look into
        'kopia'    => rsKopia($engine, $settings),
        'networks' => null,                    // Docker networks of their own the apps need (rsaNetworks())
        'compose_root' => rsComposeRoot(),
        'templates_dir' => RS_TEMPLATES,
        'libvirt_img' => readCfg('/boot/config/domain.cfg')['IMAGE_FILE'] ?? '/mnt/user/system/libvirt/libvirt.img',
        'vm_service' => is_dir(RS_LIBVIRT . '/qemu'),
        'bases'    => array_map('strval', array_keys($ctx['fs'])),       // the pools and disks here: where a share Unraid's form refuses can be made by hand
        'pools_asleep' => $ctx['pools_asleep'], // ZFS pools asleep (never asked) => when he last looked at them (null: not since the agent started)
        'shares'   => [],
        'shares_back' => [],                   // every share that can come back (rsSharesBack) — his «Shares» tile
        'offsite'  => null,                    // Kopia and the shares for «Onto a new server» (rsOffsite)
        'apps'     => [],
        'vms'      => [],
        'server'   => null,
        'flash'    => null,
        'run'      => null,
        'run_time' => null,
        'running'  => rsRunningJob(),          // a restore of his going on now
        'drill_running' => drillRunningBrief(), // … a drill: its page's run card asks whether it went silent
        'restores' => rsJournals(),            // his restores, newest first
        'partners' => rspState(),              // what partner offices keep of mine (held.json, asked by his look job)
        'kept'     => rspKept(),               // what this office keeps of partners (received/<id>.json, the datasets here) — «Start here…»
        'compose_here' => rspComposeHere(),    // 1.60.1: «Create the stack now» on a restore whose stack waited for the Compose Manager
        'flash_backup' => rsFlashBackup($engine),  // how the flash is kept (2026-10-25: its tile, a user couldn't find the archive)
    ];
    $state['targets'] = rstState($state['kopia'], $engine, $settings);     // the backup targets, each from its own files (2.0.0)
    $vmStates = false;                         // asked once per look, and only when somebody wants to know
    $vmsHere = function () use (&$vmStates): ?array { return $vmStates = $vmStates === false ? rsVmStates() : $vmStates; };
    $state['old_server'] = rsoState($engine['settings'], $ctx, $vmsHere);   // set up here: what the gone server had that didn't come back (restore-old.php)
    $state['old_broken'] = rsoUnreadable();
    if ($place['asleep']) {
        // the backup place's disk sleeps: what was read before
        foreach (['apps', 'vms', 'server', 'flash', 'run', 'run_time', 'shares', 'shares_back', 'offsite', 'networks'] as $k) {
            $state[$k] = $old[$k] ?? $state[$k];
        }
        return rsWrite($state);
    }
    $pk = $place['found'] ? rsPackages($place['base'], true, ($place['from'] ?? '') === 'packages') : null;
    $ctx['old_shares'] = $pk['server']['shares'] ?? null;
    $ctx['old_bases'] = ($place['from'] ?? '') === 'packages';         // another server's packages: its pools may be gone (rsOldSharePath)
    $kopiaLast = rsKopiaLast();
    $known = houseContainersKnown();          // null: Docker didn't answer — an app is «unknown», never «gone» (T12)
    $containers = $known ?? [];
    $state['docker'] = houseDockerState();
    $vmStates = $vmsHere();
    $kopiaShare = fn (string $share) => $engine['kopia'] && backupSetting($settings, "share|$share", 'mode', 'off') === 'kopia';
    $own = fn (string $kind, string $name) => $engine['kopia'] && backupSetting($settings, "$kind|$name", 'kopia', 'no') === 'yes';
    /*
     * Where Kopia has an app or a VM, and what each source holds of it (covers): its own source holds all of
     * it (its folders and its package); otherwise its data goes with the shares of the folders Kopia takes
     * (a folder Kopia leaves out stays only local), and its package with the backup place's share.
     */
    $sourcesOf = function (string $kind, string $name, string $id, array $folders, array $whole) use ($own, $kopiaShare, $kopiaLast, $place, $settings): array {
        $sources = [];
        if ($own($kind, $name)) {
            // what its own source holds (2026-12-09, the restore tester: an app's source of its package alone was «its folders
            // and its package»): all its folders, some (Plex: appdata/plex, not the media bind), or only the package; the
            // folders it leaves out go by their shares
            ['covers' => $covers, 'holds' => $holds, 'left' => $left] = rsOwnCovers($folders, (array) ($settings["$kind|$name"]['folder'] ?? []));
            $sources[] = ['source' => ".{$kind}s/$id", 'own' => true, 'covers' => $covers, 'holds' => $holds, 'last' => $kopiaLast["$kind:$name"] ?? null];
            if (!$left) {
                return $sources;
            }
            $folders = $left;
        }
        $data = array_merge(array_map(fn ($f) => $f['protection'] === 'offsite' ? (explode('/', $f['path'])[3] ?? '') : '', $folders), array_column($whole, 'share'));
        foreach (array_unique(array_filter($data)) as $share) {
            if ($kopiaShare($share)) {
                $sources[] = ['source' => $share, 'own' => false, 'covers' => 'data', 'last' => $kopiaLast[$share] ?? null];
            }
        }
        if ($place['share'] !== '' && $kopiaShare($place['share']) && !$own($kind, $name)) {      // its own source has its package
            $sources[] = ['source' => $place['share'], 'own' => false, 'covers' => 'package', 'last' => $kopiaLast[$place['share']] ?? null];
        }
        return $sources;
    };
    // where the VMs keep their disks: an empty folder there is never a VM's state (rsGapWhy())
    $ctx['vm_dirs'] = [];
    foreach ($pk['vms'] ?? [] as $v) {
        foreach ($v['disks'] as $d) {
            if (($sp = rsOldSharePath($d['source'], $ctx)) && $sp[1] !== '') {
                $ctx['vm_dirs']["/mnt/user/{$sp[0]}/" . explode('/', $sp[1])[0]] = true;
            }
        }
    }
    $ncOpen = array_filter($pk['apps'] ?? [], fn ($a) => $a['nextcloud']) ? array_column(rsnOpen(), null, 'container') : [];
    foreach ($pk['apps'] ?? [] as $a) {
        [$folders, $whole] = rsAppFolders($a, $ctx);
        foreach ($a['nextcloud'] as $k => $nc) {
            $binds = array_values(array_filter($a['containers'], fn ($x) => $x['name'] === $nc['container']))[0]['binds'] ?? [];
            $a['nextcloud'][$k]['config'] = rsNcConfigDir($nc['occ'], $binds, $ctx);
            // brought back in maintenance mode and not off yet: said where the app is, with the command (rsnOpen())
            $a['nextcloud'][$k]['open'] = $ncOpen[$nc['container']]['note'] ?? null;
        }
        foreach ($a['containers'] as &$c) {
            $c['now'] = $known === null ? 'unknown' : (isset($containers[$c['name']]) ? ($containers[$c['name']]['running'] ? 'running' : 'stopped') : 'missing');
            unset($c['binds']);
        }
        unset($c);
        $sources = $sourcesOf('app', $a['name'], $a['id'], $folders, $whole);
        $a['templates'] = array_map(fn ($t) => ['file' => $t, 'now' => rsCompare("{$a['path']}/$t", RS_TEMPLATES . "/$t")], $a['templates']);
        if ($a['compose']) {
            $root = $state['compose_root'];
            $dir = $a['compose']['dir'];
            $a['compose']['now'] = array_map(fn ($f) => ['file' => $f, 'now' => $dir !== '' ? rsCompare("{$a['path']}/compose/$f", "$root/$dir/$f") : 'missing'],
                $a['compose']['files']);
        }
        $a['immich'] = (bool) array_filter($a['containers'], fn ($c) => stripos($c['image'], 'immich') !== false);
        $a['db_only'] = $a['containers'] && !array_filter($a['containers'], fn ($c) => !in_array($c['db'], ['mariadb', 'postgres', 'mongodb', 'cache'], true));
        $a['present'] = $known === null ? null : (bool) array_filter($a['containers'], fn ($c) => $c['now'] !== 'missing');
        $a['folders'] = $folders;
        $a['shares'] = $whole;
        $a['needs'] = rsNeeds($folders, $whole, $ctx);
        $a['kopia'] = $sources;
        $pp = rsPackageProtectionInfo($a['path'], $own('app', $a['name']) ? "app:{$a['name']}" : null);
        $a['package_protection'] = $pp['level'];
        $a['package_protection_note'] = backupProtectionNote($pp);
        $a['at_partner'] = rspAppChips($state['partners'], $a);
        $a['files'] = array_values(array_filter($a['files'], fn ($f) => $f['what'] !== 'error'));
        $state['apps'][] = $a;
    }
    // what the engine's last plan says of each VM's disks (snap: yes | block | live | missing | none), as Mr. Backupsy reads it
    $vmSnap = [];
    foreach ((array) (readJson(BACKUP_DATA_DIR . '/state/setup-plan.json')['vms'] ?? []) as $pv) {
        if (is_array($pv) && is_string($pv['name'] ?? null) && is_string($pv['snap'] ?? null)) {
            $vmSnap[$pv['name']] = $pv['snap'];
        }
    }
    foreach ($pk['vms'] ?? [] as $v) {
        $units = [];
        foreach ($v['disks'] as $d) {
            $sp = rsOldSharePath($d['source'], $ctx);
            if ($sp && $sp[1] !== '') {
                $first = explode('/', $sp[1])[0];
                $units["/mnt/user/{$sp[0]}/$first"][$sp[3] ?? ''] = true;
            }
        }
        $v['folders'] = rsVmNoSnap(array_map(fn ($p) => rsFolder($p, [], $ctx) + ['share' => explode('/', $p)[3], 'whole' => false]
                + (($g = array_values(array_filter(array_map('strval', array_keys($units[$p]))))) ? ['old_pools' => $g] : []), array_keys($units)),
            $vmSnap[$v['name']] ?? null);
        $v['needs'] = rsNeeds($v['folders'], [], $ctx);
        $v['state'] = $vmStates === null ? null : ($vmStates[$v['name']] ?? 'missing');
        $v['kopia'] = $sourcesOf('vm', $v['name'], $v['id'], $v['folders'], []);
        $v['at_partner'] = rspVmChips($state['partners'], $v);
        unset($v['files']);
        $state['vms'][] = $v;
    }
    $state['server'] = $pk['server'] ?? null;
    $state['flash'] = $pk['flash'] ?? null;
    $state['run'] = $pk['run'] ?? null;
    $state['run_time'] = $pk['time'] ?? null;
    // the shares as the engine backs them up, for the Kopia guide
    foreach ($settings as $key => $_) {
        if (str_starts_with($key, 'share|')) {
            $name = substr($key, 6);
            $state['shares'][] = ['name' => $name, 'mode' => backupSetting($settings, $key, 'mode', 'off'), 'last' => $kopiaLast[$name] ?? null];
        }
    }
    if ($engine['flash'] === 'snapshot') {
        $state['shares'][] = ['name' => '_flash', 'mode' => 'kopia', 'last' => $kopiaLast['flash'] ?? null, 'flash' => true];
    }
    usort($state['shares'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    $state['offsite'] = rsOffsite($settings, $engine, $state['kopia'], $place, $pk, $kopiaLast, $ctx);
    $oldSet = $state['offsite']['from'] === 'packages' ? rsOldSettings($place['base']) : [];
    // the shares the old server had offsite are rows too, also while they aren't here yet
    $oldShares = array_values(array_filter(array_column($state['offsite']['shares'], 'name'), fn ($n) => $oldSet && rsOffsiteParts($n, '', $oldSet, []) !== []));
    $state['shares_back'] = rsSharesBack($state, $ctx, $settings, $engine, $kopiaLast, $oldShares);
    if ($oldSet) {
        $state = rsOffsiteMark($state, $oldSet, $pk);
    }
    // what a partner's copy of each app and VM holds: by the settings the packages were made with, here also by what the engine sent
    $state = rspChipsAnew(rspUnitMark($state, $oldSet ?: rsOldSettings($place['base'] ?? null), $ctx, $oldSet ? null : readJson(rsUbData() . '/state/partner-sent.json')));
    rsKeptWrite($ctx['zfs_kept']);          // again, with what held each folder he located (rsLocate: `held`)
    $state['networks'] = rsaNetworks($pk['apps'] ?? []);
    $state['restores'] = rsoNoApp(rsKopiaHolds($state['restores'], $state['apps'], $state['vms'], $ctx), $state['apps'], $state['vms'], $ctx, null, $state['kopia']['restore']['source'] ?? null);
    $state = rsfMark($state);
    rsoKeep($state);
    return rsWrite($state);
}

/**
 * The folders of an app or VM that its own Kopia source doesn't hold: none of its folder lines ([app|vm] folder =
 * <share>/<folder>) is the folder or lies above it. $folders: his ({path: /mnt/user/…}).
 */
function rsOwnLeftOut(array $folders, array $lines): array
{
    $lines = array_map(fn ($f) => '/mnt/user/' . trim((string) $f, '/'), $lines);
    return array_values(array_filter($folders, fn ($f) => !array_filter($lines,
        fn ($l) => rtrim((string) ($f['path'] ?? ''), '/') === $l || str_starts_with((string) ($f['path'] ?? ''), "$l/"))));
}

/**
 * What an app's or VM's own Kopia source holds of it: `all` its folders (and its package), `some` of them (Plex: its
 * appdata folder, not the media it binds) or only its `package` (no folder line holds one — the restore tester's
 * source, 2026-12-09); `holds` the folders it has (<share>/<folder>), `left` those it leaves to their shares.
 *
 * @return array{covers: string, holds: list<string>, left: list<array>}
 */
function rsOwnCovers(array $folders, array $lines): array
{
    $left = rsOwnLeftOut($folders, $lines);
    $held = array_values(array_filter($folders, fn ($f) => !in_array($f, $left, true)));
    return ['covers' => !$left ? 'all' : ($held ? 'some' : 'package'), 'left' => $left,
            'holds' => array_values(array_map(fn ($f) => (string) preg_replace('#^/mnt/user/#', '', (string) ($f['path'] ?? '')), $held))];
}

/**
 * Where an app's package (its dumps and database copies with it) is kept: its own Kopia source takes it along,
 * otherwise it is protected like the backup place's share (backupProtection; null when not known)
 */
function rsPackageProtection(string $path, bool $ownKopia, ?array $settings = null): ?string
{
    return $ownKopia ? 'offsite' : backupProtection($path, 0, $settings);
}

/**
 * The same with its reasons (backupProtectionInfo()): the backup place's share as it really is — or the app's own Kopia
 * source ($own, app:<name>), offsite only once Kopia made a copy of it (the truth review T09). $truth for the tests.
 */
function rsPackageProtectionInfo(string $path, ?string $own, ?array $settings = null, ?array $truth = null): array
{
    return backupPackageProtectionInfo($path, $own, $settings, $truth);       // office 1.99.8: one place, Mr. Backupsy's app rows too
}

/** Does a folder of an app or VM lie in a ZFS dataset of its own on every place it has (rsLocate())? */
function rsOwnDataset(array $f): bool
{
    $places = array_filter($f['places'] ?? [], fn ($p) => !empty($p['exists']));
    return !($f['whole'] ?? false) && $places && !array_filter($places, fn ($p) => empty($p['own_dataset']));
}

function rsWrite(array $state): array
{
    $GLOBALS['rs']['state'] = $state;
    writeAtomic(deskFile('restore'), jsonEncode($state));
    return $state;
}

/**
 * A share changed in Unraid (2026-10-28, the parkplatz: his page told up to refresh_after's 5 min what was no longer so —
 * a share made exclusive, one removed): once a second the share files' stamp, as Ms. Moverelli's tick does
 * (officeSharesStamp(): a glob and a stat each on the flash); changed and calm → his state looked at again (rsScan(), which
 * never looks into a sleeping disk) — the page's next look gets it. Not hired, or never looked at yet (a new data
 * folder): his page's first look will do. $now, $h (shares_dir, shares_ini, hired, scan) for the tests; the new state or null.
 */
function rsSharesTick(?float $now = null, ?array $h = null): ?array
{
    static $last = 0.0;
    $now ??= hrtime(true) / 1e9;
    if ($h === null && $now - $last < RS_SHARES_EVERY) {
        return null;
    }
    $last = $now;
    $GLOBALS['rs']['shares_memo'] ??= [];
    $stamp = officeSharesStamp($h['shares_dir'] ?? OFFICE_SHARES_CFG_DIR, $h['shares_ini'] ?? RS_SHARES_INI);
    if (!officeSharesDue($GLOBALS['rs']['shares_memo'], $stamp, $now)) {
        return null;
    }
    $hired = $h['hired'] ?? fn (): bool => in_array('restore', staffHired($GLOBALS['agentStaffFile'] ?? null), true);
    if (!$hired() || !is_file($h['state_file'] ?? deskFile('restore'))) {
        return null;
    }
    return ($h['scan'] ?? 'rsScan')();
}

/**
 * A new server: Mr. Backupsy was never set up here, the packages may come at any moment (fetched from offsite by hand).
 * Looked for on the awake disks every few seconds (backupPlaceStamp(): names and times, nothing read, no disk woken); calm
 * for OFFICE_SHARES_CALM → his look taken anew. The same for a container that came or went and for the VM service, so a row
 * doesn't say «gone» or «off» for minutes (the tester's finding n). Hired a moment ago: a look at once. Not hired: only the
 * packages, once a minute. Once Mr. Backupsy is set up his state says so and this is one array read. $now, $h (data, staff,
 * stamp, services, hired, scan) for the tests; the new state or null.
 */
function rsFirstTick(?float $now = null, ?array $h = null): ?array
{
    $s = $GLOBALS['rs']['state'] ?? null;
    if (!is_array($s) || ($s['engine']['settings'] ?? null) !== false || !in_array($s['place']['from'] ?? null, ['settings', 'packages'], true)) {
        return null;
    }
    $now ??= hrtime(true) / 1e9;
    $GLOBALS['rs']['first'] ??= ['next' => 0.0, 'staff' => null, 'hired' => null, 'due' => []];
    $m = &$GLOBALS['rs']['first'];
    if ($now < $m['next']) {
        return null;
    }
    $m['next'] = $now + RS_FIRST_EVERY;
    $scan = function () use (&$m, $now, $h): array {
        $m['next'] = $now + RS_FIRST_PAUSE;
        return ($h['scan'] ?? 'rsDockerBackScan')();        // the containers asked anew, not the list of up to 20 s ago
    };
    $file = $h['staff'] ?? $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $file);
    $st = @stat($file);
    $staff = $st ? $st['mtime'] . ':' . $st['size'] . ':' . $st['ino'] : '-';
    $was = $m['hired'];
    if ($staff !== $m['staff']) {
        $m['staff'] = $staff;
        $m['hired'] = ($h['hired'] ?? fn (): bool => in_array('restore', staffHired($file), true))();
    }
    if (backupEverSet($h['data'] ?? rsUbData())) {          // set up a moment ago: his state says so from now on
        return $scan();
    }
    if (!$m['hired']) {
        $slow = ($m['slow'] ?? 0.0) + RS_FIRST_SLOW;
        if ($was === false && $now < $slow) {
            return null;
        }
        $m['slow'] = $now;
    }
    $stamp = ($h['stamp'] ?? 'backupPlaceStamp')() . ($m['hired'] ? '|' . ($h['services'] ?? 'rsServicesStamp')() : '');
    if ($m['hired'] && $was === false) {                    // hired a moment ago
        $m['due'] = ['stamp' => $stamp, 'since' => $now, 'looked' => $stamp];
        return $scan();
    }
    if (!officeSharesDue($m['due'], $stamp, $now)) {
        return null;
    }
    logLine('Mr. Restori: never set up here, and the packages, the containers or the VM service changed - his look taken anew');
    return $scan();
}

/**
 * The VM service or the containers changed, Mr. Backupsy set up here (2026-12-12, the VM replay on test4: rsFirstTick()
 * watches them only while he was never set up; once he is, VM Manager switched on left his VM page saying «The VM service
 * is off» and a container that came or went «gone» or not, until refresh_after's 5 min). Every RS_FIRST_EVERY while he is
 * hired, RAM and one stat: the VM service and Docker itself (rsVmsStamp(), calm for OFFICE_SHARES_CALM) and which containers
 * there are (rsContainersStamp(), the same ones for RS_SERVICES_PAUSE: a job's container that comes and goes is none) → his
 * look anew, then nothing for RS_SERVICES_PAUSE. Never while the engine's lock is held (a run or the setup at work) nor while
 * its data folder lies on a sleeping disk: the look waits. What his last look missed isn't looked for here (review 3, F5:
 * folders gone for good cost a stat each every 3 s, and the one that came back a second look). Never set up (rsFirstTick()'s
 * case) or no look yet: nothing. $now, $h (data, staff, hired, vms, containers, asleep, held, scan) for the tests; the new
 * state or null.
 */
function rsServicesTick(?float $now = null, ?array $h = null): ?array
{
    $s = $GLOBALS['rs']['state'] ?? null;
    if (!is_array($s) || (($s['engine']['settings'] ?? null) === false && in_array($s['place']['from'] ?? null, ['settings', 'packages'], true))) {
        unset($GLOBALS['rs']['services']);                  // rsFirstTick() watches: his own memo starts anew afterwards
        return null;
    }
    $now ??= hrtime(true) / 1e9;
    $GLOBALS['rs']['services'] ??= ['next' => 0.0, 'staff' => null, 'hired' => false, 'vms' => [], 'containers' => [], 'waits' => false];
    $m = &$GLOBALS['rs']['services'];
    if ($now < $m['next']) {
        return null;
    }
    $m['next'] = $now + RS_FIRST_EVERY;
    $file = $h['staff'] ?? $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $file);
    $st = @stat($file);
    $staff = $st ? $st['mtime'] . ':' . $st['size'] . ':' . $st['ino'] : '-';
    if ($staff !== $m['staff']) {
        $m['staff'] = $staff;
        $m['hired'] = ($h['hired'] ?? fn (): bool => in_array('restore', staffHired($file), true))();
    }
    if (!$m['hired']) {
        [$m['vms'], $m['containers'], $m['waits']] = [[], [], false];       // hired again: his first look is new anyway
        return null;
    }
    $vms = officeSharesDue($m['vms'], ($h['vms'] ?? 'rsVmsStamp')(), $now);
    $containers = officeSharesDue($m['containers'], ($h['containers'] ?? 'rsContainersStamp')(), $now, RS_SERVICES_PAUSE);
    $m['waits'] = $m['waits'] || $vms || $containers;
    if (!$m['waits']) {
        return null;
    }
    $data = $h['data'] ?? rsUbData();
    if (($h['asleep'] ?? fn (): bool => function_exists('backupHomeAsleep') && backupHomeAsleep($data))()
        || ($h['held'] ?? fn (): bool => flockHeld("$data/state/lock"))()) {
        $m['next'] = $now + RS_SERVICES_HELD;
        return null;
    }
    $m['waits'] = false;
    $m['vms']['looked'] = $m['vms']['stamp'];               // this look sees both
    $m['containers']['looked'] = $m['containers']['stamp'];
    $m['next'] = $now + RS_SERVICES_PAUSE;
    logLine('Mr. Restori: the VM service or the containers changed - his look taken anew');
    return ($h['scan'] ?? 'rsDockerBackScan')();
}

/**
 * A backup run ended or the setup was applied (2026-12-09, the restore tester: «Onto a new server» — the page to print for
 * the next fire — still had the copies of the run before, a share gone offsite since missing from its path table and named
 * as lost, also after a reload, since his look was younger than refresh_after). Every RS_RUN_EVERY, only while he is hired
 * (staff.json's stat, read again only when it changed) and never while the engine's data folder lies on a sleeping disk:
 * the times of the engine's settings.ini and last-run.json. Changed and the engine's lock free → his state is marked
 * `outdated`: the page's next look takes his look anew (src/api.php apiLook()), never this tick. The first call only notes
 * the stamp. $now, $h (data, staff, hired, asleep, held, state_file) for the tests; true when it marked his state.
 *
 * Round 6 (review 5 M1, N6): his look keeps who held the engine's lock at that moment (rsEngine(): `busy`, `holder`). A plan,
 * a check or a dry run of Mr. Backupsy's changes neither file above, so a look taken while one of them held the lock said
 * «held» for refresh_after (300 s) and every «Bring back…» stayed grey with a reason long gone. Now, every RS_HELD_EVERY
 * while his look says `busy` or names a `holder` (and he is hired, the data folder awake): the lock free → his state marked
 * `outdated` the same way.
 */
function rsRunTick(?float $now = null, ?array $h = null): bool
{
    $GLOBALS['rs']['run_memo'] ??= ['next' => 0.0, 'stamp' => null, 'staff' => null, 'hired' => false];
    $m = &$GLOBALS['rs']['run_memo'];
    $m['held_next'] ??= 0.0;
    $now ??= hrtime(true) / 1e9;
    $look = $GLOBALS['rs']['state'] ?? null;
    // round 7 (review 6 K3): `busy` or a `holder` - rsEngine() asks the lock twice, a holder can come between (the page greys by the holder)
    if ($now >= $m['held_next'] && is_array($look) && (!empty($look['engine']['busy']) || !empty($look['engine']['holder'])) && empty($look['outdated'])) {
        $m['held_next'] = $now + RS_HELD_EVERY;
        $data = $h['data'] ?? rsUbData();
        if (rsRunHired($m, $h) && !($h['asleep'] ?? fn (): bool => function_exists('backupHomeAsleep') && backupHomeAsleep($data))()
            && !($h['held'] ?? fn (): bool => flockHeld("$data/state/lock"))()) {
            return rsRunMark($h, 'the engine\'s lock his look saw held is free again');
        }
    }
    if ($now < $m['next']) {
        return false;
    }
    $m['next'] = $now + RS_RUN_EVERY;
    if (!rsRunHired($m, $h)) {
        $m['stamp'] = null;                             // hired again: his first look is new anyway, this one only notes
        return false;
    }
    $data = $h['data'] ?? rsUbData();
    if (($h['asleep'] ?? fn (): bool => function_exists('backupHomeAsleep') && backupHomeAsleep($data))()) {
        return false;                                   // never a stat on a sleeping disk: once it is awake, against the old stamp
    }
    $parts = [];
    foreach (["$data/settings.ini", "$data/state/last-run.json"] as $f) {
        clearstatcache(true, $f);
        $s = @stat($f);
        $parts[] = $s ? $s['mtime'] . ':' . $s['size'] . ':' . $s['ino'] : '-';
    }
    $stamp = implode('|', $parts);
    if ($m['stamp'] === null || $m['stamp'] === $stamp) {
        $m['stamp'] = $stamp;
        return false;
    }
    if (($h['held'] ?? fn (): bool => flockHeld("$data/state/lock"))()) {
        return false;                                   // a run or the setup still at work: once it ends
    }
    $m['stamp'] = $stamp;
    return rsRunMark($h, 'a backup run ended or the setup was applied');
}

/** Whether he is hired: staff.json's stat, read again only when it changed (rsRunTick()'s memo) */
function rsRunHired(array &$m, ?array $h): bool
{
    $staffFile = $h['staff'] ?? $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $staffFile);
    $st = @stat($staffFile);
    $staff = $st ? $st['mtime'] . ':' . $st['size'] . ':' . $st['ino'] : '-';
    if ($staff !== $m['staff']) {
        $m['staff'] = $staff;
        $m['hired'] = ($h['hired'] ?? fn (): bool => in_array('restore', staffHired($staffFile), true))();
    }
    return $m['hired'];
}

/** His kept look marked `outdated` (rsRunTick()), once: true when it was marked now */
function rsRunMark(?array $h, string $why): bool
{
    $file = $h['state_file'] ?? deskFile('restore');
    $state = $GLOBALS['rs']['state'] ?? null;
    if (!is_array($state) || !is_file($file) || !empty($state['outdated'])) {
        return false;
    }
    $state['outdated'] = true;
    $GLOBALS['rs']['state'] = $state;
    writeAtomic($file, jsonEncode($state));
    logLine("Mr. Restori: $why - his page looks anew when it is opened");
    return true;
}

/** Whether the VM service runs, and which Docker (its pid and socket), as a stamp: RAM only */
function rsVmsStamp(string $sock = RS_LIBVIRT_SOCK): string
{
    clearstatcache(true, $sock);
    // … and which VMs run (2.0.4: a VM stopped and removed stood there as «running» for minutes): libvirt's own notes in RAM
    return houseDockerGeneration() . '|' . (file_exists($sock) ? 'vms:' . implode(',', array_map('basename', glob(dirname($sock) . '/qemu/*.xml') ?: [])) : '-');
}

/** Which containers there are, as a stamp: their folders' names (the ids), read again only when the folder's time changed */
function rsContainersStamp(string $dir = RS_DOCKER_DIR): string
{
    static $memo = [];
    clearstatcache(true, $dir);
    $at = (int) @filemtime($dir);
    if (($memo[$dir]['at'] ?? null) !== $at || $at >= time() - 2) {        // just changed: the second may hold another change
        $memo[$dir] = ['at' => $at, 'stamp' => md5(implode('|', @scandir($dir) ?: []))];
    }
    return $memo[$dir]['stamp'];
}

/**
 * While never set up (rsFirstTick()): which containers there are, whether the VM service runs and which folders his last look
 * missed are back, as a stamp: one read and three stats, nothing asked, and rsBackStamp()'s
 */
function rsServicesStamp(): string
{
    clearstatcache();
    return houseDockerGeneration() . '|' . (int) @filemtime(RS_DOCKER_DIR) . '|' . (file_exists(RS_LIBVIRT_SOCK) ? 'vms' : '-') . '|' . rsBackStamp($GLOBALS['rs']['state'] ?? []);
}

/**
 * The folders of apps and VMs his last look didn't find: which are here by now (fetched from Kopia by hand), as a stamp - a
 * stat each on the awake pools and disks, so the row says so without a click. $spots: the tests' (backupPlaceSpots()).
 */
function rsBackStamp(array $state, ?array $spots = null): string
{
    $want = [];
    foreach ([...$state['apps'] ?? [], ...$state['vms'] ?? []] as $x) {
        foreach ([...$x['folders'] ?? [], ...$x['shares'] ?? []] as $f) {
            if (empty($f['exists']) && preg_match('#^/mnt/user/(.+)$#Ds', (string) ($f['path'] ?? ''), $m)) {
                $want[$m[1]] = true;
            }
        }
    }
    $here = [];
    foreach ($want ? ($spots ?? backupPlaceSpots())['awake'] : [] as $dir) {
        foreach (array_keys($want) as $rel) {
            if (is_dir(dirname($dir, 2) . "/$rel")) {
                $here[$rel] = true;
            }
        }
    }
    ksort($here);
    return md5(implode('|', array_keys($here)));
}

/**
 * Docker answers again after his look found it silent (B15): the page shows what he saved, and the web side asks again only
 * once that is older than refresh_after (5 min) — his page went on saying «Docker isn't answering» that long. As Ms.
 * Dustdevil's clDockerBackTick(): each tick one array read; only when his look said silent the house is asked
 * (houseDockerBackLook() decides: never inside the quiet time) and, Docker answering, his look is taken anew. $back, $scan:
 * the tests' stand-ins.
 */
function rsDockerBackTick(?callable $back = null, ?callable $scan = null): void
{
    if (($GLOBALS['rs']['state']['docker'] ?? null) !== 'silent' || !($back ?? 'houseDockerBackLook')()) {
        return;
    }
    logLine('Mr. Restori: Docker answers again - his look taken anew');
    ($scan ?? 'rsDockerBackScan')();
}

/**
 * His look anew — with the containers' own look, not the cache: a «no answer» of the quiet time (the same Docker, up to
 * 20 s old) would make him say «off» and his tick never look again. That `docker ps` is the one his look would ask.
 */
function rsDockerBackScan(): array
{
    houseContainersKnown(true);
    return rsScan();
}

// ===================================================================== older packages

/**
 * The package of an app or VM as earlier nights left it: from the local snapshots of the backup
 * place's share (newest first) — each with its run and, for an app, its dumps. Read on demand
 * (the page asks when a row unfolds); never on a sleeping disk.
 */
function rsVersions(string $kind, string $id): array
{
    if (!in_array($kind, ['app', 'vm'], true)) {
        throw new Problem('unknown_target', ['target' => $kind]);
    }
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = rsContext($settings);
    $place = rsPlace($settings, $ctx);
    if ($place['asleep']) {
        throw new Problem('restore_place_asleep');
    }
    $list = $place['found'] ? rsPackages($place['base'], true)[$kind . 's'] : [];
    $current = array_values(array_filter($list, fn ($p) => $p['id'] === $id))[0] ?? null;
    if (!$current) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    return ['ok' => true, 'kind' => $kind, 'id' => $id, 'versions' => rsVersionList($place, $kind, $id, $current['run'], (string) ($current['path'] ?? ''))];
}

/** @return list<array{snap:string, time:int, run:string, run_time:?int, path:string, kopia:bool, found:bool, dumps:list<array>, sqlite:list<array>, files:int}> */
function rsVersionList(array $place, string $kind, string $id, string $currentRun, string $currentPath = ''): array
{
    $out = [];
    $seen = [$currentRun => true];
    // a backup place pulled from a partner office is a night's packages too (its mount: rspPlaceSnaps()); so is a package
    // Kopia brought back (1.72, rsKopiaPackages(): its folder is the package itself — listed even when the same as another)
    $kopia = rsKopiaPackages($kind, $id, backupDumpsPath((string) ($place['share'] ?? '')) ?? '');
    // 1.99.8 (F1): so is the same app's or VM's package in what Mr. Backupsy's first run here found and moved aside whole
    // (found-<day>/, backupFoundSets()) — never the one the row itself comes from
    $found = [];
    $base = empty($place['partner']) ? (string) ($place['base'] ?? '') : '';
    foreach ($base !== '' ? backupFoundSets($base) : [] as $n) {
        if ("$base/$n/{$kind}s/$id" !== $currentPath) {
            $found[] = ['id' => "found:$n", 'time' => rsRunTime((string) (readJson("$base/$n/server/run.json")['run'] ?? '')) ?? (int) @filemtime("$base/$n"), 'path' => "$base/$n"];
        }
    }
    foreach (array_merge($place['places'], [['snaps' => array_map(fn ($x) => $x + ['partner_path' => true], rspPlaceSnaps())]], [['snaps' => $kopia]], [['snaps' => $found]]) as $p) {
        foreach ($p['snaps'] as $s) {
            $dir = !empty($s['kopia']) ? $s['path'] : "{$s['path']}/{$kind}s/$id";
            // a ZFS snapshot's package read under a mount of the office's own, one at a time (restore-mounts.php)
            $real = rsSnapReal((string) $dir);
            $m = $real !== null && is_file("$real/manifest.json") ? readJson("$real/manifest.json") : null;
            if (!$m) {
                rsSnapReadRelease();
                continue;
            }
            $pkg = rsSnapReadBack($kind === 'app' ? rsAppPackage($m, $id, (string) $real) : rsVmPackage($m, $id, (string) $real), [(string) $real => $dir]);
            rsSnapReadRelease();
            // the same package as a newer state (nothing new was written that night) is listed once
            $key = $pkg['run'] . ':' . implode(',', array_map(fn ($f) => $f['path'] . '@' . $f['run'], $pkg['files']));
            if (isset($seen[$key]) && empty($s['kopia'])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['snap' => $s['id'], 'time' => $s['time'], 'run' => $pkg['run'], 'run_time' => $pkg['time'], 'path' => $dir, 'kopia' => !empty($s['kopia']),
                      'found' => str_starts_with((string) $s['id'], 'found:'),        // 1.99.8: in a set found here and moved aside, no snapshot
                      'dumps' => $kind === 'app' ? array_map(fn ($d) => array_intersect_key($d, array_flip(['file', 'container', 'type', 'bytes', 'time', 'kept'])), $pkg['dumps']) : [],
                      // a media server's database copies: that night's go back together (kind sqlite with this version)
                      'sqlite' => $kind === 'app' ? array_map(fn ($q) => array_intersect_key($q, array_flip(['file', 'container', 'bytes', 'time', 'kept'])), $pkg['sqlite']) : [],
                      'files' => count($pkg['files'])];
        }
    }
    usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

// ===================================================================== restoring: journal and lock

/** The folder of a restore: data/restore/<id> — the id checked */
function rsDir(string $id): string
{
    if (!preg_match(RS_ID_PATTERN, $id)) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    return rsData() . "/$id";
}

function rsJournal(string $id): ?array
{
    return readJson(rsDir($id) . '/journal.json');
}

/**
 * Writes a journal (root only) and — for the restore going on — data/restore-job.json, which the
 * page polls straight from disk (api part "job"): it names paths and containers, never a value.
 */
function rsJournalWrite(array &$j, bool $public = true): void
{
    $j['heartbeat'] = time();
    rsJournalQuiet($j);
    rsJournalKeepTold($j, rsDir($j['id']) . '/journal.json');
    writeAtomic(rsDir($j['id']) . '/journal.json', jsonEncode($j), 0600, 0, 0);
    if ($public) {
        writeAtomic(rsJobFile(), jsonEncode($j));
    }
}

/**
 * The one thing someone else writes into a job's record: the agent's `stale_told` (rsStaleTell()). A job that wakes writes
 * its record from memory — it takes that stamp along, so the warning stays once per job however often it falls silent.
 */
function rsJournalKeepTold(array &$j, string $file): void
{
    if (empty($j['stale_told']) && is_int($told = readJson($file)['stale_told'] ?? null)) {
        $j['stale_told'] = $told;
    }
}

/** The record says for how long the child it waits for has not moved (rsLifeLook()); nothing while it moves or none is waited for */
function rsJournalQuiet(array &$j): void
{
    $quiet = (int) ($GLOBALS['rsLife']['quiet'] ?? 0);
    if ($quiet > 0) {
        $j['quiet'] = $quiet;
    } else {
        unset($j['quiet']);
    }
}

/**
 * The job's beat says only that the job lives. While it waits for a child, this says whether the child does: its progress
 * ($mark: what it said so far) or its processes' work (officeLifeStep()). No time limit and never a kill: a big copy may
 * take days, and a child that stopped moving is only said to (rsJobStale()). $now, $work: the tests'.
 *
 * @param list<int> $pids
 */
function rsLifeLook(array $pids, mixed $mark, ?float $now = null, ?callable $work = null): int
{
    $life = $GLOBALS['rsLife'] ?? [];
    $quiet = officeLifeStep($life, $now ?? hrtime(true) / 1e9, $mark, $work ?? fn (): ?array => officeProcWork($pids));
    $GLOBALS['rsLife'] = $life;
    return $quiet;
}

/** The wait for that child is over: the next record has no `quiet` any more */
function rsLifeEnd(): void
{
    unset($GLOBALS['rsLife']);
}

/** A line in a restore's log (data/restore/<id>/log.txt, root only) */
function rsLog(string $id, string $line): void
{
    $file = rsDir($id) . '/log.txt';
    if (is_link($file)) {
        @unlink($file);
    }
    $new = !file_exists($file);
    @file_put_contents($file, date('Y-m-d H:i:s') . '  ' . str_replace("\r", '', rtrim($line)) . "\n", FILE_APPEND);
    if ($new) {
        @chmod($file, 0600);
    }
}

/** The folder data/restore and one restore's folder in it: root only, never through a link */
function rsPrivateDir(string $dir): void
{
    if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
        throw new Problem('command_failed', ['detail' => "$dir is no folder"]);
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700)) {
        throw new Problem('command_failed', ['detail' => "cannot create $dir"]);
    }
    @chown($dir, 0);
    @chgrp($dir, 0);
    @chmod($dir, 0700);
}

/** The restore going on now — its job lives — or null */
function rsRunningJob(): ?array
{
    $j = readJson(rsJobFile());
    if (!$j || !is_string($j['id'] ?? null) || !in_array($j['result'] ?? '', ['queued', 'running'], true)) {
        return null;
    }
    if ($j['result'] === 'queued') {
        return time() - (int) ($j['created'] ?? 0) < 120 ? rsJobSummary($j) : null;
    }
    return rsJobAlive($j) ? rsJobSummary($j) : null;
}

/**
 * A job's last sign of life: its heartbeat, less how long the child it waits for had not moved by then (`quiet`,
 * rsLifeLook()). Null: no heartbeat.
 */
function rsJobLife(array $j): ?int
{
    return is_int($j['heartbeat'] ?? null) ? $j['heartbeat'] - (is_int($j['quiet'] ?? null) ? max(0, $j['quiet']) : 0) : null;
}

/**
 * A job whose process is there (rsJobAlive(), asked by the caller: a process that is gone is rsJournalSettle()'s
 * «interrupted») and silent: running, not finished, not asked to stop, its last sign of life older than OFFICE_JOB_STALE
 */
function rsJobStale(array $j, ?int $now = null): bool
{
    return ($j['result'] ?? '') === 'running' && empty($j['finished']) && empty($j['stop_asked'])
        && jobStale(rsJobLife($j), $now);
}

/**
 * His jobs that went silent, for the Team Lead and the warning: kind (restore, drill), id, minutes without a sign of life
 *
 * @return list<array{kind: string, id: string, minutes: int}>
 */
function rsStaleJobs(): array
{
    $out = [];
    foreach (['restore' => rsRunningJob(), 'drill' => drillRunning()] as $kind => $run) {
        if ($run && !empty($run['stale'])) {
            $out[] = ['kind' => $kind, 'id' => (string) $run['id'], 'minutes' => intdiv(time() - (int) rsJobLife($run), 60)];
        }
    }
    return $out;
}

/**
 * The Team Lead hears of it: a hint while it lasts, nothing for the office to fix (`job`: noting it holds for that job
 * only). One text per kind: his page shows them in its own language, and the words around a kind follow its grammar.
 */
function rsStaleChecks(): array
{
    return array_map(fn (array $s): array => $s['kind'] === 'drill'
        ? finding('job_stale_drill', 'hint', false, ['minutes' => $s['minutes'], 'job' => $s['id']], '#/restore/drill')
        : finding('job_stale', 'hint', false, ['minutes' => $s['minutes'], 'job' => $s['id']], '#/restore/journal'), rsStaleJobs());
}

/** Once a minute whether a job went silent (a small state file or two); true when it looked */
function rsStaleTick(): bool
{
    static $last = null;
    $at = hrtime(true) / 1e9;
    if ($last !== null && $at - $last < RS_STALE_EVERY) {
        return false;
    }
    $last = $at;
    rsStaleTell();
    return true;
}

/**
 * One warning when a job turns silent, never again for that job: remembered in its record (`stale_told`), and written
 * there before the warning goes — a record that can't be written is no warning every minute. Never a kill, a stop request
 * or a new deadline: only the user decides about the job. The record's journal.json only: the job file stays the job's,
 * and the job takes the stamp along when it wakes (rsJournalKeepTold()). The journal's own heartbeat is asked once more
 * just before: a job that has woken meanwhile writes for itself. Returns the ids told.
 *
 * @return list<string>
 */
function rsStaleTell(): array
{
    $told = [];
    foreach (rsStaleJobs() as $s) {
        $file = ($s['kind'] === 'drill' ? drillDir($s['id']) : rsDir($s['id'])) . '/journal.json';
        $j = readJson($file);
        if (!$j || !empty($j['stale_told']) || !rsJobStale($j)) {
            continue;
        }
        $j['stale_told'] = time();
        try {
            writeAtomic($file, jsonEncode($j), 0600, 0, 0);
        } catch (Throwable $e) {
            logLine("Mr. Restori: {$s['id']} - no sign of life for {$s['minutes']} minutes; its record can't be written: " . $e->getMessage());
            continue;
        }
        logLine("Mr. Restori: {$s['id']} - no sign of life for {$s['minutes']} minutes; I leave it alone");
        $lang = officeNotifyLang();
        $kind = officeNotifyText('restore', $s['kind'] === 'drill' ? 'job.kind_drill' : 'job.kind_restore', [], $lang);
        officeNotify(officeNotifyText('restore', 'notify.job_stale', ['kind' => $kind], $lang),
            officeNotifyText('restore', 'notify.job_stale_text', ['kind' => $kind, 'n' => $s['minutes']], $lang),
            'warning', '', officeNotifyLink($s['kind'] === 'drill' ? '#/restore/drill' : '#/restore/journal'), 'restore', 'job_stale');
        $told[] = $s['id'];
    }
    return $told;
}

function rsJobAlive(array $j): bool
{
    $pid = (int) ($j['pid'] ?? 0);
    return $pid > 1 && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'agent.php');
}

function rsJobSummary(array $j): array
{
    $steps = (array) ($j['steps'] ?? []);
    $at = 0;
    foreach ($steps as $i => $s) {
        if (in_array($s['state'] ?? 'pending', ['running', 'ok', 'warning', 'failed'], true)) {
            $at = $i + 1;
        }
    }
    return ['id' => (string) $j['id'], 'kind' => (string) ($j['kind'] ?? ''), 'what' => (string) ($j['what'] ?? ''), 'result' => (string) ($j['result'] ?? ''),
            'started' => $j['started'] ?? null, 'step' => $at, 'steps' => count($steps),
            'stale' => rsJobStale($j), 'heartbeat' => rsJobLife($j)];
}

/**
 * His restores for the page, newest first: kind, what, when, how it went, what he put aside, and whether
 * «Put back» can undo it. A journal still "running" whose job is gone was interrupted (a reboot): said so.
 */
function rsJournals(): array
{
    $ids = array_values(array_filter(@scandir(rsData(), SCANDIR_SORT_DESCENDING) ?: [], fn ($n) => (bool) preg_match(RS_ID_PATTERN, $n)));
    $running = rsRunningJob();
    $out = $filled = [];
    foreach (array_slice($ids, 0, RS_KEEP) as $id) {
        $j = readJson(rsData() . "/$id/journal.json");
        if (!$j) {
            continue;
        }
        if (($running['id'] ?? '') !== $id || ($j['result'] ?? '') === 'interrupted') {
            rsJournalSettle($j);
        }
        $row = rsJournalRow($j);
        $row['fill'] = isset($filled[$row['fill']['share'] ?? '']) ? null : $row['fill'];          // emptied and filled whole since
        $filled += officeFilled($j);
        $out[] = $row;
    }
    // a pull swapped in as its share (gap 6): said on its row — no copy beside it any more, its removal waits for the swap's put back
    foreach ($out as &$row) {
        if ($row['kind'] === 'partner') {
            $row['swapped_by'] = rspSwappedBy($row['id'], $out);
            if (in_array($row['result'], ['ok', 'warnings'], true) && ($row['target']['path'] ?? null) === null && is_string($row['target']['dataset'] ?? null) && ($row['target']['unit'] ?? 'place') !== 'place') {
                $row['target']['path'] = rspPulledPath($row['target']['dataset'], (string) $row['target']['unit']);
            }
        }
        // a swap put back that left its share no folder: Unraid lists it again only once one is there (2026-10-29)
        if ($row['kind'] === 'partner_swap') {
            $row['unlisted'] = rspSwapUnlisted($row);
        }
    }
    unset($row);
    return $out;
}

/**
 * A journal still «queued» or «running» whose job is gone (a power cut, a reboot): interrupted — rewritten so, its
 * step that was running «interrupted» and the ones after it «skipped» (scenario batch D, F10: after a power cut the
 * page drew the wave for a job that was gone), and the job file the page polls too when it names this restore. A
 * journal an older version (1.66.8 and before) already called interrupted, its step left «running», is settled the same
 * way (after a power cut the released agent's first tour can come before an update). True when it was rewritten.
 */
function rsJournalSettle(array &$j): bool
{
    $old = ($j['result'] ?? '') === 'interrupted' && in_array('running', array_map(fn ($s) => is_array($s) ? ($s['state'] ?? '') : '', (array) ($j['steps'] ?? [])), true);
    if (!$old && (!in_array($j['result'] ?? '', ['queued', 'running'], true)
        || ($j['result'] === 'running' && rsJobAlive($j)) || ($j['result'] === 'queued' && time() - (int) ($j['created'] ?? 0) <= 120))) {
        return false;
    }
    $j['result'] = 'interrupted';
    $j['finished'] ??= $j['heartbeat'] ?? time();
    foreach ((array) ($j['steps'] ?? []) as $i => $s) {
        $was = is_array($s) ? ($s['state'] ?? 'pending') : null;
        if ($was === 'running' || $was === 'pending') {
            $j['steps'][$i]['state'] = $was === 'running' ? 'interrupted' : 'skipped';
        }
    }
    try {
        rsJournalWrite($j, (readJson(rsJobFile())['id'] ?? null) === $j['id']);
    } catch (Throwable) {
    }
    return true;
}

/** Did a restore end with something it knew it couldn't bring (RS_GAP_NOTES in its result's words)? Then it is never a plain «done» */
function rsGapKnown(array $j): bool
{
    return array_intersect(RS_GAP_NOTES, array_column((array) ($j['after'] ?? []), 'key')) !== [];
}

/** A journal as the page lists it */
function rsJournalRow(array $j): array
{
    $failed = null;
    foreach ((array) ($j['steps'] ?? []) as $i => $s) {
        if (($s['state'] ?? '') === 'failed') {
            $failed = ['n' => $i + 1, 'do' => (string) ($s['do'] ?? ''), 'note' => (string) ($s['note'] ?? ''), 'detail' => mb_substr((string) ($s['detail'] ?? ''), 0, 400)];
        }
    }
    return [
        'id'         => (string) $j['id'],
        'kind'       => (string) ($j['kind'] ?? ''),
        'what'       => (string) ($j['what'] ?? ''),
        'method'     => $j['method'] ?? null,
        'target'     => (array) ($j['target'] ?? []),
        'created'    => (int) ($j['created'] ?? 0),
        'started'    => $j['started'] ?? null,
        'finished'   => $j['finished'] ?? null,
        'result'     => (string) ($j['result'] ?? ''),
        'reason'     => $j['reason'] ?? null,
        'reason_params' => (array) ($j['reason_params'] ?? []),
        'failed'     => $failed,
        'aside'      => array_values((array) ($j['aside'] ?? [])),
        'putback_of' => $j['putback_of'] ?? null,
        'putback'    => rsPutbackInfo($j),
        'can_putback' => rsCanPutback($j),
        'starts'     => rsUndoSteps($j) === [] ? rsLeftStopped($j) : [],        // all its «Put back» would do: start what he left stopped
        'after'      => (array) ($j['after'] ?? []),
        // a copy cut midway, not removed yet: said on the page, «Put back» removes it
        'unfinished' => in_array($j['result'] ?? '', ['failed', 'interrupted'], true) && !in_array($j['putback']['result'] ?? '', ['ok', 'warnings'], true)
            ? array_column(rsUnfinishedOf((array) ($j['steps'] ?? [])), 'path') : [],
        // a whole share's copy that broke off: not complete, «Continue copying…» — or continued by that restore
        'fill'       => officeFillOpen($j),
        'continue_of' => $j['continue_of'] ?? null,
        'continued'  => is_array($j['continued'] ?? null) ? $j['continued'] : null,
    ];
}

/**
 * The put back of a restore as its journal row shows it: its id and how it went — and, from its own journal, when it
 * ended and where the restored state went (what it put aside, <x>.putback-<time>). Null when it was never put back.
 */
function rsPutbackInfo(array $j): ?array
{
    $pb = $j['putback'] ?? null;
    if (!is_array($pb) || !is_string($pb['id'] ?? null) || !preg_match(RS_ID_PATTERN, $pb['id'])) {
        return null;
    }
    $out = ['id' => $pb['id'], 'result' => (string) ($pb['result'] ?? ''), 'finished' => null, 'aside' => []];
    $other = readJson(rsData() . "/{$pb['id']}/journal.json");
    if ($other) {
        $out['finished'] = $other['finished'] ?? null;
        foreach ((array) ($other['aside'] ?? []) as $a) {
            if (is_array($a) && is_string($a['from'] ?? null) && is_string($a['to'] ?? null)) {
                $out['aside'][] = ['from' => $a['from'], 'to' => $a['to']];
            }
        }
    }
    return $out;
}

/** Can «Put back» undo this restore? Something of it was done and can be undone, and it wasn't put back yet */
function rsCanPutback(array $j): bool
{
    // a Kopia restore replaces nothing — except one path of it swapped in (1.72): that one goes back like step 4's
    $kopiaAll = ($j['kind'] ?? '') === 'kopia' && (($j['target']['path'] ?? '') === '' || ($j['target']['mode'] ?? '') === 'stage');
    if (($j['kind'] ?? '') === 'putback' || ($kopiaAll && !rsUnfinishedOf((array) ($j['steps'] ?? []))) || !in_array($j['result'] ?? '', ['ok', 'warnings', 'failed', 'interrupted'], true)) {
        return false;
    }
    if (is_array($j['continued'] ?? null) && ($j['continued']['result'] ?? '') !== 'refused') {
        return false;                       // continued by another restore: that one's «Put back» has all of it
    }
    // a swap's put back that failed (its set-aside dataset busy) leaves the swap standing: offered again (review H2)
    $again = ($j['kind'] ?? '') === 'partner_swap' && in_array($j['putback']['result'] ?? '', ['failed', 'interrupted'], true);
    if (is_array($j['putback'] ?? null) && !in_array($j['putback']['result'] ?? '', ['refused'], true) && !$again) {
        return false;
    }
    return rsUndoSteps($j) !== [] || rsLeftStopped($j) !== [];
}

/**
 * The containers a restore stopped and didn't start again (its stop steps' `stopped` less its start steps' `started`,
 * in their order): what its «Put back» starts — never one it started again that someone stopped since.
 *
 * @return list<string>
 */
function rsLeftStopped(array $j): array
{
    $left = $before = [];
    foreach ((array) ($j['steps'] ?? []) as $s) {
        // a broken-off copy continued and broken off again: what the one before had left stopped still is
        foreach (is_array($s) && !in_array($s['state'] ?? '', ['ok', 'warning'], true) ? (array) ($s['continue']['left'] ?? []) : [] as $c) {
            $before[] = (string) $c;
            $left[(string) $c] = true;
        }
        if (!is_array($s) || !in_array($s['state'] ?? '', ['ok', 'warning', 'failed'], true)) {
            continue;
        }
        foreach (($s['do'] ?? '') === 'stop' ? (array) ($s['stopped'] ?? []) : [] as $c) {
            $left[(string) $c] = true;
        }
        foreach (($s['do'] ?? '') === 'start' ? (array) ($s['started'] ?? []) : [] as $c) {
            unset($left[(string) $c]);
        }
    }
    return array_values(array_unique(array_intersect(array_merge($before, array_map('strval', (array) ($j['stopped'] ?? []))), array_map('strval', array_keys($left)))));
}

/**
 * A database's put back, from its restore's plan (any version): the steps before and after the safety dump is played back
 * never start the database — it must run (step db_running) unless the restore itself left it stopped; after the fresh way's
 * swap of its folder it starts again only when this put back stopped it (only_stopped). Plans of 1.66.8 and before said
 * «start» there (item 7 of the wave-2 fixes: a database someone stopped in between was started).
 *
 * @return array{0: list<array>, 1: list<array>}
 */
function rsPutbackDbSteps(array $pre, array $post, string $db, array $also): array
{
    $mine = fn (array $s): bool => ($s['do'] ?? '') === 'start' && empty($s['only_stopped']);
    $pre = array_map(fn (array $s): array => !$mine($s) ? $s : (in_array($db, (array) $s['containers'], true) && !in_array($db, $also, true)
        ? ['do' => 'db_running', 'container' => $db] : ['only_stopped' => true] + $s), $pre);
    $post = array_map(fn (array $s): array => $mine($s) ? ['only_stopped' => true] + $s : $s, $post);
    return [$pre, $post];
}

/** The last lines of a restore's log; one of many thousand names is never read whole */
function rsLogTail(string $id, int $lines = 300): array
{
    $file = rsDir($id) . '/log.txt';
    $at = max(0, (int) @filesize($file) - (1 << 20));
    $all = explode("\n", rtrim((string) @file_get_contents($file, false, null, $at), "\n"));
    if ($at > 0) {
        array_shift($all);              // begun in the middle of a line
    }
    return array_values(array_slice($all === [''] ? [] : $all, -$lines));
}

/** A journal for the page: its steps and the end of its log; `names`: the lists the journal holds only the beginning of, `file` the whole log */
function rsJournalGet(string $id): array
{
    $j = rsJournal($id);
    if (!$j) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    rsJournalSettle($j);
    clearstatcache();
    return ['ok' => true, 'journal' => $j, 'row' => rsJournalRow($j), 'log' => rsLogTail($id), 'names' => (object) rsStepNames($j), 'file' => rsDir($id) . '/log.txt'];
}

/**
 * The engine's lock (state/lock, engine 2.20), taken without waiting: opened for appending (never
 * truncating, like the engine's >>), touched, and noted in state/lock-holder.json (a new file + rename).
 * Busy: who holds it instead of a handle.
 *
 * @return resource|array
 */
function rsLockTake(string $what, string $mode): mixed
{
    $state = rsUbData() . '/state';
    if (!is_dir($state)) {
        @mkdir($state, 0700, true);
    }
    $file = "$state/lock";
    $h = is_link($file) ? false : @fopen($file, 'a');
    if (!$h) {
        return ['holder' => 'other', 'what' => '', 'run' => ''];
    }
    if (!flock($h, LOCK_EX | LOCK_NB)) {
        fclose($h);
        return backupLockHolder(rsUbData()) ?? ['holder' => 'other', 'what' => '', 'run' => ''];
    }
    @touch($file);
    writeAtomic("$state/lock-holder.json", jsonEncode(['holder' => 'restore', 'mode' => $mode, 'what' => $what,
        'pid' => getmypid(), 'started' => time(), 'version' => AGENT_VERSION]), 0600, 0, 0);
    return $h;
}

/** Gives the lock back; the note goes only while it is still his own (same pid) */
function rsLockRelease(mixed $h): void
{
    $note = rsUbData() . '/state/lock-holder.json';
    if ((int) (readJson($note)['pid'] ?? 0) === getmypid()) {
        @unlink($note);
    }
    if (is_resource($h)) {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

/** Why no restore can start now — one at a time, never while the engine's lock is held — or null */
function rsBusy(): ?array
{
    $run = rsRunningJob();
    if ($run) {
        return ['key' => 'restore_busy_restore', 'params' => ['what' => $run['what']]];
    }
    $h = backupLockHolder(rsUbData());
    return $h ? ['key' => 'restore_busy_' . $h['holder'], 'params' => ['what' => $h['what'], 'run' => $h['run']]] : null;
}

// ===================================================================== restoring: the plans

/** The time in the names of what he puts aside — the preview's, when the page sends it back (≤ a day old) */
function rsStampOf(array $r): string
{
    $s = $r['stamp'] ?? null;
    if (is_string($s) && preg_match(RS_STAMP, $s)) {
        $t = DateTime::createFromFormat('Ymd-His', $s)?->getTimestamp();
        if ($t && $t <= time() + 60 && $t >= time() - 86400) {
            return $s;
        }
    }
    return date('Ymd-His');
}

function rsPlanBase(string $kind, string $what, array $target): array
{
    return ['kind' => $kind, 'what' => $what, 'target' => $target, 'method' => null, 'steps' => [], 'blockers' => [], 'notes' => [],
            'after' => [], 'aside' => [], 'stops' => [], 'downtime' => null, 'sizes' => null, 'options' => null,
            'putback_pre' => [], 'putback_post' => [], 'putback_of' => null, 'continue_of' => null];
}

/**
 * What a restore will do, from a fresh look at the server — every id and path checked against it. The
 * preview shows it; the start builds it again and runs it only when its token is the one the user saw
 * (same steps, same names of what goes aside) and nothing blocks it.
 */
function rsPlan(array $r): array
{
    $kind = textField($r, 'kind');
    $stamp = rsStampOf($r);
    // an earlier version's package is read under a mount of the office's own (rsPlanVersion(), tag `plan`): what the plan
    // names in it named again as his lists do (the snapshot's .zfs folder; the job mounts it again), then let go
    try {
        $plan = rsPlanKind($kind, $r, $stamp);
        $plan = rsSnapReadBack($plan, rsSnapReadBackMap());
        $plan = rsfPlanWrap($plan);        // steps that read a USB disk of plain files: the disk's own two steps around them
    } finally {
        rsSnapReadRelease('plan');
        rsfReleaseAll();                   // a disk opened for the plan: let go (the agent keeps it a moment for the next click)
    }
    return rsPlanSeal($plan, $stamp);
}

function rsPlanKind(string $kind, array $r, string $stamp): array
{
    return match ($kind) {
        'db'      => rsPlanDb($r, $stamp),
        'sqlite'  => rsPlanSqlite($r, $stamp),
        'files'   => rsPlanFiles($r, $stamp),
        'config'  => rsPlanConfig($r, $stamp),
        'vm'      => rsPlanVm($r, $stamp),
        'kopia'   => rsPlanKopia($r, $stamp),
        'pick'    => rsPlanPick($r, $stamp),
        'putback' => rsPlanPutback($r, $stamp),
        'continue' => rsPlanContinue($r, $stamp),
        'usb_place' => rsfPlanPlace($r, $stamp),
        'target_start' => rsfPlanStart($r, $stamp),
        'partner' => rsPlanPartner($r, $stamp),
        'partner_start' => rsPlanPartnerStart($r, $stamp),
        'partner_swap' => rsPlanPartnerSwap($r, $stamp),
        'libvirt' => rsPlanLibvirt($r, $stamp),
        default   => throw new Problem('unknown_target', ['target' => $kind]),
    };
}

/** Who else holds the lock, and the token over what will be done */
function rsPlanSeal(array $plan, string $stamp): array
{
    $plan['stamp'] = $stamp;
    $busy = rsBusy();
    if ($busy) {
        array_unshift($plan['blockers'], $busy);
    }
    $plan['token'] = sha1(jsonEncode([$plan['kind'], $stamp, $plan['target'], $plan['steps']]));
    return $plan;
}

/** An app and its package (tonight's, or an earlier night's from the backup place's snapshots: "version") */
function rsPlanApp(array $r): array
{
    $id = textField($r, 'app');
    [$settings, $ctx, $place] = rsPlanPlace();
    $list = $place['found'] ? rsPackages($place['base'], true)['apps'] : [];
    $app = array_values(array_filter($list, fn ($p) => $p['id'] === $id))[0] ?? null;
    if (!$app) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    [$pkg, $version] = rsPlanVersion($r, $place, 'app', $app);
    return [$settings, $ctx, $place, $app, $pkg, $version];
}

/** The engine's settings, a fresh look at the server, the backup place — never on a sleeping disk */
function rsPlanPlace(): array
{
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = rsContext($settings);
    $place = rsPlace($settings, $ctx);
    if ($place['asleep']) {
        throw new Problem('restore_place_asleep');
    }
    return [$settings, $ctx, $place];
}

/** @return array{0: array, 1: ?array} the package to restore from, and the earlier night it comes from (null: tonight's) */
function rsPlanVersion(array $r, array $place, string $kind, array $current): array
{
    $want = $r['version'] ?? null;
    if (!is_string($want) || $want === '') {
        return [$current, null];
    }
    foreach (rsVersionList($place, $kind, $current['id'], $current['run'], (string) ($current['path'] ?? '')) as $v) {
        if ($v['snap'] === $want) {
            // in a ZFS snapshot: read under a mount of the office's own while the plan is made (rsPlan() names it back)
            $dir = rsSnapReal((string) $v['path'], 'plan');
            $m = $dir !== null ? readJson("$dir/manifest.json") : null;
            if ($m) {
                return [$kind === 'app' ? rsAppPackage($m, $current['id'], $dir) : rsVmPackage($m, $current['id'], $dir), $v];
            }
        }
    }
    throw new Problem('unknown_target', ['target' => $want]);
}

/**
 * The containers on the server right now: name => running (not cached: a plan needs the truth). Through houseDocker():
 * a plan is made in the agent's round — a silent Docker refuses it at once, never a plan as if there were none (B15)
 */
function rsContainersNow(): ?array
{
    [$exit, $out] = houseDocker(['ps', '-a', '--format', '{{.Names}}\t{{.State}}']);
    if ($exit === 124) {
        throw new Problem('docker_silent');
    }
    if ($exit !== 0) {
        return null;                // Docker isn't running: no container is «missing» — the plan says so (T12)
    }
    $all = [];
    foreach (rows($out) as $f) {
        if (count($f) >= 2) {
            $all[$f[0]] = $f[1] === 'running';
        }
    }
    return $all;
}

/** The uncompressed size of a .gz (its trailer; exact below 4 GB), 0 when unknown */
function rsGzSize(string $file): int
{
    $size = (int) @filesize($file);
    $h = $size > 18 ? @fopen($file, 'rb') : false;
    if (!$h) {
        return 0;
    }
    fseek($h, -4, SEEK_END);
    $isize = unpack('V', (string) fread($h, 4))[1] ?? 0;
    fclose($h);
    return $isize >= $size ? $isize : 0;          // a wrapped (> 4 GB) size is smaller than the file
}

/** Is a dataset's mountpoint inherited (so a rename moves it along)? */
function rsZfsInherited(string $ds): bool
{
    if (isset($GLOBALS['rs']['inherited'])) {
        return ($GLOBALS['rs']['inherited'])($ds);           // tests: no zfs
    }
    [$exit, $out] = run(['zfs', 'get', '-H', '-o', 'source', 'mountpoint', $ds], 20);
    $src = trim($out);
    return $exit === 0 && ($src === 'default' || str_starts_with($src, 'inherited'));
}

/** Free bytes where a place lies: ZFS by its dataset, else the file system */
function rsFree(array $place): ?int
{
    if (($place['dataset'] ?? null) !== null) {
        [$exit, $out] = run(['zfs', 'list', '-Hp', '-o', 'avail', $place['dataset']], 20);
        return $exit === 0 && ctype_digit(trim($out)) ? (int) trim($out) : null;
    }
    $free = @disk_free_space(dirname($place['live']));
    return $free === false ? null : (int) $free;
}

/** The variables a dump of the package logs in with — names only, and only those of RS_ENV_VARS */
function rsLogin(array $d): array
{
    $ok = fn (string $v): string => in_array($v, RS_ENV_VARS, true) ? $v : '';
    return match ($d['type']) {
        'postgres' => ['login' => 'user', 'user_var' => $ok($d['user_var'] ?? '') ?: 'POSTGRES_USER', 'password_var' => $ok($d['password_var'] ?? '') ?: 'POSTGRES_PASSWORD'],
        'mariadb'  => ($d['login'] ?? '') === 'user' && $ok($d['user_var'] ?? '') !== '' && $ok($d['password_var'] ?? '') !== ''
            ? ['login' => 'user', 'user_var' => $d['user_var'], 'password_var' => $d['password_var']]
            : ['login' => 'root', 'user_var' => '', 'password_var' => $ok($d['password_var'] ?? '') ?: 'MARIADB_ROOT_PASSWORD'],
        'mongodb'  => ($d['login'] ?? '') === 'none' ? ['login' => 'none', 'user_var' => '', 'password_var' => '']
            : ['login' => 'root', 'user_var' => $ok($d['user_var'] ?? '') ?: 'MONGO_INITDB_ROOT_USERNAME', 'password_var' => $ok($d['password_var'] ?? '') ?: 'MONGO_INITDB_ROOT_PASSWORD'],
        default    => throw new Problem('unknown_target', ['target' => (string) $d['type']]),
    };
}

/**
 * Are an app's dumps only the spare — every database of them keeps its data in a folder that came back with the app, whole?
 * Then «play them once the app runs» would put older data over the newer folder (2026-12-16, a trial): they are for a
 * database that doesn't start with its folder. $m: the package's manifest, $dumps: the dumps that lie there (file names),
 * $parts: the folders that come (share/path), $missed: paths a backup couldn't read, $holds: does that folder (share/path)
 * hold anything there (a dataset of its own inside a share can come as an empty folder). Anything not known for sure — a
 * volume, an image whose data folder isn't known, a dump of no container of it — is no spare: the old word stays.
 *
 * @param list<string> $dumps
 * @param list<string> $parts
 * @param list<string> $missed
 */
function rsDumpsSpare(array $m, array $dumps, array $parts, array $missed, callable $holds): bool
{
    $pk = rsAppPackage($m, 'x', '/nonexistent');
    $of = array_column($pk['dumps'], 'container', 'file');
    $boxes = array_column($pk['containers'], null, 'name');
    $envs = array_column(array_filter((array) ($m['containers'] ?? []), 'is_array'), 'inspect', 'name');
    foreach ($dumps as $f) {
        $c = $boxes[$of["db/$f"] ?? ''] ?? null;
        if ($c === null) {
            return false;
        }
        $data = match ($c['db']) {
            'mariadb'  => str_contains($c['image'], 'linuxserver/') ? '/config/databases' : '/var/lib/mysql',
            'postgres' => '/var/lib/postgresql/data',
            'mongodb'  => '/data/db',
            default    => '',
        };
        foreach ($c['db'] === 'postgres' ? (array) ($envs[$c['name']]['Config']['Env'] ?? []) : [] as $e) {
            $data = is_string($e) && str_starts_with($e, 'PGDATA=/') ? rtrim(substr($e, 7), '/') : $data;
        }
        // the bind nearest to the data folder: that one holds it
        $best = null;
        foreach ($data === '' ? [] : $c['binds'] as $b) {
            $dst = rtrim($b['dest'], '/');
            $best = $dst !== '' && under($data, $dst) && ($best === null || strlen($dst) > strlen($best['dest'])) ? ['dest' => $dst] + $b : $best;
        }
        $rel = $best === null ? null : rsfDiskRel($best['source']);
        if ($rel === null || !array_filter($parts, fn ($p) => under($rel, $p)) || array_filter($missed, fn ($p) => under($p, $rel) || under($rel, $p)) || !$holds($rel)) {
            return false;
        }
    }
    return $dumps !== [];
}

/**
 * The host folder a Postgres container keeps its cluster in — the bind that holds PGDATA — as it lies
 * on its pool or disk, for the fresh way: ['path', 'source', 'base', 'dataset' (its own dataset, or null)],
 * or ['why' => inspect|inside|volume|share|asleep|spread|missing|inner|mountpoint] when there is none to
 * put aside.
 */
function rsDbFolder(string $c, array &$ctx): array
{
    $inspect = houseInspect($c);
    if (!$inspect) {
        return ['why' => 'inspect'];
    }
    $pgdata = '/var/lib/postgresql/data';
    foreach ((array) ($inspect['Config']['Env'] ?? []) as $e) {           // only PGDATA is looked at
        if (is_string($e) && str_starts_with($e, 'PGDATA=') && str_starts_with(substr($e, 7), '/')) {
            $pgdata = rtrim(substr($e, 7), '/');
        }
    }
    $best = null;
    foreach ((array) ($inspect['Mounts'] ?? []) as $m) {
        $dst = rtrim((string) ($m['Destination'] ?? ''), '/');
        if ($dst !== '' && under($pgdata, $dst) && ($best === null || strlen($dst) > strlen(rtrim((string) $best['Destination'], '/')))) {
            $best = $m;
        }
    }
    if (!$best) {
        return ['why' => 'inside'];
    }
    if (($best['Type'] ?? '') !== 'bind') {
        return ['why' => 'volume'];
    }
    $src = rtrim((string) ($best['Source'] ?? ''), '/');
    $places = rsLocate($src, $ctx);
    if (!$places) {
        return ['why' => 'share', 'source' => $src];
    }
    if (array_filter($places, fn ($p) => $p['asleep'])) {
        return ['why' => 'asleep', 'source' => $src];
    }
    $there = array_values(array_filter($places, fn ($p) => $p['exists']));
    if (count($there) !== 1) {
        return ['why' => $there ? 'spread' : 'missing', 'source' => $src];
    }
    $p = $there[0];
    if ($p['inner']) {
        return ['why' => 'inner', 'source' => $src];
    }
    $ds = null;
    if ($p['own_dataset']) {
        if (!rsZfsInherited((string) $p['dataset'])) {
            return ['why' => 'mountpoint', 'source' => $src];
        }
        $ds = $p['dataset'];
    }
    return ['path' => $p['live'], 'source' => $src, 'base' => $p['base'], 'dataset' => $ds, 'fs' => $p['fs'], 'place' => $p];
}

/**
 * Step 2 — a database back from its dump. First a safety dump of what the database holds now (into
 * <backup place>/restore/<app>/<time>/), then the app's other containers stop (the database not).
 *
 * Postgres (the dumps are pg_dumpall of the whole cluster): the fresh way whenever the cluster's folder
 * can be put aside — the database container stops, its folder goes aside as it is, it starts on an empty
 * folder (initdb from its own environment), the dump goes in, then the app starts. That is how
 * PostgreSQL wants a pg_dumpall played back (into a fresh cluster), it is the only way Immich documents,
 * and the old cluster stays untouched aside: «Put back» swaps the folders back. pg_restore doesn't apply
 * (the dumps are plain SQL); dropping and recreating in place is the fallback where the folder can't be put
 * aside (a Docker volume, a folder spread over disks) — never for Immich.
 * MariaDB/MySQL and MongoDB: in place (their dumps drop and recreate what they hold; MariaDB's users live
 * outside the dumps, so a fresh server would lose them), the safety dump being the way back. A MariaDB database that surely
 * isn't there yet has nothing to save (rsDoDump()): the dump creates it.
 * A stopped database blocks: a dump only goes into a running one, and he never starts a container —
 * the user starts it on Unraid's Docker page and looks again.
 */
function rsPlanDb(array $r, string $stamp): array
{
    [, $ctx, $place, $app, $pkg, $version] = rsPlanApp($r);
    return rsPlanDbFor($ctx, $place, $app, $pkg, $version, textField($r, 'file'), $stamp);
}

/** The plan for one dump of a package (the place: its base; the app: id, name, nextcloud) */
function rsPlanDbFor(array &$ctx, array $place, array $app, array $pkg, ?array $version, string $file, string $stamp): array
{
    $dump = array_values(array_filter($pkg['dumps'], fn ($d) => $d['file'] === $file))[0] ?? null;
    if (!$dump || !preg_match(RS_NAME_PATTERN, $dump['container'])) {
        throw new Problem('unknown_target', ['target' => $file]);
    }
    $c = $dump['container'];
    $type = $dump['type'];
    $path = "{$pkg['path']}/{$dump['file']}";
    $plan = rsPlanBase('db', $app['name'], ['app' => $app['id'], 'file' => $file, 'version' => $version['snap'] ?? null, 'container' => $c, 'type' => $type]);
    $plan['source'] = ['path' => $path, 'time' => $dump['time'], 'bytes' => $dump['bytes'], 'version' => $version['run_time'] ?? null];
    if (!is_file($path)) {
        $plan['blockers'][] = ['key' => 'restore_file_gone', 'params' => ['path' => $path]];
        return $plan;
    }
    if ($type === 'mariadb' && !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', (string) $dump['db'])) {
        $plan['blockers'][] = ['key' => 'restore_db_name', 'params' => ['file' => $file]];
        return $plan;
    }
    $now = rsContainersNow();
    if ($now === null) {
        $plan['blockers'][] = ['key' => 'restore_docker_off', 'params' => ['container' => $c]];
        return $plan;
    }
    if (!isset($now[$c])) {
        $plan['blockers'][] = ['key' => 'restore_container_missing', 'params' => ['container' => $c]];
        return $plan;
    }
    if (!$now[$c]) {        // a dump only goes into a running database — and he never starts a container: the user does
        $plan['blockers'][] = ['key' => 'restore_db_stopped', 'params' => ['container' => $c]];
        return $plan;
    }
    $login = rsLogin($dump);
    $immich = (bool) array_filter($pkg['containers'], fn ($x) => stripos($x['image'], 'immich') !== false);
    $others = array_values(array_filter(array_column($pkg['containers'], 'name'), fn ($n) => $n !== $c && isset($now[$n]) && preg_match(RS_NAME_PATTERN, $n)));
    $method = 'inplace';
    $folder = null;
    if ($type === 'postgres') {
        $folder = rsDbFolder($c, $ctx);
        if (isset($folder['path'])) {
            $method = 'fresh';
        } elseif ($immich) {
            $plan['blockers'][] = ['key' => 'restore_immich_folder', 'params' => ['why' => $folder['why'], 'source' => $folder['source'] ?? '']];
        } else {
            $plan['notes'][] = ['key' => 'note.db_no_folder', 'params' => ['why' => $folder['why'], 'source' => $folder['source'] ?? '']];
        }
    }
    $plan['method'] = $method;
    $db = $type === 'mariadb' ? (string) $dump['db'] : null;
    $safetyRoot = $place['safety'] ?? "{$place['base']}/restore";      // a place pulled from a partner is read-only: his own folder then
    $safety = "$safetyRoot/{$app['id']}/$stamp/" . basename($dump['file']);
    $base = ['type' => $type, 'container' => $c, 'db' => $db] + $login;
    $steps = [['do' => 'dump', 'file' => $safety] + $base];
    $plan['aside'][] = ['what' => 'safety_dump', 'from' => $c, 'to' => $safety];
    if ($others) {
        $steps[] = ['do' => 'stop', 'containers' => $others];
    }
    if ($method === 'fresh') {
        $aside = rsBeside($folder['path'], "aside-$stamp");
        $ds = $folder['dataset'];
        $steps[] = ['do' => 'stop', 'containers' => [$c]];
        $steps[] = ['do' => 'aside', 'path' => $folder['path'], 'to' => $aside, 'dataset' => $ds, 'to_dataset' => $ds ? "$ds.aside-$stamp" : null];
        $steps[] = ['do' => 'fresh', 'path' => $folder['path'], 'like' => $aside, 'dataset' => $ds];
        $steps[] = ['do' => 'start', 'containers' => [$c], 'need' => true];
        $steps[] = ['do' => 'ready', 'tcp' => true] + $base + ['timeout' => 300];
        $plan['aside'][] = ['what' => 'db_folder', 'from' => $folder['path'], 'to' => $aside];
        $free = rsFree($folder['place']);
        $plan['sizes'] = ['need' => rsGzSize($path) ?: null, 'free' => $free, 'measuring' => false, 'what' => 'db'];
        $plan['putback_pre'] = array_values(array_filter([$others ? ['do' => 'stop', 'containers' => $others] : null, ['do' => 'stop', 'containers' => [$c]]]));
        $plan['putback_post'] = array_values(array_filter([['do' => 'start', 'containers' => [$c], 'need' => true], ['do' => 'ready'] + $base + ['timeout' => 300],
                                                           $others ? ['do' => 'start', 'containers' => $others, 'only_stopped' => true] : null]));
    } else {
        $plan['putback_pre'] = array_values(array_filter([['do' => 'start', 'containers' => [$c], 'need' => true], ['do' => 'ready'] + $base + ['timeout' => 180],
                                                          $others ? ['do' => 'stop', 'containers' => $others] : null]));
        $plan['putback_post'] = $others ? [['do' => 'start', 'containers' => $others, 'only_stopped' => true]] : [];
    }
    $steps[] = ['do' => 'play', 'file' => $path, 'immich' => $immich, 'method' => $method, 'safety' => $safety,
                'putback_file' => "$safetyRoot/{$app['id']}/{T}/" . basename($dump['file'])] + $base;
    $steps[] = ['do' => 'verify', 'file' => $path] + $base;
    if ($others) {
        $steps[] = ['do' => 'start', 'containers' => $others, 'only_stopped' => true];
    }
    $plan['steps'] = $steps;
    $plan['stops'] = array_values(array_filter(array_merge($others, $method === 'fresh' ? [$c] : []), fn ($n) => $now[$n] ?? false));
    $raw = rsGzSize($path) ?: $dump['bytes'] * 5;
    $plan['downtime'] = (int) ($raw / ($type === 'postgres' ? 25e6 : 15e6)) + ($method === 'fresh' ? 60 : 20);
    $plan['notes'][] = ['key' => 'note.method_' . ($method === 'fresh' ? 'fresh' : "inplace_$type"), 'params' => []];
    if ($immich) {
        $plan['notes'][] = ['key' => 'note.immich', 'params' => []];
    }
    if (!array_filter($pkg['containers'], fn ($x) => !in_array($x['db'], ['mariadb', 'postgres', 'mongodb', 'cache'], true))) {
        $plan['notes'][] = ['key' => 'note.db_alone', 'params' => []];      // a database on its own: its apps are elsewhere
    }
    if ($version) {
        $plan['notes'][] = ['key' => 'note.earlier', 'params' => ['when' => $version['run_time'] ?? $version['time']]];
    }
    if ($dump['kept']) {
        $plan['notes'][] = ['key' => 'note.dump_kept', 'params' => ['when' => $dump['time']]];
    }
    if ($app['nextcloud']) {
        $n = array_values(array_filter($app['nextcloud'], fn ($x) => $x['same_as'] === ''))[0] ?? $app['nextcloud'][0];
        if (($f = rsnFacts($n)) !== null) {                    // the text names a command: only with facts in their shape
            $plan['after'][] = ['key' => 'after.nextcloud', 'params' => $f];
        }
    }
    return $plan;
}

/**
 * A media server's database copies (engine 2.19) — all copies of one server together: the server stops,
 * each database and its -wal/-shm go aside next to it, the copy takes its place with the folder's owner,
 * the server starts again if it ran.
 */
function rsPlanSqlite(array $r, string $stamp): array
{
    [, $ctx, , $app, $pkg, $version] = rsPlanApp($r);
    return rsPlanSqliteFor($ctx, $app, $pkg, $version, textField($r, 'container'), $stamp);
}

function rsPlanSqliteFor(array &$ctx, array $app, array $pkg, ?array $version, string $c, string $stamp): array
{
    $copies = array_values(array_filter($pkg['sqlite'], fn ($q) => $q['container'] === $c));
    if (!$copies || !preg_match(RS_NAME_PATTERN, $c)) {
        throw new Problem('unknown_target', ['target' => $c]);
    }
    $plan = rsPlanBase('sqlite', $app['name'], ['app' => $app['id'], 'container' => $c, 'version' => $version['snap'] ?? null]);
    $now = rsContainersNow();
    if ($now === null) {
        $plan['blockers'][] = ['key' => 'restore_docker_off', 'params' => ['container' => $c]];
        return $plan;
    }
    if (!isset($now[$c])) {
        $plan['blockers'][] = ['key' => 'restore_container_missing', 'params' => ['container' => $c]];
        return $plan;
    }
    $steps = [['do' => 'stop', 'containers' => [$c]]];
    foreach ($copies as $q) {
        $from = "{$pkg['path']}/{$q['file']}";
        $name = basename($q['source']);
        if (!is_file($from) || !preg_match('/^[A-Za-z0-9_.-]+$/D', $name) || !rsSharePath($q['source'], $ctx)) {
            $plan['blockers'][] = ['key' => 'restore_file_gone', 'params' => ['path' => $from]];
            continue;
        }
        // where its folder really lies (a pool or a disk)
        $dir = array_values(array_filter(rsLocate(dirname($q['source']), $ctx), fn ($p) => $p['exists'] || $p['asleep']));
        if (count($dir) !== 1 || $dir[0]['asleep']) {
            $plan['blockers'][] = ['key' => $dir && $dir[0]['asleep'] ? 'restore_asleep' : 'restore_folder_missing', 'params' => ['base' => $dir[0]['base'] ?? '', 'path' => dirname($q['source'])]];
            continue;
        }
        $db = $dir[0]['live'] . "/$name";
        foreach (['', '-wal', '-shm'] as $sfx) {
            $steps[] = ['do' => 'aside', 'path' => "$db$sfx", 'to' => rsBeside("$db$sfx", "aside-$stamp"), 'optional' => true];
            if ($sfx === '' || file_exists("$db$sfx")) {
                $plan['aside'][] = ['what' => 'file', 'from' => "$db$sfx", 'to' => rsBeside("$db$sfx", "aside-$stamp")];
            }
        }
        $steps[] = ['do' => 'put', 'from' => $from, 'to' => $db, 'mode' => 0644, 'owner_like' => $dir[0]['live']];
    }
    $steps[] = ['do' => 'start', 'containers' => [$c], 'only_stopped' => true];
    $plan['steps'] = $steps;
    $plan['stops'] = $now[$c] ? [$c] : [];
    $plan['downtime'] = 15;
    $plan['putback_pre'] = [['do' => 'stop', 'containers' => [$c]]];
    $plan['putback_post'] = [['do' => 'start', 'containers' => [$c], 'only_stopped' => true]];
    if ($version) {
        $plan['notes'][] = ['key' => 'note.earlier', 'params' => ['when' => $version['run_time'] ?? $version['time']]];
    }
    $plan['notes'][] = ['key' => 'note.sqlite', 'params' => []];
    return $plan;
}

/** Which app or VM a folder unit (or a whole share it binds) belongs to (from a fresh look), or null */
function rsUnitOwner(array $state, string $path): ?array
{
    foreach ($state['apps'] ?? [] as $a) {
        foreach (array_merge($a['folders'], $a['shares'] ?? []) as $f) {
            if (($f['path'] ?? null) === $path) {
                return ['kind' => 'app', 'name' => $a['name'], 'id' => $a['id'], 'vm_state' => null, 'nextcloud' => (array) ($a['nextcloud'] ?? [])];
            }
        }
    }
    foreach ($state['vms'] ?? [] as $v) {
        foreach ($v['folders'] as $f) {
            if ($f['path'] === $path) {
                return ['kind' => 'vm', 'name' => $v['name'], 'id' => $v['id'], 'vm_state' => $v['state']];
            }
        }
    }
    return null;
}

/**
 * Step 4 — a folder of an app or VM, or a whole share it binds (all of it or chosen entries at its top), from a
 * moment: a snapshot taken on the share's pools and disks (the engine's on all at once, others maybe on some) —
 * its source is the union of the parts holding it, primary storage first — or what Kopia brought back.
 * It goes back onto the share, not the pool: through /mnt/user/<share>/… (Unraid's shfs places it by the share's
 * settings; an exclusive share's /mnt/user/<share> is the link to its pool). Two ways: «copy» puts the state next
 * to it as <name>.restored-<time> and replaces nothing; «swap» copies it there first (while everything runs), then
 * stops what uses it, puts the live one aside as <name>.aside-<time> (shfs renames it on every pool and disk that
 * has it) and moves the copy into its place — the interruption is seconds. Nothing there (an empty share, a folder
 * that is gone): swap only puts it in place, and is the default. A folder that is a ZFS dataset of its own on one
 * pool stays one (zfs rename, its copy a dataset too). A missing share is never created here: Unraid does that.
 * A sleeping disk is only read with the explicit wake option (then woken first and waited for: rsWake); sizes are
 * measured in the background.
 */
function rsPlanFiles(array $r, string $stamp): array
{
    $path = textField($r, 'path');
    $state = rsScan();
    // an app's or VM's folder (or a share it binds whole) — else a share of his «Shares» tile, owned by nobody (1.72)
    $owner = rsUnitOwner($state, $path) ?? rsShareOwner($state, $path);
    if (!$owner) {
        throw new Problem('unknown_target', ['target' => $path]);
    }
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = rsContext($settings);
    $ctx['old_shares'] = $state['server']['shares'] ?? null;
    $ctx['kopia_restore'] = $state['kopia']['restore']['source'] ?? null;      // never a target (rsGuardPaths())
    $ctx['partners'] = $state['partners'] ?? [];                               // what they keep, by the last look (rspNewerThan())
    $ctx['vm_dirs'] = rsVmDirs((array) ($state['vms'] ?? []));                 // where an empty folder is never a VM's state (rsGapWhy())
    $items = null;
    if (is_array($r['items'] ?? null) && count($r['items']) <= RS_ENTRIES_MAX * 4) {
        $items = array_values(array_unique(array_filter($r['items'], fn ($x) => is_string($x) && $x !== '' && strlen($x) <= 255)));
    }
    $mode = in_array($r['mode'] ?? '', ['copy', 'swap'], true) ? (string) $r['mode'] : '';
    $wake = array_key_exists('wake', $r) && boolField($r, 'wake');        // read, never cast: "false" never wakes a disk
    $plan = rsPlanFilesFor($path, is_string($r['snap'] ?? null) ? $r['snap'] : '', $mode, $wake, $owner, $stamp, $ctx, $items);
    rsPlanWasDataset($plan, $state, $path);
    return ($owner['kind'] ?? '') === 'app' ? rsPlanByHand($plan, $state, (string) $owner['id']) : $plan;
}

/**
 * 2.0.4 (the restore tester, 14): the folder was a dataset of its own at the last backup and isn't one here: what goes to its place is an
 * ordinary folder - said, as from then on it travels with its share and no longer as a unit of its own
 */
function rsPlanWasDataset(array &$plan, array $state, string $path): void
{
    foreach ([...($state['apps'] ?? []), ...($state['vms'] ?? [])] as $x) {
        foreach ($x['folders'] ?? [] as $f) {
            if ($f['path'] === $path && !empty($f['own_ds']) && !rsOwnDataset($f) && $plan['method'] === 'swap' && $plan['steps']) {
                $plan['notes'][] = ['key' => 'note.files_was_dataset', 'params' => ['path' => $path, 'share' => explode('/', $path)[3]]];
                return;
            }
        }
    }
}

/** An app's data comes back, a container of it that came from no template and no compose file doesn't: said in the plan (F39) */
function rsPlanByHand(array $plan, array $state, string $id): array
{
    $app = array_values(array_filter((array) ($state['apps'] ?? []), fn ($a) => $a['id'] === $id))[0] ?? null;
    $note = $app && rsaByHand($app) ? rsaByHandNote($app, rsContainersNow()) : null;
    if ($note !== null) {
        $plan['notes'][] = $note;
    }
    return $plan;
}

/**
 * The plan of step 4 for a unit /mnt/user/<share>/<folder> or /mnt/user/<share> (whole): $mode '' = the default
 * (swap when nothing is there to replace, else copy); $items = the chosen entries of a whole share (null: all).
 */
function rsPlanFilesFor(string $path, string $momentId, string $mode, bool $wake, array $owner, string $stamp, array &$ctx, ?array $items = null): array
{
    $sp = rsSharePath($path, $ctx);
    if (!$sp || $sp[2] !== null || str_contains($sp[1], '/') || !str_starts_with($path, '/mnt/user/')) {
        throw new Problem('unknown_target', ['target' => $path]);
    }
    [$share, $rel] = $sp;
    $whole = $rel === '';
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $plan = rsPlanBase('files', $owner['name'], ['path' => $path, 'snap' => $momentId, 'mode' => $mode, 'wake' => $wake,
                                                 'owner' => $owner['kind'], 'id' => $owner['id'], 'items' => null]);
    $now = rsShareNow($share, $ctx);
    // asked for («wake» ticked): the share's sleeping parts are woken first — and waited for — then looked into
    $woke = null;
    if ($wake && $now['state'] !== 'missing') {
        $sleeping = array_values(array_filter(rsShareBases($share, $ctx), fn ($b) => baseAsleep((string) $b, $ctx['asleep'] ?? [])));
        $woke = rsWake($sleeping, $ctx);
        if ($woke['woken']) {
            $ctx['now'] = [];
            $now = rsShareNow($share, $ctx);         // its top folders were not looked into while it slept
            // a woken ZFS pool: its datasets and snapshots listed now (the look before left the sleeping pools out)
            $zpools = array_values(array_filter($woke['woken'], fn ($b) => ($ctx['fs'][$b] ?? '') === 'zfs'));
            if ($zpools) {
                rsContextZfs($ctx, $zpools);
            }
        }
    }
    $plan['share_now'] = $now;
    $plan['woke'] = $woke;
    $plan['fill_open'] = officeOpenFills(rsData())[$share] ?? null;      // a copy into this share broke off and wasn't continued: said
    $places = rsLocate($path, $ctx);
    $asleep = array_values(array_map(fn ($p) => $p['base'], array_filter($places, fn ($p) => $p['asleep'])));
    // a part still asleep: tick «wake» — or, ticked, it didn't answer
    $sleepy = fn (): array => ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $asleep)]];
    $moments = rsMoments($places, array_merge(rsKopiaRestored($path, $ctx), rspRestored($path), rsFilesStates($path, $owner, $ctx)));
    $gapEntry = $whole ? rsGapEntry($ctx, $share, $places) : null;
    // (its own ZFS snapshots: rsLocate() left those out already)
    $gap = $gapEntry ?? function (string $n, string $at, array $part) use (&$ctx, $path): ?string { return rsGapWhy($ctx, $path, null, rsGapRun($ctx, $part)); };
    rsMomentHolds($moments, $whole, $gap);
    $gapKeys = [];
    if (!$whole && ($gaps = array_merge(...array_map('array_values', array_column($places, 'gaps'))))) {
        foreach ($places as $p) {
            $gapKeys += array_intersect_key($p['gap_times'], $p['gaps']);
        }
        $plan['notes'][] = ['key' => in_array('dataset', $gaps, true) ? 'note.files_gap_snaps' : 'note.files_gap_snaps_vm', 'warn' => true,
                            'params' => ['n' => count($gaps), 'path' => $path, 'when' => max($gapKeys)]];
    }
    // gone here: does a partner keep a newer state than any of these? (the restore tester, 4)
    $isGone = $whole ? in_array($now['state'], ['missing', 'empty'], true)
        : !$asleep && !array_filter($places, fn ($p) => $p['exists'] && (!is_dir($p['live']) || is_link($p['live']) || rsDirHasEntries($p['live'])));
    if ($isGone) {
        $offered = array_values(array_filter($moments, fn ($m) => $m['holds'] !== []))[0] ?? null;
        $gapKeys += array_column(array_filter($moments, fn ($m) => $m['holds'] === []), 'time', 'key');       // the share was empty then: so is its copy
        $plan['newer_at'] = rspNewerThan($ctx, $path, $owner, $offered, $gapKeys);
    }
    $plan['options'] = [
        'moments' => array_map(fn ($m) => ['id' => $m['id'], 'name' => $m['name'], 'time' => $m['time'], 'ours' => $m['ours'], 'kopia' => $m['kopia'],
                                           'aside' => $m['aside'] ?? null, 'partner' => $m['partner'] ?? null, 'usb' => $m['usb'] ?? null,
                                           'bases' => array_map('strval', array_keys($m['parts'])), 'holds' => $m['holds'], 'empty' => $m['empty'] ?? null], $moments),
        'parts'   => array_values(array_map(fn ($p) => $p['base'], $places)),
        'asleep'  => $asleep, 'woken' => $woke['woken'] ?? [], 'vm' => $owner['kind'] === 'vm', 'whole' => $whole, 'share' => $share,
        'entries' => null, 'nothing_live' => false,
    ];
    if ($now['state'] === 'missing') {
        $plan['blockers'][] = ['key' => 'restore_share_missing', 'params' => ['share' => $share]];
        $plan['options']['asleep'] = [];            // nothing to wake for a share that isn't there
        return $plan;
    }
    if (!is_dir($user)) {
        $plan['blockers'][] = ['key' => 'restore_no_user_shares', 'params' => []];
        return $plan;
    }

    // the moment: the one asked for, else the newest that holds something of it — never one whose parts hold nothing, and one
    // where the folder is there but empty only when no other he looked into holds anything (F18). One nobody looked into (older
    // than those) comes last: never chosen unasked before the newest one looked at (the review, R8)
    $moment = null;
    foreach ($momentId !== '' ? $moments : [] as $m) {
        $moment ??= $m['id'] === $momentId ? $m : null;
    }
    foreach ($momentId === '' ? ['full', 'empty', 'unknown'] : [] as $pass) {
        foreach ($moments as $m) {
            $is = $m['holds'] === null ? 'unknown' : ($m['holds'] === [] ? 'nothing' : (!empty($m['empty']) ? 'empty' : 'full'));
            $moment ??= $is === $pass ? $m : null;
        }
    }
    if (!$moment) {
        if ($momentId !== '' && !$asleep) {
            // a moment of the share that doesn't hold this folder (a snapshot counts for a folder only when it holds it,
            // W4-1 — so it isn't among the folder's moments): said so, as before; a moment nobody has is unknown
            $ofShare = !$whole && in_array($momentId, array_column(rsMoments(rsLocate("/mnt/user/$share", $ctx)), 'id'), true);
            if (!$ofShare) {
                throw new Problem('unknown_target', ['target' => $momentId]);
            }
            $plan['blockers'][] = ['key' => 'restore_not_in_snapshot', 'params' => ['path' => $path]];
            return $plan;
        }
        // a part that sleeps may hold it: say so (with «wake»), never "nothing there"
        $plan['blockers'][] = $asleep ? $sleepy()
            : ($momentId === '' && $moments ? ['key' => 'restore_not_in_snapshot', 'params' => ['path' => $path]] : ['key' => 'restore_no_snapshot', 'params' => []]);
        return $plan;
    }
    // a state on a USB disk of plain files: the disk opened now (plugged in? asleep?), the state's folder and record read again
    if (isset($moment['usb'])) {
        $plan['target']['snap'] = $moment['id'];
        $no = rsfMomentOpen($moment, $wake, $usbNotes);
        if ($no !== null) {
            $plan['blockers'][] = $no;
            $plan['options']['asleep'] = $no['key'] === 'restore_files_asleep' ? [(string) $moment['usb']['name']] : $plan['options']['asleep'];    // «wake» offered
            return $plan;
        }
        array_push($plan['notes'], ...$usbNotes);
        $moment['holds'] = null;
    }
    if ($moment['holds'] === null) {
        $one = [$moment];
        rsMomentHolds($one, $whole, $gap);
        $moment = $one[0];
    }
    $plan['target']['snap'] = $moment['id'];
    if (!empty($moment['gap']) && !$moment['holds']) {
        // pulled or fetched, and there it is only the empty place of what isn't in it
        $plan['blockers'][] = ['key' => 'restore_not_in_snapshot', 'params' => ['path' => $path]];
        return $plan;
    }
    if (!empty($moment['empty'])) {
        $other = array_values(array_filter($moments, fn ($m) => $m['id'] !== $moment['id'] && $m['holds'] && empty($m['empty'])))[0] ?? null;
        // «none holds more» only of those he looked into; the others are there to be picked
        $looked = count(array_filter($moments, fn ($m) => $m['holds'] !== null || $m['id'] === $moment['id']));
        $plan['notes'][] = $other !== null ? ['key' => 'note.files_empty_state', 'warn' => true, 'params' => ['path' => $path, 'when' => $other['time']]]
            : ($looked < count($moments) ? ['key' => 'note.files_empty_looked', 'warn' => true, 'params' => ['path' => $path, 'n' => $looked]]
                : ['key' => 'note.files_empty_only', 'warn' => true, 'params' => ['path' => $path]]);
    }
    $plan['moment'] = ['id' => $moment['id'], 'name' => $moment['name'], 'time' => $moment['time'], 'ours' => $moment['ours'], 'kopia' => $moment['kopia'],
                       'aside' => $moment['aside'] ?? null, 'partner' => $moment['partner'] ?? null, 'usb' => $moment['usb'] ?? null, 'parts' => []];
    foreach ($moment['kopia'] ? [] : $places as $p) {
        $b = (string) $p['base'];
        $plan['moment']['parts'][] = ['base' => $b, 'asleep' => $p['asleep'], 'covered' => isset($moment['parts'][$b]), 'holds' => in_array($b, $moment['holds'], true),
            'path' => $moment['parts'][$b]['path'] ?? null, 'content' => !$p['asleep'] && ($whole ? rsDirHasEntries($p['live']) : $p['exists'])];
    }
    if ($moment['kopia']) {
        $plan['moment']['parts'][] = ['base' => 'kopia', 'asleep' => false, 'covered' => true, 'holds' => true, 'path' => $moment['parts']['kopia']['path'], 'content' => false];
    }

    // what comes back: the folder, or the entries at the top of the share in this moment
    $found = $none = [];             // a share's entries: where each lies and what this moment has of it; those it has nothing of
    $guard = rsGuardPaths($ctx['kopia_restore'] ?? null);
    if ($whole) {
        $e = rsfRead((string) ($moment['usb'] ?? null ? $moment['parts']['kopia']['path'] : ''), fn (): array => rsMomentEntries($moment, array_merge(["$user/$share"], array_map(fn ($p) => (string) $p['live'], $places)), $guard, $gapEntry));
        if ($e['office']) {
            $plan['notes'][] = ['key' => 'note.files_office_left', 'warn' => true,
                                'params' => ['names' => implode(', ', array_keys($e['office'])), 'office' => implode(', ', array_unique($e['office']))]];
        }
        $fill = $now['state'] === 'empty' && $mode !== 'copy';       // straight into the empty share, as one copy (rsPlanFill())
        $many = $e['count'] > RS_ENTRIES_MAX;
        if ($many && (!$fill || $items !== null || $asleep)) {
            $plan['blockers'][] = ['key' => 'restore_too_many', 'params' => ['n' => $e['count'], 'max' => RS_ENTRIES_MAX]];
            return $plan;
        }
        $names = array_map('strval', array_keys($e['names']));
        // a dataset of its own here, and none of its own snapshots is of this moment: nothing of it in this state (the restore tester, 11)
        foreach (isset($moment['usb']) || $many ? [] : $names as $n) {
            $found[$n] = [$ip = rsItemPlaces($places, $share, $n, $ctx), rsItemSources($moment, $ip, "/$n")];
            if (!$asleep && !$found[$n][1][0]) {
                $none[] = $e['gaps'][] = $e['ds'][] = $n;
                unset($e['names'][$n]);
                $e['count']--;
            }
        }
        // a btrfs subvolume's place and a dataset's: each in its own words
        $isDs = fn (string $n): bool => in_array((string) preg_replace('/ \([^()]*\)$/D', '', $n), $e['ds'], true) || in_array($n, $e['ds'], true);
        foreach (['gaps', 'gaps_part'] as $k) {
            foreach (['note.files_' . $k => array_filter($e[$k], fn ($n) => !$isDs($n)), 'note.files_ds_' . $k => array_filter($e[$k], $isDs)] as $note => $list) {
                if ($list) {
                    $plan['notes'][] = ['key' => $note, 'warn' => true, 'params' => ['names' => implode(', ', $list)]];
                }
            }
        }
        rsGapHintNote($plan, $moment, $share, array_values(array_diff($names, $none)), $places, $ctx);
        if ($many) {
            return rsPlanFill($plan, $moment, $places, $e, $owner, $ctx);
        }
        if ($e['left']) {
            $plan['notes'][] = ['key' => 'note.files_names_left', 'warn' => true, 'params' => ['n' => count($e['left']), 'names' => implode(', ', $e['left'])]];
        }
    } else {
        $names = [$rel];
        $fill = false;
        if (!empty($moment['empty'])) {
            rsGapHintNote($plan, $moment, $share, $names, $places, $ctx, false);
        }
    }
    $sizes = rsSizes();
    $infos = [];
    // on a USB disk every entry looked at (and measured) in one go: one that falls silent is given up once (rsfRead())
    $usb = !isset($moment['usb']) ? [] : rsfRead((string) $moment['parts']['kopia']['path'], function () use ($names, $moment, $whole): array {
        $at = [];
        foreach ($names as $n) {
            [$src, $covered] = rsItemSources($moment, [], $whole ? "/$n" : '');
            $src && rsfSizeOf((string) $src[0]['path']);
            $at[$n] = [$src, $covered, $src && (!is_dir((string) $src[0]['path']) || is_link((string) $src[0]['path'])) ? 'file' : 'dir', $src ? rsEmptyPlace((string) $src[0]['path']) : null];
        }
        return $at;
    });
    foreach ($names as $n) {
        $ip = $found[$n][0] ?? ($whole ? rsItemPlaces($places, $share, $n, $ctx) : $places);
        [$src, $covered] = $usb[$n] ?? $found[$n][1] ?? rsItemSources($moment, $ip, $whole ? "/$n" : '');
        $live = array_values(array_filter($ip, fn ($p) => !$p['asleep'] && $p['exists']));
        // what holds something now: a file, or a folder with entries (an empty one — or one holding only what the
        // office leaves aside, Ms. Dustdevil's storeroom, a ZFS snapshot folder made visible — counts as nothing there)
        $content = array_values(array_map(fn ($p) => (string) $p['base'],
            array_filter($live, fn ($p) => !is_dir($p['live']) || is_link($p['live']) || rsDirHasEntries($p['live']))));
        $bytes = 0;
        $known = (bool) $src;
        foreach ($src as $s) {
            $sz = rsSizeOf($sizes, $s['path']);
            $b = $sz === null || !empty($sz['upper']) ? null : $sz['bytes'];        // `upper`: not this entry's own size (a USB disk: the whole state's)
            $known = $known && $b !== null;
            $bytes += (int) $b;
        }
        $first = $src && !isset($usb[$n]) ? rsSnapReal((string) $src[0]['path']) : null;     // a ZFS snapshot: under a mount of the office's own
        // does the state hold anything of it? Asked where the source can be read now (a USB disk was read in one go above)
        $empty = isset($usb[$n]) ? $usb[$n][3] : (!$src ? null : !array_filter($src, fn ($s) => ($at = rsSnapReal((string) $s['path'])) === null || !rsEmptyPlace($at)));
        $infos[$n] = ['places' => $ip, 'sources' => $src, 'covered' => $covered, 'live' => $live, 'content' => $content, 'empty' => $empty,
                      'kind' => $usb[$n][2] ?? ($first !== null && (!is_dir($first) || is_link($first)) ? 'file' : 'dir'), 'bytes' => $known ? $bytes : null];
    }
    if ($whole) {
        $plan['options']['entries'] = array_map(fn ($n) => ['name' => $n, 'kind' => $infos[$n]['kind'], 'bases' => array_column($infos[$n]['sources'], 'base'),
            'live' => (bool) $infos[$n]['content'], 'empty' => $infos[$n]['live'] && !$infos[$n]['content'], 'bytes' => $infos[$n]['bytes'],
            'paths' => array_column($infos[$n]['sources'], 'path')] 
            + (in_array($n, $none, true) ? ['none' => true] : [])
            + ($infos[$n]['bytes'] === null && isset($moment['usb']) ? ['unsized' => true] : []), $names);          // (never measured in the background there)
        // what this state doesn't have isn't there to be ticked, whatever was ticked for another one
        $offered = array_values(array_diff($names, $none));
        // empty in this state while something is here: never taken unless the user ticks it (the code review, 2)
        $kept = array_values(array_filter($offered, fn ($n) => $infos[$n]['empty'] && $infos[$n]['content']));
        $chosen = array_values($items === null ? array_diff($offered, $kept) : array_intersect($offered, $items));
        $kept = array_values(array_diff($kept, $chosen));
        $plan['target']['items'] = $chosen;
        if ($kept) {
            $plan['notes'][] = ['key' => 'note.files_empty_kept', 'warn' => true, 'params' => ['names' => implode(', ', $kept)]];
        }
        if (!$offered) {
            $plan['blockers'][] = $asleep ? $sleepy() : ['key' => 'restore_not_in_snapshot', 'params' => ['path' => $path]];
            return $plan;
        }
        if (!$chosen) {
            $plan['blockers'][] = ['key' => 'restore_nothing_chosen', 'params' => []];
            return $plan;
        }
        if ($fill && !$asleep && count($chosen) === count($offered)) {
            foreach ($plan['options']['entries'] as $x) {
                foreach ($x['bytes'] === null ? $x['paths'] : [] as $p) {
                    rsDuQueue($p);                // each entry's size, for the page's choice
                }
            }
            return rsPlanFill($plan, $moment, $places, $e, $owner, $ctx);
        }
    } else {
        $chosen = [$rel];
    }
    // nothing there to replace: gone, or only an empty folder (which goes aside like anything else, never deleted)
    $nothingLive = !array_filter($chosen, fn ($n) => (bool) $infos[$n]['content']);
    $plan['options']['nothing_live'] = $nothingLive;
    if ($mode === '') {
        $mode = $nothingLive || $now['state'] === 'empty' ? 'swap' : 'copy';
    }
    $plan['target']['mode'] = $mode;
    $plan['method'] = $mode;
    if ($now['state'] === 'empty') {
        $plan['notes'][] = ['key' => 'note.files_share_empty', 'params' => ['share' => $share]];
    }

    // per item: where it goes (onto the share, or as the dataset it is), what goes aside, what stops
    $copies = $swaps = $userPaths = $restored = $asides = $emptyAsides = $targets = $union = $uncovered = $paths = $snapOf = $itemPaths = $openPaths = $away = [];
    $innerGaps = $innerMaybe = $emptyOver = [];
    $userItems = false;
    $dsPlace = null;
    foreach ($chosen as $n) {
        $it = $infos[$n];
        // every way the item is reached (the share, each pool or disk): for the VMs whose disks lie in it
        $itemPaths[] = "/mnt/user/$share/$n";
        foreach ($it['places'] as $p) {
            $itemPaths[] = "/mnt/{$p['base']}/$share/$n";
        }
        if (!$it['sources']) {
            $plan['blockers'][] = $asleep ? $sleepy() : ['key' => 'restore_not_in_snapshot', 'params' => ['path' => "/mnt/user/$share/$n"]];
            continue;
        }
        // the office's own folders: never a target, nor one above them (review 1.72.0, H4)
        $office = null;
        foreach (array_merge(["$user/$share/$n"], array_map(fn ($p) => (string) $p['live'], $it['places'])) as $at) {
            $office ??= rsGuardHit($at, $guard);
        }
        if ($office !== null) {
            $plan['blockers'][] = ['key' => 'restore_office_data', 'params' => ['path' => "/mnt/user/$share/$n", 'office' => $office]];
            continue;
        }
        $own = count($it['live']) === 1 && $it['live'][0]['own_dataset'] ? $it['live'][0] : null;
        $inherited = $own !== null && rsZfsInherited((string) $own['dataset']);
        $dsMode = $own !== null && $inherited;
        $inside = [];
        foreach ($it['live'] as $p) {
            foreach ($ctx['zfs'] as $mp => $dsn) {
                if (under((string) $mp, $p['live']) && !($dsMode && $mp === $p['live'])) {
                    $inside[] = $dsn;
                }
            }
        }
        $T = $dsMode ? $own['live'] : "$user/$share/$n";
        // into the share: the way looked at, now and by each step (`within`; review 1.72.0, H2)
        $within = $dsMode ? [] : ['within' => "$user/$share"];
        if ($within && ($link = rsLinkOnWay($T, "$user/$share")) !== null) {
            $plan['blockers'][] = ['key' => 'restore_path_link', 'params' => ['path' => "/mnt/user/$share/$n", 'link' => '/mnt/user' . substr($link, strlen($user))]];
        }
        $ds = $dsMode ? (string) $own['dataset'] : null;
        $rds = $ds !== null ? "$ds.restored-$stamp" : null;
        $to = rsBeside($T, "restored-$stamp");
        $asideP = rsBeside($T, "aside-$stamp");
        if (file_exists($to) || is_link($to)) {
            $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $to]];
        }
        if ($dsMode) {
            $plan['notes'][] = ['key' => 'note.files_dataset', 'params' => ['path' => $T, 'base' => (string) $own['base']]];
            $dsPlace ??= $own;
        } else {
            $userItems = true;
        }
        $src = array_column($it['sources'], 'path');
        // folders inside it that were datasets of their own: empty in this state, though the rest is there (the code review, 3)
        $in = ['sure' => [], 'maybe' => [], 'here' => []];
        foreach ($it['kind'] === 'file' || $it['empty'] ? [] : $it['sources'] as $x) {
            $snap = $x['snap'] ?? ($moment['kopia'] ? $moment['parts']['kopia']['snap'] : '');
            $in = array_merge_recursive($in, rsGapInside($ctx, "/mnt/user/$share/$n", ['path' => $x['path'], 'top' => $x['top'] ?? null, 'snap' => $snap,
                'name' => $x['snap'] !== null ? substr($snap, (int) strpos($snap, '@') + 1) : ($moment['parts']['kopia']['name'] ?? '')], array_column($it['live'], 'live')));
        }
        array_push($innerGaps, ...array_map(fn ($x) => $whole ? "$n/$x" : $x, array_values(array_unique($in['sure']))));
        $dsGaps = array_values(array_unique(array_merge($in['sure'], $in['here'])));
        array_push($innerMaybe, ...array_map(fn ($x) => $whole ? "$n/$x" : $x, array_diff(array_unique($in['maybe']), $dsGaps)));
        if ($whole && $mode === 'swap' && $it['empty'] && $it['content']) {
            $emptyOver[] = $n;
        }
        $copies[] = ['do' => 'copy', 'from' => implode(' + ', $src), 'sources' => $src, 'to' => $to, 'dataset' => $rds] + ($it['kind'] === 'file' ? ['file' => true] : ($it['empty'] === null || ($whole && $it['empty']) ? [] : ['holds' => !$it['empty']])) + ($dsGaps ? ['ds_gaps' => $dsGaps] : []) + $within;      // (an ordinary empty folder of a whole share is no warning: R6)
        $restored[] = $to;
        $targets[] = $T;
        array_push($paths, ...$src);
        foreach ($it['sources'] as $x) {
            $snapOf[$x['path']] = $x['snap'] ?? null;
        }
        if (count($it['sources']) > 1) {
            $union = array_merge($union, array_column($it['sources'], 'base'));
        }
        foreach ($moment['kopia'] ? [] : array_diff($it['content'], $it['covered']) as $b) {
            $uncovered[$b][] = $n;
        }
        if ($mode === 'swap') {
            if ($own !== null && !$inherited) {
                $plan['blockers'][] = ['key' => 'restore_swap_mountpoint', 'params' => ['dataset' => (string) $own['dataset']]];
            } elseif ($inside) {
                $plan['blockers'][] = ['key' => 'restore_swap_inner', 'params' => ['list' => implode(', ', array_unique($inside))]];
            }
            if ($it['live']) {
                $swaps[] = ['do' => 'aside', 'path' => $T, 'to' => $asideP, 'dataset' => $ds, 'to_dataset' => $ds !== null ? "$ds.aside-$stamp" : null] + $within;
                $plan['aside'][] = ['what' => $it['content'] ? 'folder' : 'empty', 'from' => $T, 'to' => $asideP];
                $asides[] = $away["$share/$n"] = $asideP;
                if (!$it['content']) {
                    $emptyAsides[] = $asideP;
                }
                // a dataset put aside takes its snapshots along (zfs rename): the restored one starts without any
                $ownSnaps = $ds !== null ? count($ctx['snaps'][$ds] ?? []) : 0;
                if ($ownSnaps) {
                    $plan['notes'][] = ['key' => 'note.files_dataset_snaps', 'warn' => true,
                                        'params' => ['n' => $ownSnaps, 'path' => $T, 'aside' => $asideP, 'dataset' => "$ds.aside-$stamp"]];
                }
            }
            $swaps[] = ['do' => 'move', 'from' => $to, 'to' => $T, 'dataset' => $rds, 'to_dataset' => $ds] + $within;
            array_push($openPaths, $T, ...array_map(fn ($p) => (string) $p['live'], $it['live']));
            $userPaths[] = "/mnt/user/$share/$n";
            foreach ($it['places'] as $p) {
                $userPaths[] = "/mnt/{$p['base']}/$share/$n";
            }
        } elseif ($inside) {
            $plan['notes'][] = ['key' => 'note.files_inner', 'params' => ['list' => implode(', ', array_unique($inside))]];
        }
    }
    if ($asleep && $userItems && !array_intersect(['restore_asleep', 'restore_wake_failed'], array_column($plan['blockers'], 'key'))) {
        // through /mnt/user shfs looks on every disk of the share: never on a sleeping one unasked
        $plan['blockers'][] = $sleepy();
    } elseif ($asleep) {
        $plan['notes'][] = ['key' => 'note.files_asleep', 'params' => ['base' => implode(', ', $asleep)]];
    }
    foreach (['note.files_inner_gaps' => $innerGaps, 'note.files_empty_over' => $emptyOver] as $key => $list) {
        if ($list) {
            $plan['notes'][] = ['key' => $key, 'warn' => true, 'params' => ['names' => implode(', ', $list)]];
        }
    }
    if ($innerMaybe) {
        $plan['notes'][] = $inner = ['key' => 'note.files_empty_listed', 'warn' => true, 'params' => ['names' => implode(', ', $innerMaybe), 'when' => rsKnownWhen($ctx, $share, $innerMaybe) ?: rsListedDatasets($ctx)['time']]];
        if (!$whole) {
            $plan['after'][] = ['key' => $inner['key'], 'params' => $inner['params']];         // (all of a share: rsGapAfter())
        }
    }
    if ($union) {
        $plan['notes'][] = ['key' => 'note.files_union', 'params' => ['bases' => implode(' + ', array_unique($union))]];
    }
    if ($uncovered) {
        $plan['notes'][] = ['key' => 'note.files_uncovered', 'warn' => true,
                            'params' => ['bases' => implode(', ', array_keys($uncovered)), 'names' => implode(', ', array_unique(array_merge(...array_values($uncovered))))]];
    }
    if ($moment['aside'] ?? null) {
        $plan['notes'][] = ['key' => 'note.files_from_aside', 'params' => ['aside' => (string) $moment['aside']]];
    }

    // the sizes (measured in the background) and the room where Unraid puts it
    foreach ($plan['options']['entries'] ?? [] as $e) {
        foreach ($e['bytes'] === null ? $e['paths'] : [] as $p) {
            rsDuQueue($p);                    // the others listed, for the page's choice
        }
    }
    $space = $userItems ? rsShareSpace($share, $ctx) : null;
    $free = $space !== null ? $space['free'] : ($dsPlace !== null ? rsFree($dsPlace) : null);
    // where it goes: a ZFS dataset that compresses takes about what the source takes on ZFS; anywhere else the copy
    // takes the data's own size (a ZFS source's logicalreferenced share) — rsync --sparse keeps holes holes either way
    $intoDs = $userItems ? rsShareDataset($share, (string) ($space['primary'] ?? ''), $ctx) : ($dsPlace['dataset'] ?? null);
    $ratio = rsSnapRatios(array_values(array_unique(array_filter($snapOf))));
    $scale = [];
    foreach ($snapOf as $p => $snap) {
        if ($snap !== null && ($ratio[$snap] ?? 1.0) > 1.0) {
            $scale[$p] = $ratio[$snap];
        }
    }
    $plan['sizes'] = rsSizesNeed(array_values(array_unique($paths)), $sizes, $scale, $intoDs !== null && rsZfsCompresses($intoDs)) + ['free' => $free, 'what' => 'files'];
    foreach ($plan['sizes']['paths'] as $p) {
        if (rsSizeOf($sizes, $p) === null) {
            rsDuQueue($p);
        }
    }
    $need = (int) $plan['sizes']['need'];
    $measuring = $plan['sizes']['measuring'];
    if (!$measuring && $free !== null && $need > $free * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $need, 'free' => $free]];
    }
    if ($space !== null) {
        if (($odd = rsZfsName($share, $space, $ctx)) !== null) {
            $plan['blockers'][] = $odd;
        }
        $plan['notes'][] = ['key' => $space['secondary'] !== null ? 'note.files_place2' : 'note.files_place',
                            'params' => ['path' => "/mnt/user/$share", 'primary' => $space['primary'], 'secondary' => (string) $space['secondary']]];
        if (!$measuring && $space['secondary'] !== null && $space['primary_free'] !== null && $need > $space['primary_free']) {
            $plan['notes'][] = ['key' => 'note.files_overflow', 'params' => ['primary' => $space['primary'], 'secondary' => $space['secondary']]];
        }
    }

    // the VMs whose disks lie in it: never swapped under a VM that runs (he never stops a VM himself)
    $vms = $mode === 'swap' ? rsVmsUsing(array_values(array_unique($itemPaths))) : [];

    $steps = $copies;
    $plan['notes'][] = ['key' => $mode === 'swap' ? ($nothingLive ? ($emptyAsides ? 'note.files_place_empty' : 'note.files_place_in') : 'note.files_swap') : 'note.files_copy',
                        'params' => ['aside' => implode(', ', $emptyAsides)]];
    if ($mode === 'swap') {
        $blockedVm = [];
        if ($owner['kind'] === 'vm' && !in_array($owner['vm_state'], [null, 'shut off', 'missing'], true)) {
            $plan['blockers'][] = ['key' => 'restore_vm_running', 'params' => ['name' => $owner['name'], 'state' => (string) $owner['vm_state']]];
            $blockedVm[] = $owner['name'];
        }
        foreach ($vms as $v) {
            if ($v['state'] !== 'shut off' && !in_array($v['name'], $blockedVm, true)) {
                $plan['blockers'][] = ['key' => 'restore_vm_uses', 'params' => ['name' => $v['name'], 'state' => $v['state'], 'path' => $v['path']]];
            }
        }
        $off = array_values(array_map(fn ($v) => $v['name'], array_filter($vms, fn ($v) => $v['state'] === 'shut off')));
        if ($off) {
            $plan['notes'][] = ['key' => 'note.files_vms_off', 'params' => ['names' => implode(', ', $off)]];
        }
        // a process (not a container's) holding a file of it open would keep writing into what goes aside: he never ends
        // a process — the user does; looked at again right before anything is replaced
        $openPaths = array_values(array_unique($openPaths));
        $holders = $openPaths ? rsOpenHolders($openPaths) : [];
        if ($holders) {
            $plan['blockers'][] = ['key' => 'restore_in_use', 'params' => ['names' => implode(', ', $holders), 'path' => implode(', ', $targets)]];
        }
        foreach (rsLoopHolders($openPaths) as $h) {
            $plan['blockers'][] = rsLoopBlocker($h);   // docker.img, libvirt.img, an attached image: no open file shows them (review 1.72.0, M3)
        }
        // what binds an item (or, for a whole share, the share itself) stops; what binds a folder above it keeps running
        $roots = $whole ? array_merge(["/mnt/user/$share"], array_map(fn ($p) => "/mnt/{$p['base']}/$share", $places)) : [];
        [$users, $parents] = rsUsers(array_values(array_unique($userPaths)), $roots);
        if ($vms) {
            // the copy takes a while: right before anything is replaced, once more — a VM started meanwhile stops the restore
            $steps[] = ['do' => 'vms_off', 'paths' => array_values(array_unique($itemPaths)), 'names' => array_column($vms, 'name')];
        }
        if ($openPaths) {
            $steps[] = ['do' => 'not_open', 'paths' => $openPaths];      // likewise a file opened meanwhile
        }
        if ($users) {
            $steps[] = ['do' => 'stop', 'containers' => $users];
        }
        $steps = array_merge($steps, $swaps);
        // a whole share: its own top folder too - given back on an empty one, only said on one with something in it (F34)
        if ($whole) {
            $root = rsShareRoot($plan, $moment, "$user/$share", $now['state'] === 'empty' ? 'note.share_root' : 'note.share_root_differs');
            if ($root !== null && $now['state'] === 'empty') {
                $steps[] = $rootStep = rsShareRootStep("$user/$share", $root, true);
            }
        }
        if ($users) {
            $steps[] = ['do' => 'start', 'containers' => $users, 'only_stopped' => true];
            $plan['putback_pre'] = [['do' => 'stop', 'containers' => $users]];
            $plan['putback_post'] = [['do' => 'start', 'containers' => $users, 'only_stopped' => true]];
        }
        if (isset($rootStep)) {
            $plan['putback_post'][] = rsShareRootBack($rootStep);
        }
        // a Nextcloud's config folder from the engine's snapshot (or what Kopia or a partner kept of one): the engine
        // switched the maintenance mode on before the snapshots, so config.php comes back with it on — switched off
        // with occ once its container runs (never config.php by hand); a db restore needs none (the mode lives in config.php)
        $ncOff = !empty($moment['ours']) || !empty($moment['kopia']) ? rsNcBack((array) ($owner['nextcloud'] ?? []), array_map(fn ($n) => "/mnt/user/$share/$n", $chosen)) : [];
        foreach ($ncOff as $n) {
            $steps[] = ['do' => 'maintenance_off', 'container' => (string) $n['container'], 'occ' => (string) $n['occ'], 'user' => (string) $n['user']];
        }
        if ($parents) {
            $plan['notes'][] = ['key' => 'note.files_parents', 'params' => ['names' => implode(', ', $parents)]];
        }
        $plan['stops'] = $users;
        $plan['downtime'] = $users ? 20 : 0;
        $plan['after'][] = $asides && !$nothingLive ? ['key' => 'after.files_swap', 'params' => ['aside' => implode(', ', $asides)]]
            : ['key' => 'after.files_place', 'params' => ['path' => implode(', ', $targets)]];
        if ($emptyAsides) {
            $plan['after'][] = ['key' => 'after.files_empty_aside', 'params' => ['aside' => implode(', ', $emptyAsides)]];
        }
        foreach (array_filter(array_map('rsnFacts', $ncOff)) as $f) {
            $plan['after'][] = ['key' => 'after.nextcloud_maintenance', 'params' => $f];
        }
    } else {
        $plan['after'][] = ['key' => 'after.files_copy', 'params' => ['path' => implode(', ', $restored)]];
    }
    if ($owner['kind'] === 'vm') {
        $plan['target']['vm'] = $owner['name'];
    }
    if (isset($moment['usb'])) {
        rsfUnitsNote($plan, $moment['usb'], count($chosen) === count($names) && $whole ? [$share] : array_map(fn ($n) => "$share/$n", $chosen), $user, $away);
    }
    $plan['steps'] = $steps;
    if ($whole) {
        rsGapAfter($plan);
    }
    return $plan;
}

/**
 * A measured size of a path — only one the current du measured (it carries the apparent size too; older entries came
 * from a du that skipped a ZFS snapshot's folder not mounted yet and said 1 KB), else null.
 */
function rsSizeOf(array $sizes, string $path): ?array
{
    if (rsfUnder($path) !== null) {
        return rsfSizeOf($path);            // on a USB disk of plain files: its record's count or a bounded walk, never a du there
    }
    $s = $sizes[(string) rsSnapReadBack($path, rsSnapReadBackMap())] ?? null;      // measured by the snapshot's own path
    return is_array($s) && array_key_exists('apparent', $s) && is_int($s['bytes'] ?? null) ? $s : null;
}

/**
 * What a copy of these sources needs, once all are measured: allocated (du) — on ZFS that is compressed, so for a
 * target that doesn't compress (XFS, btrfs, a ZFS dataset without compression) each ZFS source counts with its
 * snapshot's logicalreferenced/referenced ($scale). Also the apparent size (sparse files: their holes) and the
 * data's own size (logical), for the page; the page sums the same way when sizes come in later.
 */
function rsSizesNeed(array $paths, array $sizes, array $scale, bool $compresses): array
{
    $alloc = $logical = $apparent = 0;
    $measuring = false;
    foreach ($paths as $p) {
        $s = rsSizeOf($sizes, $p);
        if ($s === null) {
            $measuring = true;
            continue;
        }
        $alloc += $s['bytes'];
        $logical += (int) round($s['bytes'] * ($scale[$p] ?? 1.0));
        $apparent += (int) ($s['apparent'] ?? $s['bytes']);
    }
    return ['need' => $measuring ? null : ($compresses ? $alloc : $logical), 'logical' => $measuring ? null : $logical, 'apparent' => $measuring ? null : $apparent,
            'measuring' => $measuring, 'compresses' => $compresses, 'scale' => $scale ?: new stdClass(), 'path' => $paths[0] ?? '', 'paths' => $paths];
}

/** The ZFS dataset of a share on a pool (where Unraid puts something new in it), or null (not ZFS, not known) */
function rsShareDataset(string $share, string $pool, array $ctx): ?string
{
    if ($pool === '' || $pool === 'array' || ($ctx['fs'][$pool] ?? '') !== 'zfs') {
        return null;
    }
    return $ctx['zfs'][($ctx['mnt'] ?? '/mnt') . "/$pool/$share"] ?? null;
}

/** Does a dataset compress what is written into it? */
function rsZfsCompresses(string $ds): bool
{
    if (isset($GLOBALS['rs']['compresses'])) {
        return ($GLOBALS['rs']['compresses'])($ds);         // tests: no zfs
    }
    [$exit, $out] = run(['zfs', 'get', '-H', '-o', 'value', 'compression', $ds], 20);
    return $exit === 0 && !in_array(trim($out), ['', 'off', '-'], true);
}

/**
 * How much bigger the data of ZFS snapshots is than what they take compressed: logicalreferenced / referenced per
 * snapshot (dataset@name), one zfs call; ≥ 1, missing when not known.
 */
function rsSnapRatios(array $snaps): array
{
    $snaps = array_values(array_filter($snaps, fn ($s) => is_string($s) && preg_match('/^[\w.: \/-]+@[\w.: -]+$/D', $s)));
    if (!$snaps) {
        return [];
    }
    if (isset($GLOBALS['rs']['ratios'])) {
        return ($GLOBALS['rs']['ratios'])($snaps);           // tests: no zfs
    }
    [, $out] = run(array_merge(['zfs', 'get', '-Hp', '-o', 'name,property,value', 'referenced,logicalreferenced'], $snaps), 30);
    $v = [];
    foreach (rows($out) as $f) {
        if (count($f) === 3 && ctype_digit($f[2])) {
            $v[$f[0]][$f[1]] = (int) $f[2];
        }
    }
    $out = [];
    foreach ($v as $snap => $x) {
        if (($x['referenced'] ?? 0) > 0 && isset($x['logicalreferenced'])) {
            $out[$snap] = max(1.0, round($x['logicalreferenced'] / $x['referenced'], 3));
        }
    }
    return $out;
}

/**
 * The VMs whose disks (not CD-ROMs or floppies — read-only media) lie at or below one of these paths, however the
 * path is written (/mnt/user/<share>/…, /mnt/user0/…, /mnt/<pool or disk>/<share>/…): name, libvirt's state, the
 * disk. Every VM libvirt knows, also those shut off (the job checks again right before it replaces anything).
 *
 * @return list<array{name:string, state:string, path:string}>
 */
function rsVmsUsing(array $paths): array
{
    $keys = array_values(array_filter(array_map('rsShareKey', $paths)));
    $out = [];
    foreach ($keys ? rsVmDisks() : [] as $name => $vm) {
        foreach ($vm['disks'] as $disk) {
            $dk = rsShareKey($disk);
            foreach ($dk === null ? [] : $keys as $k) {
                if (under($dk, $k)) {
                    $out[$name] = ['name' => (string) $name, 'state' => (string) $vm['state'], 'path' => $disk];
                    continue 3;
                }
            }
        }
    }
    return array_values($out);
}

/** A path in a share as <share>/<rel>, whichever way it is reached (the share, a pool, a disk), null outside the shares */
function rsShareKey(string $path): ?string
{
    if (!preg_match('#^/mnt/([^/]+)/([^/]+)(/.*)?$#D', rtrim($path, '/'), $m) || in_array($m[1], ['disks', 'remotes', 'addons', 'rootshare'], true)) {
        return null;
    }
    return $m[2] . ($m[3] ?? '');
}

/**
 * Every VM libvirt knows with its state and the files of its disks (CD-ROMs and floppies left out, backing files of a
 * snapshot chain included): name => {state, disks}. Empty while the VM service is off.
 */
function rsVmDisks(): array
{
    if (isset($GLOBALS['rs']['vm_disks'])) {
        return ($GLOBALS['rs']['vm_disks'])();                // tests: no libvirt
    }
    $out = [];
    foreach (rsVmStates() ?? [] as $name => $state) {
        [$exit, $xml] = run(['virsh', 'dumpxml', (string) $name], 20);
        $dom = $exit === 0 ? @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET) : false;
        $disks = [];
        foreach ($dom ? $dom->xpath('/domain/devices/disk') ?: [] : [] as $d) {
            if (in_array((string) $d['device'], ['cdrom', 'floppy'], true)) {
                continue;
            }
            foreach ($d->xpath('.//source[@file]') ?: [] as $src) {
                $disks[] = (string) $src['file'];
            }
        }
        $out[(string) $name] = ['state' => (string) $state, 'disks' => array_values(array_unique($disks))];
    }
    return $out;
}

/**
 * Folders Kopia brought back (finished kopia restores of his) that hold this folder unit: a share's source
 * holds it at <restored>/<folder> (a whole share: <restored> itself), an app's or VM's own source at
 * <restored>/<share>/<folder>.
 *
 * @return list<array{id:string, name:string, time:int, path:string, ours:bool, kopia:bool}>
 */
function rsKopiaRestored(string $path, array $ctx): array
{
    $sp = rsSharePath($path, $ctx);
    if (!$sp) {
        return [];
    }
    $out = [];
    foreach (rsJournals() as $r) {
        [$host, $cand] = rsKopiaCand($r, $sp[0], $sp[1]);
        if ($cand !== null) {
            $time = (int) (readJson(rsDir($r['id']) . '/plan.json')['source']['time'] ?? 0) ?: (int) $r['finished'];
            $out[] = ['id' => 'kopia:' . $r['id'], 'name' => 'Kopia ' . basename($host), 'time' => $time, 'path' => $cand, 'ours' => false, 'kopia' => true, 'top' => $host];
        }
    }
    return $out;
}

/**
 * Where a finished Kopia restore holds this path of a share: [its folder, the path in it] — the second null: it doesn't.
 *
 * @return array{0:string, 1:?string}
 */
function rsKopiaCand(array $r, string $share, string $rel): array
{
    $sub = $rel !== '' ? "/$rel" : '';
    if ($r['kind'] !== 'kopia' || !in_array($r['result'], ['ok', 'warnings'], true)) {
        return ['', null];
    }
    $host = (string) (rsJournal($r['id'])['steps'][0]['host'] ?? '');
    $source = (string) ($r['target']['source'] ?? '');
    if ($host === '' || !rsCleanPath($host)) {
        return ['', null];
    }
    $live = (string) ($r['target']['live'] ?? '');
    if (($r['target']['path'] ?? '') !== '') {
        // one path of a snapshot (1.72): a moment of that path and of what lies inside it
        $want = "/mnt/user/$share$sub";
        $cand = $live !== '' && under($want, $live) ? $host . substr($want, strlen($live)) : null;
    } else {
        $cand = str_starts_with($source, '.') ? "$host/$share$sub" : ($source === $share ? "$host$sub" : null);
        // a share the snapshot's own tag names as split (`uso-split`, kept by the plan) has <share>/<pool or disk>/<folder> there (the
        // code review, 7): the folder in the one part that has it; in several, or the whole share: no single place to bring back
        // from. Without the tag never guessed: <share>/<any>/<folder> may be another app's own folder (its second look, A)
        if (str_starts_with($source, '.') && in_array($share, (array) ($r['target']['split'] ?? []), true)) {
            $in = array_values(array_filter($rel === '' ? [] : (@scandir("$host/$share") ?: []), fn ($p) => $p[0] !== '.' && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $p) && is_dir("$host/$share/$p$sub")));
            $cand = count($in) === 1 ? "$host/$share/{$in[0]}$sub" : null;
        }
    }
    // the folder there, no link on the way to it from Kopia's folder (S1: the Kopia container writes that folder)
    return [$host, $cand !== null && is_dir($cand) && !rsLinkBelow($host, $cand) ? $cand : null];
}

/**
 * 2.0.2: does the folder lie there below a pool's or disk's name (<share>/<pool>/<folder>), and nothing says that the share was
 * split - a restore from before 2.0.1, a snapshot of an engine before 2.80? Then it isn't «not in this copy»; nor is it a state
 * of the folder (rsKopiaCand(): without the tag never guessed). $bases: this server's pools and disks.
 */
function rsKopiaPerhaps(string $host, string $share, string $rel, array $bases): bool
{
    foreach ($host !== '' && $rel !== '' ? (@scandir("$host/$share") ?: []) : [] as $p) {
        if ((in_array($p, $bases, true) || preg_match('/^disk\d{1,3}$/D', $p)) && is_dir("$host/$share/$p/$rel")) {
            return true;
        }
    }
    return false;
}

/**
 * What a finished restore of an app's or VM's own Kopia source holds of its folders and shares (2.0.1): `holds` — with the
 * way «to their place» also on a server that has no settings yet (F32) —, `lacks` — a share the app uses that travels on
 * its own (F16: it was offered from a copy that hasn't it). By what lies there, never by the settings.
 */
function rsKopiaHolds(array $rows, array $apps, array $vms, array $ctx): array
{
    $old = array_column(array_filter((array) (($GLOBALS['rs']['state'] ?? null)['restores'] ?? []), 'is_array'), null, 'id');
    foreach ($rows as &$r) {
        $source = (string) ($r['target']['source'] ?? '');
        if ($r['kind'] !== 'kopia' || is_array($r['putback'] ?? null) || !in_array($r['result'], ['ok', 'warnings'], true) || ($r['target']['path'] ?? '') !== ''
            || !preg_match('#^\.(app|vm)s/([^/]+)$#D', $source, $m)) {
            continue;
        }
        // his look never wakes a disk: with one of the restore folder's share asleep, what he saw last, else nothing (the review, R10)
        $at = rsSharePath((string) (rsJournal($r['id'])['steps'][0]['host'] ?? ''), $ctx);
        if ($at && array_filter($at[2] !== null ? [$at[2]] : rsShareBases($at[0], $ctx), fn ($b) => baseAsleep((string) $b, $ctx['asleep'] ?? []))) {
            if (is_array($old[$r['id']]['holds'] ?? null)) {
                [$r['holds'], $r['lacks']] = [$old[$r['id']]['holds'], (array) ($old[$r['id']]['lacks'] ?? [])];
            } else {
                $r['holds_asleep'] = true;            // the page says that he looks once it is awake
            }
            continue;
        }
        $r['holds'] = $r['lacks'] = [];
        foreach ($m[1] === 'app' ? $apps : $vms as $x) {
            if (($x['id'] ?? null) !== $m[2]) {
                continue;
            }
            foreach (array_unique(array_column(array_merge($x['folders'] ?? [], $x['shares'] ?? []), 'path')) as $path) {
                $sp = rsSharePath($path, $ctx) ?? rsOldSharePath($path, $ctx);
                [$host, $cand] = $sp ? rsKopiaCand($r, $sp[0], $sp[1]) : ['', null];
                if ($cand !== null) {
                    $r['holds'][] = $path;
                } elseif (!$sp || (!in_array($sp[0], (array) ($r['target']['split'] ?? []), true) && !rsKopiaPerhaps($host, $sp[0], $sp[1], array_keys($ctx['fs'] ?? [])))) {
                    $r['lacks'][] = $path;          // (a share that lies there split: in several parts perhaps - nothing claimed)
                }
            }
        }
    }
    unset($r);
    return $rows;
}

/**
 * The running containers that bind one of these paths or something inside (they stop for a swap), and
 * those that only bind a folder above it (they keep running, named in the preview) — except one that binds
 * one of $roots or above (a whole share swapped entry by entry: its data changes, it stops too).
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function rsUsers(array $paths, array $roots = []): array
{
    if (isset($GLOBALS['rs']['users'])) {
        return ($GLOBALS['rs']['users'])($paths, $roots);          // tests: no docker
    }
    // through houseDocker() (a plan is made in the agent's round): a silent Docker is no «nobody writes there» (B15)
    [$exit, $out] = houseDocker(['ps', '-q']);
    $ids = array_values(array_filter(explode("\n", trim($out)), fn ($x) => (bool) preg_match('/^[0-9a-f]{6,64}$/D', $x)));
    if ($exit === 124) {
        throw new Problem('docker_silent');
    }
    if ($exit !== 0 || !$ids) {
        return [[], []];
    }
    [$exit, $out] = houseDocker(array_merge(['inspect'], $ids));
    if ($exit === 124) {
        throw new Problem('docker_silent');
    }
    $users = $parents = [];
    foreach ((array) json_decode($out, true) as $c) {
        $name = ltrim((string) ($c['Name'] ?? ''), '/');
        foreach ((array) ($c['Mounts'] ?? []) as $m) {
            $src = rtrim((string) ($m['Source'] ?? ''), '/');
            if (($m['Type'] ?? '') !== 'bind' || $src === '' || !preg_match(RS_NAME_PATTERN, $name)) {
                continue;
            }
            foreach ($paths as $p) {
                if (under($src, $p)) {
                    $users[$name] = true;
                } elseif (under($p, $src) && substr_count($src, '/') >= 3) {
                    // binds a share or a folder above it (not /mnt or /mnt/user): it keeps running — unless it binds
                    // one of the roots (the whole share being restored): then its data changes, it stops
                    $root = false;
                    foreach ($roots as $r) {
                        $root = $root || under($r, $src);
                    }
                    if ($root) {
                        $users[$name] = true;
                    } else {
                        $parents[$name] = true;
                    }
                }
            }
        }
    }
    return [array_keys($users), array_keys(array_diff_key($parents, $users))];
}

/**
 * The processes (not a container's) that hold a file open at or below one of these paths — its open files read from
 * /proc/<pid>/fd, the way fuser looks, without touching a disk: «sleep (4711)». A share's path stands for every way to
 * it (/mnt/user/<share>/x is /mnt/cache/<share>/x and /mnt/disk1/<share>/x too: shfs, an exclusive share's link, a
 * process that opened it on its pool). A container's processes live in a
 * mount namespace of their own (their paths are the container's): what binds the folder is stopped by the plan
 * (rsUsers()), those are left out here. Scenario batch C, R2: a writer holding a file open kept writing into what
 * he had put aside, and nothing said so.
 *
 * @return list<string>
 */
function rsOpenHolders(array $paths): array
{
    if (isset($GLOBALS['rs']['open'])) {
        return ($GLOBALS['rs']['open'])($paths);             // tests: a stand-in
    }
    $paths = array_values(array_filter(array_map(fn ($p) => rtrim((string) $p, '/'), $paths), fn ($p) => str_starts_with($p, '/') && strlen($p) > 1));
    // a path through a link (an exclusive share's /mnt/user/<share>): its fds name where it leads
    $paths = array_values(array_unique(array_merge($paths, array_filter(array_map(fn ($p) => @realpath($p) ?: null, $paths)))));
    // /mnt/<pool, disk or user>/<share>/… → <share>/… (never /mnt/addons and the like: no share there)
    $rel = fn (string $p): ?string => preg_match('#^/mnt/([^/]+)/([^/]+(?:/.*)?)$#D', $p, $m)
        && (!in_array($m[1], RS_NOT_BASES, true) || in_array($m[1], ['user', 'user0'], true)) ? $m[2] : null;
    $rels = array_values(array_filter(array_map($rel, $paths), 'is_string'));
    $proc = $GLOBALS['rs']['proc'] ?? '/proc';
    $mine = @readlink("$proc/self/ns/mnt");
    $self = getmypid();
    $out = [];
    foreach ($paths ? (glob("$proc/[0-9]*", GLOB_ONLYDIR) ?: []) : [] as $dir) {
        $pid = (int) basename($dir);
        if ($pid === $self || ($mine !== false && @readlink("$dir/ns/mnt") !== $mine)) {
            continue;
        }
        // its open files — and its working folder: a shell sitting inside holds a dataset busy too (review H2, Tower)
        foreach (array_merge(['cwd'], array_map(fn ($f) => "fd/$f", array_filter(@scandir("$dir/fd") ?: [], 'ctype_digit'))) as $fd) {
            $to = @readlink("$dir/$fd");
            if (!is_string($to) || !str_starts_with($to, '/')) {
                continue;                                    // a pipe, a socket, anon_inode:…
            }
            $to = (string) preg_replace('/ \(deleted\)$/D', '', $to);
            $toRel = $rels ? $rel($to) : null;
            foreach ($toRel !== null ? array_merge($paths, $rels) : $paths as $k => $p) {
                if (under($k < count($paths) ? $to : $toRel, $p)) {
                    $name = trim((string) @file_get_contents("$dir/comm"));
                    $out["$pid"] = (preg_match('/^[\x20-\x7e]{1,32}$/D', $name) ? $name : '?') . " ($pid)";
                    continue 3;
                }
            }
        }
    }
    ksort($out, SORT_NUMERIC);
    return array_values($out);
}

/** Where a file he replaces goes aside: on the flash into RS_FLASH_ASIDE/<stamp>/…, elsewhere next to it */
function rsAsideFor(string $to, string $stamp, string $suffix = 'restored-aside', string $flashRoot = RS_FLASH_ASIDE): string
{
    if (under($to, '/boot/config')) {
        return "$flashRoot/$stamp" . substr($to, strlen('/boot/config'));
    }
    if (under($to, '/boot')) {
        return "$flashRoot/$stamp/boot" . substr($to, strlen('/boot'));
    }
    return rsBeside($to, "$suffix-$stamp");
}

/**
 * What he leaves next to $path: <name>.<suffix> (restored-<stamp>, aside-<stamp>, putback-{T} …). A name that would grow
 * longer than a name may be (NAME_MAX, 255 bytes — a file of 255 bytes restored beside failed the whole restore, scenario
 * batch C, R1) is cut in the middle: its beginning, «~» and a short hash of the whole name (two long names stay apart),
 * its extension — so «<head>~<hash>.mkv.restored-<stamp>» still ends the way all his leftovers end.
 */
function rsBeside(string $path, string $suffix): string
{
    $name = basename($path);
    $tail = ".$suffix";
    $len = strlen($name) + strlen(str_replace('{T}', '00000000-000000', $tail));     // {T}: a put back's stamp, filled in later
    if ($len <= RS_NAME_MAX) {
        return "$path$tail";
    }
    $ext = preg_match('/(\.[^.\x00-\x20]{1,16})$/D', $name, $m) && strlen($m[1]) < strlen($name) ? $m[1] : '';
    $mark = '~' . substr(hash('sha256', $name), 0, 8);
    $room = max(1, strlen($name) - ($len - RS_NAME_MAX) - strlen($mark) - strlen($ext));
    return dirname($path) . '/' . mb_strcut($name, 0, $room, 'UTF-8') . $mark . $ext . $tail;
}

/** A clean absolute path (no . or .. parts, no control characters) */
function rsCleanPath(string $p): bool
{
    return str_starts_with($p, '/') && !preg_match('#(^|/)\.\.?(/|$)|[\x00-\x1f\x7f]|//#', $p) && strlen($p) < 4096;
}

/**
 * The files of a package that go back into place (step 3): the templates (my-*.xml) to Unraid's
 * templates-user, the Compose Manager's project folder (compose files, .env, Dockerfile, its own small
 * files), and compose files read elsewhere (an indirect stack: compose-files/, by their name where the
 * manifest names exactly one place). Each with how it compares to what is there now.
 *
 * @return list<array{from:string, to:string, what:string, now:string}>
 */
function rsConfigItems(array $pkg, string $composeRoot, string $templates): array
{
    $items = [];
    foreach ($pkg['templates'] as $t) {
        $f = is_array($t) ? $t['file'] : $t;
        if (preg_match('/^my-[^\/]+\.xml$/D', $f)) {
            $items[] = ['from' => "{$pkg['path']}/$f", 'to' => "$templates/$f", 'what' => 'template'];
        }
    }
    $cmp = $pkg['compose'] ?? null;
    if ($cmp && $cmp['dir'] !== '' && preg_match(RS_NAME_PATTERN, $cmp['dir'])) {
        foreach ($cmp['files'] as $f) {
            if (preg_match('/^[^\/]+$/D', $f) && $f !== '.' && $f !== '..') {
                $items[] = ['from' => "{$pkg['path']}/compose/$f", 'to' => "$composeRoot/{$cmp['dir']}/$f", 'what' => 'compose'];
            }
        }
    }
    if ($cmp) {
        $known = array_merge($cmp['config_files'], $cmp['working_dir'] !== '' ? [rtrim($cmp['working_dir'], '/') . '/.env'] : []);
        foreach ($pkg['files'] as $f) {
            if (!str_starts_with($f['path'], 'compose-files/') || substr_count($f['path'], '/') !== 1) {
                continue;
            }
            $name = substr($f['path'], 14);
            $where = array_values(array_unique(array_filter($known, fn ($k) => basename($k) === $name && rsCleanPath($k))));
            if (count($where) === 1 && !($cmp['dir'] !== '' && under($where[0], "$composeRoot/{$cmp['dir']}"))) {
                $items[] = ['from' => "{$pkg['path']}/{$f['path']}", 'to' => $where[0], 'what' => 'compose_file'];
            }
        }
    }
    foreach ($items as &$it) {
        $it['now'] = rsCompare($it['from'], $it['to']);
    }
    return $items;
}

/**
 * The fixed addresses on the LAN an app's file carries (2026-12-21, an app set up from a USB disk: its template from the old
 * server with <Network>br0</Network> and <MyIP>, put in place unchanged - right on a server that replaces the old one, an
 * address twice on the LAN while the old one still runs). Only a network on the LAN counts (rsLanNet()): an address in a
 * network of Docker's own (a bridge, pihole's dns_net) is on no LAN. A template ($kind 'template'): its <MyIP>; a compose
 * file ('compose'): each ipv4_address/ipv6_address with the network it stands under and its service, when that network is
 * declared at the top as external (by its name) or with the driver macvlan/ipvlan. Only literal addresses (a ${VAR} is
 * not one). Never changed - only said. [{name, ip, net}]
 *
 * @return list<array{name: string, ip: string, net: string}>
 */
function rsFixedIps(string $text, string $kind, string $name): array
{
    $clean = fn (string $x): string => trim((string) preg_replace('/\s+/', ' ', html_entity_decode($x, ENT_QUOTES | ENT_XML1)), " \t\"'");
    $ok = fn (string $x, int $max): bool => $x !== '' && strlen($x) <= $max && !preg_match('/[\x00-\x1f\x7f<>]/', $x);
    // one address or a few (MyIP may hold an IPv4 and an IPv6), each a literal one - else none
    $ips = function (string $x) use ($clean): string {
        $all = preg_split('/[\s,;]+/', $clean($x), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return $all && count($all) <= 4 && !array_filter($all, fn ($a) => filter_var($a, FILTER_VALIDATE_IP) === false) ? implode(', ', $all) : '';
    };
    if ($kind === 'template') {
        $tag = fn (string $t): string => preg_match("#<$t>([^<]*)</$t>#", $text, $m) ? $clean($m[1]) : '';
        [$ip, $net, $own] = [$ips($tag('MyIP')), $tag('Network'), $tag('Name')];
        return $ip !== '' && $ok($net, 64) && rsLanNet($net) ? [['name' => $ok($own, 128) ? $own : $name, 'ip' => $ip, 'net' => $net]] : [];
    }
    // compose: a line scan by indentation (no YAML reader here) - the keys above each address: services → <service> → networks → <net>;
    // a flow mapping on one line (br0: { ipv4_address: … }) too. The top's networks: each one's external, driver and name
    $found = $decl = [];
    $keys = [];          // indent => key, the way down to the line
    foreach (preg_split('/\r?\n/', $text) ?: [] as $line) {
        if (!preg_match('/^(\s*)(-\s+)?(["\']?)([A-Za-z0-9_.-]+)\3\s*:\s*(.*?)\s*$/', preg_replace('/\s+#.*$/', '', $line) ?? '', $m)) {
            continue;
        }
        $at = strlen($m[1]) + strlen($m[2]);
        $keys = array_filter($keys, fn ($k) => $k < $at, ARRAY_FILTER_USE_KEY);
        $keys[$at] = $m[4];
        ksort($keys);
        $path = array_values($keys);
        $value = $m[5];
        if (($path[0] ?? '') === 'networks' && count($path) === 3) {
            $decl[$path[1]][$path[2]] = $clean($value);
        }
        $pairs = in_array($m[4], ['ipv4_address', 'ipv6_address'], true) ? [[$value, $path[count($path) - 2] ?? '']] : [];
        if (preg_match('/^\{(.*)\}$/', $value, $f) && preg_match_all('/\bipv[46]_address\s*:\s*([^,}]+)/', $f[1], $fm)) {
            $pairs = array_map(fn ($v) => [$v, $m[4]], $fm[1]);
        }
        $svc = ($i = array_search('services', $path, true)) !== false ? (string) ($path[$i + 1] ?? '') : '';
        foreach ($pairs as [$v, $net]) {
            if (($ip = $ips($v)) !== '' && $ok($net, 64) && $net !== 'networks') {
                $found[] = ['name' => $ok($svc, 128) && $svc !== $net ? $svc : $name, 'ip' => $ip, 'net' => $net];
            }
        }
    }
    // only a network on the LAN: external - the network of that name here (rsLanNet()) -, or one this stack makes with macvlan/ipvlan
    return array_values(array_filter($found, function (array $f) use ($decl): bool {
        $d = $decl[$f['net']] ?? null;
        if ($d === null) {
            return false;
        }
        if (in_array(strtolower($d['driver'] ?? ''), ['macvlan', 'ipvlan'], true)) {
            return true;
        }
        $ext = strtolower($d['external'] ?? '');
        return ($ext === 'true' || $ext === 'yes') && rsLanNet(($d['name'] ?? '') !== '' ? $d['name'] : $f['net']);
    }));
}

/**
 * Is a Docker network on the LAN? Unraid's own (br0, br0.7, bond0, eth0, vhost0 - custom networks on an interface), or one
 * Docker here has with the driver macvlan or ipvlan. Anything else - bridge, host, a network of Docker's own, one this server
 * doesn't have, Docker off - not (no warning that might not be true). $GLOBALS['rs']['docker_nets'] for the tests
 */
function rsLanNet(string $net): bool
{
    if (preg_match('/^(br|eth|bond|vhost)\d+(\.\d+)?$/D', $net)) {
        return true;
    }
    if (in_array(strtolower($net), ['bridge', 'host', 'none'], true) || str_contains($net, ':')) {
        return false;
    }
    // asked anew each time (only for a name of that kind, a few per plan): what Docker has now, never a list kept from before
    if (array_key_exists('docker_nets', $GLOBALS['rs'] ?? [])) {
        $nets = $GLOBALS['rs']['docker_nets'];
    } else {
        [$exit, $out] = houseDocker(['network', 'ls', '--format', '{{.Name}}\t{{.Driver}}']);
        $nets = $exit === 0 ? array_column(array_filter(rows($out), fn ($r) => count($r) >= 2), 1, 0) : null;
    }
    return in_array($nets[$net] ?? null, ['macvlan', 'ipvlan'], true);
}

/**
 * The plan's warning for each fixed address (rsFixedIps()): it stays as it is; the old server - named when known, $server '' not
 * known - must not still run with it. One line per address, in the warnings' style
 *
 * @param list<array{name: string, ip: string, net: string}> $found
 */
function rsFixedIpNotes(array $found, string $server): array
{
    $server = $server === hostname() ? '' : $server;       // a server called as this one: the old one is not told apart by its name
    $out = [];
    foreach (array_unique($found, SORT_REGULAR) as $f) {
        $out[] = $server !== '' ? ['key' => 'note.start_fixed_ip', 'params' => $f + ['server' => $server], 'warn' => true]
            : ['key' => 'note.start_fixed_ip_unnamed', 'params' => $f, 'warn' => true];
    }
    return $out;
}

/**
 * Step 3 — templates and compose files back into place: only what is missing or differs; what is there
 * goes aside first (on the flash into RS_FLASH_ASIDE/<time>/, elsewhere next to it as
 * <file>.restored-aside-<time>). He never starts or recreates a container — the preview says what to click.
 */
function rsPlanConfig(array $r, string $stamp): array
{
    [, $ctx, $place, $app, $pkg, $version] = rsPlanApp($r);
    $ctx['old_bases'] = ($place['from'] ?? '') === 'packages';
    $missing = array_column(array_filter(array_merge(...rsAppFolders($app, $ctx)), fn ($f) => !$f['exists'] && !$f['asleep']), 'path');
    // another server's packages (a new server: pulled from a partner, fetched from a backup target, or put here by hand): the
    // server they come from, named when the place says it
    $other = $ctx['old_bases'] || isset($place['target']) || isset($place['partner']) ? (string) ($place['target']['server'] ?? '') : null;
    return rsPlanConfigFor($app, $pkg, $version, rsConfigItems($pkg, rsComposeRoot(), RS_TEMPLATES), $stamp, missing: $missing, other: $other);
}

/**
 * The plan for the files of a package (rsConfigItems()); on the flash what he replaces goes to $flashRoot. $missing: the app's
 * folders that aren't here - said before the first start of an app that is gone, or it would begin empty. $other: the package
 * is another server's - its name ('' not known); null this server's own (a package on a USB disk or pulled: another's anyway).
 * Another server's fixed addresses (rsFixedIps()) are said, never changed
 */
function rsPlanConfigFor(array $app, array $pkg, ?array $version, array $items, string $stamp, string $flashRoot = RS_FLASH_ASIDE, array $missing = [], ?string $other = null): array
{
    $plan = rsPlanBase('config', $app['name'], ['app' => $app['id'], 'version' => $version['snap'] ?? null]);
    if (!$items) {          // nothing of the kind in this package (a renamed container's has no template): never «the same»
        $plan['blockers'][] = ['key' => $pkg['compose'] ? 'restore_config_none_compose' : 'restore_config_none', 'params' => ['name' => $app['name']]];
        $plan['options'] = ['same' => [], 'items' => []];
        if ($version) {
            $plan['notes'][] = ['key' => 'note.earlier', 'params' => ['when' => $version['run_time'] ?? $version['time']]];
        }
        return $plan;
    }
    array_push($plan['notes'], ...rsaNetNotes($pkg));           // first: without it Unraid starts the container on «None»
    $steps = [];
    $same = $fixed = [];
    // a package Kopia brought back (its folder: the Kopia container's restore folder) or pulled from a partner is another
    // place's word: a compose file it names goes back only into a share, by a compose file's name (review 1.72.0, H3)
    $foreign = !empty($version['kopia']) || rsForeignPath((string) $pkg['path']);
    $other ??= rsForeignPath((string) $pkg['path']) ? '' : null;
    foreach ($items as $it) {
        if ($it['now'] === 'same') {
            $same[] = $it['to'];
            continue;
        }
        if ($foreign && $it['what'] === 'compose_file' && !rsComposeFileOk($it['to'])) {
            $plan['blockers'][] = ['key' => 'restore_file_foreign', 'params' => ['path' => $it['to'], 'from' => $it['from']]];
            continue;
        }
        if (!is_file($it['from']) || is_link($it['to']) || is_dir($it['to'])) {
            $plan['blockers'][] = ['key' => 'restore_file_odd', 'params' => ['path' => $it['to']]];
            continue;
        }
        if ($it['now'] === 'differs') {
            $aside = rsAsideFor($it['to'], $stamp, 'restored-aside', $flashRoot);
            $steps[] = ['do' => 'aside', 'path' => $it['to'], 'to' => $aside, 'putback_to' => rsAsideFor($it['to'], '{T}', 'putback', $flashRoot)];
            $plan['aside'][] = ['what' => 'file', 'from' => $it['to'], 'to' => $aside];
        }
        $steps[] = ['do' => 'put', 'from' => $it['from'], 'to' => $it['to'], 'mode' => 0600, 'putback_to' => rsAsideFor($it['to'], '{T}', 'putback', $flashRoot)];
        $kind = $it['what'] === 'template' ? 'template' : (preg_match('/\.ya?ml$/', $it['to']) ? 'compose' : null);
        if ($kind !== null && $other !== null) {
            array_push($fixed, ...rsFixedIps((string) @file_get_contents($it['from'], false, null, 0, RSF_RECORD_MAX), $kind, (string) $app['name']));
        }
    }
    $plan['steps'] = $steps;
    $plan['options'] = ['same' => $same, 'items' => array_map(fn ($it) => ['to' => $it['to'], 'what' => $it['what'], 'now' => $it['now']], $items)];
    if (!$steps && !$plan['blockers']) {
        $plan['blockers'][] = ['key' => 'restore_config_same', 'params' => []];
    }
    $now = rsContainersNow() ?? [];       // Docker off: a template still goes back; the hint as for a container not there yet
    if ($missing && !array_intersect_key($now, array_flip(array_column($pkg['containers'], 'name')))) {
        $plan['after'][] = ['key' => 'after.data_first', 'params' => ['paths' => implode(', ', $missing)]];
    }
    foreach ($pkg['containers'] as $c) {
        if ($c['template'] !== '' && array_filter($items, fn ($it) => $it['what'] === 'template' && basename($it['to']) === $c['template'] && $it['now'] !== 'same')) {
            $plan['after'][] = isset($now[$c['name']]) ? ['key' => 'after.tpl_apply', 'params' => ['container' => $c['name']]]
                : ['key' => 'after.tpl_add', 'params' => ['container' => $c['name'], 'template' => $c['template']]];
            // a tag that moves (latest, apache, 33): the image can be newer than the data (F36)
            $nc = array_values(array_filter($pkg['nextcloud'] ?? [], fn ($n) => $n['container'] === $c['name']))[0] ?? null;
            if ($nc !== null && rsnFacts($nc) !== null && !preg_match('/:v?\d+\.\d+\.\d+/', $c['image'])) {
                $plan['after'][] = ['key' => 'after.nextcloud_image', 'params' => ['container' => $c['name'], 'image' => $c['image'], 'command' => rsnCommand(rsnFacts($nc), 'upgrade')]];
            }
        }
    }
    if ($pkg['compose'] && array_filter($items, fn ($it) => $it['what'] !== 'template' && $it['now'] !== 'same')) {
        $plan['after'][] = ['key' => 'after.compose_up', 'params' => ['project' => $pkg['compose']['project'] ?: $app['name']]];
    }
    if ($version) {
        $plan['notes'][] = ['key' => 'note.earlier', 'params' => ['when' => $version['run_time'] ?? $version['time']]];
    }
    array_push($plan['notes'], ...rsFixedIpNotes($fixed, (string) $other));
    $plan['notes'][] = ['key' => 'note.config', 'params' => []];
    return $plan;
}

/**
 * Step 5 — a VM's configuration from its package: its XML (virsh define), UEFI variables and TPM state.
 * Only while the VM is shut off (or gone) — he never forces anything off. What is there now goes aside
 * inside libvirt.img (/etc/libvirt/.UnraidSecretaryOffice-restore/<time>/<vm>/); its disks come back
 * as a folder from a snapshot (step 4), also only while it is shut off.
 */
function rsPlanVm(array $r, string $stamp): array
{
    $id = textField($r, 'vm');
    [, $ctx, $place] = rsPlanPlace();
    $list = $place['found'] ? rsPackages($place['base'], true)['vms'] : [];
    $vm = array_values(array_filter($list, fn ($p) => $p['id'] === $id))[0] ?? null;
    if (!$vm) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    [$pkg, $version] = rsPlanVersion($r, $place, 'vm', $vm);
    $plan = rsPlanBase('vm', $vm['name'], ['vm' => $id, 'name' => $vm['name'], 'version' => $version['snap'] ?? null]);
    if (!rsVmNameOk($vm['name'], !empty($version['kopia']) || rsForeignPath($vm['path']) || rsForeignPath($pkg['path']))) {
        $plan['blockers'][] = ['key' => 'restore_vm_name', 'params' => ['name' => mb_substr(mb_scrub($vm['name']), 0, 64)]];
        return $plan;
    }
    $states = rsVmStates();
    if ($states === null) {
        $plan['blockers'][] = ['key' => 'restore_vm_service_off', 'params' => []];
        return $plan;
    }
    $now = $states[$vm['name']] ?? 'missing';
    if (!in_array($now, ['shut off', 'missing'], true)) {
        $plan['blockers'][] = ['key' => 'restore_vm_running', 'params' => ['name' => $vm['name'], 'state' => $now]];
    }
    if ($pkg['xml'] === '') {
        $plan['blockers'][] = ['key' => 'restore_file_gone', 'params' => ['path' => "{$pkg['path']}/<vm>.xml"]];
        return $plan;
    }
    $lv = RS_LIBVIRT;
    $aside = "$lv/" . RS_LIBVIRT_ASIDE . "/$stamp/$id";
    $back = "$lv/" . RS_LIBVIRT_ASIDE . "/{T}/$id";
    $steps = [];
    if ($now !== 'missing') {
        $steps[] = ['do' => 'dumpxml', 'name' => $vm['name'], 'to' => "$aside/domain.xml"];
        $plan['aside'][] = ['what' => 'xml', 'from' => $vm['name'], 'to' => "$aside/domain.xml"];
    }
    foreach ($pkg['nvram'] as $n) {
        if (preg_match('/S\d{14}_VARS/', $n) || !preg_match('/^[A-Za-z0-9_.-]+$/D', $n)) {
            continue;                                     // an Unraid VM snapshot's variables: only with its chain
        }
        $to = "$lv/qemu/nvram/$n";
        if (file_exists($to)) {
            $steps[] = ['do' => 'aside', 'path' => $to, 'to' => "$aside/nvram/$n", 'putback_to' => "$back/nvram/$n"];
            $plan['aside'][] = ['what' => 'file', 'from' => $to, 'to' => "$aside/nvram/$n"];
        }
        $steps[] = ['do' => 'put', 'from' => "{$pkg['path']}/nvram/$n", 'to' => $to, 'mode' => 0644, 'putback_to' => "$back/nvram/$n"];
    }
    if ($pkg['tpm'] && $pkg['uuid'] !== '') {
        $to = "$lv/qemu/swtpm/tpm-states/{$pkg['uuid']}";
        if (file_exists($to)) {
            $steps[] = ['do' => 'aside', 'path' => $to, 'to' => "$aside/tpm/{$pkg['uuid']}", 'putback_to' => "$back/tpm/{$pkg['uuid']}"];
            $plan['aside'][] = ['what' => 'folder', 'from' => $to, 'to' => "$aside/tpm/{$pkg['uuid']}"];
        }
        $steps[] = ['do' => 'copy', 'from' => "{$pkg['path']}/tpm/{$pkg['uuid']}", 'to' => $to, 'replaces' => true, 'putback_to' => "$back/tpm/{$pkg['uuid']}"];
    }
    // a package Kopia brought back lies in the Kopia container's restore folder — what can write there may have changed it:
    // its XML is checked like a partner's (review 1.72.0, H3)
    $steps[] = ['do' => 'define', 'xml' => "{$pkg['path']}/{$pkg['xml']}", 'name' => $vm['name']] + (!empty($version['kopia']) ? ['foreign' => true] : []);
    if ($pkg['autostart']) {
        $steps[] = ['do' => 'autostart', 'name' => $vm['name']];
    }
    $plan['steps'] = $steps;
    $plan['target']['vm_state'] = $now;
    // a snapshot that is gone (the VM deleted with its dataset, the retention past it) is never named as where a disk comes from (K26)
    $lost = array_filter($pkg['disks'], fn ($d) => $d['snapshot'] !== '' && rsSnapStill($d['snapshot'], $ctx) === false);
    $disks = array_map(fn ($d, $i) => $d['snapshot'] !== '' && !isset($lost[$i]) ? "{$d['source']} ({$d['snapshot']})" : $d['source'], $pkg['disks'], array_keys($pkg['disks']));
    if ($disks) {
        $plan['after'][] = ['key' => 'after.vm_disks', 'params' => ['list' => implode(', ', $disks)]];
    }
    if ($lost) {
        $plan['after'][] = ['key' => 'after.vm_disks_gone', 'params' => ['list' => implode(', ', array_column($lost, 'source')), 'n' => count($lost)]];
    }
    $plan['after'][] = ['key' => 'after.vm_start', 'params' => ['name' => $vm['name']]];
    if ($pkg['hostdev']) {
        $plan['notes'][] = ['key' => 'note.vm_hostdev', 'params' => ['n' => $pkg['hostdev']]];
    }
    if ($version) {
        $plan['notes'][] = ['key' => 'note.earlier', 'params' => ['when' => $version['run_time'] ?? $version['time']]];
    }
    return $plan;
}

/**
 * «Put back»: undoes a finished or failed restore from its journal — what each step recorded when it
 * ran, newest first, between the restore's own handling of its containers (stop before, start after:
 * those that ran before the put back, and those the restore had stopped). Itself a restore: what it
 * replaces goes aside too (<x>.putback-<time>).
 */
function rsPlanPutback(array $r, string $stamp): array
{
    $id = textField($r, 'id');
    $j = rsJournal($id);
    $orig = readJson(rsDir($id) . '/plan.json');
    if (!$j || !$orig) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    $plan = rsPlanBase('putback', (string) $j['what'], ['id' => $id, 'of' => (string) $j['kind']]);
    $plan['putback_of'] = $id;
    if (!rsCanPutback($j)) {
        $plan['blockers'][] = ['key' => is_array($j['putback'] ?? null) ? 'restore_putback_done' : 'restore_putback_not', 'params' => []];
        return $plan;
    }
    // a pull swapped in as its share (gap 6) is the share now: its removal waits until the swap is put back
    if (($j['kind'] ?? '') === 'partner' && rspSwappedBy($id) !== null) {
        $plan['blockers'][] = ['key' => 'restore_putback_swapped', 'params' => ['share' => substr((string) ($j['target']['unit'] ?? ''), 6)]];
        return $plan;
    }
    // a pull that holds more than it brought (review 1.81.0, M3: it was the share for a while — the user's writes and the
    // snapshots taken of it meanwhile; or snapshots or bytes not of the pull): never removed, said what it holds
    foreach (rsUndoSteps($j) as $s) {
        if (($s['do'] ?? '') !== 'drop' || !is_string($s['dataset'] ?? null) || !rspDsExists($s['dataset'])) {
            continue;
        }
        $holds = rspDropHolds($j, $s['dataset']);
        if ($holds === null) {
            continue;
        }
        $plan['blockers'][] = $holds['swapped'] !== null
            ? ['key' => 'restore_putback_was_share', 'params' => ['dataset' => $s['dataset'], 'share' => substr((string) ($j['target']['unit'] ?? ''), 6), 'entry' => $holds['swapped']]]
            : ($holds['snaps'] ? ['key' => 'restore_putback_holds_snaps', 'params' => ['dataset' => $s['dataset'], 'snaps' => implode(', ', array_map(fn ($x) => substr((string) $x, strpos((string) $x, '@') + 1), $holds['snaps']))]]
                : ['key' => 'restore_putback_holds_written', 'params' => ['dataset' => $s['dataset'], 'bytes' => $holds['written']]]);
        return $plan;
    }
    $fill = function (mixed $v) use (&$fill, $stamp): mixed {
        return is_array($v) ? array_map($fill, $v) : (is_string($v) ? str_replace('{T}', $stamp, $v) : $v);
    };
    $undo = $fill(rsUndoSteps($j));
    // what the restore stopped and left stopped (never what it started again and someone stopped since — he never starts
    // a container the user stopped)
    $also = rsLeftStopped($j);
    $withAlso = fn (array $s): array => $s['do'] === 'start' && !empty($s['only_stopped']) ? $s + ['also' => $also] : $s;
    $pre = $fill((array) ($orig['putback_pre'] ?? []));
    $post = rsShareRootPost($fill((array) ($orig['putback_post'] ?? [])), $j);
    if (($j['kind'] ?? '') === 'db') {
        [$pre, $post] = rsPutbackDbSteps($pre, $post, (string) ($orig['target']['container'] ?? ''), $also);
    }
    $onlyLeft = $undo && !array_filter($undo, fn ($s) => $s['do'] !== 'unfinished');
    if ($onlyLeft) {
        // only a copy cut midway to take away: nothing was replaced, nothing stops for it
        $plan['steps'] = array_merge($undo, $also ? [['do' => 'start', 'containers' => $also, 'only_stopped' => true, 'also' => $also]] : []);
    } elseif ($undo) {
        $plan['steps'] = array_merge(array_map($withAlso, $pre), $undo, array_map($withAlso, $post));
    } elseif ($also) {
        $plan['steps'] = [['do' => 'start', 'containers' => $also, 'only_stopped' => true, 'also' => $also]];
    }
    foreach ($undo as $s) {
        if ($s['do'] === 'move' && !file_exists($s['from']) && !rsDatasetExists($s['dataset'] ?? null)) {
            $plan['blockers'][] = ['key' => 'restore_aside_gone', 'params' => ['path' => $s['from']]];
        }
        if ($s['do'] === 'play' && !is_file($s['file'])) {
            $plan['blockers'][] = ['key' => 'restore_aside_gone', 'params' => ['path' => $s['file']]];
        }
        if ($s['do'] === 'aside') {
            $plan['aside'][] = ['what' => 'putback', 'from' => $s['path'], 'to' => $s['to']];
        }
        if ($s['do'] === 'dump') {
            $plan['aside'][] = ['what' => 'safety_dump', 'from' => $s['container'], 'to' => $s['file']];
        }
        if ($s['do'] === 'drop') {
            $plan['aside'][] = ['what' => 'drop', 'from' => $s['dataset'], 'to' => ''];      // what a pull made — removed, nothing else
        }
        if ($s['do'] === 'unfinished') {
            $plan['aside'][] = ['what' => 'unfinished', 'from' => $s['path'], 'to' => ''];   // into Ms. Dustdevil's storeroom
            if ($b = rsUnfinishedBlocker($s['path'], rsUnfinishedPlace($s['path']))) {
                $plan['blockers'][] = $b;
            }
        }
    }
    $plan['unfinished'] = $onlyLeft;
    $vm = $orig['target']['vm'] ?? ($j['kind'] === 'vm' ? ($orig['target']['name'] ?? null) : null);
    $blockedVm = [];
    if (is_string($vm)) {
        $states = rsVmStates();
        $st = $states === null ? null : ($states[$vm] ?? 'missing');
        if (!in_array($st, [null, 'shut off', 'missing'], true)) {
            $plan['blockers'][] = ['key' => 'restore_vm_running', 'params' => ['name' => $vm, 'state' => $st]];
            $blockedVm[] = $vm;
        }
    }
    // folders put back: never under a VM whose disks lie there and that runs — checked again right before (vms_off)
    if ($j['kind'] === 'files' && $plan['steps']) {
        $touched = [];
        foreach ($undo as $s) {
            foreach ([$s['do'] === 'aside' ? ($s['path'] ?? null) : null, $s['do'] === 'move' ? ($s['to'] ?? null) : null] as $x) {
                if (is_string($x) && $x !== '') {
                    $touched[] = $x;
                }
            }
        }
        $vms = $touched ? rsVmsUsing(array_values(array_unique($touched))) : [];
        foreach ($vms as $v) {
            if ($v['state'] !== 'shut off' && !in_array($v['name'], $blockedVm, true)) {
                $plan['blockers'][] = ['key' => 'restore_vm_uses', 'params' => ['name' => $v['name'], 'state' => $v['state'], 'path' => $v['path']]];
            }
        }
        // a process holding a file of it open (scenario batch C, R2): blocks, and is looked for again right before
        $holders = $touched ? rsOpenHolders(array_values(array_unique($touched))) : [];
        if ($holders) {
            $plan['blockers'][] = ['key' => 'restore_in_use', 'params' => ['names' => implode(', ', $holders), 'path' => implode(', ', array_values(array_unique($touched)))]];
        }
        if ($touched) {
            array_unshift($plan['steps'], ['do' => 'not_open', 'paths' => array_values(array_unique($touched))]);
        }
        if ($vms) {
            array_unshift($plan['steps'], ['do' => 'vms_off', 'paths' => array_values(array_unique($touched)), 'names' => array_column($vms, 'name')]);
            $off = array_values(array_map(fn ($v) => $v['name'], array_filter($vms, fn ($v) => $v['state'] === 'shut off')));
            if ($off) {
                $plan['notes'][] = ['key' => 'note.files_vms_off', 'params' => ['names' => implode(', ', $off)]];
            }
        }
    }
    // libvirt.img put back (gap 7): only with the VM service off — looked at now, and again right before (lv_off)
    $lvOn = ($j['kind'] ?? '') === 'libvirt' && $plan['steps'] ? rsLvServiceOn((string) ($orig['target']['image'] ?? '')) : null;
    if ($lvOn !== null) {
        $plan['blockers'][] = ['key' => $lvOn === 'attached' ? 'restore_libvirt_attached' : 'restore_libvirt_service_on', 'params' => ['path' => (string) ($orig['target']['image'] ?? '')]];
    }
    // a swap put back (gap 6): the share's dataset changes names again — never under an open file, a running VM or an image,
    // neither of the share nor of the set-aside dataset's folder (review H2); never on a pool asleep (L2)
    if (($j['kind'] ?? '') === 'partner_swap' && $plan['steps']) {
        $live = (string) ($orig['target']['path'] ?? '');
        $pool = (string) ($orig['target']['pool'] ?? '');
        if ($pool !== '' && baseAsleep($pool, rspAsleepDisks())) {
            $plan['blockers'][] = ['key' => 'restore_putback_asleep', 'params' => ['base' => $pool]];
        }
        $asides = array_values(array_filter(array_map(fn ($a) => is_array($a) ? (string) ($a['to'] ?? '') : '', (array) ($j['aside'] ?? [])),
            fn ($p) => str_starts_with($p, '/mnt/') && rsCleanPath($p)));
        $plan['after'][] = ['key' => 'after.swap_putback', 'params' => ['dataset' => (string) ($orig['target']['pulled'] ?? ''), 'share' => (string) ($orig['target']['share'] ?? '')]];
        $paths = $live !== '' ? ['/mnt/user/' . (string) ($orig['target']['share'] ?? ''), $live] : [];
        foreach ($paths ? rsVmsUsing($paths) : [] as $v) {
            if ($v['state'] !== 'shut off') {
                $plan['blockers'][] = ['key' => 'restore_vm_uses', 'params' => ['name' => $v['name'], 'state' => $v['state'], 'path' => $v['path']]];
            }
        }
        $look = array_values(array_unique(array_filter(array_merge([$live], $asides))));
        $holders = $look ? rsOpenHolders($look) : [];
        if ($holders) {
            $plan['blockers'][] = ['key' => 'restore_in_use', 'params' => ['names' => implode(', ', $holders), 'path' => implode(', ', $look)]];
        }
        foreach ($look ? rsLoopHolders($look) : [] as $h) {
            $plan['blockers'][] = rsLoopBlocker($h);
        }
        if ($look) {
            $at = 0;
            foreach ($plan['steps'] as $k => $s) {
                $at = $s['do'] === 'stop' ? $k + 1 : $at;
            }
            array_splice($plan['steps'], $at, 0, [['do' => 'not_open', 'paths' => $look]]);
        }
    }
    $now = rsContainersNow();
    // a database's put back plays the safety dump into it: only into a running one, and he never starts it (scenario batch
    // B, R11, for the put back): stopped since the restore — not by him — blocks, as the restore's own plan does
    $db = ($j['kind'] ?? '') === 'db' && $undo ? (string) ($orig['target']['container'] ?? '') : '';
    if ($db !== '' && $now === null) {
        $plan['blockers'][] = ['key' => 'restore_docker_off', 'params' => ['container' => $db]];
    } elseif ($db !== '' && !isset($now[$db])) {
        $plan['blockers'][] = ['key' => 'restore_container_missing', 'params' => ['container' => $db]];
    } elseif ($db !== '' && !$now[$db] && !in_array($db, $also, true)) {
        $plan['blockers'][] = ['key' => 'restore_db_stopped', 'params' => ['container' => $db]];
    }
    $now ??= [];                // Docker off: nothing runs, nothing to stop
    $plan['stops'] = array_values(array_unique(array_merge(...array_map(fn ($s) => $s['do'] === 'stop' ? array_values(array_filter($s['containers'], fn ($n) => $now[$n] ?? false)) : [],
        $plan['steps'] ?: [['do' => '']]))));
    $plan['downtime'] = $plan['stops'] ? (int) ($orig['downtime'] ?? 30) : 0;
    $plan['method'] = $orig['method'] ?? null;
    // what goes aside in a share stays there (nothing is ever deleted): said, or nobody knows what those folders are
    $stay = array_values(array_filter(array_column($plan['aside'], 'to'), fn ($p) => !under((string) $p, '/etc') && str_contains(basename((string) $p), '.putback-')));
    if ($stay) {
        $plan['after'][] = ['key' => 'after.putback_stays', 'params' => ['name' => basename($stay[0]), 'n' => count($stay)]];
    }
    if (!$plan['steps']) {
        $plan['blockers'][] = ['key' => 'restore_putback_not', 'params' => []];
    }
    return $plan;
}

/**
 * What a journal's steps recorded to undo them, newest first — a failed step too when it may have changed something.
 * A journal from before issue #7 names his set-aside folder by its old name: the paths are taken where it lies now
 * (officeHiddenNow(): moved over by Ms. Dustdevil; never written under the old name again).
 */
function rsUndoSteps(array $j): array
{
    $undo = [];
    foreach (array_reverse((array) ($j['steps'] ?? [])) as $s) {
        $u = (array) ($s['undo'] ?? []);
        // (a continued copy has it from the one before, however early it ended itself)
        if ($u && (is_array($s['continue'] ?? null) || in_array($s['state'] ?? '', ['ok', 'warning', 'failed', 'running', 'interrupted'], true))) {
            array_push($undo, ...array_map('rsUndoPaths', $u));
        }
        foreach (rsUnfinishedOf([$s]) as $left) {
            $undo[] = ['do' => 'unfinished'] + $left;           // a copy cut midway: into Ms. Dustdevil's storeroom
        }
    }
    return $undo;
}

/**
 * The copies of his these steps started and never finished (scenario batch D, F5: an array stop or a power cut left a half
 * «<folder>.restored-<stamp>» that looked like a finished restore): a copy step failed, running or interrupted with its
 * note `unfinished` — only paths of his own shape (<name>.restored-<stamp>; Kopia's folder: <name>-<stamp>).
 *
 * @return list<array{path: string, dataset: ?string}>
 */
function rsUnfinishedOf(array $steps): array
{
    $out = [];
    foreach ($steps as $s) {
        $kopia = is_array($s) && ($s['do'] ?? '') === 'kopia';
        $left = is_array($s) && ($kopia || ($s['do'] ?? '') === 'copy') && in_array($s['state'] ?? '', ['failed', 'running', 'interrupted'], true) ? ($s['unfinished'] ?? null) : null;
        $path = is_array($left) && is_string($left['path'] ?? null) ? $left['path'] : '';
        if (str_starts_with($path, '/') && preg_match($kopia ? '#/[A-Za-z0-9_.-]+-\d{8}-\d{6}$#D' : '/\.restored-\d{8}-\d{6}$/D', $path) && rsCleanPath(dirname($path))) {
            $ds = $left['dataset'] ?? null;
            $out[] = ['path' => $path, 'dataset' => is_string($ds) && preg_match('/^[A-Za-z0-9_.:\/ -]+$/D', $ds) ? $ds : null];
        }
    }
    return $out;
}

/**
 * Where an unfinished copy lies now — each part on its pool or disk, the storeroom it goes into, why it can't go
 * (asleep, a filesystem of its own) — looked at as Ms. Dustdevil looks at what he left (her clLeftoverPlace()), never
 * waking a disk. Null: her helpers aren't there.
 */
function rsUnfinishedPlace(string $path): ?array
{
    if (isset($GLOBALS['rs']['unfinished_place'])) {
        return ($GLOBALS['rs']['unfinished_place'])($path);       // tests: a fixture's parts
    }
    if (!function_exists('clLeftoverPlace') || !function_exists('clRoots')) {
        return null;
    }
    $keep = $GLOBALS['clCtx'] ?? null;
    try {
        $GLOBALS['clCtx'] = ['roots' => clRoots(), 'asleep' => sleepingDisks()];
        $mounts = [];
        foreach (mountTable() as $m) {
            $mounts[$m['mount']] = $m;
        }
        return clLeftoverPlace(['path' => $path], false, $mounts);
    } finally {
        $GLOBALS['clCtx'] = $keep;
    }
}

/** An unfinished copy, said in the plan when it can't go now: why — or null */
function rsUnfinishedBlocker(string $path, ?array $place): ?array
{
    if ($place === null || !($place['known'] ?? false)) {
        return ['key' => 'restore_unfinished_stays', 'params' => ['path' => $path]];
    }
    if (($place['why'] ?? null) === 'asleep') {
        return ['key' => 'restore_unfinished_asleep', 'params' => ['path' => $path, 'base' => implode(', ', (array) $place['asleep'])]];
    }
    return ($place['why'] ?? null) !== null ? ['key' => 'restore_unfinished_stays', 'params' => ['path' => $path]] : null;
}

/** An undo step's paths (path, from, to, putback_to) where his set-aside folder lies now — nothing else of it touched */
function rsUndoPaths(mixed $step): mixed
{
    if (!is_array($step)) {
        return $step;
    }
    foreach (['path', 'from', 'to', 'putback_to'] as $k) {
        if (is_string($step[$k] ?? null) && str_starts_with($step[$k], '/')) {
            $step[$k] = officeHiddenNow($step[$k]);
        }
    }
    return $step;
}

function rsDatasetExists(?string $ds): bool
{
    return $ds !== null && $ds !== '' && run(['zfs', 'list', '-H', '-o', 'name', $ds], 20)[0] === 0;
}

// ===================================================================== restoring: starting one

/**
 * Starts a restore the user saw in the preview: the plan is built again from a fresh look, must carry
 * the same token and nothing may block it; then its folder (data/restore/<id>, root only) gets the plan
 * and a journal, and the host's atd runs the job.
 */
function rsStart(array $r): array
{
    $plan = rsPlan($r);
    if (!hash_equals($plan['token'], textField($r, 'token'))) {
        throw new Problem('restore_changed');
    }
    $id = rsLaunch($plan);
    for ($i = 0; $i < 24; $i++) {
        usleep(250000);
        if ((rsJournal($id)['result'] ?? 'queued') !== 'queued') {
            break;
        }
    }
    return ['ok' => true, 'id' => $id, 'journal' => rsJournal($id), 'state' => rsScan()];
}

/** Writes a plan and its journal into a folder of its own (root only) and hands the job to the host's atd — the id; $run false: only written (tests) */
function rsLaunch(array $plan, bool $run = true): string
{
    if ($plan['blockers']) {
        throw new Problem($plan['blockers'][0]['key'], $plan['blockers'][0]['params'] ?? []);
    }
    if (!$plan['steps']) {
        throw new Problem('restore_putback_not');
    }
    // sizes still being measured: whether it fits isn't known yet (scenario batch D, F9: started anyway, the copy filled the
    // pool to 0 B) — only the dialog waited; now he does too
    if (!empty($plan['sizes']['measuring'])) {
        throw new Problem('restore_measuring');
    }
    $id = $plan['stamp'] . '-' . bin2hex(random_bytes(2));
    rsPrivateDir(rsData());
    rsPrivateDir(rsDir($id));
    writeAtomic(rsDir($id) . '/plan.json', jsonEncode($plan), 0600, 0, 0);
    $j = rsJournalNew($id, $plan);
    rsJournalWrite($j);
    rsMarkOthers($plan, $id, 'queued');
    if (!$run) {
        return $id;
    }
    try {
        hostLaunch('restore-job', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'restore', $id]);
    } catch (Problem $p) {
        $j['result'] = 'refused';
        $j['reason'] = $p->key;
        $j['finished'] = time();
        rsJournalWrite($j);
        rsMarkOthers($plan, $id, 'refused');
        throw $p;
    }
    logLine("Mr. Restori: started $id ({$plan['kind']}: {$plan['what']}) via at");
    return $id;
}

/** A new journal from a plan: every step pending */
function rsJournalNew(string $id, array $plan): array
{
    return [
        'id'         => $id,
        'kind'       => $plan['kind'],
        'what'       => $plan['what'],
        'target'     => $plan['target'],
        'method'     => $plan['method'],
        'created'    => time(),
        'started'    => null,
        'finished'   => null,
        'pid'        => null,
        'result'     => 'queued',
        'reason'     => null,
        'steps'      => array_map(fn ($s) => $s + ['state' => 'pending'], $plan['steps']),
        'aside'      => [],
        'stopped'    => [],
        'safety'     => [],
        'sizes'      => $plan['sizes'],
        'sizes_all'  => $plan['sizes_all'] ?? null,
        'downtime'   => $plan['downtime'],
        'after'      => $plan['after'],
        'putback_of' => $plan['putback_of'],
        'putback'    => null,
        'continue_of' => $plan['continue_of'] ?? null,
        'continued'  => null,
    ];
}

/** Notes on a restore that a put back of it started, and how that went ($mark `continued`: another one that goes on with it) */
function rsMarkPutback(string $of, string $id, string $result, string $mark = 'putback'): void
{
    $j = rsJournal($of);
    if ($j) {
        $j[$mark] = ['id' => $id, 'result' => $result];
        rsJournalWrite($j, false);
    }
}

/** The same on every restore this one ($x: its plan or journal) is about: what it puts back, what it continues */
function rsMarkOthers(array $x, string $id, string $result): void
{
    foreach (['putback_of' => 'putback', 'continue_of' => 'continued'] as $of => $mark) {
        if (is_string($x[$of] ?? null) && $x[$of] !== '') {
            rsMarkPutback($x[$of], $id, $result, $mark);
        }
    }
}

// ===================================================================== restoring: the job

/**
 * "php agent.php job restore <id>" — run by the host's atd (rsStart), never as a child of the agent.
 * Takes the engine's lock or says who holds it (refused, exit 75 like the engine), then runs the plan's
 * steps one by one, journaling each. At the first step that fails it stops and touches nothing more:
 * «Put back» undoes what was done (each step recorded how).
 */
function rsJob(array $args): int
{
    $id = (string) ($args[0] ?? '');
    if (!preg_match(RS_ID_PATTERN, $id)) {
        fwrite(STDERR, "restore: no such restore\n");
        return 2;
    }
    $j = rsJournal($id);
    $plan = readJson(rsDir($id) . '/plan.json');
    if (!$j || !$plan || ($j['result'] ?? '') !== 'queued') {
        fwrite(STDERR, "restore $id: nothing to do\n");
        return 1;
    }
    $lock = rsLockTake((string) $j['what'], (string) $j['kind']);
    if (!is_resource($lock)) {
        $j['result'] = 'refused';
        $j['reason'] = 'restore_busy_' . (in_array($lock['holder'] ?? '', BACKUP_HOLDERS, true) ? $lock['holder'] : 'other');
        $j['reason_params'] = ['what' => (string) ($lock['what'] ?? ''), 'run' => (string) ($lock['run'] ?? '')];
        $j['finished'] = time();
        rsJournalWrite($j);
        rsMarkOthers($j, $id, 'refused');
        rsLog($id, "Refused: the engine's lock is held ({$j['reason']})");
        return 75;
    }
    $GLOBALS['rsStop'] = false;
    $GLOBALS['rsStopWhy'] = null;
    $GLOBALS['rs']['target_wait'] = RST_JOB_WAIT;          // round 4 (review A1): a target the agent lets go right now is waited for, a few seconds
    if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
            pcntl_signal($sig, function (): void { $GLOBALS['rsStop'] = true; });
        }
        rsArrayStopSignal();
    }
    drillMarker('restore', $id);          // agent.sh's drill_release ends it at the array stop (its lock file lies on the pool)
    rsSnapReadSweep();                    // snapshot mounts a killed job left (restore-mounts.php)
    $j['result'] = 'running';
    $j['started'] = time();
    $j['pid'] = getmypid();
    rsJournalWrite($j);
    rsMarkOthers($j, $id, 'running');
    rsLog($id, "Restore $id ({$j['kind']}: {$j['what']}), " . count($j['steps']) . ' steps');
    $failed = $warn = false;
    // a put back waits while his let-go's job deletes what his journals name (1.99.8, the code review's F5: let go, hired
    // again, «Put back» while that job still ran) — and holds its lock shared meanwhile, so none starts while it runs
    $letgo = ($j['kind'] ?? '') === 'putback' ? rsLetGoWait($j, $id) : null;
    // the journal can't be written (its folder gone or full): no further step without it — and the containers this
    // restore stopped start again right away, since no «Put back» can find them (review 1.72.0, H4)
    $lost = null;
    $write = function () use (&$j, &$lost, &$failed, $id): void {
        try {
            rsJournalWrite($j);
        } catch (Throwable $e) {
            if ($lost === null) {
                logLine("Mr. Restori: $id - its journal can't be written (" . $e->getMessage() . '): no further step');
            }
            $lost ??= $e->getMessage();
            $failed = true;
        }
    };
    try {
        foreach (array_keys($j['steps']) as $i) {
            if ($failed || $GLOBALS['rsStop']) {
                $j['steps'][$i]['state'] = 'skipped';
                continue;
            }
            $j['steps'][$i]['state'] = 'running';
            $j['steps'][$i]['started'] = time();
            $write();
            if ($lost !== null) {
                $j['steps'][$i]['state'] = 'skipped';
                continue;
            }
            rsLog($id, sprintf('Step %d/%d: %s', $i + 1, count($j['steps']), rsStepLine($j['steps'][$i])));
            try {
                $res = rsStep($j, $i);
            } catch (Throwable $e) {
                $res = ['state' => 'failed', 'detail' => $e->getMessage()];
            }
            if ($res['state'] === 'failed' && ($gone = rstGoneNote($j['steps'][$i])) !== null) {
                $res['more'] = array_merge((array) ($res['more'] ?? []), [$gone]);         // the disk it read from isn't there any more: said (F27, F28)
            }
            $j['steps'][$i] = array_merge($j['steps'][$i], $res, ['finished' => time()]);
            rsLog($id, "  -> {$res['state']}" . (($res['detail'] ?? '') !== '' ? ': ' . mb_substr((string) $res['detail'], 0, 600) : ''));
            $failed = $res['state'] === 'failed';
            $warn = $warn || $res['state'] === 'warning';
            $write();
        }
        // asked to stop: said in the record — what still follows may take its time, without a heartbeat (rsJobStale())
        if ($GLOBALS['rsStop']) {
            $j['stop_asked'] = time();
            $write();
        }
        // «Make it a dataset of its own»: a failure (or a stop) rolls back by itself - the folder back, its dataset gone
        if (($failed || $GLOBALS['rsStop']) && ($j['kind'] ?? '') === 'make_dataset') {
            mdRollback($j);
        }
        // «Back into a plain folder» (2026-10-29): the dataset back in its place, the job's copy into the storeroom
        if (($failed || $GLOBALS['rsStop']) && ($j['kind'] ?? '') === 'make_folder') {
            mfRollback($j);
        }
    } finally {
        rsPeekRelease($j);                // a partner's kept moment mounted for the copies: never left mounted
        rsfReleaseAll();                  // a USB disk of plain files held for the copies: let go, however the job ended
        $stopped = $GLOBALS['rsStop'];
        // 2.0.2: what came back has a gap one knows of - the end is never a plain «done»
        $gap = rsGapKnown($j);
        $j['result'] = $failed || $stopped ? 'failed' : ($warn || $gap ? 'warnings' : 'ok');
        if ($stopped) {
            $j['reason'] = ($GLOBALS['rsStopWhy'] ?? null) === 'array_stopping' ? 'restore_array_stopping' : 'restore_stopped';
        }
        $j['finished'] = time();
        $write();
        if ($lost !== null && rsLeftStopped($j)) {
            try {
                $back = rsDoStart($j, ['containers' => rsLeftStopped($j), 'only_stopped' => true]);
                logLine("Mr. Restori: $id - started again without a journal: " . implode(', ', $back['started'] ?? []) . (($back['state'] ?? '') !== 'ok' ? ' (not all: ' . ($back['params']['containers'] ?? '') . ')' : ''));
            } catch (Throwable $e) {
                logLine("Mr. Restori: $id - could not start its containers again: " . $e->getMessage());
            }
        }
        try {
            rsMarkOthers($j, $id, $j['result']);
        } catch (Throwable) {
        }
        $made = in_array($j['kind'] ?? '', ['make_dataset', 'make_folder'], true) && $j['result'] !== 'failed';
        if ($made) {
            rsDatasetTold(true);          // 2.1.2: while no run can begin yet
        }
        rsLockRelease($lock);
        if ($made) {
            rsDatasetTold(false);
        }
        if (is_resource($letgo)) {
            flock($letgo, LOCK_UN);
            fclose($letgo);
        }
        drillMarker('restore', null);
        rsLog($id, "Done: {$j['result']}");
    }
    logLine("Mr. Restori: $id ({$j['kind']}: {$j['what']}) - {$j['result']}");
    return $j['result'] === 'failed' ? 1 : 0;
}

/**
 * 2.1.2: a folder became a dataset of its own, or a plain folder again - was it Kopia's, its keys go elsewhere now: the engine is told while this
 * job still holds its lock ($locked: kopiaKeysMade()), and right after it a look is asked for, whether anybody has the page open or not. Whatever
 * goes wrong here, the job went through.
 */
function rsDatasetTold(bool $locked): void
{
    try {
        $h = $GLOBALS['kopiaKeysMade'] ?? [];          // the tests'
        $locked ? kopiaKeysMade($h) : kopiaKeysKept($h['settings'] ?? kopiaKeysSettings(), false, $h);
    } catch (Throwable $e) {
        logLine('Mr. Restori: where Kopia\'s keys go now could not be told: ' . $e->getMessage());
    }
}

/**
 * A put back's wait for Mr. Restori's let-go job (officeLetGoWait(): its lock, shared): said in his log when it has to wait,
 * the heartbeat goes on meanwhile; asked to stop while waiting, nothing is done (every step skipped). The lock's handle, or
 * null. $GLOBALS['rs']['letgo_run_dir']: the tests'.
 *
 * @return resource|null
 */
function rsLetGoWait(array &$j, string $id)
{
    $said = false;
    return officeLetGoWait('asides', function () use (&$j, &$said, $id): bool {
        if (!$said) {
            $said = true;
            rsLog($id, 'Waiting: his let-go is still deleting what his journals name');
        }
        return rsBeat($j);
    }, $GLOBALS['rs']['letgo_run_dir'] ?? null);
}

/** A step in one line, for the log */
function rsStepLine(array $s): string
{
    $parts = [$s['do']];
    foreach (['containers', 'container', 'path', 'from', 'to', 'file', 'name', 'xml', 'unit', 'snap', 'dataset'] as $k) {
        if (isset($s[$k]) && $s[$k] !== '' && $s[$k] !== null) {
            $parts[] = "$k=" . (is_array($s[$k]) ? implode(',', $s[$k]) : (string) $s[$k]);
        }
    }
    return implode(' ', $parts);
}

function rsStep(array &$j, int $i): array
{
    // what the step reads out of a ZFS snapshot (`.zfs/snapshot/<name>/…` as planned) is read under a read-only mount of
    // the office's own, held while the step runs (restore-mounts.php: never the automount); its pool asleep or the
    // snapshot gone: «gone», nothing done. The journal and the result keep the snapshot's paths as planned.
    $planned = $j['steps'][$i];
    $j['steps'][$i] = rsSnapReadStep($planned, $back, $gone);
    if ($gone !== null) {
        $j['steps'][$i] = $planned;
        rsSnapReadRelease('job');
        return rsFail('gone', ['path' => $gone]);
    }
    // the snapshots named by the plan (`guids`): mounted now — that very one, not another dataset's on the same mountpoint —,
    // so it can't be destroyed and made anew any more: still the same one?
    foreach ((array) ($planned['guids'] ?? []) as $snapshot => $guid) {
        try {
            $is = rsNamedLook((string) $snapshot)['guid'] ?? null;
        } catch (Problem) {
            $is = null;
        }
        if ($is !== $guid || !isset(rsSnapReadMine()[$snapshot]['tags']['job'])) {
            $j['steps'][$i] = $planned;
            rsSnapReadRelease('job');
            return rsFail('snapshot_other', ['snapshot' => (string) $snapshot]);
        }
    }
    try {
        $res = rsStepDo($j, $i);
    } finally {
        if ($back) {
            $j['steps'][$i] = rsSnapReadBack($j['steps'][$i], $back);
        }
        rsSnapReadRelease('job');
    }
    return $back ? rsSnapReadBack($res, $back) : $res;
}

function rsStepDo(array &$j, int $i): array
{
    $s = $j['steps'][$i];
    return match ($s['do']) {
        'stop'      => rsDoStop($j, $s),
        'start'     => rsDoStart($j, $s),
        'dump'      => rsDoDump($j, $s),
        'ready'     => rsDoReady($j, $s),
        'play'      => rsDoPlay($j, $i),
        'verify'    => rsDoVerify($j, $s),
        'aside'     => rsDoAside($j, $s),
        'move'      => rsDoMove($j, $s),
        'fresh'     => rsDoFresh($j, $s),
        'copy'      => !empty($s['fill']) ? rsDoFill($j, $i) : rsDoCopy($j, $i),
        'put'       => rsDoPut($j, $s),
        'dumpxml'   => rsDoDumpXml($j, $s),
        'define'    => rsDoDefine($j, $s),
        'undefine'  => rsDoVirsh($j, ['undefine', (string) $s['name'], '--keep-nvram', '--keep-tpm']),
        'autostart' => rsDoVirsh($j, ['autostart', (string) $s['name']]),
        'kopia'     => rsDoKopia($j, $i),
        'vms_off'   => rsDoVmsOff($s),
        'db_running' => rsIsRunning((string) ($s['container'] ?? '')) ? ['state' => 'ok'] : rsFail('db_stopped', ['container' => (string) ($s['container'] ?? '')]),
        'unfinished' => rsDoUnfinished($j, $s),
        'not_open'  => rsDoNotOpen($s),
        'maintenance_off' => rsDoMaintenanceOff($j, $s),
        'share_root' => rsDoShareRoot($j, $s),
        'pull'      => rsDoPull($j, $i),
        'mount'     => rsDoMount($j, $s),
        'drop'      => rsDoDrop($j, $s),
        'peek_mount' => rsDoPeekMount($j, $s),
        'peek_umount' => rsDoPeekUmount($j, $s),
        'files_open'  => rsfDoOpen($j, $s),
        'files_close' => rsfDoClose($j, $s),
        'files_place' => rsfDoPlace($j, $s),
        'files_start' => rsfDoStart($j, $i),
        'pull_local' => rsDoPullLocal($j, $i),
        'start_from' => rsDoStartFrom($j, $i),
        'pull_umount' => rsDoPullUmount($j, $s),
        'lv_off'     => rsDoLvOff($s),
        'lv_build'   => rsDoLvBuild($j, $i),
        'swap_out'   => rsDoSwapOut($j, $i),
        'swap_in'    => rsDoSwapIn($j, $i),
        'swap_unsettle' => rsDoSwapUnsettle($j, $s),
        'swap_back'  => rsDoSwapBack($j, $s),
        'md_stopped' => mdDoStopped($j, $s),
        'md_aside'   => mdDoAside($j, $s),
        'md_create'  => mdDoCreate($j, $s),
        'md_copy'    => mdDoCopy($j, $i),
        'md_compare' => mdDoCompare($j, $s),
        'md_vm_stop' => mdDoVm($j, $s, false),
        'md_vm_start' => mdDoVm($j, $s, true),
        'md_store'   => mdDoStore($j, $s),
        'mf_aside'   => mfDoAside($j, $s),
        'mf_store'   => mfDoStore($j, $s),
        default     => ['state' => 'failed', 'detail' => "unknown step {$s['do']}"],
    };
}

/*
 * A database client's output on its way into a restore's log.txt, every line cut at RS_LOG_LINE_MAX bytes with
 * «… (n bytes cut)»: MariaDB 11.8's client echoes a failed statement whole (--print-query-on-error, on by default —
 * ≈ 1 MB of row data per failed INSERT on a large server, 2026-10-08). Its --skip-print-query-on-error would stop that, but
 * the clients he plays with don't all know it (MySQL's `mysql`, MariaDB before 11 — an unknown option ends them, a
 * `--loose-` one leaves a warning line that reads as an error), so the cut is the office's, the same for every client.
 * A process of its own (PHP, no ini): the client writes into its stdin while he writes the dump into the client's —
 * nothing of his loop waits on it. It never stops reading (the client never blocks on a full pipe); the error lines'
 * beginnings («ERROR 1062 (23000) at line …») stay, which is what rsDoPlay() reads.
 */
const RS_LOG_LINE_MAX = 2048;
const RS_LOG_CUT = <<<'PHP'
$out = @fopen($argv[1], 'ab') ?: fopen('/dev/null', 'wb');
$max = max(1, (int) $argv[2]);
while (($part = fgets(STDIN, $max + 1)) !== false) {
    if (str_ends_with($part, "
") || strlen($part) < $max) {
        fwrite($out, $part);
        continue;
    }
    $cut = 0;
    while (($rest = fgets(STDIN, 65536)) !== false) {
        if (str_ends_with($rest, "
")) {
            $cut += strlen($rest) - 1;
            break;
        }
        $cut += strlen($rest);
    }
    fwrite($out, $part . ($cut > 0 ? "… ($cut bytes cut)" : '') . "
");
}
PHP;

/** The cutter of a client's output into $log (RS_LOG_CUT): [its process, the end the client writes into], or null */
function rsLogCutter(string $log, int $max = RS_LOG_LINE_MAX): ?array
{
    $p = proc_open([PHP_BINARY, '-n', '-r', RS_LOG_CUT, '--', $log, (string) $max],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'a']], $pipes, '/', rsEnv());
    return is_resource($p) ? [$p, $pipes[0]] : null;
}

function rsEnv(): array
{
    return ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root'];
}

/** A command of a step; what it says on stderr (and a failure) goes into the restore's log */
function rsRun(array $j, array $cmd, int $timeout = 120): array
{
    [$exit, $out, $err] = run($cmd, $timeout);
    if ($exit !== 0 || trim($err) !== '') {
        $short = implode(' ', array_map(fn ($a) => strlen((string) $a) > 100 ? substr((string) $a, 0, 97) . '...' : (string) $a, $cmd));
        rsLog($j['id'], "  $short -> exit $exit" . (trim($err) !== '' ? ': ' . mb_substr(trim($err), 0, 2000) : ''));
    }
    return [$exit, $out, $err];
}

/**
 * A zfs rename of his (a dataset with its snapshots and the datasets inside it): every mount of those snapshots taken down
 * first — zfsRenameFree() (agent/lib/mounts.php: a rename while one is still listed for its automount can make the next look
 * at it panic Unraid 7.4.0's kernel); what still holds one refuses it, said with who holds it. [exit, out, err, that refusal
 * as the step's failure — or null]
 *
 * @return array{0: int, 1: string, 2: string, 3: ?array}
 */
function rsZfsRename(array $j, string $zfs, string $from, string $to, int $timeout): array
{
    $left = zfsRenameFree($from, 'Mr. Restori');
    if ($left) {
        $held = zfsRenameHeld($from, $left);
        rsLog($j['id'], "  zfs rename $from refused: its snapshots are still mounted at " . implode(', ', array_column($left, 'path')));
        return [1, '', 'still mounted: ' . implode(', ', array_column($left, 'path')), rsFail($held['key'], $held['params'])];
    }
    [$exit, $out, $err] = rsRun($j, [$zfs, 'rename', $from, $to], $timeout);
    return [$exit, $out, $err, null];
}

function rsFail(string $note, array $params = [], string $detail = ''): array
{
    return ['state' => 'failed', 'note' => $note, 'params' => $params, 'detail' => $detail];
}

function rsIsRunning(string $c): bool
{
    [$exit, $out] = run(['docker', 'inspect', '-f', '{{.State.Running}}', $c], 20);
    return $exit === 0 && trim($out) === 'true';
}

/** Folders on the way to a file he writes: root only when he makes them */
function rsMkdirs(string $dir): bool
{
    return is_dir($dir) || @mkdir($dir, 0700, true);
}

/**
 * The folders of $dir that aren't there, made top down: the lowest $depth of them like their counterparts above $like
 * (the moment's folders: mode and owner — a deleted folder comes back as it was), any above those like the nearest folder
 * that is there (the share's own, or the restore folder's) — never root-only where the user reaches them over the network.
 * Never through a link: every folder of the way is lstat'ed (review 1.81.0, M1: is_dir() followed one), the one link
 * allowed is an exclusive share's own link to its pool (officeUnraidPath()), and only as the end of the way.
 */
function rsMkdirsLike(string $dir, string $like, int $depth): bool
{
    $missing = [];
    for ($d = $dir; ; $d = dirname($d)) {
        if ($d === '/' || $d === '.') {
            return false;
        }
        clearstatcache(true, $d);
        if (is_link($d)) {
            if (officeUnraidPath($d, dirname($d, 2)) === $d) {
                return false;
            }
            break;
        }
        if (is_dir($d)) {
            break;
        }
        if (file_exists($d)) {
            return false;
        }
        $missing[] = $d;
    }
    $near = @stat($d);
    foreach (array_reverse($missing) as $m) {
        $k = $m === $dir ? 0 : count(explode('/', trim(substr($dir, strlen($m)), '/')));
        $src = $k < $depth ? @stat($k === 0 ? $like : dirname($like, $k)) : $near;
        if (!@mkdir($m, 0700) && !is_dir($m)) {
            return false;
        }
        if ($src) {
            @chown($m, (int) $src['uid']);
            @chgrp($m, (int) $src['gid']);
            @chmod($m, (int) $src['mode'] & 07777);
        }
        $near = $src ?: $near;
    }
    return true;
}

/**
 * Is a place free for something new? Nothing there — or, for a dataset, the empty folder its old
 * mountpoint may leave behind (ZFS mounts over an empty folder).
 */
function rsFreePlace(string $path, bool $dataset = false): bool
{
    clearstatcache(true, $path);
    if (is_link($path)) {
        return false;
    }
    if (!file_exists($path)) {
        return true;
    }
    return $dataset && is_dir($path) && count(@scandir($path) ?: ['x', 'y', 'z']) === 2;
}

/** Was something put aside from this path in this restore? */
function rsAsideOf(array $j, string $path): ?array
{
    foreach (array_reverse((array) $j['aside']) as $a) {
        if (($a['from'] ?? '') === $path) {
            return $a;
        }
    }
    return null;
}

/** Writes the heartbeat (and progress) every few seconds while a long step runs; true when asked to stop */
function rsBeat(array &$j, ?int $i = null, ?array $progress = null): bool
{
    static $last = 0;
    if ($i !== null && $progress !== null) {
        $j['steps'][$i]['progress'] = $progress;
    }
    if (!empty($GLOBALS['rsStop']) && ($GLOBALS['rsStopWhy'] ?? null) !== 'budget') {       // a step's budget: the drill itself goes on
        $j['stop_asked'] ??= time();
    }
    if (hrtime(true) / 1e9 - $last >= 2) {          // the monotonic clock: a clock stepped back never stops the beat
        $last = hrtime(true) / 1e9;
        rsJournalWrite($j);
    }
    return rsWatch();
}

/**
 * Asked to stop? SIGTERM (the job's handler), the array being stopped — end at once: the job holds the engine's lock
 * file open on the pool —, a deadline the job set (the drill's: ≥ 15 min before the next backup, a time of day) or a step's
 * own budget (a span, on the monotonic clock). var.ini is read at most every 2 s.
 */
function rsWatch(): bool
{
    static $looked = 0;
    if (empty($GLOBALS['rsStop']) && hrtime(true) / 1e9 - $looked >= 2) {      // monotonic: a step back never stops the look
        $looked = hrtime(true) / 1e9;
        if (rsArrayStopping()) {
            $GLOBALS['rsStop'] = true;
            $GLOBALS['rsStopWhy'] ??= 'array_stopping';
        } elseif (!empty($GLOBALS['rsDeadline']) && time() >= (int) $GLOBALS['rsDeadline']) {       // a time of day: the drill's, before the next backup
            $GLOBALS['rsStop'] = true;
            $GLOBALS['rsStopWhy'] ??= (string) ($GLOBALS['rsDeadlineWhy'] ?? 'deadline');
        } elseif (!empty($GLOBALS['rsBudget']) && hrtime(true) / 1e9 >= (float) $GLOBALS['rsBudget']) {      // a span: a step's own
            $GLOBALS['rsStop'] = true;
            $GLOBALS['rsStopWhy'] ??= 'budget';
        }
    }
    return !empty($GLOBALS['rsStop']);
}

/**
 * SIGUSR1 = agent.sh's array-stop hook (drill_release): «the array is being stopped» — the reason is array_stopping even
 * when the hook comes before Unraid's var.ini says Stopping (scenario batch D, F4: a TERM read as «stopped from outside»).
 */
function rsArrayStopSignal(): void
{
    pcntl_signal(SIGUSR1, function (): void {
        $GLOBALS['rsStopWhy'] ??= 'array_stopping';
        $GLOBALS['rsStop'] = true;
    });
}

/** var.ini says the array is being stopped (Stopping, Stopped — like the engine's array_stopping()) */
function rsArrayStopping(): bool
{
    return in_array((string) (readCfg($GLOBALS['rs']['var_ini'] ?? '/var/local/emhttp/var.ini')['fsState'] ?? ''), ['Stopping', 'Stopped'], true);
}

// --------------------------------------------------------------------- containers

/** Stops the running ones (docker stop: SIGTERM, 60 s); notes which ran, so they start again */
function rsDoStop(array &$j, array $s): array
{
    $stopped = [];
    foreach ((array) $s['containers'] as $c) {
        if (!rsIsRunning($c)) {
            continue;
        }
        [$exit, , $err] = rsRun($j, ['docker', 'stop', '-t', '60', $c], 150);
        if ($exit !== 0) {
            return rsFail('stop_failed', ['container' => $c], trim($err)) + ['stopped' => $stopped];
        }
        $stopped[] = $c;
        if (!in_array($c, $j['stopped'], true)) {
            $j['stopped'][] = $c;
        }
        rsBeat($j);
    }
    return ['state' => 'ok', 'stopped' => $stopped];
}

/** Starts them — with only_stopped just those this restore stopped (and those named in "also": a put back's) */
function rsDoStart(array &$j, array $s): array
{
    $want = (array) $s['containers'];
    if (!empty($s['only_stopped'])) {
        $want = array_values(array_filter($want, fn ($c) => in_array($c, $j['stopped'], true) || in_array($c, (array) ($s['also'] ?? []), true)));
    }
    $started = $bad = [];
    $detail = '';
    foreach ($want as $c) {
        if (rsIsRunning($c)) {
            continue;
        }
        [$exit, , $err] = rsRun($j, ['docker', 'start', $c], 120);
        if ($exit !== 0) {
            $bad[] = $c;
            $detail = trim($err);
            continue;
        }
        $started[] = $c;
    }
    if ($bad) {
        return ['state' => !empty($s['need']) ? 'failed' : 'warning', 'note' => 'start_failed', 'params' => ['containers' => implode(', ', $bad)],
                'detail' => $detail, 'started' => $started];
    }
    return ['state' => 'ok', 'started' => $started];
}

/**
 * A Nextcloud restored from the engine's snapshot: its config.php came back with the maintenance mode on (the
 * engine switches it on before the snapshots) — `occ maintenance:mode --off` as its user, only while its container
 * runs (Nextcloud may need a moment after the start: up to three tries). Never failed: a container that doesn't run
 * or an occ that refuses is a warning naming the command for the user; config.php is never touched by hand.
 */
function rsDoMaintenanceOff(array &$j, array $s): array
{
    ['container' => $c, 'occ' => $occ, 'user' => $user] = $f = ['container' => (string) ($s['container'] ?? ''), 'occ' => (string) ($s['occ'] ?? ''), 'user' => (string) ($s['user'] ?? '')];
    $words = ['container' => $c, 'command' => rsnCommand($f, 'maintenance:mode --off')];
    if (rsnFacts($s) === null) {
        return ['state' => 'warning', 'note' => 'nc_maintenance_failed', 'params' => ['command' => 'php occ maintenance:mode --off'] + $words];
    }
    $docker = (string) ($GLOBALS['rs']['docker'] ?? 'docker');      // tests: a stand-in
    [$exit, $out] = run([$docker, 'inspect', '-f', '{{.State.Running}}', $c], 20);
    if ($exit !== 0 || trim($out) !== 'true') {
        return ['state' => 'warning', 'note' => 'nc_not_running', 'params' => $words];
    }
    $detail = '';
    for ($try = 1; $try <= 3; $try++) {
        [$exit, $out, $err] = rsRun($j, [$docker, 'exec', '-u', $user, $c, 'php', $occ, 'maintenance:mode', '--off'], 120);
        if ($exit === 0) {
            return ['state' => 'ok'];
        }
        $detail = mb_substr(trim($err !== '' ? $err : $out), 0, 600);
        if ($try < 3) {
            sleep((int) ($GLOBALS['rs']['nc_wait'] ?? 5));
            if (rsBeat($j)) {
                break;
            }
        }
    }
    return ['state' => 'warning', 'note' => 'nc_maintenance_failed', 'params' => $words, 'detail' => $detail];
}

// --------------------------------------------------------------------- databases

/**
 * The script run inside a database container (sh -c): fixed text and variable names from RS_ENV_VARS —
 * the values never leave the container; a database's name comes as $1.
 */
function rsDbScript(string $what, array $s): string
{
    $u = (string) ($s['user_var'] ?? '');
    $p = (string) ($s['password_var'] ?? '');
    foreach ([$u, $p] as $v) {
        if ($v !== '' && !in_array($v, RS_ENV_VARS, true)) {
            throw new Problem('command_failed', ['detail' => 'variable name']);
        }
    }
    switch ($s['type']) {
        case 'postgres':
            $env = 'PGPASSWORD="${' . ($p ?: 'POSTGRES_PASSWORD') . ':-}"';
            $who = '-U "${' . ($u ?: 'POSTGRES_USER') . ':-postgres}"';
            return match ($what) {
                'dump'   => "$env exec pg_dumpall --clean --if-exists $who",
                'play'   => "$env exec psql -X -q -o /dev/null $who -d postgres",     // results away, errors stay
                // a fresh cluster over TCP: during its first start the image's init runs a server on the socket only
                'ready'  => "$env exec psql -X -q -tA" . (!empty($s['tcp']) ? ' -h 127.0.0.1' : '') . " $who -d postgres -c 'select 1'",
                'databases' => "$env exec psql -X -q -tA $who -d postgres -c 'SELECT datname FROM pg_database WHERE NOT datistemplate'",
                'kick'   => "$env exec psql -X -q -tA $who -d postgres -c \"SELECT count(pg_terminate_backend(pid)) FROM pg_stat_activity WHERE pid <> pg_backend_pid() AND backend_type = 'client backend'\"",
                // the name from the dump as PGDATABASE, never -d: psql reads a -d with "=" as a connection string
                'tables' => "PGDATABASE=\"\$1\" $env exec psql -X -q -tA $who -c \"SELECT count(*) FROM pg_catalog.pg_tables WHERE schemaname NOT IN ('pg_catalog', 'information_schema')\"",
                default  => throw new Problem('command_failed', ['detail' => $what]),
            };
        case 'mariadb':
            // root without a password (the drill's throwaway of linuxserver's image: its root@localhost has none) gets no -p:
            // an empty -p"" makes the client ask for one — without a terminal it crashes
            $pw = $p ?: 'MARIADB_ROOT_PASSWORD';
            $who = ($s['login'] ?? '') === 'user' ? "-u\"\$$u\" -p\"\$$p\"" : '-uroot ${' . $pw . ':+"-p$' . $pw . '"}';
            $cli = 'B=mariadb; command -v mariadb >/dev/null 2>&1 || B=mysql; ';
            return match ($what) {
                'dump'   => 'B=mariadb-dump; command -v mariadb-dump >/dev/null 2>&1 || B=mysqldump; exec "$B" ' . $who
                            . ' --single-transaction --quick --hex-blob ' . (($s['login'] ?? '') === 'user' ? '--triggers' : '--routines --triggers --events')
                            . ' --default-character-set=utf8mb4 --add-drop-database --databases "$1"',
                'play'   => $cli . 'exec "$B" ' . $who,
                // a fresh server over TCP: during its first start the image's init runs one with skip-networking
                'ready'  => $cli . 'exec "$B" ' . (!empty($s['tcp']) ? '-h127.0.0.1 --protocol=TCP ' : '') . $who . " -N -B -e 'SELECT 1'",
                'databases' => $cli . 'exec "$B" ' . $who . " -N -B -e 'SHOW DATABASES'",
                'ask'    => $cli . 'exec "$B" ' . $who . ' -N -B -e "$1"',
                'open'   => $cli . 'exec "$B" ' . $who . " -N -B -e 'SELECT 1' \"\$1\"",
                'tables' => $cli . 'exec "$B" ' . $who . " -N -B -e \"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '\$1' AND table_type = 'BASE TABLE'\"",
                default  => throw new Problem('command_failed', ['detail' => $what]),
            };
        case 'mongodb':
            $who = ($s['login'] ?? '') === 'none' ? '' : " --username \"\$$u\" --password \"\$$p\" --authenticationDatabase admin";
            return match ($what) {
                'dump'  => "exec mongodump --quiet --archive --gzip$who",
                'play'  => "exec mongorestore --quiet --drop --archive --gzip$who",
                'ready' => 'exit 0',
                default => throw new Problem('command_failed', ['detail' => $what]),
            };
    }
    throw new Problem('command_failed', ['detail' => (string) $s['type']]);
}

/**
 * Waits for processes; heartbeat meanwhile, and whether they still move (rsLifeLook()); ends them when the job is asked to
 * stop. @return list<int> exit codes
 */
function rsWait(array &$j, array $procs, ?int $i = null, ?callable $progress = null): array
{
    $codes = array_fill(0, count($procs), -1);
    $open = array_keys($procs);
    $prog = null;
    while ($open) {
        $pids = [];
        foreach ($open as $k => $n) {
            $st = proc_get_status($procs[$n]);
            if (!$st['running']) {
                $codes[$n] = $st['exitcode'];
                $prog = $progress ? $progress() : null;        // what it said last, before proc_close() frees its pipes
                proc_close($procs[$n]);
                unset($open[$k]);
            } else {
                $pids[] = (int) $st['pid'];
            }
        }
        $prog = $open && $progress ? $progress() : $prog;
        if ($open) {
            rsLifeLook($pids, [$prog, count($open)]);
        }
        if ($open && rsBeat($j, $i, $prog)) {
            foreach ($open as $n) {
                proc_terminate($procs[$n]);
            }
        }
        if ($open) {
            usleep(200000);
        }
    }
    rsLifeEnd();
    return $codes;
}

/**
 * A command's output into a new file, through a filter (gzip) or straight. Its stderr goes to the log.
 * Never over an existing file.
 */
function rsPipe(array &$j, array $cmd, ?array $filter, string $outFile): bool
{
    $log = rsDir($j['id']) . '/log.txt';
    $old = umask(0077);
    $out = @fopen($outFile, 'x');
    umask($old);
    if (!$out) {
        return false;
    }
    $p1 = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => $filter ? ['pipe', 'w'] : $out, 2 => ['file', $log, 'a']], $pp1, '/', rsEnv());
    if (!is_resource($p1)) {
        fclose($out);
        return false;
    }
    $procs = [$p1];
    if ($filter) {
        $p2 = proc_open($filter, [0 => $pp1[1], 1 => $out, 2 => ['file', $log, 'a']], $pp2, '/', rsEnv());
        fclose($pp1[1]);
        if (!is_resource($p2)) {
            proc_terminate($p1);
            proc_close($p1);
            fclose($out);
            return false;
        }
        $procs[] = $p2;
    }
    fclose($out);
    $codes = rsWait($j, $procs);
    return !array_filter($codes, fn ($c) => $c !== 0) && empty($GLOBALS['rsStop']);
}

/**
 * A command that may read for a long while and says nothing: the job's heartbeat goes on meanwhile, with whether it still
 * works (rsBeat(), rsLifeLook(): a silent job is said to hang after OFFICE_JOB_STALE) and it ends when the job is asked to
 * stop or at $timeout (exit 124)
 */
function rsRunBeating(array &$j, array $cmd, int $timeout): int
{
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', rsEnv());
    if (!is_resource($p)) {
        return 127;
    }
    $until = hrtime(true) / 1e9 + $timeout;
    while (true) {
        $st = proc_get_status($p);
        if (!$st['running']) {
            proc_close($p);
            rsLifeEnd();
            return (int) $st['exitcode'];
        }
        rsLifeLook([(int) $st['pid']], null);
        if (hrtime(true) / 1e9 > $until || rsBeat($j)) {
            proc_terminate($p);
            usleep(100000);
            proc_terminate($p, 9);
            proc_close($p);
            rsLifeEnd();
            return 124;
        }
        usleep(200000);
    }
}

/** The end of a .gz (it reads through: gzip -t first, with the heartbeat) — for the closing line of a dump */
function rsGzTail(array &$j, string $file, int $bytes = 8192): ?string
{
    if (rsRunBeating($j, ['gzip', '-t', $file], 7200) !== 0) {
        return null;
    }
    $h = @gzopen($file, 'rb');
    if (!$h) {
        return null;
    }
    $tail = '';
    while (!gzeof($h)) {
        $chunk = gzread($h, 1 << 20);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $tail = substr($tail . $chunk, -$bytes);
    }
    gzclose($h);
    return $tail;
}

/**
 * What a MariaDB/MySQL server is asked before a database counts as missing: whether this account sees every database (the
 * global right SHOW DATABASES - without it the server hides the others, and a hidden one is not a missing one), all their
 * names, and a last line that says the answer is whole.
 */
const RS_DB_NAMES_SQL = "SELECT CONCAT('sees ', COUNT(*)) FROM information_schema.user_privileges WHERE privilege_type = 'SHOW DATABASES'"
    . " AND grantee = CONCAT('''', REPLACE(CURRENT_USER(), '@', '''@'''), '''');"
    . " SELECT CONCAT('db ', schema_name) FROM information_schema.schemata; SELECT 'end'";

/**
 * Is the database a dump goes into surely not there (a new server: the database's container made anew, 2.0.0)? Then nothing
 * can be saved first, and the dump creates it. True only when the running server answers and says so itself, both ways: its
 * whole list of databases, read by an account that sees them all, doesn't name it (in no spelling), and opening it is refused
 * with «unknown database» (1049) and nothing else. Everything else - no answer, a wrong password, an account that sees only
 * its own, an answer cut short - is not known, and not known is never missing: the safety dump is tried as always, and
 * where it fails nothing is changed.
 */
function rsDbMissing(array $s): bool
{
    $db = (string) ($s['db'] ?? '');
    if (($s['type'] ?? '') !== 'mariadb' || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $db)) {
        return false;           // Postgres: its safety dump is the whole cluster's, whatever is in it - always made
    }
    $ask = fn (string $what, string $arg): array => run([rsDocker(), 'exec', $s['container'], 'sh', '-c', rsDbScript($what, $s), 'sh', $arg], 30);
    [$exit, $out] = $ask('ask', RS_DB_NAMES_SQL);
    $lines = explode("\n", rtrim($out, "\n"));
    if ($exit !== 0 || array_shift($lines) !== 'sees 1' || array_pop($lines) !== 'end') {
        return false;
    }
    $names = [];
    foreach ($lines as $l) {
        if (!str_starts_with($l, 'db ')) {
            return false;
        }
        $names[] = strtolower((string) preg_replace('/^#mysql50#/', '', substr($l, 3)));
    }
    if (!in_array('mysql', $names, true) || !in_array('information_schema', $names, true) || in_array(strtolower($db), $names, true)) {
        return false;           // every server has those two: a list without them is not the whole list
    }
    [$exit, $out, $err] = $ask('open', $db);
    return $exit !== 0 && trim($out) === '' && preg_match_all('/^ERROR (\d+)/m', $err, $m) === 1 && $m[1][0] === '1049';
}

/** The docker command (tests: a stand-in) */
function rsDocker(): string
{
    return (string) ($GLOBALS['rs']['docker'] ?? 'docker');
}

/**
 * The safety dump: what the database holds now, made like the engine makes its dumps, checked like them. A database that
 * surely isn't there yet (rsDbMissing()) has nothing to save: the step is skipped and says so, the journal notes it
 * (`absent`), and rsDoPlay() asks once more right before it plays.
 */
function rsDoDump(array &$j, array $s): array
{
    $file = $s['file'];
    unset($j['absent'][$s['container']]);
    if (rsDbMissing($s)) {
        $j['absent'][$s['container']] = array_intersect_key($s, array_flip(['do', 'file', 'type', 'container', 'db', 'login', 'user_var', 'password_var']));
        return ['state' => 'skipped', 'note' => 'db_missing', 'params' => ['container' => $s['container'], 'db' => (string) $s['db']]];
    }
    if (file_exists($file) || is_link($file)) {
        return rsFail('exists', ['path' => $file]);
    }
    if (!rsMkdirs(dirname($file))) {
        return rsFail('mkdir_failed', ['path' => dirname($file)]);
    }
    $cmd = [rsDocker(), 'exec', $s['container'], 'sh', '-c', rsDbScript('dump', $s), 'sh'];
    if ($s['type'] === 'mariadb') {
        $cmd[] = (string) $s['db'];
    }
    $ok = rsPipe($j, $cmd, $s['type'] === 'mongodb' ? null : ['gzip', '-6'], $file);
    $size = (int) @filesize($file);
    if ($ok && $s['type'] !== 'mongodb') {
        $tail = rsGzTail($j, $file);
        $ok = $tail !== null && str_contains($tail, $s['type'] === 'postgres' ? 'PostgreSQL database cluster dump complete' : 'Dump completed');
    }
    if (!$ok || $size === 0) {
        if (is_file($file)) {
            @rename($file, "$file.incomplete");          // kept, but never taken for a good one
        }
        return rsFail('dump_failed', ['container' => $s['container']]);
    }
    $j['safety'][$s['container']] = $file;
    $j['aside'][] = ['from' => 'db:' . $s['container'], 'to' => $file, 'what' => 'safety_dump'];
    return ['state' => 'ok', 'bytes' => $size];
}

/** Until the database answers (after its first start an image may take a while to set itself up) */
function rsDoReady(array &$j, array $s): array
{
    $script = rsDbScript('ready', $s);
    $t0 = hrtime(true) / 1e9;
    $until = $t0 + max(10, (int) ($s['timeout'] ?? 180));
    do {
        [$exit, $out] = run(['docker', 'exec', $s['container'], 'sh', '-c', $script], 30);
        if ($exit === 0 && ($s['type'] === 'mongodb' || trim($out) === '1')) {
            return ['state' => 'ok', 'seconds' => (int) (hrtime(true) / 1e9 - $t0)];
        }
        if (rsBeat($j)) {
            break;
        }
        sleep(2);
    } while (hrtime(true) / 1e9 < $until);
    return rsFail('not_ready', ['container' => $s['container'], 'seconds' => (int) (hrtime(true) / 1e9 - $t0)]);
}

/**
 * What a dump holds per database: the CREATE TABLE lines per database — Postgres by its \connect lines
 * (pg_dumpall: "\connect -reuse-previous=on "dbname='x'"", older ones "\connect x"), MariaDB one database.
 * Fed with complete lines.
 */
function rsDumpCount(string $lines, ?string &$db, array &$count): void
{
    if (!preg_match_all('/^(\\\\connect\s+.*|CREATE TABLE .*)$/m', $lines, $m)) {
        return;
    }
    foreach ($m[1] as $line) {
        if ($line[0] === '\\') {
            $arg = trim((string) preg_replace('/^\\\\connect\s+(?:-reuse-previous=on\s+)?/', '', $line));
            if (preg_match('/^"dbname=\'((?:[^\']|\'\')*)\'"$/D', $arg, $x)) {
                $db = str_replace("''", "'", $x[1]);
            } elseif (preg_match('/^"((?:[^"]|"")*)"$/D', $arg, $x)) {
                $db = str_replace('""', '"', $x[1]);
            } else {
                $db = $arg;
            }
            continue;
        }
        $key = $db ?? '';
        $count[$key] = ($count[$key] ?? 0) + 1;
    }
}

/**
 * Plays a dump into its container: streamed from the .gz into docker exec -i (for Immich through its
 * documented replacement of the search_path line, done here line by line instead of sed). Postgres in
 * place first ends the other connections (the dump drops and recreates each database). Counts the
 * tables per database on the way for the check. In place, with a safety dump made, it records how
 * «Put back» plays that one back — also when it fails (the database may be half restored).
 */
function rsDoPlay(array &$j, int $i): array
{
    $s = $j['steps'][$i];
    $c = $s['container'];
    $file = $s['file'];
    if (!is_file($file)) {
        return rsFail('gone', ['path' => $file]);
    }
    // no safety dump because the database wasn't there: the app's other containers stand still by now - asked once more. Made by
    // somebody meanwhile, it is saved now like any other; not known any more: nothing is played
    if (is_array($j['absent'][$c] ?? null)) {
        $saved = rsDoDump($j, $j['absent'][$c]);
        if ($saved['state'] === 'failed') {
            return $saved;
        }
    }
    $undo = [];
    $safety = $j['safety'][$c] ?? null;
    if (($s['method'] ?? '') !== 'fresh' && is_string($safety) && is_file($safety) && ($s['putback_file'] ?? '') !== '') {
        $login = array_intersect_key($s, array_flip(['type', 'container', 'db', 'login', 'user_var', 'password_var']));
        $undo = [
            ['do' => 'dump', 'file' => $s['putback_file']] + $login,
            ['do' => 'play', 'file' => $safety, 'immich' => false, 'method' => 'inplace', 'safety' => '', 'putback_file' => ''] + $login,
            ['do' => 'verify', 'file' => $safety] + $login,
        ];
    }
    if ($s['type'] === 'postgres' && ($s['method'] ?? '') !== 'fresh') {
        rsRun($j, ['docker', 'exec', $c, 'sh', '-c', rsDbScript('kick', $s)], 60);
    }
    $log = rsDir($j['id']) . '/log.txt';
    clearstatcache(true, $log);
    $before = (int) @filesize($log);
    $gz = $s['type'] !== 'mongodb';
    $in = $gz ? @gzopen($file, 'rb') : @fopen($file, 'rb');
    if (!$in) {
        return rsFail('gone', ['path' => $file]) + ['undo' => $undo];
    }
    $total = $gz ? rsGzSize($file) : (int) filesize($file);
    // what the client says goes into the log through the cutter (rsLogCutter(): MariaDB 11.8 echoes a failed statement whole)
    $cutter = rsLogCutter($log);
    $p = $cutter ? proc_open([rsDocker(), 'exec', '-i', $c, 'sh', '-c', rsDbScript('play', $s), 'sh'],
        [0 => ['pipe', 'r'], 1 => $cutter[1], 2 => $cutter[1]], $pipes, '/', rsEnv()) : false;
    if ($cutter) {
        fclose($cutter[1]);                 // the client's now: the cutter ends when it does
    }
    if (!is_resource($p)) {
        $gz ? gzclose($in) : fclose($in);
        if ($cutter) {
            rsWait($j, [$cutter[0]]);
        }
        return rsFail('play_failed', ['container' => $c]) + ['undo' => $undo];
    }
    $from = "SELECT pg_catalog.set_config('search_path', '', false);";
    $to = "SELECT pg_catalog.set_config('search_path', 'public, pg_catalog', true);";
    $done = 0;
    $carry = '';
    $db = null;
    $count = [];
    $broken = false;
    while (true) {
        $data = $gz ? gzread($in, 1 << 20) : fread($in, 1 << 20);
        $end = $data === false || $data === '';
        if (!$end) {
            $done += strlen($data);
        }
        if ($gz) {
            // whole lines only (the replacement and the count work on lines); the rest waits for the next block
            $data = $carry . ($end ? '' : $data);
            $nl = $end ? strlen($data) - 1 : strrpos($data, "\n");
            if ($nl === false) {
                $carry = $data;
                continue;
            }
            $block = substr($data, 0, $nl + 1);
            $carry = substr($data, $nl + 1);
            if (!empty($s['immich'])) {
                $block = str_replace($from, $to, $block);
            }
            rsDumpCount($block, $db, $count);
        } else {
            $block = $end ? '' : $data;
        }
        while ($block !== '') {
            $n = @fwrite($pipes[0], $block);
            if ($n === false || $n === 0) {
                $broken = true;
                break 2;
            }
            $block = (string) substr($block, $n);
        }
        if ($end) {
            break;
        }
        if (rsBeat($j, $i, ['done' => $done, 'total' => $total])) {
            $broken = true;
            break;
        }
    }
    @fclose($pipes[0]);
    $gz ? gzclose($in) : fclose($in);
    $exit = rsWait($j, [$p, $cutter[0]])[0];
    $j['steps'][$i]['progress'] = ['done' => $done, 'total' => $total];
    if ($gz) {
        $j['expect'][$file] = $count;
    }
    // what the client said: errors that only say something already exists are expected (pg_dumpall into a cluster)
    $said = (string) @file_get_contents($log, false, null, $before);
    $errors = array_values(array_filter(explode("\n", $said), fn ($l) => str_contains($l, 'ERROR') || str_contains($l, 'error')));
    $real = array_values(array_filter($errors, fn ($l) => !preg_match('/already exists|current user cannot be dropped|cannot drop the currently open database/', $l)));
    $detail = implode("\n", array_slice($real, 0, 6));
    if ($broken || $exit !== 0) {
        return rsFail('play_failed', ['container' => $c, 'exit' => $exit], $detail) + ['undo' => $undo, 'errors' => count($real)];
    }
    if ($real) {
        return ['state' => 'warning', 'note' => 'play_errors', 'params' => ['n' => count($real)], 'detail' => $detail, 'undo' => $undo, 'errors' => count($real)];
    }
    return ['state' => 'ok', 'undo' => $undo, 'errors' => 0, 'expected' => count($errors)];
}

/** Counts a dump's tables per database (when the play didn't already) */
function rsDumpTables(string $file): ?array
{
    $h = @gzopen($file, 'rb');
    if (!$h) {
        return null;
    }
    $carry = '';
    $db = null;
    $count = [];
    while (!gzeof($h)) {
        $data = gzread($h, 1 << 20);
        if ($data === false || $data === '') {
            break;
        }
        $data = $carry . $data;
        $nl = strrpos($data, "\n");
        if ($nl === false) {
            $carry = $data;
            continue;
        }
        rsDumpCount(substr($data, 0, $nl + 1), $db, $count);
        $carry = substr($data, $nl + 1);
    }
    rsDumpCount($carry, $db, $count);
    gzclose($h);
    return $count;
}

/**
 * Checks the database against its dump: per database as many tables as the dump creates. None where
 * the dump had some: failed; another number: a warning (unlogged or foreign tables count differently).
 */
function rsDoVerify(array &$j, array $s): array
{
    if ($s['type'] === 'mongodb') {
        return ['state' => 'ok', 'note' => 'verify_none'];
    }
    $expect = $j['expect'][$s['file']] ?? rsDumpTables($s['file']);
    if ($expect === null) {
        return ['state' => 'warning', 'note' => 'verify_unread'];
    }
    if ($s['type'] === 'mariadb') {
        $expect = [(string) $s['db'] => array_sum($expect)];
    }
    $expect = array_filter($expect, fn ($n, $db) => $n > 0 && $db !== '' && !in_array($db, ['template0', 'template1'], true), ARRAY_FILTER_USE_BOTH);
    $seen = $empty = $differ = [];
    foreach ($expect as $db => $n) {
        if (preg_match('#[=\x00-\x1f]|://#', (string) $db)) {
            $differ[] = "$db: ?/$n";            // no plain name: not asked for
            continue;
        }
        [$exit, $out] = rsRun($j, [rsDocker(), 'exec', $s['container'], 'sh', '-c', rsDbScript('tables', $s), 'sh', (string) $db], 120);
        $have = $exit === 0 && ctype_digit(trim($out)) ? (int) trim($out) : null;
        $seen[] = "$db: " . ($have ?? '?') . "/$n";
        if (!$have) {
            $empty[] = "$db: " . ($have ?? '?') . "/$n";
        } elseif ($have !== $n) {
            $differ[] = "$db: $have/$n";
        }
    }
    $params = ['tables' => implode(', ', $seen)];
    if ($empty) {
        return rsFail('verify_empty', ['tables' => implode(', ', $empty)]);
    }
    return $differ ? ['state' => 'warning', 'note' => 'verify_differs', 'params' => ['tables' => implode(', ', $differ)]]
        : ['state' => 'ok', 'note' => 'verify_ok', 'params' => $params];
}

// --------------------------------------------------------------------- files, folders, datasets

/** A dataset's local settings worth keeping on a new one beside it (recordsize, compression …) */
function rsZfsCreate(array $j, string $ds, ?string $like): bool
{
    $opts = [];
    if ($like !== null && $like !== '') {
        [$exit, $out] = run(['zfs', 'get', '-H', '-s', 'local', '-o', 'property,value',
            'recordsize,compression,atime,xattr,logbias,sync,primarycache,secondarycache,acltype,aclinherit,dnodesize,special_small_blocks', $like], 20);
        foreach ($exit === 0 ? rows($out) : [] as $f) {
            if (count($f) === 2 && preg_match('/^[a-z_]+$/D', $f[0]) && preg_match('/^[A-Za-z0-9._-]+$/D', $f[1])) {
                array_push($opts, '-o', "$f[0]=$f[1]");
            }
        }
    }
    return rsRun($j, array_merge(['zfs', 'create'], $opts, [$ds]), 60)[0] === 0;
}

/**
 * Puts something aside: renamed on the same file system (a dataset with zfs rename, its snapshots go
 * along) — never copied and deleted. Records how «Put back» brings it back: whatever is at its place
 * then goes aside itself (<x>.putback-<time>), and this goes back.
 */
function rsDoAside(array &$j, array $s): array
{
    $from = $s['path'];
    $to = $s['to'];
    if (($link = rsStepLink($s, [$from, $to])) !== null) {
        return rsFail('path_link', ['path' => $from, 'link' => $link]);        // never through a link (review 1.72.0, H2)
    }
    $ds = $s['dataset'] ?? null;
    $tds = $s['to_dataset'] ?? null;
    $isDs = $ds !== null && $tds !== null && rsDatasetExists($ds);
    clearstatcache();
    if (!$isDs && !file_exists($from) && !is_link($from)) {
        return !empty($s['optional']) ? ['state' => 'skipped', 'note' => 'nothing_there'] : rsFail('gone', ['path' => $from]);
    }
    if (!rsFreePlace($to, $isDs) || ($isDs && rsDatasetExists($tds))) {
        return rsFail('exists', ['path' => $to]);
    }
    if ($isDs) {
        [$exit, , $err, $held] = rsZfsRename($j, 'zfs', $ds, $tds, 300);
        if ($held) {
            return $held;
        }
        if ($exit !== 0) {
            return rsFail('rename_failed', ['path' => $from], trim($err));
        }
    } else {
        if (!(isset($s['within']) ? rsMkdirsLike(dirname($to), '', 0) : rsMkdirs(dirname($to)))) {        // like the share's own (M5)
            return rsFail('mkdir_failed', ['path' => dirname($to)]);
        }
        if (!@rename($from, $to)) {
            return rsFail('rename_failed', ['path' => $from], (string) (error_get_last()['message'] ?? ''));
        }
    }
    $j['aside'][] = ['from' => $from, 'to' => $to, 'dataset' => $isDs ? $ds : null, 'to_dataset' => $isDs ? $tds : null];
    $back = ($s['putback_to'] ?? '') !== '' ? $s['putback_to'] : rsBeside($from, 'putback-{T}');
    return ['state' => 'ok', 'undo' => rsWithinUndo([
        ['do' => 'aside', 'path' => $from, 'to' => $back, 'dataset' => $isDs ? $ds : null, 'to_dataset' => $isDs ? "$ds.putback-{T}" : null, 'optional' => true],
        ['do' => 'move', 'from' => $to, 'to' => $from, 'dataset' => $isDs ? $tds : null, 'to_dataset' => $isDs ? $ds : null],
    ], $s)];
}

/** Moves something into a place that is free (a restored copy into the live folder's place, an aside back) */
function rsDoMove(array &$j, array $s): array
{
    $from = $s['from'];
    $to = $s['to'];
    if (($link = rsStepLink($s, [$from, $to])) !== null) {
        return rsFail('path_link', ['path' => $to, 'link' => $link]);          // never through a link (review 1.72.0, H2)
    }
    $fds = $s['dataset'] ?? null;
    $tds = $s['to_dataset'] ?? null;
    $isDs = $fds !== null && $tds !== null && rsDatasetExists($fds);
    clearstatcache();
    if (!$isDs && !file_exists($from) && !is_link($from)) {          // a link picked from a moment moves as the link
        return rsFail('gone', ['path' => $from]);
    }
    if (!rsFreePlace($to, $isDs) || ($isDs && rsDatasetExists($tds))) {
        return rsFail('exists', ['path' => $to]);
    }
    if ($isDs) {
        [$exit, , $err, $held] = rsZfsRename($j, 'zfs', $fds, $tds, 300);
        if ($held) {
            return $held;
        }
        if ($exit !== 0) {
            return rsFail('rename_failed', ['path' => $from], trim($err));
        }
    } elseif (!@rename($from, $to)) {
        return rsFail('rename_failed', ['path' => $from], (string) (error_get_last()['message'] ?? ''));
    }
    // something new where nothing was put aside in this restore: «Put back» puts it aside
    $undo = rsAsideOf($j, $to) ? [] : [['do' => 'aside', 'path' => $to, 'to' => rsBeside($to, 'putback-{T}'), 'dataset' => $isDs ? $tds : null,
                                         'to_dataset' => $isDs ? "$tds.putback-{T}" : null, 'optional' => true]];
    return ['state' => 'ok', 'undo' => rsWithinUndo($undo, $s)];
}

/** An empty folder (or dataset) where one was put aside, with its owner and mode (a database starts afresh in it) */
function rsDoFresh(array &$j, array $s): array
{
    $path = $s['path'];
    $ds = $s['dataset'] ?? null;
    if (!rsFreePlace($path, $ds !== null)) {
        return rsFail('exists', ['path' => $path]);
    }
    $like = rsAsideOf($j, $path);
    if ($ds !== null) {
        if (rsDatasetExists($ds) || !rsZfsCreate($j, $ds, $like['to_dataset'] ?? null) || !is_dir($path)) {
            return rsFail('mkdir_failed', ['path' => $path]);
        }
    } elseif (!is_dir($path) && !@mkdir($path, 0700)) {
        return rsFail('mkdir_failed', ['path' => $path]);
    }
    $st = @stat((string) ($s['like'] ?? ''));
    if ($st) {
        @chown($path, $st['uid']);
        @chgrp($path, $st['gid']);
        @chmod($path, $st['mode'] & 07777);
    }
    $undo = $like ? [] : [['do' => 'aside', 'path' => $path, 'to' => rsBeside($path, 'putback-{T}'), 'dataset' => $ds, 'to_dataset' => $ds ? "$ds.putback-{T}" : null, 'optional' => true]];
    return ['state' => 'ok', 'undo' => $undo];
}

/**
 * rsync's options that carry ACLs into $dir: -A only where a file there takes one — vfat, a dataset with acltype=off or a
 * network mount don't, and rsync would end with 23 for a copy that works without. XFS shows its ACLs as extended
 * attributes of its own too (trusted.SGI_ACL_*): left to -X they are lost on the way to ZFS and taken away again from an
 * XFS target, so a filter leaves them to -A — and one for system.* with it, which rsync leaves out by itself only while
 * it has no filter for attributes. No setfacl, no probe possible: none (the copy as without ACLs).
 *
 * @return list<string>
 */
function rsAclArgs(string $dir): array
{
    $probe = rtrim($dir, '/') . '/.uso-acl-' . bin2hex(random_bytes(6));
    $h = @fopen($probe, 'x');
    if ($h === false) {
        return [];
    }
    fclose($h);
    [$exit] = run(['setfacl', '-m', 'u:99:r', $probe], 60);
    @unlink($probe);
    return $exit === 0 ? ['-A', '--filter=-x system.*', '--filter=-x trusted.SGI_ACL_*'] : [];
}

/**
 * Whether rsync said in $log, from byte $from on, that an ACL could not be read or set: its own function at the start of the
 * line («rsync: [receiver] set_acl: acl_set_file_at(…)», older ones «set_acl: sys_acl_set_file(…)»), never a file's name
 */
function rsAclRefused(string $log, int $from): bool
{
    $h = @fopen($log, 'r');
    if ($h === false) {
        return false;
    }
    fseek($h, $from);
    do {
        $line = fgets($h, 65536);
        $found = $line !== false && preg_match('/^rsync: (?:\[[^\]]*\] )?[a-z_]*acl[a-z_]*: /', $line) === 1;
    } while ($line !== false && !$found);
    fclose($h);
    return $found;
}

/**
 * rsync of a copy step, its progress in the journal: [exit, the log's size before its last words, the ACL options it ended
 * with]. $tick: asked with the progress a few times a second (a fill's checkpoints)
 *
 * @return array{0: int, 1: int, 2: list<string>}
 */
function rsRsync(array &$j, int $i, array $acl, array $opts, array $args, ?int $total, ?callable $tick = null): array
{
    $log = rsDir($j['id']) . '/log.txt';
    do {
        clearstatcache(true, $log);
        $said = (int) @filesize($log);
        $p = proc_open(array_merge(['rsync', '-aHX', '--sparse', '--numeric-ids', '--info=progress2', '--no-inc-recursive'], $acl, $opts, $args),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes, '/', rsEnv());
        if (!is_resource($p)) {
            return [-1, $said, $acl];
        }
        stream_set_blocking($pipes[1], false);
        $prog = ['done' => 0, 'total' => $total, 'percent' => null];
        $buf = '';
        $read = function () use ($pipes, &$buf, &$prog, $tick): array {
            $chunk = is_resource($pipes[1]) ? (string) @fread($pipes[1], 65536) : '';
            if ($chunk !== '') {
                $buf = substr($buf . $chunk, -4096);
                $parts = preg_split('/[\r\n]+/', trim($buf)) ?: [];
                if (preg_match('/^\s*([\d,.]+)\s+(\d+)%/', (string) end($parts), $m)) {
                    $prog['done'] = (int) str_replace([',', '.'], '', $m[1]);
                    $prog['percent'] = (int) $m[2];
                }
            }
            return $tick !== null ? $tick($prog) : $prog;
        };
        $exit = rsWait($j, [$p], $i, $read)[0];
        // some part of the place took no ACLs after all (a share over several disks): once more without -A — the files are
        // there, only what else failed counts; the filters stay, so the ACLs already set do too. Any other 23: as it is
        $again = $exit === 23 && ($acl[0] ?? '') === '-A' && rsAclRefused($log, $said);
        if ($again) {
            rsLog($j['id'], '  rsync exit 23 with ACLs - once more without them');
            array_shift($acl);
        }
    } while ($again);
    $j['steps'][$i]['progress'] = $prog;
    return [$exit, $said, $acl];
}

/**
 * Copies a folder (a snapshot's state, a package's TPM state) to a new place with rsync — owners, modes,
 * times, hard links, extended attributes and (where the place takes them, rsAclArgs()) ACLs kept; its progress
 * in the journal. Several sources (the parts of a share on its pools and disks) are put together into one:
 * rsync merges the folders, and for a name in two of them the first source's wins (the primary storage's, as
 * shfs shows it). A single file (an entry at the top of a share) is copied from its first source. As a dataset
 * of its own when the folder it stands in for is one (with that one's local settings).
 */
function rsDoCopy(array &$j, int $i): array
{
    $s = $j['steps'][$i];
    $file = !empty($s['file']);
    $sources = array_values(array_map(fn ($x) => rtrim((string) $x, '/'), (array) ($s['sources'] ?? [$s['from']])));
    $to = $s['to'];
    $ds = $file ? null : ($s['dataset'] ?? null);
    clearstatcache();
    foreach ($sources as $from) {
        if ($from === '' || ($file ? !file_exists($from) && !is_link($from) : !is_dir($from))) {
            return rsFail('gone', ['path' => $from]);
        }
    }
    if (!$sources) {
        return rsFail('gone', ['path' => (string) ($s['from'] ?? '')]);
    }
    // what the plan saw something in (`holds`) has nothing in it now: stopped here, before anything is replaced — never «done»
    // for a restore that brought nothing (F18)
    $nothing = !$file && !array_filter($sources, fn ($from) => !rsEmptyPlace($from));
    if ($nothing && ($s['holds'] ?? null) === true) {
        return rsFail('copy_nothing', ['path' => (string) ($s['from'] ?? $sources[0])]);
    }
    // never from below a link inside the moment (`tops`: per source the moment's top — a snapshot's folder, Kopia's, a
    // pull's mount, a kept moment's; review 1.81.0, S1), looked at again right before the copy
    foreach ($sources as $k => $from) {
        $top = $s['tops'][$k] ?? null;
        if (is_string($top) && $top !== '' && $from !== rtrim($top, '/') && rsLinkBelow($top, dirname($from))) {
            return rsFail('path_link', ['path' => $to, 'link' => $from]);
        }
    }
    // into a share (`within`, review 1.72.0, H2): never through a link on the way, never from a folder that became a link
    // since the plan (a pick's source may be one: copied as the link)
    if (isset($s['within'])) {
        $link = rsStepLink($s, [$to]);
        foreach ($link === null ? $sources : [] as $from) {
            $link ??= is_link(dirname($from)) || (!$file && is_link($from)) ? $from : null;
        }
        if ($link !== null) {
            return rsFail('path_link', ['path' => $to, 'link' => $link]);
        }
    }
    if (!rsFreePlace($to, $ds !== null || !empty($s['into_empty']))) {
        return rsFail('exists', ['path' => $to]);
    }
    // the folders above it that aren't there (a pick deep in a moment, the restore folder): made like the moment's (`like`)
    // into a share without a moment to copy them from (a Kopia path, review 1.72.0, M5): like the nearest folder that is there
    $parents = fn (): bool => is_string($s['like'] ?? null) ? rsMkdirsLike(dirname($to), $s['like'], (int) ($s['like_depth'] ?? 0))
        : (isset($s['within']) ? rsMkdirsLike(dirname($to), '', 0) : rsMkdirs(dirname($to)));
    if ($file) {
        if (!$parents()) {
            return rsFail('mkdir_failed', ['path' => dirname($to)]);
        }
    } elseif (!empty($s['into_empty']) && is_dir($to)) {
        // an empty folder that is there (a share the user made, a VM's empty folder): filled, not made
    } elseif ($ds !== null) {
        $like = preg_replace('/\.restored-\d{8}-\d{6}$/D', '', $ds);
        if (rsDatasetExists($ds) || !rsZfsCreate($j, $ds, rsDatasetExists($like) ? $like : null) || !is_dir($to)) {
            return rsFail('mkdir_failed', ['path' => $to]);
        }
    } elseif (!$parents() || !@mkdir($to, 0700)) {
        return rsFail('mkdir_failed', ['path' => $to]);
    }
    // a copy he makes (not one that fills or replaces something in place): noted before it starts — cut by an array stop
    // or a power cut, the half copy would look like a finished restore; «Put back» then offers to remove it (rsUndoSteps())
    if (empty($s['replaces']) && empty($s['into_empty'])) {
        $j['steps'][$i]['unfinished'] = ['path' => $to, 'dataset' => $ds];
        rsJournalWrite($j);
    }
    // rsync 3.5.1 (Unraid 7.3.3) refuses a path through a symlink another user owns («refusing to follow a symlink owned by
    // an untrusted user», exit 3, 2026-10-11 on a large server): /mnt/user/<share> of an exclusive share is Unraid's link
    // to its pool, owned by nobody — so rsync gets the pool path (officeUnraidPath(), the same place), the journal keeps
    // the share's
    $rsTo = officeUnraidPath($to);
    $rsFrom = array_map('officeUnraidPath', $sources);
    $args = $file ? [$rsFrom[0], $rsTo] : array_merge(array_map(fn ($x) => "$x/", $rsFrom), ["$rsTo/"]);
    // --sparse: a VM disk's holes stay holes (without it a 108 GB vdisk holding 16 GB is written out in full on XFS or
    // btrfs); a local copy is a whole-file copy, so it always works — never together with --inplace
    // 1.60.1: a partner's share copy with only some of its apps chosen - the folders of the others left out (`skip`)
    $skip = array_map(fn ($x) => '--exclude=/' . $x . '/', array_values(array_filter((array) ($s['skip'] ?? []), fn ($x) => is_string($x) && preg_match(RSP_FOLDER_RE, $x))));
    // a partner's content (a kept moment's pick, `foreign`; anything from a pull's mount): its nosuid,nodev mount keeps
    // device nodes and set-uid files harmless — rsync as root would make them again in the share (review 1.81.0, N1):
    // no devices or specials, the s bits dropped
    $foreign = !empty($s['foreign']) || array_filter($sources, fn ($x) => rsForeignPath((string) $x));
    $acl = rsAclArgs($file ? dirname($rsTo) : $rsTo);
    $total = (int) ($j['sizes']['need'] ?? 0) ?: null;
    $opts = array_merge($foreign ? rsfForeignOpts($sources) : [], $skip);          // from a USB disk of plain files: a folder's set-gid bit stays
    $foreign && rsfForeignSay($j, $sources);
    [$exit, $said, $acl] = rsRsync($j, $i, $acl, $opts, $args, $total);
    $undo = rsWithinUndo(!empty($s['replaces']) && !rsAsideOf($j, $to)
        ? [['do' => 'aside', 'path' => $to, 'to' => ($s['putback_to'] ?? '') !== '' ? $s['putback_to'] : rsBeside($to, 'putback-{T}'), 'optional' => true]] : [], $s);
    // 23 from a backup target (`target`: a disk with a bad sector): ended, with the files it names missing — when that is
    // surely all (rsMissed()). From anything else 23 is a failed copy, as ever
    $missed = $exit === 23 && !empty($s['target']) && !$file ? rsMissed($j, $i, array_merge($acl, $opts), $rsFrom, $rsTo, $said) : null;
    if ($exit !== 0 && $exit !== 24 && $missed === null) {
        return rsFail('copy_failed', ['path' => $to, 'exit' => $exit], 'rsync exit ' . $exit) + ['undo' => $undo];
    }
    unset($j['steps'][$i]['unfinished']);
    if ($missed !== null) {
        return rsMissedResult($j, $i, $missed) + ['undo' => $undo];
    }
    $gaps = $file ? [] : rsSubvolGaps($sources);
    if ($gaps === null) {
        return ['state' => 'warning', 'note' => 'copy_gaps_unknown', 'undo' => $undo];
    }
    if ($gaps) {
        return ['state' => 'warning', 'note' => 'copy_gaps', 'params' => ['names' => implode(', ', array_slice($gaps, 0, 5)) . (count($gaps) > 5 ? ' + ' . (count($gaps) - 5) : '')], 'undo' => $undo];
    }
    if ($nothing && array_key_exists('holds', $s)) {
        return ['state' => 'warning', 'note' => 'copy_empty', 'params' => ['path' => $to], 'undo' => $undo];       // as the plan said it
    }
    if (!empty($s['ds_gaps'])) {
        return ['state' => 'warning', 'note' => 'copy_ds_gaps', 'params' => ['names' => rsNamesSome(array_map('strval', (array) $s['ds_gaps']))], 'undo' => $undo];
    }
    return $exit === 24 ? ['state' => 'warning', 'note' => 'copy_vanished', 'undo' => $undo] : ['state' => 'ok', 'undo' => $undo];
}

/** The folders inside what was copied from btrfs that are only a subvolume's empty place there (rsSubvolGap()); null: not all looked at */
function rsSubvolGaps(array $sources): ?array
{
    $out = [];
    foreach (array_filter($sources, 'rsOnBtrfs') as $s) {
        [$exit, $found] = run(['find', $s, '-xdev', '-mindepth', '1', '-type', 'd', '-inum', '2', '-empty', '-printf', '%P\\n'], 600);
        if ($exit !== 0) {
            return null;
        }
        array_push($out, ...array_filter(explode("\n", (string) $found), fn ($l) => $l !== ''));
    }
    $out = array_values(array_unique($out));
    sort($out, SORT_STRING);
    return $out;
}

/**
 * A file from a package into its place (which is free: what was there went aside first) — through a new
 * file beside it and a rename, never through a link. Owner and mode like what was there before, the
 * owner of its folder where asked (a media server's database), else root.
 */
function rsDoPut(array &$j, array $s): array
{
    $from = $s['from'];
    $to = $s['to'];
    clearstatcache();
    if (!is_file($from) || is_link($from)) {
        return rsFail('gone', ['path' => $from]);
    }
    if (file_exists($to) || is_link($to)) {
        return rsFail('exists', ['path' => $to]);
    }
    if (!rsMkdirs(dirname($to))) {
        return rsFail('mkdir_failed', ['path' => dirname($to)]);
    }
    $tmp = dirname($to) . '/.' . basename($to) . '.uso-' . bin2hex(random_bytes(4));
    $old = umask(0077);
    $ok = @copy($from, $tmp);
    umask($old);
    if (!$ok) {
        @unlink($tmp);
        return rsFail('copy_failed', ['path' => $to]);
    }
    $aside = rsAsideOf($j, $to);
    $was = $aside ? @stat($aside['to']) : false;
    $own = ($s['owner_like'] ?? '') !== '' ? @stat($s['owner_like']) : $was;
    @chown($tmp, $own ? $own['uid'] : 0);
    @chgrp($tmp, $own ? $own['gid'] : 0);
    @chmod($tmp, $was ? ($was['mode'] & 0777) : (int) ($s['mode'] ?? 0600));
    @touch($tmp, (int) @filemtime($from));
    if (!@rename($tmp, $to)) {
        @unlink($tmp);
        return rsFail('rename_failed', ['path' => $to]);
    }
    $undo = $aside ? [] : [['do' => 'aside', 'path' => $to, 'to' => ($s['putback_to'] ?? '') !== '' ? $s['putback_to'] : rsBeside($to, 'putback-{T}'), 'optional' => true]];
    return ['state' => 'ok', 'undo' => $undo];
}

// --------------------------------------------------------------------- VMs

/**
 * Right before a folder holding VM disks is replaced (or put back): no VM using it may run — he never stops a VM
 * himself, so a VM started during the copy stops the restore here, before anything is replaced.
 */
function rsDoVmsOff(array $s): array
{
    $on = array_values(array_filter(rsVmsUsing((array) ($s['paths'] ?? [])), fn ($v) => $v['state'] !== 'shut off'));
    if ($on) {
        return rsFail('vm_running', ['names' => implode(', ', array_map(fn ($v) => "{$v['name']} ({$v['state']})", $on))]);
    }
    return ['state' => 'ok'];
}

/**
 * A copy of his cut midway goes into Ms. Dustdevil's storeroom through her helpers (as the drill's scratch folder,
 * drillScratchAway()) — each part on its own filesystem, a dataset of its own next to it with zfs rename, written into
 * her run's manifest so she lists it and can put it back; never deleted. Gone already: fine.
 */
function rsDoUnfinished(array &$j, array $s): array
{
    $path = (string) ($s['path'] ?? '');
    $place = rsUnfinishedPlace($path);
    if ($place !== null && ($place['known'] ?? false) && !$place['parts'] && !$place['asleep']) {
        return ['state' => 'ok', 'note' => 'unfinished_gone', 'params' => ['path' => $path]];
    }
    if (rsUnfinishedBlocker($path, $place) !== null || !function_exists('clRunCreate')) {
        return rsFail('unfinished_stays', ['path' => $path]);
    }
    $runs = [];
    try {
        foreach ($place['parts'] as $p) {
            $root = (string) $p['trash'];
            $runs[$root] ??= clRunCreate($root);
            if ($p['dataset']) {
                $to = dirname((string) $p['dataset']) . '/' . OFFICE_STOREROOM . '-' . $runs[$root]['stamp'] . '-' . basename((string) $p['dataset']);
                clZfsRename((string) $p['dataset'], $to, (string) $p['path']);
                $as = "@$to";
            } else {
                $as = 'restore/' . substr(md5(dirname((string) $p['path'])), 0, 8) . '/' . basename((string) $p['path']);
                clMove((string) $p['path'], $runs[$root]['path'] . "/$as");
            }
            $runs[$root]['items'][] = ['kind' => 'leftover', 'name' => basename($path), 'label' => (string) ($j['putback_of'] ?? $j['id']), 'from' => (string) $p['path'], 'as' => $as,
                                       'dataset' => $p['dataset'], 'bytes' => $p['bytes'] ?? null];
            clManifestWrite($runs[$root]);
            rsLog($j['id'], "  {$p['path']} into Ms. Dustdevil's storeroom {$runs[$root]['path']}");
        }
    } catch (Problem $e) {
        return rsFail('unfinished_stays', ['path' => $path], (string) ($e->params['detail'] ?? $e->key));
    }
    $j['aside'][] = ['from' => $path, 'to' => implode(', ', array_column($runs, 'path')), 'what' => 'unfinished'];
    return ['state' => 'ok', 'note' => 'unfinished_away', 'params' => ['path' => $path, 'trash' => implode(', ', array_keys($runs))]];
}

/** Nothing (but a container that stops next) holds a file of it open — right before anything is replaced */
function rsDoNotOpen(array $s): array
{
    $holders = rsOpenHolders((array) ($s['paths'] ?? []));
    if ($holders) {
        return rsFail('in_use', ['names' => implode(', ', $holders)]);
    }
    foreach (rsLoopHolders((array) ($s['paths'] ?? [])) as $h) {
        return rsFail(['docker' => 'docker_uses', 'vms' => 'vms_use'][$h['what']] ?? 'loop_uses', ['path' => $h['path'], 'loop' => $h['loop']]);
    }
    return ['state' => 'ok'];
}

/** A VM's definition as libvirt keeps it, put aside before another one is defined */
function rsDoDumpXml(array &$j, array $s): array
{
    [$exit, $out, $err] = rsRun($j, ['virsh', 'dumpxml', '--inactive', '--security-info', (string) $s['name']], 60);
    if ($exit !== 0 || !str_contains($out, '<domain')) {
        return rsFail('virsh_failed', ['name' => $s['name']], trim($err));
    }
    $to = $s['to'];
    if (file_exists($to) || is_link($to) || !rsMkdirs(dirname($to))) {
        return rsFail('exists', ['path' => $to]);
    }
    $old = umask(0077);
    $h = @fopen($to, 'x');
    umask($old);
    if (!$h || fwrite($h, $out) !== strlen($out)) {
        return rsFail('copy_failed', ['path' => $to]);
    }
    fclose($h);
    $j['aside'][] = ['from' => 'vm:' . $s['name'], 'to' => $to, 'what' => 'xml'];
    $j['xml_aside'][(string) $s['name']] = $to;
    return ['state' => 'ok'];
}

/** The VM's name a definition gives; null: not to be read (virsh says why) */
function rsXmlVmName(string $file): ?string
{
    $doc = new DOMDocument();
    if (!@$doc->loadXML((string) @file_get_contents($file, false, null, 0, 1 << 22) ?: '<x/>', LIBXML_NONET) || $doc->documentElement?->localName !== 'domain') {
        return null;
    }
    $n = (new DOMXPath($doc))->query('/domain/name')->item(0);
    return $n === null ? null : $n->textContent;
}

/** virsh define: «Put back» defines the one put aside again, or removes the definition when there was none */
function rsDoDefine(array &$j, array $s): array
{
    $name = (string) $s['name'];
    $xml = (string) $s['xml'];
    $adapted = [];
    $foreign = rsForeignPath($xml) || !empty($s['foreign']);
    // the name of the step, and the one its XML gives (a foreign one: rspXmlForeign() below wants them to be the same)
    if (!rsVmNameOk($name, $foreign) || (!$foreign && ($own = rsXmlVmName($xml)) !== null && !rsVmNameOk($own))) {
        return rsFail('start_vm_odd_name', ['name' => mb_substr(mb_scrub($name), 0, 64)]);
    }
    if ($foreign) {
        // a package of a backup place pulled from a partner: its XML is the partner's word (rspXmlForeign()); one Kopia
        // brought back (`foreign`) lay where the Kopia container writes
        $text = (string) @file_get_contents($xml, false, null, 0, 1 << 22);
        $share = basename(rtrim((string) (readCfg('/boot/config/domain.cfg')['DOMAINDIR'] ?? '/mnt/user/domains'), '/')) ?: 'domains';
        // its disks in the VM's own folder of the domains share, through /mnt/user or a disk or pool (names only: no disk woken)
        $roots = array_map(fn ($m) => "/mnt/$m/$share/$name", array_diff(@scandir('/mnt') ?: [], ['.', '..']));
        [$text, $adapted, $refuse] = rspXmlForeign($text, $name, $roots);
        if ($refuse !== null) {
            return rsFail($refuse['note'], ['name' => $name] + $refuse['params']);
        }
        $xml = rsDir($j['id']) . '/define-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) . '.xml';
        if (!@file_put_contents($xml, $text)) {
            return rsFail('copy_failed', ['path' => $xml]);
        }
    }
    if (($lost = rsMissedDisk($j, $xml)) !== null) {
        return rsFail('vm_disk_missed', ['name' => $name, 'path' => $lost]);      // a disk of it could not be read: never defined onto a hole
    }
    $res = rsDoVirsh($j, ['define', $xml]);
    if ($adapted && $res['state'] === 'ok') {
        $res['params'] = ['name' => $name, 'adapted' => $adapted];
    }
    $res['undo'] = isset($j['xml_aside'][$name]) ? [['do' => 'define', 'xml' => $j['xml_aside'][$name], 'name' => $name]] : [['do' => 'undefine', 'name' => $name]];
    return $res;
}

function rsDoVirsh(array &$j, array $args): array
{
    [$exit, , $err] = rsRun($j, array_merge([partnerBin('virsh') ?? 'virsh'], $args), 60);
    return $exit === 0 ? ['state' => 'ok'] : rsFail('virsh_failed', ['name' => (string) ($args[1] ?? '')], trim($err));
}

// --------------------------------------------------------------------- Kopia

/** A Kopia snapshot into the writable folder of the Kopia container — its output as progress */
function rsDoKopia(array &$j, int $i): array
{
    $s = $j['steps'][$i];
    clearstatcache();
    if (file_exists($s['host']) || is_link($s['host'])) {
        return rsFail('exists', ['path' => $s['host']]);
    }
    $log = rsDir($j['id']) . '/log.txt';
    // a backup target's snapshot (2.0.0): its own config file and cache, the target held open (shared with other
    // readers, never beside a backup writing there; a USB disk mounted read-only) and its repository asked for its id
    // again - for as long as Kopia reads. Before anything is made: a target not ready leaves no folder behind.
    $k = null;
    if (is_string($s['target'] ?? null)) {
        try {
            $k = rstCtx($s['target']);
            rstOpen($k);
        } catch (Problem $e) {
            return rsFail('target_not_ready', ['name' => (string) ($s['target_name'] ?? $s['target'])], $e->key);
        }
    }
    $out = null;
    try {
        // the container the plan showed is the one asked now (another Kopia container since: said, nothing restored)
        if ($k !== null && (string) $s['container'] !== (string) $k['container']) {
            return $out = rsFail('target_not_ready', ['name' => (string) ($s['target_name'] ?? $s['target'])], 'container');
        }
        // one path of a snapshot (1.72): into a folder of its own, made here for Kopia's user (a file's folder must be there)
        if (($s['make'] ?? '') !== '') {
            if (file_exists($s['make']) || is_link($s['make']) || !rsMkdirs(dirname($s['make'])) || !@mkdir($s['make'], 0750)) {
                return $out = rsFail('mkdir_failed', ['path' => $s['make']]);
            }
            @chown($s['make'], (int) ($s['uid'] ?? 0));
        }
        // until it ended well this folder holds only a part: cut or failed, «Remove the unfinished copy…» puts it away (F27) - from
        // here on: what was refused above made nothing
        $j['steps'][$i]['unfinished'] = ['path' => ($s['make'] ?? '') !== '' ? $s['make'] : $s['host'], 'dataset' => null];
        rsJournalWrite($j);
        $out = rsDoKopiaRun($j, $i, $s, $log, $k);
        clearstatcache();
        if (($out['state'] ?? '') === 'ok' || !is_dir($j['steps'][$i]['unfinished']['path'])) {
            unset($j['steps'][$i]['unfinished']);
        }
        // a target's backup place fetched: noted in his own state - from then on it is his backup place (rsTargetPlaces())
        if ($k !== null && ($out['state'] ?? '') === 'ok' && ($j['target']['place'] ?? null) === true) {
            rstPlaceNote($j, $s);
        }
        return $out;
    } finally {
        if ($k !== null) {
            // stopped or failed (review piece 3, S2): docker exec hands no signal on to the process inside - the Kopia
            // of this restore is ended in the container BEFORE the target is let go; one that would not end keeps the
            // disk mounted (the lock goes: a later reader, the array's stop or the next backup deal with it by name).
            // Asked after every step, also one that says ok (one look at the container's processes): the client's
            // exit code is no proof that nothing of it is left.
            $left = !targetKopiaEnd($GLOBALS['rs']['docker'] ?? 'docker', (string) $k['container'], (string) $k['cfg_file'], (string) $s['dest'], 20, $GLOBALS['rs']['target_ctx'] ?? []);
            if ($left) {
                logLine("Mr. Restori: the Kopia process of a stopped restore from target {$k['tid']} did not end - its disk stays mounted");
            }
            rstClose($k, $left);
        }
    }
}

/** ... the restore itself, with whom to ask settled ($k: null = «main») */
function rsDoKopiaRun(array &$j, int $i, array $s, string $log, ?array $k): array
{
    $cmd = rsKopiaCmd((string) $s['container'], (int) ($s['uid'] ?? 0), ['snapshot', 'restore', (string) ($s['from'] ?? $s['snapshot']), (string) $s['dest']],
        (array) ($k['cfg'] ?? []), (array) ($k['env'] ?? []));       // $k null: «main» - no config argument, the container's own cache
    $cmd[0] = $GLOBALS['rs']['docker'] ?? 'docker';           // tests: a stand-in
    $p = proc_open($cmd,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', rsEnv());
    if (!is_resource($p)) {
        return rsFail('kopia_failed', ['snapshot' => $s['snapshot']]);
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $line = '';
    $read = function () use ($pipes, &$line, $log): array {
        foreach ([1, 2] as $n) {
            $chunk = is_resource($pipes[$n]) ? (string) @fread($pipes[$n], 65536) : '';
            if ($chunk !== '') {
                @file_put_contents($log, str_replace("\r", "\n", $chunk), FILE_APPEND);
                $parts = preg_split('/[\r\n]+/', trim($chunk)) ?: [];
                $last = trim((string) end($parts));
                if ($last !== '') {
                    $line = mb_substr($last, 0, 200);
                }
            }
        }
        return ['line' => $line];
    };
    $exit = rsWait($j, [$p], $i, $read)[0];
    $j['steps'][$i]['progress'] = ['line' => $line];
    // a stop is never «ok», whatever the client said: `docker exec` ended by a signal leaves with 0 (seen live on
    // Docker 27, 2026-12-07) while the Kopia inside has restored a part only
    if ($exit !== 0 || !empty($GLOBALS['rsStop'])) {
        return rsFail('kopia_failed', ['snapshot' => $s['snapshot'], 'exit' => $exit], $line);
    }
    // only folders, not one file: what no snapshot could hold (engine 2.86.3) went offsite as an empty folder - never «ok»,
    // and nothing that is there makes way for it
    clearstatcache();
    if (is_dir($s['host']) && !is_link($s['host'])) {
        [$e, $any] = run(['find', $s['host'], '-mindepth', '1', '!', '-type', 'd', '-print', '-quit'], 600);
        if ($e === 0 && trim((string) $any) === '') {
            return rsFail('kopia_empty', ['path' => $s['host']]);
        }
    }
    return ['state' => 'ok'];
}

/**
 * Kopia inside its container always as the user its server runs as (like the engine's kopia_x): a call as
 * root next to a server of another user leaves root-owned cache folders the server can't open any more.
 */
function rsKopiaUid(string $container, ?string $cfgFile = null): int
{
    $docker = $GLOBALS['rs']['docker'] ?? 'docker';                                    // tests: a stand-in
    // a backup target's own config file (2.0.0): whose that file is - the engine's rule (kopia_detect_uid), and never
    // «main»'s config asked for another repository. No Kopia server works with it.
    if ($cfgFile !== null && preg_match('#^/[A-Za-z0-9._/-]{1,200}$#D', $cfgFile)) {
        [$exit, $out] = houseDocker(['exec', $container, 'stat', '-c', '%u', $cfgFile], HOUSE_DOCKER_WAIT, $docker);
        return $exit === 0 && ctype_digit(trim($out)) ? (int) trim($out) : 0;
    }
    [$exit, $out] = houseDocker(['top', $container, '-eo', 'pid,uid,args'], HOUSE_DOCKER_WAIT, $docker);     // a plan's look, in the agent's round (B15)
    foreach ($exit === 0 ? explode("\n", $out) : [] as $line) {
        if (preg_match('#^\s*\d+\s+(\d+)\s+(?:\S*/)?kopia\s+server\b#', $line, $m)) {
            return (int) $m[1];
        }
    }
    [$exit, $out] = houseDocker(['exec', $container, 'sh', '-c', 'stat -c %u "${KOPIA_CONFIG_PATH:-$HOME/.config/kopia/repository.config}"'], HOUSE_DOCKER_WAIT, $docker);
    return $exit === 0 && ctype_digit(trim($out)) ? (int) trim($out) : 0;
}

/**
 * docker exec of a kopia command as that user. $cfg: a backup target's config argument (engine 2.87,
 * ['--config-file=/config/uso-<id>.config']) - «main» (the container's own repository): none; $env: its own cache
 * directory with it (the container's KOPIA_CACHE_DIRECTORY would win over the config file's). Both always given, both
 * from targetKopiaArgs() - no default: a call that forgets them does not run (review piece 3, S5).
 */
function rsKopiaCmd(string $container, int $uid, array $args, array $cfg, array $env): array
{
    return array_merge(['docker', 'exec', '-u', (string) $uid], $uid !== 0 ? ['-e', 'HOME=/tmp'] : [], $env, [$container, 'kopia', ...$cfg], $args);
}

/** The Kopia sources Mr. Restori offers: shares that go to Kopia, apps and VMs with a source of their own (relative to the root) */
function rsKopiaSources(array $state): array
{
    $out = [];
    foreach ((array) ($state['shares'] ?? []) as $s) {
        if (($s['mode'] ?? '') === 'kopia' && empty($s['flash']) && preg_match('/^[\w .-]+$/D', (string) $s['name'])) {
            $out[] = (string) $s['name'];
        }
    }
    foreach (['apps', 'vms'] as $k) {
        foreach ((array) ($state[$k] ?? []) as $x) {
            foreach ((array) ($x['kopia'] ?? []) as $src) {
                if (!empty($src['own'])) {
                    $out[] = (string) $src['source'];
                }
            }
        }
    }
    return array_values(array_unique($out));
}

/**
 * `kopia snapshot list --json` as the page needs it, newest first. What a snapshot holds is its root's summary
 * (rootEntry.summ: files, dirs, size) — stats.fileCount counts only the files read anew in that run (cached ones not),
 * 2 files for a night that changed little; it is only the fallback, with cachedFiles + nonCachedFiles before it.
 * `incomplete`, the one place in PHP that reads it: why an upload broke off («checkpoint», «canceled», «limit reached»), ''
 * for a whole snapshot — Kopia's JSON has the field only then (up to 1.99.13 another name was read, and every half one passed for whole).
 */
function rsKopiaParse(string $json): array
{
    $out = [];
    $int = fn (mixed $v): ?int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int) $v : null;
    foreach ((array) json_decode($json, true) as $s) {
        $id = is_array($s) ? (string) ($s['id'] ?? '') : '';
        if (!preg_match('/^[0-9a-f]{16,64}$/D', $id)) {
            continue;
        }
        $text = fn (mixed $v): string => is_string($v) ? mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $v)), 0, 120) : '';
        $summ = is_array($s['rootEntry']['summ'] ?? null) ? $s['rootEntry']['summ'] : [];
        $st = is_array($s['stats'] ?? null) ? $s['stats'] : [];
        $read = $int($st['cachedFiles'] ?? null) !== null && $int($st['nonCachedFiles'] ?? null) !== null
            ? $int($st['cachedFiles']) + $int($st['nonCachedFiles']) : null;
        $out[] = ['id' => $id, 'time' => (int) (strtotime((string) ($s['startTime'] ?? '')) ?: 0), 'end' => (int) (strtotime((string) ($s['endTime'] ?? '')) ?: 0),
                  'bytes' => $int($summ['size'] ?? null) ?? $int($st['totalSize'] ?? null) ?? 0,
                  'files' => $int($summ['files'] ?? null) ?? $read ?? $int($st['fileCount'] ?? null) ?? 0,
                  'dirs' => $int($summ['dirs'] ?? null) ?? $int($st['dirCount'] ?? null),
                  'failed' => $int($summ['numFailed'] ?? null) ?? $int($st['errorCount'] ?? null) ?? 0,
                  'description' => $text($s['description'] ?? ''), 'incomplete' => $text($s['incomplete'] ?? ''),
                  // the engine's own tags (2.80: how the source was put together — rsKopiaLayout()), only in their shape
                  'tags' => array_filter(is_array($s['tags'] ?? null) ? $s['tags'] : [], fn ($v, $k) => is_string($k) && preg_match('/^tag:uso-[a-z-]{1,32}$/D', $k)
                      && is_string($v) && strlen($v) <= 4096 && !preg_match('/[\x00-\x1f\x7f]/', $v), ARRAY_FILTER_USE_BOTH)];
    }
    usort($out, fn ($a, $b) => [$b['time'], $b['end']] <=> [$a['time'], $a['end']]);       // an upload's checkpoints all carry its start
    return $out;
}

/** The Kopia container and the snapshots of one source (it asks the repository: seconds) */
function rsKopiaSnapshots(array $k, string $source): array
{
    if (!$k['container'] || !$k['running']) {
        throw new Problem($k['container'] ? 'restore_kopia_stopped' : 'restore_kopia_none', ['name' => (string) $k['container']]);
    }
    if (!$k['root']) {
        throw new Problem('restore_kopia_root');
    }
    // a page's request: Kopia may take its time — only once Docker answers (houseDocker()'s short look first; B15)
    $uid = rsKopiaUid($k['container'], $k['cfg_file'] ?? null);
    [$exit, $out, $err] = rsKopiaRun($k, $uid, ['--no-progress', 'snapshot', 'list', rsKopiaSrc($k, $source), '--json'], 180);
    if ($exit !== 0) {
        throw new Problem('restore_kopia_list', ['detail' => mb_substr(trim($err), 0, 300)]);
    }
    return rsKopiaParse($out);
}

/** The snapshots of one source: «main»'s by its name, a backup target's by the request's `target` and `origin` (rsKopiaAsk()) */
function rsKopiaList(string|array $r): array
{
    $state = $GLOBALS['rs']['state'] ?? rsScan();
    [$k, $source] = rsKopiaAsk($state, is_array($r) ? $r : ['source' => $r]);
    // a long upload leaves a half one every 45 minutes: only the newest of them, so the whole ones stay in sight
    $half = 0;
    $snaps = [];
    foreach (rstWith($k, fn () => rsKopiaSnapshots($k, $source)) as $s) {
        if ($s['incomplete'] === '' || $half++ === 0) {
            $snaps[] = $s;
        }
    }
    return ['ok' => true, 'source' => $source, 'snapshots' => array_slice($snaps, 0, 200)];
}

/**
 * Whom a Kopia request asks, and for which source. No `target`: «main» - the container's own repository, the source one
 * of this server's settings (rsKopiaSources()). A backup target (`target`: its id, or ro-<id> for one connected for
 * restore only): its own config file and cache, and the source by its `origin` exactly as the target itself lists it
 * (user@host:/path - restore-targets.php), whatever this server's settings say: its root and identity come from there.
 *
 * @return array{0: array, 1: string}  the Kopia context ($k) and the source's name under its root
 */
function rsKopiaAsk(array $state, array $r): array
{
    $target = $r['target'] ?? null;
    if ($target === null || $target === '' || $target === 'main') {
        $source = textField($r, 'source');
        if (!in_array($source, rsKopiaSources($state), true)) {
            throw new Problem('unknown_target', ['target' => $source]);
        }
        return [$state['kopia'], $source];
    }
    $k = rstCtx(is_string($target) ? $target : '');
    $row = rstSource($k, textField($r, 'origin'));
    return [['root' => $row['root'], 'ident' => $row['from'], 'origin' => $row['origin'], 'row' => $row] + $k, $row['source']];
}

/** A source as Kopia is asked for it: <root>/<source>, for a backup target with the identity that made it */
function rsKopiaSrc(array $k, string $source): string
{
    return (isset($k['ident']) ? $k['ident'] . ':' : '') . "{$k['root']}/$source";
}

/**
 * Step 6 — a Kopia snapshot into the Kopia container's writable restore folder (the engine's mapping is
 * read-only by design; without such a folder the preview says how to add one in Unraid's template —
 * he never changes the container): <folder>/<source>-<time>/. From there a folder goes back by hand, or
 * — next — with step 4's copy or swap.
 */
function rsPlanKopia(array $r, string $stamp): array
{
    $snapshot = textField($r, 'snapshot');
    $rel = rsKopiaRel($r['path'] ?? '');
    $state = rsScan();
    if (!preg_match('/^[0-9a-f]{16,64}$/D', $snapshot)) {
        throw new Problem('unknown_target', ['target' => $snapshot]);
    }
    [$k, $source] = rsKopiaAsk($state, $r);
    return rstWith($k, fn () => rsPlanKopiaIn($r, $stamp, $state, $k, $source, $snapshot, $rel));
}

/** rsPlanKopia() with whom to ask settled ($k: «main», or a backup target held open for the plan) */
function rsPlanKopiaIn(array $r, string $stamp, array $state, array $k, string $source, string $snapshot, string $rel): array
{
    if ($rel !== '') {
        return rsPlanKopiaPath($r, $stamp, $state, $source, $snapshot, $rel, $k);     // one file or folder of it (1.72)
    }
    $of = rstPlanTarget($k);          // a backup target's: which one, and from whom (nothing for «main»)
    $place = ($k['row']['kind'] ?? '') === 'place';
    $plan = rsPlanBase('kopia', ltrim($source, '.'), ['source' => $source, 'snapshot' => $snapshot] + $of + ($place ? ['place' => true] : []));
    if (!$k['restore']) {
        $plan['blockers'][] = ['key' => 'restore_kopia_no_mapping', 'params' => ['name' => (string) $k['container']]];
        return $plan;
    }
    $snaps = rsKopiaSnapshots($k, $source);
    $snap = array_values(array_filter($snaps, fn ($x) => $x['id'] === $snapshot))[0] ?? null;
    if (!$snap) {
        throw new Problem('unknown_target', ['target' => $snapshot]);
    }
    $name = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', ltrim($source, '.')), '_.') ?: 'restore';
    if ($place) {
        $name = $k['tid'] . '-place';          // a target's backup place: <id>-place-<time>, taken for his packages afterwards (rsTargetPlaces())
    }
    $host = rtrim($k['restore']['source'], '/') . "/$name-$stamp";
    $dest = rtrim($k['restore']['dest'], '/') . "/$name-$stamp";
    if (!rsCleanPath($host) || !rsCleanPath($dest)) {
        throw new Problem('unknown_target', ['target' => $host]);
    }
    if ($source[0] === '.' && ($split = rsKopiaLayout((array) ($snap['tags'] ?? []), $source)['shares'] ?? [])) {
        $plan['target']['split'] = $split;            // which shares lie in it as <share>/<pool or disk>/…: rsKopiaCand()
    }
    $splitPlace = false;
    if ($place) {
        $plan['target']['host'] = $host;
        $plan['target']['time'] = $snap['time'];
        $splitPlace = (bool) (rsKopiaLayout((array) ($snap['tags'] ?? []), $source)['split'] ?? false);
        if ($snap['incomplete'] !== '') {
            $plan['blockers'][] = ['key' => 'restore_target_place_incomplete', 'params' => []];
        }
    }
    if (file_exists($host)) {
        $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $host]];
    }
    $free = @disk_free_space($k['restore']['source']);
    $plan['sizes'] = ['need' => $snap['bytes'] ?: null, 'free' => $free === false ? null : (int) $free, 'measuring' => false, 'what' => 'kopia'];
    if ($snap['bytes'] && $free !== false && $snap['bytes'] > $free * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $snap['bytes'], 'free' => (int) $free]];
    }
    $plan['source'] = ['path' => "{$k['root']}/$source", 'time' => $snap['time'], 'bytes' => $snap['bytes'], 'files' => $snap['files'],
                       'incomplete' => $snap['incomplete']];
    $uid = rsKopiaUid($k['container'], $k['cfg_file'] ?? null);
    if (houseDockerSilent()) {
        throw new Problem('docker_silent');            // never a plan as root because Docker didn't say Kopia's user
    }
    $plan['steps'] = [['do' => 'kopia', 'container' => $k['container'], 'uid' => $uid, 'snapshot' => $snapshot, 'dest' => $dest, 'host' => $host,
                       'source' => "{$k['root']}/$source"] + rstStepTarget($k)];
    $plan['notes'][] = $of ? ['key' => 'note.kopia_target', 'params' => ['name' => $of['target_name'], 'from' => $of['from']]] : ['key' => 'note.kopia', 'params' => []];
    // a place share put together from several parts lies there part by part: taken only when one part holds the packages - said
    $plan['after'][] = ['key' => $place ? ($splitPlace ? 'after.kopia_place_split' : 'after.kopia_place') : 'after.kopia', 'params' => ['path' => $host]];
    return preg_match('#^\.apps/([^/]+)$#D', $source, $m) ? rsPlanByHand($plan, $state, $m[1]) : $plan;
}

// ===================================================================== restoring: sizes in the background

function rsSizes(): array
{
    return (array) (readJson(rsSizesFile())['sizes'] ?? []);
}

/** Measures a path in the background (du in the agent's tick) — only paths a plan checked */
function rsDuQueue(string $path): void
{
    if (rsfUnder($path) !== null) {
        return;                            // never a background du on a backup target's disk: it is let go between two clicks
    }
    $path = (string) rsSnapReadBack($path, rsSnapReadBackMap());     // a snapshot's path as his lists name it
    $du = &$GLOBALS['rs']['du'];
    if (isset($du['running'][$path]) || in_array($path, $du['queue'], true)) {
        return;
    }
    $du['queue'][] = $path;
    rsSizesSave([]);
}

/**
 * The du of a path: what it takes on disk (allocated blocks), or with $apparent the files' own sizes (a sparse VM disk:
 * its full size). A folder is measured as "<path>/." — a ZFS snapshot's folder is mounted only when something is looked
 * up inside it, and du -x would otherwise take the unmounted stub's device and skip all of it (1 KB for 108 GB).
 */
function rsDuCommand(string $path, bool $apparent): array
{
    $arg = is_dir($path) && !is_link($path) ? rtrim($path, '/') . '/.' : $path;
    return array_merge(['nice', '-n', '10', 'du', '-s', '-B1', '-x'], $apparent ? ['--apparent-size'] : [], [$arg]);
}

/**
 * Sizes in the background: per path two du runs one after the other — allocated, then apparent (the second one finds
 * the metadata in the cache) — saved once both are there: {bytes, apparent, at, seconds}.
 */
function rsDuTick(): void
{
    $du = &$GLOBALS['rs']['du'];
    if (!$du['running'] && !$du['queue']) {
        // what an agent before this one was to measure: nobody does any more, and the page must not wait for it (the restore tester, 11)
        if (empty($du['begun']) && array_filter(array_intersect_key(readJson(rsSizesFile()) ?? [], ['queue' => 1, 'running' => 1]))) {
            rsSizesSave([]);
        }
        $du['begun'] = true;
        return;
    }
    $du['begun'] = true;
    $changed = null;
    $open = function (string $path, bool $apparent): mixed {
        // a ZFS snapshot's folder measured under a mount of the office's own (held until both runs ended), never its
        // automount (restore-mounts.php); its pool asleep or the snapshot gone: not measured
        $real = rsSnapReal($path, 'du');
        if ($real === null) {
            return null;
        }
        $process = proc_open(rsDuCommand($real, $apparent), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
        if (!is_resource($process)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        return ['process' => $process, 'out' => $pipes[1]];
    };
    foreach ($du['running'] as $path => $job) {
        $chunk = (string) @stream_get_contents($job['out']);
        $du['running'][$path]['buffer'] .= $chunk;
        $st = proc_get_status($job['process']);
        if ($st['running']) {
            continue;
        }
        $buffer = $du['running'][$path]['buffer'] . (string) @stream_get_contents($job['out']);
        fclose($job['out']);
        proc_close($job['process']);
        $bytes = preg_match('/^(\d+)\s/', $buffer, $m) ? (int) $m[1] : null;
        if (empty($job['apparent']) && $bytes !== null) {
            $next = $open((string) $path, true);
            if ($next) {
                $du['running'][$path] = $next + ['since' => $job['since'], 'buffer' => '', 'apparent' => true, 'bytes' => $bytes];
                continue;
            }
        }
        $alloc = empty($job['apparent']) ? $bytes : $job['bytes'];
        $changed[$path] = ['bytes' => $alloc, 'apparent' => empty($job['apparent']) ? null : $bytes, 'at' => time(), 'seconds' => time() - $job['since']];
        unset($du['running'][$path]);
        $snapOf = fn (string $p): ?string => is_array($w = rsSnapReadWhich($p, [])) ? $w['snapshot'] : null;
        $snap = $snapOf((string) $path);
        if ($snap !== null && !array_filter(array_keys($du['running']), fn ($p) => $snapOf((string) $p) === $snap)) {
            rsSnapReadLetGo((string) $path, 'du');        // no other measuring in that snapshot: its mount let go
        }
    }
    while (count($du['running']) < RS_DU_PARALLEL && $du['queue']) {
        $path = array_shift($du['queue']);
        $changed ??= [];                              // also when it can't be measured: it waits no longer, and the page sees that
        $job = $open($path, false);
        if (!$job) {
            continue;
        }
        $du['running'][$path] = $job + ['since' => time(), 'buffer' => '', 'apparent' => false, 'bytes' => null];
    }
    if ($changed !== null) {
        rsSizesSave($changed);
    }
}

function rsSizesSave(array $changed): void
{
    $sizes = rsSizes();
    foreach ($changed as $path => $v) {
        $sizes[$path] = $v;
    }
    if (count($sizes) > 200) {
        uasort($sizes, fn ($a, $b) => ($b['at'] ?? 0) <=> ($a['at'] ?? 0));
        $sizes = array_slice($sizes, 0, 200, true);
    }
    writeAtomic(rsSizesFile(), jsonEncode(['sizes' => $sizes ?: new stdClass(), 'queue' => array_values($GLOBALS['rs']['du']['queue']),
                                           'running' => array_keys($GLOBALS['rs']['du']['running'])]));
}

// ===================================================================== hiring

/**
 * Whether he suits this server, saying what is really there (the team lead asks every few minutes: state files and the
 * mount table only): Mr. Backupsy's packages (his last look, or the engine's last real run when it wrote packages after
 * it — last-run.json), Mr. Backupsy set up but no packages yet, or nothing yet where ZFS/btrfs lets Mr. Backupsy work
 * (worth hiring together with him). Without packages his page has nothing to show — snapshots alone are no reason.
 */
function rsFit(?array $state = null, ?array $lastRun = null, ?array $settings = null, ?array $fs = null, ?array $place = null): array
{
    $settings ??= backupReadSettings(rsUbData() . '/settings.ini');
    $state ??= $GLOBALS['rs']['state'] ?? null;
    $lastRun ??= readJson(rsUbData() . '/state/last-run.json');
    ['share' => $share, 'from' => $from] = $place ?? rsPlaceShare($settings);
    $base = backupDumpsPath($share);
    $n = count($state['apps'] ?? []) + count($state['vms'] ?? []);
    // he looks at the agent's start and when asked: a real run that wrote packages since then counts too
    $pk = is_array($lastRun['packages'] ?? null) ? $lastRun['packages'] : [];
    if (!empty($pk['written']) && (int) ($lastRun['finished'] ?? 0) > (int) ($state['time'] ?? 0)) {
        $n = max($n, (int) ($pk['apps'] ?? 0) + (int) ($pk['vms'] ?? 0));
    }
    if ($base !== null && ($n || $from !== 'packages')) {        // never set up, no app or VM in what lies there: never «he is set up»
        // never set up here (the packages fetched from offsite): he comes alone — Mr. Backupsy only once all is back
        return $n ? fit(true, 'packages', ['n' => $n] + ($from === 'packages' ? ['alone' => true] : [])) : fit(true, 'no_packages');
    }
    // never set up here, but an engine's packages lie in the office's share (fetched from offsite, backupPlaceHere()): his
    // look may not have run yet (not hired) — they are there all the same, and he comes alone (2026-12-09, the restore
    // tester: «no packages yet» and only «Hire together with Mr. Backupsy», against the page's «don't set him up yet»);
    // looked and none of them an app or VM: never «he is set up» (below)
    if ($from === 'packages' && !isset($state['time'])) {
        return fit(true, 'found', ['alone' => true]);
    }
    // a new server with a restore ticket: a gone server's copies wait at its partner — he pulls them
    if (partnerTicketPairs()) {
        return fit(true, 'partner_ticket', ['n' => $n]);
    }
    // this office keeps partners' copies: he can start from them here («Kept for …») — hired without Mr. Backupsy
    $keptUnits = array_sum(array_map(fn ($k) => count($k['units']), rspKept()));
    if ($keptUnits > 0) {
        return fit(true, 'partner_kept', ['n' => $keptUnits]);
    }
    // a backup disk: one connected for restore, or a USB disk with the office's label plugged in (a new server) — he reads it
    // and comes alone (2026-12-16, a trial: hired only together with Mr. Backupsy, whose missing setup was then a «must»)
    if (rstRead()['connections'] || rsfConnections() || targetPlugged($GLOBALS['rs']['target_ctx'] ?? [])) {
        return fit(true, 'backup_disk', ['n' => $n, 'alone' => true]);
    }
    // Mr. Backupsy not set up yet: nothing to bring back — but where he can work, the two come together, or he alone for a
    // server that is gone («Onto a new server» is his page: never a refusal)
    $fs ??= houseSnapshotFilesystems();
    return $fs['zfs'] || $fs['btrfs'] ? fit(true, 'with_backup') : fit(true, 'nothing', ['alone' => true]);
}
