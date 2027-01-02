<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's operating table — the one place where he writes to a disk: a partition table from the disk file goes back onto the one disk it came from, on the user's click. Nothing else is
 * ever written: no file system, no mark, no key area, no file.
 *
 * It is done with the array stopped, and then there is no data folder and no agent. So everything here lives from the record's copy on the flash (hippoFlashFile()), Unraid's files in RAM and the disk itself:
 *
 *   hippoOpNight()   the night shift's look (agent.php nightShift(), every second): what the page may show (state.json), and the click the web side left (ask.json) started as a job
 *   hippoOpJob()     the job, a process of its own without the data folder (`agent.php ramjob hippocrash-op look | write … | undo …`): reads, checks, saves, writes, compares
 *   hippoOpTick()    the agent, once the array runs: the log of the operations from the flash into the data folder
 *   src/hippocrash-stopped.php   the web side's part: hands out state.json, leaves ask.json
 *
 * What is written and checked on the way is the sheet's: the four blocks of hippoSheet(), each run exactly as it stands there, the next one only after OK. What the job asks itself comes before them
 * (hippoOpNo(), hippoOpHeld(), hippoOpRead()) and once more right before the block that writes. In doubt: no.
 *
 * In RAM (RUN_DIR/hippocrash-op/): state.json · ask.json · look.json — what the disks looked like at the last «look» · step.json — how far the job is · lock. On the flash: hippocrash-ops.json — the log, one entry an
 * operation, written before anything goes to the disk; and in /boot what stood on the disk before (`<place>-<serial>-<time>-start.img`, `-end.img`), which stays when he is let go
 */

const HIPPO_OP_JOB   = 'hippocrash-op';
const HIPPO_OPS      = 'hippocrash-ops.json';
const HIPPO_OPS_MAX  = 30;                 // operations kept in the log
const HIPPO_OP_WAIT  = 300;                // s: one block — each place it asks about may be read from a disk that spins up first
const HIPPO_OP_ASK   = 30;                 // s: a click older than this is nobody's wish any more
const HIPPO_OP_SETTLE = 30;                // s: so long after a job of his Unraid may take to read the disk anew (about 10 in the lab)
const HIPPO_OP_LONG  = 300;                // s: an array that starts or stops for longer than this does so unusually long
const HIPPO_OP_EVERY = 5;                  // s between two looks at Unraid's files in RAM
const HIPPO_OP_ROOM  = 16 << 20;           // bytes that stay free on the flash besides the backup
const HIPPO_OP_DONE  = ['ok', 'reboot', 'half'];       // phases after which something of his stands on the disk
/** Why he wouldn't operate though he may look: then the page knows at least whether anything is wrong with the disk */
const HIPPO_OP_READ  = ['fs', 'kind', 'pool', 'other', 'way', 'beside', 'examine', 'early', 'bare', 'proof', 'long', 'torn'];

// ===================================================================== where things are

function hippoOpDir(): string
{
    return $GLOBALS['hippoOpDir'] ?? RUN_DIR . '/hippocrash-op';
}

/** The log of the operations on the flash, and where its copy goes once the array runs */
function hippoOpLog(): string
{
    return $GLOBALS['hippoOpLog'] ?? LETGO_FLASH . '/' . HIPPO_OPS;
}

function hippoOpLogCopy(): string
{
    return $GLOBALS['hippoOpLogCopy'] ?? DATA_DIR . '/' . HIPPO_OPS;
}

/** One of his small files in RAM: root's alone, in a real folder */
function hippoOpKeep(string $what, ?array $x): void
{
    $dir = hippoOpDir();
    if ($x === null) {
        @unlink("$dir/$what.json");
        return;
    }
    is_dir($dir) || @mkdir($dir, 0700, true);
    writeAtomic("$dir/$what.json", jsonEncode($x), 0600, 0, 0);
}

function hippoOpKept(string $what): array
{
    clearstatcache(true, hippoOpDir() . "/$what.json");
    return readJson(hippoOpDir() . "/$what.json") ?? [];
}

/** The operations so far, newest first, only those in their shape. The end of one that the flash didn't take (hippoOpNoted()) is in RAM: as long as the server runs, no finished operation is taken for one that was broken off */
function hippoOps(): array
{
    $x = readJson(hippoOpLog())['ops'] ?? null;
    $whole = fn ($o): bool => is_array($o) && !array_filter(['op', 'name', 'id', 'phase', 'boot', 'start'], fn (string $k): bool => !is_string($o[$k] ?? null)) && is_int($o['at'] ?? null) && is_array($o['saves'] ?? null);
    $ops = is_array($x) ? array_values(array_filter($x, $whole)) : [];
    $late = hippoOpKept('late');
    if (!$whole($late) || $late['boot'] !== hippoBoot()) {
        return $ops;
    }
    // … nor is it forgotten while the flash is away altogether
    return !in_array($late['op'], array_column($ops, 'op'), true) ? [$late, ...$ops] : array_map(fn (array $o): array => $o['op'] === $late['op'] && in_array($o['phase'], ['writing', 'undoing'], true) ? $late : $o, $ops);
}

/** One entry of the log brought up to date, or a new one; read again from the flash itself before this returns, or it throws: what isn't written down isn't done */
function hippoOpNote(array $op): array
{
    $ops = array_values(array_filter(hippoOps(), fn (array $o): bool => $o['op'] !== $op['op']));
    $json = jsonEncode(['v' => 1, 'ops' => array_slice([$op, ...$ops], 0, HIPPO_OPS_MAX)]);
    writeAtomic(hippoOpLog(), $json, 0600, 0, 0);
    if (hippoOpFromFlash(hippoOpLog()) !== $json) {
        throw new RuntimeException('the log on the flash could not be written');
    }
    hippoOpKeep('late', null);
    return $op;
}

/** … and where the disk was written to already, or won't be: then the log that fails changes nothing of that, and what is said comes from the disk. [the entry, could it be written down] */
function hippoOpNoted(array $op): array
{
    try {
        return [hippoOpNote($op), true];
    } catch (Throwable $e) {
        logLine('Dr. Hippocrash: an operation is over, and its log could not be brought up to date - ' . $e->getMessage());
        hippoOpKeep('late', $op);
        return [$op, false];
    }
}

/** Does one of his operations run: seen by its lock, never taken for that */
function hippoOpRuns(): bool
{
    return is_file(hippoOpDir() . '/lock') && flockHeld(hippoOpDir() . '/lock');
}

// ===================================================================== may it be done at all: from Unraid's files and the kernel, no disk is asked

/**
 * Is the array stopped for sure: Unraid says so in exactly that word, and the kernel has none of its devices. Starting, stopping, formatting, a file that can't be read: no.
 * Never ask the driver itself, neither by /proc/mdstat nor by mdcmd: with the array stopped Unraid loads it anew whenever something about a disk changes, so after every operation here, and whoever reads /proc/mdstat in that moment
 * crashes the kernel (BUG in md_seq_show, Unraid 7.4): from then on no array starts before the server was restarted. One single read is enough (testHippoNoDriver).
 * A server with pools alone, no place for an array at all: Unraid 7.4.1 writes «STOPPED» there as well (read on a real one, 2027-01-02). Its own page takes a stopped one with «STARTED» too, so there fsState and the devices alone decide (hippoOpNoArray()).
 * What makes up for it: Unraid writes «Starting» into var.ini before it does anything else for a start, and then waits for event/starting, which waits for a job of his (hippoOpGuard())
 */
function hippoOpStopped(array $var, array $paths): bool
{
    $runs = array_filter(@scandir($paths['block'] ?? '/sys/class/block') ?: ['md1'], fn (string $n): bool => preg_match('/^md\d+(?:p\d+)?$/D', $n) === 1);
    return ($var['fsState'] ?? '') === 'Stopped' && (!str_starts_with((string) ($var['mdState'] ?? 'STARTED'), 'STARTED') || hippoOpNoArray($var, $paths)) && $runs === [];
}

/** Has this server no array at all, only pools: Unraid counts no place for one (its own question, ArrayOperation.page), and no disk stands in one */
function hippoOpNoArray(array $var, array $paths): bool
{
    $disks = readCfg((string) $paths['disks_ini'], true);
    return ($var['SYS_ARRAY_SLOTS'] ?? '') === '0' && $disks !== [] && !array_filter($disks, fn (array $d): bool => in_array($d['type'] ?? '', ['Parity', 'Data'], true) && ($d['id'] ?? '') . ($d['idSb'] ?? '') . ($d['device'] ?? '') !== '');
}

/**
 * The same question as the last step before the first byte is written, in the block itself: its own questions before that read the disk, and may take their time. From here to the end of the writing it is the other side that waits:
 * an array start that begins now is held by event/starting until this job has let go of its lock
 */
function hippoOpGuard(array $paths): array
{
    $block = $paths['block'] ?? '/sys/class/block';
    return ["grep -qxF 'fsState=\"Stopped\"' " . ($paths['var_ini'] ?? '/var/local/emhttp/var.ini'), "[ -d $block ]", "( for X in $block/md[0-9]*; do [ ! -e \$X ] || exit 1; done )"];
}

/**
 * Why nothing is written onto the disk at this place, by everything that can be known without asking a disk or the rest of the server; null: nothing speaks against it yet. $e: its entry in the disk file, $d: hippoOpDisks()
 *   array     the array isn't stopped · unsure: … or the last block said OK and nothing changed here (astray): its name led somewhere else, and it would again · the rest: hippoOpCant()
 */
function hippoOpNo(?array $e, string $name, ?array $d, array $var, array $paths): ?string
{
    if (!hippoOpStopped($var, $paths)) {
        return 'array';
    }
    $last = $d === null ? null : array_values(array_filter(hippoOps(), fn (array $o): bool => $o['id'] === diskstateId($d) && $o['phase'] !== 'stop'))[0] ?? null;
    return hippoOpCant($e, $name, $d, $paths) ?? ($last !== null && $last['phase'] === 'astray' && $last['boot'] === hippoBoot() ? 'unsure' : null);
}

/**
 * … and what of it is known while the array still runs: said then already, before anybody stops it for nothing (hippoFileNow()'s `cant`).
 *   none      no table of it is in the file                    · blind    he never saw it mounted here: whatever he has of it may be what was wrong with it
 *   examine   examined by an old version alone (`ran`, or what stands beside its file system, isn't known), and now it runs: the next examination tells · early: … and it doesn't run · beside: what stands there has no uuid
 *   unsure    nobody can say that this device is that disk     · size     it isn't as big as it was
 *   placed    Unraid doesn't take it for the good disk of this place (after «New Config», while it is built anew): said before the next one, for such a disk is never «ill» · new: … it takes it for a new one, and a parity disk works: then
 *             it empties the disk as soon as the array starts
 *   errors    Unraid counts errors on it or has shut it off, or he himself found something wrong with it (`ill`: hippoFlashIll())
 *   parity, moved, pool, other, way, kind: hippoSheetOf() · fs, bare, proof, long, torn, unread: what stood there at the last examination (hippoProofNo()); an entry that doesn't say so goes by its file system alone
 */
function hippoOpCant(?array $e, string $name, ?array $d, array $paths): ?string
{
    if ($d === null || ($d['twin'] ?? true)) {
        return 'unsure';
    }
    if ($d['place'] === 'parity') {
        return 'parity';
    }
    if ($e === null || !is_array($e['table'] ?? null)) {
        return !empty($e['blind']) ? 'blind' : 'none';
    }
    $sheet = hippoSheetOf($e, $name, $d);
    $sys = (string) ($paths['block'] ?? '/sys/class/block');
    $k = hippoKernel(basename((string) $d['device']), $sys);
    $byid = hippoSureName($d, $sys);
    // with another table on it an array disk's first partition is too small for its place: Unraid calls it wrong, and it is the very disk that belongs there
    $status = (string) ($d['status'] ?? '');
    $placed = in_array($status, ['DISK_OK', ''], true) || $status === 'DISK_WRONG' && $d['place'] === 'data' && ($d['id'] ?? '') !== '' && ($d['id'] ?? '') === ($d['idSb'] ?? null);
    return match (true) {
        !empty($e['blind']) => 'blind',
        !$placed && $status !== 'DISK_DSBL' => $d['place'] === 'data' && in_array($status, ['DISK_INVALID', 'DISK_DSBL_NEW'], true) ? 'placed' : ($d['place'] === 'data' && $status === 'DISK_NEW' && hippoOpParity($paths) ? 'new' : 'assigned'),       // (being built anew: its old table is worth nothing · after «New Config», or another disk's place)
        $sheet['no'] !== null => $sheet['no'],
        empty($e['ran']) || $sheet['beside'] === 'unread' => $d['up'] ? 'examine' : 'early',
        $sheet['beside'] !== null => 'beside',
        $sheet['table'] === [] || ($e['uuid'] ?? '') === '' => 'way',
        $k === null || $byid === '' || $byid !== ($e['byid'] ?? null) || diskstateId($d) !== ($e['id'] ?? null) => 'unsure',
        $k['size'] !== ($e['size'] ?? null) || $k['sector'] !== ($e['sector'] ?? null) => 'size',
        num((string) ($d['numErrors'] ?? '0')) > 0 || !empty($e['ill']) || $status === 'DISK_DSBL' => 'errors',
        is_array($e['proof'] ?? null) => hippoProofNo($e['proof'] + ['own' => null, 'fits' => true, 'moved' => false, 'leads' => null]),
        default => in_array((string) ($e['fs'] ?? ''), ['', 'auto', ...HIPPO_READS], true) || !empty($e['luks']) ? null : 'fs',
    };
}

/**
 * What Unraid would change as soon as the array starts, place by place, by its own files: [{name, place, how, parity}], [] — nothing. Every place is asked, an empty one too: Unraid may be waiting for a disk there (idSb: the serial it expects).
 *   absent, swapped  that disk isn't there, or another one is · empties  it takes this disk for a new one, and a parity disk works · emulated  the disk is out of service, and parity stands in for it · rebuilds  it goes on building it anew
 *   main     whatever else it says of a place, and every word not known here, or none: Unraid's own page has to be read; so too when the file itself says nothing, when parity can't stand in for all that are out of service, and when Unraid announces a rebuild or a clearing (mdResyncAction) that no place tells of ·
 *            a parity disk out of service changes nothing
 * parity, of an array disk: are there enough working parity disks for all that aren't there or aren't right; null: of no other place that is a question
 * mdState says nothing of pools, so their places are asked here alone
 */
function hippoOpPlaces(array $paths, array $record): array
{
    $all = array_filter(readCfg((string) $paths['disks_ini'], true), fn (array $d): bool => !in_array($d['type'] ?? '', ['Flash', 'Boot'], true));
    $out = $all === [] ? [['name' => '', 'place' => '', 'how' => 'main']] : [];
    foreach ($all as $section => $d) {
        $place = ['Parity' => 'parity', 'Data' => 'data', 'Cache' => 'pool'][$d['type'] ?? ''] ?? '';
        $name = (string) ($d['name'] ?? $section);
        [$id, $due, $is] = [(string) ($d['id'] ?? ''), (string) ($d['idSb'] ?? ''), (string) ($d['status'] ?? '')];
        $how = match (true) {
            $place === '' => 'main',
            $id === '' => match (true) {
                $is === 'DISK_NP_DSBL' && $place !== 'pool' => $place === 'data' ? 'emulated' : null,
                $due !== '' || $is === 'DISK_NP_MISSING' => 'absent',
                default => $is === 'DISK_NP' ? null : 'main',
            },
            $due !== '' && $id !== $due => 'swapped',
            $is === 'DISK_OK' => null,
            $place === 'pool' => 'main',
            $is === 'DISK_DSBL' => $place === 'data' ? 'emulated' : null,
            in_array($is, ['DISK_INVALID', 'DISK_DSBL_NEW'], true) => ($record[diskstateId($d)]['name'] ?? $name) === $name ? 'rebuilds' : 'swapped',
            $is === 'DISK_NEW' && $place === 'data' && hippoOpParity($paths) => 'empties',
            default => 'main',
        };
        $how === null || $out[] = ['name' => $name, 'place' => $place, 'how' => $how];
    }
    $enough = count(array_filter($out, fn (array $x): bool => $x['place'] === 'data' && $x['how'] !== 'empties')) <= hippoOpParities($paths);
    $out = array_map(fn (array $x): array => ['how' => $x['how'] === 'emulated' && !$enough ? 'main' : $x['how'], 'parity' => $x['place'] === 'data' ? $enough : null] + $x, $out);
    $plan = explode(' ', (string) (readCfg((string) $paths['var_ini'])['mdResyncAction'] ?? ''))[0];
    $told = array_intersect(array_column($out, 'how'), ['rebuilds', 'empties', 'swapped', 'main']) !== [];
    return in_array($plan, ['recon', 'clear'], true) && !$told ? [...$out, ['name' => '', 'place' => '', 'how' => 'main', 'parity' => null]] : $out;
}

/** hippoFileDisks(), and a serial that a disk without a place says too is no disk's: nobody knows then which of them a name of /dev/disk/by-id leads to */
function hippoOpDisks(array $paths): array
{
    $all = readCfg((string) $paths['disks_ini'], true);
    $free = array_map('diskstateId', hippoFreeDisks($paths, $all));
    return array_map(fn (array $d): array => ['twin' => $d['twin'] || in_array(diskstateId($d), $free, true)] + $d, hippoFileDisks($all));
}

/**
 * Who works with this disk or one of its partitions right now, null: nobody. Everything the server could hold one with, each asked for itself; one that can't be asked counts as yes.
 *   mount  a file system of it is mounted, in whatever process's view · swap · over  something of the kernel's is built on it (device mapper, md …) · btrfs · zfs  an imported pool has it · loop · target  it is given to another
 *   machine (iSCSI) · open  a program has it open: a running VM it was handed to, a copy, a check
 */
function hippoOpHeld(array $k, array $paths): ?string
{
    $sys = $paths['sys'] ?? '/sys';
    $proc = $paths['proc'] ?? '/proc';
    $block = (string) ($paths['block'] ?? '/sys/class/block');
    $devs = [$k['dev'], ...array_column($k['parts'], 'dev')];
    $nodes = array_map(fn (string $d): string => "/dev/$d", $devs);
    $nr = array_map(fn (string $d): string => trim((string) @file_get_contents("$block/$d/dev")), $devs);
    if (in_array('', $nr, true)) {
        return 'open';
    }
    $is = fn (string $path): bool => in_array($path, $nodes, true) || str_starts_with($path, '/dev/') && in_array((string) @realpath($path), $nodes, true);
    $swaps = @file_get_contents("$proc/swaps");
    $own = @file_get_contents("$proc/self/mountinfo");
    if (!is_string($swaps) || !is_string($own)) {
        return 'mount';
    }
    foreach (explode("\n", $swaps) as $line) {
        if ($is(strtok($line, " \t") ?: '')) {
            return 'swap';
        }
    }
    $btrfs = array_merge([], ...array_map(fn (string $uuid): array => btrfsSysList("$uuid/devices", "$sys/fs/btrfs"), btrfsSysList('', "$sys/fs/btrfs")));
    foreach ($devs as $d) {
        if (array_diff(@scandir("$block/$d/holders") ?: [], ['.', '..'])) {
            return 'over';
        }
        if (in_array($d, $btrfs, true)) {
            return 'btrfs';
        }
    }
    foreach (glob("$sys/block/loop*/loop/backing_file") ?: [] as $f) {
        if ($is(trim((string) @file_get_contents($f)))) {
            return 'loop';
        }
    }
    foreach (glob("$sys/kernel/config/target/core/*/*/udev_path") ?: [] as $f) {
        if ($is(trim((string) @file_get_contents($f)))) {
            return 'target';
        }
    }
    // every process: what is mounted where it lives (a container has a view of its own), and what it has open. The name it was opened by says little, the device's numbers all
    $views = [];
    $mounted = function (string $text) use ($nr, $is): bool {
        foreach (explode("\n", $text) as $line) {
            $w = explode(' ', $line);
            $from = $w[(int) array_search('-', $w, true) + 2] ?? '';
            if (in_array($w[2] ?? '', $nr, true) || $is($from)) {
                return true;
            }
        }
        return false;
    };
    if ($mounted($own)) {
        return 'mount';
    }
    foreach (glob("$proc/[0-9]*", GLOB_ONLYDIR) ?: [] as $p) {
        $view = (string) @readlink("$p/ns/mnt");
        if (!isset($views[$view])) {
            $views[$view] = true;
            if ($mounted((string) @file_get_contents("$p/mountinfo"))) {
                return 'mount';
            }
        }
        foreach (@scandir("$p/fd") ?: [] as $fd) {
            $to = ctype_digit($fd) ? (string) @readlink("$p/fd/$fd") : '';
            $s = str_starts_with($to, '/dev/') ? @stat("$p/fd/$fd") : false;                // nothing else is asked: a file on a server that is gone would never answer
            $kind = $s === false ? 0 : $s['mode'] & 0170000;
            if ($is($to) || $kind === 0060000 && in_array(hippoOpNumbers($s['rdev']), $nr, true) || $kind === 0020000 && hippoOpRaw($to, hippoOpNumbers($s['rdev']), $k['dev'], $sys)) {
                return 'open';
            }
        }
    }
    if (is_dir("$sys/module/zfs")) {
        [$exit, $out] = run([(string) ($paths['zpool'] ?? 'zpool'), 'status', '-LP'], 30);
        if ($exit !== 0 || array_filter(preg_split('/\s+/', $out) ?: [], $is)) {
            return 'zfs';
        }
    }
    return null;
}

/**
 * Is this character device the disk by its other name, the one SCSI commands go to (/dev/sg3, /dev/bsg/…, an NVMe's /dev/ng0n1): a VM that was handed the whole disk has that one open and no other. The kernel says which disk
 * lies behind it; an sg it says nothing of counts as this one
 */
function hippoOpRaw(string $path, string $nr, string $dev, string $sys): bool
{
    if (preg_match('#^/dev/ng(\d+n\d+)$#D', $path, $m)) {
        return "nvme$m[1]" === $dev;
    }
    $of = "$sys/dev/char/$nr/device";
    return is_dir("$of/block/$dev") || str_starts_with($nr, '21:') && !is_dir($of);
}

/** A device's number as the kernel writes it in its own files: major:minor */
function hippoOpNumbers(int $rdev): string
{
    return (($rdev >> 8 & 0xfff) | ($rdev >> 32 & ~0xfff)) . ':' . (($rdev & 0xff) | ($rdev >> 12 & ~0xff));
}

// ===================================================================== what stands on the disk

/**
 * The disk itself, read (both its ends, and where its data must begin): {state, seen, now, leads, no}. Null: it didn't answer as it should. $wrong: Unraid calls it the wrong one for its place, though it is the very disk.
 *   state  ok: the good table · gone: none · front, end: only that one of a GPT's two copies is broken, the other is the good one · other: another table, whole
 *   seen   what both ends look like: the click and the job must mean the same · now: what the table of today says, in sfdisk's words · parts: how many partitions it has
 *   leads  where a table of today's that isn't the good one leads (hippoProof()) · no: what stands there speaks against it (hippoProofNo()) · proof: all of it
 */
function hippoOpRead(array $e, array $k, bool $wrong = false): ?array
{
    [$a, $start] = hippoAsk('start', $k['dev']);
    [$b, $end] = hippoAsk('spot', $k['dev'], ['n' => HIPPO_MIB, 'at' => $k['size'] - HIPPO_MIB]);
    if ($a !== 0 || $b !== 0 || strlen($start) !== HIPPO_MIB || strlen($end) !== HIPPO_MIB) {
        return null;
    }
    $good = $e['table'];
    $t = hippoTable($start, $end, $k['size'], $k['sector']);
    $spare = hippoGpt($end, $k['size'] - HIPPO_MIB, $k['size'] - $k['sector'], $k['sector']);
    $state = match (true) {
        $t === null => ($spare['key'] ?? null) === $good['key'] ? 'front' : 'gone',
        $t['key'] !== $good['key'] => 'other',
        $good['tail'] !== null && $t['tail'] === null => 'end',
        default => 'ok',
    };
    $proof = hippoProof($e, $k, $t, $spare);
    if ($proof === null) {
        return null;
    }
    [$exit, $words] = hippoAsk('table', $k['dev']);
    return ['state' => $state, 'seen' => hash('sha256', $start . $end), 'now' => $exit === 0 ? substr(trim($words), 0, 4096) : '', 'parts' => count($t['parts'] ?? []), 'leads' => $proof['leads'], 'proof' => $proof,
            'no' => hippoProofNo($proof, $wrong || $t !== null && ($e['refused'] ?? null) === $t['key']), 'start' => $start, 'end' => $end];
}

/** Does a self-test of its own run on the disk (test), null: no — one that knows no self-tests runs none, and smartctl says that too. mute: no answer of smartctl's at all */
function hippoOpSays(array $d, array $paths): ?string
{
    [$dev, $type] = hippoSmartType(diskstateId($d), basename((string) $d['device']), $paths['config'] ?? '/boot/config');
    $says = json_decode(hippoAsk('about', $dev, [], $type)[1], true);
    return !is_array($says) || !isset($says['smartctl']) ? 'mute' : (hippoTestRead($says)['run'] !== null ? 'test' : null);
}

/** How often something was written to a disk since the server started (the kernel counts): any number but the one he left behind, and somebody else was there */
function hippoOpWrites(string $dev, array $paths): int
{
    $w = preg_split('/\s+/', trim((string) @file_get_contents(($paths['block'] ?? '/sys/class/block') . "/$dev/stat")));
    return isset($w[4]) && ctype_digit($w[4]) ? (int) $w[4] : -1;
}

// ===================================================================== the blocks

/** The sheet's block that writes, with that question right before its first byte */
function hippoOpGuarded(string $block, array $paths): string
{
    $first = 'dd if=$GOOD-start of=$DISK ';
    if (substr_count($block, "\n$first") !== 1) {
        throw new LogicException('the block writes somewhere else');
    }
    return str_replace("\n$first", "\n" . implode(" &&\n", hippoOpGuard($paths)) . " &&\n$first", $block);
}

/** One of the sheet's blocks, as it stands there (the one that writes with hippoOpGuard() besides), in a shell that knows nothing of its own. Done only when its last word is OK. $GLOBALS['hippoOpShell']: the tests' disks */
function hippoOpBlock(string $block): bool
{
    $out = isset($GLOBALS['hippoOpShell']) ? (string) $GLOBALS['hippoOpShell']($block)
        : run(['env', '-i', 'PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL=C', 'HOME=/', 'bash', '--noprofile', '--norc', '-c', $block], HIPPO_OP_WAIT, HIPPO_MIB)[1];
    $lines = explode("\n", rtrim($out));
    return end($lines) === 'OK';
}

/** The way back from the way back: what stood there before, from the two files he had saved — one block like the sheet's, and it compares at its end */
function hippoOpBack(array $e, array $saves, array $paths): string
{
    $file = fn (string $k): string => '/boot/' . $saves[$k]['file'];
    $steps = ["DISK=/dev/disk/by-id/{$e['byid']}", "START={$file('start')}", ...(isset($saves['end']) ? ["END={$file('end')}"] : []), 'SIZE=$(blockdev --getsize64 $DISK)', "[ \"\$SIZE\" = {$e['size']} ]",
              "[ \"\$(md5sum < \$START)\" = \"{$saves['start']['md5']}  -\" ]", ...(isset($saves['end']) ? ["[ \"\$(md5sum < \$END)\" = \"{$saves['end']['md5']}  -\" ]", 'AT=$(( $SIZE - $(stat -c %s $END) ))'] : []),
              ...hippoOpGuard($paths), 'dd if=$START of=$DISK bs=64K conv=fdatasync', ...(isset($saves['end']) ? ['dd if=$END of=$DISK bs=64K oflag=seek_bytes seek=$AT conv=fdatasync'] : []),
              'blockdev --flushbufs $DISK', 'cmp -n $(stat -c %s $START) $START $DISK', ...(isset($saves['end']) ? ['cmp -i 0:$AT $END $DISK'] : [])];
    return hippoSheetRun($steps, 'DISK START END SIZE AT');
}

/** The files the sheet's `save` block lays onto the flash, for this disk */
function hippoOpSaved(string $base, array $paths): array
{
    return glob(($paths['boot'] ?? '/boot') . "/$base-[0-9]*-start.img") ?: [];
}

/**
 * A file's bytes from the flash itself, not from the memory in between; null: they aren't there for good, or can't be read. `sync -f` hands everything over to the flash, its folder's entry too, and a stick keeps that in a memory of
 * its own: on FAT only an fsync has it write that down (the kernel counts it: field 16 of /sys/block/…/stat). Without it a power cut took the entry in the log that was there already. $GLOBALS['hippoOpFlash']: the tests' flash
 */
function hippoOpFromFlash(string $file): ?string
{
    $run = $GLOBALS['hippoOpFlash'] ?? fn (array $c): array => run($c, 60, 4 * HIPPO_MIB);
    if ($run(['sync', '-f', $file])[0] !== 0 || $run(['sync', $file, dirname($file)])[0] !== 0) {
        return null;
    }
    [$exit, $out] = $run(['dd', "if=$file", 'bs=1M', 'iflag=direct', 'status=none']);
    if ($exit !== 0) {
        [$exit, $out] = $run(['dd', "if=$file", 'bs=1M', 'status=none']);            // not every file system of a boot drive can be read past it
    }
    return $exit === 0 ? $out : null;
}

/**
 * The kernel told to read the table anew: does it have exactly the partitions of $parts afterwards. Asked a few times: right after a write udev itself has the disk open for a moment, and the kernel says no for as long
 * (seen in the lab). False: something holds the old ones, and only a restart helps
 */
function hippoOpTold(string $dev, array $parts, array $paths): bool
{
    for ($exit = 1, $try = 0; $exit !== 0 && $try < 6; $try++) {
        $try > 0 && usleep($GLOBALS['hippoOpPause'] ?? 1000000);
        [$exit] = isset($GLOBALS['hippoOpTell']) ? [$GLOBALS['hippoOpTell']($dev)] : run(['blockdev', '--rereadpt', "/dev/$dev"], 60);
    }
    for ($i = 0; $exit === 0 && $i < 20; $i++) {
        $now = hippoKernel($dev, (string) ($paths['block'] ?? '/sys/class/block'))['parts'] ?? null;
        if ($now !== null && count($now) === count($parts) && hippoKernelHas($now, ['parts' => $parts])) {
            return true;
        }
        usleep(intdiv($GLOBALS['hippoOpPause'] ?? 1000000, 4));
    }
    return false;
}

// ===================================================================== the job

/**
 * `agent.php ramjob hippocrash-op look | write <place> <serial> <seen> | undo <operation>`. One at a time, and none while an examination of his reads (its lock is held for as long: none begins either, should the array be started meanwhile).
 * However it ends is said in look.json (`said`): the page shows it
 */
function hippoOpJob(array $args, ?array $paths = null): int
{
    $paths ??= hippoPaths();
    is_dir(hippoOpDir()) || @mkdir(hippoOpDir(), 0700, true);
    $lock = @fopen(hippoOpDir() . '/lock', 'ce');
    $exam = @fopen(hippoExamLock(), 'ce');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 1;
    }
    $before = [];
    if (function_exists('pcntl_signal')) {  // whoever ends it gently ends nothing half done: it is short, and it writes only once
        foreach ([SIGTERM, SIGINT, SIGHUP] as $s) {
            $before[$s] = pcntl_signal_get_handler($s);
            pcntl_signal($s, SIG_IGN);
        }
    }
    $do = (string) ($args[0] ?? '');
    $said = ['do' => $do, 'name' => $do === 'write' ? (string) ($args[1] ?? '') : '', 'id' => $do === 'write' ? (string) ($args[2] ?? '') : ''];
    try {
        $said = match (true) {
            $exam === false || !flock($exam, LOCK_EX | LOCK_NB) => ['no' => 'busy'],
            $do === 'look' => hippoOpLook($paths),
            $do === 'write' && count($args) === 4 => hippoOpWrite((string) $args[1], (string) $args[2], (string) $args[3], $paths),
            $do === 'undo' && count($args) === 2 => hippoOpUndo((string) $args[1], $paths),
            default => ['no' => 'unknown'],
        } + $said;
    } catch (Throwable $e) {
        logLine('Dr. Hippocrash: the operation ended with an error - ' . $e->getMessage());
        $said = ['no' => 'failed'] + $said;
        $on = $do === 'undo' ? array_column(hippoOps(), 'name', 'op')[(string) ($args[1] ?? '')] ?? '' : $said['name'];
        try {
            $on === '' || hippoOpLook($paths, $on, true);      // whether anything was written, the disk alone knows
        } catch (Throwable $e) {
            logLine('Dr. Hippocrash: and the disk could not be looked at afterwards - ' . $e->getMessage());
        }
    }
    $var = readCfg((string) $paths['var_ini']);
    hippoOpKeep('look', ['said' => ['at' => time()] + $said, 'start' => hippoWhyStart($var)] + hippoOpLooked($var));
    hippoOpKeep('step', null);
    foreach ($before as $s => $handler) {
        pcntl_signal($s, $handler);
    }
    return ($said['no'] ?? null) === null ? 0 : 1;
}

/** What Unraid and the record say of the disk at a place at this very moment: [entry|null, hippoOpDisks()|null, var.ini, kernel|null] */
function hippoOpNow(string $name, array $paths): array
{
    $d = hippoOpDisks($paths)[$name] ?? null;
    return [$d === null ? null : hippoOpRecord()[diskstateId($d)] ?? null, $d, readCfg((string) $paths['var_ini']), $d === null ? null : hippoKernel(basename((string) $d['device']), (string) ($paths['block'] ?? '/sys/class/block'))];
}

/** The disk file as the flash has it: with the array stopped there is no other. `ill`: something else is wrong with this disk, `hurt`: its table was gone, since when, `keys`: what is known of its key area (hippoFlashIll()) */
function hippoOpRecord(): array
{
    $f = readJson(hippoFlashFile());
    $ill = is_array($f['ill'] ?? null) ? $f['ill'] : [];
    $hurt = array_filter(array_map(fn ($x): ?int => is_int($x['t'] ?? null) ? $x['t'] : null, is_array($f['hurt'] ?? null) ? $f['hurt'] : []));
    $disks = hippoFileShape($f['disks'] ?? null);
    return array_combine(array_keys($disks), array_map(fn (array $e, int|string $id): array => (in_array((string) $id, $ill, true) ? ['ill' => true] : []) + (isset($hurt[$id]) ? ['hurt' => $hurt[$id]] : []) + (is_string($f['keys'][$id] ?? null) ? ['keys' => $f['keys'][$id]] : []) + $e, $disks, array_keys($disks)));
}

/** Everything that speaks against it, asked in the order of what it costs; the disk itself last: one he wouldn't operate on, too, where nothing speaks against reading it (HIPPO_OP_READ). [why not|null, hippoOpRead()|null] */
function hippoOpAsk(string $name, array $paths): array
{
    [$e, $d, $var, $k] = hippoOpNow($name, $paths);
    $not = hippoOpNo($e, $name, $d, $var, $paths);
    $no = $not !== null && !in_array($not, HIPPO_OP_READ, true) || $k === null ? $not ?? 'unsure' : hippoOpQuiet($k, $paths);
    if ($no !== null) {
        return [$no, null];
    }
    $no = hippoOpSays($d, $paths);
    $read = $no === null ? hippoOpRead($e, $k, ($d['status'] ?? '') === 'DISK_WRONG') : null;
    return [$not ?? $no ?? ($read === null ? 'unread' : null), $read];
}

/** hippoOpHeld(), asked up to three times: Unraid itself opens a disk for the blink of an eye (its temperature, its SMART values) */
function hippoOpQuiet(array $k, array $paths): ?string
{
    for ($i = 0; ($by = hippoOpHeld($k, $paths)) === 'open' && $i < 2; $i++) {
        usleep(700000);
    }
    return $by === null ? null : "held_$by";
}

/** What he saw at the last look, and how his last job ended: nothing to go by any more once the server or the array was started */
function hippoOpLooked(array $var): array
{
    $look = hippoOpKept('look');
    return ($look['start'] ?? null) === hippoWhyStart($var) ? $look : [];
}

/** «Look»: every disk he has a table of, read — the user's click, so a sleeping one wakes. One after the other, each told at once. $one: this disk alone, $own: right after his own job on it (hippoOpIs()) */
function hippoOpLook(array $paths, ?string $one = null, bool $own = false): array
{
    $var = readCfg((string) $paths['var_ini']);
    $kept = hippoOpLooked($var);
    $disks = hippoOpDisks($paths);
    $was = (array) ($kept['disks'] ?? []);
    $record = hippoOpRecord();
    $stands = fn (array $x, int|string $id): string => hippoOpStands($x, is_array($record[$id]['table'] ?? null), $record[$id]['refused'] ?? null, !empty($x['wrong']));
    // what he found on a disk that isn't at a place any more stays found: until it is back, and he has looked at it
    $seen = $one !== null ? $was : array_filter($was, fn (array $x, int|string $id): bool => in_array($stands($x, $id), ['gone', 'changed'], true) && !in_array((string) $id, array_map('diskstateId', $disks), true), ARRAY_FILTER_USE_BOTH);
    $shut = null;
    foreach ($disks as $name => $d) {
        if ($one !== null && (string) $name !== $one || $d['place'] === 'parity' || diskstateId($d) === '') {
            continue;
        }
        hippoOpKeep('step', ['do' => 'look', 'step' => 'look', 'name' => (string) $name, 'at' => time()]);
        try {
            [$no, $r] = hippoOpAsk((string) $name, $paths);
        } catch (Throwable $e) {
            logLine("Dr. Hippocrash: $name could not be looked at - " . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());         // … and the others are looked at all the same
            [$no, $r] = ['unread', null];
        }
        $seen[diskstateId($d)] = ['name' => (string) $name, 'at' => time(), 'wrong' => ($d['status'] ?? '') === 'DISK_WRONG', 'own' => $own, 'no' => $no ?? ($r['state'] === 'ok' ? null : $r['no'])] + ($r === null ? ['state' => null] : ['state' => $r['state'], 'seen' => $r['seen'], 'now' => $r['now'], 'parts' => $r['parts'], 'leads' => $r['leads'],
            'less' => in_array($r['state'], ['ok', 'end'], true) || $r['leads'] === 'same' ? hippoProofLess($record[diskstateId($d)], $r['proof'], max((int) $d['mates'], (int) ($record[diskstateId($d)]['mates'] ?? 1)) < 2) : null, 'old' => $r['state'] === 'ok' && !hippoOpKnows((string) $name, $paths)]);
        if ($no === 'array') {
            $shut = 'array';                // somebody started it meanwhile: no further disk is asked
            break;
        }
    }
    hippoOpHurt($seen, $stands);
    hippoOpKeep('look', ['v' => 1, 'at' => $one === null ? time() : $kept['at'] ?? null, 'boot' => hippoBoot(), 'start' => hippoWhyStart($var), 'disks' => $seen ?: new stdClass()] + $kept);
    return ['no' => $shut];
}

/**
 * What he has just found goes onto the flash as well (`hurt`, hippoFlashIll()): whoever has to plug a disk in again turns the server off, and nothing of what he saw would be left. One that is well again is none any more. A flash that
 * takes nothing: then it is known for as long as the server runs
 */
function hippoOpHurt(array $seen, callable $stands): void
{
    $f = readJson(hippoFlashFile());
    $was = is_array($f['hurt'] ?? null) ? $f['hurt'] : [];
    $hurt = $was;
    foreach ($seen as $id => $x) {
        $state = $stands($x, $id);
        if (in_array($state, ['gone', 'changed'], true) && (!is_int($was[$id]['t'] ?? null) || hippoOpLast((string) $id, $was[$id]['t']) !== null)) {
            $hurt[$id] = ['t' => time(), 'run' => hippoRun()];
        } elseif (in_array($state, ['ok', 'lag', 'alike'], true)) {
            unset($hurt[$id]);
        }
    }
    ksort($hurt, SORT_STRING);
    if ($hurt !== $was && is_array($f['disks'] ?? null)) {
        hippoFlashKeep(['hurt' => $hurt ?: new stdClass()]);
    }
}

/** Does the kernel have exactly the partitions of the good table that stands on the disk. Not after a job that ended between writing and telling it, nor after another program wrote one: then a restart is what is missing */
function hippoOpKnows(string $name, array $paths): bool
{
    [$e, , , $k] = hippoOpNow($name, $paths);
    return $k !== null && is_array($e['table'] ?? null) && count($k['parts']) === count($e['table']['parts']) && hippoKernelHas($k['parts'], $e['table']);
}

/**
 * The operation. $seen: what both ends of the disk looked like when the page showed it. Everything is asked anew here, and what can change meanwhile once more right before the block that writes; what follows that block only looks.
 * Said: {no: why it wasn't done | null, op: the entry in the log}
 */
function hippoOpWrite(string $name, string $id, string $seen, array $paths): array
{
    $step = fn (string $s) => hippoOpKeep('step', ['do' => 'write', 'step' => $s, 'name' => $name, 'at' => time()]);
    $step('check');
    [$e, $d] = hippoOpNow($name, $paths);
    if ($d === null || diskstateId($d) !== $id) {
        return ['no' => 'changed'];
    }
    [$no, $was] = hippoOpAsk($name, $paths);
    $no ??= match (true) {
        !hash_equals($was['seen'], $seen) => 'changed',
        $was['state'] === 'ok' => 'ok',
        default => $was['no'],
    };
    if ($no !== null) {
        hippoOpLook($paths, $name);
        return ['no' => $no];
    }
    $raw = hippoTableRaw($e['table'], $e['size']);
    $base = (string) hippoSheetName($e);
    $blocks = array_column(hippoSheet($e), 1, 0);
    $tidy = fn () => array_map(fn (string $x) => @unlink(($paths['tmp'] ?? '/tmp') . "/$base-$x"), ['start', 'end', 'now', 'piece', 'first']);
    try {
        $step('save');
        $boot = (string) ($paths['boot'] ?? '/boot');
        $need = strlen($raw[0]) + strlen($raw[1]);
        if ((float) @disk_free_space($boot) < $need + HIPPO_OP_ROOM) {
            return ['no' => 'room'];
        }
        $before = hippoOpSaved($base, $paths);
        if (!hippoOpBlock($blocks['table'])) {
            return ['no' => 'table'];
        }
        $saved = hippoOpBlock($blocks['save']) ? array_values(array_diff(hippoOpSaved($base, $paths), $before)) : [];
        $saves = count($saved) === 1 ? hippoOpSaves($saved[0], $raw, $was) : null;
        if ($saves === null) {
            return ['no' => 'save'];            // nothing is written onto a disk before what stands there lies whole on the flash
        }
        $op = ['op' => gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)), 'at' => time(), 'name' => $name, 'id' => $id, 'size' => $e['size'], 'place' => $d['place'], 'label' => $e['table']['label'], 'key' => $e['table']['key'], 'stood' => $was['state'],
            'phase' => 'writing', 'boot' => hippoBoot(), 'start' => hippoWhyStart(readCfg((string) $paths['var_ini'])), 'saves' => $saves, 'back' => hippoOpFirst($id, $saves, $raw, $was, $paths) ?? $saves, 'wrote' => ['start' => md5($raw[0]), 'end' => $raw[1] === '' ? null : md5($raw[1])],
            // what replaced or wiped the table went past the parity. Beside an MBR the partition may reach to the disk's end, and tools that wipe a table empty the last 33 sectors too: seen in the lab, two errors
            'parity' => $d['place'] === 'data' && ($was['state'] === 'other' || $e['table']['label'] === 'mbr') && hippoOpParity($paths), 'tail' => hippoOpTail($e, $was['end'])];
        try {
            hippoOpNote($op);
        } catch (Throwable $e) {
            logLine('Dr. Hippocrash: nothing was written, for the log on the flash does not take it - ' . $e->getMessage());
            hippoOpNoted(['phase' => 'stop', 'no' => 'log', 'end' => time()] + $op);         // should it have taken it all the same
            return ['no' => 'log'];
        }

        $step('write');
        [$e2, $d2, $var, $k] = hippoOpNow($name, $paths);
        $no = hippoOpNo($e2, $name, $d2, $var, $paths) ?? hippoOpQuiet($k, $paths) ?? ($d2 === null || diskstateId($d2) !== $id || $e2 !== $e ? 'changed' : hippoOpSays($d2, $paths));
        $ends = $no === null ? hippoOpEnds($k) : null;
        $no ??= $ends === null ? 'unread' : (!hash_equals($seen, hash('sha256', implode('', $ends))) ? 'changed' : (hippoOpStopped(readCfg((string) $paths['var_ini']), $paths) ? null : 'array'));
        if ($no !== null) {
            hippoOpNoted(['phase' => 'stop', 'no' => $no, 'end' => time()] + $op);
            return ['no' => $no];
        }
        $done = hippoOpBlock(hippoOpGuarded($blocks['write'], $paths));

        $step('look');
        $ends = hippoOpEnds($k);
        $good = $ends !== null && str_starts_with($ends[0], $raw[0]) && str_ends_with($ends[1], $raw[1]);
        $end = ['end' => time(), 'after' => $ends === null ? null : hash('sha256', implode('', $ends)), 'writes' => hippoOpWrites($k['dev'], $paths)];
        if (!$good) {
            // what stands on the disk says what happened, not the block. As it was: the block stopped before it wrote anything, one of its own questions had another answer — or it said OK, then the table went somewhere else
            $no = $ends === null || !hash_equals($seen, hash('sha256', implode('', $ends))) ? 'half' : ($done ? 'astray' : 'block');
            [$op, $log] = hippoOpNoted(['phase' => $no === 'block' ? 'stop' : $no, 'no' => $no] + $end + $op);
        } else {
            $looks = hippoOpBlock($blocks['look']);
            $told = $looks && hippoOpTold($k['dev'], $e['table']['parts'], $paths);
            [$op, $log] = hippoOpNoted(['phase' => $looks ? ($told ? 'ok' : 'reboot') : 'half', 'no' => $looks ? null : 'half'] + $end + $op);
            logLine("Dr. Hippocrash: partition table written back onto $name, {$op['phase']}; what stood there before lies in /boot");
        }
        hippoOpLook($paths, $name, true);
        return ['no' => $op['no'], 'op' => $op['op'], 'log' => $log];
    } finally {
        $tidy();
    }
}

/** Both ends of a disk as they are now, past every cache: [the first MiB, the last]; null: it didn't answer */
function hippoOpEnds(array $k): ?array
{
    [$a, $start] = hippoAsk('start', $k['dev']);
    [$b, $end] = hippoAsk('spot', $k['dev'], ['n' => HIPPO_MIB, 'at' => $k['size'] - HIPPO_MIB]);
    return $a === 0 && $b === 0 && strlen($start) === HIPPO_MIB && strlen($end) === HIPPO_MIB ? [$start, $end] : null;
}

/** Is there a parity disk that works: one that is built anew anyway needs no check */
function hippoOpParity(array $paths): bool
{
    return hippoOpParities($paths) > 0;
}

/** How many parity disks work */
function hippoOpParities(array $paths): int
{
    return count(array_filter(readCfg((string) $paths['disks_ini'], true), fn (array $d): bool => ($d['type'] ?? '') === 'Parity' && ($d['device'] ?? '') !== '' && ($d['status'] ?? '') === 'DISK_OK'));
}

/**
 * Did somebody else write where the very end of a file system may lie? Beside an MBR a partition may reach to the disk's end, and there a GPT lays its second copy, in the last 33 sectors: it stands there still, or a tool has emptied
 * them since. That is the one thing the good table doesn't bring back. $end: the disk's last MiB
 */
function hippoOpTail(array $e, string $end): bool
{
    [, $from, $size] = array_column($e['table']['parts'], null, 0)[(int) ($e['part'] ?? 1)] ?? [0, 0, 0];
    $last = substr($end, -33 * $e['sector']);
    return $e['table']['label'] === 'mbr' && $from + $size > $e['size'] - strlen($last) && (substr($last, -$e['sector'], 8) === 'EFI PART' || trim($last, "\0") === '');
}

/** What the `save` block laid onto the flash, read again from there: {start, end?: {file, md5}} — null unless it is byte for byte what stood on the disk where the table goes. $raw: the table's two ends, $was: hippoOpRead() */
function hippoOpSaves(string $start, array $raw, array $was): ?array
{
    $out = [];
    foreach (['start' => substr($was['start'], 0, strlen($raw[0])), 'end' => $raw[1] === '' ? '' : substr($was['end'], -strlen($raw[1]))] as $k => $bytes) {
        $file = substr($start, 0, -strlen('start.img')) . "$k.img";
        if ($bytes === '') {
            continue;
        }
        if (hippoOpFromFlash($file) !== $bytes) {
            return null;
        }
        $out[$k] = ['file' => basename($file), 'md5' => md5($bytes)];
    }
    return $out;
}

/**
 * The last operation on this disk was broken off in the middle: then what it had saved is what stood there before he ever began, and the way back leads there. Only when the disk still looks like that: each of its two ends ($now: what
 * was saved of them just now, $was: hippoOpRead()) is sector by sector either what stood there then or already the good one ($raw) — the writing may have ended in the middle of one. Null: nothing of the kind
 */
function hippoOpFirst(string $id, array $now, array $raw, array $was, array $paths): ?array
{
    $last = array_values(array_filter(hippoOps(), fn (array $o): bool => $o['id'] === $id && $o['phase'] !== 'stop'))[0] ?? null;
    $back = $last !== null && in_array($last['phase'], ['writing', 'half', 'undoing', 'undo_half'], true) && is_array($last['back'] ?? null) ? $last['back'] : null;
    if ($back === null || array_keys($back) !== array_keys($now)) {
        return null;
    }
    foreach (array_keys($now) as $i => $k) {
        $n = strlen($raw[$i]);
        $file = (string) ($back[$k]['file'] ?? '');
        $then = preg_match('/^[\w.-]+\.img$/D', $file) ? hippoOpFromFlash(($paths['boot'] ?? '/boot') . "/$file") : null;
        if ($then === null || strlen($then) !== $n || md5($then) !== ($back[$k]['md5'] ?? null)) {
            return null;
        }
        foreach (str_split($k === 'end' ? substr($was['end'], -$n) : substr($was['start'], 0, $n), 512) as $s => $bytes) {
            if (!in_array($bytes, [substr($then, $s * 512, 512), substr($raw[$i], $s * 512, 512)], true)) {
                return null;
            }
        }
    }
    return $back;
}

/**
 * Why an operation can't be taken back any more, by what can be known without reading the disk; null: it can. nothing: nothing of his stands there · later: another one came after it · boot: the server was started since ·
 * started: the array was · written: somebody wrote to the disk
 */
function hippoOpFast(array $op, array $ops, array $var, ?array $k, array $paths): ?string
{
    // newer: whatever stands before it in the log (its order, not the clock: that one can be set back)
    $newer = array_filter(array_slice($ops, 0, (int) array_search($op['op'], array_column($ops, 'op'), true)), fn (array $o): bool => $o['id'] === $op['id'] && $o['phase'] !== 'stop');
    return match (true) {
        !in_array($op['phase'], HIPPO_OP_DONE, true) || !is_array($op['back'] ?? null) || !is_string($op['after'] ?? null) => 'nothing',
        $newer !== [] => 'later',
        $op['boot'] !== hippoBoot() => 'boot',
        $op['start'] !== hippoWhyStart($var) => 'started',
        $k === null || hippoOpWrites($k['dev'], $paths) !== ($op['writes'] ?? null) || ($op['writes'] ?? -1) < 0 => 'written',
        default => null,
    };
}

/** The way back: what stood on the disk before, as long as nothing happened to it since. Said: {no, op} */
function hippoOpUndo(string $which, array $paths): array
{
    $ops = hippoOps();
    $op = array_values(array_filter($ops, fn (array $o): bool => $o['op'] === $which))[0] ?? null;
    if ($op === null) {
        return ['no' => 'unknown'];
    }
    $say = ['name' => $op['name'], 'id' => $op['id'], 'op' => $op['op']];
    hippoOpKeep('step', ['do' => 'undo', 'step' => 'check', 'name' => $op['name'], 'at' => time()]);
    $check = function () use ($op, $ops, $paths): array {
        [$e, $d, $var, $k] = hippoOpNow($op['name'], $paths);
        $no = hippoOpFast($op, $ops, $var, $k, $paths);
        $no = $no !== null ? "undo_$no" : ($d === null || diskstateId($d) !== $op['id'] || ($e['table']['key'] ?? null) !== $op['key'] ? 'changed' : hippoOpNo($e, $op['name'], $d, $var, $paths) ?? hippoOpQuiet($k, $paths));
        $ends = $no === null ? hippoOpEnds($k) : null;
        $no ??= $ends === null ? 'unread' : (hash_equals($op['after'], hash('sha256', implode('', $ends))) ? null : 'undo_written');
        return [$no ?? (hippoOpStopped(readCfg((string) $paths['var_ini']), $paths) ? null : 'array'), $e, $k, $ends];
    };
    [$no, $e, $k, $ends] = $check();
    $back = [];
    foreach ($no === null ? $op['back'] : [] as $n => $f) {
        $back[$n] = preg_match('/^[\w.-]+\.img$/D', (string) ($f['file'] ?? '')) ? hippoOpFromFlash(($paths['boot'] ?? '/boot') . '/' . $f['file']) : null;
        $no = $back[$n] !== null && md5($back[$n]) === ($f['md5'] ?? null) ? $no : 'undo_gone';
    }
    $no ??= isset($back['start']) && isset($back['end']) === ($op['wrote']['end'] !== null) ? null : 'undo_gone';
    if ($no !== null) {
        return ['no' => $no] + $say;
    }
    hippoOpKeep('step', ['do' => 'undo', 'step' => 'write', 'name' => $op['name'], 'at' => time()]);
    try {
        // … and what the disk looks like once it is taken back: then that is known even if he is ended before he can say so (hippoOpIs())
        $to = $back['start'] . substr($ends[0], strlen($back['start'])) . substr($ends[1], 0, HIPPO_MIB - strlen($back['end'] ?? '')) . ($back['end'] ?? '');
        hippoOpNote(['phase' => 'undoing', 'since' => time(), 'to' => hash('sha256', $to)] + $op);
    } catch (Throwable $e) {
        logLine('Dr. Hippocrash: nothing was taken back, for the log on the flash does not take it - ' . $e->getMessage());
        hippoOpNoted($op);
        return ['no' => 'log'] + $say;
    }
    [$no, $e, $k] = $check();           // after the log, which may take its time: between this and the writing nothing else waits
    if ($no !== null) {
        hippoOpNoted($op);
        return ['no' => $no] + $say;
    }
    $done = hippoOpBlock(hippoOpBack($e, $op['back'], $paths));
    $ends = hippoOpEnds($k);
    $good = $ends !== null && str_starts_with($ends[0], $back['start']) && str_ends_with($ends[1], $back['end'] ?? '');
    if (!$good && !$done && $ends !== null && hash_equals($op['after'], hash('sha256', implode('', $ends)))) {
        hippoOpNoted($op);                  // the block stopped before it wrote anything: all is as it was
        return ['no' => 'block'] + $say;
    }
    $told = $good && hippoOpTold($k['dev'], hippoTable($ends[0], $ends[1], $k['size'], $k['sector'])['parts'] ?? [], $paths);
    [, $log] = hippoOpNoted(['phase' => $good ? 'undone' : 'undo_half', 'undone' => time(), 'told' => $told] + $op);
    logLine("Dr. Hippocrash: the operation on {$op['name']} " . ($good ? 'was taken back' : 'could not be taken back whole'));
    hippoOpLook($paths, $op['name'], true);
    return ['no' => $good ? null : 'undo_half', 'told' => $told, 'log' => $log] + $say;
}

// ===================================================================== while the array is stopped: the night shift

/** Every second from the night shift. True: it stays on for him — he works here: nobody else leaves his disk file on the flash (his let-go takes it away) */
function hippoOpNight(?float $now = null, ?callable $start = null): bool
{
    $now ??= hrtime(true) / 1e9;
    $ask = hippoOpKept('ask');
    $here = is_file(hippoFlashFile());
    if (!$here) {
        hippoOpKeep('ask', null);
        is_file(hippoOpDir() . '/state.json') && hippoOpKeep('state', null);
        return false;
    }
    $args = $ask ? hippoOpWish($ask, time()) : null;
    if ($args !== null && !hippoOpRuns()) {
        hippoOpKeep('step', ['do' => $args[0], 'step' => 'begin', 'name' => $args[0] === 'write' ? $args[1] : '', 'at' => time()]);
    }
    $ask && hippoOpKeep('ask', null);           // after the step: in no moment is neither of them there, and the page never says «start it» in between (officeHippoStopped())
    if ($args !== null && !hippoOpRuns()) {
        ($start ?? 'hippoOpStart')($args);
        $GLOBALS['hippoOpNext'] = -INF;
    }
    if ($now >= ($GLOBALS['hippoOpNext'] ?? -INF) || $ask) {
        hippoOpMoves(hippoPaths());
        $state = hippoOpState(hippoPaths());
        $GLOBALS['hippoOpNext'] = $now + ($state['job'] !== null ? 1 : HIPPO_OP_EVERY);
        hippoOpKeep('state', $state);
    }
    return true;
}

/** Since when the array is neither stopped nor started: with every other word of Unraid's it begins anew, stopped ends it */
function hippoOpMoves(array $paths): void
{
    $var = readCfg((string) $paths['var_ini']);
    $word = (string) ($var['fsState'] ?? '');
    $was = hippoOpKept('moves');
    if (hippoOpStopped($var, $paths)) {
        $was && hippoOpKeep('moves', null);
    } elseif (($was['word'] ?? null) !== $word) {
        hippoOpKeep('moves', ['word' => $word, 'at' => time()]);
    }
}

/** What the web side left, as the job's words — only in exactly its shape, and fresh */
function hippoOpWish(array $ask, int $now): ?array
{
    $text = fn (string $k, string $like): bool => is_string($ask[$k] ?? null) && preg_match($like, $ask[$k]) === 1;
    if (!is_int($ask['at'] ?? null) || abs($now - $ask['at']) > HIPPO_OP_ASK) {
        return null;
    }
    return match (true) {
        ($ask['do'] ?? null) === 'look' => ['look'],
        ($ask['do'] ?? null) === 'write' && $text('disk', '/^[\w.~-]{1,64}$/D') && $text('id', '/^[^\x00-\x1f]{1,120}$/D') && $text('seen', '/^[0-9a-f]{64}$/D') => ['write', $ask['disk'], $ask['id'], $ask['seen']],
        ($ask['do'] ?? null) === 'undo' && $text('op', '/^[0-9a-f-]{1,40}$/D') => ['undo', $ask['op']],
        default => null,
    };
}

/** The job begun as a process of its own, with nothing of the night shift's open: it lives on when that one ends because the array starts */
function hippoOpStart(array $args): void
{
    $p = @proc_open(['setsid', '-f', '/bin/sh', '-c', 'exec "$@"' . closeInheritedFds(), 'sh', PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'ramjob', HIPPO_OP_JOB, ...$args],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    if (is_resource($p)) {
        proc_close($p);
    }
}

/**
 * What the page shows while the array is stopped: {time, array: Unraid's word, stopped: for sure, long: it starts or stops for unusually long, and no operation is open that says more, auto: Unraid starts the array by itself after a restart, disks: each with a place but parity: {name, place, mates, id, size, label, fs,
 * luks, text, sector: from the record, t: when its table was last seen well, of the flash's record when it was first examined, hope: hippoHope(), state: hippoOpStands() — or mark: the table is good, and something else is missing (hippoProofLess(), keys) —, hurt: something was wrong with it before he looked, todo: hippoWay(), cant: why he wouldn't, copy: only a GPT's second copy is missing, and he can complete it, sheet: has the sheet blocks for it, look: hippoOpLook()'s|null, start, end: bytes that would be written},
 * away: ill ones that have no place now or aren't there: {name, id}, begin: hippoMayStart(), at: the last look, job: step.json|null, said: how the last job ended, ops: hippoOpPublic(), saves: hippoOpLeft()}
 */
function hippoOpState(array $paths): array
{
    $var = readCfg((string) $paths['var_ini']);
    $record = hippoOpRecord();
    $look = hippoOpLooked($var);
    $runs = hippoOpRuns();
    $step = hippoOpKept('step');
    $disks = [];
    foreach (hippoOpDisks($paths) as $name => $d) {
        $id = diskstateId($d);
        if ($d['place'] === 'parity' || $id === '') {
            continue;
        }
        $e = $record[$id] ?? null;
        $seen = is_array($look['disks'][$id] ?? null) && ($look['disks'][$id]['name'] ?? null) === (string) $name ? $look['disks'][$id] : null;
        $raw = is_array($e['table'] ?? null) ? hippoTableRaw($e['table'], (int) ($e['size'] ?? 0)) : null;
        $no = hippoOpNo($e, (string) $name, $d, $var, $paths);
        $cant = $no ?? $seen['no'] ?? null;
        $stands = hippoOpStands($seen, is_array($e['table'] ?? null), $e['refused'] ?? null, ($d['status'] ?? '') === 'DISK_WRONG');
        // he couldn't look at it this time, and its table was gone while the array ran: that it still is, is what counts
        $stands = $stands === 'unknown' && !empty($e['hurt']) && hippoOpLast($id, $e['hurt']) === null ? 'gone' : $stands;
        $of = $e === null ? null : hippoSheetOf($e, (string) $name, $d);
        $sheet = $of !== null && $of['table'] !== [] && $of['beside'] !== 'unread';
        // the good table alone doesn't make a disk well: what it leads to has to be there, and the key area no look can judge was whole at the last examination
        $keys = in_array($e['keys'] ?? 'kept', ['gone', 'lost', 'other'], true);
        $less = in_array($stands, ['ok', 'lag', 'alike'], true) ? $seen['less'] ?? ($keys ? 'keys' : null) : null;
        [$stands, $cant] = $less === null ? [$stands, $cant] : ['mark', $less];
        $head = in_array($e['keys'] ?? null, ['gone', 'kept'], true);
        $todo = $no === 'array' ? null : ($less === null ? hippoWay($stands, $cant, $sheet, $head) : hippoWay('gone', $less, $head || $less === 'bare' && $of['marks'] !== [] && $of['beside'] !== 'unread', $head));
        $disks[] = ['name' => (string) $name, 'place' => $d['place'], 'mates' => max((int) $d['mates'], (int) ($e['mates'] ?? 1)), 'state' => $stands, 'todo' => $todo, 'cant' => $cant, 'hurt' => !empty($e['hurt']) && hippoOpLast($id, $e['hurt']) === null || $keys,
                    'hope' => hippoHope($stands, $todo, $cant, $e['keys'] ?? null, max((int) $d['mates'], (int) ($e['mates'] ?? 1))), 'copy' => $cant === null && ($seen['state'] ?? null) === 'end', 'sheet' => $sheet, 'id' => $id, 'size' => $e['size'] ?? (num((string) ($d['size'] ?? '0')) * 1024 ?: null), 'label' => $e['table']['label'] ?? null, 'fs' => (string) ($e['fs'] ?? ''), 'luks' => !empty($e['luks']), 'text' => (string) ($e['table']['text'] ?? ''),
                    'sector' => $e['sector'] ?? null, 't' => $e['table']['last'] ?? $e['table']['t'] ?? null, 'look' => $seen, 'start' => $raw === null ? null : strlen($raw[0]), 'end' => $raw === null ? null : strlen($raw[1])];
    }
    $fresh = $runs || $step && time() - (int) ($step['at'] ?? 0) < 10;           // just begun: it has no lock yet
    $stopped = hippoOpStopped($var, $paths);
    $away = hippoOpAway($record, (array) ($look['disks'] ?? []), array_column($disks, 'id'));
    $places = hippoOpPlaces($paths, $record);
    $first = hippoRestartStops($disks, $places);
    $now = fn (array $begin): array => array_map(fn (array $d): array => ['state' => $d['state'], 'seen' => (int) ($look['at'] ?? 0), 'steps' => [$begin], 'first' => array_values(array_diff($first, [$d['name']]))[0] ?? null], array_column($disks, null, 'id'));
    $bad = array_values(array_filter(hippoOpPublic($paths, $var, $runs, $now(['do' => 'look'])), fn (array $o): bool => $o['last'] && hippoOpBad($o) && !$o['over']))[0] ?? null;
    // a step that is left over: that job was ended in the middle, or never began. Only a look tells
    $begin = hippoMayStart($disks, $away, $places, hippoOpNoArray($var, $paths) && ($var['mdState'] ?? '') === 'STARTED' ? 'STOPPED' : (string) ($var['mdState'] ?? ''), is_int($look['at'] ?? null), $bad, $fresh || !$stopped && $bad === null ? 'wait' : ($step ? 'look' : null), (string) ($step['name'] ?? ''));
    $ago = time() - max([0, ...array_map(fn (array $o): int => $o['phase'] === 'stop' ? 0 : (int) max($o['end'] ?? 0, $o['undone'] ?? 0), hippoOps())]);
    $begin = in_array($begin['do'], ['main', 'absent', 'unknown'], true) && $ago >= 0 && $ago < ($GLOBALS['hippoOpSettle'] ?? HIPPO_OP_SETTLE) ? ['do' => 'settle'] : $begin;
    $moves = hippoOpKept('moves');
    return ['v' => 1, 'time' => time(), 'array' => (string) ($var['fsState'] ?? ''), 'stopped' => $stopped, 'long' => !$stopped && !$fresh && $bad === null && is_int($moves['at'] ?? null) && time() - $moves['at'] >= HIPPO_OP_LONG, 'auto' => ($var['startArray'] ?? '') !== 'no', 'disks' => $disks, 'away' => $away, 'begin' => $begin, 'at' => $look['at'] ?? null,
            'job' => $fresh ? $step ?: ['do' => '', 'step' => 'begin', 'name' => '', 'at' => time()] : null, 'said' => is_array($look['said'] ?? null) ? $look['said'] : null,
            'ops' => hippoOpPublic($paths, $var, $runs, $now($begin)), 'saves' => hippoOpLeft($paths)];
}

/** How a disk stands by the last look, in hippoFileStands()' words; besides: unseen — nobody looked since the array was stopped · unknown: nobody could. Only a GPT's second copy missing: the disk is well, the server finds all by the first */
function hippoOpStands(?array $look, bool $known, ?string $refused, bool $wrong): string
{
    return match (true) {
        !$known => 'none',
        $look === null => 'unseen',
        !isset($look['state']) => 'unknown',
        in_array($look['state'], ['ok', 'end'], true) => !empty($look['old']) ? 'lag' : 'ok',
        $look['state'] !== 'other' => 'gone',
        default => ['same' => $wrong || $refused !== null ? 'gone' : 'alike', 'else' => 'changed'][$look['leads'] ?? ''] ?? 'gone',
    };
}

/** The disks that were ill when they were last seen — while the array ran (`hurt`, hippoFlashIll()), or at a look since —, and that stand at no place now: taken out of it, or unplugged. $record: hippoOpRecord(), $seen: look.json's disks, $here: the serials at a place */
function hippoOpAway(array $record, array $seen, array $here): array
{
    $ill = array_filter($record, fn (array $e, int|string $id): bool => is_array($e['table'] ?? null) && !in_array((string) $id, $here, true)
        && (!empty($e['hurt']) && hippoOpLast((string) $id, $e['hurt']) === null || in_array(hippoOpStands($seen[$id] ?? null, true, $e['refused'] ?? null, !empty($seen[$id]['wrong'])), ['gone', 'changed'], true)), ARRAY_FILTER_USE_BOTH);
    return array_values(array_map(fn (array $e, int|string $id): array => ['name' => (string) $e['name'], 'place' => (string) ($e['place'] ?? ''), 'id' => (string) $id], $ill, array_keys($ill)));
}

/**
 * The log as a page shows it, newest first: each as hippoOpIs() has it, with `undo`: null — it can be taken back — or why not; broken: it was broken off in the middle (the power, a crash), and nobody looked since. What was still to
 * be done is asked anew, for it may be done: reboot, told — does the kernel still work with the partitions from before · parity — no check went through since. `steps`: what comes next ($now: serial => {state, seen, steps, first: the disk that speaks against restarting the server}); [] as soon as it isn't
 * the last one on its disk, or the disk is ill (again): then the disk's own board speaks, and an operation from before says nothing any more. over: one that went wrong, and a look since has said how the disk is
 */
function hippoOpPublic(array $paths, array $var, bool $runs, array $now = []): array
{
    $ops = hippoOps();
    $at = [];
    foreach (hippoOpDisks($paths) as $name => $d) {
        $at[diskstateId($d)] = [(string) $name, basename((string) $d['device'])];
    }
    $knows = fn (array $o): ?bool => isset($at[$o['id']]) ? hippoOpKnows($at[$o['id']][0], $paths) : null;             // null: the disk isn't there
    $ill = array_intersect(array_column($now, 'state'), ['gone', 'changed', 'mark']) !== [];
    $v = paritywhyVar($var);
    $check = $v['started'] && $v['running'] && $v['correct'] && paritywhyKind($v['action']) === 'check';         // … the very one he asks for
    return array_map(function (array $o) use ($ops, $at, $knows, $paths, $var, $runs, $now, $ill, $check): array {
        $phase = hippoOpIs($o);
        $last = array_values(array_filter($ops, fn (array $x): bool => $x['id'] === $o['id'] && $x['phase'] !== 'stop'))[0]['op'] ?? null;
        $d = $now[$o['id']] ?? null;
        $broken = in_array($phase, ['writing', 'undoing'], true) && !$runs;
        // ended in the middle, and looked at since: the good table stands there all the same
        $holds = (in_array($phase, ['ok', 'reboot'], true) || $phase === 'writing' && $broken && ($d['seen'] ?? 0) > $o['at']) && $last === $o['op'] && $d !== null && in_array($d['state'], ['ok', 'lag', 'mark'], true);
        $parity = !empty($o['parity']) && !hippoOpChecked($var, $o['at']);
        // the array was started since and is stopped again, or the disk was examined since: no news any more; and its parity check can wait while another disk is ill
        $past = (hippoOpStopped($var, $paths) ? $o['start'] !== hippoWhyStart($var) : ($d['seen'] ?? 0) > $o['at']) && (!$parity || $ill);
        $steps = !$holds || in_array('wait', array_column($d['steps'], 'do'), true) ? [] : [...array_filter($d['steps'], fn (array $s): bool => in_array($s['do'], ['restart', 'later'], true) || !$past && (!in_array($s['do'], ['files', 'examine'], true) || ($d['seen'] ?? 0) < $o['at'])), ...($parity && !$past ? [['do' => 'parity'] + ($check ? ['runs' => true] : [])] : [])];
        return ['phase' => $phase === 'reboot' && $knows($o) !== false ? 'ok' : $phase, 'told' => ($o['told'] ?? null) !== false || $knows($o) !== true, 'parity' => $parity, 'first' => $d['first'] ?? null, 'last' => $last === $o['op'], 'holds' => $holds, 'over' => ($d['seen'] ?? 0) > hippoOpBegan($o) && ($broken || !hippoOpStopped($var, $paths) || in_array($d['state'], ['ok', 'lag', 'mark'], true)), 'steps' => $steps, 'tail' => $steps !== [] && !empty($o['tail'])]
            + array_intersect_key($o, array_flip(['op', 'at', 'end', 'name', 'id', 'size', 'label', 'stood', 'no', 'undone'])) + [
            'files' => array_column([...array_values($o['saves']), ...($o['back'] ?? null) === $o['saves'] ? [] : array_values((array) ($o['back'] ?? []))], 'file'), 'broken' => $broken,
            'undo' => hippoOpStopped($var, $paths) ? hippoOpFast($o, $ops, $var, isset($at[$o['id']]) ? hippoKernel($at[$o['id']][1], (string) ($paths['block'] ?? '/sys/class/block')) : null, $paths) : 'started'];
    }, array_slice($ops, 0, 5));
}

/** It went wrong, or was broken off: what there is to do about that stands on its own card. $o: one of hippoOpPublic()'s */
function hippoOpBad(array $o): bool
{
    return $o['broken'] || in_array($o['phase'], ['half', 'astray', 'undo_half'], true);
}

/** Did a parity check begin after $since and go through. What it found he tells in the consultation (hippoCheck()) */
function hippoOpChecked(array $var, int $since): bool
{
    $v = paritywhyVar($var);
    return !$v['running'] && $v['exit'] === 0 && $v['synced'] > $since && $v['synced2'] >= $v['synced'];
}

/**
 * What an operation has come to. One the log lost in the middle — he was ended between the writing and the log, or the flash took nothing more —: the disk says it, if anybody looked at it since.
 * A write: the good table stood there. No look from before it says so, for a disk that has it is never written to. A way back: what stood there before the write stands there again. As long as nothing of it was written the good table still does,
 * and that alone doesn't say it is over: the look he takes himself right after that job (`own`) leaves it broken off, the user's next one settles it. Never the clock: both may lie in one second, or in two
 */
function hippoOpIs(array $op): string
{
    $look = hippoOpKept('look');
    $d = ($look['boot'] ?? null) === hippoBoot() ? $look['disks'][$op['id']] ?? [] : [];
    $at = ($d['at'] ?? 0) - hippoOpBegan($op);
    $good = ($d['state'] ?? null) === 'ok' ? (empty($d['old']) ? 'ok' : 'reboot') : $op['phase'];
    return match ($op['phase']) {
        'writing' => $at >= 0 ? $good : 'writing',
        'undoing' => match (true) {
            $at < 0 => 'undoing',
            is_string($op['to'] ?? null) && ($d['seen'] ?? null) === $op['to'] => 'undone',
            default => $at > 0 && empty($d['own']) ? $good : 'undoing',
        },
        default => $op['phase'],
    };
}

/** When the last thing he did in this operation began: writing it, or taking it back. A look from before that says nothing of it */
function hippoOpBegan(array $op): int
{
    return (int) ($op['undone'] ?? $op['since'] ?? $op['at']);
}

/** Did his last operation on this disk go wrong, or was it broken off, and nobody has examined the disk since ($since: when it last was)? What the record says of it is from before then: the examination comes first */
function hippoOpOpen(string $id, int $since): bool
{
    $last = array_values(array_filter(hippoOps(), fn (array $o): bool => $o['id'] === $id && $o['phase'] !== 'stop'))[0] ?? null;
    return $last !== null && hippoOpBegan($last) > $since && in_array(hippoOpIs($last), ['writing', 'undoing', 'half', 'astray', 'undo_half'], true);
}

/** His last operation on this disk, if the good table was written back after $since (when it was last examined): then what the record says of it is over, though nobody has examined it yet. Null: none, or it didn't go well */
function hippoOpLast(string $id, int $since): ?array
{
    $last = array_values(array_filter(hippoOps(), fn (array $o): bool => $o['id'] === $id && $o['phase'] !== 'stop'))[0] ?? null;
    return $last !== null && $last['at'] > $since && in_array($phase = hippoOpIs($last), ['ok', 'reboot'], true) ? ['phase' => $phase] + $last : null;
}

/** Backups of the disks' beginnings in /boot that no operation in the log tells of: made by hand after the sheet, or the entry never reached the flash. By their names, newest last; a few are enough */
function hippoOpLeft(array $paths): array
{
    $known = array_merge([], ...array_map(fn (array $o): array => array_column([...array_values($o['saves']), ...array_values((array) ($o['back'] ?? []))], 'file'), hippoOps()));
    $all = array_map('basename', glob(($paths['boot'] ?? '/boot') . '/*-[0-9]*-[0-9]*-start.img') ?: []);
    return array_slice(array_values(array_diff(array_filter($all, fn (string $f): bool => preg_match('/^[\w.-]{1,49}-\d{8}-\d{6}-start\.img$/D', $f) === 1), $known)), -5);
}

// ===================================================================== while the array runs: the agent

/**
 * For his page: the last operations, the backups none of them tells of, the ill disks without a place, and whether Unraid starts the array by itself after a restart. $now: hippoFileNow(). What comes after an operation: a few files opened — of
 * a disk that is mounted; one that isn't has a board of its own —, then an examination. Where the server still works with other partitions it is started anew first, and nothing else — or not yet, and the disk is named that comes before (hippoRestartRuns())
 */
function hippoOpPage(array $paths, array $now): array
{
    $var = readCfg((string) $paths['var_ini']);
    $of = [];
    $first = hippoRestartRuns($now);
    foreach ($now as $name => $x) {
        $of[diskstateId($x['d'])] = ['state' => $x['state'], 'seen' => (int) ($x['e']['seen'] ?? 0), 'first' => array_values(array_diff($first, [(string) $name]))[0] ?? null, 'steps' => $x['state'] === 'lag' ? [$first === [] ? ['do' => 'restart'] : ['do' => 'later', 'name' => $first[0], 'else' => hippoRestartWay($now, $first)]] : [...($x['run'] ? [['do' => 'files']] : []), ['do' => 'examine']]];
    }
    return ['auto' => ($var['startArray'] ?? '') !== 'no', 'ops' => is_file(hippoOpLog()) ? hippoOpPublic($paths, $var, hippoOpRuns(), $of) : [], 'saves' => hippoOpLeft($paths), 'away' => hippoOpAway(hippoOpRecord(), [], array_map('strval', array_keys($of)))];
}

/** The log of the operations into the data folder, once it is there and whenever it changed. Nothing is there to copy: nothing is asked but one file's time. A data folder that is full or read-only: later, and without a word, for his look says it */
function hippoOpTick(): void
{
    clearstatcache(true, hippoOpLog());
    $at = @filemtime(hippoOpLog());
    if ($at === false || $at === ($GLOBALS['hippoOpCopied'] ?? null)) {
        return;
    }
    $json = @file_get_contents(hippoOpLog());
    if (is_string($json) && is_array(json_decode($json, true)) && @file_get_contents(hippoOpLogCopy()) !== $json) {
        try {
            writeAtomic(hippoOpLogCopy(), $json, 0600);
        } catch (RuntimeException) {
            return;
        }
    }
    $GLOBALS['hippoOpCopied'] = $at;
}
