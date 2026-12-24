<?php
declare(strict_types=1);

/*
 * What the gone server had that didn't come back (2.0.4, N5) — functions only, loaded by restore.php. At the end: the folders in
 * a fetched copy of appdata that belong to no app (N4, rsoNoApp()).
 *
 * «Onto a new server» names the shares, VMs and folders that lie in no copy, or not at the partner whose ticket is here. It
 * knows them from the old server's settings in the backup place. With this server's own set-up and first run those settings
 * become this server's own, and the list was gone just when the user had time for it. So his look keeps what the list is
 * made of (data/restore/old-server.json) as long as nothing was ever set up here; from then on his state carries it (`old_server`)
 * and the page makes the same list of it, with the same code as before (desk.js, oldLeft()), until the user ticks it off.
 *
 *   {v: 1, lists: [{id, host, run_time, kept, used, view: {server, place, run_time, apps, vms, partners, targets}, done: [<id>, …], back: [<id>, …]}, …]}
 *
 * A list belongs to one backup of one server (`id`: its name alone proves nothing, a server replaced twice mostly keeps it), the
 * newest first. `used`: since when it stands on the page to be ticked; from then on another backup's list comes beside it and
 * never in its place. An id is what the page calls a line: share:<name>, inside:<share>/<folder>, vm:<name>, app:<name>. Nothing is
 * held back by a tick but the line itself.
 *
 * What of it is here is asked anew at each of his looks, by one rule (rsoHere()); `back`: what was seen here once - a share the
 * user emptied later isn't one that never came back.
 */

const RSO_DONE_MAX  = 2000;
const RSO_LISTS_MAX = 3;
const RSO_NOAPP_MAX = 2000;          // entries of a fetched appdata he looks at for folders of no app
const RSO_HAD_BYTES = 1048576;       // a partner's last moment of a share this big held something (an empty dataset is some 100 KB)
// what a Mac, Windows or Samba leaves in a folder that was only looked at - no content
const RSO_LITTER_RE = '/^(\.DS_Store|\._.*|\.Recycle\.Bin|\.Trashes|\.fseventsd|\.Spotlight-V100|Thumbs\.db|desktop\.ini)$/iDs';
const RSO_ID_RE     = '/^(share|inside|vm|app):[^\x00-\x1f\x7f]{1,900}$/uD';

function rsoFile(): string
{
    return rsData() . '/old-server.json';
}

/**
 * The lists kept, the newest first; $broken: there is a file and it can't be read as one of his
 *
 * @param-out bool $broken
 */
function rsoRead(?bool &$broken = null): array
{
    $file = rsoFile();
    clearstatcache(true, $file);
    $j = is_link($file) ? null : readJson($file);
    $broken = (file_exists($file) || is_link($file)) && (($j['v'] ?? null) !== 1 || !is_array($j['lists'] ?? null));
    $out = [];
    foreach ($broken ? [] : (array) ($j['lists'] ?? []) as $l) {
        if (!is_array($l) || !is_array($l['view']['server']['set']['shares'] ?? null) || !is_string($l['id'] ?? null) || !preg_match('/^[0-9a-f]{12}$/D', $l['id'])) {
            $broken = true;
            continue;
        }
        $ids = fn (mixed $list): array => array_values(array_filter((array) $list, fn ($id) => is_string($id) && preg_match(RSO_ID_RE, $id)));
        $int = fn (string $k): ?int => is_int($l[$k] ?? null) ? $l[$k] : null;
        $out[] = ['id' => $l['id'], 'host' => is_string($l['host'] ?? null) ? $l['host'] : null, 'run_time' => $int('run_time'), 'kept' => (int) $int('kept'), 'used' => $int('used'),
                  'view' => $l['view'], 'done' => $ids($l['done'] ?? []), 'back' => $ids($l['back'] ?? [])];
    }
    return $out;
}

/** A file that can't be read as a whole is never written over: put aside, what could be read of it goes on */
function rsoPutAside(): void
{
    @rename(rsoFile(), rsoFile() . '.unreadable');
    logLine('Mr. Restori: the list of the old server could not be read as a whole - put aside as ' . basename(rsoFile()) . '.unreadable');
}

function rsoWrite(array $lists): void
{
    writeAtomic(rsoFile(), jsonEncode(['v' => 1, 'lists' => array_values($lists)]), 0600, 0, 0);
}

/** Of a unit at a partner only what the list asks for: is anything there, and its newest moment with its size (rsoHeld()) */
function rsoUnit(array $u): array
{
    $first = fn (array $snaps): array => array_map(fn ($s) => ['name' => $s['name'] ?? '', 'creation' => $s['creation'] ?? null, 'referenced' => $s['referenced'] ?? null], array_slice($snaps, 0, 1));
    return array_intersect_key($u, array_flip(['unit', 'known', 'why', 'newest', 'sent'])) + ['snaps' => $first((array) ($u['snaps'] ?? []))]
        + (empty($u['old']) ? [] : ['old' => array_map(fn ($o) => ['stamp' => $o['stamp'] ?? '', 'time' => $o['time'] ?? null, 'bytes' => null, 'snaps' => $first((array) ($o['snaps'] ?? []))], $u['old'])]);
}

/**
 * The part of his state the list is made of. $was: the same as kept before - a ticket that ended since (the partner paired anew, just
 * before the set-up) says nothing any more, and what it had answered still holds; a USB disk of plain files that was taken over or let go
 * since isn't listed as the old server's any more, and what was on it still holds, too.
 */
function rsoView(array $state, array $was = []): array
{
    $dirs = fn (array $list): array => array_map(fn ($f) => array_intersect_key($f, array_flip(['path', 'share', 'whole', 'offsite', 'taken', 'usb', 'own_ds', 'ds_in'])), $list);
    $of = fn (array $x): array => array_intersect_key($x, array_flip(['id', 'name', 'unit_holds', 'unit_ds', 'disks_else', 'stale', 'offsite_kopia']))
        + ['folders' => $dirs((array) ($x['folders'] ?? [])), 'shares' => $dirs((array) ($x['shares'] ?? []))];
    $app = fn (array $a): array => $of($a) + ['containers' => array_values(array_filter(array_column((array) ($a['containers'] ?? []), 'name'), 'is_string')),
        'templates' => array_values(array_filter(array_map(fn ($t) => is_array($t) ? ($t['file'] ?? null) : $t, (array) ($a['templates'] ?? [])), 'is_string'))];
    $partners = [];
    foreach ((array) ($state['partners'] ?? []) as $p) {
        if (empty($p['ended'])) {
            $partners[$p['id']] = array_intersect_key($p, array_flip(['id', 'name', 'kind', 'of', 'expires', 'looked', 'reachable', 'why'])) + ['looking' => false, 'units' => array_map('rsoUnit', (array) $p['units'])];
        }
    }
    foreach ((array) ($was['partners'] ?? []) as $p) {
        if (is_array($p) && ($p['kind'] ?? null) === 'ticket' && ($p['looked'] ?? null) !== null && ($partners[$p['id']]['looked'] ?? null) === null) {
            $partners[$p['id']] = $p;
        }
    }
    $rows = [];
    foreach ((array) ($state['targets']['rows'] ?? []) as $r) {
        if (empty($r['own']) && ($r['mode'] ?? null) === 'files' && is_array($r['list'] ?? null)) {
            $rows[$r['id']] = array_intersect_key($r, array_flip(['id', 'key', 'name', 'mode', 'server'])) + ['own' => false, 'list' => ['cut' => !empty($r['list']['cut'])]];
        }
    }
    $view = ['server' => ['set' => $state['server']['set']], 'place' => ['share' => $state['place']['share'] ?? null], 'run_time' => $state['run_time'] ?? null,
             'apps' => array_map($app, (array) $state['apps']), 'vms' => array_map($of, (array) $state['vms']), 'partners' => array_values($partners), 'targets' => ['rows' => array_values($rows)]];
    $gone = array_filter((array) ($was['targets']['rows'] ?? []), fn ($r) => is_array($r) && is_string($r['id'] ?? null) && !isset($rows[$r['id']]));
    return $gone ? rsoDisksKept($view, $was, array_values($gone)) : $view;
}

/** … the disks no longer listed ($gone), and at each share and folder that they had it (`usb`) */
function rsoDisksKept(array $view, array $was, array $gone): array
{
    $names = array_column($gone, 'name');
    $had = [];                                      // «<list>|<name>|<path>» => its `usb` then, with these disks alone
    $each = function (array &$v, callable $do): void {
        foreach ($v['server']['set']['shares'] as &$s) {
            $do("share||{$s['name']}", $s);
        }
        unset($s);
        foreach (['apps', 'vms'] as $list) {
            foreach ($v[$list] as &$x) {
                foreach (['folders', 'shares'] as $k) {
                    foreach ($x[$k] as &$f) {
                        $do("$list|{$x['name']}|{$f['path']}", $f);
                    }
                    unset($f);
                }
            }
            unset($x);
        }
    };
    $each($was, function (string $key, array $f) use (&$had, $names): void {
        $on = array_values(array_intersect((array) ($f['usb']['disks'] ?? []), $names));
        if ($on) {
            $had[$key] = ['disks' => $on] + $f['usb'];
        }
    });
    $each($view, function (string $key, array &$f) use ($had): void {
        if (isset($had[$key])) {
            $now = is_array($f['usb'] ?? null) ? $f['usb'] : null;
            $f['usb'] = $now === null ? $had[$key] : ['disks' => array_values(array_unique([...(array) $now['disks'], ...$had[$key]['disks']]))] + $now;
        }
    });
    array_push($view['targets']['rows'], ...$gone);
    return $view;
}

/**
 * His look on a server never set up, the gone one's settings at hand: kept, written only when something changed. Never set up as the page
 * says it (neverSet()): settings that were lost here leave this server's own in the backup place, and those are no old server's.
 */
function rsoKeep(array $state): void
{
    if (($state['offsite']['from'] ?? null) !== 'packages' || !empty($state['engine']['settings']) || !in_array($state['place']['from'] ?? 'settings', ['settings', 'packages'], true)
        || empty($state['server']['set']['shares'])) {
        return;
    }
    try {
        $lists = rsoRead($broken);
        if ($broken) {
            rsoPutAside();
        }
        $host = $state['server']['set']['host'] ?? null;
        $run = $state['run_time'] ?? null;
        $id = substr(hash('sha256', strtolower((string) $host) . '|' . (int) $run), 0, 12);
        $mine = array_values(array_filter($lists, fn ($l) => $l['id'] === $id))[0] ?? null;
        $before = $lists[0] ?? null;                // another backup of the same server, fetched before this one: what its partners and disks said
        $was = $mine ?? ($before !== null && $before['used'] === null && strcasecmp((string) $before['host'], (string) $host) === 0 ? $before : null);
        $view = json_decode(jsonEncode(rsoView($state, $was['view'] ?? [])), true);
        if (!$broken && $mine !== null && $mine['view'] === $view && $lists[0]['id'] === $id) {
            return;
        }
        // one that stands on the page already stays beside it; one that never did is only an earlier look at the same move
        $rest = array_filter($lists, fn ($l) => $l['id'] !== $id && $l['used'] !== null);
        $all = [['id' => $id, 'host' => $host, 'run_time' => $run, 'kept' => time(), 'view' => $view] + ($mine ?? ['used' => null, 'done' => [], 'back' => []]), ...$rest];
        if (count($all) > RSO_LISTS_MAX) {
            logLine('Mr. Restori: more than ' . RSO_LISTS_MAX . ' lists of old servers - the oldest goes');
        }
        rsoWrite(array_slice($all, 0, RSO_LISTS_MAX));
    } catch (Throwable $e) {
        logLine('Mr. Restori: could not keep what the old server had: ' . $e->getMessage());
    }
}

/** Every line a list can have: share:<name>, inside:<share>/<folder>, app:<name>, vm:<name> */
function rsoIds(array $view): array
{
    $set = $view['server']['set'];
    $not = [BACKUP_OFFICE_SHARE, $set['place'] ?? null];
    $ids = [];
    foreach ($set['shares'] as $s) {
        if (!in_array($s['name'], $not, true)) {
            $ids["share:{$s['name']}"] = true;
        }
    }
    $dirs = $set['shares'];
    foreach (['apps' => 'app', 'vms' => 'vm'] as $list => $kind) {
        foreach ((array) ($view[$list] ?? []) as $x) {
            $ids["$kind:{$x['name']}"] = true;
            array_push($dirs, ...(array) ($x['folders'] ?? []), ...(array) ($x['shares'] ?? []));
        }
    }
    foreach ($dirs as $d) {
        foreach ((array) ($d['ds_in'] ?? []) as $in) {
            $ids["inside:$in"] = true;
        }
    }
    return array_map('strval', array_keys($ids));
}

/**
 * Does something lie in <share>[/<folder>] here? here | missing (also: there and empty, then $empty) | asleep (a part of it sleeps, the others have
 * nothing: not looked, never woken; or its pool isn't mounted). RSO_LITTER_RE at its top counts as nothing: a share opened once in the Finder didn't come back by that.
 *
 * @param-out bool $empty
 */
function rsoPath(string $rel, array &$ctx, ?bool &$empty = null): string
{
    $empty = false;
    $share = explode('/', $rel, 2)[0];
    if (rsShareNow($share, $ctx)['state'] === 'missing') {
        return 'missing';
    }
    $bases = rsShareBases($share, $ctx);
    if (!$bases) {
        return 'asleep';                            // its pool isn't mounted (or there is none of that name): nothing to look at, so never «empty»
    }
    $empty = $rel === $share;                       // (a share Unraid has, with no folder on any disk yet, is there and empty)
    $asleep = false;
    foreach ($bases as $base) {
        if (baseAsleep((string) $base, $ctx['asleep'] ?? [])) {
            $asleep = true;
        } elseif (rsDirHasEntries($dir = ($ctx['mnt'] ?? '/mnt') . "/$base/$rel", fn (string $n): bool => preg_match(RSO_LITTER_RE, $n) === 1)) {
            return 'here';
        } else {
            $empty = $empty || is_dir($dir);
        }
    }
    return $asleep ? 'asleep' : 'missing';
}

/**
 * The shares («share:<name>») whose last moment at a partner held something, by the answers kept: such a one, empty here, didn't come
 * back. One whose size nobody said is not among them.
 *
 * @return list<string>
 */
function rsoHeld(array $view): array
{
    $last = [];
    foreach ((array) ($view['partners'] ?? []) as $p) {
        foreach ((array) ($p['units'] ?? []) as $u) {
            $old = array_values(array_filter((array) ($u['old'] ?? []), fn ($o) => !empty($o['snaps'])));
            $s = $u['snaps'][0] ?? $old[0]['snaps'][0] ?? null;
            if (is_array($s) && str_starts_with((string) $u['unit'], 'share:') && (int) ($s['creation'] ?? 0) >= ($last[$u['unit']][0] ?? 0)) {
                $last[$u['unit']] = [(int) ($s['creation'] ?? 0), $s['referenced'] ?? null];
            }
        }
    }
    return array_map('strval', array_keys(array_filter($last, fn ($x) => is_int($x[1]) && $x[1] >= RSO_HAD_BYTES)));
}

/**
 * Is it here again? The one rule for every line, by what this server has now: a share - something lies in it; a dataset or folder in one - the
 * same; a VM - it is defined; an app - its container or its template is here, and something lies in each of its folders. `asleep`: not
 * looked (a disk sleeps, Docker or the VM service doesn't answer) - that is neither here nor missing. `empty`: a share or dataset that is here with
 * nothing in it - it may always have been so (the office installed anew on the very same server), so it is `missing` only when its last copy held
 * something (rsoHeld()). `part`: an app that is here with data in a folder and another one empty or not there - Docker makes a folder that isn't there
 * when it starts a container, one that always was empty looks the same, and its path may have been changed: neither «here» nor surely missing,
 * $hollow and $absent name them.
 *
 * @param array{vms: ?array, containers: ?array, templates: string} $now the VMs and containers here by name (null: not known), the templates' folder
 * @param array<list<string>>|null $hollow id => the empty folders (<share>/<folder>) of an app that is `part`
 * @param array<list<string>>|null $absent … and those not there at all
 * @param-out array<list<string>> $hollow
 * @param-out array<list<string>> $absent
 * @return array<string, string> id => here | missing | asleep | part | empty
 */
function rsoHere(array $view, array $ctx, array $now, ?array &$hollow = null, ?array &$absent = null): array
{
    $hollow = $absent = [];
    $held = rsoHeld($view);
    $apps = array_column((array) ($view['apps'] ?? []), null, 'name');
    $out = [];
    foreach (rsoIds($view) as $id) {
        [$kind, $name] = explode(':', $id, 2);
        if ($kind === 'vm') {
            $out[$id] = $now['vms'] === null ? 'asleep' : (isset($now['vms'][$name]) ? 'here' : 'missing');
        } elseif ($kind === 'app') {
            $a = $apps[$name];
            $made = array_filter((array) ($a['templates'] ?? []), fn ($t) => preg_match('/^[^\/]+$/D', (string) $t) && is_file("{$now['templates']}/$t"))
                || array_intersect((array) ($a['containers'] ?? []), array_map('strval', array_keys($now['containers'] ?? [])));
            $all = $none = $gone = [];
            foreach ((array) ($a['folders'] ?? []) as $f) {
                $rel = substr((string) $f['path'], strlen('/mnt/user/'));
                $is = rsoPath($rel, $ctx, $empty);
                if ($is !== 'missing') {
                    $all[] = $is;
                } elseif ($empty) {
                    $none[] = $rel;
                } else {
                    $gone[] = $rel;
                }
            }
            if (($none || $gone) && !in_array('here', $all, true)) {
                $all[] = in_array('asleep', $all, true) ? 'asleep' : 'missing';           // nothing in any of its folders
            }
            $all[] = $made ? 'here' : ($now['containers'] === null ? 'asleep' : 'missing');
            $out[$id] = in_array('missing', $all, true) ? 'missing' : (in_array('asleep', $all, true) ? 'asleep' : ($none || $gone ? 'part' : 'here'));
            $hollow += $out[$id] === 'part' && $none ? [$id => $none] : [];
            $absent += $out[$id] === 'part' && $gone ? [$id => $gone] : [];
        } else {
            $is = rsoPath($name, $ctx, $empty);
            $out[$id] = $is === 'missing' && $empty && !in_array($id, $held, true) ? 'empty' : $is;
        }
    }
    return $out;
}

/**
 * His state's `old_server`: the lists that stand on the page, the newest first, each with what of it is here now; null: none - this server
 * never was a new one, or it isn't set up yet (then the steps of the page have it all). $vms: the VMs here, asked only when there is a list.
 */
function rsoState(bool $settings, array $ctx, callable $vms, ?array $h = null): ?array
{
    $lists = rsoRead($broken);
    if ($settings && $lists && $lists[0]['used'] === null) {
        $lists[0]['used'] = time();
        $dirty = true;
    }
    $now = null;
    $out = [];
    foreach ($lists as $i => $l) {
        if ($l['used'] === null) {
            continue;
        }
        $now ??= $h ?? ['vms' => $vms(), 'containers' => houseContainersKnown(), 'templates' => RS_TEMPLATES];
        $here = rsoHere($l['view'], $ctx, $now, $hollow, $absent);
        $back = array_values(array_unique([...$l['back'], ...array_map('strval', array_keys($here, 'here', true))]));
        if (count($back) !== count($l['back'])) {
            $lists[$i]['back'] = $back;
            $dirty = true;
        }
        $out[] = ['id' => $l['id'], 'host' => $l['host'], 'when' => $l['run_time'], 'done' => $l['done'], 'back' => $back, 'here' => $here, 'hollow' => $hollow, 'absent' => $absent, 'view' => $l['view']];
    }
    if (!empty($dirty) && !$broken) {
        try {
            rsoWrite($lists);
        } catch (Throwable $e) {
            logLine('Mr. Restori: could not note what came back of the old server: ' . $e->getMessage());
        }
    }
    return $out ?: null;
}

/** The file's path when it is there and can't be read: said on the page, the list is not simply gone */
function rsoUnreadable(): ?string
{
    static $said = false;
    rsoRead($broken);
    if ($broken && !$said) {
        $said = true;
        logLine('Mr. Restori: ' . rsoFile() . ' can\'t be read as a whole - lines of the old server\'s list are missing');
    }
    return $broken ? rsoFile() : null;
}

/** Lines ticked off or open again (`list`, `ids`, `on`); a name the list doesn't have is left out, never the others with it */
function rsoDone(array $r): array
{
    $list = textField($r, 'list');
    $ids = array_map('strval', idList($r, 'ids'));
    $on = boolField($r, 'on');
    $lists = rsoRead($broken);
    $i = array_search($list, array_column($lists, 'id'), true);
    $ids = $i === false ? [] : array_values(array_intersect($ids, rsoIds($lists[$i]['view'])));
    if (!$ids) {
        throw new Problem('unknown_target', ['target' => $list]);
    }
    $done = $lists[$i]['done'];
    $lists[$i]['done'] = array_slice(array_values(array_unique($on ? [...$done, ...$ids] : array_diff($done, $ids))), -RSO_DONE_MAX);
    if ($broken) {
        rsoPutAside();
    }
    rsoWrite($lists);
    $state = $GLOBALS['rs']['state'] ?? null;
    if (!is_array($state) || !is_array($state['old_server'] ?? null)) {
        return ['ok' => true, 'state' => rsScan()];
    }
    $state['old_server'] = array_map(fn ($o) => ($o['id'] === $list ? ['done' => $lists[$i]['done']] : []) + $o, $state['old_server']);
    return ['ok' => true, 'state' => rsWrite($state)];
}

/**
 * 2.0.4 (N4): the folders at the top of a fetched copy of appdata that belong to no app of the packages (an app that was gone at the last
 * backup has none there, its data still lies in the copy): no list named them. Beside such a finished fetch - from a partner, or a
 * whole share out of Kopia - `no_app`: list of {name, here: something lies there on this server, null: not looked, a disk sleeps}; `no_app_more`: there
 * were more entries than he looks at. By what lies in the copy, folders with something in
 * them only; without a package at hand nobody knows whose a folder is: nothing. The copy's own pool or disk asleep: as seen last.
 * Never the office's own folder (it lies in every copy of appdata), nor another of its places here: those are refused anyway (rsGuardHit()).
 *
 * @param array $rows rsJournals()' @param array<string, list<string>>|null $appShares backupAppShares(), for the tests
 */
function rsoNoApp(array $rows, array $apps, array $vms, array $ctx, ?array $appShares = null, ?string $kopiaRestore = null): array
{
    $guard = rsGuardPaths($kopiaRestore);
    $configs = array_merge(['appdata'], array_map('strval', array_keys(array_filter($appShares ?? backupAppShares(), fn ($kinds) => in_array('docker', $kinds, true)))));
    $old = array_column(array_filter((array) (($GLOBALS['rs']['state'] ?? null)['restores'] ?? []), 'is_array'), null, 'id');
    $pulled = $apps ? array_column(array_filter(rspPulled(), fn ($p) => $p['mounted'] && str_starts_with($p['unit'], 'share:')), null, 'journal') : [];
    $of = [];                                       // <share>/<folder> with something of an app or a VM in it
    foreach ([...$apps, ...$vms] as $x) {
        foreach ($x['folders'] ?? [] as $f) {
            $of[implode('/', array_slice(explode('/', (string) $f['path']), 3, 2))] = true;
        }
    }
    foreach ($rows as &$r) {
        $t = (array) ($r['target'] ?? []);
        $share = $r['kind'] === 'partner' && str_starts_with((string) ($t['unit'] ?? ''), 'share:') ? substr((string) $t['unit'], 6)
            : ($r['kind'] === 'kopia' && ($t['path'] ?? '') === '' ? (string) ($t['source'] ?? '') : '');
        if (!$apps || !in_array($share, $configs, true) || !in_array($r['result'], ['ok', 'warnings'], true) || is_array($r['putback'] ?? null) || !empty($r['swapped_by'])) {
            continue;
        }
        if ($r['kind'] === 'partner') {
            $dir = isset($pulled[$r['id']]) ? (string) $pulled[$r['id']]['mount'] : null;
            $asleep = $dir !== null && baseAsleep(explode('/', $pulled[$r['id']]['dataset'])[0], $ctx['asleep'] ?? []);
        } else {
            $at = rsSharePath((string) (rsJournal($r['id'])['steps'][0]['host'] ?? ''), $ctx);
            $asleep = $at && array_filter($at[2] !== null ? [$at[2]] : rsShareBases($at[0], $ctx), fn ($b) => baseAsleep((string) $b, $ctx['asleep'] ?? []));
            $dir = $asleep ? '' : rsKopiaCand($r, $share, '')[1];
        }
        if ($asleep) {
            $r += array_intersect_key($old[$r['id']] ?? [], ['no_app' => 1, 'no_app_more' => 1]);
            continue;
        }
        $all = $dir === null ? [] : array_values(array_filter(@scandir($dir) ?: [], fn ($n) => $n !== '.' && $n !== '..'));
        $names = array_filter(array_slice($all, 0, RSO_NOAPP_MAX), fn ($n) => $n[0] !== '.' && $n !== BACKUP_OFFICE_SHARE && !preg_match(RS_OWN_LEFTOVER, $n) && !storeroomName($n)
            && !preg_match('/[\x00-\x1f\x7f]/', $n) && !is_link("$dir/$n") && is_dir("$dir/$n"));
        // a share that lay on several pools can come out of Kopia as <pool>/<folder>: whose those are, their names don't say
        if ($r['kind'] === 'kopia' && array_filter($names, fn ($n) => isset($ctx['fs'][$n]) || preg_match('/^disk\d{1,3}$/D', $n))) {
            continue;
        }
        $r += count($all) > RSO_NOAPP_MAX ? ['no_app_more' => RSO_NOAPP_MAX] : [];
        foreach ($names as $n) {
            if (!isset($of["$share/$n"]) && rsDirHasEntries("$dir/$n") && rsGuardHit("/mnt/user/$share/$n", $guard) === null) {
                $r['no_app'][] = ['name' => $n, 'here' => ['here' => true, 'missing' => false, 'asleep' => null][rsoPath("$share/$n", $ctx)]];
            }
        }
    }
    unset($r);
    return $rows;
}
