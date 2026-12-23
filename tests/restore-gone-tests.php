<?php
declare(strict_types=1);

/*
 * Mr. Restori when the server is gone (2.0.1, brief restori-201): what a state doesn't really hold, what a new server lacks, a
 * share's own top folder. Pools are folders, zfs's words are the tests' own; rsync is the real one.
 */

/** A pool's history as `zpool history -i` prints it (seen on 7.4.1): VMs' folders made, put aside, destroyed, their parent renamed */
function goneHistory(): array
{
    return explode("\n", <<<'T'
History for 'hazel':
2026-12-01.10:00:00 [txg:100] create hazel/domains (27)
2026-12-01.10:00:00 zfs create hazel/domains
2026-12-01.10:01:00 [txg:110] create hazel/domains/vmone (155)
2026-12-01.10:01:30 [txg:112] create hazel/docker/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef (156)
2026-12-01.11:00:00 [txg:200] snapshot hazel/domains@uso-backup-20261201-1100 (300)
2026-12-01.12:00:00 [txg:250] create hazel/domains/vmone.restored-20261201-120000 (170)
2026-12-01.12:00:01 [txg:252] rename hazel/domains/vmone (155) -> hazel/domains/vmone.aside-20261201-120000
2026-12-01.12:00:01 [txg:253] rename hazel/domains/vmone.restored-20261201-120000 (170) -> hazel/domains/vmone
2026-12-01.12:30:00 [txg:270] receive hazel/domains/%recv (171)
2026-12-01.12:30:01 [txg:271] clone swap hazel/domains/%recv (171) parent=domains
2026-12-02.09:00:00 [txg:400] destroy hazel/domains/vmone (170) (bptree, mintxg=1)
2026-12-02.09:00:01 [txg:401] destroy hazel/domains/vmone (170) (bptree, mintxg=1)
2026-12-02.09:10:00 [txg:410] destroy hazel/domains/oldvm (12) (bptree, mintxg=1)
2026-12-03.09:00:00 [txg:500] rename hazel/domains (27) -> hazel/.UnraidSecretaryOffice-restore-20261203-090000-domains
2026-12-03.09:00:01 [txg:501] create hazel/domains (30)
2026-12-03.10:00:00 [txg:510] create hazel/My Share (31)
2026-12-03.10:00:01 [txg:511] create hazel/My Share/one two (32)
T);
}

function testRestoreGapHistory(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $txg = 0;
    $GLOBALS['rs']['history_lines'] = fn (string $pool): array => $pool === 'hazel' ? goneHistory() : [];
    $GLOBALS['rs']['snap_txg'] = function () use (&$txg): string { return (string) $txg; };
    unset($GLOBALS['rs']['history']);
    $was = function (string $ds, string $name, int ...$at) use (&$txg): array {
        return array_map(function ($t) use (&$txg, $ds, $name) { $txg = $t; return rsWasDataset($ds, 's', $name); }, $at);
    };
    $aside = 'hazel/.UnraidSecretaryOffice-restore-20261203-090000-domains';
    same('restore gap history: a dataset stood there from its making to its end — also after its parent went aside, also one that was put in its place',
        [false, true, true, true, false], $was($aside, 'vmone', 105, 200, 252, 390, 405));
    same('restore gap history: … the parent\'s new namesake never had it', [false, false], $was('hazel/domains', 'vmone', 200, 505));
    same('restore gap history: one whose making the history no longer has was there from the beginning', [true, false], $was($aside, 'oldvm', 50, 411));
    same('restore gap history: names with blanks, still there', [false, true], $was('hazel/My Share', 'one two', 510, 900));
    same('restore gap history: Docker\'s layers and what a receive makes for itself are left out', [],
        array_values(array_filter(array_keys(rsHistoryRead(goneHistory())['was']), fn ($k) => str_contains($k, '0123456789abcdef') || str_contains($k, 'swap') || str_contains($k, 'recv'))));
    $txg = 0;
    same('restore gap history: no transaction group, no answer', null, rsWasDataset('hazel/domains', 's', 'vmone'));
    unset($GLOBALS['rs']['history'], $GLOBALS['rs']['history_lines']);
    $GLOBALS['rs']['zpool_bin'] = '/bin/false';
    $txg = 200;
    same('restore gap history: a history that can\'t be read proves nothing', null, rsWasDataset('hazel/domains', 's', 'vmone'));
    // … and isn't tried again at every look (R12)
    $tmp = hardeningTmp('rshistory');
    file_put_contents("$tmp/zpool", "#!/bin/bash\necho x >> " . escapeshellarg("$tmp/asked") . "\nexit 1\n");
    chmod("$tmp/zpool", 0755);
    $GLOBALS['rs']['zpool_bin'] = "$tmp/zpool";
    unset($GLOBALS['rs']['history']);
    $asked = function (int $ago) use ($tmp): int {
        if ($ago) {
            $GLOBALS['rs']['history']['hazel']['at'] -= $ago;
        }
        rsWasDataset('hazel/domains', 's', 'vmone');
        return count(file("$tmp/asked"));
    };
    same('restore gap history: … «can\'t say» holds much longer than a minute; the agent never waits more than 5 s for it', [1, 1, 2, true], [$asked(0), $asked(120), $asked(RS_HISTORY_AGAIN), RS_HISTORY_WAIT <= 5]);
    $GLOBALS['rs'] = $saved;
}

/**
 * Pool hazel, share zzdom: «vmone» (its own dataset, destroyed with its snapshots), «app» (a dataset once, the same), «plain»
 * (an ordinary empty folder), «full» (files). Two snapshots of the share are left; in both, the folders of the datasets are empty.
 */
function goneServer(string $tmp): array
{
    exec('rm -rf ' . escapeshellarg($tmp));
    $mnt = "$tmp/mnt";
    @mkdir("$tmp/data/unraid-backup/state", 0700, true);
    $names = ['uso-backup-20261201-1100', 'uso-backup-20261202-1100'];
    foreach ($names as $n) {
        foreach (['vmone', 'app', 'plain', 'full'] as $d) {
            @mkdir("$mnt/hazel/zzdom/.zfs/snapshot/$n/$d", 0755, true);
        }
        file_put_contents("$mnt/hazel/zzdom/.zfs/snapshot/$n/full/a.txt", 'a');
    }
    @mkdir("$mnt/user", 0755, true);
    symlink("$mnt/hazel/zzdom", "$mnt/user/zzdom");
    $ctx = [
        'fs' => ['hazel' => 'zfs'], 'zfs' => ["$mnt/hazel/zzdom" => 'hazel/zzdom'],
        'snaps' => ['hazel/zzdom' => array_map(fn ($n) => ['name' => $n, 'time' => (int) strtotime(substr($n, 11, 8) . ' ' . substr($n, 20, 2) . ':00')], $names)],
        'asleep' => [], 'prefixes' => ['uso-backup-'], 'btrfs_dir' => '.btrfs-snap', 'settings' => [],
        'cfg' => ['zzdom' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']],
        'mnt' => $mnt, 'user' => "$mnt/user", 'disks' => ['hazel' => ['name' => 'hazel', 'fsFree' => '100000000']],
        'shares_ini' => ['zzdom' => ['exclusive' => 'yes']], 'old_shares' => "$tmp/place/server/shares", 'now' => [],
    ];
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['data' => "$tmp/data/restore", 'job_file' => "$tmp/data/restore-job.json", 'ub_data' => "$tmp/data/unraid-backup",
        'sizes_file' => "$tmp/data/restore-sizes.json", 'users' => fn (array $paths, array $roots): array => [[], []], 'ratios' => fn (array $s): array => [],
        'compresses' => fn (string $ds): bool => false, 'vm_disks' => fn (): array => [],
        'history_lines' => fn (string $pool): array => ["2026-12-01.10:01:00 [txg:110] create hazel/zzdom/app (155)", '2026-12-03.10:01:00 [txg:900] destroy hazel/zzdom/app (155) (bptree, mintxg=1)'],
        'snap_txg' => fn (string $s): string => str_contains($s, '1201-') ? '200' : '300']);
    unset($GLOBALS['rs']['history']);
    $memo = &rsHoldsMemo();
    $memo = ['holds' => [], 'dirty' => false];
    return $ctx;
}

function testRestoreGapFolder(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgone');
    $ctx = goneServer($tmp);
    $owner = ['kind' => 'app', 'name' => 'zz', 'id' => 'zz', 'vm_state' => null];
    $plan = function (string $name, string $snap = '', array $more = [], string $mode = '') use ($ctx, $owner): array {
        $c = $more + $ctx;
        return rsPlanFilesFor("/mnt/user/zzdom/$name", $snap, $mode, false, $owner, '20261204-100000', $c);
    };
    $say = fn (array $p): array => [$p['target']['snap'] ?? '', array_column($p['blockers'], 'key'), array_values(array_filter(array_column($p['notes'], 'key'), fn ($k) => preg_match('/gap|empty_(state|only)/', $k)))];
    $c = $ctx;
    $f = rsFolder('/mnt/user/zzdom/app', [], $c);
    same('restore gap: a folder that was a dataset of its own (the pool\'s history) — its share\'s snapshots don\'t count for it, said how many', [0, 2, 'dataset', null],
        [$f['snaps'], $f['gaps'], $f['gaps_why'], $f['newest']]);
    same('restore gap: … nothing is preselected, nothing planned, said why', ['', ['restore_no_snapshot'], ['note.files_gap_snaps']], $say($plan('app')));
    same('restore gap: … asked for by name it is refused too', [['restore_not_in_snapshot'], []], [array_column($plan('app', 'run:20261202-1100')['blockers'], 'key'), $plan('app', 'run:20261202-1100')['steps']]);
    $c = ['vm_dirs' => ['/mnt/user/zzdom/vmone' => true]] + $ctx;
    $f = rsFolder('/mnt/user/zzdom/vmone', [], $c);
    same('restore gap: a VM\'s folder without its disk is never a state of the VM (its package names the disk)', [0, 2, 'vm'], [$f['snaps'], $f['gaps'], $f['gaps_why']]);
    same('restore gap: … said as that', ['', ['restore_no_snapshot'], ['note.files_gap_snaps_vm']], $say($plan('vmone', '', ['vm_dirs' => ['/mnt/user/zzdom/vmone' => true]])));
    $c = $ctx;
    same('restore gap: an ordinary empty folder stays restorable, said that it is empty', [2, ['run:20261202-1100', [], ['note.files_empty_only']], false],
        [rsFolder('/mnt/user/zzdom/plain', [], $c)['snaps'], $say($p = $plan('plain')), $p['steps'][0]['holds'] ?? null]);
    same('restore gap: a folder with files as ever', [['run:20261202-1100', [], []], true], [$say($p = $plan('full')), $p['steps'][0]['holds'] ?? null]);
    // the list of datasets the last run wrote: no history of the pool here (a new server, the share from a partner)
    unset($GLOBALS['rs']['history']);
    $GLOBALS['rs']['history_lines'] = fn (string $pool): array => [];
    $memo = &rsHoldsMemo();
    $memo = ['holds' => [], 'dirty' => false];
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzdom/app 17G 96K /mnt/old/zzdom/app\nold/zzdom 17G 96K /mnt/old/zzdom\nold/x 1G 1G none\n");
    // the engine's own order: the list a minute before the snapshots of its run (its run.json names that run)
    touch("$tmp/place/server/zfs-list.txt", (int) strtotime('2026-12-02 10:59'));
    $run = fn (string $id) => file_put_contents("$tmp/place/server/run.json", json_encode(['run' => $id, 'files' => [['path' => 'zfs-list.txt', 'run' => $id]]]));
    $gaps = function () use ($ctx): array { $c = $ctx; $f = rsFolder('/mnt/user/zzdom/app', [], $c); return [$f['snaps'], $f['gaps']]; };
    same('restore gap: without the run\'s name the list proves nothing', [2, 0], $gaps());
    $run('20261202-1100');
    same('restore gap: the last run\'s own list of datasets says it for the snapshot of that very run, not for an older one', [1, 1], $gaps());
    $p = $plan('app');
    same('restore gap: … the older one stays, empty as it is — said that at the last backup it was a dataset of its own, never as a fact of that state',
        ['run:20261201-1100', 'app', (int) strtotime('2026-12-02 11:00')], [$p['target']['snap'], ...array_values(array_column($p['notes'], 'params', 'key')['note.files_empty_listed'] ?? [])]);
    $run('20261203-1100');
    same('restore gap: … a later run\'s list claims nothing of the earlier snapshots', [2, 0], $gaps());
    $run('20261202-1100');
    $c = ['prefixes' => ['other-']] + $ctx;
    same('restore gap: … nor of a snapshot nobody\'s run took', 0, rsFolder('/mnt/user/zzdom/app', [], $c)['gaps']);
    file_put_contents("$tmp/place/server/settings.ini", "[general]\nserver = OldNAS\nsnap_prefix = uso-backup-\n");
    $c = ['prefixes' => ['other-']] + $ctx;
    same('restore gap: … the old server\'s own prefix for them counts too (its share swapped in, its snapshots came along)', 1, rsFolder('/mnt/user/zzdom/app', [], $c)['gaps']);
    $memo = ['holds' => [], 'dirty' => false];
    // an empty state and one that holds something: the older one with files is preselected
    file_put_contents("$tmp/mnt/hazel/zzdom/.zfs/snapshot/uso-backup-20261201-1100/plain/old.txt", 'old');
    $memo = ['holds' => [], 'dirty' => false];
    same('restore gap: the state that holds something is chosen before a newer empty one', ['run:20261201-1100', [], []], $say($plan('plain')));
    same('restore gap: … the empty one, picked: said, and when there is more', ['run:20261202-1100', [], ['note.files_empty_state']], $say($plan('plain', 'run:20261202-1100')));
    // remembered by an older version (no word about empty): the newest is looked at again
    $memo = ['holds' => ['hazel/zzdom@uso-backup-20261202-1100|' . "$tmp/mnt/hazel/zzdom/.zfs/snapshot/uso-backup-20261202-1100/vmone" => true], 'dirty' => false];
    $c = ['vm_dirs' => ['/mnt/user/zzdom/vmone' => true]] + $ctx;
    same('restore gap: an answer remembered by an older version doesn\'t hide it', 2, rsFolder('/mnt/user/zzdom/vmone', [], $c)['gaps']);
    $memo = ['holds' => [], 'dirty' => false];
    $GLOBALS['rs'] = $saved;
}

/** Hourly snapshots, the folder empty in all he looks into: never one nobody looked at in its place, and «none holds more» only of those (R8) */
function testRestoreGapUnlooked(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonemany');
    $ctx = goneServer($tmp);
    $names = [];
    for ($i = 0; $i < RS_HOLDS_CHECK + 2; $i++) {
        $names[] = sprintf('uso-backup-202611%02d-%02d00', 1 + intdiv($i, 24), $i % 24);
    }
    foreach ($names as $i => $n) {
        @mkdir("$tmp/mnt/hazel/zzdom/.zfs/snapshot/$n/plain", 0755, true);
        $i < 2 && file_put_contents("$tmp/mnt/hazel/zzdom/.zfs/snapshot/$n/plain/long-deleted", 'x');
    }
    $ctx['snaps'] = ['hazel/zzdom' => array_map(fn ($n) => ['name' => $n, 'time' => (int) strtotime(substr($n, 11, 8) . ' ' . substr($n, 20, 2) . ':00')], $names)];
    $p = rsPlanFilesFor('/mnt/user/zzdom/plain', '', '', false, ['kind' => 'app', 'name' => 'zz', 'id' => 'zz', 'vm_state' => null], '20261204-100000', $ctx);
    $n = array_column($p['notes'], 'params', 'key');
    same('restore gap unlooked: the newest one looked at is chosen, not an older one nobody looked into; what is said is only of those looked at',
        ['run:' . substr(end($names), 11), RS_HOLDS_CHECK, false], [$p['target']['snap'], $n['note.files_empty_looked']['n'] ?? null, isset($n['note.files_empty_only'])]);
    $GLOBALS['rs'] = $saved;
}

/** Only the partner left (R1): the newest state there, the run's list written before its snapshot — a whole share into an empty one, the folder alone, an older state */
function testRestoreGapPartner(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonepartner');
    $ctx = goneServer($tmp);
    exec('rm -rf ' . escapeshellarg("$tmp/mnt/hazel/zzdom/.zfs"));
    $ctx['snaps'] = [];
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzdom/app 17G 96K /mnt/old/zzdom/app\n");
    touch("$tmp/place/server/zfs-list.txt", (int) strtotime('2026-12-02 10:59'));
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261202-1100', 'files' => [['path' => 'zfs-list.txt', 'run' => '20261202-1100']]]));
    $id = '20261204-090000-aa01';
    $ds = 'hazel/UnraidSecretaryOffice-restored/share-zzdom';
    $mnt = "$tmp/restored/OldNAS-share-zzdom";
    foreach (['app', 'plain', 'full'] as $d) {
        @mkdir("$mnt/$d", 0755, true);
    }
    file_put_contents("$mnt/full/a.txt", 'a');
    file_put_contents("$tmp/mounts", "$ds $mnt zfs ro 0 0\n");
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['restored_root' => "$tmp/restored", 'mounts_file' => "$tmp/mounts"]);
    rsPrivateDir(rsData());
    rsPrivateDir(rsDir($id));
    $pull = fn (string $run) => file_put_contents(rsDir($id) . '/journal.json', json_encode(['id' => $id, 'kind' => 'partner', 'what' => 'zzdom', 'target' => ['pair' => 'aabbccdd', 'unit' => 'share:zzdom', 'dataset' => $ds, 'path' => '/mnt/user/zzdom'],
        'result' => 'ok', 'steps' => [], 'created' => 1, 'finished' => 2, 'pulled' => [['dataset' => $ds, 'pair' => 'aabbccdd', 'partner' => 'OldNAS', 'unit' => 'share:zzdom', 'snap' => "uso-backup-$run",
        'time' => (int) rsRunTime($run), 'mount' => $mnt, 'path' => '/mnt/user/zzdom']]]));
    $plan = function (string $path, array $owner) use ($ctx): array { $c = $ctx; return rsPlanFilesFor($path, '', '', false, $owner + ['id' => 'zz', 'name' => 'zz', 'vm_state' => null], '20261204-100000', $c); };
    $names = fn (array $list, string $k): ?string => array_column($list, 'params', 'key')[$k]['names'] ?? null;
    $pull('20261202-1100');
    $p = $plan('/mnt/user/zzdom', ['kind' => 'share']);
    same('restore gap partner: the newest state into the empty share — the folder that was a dataset of its own is named before and in the result, an ordinary empty one is not',
        [['copy'], 'app', 'app', true, null], [array_values(array_intersect(array_column($p['steps'], 'do'), ['copy'])), $names($p['notes'], 'note.files_ds_gaps'), $names($p['after'], 'note.files_ds_gaps'),
         in_array('app', $p['steps'][array_search('copy', array_column($p['steps'], 'do'), true)]['exclude'] ?? [], true), $names($p['notes'], 'note.files_empty_listed')]);
    $p = $plan('/mnt/user/zzdom/app', ['kind' => 'app']);
    same('restore gap partner: … the folder alone — it isn\'t in this copy, never «empty»', [['restore_not_in_snapshot'], []], [array_column($p['blockers'], 'key'), $p['steps']]);
    $pull('20261201-1100');
    $p = $plan('/mnt/user/zzdom', ['kind' => 'share']);
    same('restore gap partner: an older state — nothing claimed as a fact, but named that it was a dataset at the last backup, in the result too', [null, 'app', 'app'],
        [$names($p['notes'], 'note.files_ds_gaps'), $names($p['notes'], 'note.files_empty_listed'), $names($p['after'], 'note.files_empty_listed')]);
    $GLOBALS['rs'] = $saved;
}

/** A dataset of its own is here with data, a partner's copy of the share around it: never swapped for the empty place in that copy (the code review, 2) */
function testRestoreGapLive(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonelive');
    $ctx = goneServer($tmp);
    foreach (['app', 'plain'] as $d) {
        @mkdir("$tmp/mnt/hazel/zzdom/$d", 0755, true);
        file_put_contents("$tmp/mnt/hazel/zzdom/$d/live.db", 'live');
    }
    $ctx['zfs']["$tmp/mnt/hazel/zzdom/app"] = 'hazel/zzdom/app';
    $id = '20261203-100000-aa01';
    $ds = 'hazel/zzdom.restored-20261203-100000';
    $mnt = "$tmp/restored/p1";
    foreach (['app', 'plain', 'full'] as $d) {
        @mkdir("$mnt/$d", 0755, true);
    }
    file_put_contents("$mnt/full/a.txt", 'a');
    file_put_contents("$tmp/mounts", "$ds $mnt zfs ro 0 0\n");
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'], ['restored_root' => "$tmp/restored", 'mounts_file' => "$tmp/mounts", 'inherited' => fn (string $ds): bool => true]);
    rsPrivateDir(rsData());
    rsPrivateDir(rsDir($id));
    file_put_contents(rsDir($id) . '/journal.json', json_encode(['id' => $id, 'kind' => 'partner', 'what' => 'zzdom', 'target' => ['pair' => 'aabbccdd', 'unit' => 'share:zzdom', 'dataset' => $ds, 'path' => '/mnt/user/zzdom'], 'result' => 'ok',
        'steps' => [], 'created' => 1, 'finished' => 2, 'pulled' => [['dataset' => $ds, 'pair' => 'aabbccdd', 'partner' => 'OldNAS', 'unit' => 'share:zzdom', 'snap' => 'uso-backup-20261130-0300', 'time' => 1, 'mount' => $mnt, 'path' => '/mnt/user/zzdom']]]));
    $plan = function (string $path, ?array $items, string $mode = 'swap') use ($ctx, $id): array {
        $c = $ctx;
        return rsPlanFilesFor($path, "partner:$id:share:zzdom", $mode, false, ['kind' => 'share', 'name' => 'zzdom', 'id' => 'zzdom', 'vm_state' => null], '20261204-100000', $c, $items);
    };
    $names = fn (array $p, string $k): ?string => array_column($p['notes'], 'params', 'key')[$k]['names'] ?? null;
    $from = fn (array $p): array => array_values(array_map(fn ($s) => basename((string) $s['path']), array_filter($p['steps'], fn ($s) => $s['do'] === 'aside')));
    $p = $plan('/mnt/user/zzdom', null);
    same('restore gap live: empty in the partner\'s copy, full here — not ticked, named; nothing that is here goes aside', [['full'], 'app, plain', [], null],
        [$p['target']['items'], $names($p, 'note.files_empty_kept'), $from($p), $names($p, 'note.files_ds_gaps')]);
    $said = fn (array $p, string $k): ?string => array_column($p['after'], 'params', 'key')[$k]['names'] ?? null;
    same('restore gap live: … and in the result', 'app, plain', $said($p, 'after.files_empty_kept'));
    $p = $plan('/mnt/user/zzdom', ['full']);
    same('restore gap live: … also with the entries ticked by hand', ['app, plain', 'app, plain'], [$names($p, 'note.files_empty_kept'), $said($p, 'after.files_empty_kept')]);
    $p = $plan('/mnt/user/zzdom', ['full', 'plain']);
    same('restore gap live: … ticked by the user himself — said what happens', [['full', 'plain'], 'plain', ['plain'], 'app'], [$p['target']['items'], $names($p, 'note.files_empty_over'), $from($p), $names($p, 'note.files_empty_kept')]);
    $p = $plan('/mnt/user/zzdom/app', null, '');       // (one folder: no entries to tick)
    same('restore gap live: … from the app\'s own row beside it, never over it by itself, and said to be empty', ['copy', false, true],
        [$p['method'], $p['steps'][0]['holds'] ?? null, (bool) preg_grep('/^note\.files_empty_/', array_column($p['notes'], 'key'))]);
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzdom/app 1G 96K /mnt/old/zzdom/app\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261130-0300']));
    $p = $plan('/mnt/user/zzdom', null);
    same('restore gap live: … the list of the copy\'s run says it was a dataset — not in it, though it is one here now', ['app', 'plain', ['full', 'plain']],
        [$names($p, 'note.files_ds_gaps'), $names($p, 'note.files_empty_kept'), array_column($p['options']['entries'], 'name')]);
    same('restore gap live: … the result says it too, ticked by hand or not', ['app', 'app'], [$said($p, 'note.files_ds_gaps'), $said($plan('/mnt/user/zzdom', ['full']), 'note.files_ds_gaps')]);
    $GLOBALS['rs'] = $saved;
}

/** All of an empty share comes back: a dataset deeper in it, empty in the state, is named before and after (the code review, 3) */
function testRestoreGapFill(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonefill');
    $w = fillServer($tmp, function (string $s): void {
        @mkdir("$s/app/pg", 0755, true);
        file_put_contents("$s/app/conf.txt", 'c');
    });
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzfill/app 1G 96K /mnt/old/zzfill/app\nold/zzfill/app/pg 1G 96K /mnt/old/zzfill/app/pg\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261201-0300']));
    $w['ctx']['old_shares'] = "$tmp/place/server/shares";
    $p = fillPlan($w, '20261214-150000');
    $names = fn (array $l): ?string => array_column($l, 'params', 'key')['note.files_empty_listed']['names'] ?? null;
    same('restore gap fill: the database\'s dataset in the app\'s folder, named in the preview and in the result', [true, 'app/pg', 'app/pg'], [array_column($p['steps'], 'fill', 'do')['copy'] ?? null, $names($p['notes']), $names($p['after'])]);
    ($w['stop'])();
    $GLOBALS['rs'] = $saved;
}

/** A dataset inside the app's folder, gone with its snapshots (the code review, 3): the rest comes back, that one is named — before and after */
function testRestoreGapInside(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgoneinside');
    $ctx = goneServer($tmp);
    $live = "$tmp/mnt/hazel/zzdom/app";
    foreach (['uso-backup-20261201-1100', 'uso-backup-20261202-1100'] as $n) {
        foreach (['pg', 'cache'] as $d) {
            @mkdir("$live/.zfs/snapshot/$n/$d", 0755, true);
        }
        file_put_contents("$live/.zfs/snapshot/$n/conf.txt", 'c');
    }
    $ctx['zfs'][$live] = 'hazel/zzdom/app';
    $ctx['snaps']['hazel/zzdom/app'] = $ctx['snaps']['hazel/zzdom'];
    $GLOBALS['rs']['inherited'] = fn (string $ds): bool => true;
    $history = ['2026-12-01.10:00:00 [txg:100] create hazel/zzdom/app (155)', '2026-12-01.10:01:00 [txg:110] create hazel/zzdom/app/pg (156)', '2026-12-03.10:01:00 [txg:900] destroy hazel/zzdom/app/pg (156) (bptree, mintxg=1)'];
    $plan = function (array $lines) use ($ctx): array {
        unset($GLOBALS['rs']['history']);
        $GLOBALS['rs']['history_lines'] = fn (string $pool): array => $lines;
        $c = $ctx;
        return rsPlanFilesFor('/mnt/user/zzdom/app', '', 'copy', false, ['kind' => 'app', 'name' => 'zz', 'id' => 'zz', 'vm_state' => null], '20261204-100000', $c);
    };
    $names = fn (array $p, string $k): ?string => array_column($p['notes'], 'params', 'key')[$k]['names'] ?? null;
    $p = $plan($history);
    same('restore gap inside: the pool\'s history knows it — named in the preview, carried to the copy; an ordinary empty folder isn\'t', ['pg', ['pg'], true], [$names($p, 'note.files_inner_gaps'), $p['steps'][0]['ds_gaps'] ?? null, $p['steps'][0]['holds'] ?? null]);
    same('restore gap inside: nobody knows of one — nothing said', [null, null], [$names($p = $plan([]), 'note.files_inner_gaps'), $p['steps'][0]['ds_gaps'] ?? null]);
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzdom/app 1G 96K /mnt/old/zzdom/app\nold/zzdom/app/pg 1G 96K /mnt/old/zzdom/app/pg\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261202-1100']));
    same('restore gap inside: the list of that very run knows it', 'pg', $names($plan([]), 'note.files_inner_gaps'));
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261203-1100']));
    same('restore gap inside: … another run\'s list — only said that it was one then', [null, 'pg'], [$names($p = $plan([]), 'note.files_inner_gaps'), $names($p, 'note.files_empty_listed')]);
    same('restore gap inside: … in the result too', true, in_array('note.files_empty_listed', array_column($p['after'], 'key'), true));
    // one that is a dataset here now and holds something: never plainly «done» either
    @mkdir("$live/cache", 0755, true);
    file_put_contents("$live/cache/x", 'x');
    $ctx['zfs']["$live/cache"] = 'hazel/zzdom/app/cache';
    unset($GLOBALS['rs']['history']);
    $GLOBALS['rs']['history_lines'] = fn (string $pool): array => [];
    $c = $ctx;
    $p = rsPlanFilesFor('/mnt/user/zzdom/app', '', 'copy', false, ['kind' => 'app', 'name' => 'zz', 'id' => 'zz', 'vm_state' => null], '20261204-100000', $c);
    same('restore gap inside: a live dataset, empty in the state', [['cache'], true], [$p['steps'][0]['ds_gaps'] ?? null, in_array('note.files_inner', array_column($p['notes'], 'key'), true)]);
    // the copy says it again
    rsPrivateDir(rsData());
    $id = '20261204-100000-9a92';
    rsPrivateDir(rsDir($id));
    @mkdir("$tmp/src/pg", 0755, true);
    file_put_contents("$tmp/src/conf.txt", 'c');
    $b = rsPlanBase('files', 'zz', ['path' => "$tmp/to"]);
    $b['stamp'] = '20261204-100000';
    $b['steps'] = [['do' => 'copy', 'from' => "$tmp/src", 'sources' => ["$tmp/src"], 'to' => "$tmp/to", 'dataset' => null, 'holds' => true, 'ds_gaps' => ['pg']]];
    $j = rsJournalNew($id, $b);
    $r = rsStep($j, 0);
    same('restore gap inside: … never plainly «done»', ['warning', 'copy_ds_gaps', 'pg', true], [$r['state'], $r['note'] ?? null, $r['params']['names'] ?? null, is_file("$tmp/to/conf.txt")]);
    $GLOBALS['rs'] = $saved;
}

/** A VM's folder without its disk in a state on a USB disk of plain files (the code review, 4): no state of the VM, however the disk stands */
function testRestoreGapUsb(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $w = fillServer(hardeningTmp('rsgoneusb'), function (string $s): void {
        @mkdir("$s/vm1");
        file_put_contents("$s/vm1/vdisk1.img", 'disk');
    });
    $tmp = dirname($w['user'], 3);
    $u = ufWorld("$tmp/usb");
    try {
        $GLOBALS['rs']['users'] = fn (array $paths, array $roots): array => [[], []];
        $state = '2026-12-14_0300';
        ufState("$tmp/usb/disk/Tower", 'Shares/zzfill', $state, 3, $u['server'], ['a.txt' => 'a'], ['files' => 1, 'bytes' => 1]);
        foreach (['vm1', 'plain'] as $d) {
            @mkdir("$tmp/usb/disk/Tower/Shares/zzfill/$state/$d");
        }
        rsfLook(UF_ID);
        rsfReleaseAll();
        $plan = function (string $name, string $snap) use ($w): array {
            $c = ['vm_dirs' => ['/mnt/user/zzfill/vm1' => true]] + $w['ctx'];
            return rsPlanFilesFor("/mnt/user/zzfill/$name", $snap, 'swap', false, ['kind' => 'vm', 'name' => 'vm1', 'id' => 'vm1', 'vm_state' => null], '20261215-170000', $c);
        };
        $p = $plan('vm1', 'usb:' . UF_ID . ":s:$state");
        same('restore gap usb: picked — the VM\'s disk isn\'t in it, nothing planned', [['restore_not_in_snapshot'], []], [array_column($p['blockers'], 'key'), $p['steps']]);
        same('restore gap usb: … the disk still open: never chosen before a state that holds the disk', 'name:manual-f', $plan('vm1', '')['target']['snap']);
        $p = $plan('plain', 'usb:' . UF_ID . ":s:$state");
        same('restore gap usb: an ordinary folder empty on it — said, the copy knows it', [true, false], [isset(array_column($p['notes'], 'params', 'key')['note.files_empty_only']), $p['steps'][0]['holds'] ?? null]);
        rsfReleaseAll();
    } finally {
        $u['stop']();
        ($w['stop'])();
        $GLOBALS['rs'] = $saved;
    }
}

/** A VM's empty folder on one disk while the other part of the same moment has its disk: nothing is missing (R11) */
function testRestoreGapTwin(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonetwin');
    $ctx = ['vm_dirs' => ['/mnt/user/zzdom/vmone' => true]] + goneServer($tmp);
    foreach (['uso-backup-20261201-1100', 'uso-backup-20261202-1100'] as $n) {
        file_put_contents("$tmp/mnt/hazel/zzdom/.zfs/snapshot/$n/vmone/vdisk1.img", 'x');
        @mkdir("$tmp/mnt/birch/zzdom/.zfs/snapshot/$n/vmone", 0755, true);
    }
    $ctx['fs']['birch'] = 'zfs';
    $ctx['zfs']["$tmp/mnt/birch/zzdom"] = 'birch/zzdom';
    $ctx['snaps']['birch/zzdom'] = $ctx['snaps']['hazel/zzdom'];
    $ctx['cfg'] = ['zzdom' => ['shareUseCache' => 'yes', 'shareCachePool' => 'hazel', 'shareCachePool2' => 'birch']];
    $ctx['disks']['birch'] = ['name' => 'birch', 'fsFree' => '100000000'];
    $c = $ctx;
    same('restore gap twin: the VM\'s row has no warning', 0, rsFolder('/mnt/user/zzdom/vmone', [], $c)['gaps']);
    $c = $ctx;
    $p = rsPlanFilesFor('/mnt/user/zzdom', '', 'copy', false, ['kind' => 'share', 'name' => 'zzdom', 'id' => 'zzdom', 'vm_state' => null], '20261204-100000', $c);
    same('restore gap twin: … nor has the whole share', [true, false], [in_array('vmone', array_column($p['options']['entries'], 'name'), true), isset(array_column($p['notes'], 'params', 'key')['note.files_ds_gaps_part'])]);
    unlink("$tmp/mnt/hazel/zzdom/.zfs/snapshot/uso-backup-20261202-1100/vmone/vdisk1.img");
    $memo = &rsHoldsMemo();
    $memo = ['holds' => [], 'dirty' => false];
    $c = $ctx;
    // the same for an app's dataset on one pool, with an empty folder of its name left on another (second look, B)
    $live = "$tmp/mnt/hazel/zzdom/app";
    foreach (['uso-backup-20261201-1100', 'uso-backup-20261202-1100'] as $n) {
        @mkdir("$live/.zfs/snapshot/$n", 0755, true);
        file_put_contents("$live/.zfs/snapshot/$n/a", 'a');
        @mkdir("$tmp/mnt/birch/zzdom/.zfs/snapshot/$n/app", 0755, true);
    }
    @mkdir("$tmp/mnt/birch/zzdom/app", 0755, true);
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nhazel/zzdom/app 1G 96K /mnt/hazel/zzdom/app\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261202-1100']));
    $c = array_replace_recursive($ctx, ['zfs' => [$live => 'hazel/zzdom/app'], 'snaps' => ['hazel/zzdom/app' => $ctx['snaps']['hazel/zzdom']]]);
    $f = rsFolder('/mnt/user/zzdom/app', [], $c);
    same('restore gap twin: a live dataset on one pool, an empty folder of its name on the other — all its snapshots, no warning', [true, 0], [$f['snaps'] >= 2, $f['gaps']]);
    $c = $ctx;
    check('restore gap twin: … the dataset gone — said', rsFolder('/mnt/user/zzdom/app', [], $c)['gaps'] > 0);
    $memo = ['holds' => [], 'dirty' => false];
    @unlink(rsHoldsFile());                                   // (what was remembered before the disk went)
    $c = $ctx;
    check('restore gap twin: … without its disk in any part it is said as before', rsFolder('/mnt/user/zzdom/vmone', [], $c)['gaps'] > 0);
    $GLOBALS['rs'] = $saved;
}

function testRestoreGapShare(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgoneshare');
    $ctx = ['vm_dirs' => ['/mnt/user/zzdom/vmone' => true]] + goneServer($tmp);
    $owner = ['kind' => 'share', 'name' => 'zzdom', 'id' => 'zzdom', 'vm_state' => null];
    $plan = function (string $mode, array $more = []) use ($ctx, $owner): array {
        $c = $more + $ctx;
        return rsPlanFilesFor('/mnt/user/zzdom', '', $mode, false, $owner, '20261204-100000', $c);
    };
    $note = fn (array $p, string $k): ?string => array_column($p['notes'], 'params', 'key')[$k]['names'] ?? null;
    $p = $plan('swap');
    same('restore gap share: a whole share — the folders that were datasets of their own are named, not brought back empty; an ordinary empty one comes back',
        ['app, vmone', null, ['full', 'plain'], ['app', 'vmone']],
        [$note($p, 'note.files_ds_gaps'), $note($p, 'note.files_gaps'), array_column($p['options']['entries'], 'name'), array_values(array_intersect($p['steps'][0]['exclude'] ?? [], ['app', 'vmone', 'plain']))]);
    $p = $plan('copy');
    same('restore gap share: … beside it the same', ['app, vmone', ['full', 'plain']], [$note($p, 'note.files_ds_gaps'), array_column($p['options']['entries'], 'name')]);
    same('restore gap share: … only what held something must bring something; an ordinary empty folder is no warning in a whole share (R6)', [['full', true], ['plain', null]],
        array_map(fn ($s) => [basename($s['sources'][0]), $s['holds'] ?? null], array_values(array_filter($p['steps'], fn ($s) => $s['do'] === 'copy'))));
    // one that is a dataset now is looked for in its own snapshots: of this very run — it comes from there; none of it — named (11)
    @mkdir("$tmp/mnt/hazel/zzdom/app/.zfs/snapshot/uso-backup-20261202-1100", 0755, true);
    file_put_contents("$tmp/mnt/hazel/zzdom/app/.zfs/snapshot/uso-backup-20261202-1100/x", 'x');
    $here = ['zfs' => ["$tmp/mnt/hazel/zzdom" => 'hazel/zzdom', "$tmp/mnt/hazel/zzdom/app" => 'hazel/zzdom/app']];
    $p = $plan('copy', $here + ['snaps' => $ctx['snaps'] + ['hazel/zzdom/app' => [$ctx['snaps']['hazel/zzdom'][1]]]]);
    same('restore gap share: … a dataset that is there with a snapshot of that run is no such folder', ['vmone', true], [$note($p, 'note.files_ds_gaps'), in_array('app', $p['target']['items'], true)]);
    same('restore gap share: … without one of that run it is', 'vmone, app', $note($plan('copy', $here), 'note.files_ds_gaps'));
    // nothing but such places in the newest state: the next one with something in it is chosen
    exec('rm -rf ' . escapeshellarg("$tmp/mnt/hazel/zzdom/app") . ' ' . escapeshellarg("$tmp/mnt/hazel/zzdom/.zfs/snapshot/uso-backup-20261202-1100/full") . ' '
        . escapeshellarg("$tmp/mnt/hazel/zzdom/.zfs/snapshot/uso-backup-20261202-1100/plain"));
    same('restore gap share: a state holding nothing but such places isn\'t the one preselected', 'run:20261201-1100', $plan('swap')['target']['snap']);
    $GLOBALS['rs'] = $saved;
}

/** No «done» for a restore that brought nothing */
function testRestoreGapCopy(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonecopy');
    @mkdir("$tmp/data", 0700, true);
    $GLOBALS['rs'] = ['data' => "$tmp/data/restore", 'job_file' => "$tmp/data/restore-job.json"] + $saved;
    rsPrivateDir(rsData());
    $id = '20261204-100000-9a92';
    rsPrivateDir(rsDir($id));
    @mkdir("$tmp/src/none", 0755, true);
    @mkdir("$tmp/src/some", 0755, true);
    file_put_contents("$tmp/src/some/a", 'a');
    $copy = function (string $from, string $to, array $more) use ($id, $tmp): array {
        $plan = rsPlanBase('files', 'zz', ['path' => "$tmp/$to"]);
        $plan['stamp'] = '20261204-100000';
        $plan['steps'] = [['do' => 'copy', 'from' => "$tmp/src/$from", 'sources' => ["$tmp/src/$from"], 'to' => "$tmp/$to", 'dataset' => null] + $more];
        $j = rsJournalNew($id, $plan);
        $r = rsStep($j, 0);
        return [$r['state'], $r['note'] ?? null, is_dir("$tmp/$to")];
    };
    same('restore gap copy: the plan saw something there and nothing is left — failed, nothing made', ['failed', 'copy_nothing', false], $copy('none', 'one', ['holds' => true]));
    same('restore gap copy: known to be empty — back, but never plainly «done»', ['warning', 'copy_empty', true], $copy('none', 'two', ['holds' => false]));
    same('restore gap copy: with something in it as ever', ['ok', null, true], $copy('some', 'three', ['holds' => true]));
    $GLOBALS['rs'] = $saved;
}

/** The share's own top folder: owner and rights of the state (F34) — on an empty share given back, on one with content only said */
function testRestoreShareRoot(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsroot');
    $w = fillServer($tmp, function (string $snap): void {
        file_put_contents("$snap/a.txt", 'a');
        @mkdir("$snap/b");
        chown($snap, 33);
        chgrp($snap, 100);
        chmod($snap, 0770);
    });
    chown($w['live'], 99);
    chgrp($w['live'], 100);
    $root = function () use ($w): array {
        clearstatcache();
        $s = stat($w['live']);
        return [decoct($s['mode'] & 07777), $s['uid'], $s['gid']];
    };
    $p = fillPlan($w, '20261214-100000');
    $n = array_column($p['notes'], 'params', 'key');
    same('restore share root: an empty share — said in the preview, a step of its own right after the copy, before anything starts again',
        [['33:100, 0770', '99:100, 0777'], ['stop', 'copy', 'share_root', 'start'], []],
        [[$n['note.share_root']['then'] ?? null, $n['note.share_root']['now'] ?? null], array_column($p['steps'], 'do'), array_column($p['blockers'], 'key')]);
    $GLOBALS['rs']['docker'] = '/bin/true';
    $id = '20261214-100000-9a92';
    rsPrivateDir(rsData());
    rsPrivateDir(rsDir($id));
    $j = rsJournalNew($id, $p);
    $got = [];
    foreach ($j['steps'] as $i => $s) {
        if (in_array($s['do'], ['copy', 'share_root'], true)) {
            $j['steps'][$i] = array_merge($j['steps'][$i], $r = rsStep($j, $i));
            $got[] = [$s['do'], $r['state'], $root()];
        }
    }
    same('restore share root: the copy leaves it, the step gives it back', [['copy', 'ok', ['777', 99, 100]], ['share_root', 'ok', ['770', 33, 100]]], $got);
    // the way back is the very last step, after everything is started again: 2.0.0, which doesn't know it, has done all the rest then (R7)
    $post = rsShareRootPost($p['putback_post'], $j);
    same('restore share root: «Put back» gives it the owner and rights from before, as its last step — none of it among the others', [['start', 'share_root'], false, 'ok', ['777', 99, 100]],
        [array_column($post, 'do'), in_array('share_root', array_column(rsUndoSteps($j), 'do'), true), rsDoShareRoot($j, $post[1])['state'], $root()]);
    $never = $j;
    $never['steps'] = array_map(fn ($s) => $s['do'] === 'share_root' ? ['state' => 'pending'] + array_diff_key($s, ['was' => 1]) : $s, $j['steps']);
    same('restore share root: … a restore that never came to it leaves it alone', ['start'], array_column(rsShareRootPost($p['putback_post'], $never), 'do'));
    // with something in it: left as it is, said with the command
    file_put_contents("{$w['live']}/mine.txt", 'mine');
    $p = fillPlan($w, '20261214-110000', 'swap');
    $n = array_column($p['notes'], 'params', 'key');
    same('restore share root: a share with content keeps its own; the difference is said with the command', [false, "chown 33:100 '/mnt/user/zzfill' && chmod 0770 '/mnt/user/zzfill'"],
        [in_array('share_root', array_column($p['steps'], 'do'), true), $n['note.share_root_differs']['command'] ?? null]);
    unlink("{$w['live']}/mine.txt");
    // the same already: no step, no word
    chown($w['live'], 33);
    chmod($w['live'], 0770);
    $p = fillPlan($w, '20261214-120000');
    same('restore share root: the same as here — nothing to do or say', [false, false], [in_array('share_root', array_column($p['steps'], 'do'), true), isset(array_column($p['notes'], 'params', 'key')['note.share_root'])]);
    // Kopia's word for «I know nothing of it»: root, r-xr-xr-x, 1970
    chown($w['snap'], 0);
    chgrp($w['snap'], 0);
    chmod($w['snap'], 0555);
    touch($w['snap'], 0);
    $p = fillPlan($w, '20261214-130000');
    same('restore share root: an owner the copy doesn\'t know is never taken over', false, in_array('share_root', array_column($p['steps'], 'do'), true));
    // out of an app's own Kopia source: the folder in between is the engine's `mkdir` (root:root 0755), nobody chose it (the code review, 5)
    $w['ctx']['snaps'] = [];
    $host = "$tmp/restore/apps_zz-20261213-180000";
    @mkdir("$host/zzfill/app", 0755, true);
    file_put_contents("$host/zzfill/app/x", 'x');
    chown("$host/zzfill", 1000);                                  // … or whoever Kopia runs as in its container
    chgrp("$host/zzfill", 1000);
    $kid = '20261213-180000-ab01';
    rsPrivateDir(rsDir($kid));
    file_put_contents(rsDir($kid) . '/journal.json', json_encode(['id' => $kid, 'kind' => 'kopia', 'what' => 'apps/zz', 'target' => ['source' => '.apps/zz', 'snapshot' => 'ab'], 'result' => 'ok', 'steps' => [['do' => 'kopia', 'state' => 'ok', 'host' => $host]], 'created' => 1, 'finished' => 2]));
    $p = fillPlan($w, '20261214-140000');
    same('restore share root: … nor is that of a folder the engine made on the way to an app\'s', ["kopia:$kid", false, []], [$p['target']['snap'], in_array('share_root', array_column($p['steps'], 'do'), true),
        array_values(preg_grep('/share_root/', array_column($p['notes'], 'key')))]);
    ($w['stop'])();
    $GLOBALS['rs'] = $saved;
}

/** A copy pulled from a partner whose dataset here is gone still has a place to go to (F19) */
function testRestorePulledPlace(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $savedBin = getenv('OFFICE_PARTNER_BIN');
    $tmp = hardeningTmp('rspulled');
    @mkdir("$tmp/bin", 0755, true);
    // zz-pool and zz-pool/domains are here, the VM's own dataset is gone; zz-alt lies elsewhere
    file_put_contents("$tmp/bin/zfs", "#!/bin/bash\nds=\"\${@: -1}\"\ncase \"\$ds\" in\n zz-pool) echo /mnt/zz-pool;;\n zz-pool/domains) echo /mnt/zz-pool/domains;;\n zz-alt) echo /somewhere;;\n"
        . " *) echo \"cannot open '\$ds': dataset does not exist\" >&2; exit 1;;\nesac\n");
    chmod("$tmp/bin/zfs", 0755);
    putenv("OFFICE_PARTNER_BIN=$tmp/bin");
    try {
        same('restore pulled place: by the nearest dataset above it that is here; a share by its name; never the backup place, nor one that lies outside the shares',
            ['/mnt/user/domains/VM one', '/mnt/user/media', '/mnt/user/media', null, null],
            [rspPlacePath('zz-pool/domains/VM one', 'vm:VM one'), rspPlacePath('zz-pool/media', 'share:media'), rspPlacePath('zz-alt/x', 'share:media'), rspPlacePath('zz-pool/office', 'place'),
             rspPlacePath('zz-alt/vm', 'vm:vm')]);
        // a pull from before 2.0.1: its journal has no place
        $GLOBALS['rs']['data'] = "$tmp/data";
        $GLOBALS['rs']['job_file'] = "$tmp/job.json";
        rsPrivateDir("$tmp/data");
        foreach (['20261222-205000-aa01' => ['vm:VM_one', 'zz-pool/domains/VM_one.restored-20261222-205000'], '20261222-205100-aa02' => ['place', 'zz-pool/office.restored-20261222-205100']] as $id => [$unit, $ds]) {
            rsPrivateDir("$tmp/data/$id");
            $j = ['id' => $id, 'kind' => 'partner', 'what' => $unit, 'target' => ['pair' => 'aabbccdd', 'unit' => $unit, 'dataset' => $ds, 'path' => null], 'result' => 'ok', 'steps' => [], 'created' => 1, 'finished' => 2,
                  'pulled' => [['dataset' => $ds, 'pair' => 'aabbccdd', 'partner' => 'OldNAS', 'unit' => $unit, 'snap' => 'uso-backup-20261222-0300', 'time' => 1, 'mount' => null, 'path' => null]]];
            file_put_contents("$tmp/data/$id/journal.json", json_encode($j));
        }
        $rows = array_column(rsJournals(), null, 'id');
        same('restore pulled place: … an earlier pull gets it too — on its row (the page) and as a state to restore from', ['/mnt/user/domains/VM_one', null, ['place' => null, 'vm:VM_one' => '/mnt/user/domains/VM_one']],
            [$rows['20261222-205000-aa01']['target']['path'], $rows['20261222-205100-aa02']['target']['path'], (function ($p) { ksort($p); return $p; })(array_column(rspPulled(), 'path', 'unit'))]);
    } finally {
        putenv($savedBin === false ? 'OFFICE_PARTNER_BIN' : "OFFICE_PARTNER_BIN=$savedBin");
        $GLOBALS['rs'] = $saved;
    }
}

/** What a Kopia restore of an app's own source holds of it — looked at, never taken from settings a new server hasn't (F32, F16) */
function testRestoreKopiaHolds(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsholds');
    $GLOBALS['rs']['data'] = "$tmp/data";
    $GLOBALS['rs']['job_file'] = "$tmp/job.json";
    rsPrivateDir("$tmp/data");
    @mkdir("$tmp/got/zzapps/cloud", 0755, true);
    $id = '20261222-201900-ab01';
    rsPrivateDir("$tmp/data/$id");
    $row = ['id' => $id, 'kind' => 'kopia', 'what' => 'apps/zz-cloud', 'target' => ['source' => '.apps/zz-cloud', 'snapshot' => 'ab'], 'result' => 'ok'];
    file_put_contents("$tmp/data/$id/journal.json", json_encode($row + ['steps' => [['do' => 'kopia', 'state' => 'ok', 'host' => "$tmp/got"]], 'created' => 1, 'finished' => 2]));
    $apps = [['id' => 'zz-cloud', 'folders' => [['path' => '/mnt/user/zzapps/cloud']], 'shares' => [['path' => '/mnt/user/zzcloud']]], ['id' => 'zz-other', 'folders' => [['path' => '/mnt/user/zzapps/other']], 'shares' => []]];
    $of = fn (array $more = []): array => (fn (array $r): array => isset($r['holds']) ? [$r['holds'], $r['lacks']] : [])(rsKopiaHolds([array_replace($row, $more)], $apps, [], ['fs' => []])[0]);
    same('restore kopia holds: the app\'s folder is in it, the share it uses is not', [['/mnt/user/zzapps/cloud'], ['/mnt/user/zzcloud']], $of());
    // a share mounted split over its pools: <share>/<pool>/<folder> (the code review, 7) - only by the snapshot's own tag (second look, A)
    $split = fn (array $target): array => array_replace($row, ['target' => $target + $row['target']]);
    $put = fn (array $r, string $host) => file_put_contents("$tmp/data/$id/journal.json", json_encode($r + ['steps' => [['do' => 'kopia', 'state' => 'ok', 'host' => $host]], 'created' => 1, 'finished' => 2]));
    $cand = fn (string $folder): ?string => rsKopiaCand(rsJournalRow((array) rsJournal($id)), 'zzapps', $folder)[1];
    @mkdir("$tmp/got2/zzapps/hazel/cloud", 0755, true);
    $put($tagged = $split(['split' => ['zzapps']]), "$tmp/got2");
    same('restore kopia holds: a split share — found in its part, brought back from there; its parts are never the share itself',
        [[['/mnt/user/zzapps/cloud'], ['/mnt/user/zzcloud']], "$tmp/got2/zzapps/hazel/cloud", null, null], [$of($tagged), $cand('cloud'), $cand('hazel'), $cand('')]);
    @mkdir("$tmp/got2/zzapps/birch/cloud", 0755, true);
    same('restore kopia holds: … in two parts — nothing claimed, never «not in this copy»', [[], ['/mnt/user/zzcloud']], $of($tagged));
    @mkdir("$tmp/got3/zzapps/cloud/nginx", 0755, true);
    $put($row, "$tmp/got3");
    $ngx = [['id' => 'zz-cloud', 'folders' => [['path' => '/mnt/user/zzapps/cloud'], ['path' => '/mnt/user/zzapps/nginx']], 'shares' => []]];
    $c = ['cfg' => [], 'fs' => [], 'zfs' => [], 'snaps' => [], 'asleep' => [], 'settings' => []];
    same('restore kopia holds: no such tag — the folder «nginx» inside the cloud\'s own is never the app nginx\'s, nor a state of it',
        [["$tmp/got3/zzapps/cloud", null], [['/mnt/user/zzapps/cloud'], ['/mnt/user/zzapps/nginx']], [1, 0]],
        [[$cand('cloud'), $cand('nginx')], (fn (array $r): array => [$r['holds'], $r['lacks']])(rsKopiaHolds([$row], $ngx, [], ['fs' => []])[0]),
         [count(rsKopiaRestored('/mnt/user/zzapps/cloud', $c)), count(rsKopiaRestored('/mnt/user/zzapps/nginx', $c))]]);
    // his look never wakes a disk (R10): the restore folder's share asleep — what he saw last, else nothing said
    $far = json_encode($row + ['steps' => [['do' => 'kopia', 'state' => 'ok', 'host' => '/mnt/user/zzrestore/got']], 'created' => 1, 'finished' => 2]);
    file_put_contents("$tmp/data/$id/journal.json", $far);
    $ctx = ['fs' => ['disk1' => 'xfs'], 'asleep' => ['disk1' => true], 'settings' => [], 'cfg' => ['zzrestore' => ['shareUseCache' => 'no']]];
    $GLOBALS['rs']['state'] = ['restores' => []];
    $blind = rsKopiaHolds([$row], $apps, [], $ctx)[0];
    $GLOBALS['rs']['state'] = ['restores' => [$row + ['holds' => ['/a'], 'lacks' => ['/b']]]];
    $kept = rsKopiaHolds([$row], $apps, [], $ctx)[0];
    same('restore kopia holds: on a sleeping disk — never looked at: nothing said, or what he saw last', [false, ['/a'], ['/b']], [isset($blind['holds']), $kept['holds'] ?? null, $kept['lacks'] ?? null]);
    same('restore kopia holds: … the page is told that he hasn\'t looked yet', [true, false], [$blind['holds_asleep'] ?? false, $kept['holds_asleep'] ?? false]);
    file_put_contents("$tmp/data/$id/journal.json", json_encode($row + ['steps' => [['do' => 'kopia', 'state' => 'ok', 'host' => "$tmp/got"]], 'created' => 1, 'finished' => 2]));
    same('restore kopia holds: nothing said of a share\'s source, one that failed or was put back', [[], [], []],
        [$of(['target' => ['source' => 'zzapps', 'snapshot' => 'ab']]), $of(['result' => 'failed']), $of(['putback' => ['id' => 'x', 'result' => 'ok']])]);
    $GLOBALS['rs'] = $saved;
}

/** One container as the engine's package has it (docker inspect) */
function goneContainer(string $name, array $nets = [], array $more = []): array
{
    return $more + ['name' => $name, 'image' => "img/$name:1", 'digests' => [], 'template' => '', 'service' => '', 'inspect' => [
        'Config' => ['Env' => ['PATH=/bin', 'TZ=UTC', 'DB_PASSWORD=zz-secret-value', "bad name=x"]],
        'HostConfig' => ['NetworkMode' => (string) (array_key_first($nets) ?? 'bridge'), 'PortBindings' => ['80/tcp' => [['HostIp' => '', 'HostPort' => '8080']], '53/udp' => [['HostIp' => '192.0.2.7', 'HostPort' => '53']]],
                         'RestartPolicy' => ['Name' => 'unless-stopped'], 'Devices' => [['PathOnHost' => '/dev/dri']], 'Privileged' => false],
        'Mounts' => [['Type' => 'bind', 'Source' => '/mnt/user/zzapps/a', 'Destination' => '/data', 'RW' => true], ['Type' => 'volume', 'Name' => 'zzvol', 'Source' => '/var/lib/docker/volumes/zzvol/_data', 'Destination' => '/v', 'RW' => false]],
        'NetworkSettings' => ['Networks' => $nets]]];
}

/** The Docker networks of their own the apps need (F35): once each, who needs them, the command — before Unraid sets «None» */
function testRestoreAppNetworks(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsnets');
    $ep = fn (string $gw = '172.18.0.1', ?string $fixed = null): array => ['Gateway' => $gw, 'IPPrefixLen' => 16, 'IPAMConfig' => $fixed === null ? null : ['IPv4Address' => $fixed]];
    $pkg = fn (string $id, array $containers, array $files = [], array $more = []): array => rsAppPackage($more + ['name' => $id, 'containers' => $containers, 'files' => $files], $id, "$tmp/$id");
    $tpl = [['path' => 'my-zz.xml', 'what' => 'template']];
    @mkdir("$tmp/stack/compose", 0755, true);
    file_put_contents("$tmp/stack/compose/docker-compose.yml", "services:\n  a:\n    image: x\n    networks: [zz-shared, front]\nnetworks:\n  zz-shared:\n    external: true\n  front:\n    name: zz-front\n");
    $apps = [$pkg('cloud', [goneContainer('cloud', ['zz-apps' => $ep()], ['template' => 'my-zz.xml'])], $tpl), $pkg('db', [goneContainer('db', ['zz-apps' => $ep()], ['template' => 'my-zz.xml'])], $tpl),
        $pkg('fix', [goneContainer('fix', ['zz-fix' => $ep('10.9.0.1', '10.9.0.5')], ['template' => 'my-zz.xml'])], $tpl), $pkg('lan', [goneContainer('lan', ['br0.5' => $ep('192.0.2.1')], ['template' => 'my-zz.xml'])], $tpl),
        $pkg('plain', [goneContainer('plain')], $tpl), $pkg('odd', [goneContainer('odd', ['zz;reboot' => $ep()])], $tpl),
        $pkg('stack', [goneContainer('stack', ['stack_default' => $ep(), 'zz-shared' => $ep(), 'zz-front' => $ep()])], [['path' => 'compose/docker-compose.yml', 'what' => 'compose']], ['compose' => ['project' => 'stack', 'manager_dir' => 'stack']])];
    file_put_contents("$tmp/routes", "Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\tMTU\tWindow\tIRTT\nbr0\t00000000\t010200C0\t0003\t0\t0\t1\t00000000\t0\t0\t0\n"
        . "br0\t000200C0\t00000000\t0001\t0\t0\t1\t00FFFFFF\t0\t0\t0\nbr-0123456789ab\t0000140A\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n");       // br0 192.0.2.0/24, a Docker network 10.20.0.0/16
    $GLOBALS['rs']['routes_file'] = "$tmp/routes";
    file_put_contents("$tmp/docker.cfg", "DOCKER_USER_NETWORKS=\"remove\"\n");
    $GLOBALS['rs']['docker_cfg'] = "$tmp/docker.cfg";
    $GLOBALS['rs']['nets_here'] = ['bridge', 'host', 'none', 'zz-shared'];
    $n = rsaNetworks($apps);
    same('restore networks: each once with everyone who needs it; Unraid\'s own told apart; one a stack makes itself, bridge and a name no network has left out',
        [['br0.5', true, false, null, ['lan']], ['zz-apps', false, false, 'docker network create zz-apps', ['cloud', 'db']], ['zz-fix', false, false, 'docker network create --subnet 10.9.0.0/16 --gateway 10.9.0.1 zz-fix', ['fix']],
         ['zz-shared', false, true, 'docker network create zz-shared', ['stack']]],
        array_map(fn ($x) => [$x['name'], $x['unraid'], $x['here'], $x['command'], $x['containers']], $n['list']));
    same('restore networks: the old address range is named, in the command only where a container has a fixed address in it; Unraid doesn\'t keep them here', ['172.18.0.0/16', false, true], [$n['list'][1]['subnet'], $n['keep'], $n['known']]);
    file_put_contents("$tmp/docker.cfg", "DOCKER_USER_NETWORKS=\"preserve\"\n");
    $GLOBALS['rs']['nets_here'] = null;
    $n = rsaNetworks($apps);
    same('restore networks: Docker silent — not known, never «missing»; kept by Unraid\'s setting', [false, null, true, []], [$n['known'], $n['list'][1]['here'], $n['keep'], rsaNetNotes($apps[0])]);
    // the plan of the template: said before the user presses «Apply»
    $GLOBALS['rs']['nets_here'] = ['bridge'];
    @mkdir("$tmp/cloud", 0755, true);
    file_put_contents("$tmp/cloud/my-zz.xml", '<Container></Container>');
    $p = rsPlanConfigFor($apps[0], $apps[0], null, [['what' => 'template', 'from' => "$tmp/cloud/my-zz.xml", 'to' => "$tmp/flash/my-zz.xml", 'now' => 'missing']], '20261222-200000', "$tmp/aside");
    same('restore networks: the preview of its template says it first, with the command', ['note.net_missing', 'zz-apps', 'cloud', 'docker network create zz-apps', ['put']],
        [$p['notes'][0]['key'], ...array_values($p['notes'][0]['params']), array_column($p['steps'], 'do')]);
    $GLOBALS['rs'] = $saved;
}

/** A fixed address in a range this server's own network uses (R3): never a command that would make it an ordinary network */
function testRestoreNetTaken(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rstaken');
    file_put_contents("$tmp/routes", "Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\tMTU\tWindow\tIRTT\nbr0\t00000000\t010200C0\t0003\t0\t0\t1\t00000000\t0\t0\t0\n"
        . "br0\t000200C0\t00000000\t0001\t0\t0\t1\t00FFFFFF\t0\t0\t0\nbr-0123456789ab\t0000140A\t00000000\t0001\t0\t0\t0\t0000FFFF\t0\t0\t0\n");
    $GLOBALS['rs']['routes_file'] = "$tmp/routes";
    same('restore net taken: the LAN\'s range, one around it, one inside it; another Docker network\'s; free ones', ['lan', 'lan', 'lan', 'docker', null, null],
        array_map('rsaTaken', ['192.0.2.0/24', '192.0.0.0/16', '192.0.2.64/26', '10.20.0.0/16', '192.0.3.0/24', '172.18.0.0/16']));
    $GLOBALS['rs']['docker_cfg'] = "$tmp/none";
    $of = function (string $gw, int $len, array $here) use ($tmp): array {
        $GLOBALS['rs']['nets_here'] = $here;
        $a = rsAppPackage(['name' => 'zz', 'containers' => [goneContainer('zz', ['zz-net' => ['Gateway' => $gw, 'IPPrefixLen' => $len, 'IPAMConfig' => ['IPv4Address' => $gw . '9']]], ['template' => 'my-zz.xml'])], 'files' => [['path' => 'my-zz.xml', 'what' => 'template']]], 'zz', "$tmp/zz");
        return [rsaNetworks([$a])['list'][0]['command'], rsaNetNotes($a)[0]['key'] ?? null, isset(rsaNetNotes($a)[0]['params']['command'])];
    };
    same('restore net taken: in this LAN — no command, said why, in the preview too', [null, 'note.net_lan', false], $of('192.0.2.1', 24, ['bridge']));
    same('restore net taken: … used by another Docker network here', [null, 'note.net_docker', false], $of('10.20.0.1', 16, ['bridge']));
    same('restore net taken: … by itself, as it is here (the printed guide keeps its command)', ['docker network create --subnet 10.20.0.0/16 --gateway 10.20.0.1 zz-net', null, false], $of('10.20.0.1', 16, ['bridge', 'zz-net']));
    same('restore net taken: … on the old server in its LAN: none there either', [null, null, false], $of('192.0.2.1', 24, ['bridge', 'zz-net']));
    same('restore net taken: a free range — the command as before', ['docker network create --subnet 10.9.0.0/16 --gateway 10.9.0.1 zz-net', 'note.net_missing', true], $of('10.9.0.1', 16, ['bridge']));
    $GLOBALS['rs'] = $saved;
}

/** Which networks a compose stack only uses, by its own files (R4): one it makes itself is never missing */
function testRestoreStackNets(): void
{
    $tmp = hardeningTmp('rsstacknets');
    $of = function (string $yml, string $more = '') use ($tmp): array {
        file_put_contents("$tmp/a.yml", $yml);
        file_put_contents("$tmp/b.yaml", $more);
        $s = rsaStackNets(["$tmp/a.yml", "$tmp/b.yaml", "$tmp/none.yml"]);
        $n = array_map('strval', array_keys($s['names']));
        sort($n);
        return [$n, $s['open']];
    };
    same('restore stack nets: external ones, by their key, their name, the old way, on one line, quoted, with a note behind', [['a', 'b-real', 'c-real', 'd-real', 'e'], false],
        $of("services:\n  x:\n    networks:\n      - own\n      - a\nnetworks:\n  # theirs\n  a:\n    external: true   # made by hand\n  b:\n    name: b-real\n    external: true\n  c:\n    external:\n      name: c-real\n"
            . "  d: { name: d-real, external: true }\n  \"e\":\n    external: \"true\"\n  own:\n    name: proxy\n  def:\n  f:\n    external: false\n    driver_opts:\n      name: z\nvolumes:\n  v:\n    external: true\n"));
    same('restore stack nets: nothing of the networks\' part — none; a service that lives in a network by network_mode', [['lan'], false], $of("services:\n  x:\n    network_mode: lan\n"));
    same('restore stack nets: made external by a second file; a name out of a variable', [['${NET:-proxy}', 'a'], true], $of("networks:\n  a:\n    driver: bridge\n", "networks:\n  a:\n    external: true\n  p:\n    name: \${NET:-proxy}\n    external: true\n"));
    @mkdir("$tmp/zz/compose", 0755, true);
    $nets = function (string $yml) use ($tmp): array {
        file_put_contents("$tmp/zz/compose/compose.yaml", $yml);
        $a = rsAppPackage(['name' => 'zz', 'compose' => ['project' => 'zz'], 'containers' => [goneContainer('zz', ['proxy' => [], 'zz_default' => []])], 'files' => [['path' => 'compose/compose.yaml', 'what' => 'compose']]], 'zz', "$tmp/zz");
        return array_column($a['containers'][0]['nets'], 'name');
    };
    same('restore stack nets: a network of its own with a name of its own isn\'t missing; an external one is; one behind a variable too', [[], ['proxy'], ['proxy']],
        [$nets("networks:\n  proxy:\n    name: proxy\n"), $nets("networks:\n  proxy:\n    external: true\n"), $nets("networks:\n  default:\n    name: zz_default\n  p:\n    name: \${NET}\n    external: true\n")]);
}

/** A container that came from no template and no compose file (F39): the facts to make it again — never a variable's value */
function testRestoreByHand(): void
{
    $pkg = fn (array $files, array $more = []): array => rsAppPackage($more + ['name' => 'zz', 'containers' => [goneContainer('zz', ['zz-apps' => []])], 'files' => $files], 'zz', '/nowhere/zz');
    $p = $pkg([]);
    same('restore by hand: image, folders, ports, network, restart, devices and the names of the variables',
        ['img/zz:1', [['from' => '/mnt/user/zzapps/a', 'to' => '/data', 'ro' => false, 'volume' => false], ['from' => 'zzvol', 'to' => '/v', 'ro' => true, 'volume' => true]], ['8080 → 80/tcp', '192.0.2.7:53 → 53/udp'],
         ['TZ', 'DB_PASSWORD'], ['/dev/dri'], ['zz-apps'], 'unless-stopped'],
        [$p['containers'][0]['image'], ...array_values(array_intersect_key($p['containers'][0]['again'], array_flip(['folders', 'ports', 'vars', 'devices', 'networks', 'restart'])))]);
    $two = rsAppPackage(['name' => 'zz', 'containers' => [goneContainer('one', [], ['template' => 'my-one.xml']), goneContainer('two')], 'files' => [['path' => 'my-one.xml', 'what' => 'template']]], 'zz', '/nowhere/zz');
    same('restore by hand: of two containers only one has a template — the other is named', ['two'], rsaByHand($two));
    check('restore by hand: no value of a variable leaves the package', !str_contains(json_encode($p), 'zz-secret-value'));
    same('restore by hand: with a template or a compose file — nothing of it', [[], []],
        [rsaByHand($pkg([['path' => 'my-zz.xml', 'what' => 'template']])), rsaByHand($pkg([['path' => 'compose/compose.yaml', 'what' => 'compose']], ['compose' => ['project' => 'zz']]))]);
    same('restore by hand: said when its data is chosen — not while the container is here', [['note.by_hand', ['n' => 1, 'names' => 'zz', 'app' => 'zz']], null],
        [array_values(array_intersect_key(rsaByHandNote($p, []), ['key' => 1, 'params' => 1])), rsaByHandNote($p, ['zz' => false])]);
}

/** A Nextcloud brought back in maintenance mode whose container came only later: the promise is kept (F17); a newer image says «upgrade» (F36) */
function testRestoreNextcloudLater(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $savedNc = $GLOBALS['rsNc'] ?? null;
    $tmp = hardeningTmp('rsnc');
    @mkdir("$tmp/ub/state", 0755, true);
    rsPrivateDir("$tmp/data");
    // docker as a file of facts: is it running, since when, what runs in it, what occ says; «--off» changes it
    file_put_contents("$tmp/docker", "#!/bin/bash\ncd " . escapeshellarg($tmp) . "\necho \"\$*\" >> log\ncase \"\$1\" in\n inspect) cat running 2>/dev/null || exit 1;;\n top) cat top;;\n exec) case \"\$*\" in\n"
        . "  *'maintenance:mode --off') [ -f stuck ] && { echo no >&2; exit 1; }; sed -i 's/\"maintenance\":true/\"maintenance\":false/' status;;\n  *status*) cat status; [ -f dbdown ] && exit 1; exit 0;;\n esac;;\nesac\n");
    chmod("$tmp/docker", 0755);
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'] ?? [], ['data' => "$tmp/data", 'job_file' => "$tmp/job.json", 'ub_data' => "$tmp/ub", 'docker' => "$tmp/docker"]);
    $now = time();
    $set = function (array $f) use ($tmp): void {
        foreach (['running', 'top', 'status', 'stuck', 'dbdown'] as $k) {
            @unlink("$tmp/$k");
        }
        foreach ($f as $k => $v) {
            file_put_contents("$tmp/$k", $v);
        }
    };
    $up = fn (int $ago): string => 'true ' . gmdate('Y-m-d\TH:i:s\Z', $now - $ago) . "\n";
    $st = fn (bool $m, bool $u = false): string => "a warning of php\n" . json_encode(['installed' => true, 'version' => '1', 'maintenance' => $m, 'needsDbUpgrade' => $u]) . "\n";
    $web = "UID PID CMD\nroot 1 apache2 -DFOREGROUND\n";
    $id = '20261222-202900-cd01';
    $journal = function (array $step = [], array $more = []) use ($id, $now, $tmp): void {
        rsPrivateDir("$tmp/data/$id");
        file_put_contents("$tmp/data/$id/journal.json", json_encode($more + ['id' => $id, 'kind' => 'files', 'what' => 'x', 'target' => [], 'created' => $now - 900, 'finished' => $now - 800, 'result' => 'warnings',
            'steps' => [['do' => 'copy', 'state' => 'ok'], $step + ['do' => 'maintenance_off', 'container' => 'zz-cloud', 'occ' => '/var/www/html/occ', 'user' => 'www-data', 'state' => 'warning', 'note' => 'nc_not_running', 'params' => ['x' => 1]]]]));
    };
    $word = fn (): array => (fn (array $j): array => [$j['result'], $j['steps'][1]['state'], $j['steps'][1]['note'] ?? null])((array) rsJournal($id));
    try {
        $journal();
        same('restore nextcloud later: the step stays open while the container is not there', [['zz-cloud', 'nc_not_running', 1]], array_map(fn ($o) => [$o['container'], $o['note'], $o['step']], rsnOpen()));
        $look = function (array $f) use ($set, $word): array {
            $set($f);
            return [rsnJob(), $word()];
        };
        $wait = [0, ['warnings', 'warning', 'nc_not_running']];
        same('restore nextcloud later: no container, its start script at work, an upgrade going on, a database that doesn\'t answer — nothing is touched', [$wait, $wait, $wait, $wait],
            [$look([]), $look(['running' => $up(30), 'top' => "x\nroot 1 /bin/sh /entrypoint.sh apache2-foreground\nroot 9 rsync -rlDog /usr/src\n", 'status' => $st(true)]),
             $look(['running' => $up(4000), 'top' => $web . "www-data 7 php /var/www/html/occ upgrade\n", 'status' => $st(true)]), $look(['running' => $up(4000), 'top' => $web, 'status' => "An unhandled exception\n", 'dbdown' => ''])]);
        touch("$tmp/ub/state/maintenance");
        same('restore nextcloud later: a backup run has the mode on — its business', $wait, $look(['running' => $up(4000), 'top' => $web, 'status' => $st(true)]));
        unlink("$tmp/ub/state/maintenance");
        // … also one that starts while Nextcloud still answers (the code review, 11)
        $was = (string) file_get_contents("$tmp/docker");
        file_put_contents("$tmp/docker", str_replace('*status*) cat status;', '*status*) cat status; touch ' . escapeshellarg("$tmp/ub/state/maintenance") . ';', $was));
        same('restore nextcloud later: … a run that starts in between too', $wait, $look(['running' => $up(4000), 'top' => $web, 'status' => $st(true)]));
        file_put_contents("$tmp/docker", $was);
        unlink("$tmp/ub/state/maintenance");
        check('restore nextcloud later: … until then no switch was asked for', !str_contains((string) file_get_contents("$tmp/log"), 'maintenance:mode'));
        same('restore nextcloud later: the image is newer than the data — said, with the command, never done for the user', [RSN_CHANGED, ['warnings', 'warning', 'nc_upgrade'], 'docker exec -u www-data zz-cloud php /var/www/html/occ upgrade'],
            [...$look(['running' => $up(4000), 'top' => $web, 'status' => $st(true, true)]), rsJournal($id)['steps'][1]['params']['command'] ?? null]);
        same('restore nextcloud later: a switch that fails is said, and stays open', [RSN_CHANGED, ['warnings', 'warning', 'nc_maintenance_failed'], 1], [...$look(['running' => $up(4000), 'top' => $web, 'status' => $st(true), 'stuck' => '']), count(rsnOpen())]);
        same('restore nextcloud later: running and answering — off, said in the restore\'s entry, which is done now; nothing open any more', [RSN_CHANGED, ['ok', 'ok', 'nc_off_later'], []],
            [...$look(['running' => $up(700), 'top' => $web, 'status' => $st(true)]), rsnOpen()]);
        $journal();
        same('restore nextcloud later: off already (the user did it) — said so, no switch', [RSN_CHANGED, ['ok', 'ok', 'nc_off_seen']], $look(['running' => $up(700), 'top' => $web, 'status' => $st(false)]));
        $journal([], ['finished' => $now - RSN_FOR - 1]);
        $old = count(rsnOpen());
        $journal([], ['putback' => ['id' => '20261222-210000-cd02', 'result' => 'ok']]);
        $back = count(rsnOpen());
        $journal(['container' => 'zz; reboot']);
        same('restore nextcloud later: over after seven days, put back, or a name no container has', [0, 0, 0], [$old, $back, count(rsnOpen())]);
        // the tick: nothing open — no job, and the journals aren't read again until a restore ends
        unset($GLOBALS['rsNc']);
        $GLOBALS['rs']['nc_hired'] = fn (): bool => true;
        rsnTick();
        $journal();
        $GLOBALS['rsNc']['next'] = 0.0;
        rsnTick();
        $kept = $GLOBALS['rsNc']['open'];
        file_put_contents("$tmp/job.json", json_encode(['id' => $id, 'result' => 'warnings']));
        $GLOBALS['rsNc']['next'] = 0.0;
        rsnTick();
        same('restore nextcloud later: the tick reads them at the start and when a restore ended; no job without the container running', [[], 1, null], [$kept, count($GLOBALS['rsNc']['open']), $GLOBALS['rsNc']['process']]);
    } finally {
        $GLOBALS['rs'] = $saved;
        $GLOBALS['rsNc'] = $savedNc;
    }
}

/** A share name ZFS refuses, said in the preview with the way out (F8); a share not on Unraid's list yet is there (F13) */
function testRestoreOddShares(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsodd');
    @mkdir("$tmp/mnt/hazel", 0755, true);
    @mkdir("$tmp/mnt/disk1", 0755, true);
    $ctx = ['mnt' => "$tmp/mnt", 'fs' => ['hazel' => 'zfs', 'disk1' => 'xfs'], 'asleep' => [], 'settings' => [], 'cfg' => []];
    $key = fn (string $share, string $primary): ?array => rsZfsName($share, ['primary' => $primary], $ctx);
    same('restore odd share: an umlaut and a ZFS pool first — blocked, with the command that makes its folder once', ['restore_share_zfs_name', "mkdir -m 777 '/mnt/hazel/Zz Ärger' && chown nobody:users '/mnt/hazel/Zz Ärger'"],
        [$key('Zz Ärger', 'hazel')['key'] ?? null, $key('Zz Ärger', 'hazel')['params']['command'] ?? null]);
    same('restore odd share: a name ZFS takes (a blank too), a pool of another kind, the array — nothing', [null, null, null], [$key('Zz photos', 'hazel'), $key('Zz Ärger', 'disk1'), $key('Zz Ärger', 'array')]);
    @mkdir("$tmp/mnt/hazel/Zz Ärger");
    same('restore odd share: its folder made — nothing blocks any more', null, $key('Zz Ärger', 'hazel'));
    // in a plan
    $w = fillServer("$tmp/w", fn (string $s) => file_put_contents("$s/a", 'a'));
    $c = $w['ctx'];
    $c['cfg']['zzfüll'] = $c['cfg']['zzfill'];
    $p = rsFillRoom(['blockers' => [], 'notes' => []], 'zzfüll', ['need' => 1, 'measuring' => false], $c);
    same('restore odd share: said in the preview of the whole share', ['restore_share_zfs_name'], array_column($p['blockers'], 'key'));
    ($w['stop'])();
    // F13
    @mkdir("$tmp/cfg", 0755, true);
    $GLOBALS['rs']['shares_cfg'] = "$tmp/cfg";
    file_put_contents("$tmp/cfg/zznew.cfg", "shareUseCache=\"only\"\n");
    file_put_contents("$tmp/cfg/zzgone.cfg", "shareUseCache=\"only\"\n");
    @mkdir("$tmp/mnt/hazel/zznew/x", 0755, true);
    @mkdir("$tmp/mnt/hazel/zzplain", 0755, true);
    $c = ['shares_ini' => ['other' => []], 'old_shares' => null, 'now' => [], 'cfg' => ['zznew' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']]] + $ctx;
    same('restore odd share: just swapped in, Unraid\'s list not renewed yet — there; settings without a folder, or a folder without settings — missing', ['data', 'missing', 'missing'],
        array_map(fn ($n) => rsShareNow($n, $c)['state'], ['zznew', 'zzgone', 'zzplain']));
    $GLOBALS['rs'] = $saved;
}

/** Kopia broken off: the half folder is named and can be put away (F27); the USB disk gone is said (F27, F28) */
function testRestoreHalfKopia(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rshalf');
    rsPrivateDir("$tmp/data");
    @mkdir("$tmp/restore", 0755, true);
    @mkdir("$tmp/uuid", 0755, true);
    $GLOBALS['rs'] = array_merge($GLOBALS['rs'] ?? [], ['data' => "$tmp/data", 'job_file' => "$tmp/job.json", 'docker' => "$tmp/docker", 'target_ctx' => ['uuid_dir' => "$tmp/uuid"], 'targets_file' => "$tmp/targets.ini"]);
    $id = '20261222-213300-ef01';
    $host = "$tmp/restore/zzdocs-20261222-213300";
    // the stand-in writes half of it, then fails — or ends well
    $docker = fn (int $exit) => file_put_contents("$tmp/docker", "#!/bin/bash\nmkdir -p " . escapeshellarg($host) . "\necho half > " . escapeshellarg("$host/a") . "\nexit $exit\n") && chmod("$tmp/docker", 0755);
    $run = function () use ($id, $host): array {
        rsPrivateDir(rsDir($id));
        $j = rsJournalNew($id, ['kind' => 'kopia', 'what' => 'zzdocs', 'target' => ['source' => 'zzdocs', 'snapshot' => str_repeat('ab', 8)], 'method' => null, 'sizes' => null, 'downtime' => null, 'stops' => [], 'after' => [],
            'steps' => [['do' => 'kopia', 'container' => 'zz-kopia', 'uid' => 0, 'snapshot' => str_repeat('ab', 8), 'dest' => '/restore/x', 'host' => $host, 'source' => '/s/zzdocs']]]);
        $j['steps'][0]['state'] = 'running';
        $res = rsStep($j, 0);                         // as the job does: the step's own notes first, then its result
        $j['steps'][0] = array_merge($j['steps'][0], $res);
        $j['result'] = $j['steps'][0]['state'] === 'failed' ? 'failed' : 'ok';
        rsJournalWrite($j);
        return $j;
    };
    try {
        $docker(1);
        $row = rsJournalRow($run());
        same('restore half kopia: broken off — the half folder is named, «Remove the unfinished copy…» offered', ['failed', [$host], true], [$row['result'], $row['unfinished'], $row['can_putback']]);
        same('restore half kopia: … that only puts it away', [['unfinished', $host]], array_map(fn ($u) => [$u['do'], $u['path']], rsUndoSteps((array) rsJournal($id))));
        exec('rm -rf ' . escapeshellarg($host));
        $docker(0);
        $row = rsJournalRow($run());
        same('restore half kopia: a whole one — nothing unfinished, nothing to put back', ['ok', [], false], [$row['result'], $row['unfinished'], $row['can_putback']]);
        // refused before anything was made: nothing to take away (the code review, 10)
        exec('rm -rf ' . escapeshellarg($host));
        @mkdir("$tmp/there", 0755, true);
        $j = rsJournalNew($id, ['kind' => 'kopia', 'what' => 'zzdocs', 'target' => [], 'method' => null, 'sizes' => null, 'downtime' => null, 'stops' => [], 'after' => [],
            'steps' => [['do' => 'kopia', 'container' => 'zz-kopia', 'uid' => 0, 'snapshot' => str_repeat('ab', 8), 'dest' => '/restore/x', 'host' => $host, 'make' => "$tmp/there"]]]);
        same('restore half kopia: a folder that couldn\'t be made — no «unfinished copy» in the entry', ['mkdir_failed', false], [rsStep($j, 0)['note'] ?? null, isset($j['steps'][0]['unfinished'])]);
        // the disk it read from
        file_put_contents("$tmp/targets.ini", "[target \"0a1b2c3d\"]\nname = Blue disk\nkind = usb\nmode = kopia\nfs_uuid = 1234-ABCD\n");
        $s = ['do' => 'copy', 'target' => '0a1b2c3d', 'target_name' => 'Blue disk'];
        $gone = rstGoneNote($s);
        touch("$tmp/uuid/1234-ABCD");
        same('restore half kopia: the USB disk unplugged — said by name; there — not said; no disk in it — nothing', [['note' => 'target_gone', 'params' => ['name' => 'Blue disk']], null, null],
            [$gone, rstGoneNote($s), rstGoneNote(['do' => 'copy'])]);
    } finally {
        $GLOBALS['rs'] = $saved;
    }
}

// ===================================================================== what the restore tester found (2.0.1, 23 December)

/**
 * A whole share from a local state in which a folder that is a dataset of its own here is only its empty place (11): it isn't ticked,
 * said why, the rest can start, and nothing waits for a size nobody measures.
 */
function testRestoreGapShareLive(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsgonesharelive');
    $ctx = goneServer($tmp);
    $owner = ['kind' => 'share', 'name' => 'zzdom', 'id' => 'zzdom', 'vm_state' => null];
    foreach (['app', 'full'] as $d) {
        @mkdir("$tmp/mnt/hazel/zzdom/$d", 0755, true);
        file_put_contents("$tmp/mnt/hazel/zzdom/$d/live.txt", 'live');
    }
    $ctx['zfs']["$tmp/mnt/hazel/zzdom/app"] = 'hazel/zzdom/app';
    $GLOBALS['rs']['inherited'] = fn (string $ds): bool => true;
    $plan = function (?array $items = null) use ($ctx, $owner): array {
        $c = $ctx;
        return rsPlanFilesFor('/mnt/user/zzdom', 'run:20261202-1100', 'swap', false, $owner, '20261204-100000', $c, $items);
    };
    $note = fn (array $l, string $k): ?string => array_column($l, 'params', 'key')[$k]['names'] ?? null;
    $p = $plan();
    $e = array_column($p['options']['entries'], null, 'name');
    same('restore gap share live: a dataset here, only its empty place in the state — listed, not ticked, nothing blocks, the rest comes back',
        [['full', 'plain'], [], true, ['aside', 'copy']],
        [array_values(array_diff($p['target']['items'], ['vmone'])), array_column($p['blockers'], 'key'), $e['app']['none'] ?? null, array_values(array_unique(array_intersect(['aside', 'copy'], array_column($p['steps'], 'do'))))]);
    same('restore gap share live: … said with the reason, before and in the result', [true, true],
        [in_array('app', explode(', ', (string) $note($p['notes'], 'note.files_ds_gaps')), true), in_array('app', explode(', ', (string) $note($p['after'], 'note.files_ds_gaps')), true)]);
    same('restore gap share live: … nothing of it is touched or measured', [[], []], [preg_grep('#/app(\.|$)#', array_column($p['aside'], 'from')), preg_grep('#/app$#', $p['sizes']['paths'])]);
    same('restore gap share live: … ticked for another state, it stays out here', [['full'], []], [$plan(['app', 'full'])['target']['items'], array_column($plan(['app', 'full'])['blockers'], 'key')]);
    same('restore gap share live: … only that one ticked: nothing is chosen, said so', ['restore_nothing_chosen'], array_column($plan(['app'])['blockers'], 'key'));
    $GLOBALS['rs'] = $saved;
}

/** No size is waited for that nobody measures (11): one that can't be read leaves the queue, and a new agent forgets the old one's */
function testRestoreSizesWait(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rssizes');
    $GLOBALS['rs']['sizes_file'] = "$tmp/sizes.json";
    $on = fn (): array => array_intersect_key(readJson("$tmp/sizes.json") ?? [], ['queue' => 1, 'running' => 1]);
    file_put_contents("$tmp/sizes.json", json_encode(['sizes' => ['/x' => ['bytes' => 1, 'apparent' => 1, 'at' => 1]], 'queue' => ['/a'], 'running' => ['/b']]));
    $GLOBALS['rs']['du'] = ['queue' => [], 'running' => []];
    rsDuTick();
    same('restore sizes wait: what an agent before this one was measuring is waited for no longer, what it measured stays', [['queue' => [], 'running' => []], ['/x']], [$on(), array_keys(rsSizes())]);
    // a snapshot that is gone: not measured, and out of the queue
    rsDuQueue("$tmp/mnt/hazel/zz/.zfs/snapshot/gone/x");
    $GLOBALS['rs']['mounts_file'] = "$tmp/none";
    $GLOBALS['rs']['snapread_mnt'] = "$tmp/mnt";
    $before = $on();
    rsDuTick();
    for ($i = 0; $i < 100 && $GLOBALS['rs']['du']['running']; $i++) {
        usleep(50000);
        rsDuTick();
    }
    same('restore sizes wait: one that can\'t be measured doesn\'t stay in the queue', [1, ['queue' => [], 'running' => []], null],
        [count($before['queue']), $on(), rsSizes()["$tmp/mnt/hazel/zz/.zfs/snapshot/gone/x"]['bytes'] ?? null]);
    $GLOBALS['rs'] = $saved;
}

/** Gone here, and a partner keeps a newer state than the ones offered (4) - by its last answer, nobody asked */
function testRestoreNewerAtPartner(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsnewer');
    $ctx = goneServer($tmp);
    $at = fn (string $run): int => (int) strtotime(substr($run, 0, 8) . ' ' . substr($run, 9, 2) . ':' . substr($run, 11, 2));
    $snap = fn (string $run): array => ['name' => "uso-backup-$run", 'creation' => $at($run) + 5, 'referenced' => 1];
    $partner = fn (string $unit, string ...$runs): array => [['id' => 'aabbccdd', 'name' => 'OldNAS', 'units' => [['unit' => $unit, 'snaps' => array_map($snap, $runs)]]]];
    $plan = function (string $path, array $partners, string $kind = 'app', array $more = []) use ($ctx): array {
        $c = $more + ['partners' => $partners] + $ctx;
        return rsPlanFilesFor($path, '', '', false, ['kind' => $kind, 'name' => 'zz', 'id' => 'zz', 'vm_state' => null], '20261204-100000', $c);
    };
    $newer = fn (array $p): ?array => isset($p['newer_at']) ? [$p['newer_at']['snap'], $p['newer_at']['here'], $p['newer_at']['sure']] : null;
    $full = '/mnt/user/zzdom/full';
    same('restore newer: the app is gone, its own unit at the partner is newer than the newest offered — said, with both times', ['uso-backup-20261203-1100', $at('20261202-1100'), true],
        $newer($plan($full, $partner('app:zz', '20261203-1100', '20261202-1100'))));
    same('restore newer: … the share around it — said as that', ['uso-backup-20261203-1100', $at('20261202-1100'), false], $newer($plan($full, $partner('share:zzdom', '20261203-1100'))));
    same('restore newer: the same run there, an older one, another app\'s — nothing', [null, null, null],
        [$newer($plan($full, $partner('app:zz', '20261202-1100'))), $newer($plan($full, $partner('app:zz', '20261201-1100'))), $newer($plan($full, $partner('app:other', '20261203-1100')))]);
    same('restore newer: a VM by its own unit; the whole share by its own', [true, true],
        [$newer($plan($full, $partner('vm:zz', '20261203-1100'), 'vm'))[2] ?? null, $newer($plan('/mnt/user/zzdom', $partner('share:zzdom', '20261203-1100'), 'share'))[2] ?? null]);
    // no state is offered here (only its empty place): the partner's own unit is the way; a share's copy of such a run is as empty
    same('restore newer: none offered here — the partner\'s is named all the same', ['uso-backup-20261202-1100', null, true], $newer($plan('/mnt/user/zzdom/app', $partner('app:zz', '20261202-1100'))));
    same('restore newer: … never the share\'s copy of a run whose snapshot here holds only its empty place', null, $newer($plan('/mnt/user/zzdom/app', $partner('share:zzdom', '20261202-1100'))));
    // a share that was empty at that run is empty in the partner's copy of it too: nothing newer to fetch; one of a later run may hold something
    $c = ['partners' => $partner('share:zzempty', '20261202-1100'), 'zfs' => ["$tmp/mnt/hazel/zzempty" => 'hazel/zzempty'], 'snaps' => ['hazel/zzempty' => $ctx['snaps']['hazel/zzdom']],
        'shares_ini' => ['zzempty' => ['exclusive' => 'yes']], 'cfg' => ['zzempty' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']]] + $ctx;
    foreach (['20261201-1100', '20261202-1100'] as $run) {
        @mkdir("$tmp/mnt/hazel/zzempty/.zfs/snapshot/uso-backup-$run", 0755, true);
    }
    symlink("$tmp/mnt/hazel/zzempty", "$tmp/mnt/user/zzempty");
    $empty = function (array $partners) use ($c): array { $c = ['partners' => $partners] + $c; return rsPlanFilesFor('/mnt/user/zzempty', '', '', false, ['kind' => 'share', 'name' => 'zzempty', 'id' => 'zzempty', 'vm_state' => null], '20261204-100000', $c); };
    same('restore newer: a share that was empty at that very run — nothing to fetch; a later run\'s — named', [null, 'uso-backup-20261203-1100'],
        [$newer($empty($partner('share:zzempty', '20261202-1100'))), $newer($empty($partner('share:zzempty', '20261203-1100')))[0] ?? null]);
    $n = array_column($plan('/mnt/user/zzdom/app', [])['notes'], 'params', 'key')['note.files_gap_snaps'] ?? [];
    same('restore newer: the states that aren\'t offered — how many, and from when the newest is', [2, $at('20261202-1100')], [$n['n'] ?? null, $n['when'] ?? null]);
    @mkdir("$tmp/place/server/shares", 0755, true);
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\nold/zzdom/full 1G 96K /mnt/old/zzdom/full\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261203-1100']));
    same('restore newer: … nor when the last run\'s list says it was a dataset of its own', null, $newer($plan($full, $partner('share:zzdom', '20261203-1100'))));
    // still here: nothing is said
    @mkdir("$tmp/mnt/hazel/zzdom/full", 0755, true);
    file_put_contents("$tmp/mnt/hazel/zzdom/full/a.txt", 'a');
    same('restore newer: what is still here — nothing', null, $newer($plan($full, $partner('app:zz', '20261203-1100'))));
    $GLOBALS['rs'] = $saved;
}

/** A share's top folder back from a partner's copy (5): its set-gid bit passes the group on to what is new in it - kept; set-uid never */
function testRestoreShareRootGid(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('rsrootgid');
    @mkdir("$tmp/restored/p1", 0755, true);
    @mkdir("$tmp/zzgid", 0777, true);
    $GLOBALS['rs']['restored_root'] = "$tmp/restored";
    chmod("$tmp/zzgid", 0777);
    $then = function (int $mode, array $more = []) use ($tmp): ?string {
        chmod("$tmp/restored/p1", $mode);
        clearstatcache();
        $plan = ['notes' => []];
        $r = rsShareRoot($plan, $more + ['id' => 'partner:x:share:zzgid', 'kopia' => true, 'partner' => 'OldNAS', 'holds' => ['kopia'], 'parts' => ['kopia' => ['path' => "$tmp/restored/p1"]]], "$tmp/zzgid");
        return $r === null ? null : decoct($r[0]);
    };
    same('restore share root gid: a partner\'s copy — 2770 stays 2770, a set-uid bit is taken off, the sticky bit stays', ['2770', '2770', '1770'], [$then(02770), $then(06770), $then(01770)]);
    rsFillRoot("$tmp/zzgid", [02770, 99, 100]);
    clearstatcache();
    same('restore share root gid: … and set like that', '2770', decoct(fileperms("$tmp/zzgid") & 07777));
    $GLOBALS['rs'] = $saved;
}

/**
 * A ticket whose door lets this server in no more (15): over - no unit of it offered, no chip, a pull refused, the living pairing named.
 * A partner that merely doesn't answer stays as it was. And what a copy doesn't have, said before it is fetched (6).
 */
function testRestoreTicketEnded(): void
{
    if (posix_geteuid() !== 0) {
        check('restore ticket ended: root only — not run here', true);
        return;
    }
    $tmp = hardeningTmp('rsticket');
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [$A, $B, $id] = restorePartnerTestPair($tmp);
    $as = fn (string $code) => partnerTestAs($A, $A['pre'] . $code);
    $as('rspLookJob([]); return true;');
    $held = fn (string $of): string => "$A[data]/partner/$of/held.json";
    $ok = json_decode((string) file_get_contents($held($id)), true);
    $t = 'b1b2c3d4';
    $pair = json_decode((string) file_get_contents("$A[data]/partner/pairs.json"), true)['pairs'][0];
    partnerWritePrivate("$A[data]/partner/ticket-pairs.json", ['v' => 1, 'pairs' => [['id' => $t, 'kind' => 'ticket', 'name' => $pair['name'], 'of' => 'GoneBox', 'address' => $pair['address'], 'port' => $pair['port'],
        'host_keys' => $pair['host_keys'], 'my_key' => $pair['my_key'], 'units' => ['place', 'share:appdata'], 'expires' => time() + 86400, 'paired' => time() - 86400, 'last_heard' => null]]]);
    $look = function (array $over) use ($as, $held, $t, $ok): array {
        @mkdir(dirname($held($t)), 0700, true);
        partnerWritePrivate($held($t), $over + $ok);
        return array_values(array_filter($as('return rspState();'), fn ($p) => $p['id'] === $t))[0] ?? [];
    };
    $units = fn (array $p): array => array_column($p['units'] ?? [], 'unit');
    $chips = fn (): array => array_column($as('return rspChips(rspState(), ["appdata"]);'), 'id');
    $pull = fn (): array => array_column($as('return rsPlan(["kind" => "partner", "pair" => "' . $t . '", "unit" => "share:appdata", "snap" => "uso-backup-20261007-0200", "pool" => "tank"]);')['blockers'] ?? [], 'key');
    $p = $look([]);
    same('restore ticket ended: a ticket that answers — as before', [false, true, 2], [isset($p['ended']), in_array('share:appdata', $units($p), true), count($chips())]);
    $p = $look(['reachable' => false, 'why' => 'unreachable']);
    same('restore ticket ended: … that merely doesn\'t answer — as before', [false, true, 2, false], [isset($p['ended']), in_array('share:appdata', $units($p), true), count($chips()), in_array('restore_ticket_ended', $pull(), true)]);
    foreach (['denied', 'no_ticket'] as $why) {
        $p = $look(['reachable' => false, 'why' => $why]);
        same("restore ticket ended: its door lets this server in no more ($why) — over: nothing of it offered, a pull refused, the living pairing named", [true, [], $id, [$id], ['restore_ticket_ended']],
            [$p['ended'] ?? null, $units($p), $p['living'] ?? null, $chips(), $pull()]);
    }
    $p = $look(['reachable' => false, 'why' => 'denied', 'looked' => null, 'units' => []]);
    same('restore ticket ended: a door that never let it in — not «ended», nothing of it is known', false, isset($p['ended']));
    partnerWritePrivate($held($id), ['reachable' => false, 'why' => 'no_pair'] + $ok);
    $p = $look(['reachable' => false, 'why' => 'denied']);
    same('restore ticket ended: … no living pairing to point to when that one is over too', [true, true, null], [$p['ended'] ?? null, array_key_exists('living', $p), $p['living'] ?? null]);
    partnerWritePrivate($held($id), $ok);

    // 8: after a look the rows say the state their dialog fetches
    $rows = $as('return rspChipsAnew(["partners" => rspState(), "apps" => [["name" => "zz", "folders" => [["path" => "/mnt/user/appdata/zz"]], "shares" => [], "at_partner" => [["newest" => 1]]]],'
        . ' "vms" => [["name" => "Debian_VM", "folders" => [], "at_partner" => []]], "shares_back" => [["name" => "appdata", "at_partner" => []]]]);');
    $new = $ok['units']['share:appdata'][1]['creation'] ?? -1;
    same('restore partner rows: after each look an app\'s, a VM\'s and a share\'s row name the newest state there', [$new, 'vm:Debian_VM', $new],
        [$rows['apps'][0]['at_partner'][0]['newest'] ?? null, $rows['vms'][0]['at_partner'][0]['unit'] ?? null, $rows['shares_back'][0]['at_partner'][0]['newest'] ?? null]);

    // 6: what the copy doesn't have, by the last run's list
    $place = "$tmp/place/server";
    @mkdir("$place/shares", 0755, true);
    file_put_contents("$place/zfs-list.txt", "NAME USED REFER MOUNTPOINT\ntank/appdata 1G 1G /mnt/tank/appdata\ntank/appdata/immich 1G 1G /mnt/tank/appdata/immich\ntank/appdata/immich/pg 1G 1G /mnt/tank/appdata/immich/pg\ntank/media/x 1G 1G /mnt/tank/media/x\n");
    $said = function (string $run, string $unit = 'share:appdata') use ($as, $place, $id, $tmp): array {
        file_put_contents("$place/run.json", json_encode(['run' => $run]));
        $p = $as('$GLOBALS["rs"]["state"] = ["server" => ["shares" => ' . var_export("$place/shares", true) . '], "apps" => [], "vms" => []];'
            . ' return rsPlan(["kind" => "partner", "pair" => "' . $id . '", "unit" => "' . $unit . '", "snap" => "uso-backup-20261007-0200"]);');
        $of = fn (string $l): array => array_values(array_map(fn ($n) => [$n['key'], $n['params']['names']], array_filter($p[$l] ?? [], fn ($n) => str_starts_with($n['key'], 'note.partner_gaps'))));
        return [$of('notes'), $of('after')];
    };
    same('restore partner gaps: the copy of that very run — what it doesn\'t have is named before it is fetched and in the result, the topmost of each',
        [[['note.partner_gaps', 'immich']], [['note.partner_gaps', 'immich']]], $said('20261007-0200'));
    same('restore partner gaps: … another run\'s list — perhaps', [[['note.partner_gaps_maybe', 'immich']], [['note.partner_gaps_maybe', 'immich']]], $said('20261008-0200'));
    same('restore partner gaps: … a VM without such a dataset — nothing', [[], []], $said('20261007-0200', 'vm:Debian_VM'));
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
}
