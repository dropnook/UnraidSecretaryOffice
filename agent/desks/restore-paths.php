<?php
declare(strict_types=1);

/*
 * Mr. Restori's ways back for what no app or VM owns, and for what lies deep inside a Kopia snapshot (1.72; the restore
 * matrix of 2026-10, gaps 1, 3 and 5) — functions only, loaded by restore.php:
 *
 *   shares    every share (not only one an app binds whole): its local snapshots, its Kopia source, its units at a
 *             partner. Step 4's plan (rsPlanFilesFor) with the share itself as its owner — the whole share (what is
 *             there now put aside first, «Put back» puts it back) or entries at its top. A partner's unit is pulled
 *             with the existing pull (rsPlanPartner) and is then a moment of the share (rspRestored).
 *   Kopia     one file or folder of a snapshot instead of the whole source: browsed one directory per request
 *             (`kopia show <root object>/<path>`, a page's request in the agent's round like the snapshot list —
 *             never in the tick), restored into the Kopia container's restore folder and from there copied beside the
 *             original or swapped in with what is there put aside (rsPlanKopia with a path). Never `maintenance`,
 *             never a policy: only `snapshot list`, `show` and `snapshot restore`.
 *   packages  an app's or VM's package in a Kopia snapshot (its own source, or the backup place's share) is an earlier
 *             version too: fetched into the restore folder (rsPlanKopia, way «stage»), then rsVersionList() offers it
 *             like a local one (rsKopiaPackages), and the existing restore runs from there.
 */

const RS_KOPIA_LS_MAX = 500;            // entries of one directory a page is shown
const RS_KOPIA_VERSIONS_MAX = 40;       // Kopia snapshots offered as earlier versions of one package (per source)
const RS_SHARE_NAME = '/^[\w .-]{1,64}$/uD';

// ===================================================================== shares

/**
 * Every share that can come back, for his «Shares» tile: emhttp's shares, the ones the engine knows and the ones a
 * partner keeps — never the office's own share or the backup place (their packages come back as earlier versions of
 * each app and VM) — and $old, those the gone server had offsite (a new server, rsOffsite()). Per share what step 4 looks at (rsFolder of /mnt/user/<share>: its parts, their snapshots, its
 * protection), whether it is there, its Kopia source, its units at partners and who uses it.
 */
function rsSharesBack(array $state, array &$ctx, array $settings, array $engine, array $kopiaLast, array $old = []): array
{
    $names = [];
    foreach (array_keys((array) ($ctx['shares_ini'] ?? [])) as $n) {
        $names[(string) $n] = true;
    }
    if (!is_array($ctx['shares_ini'] ?? null)) {
        foreach (glob('/boot/config/shares/*.cfg') ?: [] as $f) {
            $names[basename($f, '.cfg')] = true;
        }
    }
    foreach (array_keys($settings) as $key) {
        if (str_starts_with((string) $key, 'share|')) {
            $names[substr((string) $key, 6)] = true;
        }
    }
    foreach ((array) ($state['partners'] ?? []) as $p) {
        foreach ((array) ($p['units'] ?? []) as $u) {
            if (str_starts_with((string) ($u['unit'] ?? ''), 'share:')) {
                $names[substr((string) $u['unit'], 6)] = true;
            }
        }
    }
    foreach ($old as $n) {
        $names[(string) $n] = true;
    }
    $place = rsPlaceShare($settings)['share'];
    unset($names[BACKUP_OFFICE_SHARE], $names[$place]);
    // who uses it: apps binding it whole or folders in it, VMs keeping their disks in it
    $users = [];
    foreach ((array) ($state['apps'] ?? []) as $a) {
        foreach (array_merge((array) $a['folders'], (array) ($a['shares'] ?? [])) as $f) {
            $users[(string) ($f['share'] ?? '')][(string) $a['name']] = !empty($f['whole']) ? 'whole' : ($users[(string) ($f['share'] ?? '')][(string) $a['name']] ?? 'folder');
        }
    }
    $vms = [];
    foreach ((array) ($state['vms'] ?? []) as $v) {
        foreach ((array) $v['folders'] as $f) {
            $vms[(string) $f['share']][] = (string) $v['name'];
        }
    }
    $out = [];
    $fills = officeOpenFills(rsData());
    foreach (array_keys($names) as $n) {
        $n = (string) $n;
        if (!preg_match(RS_SHARE_NAME, $n) || $n[0] === '.') {
            continue;
        }
        $mode = (string) backupSetting($settings, "share|$n", 'mode', 'off');
        $f = rsFolder("/mnt/user/$n", [], $ctx);
        $now = rsShareNow($n, $ctx);
        $out[] = [
            'name' => $n, 'path' => "/mnt/user/$n", 'state' => $now['state'], 'mode' => $mode, 'exclusive' => $now['exclusive'],
            'protection' => $f['protection'], 'protection_note' => $f['protection_note'],
            'exists' => $now['state'] !== 'missing', 'asleep' => $f['asleep'], 'places' => $f['places'],
            'snaps' => $f['snaps'], 'newest' => $f['newest'], 'oldest' => $f['oldest'],
            'kopia' => $engine['kopia'] && $mode === 'kopia' ? ['source' => $n, 'last' => $kopiaLast[$n] ?? null] : null,
            'at_partner' => rspChips((array) ($state['partners'] ?? []), [$n]),
            'pulled' => count(rspRestored("/mnt/user/$n")),
            'fill' => $fills[$n] ?? null,                  // a copy of all of it broke off: what is here isn't complete
            'whole_of' => array_values(array_map('strval', array_keys(array_filter($users[$n] ?? [], fn ($w) => $w === 'whole')))),
            'folders_of' => array_values(array_map('strval', array_keys(array_filter($users[$n] ?? [], fn ($w) => $w === 'folder')))),
            'vms' => array_values(array_unique($vms[$n] ?? [])),
            'old' => $now['state'] === 'missing' ? $now['old'] : null,
        ];
    }
    usort($out, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $out;
}

/**
 * The owner of a share's restore when no app or VM owns the path: the share itself — for /mnt/user/<share> and an entry
 * at its top, only a share of his «Shares» list (null otherwise)
 */
function rsShareOwner(array $state, string $path): ?array
{
    if (!preg_match('#^/mnt/user/([^/]+)(?:/([^/]+))?$#D', $path, $m)) {
        return null;
    }
    foreach ((array) ($state['shares_back'] ?? []) as $s) {
        if (($s['name'] ?? null) === $m[1]) {
            return ['kind' => 'share', 'name' => $m[1], 'id' => $m[1], 'vm_state' => null, 'nextcloud' => []];
        }
    }
    return null;
}

// ===================================================================== Kopia: one directory, one item

/** A path inside a Kopia source as the page sends it: relative, every part a name (no . or .., no control characters) */
function rsKopiaRel(mixed $v): string
{
    if (!is_string($v)) {
        throw new Problem('bad_request');
    }
    $p = trim($v, '/');
    if ($p === '') {
        return '';
    }
    if (strlen($p) > 2048 || preg_match('/[\x00-\x1f\x7f]/', $p)) {
        throw new Problem('unknown_target', ['target' => mb_substr($p, 0, 120)]);
    }
    foreach (explode('/', $p) as $part) {
        if ($part === '' || $part === '.' || $part === '..' || strlen($part) > RS_NAME_MAX) {
            throw new Problem('unknown_target', ['target' => mb_substr($p, 0, 120)]);
        }
    }
    return $p;
}

/** A Kopia call of a page's request or a plan (in the agent's round): through houseDocker() — tests name a stand-in */
function rsKopiaRun(array $k, int $uid, array $args, int $wait = 120): array
{
    // a backup target's context carries its --config-file and its own cache directory (rstCtx(); «main»: neither)
    $cmd = rsKopiaCmd((string) $k['container'], $uid, $args, (array) ($k['cfg'] ?? []), (array) ($k['env'] ?? []));
    [$exit, $out, $err] = houseDocker(array_slice($cmd, 1), $wait, $GLOBALS['rs']['docker'] ?? 'docker');
    if ($exit === 124 && houseDockerSilent()) {
        throw new Problem('docker_silent');
    }
    return [$exit, $out, $err];
}

/** The Kopia container ready to be asked, or the reason it isn't */
function rsKopiaReady(array $k): void
{
    if (!$k['container'] || !$k['running']) {
        throw new Problem($k['container'] ? 'restore_kopia_stopped' : 'restore_kopia_none', ['name' => (string) $k['container']]);
    }
    if (!$k['root']) {
        throw new Problem('restore_kopia_root');
    }
}

/** One snapshot of a source with its root object (`snapshot list --json`) — the id checked against Kopia's own list */
function rsKopiaSnap(array $k, int $uid, string $source, string $snapshot): array
{
    if (!preg_match('/^[0-9a-f]{16,64}$/D', $snapshot)) {
        throw new Problem('unknown_target', ['target' => $snapshot]);
    }
    [$exit, $out, $err] = rsKopiaRun($k, $uid, ['--no-progress', 'snapshot', 'list', rsKopiaSrc($k, $source), '--json'], 180);
    if ($exit !== 0) {
        throw new Problem('restore_kopia_list', ['detail' => mb_substr(trim($err), 0, 300)]);
    }
    foreach (drillKopiaParse($out) as $s) {
        if ($s['id'] === $snapshot && $s['obj'] !== null) {
            return $s;
        }
    }
    throw new Problem('unknown_target', ['target' => $snapshot]);
}

/**
 * The entries of one directory of a snapshot: `kopia show <root object>/<path>` (Kopia walks the path itself) — dirs
 * first, by name; a folder's size and file count from Kopia's summary. Null when Kopia has no such directory.
 *
 * @return ?list<array{name:string, type:string, bytes:?int, files:?int, time:?int}>
 */
function rsKopiaDir(array $k, int $uid, string $obj, string $rel): ?array
{
    [$exit, $json] = rsKopiaRun($k, $uid, ['show', $rel === '' ? $obj : "$obj/$rel"], 120);
    $d = $exit === 0 ? json_decode($json, true) : null;
    if (!is_array($d) || ($d['stream'] ?? '') !== 'kopia:directory' || !is_array($d['entries'] ?? null)) {
        return null;
    }
    $int = fn (mixed $v): ?int => is_int($v) ? $v : (is_string($v) && ctype_digit($v) ? (int) $v : null);
    $out = [];
    foreach ($d['entries'] as $e) {
        // only in Kopia's shape: a name (no / . ..), a file or a folder (a link or a device stays where it is)
        if (!is_array($e) || !is_string($e['name'] ?? null) || !in_array($e['type'] ?? '', ['d', 'f'], true) || $e['name'] === ''
            || str_contains($e['name'], '/') || in_array($e['name'], ['.', '..'], true) || preg_match('/[\x00-\x1f\x7f]/', $e['name'])) {
            continue;
        }
        $summ = is_array($e['summ'] ?? null) ? $e['summ'] : [];
        $t = is_string($e['mtime'] ?? null) ? strtotime($e['mtime']) : false;
        $out[] = ['name' => $e['name'], 'type' => $e['type'], 'bytes' => $e['type'] === 'd' ? $int($summ['size'] ?? null) : $int($e['size'] ?? null),
                  'files' => $e['type'] === 'd' ? $int($summ['files'] ?? null) : null, 'time' => $t ?: null];
    }
    usort($out, fn ($a, $b) => [$a['type'] !== 'd', mb_strtolower($a['name'])] <=> [$b['type'] !== 'd', mb_strtolower($b['name'])]);
    return $out;
}

/**
 * A share the engine mounted split over its parts (<root>/<share>/<pool or disk>/…, backup.sh: a share whose parts
 * were snapshotted apart): every entry at the snapshot's top is a folder named after one of the share's pools or disks
 */
function rsKopiaSplit(?array $top, string $share, array &$ctx): bool
{
    if (!$top) {
        return false;
    }
    $bases = array_map('strval', rsShareBases($share, $ctx));
    foreach ($top as $e) {
        if ($e['type'] !== 'd' || !in_array($e['name'], $bases, true)) {
            return false;
        }
    }
    return count($bases) > 1 || count($top) > 1;
}

/**
 * How the engine put a Kopia source together, from its snapshot's tags (engine 2.80, review M4): a share's `uso-layout`
 * single | overlay | live — not split — or split, its parts then in `uso-parts` (<share>/<base>/… in the source); an
 * app's or VM's own source names in `uso-split` the shares whose part sits there as <share>/<base>/…, and since 2.81
 * carries `uso-layout` (own) in any case — with it and no `uso-split` none is split, for sure. Null without them (an
 * older engine's or Kopia's snapshot, a 2.80 own source with no share split): read as before — a share's split guessed
 * from the folder names at its top (rsKopiaSplit, rsKopiaSplitLike), an own source's by the drill.
 *
 * @return ?array{split: bool, parts: list<string>, shares: list<string>}
 */
function rsKopiaLayout(array $tags, string $source): ?array
{
    $list = fn (string $key, string $re) => array_values(array_filter(explode('|', is_string($tags[$key] ?? null) ? $tags[$key] : ''),
        fn ($x) => preg_match($re, $x) && !in_array($x, ['.', '..'], true)));
    if ($source !== '' && $source[0] === '.') {
        $shares = $list('tag:uso-split', RS_SHARE_NAME);
        return $shares || is_string($tags['tag:uso-layout'] ?? null) ? ['split' => false, 'parts' => [], 'shares' => $shares] : null;
    }
    $how = $tags['tag:uso-layout'] ?? null;
    if (!in_array($how, ['single', 'overlay', 'split', 'live'], true)) {
        return null;
    }
    return ['split' => $how === 'split', 'parts' => $how === 'split' ? $list('tag:uso-parts', '/^[A-Za-z0-9_.-]{1,64}$/D') : [], 'shares' => []];
}

/**
 * Where a path of a Kopia source lies on the server: a share's source holds the share (<share>/<path>; split: the part's
 * name first), an app's or VM's own source <share>/<path> (a share in $splitShares, its `uso-split` tag:
 * <share>/<base>/<path>). Null for what is only staged — the office's own share and the backup place (packages: they
 * come back as earlier versions), a path at the top of an own source, a share's part; of a backup target's source also
 * its backup place, its flash and whatever does not come from a root in the office's shape.
 */
function rsKopiaLive(string $source, string $rel, bool $split, array $settings, ?array $k = null, array $splitShares = []): ?string
{
    $parts = $rel === '' ? [] : explode('/', $rel);
    if (array_intersect($parts, ['', '.', '..'])) {
        return null;
    }
    // a backup target's source (2.0.0; review piece 3, S9): what it is decides, never its last path part alone - a
    // backup place and a flash are staged only, a share or an own source only from a root in the office's shape (one
    // level, /<root>/<share>), a share never one with a leading dot (that would read as an own source)
    $row = $k['row'] ?? null;
    if (is_array($row) && (in_array($row['kind'] ?? '', ['place', 'flash'], true) || !preg_match('#^/[^/]+$#D', (string) ($row['root'] ?? ''))
        || (($row['kind'] ?? '') === 'share') === ($source[0] === '.'))) {
        return null;
    }
    if ($source[0] === '.') {
        if (count($parts) < 2) {
            return null;
        }
        $share = array_shift($parts);
        if (in_array($share, $splitShares, true)) {
            array_shift($parts);
            if (!$parts) {
                return null;
            }
        }
    } else {
        $share = $source;
        if ($split) {
            array_shift($parts);
        }
        if (!$parts) {
            return null;
        }
    }
    if (in_array($share, [BACKUP_OFFICE_SHARE, rsPlaceShare($settings)['share']], true) || !preg_match(RS_SHARE_NAME, $share) || $share[0] === '.') {
        return null;
    }
    $live = "/mnt/user/$share/" . implode('/', $parts);
    // the office's own folders (its data folder, the engine's, Kopia's restore folder) — at, inside or above: only staged
    // (review 1.72.0, H4: a swap put the data folder aside in the middle of the restore)
    return rsGuardHit($live, rsGuardPaths($k['restore']['source'] ?? null)) === null ? $live : null;
}

/**
 * «Browse…» in a Kopia snapshot: one directory per request (a page's request, never the tick), its entries with sizes,
 * and where it lies on the server (the page offers «Restore…» beside each entry)
 */
function rsKopiaLs(array $r): array
{
    $snapshot = textField($r, 'snapshot');
    $rel = rsKopiaRel($r['path'] ?? '');
    $state = $GLOBALS['rs']['state'] ?? rsScan();
    [$k, $source] = rsKopiaAsk($state, $r);
    return rstWith($k, fn () => rsKopiaLsIn($state, $k, $source, $snapshot, $rel));
}

/** rsKopiaLs() with whom to ask settled ($k: «main», or a backup target held open for the look) */
function rsKopiaLsIn(array $state, array $k, string $source, string $snapshot, string $rel): array
{
    rsKopiaReady($k);
    $uid = rsKopiaUid($k['container'], $k['cfg_file'] ?? null);
    $snap = rsKopiaSnap($k, $uid, $source, $snapshot);
    $entries = rsKopiaDir($k, $uid, (string) $snap['obj'], $rel);
    if ($entries === null) {
        throw new Problem('restore_kopia_not_in', ['path' => $rel]);
    }
    $settings = $GLOBALS['rs']['settings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $layout = rsKopiaLayout($snap['tags'] ?? [], $source);
    $split = $layout['split'] ?? false;
    if ($source[0] !== '.' && $layout === null) {
        $ctx = $GLOBALS['rs']['ctx'] ?? rsContext($settings);
        $split = rsKopiaSplit($rel === '' ? $entries : rsKopiaDir($k, $uid, (string) $snap['obj'], ''), $source, $ctx);
    }
    $shares = $layout['shares'] ?? [];
    $more = max(0, count($entries) - RS_KOPIA_LS_MAX);
    return ['ok' => true, 'source' => $source, 'snapshot' => $snapshot, 'path' => $rel, 'time' => $snap['time'], 'split' => $split,
            'live' => $rel === '' ? null : rsKopiaLive($source, $rel, $split, $settings, $k, $shares),
            'entries' => array_map(fn ($e) => $e + ['live' => rsKopiaLive($source, $rel === '' ? $e['name'] : "$rel/{$e['name']}", $split, $settings, $k, $shares) !== null],
                array_slice($entries, 0, RS_KOPIA_LS_MAX)), 'more' => $more];
}

/**
 * Step 6 for one file or folder of a snapshot ($path inside the source): Kopia restores just it into a folder of its own
 * in the restore folder (<folder>/<source>-<time>/<name>); from there it is copied next to the original («copy», as
 * <name>.restored-<time>) or swapped in («swap»: copied beside first, then what uses it stops, what is there goes aside
 * as <name>.aside-<time> and the copy takes its place) — or it stays there («stage»: what is only staged, a package).
 * Never on a sleeping disk unasked: the path goes through /mnt/user, which may touch every part of its share.
 */
function rsPlanKopiaPath(array $r, string $stamp, array $state, string $source, string $snapshot, string $rel, ?array $k = null): array
{
    $k ??= $state['kopia'];
    $of = rstPlanTarget($k);
    $mode = in_array($r['mode'] ?? '', ['copy', 'swap', 'stage'], true) ? (string) $r['mode'] : '';
    $wake = array_key_exists('wake', $r) && boolField($r, 'wake');        // read, never cast: "false" never wakes a disk
    $plan = rsPlanBase('kopia', ltrim($source, '.') . '/' . $rel, ['source' => $source, 'snapshot' => $snapshot, 'path' => $rel, 'mode' => $mode, 'wake' => $wake, 'live' => null] + $of);
    if (!$k['restore']) {
        $plan['blockers'][] = ['key' => 'restore_kopia_no_mapping', 'params' => ['name' => (string) $k['container']]];
        return $plan;
    }
    rsKopiaReady($k);
    $uid = rsKopiaUid($k['container'], $k['cfg_file'] ?? null);
    if (houseDockerSilent()) {
        throw new Problem('docker_silent');            // never a plan as root because Docker didn't say Kopia's user
    }
    $snap = rsKopiaSnap($k, $uid, $source, $snapshot);
    $parent = str_contains($rel, '/') ? substr($rel, 0, strrpos($rel, '/')) : '';
    $leaf = basename($rel);
    $entry = array_values(array_filter(rsKopiaDir($k, $uid, (string) $snap['obj'], $parent) ?? [], fn ($e) => $e['name'] === $leaf))[0] ?? null;
    $plan['source'] = ['path' => "{$k['root']}/$source/$rel", 'time' => $snap['time'], 'bytes' => $entry['bytes'] ?? null, 'files' => $entry['files'] ?? null,
                       'incomplete' => $snap['incomplete']];
    if (!$entry) {
        $plan['blockers'][] = ['key' => 'restore_kopia_not_in', 'params' => ['path' => $rel]];
        return $plan;
    }
    $settings = $GLOBALS['rs']['settings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');     // tests: their own
    $ctx = $GLOBALS['rs']['ctx'] ?? rsContext($settings);
    // split or not: the snapshot says so (engine 2.80, its tags). An older one's is read from the folder names at its
    // top, compared with today's pools and disks — a guess (review 1.72.0, M4): then never swapped in, only copied beside
    $layout = rsKopiaLayout($snap['tags'] ?? [], $source);
    $top = $source[0] !== '.' && $layout === null ? rsKopiaDir($k, $uid, (string) $snap['obj'], '') : null;
    $split = $layout !== null ? $layout['split'] : $top !== null && rsKopiaSplit($top, $source, $ctx);
    $guess = $layout === null && ($split || ($top !== null && rsKopiaSplitLike($top, $ctx)));
    $live = rsKopiaLive($source, $rel, $split, $settings, $k, $layout['shares'] ?? []);
    $file = $entry['type'] === 'f';
    if ($live === null) {
        $mode = 'stage';
    }

    // into the restore folder first: a folder of its own, made here for Kopia's user (a file needs its folder there)
    $name = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', ltrim($source, '.')), '_.') ?: 'restore';
    $dirHost = rtrim($k['restore']['source'], '/') . "/$name-$stamp";
    $dirDest = rtrim($k['restore']['dest'], '/') . "/$name-$stamp";
    $host = "$dirHost/$leaf";
    if (!rsCleanPath($host) || !rsCleanPath("$dirDest/$leaf")) {
        throw new Problem('unknown_target', ['target' => $host]);
    }
    if (file_exists($dirHost) || is_link($dirHost)) {
        $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $dirHost]];
    }
    $bytes = (int) ($entry['bytes'] ?? 0);
    $stageFree = @disk_free_space($k['restore']['source']);
    $stageFree = $stageFree === false ? null : (int) $stageFree;
    if ($bytes && $stageFree !== null && $bytes > $stageFree * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $bytes, 'free' => $stageFree]];
    }
    $steps = [['do' => 'kopia', 'container' => $k['container'], 'uid' => $uid, 'snapshot' => $snapshot, 'from' => "{$snap['obj']}/$rel",
               'dest' => "$dirDest/$leaf", 'host' => $host, 'make' => $dirHost, 'source' => "{$k['root']}/$source", 'path' => $rel] + ($file ? ['file' => true] : []) + rstStepTarget($k)];
    $plan['sizes'] = ['need' => $bytes ?: null, 'free' => $stageFree, 'measuring' => false, 'what' => 'kopia'];
    $plan['notes'][] = ['key' => 'note.kopia_path', 'params' => ['path' => $rel, 'when' => $snap['time']]];
    $plan['options'] = ['way' => $live === null ? ['stage'] : ($guess ? ['copy', 'stage'] : ['copy', 'swap', 'stage']), 'live' => $live, 'kind' => $file ? 'file' : 'dir',
                        'nothing_live' => false, 'asleep' => [], 'woken' => [], 'split' => $split, 'split_guess' => $guess];
    if ($live === null) {
        $plan['target']['mode'] = 'stage';
        $plan['method'] = 'stage';
        $plan['steps'] = $steps;
        $plan['after'][] = ['key' => 'after.kopia_stage', 'params' => ['path' => $host]];
        return $plan;
    }
    $plan['target']['live'] = $live;

    // where it goes: the share must be there (Unraid makes it), its parts awake (or woken, asked for). $live names it as
    // the page does (/mnt/user/…), $T is where it is reached (the same, unless tests name another root)
    $sp = rsSharePath($live, $ctx);
    [$share] = $sp;
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $T = $user . substr($live, strlen('/mnt/user'));
    $within = "$user/$share";
    $now = rsShareNow($share, $ctx);
    if ($now['state'] === 'missing') {
        $plan['blockers'][] = ['key' => 'restore_share_missing', 'params' => ['share' => $share]];
        $plan['share_now'] = $now;
        return $plan;
    }
    $sleeping = array_values(array_filter(array_map('strval', rsShareBases($share, $ctx)), fn ($b) => baseAsleep($b, $ctx['asleep'] ?? [])));
    $woke = null;
    if ($wake && $sleeping) {
        $woke = rsWake($sleeping, $ctx);
        $sleeping = array_values(array_filter($sleeping, fn ($b) => baseAsleep($b, $ctx['asleep'] ?? [])));
        if ($woke['woken'] && array_filter($woke['woken'], fn ($b) => ($ctx['fs'][$b] ?? '') === 'zfs')) {
            rsContextZfs($ctx, array_values(array_filter($woke['woken'], fn ($b) => ($ctx['fs'][$b] ?? '') === 'zfs')));
        }
    }
    $plan['woke'] = $woke;
    $plan['options']['asleep'] = $sleeping;
    $plan['options']['woken'] = $woke['woken'] ?? [];
    if ($sleeping && $mode !== 'stage') {
        // through /mnt/user shfs looks on every disk of the share: never on a sleeping one unasked
        $plan['blockers'][] = ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $sleeping)]];
    }
    $places = $sleeping ? [] : rsLocate($live, $ctx);
    clearstatcache();
    // never through a link on the way into the share (review 1.72.0, H2: a folder made a link to /boot/config, and root
    // wrote there) — looked at again by every step that writes (rsDoCopy, rsDoAside, rsDoMove: `within`)
    $link = $sleeping ? null : rsLinkOnWay($T, $within);
    if ($link !== null) {
        $plan['blockers'][] = ['key' => 'restore_path_link', 'params' => ['path' => $live, 'link' => '/mnt/user' . substr($link, strlen($user))]];
    }
    $there = !$sleeping && (file_exists($T) || is_link($T));
    $content = $there && (!is_dir($T) || is_link($T) || rsDirHasEntries($T));
    $plan['options']['nothing_live'] = !$content && !$sleeping;
    if ($mode === '') {
        $mode = $sleeping || $guess ? 'copy' : ($content ? 'copy' : 'swap');
    }
    if ($mode === 'swap' && $guess) {
        $plan['blockers'][] = ['key' => 'restore_kopia_split_guess', 'params' => ['path' => $rel, 'share' => $share]];
    }
    $plan['target']['mode'] = $mode;
    $plan['method'] = $mode;
    if ($mode === 'stage') {
        $plan['steps'] = $steps;
        $plan['after'][] = ['key' => 'after.kopia_stage', 'params' => ['path' => $host]];
        return $plan;
    }
    $to = rsBeside($T, "restored-$stamp");
    $asideP = rsBeside($T, "aside-$stamp");
    if (file_exists($to) || is_link($to)) {
        $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $to]];
    }
    $steps[] = ['do' => 'copy', 'from' => $host, 'sources' => [$host], 'to' => $to, 'within' => $within] + ($file ? ['file' => true] : []);
    // the room where Unraid puts it — and it lands twice: in the restore folder, then on the share
    $space = rsShareSpace($share, $ctx);
    if (($odd = rsZfsName($share, $space, $ctx)) !== null) {
        $plan['blockers'][] = $odd;
    }
    $plan['sizes']['free'] = $space['free'];
    $plan['sizes']['stage_free'] = $stageFree;
    if ($bytes && $space['free'] !== null && $bytes > $space['free'] * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $bytes, 'free' => $space['free']]];
    }
    $plan['notes'][] = ['key' => $space['secondary'] !== null ? 'note.files_place2' : 'note.files_place',
                        'params' => ['path' => "/mnt/user/$share", 'primary' => $space['primary'], 'secondary' => (string) $space['secondary']]];
    $plan['notes'][] = ['key' => 'note.kopia_twice', 'params' => ['path' => $dirHost]];
    if ($mode === 'copy') {
        $plan['steps'] = $steps;
        if (!$file) {
            $plan['notes'][] = ['key' => 'note.files_copy', 'params' => []];     // a file: the way's own hint says it
        }
        $plan['after'][] = ['key' => 'after.files_copy', 'params' => ['path' => $to]];
        $plan['after'][] = ['key' => 'after.kopia_left', 'params' => ['path' => $dirHost]];
        return $plan;
    }

    // swap: what is there goes aside (a folder that is a dataset of its own, or holds one, stays — step 4 does those)
    foreach ($places as $p) {
        if ($p['own_dataset']) {
            $plan['blockers'][] = ['key' => 'restore_kopia_swap_dataset', 'params' => ['dataset' => (string) $p['dataset'], 'share' => $share]];
        } elseif ($p['inner']) {
            $plan['blockers'][] = ['key' => 'restore_swap_inner', 'params' => ['list' => implode(', ', $p['inner'])]];
        }
    }
    $paths = array_merge([$T], array_map(fn ($p) => (string) $p['live'], $places));
    $vms = rsVmsUsing($paths);
    foreach ($vms as $v) {
        if ($v['state'] !== 'shut off') {
            $plan['blockers'][] = ['key' => 'restore_vm_uses', 'params' => ['name' => $v['name'], 'state' => $v['state'], 'path' => $v['path']]];
        }
    }
    $open = $there ? array_values(array_unique(array_merge([$T], array_map(fn ($p) => (string) $p['live'], array_filter($places, fn ($p) => $p['exists']))))) : [];
    $holders = $open ? rsOpenHolders($open) : [];
    if ($holders) {
        $plan['blockers'][] = ['key' => 'restore_in_use', 'params' => ['names' => implode(', ', $holders), 'path' => $live]];
    }
    foreach (rsLoopHolders($paths) as $h) {
        $plan['blockers'][] = rsLoopBlocker($h);          // docker.img, libvirt.img, an attached image (review 1.72.0, M3)
    }
    [$users, $parents] = rsUsers($paths, []);
    if ($vms) {
        $steps[] = ['do' => 'vms_off', 'paths' => $paths, 'names' => array_column($vms, 'name')];
    }
    if ($open) {
        $steps[] = ['do' => 'not_open', 'paths' => $open];
    }
    if ($users) {
        $steps[] = ['do' => 'stop', 'containers' => $users];
    }
    if ($there) {
        $steps[] = ['do' => 'aside', 'path' => $T, 'to' => $asideP, 'within' => $within];
        $plan['aside'][] = ['what' => $content ? ($file ? 'file' : 'folder') : 'empty', 'from' => $T, 'to' => $asideP];
    }
    $steps[] = ['do' => 'move', 'from' => $to, 'to' => $T, 'within' => $within];
    if ($users) {
        $steps[] = ['do' => 'start', 'containers' => $users, 'only_stopped' => true];
        $plan['putback_pre'] = [['do' => 'stop', 'containers' => $users]];
        $plan['putback_post'] = [['do' => 'start', 'containers' => $users, 'only_stopped' => true]];
    }
    if ($parents) {
        $plan['notes'][] = ['key' => 'note.files_parents', 'params' => ['names' => implode(', ', $parents)]];
    }
    $plan['notes'][] = ['key' => $content ? 'note.files_swap' : 'note.files_place_in', 'params' => ['aside' => '']];
    $plan['stops'] = $users;
    $plan['downtime'] = $users ? 20 : 0;
    $plan['after'][] = $content ? ['key' => 'after.files_swap', 'params' => ['aside' => $asideP]] : ['key' => 'after.files_place', 'params' => ['path' => $T]];
    $plan['after'][] = ['key' => 'after.kopia_left', 'params' => ['path' => $dirHost]];
    $plan['steps'] = $steps;
    return $plan;
}

// ===================================================================== the backup place

/**
 * Which share holds the backup place, from his engine's data folder: the shared rule (lib/backupscript.php
 * backupPlaceShare() — the settings, else where the last runs wrote their packages, else the office's share; never set up:
 * the office's share when packages lie there)
 *
 * @return array{share: string, from: string}  from: settings | last_run | office_share | packages
 */
function rsPlaceShare(array $settings): array
{
    return backupPlaceShare($settings, rsUbData());
}

// ===================================================================== packages from Kopia

/**
 * Where a package lies inside a Kopia source: an app's or VM's own source holds the backup place as <share>/<folder>/…,
 * the backup place's share as <folder>/… — then apps|vms/<id>; where the engine mounted that share split over its pools
 * and disks, $part (one of them) comes first: <part>/<folder>/… or <share>/<part>/<folder>/…. Null when the backup place
 * isn't in a share.
 */
function rsKopiaPackageRel(string $source, string $placeBase, string $kind, string $id, string $part = ''): ?string
{
    if (!preg_match('#^/mnt/user/([^/]+)/(.+)$#D', rtrim($placeBase, '/'), $m)) {
        return null;
    }
    $part = $part === '' ? '' : "$part/";
    return ($source[0] === '.' ? "$m[1]/$part" : $part) . "$m[2]/{$kind}s/$id";
}

/**
 * Whether a snapshot of $source holds the backup place's share split over its parts — its tags say so (engine 2.80,
 * rsKopiaLayout(): the share's own source `uso-layout` split, an own source the share in `uso-split`); the parts then
 * as the share's tag names them ($parts; an own source's: null — they are the folders under <share> in the snapshot).
 * Untagged: not split, as up to 2.79 — a guess.
 */
function rsKopiaPackageSplit(string $source, string $placeBase, array $tags, ?array &$parts = null): bool
{
    $parts = null;
    $layout = rsKopiaLayout($tags, $source);
    if (!$layout || !preg_match('#^/mnt/user/([^/]+)/#', rtrim($placeBase, '/') . '/', $m)) {
        return false;
    }
    if ($source[0] === '.') {
        return in_array($m[1], $layout['shares'], true);
    }
    $parts = $layout['parts'];
    return $source === $m[1] && $layout['split'];
}

/**
 * A package's path in one Kopia snapshot ($snap: rsKopiaParse()'s, with its root object): not split or untagged — the
 * one path (rsKopiaPackageRel()); split — the part that holds it, looked up in Kopia: the part found for the snapshot
 * before first ($hint), one with the package's manifest.json before one with only its folder (a package the mover was
 * moving). Null: the place isn't in a share, or no part of that snapshot holds it.
 */
function rsKopiaPackageIn(array $k, int $uid, array $snap, string $source, string $placeBase, string $kind, string $id, string &$hint = ''): ?string
{
    if (!rsKopiaPackageSplit($source, $placeBase, is_array($snap['tags'] ?? null) ? $snap['tags'] : [], $parts)) {
        return rsKopiaPackageRel($source, $placeBase, $kind, $id);
    }
    if ($parts === null) {
        $share = (string) strtok(substr(rtrim($placeBase, '/'), strlen('/mnt/user/')), '/');
        $parts = array_column(array_filter(rsKopiaDir($k, $uid, (string) $snap['obj'], $share) ?? [], fn ($e) => $e['type'] === 'd'), 'name');
    }
    usort($parts, fn ($a, $b) => ($b === $hint) <=> ($a === $hint));
    $found = null;
    foreach ($parts as $part) {
        $rel = rsKopiaPackageRel($source, $placeBase, $kind, $id, (string) $part);
        $entries = $rel !== null ? rsKopiaDir($k, $uid, (string) $snap['obj'], $rel) : null;
        if ($entries === null) {
            continue;
        }
        if (in_array('manifest.json', array_column(array_filter($entries, fn ($e) => $e['type'] === 'f'), 'name'), true)) {
            $hint = (string) $part;
            return $rel;
        }
        $found ??= [$rel, (string) $part];
    }
    if ($found) {
        $hint = $found[1];
    }
    return $found[0] ?? null;
}

/**
 * Earlier versions of a package that Kopia keeps (the page asks when «Earlier versions» opens; Kopia answers in seconds):
 * per source holding it (its own, or the backup place's share) the snapshots, newest first — each fetched with
 * rsPlanKopiaPath() (way «stage») before it can come back. What was fetched is in rsVersionList() already.
 */
function rsVersionsKopia(string $kind, string $id): array
{
    if (!in_array($kind, ['app', 'vm'], true)) {
        throw new Problem('unknown_target', ['target' => $kind]);
    }
    $state = $GLOBALS['rs']['state'] ?? rsScan();
    $item = array_values(array_filter((array) ($state[$kind . 's'] ?? []), fn ($x) => ($x['id'] ?? null) === $id))[0] ?? null;
    if (!$item) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    $k = $state['kopia'];
    $sources = array_values(array_filter((array) ($item['kopia'] ?? []), fn ($s) => in_array($s['covers'] ?? '', ['all', 'some', 'package'], true)
        && in_array($s['source'], rsKopiaSources($state) ?: [], true)));
    $place = backupDumpsPath((string) ($state['place']['share'] ?? '')) ?? '';
    if (!$sources || !$k['enabled']) {
        return ['ok' => true, 'kind' => $kind, 'id' => $id, 'versions' => []];
    }
    rsKopiaReady($k);
    $uid = rsKopiaUid($k['container']);
    $out = [];
    foreach ($sources as $s) {
        if (rsKopiaPackageRel((string) $s['source'], $place, $kind, $id) === null) {
            continue;
        }
        [$exit, $json, $err] = rsKopiaRun($k, $uid, ['--no-progress', 'snapshot', 'list', "{$k['root']}/{$s['source']}", '--json'], 180);
        if ($exit !== 0) {
            throw new Problem('restore_kopia_list', ['detail' => mb_substr(trim($err), 0, 300)]);
        }
        $seen = [];
        $hint = '';
        foreach (drillKopiaParse($json) as $x) {
            if ($x['obj'] === null || isset($seen[$x['obj']]) || $x['incomplete'] !== '') {
                continue;                                   // the same root twice (nothing changed): once
            }
            $seen[$x['obj']] = true;
            // where the package lies in it: the snapshot's tags say whether the place's share was split (engine 2.80)
            $rel = rsKopiaPackageIn($k, $uid, $x, (string) $s['source'], $place, $kind, $id, $hint);
            if ($rel === null) {
                continue;                                   // split, and no part of it holds the package
            }
            $out[] = ['source' => (string) $s['source'], 'snapshot' => $x['id'], 'path' => $rel, 'time' => $x['time'], 'run' => $x['run'],
                      'run_time' => $x['run'] !== null ? rsRunTime($x['run']) : null, 'own' => !empty($s['own'])];
            if (count($seen) >= RS_KOPIA_VERSIONS_MAX) {
                break;
            }
        }
    }
    usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);
    return ['ok' => true, 'kind' => $kind, 'id' => $id, 'versions' => $out];
}

/**
 * The packages Kopia brought back (his finished Kopia restores): a package fetched alone (way «stage»), or one inside a
 * whole source restored — each a snapshot of rsVersionList()'s shape, marked kopia, its folder in the restore folder
 *
 * @return list<array{id:string, time:int, path:string, kopia:bool}>
 */
function rsKopiaPackages(string $kind, string $id, string $placeBase): array
{
    $out = [];
    foreach (rsJournals() as $r) {
        if ($r['kind'] !== 'kopia' || !in_array($r['result'], ['ok', 'warnings'], true)) {
            continue;
        }
        $j = rsJournal($r['id']);
        $host = (string) ($j['steps'][0]['host'] ?? '');
        $source = (string) ($r['target']['source'] ?? '');
        $rel = (string) ($r['target']['path'] ?? '');
        if ($host === '' || !rsCleanPath($host) || $source === '') {
            continue;
        }
        $want = rsKopiaPackageRel($source, $placeBase, $kind, $id);
        if ($want === null) {
            continue;
        }
        // the package as up to 2.79, or under one of the share's parts where the engine mounted it split (engine 2.80 — the
        // journal keeps no tags: the part the path names, or for a whole source the folders where the parts would be)
        $at = $source[0] === '.' ? 1 : 0;
        $parts = $rel !== '' ? [explode('/', $rel)[$at] ?? '']
            : array_values(array_filter(@scandir($at ? "$host/" . strtok($want, '/') : $host) ?: [], fn ($n) => !in_array($n, ['.', '..'], true)));
        $wants = [$want];
        foreach ($parts as $p) {
            $w = $p !== '' ? rsKopiaPackageRel($source, $placeBase, $kind, $id, $p) : null;
            if ($w !== null) {
                $wants[] = $w;
            }
        }
        foreach ($wants as $w) {
            // a whole source: the package inside it; one path: that path is the package (or holds it)
            $dir = $rel === '' ? "$host/$w" : ($rel === $w ? $host : (under($w, $rel) ? $host . substr($w, strlen($rel)) : null));
            if ($dir !== null && is_file("$dir/manifest.json")) {
                $time = (int) (readJson(rsDir($r['id']) . '/plan.json')['source']['time'] ?? 0) ?: (int) $r['finished'];
                $out[] = ['id' => 'kopia:' . $r['id'], 'name' => 'Kopia', 'time' => $time, 'path' => $dir, 'kopia' => true];
                break;
            }
        }
    }
    return $out;
}

// ===================================================================== safety (the code review of 1.72.0)

/**
 * A link on the way to $path below the share's top $within (/mnt/user/<share> as he reaches it): the first folder of the
 * way that is a link, or null. The top itself may be one only as an exclusive share's own link to its pool
 * (officeUnraidPath()); $path itself isn't looked at — what goes aside moves as it is (a link as the link), and where he
 * writes must be free (rsFreePlace()). A folder of the way not there yet ends the look: he makes those (rsMkdirsLike()).
 * Review 1.72.0, H2: a folder of the share made a link to /boot/config, and a Kopia path restored as root wrote there.
 */
function rsLinkOnWay(string $path, string $within): ?string
{
    $within = rtrim($within, '/');
    if (!under($path, $within)) {
        return $path;                       // not inside the share at all: never written to through `within`
    }
    clearstatcache();
    if (is_link($within) && officeUnraidPath($within, dirname($within, 2)) === $within) {
        return $within;
    }
    $parts = $path === $within ? [] : explode('/', substr($path, strlen($within) + 1));
    array_pop($parts);
    $cur = $within;
    foreach ($parts as $p) {
        $cur .= "/$p";
        $st = @lstat($cur);
        if ($st === false) {
            return null;
        }
        if (($st['mode'] & 0170000) === 0120000) {
            return $cur;
        }
    }
    return null;
}

/**
 * The step's paths checked once more right before it writes (`within`: the share's top the plan looked from) — the
 * first link on the way, or null. Steps without `within` (an app's files, the flash, libvirt) are left as they were.
 */
function rsStepLink(array $s, array $paths): ?string
{
    $within = $s['within'] ?? null;
    if (!is_string($within) || $within === '') {
        return null;
    }
    foreach ($paths as $p) {
        $l = is_string($p) && $p !== '' ? rsLinkOnWay($p, $within) : null;
        if ($l !== null) {
            return $l;
        }
    }
    return null;
}

/** A step's undo carries its `within` along: «Put back» looks at the way again too */
function rsWithinUndo(array $undo, array $s): array
{
    return isset($s['within']) ? array_map(fn ($u) => is_array($u) ? $u + ['within' => $s['within']] : $u, $undo) : $undo;
}

/** A path compared with the office's own folders: /mnt/<pool, disk or user>/<share>/… as the share's, anything else as it is */
function rsGuardKey(string $p): string
{
    $p = rtrim($p, '/');
    $k = rsShareKey($p);
    return $k !== null ? "share:$k" : $p;
}

/**
 * The office's own folders a restore never puts aside, replaces or writes into (review 1.72.0, H4): its data folder (the
 * restore's own journal and log lie there, every desk's state), the engine's, Kopia's restore folder (what was staged
 * there is the source). Key (rsGuardKey(), the path and where it really leads) => the path as named.
 *
 * @return array<string, string>
 */
function rsGuardPaths(?string $kopiaRestore = null): array
{
    static $memo = [];                      // a browse asks for every entry of a folder: looked up once a minute per set of folders
    $list = [DATA_DIR, BACKUP_DATA_DIR, dirname(rsData()), rsUbData(), $kopiaRestore];
    $memoKey = intdiv(time(), 60) . "\0" . implode("\0", array_map('strval', $list));
    if (isset($memo[$memoKey])) {
        return $memo[$memoKey];
    }
    if (count($memo) > 16) {
        $memo = [];
    }
    $out = [];
    foreach ($list as $p) {
        if (!is_string($p) || !str_starts_with($p, '/') || rtrim($p, '/') === '') {
            continue;
        }
        $p = rtrim($p, '/');
        $out[rsGuardKey($p)] ??= $p;
        $real = $p === $kopiaRestore ? false : @realpath($p);        // the data folders are awake; Kopia's maybe not: named only
        if (is_string($real)) {
            $out[rsGuardKey($real)] ??= $p;
        }
    }
    return $memo[$memoKey] = $out;
}

/** The office's folder a target is at, inside or above (rsGuardPaths()), or null */
function rsGuardHit(string $target, array $guard): ?string
{
    $t = rsGuardKey($target);
    foreach ($guard as $key => $named) {
        if (under($t, (string) $key) || under((string) $key, $t)) {
            return $named;
        }
    }
    return null;
}

/**
 * Looks like a share split over its parts, but not over today's (review 1.72.0, M4): every entry at the snapshot's top
 * is a folder named after one of this server's pools or disks — a share that moved, or a plain share whose folders are
 * named like them. Either way where it lies is a guess.
 */
function rsKopiaSplitLike(?array $top, array $ctx): bool
{
    if (!$top) {
        return false;
    }
    $bases = array_map('strval', array_merge(array_keys((array) ($ctx['fs'] ?? [])), array_keys((array) ($ctx['disks'] ?? []))));
    foreach ($top as $e) {
        if (($e['type'] ?? '') !== 'd' || !in_array((string) $e['name'], $bases, true)) {
            return false;
        }
    }
    return true;
}

/**
 * What runs from a file or folder at or inside these paths, where no open file shows it (review 1.72.0, M3): an image
 * attached as a loop device (docker.img, libvirt.img, one of the user's), Docker's folder while Docker runs. Swapped
 * under them, what they write lands in what he put aside, and the image he restored only counts after a reboot.
 *
 * @return list<array{what: string, path: string, loop: string}>  what: docker | vms | loop
 */
function rsLoopHolders(array $paths): array
{
    $paths = array_values(array_filter(array_map(fn ($p) => rtrim((string) $p, '/'), $paths), fn ($p) => str_starts_with($p, '/') && strlen($p) > 1));
    if (!$paths) {
        return [];
    }
    $keys = array_map('rsGuardKey', $paths);
    $hit = function (string $file, bool $both) use ($keys): bool {
        $f = rsGuardKey($file);
        foreach ($keys as $k) {
            if (under($f, $k) || ($both && under($k, $f))) {
                return true;
            }
        }
        return false;
    };
    $docker = rtrim((string) (readCfg($GLOBALS['rs']['docker_cfg'] ?? '/boot/config/docker.cfg')['DOCKER_IMAGE_FILE'] ?? ''), '/');
    $libvirt = rtrim((string) (readCfg($GLOBALS['rs']['domain_cfg'] ?? '/boot/config/domain.cfg')['IMAGE_FILE'] ?? ''), '/');
    $out = [];
    foreach (glob(($GLOBALS['rs']['sys_block'] ?? '/sys/block') . '/loop*/loop/backing_file') ?: [] as $bf) {
        $file = (string) preg_replace('/ \(deleted\)$/D', '', trim((string) @file_get_contents($bf, false, null, 0, 4096)));
        if (!str_starts_with($file, '/') || !$hit($file, true)) {
            continue;
        }
        $what = $docker !== '' && rsGuardKey($file) === rsGuardKey($docker) ? 'docker' : ($libvirt !== '' && rsGuardKey($file) === rsGuardKey($libvirt) ? 'vms' : 'loop');
        $out[$file] = ['what' => $what, 'path' => $file, 'loop' => basename(dirname($bf, 2))];
    }
    // Docker kept in a folder (no image): nothing attached — its daemon runs from there
    $pid = (int) @file_get_contents($GLOBALS['rs']['docker_pid'] ?? '/var/run/dockerd.pid', false, null, 0, 32);
    $running = $GLOBALS['rs']['docker_running'] ?? ($pid > 1 && @posix_kill($pid, 0));
    if ($docker !== '' && !str_ends_with($docker, '.img') && $running && $hit($docker, true) && !isset($out[$docker])) {
        $out[$docker] = ['what' => 'docker', 'path' => $docker, 'loop' => ''];
    }
    return array_values($out);
}

/** The plan's blocker for one of rsLoopHolders() */
function rsLoopBlocker(array $h): array
{
    return ['key' => ['docker' => 'restore_docker_uses', 'vms' => 'restore_vms_use'][$h['what']] ?? 'restore_loop_uses',
            'params' => ['path' => $h['path'], 'loop' => $h['loop']]];
}

/**
 * Where a compose file of a package from elsewhere (Kopia's restore folder, a partner's copy) may go back: inside a share
 * (/mnt/<pool, disk or user>/<share>/…, never the office's own share), named like a compose file or its .env — never the
 * flash, /root, /etc … (review 1.72.0, H3). The package's own folder of the Compose Manager is checked by its name.
 */
function rsComposeFileOk(string $to): bool
{
    $k = rsShareKey($to);
    return $k !== null && rsCleanPath($to) && str_contains($k, '/') && !str_starts_with($k, BACKUP_OFFICE_SHARE . '/')
        && (bool) preg_match('/^(?:[^\/]+\.ya?ml|\.env)$/D', basename($to));
}
