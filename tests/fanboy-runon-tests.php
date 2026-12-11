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
function fanboyRunonTrace(string $name, int $runon, string $react, array $steps, ?array $curve = null): array
{
    $t = fanboyT("runon-$name");
    try {
        $s = fanboyTSettings();
        $s['fans'][fanboyTId(4)]['off_ok'] = true;
        $s['fans'][fanboyTId(4)]['measured'] += ['stops' => true, 'floor_rpm' => null, 'start_from_stop' => 30, 'kick_start' => null, 'stops_safe' => true];
        $s['zones'][0]['target'] = ['points' => $curve ?? [[30, 0], [40, 0], [45, 60], [50, 100]]];
        $s['zones'][0]['react'] = $react;
        if ($runon > 0) {
            $s['zones'][0]['runon'] = $runon;
        }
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
 * 2026-12-11 (the owner): the run-on («Nachlauf»), per zone under «Wie er reagiert» — off by default; ticked (1–20
 * minutes) it acts only before the fans would stand: the zone's target goes to its curve's start (all disks asleep, or the
 * curve asks its lowest) — the level then goes down from where it was in a straight line over N minutes, then on as
 * today; between two levels above the start nothing changes; a rise ends it at once; never lower than today (Langsam's
 * hold of 30 s first). The status says the seconds left.
 */
function testFanboyRunonControl(): void
{
    $warm = [[35, null, 47], 20];        // 47 °C: 76 % — Schnell up at once, Langsam too from nothing (the first round)
    $sleep = [[null, null, null], 20];   // every disk asleep: the curve's start (0 %) — the fan would stand
    $off = fanboyRunonTrace('off', 0, 'quick', [$warm, $sleep, [null, 100]]);
    $on = fanboyRunonTrace('on', 5, 'quick', [$warm, $sleep, [null, 100], [null, 120], [null, 80]]);
    same('fanboy run-on: off (the default) — Schnell as today: every disk asleep, 3 % a round down to the curve\'s start (after 18 s: 46 %), standing after two minutes; the status says no run-on',
        [['cur' => 76.0, 'value' => 194, 'left' => null], ['cur' => 46.0, 'value' => 117, 'left' => null], ['cur' => 0.0, 'value' => 0, 'left' => null]], $off);
    same('fanboy run-on: 5 minutes — before the stop the level goes down from 76 % in a straight line over 5 minutes (18 s: 71.4 %, 118 s: 46.1 %, 238 s: 15.7 % — the fan at its floor 30 %, 77), then stands as today; the seconds left in the status',
        [['cur' => 76.0, 'value' => 194, 'left' => null], ['cur' => 71.4, 'value' => 181, 'left' => 282], ['cur' => 46.1, 'value' => 117, 'left' => 182],
         ['cur' => 15.7, 'value' => 77, 'left' => 62], ['cur' => 0.0, 'value' => 0, 'left' => null]], $on);

    // never lower than today: Langsam holds 30 s before going down — the run-on's line under it does not pull it down
    $slowOff = fanboyRunonTrace('slow-off', 0, 'balanced', [$warm, $sleep, [null, 100]]);
    $slowOn = fanboyRunonTrace('slow-on', 5, 'balanced', [$warm, $sleep, [null, 100]]);
    same('fanboy run-on: Langsam — after 18 s 76 % as today (its hold of 30 s; the line would be at 71.4 %), after 118 s the run-on\'s line (46.1 %) where today is at 31 %',
        [[76.0, 76.0], [46.1, 31.0]], [[$slowOn[1]['cur'], $slowOff[1]['cur']], [$slowOn[2]['cur'], $slowOff[2]['cur']]]);

    // between two levels above the curve's start: exactly as without it
    $steps = [$warm, [[35, null, 44], 20], [[35, null, 42], 20], [[35, null, 41], 30]];
    same('fanboy run-on: between two levels above the start (76 → 48 → 24 → 12 %) nothing changes — the same levels, values and no run-on, ticked or not',
        fanboyRunonTrace('between-off', 0, 'quick', $steps), fanboyRunonTrace('between-on', 5, 'quick', $steps));

    // a rise during the run-on ends it at once — normal control from where it stood; asleep again: a new run-on from there
    $rise = fanboyRunonTrace('rise', 5, 'quick', [$warm, [[null, null, null], 60], [[35, null, 44], 20], [[null, null, null], 20]]);
    same('fanboy run-on: a disk awake again asking 48 % ends it at once (no seconds left; Schnell down from 61.3 % to 48 %), asleep again: a new run-on from 48 % (18 s: 45.1 %)',
        [['cur' => 61.3, 'left' => 242], ['cur' => 48.0, 'left' => null], ['cur' => 45.1, 'left' => 282]],
        array_map(fn ($x) => ['cur' => $x['cur'], 'left' => $x['left']], array_slice($rise, 1)));

    // the curve's start above 0 (a curve beginning at 20 %): the run-on goes down to it, not further
    $start20 = fanboyRunonTrace('start20', 5, 'quick', [$warm, $sleep, [null, 300]], [[30, 20], [40, 20], [45, 60], [50, 100]]);
    same('fanboy run-on: a curve starting at 20 % — down from 76 % to 20 % over the 5 minutes (18 s: 72.6 %), then 20 %',
        [72.6, 20.0, null], [$start20[1]['cur'], $start20[2]['cur'], $start20[2]['left']]);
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
        $s = fanboyTSettings();
        $s['zones'][0]['runon'] = 5;
        $spec = fanboyTSpec();
        fanboyTSettle($t, $spec);
        fanboyBeat();
        $c = fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'));
        $now = 1000.0;
        fanboyTRounds($c, $now, $t, $spec, 10);
        fanboyTDisks($t, null, null, null);
        fanboyTRounds($c, $now, $t, $spec, 10);
        $going = $c['zones']['disks']['runon_at'] ?? null;
        fanboyControlReload($c, $s, FANBOY_T_KEY, fanboyMe('control'));
        $kept = $c['zones']['disks']['runon_at'] ?? null;
        $s0 = $s;
        $s0['zones'][0]['runon'] = 0;
        fanboyControlReload($c, $s0, FANBOY_T_KEY, fanboyMe('control'));
        fanboyTRounds($c, $now, $t, $spec, 1);
        $key = fn (array $a, string $k) => array_key_exists($k, $a) ? $a[$k] : 'no key';
        same('fanboy run-on saved: a zones save keeps a run-on going (the same start); unticked it ends at the next round; a new control has none',
            [true, true, null, null, null],
            [is_array($going), $kept === $going, $key($c['zones']['disks'], 'runon_at'), $key(fanboyStatus($c)['zones'][0], 'runon_left'),
             $key(fanboyControlNew($s, FANBOY_T_KEY, fanboyMe('control'))['zones']['disks'], 'runon_at')]);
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
        ['one' => 'Nachlauf: Bevor die Lüfter stehen bleiben oder auf den Anfang der Kurve gehen, laufen sie noch {n} Minute nach und werden dabei langsam leiser. Verlangt eine Wärmequelle vorher wieder mehr, endet der Nachlauf sofort.',
         'other' => 'Nachlauf: Bevor die Lüfter stehen bleiben oder auf den Anfang der Kurve gehen, laufen sie noch {n} Minuten nach und werden dabei langsam leiser. Verlangt eine Wärmequelle vorher wieder mehr, endet der Nachlauf sofort.'],
    ], [$de['react.runon'] ?? null, $de['react.runon_minutes'] ?? null, $de['react.runon_line'] ?? null]);
    check('fanboy run-on page: the box under «Wie er reagiert» (reactPart → runonPart), the zone sent with runonOf(), 5 minutes when ticked, at most the agent\'s FANBOY_RUNON_MAX',
        str_contains($js, "box.appendChild(runonPart(z, i));") && str_contains($js, 'out.runon = runonOf(z);') && str_contains($js, 'const RUNON_DEFAULT = 5;')
        && str_contains($js, 'const RUNON_MAX = ' . FANBOY_RUNON_MAX . ';') && str_contains($js, 'for (let n = 1; n <= RUNON_MAX; n++)'));
    $fns = '';
    foreach (['runonOf', 'runonLine'] as $f) {
        $fns .= preg_match('~\nfunction ' . $f . '\(z\) \{\n.*?\n\}\n~s', $js, $m) ? $m[0] : '';
    }
    $node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_executable('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
    if (substr_count($fns, "\nfunction ") !== 2) {
        check('fanboy run-on page: runonOf() and runonLine() are there', false);
        return;
    }
    if ($node === '') {
        skip('fanboy run-on page: runonOf() and runonLine() (needs node)');
        return;
    }
    $tmp = sys_get_temp_dir() . '/uso-fanboy-runon-' . getmypid() . '.js';
    file_put_contents($tmp, 'const DE = ' . json_encode($de, JSON_UNESCAPED_UNICODE) . ";\nconst num = (v) => (typeof v === 'number' && isFinite(v) ? v : null);\n"
        . 'const RUNON_MAX = ' . FANBOY_RUNON_MAX . ";\n"
        . "function T(k, p = {}) { let s = DE[k]; if (s && typeof s === 'object') s = p.n === 1 ? s.one : s.other; return String(s).replace(/\\{(\\w+)\\}/g, (_, x) => p[x]); }\n"
        . $fns . "\nconsole.log(JSON.stringify({ of: [{}, { runon: 0 }, { runon: 7 }, { runon: 1 }, { runon: 20 }, { runon: 21 }, { runon: '5' }, { runon: 5.5 }].map(runonOf),"
        . " line: [runonLine({}), runonLine({ runon: 1 }), runonLine({ runon: 7 })] }));\n");
    $got = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' 2>&1'), true);
    @unlink($tmp);
    same('fanboy run-on page: runonOf() — off unless 1–20 whole minutes; runonLine() — nothing when off, the minutes said when ticked',
        ['of' => [0, 0, 7, 1, 20, 0, 0, 0], 'line' => ['', str_replace('{n}', '1', $de['react.runon_line']['one'] ?? '?'), str_replace('{n}', '7', $de['react.runon_line']['other'] ?? '?')]], $got);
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
