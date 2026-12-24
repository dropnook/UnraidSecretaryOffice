<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash, the disk doctor (2.1.0) — first stage, «consultation»: he looks, he explains, he changes nothing. A card for every array disk,
 * parity disk and pool; what would be lost if it failed today, and whether that is saved elsewhere; and when something is wrong, what to leave
 * alone and what the next safe step is.
 *
 * He READS ONLY, and wakes no disk. No notification, no finding for the Team Lead: the Night Watchman tells, he explains (the same look,
 * agent/lib/disklook.php; the same boards, agent/lib/diskstate.php). He hands nothing to a colleague and reads nobody's data but through
 * agent/lib/. What isn't known and tried is «That I don't know».
 *
 *   hippocrash-look.php   what he reads from the server
 *   hippocrash-cases.php  what he makes of it — pure rules
 *   hippocrash-loss.php   what would be lost — pure rules
 */

require_once __DIR__ . '/hippocrash-look.php';

const HIPPO_EVERY = 900;                   // s: a look of his own, so that he knows a disk's history before it fails
const HIPPO_KEEP  = 6 * 3600;              // s: written down at least so often; in between only when something changed — a data folder on hard disks may sleep

const HIPPO_RAM_MAX = 1 << 20;             // bytes of a state kept in RAM while the data folder takes none (RUNDIR_FILES)
const HIPPO_AGAIN = 10;                    // s: a page that asks again so soon gets the look just made

$GLOBALS['hippoLook'] = null;              // his look while it runs, a process of its own: {process, until, page}
$GLOBALS['hippoMap'] = null;               // the look into the disks' folders while it runs: {process, until}
$GLOBALS['hippoNext'] = null;              // his next look (monotonic)
$GLOBALS['hippoDone'] = null;              // … the last one's end · hippoMapped: the last start of a look into the folders
$GLOBALS['hippoMapped'] = null;
$GLOBALS['hippoTrouble'] = null;           // the last look: hung — it never came back · failed — it ended without a result · null: it went through

desk('hippocrash', [
    'fit'     => fn (): array => hippoFit(readCfg(disksIniFile(), true)),
    'tick'    => fn () => hippoTick(),
    'jobs'    => [HIPPO_MAP_JOB => fn (array $args): int => hippoMapJob($args, null, fn (): bool => deskHired('hippocrash')),
                  HIPPO_LOOK_JOB => fn (array $args): int => hippoScan(in_array('page', $args, true)) ? 0 : 1],
    'actions' => [
        'refresh' => fn (array $r) => ['ok' => true, 'state' => hippoPage()],
    ],
    // let go: his memory and his map go (LETGO_DATA) — not while a look still writes
    'letgo'   => ['busy' => fn (): ?string => hippoBusy(), 'files' => fn (): array => [hippoRamFile()]],
]);

/** Why he can't be let go right now (null: he can) */
function hippoBusy(): ?string
{
    return $GLOBALS['hippoMap'] !== null || $GLOBALS['hippoLook'] !== null ? 'hippo_looking' : null;
}

/** Is there anything for him to look after: an array disk or a pool */
function hippoFit(array $disks): array
{
    return array_filter($disks, fn ($d) => in_array($d['type'] ?? '', ['Data', 'Cache'], true) && diskstateAssigned($d)) ? fit(true, 'yes') : fit(false, 'none');
}

/** Where a look's state goes while the data folder takes none: full, or read-only — the very moment he is needed. Gone with the next one that could be kept */
function hippoRamFile(): string
{
    return $GLOBALS['hippoRamFile'] ?? RUN_DIR . '/hippocrash.json';
}

/** The newest state there is; `unsaved`: only RAM has it */
function hippoKept(): ?array
{
    $kept = readJson(deskFile('hippocrash'));
    $ram = readJson(hippoRamFile());
    return $ram !== null && (int) ($ram['time'] ?? 0) > (int) ($kept['time'] ?? 0) ? ['unsaved' => true] + $ram : $kept;
}

/**
 * The page's look: answered at once with the last state — the agent never waits for a disk. `looking`: the new look is under way, the page asks again in a
 * moment · mapping: the look into the folders is · trouble: why the last look brought nothing (hung | failed): then this is an old state, and the page says so. Null: nothing
 * seen yet
 */
function hippoPage(?bool $hired = null): ?array
{
    hippoReap($hired);
    if ($GLOBALS['hippoLook'] === null && ($hired ?? deskHired('hippocrash')) && ($GLOBALS['hippoDone'] === null || hrtime(true) - $GLOBALS['hippoDone'] > ($GLOBALS['hippoMap'] === null ? HIPPO_AGAIN : 60) * 1000000000)) {
        hippoLookStart(true);
    }
    $state = hippoKept() ?? ($GLOBALS['hippoTrouble'] !== null ? ['v' => 1, 'time' => 0, 'looked' => null, 'phase' => 'nothing', 'array' => null, 'tally' => hippoTally([]), 'patients' => []] : null);
    return $state === null ? null : ['looking' => $GLOBALS['hippoLook'] !== null, 'mapping' => $GLOBALS['hippoMap'] !== null, 'trouble' => $GLOBALS['hippoTrouble']] + $state;
}

/**
 * Every pass (cheap: a time compared, a process asked). While he works here, a look every HIPPO_EVERY s, in a process of its own; after it the look into the
 * folders where one is due, and after that he looks once more. The parameters: the tests'
 */
function hippoTick(?bool $running = null, ?bool $hired = null, string $home = DATA_DIR, ?array $asleep = null, ?callable $look = null): void
{
    hippoReap($hired);
    $GLOBALS['hippoNext'] ??= hrtime(true) + 20 * 1000000000;       // the agent's start first
    if ($GLOBALS['hippoLook'] !== null || hrtime(true) < $GLOBALS['hippoNext']) {
        return;
    }
    $GLOBALS['hippoNext'] = hrtime(true) + HIPPO_EVERY * 1000000000;
    if (($running ?? arrayRunning()) && ($hired ?? deskHired('hippocrash')) && !hippoHomeAsleep($home, $asleep ?? sleepingDisks())) {
        ($look ?? fn () => hippoLookStart(false))();
    }
}

/**
 * His two processes: one that is over is let go of and what follows it started, one that hangs on a disk ended — and left behind when even that doesn't help. A look that
 * ended without a result (its exit code, or for his page: no state newer than its start) is no look: said (`trouble`), never an old state shown as if it were new
 */
function hippoReap(?bool $hired = null): void
{
    foreach (['hippoLook', 'hippoMap'] as $slot) {
        if ($GLOBALS[$slot] === null) {
            continue;
        }
        ['process' => $process, 'until' => $until, 'page' => $page, 'at' => $at] = $GLOBALS[$slot];
        $trouble = null;
        $status = proc_get_status($process);
        if ($status['running']) {
            if (hrtime(true) < $until) {
                continue;
            }
            $trouble = 'hung';
            proc_terminate($process, 9);
            $GLOBALS['runLeft'][] = $process;               // waiting in the kernel, perhaps: never waited for (runLeftSweep())
            logLine('Dr. Hippocrash: ' . ($slot === 'hippoMap' ? 'the look into the disks\' folders' : 'a look at the disks and pools') . ' took longer than ' . HIPPO_MAP_WAIT . ' s, left behind');
        } else {
            proc_close($process);
        }
        $GLOBALS[$slot] = null;
        $works = $hired ?? deskHired('hippocrash');
        if ($slot === 'hippoMap') {
            if ($works) {
                hippoLookStart(true);                       // what lies where is part of what is lost
            }
            continue;
        }
        if ($trouble === null && ($status['exitcode'] !== 0 || ($page && $works && (int) (hippoKept()['time'] ?? 0) < $at))) {
            $trouble = 'failed';
            $GLOBALS['hippoTrouble'] === 'failed' || logLine("Dr. Hippocrash: a look at the disks and pools ended without a result (exit code {$status['exitcode']})");
        }
        $GLOBALS['hippoDone'] = hrtime(true);
        $GLOBALS['hippoTrouble'] = $trouble;
        if ($works && $trouble === null) {
            hippoMapMaybe($page);
        }
    }
}

/** Does the data folder lie on a sleeping disk? Then his own look waits: what he keeps is read and written there. $shares: the tests' */
function hippoHomeAsleep(string $dir, array $asleep, string $shares = WA_SHARES_DIR): bool
{
    if (!in_array(true, $asleep, true) || !preg_match('#^/mnt/([^/]+)/([^/]+)#', $dir, $m)) {
        return false;
    }
    if (!in_array($m[1], ['user', 'user0'], true)) {
        return baseAsleep($m[1], $asleep);
    }
    $cfg = readCfg("$shares/$m[2].cfg");
    $pool = in_array($cfg['shareUseCache'] ?? '', ['only', 'prefer', 'yes'], true) ? (string) ($cfg['shareCachePool'] ?? '') : '';
    return $pool === '' || baseAsleep($pool, $asleep);         // on the array: any of its disks
}

/**
 * The look (the job `hippocrash-look`, a process of its own): read, judged, and written down when it is worth it (hippoPrint()) — always for his page. Someone who
 * doesn't work here keeps nothing. While the data folder takes nothing the state goes to RAM (hippoRamFile()), his memory stays as it was
 */
function hippoScan(bool $page = false): array
{
    $t0 = hrtime(true);
    $now = time();
    $was = hippoKept() ?? [];
    $before = array_column(array_filter(is_array($was['patients'] ?? null) ? $was['patients'] : [], 'is_array'), null, 'name');
    $file = DATA_DIR . '/' . HIPPO_MEMORY;
    [$f, $memory] = hippoFacts(hippoPaths(), hippoMemory(readJson($file)), $before, $now);
    $state = hippoState($f, $was, readJson(hippoMapFile()));
    $state['duration_ms'] = intdiv(hrtime(true) - $t0, 1000000);
    $print = hippoPrint($state['patients'], $memory);
    $there = (int) (readJson(deskFile('hippocrash'))['time'] ?? 0);
    if (deskHired('hippocrash') && ($there <= $now || $there > time())         // one left behind that comes back late writes over nothing newer
        && ($page || $print !== ($memory['print'] ?? null) || clockPast((int) ($memory['written'] ?? 0), $now) <= $now - HIPPO_KEEP)) {
        try {
            writeAtomic($file, jsonEncode(['print' => $print, 'written' => $now] + $memory));
            writeAtomic(deskFile('hippocrash'), jsonEncode($state));
            @unlink(hippoRamFile());
        } catch (RuntimeException $e) {
            // the data folder is full or read-only: what he sees now must not be lost with it. Neither: the look failed (hippoReap())
            $json = jsonEncode($state);
            if (strlen($json) > HIPPO_RAM_MAX) {
                throw $e;
            }
            writeAtomic(hippoRamFile(), $json, 0600, 0, 0);
        }
    }
    return $state;
}

/** What makes a look worth writing down: the judgement and what he remembers, without the times that move at every look */
function hippoPrint(array $patients, array $memory): string
{
    $m = $memory['disks'];
    $still = fn (array $list, array $keys): array => array_map(fn ($x) => is_array($x) ? array_intersect_key($x, array_flip($keys)) : $x, $list);
    return md5((string) json_encode([
        array_map(fn (array $p): array => [$p['name'], $p['id'], $p['verdict'], array_map(fn (array $c): array => [$c['sit'], $c['level'], array_diff_key($c['p'], ['since' => 1])], $p['cases']), array_diff_key($p['loss'], ['at' => 1, 'kept' => 1])], $patients),
        $memory['counts'], $memory['ids'] ?? [], array_keys($memory['fresh'] ?? []), $memory['found'] ?? [], array_keys($m['mounted']), $still($m['places'], ['id', 'fs']), $still($m['built'], ['n', 'plan', 'm', 'bad', 'old', 'fell']), array_keys($m['away']), array_keys($m['known']), array_keys($m['first']),
        $still($memory['pools'], ['tolerates', 'plan', 'devices', 'filling'])]));
}

/** One of his jobs as a process of its own: {process, until, page, at: when it began}, null when it couldn't be started */
function hippoStart(string $job, array $args, bool $page): ?array
{
    $pipes = [];
    $at = time();
    $process = @proc_open([...($GLOBALS['hippoCommand'] ?? ['nice', '-n', '10', PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', $job]), ...$args],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    return is_resource($process) ? ['process' => $process, 'until' => hrtime(true) + HIPPO_MAP_WAIT * 1000000000, 'page' => $page, 'at' => $at] : null;
}

/** $page: his page asked for it */
function hippoLookStart(bool $page): void
{
    $GLOBALS['hippoLook'] ??= hippoStart(HIPPO_LOOK_JOB, $page ? ['page'] : [], $page);
    if ($GLOBALS['hippoLook'] === null) {
        $GLOBALS['hippoTrouble'] = 'failed';
        $GLOBALS['hippoDone'] = hrtime(true);
    }
}

/** After a look: the look into the folders, where one is due (hippoMapDue()) — from the state just made and Unraid's own files (RAM). Never twice in five minutes */
function hippoMapMaybe(bool $page, ?array $state = null): void
{
    if ($GLOBALS['hippoMap'] !== null || ($GLOBALS['hippoMapped'] !== null && hrtime(true) - $GLOBALS['hippoMapped'] < 300 * 1000000000)) {
        return;
    }
    $state ??= hippoKept();
    if (!empty($state['unsaved'])) {
        return;                             // it couldn't be kept either, and would be looked up again and again
    }
    $paths = hippoPaths();
    $var = readCfg((string) $paths['var_ini']);
    $all = readCfg((string) $paths['disks_ini'], true);
    $disks = array_combine(array_map(fn ($s, $d) => (string) ($d['name'] ?? $s), array_keys($all), $all), $all);
    $asleep = array_map('diskAsleep', $disks);
    $patients = array_map(fn (array $p): array => ['asleep' => baseAsleep($p['name'], $asleep)] + $p, $state['patients'] ?? []);
    $f = ['now' => time(), 'ready' => diskstateReady($var), 'disks' => $disks, 'parity' => waParity($disks, waBuilding($var, $disks))];
    $due = hippoMapDue($patients, $f, readJson(hippoMapFile()), $page ? HIPPO_MAP_HOUR : HIPPO_MAP_DAY);
    if ($due) {
        $GLOBALS['hippoMapped'] = hrtime(true);
        $GLOBALS['hippoMap'] = hippoStart(HIPPO_MAP_JOB, $due, $page);
    }
}

/**
 * What the page gets — from what was read alone:
 *   time · looked: when anything was last judged · phase: hippoPhase()
 *   array: {parity: waParity(), building: name => waBuilding(), check: hippoCheck()}|null without array disks · tally: hippoTally()
 *   patients: hippoPatients(), each with its `loss` (hippoLoss())
 * While the array isn't running normally the last look stands, as of `looked` — and what he hasn't seen is said to be not examined
 */
function hippoState(array $f, array $was, ?array $folders): array
{
    $now = $f['now'];
    $array = array_filter($f['disks'], fn (array $d): bool => in_array($d['type'] ?? '', ['Data', 'Parity'], true) && diskstateAssigned($d));
    $state = ['v' => 1, 'time' => $now, 'looked' => $f['ready'] ? $now : ($was['looked'] ?? null), 'phase' => $f['phase'],
              'array' => $array ? ['parity' => $f['parity'], 'building' => $f['building'] ?: new stdClass(), 'check' => $f['parity']['works'] > 0 ? $f['check'] ?? null : null] : null];
    if (!$f['ready'] && $f['phase'] !== 'toomany' && !empty($was['patients']) && ($was['looked'] ?? null) !== null) {
        return $state + ['tally' => hippoTally($was['patients']), 'patients' => $was['patients']];
    }
    $patients = hippoPatients($f);
    $map = hippoMapNow(hippoMapRoots($folders), $f['disks'], [...$f['parity']['emulated'], ...array_keys($f['building'])]);
    $f['map'] = $map;
    $f['saved'] = hippoSavedAll($map);
    $patients = hippoLosses($patients, $f);
    foreach ($patients as $i => $p) {
        if ($p['kind'] !== 'parity' && officeRootSkipped($p['name'])) {
            $patients[$i]['loss']['left_out'] = true;           // «Leave these places out»: not looked into
        }
    }
    return $state + ['tally' => hippoTally($patients), 'patients' => $patients];
}

/** Every share of the map with how it is saved: Mr. Backupsy's results through the shared library */
function hippoSavedAll(array $map): array
{
    $settings = $GLOBALS['hippoSettings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $truth = $GLOBALS['hippoTruth'] ?? ($settings ? backupTruth() : null);
    $apps = $GLOBALS['hippoAppShares'] ?? backupAppShares();
    $out = [];
    foreach ($map as $r) {
        foreach ($r['shares'] as $share) {
            $tops = array_values(array_unique([...($out[$share]['tops'] ?? []), ...($r['tops'][$share] ?? [])]));
            $out[$share] = ['tops' => $tops];
        }
    }
    foreach ($out as $share => $x) {
        $share = (string) $share;
        $info = backupProtectionInfo("/mnt/user/$share", $settings, $apps, $truth);
        $out[$share] = hippoSaved($share, $info, $truth, hippoLess($share, $info, $x['tops'], $settings, $truth, $apps));
    }
    return $out;
}
