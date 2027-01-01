<?php
declare(strict_types=1);

/*
 * J1 (2.1.2): Kopia's own keys on their way off this server unencrypted. Kopia keeps the storage's access keys and the
 * repository's password in its config folder (repository.config, <the same>.kopia-password; an extra target's uso-<id>.config
 * beside them) - usually appdata/kopia. Where they go:
 *
 *   a partner        the share's dataset travels whole (`zfs send` knows no rules): a plain folder in it goes along, readable
 *                    there. A dataset of its own stays here (zfs send without -R) - that is the way out.
 *   the storeroom    «Make it a dataset of its own…» puts the old folder into the share's storeroom, a plain folder too:
 *                    until it is emptied, the keys go on travelling from there.
 *   a USB disk with  the setup writes the rule /<folder>/ for Kopia's container (setup.sh kopia_own_folder) and the disk's copy
 *   plain files      follows it; without that rule (a config folder it doesn't know as one) the folder is copied.
 *   the template     a password or key typed into Kopia's template (KOPIA_PASSWORD …) lies in the backup place (its package:
 *                    template and manifest) and in the flash's archive - they go wherever the place goes.
 *   offsite (Kopia)  encrypted, and the folder is left out: not looked at here.
 *
 * Read here: the container's mappings and the NAMES of its variables, whether the files are there - never what is in them,
 * and no value ever leaves kopiaKeysFind(). Shared by Mr. Backupsy (the setup, his page) and the Night Watchman.
 */

/** Kopia's variables that open the repository or its storage by themselves - a login of the KopiaUI is none of them */
const KOPIA_KEYS_ENV = ['KOPIA_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'B2_KEY', 'AZURE_STORAGE_KEY', 'AZURE_STORAGE_SAS_TOKEN', 'KOPIA_WEBDAV_PASSWORD'];
const KOPIA_KEYS_KEEP = 1800;           // seconds one look at the container is kept (or until settings.ini or the last run changed)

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

/** Kopia's container: settings.ini's, before the first setup the first one of Docker's list with «kopia» in its image */
function kopiaKeysContainer(array $settings, ?array $all = null): ?string
{
    $name = (string) backupSetting($settings, 'kopia', 'container', '');
    foreach ($name === '' ? ($all ?? houseContainersKnown() ?? []) : [] as $c) {
        if (stripos((string) ($c['image'] ?? ''), 'kopia') !== false) {
            $name = (string) ($c['name'] ?? '');
            break;
        }
    }
    return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name) ? $name : null;
}

/**
 * Where Kopia keeps its keys: {container, share, rel (the folder in the share, '' = the share itself), path (<share>/<rel>),
 * env (the names among KOPIA_KEYS_ENV its template gives a value)}; share, rel and path null when the config folder lies in no
 * share or holds no connection. Null: no container named, Docker says nothing, or nothing of the kind anywhere. A sleeping
 * disk is not woken: the folder then counts as holding them. $look (name -> docker inspect), $there (host path of
 * repository.config -> bool), $asleep: the tests'.
 */
function kopiaKeysFind(array $settings, ?callable $look = null, ?callable $there = null, ?array $asleep = null): ?array
{
    $name = kopiaKeysContainer($settings);
    if ($name === null) {
        return null;
    }
    $i = ($look ?? fn (string $n): ?array => houseInspect($n))($name);
    if (!$i) {
        return null;
    }
    $config = $home = null;
    $env = [];
    foreach ((array) ($i['Config']['Env'] ?? []) as $e) {
        if (!is_string($e) || !str_contains($e, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $e, 2);
        if (in_array($k, KOPIA_KEYS_ENV, true) && trim($v) !== '') {
            $env[] = $k;
        } elseif ($k === 'KOPIA_CONFIG_PATH' && preg_match('#^/[^\x00-\x1f]+$#D', $v)) {
            $config = $v;
        } elseif ($k === 'HOME' && preg_match('#^/[^\x00-\x1f]*$#D', $v)) {
            $home = $v;
        }
    }
    $host = backupContainerHostPath((array) ($i['Mounts'] ?? []), $config ?? rtrim($home ?? '/root', '/') . '/.config/kopia/repository.config');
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
    sort($env);
    return $share === null && !$env ? null
        : ['container' => $name, 'share' => $share, 'rel' => $rel, 'path' => $share === null ? null : rtrim("$share/$rel", '/'), 'env' => $env];
}

/**
 * Do the keys' folder ($find) and the old copy of it in the storeroom lie in the share's own dataset? {own: the folder is
 * (in) a dataset of its own, stored: "<share>/<storeroom>/…" of an old copy still there, null none}. The storeroom is only looked
 * into once the folder is a dataset of its own, by the mount table - no disk is touched to find it - and never on a sleeping
 * pool. $children ("<share>/<sub>"), $mounts (where that dataset is mounted), $asleep: the tests'.
 */
function kopiaKeysPlace(array $find, array $settings, ?array $children = null, ?array $mounts = null, ?array $asleep = null): array
{
    $share = $find['share'] ?? null;
    $sub = $share === null || $find['rel'] === '' ? null : backupChildDataset($share, $find['rel'], $children);
    if ($sub === null) {
        return ['own' => false, 'stored' => null];
    }
    $mounts ??= array_column(array_filter(mountTable(), fn ($m) => $m['fs'] === 'zfs' && str_starts_with($m['mount'], '/mnt/')), 'mount');
    $q = fn (string $s): string => addcslashes($s, '*?[]\\');
    foreach ($mounts as $dir) {
        if (!str_ends_with($dir, "/$share/$sub") || backupPathAsleep($dir, $settings, $asleep ?? sleepingDisks())) {
            continue;
        }
        // where the job puts it (restore-dataset.php mdDoStore()): the storeroom beside the folder, in it <run>/restore/<hash>/<folder>.before-dataset-<stamp>
        $old = glob($q(dirname($dir)) . '/' . OFFICE_STOREROOM . '/*/restore/*/' . $q(basename($sub)) . '.before-dataset-*', GLOB_ONLYDIR) ?: [];
        if ($old) {
            return ['own' => true, 'stored' => $share . substr($old[0], strlen($dir) - strlen("/$sub"))];
        }
    }
    return ['own' => true, 'stored' => null];
}

/**
 * The partners the keys go to as settings.ini says: per partner {id, name, folder (the config folder, or the old copy of it in the
 * storeroom, goes along), env (the template with a key in it goes along, with the backup place), got: which of the two its newest
 * transfer really brought there}. By the same reader as every desk (backupProtectionPartners(): the unit a path travels in).
 *
 * @param array{own: bool, stored: ?string} $place
 * @param list<string> $ended the pairs ended at the Team Lead: the runs skip them
 * @return list<array{id: string, name: string, folder: bool, env: bool, got: list<string>}>
 */
function kopiaKeysPartners(array $settings, array $find, array $place, array $truth, array $ended = []): array
{
    $out = [];
    $dumps = (string) backupSetting($settings, 'general', 'dumps_share', '');
    foreach (backupPartnersFromSettings($settings) as $p) {
        if (in_array($p['id'], $ended, true)) {
            continue;
        }
        // this partner alone: two may carry the same name
        $only = array_filter($settings, fn ($k) => !preg_match('/^partner\|/', (string) $k) || $k === "partner|$p[id]", ARRAY_FILTER_USE_KEY);
        $goes = fn (string $share, string $rel): ?bool => backupProtectionPartners($only, ['share' => $share, 'rel' => $rel], $truth)[0]['ok'] ?? null;
        $folder = $find['share'] === null ? null : $goes($find['share'], $find['rel']);
        if ($folder === null && $place['stored'] !== null) {
            $folder = $goes($find['share'], substr($place['stored'], strlen($find['share']) + 1));
        }
        $env = $find['env'] && $dumps !== '' ? $goes($dumps, '') : null;
        if ($folder !== null || $env !== null) {
            $out[] = ['id' => $p['id'], 'name' => $p['name'], 'folder' => $folder !== null, 'env' => $env !== null,
                      'got' => array_keys(array_filter(['folder' => $folder === true, 'env' => $env === true]))];
        }
    }
    return $out;
}

/**
 * The USB disks with plain files (targets.ini, mode files) that get the keys: {names, folder (the config folder's share goes there
 * and no rule leaves the folder out), env (the backup place goes to every target, with Kopia's template in it)}; null: none does.
 *
 * @param array<string, array<string, mixed>> $targets backupReadTargets()
 */
function kopiaKeysUsb(array $settings, array $find, array $targets): ?array
{
    $names = array_values(array_map(fn ($id, $t) => (string) ($t['name'] ?? $id), array_keys($targets), $targets));
    $names = array_values(array_filter($names, fn ($i) => (array_values($targets)[$i]['mode'] ?? '') === 'files', ARRAY_FILTER_USE_KEY));
    if (!$names) {
        return null;
    }
    $folder = $find['share'] !== null && backupSetting($settings, "share|{$find['share']}", 'mode', '') === 'kopia';
    foreach ($folder ? [...(array) ($settings['kopia']['ignore'] ?? []), ...(array) ($settings["share|{$find['share']}"]['kopia_ignore'] ?? [])] : [] as $rule) {
        $re = is_string($rule) ? backupIgnoreRule($rule) : null;
        for ($up = $find['rel']; $re && $up !== '' && $up !== '.'; $up = dirname($up)) {
            if (preg_match($re[0], $up) === 1) {
                $folder = false;
            }
        }
    }
    return $folder || $find['env'] ? ['names' => $names, 'folder' => $folder, 'env' => (bool) $find['env']] : null;
}

/**
 * The one look every desk goes by, kept a while: kopiaKeysFind() with where the folder lies and whom it goes to -
 * {container, share, rel, path, env, own, stored, partners, usb} or null: nothing of the kind. Docker silent: the last look stands.
 */
function kopiaKeysKept(array $settings): ?array
{
    clearstatcache();
    $stamp = (int) @filemtime(BACKUP_DATA_DIR . '/state/last-run.json') . ':' . (int) @filemtime(BACKUP_DATA_DIR . '/settings.ini');
    $memo = $GLOBALS['kopiaKeysMemo'] ?? null;
    $now = hrtime(true) / 1e9;
    if ($memo === null || $memo['stamp'] !== $stamp || $now - $memo['at'] > KOPIA_KEYS_KEEP) {
        $find = kopiaKeysFind($settings);
        if ($find === null && $memo !== null && houseDockerSilent()) {
            $find = $memo['find'];
        }
        $memo = $GLOBALS['kopiaKeysMemo'] = ['stamp' => $stamp, 'at' => $now, 'find' => $find];
    }
    if ($memo['find'] === null) {
        return null;
    }
    // the datasets and the storeroom each time: «Make it a dataset of its own…» and an emptied storeroom show at once
    $place = kopiaKeysPlace($memo['find'], $settings);
    $ended = function_exists('partnerApplyPending') ? array_map('strval', array_column(partnerApplyPending($settings)['ended'], 'id')) : [];
    return $memo['find'] + $place + ['partners' => kopiaKeysPartners($settings, $memo['find'], $place, backupTruth(), $ended),
        'usb' => kopiaKeysUsb($settings, $memo['find'], backupReadTargets())];
}
