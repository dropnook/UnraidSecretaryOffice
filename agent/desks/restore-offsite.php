<?php
declare(strict_types=1);

/*
 * Mr. Restori's way back out of Kopia on a server where Mr. Backupsy isn't set up (a new one, the old one gone) — functions
 * only, loaded by restore.php. He fetches nothing from Kopia himself there: the page shows ready commands, and this is what
 * they are made of (state `offsite`, beside each folder `offsite`):
 *
 *   on the old server       its own settings and results: what «Onto a new server» says when it is printed while it runs
 *   on the new one          the old settings.ini and the packages in the backup place, once that is back - what was SET
 *                           there, never what Kopia really copied (the page says so)
 *
 * Never a password or key: of the repository only what kopiaRepoFacts() lets through. Nothing is guessed: what neither
 * the settings nor a package says is null, and the page says «not known» or shows a placeholder.
 */

/** The old server's settings.ini in a backup place (server/), as backupReadSettings() gives it — [] without one */
function rsOldSettings(?string $base): array
{
    $file = "$base/server/settings.ini";
    clearstatcache(true, $file);
    return $base !== null && is_file($file) && !is_link($file) && (int) @filesize($file) <= 1 << 20 ? backupReadSettings($file) : [];
}

/** Kopia switched on in a settings.ini? */
function rsKopiaOn(array $set): bool
{
    return in_array(strtolower((string) backupSetting($set, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
}

/** The app packages that are Kopia itself (their image) — their folder is never fetched over the new Kopia's */
function rsIsKopiaApp(array $app): bool
{
    return (bool) array_filter($app['containers'] ?? [], fn ($c) => stripos((string) ($c['image'] ?? ''), 'kopia') !== false);
}

/**
 * Where the old Kopia saw the snapshots (its sources are named after it), from the package of the Kopia app: the bind of the
 * old server's mount_root. Null: no such package — the page says how to read it from Kopia's list.
 */
function rsOldKopiaRoot(array $set, array $apps): ?string
{
    $root = rtrim((string) backupSetting($set, 'general', 'mount_root', '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/snapshots'), '/');
    $name = (string) backupSetting($set, 'kopia', 'container', '');
    $found = [];
    foreach ($apps as $a) {
        foreach ($a['containers'] ?? [] as $c) {
            foreach ($c['binds'] ?? [] as $b) {
                $dest = rtrim((string) $b['dest'], '/');
                if ($b['source'] === $root && preg_match('#^/[^\x00-\x1f\x7f]{1,200}$#D', $dest) && ($c['name'] === $name || stripos($c['image'], 'kopia') !== false)) {
                    $found[$c['name'] === $name ? 0 : 1] ??= $dest;
                }
            }
        }
    }
    return $found[0] ?? $found[1] ?? null;
}

/**
 * Where a folder in a share lies in Kopia by the old server's settings: the parts that bring it back, in the order they are
 * fetched - the share's own source without what an app or VM has a source of its own for, then those. Each part
 * `source` (below Kopia's container path), `path` inside it and `to`, where it belongs (<share>/<path>). [] - by these
 * settings no copy of it is offsite.
 *
 * @param array<string, string> $ids «app|<name>» or «vm|<name>» => its package's folder (Kopia's source is named after it)
 * @return list<array{source: string, path: string, to: string}>
 */
function rsOffsiteParts(string $share, string $rel, array $set, array $ids, ?array $appShares = null): array
{
    $at = "$share" . ($rel === '' ? '' : "/$rel");
    if (!$set || !rsKopiaOn($set) || backupSetting($set, "share|$share", 'mode', 'off') === 'off') {
        return [];
    }
    $own = [];
    foreach ($set as $key => $v) {
        $key = (string) $key;
        if (!preg_match('/^(app|vm)\|/', $key, $m) || !isset($ids[$key]) || backupSetting($set, $key, 'kopia', 'no') !== 'yes' || backupSetting($set, $key, 'mode', 'snapshot') === 'off') {
            continue;
        }
        foreach ($v['folder'] ?? [] as $f) {
            $f = rtrim((string) $f, '/');
            if ($at === $f || str_starts_with($at, "$f/")) {
                return [['source' => ".$m[1]s/$ids[$key]", 'path' => $at, 'to' => $at]];
            }
            if (str_starts_with($f, "$at/") && !str_contains("/$f/", '/../')) {
                $own[$f] = ['source' => ".$m[1]s/$ids[$key]", 'path' => $f, 'to' => $f];
            }
        }
    }
    ksort($own, SORT_STRING);
    $judged = [];
    $level = backupProtectionSet("/mnt/user/$at", 0, $set, $appShares, $judged);
    return [...($level === 'offsite' && ($judged['source'] ?? null) === $share ? [['source' => $share, 'path' => $rel, 'to' => $at]] : []), ...array_values($own)];
}

/**
 * Did a folder go offsite at all - to «main» or to an extra target, a USB disk too (2.0.0)? Each of them gets the same, so it is
 * rsOffsiteParts() read as if «main» were on. `offsite` beside it stays «main»'s alone: the Kopia commands are made of it.
 */
function rsOffsiteTaken(string $share, string $rel, array $set, array $ids, ?array $appShares = null): bool
{
    return $set && rsOffsiteParts($share, $rel, ['kopia' => ['enabled' => ['yes']] + ($set['kopia'] ?? [])] + $set, $ids, $appShares) !== [];
}

/** The pools and disks a share lay on by a settings.ini (more than one: Kopia may have a folder per pool in its source) */
function rsOffsiteOn(array $set, string $share): array
{
    return array_values(array_filter(array_map('trim', explode(',', (string) backupSetting($set, "share|$share", 'locations', ''))), fn ($b) => (bool) preg_match('/^[\w.-]{1,64}$/D', $b)));
}

/** Every app's and VM's package folder by the name settings.ini has it under */
function rsOffsiteIds(?array $pk): array
{
    $ids = [];
    foreach (['app' => 'apps', 'vm' => 'vms'] as $kind => $list) {
        foreach ($pk[$list] ?? [] as $p) {
            if (preg_match('#^[^/\x00-\x1f\x7f]{1,200}$#uD', $p['id']) && $p['id'] !== '..') {
                $ids["$kind|{$p['name']}"] = $p['id'];
            }
        }
    }
    return $ids;
}

/**
 * The Kopia container of a server where Mr. Backupsy isn't set up, and which shares it may write to: ⟦Host Path⟧
 * /mnt/user/<share>, writable → its ⟦Container Path⟧ («Onto a new server», step 3 b). $h: the tests' containers and inspect.
 * `whole`: the ⟦Container Path⟧ of /mnt/user as a whole, writable, or null (2026-12-12, the tester of 1.99.8: there a share
 * that is only a link under /mnt/user - an exclusive one - can't be written to, Kopia stops with «mkdir …: file exists»;
 * reproduced on Tower, Unraid 7.4.0; a path of its own works). A writable /mnt holds it too, its `user` below (the links point to
 * /mnt/<pool>, so under another name than /mnt they break the same way; at /mnt itself they work: none).
 *
 * @return array{container: ?string, running: bool, maps: array<string, string>, whole: ?string}|null  null: Docker didn't answer
 */
function rsOffsiteContainer(?array $h = null): ?array
{
    $all = $h !== null ? ($h['containers'] ?? null) : houseContainersKnown();
    if ($all === null) {
        return null;
    }
    foreach ($all as $c) {
        if (stripos((string) $c['image'], 'kopia') === false || !preg_match(RS_NAME_PATTERN, (string) $c['name'])) {
            continue;
        }
        $maps = [];
        $whole = null;
        foreach ((array) (($h !== null ? ($h['inspect'] ?? []) : houseInspect($c['name']))['Mounts'] ?? []) as $m) {
            $dest = rtrim((string) ($m['Destination'] ?? ''), '/');
            if (empty($m['RW']) || ($m['Type'] ?? '') !== 'bind' || !preg_match('#^/[^\x00-\x1f\x7f]{1,200}$#D', $dest)) {
                continue;
            }
            if (preg_match('#^/mnt/user/([^/]+)/?$#D', (string) ($m['Source'] ?? ''), $x) && preg_match(RS_SHARE_NAME, $x[1])) {
                $maps[$x[1]] = $dest;
            } elseif (rtrim((string) ($m['Source'] ?? ''), '/') === '/mnt/user') {
                $whole = $dest;
            } elseif (rtrim((string) ($m['Source'] ?? ''), '/') === '/mnt' && $dest !== '/mnt') {
                $whole ??= "$dest/user";
            }
        }
        return ['container' => (string) $c['name'], 'running' => !empty($c['running']), 'maps' => $maps, 'whole' => $whole];
    }
    return ['container' => null, 'running' => false, 'maps' => [], 'whole' => null];
}

/**
 * What «Onto a new server» knows of Kopia and the shares (state `offsite`). `from`: here - this server's own settings;
 * packages - the old server's, from its backup place; null - nothing known (then everything else is empty). `place.how`: how
 * the backup place stands offsite: ok | off (Kopia switched off) | local (its share doesn't go there) | never (set, no copy
 * yet - only told here: the packages don't say what Kopia did) | null (not known).
 *
 * `linked`: the shares Unraid lists as exclusive (shares.ini) - only a link under /mnt/user, so never written to through a
 * `whole` mapping of it (rsOffsiteContainer()).
 *
 * @return array{from: ?string, enabled: bool, client: ?string, root: ?string, repo: ?array, container: ?string, running: bool, maps: array<string, string>, whole: ?string, linked: list<string>,
 *   place: array{share: string, dir: string, how: ?string, last: ?int, split: bool, parts: list<string>}, shares: list<array{name: string, primary: ?string, secondary: ?string, on: list<string>}>, flash: ?string}
 */
function rsOffsite(array $settings, array $engine, array $kopia, array $place, ?array $pk, array $kopiaLast, array $ctx, ?array $h = null): array
{
    $here = $settings !== [];
    $set = $here ? $settings : ($pk !== null ? rsOldSettings($place['base']) : []);
    $out = ['from' => $here ? 'here' : ($set ? 'packages' : null), 'enabled' => rsKopiaOn($set), 'client' => null, 'root' => null, 'repo' => null,
            'container' => null, 'running' => false, 'maps' => [], 'whole' => null, 'linked' => [],
            'place' => ['share' => BACKUP_OFFICE_SHARE, 'dir' => BACKUP_DESK_DIR, 'how' => null, 'last' => null, 'split' => false, 'parts' => []],
            'shares' => [], 'flash' => null];
    if (!$here) {
        $c = rsOffsiteContainer($h);
        $out = [...$out, ...$c ?? []];
        foreach (is_array($ctx['shares_ini'] ?? null) ? $ctx['shares_ini'] : [] as $n => $ini) {
            if (is_array($ini) && ($ini['exclusive'] ?? '') === 'yes' && preg_match(RS_SHARE_NAME, (string) $n)) {
                $out['linked'][] = (string) $n;
            }
        }
    }
    if (!$set) {
        return $out;
    }
    $id = (string) backupSetting($set, 'kopia', 'identity', '');
    $out['client'] = preg_match('/^[\w.-]{1,64}@[\w.-]{1,255}$/D', $id) ? $id : null;
    $out['root'] = $here ? $kopia['root'] : rsOldKopiaRoot($set, $pk['apps'] ?? []);
    $out['repo'] = $here ? ($kopia['repo'] ?? null) : null;
    $out['flash'] = (string) backupSetting($set, 'flash', 'mode', 'off');
    $share = (string) backupSetting($set, 'general', 'dumps_share', '');
    if (preg_match(RS_SHARE_NAME, $share)) {
        $path = (string) backupDumpsPath($share);
        $at = [];
        $level = backupProtectionSet($path, 0, $set, $h['app_shares'] ?? null, $at);
        $plan = $here ? array_column(array_filter((array) (readJson(rsUbData() . '/state/setup-plan.json')['shares'] ?? []), 'is_array'), 'layout', 'name') : [];
        $on = rsOffsiteOn($set, $share);
        $out['place'] = ['share' => $share, 'dir' => basename($path),
            'how' => !$out['enabled'] ? 'off' : ($level !== 'offsite' ? 'local' : ($here && !isset($kopiaLast[$share]) ? 'never' : 'ok')),
            'last' => $here ? ($kopiaLast[$share] ?? null) : null, 'split' => ($plan[$share] ?? '') === 'split', 'parts' => count($on) > 1 ? $on : []];
    }
    $names = [];
    $cfgs = $here ? ($h['cfgs'] ?? '/boot/config/shares') : "{$place['base']}/server/shares";
    $listed = $here && is_array($ctx['shares_ini'] ?? null);          // emhttp's own list: a cfg alone is no share
    foreach ($listed ? array_keys($ctx['shares_ini']) : [] as $n) {
        $names[(string) $n] = true;
    }
    foreach ($listed ? [] : (glob("$cfgs/*.cfg") ?: []) as $f) {
        $names[basename($f, '.cfg')] = true;
    }
    foreach (array_keys($set) as $key) {
        if (str_starts_with((string) $key, 'share|') && (!$listed || backupSetting($set, (string) $key, 'mode', 'off') !== 'off')) {
            $names[substr((string) $key, 6)] = true;
        }
    }
    $names = array_map('strval', array_keys($names));
    natcasesort($names);
    foreach ($names as $n) {
        if (!preg_match(RS_SHARE_NAME, $n) || $n[0] === '.') {
            continue;
        }
        $file = "$cfgs/$n.cfg";
        $cfg = is_file($file) && !is_link($file) && (int) @filesize($file) <= 65536 ? readCfg($file) : [];
        $ini = $listed ? (array) ($ctx['shares_ini'][$n] ?? []) : [];
        if (!$cfg && isset($ini['useCache'])) {                 // a folder at a disk's top never saved as a share has no cfg: as emhttp lists it
            $cfg = ['shareUseCache' => $ini['useCache'], 'shareCachePool' => $ini['cachePool'] ?? '', 'shareCachePool2' => $ini['cachePool2'] ?? ''];
        }
        $s = $cfg ? rsShareSettings($cfg, $ctx) : null;         // neither: not known, never «array»
        $out['shares'][] = ['name' => $n, 'primary' => $s['primary'] ?? null, 'secondary' => $s['secondary'] ?? null, 'on' => $here ? [] : rsOffsiteOn($set, $n)];
    }
    return $out;
}

/**
 * Whether a share may be fetched as a whole: never one that holds the new Kopia's or the office's own folder (Unraid's
 * share for app configs, the data folder's share, one an app of Kopia keeps a folder in) — the old ones would meet them.
 */
function rsOffsiteWhole(string $share, array $apps, ?array $appShares = null): bool
{
    $not = [BACKUP_OFFICE_SHARE, 'appdata', explode('/', DATA_DIR_USER)[3] ?? ''];
    foreach ($appShares ?? backupAppShares() as $s => $kinds) {
        if (in_array('docker', $kinds, true)) {
            $not[] = (string) $s;
        }
    }
    foreach (array_filter($apps, 'rsIsKopiaApp') as $a) {
        $not = [...$not, ...array_column($a['folders'] ?? [], 'share'), ...array_column($a['shares'] ?? [], 'share')];
    }
    return !in_array($share, $not, true);
}

/**
 * Beside each folder of the apps and VMs and beside each share where it lies in Kopia by the old server's settings
 * (`offsite`, rsOffsiteParts()) — only where this server has no settings of its own. A folder of the Kopia app gets none
 * (`offsite_kopia`: the page says why); a share with the new Kopia's or the office's folder in it `offsite_whole` false.
 * `taken` beside them (2.0.0): whether it went offsite at all, to whichever places took copies there (rsOffsiteTaken()); a VM's
 * folder only with every disk the VM has in it (rsVmDiskTaken(), null: a rule could leave one out), and the VM says with
 * `disks_else` that a disk of it lies in none of its folders.
 */
function rsOffsiteMark(array $state, array $set, ?array $pk, ?array $appShares = null): array
{
    $ids = rsOffsiteIds($pk);
    $parts = function (array $f) use ($set, $ids, $appShares): array {
        $rel = explode('/', (string) $f['path'], 5);             // '', mnt, user, <share>, <path>
        return rsOffsiteParts((string) ($rel[3] ?? ''), (string) ($rel[4] ?? ''), $set, $ids, $appShares);
    };
    foreach ($state['apps'] as $i => $a) {
        $kopia = rsIsKopiaApp($a);
        $state['apps'][$i]['offsite_kopia'] = $kopia;
        foreach (['folders', 'shares'] as $k) {
            foreach ($a[$k] as $j => $f) {
                $rel = explode('/', (string) $f['path'], 5);
                $state['apps'][$i][$k][$j]['taken'] = rsOffsiteTaken((string) ($rel[3] ?? ''), (string) ($rel[4] ?? ''), $set, $ids, $appShares);
                $state['apps'][$i][$k][$j]['offsite'] = $kopia || ($k === 'shares' && !rsOffsiteWhole($f['share'], $state['apps'], $appShares)) ? [] : $parts($f);
            }
        }
    }
    foreach ($state['vms'] as $i => $v) {
        $else = array_column($v['disks'] ?? [], 'source');
        foreach ($v['folders'] as $j => $f) {
            $state['vms'][$i]['folders'][$j]['offsite'] = $parts($f);
            $mine = array_filter($else, fn ($d) => under((string) preg_replace('#^/mnt/[^/]+/#', '/mnt/user/', (string) $d), (string) $f['path']));
            $else = array_diff_key($else, $mine);
            $took = array_map(fn ($d) => rsVmDiskTaken((string) $v['name'], (string) $d, $set, $appShares), $mine);
            $state['vms'][$i]['folders'][$j]['taken'] = !$took || in_array(false, $took, true) ? false : (in_array(null, $took, true) ? null : true);
        }
        $state['vms'][$i]['disks_else'] = $else !== [];
    }
    foreach ($state['shares_back'] as $i => $x) {
        $whole = rsOffsiteWhole($x['name'], $state['apps'], $appShares);
        $state['shares_back'][$i]['offsite_whole'] = $whole;
        // the share's own source only: the folders with a source of their own come back in their app's or VM's row
        $state['shares_back'][$i]['offsite'] = array_values(array_filter($parts($x), fn ($p) => $p['source'] === $x['name']));
    }
    return $state;
}
