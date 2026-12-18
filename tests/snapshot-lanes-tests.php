<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini's lanes (agent/desks/snapshot-lanes.php, round 2 of her page's concept, 2026-12-12): whose a snapshot
 * is, what she refuses when a request comes straight to the agent, her record of what she made, the job that deletes
 * several of hers at once, and the Night Watchman's reader of her «about to delete» lines.
 */

/**
 * A server on stand-ins: pool tank with the datasets photos, films, appdata; `zfs list` from snaps.txt (name, guid,
 * creation), `zfs destroy` takes the names out of it (a name in fail.txt fails the whole batch, as ZFS does; a name in
 * race.txt is gone when the destroy looks — somebody else destroyed it meanwhile — and the destroy fails).
 *   $fx['set'](['tank/photos@x' => guid, …])   the snapshots there now
 *   $fx['names']() → list<string>               those left
 *   $fx['calls']() → list<string>               the commands since the last call (lists left out)
 *   $fx['record']() → list<array>               her record's lines since the last call, without their time
 *   $fx['done']()                               every global put back
 *
 * @return array<string, mixed>
 */
function snapLanesFixture(string $tag): array
{
    $tmp = hardeningTmp("snap-lanes-$tag");
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    @mkdir("$tmp/proc/1/ns", 0700, true);
    symlink('mnt:[1]', "$tmp/proc/1/ns/mnt");
    file_put_contents("$tmp/proc/1/mountinfo", "20 1 0:2 / / rw - rootfs rootfs rw\n");
    file_put_contents("$tmp/zfs-ds.txt", "tank\tfilesystem\t1000\t9000\t100\t50\t/mnt/tank\n"
        . "tank/photos\tfilesystem\t500\t9000\t400\t100\t/mnt/tank/photos\ntank/films\tfilesystem\t500\t9000\t400\t100\t/mnt/tank/films\n"
        . "tank/appdata\tfilesystem\t500\t9000\t400\t100\t/mnt/tank/appdata\n");
    file_put_contents("$tmp/zpool.txt", "tank\t8000000\t5000000\t3000000\t62\tONLINE\t16\n");
    file_put_contents("$tmp/disks.ini", "[\"tank\"]\nname=\"tank\"\ntype=\"Cache\"\nfsType=\"zfs\"\nspundown=\"0\"\n");
    file_put_contents("$tmp/snaps.txt", '');
    file_put_contents("$tmp/fail.txt", '');
    file_put_contents("$tmp/plans.json", json_encode(['plans' => [['id' => 'hourly', 'label' => 'Hourly', 'enabled' => true, 'cron' => '0 * * * *',
        'targets' => ['zfs:tank/photos'], 'keep' => 2]]]));
    $stand = function (string $name, string $body) use ($tmp): string {
        file_put_contents("$tmp/$name", "#!" . PHP_BINARY . "\n<?php\n\$d = " . var_export($tmp, true) . ";\n\$a = array_slice(\$argv, 1);\n"
            . "file_put_contents(\"\$d/calls.log\", json_encode(array_merge([" . var_export($name, true) . "], \$a)) . \"\\n\", FILE_APPEND);\n$body");
        chmod("$tmp/$name", 0755);
        return "$tmp/$name";
    };
    $keys = ['snapshotHost', 'disksIni', 'snapshotPartnerPairs', 'snapshotPartnerTickets', 'snapshotRecordFile', 'snapPlanFile', 'snapshotEngine', 'snapshotBulkLaunch', 'snapshot'];
    $before = [];
    foreach ($keys as $k) {
        $before[$k] = array_key_exists($k, $GLOBALS) ? [$GLOBALS[$k]] : null;
    }
    $GLOBALS['snapshotHost'] = [
        'zfs' => $stand('zfs', '$rows = array_values(array_filter(file("$d/snaps.txt", FILE_IGNORE_NEW_LINES)));
if ($a[0] === "list" && !in_array("bookmark", $a, true)) {
    if (in_array("filesystem,volume", $a, true)) { echo file_get_contents("$d/zfs-ds.txt"); exit(0); }
    foreach ($rows as $r) { [$n, $g, $c] = explode("\t", $r); echo "$n\t$g\t$c\t10\t400\t5\t0\t-\n"; }
    exit(0);
}
// props.json {"<dataset>": {"<property>": "<value>"}}: asked with -o property,value,source (a partner copy before its newest goes)
if ($a[0] === "get" && in_array("property,value,source", $a, true)) {
    $p = json_decode((string) @file_get_contents("$d/props.json"), true) ?: [];
    foreach (explode(",", $a[count($a) - 2]) as $k) { echo "$k\t" . ($p[end($a)][$k] ?? "-") . "\t-\n"; }
    exit(0);
}
if ($a[0] === "get" && is_file("$d/props.json") && str_starts_with($a[count($a) - 2], "written@")) {
    echo ((json_decode((string) file_get_contents("$d/props.json"), true) ?: [])[end($a)][$a[count($a) - 2]] ?? "-") . "\n";
    exit(0);
}
if ($a[0] === "list" && in_array("bookmark", $a, true)) { echo (string) @file_get_contents("$d/bookmarks.txt"); exit(0); }
if ($a[0] === "rollback" && is_file("$d/rollback.fail")) { fwrite(STDERR, "cannot rollback: dataset is busy\n"); exit(1); }
if ($a[0] === "get") { echo is_file("$d/get.txt") ? file_get_contents("$d/get.txt") : "-\n"; exit(0); }      // one value, as the test says (a token, a guid)
if ($a[0] === "destroy") {
    [$ds, $list] = explode("@", $a[1], 2);
    $names = explode(",", $list);
    if (is_file("$d/slow")) { usleep(150000); }
    $race = array_intersect($names, @file("$d/race.txt", FILE_IGNORE_NEW_LINES) ?: []);
    if ($race) {
        $keep = array_filter($rows, fn ($r) => !in_array(explode("\t", $r)[0], array_map(fn ($n) => "$ds@$n", $race), true));
        file_put_contents("$d/snaps.txt", $keep ? implode("\n", $keep) . "\n" : "");
        fwrite(STDERR, "could not find any snapshots to destroy; check snapshot names.\n");
        exit(1);
    }
    $bad = array_intersect($names, file("$d/fail.txt", FILE_IGNORE_NEW_LINES));
    foreach ($bad as $n) { fwrite(STDERR, "cannot destroy snapshot $ds@$n: permission denied\n"); }
    if ($bad) { exit(1); }
    $keep = array_filter($rows, fn ($r) => !in_array(explode("\t", $r)[0], array_map(fn ($n) => "$ds@$n", $names), true));
    file_put_contents("$d/snaps.txt", $keep ? implode("\n", $keep) . "\n" : "");
    if (is_file("$d/made.txt")) { file_put_contents("$d/snaps.txt", file_get_contents("$d/made.txt"), FILE_APPEND); unlink("$d/made.txt"); }      // another tool\'s snapshot, made right then
}
exit(0);'),
        'zpool' => $stand('zpool', 'echo file_get_contents("$d/zpool.txt");'),
        'docker' => null, 'proc' => "$tmp/proc", 'containers' => [],
        'umount' => $stand('umount', 'exit(0);'), 'nsenter' => $stand('nsenter', 'exit(0);')];
    $GLOBALS['disksIni'] = "$tmp/disks.ini";
    $GLOBALS['snapshotPartnerPairs'] = "$tmp/pairs.json";
    $GLOBALS['snapshotRecordFile'] = "$tmp/record/deletes.jsonl";
    $GLOBALS['snapPlanFile'] = "$tmp/plans.json";
    $GLOBALS['snapshotEngine'] = ['hired' => true, 'running' => false, 'settings' => ['share|photos' => ['mode' => ['local']], 'share|films' => ['mode' => ['off']]]];
    $GLOBALS['snapshot'] = null;
    $seen = 0;
    return [
        'tmp' => $tmp,
        'set' => function (array $snaps) use ($tmp): void {
            $out = '';
            $i = 0;
            foreach ($snaps as $full => $guid) {
                $out .= "$full\t$guid\t" . (1700000000 + 60 * $i++) . "\n";
            }
            file_put_contents("$tmp/snaps.txt", $out);
        },
        'names' => fn (): array => array_map(fn ($r) => explode("\t", $r)[0], array_values(array_filter(file("$tmp/snaps.txt", FILE_IGNORE_NEW_LINES)))),
        'calls' => function () use ($tmp): array {
            $out = array_map(fn ($l) => implode(' ', json_decode($l, true)), @file("$tmp/calls.log", FILE_IGNORE_NEW_LINES) ?: []);
            @unlink("$tmp/calls.log");
            return array_values(array_filter($out, fn ($c) => !str_starts_with($c, 'zfs list') && !str_starts_with($c, 'zpool ')));
        },
        'record' => function () use ($tmp, &$seen): array {
            $lines = @file("$tmp/record/deletes.jsonl", FILE_IGNORE_NEW_LINES) ?: [];
            $new = array_slice($lines, $seen);
            $seen = count($lines);
            return array_map(fn ($l) => array_diff_key((array) json_decode($l, true), ['t' => 1]), $new);
        },
        'done' => function () use ($before, $tmp): void {
            foreach ($before as $k => $v) {
                if ($v === null) {
                    unset($GLOBALS[$k]);
                } else {
                    $GLOBALS[$k] = $v[0];
                }
            }
            $GLOBALS['snapshot'] = null;
            @unlink(RUN_DIR . '/snapshot-bulk.lock');
            hardeningRm($tmp);
        },
    ];
}

/**
 * Whose a snapshot is — ONE table (snapshotSource()), the same on the page (tests/snaplanes.js compares desk.js with it) —
 * and what she refuses by it when the request comes straight to the agent: delete, several at once, rename, hold; ZFS
 * and btrfs.
 */
function testSnapshotLanes(): void
{
    // ---- the table, on plain arrays (ZFS and btrfs alike)
    $plans = [['id' => 'hourly', 'label' => 'Hourly'], ['id' => 'young', 'label' => 'Young', 'born' => mktime(12, 0, 0, 12, 1, 2026)]];
    $ctx = ['prefixes' => ['uso-backup-', 'unraidbackup-'], 'plans' => $plans, 'made' => ['zfs' => ['777' => ['t' => 1, 'pool' => 'tank', 'ds' => 'tank/photos'], '778' => ['t' => 1, 'pool' => 'tank']],
        'btrfs' => ['/mnt/disk1/.btrfs-snap/by-hand' => 1700000000]], 'hired' => true, 'running' => false, 'newest' => [],
        'settings' => ['share|photos' => ['mode' => ['local']], 'share|films' => ['mode' => ['off']]]];
    $z = fn (string $name, array $x = []): array => $x + ['id' => "zfs:tank/photos@$name", 'fs' => 'zfs', 'pool' => 'tank', 'ds' => 'tank/photos', 'name' => $name,
        'guid' => '1', 't' => 1700000000, 'holds' => [], 'clones' => [], 'docker' => false];
    $b = fn (string $name, array $x = []): array => $x + ['id' => "btrfs:/mnt/disk1/.btrfs-snap/$name", 'fs' => 'btrfs', 'pool' => 'disk1', 'ds' => '/mnt/disk1', 'name' => $name,
        'path' => "/mnt/disk1/.btrfs-snap/$name", 't' => 1700000000, 'holds' => [], 'clones' => [], 'docker' => false];
    $cases = [
        'the engine\'s name'                       => [$z('uso-backup-20261210-0300'), 'backup', 'backup'],
        'the engine\'s older name'                 => [$z('unraidbackup-20250101-0300'), 'backup', 'backup'],
        'the engine\'s name with a tail: not his'  => [$z('uso-backup-20261210-0300-x'), 'unknown', ''],
        // 2.0.0: the prefix reserved for the USB targets' own snapshots - his whatever follows, on a USB disk's pool too
        'the USB targets\' reserved name'          => [$z('uso-usb-20261210-0300'), 'backup', 'backup'],
        '… on a USB disk\'s pool, any tail'         => [$z('uso-usb-3c1d9a70-x', ['id' => 'zfs:usbdisk/photos@uso-usb-3c1d9a70-x', 'pool' => 'usbdisk', 'ds' => 'usbdisk/photos']), 'backup', 'backup'],
        'btrfs: that prefix is no engine name there' => [$b('uso-usb-20261210-0300'), 'unknown', ''],
        'btrfs: the engine\'s stamp'               => [$b('20261210-0300'), 'backup', 'backup'],
        'ZFS: a bare stamp is not the engine\'s'   => [$z('20261210-0300'), 'unknown', ''],
        'a living plan\'s'                         => [$z('uso-plan-hourly-20261210-0300'), 'hers', 'plan'],
        'a living plan\'s older name'              => [$z('auto-hourly-20261001-0300'), 'hers', 'plan'],
        'btrfs: a living plan\'s'                  => [$b('uso-plan-hourly-20261210-0300'), 'hers', 'plan'],
        'a plan\'s name from before the plan'      => [$z('uso-plan-young-20261101-0300'), 'unknown', ''],
        'a plan\'s name, no such plan'             => [$z('uso-plan-gone-20261210-0300'), 'unknown', ''],
        'made on her page (her record, by guid)'   => [$z('before-update', ['guid' => '777']), 'hers', 'made'],
        // review round 2, finding 3: a copy another tool sent to another dataset keeps the guid — not hers
        'a copy of what she made, on another dataset (the same guid)' => [$z('before-update', ['guid' => '777', 'id' => 'zfs:vault/photos@before-update', 'pool' => 'vault', 'ds' => 'vault/photos']), 'unknown', '', false],
        'her record names no dataset for it: proves nothing' => [$z('before-update', ['guid' => '778']), 'unknown', '', false],
        // finding 5: btrfs — his only in the folder he keeps them in on the disk
        'btrfs: a stamp folder outside his snapshot folder' => [$b('20261210-0300', ['id' => 'btrfs:/mnt/disk1/mysnaps/20261210-0300', 'path' => '/mnt/disk1/mysnaps/20261210-0300']), 'unknown', '', false],
        'btrfs: a stamp in a .btrfs-snap deeper down'  => [$b('20261210-0300', ['id' => 'btrfs:/mnt/disk1/data/.btrfs-snap/20261210-0300', 'path' => '/mnt/disk1/data/.btrfs-snap/20261210-0300']), 'unknown', '', false],
        'btrfs: made on her page (path and time)'  => [$b('by-hand'), 'hers', 'made'],
        'btrfs: that path made anew by another'    => [$b('by-hand', ['t' => 1700000999]), 'unknown', ''],
        'by hand, not in her record'               => [$z('manual-20261001-0900'), 'unknown', ''],
        'Sanoid\'s'                                => [$z('autosnap_2026-12-10_03:00:00_daily'), 'tool', 'sanoid'],
        'Syncoid\'s'                               => [$z('syncoid_tower_2026-12-10:03:00:00'), 'tool', 'syncoid'],
        'zfs-auto-snapshot\'s'                     => [$z('zfs-auto-snap_daily-2026-12-10-0300'), 'tool', 'zas'],
        'a partner\'s copy with the engine\'s name' => [$z('uso-backup-20261210-0300', ['partner' => ['id' => 'a1', 'name' => 'vault']]), 'partner', 'partner'],
        'Docker\'s layer'                          => [$z('abc', ['docker' => true]), 'docker', 'docker'],
        'a VM\'s'                                  => [['id' => 'vm:HA/x', 'fs' => 'vm', 'name' => 'x'], 'vm', 'vm'],
    ];
    foreach ($cases as $what => $case) {
        [$s, $lane, $by] = $case;
        $src = snapshotSource($s, $ctx);
        same("lanes: $what", [$lane, $by], [$src['lane'], $src['by']]);
    }
    $custom = ['snap_dirs' => ['.btrfs-snap', '.snaps']] + $ctx;
    same('lanes: btrfs — his in the folder his settings name (btrfs_snap_dir) and in .btrfs-snap, nowhere else',
        ['backup', 'backup', 'unknown'],
        array_map(fn (string $dir): string => snapshotSource($b('20261210-0300', ['id' => "btrfs:/mnt/disk1/$dir/20261210-0300", 'path' => "/mnt/disk1/$dir/20261210-0300"]), $custom)['lane'],
            ['.snaps', '.btrfs-snap', 'mysnaps']));
    same('lanes: a plan\'s snapshot names its plan', 'hourly', snapshotSource($z('uso-plan-hourly-20261210-0300'), $ctx)['plan'] ?? null);

    // ---- the page reads the names the same way (an older agent's state carries no `src`): desk.js under node
    $node = testsNode();
    if ($node === '') {
        check('lanes: node is missing here - the page\'s side skipped', true);
    } else {
        $fixture = hardeningTmp('snap-lanes-js') . '/lanes.json';
        $list = [];
        foreach ($cases as $what => $case) {
            [$s, $lane, $by] = $case;
            // by the name alone the page can't know her record: what she made is told apart only by the agent's word
            // (and a name «manual-…» it keeps as hers for an older agent — tests/snaplanes.js says so)
            $list[] = ['what' => $what, 's' => $s, 'src' => snapshotSource($s, $ctx), 'by_name' => ($case[3] ?? true) && $by !== 'made' && !str_starts_with((string) $s['name'], 'manual-')];
        }
        file_put_contents($fixture, json_encode(['prefixes' => $ctx['prefixes'], 'max' => SNAPSHOT_BULK_MAX,
            'plans' => [['id' => 'hourly', 'label' => 'Hourly'], ['id' => 'young', 'label' => 'Young', 'born_stamp' => snapPlanBornStamp($plans[1])]], 'list' => $list]));
        $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(OFFICE_DIR . '/tests/snaplanes.js') . ' '
            . escapeshellarg(OFFICE_WEB . '/desks/snapshot/desk.js') . ' ' . escapeshellarg($fixture) . ' 2>&1');
        $j = json_decode(trim($raw), true);
        check('lanes: the page\'s side ran (tests/snaplanes.js)', is_array($j) && ($j['pass'] ?? 0) >= 30, substr($raw, 0, 600));
        foreach ((array) ($j['fail'] ?? []) as $f) {
            check('lanes (page): ' . (string) ($f[0] ?? '?'), false, 'got ' . json_encode($f[1] ?? null) . ', expected ' . json_encode($f[2] ?? null));
        }
    }

    // ---- what she does to each: the refusals, on plain arrays
    $all = [$z('uso-backup-20261208-0300', ['t' => 100]), $z('uso-backup-20261210-0300', ['t' => 300]), $z('uso-backup-20261209-0300', ['t' => 200]),
            $z('uso-backup-20261210-0300', ['id' => 'zfs:tank/films@uso-backup-20261210-0300', 'ds' => 'tank/films', 't' => 300]),
            $z('uso-backup-20261210-0300', ['id' => 'zfs:tank@uso-backup-20261210-0300', 'ds' => 'tank', 't' => 300]),
            $b('20261209-0300', ['t' => 200]), $b('20261210-0300', ['t' => 300]), $b('20261210-0300', ['id' => 'btrfs:/mnt/disk2/.btrfs-snap/20261201-0300', 'name' => '20261201-0300',
                'pool' => 'disk2', 'ds' => '/mnt/disk2', 'path' => '/mnt/disk2/.btrfs-snap/20261201-0300', 't' => 150])];
    // his newest per dataset / folder as her look works it out (snapshotLaneCtx()): by creation time
    $engineBefore = array_key_exists('snapshotEngine', $GLOBALS) ? [$GLOBALS['snapshotEngine']] : null;
    $GLOBALS['snapshotEngine'] = ['hired' => true, 'running' => false, 'settings' => $ctx['settings'] + ['general' => ['btrfs_snap_dir' => ['.snaps']]]];
    $looked = snapshotLaneCtx($all);
    same('refusals: his newest per dataset and per btrfs folder is the one made last', ['zfs:tank/photos' => 300, 'zfs:tank/films' => 300, 'zfs:tank' => 300,
        'btrfs:/mnt/disk1/.btrfs-snap' => 300, 'btrfs:/mnt/disk2/.btrfs-snap' => 150], $looked['newest']);
    same('lanes: her look reads his btrfs folder from his settings, beside .btrfs-snap', ['.btrfs-snap', '.snaps'], $looked['snap_dirs'] ?? null);
    // review round 2, finding 1: a snapshot with one of his names and a later stamp — made earlier (a name given by hand
    // before she refused such names, a clock set back) — never frees his real newest: «newest» is the one made last
    $fake = $z('uso-backup-20991231-2359', ['id' => 'zfs:tank/photos@uso-backup-20991231-2359', 't' => 250]);
    $withFake = snapshotLaneCtx([...$all, $fake]);
    same('refusals: beside one with a later stamp in its name, his newest by creation still stays (and that one goes, one at a time)',
        ['engine_newest', null], [snapshotLaneRefusal($all[1], 'delete', $withFake)['key'] ?? null, snapshotLaneRefusal($fake, 'delete', $withFake)['key'] ?? null]);
    $back = [$z('uso-backup-20261212-0300', ['t' => 400]), $z('uso-backup-20261211-0300', ['t' => 500])];      // the clock set back between two runs
    $afterBack = snapshotLaneCtx($back);
    same('refusals: after a clock set back — the one made last stays, as his retention counts', [null, 'engine_newest'],
        [snapshotLaneRefusal($back[0], 'delete', $afterBack)['key'] ?? null, snapshotLaneRefusal($back[1], 'delete', $afterBack)['key'] ?? null]);
    $names = [];
    foreach ([['uso-backup-20991231-2359', ['zfs']], ['unraidbackup-20991231-2359', ['zfs']], ['20991231-2359', ['zfs']], ['20991231-2359', ['btrfs']],
              ['uso-backup-20991231-2359', ['btrfs']], ['20991231-2359', ['zfs', 'btrfs']], ['uso-backup-20991231-2359-x', ['zfs', 'btrfs']], ['before-update', ['zfs', 'btrfs']]] as [$name, $for]) {
        try {
            snapshotRefuseEngineName($name, $for);
            $names[] = null;
        } catch (Problem $p) {
            $names[] = $p->key . (str_contains((string) ($p->params['detail'] ?? ''), $name) ? '' : ' (no detail)');
        }
    }
    same('names: she never gives one of his — ZFS his prefixes with a stamp, btrfs the bare stamp too; a bare stamp on ZFS and any other name pass',
        ['engine_name', 'engine_name', null, 'engine_name', 'engine_name', 'engine_name', null, null], $names);
    $usb = [];
    foreach (['uso-usb-20991231-2359', 'uso-usb-mine', 'uso-usbx'] as $name) {
        try {
            snapshotRefuseEngineName($name, ['zfs', 'btrfs']);
            $usb[] = null;
        } catch (Problem $p) {
            $usb[] = $p->key;
        }
    }
    same('names (2.0.0): nor one with the prefix reserved for the USB targets\' snapshots, whatever follows it', ['engine_name', 'engine_name', null], $usb);
    if ($engineBefore === null) {
        unset($GLOBALS['snapshotEngine']);
    } else {
        $GLOBALS['snapshotEngine'] = $engineBefore[0];
    }
    $lanes = fn (array $over = []): array => $over + ['newest' => ['zfs:tank/photos' => 300, 'zfs:tank/films' => 300, 'zfs:tank' => 300,
        'btrfs:/mnt/disk1/.btrfs-snap' => 300, 'btrfs:/mnt/disk2/.btrfs-snap' => 150]] + $ctx;
    $why = function (array $s, string $what, array $over = []) use ($lanes): ?string {
        $c = $lanes($over);
        return snapshotLaneRefusal($s, $what, $c)['key'] ?? null;
    };
    same('refusals: Mr. Backupsy\'s — an older one goes (one at a time), his newest of the dataset stays; btrfs: per disk the same',
        [null, null, 'engine_newest', null, 'engine_newest', 'engine_newest'],
        [$why($all[0], 'delete'), $why($all[2], 'delete'), $why($all[1], 'delete'), $why($all[5], 'delete'), $why($all[6], 'delete'), $why($all[7], 'delete')]);
    same('refusals: his newest is free where he no longer backs up (the share off in his settings), where he isn\'t hired, where he has no settings; '
        . 'the pool\'s own dataset and a btrfs disk are his while he backs up anything',
        [null, 'engine_newest', null, null, null, null],
        [$why($all[3], 'delete'), $why($all[4], 'delete'), $why($all[1], 'delete', ['hired' => false]), $why($all[6], 'delete', ['hired' => false]),
         $why($all[1], 'delete', ['settings' => []]), $why($all[6], 'delete', ['settings' => ['share|photos' => ['mode' => ['off']]]])]);
    // review round 2, findings 2 and 6: what «he left it» means — only what his settings say
    $newestOn = function (string $ds, array $settings) use ($z, $ctx): ?string {
        $c = ['settings' => $settings, 'newest' => ["zfs:$ds" => 300]] + $ctx;
        return snapshotLaneRefusal($z('uso-backup-20261210-0300', ['id' => "zfs:$ds@uso-backup-20261210-0300", 'pool' => explode('/', $ds)[0], 'ds' => $ds, 't' => 300]), 'delete', $c)['key'] ?? null;
    };
    $vms = $ctx['settings'] + ['share|domains' => ['mode' => ['snapshot']], 'vm|Win11' => ['mode' => ['off']], 'vm|Debian' => ['mode' => ['snapshot']]];
    same('refusals: his newest on a dataset his settings don\'t name as a share (the flash on a ZFS boot pool, any other) stays while he is hired; '
        . 'a pool\'s own dataset stays while he backs up the flash by snapshot; free only where his settings say off',
        ['engine_newest', 'engine_newest', 'engine_newest', null, null],
        [$newestOn('bootpool/boot', $ctx['settings'] + ['flash' => ['mode' => ['snapshot']]]), $newestOn('tank/elsewhere', $ctx['settings']),
         $newestOn('bootpool', ['share|photos' => ['mode' => ['off']], 'flash' => ['mode' => ['snapshot']]]),
         $newestOn('bootpool', ['share|photos' => ['mode' => ['off']], 'flash' => ['mode' => ['tar']]]), $newestOn('tank/films', $ctx['settings'])]);
    $leftOn = function (string $ds, array $left) use ($z, $ctx): ?string {
        $c = ['settings' => $ctx['settings'], 'newest' => ["zfs:$ds" => 300], 'left' => $left] + $ctx;
        return snapshotLaneRefusal($z('uso-backup-20261210-0300', ['id' => "zfs:$ds@uso-backup-20261210-0300", 'pool' => explode('/', $ds)[0], 'ds' => $ds, 't' => 300]), 'delete', $c)['key'] ?? null;
    };
    same('refusals (1.99.16): his newest on a deleted share\'s dataset his last run leaves out (drift share_deleted_snapshots) is free; '
        . 'another dataset, a child of it, or nothing reported: stays',
        [null, 'engine_newest', 'engine_newest', 'engine_newest'],
        [$leftOn('tank/gone', ['tank/gone']), $leftOn('tank/other', ['tank/gone']), $leftOn('tank/gone/child', ['tank/gone']), $leftOn('tank/gone', [])]);
    same('refusals: a VM\'s own dataset below a share he backs up — free when his settings switch that VM off, his otherwise; below a share switched off: free',
        [null, 'engine_newest', 'engine_newest', 'engine_newest', null],
        [$newestOn('cache/domains/Win11', $vms), $newestOn('cache/domains/Debian', $vms), $newestOn('cache/domains/Unlisted', $vms), $newestOn('cache/domains', $vms),
         $newestOn('cache/domains/Debian', ['share|domains' => ['mode' => ['off']]] + $vms)]);
    same('refusals: while a run holds his lock none of his goes — older ones, where he no longer backs up, btrfs; hers and others\' go all the same',
        ['engine_running', 'engine_running', 'engine_running', null, null],
        [$why($all[0], 'delete', ['running' => true]), $why($all[3], 'delete', ['running' => true]), $why($all[5], 'delete', ['running' => true]),
         $why($z('uso-plan-hourly-20261210-0300'), 'delete', ['running' => true]), $why($z('autosnap_x'), 'delete', ['running' => true])]);
    same('refusals: his are never renamed and never held by her — ZFS and btrfs',
        ['engine_owns', 'engine_owns', 'engine_owns'], [$why($all[0], 'rename'), $why($all[5], 'rename'), $why($all[0], 'hold')]);
    same('refusals: another tool\'s, an unknown one, a partner\'s leftover — deleted one at a time, held, never renamed; hers: everything',
        [[null, null, 'foreign_tool'], [null, null, 'foreign_tool'], [null, null, 'foreign_tool'], [null, null, null], [null, null, null]],
        array_map(fn (array $s): array => [$why($s, 'delete'), $why($s, 'hold'), $why($s, 'rename')],
            [$z('autosnap_2026-12-10_daily'), $z('manual-20261001-0900'), $z('x', ['partner' => ['id' => 'a1', 'gone' => true]]),
             $z('uso-plan-hourly-20261210-0300'), $b('by-hand')]));
    same('refusals: several at once — only her own (a plan\'s, the older auto-… of a plan, what she made); never his, a tool\'s, an unknown one',
        [null, null, null, null, 'bulk_not_mine', 'bulk_not_mine', 'bulk_not_mine', 'bulk_not_mine'],
        array_map(fn (array $s): ?string => $why($s, 'bulk'), [$z('uso-plan-hourly-20261210-0300'), $z('auto-hourly-20261001-0300'), $z('x', ['guid' => '777']), $b('by-hand'),
            $all[0], $all[5], $z('syncoid_x'), $z('manual-20261001-0900')]));
    $c = $lanes();
    $keys = [];
    foreach ([[$all[1], 'delete'], [$all[0], 'rename'], [$z('autosnap_x'), 'rename'], [$all[0], 'bulk']] as [$s, $what]) {
        $f = snapshotLaneRefusal($s, $what, $c);
        $keys[] = is_string($f['params']['detail'] ?? null) && str_contains($f['params']['detail'], (string) $f['params']['name']);
    }
    $run = ['running' => true] + $c;
    $f = snapshotLaneRefusal($all[0], 'delete', $run);
    same('refusals: every new key says in plain English what and why (`detail`) — an older page shows that through errors.unknown',
        [true, true, true, true, true], [...$keys, str_contains((string) ($f['params']['detail'] ?? ''), 'Mr. Backupsy is at work')]);
    same('refusals: a tool\'s rename names the tool', 'Sanoid', snapshotLaneRefusal($z('autosnap_x'), 'rename', $c)['params']['tool'] ?? null);

    // ---- her state says it for the page: `src` on every snapshot, `newest` on his that stays
    if (testsOffLinux('lanes: the actions on stand-ins')) {
        return;
    }
    $fx = snapLanesFixture('act');
    try {
        $fx['set'](['tank/photos@uso-backup-20261209-0300' => 11, 'tank/photos@uso-backup-20261210-0300' => 12, 'tank/films@uso-backup-20261210-0300' => 13,
            'tank/photos@uso-plan-hourly-20261210-0100' => 21, 'tank/photos@auto-hourly-20261001-0300' => 22, 'tank/photos@manual-old' => 31,
            'tank/photos@autosnap_2026-12-10_daily' => 41, 'tank/appdata@mine-1' => 51, 'tank/appdata@mine-2' => 52, 'tank/appdata@mine-3' => 53,
            'tank/films@mine-1' => 51]);      // the same guid on another dataset: a copy another tool sent there
        $id = fn (string $n): string => "zfs:tank/$n";
        $state = snapshotScan(false);
        snapshotMadeNote([$id('appdata@mine-1'), $id('appdata@mine-2')], $state);
        same('made: what she made is noted in a file of root\'s own beside her record — by guid, with its pool and its dataset',
            [['51', '52'], 'tank', 'tank/appdata', '600'], [array_map('strval', array_keys(snapshotMadeRead()['zfs'])), snapshotMadeRead()['zfs']['51']['pool'] ?? null,
             snapshotMadeRead()['zfs']['51']['ds'] ?? null, substr(sprintf('%o', fileperms(snapshotMadeFile())), -3)]);
        $state = snapshotScan(false);
        $src = [];
        foreach ($state['zfs']['snapshots'] as $s) {
            $src[substr($s['id'], 9)] = $s['src']['lane'] . (empty($s['src']['newest']) ? '' : ' newest');
        }
        ksort($src);
        same('state: every snapshot carries whose it is; his newest where he still backs up is marked (films: off in his settings — free); '
            . 'a copy of one of hers on another dataset is not hers', [
            'appdata@mine-1' => 'hers', 'appdata@mine-2' => 'hers', 'appdata@mine-3' => 'unknown', 'films@mine-1' => 'unknown', 'films@uso-backup-20261210-0300' => 'backup', 'photos@auto-hourly-20261001-0300' => 'hers',
            'photos@autosnap_2026-12-10_daily' => 'tool', 'photos@manual-old' => 'unknown', 'photos@uso-backup-20261209-0300' => 'backup',
            'photos@uso-backup-20261210-0300' => 'backup newest', 'photos@uso-plan-hourly-20261210-0100' => 'hers'], $src);
        check('state: … and the job\'s place (`bulk`, none now)', array_key_exists('bulk', $state) && $state['bulk'] === null);
        chmod(snapshotMadeFile(), 0644);
        same('made: a file others could have written counts for nothing — those are «unknown» again', [], snapshotMadeRead()['zfs']);
        chmod(snapshotMadeFile(), 0600);
        $fx['calls']();
        $fx['record']();

        // delete, straight to the agent
        $r = snapshotDelete([$id('photos@uso-backup-20261210-0300')]);
        same('delete: his newest — refused (engine_newest, with its id), nothing run, nothing in her record',
            [[], [['engine_newest', $id('photos@uso-backup-20261210-0300')]], [], []],
            [$r['deleted'], array_map(fn ($f) => [$f['key'], $f['id'] ?? null], $r['failures']), $fx['calls'](), $fx['record']()]);
        $GLOBALS['snapshotEngine']['running'] = true;
        $r = snapshotDelete([$id('photos@uso-backup-20261209-0300')]);
        same('delete: one of his while a backup runs — refused (engine_running), nothing run', [[], ['engine_running'], []],
            [$r['deleted'], array_column($r['failures'], 'key'), $fx['calls']()]);
        $GLOBALS['snapshotEngine']['running'] = false;
        $r = snapshotDelete([$id('photos@uso-backup-20261209-0300')]);
        same('delete: an older one of his, one at a time — deleted; her record says «deleting» before the destroy and «deleted» after',
            [[$id('photos@uso-backup-20261209-0300')], [], ['zfs destroy tank/photos@uso-backup-20261209-0300'],
             [['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['uso-backup-20261209-0300']],
              ['do' => 'deleted', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['uso-backup-20261209-0300']]]],
            [$r['deleted'], $r['failures'], $fx['calls'](), $fx['record']()]);
        $r = snapshotDelete([$id('films@uso-backup-20261210-0300')]);
        same('delete: his newest on a dataset he no longer backs up — free', [[$id('films@uso-backup-20261210-0300')], []], [$r['deleted'], $r['failures']]);
        $GLOBALS['snapshotEngine']['hired'] = false;
        $state = snapshotScan(false);
        same('delete: he isn\'t hired — his newest is no longer marked', false, !empty(snapshotIndex($state)[$id('photos@uso-backup-20261210-0300')]['src']['newest']));
        $GLOBALS['snapshotEngine']['hired'] = true;
        $fx['calls']();
        $fx['record']();

        // several at once: hers go, everything else is named and stays
        $r = snapshotDelete([$id('photos@uso-plan-hourly-20261210-0100'), $id('photos@auto-hourly-20261001-0300'), $id('photos@manual-old'),
            $id('photos@autosnap_2026-12-10_daily'), $id('photos@uso-backup-20261210-0300')]);
        same('delete, several: her plan\'s two go (the older auto-… name too: her retention as before); the unknown one, the tool\'s and his stay, each named',
            [[$id('photos@uso-plan-hourly-20261210-0100'), $id('photos@auto-hourly-20261001-0300')], ['bulk_not_mine', 'bulk_not_mine', 'bulk_not_mine'],
             ['zfs destroy tank/photos@uso-plan-hourly-20261210-0100,auto-hourly-20261001-0300']],
            [$r['deleted'], array_column($r['failures'], 'key'), $fx['calls']()]);
        $r = snapshotDelete([$id('photos@manual-old')]);
        same('delete: an unknown one, one at a time — deleted', [[$id('photos@manual-old')], []], [$r['deleted'], $r['failures']]);
        $fx['record']();
        file_put_contents($fx['tmp'] . '/fail.txt', "mine-1\n");
        $r = snapshotDelete([$id('appdata@mine-1')]);
        same('delete: a destroy that fails — «deleting», then «kept»: the line before is void', [[], ['command_failed'],
            [['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/appdata', 'names' => ['mine-1']], ['do' => 'kept', 'fs' => 'zfs', 'ds' => 'tank/appdata', 'names' => ['mine-1']]]],
            [$r['deleted'], array_column($r['failures'], 'key'), $fx['record']()]);
        file_put_contents($fx['tmp'] . '/fail.txt', '');
        // review round 2, finding 9: the destroy fails because somebody else destroyed it meanwhile (a plan's retention and
        // the job on the same snapshot) — gone is gone: no «kept», the Night Watchman keeps it as the office's
        file_put_contents($fx['tmp'] . '/race.txt', "mine-3\n");
        $r = snapshotDelete([$id('appdata@mine-3')]);
        same('delete: a destroy that fails on a snapshot gone meanwhile — «deleting» stands, never «kept» for what is no longer listed',
            [[['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/appdata', 'names' => ['mine-3']]], false],
            [$fx['record'](), in_array('tank/appdata@mine-3', $fx['names'](), true)]);
        @unlink($fx['tmp'] . '/race.txt');
        same('delete: … of several a failed destroy named, «kept» says only those still listed', ['mine-1'],
            snapshotStillThere($GLOBALS['snapshotHost']['zfs'], 'tank/appdata', ['mine-3', 'mine-1', 'nope']));
        check('delete: btrfs — «kept» only while the folder is still there', str_contains((string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot.php'),
            "if (file_exists(\$path) || is_link(\$path)) {     // still there (its disk is awake: the delete just ran on it)\n                snapshotRecord(['do' => 'kept', 'fs' => 'btrfs', 'path' => \$path]);"));

        // review round 2, finding 1: she never gives one of his names — create and rename refuse before anything runs
        $fx['calls']();
        $named = [];
        foreach ([fn () => snapshotCreate(['name' => 'uso-backup-20991231-2359', 'targets' => ['zfs:tank/appdata'], 'recursive' => false, 'hold' => false, 'wake' => false], true),
                  fn () => snapshotRename($id('appdata@mine-1'), 'unraidbackup-20991231-2359'),
                  fn () => snapshotRename($id('appdata@mine-2'), 'uso-backup-20991231-2359')] as $do) {
            try {
                $do();
                $named[] = 'done';
            } catch (Problem $p) {
                $named[] = $p->key;
            }
        }
        same('names: create and rename with one of his names — refused (engine_name), nothing run', [['engine_name', 'engine_name', 'engine_name'], []], [$named, $fx['calls']()]);

        // rename and hold, straight to the agent
        $fx['calls']();
        $tried = [];
        foreach ([['rename', 'photos@uso-backup-20261210-0300'], ['rename', 'photos@autosnap_2026-12-10_daily'], ['hold', 'photos@uso-backup-20261210-0300']] as [$do, $n]) {
            try {
                $do === 'rename' ? snapshotRename($id($n), 'keep-it') : snapshotHold($id($n), true);
                $tried[] = 'done';
            } catch (Problem $p) {
                $tried[] = $p->key;
            }
        }
        same('rename, hold: his never renamed or held, a tool\'s never renamed — refused before anything runs',
            [['engine_owns', 'foreign_tool', 'engine_owns'], []], [$tried, $fx['calls']()]);
        $desk = (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot.php');
        check('hold: the refusal is for a new hold only — one she put on his before is still released', str_contains($desk, "if (\$on && (\$refused = snapshotLaneRefusal(\$s, 'hold', \$lanes)) !== null)"));
        check('create: what her page creates is noted as hers; a plan\'s run isn\'t (its names say it)',
            str_contains($desk, "'create'   => fn (array \$r) => snapshotCreate(\$r, true),") && str_contains((string) file_get_contents(OFFICE_DIR . '/agent/lib/snapshotplans.php'), 'snapshotCreate('));

        // her record of what she made: forgets what is gone from an awake pool, keeps a sleeping pool's
        $state = snapshotScan(false);
        snapshotMadeNote([], $state);
        same('made: after a look, what is gone from an awake pool is forgotten (mine-1 and mine-2 are still there)', ['51', '52'], array_map('strval', array_keys(snapshotMadeRead()['zfs'])));
        $gone = $state;
        $gone['zfs']['snapshots'] = array_values(array_filter($state['zfs']['snapshots'], fn ($s) => $s['name'] !== 'mine-2'));
        $asleep = $gone;
        $asleep['zfs']['pools'][0]['asleep'] = true;
        snapshotMadeNote([], $asleep);
        $kept = array_map('strval', array_keys(snapshotMadeRead()['zfs']));
        snapshotMadeNote([], $gone);
        same('made: … a sleeping pool\'s are kept (nobody saw them go), an awake pool\'s forgotten', [['51', '52'], ['51']], [$kept, array_map('strval', array_keys(snapshotMadeRead()['zfs']))]);
    } finally {
        $fx['done']();
    }

    // ---- the page
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/snapshot/desk.js');
    check('page: a ZFS snapshot\'s path under .zfs is offered nowhere — «Copy path» only for btrfs, the properties\' path too',
        str_contains($js, "if (s.fs === 'btrfs' && s.path) items.push({ text: Office.t('common.copy_path')") && substr_count($js, 'common.copy_path') === 1
        && !str_contains($js, 'p.path_hint') && !str_contains($js, 'keep_prefix'));
    check('page: several at once go to the job; an agent that doesn\'t know it deletes as before', str_contains($js, "if (bulk && state && state.bulk !== undefined) bulkStart(")
        && str_contains($js, '`${ID}.bulk_delete`') && str_contains($js, '`${ID}.bulk_status`') && str_contains($js, '`${ID}.bulk_clear`'));
    check('page: a size that isn\'t known is left out — in the selection bar and in the dialog, never a dash',
        str_contains($js, "sub.textContent = sizeKnown(j, selection.size) ? reclaimText(j) : '';") && str_contains($js, 'if (!sizeKnown(j, list.length)) { reclaim.remove(); return; }')
        && !str_contains($js, 'delete.no_estimate'));
    check('page: a stop the user asked for is said plainly, not as a warning',
        str_contains($js, "const calm = !b.failed && (b.state === 'done' || (b.state === 'stopped' && b.why === 'user'));") && str_contains($js, "(b.running ? ' running' : calm ? '' : ' warn')"));
    same('page: its cap is the agent\'s', 1, preg_match('/const BULK_MAX = ' . SNAPSHOT_BULK_MAX . ';/', $js));
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $t = (array) json_decode((string) file_get_contents(OFFICE_WEB . "/desks/snapshot/lang/$lang.json"), true);
        $missing = array_values(array_filter(['errors.engine_newest', 'errors.engine_running', 'errors.engine_owns', 'errors.engine_name', 'errors.foreign_tool', 'errors.bulk_not_mine',
            'errors.bulk_too_many', 'errors.bulk_running'], fn ($k) => !isset($t[$k])));
        same("page ($lang): a text for every refusal", [], $missing);
        // his lock is held by a backup, a restore, a drill or a setup alike: she says he is at work, never which
        check("page ($lang): «his lock is held» names him, not a backup", !preg_match('/backup\b|sauvegarde|copia\b/iu', str_replace('Backups', '', (string) ($t['why.engine_running'] ?? '') . ($t['errors.engine_running'] ?? 'backup'))),
            (string) ($t['why.engine_running'] ?? ''));
    }
}

/**
 * Several of hers at once: the job (snapshot.bulk_delete → atd → `job snapshot-bulk`). What it refuses as a whole, how it
 * works through its list in pieces, what it says when the array stops, she is let go, or it is killed halfway — and that
 * a page opened later still finds how far it got.
 */
function testSnapshotBulkJob(): void
{
    if (testsOffLinux('bulk: the job on stand-ins')) {
        return;
    }
    $fx = snapLanesFixture('bulk');
    try {
        $snaps = ['tank/photos@uso-backup-20261210-0300' => 5, 'tank/photos@manual-old' => 6];
        for ($i = 1; $i <= 60; $i++) {
            $snaps[sprintf('tank/%s@uso-plan-hourly-202612%02d-%02d00', $i % 2 ? 'photos' : 'appdata', 1 + intdiv($i, 24), $i % 24)] = 100 + $i;
        }
        $fx['set']($snaps);
        $mine = array_map(fn ($n) => "zfs:$n", array_keys(array_slice($snaps, 2, null, true)));
        $launched = 0;
        $GLOBALS['snapshotBulkLaunch'] = function () use (&$launched): void {
            $launched++;
        };
        $try = function (array $ids) use (&$launched): array {
            try {
                return ['ok', snapshotBulkStart($ids, false)];
            } catch (Problem $p) {
                return [$p->key, $p->params];
            }
        };

        // what is refused as a whole — nothing queued
        [$key, $p] = $try([...array_slice($mine, 0, 3), 'zfs:tank/photos@manual-old', 'zfs:tank/photos@uso-backup-20261210-0300']);
        same('bulk: one that isn\'t hers among them — the whole request refused, the first named, how many, nothing queued',
            ['bulk_not_mine', 2, 'tank/photos@manual-old', false, 0], [$key, $p['n'] ?? null, $p['name'] ?? null, is_file(snapshotBulkFile()), $launched]);
        $many = array_map(fn ($i) => "zfs:tank/photos@uso-plan-hourly-20200101-$i", range(1000, 1000 + SNAPSHOT_BULK_MAX));
        [$key, $p] = $try($many);
        same('bulk: more than the cap — refused (bulk_too_many with the cap), nothing queued', ['bulk_too_many', SNAPSHOT_BULK_MAX + 1, SNAPSHOT_BULK_MAX, false],
            [$key, $p['n'] ?? null, $p['max'] ?? null, is_file(snapshotBulkFile())]);
        same('bulk: the cap fits what the Night Watchman remembers of her removals', true, SNAPSHOT_BULK_MAX <= WATCH_SNAP_OFFICE_N);
        $GLOBALS['snapshotBulkLaunch'] = function (): void {
            throw new Problem('command_failed', ['detail' => 'no atd']);
        };
        [$key] = $try($mine);
        same('bulk: nobody to start it — said, and never a job left that says «queued»', ['command_failed', false], [$key, is_file(snapshotBulkFile())]);
        $GLOBALS['snapshotBulkLaunch'] = function () use (&$launched): void {
            $launched++;
        };

        // handed over
        [$key, $r] = $try($mine);
        same('bulk: her own — handed over as a job: queued, counted, in her state; the file root\'s own',
            ['ok', 1, 'queued', true, 60, 0, 'queued', '600'],
            [$key, $launched, $r['bulk']['state'] ?? null, $r['bulk']['running'] ?? null, $r['bulk']['total'] ?? null, $r['bulk']['done'] ?? null,
             $r['state']['bulk']['state'] ?? null, substr(sprintf('%o', fileperms(snapshotBulkFile())), -3)]);
        check('bulk: the page\'s short form never carries the list', !isset($r['bulk']['ids']));
        same('bulk: a second one meanwhile — refused (bulk_running); the result can\'t be put away yet either', ['bulk_running', 'bulk_running'],
            [$try(array_slice($mine, 0, 2))[0], (function (): string {
                try {
                    snapshotBulkClear();
                    return 'cleared';
                } catch (Problem $p) {
                    return $p->key;
                }
            })()]);
        same('bulk: queued and never started (atd gone): after a while it counts as interrupted', ['queued', 'interrupted'],
            [snapshotBulkPublic(time() + 10)['state'], snapshotBulkPublic(time() + SNAPSHOT_BULK_QUEUED + 5)['state']]);

        // the job: in pieces, the array stopping between two
        $fx['calls']();
        $fx['record']();
        $pieces = 0;
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => function () use (&$pieces): bool {
            return ++$pieces <= 1;
        }]);
        $b = snapshotBulkPublic();
        same('bulk: the array stops during the job — it ends after the piece at hand: stopped, how far, the rest stays',
            ['stopped', 'array', false, SNAPSHOT_BULK_CHUNK, SNAPSHOT_BULK_CHUNK, 0, 60 - SNAPSHOT_BULK_CHUNK + 2],
            [$b['state'], $b['why'], $b['running'], $b['done'], $b['deleted'], $b['failed'], count($fx['names']())]);
        $rec = $fx['record']();
        same('bulk: before every destroy her record says what is about to go, after it what went',
            [['deleting', 'deleted', 'deleting', 'deleted'], SNAPSHOT_BULK_CHUNK],
            [array_column($rec, 'do'), count(array_merge(...array_column(array_filter($rec, fn ($e) => $e['do'] === 'deleting'), 'names')))]);
        same('bulk: a job that ended is never taken up again', [0, []], [snapshotBulkJob(['hired' => fn (): bool => true, 'array' => fn (): bool => true]), array_slice($fx['calls'](), 2)]);
        same('bulk: its result put away («OK»): none', [true, null], [snapshotBulkClear()['ok'], snapshotBulkPublic()]);

        // the rest: through to the end, one failing, one gone meanwhile, one that turned out not to be hers
        $left = array_values(array_filter($mine, fn ($i) => in_array(substr($i, 4), $fx['names'](), true)));
        [$key] = $try($left);
        $names = $fx['names']();
        $goneName = substr($left[1], 4);
        $fx['set'](array_diff_key(array_flip($names), [$goneName => 1]) + ['tank/photos@uso-plan-gone-20261212-0000' => 999]);
        $job = (array) json_decode((string) file_get_contents(snapshotBulkFile()), true);
        $job['ids'][] = 'zfs:tank/photos@uso-plan-gone-20261212-0000';          // a list someone wrote into: still only her own go
        $job['ids'][] = 'zfs:tank/photos@uso-backup-20261210-0300';
        file_put_contents(snapshotBulkFile(), json_encode($job));
        $failName = substr($left[2], strpos($left[2], '@') + 1);
        file_put_contents($fx['tmp'] . '/fail.txt', "$failName\n");
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => fn (): bool => true]);
        $b = snapshotBulkPublic();
        $keys = array_column($b['failures'], 'key');
        sort($keys);
        same('bulk: through to the end — done; what was gone meanwhile, what isn\'t hers (though in the list) and what ZFS refused are counted and named, never deleted',
            ['done', false, count($left) + 2, true, ['bulk_not_mine', 'bulk_not_mine', 'command_failed', 'snapshot_gone']],
            [$b['state'], $b['running'], $b['done'], $b['deleted'] < count($left) && $b['deleted'] > 0, $keys]);
        check('bulk: … his and the stranger stay', in_array('tank/photos@uso-backup-20261210-0300', $fx['names'](), true) && in_array('tank/photos@uso-plan-gone-20261212-0000', $fx['names'](), true)
            && in_array('tank/photos@manual-old', $fx['names'](), true));
        check('bulk: … her state after the job carries the result for a page opened later', (readJson(deskFile('snapshot'))['bulk']['state'] ?? null) === 'done');
        snapshotBulkClear();
        file_put_contents($fx['tmp'] . '/fail.txt', '');

        // «Stop» on the page: the job ends before its next piece — «stopped by you», with what it had done
        $fresh = array_fill_keys($fx['names'](), 0);
        foreach (array_keys($fresh) as $i => $n) {
            $fresh[$n] = 900 + $i;
        }
        for ($i = 1; $i <= 60; $i++) {
            $fresh[sprintf('tank/films@uso-plan-hourly-202611%02d-%02d00', 1 + intdiv($i, 24), $i % 24)] = 300 + $i;
        }
        $fx['set']($fresh);
        $mine = array_map(fn ($n) => "zfs:$n", array_values(array_filter(array_keys($fresh), fn ($n) => str_contains($n, '@uso-plan-hourly-'))));
        $rest = $mine;
        same('bulk: «Stop» with no job at work — nothing to stop, nothing written', [true, null, false], [snapshotBulkStop()['ok'], snapshotBulkStop()['bulk'], is_file(snapshotBulkStopFile())]);
        $try($rest);
        $before = count($fx['names']());
        $pieces = 0;
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => function () use (&$pieces): bool {
            if (++$pieces === 2) {
                $GLOBALS['snapLanesStop'] = snapshotBulkStop()['bulk'];        // asked while the job works: before its second piece
            }
            return true;
        }]);
        $b = snapshotBulkPublic();
        $asked = $GLOBALS['snapLanesStop'] ?? [];
        unset($GLOBALS['snapLanesStop']);
        same('bulk: «Stop» asked while it works — said as «stopping» at once; the job ends before its next piece: stopped by the user, one piece done, the rest stays',
            [true, true, 'stopped', 'user', false, false, min(SNAPSHOT_BULK_CHUNK, count($rest)), $before - min(SNAPSHOT_BULK_CHUNK, count($rest)), false],
            [$asked['running'] ?? null, $asked['stopping'] ?? null, $b['state'], $b['why'], $b['running'], $b['stopping'], $b['deleted'], count($fx['names']()), is_file(snapshotBulkStopFile())]);
        snapshotBulkClear();
        // a «Stop» left behind for another job is not the next one's
        @mkdir(dirname(snapshotBulkStopFile()), 0700, true);
        file_put_contents(snapshotBulkStopFile(), "20200101-000000-abcdef\n");
        $rest = array_values(array_filter($mine, fn ($i) => in_array(substr($i, 4), $fx['names'](), true)));
        [, $r] = $try(array_slice($rest, 0, 2));
        same('bulk: an older job\'s «Stop» is not the next one\'s', [false, false], [$r['bulk']['stopping'] ?? null, is_file(snapshotBulkStopFile())]);
        @unlink(snapshotBulkFile());

        // killed halfway: the file says «running», nobody holds the lock
        $rest = array_values(array_filter($mine, fn ($i) => in_array(substr($i, 4), $fx['names'](), true)));
        $try($rest);
        $job = (array) json_decode((string) file_get_contents(snapshotBulkFile()), true);
        $job['state'] = 'running';
        $job['done'] = 1;
        $job['pid'] = 4242;
        file_put_contents(snapshotBulkFile(), json_encode($job));
        $b = snapshotBulkPublic();
        same('bulk: killed halfway — «interrupted» with how far it had got, no longer at work; a new job may start, the result may be put away',
            ['interrupted', false, 1, count($rest)], [$b['state'], $b['running'], $b['done'], $b['total']]);
        // … and atd starts it anew (the server is up again): the page has said «what it didn't reach stays» — nothing goes any more
        $fx['calls']();
        $left = count($fx['names']());
        $was = (string) file_get_contents(snapshotBulkFile());
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => fn (): bool => true]);
        same('bulk: a job killed while running and started anew ends there — nothing more deleted, its file as it was, still «interrupted»',
            [[], $left, true, 'interrupted'], [$fx['calls'](), count($fx['names']()), (string) file_get_contents(snapshotBulkFile()) === $was, snapshotBulkPublic()['state'] ?? null]);
        same('bulk: … put away', null, snapshotBulkClear()['state']['bulk']);

        // review round 2, finding 8: started too late — her page has said «interrupted, what it didn't reach stays» since:
        // the job deletes nothing any more
        $try($rest);
        $fx['calls']();
        $left = count($fx['names']());
        $GLOBALS['snapshot'] = null;
        $queuedAt = (int) ((array) json_decode((string) file_get_contents(snapshotBulkFile()), true))['started'];
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => fn (): bool => true, 'now' => $queuedAt + SNAPSHOT_BULK_QUEUED + 5]);
        $late = (array) json_decode((string) file_get_contents(snapshotBulkFile()), true);
        same('bulk: a queued job started after the page called it interrupted — ends without deleting, its file as it was',
            [[], $left, 'queued', 0, 'interrupted'],
            [$fx['calls'](), count($fx['names']()), $late['state'] ?? null, $late['done'] ?? null, snapshotBulkPublic($queuedAt + SNAPSHOT_BULK_QUEUED + 5)['state'] ?? null]);
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => true, 'array' => fn (): bool => false, 'now' => $queuedAt + SNAPSHOT_BULK_QUEUED]);
        same('bulk: … one started in time is taken up', 'stopped', snapshotBulkPublic()['state'] ?? null);
        snapshotBulkClear();

        // review round 2, finding 7: the look at the job's lock never takes it (the job tries it once when atd starts it)
        $probe = new ReflectionFunction('snapshotBulkLocked');
        $body = implode('', array_slice((array) file((string) $probe->getFileName()), $probe->getStartLine() - 1, $probe->getEndLine() - $probe->getStartLine() + 1));
        $held = [snapshotBulkLocked()];
        $lh = fopen(snapshotBulkLock(), 'c');
        flock($lh, LOCK_EX);
        $held[] = snapshotBulkLocked();
        $busy = (desks()['snapshot']['letgo']['busy'])();
        flock($lh, LOCK_UN);
        fclose($lh);
        $held[] = snapshotBulkLocked();
        same('bulk: whether a job holds its lock is looked up (flockHeld()), the lock never taken for it', [[false, true, false], true, false],
            [$held, str_contains($body, 'flockHeld(snapshotBulkLock())'), str_contains($body, 'flock(')]);
        // finding 4: her let-go waits for the job (it ends before its next piece) — her folder is never cleared under it
        same('bulk: while the job holds its lock her let-go waits (bulk_running); after it: free', ['bulk_running', null], [$busy, (desks()['snapshot']['letgo']['busy'])()]);

        // let go while it works: it ends at once and writes nothing into her folder any more
        $try($rest);
        $before = (string) file_get_contents(snapshotBulkFile());
        $fx['calls']();
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => fn (): bool => false, 'array' => fn (): bool => true]);
        $after = (array) json_decode((string) file_get_contents(snapshotBulkFile()), true);
        same('bulk: she is let go — the job ends at once: nothing destroyed, nothing more than «running» written', [[], 'running', 0],
            [$fx['calls'](), $after['state'] ?? null, $after['done'] ?? null]);
        // … let go during a piece (a job of its own: the one above is never taken up again): that piece is done, nothing written after it
        $try($rest);
        $fx['calls']();
        $asked = 0;
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => function () use (&$asked): bool {
            return ++$asked <= 1;
        }, 'array' => fn (): bool => true]);
        $after = (array) json_decode((string) file_get_contents(snapshotBulkFile()), true);
        same('bulk: let go during a piece — the piece at hand is finished, then nothing is written into her folder any more', [true, 'running', 0],
            [count($fx['calls']()) > 0, $after['state'] ?? null, $after['done'] ?? null]);
        @unlink(snapshotBulkFile());
        // finding 4: … and her folder cleared away while a piece runs is never made anew by that piece's lines in her record
        $rest = array_values(array_filter($mine, fn ($i) => in_array(substr($i, 4), $fx['names'](), true)));
        $try($rest);
        $fx['calls']();
        $dir = dirname(snapshotRecordFile());
        $asked = 0;
        $GLOBALS['snapshot'] = null;
        snapshotBulkJob(['hired' => function () use (&$asked, $dir): bool {
            if (++$asked === 1) {
                exec('rm -rf ' . escapeshellarg($dir));        // the let-go's clearing, right after the piece began
                return true;
            }
            return false;
        }, 'array' => fn (): bool => true]);
        clearstatcache();
        same('bulk: let go and her folder cleared during a piece — the piece is finished, her record is not begun anew', [true, false, false],
            [count($fx['calls']()) > 0, is_dir($dir), array_key_exists('snapshotRecordHired', $GLOBALS)]);
        @mkdir($dir, 0700, true);
        snapshotRecord(['do' => 'released', 'ds' => 'tank/photos', 'name' => 'x']);
        check('bulk: … outside the job her record is written as ever (Mr. Backupsy\'s let-go writes there too)', is_file(snapshotRecordFile()));

        // a job file that isn't one
        foreach (['no json' => 'x', 'another version' => json_encode(['v' => 2] + $job), 'an id that is none' => json_encode(['ids' => ['../x']] + $job),
                  'a state she never writes' => json_encode(['state' => 'paused'] + $job)] as $what => $body) {
            file_put_contents(snapshotBulkFile(), $body);
            same("bulk: a job file that isn't one ($what) — none", null, snapshotBulkPublic());
        }
        @unlink(snapshotBulkFile());
    } finally {
        $fx['done']();
    }

    // wiring: the action, the job's name, its lock's line in the RAM folder's list
    $desk = (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot.php');
    check('bulk: «Stop» is the desk\'s action, and the page\'s button', str_contains($desk, "'bulk_stop'   => fn (array \$r) => snapshotBulkStop(),")
        && str_contains((string) file_get_contents(OFFICE_WEB . '/desks/snapshot/desk.js'), '`${ID}.bulk_stop`'));
    check('bulk: the actions and the job are the desk\'s', str_contains($desk, "'bulk_delete' => fn (array \$r) => snapshotBulkStart(snapshotIdList(\$r, 'ids'), boolField(\$r, 'wake'), snapshotSeen(\$r)),")
        && str_contains($desk, "'jobs'    => ['snapshot-bulk' => fn (array \$args) => snapshotBulkJob()],"));
    $lanes = (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot-lanes.php');
    check('bulk: started through atd (it outlives the agent), never as the agent\'s child', str_contains($lanes, "hostLaunch('snapshot-bulk', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'snapshot-bulk'])"));
    $hit = false;
    foreach (array_keys(RUNDIR_FILES) as $pattern) {
        $hit = $hit || preg_match('/^(?:' . $pattern . ')$/D', 'snapshot-bulk.lock') === 1;
    }
    check('bulk: its lock has its line in the RAM folder\'s list', $hit);
}

/**
 * The Night Watchman's reader of her record: «deleting» (written before every destroy) counts like «deleted» — a job
 * killed between the destroy and its «deleted» line never makes him report `snap_gone` — and «kept» (the destroy failed)
 * voids it again, in the same round or a later one.
 */
function testWatchmanSnapIntent(): void
{
    if (testsOffLinux('watchman: her «about to delete» lines')) {
        return;
    }
    $tmp = hardeningTmp('snap-intent');
    mkdir("$tmp/data", 0755);
    $file = "$tmp/data/snapshot/deletes.jsonl";
    $before = $GLOBALS['snapshotRecordFile'] ?? null;
    $GLOBALS['snapshotRecordFile'] = $file;
    try {
        snapshotRecordReady();
        [, $pos] = watchmanSnapRecord($file, null, false);
        snapshotRecord(['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['a', 'b']]);
        snapshotRecord(['do' => 'deleting', 'fs' => 'btrfs', 'path' => '/mnt/disk1/.btrfs-snap/x']);
        [$ev, $pos] = watchmanSnapRecord($file, $pos, false);
        same('intent: «deleting» alone (the job killed right after the destroy) — hers, ZFS and btrfs', [['tank/photos@a', 'tank/photos@b', '/mnt/disk1/.btrfs-snap/x'], []],
            [array_keys($ev['d']), array_keys($ev['k'])]);
        $now = time();
        $office = watchmanSnapOfficeMerge([], $ev, $now);
        same('intent: … remembered as removed by the office', ['tank/photos@a', 'tank/photos@b', '/mnt/disk1/.btrfs-snap/x'], array_keys($office['d']));

        // the destroy failed: «kept» — in a later round it voids what the earlier one remembered
        snapshotRecord(['do' => 'kept', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['a', 'b']]);
        snapshotRecord(['do' => 'kept', 'fs' => 'btrfs', 'path' => '/mnt/disk1/.btrfs-snap/x']);
        [$ev2, $pos] = watchmanSnapRecord($file, $pos, false);
        same('intent: «kept» in a later round — nothing deleted by it, those named as kept', [[], ['tank/photos@a', 'tank/photos@b', '/mnt/disk1/.btrfs-snap/x']],
            [array_keys($ev2['d']), array_keys($ev2['k'])]);
        same('intent: … and what the earlier round remembered as about to go is no longer excused', [], array_keys(watchmanSnapOfficeMerge($office, $ev2, $now)['d'] ?? []));

        // in one round: deleting, kept, then deleting and deleted of one of them (a second try without the busy one)
        snapshotRecord(['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['c', 'd']]);
        snapshotRecord(['do' => 'kept', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['c', 'd']]);
        snapshotRecord(['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['c']]);
        snapshotRecord(['do' => 'deleted', 'fs' => 'zfs', 'ds' => 'tank/photos', 'names' => ['c']]);
        [$ev3, $pos] = watchmanSnapRecord($file, $pos, false);
        same('intent: in one round — the last word counts: c went, d stayed', [['tank/photos@c'], ['tank/photos@d']], [array_keys($ev3['d']), array_keys($ev3['k'])]);

        // two rounds' worth as one (the log's lines carry no «kept»: an older shape is read all the same)
        $sum = watchmanSnapEventsAdd(['d' => ['x' => 1, 'y' => 1], 'r' => [], 'm' => []], ['d' => ['z' => 2], 'r' => [], 'm' => [], 'k' => ['y' => 2]]);
        same('intent: two rounds as one — the later «kept» voids the earlier «about to go»', [['z', 'x'], ['y']], [array_keys($sum['d']), array_keys($sum['k'])]);
        same('intent: … an older shape without «kept» is read all the same', ['b', 'a'], array_keys(watchmanSnapEventsAdd(['d' => ['a' => 1], 'r' => [], 'm' => []], ['d' => ['b' => 1], 'r' => [], 'm' => []])['d']));

        // his round: a snapshot gone after «deleting» alone is no snap_gone; one gone after «kept» is
        $log = "$tmp/agent.log";
        file_put_contents($log, '');
        $paths = ['agent_log' => $log, 'snap_record' => $file];
        $known = watchmanSnaps($paths, null, [], time())['known'];
        snapshotRecord(['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/films', 'names' => ['killed']]);
        snapshotRecord(['do' => 'deleting', 'fs' => 'zfs', 'ds' => 'tank/films', 'names' => ['stayed']]);
        snapshotRecord(['do' => 'kept', 'fs' => 'zfs', 'ds' => 'tank/films', 'names' => ['stayed']]);
        $k2 = watchmanSnaps($paths, $known, [], time())['known'];
        same('intent: his round — what she was about to delete when the job was killed is the office\'s; what a failed destroy kept is not',
            [true, false], [isset($k2['office']['d']['tank/films@killed']), isset($k2['office']['d']['tank/films@stayed'])]);
    } finally {
        if ($before === null) {
            unset($GLOBALS['snapshotRecordFile']);
        } else {
            $GLOBALS['snapshotRecordFile'] = $before;
        }
        hardeningRm($tmp);
    }
}
