<?php
declare(strict_types=1);

/*
 * Jack Streamer: MediaCache's RUN in PHP (2026-11-09). A port of the doing part of MediaCache by helmi1987 (GNU GPL v3 or later;
 * https://github.com/helmi1987/mediacache-for-unraid), from the office's copy mediacache/mediacache_run.py and mediacache_lib.py,
 * version 7.4.0 (2026-10-15) with its `USO` changes as of the office's 1.91.1: Runner (cleanup, cleanup_with_rsync, give_back's
 * execution, fill, copy_parallel, rsync_copy, fill_with_mover, track_mover, release, write_list, collect_themes, report, main),
 * Progress, Themes, Status and the lib's helpers that act (mkdir_like, remove_empty_*, ensure_share_root, run_mover, run_rsync,
 * acquire_lock, the exclude list, the themes state, write_progress, write_result). This file is GPL-3.0-or-later too; mediacache/README.md
 * says so. The plan itself is jack-plan.php's (jackPlanDecide()). A later fix upstream is ported here by hand.
 *
 * The only MediaCache the office runs (since 1.94.0 on every server; since 1.95.6 the Python copy, its comparison and the way back to it
 * are gone): jackJob() starts THIS as the run's own process (`php jack-run.php --run|--release|--show-on-deck --compact|<dry>`, exit
 * codes: 0 ok, 3 stopped, 1 failed/busy/config, 2 a bad call). It asks the servers itself. The tests hand it recorded answers instead
 * (`--tape`, JackPlanTape) and read the plan it acted on (`--plan-out`). The flag files a former version read in JACK_DATA (python.json:
 * Python acts again; shadow.json, php.json: the comparison) are read by nothing any more — left where they are, ignored.
 *
 * The same files in the same shapes as MediaCache's Python had: MEDIACACHE_RESULT (status.json), MEDIACACHE_PROGRESS,
 * mediacache_exclude.txt (its two sections), mediacache_themes.json, mediacache.lock (one run at a time), logs/mediacache.log with
 * MediaCache's line format (its warnings and errors are the result's counts). Never worse than Python on safety: a source is deleted only
 * after rsync ended 0 and the sizes match; MEDIACACHE_STOP after the file(s) in flight; an incomplete plan never gives anything back
 * and makes no list where there was none; and, beyond Python: the array stopping (Unraid's var.ini: Stopping/Stopped) ends the
 * copy or move in flight at once (rsync and Unraid's move binary keep the source until their copy is whole) — result `stopped`.
 */

if (!interface_exists('JackPlanHost', false)) {        // on its own (the run's process): the plan's part and the office's util first
    if (!function_exists('run')) {
        if (!defined('FILE_UID')) {
            define('FILE_UID', 0);
            define('FILE_GID', 0);
        }
        require_once dirname(__DIR__) . '/lib/util.php';
    }
    require_once __DIR__ . '/jack-plan.php';
}
if (!function_exists('diskAsleep')) {
    require_once dirname(__DIR__) . '/lib/mounts.php';     // diskAsleep(): the one rule for a sleeping disk
}
if (!function_exists('officeLeftoverSame')) {
    require_once dirname(__DIR__) . '/lib/leftovers.php';  // officeLeftoverSame(): a leftover's bytes read side by side with its original's
}

const JACK_RUN_SOURCE = '7.4.0 (2026-10-15)';   // the MediaCache this was ported from (its __version__)
const JACK_RUN_THEME = 'theme.mp3';
const JACK_RUN_THEMES_MARK = '# USO themes: theme.mp3 kept on the pool for good (Unraid Secretary Office, Jack Streamer)';
/**
 * theme.mp3 and the pool's free space (2026-12-05): the pool's limit X / his minimum free space (min_free_percent) is for the
 * fill, not for the theme.mp3 — a few MB each, a few GB all together, kept for good outside every budget. A pool held at the
 * limit by the joint run left them only crumbs (1053, 177, 34 fetched, 2154 still waiting, each run reading the array for
 * them). They wait only below this emergency floor (% free after the copy), so the pool never runs full — never stricter than
 * his own minimum: min(min_free_percent, JACK_RUN_THEME_FLOOR). 10 %, not 5 (test3, 2026-12-05): Unraid gives a share made on a
 * pool a minimum free space of about 10 % of it — below that nobody may make a new file in appdata, the office's mailbox and
 * status files included; the theme.mp3 must never push the pool there.
 */
const JACK_RUN_THEME_FLOOR = 10.0;
const JACK_RUN_MOVERS = ['/usr/libexec/unraid/move', '/usr/local/sbin/move', '/usr/local/bin/move'];
const JACK_RUN_MOVER_PID = '/var/run/mover.pid';
const JACK_RUN_VAR_INI = '/var/local/emhttp/var.ini';
const JACK_RUN_DISKS_INI = '/var/local/emhttp/disks.ini';
const JACK_RUN_BACK_LOOK = 500;     // USO (1.97.4): files given back whose disk is asked afterwards (system.LOCATION), at most     // the theme collector's safety net: which disks spin anyway
const JACK_RUN_KILL_GRACE = 10;                 // s: rsync after SIGTERM (it removes its temporary file and ends), and any child after SIGKILL
const JACK_RUN_CHANGED_SAID = 'Quelle oder Kopie wurde während der Kopie verändert – nichts gelöscht, beide bleiben (Datei liegt jetzt doppelt!): ';
const JACK_RUN_SYNC_MAX = 1800;                 // s: a copy's sync (its file and folders on their storage) — past it the copy counts as not confirmed
const JACK_RUN_SEEN_MAX = 60;                   // s: a look at one file (JackRunner::seen()) — a disk may have to spin up for it; at a stop JACK_RUN_SYNC_KILL
const JACK_RUN_SYNC_KILL = 1;                   // s: a sync after SIGKILL — nothing of it is waited for (its copy is not confirmed, the source stays)
const JACK_RUN_MOVE_FINISH = 1800;              // s: Unraid's move binary after SIGTERM — it brings the file in work to its end, then stops
const JACK_RUN_LOG_MAX = 10 * 1024 * 1024;       // RotatingFileHandler: 10 MB x 20
const JACK_RUN_LOG_KEEP = 20;
const JACK_RUN_QUEUE_MAX = 5000;
const JACK_RUN_RECENT_MAX = 50;
const JACK_RUN_VIDEO_EXT = ['.mkv', '.mp4', '.m4v', '.avi', '.ts', '.m2ts', '.mts', '.iso', '.wmv', '.mov', '.mpg', '.mpeg', '.webm', '.flv',
                            '.vob', '.divx', '.ogm', '.3gp', '.rmvb', '.strm', '.img'];
const JACK_RUN_VANISHED_RE = '/rename "[^"\n]*" -> "[^"\n]*": No such file or directory/';
const JACK_RUN_VANISHED_SAID = 'Ein anderes Programm hat die halb kopierte Datei gelöscht (z. B. ein Sync mit --delete auf diesen Share) '
    . '– die Quelle ist unversehrt, der nächste Lauf versucht es wieder: ';
const JACK_RUN_PROGRESS_RE = '/^\s*([\d,.\']+)\s+(\d+)%\s+(\S+\/s)\s+(\d+:\d+:\d+)/';
const JACK_RUN_LEVELS = ['DEBUG' => 10, 'INFO' => 20, 'WARNING' => 30, 'ERROR' => 40];

/**
 * USO (2026-12-09, audit A1): the name a fill's copy has until it is sure on the pool — as the gather's `.uso-gather-copy`. rsync
 * (no fsync) renames its own temporary file at its end, so after a power cut before the sync a short or empty file could stand
 * under the real name, be taken as fetched and never be copied again. Hidden, never an item's file (JACK_PLAN_COPY_TMP), one per
 * file (several copies may go into one folder at once), the same for the same file in the next run, which removes one a crash left.
 */
function jackRunCopyTmp(string $dst): string
{
    return jpJoin(jpPyParent($dst), JACK_PLAN_COPY_TMP . substr(sha1(basename($dst)), 0, 12));
}

/**
 * USO (1.99.8, review F4): said after a copy that stays under its temporary name — that it stays so, and why: it may be the
 * only copy of something. Only his own work (the second interaction review's N6: what goes to Kopia is Mr. Backupsy's)
 */
const JACK_RUN_TMP_NOT_OFFSITE = ' (sie bleibt unter diesem vorläufigen Namen: sie kann die einzige Kopie sein)';

/** USO (1.99.8, review F4): a path in a log line — the note when the copy there stays under its temporary name */
function jackRunTmpSaid(string $path): string
{
    return jackPlanCopyTmp($path) ? $path . JACK_RUN_TMP_NOT_OFFSITE : $path;
}

/** USO (1.99.8): what a run spends at most on reading leftover copies side by side with their originals (tmpBeside()), s */
const JACK_RUN_TMP_BUDGET = 900;

/**
 * USO (1.99.8): the real name a fill's copy under its temporary name ($tmp: jackRunCopyTmp()'s, or rsync's own `.<that>.XXXXXX`) stands
 * for — the file in the same folder whose name gives that temporary name; null: none lies there (or $tmp is no such name)
 */
function jackRunTmpReal(string $tmp): ?string
{
    $n = basename($tmp);
    if (!preg_match('/^\.?' . preg_quote(JACK_PLAN_COPY_TMP, '/') . '([0-9a-f]{12})(?:\.[A-Za-z0-9]{6})?$/D', $n, $m)) {
        return null;
    }
    $dir = dirname($tmp);
    foreach (@scandir($dir, SCANDIR_SORT_NONE) ?: [] as $name) {
        if ($name !== '.' && $name !== '..' && !jackPlanCopyTmp($name) && substr(sha1($name), 0, 12) === $m[1]) {
            return "$dir/$name";
        }
    }
    return null;
}

/** vanished(): rsync's temporary file was deleted in the target before its rename (code 23) */
function jackRunVanished(int $rc, string $out): bool
{
    return $rc === 23 && preg_match(JACK_RUN_VANISHED_RE, $out) === 1;
}

// ===================================================================== the log (Python's format: its readers stay as they are)

/** setup_logging() + LEVEL_COUNTER: stdout (the office's output file) and logs/mediacache.log, rotating 10 MB x 20 */
final class JackRunLog
{
    /** @var array{WARNING: int, ERROR: int} */
    public array $counts = ['WARNING' => 0, 'ERROR' => 0];

    private int $level;

    /** @var resource|null */
    private $out;

    public function __construct(private string $file, string $level = 'INFO', mixed $out = null)
    {
        $this->level = JACK_RUN_LEVELS[strtoupper($level)] ?? 20;
        $this->out = is_resource($out) ? $out : (defined('STDOUT') ? STDOUT : null);
        if ($file !== '' && !is_dir(dirname($file))) {
            @mkdir(dirname($file), 0755, true);
        }
    }

    public function line(string $level, string $message): void
    {
        $n = JACK_RUN_LEVELS[$level] ?? 20;
        if ($n < $this->level) {
            return;
        }
        if ($n >= 30) {
            $this->counts[$n >= 40 ? 'ERROR' : 'WARNING']++;
        }
        $t = microtime(true);
        $text = date('Y-m-d H:i:s', (int) $t) . ',' . sprintf('%03d', (int) (($t - floor($t)) * 1000)) . " | $level | $message\n";
        if ($this->out !== null) {
            @fwrite($this->out, $text);
        }
        if ($this->file === '') {
            return;
        }
        clearstatcache(true, $this->file);
        $size = @filesize($this->file);
        if ($size !== false && $size + strlen($text) >= JACK_RUN_LOG_MAX) {
            for ($i = JACK_RUN_LOG_KEEP - 1; $i >= 1; $i--) {
                if (is_file("$this->file.$i")) {
                    @rename("$this->file.$i", "$this->file." . ($i + 1));
                }
            }
            @rename($this->file, "$this->file.1");
        }
        @file_put_contents($this->file, $text, FILE_APPEND);
    }

    public function debug(string $m): void
    {
        $this->line('DEBUG', $m);
    }

    public function info(string $m): void
    {
        $this->line('INFO', $m);
    }

    public function warning(string $m): void
    {
        $this->line('WARNING', $m);
    }

    public function error(string $m): void
    {
        $this->line('ERROR', $m);
    }

    /** log.exception(): the error and where it came from */
    public function exception(string $m, Throwable $e): void
    {
        $this->line('ERROR', $m . "\n" . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString());
    }

    /** print(): the report's own lines, plain, where the log's lines go */
    public function print(string $s): void
    {
        if ($this->out !== null) {
            @fwrite($this->out, "$s\n");
        }
    }

    public function say(): Closure
    {
        return function (string $level, string $message): void {
            $this->line($level, $message);
        };
    }
}

// ===================================================================== where the answers come from

/**
 * The plan's answers: the live servers (or the tests' recorded answers, --tape), its clock, and the pool's numbers as the plan saw them
 * (give-back). Once the plan stands ($live = true), the pool's numbers are read for real again: the fill measures what the cleanup freed.
 */
final class JackRunHost implements JackPlanHost
{
    public bool $live = false;

    public function __construct(public JackPlanHost $plan, private array $env)
    {
    }

    public function fetch(string $url, array $plain, array $key, string $token, mixed $timeout): string
    {
        return $this->plan->fetch($url, $plain, $key, $token, $timeout);
    }

    public function now(): float
    {
        return $this->plan->now();
    }

    public function poolUsage(string $path): array
    {
        return $this->live ? jackPlanPoolUsage($path, $this->env) : $this->plan->poolUsage($path);
    }

    public function location(string $userPath): ?string
    {
        return $this->plan->location($userPath);
    }
}

// ===================================================================== what the run touches (the lib's doing half)

/** The run's files, from its environment as Python's lib reads them at import */
final class JackRunPaths
{
    public string $base;

    public string $config;

    public string $exclude;

    public string $themes;

    /** USO (2026-12-05): the items on the pool whose rest the next fill looks for on the array (JACK_PLAN_LOOK) */
    public string $look;

    /** USO (2026-12-05, review): what each item really holds, as the last fill that copied it found it (JACK_PLAN_SIZES) */
    public string $sizes;

    public string $lock;

    public string $status;

    public string $logDir;

    public string $result;

    public string $progress;

    public string $stop;

    public function __construct(array $env)
    {
        $this->base = jpNorm(($env['MEDIACACHE_DIR'] ?? '') !== '' ? $env['MEDIACACHE_DIR'] : dirname(__DIR__, 2) . '/mediacache');
        $this->config = ($env['MEDIACACHE_CONFIG'] ?? '') !== '' ? $env['MEDIACACHE_CONFIG'] : "$this->base/mediacache_settings.json";
        $this->exclude = "$this->base/mediacache_exclude.txt";
        $this->themes = "$this->base/mediacache_themes.json";
        $this->look = "$this->base/" . JACK_PLAN_LOOK;
        $this->sizes = "$this->base/" . JACK_PLAN_SIZES;
        $this->lock = "$this->base/mediacache.lock";
        $this->status = ($env['MEDIACACHE_LIVE_STATUS'] ?? '') !== '' ? $env['MEDIACACHE_LIVE_STATUS'] : "$this->base/mediacache_status.json";
        $this->logDir = "$this->base/logs";
        $this->result = (string) ($env['MEDIACACHE_RESULT'] ?? '');
        $this->progress = (string) ($env['MEDIACACHE_PROGRESS'] ?? '');
        $this->stop = (string) ($env['MEDIACACHE_STOP'] ?? '');
    }
}

/** acquire_lock(): the exclusive flock on mediacache.lock Python takes — null when another run (Python's or PHP's) holds it */
function jackRunLock(string $file, JackRunLog $log): mixed
{
    $fh = @fopen($file, 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        if ($fh !== false) {
            fclose($fh);
        }
        $log->warning("Ein anderer MediaCache-Lauf ist aktiv ($file) – Abbruch");
        return null;
    }
    ftruncate($fh, 0);
    fwrite($fh, (string) getmypid());
    fflush($fh);
    return $fh;
}

/** _exclude_sections(): [entries, theme.mp3 after THEMES_MARK]; comments and empty lines are no entries */
function jackRunExcludeSections(string $file): array
{
    if (!file_exists($file)) {
        return [[], []];
    }
    $text = @file_get_contents($file);
    if ($text === false || !mb_check_encoding($text, 'UTF-8')) {
        jpCrash('the list: not readable or no UTF-8');     // as Python's read_text(): never «an empty list» for one that can't be read
    }
    $files = $themes = [];
    $into = 'files';
    foreach (preg_split('/\r\n|\n|\r|\x0b|\x0c|\x1c|\x1d|\x1e|\x{85}|\x{2028}|\x{2029}/u', $text) ?: [] as $line) {
        $line = jpStrip($line);
        if (str_starts_with($line, '#')) {
            if (str_starts_with($line, explode(':', JACK_RUN_THEMES_MARK)[0])) {
                $into = 'themes';
            }
            continue;
        }
        if ($line !== '') {
            if ($into === 'files') {
                $files["e$line"] = $line;
            } else {
                $themes["e$line"] = $line;
            }
        }
    }
    return [$files, $themes];
}

/** read_exclude(): every entry of both sections, keyed «e<entry>» */
function jackRunReadExclude(string $file): array
{
    [$files, $themes] = jackRunExcludeSections($file);
    return $files + $themes;
}

/** write_exclude(): atomic (Smart Mover never reads half a list); the theme.mp3 in their own section at the end, after THEMES_MARK */
function jackRunWriteExclude(string $file, array $paths, array $themes = []): void
{
    $themes = array_values(array_unique(array_map('strval', $themes)));
    $set = array_flip($themes);
    $lines = jpSorted(array_values(array_filter(array_values(array_unique(array_map('strval', $paths))), fn (string $p): bool => !isset($set[$p]))));
    if ($themes) {
        $lines = array_merge($lines, [JACK_RUN_THEMES_MARK], jpSorted($themes));
    }
    writeAtomic($file, $lines ? implode("\n", $lines) . "\n" : '', 0644, 0, 0);
}

/** read_themes_state(): only in its shape ({"v": 1, "items": {…}}), else null (the first collection) */
function jackRunReadThemes(string $file): ?array
{
    $j = json_decode((string) @file_get_contents($file), true);
    return is_array($j) && ($j['v'] ?? null) === 1 && is_array($j['items'] ?? null) ? $j : null;
}

function jackRunWriteThemes(string $file, array $data): void
{
    writeAtomic($file, jackRunJson($data) . "\n", 0600, 0, 0);
}

/** JSON as Python's json.dumps(…, ensure_ascii=False) reads back: a dict stays a dict, an empty one too */
function jackRunJson(mixed $data): string
{
    return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
}

/** mkdir_like(): the missing folders of $dst with owner, group and mode of the matching folders of $src; existing ones untouched */
function jackRunMkdirLike(string $dst, string $src, JackRunLog $log): void
{
    $missing = [];
    for ($d = jpNorm($dst), $s = jpNorm($src); !file_exists($d) && $d !== jpPyParent($d); $d = jpPyParent($d), $s = jpPyParent($s)) {
        $missing[] = [$d, $s];
    }
    foreach (array_reverse($missing) as [$d, $s]) {
        if (!@mkdir($d, 0777) && !is_dir($d)) {
            throw new RuntimeException("mkdir $d failed");
        }
        $st = @stat($s);
        if ($st === false || !@chown($d, (int) $st['uid']) || !@chgrp($d, (int) $st['gid']) || !@chmod($d, $st['mode'] & 07777)) {
            $log->warning("Owner/Rechte für $d nicht übernommen (" . ($st === false ? "$s nicht lesbar" : 'chown/chmod') . ')');
        }
    }
}

/** Path.parent of an absolute or relative path («/» stays «/») */
function jpPyParent(string $path): string
{
    [$root, $parts] = jpParts($path);
    array_pop($parts);
    $p = $root . implode('/', $parts);
    return $p === '' ? '.' : $p;
}

/** copy_owner_mode() */
function jackRunCopyOwnerMode(string $dst, string $src, JackRunLog $log): void
{
    $st = @stat($src);
    if ($st === false || !@chown($dst, (int) $st['uid']) || !@chgrp($dst, (int) $st['gid']) || !@chmod($dst, $st['mode'] & 07777)) {
        $log->warning("Owner/Rechte für $dst nicht übernommen (" . ($st === false ? "$src nicht lesbar" : 'chown/chmod') . ')');
    }
}

/** remove_empty_parents(): empty folders from $path up to (not) $stopRoot; the share's folder (depth 1) always stays */
function jackRunRemoveEmptyParents(string $path, string $stopRoot, JackRunLog $log, int $minDepth = 2): void
{
    for ($p = jpNorm($path); ; $p = jpPyParent($p)) {
        $rel = jpRelative($p, $stopRoot);
        if ($rel === null) {
            return;
        }
        $depth = $rel === '' ? 0 : count(explode('/', $rel));
        clearstatcache(true, $p);
        if ($depth < $minDepth || !is_dir($p) || is_link($p)) {
            return;
        }
        $names = @scandir($p);
        if ($names === false || count($names) > 2) {
            return;     // not empty (or not readable: Python's iterdir() would end the run here — the folder simply stays)
        }
        if (!@rmdir($p)) {
            $log->warning("Leerer Ordner konnte nicht entfernt werden: $p");
            return;
        }
        $log->info("Leeren Ordner entfernt: $p");
    }
}

/** remove_empty_on_disk(): after a file that came through /mnt/user0, its folder on the disk it lay on too — no other disk read */
function jackRunRemoveEmptyOnDisk(array $cfg, string $rel, string $disk, JackRunLog $log): void
{
    if ($disk === '' || $disk === '?') {
        return;
    }
    $root = jpJoin(jpPyParent(jpNorm($cfg['array_disks_glob'])), $disk);
    jackRunRemoveEmptyParents(jpPyParent(jpJoin($root, $rel)), $root, $log);
}

/** USO «live»: a file on one disk (Unraid's /mnt/diskN beside the disks' glob) — no other disk asked */
function jackRunLiveOnDisk(array $cfg, string $disk, string $rel): string
{
    return jpJoin(jpPyParent(jpNorm($cfg['array_disks_glob'])) . "/$disk", $rel);
}

/**
 * USO «live» (round 13): the array disk a file of the fetch's set lies on — Unraid's system.LOCATION through /mnt/user, no
 * other disk asked; null unless one «diskN»
 */
function jackRunLiveDiskOf(array $cfg, string $rel): ?string
{
    [$exit, $out] = run(['getfattr', '--only-values', '-n', 'system.LOCATION', jpJoin(jpNorm($cfg['user_path']), $rel)], 10);
    $name = trim((string) $out, "\0 \n");
    return $exit === 0 && preg_match('/^disk\d{1,3}$/D', $name) ? $name : null;
}

/**
 * USO (2026-12-05): the array disks spinning right now (Unraid's disks.ini through diskAsleep(), no disk asked): their paths beside the
 * disks' glob. Locations.on_disk() looked at every disk (every /mnt/diskN/<rel>), waking the sleeping ones — gone: a file's disk is
 * what Unraid names (system.LOCATION, jackPlanDiskOf()), and where a disk can't be named only the spinning ones are looked at.
 * disks.ini unreadable: none.
 *
 * @return list<string>
 */
function jackRunAwakeDisks(array $cfg, array $env): array
{
    $awake = [];
    foreach (readCfg(($env['JACK_RUN_DISKS_INI'] ?? '') ?: JACK_RUN_DISKS_INI, true) as $section => $v) {
        if (is_array($v) && !diskAsleep($v)) {
            $awake[(string) ($v['name'] ?? $section)] = true;
        }
    }
    return array_values(array_filter(glob(jpNorm($cfg['array_disks_glob'])) ?: [], fn (string $d): bool => isset($awake[basename($d)]) && is_dir($d)));
}

/** _disk_root(): /mnt/disk3/Filme/X/x.mkv -> /mnt/disk3; through /mnt/user0 the array path */
function jackRunDiskRoot(string $src, array $cfg, string $array, bool $fromDisk): string
{
    if (!$fromDisk) {
        return $array;
    }
    $depth = count(jpPyParts($cfg['array_disks_glob']));
    [$root, $parts] = jpParts($src);
    $depth -= $root !== '' ? 1 : 0;           // Path(*src.parts[:depth]): the root is one of the parts
    if (count($parts) + ($root !== '' ? 1 : 0) <= count(jpPyParts($cfg['array_disks_glob']))) {
        return $array;
    }
    return $root . implode('/', array_slice($parts, 0, $depth));
}

/** zfs_dataset_exists() */
function jackRunZfsExists(string $name, array $env): bool
{
    [$exit, $out] = run([($env['MEDIACACHE_ZFS'] ?? '') ?: 'zfs', 'list', '-H', '-o', 'name', $name], 60);
    return $exit === 0 && trim((string) $out) === $name;
}

/**
 * ensure_share_root(): the share's folder on the pool as Unraid makes it — on ZFS the dataset <pool>/<share> (zfs create, inherited),
 * then owner and mode as /mnt/user0/<share>; only when the share may live on this pool (shareCachePool = it, shareUseCache yes/prefer/only).
 * btrfs/XFS: a folder (mkdir_like). Never a destroy or rename, never existing data touched; a dry run only says. Once per share and run.
 */
function jackRunShareRoot(array $cfg, string $cache, string $array, string $share, bool $runMode, JackRunLog $log, array &$state, array $env): bool
{
    if (array_key_exists("s$share", $state)) {
        return $state["s$share"];
    }
    $root = jpJoin($cache, $share);
    $mounts = jackPlanMounts($env);
    $pool = jackPlanMountOf($cache, $mounts);
    $fs = $pool[2] ?? '?';
    if (is_dir($root)) {
        if ($fs === 'zfs' && $pool !== null) {
            $own = jackPlanMountOf($root, $mounts);
            if ($own === null || $own[2] !== 'zfs' || rtrim($own[1], '/') !== rtrim($root, '/')) {
                $dataset = "$pool[0]/$share";
                if (jackRunZfsExists($dataset, $env)) {
                    $log->error("Dataset $dataset existiert, ist aber nicht unter $root eingehängt – Kopien landeten im Pool-Dataset statt im Share-Dataset. "
                        . "MediaCache ändert daran nichts (zfs mount prüfen), Dateien des Shares «{$share}» übersprungen");
                    return $state["s$share"] = false;
                }
                $log->warning("Share-Wurzel $root ist auf dem ZFS-Pool ein normaler Ordner im Dataset $pool[0], kein eigenes Dataset (keine eigenen "
                    . "Snapshots/Quota je Share; Unraid wandelt ihn nie um). MediaCache baut nichts um. Lösung: den Teil des Shares auf $cache leeren lassen "
                    . "(Mover bzw. MediaCache-Cleanup) und den leeren Ordner entfernen – der nächste Lauf legt dann das Dataset $pool[0]/$share an.");
            }
        }
        return $state["s$share"] = true;
    }
    if (empty($cfg['create_share_root'])) {
        $log->error("Share-Wurzel $root fehlt und create_share_root=false – Dateien des Shares «{$share}» übersprungen");
        return $state["s$share"] = false;
    }
    if (!in_array($fs, ['zfs', 'btrfs', 'xfs'], true)) {
        $log->error("Dateisystem von $cache unbekannt ($fs; Pool nicht eingehängt oder die Mounts nicht lesbar) – Share-Wurzel $root nicht angelegt, "
            . "Dateien des Shares «{$share}» übersprungen");
        return $state["s$share"] = false;
    }
    if ($fs !== 'zfs') {
        if ($runMode) {
            jackRunMkdirLike($root, jpJoin($array, $share), $log);
            $log->info("Share-Wurzel als Ordner angelegt ($fs): $root");
        } else {
            $log->info("PLAN: würde Ordner $root anlegen ($fs)");
        }
        return $state["s$share"] = true;
    }
    $poolName = jpName(jpNorm($cache));
    [$mode, $primary] = jackPlanShareMode($cfg, $share);
    if (!in_array($mode, ['yes', 'prefer', 'only'], true) || $primary !== $poolName) {
        $why = $mode === null ? 'keine Share-Konfiguration gefunden' : "shareUseCache=$mode, shareCachePool=$primary";
        $log->error("Share «{$share}» darf laut Share-Einstellung nicht auf den Pool «{$poolName}» ($why) – kein Dataset angelegt, Dateien dieses Shares "
            . "übersprungen. Share in Unraid auf Primary storage «{$poolName}» stellen oder Share aus den path_mappings nehmen.");
        return $state["s$share"] = false;
    }
    $dataset = "$pool[0]/$share";
    if (jackRunZfsExists($dataset, $env)) {
        $log->error("Dataset $dataset existiert, ist aber nicht unter $root eingehängt (Mountpoint/canmount prüfen) – MediaCache ändert daran nichts, "
            . "Dateien des Shares «{$share}» übersprungen");
        return $state["s$share"] = false;
    }
    if (!$runMode) {
        $log->info("PLAN: würde Dataset $dataset anlegen (Mountpoint $root, Owner/Rechte wie " . jpJoin($array, $share) . ')');
        return $state["s$share"] = true;
    }
    [$exit, $out, $err] = run([($env['MEDIACACHE_ZFS'] ?? '') ?: 'zfs', 'create', $dataset], 120) + [2 => ''];
    if ($exit !== 0) {
        $log->error("zfs create $dataset fehlgeschlagen: " . trim((string) ($err ?: $out)) . " – Dateien des Shares «{$share}» übersprungen");
        return $state["s$share"] = false;
    }
    clearstatcache(true, $root);
    if (!is_dir($root)) {
        $log->error("Dataset $dataset angelegt, aber nicht unter $root eingehängt (Mountpoint des Pools prüfen) – Dateien des Shares «{$share}» übersprungen");
        return $state["s$share"] = false;
    }
    jackRunCopyOwnerMode($root, jpJoin($array, $share), $log);
    $log->info("Dataset $dataset angelegt ($root), Owner/Rechte wie " . jpJoin($array, $share));
    return $state["s$share"] = true;
}

/** detect_mover_bin() */
function jackRunMoverBin(array $cfg): ?string
{
    if (jpTrue($cfg['mover_bin'] ?? '')) {
        return (string) $cfg['mover_bin'];
    }
    foreach (JACK_RUN_MOVERS as $c) {
        if (file_exists($c)) {
            return $c;
        }
    }
    return null;
}

/** unraid_mover_running(): the regular mover script at work (its pid file names a live process) */
function jackRunMoverRunning(string $pidFile = JACK_RUN_MOVER_PID): bool
{
    $pid = trim((string) @file_get_contents($pidFile));
    return ctype_digit($pid) && file_exists('/proc/' . (int) $pid);
}

/** summarize_mover_output(): each file's message from the move binary («No space left on device» …) */
function jackRunMoverMessages(string $stdout, array $paths): array
{
    $result = [];
    foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $stdout)) as $line) {
        foreach ($paths as $p) {
            if ($p !== '' && str_contains($line, $p) && !isset($result["c$p"])) {
                $msg = trim(explode($p, $line, 2)[1], " :-");
                $result["c$p"] = $msg !== '' ? $msg : trim($line);
            }
        }
    }
    return $result;
}

// ===================================================================== processes: rsync and the move binary

/** One child (rsync or Unraid's move binary) polled without blocking; its output read as it comes (stdout and stderr as one for rsync) */
final class JackRunProc
{
    /** @var resource */
    private $proc;

    private array $pipes = [];

    private string $buf = '';

    private string $err = '';

    public string $out = '';

    private ?int $exit = null;

    private string $stdin = '';

    /** a copy's sync (JackRunner::syncStart()): the signal that ends it at once (SIGKILL; 0: not a sync), hardly waited for, see kill() */
    public int $quick = 0;

    /** hrtime (ns) until which an ended sync is waited for; 0: not ended */
    private int|float $quickUntil = 0;

    /** @param ?Closure $onLine fn (string $line): void — every line as it comes (rsync's progress) */
    private function __construct(private ?Closure $onLine, public bool $move)
    {
    }

    /** $move: Unraid's move binary (it ends a SIGTERM only after the file in work, see kill()) */
    public static function start(array $cmd, ?string $stdin = null, bool $merge = true, ?Closure $onLine = null, bool $move = false): ?self
    {
        $p = new self($onLine, $move);
        $spec = [0 => $stdin === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $merge ? ['redirect', 1] : ['pipe', 'w']];
        $proc = @proc_open($cmd, $spec, $pipes, '/');
        if (!is_resource($proc)) {
            return null;
        }
        $p->proc = $proc;
        $p->pipes = $pipes;
        foreach ([1, 2] as $i) {
            if (isset($pipes[$i])) {
                stream_set_blocking($pipes[$i], false);
            }
        }
        if ($stdin !== null) {
            stream_set_blocking($pipes[0], false);
            $p->stdin = $stdin;
        }
        return $p;
    }

    /** Feeds stdin, reads what is there; true while it runs */
    public function poll(): bool
    {
        if ($this->stdin !== '' && isset($this->pipes[0])) {
            $n = @fwrite($this->pipes[0], $this->stdin);
            if ($n === false) {
                $this->stdin = '';
            } else {
                $this->stdin = (string) substr($this->stdin, $n);
            }
        }
        if ($this->stdin === '' && isset($this->pipes[0])) {
            fclose($this->pipes[0]);
            unset($this->pipes[0]);
        }
        $this->read();
        if ($this->exit === null) {
            $st = proc_get_status($this->proc);
            if (!$st['running']) {
                $this->exit = $st['signaled'] ? -$st['termsig'] : $st['exitcode'];      // killed by a signal: -N, as Python's returncode
                $this->read();
                foreach ($this->pipes as $pipe) {
                    @fclose($pipe);
                }
                $this->pipes = [];
                proc_close($this->proc);
                if ($this->buf !== '') {
                    $this->handle($this->buf);
                    $this->buf = '';
                }
            }
        }
        return $this->exit === null;
    }

    private function read(): void
    {
        foreach ([1, 2] as $i) {
            if (!isset($this->pipes[$i])) {
                continue;
            }
            while (($chunk = @fread($this->pipes[$i], 65536)) !== false && $chunk !== '') {
                if ($i === 2) {
                    $this->err .= $chunk;
                    continue;
                }
                $parts = preg_split('/[\r\n]/', $this->buf . $chunk) ?: [];
                $this->buf = (string) array_pop($parts);
                foreach ($parts as $part) {
                    $this->handle($part);
                }
            }
        }
    }

    private function handle(string $raw): void
    {
        $this->out .= $raw . "\n";
        if ($this->onLine !== null) {
            ($this->onLine)($raw);
        }
    }

    public function exit(): int
    {
        return $this->exit ?? -1;
    }

    public function stderr(): string
    {
        return $this->err;
    }

    /**
     * Ended (the array stops, an error): SIGTERM. rsync then removes its temporary file and ends at once (code 20; tried on Tower
     * 2026-11-10). Unraid's move binary writes into «<name>.partial» and renames it only when whole; on SIGTERM it brings the file in
     * work to its end and then stops (Tower 2026-11-10: «received signal 15, terminating!», the 6 GB file complete under its name, the
     * source gone) — it is given that time (JACK_RUN_MOVE_FINISH), never killed mid-file without need: a SIGKILL leaves only the
     * .partial beside, never a half file under the real name. Every wait has its deadline (hrtime): a child stuck in the kernel (a disk
     * going away) is left to init after JACK_RUN_KILL_GRACE, the run goes on. A copy's sync ($quick) has nothing to tidy and nothing
     * worth waiting for — ended, its copy counts as not confirmed and the source stays: SIGKILL at once, JACK_RUN_SYNC_KILL for it to
     * go, once — a process inside fsync takes the signal only when the fsync returns (seconds for a large film, never at a hanging
     * disk): it is left to init, nobody waits for it again. $wait false: only told to end (several at once share that second).
     */
    public function kill(bool $wait = true): void
    {
        if ($this->exit !== null || !$this->poll()) {
            return;
        }
        if ($this->quick !== 0) {
            if ($this->quickUntil === 0) {
                @proc_terminate($this->proc, $this->quick);
                $this->quickUntil = hrtime(true) + JACK_RUN_SYNC_KILL * 1_000_000_000;
            }
            while ($wait && $this->poll() && hrtime(true) < $this->quickUntil) {
                usleep(10_000);
            }
            return;
        }
        @proc_terminate($this->proc, 15);
        $until = hrtime(true) + ($this->move ? JACK_RUN_MOVE_FINISH : JACK_RUN_KILL_GRACE) * 1_000_000_000;
        while ($this->poll() && hrtime(true) < $until) {
            usleep(50_000);
        }
        if ($this->poll()) {
            @proc_terminate($this->proc, 9);
            $until = hrtime(true) + JACK_RUN_KILL_GRACE * 1_000_000_000;
            while ($this->poll() && hrtime(true) < $until) {
                usleep(50_000);
            }
        }
    }
}

// ===================================================================== MEDIACACHE_PROGRESS (mediacache_run.py `Progress`)

/** owners(): who wants a file — the first (f.user) first, then the others by their rank */
function jackRunOwners(JackPlanFile $f): array
{
    $rest = array_values(array_filter(array_map('strval', array_keys($f->ranks)), fn (string $k): bool => $k !== $f->user));
    usort($rest, fn (string $a, string $b): int => ($f->ranks[$a] <=> $f->ranks[$b]) ?: jpCmp($a, $b));
    return array_merge($f->user !== null ? [$f->user] : [], $rest);
}

/**
 * The live panel's file: only in a real run and only when MEDIACACHE_PROGRESS is set; rewritten at every file boundary (atomic). The
 * same fields as Python's, in its order: phase, back, fill, users, current/active, queue, shared, pos, recent, themes.
 */
final class JackRunProgress
{
    public array $data;

    /** @var array<string, int> person key => index in data[users] */
    private array $users = [];

    /** @var array<int, int> spl_object_id(file) => its place in the queue */
    private array $qidx = [];

    private array $passed = [];

    /** @var array<string, array> the files in work, in the order they began */
    private array $active = [];

    private int $themesWritten = 0;          // hrtime (ns)

    public function __construct(string $mode, private bool $on, private string $file)
    {
        $now = time();
        $this->data = ['v' => 1, 'mode' => $mode, 'phase' => 'plan', 'started' => $now, 'updated' => $now, 'back' => null, 'fill' => null, 'users' => [],
                       'current' => null, 'active' => [], 'queue' => null, 'shared' => [], 'pos' => 0, 'recent' => [], 'themes' => null];
        $this->write();
    }

    public function write(): void
    {
        if (!$this->on) {
            return;
        }
        $this->data['active'] = array_values($this->active);
        $this->data['current'] = $this->data['active'][0] ?? null;
        $this->data['updated'] = time();
        try {
            writeAtomic($this->file, jackRunJson($this->data) . "\n", 0600, 0, 0);
        } catch (Throwable) {
            // Python: an OSError here is passed over
        }
    }

    public function phase(string $phase): void
    {
        $b = $this->data['back'];
        if ($this->data['phase'] === 'back' && $phase !== 'back' && $b !== null && !empty($b['started']) && empty($b['ended'])) {
            $this->data['back']['ended'] = time();
        }
        $this->data['phase'] = $phase;
        $this->active = [];
        $this->write();
    }

    public function planBack(int $files, int $bytes): void
    {
        $this->data['back'] = ['files' => $files, 'bytes' => $bytes, 'done_files' => 0, 'done_bytes' => 0, 'started' => null, 'ended' => null];
    }

    /** @param list<JackPlanFile> $files in the fill's order */
    public function planFill(JackPlanner $planner, array $files): void
    {
        $todo = [];
        $once = [0, 0];
        foreach ($files as $f) {
            if (!$f->onCache) {
                $once[0]++;
                $once[1] += $f->size;
                foreach (jackRunOwners($f) as $k) {
                    $todo[$k] ??= [0, 0];
                    $todo[$k][0]++;
                    $todo[$k][1] += $f->size;
                }
            }
        }
        $this->data['fill'] = ['files' => $once[0], 'bytes' => $once[1], 'done_files' => 0, 'done_bytes' => 0, 'started' => null, 'ended' => null];
        foreach ($planner->users as $u) {
            if (isset($todo[$u->key])) {
                $this->users[$u->key] = count($this->data['users']);
                $this->data['users'][] = ['key' => $u->key, 'name' => $u->name, 'server' => implode(', ', $u->servers), 'files' => $todo[$u->key][0],
                    'bytes' => $todo[$u->key][1], 'done_files' => 0, 'done_bytes' => 0, 'started' => null, 'ended' => null];
            }
        }
        $order = array_values(array_filter($files, fn (JackPlanFile $f): bool => !$f->onCache));
        if (count($order) <= JACK_RUN_QUEUE_MAX) {
            $this->data['queue'] = [];
            $this->data['shared'] = [];
            foreach ($order as $i => $f) {
                $this->data['queue'][] = [$f->user !== null && isset($this->users[$f->user]) ? $this->users[$f->user] : -1, $f->size];
                $this->qidx[spl_object_id($f)] = $i;
                $own = jackRunOwners($f);
                if (count($own) > 1) {
                    $this->data['shared'][] = [$i, array_values(array_map(fn (string $k): int => $this->users[$k],
                        array_filter(array_slice($own, 1), fn (string $k): bool => isset($this->users[$k]))))];
                }
            }
        }
    }

    /** _entries(): the users that want the file (the first first) and the fill as a whole — as paths into data */
    private function entries(?JackPlanFile $f, string $phase = 'fill'): array
    {
        if ($f === null) {
            return $phase === 'back' && $this->data['back'] !== null ? [['back']] : [];
        }
        $out = [];
        foreach (jackRunOwners($f) as $k) {
            if (isset($this->users[$k])) {
                $out[] = ['users', $this->users[$k]];
            }
        }
        if ($this->data['fill'] !== null) {
            $out[] = ['fill'];
        }
        return $out;
    }

    private function &entry(array $path): array
    {
        if ($path[0] === 'users') {
            return $this->data['users'][$path[1]];
        }
        return $this->data[$path[0]];
    }

    private function passedFile(JackPlanFile $f, array $entries): void
    {
        $i = $this->qidx[spl_object_id($f)] ?? null;
        if ($i !== null && $this->data['queue'] !== null && !isset($this->passed[$i])) {
            $this->passed[$i] = true;
            $this->data['queue'][$i] = [-1, 0];
            if ($this->data['shared']) {
                $this->data['shared'] = array_values(array_filter($this->data['shared'], fn (array $x): bool => $x[0] !== $i));
            }
            while (isset($this->passed[$this->data['pos']])) {
                $this->data['pos']++;
            }
        }
        $now = time();
        foreach ($entries as $path) {
            $e = &$this->entry($path);
            if ($e['done_files'] >= $e['files'] && !empty($e['started']) && empty($e['ended'])) {
                $e['ended'] = $now;
            }
            unset($e);
        }
    }

    private static function key(?JackPlanFile $f, ?string $rel): string
    {
        return $f !== null ? 'f' . spl_object_id($f) : "back\0" . (string) $rel;
    }

    /** A file begins: who, what, where to; $why (a give-back over the limit): {title, ahead, who} */
    public function start(string $phase, string $rel, int $size, string $target, ?JackPlanFile $f = null, ?array $why = null): void
    {
        $now = time();
        foreach ($this->entries($f, $phase) as $path) {
            $e = &$this->entry($path);
            if (empty($e['started'])) {
                $e['started'] = $now;
            }
            unset($e);
        }
        $cur = ['phase' => $phase, 'rel' => $rel, 'size' => $size, 'target' => $target, 'user' => $f?->user, 'source' => $f?->source, 'title' => $f?->title, 'since' => $now];
        if ($f !== null) {
            $cur['users'] = jackRunOwners($f);
            if (isset($this->qidx[spl_object_id($f)])) {
                $cur['q'] = $this->qidx[spl_object_id($f)];
            }
        }
        if ($why !== null) {
            $cur['why'] = $why;
        }
        $this->active[self::key($f, $rel)] = $cur;
        $this->write();
    }

    /** _take(): the entry of the file in work — without a rel on the way back the first there */
    private function take(?JackPlanFile $f, ?string $rel): ?array
    {
        if ($f !== null || $rel !== null) {
            $k = self::key($f, $rel);
            $cur = $this->active[$k] ?? null;
            unset($this->active[$k]);
            return $cur;
        }
        foreach ($this->active as $k => $cur) {
            if (($cur['phase'] ?? null) === 'back') {
                unset($this->active[$k]);
                return $cur;
            }
        }
        return null;
    }

    /** A file arrived (back on the array, or $f: on the pool) */
    public function done(int $size, ?JackPlanFile $f = null, ?string $rel = null): void
    {
        $entries = $f !== null ? $this->entries($f) : ($this->data['back'] !== null ? [['back']] : []);
        foreach ($entries as $path) {
            $e = &$this->entry($path);
            $e['done_files']++;
            $e['done_bytes'] += $size;
            unset($e);
        }
        $cur = $this->take($f, $rel);
        if ($cur !== null) {
            $back = ($cur['phase'] ?? null) === 'back';
            $this->data['recent'][] = ['name' => $cur['rel'], 'bytes' => $size, 'from' => $back ? 'cache' : 'array', 'to' => $back ? 'array' : 'cache'];
            $this->data['recent'] = array_slice($this->data['recent'], -JACK_RUN_RECENT_MAX);
        }
        if ($f !== null) {
            $this->passedFile($f, $entries);
        }
        $this->write();
    }

    /**
     * USO (2026-12-05): an item's planned lines (by what is remembered of it, or its server's size) turned into the files the fill found
     * for it — they take their place: their count and bytes become theirs; the first line's place in the queue the biggest one's, with
     * all their bytes (the other lines' places pass; the other files have no place of their own: counted when done, as any file without one)
     *
     * @param list<JackPlanFile> $planned
     * @param list<JackPlanFile> $members
     */
    public function expand(array $planned, array $members): void
    {
        if (!$members) {
            foreach ($planned as $p) {
                $this->drop($p, false);
            }
            return;
        }
        $bytes = array_sum(array_map(fn (JackPlanFile $x): int => $x->size, $members));
        $was = array_sum(array_map(fn (JackPlanFile $x): int => $x->size, $planned));
        foreach ($this->entries($planned[0]) as $path) {
            $e = &$this->entry($path);
            $e['files'] = max($e['done_files'], $e['files'] + count($members) - count($planned));
            $e['bytes'] = max($e['done_bytes'], $e['bytes'] + $bytes - $was);
            unset($e);
        }
        $slot = null;
        foreach ($planned as $p) {
            $i = $this->qidx[spl_object_id($p)] ?? null;
            if ($i !== null && ($slot === null || $i < $slot)) {
                $slot = $i;
            }
        }
        foreach ($planned as $p) {
            $i = $this->qidx[spl_object_id($p)] ?? null;
            if ($i !== null && $i !== $slot) {
                $this->passedFile($p, []);
            }
            unset($this->qidx[spl_object_id($p)]);
        }
        if ($slot !== null) {
            $big = $members[0];
            foreach ($members as $x) {
                $big = $x->size > $big->size ? $x : $big;
            }
            $this->qidx[spl_object_id($big)] = $slot;
            if ($this->data['queue'] !== null && !isset($this->passed[$slot])) {
                $this->data['queue'][$slot][1] = $bytes;
            }
        }
    }

    /** USO (2026-12-05): files the fill found beyond the plan (the rest of an item on the pool, JACK_PLAN_LOOK): planned from now on */
    public function more(array $members): void
    {
        foreach ($members as $x) {
            foreach ($this->entries($x) as $path) {
                $e = &$this->entry($path);
                $e['files']++;
                $e['bytes'] += $x->size;
                unset($e);
            }
        }
    }

    /** A planned file drops out (skipped or failed): no longer planned */
    public function drop(JackPlanFile $f, bool $write = true): void
    {
        $entries = $this->entries($f);
        foreach ($entries as $path) {
            $e = &$this->entry($path);
            $e['files'] = max($e['done_files'], $e['files'] - 1);
            $e['bytes'] = max($e['done_bytes'], $e['bytes'] - $f->size);
            unset($e);
        }
        $this->passedFile($f, $entries);
        unset($this->active[self::key($f, null)]);
        if ($write) {
            $this->write();
        }
    }

    public function planThemes(int $titles): void
    {
        $this->data['themes'] = ['titles' => $titles, 'looked' => 0, 'files' => 0, 'bytes' => 0, 'done_files' => 0, 'done_bytes' => 0, 'started' => time(), 'ended' => null];
        $this->write();
    }

    /** A title looked at; $found: its theme.mp3 lies on the array and is fetched. Written once a second at most */
    public function themeLooked(?int $found = null, bool $force = false): void
    {
        if ($this->data['themes'] === null) {
            return;
        }
        $this->data['themes']['looked']++;
        if ($found !== null) {
            $this->data['themes']['files']++;
            $this->data['themes']['bytes'] += $found;
        }
        if ($force || hrtime(true) - $this->themesWritten >= 1_000_000_000) {
            $this->themesWritten = hrtime(true);
            $this->write();
        }
    }

    public function themeStart(string $rel, int $size, string $target): void
    {
        $this->active["themes\0$rel"] = ['phase' => 'themes', 'rel' => $rel, 'size' => $size, 'target' => $target, 'user' => null, 'source' => null, 'title' => null, 'since' => time()];
        $this->write();
    }

    public function themeDone(string $rel, int $size, bool $ok): void
    {
        $cur = $this->active["themes\0$rel"] ?? null;
        unset($this->active["themes\0$rel"]);
        if ($this->data['themes'] !== null) {
            if ($ok) {
                $this->data['themes']['done_files']++;
                $this->data['themes']['done_bytes'] += $size;
            } else {
                $this->data['themes']['files'] = max($this->data['themes']['done_files'], $this->data['themes']['files'] - 1);
                $this->data['themes']['bytes'] = max($this->data['themes']['done_bytes'], $this->data['themes']['bytes'] - $size);
            }
        }
        if ($ok && $cur !== null) {
            $this->data['recent'][] = ['name' => $cur['rel'], 'bytes' => $size, 'from' => 'array', 'to' => 'cache'];
            $this->data['recent'] = array_slice($this->data['recent'], -JACK_RUN_RECENT_MAX);
        }
        $this->write();
    }

    public function themesEnd(): void
    {
        if ($this->data['themes'] !== null && empty($this->data['themes']['ended'])) {
            $this->data['themes']['ended'] = time();
        }
        $this->write();
    }

    /** A file of the way back stays on the pool (a duplicate, an error, a stop): no longer planned */
    public function dropBack(int $size, ?string $rel = null): void
    {
        if ($this->data['back'] !== null) {
            $this->data['back']['files'] = max($this->data['back']['done_files'], $this->data['back']['files'] - 1);
            $this->data['back']['bytes'] = max($this->data['back']['done_bytes'], $this->data['back']['bytes'] - $size);
        }
        $this->take(null, $rel);
    }
}

// ===================================================================== the live status (mediacache_lib.py `Status`; the office never reads it)

final class JackRunStatus
{
    public array $data;

    private bool $dirty = true;

    /** hrtime (ns) of the last log line and the last write: the throttles on the monotonic clock */
    private int $lastLog;

    private int $lastWrite = 0;

    public function __construct(string $mode, private JackRunLog $log, private bool $enabled, private int $logInterval, private string $file)
    {
        $now = microtime(true);
        $this->lastLog = hrtime(true);
        $this->data = ['pid' => getmypid(), 'version' => JACK_RUN_SOURCE, 'mode' => $mode, 'state' => 'läuft', 'started' => $now, 'updated' => $now, 'phase' => 'Start',
                       'phase_started' => $now, 'files_total' => 0, 'bytes_total' => 0, 'files_done' => 0, 'files_failed' => 0, 'bytes_done' => 0, 'jobs' => [], 'recent' => []];
        if ($enabled) {
            $this->write();
        }
    }

    public function phase(string $name, int $files = 0, int $size = 0): void
    {
        $now = microtime(true);
        $this->data = ['phase' => $name, 'phase_started' => $now, 'files_total' => $files, 'bytes_total' => $size, 'files_done' => 0, 'files_failed' => 0,
                       'bytes_done' => 0, 'jobs' => []] + $this->data;
        $this->dirty = true;
        $this->lastLog = hrtime(true);
    }

    public function jobStart(string $key, string $rel, string $disk, int $size, int $index): void
    {
        $this->data['jobs'][$key] = ['rel' => $rel, 'disk' => $disk, 'size' => $size, 'done' => 0, 'speed' => '', 'eta' => '', 'started' => microtime(true), 'index' => $index];
        $this->dirty = true;
    }

    public function jobProgress(string $key, int $done, string $speed = '', string $eta = ''): void
    {
        if (isset($this->data['jobs'][$key])) {
            $j = &$this->data['jobs'][$key];
            $j['done'] = $j['size'] ? min($done, $j['size']) : $done;
            $j['speed'] = $speed;
            $j['eta'] = $eta;
            unset($j);
            $this->dirty = true;
        }
    }

    public function jobEnd(string $key, bool $ok): void
    {
        $job = $this->data['jobs'][$key] ?? null;
        if ($job === null) {
            return;
        }
        unset($this->data['jobs'][$key]);
        if ($ok) {
            $this->data['files_done']++;
            $this->data['bytes_done'] += $job['size'];
        } else {
            $this->data['files_failed']++;
        }
        array_unshift($this->data['recent'], ['rel' => $job['rel'], 'disk' => $job['disk'], 'size' => $job['size'], 'ok' => $ok,
            'seconds' => round(microtime(true) - $job['started'], 1)]);
        $this->data['recent'] = array_slice($this->data['recent'], 0, 10);
        $this->dirty = true;
    }

    /** The ticker's work (Python: a thread every 2 s): the file when changed, a progress line every status_log_interval while copying */
    public function tick(): void
    {
        $now = hrtime(true);
        if ($now - $this->lastWrite >= 2_000_000_000) {
            if ($this->dirty && $this->enabled) {
                $this->write();
            }
            if ($this->logInterval && $this->data['jobs'] && $now - $this->lastLog >= $this->logInterval * 1_000_000_000) {
                $this->lastLog = $now;
                $this->log->info($this->summary());
            }
        }
    }

    public function finish(string $state = 'fertig'): void
    {
        $this->data['state'] = $state;
        $this->data['phase'] = 'Ende';
        $this->data['jobs'] = [];
        $this->data['finished'] = microtime(true);
        if ($this->enabled) {
            $this->write();
        }
    }

    public function summary(): string
    {
        $d = $this->data;
        $done = $d['bytes_done'] + array_sum(array_map(fn (array $j): int => (int) $j['done'], $d['jobs']));
        $pct = $d['bytes_total'] ? sprintf(' (%.0f %%)', $done / $d['bytes_total'] * 100) : '';
        $elapsed = microtime(true) - $d['phase_started'];
        $rate = $elapsed > 0 ? $done / $elapsed : 0;
        $eta = '';
        if ($rate > 0 && $d['bytes_total'] > $done) {
            $s = (int) max(0, ($d['bytes_total'] - $done) / $rate);
            $eta = sprintf(', Rest ca. %d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
        }
        $active = implode(', ', array_map(fn (array $j): string => $j['disk'] . ': ' . jpName($j['rel']) . ' ' . ($j['size'] ? intdiv($j['done'] * 100, $j['size']) : 0) . ' %', $d['jobs']));
        return "Fortschritt {$d['phase']}: {$d['files_done']}/{$d['files_total']} Dateien, " . jpHuman($done) . ' von ' . jpHuman($d['bytes_total']) . $pct . ', '
            . jpHuman($rate) . '/s' . $eta . ($d['files_failed'] ? ", {$d['files_failed']} Fehler" : '') . ($active !== '' ? ' | aktiv (' . count($d['jobs']) . "): $active" : '');
    }

    private function write(): void
    {
        $this->lastWrite = hrtime(true);
        $this->data['updated'] = microtime(true);
        $this->dirty = false;
        try {
            $data = $this->data;
            $data['jobs'] = (object) $data['jobs'];
            writeAtomic($this->file, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT), 0644, 0, 0);
        } catch (Throwable) {
            // Python: debug only
        }
    }
}

// ===================================================================== theme.mp3 stays on the pool (mediacache_run.py `Themes`)

/** theme_time(): DateCreated (ISO 8601, UTC) or addedAt (Plex: seconds) as Unix time; null when it can't be read */
function jackRunThemeTime(mixed $v): ?int
{
    if (is_bool($v)) {
        return null;
    }
    if (is_int($v) || is_float($v)) {
        return $v > 0 ? (int) $v : null;
    }
    if (is_string($v) && strlen($v) >= 19) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', substr($v, 0, 19), new DateTimeZone('UTC'));
        $e = DateTimeImmutable::getLastErrors();
        return $d !== false && ($e === false || ($e['warning_count'] === 0 && $e['error_count'] === 0)) ? $d->getTimestamp() : null;
    }
    return null;
}

/** Path.suffix: from the last dot of the name (not a leading one, not a trailing one) */
function jackRunSuffix(string $rel): string
{
    $name = jpName($rel);
    $i = strrpos($name, '.');
    return $i !== false && $i > 0 && $i < strlen($name) - 1 ? substr($name, $i) : '';
}

/** theme_disk(): the disk a theme.mp3 lies on — Unraid's system.LOCATION through /mnt/user (no other disk asked); not named: '?' (USO 2026-12-05: no look at every disk) */
function jackRunThemeDisk(array $cfg, JackPlanHost $host, string $rel): string
{
    return jackPlanDiskOf($cfg, $rel, $host) ?? '?';
}

final class JackRunThemes
{
    public bool $on;

    public array $state;

    public array $items;

    public bool $first;

    /** @var array<string, true> the pool paths of the theme.mp3 that lie on the pool now (the list's section) */
    public array $paths = [];

    public array $result;

    public function __construct(private JackRunner $r)
    {
        $this->on = ($r->cfg['themes'] ?? false) === true;
        $this->state = $this->on ? (jackRunReadThemes($r->paths->themes) ?? []) : [];
        $this->items = is_array($this->state['items'] ?? null) ? $this->state['items'] : [];
        $this->first = empty($this->state['done']);
        $this->result = ['on' => $this->on];
    }

    /** _entry(): an entry of the state only in its shape, else null (looked at anew) */
    private static function entry(mixed $v): ?array
    {
        return is_array($v) && array_is_list($v) && count($v) === 5 && is_string($v[0]) && is_string($v[1]) && is_string($v[2])
            && in_array($v[2], ['pool', 'none', 'flat', 'wait', 'miss'], true) && is_int($v[3]) && is_int($v[4]) ? $v : null;
    }

    /** _folder(): [path rel, folder rel, flat] of an item — null: not mapped (or deliberately not cached). $look false: no disk looked at */
    private function folder(JackPlanLocations $loc, array $item, bool $look): ?array
    {
        $raw = $item['Path'] ?? '';
        $rel = is_string($raw) && $raw !== '' ? $loc->relFromDocker($raw) : null;
        if ($rel === null || $rel === '') {
            return null;
        }
        if (($item['Type'] ?? null) === 'Series') {
            return [$rel, $rel, false];
        }
        if (in_array(strtolower(jackRunSuffix($rel)), JACK_RUN_VIDEO_EXT, true)) {
            return [$rel, jpParent($rel), $loc->isLibraryRoot(jpParent($rel))];
        }
        if (!$look) {
            return [$rel, jpParent($rel), false];
        }
        $folder = is_dir($loc->onCache($rel)) || is_dir($loc->onArray($rel)) ? $rel : jpParent($rel);
        return [$rel, $folder, $folder !== $rel && $loc->isLibraryRoot($folder)];
    }

    /**
     * What becomes of an item this run, from the state and the server's word `$has` (the item's `Theme`: true, false, null — it
     * can't say). `due`: its folder is looked at (the pool first, then the array) and a theme there fetched; `none`: «no theme»
     * without a look at any disk; `keep`: the entry stays; `net`: looked at only on a disk spinning anyway (the safety net).
     *  - not known, another path, waiting: due — unless the server says it has none
     *  - on the pool (still there): keep, whatever the server says; gone from the pool: as not known
     *  - none, miss (the server named one, none lay where it is looked for): the server says one → due (a «none» from before),
     *    a «miss» only when the title is newer than its look, else net; says none → none; can't say → newer: due, else net
     *  - flat (in the library's root, never looked at): keep — newer: due
     */
    private static function decide(string $rel, ?int $dc, JackPlanLocations $loc, ?array $prev, ?bool $has): string
    {
        $newer = $prev !== null && $dc !== null && $dc > $prev[3];
        if ($prev === null || $prev[0] !== $rel || $prev[2] === 'wait'
                || ($prev[2] === 'pool' && !is_file($loc->onCache(jpJoin($prev[1], JACK_RUN_THEME))))) {
            return $has === false ? 'none' : 'due';
        }
        return match ($prev[2]) {
            'pool' => 'keep',
            'flat' => $newer && $has !== false ? 'due' : 'keep',
            default => match (true) {
                $has === false => 'none',
                $has === true && $prev[2] === 'none', $newer => 'due',
                default => 'net',
            },
        };
    }

    /** @var ?list<string> the array disks' paths spinning right now (Unraid's disks.ini, no disk asked); read once a run */
    private ?array $spinning = null;

    /**
     * The safety net, only where the server can't say: is the theme.mp3 on an array disk that spins anyway right now? Only those
     * disks are asked (never one asleep, never through /mnt/user0); disks.ini unreadable: none spins.
     */
    private function onSpinningDisk(string $trel): bool
    {
        $this->spinning ??= jackRunAwakeDisks($this->r->cfg, $this->r->env);
        foreach ($this->spinning as $d) {
            if (is_file(jpJoin($d, $trel))) {
                return true;
            }
        }
        return false;
    }

    /** scan(): the items of every server (their database only) — what must be looked at; what stays as it is into the state at once */
    public function scan(): array
    {
        $due = $failed = $seen = $keep = [];
        $cfg = $this->r->cfg;
        foreach ($cfg['instances'] as $inst) {
            $name = jpStr($inst['servername']);
            $api = JackPlanServer::forInstance($inst, $cfg['api_timeout'], $this->r->liveHost(), $this->r->plexTv);
            $loc = new JackPlanLocations($cfg, $inst['_mappings'], $inst['_skip']);
            try {
                $items = $api->libraryItems();
            } catch (JackPlanApiError $e) {
                $this->r->log->error("[$name] Filme und Serien nicht abrufbar (theme.mp3): {$e->getMessage()} – ihr Stand bleibt");
                $failed[] = $name;
                foreach ($this->items as $k => $v) {
                    if (str_starts_with((string) $k, "$name|")) {
                        $keep[(string) $k] = $v;
                    }
                }
                continue;
            }
            foreach ($items as $item) {
                $key = "$name|" . jpStr($item['Id'] ?? '');
                if (!jpTrue($item['Id'] ?? '') || isset($seen[$key]) || ($item['LocationType'] ?? null) === 'Virtual') {
                    continue;
                }
                $seen[$key] = true;
                $prev = self::entry($this->items[$key] ?? null);
                $dc = jackRunThemeTime($item['DateCreated'] ?? null);
                $has = is_bool($item['Theme'] ?? null) ? $item['Theme'] : null;
                if (!jpTrue($item['Path'] ?? '') && ($item['Type'] ?? null) === 'Series') {
                    // Plex: a series' folder only when it is needed (one question per series)
                    $what = $prev !== null ? self::decide($prev[0], $dc, $loc, $prev, $has) : 'due';
                    if ($what !== 'due') {
                        $keep[$key] = $what === 'none' ? [$prev[0], $prev[1], 'none', $prev[2] === 'none' ? $prev[3] : time(), 0] : $prev;
                        if ($what === 'net') {
                            $due[] = [$key, $loc, $item + ['Path' => ''], $prev[0], $prev, $dc, true];
                        }
                        continue;
                    }
                    try {
                        $item['Path'] = $api->themeFolder($item);
                    } catch (JackPlanApiError $e) {
                        $this->r->log->warning("[$name] Ordner der Serie " . jpStr($item['Id'] ?? '') . " nicht abrufbar: {$e->getMessage()}");
                        continue;
                    }
                }
                $got = $this->folder($loc, $item, false);
                if ($got === null) {
                    continue;
                }
                $rel = $got[0];
                if ($got[2]) {                      // flat in the library's folder (by its extension): no look
                    $keep[$key] = $prev !== null && $prev[0] === $rel ? $prev : [$rel, $got[1], 'flat', time(), 0];
                    continue;
                }
                $what = self::decide($rel, $dc, $loc, $prev, $has);
                if ($what === 'due') {
                    $due[] = [$key, $loc, $item, $rel, $prev, $dc, false];
                } elseif ($what === 'none') {           // the server says it has none: no disk looked at, however long ago
                    $keep[$key] = $prev !== null && $prev[0] === $rel && $prev[2] === 'none' ? $prev : [$rel, $got[1], 'none', time(), 0];
                } else {
                    $keep[$key] = $prev;
                    if ($what === 'net') {              // looked at in the real run, and only on a disk spinning anyway
                        $due[] = [$key, $loc, $item, $rel, $prev, $dc, true];
                    }
                }
            }
        }
        $this->items = $keep;
        return [$due, $failed];
    }

    /**
     * [theme.mp3 the server named that aren't on the pool, the other folders due, the shares of each] — each folder once (two
     * servers on one library), by its path without a look; the safety net's not counted
     */
    private function tally(array $due): array
    {
        $named = $other = $nShares = $oShares = [];
        foreach ($due as [, $loc, $item, $rel, , , $net]) {
            if ($net) {
                continue;
            }
            $folder = $this->folder($loc, $item, false)[1] ?? $rel;
            if (($item['Theme'] ?? null) === true) {
                if (!is_file($loc->onCache(jpJoin($folder, JACK_RUN_THEME)))) {
                    $named[$folder] = true;
                    $nShares[explode('/', $rel)[0]] = true;
                }
            } elseif (!isset($other[$folder])) {
                $other[$folder] = true;
                $oShares[explode('/', $rel)[0]] = true;
            }
        }
        $sorted = fn (array $a): array => jpSorted(array_map('strval', array_keys($a)));
        return [count($named), count(array_diff_key($other, $named)), $sorted($oShares), $sorted($nShares)];
    }

    /**
     * plan(): what the next real run would look at (dry run, report) — no disk, no state written. `to_look` the titles due,
     * `named` of them the ones the server says have a theme (their theme.mp3 is fetched: that reads the disk it lies on);
     * the others' folders are read (`first`: every title's — a server that can't say).
     */
    public function plan(array $due): void
    {
        [$named, $other, $shares, $nShares] = $this->tally($due);
        $this->result += ['first' => $this->first, 'to_look' => $other, 'shares' => $shares, 'named' => $named, 'named_shares' => $nShares,
                          'on_pool' => $this->state['on_pool'] ?? ['files' => 0, 'bytes' => 0]];
        $this->said($named, $other, $shares, $nShares, 'der nächste scharfe Lauf');
    }

    /** The run's plain words (the log) on what it looks at: the named ones fetched, the others' folders read */
    private function said(int $named, int $other, array $shares, array $nShares, string $who): void
    {
        if ($named) {
            $this->r->log->info("theme.mp3: der Medienserver nennt $named theme.mp3, die noch nicht auf dem Pool liegen (" . implode(', ', $nShares)
                . ") – $who holt sie, das weckt jede Disk, auf der eines davon liegt, einmal");
        }
        if ($other) {
            $this->r->log->info("theme.mp3: $who schaut in die Ordner von $other Titeln, zu denen der Medienserver nichts sagt"
                . ($this->first ? ' – zum ersten Mal: jeder Ordner wird einmal gelesen (weckt jede Disk dieser Shares einmal)' : '') . ' (' . implode(', ', $shares) . ')');
        }
    }

    /** collect(): the real run — look, then fetch; the state and $paths after it */
    public function collect(array $due, array $failed): void
    {
        $r = $this->r;
        $now = time();
        $looks = $fetch = $keys = [];
        $looked = $stopped = 0;
        $minFree = (float) $r->cfg['min_free_percent'];
        $floor = min($minFree, JACK_RUN_THEME_FLOOR);
        // the pool below the emergency floor already, before any look (2026-12-05): whatever the array holds would only wait —
        // no disk is read for it (the titles waiting were looked at again every run, reading the array for nothing)
        $freeNow = jackPlanFreeAfter(jpNorm($r->cfg['cache_path']), 0, 0, $r->host);
        $full = $freeNow < $floor;
        // the safety net first: a title the server can't speak for, looked at only on a disk spinning anyway — not there: as it was
        $due = array_values(array_filter($due, fn (array $d): bool => !($d[6] ?? false) || (!$full && $this->onSpinningDisk(jpJoin($d[4][1], JACK_RUN_THEME)))));
        $held = 0;
        if ($full) {
            $held = $this->holdWhileFull($due, $now);
            $r->log->warning(sprintf('theme.mp3: der Pool hat nur noch %.1f %% frei (Notreserve %s %%) – keine Disk angeschaut, %d theme.mp3 warten weiter auf Platz',
                $freeNow, jpFloatG($floor), $held));
        } else {
            [$named, $other, $shares, $nShares] = $this->tally($due);
            $netFound = count(array_filter($due, fn (array $d): bool => $d[6]));
            $this->said($named, $other, $shares, $nShares, 'dieser Lauf');
            if ($netFound) {
                $r->log->info("theme.mp3: $netFound theme.mp3 auf einer Disk gefunden, die ohnehin läuft (der Medienserver sagt dazu nichts)");
            }
        }
        $r->progress->planThemes(count($due));
        $r->status->phase('theme.mp3 (Array -> Cache)', count($due), 0);
        usort($due, fn (array $a, array $b): int => jpCmp($a[3], $b[3]));
        foreach ($full ? [] : $due as [$key, $loc, $item, , $prev, , $net]) {
            if ($r->halt()) {
                $stopped = count($due) - $looked;
                break;
            }
            [$rel, $folder, $flat] = $net ? [$prev[0], $prev[1], false] : $this->folder($loc, $item, true);
            $looked++;
            if ($flat) {
                $this->items[$key] = [$rel, $folder, 'flat', $now, 0];
                $r->progress->themeLooked();
                continue;
            }
            $trel = jpJoin($folder, JACK_RUN_THEME);
            if (!isset($looks["t$trel"])) {
                $cacheP = $loc->onCache($trel);
                if (is_file($cacheP)) {                  // on the pool already: the array is not looked at
                    $looks["t$trel"] = ['pool', (int) @filesize($cacheP)];
                    $this->paths[$cacheP] = true;
                } else {
                    $src = $loc->onArray($trel);
                    $size = is_file($src) ? @filesize($src) : false;
                    $looks["t$trel"] = $size !== false ? ['wait', (int) $size] : ['none', 0];
                    if ($looks["t$trel"][0] === 'wait') {
                        $fetch["t$trel"] = [$loc, $looks["t$trel"][1]];
                    }
                }
                $r->progress->themeLooked($looks["t$trel"][0] === 'wait' ? $looks["t$trel"][1] : null);
            } else {
                $r->progress->themeLooked();
            }
            [$t, $size] = $looks["t$trel"];
            // the server named one, but none lies where it is looked for (a theme-music folder …): «miss» — not looked at again
            // every run (only when the title is newer, or on a disk spinning anyway)
            $this->items[$key] = [$rel, $folder, $t === 'none' && ($item['Theme'] ?? null) === true ? 'miss' : $t, $now, $size];
            $keys["t$trel"][] = $key;
        }
        $r->progress->write();
        $fetched = $fetchedBytes = $failedN = $waiting = $atFloor = 0;
        $disks = $roots = [];
        uksort($fetch, fn (string $a, string $b): int => jpCmp($a, $b));
        foreach ($fetch as $k => [$loc, $size]) {
            $trel = substr($k, 1);
            if (!mb_check_encoding($trel, 'UTF-8')) {
                $r->log->warning('[theme.mp3 bleibt: Ordnername kein UTF-8] ' . mb_scrub($trel, 'UTF-8'));
                $r->progress->themeDone($trel, $size, false);
                $failedN++;
                continue;
            }
            if ($r->halt()) {
                $r->progress->themeDone($trel, $size, false);
                $waiting++;
                continue;
            }
            [$ok, $disk] = $this->fetchOne($loc, $trel, $size, $roots, $floor);
            if ($ok === true) {
                $fetched++;
                $fetchedBytes += $size;
                if ($disk !== null && $disk !== '?') {
                    $disks[$disk] = true;
                }
                foreach ($keys[$k] ?? [] as $key) {
                    $this->items[$key][2] = 'pool';
                }
            } elseif ($ok === null) {
                $waiting++;
                $atFloor += $disk === 'floor' ? 1 : 0;
            } else {
                $failedN++;
            }
        }
        $r->progress->themesEnd();
        // nothing looked at while the pool is that full: the first collection isn't done by it
        $done = !$stopped && !$r->stopped && !$full;
        $onPool = $this->onPool();
        $state = ['v' => 1, 'first' => jpTrue($this->state['first'] ?? null) ? $this->state['first'] : $now, 'done' => !empty($this->state['done']) || ($done && !$failed),
                  'collected' => $done ? $now : ($this->state['collected'] ?? null), 'items' => (object) $this->items, 'on_pool' => $onPool];
        jackRunWriteThemes($r->paths->themes, $state);
        $disks = jpSorted(array_map('strval', array_keys($disks)));
        // `floor`: the theme.mp3 that wait because the pool is at the emergency floor (2026-12-05: Jack Streamer's job tells it
        // once, jackThemesFloorTell()) — the share root's waits and a stop's are in `waiting` only
        $this->result = array_merge($this->result, ['first' => $this->first, 'to_look' => count($due), 'looked' => $looked, 'fetched' => $fetched,
            'fetched_bytes' => $fetchedBytes, 'disks' => $disks, 'waiting' => $waiting + $held, 'failed' => $failedN, 'servers_failed' => $failed, 'on_pool' => $onPool,
            'stopped' => (bool) ($stopped || $r->stopped), 'floor' => $atFloor + $held, 'floor_percent' => $floor]);
        $r->log->info("theme.mp3: $looked von " . count($due) . " Titeln angeschaut, $fetched geholt (" . jpHuman($fetchedBytes) . ')'
            . ($disks ? ' von ' . count($disks) . ' Disk(s): ' . implode(', ', $disks) : '') . " – auf dem Cache: {$onPool['files']} (" . jpHuman($onPool['bytes']) . ')');
    }

    /**
     * The pool below the floor before any look (2026-12-05): no disk read. A title known to wait keeps its «wait» (the pool looked
     * at, nothing else: its theme.mp3 there meanwhile is «pool»), so the next run with room fetches it; any other title due stays as
     * it was (one not known, or gone from the pool: left out — the next run looks at it). Returns how many theme.mp3 wait (each once):
     * the known waiting ones and those the media server names (`Theme` true) that aren't on the pool — no disk read for them either
     * (test3, 2026-12-05: the switch turned on with the pool already that full counted none, so nothing was told).
     */
    private function holdWhileFull(array $due, int $now): int
    {
        $waiting = [];
        foreach ($due as [$key, $loc, $item, $rel, $prev]) {
            if ($prev !== null && $prev[0] === $rel && $prev[2] === 'wait') {
                $cacheP = $loc->onCache(jpJoin($prev[1], JACK_RUN_THEME));
                if (is_file($cacheP)) {
                    $this->items[$key] = [$rel, $prev[1], 'pool', $now, (int) @filesize($cacheP)];
                    $this->paths[$cacheP] = true;
                } else {
                    $this->items[$key] = $prev;
                    $waiting[$cacheP] = true;
                }
                continue;
            }
            if ($prev !== null && $prev[2] !== 'pool') {
                $this->items[$key] = $prev;
            }
            if (($item['Theme'] ?? null) === true && ($folder = $this->folder($loc, $item, false)) !== null && !$folder[2]) {
                $cacheP = $loc->onCache(jpJoin($folder[1], JACK_RUN_THEME));
                if (!is_file($cacheP)) {
                    $waiting[$cacheP] = true;
                }
            }
        }
        return count($waiting);
    }

    /**
     * fetch_one(): a theme.mp3 Array -> Cache the fill's way — [true, disk] fetched, [null, 'floor'] waits (the pool at the
     * emergency floor), [null, null] waits (the share root, the array stopping), [false] an error. $floor: the free space (%) it
     * leaves at least — min(min_free_percent, JACK_RUN_THEME_FLOOR), never the pool's limit X (2026-12-05)
     */
    private function fetchOne(JackPlanLocations $loc, string $trel, int $size, array &$roots, float $floor): array
    {
        $r = $this->r;
        $src = $loc->onArray($trel);
        $dst = $loc->onCache($trel);
        $share = explode('/', $trel)[0];
        if (!jackRunShareRoot($r->cfg, $loc->cache, $loc->array, $share, true, $r->log, $roots, $r->env)) {
            $r->log->warning("[theme.mp3 WARTET: Share-Wurzel] $trel");
            $r->progress->themeDone($trel, $size, false);
            return [null, null];
        }
        $after = jackPlanFreeAfter($loc->cache, $size, 0, $r->host);
        if (is_dir(jpJoin($loc->cache, $share))) {
            $after = min($after, jackPlanFreeAfter(jpJoin($loc->cache, $share), $size, 0, $r->host));
        }
        if ($after < $floor) {
            $r->log->warning(sprintf('[theme.mp3 WARTET: Pool fast voll] %s – danach nur %.1f %% frei, Notreserve %s %%', $trel, $after, jpFloatG($floor)));
            $r->progress->themeDone($trel, $size, false);
            return [null, 'floor'];
        }
        $disk = jackRunThemeDisk($r->cfg, $r->host, $trel);
        try {
            jackRunMkdirLike(jpPyParent($dst), jpPyParent($src), $r->log);
        } catch (RuntimeException $e) {
            $r->log->error("Ordner nicht angelegt: {$e->getMessage()}");
            $r->progress->themeDone($trel, $size, false);
            return [false, null];
        }
        $r->progress->themeStart($trel, $size, $dst);
        $r->log->info(sprintf('[theme.mp3 -> CACHE] %-7s %10s  %s', $disk, jpHuman($size), $trel));
        $was = $r->seen($src);
        [$rc, $out] = $r->rsyncCopyBlocking($r->rsyncCmd($src, $dst), $dst, $trel);
        $copy = $r->seen($dst);
        if ($rc !== 0 && $r->arrayStop) {
            clearstatcache();
            if (is_file($dst) && is_file($src) && @filesize($dst) === @filesize($src)) {     // ended after rsync had put it under its name
                $this->drop($dst, $src, $trel, $was, $copy);
            }
            $r->log->warning("theme.mp3 beim Stoppen des Arrays nicht geholt, bleibt auf dem Array: $trel");
            $r->progress->themeDone($trel, $size, false);
            return [null, null];
        }
        if ($rc !== 0) {
            $r->log->error(jackRunVanished($rc, $out) ? JACK_RUN_VANISHED_SAID . $trel : "rsync-Fehler (Code $rc) bei $trel: " . trim($out));
            $r->progress->themeDone($trel, $size, false);
            return [false, null];
        }
        clearstatcache();
        $a = @filesize($dst);
        $b = @filesize($src);
        if ($a === false || $b === false || $a !== $b) {
            $r->log->error("Grösse stimmt nicht überein nach rsync, Quelle bleibt: $trel");
            $r->progress->themeDone($trel, $size, false);
            return [false, null];
        }
        // USO «sync»: on the pool for sure before the source goes (JackRunner::syncPlace())
        $sync = $r->syncBlocking($dst, $loc->cache, $trel, $a);
        if ($sync === 'stop') {
            $this->drop($dst, $src, $trel, $was, $copy);
            $r->log->warning("theme.mp3 beim Stoppen des Arrays nicht geholt, bleibt auf dem Array: $trel");
            $r->progress->themeDone($trel, $size, false);
            return [null, null];
        }
        if ($sync !== null) {
            $r->log->error("Kopie nicht als sicher auf dem Datenträger bestätigt ($sync) – Quelle bleibt auf dem Array: $dst");
            $this->drop($dst, $src, $trel, $was, $copy);
            $r->progress->themeDone($trel, $size, false);
            return [false, null];
        }
        if (!$r->asCopied($src, $was, $dst, $copy)) {
            $r->log->error(JACK_RUN_CHANGED_SAID . $dst);
            $this->paths[$dst] = true;
            $r->progress->themeDone($trel, $size, false);
            return [false, null];
        }
        if (!@unlink($src)) {
            $r->log->error("Quelle konnte nicht gelöscht werden (Datei liegt jetzt doppelt!): $src");
            $r->progress->themeDone($trel, $size, false);
            return [false, null];
        }
        $this->paths[$dst] = true;            // in the list, even when something goes wrong after it
        jackRunRemoveEmptyOnDisk($r->cfg, $trel, $disk, $r->log);
        jackRunRemoveEmptyParents(jpPyParent($src), $loc->array, $r->log);
        $r->progress->themeDone($trel, $size, true);
        return [true, $disk];
    }

    /** JackRunner::dropCopy() — a copy that stays goes on the list */
    private function drop(string $dst, string $src, string $trel, ?array $was, ?array $copy): void
    {
        if (!$this->r->dropCopy($dst, $src, $trel, $was, $copy)) {
            $this->paths[$dst] = true;
        }
    }

    /** _on_pool(): what lies on the pool now (each theme.mp3 once, also when two servers name it); $paths too */
    private function onPool(): array
    {
        $cache = jpNorm($this->r->cfg['cache_path']);
        $sizes = [];
        foreach ($this->items as $v) {
            if (is_array($v) && ($v[2] ?? null) === 'pool') {
                $sizes[jpJoin(jpJoin($cache, (string) $v[1]), JACK_RUN_THEME)] = (int) $v[4];
            }
        }
        foreach ($sizes as $p => $_) {
            $this->paths[(string) $p] = true;
        }
        return ['files' => count($sizes), 'bytes' => array_sum($sizes)];
    }

    /** off(): switched off — the state goes (switched on, the first collection begins again); the section comes back by this run's cleanup */
    public function off(): void
    {
        try {
            if (file_exists($this->r->paths->themes)) {
                jackRunWriteThemes($this->r->paths->themes, ['v' => 1, 'items' => new stdClass(), 'off' => time()]);
            }
        } catch (Throwable $e) {
            $this->r->log->warning("theme.mp3: Stand nicht zurückgesetzt ({$e->getMessage()})");
        }
    }
}

// ===================================================================== the run (mediacache_run.py `Runner`)

final class JackRunner
{
    public bool $runMode;

    public int $toCache = 0;

    public int $toArray = 0;

    public int $copiedBytes = 0;

    public int $movedBackBytes = 0;

    public int $fillPlanned = 0;

    public int $cleanupPlanned = 0;

    public int $copied = 0;

    public int $movedBack = 0;

    /** USO (1.97.4, `run_sleep`): the array disks the run read from or wrote to (Unraid's names), a disk not known, the array changed */
    public array $arrayDisks = [];

    public bool $arrayUnknown = false;

    public bool $arrayChanged = false;

    /** @var list<string> what went back to the array (its disk asked afterwards: arrayBackDisks()) */
    private array $backRels = [];

    /** @var list<JackPlanFile> USO (2026-12-05): the files the fill found for the pending items it copies (jackPlanExpand()) — the list holds them */
    public array $expanded = [];

    /** @var array<string, string> «r<item rel>» => item rel: the items whose files the fill looked for on the array this run */
    private array $lookedAt = [];

    /** USO (2026-12-05): the live fetch knew the playing item's whole set (liveSet()), not only the playing file */
    private bool $liveKnown = false;

    /** @var array<string, array{string, array<string, int>}> «r<item>» => [item, file => bytes]: items whose every file a copy saw (JACK_PLAN_SIZES) */
    private array $sized = [];

    /** The plan this run acts on (its budget, its items) */
    private ?JackPlanner $planner = null;

    /** @var array<string, mixed> «c<pool path>» of what went back by rank this run (the fill never fetches it again in the same run) */
    private array $backWhy = [];

    /** The Probelauf: items whose other files are counted when fetched; items no size is known of (left out) */
    private int $unmeasured = 0;

    private int $unsizedLeft = 0;

    public array $result;

    public bool $stopped = false;

    /** beyond Python: the array is being stopped — what is in flight ends at once */
    public bool $arrayStop = false;

    /** the office's «live» fetch (jack-live.php jackLiveHold()): a run waited 90 min — what is in flight ends at once, as at an
     *  array stop (the MEDIACACHE_STOP file says `"hard": true`) */
    public bool $hardStop = false;

    public JackRunProgress $progress;

    public JackRunStatus $status;

    public JackRunThemes $themes;

    public bool $keepThemes;

    public ?int $keep = null;

    public int $held = 0;

    public int $givenBack = 0;

    public int $givenBackBytes = 0;

    public int $waiting = 0;

    public int $waitingBytes = 0;

    public array $givenList = [];

    public bool $officePool;

    public int $fillFailures = 0;

    public array $failedFiles = ['fill' => 0, 'back' => 0, 'vanished' => 0];

    public array $failedList = [];

    public int $retried = 0;

    /** the plan as it was acted on (--plan-out): jackPlanDoc() of the decisions and the real fill */
    public ?array $planDoc = null;

    /** @var list<JackRunProc> what is in flight (the array stop ends them) */
    private array $procs = [];

    private int $arrayLooked = 0;

    /** the live servers (the theme.mp3 collector, a run without a tape); the tests' stand-in */
    public ?JackPlanHost $live = null;

    /** USO «live» (jack-live.php): the one file a `--live` run fetches, relative to the share level, and the disk it lies on */
    public string $liveRel = '';

    public string $liveDisk = '';

    /** @var array<string, string> "r<rel>" => where a copy lies that stayed on the pool though it was not confirmed or something changed (the live fetch lists it) */
    private array $leftThere = [];

    /** @var array<string, true> USO (1.99.8): the copies under a temporary name this run looked at (tmpBeside()), and its time for reading them */
    private array $tmpSeen = [];

    private ?int $tmpUntil = null;

    /** @param ?JackPlanHost $tape the tests' recorded answers (or null: the live servers) */
    public function __construct(public array $cfg, public string $mode, public array $env, public JackRunPaths $paths, public JackRunLog $log,
                                ?JackPlanHost $tape = null, public ?array $userFilter = null, public bool $showFiles = true,
                                public string $plexTv = JACK_PLAN_PLEX_TV, public string $varIni = JACK_RUN_VAR_INI, public string $moverPid = JACK_RUN_MOVER_PID)
    {
        $this->runMode = in_array($mode, ['run', 'release', 'live'], true);
        $this->result = ['mode' => $mode];
        $this->host = new JackRunHost($tape ?? $this->liveHost(), $env);
        JackPlanServer::$say = $log->say();
        $this->progress = new JackRunProgress($mode, $this->runMode && $paths->progress !== '', $paths->progress);
        $this->keep = jackPlanKeepBytes($env);
        $watchedOnly = ($env['MEDIACACHE_WATCHED_ONLY'] ?? '') === '1';
        $giveBackFree = ($env['MEDIACACHE_GIVE_BACK_FREE'] ?? '') === '1' && !$watchedOnly && (float) $cfg['min_free_percent'] > 0;
        $this->officePool = $giveBackFree || $watchedOnly;
        $this->status = new JackRunStatus($mode, $log, $this->runMode, (int) $cfg['status_log_interval'], $paths->status);
        $this->themes = new JackRunThemes($this);
        $this->keepThemes = $this->themes->on && !($mode === 'release' && ($env['MEDIACACHE_RELEASE_THEMES'] ?? '') === '1');
    }

    public JackRunHost $host;

    /** The live servers (the theme.mp3 collector, a run without a tape) */
    public function liveHost(): JackPlanHost
    {
        return $this->live ??= new JackPlanLive($this->env);
    }

    private function say(): Closure
    {
        return $this->log->say();
    }

    // ----------------------------------------------------------------- stop, array

    /** halt(): a stop asked (MEDIACACHE_STOP; only in a real run; said once) — or the array stopping */
    public function halt(): bool
    {
        if (!$this->stopped && $this->runMode && $this->paths->stop !== '') {
            clearstatcache(true, $this->paths->stop);
            if (file_exists($this->paths->stop)) {
                $this->stopped = true;
                $this->log->warning('Anhalten verlangt (MEDIACACHE_STOP – das Office: der Unraid-Mover startete, oder auf Wunsch): '
                    . 'nach der aktuellen Datei ist Schluss, was noch auf dem Cache liegt, bleibt geschützt');
            }
        }
        return $this->stopped || $this->arrayStopping();
    }

    /** var.ini: Stopping or Stopped — looked at once a second at most; then the run ends at once (stopped) */
    public function arrayStopping(bool $now = false): bool
    {
        if ($this->arrayStop || !$this->runMode) {
            return $this->arrayStop;
        }
        $t = hrtime(true);
        if (!$now && $t - $this->arrayLooked < 1_000_000_000) {
            return false;
        }
        $this->arrayLooked = $t;
        // a stop asked hard (the live fetch, jackLiveHold()): ended at once like at an array stop — rsync ended (it removes its
        // temporary file), the source stays, nothing new begins, nothing half copied on his list
        if ($this->paths->stop !== '' && (readJson($this->paths->stop)['hard'] ?? null) === true) {
            $this->arrayStop = $this->stopped = $this->hardStop = true;
            $this->result['stopped_by'] = 'hard';
            $this->log->warning('Anhalten sofort verlangt (MEDIACACHE_STOP hard – ein Lauf wartete 90 Minuten): die Kopie endet jetzt, die Quelle bleibt');
            $this->endProcs();
            return true;
        }
        $ini = @parse_ini_file($this->varIni, false, INI_SCANNER_RAW);
        $fs = is_array($ini) ? trim((string) ($ini['fsState'] ?? ''), '"') : '';
        if (in_array($fs, ['Stopping', 'Stopped'], true)) {
            $this->arrayStop = $this->stopped = true;
            $this->result['stopped_by'] = 'array';          // his run list says why (jackJob)
            $this->log->warning('Das Array wird gestoppt – eine Kopie endet jetzt (die Quelle bleibt), Unraids move-Binary bringt nur noch seine '
                . 'Datei in Arbeit zu Ende; nichts Neues beginnt, was noch auf dem Cache liegt, bleibt geschützt');
            $this->endProcs();
        }
        return $this->arrayStop;
    }

    /** A stop: everything in flight ended — the syncs told first, so all of them share the one second they get */
    private function endProcs(): void
    {
        foreach ($this->procs as $p) {
            if ($p->quick !== 0) {
                $p->kill(false);
            }
        }
        foreach ($this->procs as $p) {
            $p->kill();
        }
    }

    // ----------------------------------------------------------------- rsync

    public function rsyncCmd(string $src, string $dst): array
    {
        // MEDIACACHE_RSYNC: the tests' stand-in (an absolute path) — PHP's proc_open with an array finds a bare name on Linux without
        // the PATH the run was started with, so a stand-in first in PATH is never asked there; the office never sets it
        return array_merge([($this->env['MEDIACACHE_RSYNC'] ?? '') ?: 'rsync'], array_map('strval', (array) $this->cfg['rsync_args']), jpTrue($this->cfg['copy_progress']) ? ['--info=progress2'] : [], [$src, $dst]);
    }

    /** run_rsync()'s start: output read as it comes; progress lines go to $onProgress, the rest is the message */
    public function rsyncStart(array $cmd, ?Closure $onProgress = null): ?JackRunProc
    {
        $p = JackRunProc::start($cmd, null, true, function (string $line) use ($onProgress): void {
            if ($onProgress !== null && preg_match(JACK_RUN_PROGRESS_RE, trim($line), $m)) {
                $onProgress((int) (preg_replace('/\D/', '', $m[1]) ?: 0), $m[3], $m[4]);
            }
        });
        if ($p !== null) {
            $this->procs[] = $p;
        }
        return $p;
    }

    /** The message of a finished rsync: its lines without the progress lines */
    public static function rsyncMessages(JackRunProc $p): string
    {
        $out = [];
        foreach (explode("\n", $p->out) as $line) {
            $line = trim($line);
            if ($line !== '' && !preg_match(JACK_RUN_PROGRESS_RE, $line)) {
                $out[] = $line;
            }
        }
        return implode("\n", $out);
    }

    private function forget(JackRunProc $p): void
    {
        $this->procs = array_values(array_filter($this->procs, fn (JackRunProc $x): bool => $x !== $p));
    }

    /** rsync_copy() for one file at a time (the rsync cleanup, theme.mp3): once, and once more when its temporary file vanished */
    public function rsyncCopyBlocking(array $cmd, string $dst, string $rel, ?Closure $onProgress = null): array
    {
        for ($try = 0; ; $try++) {
            $p = $this->rsyncStart($cmd, $onProgress);
            if ($p === null) {
                return [127, 'rsync konnte nicht gestartet werden'];
            }
            while ($p->poll()) {
                $this->arrayStopping();
                $this->status->tick();
                usleep(100_000);
            }
            $this->forget($p);
            $rc = $p->exit();
            $out = self::rsyncMessages($p);
            clearstatcache(true, $dst);
            if ($try === 0 && jackRunVanished($rc, $out) && !file_exists($dst) && !$this->halt()) {
                $this->log->warning("Die Kopie von $rel verschwand im Ziel vor dem Umbenennen (ein anderes Programm hat sie gelöscht, "
                    . 'z. B. ein Abgleich mit --delete) – noch ein Versuch');
                $this->retried++;
                continue;
            }
            return [$rc, $out];
        }
    }

    // ----------------------------------------------------------------- sync

    /**
     * USO «sync» (2026-12-07; Ms. Moverelli's D-F11 on his side): rsync ends with the copy in RAM — the destination writes it out
     * on its own time (XFS: up to 30 s, more for a large film) while the source's removal may be on disk within 5 s (a ZFS txg);
     * a power cut between loses the file on both sides. So before a source is unlinked its copy is on its storage for sure:
     * `sync -- <file> <its folder> <the folders above, below $top>` — an fsync each, never a global sync (a USB pool that lost its
     * disk makes that hang for ever). Where the copy really lies: a path through Unraid's array view (/mnt/user0, fuse.shfs;
     * an fsync there proves nothing about the disk) is the disk's own path — the disk shfs names for it (system.LOCATION; with
     * $moved — the source gone — the one it names through /mnt/user, as the run finds a file's disk elsewhere), else the one
     * spinning disk that holds a file of $size (no sleeping disk is asked, and after a move the view itself is never looked at:
     * shfs would look the path up on every disk). Not known: null — the copy can't be confirmed. Where the mounts name no shfs
     * the path is the storage's own and nothing is looked at here.
     *
     * @return ?array{string, string} the file and the top of its tree, on the storage itself
     */
    public function syncPlace(string $path, string $top, string $rel, int $size, bool $moved = false): ?array
    {
        $m = jackPlanMountOf($path, jackPlanMounts($this->env));
        if ($m === null || $m[2] !== 'fuse.shfs') {
            return [$path, $top];
        }
        $base = jpPyParent(jpNorm($this->cfg['array_disks_glob']));
        $roots = [];
        // asked of shfs itself (never the tests' tape: this is about where a file lies right now)
        $at = $moved ? jackRunLiveDiskOf($this->cfg, $rel) : jackPlanLocation($path);
        if ($at !== null && preg_match('/^disk\d{1,3}$/D', $at)) {
            $roots["d$base/$at"] = "$base/$at";
        }
        foreach (jackRunAwakeDisks($this->cfg, $this->env) as $d) {
            $roots["d$d"] = $d;
        }
        clearstatcache();
        foreach ($roots as $d) {
            $p = jpJoin($d, $rel);
            if (is_file($p) && !is_link($p) && @filesize($p) === $size) {
                return [$p, $d];
            }
        }
        return null;
    }

    /**
     * A copy's sync started (in flight like an rsync: the array stop ends it) — or why not: 'stop' (the array stops, a stop asked
     * hard: nothing new begins), else the reason in words. MEDIACACHE_SYNC: the tests' stand-in (an absolute path), as
     * MEDIACACHE_RSYNC; JACK_RUN_SYNC_MAX likewise, and JACK_RUN_SYNC_SIGNAL (one the stand-in can ignore, as an fsync does SIGKILL).
     *
     * @return array{proc: JackRunProc, until: int|float}|string
     */
    public function syncStart(string $path, string $top, string $rel, int $size, bool $moved = false): array|string
    {
        if ($this->arrayStop) {
            return 'stop';
        }
        $at = $this->syncPlace($path, $top, $rel, $size, $moved);
        if ($at === null) {
            return 'die Disk, auf der die Kopie liegt, ist nicht zu ermitteln';
        }
        [$file, $root] = $at;
        // always with the file's name: `sync` without one is the global one
        $cmd = [($this->env['MEDIACACHE_SYNC'] ?? '') ?: 'sync', '--', $file];
        $under = rtrim($root, '/') . '/';
        for ($d = jpPyParent($file), $n = 0; $n < 32 && str_starts_with($d, $under); $d = jpPyParent($d), $n++) {
            $cmd[] = $d;
        }
        $this->log->debug('sync-Aufruf: ' . implode(' ', $cmd));
        $p = JackRunProc::start($cmd);
        if ($p === null) {
            return 'sync konnte nicht gestartet werden';
        }
        $p->quick = (int) ($this->env['JACK_RUN_SYNC_SIGNAL'] ?? '') ?: 9;
        $this->procs[] = $p;
        $max = (int) (($this->env['JACK_RUN_SYNC_MAX'] ?? '') ?: JACK_RUN_SYNC_MAX);
        return ['proc' => $p, 'until' => hrtime(true) + $max * 1_000_000_000];
    }

    /** A sync just started, done within a moment (a small file: a few ms)? Saves the loop's next round for it */
    public function syncSoon(array $s): bool
    {
        $until = hrtime(true) + 30_000_000;
        while (($running = $s['proc']->poll()) && hrtime(true) < $until) {
            usleep(1_000);
        }
        return !$running;
    }

    /**
     * A sync's end: null — the copy is on its storage; 'stop' — ended by the array stop / the hard stop before that was sure;
     * else why it is not confirmed (its exit and message, or its time over). Still running here: its time is over, or a stop — ended,
     * and not waited for when it doesn't go (kill()).
     */
    public function syncEnd(array $s): ?string
    {
        $p = $s['proc'];
        $late = hrtime(true) >= $s['until'];
        if ($p->poll()) {
            $p->kill();
        }
        $running = $p->poll();
        $this->forget($p);
        if (!$running && $p->exit() === 0) {
            return null;
        }
        if ($this->arrayStop) {
            return 'stop';
        }
        if ($late) {
            return 'sync nach ' . (int) (($this->env['JACK_RUN_SYNC_MAX'] ?? '') ?: JACK_RUN_SYNC_MAX) . ' s nicht fertig';
        }
        return 'sync endete mit Code ' . $p->exit() . (trim($p->out) !== '' ? ': ' . trim($p->out) : '');
    }

    /** One copy's sync, waited for (the rsync cleanup, theme.mp3, after the move binary); the array's state looked at meanwhile — as syncEnd() */
    public function syncBlocking(string $path, string $top, string $rel, int $size, bool $moved = false, ?int $max = null): ?string
    {
        $s = $this->syncStart($path, $top, $rel, $size, $moved);
        if (is_string($s)) {
            return $s;
        }
        if ($max !== null) {        // a shorter wait than a copy's (copyNamed(): after a sync that already failed)
            $s['until'] = min($s['until'], hrtime(true) + $max * 1_000_000_000);
        }
        $nap = 1_000;
        while ($s['proc']->poll() && !$this->arrayStop && hrtime(true) < $s['until']) {
            $this->arrayStopping();
            $this->status->tick();
            usleep($nap);
            $nap = min(100_000, $nap * 2);
        }
        return $this->syncEnd($s);
    }

    /**
     * What a file is right now: its inode, its size and its mtime to the nanosecond (PHP's stat() knows only seconds) — null: not there or
     * not known. Through shfs too: it derives the inode it names from the disk's own.
     *
     * @return ?array{string, string, string}
     */
    public function seen(string $path): ?array
    {
        $p = JackRunProc::start(['env', 'LC_ALL=C', 'stat', '-c', '%i %s %.9Y', '--', $path]);
        if ($p === null) {
            return null;
        }
        $until = hrtime(true) + ($this->arrayStop ? JACK_RUN_SYNC_KILL : JACK_RUN_SEEN_MAX) * 1_000_000_000;
        $nap = 500;
        while ($p->poll() && hrtime(true) < $until) {
            usleep($nap);
            $nap = min(50_000, $nap * 2);
        }
        if ($p->poll()) {           // a disk that doesn't answer: told to end, not waited for
            $p->quick = 9;
            $p->kill(false);
            return null;
        }
        return $p->exit() === 0 && preg_match('/^(\d+) (\d+) (-?\d+\.\d+)$/D', trim($p->out), $m) ? [$m[1], $m[2], $m[3]] : null;
    }

    /**
     * Are both still what they were — the source since before rsync read it ($was), the copy since rsync ended ($copy)? Asked right before
     * one of them is deleted: the sync between takes seconds to minutes, and /mnt/user shows the pool's copy as soon as it has its name —
     * who writes to the file meanwhile writes there. Not known: no.
     */
    public function asCopied(string $src, ?array $was, string $dst, ?array $copy): bool
    {
        return $was !== null && $copy !== null && $src !== $dst && $this->seen($src) === $was && $this->seen($dst) === $copy;
    }

    /**
     * A copy that is not sure on its storage (its sync failed or took too long, or a stop came before its end): the source stays — and the
     * copy goes, as an rsync ended mid-copy leaves none, so the next run begins anew instead of finding a file on both sides of which
     * one was never confirmed. Only with the source still there and neither changed (asCopied(); the copy with the source's size and time,
     * as rsync leaves it); else both stay, and it is said. By `rm` as a child, waited for a moment only: the disk may be the one whose
     * fsync doesn't return. True: no copy left.
     */
    public function dropCopy(string $dst, string $src, string $rel, ?array $was, ?array $copy, ?string $name = null): bool
    {
        clearstatcache();
        if (!file_exists($dst)) {
            $this->log->warning("Kopie nicht bestätigt und nicht mehr da (ein anderes Programm hat sie gelöscht), an der Quelle wurde nichts geändert: $rel");
            return true;
        }
        if (!is_file($src)) {
            $this->log->error("Kopie nicht bestätigt, aber die Quelle ist nicht mehr da – die Kopie bleibt: " . jackRunTmpSaid($this->copyNamed($dst, $name, $rel)));
            return false;
        }
        if (!$this->asCopied($src, $was, $dst, $copy) || $copy[1] !== $was[1] || (int) $copy[2] !== (int) $was[2]) {
            $this->log->error("Kopie nicht bestätigt, und Quelle oder Kopie wurde inzwischen verändert – beide bleiben (Datei liegt jetzt doppelt!): $dst");
            return false;
        }
        $p = JackRunProc::start(['rm', '-f', '--', $dst]);
        $until = hrtime(true) + ($this->arrayStop ? JACK_RUN_SYNC_KILL : JACK_RUN_KILL_GRACE) * 1_000_000_000;
        while ($p !== null && $p->poll() && hrtime(true) < $until) {
            usleep(2_000);
        }
        if ($p !== null && $p->exit() === 0) {
            $this->log->warning("Kopie nicht als sicher auf dem Datenträger bestätigt – Kopie entfernt, Quelle bleibt: $rel");
            return true;
        }
        $this->log->error("Kopie nicht bestätigt und (noch) nicht entfernt (Datei liegt jetzt doppelt!): $dst");
        return false;
    }

    /**
     * A copy under its temporary name ($name: its real one) that stays because its source is gone: it is the only one now, so it
     * gets its real name, as the gather does (never over a file there meanwhile, claimName()), and that name is synced — at most a
     * minute (the copy's own sync may just have failed), said either way. The path it lies at
     */
    public function copyNamed(string $dst, ?string $name, string $rel = ''): string
    {
        if ($name === null || $name === $dst || !$this->claimName($dst, $name)) {
            return $dst;
        }
        $said = $this->syncBlocking($name, jpNorm($this->cfg['cache_path']), $rel, (int) @filesize($name), false, 60);
        $this->log->warning('Einzige Kopie (die Quelle ist weg) unter ihrem Namen, ihr Inhalt nicht als sicher bestätigt'
            . ($said === null ? '' : " – der Name nicht gesynct ($said)") . ": $name");
        return $name;
    }

    /**
     * A copy's real name taken without ever replacing a file there: a hard link (refused when the name exists — as `mv -n`
     * with renameat2 for the gather), then the temporary name gone; where the filesystem has no hard links, rename() after a look
     * (the moment between them stays there). True: the copy has its name
     */
    public function claimName(string $tmp, string $name): bool
    {
        clearstatcache(true, $name);
        if (file_exists($name) || is_link($name)) {
            return false;
        }
        if (@link($tmp, $name)) {
            if (!@unlink($tmp)) {
                $this->log->warning("Kopie hat ihren Namen, der vorläufige blieb daneben (dieselbe Datei, der nächste Lauf räumt ihn weg): $tmp");
            }
            return true;
        }
        clearstatcache(true, $name);
        if (file_exists($name) || is_link($name)) {
            return false;
        }
        return @rename($tmp, $name);
    }

    /**
     * USO (1.99.8, the real lab on Tower): a fill's copy left under its temporary name ($tmp) in the folder where its real name ($real)
     * lies — a hard kill before its rename, then carried to an array disk by a mover (Unraid's own Move button too, which nobody can
     * stop), or its temporary name left beside the real one (claimName()). It goes only when it holds nothing the real file doesn't: the
     * same file (a hard link), or its bytes the start of the real file's, read side by side (officeLeftoverSame(); at most
     * JACK_RUN_TMP_BUDGET s a run). Otherwise it stays and is said: it may be the only copy of something. Only in a real run, only a plain
     * file (never a link), each once a run. True: it is gone
     */
    public function tmpBeside(string $tmp, string $real): bool
    {
        if (!$this->runMode || isset($this->tmpSeen[$tmp])) {
            return false;
        }
        $this->tmpSeen[$tmp] = true;
        clearstatcache(true, $tmp);
        clearstatcache(true, $real);
        $t = @lstat($tmp);
        if ($t === false || ($t['mode'] & 0170000) !== 0100000) {
            return false;
        }
        $r = @lstat($real);
        if ($r === false || ($r['mode'] & 0170000) !== 0100000) {
            $this->log->warning("Kopie unter vorläufigem Namen, ihr Original liegt nicht daneben – sie bleibt (vielleicht die einzige Kopie): $tmp" . JACK_RUN_TMP_NOT_OFFSITE);
            return false;
        }
        $same = $t['dev'] === $r['dev'] && $t['ino'] === $r['ino'];
        if (!$same && $t['size'] <= $r['size']) {
            $this->tmpUntil ??= hrtime(true) + JACK_RUN_TMP_BUDGET * 1_000_000_000;
            $same = officeLeftoverSame($tmp, $real, $this->tmpUntil);
            if ($same === null) {
                $this->log->warning("Kopie unter vorläufigem Namen nicht mit ihrem Original verglichen (keine Zeit mehr oder nicht lesbar) – sie bleibt: $tmp" . JACK_RUN_TMP_NOT_OFFSITE);
                return false;
            }
        }
        if (!$same) {
            $this->log->warning("Kopie unter vorläufigem Namen ist nicht dieselbe wie ihr Original daneben – beide bleiben: $tmp" . JACK_RUN_TMP_NOT_OFFSITE);
            return false;
        }
        if (!@unlink($tmp)) {
            $this->log->warning("Rest einer Kopie unter vorläufigem Namen liess sich nicht entfernen: $tmp");
            return false;
        }
        $this->log->info("Rest einer Kopie unter vorläufigem Namen entfernt (nichts darin, was ihr Original daneben nicht hat): $tmp");
        return true;
    }

    /**
     * USO (1.99.8): the copies under a temporary name the plan's listings passed over ($loc->tmps) and those on his list — each with its
     * real name beside it goes by tmpBeside()'s rule; one without stays and, with $say (after the fill: a fill of its file removes one
     * on the pool first, copyStart()), is named — it may be the only copy. $files: the plan's — beside each one on the pool its own
     * temporary name is looked for too (one look each: the plan lists no folder of a file already there). Real run only
     *
     * @param list<string> $listed
     * @param list<JackPlanFile> $files
     */
    public function tmpsLook(JackPlanLocations $loc, array $listed, bool $say, array $files = []): void
    {
        if (!$this->runMode) {
            return;
        }
        foreach ($files as $f) {
            if ($f->onCache) {
                $real = $loc->onCache($f->rel);
                $tmp = jackRunCopyTmp($real);
                if (!isset($this->tmpSeen[$tmp]) && @lstat($tmp) !== false) {
                    $this->tmpBeside($tmp, $real);
                }
            }
        }
        foreach (array_merge(array_map('strval', array_keys($loc->tmps)), $listed) as $tmp) {
            $tmp = jpNorm($tmp);
            if (isset($this->tmpSeen[$tmp]) || !jackPlanCopyTmp($tmp)) {
                continue;
            }
            $real = jackRunTmpReal($tmp);
            if ($real !== null) {
                $this->tmpBeside($tmp, $real);
                continue;
            }
            if (!$say) {
                continue;
            }
            $this->tmpSeen[$tmp] = true;
            clearstatcache(true, $tmp);
            if (is_file($tmp) && !is_link($tmp)) {
                $this->log->warning("Kopie unter vorläufigem Namen, ihr Original liegt nicht daneben – sie bleibt (vielleicht die einzige Kopie): $tmp" . JACK_RUN_TMP_NOT_OFFSITE);
            }
        }
    }

    /**
     * After Unraid's move binary: shfs copies to <rel>.partial, renames it and removes the source itself, without any fsync
     * (custommover_run.sh «sync») — the moved file is synced on its destination as soon as its source is seen gone. What stays
     * open: the time from shfs's removal to the end of this sync (the look every 2 s, then the sync itself); Unraid's own mover
     * has that window all the time. Not confirmed: said, nothing else to do — the source is gone. A stop: not waited for.
     * The array's view is not looked at for it (syncPlace()).
     */
    public function syncMoved(string $path, string $top, string $rel, int $size): void
    {
        $said = $this->syncBlocking($path, $top, $rel, $size, true);
        if ($said !== null && $said !== 'stop') {
            $this->log->warning("Verschoben, aber nicht als sicher auf dem Datenträger bestätigt ($said): $rel");
        }
    }

    /** failed(): a file not copied or not brought back — counted per file; «vanished» apart */
    public function failed(string $phase, string $rel, ?string $why = null): void
    {
        $this->failedFiles[$phase]++;
        if ($why === 'vanished') {
            $this->failedFiles['vanished']++;
        }
        if (count($this->failedList) < 20) {
            $this->failedList[] = ['phase' => $phase, 'rel' => $rel] + ($why !== null ? ['why' => $why] : []);
        }
    }

    // ----------------------------------------------------------------- the move binary

    /**
     * run_mover() with track_mover(): the paths piped into Unraid's move binary; every 2 s which sources are gone (the file in work, its
     * progress); [rc, stdout, stderr]. $items: [source, rel, size, targets(rel)] in the binary's order.
     */
    private function runMover(string $mover, array $paths, array $items, string $label, ?Closure $moved = null): array
    {
        $cmd = [$mover];
        if ((int) $this->cfg['mover_debug_level'] > 0) {
            $cmd = array_merge($cmd, ['-d', (string) (int) $this->cfg['mover_debug_level']]);
        }
        $this->log->debug('Mover-Aufruf: ' . implode(' ', $cmd) . ' mit ' . count($paths) . ' Pfaden');
        $p = JackRunProc::start($cmd, implode("\n", $paths) . "\n", false, null, true);
        if ($p === null) {
            $this->log->error("move-Binary konnte nicht gestartet werden ($mover)");
            return [1, '', 'start failed'];
        }
        $this->procs[] = $p;
        try {
            return $this->moverWatch($p, $items, $label, $moved);
        } finally {
            $p->kill();
            $this->forget($p);
        }
    }

    /**
     * track_mover(): every 2 s which sources are gone (the file in work, its progress); [rc, stdout, stderr]. $moved: fn (string $rel, int $size)
     * for each source seen gone — USO «sync»: its file synced where it went (syncMoved())
     */
    private function moverWatch(JackRunProc $p, array $items, string $label, ?Closure $moved = null): array
    {
        $count = count($items);
        $pending = [];
        foreach ($items as $i => $it) {
            $pending[$i + 1] = $it;
        }
        $current = null;
        $skipped = [];
        $lastDone = 0;
        $tCurrent = microtime(true);
        $next = hrtime(true) + 2_000_000_000;
        while (true) {
            $running = $p->poll();
            if ($running && hrtime(true) < $next) {
                $this->arrayStopping();
                $this->status->tick();
                usleep(100_000);
                continue;
            }
            $next = hrtime(true) + 2_000_000_000;
            $finished = !$running;
            clearstatcache();
            foreach ($pending as $i => [$src, $rel, $size]) {
                if (file_exists($src)) {
                    continue;
                }
                $key = "m$i";
                if ($current !== $key) {
                    $this->status->jobStart($key, $rel, 'move', $size, $i);
                }
                $this->status->jobEnd($key, true);
                $secs = $current === $key ? microtime(true) - $tCurrent : 0;
                $this->log->info(sprintf('[%d/%d] %s fertig %10s', $i, $count, $label, jpHuman($size)) . ($secs ? sprintf(' in %.0f s', $secs) : '') . "  $rel");
                if ($moved !== null) {
                    $moved($rel, $size);
                }
                if ($current === $key) {
                    $current = null;
                }
                $lastDone = max($lastDone, $i);
                unset($pending[$i]);
            }
            if ($finished) {
                foreach ($pending as $i => [, $rel, $size]) {
                    $key = "m$i";
                    if (isset($skipped[$key])) {
                        continue;
                    }
                    if ($current !== $key) {
                        $this->status->jobStart($key, $rel, 'move', $size, $i);
                    }
                    $this->status->jobEnd($key, false);
                }
                break;
            }
            if (!$pending) {
                // all moved, the binary still ends: wait for it
                while ($p->poll()) {
                    $this->arrayStopping();
                    usleep(100_000);
                }
                break;
            }
            $i = null;
            foreach ($pending as $j => $_) {
                if ($j > $lastDone) {
                    $i = $j;
                    break;
                }
            }
            $i ??= array_key_first($pending);
            [, $rel, $size, $targets] = $pending[$i];
            $key = "m$i";
            if ($current !== $key) {
                if ($current !== null) {
                    $skipped[$current] = true;
                    $this->status->jobEnd($current, false);
                }
                $current = $key;
                $tCurrent = microtime(true);
                $this->status->jobStart($key, $rel, 'move', $size, $i);
                $this->log->info(sprintf('[%d/%d] %s läuft %10s  %s', $i, $count, $label, jpHuman($size), $rel));
            }
            $done = 0;
            foreach ($targets($rel) as $t) {
                if (is_file($t)) {
                    $done = max($done, (int) @filesize($t));
                }
            }
            $this->status->jobProgress($key, $done);
        }
        $this->forget($p);
        foreach (explode("\n", trim($p->out . $p->stderr())) as $line) {
            if ($line !== '') {
                $this->log->debug("mover: $line");
            }
        }
        if ($p->exit() !== 0 && $this->arrayStop) {
            $this->log->warning('move-Binary beim Stoppen des Arrays beendet (Code ' . $p->exit() . ')');
        } elseif ($p->exit() !== 0) {
            $this->log->error('move-Binary endete mit Code ' . $p->exit());
        }
        return [$p->exit(), $p->out, $p->stderr()];
    }

    // ----------------------------------------------------------------- back to the array

    /**
     * cleanup_with_rsync(): Cache -> Array by rsync into /mnt/user0 (shfs picks the disk), the source deleted only after the check
     * and — USO «sync» — with the copy on its disk for sure (syncPlace(): the disk's own path, never the array view's)
     */
    private function cleanupWithRsync(JackPlanLocations $loc, array $candidates, array $sizes, array &$protected, array $backWhy): void
    {
        $failures = 0;
        $this->status->phase('Cleanup (Cache -> Array, rsync)', count($candidates), array_sum($sizes));
        foreach ($candidates as $n => $p) {
            $i = $n + 1;
            $size = (int) ($sizes["c$p"] ?? 0);
            if ($this->halt()) {
                $protected["p$p"] = $p;           // stays on the pool and in the list
                $this->progress->dropBack($size);
                continue;
            }
            $rel = (string) jpRelative($p, $loc->cache);
            $dst = $loc->onArray($rel);
            if ($failures >= 3) {
                $this->log->error('Drei rsync-Fehler in Folge – Cleanup abgebrochen, Ursache im Log prüfen');
                $protected["p$p"] = $p;
                $this->progress->dropBack($size);
                continue;
            }
            clearstatcache(true, $dst);
            if (file_exists($dst)) {
                $this->log->warning("Ziel existiert schon auf dem Array (Duplikat?), Datei bleibt auf dem Cache: $rel");
                $protected["p$p"] = $p;
                $this->progress->dropBack($size);
                continue;
            }
            try {
                jackRunMkdirLike(jpPyParent($dst), jpPyParent($p), $this->log);
            } catch (RuntimeException $e) {
                $this->log->error("Ordner nicht angelegt: {$e->getMessage()}");
                $this->failed('back', $rel);
                $protected["p$p"] = $p;
                $this->progress->dropBack($size);
                continue;
            }
            $key = "$i:$rel";
            $this->log->info(sprintf('[%d/%d] -> ARRAY %10s  %s', $i, count($candidates), jpHuman($size), $rel));
            $this->status->jobStart($key, $rel, 'Array', $size, $i);
            $cmd = $this->rsyncCmd($p, $dst);
            $this->log->debug('rsync-Aufruf (Cleanup): ' . implode(' ', $cmd));
            $this->progress->start('back', $rel, $size, $dst, null, $backWhy["c$p"] ?? null);
            $was = $this->seen($p);
            [$rc, $out] = $this->rsyncCopyBlocking($cmd, $dst, $rel, fn (int $done, string $speed, string $eta) => $this->status->jobProgress($key, $done, $speed, $eta));
            $copy = $this->seen($dst);
            if ($rc !== 0) {
                $failures++;
                if ($this->arrayStop) {
                    clearstatcache();
                    if (is_file($dst) && @filesize($dst) === @filesize($p) && !$this->dropCopy($dst, $p, $rel, $was, $copy)) {
                        $this->failed('back', $rel);          // ended after rsync had put it under its name
                    }
                    $this->log->warning("Zurückbringen beim Stoppen des Arrays abgebrochen, Datei bleibt auf dem Cache: $rel");
                } elseif (jackRunVanished($rc, $out)) {
                    $this->log->error(JACK_RUN_VANISHED_SAID . $rel);
                    $this->failed('back', $rel, 'vanished');
                } else {
                    $this->log->error("rsync-Fehler (Code $rc) bei $rel: " . trim($out));
                    $this->failed('back', $rel);
                }
                $protected["p$p"] = $p;
                $this->status->jobEnd($key, false);
                $this->progress->dropBack($size);
                continue;
            }
            clearstatcache();
            $a = @filesize($dst);
            $b = @filesize($p);
            if ($a === false || $b === false || $a !== $b) {
                $this->log->error("Grösse stimmt nicht überein nach rsync, Datei bleibt auf dem Cache: $rel");
                $this->failed('back', $rel);
                $protected["p$p"] = $p;
                $this->status->jobEnd($key, false);
                $this->progress->dropBack($size);
                continue;
            }
            $sync = $this->syncBlocking($dst, $loc->array, $rel, $a);
            if ($sync !== null) {
                if ($sync === 'stop') {
                    $this->log->warning("Zurückbringen beim Stoppen des Arrays abgebrochen, Datei bleibt auf dem Cache: $rel");
                } else {
                    $failures++;
                    $this->log->error("Kopie nicht als sicher auf dem Datenträger bestätigt ($sync) – Datei bleibt auf dem Cache: $dst");
                }
                if (!$this->dropCopy($dst, $p, $rel, $was, $copy) || $sync !== 'stop') {
                    $this->failed('back', $rel);
                }
                $protected["p$p"] = $p;
                $this->status->jobEnd($key, false);
                $this->progress->dropBack($size);
                continue;
            }
            $same = $this->asCopied($p, $was, $dst, $copy);
            if (!$same || !@unlink($p)) {
                $this->log->error($same ? "Quelle konnte nicht gelöscht werden (Datei liegt jetzt doppelt!): $p" : JACK_RUN_CHANGED_SAID . $dst);
                $this->failed('back', $rel);
                $protected["p$p"] = $p;
                $this->status->jobEnd($key, false);
                $this->progress->dropBack($size);
                continue;
            }
            $failures = 0;             // «in a row»: only a file really brought back ends the row, not an rsync whose sync fails after it
            $this->status->jobEnd($key, true);
            $this->movedBack++;
            $this->movedBackBytes += $size;
            $this->backRels[] = $rel;
            $this->progress->done($size);
            jackRunRemoveEmptyParents(jpPyParent($p), $loc->cache, $this->log);
        }
    }

    /** log_grouped(): one head line per series or film folder, its files indented below */
    private function logGrouped(string $label, array $listing): void
    {
        $groups = [];
        foreach ($listing as [$rel, $size]) {
            $groups[jackPlanGroupKey($rel)][] = [$rel, $size];
        }
        foreach ($groups as $key => $items) {
            $this->log->info("[$label] $key: " . count($items) . ' Datei' . (count($items) !== 1 ? 'en' : '') . ', ' . jpHuman(array_sum(array_column($items, 1))));
            foreach ($items as [$rel, $size]) {
                $this->log->info(sprintf('      %10s  %s', jpHuman($size), $rel));
            }
        }
    }

    /** cleanup(): the candidates the decisions chose (jackPlanCleanup()) -> the move binary (or rsync), Cache -> Array */
    private function cleanup(JackPlanLocations $loc, array $candidates, int $toArray, array $sizes, array &$protected, array $backWhy): void
    {
        $this->toArray = $toArray;
        $this->cleanupPlanned = count($candidates);
        if (!$candidates) {
            return;
        }
        $listing = array_map(fn (string $p): array => [(string) jpRelative($p, $loc->cache), (int) ($sizes["c$p"] ?? 0)], $candidates);
        $this->logGrouped($this->runMode ? 'MOVE -> ARRAY' : 'PLAN: -> ARRAY', $listing);
        $this->log->info('Cleanup: ' . count($candidates) . ' Dateien (' . jpHuman($toArray) . ') vom Cache aufs Array');
        if (!$this->runMode) {
            return;
        }
        $this->progress->planBack(count($candidates), $toArray);
        $this->progress->phase('back');
        foreach ($candidates as $p) {       // USO (1.99.8): a copy under its temporary name beside a file that goes back (claimName() left it)
            $this->tmpBeside(jackRunCopyTmp(jpNorm($p)), jpNorm($p));
        }
        if ($this->halt()) {
            foreach ($candidates as $p) {
                $protected["p$p"] = $p;
                $this->progress->dropBack((int) ($sizes["c$p"] ?? 0));
            }
            $this->progress->write();
            return;
        }
        if ($this->cfg['cleanup_tool'] === 'rsync') {
            $this->log->info('Cleanup-Werkzeug: rsync nach ' . $loc->array);
            $this->cleanupWithRsync($loc, $candidates, $sizes, $protected, $backWhy);
            return;
        }
        $mover = jackRunMoverBin($this->cfg);
        if ($mover === null) {
            $this->log->error('Kein Unraid move-Binary gefunden (mover_bin in der Config setzen) – Cleanup übersprungen');
            foreach ($candidates as $p) {
                $protected["p$p"] = $p;
                $this->progress->dropBack((int) ($sizes["c$p"] ?? 0));
            }
            $this->progress->write();
            return;
        }
        $this->status->phase('Cleanup (Cache -> Array, move-Binary)', count($candidates), $toArray);
        // where the file in work arrives (its progress): only on the disks spinning now — the one written to is one of them; never a
        // look at every disk every 2 s (USO 2026-12-05: Locations.on_disk() woke them all)
        $tracked = array_map(fn (string $p): array => [$p, (string) jpRelative($p, $loc->cache), (int) ($sizes["c$p"] ?? 0),
            fn (string $rel): array => array_map(fn (string $d): string => jpJoin($d, $rel), jackRunAwakeDisks($this->cfg, $this->env))], $candidates);
        // with a progress or a stop file (the office) one file per call: the progress names the file in work, «stop after this file» holds
        $perFile = $this->paths->progress !== '' || $this->paths->stop !== '';
        $batches = $perFile ? array_map(fn (array $t): array => [$t], $tracked) : [$tracked];
        $stdout = $stderr = '';
        $asked = [];
        foreach ($batches as $batch) {
            if ($perFile && $this->halt()) {
                break;
            }
            $paths = array_map(fn (array $t): string => $t[0], $batch);
            if ($perFile) {
                $this->progress->start('back', $batch[0][1], $batch[0][2], '', null, $backWhy['c' . $paths[0]] ?? null);
            }
            [, $out, $err] = $this->runMover($mover, $paths, $batch, '-> ARRAY', fn (string $rel, int $size) => $this->syncMoved($loc->onArray($rel), $loc->array, $rel, $size));
            $stdout .= "$out\n";
            $stderr .= "$err\n";
            foreach ($paths as $p) {
                $asked["c$p"] = true;
            }
            if ($perFile) {
                $p = $paths[0];
                clearstatcache(true, $p);
                if (file_exists($p)) {
                    $this->progress->dropBack((int) ($sizes["c$p"] ?? 0));
                } else {
                    $this->progress->done((int) ($sizes["c$p"] ?? 0));
                }
            }
            if ($this->arrayStop) {
                break;
            }
        }
        $messages = jackRunMoverMessages($stdout . "\n" . $stderr, $candidates);
        $leftBy = [];
        clearstatcache();
        foreach ($candidates as $p) {
            if (!isset($asked["c$p"])) {           // stopped before its turn: stays on the pool and in the list
                $protected["p$p"] = $p;
                $this->progress->dropBack((int) ($sizes["c$p"] ?? 0));
                continue;
            }
            if (file_exists($p)) {
                $protected["p$p"] = $p;
                if (!$perFile) {
                    $this->progress->dropBack((int) ($sizes["c$p"] ?? 0));
                }
                $reason = $messages["c$p"] ?? 'keine Meldung vom Mover (in Benutzung oder Ziel existiert bereits)';
                $leftBy[$reason][] = $p;
            } else {
                $this->movedBack++;
                $this->movedBackBytes += (int) ($sizes["c$p"] ?? 0);
                $this->backRels[] = (string) jpRelative($p, $loc->cache);
                if (!$perFile) {
                    $this->progress->done((int) ($sizes["c$p"] ?? 0));
                }
                jackRunRemoveEmptyParents(jpPyParent($p), $loc->cache, $this->log);
            }
        }
        foreach ($leftBy as $reason => $paths) {
            $reason = (string) $reason;
            if ($this->arrayStop) {
                $this->log->warning(count($paths) . ' Dateien nicht verschoben – das Array wird gestoppt');
                continue;
            }
            $this->log->warning(count($paths) . " Dateien nicht verschoben – Mover: $reason");
            foreach (array_slice($paths, 0, 3) as $p) {
                $this->log->warning("      $p");
            }
            if (count($paths) > 3) {
                $this->log->warning('      … und ' . (count($paths) - 3) . ' weitere (alle im DEBUG-Log)');
            }
            foreach (array_slice($paths, 3) as $p) {
                $this->log->debug("      $p");
            }
            if (str_contains($reason, 'No space left')) {
                $hits = array_filter(explode("\n", $stdout), fn (string $l): bool => str_contains($l, 'create_parent') && str_contains($l, $loc->cache));
                $this->log->error($hits ? 'Der Mover wollte das Ziel AUF DEM CACHE anlegen – für diesen Share ist der Cache sein Ziel (Share-Einstellung/Standardwerte). '
                    . 'Entweder Share auf Cache: Yes (Mover Cache → Array) stellen oder cleanup_tool=rsync verwenden.'
                    : 'Ziel voll: der Mover findet auf dem Array keinen Platz (Share-Einstellung «Minimum free space», Allocation/Split-Level oder eingeschlossene Disks prüfen).');
            }
        }
    }

    // ----------------------------------------------------------------- to the pool

    /**
     * fill(): the plan's files from the array to the pool, in its order (round robin over the persons by rank) — rsync (the source deleted
     * only after the check) or the move binary. First planned (the free space with every planned copy), then copied, one by one or in
     * parallel per disk. Returns what the fill planned, in the plan's shape.
     */
    private function fill(JackPlanLocations $loc, array $files, callable $playing): array
    {
        $cfg = $this->cfg;
        $fromDisk = $cfg['array_source'] === 'disk';
        $minFree = (float) $cfg['min_free_percent'];
        $useMover = $cfg['fill_tool'] === 'mover';
        $label = $useMover ? 'MOVE' : 'COPY';
        $jobs = $rels = $dropped = $seen = $done = [];
        $pending = 0;
        $lastGroup = null;
        $roots = [];
        // a share's root made on the pool like the array's — looked at on the disk the item lies on (system.LOCATION), never through the
        // array's view (USO 2026-12-05, review: /mnt/user0/<share> may touch every disk of the share)
        $rootOk = function (string $share, ?string $disk = null) use ($cfg, $loc, &$roots): bool {
            try {
                $from = $disk !== null ? jpParent(jpNorm($cfg['array_disks_glob'])) . "/$disk" : $loc->array;
                return jackRunShareRoot($cfg, $loc->cache, $from, $share, true, $this->log, $roots, $this->env);
            } catch (JackPlanCrash $e) {
                throw $e;                   // where Python's run ends in a traceback, this one ends too
            } catch (RuntimeException $e) {
                $this->log->error("Share-Wurzel nicht angelegt: {$e->getMessage()}");
                return $roots["s$share"] = false;
            }
        };
        $freeAfter = function (string $share, int $size) use ($loc, &$pending): float {
            $after = jackPlanFreeAfter($loc->cache, $size, -$pending, $this->host);
            $shareRoot = jpJoin($loc->cache, $share);
            return is_dir($shareRoot) ? min($after, jackPlanFreeAfter($shareRoot, $size, -$pending, $this->host)) : $after;
        };
        // USO (2026-12-05, review): the run's budget checked again with what an item really holds (the plan may know only its server's
        // size): what of the plan already lies on the pool, plus what this fill queued, plus the item — never over it
        $budget = $this->planner !== null && $this->planner->budgetMode ? jackPlanRunBudget($cfg) : null;
        $held = 0;
        clearstatcache();
        foreach ($files as $f) {
            if ($f->onCache && file_exists($loc->onCache($f->rel))) {
                $held += $f->size;
            }
        }
        $lines = [];                       // «r<item>» => the plan's lines of an item a fill copies whole (pending, or on the pool to look at)
        foreach ($files as $f) {
            if ((!$f->onCache && $f->pending) || ($f->onCache && $f->look)) {
                $lines['r' . ($f->itemRel !== '' ? $f->itemRel : $f->rel)][] = $f;
            }
        }
        $ctx = [$loc, $playing, $rootOk, $freeAfter, $fromDisk, $minFree, $label, $budget, $held];
        foreach ($files as $f) {
            $item = $f->itemRel !== '' ? $f->itemRel : $f->rel;
            if (isset($lines["r$item"]) && in_array($f, $lines["r$item"], true)) {
                if (!isset($this->lookedAt["r$item"]) && !isset($done["r$item"])) {
                    $done["r$item"] = true;
                    $this->fillItem($item, $lines["r$item"], $ctx, $jobs, $rels, $dropped, $pending, $lastGroup, $seen);
                }
                continue;
            }
            if ($f->onCache || isset($seen["r$f->rel"])) {
                continue;
            }
            $seen["r$f->rel"] = true;
            $this->runFillOne($loc, $f, $playing, $rootOk, $freeAfter, $fromDisk, $minFree, $jobs, $rels, $dropped, $pending, $lastGroup, $label);
        }
        $planned = ['rels' => $rels, 'dropped' => $dropped];
        $perDisk = (int) $cfg['parallel_per_disk'];
        $total = (int) $cfg['parallel_total'];
        if (!$useMover && ($perDisk > 1 || $total !== 1)) {
            $nDisks = count(array_unique(array_map(fn (array $j): string => $j[2], $jobs))) ?: 1;
            $limit = $total === 0 ? $perDisk * $nDisks : min($total, $perDisk * $nDisks);
            $this->log->info("Parallel: $perDisk pro Disk, " . ($total === 0 ? 'ohne Gesamtlimit' : "höchstens $total gesamt") . " – $nDisks Quell-Disk(s), also bis $limit Kopien gleichzeitig");
        }
        if (!$jobs) {
            return $planned;
        }
        if ($useMover) {
            if (!$this->halt()) {
                $this->fillWithMover($loc, $jobs);
            }
            return $planned;
        }
        $this->status->phase('Befüllen (Array -> Cache)', count($jobs), array_sum(array_map(fn (array $j): int => $j[0]->size, $jobs)));
        $this->copyAll($loc, $jobs, $perDisk, $total, $perDisk === 1 && $total === 1);
        $this->log->info($this->status->summary());
        return $planned;
    }

    /**
     * USO (2026-12-05): one item the fill copies whole — planned by what is remembered of it or its server's size (pending lines), or on
     * the pool with more of it maybe on the array (a look mark). Nothing of the array read before it is sure to be copied: its share's
     * root, the room and the budget first for the size the plan knows; then its files on the array (its disk, once); the budget once
     * more with their real sizes (review: the plan may have known only the main file), then each file as the fill copies any. What it
     * holds is remembered (JACK_PLAN_SIZES): the next plan counts it the same on the array and on the pool.
     *
     * @param list<JackPlanFile> $lines the plan's lines of the item
     */
    private function fillItem(string $item, array $lines, array $ctx, array &$jobs, array &$rels, array &$dropped, int &$pending, ?string &$lastGroup, array &$seen): void
    {
        [$loc, $playing, $rootOk, $freeAfter, $fromDisk, $minFree, $label, $budget, $held] = $ctx;
        $cfg = $this->cfg;
        $planned = array_values(array_filter($lines, fn (JackPlanFile $x): bool => !$x->onCache));
        $first = $lines[0];
        if (!$planned && isset($this->backWhy['c' . $loc->onCache($first->rel)])) {
            return;                 // on the pool to look at, but it went back by rank this run: its rest stays where it is
        }
        $bytes = array_sum(array_map(fn (JackPlanFile $x): int => $x->size, $planned));
        $unsized = (bool) array_filter($planned, fn (JackPlanFile $x): bool => $x->unsized);
        $share = explode('/', $item)[0];
        $wait = function (string $why) use ($planned, &$dropped): void {
            $this->log->warning($why);
            foreach ($planned as $x) {
                $this->waiting++;
                $this->waitingBytes += $x->size;
                $dropped[] = $x->rel;
                $this->progress->drop($x, false);
            }
            $this->progress->write();
        };
        $disk = jackPlanDiskOf($cfg, $item, $this->host);
        if (!$rootOk($share, $disk)) {
            $this->log->warning("[SKIP: Share-Wurzel] $item");
            foreach ($planned as $x) {
                $dropped[] = $x->rel;
                $this->progress->drop($x);
            }
            return;
        }
        // the room before any read: not even its smallest file fits — nothing of it would be copied (each file is checked again below,
        // as the fill always did: what fits is copied, the rest waits)
        $least = $planned ? min(array_map(fn (JackPlanFile $x): int => $x->size, $planned)) : 0;
        $after = $freeAfter($share, $least);
        if ($after < $minFree) {
            $wait(sprintf('[SKIP: Freiplatz] %s (%s) – danach nur %.1f %% frei, Minimum %s %% (geplante Kopien eingerechnet)',
                $item, jpHuman($bytes), $after, jpFloatG($minFree)));
            return;
        }
        $room = $budget !== null ? $budget - $held - $pending : null;
        if ($room !== null && $bytes > $room) {
            $wait("[SKIP: Budget] $item (" . jpHuman($bytes) . ') – passt nicht mehr ins Budget (' . jpHuman(max(0, $room)) . ' frei)');
            return;
        }
        $this->lookedAt["r$item"] = $item;
        $all = [];
        $members = jackPlanExpand($cfg, $loc, $first, null, $this->say(), $all);
        if ($members === null) {
            $this->log->warning('Quelle nicht gefunden: ' . $loc->onArray($item));
            foreach ($planned as $x) {
                $dropped[] = $x->rel;
                $this->progress->drop($x);
            }
            return;
        }
        if ($all) {
            $this->sized["r$item"] = [$item, $all];
        }
        // never what went back to the array this very run (by rank: the pool too full) — the plan still counts it on the pool
        $members = array_values(array_filter($members, fn (JackPlanFile $x): bool => !isset($seen["r$x->rel"]) && !isset($this->backWhy['c' . $loc->onCache($x->rel)])));
        usort($members, fn (JackPlanFile $a, JackPlanFile $b): int => jpCmp($a->rel, $b->rel));
        $real = array_sum(array_map(fn (JackPlanFile $x): int => $x->size, $members));
        if ($real !== $bytes || $unsized) {
            if ($room !== null && $real > $room) {
                $wait("[SKIP: Budget] $item (" . jpHuman($real) . ' gemessen, geplant ' . jpHuman($bytes) . ') – passt nicht ins Budget ('
                    . jpHuman(max(0, $room)) . ' frei); der nächste Lauf plant es mit dieser Grösse');
                return;
            }
        }
        if ($planned) {
            $this->progress->expand($planned, $members);
        } else {
            $this->progress->more($members);
        }
        foreach ($members as $x) {
            $seen["r$x->rel"] = true;
            $this->expanded[] = $x;
            $this->runFillOne($loc, $x, $playing, $rootOk, $freeAfter, $fromDisk, $minFree, $jobs, $rels, $dropped, $pending, $lastGroup, $label);
        }
    }

    /**
     * One file of the fill as MediaCache planned it: what plays stays, its share's root, the free space with every planned copy, its
     * source; then a copy job. Its disk is the one Unraid names (system.LOCATION) — USO 2026-12-05: no look at every disk
     * (Locations.on_disk() looked for every /mnt/diskN/<rel>, waking the sleeping ones; a duplicate on two disks is no longer said).
     */
    private function runFillOne(JackPlanLocations $loc, JackPlanFile $f, callable $playing, Closure $rootOk, Closure $freeAfter, bool $fromDisk, float $minFree,
                                array &$jobs, array &$rels, array &$dropped, int &$pending, ?string &$lastGroup, string $label): void
    {
        $cfg = $this->cfg;
        if (!mb_check_encoding($f->rel, 'UTF-8')) {
            // beyond Python (which ends its run on such a name): it stays on the array, so no list ever holds what Python can't read
            $this->log->warning('[SKIP: Dateiname kein UTF-8] ' . mb_scrub($f->rel, 'UTF-8') . ' – bleibt auf dem Array');
            $dropped[] = $f->rel;
            $this->progress->drop($f);
            return;
        }
        if ($playing($f->rel)) {
            $this->log->info("[SKIP: läuft gerade] $f->rel");
            $dropped[] = $f->rel;
            $this->progress->drop($f);
            return;
        }
        $share = explode('/', $f->rel)[0];
        $disk = jackPlanDiskOf($cfg, $f->rel, $this->host);
        if (!$rootOk($share, $disk)) {
            $this->log->warning("[SKIP: Share-Wurzel] $f->rel");
            $dropped[] = $f->rel;
            $this->progress->drop($f);
            return;
        }
        $after = $freeAfter($share, $f->size);
        if ($after < $minFree) {
            $this->log->warning(sprintf('[SKIP: Freiplatz] %s (%s) – danach nur %.1f %% frei, Minimum %s %% (geplante Kopien eingerechnet)',
                $f->rel, jpHuman($f->size), $after, jpFloatG($minFree)));
            $this->waiting++;
            $this->waitingBytes += $f->size;
            $dropped[] = $f->rel;
            $this->progress->drop($f);
            return;
        }
        $src = $fromDisk && $disk !== null ? jackPlanOnDisk($cfg, $disk, $f->rel) : $loc->onArray($f->rel);
        JackPlanArray::saw($src);
        if (!is_file($src)) {
            $this->log->warning("Quelle nicht gefunden: $src");
            $dropped[] = $f->rel;
            $this->progress->drop($f);
            return;
        }
        $disk ??= '?';
        $this->toCache += $f->size;
        $this->fillPlanned++;
        $this->held += $f->size;
        $key = jackPlanGroupKey($f->rel);
        if ($key !== $lastGroup) {
            $this->log->info("[$label -> CACHE] $key   (" . jpStr($f->title) . ')');
            $lastGroup = $key;
        }
        $this->log->info(sprintf('      %10s  %-7s %s', jpHuman($f->size), $disk, $f->rel));
        $pending += $f->size;
        $rels[] = $f->rel;
        $jobs[] = [$f, $src, $disk];
    }

    /**
     * copy_parallel() and the one-by-one loop as one: per source disk a queue, at most $perDisk copies each and $total in all (0 = no limit);
     * a stop asked: no new copy begins, those in flight end; three rsync errors in a row: likewise. The array stopping ends them at once.
     */
    private function copyAll(JackPlanLocations $loc, array $jobs, int $perDisk, int $total, bool $oneByOne): void
    {
        $queues = [];
        foreach ($jobs as $n => [$f, $src, $disk]) {
            $queues[$disk][] = [$f, $src, $disk, $n + 1];
        }
        $count = count($jobs);
        $flight = [];
        $stop = false;
        $perDiskNow = [];
        try {
            $this->copyLoop($loc, $queues, $count, $perDisk, $total, $oneByOne, $flight, $stop, $perDiskNow);
        } finally {
            foreach ($this->procs as $p) {      // an error out of the loop: nothing keeps copying with nobody to check it
                $p->kill();
            }
        }
    }

    private function copyLoop(JackPlanLocations $loc, array $queues, int $count, int $perDisk, int $total, bool $oneByOne, array $flight, bool $stop, array $perDiskNow): void
    {
        while (true) {
            // start what may start: the disk whose next file comes first in the plan
            while (!$stop) {
                if ($total > 0 && count($flight) >= $total) {
                    break;
                }
                $pick = null;
                foreach ($queues as $disk => $q) {
                    if ($q && ($perDiskNow[$disk] ?? 0) < $perDisk && ($pick === null || $q[0][3] < $queues[$pick][0][3])) {
                        $pick = $disk;
                    }
                }
                if ($pick === null) {
                    break;
                }
                if ($this->halt()) {
                    $stop = true;
                    break;
                }
                if ($oneByOne && $this->fillFailures >= 3) {
                    $this->log->error('Drei rsync-Fehler in Folge – Befüllen abgebrochen, Ursache im Log prüfen');
                    $stop = true;
                    break;
                }
                $job = array_shift($queues[$pick]);
                $c = $this->copyStart($loc, $job, $count);
                if ($c === null) {
                    continue;               // ended before a copy began (its folder could not be made)
                }
                $flight[] = $c;
                $perDiskNow[$pick] = ($perDiskNow[$pick] ?? 0) + 1;
            }
            if (!$flight) {
                break;
            }
            $busy = false;
            foreach ($flight as $i => $c) {
                if ($c['proc'] !== null && $c['proc']->poll() && !(isset($c['sync']) && ($this->arrayStop || hrtime(true) >= $c['sync']['until']))) {
                    $busy = true;
                    continue;
                }
                if ($this->copyEnd($loc, $flight[$i], $count)) {
                    $busy = true;           // tried once more: still in flight
                    continue;
                }
                $perDiskNow[$c['disk']]--;
                unset($flight[$i]);
                if (!$oneByOne && $this->fillFailures >= 3 && !$stop) {
                    $stop = true;
                    $this->log->error('Drei rsync-Fehler in Folge – Befüllen abgebrochen (laufende Kopien werden fertig), Ursache im Log prüfen');
                }
            }
            $flight = array_values($flight);
            $this->arrayStopping();
            $this->status->tick();
            if ($busy) {
                usleep(100_000);
            }
        }
    }

    /**
     * copy_one()'s start: the folder like the source's, the progress, rsync started — USO (A1): to the copy's temporary name
     * (jackRunCopyTmp(), $c['dst'] until copyName(); $c['to'] the real one), one a crash left removed first; null when it ended right away
     */
    private function copyStart(JackPlanLocations $loc, array $job, int $count): ?array
    {
        [$f, $src, $disk, $index] = $job;
        $to = $loc->onCache($f->rel);
        $dst = jackRunCopyTmp($to);
        $key = "$index:$f->rel";
        $this->log->info(sprintf('[%d/%d] Start  %-7s %10s  %s', $index, $count, $disk, jpHuman($f->size), $f->rel));
        $this->status->jobStart($key, $f->rel, $disk, $f->size, $index);
        $c = ['f' => $f, 'src' => $src, 'disk' => $disk, 'index' => $index, 'dst' => $dst, 'to' => $to, 'key' => $key, 't0' => microtime(true), 'try' => 0, 'proc' => null];
        $why = null;
        try {
            jackRunMkdirLike(jpPyParent($dst), jpPyParent($src), $this->log);
        } catch (RuntimeException $e) {
            $why = "Ordner nicht angelegt, Quelle bleibt auf dem Array: {$e->getMessage()}";
        }
        clearstatcache(true, $dst);
        // a copy a crash or a kill left under this name (its source is still there): never trusted, and rsync would skip one of the same
        // size and time
        if ($why === null && (file_exists($dst) || is_link($dst)) && !@unlink($dst)) {
            $why = "Rest einer früheren, nicht bestätigten Kopie lässt sich nicht entfernen, Quelle bleibt auf dem Array: $dst";
        }
        if ($why !== null) {
            $this->log->error($why);
            $this->failed('fill', $f->rel);
            $this->status->jobEnd($key, false);
            $this->progress->drop($f);
            return null;
        }
        $c['cmd'] = $this->rsyncCmd($src, $dst);
        $this->log->debug('rsync-Aufruf: ' . implode(' ', $c['cmd']));
        $this->progress->start('fill', $f->rel, $f->size, $to, $f);
        $c['was'] = $this->seen($src);
        $c['proc'] = $this->rsyncStart($c['cmd'], fn (int $done, string $speed, string $eta) => $this->status->jobProgress($key, $done, $speed, $eta));
        return $c;
    }

    /**
     * copy_one()'s end: once more when its temporary file vanished (true: in flight again), else the check, then — USO «sync» — the
     * copy's sync (true: in flight again, the loop goes on with the other copies), and only with that confirmed the source gone, tidied
     */
    private function copyEnd(JackPlanLocations $loc, array &$c, int $count): bool
    {
        $f = $c['f'];
        if (isset($c['sync'])) {
            $s = $c['sync'];
            unset($c['sync']);
            return $this->copyDone($loc, $c, $count, $this->syncEnd($s));
        }
        $p = $c['proc'];
        $rc = $p === null ? 127 : $p->exit();
        $out = $p === null ? 'rsync konnte nicht gestartet werden' : self::rsyncMessages($p);
        if ($p !== null) {
            $this->forget($p);
        }
        clearstatcache(true, $c['dst']);
        if ($c['try'] === 0 && jackRunVanished($rc, $out) && !file_exists($c['dst']) && !$this->halt()) {
            $this->log->warning("Die Kopie von $f->rel verschwand im Ziel vor dem Umbenennen (ein anderes Programm hat sie gelöscht, "
                . 'z. B. ein Abgleich mit --delete) – noch ein Versuch');
            $this->retried++;
            $c['try'] = 1;
            $c['was'] = $this->seen($c['src']);
            $key = $c['key'];
            $c['proc'] = $this->rsyncStart($c['cmd'], fn (int $done, string $speed, string $eta) => $this->status->jobProgress($key, $done, $speed, $eta));
            return true;
        }
        $src = $c['src'];
        $dst = $c['dst'];
        // the array stop's kill came after rsync had put the whole copy under its name: as a stop before its sync (the copy goes, the
        // source stays — copyDone()), never a film on both sides
        if ($rc !== 0 && $this->arrayStop && is_file($dst) && @filesize($dst) === @filesize($src)) {
            $this->log->info("Kopie war vor dem Stoppen des Arrays schon ganz: $f->rel");
            $rc = 0;
        }
        if ($rc !== 0) {
            if ($this->arrayStop) {
                $this->log->warning("Kopie beim Stoppen des Arrays abgebrochen, Quelle bleibt auf dem Array: $f->rel");
            } else {
                $gone = jackRunVanished($rc, $out);
                $this->fillFailures++;
                $this->failed('fill', $f->rel, $gone ? 'vanished' : null);
                if ($gone) {
                    $this->log->error(JACK_RUN_VANISHED_SAID . $f->rel);
                } else {
                    $this->log->error("rsync-Fehler (Code $rc) bei $f->rel: " . trim($out));
                    $this->log->error('Quelle bleibt auf dem Array; Ziel prüfen, sonst liegt die Datei doppelt');
                }
            }
        } else {
            $c['copy'] = $this->seen($dst);
            clearstatcache();
            $a = @filesize($dst);
            $b = @filesize($src);
            if ($a === false || $b === false || $a !== $b) {
                $this->log->error("Grösse stimmt nicht überein nach rsync, Quelle bleibt: $f->rel");
                $this->failed('fill', $f->rel);
            } else {
                $c['size'] = $a;
                return $this->copySync($loc, $c, $count);
            }
        }
        return $this->copyClose($c, $count, false);
    }

    /** The copy's sync (the file at $c['dst'] and its folders) started: true — in flight, the loop goes on with the other copies */
    private function copySync(JackPlanLocations $loc, array &$c, int $count): bool
    {
        $s = $this->syncStart($c['dst'], $loc->cache, $c['f']->rel, $c['size']);
        if (is_string($s)) {
            return $this->copyDone($loc, $c, $count, $s);
        }
        if ($this->syncSoon($s)) {
            return $this->copyDone($loc, $c, $count, $this->syncEnd($s));
        }
        $c['sync'] = $s;
        $c['proc'] = $s['proc'];
        return true;
    }

    /**
     * USO (A1): the copy is sure on the pool under its temporary name, neither side changed — now its real name (never over a file
     * there meanwhile: then the source stays and the copy goes), and that name synced too (copySync()) before the source goes
     */
    private function copyName(JackPlanLocations $loc, array &$c, int $count): bool
    {
        $f = $c['f'];
        $to = $c['to'];
        if (!$this->claimName($c['dst'], $to)) {
            $this->fillFailures++;
            $this->log->error("Kopie bekam ihren Namen nicht (es gibt ihn inzwischen, oder das Umbenennen ging nicht) – Quelle bleibt auf dem Array: $to");
            if (!$this->dropCopy($c['dst'], $c['src'], $f->rel, $c['was'], $c['copy'])) {
                $this->leftThere["r$f->rel"] = $this->leftAt($c);
            }
            $this->failed('fill', $f->rel);
            return $this->copyClose($c, $count, false);
        }
        $c['dst'] = $to;
        $c['named'] = true;
        return $this->copySync($loc, $c, $count);
    }

    /**
     * The copy checked and its sync over ($sync as syncEnd()): confirmed and neither changed meanwhile (asCopied()) — the source gone,
     * tidied; a stop — the copy goes, the source stays (dropCopy()); not confirmed — likewise, and a failed file; changed — both stay,
     * a failed file
     */
    private function copyDone(JackPlanLocations $loc, array &$c, int $count, ?string $sync): bool
    {
        $f = $c['f'];
        $src = $c['src'];
        $dst = $c['dst'];
        $ok = false;
        if ($sync !== null) {
            if ($sync !== 'stop') {
                $this->fillFailures++;
                $this->log->error("Kopie nicht als sicher auf dem Datenträger bestätigt ($sync) – Quelle bleibt auf dem Array: $dst");
            }
            if (!($gone = $this->dropCopy($dst, $src, $f->rel, $c['was'], $c['copy'], $c['to']))) {
                $this->leftThere["r$f->rel"] = $this->leftAt($c);
            }
            if (!$gone || $sync !== 'stop') {
                $this->failed('fill', $f->rel);
            }
        } elseif (!$this->asCopied($src, $c['was'], $dst, $c['copy'])) {
            clearstatcache();
            $this->log->error(is_file($src) ? JACK_RUN_CHANGED_SAID . $dst : 'Die Quelle ist während der Kopie verschwunden – die Kopie bleibt: ' . jackRunTmpSaid($this->copyNamed($dst, $c['to'], $f->rel)));
            $this->leftThere["r$f->rel"] = $this->leftAt($c);
            $this->failed('fill', $f->rel);
        } elseif (!isset($c['named'])) {
            return $this->copyName($loc, $c, $count);
        } else {
            // USO (1.99.8): a copy of this file a mover carried beside its source under the temporary name (a run killed before the
            // rename) — gone while the source it holds nothing more than is still there
            $this->tmpBeside(jackRunCopyTmp($src), $src);
            if (!@unlink($src)) {
                $this->log->error("Quelle konnte nicht gelöscht werden (Datei liegt jetzt doppelt!): $src");
                $this->failed('fill', $f->rel);
            } else {
                $this->fillFailures = 0;       // «in a row»: only a source really gone ends the row, not an rsync whose sync fails after it
                $this->copied++;
                $this->copiedBytes += $f->size;
                $f->onCache = true;
                $ok = true;
                $this->arrayUsed($c['disk']);          // USO: read there, the source deleted on the array
                if ($src === $loc->onArray($f->rel)) {     // through /mnt/user0: on the disk it lay on too
                    jackRunRemoveEmptyOnDisk($this->cfg, $f->rel, $c['disk'], $this->log);
                }
                jackRunRemoveEmptyParents(jpPyParent($src), jackRunDiskRoot($src, $this->cfg, $loc->array, $src !== $loc->onArray($f->rel)), $this->log);
            }
        }
        return $this->copyClose($c, $count, $ok);
    }

    /** Where a copy that stays lies: under its temporary name, or its real one (copyName(), copyNamed()) — for his list */
    private function leftAt(array $c): string
    {
        clearstatcache();
        return is_file($c['dst']) ? $c['dst'] : $c['to'];
    }

    /** A copy's last step: its job and progress closed, said; false — no longer in flight */
    private function copyClose(array $c, int $count, bool $ok): bool
    {
        $f = $c['f'];
        $this->status->jobEnd($c['key'], $ok);
        if ($ok) {
            $this->progress->done($f->size, $f);
            $secs = microtime(true) - $c['t0'];
            $this->log->info(sprintf('[%d/%d] Fertig %-7s %10s in %.0f s (%s/s)  %s', $c['index'], $count, $c['disk'], jpHuman($f->size), $secs,
                jpHuman($secs > 0 ? $f->size / $secs : 0), $f->rel));
        } else {
            $this->progress->drop($f);
        }
        return false;
    }

    /** fill_with_mover(): Array -> Cache through the move binary (one call for all), then the result checked */
    private function fillWithMover(JackPlanLocations $loc, array $jobs): void
    {
        $mover = jackRunMoverBin($this->cfg);
        if ($mover === null) {
            $this->log->error('Kein Unraid move-Binary gefunden (mover_bin in der Config setzen) – nichts kopiert');
            return;
        }
        $bytes = array_sum(array_map(fn (array $j): int => $j[0]->size, $jobs));
        $this->log->info('Befüllen: ' . count($jobs) . ' Dateien (' . jpHuman($bytes) . ') per move-Binary Array -> Cache');
        $this->status->phase('Befüllen (Array -> Cache, move-Binary)', count($jobs), $bytes);
        $tracked = array_map(fn (array $j): array => [$j[1], $j[0]->rel, $j[0]->size, fn (string $rel): array => [$loc->onCache($rel)]], $jobs);
        $onDisk = [];
        foreach ($jobs as [$f, $src, $disk]) {
            if ($src === $loc->onArray($f->rel)) {
                $onDisk["f$f->rel"] = $disk;           // the disk Unraid named in the fill (system.LOCATION)
            }
        }
        $this->runMover($mover, array_map(fn (array $j): string => $j[1], $jobs), $tracked, '-> CACHE', fn (string $rel, int $size) => $this->syncMoved($loc->onCache($rel), $loc->cache, $rel, $size));
        clearstatcache();
        foreach ($jobs as [$f, $src, $disk]) {
            $dst = $loc->onCache($f->rel);
            if (file_exists($dst) && !file_exists($src)) {
                $this->copied++;
                $this->copiedBytes += $f->size;
                $this->progress->done($f->size, $f);
                $f->onCache = true;
                $this->arrayUsed($disk);
                if (isset($onDisk["f$f->rel"])) {
                    jackRunRemoveEmptyOnDisk($this->cfg, $f->rel, $onDisk["f$f->rel"], $this->log);
                }
                jackRunRemoveEmptyParents(jpPyParent($src), jackRunDiskRoot($src, $this->cfg, $loc->array, $src !== $loc->onArray($f->rel)), $this->log);
            } elseif (file_exists($dst) && file_exists($src)) {
                $this->log->error("Datei liegt jetzt doppelt (Quelle nicht entfernt): $f->rel");
                $this->progress->drop($f);
            } else {
                $this->log->warning("Nicht auf den Cache verschoben (in Benutzung, oder das Binary kennt keinen Pool für diesen Share?): $f->rel");
                $this->progress->drop($f);
            }
        }
        if ($this->copied === 0) {
            $this->log->warning('Das move-Binary hat nichts auf den Cache verschoben – fill_tool=rsync verwenden oder mover_debug_level=1 setzen und Log prüfen');
        }
    }

    // ----------------------------------------------------------------- the report

    private static function location(JackPlanGroup $g): string
    {
        $on = count(array_filter($g->files, fn (JackPlanFile $f): bool => $f->onCache));
        return $on === count($g->files) ? 'CACHE' : ($on === 0 ? 'ARRAY' : 'TEILS');
    }

    /** render_groups(): films one by one, series as a block with their episodes in order */
    private function renderGroups(array $groups, string $mark, bool $showFiles, string $indent = '    '): void
    {
        $chains = [];
        foreach ($groups as $g) {
            $chains[$g->chain][] = $g;
        }
        $nFiles = fn (JackPlanGroup $g): string => count($g->files) . ' Datei' . (count($g->files) !== 1 ? 'en' : '');
        foreach ($chains as $chainGroups) {
            $first = $chainGroups[0];
            if (!jpTrue($first->series) && $first->series === null) {
                foreach ($chainGroups as $g) {
                    $this->log->print("$indent$mark " . jpStr($g->title) . '   [' . self::location($g) . '] ' . jpHuman($g->size) . ', ' . $nFiles($g) . "   ($g->source)");
                    foreach ($showFiles ? $g->files : [] as $f) {
                        $this->log->print("$indent  $mark [" . ($f->onCache ? 'CACHE' : 'ARRAY') . '] ' . sprintf('%10s', jpHuman($f->size)) . "  $f->rel");
                    }
                }
                continue;
            }
            $locs = array_unique(array_map(fn (JackPlanGroup $g): string => self::location($g), $chainGroups));
            $total = array_sum(array_map(fn (JackPlanGroup $g): int => $g->size, $chainGroups));
            $this->log->print("$indent$mark " . jpStr($first->series) . "   ($first->source)  " . count($chainGroups) . ' Folge' . (count($chainGroups) !== 1 ? 'n' : '') . ', '
                . jpHuman($total) . '  [' . (count($locs) === 1 ? reset($locs) : 'TEILS') . ']');
            foreach ($chainGroups as $g) {
                $this->log->print("$indent  $mark " . jpStr($g->title) . '   [' . self::location($g) . '] ' . jpHuman($g->size) . ', ' . $nFiles($g) . "   ($g->source)");
                foreach ($showFiles ? $g->files : [] as $f) {
                    $this->log->print("$indent    $mark [" . ($f->onCache ? 'CACHE' : 'ARRAY') . '] ' . sprintf('%10s', jpHuman($f->size)) . "  $f->rel");
                }
            }
        }
    }

    /** report(): on deck per person — films, then series with their episodes, then what is beyond the budget */
    private function report(JackPlanner $planner): void
    {
        $wanted = [];
        foreach ($this->userFilter ?? [] as $u) {
            if (trim($u) !== '') {
                $wanted[mb_strtolower(trim($u))] = true;
            }
        }
        $users = array_values($planner->users);
        usort($users, fn (JackPlanUser $a, JackPlanUser $b): int => jpCmp(implode(', ', $a->servers), implode(', ', $b->servers)) ?: jpCmp(jpLower(jpStr($a->name)), jpLower(jpStr($b->name))));
        if ($wanted) {
            $users = array_values(array_filter($users, function (JackPlanUser $u) use ($wanted): bool {
                foreach ($u->uids as $i) {
                    if (isset($wanted[mb_strtolower(jpStr($i))])) {
                        return true;
                    }
                }
                return isset($wanted[mb_strtolower(jpStr($u->name))]);
            }));
            if (!$users) {
                $this->log->print("\nKein Benutzer passt auf: " . implode(', ', jpSorted(array_map('strval', array_keys($wanted)))));
                $this->log->print('Bekannt: ' . implode(', ', array_map(fn (JackPlanUser $u): string => jpStr($u->name) . ' (' . jpStr($u->uids[0] ?? '') . ')', $planner->users)));
                return;
            }
        }
        $shown = [];
        foreach ($users as $u) {
            $head = '=== ' . jpStr($u->name) . ' @ ' . implode(', ', $u->servers) . ' ===';
            if ($planner->budgetMode && $u->hasCandidates()) {
                $head .= '  Budget: ' . jpHuman($u->bytes) . ' von ' . jpHuman((float) $u->budget) . ' (Filme ' . jpHuman($u->movieBytes) . ', Serien ' . jpHuman($u->seriesBytes) . ')';
            }
            $this->log->print("\n$head");
            if (!$u->hasCandidates()) {
                $this->log->print('  (nichts on deck)');
                continue;
            }
            $movies = array_values(array_filter($u->selected, fn (JackPlanGroup $g): bool => $g->category === 'movie'));
            $series = array_values(array_filter($u->selected, fn (JackPlanGroup $g): bool => $g->category !== 'movie'));
            if ($movies) {
                $this->log->print('  Filme: ' . count($movies) . ' Einträge, ' . jpHuman(array_sum(array_map(fn (JackPlanGroup $g): int => $g->size, $movies))));
                $this->renderGroups($movies, '•', $this->showFiles);
            }
            if ($series) {
                $n = count(array_unique(array_map(fn (JackPlanGroup $g): string => $g->chain, $series)));
                $this->log->print("  Serien: $n Serie" . ($n !== 1 ? 'n' : '') . ', ' . count($series) . ' Folgen, ' . jpHuman(array_sum(array_map(fn (JackPlanGroup $g): int => $g->size, $series))));
                $this->renderGroups($series, '•', $this->showFiles);
            }
            if ($u->skipped) {
                $this->log->print('  Nicht im Budget: ' . count($u->skipped) . ' Einträge, ' . jpHuman(array_sum(array_map(fn (JackPlanGroup $g): int => $g->size, $u->skipped)))
                    . '  (bleiben auf dem Array bzw. werden zurückgeräumt)');
                $this->renderGroups($u->skipped, '✗', $this->showFiles);
            }
            foreach ($u->selected as $g) {
                foreach ($g->files as $f) {
                    $shown["f$f->rel"] = true;
                }
            }
        }
        $files = $wanted ? array_values(array_filter($planner->files, fn (JackPlanFile $f): bool => isset($shown["f$f->rel"]))) : array_values($planner->files);
        $onC = array_sum(array_map(fn (JackPlanFile $f): int => $f->onCache ? $f->size : 0, $files));
        $onA = array_sum(array_map(fn (JackPlanFile $f): int => $f->onCache ? 0 : $f->size, $files));
        $this->log->print("\n" . ($wanted ? 'Auswahl' : 'Gesamt') . ': ' . count($files) . ' Dateien – auf dem Cache ' . jpHuman($onC) . ', noch auf dem Array ' . jpHuman($onA)
            . ', zusammen ' . jpHuman($onC + $onA));
        if (!$wanted && $planner->budgetMode) {
            if (($reserve = jackPlanReserveSaid($this->cfg)) !== '') {
                $this->log->print($reserve);              // USO: the room «live» keeps, once (1.97.4)
            }
            $this->log->print('Budget: ' . jpHuman(jackPlanRunBudget($this->cfg)) . ' für ' . count(array_filter($planner->users, fn (JackPlanUser $u): bool => $u->hasCandidates()))
                . ' aktive Benutzer');
        }
        $this->log->print('Exclude-Liste: ' . $this->paths->exclude . ' (' . count(jackRunReadExclude($this->paths->exclude)) . " Einträge)\n");
    }

    // ----------------------------------------------------------------- right before acting

    /**
     * What plays right now. From recorded answers (--tape, the tests) the plan saw the sessions of their moment: the servers are asked
     * once more — what plays now is added to what the plan protects, never taken from it. A server not answering: the tape's sessions
     * stand, said. Without a tape the plan asked just now. [playing(rel), the live rels or null]
     */
    private function playingNow(Closure $planned, bool $plannedOk): array
    {
        if (!$this->host->plan instanceof JackPlanTape) {
            return [$planned, null];
        }
        [$rels, $names, $ok, $unnamed] = jackPlanSessions($this->cfg, $this->liveHost(), $this->plexTv);
        if (!$ok && $plannedOk) {          // a server the plan already saw silent was said then (and its plan is incomplete)
            $this->log->warning('Was gerade läuft, jetzt nicht von jedem Medienserver erfahren – es gilt zusätzlich, was die aufgezeichneten Antworten sahen');
        }
        $live = fn (string $rel): bool => $unnamed || isset($rels["r$rel"]) || isset($names[jpName($rel)]);
        return [fn (string $rel): bool => $planned($rel) || $live($rel), jpSorted(array_map('strval', array_values($rels)))];
    }

    /** The cleanup's candidates that still may go back: what plays now stays (protected); an entry with «..» never leaves its place */
    private function stillMayGoBack(JackPlanLocations $loc, array $candidates, array $sizes, array &$protected, Closure $playing): array
    {
        $out = [];
        foreach ($candidates as $p) {
            $rel = (string) jpRelative($p, $loc->cache);
            if (in_array('..', explode('/', $rel), true)) {
                $this->log->warning("Exclude-Eintrag mit «..» – bleibt, wo er ist: $p");
                $protected["p$p"] = $p;
                continue;
            }
            if ($playing($rel)) {
                $this->log->info("[BLEIBT: läuft gerade] $rel");
                $protected["p$p"] = $p;
                continue;
            }
            $out[] = $p;
        }
        return $out;
    }

    // ----------------------------------------------------------------- the run

    public function execute(): int
    {
        $state = 'abgebrochen (Fehler)';
        try {
            $rc = $this->executeInner();
            $state = 'fertig';
            return $rc;
        } finally {
            $this->status->finish($state);
        }
    }

    private function executeInner(): int
    {
        $cfg = $this->cfg;
        $this->log->info('=== MediaCache ' . JACK_RUN_SOURCE . ' (PHP) – Modus: ' . strtoupper($this->mode) . ' ===');
        if (jackRunMoverRunning($this->moverPid)) {
            $this->log->warning('Der reguläre Unraid-Mover läuft gerade – Cleanup könnte mit ihm kollidieren (nur Log-Meldungen, kein Datenrisiko)');
        }
        if ($this->mode === 'release') {
            return $this->release();
        }
        if ($this->mode === 'live') {
            return $this->fetchLive();
        }
        $noFill = ($this->env['MEDIACACHE_NO_FILL'] ?? '') === '1';
        $d = jackPlanDecide($cfg, $this->env, $this->host, $this->plexTv, $this->say(), $this->mode !== 'report', $this->runMode && !$noFill);
        $this->planner = $d['planner'];
        $this->backWhy = $d['back_why'] ?? [];          // the report decides no give-back
        $files = $d['files'];
        $this->result['on_deck'] = ['files' => count($files), 'bytes' => array_sum(array_map(fn (JackPlanFile $f): int => $f->size, $files)),
                                    'on_cache' => count(array_filter($files, fn (JackPlanFile $f): bool => $f->onCache))];
        if ($d['not_in_budget'] !== null) {
            $this->result['not_in_budget'] = $d['not_in_budget'];
        }
        if ($this->mode === 'report') {
            $this->report($d['planner']);
            $this->collectThemes(true);
            $this->result['themes'] = $this->themes->result;
            return 0;
        }
        if (!$noFill) {
            $this->progress->planFill($d['planner'], $files);
        }
        // the plan as decided, before anything moves (a copy marks its file on the pool): the fill's part is added after it
        $decided = jackPlanDoc($d, ['rels' => [], 'dropped' => [], 'bytes' => 0, 'waiting' => 0, 'waiting_bytes' => 0, 'held' => $d['held'], 'sim_delta' => 0]);
        $loc = $d['loc'];
        $protected = $d['protected'];
        $this->held = $d['held'];
        $this->givenBack = $d['given_back'];
        $this->givenBackBytes = $d['given_back_bytes'];
        $this->givenList = $d['given_list'];
        $this->host->live = true;            // the plan stands: from here on the pool's numbers are measured for real
        $incomplete = $d['incomplete'];
        $this->unnamedResult($d, $d['silent']);
        $fill = ['rels' => [], 'dropped' => []];
        $simDelta = $d['cleanup'] ? $d['to_array'] : 0;
        if (!$this->runMode) {
            if (!$incomplete) {
                $this->cleanup($loc, $d['cleanup'], $d['to_array'], $d['cleanup_sizes'], $protected, $d['back_why']);
            }
            $dry = jackPlanDryFill($d, $this->host, $this->say(),
                fn (string $share, array &$roots): bool => jackRunShareRoot($cfg, $loc->cache, $loc->array, $share, false, $this->log, $roots, $this->env));
            $this->toCache = $dry['bytes'];
            $this->fillPlanned = count($dry['rels']);
            $this->held = $dry['held'];
            $this->waiting = $dry['waiting'];
            $this->waitingBytes = $dry['waiting_bytes'];
            // USO (2026-12-05, review): what the Probelauf can't count yet — items whose other files are counted when fetched (nothing
            // remembered of them), items no size is known of (left out)
            $this->unmeasured = $dry['unmeasured'];
            $this->unsizedLeft = $d['planner']->unsized();
            if ($noFill) {
                $this->log->info("Nur freigeben (MEDIACACHE_NO_FILL): nichts geholt – $this->waiting Dateien (" . jpHuman($this->waitingBytes) . ') warten auf dem Array');
            }
            $this->collectThemes(true);
            $this->log->info("Dry-Run: $this->cleanupPlanned Dateien (" . jpHuman($this->toArray) . ") würden aufs Array, $this->fillPlanned Dateien ("
                . jpHuman($this->toCache) . ') auf den Cache – nichts verändert');
            $this->planDoc = jackPlanDoc($d, $dry);
            $this->resultEnd($protected, $incomplete);
            return 0;
        }
        // what plays right now (from recorded answers the plan is older): the plan stays, this only protects more
        [$playing, $sessionsLive] = $this->playingNow($d['playing'], $d['sessions_ok']);
        $cleanup = $this->stillMayGoBack($loc, $d['cleanup'], $d['cleanup_sizes'], $protected, $playing);
        $decided['sessions_live'] = $sessionsLive;
        // USO (1.99.8): copies under a temporary name the plan passed over or his list holds — gone where their real name lies beside
        // them and they hold nothing more, the others named
        $listedTmps = array_values(array_filter(array_map('strval', $d['list']), 'jackPlanCopyTmp'));
        $this->tmpsLook($loc, $listedTmps, false, $files);
        try {
            if (!$incomplete) {
                $this->cleanup($loc, $cleanup, array_sum(array_map(fn (string $p): int => (int) @filesize($p), $cleanup)), $d['cleanup_sizes'], $protected, $d['back_why']);
            }
            // theme.mp3 before the fill (2026-12-05: after it, a pool held at the limit by the joint run left them only crumbs —
            // 1053, 177, 34 fetched, 2154 waiting): the small files get the room first, the fill measures the pool after them.
            // Only when the list is written afterwards (else a fetched theme.mp3 would stand in no list) — known here already:
            // nothing but the `finally` below writes it
            $this->collectThemes(!($incomplete && !file_exists($this->paths->exclude)));
            if ($noFill) {
                clearstatcache();
                foreach ($files as $f) {
                    if (!file_exists($loc->onCache($f->rel))) {
                        $this->waiting++;
                        $this->waitingBytes += $f->size;
                    }
                }
                $this->log->info("Nur freigeben (MEDIACACHE_NO_FILL): nichts geholt – $this->waiting Dateien (" . jpHuman($this->waitingBytes) . ') warten auf dem Array');
            } else {
                $this->progress->phase('fill');
                $fill = $this->fill($loc, $files, $playing);
            }
            $this->tmpsLook($loc, $listedTmps, true);   // those the fill's listings passed over too; the ones still without their real name named
        } catch (Throwable $e) {
            // beyond Python (whose list then holds only what it got to): an error midway keeps every entry still on the pool listed
            foreach ($d['list'] as $p) {
                if (file_exists(jpNorm($p))) {
                    $protected["p$p"] = $p;
                }
            }
            throw $e;
        } finally {
            $this->progress->phase('done');
            clearstatcache();
            $onCache = [];
            foreach (array_merge($files, $this->expanded) as $f) {         // with what the fill found for the pending items it took
                if (file_exists($loc->onCache($f->rel))) {
                    $onCache[] = $loc->onCache($f->rel);
                }
            }
            if ($incomplete && !file_exists($this->paths->exclude)) {
                // no list yet and the plan incomplete: what lies on the pool is unknown, an empty list would give it all free — none written
                $this->log->warning('Planung unvollständig und noch keine Exclude-Liste – sie wird nicht angelegt; der nächste vollständige Lauf schreibt sie');
            } else {
                // a copy that stayed (not confirmed, or something changed — under its temporary name too): listed where it lies, so no
                // gather takes it for a duplicate and no mover moves it
                $left = array_values(array_filter($this->leftThere, fn (string $p): bool => file_exists($p)));
                $this->writeList(array_merge($onCache, array_values($protected), $left));
            }
            if (!$noFill) {
                $this->writeLook($d['planner']->look, $files, $loc, $incomplete, $d['planner']->seed, $d['back_why']);
                $this->saveSizes($d['planner']->items, $incomplete);
            }
            $this->planDoc = jackPlanClean(['fill' => ['rels' => $fill['rels'], 'dropped' => $fill['dropped'], 'bytes' => $this->toCache, 'waiting' => $this->waiting,
                'waiting_bytes' => $this->waitingBytes], 'sim_delta' => $simDelta - $this->toCache]) + $decided;
            $this->planDoc['give_back']['held'] = $this->held;
        }
        $excl = jackRunReadExclude($this->paths->exclude);
        $this->log->info("Ergebnis Cleanup:  $this->movedBack von $this->cleanupPlanned Dateien aufs Array verschoben (" . jpHuman($this->movedBackBytes) . ' von ' . jpHuman($this->toArray) . ')');
        $this->log->info("Ergebnis Befüllen: $this->copied von $this->fillPlanned Dateien auf den Cache kopiert (" . jpHuman($this->copiedBytes) . ' von ' . jpHuman($this->toCache) . ')');
        $this->log->info('Exclude-Liste: ' . count($excl) . ' Einträge' . ($protected ? ', davon ' . count($protected) . ' geschützt (laufen gerade oder konnten nicht verschoben werden)' : ''));
        $this->resultEnd($protected, $incomplete);
        if ($this->stopped) {
            $this->log->info('Angehalten nach der aktuellen Datei (MEDIACACHE_STOP) – der nächste Lauf macht weiter');
        }
        return $this->stopped ? 3 : 0;
    }

    /**
     * USO (2026-12-05): JACK_PLAN_LOOK anew after a fill — the items of this plan the fill took only part of (a file of it on the pool,
     * another still on the array: stopped, no room, playing …), and those marked before that it didn't look at; an item no longer
     * planned drops out (an incomplete plan keeps every mark). Written only when it changed. $seeded: this fill marked every item on the
     * pool once (the first after the update) — said in the file from now on. $backWhy: what went back by rank — an item it split (part of
     * it still on the pool) is marked too.
     *
     * @param array<string, string> $before
     */
    private function writeLook(array $before, array $files, JackPlanLocations $loc, bool $incomplete, bool $seeded = false, array $backWhy = []): void
    {
        $planned = [];
        foreach ($files as $f) {
            if ($f->itemRel !== '') {
                $planned["r$f->itemRel"] = true;
            }
        }
        $marks = [];
        foreach ($before as $k => $rel) {
            if (!isset($this->lookedAt[$k]) && ($incomplete || isset($planned[$k]))) {
                $marks[$k] = $rel;
            }
        }
        $there = $left = [];
        clearstatcache();
        foreach ($this->expanded as $x) {
            if (file_exists($loc->onCache($x->rel))) {
                $there["r$x->itemRel"] = true;
            } else {
                $left["r$x->itemRel"] = $x->itemRel;
            }
        }
        foreach ($left as $k => $rel) {
            if (isset($there[$k]) || isset($before[$k])) {
                $marks[$k] = $rel;
            }
        }
        $back = $kept = [];
        foreach ($files as $f) {
            if ($f->onCache && $f->itemRel !== '') {
                if (isset($backWhy['c' . $loc->onCache($f->rel)])) {
                    $back["r$f->itemRel"] = $f->itemRel;
                } elseif (file_exists($loc->onCache($f->rel))) {
                    $kept["r$f->itemRel"] = true;
                }
            }
        }
        foreach ($back as $k => $rel) {
            if (isset($kept[$k])) {
                $marks[$k] = $rel;
            }
        }
        $this->saveLook($before, $marks, $seeded || jackPlanLookSeeded($this->paths->look));
    }

    /** JACK_PLAN_LOOK written when the marks changed (none and never seeded: the file goes; `seeded` once true stays) */
    private function saveLook(array $before, array $marks, bool $seeded = false): void
    {
        ksort($before, SORT_STRING);
        ksort($marks, SORT_STRING);
        if ($marks === $before && $seeded === jackPlanLookSeeded($this->paths->look)) {
            return;
        }
        try {
            if (!$marks && !$seeded) {
                @unlink($this->paths->look);
                return;
            }
            writeAtomic($this->paths->look, jackRunJson(['v' => 1, 'items' => array_values($marks)] + ($seeded ? ['seeded' => true] : [])) . "\n", 0600, 0, 0);
        } catch (Throwable $e) {
            $this->log->warning("Merkliste (was noch auf dem Array liegt) nicht geschrieben: {$e->getMessage()}");
        }
    }

    /**
     * USO (2026-12-05, review): JACK_PLAN_SIZES anew — what each item a copy saw whole really holds (this run's), beside what was
     * remembered of the items this plan made ($items; an incomplete plan or the live fetch keep every item); the plan's items first,
     * at most JACK_PLAN_SIZES_MAX. Written only when it changed.
     *
     * @param array<string, string>|null $items null: keep every remembered item
     */
    private function saveSizes(?array $items, bool $incomplete): void
    {
        if (!$this->sized && $items !== null && $incomplete) {
            return;
        }
        $before = jackPlanReadSizes($this->paths->sizes);
        $keep = [];
        foreach ($before as $k => $files) {
            if ($items === null || $incomplete || isset($items[$k])) {
                $keep[$k] = $files;
            }
        }
        foreach ($this->sized as $k => [, $files]) {
            ksort($files, SORT_STRING);
            $keep[$k] = $files;
        }
        if (count($keep) > JACK_PLAN_SIZES_MAX) {
            $mine = array_intersect_key($keep, ($items ?? []) + $this->sized);
            $keep = array_slice($mine + $keep, 0, JACK_PLAN_SIZES_MAX, true);
        }
        ksort($keep, SORT_STRING);
        ksort($before, SORT_STRING);
        if ($keep === $before) {
            return;
        }
        $out = [];
        foreach ($keep as $k => $files) {
            $out[substr((string) $k, 1)] = (object) $files;
        }
        try {
            if (!$out) {
                @unlink($this->paths->sizes);
                return;
            }
            writeAtomic($this->paths->sizes, jackRunJson(['v' => 1, 'items' => (object) $out]) . "\n", 0600, 0, 0);
        } catch (Throwable $e) {
            $this->log->warning("Grössen der Titel (was jeder wirklich umfasst) nicht geschrieben: {$e->getMessage()}");
        }
    }

    /** USO (1.97.4): an array disk the run read from or wrote to — '?' (not known) and anything but «diskN» count as not known */
    private function arrayUsed(?string $disk): void
    {
        $this->arrayChanged = true;
        if (is_string($disk) && preg_match('/^disk\d{1,3}$/D', $disk)) {
            $this->arrayDisks[$disk] = true;
        } else {
            $this->arrayUnknown = true;
        }
    }

    /**
     * USO (1.97.4): the disks what went back now lies on — Unraid's system.LOCATION through /mnt/user (no other disk asked),
     * at most JACK_RUN_BACK_LOOK files; beyond that, or one not answered: not known
     */
    private function arrayBackDisks(): void
    {
        foreach ($this->backRels as $i => $rel) {
            $this->arrayUsed($i < JACK_RUN_BACK_LOOK ? jackRunLiveDiskOf($this->cfg, $rel) : null);
            if ($i >= JACK_RUN_BACK_LOOK) {
                break;
            }
        }
        $this->backRels = [];
    }

    /** USO (1.97.4): the run's `array` — {disks, changed, unknown} (`run_sleep`: jackRunSleepDue()) */
    private function arrayResult(): array
    {
        $this->arrayBackDisks();
        $t = $this->themes->result;
        if ((int) ($t['fetched'] ?? 0) > 0) {
            foreach (is_array($t['disks'] ?? null) && $t['disks'] ? $t['disks'] : [null] as $d) {
                $this->arrayUsed(is_string($d) ? $d : null);
            }
        }
        $disks = array_keys($this->arrayDisks);
        natsort($disks);
        return ['disks' => array_values(array_map('strval', $disks)), 'changed' => $this->arrayChanged, 'unknown' => $this->arrayUnknown];
    }

    /** USO (2.0.3): how many titles played whose file nobody named (nothing went back), and whether a server was silent besides */
    private function unnamedResult(array $d, bool $silent): void
    {
        if ($d['unnamed']) {
            $this->result['playing_unnamed'] = count($d['unnamed']);
            $this->result['playing_unnamed_titles'] = array_map(fn (string $t): string => mb_substr($t, 0, 120), array_slice(array_values(array_unique($d['unnamed'])), 0, 3));
            $this->result['server_silent'] = $silent;
        }
    }

    private function resultEnd(array $protected, bool $incomplete): void
    {
        $this->result['cleanup'] = ['planned' => $this->cleanupPlanned, 'done' => $this->movedBack, 'bytes_planned' => $this->toArray, 'bytes_done' => $this->movedBackBytes];
        $this->result['fill'] = ['planned' => $this->fillPlanned, 'done' => $this->copied, 'bytes_planned' => $this->toCache, 'bytes_done' => $this->copiedBytes];
        if (!$this->runMode && ($this->unmeasured > 0 || $this->unsizedLeft > 0)) {
            $this->result['fill'] += ['unmeasured' => $this->unmeasured, 'unsized' => $this->unsizedLeft];      // USO: the Probelauf's line says them
        }
        $this->result['protected'] = count($protected);
        $this->result['incomplete'] = $incomplete;
        $this->result['failed'] = $this->failedFiles + ['files' => $this->failedList, 'retried' => $this->retried];
        $this->result['themes'] = $this->themes->result;
        if ($this->runMode) {
            $this->result['array'] = $this->arrayResult();
        }
        if ($this->officePool) {
            $this->result['pool'] = ['keep' => $this->keep, 'held' => $this->held, 'waiting' => $this->waiting, 'waiting_bytes' => $this->waitingBytes];
            $this->result['give_back'] = ['files' => $this->givenBack, 'bytes' => $this->givenBackBytes, 'items' => $this->givenList];
        }
    }

    /** release(): everything back to the array — the cleanup over the whole list, no fill; what plays stays. The list then holds what stays */
    private function release(): int
    {
        $d = jackPlanReleaseDecide($this->cfg, $this->env, $this->host, $this->plexTv, $this->say());
        $this->host->live = true;
        $previous = jackRunReadExclude($this->paths->exclude);
        $protected = $d['protected'];
        [$playing, $sessionsLive] = $this->playingNow($d['playing'], $d['sessions_ok']);
        $cleanup = $this->stillMayGoBack($d['loc'], $d['cleanup'], $d['cleanup_sizes'], $protected, $playing);
        $left = [];
        try {
            $this->cleanup($d['loc'], $cleanup, array_sum(array_map(fn (string $p): int => (int) @filesize($p), $cleanup)), $d['cleanup_sizes'], $protected, []);
        } finally {
            $this->progress->phase('done');
            clearstatcache();
            foreach ($previous as $p) {
                if (file_exists(jpNorm($p))) {
                    $left[] = $p;
                }
            }
            if ($left || file_exists($this->paths->exclude)) {     // no list before: none made, not even an empty one
                $this->writeList($left);
            }
            if (!$this->keepThemes) {
                $this->themes->off();
            }
            $this->planDoc = jackPlanReleaseDoc($d) + ['sessions_live' => $sessionsLive];
        }
        $this->log->info("Ergebnis Zurückbringen: $this->movedBack von $this->cleanupPlanned Dateien aufs Array verschoben (" . jpHuman($this->movedBackBytes) . ' von ' . jpHuman($this->toArray) . ')');
        $this->log->info('Exclude-Liste: ' . count($left) . ' Einträge' . ($left ? ' (liegen weiter auf dem Cache)' : ''));
        $this->result['cleanup'] = ['planned' => $this->cleanupPlanned, 'done' => $this->movedBack, 'bytes_planned' => $this->toArray, 'bytes_done' => $this->movedBackBytes];
        $this->result['fill'] = ['planned' => 0, 'done' => 0, 'bytes_planned' => 0, 'bytes_done' => 0];
        $this->result['protected'] = count($left);
        $this->result['incomplete'] = !$d['sessions_ok'];
        $this->unnamedResult($d, !$d['sessions_ok']);
        $this->result['failed'] = $this->failedFiles + ['files' => $this->failedList, 'retried' => $this->retried];
        $this->result['themes'] = $this->themes->result + ['kept' => $this->keepThemes];
        return $this->stopped ? 3 : 0;
    }

    /**
     * USO «live» (beyond Python; agent/desks/jack-live.php): the ONE file that plays right now from the array disk it lies on
     * (its disk known from system.LOCATION — no other disk is looked at) onto the pool, with the run's own copy routine
     * (copyAll(): rsync to a temporary name, the size check, then the source deleted; the array stop ends it at once), under
     * the run's lock. The same checks as the fill: the share's root on the pool, the free space after it (Ms. Moverelli's limit
     * or his minimum), and his budget in total (what his list holds on the pool and this file). Fetched: onto his list (its
     * files' section; the themes' section as it was). Nothing is planned, nothing given back. Result `live`: {rel, disk, bytes,
     * done, why?, disks?, disk_unknown?} — why: name, source, on_pool, share_root, room, budget, copy; disks: the array disks
     * the moved files were read from (round 13), disk_unknown: one of them not known.
     */
    private function fetchLive(): int
    {
        $cfg = $this->cfg;
        $rel = $this->liveRel;
        $disk = $this->liveDisk;
        $loc = new JackPlanLocations($cfg, $cfg['instances'][0]['_mappings']);
        $src = jackRunLiveOnDisk($cfg, $disk, $rel);
        $dst = $loc->onCache($rel);
        $take = [];
        $sum = fn (array $gs): int => array_sum(array_map(fn (array $g): int => array_sum(array_map(fn (array $j): int => $j[0]->size, $g)), $gs));
        $this->result['live'] = ['rel' => $rel, 'disk' => $disk, 'bytes' => 0, 'done' => false];
        $this->result['fill'] = ['planned' => 0, 'done' => 0, 'bytes_planned' => 0, 'bytes_done' => 0];
        $why = null;
        clearstatcache();
        $size = is_file($src) && !is_link($src) ? (int) filesize($src) : null;
        $this->host->live = true;
        if ($rel === '' || !mb_check_encoding($rel, 'UTF-8') || in_array('..', explode('/', $rel), true) || !preg_match('/^disk\d{1,3}$/D', $disk)) {
            $why = 'name';
        } elseif ($size === null) {
            $why = 'source';
        } elseif (file_exists($dst)) {
            $why = 'on_pool';
        } else {
            $share = explode('/', $rel)[0];
            $roots = [];
            try {
                $rootOk = jackRunShareRoot($cfg, $loc->cache, $loc->array, $share, true, $this->log, $roots, $this->env);
            } catch (JackPlanCrash $e) {
                throw $e;
            } catch (RuntimeException $e) {
                $this->log->error("Share-Wurzel nicht angelegt: {$e->getMessage()}");
                $rootOk = false;
            }
            $held = 0;
            foreach (jackRunExcludeSections($this->paths->exclude)[0] as $p) {
                $held += (int) @filesize(jpNorm($p));
            }
            $shareRoot = jpJoin($loc->cache, $share);
            // room and budget for $bytes more, before the first byte (round 6: for the whole set) — the WHOLE budget (1.97.4: the
            // room `live_reserve` keeps is what the regular run leaves free for this, jackPlanRunBudget())
            $fits = function (int $bytes) use ($loc, $rootOk, $shareRoot, $held, $cfg): ?string {
                $after = jackPlanFreeAfter($loc->cache, $bytes, 0, $this->host);
                if ($rootOk && is_dir($shareRoot)) {
                    $after = min($after, jackPlanFreeAfter($shareRoot, $bytes, 0, $this->host));
                }
                return match (true) {
                    !$rootOk => 'share_root',
                    $after < (float) $cfg['min_free_percent'] => 'room',
                    $cfg['cache_budget_bytes'] > 0 && $held + $bytes > $cfg['cache_budget_bytes'] => 'budget',
                    default => null,
                };
            };
            [$groups, $cap] = $this->liveSet($rel, $size, $src, $disk);
            $why = $fits($sum([$groups[0]]));
            $take = [$groups[0]];
            $rest = array_slice($groups, 1);
            if ($why === null && $rest) {
                if ($cap !== null) {
                    // the runs' number of next episodes: the whole set, or the playing item's set alone
                    if ($fits($sum($groups)) === null) {
                        $take = $groups;
                    }
                } else {
                    // the runs' «the budget decides»: the next episodes in order, as long as they fit
                    foreach ($rest as $g) {
                        if ($fits($sum([...$take, $g])) !== null) {
                            break;
                        }
                        $take[] = $g;
                    }
                }
                $this->result['live']['cut'] = count($take) < count($groups);
            }
        }
        if ($why !== null) {
            $this->log->warning("[LIVE: SKIP $why] $rel ($disk)");
            $this->result['live']['why'] = $why;
            return 0;
        }
        $jobs = array_merge(...$take);
        $total = $sum($take);
        $this->result['live']['bytes'] = $size;
        $this->result['live'] += ['files' => 0, 'episodes' => 0, 'bytes_all' => 0];
        $this->toCache = $total;
        $this->fillPlanned = count($jobs);
        $this->log->info("[LIVE -> CACHE] $rel (" . jpHuman($size) . ", $disk) – läuft gerade" . (count($jobs) > 1
            ? sprintf(' – mit %d weiteren Dateien, %d Folge(n) danach, zusammen %s', count($take[0]) - 1, count($take) - 1, jpHuman($total)) : ''));
        $this->status->phase('Live (Array -> Cache)', count($jobs), $total);
        // the playing file first; as soon as it is on the pool and checked the result says so (the job switches then), then the rest
        // one by one — a stop asked or the array stopping: nothing new begins, what is done stays done
        $readFrom = [];          // the array disks read from (round 13: the job puts them to sleep afterwards)
        foreach ($take as $gi => $g) {
            $all = true;
            foreach ($g as $ji => [$f, $fsrc, $fdisk]) {
                if (($gi > 0 || $ji > 0) && $this->halt()) {
                    $all = false;
                    break 2;
                }
                // a file read through the array view: its disk asked before the copy (afterwards it lies on the pool)
                $from = $fdisk !== '?' ? $fdisk : jackRunLiveDiskOf($cfg, $f->rel);
                $this->copyAll($loc, [[$f, $fsrc, $fdisk]], 1, 1, true);
                $fdst = $loc->onCache($f->rel);
                $list = function (?string $at = null) use ($fdst): void {
                    [$files, $themes] = jackRunExcludeSections($this->paths->exclude);
                    $at ??= $fdst;
                    $files["e$at"] = $at;
                    jackRunWriteExclude($this->paths->exclude, array_merge(array_values($files), array_values($themes)), array_values($themes));
                };
                if (!$f->onCache) {
                    $all = false;
                    if (isset($this->leftThere["r$f->rel"])) {
                        $list($this->leftThere["r$f->rel"]);   // maybe the newer one, or the only one (under its temporary name, too): on his list no gather takes it for a duplicate of the same size, no mover for its own
                    }
                    if ($gi === 0 && $ji === 0) {
                        $this->result['live']['why'] = $this->hardStop ? 'run_next' : ($this->arrayStop ? 'array' : 'copy');
                        break 2;
                    }
                    continue;
                }
                $list();
                $this->result['live']['bytes_all'] += $f->size;
                if ($from !== null) {
                    $readFrom[$from] = true;
                    $this->result['live']['disks'] = array_keys($readFrom);
                } else {
                    $this->result['live']['disk_unknown'] = true;      // its disk not known: not put to sleep afterwards
                }
                if ($fdisk !== $disk) {
                    $this->result['live']['other_disk'] = true;     // read from another array disk: it woke for this
                }
                if ($gi === 0 && $ji === 0) {
                    $this->result['live']['done'] = true;
                    $this->log->info("Live: $rel liegt jetzt auf dem Cache und steht in der Exclude-Liste");
                    jackRunWriteResult($this->paths, $this->log, $this->result + ['result' => 'running']);
                } elseif ($gi === 0) {
                    $this->result['live']['files']++;
                }
            }
            if ($gi > 0 && $all) {
                $this->result['live']['episodes']++;
            }
        }
        // USO (2026-12-05): an item it fetched only part of (the playing file alone — its other files unknown here —, a stop, a copy
        // that failed): the next fill looks for the rest on the array (JACK_PLAN_LOOK); the plan itself reads no array for it
        $there = $left = [];
        foreach ($take as $g) {
            foreach ($g as [$f]) {
                if ($f->onCache) {
                    $there["r$f->itemRel"] = true;
                } else {
                    $left["r$f->itemRel"] = $f->itemRel;
                }
            }
        }
        if (!$this->liveKnown) {
            $left["r$rel"] = $rel;
        }
        $before = jackPlanReadLook($this->paths->look);
        $marks = $before;
        foreach ($there as $k => $_) {
            if (isset($left[$k])) {
                $marks[$k] = $left[$k];
            } else {
                unset($marks[$k]);
            }
        }
        $this->saveLook($before, $marks, jackPlanLookSeeded($this->paths->look));
        $this->saveSizes(null, false);          // what it found the item holds (liveSet()): the next plan counts it so
        $this->result['fill'] = ['planned' => count($jobs), 'done' => $this->copied, 'bytes_planned' => $total, 'bytes_done' => $this->copiedBytes];
        $this->result['failed'] = $this->failedFiles + ['files' => $this->failedList, 'retried' => $this->retried];
        return $this->stopped ? 3 : 0;
    }

    /**
     * The live fetch's set (round 6): what a run takes for the playing item (JackPlanner::liveGroups() — the runs' own rules) as
     * copy jobs per group, only what still lies on the array; the playing file first, from its disk. MEDIACACHE_LIVE_ITEM (the
     * job: the session's item — inst, uid, id, kind, path, name, series_id, series, season, episode) missing, not in its shape,
     * or not this file: the playing file alone. The other files are read like a run with array_source «user0» reads them.
     *
     * @return array{list<list<array{JackPlanFile, string, string}>>, ?int} the groups, the runs' cap of next episodes
     */
    private function liveSet(string $rel, int $size, string $src, string $disk): array
    {
        $first = [new JackPlanFile($rel, $size, false, null, 'live', jpName($rel), 0, ''), $src, $disk];
        $first[0]->itemRel = $rel;
        $alone = [[[$first]], 0];
        $it = json_decode((string) ($this->env['MEDIACACHE_LIVE_ITEM'] ?? ''), true);
        $inst = is_array($it) && is_int($it['inst'] ?? null) ? ($this->cfg['instances'][$it['inst']] ?? null) : null;
        if (!is_array($inst) || !is_string($it['path'] ?? null) || !is_string($it['id'] ?? null) || !is_string($it['uid'] ?? null)) {
            return $alone;
        }
        $item = new stdClass();
        $item->Id = $it['id'];
        $item->Path = $it['path'];
        $item->LocationType = 'FileSystem';
        $item->Name = is_string($it['name'] ?? null) ? $it['name'] : '?';
        $item->Type = match ($it['kind'] ?? '') { 'movie' => 'Movie', 'episode' => 'Episode', default => 'Video' };
        if ($item->Type === 'Episode') {
            $item->SeriesId = is_string($it['series_id'] ?? null) ? $it['series_id'] : '';
            $item->SeriesName = is_string($it['series'] ?? null) ? $it['series'] : '?';
            $item->ParentIndexNumber = is_int($it['season'] ?? null) ? $it['season'] : null;
            $item->IndexNumber = is_int($it['episode'] ?? null) ? $it['episode'] : null;
        }
        $planner = new JackPlanner($this->cfg, $this->host, $this->plexTv);
        $planner->say = $this->say();
        $planner->sizes = jackPlanReadSizes($this->paths->sizes);
        $planner->sizeAtFill = true;          // a fetch: an item no size is known of is measured here
        $loc = new JackPlanLocations($this->cfg, $inst['_mappings'], $inst['_skip']);
        try {
            if ($loc->relFromDocker($item->Path) !== $rel) {
                return $alone;
            }
            $api = JackPlanServer::forInstance($inst, $this->cfg['api_timeout'], $this->host, $this->plexTv);
            $groups = $planner->liveGroups($api, $loc, $item, $it['uid'], jpStr($inst['servername']));
        } catch (JackPlanCrash | JackPlanApiError | RuntimeException $e) {
            $this->log->warning("Live: was zum Film gehört, nicht ermittelt ({$e->getMessage()}) – nur die laufende Datei");
            return $alone;
        }
        $rels = $groups ? array_map(fn (JackPlanFile $f): string => $f->rel, $groups[0]->files) : [];
        if (!in_array($rel, $rels, true)) {
            return $alone;
        }
        $out = [];
        $this->liveKnown = true;
        foreach ($groups as $gi => $g) {
            $jobs = $gi === 0 ? [$first] : [];
            // an item not on the pool is planned without its files (USO 2026-12-05): found here, in the array view, as before
            $found = $took = [];
            foreach ($g->files as $f) {
                if (!$f->pending) {
                    $found[] = $f;
                    continue;
                }
                if (isset($took["r$f->itemRel"])) {
                    continue;               // the item's other remembered lines: its files are found once
                }
                $took["r$f->itemRel"] = true;
                $all = [];
                foreach (jackPlanExpand($this->cfg, $loc, $f, null, null, $all) ?? [] as $x) {
                    $found[] = $x;
                }
                if ($all) {
                    $this->sized["r$f->itemRel"] = [$f->itemRel, $all];
                }
            }
            foreach ($found as $f) {
                if ($f->onCache || $f->rel === $rel || !mb_check_encoding($f->rel, 'UTF-8')) {
                    continue;
                }
                // the playing file's disk when it lies there too (already awake), else the array view as a run reads it
                $onDisk = jackRunLiveOnDisk($this->cfg, $disk, $f->rel);
                $from = is_file($onDisk) ? $onDisk : $loc->onArray($f->rel);
                if (!is_file($from)) {
                    continue;
                }
                $job = new JackPlanFile($f->rel, (int) filesize($from), false, null, 'live', $f->title, $gi, $f->item);
                $job->itemRel = $f->itemRel;
                $jobs[] = [$job, $from, is_file($onDisk) ? $disk : '?'];
            }
            if ($jobs) {
                $out[] = $jobs;
            }
        }
        return [$out, $planner->episodeCap()];
    }

    /** write_list(): with `themes` every theme.mp3 on the pool in its own section, and what the collector fetched or found */
    private function writeList(array $paths): void
    {
        $listed = [];
        $bad = 0;
        clearstatcache();
        foreach ($paths as $p) {
            if (jackPlanCopyTmp((string) $p) && !file_exists(jpNorm((string) $p))) {
                continue;               // USO (1.99.8): a copy under a temporary name that went this run (tmpBeside()) leaves the list
            }
            if (mb_check_encoding((string) $p, 'UTF-8')) {
                $listed[(string) $p] = true;
            } else {
                $bad++;
            }
        }
        if ($bad) {         // beyond Python: a name that is no UTF-8 is never written (Python couldn't read the list back after a switch)
            $this->log->warning("$bad Einträge mit einem Dateinamen, der kein UTF-8 ist, nicht in die Exclude-Liste geschrieben");
        }
        if (!$this->keepThemes) {
            jackRunWriteExclude($this->paths->exclude, array_keys($listed));
            return;
        }
        clearstatcache();
        foreach ($this->themes->paths as $p => $_) {
            if (is_file((string) $p)) {
                $listed[(string) $p] = true;
            }
        }
        $all = array_map('strval', array_keys($listed));
        jackRunWriteExclude($this->paths->exclude, $all, array_values(array_filter($all, fn (string $p): bool => jpName($p) === JACK_RUN_THEME)));
    }

    /** collect_themes(): dry run and report say what the next real run would look at; the real run (never --release, never NO_FILL, never
     *  after a stop) looks and fetches. Switched off, a real run resets the state. An error here never holds the run up */
    private function collectThemes(bool $listWritten): void
    {
        if (!$this->themes->on) {
            if ($this->mode === 'run') {
                $this->themes->off();
            }
            return;
        }
        try {
            if (in_array($this->mode, ['dry', 'report'], true)) {
                $this->themes->plan($this->themes->scan()[0]);
            } elseif ($this->mode === 'run' && ($this->env['MEDIACACHE_NO_FILL'] ?? '') !== '1' && $listWritten && !$this->halt()) {
                [$due, $failed] = $this->themes->scan();
                $this->progress->phase('themes');
                $this->themes->collect($due, $failed);
            }
        } catch (Throwable $e) {
            $this->log->exception("theme.mp3: Sammeln abgebrochen ({$e->getMessage()}) – der nächste Lauf versucht es wieder", $e);
            $this->themes->result['error'] = true;
        }
    }
}

/** write_result(): the run's result to MEDIACACHE_RESULT (atomic), when set */
function jackRunWriteResult(JackRunPaths $paths, JackRunLog $log, array $data): void
{
    if ($paths->result === '') {
        return;
    }
    $data += ['version' => JACK_RUN_SOURCE, 'engine' => 'php'];
    $data['version'] = JACK_RUN_SOURCE;
    $data['warnings'] = $log->counts['WARNING'];
    $data['errors'] = $log->counts['ERROR'];
    try {
        writeAtomic($paths->result, jackRunJson($data) . "\n", 0644, 0, 0);
    } catch (Throwable) {
        // Python: an OSError here is passed over
    }
}

/**
 * main(): `php jack-run.php [--run | --release | --show-on-deck [--compact] [--user a,b]] [--tape <file>] [--plan-out <file>]` with
 * MediaCache's environment. Exit 0 ok, 3 stopped, 1 failed (config, busy, an error), 2 a bad call.
 *
 * @param array<string, string> $env
 */
function jackRunMain(array $argv, array $env, ?JackPlanHost $live = null, mixed $out = null): int
{
    $flags = [];
    $opt = [];
    for ($i = 1; $i < count($argv); $i++) {
        $a = (string) $argv[$i];
        if (in_array($a, ['--tape', '--plan-out', '--user', '--plex-tv', '--live', '--disk'], true) && isset($argv[$i + 1])) {
            $opt[$a] = (string) $argv[++$i];
        } else {
            $flags[$a] = true;
        }
    }
    $paths = new JackRunPaths($env);
    $log = new JackRunLog("$paths->logDir/mediacache.log", ($env['MEDIACACHE_LOG_LEVEL'] ?? '') ?: 'INFO', $out);
    if (isset($flags['--status'])) {
        $log->error('--status: in der PHP-Fassung nicht vorhanden (das Office liest den Fortschritt aus MEDIACACHE_PROGRESS)');
        return 2;
    }
    $mode = strtolower(($env['MEDIACACHE_MODE'] ?? '') ?: 'dry');
    $mode = isset($flags['--release']) ? 'release' : (isset($flags['--run']) ? 'run' : (isset($flags['--show-on-deck']) ? 'report' : $mode));
    // USO «live»: `--live <rel> --disk <diskN>` — one file, nothing else (jack-live.php); never beside another mode
    if (isset($opt['--live']) || isset($opt['--disk'])) {
        if (!isset($opt['--live'], $opt['--disk']) || isset($flags['--release']) || isset($flags['--run']) || isset($flags['--show-on-deck'])) {
            $log->error('--live braucht --disk und keinen anderen Modus');
            return 2;
        }
        $mode = 'live';
    }
    if (!in_array($mode, ['dry', 'report', 'run', 'release', 'live'], true)) {
        $log->error("Ungültiger Modus: $mode");
        return 2;
    }
    $filter = $opt['--user'] ?? ($env['MEDIACACHE_REPORT_USER'] ?? null);
    if ($filter !== null && $filter !== '' && $mode !== 'report') {
        $log->error('--user filtert nur die Anzeige und ist deshalb nur mit --show-on-deck erlaubt – ein Lauf für einzelne Benutzer würde die Dateien der anderen zurückräumen');
        return 2;
    }
    $started = time();
    $tape = null;
    if (isset($opt['--tape'])) {
        $tape = JackPlanTape::read($opt['--tape']);
        if ($tape === null) {
            $log->warning('Die aufgezeichneten Antworten (--tape) sind nicht lesbar – der Lauf fragt die Medienserver selbst');
        }
    }
    jackPlanPython($tape !== null ? $tape->python : [3, 11]);
    try {
        $cfg = jackPlanConfig($paths->config, $env);
        jackPlanKeepBytes($env);
    } catch (JackPlanConfigError $e) {
        $log->error($e->getMessage());
        jackRunWriteResult($paths, $log, ['mode' => $mode, 'result' => 'config', 'message' => $e->getMessage(), 'started' => $started, 'finished' => time()]);
        return 1;
    } catch (Throwable $e) {
        $log->exception('Unerwarteter Fehler', $e);
        return 1;
    }
    $lock = jackRunLock($paths->lock, $log);
    if ($lock === null) {
        jackRunWriteResult($paths, $log, ['mode' => $mode, 'result' => 'busy', 'started' => $started, 'finished' => time()]);
        return 1;
    }
    $runner = null;
    $result = 'failed';
    try {
        $runner = new JackRunner($cfg, $mode, $env, $paths, $log, $tape, $filter !== null && $filter !== '' ? explode(',', $filter) : null, !isset($flags['--compact']),
            $opt['--plex-tv'] ?? JACK_PLAN_PLEX_TV, ($env['JACK_RUN_VAR_INI'] ?? '') ?: JACK_RUN_VAR_INI, ($env['JACK_RUN_MOVER_PID'] ?? '') ?: JACK_RUN_MOVER_PID);
        if ($live !== null) {
            $runner->live = $live;
        }
        $runner->liveRel = $opt['--live'] ?? '';
        $runner->liveDisk = $opt['--disk'] ?? '';
        $code = $runner->execute();
        $result = $runner->stopped ? 'stopped' : 'ok';
        return $code;
    } catch (Throwable $e) {
        $log->exception('Unerwarteter Fehler', $e);
        return 1;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
        jackRunWriteResult($paths, $log, ($runner !== null ? $runner->result : ['mode' => $mode]) + ['result' => $result, 'started' => $started, 'finished' => time()]);
        if ($runner?->planDoc !== null && isset($opt['--plan-out'])) {
            try {
                writeAtomic($opt['--plan-out'], jackRunJson($runner->planDoc), 0600, 0, 0);
            } catch (Throwable) {
                // only the tests' look at the plan is missing then
            }
        }
    }
}

if (PHP_SAPI === 'cli' && (get_included_files()[0] ?? null) === __FILE__) {
    error_reporting(E_ALL);
    chdir('/');
    // the server's time zone (Python's log lines are local time; its environment has no TZ)
    $zone = preg_replace('#^.*/zoneinfo/#', '', (string) @readlink('/etc/localtime'));
    date_default_timezone_set(in_array($zone, timezone_identifiers_list(), true) ? $zone : 'UTC');
    $env = array_map('strval', getenv());
    exit(jackRunMain($argv, $env));
}
