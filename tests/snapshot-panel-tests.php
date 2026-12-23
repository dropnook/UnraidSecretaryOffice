<?php
declare(strict_types=1);

/*
 * The panel of one snapshot (agent/desks/snapshot-panel.php, round 3 of Ms. Snapshotini's page concept, 2026-12-13):
 * when a schedule's snapshot goes, what lies inside and isn't in it, the user's notes — and the page's side of it
 * (tests/snappanel.js): what it says and offers by whose the snapshot is, and that opening it asks the server nothing.
 */

/** Her state with one ZFS target tank/photos and one btrfs disk, the plan $plan on it, its snapshots taken at $made (times) */
function snapPanelState(array $plan, array $made, array $snap = []): array
{
    $p = $plan + ['id' => 'p', 'label' => 'P', 'enabled' => true, 'targets' => ['zfs:tank/photos'], 'recursive' => false, 'keep' => 3, 'max_days' => 0,
        'skip_asleep' => false, 'last_run' => $made ? max($made) : null, 'result' => 'ok'];
    $s = [];
    foreach ($made as $i => $t) {
        $name = 'uso-plan-p-' . date('Ymd-Hi', $t);
        $s[] = ($snap[$i] ?? []) + ['id' => "zfs:tank/photos@$name", 'fs' => 'zfs', 'pool' => 'tank', 'vol' => 'zfs:tank/photos', 'ds' => 'tank/photos', 'name' => $name, 't' => $t + 2,
            'guid' => (string) (100 + $i), 'holds' => [], 'clones' => [], 'mounts' => [], 'docker' => false, 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']];
    }
    return ['zfs' => ['pools' => [['name' => 'tank', 'asleep' => false]], 'volumes' => [['id' => 'zfs:tank/photos', 'pool' => 'tank', 'name' => 'tank/photos']], 'snapshots' => $s],
        'btrfs' => ['devices' => [], 'snapshots' => []],
        'plans' => ['plans' => [$p], 'runner' => ['script' => true, 'enabled' => true, 'custom' => SNAPPLAN_CRON]]];
}

/** `goes` of each snapshot, by its place in $made: [time as «Y-m-d H:i», by] or null */
function snapPanelGoes(array $state, int $now, array $rotational = []): array
{
    return array_map(fn (array $s): ?array => isset($s['goes']) ? [date('Y-m-d H:i', $s['goes']['t']), $s['goes']['by']] : null,
        snapshotGoesMark($state, $now, $rotational)['zfs']['snapshots']);
}

/**
 * `goes` is said only where it comes true: the times against a play of what really happens — her round every five minutes
 * (cronPrevious()'s rule), a snapshot per run, snapPlanDoomed() over the list — for schedules of every kind, through both
 * changes of the clock; and nothing at all where she can't know.
 */
function testSnapshotGoes(): void
{
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Zurich');
    try {
        $at = fn (string $s): int => (int) strtotime($s);

        // ---- the next time of an expression: the same as looking at every minute
        $slow = function (array $f, int $after, int $days): ?int {
            for ($t = intdiv($after, 60) * 60 + 60, $end = $after + $days * 86400; $t <= $end; $t += 60) {
                if (cronMatches($f, $t)) {
                    return $t;
                }
            }
            return null;
        };
        $bad = [];
        foreach (['0 * * * *', '*/15 * * * *', '0 3 * * *', '30 2 * * *', '0 4 * * 0', '15 5 1 * *', '0 0 13 * 5', '5,35 1-3 * * 6,7', '59 23 31 * *', '0 1 29 2 *'] as $cron) {
            $f = cronFields($cron);
            foreach (['2026-12-13 12:00', '2027-03-27 23:59:30', '2027-03-28 01:59', '2026-10-25 02:30', '2026-12-31 23:59', '2028-02-28 12:00'] as $from) {
                $want = $slow($f, $at($from), 70);
                $got = snapshotCronAfter($f, $at($from));
                if ($want !== null ? $got !== $want : $got !== null && $got <= $at($from) + 70 * 86400) {
                    $bad[] = "$cron after $from";
                }
            }
        }
        same('goes: the next time of an expression — as minute by minute, over the changes of the clock too', [], $bad);
        same('goes: … one that never comes', null, snapshotCronAfter(cronFields('0 0 31 2 *'), $at('2026-12-13 12:00')));

        // ---- the play
        $play = function (array $plan, array $made, int $now, int $days): array {
            $state = snapPanelState($plan, $made);
            $marked = snapshotGoesMark($state, $now, []);
            $p = $state['plans']['plans'][0];
            $f = cronFields($p['cron']);
            $all = $state['zfs']['snapshots'];
            $gone = [];
            $last = (int) $p['last_run'];
            $hit = null;                                     // the newest minute the expression fired at
            for ($m = intdiv($now - 40 * 86400, 60) * 60; $m <= $now; $m += 60) {
                $hit = cronMatches($f, $m) ? $m : $hit;
            }
            for ($m = intdiv($now, 60) * 60 + 60; $m <= $now + $days * 86400; $m += 60) {
                $hit = cronMatches($f, $m) ? $m : $hit;
                if ($m % SNAPPLAN_EVERY || $hit === null || $hit <= $last) {
                    continue;
                }
                $last = $run = $m + 1;                       // crond starts her line a second later
                $name = 'uso-plan-p-' . date('Ymd-Hi', $run);
                if (in_array($name, array_column($all, 'name'), true)) {
                    continue;                                // the hour that comes twice: the name is there, that run takes none
                }
                $all[] = ['id' => "zfs:tank/photos@$name", 'name' => $name, 't' => $run] + $all[0];
                $doomed = snapPlanDoomed($p, $p['targets'], $all, $run, ['uso-backup-']);
                foreach ($doomed as $id) {
                    $gone[$id] = $m;
                }
                $all = array_values(array_filter($all, fn (array $s): bool => !in_array($s['id'], $doomed, true)));
            }
            $wrong = [];
            $said = 0;
            foreach ($marked['zfs']['snapshots'] as $s) {
                $t = $s['goes']['t'] ?? null;
                $said += $t === null ? 0 : 1;
                if ($t !== null && ($gone[$s['id']] ?? null) !== $t && !($t > $now + $days * 86400 && !isset($gone[$s['id']]))) {
                    $wrong[] = $s['name'] . ': said ' . ($t ? date('Y-m-d H:i', $t) : '-') . ', went ' . (isset($gone[$s['id']]) ? date('Y-m-d H:i', $gone[$s['id']]) : '-');
                }
            }
            return [$said, $wrong];
        };
        $series = fn (string $first, int $step, int $n): array => array_map(fn (int $i): int => (int) strtotime($first) + $i * $step, range(0, $n - 1));
        foreach ([
            'every hour, keep 5'                            => [['cron' => '0 * * * *', 'keep' => 5], $series('2026-12-13 08:00', 3600, 5), '2026-12-13 12:20', 2],
            'every hour, keep 1'                            => [['cron' => '0 * * * *', 'keep' => 1], $series('2026-12-13 12:00', 3600, 1), '2026-12-13 12:20', 1],
            'fewer there than kept'                         => [['cron' => '0 * * * *', 'keep' => 24], $series('2026-12-13 08:00', 3600, 5), '2026-12-13 12:20', 2],
            'keep made smaller: more there than kept'       => [['cron' => '0 3 * * *', 'keep' => 2], $series('2026-12-09 03:00', 86400, 5), '2026-12-13 12:20', 5],
            'every 7 minutes — her round is every five'     => [['cron' => '*/7 * * * *', 'keep' => 4], $series('2026-12-13 12:00', 420, 3), '2026-12-13 12:17', 1],
            'daily, 14 days, many kept'                     => [['cron' => '0 3 * * *', 'keep' => 99, 'max_days' => 14], $series('2026-12-04 03:00', 86400, 10), '2026-12-13 12:20', 20],
            'daily, days and keep — the earlier'            => [['cron' => '0 3 * * *', 'keep' => 4, 'max_days' => 3], $series('2026-12-10 03:00', 86400, 4), '2026-12-13 12:20', 8],
            'daily, 14 days, the server off for a week'     => [['cron' => '0 3 * * *', 'keep' => 99, 'max_days' => 14], [...$series('2026-12-01 03:00', 86400, 3), ...$series('2026-12-10 03:00', 86400, 4)], '2026-12-13 12:20', 25],
            'every hour, 2 days, off for five days'         => [['cron' => '0 * * * *', 'keep' => 99, 'max_days' => 2], [...$series('2026-12-07 08:00', 3600, 5), ...$series('2026-12-13 08:00', 3600, 5)], '2026-12-13 12:20', 4],
            'weekly, 30 days'                               => [['cron' => '0 4 * * 0', 'keep' => 50, 'max_days' => 30], $series('2026-11-22 04:00', 7 * 86400, 4), '2026-12-13 12:20', 45],
            'hourly, into the hour that comes twice'        => [['cron' => '0 * * * *', 'keep' => 6], $series('2026-10-24 20:00', 3600, 4), '2026-10-24 23:20', 2],
            'hourly, in the hour that comes twice, the first time' => [['cron' => '0 * * * *', 'keep' => 3], $series('2026-10-25 00:00', 3600, 3), '2026-10-25 02:20 CEST', 1],
            '… the second time, its run done (it took none)' => [['cron' => '0 * * * *', 'keep' => 3, 'last_run' => (int) strtotime('2026-10-25 02:00 CET') + 1], $series('2026-10-25 00:00', 3600, 3), '2026-10-25 02:20 CET', 1],
            'daily at 2:30, the night without it (spring)'  => [['cron' => '30 2 * * *', 'keep' => 4], [(int) strtotime('2027-03-26 02:30'), (int) strtotime('2027-03-27 02:30')], '2027-03-27 12:00', 8],
            'daily at 3, 2 days over the spring night'      => [['cron' => '0 3 * * *', 'keep' => 9, 'max_days' => 2], [(int) strtotime('2027-03-26 03:00'), (int) strtotime('2027-03-27 03:00')], '2027-03-27 12:00', 8],
        ] as $what => [$plan, $made, $now, $days]) {
            [$said, $wrong] = $play($plan, $made, $at($now), $days);
            same("goes: $what — each goes when it is said to", [count($made), []], [$said, $wrong]);
        }

        // ---- the words behind it: what decides
        $now = $at('2026-12-13 12:20');
        $five = $series('2026-12-13 08:00', 3600, 5);
        $hourly = ['cron' => '0 * * * *', 'keep' => 5];
        same('goes: keep — by place from the newest', [['2026-12-13 13:00', 'keep'], ['2026-12-13 14:00', 'keep'], ['2026-12-13 15:00', 'keep'], ['2026-12-13 16:00', 'keep'], ['2026-12-13 17:00', 'keep']],
            snapPanelGoes(snapPanelState($hourly, $five), $now));
        same('goes: max_days — the first run that finds it older', [['2026-12-20 08:00', 'days'], ['2026-12-20 09:00', 'days']],
            array_slice(snapPanelGoes(snapPanelState(['cron' => '0 * * * *', 'keep' => 999, 'max_days' => 7], $five), $now), 0, 2));

        // a run at work: for that moment nobody knows whether it is or was missed (seen live, 2026-12-13: «15:50» for one that went at 15:45:03)
        same('goes: its run is due this minute, or was missed while the server was off — none until the next round', [array_fill(0, 5, null), array_fill(0, 5, null)],
            [snapPanelGoes(snapPanelState($hourly, $five), $at('2026-12-13 13:00:02')), snapPanelGoes(snapPanelState($hourly, $five), $at('2026-12-13 15:02'))]);
        $six = [...$five, $at('2026-12-13 13:00:01')];
        same('goes: … the run\'s snapshot is there, the schedule\'s own note of it not yet — right at once, and none for the one it is removing', [null, ['2026-12-13 14:00', 'keep'], ['2026-12-13 15:00', 'keep']],
            array_slice(snapPanelGoes(snapPanelState(['last_run' => max($five)] + $hourly, $six), $at('2026-12-13 13:00:03')), 0, 3));

        // ---- in doubt: none
        $none = array_fill(0, 5, null);
        $of = fn (array $plan, ?callable $change = null, array $rot = []): array => snapPanelGoes($change ? $change(snapPanelState($plan + $hourly, $five)) : snapPanelState($plan + $hourly, $five), $now, $rot);
        same('goes: a paused schedule — none', $none, $of(['enabled' => false]));
        same('goes: a schedule that is gone — none', $none, $of([], fn (array $s): array => array_replace_recursive($s, ['plans' => ['plans' => [['id' => 'other']]]])));
        same('goes: her line in the cron file missing — none', $none, $of([], fn (array $s): array => array_replace_recursive($s, ['plans' => ['runner' => ['enabled' => false]]])));
        same('goes: … or another time in it', $none, $of([], fn (array $s): array => array_replace_recursive($s, ['plans' => ['runner' => ['custom' => '0 * * * *']]])));
        same('goes: the place is no target any more — none', $none, $of(['targets' => ['zfs:tank/films']]));
        same('goes: … below one taken with all in it — said', 5, count(array_filter($of(['targets' => ['zfs:tank'], 'recursive' => true]))));
        same('goes: … below one taken alone — none', $none, $of(['targets' => ['zfs:tank']]));
        same('goes: the last run had problems — none', [$none, $none], [$of(['result' => 'failed']), $of(['result' => 'partly'])]);
        same('goes: passes sleeping places by, a disk that can sleep — none; an SSD — said', [$none, 5],
            [$of(['skip_asleep' => true], null, ['tank' => true]), count(array_filter($of(['skip_asleep' => true], null, ['tank' => false])))]);
        same('goes: the newest name lies ahead (the clock was set back) — none', $none, snapPanelGoes(snapPanelState($hourly, $five), $at('2026-12-13 11:00')));
        $odd = snapPanelGoes(snapPanelState($hourly, $five, [0 => ['holds' => ['x']], 1 => ['clones' => ['tank/c']], 2 => ['mounts' => [['path' => '/mnt/addons/x', 'kind' => 'fixed']]]]), $now);
        same('goes: held, with clones, mounted for good — none; the others keep their own time', [null, null, null, ['2026-12-13 16:00', 'keep'], ['2026-12-13 17:00', 'keep']], $odd);
        $foreign = snapPanelState($hourly, $five, [4 => ['src' => ['lane' => 'backup', 'by' => 'backup']], 3 => ['src' => ['lane' => 'hers', 'by' => 'made']]]);
        $got = snapPanelGoes($foreign, $now);
        same('goes: only a schedule\'s — nobody else\'s, none made by hand', [null, null], [$got[3], $got[4]]);
        $b = snapPanelState(['targets' => ['btrfs:/mnt/disk1']] + $hourly, []);
        $b['btrfs'] = ['devices' => [['mount' => '/mnt/disk1', 'scanned' => $now, 'error' => null]], 'snapshots' => array_map(fn (int $t): array => ['id' => "btrfs:$t", 'fs' => 'btrfs', 'ds' => '/mnt/disk1',
            'name' => 'uso-plan-p-' . date('Ymd-Hi', $t), 't' => $t, 'holds' => [], 'clones' => [], 'mounts' => [], 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']], $five)];
        $said = fn (array $s): int => count(array_filter(array_column(snapshotGoesMark($s, $now, [])['btrfs']['snapshots'], 'goes')));
        $unread = array_replace_recursive($b, ['btrfs' => ['devices' => [['scanned' => null]]]]);
        $broken = array_replace_recursive($b, ['btrfs' => ['devices' => [['error' => ['key' => 'command_failed']]]]]);
        $guess = array_replace_recursive($b, ['btrfs' => ['snapshots' => [['detected' => 'mount']]]]);
        same('goes: btrfs — said once the disk was read; never read, unreadable, one known from a mount only: none', [5, 0, 0, 0], array_map($said, [$b, $unread, $broken, $guess]));
    } finally {
        date_default_timezone_set($zone);
    }
}

/**
 * A recursive schedule over many datasets: its runs are walked once, not per dataset (the review of 2026-12-13: keep 365 on
 * 100 datasets took 1.4 s of every scan) — and each dataset is told what it would be told alone.
 */
function testSnapshotGoesMany(): void
{
    $zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Zurich');
    try {
        $now = (int) strtotime('2026-12-13 12:20');
        $made = array_map(fn (int $i): int => (int) strtotime("2026-12-13 03:00 -$i days"), range(0, 19));
        foreach ([365, 1000] as $keep) {
            $one = snapPanelState(['cron' => '0 3 * * *', 'keep' => $keep, 'max_days' => 400, 'targets' => ['zfs:tank'], 'recursive' => true], $made);
            $many = $one;
            $many['zfs']['snapshots'] = [];
            for ($d = 0; $d < 100; $d++) {
                foreach ($one['zfs']['snapshots'] as $s) {
                    $many['zfs']['snapshots'][] = ['ds' => "tank/d$d", 'id' => "zfs:tank/d$d@{$s['name']}"] + $s;
                }
            }
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $t = hrtime(true);
                $got = snapPanelGoes($many, $now);
                $best = min($best, (hrtime(true) - $t) / 1e6);
            }
            same("goes: 100 datasets, keep $keep — each is told what it would be alone", array_merge(...array_fill(0, 100, snapPanelGoes($one, $now))), $got);
            check("goes: … 2000 snapshots in under 300 ms (keep $keep)", $best < 300, round($best) . ' ms');
        }
    } finally {
        date_default_timezone_set($zone);
    }
}

/**
 * Another snapshot under the same name (a script's `@latest`, destroyed and made anew): what the page meant for the one it
 * showed — by `seen`, its guid or a btrfs one's creation time — is never done to that. Nothing sent: by the name, as before.
 */
function testSnapshotOther(): void
{
    $btrfs = fn (int $t, array $x = []): array => $x + ['id' => 'btrfs:/mnt/disk1/s/a', 'fs' => 'btrfs', 't' => $t];
    same('other: btrfs — by its creation time; one not read yet (on either side) is taken by its name', [false, true, false, false],
        [snapshotIsOther($btrfs(7000), ['btrfs:/mnt/disk1/s/a' => '7000']), snapshotIsOther($btrfs(8000), ['btrfs:/mnt/disk1/s/a' => '7000']),
         snapshotIsOther($btrfs(0, ['detected' => 'mount']), ['btrfs:/mnt/disk1/s/a' => '7000']), snapshotIsOther($btrfs(8000), [])]);
    if (testsOffLinux('other: the actions')) {
        return;
    }
    $fx = snapLanesFixture('other');
    $kept = @file_get_contents(deskFile('snapshot'));        // her state file: put back at the end
    try {
        $id = 'zfs:tank/photos@latest';
        $two = 'zfs:tank/photos@uso-plan-hourly-20261212-1200';
        $three = 'zfs:tank/photos@uso-plan-hourly-20261212-1300';
        $ask = function (string $action, array $r): string {
            try {
                $a = desks()['snapshot']['actions'][$action]($r + ['wake' => false, 'unmount' => false]);
                return ($a['failures'] ?? []) ? implode(',', array_column($a['failures'], 'key')) : 'ok';
            } catch (Problem $p) {
                return $p->key;
            }
        };
        $fx['set']([substr($id, 4) => '21', substr($two, 4) => '31', substr($three, 4) => '32']);
        snapshotMadeNote([$id], snapshotScan(false));       // hers: so a rename is offered at all
        $seen = [$id => '21'];
        // the script's next round: the same name, another snapshot (hers as well — only the guid tells)
        $fx['set']([substr($id, 4) => '22', substr($two, 4) => '31', substr($three, 4) => '32']);
        snapshotMadeNote([$id], snapshotScan(false));
        $fx['calls']();
        $all = fn (array $s): array => [$ask('note', ['id' => $id, 'text' => 'x'] + $s), $ask('hold', ['id' => $id] + $s), $ask('release', ['id' => $id] + $s), $ask('rename', ['id' => $id, 'name' => 'new'] + $s),
            $ask('unmount', ['id' => $id] + $s), $ask('delete', ['ids' => [$id]] + $s), $ask('free_mounts', ['ids' => [$id]] + $s)];
        same('other: note, hold, release, rename, unmount, delete, free and delete — all refused', array_fill(0, 7, 'snapshot_other'), $all(['seen' => $seen]));
        same('other: … nothing ran, nothing was written, it is still there', [[], null, 3], [$fx['calls'](), snapshotIndex(snapshotKept() ?? [])[$id]['note'] ?? null, count($fx['names']())]);
        same('other: something else than an identity — bad_request', array_fill(0, 4, 'bad_request'),
            array_map(fn (mixed $s): string => $ask('hold', ['id' => $id, 'seen' => $s]), ['21', [$id => 21], [$id => 'x'], [$id => ['21']]]));

        // several: the one that is another stays, the rest goes — asked again in the job, not only when it was handed over
        $GLOBALS['snapshotBulkLaunch'] = function (): void {
        };
        same('other: several — handed over', 'ok', $ask('bulk_delete', ['ids' => [$two, $three], 'seen' => [$two => '31', $three => '32']]));
        $fx['set']([substr($id, 4) => '22', substr($two, 4) => '31', substr($three, 4) => '99']);
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => fn (): bool => true]);
        $b = snapshotBulkPublic();
        same('other: … made anew before the job came to it: that one stays and is said, the other goes', ['done', 1, [['key' => 'snapshot_other', 'params' => ['name' => substr($three, 4)]]], [substr($id, 4), substr($three, 4)]],
            [$b['state'], $b['deleted'], $b['failures'], $fx['names']()]);
        snapshotBulkClear();

        // the right one, and an older page that sends none (hold and rename would reach the server's own zfs here)
        same('other: the one the page showed — goes through', ['ok', 'ok', [substr($id, 4)]], [$ask('note', ['id' => $id, 'text' => 'x', 'seen' => [$id => '22']]), $ask('delete', ['ids' => [$three], 'seen' => [$three => '99']]), $fx['names']()]);
        same('other: an older page sends nothing — by the name, as before', ['ok', 'ok', []], [$ask('note', ['id' => $id, 'text' => 'y']), $ask('delete', ['ids' => [$id]]), $fx['names']()]);
    } finally {
        $kept === false ? @unlink(deskFile('snapshot')) : writeAtomic(deskFile('snapshot'), $kept);
        @unlink(RUN_DIR . '/snapshot-notes.lock');
        $fx['done']();
    }
}

/** What lies inside and isn't in it: ZFS by the datasets' creation and a snapshot of the same name, btrfs by generations */
function testSnapshotWithout(): void
{
    $v = fn (string $name, ?int $born): array => ['id' => "zfs:$name", 'name' => $name, 'born' => $born];
    $z = fn (string $ds, string $name, int $t, string $lane = 'hers'): array => ['id' => "zfs:$ds@$name", 'fs' => 'zfs', 'ds' => $ds, 'name' => $name, 't' => $t, 'src' => ['lane' => $lane]];
    $mark = function (array $volumes, array $snaps): array {
        $out = [];
        foreach (snapshotWithoutMark(['zfs' => ['volumes' => $volumes, 'snapshots' => $snaps]])['zfs']['snapshots'] as $s) {
            $out[substr($s['id'], 4)] = isset($s['without']) ? [$s['without']['n'], $s['without']['names']] : null;
        }
        return $out;
    };
    $tank = [$v('tank', 10), $v('tank/app', 20), $v('tank/app/db', 30), $v('tank/photos', 500), $v('tank/old', null)];
    same('without: the datasets inside that were there and have no snapshot of that name', ['tank@a' => [2, ['app', 'app/db']]], $mark($tank, [$z('tank', 'a', 100)]));
    same('without: … with a snapshot of the same name on one of them (taken with it) — only the other', [1, ['app/db']], $mark($tank, [$z('tank', 'a', 100), $z('tank/app', 'a', 100)])['tank@a']);
    same('without: … everything taken with it — nothing to say', null, $mark($tank, [$z('tank', 'a', 100), $z('tank/app', 'a', 100), $z('tank/app/db', 'a', 100)])['tank@a']);
    same('without: one made before any was there — nothing to say', null, $mark($tank, [$z('tank', 'a', 15)])['tank@a']);
    same('without: a dataset with nothing inside — nothing', null, $mark($tank, [$z('tank/photos', 'a', 900)])['tank/photos@a']);
    same('without: a name that only begins alike is not inside', null, $mark([$v('tank/app', 1), $v('tank/app2', 1)], [$z('tank/app', 'a', 100)])['tank/app@a']);
    same('without: an older agent\'s list without «creation» — nothing claimed', null, $mark([$v('tank', null), $v('tank/app', null)], [$z('tank', 'a', 100)])['tank@a']);
    same('without: three names at most, the number whole', [5, ['a', 'b', 'c']], $mark([$v('t', 1), ...array_map(fn (string $n): array => $v("t/$n", 1), ['a', 'b', 'c', 'd', 'e'])], [$z('t', 'x', 9)])['t@x']);
    same('without: nothing said about Mr. Backupsy\'s and a partner\'s', [null, null], array_values($mark($tank, [$z('tank', 'a', 100, 'backup'), $z('tank', 'b', 100, 'partner')])));

    // ---- btrfs: the list as `btrfs subvolume list -c` prints it
    $all = "ID 256 gen 900 cgen 12 top level 5 path Films\nID 257 gen 901 cgen 20 top level 5 path domains/Win11\nID 258 gen 902 cgen 30 top level 257 path domains/Win11/inner\n"
        . "ID 259 gen 903 cgen 400 top level 5 path domains/New VM\nID 300 gen 50 cgen 50 top level 5 path .btrfs-snap/uso-plan-p-20261213-0300\nID 301 gen 60 cgen 60 top level 5 path kept-ro\n";
    $ro = "ID 300 gen 50 cgen 50 top level 5 path .btrfs-snap/uso-plan-p-20261213-0300\nID 301 gen 60 cgen 60 top level 5 path kept-ro\n";
    same('without: btrfs — the subvolumes by path with the generation each came with; none inside a named one, no read-only, none under a dot',
        ['Films' => 12, 'domains/New VM' => 400, 'domains/Win11' => 20], snapshotBtrfsSubsAt($all, $ro));
    $plain = (string) preg_replace('/ cgen \d+/', '', $all);
    same('without: … a list without «cgen» — the paths, no generation', ['Films' => null, 'domains/New VM' => null, 'domains/Win11' => null], snapshotBtrfsSubsAt($plain, (string) preg_replace('/ cgen \d+/', '', $ro)));
    same('without: … the share\'s view of it stays what it was', ['Films' => ['n' => 1, 'names' => ['']], 'domains' => ['n' => 2, 'names' => ['New VM', 'Win11']]], snapshotBtrfsSubs($all, $ro));
    $b = function (?int $cgen, string $lane = 'hers', ?array $subs = null) use ($all, $ro): ?array {
        $s = ['devices' => [['mount' => '/mnt/disk1', 'subs_at' => $subs ?? snapshotBtrfsSubsAt($all, $ro)]], 'snapshots' => [['id' => 'btrfs:x', 'fs' => 'btrfs', 'ds' => '/mnt/disk1', 'name' => 'x', 't' => 1, 'cgen' => $cgen, 'src' => ['lane' => $lane]]]];
        return snapshotWithoutMark(['btrfs' => $s])['btrfs']['snapshots'][0]['without'] ?? null;
    };
    same('without: btrfs — what was there before it', ['n' => 2, 'names' => ['Films', 'domains/Win11']], $b(50));
    same('without: btrfs — one made before any of them, one whose generation isn\'t known, another tool\'s, a disk never read', [null, null, null, null], [$b(5), $b(null), $b(50, 'unknown'), $b(50, 'hers', [])]);
}

/**
 * The notes: one line of the user's own words, by guid (ZFS) or path and time (btrfs), in her own file; they outlive a look
 * and a rename, go with their snapshot — never because a place sleeps or can't be read — and writing one runs no command.
 */
function testSnapshotNotes(): void
{
    same('note: one line, no control and no turning characters, trimmed', ['before the update', 'a b c', 'abc', ''],
        array_map('snapshotNoteText', ["  before the\tupdate\n", "a\r\nb\u{2028}c", "a\u{202E}b\u{2066}c", " \n\u{200F} "]));
    same('note: at most ' . SNAPSHOT_NOTE_LEN . ' characters, not bytes', [SNAPSHOT_NOTE_LEN, true], [mb_strlen(snapshotNoteText(str_repeat('ä', 500)), 'UTF-8'), mb_check_encoding(snapshotNoteText(str_repeat('ä', 500)), 'UTF-8')]);
    same('note: markup stays text (the page never reads it as HTML)', '<b>x</b>', snapshotNoteText('<b>x</b>'));
    if (testsOffLinux('note: her file')) {
        return;
    }
    $problem = function (callable $f): string {
        try {
            $f();
            return 'went through';
        } catch (Problem $e) {
            return $e->key;
        }
    };
    $fx = snapLanesFixture('notes');
    $tmp = $fx['tmp'];
    $file = "$tmp/record/notes.json";
    $kept = @file_get_contents(deskFile('snapshot'));        // her state file: put back at the end
    try {
        $a = 'tank/photos@uso-plan-hourly-20261212-1200';
        $mine = 'tank/photos@before-update';
        $his = 'tank/photos@uso-backup-20261212-0300';
        $fx['set']([$a => '11', $mine => '12', $his => '13']);
        snapshotScan(false);
        $note = fn (string $full): ?string => snapshotIndex(snapshotKept() ?? [])["zfs:$full"]['note'] ?? null;
        $read = fn (): array => (array) json_decode((string) file_get_contents($file), true);
        @unlink("$tmp/calls.log");
        $r = snapshotNote("zfs:$mine", " before the\nPaperless update ");
        same('note: kept, in her state and in the answer', ['before the Paperless update', 'before the Paperless update'], [$note($mine), snapshotIndex($r['state'])["zfs:$mine"]['note'] ?? null]);
        same('note: … and no command ran for it', [], @file("$tmp/calls.log") ?: []);
        same('note: … by guid, root\'s own file', [['12'], ['tank'], 0600], [array_map('strval', array_keys($read()['zfs'] ?? [])), $read()['zfs']['12']['pools'] ?? null, fileperms($file) & 0777]);
        snapshotScan(false);
        same('note: outlives a look', 'before the Paperless update', $note($mine));

        // a rename: the guid stays (the stand-in's list says what zfs rename does)
        $new = 'tank/photos@before-paperless-3';
        $fx['set']([$a => '11', $new => '12', $his => '13']);
        snapshotScan(false);
        same('note: outlives a rename', 'before the Paperless update', $note($new));

        // what she doesn't know in the file stays
        $j = $read();
        $j['later'] = ['x' => 1];
        $j['zfs']['12']['colour'] = 'red';
        writeAtomic($file, jsonEncode($j), 0600, 0, 0);
        snapshotNote("zfs:$new", 'went well');
        same('note: keys of a newer version stay in the file', [['x' => 1], 'red', 'went well'], [$read()['later'] ?? null, $read()['zfs']['12']['colour'] ?? null, $read()['zfs']['12']['text'] ?? null]);

        // a sleeping pool keeps its notes, whatever her list says
        $old = function () use ($file, $read): void {          // written before the next look begins
            $j = $read();
            foreach ($j['zfs'] as &$e) {
                $e['at'] -= 100;
            }
            writeAtomic($file, jsonEncode($j), 0600, 0, 0);
        };
        $old();
        file_put_contents("$tmp/disks.ini", "[\"tank\"]\nname=\"tank\"\ntype=\"Cache\"\nfsType=\"zfs\"\nspundown=\"1\"\nrotational=\"1\"\n");
        $fx['set']([$a => '11']);
        snapshotScan(false);
        same('note: … a sleeping pool isn\'t listed — its notes stay', ['12'], array_map('strval', array_keys($read()['zfs'] ?? [])));
        snapshotNotesSweep(['zfs' => ['pools' => [['name' => 'tank', 'asleep' => true]], 'snapshots' => []]], time());
        same('note: … also with no list of it at all (her state began anew while it slept)', ['12'], array_map('strval', array_keys($read()['zfs'] ?? [])));
        snapshotNotesSweep(['zfs' => ['pools' => [['name' => 'vault', 'asleep' => false]], 'snapshots' => []]], time());
        same('note: … a pool that isn\'t there — its notes stay', ['12'], array_map('strval', array_keys($read()['zfs'] ?? [])));
        file_put_contents("$tmp/disks.ini", "[\"tank\"]\nname=\"tank\"\ntype=\"Cache\"\nfsType=\"zfs\"\nspundown=\"0\"\n");
        $GLOBALS['snapshot'] = null;
        snapshotScan(false);
        same('note: the snapshot is gone — its note with it; the file\'s other keys stay', [[], ['x' => 1]], [$read()['zfs'] ?? null, $read()['later'] ?? null]);
        // one written while a look was on its way: that look doesn't know the snapshot yet
        $fx['set']([$a => '11', $new => '12', $his => '13']);
        snapshotScan(false);
        snapshotNote("zfs:$a", 'fresh');
        snapshotNotesSweep(['zfs' => ['pools' => [['name' => 'tank', 'asleep' => false]], 'snapshots' => []]], time() - 5);
        same('note: one written after a look began isn\'t swept by it', ['11'], array_map('strval', array_keys($read()['zfs'] ?? [])));
        snapshotNote("zfs:$a", '  ');
        same('note: an empty text takes it away', [null, []], [$note($a), $read()['zfs'] ?? null]);

        $GLOBALS['snapshot'] = null;
        snapshotNote("zfs:$a", 'stays');
        $act = fn (array $r): string => $problem(fn () => desks()['snapshot']['actions']['note']($r));
        same('note: a request without the text (or with none) is an error, never a deletion', ['missing_field', 'missing_field', 'stays'],
            [$act(['id' => "zfs:$a"]), $act(['id' => "zfs:$a", 'text' => null]), $note($a)]);
        same('note: … an empty text that was sent takes it away', ['went through', null], [$act(['id' => "zfs:$a", 'text' => '']), $note($a)]);

        // ---- a copy sent elsewhere: the same guid, the same note — it goes with the last of them
        $z = fn (string ...$pools): array => array_map(fn (string $p): array => ['id' => "zfs:$p/photos@before", 'fs' => 'zfs', 'pool' => $p, 'ds' => "$p/photos", 'name' => 'before', 'guid' => '77', 'src' => ['lane' => 'tool']], $pools);
        $look = function (array $there, array $listed, array $asleep = []) use ($z): void {
            snapshotNotesSweep(['zfs' => ['pools' => array_map(fn (string $p): array => ['name' => $p, 'asleep' => in_array($p, $asleep, true)], $listed), 'snapshots' => $z(...$there)]], time() + 60);
        };
        $left = fn (): bool => isset($read()['zfs']['77']);
        foreach (['the original' => ['tank', 'vault'], 'the copy' => ['vault', 'tank']] as $what => [$on, $other]) {
            $GLOBALS['snapshot'] = ['time' => time() + 60, 'zfs' => ['pools' => [], 'snapshots' => $z('tank', 'vault')], 'btrfs' => ['snapshots' => []]];
            snapshotNote("zfs:$on/photos@before", 'both');
            $look([], [$on]);                               // $other exported, the noted one deleted
            $kept1 = $left();
            $look([$other], [$on, $other]);                 // … and back
            $kept2 = $left();
            $look([], [$on, $other], [$other]);             // asleep: no word on it
            $kept3 = $left();
            $look([], [$on, $other]);
            same("note: written on $what, the other one's pool away, that one deleted — it stays for the other, and goes with that", [true, true, true, false], [$kept1, $kept2, $kept3, $left()]);
        }
        $GLOBALS['snapshot'] = ['time' => time() + 60, 'zfs' => ['pools' => [], 'snapshots' => $z('tank')], 'btrfs' => ['snapshots' => []]];
        snapshotNote('zfs:tank/photos@before', 'alone');
        $look(['tank', 'vault'], ['tank', 'vault']);        // sent after the note was written: a look finds the copy
        $look([], ['tank']);
        same('note: … a copy made later counts too', true, $left());
        $look([], ['tank', 'vault']);
        same('note: … gone from both — gone', false, $left());
        $GLOBALS['snapshot'] = null;
        snapshotScan(false);

        // ---- not on everything
        same('note: Mr. Backupsy\'s — refused', 'engine_owns', $problem(fn () => snapshotNote("zfs:$his", 'x')));
        same('note: one that isn\'t there — said', 'snapshot_gone', $problem(fn () => snapshotNote('zfs:tank/photos@nope', 'x')));
        $st = snapshotKept();
        $st['vm']['snapshots'] = [['id' => 'vm:HA/x', 'fs' => 'vm', 'name' => 'x', 'ds' => 'HA', 'src' => ['lane' => 'vm']]];
        $st['zfs']['snapshots'][] = ['id' => 'zfs:tank/l@1', 'fs' => 'zfs', 'docker' => true, 'guid' => '9', 'name' => '1', 'ds' => 'tank/l', 'pool' => 'tank', 'src' => ['lane' => 'docker']];
        $st['zfs']['snapshots'][] = ['id' => 'zfs:tank/p@1', 'fs' => 'zfs', 'guid' => '8', 'name' => '1', 'ds' => 'tank/p', 'pool' => 'tank', 'partner' => ['id' => 'a', 'name' => 'V', 'gone' => false], 'src' => ['lane' => 'partner']];
        $GLOBALS['snapshot'] = $st;
        $refused = array_map(fn (string $id): string => $problem(fn () => snapshotNote($id, 'x')), ['vm:HA/x', 'zfs:tank/l@1', 'zfs:tank/p@1']);
        check('note: a VM\'s, Docker\'s, a partner\'s — refused', !in_array('went through', $refused, true), json_encode($refused));
        $GLOBALS['snapshot'] = null;
        snapshotScan(false);

        // ---- a file she can't trust or doesn't know is left alone
        writeAtomic($file, '{"v":2,"zfs":{"11":{"words":["new"]}}}', 0600, 0, 0);
        same('note: a later version\'s file — not read, not written over', [null, 'note_failed', '{"v":2,"zfs":{"11":{"words":["new"]}}}'],
            [snapshotNotesRead(), $problem(fn () => snapshotNote("zfs:$a", 'x')), file_get_contents($file)]);
        unlink($file);
        // Unraid's «New Permissions»: all of appdata nobody's and open
        $open = function () use ($file): void {
            foreach ([dirname($file) => 0777, $file => 0666] as $f => $mode) {
                chmod($f, $mode);
                chown($f, 99);
                chgrp($f, 100);
            }
            clearstatcache();
        };
        $own = function () use ($file): array {
            clearstatcache();
            return [fileowner($file), filegroup($file), fileperms($file) & 0777, fileowner(dirname($file)), fileperms(dirname($file)) & 0777];
        };
        snapshotNote("zfs:$a", 'mine');
        $open();
        snapshotScan(false);
        same('note: after «New Permissions» — still there at the next look, the file hers alone again', ['mine', [0, 0, 0600, 0, 0700]], [$note($a), $own()]);
        $open();
        same('note: … and one is saved as ever', ['went through', 'new words', [0, 0, 0600, 0, 0700]], [$problem(fn () => snapshotNote("zfs:$a", 'new words')), $note($a), $own()]);
        writeAtomic($file, jsonEncode(['v' => 1, 'zfs' => ['11' => ['pools' => ['tank'], 'text' => "x\u{202E}\n" . str_repeat('y', 5000), 'at' => 1]]]), 0666, 99, 100);
        $GLOBALS['snapshot'] = null;
        snapshotScan(false);
        same('note: … what somebody wrote into it meanwhile is cut like any other', 'x ' . str_repeat('y', SNAPSHOT_NOTE_LEN - 2), $note($a));
        unlink($file);
        file_put_contents("$tmp/elsewhere", '{"v":1}');
        chown("$tmp/elsewhere", 99);
        symlink("$tmp/elsewhere", $file);
        same('note: … never through a link: nothing read, nothing changed where it points', [null, 99], [snapshotNotesRead(), fileowner("$tmp/elsewhere")]);
        unlink($file);
        link("$tmp/elsewhere", $file);
        clearstatcache();
        same('note: … nor for a file with a second name', [null, 99], [snapshotNotesRead(), fileowner("$tmp/elsewhere")]);
        unlink($file);

        // ---- the cap
        $many = [];
        for ($i = 0; $i < SNAPSHOT_NOTES_MAX; $i++) {
            $many[(string) (1000 + $i)] = ['pools' => ['vault'], 'text' => 'x', 'at' => 1];
        }
        writeAtomic($file, jsonEncode(['v' => 1, 'zfs' => (object) $many]), 0600, 0, 0);
        same('note: the file is full — said, nothing lost', ['note_failed', SNAPSHOT_NOTES_MAX], [$problem(fn () => snapshotNote("zfs:$a", 'x')), count($read()['zfs'])]);
        unlink($file);

        // ---- btrfs: path and creation time
        $dir = "$tmp/disk1/.btrfs-snap";
        mkdir("$dir/before", 0700, true);
        $b = fn (string $name, int $t, array $x = []): array => $x + ['id' => "btrfs:$dir/$name", 'fs' => 'btrfs', 'pool' => 'disk1', 'ds' => "$tmp/disk1", 'name' => $name, 'path' => "$dir/$name", 't' => $t,
            'holds' => [], 'clones' => [], 'mounts' => [], 'docker' => false, 'src' => ['lane' => 'hers', 'by' => 'made']];
        $disk = fn (array $snaps, array $d = []): array => ['zfs' => ['pools' => [], 'snapshots' => []], 'btrfs' => ['devices' => [$d + ['mount' => "$tmp/disk1", 'scanned' => time() + 5, 'error' => null]], 'snapshots' => $snaps]];
        $of = fn (array $state): ?string => snapshotNotesMark($state)['btrfs']['snapshots'][0]['note'] ?? null;
        $GLOBALS['snapshot'] = ['time' => time() + 60] + $disk([$b('before', 7000)]);
        snapshotNote("btrfs:$dir/before", 'old firmware');
        same('note: btrfs — by path and creation time; a folder of that name made later is another one', ['old firmware', null], [$of($disk([$b('before', 7000)])), $of($disk([$b('before', 8000)]))]);
        same('note: btrfs — her rename takes it along', [true, true, 'old firmware', ["$dir/firmware-9"]],
            [snapshotNoteRename("$dir/before", "$dir/firmware-9"), is_dir("$dir/firmware-9"), $of($disk([$b('firmware-9', 7000)])), array_keys($read()['btrfs'])]);
        $later = time() + 4;
        snapshotNotesSweep($disk([], ['scanned' => $later - 100]), $later);
        snapshotNotesSweep($disk([], ['error' => ['key' => 'command_failed']]), $later);
        same('note: btrfs — a disk not read in this look, or unreadable: it stays', 1, count($read()['btrfs']));
        snapshotNotesSweep($disk([]), $later);
        same('note: btrfs — read, and the snapshot isn\'t there: gone', [], $read()['btrfs']);
        $GLOBALS['snapshot'] = ['time' => time() + 60] + $disk([$b('firmware-9', 0, ['detected' => 'mount'])]);
        snapshotNote("btrfs:$dir/firmware-9", 'seen on a mount');
        $first = $read()['btrfs']["$dir/firmware-9"]['t'] ?? null;
        snapshotNotesSweep($disk([$b('firmware-9', 7000)]), $later);
        same('note: btrfs — written before the disk was read: takes on the time read now', [0, 7000, 'seen on a mount'], [$first, $read()['btrfs']["$dir/firmware-9"]['t'] ?? null, $of($disk([$b('firmware-9', 7000)]))]);
    } finally {
        $kept === false ? @unlink(deskFile('snapshot')) : writeAtomic(deskFile('snapshot'), $kept);
        @unlink(RUN_DIR . '/snapshot-notes.lock');
        $fx['done']();
    }
}

/** Her scan puts the three on the snapshots: the datasets' `creation` is asked for, the note's action is listed */
function testSnapshotPanelScan(): void
{
    if (testsOffLinux('panel: her scan')) {
        return;
    }
    $fx = snapLanesFixture('panel');
    $tmp = $fx['tmp'];
    try {
        $ds = (string) file_get_contents("$tmp/zfs-ds.txt");
        file_put_contents("$tmp/zfs-ds.txt", preg_replace('/$/m', "\t1600000000\t5242880", trim($ds)) . "\n");
        $fx['set'](['tank@by-hand' => '21', 'tank/photos@uso-plan-hourly-20261212-1200' => '22']);
        $s = snapshotIndex(snapshotScan(false));
        same('panel: a pool\'s snapshot alone — without the three datasets in it', ['n' => 3, 'names' => ['photos', 'films', 'appdata']], $s['zfs:tank@by-hand']['without'] ?? null);
        same('panel: what is new in a dataset since its newest snapshot comes with it (the time axis says it)', 5242880, array_column($GLOBALS['snapshot']['zfs']['volumes'] ?? [], 'written', 'name')['tank/photos'] ?? null);
        $asked = array_values(array_filter(array_map(fn ($l) => implode(' ', (array) json_decode($l, true)), file("$tmp/calls.log")), fn ($c) => str_contains($c, 'filesystem,volume')));
        check('panel: … zfs is asked for «creation» and «written» in the list it makes anyway, no command more', count($asked) === 1 && str_contains($asked[0], ',mountpoint,creation,written'), json_encode($asked));
    } finally {
        $fx['done']();
    }
}

/**
 * The page (tests/snappanel.js: desk.js under node with her real texts): the panel's lines and buttons by whose it is, the
 * strip's marks, and that opening one — row or mark — posts nothing and asks for no new look.
 */
function testSnapshotPanelPage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('panel: node is missing here - the page\'s side skipped', true);
        return;
    }
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(OFFICE_DIR . '/tests/snappanel.js') . ' ' . escapeshellarg(OFFICE_WEB . '/desks/snapshot/desk.js')
            . ' ' . escapeshellarg(OFFICE_WEB . "/desks/snapshot/lang/$l.json") . " $l 2>&1");
        $j = json_decode(trim($raw), true);
        check("panel: the page's side ran in $l (tests/snappanel.js)", is_array($j) && ($j['pass'] ?? 0) >= 30, substr($raw, 0, 600));
        foreach ((array) ($j['fail'] ?? []) as $f) {
            check("panel (page, $l): " . (string) ($f[0] ?? '?'), false, 'got ' . json_encode($f[1] ?? null, JSON_UNESCAPED_UNICODE) . ', expected ' . json_encode($f[2] ?? null, JSON_UNESCAPED_UNICODE));
        }
    }
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/snapshot/desk.js');
    same('panel: the properties dialog and its texts are gone', [0, 0], [substr_count($js, 'properties('), preg_match_all("/T\\('(p|kind)\\./", $js)]);
}
