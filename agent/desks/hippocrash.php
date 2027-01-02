<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash, the disk doctor (2.1.0) — the consultation: he looks, he explains, he changes nothing. A card for every array disk,
 * parity disk and pool; what would be lost if it failed today, and whether that is saved elsewhere; every disk's SMART values in words anybody understands, its self-test; a file
 * on every disk, for the day its partition table is gone; and when something is wrong, what to leave alone and what the next safe step is.
 *
 * He WRITES TO A DISK IN ONE PLACE ALONE, his operating table (hippocrash-op.php): a partition table from his file goes back onto the disk it came from — on the user's click, with the array stopped. And he reads none by himself: his looks are Unraid's own files, the kernel's and what ZFS and btrfs know. From a disk he reads only when the user says so, or on the
 * schedule the user set (hippocrash-exam.php), and then says before which ones he wakes. No notification, no finding for the Team Lead: the Night Watchman tells, he explains (the same look,
 * agent/lib/disklook.php; the same boards, agent/lib/diskstate.php). He hands nothing to a colleague and reads nobody's data but through
 * agent/lib/. What isn't known and tried is «That I don't know».
 *
 *   hippocrash-look.php   what he reads from the server
 *   hippocrash-cases.php  what he makes of it — pure rules
 *   hippocrash-loss.php   what would be lost — pure rules
 *   hippocrash-exam.php   the examination: all he ever asks a disk, and when
 *   hippocrash-why.php    «Investigate»: why one disk can't be mounted — read on a click alone, judged by pure rules
 *   hippocrash-file.php   the disk file: partition tables, marks and headers, and the sheet with the way back — pure rules, and where it is kept
 *   hippocrash-stand.php  one state a disk, and one way from it: what every page, board and card of his goes by
 *   hippocrash-op.php     the operating table: the sheet's blocks for a partition table, done by him
 *   hippocrash-smart.php  SMART values, self-tests, how big a replacement has to be
 *   hippocrash-server.php the server itself: mainboard, CPU, memory, cards
 */

require_once __DIR__ . '/../lib/paritywhy.php';
require_once __DIR__ . '/hippocrash-look.php';
require_once __DIR__ . '/hippocrash-exam.php';
require_once __DIR__ . '/hippocrash-why.php';
require_once __DIR__ . '/hippocrash-server.php';
require_once __DIR__ . '/hippocrash-op.php';
require_once __DIR__ . '/hippocrash-stand.php';

const HIPPO_EVERY = 900;                   // s: a look of his own, so that he knows a disk's history before it fails
const HIPPO_KEEP  = 6 * 3600;              // s: written down at least so often; in between only when something changed — a data folder on hard disks may sleep

const HIPPO_RAM_MAX = 1 << 20;             // bytes of a state kept in RAM while the data folder takes none (RUNDIR_FILES)
const HIPPO_AGAIN = 10;                    // s: a page that asks again so soon gets the look just made

$GLOBALS['hippoLook'] = null;              // his look while it runs, a process of its own: hippoStart()
$GLOBALS['hippoExam'] = null;              // … the examination · hippoTest: a self-test begun, ended or looked at
$GLOBALS['hippoTest'] = null;
$GLOBALS['hippoNext'] = null;              // his next look (monotonic) · hippoDone: the last one's end
$GLOBALS['hippoDone'] = null;
$GLOBALS['hippoDueNext'] = $GLOBALS['hippoTestNext'] = 0;     // the next try of an examination on schedule, the next look at a self-test
$GLOBALS['hippoLast'] = null;              // how the last examination ended, while the disk file can't be written: hippoExamLast()
$GLOBALS['hippoTrouble'] = null;           // the last look: hung — it never came back · failed — it ended without a result · null: it went through

desk('hippocrash', [
    'fit'     => fn (): array => hippoFit(readCfg(disksIniFile(), true)),
    'tick'    => fn () => hippoTick(),
    'night'   => fn (): bool => hippoOpNight(),
    'ram_jobs' => [HIPPO_OP_JOB => fn (array $args): int => hippoOpJob($args)],
    'jobs'    => [HIPPO_MAP_JOB => fn (array $args): int => hippoMapJob($args, null, fn (): bool => deskHired('hippocrash')),
                  HIPPO_LOOK_JOB => fn (array $args): int => hippoScan(in_array('page', $args, true)) ? 0 : 1,
                  HIPPO_EXAM_JOB => fn (array $args): int => hippoExamJob($args), HIPPO_WHY_JOB => fn (array $args): int => hippoWhyJob($args), HIPPO_TEST_JOB => fn (array $args): int => hippoTestJob($args), 'hippocrash-exam-due' => fn (array $args): int => hippoDue()],
    'actions' => [
        'refresh'   => fn (array $r) => ['ok' => true, 'state' => hippoPage()],
        'examine'   => hippoAction(fn (array $r) => hippoExamine(optBool($r, 'wake'))),
        'exam_stop' => hippoAction(fn (array $r) => hippoExamStop()),
        'read'      => hippoAction(fn (array $r) => hippoExamine(true, hippoMeant($r))),
        'why'       => hippoAction(fn (array $r) => hippoWhyAsk(hippoMeant($r))),
        'schedule'  => hippoAction(fn (array $r) => hippoSetSchedule(cronField($r), boolField($r, 'wake'))),
        'test'      => hippoAction(fn (array $r) => hippoTestAsk('start', hippoMeant($r), textField($r, 'kind'))),
        'test_stop' => hippoAction(fn (array $r) => hippoTestAsk('stop', hippoMeant($r))),
        'heads'     => hippoAction(fn (array $r) => hippoSetHeads(boolField($r, 'on'))),
        'sheet_known' => hippoAction(fn (array $r) => hippoSheetKnows()),
        'mine'      => hippoAction(fn (array $r) => hippoMine(hippoMeant($r))),
        'head'      => fn (array $r) => ['ok' => true, 'file' => hippoHeadGive(hippoMeant($r), optBool($r, 'before'))],
    ],
    // let go: his memory, his map, his disk file with its headers, his notes on self-tests and the log of his operations go (LETGO_DATA), the copies on the flash and what is in RAM — not while anything of his still writes. What
    // stood on a disk before an operation stays in /boot: that is the user's, and the log's entry here says where it lies
    'letgo'   => ['busy' => fn (): ?string => hippoBusy(),
                  'files' => fn (): array => [hippoRamFile(), hippoFlashFile(), hippoOpLog(), hippoOpDir(), RUN_DIR . '/' . HIPPO_SMART_OWN, hippoExamLock(), hippoExamSaid(), hippoExamStopped(), hippoWhyFile(), hippoDueFile(), hippoTesting(), RUN_DIR . '/hippocrash-file.lock', RUN_DIR . '/hippocrash-tests.lock']],
]);

/** One of his buttons: done, then his page as it is now — his judgement of it is made anew behind it */
function hippoAction(callable $do): callable
{
    return function (array $r) use ($do): array {
        $do($r);
        return ['ok' => true, 'state' => hippoPage()];
    };
}

/** The disk a button was pressed for: its place (disk), as long as the one the page showed there (id: its serial) still is there */
function hippoMeant(array $r): string
{
    $place = textField($r, 'disk');
    $d = hippoAskable(hippoPaths())[$place] ?? null;
    if ($d === null || diskstateId($d) !== textField($r, 'id')) {
        throw new Problem('not_there');
    }
    return $place;
}

/** Why he can't be let go right now (null: he can) */
function hippoBusy(): ?string
{
    return $GLOBALS['hippoLook'] !== null || $GLOBALS['hippoExam'] !== null || $GLOBALS['hippoTest'] !== null || hippoExamRuns() !== null || hippoOpRuns() ? 'hippo_looking' : null;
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
 * moment · mapping: an examination is, or a disk is being asked for its self-test · trouble: why the last look brought nothing (hung | failed): then this is an old state, and the page says so ·
 * old: this state is from before the array was started, or before a table was written back: nobody is told that all is well by it · file: hippoFilePage() · smart: {disks: hippoSmartView(), each with its `test`, need: hippoNeedGone()}. Null: nothing seen yet
 */
function hippoPage(?bool $hired = null): ?array
{
    hippoReap($hired);
    if ($GLOBALS['hippoLook'] === null && ($hired ?? deskHired('hippocrash')) && ($GLOBALS['hippoDone'] === null || hrtime(true) - $GLOBALS['hippoDone'] > (hippoExamRuns() === null ? HIPPO_AGAIN : 60) * 1000000000)) {
        hippoLookStart(true);
    }
    $state = hippoKept() ?? ($GLOBALS['hippoTrouble'] !== null ? ['v' => 1, 'time' => 0, 'looked' => null, 'phase' => 'nothing', 'array' => null, 'tally' => hippoTally([]), 'patients' => []] : null);
    return $state === null ? null : ['looking' => $GLOBALS['hippoLook'] !== null, 'mapping' => hippoExamRuns() !== null || $GLOBALS['hippoExam'] !== null || $GLOBALS['hippoTest'] !== null, 'trouble' => $GLOBALS['hippoTrouble'], 'old' => ($state['run'] ?? null) !== hippoRun()]
        + hippoPageNow($state) + $state;
}

/** What of his page changes between two looks: the disk file, an examination, a self-test, who sleeps — from his own files and RAM */
function hippoPageNow(array $state): array
{
    $paths = hippoPaths();
    $disks = readCfg((string) $paths['disks_ini'], true);
    $var = readCfg((string) $paths['var_ini']);
    $sys = (string) ($paths['block'] ?? '');
    $file = hippoFile();
    $now = hippoFileNow($file, $disks, time(), $sys);
    $tests = hippoTests();
    $not = hippoTestNot($var, $disks);
    $free = hippoFreeDisks($paths, $disks);
    $smart = [];
    foreach (is_array($state['smart']['disks'] ?? null) ? $state['smart']['disks'] : [] as $x) {
        $d = $now[$x['name']]['d'] ?? (diskstateId($free[$x['name']] ?? []) === $x['id'] ? $free[$x['name']] ?? null : null);
        $smart[] = ['asleep' => $d !== null ? diskAsleep($d) : $x['asleep'], 'test' => hippoTestPage($tests[$x['id']] ?? null, $d !== null && hippoSleepy($d, $var), $not)] + $x;
    }
    $file['last'] = $GLOBALS['hippoLast'] ?? $file['last'];
    return ['op' => hippoOpPage($paths, $now), 'file' => ['old_sheet' => hippoOldSheet($file, $now, officeMarkRead()['updated_from'] ?? [])] + hippoFilePage($file, $now, hippoExamIll($disks, $state['patients'] ?? [], $sys, $file['disks']), is_array($state['home'] ?? null) ? $state['home'] : [], $disks), 'smart' => ['disks' => $smart, 'need' => $state['smart']['need'] ?? []]];
}

/**
 * «That was me»: the table on the disk now is the one that holds, or its mark — only where the user alone can know that: something else is on the disk today. Never the mark while the disk is open with the header the record knows: then it
 * wasn't made anew; and never a table that leads nowhere (an accident, whoever did it) or one from before the good one was written back
 */
function hippoMine(string $place): void
{
    $id = hippoFileId($place);
    $paths = hippoPaths();
    hippoFileChange(function (array $f) use ($id, $place, $paths): array {
        $x = hippoFileNow($f, readCfg((string) $paths['disks_ini'], true), time(), (string) ($paths['block'] ?? '/sys/class/block'))[$place] ?? null;
        if (($x['state'] ?? '') !== 'changed' && (($x['state'] ?? '') !== 'alike' || hippoLacks($x['e']) === []) && (($x['state'] ?? '') !== 'mark' || $x['part'] || $x['held'])) {
            throw new Problem(!empty($x['held']) && is_array($f['disks'][$id]['mark'] ?? null) ? 'mark_held' : 'mine_not');
        }
        return ['disks' => [$id => hippoFileMine($f['disks'][$id])] + $f['disks']] + $f;
    });
    hippoLookStart(true);
}

/**
 * Every pass (cheap: a time compared, a process asked). While he works here, a look every HIPPO_EVERY s, in a process of its own — nothing of it asks a disk; the examination the user
 * put on a schedule, and how far a self-test is the user began. The parameters: the tests'
 */
function hippoTick(?bool $running = null, ?bool $hired = null, string $home = DATA_DIR, ?array $asleep = null, ?callable $look = null): void
{
    hippoReap($hired);
    hippoDueTick($hired);
    if ($running ?? arrayRunning()) {
        hippoTestTick();
        hippoOpTick();
    }
    if ($GLOBALS['hippoNext'] === null) {           // the agent starts with the array: what he knew is from before, and an accident may show only now
        $GLOBALS['hippoNext'] = hrtime(true);
        if (($running ?? arrayRunning()) && ($hired ?? deskHired('hippocrash')) && !hippoHomeAsleep($home, $asleep ?? sleepingDisks())) {
            hippoAged();
        }
    }
    if ($GLOBALS['hippoLook'] !== null || hrtime(true) < $GLOBALS['hippoNext']) {
        return;
    }
    $GLOBALS['hippoNext'] = hrtime(true) + HIPPO_EVERY * 1000000000;
    if (($running ?? arrayRunning()) && ($hired ?? deskHired('hippocrash')) && !hippoHomeAsleep($home, $asleep ?? sleepingDisks())) {
        ($look ?? fn () => hippoLookStart(false))();
    }
}

/** The state kept from before this start of the array: marked as that (`old`), for the reception reads it without asking anybody. His next look writes it anew */
function hippoAged(): void
{
    $kept = hippoKept();
    if ($kept === null || ($kept['run'] ?? null) === hippoRun() || !empty($kept['old'])) {
        return;
    }
    try {
        writeAtomic(deskFile('hippocrash'), jsonEncode(['old' => true] + array_diff_key($kept, ['unsaved' => 1])));
        @unlink(hippoRamFile());
    } catch (RuntimeException) {
        // the data folder takes nothing: his look, at once, says so
    }
}

/**
 * His processes: one that is over is let go of and what follows it started, one that hangs on a disk ended — and left behind when even that doesn't help. A look that
 * ended without a result (its exit code, or for his page: no state newer than its start) is no look: said (`trouble`), never an old state shown as if it were new
 */
function hippoReap(?bool $hired = null): void
{
    foreach (['hippoLook' => 'a look at the disks and pools', 'hippoExam' => 'the examination', 'hippoTest' => 'asking a disk for its self-test'] as $slot => $what) {
        if ($GLOBALS[$slot] === null) {
            continue;
        }
        ['process' => $process, 'until' => $until, 'page' => $page, 'at' => $at, 'wait' => $wait] = $GLOBALS[$slot];
        $one = !empty($GLOBALS[$slot]['one']);              // a disk's values alone: how the last examination ended stays as it is
        $trouble = null;
        $status = proc_get_status($process);
        if ($status['running']) {
            if (hrtime(true) < $until) {
                continue;
            }
            $trouble = 'hung';
            proc_terminate($process, 9);
            $GLOBALS['runLeft'][] = $process;               // waiting in the kernel, perhaps: never waited for (runLeftSweep())
            logLine("Dr. Hippocrash: $what took longer than $wait s, left behind");
        } else {
            proc_close($process);
        }
        $GLOBALS[$slot] = null;
        $works = $hired ?? deskHired('hippocrash');
        if ($slot !== 'hippoLook') {
            if ($trouble !== null || $status['exitcode'] !== 0) {
                $trouble !== null || logLine("Dr. Hippocrash: $what ended without a result (exit code {$status['exitcode']})");
                if ($slot === 'hippoExam' && $works && !$one) {
                    hippoExamLast(['at' => time(), 'how' => 'failed', 'why' => $trouble ?? 'lost', 'slept' => [], 'skipped' => []]);
                }
            } elseif ($slot === 'hippoExam') {
                $GLOBALS['hippoLast'] = null;
            }
            if ($works) {
                hippoLookStart(true);                       // what lies where, a table that is gone, a test that failed: part of his judgement
            }
            continue;
        }
        if ($trouble === null && ($status['exitcode'] !== 0 || ($page && $works && (int) (hippoKept()['time'] ?? 0) < $at))) {
            $trouble = 'failed';
            $GLOBALS['hippoTrouble'] === 'failed' || logLine("Dr. Hippocrash: a look at the disks and pools ended without a result (exit code {$status['exitcode']})");
        }
        $GLOBALS['hippoDone'] = hrtime(true);
        $GLOBALS['hippoTrouble'] = $trouble;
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
    if (!empty($f['ready']) && deskHired('hippocrash')) {
        hippoFlashIll($f['disks'], hippoExamIll($f['disks'], $state['patients'], (string) ($f['paths']['block'] ?? '/sys/class/block'), hippoFile()['disks']), $f['file']);
    }
    $print = hippoPrint($state['patients'], $memory);
    $there = (int) (readJson(deskFile('hippocrash'))['time'] ?? 0);
    if (deskHired('hippocrash') && ($there <= $now || $there > time())         // one left behind that comes back late writes over nothing newer
        && ($page || $print !== ($memory['print'] ?? null) || ($was['run'] ?? null) !== $state['run'] || clockPast((int) ($memory['written'] ?? 0), $now) <= $now - HIPPO_KEEP)) {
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
        array_map(fn (array $p): array => [$p['name'], $p['id'], $p['verdict'], array_map(fn (array $c): array => [$c['sit'], $c['level'], array_diff_key($c['p'], ['since' => 1]), $c['why']['t'] ?? null], $p['cases']), array_diff_key($p['loss'], ['at' => 1, 'kept' => 1])], $patients),
        $memory['counts'], $memory['ids'] ?? [], array_keys($memory['fresh'] ?? []), $memory['found'] ?? [], array_keys($m['mounted']), $still($m['places'], ['id', 'fs']), $still($m['built'], ['n', 'plan', 'm', 'bad', 'old', 'fell']), array_keys($m['away']), array_keys($m['known']), array_keys($m['first']),
        $still($memory['pools'], ['tolerates', 'plan', 'devices', 'filling'])]));
}

/** One of his jobs as a process of its own: {process, until, wait, page, at: when it began}, null when it couldn't be started */
function hippoStart(string $job, array $args, bool $page, int $wait = HIPPO_MAP_WAIT): ?array
{
    $pipes = [];
    $at = time();
    $process = @proc_open([...($GLOBALS['hippoCommand'] ?? ['nice', '-n', '10', PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', $job]), ...$args],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    return is_resource($process) ? ['process' => $process, 'until' => hrtime(true) + $wait * 1000000000, 'wait' => $wait, 'page' => $page, 'at' => $at] : null;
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

/**
 * What the page gets — from what was read alone:
 *   time · run: in which start of the array (hippoRun()) · looked: when anything was last judged · examined: when the last examination was · phase: hippoPhase()
 *   array: {parity: waParity(), building: name => waBuilding(), check: hippoCheck()}|null without array disks · tally: hippoTally()
 *   patients: hippoPatients(), each with its `loss` (hippoLoss()) · smart: {disks: hippoSmartView(), need: hippoNeedGone()} · home: hippoHome() · server: hippoServer(), also while the array is stopped
 * While the array isn't running normally the last look stands, as of `looked` — and what he hasn't seen is said to be not examined
 */
function hippoState(array $f, array $was, ?array $folders): array
{
    $now = $f['now'];
    $array = array_filter($f['disks'], fn (array $d): bool => in_array($d['type'] ?? '', ['Data', 'Parity'], true) && diskstateAssigned($d));
    $state = ['v' => 1, 'run' => hippoRun(), 'time' => $now, 'looked' => $f['ready'] ? $now : ($was['looked'] ?? null), 'examined' => $f['examined'] ?? null, 'phase' => $f['phase'],
              'array' => $array ? ['parity' => $f['parity'], 'building' => $f['building'] ?: new stdClass(), 'check' => $f['parity']['works'] > 0 ? $f['check'] ?? null : null] : null,
              'server' => hippoServer($f['paths'] ?? hippoPaths(), $f['disks'] + hippoFreeDisks($f['paths'] ?? hippoPaths(), $f['disks']))];
    if (!$f['ready'] && $f['phase'] !== 'toomany' && !empty($was['patients']) && ($was['looked'] ?? null) !== null) {
        return $state + ['tally' => hippoTally($was['patients']), 'patients' => $was['patients']] + array_intersect_key($was, ['smart' => 1, 'home' => 1]);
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
    [$settings, $truth, $apps, $works] = hippoBackup();
    return $state + ['tally' => hippoTally($patients), 'patients' => $patients, 'smart' => ['disks' => hippoSmartView($f, $patients, $f['paths'] ?? hippoPaths()), 'need' => hippoNeedGone($f)], 'home' => hippoHome($works ? $settings : [], $truth, $apps, $f['disks'])];
}

/** Mr. Backupsy's settings and what his runs brought, through the shared library: [settings, results|null, the app shares, does he work here (let go, his settings stay for Mr. Restori)] */
function hippoBackup(): array
{
    $settings = $GLOBALS['hippoSettings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    return [$settings, $GLOBALS['hippoTruth'] ?? ($settings ? backupTruth() : null), $GLOBALS['hippoAppShares'] ?? backupAppShares(), deskHired('backup')];
}

/**
 * Every share of the map with how it is saved: Mr. Backupsy's results through the shared library. Once he was let go nobody backs up by his settings any more: a copy
 * from then still counts, with its time — that there is none isn't known, as where he was never set up (`unset`: whoever is on his own may back up in another way)
 */
function hippoSavedAll(array $map): array
{
    [$settings, $truth, $apps, $works] = hippoBackup();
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
        $saved = hippoSaved($share, $info, $truth, hippoLess($share, $info, $x['tops'], $settings, $truth, $apps));
        $out[$share] = $works || in_array($saved['kind'], HIPPO_SAVED, true) ? $saved : ['kind' => 'unset', 'level' => null];
    }
    return $out;
}
