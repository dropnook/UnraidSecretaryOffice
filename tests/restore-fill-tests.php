<?php
declare(strict_types=1);

/*
 * A whole share back into an empty share (agent/desks/restore-fill.php, USB piece F3): the plan for any number of entries,
 * the copy, the copy that broke off and goes on, and rsync's exit 23 from a backup target read by name. Pools are folders,
 * /mnt/user/<share> a link to its pool (an exclusive share) or a folder of its own; rsync, find and sync are the real ones.
 */

/**
 * The server: pool hazel with the empty share $share and its snapshot manual-f, what $fill($snapshotFolder) puts there.
 * Returns {ctx, owner, snap, live, user, stop}; $stop() clears everything away.
 */
function fillServer(string $tmp, callable $fill, array $more = []): array
{
    exec('rm -rf ' . escapeshellarg($tmp));
    $mnt = "$tmp/mnt";
    @mkdir("$tmp/data/unraid-backup/state", 0700, true);
    file_put_contents("$tmp/var.ini", "fsState=\"Started\"\n");
    file_put_contents("$tmp/boot", "boot-1\n");
    $snap = "$mnt/hazel/zzfill/.zfs/snapshot/manual-f";
    @mkdir($snap, 0755, true);
    chmod($snap, 0777);                                              // the share's own top folder as here: testRestoreShareRoot has it otherwise
    @mkdir("$mnt/user", 0755, true);
    chmod("$mnt/hazel/zzfill", 0777);
    symlink("$mnt/hazel/zzfill", "$mnt/user/zzfill");
    $fill($snap);
    $ctx = array_replace([
        'fs' => ['hazel' => 'zfs'], 'zfs' => ["$mnt/hazel/zzfill" => 'zz-hazel/zzfill'],
        'snaps' => ['zz-hazel/zzfill' => [['name' => 'manual-f', 'time' => (int) strtotime('2026-12-13 15:00')]]],
        'asleep' => [], 'prefixes' => ['uso-backup-'], 'btrfs_dir' => '.btrfs-snap', 'settings' => [],
        'cfg' => ['zzfill' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']],
        'mnt' => $mnt, 'user' => "$mnt/user", 'disks' => ['hazel' => ['name' => 'hazel', 'fsFree' => '100000000']],
        'shares_ini' => ['zzfill' => ['exclusive' => 'yes']], 'old_shares' => "$tmp/none", 'now' => [],
    ], $more);
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['data' => "$tmp/data/restore", 'job_file' => "$tmp/data/restore-job.json", 'ub_data' => "$tmp/data/unraid-backup",
        'sizes_file' => "$tmp/data/restore-sizes.json", 'users' => fn (array $paths, array $roots): array => [['zz-app'], []], 'ratios' => fn (array $s): array => [],
        'compresses' => fn (string $ds): bool => false, 'var_ini' => "$tmp/var.ini", 'boot_id' => "$tmp/boot", 'vm_disks' => fn (): array => [],
        'fill_ctx' => fn (): array => ['now' => []] + $ctx]);
    $GLOBALS['rsStop'] = false;
    return ['ctx' => $ctx, 'owner' => ['kind' => 'share', 'name' => 'zzfill', 'id' => 'zzfill', 'vm_state' => null], 'snap' => $snap, 'live' => "$mnt/hazel/zzfill",
        'user' => "$mnt/user/zzfill", 'stop' => function () use ($tmp): void {
            foreach (['data', 'job_file', 'ub_data', 'sizes_file', 'users', 'ratios', 'compresses', 'var_ini', 'boot_id', 'vm_disks', 'fill_ctx', 'fill_sync', 'sync_bin'] as $k) {
                unset($GLOBALS['rs'][$k]);
            }
            $GLOBALS['rs']['du'] = ['queue' => [], 'running' => []];
            $GLOBALS['rsStop'] = false;
            exec('rm -rf ' . escapeshellarg($tmp));
        }];
}

/** The plan of the whole share, as the page asks for it */
function fillPlan(array $w, string $stamp, string $mode = '', ?array $items = null): array
{
    $c = $w['ctx'];
    $p = rsPlanFilesFor('/mnt/user/zzfill', '', $mode, false, $w['owner'], $stamp, $c, $items);
    $p['stamp'] = $stamp;
    return $p;
}

/** A plan's journal in its folder, its steps not run */
function fillJournal(array $plan, string $id): array
{
    rsPrivateDir(rsData());
    rsPrivateDir(rsDir($id));
    writeAtomic(rsDir($id) . '/plan.json', jsonEncode($plan), 0600, 0, 0);
    $j = rsJournalNew($id, $plan);
    rsJournalWrite($j);
    return $j;
}

/** Only the plan's copy, as the job runs it: the journal after it */
function fillCopy(array $plan, string $id): array
{
    $j = fillJournal($plan, $id);
    foreach ($j['steps'] as $i => $s) {
        $j['steps'][$i]['state'] = 'ok';
        if ($s['do'] === 'copy') {
            $j['steps'][$i]['state'] = 'running';
            $res = rsStep($j, $i);                     // as the job does: the step's own notes first, then its result
            $j['steps'][$i] = array_merge($j['steps'][$i], $res);
            $j['result'] = ['ok' => 'ok', 'warning' => 'warnings', 'failed' => 'failed'][$j['steps'][$i]['state']];
        }
    }
    rsJournalWrite($j);
    clearstatcache();
    return $j;
}

/** @return array<string, mixed>  a plan's or a journal's copy step */
function fillStep(array $j): array
{
    return array_values(array_filter($j['steps'], fn ($s) => $s['do'] === 'copy'))[0] ?? [];
}

/** What lies below a folder: path => its content (a folder's: /) */
function fillTree(string $dir): array
{
    $out = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $p => $f) {
        $rel = substr((string) $p, strlen($dir) + 1);
        if (!str_starts_with($rel, '.zfs')) {
            $out[$rel] = $f->isLink() ? '-> ' . $f->getLinkTarget() : ($f->isDir() ? '/' : md5_file((string) $p));
        }
    }
    ksort($out, SORT_STRING);
    return $out;
}

/** Any number of entries into an empty share, as one copy: nothing aside, what must not come left out, room and stops said before */
function testRestoreFillPlan(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsfill-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        for ($i = 1; $i <= 900; $i++) {
            file_put_contents(sprintf('%s/film %03d.txt', $s, $i), "film $i");
        }
        mkdir("$s/deep/er", 0750, true);
        file_put_contents("$s/deep/er/a*b[1]?.txt", 'odd');
        file_put_contents("$s/line\nbreak", 'with a line break');
        mkdir("$s/" . OFFICE_STOREROOM . '/20261201-000000', 0755, true);
        mkdir("$s/old*.aside-20261201-120000", 0755, true);
        file_put_contents("$s/old*.aside-20261201-120000/x", 'his');
        chmod($s, 0777);
    });
    $keys = fn (array $p): array => array_column($p['notes'], 'key');
    try {
        $p = fillPlan($w, '20261213-160000', 'swap');
        $s = fillStep($p);
        same('fill: 900 entries into an empty share - one copy, what uses it stopped around it, nothing aside, no blocker',
            [[], ['stop', 'copy', 'start'], [], ['zz-app'], true], [$p['blockers'], array_column($p['steps'], 'do'), $p['aside'], $p['stops'], $p['fill'] ?? null]);
        same('fill: the share\'s own top folder of that moment, straight into the share; his and Ms. Dustdevil\'s leftovers stay out',
            [[$w['snap']], $w['user'], ['old*.aside-20261201-120000', OFFICE_STOREROOM], false], [$s['sources'] ?? null, $s['to'] ?? null, $s['exclude'] ?? null, isset($s['names'])]);
        check('fill: said - the entries, no «Put back», where it goes', !array_diff(['note.files_share_empty', 'note.fill', 'note.fill_no_putback', 'note.files_place'], $keys($p))
            && array_column($p['notes'], 'params', 'key')['note.fill']['n'] === 902, json_encode($p['notes']));
        same('fill: no list of 900 ticks, the size of the whole folder measured first', [null, null, true, [$w['snap']], true],
            [$p['options']['entries'], $p['target']['items'], $p['sizes']['measuring'], $p['sizes']['paths'], in_array($w['snap'], $GLOBALS['rs']['du']['queue'], true)]);
        same('fill: beside what is there, or only some of so many - not at once, as before', [['restore_too_many'], ['restore_too_many']],
            [array_column(fillPlan($w, '20261213-160000', 'copy')['blockers'], 'key'), array_column(fillPlan($w, '20261213-160000', 'swap', ['deep'])['blockers'], 'key')]);

        // the room: known sizes against the pool, the overflow, the array's single disks
        $size = fn (int $mb) => writeAtomic(rsSizesFile(), jsonEncode(['sizes' => [$w['snap'] => ['bytes' => $mb << 20, 'apparent' => $mb << 20, 'at' => time()]]]));
        $size(120000);
        same('fill: more than the pool has free - said before anything is copied', ['restore_no_space'], array_column(fillPlan($w, '20261213-160000', 'swap')['blockers'], 'key'));
        $x = $w;
        $x['ctx']['fs'] += ['disk1' => 'xfs', 'disk2' => 'xfs'];
        $x['ctx']['cfg']['zzfill'] = ['shareUseCache' => 'yes', 'shareCachePool' => 'hazel', 'shareFloor' => '1000'];
        $x['ctx']['shares_ini']['zzfill']['exclusive'] = 'no';
        $x['ctx']['disks'] += ['disk1' => ['name' => 'disk1', 'fsFree' => '90000000'], 'disk2' => ['name' => 'disk2', 'fsFree' => '50001000']];
        $p = fillPlan($x, '20261213-160000', 'swap');
        $n = array_column($p['notes'], 'params', 'key');
        same('fill: pool and array together hold it - fits, the rest goes on the array, where the most on one disk is said',
            [[], ['primary' => 'hazel', 'secondary' => 'array'], ['n' => 2, 'free' => 89999000 * 1024]], [$p['blockers'], $n['note.files_overflow'] ?? null, $n['note.fill_disks'] ?? null]);
        $size(1);

        // a VM with its disk there runs: never under it
        $GLOBALS['rs']['vm_disks'] = fn (): array => ['Win' => ['state' => 'running', 'disks' => ['/mnt/user/zzfill/Win/vdisk1.img']]];
        $p = fillPlan($w, '20261213-160000', 'swap');
        same('fill: a VM with its disk in the share runs - not started, and looked at again before the copy', [['restore_vm_uses'], 'vms_off'], [array_column($p['blockers'], 'key'), $p['steps'][0]['do']]);
        $GLOBALS['rs']['vm_disks'] = fn (): array => [];

        // it runs
        $want = fillTree($w['snap']);
        $want = array_filter($want, fn ($k) => !str_starts_with((string) $k, OFFICE_STOREROOM) && !str_starts_with((string) $k, 'old*'), ARRAY_FILTER_USE_KEY);
        $was = fillPlan($w, '20261213-160000', 'swap');
        $j = fillCopy($was, '20261213-160000-aa01');
        same('fill: every entry is there, also one with a line break, nothing else', [902 + 2, $want], [count($want), fillTree($w['live'])]);
        same('fill: ended well; the share\'s own top folder keeps its mode (the copied one is root\'s alone)', ['ok', '777', '750'],
            [fillStep($j)['state'], decoct(fileperms($w['live']) & 07777), decoct(fileperms($w['live'] . '/deep/er') & 07777)], json_encode(fillStep($j)));
        $row = rsJournalRow($j);
        same('fill: nothing left open, no «Put back»', [null, false], [$row['fill'], $row['can_putback']]);
        // the share holds something now: a second one is no fill any more
        same('fill: a share that isn\'t empty - never all of it at once', ['restore_too_many'], array_column(fillPlan($w, '20261213-170000', 'swap')['blockers'], 'key'));
        $j = fillCopy($was, '20261213-170000-aa02');
        same('fill: not empty any more when the copy starts - nothing written, nothing to continue', ['failed', 'exists', null], [fillStep($j)['state'], fillStep($j)['note'], rsJournalRow($j)['fill']]);
    } finally {
        $w['stop']();
    }
}

/** Up to 60 entries: the choice stays, «Put back» takes them out again; two parts of a share come together, the primary's file wins */
function testRestoreFillFew(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsfew-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        mkdir("$s/data");
        file_put_contents("$s/data/a", 'from hazel');
        file_put_contents("$s/note.txt", 'n');
    });
    $mnt = dirname($w['live'], 2);
    $two = "$mnt/moss/zzfill/.zfs/snapshot/manual-f/data";
    mkdir($two, 0755, true);
    file_put_contents("$two/a", 'from moss');
    file_put_contents("$two/b", 'only moss');
    $w['ctx']['fs']['moss'] = 'zfs';
    $w['ctx']['zfs']["$mnt/moss/zzfill"] = 'zz-moss/zzfill';
    $w['ctx']['snaps']['zz-moss/zzfill'] = $w['ctx']['snaps']['zz-hazel/zzfill'];
    $w['ctx']['cfg']['zzfill'] = ['shareUseCache' => 'prefer', 'shareCachePool' => 'hazel', 'shareCachePool2' => 'moss'];
    try {
        $p = fillPlan($w, '20261213-160000', 'swap');
        same('fill few: the entries listed with their choice, one copy from both parts', [['data', 'note.txt'], ['stop', 'copy', 'start'], [$w['snap'], dirname($two)]],
            [array_column($p['options']['entries'], 'name'), array_column($p['steps'], 'do'), fillStep($p)['sources'] ?? null]);
        same('fill few: only some of them, or beside - as before, entry by entry', [['copy', 'not_open', 'stop', 'move', 'start'], ['copy', 'copy']],
            [array_column(fillPlan($w, '20261213-160000', 'swap', ['data'])['steps'], 'do'), array_column(fillPlan($w, '20261213-160000', 'copy')['steps'], 'do')]);
        $j = fillCopy($p, '20261213-160000-bb01');
        same('fill few: there, the primary storage\'s file where both have one', ['ok', 'from hazel', 'only moss', 'n'],
            [fillStep($j)['state'], @file_get_contents("{$w['live']}/data/a"), @file_get_contents("{$w['live']}/data/b"), @file_get_contents("{$w['live']}/note.txt")]);
        $back = rsPlanSeal(rsPlanPutback(['id' => $j['id']], '20261213-170000'), '20261213-170000');
        same('fill few: «Put back» takes each out again, what uses the share stopped around it', [[], ['stop', 'aside', 'aside', 'start']],
            [$back['blockers'], array_values(array_diff(array_column($back['steps'], 'do'), ['not_open']))]);
        $pb = rsJournalNew('20261213-170000-bb02', $back);
        rsPrivateDir(rsDir($pb['id']));
        foreach ($pb['steps'] as $i => $s) {
            $s['do'] !== 'aside' || rsStep($pb, $i);
        }
        clearstatcache();
        same('fill few: put back - out of their places, kept aside', [false, 'only moss'], [file_exists("{$w['live']}/data"), @file_get_contents("{$w['live']}/data.putback-20261213-170000/b")]);
    } finally {
        $w['stop']();
    }
}

/**
 * A copy that broke off goes on: no file twice, nothing taken for complete. The broken state is built by hand first (what is
 * there, half files, files a power cut emptied, files the user changed), then a job really killed.
 */
function testRestoreFillContinue(): void
{
    if (posix_geteuid() !== 0) {
        check('fill continue: root only - not looked at here', true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-rscont-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        mkdir("$s/d", 0755);
        foreach (['whole', 'emptied', 'half', 'mine', 'mine2', 'late', '.dot', 'typed'] as $n) {
            file_put_contents("$s/d/$n", str_repeat("$n ", 2000));
        }
        link("$s/d/whole", "$s/d/linked");
        touch("$s/d/linked", 1700000000);
        for ($i = 1; $i <= 80; $i++) {
            file_put_contents("$s/f$i", "f$i");
        }
    });
    $live = $w['live'];
    $snap = $w['snap'];
    $sh = fn (string $c): string => (string) shell_exec("{ $c\n} 2>&1");
    $q = escapeshellarg(...);
    $first = fillPlan($w, '20261213-150000', 'swap');                  // made while the share was empty
    $broken = function (string $id, array $begun) use ($first): array {
        $p = $first;
        $p['sizes'] = ['need' => 4000000, 'apparent' => 4000000, 'measuring' => false, 'free' => null];
        $j = fillJournal($p, $id);
        $j['result'] = 'running';
        $j['pid'] = 999999999;
        foreach ($j['steps'] as $i => $s) {
            $j['steps'][$i]['state'] = $s['do'] === 'copy' ? 'running' : ($s['do'] === 'stop' ? 'ok' : 'pending');
            if ($s['do'] === 'copy') {
                $j['steps'][$i]['begun'] = $begun;
                // the paths of a mount only the killed job had, as rsSnapReadStep() leaves them in its journal
                $j['steps'][$i]['sources'] = ['/mnt/addons/UnraidSecretaryOffice/snapread/p999999999-0000000000000000'];
            } elseif ($s['do'] === 'stop') {
                $j['steps'][$i]['stopped'] = $j['stopped'] = ['zz-app'];
            }
        }
        rsJournalWrite($j);
        $id === '20261213-150000-cc01' || rsJournals();              // the list settles it (the first one is asked below)
        return $j;
    };
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];       // stopped by the one before, so it doesn't run now
        $since = time() - 600;
        // what the broken-off copy left: d whole but …, f1-f40 of 80
        $sh('mkdir ' . $q("$live/d") . '; cp -a ' . $q("$snap/d/.") . ' ' . $q("$live/d/") . '; cp -a ' . implode(' ', array_map(fn ($i) => $q("$snap/f$i"), range(1, 40))) . ' ' . $q("$live/"));
        $sh('cp -a ' . $q("$snap/d/late") . ' ' . $q("$live/d/.late.Ab12Cd") . '; rm -f ' . $q("$live/d/late") . '; chmod 600 ' . $q("$live/d/.late.Ab12Cd"));   // rsync's own half files
        file_put_contents("$live/d/.dot.Xy34Zz", substr((string) file_get_contents("$snap/d/.dot"), 0, 5000) . str_repeat("\0", 4096));      // … its end emptied by the power cut
        file_put_contents("$live/d/.mine2.sqlite", 'an app\'s own file, root\'s alone, beside its mine2');
        chmod("$live/d/.dot.Xy34Zz", 0600);
        chmod("$live/d/.mine2.sqlite", 0600);
        unlink("$live/d/.dot");
        file_put_contents("$live/d/.report.abc123", 'a file of the user\'s that only looks like one');
        unlink("$live/d/linked");                                       // broken off between two names of one file
        $n = strlen(str_repeat('emptied ', 2000));
        $put = function (string $f, string $text, int $time) use ($live): void {
            file_put_contents("$live/d/$f", $text);
            touch("$live/d/$f", $time);
        };
        $put('emptied', str_repeat("\0", $n), filemtime("$snap/d/emptied"));        // right size, right time, nothing in it: a power cut
        $put('half', 'hal', filemtime("$snap/d/half"));
        $put('mine', 'the user wrote this since', time() - 60);
        unlink("$live/d/typed");
        mkdir("$live/d/typed");
        file_put_contents("$live/d/typed/x", 'a folder of the user\'s now');
        $put('new', 'something new of the user\'s', time());
        $broken('20261213-150000-cc01', ['since' => $since, 'check' => $since, 'boot' => 'boot-0', 'done' => 1000000, 'doubt' => false, 'root' => [0777, 99, 100]]);

        // said: on its journal row, on the share, in a new plan - and never «back» for Mr. Backupsy
        $row = array_values(array_filter(rsJournals(), fn ($x) => $x['id'] === '20261213-150000-cc01'))[0];
        same('fill continue: interrupted - the row says not complete, which share, and «Put back» only to start what it had stopped', ['interrupted', 'zzfill', $w['user'], true],
            [$row['result'], $row['fill']['share'] ?? null, $row['fill']['path'] ?? null, $row['can_putback']]);
        same('fill continue: a new restore into that share says so', '20261213-150000-cc01', fillPlan($w, '20261213-160000')['fill_open']['id'] ?? null);
        same('fill continue: known to the setup by the share\'s name', ['zzfill'], array_keys(officeOpenFills(rsData(), true)));

        $plan = rsPlanSeal(rsPlanContinue(['id' => '20261213-150000-cc01'], '20261213-160000'), '20261213-160000');
        $s = fillStep($plan);
        same('fill continue: the plan - the same copy from the snapshot itself, the app the first one stopped started after it', [[], ['copy', 'start'], [$snap], ['zz-app'], ['zz-app']],
            [$plan['blockers'], array_column($plan['steps'], 'do'), $s['sources'], $plan['steps'][1]['also'] ?? null, $s['continue']['left'] ?? null]);
        same('fill continue: the room for the rest only', 3000000, $plan['sizes']['need']);
        $before = fillTree($snap);
        $ino = fileinode("$live/f1");
        $j = fillCopy($plan, '20261213-160000-cc02');
        rsMarkOthers($j, $j['id'], 'running');
        $now = fillTree($live);
        $s = fillStep($j);
        same('fill continue: after a power cut - complete, with what the user changed named and left', ['warning', 'copy_kept', 2, 'd/mine, d/typed'],
            [$s['state'], $s['note'] ?? null, $s['params']['n'] ?? null, $s['params']['names'] ?? null], (string) @file_get_contents(rsDir($j['id']) . '/log.txt'));
        $mine = ['d/mine' => 1, 'd/typed' => 1, 'd/typed/x' => 1, 'd/new' => 1, 'd/.report.abc123' => 1, 'd/.mine2.sqlite' => 1];
        same('fill continue: every other file is the snapshot\'s - the emptied one too -, rsync\'s half files gone, the user\'s kept',
            [array_diff_key($before, $mine), ['the user wrote this since', 'a folder of the user\'s now', 'something new of the user\'s', 'a file of the user\'s that only looks like one', 'an app\'s own file, root\'s alone, beside its mine2']],
            [array_diff_key($now, $mine), array_map(fn ($f) => @file_get_contents("$live/d/$f"), ['mine', 'typed/x', 'new', '.report.abc123', '.mine2.sqlite'])]);
        same('fill continue: what was there isn\'t copied twice; two names of one file are one again', [$ino, true], [fileinode("$live/f1"), fileinode("$live/d/whole") === fileinode("$live/d/linked")]);
        same('fill continue: the one before says it went on elsewhere - nothing to continue, nothing to put back there; nothing open',
            [null, '20261213-160000-cc02', false, []], (fn ($r) => [$r['fill'], $r['continued']['id'] ?? null, $r['can_putback'], officeOpenFills(rsData())])(rsJournalRow((array) rsJournal('20261213-150000-cc01'))));
        same('fill continue: never a second time', ['restore_continue_not'], array_column(rsPlanContinue(['id' => '20261213-150000-cc01'], '20261213-161000')['blockers'], 'key'));

        // no power cut: what has the right size and time is believed, nothing read again
        $sh('rm -rf ' . $q("$live/d") . ' ' . $q($live) . '/f*; cp -a ' . $q("$snap/f1") . ' ' . $q("$live/"));
        file_put_contents("$live/f2", "\0\0");
        touch("$live/f2", filemtime("$snap/f2"));
        file_put_contents("$tmp/boot", "boot-1\n");
        $broken('20261213-170000-cc03', ['since' => $since, 'check' => $since, 'boot' => 'boot-1', 'done' => 0, 'doubt' => false, 'root' => [0777, 99, 100]]);
        $j = fillCopy(rsPlanContinue(['id' => '20261213-170000-cc03'], '20261213-171000'), '20261213-171000-cc04');
        same('fill continue: the same boot - only the rest copied', ['ok', "\0\0", 'f80'], [fillStep($j)['state'], @file_get_contents("$live/f2"), @file_get_contents("$live/f80")], json_encode(fillStep($j)));
        // … but broken off while it was comparing after a power cut: still in doubt the next time
        $broken('20261213-180000-cc05', ['since' => $since, 'check' => $since, 'boot' => 'boot-1', 'done' => 0, 'doubt' => true, 'root' => [0777, 99, 100]]);
        $j = fillCopy(rsPlanContinue(['id' => '20261213-180000-cc05'], '20261213-181000'), '20261213-181000-cc06');
        same('fill continue: a comparing that broke off itself is made again', ['ok', 'f2', false], [fillStep($j)['state'], @file_get_contents("$live/f2"), fillStep($j)['begun']['doubt'] ?? null], json_encode(fillStep($j)));

        // the array stops in the middle (a plugin update is refused while he copies): failed, not complete, and it goes on
        $sh('rm -rf ' . $q("$live/d") . ' ' . $q($live) . '/f*');
        $GLOBALS['rsStop'] = true;
        $j = fillCopy($first, '20261213-183000-cc08');
        $GLOBALS['rsStop'] = false;
        file_exists("$live/f1") || $sh('cp -a ' . $q("$snap/f1") . ' ' . $q("$live/"));           // ended before its first file: something of it is there all the same
        $open = rsJournalRow($j)['fill']['share'] ?? null;
        $j = fillCopy(rsPlanContinue(['id' => '20261213-183000-cc08'], '20261213-184000'), '20261213-184000-cc09');
        same('fill continue: ended by the array stop - not complete; gone on with: all there', ['zzfill', 'ok', $before], [$open, fillStep($j)['state'], array_diff_key(fillTree($live), ['' => 1])], json_encode(fillStep($j)));

        // the source gone, the share gone, its disk asleep: said, nothing done
        $broken('20261213-190000-cc07', ['since' => $since, 'check' => $since, 'boot' => 'boot-1', 'done' => 0, 'doubt' => false, 'root' => [0777, 99, 100]]);
        $ask = fn (): array => array_column(rsPlanContinue(['id' => '20261213-190000-cc07'], '20261213-191000')['blockers'], 'key');
        $ctx = $w['ctx'];
        $GLOBALS['rs']['fill_ctx'] = fn (): array => ['asleep' => ['hazel' => true]] + $ctx;
        $asleep = $ask();
        $GLOBALS['rs']['fill_ctx'] = fn (): array => ['shares_ini' => []] + $ctx;
        $gone = $ask();
        $GLOBALS['rs']['fill_ctx'] = fn (): array => $ctx;
        rename($snap, "$snap-x");
        $source = $ask();
        rename("$snap-x", $snap);
        same('fill continue: asleep, no such share, the snapshot gone - each said, never from another moment', [['restore_asleep'], ['restore_share_missing'], ['restore_continue_gone'], []], [$asleep, $gone, $source, $ask()]);
    } finally {
        $w['stop']();
    }
}

/** A job killed for good in the middle (its rsync with it), then continued: every file once, whole; checkpoints are made on the way */
function testRestoreFillKilled(): void
{
    if (posix_geteuid() !== 0 || !function_exists('pcntl_fork')) {
        check('fill killed: root and pcntl only - not looked at here', true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-rskill-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        $block = random_bytes(30000);
        for ($d = 0; $d < 70; $d++) {
            mkdir("$s/dir$d");
            for ($i = 0; $i < 60; $i++) {
                file_put_contents("$s/dir$d/$i", "$d/$i " . $block);
            }
        }
    });
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $GLOBALS['rs']['fill_sync'] = 0.0;
        $want = fillTree($w['snap']);
        $p = fillPlan($w, '20261213-160000', 'swap');
        $p['sizes'] = ['need' => 126000000, 'apparent' => 126000000, 'measuring' => false, 'free' => null];
        $id = '20261213-160000-dd01';
        $j = fillJournal($p, $id);
        $pid = pcntl_fork();
        if ($pid === 0) {
            posix_setsid();
            $j['result'] = 'running';
            $j['pid'] = getmypid();
            $j['steps'][0]['state'] = 'running';
            rsJournalWrite($j);
            rsStep($j, 0);
            posix_kill(getmypid(), SIGKILL);
        }
        for ($i = 0; $i < 4000 && !is_dir("{$w['live']}/dir20") && count(glob("{$w['live']}/dir*") ?: []) < 20; $i++) {
            usleep(2000);
        }
        usleep(300000);
        posix_kill(-$pid, SIGKILL);
        pcntl_waitpid($pid, $st);
        clearstatcache();
        $got = array_filter(fillTree($w['live']), fn ($x) => $x !== '/');
        check('fill killed: the test killed it in the middle', count($got) > 0 && count($got) < 4200, (string) count($got));
        $row = array_values(array_filter(rsJournals(), fn ($x) => $x['id'] === $id))[0];
        same('fill killed: interrupted, not complete', ['interrupted', 'zzfill'], [$row['result'], $row['fill']['share'] ?? null]);
        $first = array_key_first($got);
        $ino = fileinode("{$w['live']}/$first");
        $GLOBALS['rs']['fill_sync'] = RS_FILL_SYNC;
        $j = fillCopy(rsPlanContinue(['id' => $id], '20261213-161000'), '20261213-161000-dd02');
        same('fill killed: continued - every file once and whole, what was there not again', ['ok', true, $ino], [fillStep($j)['state'], $want === ($now = fillTree($w['live'])), fileinode("{$w['live']}/$first")],
            json_encode([array_slice(array_diff_assoc($now, $want), 0, 5), array_slice(array_diff_assoc($want, $now), 0, 5), substr((string) @file_get_contents(rsDir($j['id']) . '/log.txt'), 0, 1500)]));
    } finally {
        $w['stop']();
    }
}

/** A checkpoint: noted only once the sync is through, with the time it began; the clock set back never moves it forward */
function testRestoreFillCheckpoint(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rstick-' . getmypid();
    $w = fillServer($tmp, fn (string $s) => file_put_contents("$s/a", 'a'));
    try {
        $GLOBALS['rs']['fill_sync'] = 0.0;
        $j = fillJournal(fillPlan($w, '20261213-160000', 'swap'), '20261213-160000-ee01');
        $i = array_search('copy', array_column($j['steps'], 'do'), true);
        $old = time() - 5000;
        $j['steps'][$i]['begun'] = ['since' => $old, 'check' => $old, 'boot' => 'boot-1', 'done' => 100, 'doubt' => false, 'root' => [0777, fileowner($w['live']), filegroup($w['live'])]];
        $tick = rsFillTick($j, $i, $w['live'], true);
        $t0 = time();
        $first = $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        same('fill checkpoint: the rest\'s own percent, what came over counted on from before, no checkpoint yet', [25, 150, $old], [$first['percent'], $j['steps'][$i]['begun']['done'], $j['steps'][$i]['begun']['check']]);
        for ($n = 0; $n < 200 && $j['steps'][$i]['begun']['check'] === $old; $n++) {
            usleep(50000);
            $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        }
        $c = $j['steps'][$i]['begun']['check'];
        check('fill checkpoint: after the sync, the time it began', $c >= $t0 && $c <= time(), "$c $t0");
        // a sync that failed notes nothing, and the next one is tried
        $GLOBALS['rs']['sync_bin'] = 'false';
        for ($n = 0; $n < 20; $n++) {                                  // the one still under way ends first
            usleep(50000);
            $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        }
        $j['steps'][$i]['begun']['check'] = $old;
        for ($n = 0; $n < 20; $n++) {
            usleep(50000);
            $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        }
        same('fill checkpoint: a sync that failed - no checkpoint', $old, $j['steps'][$i]['begun']['check']);
        unset($GLOBALS['rs']['sync_bin']);
        for ($n = 0; $n < 200 && $j['steps'][$i]['begun']['check'] === $old; $n++) {
            usleep(50000);
            $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        }
        check('fill checkpoint: the next one that went through counts', $j['steps'][$i]['begun']['check'] > $old);
        // what was written before a power cut still in doubt: none, however many syncs go through
        $j['steps'][$i]['begun'] = ['check' => $old, 'doubt' => true] + $j['steps'][$i]['begun'];
        for ($n = 0; $n < 30; $n++) {
            usleep(50000);
            $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        }
        same('fill checkpoint: none while the comparing after a power cut is under way', $old, $j['steps'][$i]['begun']['check']);
        $j['steps'][$i]['begun']['doubt'] = false;
        $j['steps'][$i]['begun']['check'] = time() + 3600;
        $tick(['done' => 50, 'total' => 200, 'percent' => 3]);
        check('fill checkpoint: the clock set back - the checkpoint goes back with it', $j['steps'][$i]['begun']['check'] < time(), (string) $j['steps'][$i]['begun']['check']);
    } finally {
        $w['stop']();
    }
}

/** rsync's words after exit 23, as 3.5.1 says them: what could not be read by name - anything else, and nobody knows what is missing */
function testRestoreMissedRead(): void
{
    $tmp = hardeningTmp('rsmissed');
    $src = '/mnt/addons/x/Fotos';
    $end = "rsync error: some files/attrs were not transferred (see previous errors) (code 23) at main.c(1381) [sender=3.5.1]\n";
    $read = function (string $text, int $from = 0) use ($tmp, $src, $end): ?array {
        file_put_contents("$tmp/log", $text . $end);
        $r = rsMissedRead("$tmp/log", $from, [$src, '/mnt/addons/y']);
        return $r === null ? null : [array_map('strval', array_keys($r['files'])), array_map('strval', array_keys($r['dirs']))];
    };
    $bad = "rsync: [sender] read errors mapping \"$src/a/bad\": Input/output error (5)\n";
    same('missed: a file that can\'t be read, said three times, is one', [['a/bad'], []],
        $read($bad . "WARNING: a/bad failed verification -- update discarded (will try again).\n$bad" . "ERROR: a/bad failed verification -- update discarded.\n"));
    same('missed: a folder that can\'t be listed, what is in it with it; an inode; a name with a line break; the second source', [['lost', "odd\nname"], ['dir']],
        $read("rsync: [sender] readdir(\"$src/dir\"): Input/output error (5)\nrsync: [sender] opendir \"$src/dir/in\" failed: Input/output error (5)\nrsync: [sender] send_files failed to open \"$src/dir/x\": Input/output error (5)\n"
            . "rsync: [sender] readlink_stat(\"/mnt/addons/y/lost\") failed: Input/output error (5)\nERROR: odd\\#012name failed verification -- update discarded.\nIO error encountered -- skipping file deletion\n"));
    same('missed: what stood in the log before doesn\'t count', [['a/bad'], []], $read("something odd\n$bad", 14));
    foreach (['an error where it writes' => "rsync: [receiver] write failed on \"/mnt/user/x\": No space left on device (28)\n", 'a word nobody knows' => "something odd\n",
              'a file outside the source' => "rsync: [sender] send_files failed to open \"/etc/x\": Permission denied (13)\n", 'a file that vanished' => "file has vanished: \"$src/b\"\n",
              'the source\'s own top' => "rsync: [sender] readdir(\"$src/\"): Input/output error (5)\n", 'a way out of it' => "rsync: [sender] read errors mapping \"$src/../x\": Input/output error (5)\n"] as $what => $line) {
        same("missed: $what - not «a few files missing»", null, $read($bad . $line));
    }
    same('missed: a wildcard in a name stands for itself in a pattern', ['/plain\\name', '/a\\*b\\[1]\\?\\\\c'], [rsPattern('plain\\name'), rsPattern('a*b[1]?\\c')]);

    // a VM whose disk is among them is not defined: the disk by its place now, after the copy was moved in
    $GLOBALS['rs']['data'] = "$tmp/restore";
    $GLOBALS['rs']['job_file'] = "$tmp/job.json";
    try {
        $id = '20261213-160000-ff01';
        rsPrivateDir(rsData());
        rsPrivateDir(rsDir($id));
        $xml = fn (string $disk): string => "<domain><devices><disk device='cdrom'><source file='/mnt/user/isos/x.iso'/></disk><disk device='disk'><source file='$disk'/></disk></devices></domain>";
        file_put_contents("$tmp/vm.xml", $xml('/mnt/user/domains/win/vdisk1.img'));
        file_put_contents("$tmp/vm2.xml", $xml('/mnt/user/domains/win/vdisk2.img'));
        $to = '/mnt/user/domains/win.restored-20261213-160000';
        $j = rsJournalNew($id, ['steps' => [['do' => 'copy', 'to' => $to], ['do' => 'move', 'from' => $to, 'to' => '/mnt/user/domains/win'], ['do' => 'define', 'name' => 'win', 'xml' => "$tmp/vm.xml"]]] + rsPlanBase('vm', 'win', []));
        $r = rsMissedResult($j, 0, ['notes.txt', 'vdisk1.img']);
        same('missed: the end of the copy - a warning that names them, in the journal too', ['warning', 'copy_missed', ['n' => 2, 'names' => 'notes.txt, vdisk1.img'], ['notes.txt', 'vdisk1.img']],
            [$r['state'], $r['note'], $r['params'], $j['steps'][0]['missed']]);
        same('missed: a disk of the VM among them - found by its place now, another disk isn\'t', ['/mnt/user/domains/win/vdisk1.img', null], [rsMissedDisk($j, "$tmp/vm.xml"), rsMissedDisk($j, "$tmp/vm2.xml")]);
        $d = rsDoDefine($j, $j['steps'][2]);
        same('missed: … so the VM is not defined', ['failed', 'vm_disk_missed'], [$d['state'], $d['note'] ?? null]);
    } finally {
        unset($GLOBALS['rs']['data'], $GLOBALS['rs']['job_file']);
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * A real bad sector (dm «error» under the source): a copy from a backup target ends with the files named, a local snapshot's
 * fails as ever; another name of a file that is missing belongs to it; a source that goes away in between is no bad file.
 */
function testRestoreMissed(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'xfs_bmap')) !== '') {
        check("restore missed: not run here ($no)", true);
        return;
    }
    $tmp = sys_get_temp_dir() . '/office-tests-rsbad-' . getmypid();
    $w = fillServer($tmp, fn (string $s) => file_put_contents("$s/a", 'a'));
    $dm = 'usofill' . getmypid();
    $down = testsDmGuard($tmp, $dm);
    $sh = fn (string $c): string => (string) shell_exec("cd $tmp && { $c\n} 2>&1");
    try {
        $sh("truncate -s 400M src.img; mkfs.xfs -q -f src.img; L=\$(losetup -f --show src.img); echo \$L >src.loop; echo \"0 \$(blockdev --getsz \$L) linear \$L 0\" | dmsetup create $dm; mkdir src; mount -o noatime /dev/mapper/$dm src");
        $sh('mkdir -p src/s/a src/s/dir; for i in $(seq 1 100); do echo $i >src/s/f$i; done; head -c 400000 /dev/urandom >src/s/a/bad; ln src/s/a/bad src/s/zweit; head -c 90000 /dev/urandom >src/s/a/good; for i in $(seq 1 600); do echo $i >"src/s/dir/a longer name so that the folder has blocks of its own $i"; done; sync -f src');
        $loop = trim((string) file_get_contents("$tmp/src.loop"));
        $end = (int) trim($sh("blockdev --getsz $loop"));
        $cut = [];
        foreach (['a/bad', 'dir'] as $f) {
            if (preg_match('/^\s*0: \[[^\]]*\]: (\d+)\.\.(\d+)/m', $sh('xfs_bmap src/s/' . $f), $m)) {
                $cut[] = intdiv((int) $m[1] + ($f === 'dir' ? 0 : intdiv((int) $m[2] - (int) $m[1], 2)), 8) * 8;
            }
        }
        sort($cut);
        $table = '';
        $at = 0;
        foreach ($cut as $c) {
            $table .= "$at " . ($c - $at) . " linear $loop $at\n$c 8 error\n";
            $at = $c + 8;
        }
        file_put_contents("$tmp/table", $table . "$at " . ($end - $at) . " linear $loop $at\n");
        $o = $sh("umount src; dmsetup suspend $dm; dmsetup load $dm table; dmsetup resume $dm; mount -o noatime /dev/mapper/$dm src");
        check('restore missed: the test\'s own bad sectors are there', count($cut) === 2 && $o === '', $o . json_encode($cut));
        $run = function (string $id, array $step) use ($tmp): array {
            $p = rsPlanBase('files', 'x', ['path' => $step['to']]);
            $p['steps'] = [['do' => 'copy', 'from' => "$tmp/src/s", 'sources' => ["$tmp/src/s"]] + $step];
            return fillCopy($p, $id);
        };
        $short = fn (array $j): array => [$j['steps'][0]['state'], $j['steps'][0]['note'] ?? null, $j['steps'][0]['missed'] ?? null];
        $j = $run('20261213-160000-9a01', ['to' => "$tmp/out1", 'target' => true]);
        same('restore missed: from a backup target - ended, each missing one named, the other name of the bad file too', ['warning', 'copy_missed', ['a/bad', 'dir/', 'zweit']], $short($j), (string) @file_get_contents(rsDir($j['id']) . '/log.txt'));
        same('restore missed: … the rest is there, no half file, the copy no longer «unfinished»', [true, '100', false, false, false, false],
            [md5_file("$tmp/out1/a/good") === md5_file("$tmp/src/s/a/good"), trim((string) @file_get_contents("$tmp/out1/f100")), file_exists("$tmp/out1/a/bad"), file_exists("$tmp/out1/zweit"),
             (bool) glob("$tmp/out1/a/.bad*"), isset($j['steps'][0]['unfinished'])]);
        $j = $run('20261213-160000-9a02', ['to' => "$tmp/out2"]);
        same('restore missed: from anywhere else - failed, as ever', ['failed', 'copy_failed', null], $short($j));
        // into an empty share, from a target: the same; from a local snapshot: failed, and it can go on
        mkdir("$tmp/mnt/hazel/zzbad");
        symlink("$tmp/mnt/hazel/zzbad", "$tmp/mnt/user/zzbad");
        $fill = ['to' => "$tmp/mnt/user/zzbad", 'within' => "$tmp/mnt/user/zzbad", 'fill' => true, 'share' => 'zzbad', 'exclude' => [], 'places' => ["$tmp/mnt/hazel/zzbad"]];
        $j = $run('20261213-160000-9a03', $fill);
        same('restore missed: a whole share from a local snapshot - failed, not complete, the rest is there', ['failed', 'copy_failed', 'zzbad', true],
            [$j['steps'][0]['state'], $j['steps'][0]['note'] ?? null, rsJournalRow($j)['fill']['share'] ?? null, is_file("$tmp/mnt/hazel/zzbad/f100")]);
        exec('rm -rf ' . escapeshellarg("$tmp/mnt/hazel/zzbad") . '; mkdir ' . escapeshellarg("$tmp/mnt/hazel/zzbad"));
        $j = $run('20261213-160000-9a04', $fill + ['target' => true]);
        same('restore missed: … from a target - ended, named, nothing left open', [['warning', 'copy_missed', ['a/bad', 'dir/', 'zweit']], null], [$short($j), rsJournalRow($j)['fill']], (string) @file_get_contents(rsDir($j['id']) . '/log.txt'));
        // after a power cut: what is there and can't be compared, because the source can't be read there any more, stays and is named
        exec('rm -rf ' . escapeshellarg("$tmp/mnt/hazel/zzbad") . '; mkdir ' . escapeshellarg("$tmp/mnt/hazel/zzbad") . '; cp -a ' . escapeshellarg("$tmp/src/s/a") . ' ' . escapeshellarg("$tmp/mnt/hazel/zzbad/") . ' 2>/dev/null');
        file_put_contents("$tmp/mnt/hazel/zzbad/a/bad", str_repeat('x', 400000));
        touch("$tmp/mnt/hazel/zzbad/a/bad", filemtime("$tmp/src/s/a/bad"));
        $j = $run('20261213-160000-9a05', $fill + ['target' => true, 'continue' => ['left' => [], 'since' => time() - 60, 'check' => time() - 60, 'boot' => 'boot-0', 'done' => 0, 'doubt' => false, 'root' => [0755, 0, 0]]]);
        $x = $j['steps'][0];
        same('restore missed: … in doubt after a power cut and the source unreadable there - it stays, named apart from what is missing', [['a/bad'], 'x', true],
            [$x['unsure'] ?? null, substr((string) @file_get_contents("$tmp/mnt/hazel/zzbad/a/bad"), 0, 1), in_array('copy_unsure', array_merge([$x['note'] ?? ''], array_column($x['more'] ?? [], 'note')), true)],
            json_encode($x) . (string) @file_get_contents(rsDir($j['id']) . '/log.txt'));
        exec('rm -rf ' . escapeshellarg("$tmp/mnt/hazel/zzbad") . '; mkdir ' . escapeshellarg("$tmp/mnt/hazel/zzbad"));
        $j = $run('20261213-160000-9a06', $fill + ['target' => true]);
        // something else missing than rsync named: not «a few files»
        $log = rsDir($j['id']) . '/log.txt';
        $said = (int) filesize($log);
        file_put_contents($log, "rsync: [sender] read errors mapping \"$tmp/src/s/a/bad\": Input/output error (5)\nrsync: [sender] readdir(\"$tmp/src/s/dir\"): Input/output error (5)\n", FILE_APPEND);
        unlink("$tmp/mnt/hazel/zzbad/f7");
        same('restore missed: the second look finds another file missing - a failed copy', null, rsMissed($j, 0, [], ["$tmp/src/s"], "$tmp/mnt/hazel/zzbad", $said));
        $said = (int) filesize($log);
        file_put_contents($log, "rsync: [sender] read errors mapping \"$tmp/gone/a\": Input/output error (5)\n", FILE_APPEND);
        same('restore missed: the source isn\'t there any more - a failed copy', null, rsMissed($j, 0, [], ["$tmp/gone"], "$tmp/mnt/hazel/zzbad", $said));
    } finally {
        $left = $down();
        check('restore missed: the test\'s own disk is let go', $left === '', $left);
        $w['stop']();
    }
}

/** A fill that broke off, as its job's death leaves it: $begun in its copy step, zz-app stopped for it */
function fillBroken(array $plan, string $id, array $begun): array
{
    $j = fillJournal($plan, $id);
    $j['result'] = 'running';
    $j['pid'] = 999999999;
    foreach ($j['steps'] as $i => $s) {
        $j['steps'][$i]['state'] = $s['do'] === 'copy' ? 'running' : ($s['do'] === 'stop' ? 'ok' : 'pending');
        if ($s['do'] === 'copy') {
            $j['steps'][$i]['begun'] = $begun + ['since' => time() - 600, 'check' => time() - 600, 'boot' => 'boot-1', 'done' => 0, 'doubt' => false, 'root' => [0777, 99, 100]];
            $j['steps'][$i]['undo'] = isset($s['names']) ? array_map(fn ($n) => ['do' => 'aside', 'path' => "{$s['to']}/$n", 'to' => "{$s['to']}/$n.putback-{T}", 'optional' => true], $s['names']) : [];
        } elseif ($s['do'] === 'stop') {
            $j['steps'][$i]['stopped'] = $j['stopped'] = ['zz-app'];
        }
    }
    rsJournalWrite($j);
    rsJournals();
    return $j;
}

/**
 * Someone saves a file in the share while the copy runs — also between rsync's look at that name and its file getting there
 * (the first file is big, so all names are looked at long before they get there): theirs stays, and is named. The first time
 * and continued alike.
 */
function testRestoreFillSaved(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rssaved-' . getmypid();
    foreach (['first', 'continued'] as $mode) {
        $w = fillServer($tmp, function (string $s): void {
            $h = fopen("$s/a-big", 'w');
            for ($i = 0, $block = random_bytes(1 << 20); $i < 300; $i++) {
                fwrite($h, $block);
            }
            fclose($h);
            mkdir("$s/z");
            foreach (['doc', 'rest', 'gone'] as $n) {
                file_put_contents("$s/z/$n.txt", "$n: the old version");
                touch("$s/z/$n.txt", time() - 86400 * 30);
            }
        });
        try {
            $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
            $first = fillPlan($w, '20261214-100000', 'swap');
            if ($mode === 'continued') {
                fillBroken($first, '20261214-100000-bb01', []);
                mkdir("{$w['live']}/z");                      // what the copy before left: an emptied share has nothing to go on with
                file_put_contents("{$w['live']}/z/gone.txt", 'changed before, removed while the copy runs');
                $first = rsPlanContinue(['id' => '20261214-100000-bb01'], '20261214-101000');
            }
            // the «person»: run by the first checkpoint, as soon as rsync runs; saves doc.txt once rsync has made the folder z
            $z = escapeshellarg("{$w['live']}/z");
            file_put_contents("$tmp/person", "#!/bin/bash\n[ ! -e $tmp/saved ] || exit 0\ntouch $tmp/saved\nfor i in {1..400}; do [ -d $z ] && break; sleep 0.005; done; sleep 0.1\necho -n 'what the person saved' >$z/doc.txt\nrm -f $z/gone.txt\n");
            chmod("$tmp/person", 0755);
            $GLOBALS['rs']['fill_sync'] = 0.0;
            $GLOBALS['rs']['sync_bin'] = "$tmp/person";
            $j = fillCopy($first, '20261214-101000-bb02');
            $s = fillStep($j);
            $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
            same("fill saved, $mode: the person's file stays, and the rest is there", ['what the person saved', 'rest: the old version', 300 << 20],
                [@file_get_contents("{$w['live']}/z/doc.txt"), @file_get_contents("{$w['live']}/z/rest.txt"), @filesize("{$w['live']}/a-big")], $log);
            same("fill saved, $mode: … and it is named, never «ok»", ['warning', 'copy_kept', $mode === 'first' ? ['z/doc.txt'] : ['z/doc.txt', 'z/gone.txt']], [$s['state'], $s['note'] ?? null, $s['kept'] ?? null], $log);
            same("fill saved, $mode: nothing of the copy's own left in the share", [], array_values(array_filter(scandir($w['live']) ?: [], fn ($n) => str_starts_with($n, '.uso'))));
        } finally {
            $w['stop']();
        }
    }
}

/** What rsync moved away (rsFillBack()), what is no more than a part of a file (rsFillPart()) */
function testRestoreFillBack(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsback-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        mkdir("$s/d");
        foreach (['mine', 'twice', 'emptied', 'tagged', 'nofolder'] as $n) {
            file_put_contents("$s/d/$n", str_repeat("$n of the source ", 1000));
            touch("$s/d/$n", 1700000000);
        }
    });
    try {
        [$snap, $live] = [$w['snap'], $w['live']];
        $j = fillJournal(fillPlan($w, '20261214-100000', 'swap'), '20261214-100000-bc01');
        $side = '.uso-saved-20261214-100000-bc01';
        exec('cp -a ' . escapeshellarg("$snap/d") . ' ' . escapeshellarg("$live/") . '; mkdir -p ' . escapeshellarg("$live/$side/d") . ' ' . escapeshellarg("$live/$side/away"));
        file_put_contents("$live/$side/d/mine", 'saved by the person');
        file_put_contents("$live/$side/d/twice", 'saved first');
        file_put_contents("$live/d/twice", 'saved again');
        file_put_contents("$live/$side/d/emptied", str_repeat("\0", filesize("$snap/d/emptied")));
        file_put_contents("$live/$side/d/tagged", str_pad('the person\'s, its time and size kept', filesize("$snap/d/tagged"), '.'));
        touch("$live/$side/d/emptied", 1700000000);
        touch("$live/$side/d/tagged", 1700000000);
        file_put_contents("$live/$side/away/x", 'its folder is gone');
        $out = rsFillBack($j, [$snap], $live, $side);
        sort($out);
        same('fill back: named where each lies now', ["$side/away/x", "$side/d/twice", 'd/mine', 'd/tagged'], $out);
        same('fill back: the person\'s is back, the copy\'s own emptied one gone, one saved again stays beside',
            ['saved by the person', 'saved again', 'saved first', true, 'the person', false, 'its folder is gone'],
            [@file_get_contents("$live/d/mine"), @file_get_contents("$live/d/twice"), @file_get_contents("$live/$side/d/twice"), md5_file("$live/d/emptied") === md5_file("$snap/d/emptied"),
             substr((string) @file_get_contents("$live/d/tagged"), 0, 10), file_exists("$live/$side/d/emptied"), @file_get_contents("$live/$side/away/x")]);
        symlink('/etc', "$live/.uso-saved-link");
        same('fill back: never through a link, never a folder of another name', [[], []], [rsFillBack($j, [$snap], $live, '.uso-saved-link'), rsFillBack($j, [$snap], $live, 'd')]);

        $src = "$tmp/src";
        $f = "$tmp/part";
        $text = random_bytes(3 << 20);
        file_put_contents($src, $text);
        $part = function (string $x, bool $zeros) use (&$j, $f, $src): bool {
            file_put_contents($f, $x);
            clearstatcache();
            return rsFillPart($j, $f, $src, $zeros);
        };
        $hole = substr_replace(substr($text, 0, 2000000), str_repeat("\0", 8192), 4096 * 200, 8192);
        $own = substr_replace(substr($text, 0, 2000000), 'mine', 1900000, 4);
        same('fill part: the beginning is the copy\'s own, an emptied block only after a power cut, one word of someone\'s never, nor more than the source has',
            [true, true, false, true, false, false, false],
            [$part('', false), $part(substr($text, 0, 2000000), false), $part($hole, false), $part($hole, true), $part($own, false), $part($own, true), $part($text . 'x', true)]);
        same('fill part: a source that can\'t be read proves nothing', false, rsFillPart($j, $f, "$tmp/none", true));
    } finally {
        $w['stop']();
    }
}

/**
 * The review's second look, N1: somebody's own rsync into the share (a user script) while the copy ends. What the copy moved
 * aside comes back all the same and at once - only the copy's own rsync is waited for; and while that one won't end, what lies
 * in the side is named, never left unsaid. N3: why something stays in the side is the real reason.
 */
function testRestoreFillForeignRsync(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsforeign-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        mkdir("$s/d");
        foreach (['mine', 'k', 'twice'] as $n) {
            file_put_contents("$s/d/$n", str_repeat("$n of the source ", 1000));
            touch("$s/d/$n", 1700000000);
        }
        mkdir("$s/sub");
        file_put_contents("$s/sub/new.txt", 'the source\'s');
    });
    $rsync = null;
    try {
        [$snap, $live] = [$w['snap'], $w['live']];
        $j = fillJournal(fillPlan($w, '20261214-150000', 'swap'), '20261214-150000-ab11');
        $side = '.uso-saved-20261214-150000-ab11';
        $lay = function () use ($snap, $live, $side): void {
            exec('rm -rf ' . escapeshellarg($live) . '/* ' . escapeshellarg("$live/$side") . '; cp -a ' . escapeshellarg("$snap/d") . ' ' . escapeshellarg("$live/")
                . '; mkdir -p ' . escapeshellarg("$live/$side/d") . ' ' . escapeshellarg("$live/$side/sub"));
            file_put_contents("$live/$side/d/mine", 'saved by the person');
        };
        // somebody's own rsync into the share, slow enough to be there for the whole test (a user script that pushes files in)
        mkdir("$tmp/push");
        file_put_contents("$tmp/push/big", random_bytes(4 << 20));
        $null = ['file', '/dev/null', 'r+'];
        $rsync = proc_open(['rsync', '-a', '--bwlimit=20', "$tmp/push/", "$live/"], [$null, $null, $null], $pipes);
        for ($i = 0; $i < 50 && !glob("$live/.big.*"); $i++) {
            usleep(100000);
        }
        same('fill, a foreign rsync: it runs into the share, and is nobody the copy waits for', [true, false, false],
            [proc_get_status($rsync)['running'], rsFillWriter($live, $side), rsFillWriter($live, null)]);
        $lay();
        $t0 = hrtime(true);
        $out = rsFillBack($j, [$snap], $live, $side);
        same('fill, a foreign rsync: what the copy moved aside is back at once and named', [['d/mine'], 'saved by the person', true, false],
            [$out, @file_get_contents("$live/d/mine"), (hrtime(true) - $t0) / 1e9 < 10, file_exists("$live/$side")], (string) @file_get_contents(rsDir($j['id']) . '/log.txt'));
        proc_terminate($rsync, 9);
        proc_close($rsync);
        $rsync = null;

        // the copy's own rsync (its --backup-dir) that will not end: nothing moved under it, everything in the side named
        @mkdir("$tmp/proc/4242", 0755, true);
        file_put_contents("$tmp/proc/4242/cmdline", implode("\0", ['rsync', '-aHX', '--ignore-existing', '--backup', "--backup-dir=$side", "$snap/", "$live/"]) . "\0");
        @mkdir("$tmp/proc/4243", 0755, true);
        file_put_contents("$tmp/proc/4243/cmdline", implode("\0", ['rsync', '-a', '--backup', '--backup-dir=.uso-saved-20260101-000000-ffff', "$snap/", "$live/"]) . "\0");
        $GLOBALS['rs']['proc'] = "$tmp/proc";
        $GLOBALS['rs']['fill_quiet'] = 3;
        same('fill, its own rsync: known by its side folder - another copy\'s is not this one\'s', [true, true, false],
            [rsFillWriter($live, $side), rsFillWriter($live, null), rsFillWriter($live, '.uso-saved-20261214-150000-0000')]);
        $lay();
        $out = rsFillBack($j, [$snap], $live, $side);
        $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
        same('fill, its own rsync still writing: nothing moved under it, what lies in the side named in the answer and the log',
            [["$side/d/mine"], 'saved by the person', true], [$out, @file_get_contents("$live/$side/d/mine"), str_contains($log, "still in $side/d/mine")], $log);
        same('fill: what lies in the side, by name', ["$side/d/mine"], rsFillSide($live, $side));
        symlink('/etc', "$live/.uso-saved-link");
        same('fill: the side never through a link, never a folder of another name', [[], []], [rsFillSide($live, '.uso-saved-link'), rsFillSide($live, 'd')]);
        unlink("$live/.uso-saved-link");
        unset($GLOBALS['rs']['proc'], $GLOBALS['rs']['fill_quiet']);

        // N3: the reason in the log is the real one
        $lay();
        unlink("$live/$side/d/mine");
        file_put_contents("$live/$side/d/k", 'saved, and a folder is there now');
        unlink("$live/d/k");
        mkdir("$live/d/k");
        file_put_contents("$live/$side/sub/new.txt", 'saved, and its folder was removed');
        file_put_contents("$live/$side/d/twice", 'saved first');
        file_put_contents("$live/d/twice", 'saved again');
        $out = rsFillBack($j, [$snap], $live, $side, [0777, 99, 100]);
        sort($out);
        $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
        $why = fn (string $n): string => preg_match('~got there, ([a-z \']+) - the earlier one stays in ' . preg_quote("$side/$n", '~') . '$~m', $log, $m) ? $m[1] : '';
        same('fill back: each stays in the side and is named', ["$side/d/k", "$side/d/twice", "$side/sub/new.txt"], $out, $log);
        same('fill back: … with its own reason', ['a folder lies at its name now', 'its folder is gone', 'saved again since'], [$why('d/k'), $why('sub/new.txt'), $why('d/twice')], $log);
        clearstatcache();
        same('fill back: the side that stays is the share\'s people\'s to take away', [0777, 99], [fileperms("$live/$side") & 07777, fileowner("$live/$side")]);
    } finally {
        if (is_resource($rsync)) {
            proc_terminate($rsync, 9);
            proc_close($rsync);
        }
        unset($GLOBALS['rs']['proc'], $GLOBALS['rs']['fill_quiet']);
        $w['stop']();
    }
}

/**
 * The review's second look, N2: a fill that broke off is open only while something of it is in the share. Emptied by hand
 * (the plan told the person to): nothing open - no chip, not «filling» for the setup, nothing to continue. A part asleep is
 * never woken to find out: still open. And what the copy had moved aside when the server went down is named there.
 */
function testRestoreFillEmptied(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsemptied-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        for ($i = 1; $i <= 70; $i++) {
            file_put_contents("$s/f$i", "f$i");
        }
    });
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $live = $w['live'];
        $id = '20261214-160000-ac01';
        $side = ".uso-saved-$id";
        fillBroken(fillPlan($w, '20261214-160000', 'swap'), $id, ['side' => $side]);
        $j = (array) rsJournal($id);
        $state = fn (?array $asleep = null): array => [officeFillOpen((array) rsJournal($id), false, $asleep)['share'] ?? null, array_keys(officeOpenFills(rsData(), true, $asleep)),
            array_column(rsPlanContinue(['id' => $id], '20261214-161000')['blockers'], 'key')];
        file_put_contents("$live/f1", 'f1');
        same('fill emptied: half a share - not complete, known to the setup, it can go on', ['zzfill', ['zzfill'], []], $state([]));
        // the server went down with a file of the person's in the copy's side folder: named where «not complete» is said
        mkdir("$live/$side/z", 0755, true);
        file_put_contents("$live/$side/z/doc.txt", 'what the person saved');
        $open = officeFillOpen($j, false, []);
        same('fill emptied: a saved file in the side when the server went down is named', [["$side/z/doc.txt"], 1], [$open['saved'] ?? null, $open['saved_n'] ?? null]);
        same('fill emptied: … on his journal row too', ["$side/z/doc.txt"], rsJournalRow($j)['fill']['saved'] ?? null);
        unlink("$live/f1");
        same('fill emptied: only the side left - still someone\'s file in it, still open', 'zzfill', $state([])[0]);
        exec('rm -rf ' . escapeshellarg("$live/$side"));
        same('fill emptied: asleep - never woken to find out, still open', 'zzfill', officeFillOpen($j, false, ['hazel' => true])['share'] ?? null);
        chmod($live, 0000);
        $unread = posix_geteuid() === 0 ? 'zzfill' : officeFillOpen($j, false, [])['share'] ?? null;       // root reads it all the same
        chmod($live, 0777);
        same('fill emptied: not to be read - still open', 'zzfill', $unread);
        // not looked at (asleep), its pool not mounted just now: nobody saw it empty - nothing noted (review F4, point 9)
        officeOpenFills(rsData(), false, ['hazel' => true]);
        $one = isset(rsJournal($id)['fill_emptied']);
        rename(dirname($live), dirname($live) . '.away');
        officeOpenFills(rsData(), false, ['birch' => true]);          // (another disk asleep: the share as a whole isn't looked at)
        $two = isset(rsJournal($id)['fill_emptied']);
        rename(dirname($live) . '.away', dirname($live));
        same('fill emptied: asleep, its pool not there - nothing noted', [false, false], [$one, $two]);
        same('fill emptied: nothing in the share any more - nothing open, nothing to continue', [null, [], ['restore_continue_not']], $state([]));
        same('fill emptied: … and no chip on his row', null, rsJournalRow($j)['fill']);
        // seen empty by the office's lists: noted, over for good - used again, the share is just in use
        file_put_contents("$live/f2", 'mine, used again');
        same('fill emptied: in use again - not «not complete» once more, nothing to continue', [true, [null, [], ['restore_continue_not']], null],
            [is_int(rsJournal($id)['fill_emptied'] ?? null), $state([]), rsJournalRow((array) rsJournal($id))['fill']]);
    } finally {
        @chmod($w['live'], 0777);
        $w['stop']();
    }
}

/** Continued: every name left out is said, all of them can be had from the page, a folder kept out by a file of its name as that */
function testRestoreFillNames(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsnames-' . getmypid();
    $w = fillServer($tmp, function (string $s): void {
        mkdir("$s/album");
        mkdir("$s/docs");
        for ($i = 1; $i <= 70; $i++) {
            file_put_contents("$s/album/p$i", "photo $i");
            file_put_contents(sprintf('%s/docs/d%02d', $s, $i), "doc $i");
        }
        file_put_contents("$s/same", str_repeat('backup ', 100));
        file_put_contents("$s/begin", 'the beginning and the end');
        touch("$s/same", 1700000000);
        touch("$s/begin", 1700000000);
    });
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $live = $w['live'];
        $first = fillPlan($w, '20261214-130000', 'swap');
        $mine = function () use ($live): void {
            file_put_contents("$live/same", 'mine, its time kept');
            file_put_contents("$live/begin", 'the beginning');
            touch("$live/same", 1700000000);
            touch("$live/begin", 1700000000);
        };
        fillBroken($first, '20261214-130000-ee01', []);
        file_put_contents("$live/album", 'a note of mine called album');
        mkdir("$live/docs");
        for ($i = 1; $i <= 70; $i++) {
            file_put_contents(sprintf('%s/docs/d%02d', $live, $i), "my edit $i");
        }
        $mine();
        $j = fillCopy(rsPlanContinue(['id' => '20261214-130000-ee01'], '20261214-131000'), '20261214-131000-ee02');
        $s = fillStep($j);
        $log = (string) @file_get_contents(rsDir($j['id']) . '/log.txt');
        $said = array_column(array_merge([['note' => $s['note'] ?? '', 'params' => $s['params'] ?? []]], $s['more'] ?? []), 'params', 'note');
        same('fill names: the same boot - a file with its time kept is the person\'s, never «half a copy»', ['mine, its time kept', 'the beginning'], [file_get_contents("$live/same"), file_get_contents("$live/begin")], $log);
        same('fill names: 72 files left as they are, and the folder a file of that name keeps out said as missing with all in it', ['warning', 72, ['n' => 1, 'names' => 'album/']],
            [$s['state'], $said['copy_kept']['n'] ?? null, $said['copy_kept_dirs'] ?? null], json_encode($s));
        $all = array_merge(['album/', 'begin', 'same'], array_map(fn ($i) => sprintf('docs/d%02d', $i), range(1, 70)));
        same('fill names: each of them in the log', [], array_values(array_filter($all, fn ($n) => !preg_match('~: ' . preg_quote($n, '~') . '$~m', $log))), substr($log, 0, 600));
        $page = json_decode(json_encode(rsJournalGet($j['id'])), true);
        $at = array_search('copy', array_column($j['steps'], 'do'), true);
        same('fill names: the journal holds the first 50, its entry on the page gets them all', [50, 72], [count($s['kept']), count($page['names'][$at]['kept'] ?? [])]);

        // after a power cut the copy's own short file goes, one that holds anything else stays
        exec('rm -rf ' . escapeshellarg("$live/docs") . ' ' . escapeshellarg("$live/album"));
        $mine();
        fillBroken($first, '20261214-140000-ee03', ['boot' => 'boot-0']);
        $j = fillCopy(rsPlanContinue(['id' => '20261214-140000-ee03'], '20261214-141000'), '20261214-141000-ee04');
        same('fill names: after a power cut a shorter file is the copy\'s own only when nothing else is in it', [['same'], 'mine, its time kept', 'the beginning and the end'],
            [fillStep($j)['kept'] ?? null, file_get_contents("$live/same"), file_get_contents("$live/begin")], (string) @file_get_contents(rsDir($j['id']) . '/log.txt'));

        // the log of many thousand names: its end only, never read whole
        $log = rsDir($j['id']) . '/log.txt';
        file_put_contents($log, implode("\n", array_map(fn ($i) => str_pad("line $i", 99, '.'), range(1, 40000))) . "\n");
        $end = rsJournalGet($j['id']);
        same('fill names: the log\'s last 300 lines, and where the whole of it lies', [300, 'line 40000', 'line 39701', $log],
            [count($end['log']), rtrim((string) end($end['log']), '.'), rtrim((string) $end['log'][0], '.'), $end['file'] ?? null]);
        file_put_contents($log, "one\n");
        same('fill names: a short log whole', ['one'], rsJournalGet($j['id'])['log']);
    } finally {
        $w['stop']();
    }
}

/** «Put back» on a broken-off fill: up to 60 entries all of them go aside and the share is as it was; beyond that it only starts what was stopped */
function testRestoreFillPutback(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-rsfillpb-' . getmypid();
    foreach ([80, 5] as $n) {
        $w = fillServer($tmp, function (string $s) use ($n): void {
            for ($i = 1; $i <= $n; $i++) {
                file_put_contents("$s/f$i", "f$i");
            }
        });
        try {
            $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [['zz-app'], []];
            $first = fillPlan($w, '20261214-120000', 'swap');
            file_put_contents("{$w['live']}/f1", 'f1');
            $id = '20261214-120000-dd01';
            fillBroken($first, $id, []);
            $state = fn (): array => (fn ($r) => [$r['fill']['share'] ?? null, array_keys(officeOpenFills(rsData(), true)), array_column(rsPlanContinue(['id' => $id], '20261214-122000')['blockers'], 'key')])(rsJournalRow((array) rsJournal($id)));
            $row = rsJournalRow((array) rsJournal($id));
            same("fill put back, $n entries: not complete, and what its «Put back» would do", ['zzfill', true, $n === 80 ? ['zz-app'] : []], [$row['fill']['share'] ?? null, $row['can_putback'], $row['starts'] ?? null]);
            $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
            $half = ['zzfill', ['zzfill'], []];
            $over = [null, [], ['restore_continue_not']];
            rsMarkPutback($id, '20261214-121000-dd02', 'ok');
            same("fill put back, $n entries: " . ($n === 80 ? 'half a share stays «not complete», known to the setup, and it can go on' : 'the share is as it was, nothing open'), $n === 80 ? $half : $over, $state());
            $plan = rsPlanContinue(['id' => $id], '20261214-122000');
            $n !== 80 || same('fill put back: what he started again already isn\'t his to start any more', [[], ['copy']], [fillStep($plan)['continue']['left'], array_column($plan['steps'], 'do')]);
            rsMarkPutback($id, '20261214-121000-dd02', 'failed');
            same("fill put back, $n entries: one that failed closes nothing", $half, $state());
            rsMarkPutback($id, '20261214-121000-dd02', 'refused');

            // continued, and ended before its copy began (asked to stop, a container that won't): «Put back» is here now
            $plan = rsPlanSeal(rsPlanContinue(['id' => $id], '20261214-123000'), '20261214-123000');
            $j = fillJournal($plan, '20261214-123000-dd03');
            $j['result'] = 'failed';
            $j['steps'][0]['state'] = 'failed';
            $j['steps'] = array_merge([['do' => 'stop', 'containers' => ['zz-app'], 'state' => 'failed']], array_map(fn ($s) => ['state' => 'skipped'] + $s, $j['steps']));
            rsJournalWrite($j);
            rsMarkOthers($j, $j['id'], 'failed');
            $row = rsJournalRow((array) rsJournal($j['id']));
            $back = rsPlanPutback(['id' => $j['id']], '20261214-124000');
            same("fill put back, $n entries: a continued one that ended before its copy has the «Put back» of the one before", [true, $n === 80 ? 0 : 5, 'zzfill', false],
                [$row['can_putback'], count($back['aside']), $row['fill']['share'] ?? null, rsJournalRow((array) rsJournal($id))['can_putback']], json_encode($back));

            // emptied by hand and filled whole since: what broke off before is over
            $j = fillJournal($first, '20261214-130000-dd04');
            $j['result'] = 'ok';
            $j['steps'] = array_map(fn ($s) => ['state' => 'ok'] + $s, $j['steps']);
            rsJournalWrite($j);
            same("fill put back, $n entries: filled whole by another restore since - nothing open", [[], []], [officeOpenFills(rsData(), true), array_values(array_filter(array_column(rsJournals(), 'fill')))]);
        } finally {
            $w['stop']();
        }
    }
}

/** The page: what stops until the copy is done, no «Put back» promised, the way on named; the step's words */
function testRestoreFillPage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('fill page: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('restore-fillpage');
    file_put_contents("$tmp/t.js", <<<'JS'
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, t) => ({ tag, className: cls || '', textContent: t == null ? '' : String(t), children: [], style: {}, dataset: {},
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {} });
const text = (n) => (typeof n === 'string' ? n : n.textContent + '|' + (n.children || []).map(text).join(''));
globalThis.Office = { scope: () => T, t: T, el, store: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, sections: () => ({ places: () => [] }), has: () => true,
  errorText: (e) => 'error ' + e.key, fmt: { size: (b) => b + ' B', relative: String, date: String, time: String, duration: (s) => s + 's' } };
(0, eval)(require('fs').readFileSync(process.argv[2], 'utf8'));
const r = OFFICE_DESK_TESTS.restore;
const copy = { do: 'copy', fill: true, from: '/s', to: '/mnt/user/x' };
const plan = { kind: 'files', notes: [], blockers: [], aside: [], steps: [copy], stops: ['app'], downtime: 0 };
const has = (p) => ['rd.stops_fill', 'rd.stops ', 'rd.failstop_fill|', 'rd.failstop|', 'rd.failstop_fill_stops|'].map((k) => text(r.previewView(p)).includes(k));
console.log(JSON.stringify({ fill: has({ ...plan, fill: true }), stops: has({ ...plan, fill: true, steps: [copy, { do: 'start', containers: ['app'] }] }), old: has(plan), steps: [r.stepText(copy), r.stepText({ ...copy, continue: { left: [] } })].map((x) => x.split(' ')[0]) }));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/restore/desk.js') . ' 2>&1');
    same('fill page: stopped until the copy is done, and what happens when it breaks off; every other restore as before; the rest\'s copy in its own words',
        ['fill' => [true, false, true, false, false], 'stops' => [true, false, false, false, true], 'old' => [false, true, false, true, false], 'steps' => ['step.copy', 'step.copy_continue']], json_decode($raw, true) ?: $raw);
    exec('rm -rf ' . escapeshellarg($tmp));
}
