<?php
declare(strict_types=1);

/*
 * Where is what — Ms. Dustdevil's knowledge of the server (agent/desks/cleanup.php
 * loads it; she has to know where everything lies, or she couldn't tidy up).
 * Up to 1.30 this was a desk of its own, Ms. Whereabouts; the `wa…` names stay.
 *
 * One look (whereScan) reads Unraid's configuration and the running system:
 * shares and where they live, the first folder level of pool shares, Docker
 * containers (templates and compose), compose projects, VMs, users and their
 * share access, SMB/NFS, user scripts and cron jobs, places that look like
 * backups, plugins, disks, the licence, Unraid's notifications, and what the
 * advice «If I were you …» needs. It only reads; nothing is changed.
 *
 * It never wakes sleeping disks on its own. Folder sizes (du) are measured
 * in the background and only when asked; ZFS datasets are known instantly.
 *
 * Files: DATA_DIR/cleanup-where.json (the state, served as the part «where»)
 * and cleanup-where-sizes.json (what du measured, the part «where-sizes»).
 * Ms. Whereabouts' whereabouts.json and whereabouts-sizes.json (up to 1.30)
 * are taken over by a migration step (agent/lib/migrate.php, `where-files`).
 */

require_once __DIR__ . '/partnerlook.php';      // the partners' places (waPartners())
require_once __DIR__ . '/diskstate.php';        // what a pool, a disk and the array can still lose (2.0.4)

const WA_SHARES_DIR   = '/boot/config/shares';
const WA_SHARES_INI   = '/var/local/emhttp/shares.ini';
const WA_VAR_INI      = '/var/local/emhttp/var.ini';
const WA_TEMPLATES    = '/boot/config/plugins/dockerMan/templates-user';
const WA_AUTOSTART    = '/var/lib/docker/unraid-autostart';
const WA_COMPOSE      = '/boot/config/plugins/compose.manager/projects';
const WA_SCRIPTS      = '/boot/config/plugins/user.scripts/scripts';
const WA_SCRIPTS_JSON = '/boot/config/plugins/user.scripts/schedule.json';
const WA_SCRIPTS_TMP  = '/tmp/user.scripts';
const WA_PLUGINS      = '/boot/config/plugins';
const WA_LIBVIRT      = '/etc/libvirt';          // libvirt.img is mounted here while the VM service runs
const WA_LIBVIRT_RUN  = '/var/run/libvirt/qemu'; // libvirt's status of each running VM (RAM): the live XML, the guest agent's channel state
const WA_FOLDER_LIMIT = 500;     // first-level entries per share
const WA_SCRIPT_BYTES = 8192;    // how much of each user script to show
const WA_DU_PARALLEL  = 2;
const WA_TURBO        = 'ca.turbo';                              // Squid's «CA Auto Turbo Write Mode» (plugin and settings folder)

const WHERE_FILE       = 'cleanup-where.json';         // in DATA_DIR: the part «where» of Ms. Dustdevil's page
const WHERE_SIZES_FILE = 'cleanup-where-sizes.json';   // the part «where-sizes»

$GLOBALS['where'] = null;
$GLOBALS['waJobs'] = ['queue' => [], 'running' => []];

function whereStateFile(): string
{
    return DATA_DIR . '/' . WHERE_FILE;
}

/** At the agent's start: her last state read, then a fresh look (Ms. Whereabouts' files were taken over before — migrate.php) */
function whereStart(): void
{
    $GLOBALS['where'] = readJson(whereStateFile());
    whereScan();
}

/** Her look again when the last one is older than $age seconds (or there is none) — the page's «where_refresh» */
function whereFresh(int $age): array
{
    $state = $GLOBALS['where'] ?? null;
    return is_array($state) && time() - (int) ($state['time'] ?? 0) < $age ? $state : whereScan();
}

/** The tour of «Where is what», on request — with «wake» every sleeping disk first */
function whereTour(bool $wake): array
{
    $woken = $wake ? waWakeDisks() : null;
    $state = whereScan($woken !== null);
    logLine(sprintf('Dustdevil looked where everything is: %d shares, %d containers, %d scripts, %d ms%s',
        count($state['shares']), count($state['containers']), count($state['scripts']), $state['duration_ms'],
        $woken !== null ? sprintf(' (woke %d disks first%s)', count($woken['woken']),
            $woken['failed'] ? ', did not answer: ' . implode(', ', $woken['failed']) : '') : ''));
    $state['woken'] = $woken['woken'] ?? null;
    $state['wake_failed'] = $woken['failed'] ?? [];
    return $state;
}

// ===================================================================== tour

/** @param bool $awake the disks were just woken up: read everything, Unraid's spin state lags behind */
function whereScan(bool $awake = false): array
{
    $t0 = microtime(true);
    $roots = waStorageRoots();
    $asleep = $awake ? [] : sleepingDisks();
    $datasets = waZfsDatasets();

    $containers = waContainers();
    $compose = waComposeProjects($containers);
    $templates = waTemplates($containers);
    $vms = waVms($roots, $asleep);
    $scripts = waUserScripts($roots, $asleep);
    $backupScript = backupScriptState();

    // who uses which path — everything that points into a share
    $consumers = [];
    foreach ($containers as $c) {
        foreach ($c['mounts'] as $m) {
            $consumers[] = ['kind' => 'container', 'name' => $c['name'], 'path' => $m['source'], 'detail' => $m['dest']];
        }
    }
    foreach ($compose as $p) {
        foreach ($p['paths'] as $path) {
            $consumers[] = ['kind' => 'compose', 'name' => $p['name'], 'path' => $path, 'detail' => null];
        }
    }
    foreach ($templates as $t) {
        if (!$t['container']) {
            foreach ($t['paths'] as $path) {
                $consumers[] = ['kind' => 'template', 'name' => $t['name'], 'path' => $path, 'detail' => null];
            }
        }
    }
    foreach ($vms as $vm) {
        foreach ($vm['disks'] as $disk) {
            $consumers[] = ['kind' => 'vm', 'name' => $vm['name'], 'path' => $disk['source'], 'detail' => null];
        }
    }
    foreach ($scripts as $s) {
        foreach ($s['refs'] as $ref) {
            $consumers[] = ['kind' => 'script', 'name' => $s['name'], 'path' => $ref['path'], 'detail' => null];
        }
    }
    $backups = waBackups($containers, $scripts, $backupScript);
    foreach ($backups as $b) {
        foreach ($b['paths'] as $path) {
            $consumers[] = ['kind' => 'backup', 'name' => $b['title'], 'path' => $path, 'detail' => $b['kind']];
        }
    }

    $cron = waCron();
    $shares = waShares($roots, $asleep, $datasets, $consumers);
    $real = array_values(array_filter($shares, fn ($s) => empty($s['stale_cfg'])));     // a stale cfg is no share (her tidy room has it)
    $appdata = waAppdataShare();
    $folders = waFolders($real, $roots, $asleep, $datasets, $consumers, $appdata);

    $state = [
        'time'        => time(),
        'duration_ms' => 0,
        'host'        => hostname(),
        'agent'       => AGENT_VERSION,
        'system'      => waSystem($containers, $vms, $scripts, $backupScript),
        'storage'     => array_map(fn ($r, $name) => ['name' => $name, 'fs' => $r['fs'], 'kind' => $r['kind'], 'asleep' => $asleep[$name] ?? false],
                                   $roots, array_keys($roots)),
        'shares'      => $real,
        'appdata'     => $appdata,
        'folders'     => $folders,
        'containers'  => $containers,
        'compose'     => $compose,
        'templates'   => $templates,
        'vms'         => $vms,
        'users'       => waUsers(),
        'smb'         => waSmb(),
        'nfs'         => waNfs(),
        'scripts'     => $scripts,
        'cron'        => $cron,
        'backups'     => $backups,
        'partners'    => waPartners($awake),
        'plugins'     => waPlugins(),
        'health'      => waHealth(),
        'license'     => waLicense(),
        'notices'     => waNotices(),
        'locations'   => waLocations($vms, $cron),
        'advice'      => waAdvice($shares, $roots, $asleep, $vms, $containers),
        'skip'        => whereSkipState(),
    ];
    $state['duration_ms'] = (int) round((microtime(true) - $t0) * 1000);
    $GLOBALS['where'] = $state;
    writeAtomic(whereStateFile(), jsonEncode($state));
    return $state;
}

/** A path's backup protection as a place carries it: `backup` (what is really there) and `backup_note` (why, the partners) */
function waBackup(string $path): array
{
    $info = backupProtectionInfo($path);
    return ['backup' => $info['level'], 'backup_note' => backupProtectionNote($info)];
}

/**
 * Wakes every sleeping disk — only when asked ("wake the disks" with the
 * tour). All at once: one block is read straight from each, in parallel, so
 * it takes as long as the slowest disk instead of the sum. Read only; Unraid
 * spins them down again after its own delay.
 *
 * The tour only starts when every disk has answered (or after 90 s).
 *
 * @return array{woken: list<string>, failed: list<string>}  disks that answered / didn't
 */
function waWakeDisks(): array
{
    $commands = [];
    $pools = officeSkipPoolNames();
    foreach (readCfg('/var/local/emhttp/disks.ini', true) as $section => $d) {
        $dev = $d['device'] ?? '';
        if (officeDiskSkipped((string) ($d['name'] ?? $section), $pools)) {
            continue;                   // it holds only places the user left out: nothing to look at there
        }
        if (diskAsleep($d) && preg_match('/^[a-z0-9]+$/', $dev) && file_exists("/dev/$dev")) {     // an SSD in standby needs no waking
            $commands[(string) ($d['name'] ?? $section)] = ['dd', "if=/dev/$dev", 'of=/dev/null', 'bs=4096', 'count=1', 'iflag=direct'];
        }
    }
    $out = ['woken' => [], 'failed' => []];
    foreach ($commands ? runAll($commands, 90) : [] as $name => [$exit]) {
        $out[$exit === 0 ? 'woken' : 'failed'][] = (string) $name;
    }
    return $out;
}

// --------------------------------------------------------------------- storage

/** Pools and array disks: /mnt/<name> mounted with a real filesystem */
function waStorageRoots(): array
{
    $roots = [];
    foreach (mountTable() as $m) {
        if (preg_match('#^/mnt/([^/]+)$#', $m['mount'], $x) && in_array($m['fs'], ['zfs', 'btrfs', 'xfs', 'ext4', 'reiserfs'], true)
            && !in_array($x[1], ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)) {
            $roots[$x[1]] ??= ['fs' => $m['fs'], 'kind' => preg_match('/^disk\d+$/', $x[1]) ? 'disk' : 'pool'];
        }
    }
    ksort($roots, SORT_NATURAL);
    return $roots;
}

/**
 * The partners' places (agent/lib/partnerlook.php): per awake ZFS pool its <pool>/UnraidSecretaryOffice-partners with
 * what each pair's copies take there (with their snapshots), the pair's name, or that its partnership has ended (a
 * leftover of «Tidying up»), and how many of them lie in her storeroom; the sleeping pools named, never asked.
 * $woken: every disk was just woken (a tour with «wake»). Tests: `$GLOBALS['waPartnerHost']` (pools, zfs, pairs).
 *
 * @return array{places: list<array>, asleep: list<string>}
 */
function waPartners(bool $woken = false): array
{
    $host = $GLOBALS['waPartnerHost'] ?? [];
    if (isset($host['pools'])) {
        [$awake, $asleep] = $host['pools'];
    } else {
        $names = [];
        $zpool = bin('zpool');
        [$exit, $out] = $zpool ? run([$zpool, 'list', '-H', '-o', 'name'], 30) : [1, ''];
        foreach ($exit === 0 ? rows($out) : [] as $f) {
            if (preg_match(PARTNER_POOL_RE, $f[0] ?? '')) {
                $names[] = $f[0];
            }
        }
        $split = $woken ? ['awake' => $names, 'asleep' => []] : poolsBySleep($names);
        [$awake, $asleep] = [$split['awake'], $split['asleep']];
    }
    $pairs = partnerLookPairs($host['pairs'] ?? null);
    $places = [];
    foreach (partnerLookPlaces($awake, $host['zfs'] ?? null) ?? [] as $pool => $pl) {
        $ids = [];
        foreach ($pl['ids'] as $id => $x) {
            $units = array_map('partnerLookUnit', array_map('strval', array_keys($x['units'])));
            sort($units);
            $ids[] = ['id' => (string) $id, 'name' => $pairs[$id]['name'] ?? null, 'gone' => !isset($pairs[$id]), 'used' => $x['used'],
                      'snaps' => $x['snaps'], 'units' => $units];
        }
        usort($ids, fn ($a, $b) => $b['used'] <=> $a['used']);
        $places[] = ['pool' => (string) $pool, 'dataset' => $pl['dataset'], 'used' => $pl['used'], 'pairs' => $ids, 'stored' => count($pl['trash'])];
    }
    return ['places' => $places, 'asleep' => array_values($asleep)];
}

/** dataset name => [used, refer, mountpoint] */
function waZfsDatasets(): array
{
    $zfs = bin('zfs');
    if (!$zfs) {
        return [];
    }
    [$exit, $out] = run([$zfs, 'list', '-Hp', '-t', 'filesystem', '-o', 'name,used,refer,mountpoint'], 60);
    $datasets = [];
    if ($exit === 0) {
        foreach (rows($out) as $f) {
            if (count($f) >= 4 && $f[3] !== 'legacy') {
                $datasets[$f[0]] = ['used' => num($f[1]), 'refer' => num($f[2]), 'mount' => $f[3]];
            }
        }
    }
    return $datasets;
}

/** Splits /mnt/<root>/<share>/<rest> — null for paths outside of shares */
function waShareOfPath(string $path, array $roots): ?array
{
    if (preg_match('#^/mnt/([^/]+)/([^/]+)(?:/(.*))?$#', rtrim($path, '/'), $m)
        && ($m[1] === 'user' || $m[1] === 'user0' || isset($roots[$m[1]]))) {
        return ['root' => $m[1], 'share' => $m[2], 'rest' => $m[3] ?? ''];
    }
    return null;
}

/**
 * Every user share: shares.ini's names and every *.cfg in /boot/config/shares. A cfg whose share doesn't exist (a share
 * removed by hand leaves its .cfg — officeShareExists()) is no share: it stays in the list with `stale_cfg` and
 * `storage.missing`, so every tip that reads `missing` skips it; waCollect() keeps it out of the page's list.
 * $ini/$dir/$mnt/$var: the tests' stand-ins.
 */
function waShares(array $roots, array $asleep, array $datasets, array $consumers, string $ini = WA_SHARES_INI, string $dir = WA_SHARES_DIR,
                  string $mnt = '/mnt', string $var = WA_VAR_INI, ?array $skipList = null): array
{
    $iniFile = $ini;
    $ini = readCfg($iniFile, true);
    $names = array_keys($ini);
    foreach (glob($dir . '/*.cfg') ?: [] as $file) {
        $names[] = basename($file, '.cfg');
    }
    $names = array_values(array_unique(array_map('strval', $names)));
    natcasesort($names);

    $shares = [];
    $skipList ??= officeSkipList();
    foreach ($names as $name) {
        $cfg = readCfg($dir . "/$name.cfg");
        $stale = !isset($ini[$name]) && !officeShareExists($name, $iniFile, $mnt, $var);
        $i = $ini[$name] ?? [];
        $useCache = $cfg['shareUseCache'] ?? $i['useCache'] ?? 'no';
        $pool = $cfg['shareCachePool'] ?? $i['cachePool'] ?? '';
        $pool2 = $cfg['shareCachePool2'] ?? $i['cachePool2'] ?? '';
        $exclusive = ($i['exclusive'] ?? '') === 'yes';
        $userPath = "/mnt/user/$name";
        $real = $exclusive ? officeUnraidPath($userPath) : null;     // on its pool (Unraid's link, src/place.php)

        // where its data may lie
        $primary = in_array($useCache, ['only', 'yes', 'prefer'], true) && $pool !== '' ? $pool : 'array';
        $secondary = match ($useCache) {
            'yes', 'prefer' => $pool2 !== '' ? $pool2 : 'array',
            default         => null,
        };
        $onPools = [];
        $onDisks = [];
        $unknown = [];
        // «leave these places out» (agent/lib/skipplaces.php): a share on the list is not looked for anywhere; a left-out
        // pool or the array (every disk) is not looked into — neither here nor asleep, never woken for it (waShareSkip())
        $whole = officeShareSkipped((string) $name, $skipList);
        $hidden = [];
        foreach ($whole ? [] : $roots as $root => $r) {
            if (officeRootSkipped((string) $root, $skipList)) {
                $hidden[] = (string) $root;
                continue;
            }
            if ($asleep[$root] ?? false) {
                $unknown[] = $root;
                continue;
            }
            if (is_dir("$mnt/$root/$name")) {
                if ($r['kind'] === 'disk') {
                    $onDisks[] = $root;
                } else {
                    $onPools[] = $root;
                }
            }
        }

        $dataset = null;
        foreach (array_merge([$primary], $onPools) as $p) {
            if (isset($datasets["$p/$name"])) {
                $dataset = "$p/$name";
                break;
            }
        }

        $usedBy = [];
        foreach ($consumers as $c) {
            $s = waShareOfPath($c['path'], $roots);
            if ($s && $s['share'] === $name) {
                $usedBy[] = $c + ['rest' => $s['rest']];
            }
        }

        $skip = waShareSkip((string) $name, $whole, $hidden, $roots, $primary, $secondary, $exclusive, $onPools, $onDisks, $unknown, $mnt);
        $shares[] = [
            'name'     => $name,
            'comment'  => $cfg['shareComment'] ?? $i['comment'] ?? '',
            'storage'  => [
                'use_cache' => $useCache,
                'primary'   => $primary,
                'secondary' => $secondary,
                'exclusive' => $exclusive,
                'real'      => $real,
                'pools'     => $onPools,
                'disks'     => $onDisks,
                // every sleeping disk, whatever the share's setting: «only» a pool doesn't move leftovers off the array
                // (a share set to a pool with terabytes still on disk4 — 1.85.0 called it empty). Not for an exclusive
                // share: Unraid grants that only while the share lies on its pool alone (checked at array start), its
                // /mnt/user path is a link to the pool — a du there never reaches a disk (1.85.2 measured the pool twice)
                'unknown'   => $exclusive ? [] : array_values(array_filter($unknown, fn ($r) => ($roots[$r]['kind'] ?? '') === 'disk')),
                'include'   => array_values(array_filter(explode(',', $cfg['shareInclude'] ?? ''))),
                'exclude'   => array_values(array_filter(explode(',', $cfg['shareExclude'] ?? ''))),
                'allocator' => $cfg['shareAllocator'] ?? null,
                'dataset'   => $dataset,
                // points to a pool that doesn't exist — or the share itself doesn't (a stale cfg)
                'missing'   => $stale || ($primary !== 'array' && !isset($roots[$primary])),
            ],
            'size'     => $dataset ? ['bytes' => $datasets[$dataset]['used'], 'source' => 'zfs'] : null,
            'measure'  => $skip['measure'] ?? $real ?? $userPath,
            'skip'     => $skip === null ? null : array_diff_key($skip, ['measure' => 1]),
            'smb'      => [
                'export'   => $cfg['shareExport'] ?? '-',
                'security' => $cfg['shareSecurity'] ?? 'public',
                'read'     => array_values(array_filter(explode(',', $cfg['shareReadList'] ?? ''))),
                'write'    => array_values(array_filter(explode(',', $cfg['shareWriteList'] ?? ''))),
                'timemachine_limit' => ($cfg['shareVolsizelimit'] ?? '') ?: null,
            ],
            'nfs'      => [
                'export'   => $cfg['shareExportNFS'] ?? '-',
                'security' => $cfg['shareSecurityNFS'] ?? 'public',
                'hosts'    => $cfg['shareHostListNFS'] ?? '',
            ],
            'has_cfg'  => is_file($dir . "/$name.cfg"),
            'used_by'  => $usedBy,
            ...($stale ? ['backup' => null] : waBackup("/mnt/user/$name")),
        ] + ($stale ? ['stale_cfg' => true] : []);
    }
    return $shares;
}

/**
 * What «leave these places out» means for one share (waShares()): null — nothing of it is left out (as before 1.95.0);
 * else `whole` (the share is on the list: not looked for anywhere), `on` (the left-out places it lies on or is set to:
 * pools by name, «array» once for the array — what the page names as «partly left out»), `measurable` (a du or a map may
 * walk what is left of it) and `measure` (the path they walk instead of /mnt/user/<share>, which would cross the left-out
 * part: its one pool still looked at — null: none or more than one, not measured, «at least» what ZFS knows).
 * A left-out disk may hold any share's leftovers (as a sleeping one: 1.85.0) — not an exclusive share's, whose
 * /mnt/user path is its pool.
 *
 * @param list<string> $hidden the left-out roots (pools, array disks) among $roots
 */
function waShareSkip(string $name, bool $whole, array $hidden, array $roots, string $primary, ?string $secondary, bool $exclusive, array $onPools,
                     array $onDisks, array $unknown, string $mnt = '/mnt'): ?array
{
    if ($whole) {
        return ['whole' => true, 'on' => [], 'measurable' => false, 'measure' => null];
    }
    $on = [];
    $crossed = false;
    foreach ($hidden as $root) {
        if (($roots[$root]['kind'] ?? '') === 'disk') {
            $crossed = $crossed || !$exclusive;
            if (in_array('array', [$primary, $secondary], true) && !in_array('array', $on, true)) {
                $on[] = 'array';
            }
        } elseif ($root === $primary || $root === $secondary) {
            $on[] = $root;
            $crossed = true;
        }
    }
    if (!$crossed) {
        return null;
    }
    // what is left to walk: one awake pool and nothing on a disk (a sleeping one may still hold some: not measured either)
    $one = count($onPools) === 1 && !$onDisks && !$unknown ? "$mnt/{$onPools[0]}/$name" : null;
    return ['whole' => false, 'on' => $on, 'measurable' => $one !== null, 'measure' => $one];
}

/** The share Docker keeps its app data in (Settings → Docker) */
function waAppdataShare(): ?string
{
    $path = readCfg('/boot/config/docker.cfg')['DOCKER_APP_CONFIG_PATH'] ?? '/mnt/user/appdata/';
    return preg_match('#^/mnt/[^/]+/([^/]+)#', $path, $m) ? $m[1] : null;
}

/**
 * First folder level of shares that live on a single pool only (appdata,
 * system, domains …). Array shares are skipped: listing them wakes disks.
 */
function waFolders(array $shares, array $roots, array $asleep, array $datasets, array $consumers, ?string $appdata): array
{
    $result = [];
    foreach ($shares as $share) {
        $st = $share['storage'];
        if ($st['use_cache'] !== 'only' || $st['primary'] === 'array' || ($asleep[$st['primary']] ?? false)
            || !empty($share['skip']) || officeRootSkipped((string) $st['primary'])) {
            continue;                   // … or left out by the user (skipplaces.php): its folders aren't listed
        }
        $base = $st['real'] ?? "/mnt/{$st['primary']}/{$share['name']}";
        $entries = @scandir($base);
        if ($entries === false) {
            continue;
        }
        $list = [];
        $files = 0;
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = "$base/$entry";
            if (!is_dir($full) || is_link($full)) {
                $files++;
                continue;
            }
            if (count($list) >= WA_FOLDER_LIMIT) {
                break;
            }
            $usedBy = [];
            foreach ($consumers as $c) {
                $s = waShareOfPath($c['path'], $roots);
                if ($s && $s['share'] === $share['name'] && $s['rest'] !== ''
                    && explode('/', $s['rest'])[0] === $entry) {
                    $usedBy[] = $c;
                }
            }
            $ds = "{$st['primary']}/{$share['name']}/$entry";
            $list[] = [
                'name'     => $entry,
                'path'     => "/mnt/user/{$share['name']}/$entry",
                'real'     => $full,
                'dataset'  => isset($datasets[$ds]) ? $ds : null,
                'size'     => isset($datasets[$ds]) ? ['bytes' => $datasets[$ds]['used'], 'source' => 'zfs'] : null,
                'modified' => @filemtime($full) ?: null,
                'used_by'  => $usedBy,
            ];
        }
        $result[] = [
            'share'   => $share['name'],
            'base'    => $base,
            'appdata' => $share['name'] === $appdata,
            'files'   => $files,
            'folders' => $list,
            'cut'     => count($list) >= WA_FOLDER_LIMIT,
        ];
    }
    return $result;
}

// --------------------------------------------------------------------- docker

/** Every container, inspected — through houseDocker(): her look runs in the agent's round (B15: a silent Docker, none) */
function waContainers(): array
{
    if (!bin('docker') || !file_exists('/var/run/docker.sock')) {
        return [];
    }
    [$exit, $ids] = houseDocker(['ps', '-aq', '--no-trunc']);
    $ids = array_values(array_filter(array_map('trim', explode("\n", $ids))));
    if ($exit !== 0 || !$ids) {
        return [];
    }
    [$exit, $out] = houseDocker(array_merge(['inspect'], $ids));
    $data = json_decode($out, true);
    if ($exit !== 0 || !is_array($data)) {
        return [];
    }
    $autostart = [];
    foreach (@file(WA_AUTOSTART, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $name = strtok(trim($line), ' ');
        if ($name) {
            $autostart[$name] = true;
        }
    }

    $containers = [];
    foreach ($data as $c) {
        $name = ltrim((string) ($c['Name'] ?? ''), '/');
        $labels = $c['Config']['Labels'] ?? [];
        $project = $labels['com.docker.compose.project'] ?? null;
        $template = WA_TEMPLATES . "/my-$name.xml";
        $networks = [];
        foreach ((array) ($c['NetworkSettings']['Networks'] ?? []) as $net => $info) {
            $networks[] = ['name' => $net, 'ip' => ($info['IPAddress'] ?? '') ?: null];
        }
        $ports = [];
        foreach ((array) ($c['NetworkSettings']['Ports'] ?? []) as $port => $bindings) {
            foreach ((array) $bindings as $b) {
                $ports[] = ['container' => $port, 'host' => $b['HostPort'] ?? null, 'ip' => $b['HostIp'] ?? null];
            }
        }
        $mounts = [];
        foreach ((array) ($c['Mounts'] ?? []) as $m) {
            $mounts[] = [
                'type'   => $m['Type'] ?? 'bind',
                'source' => $m['Source'] ?? ($m['Name'] ?? ''),
                'dest'   => $m['Destination'] ?? '',
                'rw'     => (bool) ($m['RW'] ?? true),
            ];
        }
        $containers[] = [
            'name'       => $name,
            'image'      => $c['Config']['Image'] ?? '',
            'state'      => $c['State']['Status'] ?? 'unknown',
            'started'    => isset($c['State']['StartedAt']) ? (strtotime($c['State']['StartedAt']) ?: null) : null,
            'managed'    => $project ? 'compose' : (is_file($template) ? 'template' : 'other'),
            'template'   => is_file($template) ? $template : null,
            'compose'    => $project ? [
                'project' => $project,
                'files'   => array_values(array_filter(explode(',', $labels['com.docker.compose.project.config_files'] ?? ''))),
                'service' => $labels['com.docker.compose.service'] ?? null,
            ] : null,
            'autostart'  => isset($autostart[$name]),
            'restart'    => $c['HostConfig']['RestartPolicy']['Name'] ?? '',
            'privileged' => (bool) ($c['HostConfig']['Privileged'] ?? false),
            'network'    => $c['HostConfig']['NetworkMode'] ?? '',
            'networks'   => $networks,
            'ports'      => $ports,
            'mounts'     => $mounts,
            'webui'      => $labels['net.unraid.docker.webui'] ?? null,
            'icon'       => $labels['net.unraid.docker.icon'] ?? null,
        ];
    }
    usort($containers, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $containers;
}

function waComposeProjects(array $containers): array
{
    $projects = [];
    foreach (glob(WA_COMPOSE . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $name = trim((string) @file_get_contents("$dir/name")) ?: basename($dir);
        $project = trim((string) @file_get_contents("$dir/project_name")) ?: $name;
        $where = $dir;
        $indirect = trim((string) @file_get_contents("$dir/indirect"));
        if ($indirect !== '' && is_dir($indirect)) {
            $where = $indirect;
        }
        $files = [];
        foreach (['compose.yaml', 'compose.yml', 'docker-compose.yml', 'docker-compose.yaml',
                  'compose.override.yaml', 'compose.override.yml', 'docker-compose.override.yml', 'docker-compose.override.yaml'] as $f) {
            if (is_file("$where/$f")) {
                $files[] = "$where/$f";
            }
        }
        // host paths mentioned in the compose files (also when the stack is down); services whose image is
        // built here (build:) — Compose Manager's update only pulls, so they need a rebuild
        $paths = $build = [];
        foreach ($files as $f) {
            $text = (string) @file_get_contents($f);
            preg_match_all('#(?<![\w$}])(/mnt/[^\s:"\'\#,\]]+)#', $text, $m);
            foreach ($m[1] as $p) {
                $paths[rtrim($p, '/')] = true;
            }
            $build = array_merge($build, waComposeBuilds($text));
        }
        $members = [];
        foreach ($containers as $c) {
            if (($c['compose']['project'] ?? null) === $project) {
                $members[] = ['name' => $c['name'], 'state' => $c['state']];
            }
        }
        $envPath = trim((string) @file_get_contents("$dir/envpath"));
        $projects[] = [
            'name'       => $name,
            'project'    => $project,
            'dir'        => $dir,
            'folder'     => $where,
            'files'      => $files,
            'build'      => array_values(array_unique($build)),
            'builds'     => $build || trim((string) @file_get_contents("$dir/has_build")) === '1',   // Compose Manager's own note
            'env_file'   => $envPath !== '' && is_file($envPath) ? $envPath : null,
            'env'        => is_file("$where/.env"),
            'autostart'  => trim((string) @file_get_contents("$dir/autostart")) === 'true',
            'containers' => $members,
            'paths'      => array_keys($paths),
        ];
    }
    return $projects;
}

/**
 * The services of a compose file that build their image (a key build: in the service) — a plain look at the
 * indentation, no YAML parser: top-level services:, its children are the services, their keys one level deeper.
 *
 * @return list<string>
 */
function waComposeBuilds(string $text): array
{
    $out = [];
    $inServices = false;
    $svcIndent = $keyIndent = null;
    $svc = null;
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        if (trim($line) === '' || preg_match('/^\s*#/', $line)) {
            continue;
        }
        $indent = strlen($line) - strlen(ltrim($line, ' '));
        if ($indent === 0) {
            $inServices = (bool) preg_match('/^services:\s*(#.*)?$/', $line);
            $svcIndent = $svc = null;
            continue;
        }
        if (!$inServices) {
            continue;
        }
        $svcIndent ??= $indent;
        if ($indent === $svcIndent) {
            $svc = preg_match('/^\s*["\']?([A-Za-z0-9][A-Za-z0-9._-]*)["\']?:\s*(#.*)?$/D', $line, $m) ? $m[1] : null;
            $keyIndent = null;
        } elseif ($svc !== null && $indent > $svcIndent) {
            $keyIndent ??= $indent;
            if ($indent === $keyIndent && preg_match('/^\s*["\']?build["\']?\s*:/', $line)) {
                $out[$svc] = true;
            }
        }
    }
    return array_keys($out);
}

function waTemplates(array $containers): array
{
    $names = array_flip(array_column($containers, 'name'));
    $templates = [];
    foreach (glob(WA_TEMPLATES . '/*.xml') ?: [] as $file) {
        $xml = (string) @file_get_contents($file);
        $name = preg_match('#<Name>([^<]*)</Name>#', $xml, $m) ? html_entity_decode(trim($m[1])) : basename($file, '.xml');
        $repo = preg_match('#<Repository>([^<]*)</Repository>#', $xml, $m) ? html_entity_decode(trim($m[1])) : null;
        preg_match_all('#<Config[^>]*Type="Path"[^>]*>([^<]*)</Config>#', $xml, $m);
        $templates[] = [
            'file'      => $file,
            'name'      => $name,
            'image'     => $repo,
            'container' => isset($names[$name]),
            'paths'     => array_values(array_filter(array_map(fn ($p) => html_entity_decode(trim($p)), $m[1]))),
        ];
    }
    usort($templates, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $templates;
}

// --------------------------------------------------------------------- VMs

function waVms(array $roots, array $asleep): array
{
    $virsh = bin('virsh');
    if (!$virsh || !file_exists('/var/run/libvirt/libvirt-sock')) {
        return [];
    }
    [$exit, $out] = run([$virsh, 'list', '--all'], 20);
    if ($exit !== 0) {
        return [];
    }
    $snapCounts = [];
    foreach (glob(WA_LIBVIRT . '/qemu/snapshotdb/*/snapshots.db') ?: [] as $db) {
        $snapCounts[basename(dirname($db))] = count((array) json_decode((string) @file_get_contents($db), true));
    }
    $vms = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^\s*(\d+|-)\s+(\S+)\s+(.+?)\s*$/', $line, $m) && $m[2] !== 'Name') {
            $vms[] = waVm($m[2], $m[3], $snapCounts[$m[2]] ?? 0, $roots, $asleep);
        }
    }
    return $vms;
}

/** Everything about one VM that matters for running it — and for moving it to another server */
function waVm(string $name, string $state, int $snapshots, array $roots, array $asleep): array
{
    $xmlFile = WA_LIBVIRT . "/qemu/$name.xml";
    $xml = (string) @file_get_contents($xmlFile);
    $dom = $xml !== '' ? @simplexml_load_string($xml) : false;
    $attr = fn ($node, string $a) => $node ? ((string) ($node[$a] ?? '')) ?: null : null;

    $uuid = $dom ? (string) $dom->uuid : null;
    $os = $dom ? $dom->os : null;
    $loader = $os && $os->loader ? (string) $os->loader : null;
    $nvram = $os && $os->nvram ? (string) $os->nvram : null;
    $template = null;
    if ($dom) {
        foreach ($dom->xpath('//*[local-name()="vmtemplate"]') ?: [] as $t) {
            $template = ['name' => $attr($t, 'name'), 'os' => $attr($t, 'os')];
        }
    }
    $osName = strtolower(($template['os'] ?? '') . ' ' . ($template['name'] ?? ''));
    $tpm = null;
    if ($dom && $dom->devices->tpm) {
        $t = $dom->devices->tpm;
        $dir = $uuid ? WA_LIBVIRT . "/qemu/swtpm/tpm-states/$uuid" : null;
        $tpm = ['model' => $attr($t, 'model'), 'version' => $attr($t->backend, 'version'),
                'state' => $dir && is_dir($dir) ? $dir : null];
    }
    $disks = [];
    if ($dom) {
        foreach ($dom->devices->disk as $d) {
            $src = $attr($d->source, 'file') ?? $attr($d->source, 'dev');
            if (!$src) {
                continue;
            }
            $readable = waPathExists($src, $roots, $asleep) === true;      // never wake a sleeping disk for this
            $disks[] = ['device' => $attr($d, 'device') ?? 'disk', 'source' => $src, 'target' => $attr($d->target, 'dev'),
                        'bus' => $attr($d->target, 'bus'), 'format' => $attr($d->driver, 'type'),
                        ...waBackup($src),
                        'chain' => $readable && $attr($d->driver, 'type') === 'qcow2' ? waBackingChain($src) : []]
                       + ($readable ? waFileSizes($src) : ['bytes' => null, 'allocated' => null, 'sparse' => false]);
        }
    }
    $nets = waVmNets($dom);
    $passthrough = $dom ? count($dom->devices->hostdev) : 0;
    $vnc = null;
    if ($dom) {
        foreach ($dom->devices->graphics as $g) {
            $vnc = ($attr($g, 'type') ?? 'vnc') . (($attr($g, 'port') ?? '-1') !== '-1' ? ':' . $attr($g, 'port') : '');
        }
    }
    // NVRAM copies the VM snapshots left behind: <uuid>S<time>_VARS…
    $nvramCopies = $uuid ? count(glob(WA_LIBVIRT . "/qemu/nvram/{$uuid}S*") ?: []) : 0;
    $memory = $dom && (string) $dom->memory !== '' ? (int) $dom->memory * (strtolower($attr($dom->memory, 'unit') ?? 'kib') === 'kib' ? 1024 : 1) : null;
    return [
        'name'        => $name,
        'state'       => $state,
        'running'     => $state === 'running',
        'autostart'   => is_link(WA_LIBVIRT . "/qemu/autostart/$name.xml") || is_file(WA_LIBVIRT . "/qemu/autostart/$name.xml"),
        'uuid'        => $uuid ?: null,
        'description' => $dom ? trim((string) $dom->description) ?: null : null,
        'os'          => str_contains($osName, 'windows') ? 'windows' : (preg_match('/linux|debian|ubuntu|fedora|arch|centos|alma|rocky|mint|nix/', $osName) ? 'linux' : ($template['os'] ?? null)),
        'template'    => $template['name'] ?? null,
        'machine'     => $os ? $attr($os->type, 'machine') : null,
        'firmware'    => $loader ? (str_contains($loader, 'OVMF') || str_contains($loader, 'ovmf') ? 'uefi' : 'other') : 'bios',
        'secure_boot' => $loader !== null && str_contains($loader, 'secboot'),
        'loader'      => $loader,
        'nvram'       => $nvram,
        'nvram_copies' => $nvramCopies,
        'tpm'         => $tpm,
        'xml'         => is_file($xmlFile) ? $xmlFile : null,
        'cpus'        => $dom && (string) $dom->vcpu !== '' ? (int) $dom->vcpu : null,
        'memory'      => $memory,
        'disks'       => $disks,
        'networks'    => $nets,
        'cpu_migratable' => waVmCpuMigratable($dom),
        'passthrough' => $passthrough,
        'graphics'    => $vnc,
        'snapshots'   => $snapshots,
        'config_backup' => backupProtection(WA_LIBVIRT),
        'config_backup_note' => backupProtectionNote(backupProtectionInfo(WA_LIBVIRT)),
        'agent'       => $state === 'running' ? waVmAgent($name) : null,
    ];
}

/**
 * A VM's network interfaces from its libvirt XML: MAC, what it hangs on (bridge, network or device) and the NIC model
 * (`virtio`, `virtio-net`, `e1000` …).
 *
 * @param \SimpleXMLElement|false $dom
 * @return list<array{mac: ?string, source: ?string, model: ?string}>
 */
function waVmNets($dom): array
{
    $attr = fn ($node, string $a) => $node ? ((string) ($node[$a] ?? '')) ?: null : null;
    $nets = [];
    if ($dom) {
        foreach ($dom->devices->interface as $i) {
            $nets[] = ['mac' => $attr($i->mac, 'address'), 'source' => $attr($i->source, 'bridge') ?? $attr($i->source, 'network') ?? $attr($i->source, 'dev'),
                       'model' => $attr($i->model, 'type')];
        }
    }
    return $nets;
}

/**
 * The VMs (running or not) with a NIC of Unraid's «Network Model: virtio-net» (`<model type='virtio-net'/>`): QEMU's
 * virtio NIC without vhost, every packet through the QEMU process — on a large server (2026-10-08, iperf3) a single stream
 * capped at 2.2 Gbit/s, the same VMs with `virtio` (vhost-net in the kernel) did 93. A performance hint for Ms.
 * Dustdevil's «If I were you …» (`vm_netmodel`), names sorted.
 *
 * @param list<array> $vms waVms()
 * @return list<string>
 */
function waVmNetModel(array $vms): array
{
    $names = [];
    foreach ($vms as $vm) {
        foreach ((array) ($vm['networks'] ?? []) as $n) {
            if (is_array($n) && ($n['model'] ?? null) === 'virtio-net' && is_string($vm['name'] ?? null)) {
                $names[] = $vm['name'];
                break;
            }
        }
    }
    sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values(array_unique($names));
}

/**
 * Unraid's «Migratable» (VM form, beside «CPU Mode», only for Host Passthrough; Custom.form.php sets `cpumigrate = on`
 * for new VMs): `<cpu mode='host-passthrough' migratable='on'>` in the VM's XML. libvirt then hides the CPU features
 * that would stand in a live migration's way (invtsc …) — no RAM or CPU cost, but the guest sees fewer capabilities
 * (performance, timers); libvirt itself says it only makes a migration safe between identical hosts. True only for that
 * exact pair (no attribute, «off», another mode: false).
 *
 * @param \SimpleXMLElement|false $dom
 */
function waVmCpuMigratable($dom): bool
{
    if (!$dom || !$dom->cpu) {
        return false;
    }
    return (string) ($dom->cpu['mode'] ?? '') === 'host-passthrough' && (string) ($dom->cpu['migratable'] ?? '') === 'on';
}

/**
 * The VMs (running or not) with Host Passthrough and «Migratable» On (waVmCpuMigratable()): nobody moves VMs between
 * servers with Unraid — Off gives the guest the whole CPU. A performance hint for Ms. Dustdevil's «If I were you …»
 * (`vm_migratable`), names sorted.
 *
 * @param list<array> $vms waVms()
 * @return list<string>
 */
function waVmMigratable(array $vms): array
{
    $names = [];
    foreach ($vms as $vm) {
        if (is_array($vm) && ($vm['cpu_migratable'] ?? false) === true && is_string($vm['name'] ?? null) && $vm['name'] !== '') {
            $names[] = $vm['name'];
        }
    }
    sort($names, SORT_NATURAL | SORT_FLAG_CASE);
    return array_values(array_unique($names));
}

/**
 * Whether the QEMU guest agent answers inside a running VM: libvirt's status file in RAM
 * (WA_LIBVIRT_RUN/<name>.xml, the live XML — what `virsh dumpxml` shows) has its channel's
 * state. While it is connected, Unraid's `virsh shutdown` at the array stop goes through the
 * agent; otherwise it is the ACPI power button, which an idle Windows with its display off
 * likes to ignore. connected | disconnected | none (no agent channel) | null (not known).
 */
function waVmAgent(string $name, string $dir = WA_LIBVIRT_RUN): ?string
{
    if ($name === '' || str_contains($name, '/') || $name[0] === '.') {
        return null;
    }
    $file = "$dir/$name.xml";
    if (!is_file($file) || is_link($file) || (int) @filesize($file) > 1024 * 1024) {
        return null;
    }
    return waVmAgentState((string) @file_get_contents($file));
}

/** The guest agent's channel state in a VM's live (status) XML: connected | disconnected | none, null when unreadable */
function waVmAgentState(string $xml): ?string
{
    $dom = $xml !== '' ? @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET) : false;
    if (!$dom) {
        return null;
    }
    $state = 'none';
    foreach ($dom->xpath('//*[local-name()="channel"]/*[local-name()="target"][@name="org.qemu.guest_agent.0"]') ?: [] as $t) {
        $state = (string) ($t['state'] ?? '') === 'connected' ? 'connected' : 'disconnected';
    }
    return $state;
}

/**
 * The files a qcow2 disk is built on (an overlay from a VM snapshot sits on
 * its base). Only the header is read; at most a few levels.
 */
function waBackingChain(string $file): array
{
    $chain = [];
    for ($i = 0; $i < 8; $i++) {
        $h = @fopen($file, 'rb');
        $head = $h ? (string) fread($h, 32) : '';
        if (strlen($head) < 20 || substr($head, 0, 4) !== "QFI\xfb") {
            $h && fclose($h);
            break;
        }
        $offset = unpack('J', substr($head, 8, 8))[1];
        $size = unpack('N', substr($head, 16, 4))[1];
        $name = null;
        if ($offset > 0 && $size > 0 && $size < 4096 && fseek($h, $offset) === 0) {
            $name = (string) fread($h, $size);
        }
        fclose($h);
        if (!$name) {
            break;
        }
        $next = $name[0] === '/' ? $name : dirname($file) . '/' . $name;
        $chain[] = ['path' => $next, 'exists' => file_exists($next), ...waBackup($next)]
                 + (is_file($next) ? waFileSizes($next) : ['bytes' => null, 'allocated' => null, 'sparse' => false]);
        $file = $next;
        if (!is_file($file)) {
            break;
        }
    }
    return $chain;
}

/** A sparse disk file is far bigger than what it holds when its apparent size is at least this many times the allocated … */
const WA_SPARSE_RATIO = 4;
/** … and the difference at least this much (200 GB): below that the holes cost Kopia minutes once, not hours */
const WA_SPARSE_GAP = 200 * 1000 * 1000 * 1000;

/**
 * A VM disk file's two sizes: what it is (`bytes`, st_size — a sparse vdisk's full virtual size, what
 * Kopia reads at its first upload, the holes as zeros) and what it takes on its pool or disk
 * (`allocated`, st_blocks × 512; on ZFS after compression, which only makes the gap larger), and
 * whether the gap is worth a word (`sparse`, waSparseDisk()). One stat, never a read; the caller
 * makes sure the file lies on an awake disk.
 *
 * @return array{bytes: ?int, allocated: ?int, sparse: bool}
 */
function waFileSizes(string $file): array
{
    $st = @stat($file);
    if ($st === false) {
        return ['bytes' => null, 'allocated' => null, 'sparse' => false];
    }
    $bytes = (int) $st['size'];
    $allocated = isset($st['blocks']) && (int) $st['blocks'] >= 0 ? (int) $st['blocks'] * 512 : null;
    return ['bytes' => $bytes, 'allocated' => $allocated, 'sparse' => waSparseDisk($bytes, $allocated)];
}

/**
 * Is a disk file far bigger than what it holds — big enough that Kopia's first upload of it (the
 * holes read as zeros: a 1.6 TB vdisk holding 21 GB was 2.7 hours on a large server, 2026-10-07) is worth
 * Ms. Dustdevil's word? Apparent at least WA_SPARSE_RATIO times the allocated size AND the gap at
 * least WA_SPARSE_GAP: a 250 GB vdisk half used is normal (an hour at most, once), a 1.6 TB one
 * holding 21 GB isn't. Either size unknown: no.
 */
function waSparseDisk(?int $apparent, ?int $allocated): bool
{
    if ($apparent === null || $allocated === null || $apparent <= 0) {
        return false;
    }
    return $apparent >= WA_SPARSE_RATIO * max(1, $allocated) && $apparent - $allocated >= WA_SPARSE_GAP;
}

/**
 * What /boot really is: the classic USB stick (vfat), or — since Unraid 7 —
 * a boot pool on internal disks, e.g. a ZFS mirror over partitions of two
 * SSDs, started from their EFI partitions.
 */
function waBoot(): array
{
    $mount = null;
    foreach (mountTable() as $m) {
        if ($m['mount'] === '/boot') {
            $mount = $m;
        }
    }
    $var = readCfg(WA_VAR_INI);
    $boot = ['fs' => $mount['fs'] ?? null, 'source' => $mount['source'] ?? null, 'kind' => 'other', 'pool' => null,
             'layout' => null, 'state' => null, 'devices' => [], 'efi' => [],
             'guid' => $var['flashGUID'] ?? null, 'vendor' => trim(($var['flashVendor'] ?? '') . ' ' . ($var['flashProduct'] ?? '')) ?: null];
    // what the license is bound to: the TPM of this mainboard (Unraid 7) or the boot stick's GUID
    $reg = $var['regGUID'] ?? '';
    $boot['license'] = $reg === '' ? null
        : ($reg === ($var['tpmGUID'] ?? '') ? 'tpm' : ($reg === ($var['flashGUID'] ?? '') ? 'flash' : 'other'));
    $boot['license_file'] = $var['regFILE'] ?? null;
    $disk = function (string $dev): array {
        $part = basename($dev);
        $base = preg_replace('/(?<=[a-z])\d+$|(?<=\d)p\d+$/', '', $part);
        $sys = "/sys/block/$base";
        return ['dev' => $part, 'disk' => $base,
                'model' => trim((string) @file_get_contents("$sys/device/model")) ?: null,
                'bytes' => (int) @file_get_contents("$sys/size") * 512 ?: null,
                'usb' => str_contains((string) @realpath($sys), '/usb')];
    };
    if (($mount['fs'] ?? '') === 'zfs') {
        $boot['kind'] = 'pool';
        $boot['pool'] = strtok((string) $mount['source'], '/');
        [$exit, $out] = run(['zpool', 'status', '-P', $boot['pool']], 20);
        if ($exit === 0) {
            if (preg_match('/^\s*state:\s*(\S+)/m', $out, $x)) {
                $boot['state'] = $x[1];
            }
            if (preg_match('/^\s+(mirror|raidz\d?)-\d+\s/m', $out, $x)) {
                $boot['layout'] = $x[1];
            }
            preg_match_all('#^\s+(/dev/\S+)\s+(\S+)#m', $out, $x, PREG_SET_ORDER);
            foreach ($x as $d) {
                $boot['devices'][] = $disk($d[1]) + ['state' => $d[2]];
            }
            $boot['layout'] ??= count($boot['devices']) > 1 ? 'stripe' : 'single';
        }
        // the EFI partitions next to the pool members start the server
        foreach ($boot['devices'] as $d) {
            foreach (glob("/sys/block/{$d['disk']}/{$d['disk']}*") ?: [] as $p) {
                $dev = '/dev/' . basename($p);
                [$e, $label] = run(['blkid', '-s', 'LABEL', '-o', 'value', $dev], 5);
                if ($e === 0 && trim($label) === 'EFI') {
                    $boot['efi'][] = basename($p);
                }
            }
        }
    } elseif (($mount['fs'] ?? '') === 'vfat' && $mount['source']) {
        $d = $disk($mount['source']);
        $boot['kind'] = $d['usb'] ? 'usb' : 'internal';
        $boot['devices'][] = $d;
    }
    return $boot;
}

// --------------------------------------------------------------------- where things are

/**
 * The places that matter when something breaks or moves to another server:
 * Unraid's own configuration, Docker templates and compose stacks, the VM
 * configuration in libvirt.img, user scripts, this office. Each with its
 * backup protection (as Mr. Backup's engine would treat it). What lives in RAM
 * and is built anew at every start from the flash carries its source's
 * protection, never «not backed up» for nothing to back up (the office's code,
 * libvirt.img's contents, waCronPlace(), waDockerImage()). $cron: unused since
 * the cron place counts its own rows (kept for the callers).
 */
function waLocations(array $vms, array $cron): array
{
    $item = function (string $id, string $path, array $extra = []): array {
        $exists = file_exists($path);
        $count = null;
        if ($exists && is_dir($path) && isset($extra['glob'])) {
            $count = count(glob("$path/{$extra['glob']}") ?: []);
        }
        unset($extra['glob']);
        return ['id' => $id, 'path' => $path, 'exists' => $exists, 'dir' => $exists && is_dir($path),
                'bytes' => $exists && is_file($path) ? (int) @filesize($path) : null, 'count' => $extra['count'] ?? $count,
                ...waBackup($path)] + $extra;
    };
    $docker = readCfg('/boot/config/docker.cfg');
    $domain = readCfg('/boot/config/domain.cfg');
    $groups = [];

    $groups[] = ['id' => 'unraid', 'boot' => waBoot(), 'items' => array_values(array_filter([
        $item('flash_config', '/boot/config'),
        $item('super_dat', '/boot/config/super.dat'),
        $item('disk_cfg', '/boot/config/disk.cfg'),
        $item('network_cfg', '/boot/config/network.cfg'),
        $item('ident_cfg', '/boot/config/ident.cfg'),
        $item('share_cfgs', WA_SHARES_DIR, ['glob' => '*.cfg']),
        $item('users', '/boot/config/passwd'),
        $item('smb_users', '/boot/config/smbpasswd'),
        is_dir('/boot/config/ssh') ? $item('ssh', '/boot/config/ssh') : null,
        is_dir('/boot/config/wireguard') ? $item('wireguard', '/boot/config/wireguard', ['glob' => '*.conf']) : null,
        $item('plugins', WA_PLUGINS, ['glob' => '*.plg']),
        $item('syslog', '/var/log/syslog', ['ram' => true]),
    ]))];

    $templates = $item('docker_templates', WA_TEMPLATES, ['glob' => 'my-*.xml']);
    $templates['files'] = array_map('basename', glob(WA_TEMPLATES . '/my-*.xml') ?: []);
    $groups[] = ['id' => 'docker', 'items' => array_values(array_filter([
        $templates,
        $item('docker_cfg', '/boot/config/docker.cfg'),
        !empty($docker['DOCKER_IMAGE_FILE']) ? waDockerImage($item('docker_image', rtrim($docker['DOCKER_IMAGE_FILE'], '/'),
            ['note' => ($docker['DOCKER_IMAGE_TYPE'] ?? '') === 'folder' ? 'folder' : 'image']), waDockerVolumes(), $templates) : null,
        !empty($docker['DOCKER_APP_CONFIG_PATH']) ? $item('appdata', rtrim($docker['DOCKER_APP_CONFIG_PATH'], '/')) : null,
    ]))];

    $stacks = [];
    foreach (glob(WA_COMPOSE . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $indirect = trim((string) @file_get_contents("$dir/indirect"));
        $where = $indirect !== '' && is_dir($indirect) ? $indirect : $dir;
        $files = [];
        foreach (['compose.yaml', 'compose.yml', 'docker-compose.yml', 'docker-compose.yaml', 'compose.override.yaml',
                  'compose.override.yml', 'docker-compose.override.yml', 'docker-compose.override.yaml', '.env'] as $f) {
            if (is_file("$where/$f")) {
                $files[] = ['path' => "$where/$f", ...waBackup("$where/$f")];
            }
        }
        $stacks[] = ['name' => trim((string) @file_get_contents("$dir/name")) ?: basename($dir), 'dir' => $dir,
                     'indirect' => $indirect !== '' ? $indirect : null, 'files' => $files, ...waBackup($dir)];
    }
    $groups[] = ['id' => 'compose', 'items' => [$item('compose_projects', WA_COMPOSE, ['glob' => '*'])], 'stacks' => $stacks];

    $groups[] = ['id' => 'vms', 'items' => array_values(array_filter([
        $item('domain_cfg', '/boot/config/domain.cfg'),
        // what libvirt.img holds is protected as /etc/libvirt is (the engine archives it into the backup place), not
        // by the image file's share (the truth review T16)
        !empty($domain['IMAGE_FILE']) ? [...$item('libvirt_img', $domain['IMAGE_FILE'], ['mounted' => WA_LIBVIRT]), ...waBackup(WA_LIBVIRT)] : null,
        $item('vm_xml', WA_LIBVIRT . '/qemu', ['glob' => '*.xml']),
        $item('vm_nvram', WA_LIBVIRT . '/qemu/nvram', ['glob' => '*_VARS*.fd']),
        $item('vm_tpm', WA_LIBVIRT . '/qemu/swtpm/tpm-states', ['glob' => '*']),
        $item('vm_snapshotdb', WA_LIBVIRT . '/qemu/snapshotdb', ['glob' => '*']),
        !empty($domain['DOMAINDIR']) ? $item('vm_domains', rtrim($domain['DOMAINDIR'], '/')) : null,
        !empty($domain['MEDIADIR']) ? $item('vm_isos', rtrim($domain['MEDIADIR'], '/')) : null,
    ])), 'vms' => count($vms)];

    $groups[] = waCronPlace($item);

    $groups[] = ['id' => 'scripts', 'items' => [
        $item('user_scripts', WA_SCRIPTS, ['glob' => '*']),
        $item('user_scripts_schedule', WA_SCRIPTS_JSON),
    ]];

    $groups[] = ['id' => 'office', 'items' => array_values(array_filter([
        // the code lives in RAM: Unraid installs it anew at every start from the plugin on the flash - protected as that is
        [...$item('office_dir', OFFICE_DIR), ...waBackup(WA_PLUGINS . '/unraid-secretary-office.plg')],
        // the data folder as the user set it (the agent may reach it on its pool directly: DATA_DIR)
        $item('office_data', DATA_DIR_USER),
        is_dir(BACKUP_DATA_DIR) ? $item('backup_data', DATA_DIR_USER . '/unraid-backup') : null,
        is_dir(BACKUP_DATA_DIR . '/dumps') ? $item('backup_dumps', DATA_DIR_USER . '/unraid-backup/dumps', ['glob' => '[0-9]*']) : null,
    ]))];
    return $groups;
}

/**
 * Docker's own data (docker.img or its folder): what lies in it comes back by pulling the images again, as the templates
 * on the flash name them — nothing to back up there, protected as the templates are (`rebuilt`). Unless Docker volumes
 * lie in it (`volumes`: what `docker volume ls` counts; null while Docker can't be asked): their data never comes back by
 * pulling, so the place keeps its own share's protection.
 */
function waDockerImage(array $item, ?int $volumes, array $templates): array
{
    $item['volumes'] = $volumes;
    if ($volumes === 0) {
        $item = ['backup' => $templates['backup'] ?? null, 'backup_note' => $templates['backup_note'] ?? null, 'rebuilt' => true] + $item;
    }
    return $item;
}

/** How many Docker volumes there are (local ones live in docker.img or its folder), or null when Docker can't be asked */
function waDockerVolumes(): ?int
{
    if (!bin('docker') || !file_exists('/var/run/docker.sock')) {
        return null;
    }
    [$exit, $out] = houseDocker(['volume', 'ls', '-q', '--filter', 'driver=local']);
    return $exit === 0 ? count(array_filter(array_map('trim', explode("\n", $out)))) : null;
}

/** Where the cron place looks (tests pass their own folders) */
const WA_CRON_PATHS = ['plugins' => WA_PLUGINS, 'installed' => '/var/log/plugins', 'cron_d' => '/etc/cron.d',
                       'crontab' => '/var/spool/cron/crontabs/root'];
/** dcron's signal to reload (update_cron writes it, crond deletes it): no crontab */
const WA_CRON_SIGNAL = 'cron.update';

/**
 * The place «Cron jobs» as it really is — one unit throughout: the head and the RAM rows count job lines (the head = what
 * crond reads: /etc/cron.d + root's own crontab), the flash row counts files (`unit`).
 *   cron_files  the *.cron files update_cron takes (dynamix's and installed plugins' — `left_out`: those of no installed
 *               plugin), on the flash: protected as the flash is
 *   cron_d      RAM, built anew at every start: `root` by update_cron from those files, a plugin's own file by its plugin
 *               (`plugins`: file => plugin — a plugin of that name, or one whose .plg names the file) — nothing to back
 *               up, protected as its source on the flash. Only a file nothing on the flash puts back (`stray`) is lost at
 *               a restart: then and only then «not backed up»
 *   crontab     root's own (crontab -e): Unraid's default lines (run-parts, `defaults`) come back with Unraid; lines whose
 *               program lies in a plugin's folder (`plugin_lines`, `plugins`) are the plugin's; only the others (`own`)
 *               are gone at a restart — then «not backed up», else no label (nothing to back up)
 * $item: waLocations()'s maker of a row.
 */
function waCronPlace(callable $item, array $paths = WA_CRON_PATHS): array
{
    $installed = [];
    foreach (glob($paths['installed'] . '/*.plg') ?: [] as $plg) {
        $installed[basename($plg, '.plg')] = $plg;
    }
    $taken = $left = [];
    foreach (glob($paths['plugins'] . '/*/*.cron') ?: [] as $f) {
        $plugin = basename(dirname($f));
        if ($plugin === 'dynamix' || isset($installed[$plugin])) {
            $taken[] = $plugin . '/' . basename($f);
        } else {
            $left[] = $plugin . '/' . basename($f);
        }
    }
    $files = [...$item('cron_files', $paths['plugins']), 'count' => count($taken), 'unit' => 'files', 'files' => $taken, 'left_out' => count($left)];
    $source = ['backup' => $files['backup'] ?? null, 'backup_note' => $files['backup_note'] ?? null];

    $norm = fn (string $s): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower($s));
    $jobs = 0;
    $plugins = $stray = [];
    foreach (glob($paths['cron_d'] . '/*') ?: [] as $f) {
        $name = basename($f);
        if ($name === WA_CRON_SIGNAL || !is_file($f)) {
            continue;
        }
        $jobs += count(waCronParse((string) @file_get_contents($f, false, null, 0, 1 << 20)));
        if ($name === 'root') {
            continue;
        }
        $by = null;
        foreach ($installed as $p => $plg) {
            if ($norm($p) === $norm($name) || str_contains((string) @file_get_contents($plg, false, null, 0, 1 << 20), "cron.d/$name")) {
                $by = $p;
                break;
            }
        }
        if ($by === null) {
            $stray[] = $name;
        } else {
            $plugins[$name] = $by;
        }
    }
    $cronD = [...$item('cron_d', $paths['cron_d']), 'count' => $jobs, 'unit' => 'jobs', 'rebuilt' => true, 'plugins' => $plugins, 'stray' => $stray];
    $cronD = ($stray ? ['backup' => 'none', 'backup_note' => null] : $source) + $cronD;

    $tab = $item('crontab', $paths['crontab'], ['unit' => 'jobs']);
    $lines = waCronParse(is_file($paths['crontab']) ? (string) @file_get_contents($paths['crontab'], false, null, 0, 1 << 20) : '');
    $defaults = $own = 0;
    $byPlugin = [];
    foreach ($lines as $l) {
        $program = waCronProgram($l['command']) ?? '';
        if (preg_match('#^(?:/usr/bin/)?run-parts\s+/etc/cron\.(?:hourly|daily|weekly|monthly)/?(?:\s|$)#', $l['command'])) {
            $defaults++;
        } elseif (preg_match('#^(?:/usr/local/emhttp/plugins|/boot/config/plugins)/([A-Za-z0-9._+-]{1,100})/#', $program, $m)) {
            $byPlugin[$m[1]] = ($byPlugin[$m[1]] ?? 0) + 1;
        } else {
            $own++;
        }
    }
    $tab = ['backup' => $own ? 'none' : null, 'backup_note' => null, 'count' => count($lines), 'defaults' => $defaults, 'own' => $own,
            'plugin_lines' => array_sum($byPlugin), 'plugins' => array_keys($byPlugin)] + $tab;
    $jobs += count($lines);
    return ['id' => 'cron', 'jobs' => $jobs, 'items' => [$files, $cronD, $tab]];
}

// --------------------------------------------------------------------- users & network shares

function waUsers(): array
{
    $smb = [];
    foreach (@file('/boot/config/smbpasswd', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $name = explode(':', $line)[0] ?? '';
        if ($name !== '') {
            $smb[$name] = true;
        }
    }
    $users = [];
    foreach (@file('/etc/passwd', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = explode(':', $line);
        if (count($f) >= 5 && (int) $f[2] >= 1000 && (int) $f[2] < 60000) {
            $users[] = ['name' => $f[0], 'uid' => (int) $f[2], 'description' => $f[4], 'smb' => isset($smb[$f[0]])];
        }
    }
    return $users;
}

function waSmb(): array
{
    $ident = readCfg('/boot/config/ident.cfg');
    $share = readCfg('/boot/config/share.cfg');
    $extra = (string) @file_get_contents('/boot/config/smb-extra.conf', false, null, 0, 8192);
    $custom = json_decode((string) @file_get_contents(WA_PLUGINS . '/custom.smb.shares/shares.json'), true);

    $sessions = [];
    $smbstatus = bin('smbstatus');
    if ($smbstatus) {
        [$exit, $out] = run([$smbstatus, '-j'], 20);
        $data = $exit === 0 ? json_decode($out, true) : null;
        if (is_array($data)) {
            foreach ((array) ($data['sessions'] ?? []) as $id => $s) {
                $sessions[$id] = [
                    'user'    => $s['username'] ?? '?',
                    'machine' => $s['remote_machine'] ?? '?',
                    'since'   => isset($s['creation_time']) ? (strtotime($s['creation_time']) ?: null) : null,
                    'dialect' => $s['session_dialect'] ?? null,
                    'shares'  => [],
                ];
            }
            foreach ((array) ($data['tcons'] ?? []) as $t) {
                $sid = $t['session_id'] ?? null;
                if ($sid !== null && isset($sessions[$sid])) {
                    $sessions[$sid]['shares'][] = ['share' => $t['service'] ?? '?',
                        'since' => isset($t['connected_at']) ? (strtotime($t['connected_at']) ?: null) : null];
                }
            }
        }
    }
    return [
        'enabled'   => ($share['shareSMBEnabled'] ?? 'yes') !== 'no',
        'workgroup' => $ident['WORKGROUP'] ?? null,
        'security'  => $ident['SECURITY'] ?? null,
        'fruit'     => ($ident['enableFruit'] ?? '') === 'yes',
        'netbios'   => ($ident['USE_NETBIOS'] ?? '') === 'yes',
        'wsd'       => ($ident['USE_WSD'] ?? '') === 'yes',
        'extra'     => trim($extra),
        'custom'    => is_array($custom) ? array_values($custom) : [],
        'sessions'  => array_values($sessions),
    ];
}

function waNfs(): array
{
    $share = readCfg('/boot/config/share.cfg');
    $exports = [];
    foreach (@file('/etc/exports', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '' && $line[0] !== '#') {
            $exports[] = $line;
        }
    }
    return ['enabled' => ($share['shareNFSEnabled'] ?? 'no') === 'yes', 'exports' => $exports];
}

// --------------------------------------------------------------------- scripts & cron

/**
 * Does a path exist? Only looked at where no disk wakes up: /boot, pools and
 * exclusive shares. Anything else (array disks, wildcards) stays null = unknown.
 */
function waPathExists(string $path, array $roots, array $asleep): ?bool
{
    if (str_contains($path, '*') || str_contains($path, '$')) {
        return null;
    }
    if (str_starts_with($path, '/boot/')) {
        return file_exists($path);
    }
    if (!preg_match('#^/mnt/([^/]+)/([^/]+)#', $path, $m)) {
        return null;
    }
    if ($m[1] === 'user') {
        $real = officeUnraidPath($path);            // an exclusive share: Unraid's link to its pool (src/place.php)
        if ($real === $path || !preg_match('#^/mnt/([^/]+)/#', $real, $p) || ($asleep[$p[1]] ?? false)) {
            return null;
        }
        return file_exists($real);
    }
    if (($roots[$m[1]]['kind'] ?? '') === 'pool' && !($asleep[$m[1]] ?? false)) {
        return file_exists($path);
    }
    return null;
}

function waUserScripts(array $roots, array $asleep): array
{
    $schedule = json_decode((string) @file_get_contents(WA_SCRIPTS_JSON), true) ?: [];
    $scripts = [];
    foreach (glob(WA_SCRIPTS . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        $id = basename($dir);
        $file = "$dir/script";
        $text = (string) @file_get_contents($file, false, null, 0, WA_SCRIPT_BYTES);
        $plan = $schedule[$file] ?? [];
        $description = trim((string) @file_get_contents("$dir/description"));
        if ($description === '' && preg_match('/^#\s*description=(.*)$/m', $text, $m)) {
            $description = trim($m[1]);
        }
        preg_match_all('#(?<![\w$}])(/(?:mnt|boot)/[^\s"\'`;|&<>(){}$]+)#', $text, $m);
        $refs = [];
        foreach (array_unique(array_map(fn ($p) => rtrim($p, '/.,;:'), $m[1])) as $path) {
            $refs[] = ['path' => $path, 'exists' => waPathExists($path, $roots, $asleep)];
        }

        $running = false;
        $pid = (int) @file_get_contents(WA_SCRIPTS_TMP . "/running/$id");
        if ($pid > 1 && is_dir("/proc/$pid")) {
            $running = true;
        }
        $log = WA_SCRIPTS_TMP . "/tmpScripts/$id/log.txt";
        $scripts[] = [
            'id'          => $id,
            'name'        => trim((string) @file_get_contents("$dir/name")) ?: $id,
            'description' => $description,
            'file'        => $file,
            'size'        => (int) @filesize($file),
            'text'        => $text,
            'cut'         => @filesize($file) > WA_SCRIPT_BYTES,
            'frequency'   => $plan['frequency'] ?? 'disabled',
            'cron'        => trim((string) ($plan['custom'] ?? '')) ?: null,
            'running'     => $running,
            'stale'       => !$running && is_file(WA_SCRIPTS_TMP . "/running/$id"),
            'last_run'    => @filemtime($log) ?: null,
            'refs'        => array_slice($refs, 0, 40),
            'missing'     => count(array_filter($refs, fn ($r) => $r['exists'] === false)),
        ];
    }
    usort($scripts, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $scripts;
}

/**
 * The cron jobs: root's own crontab (`crontab -l`) and /etc/cron.d's files (Unraid's own, /etc/cron.d/root,
 * among them). A line whose program lay in a plugin's folder and is gone (`gone`: the plugin) is a
 * leftover of a removed plugin — it only fails, quietly; she tells it (order, not security).
 */
function waCron(): array
{
    $jobs = [];
    $parse = function (string $source, string $text) use (&$jobs): void {
        foreach (waCronParse($text) as $l) {
            $program = waCronProgram($l['command']);
            $gone = $program === null ? null : waCronGone($program);
            $jobs[] = ['source' => $source, 'title' => $l['title'], 'schedule' => $l['schedule'], 'command' => $l['command'],
                       'gone' => $gone, 'program' => $gone === null ? null : $program];
        }
    };
    [$exit, $out] = run(['crontab', '-l'], 10);
    if ($exit === 0) {
        $parse('crontab', $out);
    }
    foreach (glob('/etc/cron.d/*') ?: [] as $file) {
        $parse($file, (string) @file_get_contents($file));
    }
    return $jobs;
}

/**
 * A crontab's job lines: its time (five fields or an @word), its command, and the comment line right above it as its
 * title (Unraid's «# Generated … schedule:»)
 *
 * @return list<array{title: ?string, schedule: string, command: string}>
 */
function waCronParse(string $text): array
{
    $out = [];
    $title = null;
    foreach (explode("\n", $text) as $line) {
        $line = trim($line);
        if ($line === '') {
            $title = null;
            continue;
        }
        if ($line[0] === '#') {
            if (preg_match('/^#\s*(?:Generated\s+)?(.+?)(?:\s+schedule)?:?\s*$/i', $line, $m)) {
                $title = $m[1];
            }
            continue;
        }
        if (preg_match('/^(@\w+)\s+(.+)$/', $line, $m) || preg_match('/^(\S+\s+\S+\s+\S+\s+\S+\s+\S+)\s+(.+)$/', $line, $m)) {
            $out[] = ['title' => $title, 'schedule' => $m[1], 'command' => $m[2]];
        }
        $title = null;
    }
    return $out;
}

/**
 * The program a cron command starts, when it is an absolute path: its first word — or, behind an
 * interpreter or a wrapper (bash, php, nice …), the script it runs. Null when it can't be told (a
 * command name, inline code like `sh -c …`).
 */
function waCronProgram(string $command): ?string
{
    preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $command, $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $runners = ['sh', 'bash', 'dash', 'php', 'php-cgi', 'python', 'python3', 'perl', 'nice', 'ionice', 'nohup', 'timeout', 'env', 'exec'];
    foreach ($m as $t) {
        $word = (string) ($t[1] ?? $t[2] ?? $t[3] ?? '');
        if ($word === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $word) || preg_match('/^\d+[smhd]?$/D', $word)) {
            continue;                       // VAR=value, timeout's seconds
        }
        if ($word === '-c' || $word === '-r') {
            return null;                    // inline code
        }
        if ($word[0] === '-' || in_array(basename($word), $runners, true)) {
            continue;                       // an interpreter and its options
        }
        return str_starts_with($word, '/') ? $word : null;
    }
    return null;
}

/**
 * The plugin whose folder a program lay in when it is gone there (/usr/local/emhttp/plugins/<p>/ or
 * /boot/config/plugins/<p>/), else null. Never a path under /mnt (a disk would wake) or one with odd
 * characters (it goes into the command she shows, between single quotes).
 */
function waCronGone(string $path, ?callable $exists = null): ?string
{
    if (str_starts_with($path, '/mnt/') || str_contains($path, '/../') || !preg_match('#^[A-Za-z0-9_./+@-]{1,300}$#D', $path)
        || !preg_match('#^(?:/usr/local/emhttp/plugins|/boot/config/plugins)/([A-Za-z0-9._+-]{1,100})/#', $path, $p)) {
        return null;
    }
    return ($exists ?? 'file_exists')($path) ? null : $p[1];
}

// --------------------------------------------------------------------- backups

/** Places that look like backups — configured ones and educated guesses */
function waBackups(array $containers, array $scripts, array $backupScript): array
{
    $found = [];

    if ($backupScript['found']) {
        $s = $backupScript['settings'];
        $found[] = ['kind' => 'unraid-backup', 'title' => 'unraid-backup',
            'paths' => array_values(array_filter([$backupScript['dir'], $backupScript['mount_root']])),
            'detail' => array_filter([
                'running'   => $backupScript['running'],
                'since'     => $backupScript['since'],
                'step'      => $backupScript['step'],
                'prefix'    => $backupScript['prefix'],
                'retention' => $s['retention'] ?? null,
            ], fn ($v) => $v !== null && $v !== false)];
    }

    $ab = json_decode((string) @file_get_contents(WA_PLUGINS . '/appdata.backup/config.json'), true);
    if (is_array($ab)) {
        $found[] = ['kind' => 'appdata.backup', 'title' => 'Appdata Backup',
            'paths' => array_values(array_filter([$ab['destination'] ?? null])),
            'detail' => array_filter([
                'sources'   => is_array($ab['allowedSources'] ?? null) ? implode(', ', $ab['allowedSources']) : ($ab['allowedSources'] ?? null),
                'frequency' => $ab['backupFrequency'] ?? null,
                'keep_min'  => $ab['keepMinBackups'] ?? null,
                'max_days'  => $ab['deleteBackupsOlderThan'] ?? null,
            ])];
    }

    $vb = readCfg(WA_PLUGINS . '/vmbackup/user.cfg');
    if ($vb) {
        $found[] = ['kind' => 'vmbackup', 'title' => 'VM Backup',
            'paths' => array_values(array_filter([$vb['backup_location'] ?? null])),
            'detail' => array_filter([
                'enabled' => ($vb['enabled'] ?? '0') === '1' ? 'yes' : 'no',
                'vms'     => ($vb['backup_all_vms'] ?? '0') === '1' ? '*' : ($vb['vms_to_backup'] ?? null),
                'keep'    => $vb['number_of_backups_to_keep'] ?? null,
            ])];
    }

    foreach ($containers as $c) {
        $image = strtolower($c['image']);
        $kind = null;
        if (str_contains($image, 'kopia')) {
            $kind = 'kopia';
        } elseif (str_contains($image, 'timemachine')) {
            $kind = 'timemachine';
        } elseif (preg_match('/restic|borg|duplicati|duplicacy|rclone|urbackup|syncthing/', $image)) {
            $kind = 'backup-app';
        } elseif (preg_match('/backup/i', $c['name'])) {
            $kind = 'container';
        }
        if ($kind) {
            $paths = [];
            foreach ($c['mounts'] as $m) {
                if (str_starts_with($m['source'], '/mnt/')) {
                    $paths[] = $m['source'];
                }
            }
            $found[] = ['kind' => $kind, 'title' => $c['name'], 'paths' => $paths, 'detail' => ['image' => $c['image'], 'state' => $c['state']]];
        }
    }

    foreach ($scripts as $s) {
        if (preg_match('/backup|sicherung|rsync|kopia|restic|borg|rclone/i', $s['name'])) {
            $found[] = ['kind' => 'script', 'title' => $s['name'],
                'paths' => array_values(array_filter(array_column($s['refs'], 'path'), fn ($p) => str_starts_with($p, '/mnt/'))),
                'detail' => array_filter(['frequency' => $s['frequency'], 'cron' => $s['cron']])];
        }
    }

    foreach (array_merge(glob(WA_SHARES_DIR . '/*.cfg') ?: []) as $file) {
        $name = basename($file, '.cfg');
        if (preg_match('/backup|sicherung|time.?machine/i', $name) && officeShareExists($name)) {
            $found[] = ['kind' => 'share', 'title' => $name, 'paths' => ["/mnt/user/$name"], 'detail' => []];
        }
    }

    $snapshots = readJson(deskFile('snapshot'));
    if ($snapshots) {
        $n = 0;
        foreach (array_merge($snapshots['zfs']['snapshots'] ?? [], $snapshots['btrfs']['snapshots'] ?? []) as $s) {
            $n += empty($s['docker']) ? 1 : 0;
        }
        $found[] = ['kind' => 'snapshots', 'title' => 'Ms. Snapshot', 'paths' => [], 'detail' => ['count' => $n]];
    }
    return $found;
}

// --------------------------------------------------------------------- advice ("If I were you …")

/**
 * What Ms. Dustdevil needs for her advice beyond what the tour knows
 * anyway: a few of Unraid's settings, read from its own files only (no disk
 * wakes up). The page turns these and the rest of the state into tips —
 * operational ones; security advice (shares open to everyone, Telnet, FTP,
 * privileged containers, the CPU's protection) is the night watchman's.
 *
 * @param array $shares what waShares() found (with $roots and $asleep of the same tour)
 * @param array $vms        what waVms() found
 * @param array $containers what waContainers() found
 */
function waAdvice(array $shares, array $roots, array $asleep, array $vms = [], array $containers = []): array
{
    $share = readCfg('/boot/config/share.cfg');
    $disk = readCfg('/boot/config/disk.cfg');
    $docker = readCfg('/boot/config/docker.cfg');
    $domain = readCfg('/boot/config/domain.cfg');
    $syslog = readCfg('/boot/config/rsyslog.cfg');
    $ups = readCfg('/boot/config/plugins/dynamix.apcupsd/dynamix.apcupsd.cfg');
    $shareOf = fn (string $path): ?string => preg_match('~^/mnt/user0?/([^/]+)~', $path, $m) ? $m[1] : null;
    // disks set to never spin down on their own ("-1": the default below applies)
    $never = 0;
    foreach ($disk as $key => $value) {
        if (str_starts_with($key, 'diskSpindownDelay.') && $value === '0') {
            $never++;
        }
    }
    return [
        'mover_schedule' => trim((string) ($share['shareMoverSchedule'] ?? '')) ?: null,
        // where Docker and the VMs keep their things: best on a pool, not the array
        'system_shares'  => array_values(array_unique(array_filter([
            $shareOf((string) ($docker['DOCKER_APP_CONFIG_PATH'] ?? '/mnt/user/appdata')),
            $shareOf((string) ($docker['DOCKER_IMAGE_FILE'] ?? '')),
            $shareOf((string) ($domain['IMAGE_FILE'] ?? '')),
            $shareOf((string) ($domain['DOMAINDIR'] ?? '')),
        ]))),
        'spindown'       => ['default' => (string) ($disk['spindownDelay'] ?? '0'), 'never' => $never],
        'ups'            => ($ups['SERVICE'] ?? 'disable') === 'enable'
            || (bool) array_filter(array_keys(housePlugins()), fn ($n) => str_contains(strtolower($n), 'nut')),
        // kept after a crash: mirrored to the flash or sent to a syslog server (this one's own share too)
        // Unraid 7.3's internal boot: the boot device is a disk (type Boot), not a USB stick (type Flash) — no stick to wear
        'boot_internal'  => (readCfg('/var/local/emhttp/disks.ini', true)['flash']['type'] ?? '') === 'Boot',
        'syslog_kept'    => ($syslog['syslog_flash'] ?? '') !== '' || trim((string) ($syslog['remote_server'] ?? '')) !== '',
        'exclusive'      => waExclusive($shares, $roots, $asleep, $share),
        'vm_stop'        => waVmStop($domain, readCfg(WA_VAR_INI)),
        'vm_netmodel'    => waVmNetModel($vms),
        'vm_migratable'  => waVmMigratable($vms),
        'write_method'   => waWriteMethod($disk, readCfg(disksIniFile(), true), $shares,
            is_file(WA_PLUGINS . '/' . WA_TURBO . '.plg') ? readCfg(WA_PLUGINS . '/' . WA_TURBO . '/settings.ini') : null),
    ];
}

/**
 * «Tunable (md_write_method)» (Settings → Disk Settings; disk.cfg `md_write_method`: `auto`, `0` read/modify/write,
 * `1` reconstruct write). Unraid 7.3.3's help: «Auto selects read/modify/write». A write to a parity array then reads
 * the old block and parity first — only the target disk and parity spin; reconstruct write («turbo write») reads every
 * other data disk instead: much faster, but every array disk spins. Squid's «CA Auto Turbo Write Mode» switches by the
 * number of spun-down disks (installed: ca.turbo.plg; its settings.ini `enabled="yes"` — default `no`).
 *
 * Her tip (the page's rows): `keep` — nothing writes straight to the array (pools first, the mover later): read/modify/
 * write is right; `turbo` — shares write straight to the array: turbo write for big copies, or the plugin. None without
 * parity or with fewer than two data disks (nothing to choose), with reconstruct write set, or the plugin switching.
 *
 * @param array<string, string>                $disk     disk.cfg
 * @param array<string, array<string, string>> $disksIni disks.ini by section
 * @param list<array>                          $shares   waShares()
 * @param array<string, string>|null           $turbo    the plugin's settings.ini, null when it isn't installed
 * @return array{method: string, parity: int, data: int, direct: list<string>, pooled: int, sleep: bool, plugin: ?string, tip: ?string}
 */
function waWriteMethod(array $disk, array $disksIni, array $shares, ?array $turbo): array
{
    $method = match (trim((string) ($disk['md_write_method'] ?? ''))) { '1' => 'reconstruct', '0' => 'rmw', default => 'auto' };
    $parity = $data = 0;
    foreach ($disksIni as $d) {
        if (!is_array($d) || ($d['device'] ?? '') === '') {
            continue;
        }
        $parity += ($d['type'] ?? '') === 'Parity' ? 1 : 0;
        $data += ($d['type'] ?? '') === 'Data' ? 1 : 0;
    }
    $direct = [];
    $pooled = 0;
    foreach ($shares as $s) {
        $st = $s['storage'] ?? [];
        if (!empty($st['missing'])) {
            continue;
        }
        if (($st['primary'] ?? 'array') === 'array') {
            $direct[] = (string) $s['name'];
        } elseif (($st['secondary'] ?? null) === 'array') {
            $pooled++;
        }
    }
    // disks spin down: a default delay, or one of their own (diskSpindownDelay.N: -1 the default, 0 never)
    $sleep = trim((string) ($disk['spindownDelay'] ?? '0')) !== '0';
    foreach ($disk as $key => $value) {
        if (str_starts_with((string) $key, 'diskSpindownDelay.') && preg_match('/^[1-9]\d{0,4}$/D', (string) $value)) {
            $sleep = true;
        }
    }
    $plugin = $turbo === null ? null : (($turbo['enabled'] ?? 'no') === 'yes' ? 'auto' : 'off');
    $tip = $parity > 0 && $data >= 2 && $method !== 'reconstruct' && $plugin !== 'auto' ? ($direct ? 'turbo' : 'keep') : null;
    return ['method' => $method, 'parity' => $parity, 'data' => $data, 'direct' => $direct, 'pooled' => $pooled,
            'sleep' => $sleep, 'plugin' => $plugin, 'tip' => $tip];
}

/**
 * How the array stop treats VMs (/etc/rc.d/rc.libvirt): each running VM is asked to shut down
 * (`virsh shutdown` — the guest agent when it answers, else the ACPI power button), then Unraid
 * waits up to the VM shutdown time-out (domain.cfg TIMEOUT, Settings → VM Manager; empty = 60 s)
 * and switches off hard (`virsh destroy`) what still runs. The disk shutdown time-out (var.ini
 * shutdownTimeout, Settings → Disk Settings; empty = 90 s) must stay above it.
 *
 * @return array{timeout: int, disk_timeout: int}
 */
function waVmStop(array $domain, array $var): array
{
    $n = fn ($v, int $default): int => preg_match('/^\d{1,6}$/D', trim((string) $v)) && (int) $v > 0 ? (int) $v : $default;
    return ['timeout' => $n($domain['TIMEOUT'] ?? '', 60), 'disk_timeout' => $n($var['shutdownTimeout'] ?? '', 90)];
}

/**
 * Exclusive shares (Settings → Global Share Settings → Permit exclusive shares,
 * `shareUserExclusive` in share.cfg, changed only with the array stopped):
 * /mnt/user/<share> becomes a symlink to /mnt/<pool>/<share>, past Unraid's
 * FUSE layer (shfs). Unraid 7.3.2's help names three conditions — primary
 * storage a pool, secondary storage none, the share on a single volume — and
 * emhttpd decides at array start; shares.ini says `exclusive="yes|no"`, never why.
 *
 * Cheap on purpose: only what the tour knows anyway — share.cfg, the shares'
 * settings and shares.ini (in $shares), and which awake pools and disks have a
 * top folder of the share's name (waShares' is_dir; sleeping ones are never
 * looked at, they are listed in `asleep`). No system.LOCATIONS, no du.
 *
 * @param array $shares   waShares()
 * @param array $roots    waStorageRoots()
 * @param array $asleep   sleepingDisks() (or [] right after waking them)
 * @param array $shareCfg /boot/config/share.cfg
 * @return array{permitted: bool, ready: list<string>, unclear: list<string>,
 *               elsewhere: list<array{name: string, pool: string, where: list<string>}>,
 *               overflow: list<array{name: string, pool: string, secondary: string, where: list<string>}>,
 *               asleep: list<string>}
 *   ready      not permitted: would become exclusive once it is (on their pool only, as far as seen)
 *   unclear    permitted, on their pool only as far as seen, and still Unraid says no
 *   elsewhere  permitted, settings qualify, but a folder of the share lies on another pool or disk too (`where`)
 *   overflow   data meant to live on the pool (mover: secondary → primary) — only the secondary storage stands in the way
 */
function waExclusive(array $shares, array $roots, array $asleep, array $shareCfg): array
{
    $permitted = ($shareCfg['shareUserExclusive'] ?? 'no') === 'yes';
    $out = ['permitted' => $permitted, 'ready' => [], 'unclear' => [], 'elsewhere' => [], 'overflow' => [],
            'asleep' => array_values(array_filter(array_map('strval', array_keys($roots)), fn ($r) => $asleep[$r] ?? false))];
    if (($shareCfg['shareUser'] ?? 'e') === '-') {
        return $out;        // user shares off: there is no /mnt/user
    }
    foreach ($shares as $s) {
        $name = (string) $s['name'];          // a numeric share name comes out of array_keys() as an int
        $st = $s['storage'] ?? [];
        $pool = (string) ($st['primary'] ?? 'array');
        if (!empty($st['exclusive']) || !empty($st['missing']) || ($roots[$pool]['kind'] ?? '') !== 'pool' || !empty($s['skip'])) {
            continue;                   // a share left out (wholly or partly) isn't looked at enough to advise on it
        }
        $onPool = in_array($pool, $st['pools'] ?? [], true);
        $where = array_values(array_diff(array_merge($st['pools'] ?? [], $st['disks'] ?? []), [$pool]));
        if (($st['use_cache'] ?? '') === 'only') {
            if ($where) {
                if ($permitted) {
                    $out['elsewhere'][] = ['name' => $name, 'pool' => $pool, 'where' => $where];
                }
            } elseif ($onPool) {
                $out[$permitted ? 'unclear' : 'ready'][] = $name;
            }
        } elseif (($st['use_cache'] ?? '') === 'prefer' && ($st['secondary'] ?? null) !== null && $onPool) {
            $out['overflow'][] = ['name' => $name, 'pool' => $pool, 'secondary' => (string) $st['secondary'], 'where' => $where];
        }
    }
    return $out;
}

// --------------------------------------------------------------------- health: temperatures, SMART, fill level

const WA_SMART_DIR   = '/var/local/emhttp/smart';
const WA_SMART_BAD   = [5, 187, 197, 198];     // reallocated, uncorrectable, pending, offline uncorrectable
/** SATA: the raw values that say something when they GROW (true: the disk itself, Backblaze's five forerunners · false: the way to it, the cable). One
 *  list for the Night Watchman, who tells it, and Dr. Hippocrash, whose card his entry links to */
const WA_SMART_GROWS = [5 => true, 187 => true, 188 => true, 197 => true, 198 => true, 199 => false];
const WA_SMART_WATCH = [5, 187, 188, 197, 198, 199];

/**
 * What the array's resync is doing to each array disk (2026-10-08: a large server's first parity build showed as a
 * red «DISK_INVALID» — Unraid keeps that status on a parity disk until its first sync is through, and on a disk being
 * rebuilt). var.ini while `mdResyncPos` > 0: `mdResyncAction` «recon P» / «recon Q» builds parity / parity2, «recon <n>»
 * rebuilds a data disk — while a recon runs every array disk Unraid still calls invalid is the one being built —,
 * «clear» zeroes a new data disk (status DISK_NEW). A check («check P», «check») reads every disk and marks none: that
 * is the array's summary (waSystem). Percent as Unraid's status bar; the time to go as Unraid's statuscheck reckons it
 * from `mdResyncDb`/`mdResyncDt` (the last interval's blocks and seconds); `mdResyncDt` 0 = paused.
 *
 * @param array<string, string>                $var   var.ini
 * @param array<string, array<string, string>> $disks disks.ini by section
 * @return array<string, array{what: string, percent: ?float, eta: ?int, paused: bool}> by disk name
 */
function waBuilding(array $var, array $disks): array
{
    $pos = (int) ($var['mdResyncPos'] ?? 0);
    $action = preg_split('/\s+/', trim((string) ($var['mdResyncAction'] ?? ''))) ?: [];
    $kind = $action[0] ?? '';
    if ($pos <= 0 || !in_array($kind, ['recon', 'clear'], true)) {
        return [];
    }
    $size = (int) ($var['mdResyncSize'] ?? 0);
    $total = (int) ($var['mdResync'] ?? 0) ?: $size;
    $dt = (int) ($var['mdResyncDt'] ?? 0);
    $db = (int) ($var['mdResyncDb'] ?? 0);
    $eta = $dt > 0 && $db > 0 && $total > $pos ? (int) round($dt * (($total - $pos) / ($db / 100 + 1)) / 100) : null;
    $named = [];
    foreach (array_slice($action, 1) as $t) {
        if ($t === 'P') {
            $named[] = 'parity';
        } elseif ($t === 'Q') {
            $named[] = 'parity2';
        } elseif (preg_match('/^D?(\d+)$/', $t, $m)) {
            $named[] = 'disk' . $m[1];
        }
    }
    $out = [];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $type = $d['type'] ?? '';
        $status = (string) ($d['status'] ?? '');
        if (!in_array($type, ['Parity', 'Data'], true)) {
            continue;
        }
        if ($kind === 'clear') {
            if ($status !== 'DISK_NEW') {
                continue;
            }
            $what = 'clear';
        } elseif (in_array($name, $named, true) || str_starts_with($status, 'DISK_INVALID') || $status === 'DISK_DSBL_NEW') {
            $what = $type === 'Parity' ? 'parity' : 'rebuild';
        } else {
            continue;
        }
        $out[$name] = ['what' => $what, 'percent' => $size > 0 ? round($pos / $size * 100, 1) : null, 'eta' => $eta, 'paused' => $dt === 0];
    }
    return $out;
}

/**
 * Every disk Unraid knows (array, pools, boot, unassigned devices) with its
 * temperature against the threshold that applies to it, SMART findings and
 * how full it is. Only Unraid's own cached values are read — no disk wakes up.
 */
function waHealth(): array
{
    $dyn = readCfg('/boot/config/plugins/dynamix/dynamix.cfg', true)['display'] ?? [];   // thresholds live in [display]
    $diskCfg = readCfg('/boot/config/disk.cfg');
    $smartOne = readCfg('/boot/config/smart-one.cfg', true);
    $smartAll = readCfg('/boot/config/smart-all.cfg');
    $var = readCfg(WA_VAR_INI);
    $limits = [
        'hdd_hot'  => (int) ($dyn['hot'] ?? 45),    'hdd_max' => (int) ($dyn['max'] ?? 55),
        'ssd_hot'  => (int) ($dyn['hotssd'] ?? 60), 'ssd_max' => (int) ($dyn['maxssd'] ?? 70),
        'warning'  => (int) ($dyn['warning'] ?? 70), 'critical' => (int) ($dyn['critical'] ?? 90),
    ];
    $watchAll = waSmartList($smartAll['smEvents'] ?? '') ?: WA_SMART_WATCH;

    $devices = [];
    $byDevice = [];
    $disksIni = readCfg('/var/local/emhttp/disks.ini', true);
    $skipPools = officeSkipPoolNames();
    $building = waBuilding($var, $disksIni);                 // the array disk a resync builds right now (parity, a rebuild, a clear)
    $sources = [['array', $disksIni], ['unassigned', readCfg('/var/local/emhttp/devs.ini', true)]];
    foreach ($sources as [$origin, $entries]) {
        foreach ($entries as $name => $d) {
            $type = $d['type'] ?? ($origin === 'unassigned' ? 'Unassigned' : '');
            $dev = $d['device'] ?? '';
            if ($dev === '') {
                continue;
            }
            if (isset($byDevice[$dev])) {               // the same disk in two roles (e.g. pool and boot)
                $devices[$byDevice[$dev]]['roles'][] = $name;
                continue;
            }
            $id = $d['id'] ?? '';
            $rotational = ($d['rotational'] ?? '1') === '1';
            $one = $smartOne[$id] ?? [];
            $hot = (int) ($one['hotTemp'] ?? 0) ?: ($rotational ? $limits['hdd_hot'] : $limits['ssd_hot']);
            $max = (int) ($one['maxTemp'] ?? 0) ?: ($rotational ? $limits['hdd_max'] : $limits['ssd_max']);
            $temp = ctype_digit($d['temp'] ?? '') ? (int) $d['temp'] : null;

            // fill level and its thresholds: per array disk, per pool, global
            $size = num($d['fsSize'] ?? '');
            $free = num($d['fsFree'] ?? '');
            $pool = readCfg("/boot/config/pools/$name.cfg");
            $idx = $d['idx'] ?? '';
            $warn = (int) (($pool['diskWarning'] ?? '') ?: ($diskCfg["diskWarning.$idx"] ?? '') ?: $limits['warning']);
            $crit = (int) (($pool['diskCritical'] ?? '') ?: ($diskCfg["diskCritical.$idx"] ?? '') ?: $limits['critical']);

            $watch = waSmartList($one['smEvents'] ?? '') ?: $watchAll;
            $byDevice[$dev] = count($devices);
            $devices[] = [
                'name'       => $name,
                'roles'      => [],
                'origin'     => $origin,
                'skipped'    => $origin === 'array' && officeDiskSkipped((string) $name, $skipPools),   // holds only left-out places: never woken for a tour
                'type'       => $type,
                'device'     => $dev,
                'id'         => $id,
                'transport'  => $d['transport'] ?? '',
                'rotational' => $rotational,
                'asleep'     => diskAsleep($d),                  // an SSD in standby is not asleep for the office
                'status'     => $d['status'] ?? null,
                'building'   => $origin === 'array' ? ($building[$name] ?? null) : null,   // DISK_INVALID while this is set is no problem
                'errors'     => num($d['numErrors'] ?? '0'),
                'temp'       => $temp,
                'hot'        => $hot,
                'max'        => $max,
                'fill'       => $size > 0 ? round(($size - $free) / $size * 100, 1) : null,
                'size'       => $size > 0 ? $size * 1024 : null,
                'warn'       => $warn,
                'crit'       => $crit,
                'smart'      => waSmart(WA_SMART_DIR . "/$name", $watch),
            ];
        }
    }
    return [
        'limits'  => $limits,
        'devices' => $devices,
        'parity'  => [
            'checked' => num($var['sbSynced'] ?? '0') ?: null,
            'errors'  => num($var['sbSyncErrs'] ?? '0'),
        ] + waParity($disksIni, $building),
        'pools'   => waPoolRedundancy($disksIni, known: waPoolsKnown()),
    ];
}

/**
 * The array's protection as it is now (2.0.4: a parity disk that is there protects nothing while it is disabled, invalid or
 * being built). slots, present: as before, the places and those with a disk · assigned: places with a disk or one that is gone
 * (the empty second place is none) · works: that protect · off: those that don't, by name · emulated: data disks without a disk of their own, computed from parity (one of them uses up one parity disk) ·
 * left: how many disks more may fail, null without a parity disk
 *
 * @return array{slots: int, present: int, assigned: int, works: int, off: list<string>, emulated: list<string>, left: ?int}
 */
function waParity(array $disks, array $building): array
{
    $parity = array_filter($disks, fn ($d) => ($d['type'] ?? '') === 'Parity');
    $a = diskstateArray($disks, $building);
    return ['slots' => count($parity), 'present' => count(array_filter($parity, fn ($d) => ($d['device'] ?? '') !== '')),
            'assigned' => $a['slots'], 'works' => $a['works'], 'off' => $a['off'], 'emulated' => $a['emulated'], 'left' => $a['left']];
}

/** What the Night Watchman remembers of the btrfs devices (his state.json, read only): which were away, and what a clean scrub settled — one rule for both */
function waPoolsKnown(): array
{
    $d = (readJson(DATA_DIR . '/watchman/state.json') ?? [])['disks'] ?? null;
    return ['clean' => array_filter((array) ($d['clean'] ?? []), 'is_int'), 'away' => array_filter((array) ($d['away'] ?? []), 'is_array')];
}

/**
 * How many devices each pool can still lose now — what it is built for minus what has failed (agent/lib/diskstate.php), never
 * the layout alone: a mirror with one half gone can lose none. The part that can lose the least counts, special and dedup
 * devices too (without them the pool is gone). Array disks are covered by parity (diskstateArray()). $disks: disks.ini, for
 * the names Unraid gives the devices ($mounts, $sysBtrfs, $zpool, $stats: the tests' stand-ins; $known: waPoolsKnown()). $ask: only these ZFS
 * pools are asked (null: all) — Unraid's others stand in the list as not looked at.
 *
 * @return list<array{name: string, fs: string, layout: string, devices: int, tolerates: ?int, plan: ?int, lost: bool, filling: bool,
 *               out: list<array<string, mixed>>}>
 *   tolerates null: not known (a device is being filled or may lack what was written, a layout nobody knows; not looked at: `unread`, true for no answer, 'asleep') ·
 *   plan: as built · out: what doesn't work, `name` as Unraid calls it — or `former`, the letter a device had that is gone (another
 *   disk may have it by now), `nr` btrfs' number
 */
function waPoolRedundancy(array $disks = [], ?array $mounts = null, string $sysBtrfs = BTRFS_SYS, ?string $zpool = null, ?callable $stats = null, array $known = [], ?array $ask = null): array
{
    $stats ??= fn (string $mount): ?array => diskstateBtrfsStats(bin('btrfs') ?? 'btrfs', $mount, 20);
    $out = [];
    $zpool ??= bin('zpool');
    $zfs = $zpool !== null && $ask !== [] ? diskstateZpools(diskstateZpoolStatus($zpool, $ask ?? [], 30)) : null;
    foreach ($zfs ?? [] as $p) {
        if (!$p['devices'] || waArrayDiskPool($p['name'])) {
            continue;
        }
        $nameless = count(array_filter($p['bad'], fn ($m) => !$m['here']));
        $out[] = ['name' => $p['name'], 'fs' => 'zfs', 'layout' => $p['layout'], 'devices' => $p['devices'], 'tolerates' => $p['lost'] ? 0 : $p['left'],
                  'plan' => $p['plan'], 'lost' => $p['lost'], 'filling' => $p['filling'],
                  'out' => array_map(fn ($m) => waPoolOut($m['here'] ? $m['path'] : null, $p['name'], $disks, $nameless === 1, $m['path'] ?: $m['name']) + ['class' => $m['class'], 'state' => $m['state']], $p['bad'])];
    }
    // ZFS gave no answer, or wasn't asked: its pools by Unraid's list, not looked at — never left out without a word
    foreach ($zfs === null || $ask !== null ? $disks : [] as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if (($d['type'] ?? '') === 'Cache' && in_array($d['fsType'] ?? '', ['zfs', 'luks:zfs'], true) && ($d['fsStatus'] ?? '') === 'Mounted' && !str_contains($name, '~') && !isset($zfs[$name])) {
            $out[] = ['name' => $name, 'fs' => 'zfs', 'layout' => 'zfs', 'devices' => max(1, num($d['devices'] ?? '')), 'tolerates' => null, 'plan' => null, 'lost' => false,
                      'filling' => false, 'unread' => $ask !== null && array_filter(diskstatePlacesOf($name, $disks), 'diskAsleep') ? 'asleep' : true, 'out' => []];
        }
    }
    // btrfs: what the kernel says of it — /sys: every kind of chunk there is; its devices, asked of an awake pool only: the missing ones,
    // those whose writes failed. Asleep or no answer: not looked at, said so
    $btrfs = null;
    foreach ($mounts ?? mountTable() as $m) {
        if ($m['fs'] !== 'btrfs' || !preg_match('#^/mnt/([^/]+)$#', $m['mount'], $x) || preg_match('/^(disk\d+|user0?|disks|remotes|addons|rootshare)$/', $x[1])) {
            continue;
        }
        $btrfs ??= diskstateBtrfs($sysBtrfs);
        $dev = basename((string) (@readlink((string) $m['source']) ?: $m['source']));           // /dev/mapper/… is a link to dm-<n>, as /sys names it
        $fs = array_values(array_filter($btrfs, fn ($f) => in_array($dev, $f['devices'], true)))[0] ?? null;
        if ($fs === null) {
            continue;
        }
        $asleep = (bool) array_filter(diskstatePlacesOf($x[1], $disks), 'diskAsleep');
        $fs = diskstateBtrfsWith($fs, $asleep ? null : $stats($m['mount']), $known['clean'] ?? [], $known['away'] ?? []);
        $bad = array_filter($fs['members'] ?? [], fn ($d, $devid) => $d['missing'] || in_array($devid, $fs['behind'], true), ARRAY_FILTER_USE_BOTH);
        $out[] = ['name' => $x[1], 'fs' => 'btrfs', 'layout' => implode(' + ', $fs['data'] ?: $fs['profiles']), 'devices' => count($fs['members'] ?? $fs['devices']), 'tolerates' => $fs['left'],
                  'plan' => $fs['plan'], 'lost' => false, 'filling' => $fs['busy'],
                  'out' => array_values(array_map(fn ($devid) => waPoolOut($bad[$devid]['path'], $x[1], $disks, $fs['missing'] === 1 && $bad[$devid]['missing'], null, $devid)
                      + ['class' => 'data', 'state' => $bad[$devid]['missing'] ? 'MISSING' : 'BEHIND'], array_keys($bad)))] + ($fs['members'] === null ? ['unread' => $asleep ? 'asleep' : true] : []);
    }
    usort($out, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $out;
}

/** What to call a pool's device that doesn't work: {name}, or {former} / {nr} when nobody can name it. $path: where it is attached now (null: gone) */
function waPoolOut(?string $path, string $pool, array $disks, bool $one, ?string $former, ?int $nr = null): array
{
    $name = $path !== null ? diskstateDisk($path, $disks)['n'] ?? basename($path) : ($one ? diskstateEmptyPlace($pool, $disks) : null);
    return $name !== null ? ['name' => $name] : ($nr !== null ? ['name' => '', 'nr' => $nr] : ['name' => '', 'former' => basename((string) $former)]);
}

/**
 * A ZFS-formatted array disk: Unraid makes one pool per disk, named like the disk (disk1, disk2 …) — a single device
 * that the array's parity covers, not a pool of its own (a user's report, 2026-10-09: six «single, no redundancy» rows
 * for an array with parity). The btrfs ones are left out above by their mount point; pool names diskN are Unraid's.
 */
function waArrayDiskPool(string $name): bool
{
    return preg_match('/^disk\d+$/D', $name) === 1;
}

/** regDevs from var.ini: the device limit of the licence — a number, or unlimited (-1, 0, empty) → null */
function waLicenseLimit(string $regDevs): ?int
{
    return preg_match('/^\d+$/D', trim($regDevs)) && (int) $regDevs > 0 ? (int) $regDevs : null;
}

/** "5|187|188" → [5, 187, 188] */
function waSmartList(string $value): array
{
    return array_values(array_map('intval', array_filter(preg_split('/[|,\s]+/', $value), 'ctype_digit')));
}

/** Unraid's cached smartctl output: ATA attributes or the NVMe health log */
function waSmart(string $file, array $watch): ?array
{
    $text = (string) @file_get_contents($file);
    if ($text === '') {
        return null;
    }
    $smart = ['read' => @filemtime($file) ?: null, 'kind' => null, 'hours' => null, 'attributes' => [], 'nvme' => [], 'problems' => []];
    if (preg_match_all('/^\s*(\d+)\s+(\S+)\s+0x[0-9a-f]+\s+(\d+)\s+(\d+)\s+(\d+)\s+\S+\s+\S+\s+(\S+)\s+(.*)$/m', $text, $rows, PREG_SET_ORDER)) {
        $smart['kind'] = 'ata';
        foreach ($rows as [, $id, $name, $value, $worst, $thresh, $failed, $raw]) {
            $id = (int) $id;
            $rawNum = preg_match('/^\s*(\d+)/', $raw, $x) ? (int) $x[1] : 0;
            $smart['attributes'][] = ['id' => $id, 'name' => $name, 'value' => (int) $value, 'worst' => (int) $worst,
                'thresh' => (int) $thresh, 'failed' => $failed !== '-' ? $failed : null, 'raw' => trim($raw)];
            if ($id === 9) {
                $smart['hours'] = $rawNum;
            }
            if ($failed !== '-' && stripos($failed, 'past') !== false) {
                // In_the_past: the value once fell to the threshold and is fine again (often 190/194, a hot day) — a notice
                $smart['problems'][] = ['level' => 'notice', 'key' => 'failed_past', 'id' => $id, 'name' => $name, 'raw' => trim($raw)];
            } elseif ($failed !== '-') {
                $smart['problems'][] = ['level' => 'bad', 'key' => 'failing', 'id' => $id, 'name' => $name, 'raw' => trim($raw)];
            } elseif (in_array($id, $watch, true) && $rawNum > 0) {
                $smart['problems'][] = ['level' => in_array($id, WA_SMART_BAD, true) ? 'bad' : 'notice', 'key' => 'attribute',
                    'id' => $id, 'name' => $name, 'raw' => trim($raw)];
            }
        }
    }
    if (preg_match_all('/^([A-Za-z][A-Za-z .\/-]+?):\s+(.+)$/m', $text, $lines, PREG_SET_ORDER)) {
        $n = [];
        foreach ($lines as [, $k, $v]) {
            $n[trim($k)] = trim($v);
        }
        if (isset($n['Critical Warning']) || isset($n['Percentage Used'])) {
            $smart['kind'] = 'nvme';
            $int = fn (string $k) => isset($n[$k]) ? (int) str_replace([',', '%'], '', $n[$k]) : null;
            $smart['nvme'] = [
                'critical_warning' => $n['Critical Warning'] ?? null,
                'spare'            => $int('Available Spare'),
                'spare_threshold'  => $int('Available Spare Threshold'),
                'used'             => $int('Percentage Used'),
                'media_errors'     => $int('Media and Data Integrity Errors'),
                'unsafe_shutdowns' => $int('Unsafe Shutdowns'),
                'written'          => $n['Data Units Written'] ?? null,
            ];
            $smart['hours'] = $int('Power On Hours');
            $nv = $smart['nvme'];
            if ($nv['critical_warning'] !== null && hexdec($nv['critical_warning']) !== 0) {
                $smart['problems'][] = ['level' => 'bad', 'key' => 'nvme_warning', 'raw' => $nv['critical_warning']];
            }
            if ($nv['media_errors']) {
                $smart['problems'][] = ['level' => 'bad', 'key' => 'nvme_media', 'raw' => (string) $nv['media_errors']];
            }
            // below the drive's own threshold only; a threshold of 0 is none (virtual NVMe report 0 % / 0 %, Unraid 7.4 test VMs)
            if ($nv['spare'] !== null && $nv['spare_threshold'] && $nv['spare'] < $nv['spare_threshold']) {
                $smart['problems'][] = ['level' => 'bad', 'key' => 'nvme_spare', 'raw' => "{$nv['spare']}%"];
            }
            if ($nv['used'] !== null && $nv['used'] >= 80) {
                $smart['problems'][] = ['level' => $nv['used'] >= 100 ? 'bad' : 'notice', 'key' => 'nvme_worn', 'raw' => "{$nv['used']}%"];
            }
        }
    }
    return $smart;
}

/** Unread Unraid notifications (the bell in the web GUI) */
function waNotices(): array
{
    $list = [];
    foreach (glob('/tmp/notifications/unread/*.notify') ?: [] as $file) {
        $n = readCfg($file);
        $list[] = [
            'time'        => num($n['timestamp'] ?? '0') ?: (@filemtime($file) ?: null),
            'event'       => $n['event'] ?? '',
            'subject'     => $n['subject'] ?? basename($file, '.notify'),
            'description' => $n['description'] ?? '',
            'importance'  => $n['importance'] ?? 'normal',
            'link'        => $n['link'] ?? null,
        ];
    }
    usort($list, fn ($a, $b) => ($b['time'] ?? 0) <=> ($a['time'] ?? 0));
    return array_slice($list, 0, 200);
}

/** The Unraid license, as far as it is visible on the server */
function waLicense(): array
{
    $v = readCfg(WA_VAR_INI);
    // the GUID the license is registered to: the TPM's (Unraid 7) or the boot flash's
    $reg = $v['regGUID'] ?? '';
    $bound = $reg === '' ? 'flash' : ($reg === ($v['tpmGUID'] ?? '') ? 'tpm' : ($reg === ($v['flashGUID'] ?? '') ? 'flash' : 'other'));
    $guid = $reg !== '' ? $reg : ($v['flashGUID'] ?? '');
    $used = 0;
    foreach (['/var/local/emhttp/disks.ini', '/var/local/emhttp/devs.ini'] as $file) {
        foreach (readCfg($file, true) as $d) {
            if (($d['device'] ?? '') !== '' && ($d['type'] ?? '') !== 'Flash') {
                $used++;
            }
        }
    }
    return [
        'type'    => ($v['regTy'] ?? '') ?: null,
        'to'      => ($v['regTo'] ?? '') ?: null,
        'since'   => num($v['regTm'] ?? '') ?: null,
        'expires' => num($v['regExp'] ?? '') ?: null,
        'limit'   => waLicenseLimit((string) ($v['regDevs'] ?? '')),      // Lifetime/Pro say -1: unlimited, not «9 of -1»
        'devices' => $used,
        'guid'    => strlen($guid) > 8 ? substr($guid, 0, 4) . '…' . substr($guid, -4) : ($guid ?: null),
        'bound'   => $bound,
        'check'   => trim(($v['regCheck'] ?? '') . ' ' . ($v['regFlashCheck'] ?? '')) ?: null,
    ];
}

// --------------------------------------------------------------------- plugins & system

function waPlugins(): array
{
    $plugins = [];
    foreach (glob(WA_PLUGINS . '/*.plg') ?: [] as $file) {
        $head = (string) @file_get_contents($file, false, null, 0, 4096);
        $entity = function (string $key) use ($head): ?string {
            return preg_match('/<!ENTITY\s+' . $key . '\s+"([^"]*)"/i', $head, $m) ? $m[1] : null;
        };
        $version = $entity('version');
        if ($version === null && preg_match('/<PLUGIN[^>]*\sversion="([^"&]*)"/i', $head, $m)) {
            $version = $m[1];
        }
        $plugins[] = [
            'name'    => $entity('name') ?? basename($file, '.plg'),
            'file'    => basename($file),
            'version' => $version,
            'author'  => $entity('author'),
        ];
    }
    usort($plugins, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $plugins;
}

function waSystem(array $containers, array $vms, array $scripts, array $backupScript): array
{
    $var = readCfg(WA_VAR_INI);
    $scrubs = [];
    $zpool = bin('zpool');
    if ($zpool) {
        [$exit, $out] = run([$zpool, 'status'], 20);
        $pool = null;
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/^\s*pool:\s*(\S+)/', $line, $m)) {
                $pool = $m[1];
            } elseif ($pool && preg_match('/^\s*scan:\s*(.*in progress.*)$/', $line, $m)) {
                $scrubs[] = ['pool' => $pool, 'text' => trim($m[1])];
            }
        }
    }
    $pos = (int) ($var['mdResyncPos'] ?? 0);
    $size = (int) ($var['mdResyncSize'] ?? 0);
    return [
        'name'      => $var['NAME'] ?? hostname(),
        'unraid'    => $var['version'] ?? null,
        'uptime'    => (int) (float) explode(' ', (string) @file_get_contents('/proc/uptime'))[0],
        'load'      => sys_getloadavg() ?: null,
        'array'     => [
            'state'    => $var['mdState'] ?? null,
            'fs'       => $var['fsState'] ?? null,
            'resync'   => $pos > 0 ? ['action' => $var['mdResyncAction'] ?? null, 'percent' => $size ? round($pos / $size * 100, 1) : null] : null,
        ],
        'mover'     => ($var['shareMoverActive'] ?? 'no') === 'yes',
        'scrubs'    => $scrubs,
        // up: the service answers where waContainers() / waVms() ask it — off, the page says so instead of «0 of 0»
        'docker'    => ['running' => count(array_filter($containers, fn ($c) => $c['state'] === 'running')), 'total' => count($containers),
                        'up' => bin('docker') !== null && file_exists('/var/run/docker.sock'),
                        'silent' => houseDockerSilent()],      // switched on but no answer (B15): said, never «0 of 0»
        'vms'       => ['running' => count(array_filter($vms, fn ($v) => $v['running'])), 'total' => count($vms),
                        'up' => bin('virsh') !== null && file_exists('/var/run/libvirt/libvirt-sock')],
        'scripts'   => array_values(array_map(fn ($s) => $s['name'], array_filter($scripts, fn ($s) => $s['running']))),
        'backup'    => ['running' => $backupScript['running'], 'since' => $backupScript['since'], 'step' => $backupScript['step']],
    ];
}

/**
 * «Leave these places out» as her page shows it: the list (skipplaces.php) and what the dialog offers beside the shares —
 * the pools Unraid knows (also one whose disks sleep or that isn't mounted), whether there is an array at all.
 */
function whereSkipState(): array
{
    $list = officeSkipList();
    $disks = 0;
    foreach (readCfg(disksIniFile(), true) as $section => $d) {
        $disks += ($d['type'] ?? '') === 'Data' || preg_match('/^disk\d+$/D', (string) ($d['name'] ?? $section)) ? 1 : 0;
    }
    return $list + ['pools_known' => officeSkipPoolNames(), 'array_disks' => $disks];
}

// ===================================================================== sizes (du in the background)

function whereSizesFile(): string
{
    return $GLOBALS['whereSizesFile'] ?? DATA_DIR . '/' . WHERE_SIZES_FILE;
}

function whereSizes(): array
{
    $saved = readJson(whereSizesFile()) ?? [];
    return [
        'sizes'   => $saved['sizes'] ?? [],
        'queue'   => array_values($GLOBALS['waJobs']['queue']),
        'running' => array_keys($GLOBALS['waJobs']['running']),
    ];
}

/** Paths that may be measured: shares and folders from the last tour — never a left-out one (skipplaces.php) */
function whereMeasurable(): array
{
    $allowed = [];
    $state = $GLOBALS['where'] ?? [];
    foreach ($state['shares'] ?? [] as $s) {
        if (($s['skip'] ?? null) === null || !empty($s['skip']['measurable'])) {
            $allowed[$s['measure']] = true;
        }
    }
    foreach ($state['folders'] ?? [] as $f) {
        foreach ($f['folders'] as $folder) {
            $allowed[$folder['real']] = true;
        }
    }
    return $allowed;
}

/**
 * A path the page asked for that lies in a place the user left out: the Problem saying so (`place_skipped`, the share's
 * name) — null when it isn't one (then it is unknown). The last tour's shares know their measure paths and their skip.
 */
function whereSkippedPath(string $path): ?Problem
{
    foreach ($GLOBALS['where']['shares'] ?? [] as $s) {
        if (($s['skip'] ?? null) !== null && ($s['measure'] === $path || str_starts_with($path, "/mnt/user/{$s['name']}/"))) {
            return new Problem('place_skipped', ['place' => (string) $s['name']]);
        }
    }
    return officeSkipWhy($path) !== null ? new Problem('place_skipped', ['place' => $path]) : null;
}

function whereMeasure(array $paths): array
{
    $allowed = whereMeasurable();
    foreach ($paths as $path) {
        if (!isset($allowed[$path])) {
            throw whereSkippedPath($path) ?? new Problem('unknown_target', ['target' => $path]);
        }
    }
    foreach ($paths as $path) {
        if (!isset($GLOBALS['waJobs']['running'][$path]) && !in_array($path, $GLOBALS['waJobs']['queue'], true)) {
            $GLOBALS['waJobs']['queue'][] = $path;
        }
    }
    whereSaveSizes(null);
    return ['ok' => true, 'sizes' => whereSizes()];
}

function whereJobsTick(): void
{
    $jobs = &$GLOBALS['waJobs'];
    $changed = null;
    foreach ($jobs['running'] as $path => $job) {
        $status = proc_get_status($job['process']);
        $out = stream_get_contents($job['out']);
        if ($out !== false) {
            $jobs['running'][$path]['buffer'] .= $out;
        }
        if ($status['running']) {
            continue;
        }
        $buffer = $jobs['running'][$path]['buffer'] . (string) stream_get_contents($job['out']);
        fclose($job['out']);
        proc_close($job['process']);
        $bytes = preg_match('/^(\d+)\s/', $buffer, $m) ? (int) $m[1] : null;
        $changed[$path] = ['bytes' => $bytes, 'at' => time(), 'seconds' => time() - $job['since'],
                           'partial' => $status['exitcode'] !== 0];
        unset($jobs['running'][$path]);
        logLine(sprintf('Measured %s: %s in %d s', $path, $bytes === null ? '?' : number_format($bytes), time() - $job['since']));
    }
    $allowed = $jobs['queue'] ? whereMeasurable() : [];
    while (count($jobs['running']) < WA_DU_PARALLEL && $jobs['queue']) {
        $path = array_shift($jobs['queue']);
        if (!isset($allowed[$path])) {
            $changed ??= [];            // left out since it was asked for (or gone from the tour): never walked
            continue;
        }
        $pipes = [];
        $process = proc_open(['nice', '-n', '10', 'du', '-s', '-B1', '-x', $path],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
        if (!is_resource($process)) {
            continue;
        }
        stream_set_blocking($pipes[1], false);
        $jobs['running'][$path] = ['process' => $process, 'out' => $pipes[1], 'since' => time(), 'buffer' => ''];
        $changed ??= [];
    }
    if ($changed !== null) {
        whereSaveSizes($changed);
    }
}

function whereSaveSizes(?array $changed): void
{
    $saved = readJson(whereSizesFile()) ?? [];
    $sizes = $saved['sizes'] ?? [];
    foreach ($changed ?? [] as $path => $size) {
        $sizes[$path] = $size;
    }
    writeAtomic(whereSizesFile(), jsonEncode([
        'sizes'   => $sizes,
        'queue'   => array_values($GLOBALS['waJobs']['queue']),
        'running' => array_keys($GLOBALS['waJobs']['running']),
    ]));
}
