<?php
declare(strict_types=1);

/*
 * The office's tile on Unraid's Dashboard: the messenger, the
 * team lead's traffic light (open points only — what the user noted with «I
 * know, thanks» doesn't count) and Mr. Backupsy's last and next run (or what
 * the engine is doing right now: a backup, a check, a dry run; a run skipped
 * because the engine was busy, engine 2.20); while the array isn't started the
 * night watchman's night shift (since when, its rounds, what is new) — each row
 * a link into the office. The page's rows come from the desks' state files (no
 * disk wakes up); the tile then asks api.php?a=dash, which adds what runs right now — one request to the agent
 * (office.jobs): Mr. Backupsy's run, Mr. Restori's restore or drill, Ms. Snapshotini's plans, Jack Streamer's runs,
 * Ms. Moverelli's run or the night run, each a line with what it does and how far it is — every minute, every 15 s
 * while something runs. Texts from the office's language files (dash.*) in the
 * office's language — the browser's (like the page: the one chosen in ⋯ → Language, else the browser's own), Unraid's
 * labels in them in Unraid's words (src/words.php).
 */

/**
 * The language for the tile: the one asked for (the tile's script: chosen for this browser, else the browser's) if the
 * office has it, else the browser's by its Accept-Language header, else English
 */
function officeDashLang(?string $want = null, ?string $accept = null): string
{
    $codes = array_column(officeLanguages(), 'code');
    if ($want !== null && in_array($want, $codes, true)) {
        return $want;
    }
    return officeBrowserLang($accept ?? (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), $codes) ?? 'en';
}

/** A string with {placeholders}; plurals as {one, other} by n; Unraid's labels (⟦…⟧) as Unraid shows them */
function officeDashT(array $strings, string $key, array $params = []): string
{
    $s = $strings[$key] ?? $key;
    if (is_array($s)) {
        $s = (($params['n'] ?? 0) === 1 ? ($s['one'] ?? null) : null) ?? $s['other'] ?? '';
    }
    $s = officeUnraidResolve((string) $s, officeUnraidWords(officeUnraidLang(), OFFICE_PUBLIC));
    return (string) preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($params[$m[1]] ?? $m[0]), $s);
}

/** "today 12:26", "yesterday 02:00", "tomorrow 02:00", else the date */
function officeDashWhen(array $strings, int $time, string $lang): string
{
    $day = fn (int $t) => date('Y-m-d', $t);
    $clock = date('H:i', $time);
    return match ($day($time)) {
        $day(time())          => officeDashT($strings, 'dash.today', ['time' => $clock]),
        $day(time() - 86400)  => officeDashT($strings, 'dash.yesterday', ['time' => $clock]),
        $day(time() + 86400)  => officeDashT($strings, 'dash.tomorrow', ['time' => $clock]),
        default               => date($lang === 'de' ? 'd.m. H:i' : 'M j, H:i', $time),
    };
}

/** "09:18" for a time of today, else "yesterday 23:10" or the date */
function officeDashSince(array $strings, int $time, string $lang): string
{
    return date('Y-m-d', $time) === date('Y-m-d') ? date('H:i', $time) : officeDashWhen($strings, $time, $lang);
}

/** The night shift's rounds and what is new in it: "12 rounds, 1 new entry" (no rounds counted yet: only what is new) */
function officeDashNightFacts(array $strings, array $night): string
{
    $facts = [];
    if ((int) ($night['rounds'] ?? 0) > 0) {
        $facts[] = officeDashT($strings, 'agent.night_rounds', ['n' => (int) $night['rounds']]);
    }
    $new = (int) ($night['new'] ?? 0);
    $facts[] = $new > 0 ? officeDashT($strings, 'agent.night_new', ['n' => $new]) : officeDashT($strings, 'agent.night_nothing');
    return implode(', ', $facts);
}

/** The next run of a daily cron ("M H * * *"), else null */
function officeDashNextDaily(string $cron): ?int
{
    if (!preg_match('/^(\d{1,2})\s+(\d{1,2})\s+\*\s+\*\s+\*$/', trim($cron), $m)) {
        return null;
    }
    $next = mktime((int) $m[2], (int) $m[1], 0);
    return $next > time() ? $next : strtotime('+1 day', $next);
}

/** A file of the office by its absolute address (the rows are also built by api.php, outside Unraid's page) */
function officeDashAsset(string $file): string
{
    return '/plugins/' . OFFICE_PLUGIN . '/' . $file . '?v=' . (string) @filemtime(OFFICE_PUBLIC . '/' . $file);
}

/**
 * The team lead's traffic light: what is left to do and what he recommends —
 * only desks that work here, only what is open (not in place, and not put
 * aside with «I know, thanks»: the agent marks those "acked", never a must)
 *
 * @return array{0:int, 1:int}  to do, recommended
 */
function officeDashCareCounts(array $care, array $hired): array
{
    $todo = $advice = 0;
    foreach ((array) ($care['checks'] ?? []) as $desk => $list) {
        if (!isset($hired[$desk])) {
            continue;
        }
        foreach ((array) $list as $f) {
            if (!is_array($f) || ($f['ok'] ?? null) !== false) {
                continue;               // in place, or couldn't be checked (null): never a thing to do (truth review T13)
            }
            $level = $f['level'] ?? '';
            if ($level === 'required') {
                $todo++;
            } elseif ($level === 'recommended' && empty($f['acked'])) {
                $advice++;
            }
        }
    }
    return [$todo, $advice];
}

/** Mr. Backupsy's line while the engine runs: a backup, a check or a dry run (status.json "mode") — its key in dash.* */
function officeDashBackupRunning(array $backup): string
{
    $status = (array) ($backup['status'] ?? []);
    $mode = ($status['result'] ?? '') === 'running' ? (string) ($status['mode'] ?? '') : '';
    return match ($mode) {
        'check'  => 'dash.bk_checking',
        'dryrun' => 'dash.bk_dryrun',
        default  => 'dash.bk_running',
    };
}

/**
 * Mr. Backupsy's state on the tile: running, the newest run skipped because the engine was busy
 * (engine 2.20 — as long as no run finished after it), else how the last run went
 *
 * @return array{0:string, 1:string, 2:?int}  key of its text, tone, the time to show (null: none)
 */
function officeDashBackupState(array $backup): array
{
    if (!empty($backup['running'])) {
        return [officeDashBackupRunning($backup), 'orange', null];
    }
    $last = ($backup['history'] ?? [])[0] ?? null;
    $lastTime = is_array($last) ? (int) (($last['finished'] ?? 0) ?: ($last['started'] ?? 0)) : 0;
    $skip = ($backup['skips'] ?? [])[0] ?? null;
    if (is_array($skip) && (int) ($skip['time'] ?? 0) > $lastTime) {
        return ['backup.dash_skipped', 'orange', (int) $skip['time']];
    }
    if (is_array($last)) {
        $result = (string) ($last['result'] ?? '');
        // ended because the array was being stopped (engine 2.24): a stopped run, not a failure - the next one continues
        if ($result === 'aborted' && ($last['message'] ?? '') === 'array_stopping') {
            return ['backup.dash_array_stop', 'orange', $lastTime];
        }
        return ['dash.bk_' . (in_array($result, ['ok', 'warnings'], true) ? $result : 'failed'),
                match ($result) { 'ok' => 'green', 'warnings' => 'orange', default => 'red' }, $lastTime];
    }
    return ['dash.bk_none', 'orange', null];
}

/**
 * Engine 2.27: while a run sends to a partner office, what and how much so far (status.json partner.current) - the
 * line under Mr. Backupsy's name, «to vault: appdata 12 GB»; null at any other time
 */
function officeDashBackupPartner(array $strings, array $backup): ?string
{
    $status = (array) ($backup['status'] ?? []);
    $cur = $status['partner']['current'] ?? null;
    if (empty($backup['running']) || ($status['phase'] ?? '') !== 'partner' || !is_array($cur)) {
        return null;
    }
    $id = (string) ($cur['id'] ?? '');
    $name = $id;
    foreach ((array) ($status['partner']['partners'] ?? []) as $p) {
        if (is_array($p) && ($p['id'] ?? '') === $id) {
            $name = (string) ($p['name'] ?? $id);
        }
    }
    $unit = (string) ($cur['unit'] ?? '');
    $unit = $unit === 'place' ? officeDashT($strings, 'backup.partner.unit_place') : (string) preg_replace('/^(share|vm|app):/', '', $unit);
    $bytes = max(0, (int) ($cur['bytes'] ?? 0));
    // engine 2.73: several datasets at once - «appdata and 2 more», their bytes together
    $many = array_values(array_filter((array) ($status['partner']['streams'] ?? []), fn ($x) => is_array($x) && ($x['id'] ?? null) === $id));
    if (count($many) > 1) {
        $unit = officeDashT($strings, 'backup.partner.units_more', ['unit' => $unit, 'n' => count($many) - 1]);
        $bytes = array_sum(array_map(fn ($x) => max(0, (int) ($x['bytes'] ?? 0)), $many));
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;
    $v = $bytes / (1024 ** $i);
    $size = ($i === 0 ? (string) $bytes : number_format($v, $v < 10 ? 1 : 0)) . ' ' . $units[$i];
    return officeDashT($strings, 'backup.partner.dash', ['name' => $name, 'unit' => $unit, 'size' => $size]);
}

/** Is Mr. Restori restoring right now? His job file says so and its heartbeat is fresh (a killed job's isn't) */
function officeDashRestoring(?array $job, ?int $now = null): bool
{
    return is_array($job) && in_array($job['result'] ?? '', ['queued', 'running'], true) && is_string($job['what'] ?? null)
        && ($now ?? time()) - (int) ($job['heartbeat'] ?? 0) < 180;
}

/**
 * Mr. Restori's drill on the tile (its certificate, data/restore-drill.json, only — no row before the first drill):
 * passed (green), failed (orange), nothing proven (plain: every item not checked or asleep), overdue — no passed drill
 * for 60 days (plain)
 *
 * @return array{0:string, 1:string, 2:int}|null  key of its text, tone, the time to show
 */
function officeDashDrill(?array $cert, ?int $now = null): ?array
{
    $last = is_array($cert) && ($cert['interface'] ?? 0) === 1 && is_array($cert['last'] ?? null) ? $cert['last'] : null;
    if (!$last || !in_array($last['result'] ?? '', ['passed', 'failed'], true)) {
        return null;
    }
    $passed = (int) ($cert['last_passed'] ?? 0);
    if ($last['result'] === 'failed') {
        return ['restore.dash_drill_failed', 'orange', (int) ($last['ended'] ?? 0)];
    }
    // nothing failed, but nothing proven either (every item «not checked» or asleep): no «drill ✓» (truth review T18)
    if (isset($last['proven']) && (int) $last['proven'] + (int) ($last['warnings'] ?? 0) === 0) {
        return ['restore.dash_drill_unproven', 'plain', (int) ($last['ended'] ?? 0)];
    }
    $now ??= time();
    // a time from the future (the clock was ahead when it passed) proves nothing: no green «passed» until then
    return $passed > $now + 600 || $now - $passed > 60 * 86400 ? ['restore.dash_drill_overdue', 'plain', $passed] : ['restore.dash_drill_passed', 'green', $passed];
}

/**
 * What the office is doing right now: the agent's `office.jobs` (agent/lib/jobs.php) — one request, answered from what
 * the jobs write, no disk asked. Null: the agent isn't at work or didn't answer in time (the tile then shows what the
 * state files say, as before).
 *
 * @return list<array>|null
 */
function officeDashJobs(?array $agent = null, float $wait = 3.0): ?array
{
    $agent ??= agentInfo();
    if (empty($agent['running'])) {
        return null;
    }
    try {
        $a = askAgent('office.jobs', [], $wait);
    } catch (Throwable) {
        return null;
    }
    return ($a['ok'] ?? null) === true && is_array($a['jobs'] ?? null) ? array_values(array_filter($a['jobs'], 'is_array')) : null;
}

/** The engine's phases (status.json "phase") grouped into the steps Mr. Backupsy's page shows (public/desks/backup/desk.js STEPS) */
const OFFICE_DASH_BACKUP_STEPS = [
    'prepare'   => ['start', 'inventory'],
    'dumps'     => ['vm_shutdown', 'maintenance', 'manifest', 'stopping_apps', 'dumps'],
    'snapshots' => ['stopping', 'vms', 'snapshots', 'starting'],
    'partner'   => ['partner'],
    'kopia'     => ['mounting', 'kopia'],
    'finish'    => ['unmounting', 'cleanup', 'aborting', 'done'],
];

/**
 * One running job's line on the tile: [route, icon, name, state, tone, sub] — the desk's face and name, how far it is
 * (right) and what it is doing (under the name). Null: a job the tile doesn't know (a newer agent's).
 */
function officeDashJobLine(array $s, array $job): ?array
{
    $str = static fn (mixed $v): string => is_string($v) ? $v : '';
    $int = static fn (mixed $v): ?int => is_int($v) ? $v : null;
    $steps = static fn (array $j): string => ($int($j['steps'] ?? null) ?? 0) > 0
        ? officeDashT($s, 'dash.job_step', ['step' => (int) $j['step'], 'total' => (int) $j['steps']]) : '';
    $desk = $str($job['desk'] ?? '');
    $kind = $str($job['kind'] ?? '');
    $line = static fn (string $route, string $state, string $sub = ''): array
        => [$route, officeDashAsset("desks/$desk/avatar.svg"), officeDashT($s, "$desk.name"), $state, 'orange', $sub];
    switch ("$desk/$kind") {
        case 'backup/backup':
            $state = officeDashT($s, officeDashBackupRunning(['status' => ['result' => 'running', 'mode' => $str($job['mode'] ?? '')]]));
            $sub = is_array($job['partner'] ?? null)
                ? officeDashBackupPartner($s, ['running' => true, 'status' => ['phase' => 'partner', 'partner' => $job['partner']]]) : null;
            if ($sub === null) {
                $phase = $str($job['phase'] ?? '');
                $step = '';
                foreach (OFFICE_DASH_BACKUP_STEPS as $name => $phases) {
                    $step = in_array($phase, $phases, true) ? $name : $step;
                }
                $sub = $step === '' ? '' : officeDashT($s, "backup.step.$step");
                $total = $int($job['total'] ?? null) ?? 0;
                if ($step === 'kopia' && $total > 0) {
                    $sub = officeDashT($s, 'dash.job_of', ['what' => $sub, 'at' => min($total, ($int($job['done'] ?? null) ?? 0) + 1), 'total' => $total]);
                }
            }
            return $line('backup', $state, $sub);
        case 'restore/restore':
            return $line('restore', officeDashT($s, 'restore.dash_restoring', ['what' => $str($job['what'] ?? '')]), $steps($job));
        case 'restore/drill':
            return $line('restore/drill', officeDashT($s, 'dash.job_drill'), $steps($job));
        case 'snapshot/plans':
            return $line('snapshot', officeDashT($s, 'dash.job_snapshots'));
        case 'snapshot/bulk':
            return $line('snapshot', officeDashT($s, 'dash.job_snapshots_delete'));
        case 'jack/embycache':
            $mode = $str($job['mode'] ?? '');
            if (!in_array($mode, ['run', 'release'], true)) {
                return $line('jack', officeDashT($s, in_array($mode, ['dry', 'report'], true) ? "jack.mode.$mode" : 'dash.job_running'));
            }
            $pct = $int($job['percent'] ?? null);
            $file = $str($job['file'] ?? '');
            $sub = $file !== '' ? officeDashT($s, empty($job['back']) ? 'dash.job_fetch' : 'dash.job_give_back', ['file' => $file])
                : (($job['phase'] ?? '') === 'plan' ? officeDashT($s, 'dash.job_plan') : '');
            return $line('jack', $pct !== null ? officeDashT($s, 'dash.job_percent', ['pct' => $pct]) : officeDashT($s, 'dash.job_running'), $sub);
        case 'jack/gather':
            $mode = $str($job['mode'] ?? '');
            return $line('jack', officeDashT($s, 'dash.job_gather'), $mode === 'dry' ? officeDashT($s, 'jack.mode.dry') : '');
        case 'moverelli/run':
        case 'moverelli/night':
            $mode = $str($job['mode'] ?? '');
            $moved = $int($job['moved'] ?? null);
            $phase = $str($job['phase'] ?? '');
            $state = $moved !== null && $moved > 0 ? officeDashT($s, 'dash.job_moved', ['n' => $moved])
                : officeDashT($s, $mode === 'dry' ? 'moverelli.mode.dry' : 'dash.job_running');
            if ($kind === 'night') {
                // the step as her card names it: his give-back, her part (named while he is in the night) — an older agent's
                // record without `who`: the phase's own word
                $who = $job['who'] ?? null;
                $key = match (true) {
                    $phase === 'free' && $who === 'jack' => 'jack_back',
                    $phase === 'free' && $who === 'her' && ($job['with_jack'] ?? false) === true => 'her',
                    default => $phase,
                };
                $step = in_array($phase, ['check', 'free', 'recheck', 'fill'], true) ? officeDashT($s, "moverelli.rc.phase.$key") : '';
                $sub = officeDashT($s, 'moverelli.rc.night_title') . ($step !== '' ? " · $step" : '');
            } else {
                $share = $str($job['share'] ?? '');
                $sub = match ($phase) {
                    'look'  => officeDashT($s, 'moverelli.rc.look'),
                    'share' => $share !== '' ? officeDashT($s, 'dash.job_share', ['share' => $share]) : '',
                    'tidy'  => officeDashT($s, 'moverelli.rc.tidy'),
                    default => '',
                };
            }
            return $line('moverelli', $state, $sub);
    }
    return null;
}

/**
 * The Messenger's row from the agent's info (agentInfo()): [the text's key, the tone]. At work: green. The array stopped
 * (the night shift on, or no data folder while the array isn't started): its plain word in no colour — the office waits
 * for the array on purpose, nothing is wrong (2026-11-22; it stood in red before). Away while the array runs: red.
 *
 * @return array{0: string, 1: string}
 */
function officeDashAgentWord(array $agent): array
{
    if (!empty($agent['running'])) {
        return ['agent.label_on', 'green'];
    }
    $stopped = is_array($agent['night'] ?? null) || (is_array($agent['no_data'] ?? null) && ($agent['no_data']['array'] ?? '') !== 'Started');
    return $stopped ? ['agent.label_array', ''] : ['agent.label_off', 'red'];
}

/** The tile's rows as HTML (escaped); $jobs: what runs right now (officeDashJobs()), null: not known — the state files only */
function officeDashRows(string $lang, ?array $jobs = null): string
{
    $s = officeStrings($lang);
    $h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
    $url = officeMenuUrl(officeMenuPlace());
    $base = '/plugins/' . OFFICE_PLUGIN . '/';
    $row = static function (string $desk, string $icon, string $name, string $state, string $tone, string $sub = '') use ($h, $url): string {
        return '<a class="sso-dash-row" href="' . $h($url . '#/' . $desk) . '">'
            . '<img class="sso-dash-icon" src="' . $h($icon) . '" alt="">'
            . '<span class="sso-dash-name">' . $h($name) . ($sub !== '' ? '<small>' . $h($sub) . '</small>' : '') . '</span>'
            . '<span class="sso-dash-state' . ($tone !== '' ? " $tone-text" : '') . '">' . $h($state) . '</span></a>';
    };
    $out = '';
    $agent = agentInfo();
    $byDesk = [];
    foreach ($jobs ?? [] as $job) {
        if (($l = officeDashJobLine($s, $job)) !== null) {
            $byDesk[(string) $job['desk']][] = $l;
        }
    }
    $jobRows = static function (string $desk) use (&$byDesk, $row): string {
        $html = '';
        foreach ($byDesk[$desk] ?? [] as $l) {
            $html .= $row($l[0], $l[1], $l[2], $l[3], $l[4], $l[5]);
        }
        return $html;
    };
    $night = !$agent['running'] && is_array($agent['night'] ?? null) ? $agent['night'] : null;
    [$word, $tone] = officeDashAgentWord($agent);
    $out .= $row('', officeDashAsset('assets/messenger.svg'), officeDashT($s, 'dash.messenger'), officeDashT($s, $word), $tone);

    // the array isn't started: the night watchman's night shift keeps watch (RAM and flash only) — since when, its rounds, what is new
    if ($night) {
        $out .= $row('', officeDashAsset('desks/watchman/avatar.svg'), officeDashT($s, 'watchman.name'),
            officeDashT($s, 'dash.night', ['time' => officeDashSince($s, (int) $night['since'], $lang)]), $night['new'] ? 'orange' : 'green',
            officeDashNightFacts($s, $night));
    }

    // the team lead: what is left to do, what he recommends (only desks that work here, only what is open)
    $hired = officeHired();
    $care = officeReadJson(OFFICE_DATA . '/caretaker.json');
    if ($care) {
        [$todo, $advice] = officeDashCareCounts($care, $hired);
        [$mood, $state, $tone] = $todo ? ['-todo', officeDashT($s, 'dash.todo', ['n' => $todo]), 'red']
            : ($advice ? ['-advice', officeDashT($s, 'dash.advice', ['n' => $advice]), 'orange'] : ['', officeDashT($s, 'dash.all_good'), 'green']);
        // what is open goes straight to his «Noch zu tun» tile (2026-11-21, the owner: the row leads to the right place)
        $out .= $row($todo || $advice ? 'caretaker/todo' : 'caretaker', officeDashAsset("desks/caretaker/avatar$mood.svg"), officeDashT($s, 'caretaker.name'), $state, $tone);
    }

    // Mr. Backupsy: the last run and the next one
    $backup = isset($hired['backup']) ? officeReadJson(OFFICE_DATA . '/backup.json') : null;
    if (isset($byDesk['backup'])) {
        $out .= $jobRows('backup');          // at work right now: what it is doing
    } elseif ($backup) {
        if ($jobs !== null) {
            $backup['running'] = false;      // the agent says no run goes: the state file is older than the run's end
        }
        [$key, $tone, $when] = officeDashBackupState($backup);
        $state = officeDashT($s, $key) . ($when ? ' · ' . officeDashWhen($s, $when, $lang) : '');
        $schedule = (array) ($backup['schedule'] ?? []);
        $cron = (string) ($schedule['cron'] ?? $schedule['custom'] ?? '');
        $next = !empty($schedule['enabled']) && $cron !== '' ? officeDashNextDaily($cron) : null;
        $sub = empty($schedule['enabled']) ? officeDashT($s, 'dash.bk_no_schedule')
            : ($next ? officeDashT($s, 'dash.bk_next', ['when' => officeDashWhen($s, $next, $lang)]) : officeDashT($s, 'dash.bk_scheduled'));
        $sub = officeDashBackupPartner($s, $backup) ?? $sub;          // sending to a partner office right now (engine 2.27)
        $out .= $row('backup', officeDashAsset('desks/backup/avatar.svg'), officeDashT($s, 'backup.name'), $state, $tone, $sub);
    }

    // Ms. Snapshotini while none of her jobs runs: her schedules' newest snapshot and how many shares they take — from her
    // state file alone (`cover`, written by her scans), only once she has a schedule
    $snap = isset($hired['snapshot']) && !isset($byDesk['snapshot']) ? officeDashSnapshot(officeReadJson(OFFICE_DATA . '/snapshot.json')) : null;
    if ($snap) {
        $out .= $row('snapshot/covered', officeDashAsset('desks/snapshot/avatar.svg'), officeDashT($s, 'snapshot.name'),
            $snap[0] !== null ? officeDashT($s, 'snapshot.dash_newest', ['when' => officeDashWhen($s, $snap[0], $lang)]) : officeDashT($s, 'snapshot.dash_no_snap'),
            $snap[2], officeDashT($s, $snap[1][0], $snap[1][1]));
    }

    // the others at work right now: Ms. Snapshotini's plans, Jack Streamer's runs, Ms. Moverelli's run or the night run
    foreach (['snapshot', 'jack', 'moverelli'] as $desk) {
        $out .= $jobRows($desk);
    }

    // Mr. Restori: his restore or drill at work; without the agent's word only while he restores (his job file, as long as
    // the job writes its heartbeat)
    $job = isset($hired['restore']) && $jobs === null ? officeReadJson(OFFICE_DATA . '/restore-job.json') : null;
    if (isset($byDesk['restore'])) {
        $out .= $jobRows('restore');
    } elseif (officeDashRestoring($job)) {
        $out .= $row('restore', officeDashAsset('desks/restore/avatar.svg'), officeDashT($s, 'restore.name'),
            officeDashT($s, 'restore.dash_restoring', ['what' => (string) $job['what']]), 'orange');
    } elseif ($drill = officeDashDrill(isset($hired['restore']) ? officeReadJson(OFFICE_DATA . '/restore-drill.json') : null)) {
        // otherwise his drill: the last one's result (no row before the first drill)
        $out .= $row('restore/drill', officeDashAsset('desks/restore/avatar.svg'), officeDashT($s, 'restore.name'),
            officeDashT($s, $drill[0], ['when' => officeDashWhen($s, $drill[2], $lang)]), $drill[1]);
    }
    return $out;
}

/**
 * Ms. Snapshotini's line: [when her schedules' newest snapshot was made (null: none yet), the text of the shares they
 * take as [key, params], the tone] — all schedules paused first, then the plain folders nobody holds, the shares only
 * partly in a schedule, those waiting for their first snapshot, else «9 of 11 shares in a schedule». Only what the
 * owner can change is named (each share's `gap`, agent/desks/snapshot-cover.php): a share simply in no schedule is the
 * owner's choice, and one whose rest lies on a disk without snapshots is held as far as it goes (counted as such); one
 * with nothing open but a sleeping disk written to since her look (`since`) counts as held, as before that night.
 * From her state as she wrote it (its `cover` and `plans`), nothing asked; null: no schedule yet, or a state without
 * `cover` (an older agent's).
 *
 * @return array{0: ?int, 1: array{0: string, 1: array<string, mixed>}, 2: string}|null
 */
function officeDashSnapshot(?array $state): ?array
{
    $cover = is_array($state['cover'] ?? null) ? $state['cover'] : null;
    $plans = $state['plans']['plans'] ?? null;
    if ($cover === null || !is_array($plans) || !$plans || !is_array($cover['shares'] ?? null) || !$cover['shares']) {
        return null;
    }
    $yes = $all = $far = 0;
    $part = $wait = [];
    foreach ($cover['shares'] as $share) {
        if (!is_array($share) || !is_string($share['name'] ?? null)) {
            continue;
        }
        $all++;
        $held = !empty($share['since']) && empty($share['unseen']) && array_unique(array_column((array) ($share['places'] ?? []), 'state')) === ['yes'];
        if (($share['state'] ?? '') === 'yes' || $held) {
            $yes++;
        } elseif (($share['state'] ?? '') === 'part') {
            $gap = array_key_exists('gap', $share) ? $share['gap'] : 'part';
            if ($gap === 'part') {
                $part[] = $share['name'];
            } elseif ($gap === 'wait') {
                $wait[] = $share['name'];
            } elseif ($gap === null) {
                $far++;
            }
        }
    }
    $plain = [];
    foreach (is_array($cover['plain'] ?? null) ? $cover['plain'] : [] as $names) {
        foreach (is_array($names) ? $names : [] as $name) {
            if (is_string($name) && $name !== '' && !in_array($name, $plain, true)) {
                $plain[] = $name;
            }
        }
    }
    $names = static fn (array $list): string => implode(', ', array_slice($list, 0, 3)) . (count($list) > 3 ? ' …' : '');
    $paused = !array_filter($plans, static fn ($p): bool => !is_array($p) || ($p['enabled'] ?? true) !== false);
    $line = match (true) {
        $paused     => ['snapshot.dash_paused', []],
        (bool) $plain => ['snapshot.dash_plain', ['names' => $names($plain)]],
        (bool) $part  => ['snapshot.dash_part', ['names' => $names($part)]],
        (bool) $wait  => ['snapshot.dash_wait', ['names' => $names($wait)]],
        $far > 0    => ['snapshot.dash_cover_far', ['have' => $yes, 'n' => $all, 'far' => $far]],
        default     => ['snapshot.dash_cover', ['have' => $yes, 'n' => $all]],
    };
    return [is_int($cover['newest'] ?? null) && $cover['newest'] > 0 ? $cover['newest'] : null, $line, $paused ? 'orange' : 'green'];
}

/** The whole tile for Unraid's Dashboard ($mytiles in SecretaryOfficeDashboard.page) */
function officeDashTile(): string
{
    $lang = officeDashLang();
    $codes = array_column(officeLanguages(), 'code');
    $s = officeStrings($lang);
    $h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES);
    $name = officeMenuName();
    $api = '/plugins/' . OFFICE_PLUGIN . '/api.php?a=dash&lang=';
    return '<tbody id="db-sso" title="' . $h($name) . '">'
        . '<tr><td><span class="tile-header"><span class="tile-header-left">'
        . '<img class="sso-dash-logo" src="' . $h(officeDashAsset('assets/reception.svg')) . '" alt="">'
        . '<div class="section"><h3 class="tile-header-main">' . $h($name) . '</h3></div></span>'
        . '<span class="tile-header-right"><span class="tile-header-right-controls">'
        . '<a href="' . $h(officeMenuUrl(officeMenuPlace())) . '" title="' . $h(officeDashT($s, 'dash.open')) . '"><i class="fa fa-fw fa-external-link control"></i></a>'
        . '</span></span></span></td></tr>'
        . '<tr><td><div id="sso-dash" class="sso-dash">' . officeDashRows($lang) . '</div></td></tr>'
        . '</tbody>'
        . '<style>'
        . '#db-sso .sso-dash-logo{width:32px;height:32px;margin-right:8px}'
        . '#db-sso .sso-dash{display:flex;flex-direction:column}'
        . '#db-sso .sso-dash-row{display:flex;align-items:center;gap:10px;padding:6px 0;color:inherit;text-decoration:none;border-top:1px solid var(--table-border-color,rgba(128,128,128,.25))}'
        . '#db-sso .sso-dash-row:first-child{border-top:0}'
        . '#db-sso .sso-dash-row:hover .sso-dash-name{text-decoration:underline}'
        . '#db-sso .sso-dash-icon{width:26px;height:26px;flex:none}'
        . '#db-sso .sso-dash-name{display:flex;flex-direction:column;min-width:0}'
        . '#db-sso .sso-dash-name small{opacity:.7;font-size:.92em}'
        . '#db-sso .sso-dash-state{margin-left:auto;text-align:right}'
        . '</style>'
        // the office's language like the page's (core.js pickLanguage()): the one this browser chose in the office
        // (⋯ → Language), else the first of the browser's languages the office speaks, else English
        . '<script>(function(){var lang=' . json_encode($lang) . ',codes=' . json_encode($codes) . ',own=null,i,j;'
        . 'try{own=localStorage.getItem("office.lang");}catch(e){}'
        . 'if(codes.indexOf(own)<0){own=null;var t=navigator.languages&&navigator.languages.length?navigator.languages:[navigator.language||""];'
        . 'for(i=0;i<t.length&&!own;i++){var x=String(t[i]||"").toLowerCase(),m=x.split("-")[0];'
        . 'for(j=0;j<codes.length&&!own;j++){if(codes[j].toLowerCase()===x)own=codes[j];}if(!own&&codes.indexOf(m)>=0)own=m;}}'
        . 'own=own||"en";var u=' . json_encode($api) . '+encodeURIComponent(own);'
        // at once (the page's own rows come from the state files; what runs right now only the agent knows), then every
        // minute while the page is in view — every 15 s while a job runs —, and when it comes back
        . 'var next=null;function again(ms){clearTimeout(next);next=setTimeout(function(){if(!document.hidden)load();},ms);}'
        . 'function load(){fetch(u,{cache:"no-store"}).then(function(r){return r.json();}).then(function(j){var b=document.getElementById("sso-dash");'
        . 'if(b&&j&&j.ok)b.innerHTML=j.html;again(j&&j.busy?15000:60000);}).catch(function(){again(60000);});}'
        . 'load();document.addEventListener("visibilitychange",function(){if(!document.hidden)load();});})();</script>';
}
