<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's look at one disk after the other: its SMART values in words anybody understands, its self-test, and how big a replacement has to be. The values are Unraid's own reading (RAM) —
 * or his, when an examination or the user had them read since (HIPPO_SMART_OWN, RAM). He judges by hippocrash-cases.php alone: what grows, never how high it stands.
 *
 * A self-test is the disk's own work: he only tells it to begin (a click, never by himself), asks how far it is without waking it, and reads what it wrote into its log. Kept in the data folder
 * (LETGO_DATA), hippocrash-tests.json: {v, disks: serial => {asked, can, heat: an NVMe's own limits, [warning, critical] in °C, short, long: minutes, last: {kind, how, what: read — a place it couldn't read, at | ago: hours of running since, lba}|null, bad: as last,
 * the newest that found errors, until a thorough one passes after it, run: {kind, start, percent, expect, top: its log before}|null, open: what became of the last one isn't known yet, refused: it didn't
 * take the last one, unseen: it took it, and wrote nothing about it into its log}}
 */

const HIPPO_TEST_JOB   = 'hippocrash-test';
const HIPPO_TESTS      = 'hippocrash-tests.json';
const HIPPO_SMART_OWN  = 'hippocrash-smart';
const HIPPO_SMART_MAX  = 16384;            // bytes of one disk's reading kept in RAM (RUNDIR_FILES)
/** smartctl's words for a stick or an enclosure that passes nothing on — never those for a disk that didn't answer */
const HIPPO_SMART_NONE = '/Unknown USB bridge|specify device type with the -d option|(?:does not support|lacks) SMART|SMART support is:\s+Unavailable/';
const HIPPO_TEST_FIRST = 60;               // s: right after its start a disk may not say yet that a test runs
const HIPPO_TEST_LEFT  = 7 * 86400;        // s: a test nobody could follow any more is forgotten
/** An SSD's own word for how much of it is left, as the normalised value (100 … 0): the names smartctl's database gives them */
const HIPPO_LEFT_NAMES = ['SSD_Life_Left', 'Percent_Lifetime_Remain', 'Remaining_Lifetime_Perc', 'Media_Wearout_Indicator', 'Wear_Leveling_Count'];
/** … and what was written to it, by the unit in the name */
const HIPPO_WRITTEN    = ['Total_LBAs_Written' => 512, 'Host_Writes_32MiB' => 32 << 20, 'Lifetime_Writes_GiB' => 1 << 30, 'Total_Writes_GiB' => 1 << 30, 'Host_Writes_GiB' => 1 << 30];

// ===================================================================== the values

/** His own reading of a disk, by its serial (RAM) */
function hippoSmartOwn(string $id): string
{
    return RUN_DIR . '/' . HIPPO_SMART_OWN . '/' . preg_replace('/[^\w.-]/', '_', $id);
}

/**
 * The newer reading of a disk there is: Unraid's, or his own. $name: null — a disk without a place: Unraid gives its names (dev1 …) anew as disks come and go, and its reading bears only the name. It may
 * be another disk's, so only his own counts, by the serial
 */
function hippoSmartFile(array $paths, ?string $name, string $id): string
{
    $own = $id === '' ? '' : hippoSmartOwn($id);
    if ($name === null) {
        return $own;
    }
    $unraid = $paths['smart'] . "/$name";
    $at = (int) @filemtime($unraid);
    return $own !== '' && is_file($own) && (int) @filemtime($own) > $at ? $own : $unraid;
}

/**
 * How smartctl reaches a disk, as the user set it in Unraid (⟦Settings⟧, or the disk's own page): [device, ['-d', …]]. Only words smartctl knows are passed on, nothing of a hand-made file
 *
 * @return array{0: string, 1: list<string>}
 */
function hippoSmartType(string $id, string $device, string $dir = '/boot/config'): array
{
    $s = array_filter((array) (readCfg("$dir/smart-one.cfg", true)[$id] ?? []), 'is_string') + readCfg("$dir/smart-all.cfg");
    $type = trim((string) ($s['smType'] ?? ''));
    if ($type !== '') {
        $ports = array_filter([$s['smPort1'] ?? '', $s['smPort2'] ?? '', $s['smPort3'] ?? ''], fn (string $p): bool => $p !== '');
        $type .= $ports ? ',' . implode(($s['smGlue'] ?? '') ?: ',', $ports) : '';
    }
    $own = basename(trim((string) ($s['smDevice'] ?? '')));
    $dev = preg_match('/^[a-z][a-z0-9]{1,31}$/D', $own) ? $own : $device;
    return [preg_replace('/^(nvme\d+)n1$/D', '$1', $dev), preg_match('#^-d\s+([a-z0-9_]+(?:[,+/][a-z0-9_/+,]+)?)$#D', $type, $m) ? ['-d', $m[1]] : []];
}

/**
 * One disk's values read anew (RAM), and unless $only them what it says of self-tests. A disk without SMART says so in its answer: nothing is wrong with that. Without $wake by Unraid's own question that
 * never wakes one (its page asks in the same words): false — it sleeps by itself, though Unraid's file calls it awake, and nothing was read
 */
function hippoSmartTake(string $name, array $d, array $paths, bool $only = false, bool $wake = true): bool
{
    $id = diskstateId($d);
    [$dev, $type] = hippoSmartType($id, basename((string) $d['device']), $paths['config'] ?? '/boot/config');
    $calm = !$wake && ($d['rotational'] ?? '1') !== '0';               // an SSD in standby needs no waking
    [, $out] = hippoAsk($calm ? 'calm' : 'values', $dev, [], $type);
    if ($calm && preg_match('/^Device is in [\w ]{3,40} mode\b/m', $out)) {
        return false;
    }
    $free = ($d['place'] ?? '') === 'free';
    // of a disk without a place «it has none» is kept too: no reading of Unraid's says it
    if (str_contains($out, '=== START OF') || $free && preg_match(HIPPO_SMART_NONE, $out)) {
        $file = hippoSmartOwn($id);
        is_dir(dirname($file)) || @mkdir(dirname($file), 0700, true);
        writeAtomic($file, substr($out, 0, HIPPO_SMART_MAX), 0600, 0, 0);
    }
    if (!$only) {
        [, $out] = hippoAsk('about', $dev, [], $type);
        $x = hippoTestRead((array) json_decode($out, true));
        hippoTestsChange(fn (array $t): array => [$id => hippoTestSeen($t[$id] ?? [], $x, hippoHours($paths, $free ? null : $name, $id), time())] + $t);
    }
    return true;
}

/** For how many hours a disk has been running, null: it doesn't say, or nothing anybody could believe */
function hippoHours(array $paths, ?string $name, string $id): ?int
{
    $h = waSmart(hippoSmartFile($paths, $name, $id), [])['hours'] ?? null;
    return is_int($h) && $h >= 0 && $h < 350000 ? $h : null;
}

/** Every value as Unraid shows it: [[number, name, raw, value, worst, limit], …] — of NVMe and SAS the lines as they are */
function hippoSmartRows(?array $s, string $text): array
{
    if (!empty($s['attributes'])) {
        return array_map(fn (array $a): array => [$a['id'], $a['name'], $a['raw'], $a['value'], $a['worst'], $a['thresh']], $s['attributes']);
    }
    $at = strpos($text, '=== START OF');
    $out = [];
    foreach ($at === false ? [] : explode("\n", substr($text, $at)) as $line) {
        if (count($out) < 40 && preg_match('/^([A-Z][\w .,\/()-]{2,60}?)(?::\s+|\s{2,})(\S.{0,80})$/D', rtrim($line), $m)) {
            $out[] = ['', $m[1], $m[2]];
        }
    }
    return $out;
}

/** What is left of an SSD in percent by its own word, null: it says nothing */
function hippoLeft(?array $s, bool $spins): ?int
{
    if (is_int($s['nvme']['used'] ?? null)) {
        return max(0, 100 - $s['nvme']['used']);
    }
    // 230 bears one of these names in smartctl's list, and stands at 1 on many a new SSD of WD and SanDisk
    $by = array_column(array_filter($s['attributes'] ?? [], fn (array $a): bool => $a['id'] !== 230), 'value', 'name');
    foreach ($spins ? [] : HIPPO_LEFT_NAMES as $n) {
        if (isset($by[$n]) && $by[$n] >= 0 && $by[$n] <= 100) {
            return $by[$n];
        }
    }
    return null;
}

/** How many bytes were written to it, by its own count */
function hippoWritten(?array $s): ?int
{
    if (preg_match('/^([\d,.\']+)/', (string) ($s['nvme']['written'] ?? ''), $m)) {
        return (int) preg_replace('/\D/', '', $m[1]) * 512000;
    }
    foreach ($s['attributes'] ?? [] as $a) {
        if (isset(HIPPO_WRITTEN[$a['name']]) && preg_match('/^(\d{1,14})\b/', $a['raw'], $m) && (int) $m[1] > 0) {
            return (int) $m[1] * HIPPO_WRITTEN[$a['name']];
        }
    }
    return null;
}

/**
 * All disks for his overview (desk.js: state.smart), each: name, place, pool, id, model, serial, kind: hdd|ssd|nvme|usb|stick, size · asleep · read, why: null|none — it reports none — |unread|unsure (hippoFreeDisks()) · level: bad|look|'' ·
 * failing, errors: of a disk without a place what no case says: its own warnings by name, and Unraid's errors since he counts ·
 * temp, hot, max (Unraid's own limits; of an NVMe those the user set, else the drive's own word, as Unraid does — null until an examination asked it) · hours, left (%), written (bytes) · from, counts: [{a, n, grew, steps}] · rows: hippoSmartRows() · need: hippoNeed(). $f: hippoFacts(), $patients: hippoPatients()
 */
function hippoSmartView(array $f, array $patients, array $paths): array
{
    $level = [];
    foreach ($patients as $p) {
        foreach ($p['cases'] as $c) {
            if (in_array($c['sit'], ['crc', 'wear', 'reads', 'selftest'], true)) {
                $n = (string) $c['p']['name'];
                $level[$n] = ($level[$n] ?? '') === 'bad' || $c['level'] === 'bad' ? 'bad' : 'look';
            }
        }
    }
    $limit = readCfg($paths['dynamix'] ?? '/boot/config/plugins/dynamix/dynamix.cfg', true)['display'] ?? [];
    $one = readCfg(($paths['config'] ?? '/boot/config') . '/smart-one.cfg', true);
    $need = hippoNeed($f['disks'], $f['kernel'] ?? [], hippoFile()['disks']);
    $tests = hippoTests();
    $out = [];
    foreach (hippoFileDisks($f['disks']) + ($f['free'] ?? []) as $name => $d) {
        $name = (string) $name;
        $id = diskstateId($d);
        $free = $d['place'] === 'free';
        $blind = $free && !$d['sure'];
        $signs = null;
        if ($free && !$blind) {
            // no patient, so no case speaks for it: the same signs, and a self-test that found errors
            $signs = hippoSigns($f, $name, $d);
            $bad = ($tests[$id]['last']['how'] ?? '') === 'failed' || !empty($tests[$id]['bad']);
            $level[$name] = $bad || $signs['grew'] || $signs['pending'] || $signs['failing'] || $signs['crc'] !== null || $signs['reads'] !== null ? 'look' : '';
        }
        $file = hippoSmartFile($paths, $free ? null : $name, $id);
        $text = $blind ? '' : (string) @file_get_contents($file, false, null, 0, HIPPO_SMART_MAX);
        $s = $blind ? null : waSmart($file, []);
        $spins = ($d['rotational'] ?? '1') !== '0';
        $rows = hippoSmartRows($s, $text);
        $counts = [];
        foreach ($f['smart'][$name]['v'] ?? [] as $k => $v) {
            $steps = hippoSteps($f['counts']["smart:$id:$k"] ?? [], $f['now']);
            $counts[] = ['a' => (string) $k, 'n' => $v, 'grew' => $steps ? max(0, $steps[count($steps) - 1][1] - $steps[0][1]) : 0, 'steps' => $steps];
        }
        $cut = strrpos($id, '_');
        $kind = match (true) { ($d['transport'] ?? '') === 'usb' => ($d['removable'] ?? '0') === '1' ? 'stick' : 'usb', ($d['transport'] ?? '') === 'nvme' || str_starts_with((string) $d['device'], 'nvme') => 'nvme', $spins => 'hdd', default => 'ssd' };
        $warn = fn (string $own, string $all, int $else): ?int => (int) ($one[$id][$own] ?? 0) ?: ($kind === 'nvme' ? $tests[$id]['heat'][$all === 'hot' ? 0 : 1] ?? null : ((int) ($limit[$spins ? $all : "{$all}ssd"] ?? 0) ?: $else));
        $out[] = ['name' => $name, 'place' => $d['place'], 'pool' => $d['pool'], 'id' => $id, 'model' => str_replace('_', ' ', $cut ? substr($id, 0, $cut) : $id), 'serial' => $cut ? substr($id, $cut + 1) : '',
                  'kind' => $kind, 'size' => $f['kernel'][$name]['size'] ?? $d['bytes'] ?? (num((string) ($d['size'] ?? '0')) * 1024 ?: null), 'asleep' => diskAsleep($d), 'read' => $rows ? $s['read'] : null,
                  'why' => match (true) { $blind => 'unsure', $rows !== [] => null, $text === '' => 'unread', default => 'none' }, 'level' => $level[$name] ?? '', 'temp' => ctype_digit((string) ($d['temp'] ?? '')) ? (int) $d['temp'] : null,
                  'hot' => $warn('hotTemp', 'hot', $spins ? 45 : 60), 'max' => $warn('maxTemp', 'max', $spins ? 55 : 70),
                  'hours' => ($blind ? null : hippoHours($paths, $free ? null : $name, $id)) ?? (preg_match('/power on time, hours:minutes\s+(\d{1,6}):/i', $text, $m) ? (int) $m[1] : null), 'left' => hippoLeft($s, $spins), 'written' => hippoWritten($s),
                  'from' => $counts ? min(array_map(fn (array $c): int => $c['steps'][0][0] ?? $f['now'], $counts)) : null, 'counts' => $counts, 'rows' => $rows, 'need' => $need[$name] ?? null]
                + ($signs === null ? [] : ['failing' => array_slice($signs['failing'], 0, 5), 'errors' => $signs['reads']['n'] ?? 0]);
    }
    return $out;
}

/**
 * How big a disk that takes a place has to be, in bytes: {min, max: null — no limit}, for every place that has or had one. Unraid: a data disk at least like the one before it and at most like the
 * smallest parity, a parity disk at least like the largest data disk; in a pool at least like the one that goes. $kernel: name => hippoKernel(), $file: the disk file's entries
 */
function hippoNeed(array $disks, array $kernel, array $file = []): array
{
    $place = $size = [];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $is = ['Parity' => 'parity', 'Data' => 'data', 'Cache' => 'pool'][$d['type'] ?? ''] ?? null;
        if ($is !== null && diskstateAssigned($d)) {
            $place[$name] = $is;
            $size[$name] = (int) ($kernel[$name]['size'] ?? 0) ?: hippoSizeWas($name, $is, $d, $file);
        }
    }
    $sizes = fn (string $of): array => array_intersect_key($size, array_filter($place, fn (string $p): bool => $p === $of));
    // one of them not known: nobody can say then
    $all = fn (string $of): array => in_array(0, $sizes($of), true) ? [] : $sizes($of);
    $out = [];
    foreach ($place as $name => $is) {
        $own = $size[$name];
        $out[$name] = match (true) {
            $is === 'parity' => $all('data') ? ['min' => max($all('data')), 'max' => null] : null,
            $own <= 0 => null,
            $is === 'data' => ['min' => $own, 'max' => $all('parity') ? min($all('parity')) : null],
            default => ['min' => $own, 'max' => null],
        };
    }
    return $out;
}

/** The same for the places whose disk is gone — just when somebody needs it: [{name, place, pool, need}, …] */
function hippoNeedGone(array $f): array
{
    $here = hippoFileDisks($f['disks']);
    $out = [];
    foreach (hippoNeed($f['disks'], $f['kernel'] ?? [], hippoFile()['disks']) as $name => $need) {
        $d = array_values(array_filter($f['disks'], fn (array $d, string|int $s): bool => (string) ($d['name'] ?? $s) === (string) $name, ARRAY_FILTER_USE_BOTH))[0];
        if (!isset($here[$name]) && $need !== null) {
            $out[] = ['name' => (string) $name, 'place' => ['Parity' => 'parity', 'Data' => 'data'][$d['type']] ?? 'pool', 'pool' => $d['type'] === 'Cache' ? hippoPoolOf((string) $name, $f['disks']) : null, 'need' => $need];
        }
    }
    return $out;
}

/**
 * How big a disk was that the server has no more: from the disk file, by its serial — or, where Unraid has forgotten that too, by its place, and only when it is the disk Unraid means: its partition's size
 * (sizeSb) fits. 0: not known
 */
function hippoSizeWas(string $name, string $place, array $d, array $file): int
{
    if (($id = diskstateId($d)) !== '') {
        return (int) ($file[$id]['size'] ?? 0);
    }
    $part = num((string) ($d['sizeSb'] ?? '0')) * 1024;
    $fits = array_filter($file, fn (array $e): bool => ($e['name'] ?? '') === $name && ($e['place'] ?? '') === $place && $part > 0 && abs((int) ($e['size'] ?? 0) - $part) < 4 * HIPPO_MIB);
    return count($fits) === 1 ? (int) reset($fits)['size'] : 0;
}

// ===================================================================== self-tests

function hippoTestsFile(): string
{
    return $GLOBALS['hippoTestsFile'] ?? DATA_DIR . '/' . HIPPO_TESTS;
}

/** In RAM, there while a self-test he began runs: the tick asks nothing more — and gone with the server's start, as is the test */
function hippoTesting(): string
{
    return RUN_DIR . '/hippocrash-testing';
}

/** @return array<string, array<string, mixed>> what is known of each disk's self-tests, by serial */
function hippoTests(): array
{
    $t = readJson(hippoTestsFile())['disks'] ?? null;
    $runs = is_file(hippoTesting());
    return array_map(fn (array $e): array => $runs || empty($e['run']) ? $e : ['run' => null, 'last' => null, 'open' => true] + $e, array_filter(is_array($t) ? $t : [], 'is_array'));
}

/** … changed under its lock */
function hippoTestsChange(callable $change): void
{
    $lock = hippoLocked(RUN_DIR . '/hippocrash-tests.lock');
    try {
        $was = hippoTests();
        $new = array_filter($change($was), fn (array $x): bool => (int) ($x['asked'] ?? 0) > time() - DISKLOOK_FORGET || !empty($x['run']));
        if ($new !== $was) {
            writeAtomic(hippoTestsFile(), jsonEncode(['v' => 1, 'disks' => $new ?: new stdClass()] + (readJson(hippoTestsFile()) ?? [])));
        }
        array_filter(array_column($new, 'run')) ? @touch(hippoTesting()) : @unlink(hippoTesting());
    } finally {
        fclose($lock);
    }
}

/**
 * What a disk says of self-tests (`smartctl -j -c -l selftest`): heat: an NVMe's own limits, in the same answer · can: true|false|null — it said nothing one could read · short, long: minutes, null — it doesn't say · run: {kind, percent}|null ·
 * last: {kind, how: ok|failed|aborted, what: read — it couldn't read a place, hours: its age when it ran, lba}|null · bad: the newest that found errors, false — a thorough one passed after it, null — its log
 * says neither · top: that log, to tell whether anything came to it. ATA, NVMe and SAS, each with its own numbers
 */
function hippoTestRead(array $j): array
{
    $heat = array_map(fn (string $k): int => (int) ($j['nvme_composite_temperature_threshold'][$k] ?? 0), ['warning', 'critical']);
    $out = ['can' => null, 'heat' => $heat[0] > 0 && $heat[1] >= $heat[0] && $heat[1] < 200 ? $heat : null, 'short' => null, 'long' => null, 'run' => null];
    $kind = fn (int $type): ?string => [1 => 'short', 2 => 'long'][$type & 0x7f] ?? null;
    $int = fn (mixed $v): ?int => is_int($v) ? $v : null;
    $log = [];                                  // newest first; one that runs is none yet
    if (is_array($j['ata_smart_data'] ?? null)) {
        $a = $j['ata_smart_data'];
        $can = $a['capabilities']['self_tests_supported'] ?? null;
        $out['can'] = is_bool($can) ? $can : null;
        $out['short'] = hippoMinutes($a['self_test']['polling_minutes']['short'] ?? null);
        $out['long'] = hippoMinutes($a['self_test']['polling_minutes']['extended'] ?? null);
        $all = $j['ata_smart_self_test_log'] ?? [];
        $rows = array_values(array_filter((array) (($all['extended'] ?? $all['standard'] ?? [])['table'] ?? []), 'is_array'));
        $now = (int) ($a['self_test']['status']['value'] ?? 0);
        if ($now >> 4 === 15) {
            $out['run'] = ['kind' => isset($rows[0]) && (int) ($rows[0]['status']['value'] ?? 0) >> 4 === 15 ? $kind((int) ($rows[0]['type']['value'] ?? 0)) : null, 'percent' => 100 - 10 * ($now & 15)];
        }
        foreach ($rows as $r) {
            $s = (int) ($r['status']['value'] ?? -16) >> 4;
            if ($s >= 0 && $s <= 8) {
                $log[] = ['kind' => $kind((int) ($r['type']['value'] ?? 0)), 'how' => $s === 0 ? 'ok' : ($s <= 2 ? 'aborted' : 'failed')] + ($s === 7 ? ['what' => 'read'] : []) + ['hours' => $int($r['lifetime_hours'] ?? null), 'lba' => $int($r['lba'] ?? null)];
            }
        }
    } elseif (isset($j['nvme_self_test_log']) || isset($j['nvme_optional_admin_commands'])) {
        $all = (array) ($j['nvme_self_test_log'] ?? []);
        $out['can'] = isset($j['nvme_self_test_log']) || !empty($j['nvme_optional_admin_commands']['self_test']);
        $op = (int) ($all['current_self_test_operation']['value'] ?? 0);
        $out['run'] = $op > 0 ? ['kind' => $kind($op), 'percent' => (int) ($all['current_self_test_completion_percent'] ?? 0)] : null;
        foreach (array_filter((array) ($all['table'] ?? []), 'is_array') as $r) {
            $s = (int) ($r['self_test_result']['value'] ?? 15);
            if ($s <= 9) {
                $log[] = ['kind' => $kind((int) ($r['self_test_code']['value'] ?? 0)), 'how' => $s === 0 ? 'ok' : (in_array($s, [5, 6, 7], true) ? 'failed' : 'aborted'), 'hours' => $int($r['power_on_hours'] ?? null), 'lba' => $int($r['lba'] ?? null)];
            }
        }
    } elseif (isset($j['scsi_extended_self_test_seconds']) || isset($j['scsi_self_test_0'])) {
        $out['can'] = true;
        $out['long'] = hippoMinutes(is_int($j['scsi_extended_self_test_seconds'] ?? null) ? intdiv($j['scsi_extended_self_test_seconds'] + 59, 60) : null);
        for ($i = 0; $i < 20 && is_array($r = $j["scsi_self_test_$i"] ?? null); $i++) {
            $k = $kind((int) ($r['code']['value'] ?? 0));
            $s = (int) ($r['result']['value'] ?? 14);
            if ($s === 15) {
                $out['run'] ??= ['kind' => $k, 'percent' => null];
            } elseif ($s <= 7) {
                $log[] = ['kind' => $k, 'how' => $s === 0 ? 'ok' : ($s <= 2 ? 'aborted' : 'failed'), 'hours' => $int($r['power_on_time']['hours'] ?? null), 'lba' => null];
            }
        }
    }
    $log = array_values(array_filter($log, fn (array $r): bool => $r['kind'] !== null));           // neither a conveyance test nor its own offline collection
    $bad = null;
    foreach ($log as $r) {
        $bad ??= match (true) { $r['how'] === 'failed' => $r, $r['how'] === 'ok' && $r['kind'] === 'long' => false, default => null };
    }
    return $out + ['last' => $log[0] ?? null, 'bad' => $bad, 'top' => md5(jsonEncode($log))];
}

/** Minutes a disk names for a test; 255 and 0 are ATA's «no answer» */
function hippoMinutes(mixed $v): ?int
{
    return is_int($v) && $v > 0 && $v !== 255 && $v < 30000 ? $v : null;
}

/**
 * A disk's entry with what it just said ($x: hippoTestRead()): a test he followed ended now — when its log has something new, and of a test he started himself that very kind; else what became of it isn't
 * known (`unseen`). One from its log was so many hours of running ago ($hours: how long it has run in all). $first: right after a start it may not say yet that one runs
 */
function hippoTestSeen(array $e, array $x, ?int $hours, int $now, bool $first = true): array
{
    $e = ['asked' => $now, 'can' => $x['can'], 'heat' => $x['heat'] ?? $e['heat'] ?? null, 'short' => $x['short'] ?? $e['short'] ?? null, 'long' => $x['long'] ?? $e['long'] ?? null] + array_diff_key($e, ['open' => 1, 'refused' => 1, 'unseen' => 1]);
    $run = $e['run'] ?? null;
    if ($x['run'] === null && $first && is_int($run['start'] ?? null) && $now - $run['start'] < HIPPO_TEST_FIRST) {
        return $e;
    }
    $mine = $run !== null && $x['run'] === null && $x['last'] !== null && $x['top'] !== ($run['top'] ?? null) && (!is_int($run['start'] ?? null) || $x['last']['kind'] === $run['kind']);
    $said = fn (?array $test, ?array $was): ?array => match (true) { $test === null => null, $mine && $test === $x['last'] => ['at' => $now] + $test, default => hippoTestAgo($test, $hours, $was) };
    $e = ['last' => $said($x['last'], $e['last'] ?? null), 'bad' => is_array($x['bad']) ? $said($x['bad'], $e['bad'] ?? null) : ($x['bad'] === false ? null : $e['bad'] ?? null)] + $e;
    if ($x['run'] !== null) {
        $kind = $x['run']['kind'] ?? $run['kind'] ?? 'short';
        return ['run' => ['kind' => $kind, 'start' => $run['start'] ?? null, 'percent' => max((int) ($run['percent'] ?? 0), (int) ($x['run']['percent'] ?? 0)), 'expect' => $kind === 'long' ? $e['long'] : $e['short'], 'top' => $run['top'] ?? $x['top']]] + $e;
    }
    return ['run' => null] + $e + ($run !== null && !$mine ? ['unseen' => true] : []);
}

/**
 * A test from the log: with the day he saw it end, when he did ($was) — else how many hours of running ago (ATA counts a test's hour to 65535 only). Never a date made up from them: a disk's hours stand
 * still while the server is off
 */
function hippoTestAgo(array $test, ?int $hours, ?array $was): array
{
    if (isset($was['at']) && [$was['kind'], $was['how'], $was['hours'] ?? null] === [$test['kind'], $test['how'], $test['hours']]) {
        return $was;
    }
    $ago = $hours !== null && $test['hours'] !== null ? $hours - $test['hours'] : null;
    if ($ago !== null && $test['hours'] <= 65535 && $hours > 65535) {
        $ago %= 65536;
    }
    return ['at' => null, 'ago' => $ago !== null && $ago >= 0 ? $ago : null] + $test;
}

/**
 * The job `hippocrash-test start <place> short|long`, `stop <place>` or `look`: a process of its own, for a disk may take its time. look: how far those are that run, without waking one — a disk that
 * sleeps runs no test any more: what became of it is read the next time it is awake
 */
function hippoTestJob(array $args, ?array $paths = null, ?int $now = null): int
{
    $paths ??= hippoPaths();
    $now ??= time();
    $disks = hippoAskable($paths);
    $ask = function (string $what, string $name, array $d) use ($paths): array {
        [$dev, $type] = hippoSmartType(diskstateId($d), basename((string) $d['device']), $paths['config'] ?? '/boot/config');
        return hippoAsk($what, $dev, [], $type);
    };
    $seen = function (string $name, array $d, string $out, bool $first = true) use ($paths, $now): array {
        $id = diskstateId($d);
        $x = hippoTestRead((array) json_decode($out, true));
        hippoTestsChange(fn (array $t): array => [$id => hippoTestSeen($t[$id] ?? [], $x, hippoHours($paths, $d['place'] === 'free' ? null : $name, $id), $now, $first)] + $t);
        return $x;
    };
    $what = (string) ($args[0] ?? '');
    $name = (string) ($args[1] ?? '');
    $d = $disks[$name] ?? null;
    if ($d !== null && $d['place'] === 'free' && isset($args[3]) && diskstateId($d) !== $args[3]) {
        return 1;                           // Unraid gave the name to another disk since the click
    }
    if ($what === 'look') {
        $lost = ['run' => null, 'last' => null, 'asked' => $now, 'open' => true];
        // one that was pulled out: nobody follows its test any more, else he would ask for it every minute until the server starts anew — a list that couldn't be read says nothing
        $here = array_map('diskstateId', $disks);
        foreach ($disks ? hippoTests() : [] as $id => $e) {
            if (!empty($e['run']) && !in_array((string) $id, $here, true)) {
                hippoTestsChange(fn (array $t): array => [$id => $lost + ($t[$id] ?? [])] + $t);
            }
        }
        foreach ($disks as $n => $d) {
            $id = diskstateId($d);
            $run = hippoTests()[$id]['run'] ?? null;
            if ($run === null || is_int($run['start'] ?? null) && $now - $run['start'] < HIPPO_TEST_FIRST) {
                continue;
            }
            [$exit, $out] = $ask('progress', (string) $n, $d);
            $late = $now - (int) ($run['start'] ?? $now) > max(HIPPO_TEST_LEFT, 4 * 60 * (int) ($run['expect'] ?? 0));
            if (diskAsleep($d) || ($exit & 3) !== 0 || $late) {
                hippoTestsChange(fn (array $t): array => [$id => $lost + ($t[$id] ?? [])] + $t);
            } else {
                $seen((string) $n, $d, $out);
            }
        }
        return 0;
    }
    if ($d === null || !in_array($what, ['start', 'stop'], true)) {
        return 1;
    }
    $id = diskstateId($d);
    if ($what === 'stop') {
        $ask('test_stop', $name, $d);
        $seen($name, $d, $ask('about', $name, $d)[1], false);
        return 0;
    }
    $kind = ($args[2] ?? '') === 'long' ? 'long' : 'short';
    $x = $seen($name, $d, $ask('about', $name, $d)[1]);
    if ($x['can'] !== true || $x['run'] !== null) {
        return 0;                           // it can't, or one runs already: the page says so
    }
    [$exit] = $ask("test_$kind", $name, $d);
    if (($exit & 7) !== 0) {
        hippoTestsChange(fn (array $t): array => [$id => ['refused' => $now] + ($t[$id] ?? [])] + $t);
        return 0;
    }
    hippoTestsChange(function (array $t) use ($id, $kind, $now, $x): array {
        $e = $t[$id] ?? [];
        return [$id => ['run' => ['kind' => $kind, 'start' => $now, 'percent' => 0, 'expect' => $e[$kind] ?? null, 'top' => $x['top']]] + $e] + $t;
    });
    return 0;
}

/** A self-test told to begin or to end (the user's click). $start: the tests' */
function hippoTestAsk(string $what, string $name, string $kind = '', ?callable $start = null): void
{
    $paths = hippoPaths();
    $all = readCfg((string) $paths['disks_ini'], true);
    $d = hippoAskable($paths)[$name] ?? null;
    if ($d === null || !in_array($kind, ['', 'short', 'long'], true)) {
        throw new Problem('not_there');
    }
    if ($GLOBALS['hippoTest'] !== null) {
        throw new Problem('exam_runs');
    }
    $why = $what === 'start' ? hippoTestNot(readCfg((string) $paths['var_ini']), $all) : null;
    if ($why !== null) {
        $why = $why === 'stopped' ? 'array' : $why;
        throw new Problem("not_now_$why");
    }
    ($start ?? 'hippoTestStart')([...($what === 'start' ? ['start', $name, $kind ?: 'short'] : ['stop', $name]), ...($d['place'] === 'free' ? [...($what === 'start' ? [] : ['']), diskstateId($d)] : [])]);
}

function hippoTestStart(array $args): void
{
    $GLOBALS['hippoTest'] = hippoStart(HIPPO_TEST_JOB, $args, false, 5 * HIPPO_ASK_WAIT);
    if ($GLOBALS['hippoTest'] === null) {
        throw new Problem('exam_start');
    }
}

/** Why no self-test begins now, as the page says it: parity | building | stopped, null: one can */
function hippoTestNot(array $var, array $disks): ?string
{
    $why = hippoHolds($var, $disks, [], false);
    return $why === 'array' ? 'stopped' : $why;
}

/** Every pass: while one of his self-tests runs, how far it is — once a minute, a thorough one every five. Nothing runs: nothing is asked, not even his file */
function hippoTestTick(?callable $start = null): void
{
    if ($GLOBALS['hippoTest'] !== null || hrtime(true) < ($GLOBALS['hippoTestNext'] ?? 0) || !is_file(hippoTesting())) {
        return;
    }
    $runs = array_filter(hippoTests(), fn (array $e): bool => !empty($e['run']));
    $GLOBALS['hippoTestNext'] = hrtime(true) + ($runs && !in_array('short', array_column(array_column($runs, 'run'), 'kind'), true) ? 300 : 60) * 1000000000;
    if ($runs) {
        ($start ?? 'hippoTestStart')(['look']);
    }
}

/** A disk's self-test for the page: what is known of it, and whether one may begin now. bad: one before the last found errors, and none passed since. $sleepy: Unraid puts it to sleep after a while — a thorough test ends with that */
function hippoTestPage(?array $e, bool $sleepy, ?string $not): array
{
    $run = $e['run'] ?? null;
    $bad = $e['bad'] ?? null;
    return ['bad' => $bad === ($e['last'] ?? null) ? null : $bad, 'unseen' => !empty($e['unseen']), 'can' => $e['can'] ?? null, 'short' => $e['short'] ?? null, 'long' => $e['long'] ?? null, 'sleepy' => $sleepy, 'no' => $not, 'asked' => !empty($e['asked']) && empty($e['open']), 'last' => $e['last'] ?? null, 'refused' => !empty($e['refused']),
            'run' => $run === null ? null : ['kind' => $run['kind'], 'percent' => (int) $run['percent'], 'since' => $run['start'], 'end' => is_int($run['start'] ?? null) && is_int($run['expect'] ?? null) ? $run['start'] + 60 * $run['expect'] : null]];
}

/** Does Unraid put this disk to sleep: it spins, and its delay isn't «Never» (0; -1: the server's own default) */
function hippoSleepy(array $d, array $var): bool
{
    $delay = trim((string) ($d['spindownDelay'] ?? '-1'));
    return ($d['rotational'] ?? '1') !== '0' && ($delay === '' || $delay === '-1' ? trim((string) ($var['spindownDelay'] ?? '0')) : $delay) !== '0';
}
