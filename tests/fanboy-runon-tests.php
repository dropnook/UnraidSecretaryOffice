<?php
declare(strict_types=1);

/*
 * Fanboy, 2026-12-11 (the owner's decisions): the run-on («Nachlauf») before the fans stop, per zone; disks attached over
 * USB named as probably external. Required by tests/run.php; the tests are in its part `fanboy`. The fake board and its
 * helpers: tests/fanboy-control-tests.php (fanboyT() … fanboyTEnd()).
 */

/**
 * 2026-12-11 (the owner's decision, a user's idea): the run-on («Nachlauf») of one zone on the fake board — the disk zone
 * with a curve asking 0 % up to 40 °C (47 °C: 76 %), its fan allowed to stand (measured: it stops and starts again).
 * $steps: [[parity, disk1, disk2] °C (null: asleep) or null (as before), seconds]; after each: the zone's level, the
 * disk fan's output value, the status' seconds left of a run-on. disks.ini is read at 1000, 1010, 1020 … (every 10 s):
 * each step of whole tens is seen at its first round.
 */
/** The fake board's settings for the run-on: the disk zone's curve (0 % up to 40 °C), its fan allowed to stand ($stand) or not (its floor) */
function fanboyRunonSettings(int $runon, string $react = 'quick', ?array $curve = null, bool $stand = true): array
{
    $s = fanboyTSettings();
    if ($stand) {
        $s['fans'][fanboyTId(4)]['off_ok'] = true;
        $s['fans'][fanboyTId(4)]['measured'] += ['stops' => true, 'floor_rpm' => null, 'start_from_stop' => 30, 'kick_start' => null, 'stops_safe' => true];
    }
    $s['zones'][0]['target'] = ['points' => $curve ?? [[30, 0], [40, 0], [45, 60], [50, 100]]];
    $s['zones'][0]['react'] = $react;
    if ($runon > 0) {
        $s['zones'][0]['runon'] = $runon;
    }
    return $s;
}

function fanboyRunonTrace(string $name, int $runon, string $react, array $steps, ?array $curve = null, bool $stand = true): array
{
    $t = fanboyT("runon-$name");
    try {
        $s = fanboyRunonSettings($runon, $react, $curve, $stand);
        fanboyTStore($s);
        $spec = fanboyTSpec();
        fanboyTSettle($t, $spec);
        fanboyBeat();
        $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
        $now = 1000.0;
        $out = [];
        foreach ($steps as [$temps, $secs]) {
            if ($temps !== null) {
                fanboyTDisks($t, ...$temps);
            }
            fanboyTRounds($c, $now, $t, $spec, (int) round($secs / FANBOY_ROUND));
            $st = fanboyStatus($c)['zones'][0] ?? [];
            $out[] = ['cur' => round((float) $c['zones']['disks']['cur'], 1), 'value' => fanboyTOut($t, 4)[0],
                      'left' => array_key_exists('runon_left', $st) ? $st['runon_left'] : 'no key'];
        }
        fanboyLetGo($c, 'end');
        return $out;
    } finally {
        fanboyTEnd();
    }
}

/**
 * 2026-12-11 (the owner, corrected twice the same day): the run-on («Nachlauf»), per zone under «Wie er reagiert» — off by
 * default. It slows nothing down: Langsam/Schnell exactly as before until the moment a fan would stop by the settings;
 * then, instead of stopping, it keeps turning at its last level (at least its floor) for N minutes, then stops. A rise
 * meanwhile ends it at once (normal control; a later stop starts a new one). A curve starting above 0 or a fan with a
 * floor never stops: no run-on. The status says the seconds left. (Schnell from 76 %: 3 % a round from the first look at
 * the sleeping disks at 1020 — at 1068 1 % (the fan at its floor 30 %, 77), at 1070 0 %: the stop.)
 */
function testFanboyRunonControl(): void
{
    $warm = [[35, null, 47], 20];        // 47 °C: 76 % — Schnell up at once, Langsam too from nothing (the first round)
    $sleep = [[null, null, null], 20];   // every disk asleep: the curve says 0 % — the fan would stand once the zone is there
    $off = fanboyRunonTrace('off', 0, 'quick', [$warm, $sleep, [null, 100]]);
    $on = fanboyRunonTrace('on', 5, 'quick', [$warm, $sleep, [null, 100], [null, 220], [null, 20]]);
    same('fanboy run-on: off (the default) — as before: every disk asleep, Schnell 3 % a round (after 18 s: 46 %), the fan stands once the zone is at 0; the status says no run-on',
        [['cur' => 76.0, 'value' => 194, 'left' => null], ['cur' => 46.0, 'value' => 117, 'left' => null], ['cur' => 0.0, 'value' => 0, 'left' => null]], $off);
    same('fanboy run-on: 5 minutes — nothing changes before the stop (46 % after 18 s); at the stop the fan keeps turning at its last level (its floor 30 %, 77) for 5 minutes (left 232 s, then 12 s), the zone at 0 as before; then it stands',
        [['cur' => 76.0, 'value' => 194, 'left' => null], ['cur' => 46.0, 'value' => 117, 'left' => null], ['cur' => 0.0, 'value' => 77, 'left' => 232],
         ['cur' => 0.0, 'value' => 77, 'left' => 12], ['cur' => 0.0, 'value' => 0, 'left' => null]], $on);

    // nothing slowed down: Langsam on its way down (not at the stop yet) — the same levels and values, ticked or not
    $slow = [$warm, $sleep, [null, 100]];
    same('fanboy run-on: Langsam on its way down (76 % held 30 s, then 1 % a round: 31 % after 118 s) — the same with and without, no run-on before the stop',
        [fanboyRunonTrace('slow-off', 0, 'balanced', $slow), 31.0, null], [$s2 = fanboyRunonTrace('slow-on', 5, 'balanced', $slow), $s2[2]['cur'], $s2[2]['left']]);

    // between two levels above 0: exactly as without it
    $steps = [$warm, [[35, null, 44], 20], [[35, null, 42], 20], [[35, null, 41], 30]];
    same('fanboy run-on: between two levels above 0 (76 → 48 → 24 → 12 %) nothing changes — the same levels, values and no run-on, ticked or not',
        fanboyRunonTrace('between-off', 0, 'quick', $steps), fanboyRunonTrace('between-on', 5, 'quick', $steps));

    // a rise during the run-on ends it at once — normal control; the next stop starts a new run-on
    $rise = fanboyRunonTrace('rise', 5, 'quick', [$warm, [[null, null, null], 80], [[35, null, 44], 20], [[null, null, null], 80]]);
    same('fanboy run-on: during it (77, 272 s left) a disk awake asking 48 % — normal control at once (48 %: 122, no seconds left); asleep again: down as before, at the next stop a new run-on (77, 252 s left)',
        [['cur' => 0.0, 'value' => 77, 'left' => 272], ['cur' => 48.0, 'value' => 122, 'left' => null], ['cur' => 0.0, 'value' => 77, 'left' => 252]], array_slice($rise, 1));

    // only before a real standstill — a curve starting at 20 % (the fans never stand) or a fan with a floor (not allowed
    // to stand): exactly as without it, never a run-on
    $c20 = [[30, 20], [40, 20], [45, 60], [50, 100]];
    $start20 = fanboyRunonTrace('start20', 5, 'quick', [$warm, $sleep, [null, 100]], $c20);
    same('fanboy run-on: a curve starting at 20 % — no run-on (Schnell down to 20 % as before: 46 % after 18 s, no seconds left)',
        [fanboyRunonTrace('start20-off', 0, 'quick', [$warm, $sleep, [null, 100]], $c20), 46.0, null], [$start20, $start20[1]['cur'], $start20[1]['left']]);
    $floor = fanboyRunonTrace('floor', 5, 'quick', [$warm, $sleep, [null, 100]], null, false);
    same('fanboy run-on: the fan not allowed to stand (its floor 30 %) — no run-on (the zone down to 0 as before, the fan kept at its floor 77, no seconds left)',
        [fanboyRunonTrace('floor-off', 0, 'quick', [$warm, $sleep, [null, 100]], null, false), [0.0, 77, null]],
        [$floor, [$floor[2]['cur'], $floor[2]['value'], $floor[2]['left']]]);
}

/**
 * 2026-12-11 (the owner): ONE rule for every fan — a CPU cooler that may stand (round 12: its own tick, it stops after 60 s
 * cool by the CPU, fanboyCpuStand()) gets the run-on too: where it would stop it keeps turning at its last level (its floor
 * 15 %: 38) for the zone's minute, then stands; a rise (the CPU at its «ab») starts it as before. Round 12's CPU zone
 * (tests/fanboy-r6-tests.php fanboyR12CpuControl()), with and without a run-on of 1 minute.
 */
function testFanboyRunonCpu(): void
{
    $run = function (int $runon): array {
        $t = fanboyT("runon-cpu$runon");
        try {
            $spec = fanboyR12Spec();
            fanboyTDisks($t, 30, null, 30);
            fanboyR12CpuTemp($t, 30);
            fanboyR12CpuControl($t, $spec);
            $s = fanboyBoardRaw();
            if ($runon > 0) {
                $s['zones'][0]['runon'] = $runon;
                fanboyTStore($s);
            }
            $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
            $now = 1000.0;
            $out = [];
            $look = function () use (&$c, $t): array {
                $z = fanboyStatus($c)['zones'][0] ?? [];
                return ['value' => fanboyTOut($t, 2)[0], 'left' => array_key_exists('runon_left', $z) ? $z['runon_left'] : 'no key'];
            };
            fanboyTRounds($c, $now, $t, $spec, 32);             // round 12: after 60 s cool it would stop (as testFanboyR12CpuControl)
            $out[] = $look();
            fanboyTRounds($c, $now, $t, $spec, 20);
            $out[] = $look();
            fanboyTRounds($c, $now, $t, $spec, 12);
            $out[] = $look();
            fanboyR12CpuTemp($t, 45);                           // «ab»: it starts as before
            fanboyTRounds($c, $now, $t, $spec, 3);
            $out[] = $look()['value'] >= 102;
            fanboyLetGo($c, 'end');
            return $out;
        } finally {
            fanboyTEnd();
        }
    };
    $off = $run(0);
    $on = $run(1);
    same('fanboy run-on cpu: without it — the CPU cooler stands after 60 s cool (as round 12), no run-on',
        [['value' => 0, 'left' => null], ['value' => 0, 'left' => null], ['value' => 0, 'left' => null], true], $off);
    check('fanboy run-on cpu: with 1 minute — at the moment it would stop it keeps turning at its floor (38) for the minute (seconds left said), then stands; at its «ab» it starts as before: '
        . json_encode($on),
        $on[0]['value'] === 38 && is_int($on[0]['left']) && $on[0]['left'] > 50 && $on[0]['left'] <= 60
        && $on[1]['value'] === 38 && is_int($on[1]['left']) && $on[1]['left'] > 10 && $on[1]['left'] <= 20
        && $on[2] === ['value' => 0, 'left' => null] && $on[3] === true);
}

/**
 * 2026-12-12 (the review): the run-on holds the level the fan's OWN zone gave it the round before — above its floor where
 * that was higher (an implementation always holding the floor fails here), never a level the net or an alarm lifted it
 * to; a fan standing by its curve under an alarm or the net starts none and stands again the moment they end; a disk going
 * unknown during a run-on ends it (the fan at its floor, as for every unknown disk) and, known again, a new run-on starts
 * from there.
 */
function testFanboyRunonOwnLevel(): void
{
    // the rule itself: own_pct 55 over a floor of 30 → 55; 10 → the floor; 0 (standing by its zone) → none, even with pct
    // 100 (an alarm's) the round before; the first round (nothing before) → none
    $f = fn (?int $own, ?int $pct) => ['own_pct' => $own, 'pct' => $pct, 'floor' => 30, 'runon_at' => null];
    $hold = function (array $x): array {
        $v = fanboyRunonFan($x, 5, 1000.0);
        return [$v, $x['runon_at']['pct'] ?? null];
    };
    same('fanboy run-on own level: from its own zone\'s level the round before — 55 held (over the floor 30), 10 → the floor 30, 0 under an alarm\'s 100 → none, the first round → none',
        [[55.0, 55.0], [30.0, 30.0], [0.0, null], [0.0, null]], [$hold($f(55, 55)), $hold($f(10, 30)), $hold($f(0, 100)), $hold($f(null, null))]);

    // a CPU cooler that may stand, its zone coming down from a warm disk: it stops by the CPU while the zone is still well
    // over its floor (15 %) — held at exactly that last own level for the minute
    $t = fanboyT('runon-own-cpu');
    try {
        $spec = fanboyR12Spec();
        fanboyTDisks($t, 60, null, 30);
        fanboyR12CpuTemp($t, 30);
        fanboyR12CpuControl($t, $spec);
        $s = fanboyBoardRaw();
        $s['zones'][0]['runon'] = 1;
        fanboyTStore($s);
        $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
        $now = 1000.0;
        fanboyTRounds($c, $now, $t, $spec, 30);              // the parity at 60 °C: the zone well up
        $up = $c['fans'][fanboyTId(2)]['own_pct'];
        fanboyTDisks($t, null, null, 30);                     // the parity asleep: the zone comes down (Langsam), the CPU cool
        $before = null;
        $start = null;
        for ($i = 0; $i < 120 && $start === null; $i++) {
            $before = $c['fans'][fanboyTId(2)]['own_pct'];
            fanboyTRounds($c, $now, $t, $spec, 1);
            $start = $c['fans'][fanboyTId(2)]['runon_at'];
        }
        fanboyTRounds($c, $now, $t, $spec, 10);
        $held = fanboyTOut($t, 2)[0];
        check('fanboy run-on own level: the CPU cooler stops by the CPU while its zone is still at ' . json_encode($before) . ' % (up at ' . json_encode($up) . ' %, floor 15 %) — held at exactly that level, '
            . json_encode($held) . ' written, not the floor (38)',
            is_array($start) && is_int($before) && $before > 15 && $start['pct'] === (float) $before && $held === (int) round($before * 2.55));
        fanboyLetGo($c, 'end');
    } finally {
        fanboyTEnd();
    }

    // alarm and net around a fan standing by its curve: none starts; it stands again the moment they end
    $t = fanboyT('runon-around');
    try {
        $disks = fn (int $cache) => file_put_contents("{$t['root']}/var/local/emhttp/disks.ini", implode('', array_map(fn ($d) =>
            "[{$d[0]}]\nname=\"{$d[0]}\"\ntype=\"{$d[1]}\"\ndevice=\"{$d[2]}\"\nid=\"EXAMPLE_HDD_" . strtoupper($d[0]) . "\"\ntemp=\"*\"\nspundown=\"1\"\nrotational=\"1\"\nstatus=\"DISK_OK\"\n",
            [['parity', 'Parity', 'sdb'], ['disk1', 'Data', 'sdc'], ['disk2', 'Data', 'sdd']]))
            . "[cache]\nname=\"cache\"\ntype=\"Cache\"\ndevice=\"nvme0n1\"\nid=\"EXAMPLE_NVME\"\ntemp=\"$cache\"\nspundown=\"0\"\nrotational=\"0\"\nstatus=\"DISK_OK\"\n");
        $disks(40);
        $s = fanboyRunonSettings(5);
        fanboyTStore($s);
        $spec = fanboyTSpec();
        fanboyTSettle($t, $spec);
        fanboyBeat();
        $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
        $now = 1000.0;
        $look = function () use (&$c, $t): array {           // (by reference: the control as it is now)
            return ['value' => fanboyTOut($t, 4)[0], 'runon' => $c['fans'][fanboyTId(4)]['runon_at'] !== null, 'left' => fanboyStatus($c)['zones'][0]['runon_left'] ?? null];
        };
        $out = [];
        fanboyTRounds($c, $now, $t, $spec, 10);
        $out['standing'] = $look();
        $c['full_since']['disks'] = $now;                    // an alarm of the zone (a fan stands, a sensor silent): 100 % for 120 s
        fanboyTRounds($c, $now, $t, $spec, 10);
        $out['alarm'] = $look();
        fanboyTRounds($c, $now, $t, $spec, 56);              // 132 s after it began: over
        $out['alarm over'] = $look();
        $disks(72);                                           // the SSD pool in no zone at 72 °C (its «volle Drehzahl bei» 70): the net, 60 %
        fanboyTRounds($c, $now, $t, $spec, 10);
        $out['net'] = $look();
        $disks(40);                                           // calm again: the net ends after 120 s
        fanboyTRounds($c, $now, $t, $spec, 70);
        $out['net over'] = $look();
        same('fanboy run-on own level: a fan standing by its curve — an alarm (100 %: 255) and the net (60 %: 153) lift it, no run-on starts; the moment each ends it stands again (0)',
            ['standing' => ['value' => 0, 'runon' => false, 'left' => null], 'alarm' => ['value' => 255, 'runon' => false, 'left' => null], 'alarm over' => ['value' => 0, 'runon' => false, 'left' => null],
             'net' => ['value' => 153, 'runon' => false, 'left' => null], 'net over' => ['value' => 0, 'runon' => false, 'left' => null]], $out);
        fanboyLetGo($c, 'end');
    } finally {
        fanboyTEnd();
    }

    // a disk going unknown during a run-on (disks.ini not rewritten for two hours: emhttp hangs) — the run-on ends, the fan
    // at its floor (77) as for every unknown disk; known again: it would stop — a new run-on from the floor, 5 minutes
    $t = fanboyT('runon-unknown');
    try {
        fanboyTDisks($t, 35, null, 47);
        $s = fanboyRunonSettings(5);
        fanboyTStore($s);
        $spec = fanboyTSpec();
        fanboyTSettle($t, $spec);
        fanboyBeat();
        $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
        $now = 1000.0;
        $look = function () use (&$c, $t): array {           // (by reference: the control as it is now)
            return ['value' => fanboyTOut($t, 4)[0], 'left' => fanboyStatus($c)['zones'][0]['runon_left'] ?? null];
        };
        $out = [];
        fanboyTRounds($c, $now, $t, $spec, 10);
        fanboyTDisks($t, null, null, null);
        fanboyTRounds($c, $now, $t, $spec, 40);              // the stop at 1070, the run-on since: at 1098 272 s left
        $out[] = $look();
        touch("{$t['root']}/var/local/emhttp/disks.ini", time() - 7200);
        fanboyTRounds($c, $now, $t, $spec, 5);               // read at 1100: unknown
        $out[] = $look();
        fanboyTDisks($t, null, null, null);                   // rewritten: known again (read at 1110)
        fanboyTRounds($c, $now, $t, $spec, 10);
        $out[] = $look();
        same('fanboy run-on own level: a disk unknown during the run-on — it ends (the fan at its floor 77, no seconds left); known again, a new run-on from the floor (77, 282 s left at 1128)',
            [['value' => 77, 'left' => 272], ['value' => 77, 'left' => null], ['value' => 77, 'left' => 282]], $out);
        fanboyLetGo($c, 'end');
    } finally {
        fanboyTEnd();
    }
}

/**
 * 2026-12-11: the run-on saved and loaded per zone — zones_save reads `runon` strictly (absent: 0 = off; 1–20; anything
 * else refused, never taken as off), the store keeps it, the control reads it (an older store without it, or a value out
 * of shape: off), a save of the zones keeps a run-on going (unticked: it ends at the next round), a new control starts
 * without one
 */
function testFanboyRunonSaved(): void
{
    $t = fanboyT('runon-saved');
    try {
        fanboyTDisks($t, 35, null, 47);
        $settings = fanboyTSettings();
        unset($settings['armed']);
        fanboyTStore($settings);
        $scan = fanboyDetect();
        $z = ['id' => 'disks', 'name' => 'Disks', 'fans' => [fanboyTId(4)], 'sources' => [['id' => 'parity'], ['id' => 'disk2']], 'unit' => 'pct', 'target' => ['preset' => 'quiet']];
        $checked = fn (array $zz) => fanboyZonesCheck([$zz], $scan, $settings)[0]['runon'] ?? 'absent';
        same('fanboy run-on saved: absent → 0 (off), 7, 1, 20 kept', [0, 7, 1, 20], [$checked($z), $checked($z + ['runon' => 7]), $checked($z + ['runon' => 1]), $checked($z + ['runon' => 20])]);
        // 2026-12-12 (the review): absent from a page that doesn't know it (not reloaded after the update) — the stored value
        // stays (a missing key never turns a setting off); a new zone without it: 0
        $kept = $settings;
        $kept['zones'][0]['runon'] = 7;
        same('fanboy run-on saved: absent — the zone\'s stored 7 kept; a new zone 0; sent as 0 — off (said explicitly)', [7, 0, 0],
            [fanboyZonesCheck([$z], $scan, $kept)[0]['runon'] ?? 'absent', fanboyZonesCheck([['id' => 'other'] + $z], $scan, $kept)[0]['runon'] ?? 'absent',
             fanboyZonesCheck([$z + ['runon' => 0]], $scan, $kept)[0]['runon'] ?? 'absent']);
        $why = [];
        foreach (['21' => 21, '-1' => -1, 'text' => '5', 'float' => 5.0, 'true' => true, 'null' => null] as $k => $v) {
            try {
                fanboyZonesCheck([$z + ['runon' => $v]], $scan, $settings);
                $why[$k] = 'kept';
            } catch (Problem $p) {
                $why[$k] = $p->key . ':' . ($p->params['field'] ?? '');
            }
        }
        same('fanboy run-on saved: refused — over 20, negative, a text, a float, true, null (never taken as «off»)',
            array_fill_keys(['21', '-1', 'text', 'float', 'true', 'null'], 'fanboy_bad_zones:runon'), $why);
        fanboyZonesSave(['zones' => [$z + ['runon' => 7], ['id' => 'case', 'name' => 'Case', 'fans' => [fanboyTId(5)], 'sources' => [['id' => 'cache']], 'unit' => 'pct', 'target' => ['preset' => 'quiet']]]]);
        $raw = fanboyBoardRaw();
        $ctl = fanboyControlNew($raw, FANBOY_T_KEY, fanboyMe('control'));
        same('fanboy run-on saved: stored per zone (7, the other zone 0), the control reads it, the setup state shows it to the page',
            [[7, 0], [7, 0], [7, 0]],
            [array_column($raw['zones'], 'runon'), [$ctl['zones']['disks']['runon'], $ctl['zones']['case']['runon']], array_column(fanboySetupState($scan, $raw)['zones'], 'runon')]);
        // an older store (no key) and values a newer or broken writer left: off, nothing refused, nothing rewritten
        $old = fanboyTSettings();
        $old['zones'][1]['runon'] = 25;
        $old['zones'][] = ['runon' => '5'] + $old['zones'][1];
        $old['zones'][2]['id'] = 'case2';
        $old['zones'][2]['fans'] = [fanboyTId(2)];
        $old['zones'][1]['fans'] = [fanboyTId(5)];
        $oc = fanboyControlNew($old, FANBOY_T_KEY, fanboyMe('control'));
        same('fanboy run-on saved: an older store without it — off; 25 or "5" in the store — off (the control takes only 1–20)',
            ['disks' => 0, 'case' => 0, 'case2' => 0], array_map(fn ($zz) => $zz['runon'], $oc['zones']));

        // a save while a run-on goes on keeps it; unticked, it ends at the next round; a new control starts without one
        $s = fanboyRunonSettings(5);
        $spec = fanboyTSpec();
        fanboyTSettle($t, $spec);
        fanboyBeat();
        $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
        $now = 1000.0;
        fanboyTRounds($c, $now, $t, $spec, 10);
        fanboyTDisks($t, null, null, null);
        fanboyTRounds($c, $now, $t, $spec, 30);           // (the stop at the 26th round: the run-on begins)
        $going = $c['fans'][fanboyTId(4)]['runon_at'] ?? null;
        fanboyControlReload($c, $s, FANBOY_T_KEY, fanboyMe('control'));
        $kept = $c['fans'][fanboyTId(4)]['runon_at'] ?? null;
        $s0 = $s;
        $s0['zones'][0]['runon'] = 0;
        fanboyControlReload($c, $s0, FANBOY_T_KEY, fanboyMe('control'));
        fanboyTRounds($c, $now, $t, $spec, 1);
        $key = fn (array $a, string $k) => array_key_exists($k, $a) ? $a[$k] : 'no key';
        same('fanboy run-on saved: a zones save keeps a run-on going (the same start); unticked it ends at the next round; a new control has none',
            [true, true, null, null, null],
            [is_array($going), $kept === $going, $key($c['fans'][fanboyTId(4)], 'runon_at'), $key(fanboyStatus($c)['zones'][0], 'runon_left'),
             $key(fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'))['fans'][fanboyTId(4)], 'runon_at')]);
        fanboyLetGo($c, 'end');
    } finally {
        fanboyTEnd();
    }
}

/**
 * 2026-12-11: the page — under «Wie er reagiert» a box «Nachlauf» and its minutes (1–20 as the agent's FANBOY_RUNON_MAX, 5 when ticked);
 * the zone sent with `runon` (0 off); the line under the two buttons says it when ticked, with its minutes (the page's
 * runonOf() and runonLine() run in node with the German texts)
 */
function testFanboyRunonPage(): void
{
    $js = (string) file_get_contents(OFFICE_DIR . '/public/desks/fanboy/desk.js');
    $de = json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/fanboy/lang/de.json'), true);
    same('fanboy run-on page: the German words', [
        'Nachlauf',
        ['one' => '{n} Minute', 'other' => '{n} Minuten'],
        ['one' => 'Nachlauf: Würden die Lüfter stehen bleiben, drehen sie noch {n} Minute weiter und bleiben erst dann stehen. Verlangt eine Wärmequelle vorher wieder mehr, regelt Fanboy sofort normal.',
         'other' => 'Nachlauf: Würden die Lüfter stehen bleiben, drehen sie noch {n} Minuten weiter und bleiben erst dann stehen. Verlangt eine Wärmequelle vorher wieder mehr, regelt Fanboy sofort normal.'],
    ], [$de['react.runon'] ?? null, $de['react.runon_minutes'] ?? null, $de['react.runon_line'] ?? null]);
    check('fanboy run-on page: the box under «Wie er reagiert» only where a fan of the zone may stand (reactPart → zoneMayStand → runonPart, the line too), the zone sent with runonOf(), 5 minutes when ticked, at most the agent\'s FANBOY_RUNON_MAX',
        str_contains($js, "const stands = zoneMayStand(z);\n  if (stands) box.appendChild(runonPart(z, i));") && str_contains($js, "const ro = stands ? runonLine(z) : '';") && str_contains($js, 'out.runon = runonOf(z);') && str_contains($js, 'const RUNON_DEFAULT = 5;')
        && str_contains($js, 'const RUNON_MAX = ' . FANBOY_RUNON_MAX . ';') && str_contains($js, 'for (let n = 1; n <= RUNON_MAX; n++)'));
    $fns = '';
    foreach (['runonOf', 'runonLine', 'zoneMayStand'] as $f) {
        $fns .= preg_match('~\nfunction ' . $f . '\(z\) \{\n.*?\n\}\n~s', $js, $m) ? $m[0] : '';
    }
    $node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_executable('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
    if (substr_count($fns, "\nfunction ") !== 3) {
        check('fanboy run-on page: runonOf(), runonLine() and zoneMayStand() are there', false);
        return;
    }
    if ($node === '') {
        skip('fanboy run-on page: runonOf() and runonLine() (needs node)');
        return;
    }
    $tmp = sys_get_temp_dir() . '/uso-fanboy-runon-' . getmypid() . '.js';
    file_put_contents($tmp, 'const DE = ' . json_encode($de, JSON_UNESCAPED_UNICODE) . ";\nconst num = (v) => (typeof v === 'number' && isFinite(v) ? v : null);\n"
        . 'const RUNON_MAX = ' . FANBOY_RUNON_MAX . ";\n"
        // zoneMayStand()'s world: the state's fans (a: may stand, b: a floor, cpu: a CPU cooler that may stand — counts too), the page's draft of «darf stehen»
        . "const FANS = { a: { id: 'a', role: 'case', may_stand: true }, b: { id: 'b', role: 'case', may_stand: false, off_ok: false }, cpu: { id: 'cpu', role: 'cpu', may_stand: true } };\n"
        . "const setupFan = (id) => FANS[id] || null; let zfans = null; const zfanNow = (f) => ({ ...f, ...((zfans || {})[f.id] || {}) });\n"
        . "const standWhy = (f) => (f.id === 'b' ? 'never' : '');\n"
        . "function T(k, p = {}) { let s = DE[k]; if (s && typeof s === 'object') s = p.n === 1 ? s.one : s.other; return String(s).replace(/\\{(\\w+)\\}/g, (_, x) => p[x]); }\n"
        . $fns . "\nconsole.log(JSON.stringify({ of: [{}, { runon: 0 }, { runon: 7 }, { runon: 1 }, { runon: 20 }, { runon: 21 }, { runon: '5' }, { runon: 5.5 }].map(runonOf),"
        . " line: [runonLine({}), runonLine({ runon: 1 }), runonLine({ runon: 7 })],"
        . " stands: [zoneMayStand({ fans: ['a'] }), zoneMayStand({ fans: ['b'] }), zoneMayStand({ fans: ['cpu'] }), zoneMayStand({ fans: ['b', 'a'] }), zoneMayStand({}),"
        . " (zfans = { a: { off_ok: false } }, zoneMayStand({ fans: ['a'] })), (zfans = { b: { off_ok: true } }, zoneMayStand({ fans: ['b'] })), (zfans = { b: { off_ok: true } }, zoneMayStand({ fans: ['a', 'b'] }))] }));\n");
    $got = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' 2>&1'), true);
    @unlink($tmp);
    same('fanboy run-on page: runonOf() — off unless 1–20 whole minutes; runonLine() — nothing when off, the minutes said when ticked; zoneMayStand() — the box only with a fan that may stand (a CPU cooler that may stand too, never a floor; «darf stehen» unticked on the page hides it, ticked where something speaks against it does not show it)',
        ['of' => [0, 0, 7, 1, 20, 0, 0, 0], 'line' => ['', str_replace('{n}', '1', $de['react.runon_line']['one'] ?? '?'), str_replace('{n}', '7', $de['react.runon_line']['other'] ?? '?')],
         'stands' => [true, false, true, true, false, false, false, true]], $got);
}

/**
 * 2026-12-11 (the owner): a disk on USB stays a heat source he offers, but he says it is probably an external USB disk —
 * found by its device in sysfs (/sys/block/<dev>/device resolving through a USB port), never by a name or a field of
 * Unraid's. Fake sysfs: disk2 (sdd) and an unassigned disk (sdg) behind usb2; the parity (sdb) and a disk whose id and
 * transport say USB (sdh) on SATA; one without a sysfs entry (sdi) — not USB (never guessed).
 */
function testFanboyUsbDisk(): void
{
    $t = fanboyT('usbdisk');
    try {
        fanboyTDisks($t, 35, null, 33);
        $root = $t['root'];
        $usb = 'devices/pci0000:00/0000:00:14.0/usb2/2-1/2-1:1.0/host7/target7:0:0/7:0:0:0';
        $usb2 = 'devices/pci0000:00/0000:00:14.0/usb2/2-2/2-2:1.0/host8/target8:0:0/8:0:0:0';
        $sata = 'devices/pci0000:00/0000:00:17.0/ata1/host0/target0:0:0/0:0:0:0';
        $sata2 = 'devices/pci0000:00/0000:00:17.0/ata3/host2/target2:0:0/2:0:0:0';
        @mkdir("$root/sys/block", 0700, true);
        foreach (['sdd' => $usb, 'sdg' => $usb2, 'sdb' => $sata, 'sdh' => $sata2] as $dev => $at) {
            // as the kernel lays it out: /sys/block/sdX → the device's block/sdX, whose `device` points three up (relative)
            @mkdir("$root/sys/$at/block/$dev", 0700, true);
            symlink('../../../' . basename($at), "$root/sys/$at/block/$dev/device");
            symlink("../$at/block/$dev", "$root/sys/block/$dev");
        }
        $dev = fn (int $n, string $device, string $id, string $transport) =>
            "[\"dev$n\"]\nname=\"dev$n\"\nid=\"$id\"\ndevice=\"$device\"\nsectors=\"15628053168\"\nsector_size=\"512\"\nrotational=\"1\"\nspundown=\"0\"\ntemp=\"31\"\n"
            . "transport=\"$transport\"\nremovable=\"0\"\n";
        file_put_contents("$root/var/local/emhttp/devs.ini", $dev(1, 'sdg', 'EXAMPLE_HDD_8TB_SERIAL0001', 'sata') . $dev(2, 'sdh', 'WD_Elements_USB_EXAMPLE0002', 'usb')
            . $dev(3, 'sdi', 'EXAMPLE_HDD_8TB_SERIAL0003', 'usb'));
        [$g, $h, $i] = [fanboyDevId('EXAMPLE_HDD_8TB_SERIAL0001'), fanboyDevId('WD_Elements_USB_EXAMPLE0002'), fanboyDevId('EXAMPLE_HDD_8TB_SERIAL0003')];
        $want = ['parity' => false, 'disk1' => false, 'disk2' => true, 'cache' => false, $g => true, $h => false, $i => false];
        $flags = fn (array $list, string $key) => array_combine(array_column($list, $key), array_map(fn ($x) => ($x['usb'] ?? false) === true, $list));
        same('fanboy usb disk: Unraid\'s disks — on USB only where sysfs leads through a USB port (disk2, the unassigned sdg); never by its id or a «usb» in devs.ini (sdh), never guessed (sdi: no sysfs entry)',
            $want, $flags(fanboyDisks("$root/var/local/emhttp/disks.ini"), 'name'));
        $scan = fanboyDetect();
        $src = array_filter(fanboySources($scan), fn ($x) => isset($want[$x['id']]));
        same('fanboy usb disk: … still offered as heat sources, each saying whether it is on USB', $want, $flags($src, 'id'));
        $settings = fanboyTSettings();
        fanboyTStore($settings);
        $loose = array_filter(fanboySetupState($scan, $settings)['uncovered'], fn ($x) => in_array($x['id'], [$g, $h, $i], true));
        same('fanboy usb disk: … in no zone: the new ones say it too (sdg on USB, sdh and sdi not)', [$g => true, $h => false, $i => false], $flags($loose, 'id'));
        same('fanboy usb disk: a name with «usb» in it is never a USB port (sdh\'s sysfs is SATA), a device name out of shape never looked up',
            [false, false, true], [fanboyDevUsb($root, 'sdh'), fanboyDevUsb($root, '../block/sdd'), fanboyDevUsb($root, 'sdd')]);
    } finally {
        fanboyTEnd();
    }
    $js = (string) file_get_contents(OFFICE_DIR . '/public/desks/fanboy/desk.js');
    $de = json_decode((string) file_get_contents(OFFICE_DIR . '/public/desks/fanboy/lang/de.json'), true);
    same('fanboy usb disk: the German words — the source\'s label and hint, the line for new ones in no zone', [
        'USB',
        'Hängt über USB am Server — vermutlich eine externe USB-Festplatte oder ein anderes USB-Gerät.',
        ['one' => '{list} hängt über USB am Server — vermutlich eine externe USB-Festplatte.', 'other' => '{list} hängen über USB am Server — vermutlich externe USB-Festplatten.'],
    ], [$de['src.usb'] ?? null, $de['src.usb_title'] ?? null, $de['zones.uncovered_usb'] ?? null]);
    check('fanboy usb disk: the page says it — the zone\'s source chips (label and hint), the sensors\' rows, the line «in no zone» and the take-over dialog',
        substr_count($js, "T('src.usb_title')") >= 2 && substr_count($js, "T('src.usb')") >= 2 && substr_count($js, 'usbSay(') >= 3);
}
