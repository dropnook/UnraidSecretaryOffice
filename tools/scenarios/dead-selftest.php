<?php
// The self-test of the fresh room (dead-room.php), on any machine: php tools/scenarios/dead-selftest.php [part …]
// A small server is laid out below a temporary folder; zfs, docker, emcmd, iptables and the rest are played by
// sandbox_run() inside dead-room.php's own process, the files are real. dead-room.php is really killed (SIGKILL) at each
// point before and after everything it does - in enter and in leave - and «leave» must then bring back the old state.
// What «the old state» is, is decided here by a look of its own (world()), not by dead-room.php's inventory.
declare(strict_types=1);

// ------------------------------------------------------------------------------------------- the played server (both sides)

function sb(string $path = ''): string { return rtrim((string) getenv('USO_DEAD_ROOT'), '/') . $path; }
/** @return array<string,mixed> */
function sb_load(): array { return json_decode((string) file_get_contents(sb('/fake.json')), true); }
/** @param array<string,mixed> $s */
function sb_save(array $s): void
{
    file_put_contents(sb('/fake.json.new'), json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    rename(sb('/fake.json.new'), sb('/fake.json'));
    $esc = static fn(string $x): string => str_replace(' ', '\040', $x);
    $l = ''; $i = 20;
    $add = static function (string $at, string $type, string $src, string $root = '/') use (&$l, &$i, $esc): void { $l .= sprintf("%d 1 0:%d %s %s rw shared:1 - %s %s rw\n", $i, $i, $esc($root), $esc($at), $type, $esc($src)); $i++; };
    $add('/mnt/disk1', 'xfs', '/dev/md1p1');
    foreach ($s['ds'] as $n => $d) { if ($d['mounted']) { $add(sb_mountpoint($s, $n), 'zfs', $n); } }
    $add('/mnt/user', 'fuse.shfs', 'shfs');
    if ($s['docker']) { $add('/var/lib/docker', 'zfs', 'cache/system', '/docker'); }
    foreach ($s['extra_mounts'] ?? [] as $m) { $add($m[0], $m[1], $m[2]); }
    file_put_contents(sb('/proc/self/mountinfo'), $l);
}
/** @param array<string,mixed> $s */
function sb_mountpoint(array $s, string $ds): string
{
    if (isset($s['ds'][$ds]['mp'])) { return $s['ds'][$ds]['mp']; }
    if (!str_contains($ds, '/')) { return "/mnt/$ds"; }
    $up = sb_mountpoint($s, dirname($ds));
    return in_array($up, ['none', 'legacy'], true) ? $up : "$up/" . basename($ds);
}
/** A dataset's files lie in /store/<guid> while it is not mounted and are moved to the mount point when it is. @param array<string,mixed> $s */
function sb_mount(array &$s, string $ds): bool
{
    $at = sb_mountpoint($s, $ds);
    if ($s['ds'][$ds]['mounted'] || $at[0] !== '/' || ($s['ds'][$ds]['canmount'] ?? 'on') !== 'on') { return true; }
    if (is_dir(sb($at)) && count(scandir(sb($at))) > 2) { return false; }
    if (is_dir(sb($at))) { rmdir(sb($at)); }
    rename(sb('/store/' . $s['ds'][$ds]['guid']), sb($at));
    $s['ds'][$ds]['mounted'] = true;
    return true;
}
/** @param array<string,mixed> $s */
function sb_unmount(array &$s, string $ds): void
{
    if (!$s['ds'][$ds]['mounted']) { return; }
    rename(sb(sb_mountpoint($s, $ds)), sb('/store/' . $s['ds'][$ds]['guid']));
    $s['ds'][$ds]['mounted'] = false;
}
/** @param array<string,mixed> $s @return list<string> itself and what is below, the top first */
function sb_below(array $s, string $ds): array { $o = array_values(array_filter(array_keys($s['ds']), static fn(string $n): bool => $n === $ds || str_starts_with($n, "$ds/"))); sort($o, SORT_STRING); return $o; }
/** Unraid looks at the disks and lists what it finds: shares.ini and /mnt/user. */
function sb_rescan(): void
{
    umask(022);
    $seen = [];
    foreach (['cache', 'disk1', 'disk2'] as $d) { foreach (scandir(sb("/mnt/$d")) as $e) { if ($e[0] !== '.' && is_dir(sb("/mnt/$d/$e"))) { $seen[$e][] = $d; } } }
    ksort($seen, SORT_STRING);
    $ini = '';
    foreach (scandir(sb('/mnt/user')) as $e) { if ($e !== '.' && $e !== '..') { is_link(sb("/mnt/user/$e")) ? unlink(sb("/mnt/user/$e")) : rmdir(sb("/mnt/user/$e")); } }
    foreach ($seen as $n => $on) {
        $cfg = @file_get_contents(sb("/boot/config/shares/$n.cfg"));
        $use = $cfg !== false && preg_match('/shareUseCache="(\w+)"/', $cfg, $m) ? $m[1] : 'no';
        $ex = $on === ['cache'] && $use === 'only' ? 'yes' : 'no';
        $ini .= "[\"$n\"]\nname=\"$n\"\nuseCache=\"$use\"\nexclusive=\"$ex\"\nhasCfg=\"" . ($cfg !== false ? 'yes' : 'no') . "\"\nfree=\"" . random_int(1, 999999) . "\"\n";
        $ex === 'yes' ? symlink("../cache/$n", sb("/mnt/user/$n")) : mkdir(sb("/mnt/user/$n"));
    }
    file_put_contents(sb('/var/local/emhttp/shares.ini'), $ini);
}
/** @param array<string,mixed> $s */
function sb_apply(array &$s): void
{
    $on = str_contains((string) file_get_contents(sb('/boot/config/docker.cfg')), 'DOCKER_ENABLED="yes"');
    $f = sb('/mnt/cache/system/docker/containers.json');
    if (!$on && $s['docker']) {
        if (is_file($f)) { $c = json_decode((string) file_get_contents($f), true); foreach ($c as &$x) { $x['State']['Running'] = false; } unset($x); file_put_contents($f, json_encode($c)); }
        $s['docker'] = false;
    } elseif ($on && !$s['docker']) {
        if (!is_dir(dirname($f))) { mkdir(dirname($f), 0711, true); }                                 // as mount_image does: a share out of nothing
        if (!is_file($f)) { file_put_contents($f, '[]'); }
        $s['docker'] = true;
    }
    if (getenv('SB_RESET_MODE')) { foreach (['photos'] as $n) { if (is_dir(sb("/mnt/disk1/$n"))) { chmod(sb("/mnt/disk1/$n"), 0777); } } }
    sb_save($s);
    sb_rescan();
}

/** @param list<string> $cmd @return array{0:int,1:string}|null null: run it for real */
function sandbox_run(array $cmd): ?array
{
    $s = sb_load(); $c = $cmd[0]; $a = array_slice($cmd, 1);
    $cf = sb('/mnt/cache/system/docker/containers.json');
    switch ($c) {
        case 'sync': case 'atq': return [0, $c === 'atq' ? ($s['atq'] ?? '') : ''];
        case 'ip': return [0, "2: br0    inet 192.0.2.4/24 scope global br0\n"];
        case 'blkid': return [0, "c0ffee-usb\n"];
        case 'update_cron': return [127, 'could not start update_cron'];       // Unraid's own begins with «#/bin/bash»: only a shell starts it
        case 'bash':
            if (($a[0] ?? '') !== '/usr/local/sbin/update_cron') { return null; }
            $t = ''; foreach (glob(sb('/boot/config/plugins/*/*.cron')) as $f) { $t .= file_get_contents($f); }
            file_put_contents(sb('/etc/cron.d/root'), $t);
            return [0, ''];
        case 'pidof': return $a[0] === 'dockerd' && $s['docker'] ? [0, "777\n"] : [1, ''];
        case 'emcmd':
            if (str_contains($a[0], 'cmdStatus=Apply')) { sb_apply($s); return [0, '']; }
            return [1, 'unknown'];
        case 'umount': return [1, 'nothing to unmount'];
        case 'iptables':
            $a = array_slice($a, 4); $ch = &$s['fw'];
            if ($a[0] === '-S') { return [0, json_encode($ch)]; }
            if ($a[0] === '-N') { if (isset($ch[$a[1]])) { return [1, 'exists']; } $ch[$a[1]] = []; }
            elseif ($a[0] === '-A') { $ch[$a[1]][] = implode(' ', array_slice($a, 2)); }
            elseif ($a[0] === '-I') { array_unshift($ch[$a[1]], implode(' ', array_slice($a, 3))); }
            elseif ($a[0] === '-D') { $i = array_search(implode(' ', array_slice($a, 2)), $ch[$a[1]], true); if ($i === false) { return [1, 'no such rule']; } array_splice($ch[$a[1]], $i, 1); }
            elseif ($a[0] === '-F') { if (!isset($ch[$a[1]])) { return [1, '']; } $ch[$a[1]] = []; }
            elseif ($a[0] === '-X') { if (!isset($ch[$a[1]])) { return [1, '']; } unset($ch[$a[1]]); }
            sb_save($s);
            return [0, ''];
        case 'tar':                                      // the Mac's tar has other names for two things
            $x = array_values(array_filter($cmd, static fn(string $y): bool => $y !== '--sparse'));
            return run_real(array_map(static fn(string $y): string => $y === '--skip-old-files' ? '-k' : $y, $x));
        case 'env':
            $sh = $cmd[count($cmd) - 2]; $what = $cmd[count($cmd) - 1];
            $run = sb('/var/run/unraid-secretary-office');
            if ($what === 'start') { if (!is_dir($run)) { mkdir($run, 0755, true); } @mkdir(sb('/proc/4242')); file_put_contents(sb('/proc/4242/cmdline'), "bash\0$sh\0start\0"); file_put_contents("$run/supervisor.pid", '4242'); file_put_contents("$run/agent.json", (string) hrtime(true)); }
            else { @unlink("$run/supervisor.pid"); @unlink(sb('/proc/4242/cmdline')); @rmdir(sb('/proc/4242')); }
            return [0, ''];
        case 'docker':
            if (!$s['docker']) { return [1, 'Cannot connect to the Docker daemon']; }
            $cs = json_decode((string) file_get_contents($cf), true);
            if ($a[0] === 'info') { return [0, 'x']; }
            if ($a[0] === 'ps') { return [0, implode("\n", array_column($cs, 'Id')) . "\n"]; }
            if ($a[0] === 'inspect') {                   // SB_CRASH: this one falls over a little after its first start
                if (($s['crash'] ?? 0) > 0 && --$s['crash'] === 0) { foreach ($cs as &$x) { if ($x['Name'] === '/' . getenv('SB_CRASH')) { $x['State']['Running'] = false; } } unset($x); file_put_contents($cf, json_encode($cs)); }
                sb_save($s);
                return [0, json_encode($cs)];
            }
            if ($a[0] === 'image') { return [0, "sha256:aaa\tmariadb:11\n"]; }
            if ($a[0] === 'volume') { return [0, "vol1\n"]; }
            if ($a[0] === 'network') { return [0, "bridge\tbridge\t" . bin2hex(random_bytes(8)) . "\nown\tbridge\tfeed\n"]; }
            foreach ($cs as &$x) { if ($x['Id'] === $a[1]) { $x['State']['Running'] = $a[0] === 'start'; if ($a[0] === 'start' && $x['Name'] === '/' . getenv('SB_CRASH') && !isset($s['crash'])) { $s['crash'] = 3; sb_save($s); } } }
            unset($x); file_put_contents($cf, json_encode($cs));
            return [0, ''];
        case 'zfs':
            $o = '';
            if ($a[0] === 'list' && in_array('snapshot', $a, true)) { foreach ($s['ds'] as $n => $d) { foreach ($d['snaps'] ?? [] as $sn => $g) { $o .= "$n@$sn\t$g\t0\n"; } } return [0, $o]; }
            if ($a[0] === 'list') { foreach ($s['ds'] as $n => $d) { $o .= implode("\t", [$n, $d['guid'], $d['type'] ?? 'filesystem', $d['mounted'] ? 'yes' : 'no', $d['canmount'] ?? 'on', sb_mountpoint($s, $n), $d['enc'] ?? 'off', $d['at']]) . "\n"; } return [0, $o]; }
            if ($a[0] === 'get' && in_array('all', $a, true)) { foreach ($s['ds'] as $n => $d) { if (isset($d['mp'])) { $o .= "$n\tmountpoint\t$d[mp]\n"; } } return [0, $o]; }
            $n = $a[count($a) - 1];
            if ($a[0] === 'get') { return isset($s['ds'][$n]) ? [0, $s['ds'][$n]['guid'] . "\n"] : [1, 'dataset does not exist']; }
            if ($a[0] === 'create') {
                if (isset($s['ds'][$n])) { return [1, 'exists']; }
                $g = (string) random_int(10 ** 9, 10 ** 12);
                $s['ds'][$n] = ['guid' => $g, 'mounted' => false, 'at' => time()];
                if (in_array('mountpoint=none', $a, true)) { $s['ds'][$n] += ['mp' => 'none', 'canmount' => 'off']; }
                mkdir(sb("/store/$g"));
                sb_mount($s, $n); sb_save($s);
                return [0, ''];
            }
            if ($a[0] === 'mount') { $ok = sb_mount($s, $n); sb_save($s); return $ok ? [0, ''] : [1, 'directory is not empty']; }
            if ($a[0] === 'rename') {
                [$from, $to] = [$a[1], $a[2]];
                if (!isset($s['ds'][$from]) || isset($s['ds'][$to]) || !isset($s['ds'][dirname($to)])) { return [1, "cannot rename $from"]; }
                if ($s['docker'] && sb_mountpoint($s, $from) === '/mnt/cache/system') { return [1, 'dataset is busy']; }
                $all = sb_below($s, $from);
                foreach (array_reverse($all) as $x) { sb_unmount($s, $x); }
                foreach ($all as $x) { $s['ds'][$to . substr($x, strlen($from))] = $s['ds'][$x]; unset($s['ds'][$x]); }
                $ok = true;
                foreach ($all as $x) { $ok = sb_mount($s, $to . substr($x, strlen($from))) && $ok; }
                ksort($s['ds'], SORT_STRING); sb_save($s);
                return $ok ? [0, ''] : [1, 'cannot mount'];
            }
            if ($a[0] === 'destroy') {
                $all = sb_below($s, $n);
                if (!isset($s['ds'][$n]) || (count($all) > 1 && !in_array('-r', $a, true))) { return [1, 'has children']; }
                if (!str_contains($n, '/uso-dead-park')) { file_put_contents(sb('/ALARM'), "destroyed $n\n", FILE_APPEND); }
                foreach ($all as $x) { $s['destroyed'][] = $s['ds'][$x]['guid']; run_real(['rm', '-rf', sb('/store/' . $s['ds'][$x]['guid'])]); unset($s['ds'][$x]); }
                sb_save($s);
                return [0, ''];
            }
            return [1, 'zfs?'];
    }
    return null;
}
/** @param list<string> $cmd @return array{0:int,1:string} */
function run_real(array $cmd): array { $h = proc_open($cmd, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $p); $o = (string) stream_get_contents($p[1]); return [proc_close($h), $o]; }

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) { return; }

// --------------------------------------------------------------------------------------------------------- the test itself

const PL = 'unraid-secretary-office';
$fails = 0; $checks = 0;
function ok(bool $yes, string $what, string $more = ''): void { $GLOBALS['checks']++; if (!$yes) { $GLOBALS['fails']++; echo "FAIL $what\n", $more !== '' ? '     ' . str_replace("\n", "\n     ", trim($more)) . "\n" : ''; } }
function w(string $path, string $text, int $mode = 0644): void { if (!is_dir(dirname(sb($path)))) { mkdir(dirname(sb($path)), 0755, true); } file_put_contents(sb($path), $text); chmod(sb($path), $mode); touch(sb($path), 1700000000 + crc32($path) % 10000000); }

/** A small USOTest4: the same kinds of things, and a few nasty names. */
function build(string $root): void
{
    mkdir($root, 0755, true); putenv("USO_DEAD_ROOT=$root");
    touch("$root/.uso-dead-sandbox");
    foreach (['/proc/self', '/proc/sys/kernel/random', '/mnt/user', '/mnt/cache', '/mnt/disk1', '/mnt/disk2', '/store', '/tmp', '/dev', '/sys/block/sde', '/etc/cron.d', '/var/local/emhttp', '/var/run', '/var/log/plugins', '/boot/config/shares', '/root/.ssh'] as $d) { mkdir("$root$d", 0755, true); }
    w('/proc/sys/kernel/random/boot_id', "boot-1\n");
    w('/var/local/emhttp/var.ini', "NAME=\"USOTest4\"\nflashGUID=\"GUID-4\"\nmdState=\"STARTED\"\nfsState=\"Started\"\nmdResyncPos=\"0\"\nshareMoverActive=\"no\"\n");
    w('/var/local/emhttp/devs.ini', "[\"dev1\"]\nid=\"USB_1\"\ndevice=\"sde\"\nsectors=\"83886080\"\n");
    w('/sys/block/sde/stat', "1 2 3 4 5 6 700 8\n"); w('/dev/sde', str_repeat('U', 5000)); w('/dev/sde1', 'x');
    w('/root/.ssh/authorized_keys', "ssh-ed25519 AAAA mac\n");
    // the flash
    w('/boot/config/docker.cfg', "DOCKER_ENABLED=\"yes\"\r\nDOCKER_IMAGE_FILE=\"/mnt/user/system/docker/\"\r\n", 0600);
    w('/boot/config/domain.cfg', "SERVICE=\"disable\"\n"); w('/boot/config/super.dat', 'S'); w('/boot/config/Starter.key', 'key');
    w('/boot/config/plugins/' . PL . '.plg', '<PLUGIN release>'); w('/boot/config/plugins/other.plg', '<PLUGIN other>');
    w('/boot/config/plugins/' . PL . '/' . PL . '.cfg', 'DATA_DIR="/mnt/user/appdata/UnraidSecretaryOffice/data"'); w('/boot/config/plugins/' . PL . '/' . PL . '-2026.12.04.txz', 'TXZ');
    w('/boot/config/plugins/' . PL . '/agent-watch.cron', "*/5 * * * * watch\n"); w('/boot/config/plugins/' . PL . '/scenarios.env', 'SECRET=1', 0600);
    w('/boot/config/plugins/dockerMan/templates-user/my-Plex.xml', '<Container/>');
    foreach (['appdata' => 'only', 'system' => 'only', 'UnraidSecretaryOffice' => 'only', 'uso-yes' => 'yes', 'Fotos Ärger' => 'yes', 'photos' => 'no', 'media' => 'no', 'speedlab' => 'only'] as $n => $u) { w("/boot/config/shares/$n.cfg", "shareUseCache=\"$u\"\r\n"); }
    // the pool and the disks
    $ds = [];
    $g = 1000;
    foreach (['cache', 'cache/UnraidSecretaryOffice', 'cache/UnraidSecretaryOffice-partners', 'cache/UnraidSecretaryOffice-partners/tower', 'cache/appdata', 'cache/appdata/jellyfin', 'cache/system', 'cache/uso-yes', 'disk2', 'disk2/media'] as $n) {
        $ds[$n] = ['guid' => (string) $g++, 'mounted' => false, 'at' => 1600000000, 'snaps' => ['uso-backup-1' => (string) $g++]];
        mkdir("$root/store/" . $ds[$n]['guid'], 0755);
    }
    $ds['cache/UnraidSecretaryOffice-partners']['mp'] = 'none'; $ds['cache/UnraidSecretaryOffice-partners']['canmount'] = 'off';
    $s = ['ds' => $ds, 'docker' => false, 'fw' => ['OUTPUT' => [], 'FORWARD' => ['docker']], 'destroyed' => []];
    $s['ds']['cache']['mounted'] = $s['ds']['disk2']['mounted'] = true;                                  // the pools' tops are there
    foreach (array_keys($ds) as $n) { sb_mount($s, $n); }
    file_put_contents("$root/store/" . $ds['cache/UnraidSecretaryOffice-partners/tower']['guid'] . '/copy', 'of tower');
    w('/mnt/cache/appdata/plex/db', 'plexdb'); w('/mnt/cache/appdata/jellyfin/jf', 'jf'); w('/mnt/cache/appdata/UnraidSecretaryOffice/data/state.json', '{}');
    w('/mnt/cache/UnraidSecretaryOffice/backup/apps/plex/package.json', '{}'); w('/mnt/cache/uso-yes/a', 'a'); w('/mnt/cache/speedlab/s', 's'); w('/mnt/cache/loose.tgz', 'tgz');
    $ct = []; foreach (['kopia' => true, 'Plex' => true, 'off-one' => false] as $n => $on) { $ct[] = ['Id' => md5($n), 'Name' => "/$n", 'Image' => 'sha256:aaa', 'State' => ['Running' => $on, 'Paused' => false, 'StartedAt' => "2026-$n"], 'HostConfig' => ['RestartPolicy' => ['Name' => 'no']], 'NetworkSettings' => ['Networks' => ['bridge' => []]], 'Mounts' => []]; }
    w('/mnt/cache/system/docker/containers.json', (string) json_encode($ct)); w('/mnt/cache/system/docker/overlay2/l1', 'layer');
    w('/mnt/disk1/Fotos Ärger/Bild 1.jpg', 'jpg'); w("/mnt/disk1/Fotos Ärger/new\nline", 'nl'); symlink('nowhere', "$root/mnt/disk1/Fotos Ärger/link"); w('/mnt/disk1/photos/p', 'p'); chmod(sb('/mnt/disk1/photos'), 0775);
    w('/mnt/disk1/uso-yes/b', 'b'); w('/mnt/disk1/media/m', 'm'); w('/mnt/disk2/media/m2', 'm2');
    // RAM
    plugin_ram('the build of another branch');
    w('/mnt/addons/UnraidSecretaryOffice/metrics/x', '1');
    w('/tmp/uso-other-worker/suite.php', '<?php'); w('/tmp/uso-other-worker/run.log', 'log'); w('/tmp/sparse', '1'); mkdir("$root/tmp/plugins");
    sb_save($s); w('/fake.json', (string) json_encode($s)); $s['docker'] = false; sb_apply($s);
    $f = sb('/mnt/cache/system/docker/containers.json'); file_put_contents($f, json_encode($ct));
    sandbox_run(['bash', '/usr/local/sbin/update_cron']); sandbox_run(['env', 'bash', 'agent.sh', 'start']);
}
function plugin_ram(string $build): void
{
    $d = '/usr/local/emhttp/plugins/' . PL;
    w("$d/scripts/agent.sh", "# $build\n"); w("$d/agent/agent.php", "<?php // $build"); w("$d/deep/er/file", $build);
    if (!is_dir(sb('/var/log/plugins'))) { mkdir(sb('/var/log/plugins'), 0755, true); }
    if (!is_link(sb('/var/log/plugins/' . PL . '.plg'))) { symlink('/boot/config/plugins/' . PL . '.plg', sb('/var/log/plugins/' . PL . '.plg')); }
}
/** A clean restart: RAM is gone, the plugin comes from the flash if its .plg is there, Docker if its settings say so. */
function reboot(): void
{
    $s = sb_load();
    run_real(['rm', '-rf', sb('/usr/local'), sb('/var/log'), sb('/var/run'), sb('/tmp'), sb('/mnt/addons'), sb('/proc/4242')]);
    foreach (['/usr/local/emhttp/plugins', '/var/log/plugins', '/var/run', '/tmp'] as $d) { mkdir(sb($d), 0755, true); }
    w('/proc/sys/kernel/random/boot_id', 'boot-' . random_int(2, 10 ** 9) . "\n"); w('/sys/block/sde/stat', "0 0 0 0 0 0 0 0\n");
    $f = sb('/mnt/cache/system/docker/containers.json');
    if ($s['docker'] && is_file($f)) { $c = json_decode((string) file_get_contents($f), true); foreach ($c as &$x) { $x['State']['Running'] = false; } unset($x); file_put_contents($f, json_encode($c)); }
    $s['docker'] = false; $s['fw'] = ['OUTPUT' => [], 'FORWARD' => ['docker']];
    foreach (array_keys($s['ds']) as $n) { if (str_contains($n, '/')) { sb_mount($s, $n); } }
    sb_apply($s);
    if (is_file(sb('/boot/config/plugins/' . PL . '.plg'))) { plugin_ram('the release from the flash'); sandbox_run(['env', 'bash', 'agent.sh', 'start']); }
    sandbox_run(['bash', '/usr/local/sbin/update_cron']);
}
/** Everything that counts, looked at by the test itself. @return array<string,string> */
function world(): array
{
    $out = []; $r = sb();
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($r, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr((string) $f, strlen($r));
        if (preg_match('~^/(proc|fake\.json|store/?$|var/run|var/local/emhttp/shares\.ini|sys|tmp/uso-scenarios\.lock|usr/?$)~', $rel)) { continue; }
        if (preg_match('~/agent\.json$~', $rel)) { continue; }
        $s = lstat((string) $f);
        $out[$rel] = sprintf('%o ', $s['mode']) . (is_link((string) $f) ? '-> ' . readlink((string) $f) : (is_file((string) $f) ? md5_file((string) $f) . (str_contains($rel, 'containers.json') || str_contains($rel, 'docker.cfg') || str_contains($rel, '/cron.d/') ? '' : " $s[mtime]") : 'dir'));
        if (str_starts_with($rel, '/mnt/') && !str_starts_with($rel, '/mnt/user') && !str_starts_with($rel, '/mnt/addons') && !is_link((string) $f)) { $out[$rel] .= " ino $s[ino]"; }
    }
    $s = sb_load();
    foreach ($s['ds'] as $n => $d) { ksort($d); $out["ds $n"] = (string) json_encode($d); }
    $out['docker'] = (string) json_encode($s['docker']); $out['fw'] = (string) json_encode($s['fw']);
    $out['agent'] = is_file(sb('/var/run/' . PL . '/supervisor.pid')) ? 'on' : 'off';
    $out['shares'] = (string) preg_replace('/free="\d+"\n/', '', (string) file_get_contents(sb('/var/local/emhttp/shares.ini')));
    ksort($out, SORT_STRING);
    return $out;
}
/** @param array<string,string> $a @param array<string,string> $b */
function differ(array $a, array $b): string
{
    $o = [];
    foreach ($a as $k => $v) { if (!isset($b[$k])) { $o[] = "gone: $k"; } elseif ($b[$k] !== $v) { $o[] = "changed: $k: $v | $b[$k]"; } }
    foreach ($b as $k => $v) { if (!isset($a[$k])) { $o[] = "new: $k"; } }
    return implode("\n", array_slice($o, 0, 12)) . (count($o) > 12 ? "\n… " . count($o) : '');
}
/** @param list<string> $args @param array<string,string> $env @return array{0:int,1:string} 137 when it was killed */
function room(array $args, array $env = [], ?string $script = null): array
{
    $h = proc_open(array_merge(['php', $script ?? __DIR__ . '/dead-room.php'], $args), [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $p, '/', $env + ['USO_DEAD_ROOT' => sb(), 'USO_DEAD_FAKE' => __FILE__, 'PATH' => (string) getenv('PATH'), 'TMPDIR' => sys_get_temp_dir()]);
    $o = (string) stream_get_contents($p[1]);
    $st = proc_get_status($h);
    while ($st['running']) { usleep(1000); $st = proc_get_status($h); }
    proc_close($h);
    return [$st['signaled'] ? 128 + $st['termsig'] : $st['exitcode'], $o];
}
const ENTER = ['enter', '--ip', '192.0.2.4', '--wall', '192.0.2.1', '--port', '9010'];
/** What happens in the room: shares, Docker with its own data, the plugin under test, its data and snapshots. */
function live_in_room(): void
{
    foreach (['cache/appdata', 'cache/system', 'cache/UnraidSecretaryOffice'] as $n) { [$c, $o] = room(['made', 'ds', $n]); ok($c === 0, "made $n", $o); sandbox_run(['zfs', 'create', $n]); w("/boot/config/shares/" . basename($n) . '.cfg', "shareUseCache=\"only\"\r\n"); }
    room(['made', 'ds', 'cache/domains']); sandbox_run(['zfs', 'create', 'cache/domains']); w('/mnt/cache/domains/vm', 'room');       // a name that had nothing to park
    w('/boot/config/docker.cfg', "DOCKER_ENABLED=\"yes\"\r\nDOCKER_IMAGE_FILE=\"/mnt/user/system/docker/\"\r\n", 0600);
    sandbox_run(['emcmd', 'cmdStatus=Apply']);
    w('/mnt/cache/UnraidSecretaryOffice/backup/apps/uso-dead-app/package.json', 'from the repository');
    room(['made', 'flash', PL]); room(['made', 'flash', PL . '.plg']);
    w('/boot/config/plugins/' . PL . '.plg', '<PLUGIN under test>'); w('/boot/config/plugins/' . PL . '/' . PL . '.cfg', 'room'); w('/boot/config/plugins/' . PL . '/agent-watch.cron', "*/5 * * * * room\n");
    w('/boot/config/plugins/dockerMan/templates-user/my-room.xml', 'room');
    plugin_ram('the tree under test'); w('/mnt/addons/UnraidSecretaryOffice/room', 'room');
    sandbox_run(['env', 'bash', 'agent.sh', 'start']); sandbox_run(['bash', '/usr/local/sbin/update_cron']);
}

$parts = array_slice($argv, 1);
$want = static fn(string $p): bool => !$parts || in_array($p, $parts, true);
$base = sys_get_temp_dir() . '/uso-dead-selftest-' . getmypid();
register_shutdown_function(static function () use ($base): void { if (is_dir($base)) { run_real(['chmod', '-R', 'u+rwX', $base]); run_real(['rm', '-rf', $base]); } });
build("$base/template");
ok(sb_load()['docker'] === true, 'the sandbox has Docker on');
$n = 0;
/** A new copy of the server. */
$fresh = static function () use ($base, &$n): array {
    $r = "$base/w" . getmypid() . '-' . $n++;
    run_real(['cp', '-Rp', "$base/template", $r]); putenv("USO_DEAD_ROOT=$r");
    return world();
};
$drop = static function (): void { run_real(['rm', '-rf', sb()]); };
/** One case run by itself in a child: many at once. @param array<string,callable> $cases */
$many = static function (string $title, array $cases) use ($base): void {
    $slots = 8; $pids = []; $bad = 0; $from = hrtime(true);
    // a child says «good» by killing itself with SIGKILL (no shutdown function runs then), anything else is a failure
    $reap = static function () use (&$pids, &$bad): void { $p = pcntl_wait($st); if ($p > 0) { unset($pids[$p]); if (!pcntl_wifsignaled($st) || pcntl_wtermsig($st) !== SIGKILL) { $bad++; } } };
    foreach ($cases as $name => $f) {
        if (count($pids) >= $slots) { $reap(); }
        $pid = pcntl_fork();
        if ($pid === 0) { $GLOBALS['fails'] = 0; ob_start(); $f((string) $name); $o = ob_get_clean(); if ($GLOBALS['fails']) { echo $o; } posix_kill(getmypid(), $GLOBALS['fails'] ? SIGUSR1 : SIGKILL); }
        $pids[$pid] = true;
    }
    while ($pids) { $reap(); }
    $GLOBALS['checks'] += count($cases); $GLOBALS['fails'] += $bad;
    printf("%s: %d cases, %d failed (%.0f s)\n", $title, count($cases), $bad, (hrtime(true) - $from) / 1e9);
};
/** @return list<string> the points a call passes */
$points = static function (array $args) use ($base): array {
    $f = "$base/points"; @unlink($f);
    [$c, $o] = room($args, ['USO_DEAD_POINTS' => $f]);
    ok($c === 0, implode(' ', $args) . ' runs through', $o);
    return file($f, FILE_IGNORE_NEW_LINES) ?: [];
};
$same = static function (array $before, string $what, array $env = []): void {
    [$c, $o] = room(['leave'], $env);
    $d = differ($before, world());
    ok($c === 0 && $d === '', "$what: exit $c", "$d\n" . ($c !== 0 || $d !== '' ? $o : ''));
    ok(!file_exists(sb('/ALARM')), "$what: something outside the park was destroyed");
};

// 1. in and out
$before = $fresh();
$pEnter = $points(ENTER);
ok(!is_dir(sb('/mnt/cache/appdata')) && glob(sb('/boot/config/shares/*')) === [] && file_get_contents(sb('/var/local/emhttp/shares.ini')) === '', 'the room is empty');
ok(str_contains(json_encode(sb_load()['fw']), '--dport 9010'), 'the wall is up');
[$c, $o] = room(ENTER); ok($c === 2, 'enter in an open room is refused', $o);
[$c, $o] = room(['status']); ok($c === 0 && str_contains($o, 'parked dataset cache/appdata'), 'status', $o);
live_in_room();
[$c, $o] = room(['made', 'ds', 'cache/appdata']); ok($c === 2, 'made refuses a name that is taken', $o);
$pLeave = $points(['leave']);
$d = differ($before, world()); ok($d === '', 'in, used, out: as before', $d);
[$c, $o] = room(['leave']); ok($c === 0 && str_contains($o, 'nothing is parked'), 'leave once more is harmless', $o);
$same2 = $points(ENTER); $same($before, 'in and out a second time');
$drop();
printf("enter has %d points, leave %d\n", count($pEnter), count($pLeave));

// 2. killed at each point of enter, then leave - at once, and after a restart of the server
if ($want('enter')) {
    $cases = [];
    foreach ($pEnter as $i => $name) {
        foreach (['', 'restart'] as $how) {
            $cases["enter killed at $name" . ($how ? ', then a restart' : '')] = static function (string $t) use ($fresh, $drop, $same, $i, $how): void {
                $b = $fresh();
                [$c] = room(ENTER, ['USO_DEAD_KILL' => (string) ($i + 1)]); ok($c === 137, "$t: it was not killed ($c)");
                if ($how) { reboot(); } $same_before = $b;
                // a restart before anything was noted: the plugin in RAM is the flash's then, that is no matter of this test
                if ($how && !is_file(sb('/boot/config/plugins/uso-dead/head.json'))) { [$c, $o] = room(['leave']); ok($c === 0 && !is_dir(sb('/boot/config/plugins/uso-dead')), "$t: leave", $o); $drop(); return; }
                if ($how && !is_file(sb('/mnt/cache/.uso-dead/ram/tmp.tar'))) {                            // RAM not (all) saved yet: nothing of the disks or the flash may differ
                    [$c, $o] = room(['leave']);
                    $ram = static fn(array $w): array => array_filter($w, static fn(string $k): bool => !preg_match('~^/(tmp|usr|mnt/addons|var/log|boot/config/plugins/uso-dead|mnt/[^/]+/\.uso-dead)~', $k), ARRAY_FILTER_USE_KEY);
                    $d = differ($ram($b), $ram(world())); ok($d === '', "$t: disks and flash", "$d\n$o"); $drop(); return;
                }
                $same($same_before, $t); $drop();
            };
        }
    }
    $many('enter killed at each point', $cases);
}
// 3. the room used, leave killed at each point, then leave again - at once, and after a restart
if ($want('leave')) {
    $cases = [];
    foreach ($pLeave as $i => $name) {
        foreach (['', 'restart'] as $how) {
            $cases["leave killed at $name" . ($how ? ', then a restart' : '')] = static function (string $t) use ($fresh, $drop, $same, $i, $how, $name): void {
                $b = $fresh(); room(ENTER); live_in_room();
                [$c, $o] = room(['leave'], ['USO_DEAD_KILL' => (string) ($i + 1)]); ok($c === 137, "$t: it was not killed ($c)", $o);
                if ($how) { reboot(); }
                if ($how && is_file(sb('/boot/config/plugins/uso-dead/closing.mark')) || $how && !is_file(sb('/boot/config/plugins/uso-dead/head.json')) || $how && is_file(sb('/boot/config/plugins/uso-dead/home.mark'))) {
                    // all was back when the server restarted: RAM is as after any restart, the rest as before
                    [$c, $o] = room(['leave']);
                    if ($c === 3 && is_file(sb('/boot/config/plugins/uso-dead/looked.mark'))) { [$c, $o2] = room(['leave', '--accept']); $o .= $o2; }
                    $ram = static fn(array $w): array => array_filter($w, static fn(string $k): bool => !preg_match('~^/(tmp|usr|mnt/addons|var/log)|^(agent|docker)|containers\.json~', $k), ARRAY_FILTER_USE_KEY);
                    $d = differ($ram($b), $ram(world())); ok($c === 0 && $d === '', "$t: disks and flash", "$d\n$o"); $drop(); return;
                }
                $same($b, $t); $drop();
            };
        }
    }
    $many('leave killed at each point', $cases);
}
// 4. a restart while the room is used, and leave killed after it
if ($want('restart')) {
    $cases = [];
    foreach (range(0, 2) as $k) {
        $cases["restart in the room $k"] = static function (string $t) use ($fresh, $drop, $same, $k): void {
            $b = $fresh(); room(ENTER); if ($k) { live_in_room(); } reboot(); if ($k === 2) { reboot(); } $same($b, $t); $drop();
        };
    }
    $b = $fresh(); room(ENTER); live_in_room(); reboot(); $pr = $points(['leave']); $drop();
    foreach ($pr as $i => $name) {
        if (!preg_match('/back|rm:|aside|unpacked/', $name)) { continue; }
        $cases["restart, leave killed at $name"] = static function (string $t) use ($fresh, $drop, $same, $i): void {
            $b = $fresh(); room(ENTER); live_in_room(); reboot(); [$c] = room(['leave'], ['USO_DEAD_KILL' => (string) ($i + 1)]); ok($c === 137, "$t: not killed"); $same($b, $t); $drop();
        };
    }
    $many('a restart in the room', $cases);
}
// 5. what must be refused, and what must never be touched
if ($want('guards')) {
    $no = [
        'the wrong server' => [static function (): void {}, ['enter', '--ip', '192.0.2.99']],
        'a running suite' => [static function (): void { mkdir(sb('/proc/55')); file_put_contents(sb('/proc/55/cmdline'), "php\0tests/run.php\0"); }],
        'a running backup' => [static function (): void { mkdir(sb('/proc/55')); file_put_contents(sb('/proc/55/cmdline'), "bash\0/usr/local/emhttp/plugins/unraid-secretary-office/backup/backup.sh\0"); }],
        'a scenario run' => [static function (): void { mkdir(sb('/proc/55')); file_put_contents(sb('/proc/55/cmdline'), "bash\0/tmp/uso-scenarios/run-local.sh\0x\0"); }],
        'a parity check' => [static function (): void { file_put_contents(sb('/var/local/emhttp/var.ini'), str_replace('mdResyncPos="0"', 'mdResyncPos="12"', (string) file_get_contents(sb('/var/local/emhttp/var.ini')))); }],
        'the mover' => [static function (): void { file_put_contents(sb('/var/local/emhttp/var.ini'), str_replace('shareMoverActive="no"', 'shareMoverActive="yes"', (string) file_get_contents(sb('/var/local/emhttp/var.ini')))); }],
        'a job in atd' => [static function (): void { $s = sb_load(); $s['atq'] = "3 job\n"; sb_save($s); }],
        'an open journal' => [static function (): void { mkdir(sb('/boot/config/plugins/uso-dead')); }],
        'a park left over' => [static function (): void { mkdir(sb('/mnt/disk1/.uso-dead')); }],
        'a park dataset left over' => [static function (): void { $s = sb_load(); $s['ds']['cache/uso-dead-park'] = ['guid' => '9', 'mounted' => false, 'mp' => 'none', 'at' => 1]; sb_save($s); }],
        'a mounted snapshot' => [static function (): void { $s = sb_load(); $s['extra_mounts'][] = ['/mnt/addons/x', 'zfs', 'cache/appdata@s']; sb_save($s); }],
        'a snapshot held by a container' => [static function (): void { mkdir(sb('/proc/66')); file_put_contents(sb('/proc/66/mountinfo'), "9 1 0:9 / /in/there rw - zfs cache/appdata@s rw\n"); }],
        'a foreign mount in a share' => [static function (): void { $s = sb_load(); $s['extra_mounts'][] = ['/mnt/cache/appdata/iso', 'iso9660', '/dev/loop5']; sb_save($s); }],
        'a volume' => [static function (): void { $s = sb_load(); $s['ds']['cache/vol'] = ['guid' => '9', 'mounted' => false, 'type' => 'volume', 'at' => 1]; sb_save($s); }],
        'an encrypted dataset' => [static function (): void { $s = sb_load(); $s['ds']['cache/uso-yes']['enc'] = 'aes-256-gcm'; sb_save($s); }],
        'an app that fell over a moment ago' => [static function (): void { $f = sb('/mnt/cache/system/docker/containers.json'); $c = json_decode((string) file_get_contents($f), true); foreach ($c as &$x) { if ($x['Name'] === '/Plex') { $x['State'] = ['Running' => false, 'ExitCode' => 1, 'FinishedAt' => gmdate('Y-m-d\TH:i:s', time() - 60) . '.838118595Z'] + $x['State']; } } file_put_contents($f, json_encode($c)); }],
        'a job due soon' => [static function (): void { $t = time() + 600; w('/boot/config/plugins/' . PL . '/x.cron', sprintf("%d %d * * * backup\n", (int) date('i', $t), (int) date('G', $t))); }],
        'the lock of a scenario run' => [static function (): void { $GLOBALS['held'] = fopen(sb('/tmp/uso-scenarios.lock'), 'c'); flock($GLOBALS['held'], LOCK_EX); }],
    ];
    foreach ($no as $t => $x) {
        $fresh(); $x[0](); $b = world();
        [$c, $o] = room($x[1] ?? ENTER); $d = differ($b, world());
        ok($c === 2 && $d === '', "$t is refused and nothing is changed (exit $c)", "$d\n$o");
        $drop();
    }
    // somebody else made things while the room was open: they stay, and it is said
    $b = $fresh(); room(ENTER); live_in_room();
    w('/mnt/disk1/not-ours/x', 'precious'); w('/mnt/disk1/photos/y', 'precious too');
    sandbox_run(['zfs', 'create', 'cache/foreign']); w('/mnt/cache/foreign/z', 'precious three');
    [$c, $o] = room(['leave']);
    ok($c === 3 && str_contains($o, 'not-ours') && str_contains($o, 'foreign'), "foreign things are reported (exit $c)", $o);
    ok(@file_get_contents(sb('/mnt/disk1/not-ours/x')) === 'precious' && @file_get_contents(sb('/mnt/cache/foreign/z')) === 'precious three', 'and they stay');
    ok(@file_get_contents(sb('/mnt/disk1/.uso-dead/room/1-photos/y')) === 'precious too' && @file_get_contents(sb('/mnt/disk1/photos/p')) === 'p', 'one under a parked name waits aside, the old one is back', $o);
    [$c, $o] = room(['leave', '--accept']);
    ok($c === 3 && str_contains($o, 'NOT MINE') && @file_get_contents(sb('/mnt/disk1/.uso-dead/room/1-photos/y')) === 'precious too', "accepting the differences still deletes nothing foreign (exit $c)", $o);
    run_real(['rm', '-rf', sb('/mnt/disk1/not-ours'), sb('/mnt/disk1/.uso-dead/room/1-photos'), sb('/mnt/cache/foreign')]);
    $s = sb_load(); unset($s['ds']['cache/foreign']); sb_save($s); sb_rescan();
    $same($b, 'once they are gone, leave closes'); $drop();
    // … and a whole dataset under a parked name that the room never noted
    $b = $fresh(); room(ENTER); sandbox_run(['zfs', 'create', 'cache/uso-yes']); w('/mnt/cache/uso-yes/x', 'precious four'); $g = sb_load()['ds']['cache/uso-yes']['guid'];
    [$c, $o] = room(['leave']);
    ok($c === 3 && str_contains($o, 'room-1-uso-yes') && @file_get_contents(sb("/store/$g/x")) === 'precious four' && @file_get_contents(sb('/mnt/cache/uso-yes/a')) === 'a', "an unnoted dataset under a parked name is never destroyed (exit $c)", $o); $drop();
    // a torn journal file: its step never happened
    foreach ([0, 10, 90] as $cut) {
        $b = $fresh(); $at = array_values(preg_grep('/ zren:noted$/', $pEnter))[2]; room(ENTER, ['USO_DEAD_KILL' => explode(' ', $at)[0]]);
        $f = glob(sb('/boot/config/plugins/uso-dead/s*.json')); $f = end($f); file_put_contents($f, substr((string) file_get_contents($f), 0, $cut));
        $same($b, "the last journal file torn after $cut bytes"); $drop();
    }
    $fresh(); room(ENTER); $f = glob(sb('/boot/config/plugins/uso-dead/s*.json')); file_put_contents($f[5], 'x'); $b = world();
    [$c, $o] = room(['leave']); $d = differ($b, world()); ok($c === 3 && $d === '', 'a journal damaged in its middle stops leave before it does anything', "$d\n$o"); $drop();
    // the array is stopped, a disk is missing, another server's journal
    $fresh(); room(ENTER); file_put_contents(sb('/var/local/emhttp/var.ini'), str_replace('fsState="Started"', 'fsState="Stopped"', (string) file_get_contents(sb('/var/local/emhttp/var.ini')))); $b = world();
    [$c, $o] = room(['leave']); ok($c === 3 && differ($b, world()) === '', 'leave with a stopped array changes nothing', $o); $drop();
    $fresh(); room(ENTER); file_put_contents(sb('/var/local/emhttp/var.ini'), str_replace('GUID-4', 'GUID-5', (string) file_get_contents(sb('/var/local/emhttp/var.ini')))); $b = world();
    [$c, $o] = room(['leave']); ok($c === 3 && differ($b, world()) === '', "another server's journal changes nothing", $o); $drop();
    // Unraid gives a share's top folder another mode while the test runs: put right
    $b = $fresh(); room(ENTER, ['SB_RESET_MODE' => '1']); $same($b, "a mode changed by Unraid's Apply", ['SB_RESET_MODE' => '1']); $drop();
    // an app falls over a moment after its start, because its database wasn't ready
    $b = $fresh(); room(ENTER); [$c, $o] = room(['leave'], ['SB_CRASH' => 'Plex']); $d = differ($b, world()); ok($c === 0 && $d === '' && str_contains($o, 'Plex had stopped again'), "an app that falls over after its start is started again (exit $c)", "$d\n$o"); $drop();
    // a worker's file vanished meanwhile, and the USB disk was written to: seen, not passed over
    $fresh(); room(ENTER); unlink(sb('/tmp/uso-other-worker/suite.php')); [$c, $o] = room(['leave']); ok($c === 3 && str_contains($o, 'suite.php is missing'), 'a file missing in /tmp is red', $o); $drop();
    $fresh(); room(ENTER); file_put_contents(sb('/sys/block/sde/stat'), "1 2 3 4 5 6 701 8\n"); [$c, $o] = room(['leave']); ok($c === 3 && str_contains($o, 'USB_1 written'), 'a write to the USB disk is red', $o); $drop();
    $fresh(); room(ENTER); $f = glob(sb('/store/*/copy'))[0]; file_put_contents(sb('/mnt/disk1/.uso-dead/park/photos/p'), 'q'); [$c, $o] = room(['leave']); ok($c === 3 && str_contains($o, 'disk1/photos') && sb_load()['docker'] === false, 'data changed in the park: red, and Docker stays off', $o); $drop();
    // the copy of the script on the flash is enough
    $b = $fresh(); room(ENTER); live_in_room(); reboot(); [$c, $o] = room(['leave'], [], sb('/boot/config/plugins/uso-dead/dead-room.php')); $d = differ($b, world()); ok($c === 0 && $d === '', 'the copy on the flash puts everything back', "$d\n$o"); $drop();
    echo "guards and foreign things done\n";
}
// 6. the verdict (dead-compare.mjs), on invented claims and offers
if ($want('compare')) {
    $case = static function (array $x) use ($base): array {
        $d = "$base/compare"; run_real(['rm', '-rf', $d]); mkdir("$d/claim", 0755, true); mkdir("$d/offer");
        $x += ['run' => ['app:db', 'vm:v', 'UnraidSecretaryOffice'], 'ini' => "[docker]\nskip = secret\n[app \"db\"]\nkopia = yes\n[vm \"v\"]\nkopia = yes\n[share \"UnraidSecretaryOffice\"]\nmode = kopia\n", 'own' => true,
            'sources' => ['/uso/.apps/db', '/uso/.vms/v', '/uso/UnraidSecretaryOffice'], 'apps' => ['db'], 'vms' => ['v'], 'shown' => null, 'packages' => ['apps', 'apps/db', 'vms', 'vms/v', 'server/run.json'], 'lost' => "Every share and VM of Tower has a copy outside it\n", 'found' => true];
        $u = static fn(string $n, bool $own): array => ['id' => $n, 'name' => $n, 'kopia' => $own ? [['source' => ".x/$n", 'own' => true]] : []];
        $page = static fn(string $t): string => (string) json_encode(['pages' => [['text' => str_repeat("The office\n", 30) . $t]]]);
        file_put_contents("$d/claim/results.json", json_encode(['kopia' => array_fill_keys($x['run'], ['result' => 'ok', 'good' => 5]) + ['app:bad' => ['result' => 'failed', 'good' => 0]]]));
        file_put_contents("$d/claim/settings.ini", $x['ini']);
        file_put_contents("$d/claim/restore.json", json_encode(['apps' => [$u('db', $x['own'])], 'vms' => [$u('v', $x['own'])]]));
        file_put_contents("$d/claim/sources.json", json_encode(array_map(static fn(string $s): array => ['source' => "root@kopia:$s"], $x['sources'])));
        file_put_contents("$d/offer/restore.json", json_encode(['apps' => array_map(static fn(string $n): array => $u($n, false), $x['apps']), 'vms' => array_map(static fn(string $n): array => $u($n, false), $x['vms']), 'place' => ['share' => 'UnraidSecretaryOffice', 'found' => $x['found']]]));
        file_put_contents("$d/offer/place.txt", implode("\n", $x['packages']) . "\n");
        file_put_contents("$d/offer/hand.tsv", "move.s2_text\ta share\n-\tsomething\n");
        file_put_contents("$d/offer/page-apps.json", $page(implode("\n", $x['shown'] ?? $x['apps']))); file_put_contents("$d/offer/page-vms.json", $page(implode("\n", $x['vms'])));
        file_put_contents("$d/offer/page-move.json", $page("5. What does not come back\n" . $x['lost']));
        if (isset($x['without'])) { unlink("$d/$x[without]"); }
        return run_real(['node', __DIR__ . '/dead-compare.mjs', '--claim', "$d/claim", '--offer', "$d/offer", '--want', 'app:db,vm:v', ...($x['args'] ?? [])]);
    };
    foreach ([
        'the fix: both offered' => [[], 0, 'GREEN, OFFER ONLY'],
        'both silent' => [['apps' => [], 'vms' => []], 1, 'RED: 2 of 3'],
        'the fault of 1.99.2: the packages were left out of the copy' => [['apps' => [], 'vms' => [], 'packages' => ['apps', 'apps/other', 'server/run.json']], 1, "reason: PACKAGE MISSING IN THE COPY (the old server left it out of the copy of its place): app:db, vm:v\nRED: 2 of 3"],
        'everything came, the office sees no place' => [['apps' => [], 'vms' => [], 'found' => false], 1, "reason: PLACE NOT SEEN (it lies where the guide puts it, the office shows nothing of it): app:db, vm:v, share:UnraidSecretaryOffice\nRED: 3 of 3"],
        'both faults at once: the first' => [['apps' => [], 'vms' => [], 'found' => false, 'packages' => ['apps', 'server/run.json']], 1, 'left it out of the copy of its place): app:db, vm:v'],
        'both faults at once: the second' => [['apps' => [], 'vms' => [], 'found' => false, 'packages' => ['apps', 'server/run.json']], 1, 'shows nothing of it): share:UnraidSecretaryOffice'],
        'all there and seen, still not offered' => [['apps' => []], 1, 'reason: SILENT FOR ANOTHER REASON: app:db'],
        'no list of the place' => [['without' => 'offer/place.txt'], 2, 'NO VERDICT'],
        'one silent' => [['apps' => []], 1, 'app:db'],
        'the VM named as lost though a copy exists' => [['vms' => [], 'lost' => "VM: v\n"], 1, 'wrongly given up'],
        'offered and called lost' => [['lost' => "2 shares: appdata domains\nVM: v\n"], 1, 'offered and called lost'],
        'the same with the switch off: a note' => [['lost' => "2 shares: appdata domains\nVM: v\n", 'args' => ['--lost', 'note']], 0, 'note: vm:v is offered'],
        'only the shares are called lost' => [['lost' => "2 shares: appdata domains\n"], 0, 'GREEN, OFFER ONLY'],
        'a name that only begins like it is not it' => [['vms' => ['v2']], 1, 'vm:v '],
        'in the state but not on the page' => [['shown' => ['Other']], 1, 'app:db'],
        'the run did not bring it offsite' => [['run' => ['vm:v', 'UnraidSecretaryOffice']], 1, 'contradicts itself'],
        'not in the repository' => [['sources' => ['/uso/.vms/v', '/uso/UnraidSecretaryOffice']], 1, 'contradicts itself'],
        'nothing claimed at all' => [['run' => [], 'ini' => '', 'own' => false, 'sources' => []], 1, 'proved nothing'],
        'an excluded app is offered' => [['apps' => ['db', 'secret']], 1, 'excluded on the old server'],
        'an app without a claim is a note' => [['apps' => ['db', 'kopia']], 0, 'without a claim'],
        'the place is not found' => [['found' => false], 1, 'share:UnraidSecretaryOffice'],
        'the data offsite: the page says where it comes back' => [['lost' => "What lies offsite comes back in Kopia itself.\n"], 0, 'kg.unset      the data of app:db and vm:v'],
        'the data offsite: no page says it' => [[], 0, 'known gap     the data of app:db and vm:v'],
        'a step by hand no text names is only counted' => [['args' => ['--unnamed', 'count']], 0, '1 that no text'],
        'the same from 2.0.0 on' => [['args' => ['--unnamed', 'red']], 1, 'RED: 1 step(s) by hand'],
        'no page' => [['without' => 'offer/page-move.json'], 2, 'NO VERDICT'],
        'no results' => [['without' => 'claim/results.json'], 2, 'NO VERDICT'],
    ] as $t => [$x, $code, $text]) { [$c, $o] = $case($x); ok($c === $code && str_contains($o, $text), "compare, $t (exit $c)", $o); }
    echo "the verdict done\n";
}
printf("%d checks, %d failed\n", $checks, $fails);
exit($fails ? 1 : 0);
