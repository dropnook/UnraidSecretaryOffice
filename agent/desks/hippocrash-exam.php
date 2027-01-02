<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's examination — the only moment he reads from a disk: when the user says so («Examine now», «Read fresh», a self-test), or on the schedule the user
 * set. Never by himself. Whatever he asks a disk stands in HIPPO_ASKS, and every line of it reads (a self-test is the disk's own, and reads too): he opens no device
 * for writing anywhere but on his operating table (hippocrash-op.php, testHippoReadsOnly).
 *
 * An examination is a process of its own (HIPPO_EXAM_JOB, one at a time: hippoExamLock()), disk after disk, each written down at once: its SMART values and what it knows
 * of self-tests (hippocrash-smart.php), its table, mark and — with the switch on — header (hippocrash-file.php), then the top folders of every place (hippoMapJob()).
 * Left in peace: a disk something is wrong with (hippoExamIll()), and a sleeping one unless the user had it woken. Nothing starts, and it ends before the next disk, while Unraid
 * builds or checks the array, the mover moves or a job of the office works (hippoHolds()).
 *
 * In RAM: hippocrash-exam.lock · hippocrash-exam.json {n, of, name, one, why} while it runs · hippocrash-due: the cron line's mark (scripts/job.sh hippocrash) · hippocrash-smart/<place>:
 * what a disk answered him, as Unraid keeps its own
 */

require_once __DIR__ . '/hippocrash-file.php';
require_once __DIR__ . '/hippocrash-smart.php';

const HIPPO_EXAM_JOB  = 'hippocrash-exam';
const HIPPO_EXAM_WAIT = 2 * 3600;          // s: all of it; one that takes longer hangs
const HIPPO_ASK_WAIT  = 60;                // s: one question to one disk — it may have to spin up first
const HIPPO_DUE_WAIT  = 6 * 3600;          // s: so long an examination on schedule waits for its turn, then the next one comes
const HIPPO_DUE_AHEAD = 900;               // s: … and doesn't begin so shortly before a backup
const HIPPO_FILE_END  = 400 * 86400;       // s: a disk not seen for so long is no longer one of this server's: its entry goes, and its header

/** Every question he asks a disk. {dev}: a device's name, {at}, {n}: numbers. Past the page cache where the bytes count: an array disk's own device doesn't see what md wrote */
const HIPPO_ASKS = [
    'start'      => ['dd', 'if=/dev/{dev}', 'bs=1M', 'count={n}', 'iflag=direct', 'status=none'],
    'spot'       => ['dd', 'if=/dev/{dev}', 'bs={n}', 'count=1', 'skip={at}', 'iflag=direct,skip_bytes', 'status=none'],
    'table'      => ['sfdisk', '-d', '/dev/{dev}'],
    'marks'      => ['wipefs', '-n', '-J', '-O', 'OFFSET,LENGTH,USAGE,TYPE,UUID', '/dev/{dev}'],
    'values'     => ['smartctl', '-A', '{type}', '/dev/{dev}'],
    'calm'       => ['smartctl', '-n', 'standby', '-A', '{type}', '/dev/{dev}'],
    'about'      => ['smartctl', '-j', '-c', '-l', 'selftest', '{type}', '/dev/{dev}'],
    'progress'   => ['smartctl', '-n', 'standby', '-j', '-c', '-l', 'selftest', '{type}', '/dev/{dev}'],
    'test_short' => ['smartctl', '-t', 'short', '{type}', '/dev/{dev}'],
    'test_long'  => ['smartctl', '-t', 'long', '{type}', '/dev/{dev}'],
    'test_stop'  => ['smartctl', '-X', '{type}', '/dev/{dev}'],
];

/**
 * One of HIPPO_ASKS, asked: [exit, out]. $dev: a name below /dev, exactly as the kernel or Unraid gives it. $type: smartctl's words for the way to the disk (hippoSmartType()).
 * $GLOBALS['hippoAsk']: the tests' disks
 *
 * @return array{0: int, 1: string}
 */
function hippoAsk(string $what, string $dev, array $with = [], array $type = []): array
{
    if (!preg_match('#^[A-Za-z0-9][\w.:-]{0,63}$#D', $dev)) {
        return [2, ''];
    }
    $words = [];
    foreach (HIPPO_ASKS[$what] as $w) {
        if ($w === '{type}') {
            array_push($words, ...$type);
        } else {
            $words[] = strtr($w, ['{dev}' => $dev, '{at}' => (string) (int) ($with['at'] ?? 0), '{n}' => (string) (int) ($with['n'] ?? 1)]);
        }
    }
    if (isset($GLOBALS['hippoAsk'])) {
        return $GLOBALS['hippoAsk']($what, $dev, $with, $words);
    }
    $words[0] = bin($words[0]) ?? $words[0];
    [$exit, $out] = run($words, HIPPO_ASK_WAIT, HIPPO_HEAD_MAX + HIPPO_MIB);
    return [$exit, $out];
}

// ===================================================================== what the kernel knows of a disk (RAM: nothing asked, nothing woken)

/**
 * A disk as the kernel has it: dev, size and sector in bytes, parts: number => {dev, start, size} — null when it has none of that name. Given a partition: the disk it is on
 */
function hippoKernel(string $dev, string $sys = '/sys/class/block'): ?array
{
    $dir = preg_match('/^[A-Za-z0-9][\w.!-]{0,63}$/D', $dev) ? realpath("$sys/$dev") : false;
    if ($dir === false) {
        return null;
    }
    $dir = is_file("$dir/partition") ? dirname($dir) : $dir;
    $n = fn (string $f): int => num(trim((string) @file_get_contents("$dir/$f")));
    $parts = [];
    foreach (glob("$dir/*/partition") ?: [] as $f) {
        $p = basename(dirname($f));
        $parts[$n("$p/partition")] = ['dev' => $p, 'start' => $n("$p/start") * 512, 'size' => $n("$p/size") * 512];
    }
    ksort($parts);
    return ['dev' => basename($dir), 'size' => $n('size') * 512, 'sector' => $n('queue/logical_block_size') ?: 512, 'parts' => $parts];
}

/**
 * The name of a disk below /dev/disk/by-id that stays the same wherever it is plugged in: one that carries its serial, the shortest. '' none does, or none that could stand in a command: then nobody
 * can say that this device is that disk. $id: as Unraid writes it, model_serial — SAS and SCSI disks have their world wide name behind that, and udev a name of its own for each
 */
function hippoById(string $dev, string $id, string $dir = '/dev/disk/by-id'): string
{
    $last = substr((string) strrchr($id, '_'), 1);
    $piece = strlen($last) >= 8 ? '/(?<![A-Za-z0-9])' . preg_quote($last, '/') . '(?![A-Za-z0-9])/' : null;
    $has = fn (string $n): bool => $id !== '' && (str_contains($n, $id) || $piece !== null && preg_match($piece, $n) === 1);
    $names = array_filter(@scandir($dir) ?: [], fn (string $n): bool => hippoSafe($n) && basename((string) @readlink("$dir/$n")) === $dev && $has($n));
    usort($names, fn (string $a, string $b): int => [!str_contains($a, $id), strlen($a), $a] <=> [!str_contains($b, $id), strlen($b), $b]);
    return $names[0] ?? '';
}

/**
 * Where a disk's data lies: part — the partition's number and start, dev — the device it is read through: an array disk's is the array's own (md), so that what was just written there is seen, and
 * parity learns of a mark written back. Null: a parity disk has no file system, or there is no partition, or nobody knows which one of several. The array's is always the first. A pool's: while it is
 * mounted the one Unraid names; else the one the record has ($e: the disk's entry), then the one Unraid names, then the only one there is — never a guess: beside it may lie what the server starts from
 */
function hippoDataPart(string $name, array $d, array $kernel, string $sys = '/sys/class/block', array $e = []): ?array
{
    $own = basename((string) ($d['deviceSb'] ?? ''));
    $says = array_key_first(array_filter($kernel['parts'], fn (array $p): bool => $p['dev'] === $own));
    $has = hippoPartOf($e, array_column(array_map(fn (int $n, array $p): array => [$n, $p['start']], array_keys($kernel['parts']), $kernel['parts']), 1, 0));
    $only = count($kernel['parts']) === 1 ? array_key_first($kernel['parts']) : null;
    $nr = ($d['type'] ?? '') === 'Data' ? 1 : (!empty($d['up']) ? $says ?? $has : $has ?? $says) ?? $only;
    $p = $kernel['parts'][$nr ?? 0] ?? null;
    if (($d['type'] ?? '') === 'Data') {
        $n = preg_match('/^disk(\d{1,2})$/D', $name, $m) ? $m[1] : '';
        $md = array_values(array_filter(["md{$n}p1", "md$n"], fn (string $x): bool => $n !== '' && is_dir("$sys/$x")))[0] ?? null;
        return $md === null ? null : ['nr' => $nr, 'dev' => $md, 'md' => $md, 'size' => num(trim((string) @file_get_contents("$sys/$md/size"))) * 512];
    }
    return ($d['type'] ?? '') !== 'Cache' || $p === null ? null : ['nr' => $nr, 'dev' => $p['dev'], 'md' => null, 'size' => $p['size']];
}

/**
 * The number of the partition a disk's data lies in, by its record — only while a partition of that number begins where the record has it ($starts: the kernel's, number => first byte): on a disk laid
 * out anew the number alone says nothing. Null: the record doesn't know. Another table seen on it (`new`) knows its own: asked first when the kernel has exactly that one
 */
function hippoPartOf(array $e, array $starts): ?int
{
    $of = function (?array $table, array $with, ?int $gone) use ($starts): array {
        $lay = array_column((array) ($table['parts'] ?? []), 1, 0);
        $n = (int) ($with['part'] ?? 0);
        $at = $lay[$n] ?? ($table === null ? $gone : null);
        ksort($lay);
        return [$n > 0 && $at !== null && ($starts[$n] ?? null) === $at ? $n : null, $lay === $starts];
    };
    [$old] = $of($e['table'] ?? null, $e, $e['gone']['at'] ?? null);
    [$new, $all] = is_array($e['new'] ?? null) ? $of($e['new'], (array) ($e['new']['with'] ?? []), null) : [null, false];
    return $all ? $new ?? $old : $old ?? $new;
}

/** Does the kernel ($parts: hippoKernel()) have every partition of the table that is on the disk, just as it says? An MBR's extended one is only its first sectors there. No table: nothing to compare */
function hippoKernelHas(array $parts, ?array $table): bool
{
    return array_filter($table['parts'] ?? [], fn (array $p): bool => ($parts[$p[0]]['start'] ?? null) !== $p[1] || ($parts[$p[0]]['size'] !== $p[2] && $parts[$p[0]]['size'] > 1024)) === [];
}

/** The uuid of the header an encrypted device is open with right now, null: it isn't open */
function hippoOpenWith(string $dev, string $sys = '/sys/class/block'): ?string
{
    foreach (glob("$sys/$dev/holders/dm-*/dm/uuid") ?: [] as $f) {
        if (preg_match('/^CRYPT-LUKS\d-([0-9a-f]{8})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{12})-/', (string) @file_get_contents($f), $m)) {
            return "$m[1]-$m[2]-$m[3]-$m[4]-$m[5]";
        }
    }
    return null;
}

/** This start of the server */
function hippoBoot(): string
{
    return $GLOBALS['hippoBoot'] ?? trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id'));
}

// ===================================================================== whom he examines, and when not

/**
 * The disks he has a file on, as Unraid lists them: place => its entry in disks.ini. place: parity | data | pool · pool: the pool's name, mates: how many disks it has, named: its file system's
 * uuid as Unraid says it at the pool's first disk, crypt: Unraid takes it for encrypted · up: the server works with it now — its file system is mounted, a pool's disk with its pool, a parity disk
 * in service · twin: another one says the same serial (many a USB enclosure): which is which nobody knows · boots: Unraid starts from this disk too (7.3's internal boot): it stands in disks.ini twice,
 * as the pool's and as «flash» (type Boot), with one serial and one device — that is one disk
 */
function hippoFileDisks(array $disks): array
{
    $out = $up = $pools = $mates = $ids = $boots = [];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $up[$name] = ($d['fsStatus'] ?? '') === 'Mounted';
        if (($d['type'] ?? '') === 'Cache' && diskstateAssigned($d)) {
            $pool = hippoPoolOf($name, $disks);
            $pools[$pool] = $name === $pool ? $d : $pools[$pool] ?? [];
            $mates[$pool] = ($mates[$pool] ?? 0) + 1;
        }
        if (($d['device'] ?? '') !== '') {
            $dev = hippoOnDisk((string) $d['device']);
            $ids[diskstateId($d)][$dev] = true;
            $boots += ($d['type'] ?? '') === 'Boot' ? [$dev => true] : [];
        }
    }
    $twins = array_filter($ids, fn (array $devs): bool => count($devs) > 1);
    $kind = ['Parity' => 'parity', 'Data' => 'data', 'Cache' => 'pool'];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if (isset($kind[$d['type'] ?? '']) && ($d['device'] ?? '') !== '' && diskstateId($d) !== '' && preg_match('/^[\w.~-]{1,64}$/D', $name)) {
            $pool = $d['type'] === 'Cache' ? hippoPoolOf($name, $disks) : null;
            $of = $pool === null ? $d : $pools[$pool] ?? $d;
            $out[$name] = ['place' => $kind[$d['type']], 'pool' => $pool, 'mates' => $pool === null ? 1 : max($mates[$pool] ?? 1, num((string) ($of['devicesSb'] ?? '1'))), 'named' => $pool === null ? '' : (string) ($of['uuid'] ?? ''),
                           'crypt' => str_starts_with((string) (($d['fsType'] ?? '') ?: ($of['fsType'] ?? '')), 'luks:'), 'twin' => isset($twins[diskstateId($d)]), 'boots' => isset($boots[hippoOnDisk((string) $d['device'])]),
                           'up' => $d['type'] === 'Parity' ? ($d['status'] ?? '') === 'DISK_OK' : !empty($up[$pool ?? $name])] + $d;
        }
    }
    return $out;
}

/** The disk a device's name belongs to: sde4 is on sde, nvme0n1p1 on nvme0n1; a whole disk is its own, mmcblk0 too */
function hippoOnDisk(string $dev): string
{
    return (string) preg_replace(['/^(nvme\d+n\d+|mmcblk\d+)p\d+$/D', '/^((?:sd|hd|vd|xvd)[a-z]+)\d+$/D'], '$1', $dev);
}

/** The places whose disk can't be told for sure from what Unraid says: it has no serial, or one that another has as well */
function hippoUnsure(array $disks): array
{
    $all = hippoFileDisks($disks);
    $out = array_keys(array_filter($all, fn (array $d): bool => $d['twin']));
    foreach ($disks as $section => $d) {
        if (in_array($d['type'] ?? '', ['Parity', 'Data', 'Cache'], true) && ($d['device'] ?? '') !== '' && diskstateId($d) === '') {
            $out[] = (string) ($d['name'] ?? $section);
        }
    }
    return array_map('strval', $out);
}

/** The pool a place belongs to: «cache2» is cache's second disk, unless it is a pool of its own (it has a file system's status) */
function hippoPoolOf(string $name, array $disks): string
{
    foreach ($disks as $section => $d) {
        if ((string) ($d['name'] ?? $section) === $name && isset($d['fsStatus']) && !str_contains($name, '~')) {
            return $name;
        }
    }
    return preg_replace('/(?:~[a-z]+)?\d*$/D', '', $name) ?: $name;
}

/**
 * Why no disk is read now, null: nothing is in the way — array: it doesn't run · building, parity: Unraid reads or writes every disk of it (one that is paused doesn't) · mover · run: a job of the
 * office, a backup first of all. $jobs: officeJobs(), $mover: is Unraid's mover at work
 */
function hippoHolds(array $var, array $disks, ?array $jobs = null, ?bool $mover = null): ?string
{
    if (!diskstateReady($var)) {
        return 'array';
    }
    $runs = num((string) ($var['mdResyncPos'] ?? '0')) > 0 && !(isset($var['mdResync'], $var['mdResyncDt']) && num((string) $var['mdResync']) === 0 && num((string) $var['mdResyncDt']) === 0);
    if ($building = waBuilding($var, $disks)) {
        return 'building';
    }
    return match (true) {
        $runs => 'parity',
        ($var['shareMoverActive'] ?? 'no') === 'yes' || ($mover ?? hippoMover()) => 'mover',
        (bool) ($jobs ?? officeJobs()) => 'run',
        default => null,
    };
}

function hippoMover(string $file = '/var/run/mover.pid', string $proc = '/proc'): bool
{
    $pid = trim((string) @file_get_contents($file, false, null, 0, 32));
    return preg_match('/^\d{1,10}$/D', $pid) === 1 && (int) $pid > 1 && is_dir("$proc/$pid");
}

/**
 * The places that are left in peace, asleep or not: something is wrong with them, and whoever reads a dying disk only takes from it. Unraid's own word, its count of errors, gone from the server
 * — and his: a red patient, unless it is red for what is in the disk file alone, or only because it can't be mounted (hippoExamBar()) and the file ($file: its entries) has a good table to compare with.
 * Without one an examination could say nothing, and would take whatever stands on such a disk for the good one
 *
 * @return list<string>
 */
function hippoExamIll(array $disks, array $patients, string $sys = '/sys/class/block', array $file = []): array
{
    $red = [];
    foreach ($patients as $p) {
        $red[(string) $p['name']] = hippoExamBar((array) ($p['cases'] ?? []));
    }
    $out = [];
    foreach (hippoFileDisks($disks) as $name => $d) {
        $bar = $red[$d['pool'] ?? $name] ?? null;
        if ($bar === 'ill' || ($bar === 'shut' && !is_array($file[diskstateId($d)]['table'] ?? null)) || hippoExamOut($d) || hippoKernel(basename((string) $d['device']), $sys) === null) {
            $out[] = (string) $name;
        }
    }
    return $out;
}

/** What a patient's cases mean for an examination: ill — left in peace · shut — red only because it can't be mounted or opened · null: nothing against it. What the disk file itself says never counts */
function hippoExamBar(array $cases): ?string
{
    $bad = array_filter($cases, fn ($c): bool => is_array($c) && (($c['level'] ?? '') === 'bad' || ($c['sit'] ?? '') === 'reads') && !in_array($c['sit'] ?? '', HIPPO_FILE_CASES, true));
    return $bad ? (array_diff(array_column($bad, 'sit'), HIPPO_CLOSED) ? 'ill' : 'shut') : null;
}

/** Unraid's own word on a disk that is left in peace: it counts errors, or doesn't call it well */
function hippoExamOut(array $d): bool
{
    return num((string) ($d['numErrors'] ?? '0')) > 0 || !in_array($d['status'] ?? '', ['DISK_OK', ''], true);
}

// ===================================================================== the examination

function hippoExamLock(): string
{
    return RUN_DIR . '/hippocrash-exam.lock';
}

function hippoExamSaid(): string
{
    return RUN_DIR . '/hippocrash-exam.json';
}

/** «Cancel»: a mark in RAM, seen before the next disk and the next folder — whatever has been read until then is whole and stays */
function hippoExamStopped(): string
{
    return RUN_DIR . '/hippocrash-exam-stop';
}

function hippoExamStop(): void
{
    if (hippoExamRuns() !== null) {
        writeAtomic(hippoExamStopped(), '', 0600, 0, 0);
    }
}

/** The examination that runs now — also one an agent before this one started: {n, of, name, one: only a disk's values, why: «Investigate» (hippocrash-why.php), stop: the user cancelled it}, null: none */
function hippoExamRuns(): ?array
{
    if (!is_file(hippoExamLock()) || !flockHeld(hippoExamLock())) {
        return null;
    }
    $x = readJson(hippoExamSaid()) ?? [];
    return ['n' => (int) ($x['n'] ?? 0), 'of' => (int) ($x['of'] ?? 0), 'name' => is_string($x['name'] ?? null) ? $x['name'] : '', 'one' => !empty($x['one']), 'why' => !empty($x['why']), 'stop' => is_file(hippoExamStopped())];
}

/**
 * One of his short locks, for as long as the handle is open: the examination, a self-test and the page's buttons are processes of their own. Never waited for longer than 3 s: the agent mustn't hang
 *
 * @return resource
 */
function hippoLocked(string $file)
{
    $lock = @fopen($file, 'ce');
    $until = hrtime(true) + 3 * 1000000000;
    while ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
        if (hrtime(true) > $until) {
            throw new RuntimeException(basename($file) . ' is held');
        }
        usleep(20000);
    }
    return $lock !== false ? $lock : throw new RuntimeException("cannot open $file");
}

/** The disk file changed: read — with what only the flash knows, or writing would lose it there too — and written under its lock. $flash: hippoFileKeep() */
function hippoFileChange(callable $change, bool $flash = true): array
{
    $lock = hippoLocked(RUN_DIR . '/hippocrash-file.lock');
    try {
        $file = $change(hippoFile(true));
        hippoFileKeep($file, $flash);
        return $file;
    } finally {
        fclose($lock);
    }
}

/**
 * The job `hippocrash-exam [wake] [plan] [read <place>]`. read: only one disk's SMART values, for «Read fresh». $scan: the look before it (hippoScan()), $hired, $folders: the tests'
 */
function hippoExamJob(array $args, ?array $paths = null, ?callable $scan = null, ?callable $hired = null, ?callable $folders = null): int
{
    $paths ??= hippoPaths();
    $hired ??= fn (): bool => deskHired('hippocrash');
    $wake = in_array('wake', $args, true);
    $one = ($i = array_search('read', $args, true)) !== false ? (string) ($args[$i + 1] ?? '') : null;
    $whose = $one !== null ? $args[$i + 2] ?? null : null;      // of a disk without a place its serial, too
    $lock = @fopen(hippoExamLock(), 'ce');         // e: a question left behind on a dead disk must not hold it for ever
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 0;                           // one runs already: that is the examination
    }
    @unlink(hippoExamStopped());
    try {
        return hippoExamAll($paths, $wake, $one, $whose, $scan, $hired, $folders);
    } finally {
        @unlink(hippoExamSaid());               // however it ends: nobody is told that it still runs
        @unlink(hippoExamStopped());
    }
}

/** … the examination itself, one disk after the other. $whose: of the one disk, its serial */
function hippoExamAll(array $paths, bool $wake, ?string $one, ?string $whose, ?callable $scan, callable $hired, ?callable $folders): int
{
    $sys = (string) ($paths['block'] ?? '/sys/class/block');
    $say = fn (int $n, int $of, string $name) => writeAtomic(hippoExamSaid(), jsonEncode(['n' => $n, 'of' => $of, 'name' => $name, 'one' => $one !== null]), 0600, 0, 0);
    $user = fn (): ?string => !$hired() ? 'let_go' : (is_file(hippoExamStopped()) ? 'user' : null);
    $say(1, 1, $one ?? '');
    $state = ($scan ?? fn (): array => hippoScan(true))();          // what is wrong with them, before one is read
    $patients = is_array($state['patients'] ?? null) ? $state['patients'] : [];
    $names = $one !== null ? [$one] : array_map('strval', array_keys(hippoAskable($paths)));
    $last = ['at' => time(), 'how' => 'ok', 'slept' => [], 'skipped' => [], 'unsure' => $one !== null ? [] : array_values(array_diff(hippoUnsure(readCfg((string) $paths['disks_ini'], true)), $names))];
    foreach ($names as $i => $name) {
        // each of them again right before: an hour may have gone by
        $disks = readCfg((string) $paths['disks_ini'], true);
        $why = $user() ?? ($one !== null ? null : hippoHolds(readCfg((string) $paths['var_ini']), $disks, $paths['jobs'] ?? null, $paths['mover'] ?? null));
        if ($why !== null) {
            $last = ['how' => 'stopped', 'why' => $why] + $last;
            break;
        }
        $d = hippoAskable($paths)[$name] ?? null;
        if ($d === null || $whose !== null && diskstateId($d) !== $whose) {
            continue;                       // gone, or Unraid gave the name to another disk since the click
        }
        $say($i + 1, count($names), $name);
        try {
            if ($d['place'] === 'free') {
                // without a place: its values only, nothing of it is kept in the file — and the user isn't told of every spare disk that slept on
                diskAsleep($d) && !$wake || hippoSmartTake($name, $d, $paths, false, $wake || $one !== null);
            } elseif ($one === null && in_array($name, hippoExamIll($disks, $patients, $sys, hippoFile()['disks']), true)) {
                $last['skipped'][] = $name;
            } elseif ($one === null && ($byid = hippoSureName($d, $sys)) === '') {
                $last['unsure'][] = $name;
                $last['how'] = 'partly';
            } elseif (diskAsleep($d) && !$wake || !hippoSmartTake($name, $d, $paths, $one !== null, $wake || $one !== null)) {
                $last['slept'][] = $name;
            } elseif ($one === null && !hippoExamDisk($name, $d, $byid, $sys)) {
                $last['skipped'][] = $name;
                $last['how'] = 'partly';
            }
        } catch (Throwable $e) {
            // one disk he stumbles over must not cost all the others their examination
            logLine("Dr. Hippocrash: $name could not be examined - " . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());        // (what it says may name a serial)
            $last['skipped'][] = $name;
            $last['how'] = 'partly';
        }
    }
    if ($one === null) {
        if ($last['how'] !== 'stopped') {
            // what was left in peace is so under /mnt too, a pool as soon as one of its disks is
            $all = hippoFileDisks(readCfg((string) $paths['disks_ini'], true));
            $leave = array_values(array_unique(array_map(fn (string $n): string => (string) ($all[$n]['pool'] ?? $n), [...$last['slept'], ...$last['skipped']])));
            $holds = fn (): ?string => $user() ?? hippoHolds(readCfg((string) $paths['var_ini']), readCfg((string) $paths['disks_ini'], true), $paths['jobs'] ?? null, $paths['mover'] ?? null);
            $why = ($folders ?? 'hippoExamFolders')($patients, $wake, fn (string $name) => $say(count($names), count($names), $name), $leave, $holds);
            $last = ($why !== null ? ['how' => 'stopped', 'why' => $why] : []) + $last;
        }
        if ($hired()) {
            $here = array_values(array_map('diskstateId', readCfg((string) $paths['disks_ini'], true)));
            hippoFileChange(function (array $f) use ($last, $here): array {
                foreach (hippoFileOver($f['disks'], $here, time()) as $id) {
                    unset($f['disks'][$id]);
                    hippoHeadDrop($id);
                }
                return ['at' => $last['at'], 'last' => ['at' => time()] + $last] + $f;
            });
        }
    }
    return 0;
}

/** How an examination ended that couldn't say so itself. The data folder takes nothing any more: said all the same, from the agent's memory, and why */
function hippoExamLast(array $last): void
{
    try {
        hippoFileChange(fn (array $f): array => ['last' => $last] + $f);
        $GLOBALS['hippoLast'] = null;
    } catch (RuntimeException $e) {
        logLine('Dr. Hippocrash: his disk file could not be written - ' . $e->getMessage());
        $GLOBALS['hippoLast'] = ['why' => 'write'] + $last;
    }
}

/** The disks whose entry is over ($here: the serials Unraid lists now): not seen for HIPPO_FILE_END and not one of this server's any more. Never one of which nobody knows when it was seen */
function hippoFileOver(array $disks, array $here, int $now): array
{
    return array_map('strval', array_keys(array_filter($disks, fn (array $e, $id): bool => is_int($e['seen'] ?? null) && $e['seen'] <= $now - HIPPO_FILE_END && !in_array((string) $id, $here, true), ARRAY_FILTER_USE_BOTH)));
}

/** The name a disk goes into its file by (hippoById()); '' — nobody can say that this device is the disk with this serial: another one has the same, or no name carries it. Nothing is asked for that */
function hippoSureName(array $d, string $sys = '/sys/class/block'): string
{
    $k = $d['twin'] ? null : hippoKernel(basename((string) $d['device']), $sys);
    return $k === null ? '' : hippoById($k['dev'], diskstateId($d), $GLOBALS['hippoByIdDir'] ?? '/dev/disk/by-id');
}

/**
 * Was the partition read where the good table has it? $used: where the kernel says it begins. With another table on the disk and the server started since, it begins elsewhere: no header there says nothing
 * about the disk's own, which may be whole
 */
function hippoThere(array $e, ?int $used): bool
{
    $at = array_column((array) ($e['table']['parts'] ?? []), 1, 0)[(int) ($e['part'] ?? 1)] ?? null;
    return $used === null || $at === null || $at === $used;
}

/**
 * One disk read and its entry brought up to date; false: it didn't answer as it should — then nothing of it is written. $byid: hippoSureName(). $raw: an array disk that can't be mounted is read as itself,
 * never through the array's device, which would ask all others for what it can't read: {dev: its partition, null: none, bare: no mark stands there, uuid: what its file system goes by (hippoWhyUuid())}.
 * On a well disk too he looks whether he could bring its table back (hippoProof()), for the day he has to say so
 */
function hippoExamDisk(string $name, array $d, string $byid, string $sys = '/sys/class/block', ?array $raw = null): bool
{
    $id = diskstateId($d);
    $k = hippoKernel(basename((string) $d['device']), $sys);
    if ($k === null || $k['size'] < 4 * HIPPO_MIB) {
        return false;
    }
    [$a, $start] = hippoAsk('start', $k['dev']);
    [$b, $end] = hippoAsk('spot', $k['dev'], ['n' => HIPPO_MIB, 'at' => $k['size'] - HIPPO_MIB]);
    if ($a !== 0 || $b !== 0 || strlen($start) !== HIPPO_MIB || strlen($end) !== HIPPO_MIB) {
        return false;
    }
    [$c, $text] = hippoAsk('table', $k['dev']);
    $old = hippoFile(true)['disks'][$id] ?? [];
    $table = hippoTable($start, $end, $k['size'], $k['sector']);
    $data = hippoDataPart($name, $d, $k, $sys, $old);
    $used = $k['parts'][$data['nr'] ?? ($d['place'] !== 'pool' ? 1 : 0)]['start'] ?? null;
    // a table written back, and the server not started since: the kernel's partitions are still the foreign ones, and what stands in those says nothing
    $data = $d['place'] === 'pool' && !$d['up'] && !hippoKernelHas($k['parts'], $table) ? null : $data;
    $open = $data === null ? null : hippoOpenWith($data['dev'], $sys);
    $luks = $d['crypt'] || $open !== null || (!$d['up'] && !empty($old['luks']));           // it can't be mounted: Unraid may say «auto» by now
    // the kernel knows no partition (its table was just written back): nothing was read, so nothing is missing. A parity disk has no mark
    [$marks, $uuid, $besides] = match (true) {
        $data === null => [$d['place'] === 'parity' ? [] : null, '', []],
        $raw !== null => hippoRawMarks($raw, $old),
        default => hippoReadMarks($data['dev'], $old, HIPPO_TYPES[$luks ? 'luks' : diskstatePlain((string) ($d['fsType'] ?? ''))] ?? null, $d['up'], (string) ($open ?? $d['named'])),
    };
    $nr = $data['nr'] ?? ($d['place'] !== 'pool' ? 1 : 0);           // 0: a pool's, and nobody knows in which one of its partitions the data lies
    $r = ['name' => $name, 'place' => $d['place'], 'pool' => $d['pool'], 'mates' => $d['mates'], 'boots' => $d['boots'], 'id' => $id, 'byid' => $byid, 'size' => $k['size'], 'sector' => $k['sector'],
          'fs' => $d['place'] === 'parity' ? '' : diskstatePlain((string) ($d['fsType'] ?? '')), 'luks' => $luks, 'md' => $data['md'] ?? null, 'part' => $nr, 'psize' => $data['size'] ?? 0,
          'uuid' => $uuid, 'marks' => $marks, 'besides' => $besides, 'named' => $open ?? $d['named'], 'open' => $open, 'table' => $table, 'start' => $start, 'end' => $end, 'text' => $c === 0 ? substr(trim($text), 0, 8192) : '',
          'used' => $used, 'mounted' => $d['up'], 'boot' => hippoBoot(), 'run' => hippoRun(), 'kernel' => $k['parts'], 'shut' => hippoRefuses($d)];
    $proof = hippoExamProof($old, $r, $k);
    if ($proof === false) {
        return false;
    }
    $r += $proof;
    $was = $luks && $marks !== null ? $old : [];
    $from = $raw === null ? $data['dev'] ?? null : $raw['dev'];
    $head = $luks && $data !== null && $from !== null ? hippoReadHead($from, $sys, in_array($uuid, ['', $was['uuid'] ?? ''], true) ? $was : []) : null;
    $head = $head === null ? null : ['open' => $open] + $head;
    hippoFileChange(function (array $f) use ($id, $r, $head): array {
        $e = hippoFileTake(is_array($f['disks'][$id] ?? null) ? $f['disks'][$id] : null, $r, time());
        $on = $head['head']['uuid'] ?? $head['half']['uuid'] ?? null;
        $e = hippoHeadOver($e, $r, time(), $on);
        $e = $head !== null && hippoThere($e, $r['used']) ? hippoHeadTake($e, $head, time(), $f['heads']) : $e;
        if (hippoAsideOver($e, $r, time(), $on)) {
            hippoHeadDrop($id, true);
            $e['before'] = null;
        }
        return ['disks' => [$id => $e] + $f['disks']] + $f;         // whoever was at this place before keeps its entry: the disk may come back
    }, false);                                                      // the flash at the examination's end
    return true;
}

/** Unraid says that this disk can't be mounted, and not for want of its key */
function hippoRefuses(array $d): bool
{
    return str_starts_with((string) ($d['fsStatus'] ?? ''), 'Unmountable') && !in_array((string) ($d['luksState'] ?? '0'), ['2', '3'], true) && stripos((string) $d['fsStatus'], 'encryption key') === false;
}

/**
 * What hippoProof() says of this disk, by the table that holds once the examination is through: {leads, proof: {own, fits, moved, torn, newer}}; [] of one with nothing to prove (a parity disk, no good table). Read once more where a disk
 * at work says no: its file system may just have been writing there. It didn't answer: {unread}, and its table and marks are written down all the same — a disk that begins to die needs its record most. But false where nobody knows
 * then what another table on it means
 */
function hippoExamProof(array $old, array $r, array $k): array|false
{
    if ($r['place'] === 'parity') {
        return [];
    }
    $spare = hippoGpt($r['end'], $k['size'] - HIPPO_MIB, $k['size'] - $k['sector'], $k['sector']);
    $ask = function (array $e) use ($r, $k, $spare): ?array {
        for ($i = 0; $i < ($r['mounted'] ? 2 : 1); $i++) {
            $i > 0 && usleep($GLOBALS['hippoOpPause'] ?? 1000000);
            $p = hippoProof($e, $k, $r['table'], $spare);
            if ($p === null || $p['own'] !== 'no') {
                break;
            }
        }
        return $p;
    };
    $leads = null;
    if (is_array($old['table'] ?? null)) {
        $p = $ask($old);
        if ($p === null && $r['table'] !== null && $r['table']['key'] !== $old['table']['key']) {
            return false;
        }
        $leads = $p['leads'] ?? null;
    }
    $e = hippoFileTake($old ?: null, $r + ['leads' => $leads], time());
    if (!is_array($e['table'])) {
        return ['leads' => $leads];
    }
    $same = ($e['table']['key'] ?? null) === ($old['table']['key'] ?? null) && array_intersect_key($e, ['uuid' => 1, 'part' => 1, 'fs' => 1, 'luks' => 1]) === array_intersect_key($old, ['uuid' => 1, 'part' => 1, 'fs' => 1, 'luks' => 1]);
    $p = $same ? $p ?? null : $ask($e);
    return ['leads' => $leads, 'proof' => $p === null ? ['unread' => true] : array_diff_key($p, ['leads' => 1])];
}

/**
 * As hippoReadMarks(), for an array disk read as itself ($raw: hippoExamDisk()), without `wipefs`: that one reads through the kernel's memory, and what it leaves there of the disk's own partition nobody
 * brings up to date once the array writes. So only what can be told against the record ($e): its marks all stand there, of the same file system · none stands there at all · else null, nothing is said
 */
function hippoRawMarks(array $raw, array $e): array
{
    $mine = array_filter((array) ($e['marks'] ?? []), fn ($m): bool => is_int($m[0] ?? null) && is_string($m[1] ?? null));
    if ($raw['bare'] && $raw['dev'] !== null) {
        return [[], '', []];
    }
    $stand = $mine !== [] && $raw['dev'] !== null && $raw['uuid'] !== '' && $raw['uuid'] === hippoWhyPlain((string) ($e['uuid'] ?? ''));
    foreach ($stand ? $mine : [] as [$at, $hex]) {
        $from = intdiv($at, 4096) * 4096;
        [$exit, $out] = hippoAsk('spot', $raw['dev'], ['n' => 4096, 'at' => $from]);
        $stand = $stand && $exit === 0 && bin2hex(substr($out, $at - $from, intdiv(strlen($hex), 2))) === $hex;
    }
    return $stand ? [array_values($mine), (string) $e['uuid'], hippoOwn($e)['besides']] : [null, '', []];
}

/**
 * The marks on a device: [the file system's own with their bytes [[offset, hex], …], the uuid it goes by, what stands beside it [[uuid, type, 0], …]]; the marks null when it didn't answer well. $type, $up, $named: what the server says of it
 * (hippoOwnUuid()), $e: the record's entry
 */
function hippoReadMarks(string $dev, array $e = [], ?string $type = null, bool $up = false, string $named = ''): array
{
    [$exit, $out] = hippoAsk('marks', $dev);
    $json = $exit !== 0 ? null : (trim($out) === '' ? [] : json_decode($out, true));
    if (!is_array($json)) {
        return [null, '', []];
    }
    $signs = array_map(fn (array $s): array => ['uuid' => is_string($s['uuid'] ?? null) && preg_match('/^[\w-]{4,40}$/D', $s['uuid']) ? $s['uuid'] : '', 'type' => substr((string) ($s['type'] ?? ''), 0, 40), 'usage' => (string) ($s['usage'] ?? '')] + $s,
        array_values(array_filter((array) ($json['signatures'] ?? []), 'is_array')));
    $uuid = hippoOwnUuid($signs, $e, $type, $up, $named);
    $own = array_filter($signs, fn (array $s): bool => $s['uuid'] === (string) $uuid && ($s['uuid'] !== '' || $uuid !== null && $s['usage'] !== 'partition-table'));
    $marks = hippoMarks(['signatures' => $own], function (int $at, int $n) use ($dev): string {
        $from = intdiv($at, 4096) * 4096;
        [$exit, $out] = hippoAsk('spot', $dev, ['n' => 4096, 'at' => $from]);
        return $exit === 0 ? substr($out, $at - $from, $n) : '';
    });
    $besides = array_map(fn (array $s): array => [$s['uuid'], $s['type'], 0], array_values(array_diff_key($signs, $own)));
    return [$marks, (string) $uuid, array_slice(array_values(array_unique($besides, SORT_REGULAR)), 0, 8)];
}

/**
 * Which of the uuids on a device is its own file system's? `wipefs` names them in an order of its own (an LVM's before an XFS's), so the first says nothing. The one the server itself goes by ($named) · on a disk that runs: one of
 * the type it runs with ($type), the record's if it is among them; something of another file system's type never is · on one that can't be mounted: the record's, else one the record doesn't know as standing beside it, for
 * then somebody else came there. '' — none of them has one; null: what stands there isn't its own, its own is gone
 */
function hippoOwnUuid(array $signs, array $e, ?string $type, bool $up, string $named): ?string
{
    $uuids = fn (callable $of): array => array_values(array_filter(array_column(array_filter($signs, $of), 'uuid')));
    $all = $uuids(fn (): bool => true);
    $mine = (string) ($e['uuid'] ?? '');
    $known = array_column((array) ($e['besides'] ?? []), 0);
    $fit = $uuids(fn (array $s): bool => $s['type'] === $type);
    $may = $uuids(fn (array $s): bool => !$up || $type === null || !in_array($s['type'], HIPPO_TYPES, true) && !in_array($s['usage'], ['raid', 'partition-table'], true));
    $order = $up && $type !== null ? [in_array($mine, $fit, true) ? [$mine] : $fit, $may] : [in_array($mine, $all, true) ? [$mine] : [], array_diff($fit, $known), array_diff($may, $known)];
    return in_array($named, $all, true) ? $named : (array_merge(...$order)[0] ?? ($all ? null : ''));
}

/**
 * An encrypted device's header as it stands on the disk: {head: hippoHead()|null, half: hippoHeadHalf() instead, bare: it is whole but for the mark — with the one in the record ($e: uuid, marks) in its
 * place it is the record's own header —, lean, open} — null when the disk didn't answer (then nothing is said about it)
 */
function hippoReadHead(string $dev, string $sys = '/sys/class/block', array $e = []): ?array
{
    $n = 1;
    $head = $half = $bare = null;
    for ($i = 0; $i < 4; $i++) {
        [$exit, $bytes] = hippoAsk('start', $dev, ['n' => $n]);
        if ($exit !== 0 || strlen($bytes) !== $n * HIPPO_MIB) {
            return null;
        }
        $head = hippoHead($bytes);
        $half = $head === null ? hippoHeadHalf($bytes) : null;
        $bare = $head === null ? hippoHead(hippoMarksBack($bytes, (array) ($e['marks'] ?? [])) ?? '') : null;
        $need = $head['need'] ?? $bare['need'] ?? $half['need'] ?? null;
        if ($need === null) {
            break;
        }
        $n = intdiv($need + HIPPO_MIB - 1, HIPPO_MIB);
    }
    [$head, $half, $bare] = array_map(fn (?array $h): ?array => isset($h['need']) ? null : $h, [$head, $half, $bare]);
    return ['head' => $head, 'half' => $half, 'bare' => ($bare['uuid'] ?? '') === ($e['uuid'] ?? null) ? $bare : null, 'lean' => $head === null ? null : hippoHeadLean($bytes, $head), 'open' => hippoOpenWith($dev, $sys)];
}

/**
 * A disk's entry with the header just read (hippoReadHead()). Whole and its own: stored — a changed one (a new password) with the one before it put aside until the next good examination; one no
 * checksum speaks for (LUKS1, or only its key slots are others) until the server was started and has opened the disk with it. Else the good one stays, and it is said. $keep: the switch: off he
 * looks all the same, for a broken one is an emergency, and keeps nothing of it. On a disk that isn't open now nothing proves another one, however whole: the kept one stays the good one, nothing is put
 * aside, nothing goes; with another main key (LUKS1 tells) it is another one, and that is said. Whole but for its mark: no broken header, the mark is what is missing (`mark`, hippoMarkTake())
 */
function hippoHeadTake(array $e, array $read, int $now, bool $keep): array
{
    $id = (string) $e['id'];
    $mk = null;
    $kept = $keep ? hippoHeadAgain($id, $mk) : null;        // out of the file itself: one that can't be read is none
    if ($kept !== null && is_int($e['head']['t'] ?? null)) {
        $kept['t'] = $e['head']['t'];
    }
    $head = $read['head'];
    $since = $e['torn']['boot'] ?? null;
    // one that is over and only still here because another lies aside (hippoHeadOver()): it says nothing about what is on the disk
    $mine = hippoHeadPast(['head' => $kept] + $e, ['open' => $read['open'], 'place' => ''], $head['uuid'] ?? $read['half']['uuid'] ?? null) ? null : $kept;
    $as = fn (?array $head, ?array $half): string => hippoHeadIs($mine, $head, $read['open'], !empty($e['whole']), $since !== null && $since !== hippoBoot() && $read['open'] !== null, $half);
    $is = $as($head, $read['half'] ?? null);
    // LUKS1 has no checksum over its header: what no new password changes has to be the kept one's, else the sheet's block for the header would stop at a header that reads whole again
    if ($is === 'torn' && isset($read['bare']) && $as($read['bare'], null) === 'store' && ($mine === null || $mk === ($read['bare']['mk'] ?? null))) {
        return ['head' => $kept, 'torn' => null, 'whole' => $now] + $e;
    }
    $shut = $is === 'store' && $read['open'] === null && $mine !== null && [$mine['uuid'], $mine['core'], $mine['slots']] !== [$head['uuid'], $head['core'], $head['slots']];
    if ($shut && $mk === ($head['mk'] ?? null)) {
        return ['head' => $kept, 'torn' => null, 'whole' => $now] + $e;
    }
    $is = $shut ? 'other' : $is;
    if ($is !== 'store') {
        $torn = $is === 'none' ? null : ['t' => (int) ($e['torn']['t'] ?? $now), 'boot' => $since ?? hippoBoot()] + (in_array($is, ['other', 'half'], true) ? [$is => true] : []);
        return ['head' => $kept, 'torn' => $torn] + ($is === 'half' ? ['whole' => $now] : []) + $e;
    }
    $e = ['torn' => null, 'whole' => $now] + $e;
    unset($e['over']);
    if (!$keep) {
        return ['head' => null] + $e;
    }
    $sum = md5($read['lean']);
    $same = $kept !== null && [$kept['uuid'], $kept['core'], $kept['slots']] === [$head['uuid'], $head['core'], $head['slots']];
    if ($kept !== null && !$same && (hippoHeadAside($id) || is_file(hippoHeadFile($id, true)))) {
        // whichever lies there, this one or an older: it stays until a start from now on has proved the one that is on the disk now
        $e['before'] = ['boot' => hippoBoot(), 'sure' => $head['v'] === 2 && $kept['core'] !== $head['core']] + ($e['before'] ?? ['t' => $now]);
    } elseif ($same && is_array($e['before'] ?? null) && (!empty($e['before']['sure']) || ($read['open'] !== null && ($e['before']['boot'] ?? '') !== hippoBoot()))) {
        hippoHeadDrop($id, true);
        $e['before'] = null;
    }
    if ($kept === null || $kept['sum'] !== $sum) {
        hippoHeadKeep($id, $read['lean']);
    }
    return ['head' => ['t' => $now, 'sum' => $sum] + array_diff_key($head, ['used' => 1, 'size' => 1, 'mk' => 1])] + $e;
}

/**
 * Is the kept header — or, without one, what is said about the disk's — over? The disk isn't encrypted any more: Unraid has a file system mounted on it that needs no key, and its mark is not the
 * header's. Or the record itself goes by another uuid by now (a new table nobody objected to for HIPPO_SPLIT days, «That was me»), whatever Unraid's setting says. Once over it stays so (`over`).
 * Never while the kept header is the one on the disk ($read: that one's uuid), or the disk is open with exactly this one ($r['open']): then it is the good one, whatever lies at the disk's beginning
 */
function hippoHeadPast(array $e, array $r, ?string $read): bool
{
    $uuid = $e['head']['uuid'] ?? null;
    if ($uuid !== null && in_array($uuid, [$read, $r['open'] ?? null], true)) {
        return false;
    }
    return $uuid !== null && (!empty($e['over']) || !in_array($e['uuid'] ?? '', ['', $uuid], true))
        || !empty($r['mounted']) && empty($r['luks']) && $r['place'] !== 'parity' && !in_array($r['uuid'] ?? '', ['', $uuid], true) && ($uuid !== null || !empty($e['torn']) || !empty($e['whole']));
}

/**
 * A disk's entry with a header that is over (hippoHeadPast()): nothing is broken then, and the old one must not go back onto the disk — it is put aside. With another one there already it stays where
 * it is, for either may be the only good one: marked `over`, no alarm, no block on the sheet (hippoSheetHead()), until that place is free. In doubt the entry as it was
 */
function hippoHeadOver(array $e, array $r, int $now, ?string $read = null): array
{
    $past = hippoHeadPast($e, $r, $read);
    unset($e['over']);
    if (!$past) {
        return $e;
    }
    if (is_array($e['head'] ?? null) && hippoHeadAside((string) $e['id'])) {
        @unlink(hippoHeadFile((string) $e['id']));
        $e = ['head' => null, 'before' => $e['before'] ?? ['t' => $now, 'boot' => hippoBoot(), 'sure' => false]] + $e;
    }
    return ['torn' => null, 'whole' => null] + (is_array($e['head'] ?? null) ? ['over' => true] : []) + $e;
}

/**
 * Does the header put aside go by itself? Only when the disk provably works without any: Unraid has mounted what is on it by now, which needs no key, and the server was started since — and not before
 * HIPPO_SPLIT days. One put aside for a newer header goes in hippoHeadTake(), once that one is proved
 */
function hippoAsideOver(array $e, array $r, int $now, ?string $read = null): bool
{
    $b = $e['before'] ?? null;
    return is_array($b) && empty($r['luks']) && $b['t'] <= $now - HIPPO_SPLIT * 86400 && !in_array($b['boot'] ?? '', ['', hippoBoot()], true) && hippoWorksWith($r, $b['boot'])
        && (($e['head'] ?? null) === null || hippoHeadPast($e, $r, $read));
}

/** The top folders of every place that is well and awake — or that the user had woken —, each in a process of its own: one that never answers costs only itself */
function hippoExamFolders(array $patients, bool $wake, callable $say, array $leave = [], ?callable $holds = null, ?callable $run = null): ?string
{
    $paths = hippoPaths();
    $var = readCfg((string) $paths['var_ini']);
    $all = readCfg((string) $paths['disks_ini'], true);
    $disks = array_combine(array_map(fn ($s, $d) => (string) ($d['name'] ?? $s), array_keys($all), $all), $all);
    $asleep = array_map('diskAsleep', $disks);
    $patients = array_map(fn (array $p): array => ['asleep' => !$wake && baseAsleep((string) $p['name'], $asleep)] + $p, $patients);
    foreach (hippoMapPlaces($patients, ['ready' => diskstateReady($var), 'disks' => $disks, 'parity' => waParity($disks, waBuilding($var, $disks))]) as $name) {
        if (in_array($name, $leave, true)) {
            continue;
        }
        if (($why = $holds === null ? null : $holds()) !== null) {
            return $why;                    // up to HIPPO_MAP_WAIT a place: a backup or a parity check may have begun meanwhile
        }
        $say($name);
        $job = [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', HIPPO_MAP_JOB, ...($wake ? ['--wake'] : []), $name];
        $run !== null ? $run($job) : run($job, HIPPO_MAP_WAIT);
    }
    return null;
}

// ===================================================================== started by the user, or on the user's schedule

/** «Examine now», «Read fresh»: started, or refused with the reason. $one: only this disk's SMART values */
function hippoExamine(bool $wake, ?string $one = null, ?callable $start = null): void
{
    $paths = hippoPaths();
    $disks = readCfg((string) $paths['disks_ini'], true);
    $d = $one === null ? null : hippoAskable($paths)[$one] ?? null;
    if ($one !== null && $d === null) {
        throw new Problem('not_there');
    }
    if ($GLOBALS['hippoExam'] !== null || hippoExamRuns() !== null) {
        throw new Problem('exam_runs');
    }
    $why = hippoHolds(readCfg((string) $paths['var_ini']), $disks, $paths['jobs'] ?? null, $paths['mover'] ?? null);
    if ($why !== null && ($one === null || $why === 'array')) {
        throw new Problem("not_now_$why");
    }
    ($start ?? 'hippoExamStart')([...($wake ? ['wake'] : []), ...($one !== null ? ['read', $one] : []), ...(($d['place'] ?? '') === 'free' ? [diskstateId($d)] : [])]);
}

function hippoExamStart(array $args): void
{
    $GLOBALS['hippoExam'] = hippoStart(HIPPO_EXAM_JOB, $args, true, HIPPO_EXAM_WAIT);
    if ($GLOBALS['hippoExam'] === null) {
        throw new Problem('exam_start');
    }
    $GLOBALS['hippoExam']['one'] = in_array('read', $args, true);
}

function hippoDueFile(): string
{
    return RUN_DIR . '/hippocrash-due';
}

/** php agent.php job hippocrash-exam-due — the user's line in the plugin's cron file: a mark in RAM for his tick, nothing else here */
function hippoDue(): int
{
    @mkdir(RUN_DIR, 0700, true);
    writeAtomic(hippoDueFile(), (string) time(), 0600, 0, 0);
    return 0;
}

/**
 * Every pass: the examination on schedule when its mark is there (one stat in RAM otherwise), tried once a minute until nothing is in the way — a backup that is about to begin neither. After
 * HIPPO_DUE_WAIT it is left out, and the page says so. The parameters: the tests'
 */
function hippoDueTick(?bool $hired = null, ?callable $start = null, ?int $now = null): void
{
    $mark = hippoDueFile();
    if (!is_file($mark) || hrtime(true) < ($GLOBALS['hippoDueNext'] ?? 0)) {
        return;
    }
    $GLOBALS['hippoDueNext'] = hrtime(true) + 60 * 1000000000;
    $now ??= time();
    $at = (int) trim((string) @file_get_contents($mark, false, null, 0, 32));
    if (!($hired ?? deskHired('hippocrash')) || $at <= 0) {
        @unlink($mark);
        return;
    }
    $paths = hippoPaths();
    $next = $paths['backup_next'] ?? officeJobSchedule('backup')['next'];
    $why = hippoHolds(readCfg((string) $paths['var_ini']), readCfg((string) $paths['disks_ini'], true), $paths['jobs'] ?? null, $paths['mover'] ?? null)
        ?? ($next !== null && $next - $now < HIPPO_DUE_AHEAD ? 'run' : null);
    // too old, or from the future (the agent was away, the clock was set): never made up for at an hour nobody chose
    if ($now - $at > HIPPO_DUE_WAIT || $at > $now + 60) {
        @unlink($mark);
        logLine('Dr. Hippocrash: the examination on schedule was left out - its turn never came (' . ($why ?? 'late') . ')');
        hippoExamLast(['at' => $now, 'how' => 'skipped', 'why' => $why ?? 'late', 'slept' => [], 'skipped' => []]);
        return;
    }
    if ($why !== null) {
        return;
    }
    if ($GLOBALS['hippoExam'] !== null || hippoExamRuns() !== null) {
        @unlink($mark);                     // the user's click runs: that is the examination
        return;
    }
    @unlink($mark);
    ($start ?? 'hippoExamStart')([...(hippoFile()['wake'] ? ['wake'] : []), 'plan']);
}

/** The user's schedule set or off (null), and whether it may wake disks */
function hippoSetSchedule(?string $cron, bool $wake, string $file = OFFICE_CRON, bool $apply = true): void
{
    officeJobSetSchedule('hippocrash', $cron, $file, $apply);
    if ($cron === null) {
        @unlink(hippoDueFile());
    }
    hippoFileChange(fn (array $f): array => ['wake' => $wake] + $f);
}

/** The switch for headers: off takes every one of them with it */
function hippoSetHeads(bool $on): void
{
    hippoFileChange(function (array $f) use ($on): array {
        if (!$on) {
            if (hippoHeadsClear() > 0) {
                throw new Problem('heads_left');         // «off» would not be true
            }
            $f['disks'] = array_map(fn (array $e): array => ['head' => null, 'before' => null] + $e, $f['disks']);
        }
        return ['heads' => $on] + $f;
    });
}

/** «I know, thanks»: the word on the old sheets there are today doesn't come back */
function hippoSheetKnows(): void
{
    hippoFileChange(fn (array $f): array => ['sheet_known' => time()] + $f, false);
}

/** The serial in the disk file of the disk that is at this place now */
function hippoFileId(string $place): string
{
    $d = hippoFileDisks(readCfg((string) hippoPaths()['disks_ini'], true))[$place] ?? null;
    $id = $d === null ? '' : diskstateId($d);
    if ($id === '' || !isset(hippoFile()['disks'][$id])) {
        throw new Problem('not_there');
    }
    return $id;
}

/** A disk's header for a download, or the one before it: the packed bytes as base64, and the name of the file */
function hippoHeadGive(string $place, bool $before = false): array
{
    $id = hippoFileId($place);
    $raw = (string) @file_get_contents(hippoHeadFile($id, $before), false, null, 0, 24 << 20);
    if (!is_array(hippoFile()['disks'][$id][$before ? 'before' : 'head'] ?? null) || $raw === '') {
        throw new Problem('not_there');
    }
    return ['name' => basename(hippoHeadFile($id, $before)), 'data' => base64_encode($raw)];
}

// ===================================================================== what the page and his judgement get

/**
 * Does a disk whose table is gone still work? A pool disk does while the kernel remembers its partition (hippoDataStarts()). An array disk runs through md, which Unraid tells itself where the data begins: the kernel's
 * partition is gone at once, the files are not, not even after a restart (tried on Unraid 7.4.1, 2026-12-28: MBR with XFS, GPT with btrfs; no other version). A parity disk has no files to go by. $starts: the kernel's partitions
 */
function hippoStillRuns(array $e, array $d, array $starts): bool
{
    return match ($d['type'] ?? '') {
        'Data'  => ($d['fsStatus'] ?? '') === 'Mounted',
        'Cache' => ($parts = hippoDataStarts($e)) ? (bool) array_intersect($starts, $parts) : $starts !== [],      // no good table to compare with: any the kernel knows
        default => false,
    };
}

/**
 * What he can say of every disk's file without reading one: place => {state: hippoFileStands(), todo: hippoWay(), run: its file system is mounted, table: what stands on the disk in the place of the good one (none | other), after: the server doesn't work with it any more, part: of the mark only something is missing, no
 * other one stands there, head: what is wrong with an encrypted disk's header: gone — the good one is kept | lost — it isn't | other — a whole one, another's | half — one of its two copies, the disk still opens | null, open: it is open now, way: {table,
 * marks, head}: has the sheet blocks for it, held: it is open with the header the record knows — so «That was me» isn't asked about its mark —, cant: why he wouldn't operate on it, mute: the last examination got nothing out of it, e: its entry|null, d: hippoFileDisks()}. $disks: disks.ini
 */
function hippoFileNow(array $file, array $disks, int $now, string $sys = '/sys/class/block', ?string $boot = null): array
{
    $boot ??= hippoBoot();
    $out = [];
    $run = hippoRun();
    $flash = hippoOpRecord();
    $look = hippoOpKept('look');
    $look = ($look['boot'] ?? null) === $boot ? (array) ($look['disks'] ?? []) : [];
    $free = array_map('diskstateId', hippoFreeDisks(hippoPaths(), $disks));
    foreach (hippoFileDisks($disks) as $name => $d) {
        $e = $d['twin'] ? null : $file['disks'][diskstateId($d)] ?? null;
        $k = hippoKernel(basename((string) $d['device']), $sys);
        $parts = $k === null || in_array($d['status'] ?? '', ['DISK_NEW', 'DISK_DSBL_NEW'], true) ? null : $k['parts'];
        $starts = $parts === null ? null : array_column($parts, 'start');
        $state = $e === null ? 'none' : hippoFileStands($e, $parts, $boot, $now, $run, $d['up'] || ($d['fsStatus'] ?? '') === 'Mounted', hippoOpLast(diskstateId($d), (int) ($e['seen'] ?? 0)));
        $data = $k === null ? null : hippoDataPart((string) $name, $d, $k, $sys, $e ?? []);
        $open = $data === null ? null : hippoOpenWith($data['dev'], $sys);
        $held = $e !== null && hippoHeld($e, $open);
        $new = $e !== null && !$held && empty($e['torn']['other']) && hippoStranger($e);     // no broken header: something else stands where it was
        $state = $state === 'mark' && !empty($e['torn']) && !$new ? 'ok' : $state;   // the header says it better: its mark is a part of it
        $sheet = $e === null ? [] : hippoSheetOf($e, (string) $name, $d);
        // the operating table has the flash's copy alone, and says now already what it would say then
        $copy = $flash[diskstateId($d)] ?? null;
        $cant = is_array($e['table'] ?? null) && ($copy['table']['key'] ?? null) !== $e['table']['key'] ? 'flash'
            : hippoOpCant($copy === null ? null : array_intersect_key($e ?? [], ['proof' => 1]) + $copy, (string) $name, ['twin' => $d['twin'] || in_array(diskstateId($d), $free, true)] + $d, ['block' => $sys] + hippoPaths());
        // he looked at it on the operating table since, and couldn't help: nobody is sent there again, until an examination says otherwise
        $saw = $look[diskstateId($d)] ?? [];
        $cant ??= ($saw['name'] ?? null) === (string) $name && ($saw['at'] ?? 0) > (int) ($e['seen'] ?? 0) && in_array($saw['no'] ?? null, HIPPO_OP_READ, true) ? $saw['no'] : null;
        $todo = hippoWay($state, $cant, !empty($sheet['table']) && $sheet['beside'] !== 'unread', !empty($sheet['head']));
        // it didn't answer at the last examination: the next one asks it again. And an operation that went wrong since: nobody knows what stands there now, so one step comes before every other
        $todo = $todo === 'again' && $cant === 'unread' || in_array($todo, ['operate', 'sheet', 'forum', 'again'], true) && $state === 'gone' && hippoOpOpen(diskstateId($d), (int) ($e['seen'] ?? 0)) ? 'examine' : $todo;
        $out[(string) $name] = ['state' => $state, 'todo' => $todo, 'run' => ($d['fsStatus'] ?? '') === 'Mounted' || $d['up'], 'table' => $state !== 'gone' ? null : (!empty($e['gone']['other']) || is_array($e['new'] ?? null) ? 'other' : 'none'), 'after' => $state === 'gone' && !hippoStillRuns($e, $d, $starts ?? []), 'part' => $state === 'mark' && (!$e['mark']['marks'] || $e['mark']['uuid'] === $e['uuid']),
                                'head' => empty($e['torn']) || $new ? null : (!empty($e['torn']['other']) ? 'other' : (!empty($e['torn']['half']) ? 'half' : (empty($e['head']) ? 'lost' : 'gone'))), 'open' => $open !== null, 'held' => $held,
                                'way' => array_map(fn (string $w): bool => !empty($sheet[$w]), ['table' => 'table', 'marks' => 'marks', 'head' => 'head']), 'cant' => $cant, 'mute' => in_array((string) $name, (array) ($file['last']['skipped'] ?? []), true) && (int) ($e['seen'] ?? 0) < (int) ($file['last']['at'] ?? 0), 'e' => $e, 'd' => $d];
    }
    // what hit one disk may have hit another, and that one still works as long as the server doesn't start: was every other one he has a table of examined since (or in the very examination that found it)
    $exam = is_int($file['at'] ?? null) && is_int($file['last']['at'] ?? null) ? [$file['at'], $file['last']['at']] : [PHP_INT_MAX, 0];
    foreach ($out as $name => $x) {
        $t = $x['e']['gone']['t'] ?? $now;
        $since = $exam[0] <= $t && $t <= $exam[1] ? $exam[0] : $t;
        $out[$name]['more'] = $x['state'] === 'gone' && array_filter($out, fn (array $y, int|string $n): bool => (string) $n !== (string) $name && $y['d']['place'] !== 'parity' && is_array($y['e']['table'] ?? null) && $y['e']['seen'] < $since && !hippoExamOut($y['d']), ARRAY_FILTER_USE_BOTH) !== [];
    }
    return $out;
}

/** What the record says is on a disk, as Unraid writes it (luks:xfs); '' — it doesn't know. Not the type set in Unraid: that is what somebody chose there, and the disk may have something else on it */
function hippoFsOf(?array $e): string
{
    $fs = (string) ($e['fs'] ?? '');
    return in_array($fs, ['', 'auto'], true) ? '' : (!empty($e['luks']) ? 'luks:' : '') . $fs;
}

/** The disk file as his page shows it (desk.js: file()). $all: disks.ini — for `rest`: every other disk that has a place here, missing or without a serial: the sheet names it all the same */
function hippoFilePage(array $file, array $now, array $ill, array $home, array $all = []): array
{
    $rest = [];
    foreach ($all as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if (in_array($d['type'] ?? '', ['Parity', 'Data', 'Cache'], true) && !isset($now[$name]) && diskstateAssigned($d)) {
            $id = diskstateId($d) ?: (string) ($d['idSb'] ?? '');
            $rest[] = ['name' => $name, 'place' => ['Parity' => 'parity', 'Data' => 'data', 'Cache' => 'pool'][$d['type']], 'pool' => $d['type'] === 'Cache' ? hippoPoolOf($name, $all) : null, 'id' => $id, 'size' => num((string) (($d['size'] ?? '') ?: ($d['sizeSb'] ?? '0'))) * 1024 ?: null,
                       'fs' => hippoFsOf($file['disks'][$id] ?? null) ?: (string) ($d['fsType'] ?? ''), 'at' => $id === '' ? null : $file['disks'][$id]['seen'] ?? null];
        }
    }
    $disks = $of = [];
    foreach ($now as $x) {                      // Unraid names a pool's file system at its first disk only
        $of[$x['d']['pool'] ?? ''] ??= ($x['d']['fsType'] ?? '') ?: null;
    }
    foreach ($now as $name => $x) {
        ['e' => $e, 'd' => $d] = $x;
        $fs = (string) ($d['fsType'] ?? '') ?: ($d['pool'] !== null ? (string) $of[$d['pool']] : '');
        $t = $e['table'] ?? null;
        $less = $x['state'] === 'alike' ? hippoLacks($e) : [];
        $new = $x['state'] === 'changed' || $less ? $e['new'] : null;   // … which holds a table that leads to other files. One that leads to the same (`alike`) is the record's next one, as soon as Unraid has mounted the disk with it
        $shown = $new ?? $t;
        $old = array_values(array_filter([...($new !== null ? [$t] : []), ...(array) ($e['was'] ?? [])], 'is_array'));
        $disks[] = ['name' => (string) $name, 'place' => $d['place'], 'pool' => $d['pool'], 'mates' => $d['mates'], 'id' => diskstateId($d), 'size' => $e['size'] ?? (num((string) ($d['size'] ?? '0')) * 1024 ?: null), 'sector' => $e['sector'] ?? null,
                    'fs' => $d['place'] === 'parity' ? '' : (hippoFsOf($e) ?: $fs), 'uuid' => $e['uuid'] ?? '', 'beside' => array_map(fn (array $b): array => ['type' => $b[1], 't' => $b[2]], $e['besides'] ?? []), 'label' => $shown['label'] ?? null, 'state' => $x['state'], 'blind' => !empty($e['blind']), 'at' => !empty($e['flash']) ? $t['t'] ?? null : $e['seen'] ?? null,
                    'since' => match ($x['state']) { 'gone' => $e['gone']['t'] ?? $e['new']['t'] ?? null, 'mark' => $e['mark']['t'] ?? null, default => $new['t'] ?? null }, 'shut' => !empty($new['shut']), 'less' => $less, 'todo' => $x['todo'], 'more' => $x['more'], 'run' => $x['run'], 'other' => $x['table'] === 'other', 'after' => $x['after'], 'part' => $x['part'], 'held' => $x['held'], 'way' => $x['way'], 'was_at' => $t['last'] ?? null, 'asleep' => diskAsleep($d), 'skip' => in_array((string) $name, $ill, true), 'cant' => $x['cant'],
                    'luks' => !empty($e['luks']) || str_starts_with((string) ($d['fsType'] ?? ''), 'luks:'), 'head' => $e['head']['t'] ?? null, 'before' => $e['before']['t'] ?? null, 'torn' => $x['head'], 'lost' => $x['state'] === 'gone' && $t === null ? ['at' => $e['gone']['at'] ?? null, 'bytes' => ($e['psize'] ?? 0) ?: null] : null, 'table' => $shown['text'] ?? '',
                    'was' => array_map(fn (array $o): array => ['t' => (int) ($o['last'] ?? $o['t']), 'table' => (string) ($o['text'] ?? '')], $old),
                    'sheet' => $e === null ? null : ['t' => $t['last'] ?? null, 'label' => $t['label'] ?? null, 'text' => $t['text'] ?? ''] + hippoSheetOf($e, (string) $name, $d)];
    }
    $heads = array_filter(array_column($disks, 'head'));
    return ['at' => $file['at'], 'run' => hippoExamRuns(), 'schedule' => officeJobSchedule('hippocrash', $GLOBALS['hippoCron'] ?? OFFICE_CRON), 'wake' => $file['wake'], 'last' => $file['last'],
            'heads' => ['on' => $file['heads'], 'n' => count(array_filter(array_column($disks, 'luks'))), 'at' => $heads ? min($heads) : null], 'home' => $home + ['flash' => is_file(hippoFlashFile())], 'disks' => $disks, 'rest' => $rest];
}

/**
 * Where the disk file lies, and how far it gets from there: boot — what Unraid starts from: stick | disk (7.3's internal boot) · saved — does Mr. Backupsy's run save it · on — the pool the data folder
 * is on, null: not known without looking · same — on the very disks Unraid starts from · share, away, partners: is the data folder itself saved elsewhere, and does it go to a partner ·
 * unset: no backup set up at Mr. Backupsy's, so whether it is in one isn't known. $disks: disks.ini
 */
function hippoHome(array $settings, ?array $truth, array $apps, array $disks, string $dir = DATA_DIR, string $shares = WA_SHARES_DIR): array
{
    $flash = backupProtectionInfo('/boot/config', $settings, $apps, $truth);
    $on = $share = null;
    if (preg_match('#^/mnt/([^/]+)/([^/]+)(/.*)?$#D', $dir, $m)) {
        $share = $m[2];
        $cfg = readCfg("$shares/$share.cfg");
        $on = !in_array($m[1], ['user', 'user0'], true) ? $m[1] : (in_array($cfg['shareUseCache'] ?? '', ['only', 'prefer'], true) ? (string) ($cfg['shareCachePool'] ?? '') ?: null : null);
    }
    $data = $share === null ? null : backupProtectionInfo("/mnt/user/$share" . ($m[3] ?? ''), $settings, $apps, $truth);
    $boot = array_map(fn (array $d): string => hippoOnDisk((string) ($d['device'] ?? '')), array_filter($disks, fn (array $d): bool => ($d['type'] ?? '') === 'Boot' && ($d['device'] ?? '') !== ''));
    $pool = array_map(fn (array $d): string => hippoOnDisk((string) ($d['device'] ?? '')), $on === null ? [] : diskstatePlacesOf($on, $disks));
    return ['boot' => $boot ? 'disk' : 'stick', 'same' => (bool) array_intersect($boot, $pool), 'saved' => !in_array($flash['level'], [null, 'none'], true), 'on' => $on, 'share' => $share, 'away' => $data !== null && in_array($data['level'], ['offsite', 'usb'], true), 'partners' => array_values($data['partners'] ?? []), 'unset' => !$settings];
}
