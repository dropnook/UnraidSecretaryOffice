<?php
declare(strict_types=1);

/*
 * J1 (2.1.2): Kopia's own keys on their way off this server unencrypted. Kopia keeps the storage's access keys and the
 * repository's password in its config folder (repository.config, <the same>.kopia-password; an extra target's uso-<id>.config
 * beside them) - usually appdata/kopia. Where they go:
 *
 *   a partner        the share's dataset travels whole (`zfs send` knows no rules): a plain folder in it goes along, readable
 *                    there. A dataset of its own stays here (zfs send without -R) - that is the way out.
 *   an old folder    what lies in the share goes by what it is, not by what Kopia's container names today: the copy «Make it a
 *                    dataset of its own…» leaves in the storeroom or beside the folder (.before-dataset-…), the folder of a Kopia
 *                    that moved, was renamed or removed, a second Kopia's. So the shares that go are looked through for the two
 *                    file names - with Docker off too.
 *   a USB disk with  the setup writes the rule /<folder>/ for Kopia's container (setup.sh kopia_own_folder) and the disk's copy
 *   plain files      follows it; every other folder with keys is copied like any other.
 *   the template     a password or key typed into Kopia's template (KOPIA_PASSWORD …, or --password among its arguments) lies in the
 *                    backup place (its package: template and manifest) and in the flash's archive - they go wherever the place goes.
 *   offsite (Kopia)  encrypted, and the folder is left out: not looked at here.
 *
 * Read here: the container's mappings, the NAMES of its variables and arguments, the names of files - never what is in them, and no
 * value ever leaves kopiaKeysNames(). «They go nowhere» is said only when all of it was looked at: a pool asleep, Docker off, a
 * search that ran out of time - then it is not known (`sure`), and what was found before stands. Shared by Mr. Backupsy (the setup, his
 * page) and the Night Watchman.
 */

/** Kopia's variables that open the repository or its storage by themselves - a login of the KopiaUI is none of them */
const KOPIA_KEYS_ENV = ['KOPIA_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'B2_KEY', 'AZURE_STORAGE_KEY', 'AZURE_STORAGE_SAS_TOKEN', 'KOPIA_WEBDAV_PASSWORD'];
/** … and its arguments (--server-password is the KopiaUI's) */
const KOPIA_KEYS_ARGS = ['--password', '--secret-access-key', '--session-token', '--storage-key', '--sas-token', '--webdav-password', '--sftp-password', '--key-data'];
const KOPIA_KEYS_KEEP = 1800;           // seconds one look is kept (or until settings.ini, the last run or a dataset in a share changed)
const KOPIA_KEYS_LATE = 21600;          // … of a share too big to be looked through in time
const KOPIA_KEYS_TIME = 3;              // seconds for one share
const KOPIA_KEYS_DEPTH = 4;             // <folder>/.config/kopia/repository.config
const KOPIA_KEYS_TEMPLATES = '/boot/config/plugins/dockerMan/templates-user';

/** A path inside a container on the host, through its mappings (the longest that holds it), or null */
function backupContainerHostPath(array $mounts, string $path): ?string
{
    if (!str_starts_with($path, '/') || preg_match('#(^|/)\.\.?(/|$)#', $path)) {
        return null;
    }
    $best = null;
    foreach ($mounts as $m) {
        $dst = rtrim((string) ($m['Destination'] ?? ''), '/');
        $src = rtrim((string) ($m['Source'] ?? ''), '/');
        if ($src === '' || !str_starts_with((string) ($m['Source'] ?? ''), '/') || !($dst === '' || under($path, $dst))) {
            continue;
        }
        if ($best === null || strlen($dst) > strlen($best[0])) {
            $best = [$dst, $src];
        }
    }
    return $best === null ? null : $best[1] . substr($path, strlen($best[0]));
}

/** Every container with «kopia» in its image, settings.ini's first - also when it was renamed since (Docker knows no such name any more) */
function kopiaKeysContainers(array $settings, ?array $all): array
{
    $name = (string) backupSetting($settings, 'kopia', 'container', '');
    $known = array_column(array_filter($all ?? [], 'is_array'), 'image', 'name');
    $out = array_map('strval', array_keys(array_filter($known, fn ($image) => stripos((string) $image, 'kopia') !== false)));
    if ($name !== '' && ($all === null || isset($known[$name]))) {
        array_unshift($out, $name);
    }
    return array_values(array_unique(array_filter($out, fn (string $n): bool => preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $n) === 1)));
}

/**
 * The names of what opens the repository by itself, among variables (name => value) and a command line: never a value. `-p …` counts
 * only right at Kopia's own command line, not in a shell's (mkdir -p)
 *
 * @param array<string, string> $env
 * @param list<string>          $args
 * @return list<string>
 */
function kopiaKeysNames(array $env, array $args): array
{
    $out = array_keys(array_filter($env, fn ($v, $k) => in_array($k, KOPIA_KEYS_ENV, true) && trim((string) $v) !== '', ARRAY_FILTER_USE_BOTH));
    $words = preg_split('/\s+/', implode(' ', $args), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $shell = (bool) preg_grep('#(^|/)(ba|da|a|z)?sh$#D', $words);
    foreach ($words as $i => $w) {
        $w = ltrim($w, '"\'');
        $value = $words[$i + 1] ?? '';
        foreach (KOPIA_KEYS_ARGS as $arg) {
            if ((str_starts_with($w, "$arg=") && trim(substr($w, strlen($arg) + 1), '"\'') !== '') || ($w === $arg && $value !== '' && $value[0] !== '-')) {
                $out[] = $arg;
            }
        }
        if (!$shell && $w === '-p' && $value !== '' && $value[0] !== '-') {
            $out[] = '--password';
        }
    }
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
}

/**
 * The names kopiaKeysNames() finds in Unraid's own templates of Kopia (my-*.xml, on the flash): also of a Kopia that was removed - its
 * template stays there and goes with the flash's archive -, and with Docker off. Null: the folder can't be read
 *
 * @return list<string>|null
 */
function kopiaKeysTemplates(string $dir = KOPIA_KEYS_TEMPLATES): ?array
{
    $files = is_dir($dir) ? @scandir($dir) : [];
    if ($files === false) {
        return null;
    }
    $out = [];
    foreach ($files as $f) {
        if (!str_ends_with($f, '.xml') || !is_file("$dir/$f") || stripos($raw = (string) @file_get_contents("$dir/$f", false, null, 0, 1 << 20), 'kopia') === false) {
            continue;
        }
        $x = @simplexml_load_string($raw, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($x === false || stripos((string) $x->Repository, 'kopia') === false) {
            continue;
        }
        $env = [];
        foreach ($x->Config as $c) {
            if ((string) $c['Type'] === 'Variable') {
                $env[(string) $c['Target']] = (string) $c;
            }
        }
        // «Extra Parameters» are Docker's: of them only its -e NAME=value
        preg_match_all('/(?:^|\s)(?:-e|--env)[ =]["\']?([A-Z0-9_]+)=["\']?([^\s"\']+)/', (string) $x->ExtraParams, $m, PREG_SET_ORDER);
        $out = [...$out, ...kopiaKeysNames($env + array_column($m, 2, 1), [(string) $x->PostArgs])];
    }
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
}

/**
 * What one container says: {container, share, rel (the config folder in the share, '' = the share itself), path (<share>/<rel>), env
 * (kopiaKeysNames())}; share, rel and path null when the config folder lies in no share or holds no connection. Null: Docker says
 * nothing of it. A sleeping disk is not woken: the folder then counts as holding them. $look (name -> docker inspect), $there (host
 * path of repository.config -> bool), $asleep: the tests'.
 */
function kopiaKeysFind(string $name, array $settings, ?callable $look = null, ?callable $there = null, ?array $asleep = null): ?array
{
    $i = ($look ?? fn (string $n): ?array => houseInspect($n))($name);
    if (!$i) {
        return null;
    }
    $env = [];
    foreach ((array) ($i['Config']['Env'] ?? []) as $e) {
        if (is_string($e) && str_contains($e, '=')) {
            [$k, $v] = explode('=', $e, 2);
            $env[$k] = $v;
        }
    }
    $args = array_values(array_filter([$i['Path'] ?? '', ...(array) ($i['Args'] ?? [])], 'is_string'));
    // the argument goes before the variable, as Kopia has it
    $config = preg_match('#(?:^|\s)--config-file[=\s]["\']?(/[^\s"\'\x00-\x1f]+)#', implode(' ', $args), $m) ? $m[1]
        : (preg_match('#^/[^\x00-\x1f]+$#D', $env['KOPIA_CONFIG_PATH'] ?? '') ? $env['KOPIA_CONFIG_PATH'] : null);
    $home = preg_match('#^/[^\x00-\x1f]*$#D', $env['HOME'] ?? '') ? $env['HOME'] : '/root';
    $host = backupContainerHostPath((array) ($i['Mounts'] ?? []), $config ?? rtrim($home, '/') . '/.config/kopia/repository.config');
    $share = $rel = null;
    if ($host !== null && preg_match('#^/mnt/(?!addons/|disks/|remotes/|rootshare/)[^/]+/([^/]+)/(?:(.+)/)?[^/]+$#D', $host, $m)) {
        $there ??= function (string $file): bool {
            clearstatcache();
            return is_file($file) || (bool) array_filter(@scandir(dirname($file)) ?: [], fn ($f) => (bool) preg_match('/\.(config|kopia-password)$/D', $f));
        };
        if (backupPathAsleep($host, $settings, $asleep ?? sleepingDisks()) || $there($host)) {
            $share = $m[1];
            $rel = $m[2] ?? '';
        }
    }
    return ['container' => $name, 'share' => $share, 'rel' => $rel, 'path' => $share === null ? null : rtrim("$share/$rel", '/'), 'env' => kopiaKeysNames($env, $args)];
}

/** The shares that go off this server unencrypted as settings.ini says: every partner unit's, and with a USB disk of plain files the place and what is set to offsite */
function kopiaKeysShares(array $settings, bool $files): array
{
    $place = (string) backupSetting($settings, 'general', 'dumps_share', '');
    $out = $files ? [$place] : [];
    foreach (backupPartnersFromSettings($settings) as $p) {
        foreach ($p['units'] as $u) {
            [$kind, $name] = explode(':', $u, 2) + [1 => ''];
            $out[] = match ($kind) {
                'share' => $name,
                'place' => $place,
                'app'   => explode('/', (string) (((array) ($settings["app|$name"]['folder'] ?? []))[0] ?? ''), 2)[0],
                default => '',
            };
        }
    }
    foreach ($files ? $settings : [] as $section => $keys) {
        if (str_starts_with((string) $section, 'share|') && backupSetting($settings, (string) $section, 'mode', '') === 'kopia') {
            $out[] = substr((string) $section, 6);
        }
    }
    return array_values(array_unique(array_filter($out, fn ($x) => preg_match('#^(?!\.\.?$)[^/\x00-\x1f]+$#D', $x))));
}

/**
 * One share looked through for folders with Kopia's keys, by the names of the files: {found: folders in the share ('' = the share
 * itself), whole: all of it was looked at}. On each pool and disk it lies on by itself (never /mnt/user), the datasets in it too; the
 * storeroom deeper (<run>/restore/<hash>/<folder>.before-dataset-…). A sleeping one is left out, and the time is limited: then not
 * `whole`. $mounts (mountTable()), $asleep, $locations (where the share lies as the last look at the server says), $mnt, $GLOBALS['kopiaKeysFind']: the tests'.
 *
 * @return array{found: list<string>, whole: bool, late: bool}
 */
function kopiaKeysSearch(string $share, ?array $mounts = null, ?array $asleep = null, ?array $locations = null, string $mnt = '/mnt', int $time = KOPIA_KEYS_TIME): array
{
    $mounts ??= mountTable();
    $asleep ??= sleepingDisks();
    $at = preg_quote($mnt, '#');
    $bases = $dirs = [];
    foreach ($mounts as $m) {
        if (preg_match("#^$at/([^/]+)(?:/(.+))?$#D", $m['mount'], $x) && !in_array($x[1], ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)) {
            if (!isset($x[2])) {
                $bases[$x[1]] = $bases[$x[1]] ?? false;
            } elseif ($m['fs'] === 'zfs' && ($x[2] === $share || str_starts_with($x[2], "$share/"))) {
                $bases[$x[1]] = true;              // the share's own dataset, or one in it: it lies here for certain
                $dirs[$x[1]][] = $m['mount'];
            }
        }
    }
    $whole = in_array(true, $bases, true) || $bases !== [];
    $go = [];
    foreach ($bases as $base => $sure) {
        $base = (string) $base;
        if (baseAsleep($base, $asleep)) {
            // asleep: does the share lie there at all? Not known without waking it - as the last look at the server says
            $whole = $whole && !$sure && $locations !== null && !in_array($base, $locations, true);
        } elseif (is_dir("$mnt/$base/$share") && !is_link("$mnt/$base/$share")) {
            $go = [...$go, "$mnt/$base/$share", ...($dirs[$base] ?? [])];
        }
    }
    foreach (array_diff($locations ?? [], array_keys($bases)) as $gone) {
        $whole = $whole && $gone === '';          // a pool or disk that isn't there
    }
    $go = array_values(array_unique($go));
    $late = false;
    $found = [];
    $name = ['(', '-name', 'repository.config', '-o', '-name', '*.kopia-password', ')', '-type', 'f', '-printf', '%h\0'];
    $rooms = array_values(array_filter(array_map(fn ($d) => "$d/" . OFFICE_STOREROOM, $go), fn ($d) => is_dir($d) && !is_link($d)));
    foreach ([[$go, ['-maxdepth', (string) KOPIA_KEYS_DEPTH, '-name', OFFICE_STOREROOM, '-prune', '-o', ...$name]], [$rooms, ['-maxdepth', (string) (KOPIA_KEYS_DEPTH + 4), ...$name]]] as [$in, $what]) {
        if (!$in) {
            continue;
        }
        [$exit, $out, $err] = run(['timeout', '-k', '1', (string) $time, $GLOBALS['kopiaKeysFind'] ?? 'find', ...$in, '-xdev', ...$what], $time + 2);
        // a folder that vanished meanwhile is no gap; anything else find couldn't read is one
        $gap = array_filter(explode("\n", trim($err)), fn ($l) => $l !== '' && !str_contains($l, 'No such file or directory'));
        $late = $late || $exit >= 124;
        $whole = $whole && $exit < 124 && !$gap;
        foreach (explode("\0", $out) as $dir) {
            if (preg_match("#^$at/[^/]+/([^/]+)(?:/(.*))?$#sD", $dir, $x) && $x[1] === $share && !preg_match('/[\x00-\x1f]/', $dir)) {
                $found[] = $x[2] ?? '';
            }
        }
    }
    $found = array_values(array_unique($found));
    sort($found);
    return ['found' => array_slice($found, 0, 50), 'whole' => $whole, 'late' => $late];
}

/** Does a folder lie too deep for kopiaKeysSearch()? Such a one is known from a container's mounts alone, and looked at by itself from then on */
function kopiaKeysDeep(string $rel): bool
{
    $parts = $rel === '' ? [] : explode('/', $rel);
    return count($parts) + 1 > (($parts[0] ?? '') === OFFICE_STOREROOM ? KOPIA_KEYS_DEPTH + 5 : KOPIA_KEYS_DEPTH);
}

/**
 * The folders with keys in one list, as they stand now: {share, rel, path, kind: now (the container's own folder) | stored (in the
 * storeroom) | old (any other), own: it lies in a dataset of its own, since}. $found: share => {folder => since when it is known}
 *
 * @return list<array{share: string, rel: string, path: string, kind: string, own: bool, since: int}>
 */
function kopiaKeysFolders(?array $find, array $found, ?array $children = null): array
{
    $now = $find['path'] ?? null;
    if ($now !== null && !isset($found[$find['share']][$find['rel']])) {
        $found[$find['share']][$find['rel']] = 0;
    }
    $out = [];
    foreach ($found as $share => $rels) {
        foreach ($rels as $rel => $since) {
            [$share, $rel] = [(string) $share, (string) $rel];
            $path = rtrim("$share/$rel", '/');
            $out[] = ['share' => $share, 'rel' => $rel, 'path' => $path,
                'kind' => $path === $now ? 'now' : (array_filter(explode('/', $rel), 'storeroomName') ? 'stored' : 'old'),
                'own'  => $rel !== '' && backupChildDataset($share, $rel, $children) !== null, 'since' => (int) $since];
        }
    }
    usort($out, fn ($a, $b) => [$a['kind'] !== 'now', $a['path']] <=> [$b['kind'] !== 'now', $b['path']]);
    return $out;
}

/**
 * The partners the keys go to as settings.ini says: per partner {id, name, ways: {key ("folder|<path>", "env"), what, path, kind, got: a
 * transfer really brought it there, however the newer tries went}, folder, env (is there such a way?), sure: all that goes there was
 * looked at}. One that gets nothing but isn't `sure` is in the list too. By the same reader as every desk (backupPathUnits()).
 *
 * @param list<array<string, mixed>> $folders kopiaKeysFolders()
 * @param array{names: list<string>, since: int, sure: bool} $env
 * @param array<string, bool> $whole share => looked through
 * @param list<string> $ended the pairs ended at the Team Lead: the runs skip them
 * @return list<array{id: string, name: string, ways: list<array<string, mixed>>, folder: bool, env: bool, sure: bool}>
 */
function kopiaKeysPartners(array $settings, array $folders, array $env, array $whole, array $truth, array $ended = []): array
{
    $out = [];
    $place = (string) backupSetting($settings, 'general', 'dumps_share', '');
    $children = $truth['children'] ?? null;
    foreach (backupPartnersFromSettings($settings) as $p) {
        if (in_array($p['id'], $ended, true)) {
            continue;
        }
        $came = function (array $units, int $since) use ($p, $truth): ?bool {
            $mine = array_intersect($units, $p['units']);
            return $mine ? (bool) array_filter($mine, fn ($u) => ($truth['arrived'][$p['id']][$u] ?? 0) > 0 && $truth['arrived'][$p['id']][$u] >= $since) : null;
        };
        $ways = [];
        foreach ($folders as $f) {
            $got = $came(backupPathUnits($settings, $f, $children), $f['since']);
            if ($got !== null) {
                $ways[] = ['key' => "folder|$f[path]", 'what' => 'folder', 'path' => $f['path'], 'share' => $f['share'], 'kind' => $f['kind'], 'got' => $got];
            }
        }
        if ($env['names'] && $place !== '' && ($got = $came(backupPathUnits($settings, ['share' => $place, 'rel' => ''], $children), $env['since'])) !== null) {
            $ways[] = ['key' => 'env', 'what' => 'env', 'path' => null, 'share' => $place, 'kind' => 'env', 'got' => $got];
        }
        $only = array_filter($settings, fn ($k) => !preg_match('/^partner\|/', (string) $k) || $k === "partner|$p[id]", ARRAY_FILTER_USE_KEY);
        $sure = !array_filter(kopiaKeysShares($only, false), fn ($sh) => !($whole[$sh] ?? false)) && ($env['sure'] || !in_array('place', $p['units'], true));
        if ($ways || !$sure) {
            $whats = array_column($ways, 'what');
            $out[] = ['id' => $p['id'], 'name' => $p['name'], 'ways' => $ways, 'folder' => in_array('folder', $whats, true), 'env' => in_array('env', $whats, true), 'sure' => $sure];
        }
    }
    return $out;
}

/**
 * The USB disks with plain files (targets.ini, mode files) that get the keys: {names, ids, folders (those that go there: their share does
 * and nothing leaves them out), env (the backup place goes to every target, with Kopia's template in it), sure}; null: there is no such
 * disk, or for certain nothing goes there.
 *
 * @param array<string, array<string, mixed>> $targets backupReadTargets()
 */
function kopiaKeysUsb(array $settings, array $folders, array $env, array $whole, array $targets, ?array $appShares = null): ?array
{
    $targets = array_filter($targets, fn ($t) => ($t['mode'] ?? '') === 'files');
    if (!$targets) {
        return null;
    }
    $go = array_values(array_filter($folders, function (array $f) use ($settings, $appShares): bool {
        $at = [];
        backupProtectionSet("/mnt/user/$f[path]", 0, $settings, $appShares, $at);
        if (($at['source'] ?? null) === null || backupSetting($settings, "share|$f[share]", 'mode', '') !== 'kopia') {
            return false;
        }
        foreach ([...(array) ($settings['kopia']['ignore'] ?? []), ...(array) ($settings["share|$f[share]"]['kopia_ignore'] ?? [])] as $rule) {
            $re = is_string($rule) ? backupIgnoreRule($rule) : null;
            for ($up = $f['rel']; $re && $up !== '' && $up !== '.'; $up = dirname($up)) {
                if (preg_match($re[0], $up) === 1) {
                    return false;
                }
            }
        }
        return true;
    }));
    $sure = $env['sure'] && !array_filter(kopiaKeysShares(array_filter($settings, fn ($k) => !str_starts_with((string) $k, 'partner|'), ARRAY_FILTER_USE_KEY), true),
        fn ($sh) => !($whole[$sh] ?? false));
    return $go || $env['names'] || !$sure ? ['names' => array_values(array_map(fn ($id, $t) => (string) ($t['name'] ?? $id), array_keys($targets), $targets)), 'ids' => array_map('strval', array_keys($targets)),
        'folders' => array_map(fn ($f) => array_intersect_key($f, ['path' => 1, 'share' => 1, 'kind' => 1]), $go), 'env' => (bool) $env['names'], 'sure' => $sure] : null;
}

// ---- what is remembered ----------------------------------------------------------------------------------------------------
/** What the last look found, and where the keys went (kopiaKeysSent()) - names and paths only; a pool asleep, Docker off or the agent just started change nothing in it */
function kopiaKeysFile(): string
{
    return $GLOBALS['kopiaKeysFile'] ?? DATA_DIR . '/backup/kopia-keys.json';
}

/** @return array{find: ?array<string, mixed>, env: ?array{names: list<string>, since: int}, found: array<string, array<string, int>>, sent: array<string, array{name: string, ways: array<string, array{share: string, ended: ?int}>}>, stays: list<string>} */
function kopiaKeysMemory(): array
{
    $j = readJson(kopiaKeysFile()) ?? [];
    $ints = fn (mixed $x): array => array_filter(is_array($x) ? $x : [], 'is_int');
    $find = is_array($j['find'] ?? null) && is_string($j['find']['container'] ?? null) ? $j['find'] : null;
    $env = is_array($j['env'] ?? null) && is_array($j['env']['names'] ?? null) ? ['names' => array_values(array_filter($j['env']['names'], 'is_string')), 'since' => (int) ($j['env']['since'] ?? 0)] : null;
    $sent = [];
    foreach (is_array($j['sent'] ?? null) ? $j['sent'] : [] as $id => $p) {
        foreach (is_array($p['ways'] ?? null) ? $p['ways'] : [] as $key => $w) {
            if (is_array($w) && is_string($w['share'] ?? null)) {
                $sent[(string) $id]['name'] = (string) ($p['name'] ?? $id);
                $sent[(string) $id]['ways'][(string) $key] = ['share' => $w['share'], 'ended' => is_int($w['ended'] ?? null) ? $w['ended'] : null];
            }
        }
    }
    return ['find' => $find, 'env' => $env, 'found' => array_map($ints, array_filter(is_array($j['found'] ?? null) ? $j['found'] : [], 'is_array')), 'sent' => $sent,
        'stays' => array_values(array_filter(is_array($j['stays'] ?? null) ? $j['stays'] : [], 'is_string'))];
}

/**
 * The datasets ("<share>/<sub>") that stay here on purpose: Kopia's own folder made one - that is what the page advises, so a partner's copy
 * without it is no warning (backupTruth() leaves them out of `left`). Not one another app uses too: that is missed there. $binds: the
 * plan's containers {name, binds}; $kopia: the names of Kopia's containers
 *
 * @return list<string>
 */
function kopiaKeysStays(array $folders, array $children, array $binds, array $kopia): array
{
    $out = [];
    foreach ($folders as $f) {
        $sub = $f['kind'] === 'now' && $f['own'] ? backupChildDataset($f['share'], $f['rel'], $children) : null;
        if ($sub === null) {
            continue;
        }
        $other = array_filter($binds, fn ($c) => is_array($c) && !in_array($c['name'] ?? null, $kopia, true) && array_filter(is_array($c['binds'] ?? null) ? $c['binds'] : [], fn ($b) => is_array($b)
            && ($b['share'] ?? null) === $f['share'] && ($p = trim((string) ($b['path'] ?? ''), '/')) !== '' && (under("/$p", "/$sub") || under("/$sub", "/$p"))));
        if (!$other) {
            $out[] = "$f[share]/$sub";
        }
    }
    return $out;
}

/**
 * … told to the engine the way it remembers it itself (state/partner-left.json {id: {unit: [dataset]}}: a dataset named there was said
 * once, backup.sh partner_left_say()): the run after «Make it a dataset of its own…» then ends «ok», not «with warnings» for what was
 * advised. Never while an engine runs, and never over what a run wrote in the meantime: the lock is looked at before reading and again
 * right before writing, the file compared (then nothing is written - the next look does it). $mounts: mountTable(); $held: the lock (tests)
 */
function kopiaKeysEngine(array $settings, array $stays, ?array $mounts = null, ?string $state = null, ?callable $held = null): void
{
    $state ??= BACKUP_DATA_DIR . '/state';
    $file = "$state/partner-left.json";
    $held ??= fn (): bool => flockHeld("$state/lock");
    $read = function () use ($file): ?string {
        clearstatcache(true, $file);
        return is_file($file) ? (($raw = @file_get_contents($file)) === false ? null : $raw) : '';
    };
    if (!$stays || !is_dir($state) || $held()) {
        return;
    }
    $raw = $read();
    $told = $raw === '' ? [] : json_decode((string) $raw, true);
    if ($raw === null || !is_array($told)) {
        return;
    }
    $was = $told;
    foreach ($mounts ?? mountTable() as $m) {
        if ($m['fs'] !== 'zfs' || !preg_match('#^/mnt/[^/]+/(.+)$#D', $m['mount'], $x) || !in_array($x[1], $stays, true) || preg_match('/[\x00-\x1f|]/', $m['source'])) {
            continue;
        }
        $units = backupPathUnits($settings, ['share' => explode('/', $x[1], 2)[0], 'rel' => '']);
        foreach (backupPartnersFromSettings($settings) as $p) {
            foreach (array_intersect($units, $p['units']) as $u) {
                $list = array_values(array_filter((array) ($told[$p['id']][$u] ?? []), 'is_string'));
                if (!in_array($m['source'], $list, true)) {
                    $told[$p['id']][$u] = [...$list, $m['source']];
                }
            }
        }
    }
    if ($told !== $was && !$held() && $read() === $raw) {
        try {
            writeAtomic($file, jsonEncode($told) . "\n", 0600, 0, 0);
        } catch (Throwable $e) {
            logLine('Mr. Backup: the engine could not be told that Kopia\'s folder stays here on purpose: ' . $e->getMessage());
        }
    }
}

/**
 * Where the keys really went, carried on: a way a transfer used is noted; one that is gone for certain gets its end ($now), one that is
 * back loses it. Not `sure`: nothing ends. A partner settings.ini no longer sends anything gets nothing, for certain.
 *
 * @param array<string, array{name: string, ways: array<string, array{share: string, ended: ?int}>}> $sent
 */
function kopiaKeysSent(array $sent, array $partners, int $now): array
{
    $by = array_column($partners, null, 'id');
    foreach ($by as $id => $p) {
        foreach ($p['ways'] as $w) {
            if ($w['got'] || isset($sent[$id]['ways'][$w['key']])) {
                $sent[$id] = ['name' => $p['name'], 'ways' => [$w['key'] => ['share' => $w['share'], 'ended' => null]] + ($sent[$id]['ways'] ?? [])];
            }
        }
    }
    foreach ($sent as $id => $p) {
        $on = array_column($by[$id]['ways'] ?? [], 'key');
        foreach ($p['ways'] as $key => $w) {
            if ($w['ended'] === null && !in_array((string) $key, $on, true) && ($by[$id]['sure'] ?? true)) {
                $sent[$id]['ways'][$key]['ended'] = $now;
            }
        }
        ksort($sent[$id]['ways']);
    }
    ksort($sent);
    return $sent;
}

/**
 * The partners that hold keys in earlier copies and get none any more: {ids, name, shares, ready, ended: since when}. `ready`: what went there came once
 * more since, without them - before that the newest copy there still holds them, and «let the old ones be deleted» would be no help.
 * One paired anew under another id is the same office: while it gets keys, nothing is over, and it is one entry.
 *
 * @param list<string> $ended the pairs ended at the Team Lead
 * @return list<array{ids: list<string>, name: string, shares: list<string>, ready: bool, ended: int}>
 */
function kopiaKeysPast(array $sent, array $partners, array $settings, array $truth, array $ended = []): array
{
    $units = array_column(array_filter(backupPartnersFromSettings($settings), fn ($p) => !in_array($p['id'], $ended, true)), 'units', 'id');
    $still = array_column(array_filter($partners, fn ($p) => $p['ways'] || !$p['sure']), 'name');
    $place = (string) backupSetting($settings, 'general', 'dumps_share', '');
    $out = [];
    foreach ($sent as $id => $p) {
        $id = (string) $id;
        if (in_array($p['name'], $still, true) || array_filter($p['ways'], fn ($w) => $w['ended'] === null)) {
            continue;
        }
        $ready = true;
        foreach ($p['ways'] as $w) {
            foreach (array_intersect(["share:$w[share]", ...($w['share'] === $place ? ['place'] : [])], $units[$id] ?? []) as $u) {
                $ready = $ready && ($truth['arrived'][$id][$u] ?? 0) > $w['ended'];
            }
        }
        $e = $out[$p['name']] ?? ['ids' => [], 'name' => $p['name'], 'shares' => [], 'ready' => true, 'ended' => 0];
        $shares = array_values(array_unique([...$e['shares'], ...array_column($p['ways'], 'share')]));
        sort($shares);
        $out[$p['name']] = ['ids' => [...$e['ids'], $id], 'name' => $p['name'], 'shares' => $shares, 'ready' => $e['ready'] && $ready,
            'ended' => max($e['ended'], ...array_values(array_column($p['ways'], 'ended')))];
    }
    return array_values($out);
}

/**
 * The one look every desk goes by, kept a while: {container, share, rel, path (the container's folder now, null none), env (names), own
 * (that folder is a dataset of its own), stored (an old copy of it in the storeroom, null none), folders, partners, usb, stays, past, looked (the
 * shares looked through to the end), env_sure (Docker and the templates answered)}; null: no Kopia here, and no trace of one. $h (the tests): docker (houseContainersKnown()), look, there, asleep, mounts,
 * locations, templates, mnt, targets, truth, children, now.
 */
function kopiaKeysKept(array $settings, array $h = []): ?array
{
    clearstatcache();
    $children = $h['children'] ?? backupZfsChildren();
    $targets = $h['targets'] ?? backupReadTargets();
    $truth = ($h['truth'] ?? backupTruth()) + ['children' => $children];
    $now = $h['now'] ?? time();
    $mono = $h['now'] ?? hrtime(true) / 1e9;
    $shares = kopiaKeysShares($settings, (bool) array_filter($targets, fn ($t) => ($t['mode'] ?? '') === 'files'));
    $stamp = (int) @filemtime(BACKUP_DATA_DIR . '/state/last-run.json') . ':' . (int) @filemtime(BACKUP_DATA_DIR . '/settings.ini') . ':' . md5(implode('|', $shares) . '||'
        . implode('|', array_filter($children, fn ($c) => in_array(explode('/', $c, 2)[0], $shares, true))));
    $memory = $was = kopiaKeysMemory();
    $memo = $GLOBALS['kopiaKeysMemo'] ?? null;
    $asleep = $h['asleep'] ?? sleepingDisks();
    // a folder found and gone since (the storeroom emptied, moved, deleted): looked at again at once
    $mnt = $h['mnt'] ?? '/mnt';
    $away = fn (string $path): bool => !backupPathAsleep("/mnt/user/$path/x", $settings, $asleep) && !is_dir("$mnt/user/$path");
    $gone = fn (): bool => (bool) array_filter($memo['seen'], $away);
    $holds = fn (string $path): bool => backupPathAsleep("/mnt/user/$path/x", $settings, $asleep)
        || (bool) preg_grep('/^repository\.config$|\.kopia-password$/D', @scandir("$mnt/user/$path") ?: []);
    if ($memo === null || $memo['stamp'] !== $stamp || $mono - $memo['at'] > KOPIA_KEYS_KEEP || $gone()) {
        $all = array_key_exists('docker', $h) ? $h['docker'] : houseContainersKnown();
        $finds = array_values(array_filter(array_map(fn ($n) => kopiaKeysFind($n, $settings, $h['look'] ?? null, $h['there'] ?? null, $asleep), $all === null ? [] : kopiaKeysContainers($settings, $all))));
        $find = $finds[0] ?? ($all === null ? $memory['find'] : null);
        $tpl = kopiaKeysTemplates($h['templates'] ?? KOPIA_KEYS_TEMPLATES);
        $env = array_values(array_unique([...($tpl ?? []), ...array_merge(...array_column($finds, 'env')), ...($all === null || $tpl === null ? $memory['env']['names'] ?? [] : [])]));
        sort($env);
        // what is new was not there at the last look: nothing that went before brought it. At the first look ever that isn't known - it counts as old
        $fresh = $now - KOPIA_KEYS_KEEP;
        $memory['find'] = $find === null ? null : ['env' => []] + $find;
        $memory['env'] = ['names' => $env, 'since' => $env ? ($memory['env'] === null || $memory['env']['names'] ? $memory['env']['since'] ?? 0 : $fresh) : 0];
        $whole = $lates = [];
        foreach ($shares as $share) {
            $late = $memo['late'][$share] ?? null;
            $s = $late !== null && $mono - $late < KOPIA_KEYS_LATE ? ['found' => [], 'whole' => false, 'late' => true]
                : kopiaKeysSearch($share, $h['mounts'] ?? null, $asleep, $h['locations'][$share] ?? kopiaKeysLocations($share), $mnt);
            $had = $memory['found'][$share] ?? null;
            // not all of it looked at: what was found before stands, unless its folder is gone for certain
            $keep = $s['whole'] ? [] : array_filter($had ?? [], fn ($rel) => !is_dir("$mnt/user/$share") || !$away(rtrim("$share/$rel", '/')), ARRAY_FILTER_USE_KEY);
            $whole[$share] = $s['whole'];
            $lates[$share] = $s['late'] ? ($late !== null && $mono - $late < KOPIA_KEYS_LATE ? $late : $mono) : null;
            // deeper than the search goes: what a container of Kopia's uses, by its mounts - and, once known, until its files are gone
            $deep = array_filter(array_map(fn ($f) => (string) $f['rel'], array_filter($finds, fn ($f) => $f['share'] === $share)), 'kopiaKeysDeep');
            $keep += array_filter($had ?? [], fn ($rel) => kopiaKeysDeep((string) $rel) && $holds("$share/$rel"), ARRAY_FILTER_USE_KEY);
            $is = array_fill_keys([...$s['found'], ...$deep], $had === null ? 0 : $fresh);
            $memory['found'][$share] = array_intersect_key($had ?? [], $is) + $keep + $is;
            ksort($memory['found'][$share]);
        }
        $memory['found'] = array_intersect_key($memory['found'], array_flip($shares));
        ksort($memory['found']);
        $seen = [];
        foreach ($memory['found'] as $share => $rels) {
            foreach (array_keys($rels) as $rel) {
                $seen[] = rtrim("$share/$rel", '/');
            }
        }
        $memo = $GLOBALS['kopiaKeysMemo'] = ['stamp' => $stamp, 'at' => $mono, 'find' => $find, 'finds' => $finds, 'env' => ['sure' => $all !== null && $tpl !== null] + $memory['env'], 'whole' => $whole,
            'late' => array_filter($lates), 'seen' => array_values(array_filter($seen, fn ($path) => !$away($path)))];
    }
    $ended = $h['ended'] ?? (function_exists('partnerApplyPending') ? array_map('strval', array_column(partnerApplyPending($settings)['ended'], 'id')) : []);
    $folders = kopiaKeysFolders($memo['find'], $memory['found'], $children);
    $partners = kopiaKeysPartners($settings, $folders, $memo['env'], $memo['whole'], $truth, $ended);
    $memory['sent'] = kopiaKeysSent($memory['sent'], $partners, $now);
    $memory['stays'] = kopiaKeysStays($folders, $children, $h['binds'] ?? backupPlanParts()['containers'] ?? [], array_filter([...array_column($memo['finds'], 'container'), $memo['find']['container'] ?? null]));
    if ($memory !== $was && is_dir(dirname(kopiaKeysFile()))) {
        try {
            writeAtomic(kopiaKeysFile(), jsonEncode(['v' => 1] + $memory) . "\n", 0600, 0, 0);
        } catch (Throwable $e) {
            logLine('Mr. Backup: where Kopia\'s keys lie could not be noted: ' . $e->getMessage());
        }
    }
    if ($memory['stays']) {
        kopiaKeysEngine($settings, $memory['stays'], $h['mounts'] ?? null);
    }
    if ($memo['find'] === null && !$folders && !$memo['env']['names'] && !$memory['sent']) {
        return null;
    }
    $now = array_values(array_filter($folders, fn ($f) => $f['kind'] === 'now'))[0] ?? null;
    return ['container' => $memo['find']['container'] ?? null, 'share' => $now['share'] ?? null, 'rel' => $now['rel'] ?? null, 'path' => $now['path'] ?? null, 'env' => $memo['env']['names'],
        'own' => $now['own'] ?? false, 'stored' => array_values(array_filter($folders, fn ($f) => $f['kind'] === 'stored' && !$f['own']))[0]['path'] ?? null,
        'folders' => $folders, 'partners' => $partners, 'usb' => kopiaKeysUsb($settings, $folders, $memo['env'], $memo['whole'], $targets, $h['app_shares'] ?? null),
        'stays' => $memory['stays'], 'past' => kopiaKeysPast($memory['sent'], $partners, $settings, $truth, $ended),
        'looked' => array_map('strval', array_keys(array_filter($memo['whole']))), 'env_sure' => $memo['env']['sure']];
}

/** The pools and disks a share lies on, as the last look at the server says; null: it doesn't list the share */
function kopiaKeysLocations(string $share): ?array
{
    $row = array_column(is_array($p = backupPlanParts()['shares'] ?? null) ? $p : [], null, 'name')[$share] ?? null;
    return is_string($row['locations'] ?? null) ? array_values(array_filter(array_map('trim', explode(',', $row['locations'])))) : null;
}
