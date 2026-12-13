<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini's «Am I covered?» (agent/desks/snapshot-cover.php, round 1 of her page's concept, 2026-12-13): where
 * the shares' folders lie (awake places only), which of her plans take them, the plain folders, the Team Lead's hint
 * and the Dashboard's line.
 */

// every other test's scans: no shares to look for, nothing of the server asked (her own tests set their stand-ins)
$GLOBALS['snapshotCoverHost'] ??= ['shares_ini' => '/nonexistent/shares.ini', 'skip' => []];

/** A state as her scan hands it to the rules: pool tank, the ZFS array disk disk2, the btrfs disk disk1 */
function snapCoverState(array $plans, array $snaps = [], array $moreVols = []): array
{
    $vol = fn (string $name, array $x = []): array => $x + ['id' => "zfs:$name", 'fs' => 'zfs', 'pool' => explode('/', $name)[0], 'name' => $name, 'type' => 'filesystem', 'mount' => "/mnt/$name"];
    return [
        'zfs' => ['volumes' => array_merge([$vol('tank'), $vol('tank/photos'), $vol('tank/films'), $vol('tank/appdata'), $vol('tank/appdata/db'), $vol('tank/appdata/web'),
            $vol('disk2'), $vol('disk2/films')], array_map($vol, $moreVols)), 'snapshots' => $snaps],
        'btrfs' => ['devices' => [['name' => 'disk1', 'mount' => '/mnt/disk1', 'asleep' => false]], 'snapshots' => []],
        'plans' => ['plans' => $plans],
    ];
}

function testSnapshotCover(): void
{
    $plan = fn (string $id, array $targets, bool $recursive = false, bool $enabled = true): array
        => ['id' => $id, 'label' => ucfirst($id), 'targets' => $targets, 'recursive' => $recursive, 'enabled' => $enabled];
    $place = fn (string $fs, array $shares, bool $array = false, array $x = []): array => $x + ['fs' => $fs, 'array' => $array, 'asleep' => false, 'looked' => 1700000000, 'shares' => $shares];
    $look = [
        'tank'  => $place('zfs', ['photos', 'films', 'appdata', 'notes']),          // notes: a folder, no dataset
        'disk1' => $place('btrfs', ['films'], true),
        'disk2' => $place('zfs', ['films', 'scans'], true),                          // scans: a plain folder on a ZFS array disk
        'disk3' => $place('xfs', ['music'], true),
    ];
    $ini = ['use' => 'no', 'pool' => '', 'pool2' => ''];
    $shares = ['appdata' => $ini, 'films' => ['use' => 'yes', 'pool' => 'tank', 'pool2' => ''], 'music' => $ini, 'notes' => $ini, 'photos' => $ini, 'scans' => $ini,
        'UnraidSecretaryOffice' => $ini];
    // $snaps null: every plan has made a snapshot of everything there is (what it doesn't take is never asked for)
    $made = function (array $plans): array {
        $out = [];
        foreach ($plans as $p) {
            foreach (['tank', 'tank/photos', 'tank/films', 'tank/appdata', 'tank/appdata/db', 'tank/appdata/web', 'disk2', 'disk2/films', '/mnt/disk1'] as $ds) {
                $out[] = ['id' => "x:$ds@{$p['id']}", 'fs' => $ds[0] === '/' ? 'btrfs' : 'zfs', 'ds' => $ds, 'name' => 'x', 't' => 1700000000, 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => $p['id']]];
            }
        }
        return $out;
    };
    $cover = fn (array $plans, ?array $snaps = null, ?array $l = null) => snapshotCover(snapCoverState($plans, $snaps ?? $made($plans)), $l ?? $look, $shares, ['UnraidSecretaryOffice'], 1700000100);
    $row = function (array $c, string $name): array {
        foreach ($c['shares'] as $s) {
            if ($s['name'] === $name) {
                return $s;
            }
        }
        return [];
    };
    $at = function (array $share, string $place): array {
        foreach ($share['places'] as $e) {
            if ($e['place'] === $place) {
                return $e;
            }
        }
        return [];
    };

    // ---- no plan at all
    $c = $cover([]);
    same('cover: the office\'s own share is not listed', false, in_array('UnraidSecretaryOffice', array_column($c['shares'], 'name'), true));
    same('cover: no plan — nothing of 6 is taken', [0, 6], [$c['n'], $c['of']]);
    same('cover: plain vs dataset — a share with a dataset is «no», a folder without one «plain»',
        ['dataset', 'no', 'folder', 'plain'], [$at($row($c, 'photos'), 'tank')['kind'], $row($c, 'photos')['state'], $at($row($c, 'notes'), 'tank')['kind'], $at($row($c, 'notes'), 'tank')['state']]);
    same('cover: a share nothing of hers holds — its one place a plain folder nobody holds — is «no», not «part»; the place still says «plain»',
        ['no', 'plain', 'no', 'plain'], [$row($c, 'notes')['state'], $at($row($c, 'notes'), 'tank')['state'], $row($c, 'scans')['state'], $at($row($c, 'scans'), 'disk2')['state']]);
    same('cover: the plain folders per place — the pool\'s and the ZFS array disk\'s', ['tank' => ['notes'], 'disk2' => ['scans']], $c['plain']);
    same('cover: a share only on a disk without snapshots (xfs): «nofs»', ['nofs', 'nofs'], [$row($c, 'music')['state'], $at($row($c, 'music'), 'disk3')['state']]);
    same('cover: a share keeps what the mover does with it (for the dialog\'s note)', ['yes', 'tank'], [$row($c, 'films')['use'], $row($c, 'films')['pool']]);

    // ---- the share's own dataset in a plan
    $c = $cover([$plan('p', ['zfs:tank/photos'])]);
    same('cover: a plan takes the share\'s dataset — yes, the plan named', ['yes', 'yes', ['p'], 1], [$row($c, 'photos')['state'], $at($row($c, 'photos'), 'tank')['state'], $at($row($c, 'photos'), 'tank')['plans'], $c['n']]);
    same('cover: … the plain folder beside it stays plain', ['notes'], $c['plain']['tank'] ?? null);
    same('cover: a paused plan takes nothing', 'no', $row($cover([$plan('p', ['zfs:tank/photos'], false, false)]), 'photos')['state']);

    // ---- a plan on the root silences the ⚠
    $c = $cover([$plan('root', ['zfs:tank'])]);
    same('cover: a plan on the pool\'s root — its plain folder is held, no ⚠ for that pool', [['disk2' => ['scans']], 'yes', ['root']],
        [$c['plain'], $at($row($c, 'notes'), 'tank')['state'], $at($row($c, 'notes'), 'tank')['plans']]);
    same('cover: … not recursive: a share with its own dataset is NOT in it', 'no', $row($c, 'photos')['state']);
    $c = $cover([$plan('root', ['zfs:tank'], true)]);
    same('cover: … recursive: the datasets below are, and the plain folder too', ['yes', 'yes', []],
        [$row($c, 'photos')['state'], $row($c, 'notes')['state'], $c['plain']['tank'] ?? []]);

    // ---- recursive vs not, the datasets inside
    $e = $at($row($cover([$plan('a', ['zfs:tank/appdata'])]), 'appdata'), 'tank');
    same('cover: not recursive — «part», without the 2 datasets inside, named', ['part', 2, ['db', 'web'], 2], [$e['state'], $e['inside'], $e['without'] ?? null, $e['without_n'] ?? null]);
    $e = $at($row($cover([$plan('a', ['zfs:tank/appdata'], true)]), 'appdata'), 'tank');
    same('cover: recursive — yes, with the 2 inside', ['yes', 2, false], [$e['state'], $e['inside'], isset($e['without'])]);
    $e = $at($row($cover([$plan('a', ['zfs:tank/appdata']), $plan('b', ['zfs:tank/appdata/db'])]), 'appdata'), 'tank');
    same('cover: one inside taken by another plan — only the other one missing', ['part', ['web']], [$e['state'], $e['without'] ?? null]);
    $e = $at($row($cover([$plan('b', ['zfs:tank/appdata/db'])]), 'appdata'), 'tank');
    same('cover: only a dataset inside taken, not the share itself — «part», said as such', ['part', 1, ['b']], [$e['state'], $e['only'] ?? null, $e['plans']]);
    same('cover: a plan on a sibling with a longer name takes nothing of it', 'no', $row($cover([$plan('x', ['zfs:tank/photos2'], true)]), 'photos')['state']);

    // ---- a share on two places (and three)
    $c = $cover([$plan('f', ['zfs:tank/films'])]);
    same('cover: a share on three places, one taken — «part», each place with its own state',
        ['part', 'yes', 'no', 'no'], [$row($c, 'films')['state'], $at($row($c, 'films'), 'tank')['state'], $at($row($c, 'films'), 'disk1')['state'], $at($row($c, 'films'), 'disk2')['state']]);
    $c = $cover([$plan('f', ['zfs:tank/films', 'zfs:disk2/films']), $plan('d', ['btrfs:/mnt/disk1'])]);
    same('cover: … every place taken (the btrfs disk as a whole) — yes', ['yes', ['d']], [$row($c, 'films')['state'], $at($row($c, 'films'), 'disk1')['plans']]);
    $withXfs = $look;
    $withXfs['disk3']['shares'][] = 'films';
    same('cover: … and a place without snapshots keeps it «part»', 'part', $row($cover([$plan('f', ['zfs:tank/films', 'zfs:disk2/films']), $plan('d', ['btrfs:/mnt/disk1'])], null, $withXfs), 'films')['state']);

    // ---- «part» only when some part is held or planned; «yes» only once a snapshot of her plans is really there
    $c = $cover([$plan('f', ['zfs:tank/films'])]);
    same('cover: one place of three taken, a plain folder nowhere held: the first «part», the second «no»', ['part', 'no'], [$row($c, 'films')['state'], $row($c, 'notes')['state']]);
    $c = $cover([$plan('p', ['zfs:tank/photos']), $plan('d', ['btrfs:/mnt/disk1']), $plan('root', ['zfs:tank'])], []);
    same('cover: in a plan but no snapshot of it yet — the place «wait», the share «part», never «yes» (dataset, btrfs disk, plain folder under a root plan)',
        [['wait', 'part'], 'wait', ['wait', 'part'], 0],
        [[$at($row($c, 'photos'), 'tank')['state'], $row($c, 'photos')['state']], $at($row($c, 'films'), 'disk1')['state'], [$at($row($c, 'notes'), 'tank')['state'], $row($c, 'notes')['state']], $c['n']]);
    same('cover: … the root plan still silences the plain folder\'s ⚠ (it is in a plan)', false, isset($c['plain']['tank']));
    $one = [['id' => 'zfs:tank/photos@a', 'fs' => 'zfs', 'ds' => 'tank/photos', 'name' => 'a', 't' => 1700000001, 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']]];
    $c = $cover([$plan('p', ['zfs:tank/photos', 'zfs:tank/films'])], $one);
    same('cover: … with its first snapshot there the place is «yes»; the plan\'s other dataset still waits', ['yes', 'yes', 'wait', 1],
        [$row($c, 'photos')['state'], $at($row($c, 'photos'), 'tank')['state'], $at($row($c, 'films'), 'tank')['state'], $c['n']]);
    $his = [['id' => 'zfs:tank/photos@b', 'fs' => 'zfs', 'ds' => 'tank/photos', 'name' => 'b', 't' => 1700000001, 'src' => ['lane' => 'backup', 'by' => 'backup']]];
    same('cover: … Mr. Backupsy\'s snapshot there doesn\'t make it hers', 'wait', $at($row($cover([$plan('p', ['zfs:tank/photos'])], $his), 'photos'), 'tank')['state']);

    // ---- only her plans' snapshots count for «newest»
    $snap = fn (string $ds, int $t, array $src): array => ['id' => "zfs:$ds@x$t", 'fs' => 'zfs', 'ds' => $ds, 'name' => "x$t", 't' => $t, 'src' => $src];
    $c = $cover([$plan('p', ['zfs:tank/photos'])], [
        $snap('tank/photos', 1700000010, ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']),
        $snap('tank/photos', 1700000050, ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']),
        $snap('tank/photos', 1700000090, ['lane' => 'backup', 'by' => 'backup']),            // his: not hers to count
        $snap('tank/photos', 1700000095, ['lane' => 'hers', 'by' => 'made']),                 // made by hand: no plan's
        $snap('tank/photos', 1700000099, ['lane' => 'hers', 'by' => 'plan', 'plan' => 'gone']),
    ]);
    same('cover: newest = her plan\'s newest there — never Mr. Backupsy\'s, a hand-made one or another plan\'s', [1700000050, 1700000050],
        [$at($row($c, 'photos'), 'tank')['newest'], $c['newest']]);

    // ---- sleeping places in the rules: the kept answer, marked; never looked at: «unknown», not «none»
    $asleep = $look;
    $asleep['disk3'] = $place('xfs', ['music'], true, ['asleep' => true, 'looked' => 1699990000]);
    $e = $at($row($cover([], null, $asleep), 'music'), 'disk3');
    same('cover: a sleeping place — its kept answer, marked asleep with the time of that look', [true, 1699990000], [$e['asleep'] ?? null, $e['looked'] ?? null]);
    $asleep['disk3'] = $place('xfs', [], true, ['asleep' => true, 'looked' => null]);
    same('cover: a share only on a place never looked at — «unknown»', ['unknown', []], [$row($cover([], null, $asleep), 'music')['state'], $row($cover([], null, $asleep), 'music')['places']]);

    // ---- the Team Lead's hint: from the state alone, only without a root plan
    $f = snapshotCoverFindings(['cover' => $cover([])]);
    same('hint: plain folders without a root plan — one hint per place, a hint, linked to her section',
        [['plain_folder', 'hint', false, 'tank', 'notes', '#/snapshot/covered'], ['plain_folder', 'hint', false, 'disk2', 'scans', '#/snapshot/covered']],
        array_map(fn ($x) => [$x['id'], $x['level'], $x['ok'], $x['params']['pool'], $x['params']['folders'], $x['link']], $f));
    same('hint: a plan holds the root — no hint for that pool', ['disk2'], array_map(fn ($x) => $x['params']['pool'], snapshotCoverFindings(['cover' => $cover([$plan('root', ['zfs:tank'])])])));
    same('hint: both roots held — none', [], snapshotCoverFindings(['cover' => $cover([$plan('root', ['zfs:tank', 'zfs:disk2'])])]));
    same('hint: no state, an older agent\'s state, a broken one — none', [[], [], [], []],
        [snapshotCoverFindings(null), snapshotCoverFindings(['zfs' => []]), snapshotCoverFindings(['cover' => ['plain' => 'x']]), snapshotCoverFindings(['cover' => ['plain' => ['../x' => ['a'], 'tank' => [7, 'a/b', '']]]])]);
    $desk = (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot.php');
    check('hint: her checks read it from her state file', str_contains($desk, "snapshotCoverFindings(readJson(deskFile('snapshot')))"));
    $body = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', substr($src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot-cover.php'), (int) strpos($src, 'function snapshotCoverFindings')));
    check('hint: … and asks nothing (no command, no folder, no disks.ini)', !preg_match('/\b(run|runAll|is_dir|file_exists|scandir|sleepingDisks|readCfg)\s*\(/', $body), $body);
}

/**
 * The look: one is_dir() per share and awake place — a sleeping place is NEVER asked and keeps its last answer; a light
 * scan asks again only when the shares changed or the answer got old.
 */
function testSnapshotCoverLook(): void
{
    $ini = ['parity' => ['name' => 'parity', 'type' => 'Parity'], 'disk1' => ['name' => 'disk1', 'type' => 'Data', 'fsType' => 'xfs', 'fsStatus' => 'Mounted'],
        'disk2' => ['name' => 'disk2', 'type' => 'Data', 'fsType' => 'zfs', 'fsStatus' => 'Mounted'], 'disk3' => ['name' => 'disk3', 'type' => 'Data', 'fsType' => 'luks:btrfs', 'fsStatus' => 'Mounted'],
        'disk4' => ['name' => 'disk4', 'type' => 'Data', 'fsType' => 'xfs', 'fsStatus' => 'Unmountable: wrong or no file system'],
        'cache' => ['name' => 'cache', 'type' => 'Cache', 'fsType' => 'zfs', 'fsStatus' => 'Mounted'], 'cache2' => ['name' => 'cache2', 'type' => 'Cache'],
        'flash' => ['name' => 'flash', 'type' => 'Flash', 'fsType' => 'vfat', 'fsStatus' => 'Mounted']];
    $places = snapshotCoverPlaces($ini);
    same('look: the places — array disks and pools with a mounted file system; no parity, no flash, no second device of a pool, nothing unmountable',
        ['disk1' => ['fs' => 'xfs', 'array' => true], 'disk2' => ['fs' => 'zfs', 'array' => true], 'disk3' => ['fs' => 'btrfs', 'array' => true], 'cache' => ['fs' => 'zfs', 'array' => false]], $places);

    $before = $GLOBALS['snapshotCoverHost'] ?? null;
    $asked = [];
    $there = ['/mnt/cache/photos', '/mnt/cache/notes', '/mnt/disk1/films', '/mnt/disk3/films', '/mnt/disk2/films'];
    $GLOBALS['snapshotCoverHost'] = ['mnt' => '/mnt', 'skip' => [], 'is_dir' => function (string $p) use (&$asked, $there): bool {
        $asked[] = $p;
        return in_array($p, $there, true);
    }];
    try {
        $names = ['films', 'notes', 'photos'];
        $sleeping = ['disk1' => false, 'disk2' => false, 'disk3' => true, 'cache' => false, 'cache2' => false];
        $old = ['names' => $names, 'places' => ['disk3' => ['looked' => 1699000000, 'shares' => ['films', 'old']], 'cache' => ['looked' => 1699999000, 'shares' => ['gone']]]];

        $l = snapshotCoverLook($places, $names, $old, $sleeping, true, false, 1700000000);
        same('look: a sleeping place is never is_dir\'d', [], array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/'))));
        same('look: … every awake place is, once per share', 9, count($asked));
        same('look: … it keeps its last answer and the time of that look, marked asleep', ['asleep' => true, 'looked' => 1699000000, 'shares' => ['films', 'old']],
            array_intersect_key($l['disk3'], ['asleep' => 1, 'looked' => 1, 'shares' => 1]));
        same('look: an awake place — what is there now, looked at now', [['notes', 'photos'], 1700000000, false, ['films']],
            [$l['cache']['shares'], $l['cache']['looked'], $l['cache']['asleep'], $l['disk2']['shares']]);

        // a pool sleeps when one of its disks does (cache2)
        $asked = [];
        $l = snapshotCoverLook($places, $names, $old, ['cache2' => true] + $sleeping, true, false, 1700000000);
        same('look: a pool with one sleeping disk is not asked either', [[], true], [array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/cache/'))), $l['cache']['asleep']]);

        // a sleeping place she never looked at: not known
        $asked = [];
        $l = snapshotCoverLook($places, $names, null, $sleeping, true, false, 1700000000);
        same('look: a sleeping place never looked at — no answer, no time (not known, not «none»)', [true, null, []], [$l['disk3']['asleep'], $l['disk3']['looked'], $l['disk3']['shares']]);
        same('look: … an old answer without its time counts as none', [null, []],
            array_values(array_intersect_key(snapshotCoverLook($places, $names, ['names' => $names, 'places' => ['disk3' => ['shares' => ['films']]]], $sleeping, true, false, 1700000000)['disk3'], ['looked' => 1, 'shares' => 1])));

        // «wake»: only because the user asked
        $asked = [];
        $l = snapshotCoverLook($places, $names, $old, $sleeping, true, true, 1700000000);
        same('look: with «wake» the sleeping place is read too', [['films'], 1700000000, false, 3],
            [$l['disk3']['shares'], $l['disk3']['looked'], $l['disk3']['asleep'], count(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/')))]);

        // a light scan (the page's refresh)
        $fresh = ['names' => $names, 'places' => array_map(fn ($p) => ['looked' => 1700000000, 'shares' => $p['shares']], $l)];
        $asked = [];
        $l2 = snapshotCoverLook($places, $names, $fresh, $sleeping, false, false, 1700000000 + SNAPSHOT_COVER_EVERY - 1);
        same('look: a light scan with a fresh answer asks nothing and keeps it', [[], ['notes', 'photos'], 1700000000], [$asked, $l2['cache']['shares'], $l2['cache']['looked']]);
        snapshotCoverLook($places, $names, $fresh, $sleeping, false, false, 1700000000 + SNAPSHOT_COVER_EVERY);
        same('look: … an old answer is asked again — the awake places only', [9, 0], [count($asked), count(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/')))]);
        $asked = [];
        snapshotCoverLook($places, ['films', 'new', 'notes', 'photos'], $fresh, $sleeping, false, false, 1700000001);
        same('look: … another list of shares too', 12, count($asked));
        $asked = [];
        snapshotCoverLook($places, $names, $fresh, $sleeping, false, false, 1699990000);
        same('look: … and an answer from a later time (the clock set back)', 9, count($asked));

        // the shares as Unraid lists them
        $tmp = hardeningTmp('snap-cover-ini');
        file_put_contents("$tmp/shares.ini", "[\"films\"]\nname=\"films\"\nuseCache=\"yes\"\ncachePool=\"cache\"\ncachePool2=\"\"\n[\"Zeta\"]\nuseCache=\"only\"\ncachePool=\"cache\"\n[\"appdata\"]\nuseCache=\"prefer\"\ncachePool=\"cache\"\ncachePool2=\"slow\"\n");
        same('look: the shares of shares.ini with the mover\'s setting, sorted without regard to case',
            ['appdata' => ['use' => 'prefer', 'pool' => 'cache', 'pool2' => 'slow'], 'films' => ['use' => 'yes', 'pool' => 'cache', 'pool2' => ''], 'Zeta' => ['use' => 'only', 'pool' => 'cache', 'pool2' => '']],
            snapshotCoverShares("$tmp/shares.ini"));
        same('look: no shares.ini (the array stopped) — no shares', [], snapshotCoverShares("$tmp/none.ini"));
        hardeningRm($tmp);
    } finally {
        $GLOBALS['snapshotCoverHost'] = $before;
    }
}

/** Her scan carries `cover`: the sleeping disk of the fixture is not asked, the plain folder is found, the root plan silences it */
function testSnapshotCoverScan(): void
{
    if (testsOffLinux('cover: her scan')) {
        return;
    }
    $fx = snapLanesFixture('cover');
    $before = $GLOBALS['snapshotCoverHost'] ?? null;
    try {
        $tmp = $fx['tmp'];
        foreach (['mnt/tank/photos', 'mnt/tank/notes', 'mnt/disk9/photos'] as $d) {
            mkdir("$tmp/$d", 0755, true);
        }
        file_put_contents("$tmp/disks.ini", "[\"tank\"]\nname=\"tank\"\ntype=\"Cache\"\nfsType=\"zfs\"\nfsStatus=\"Mounted\"\nspundown=\"0\"\n"
            . "[\"disk9\"]\nname=\"disk9\"\ntype=\"Data\"\nfsType=\"xfs\"\nfsStatus=\"Mounted\"\nspundown=\"1\"\nrotational=\"1\"\n");
        file_put_contents("$tmp/shares.ini", "[\"photos\"]\nuseCache=\"no\"\n[\"notes\"]\nuseCache=\"no\"\n[\"UnraidSecretaryOffice\"]\nuseCache=\"no\"\n");
        $asked = [];
        $GLOBALS['snapshotCoverHost'] = ['mnt' => "$tmp/mnt", 'shares_ini' => "$tmp/shares.ini", 'skip' => ['UnraidSecretaryOffice'], 'is_dir' => function (string $p) use (&$asked): bool {
            $asked[] = $p;
            return is_dir($p);
        }];
        $fx['set'](['tank/photos@uso-plan-hourly-20261212-1300' => '11', 'tank@uso-plan-hourly-20261212-1300' => '12']);
        $s = snapshotScan(true);
        $c = $s['cover'] ?? null;
        same('scan: her state carries «cover» — the shares, without the office\'s own', ['notes', 'photos'], array_column($c['shares'] ?? [], 'name'));
        same('scan: the sleeping disk was never is_dir\'d (her full scan)', [], array_values(array_filter($asked, fn ($p) => str_contains($p, '/disk9/'))));
        same('scan: … it is in the state as asleep, not looked at', [true, null], [$c['places']['disk9']['asleep'] ?? null, array_key_exists('looked', $c['places']['disk9'] ?? []) ? $c['places']['disk9']['looked'] : 0]);
        $photos = $c['shares'][1]['places'][0] ?? [];
        same('scan: the share with a dataset in her plan — yes, the plan, its newest snapshot', ['dataset', 'yes', ['hourly'], true],
            [$photos['kind'] ?? null, $photos['state'] ?? null, $photos['plans'] ?? null, ($photos['newest'] ?? 0) > 0]);
        same('scan: the folder without a dataset — plain, the pool\'s ⚠, the share in nothing of hers', [['tank' => ['notes']], 1, 2, 'no'],
            [$c['plain'] ?? null, $c['n'] ?? null, $c['of'] ?? null, $c['shares'][0]['state'] ?? null]);
        same('scan: … and the Team Lead\'s hint from the state file she wrote', ['tank'], array_map(fn ($f) => $f['params']['pool'], snapshotCoverFindings(readJson(deskFile('snapshot')))));

        // a light scan right after: nothing asked again, the answer kept
        $asked = [];
        $s2 = snapshotScan(false);
        same('scan: a light scan right after asks no folder again', [[], $c['plain']], [$asked, $s2['cover']['plain'] ?? null]);

        // the root in a plan: silenced, by the rules alone (no new look needed)
        file_put_contents("$tmp/plans.json", json_encode(['plans' => [['id' => 'hourly', 'label' => 'Hourly', 'enabled' => true, 'cron' => '0 * * * *', 'targets' => ['zfs:tank/photos', 'zfs:tank'], 'keep' => 2]]]));
        $s3 = snapshotScan(false);
        same('scan: a plan takes the pool\'s root — no plain folder left to warn of, no hint, both shares taken', [[], [], 2],
            [$s3['cover']['plain'] ?? null, snapshotCoverFindings(readJson(deskFile('snapshot'))), $s3['cover']['n'] ?? null]);

        // the look fails: the scan stands, her last answer kept
        $GLOBALS['snapshotCoverHost']['is_dir'] = function (string $p): bool {
            throw new RuntimeException('no');
        };
        $s4 = snapshotScan(true);
        same('scan: a look that fails never breaks her scan — the last answer stays', $s3['cover'], $s4['cover'] ?? null);
    } finally {
        $GLOBALS['snapshotCoverHost'] = $before;
        $fx['done']();
    }
}

/** The Dashboard's line: from her state alone */
function testSnapshotCoverDash(): void
{
    require_once OFFICE_DIR . '/src/dashboard.php';
    $sh = fn (string $n, string $st): array => ['name' => $n, 'state' => $st, 'places' => []];
    $state = fn (array $shares, ?int $newest = null, array $plans = [['id' => 'p']]): array => ['plans' => ['plans' => $plans], 'cover' => ['shares' => $shares, 'newest' => $newest]];
    same('dash: everything taken — when the newest snapshot was made, «2 of 2 shares»', [1700000000, ['snapshot.dash_cover', ['have' => 2, 'n' => 2]]],
        officeDashSnapshot($state([$sh('a', 'yes'), $sh('b', 'yes')], 1700000000)));
    same('dash: shares simply in no schedule are never named — only counted', ['snapshot.dash_cover', ['have' => 1, 'n' => 4]],
        officeDashSnapshot($state([$sh('a', 'yes'), $sh('b', 'no'), $sh('d', 'nofs'), $sh('e', 'none')]))[1] ?? null);
    same('dash: the shares only partly in a schedule are named', ['snapshot.dash_part', ['names' => 'c']], officeDashSnapshot($state([$sh('a', 'yes'), $sh('b', 'no'), $sh('c', 'part')]))[1] ?? null);
    $withPlain = $state([$sh('a', 'yes'), $sh('b', 'no'), $sh('c', 'part'), $sh('notes', 'no')]);
    $withPlain['cover']['plain'] = ['tank' => ['notes'], 'disk2' => ['scans', 'notes']];
    same('dash: the plain folders nobody holds come first, each once', ['snapshot.dash_plain', ['names' => 'notes, scans']], officeDashSnapshot($withPlain)[1] ?? null);
    $withPlain['cover']['plain'] = [];
    same('dash: … a plan holds their root (none listed): back to the partly ones', ['snapshot.dash_part', ['names' => 'c']], officeDashSnapshot($withPlain)[1] ?? null);
    same('dash: more than three names — three and «…»', 'a, b, c …', officeDashSnapshot($state([$sh('a', 'part'), $sh('b', 'part'), $sh('c', 'part'), $sh('d', 'part')]))[1][1]['names'] ?? null);
    same('dash: no snapshot of a schedule yet — no time', [null], array_slice(officeDashSnapshot($state([$sh('a', 'yes')])) ?? [0], 0, 1));
    same('dash: no schedule, no state, an older agent\'s state without «cover», no shares — no line', [null, null, null, null],
        [officeDashSnapshot($state([$sh('a', 'no')], null, [])), officeDashSnapshot(null), officeDashSnapshot(['plans' => ['plans' => [['id' => 'p']]]]), officeDashSnapshot($state([]))]);
    $odd = $state([$sh('a', 'yes'), 'x', ['state' => 'part']]);
    $odd['cover']['plain'] = ['tank' => 'x', 'disk2' => [7, '']];
    same('dash: entries not in her shape are left out', ['snapshot.dash_cover', ['have' => 1, 'n' => 1]], officeDashSnapshot($odd)[1] ?? null);
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $t = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/snapshot/lang/$l.json"), true);
        check("dash: its texts in $l", is_string($t['dash_newest'] ?? null) && is_string($t['dash_no_snap'] ?? null) && is_string($t['dash_plain'] ?? null) && is_string($t['dash_part'] ?? null) && is_array($t['dash_cover'] ?? null));
    }
    $src = (string) file_get_contents(OFFICE_DIR . '/src/dashboard.php');
    $from = (int) strpos($src, 'function officeDashSnapshot');
    $body = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', substr($src, $from, (int) strpos($src, "\n}\n", $from) - $from));
    check('dash: the line reads her state only — no command, no file, no folder asked', $from > 0 && !preg_match('/\b(exec|shell_exec|proc_open|popen|is_dir|file_exists|scandir|glob|file_get_contents|fopen|officeReadJson)\s*\(/', $body), $body);
    check('dash: … handed her state file by the tile, only while she is hired and none of her jobs runs',
        str_contains($src, "isset(\$hired['snapshot']) && !isset(\$byDesk['snapshot']) ? officeDashSnapshot(officeReadJson(OFFICE_DATA . '/snapshot.json')) : null"));
}
