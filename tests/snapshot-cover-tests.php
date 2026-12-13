<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini's «Am I covered?» (agent/desks/snapshot-cover.php, round 1 of her page's concept, 2026-12-13): where
 * the shares' folders lie (awake places only), which of her plans take them, the plain folders, the Team Lead's hint
 * and the Dashboard's line.
 */

// every other test's scans: no shares to look for, nothing of the server asked (her own tests set their stand-ins)
$GLOBALS['snapshotCoverHost'] ??= ['shares_ini' => '/nonexistent/shares.ini', 'var_ini' => '/nonexistent/var.ini', 'skip' => [], 'mounts' => [], 'images' => ['system']];

/** A state as her scan hands it to the rules: pool tank, the ZFS array disk disk2, the btrfs disk disk1 */
function snapCoverState(array $plans, array $snaps = [], array $moreVols = []): array
{
    $vol = fn (string $name, array $x = []): array => $x + ['id' => "zfs:$name", 'fs' => 'zfs', 'pool' => explode('/', $name)[0], 'name' => $name, 'type' => 'filesystem', 'mount' => "/mnt/$name"];
    return [
        'zfs' => ['volumes' => array_merge([$vol('tank'), $vol('tank/photos'), $vol('tank/films'), $vol('tank/appdata'), $vol('tank/appdata/db'), $vol('tank/appdata/web'),
            $vol('disk2'), $vol('disk2/films')], array_map($vol, $moreVols)), 'snapshots' => $snaps],
        'btrfs' => ['devices' => [['name' => 'disk1', 'mount' => '/mnt/disk1', 'asleep' => false, 'subs' => []]], 'snapshots' => []],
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
    $has = ['plans' => ['plans' => [['id' => 'p']]]];
    $f = snapshotCoverFindings($has + ['cover' => $cover([])]);
    same('hint: no schedule at all — none (nothing of hers would hold anything)', [[], []], [snapshotCoverFindings(['cover' => $cover([])]), snapshotCoverFindings(['plans' => ['plans' => []], 'cover' => $cover([])])]);
    same('hint: plain folders without a root plan — one hint per place, a hint, linked to her section',
        [['plain_folder', 'hint', false, 'tank', 'notes', '#/snapshot/covered'], ['plain_folder', 'hint', false, 'disk2', 'scans', '#/snapshot/covered']],
        array_map(fn ($x) => [$x['id'], $x['level'], $x['ok'], $x['params']['pool'], $x['params']['folders'], $x['link']], $f));
    same('hint: a plan holds the root — no hint for that pool', ['disk2'], array_map(fn ($x) => $x['params']['pool'], snapshotCoverFindings($has + ['cover' => $cover([$plan('root', ['zfs:tank'])])])));
    same('hint: both roots held — none', [], snapshotCoverFindings($has + ['cover' => $cover([$plan('root', ['zfs:tank', 'zfs:disk2'])])]));
    same('hint: no state, an older agent\'s state, a broken one — none', [[], [], [], []],
        [snapshotCoverFindings(null), snapshotCoverFindings(['zfs' => []]), snapshotCoverFindings($has + ['cover' => ['plain' => 'x']]), snapshotCoverFindings($has + ['cover' => ['plain' => ['../x' => ['a'], 'tank' => [7, 'a/b', '']]]])]);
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
    same('look: the places — array disks and pools with a mounted file system; no parity, no flash, no second device of a pool; a listed one that isn\'t mounted is «away»',
        ['disk1' => ['fs' => 'xfs', 'array' => true], 'disk2' => ['fs' => 'zfs', 'array' => true], 'disk3' => ['fs' => 'btrfs', 'array' => true],
            'disk4' => ['fs' => 'xfs', 'array' => true, 'away' => true], 'cache' => ['fs' => 'zfs', 'array' => false]], $places);

    $before = $GLOBALS['snapshotCoverHost'] ?? null;
    $asked = [];
    $there = ['/mnt/cache/photos', '/mnt/cache/notes', '/mnt/disk1/films', '/mnt/disk3/films', '/mnt/disk2/films'];
    $GLOBALS['snapshotCoverHost'] = ['mnt' => '/mnt', 'var_ini' => '/nonexistent/var.ini', 'skip' => [], 'is_dir' => function (string $p) use (&$asked, $there): bool {
        $asked[] = $p;
        return in_array($p, $there, true);
    }];
    try {
        $names = ['films', 'notes', 'photos'];
        $shares = array_fill_keys($names, ['use' => 'no', 'pool' => '', 'pool2' => '']);
        $sleeping = ['disk1' => false, 'disk2' => false, 'disk3' => true, 'cache' => false, 'cache2' => false];
        $old = ['names' => $names, 'places' => ['disk3' => ['looked' => 1699000000, 'shares' => ['films', 'old']], 'cache' => ['looked' => 1699999000, 'shares' => ['gone']]]];

        $l = snapshotCoverLook($places, $shares, $old, $sleeping, true, false, 1700000000);
        same('look: a sleeping place is never is_dir\'d', [], array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/'))));
        same('look: … every awake place is, once per share', 9, count($asked));
        same('look: … it keeps its last answer and the time of that look, marked asleep', ['asleep' => true, 'looked' => 1699000000, 'shares' => ['films', 'old']],
            array_intersect_key($l['disk3'], ['asleep' => 1, 'looked' => 1, 'shares' => 1]));
        same('look: an awake place — what is there now, looked at now', [['notes', 'photos'], 1700000000, false, ['films']],
            [$l['cache']['shares'], $l['cache']['looked'], $l['cache']['asleep'], $l['disk2']['shares']]);

        // a pool sleeps when one of its disks does (cache2)
        $asked = [];
        $l = snapshotCoverLook($places, $shares, $old, ['cache2' => true] + $sleeping, true, false, 1700000000);
        same('look: a pool with one sleeping disk is not asked either', [[], true], [array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/cache/'))), $l['cache']['asleep']]);

        // a sleeping place she never looked at: not known
        $asked = [];
        $l = snapshotCoverLook($places, $shares, null, $sleeping, true, false, 1700000000);
        same('look: a sleeping place never looked at — no answer, no time (not known, not «none»)', [true, null, []], [$l['disk3']['asleep'], $l['disk3']['looked'], $l['disk3']['shares']]);
        same('look: … an old answer without its time counts as none', [null, []],
            array_values(array_intersect_key(snapshotCoverLook($places, $shares, ['names' => $names, 'places' => ['disk3' => ['shares' => ['films']]]], $sleeping, true, false, 1700000000)['disk3'], ['looked' => 1, 'shares' => 1])));

        // «wake»: only because the user asked
        $asked = [];
        $l = snapshotCoverLook($places, $shares, $old, $sleeping, true, true, 1700000000);
        same('look: with «wake» the sleeping place is read too', [['films'], 1700000000, false, 3],
            [$l['disk3']['shares'], $l['disk3']['looked'], $l['disk3']['asleep'], count(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/')))]);

        // a light scan (the page's refresh)
        $fresh = ['names' => $names, 'places' => array_map(fn ($p) => array_intersect_key(['looked' => 1700000000] + $p, ['looked' => 1, 'shares' => 1, 'sets' => 1]), $l)];
        $asked = [];
        $l2 = snapshotCoverLook($places, $shares, $fresh, $sleeping, false, false, 1700000000 + SNAPSHOT_COVER_EVERY - 1);
        same('look: a light scan with a fresh answer asks nothing and keeps it', [[], ['notes', 'photos'], 1700000000], [$asked, $l2['cache']['shares'], $l2['cache']['looked']]);
        snapshotCoverLook($places, $shares, $fresh, $sleeping, false, false, 1700000000 + SNAPSHOT_COVER_EVERY);
        same('look: … an old answer is asked again — the awake places only', [9, 0], [count($asked), count(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/')))]);
        $asked = [];
        snapshotCoverLook($places, $shares + ['new' => []], $fresh, $sleeping, false, false, 1700000001);
        same('look: … another list of shares too', 12, count($asked));
        $asked = [];
        snapshotCoverLook($places, $shares, $fresh, $sleeping, false, false, 1699990000);
        same('look: … and an answer from a later time (the clock set back)', 9, count($asked));

        // a disk that can't have snapshots is never woken for this, not by the tick either
        $asked = [];
        $xfs = snapshotCoverLook($places, $shares, $old, ['disk1' => true] + $sleeping, true, true, 1700000000);
        same('look 5: «wake» never asks a sleeping xfs disk', [[], true, null], [array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk1/'))), $xfs['disk1']['asleep'], $xfs['disk1']['looked']]);
        // … and only the tour the person ticked wakes the others
        $asked = [];
        snapshotCoverLook($places, $shares, $old, $sleeping, false, true, 1700000000);
        same('look 4: waking without the person\'s full tour (a plan, «wake and hold») asks no sleeping disk', [], array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk3/'))));
        // a place that isn't mounted now: kept as she last saw it, never asked; gone from Unraid's list: gone here
        $asked = [];
        $was = ['names' => $names, 'places' => ['disk4' => ['fs' => 'zfs', 'looked' => 1699000000, 'shares' => ['films']], 'disk7' => ['looked' => 1699000000, 'shares' => ['films']]]];
        $l3 = snapshotCoverLook(['disk4' => ['fs' => '', 'array' => true, 'away' => true]] + $places, $shares, $was, $sleeping, true, true, 1700000000);
        same('look 3: not mounted now — its last answer and file system kept, never asked; one Unraid no longer lists goes', [true, 'zfs', 1699000000, ['films'], [], false],
            [$l3['disk4']['away'] ?? null, $l3['disk4']['fs'], $l3['disk4']['looked'], $l3['disk4']['shares'], array_values(array_filter($asked, fn ($p) => str_starts_with($p, '/mnt/disk4/'))), isset($l3['disk7'])]);
        $asked = [];
        snapshotCoverLook(['cache' => $places['cache']], $shares, ['names' => $names, 'places' => ['cache' => ['away' => true] + $fresh['places']['cache']]], $sleeping, false, false, 1700000001);
        same('look 3: … back again: asked at once, in a light scan too', 3, count($asked));
        same('look 3: an empty slot is no place; a missing or unmountable disk is one, away; a pool\'s further device isn\'t',
            ['disk6' => ['fs' => '', 'array' => true, 'away' => true], 'fast' => ['fs' => 'zfs', 'array' => false, 'away' => true]],
            snapshotCoverPlaces(['disk5' => ['name' => 'disk5', 'type' => 'Data', 'status' => 'DISK_NP', 'fsStatus' => '-'], 'disk6' => ['name' => 'disk6', 'type' => 'Data', 'status' => 'DISK_NP_MISSING', 'fsType' => 'auto', 'fsStatus' => '-'],
                'fast' => ['name' => 'fast', 'type' => 'Cache', 'status' => 'DISK_OK', 'fsType' => 'zfs', 'fsStatus' => 'Unmountable: wrong or no file system'], 'fast2' => ['name' => 'fast2', 'type' => 'Cache', 'status' => 'DISK_OK']]));
        // the mover was there: the datasets of a place changed
        $asked = [];
        $m1 = ['/mnt/cache' => 'cache', '/mnt/cache/photos' => 'cache/photos'];
        $first = snapshotCoverLook($places, $shares, null, $sleeping, true, false, 1700000000, $m1);
        $asked = [];
        $kept = ['names' => $names, 'places' => $first];
        snapshotCoverLook($places, $shares, $kept, $sleeping, false, false, 1700000001, $m1);
        $quiet = count($asked);
        snapshotCoverLook($places, $shares, $kept, $sleeping, false, false, 1700000001, ['/mnt/cache' => 'cache', '/mnt/cache/notes' => 'cache/notes']);
        same('look 12: a light scan looks again where the datasets changed — that place only', [0, 3, 0], [$quiet, count($asked), count(array_filter($asked, fn ($p) => !str_starts_with($p, '/mnt/cache/')))]);

        // the shares as Unraid lists them
        $tmp = hardeningTmp('snap-cover-ini');
        file_put_contents("$tmp/shares.ini", "[\"films\"]\nname=\"films\"\nuseCache=\"yes\"\ncachePool=\"cache\"\ncachePool2=\"\"\n[\"Zeta\"]\nuseCache=\"only\"\ncachePool=\"cache\"\n[\"appdata\"]\nuseCache=\"prefer\"\ncachePool=\"cache\"\ncachePool2=\"slow\"\n");
        same('look: the shares of shares.ini with the mover\'s setting, sorted without regard to case',
            ['appdata' => ['use' => 'prefer', 'pool' => 'cache', 'pool2' => 'slow'], 'films' => ['use' => 'yes', 'pool' => 'cache', 'pool2' => ''], 'Zeta' => ['use' => 'only', 'pool' => 'cache', 'pool2' => '']],
            snapshotCoverShares("$tmp/shares.ini"));
        file_put_contents("$tmp/shares2.ini", "[\"a\"]\nuseCache=\"no\"\ninclude=\"disk1, disk2\"\nexclude=\"disk3\"\n[\"b\"]\nuseCache=\"no\"\ninclude=\"disk9\"\nexclude=\"\"\n[\"c\"]\nuseCache=\"no\"\n");
        file_put_contents("$tmp/var.ini", "shareUserInclude=\"disk1,disk4\"\nshareUserExclude=\"disk5\"\n");
        $GLOBALS['snapshotCoverHost']['var_ini'] = "$tmp/var.ini";
        same('look: the array disks a share may use — its own setting and the one for all shares', [[['disk1'], ['disk3', 'disk5']], [['-'], ['disk5']], [['disk1', 'disk4'], ['disk5']]],
            array_map(fn ($s) => [$s['only'] ?? null, $s['never'] ?? null], array_values(snapshotCoverShares("$tmp/shares2.ini"))));
        same('look: no shares.ini (the array stopped) — no shares', [], snapshotCoverShares("$tmp/none.ini"));
        hardeningRm($tmp);
    } finally {
        $GLOBALS['snapshotCoverHost'] = $before;
    }
}

/**
 * «✓ is a promise» (the review of round 1, 2026-12-13): nothing unknown, unmounted, held only in part or without a snapshot
 * of its own is ever ✓ — and what the owner can change is told apart from what nobody can.
 */
function testSnapshotCoverPromise(): void
{
    $plan = fn (string $id, array $targets, bool $recursive = false): array => ['id' => $id, 'label' => $id, 'targets' => $targets, 'recursive' => $recursive, 'enabled' => true];
    $snap = fn (string $ds, int $t = 1700000000, string $plan = 'p'): array => ['id' => "x:$ds@$t", 'fs' => $ds[0] === '/' ? 'btrfs' : 'zfs', 'ds' => $ds, 'name' => "x$t", 't' => $t, 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => $plan]];
    $place = fn (string $fs, array $shares, array $x = []): array => $x + ['fs' => $fs, 'array' => false, 'asleep' => false, 'looked' => 1700000000, 'shares' => $shares];
    $never = ['asleep' => true, 'looked' => null, 'array' => true];
    $ini = fn (string $use = 'no'): array => ['use' => $use, 'pool' => '', 'pool2' => ''];
    $one = function (array $plans, array $snaps, array $look, string $name = 'photos', ?array $mounts = null, ?callable $state = null, string $use = 'no') use ($ini): array {
        $s = snapCoverState($plans, $snaps);
        $c = snapshotCover($state ? $state($s) : $s, $look, [$name => $ini($use)], [], 1700000100, $mounts);
        return $c['shares'][0] + ['n' => $c['n'], 'far' => $c['far']];
    };
    $brief = fn (array $r): array => [$r['state'], $r['gap'], $r['n']];
    $held = [[$plan('p', ['zfs:tank/photos'])], [$snap('tank/photos')]];
    $tank = ['tank' => $place('zfs', ['photos'])];
    same('promise: everything known and held — ✓', ['yes', null, 1], $brief($one(...$held, look: $tank)));

    // ---- 2: a place never looked at
    $r = $one(...$held, look: $tank + ['disk1' => $place('btrfs', [], $never)]);
    same('promise 2: a sleeping disk she never looked at keeps the share from ✓ — the tour helps', ['part', 'look', 0, ['disk1']], [...$brief($r), $r['unseen'] ?? null]);
    $r = $one(...$held, look: $tank + ['disk3' => $place('xfs', [], $never)]);
    same('promise 2: … one without snapshots too, but the owner can change nothing: no gap', ['part', null, 0, ['disk3'], 1], [...$brief($r), $r['unseen'] ?? null, $r['far']]);
    same('promise 2: … in no schedule at all it stays «no», no gap', ['no', null, 0], $brief($one([], [], $tank + ['disk1' => $place('btrfs', [], $never)])));

    // ---- 3: a place that isn't mounted now
    $r = $one(...$held, look: $tank + ['disk2' => $place('zfs', ['photos'], ['away' => true, 'array' => true])]);
    same('promise 3: the share lies on a disk that isn\'t mounted now — no ✓, the place named', ['part', 'look', 0, 'away'], [...$brief($r), $r['places'][1]['state'] ?? null]);
    $r = $one(...$held, look: $tank + ['disk2' => $place('', [], ['away' => true, 'looked' => null, 'array' => true])]);
    same('promise 3: … a disk away she never looked at', ['part', 'look', 0, ['disk2']], [...$brief($r), $r['unseen'] ?? null]);
    same('promise 3: … away, but looked at and without the share: ✓ stays', ['yes', null, 1], $brief($one(...$held, look: $tank + ['disk2' => $place('zfs', ['films'], ['away' => true])])));
    same('promise 3: the share only on a disk that is away — not known', 'unknown', $one(...$held, look: ['disk2' => $place('zfs', ['photos'], ['away' => true])])['state']);

    // ---- the usual server: a ZFS pool held, the rest on xfs
    $r = $one(...$held, look: $tank + ['disk3' => $place('xfs', ['photos'], ['array' => true])]);
    same('promise: the rest on an xfs disk — ◐, as far as it goes, no gap of the owner\'s', ['part', null, 0, 1], [...$brief($r), $r['far']]);
    $r = $one(...$held, look: $tank + ['disk2' => $place('zfs', ['photos'], ['array' => true]), 'disk3' => $place('xfs', ['photos'], ['array' => true])]);
    same('promise: … with a ZFS disk beside it that no plan takes it is one', ['part', 'part', 0], $brief($r));
    same('promise: a plan that hasn\'t run yet — «wait», not «part»', ['part', 'wait', 0], $brief($one($held[0], [], $tank)));

    // ---- 8: a subvolume inside a btrfs share
    $disk = ['disk1' => $place('btrfs', ['films'], ['array' => true])];
    $subs = fn (mixed $v): callable => function (array $s) use ($v): array {
        $s['btrfs']['devices'][0]['subs'] = $v;
        return $s;
    };
    $b = fn (mixed $v): array => $one([$plan('p', ['btrfs:/mnt/disk1'])], [$snap('/mnt/disk1')], $disk, 'films', null, $subs($v));
    same('promise 8: btrfs without subvolumes inside — ✓', ['yes', null, 1], $brief($b(['other' => ['n' => 1, 'names' => ['x']]])));
    $r = $b(['films' => ['n' => 2, 'names' => ['a', 'b c']]]);
    same('promise 8: subvolumes inside — ◐, named; her plans can\'t take those: as far as it goes, no gap of the owner\'s', ['part', null, 0, ['a', 'b c'], 2, 1],
        [...$brief($r), $r['places'][0]['subs'] ?? null, $r['places'][0]['subs_n'] ?? null, $r['far']]);
    $r = $b(['films' => ['n' => 1, 'names' => ['']]]);
    same('promise 8: the share is a subvolume itself — in none of her snapshots', ['no', true, 0], [$r['state'], $r['places'][0]['whole_sub'] ?? null, $r['n']]);
    $r = $b(null);
    same('promise 8: not known whether there are any (an older state, never read) — no ✓', ['part', 'look', 0, true], [...$brief($r), $r['places'][0]['subs_unread'] ?? null]);
    $all = "ID 256 gen 9 top level 5 path films/a\nID 257 gen 9 top level 256 path films/a/deep\nID 258 gen 9 top level 5 path films/b c\nID 259 gen 9 top level 5 path .btrfs-snap/20261201-0300\n"
        . "ID 260 gen 9 top level 5 path vms/copy\nID 261 gen 9 top level 5 path system/docker/btrfs/subvolumes/" . str_repeat('a', 64) . "\nID 262 gen 9 top level 5 path whole\nID 263 gen 9 top level 262 path whole/in\n"
        . "ID 264 gen 9 top level 5 path appdata/.UnraidSecretaryOffice-trash/20261207-old\nID 265 gen 9 top level 5 path domains/Debian.aside-20261207-120000\nID 266 gen 9 top level 5 path domains/Debian\n";
    same('promise 8: from btrfs\' list — the uppermost per top folder; no snapshots, no Docker layers, nothing the office put away; '
        . "'' = the folder itself", ['domains' => ['n' => 1, 'names' => ['Debian']], 'films' => ['n' => 2, 'names' => ['a', 'b c']], 'whole' => ['n' => 1, 'names' => ['']]],
        snapshotBtrfsSubs($all, "ID 259 gen 9 top level 5 path .btrfs-snap/20261201-0300\nID 260 gen 9 top level 5 path vms/copy\n"));
    same('promise 8: … no subvolume at all: known to have none', [], snapshotBtrfsSubs('', ''));

    // ---- 9, 10: the datasets inside need a snapshot each, and the newest is theirs too
    $app = ['tank' => $place('zfs', ['appdata'])];
    $rec = [$plan('p', ['zfs:tank/appdata'], true)];
    same('promise 9: every dataset inside with its own snapshot — ✓, the newest of them all', ['yes', null, 1, 1700000090],
        [...$brief($r = $one($rec, [$snap('tank/appdata'), $snap('tank/appdata/db', 1700000090), $snap('tank/appdata/web')], $app, 'appdata')), $r['places'][0]['newest']]);
    $r = $one($rec, [$snap('tank/appdata'), $snap('tank/appdata/db')], $app, 'appdata');
    same('promise 9: one inside still without — ◐, named; it only waits for the next run', ['part', 'wait', 0, ['web'], 1], [...$brief($r), $r['places'][0]['waits'] ?? null, $r['places'][0]['waits_n'] ?? null]);
    $r = $one($rec, [$snap('tank/appdata/db', 1700000090), $snap('tank/appdata/web')], $app, 'appdata');
    same('promise 9: … the share\'s own files without — named by the share, the newest still said', ['part', ['appdata'], 1700000090], [$r['state'], $r['places'][0]['waits'] ?? null, $r['places'][0]['newest']]);
    same('promise 9: none at all yet — waits', ['part', 'wait', 0], $brief($one($rec, [], $app, 'appdata')));
    $r = $one([$plan('p', ['zfs:tank/appdata/db'])], [$snap('tank/appdata/db', 1700000090)], $app, 'appdata');
    same('promise 10: only a dataset inside taken — its newest is said', [1, 1700000090], [$r['places'][0]['only'] ?? null, $r['places'][0]['newest']]);

    // ---- 13: where a dataset is mounted, not what it is called
    $else = fn (string $ds, string $at): callable => function (array $s) use ($ds, $at): array {
        $s['zfs']['volumes'][] = ['id' => "zfs:$ds", 'fs' => 'zfs', 'pool' => 'tank', 'name' => $ds, 'type' => 'filesystem', 'mount' => $at];
        return $s;
    };
    $root = ['/mnt/tank' => 'tank'];
    $r = $one([$plan('p', ['zfs:tank/data/pics'])], [$snap('tank/data/pics')], ['tank' => $place('zfs', ['pics'])], 'pics', $root + ['/mnt/tank/pics' => 'tank/data/pics'], $else('tank/data/pics', '/mnt/tank/pics'));
    same('promise 13: a dataset with another name mounted as the share — it is the share\'s', ['yes', 'dataset', 'tank/data/pics'], [$r['state'], $r['places'][0]['kind'], $r['places'][0]['ds'] ?? null]);
    $r = $one(...$held, look: $tank, mounts: $root);
    same('promise 13: the share\'s dataset isn\'t mounted: the folder there is in no snapshot of it — plain, no mover', ['no', 'plain', 'tank/photos', 'unmounted'],
        [$r['state'], $r['places'][0]['state'], $r['places'][0]['unmounted'] ?? null, $r['places'][0]['way'] ?? null]);
    $r = $one([$plan('p', ['zfs:tank'])], [$snap('tank')], $tank, mounts: $root);
    same('promise 13: … nor ✓ while a plan takes the whole pool: what is in the dataset nobody sees', ['part', 0], [$r['state'], $r['n']]);
    $r = $one($rec, [$snap('tank/appdata'), $snap('tank/appdata/db'), $snap('tank/appdata/web')], $app, 'appdata', $root + ['/mnt/tank/appdata' => 'tank/appdata', '/mnt/tank/appdata/x' => 'tank/films']);
    same('promise 13: a dataset from elsewhere mounted inside the share counts as inside', ['part', ['x']], [$r['state'], $r['places'][0]['without'] ?? null]);
    same('promise 13: the mount table — ZFS under /mnt only, the last one on a path, no snapshot\'s automount', ['/mnt/tank' => 'tank', '/mnt/tank/b' => 'tank/b2'],
        snapshotCoverMounts([['mount' => '/', 'fs' => 'zfs', 'source' => 'boot/root'], ['mount' => '/mnt/tank', 'fs' => 'zfs', 'source' => 'tank'], ['mount' => '/mnt/tank/b', 'fs' => 'zfs', 'source' => 'tank/b'],
            ['mount' => '/mnt/tank/b', 'fs' => 'zfs', 'source' => 'tank/b2'], ['mount' => '/mnt/disk1', 'fs' => 'xfs', 'source' => '/dev/md1p1'], ['mount' => '/mnt/tank/over', 'fs' => 'zfs', 'source' => 'tank/over'],
            ['mount' => '/mnt/tank/over', 'fs' => 'tmpfs', 'source' => 'tmpfs'], ['mount' => '/mnt/tank/b/.zfs/snapshot/x', 'fs' => 'zfs', 'source' => 'tank/b@x']]));

    // ---- 6, 7, 14: where the mover helps
    $way = fn (string $share, array $look, string $use = 'no', string $at = 'tank'): string => snapshotCoverWay($share, $at, $look, array_keys(array_filter($look, fn ($p) => in_array($share, $p['shares'], true))), $use, ['system', 'vms']);
    $array = ['disk3' => $place('xfs', [], ['array' => true])];
    $pool = fn (string $n): array => ['tank' => $place('zfs', [$n])];
    same('way: a pool and an array — the mover, there and back', ['mover', 'mover'], [$way('notes', $pool('notes') + $array), $way('My notes_1.0:b', $pool('My notes_1.0:b') + $array)]);
    same('way 6: a name ZFS doesn\'t take — only the whole pool', ['name', 'name', 'name', 'name'], array_map(fn ($n) => $way($n, $pool($n) + $array), ['Fotos Ärger', 'a+b', 'x@y', 'R&D']));
    same('way 14: Docker\'s and libvirt\'s image — only the whole pool', ['system', 'system'], [$way('system', $pool('system') + $array), $way('vms', $pool('vms') + $array)]);
    same('way 14: no array, or it isn\'t mounted — only the whole pool', ['none', 'none'], [$way('notes', $pool('notes')), $way('notes', $pool('notes') + ['disk3' => $place('xfs', [], ['array' => true, 'away' => true])])]);
    $d2 = ['disk2' => $place('zfs', ['notes'], ['array' => true])];
    same('way 14: a ZFS array disk needs a pool', ['mover', 'none'], [$way('notes', $d2 + ['tank' => $place('zfs', [])], 'no', 'disk2'), $way('notes', $d2 + $array, 'no', 'disk2')]);
    $both = $pool('notes') + ['disk3' => $place('xfs', ['notes'], ['array' => true])];
    same('way 7: the share\'s files belong on the array too — away only, else the way back would bring them all to the pool', ['once', 'once', 'mover', 'mover'],
        [$way('notes', $both, 'yes'), $way('notes', $both, 'no'), $way('notes', $both, 'prefer'), $way('notes', $both, 'only')]);
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/snapshot-cover.php');
    check('way: the images\' shares come from docker.cfg and domain.cfg', str_contains($src, "['DOCKER_IMAGE_FILE']") && str_contains($src, "['IMAGE_FILE']"));
    $GLOBALS['testsCoverHost'] = $GLOBALS['snapshotCoverHost'] ?? null;
    $GLOBALS['snapshotCoverHost'] = ['images' => null] + (array) $GLOBALS['testsCoverHost'];
    check('way: … Unraid\'s own «system» always', in_array('system', snapshotCoverImages(), true));
    $GLOBALS['snapshotCoverHost'] = $GLOBALS['testsCoverHost'];
}

/**
 * What a kept answer is worth (the re-check of round 1, 2026-12-13): only the shares she asked for there, only the file
 * system it was given for, and «not there» only while nothing was written since or the share may not write there.
 */
function testSnapshotCoverKept(): void
{
    $ini = fn (string $fs, string $writes = '100', bool $down = false, string $type = 'Data'): array => ['type' => $type, 'fsType' => $fs, 'fsStatus' => 'Mounted', 'spundown' => $down ? '1' : '0', 'numWrites' => $writes];
    same('kept: the write counter per place — a pool\'s devices together; missing or 0 (reset): none', [100, 30, null, null, null],
        array_map(fn ($p) => $p['writes'] ?? null, array_values(snapshotCoverPlaces(['disk1' => $ini('xfs'), 'cache' => $ini('zfs', '10', false, 'Cache'), 'cache2' => ['type' => 'Cache', 'numWrites' => '20'],
            'disk2' => $ini('xfs', '0'), 'disk3' => $ini('xfs', ''), 'fast' => $ini('btrfs', '7', false, 'Cache'), 'fast2' => ['type' => 'Cache']]))));

    $before = $GLOBALS['snapshotCoverHost'] ?? null;
    $there = [];
    $asked = 0;
    $cfg = hardeningTmp('snap-cover-cfg');
    $GLOBALS['snapshotCoverHost'] = ['mnt' => '/mnt', 'shares_cfg' => $cfg, 'skip' => [], 'is_dir' => function (string $p) use (&$there, &$asked): bool {
        $asked++;
        return in_array($p, $there, true);
    }] + (array) $before;
    try {
        $t0 = 1700000000;
        $set = fn (string $n, int $t): bool => touch("$cfg/$n.cfg", $t);            // Unraid saves a share's settings
        foreach (['films', 'old', 'neu'] as $n) {
            $set($n, $t0 - 9000);
        }
        $share = fn (string $use = 'yes', array $x = []): array => $x + ['use' => $use, 'pool' => 'cache', 'pool2' => ''];
        $films = [['id' => 'p', 'label' => 'P', 'targets' => ['zfs:cache/films', 'zfs:cache'], 'recursive' => true, 'enabled' => true]];
        $vol = fn (string $n): array => ['name' => $n, 'mount' => "/mnt/$n"];
        $snap = fn (string $ds, int $t): array => ['ds' => $ds, 't' => $t, 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']];
        $state = ['zfs' => ['volumes' => [$vol('cache'), $vol('cache/films')], 'snapshots' => [$snap('cache/films', $t0 + 9000), $snap('cache', $t0 + 9000)]], 'btrfs' => ['devices' => []], 'plans' => ['plans' => $films]];
        // one scan: the look and the rules, its answer handed to the next one
        $scan = function (array $disks, array $shares, ?array $old, int $t, bool $full = false, bool $wake = false) use (&$state): array {
            $m = [];
            foreach ($state['zfs']['volumes'] as $v) {
                $m[$v['mount']] = $v['name'];
            }
            $down = array_map(fn ($d) => ($d['spundown'] ?? '') === '1', $disks);
            return json_decode((string) json_encode(snapshotCover($state, snapshotCoverLook(snapshotCoverPlaces($disks), $shares, $old, $down, $full, $wake, $t, $m), $shares, [], $t, $m)), true);
        };
        $row = fn (array $c, string $n = 'films'): array => array_values(array_filter($c['shares'], fn ($s) => $s['name'] === $n))[0];
        $brief = fn (array $c, string $n = 'films'): array => [$row($c, $n)['state'], $row($c, $n)['gap'], $row($c, $n)['unseen'] ?? [], $row($c, $n)['since'] ?? []];
        $cache = fn (string $w = '50'): array => ['cache' => $ini('zfs', $w, false, 'Cache')];
        $disks = fn (string $w = '100', bool $down = true, string $fs = 'xfs'): array => $cache() + ['disk1' => $ini($fs, $w, $down)];

        // ---- H1.1: the share came after the look at the sleeping disk
        $first = $scan($disks(down: false), ['old' => $share()], null, $t0, true);
        $there = ['/mnt/cache/films', '/mnt/disk1/films'];             // made, and the mover brought its files to disk1 already
        $c = $scan($disks('130'), ['films' => $share(), 'old' => $share()], $first, $t0 + 600);
        same('kept 1: a share she never asked the sleeping disk for is unseen there — no ✓', ['part', null, ['disk1'], []], $brief($c));
        $c = $scan($disks('130'), ['films' => $share(), 'old' => $share()], $c, $t0 + 1200, true);
        same('kept 1: … in the next scans too, her full one as well (the list of shares is the same by then)', ['part', null, ['disk1'], []], $brief($c));
        $c2 = $scan($disks('130', false), ['films' => $share(), 'old' => $share()], $c, $t0 + 1300);
        same('kept 1: … the disk awake again: a light look inside the half hour asks and finds it', ['part', null, ['cache', 'disk1'], 1],
            [$row($c2)['state'], $row($c2)['gap'], array_column($row($c2)['places'], 'place'), $c2['far']]);
        $there = ['/mnt/cache/films'];
        $c = $scan($disks('130'), ['films' => $share('only'), 'old' => $share()], $first, $t0 + 600);
        same('kept 1: a new share that may not write to the sleeping disk (pool only) has its ✓ at once, and in the next scan', [['yes', null, [], []], ['yes', null, [], []]],
            [$brief($c), $brief($scan($disks('140'), ['films' => $share('only'), 'old' => $share()], $c, $t0 + 1200))]);
        $there = ['/mnt/disk1/neu'];
        same('kept 1: a new share only on the sleeping disk — not known, never «found nowhere»', ['unknown', null, ['disk1'], []], $brief($scan($disks('130'), ['neu' => $share(), 'old' => $share()], $first, $t0 + 600), 'neu'));
        $c = $scan($disks(), ['old' => $share()], $scan($disks(down: false), ['films' => $share(), 'old' => $share()], null, $t0, true), $t0 + 60);
        $there = ['/mnt/cache/films'];
        same('kept 1: a share deleted and made again counts as new', ['disk1'], $row($scan($disks(), ['films' => $share(), 'old' => $share()], $c, $t0 + 120))['unseen'] ?? null);

        // ---- H1.2: the share is older, its files reached the disk after the look
        $look = $scan($disks(down: false), ['films' => $share()], null, $t0, true);
        same('kept 2: looked at, not there, nothing written since — ✓ stays while the disk sleeps', ['yes', null, [], []], $brief($scan($disks(), ['films' => $share()], $look, $t0 + 90000)));
        $c = $scan($disks('108'), ['films' => $share()], $look, $t0 + 90000);
        same('kept 2: written to since: no ✓, no gap of the owner\'s — still counted as held', ['part', null, [], ['disk1'], 1, 0], [...$brief($c), $c['n'], $c['far']]);
        foreach (['99' => 'smaller (reset)', '0' => '0 (reset)', '' => 'missing'] as $w => $what) {
            same("kept 2: a counter that is $what counts as changed", ['disk1'], $row($scan($disks((string) $w), ['films' => $share()], $look, $t0 + 90000))['since'] ?? null);
        }
        $was = $look;
        unset($was['places']['disk1']['writes']);
        same('kept 2: … one that wasn\'t kept with the answer too', ['disk1'], $row($scan($disks(), ['films' => $share()], $was, $t0 + 60))['since'] ?? null);
        $may = fn (array $s): array => $brief($scan($disks('108'), ['films' => $s], $look, $t0 + 90000));
        $yes = ['yes', null, [], []];
        $no = ['part', null, [], ['disk1']];
        same('kept 2: a share that may not write there keeps its ✓ — pool only, pool to pool, disk excluded, not included',
            [$yes, $yes, $yes, $yes, $yes], [$may($share('only')), $may($share('yes', ['pool2' => 'slow'])), $may($share('prefer', ['pool2' => 'slow'])), $may($share('yes', ['never' => ['disk1']])), $may($share('yes', ['only' => ['disk2', 'disk11']]))]);
        same('kept 2: … one that may has none — to the array, from it, array only, the disk included, another excluded, a setting she doesn\'t know',
            [$no, $no, $no, $no, $no, $no], [$may($share('yes')), $may($share('prefer')), $may($share('no')), $may($share('yes', ['only' => ['disk1']])), $may($share('yes', ['never' => ['disk11']])), $may($share('odd'))]);
        $later = $scan($disks('108'), ['films' => $share('only')], $c, $t0 + 90100);
        same('kept 2: … settings changed only afterwards don\'t bring the ✓ back', ['disk1'], $row($later)['since'] ?? null);
        // … and what the settings were in between nobody knows
        $set('films', $t0 + 500);
        same('kept 4: pool only now, saved after the last scan (it was «yes» meanwhile, or there and back): only the counter counts', [$no, $yes], [$may($share('only')), $brief($scan($disks(), ['films' => $share('only')], $look, $t0 + 900))]);
        $c2 = $scan($disks(), ['films' => $share('only')], $look, $t0 + 900);
        same('kept 4: … a scan has seen them so since: they count again', $yes, $brief($scan($disks('108'), ['films' => $share('only')], $c2, $t0 + 1800)));
        unlink("$cfg/films.cfg");
        same('kept 4: … no settings file: only the counter counts', $no, $may($share('only')));
        $set('films', $t0 - 9000);
        same('kept 4: … the last scan\'s time unknown, or later than now (the clock set back): the same', [$no, $no],
            array_map(fn ($t) => $brief($scan($disks('108'), ['films' => $share('only')], ['time' => $t] + $look, $t0 + 900)), [null, $t0 + 5000]));
        $there = ['/mnt/cache/old', '/mnt/disk1/old'];
        $ren = $scan($disks(down: false), ['old' => $share('only')], null, $t0, true);
        $there = ['/mnt/cache/films', '/mnt/disk1/films'];
        $c2 = $scan($disks('104'), ['films' => $share('only')], $ren, $t0 + 600);
        same('kept 4: a share renamed, files of it on the sleeping disk: unseen there, in the next scans too — no ✓', [['part', null, ['disk1'], []], ['part', null, ['disk1'], []]],
            [$brief($c2), $brief($scan($disks('104'), ['films' => $share('only')], $c2, $t0 + 1200, true))]);
        $there = ['/mnt/cache/old'];
        $ren = $scan($disks('108'), ['old' => $share()], $scan($disks(down: false), ['old' => $share()], null, $t0, true), $t0 + 300);
        $there = ['/mnt/cache/films', '/mnt/disk1/films'];
        same('kept 4: … the same when its files came there after the look', ['part', null, ['disk1'], []], $brief($scan($disks('108'), ['films' => $share('only')], $ren, $t0 + 600)));
        $there = ['/mnt/cache/films'];

        // a disk that isn't mounted any more: its counter speaks too
        $off = fn (string $w): array => $cache() + ['disk1' => ['fsStatus' => 'Unmountable: wrong or no file system', 'status' => 'DISK_OK'] + $ini('xfs', $w)];
        same('kept 5: not mounted now — written to since her look: no ✓; nothing written: ✓ stays', [$no, $yes],
            [$brief($scan($off('108'), ['films' => $share()], $look, $t0 + 900)), $brief($scan($off('100'), ['films' => $share()], $look, $t0 + 900))]);

        $state['plans']['plans'] = [];
        same('kept 2: a share in no schedule isn\'t bothered with it', ['no', null, [], []], $brief($scan($disks('108'), ['films' => $share()], $look, $t0 + 90000)));
        $state['plans']['plans'] = $films;
        $asked = 0;
        $c = $scan($disks('108', false), ['films' => $share()], $c, $t0 + 90200);
        same('kept 2: the disk awake again: the next light look settles it', [$yes, $t0 + 90200], [$brief($c), $c['places']['disk1']['looked']]);
        $asked = 0;
        $scan($disks('108', false), ['films' => $share()], $c, $t0 + 90300);
        $quiet = $asked;
        $there[] = '/mnt/disk1/films';                                  // the mover, a minute after the look
        $c = $scan($disks('140', false), ['films' => $share()], $c, $t0 + 90400);
        same('kept 2: an awake disk written to since is looked at again inside the half hour, one that wasn\'t not', [0, 1, ['part', null, [], []]], [$quiet, $asked, $brief($c)]);
        $there = ['/mnt/cache/films'];
        $slow = ['slow' => $ini('xfs', '70', true, 'Cache')];
        $two = $scan($cache() + ['slow' => $ini('xfs', '60', false, 'Cache')], ['films' => $share('yes', ['pool2' => 'slow'])], null, $t0, true);
        same('kept 2: a sleeping second pool the same — only for a share that uses it', [['slow'], []],
            [$row($scan($cache() + $slow, ['films' => $share('yes', ['pool2' => 'slow'])], $two, $t0 + 60))['since'] ?? [], $row($scan($cache() + $slow, ['films' => $share('yes')], $two, $t0 + 60))['since'] ?? []]);

        // ---- H1.3: the disk was replaced
        $c = $scan($disks('100', true, 'zfs'), ['films' => $share()], $look, $t0 + 60);
        same('kept 3: an answer for another file system is none — never looked at, the tour helps', [['part', 'look', ['disk1'], []], null], [$brief($c), $c['places']['disk1']['looked']]);

        $none = ['names' => [], 'shares' => []] + $look;
        same('kept: a look from when Unraid listed no shares is none — every share isn\'t «new» after it', [['part', null, ['disk1'], []], false],
            [$brief($c = $scan($disks(), ['films' => $share()], $none, $t0 + 60)), isset($c['places']['cache']['fresh'])]);

        // ---- L2: a whole place in a schedule, the share newer than its newest snapshot
        $state['btrfs'] = ['devices' => [['name' => 'disk1', 'mount' => '/mnt/disk1', 'subs' => []]], 'snapshots' => [$snap('/mnt/disk1', $t0 - 60)]];
        $state['plans']['plans'][0]['targets'][] = 'btrfs:/mnt/disk1';
        $first = $scan($disks('100', false, 'btrfs'), ['old' => $share()], null, $t0, true);
        $there = ['/mnt/disk1/neu', '/mnt/disk1/old'];
        $both = ['neu' => $share(), 'old' => $share()];
        $state['btrfs']['snapshots'] = [$snap('/mnt/disk1', $t0 + 1)];        // her plan's run: it looks, then makes the snapshot
        same('fresh: a share made after the run, found by the next look: the run\'s snapshot doesn\'t hold it', ['part', 'wait', [], []], $brief($scan($disks('120', false, 'btrfs'), $both, $first, $t0 + 60), 'neu'));
        $isDir = $GLOBALS['snapshotCoverHost']['is_dir'];
        $GLOBALS['snapshotCoverHost']['is_dir'] = fn (string $p): bool => in_array($p, ['/mnt/cache/neu', '/mnt/cache/old'], true);
        $state['zfs']['snapshots'] = [$snap('cache', $t0 + 1)];
        same('fresh: … a folder on a whole pool the same, whatever its settings say', [['part', 'wait', [], []], ['part', 'wait', [], []]],
            array_map(fn ($u) => $brief($scan($cache('60'), ['neu' => $share($u), 'old' => $share()], $scan($cache(), ['old' => $share()], null, $t0, true), $t0 + 60), 'neu'), ['yes', 'no']));
        $GLOBALS['snapshotCoverHost']['is_dir'] = $isDir;
        $state['btrfs']['snapshots'] = [$snap('/mnt/disk1', $t0 - 60)];
        $c = $scan($disks('120', false, 'btrfs'), $both, $first, $t0 + 60);
        same('fresh: a share that came after the newest snapshot of the whole disk waits; one that was there before doesn\'t', [['part', 'wait', [], []], 'wait', null, 'yes'],
            [$brief($c, 'neu'), $row($c, 'neu')['places'][0]['state'], $row($c, 'neu')['places'][0]['newest'], $row($c, 'old')['state']]);
        $c = $scan($disks('120', false, 'btrfs'), $both, $c, $t0 + 7200);
        same('fresh: … still, at a later look', 'wait', $row($c, 'neu')['gap']);
        $state['btrfs']['snapshots'][] = $snap('/mnt/disk1', $t0 + 7300);
        same('fresh: … ✓ with the next run\'s snapshot', ['yes', null, [], []], $brief($scan($disks('130', true, 'btrfs'), $both, $c, $t0 + 7400), 'neu'));

        // ---- a usual server after a night of the mover: 24 xfs disks asleep, all written to, 8 shares
        $names = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'];
        $two = ['e', 'f', 'g'];                                         // … that lie on a disk too
        $state['btrfs'] = ['devices' => [], 'snapshots' => []];
        $state['zfs'] = ['volumes' => array_map(fn ($n) => $vol("cache/$n"), $names), 'snapshots' => array_map(fn ($n) => $snap("cache/$n", $t0 - 60), array_diff($names, ['h']))];
        $state['plans']['plans'] = [['id' => 'p', 'label' => 'P', 'targets' => array_map(fn ($n) => "zfs:cache/$n", array_diff($names, ['h'])), 'recursive' => true, 'enabled' => true]];
        $there = [...array_map(fn ($n) => "/mnt/cache/$n", $names), ...array_map(fn ($n) => "/mnt/disk3/$n", $two)];
        $many = function (string $w, bool $down) use ($cache, $ini): array {
            $d = $cache();
            for ($i = 1; $i <= 24; $i++) {
                $d["disk$i"] = $ini('xfs', $w, $down);
            }
            return $d;
        };
        $all = array_fill_keys($names, $share('prefer'));
        $eve = $scan($many('100', false), $all, null, $t0, true);
        $dawn = $scan($many('900', true), $all, $eve, $t0 + 30000);
        $dash = function (array $c) use ($state): ?array {
            require_once OFFICE_DIR . '/src/dashboard.php';
            return officeDashSnapshot(['cover' => $c] + $state);
        };
        same('night: 24 sleeping disks written to — her counts and the Dashboard\'s line as in the evening', [4, 3, ['snapshot.dash_cover_far', ['have' => 4, 'n' => 8, 'far' => 3]], [4, 3, $dash($eve)]],
            [$eve['n'], $eve['far'], $dash($eve)[1] ?? null, [$dawn['n'], $dawn['far'], $dash($dawn)]]);
        same('night: … the rows alone say it: ◐, every disk the share isn\'t on, nothing to fix', [['part', null, 24], ['part', null, 23]],
            array_map(fn ($n) => [$row($dawn, $n)['state'], $row($dawn, $n)['gap'], count($row($dawn, $n)['since'] ?? [])], ['a', 'e']));
    } finally {
        $GLOBALS['snapshotCoverHost'] = $before;
        hardeningRm($cfg);
    }

    // ---- M1: Docker's layers (zfs driver, its folder in the share) are no datasets inside
    $layer = str_repeat('a1', 32);
    $s = ['zfs' => ['docker_parent' => 'tank/system/docker', 'volumes' => [['name' => 'tank', 'mount' => '/mnt/tank'], ['name' => 'tank/system', 'mount' => '/mnt/tank/system']],
        'snapshots' => [['ds' => 'tank/system', 't' => 5, 'src' => ['lane' => 'hers', 'by' => 'plan', 'plan' => 'p']]]], 'plans' => ['plans' => [['id' => 'p', 'targets' => ['zfs:tank/system'], 'recursive' => true, 'enabled' => true]]]];
    $look = ['tank' => ['fs' => 'zfs', 'array' => false, 'asleep' => false, 'looked' => 9, 'shares' => ['system']]];
    $at = ['/mnt/tank' => 'tank', '/mnt/tank/system' => 'tank/system'];
    $cover = fn (array $more): array => snapshotCover($s, $look, ['system' => ['use' => 'only', 'pool' => 'tank', 'pool2' => '']], [], 10, $at + $more)['shares'][0];
    $r = $cover(["/mnt/tank/system/docker/zfs/graph/$layer" => "tank/system/docker/$layer", '/mnt/tank/system/docker/zfs/graph/x' => 'tank/system/docker/x', '/mnt/tank/system/docker/y' => "tank/other/$layer-init"]);
    same('docker: its layers mounted inside the share aren\'t counted — ✓', ['yes', null, 0], [$r['state'], $r['gap'], $r['places'][0]['inside']]);
    $r = $cover(['/mnt/tank/system/z' => 'tank/elsewhere']);
    same('docker: … any other dataset mounted in there is', ['part', 'part', ['z']], [$r['state'], $r['gap'], $r['places'][0]['without'] ?? null]);
}

/**
 * The same on the page (tests/snapcover.js: desk.js under node): what a row says, its buttons, the mover's steps, «View»,
 * the presets' names.
 */
function testSnapshotCoverPage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('cover: node is missing here - the page\'s side skipped', true);
        return;
    }
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(OFFICE_DIR . '/tests/snapcover.js') . ' ' . escapeshellarg(OFFICE_WEB . '/desks/snapshot/desk.js')
            . ' ' . escapeshellarg(OFFICE_WEB . "/desks/snapshot/lang/$l.json") . " $l 2>&1");
        $j = json_decode(trim($raw), true);
        check("cover: the page's side ran in $l (tests/snapcover.js)", is_array($j) && ($j['pass'] ?? 0) >= 20, substr($raw, 0, 600));
        foreach ((array) ($j['fail'] ?? []) as $f) {
            check("cover (page, $l): " . (string) ($f[0] ?? '?'), false, 'got ' . json_encode($f[1] ?? null, JSON_UNESCAPED_UNICODE) . ', expected ' . json_encode($f[2] ?? null, JSON_UNESCAPED_UNICODE));
        }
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
            . "[\"disk9\"]\nname=\"disk9\"\ntype=\"Data\"\nfsType=\"xfs\"\nfsStatus=\"Mounted\"\nspundown=\"1\"\nrotational=\"1\"\nnumWrites=\"9\"\n");
        file_put_contents("$tmp/shares.ini", "[\"photos\"]\nuseCache=\"no\"\n[\"notes\"]\nuseCache=\"no\"\n[\"UnraidSecretaryOffice\"]\nuseCache=\"no\"\n");
        $asked = [];
        $GLOBALS['snapshotCoverHost'] = ['mnt' => "$tmp/mnt", 'shares_ini' => "$tmp/shares.ini", 'shares_cfg' => "$tmp/none", 'var_ini' => "$tmp/none.ini", 'skip' => ['UnraidSecretaryOffice'], 'images' => ['system'],
            'mounts' => ['/mnt/tank' => 'tank', '/mnt/tank/photos' => 'tank/photos', '/mnt/tank/films' => 'tank/films', '/mnt/tank/appdata' => 'tank/appdata'], 'is_dir' => function (string $p) use (&$asked): bool {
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
        same('scan: the folder without a dataset — plain, the pool\'s ⚠, the share in nothing of hers', [['tank' => ['notes']], 2, 'no'],
            [$c['plain'] ?? null, $c['of'] ?? null, $c['shares'][0]['state'] ?? null]);
        same('scan: … photos itself is no ✓: the sleeping xfs disk was never looked at — as far as it goes, the owner can change nothing', ['part', null, ['disk9'], 0, 1],
            [$c['shares'][1]['state'] ?? 0, $c['shares'][1]['gap'] ?? null, $c['shares'][1]['unseen'] ?? null, $c['n'] ?? null, $c['far'] ?? null]);
        same('scan: … and the Team Lead\'s hint from the state file she wrote', ['tank'], array_map(fn ($f) => $f['params']['pool'], snapshotCoverFindings(readJson(deskFile('snapshot')))));

        // a light scan right after: nothing asked again, the answer kept
        $asked = [];
        $s2 = snapshotScan(false);
        same('scan: a light scan right after asks no folder again', [[], $c['plain']], [$asked, $s2['cover']['plain'] ?? null]);

        // the root in a plan: silenced, by the rules alone (no new look needed)
        file_put_contents("$tmp/plans.json", json_encode(['plans' => [['id' => 'hourly', 'label' => 'Hourly', 'enabled' => true, 'cron' => '0 * * * *', 'targets' => ['zfs:tank/photos', 'zfs:tank'], 'keep' => 2]]]));
        $s3 = snapshotScan(false);
        same('scan: a plan takes the pool\'s root — no plain folder left to warn of, no hint, both shares taken', [[], [], ['yes', 'yes']],
            [$s3['cover']['plain'] ?? null, snapshotCoverFindings(readJson(deskFile('snapshot'))), array_map(fn ($x) => $x['places'][0]['state'] ?? null, $s3['cover']['shares'] ?? [])]);

        // the person's tour with the tick wakes nothing that can't have snapshots (disk9: xfs) …
        $asked = [];
        $s5 = snapshotScan(true, true);
        same('scan: the ticked tour never asks a sleeping xfs disk', [[], true], [array_values(array_filter($asked, fn ($p) => str_contains($p, '/disk9/'))), $s5['cover']['places']['disk9']['asleep'] ?? null]);
        // … and a scan that only wakes its pool (a plan, «wake and hold») asks no other disk, not even a ZFS one
        file_put_contents("$tmp/disks.ini", str_replace('fsType="xfs"', 'fsType="zfs"', (string) file_get_contents("$tmp/disks.ini")));
        $asked = [];
        snapshotScan(false, true);
        snapshotScan(true, true, ['/mnt/none']);
        same('scan: waking for a plan or a hold asks no sleeping disk for this', [], array_values(array_filter($asked, fn ($p) => str_contains($p, '/disk9/'))));
        $asked = [];
        $s6 = snapshotScan(true, true);
        same('scan: … the ticked tour does, where snapshots can be: photos lies there too', [3, ['tank', 'disk9']],
            [count(array_filter($asked, fn ($p) => str_contains($p, '/disk9/'))), array_column($s6['cover']['shares'][1]['places'] ?? [], 'place')]);

        // Unraid lists no shares for a moment (the array starting): nothing to show, but what she knew stays
        $ini = (string) file_get_contents("$tmp/shares.ini");
        file_put_contents("$tmp/shares.ini", '');
        $s7 = snapshotScan(false);
        file_put_contents("$tmp/shares.ini", $ini);
        $s8 = snapshotScan(false);
        $brief = fn (array $s): array => array_map(fn ($x) => [$x['name'], $x['state'], array_column($x['places'], 'place'), $x['unseen'] ?? [], $x['since'] ?? []], $s['cover']['shares'] ?? []);
        same('scan: no shares listed for a moment — none shown, the sleeping disk\'s answer and the shares as before in the next scan',
            [[], 0, $s6['cover']['time'] ?? 0, $s6['cover']['places']['disk9']['looked'] ?? 0, [['notes', 'yes', ['tank'], [], []], ['photos', 'part', ['tank', 'disk9'], [], []]]],
            [$s7['cover']['shares'] ?? null, $s7['cover']['of'] ?? null, $s7['cover']['time'] ?? null, $s8['cover']['places']['disk9']['looked'] ?? null, $brief($s8)]);

        // her schedules run in a process of their own (php agent.php job snapshot-plans): it knows nothing but her state file
        $GLOBALS['snapshot'] = $GLOBALS['dockerParent'] = null;
        $asked = [];
        $seen = null;
        snapPlansRunDue(true, time(), function (array $p, int $now) use (&$seen): array {
            $seen = snapshotScan(false);
            return [];
        });
        same('cron: the run starts from what she knew — the sleeping disk keeps its answer, and its shares their places',
            [$s6['cover']['places']['disk9']['looked'] ?? 0, ['notes', 'photos'], []],
            [$seen['cover']['places']['disk9']['looked'] ?? null, ['notes', $seen['cover']['shares'][1]['places'][1]['place'] ?? '' ? 'photos' : ''], array_values(array_filter($asked, fn ($p) => str_contains($p, '/disk9/')))]);
        // … and the agent takes over what such a process saw later than itself
        $mem = $s3;
        $mem['time'] = time() - 600;
        $GLOBALS['snapshot'] = $mem;
        same('cron: … the agent\'s next scan starts from the later of memory and file', $seen['cover']['places']['disk9']['looked'] ?? 0, snapshotScan(false)['cover']['places']['disk9']['looked'] ?? null);
        $s3 = snapshotScan(false);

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
    same('dash: everything taken — when the newest snapshot was made, «2 of 2 shares»', [1700000000, ['snapshot.dash_cover', ['have' => 2, 'n' => 2]], 'green'],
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
    $gap = fn (string $n, ?string $g): array => ['gap' => $g] + $sh($n, 'part');
    same('dash: a share whose rest lies on disks without snapshots is never named — counted as far as it goes', ['snapshot.dash_cover_far', ['have' => 1, 'n' => 4, 'far' => 2]],
        officeDashSnapshot($state([$sh('a', 'yes'), $gap('b', null), $gap('c', null), $sh('d', 'no')]))[1] ?? null);
    same('dash: … one she only never looked at isn\'t named either', ['snapshot.dash_cover', ['have' => 1, 'n' => 2]], officeDashSnapshot($state([$sh('a', 'yes'), $gap('b', 'look')]))[1] ?? null);
    same('dash: a fresh schedule without its first run — «waiting», not «only partly»; a real gap goes first',
        [['snapshot.dash_wait', ['names' => 'b']], ['snapshot.dash_part', ['names' => 'c']]],
        [officeDashSnapshot($state([$sh('a', 'yes'), $gap('b', 'wait')]))[1] ?? null, officeDashSnapshot($state([$gap('b', 'wait'), $gap('c', 'part')]))[1] ?? null]);
    $off = fn (bool ...$on): array => array_map(fn ($x) => ['id' => 'p', 'enabled' => $x], $on);
    same('dash: every schedule paused — said, and not green; one of two paused isn\'t', [['snapshot.dash_paused', []], 'orange', 'green'],
        [officeDashSnapshot($state([$sh('a', 'no')], 1700000000, $off(false, false)))[1] ?? null, officeDashSnapshot($state([$sh('a', 'no')], null, $off(false, false)))[2] ?? null,
            officeDashSnapshot($state([$sh('a', 'no')], null, $off(false, true)))[2] ?? null]);
    same('dash: no snapshot of a schedule yet — no time', [null], array_slice(officeDashSnapshot($state([$sh('a', 'yes')])) ?? [0], 0, 1));
    same('dash: no schedule, no state, an older agent\'s state without «cover», no shares — no line', [null, null, null, null],
        [officeDashSnapshot($state([$sh('a', 'no')], null, [])), officeDashSnapshot(null), officeDashSnapshot(['plans' => ['plans' => [['id' => 'p']]]]), officeDashSnapshot($state([]))]);
    $odd = $state([$sh('a', 'yes'), 'x', ['state' => 'part']]);
    $odd['cover']['plain'] = ['tank' => 'x', 'disk2' => [7, '']];
    same('dash: entries not in her shape are left out', ['snapshot.dash_cover', ['have' => 1, 'n' => 1]], officeDashSnapshot($odd)[1] ?? null);
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $t = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/snapshot/lang/$l.json"), true);
        check("dash: its texts in $l", is_string($t['dash_newest'] ?? null) && is_string($t['dash_no_snap'] ?? null) && is_string($t['dash_plain'] ?? null) && is_string($t['dash_part'] ?? null) && is_string($t['dash_paused'] ?? null)
            && is_string($t['dash_wait'] ?? null) && is_array($t['dash_cover'] ?? null) && is_array($t['dash_cover_far'] ?? null));
    }
    $src = (string) file_get_contents(OFFICE_DIR . '/src/dashboard.php');
    $from = (int) strpos($src, 'function officeDashSnapshot');
    $body = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', substr($src, $from, (int) strpos($src, "\n}\n", $from) - $from));
    check('dash: the line reads her state only — no command, no file, no folder asked', $from > 0 && !preg_match('/\b(exec|shell_exec|proc_open|popen|is_dir|file_exists|scandir|glob|file_get_contents|fopen|officeReadJson)\s*\(/', $body), $body);
    check('dash: … handed her state file by the tile, only while she is hired and none of her jobs runs',
        str_contains($src, "isset(\$hired['snapshot']) && !isset(\$byDesk['snapshot']) ? officeDashSnapshot(officeReadJson(OFFICE_DATA . '/snapshot.json')) : null"));
}
