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
 * value ever leaves kopiaKeysNames(). «Found none» is said only when all of it was looked at: a pool asleep, Docker off, a
 * search that ran out of time - then it is not known (`sure`), and what was found before stands. Shared by Mr. Backupsy (the setup, his
 * page) and the Night Watchman.
 *
 * The looking is a job of its own (kopiaKeysJob(), at most once a day and when something happened: kopiaKeysDue()), never the agent's: it
 * alone writes what is remembered. The pages read that and the settings as they stand now (kopiaKeysKept()), and touch no disk.
 */

/** Kopia's variables that open the repository or its storage by themselves - a login of the KopiaUI is none of them */
const KOPIA_KEYS_ENV = ['KOPIA_PASSWORD', 'AWS_SECRET_ACCESS_KEY', 'B2_KEY', 'AZURE_STORAGE_KEY', 'AZURE_STORAGE_SAS_TOKEN', 'KOPIA_WEBDAV_PASSWORD'];
/** … and its arguments (--server-password is the KopiaUI's) */
const KOPIA_KEYS_ARGS = ['--password', '--secret-access-key', '--session-token', '--storage-key', '--sas-token', '--webdav-password', '--sftp-password', '--key-data'];
const KOPIA_KEYS_KEEP = 86400;          // seconds one look is good for, and how long a share too big to be looked through in time is left alone
const KOPIA_KEYS_OPEN = 600;            // … when somebody opens the setup
const KOPIA_KEYS_TIME = 120;            // seconds for one search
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
    // started by Compose: the files it was made of, so that it is not taken for gone while only the container is (kopiaKeysStacks())
    $label = fn (string $k): array => array_values(array_filter(array_map('trim', explode(',', (string) ($i['Config']['Labels']["com.docker.compose.project.$k"] ?? ''))), fn ($f) => str_starts_with($f, '/')));
    $stack = array_filter(['files' => $label('config_files'), 'env' => $label('environment_file')]);
    return ['container' => $name, 'share' => $share, 'rel' => $rel, 'path' => $share === null ? null : rtrim("$share/$rel", '/'), 'env' => kopiaKeysNames($env, $args)] + ($stack ? ['stack' => $stack] : []);
}

/**
 * Kopia in Compose: the container goes with «Compose Down» and for a moment with every update, the stack's files stay - and lie in the backup
 * place's packages. {there: a stack with Kopia is set up, names (kopiaKeysNames()) what its files hold in the clear, sure: all of them could be
 * read, and every variable in them is known}. Only that there is a value, never which. $root: Compose Manager's projects; $known: the
 * stack of the container as it was last seen (kopiaKeysFind()); $asleep (path -> bool): a sleeping disk is not woken.
 *
 * @param array{files?: list<string>, env?: list<string>} $known
 * @return array{there: bool, names: list<string>, sure: bool}
 */
function kopiaKeysStacks(string $root, array $known, callable $asleep): array
{
    $out = ['there' => false, 'names' => [], 'sure' => true];
    $sets = [];
    $line = fn (string $file): string => trim((string) @file_get_contents($file, false, null, 0, 4096));
    if ($asleep("$root/x")) {
        $out['sure'] = false;
    } else {
        foreach (glob("$root/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $where = $line("$dir/indirect") ?: $dir;
            $files = array_map(fn ($f) => "$where/$f", ['compose.yaml', 'compose.yml', 'docker-compose.yml', 'docker-compose.yaml',
                'compose.override.yaml', 'compose.override.yml', 'docker-compose.override.yml', 'docker-compose.override.yaml']);
            $sets[$where] = ['files' => $files, 'env' => array_values(array_filter([$line("$dir/envpath"), "$where/.env"])), 'mine' => false];
        }
    }
    if (!empty($known['files'])) {
        $where = dirname($known['files'][0]);
        $sets[$where] = ['files' => array_values(array_unique([...$known['files'], ...($sets[$where]['files'] ?? [])])),
            'env' => array_values(array_unique([...($known['env'] ?? []), ...($sets[$where]['env'] ?? ["$where/.env"])])), 'mine' => true];
    }
    foreach ($sets as $where => $set) {
        if (array_filter([...$set['files'], ...$set['env']], $asleep)) {
            $out['sure'] = false;                     // (its files lie on a share that sleeps: whether it is Kopia's isn't known either)
            continue;
        }
        $text = '';
        foreach (array_filter($set['files'], 'is_file') as $f) {
            $text .= (string) @file_get_contents($f, false, null, 0, 1 << 18) . "\n";
        }
        $services = array_values(array_filter(kopiaKeysServices($text), fn ($x) => (bool) preg_match('/^\s*image:[^#\n]*kopia/mi', $x)));
        if (!$services && !($set['mine'] && $text !== '')) {
            continue;
        }
        $out['there'] = true;
        $vars = [];
        foreach (array_reverse(array_filter($set['env'], 'is_file')) as $f) {
            $vars = kopiaKeysEnvFile((string) @file_get_contents($f, false, null, 0, 1 << 18)) + $vars;
        }
        foreach ($services ?: [$text] as $x) {
            $found = kopiaKeysCompose($x, $vars, function (string $f) use ($where, $asleep): ?array {
                $f = $f[0] === '/' ? $f : "$where/$f";
                return $asleep($f) || !is_file($f) ? null : kopiaKeysEnvFile((string) @file_get_contents($f, false, null, 0, 1 << 18));
            });
            $out['names'] = [...$out['names'], ...$found['names']];
            $out['sure'] = $out['sure'] && $found['sure'];
        }
    }
    $out['names'] = array_values(array_unique($out['names']));
    sort($out['names']);
    return $out;
}

/** An env file: name => has it a value? @return array<string, bool> */
function kopiaKeysEnvFile(string $text): array
{
    preg_match_all('/^[ \t]*(?:export[ \t]+)?([A-Za-z_][A-Za-z0-9_]*)[ \t]*=[ \t]*(.*)$/m', $text, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $x) {
        $out[$x[1]] = trim((string) preg_replace('/(^|\s)#.*$/', '', $x[2]), " \t\r\"'") !== '';
    }
    return $out;
}

/** The services of a compose file, each with its own lines; one that can't be told apart: all of it */
function kopiaKeysServices(string $text): array
{
    $text = (string) preg_replace('/^\s*#.*$/m', '', $text);
    if (!preg_match_all('/^services:[ \t]*(?:#.*)?\r?\n((?:(?:[ \t]+.*|[ \t]*\r?)(?:\n|\z))*)/m', $text, $blocks)) {
        return [$text];
    }
    $out = [];
    foreach ($blocks[1] as $b) {
        $pad = preg_match('/^([ \t]+)\S/m', $b, $p) ? $p[1] : '';
        $out = [...$out, ...array_filter(preg_split('/^(?=' . preg_quote($pad, '/') . '[^\s])/m', $b) ?: [], fn ($x) => trim($x) !== '')];
    }
    return array_values($out);
}

/**
 * One service: the names of what opens the repository, with a value written there, in its env file ($read: file -> kopiaKeysEnvFile(), null: not
 * readable) or in the stack's variables ($vars). A variable none of them knows comes from elsewhere: not known (`sure`).
 *
 * @param array<string, bool> $vars
 * @return array{names: list<string>, sure: bool}
 */
function kopiaKeysCompose(string $text, array $vars, callable $read): array
{
    // every variable by what is known of it: X = it has a value, "" = it has none, ? = not known
    $text = (string) preg_replace_callback('/(?<!\$)\$(?:\{([A-Za-z_]\w*)(?::?([-?+])([^}]*))?\}|([A-Za-z_]\w*))/', function (array $m) use ($vars): string {
        $name = $m[1] !== '' ? $m[1] : ($m[4] ?? '');
        return match (true) {
            $vars[$name] ?? false                         => 'X',
            ($m[2] ?? '') === '-' && trim($m[3]) !== ''   => 'X',
            isset($vars[$name])                           => '""',
            default                                       => '?',
        };
    }, $text);
    $env = [];
    $sure = true;
    if (preg_match('/^([ \t]*)env_file:[ \t]*(.*(?:\n(?:\1[ \t]+.*|\1-[ \t].*))*)/m', $text, $m)) {
        preg_match_all('/(?:^|[\s,\[])(?:-[ \t]+)?(?:path:[ \t]*)?["\']?([^\s"\',\[\]]+)/', (string) preg_replace('/\brequired:.*$|\bformat:.*$/m', '', $m[2]), $files);
        foreach (array_diff($files[1], ['-', 'path:']) as $f) {
            $has = $read($f);
            $sure = $sure && $has !== null;
            $env += array_map(fn (bool $v): string => $v ? 'X' : '', $has ?? []);
        }
    }
    foreach (KOPIA_KEYS_ENV as $name) {
        if (preg_match_all('/(?<![A-Za-z0-9_])' . $name . '["\']?[ \t]*(?:([:=])[ \t]*([^,}\r\n]*)|(?=\r?$))/m', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $raw = trim((string) preg_replace('/(^|\s)#.*$/', '', $x[2] ?? ''));
                // the name alone: the stack's own variable; «NAME=» or an empty pair of quotes: none
                $env[$name] = $raw === '' && ($x[1] ?? '') !== '=' ? (isset($vars[$name]) ? ($vars[$name] ? 'X' : '') : '?') : trim($raw, " \t\"'");
            }
        }
    }
    $args = [];
    foreach (['entrypoint', 'command'] as $k) {
        if (preg_match('/^([ \t]*)' . $k . ':[ \t]*(.*(?:\n(?:\1[ \t]+.*|\1-[ \t].*|[ \t]*$))*)/m', $text, $m)) {
            $args[] = (string) preg_replace(['/^[ \t]*-[ \t]+/m', '/["\'\[\],]/', '/^[|>][-+]?[ \t]*$/m'], [' ', ' ', ''], $m[2]);
        }
    }
    $known = kopiaKeysNames(array_filter($env, fn ($v) => $v !== '?'), [preg_replace('/(--[a-z-]+|(?<=\s)-p)[= \t\n]+\?(?=\s|$)/', '', implode(' ', $args))]);
    $open = array_diff(kopiaKeysNames($env, $args), $known);
    return ['names' => $known, 'sure' => $sure && !$open];
}

/** The shares that go off this server unencrypted as settings.ini says: every partner unit's, and with a USB disk of plain files the place and what is set to offsite (an app's or VM's own source too) */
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
        } elseif (preg_match('/^(app|vm)\|/', (string) $section) && backupSetting($settings, (string) $section, 'kopia', '') === 'yes') {
            foreach ((array) ($keys['folder'] ?? []) as $f) {          // an app or VM with a source of its own, whatever its share does
                $out[] = explode('/', (string) $f, 2)[0];
            }
        }
    }
    return array_values(array_unique(array_filter($out, fn ($x) => preg_match('#^(?!\.\.?$)[^/\x00-\x1f]+$#D', $x))));
}

/**
 * One share looked through for folders with Kopia's keys, by the names of the files: {found: folders in the share ('' = the share
 * itself), whole: all of it was looked at}. On each pool and disk it lies on by itself (never /mnt/user), the datasets in it too; the
 * storeroom deeper (<run>/restore/<hash>/<folder>.before-dataset-…), snapshots (.zfs, where it is shown) never. A sleeping one is left out
 * (`asleep`: which), and the time is limited (`late`): then not `whole`. $ended: the array is being stopped (poolRead()). $mounts (mountTable()),
 * $asleep, $locations (where the share lies as the last look at the server says), $mnt, $GLOBALS['kopiaKeysFind']: the tests'.
 *
 * @return array{found: list<string>, whole: bool, late: bool, asleep: list<string>}
 */
function kopiaKeysSearch(string $share, ?array $mounts = null, ?array $asleep = null, ?array $locations = null, string $mnt = '/mnt', int $time = KOPIA_KEYS_TIME, bool &$ended = false, ?callable $stopping = null): array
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
    $go = $slept = [];
    foreach ($bases as $base => $sure) {
        $base = (string) $base;
        if (baseAsleep($base, $asleep)) {
            // asleep: does the share lie there at all? Not known without waking it - as the last look at the server says
            if ($sure || $locations === null || in_array($base, $locations, true)) {
                $whole = false;
                $slept[] = $base;
            }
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
    $snaps = ['-name', '.zfs', '-prune', '-o'];
    $name = ['(', '-name', 'repository.config', '-o', '-name', '*.kopia-password', ')', '-type', 'f', '-printf', '%h\0'];
    $rooms = array_values(array_filter(array_map(fn ($d) => "$d/" . OFFICE_STOREROOM, $go), fn ($d) => is_dir($d) && !is_link($d)));
    foreach ([[$go, ['-maxdepth', (string) KOPIA_KEYS_DEPTH, '-name', OFFICE_STOREROOM, '-prune', '-o', ...$snaps, ...$name]], [$rooms, ['-maxdepth', (string) (KOPIA_KEYS_DEPTH + 4), ...$snaps, ...$name]]] as [$in, $what]) {
        if (!$in || $ended) {
            continue;
        }
        [$exit, $out, $err] = poolRead('keys.open', ['nice', '-n', '19', $GLOBALS['kopiaKeysFind'] ?? 'find', ...$in, '-xdev', ...$what], $time, $stopping, $ended);
        // a folder that vanished meanwhile is no gap; anything else find couldn't read is one
        $gap = array_filter(explode("\n", trim($err)), fn ($l) => $l !== '' && !str_contains($l, 'No such file or directory'));
        $late = $late || $exit === 124;
        $whole = $whole && in_array($exit, [0, 1], true) && !$gap;
        foreach (explode("\0", $out) as $dir) {
            if (preg_match("#^$at/[^/]+/([^/]+)(?:/(.*))?$#sD", $dir, $x) && $x[1] === $share && !preg_match('/[\x00-\x1f]/', $dir)) {
                $found[] = $x[2] ?? '';
            }
        }
    }
    $found = array_values(array_unique($found));
    sort($found);
    return ['found' => array_slice($found, 0, 50), 'whole' => $whole && !$ended, 'late' => $late, 'asleep' => $slept];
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
 * looked at - `unsure`: the shares that weren't, `env_unsure`: whether the template's side isn't known}. One that gets nothing but isn't
 * `sure` is in the list too. By the same reader as every desk (backupPathUnits()).
 *
 * @param list<array<string, mixed>> $folders kopiaKeysFolders()
 * @param array{names: list<string>, since: int, sure: bool} $env
 * @param array<string, bool> $whole share => looked through
 * @param list<string> $ended the pairs ended at the Team Lead: the runs skip them
 * @return list<array{id: string, name: string, ways: list<array<string, mixed>>, folder: bool, env: bool, sure: bool, unsure: list<string>, env_unsure: bool}>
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
        $unsure = array_values(array_filter(kopiaKeysShares($only, false), fn ($sh) => !($whole[$sh] ?? false)));
        $envUnsure = !$env['sure'] && in_array('place', $p['units'], true);
        $sure = !$unsure && !$envUnsure;
        if ($ways || !$sure) {
            $whats = array_column($ways, 'what');
            $out[] = ['id' => $p['id'], 'name' => $p['name'], 'ways' => $ways, 'folder' => in_array('folder', $whats, true), 'env' => in_array('env', $whats, true), 'sure' => $sure,
                'unsure' => $unsure, 'env_unsure' => $envUnsure];
        }
    }
    return $out;
}

/**
 * The USB disks with plain files (targets.ini, mode files) that get the keys: {names, ids, folders (those that go there: their share or an
 * app's own source does, and nothing leaves them out), env (the backup place goes to every target, with Kopia's template in it), sure}; null: there is no such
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
        // a second Kopia kept as an app goes by a source of its own («app:<name>»), its rules from the share's name on
        $own = preg_match('/^(app|vm):(.+)$/sD', (string) ($at['source'] ?? ''), $m) ? "$m[1]|$m[2]" : null;
        if (($at['source'] ?? null) === null || ($own === null && backupSetting($settings, "share|$f[share]", 'mode', '') !== 'kopia')) {
            return false;
        }
        foreach ([...(array) ($settings['kopia']['ignore'] ?? []), ...(array) ($settings[$own ?? "share|$f[share]"]['kopia_ignore'] ?? [])] as $rule) {
            $re = is_string($rule) ? backupIgnoreRule($rule) : null;
            for ($up = $own === null ? $f['rel'] : $f['path']; $re && $up !== '' && $up !== '.'; $up = dirname($up)) {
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
/**
 * What the last look found, and where the keys went (kopiaKeysSent()) - names and paths only; a pool asleep or Docker off change nothing in
 * it. Written by the job alone (kopiaKeysLook()). On the disk, not in RAM: where the keys went is known from nowhere else. Mr. Backupsy's
 * let-go leaves it, as it leaves what «I know, thanks» was said to (backupDeclineKeepPlace()): both belong to settings.ini, which stays
 */
function kopiaKeysFile(): string
{
    return $GLOBALS['kopiaKeysFile'] ?? DATA_DIR . '/backup/kopia-keys.json';
}

/**
 * @return array{time: int, stamp: string, find: ?array<string, mixed>, env: array{names: list<string>, since: int, sure: bool, at: int, docker: bool},
 *   found: array<string, array<string, int>>, looks: array<string, array{at: int, whole: bool, late: bool, asleep: list<string>, whole_at: int}>,
 *   sent: array<string, array{name: string, ways: array<string, array{share: string, ended: ?int}>}>}
 */
function kopiaKeysMemory(): array
{
    $j = readJson(kopiaKeysFile()) ?? [];
    $int = fn (mixed $x): int => is_int($x) ? $x : 0;
    $words = fn (mixed $x): array => array_values(array_filter(is_array($x) ? $x : [], 'is_string'));
    $rows = fn (mixed $x): array => array_filter(is_array($x) ? $x : [], 'is_array');
    $sent = [];
    foreach ($rows($j['sent'] ?? null) as $id => $p) {
        foreach ($rows($p['ways'] ?? null) as $key => $w) {
            if (is_string($w['share'] ?? null)) {
                $sent[(string) $id]['name'] = (string) ($p['name'] ?? $id);
                $sent[(string) $id]['ways'][(string) $key] = ['share' => $w['share'], 'ended' => is_int($w['ended'] ?? null) ? $w['ended'] : null];
            }
        }
    }
    $env = is_array($j['env'] ?? null) ? $j['env'] : [];
    return ['time' => $int($j['time'] ?? null), 'stamp' => is_string($j['stamp'] ?? null) ? $j['stamp'] : '',
        'find' => is_array($j['find'] ?? null) && is_string($j['find']['container'] ?? null) ? $j['find'] : null,
        'env' => ['names' => $words($env['names'] ?? null), 'since' => $int($env['since'] ?? null), 'sure' => ($env['sure'] ?? null) === true, 'at' => $int($env['at'] ?? null), 'docker' => ($env['docker'] ?? null) === true],
        'found' => array_map(fn ($x) => array_filter($x, 'is_int'), $rows($j['found'] ?? null)),
        'looks' => array_map(fn ($x) => ['at' => $int($x['at'] ?? null), 'whole' => ($x['whole'] ?? null) === true, 'late' => ($x['late'] ?? null) === true, 'asleep' => $words($x['asleep'] ?? null),
            'whole_at' => $int($x['whole_at'] ?? null)], $rows($j['looks'] ?? null)),
        'sent' => $sent];
}

/**
 * The datasets ("<share>/<sub>") that stay here on purpose: Kopia's own folder made one - that is what the page advises, so nobody is warned
 * that a partner's copy is without it (it says so all the same). Kopia's own: the folder with the keys itself, one its container names as a
 * whole, or one with Kopia's name; never one it only lies in beside other things, and not one another app uses too. $binds: the plan's
 * containers {name, binds}; $kopia: the names of Kopia's containers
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
        $mine = $sub === $f['rel'] || stripos(basename($sub), 'kopia') !== false;
        $other = false;
        foreach ($binds as $c) {
            foreach (is_array($c) && is_array($c['binds'] ?? null) ? $c['binds'] : [] as $b) {
                $p = is_array($b) && ($b['share'] ?? null) === $f['share'] ? trim((string) ($b['path'] ?? ''), '/') : '';
                if (in_array($c['name'] ?? null, $kopia, true)) {
                    $mine = $mine || $p === $sub;
                } elseif ($p !== '' && (under("/$p", "/$sub") || under("/$sub", "/$p"))) {
                    $other = true;
                }
            }
        }
        if ($mine && !$other) {
            $out[] = "$f[share]/$sub";
        }
    }
    return $out;
}

/**
 * … told to the engine the way it remembers it itself (state/partner-left.json {id: {unit: [dataset]}}: a dataset named there was said
 * once, backup.sh partner_left_say()): the run after «Make it a dataset of its own…» then ends «ok», not «with warnings» for what was
 * advised. Never while an engine runs, and never over what a run wrote in the meantime: the lock is looked at before reading and again
 * right before writing, the file compared (then nothing is written - the next look does it). Objects stay objects: the engine leaves
 * {"<id>": {}} behind, and its jq can't go on from a list. $mounts: mountTable(); $held: the lock (tests)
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
    $told = $raw !== null && trim($raw) === '' ? [] : json_decode((string) $raw, true);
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
                $told[$p['id']] = is_array($told[$p['id']] ?? null) ? $told[$p['id']] : [];
                $list = array_values(array_filter((array) ($told[$p['id']][$u] ?? []), 'is_string'));
                if (!in_array($m['source'], $list, true)) {
                    $told[$p['id']][$u] = [...$list, $m['source']];
                }
            }
        }
    }
    if ($told !== $was && !$held() && $read() === $raw) {
        try {
            writeAtomic($file, json_encode((object) array_map(fn ($units) => is_array($units) ? (object) $units : $units, $told), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", 0600, 0, 0);
        } catch (Throwable $e) {
            logLine('Mr. Backup: the engine could not be told that Kopia\'s folder stays here on purpose: ' . $e->getMessage());
        }
    }
}

/**
 * Where the keys really went, carried on: a way a transfer used is noted; one that is gone for certain gets its end ($now), one that is
 * back loses it. For certain: its own share was looked at (`unsure`, `env_unsure` - another share nobody could look at changes nothing
 * here). A partner settings.ini no longer sends anything gets nothing, for certain.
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
            if ($w['ended'] === null && !in_array((string) $key, $on, true) && !kopiaKeysUnsure($by[$id] ?? null, (string) $key, $w['share'])) {
                $sent[$id]['ways'][$key]['ended'] = $now;
            }
        }
        ksort($sent[$id]['ways']);
    }
    ksort($sent);
    return $sent;
}

/** Is it not known whether this way (kopiaKeysPartners() `key`) still goes to that partner (its row, null: nothing goes there)? */
function kopiaKeysUnsure(?array $partner, string $key, string $share): bool
{
    return $partner !== null && ($key === 'env' ? $partner['env_unsure'] : in_array($share, $partner['unsure'], true));
}

/**
 * The partners that hold keys in earlier copies and get none any more: {ids, name, shares, ready, ended: since when}. `ready`: what went there came once
 * more since, without them - before that the newest copy there still holds them, and «let the old ones be deleted» would be no help.
 * One paired anew under another id is the same office: while it gets keys, nothing is over, and it is one entry. Two that are both paired
 * are two, whatever they are called.
 *
 * @param list<string> $ended the pairs ended at the Team Lead
 * @return list<array{ids: list<string>, name: string, shares: list<string>, ready: bool, ended: int}>
 */
function kopiaKeysPast(array $sent, array $partners, array $settings, array $truth, array $ended = []): array
{
    $all = array_filter(backupPartnersFromSettings($settings), fn ($p) => !in_array($p['id'], $ended, true));
    $units = array_column($all, 'units', 'id');
    $names = array_column($all, 'name', 'id');
    $office = function (string $id, string $name) use ($names): string {
        $now = array_keys($names, $name, true);
        return isset($names[$id]) ? $id : (count($now) === 1 ? (string) $now[0] : ($now ? $id : "name $name"));
    };
    $rows = array_column($partners, null, 'id');
    $still = [];
    foreach ($partners as $p) {
        if ($p['ways']) {
            $still[$office((string) $p['id'], $p['name'])] = true;
        }
    }
    foreach ($sent as $id => $p) {
        $who = $office((string) $id, $p['name']);
        if (array_filter($p['ways'], fn ($w, $key) => $w['ended'] === null || kopiaKeysUnsure($rows[$id] ?? $rows[$who] ?? null, (string) $key, $w['share']), ARRAY_FILTER_USE_BOTH)) {
            $still[$who] = true;
        }
    }
    $place = (string) backupSetting($settings, 'general', 'dumps_share', '');
    $out = [];
    foreach ($sent as $id => $p) {
        $who = $office((string) $id, $p['name']);
        if (isset($still[$who])) {
            continue;
        }
        $ready = true;
        foreach ($p['ways'] as $w) {
            foreach (array_intersect(["share:$w[share]", ...($w['share'] === $place ? ['place'] : [])], $units[$id] ?? []) as $u) {
                $ready = $ready && ($truth['arrived'][$id][$u] ?? 0) > $w['ended'];
            }
        }
        $e = $out[$who] ?? ['ids' => [], 'name' => $p['name'], 'shares' => [], 'ready' => true, 'ended' => 0];
        $shares = array_values(array_unique([...$e['shares'], ...array_column($p['ways'], 'share')]));
        sort($shares);
        $out[$who] = ['ids' => [...$e['ids'], (string) $id], 'name' => $p['name'], 'shares' => $shares, 'ready' => $e['ready'] && $ready,
            'ended' => max($e['ended'], ...array_values(array_column($p['ways'], 'ended')))];
    }
    return array_values($out);
}

/**
 * What «I know, thanks» was said to (`notice|kopia_keys_known`), without the ways that are over for certain: should the keys travel there again
 * one day, it is said again. $k: kopiaKeysKept().
 *
 * @param list<string> $known "<pair or target id>|goes|<path>", "…|goes|env:<name>", "<pair id>|wait|<since>", "<pair id>|past|<since>"
 * @return list<string>
 */
function kopiaKeysKnown(array $known, array $k): array
{
    $rows = array_column($k['partners'], null, 'id');
    return array_values(array_filter($known, function (string $x) use ($k, $rows): bool {
        [$id, $what, $way] = explode('|', $x, 3) + ['', '', ''];
        if ($what !== 'goes') {
            return true;
        }
        $env = str_starts_with($way, 'env:') ? substr($way, 4) : null;
        $named = $env === null || in_array($env, $k['env'], true);
        foreach ([...($rows[$id]['ways'] ?? []), ...(in_array($id, $k['usb']['ids'] ?? [], true) ? [...$k['usb']['folders'], ...($k['usb']['env'] ? [['what' => 'env']] : [])] : [])] as $w) {
            if ($named && ($env !== null ? ($w['what'] ?? '') === 'env' : ($w['path'] ?? null) === $way)) {
                return true;
            }
        }
        if (in_array($id, array_column($k['disks'], 'id'), true)) {
            return !($k['usb']['sure'] ?? true);
        }
        return kopiaKeysUnsure($rows[$id] ?? null, $env === null ? "folder|$way" : 'env', explode('/', $way, 2)[0]);
    }));
}

// ---- the look: a job of its own ---------------------------------------------------------------------------------------------
/** What a look was made for: the shares that go, Kopia's container and the datasets in them - another: looked at again */
function kopiaKeysStamp(array $settings, array $shares, array $children): string
{
    return md5(jsonEncode([$shares, (string) backupSetting($settings, 'kopia', 'container', ''), array_values(array_filter($children, fn ($c) => in_array(explode('/', $c, 2)[0], $shares, true)))]));
}

/**
 * Why to look again now, null: the last look is good. Once a day, after a backup run, when what goes or its datasets changed, when Ms.
 * Dustdevil emptied something, when Docker answers again or the disks it waited for are awake, and ($open) when somebody opens the setup.
 * Never while the engine is at it. So no disk is kept from sleeping. $h (the tests'): now, state, held, asleep, docker, purges.
 */
function kopiaKeysDue(array $memory, string $stamp, bool $open, array $h = []): ?string
{
    $state = $h['state'] ?? BACKUP_DATA_DIR . '/state';
    $now = $h['now'] ?? time();
    $age = $now - $memory['time'];
    if (($h['held'] ?? fn (): bool => flockHeld("$state/lock"))()) {
        return null;
    }
    clearstatcache(true, "$state/last-run.json");
    if ($memory['time'] === 0 || $memory['stamp'] !== $stamp) {
        return 'new';
    }
    if ($age >= KOPIA_KEYS_KEEP || $age < 0) {
        return 'day';
    }
    if ((int) @filemtime("$state/last-run.json") > $memory['time']) {
        return 'run';
    }
    if ($open && $age >= KOPIA_KEYS_OPEN) {
        return 'open';
    }
    $purges = $h['purges'] ?? (array) (readJson(RUN_DIR . '/' . CL_PURGE_RECORD)['purges'] ?? []);
    if (array_filter($memory['found']) && array_filter($purges, fn ($p) => is_array($p) && is_int($p['finished'] ?? null) && $p['finished'] > $memory['time'])) {
        return 'purge';
    }
    if (!$memory['env']['docker'] && $age >= KOPIA_KEYS_OPEN && (array_key_exists('docker', $h) ? $h['docker'] : houseContainersKnown()) !== null) {
        return 'docker';
    }
    $waits = array_unique(array_merge(...array_column($memory['looks'], 'asleep')));
    $asleep = $waits ? $h['asleep'] ?? sleepingDisks() : [];
    return $waits && $age >= KOPIA_KEYS_OPEN && !array_filter($waits, fn ($base) => baseAsleep($base, $asleep)) ? 'awake' : null;
}

/** Hands the look to atd; for the same thing not twice an hour (somebody at the setup: not twice a minute) */
function kopiaKeysAsk(string $stamp, string $why, ?float $mono = null): void
{
    $mono ??= hrtime(true) / 1e9;
    $last = $GLOBALS['kopiaKeysAsked'] ?? null;
    if ($last !== null && $last['stamp'] === $stamp && $mono - $last['at'] < ($why === 'open' ? 60 : 3600)) {
        return;
    }
    $GLOBALS['kopiaKeysAsked'] = ['stamp' => $stamp, 'at' => $mono];
    try {
        ($GLOBALS['kopiaKeysLaunch'] ?? 'hostLaunch')('backup-kopia-keys', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'backup-kopia-keys', $why]);
    } catch (Throwable $e) {
        logLine('Mr. Backup: where Kopia\'s keys lie could not be looked at: ' . $e->getMessage());
    }
}

/** settings.ini as it stands now; none: [] */
function kopiaKeysSettings(): array
{
    $file = BACKUP_DATA_DIR . '/settings.ini';
    return is_file($file) ? backupReadSettings($file) : [];
}

/** In RAM: held while one looks - one look at a time */
function kopiaKeysLockFile(): string
{
    return ($GLOBALS['cacheRunDir'] ?? RUN_DIR) . '/keys.lock';
}

/** … and there while a look could not begin, with the reason it was asked for (kopiaKeysWaited()) */
function kopiaKeysWaitsFile(): string
{
    return ($GLOBALS['cacheRunDir'] ?? RUN_DIR) . '/keys.waits';
}

/**
 * The job, $args: why it was asked for. Asked for twice (the page and the end of «Make it a dataset of its own…»): one looks, the other finds
 * nothing due any more; none given: it looks. The engine at it right before it would begin (a run may have started since it was handed over),
 * or another look going on: it does not begin and leaves keys.waits - kopiaKeysWaited() hands it over once more when that is over.
 * $h (the tests'): settings, and as kopiaKeysLook() and kopiaKeysDue().
 */
function kopiaKeysJob(array $args = [], array $h = []): int
{
    $why = is_string($args[0] ?? null) ? $args[0] : '';
    $settings = $h['settings'] ?? kopiaKeysSettings();
    $state = $h['state'] ?? BACKUP_DATA_DIR . '/state';
    @mkdir(dirname(kopiaKeysLockFile()), 0700, true);
    $lock = @fopen(kopiaKeysLockFile(), 'ce');
    $mine = !$lock || flock($lock, LOCK_EX | LOCK_NB);
    try {
        if ($mine && $why !== '' && kopiaKeysDue(kopiaKeysMemory(), kopiaKeysNow($settings, $h)['stamp'], $why === 'open', ['held' => fn (): bool => false] + $h) === null) {
            return 0;
        }
        if (!$mine || ($h['held'] ?? fn (): bool => flockHeld("$state/lock"))()) {
            writeAtomic(kopiaKeysWaitsFile(), "$why\n", 0600, 0, 0);
            return 0;
        }
        return kopiaKeysLook($settings, $h) === null ? 1 : 0;
    } finally {
        if ($lock) {
            fclose($lock);
        }
    }
}

/**
 * A look that could not begin (keys.waits), handed over once more as soon as neither the engine nor another look is at it: true. Once for each
 * time it was put off - and it is put off again only by another run. $h (the tests'): settings, state, held, and as kopiaKeysNow().
 */
function kopiaKeysWaited(array $h = []): bool
{
    $mark = kopiaKeysWaitsFile();
    clearstatcache(true, $mark);
    $state = $h['state'] ?? BACKUP_DATA_DIR . '/state';
    if (!is_file($mark) || ($h['held'] ?? fn (): bool => flockHeld("$state/lock"))() || flockHeld(kopiaKeysLockFile())) {
        return false;
    }
    $why = trim((string) @file_get_contents($mark, false, null, 0, 64));
    if (!@unlink($mark)) {
        return false;                   // (never again and again)
    }
    unset($GLOBALS['kopiaKeysAsked']);  // it was asked for and did not begin: «not twice an hour» does not count it
    kopiaKeysAsk(kopiaKeysNow($h['settings'] ?? kopiaKeysSettings(), $h)['stamp'], $why);
    return true;
}

/**
 * «Make it a dataset of its own…» went through, told by its job while it still holds the engine's lock (rsJob()): what stays here on purpose is
 * told to the engine at once, by the last look and the datasets as they are now - so the very next run is right, also one that begins before
 * anybody looked anew. Nobody looked yet, or Kopia's folder was not known: nothing to tell, the look does it. $h (the tests'): settings,
 * children, binds, mounts, state.
 */
function kopiaKeysMade(array $h = []): void
{
    $memory = kopiaKeysMemory();
    $children = $h['children'] ?? backupZfsChildren(true);
    $stays = kopiaKeysStays(kopiaKeysFolders($memory['find'], $memory['found'], $children), $children, $h['binds'] ?? backupPlanParts()['containers'] ?? [], [(string) ($memory['find']['container'] ?? '')]);
    kopiaKeysEngine($h['settings'] ?? kopiaKeysSettings(), $stays, $h['mounts'] ?? null, $h['state'] ?? null, fn (): bool => false);
}

/** What every look and every page goes by, as it stands now: the datasets in the shares, the targets, what arrived, the shares that go */
function kopiaKeysNow(array $settings, array $h): array
{
    $children = $h['children'] ?? backupZfsChildren();
    $targets = $h['targets'] ?? backupReadTargets();
    $shares = kopiaKeysShares($settings, (bool) array_filter($targets, fn ($t) => ($t['mode'] ?? '') === 'files'));
    return ['children' => $children, 'targets' => $targets, 'shares' => $shares, 'stamp' => kopiaKeysStamp($settings, $shares, $children),
        'truth' => ($h['truth'] ?? backupTruth()) + ['children' => $children],
        'ended' => $h['ended'] ?? (function_exists('partnerApplyPending') ? array_map('strval', array_column(partnerApplyPending($settings)['ended'], 'id')) : [])];
}

/**
 * One look, by the job: every share that goes looked through (kopiaKeysSearch()), Kopia's containers, templates and stacks asked, where the keys
 * went carried on, and all of it written down; null: the array is being stopped, nothing written. $h (the tests): docker
 * (houseContainersKnown()), look, there, asleep, mounts, locations, templates, stacks (Compose Manager's folder), mnt, targets, truth, children, now, stopping.
 */
function kopiaKeysLook(array $settings, array $h = []): ?array
{
    $at = kopiaKeysNow($settings, $h);
    $now = $h['now'] ?? time();
    $asleep = $h['asleep'] ?? sleepingDisks();
    $mnt = $h['mnt'] ?? '/mnt';
    $memory = kopiaKeysMemory();
    $slept = fn (string $path): bool => backupPathAsleep($path, $settings, $asleep);
    $away = fn (string $path): bool => !$slept("/mnt/user/$path/x") && !is_dir("$mnt/user/$path");
    $holds = fn (string $path): bool => $slept("/mnt/user/$path/x") || (bool) preg_grep('/^repository\.config$|\.kopia-password$/D', @scandir("$mnt/user/$path") ?: []);

    $all = array_key_exists('docker', $h) ? $h['docker'] : houseContainersKnown();
    $finds = array_values(array_filter(array_map(fn ($n) => kopiaKeysFind($n, $settings, $h['look'] ?? null, $h['there'] ?? null, $asleep), $all === null ? [] : kopiaKeysContainers($settings, $all))));
    $stacks = kopiaKeysStacks($h['stacks'] ?? rsComposeRoot(), (array) ($finds[0]['stack'] ?? $memory['find']['stack'] ?? []), $slept);
    // the container is away, its stack isn't: Kopia is still set up here
    $down = $all !== null && !$finds && ($stacks['there'] || (!$stacks['sure'] && !empty($memory['find']['stack'])));
    $find = $finds[0] ?? ($all === null || $down ? $memory['find'] : null);
    $tpl = kopiaKeysTemplates($h['templates'] ?? KOPIA_KEYS_TEMPLATES);
    $sure = $all !== null && $tpl !== null && ($finds || $stacks['sure']);
    $env = array_values(array_unique([...($tpl ?? []), ...$stacks['names'], ...array_merge(...array_column($finds, 'env')), ...($sure ? [] : $memory['env']['names'])]));
    sort($env);
    // what is new was not there at the last look that saw all: nothing that went before brought it. Before the first such look that isn't known - it counts as old
    $memory['find'] = $find === null ? null : ['env' => []] + $find;
    $memory['env'] = ['names' => $env, 'since' => !$env ? 0 : ($memory['env']['names'] ? $memory['env']['since'] : $memory['env']['at']), 'sure' => $sure, 'at' => $sure ? $now : $memory['env']['at'], 'docker' => $all !== null];
    $ended = false;
    foreach ($at['shares'] as $share) {
        $last = $memory['looks'][$share] ?? ['at' => 0, 'whole' => false, 'late' => false, 'asleep' => [], 'whole_at' => 0];
        $had = $memory['found'][$share] ?? [];
        // too big a day ago: not tried again before the day is over
        $skip = $last['late'] && $now >= $last['at'] && $now - $last['at'] < KOPIA_KEYS_KEEP;
        $s = $skip ? ['found' => [], 'whole' => false, 'late' => true, 'asleep' => []]
            : kopiaKeysSearch($share, $h['mounts'] ?? null, $asleep, $h['locations'][$share] ?? kopiaKeysLocations($share), $mnt, $h['time'] ?? KOPIA_KEYS_TIME, $ended, $h['stopping'] ?? null);
        if ($ended) {
            return null;
        }
        // not all of it looked at: what was found before stands, unless its folder is gone for certain
        $keep = $s['whole'] ? [] : array_filter($had, fn ($rel) => !is_dir("$mnt/user/$share") || !$away(rtrim("$share/$rel", '/')), ARRAY_FILTER_USE_KEY);
        // deeper than the search goes: what a container of Kopia's uses, by its mounts - and, once known, until its files are gone
        $deep = array_filter(array_map(fn ($f) => (string) $f['rel'], array_filter($finds, fn ($f) => $f['share'] === $share)), 'kopiaKeysDeep');
        $keep += array_filter($had, fn ($rel) => kopiaKeysDeep((string) $rel) && $holds("$share/$rel"), ARRAY_FILTER_USE_KEY);
        $is = array_fill_keys([...$s['found'], ...$deep], $last['whole_at']);
        $memory['found'][$share] = array_intersect_key($had, $is) + $keep + $is;
        ksort($memory['found'][$share]);
        $memory['looks'][$share] = ['at' => $skip ? $last['at'] : $now, 'whole' => $s['whole'], 'late' => $s['late'], 'asleep' => $s['asleep'], 'whole_at' => $s['whole'] ? $now : $last['whole_at']];
    }
    foreach (['found', 'looks'] as $k) {
        $memory[$k] = array_intersect_key($memory[$k], array_flip($at['shares']));
        ksort($memory[$k]);
    }
    $memory['time'] = $now;
    $memory['stamp'] = $at['stamp'];
    $folders = kopiaKeysFolders($memory['find'], $memory['found'], $at['children']);
    $memory['sent'] = kopiaKeysSent($memory['sent'], kopiaKeysPartners($settings, $folders, $memory['env'], array_map(fn ($l) => $l['whole'], $memory['looks']), $at['truth'], $at['ended']), $now);
    try {
        $dir = dirname(kopiaKeysFile());
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException("$dir can't be made");
        }
        writeAtomic(kopiaKeysFile(), jsonEncode(['v' => 1] + $memory) . "\n", 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Mr. Backup: where Kopia\'s keys lie could not be noted: ' . $e->getMessage());
    }
    kopiaKeysEngine($settings, kopiaKeysStays($folders, $at['children'], $h['binds'] ?? backupPlanParts()['containers'] ?? [], [...array_column($finds, 'container'), (string) ($find['container'] ?? '')]), $h['mounts'] ?? null);
    return $memory;
}

/**
 * What every page goes by: the last look (kopiaKeysLook()) against the settings and datasets as they stand now: {container, share, rel, path (the
 * container's folder now, null none), env (names), own (that folder is a dataset of its own), stored (an old copy of it in the storeroom,
 * null none), folders, partners, usb, disks (every USB disk of plain files: id, name), stays, past, looked (the shares looked through to the end), env_sure (Docker
 * and the templates answered), time (of the look, 0: none yet)}; null: no Kopia here, and no trace of one. No disk is touched: a look that is
 * due is asked for (kopiaKeysAsk()) - $open: somebody opens the setup; null: only read, the Night Watchman asks for nothing. $h (the tests'): as kopiaKeysLook() and kopiaKeysDue().
 */
function kopiaKeysKept(array $settings, ?bool $open = false, array $h = []): ?array
{
    $at = kopiaKeysNow($settings, $h);
    $memory = kopiaKeysMemory();
    $configured = (string) backupSetting($settings, 'kopia', 'container', '');
    if ($open !== null && ($at['shares'] || $configured !== '') && ($why = kopiaKeysDue($memory, $at['stamp'], $open, $h)) !== null) {
        kopiaKeysAsk($at['stamp'], $why);
    }
    $whole = array_map(fn ($l) => $l['whole'], $memory['looks']);
    $folders = kopiaKeysFolders($memory['find'], array_intersect_key($memory['found'], array_flip($at['shares'])), $at['children']);
    $container = $memory['find']['container'] ?? ($memory['time'] === 0 && $configured !== '' ? $configured : null);
    if ($container === null && !$folders && !$memory['env']['names'] && !$memory['sent']) {
        return null;
    }
    $partners = kopiaKeysPartners($settings, $folders, $memory['env'], $whole, $at['truth'], $at['ended']);
    $now = array_values(array_filter($folders, fn ($f) => $f['kind'] === 'now'))[0] ?? null;
    $disks = array_filter($at['targets'], fn ($t) => ($t['mode'] ?? '') === 'files');
    return ['container' => $container, 'share' => $now['share'] ?? null, 'rel' => $now['rel'] ?? null, 'path' => $now['path'] ?? null, 'env' => $memory['env']['names'],
        'own' => $now['own'] ?? false, 'stored' => array_values(array_filter($folders, fn ($f) => $f['kind'] === 'stored' && !$f['own']))[0]['path'] ?? null,
        'folders' => $folders, 'partners' => $partners, 'usb' => kopiaKeysUsb($settings, $folders, $memory['env'], $whole, $at['targets'], $h['app_shares'] ?? null),
        'disks' => array_values(array_map(fn ($id, $t) => ['id' => (string) $id, 'name' => (string) ($t['name'] ?? $id)], array_keys($disks), $disks)),
        'stays' => kopiaKeysStays($folders, $at['children'], $h['binds'] ?? backupPlanParts()['containers'] ?? [], [(string) $container]), 'past' => kopiaKeysPast($memory['sent'], $partners, $settings, $at['truth'], $at['ended']),
        'looked' => array_values(array_filter($at['shares'], fn ($x) => $whole[$x] ?? false)), 'env_sure' => $memory['env']['sure'], 'time' => $memory['time']];
}

/** Looked at since the state was made: the state anew; and a look that waits for a run's end (every few seconds) */
function kopiaKeysTick(): void
{
    static $last = null;
    if ($last === null || hrtime(true) - $last > 5e9) {
        $last = hrtime(true);
        kopiaKeysWaited();
    }
    clearstatcache(true, kopiaKeysFile());
    $at = (int) @filemtime(kopiaKeysFile());
    if ($at !== ($GLOBALS['kopiaKeysSeen'] ??= $at)) {
        $GLOBALS['kopiaKeysSeen'] = $at;
        backupScan();
    }
}

/** The pools and disks a share lies on, as the last look at the server says; null: it doesn't list the share */
function kopiaKeysLocations(string $share): ?array
{
    $row = array_column(is_array($p = backupPlanParts()['shares'] ?? null) ? $p : [], null, 'name')[$share] ?? null;
    return is_string($row['locations'] ?? null) ? array_values(array_filter(array_map('trim', explode(',', $row['locations'])))) : null;
}
