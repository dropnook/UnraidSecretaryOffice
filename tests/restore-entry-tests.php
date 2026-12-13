<?php
declare(strict_types=1);

/*
 * From a snapshot's panel to its files (2026-12-13): Mr. Restori's browser on exactly the ZFS snapshot a link names
 * (restore-browse.php rsNamedFrom() and below) and the mark Ms. Snapshotini's page offers it by (snapshot-panel.php
 * snapshotFilesMark()). No pool needed: mount and zfs are stand-ins (snapReadBins()) that note every call.
 */

/**
 * The server of these tests: pool cache — docs (a share, 300 snapshots, a dataset inside it, its other part on disk1),
 * appdata, the office's share and a dataset no share has; Musik a plain folder in the root dataset (130 snapshots);
 * pool sleepy asleep with the share arch. Calls in $tmp/calls, the snapshots ZFS knows in $tmp/zfs (name guid creation).
 */
function restoreEntryServer(string $tmp): void
{
    snapReadBins($tmp);
    $q = fn (string $p) => escapeshellarg("$tmp/$p");
    file_put_contents("$tmp/bin/zfs", "#!/bin/sh\necho \"zfs \$*\" >>{$q('calls')}\nfor last; do :; done\n"
        . "[ -e {$q('broken')} ] && { echo 'internal error: pool I/O is currently suspended' >&2; exit 1; }\n"
        . "line=\$(grep -F \"\$last\t\" {$q('zfs')} | head -1)\n[ -n \"\$line\" ] || { echo \"cannot open '\$last': dataset does not exist\" >&2; exit 1; }\nprintf '%s\\n' \"\$line\"\n");
    chmod("$tmp/bin/zfs", 0755);
    $mnt = "$tmp/mnt";
    $put = function (string $file, string $text): void {
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $text);
    };
    $put("$mnt/cache/docs/2026/bill.pdf", 'live');
    $put("$mnt/cache/docs/inner/x.txt", 'live inner');
    $put("$mnt/cache/Musik/a.mp3", 'live a');
    $put("$mnt/cache/appdata/x", '');
    $put("$mnt/cache/UnraidSecretaryOffice/x", '');
    $put("$mnt/cache/hidden/x", '');
    $put("$mnt/sleepy/arch/x", '');
    $put("$mnt/disk1/docs/other.txt", '');
    @mkdir("$mnt/user", 0755, true);
    foreach (['docs', 'Musik', 'appdata', 'UnraidSecretaryOffice'] as $s) {
        symlink("$mnt/cache/$s", "$mnt/user/$s");
    }
    @mkdir("$tmp/data", 0700, true);
    $known = '';
    for ($i = 1; $i <= 300; $i++) {
        $known .= sprintf("cache/docs@s%03d\t%d\t%d\t%d\n", $i, 7000 + $i, 1790000000 + $i * 3600, 100 + $i);
    }
    for ($i = 1; $i <= 130; $i++) {
        $known .= sprintf("cache@p%03d\t%d\t%d\t%d\n", $i, 9000 + $i, 1790000000 + $i * 3600, 100 + $i);
    }
    file_put_contents("$tmp/zfs", $known . "cache/docs/inner@s001\t8001\t1790003600\t101\nsleepy/arch@a\t5001\t1790000000\t7\n");
    foreach (['cache_docs_s001' => 'the oldest', 'cache_docs_s240' => 'the 61st', 'cache_docs_s300' => 'the newest'] as $snap => $text) {
        $put("$tmp/src/$snap/2026/bill.pdf", $text);
        @mkdir("$tmp/src/$snap/inner", 0755, true);                // a dataset inside: only its empty folder
    }
    symlink('/etc', "$tmp/src/cache_docs_s001/out");
    $put("$tmp/src/cache_docs_inner_s001/x.txt", 'old inner');
    $put("$tmp/src/cache_p001/Musik/b.mp3", 'old b');
    $put("$tmp/src/sleepy_arch_a/x", '');
    $mounts = '';
    foreach (['cache' => 'cache', 'cache/docs' => 'cache/docs', 'cache/docs/inner' => 'cache/docs/inner', 'cache/appdata' => 'cache/appdata',
              'cache/UnraidSecretaryOffice' => 'cache/UnraidSecretaryOffice', 'cache/hidden' => 'cache/hidden', 'sleepy/arch' => 'sleepy/arch'] as $ds => $at) {
        $mounts .= "$ds $mnt/$at zfs rw 0 0\n";
    }
    file_put_contents("$tmp/mounts", $mounts);
    $only = ['shareUseCache' => 'only', 'shareCachePool' => 'cache'];
    $snaps = [];
    for ($i = 1; $i <= 300; $i++) {
        $snaps[] = ['name' => sprintf('s%03d', $i), 'time' => 1790000000 + $i * 3600];
    }
    $settings = ['general' => ['dumps_share' => ['UnraidSecretaryOffice']]];
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], [
        'mounts_file' => "$tmp/mounts", 'snapread_root' => "$tmp/snapread", 'snapread_mnt' => $mnt, 'zfs_bin' => "$tmp/bin/zfs",
        'data' => "$tmp/data/restore", 'job_file' => "$tmp/data/restore-job.json", 'ub_data' => "$tmp/data/unraid-backup", 'sizes_file' => "$tmp/data/restore-sizes.json",
        'users' => fn (array $paths, array $roots): array => [[], []], 'open' => fn (array $paths): array => [], 'vm_disks' => fn (): array => [],
        'settings' => $settings,
        'ctx' => [
            'fs' => ['cache' => 'zfs', 'sleepy' => 'zfs', 'disk1' => 'xfs'],
            'zfs' => ["$mnt/cache" => 'cache', "$mnt/cache/docs" => 'cache/docs', "$mnt/cache/docs/inner" => 'cache/docs/inner', "$mnt/cache/UnraidSecretaryOffice" => 'cache/UnraidSecretaryOffice'],
            'snaps' => ['cache/docs' => $snaps], 'zfs_kept' => [], 'pools_asleep' => [], 'asleep' => ['disk1' => true, 'sleepy' => true], 'prefixes' => ['uso-backup-'],
            'btrfs_dir' => '.btrfs-snap', 'settings' => $settings,
            'cfg' => ['docs' => ['shareUseCache' => 'yes', 'shareCachePool' => 'cache', 'shareInclude' => 'disk1'], 'Musik' => $only, 'appdata' => $only, 'UnraidSecretaryOffice' => $only,
                      'arch' => ['shareCachePool' => 'sleepy'] + $only],
            'mnt' => $mnt, 'user' => "$mnt/user", 'disks' => ['cache' => ['name' => 'cache', 'fsFree' => '1000000'], 'sleepy' => ['name' => 'sleepy', 'fsFree' => '1000000'], 'disk1' => ['name' => 'disk1', 'fsFree' => '1000000']],
            'shares_ini' => ['docs' => [], 'Musik' => ['exclusive' => 'yes'], 'appdata' => ['exclusive' => 'yes'], 'UnraidSecretaryOffice' => ['exclusive' => 'yes'], 'arch' => ['exclusive' => 'yes']],
            'old_shares' => null, 'now' => [],
        ],
        'state' => ['apps' => [], 'vms' => [], 'partners' => [['id' => 'a1b2c3d4', 'name' => 'PartnerNAS', 'units' => [['unit' => 'share:docs', 'snaps' => [['name' => 'x']], 'newest' => 1]]]],
                    'shares_back' => [['name' => 'docs'], ['name' => 'Musik'], ['name' => 'appdata'], ['name' => 'arch']]],
    ]);
}

/** Run $test with restoreEntryServer(): ($tmp, $calls: what was run since the last ask, $left: snapshots still mounted, $key: a Problem's key) */
function withRestoreEntry(string $name, callable $test): void
{
    $tmp = hardeningTmp($name);
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    $saved = $GLOBALS['rs'];
    $oldBin = getenv('OFFICE_PARTNER_BIN');
    putenv("OFFICE_PARTNER_BIN=$tmp/bin");
    try {
        restoreEntryServer($tmp);
        $test($tmp, function () use ($tmp): array {
            $calls = array_values(array_filter(explode("\n", (string) @file_get_contents("$tmp/calls"))));
            @unlink("$tmp/calls");
            return array_map(fn ($c) => (string) preg_replace('#^mount .* (\S+) \S+$#', 'mount $1', (string) preg_replace('#^umount .*$#', 'umount', $c)), $calls);
        }, fn (): array => array_values(array_filter(array_keys(rspMounts()), fn ($k) => str_contains((string) $k, '@'))), function (callable $f): string {
            try {
                $f();
                return 'answered';
            } catch (Problem $p) {
                return $p->key;
            }
        });
    } finally {
        rsSnapReadRelease('*');
        $oldBin === false ? putenv('OFFICE_PARTNER_BIN') : putenv("OFFICE_PARTNER_BIN=$oldBin");
        $GLOBALS['rs'] = $saved;
    }
    hardeningRm($tmp);
}

function testRestoreEntryBrowse(): void
{
    withRestoreEntry('rs-entry', function (string $tmp, callable $calls, callable $left, callable $key): void {
        $list = 'zfs list -Hp -t snapshot -o name,guid,creation,createtxg ';
        $names = fn (array $b): array => array_column($b['entries'], 'name');
        // ---- by its name: no cap, no round over the others, one mount per request, only its own place
        $all = array_column(rsBrowse(['path' => '/mnt/user/docs', 'snap' => 'name:s001'])['moments'], 'id');
        same('entry: the share\'s list stops at 60 — its oldest of 300 isn\'t there by that way', [RS_SNAPS_MAX, 'name:s300', false], [count($all), $all[0] ?? null, in_array('name:s001', $all, true)]);
        $calls();
        $b = rsBrowse(['zsnap' => 'cache/docs@s001', 'guid' => '7001']);
        same('entry: the 300th of 300 opens by its name — asked for alone, mounted once, unmounted again', [true, ['2026', 'inner', 'out'], [$list . 'cache/docs@s001', 'mount cache/docs@s001', 'umount'], []],
            [$b['here'], $names($b), $calls(), $left()]);
        same('entry: … the one moment, its time from ZFS; the share\'s sleeping disk and its partner not spoken of', [['name:s001'], 'name:s001', 1790003600, ['cache'], [], [], '/mnt/user/docs', 'share'],
            [array_column($b['moments'], 'id'), $b['snap'], $b['moment']['time'], $b['moment']['bases'], $b['asleep'], $b['at_partner'], $b['root'], $b['owner']['kind']]);
        $b = rsBrowse(['zsnap' => 'cache/docs@s240', 'rel' => '2026']);
        same('entry: the 61st, a folder down: one mount again', [['bill.pdf'], [$list . 'cache/docs@s240', 'mount cache/docs@s240', 'umount']], [$names($b), $calls()]);
        $b = rsBrowse(['zsnap' => 'cache/docs@s001', 'rel' => 'nothere']);
        $o = rsBrowse(['zsnap' => 'cache/docs@s001', 'rel' => 'out']);
        same('entry: a folder it doesn\'t hold — said so; a link out of it never followed', [[false, false], [false, true], []], [[$b['here'], $b['link']], [$o['here'], $o['link']], $left()]);
        $calls();
        $b = rsBrowse(['zsnap' => 'cache/docs@s001', 'rel' => 'inner']);
        same('entry: a dataset inside — its own snapshot of the same name, that one alone', [['x.txt'], [$list . 'cache/docs@s001', $list . 'cache/docs/inner@s001', 'mount cache/docs/inner@s001', 'umount']], [$names($b), $calls()]);

        // ---- a plain folder of a root dataset
        $b = rsBrowse(['zsnap' => 'cache@p001', 'share' => 'Musik', 'guid' => '9001']);
        same('entry: a plain folder in the pool\'s oldest of 130 — one mount, nothing of the pool beside it', ['/mnt/user/Musik', ['b.mp3'], [$list . 'cache@p001', 'mount cache@p001', 'umount']], [$b['root'], $names($b), $calls()]);
        same('entry: … never out of that folder', 'unknown_target', $key(fn () => rsBrowse(['zsnap' => 'cache@p001', 'share' => 'Musik', 'rel' => '../docs'])));
        same('entry: a folder that is a dataset of its own by now is refused', 'restore_browse_own_dataset', $key(fn () => rsBrowse(['zsnap' => 'cache@p001', 'share' => 'docs'])));

        // ---- refused, with nothing looked at
        same('entry: a root dataset without a folder, a folder for a share\'s dataset, the office\'s share (both ways), a dataset no share has, one that isn\'t mounted',
            array_fill(0, 6, 'restore_browse_not_share'),
            [$key(fn () => rsBrowse(['zsnap' => 'cache@p001'])), $key(fn () => rsBrowse(['zsnap' => 'cache/docs@s001', 'share' => 'Musik'])), $key(fn () => rsBrowse(['zsnap' => 'cache/UnraidSecretaryOffice@s001'])),
             $key(fn () => rsBrowse(['zsnap' => 'sleepy/UnraidSecretaryOffice@s001', 'share' => 'UnraidSecretaryOffice'])), $key(fn () => rsBrowse(['zsnap' => 'cache/hidden@s001'])), $key(fn () => rsBrowse(['zsnap' => 'cache/gone@s001']))]);
        same('entry: what is no snapshot\'s name, guid or folder', array_fill(0, 6, 'unknown_target'),
            [$key(fn () => rsBrowse(['zsnap' => 'cache/docs'])), $key(fn () => rsBrowse(['zsnap' => '-r@s001'])), $key(fn () => rsBrowse(['zsnap' => "cache/docs@s\n001"])), $key(fn () => rsBrowse(['zsnap' => 'cache/docs@s001', 'guid' => '7x'])),
             $key(fn () => rsBrowse(['zsnap' => 'cache@p001', 'share' => '..'])), $key(fn () => rsBrowse(['zsnap' => 'cache@p001', 'share' => 'Musik/x']))]);
        same('entry: … none of it asked ZFS or mounted anything', [], $calls());
        $b = [$key(fn () => rsBrowse(['zsnap' => 'cache/docs@s001', 'guid' => '7002'])), $key(fn () => rsBrowse(['zsnap' => 'cache/docs@gone', 'guid' => '7002']))];
        same('entry: another snapshot under the name, none of that name — said apart, nothing mounted', [['restore_snapshot_other', 'restore_snapshot_gone'], [$list . 'cache/docs@s001', $list . 'cache/docs@gone']], [$b, $calls()]);
        $b = [$key(fn () => rsBrowse(['zsnap' => 'cache/docs@s100']))];            // ZFS knows it, the mount fails
        touch("$tmp/broken");
        $b[] = $key(fn () => rsBrowse(['zsnap' => 'cache/docs@s001']));
        unlink("$tmp/broken");
        same('entry: a mount that fails, a ZFS that doesn\'t answer — neither is «not in it» or «gone»', ['restore_peek_failed', 'restore_peek_failed'], $b);
        $calls();

        // ---- its pool asleep: named alone, nothing asked; woken on the click
        $b = rsBrowse(['zsnap' => 'sleepy/arch@a', 'guid' => '5001']);
        same('entry: its pool asleep — that pool named, ZFS not asked, nothing mounted', [['sleepy'], null, [], []], [$b['asleep'], $b['moment'], $b['entries'], $calls()]);
        $b = rsBrowse(['zsnap' => 'sleepy/arch@a', 'wake' => true]);
        same('entry: … woken on the click, that pool alone', [['sleepy'], [], ['x'], [$list . 'sleepy/arch@a', 'mount sleepy/arch@a', 'umount']], [$b['woken'], $b['asleep'], $names($b), $calls()]);
        check('entry: the browse of a named snapshot lists no pool', str_contains((string) file_get_contents(OFFICE_DIR . '/agent/desks/restore-browse.php'), "rsContext(\$settings, optText(\$r, 'zsnap') === '')"));
    });
}

function testRestoreEntryPick(): void
{
    withRestoreEntry('rs-pick', function (string $tmp, callable $calls, callable $left, callable $key): void {
        $ask = ['kind' => 'pick', 'zsnap' => 'cache/docs@s001', 'guid' => '7001', 'items' => ['2026/bill.pdf']];
        // ---- what goes into the share may touch its other parts: the sleeping one is said; into the restore folder it isn't
        $p = rsPlan(['mode' => 'copy'] + $ask);
        same('entry: a copy beside it while the share\'s other disk sleeps — said, whether it is there now not claimed', [['restore_asleep', ['base' => 'disk1']], ['disk1'], null, true],
            [[$p['blockers'][0]['key'] ?? null, $p['blockers'][0]['params'] ?? null], $p['options']['asleep'], $p['options']['items'][0]['there'], $p['options']['items'][0]['found']]);
        $p = rsPlan(['mode' => 'folder'] + $ask);
        same('entry: … into the restore folder: nothing in the way', [[], [], 1], [$p['blockers'], $p['options']['asleep'], count($p['steps'])]);
        $p = rsPlan(['mode' => 'copy', 'wake' => true] + $ask);
        same('entry: … woken on the tick', [[], ['disk1']], [$p['blockers'], $p['options']['woken']]);
        $calls();

        // ---- the plan and the copy: the same snapshot by name and guid
        $GLOBALS['rs']['ctx']['asleep']['disk1'] = false;
        $p = rsPlan(['mode' => 'copy'] + $ask);
        $step = $p['steps'][0] ?? [];
        $to = "$tmp/mnt/user/docs/2026/bill.pdf.restored-$p[stamp]";
        same('entry: the plan names the snapshot and its guid, its file beside the original', [[], 'cache/docs@s001', ['cache/docs@s001' => '7001'], $to, ["$tmp/mnt/cache/docs/.zfs/snapshot/s001/2026/bill.pdf"]],
            [$p['blockers'], $p['target']['zsnap'] ?? null, $step['guids'] ?? null, $step['to'] ?? null, $step['sources'] ?? null]);
        same('entry: … one mount for it, let go', [1, []], [count(array_filter($calls(), fn ($c) => str_starts_with($c, 'mount '))), $left()]);
        same('entry: a pick of another snapshot under the name, of one that is gone — refused', ['restore_snapshot_other', 'restore_snapshot_gone'],
            [$key(fn () => rsPlan(['mode' => 'copy', 'guid' => '7002'] + $ask)), $key(fn () => rsPlan(['mode' => 'copy', 'zsnap' => 'cache/docs@gone'] + $ask))]);
        $n = 0;
        $run = function () use (&$p, &$n): array {
            $id = "20261213-12000" . ++$n . '-aa00';
            rsPrivateDir(rsData());
            rsPrivateDir(rsDir($id));
            $j = rsJournalNew($id, $p);
            $r = rsStep($j, 0);
            hardeningRm(rsDir($id));                // only the step is run: no unfinished restore left behind
            hardeningRm($GLOBALS['rs']['job_file']);
            return $r;
        };
        $known = (string) file_get_contents("$tmp/zfs");
        file_put_contents("$tmp/zfs", str_replace("cache/docs@s001\t7001", "cache/docs@s001\t7999", $known));
        $r = $run();
        clearstatcache();
        same('entry: another snapshot under the name since the preview — stopped before anything is copied, nothing left mounted', ['failed', 'snapshot_other', false, []],
            [$r['state'], $r['note'] ?? null, file_exists($to), $left()]);
        touch("$tmp/broken");
        $r = $run();
        unlink("$tmp/broken");
        clearstatcache();
        same('entry: … the same when ZFS doesn\'t say which one it is', ['failed', 'snapshot_other', false, []], [$r['state'], $r['note'] ?? null, file_exists($to), $left()]);
        file_put_contents("$tmp/zfs", $known);
        $r = $run();
        clearstatcache();
        same('entry: the copy — the old file beside the one in use, nothing left mounted', ['ok', 'the oldest', 'live', []],
            [$r['state'], (string) @file_get_contents($to), (string) file_get_contents("$tmp/mnt/cache/docs/2026/bill.pdf"), $left()]);
        same('entry: … every text of it is there', [], array_values(array_filter(['errors.restore_browse_own_dataset', 'errors.restore_snapshot_gone', 'errors.restore_snapshot_other', 'sn.snapshot_other', 'fb.named', 'fb.not_here_named'],
            fn ($k) => !isset((readJson(OFFICE_WEB . '/desks/restore/lang/de.json') ?? [])[$k]))));

        // ---- a dataset inside, picked whole: from its own snapshot
        $p = rsPlan(['mode' => 'folder', 'items' => ['inner']] + $ask);
        same('entry: a dataset inside picked whole — from its own snapshot', [[], ["$tmp/mnt/cache/docs/inner/.zfs/snapshot/s001"]], [$p['blockers'], $p['steps'][0]['sources'] ?? null]);
        $r = $run();
        clearstatcache();
        same('entry: … and copied', ['ok', 'old inner'], [$r['state'], (string) @file_get_contents(($p['steps'][0]['to'] ?? '') . '/x.txt')]);
    });
}

/**
 * A dataset mounted inside the one a moment is of (the review of round 4): its snapshot of the same name is that moment only
 * when it was taken with it — F1; none of that moment: the folder as it lay in the snapshot itself — F2; a pool asleep is
 * never asked, also that of a dataset mounted inside another pool — F3; two datasets on one mountpoint.
 */
function testRestoreEntryInner(): void
{
    withRestoreEntry('rs-inner', function (string $tmp, callable $calls, callable $left, callable $key): void {
        $mnt = "$tmp/mnt";
        $known = (string) file_get_contents("$tmp/zfs");
        $inner = fn (string $line) => file_put_contents("$tmp/zfs", str_replace("cache/docs/inner@s001\t8001\t1790003600\t101\n", $line, $known));
        $ask = ['zsnap' => 'cache/docs@s001', 'guid' => '7001'];
        $pick = ['kind' => 'pick', 'items' => ['inner/x.txt'], 'mode' => 'folder'] + $ask;
        $usual = ['path' => '/mnt/user/docs', 'snap' => 'name:s001'];
        $names = fn (array $b): array => array_column($b['entries'], 'name');
        $GLOBALS['rs']['ctx']['snaps']['cache/docs'] = [['name' => 's001', 'time' => 1790003600]];
        $GLOBALS['rs']['ctx']['snaps']['cache/docs/inner'] = [['name' => 's001', 'time' => 1790003600]];

        // ---- taken with it, by one command or one after the other: the same moment, its own time, its guid in the step
        foreach (['one command (the same txg), its time an hour on' => ["1790007200\t101", 1790007200], 'one after the other, 60 s' => ["1790003660\t140", 1790003660]] as $how => [$at, $time]) {
            $inner("cache/docs/inner@s001\t8001\t$at\n");
            $b = rsBrowse(['rel' => 'inner'] + $ask);
            same("inner: $how — its files, its own time", [['x.txt'], $time, $time, null], [$names($b), $b['moment']['time'], $b['moments'][0]['time'], $b['own_dataset']]);
            $p = rsPlan($pick);
            same("inner: $how — its own guid in the step, its own time in the preview", [[], ['cache/docs/inner@s001' => '8001'], $time], [$p['blockers'], $p['steps'][0]['guids'] ?? null, $p['moment']['time']]);
            $b = rsBrowse(['rel' => 'inner'] + $usual);
            same("inner, his usual browser: $how — its files, its own time", [['x.txt'], $time, null], [$names($b), $b['moment']['time'], $b['own_dataset']]);
            $p = rsPlan(['kind' => 'pick', 'items' => ['inner/x.txt'], 'mode' => 'folder', 'wake' => true] + $usual);
            same("inner, his usual browser: $how — its guid in the step", [[], ['cache/docs/inner@s001' => '8001']], [$p['blockers'], $p['steps'][0]['guids'] ?? null]);
        }
        $p = rsPlan(['items' => ['2026/bill.pdf', 'inner/x.txt']] + $pick);
        same('inner: picked together with a file beside it — each its own guid, the other time said at its line', [['7001', '8001'], 1790003600, [null, 1790003660]],
            [array_map(fn ($s) => array_values($s['guids'] ?? [])[0] ?? null, $p['steps']), $p['moment']['time'], array_map(fn ($i) => $i['time'] ?? null, $p['options']['items'])]);

        // ---- the engine's own run: known by its stamp, however long it took from one pool to the next
        $run = 'uso-backup-20260920-0100';
        file_put_contents("$tmp/zfs", "cache/docs@$run\t7900\t1789858800\t60\ncache/docs/inner@$run\t8900\t1789859400\t90\n", FILE_APPEND);
        mkdir("$tmp/src/cache_docs_inner_$run", 0755, true);
        file_put_contents("$tmp/src/cache_docs_inner_$run/x.txt", 'run');
        $b = rsBrowse(['zsnap' => "cache/docs@$run", 'rel' => 'inner']);
        same("inner: the engine's run, ten minutes on — by its stamp the same", [['x.txt'], 1789859400], [$names($b), $b['moment']['time']]);

        // ---- the same name, another moment: never shown as this one
        $inner("cache/docs/inner@s001\t8001\t1790003661\t140\n");
        $calls();
        $b = rsBrowse(['rel' => 'inner'] + $ask);
        same('inner: the same name 61 s later, an empty folder in the snapshot itself — a dataset of its own, nothing of it shown', [false, [], 'docs/inner', ['mount cache/docs@s001']],
            [$b['here'], $names($b), $b['own_dataset'], array_values(preg_grep('/^mount/', $calls()))]);
        same('inner: … a pick of it refused, said once', [[['key' => 'restore_browse_own_dataset', 'params' => ['share' => 'docs/inner']]], []], (function () use ($pick): array {
            $p = rsPlan(['items' => ['inner/x.txt', 'inner/y.txt']] + $pick);
            return [$p['blockers'], $p['steps']];
        })());
        $b = rsBrowse(['rel' => 'inner'] + $usual);
        same('inner, his usual browser: another moment under the name — the same', [false, [], 'docs/inner'], [$b['here'], $names($b), $b['own_dataset']]);
        $p = rsPlan(['kind' => 'pick', 'items' => ['inner/x.txt'], 'mode' => 'folder', 'wake' => true] + $usual);
        same('inner, his usual browser: … a pick of it refused', [['restore_browse_own_dataset'], []], [array_column($p['blockers'], 'key'), $p['steps']]);

        // ---- no snapshot of that moment: the folder as it lay in the snapshot itself
        $inner('');
        same('inner: none of that name, an empty folder — a dataset of its own, not «not in it»', 'docs/inner', rsBrowse(['rel' => 'inner'] + $ask)['own_dataset']);
        mkdir("$tmp/src/cache_docs_s001/inner/sub", 0755, true);
        file_put_contents("$tmp/src/cache_docs_s001/inner/plain.txt", 'as it lay there');
        $b = rsBrowse(['rel' => 'inner'] + $ask);
        same('inner: a plain folder then, a dataset since — its files out of the snapshot itself', [['sub', 'plain.txt'], null, 1790003600], [$names($b), $b['own_dataset'], $b['moment']['time']]);
        $p = rsPlan(['items' => ['inner/plain.txt']] + $pick);
        same('inner: … and picked from it, by its guid', [[], ['cache/docs@s001' => '7001'], ["$mnt/cache/docs/.zfs/snapshot/s001/inner/plain.txt"]], [$p['blockers'], $p['steps'][0]['guids'] ?? null, $p['steps'][0]['sources'] ?? null]);
        $inner("cache/docs/inner@s001\t8001\t1790090000\t900\n");
        same('inner: … the same with a later snapshot of that name on the new dataset', ['sub', 'plain.txt'], $names(rsBrowse(['rel' => 'inner'] + $ask)));
        hardeningRm("$tmp/src/cache_docs_s001/inner");
        $b = rsBrowse(['rel' => 'inner'] + $ask);
        same('inner: not there at all then — not in this snapshot', [false, null], [$b['here'], $b['own_dataset']]);
        mkdir("$tmp/src/cache_docs_s001/inner", 0755, true);
        $inner("cache/docs/inner@s001\t8001\t1790003600\t101\n");

        // ---- his usual browser: a dataset inside ticked whole is refused as ever
        $p = rsPlan(['kind' => 'pick', 'items' => ['inner'], 'mode' => 'folder', 'wake' => true] + $usual);
        same('inner, his usual browser: ticked whole — refused as before', [['restore_browse_link'], false, []], [array_column($p['blockers'], 'key'), $p['options']['items'][0]['found'], $p['steps']]);

        // ---- a dataset of a pool asleep, mounted inside an awake one: that pool named, never asked; woken on the click
        mkdir("$mnt/cache/docs/far", 0755, true);
        file_put_contents("$tmp/mounts", "sleepy/far $mnt/cache/docs/far zfs rw 0 0\n", FILE_APPEND);
        file_put_contents("$tmp/zfs", "sleepy/far@s001\t5002\t1790003600\t55\n", FILE_APPEND);
        mkdir("$tmp/src/sleepy_far_s001", 0755, true);
        file_put_contents("$tmp/src/sleepy_far_s001/f.txt", 'far');
        $calls();
        foreach (['named itself' => ['zsnap' => 'sleepy/far@s001'], 'inside the one named' => ['rel' => 'far'] + $ask] as $how => $r) {
            $GLOBALS['rs']['ctx']['asleep']['sleepy'] = true;
            $b = rsBrowse($r);
            same("inner: a sleeping pool's dataset inside an awake pool, $how — its pool named, nothing asked", [['sleepy'], null, []], [$b['asleep'], $b['moment'], $calls()]);
            $b = rsBrowse($r + ['wake' => true]);
            same("inner: … $how, woken on the click", [['sleepy'], [], ['f.txt']], [$b['woken'], $b['asleep'], $names($b)]);
            $calls();
        }

        // ---- two datasets on one mountpoint: the one mounted is the one named, or nothing
        file_put_contents("$tmp/mounts", "cache/over $mnt/cache/docs zfs rw 0 0\n", FILE_APPEND);
        file_put_contents("$tmp/zfs", "cache/over@s001\t6001\t1790003600\t101\n", FILE_APPEND);
        $calls();
        same('inner: two datasets on one mountpoint — refused, neither read', ['restore_browse_not_share', 'restore_browse_not_share', []],
            [$key(fn () => rsBrowse(['zsnap' => 'cache/over@s001'])), $key(fn () => rsBrowse($ask)), array_values(preg_grep('/^mount/', $calls()))]);
        same('inner: nothing left mounted', [], $left());
    });
}

/** The copy of a file in a dataset inside: another snapshot under its name since the preview, or another dataset there — stopped */
function testRestoreEntryInnerCopy(): void
{
    withRestoreEntry('rs-inner-copy', function (string $tmp, callable $calls, callable $left): void {
        $GLOBALS['rs']['ctx']['snaps']['cache/docs/inner'] = [['name' => 's001', 'time' => 1790003600]];
        $GLOBALS['rs']['ctx']['snaps']['cache/docs'] = [['name' => 's001', 'time' => 1790003600]];
        $known = (string) file_get_contents("$tmp/zfs");
        $mounts = (string) file_get_contents("$tmp/mounts");
        mkdir("$tmp/src/cache_other_s001", 0755, true);
        file_put_contents("$tmp/src/cache_other_s001/x.txt", 'another dataset');
        $n = 0;
        foreach (['named' => ['zsnap' => 'cache/docs@s001', 'guid' => '7001'], 'his usual browser' => ['path' => '/mnt/user/docs', 'snap' => 'name:s001', 'wake' => true]] as $how => $from) {
            $p = rsPlan(['kind' => 'pick', 'items' => ['inner/x.txt'], 'mode' => 'folder'] + $from);
            rsSnapReadRelease();                            // a look's, let go by the tick
            $run = function () use (&$p, &$n): array {
                $id = '20261213-13000' . ++$n . '-aa00';
                rsPrivateDir(rsData());
                rsPrivateDir(rsDir($id));
                $j = rsJournalNew($id, $p);
                $r = rsStep($j, 0);
                hardeningRm(rsDir($id));
                hardeningRm($GLOBALS['rs']['job_file']);
                clearstatcache();
                return [$r['state'], $r['note'] ?? null, (string) @file_get_contents($p['steps'][0]['to'])];
            };
            file_put_contents("$tmp/zfs", str_replace("inner@s001\t8001", "inner@s001\t8999", $known));
            same("inner copy, $how: another snapshot of the dataset inside since the preview — stopped, nothing copied", [['failed', 'snapshot_other', ''], []], [$run(), $left()]);
            file_put_contents("$tmp/zfs", $known . "cache/other@s001\t8001\t1790003600\t101\n");
            file_put_contents("$tmp/mounts", "cache/other $tmp/mnt/cache/docs/inner zfs rw 0 0\n$mounts");
            same("inner copy, $how: another dataset on that mountpoint since — stopped, nothing copied", [['failed', 'snapshot_other', ''], []], [$run(), $left()]);
            file_put_contents("$tmp/zfs", $known);
            file_put_contents("$tmp/mounts", $mounts);
            same("inner copy, $how: the file as it was then", [['ok', null, 'old inner'], []], [$run(), $left()]);
            hardeningRm($p['steps'][0]['to']);
        }
    });
}

/** Which of her ZFS datasets and btrfs snapshots carry `files` */
function testSnapshotFilesMark(): void
{
    $vol = fn (string $name, array $x = []): array => ['id' => "zfs:$name", 'name' => $name, 'type' => 'filesystem'] + $x;
    $folder = fn (string $ds, string $place): array => ['place' => $place, 'kind' => 'folder', 'ds' => $ds];
    $btrfs = [];
    for ($i = 1; $i <= 70; $i++) {
        $btrfs[] = ['ds' => '/mnt/disk3', 'path' => sprintf('/mnt/disk3/.btrfs-snap/uso-plan-x-%03d', $i)];
    }
    $btrfs[] = ['ds' => '/mnt/disk3', 'path' => '/mnt/disk3/elsewhere/zz', 'files' => true];
    $state = [
        'cover' => ['names' => ['docs', 'Musik', 'Filme', 'place', 'arch', 'odd+name', 'UnraidSecretaryOffice'], 'places' => ['cache' => [], 'disk2' => [], 'sleepy' => []],
                    'shares' => [['name' => 'docs', 'places' => [['place' => 'cache', 'kind' => 'dataset', 'ds' => 'cache/docs'], $folder('disk2', 'disk2')]], ['name' => 'Musik', 'places' => [$folder('cache', 'cache'), ['place' => 'disk3', 'kind' => 'disk']]],
                                 ['name' => 'Filme', 'places' => [$folder('cache', 'cache')]], ['name' => 'place', 'places' => [$folder('cache', 'cache')]], ['name' => 'odd+name', 'places' => [$folder('cache', 'cache')]]]],
        'zfs' => ['volumes' => [$vol('cache'), $vol('cache/docs'), $vol('cache/docs/inner'), $vol('cache/UnraidSecretaryOffice', ['files' => true]), $vol('cache/place'), $vol('cache/hidden'), $vol('cache/away', ['mount' => '/mnt/cache/docs', 'files' => true]),
                                $vol('cache/vm', ['type' => 'volume']), $vol('cache/copy', ['partner' => ['id' => 'a']]), $vol('disk2'), $vol('sleepy/arch'), $vol('backup/docs')]],
        'btrfs' => ['snapshots' => $btrfs],
    ];
    $mounts = ['/mnt/cache' => 'cache', '/mnt/cache/docs' => 'cache/docs', '/mnt/cache/docs/inner' => 'cache/docs/inner', '/mnt/cache/UnraidSecretaryOffice' => 'cache/UnraidSecretaryOffice', '/mnt/cache/place' => 'cache/place',
               '/mnt/cache/hidden' => 'cache/hidden', '/mnt/cache/Musik' => 'cache/copy', '/mnt/disk2' => 'disk2', '/mnt/sleepy/arch' => 'sleepy/arch', '/mnt/addons/docs' => 'backup/docs'];
    $s = snapshotFilesMark($state, $mounts, ['UnraidSecretaryOffice', 'place'], '.btrfs-snap');
    same('files: a share\'s dataset (one inside it, one on a sleeping pool too), a root dataset with its plain folders — not the office\'s share, the backup place, a dataset no share has, one that isn\'t mounted, a zvol, a partner\'s copy, one mounted elsewhere',
        ['cache' => ['Musik', 'Filme'], 'cache/docs' => true, 'cache/docs/inner' => true, 'disk2' => ['docs'], 'sleepy/arch' => true],
        array_column(array_filter($s['zfs']['volumes'], fn ($v) => isset($v['files'])), 'files', 'name'));
    $on = array_keys(array_filter($s['btrfs']['snapshots'], fn ($x) => !empty($x['files'])));
    same('files: btrfs — only those his page lists: his folder, the newest of the disk', [RS_SNAPS_MAX, 10, 69], [count($on), $on[0], end($on)]);
    $s = snapshotFilesMark($state, $mounts, [], 'other-dir');
    same('files: … another folder in the settings: none of these', 0, count(array_filter($s['btrfs']['snapshots'], fn ($x) => !empty($x['files']))));
    same('files: nothing known of the shares: nothing offered', [], array_filter(snapshotFilesMark(['cover' => null] + $state, $mounts, [], 'x')['zfs']['volumes'], fn ($v) => isset($v['files'])));
    same('files: the two numbers she goes by are his', [RS_SHARE_NAME, RS_SNAPS_MAX], [SNAPSHOT_FILES_SHARE, SNAPSHOT_FILES_LAST]);

    // what the mark says is what he takes
    $demo = readJson(OFFICE_DIR . '/tests/ui/demo/snapshot-panel.json');
    $at = [];
    foreach ($demo['zfs']['volumes'] as $v) {
        if (is_string($v['mount'] ?? null)) {
            $at[$v['mount']] = $v['name'];
        }
    }
    same('files: the demo state carries what her scan would put there', [$demo['zfs']['volumes'], $demo['btrfs']['snapshots']], (function () use ($demo, $at): array {
        $s = snapshotFilesMark($demo, $at, [BACKUP_OFFICE_SHARE], SNAPSHOT_BTRFS_DIR);
        return [$s['zfs']['volumes'], $s['btrfs']['snapshots']];
    })());
    check('files: her scan puts the mark on, from the mount table', (bool) preg_match('/\$state\[\'cover\'\] = snapshotCoverScan\([^\n]+\n\s+\$state = snapshotFilesMark\(\$state, snapshotCoverMounts\(\), snapshotCoverSkip\(\),/', (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot.php')));
}
