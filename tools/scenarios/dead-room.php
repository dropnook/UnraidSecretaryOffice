#!/usr/bin/php
<?php
// The fresh room of the release test «server dead» (tools/scenarios/README.md, «Server dead»): a test server is made to
// look like a new one by RENAMING everything that is on it, and put back afterwards. Runs on the server, as root.
//
//   dead-room.php check     --ip <address>     the guards alone; reads, changes nothing
//   dead-room.php enter     --ip <address> [--wall <address> --port <n>] [--until <HH:MM>]
//                                              --until: a HELD room, for a person who may do anything in it (see «held» below)
//   dead-room.php made      ds|dir|flash <name>   the room is about to make this (noted BEFORE it is made)
//   dead-room.php leave                        everything back as it was; the one command for every case - a killed
//                                              enter, a killed leave, a clean reboot anywhere, the room in use
//   dead-room.php status                       what is open, read from the journal
//   dead-room.php inventory live|quiet         the inventory as JSON (quiet: only meaningful with Docker and the agent off)
//
//   dead-room.php watch                        started by a held enter: calls leave at the time given, also without the Mac
//
// HELD: nobody notes what a person makes, so everything that is new since enter belongs to the room and goes: datasets
// and whatever lies at the top of a disk, and on the flash each file is put back from a copy made before. The VM service
// may be on (it was off at enter: guards()), apps and VMs may run, a shell may stand in a folder. What can't be put back
// without a restart is only said (README.md, «A room for a person»).
//
// Exit codes: 0 done (check: free to enter, leave: proven the same as before), 1 red (it says what), 2 refused, nothing
// was changed, 3 not back yet: the journal stays, call leave again.
//
// THE RULES
//   1. A step is written to the journal on the flash, and flushed, BEFORE it happens. A journal file that is torn was
//      never acted on.
//   2. leave doesn't believe the journal about what happened, only about what was PLANNED: for each step it looks at
//      what is really there (at home, in the park, both, neither) and at its identity (a dataset's guid, a folder's
//      inode, a flash folder's content). So a step can be undone twice, or without having happened.
//   3. Nothing is copied and deleted: datasets and folders are renamed inside their own file system. (One exception: the
//      plugin's folder in RAM, see ramMove().)
//   4. What lies at a parked name when leave comes was made in the room: it is moved aside first. It is deleted only when
//      the room noted it with «made» (or this script made it); anything else stays in the park and is reported.
//   5. Docker and the office run only while the data is at home.
declare(strict_types=1);

const J = '/boot/config/plugins/uso-dead';              // the journal
const PLUG = 'unraid-secretary-office';
const PARK_DS = 'uso-dead-park';                        // <pool>/uso-dead-park: never mounted
const PARK_DIR = '.uso-dead';                           // /mnt/<disk>/.uso-dead: a dot folder is no share
const NOTE = '/tmp/uso-dead-busy';                      // for everybody who looks whether this server is free
const CHAIN = 'USO-DEAD';
/** What the plugin has in RAM, and where it waits: beside its place, under a name that Unraid doesn't look at. */
const RAM_HOMES = [
    '/var/log/plugins/' . PLUG . '.plg' => '/var/log/.uso-dead-plg',
    '/usr/local/emhttp/plugins/' . PLUG => '/usr/local/emhttp/plugins/.uso-dead-' . PLUG,
    '/var/run/' . PLUG => '/var/run/.uso-dead-' . PLUG,
    '/usr/local/lib/' . PLUG => '/usr/local/lib/.uso-dead-' . PLUG,
    '/mnt/addons/UnraidSecretaryOffice' => '/mnt/addons/.uso-dead-UnraidSecretaryOffice',
];
const SPACE_POOL = 12 * 1024 ** 3;
const SPACE_FLASH = 300 * 1024 ** 2;

final class Stop extends RuntimeException {}             // a red end; enter calls leave, leave keeps the journal
final class Refuse extends RuntimeException {}           // before anything was changed

putenv('PATH=' . (getenv('USO_DEAD_BIN') ?: '') . ':/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin');
putenv('LC_ALL=C.UTF-8');
// a lost connection ends nothing half-way (an empty handler, not «ignore»: that would be handed down to the agent and everything else started here)
if (function_exists('pcntl_signal')) { foreach ([SIGHUP, SIGPIPE] as $s) { pcntl_signal($s, static function (): void {}); } }
umask(022);                                             // what is started here (the agent, Docker) and unpacked goes on living with it; private folders are made 0700
set_error_handler(static function (int $no, string $msg): bool { $GLOBALS['lastWarning'] = $msg; return true; });

// ---------------------------------------------------------------------------------------------------------- small things

/** The self-test's sandbox: every path below one folder that says it is a sandbox. Live it is empty. */
function root(): string
{
    static $r = null;
    if ($r === null) {
        $r = rtrim((string) getenv('USO_DEAD_ROOT'), '/');
        if ($r !== '' && !is_file("$r/.uso-dead-sandbox")) { fwrite(STDERR, "USO_DEAD_ROOT is no sandbox\n"); exit(2); }
    }
    return $r;
}
function p(string $path): string { return root() . $path; }
function say(string $line): void { fwrite(STDOUT, date('H:i:s ') . $line . "\n"); }
function there(string $path): bool { clearstatcache(); return is_link(p($path)) || file_exists(p($path)); }

/** The self-test kills this process at every point in turn (USO_DEAD_KILL=<n>); live the same shows a forced interruption. */
function point(string $name): void
{
    static $n = 0;
    $n++;
    $at = (string) getenv('USO_DEAD_KILL');
    if ($at !== '' && ($at === (string) $n || $at === $name)) {
        fwrite(STDERR, "killed at point $n ($name)\n");
        posix_kill(getmypid(), SIGKILL);
    }
    if (getenv('USO_DEAD_POINTS')) { file_put_contents((string) getenv('USO_DEAD_POINTS'), "$n $name\n", FILE_APPEND); }
}

/** @param list<string> $cmd @return array{0:int,1:string} exit code and output (both streams) */
function run(array $cmd, int $timeout = 120, ?string $in = null): array
{
    if (root() !== '') {                                 // the self-test's server: zfs, docker, emcmd … played in this process
        require_once (string) getenv('USO_DEAD_FAKE');
        $x = sandbox_run($cmd);
        if ($x !== null) { return $x; }
    }
    $out = tempnam(sys_get_temp_dir(), 'usod');
    $h = proc_open($cmd, [0 => $in === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']], $pipes, '/');
    if (!is_resource($h)) { @unlink($out); return [127, "could not start $cmd[0]"]; }
    if ($in !== null) { fwrite($pipes[0], $in); fclose($pipes[0]); }
    $end = hrtime(true) + $timeout * 1e9;
    do {
        $st = proc_get_status($h);
        if (!$st['running']) { break; }
        usleep(20000);
    } while (hrtime(true) < $end);
    if ($st['running']) { proc_terminate($h, SIGTERM); usleep(300000); proc_terminate($h, SIGKILL); $code = 124; } else { $code = $st['exitcode']; }
    proc_close($h);
    $text = (string) file_get_contents($out);
    @unlink($out);
    return [$code, $text];
}
/** The same, its output needed: a failure ends the step. @param list<string> $cmd */
function must(array $cmd, int $timeout = 120): string
{
    [$c, $o] = run($cmd, $timeout);
    if ($c !== 0) { throw new Stop(implode(' ', $cmd) . " failed ($c): " . trim(substr($o, 0, 400))); }
    return $o;
}
/** @return list<list<string>> */
function rows(string $out): array
{
    return array_map(static fn(string $l): array => explode("\t", $l), array_values(array_filter(explode("\n", $out), static fn(string $l): bool => $l !== '')));
}
function until(int $seconds, callable $what): bool
{
    $end = hrtime(true) + (root() !== '' ? min($seconds, 2) : $seconds) * 1e9;
    do { if ($what()) { return true; } usleep(root() !== '' ? 20000 : 500000); } while (hrtime(true) < $end);
    return (bool) $what();
}
function flush_to_disk(string $path): void { run(['sync', '-f', p($path)], 60); }
/** A small file written, flushed and read back. */
function put(string $path, string $text): void
{
    $f = fopen(p($path), 'wb');
    if (!$f || fwrite($f, $text) !== strlen($text) || !fflush($f) || !fsync($f) || !fclose($f)) { throw new Stop("could not write $path"); }
    flush_to_disk(dirname($path));
    if (file_get_contents(p($path)) !== $text) { throw new Stop("$path reads back different"); }
}
/** A file replaced in one go (a crash leaves the old or the new one). */
function replace(string $path, string $text): void
{
    $mode = there($path) ? fileperms(p($path)) & 07777 : 0600;
    $tmp = "$path.uso-dead-tmp";
    put($tmp, $text);
    chmod(p($tmp), $mode);
    point('replace:written');
    if (!rename(p($tmp), p($path))) { throw new Stop("could not replace $path"); }
    flush_to_disk(dirname($path));
}
/** @return array<string,array<string,string>> an Unraid .ini by section ('' for lines before one) */
function ini(string $path): array
{
    $out = []; $sec = '';
    foreach (preg_split('/\r?\n/', (string) @file_get_contents(p($path))) as $l) {
        if (preg_match('/^\["?(.*?)"?\]$/', $l, $m)) { $sec = $m[1]; $out[$sec] = []; }
        elseif (preg_match('/^([A-Za-z0-9_.]+)="?(.*?)"?$/', $l, $m)) { $out[$sec][$m[1]] = $m[2]; }
    }
    return $out;
}
function var_ini(string $key): string { return ini('/var/local/emhttp/var.ini')[''][$key] ?? ''; }
function emcmd(string $q): void { [$c, $o] = run(['emcmd', $q], 60); if ($c !== 0) { throw new Stop("emcmd $q: " . trim(substr($o, 0, 200))); } }
/** Through bash: Unraid's script begins with «#/bin/bash», without the «!», and only a shell starts such a file. */
function update_cron(): void { must(['bash', '/usr/local/sbin/update_cron'], 60); }
/** Unraid's PHP counts in UTC on the command line, cron and people in the server's own time. */
function own_time(): void { $z = var_ini('timeZone'); if (in_array($z, timezone_identifiers_list(), true)) { date_default_timezone_set($z); } }
function boot_id(): string { return trim((string) @file_get_contents(p('/proc/sys/kernel/random/boot_id'))); }

/** @return list<string> array disks and pools mounted under /mnt (cache, disk1 …) */
function disks(): array
{
    $out = [];
    foreach (mounts() as $m) {
        if (preg_match('~^/mnt/([^/]+)$~', $m['at'], $x) && !in_array($x[1], ['user', 'user0', 'addons', 'disks', 'remotes', 'rootshare'], true)) { $out[$x[1]] = true; }
    }
    $out = array_keys($out); sort($out);
    return $out;
}
/** @return list<array{at:string,type:string,src:string,root:string}> */
function mounts(string $file = '/proc/self/mountinfo'): array
{
    $out = [];
    foreach (explode("\n", (string) @file_get_contents(p($file))) as $l) {
        $f = explode(' ', $l);
        $dash = array_search('-', $f, true);
        if ($dash === false || $dash < 6) { continue; }
        $un = static fn(string $s): string => preg_replace_callback('/\\\\([0-7]{3})/', static fn(array $m): string => chr((int) octdec($m[1])), $s);
        $out[] = ['at' => $un($f[4]), 'root' => $un($f[3]), 'type' => $f[$dash + 1], 'src' => $un($f[$dash + 2])];
    }
    return $out;
}
function mounted(string $at): bool { foreach (mounts() as $m) { if ($m['at'] === $at) { return true; } } return false; }
/** Every mount of a snapshot in any process' namespace: renaming a dataset whose snapshot is mounted somewhere can panic the kernel. @return list<string> */
function snap_mounts(): array
{
    $out = [];
    foreach (glob(p('/proc/[0-9]*/mountinfo')) ?: [] as $f) {
        foreach (mounts(substr($f, strlen(root()))) as $m) { if ($m['type'] === 'zfs' && str_contains($m['src'], '@')) { $out["$m[src] at $m[at]"] = true; } }
    }
    foreach (mounts() as $m) { if ($m['type'] === 'zfs' && str_contains($m['src'], '@')) { $out["$m[src] at $m[at]"] = true; } }
    return array_keys($out);
}

// --------------------------------------------------------------------------------------------------------------- ZFS

/** @return array<string,array<string,string>> every file system and volume by name */
function datasets(): array
{
    $out = [];
    foreach (rows(must(['zfs', 'list', '-Hp', '-t', 'filesystem,volume', '-o', 'name,guid,type,mounted,canmount,mountpoint,encryption,creation'])) as $r) {
        $out[$r[0]] = ['guid' => $r[1], 'type' => $r[2], 'mounted' => $r[3], 'canmount' => $r[4], 'mountpoint' => $r[5], 'encryption' => $r[6], 'creation' => $r[7]];
    }
    ksort($out, SORT_STRING);
    return $out;
}
function ds_guid(string $ds): string { [$c, $o] = run(['zfs', 'get', '-Hp', '-o', 'value', 'guid', $ds]); return $c === 0 ? trim($o) : ''; }
function ds_free(): void { $s = snap_mounts(); if ($s) { throw new Stop('a snapshot is mounted, no dataset is renamed now: ' . implode('; ', array_slice($s, 0, 3))); } }
function ds_rename(string $from, string $to): void
{
    ds_free();
    $end = hrtime(true) + 30e9;
    for (;;) {                                           // a dataset is busy for a moment after its last user went
        [$c, $o] = run(['zfs', 'rename', $from, $to], 120);
        if ($c === 0) { return; }
        if (ds_guid($from) === '' && ds_guid($to) !== '') { return; }          // renamed, but mounting it complained
        if (root() !== '' || hrtime(true) >= $end) { throw new Stop("zfs rename $from: " . trim(substr($o, 0, 300))); }
        sleep(2);
    }
}

// ------------------------------------------------------------------------------------------------------------ journal

/** @return list<array<string,mixed>> the steps in order; a torn file was never acted on and is left out */
function steps(): array
{
    $out = [];
    $files = glob(p(J) . '/s[0-9][0-9][0-9][0-9].json') ?: [];
    sort($files);
    foreach ($files as $i => $f) {
        $t = (string) file_get_contents($f);
        $cut = strrpos(rtrim($t, "\n"), "\n");
        $body = $cut === false ? '' : substr($t, 0, $cut);
        if ($cut === false || hash('sha256', $body) !== trim(substr($t, $cut))) {
            if ($i !== count($files) - 1) { throw new Stop('the journal is damaged at ' . basename($f) . ', not only torn at its end - look by hand, nothing was changed'); }
            continue;
        }
        $s = json_decode($body, true);
        if (!is_array($s)) { throw new Stop('the journal is damaged at ' . basename($f)); }
        $s['n'] = (int) substr(basename($f), 1, 4);
        $out[] = $s;
    }
    return $out;
}
/** @param array<string,mixed> $args */
function step(string $kind, array $args = []): void
{
    $all = steps();                                      // a torn last file was never acted on: its number is used again
    $n = $all ? end($all)['n'] : 0;
    $body = json_encode(['kind' => $kind, 'at' => time()] + $args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    point("$kind:before");
    put(sprintf('%s/s%04d.json', J, $n + 1), $body . "\n" . hash('sha256', $body) . "\n");
    point("$kind:noted");
}
function mark(string $name): bool { return is_file(p(J . "/$name.mark")); }
function set_mark(string $name): void { if (!mark($name)) { put(J . "/$name.mark", date('c') . "\n"); point("mark:$name"); } }
/** @return list<array<string,mixed>> */
function of(array $steps, string $kind): array { return array_values(array_filter($steps, static fn(array $s): bool => $s['kind'] === $kind)); }
/** @return array<string,mixed> */
function head(): array
{
    $h = json_decode((string) @file_get_contents(p(J . '/head.json')), true);
    if (!is_array($h)) { throw new Stop('the journal has no readable head'); }
    return $h;
}

// ---------------------------------------------------------------------------------------------------------- inventory

/** One line per entry of a tree: type, size, mode, owner, time, inode and path. Never follows a link. @return array{n:int,sum:string} */
function tree(string $path, ?string $listing = null, bool $ino = true, bool $content = false): array
{
    $h = hash_init('sha256'); $n = 0;
    $gz = $listing !== null ? gzopen(p($listing), 'wb6') : null;
    $walk = static function (string $dir, string $rel) use (&$walk, $h, &$n, $gz, $ino, $content): void {
        $names = scandir($dir, SCANDIR_SORT_ASCENDING);
        if ($names === false) { throw new Stop("could not read $dir"); }
        foreach ($names as $e) {
            if ($e === '.' || $e === '..' || $e === '.zfs' || ($rel === '' && $e === PARK_DIR)) { continue; }      // .zfs (visible with snapdir=visible): a look into it mounts every snapshot
            $f = "$dir/$e"; $s = lstat($f);
            if ($s === false) { throw new Stop("could not look at $f"); }
            $type = $s['mode'] & 0170000; $isDir = $type === 0040000;
            $l = sprintf('%06o %d:%d %d %d %s ', $s['mode'], $s['uid'], $s['gid'], $isDir ? 0 : $s['size'], $s['mtime'], $ino ? $s['ino'] : '-');
            if ($type === 0120000) { $l .= '-> ' . readlink($f) . ' '; }
            if ($content && $type === 0100000) { $l .= md5_file($f) . ' '; }
            $l .= rawurlencode($rel . $e);
            hash_update($h, $l . "\n"); $n++;
            if ($gz) { gzwrite($gz, $l . "\n"); }
            if ($isDir) { $walk($f, $rel . $e . '/'); }
        }
    };
    if (is_dir(p($path)) && !is_link(p($path))) { $walk(p($path), ''); }
    if ($gz) { gzclose($gz); }
    return ['n' => $n, 'sum' => hash_final($h)];
}
function stat_line(string $path): string
{
    clearstatcache();
    $s = @lstat(p($path));
    if ($s === false) { return 'absent'; }
    return sprintf('%06o %d:%d%s', $s['mode'], $s['uid'], $s['gid'], is_link(p($path)) ? ' -> ' . readlink(p($path)) : '');
}

/** What must be the same while Docker and the office are off: all data, all settings. @return array<string,mixed> */
function inventory_quiet(?string $keep = null): array
{
    $out = ['dataset' => [], 'snapshot' => [], 'root' => [], 'flash' => [], 'share' => []];
    foreach (datasets() as $ds => $d) {
        if (str_contains($ds, '/' . PARK_DS)) { continue; }
        unset($d['creation']);
        $out['dataset'][$ds] = implode(' ', $d);
    }
    foreach (rows(must(['zfs', 'get', '-Hp', '-s', 'local,received', '-t', 'filesystem,volume', '-o', 'name,property,value', 'all'])) as $r) {
        if (!str_contains($r[0], '/' . PARK_DS)) { $out['dataset']["$r[0] $r[1]"] = $r[2] ?? ''; }
    }
    foreach (rows(must(['zfs', 'list', '-Hp', '-t', 'snapshot', '-o', 'name,guid,userrefs'])) as $r) {
        if (!str_contains($r[0], '/' . PARK_DS)) { $out['snapshot'][$r[0]] = "$r[1] $r[2]"; }
    }
    foreach (disks() as $d) {
        $out['root'][$d] = stat_line("/mnt/$d");
        foreach (scandir(p("/mnt/$d")) ?: [] as $e) {
            if ($e === '.' || $e === '..' || $e === PARK_DIR) { continue; }
            $t = tree("/mnt/$d/$e", $keep === null ? null : "$keep/" . rawurlencode("$d-$e") . '.gz');
            $s = lstat(p("/mnt/$d/$e"));
            $out['root']["$d/$e"] = stat_line("/mnt/$d/$e") . " ino $s[ino]" . (is_dir(p("/mnt/$d/$e")) ? " $t[n] entries $t[sum]" : " $s[size] $s[mtime]");
        }
    }
    $out['flash'] = inventory_flash();
    $out['share'] = inventory_shares();
    $out['user'] = [];
    foreach (scandir(p('/mnt/user')) ?: [] as $e) { if ($e !== '.' && $e !== '..') { $out['user'][$e] = stat_line("/mnt/user/$e"); } }
    $out['plugin'] = inventory_plugin();
    $out['usb'] = inventory_usb();                       // here and not below: the office itself may look at such a disk
    return $out;
}
/** @return array<string,string> md5 of every file in /boot/config but the few that Unraid writes on its own */
function inventory_flash(): array
{
    $out = []; $base = p('/boot/config');
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr((string) $f, strlen($base) + 1);
        if (preg_match('~^(plugins/uso-dead(/|$)|random-seed$|super\.(dat|old)|forcesync$|drift$|parity-checks\.log$|plugins/dynamix/mover\.cron$|.*\.uso-dead-tmp$)~', $rel)) { continue; }
        // disk.cfg and the pools' cfgs are written anew by every array start, with the same content
        $out[$rel] = $f->isDir() ? 'dir' : $f->getSize() . ' ' . md5_file((string) $f);
    }
    ksort($out, SORT_STRING);
    return $out;
}
/** @return array<string,string> what Unraid itself says about each share (not its fill level) */
function inventory_shares(): array
{
    $out = [];
    foreach (ini('/var/local/emhttp/shares.ini') as $s => $k) {
        if ($s === '') { continue; }
        $l = '';
        foreach (['allocator', 'splitLevel', 'floor', 'include', 'exclude', 'useCache', 'cachePool', 'cachePool2', 'cow', 'exclusive', 'hasCfg'] as $f) { $l .= "$f=" . ($k[$f] ?? '') . ' '; }
        $out[$s] = trim($l);
    }
    ksort($out, SORT_STRING);
    return $out;
}
/** @return array<string,string> the plugin's folder in RAM: which build it is, by content */
function inventory_plugin(): array
{
    $t = tree('/usr/local/emhttp/plugins/' . PLUG, null, false, true);
    return ['tree' => "$t[n] entries $t[sum]", 'registered' => stat_line('/var/log/plugins/' . PLUG . '.plg'), 'gdb' => tree('/usr/local/lib/' . PLUG, null, false, true)['sum']];
}

/** What must be the same while everything runs. @return array<string,mixed> */
function inventory_live(): array
{
    $out = ['container' => [], 'image' => [], 'volume' => [], 'network' => [], 'service' => [], 'top' => []];
    if (docker_up()) {
        foreach (containers() as $c) { $out['container'][$c['name']] = "$c[id] $c[image] " . ($c['running'] ? 'running' : 'stopped') . " restart=$c[restart] nets=$c[nets] mounts=$c[mounts]"; }
        foreach (rows(must(['docker', 'image', 'ls', '-a', '--no-trunc', '--format', "{{.ID}}\t{{.Repository}}:{{.Tag}}"])) as $r) { $out['image']["$r[0] $r[1]"] = 'there'; }
        foreach (rows(must(['docker', 'volume', 'ls', '--format', '{{.Name}}'])) as $r) { $out['volume'][$r[0]] = 'there'; }
        // bridge, host, none and br0 get a new id at every start of Docker
        foreach (rows(must(['docker', 'network', 'ls', '--no-trunc', '--format', "{{.Name}}\t{{.Driver}}\t{{.ID}}"])) as $r) {
            $out['network'][$r[0]] = $r[1] . (preg_match('/^(bridge|host|none|br\d+|eth\d+|bond\d+|wg\d+)(\.\d+)?$/', $r[0]) ? '' : " $r[2]");
        }
    }
    $out['service'] = ['docker' => docker_up() ? 'on' : 'off', 'libvirt' => pids('libvirtd') ? 'on' : 'off', 'agent' => agent_runs() ? 'on' : 'off',
        'array' => var_ini('fsState'), 'cron' => md5((string) @file_get_contents(p('/etc/cron.d/root'))), 'keys' => md5((string) @file_get_contents(p('/root/.ssh/authorized_keys'))),
        'docker.cfg' => md5((string) @file_get_contents(p('/boot/config/docker.cfg'))), 'domain.cfg' => md5((string) @file_get_contents(p('/boot/config/domain.cfg')))];
    $out['plugin'] = inventory_plugin();
    foreach (disks() as $d) { foreach (scandir(p("/mnt/$d")) ?: [] as $e) { if ($e !== '.' && $e !== '..' && $e !== PARK_DIR) { $out['top']["$d/$e"] = stat_line("/mnt/$d/$e"); } } }
    return $out;
}
/** Disks Unraid doesn't use: size, file system, the first 4 MiB, how much was ever written to them since the boot. @return array<string,string> */
function inventory_usb(): array
{
    $out = [];
    foreach (ini('/var/local/emhttp/devs.ini') as $d) {
        $dev = $d['device'] ?? '';
        if ($dev === '') { continue; }
        $id = $d['id'] ?? $dev;
        $stat = preg_split('/\s+/', trim((string) @file_get_contents(p("/sys/block/$dev/stat"))));
        $uuid = '';
        foreach (glob(p("/dev/$dev") . '[0-9]*') ?: [] as $part) { $uuid .= trim(run(['blkid', '-c', '/dev/null', '-s', 'UUID', '-o', 'value', substr($part, strlen(root()))])[1]) . ' '; }
        $f = @fopen(p("/dev/$dev"), 'rb');
        $head = $f ? md5((string) stream_get_contents($f, 4 * 1024 * 1024)) : 'unreadable';
        if ($f) { fclose($f); }
        $used = 'not mounted';
        foreach (mounts() as $m) { if (str_starts_with($m['src'], "/dev/$dev")) { $used = "mounted at $m[at]"; } }
        $out[$id] = ($d['sectors'] ?? '') . " sectors, uuid $uuid, head $head, $used";
        $out["$id written"] = $stat[6] ?? '';
    }
    return $out;
}
/** Every path below /tmp with size and time, for «nothing of the other workers' is missing». */
function list_tmp(string $file): int
{
    $gz = gzopen(p($file), 'wb6'); $n = 0;
    $walk = static function (string $dir, string $rel) use (&$walk, $gz, &$n): void {
        foreach (@scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') { continue; }
            $s = @lstat("$dir/$e");
            if ($s === false || in_array($s['mode'] & 0170000, [0140000, 0010000], true)) { continue; }                 // sockets and pipes
            $isDir = ($s['mode'] & 0170000) === 0040000;
            gzwrite($gz, sprintf("%06o %d %d %s\n", $s['mode'], $isDir ? 0 : $s['size'], $isDir ? 0 : $s['mtime'], rawurlencode("$rel$e"))); $n++;
            if ($isDir) { $walk("$dir/$e", "$rel$e/"); }
        }
    };
    $walk(p('/tmp'), '');
    gzclose($gz);
    return $n;
}
/** @return list<string> what of that list is missing or changed now */
function tmp_missing(string $file): array
{
    $out = [];
    // gui.search: Unraid's index of its own page search, made anew whenever somebody opens a page (2.0.3: an open tab made a release red)
    $own = '~^(emhttp(/|$)|plugins(/|$)|gui\.search(/|$)|notifications(/|$)|usod|php|sess_|uso-scenarios\.lock$|uso-dead|user\.scripts|fix\.common|dynamix|\.s\.|tmux-|community\.applications(/|$))~';
    $grows = '~(\.lock|\.pid|\.log|\.out)$~';           // must be there, may have changed
    foreach (gzfile(p($file)) ?: [] as $l) {
        [$mode, $size, $mtime, $path] = explode(' ', rtrim($l, "\n"), 4);
        $rel = rawurldecode($path);
        if (preg_match($own, $rel)) { continue; }
        $s = @lstat(p("/tmp/$rel"));
        if ($s === false) { $out[] = "$rel is missing"; continue; }
        if (preg_match($grows, $rel)) { continue; }
        if (sprintf('%06o', $s['mode']) !== $mode) { $out[] = "$rel has another mode"; }
        elseif (($s['mode'] & 0170000) !== 0040000 && ((string) $s['size'] !== $size || (string) $s['mtime'] !== $mtime)) { $out[] = "$rel changed"; }
    }
    return $out;
}

/** @return list<string> what differs, one line each @param array<string,mixed> $a @param array<string,mixed> $b */
function diff(array $a, array $b): array
{
    $out = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
        $x = $a[$k] ?? []; $y = $b[$k] ?? [];
        foreach (array_unique(array_merge(array_keys($x), array_keys($y))) as $i) {
            if (($x[$i] ?? null) === ($y[$i] ?? null)) { continue; }
            $out[] = "$k $i: " . (!array_key_exists($i, $y) ? 'GONE (was ' . substr((string) $x[$i], 0, 120) . ')' : (!array_key_exists($i, $x) ? 'NEW ' . substr((string) $y[$i], 0, 120) : 'was ' . substr((string) $x[$i], 0, 160) . ' | is ' . substr((string) $y[$i], 0, 160)));
        }
    }
    return $out;
}

// ------------------------------------------------------------------------------------------------- Docker and the office

/** @return list<int> */
function pids(string $name): array { [$c, $o] = run(['pidof', $name], 10); return $c === 0 ? array_map('intval', preg_split('/\s+/', trim($o))) : []; }
function docker_up(): bool { return pids('dockerd') !== [] && run(['docker', 'info', '--format', '{{.ID}}'], 20)[0] === 0; }
/** @return list<array<string,mixed>> */
function containers(): array
{
    $ids = array_column(rows(must(['docker', 'ps', '-aq', '--no-trunc'])), 0);
    if (!$ids) { return []; }
    $out = [];
    foreach (json_decode(must(array_merge(['docker', 'inspect'], $ids)), true) ?: [] as $c) {
        $nets = array_keys($c['NetworkSettings']['Networks'] ?? []); sort($nets);
        $mnt = array_map(static fn(array $m): string => ($m['Source'] ?? '') . ':' . ($m['Destination'] ?? ''), $c['Mounts'] ?? []); sort($mnt);
        $out[] = ['id' => $c['Id'], 'name' => ltrim($c['Name'], '/'), 'image' => $c['Image'], 'running' => (bool) ($c['State']['Running'] ?? false), 'paused' => (bool) ($c['State']['Paused'] ?? false),
            'started' => (string) ($c['State']['StartedAt'] ?? ''), 'fell' => ($c['State']['ExitCode'] ?? 0) !== 0 ? (int) strtotime(substr((string) ($c['State']['FinishedAt'] ?? ''), 0, 19) . 'Z') : 0, 'restart' => (string) ($c['HostConfig']['RestartPolicy']['Name'] ?? ''), 'nets' => implode(',', $nets), 'mounts' => substr(md5(implode("\n", $mnt)), 0, 8)];
    }
    usort($out, static fn(array $a, array $b): int => strcmp($a['started'], $b['started']));
    return $out;
}
/** In the order they had, and believed only when all of them have run for a while: an app that comes up before its database
 *  is ready falls over a second later, after a look that came too early. @param list<array{id:string,name:string}> $was */
function containers_back(array $was): void
{
    $tries = []; $since = null; $sandbox = root() !== ''; $end = hrtime(true) + ($sandbox ? 3 : 240) * 1e9;
    do {
        $now = array_column(containers(), null, 'id'); $down = false;
        foreach ($was as $c) {
            if (!isset($now[$c['id']]) || $now[$c['id']]['running']) { continue; }
            $down = true;
            $n = $tries[$c['id']] = ($tries[$c['id']] ?? 0) + 1;
            if ($n > 6) { continue; }
            [$rc, $o] = run(['docker', 'start', $c['id']], 120);
            say("  $c[name] " . ($rc === 0 ? ($n === 1 ? 'started' : "had stopped again, started (try $n)") : 'DOES NOT START: ' . trim(substr($o, 0, 200))));
            point('container:started');
        }
        $since = $down ? null : ($since ?? hrtime(true));
        if ($since !== null && hrtime(true) - $since >= ($sandbox ? 0.08 : 30) * 1e9) { return; }
        usleep($sandbox ? 20000 : 5000000);
    } while (hrtime(true) < $end);
    say('  not all of the apps stay up');                   // the inventory says which
}
function cfg_with(string $text, string $key, string $value): string { return (string) preg_replace('/^' . $key . '="[^"\r\n]*"/m', "$key=\"$value\"", $text, 1); }
/** Docker off the way Unraid's settings page does it: the folder it keeps its data in is let go only then. docker.cfg first, so that a boot in between doesn't start it. */
function docker_off(): void
{
    $cfg = (string) file_get_contents(p('/boot/config/docker.cfg'));
    $no = cfg_with($cfg, 'DOCKER_ENABLED', 'no');
    if (!str_contains($no, 'DOCKER_ENABLED="no"')) { throw new Stop('docker.cfg has no DOCKER_ENABLED line'); }
    if ($no !== $cfg) { replace('/boot/config/docker.cfg', $no); }
    point('docker-off:cfg');
    if (!pids('dockerd') && !mounted('/var/lib/docker')) { return; }
    emcmd('cmdStatus=Apply');
    point('docker-off:asked');
    if (!until(150, static fn(): bool => !pids('dockerd') && !mounted('/var/lib/docker'))) {
        if (pids('dockerd')) { run(['/etc/rc.d/rc.docker', 'stop'], 180); }
        if (!pids('dockerd') && mounted('/var/lib/docker')) { run(['umount', '/var/lib/docker'], 30); }
    }
    if (pids('dockerd') || mounted('/var/lib/docker')) { throw new Stop('Docker does not stop, or /var/lib/docker stays mounted'); }
}
/** The VM service off as Unraid's settings page does it; enter only begins where it is off, so whatever runs is the room's. */
function vms_off(): void
{
    $file = '/boot/config/domain.cfg';
    $cfg = (string) @file_get_contents(p($file));
    $no = cfg_with($cfg, 'SERVICE', 'disable');
    if ($no !== $cfg) { replace($file, $no); }
    point('vms-off:cfg');
    if (!pids('libvirtd') && !mounted('/etc/libvirt')) { return; }
    say("the room's VM service off");
    if (pids('qemu-system-x86_64')) { run(['/etc/rc.d/rc.libvirt', 'stopvm'], 240); point('vms-off:vms'); }
    emcmd('cmdStatus=Apply');
    point('vms-off:asked');
    $off = static fn(): bool => !pids('libvirtd') && !mounted('/etc/libvirt');
    if (!until(150, $off)) {
        if (pids('libvirtd')) { run(['/etc/rc.d/rc.libvirt', 'stop'], 180); }
        if (!pids('libvirtd') && mounted('/etc/libvirt')) { run(['umount', '/etc/libvirt'], 30); }
    }
    if (!$off() || pids('qemu-system-x86_64')) { throw new Stop('the VM service does not stop, or /etc/libvirt stays mounted'); }
}
function docker_on(string $cfg): void
{
    if ((string) file_get_contents(p('/boot/config/docker.cfg')) !== $cfg) { replace('/boot/config/docker.cfg', $cfg); }
    point('docker-on:cfg');
    if (!str_contains($cfg, 'DOCKER_ENABLED="yes"')) { return; }
    if (!docker_up()) { emcmd('cmdStatus=Apply'); }
    if (!until(180, 'docker_up')) { throw new Stop('Docker does not start'); }
    point('docker-on:up');
}
function agent_runs(): bool
{
    $pid = (int) trim((string) @file_get_contents(p('/var/run/' . PLUG . '/supervisor.pid')));
    return $pid > 0 && str_contains((string) @file_get_contents(p("/proc/$pid/cmdline")), 'agent.sh');
}
function agent(string $what): void
{
    $sh = '/usr/local/emhttp/plugins/' . PLUG . '/scripts/agent.sh';
    if (!is_file(p($sh))) { return; }
    // its children must not inherit anything of this call (a lock, the login's session)
    run(['env', '-u', 'XDG_RUNTIME_DIR', '-u', 'SSH_CLIENT', '-u', 'SSH_CONNECTION', '-u', 'SSH_TTY', '-u', 'SSH_AUTH_SOCK', 'setsid', 'bash', p($sh), $what], 120);
}
function agent_off(): void
{
    agent('stop');
    if (!until(60, static fn(): bool => !agent_runs())) { throw new Stop("the office's agent does not stop"); }
    // what it handed to atd outlives it and would write while the data moves
    $jobs = static fn(): array => preg_grep('~/' . PLUG . '/(backup/(backup|setup)\.sh|agent/agent\.php job )~', processes());
    if (!until(240, static fn(): bool => !$jobs())) { throw new Stop("a job of the office still runs: " . substr((string) current($jobs()), 0, 120)); }
}

// ------------------------------------------------------------------------------------------------------------- guards

/** Command lines of everything that runs but this process and its parents. @return array<int,string> */
function processes(): array
{
    $mine = []; $pid = getmypid();
    while ($pid > 1 && !isset($mine[$pid])) { $mine[$pid] = true; $pid = preg_match('/^PPid:\s+(\d+)/m', (string) @file_get_contents(p("/proc/$pid/status")), $m) ? (int) $m[1] : 0; }
    $out = [];
    foreach (glob(p('/proc/[0-9]*/cmdline')) ?: [] as $f) {
        $pid = (int) basename(dirname($f));
        $c = trim(str_replace("\0", ' ', (string) @file_get_contents($f)));
        if ($c !== '' && !isset($mine[$pid])) { $out[$pid] = $c; }
    }
    return $out;
}
/** @return list<string> everything that speaks against entering, all of it at once */
function guards(string $ip): array
{
    $no = [];
    if (root() === '' && posix_geteuid() !== 0) { return ['not root']; }
    if (!preg_match('~\binet ' . preg_quote($ip, '~') . '/~', run(['ip', '-o', '-4', 'addr'])[1])) { return ["this server does not have the address $ip: the wrong one"]; }
    if (there(J)) { return ['an open journal in ' . J . ' - call leave first']; }
    foreach (['mdState' => 'STARTED', 'fsState' => 'Started', 'mdResyncPos' => '0', 'shareMoverActive' => 'no'] as $k => $v) {
        if (var_ini($k) !== $v) { $no[] = "Unraid says $k=" . var_ini($k) . ", not $v"; }
    }
    $busy = '~(tests/run\.php|run-local\.sh|/backup/(backup|setup)\.sh|agent\.php job |/usr/local/sbin/mover\b|\bzfs (send|recv|receive|rename|destroy|rollback|create|snapshot)\b|\brsync\b|\bkopia snapshot\b|plugin (install|update|remove)|/tmp/uso-[^ ]*\.sh\b|dev-sync|\btar .*/(mnt|boot)/|\bqemu-system)~';
    foreach (processes() as $pid => $c) { if (preg_match($busy, $c)) { $no[] = "busy: $pid " . substr($c, 0, 120); } }
    $at = trim(run(['atq'])[1]);
    if ($at !== '') { $no[] = "jobs wait in atd's queue: " . substr($at, 0, 120); }
    foreach (cron_soon(45) as $l) { $no[] = "due within 45 minutes: $l"; }
    if (pids('libvirtd')) { $no[] = 'the VM service is on: this room knows only servers where it is off'; }
    if (there('/boot/config/plugins/' . PLUG . '/usonet')) { $no[] = 'the office is in the USO network'; }
    if (there('/var/run/' . PLUG . '/fanboy/journal.json')) { $no[] = 'Fanboy steers fans here'; }
    foreach (['/boot/config/docker.cfg', '/boot/config/shares', '/boot/config/plugins/' . PLUG . '.plg', '/usr/local/emhttp/plugins/' . PLUG . '/scripts/agent.sh'] as $f) { if (!there($f)) { $no[] = "$f is missing"; } }
    if (!str_contains((string) @file_get_contents(p('/boot/config/docker.cfg')), 'DOCKER_ENABLED="yes"') || !docker_up()) { $no[] = 'Docker is not on'; }
    else { foreach (containers() as $c) { if ($c['paused']) { $no[] = "container $c[name] is paused"; } elseif (!$c['running'] && $c['fell'] > time() - 900) { $no[] = "container $c[name] fell over a moment ago: is that how it should be?"; } } }

    $all = datasets(); $disks = disks();
    if (!$disks) { $no[] = 'no disk is mounted'; }
    foreach ($all as $ds => $d) {
        $pool = explode('/', $ds)[0]; $rest = substr($ds, strlen($pool));
        if (str_contains($ds, '/' . PARK_DS)) { $no[] = "a park is left over: $ds"; }
        if ($d['type'] !== 'filesystem') { $no[] = "$ds is a $d[type]"; }
        if ($d['encryption'] !== 'off') { $no[] = "$ds is encrypted"; }
        if (!in_array($pool, $disks, true)) { $no[] = "the pool $pool is not mounted under /mnt"; }
        elseif (!in_array($d['mountpoint'], ["/mnt/$pool$rest", 'none', 'legacy'], true)) { $no[] = "$ds is mounted at an unusual place: $d[mountpoint]"; }
        elseif ($d['mountpoint'] === "/mnt/$pool$rest" && $d['canmount'] === 'on' && $d['mounted'] !== 'yes') { $no[] = "$ds is not mounted"; }
    }
    foreach ($disks as $d) {
        if (there("/mnt/$d/" . PARK_DIR)) { $no[] = "a park is left over: /mnt/$d/" . PARK_DIR; }
        if (disk_free_space(p("/mnt/$d")) < 50 * 1024 ** 2) { $no[] = "/mnt/$d is full"; }
    }
    foreach (snap_mounts() as $m) { $no[] = "a snapshot is mounted: $m"; }
    foreach (mounts() as $m) {
        if (!preg_match('~^/mnt/(.+)$~', $m['at'], $x) || in_array($x[1], array_merge($disks, ['user', 'user0']), true)) { continue; }
        if ($m['type'] === 'zfs' && isset($all[$m['src']]) && "/mnt/$m[src]" === $m['at']) { continue; }
        if ($m['type'] === 'overlay' && preg_match('~/docker/overlay2/[^/]+/merged$~', $m['at'])) { continue; }               // Docker's own, gone when it is off
        $no[] = "an unexpected mount: $m[src] ($m[type]) at $m[at]";
    }
    $used = (int) (preg_match('/^(\d+)/', run(['du', '-skx', p('/tmp')], 120)[1], $m) ? $m[1] : 0) * 1024;
    $pool = keeper();
    if ($pool === '') { $no[] = 'no ZFS pool to keep things on'; }
    elseif (disk_free_space(p("/mnt/$pool")) < (root() !== '' ? 0 : SPACE_POOL + 2 * $used)) { $no[] = "too little space on $pool"; }
    if (disk_free_space(p('/boot/config')) < (root() !== '' ? 0 : SPACE_FLASH)) { $no[] = 'too little space on the flash'; }
    return $no;
}
/** The office's own jobs that cron starts soon (each minute, hour and the like are fine: those are only looks). @return list<string> */
function cron_soon(int $minutes): array
{
    $out = [];
    foreach (glob(p('/boot/config/plugins/' . PLUG) . '/*.cron') ?: [] as $f) {
        foreach (preg_split('/\r?\n/', (string) file_get_contents($f)) as $l) {
            if (!preg_match('/^(\d+) (\d+) (\S+ \S+ \S+) (.+)$/', $l, $m)) { continue; }
            $in = (($m[2] * 60 + $m[1]) - ((int) date('G') * 60 + (int) date('i')) + 1440) % 1440;
            if ($in <= $minutes) { $out[] = substr($l, 0, 100); }
        }
    }
    return $out;
}
/** The pool that keeps the saved RAM and the listings: the first one that is no array disk. */
function keeper(): string { foreach (disks() as $d) { if (!preg_match('/^disk\d+$/', $d) && array_key_exists($d, datasets())) { return $d; } } return ''; }
/** @return resource|null the lock every scenario run takes on the server */
function scenario_lock()
{
    $f = fopen(p('/tmp/uso-scenarios.lock'), 'ce')            /* e: never handed to a child that stays */;
    if (!$f) { return null; }
    if (!flock($f, LOCK_EX | LOCK_NB)) { fclose($f); return null; }
    return $f;
}

// -------------------------------------------------------------------------------------------------------------- enter

/** A rename in a file system that can do it. $class: disk, flash or ram (how leave knows the thing again). */
function move(string $class, string $from, string $to): void
{
    $s = lstat(p($from));
    if ($s === false) { throw new Stop("$from is gone"); }
    if (there($to)) { throw new Stop("$to is in the way"); }
    step('mv', ['class' => $class, 'from' => $from, 'to' => $to, 'id' => ident($class, $from)]);
    if ($class === 'ram') { ramMove($from, $to); }
    else {
        if ($s['dev'] !== lstat(p(dirname($to)))['dev']) { throw new Stop("$from and $to are not on the same file system"); }
        if (!rename(p($from), p($to))) { throw new Stop("could not move $from: " . ($GLOBALS['lastWarning'] ?? '')); }
        if ($class === 'flash') { flush_to_disk(dirname($to)); flush_to_disk(dirname($from)); }
    }
    point('mv:moved');
}
function ident(string $class, string $path): string
{
    if ($class === 'disk') { return 'ino ' . lstat(p($path))['ino']; }
    if (is_link(p($path))) { return 'link ' . readlink(p($path)); }
    if (is_file(p($path))) { return 'file ' . md5_file(p($path)); }
    return 'tree ' . tree($path, null, false, true)['sum'];
}
/** /usr is an overlay: a folder that came from the lower layer can't be renamed there, only copied. The copy gets its name when it is complete; only then what is left at home goes. */
function ramMove(string $from, string $to): void
{
    if (rename(p($from), p($to))) { return; }
    if (there($to)) { throw new Stop("$to is in the way"); }
    if (there("$to.part")) { rmtree("$to.part"); }
    must(['cp', '-a', p($from), p("$to.part")], 300);
    if (ident('ram', "$to.part") !== ident('ram', $from)) { throw new Stop("the copy of $from is not the same"); }
    if (!rename(p("$to.part"), p($to))) { throw new Stop("could not move $from"); }
    point('mv:copied');
    rmtree($from);
}
function make_dir(string $path, int $mode = 0700): void
{
    if (there($path)) { throw new Stop("$path is in the way"); }
    step('mkdir', ['path' => $path]);
    if (!mkdir(p($path)) || !chmod(p($path), $mode)) { throw new Stop("could not make $path"); }
    if (str_starts_with($path, '/boot/')) { flush_to_disk(dirname($path)); }
    point('mkdir:made');
}

function cmd_enter(string $ip, string $wall, int $port, string $until = ''): int
{
    $ends = 0;
    if ($until !== '') {
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $until)) { throw new Refuse('--until wants HH:MM'); }
        $ends = (int) strtotime("today $until"); if ($ends <= time()) { $ends = (int) strtotime("tomorrow $until"); }
        if ($ends - time() < 900 || $ends - time() > 5 * 3600) { throw new Refuse("until $until is " . intdiv($ends - time(), 60) . ' minutes: a held room wants 15 minutes to 5 hours'); }
    }
    $lock = scenario_lock();
    if (!$lock) { throw new Refuse('a scenario run holds /tmp/uso-scenarios.lock'); }
    $no = guards($ip);
    if ($no) { throw new Refuse("not entered:\n  " . implode("\n  ", $no)); }

    say('the inventory before (everything runs)');
    $live = inventory_live();
    $all = datasets(); $disks = disks(); $pool = keeper();
    mkdir(p(J), 0700);
    point('journal:made');
    put(J . '/dead-room.php', (string) file_get_contents(__FILE__));
    put(J . '/before-live.json', json_encode($live, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    put(J . '/docker.cfg', (string) file_get_contents(p('/boot/config/docker.cfg')));
    put(J . '/HOW-TO-PUT-BACK.txt', "The release test «server dead» parked everything on this server by renaming it.\nOne command puts all of it back, at any time, also after a reboot (the array must be started):\n\n    php " . J . "/dead-room.php leave\n\nIt can be called again and again. Do not delete this folder: it is the list of what lies where.\n");
    // the head last: without it nothing has happened, and leave just takes the folder away
    put(J . '/head.json', json_encode(['ip' => $ip, 'guid' => var_ini('flashGUID'), 'name' => var_ini('NAME'), 'boot' => boot_id(), 'at' => time(), 'until' => $ends, 'pool' => $pool, 'disks' => $disks,
        'agent' => $live['service']['agent'], 'running' => array_values(array_map(static fn(array $c): array => ['id' => $c['id'], 'name' => $c['name']], array_filter(containers(), static fn(array $c): bool => $c['running']))),
        'top' => top_level($disks, $all), 'roots' => roots($disks)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    point('head:written');
    if ($ends) { start_watch(); }
    try {
        park($pool, $disks, $all, $wall, $port, $lock);
    } catch (Throwable $e) {
        say('RED while parking: ' . $e->getMessage());
        say('everything is put back now');
        flock($lock, LOCK_UN); fclose($lock);
        $c = cmd_leave();
        return $c === 0 ? 1 : 3;
    }
    if ($ends) { say('held until ' . date('H:i', $ends) . ': then this server puts itself back, whoever is in the room'); }
    say('the room is ready: no share, no app, no office on this server; back with: php ' . J . '/dead-room.php leave');
    return 0;
}
/** @return array<string,array{0:int,1:int,2:int}> mode and owner of the disks' top folders @param list<string> $disks */
function roots(array $disks): array
{
    $out = [];
    foreach ($disks as $d) {
        foreach (array_merge([''], scandir(p("/mnt/$d")) ?: []) as $e) {
            if (in_array($e, ['.', '..'], true)) { continue; }
            $path = rtrim("/mnt/$d/$e", '/'); $s = lstat(p($path));
            if (($s['mode'] & 0170000) === 0040000) { $out[$path] = [$s['mode'] & 07777, $s['uid'], $s['gid']]; }
        }
    }
    return $out;
}
/** What lies at the top of each disk, by name. @return array<string,list<string>> @param list<string> $disks @param array<string,array<string,string>> $all */
function top_level(array $disks, array $all): array
{
    $out = ['ds' => array_values(array_filter(array_keys($all), static fn(string $d): bool => substr_count($d, '/') === 1)), 'dir' => []];
    foreach ($disks as $d) {
        foreach (scandir(p("/mnt/$d")) ?: [] as $e) {
            if ($e !== '.' && $e !== '..' && $e !== PARK_DIR && is_dir(p("/mnt/$d/$e")) && !is_link(p("/mnt/$d/$e")) && !mounted("/mnt/$d/$e")) { $out['dir'][] = "$d/$e"; }
        }
    }
    return $out;
}
/** @param list<string> $disks @param array<string,array<string,string>> $all @param resource $lock */
function park(string $pool, array $disks, array $all, string $wall, int $port, $lock): void
{
    $keep = "/mnt/$pool/" . PARK_DIR;
    put_note();
    foreach ($disks as $d) { make_dir("/mnt/$d/" . PARK_DIR); make_dir("/mnt/$d/" . PARK_DIR . '/park'); make_dir("/mnt/$d/" . PARK_DIR . '/room'); }
    make_dir("$keep/ram"); make_dir("$keep/inventory");
    make_dir(J . '/park'); make_dir(J . '/room');

    say("the office's agent off");
    agent_off(); point('agent:off');
    say('what is only in RAM is saved, for the case of a reboot');
    save_ram($keep);
    say('Docker off');
    docker_off();
    say('the inventory before (all quiet)');
    roots_back(head());
    $quiet = inventory_quiet("$keep/inventory");
    $text = json_encode($quiet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    put(J . '/before-quiet.json', $text);
    step('quiet', ['sum' => hash('sha256', $text)]);
    if (head()['until']) {
        say('a copy of the flash, for what a person will change there');
        must(['tar', '-cpf', p("$keep/ram/flash.tar.part"), '-C', root() === '' ? '/' : root(), '--exclude=boot/config/plugins/uso-dead', 'boot/config'], 600);
        if (!rename(p("$keep/ram/flash.tar.part"), p("$keep/ram/flash.tar"))) { throw new Stop('could not save the flash'); }
        flush_to_disk("$keep/ram");
        $st = [];
        foreach (array_keys($quiet['flash']) as $rel) { $s = lstat(p("/boot/config/$rel")); $st[$rel] = [$s['mode'] & 07777, $s['mtime']]; }
        step('held', ['sum' => hash_file('sha256', p("$keep/ram/flash.tar")), 'stat' => $st]);
    }

    say('parked: the plugin');
    $f = '/boot/config/plugins/';
    move('flash', $f . PLUG . '.plg', J . '/park/' . PLUG . '.plg');                 // first: without it a boot installs nothing
    move('flash', $f . PLUG, J . '/park/' . PLUG);
    foreach (RAM_HOMES as $home => $park) { if (there($home)) { move('ram', $home, $park); } }
    update_cron(); point('cron:updated');

    say('parked: the settings of the shares and the app templates');
    foreach (['/boot/config/plugins/dockerMan/templates-user' => 'templates-user', '/boot/config/shares' => 'shares'] as $dir => $n) {
        if (!there($dir)) { continue; }
        move('flash', $dir, J . "/park/$n");
        make_dir($dir);
    }

    say('parked: the data');
    foreach (array_unique(array_map(static fn(string $d): string => explode('/', $d)[0], array_keys($all))) as $z) {
        step('zmk', ['ds' => "$z/" . PARK_DS]);
        must(['zfs', 'create', '-o', 'mountpoint=none', '-o', 'canmount=off', "$z/" . PARK_DS]); point('zmk:made');
    }
    foreach (top_level($disks, $all)['ds'] as $ds) {
        [$z, $n] = explode('/', $ds, 2);
        if (ds_guid($ds) !== $all[$ds]['guid']) { throw new Stop("$ds is another dataset than a moment ago"); }
        $to = "$z/" . PARK_DS . "/$n";
        step('zren', ['from' => $ds, 'to' => $to, 'guid' => $all[$ds]['guid']]);
        ds_rename($ds, $to); point('zren:renamed');
        $at = "/mnt/$ds";
        if (there($at) && !mounted($at) && is_dir(p($at)) && count(scandir(p($at))) === 2) { rmdir(p($at)); }           // the empty mount point ZFS may leave
    }
    foreach (top_level($disks, datasets())['dir'] as $d) { [$disk, $n] = explode('/', $d, 2); move('disk', "/mnt/$disk/$n", "/mnt/$disk/" . PARK_DIR . "/park/$n"); }
    emcmd('cmdStatus=Apply');
    if (!until(60, static fn(): bool => inventory_shares() === [])) { throw new Stop('Unraid still lists shares: ' . implode(', ', array_keys(inventory_shares()))); }

    if ($wall !== '') {
        say("the old server $wall is gone for this one, but for port $port");
        step('wall', ['ip' => $wall, 'port' => $port]);
        wall_up($wall, $port);
    }
    hold_lock($lock);
    set_mark('entered');
}
function put_note(): void { @file_put_contents(p(NOTE), "The release test «server dead» uses this whole server since " . date('Y-m-d H:i') . ".\nEverything on it is parked, nothing is lost. Back with: php " . J . "/dead-room.php leave\n" . (($u = head()['until'] ?? 0) ? 'At ' . date('H:i', $u) . " it puts itself back.\n" : '')); }
/** A process of its own that outlives this call and the connection. */
function start_watch(): void
{
    if (root() !== '') { return; }
    proc_close(proc_open(['setsid', '-f', 'php', J . '/dead-room.php', 'watch'], [['file', '/dev/null', 'r'], ['file', '/var/log/uso-dead-watch.log', 'a'], ['redirect', 1]], $x, '/'));
}
function cmd_watch(): int
{
    $h = head();
    $end = hrtime(true) + max(0, $h['until'] - time()) * 1e9;                        // the clock on the wall may be set meanwhile
    while (there(J) && hrtime(true) < $end) { usleep(root() !== '' ? 20000 : 5000000); }
    $script = getenv('USO_DEAD_ROOT') ? __FILE__ : J . '/dead-room.php';
    for ($i = 0, $red = 0; there(J) && $i < 90 && $red < 6; $i++) {                   // 2: enter or another leave is at work
        say('the time is over: leave');
        $p = proc_open([PHP_BINARY, $script, 'leave'], [['file', '/dev/null', 'r'], STDOUT, STDOUT], $x, '/');
        $c = proc_close($p);
        say("leave ended with $c");
        if ($c === 0) { return 0; }
        if ($c !== 2) { $red++; }
        if (there(J)) { root() !== '' ? usleep(50000) : sleep(20); }
    }
    return there(J) ? 3 : 0;
}
/** Saved before anything is parked; used by leave only after a restart. Until this is done a restart costs what any restart costs. */
function save_ram(string $keep): void
{
    $save = static function (string $name, string $path, array $but = []) use ($keep): void {
        $file = "$keep/ram/$name.tar";
        // 1 = a file changed while it was read: in /tmp that is normal, and the listing decides what must be back
        [$c, $o] = run(['tar', '--sparse', '-cpf', p("$file.part"), '-C', root() === '' ? '/' : root(), ...$but, substr($path, 1)], 1200);
        if ($c !== 0 && !($c === 1 && $name === 'tmp')) { throw new Stop("could not save $name: " . trim(substr($o, -300))); }
        if (!rename(p("$file.part"), p($file))) { throw new Stop("could not save $name"); }
        point('ram:saved');
    };
    $homes = [];
    foreach (array_keys(RAM_HOMES) as $path) {
        if (!there($path) || $path === '/var/run/' . PLUG) { continue; }
        $name = 'home' . count($homes);
        if (!is_link(p($path))) { $save($name, $path); }
        $homes[$path] = [$name, ident('ram', $path)];
    }
    flush_to_disk("$keep/ram");
    step('ram', ['homes' => $homes]);
    $n = list_tmp("$keep/inventory/tmp.gz"); point('ram:listed');
    $save('tmp', '/tmp', ['--exclude=tmp/usod*', '--exclude=tmp/emhttp']);
    flush_to_disk("$keep/ram");
    say("  saved ($n entries in /tmp)");
}
/** No new connection to the old server but to the backup target's port - for this server and its containers. In the table
 *  «mangle»: it comes before «filter», where Docker puts its own rules first at every start. */
function wall_up(string $ip, int $port): void
{
    $t = ['iptables', '-w', '10', '-t', 'mangle'];
    must([...$t, '-N', CHAIN]); point('wall:chain');
    must([...$t, '-A', CHAIN, '-d', $ip, '-p', 'tcp', '--dport', (string) $port, '-j', 'RETURN']);
    must([...$t, '-A', CHAIN, '-d', $ip, '-m', 'conntrack', '--ctstate', 'NEW', '-j', 'DROP']);
    foreach (['OUTPUT', 'FORWARD'] as $c) { must([...$t, '-I', $c, '1', '-j', CHAIN]); point('wall:in'); }
}
function wall_down(): void
{
    $t = ['iptables', '-w', '10', '-t', 'mangle'];
    foreach (['OUTPUT', 'FORWARD'] as $c) { for ($i = 0; $i < 5 && run([...$t, '-D', $c, '-j', CHAIN])[0] === 0; $i++) { point('wall:out'); } }
    run([...$t, '-F', CHAIN]);
    run([...$t, '-X', CHAIN]);
    if (str_contains(run([...$t, '-S'])[1], CHAIN)) { throw new Stop('the firewall rule of the test does not go away'); }
}
/** Nobody's scenario starts here while the room is open: a process that only holds the lock, and is ended by leave. @param resource $lock */
function hold_lock($lock): void
{
    flock($lock, LOCK_UN); fclose($lock);
    if (root() !== '') { return; }
    proc_close(proc_open(['setsid', '-f', 'flock', '-n', '/tmp/uso-scenarios.lock', 'sleep', '864001'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $x, '/'));
}
function let_lock_go(): void
{
    foreach (processes() as $pid => $c) { if (str_ends_with($c, 'sleep 864001')) { posix_kill($pid, SIGTERM); } }
}

// -------------------------------------------------------------------------------------------------------------- leave

function cmd_leave(): int
{
    if (!there(J)) { say('no journal: nothing is parked here'); return 0; }
    if (!there(J . '/head.json') || !is_array(json_decode((string) file_get_contents(p(J . '/head.json')), true))) {
        // enter died before its first step: the folder holds only its own few files
        if (steps() !== []) { throw new Stop('the journal has steps but no head - look by hand, nothing was changed'); }
        foreach (['dead-room.php', 'before-live.json', 'docker.cfg', 'HOW-TO-PUT-BACK.txt', 'head.json', 'closing.mark'] as $f) { @unlink(p(J . "/$f")); }
        if (!rmdir(p(J))) { throw new Stop('something unknown lies in ' . J); }
        say('nothing had been done yet');
        return 0;
    }
    $h = head();
    if ($h['guid'] !== var_ini('flashGUID')) { throw new Stop('this journal belongs to another server'); }
    if (var_ini('fsState') !== 'Started') { throw new Stop('the array is not started: start it, then call leave again'); }
    foreach ($h['disks'] as $d) { if (!mounted("/mnt/$d")) { throw new Stop("/mnt/$d is not mounted: put that right, then call leave again"); } }
    $steps = steps();
    $rebooted = $h['boot'] !== boot_id();
    if (mark('closing')) { return close_journal($h, $steps, []); }
    let_lock_go();
    $own = null;
    if (!until(10, static function () use (&$own): bool { $own = scenario_lock(); return $own !== null; })) { throw new Stop('somebody holds /tmp/uso-scenarios.lock'); }
    put_note();
    say('leave: ' . count($steps) . ' steps in the journal' . ($rebooted ? ', the server was restarted since' : ''));

    if (!mark('home')) {
        say("the room's office and Docker off");
        $held = of($steps, 'held') !== [];
        if ($held) { web_out(); }
        agent_off();
        if ($held || isset(array_column(of($steps, 'made'), null, 'name')['service vms'])) { vms_off(); }
        if ($held) {
            if (!str_contains((string) @file_get_contents(p('/boot/config/docker.cfg')), 'DOCKER_ENABLED="')) { replace('/boot/config/docker.cfg', (string) file_get_contents(p(J . '/docker.cfg'))); }
        }
        docker_off();
        if ($held) { people_out($h); mounts_out($h); }
        // the plugin's entry in the crontab goes with its folder; nothing of it may start while the data moves
        if (of($steps, 'wall')) { wall_down(); }
        say('everything back to its place');
        $left = put_back($steps, $h, $rebooted);
        if ($rebooted) { ram_homes_back($steps, $h); }
        if ($held) { flash_back($steps, $h); }
        emcmd('cmdStatus=Apply');
        update_cron();
        roots_back($h);
        if (of($steps, 'quiet')) {
            $before = before_quiet($steps);
            say('the inventory after (all quiet)');
            until(60, static fn(): bool => inventory_shares() === ($before['share'] ?? []));
            roots_back($h);                              // once more: Apply can still be at work when emcmd is back
            $after = json_decode((string) json_encode(inventory_quiet(), JSON_INVALID_UTF8_SUBSTITUTE), true);
            if ($rebooted) {                             // the counters of writes start anew with each boot; the rest of the line still counts
                foreach (array_keys($before['usb'] ?? []) as $k) { if (str_ends_with($k, ' written')) { unset($before['usb'][$k], $after['usb'][$k]); } }
            }
            $d = diff($before, $after);
            $d = array_merge($d, $left);
            put(J . '/diff-quiet.json', json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            foreach ($d as $l) { say("  DIFFERENT $l"); }
            $bad = array_filter($d, static fn(string $l): bool => (bool) preg_match('/^(dataset|snapshot|root) /', $l) && !preg_match('/: NEW /', $l));
            if ($bad) { throw new Stop('the data is not as it was: Docker and the office stay off, the journal stays open'); }
        }
        set_mark('home');
    }

    say('Docker and the office on again');
    $cfg = (string) file_get_contents(p(J . '/docker.cfg'));
    if ($rebooted && !mark('ram-back')) { ram_back($h); set_mark('ram-back'); }
    docker_on($cfg);
    containers_back($h['running']);
    $now = [];
    foreach (containers() as $c) { $now[$c['id']] = $c; }
    foreach ($now as $id => $c) { if ($c['running'] && !in_array($id, array_column($h['running'], 'id'), true)) { run(['docker', 'stop', $id], 120); say("  $c[name] was not running before: stopped"); } }
    $before = json_decode((string) file_get_contents(p(J . '/before-live.json')), true);
    roots_back($h);
    if ($h['agent'] === 'on' && !agent_runs()) { agent('start'); until(60, 'agent_runs'); point('agent:on'); }
    say('the inventory after (everything runs)');
    $live = [];
    until(90, static function () use (&$live, $before): bool { $live = inventory_live(); return diff(['c' => $before['container'], 's' => $before['service']], ['c' => $live['container'], 's' => $live['service']]) === []; });
    $d = diff($before, json_decode((string) json_encode($live, JSON_INVALID_UTF8_SUBSTITUTE), true));
    // Unraid throws the index of its own page search away when a plugin is installed, as in the room: the saved one back
    $saved = "/mnt/$h[pool]/" . PARK_DIR . '/ram/tmp.tar';
    if (there($saved) && !there('/tmp/gui.search/searchResults.json')) { run(['tar', '-xpf', p($saved), '-C', root() === '' ? '/' : root(), 'tmp/gui.search/searchResults.json'], 120); }
    $tmp = "/mnt/$h[pool]/" . PARK_DIR . '/inventory/tmp.gz';
    if (there($tmp) && there("/mnt/$h[pool]/" . PARK_DIR . '/ram/tmp.tar')) { foreach (tmp_missing($tmp) as $l) { $d[] = "tmp $l"; } }
    foreach (json_decode((string) @file_get_contents(p(J . '/diff-quiet.json')), true) ?: [] as $l) { $d[] = "$l (seen while all was quiet)"; }
    set_mark('looked');
    $d = array_values(array_unique($d));
    foreach ($d as $l) { say("  DIFFERENT $l"); }
    if ($d) { throw new Stop(count($d) . ' things are not as before. Everything is back at its place and runs; the journal stays open until this is settled (leave --accept closes it)'); }
    flock($own, LOCK_UN); fclose($own);
    return close_journal($h, $steps, $d);
}

/** Unraid's «Apply» can give the top folders of shares another mode or owner: each gets back exactly what it had. @param array<string,mixed> $h */
function roots_back(array $h): void
{
    clearstatcache();
    foreach ($h['roots'] as $path => [$mode, $uid, $gid]) {
        $s = @lstat(p($path));
        if ($s === false || ($s['mode'] & 0170000) !== 0040000) { continue; }
        if ($s['uid'] !== $uid || $s['gid'] !== $gid) { say("  $path: owner back to $uid:$gid"); chown(p($path), $uid); chgrp(p($path), $gid); }
        if (($s['mode'] & 07777) !== $mode) { say(sprintf('  %s: mode back to %04o', $path, $mode)); chmod(p($path), $mode); }
    }
    point('roots:back');
}

/** Every step backwards, by what is really there. @param list<array<string,mixed>> $steps @param array<string,mixed> $h @return list<string> what was found and isn't ours */
function put_back(array $steps, array $h, bool $rebooted): array
{
    $made = array_column(of($steps, 'made'), null, 'name');
    $held = of($steps, 'held') !== [];
    foreach (array_reverse($steps) as $s) {
        if ($s['kind'] === 'mv') { mv_back($s, $h, $rebooted); }
        elseif ($s['kind'] === 'zren') { zren_back($s); }
    }
    // what the room made under a name that had nothing to park
    $left = [];
    $all = datasets();
    foreach ($all as $ds => $d) {
        if (substr_count($ds, '/') !== 1 || str_ends_with($ds, '/' . PARK_DS) || in_array($ds, $h['top']['ds'], true)) { continue; }
        if (isset($made["ds $ds"]) || ($held && (int) $d['creation'] >= $h['at'] - 5)) { [$z, $n] = explode('/', $ds, 2); ds_aside($ds, $z, $n); } else { $left[] = "dataset $ds: NEW and not made by this test - it stays"; }
    }
    foreach (top_level($h['disks'], $all)['dir'] as $d) {
        if (in_array($d, $h['top']['dir'], true)) { continue; }
        [$disk, $n] = explode('/', $d, 2);
        if (isset($made["dir $d"])) { aside('disk', "/mnt/$disk/$n"); }
    }
    if ($held) {                                         // a person's folders, files and links at the top of a disk
        $was = before_quiet($steps)['root'];
        foreach ($h['disks'] as $disk) {
            foreach (scandir(p("/mnt/$disk")) ?: [] as $e) {
                if ($e === '.' || $e === '..' || $e === PARK_DIR || isset($was["$disk/$e"]) || mounted("/mnt/$disk/$e")) { continue; }
                say("  made in the room: $disk/$e"); aside('disk', "/mnt/$disk/$e");
            }
        }
    }
    return $left;
}
/** @param list<array<string,mixed>> $steps @return array<string,mixed> */
function before_quiet(array $steps): array
{
    $text = (string) file_get_contents(p(J . '/before-quiet.json'));
    if (hash('sha256', $text) !== (of($steps, 'quiet')[0]['sum'] ?? '')) { throw new Stop('the inventory before is damaged'); }
    return json_decode($text, true);
}
/** Each file of the flash as the copy has it: new ones aside, changed and missing ones out of the copy. Looks again at every
 *  call, so it may be cut off anywhere. @param list<array<string,mixed>> $steps @param array<string,mixed> $h */
function flash_back(array $steps, array $h): void
{
    $was = before_quiet($steps)['flash'];
    $tar = "/mnt/$h[pool]/" . PARK_DIR . '/ram/flash.tar';
    $now = inventory_flash(); $get = []; $gone = [];
    foreach ($now as $rel => $x) {                       // sorted: a folder comes before what is in it
        if (isset($was[$rel]) && ($was[$rel] === 'dir') === ($x === 'dir')) { continue; }
        foreach ($gone as $g) { if (str_starts_with($rel, "$g/")) { continue 2; } }
        $gone[] = $rel;
        say("  made in the room: /boot/config/$rel");
        aside('flash', "/boot/config/$rel");
    }
    foreach ($was as $rel => $x) {
        $same = ($now[$rel] ?? null) === $x;
        foreach ($gone as $g) { $same = $same && $rel !== $g && !str_starts_with($rel, "$g/"); }
        if ($same) { continue; }
        say("  put back: /boot/config/$rel");
        if ($x === 'dir') { if (!mkdir(p("/boot/config/$rel"), 0755, true) && !is_dir(p("/boot/config/$rel"))) { throw new Stop("could not make /boot/config/$rel"); } chmod(p("/boot/config/$rel"), of($steps, 'held')[0]['stat'][$rel][0]); } else { $get[] = "boot/config/$rel"; }
        point('flash:look');
    }
    if (!$get) { return; }
    if (!there($tar) || hash_file('sha256', p($tar)) !== of($steps, 'held')[0]['sum']) { throw new Stop("the copy of the flash is missing or damaged: $tar"); }
    foreach ($get as $f) {                               // one by one, through a file beside it: the old one or the new one, never half of it
        [$c, $o] = run(['tar', '-xOf', p($tar), $f], 120);
        if ($c !== 0) { throw new Stop("could not read $f from the copy of the flash"); }
        $rel = substr($f, strlen('boot/config/'));
        if (strlen($o) . ' ' . md5($o) !== $was[$rel]) { throw new Stop("$f in the copy is not what was there"); }
        replace("/$f", $o);
        [$mode, $time] = of($steps, 'held')[0]['stat'][$rel];
        chmod(p("/$f"), $mode); touch(p("/$f"), $time);
        point('flash:back');
    }
}
/** The pages shown to the person in the room (dead-owner.sh) end first. */
function web_out(): void { foreach (processes() as $pid => $c) { if (str_contains($c, '/uso-dead-new/web.php')) { run(['kill', (string) $pid], 10); } } }
/** A shell that stands in a share, a copy that still runs: what was started since enter and holds something on a disk ends,
 *  or no dataset can be moved. Docker, the VMs and the office are off by now. @param array<string,mixed> $h */
function people_out(array $h): void
{
    if ($h['boot'] !== boot_id()) { return; }
    $born = (int) (preg_match('/^btime (\d+)/m', (string) @file_get_contents(p('/proc/stat')), $m) ? $m[1] : 0);
    $in = '~^/mnt/(user0?|' . implode('|', array_map(static fn(string $d): string => preg_quote($d, '~'), $h['disks'])) . ')(/|$)~';
    $who = static function () use ($born, $in, $h): array {
        $out = [];
        foreach (processes() as $pid => $c) {
            $st = (string) @file_get_contents(p("/proc/$pid/stat"));
            $f = explode(' ', substr($st, (int) strrpos($st, ')') + 2));
            if ($st === '' || !$born || $born + (int) (($f[19] ?? 0) / 100) < $h['at'] - 1) { continue; }
            foreach (array_merge([p("/proc/$pid/cwd"), p("/proc/$pid/exe")], glob(p("/proc/$pid/fd") . '/*') ?: []) as $l) {
                if (preg_match($in, (string) @readlink($l))) { $out[$pid] = $c; break; }
            }
        }
        return $out;
    };
    foreach (['TERM', 'KILL'] as $sig) {
        foreach ($who() as $pid => $c) { say("  still at work in the room, ended: $pid " . substr($c, 0, 100)); run(['kill', "-$sig", (string) $pid], 10); }
        if (until(5, static fn(): bool => $who() === [])) { break; }
    }
    point('people:out');
}
/** Snapshots the room's office opened, images somebody mounted: at enter there was no mount below /mnt but the disks, the
 *  datasets and Docker's own (guards()), so every other one is the room's. @param array<string,mixed> $h */
function mounts_out(array $h): void
{
    $extra = static function () use ($h): array {
        $all = datasets(); $out = [];
        foreach (mounts() as $m) {
            if (!preg_match('~^/mnt/(.+)$~', $m['at'], $x) || in_array($x[1], array_merge($h['disks'], ['user', 'user0']), true)) { continue; }
            if ($m['type'] === 'zfs' && isset($all[$m['src']])) { continue; }
            $out[] = $m['at'];
        }
        return array_reverse($out);                      // the last one made lies on top
    };
    for ($i = 0; $i < 5 && ($l = $extra()); $i++) {
        if ($i) { usleep(root() !== '' ? 1000 : 2000000); }
        foreach ($l as $at) { if (run(['umount', $at], 60)[0] === 0) { say("  unmounted: $at"); point('mounts:out'); } }
    }
    if ($l = $extra()) { throw new Stop('still mounted in the room: ' . implode(', ', array_slice($l, 0, 4))); }
    foreach (rows(run(['losetup', '-ln', '-O', 'NAME,BACK-FILE'], 30)[1]) as $r) {
        if (preg_match('~^(/dev/loop\d+)\s+/mnt/~', $r[0], $m)) { run(['losetup', '-d', $m[1]], 30); say("  let go: $m[1]"); }
    }
}
/** @param array<string,mixed> $s @param array<string,mixed> $h */
function mv_back(array $s, array $h, bool $rebooted): void
{
    [$class, $from, $to] = [$s['class'], $s['from'], $s['to']];
    $home = there($from); $parked = there($to);
    point('back:look');
    if ($parked) {
        if ($class === 'disk' && ident('disk', $to) !== $s['id']) { throw new Stop("$to is not the folder that was parked"); }
        if ($class === 'ram' && $from !== '/var/run/' . PLUG && ident('ram', $to) !== $s['id']) {
            // a copy back was cut off while the parked one was being removed: the one at home is the whole one
            if (!$home || ident('ram', $from) !== $s['id']) { throw new Stop("$to is not what was parked"); }
            rmtree($to);
            return;
        }
        if ($home) { aside($class, $from); }
        if (!is_dir(p(dirname($from)))) { throw new Stop(dirname($from) . ' is missing'); }
        if ($class === 'ram') { ramMove($to, $from); }
        elseif (!rename(p($to), p($from))) { throw new Stop("could not move $to back: " . ($GLOBALS['lastWarning'] ?? '')); }
        if ($class === 'flash') { flush_to_disk(dirname($from)); flush_to_disk(dirname($to)); }
        point('back:moved');
        return;
    }
    if ($class !== 'ram') {
        if (!$home) { throw new Stop("$from is neither at home nor in the park"); }
        if (ident($class, $from) !== $s['id'] && $class === 'disk') { throw new Stop("$from is not the folder that was there before, and the park is empty"); }
        return;                                          // it never left, or it is back already
    }
    // RAM: at home already, or gone with a restart (ram_homes_back() has the saved copy)
    if ($from === '/var/run/' . PLUG) { if ($home && !agent_runs() && ident('ram', $from) !== $s['id']) { rmtree($from); } return; }     // the agent's own state, made anew at its start
    if (!$rebooted && !$home) { throw new Stop("$from is neither at home nor in the park"); }
}
/** After a restart: the plugin's folders in RAM as they were, from the copies saved before anything was parked - also when
 *  enter was cut off before it parked them. A restart alone would bring the release from the flash, not this build.
 *  @param list<array<string,mixed>> $steps @param array<string,mixed> $h */
function ram_homes_back(array $steps, array $h): void
{
    foreach (of($steps, 'ram')[0]['homes'] ?? [] as $path => [$tar, $id]) {
        if (there($path) && ident('ram', $path) === $id) { continue; }
        if (there($path)) { rmtree($path); }                                        // the release from the flash, the room's plugin, or an unpacking that was cut off
        if (str_starts_with($id, 'link ')) {
            if (!is_dir(p(dirname($path)))) { mkdir(p(dirname($path)), 0755, true); }
            symlink(substr($id, 5), p($path));
        } else { must(['tar', '-xpf', p("/mnt/$h[pool]/" . PARK_DIR . "/ram/$tar.tar"), '-C', root() === '' ? '/' : root()], 600); }
        point('back:unpacked');
        if (ident('ram', $path) !== $id) { throw new Stop("$path from the saved copy is not the same"); }
    }
}
/** @param array<string,mixed> $s */
function zren_back(array $s): void
{
    [$z, $n] = explode('/', $s['from'], 2);
    $atHome = ds_guid($s['from']); $inPark = ds_guid($s['to']);
    point('zback:look');
    if ($inPark === $s['guid']) {
        if ($atHome !== '') { ds_aside($s['from'], $z, $n); }
        elseif (there("/mnt/$s[from]")) {                // a plain folder under the dataset's name
            if (is_dir(p("/mnt/$s[from]")) && count(scandir(p("/mnt/$s[from]"))) === 2) { rmdir(p("/mnt/$s[from]")); } else { aside('disk', "/mnt/$s[from]"); }
        }
        ds_rename($s['to'], $s['from']); point('zback:renamed');
    } elseif ($atHome !== $s['guid']) {
        throw new Stop("the dataset $s[from] is neither at home nor in the park");
    }
    foreach (datasets() as $ds => $d) {                  // back and mounted, itself and what is below it
        if (($ds === $s['from'] || str_starts_with($ds, "$s[from]/")) && $d['mountpoint'] === "/mnt/$ds" && $d['canmount'] === 'on' && $d['mounted'] !== 'yes') { must(['zfs', 'mount', $ds]); point('zback:mounted'); }
    }
}
/** What the room left at a parked name makes way; whether it is deleted is decided at the very end. */
function aside(string $class, string $path): void
{
    $disk = explode('/', $path)[2] ?? '';
    $dir = $class === 'flash' ? J . '/room' : ($class === 'disk' ? "/mnt/$disk/" . PARK_DIR . '/room' : '');
    if ($class === 'ram') { rmtree($path); point('aside:ram'); return; }          // only a plugin installed in the room: the real one lies complete in the park
    if (!is_dir(p($dir))) { throw new Stop("$dir is missing"); }
    for ($i = 1; there("$dir/$i-" . basename($path)); $i++) { }
    if (!rename(p($path), p("$dir/$i-" . basename($path)))) { throw new Stop("could not move $path aside"); }
    point('aside:moved');
}
function ds_aside(string $ds, string $z, string $n): void
{
    for ($i = 1; ds_guid("$z/" . PARK_DS . "/room-$i-$n") !== ''; $i++) { }
    ds_rename($ds, "$z/" . PARK_DS . "/room-$i-$n"); point('aside:ds');
    if (head()['until'] ?? 0) { run(['zfs', 'inherit', '-r', 'mountpoint', "$z/" . PARK_DS . "/room-$i-$n"], 60); }        // one that was given a place of its own stays mounted there otherwise
}
/** After a reboot: what the other workers had in /tmp, only what isn't there. @param array<string,mixed> $h */
function ram_back(array $h): void
{
    $tar = "/mnt/$h[pool]/" . PARK_DIR . '/ram/tmp.tar';
    if (!there($tar)) { return; }
    say('/tmp as it was before the restart');
    [$c, $o] = run(['tar', '--skip-old-files', '-xpf', p($tar), '-C', root() === '' ? '/' : root()], 1200);
    if ($c !== 0) { say('  tar: ' . trim(substr($o, -300))); }
    point('ram:back');
}
/** Files of ours only: never through a link, never into another file system. */
function rmtree(string $path): void
{
    $s = lstat(p($path));
    if ($s === false) { return; }
    $ok = (bool) preg_match('~^(/mnt/[^/]+/' . preg_quote(PARK_DIR, '~') . '/(room/[^/]+|ram|inventory)|' . preg_quote(J, '~') . '/room/[^/]+)$~D', $path);
    foreach (RAM_HOMES as $home => $park) { $ok = $ok || in_array($path, [$home, $park, "$home.part", "$park.part"], true); }
    if (!$ok) { throw new Stop("refused to delete $path"); }
    $rm = static function (string $f, int $dev) use (&$rm): void {
        $s = lstat($f);
        if ($s === false) { return; }
        if (($s['mode'] & 0170000) !== 0040000) { unlink($f); return; }
        if ($s['dev'] !== $dev) { throw new Stop("$f is another file system: not deleted"); }
        foreach (scandir($f) ?: [] as $e) { if ($e !== '.' && $e !== '..') { $rm("$f/$e", $dev); } }
        point('rm:some');
        if (!rmdir($f)) { throw new Stop("could not delete $f"); }
    };
    $rm(p($path), $s['dev']);
}

/** A snapshot the room's office held for something can't be destroyed before it is let go. */
function holds_out(string $ds): void
{
    foreach (rows(run(['zfs', 'list', '-Hp', '-r', '-t', 'snapshot', '-o', 'name,userrefs', $ds], 120)[1]) as $r) {
        if ((int) ($r[1] ?? 0) < 1) { continue; }
        foreach (rows(run(['zfs', 'holds', '-H', $r[0]], 60)[1]) as $x) { run(['zfs', 'release', $x[1], $r[0]], 60); }
    }
}
/** All is proven: what the test made goes, the journal last. @param array<string,mixed> $h @param list<array<string,mixed>> $steps @param list<string> $d */
function close_journal(array $h, array $steps, array $d): int
{
    foreach ($steps as $s) {                             // never with something of the server's still in the park
        if ($s['kind'] === 'mv' && there($s['to'])) { throw new Stop("$s[to] is still parked"); }
        if ($s['kind'] === 'zren' && ds_guid($s['to']) !== '') { throw new Stop("$s[to] is still parked"); }
    }
    set_mark('closing');
    $held = of($steps, 'held') !== [];
    $made = array_column(of($steps, 'made'), null, 'name');
    $mkdirs = array_column(of($steps, 'mkdir'), 'path');
    $left = [];
    foreach (of($steps, 'zmk') as $s) {
        for ($pass = 0, $late = [true]; $late && $pass < 4; $pass++) {                // a copy of one can hang on another: again until none is left
            $late = [];
            foreach (datasets() as $ds => $x) {
                if (!str_starts_with($ds, "$s[ds]/room-") || substr_count($ds, '/') !== 2) { continue; }
                $name = (string) preg_replace('/^room-\d+-/', '', explode('/', $ds)[2]);
                $m = $made['ds ' . explode('/', $ds)[0] . "/$name"] ?? ($held ? ['at' => $h['at']] : null);
                if ($m === null || (int) $x['creation'] < (int) $m['at'] - 5) { $left[] = $ds; continue; }
                ds_free();
                if ($held) { holds_out($ds); }
                $o = ''; if (!until($held ? 10 : 30, static function () use ($ds, &$o): bool { [$c, $o] = run(['zfs', 'destroy', '-r', $ds], 300); return $c === 0 || ds_guid($ds) === ''; })) { $late[] = "zfs destroy $ds: " . trim(substr($o, 0, 300)); }
                point('close:ds');
            }
            if ($late && !$held) { break; }
        }
        if ($late) { throw new Stop($late[0]); }
        if (ds_guid($s['ds']) !== '' && run(['zfs', 'destroy', $s['ds']])[0] !== 0) { $left[] = $s['ds']; }
        point('close:park');
    }
    foreach ($h['disks'] as $disk) {
        $base = "/mnt/$disk/" . PARK_DIR;
        if (!in_array($base, $mkdirs, true) || !there($base)) { continue; }
        foreach (is_dir(p("$base/room")) ? scandir(p("$base/room")) : [] as $e) {
            if ($e === '.' || $e === '..') { continue; }
            $name = (string) preg_replace('/^\d+-/', '', $e);
            // a share of the room can be a folder where the old one was a dataset
            if ($held || isset($made["dir $disk/$name"]) || isset($made["ds $disk/$name"])) { rmtree("$base/room/$e"); point('close:dir'); } else { $left[] = "$base/room/$e"; }
        }
        foreach (['ram', 'inventory'] as $e) { if (in_array("$base/$e", $mkdirs, true) && there("$base/$e")) { rmtree("$base/$e"); point('close:keep'); } }
        foreach (["$base/room", "$base/park", $base] as $e) { if (there($e) && !rmdir(p($e))) { $left[] = $e; } }
        point('close:disk');
    }
    foreach (is_dir(p(J . '/room')) ? scandir(p(J . '/room')) : [] as $e) {
        if ($e === '.' || $e === '..') { continue; }
        $name = (string) preg_replace('/^\d+-/', '', $e);
        $ours = $held || isset($made["flash $name"]);
        foreach ($mkdirs as $m) { $ours = $ours || (basename($m) === $name && !str_contains($m, '/uso-dead')); }        // the empty folders enter put in place of the parked ones
        if ($ours) { rmtree(J . "/room/$e"); point('close:flash'); } else { $left[] = J . "/room/$e"; }
    }
    @unlink(p(NOTE));
    if ($left) { foreach (array_unique($left) as $l) { say("  NOT MINE, left where it is: $l"); } throw new Stop('something in the park was not made by this test: look at it, then call leave again'); }
    foreach (['park', 'room'] as $e) { if (there(J . "/$e") && !rmdir(p(J . "/$e"))) { throw new Stop(J . "/$e is not empty"); } }
    // the steps from the last to the first, the marks, the head, the script itself, the folder
    $files = array_reverse(glob(p(J) . '/s[0-9][0-9][0-9][0-9].json') ?: []);
    foreach (['before-live.json', 'before-quiet.json', 'diff-quiet.json', 'docker.cfg', 'HOW-TO-PUT-BACK.txt', 'home.mark', 'looked.mark', 'ram-back.mark', 'entered.mark'] as $f) { $files[] = p(J . "/$f"); }
    foreach ($files as $f) { if (is_file($f)) { unlink($f); point('close:journal'); } }
    @unlink(p(J . '/head.json')); point('close:head');
    @unlink(p(J . '/closing.mark'));
    @unlink(p(J . '/dead-room.php'));
    if (!rmdir(p(J))) { throw new Stop('something unknown lies in ' . J); }
    flush_to_disk('/boot/config/plugins');
    say('LEFT: everything is as before, the journal is closed');
    return 0;
}

// ----------------------------------------------------------------------------------------------------------- the rest

/** The room is about to make something at the top of a disk or on the flash. Refused when that name holds something already. */
function cmd_made(string $type, string $name): int
{
    if (!mark('entered')) { throw new Refuse('the room is not open'); }
    if (mark('home')) { throw new Refuse('the room is being left'); }
    if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9 ._-]*(/[A-Za-z0-9][A-Za-z0-9 ._-]*)?$~', $name)) { throw new Refuse("an unusual name: $name"); }
    if ($type === 'ds' || $type === 'dir') {
        if (substr_count($name, '/') !== 1) { throw new Refuse("$type wants <disk>/<name>"); }
        if (there("/mnt/$name") || ds_guid($name) !== '') { throw new Refuse("$name exists already"); }
    } elseif ($type === 'flash') {
        if (!in_array($name, [PLUG, PLUG . '.plg'], true)) { throw new Refuse("the room makes no $name on the flash"); }
        if (there("/boot/config/plugins/$name")) { throw new Refuse("$name exists already"); }
    } elseif ($type === 'service') {
        if ($name !== 'vms') { throw new Refuse("the room switches no $name on"); }                                  // enter only begins where it is off: leave switches it off again
    } else { throw new Refuse("made ds|dir|flash|service, not $type"); }
    step('made', ['name' => "$type $name"]);
    return 0;
}
function cmd_status(): int
{
    if (!there(J)) { say('no journal: nothing is parked here'); return 0; }
    $s = steps(); $h = there(J . '/head.json') ? head() : [];
    say('open since ' . date('Y-m-d H:i', (int) ($h['at'] ?? 0)) . (($h['until'] ?? 0) ? ', held until ' . date('H:i', $h['until']) : '') . ', ' . count($s) . ' steps, ' . (mark('closing') ? 'all back, cleaning up' : (mark('home') ? 'the data is back' : (mark('entered') ? 'the room is in use' : 'enter did not finish'))) . ($h && $h['boot'] !== boot_id() ? ', the server was restarted since' : ''));
    foreach ($s as $x) {
        if ($x['kind'] === 'mv') { echo '  ', there($x['to']) ? 'parked ' : 'at home ', $x['from'], "\n"; }
        if ($x['kind'] === 'zren') { echo '  ', ds_guid($x['to']) !== '' ? 'parked ' : 'at home ', 'dataset ', $x['from'], "\n"; }
        if ($x['kind'] === 'made') { echo '  made ', $x['name'], "\n"; }
    }
    return 0;
}

function main(array $argv): int
{
    own_time();
    $cmd = $argv[1] ?? '';
    $opt = ['ip' => '', 'wall' => '', 'port' => '9010', 'until' => ''];
    for ($i = 2; $i < count($argv) - 1; $i++) { if (preg_match('/^--(ip|wall|port|until)$/', $argv[$i], $m)) { $opt[$m[1]] = $argv[++$i]; } }
    $run = null;
    if (in_array($cmd, ['enter', 'leave', 'made'], true)) {                          // one of these at a time
        $run = fopen(p('/var/run/uso-dead.lock'), 'ce');
        if (!$run || !flock($run, LOCK_EX | LOCK_NB)) { fwrite(STDERR, "another call of this script is at work\n"); return 2; }
    }
    try {
        switch ($cmd) {
            case 'check':
                $no = guards($opt['ip']);
                foreach ($no as $l) { say("NO: $l"); }
                if (!$no) { say('free to enter'); }
                return $no ? 2 : 0;
            case 'enter':
                return cmd_enter($opt['ip'], $opt['wall'], (int) $opt['port'], $opt['until']);
            case 'watch':
                return cmd_watch();
            case 'made':
                return cmd_made($argv[2] ?? '', $argv[3] ?? '');
            case 'leave':
                if (($argv[2] ?? '') === '--accept') {                               // a person looked at the differences
                    if (!mark('looked') && !mark('closing')) { throw new Refuse('call leave first: nothing to accept yet'); }
                    return close_journal(head(), steps(), []);
                }
                return cmd_leave();
            case 'status':
                return cmd_status();
            case 'inventory':
                echo json_encode(($argv[2] ?? '') === 'quiet' ? inventory_quiet() : inventory_live(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
                return 0;
        }
        fwrite(STDERR, "dead-room.php check|enter --ip <address> [--wall <address> --port <n>] [--until <HH:MM>] | made <type> <name> | leave | status | inventory live|quiet\n");
        return 2;
    } catch (Refuse $e) {
        say('REFUSED: ' . $e->getMessage());
        return 2;
    } catch (Throwable $e) {
        say('RED: ' . $e->getMessage());
        return there(J) ? 3 : 1;
    }
}
exit(main($argv));
