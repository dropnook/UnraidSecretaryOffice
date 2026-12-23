<?php
declare(strict_types=1);

/*
 * What the gone server had that didn't come back (2.0.4, N5) — functions only, loaded by restore.php. At the end: the folders in
 * a fetched copy of appdata that belong to no app (N4, rsoNoApp()).
 *
 * «Onto a new server» names the shares, VMs and folders that lie in no copy, or not at the partner whose ticket is here. It
 * knows them from the old server's settings in the backup place. With this server's own set-up and first run those settings
 * become this server's own, and the list was gone just when the user had time for it. So his look keeps what the list is
 * made of (data/restore/old-server.json) as long as nothing is set up here; from then on his state carries it (`old_server`)
 * and the page makes the same list of it, with the same code as before (desk.js, oldLeft()), until the user ticks it off.
 *
 *   {v: 1, host, run_time, kept, view: {server, place, run_time, apps, vms, partners, targets}, done: [<id>, …]}
 *
 * An id is what the page calls a line: share:<name>, inside:<share>/<folder>, vm:<name>, usb:<name>. Nothing is held back by
 * a tick but the line itself, and only for that one backup of that one server: another state of it starts the list anew.
 */

const RSO_DONE_MAX = 2000;
const RSO_ID_RE    = '/^(share|inside|vm|usb):[^\x00-\x1f\x7f]{1,400}$/uD';

function rsoFile(): string
{
    return rsData() . '/old-server.json';
}

/** @return array{v: int, host: ?string, run_time: ?int, kept: int, view: array, done: list<string>}|null */
function rsoRead(): ?array
{
    $file = rsoFile();
    $j = is_link($file) ? null : readJson($file);
    if ($j === null || ($j['v'] ?? null) !== 1 || !is_array($j['view']['server']['set']['shares'] ?? null)) {
        return null;
    }
    return ['v' => 1, 'host' => is_string($j['host'] ?? null) ? $j['host'] : null, 'run_time' => is_int($j['run_time'] ?? null) ? $j['run_time'] : null, 'kept' => (int) ($j['kept'] ?? 0),
            'view' => $j['view'], 'done' => array_values(array_filter((array) ($j['done'] ?? []), fn ($id) => is_string($id) && preg_match(RSO_ID_RE, $id)))];
}

/** Of a unit at a partner only what the list asks for: is anything there, and its newest moment */
function rsoUnit(array $u): array
{
    $first = fn (array $snaps): array => array_map(fn ($s) => ['name' => $s['name'] ?? '', 'creation' => $s['creation'] ?? null], array_slice($snaps, 0, 1));
    return array_intersect_key($u, array_flip(['unit', 'known', 'why', 'newest', 'sent'])) + ['snaps' => $first((array) ($u['snaps'] ?? []))]
        + (empty($u['old']) ? [] : ['old' => array_map(fn ($o) => ['stamp' => $o['stamp'] ?? '', 'time' => $o['time'] ?? null, 'bytes' => null, 'snaps' => $first((array) ($o['snaps'] ?? []))], $u['old'])]);
}

/**
 * The part of his state the list is made of. $was: the partners as kept before — a ticket that ended since (the partner paired
 * anew, just before the set-up) says nothing any more, and what it had answered still holds.
 */
function rsoView(array $state, array $was = []): array
{
    $dirs = fn (array $list): array => array_map(fn ($f) => array_intersect_key($f, array_flip(['path', 'share', 'whole', 'offsite', 'taken', 'usb', 'own_ds', 'ds_in'])), $list);
    $of = fn (array $x): array => array_intersect_key($x, array_flip(['id', 'name', 'unit_holds', 'unit_ds', 'disks_else'])) + ['folders' => $dirs((array) ($x['folders'] ?? [])), 'shares' => $dirs((array) ($x['shares'] ?? []))];
    $partners = [];
    foreach ((array) ($state['partners'] ?? []) as $p) {
        if (empty($p['ended'])) {
            $partners[$p['id']] = array_intersect_key($p, array_flip(['id', 'name', 'kind', 'of', 'expires', 'looked', 'reachable', 'why'])) + ['looking' => false, 'units' => array_map('rsoUnit', (array) $p['units'])];
        }
    }
    foreach ($was as $p) {
        if (is_array($p) && ($p['kind'] ?? null) === 'ticket' && ($p['looked'] ?? null) !== null && ($partners[$p['id']]['looked'] ?? null) === null) {
            $partners[$p['id']] = $p;
        }
    }
    $rows = [];
    foreach ((array) ($state['targets']['rows'] ?? []) as $r) {
        if (empty($r['own']) && ($r['mode'] ?? null) === 'files' && is_array($r['list'] ?? null)) {
            $rows[] = array_intersect_key($r, array_flip(['id', 'key', 'name', 'mode', 'server'])) + ['own' => false, 'list' => ['cut' => !empty($r['list']['cut'])]];
        }
    }
    return ['server' => ['set' => $state['server']['set']], 'place' => ['share' => $state['place']['share'] ?? null], 'run_time' => $state['run_time'] ?? null,
            'apps' => array_map($of, (array) $state['apps']), 'vms' => array_map($of, (array) $state['vms']), 'partners' => array_values($partners), 'targets' => ['rows' => $rows]];
}

/**
 * His look on a server never set up, the gone one's settings at hand: kept, written only when something changed. The ticks stay
 * with the very same backup of the same old server (its name alone proves nothing: a server replaced twice keeps it).
 */
function rsoKeep(array $state): void
{
    if (($state['offsite']['from'] ?? null) !== 'packages' || !empty($state['engine']['settings']) || empty($state['server']['set']['shares'])) {
        return;
    }
    $was = rsoRead();
    $host = $state['server']['set']['host'] ?? null;
    $same = $was !== null && strcasecmp((string) $was['host'], (string) $host) === 0;
    $view = json_decode(jsonEncode(rsoView($state, $same ? (array) ($was['view']['partners'] ?? []) : [])), true);
    if ($same && $was['view'] === $view) {
        return;
    }
    $done = $same && $was['run_time'] === ($state['run_time'] ?? null) ? $was['done'] : [];
    try {
        writeAtomic(rsoFile(), jsonEncode(['v' => 1, 'host' => $host, 'run_time' => $state['run_time'] ?? null, 'kept' => time(), 'view' => $view, 'done' => $done]), 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Mr. Restori: could not keep what the old server had: ' . $e->getMessage());
    }
}

/** His state's `old_server`, once Mr. Backupsy is set up here; null: this server never was a new one, or it isn't set up yet (then the page has it all) */
function rsoState(bool $settings): ?array
{
    $j = $settings ? rsoRead() : null;
    return $j === null ? null : ['host' => $j['host'], 'when' => $j['run_time'], 'done' => $j['done'], 'view' => $j['view']];
}

/** Lines ticked off or open again (`ids`, `on`): only names the old server had */
function rsoDone(array $r): array
{
    $ids = idList($r, 'ids');
    $on = boolField($r, 'on');
    $j = rsoRead();
    if ($j === null) {
        throw new Problem('unknown_target', ['target' => (string) $ids[0]]);
    }
    $shares = array_column($j['view']['server']['set']['shares'], 'name');
    $units = ['app' => array_column((array) ($j['view']['apps'] ?? []), 'name'), 'vm' => array_column((array) ($j['view']['vms'] ?? []), 'name')];
    foreach ($ids as $id) {
        $id = (string) $id;
        [$kind, $name] = explode(':', $id, 2) + [1 => ''];
        $known = preg_match(RSO_ID_RE, $id) && match ($kind) {
            'share'  => in_array($name, $shares, true),
            'inside' => in_array(explode('/', $name)[0], $shares, true),
            'vm'     => in_array($name, $units['vm'], true),
            default  => in_array($name, [...$shares, ...$units['app'], ...$units['vm']], true),
        };
        if (!$known) {
            throw new Problem('unknown_target', ['target' => $id]);
        }
    }
    $ids = array_map('strval', $ids);
    $j['done'] = array_slice(array_values(array_unique($on ? [...$j['done'], ...$ids] : array_diff($j['done'], $ids))), -RSO_DONE_MAX);
    writeAtomic(rsoFile(), jsonEncode($j), 0600, 0, 0);
    $state = $GLOBALS['rs']['state'] ?? null;
    return ['ok' => true, 'state' => is_array($state) ? rsWrite(['old_server' => rsoState(!empty($state['engine']['settings']))] + $state) : rsScan()];
}

/**
 * 2.0.4 (N4): the folders at the top of a fetched copy of appdata that belong to no app of the packages (an app that was gone at the last
 * backup has none there, its data still lies in the copy): no list named them. Beside such a finished fetch - from a partner, or a
 * whole share out of Kopia - `no_app`: list of {name, here: something lies there on this server}. By what lies in the copy, folders with something in
 * them only; without a package at hand nobody knows whose a folder is: nothing. A pool or disk asleep: as seen last.
 *
 * @param array $rows rsJournals()' @param array<string, list<string>>|null $appShares backupAppShares(), for the tests
 */
function rsoNoApp(array $rows, array $apps, array $vms, array $ctx, ?array $appShares = null): array
{
    $configs = array_merge(['appdata'], array_map('strval', array_keys(array_filter($appShares ?? backupAppShares(), fn ($kinds) => in_array('docker', $kinds, true)))));
    $old = array_column(array_filter((array) (($GLOBALS['rs']['state'] ?? null)['restores'] ?? []), 'is_array'), 'no_app', 'id');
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
            $r += isset($old[$r['id']]) ? ['no_app' => $old[$r['id']]] : [];
            continue;
        }
        $names = array_filter($dir === null ? [] : array_slice(@scandir($dir) ?: [], 0, 2000), fn ($n) => $n[0] !== '.' && !preg_match(RS_OWN_LEFTOVER, $n) && !storeroomName($n)
            && !preg_match('/[\x00-\x1f\x7f]/', $n) && !is_link("$dir/$n") && is_dir("$dir/$n"));
        // a share that lay on several pools can come out of Kopia as <pool>/<folder>: whose those are, their names don't say
        if ($r['kind'] === 'kopia' && array_filter($names, fn ($n) => isset($ctx['fs'][$n]) || preg_match('/^disk\d{1,3}$/D', $n))) {
            continue;
        }
        $live = array_filter(rsShareBases($share, $ctx), fn ($b) => !baseAsleep((string) $b, $ctx['asleep'] ?? []));
        foreach ($names as $n) {
            if (!isset($of["$share/$n"]) && rsDirHasEntries("$dir/$n")) {
                $r['no_app'][] = ['name' => $n, 'here' => (bool) array_filter($live, fn ($b) => rsDirHasEntries(($ctx['mnt'] ?? '/mnt') . "/$b/$share/$n"))];
            }
        }
    }
    unset($r);
    return $rows;
}
