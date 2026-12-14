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
        chmod($s, 0700);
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
        file_put_contents("$live/d/.dot.Xy34Zz", 'half');
        chmod("$live/d/.dot.Xy34Zz", 0600);
        unlink("$live/d/.dot");
        file_put_contents("$live/d/.report.abc123", 'a file of the user\'s that only looks like one');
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
        $mine = ['d/mine' => 1, 'd/typed' => 1, 'd/typed/x' => 1, 'd/new' => 1, 'd/.report.abc123' => 1];
        same('fill continue: every other file is the snapshot\'s - the emptied one too -, rsync\'s half files gone, the user\'s kept',
            [array_diff_key($before, $mine), ['the user wrote this since', 'a folder of the user\'s now', 'something new of the user\'s', 'a file of the user\'s that only looks like one']],
            [array_diff_key($now, $mine), array_map(fn ($f) => @file_get_contents("$live/d/$f"), ['mine', 'typed/x', 'new', '.report.abc123'])]);
        same('fill continue: what was there isn\'t copied twice; two names of one file are one again', [$ino, true], [fileinode("$live/f1"), fileinode("$live/d/whole") === fileinode("$live/d/linked")]);
        same('fill continue: the one before says it went on elsewhere - nothing to continue, nothing to put back there; nothing open',
            [null, '20261213-160000-cc02', false, []], (fn ($r) => [$r['fill'], $r['continued']['id'] ?? null, $r['can_putback'], officeOpenFills(rsData())])(rsJournalRow((array) rsJournal('20261213-150000-cc01'))));
        same('fill continue: never a second time', ['restore_continue_not'], array_column(rsPlanContinue(['id' => '20261213-150000-cc01'], '20261213-161000')['blockers'], 'key'));

        // no power cut: what has the right size and time is believed, nothing read again
        $sh('rm -rf ' . $q("$live/d") . ' ' . $q($live) . '/f*; cp -a ' . $q("$snap/f1") . ' ' . $q("$live/"));
        file_put_contents("$live/f2", 'zz');
        touch("$live/f2", filemtime("$snap/f2"));
        file_put_contents("$tmp/boot", "boot-1\n");
        $broken('20261213-170000-cc03', ['since' => $since, 'check' => $since, 'boot' => 'boot-1', 'done' => 0, 'doubt' => false, 'root' => [0777, 99, 100]]);
        $j = fillCopy(rsPlanContinue(['id' => '20261213-170000-cc03'], '20261213-171000'), '20261213-171000-cc04');
        same('fill continue: the same boot - only the rest copied', ['ok', 'zz', 'f80'], [fillStep($j)['state'], @file_get_contents("$live/f2"), @file_get_contents("$live/f80")], json_encode(fillStep($j)));
        // … but broken off while it was comparing after a power cut: still in doubt the next time
        $broken('20261213-180000-cc05', ['since' => $since, 'check' => $since, 'boot' => 'boot-1', 'done' => 0, 'doubt' => true, 'root' => [0777, 99, 100]]);
        $j = fillCopy(rsPlanContinue(['id' => '20261213-180000-cc05'], '20261213-181000'), '20261213-181000-cc06');
        same('fill continue: a comparing that broke off itself is made again', ['ok', 'f2', false], [fillStep($j)['state'], @file_get_contents("$live/f2"), fillStep($j)['begun']['doubt'] ?? null], json_encode(fillStep($j)));

        // the array stops in the middle (a plugin update is refused while he copies): failed, not complete, and it goes on
        $sh('rm -rf ' . $q("$live/d") . ' ' . $q($live) . '/f*');
        $GLOBALS['rsStop'] = true;
        $j = fillCopy($first, '20261213-183000-cc08');
        $GLOBALS['rsStop'] = false;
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
        $sh("umount src; dmsetup remove $dm; losetup -d \$(cat src.loop)");
        $w['stop']();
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
const has = (p) => ['rd.stops_fill', 'rd.stops ', 'rd.failstop_fill', 'rd.failstop|'].map((k) => text(r.previewView(p)).includes(k));
console.log(JSON.stringify({ fill: has({ ...plan, fill: true }), old: has(plan), steps: [r.stepText(copy), r.stepText({ ...copy, continue: { left: [] } })].map((x) => x.split(' ')[0]) }));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/restore/desk.js') . ' 2>&1');
    same('fill page: stopped until the copy is done, and what happens when it breaks off; every other restore as before; the rest\'s copy in its own words',
        ['fill' => [true, false, true, false], 'old' => [false, true, false, true], 'steps' => ['step.copy', 'step.copy_continue']], json_decode($raw, true) ?: $raw);
    exec('rm -rf ' . escapeshellarg($tmp));
}
