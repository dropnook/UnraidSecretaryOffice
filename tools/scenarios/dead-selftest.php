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
    if ($s['vm'] ?? false) { $add('/etc/libvirt', 'btrfs', '/dev/loop3'); }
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
    $on = str_contains((string) @file_get_contents(sb('/boot/config/domain.cfg')), 'SERVICE="enable"');
    if ($on && !($s['vm'] ?? false)) { w('/mnt/cache/system/libvirt/libvirt.img', 'the VMs of the room'); $s['vm'] = true; }
    elseif (!$on && ($s['vm'] ?? false)) { if ($s['qemu'] ?? false) { file_put_contents(sb('/ALARM'), "the VM service stopped over a running VM\n"); } unset($s['vm']); }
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
        case '/etc/rc.d/rc.libvirt': unset($s['qemu']); sb_save($s); return [0, ''];
        case 'kill': unlink(sb("/proc/" . $a[count($a) - 1] . '/cmdline')); run_real(['rm', '-rf', sb('/proc/' . $a[count($a) - 1])]); return [0, ''];
        case 'losetup': if ($a[0] === '-d') { unset($s['loop']); sb_save($s); return [0, '']; } return [0, isset($s['loop']) ? "/dev/loop7 $s[loop]\n" : ''];
        case 'pidof':
            if ($a[0] === 'libvirtd') { return ($s['vm'] ?? false) ? [0, "778\n"] : [1, '']; }
            if ($a[0] === 'qemu-system-x86_64') { return ($s['qemu'] ?? false) ? [0, "779\n"] : [1, '']; }
            return $a[0] === 'dockerd' && $s['docker'] ? [0, "777\n"] : [1, ''];
        case 'emcmd':
            if (str_contains($a[0], 'cmdStatus=Apply')) { sb_apply($s); return [0, '']; }
            return [1, 'unknown'];
        case 'umount':
            foreach ($s['extra_mounts'] ?? [] as $i => $m) { if ($m[0] === $a[0]) { unset($s['extra_mounts'][$i]); if (!$s['extra_mounts']) { unset($s['extra_mounts']); } sb_save($s); return [0, '']; } }
            return [1, 'nothing to unmount'];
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
            if ($a[0] === 'holds') { [$x, $sn] = explode('@', $a[2]); return [0, isset($s['ds'][$x]['holds'][$sn]) ? "$a[2]\tkeep\tnow\n" : '']; }
            if ($a[0] === 'release') { [$x, $sn] = explode('@', $a[2]); unset($s['ds'][$x]['holds']); sb_save($s); return [0, '']; }
            if ($a[0] === 'inherit') { foreach (sb_below($s, $a[3]) as $x) { if (!isset($s['ds'][$x]['mp'])) { continue; } sb_unmount($s, $x); unset($s['ds'][$x]['mp']); } sb_save($s); return [0, '']; }
            if ($a[0] === 'list' && in_array('userrefs', explode(',', $a[count($a) - 2]), true) && in_array('-r', $a, true)) { foreach (sb_below($s, $a[count($a) - 1]) as $n) { foreach ($s['ds'][$n]['snaps'] ?? [] as $sn => $g) { $o .= "$n@$sn\t" . (isset($s['ds'][$n]['holds'][$sn]) ? 1 : 0) . "\n"; } } return [0, $o]; }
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
                if (($s['docker'] || ($s['vm'] ?? false)) && sb_mountpoint($s, $from) === '/mnt/cache/system') { return [1, 'dataset is busy']; }
                if (isset($s['loop']) && str_starts_with($s['loop'], sb_mountpoint($s, $from) . '/')) { return [1, 'dataset is busy']; }
                foreach (glob(sb('/proc/[0-9]*/cwd')) ?: [] as $l) { if (str_starts_with(readlink($l) . '/', sb_mountpoint($s, $from) . '/')) { return [1, 'dataset is busy']; } }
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
                foreach ($all as $x) { if (isset($s['ds'][$x]['holds'])) { return [1, 'dataset is busy: a snapshot is held']; } }
                foreach ($s['ds'] as $x => $d) { if (($d['clone_of'] ?? '') !== '' && !in_array($x, $all, true) && in_array($d['clone_of'], array_map(static fn(string $y): string => $s['ds'][$y]['guid'], $all), true)) { return [1, 'has dependent clones']; } }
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

if (debug_backtrace()) { return; }                      // included by dead-room.php: only the played server (SCRIPT_FILENAME is relative, and Unraid's php.ini prepends a file that changes the folder)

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
    w('/boot/config/domain.cfg', "SERVICE=\"disable\"\n"); w('/boot/config/super.dat', 'S'); w('/boot/config/go', '#!/bin/bash'); w('/boot/config/ident.cfg', 'NAME="USOTest4"'); w('/boot/config/wireguard/wg0.conf', 'keys', 0600); w('/boot/config/Starter.key', 'key');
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
    unset($s['vm'], $s['qemu'], $s['loop'], $s['extra_mounts']); run_real(['sh', '-c', 'rm -rf ' . escapeshellarg(sb('/proc')) . '/[0-9]*']);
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
        $out[$rel] = sprintf('%o ', $s['mode']) . (is_link((string) $f) ? '-> ' . readlink((string) $f) : (is_file((string) $f) ? md5_file((string) $f) . (str_contains($rel, 'containers.json') || str_contains($rel, 'docker.cfg') || (($GLOBALS['vms_switched'] ?? false) && str_ends_with($rel, '/domain.cfg')) || str_contains($rel, '/cron.d/') ? '' : " $s[mtime]") : 'dir'));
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
/** A held room: until in an hour, whatever the clock says. */
function enter_held(): array { return [...ENTER, '--until', date('H:i', time() + 3600)]; }
function fake_process(int $pid, string $cmd, string $cwd, int $born): void
{
    w('/proc/stat', "cpu 1 2 3\nbtime 1000\n"); w("/proc/$pid/cmdline", str_replace(' ', "\0", $cmd) . "\0");
    w("/proc/$pid/stat", "$pid (a b) c) S 1 " . implode(' ', array_fill(0, 17, '0')) . ' ' . ($born - 1000) * 100 . " 0\n"); symlink($cwd, sb("/proc/$pid/cwd"));
}
/** Somebody who notes nothing and does what came to mind: apps, VMs, shares, the flash, files in odd places. */
function live_as_person(): void
{
    foreach (['cache/appdata', 'cache/system', 'cache/UnraidSecretaryOffice', 'cache/my stuff', 'disk2/media'] as $n) { sandbox_run(['zfs', 'create', $n]); w('/boot/config/shares/' . basename($n) . '.cfg', "shareUseCache=\"only\"\r\n"); }
    w('/boot/config/docker.cfg', "DOCKER_ENABLED=\"yes\"\r\nDOCKER_IMAGE_FILE=\"/mnt/user/system/docker/\"\r\nMORE=\"x\"\r\n", 0600);
    w('/boot/config/domain.cfg', "SERVICE=\"enable\"\nMORE=\"x\"\n");
    sandbox_run(['emcmd', 'cmdStatus=Apply']);
    sandbox_run(['zfs', 'create', 'cache/my stuff/below']); w('/mnt/cache/my stuff/below/x', 'x');
    $s = sb_load(); $s['qemu'] = true;                                                                  // a VM runs
    $s['ds']['cache/my stuff']['snaps'] = ['s1' => '77']; $s['ds']['cache/my stuff']['holds'] = ['s1' => 1];         // a held snapshot
    sb_save($s); sandbox_run(['zfs', 'create', 'cache/a-copy']);
    $s = sb_load(); $s['ds']['cache/a-copy']['clone_of'] = $s['ds']['cache/my stuff']['guid'];
    $s['extra_mounts'] = [['/mnt/addons/UnraidSecretaryOffice/snapshots/s1', 'zfs', 'cache/my stuff@s1'], ['/mnt/cache/appdata/iso', 'iso9660', '/dev/loop5']];
    $s['loop'] = '/mnt/cache/appdata/img'; sb_save($s);
    w('/mnt/cache/appdata/uso-dead-db/data/x', 'db'); w('/mnt/cache/appdata/img', 'img'); w('/mnt/cache/UnraidSecretaryOffice/backup/apps/x/package.json', 'from Kopia');
    w('/mnt/disk1/photos/new', 'under a parked name'); w('/mnt/disk1/Holiday 2026/a', 'a new folder'); w('/mnt/disk2/note.txt', 'a file at the top'); symlink('/nowhere', sb('/mnt/cache/a link')); w('/mnt/cache/plain/deep/er', 'x');
    // the flash: the office, templates, Unraid's own settings changed, deleted, new
    w('/boot/config/plugins/' . PL . '.plg', '<PLUGIN under test>'); w('/boot/config/plugins/' . PL . '/' . PL . '.cfg', 'room'); w('/boot/config/plugins/' . PL . '/agent-watch.cron', "*/5 * * * * room\n");
    w('/boot/config/plugins/dockerMan/templates-user/my-room.xml', 'room'); w('/boot/config/plugins/dockerMan/userprefs.cfg', 'new'); w('/boot/config/plugins/new plugin/a/b', 'new'); w('/boot/config/plugins/new.plg', 'new');
    unlink(sb('/boot/config/plugins/other.plg')); file_put_contents(sb('/boot/config/Starter.key'), 'spoiled'); w('/boot/config/ident.cfg', 'another name'); run_real(['rm', '-rf', sb('/boot/config/wireguard')]);
    unlink(sb('/boot/config/go')); mkdir(sb('/boot/config/go')); w('/boot/config/go/x', 'a folder where a file was');
    plugin_ram('the tree under test'); w('/mnt/addons/UnraidSecretaryOffice/room', 'room');
    fake_process(901, 'bash -l', '/mnt/user/appdata/x', time()); fake_process(902, 'php -S 127.0.0.1:1 /tmp/uso-dead-new/web.php', '/', time()); fake_process(903, 'cp -a big', '/mnt/cache/my stuff', time());
    sandbox_run(['env', 'bash', 'agent.sh', 'start']); sandbox_run(['bash', '/usr/local/sbin/update_cron']);
}

$parts = array_slice($argv, 1);
$want = static fn(string $p): bool => !$parts || in_array($p, $parts, true);
$base = sys_get_temp_dir() . '/dead-selftest-' . getmypid();            // not uso-…: a script below /tmp/uso-… is somebody's test to the guards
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
// 4b. a room for a person: nothing is noted, everything is changed, and leave is killed at each point
if ($want('held')) {
    $b = $fresh(); $pe = $points(enter_held()); live_as_person(); $pl = $points(['leave']);
    $d = differ($b, world()); ok($d === '', 'held, used by a person, out: as before', $d); $drop();
    $b = $fresh(); room(enter_held()); $same($b, 'held and not used'); $drop();
    // the same deeds in a room that is not held: nothing of it is deleted
    $fresh(); room(ENTER); w('/mnt/disk1/Holiday 2026/a', 'precious'); file_put_contents(sb('/boot/config/Starter.key'), 'changed by somebody'); [$c, $o] = room(['leave']);
    ok($c === 3 && @file_get_contents(sb('/mnt/disk1/Holiday 2026/a')) === 'precious' && file_get_contents(sb('/boot/config/Starter.key')) === 'changed by somebody', "a room that is not held deletes and changes nothing of it (exit $c)", $o); $drop();
    // what lies there since before the room goes nowhere: an old dataset that turns up, the server's own loose file, an old process
    $fresh(); room(enter_held()); sandbox_run(['zfs', 'create', 'cache/older']); w('/mnt/cache/older/z', 'precious'); $s = sb_load(); $s['ds']['cache/older']['at'] = time() - 86400; sb_save($s);
    fake_process(904, 'the mover of somebody', '/mnt/cache', time() - 86400); w('/mnt/cache/older/z', 'precious');
    [$c, $o] = room(['leave']); ok($c === 3 && str_contains($o, 'older') && @file_get_contents(sb('/mnt/cache/older/z')) === 'precious' && is_file(sb('/proc/904/cmdline')), "a dataset and a process older than the room stay (exit $c)", $o); $drop();
    // a copy of the flash that is damaged is not used
    $fresh(); room(enter_held()); live_as_person(); file_put_contents(sb('/mnt/cache/.uso-dead/ram/flash.tar'), 'x', FILE_APPEND); [$c, $o] = room(['leave']);
    ok($c === 3 && str_contains($o, 'copy of the flash is missing or damaged') && is_dir(sb('/boot/config/plugins/uso-dead')), "a damaged copy of the flash is not used (exit $c)", $o); $drop();
    // the time: refused when it makes no sense, kept by the server itself
    foreach (['25:00', 'soon', date('H:i', time() + 300), date('H:i', time() + 6 * 3600)] as $t) { $b = $fresh(); [$c, $o] = room([...ENTER, '--until', $t]); $d = differ($b, world()); ok($c === 2 && $d === '', "until $t is refused (exit $c)", "$d\n$o"); $drop(); }
    $fresh(); file_put_contents(sb('/var/local/emhttp/var.ini'), "timeZone=\"Asia/Kolkata\"\n", FILE_APPEND); $t = (new DateTime('+1 hour', new DateTimeZone('Asia/Kolkata')))->format('H:i'); [$c, $o] = room([...ENTER, '--until', $t]);
    $u = json_decode((string) file_get_contents(sb('/boot/config/plugins/uso-dead/head.json')), true)['until'] ?? 0; ok($c === 0 && abs($u - time() - 3600) < 90 && str_contains($o, "held until $t"), "the time is the server's own, not UTC", "$c $u\n$o"); $drop();
    $b = $fresh(); room(enter_held()); live_as_person(); $f = sb('/boot/config/plugins/uso-dead/head.json'); $h = json_decode((string) file_get_contents($f), true); $h['until'] = time() + 1; file_put_contents($f, json_encode($h));
    $from = hrtime(true); [$c, $o] = room(['watch']); $d = differ($b, world()); ok($c === 0 && $d === '' && hrtime(true) - $from > 0.5e9, "when the time is over the server puts itself back (exit $c)", "$d\n$o"); $drop();
    $b = $fresh(); room(enter_held()); $f = sb('/boot/config/plugins/uso-dead/head.json'); $h = json_decode((string) file_get_contents($f), true); $h['until'] = time(); file_put_contents($f, json_encode($h));
    $k = fopen(sb('/var/run/uso-dead.lock'), 'c'); flock($k, LOCK_EX); if (($pid = pcntl_fork()) === 0) { usleep(600000); flock($k, LOCK_UN); posix_kill(getmypid(), SIGKILL); } fclose($k);
    [$c, $o] = room(['watch']); pcntl_waitpid($pid, $st); $d = differ($b, world()); ok($c === 0 && $d === '' && str_contains($o, 'ended with 2'), "another call is at work when the time is over: it waits (exit $c)", "$d\n$o"); $drop();
    $cases = [];
    foreach ($pe as $i => $name) { if (!preg_match('/held|quiet|mark/', $name)) { continue; } $cases["held enter killed at $name"] = static function (string $t) use ($fresh, $drop, $same, $i): void { $b = $fresh(); [$c] = room(enter_held(), ['USO_DEAD_KILL' => (string) ($i + 1)]); ok($c === 137, "$t: not killed"); $same($b, $t); $drop(); }; }
    foreach ($pl as $i => $name) {
        foreach (['', 'restart'] as $how) {
            $cases["held leave killed at $name" . ($how ? ', then a restart' : '')] = static function (string $t) use ($fresh, $drop, $same, $i, $how): void {
                $b = $fresh(); room(enter_held()); live_as_person();
                [$c, $o] = room(['leave'], ['USO_DEAD_KILL' => (string) ($i + 1)]); ok($c === 137, "$t: it was not killed ($c)", $o);
                $j = sb('/boot/config/plugins/uso-dead');
                if ($how) { reboot(); }
                if ($how && (is_file("$j/closing.mark") || !is_file("$j/head.json") || is_file("$j/home.mark"))) {
                    [$c, $o] = room(['leave']);
                    if ($c === 3 && is_file("$j/looked.mark")) { [$c, $o2] = room(['leave', '--accept']); $o .= $o2; }
                    $ram = static fn(array $w): array => array_filter($w, static fn(string $k): bool => !preg_match('~^/(tmp|usr|mnt/addons|var/log)|^(agent|docker)|containers\.json~', $k), ARRAY_FILTER_USE_KEY);
                    $d = differ($ram($b), $ram(world())); ok($c === 0 && $d === '', "$t: disks and flash", "$d\n$o"); $drop(); return;
                }
                $same($b, $t); $drop();
            };
        }
    }
    $cases['a restart in the held room'] = static function (string $t) use ($fresh, $drop, $same): void { $b = $fresh(); room(enter_held()); live_as_person(); reboot(); $same($b, $t); $drop(); };
    $many('a room for a person', $cases);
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
        "a job due soon by the server's own clock" => [static function (): void { $f = sb('/var/local/emhttp/var.ini'); file_put_contents($f, "timeZone=\"Asia/Kolkata\"\n", FILE_APPEND); $t = new DateTime('+10 minutes', new DateTimeZone('Asia/Kolkata')); w('/boot/config/plugins/' . PL . '/x.cron', (int) $t->format('i') . ' ' . $t->format('G') . " * * * backup\n"); }],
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
    // the VM service, switched on in a room nobody holds: noted first, off again at the end, also after a restart or a leave that was killed
    $GLOBALS['vms_switched'] = true;                                   // domain.cfg is written twice then, as docker.cfg always is: its content counts, not its time
    $vms = static function (): void { [$c, $o] = room(['made', 'service', 'vms']); ok($c === 0, 'the VM service is noted', $o); $f = sb('/boot/config/domain.cfg'); file_put_contents($f, str_replace('"disable"', '"enable"', (string) file_get_contents($f))); sandbox_run(['emcmd', 'cmdStatus=Apply']); $s = sb_load(); $s['qemu'] = true; sb_save($s); ok(sb_load()['vm'] ?? false, 'the VM service is on'); };
    $b = $fresh(); room(ENTER); live_in_room(); $vms(); $same($b, 'the VM service was on in the room'); $drop();
    $b = $fresh(); room(ENTER); live_in_room(); $vms(); reboot(); $same($b, 'the VM service was on, then a restart'); $drop();
    $b = $fresh(); room(ENTER); live_in_room(); $vms(); room(['leave'], ['USO_DEAD_KILL' => '3']); $same($b, 'the VM service was on, leave was killed early'); $drop();
    $GLOBALS['vms_switched'] = false;
    $fresh(); room(ENTER); [$c, $o] = room(['made', 'service', 'docker']); ok($c === 2, "no other service can be noted (exit $c)", $o); $drop();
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
    // Unraid's search index is made anew whenever somebody opens a page: changed, or gone, it is no difference
    $fresh(); w('/tmp/gui.search/searchResults.json', 'a'); room(ENTER); w('/tmp/gui.search/searchResults.json', 'another'); w('/tmp/gui.search/more', 'x'); [$c, $o] = room(['leave']); ok($c === 0 && !str_contains($o, 'gui.search'), "Unraid's search index changed: not red (exit $c)", $o); $drop();
    $fresh(); room(ENTER); file_put_contents(sb('/sys/block/sde/stat'), "1 2 3 4 5 6 701 8\n"); [$c, $o] = room(['leave']); ok($c === 3 && str_contains($o, 'USB_1 written'), 'a write to the USB disk is red', $o); $drop();
    $fresh(); room(ENTER); $f = glob(sb('/store/*/copy'))[0]; file_put_contents(sb('/mnt/disk1/.uso-dead/park/photos/p'), 'q'); [$c, $o] = room(['leave']); ok($c === 3 && str_contains($o, 'disk1/photos') && sb_load()['docker'] === false, 'data changed in the park: red, and Docker stays off', $o); $drop();
    // the copy of the script on the flash is enough
    $b = $fresh(); room(ENTER); live_in_room(); reboot(); [$c, $o] = room(['leave'], [], sb('/boot/config/plugins/uso-dead/dead-room.php')); $d = differ($b, world()); ok($c === 0 && $d === '', 'the copy on the flash puts everything back', "$d\n$o"); $drop();
    echo "guards and foreign things done\n";
}
// 5b. the hands of the person in the room: slips the terminal refuses, and what it must not refuse
if ($want('held')) {
    foreach ([
        'rm -rf /mnt/cache/.uso-dead', 'ls /boot/config/plugins/uso-dead', 'zfs destroy -r cache/uso-dead-park', 'cat /tmp/uso-dead-new/tree/x', 'rm -rf /mnt/cache', 'rm -rf /mnt/cache/*', 'rm -rf /mnt/user/', 'rm -rf /', 'cd /x; rm -r /mnt/disk1 ;ls',
        'rm -rf /boot/config/plugins/*', 'chown -R nobody:users /mnt/user', 'mv /mnt/cache /mnt/x', 'find /mnt/user -name x -delete', 'reboot', 'sleep 1; poweroff', '/sbin/reboot', 'zpool destroy cache', 'dd if=/dev/zero of=/dev/sde', 'mkfs.ext4 /x', 'emcmd cmdStop=Stop', 'ssh root@other ls', 'iptables -F',
    ] as $x) { [$c, $o] = run_real(['bash', __DIR__ . '/dead-hands.sh', 'may', $x]); ok($c === 2 && str_contains($o, 'NOT DONE'), "the terminal refuses: $x (exit $c)", $o); }
    foreach ([
        'ls -la /mnt/user', 'mv /mnt/user/UnraidSecretaryOffice/restore/kopia/backup /mnt/user/UnraidSecretaryOffice/backup', 'rm -rf /mnt/user/appdata/uso-dead-db', 'chown -R 999:999 /mnt/user/appdata/uso-dead-db/data', 'cp -a /mnt/user/a/uso-dead-db /mnt/user/appdata/', 'mv /mnt/cache/appdata/x /mnt/cache/appdata/uso-dead-db',
        'find /mnt/user -name dead', 'docker exec uso-dead-db mariadb --version', 'zfs list', 'docker logs uso-dead-db', 'rsync -a /mnt/user/x/ /mnt/user/appdata/uso-dead-db/', 'cat /boot/config/docker.cfg', 'chown --reference=/mnt/user/appdata /mnt/user/appdata/uso-dead-db',
    ] as $x) { [$c, $o] = run_real(['bash', __DIR__ . '/dead-hands.sh', 'may', $x]); ok($c === 0, "the terminal does: $x (exit $c)", $o); }
    foreach (['dead.sh', 'dead-hands.sh', 'dead-owner.sh', 'dead-new.sh', 'dead-old.sh'] as $f) { [$c, $o] = run_real(['bash', '-n', __DIR__ . "/$f"]); ok($c === 0, "$f is a whole script", $o); }
    echo "the person's hands done\n";
}
/** The words of this tree, as dead.sh keeps them for the comparison */
function tree_texts(): array { static $t = null; $j = static fn(string $f): array => json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/public/$f"), true); return $t ??= ['office' => $j('lang/en.json'), 'restore' => $j('desks/restore/lang/en.json'), 'backup' => $j('desks/backup/lang/en.json')]; }
/**
 * Mr. Restori's real pages (tests/newserver.js: this tree's own desk.js and words) as dead.sh draws them, written to the folder of an offer. $x: leg, apps, vms
 * (what he lists), shares (name => how the old server kept it), vm_offsite (the VMs his state knows to have a copy outside: `taken` on their folders; the list vm_kopia only where «main» was on), mute: no word of where data lies
 */
function draw_pages(string $to, array $x): void
{
    $x += ['leg' => 's3', 'shares' => ['appdata' => 'kopia', 'domains' => 'snapshot', 'UnraidSecretaryOffice' => 'kopia'], 'vm_offsite' => $x['vms'], 'mute' => false, 'shown' => null]; $usb = $x['leg'] !== 's3'; $mode = substr($x['leg'], 4);
    $folder = static fn(string $s, string $n, string $k): array => ['path' => "/mnt/user/$s/$n", 'share' => $s, 'whole' => false, 'exists' => false, 'asleep' => false, 'places' => [], 'snaps' => 0, 'containers' => [$n], 'protection' => null, 'protection_note' => null, 'offsite' => $usb || $x['mute'] ? [] : [['source' => ".$k/$n", 'path' => "$s/$n", 'to' => "$s/$n"]], 'usb' => null, 'taken' => $k !== 'vms' || in_array($n, $x['vm_offsite'], true)];
    $base = ['time' => 1, 'host' => 'NewBox', 'engine' => ['found' => true, 'settings' => false, 'kopia' => false, 'mount_root' => '/mnt/addons/UnraidSecretaryOffice/snapshots'], 'place' => ['share' => '', 'base' => null, 'asleep' => false, 'found' => false, 'from' => 'settings'], 'unseen' => [], 'docker' => 'up',
        'kopia' => ['enabled' => false, 'container' => null, 'running' => false, 'root' => null, 'restore' => null], 'shares' => [], 'shares_back' => [], 'apps' => [], 'vms' => [], 'restores' => [], 'kept' => [], 'partners' => [], 'server' => null, 'flash' => null, 'flash_backup' => ['mode' => 'off', 'boot' => null],
        'run_time' => null, 'vm_service' => true, 'compose_root' => '/boot/config/plugins/compose.manager/projects', 'offsite' => ['from' => null, 'enabled' => false, 'client' => null, 'root' => null, 'repo' => null, 'container' => null, 'running' => false, 'maps' => [], 'shares' => [], 'flash' => null,
        'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => null, 'last' => null, 'split' => false, 'parts' => []]], 'targets' => ['rows' => [], 'found' => [], 'unknown' => 0, 'plugged' => [], 'looked' => null, 'kopia' => null]];
    $kopia = static fn(bool $map, bool $out): array => ['container' => 'kopia', 'running' => true, 'docker' => 'up', 'mapping' => $map ? ['slave' => true, 'ok' => true] : null, 'restore' => $out, 'want' => ['host' => '/mnt/addons/UnraidSecretaryOffice/targets', 'target' => '/uso-targets']];
    $found = ['fs_uuid' => '0d15c000-0000-4000-8000-000000000001', 'label' => 'USO-0d15', 'model' => 'Disk', 'size' => 4, 'id' => '0a1b2c3d', 'mode' => $mode, 'server_name' => 'Tower', 'created' => '', 'whose' => 'other_server'];
    $row = ['key' => 'ro-0a1b2c3d', 'id' => '0a1b2c3d', 'name' => 'USO-0d15', 'kind' => 'usb', 'mode' => $mode, 'own' => false, 'ok' => true, 'present' => true, 'asleep' => false, 'server' => 'Tower', 'connected' => 5, 'last' => null, 'newest' => null, 'label' => 'USO-0d15', 'fs_uuid' => $found['fs_uuid'], 'reading' => false, 'list' => null];
    $tg = static fn(array $t): array => ['targets' => $t + $base['targets']]; $k = $mode === 'kopia';
    $end = array_replace($base, ['place' => ['share' => 'UnraidSecretaryOffice', 'base' => '/mnt/user/UnraidSecretaryOffice/backup', 'asleep' => false, 'found' => true, 'from' => 'packages'], 'run_time' => 5, 'server' => ['set' => ['host' => 'Tower', 'place' => 'UnraidSecretaryOffice', 'kopia' => !$usb, 'vm_partner' => [], 'vm_kopia' => $usb ? [] : $x['vm_offsite'],
            'shares' => array_map(static fn(string $n): array => ['name' => $n, 'mode' => $x['shares'][$n], 'partner' => false], array_keys($x['shares'])), 'targets' => $usb ? [['name' => 'USO-0d15', 'level' => 'usb', 'mode' => $mode]] : []]],
        'apps' => array_map(static fn(string $n): array => ['id' => $n, 'name' => $n, 'containers' => [], 'templates' => [], 'compose' => null, 'dumps' => [], 'sqlite' => [], 'files' => [], 'nextcloud' => [], 'needs' => [], 'kopia' => [], 'shares' => [], 'at_partner' => [], 'versions' => [], 'folders' => [$folder('appdata', $n, 'apps')]], $x['apps']),
        'vms' => array_map(static fn(string $n): array => ['id' => $n, 'name' => $n, 'uuid' => 'u', 'disks' => [], 'nvram' => [], 'kopia' => [], 'at_partner' => [], 'versions' => [], 'folders' => [$folder('domains', $n, 'vms')]], $x['vms']),
        'offsite' => ['from' => 'settings', 'enabled' => !$usb, 'client' => 'root@kopia', 'root' => '/uso', 'container' => 'kopia', 'shares' => array_map(static fn(string $n): array => ['name' => $n, 'primary' => 'cache', 'secondary' => null], array_keys($x['shares'])),
            'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => $usb ? 'off' : 'ok', 'last' => $usb ? null : 5, 'split' => false, 'parts' => []]] + $base['offsite']], $usb ? $tg(['rows' => [$row], 'kopia' => $k ? $kopia(true, true) : null]) : []);
    if ($usb) { $end['place']['target'] = ['id' => 'ro-0a1b2c3d', 'name' => 'USO-0d15', 'time' => 5, 'from' => "$mode@0a1b2c3d"]; }
    $states = ['' => $end];
    if ($usb) {
        $states += ['-1' => array_replace($base, $tg(['found' => [$found], 'kopia' => $k ? $kopia(false, false) : null])), '-2' => array_replace($base, $tg(['found' => [$found], 'kopia' => $k ? $kopia(true, false) : null])), '-3' => array_replace($base, $tg(['rows' => [$row], 'kopia' => $k ? $kopia(true, true) : null])),
            'old' => array_replace($base, ['engine' => ['found' => true, 'settings' => true, 'kopia' => false]], $tg(['rows' => [['own' => true, 'key' => '0a1b2c3d', 'last' => ['time' => 5]] + $row]]))];
    }
    $f = tempnam(sys_get_temp_dir(), 'dead-pages'); file_put_contents($f, json_encode(['states' => $states]));
    [, $o] = run_real(['node', dirname(__DIR__, 2) . '/tests/newserver.js', dirname(__DIR__, 2) . '/public', $f]); unlink($f); $o = json_decode($o, true)['states'] ?? exit("the pages were not drawn: $o\n");
    $put = static function (string $n, string $t) use ($to): void { file_put_contents("$to/page-$n.json", json_encode(['pages' => [['text' => str_repeat("The office\n", 30) . $t]]])); }; $l = static fn(array $x): string => implode("\n", $x);
    $put('move', $l($o['']['move'])); $put('apps', implode("\n", $x['shown'] ?? $x['apps'])); $put('vms', implode("\n", $x['vms'])); $put('apps-open', implode("\n", array_map($l, $o['']['apps'])));
    foreach ($usb ? ['-1', '-2', '-3'] : [] as $n) { $put("move$n", $l($o[$n]['move'])); $put("usb$n", $l($o[$n]['usb']['section'])); } if ($usb) { $put('old-move', $l($o['old']['move'])); }
    file_put_contents("$to/texts.json", json_encode(tree_texts()));
}
/** a text of Mr. Backupsy's, as his page says it */
function backup_says(string $k): string { $t = tree_texts()['backup'][$k]; return (string) preg_replace('/\{\w+\}/', '3', str_replace(['⟦', '⟧'], '', is_array($t) ? $t['other'] : $t)); }

// 6. the verdict (dead-compare.mjs), on invented claims and offers
if ($want('compare')) {
    $case = static function (array $x) use ($base): array {
        $d = "$base/compare"; run_real(['rm', '-rf', $d]); mkdir("$d/claim", 0755, true); mkdir("$d/offer");
        $says = backup_says('pk.found_new') . ' To Mr. Restori'; $bare = backup_says('notice.no_settings') . ' Set up…';
        $x += ['run' => ['app:db', 'vm:v', 'UnraidSecretaryOffice'], 'ini' => "[docker]\nskip = secret\n[app \"db\"]\nkopia = yes\n[vm \"v\"]\nkopia = yes\n[share \"UnraidSecretaryOffice\"]\nmode = kopia\n", 'own' => true,
            'sources' => ['/uso/.apps/db', '/uso/.vms/v', '/uso/UnraidSecretaryOffice'], 'apps' => ['db'], 'vms' => ['v'], 'shown' => null, 'packages' => ['apps', 'apps/db', 'vms', 'vms/v', 'server/run.json'], 'shares' => ['UnraidSecretaryOffice' => 'kopia', 'appdata' => 'kopia'], 'found' => true];
        $u = static fn(string $n, bool $own): array => ['id' => $n, 'name' => $n, 'kopia' => $own ? [['source' => ".x/$n", 'own' => true]] : []];
        $page = static fn(string $t): string => (string) json_encode(['pages' => [['text' => str_repeat("The office\n", 30) . $t]]]);
        draw_pages("$d/offer", ['vms' => $x['page_vms'] ?? $x['vms'], 'vm_offsite' => $x['vm_offsite'] ?? $x['page_vms'] ?? $x['vms']] + array_intersect_key($x, ['apps' => 1, 'shares' => 1, 'shown' => 1, 'mute' => 1]));
        file_put_contents("$d/claim/results.json", json_encode(['kopia' => array_fill_keys($x['run'], ['result' => 'ok', 'good' => 5]) + ['app:bad' => ['result' => 'failed', 'good' => 0]]]));
        file_put_contents("$d/claim/settings.ini", $x['ini']);
        file_put_contents("$d/claim/restore.json", json_encode(['apps' => [$u('db', $x['own'])], 'vms' => [$u('v', $x['own'])]]));
        file_put_contents("$d/claim/sources.json", json_encode(array_map(static fn(string $s): array => ['source' => "root@kopia:$s"], $x['sources'])));
        file_put_contents("$d/offer/restore.json", json_encode(['apps' => array_map(static fn(string $n): array => $u($n, false), $x['apps']), 'vms' => array_map(static fn(string $n): array => $u($n, false), $x['vms']), 'place' => ['share' => 'UnraidSecretaryOffice', 'found' => $x['found']]]));
        file_put_contents("$d/offer/place.txt", implode("\n", $x['packages']) . "\n");
        file_put_contents("$d/offer/hand.tsv", $x['hand'] ?? "move.s2_text\ta share\nkback.a\tKopia\n");
        file_put_contents("$d/offer/page-backup.json", $page(match ($x['backup'] ?? '') { 'bare' => $bare, 'late' => "$bare $says", default => "$says\n$bare" })); if ($x['edit'] ?? null) { $x['edit']("$d/offer"); }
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
        'the VM named as lost though a copy exists' => [['vms' => [], 'page_vms' => ['v'], 'vm_offsite' => []], 1, 'wrongly given up'],
        'offered and called lost' => [['vm_offsite' => []], 1, 'offered and called lost'],
        'the same with the switch off: a note' => [['vm_offsite' => [], 'args' => ['--lost', 'note']], 0, 'note: vm:v is offered'],
        'only the shares are called lost' => [['shares' => ['UnraidSecretaryOffice' => 'kopia', 'appdata' => 'snapshot', 'domains' => 'snapshot', 'media' => 'off']], 0, 'GREEN, OFFER ONLY'],
        'a name that only begins like it is not it' => [['vms' => ['v2']], 1, 'vm:v '],
        'in the state but not on the page' => [['shown' => ['Other']], 1, 'app:db'],
        'the run did not bring it offsite' => [['run' => ['vm:v', 'UnraidSecretaryOffice']], 1, 'contradicts itself'],
        'not in the repository' => [['sources' => ['/uso/.vms/v', '/uso/UnraidSecretaryOffice']], 1, 'contradicts itself'],
        'nothing claimed at all' => [['run' => [], 'ini' => '', 'own' => false, 'sources' => []], 1, 'proved nothing'],
        'an excluded app is offered' => [['apps' => ['db', 'secret']], 1, 'excluded on the old server'],
        'an app without a claim is a note' => [['apps' => ['db', 'kopia']], 0, 'without a claim'],
        'the place is not found' => [['found' => false], 1, 'share:UnraidSecretaryOffice'],
        'the data offsite: the page says where it comes back' => [[], 0, 'ob.where      not done: the data of db brought back'],
        'the data offsite: no page says it' => [['mute' => true], 1, 'the data of db brought back - BUT ON NO PAGE: nobody reads that text'],
        'a step by hand no text names' => [['hand' => "-\tsomething\n"], 1, 'RED: 1 step(s) by hand that no text of ours names'],
        'the same when it is only counted' => [['hand' => "-\tsomething\n", 'args' => ['--unnamed', 'count']], 0, '1 that no text'],
        'a step whose text stands on no page' => [['hand' => "tg.look\tlook for disks\n"], 1, 'tg.look       look for disks - BUT ON NO PAGE'],
        'a text the tree does not have: the test is too old' => [['hand' => "kg.of_yesterday\tx\n"], 2, 'NO VERDICT: the tree has no text kg.of_yesterday'],
        'a page without its steps: the test is too old' => [['edit' => static function (string $o): void { $f = "$o/page-move.json"; file_put_contents($f, str_replace('5. Bring', '5. Fetch', (string) file_get_contents($f))); }], 2, 'does not have its seven steps'],
        "Mr. Backupsy's page only says «Set up…»" => [['backup' => 'bare'], 1, "RED: Mr. Backupsy's page on the new server does not say that packages were found"],
        '… says it, but after «Set up…»' => [['backup' => 'late'], 1, 'says «Set up…» before'],
        '… says it, and a claim is silent too' => [['apps' => []], 1, "page: Mr. Backupsy's says"],
        '… no package came: nothing to say there' => [['apps' => [], 'vms' => [], 'packages' => ['x'], 'backup' => 'bare'], 1, "copy of its place): app:db, vm:v\nRED: 2 of 3"],
        "nobody drew Mr. Backupsy's page" => [['without' => 'offer/page-backup.json'], 2, 'NO VERDICT'],
        'no page' => [['without' => 'offer/page-move.json'], 2, 'NO VERDICT'],
        'no results' => [['without' => 'claim/results.json'], 2, 'NO VERDICT'],
    ] as $t => [$x, $code, $text]) { [$c, $o] = $case($x); ok($c === $code && str_contains($o, $text), "compare, $t (exit $c)", $o); }
    echo "the verdict done\n";
}
// 7. the set, played from its making to the verdict (dead-played.php): the real scripts of both servers run here, with a Docker, a
//    Kopia and a Mr. Restori of their own. Everything good is green; each fault by itself is red or no verdict, and says why
if ($want('set')) {
    $R = "$base/set"; $secrets = ['rpw-' . bin2hex(random_bytes(12)), 'USODEADX', 'sec-' . bin2hex(random_bytes(12))]; $H = "$R/tmp/uso-dead-new"; $apps = ['uso-dead-web', 'uso-dead-db', 'uso-dead-pg', 'uso-dead-nodump', 'uso-dead-stack'];
    $leg = 's3'; $ST = '2026-01-01_0300'; $disk = ['name' => 'sdx', 'serial' => 'DEAD-0001', 'tran' => 'usb'];
    $sh = static function (string $script, array $args, string $in = '', string $fault = '') use ($R, &$leg): array {
        $h = proc_open(['/bin/bash', $script, ...$args], [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $p, '/', ['DP_ROOT' => $R, 'DP_FAULT' => $fault, 'USO_DEAD_LEG' => $leg, 'PATH' => getenv('PATH'), 'HOME' => '/tmp', 'LC_ALL' => 'en_US.UTF-8']);
        fwrite($p[0], $in); fclose($p[0]); $o = (string) stream_get_contents($p[1]); return [proc_close($h), $o];
    };
    $put = static function (string $f, string $t): void { if (!is_dir(dirname($f))) { mkdir(dirname($f), 0755, true); } file_put_contents($f, $t); };
    $cp = static function (string $from, string $to): void { if (!is_dir(dirname($to))) { mkdir(dirname($to), 0755, true); } run_real(['cp', '-Rp', $from, $to]); };
    $js = static fn(string $f): array => json_decode((string) file_get_contents($f), true);
    // a server, its scripts with every path below $R
    $lay = static function () use ($R, $put, $js, $disk): void {
        foreach (['mnt/cache/appdata', 'mnt/cache/domains', 'mnt/cache/UnraidSecretaryOffice', 'boot/config/plugins/dockerMan/templates-user', 'bin', 'tmp'] as $d) { @mkdir("$R/$d", 0755, true); }
        @symlink('cache', "$R/mnt/user"); $put("$R/boot/config/plugins/uso-dead/entered.mark", '1'); $put("$R/boot/config/plugins/" . PL . '/' . PL . '.cfg', "DATA_DIR=\"$R/mnt/cache/office/data\"\n"); @mkdir("$R/mnt/cache/office/data", 0755, true); $put("$R/proc/mounts", "rootfs / rootfs rw 0 0\n"); $put("$R/disks.json", json_encode([$disk])); $put("$R/sys/block/sdx/device/vendor", "QEMU    \n"); $put("$R/sys/block/sdx/device/model", "QEMU HARDDISK   \n"); $put("$R/sys/block/sdx/size", (string) (40 * 2 ** 21)); @mkdir("$R/sys/block/sdx/holders"); $put("$R/var/local/emhttp/disks.ini", "[\"cache\"]\ndevice=\"sda\"\n"); $put("$R/proc/meminfo", "MemAvailable:    4000000 kB\n"); $put("$R/proc/sys/kernel/random/uuid", "1b4e28ba-2fa1-41d2-883f-0016d3cca427\n"); $put("$R/usr/share/qemu/ovmf-x64/OVMF_VARS-pure-efi-tpm.fd", 'NVRAM');
        $play = escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file= ' . escapeshellarg(__DIR__ . '/dead-played.php');          // Unraid's prepended file changes the folder
        foreach (['docker' => 'docker', 'curl' => 'curl', 'wget' => 'wget', 'find' => 'find', 'virsh' => 'virsh', 'lsblk' => 'lsblk', 'mount' => 'mount', 'umount' => 'umount', 'emcmd' => 'true', 'chown' => 'true', 'sleep' => 'true', 'sync' => 'true'] as $n => $w) { $put("$R/bin/$n", $w === 'true' ? "#!/bin/sh\nexit 0\n" : "#!/bin/sh\nexec $play $w \"\$@\"\n"); }
        $put("$R/bin/pidof", "#!/bin/sh\ngrep -q 'SERVICE=\"enable\"' $R/boot/config/domain.cfg\n"); $put("$R/bin/qemu-img", "#!/bin/sh\n[ \"\$1 \$2 \$3\" = 'convert -O raw' ] && exec cp \"\$4\" \"\$5\"; exit 1\n"); $put("$R/bin/timeout", "#!/bin/sh\nshift; exec \"\$@\"\n"); $put("$R/bin/zstd", "#!/bin/sh\ncase \$1 in -dcq) cat \"\$2\" ;; *) while [ \"\$1\" != -o ]; do shift; done; cat > \"\$2\" ;; esac\n");
        $put("$R/bin/chmod", "#!/bin/sh\ncase \$1 in --reference=*) exit 0 ;; esac; exec /bin/chmod \"\$@\"\n"); $put("$R/bin/php", '#!/bin/sh' . "\nshift; exec $play ask \"\$@\"\n");
        $put("$R/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container", "#!/bin/sh\nexec $play rebuild \"\$@\"\n");
        foreach ([...glob("$R/bin/*"), "$R/usr/local/emhttp/plugins/dynamix.docker.manager/scripts/rebuild_container"] as $f) { chmod($f, 0755); }
        foreach (['old' => 'dead-old.sh', 'tmp/uso-dead-new' => 'dead-new.sh'] as $d => $n) {
            $put("$R/$d/states-common.sh", ''); $put("$R/$d/states-shares.sh", "share_make() { mkdir -p \"$R/mnt/cache/\$1\"; }\n");            // Unraid's «Add Share»
            foreach ([$n, 'dead-probe.sh', 'dead-vm.sh', 'dead-disk.sh'] as $f) {
                $t = (string) file_get_contents(__DIR__ . "/$f");
                $t = preg_replace('~(?<![\w$}.:])/(mnt|boot|usr/local/emhttp|usr/share/qemu|etc/libvirt|proc|sys|var/run|var/local/emhttp|tmp/uso-dead-new|tmp/uso-dead-old|tmp/uso-dead-look)(?=[/\s"\']|$)~m', "$R/$1", $t);
                $t = preg_replace('~^PATH=.*$~m', "PATH=$R/bin:\$PATH", $t);
                $put("$R/$d/$f", $t);
            }
            $put("$R/$d/docker-compose", "#!/bin/sh\nexec $play compose \"\$@\"\n"); chmod("$R/$d/docker-compose", 0755);
        }
    };
    $img = ['alpine:latest', 'mariadb:11', 'ghcr.io/immich-app/postgres:14-vectorchord0.3.0-pgvectors0.2.0'];
    // the old server: the set is made, the claim and a repository as the tree under test should leave them
    $old = static function (int $shape, bool $vm = true) use ($R, $base, $lay, $sh, $put, $cp, $js, $img, $apps, $secrets, $ST, &$leg): void {
        $files = $leg === 'usb-files'; $usb = $leg !== 's3'; $xs = $files ? 1 : 0;
        run_real(['rm', '-rf', $R, "$base/claim"]); $lay(); $put("$R/docker.json", json_encode(['images' => $img, 'cts' => [], 'nets' => []])); $o = "$R/old/dead-old.sh"; $c = "$base/claim"; $A = "$R/mnt/cache/appdata";
        $put("$A/plex/big", 'x'); $put("$A/uso-dead-kopia/repository.config", 'keys'); $put("$R/mnt/cache/domains/uso-vm-plain/vdisk1.img", 'disk');
        [$e, $out] = $sh($o, ['self', (string) $shape, 'make_set', 'a-password-of-the-databases']); ok($e === 0, "the set is made (shape $shape, exit $e)", $out);
        // the VM with UEFI and TPM, when its disk was built once
        $put("$R/boot/config/domain.cfg", "SERVICE=\"enable\"\n"); $put("$R/tmp/uso-dead-old/x", ''); if ($vm) { $put("$R/mnt/cache/office/scenarios-cache/iso/alpine-dead.qcow2", 'DISK'); }
        [$e, $out] = $sh($o, ['self', (string) $shape, 'make_vm']); ok($e === 0 && str_contains($out, 'only offered') === !$vm, "the VM is made, or it is said that it isn't (exit $e)", $out); $V = $js("$R/docker.json")['vms']['uso-dead-vm'] ?? null;
        $d = $js("$R/docker.json"); ok(count($d['cts']) === 7 && !array_filter($d['cts'], static fn(array $x): bool => !$x['running']) && $d['nets'] === ['uso-dead-lan'], 'five apps and the two services of the stack run', json_encode(array_keys($d['cts'])));
        ok(count(array_filter($d['cts']['uso-dead-front']['labels'], static fn(string $l): bool => (bool) preg_match('~^com\.docker\.compose\.(project=uso-dead-stack|service=front|project\.config_files=.*/appdata/uso-dead-stack/compose\.yaml|project\.working_dir=.*/appdata/uso-dead-stack)$~', $l))) === 4, "the stack's containers carry compose's labels");
        foreach (glob("$R/boot/config/plugins/dockerMan/templates-user/*.xml") as $f) { [$e, $out] = run_real(['xmllint', '--noout', $f]); ok($e === 0, basename($f) . ' is XML', $out); }
        [$e, $out] = $sh($o, ['self', (string) $shape, 'expect']); $put("$c/expect.json", $out); $x = json_decode($out, true); ok($e === 0 && is_array($x) && count($x['units']) === ($vm ? 6 : 5) + $xs && count($x['units']['share:uso-dead-share']['files'] ?? []) === 5 * $xs && ($x['units']['app:uso-dead-db']['bases'] ?? null) === ['dead' => 1000, 'more' => 200], 'what is expected is written down', $out);
        ok(strlen($x['units']['app:uso-dead-web']['page'] ?? '') === 32 && strlen($x['units']['app:uso-dead-stack']['page'] ?? '') === 65 && count($x['units']['app:uso-dead-stack']['config'] ?? []) === 2 && count($x['units']['app:uso-dead-web']['files'] ?? []) === 5, 'with each word, the compose file, the .env and the files', $out);
        // what its run warned of: the rule with the pool's name (shape 3) keeps nothing at home
        $put("$c/status.json", json_encode(['warning_items' => $shape === 3 ? [['code' => 'rule_names_base', 'params' => ['name' => 'uso-dead-nodump', 'rule' => (string) ($x['rule'] ?? ''), 'base' => 'cache']]] : []]));
        ok(count($x['said'] ?? []) === ($shape === 3 ? 1 : 0) && count(preg_grep('/dumps the user keeps at home/', array_column($x['away'] ?? [], 'what'))) === ($shape === 3 ? 0 : 1), 'the dumps are to stay at home, or the run is to have warned', $out);
        // what the setup is told
        $plan = ['containers' => array_map(static fn(string $n): array => ['name' => $n], [...array_keys($d['cts']), 'uso-dead-kopia', 'plex', 'immich_postgres']), 'vms' => [['name' => 'uso-vm-plain'], ['name' => 'uso-vm-agent'], ...($vm ? [['name' => 'uso-dead-vm']] : [])],
            'P' => ['share|appdata|mode' => 'kopia', 'share|appdata|kopia_ignore' => ['/x/'], 'share|media|mode' => 'kopia', 'app|plex|kopia' => 'yes', 'dump|immich_postgres|type' => 'postgres', 'general|server' => 'Old']];
        [, $others] = $sh($o, ['self', (string) $shape, 'others']); [$e, $out] = $sh($o, ['self', (string) $shape, 'decisions', rtrim($others)], json_encode($plan)); $D = json_decode($out, true) ?: [];
        ok($e === 0 && $D['share|appdata|kopia_ignore'] === ['/plex/', '/uso-dead-off/', '/uso-dead-kopia/'] && $D['share|media|mode'] === 'off' && $D['kopia|enabled'] === ($usb ? 'no' : 'yes') && ($D['share|uso-dead-share|mode'] ?? '') === ($files ? 'kopia' : '') && $D['docker|skip'] === ['uso-dead-off', 'plex', 'immich_postgres'] && !isset($D['app|plex|kopia']) && !isset($D['dump|immich_postgres|type'])
            && $D['vm|uso-vm-agent|mode'] === 'off' && count(preg_grep('/^vm\|.*\|kopia$/', array_keys($D))) === ($vm ? 2 : 1) && count(preg_grep('/^app\|.*\|kopia$/', array_keys($D))) === 3 + $xs && $D['dump|uso-dead-nodump|type'] === 'postgres' && count($D['app|uso-dead-nodump|kopia_ignore']) === 1 && $D['app|uso-dead-db|kopia_ignore'] === ['/appdata/uso-dead-db/cache/'], "only the set is decided to go offsite (shape $shape)", $out);
        $ini = []; foreach ($D as $k => $v) { $k = explode('|', $k); $ini[count($k) === 3 ? "[$k[0] \"$k[1]\"]" : "[$k[0]]"][] = [end($k), (array) $v]; }
        $t = ''; foreach ($ini as $sec => $l) { $t .= "$sec\n"; foreach ($l as [$k, $vs]) { foreach ($vs as $v) { $t .= "$k = $v\n"; } } } $put("$c/settings.ini", $t);
        // the packages, the claim, the repository
        foreach ($apps as $n) {
            $P = "$R/place/backup/apps/$n"; $put("$P/manifest.json", '{}'); @copy("$R/boot/config/plugins/dockerMan/templates-user/my-$n.xml", "$P/my-$n.xml");
            if ($n === 'uso-dead-stack') { foreach (['compose.yaml', '.env'] as $f) { $cp("$A/$n/$f", "$P/compose-files/$f"); } }
            foreach ($x['units']["app:$n"]['bases'] as $b => $k) { $put("$P/db/" . ($n === 'uso-dead-db' ? "mariadb_{$n}_$b" : "postgres_$n") . '.sql.gz', gzencode("INSERT INTO `t` VALUES\nUSODUMP " . json_encode(['base' => $b, 'rows' => $k]) . "\n")); }
        }
        $put("$R/place/backup/server/run.json", '{}'); $put("$R/place/backup/vms/uso-vm-plain/uso-vm-plain.xml", '<x/>');
        $own = ['uso-dead-web', 'uso-dead-db', 'uso-dead-nodump', ...($files ? ['uso-dead-stack'] : [])]; $src = [];
        if ($vm) {
            ok(is_array($V) && !$V['on'] && preg_match('/^52:54:00(:[0-9a-f]{2}){3}$/', $V['mac']) && ($x['units']['vm:uso-dead-vm']['values']['mac'] ?? '') === $V['mac'] && strlen($x['units']['vm:uso-dead-vm']['values']['tpm'] ?? '') === 32, 'the VM is off, with a MAC of its own, and its values are written down', json_encode($V)); $P = "$R/place/backup/vms/uso-dead-vm";
            $put("$P/uso-dead-vm.xml", "<domain><name>uso-dead-vm</name><uuid>$V[uuid]</uuid><os><nvram>$V[nvram]</nvram></os><devices><disk><source file='$V[disk]'/></disk><interface><mac address='$V[mac]'/></interface></devices></domain>"); $cp($V['nvram'], "$P/nvram/" . basename($V['nvram'])); $cp("$R/etc/libvirt/qemu/swtpm/tpm-states/$V[uuid]", "$P/tpm/$V[uuid]");
            $cp("$R/mnt/cache/domains/uso-dead-vm", "$R/repo/k-vmx/domains/uso-dead-vm"); $src['/uso/.vms/uso-dead-vm'] = 'k-vmx';
            [$e, $out] = run_real(['env', "DP_ROOT=$R", "PATH=$R/bin:" . getenv('PATH'), 'bash', "$R/old/dead-vm.sh", 'undo']); ok($e === 0 && !file_exists("$R/mnt/cache/domains/uso-dead-vm") && !isset($js("$R/docker.json")['vms']['uso-dead-vm']), 'the VM goes with its disk', $out);
            [$e, $out] = $sh("$R/old/dead-vm.sh", ['self', 'v', 'destroy', 'somebody']); ok($e === 2 && str_contains($out, 'refused: virsh destroy somebody'), 'virsh is refused for any other VM', $out); [$e, $out] = $sh("$R/old/dead-vm.sh", ['self', 'define', 'somebody', 'u', 'm', 'd', 'raw']); ok($e === 2, 'also its making', $out);
        }
        foreach ($own as $n) { $cp("$A/$n", "$R/repo/k-$n/appdata/$n"); $cp("$R/place/backup/apps/$n", "$R/repo/k-$n/UnraidSecretaryOffice/backup/apps/$n"); $cp("$R/place/backup/apps/$n", "$R/repo/k-$n/appdata/$n/.uso-backup"); $src["/uso/.apps/$n"] = "k-$n"; }
        foreach (['uso-dead-pg', 'uso-dead-stack'] as $n) { $cp("$A/$n", "$R/repo/k-appdata/$n"); } $src['/uso/appdata'] = 'k-appdata';
        $cp("$R/place/backup", "$R/repo/k-place/backup"); $src['/uso/UnraidSecretaryOffice'] = 'k-place'; $cp("$R/mnt/cache/domains/uso-vm-plain", "$R/repo/k-vm/domains/uso-vm-plain"); $src['/uso/.vms/uso-vm-plain'] = 'k-vm';
        run_real(['rm', '-rf', "$R/repo/k-uso-dead-db/appdata/uso-dead-db/cache"]);                                                         // the user's own rules
        $nd = $shape === 4 ? '' : '/db'; if ($shape !== 3) { run_real(['rm', '-rf', "$R/repo/k-place/backup/apps/uso-dead-nodump$nd", "$R/repo/k-uso-dead-nodump/UnraidSecretaryOffice/backup/apps/uso-dead-nodump$nd"]); } if ($shape === 1) { run_real(['rm', '-rf', "$R/repo/k-uso-dead-nodump/appdata/uso-dead-nodump/.uso-backup/db"]); }
        if ($usb) { $put("$R/disk.pw", $secrets[0]); $put("$R/disk/.uso-target.json", json_encode(['id' => '0a1b2c3d', 'fs_uuid' => '0d15c000-0000-4000-8000-000000000001', 'mode' => $files ? 'files' : 'kopia'])); }
        if ($usb && !$files) { foreach (['p0', 'p1', 'q0'] as $n) { $put("$R/disk/kopia/$n/blob.f", random_bytes(3000)); } }
        if ($files) {           // the same copies, as plain files: <server>/<kind>/<unit>/<state>/
            $T = "$R/disk/Tower"; $S = "$T/Shares"; $cp("$R/repo/k-place/backup", "$S/UnraidSecretaryOffice/$ST/backup"); $cp("$A/uso-dead-pg", "$S/appdata/$ST/uso-dead-pg"); $cp("$R/mnt/cache/uso-dead-share", "$S/uso-dead-share/$ST"); $cp("$R/repo/k-vm/domains/uso-vm-plain", "$T/VMs/uso-vm-plain/$ST/domains/uso-vm-plain"); $cp("$R/place/backup/vms/uso-vm-plain", "$T/VMs/uso-vm-plain/$ST/UnraidSecretaryOffice/backup/vms/uso-vm-plain");
            foreach ($own as $n) { $cp("$R/repo/k-$n/appdata/$n", "$T/Apps/$n/$ST/appdata/$n"); run_real(['rm', '-rf', "$T/Apps/$n/$ST/appdata/$n/.uso-backup"]); $cp("$R/repo/k-$n/UnraidSecretaryOffice", "$T/Apps/$n/$ST/UnraidSecretaryOffice"); }
            if ($vm) { $cp("$R/repo/k-vmx/domains/uso-dead-vm", "$T/VMs/uso-dead-vm/$ST/domains/uso-dead-vm"); $cp("$R/place/backup/vms/uso-dead-vm", "$T/VMs/uso-dead-vm/$ST/UnraidSecretaryOffice/backup/vms/uso-dead-vm"); }
            run_real(['rm', '-rf', "$R/repo"]);
        }
        $list = []; foreach ($src as $p => $id) { $list[] = ['source' => ['userName' => 'root', 'host' => 'kopia', 'path' => $p], 'id' => $id, 'startTime' => '2026-01-01T00:00:00Z']; }
        $put("$c/list.json", json_encode($list)); $put("$c/sources.json", json_encode(array_map(static fn(string $p): array => ['source' => "root@kopia:$p"], array_keys($src))));
        if ($usb) {             // what the run says of the disk, read by the script's own questions
            $w = "$R/tmp/uso-dead-old"; $n = array_merge(array_map(static fn(string $a): string => "app:$a", $own), ['vm:uso-vm-plain', ...($vm ? ['vm:uso-dead-vm'] : []), 'appdata', 'UnraidSecretaryOffice', ...($files ? ['uso-dead-share'] : [])]); $put("$w/target", "0a1b2c3d\n");
            $put("$w/state/status.json", json_encode(['targets' => [['id' => '0a1b2c3d', 'done' => array_map(static fn(string $a): array => ['name' => $a, 'ok' => true], $n)], ['id' => 'ffffffff', 'done' => [['name' => 'other', 'ok' => true]]]]]));
            $put("$w/state/target-0a1b2c3d/states.json", json_encode(['units' => array_map(static fn(string $a): array => ['kind' => str_contains($a, ':') ? strstr($a, ':', true) : 'share', 'name' => preg_replace('/^.*:/', '', $a), 'last' => ['result' => 'ok']], $n)]));
            [$e, $out] = $sh($o, ['self', (string) $shape, 'claim_disk', $c, "$w/state"]); $t = json_decode((string) @file_get_contents("$c/target.json"), true); ok($e === 0 && ($t['mode'] ?? '') === substr($leg, 4) && array_column($t['done'], 'name') === $n && !in_array(false, array_column($t['done'], 'ok'), true), 'what went to the disk is in the claim', $out . json_encode($t));
        }
        $put("$c/results.json", json_encode(['kopia' => array_fill_keys(['app:uso-dead-web', 'app:uso-dead-db', 'app:uso-dead-nodump', 'vm:uso-vm-plain', ...($vm ? ['vm:uso-dead-vm'] : []), 'appdata', 'UnraidSecretaryOffice'], ['result' => 'ok', 'good' => 1])]));
        $u = static fn(string $n, bool $o): array => ['id' => $n, 'name' => $n, 'kopia' => $o ? [['own' => true]] : []];
        $put("$c/restore.json", json_encode(['apps' => array_map(static fn(string $n): array => $u($n, in_array($n, $own, true)), $apps), 'vms' => array_map(static fn(string $n): array => $u($n, true), ['uso-vm-plain', ...($vm ? ['uso-dead-vm'] : [])])])); $put("$c/place.txt", implode("\n", array_map(static fn(string $n): string => "apps/$n", $apps)) . "\n");
        run_real(['rm', '-rf', "$R/mnt", "$R/boot", "$R/etc", "$R/place", "$R/docker.json"]);                                                         // it is dead
    };
    // the new server of a leg with the disk: $x as below, and 'disk' changes the disk before, 'touch' between the two looks at it, 'pages' what is known for the pages
    $driver = (string) file_get_contents(__DIR__ . '/dead.sh'); $part = static fn(string $f): string => preg_match("/^$f\\(\\) .*?^\\}$/ms", $driver, $m) ? $m[0] : exit("dead.sh has no $f()\n");
    $look = $part('disk_search') . "\n" . (preg_match('/^disk_read\(\) .*$/m', $driver, $m) ? $m[0] : exit("dead.sh has no disk_read()\n"));
    $new2 = static function (array $x, int $shape) use ($R, $base, $lay, $sh, $put, $js, $img, $apps, $secrets, $H, $look, &$leg): array {
        run_real(['rm', '-rf', $R]); run_real(['cp', '-Rp', "$base/set.old", $R]); $lay(); $f = $x['fault'] ?? ''; $n = "$H/dead-new.sh"; $k = "$H/dead-disk.sh"; $O = "$H/out"; $log = ''; $files = $leg === 'usb-files'; $kimg = 'ghcr.io/imagegenius/kopia:latest';
        $put("$R/docker.json", json_encode(['images' => $img, 'cts' => [], 'nets' => []])); $sh($n, ['self', 'images_set', "$H/set"]); $put("$R/docker.json", json_encode(['images' => $files ? [] : [$kimg], 'cts' => [], 'nets' => []])); $put("$H/list.json", (string) file_get_contents("$base/claim/list.json"));
        foreach (['disk' => "$R/disk", 'repo' => "$R/repo"] as $a => $d) { if (isset($x[$a])) { $x[$a]($d); } }
        $put("$R/boot/config/domain.cfg", "SERVICE=\"disable\"\n"); $put("$O/hand.tsv", "move.s2_text\ta share\nmove.s3_target_ask\tthe office\n"); mkdir("$R/run"); symlink($O, "$R/run/offer");
        $drive = static function (string $do) use ($R, $H, $sh, $put, $look, $secrets, $leg): array { $put("$R/drive.sh", "leg=$leg disk_serial=DEAD-0001 NEW=new ROOMDIR=$H; IFS= read -r rpw; on() { shift; bash -c \"\$*\"; }; disk_on() { shift; bash $H/dead-disk.sh \$*; }; PATH=$R/bin:\$PATH\n$look\n$do\n"); return $sh("$R/drive.sh", [], "$secrets[0]\n"); };
        [$e, $o] = $drive("disk_read $R/run before"); $log .= "before $e\n$o"; [$at, $o] = $sh($n, ['disk', '255.255.255.255'], ($x['pw'] ?? $secrets[0]) . "\n", $f); $log .= "disk $at\n$o";
        if ($at === 0) { foreach ([['data'], ['apps', "$H/set"], ['vm'], ['disk-off']] as $a) { [$e, $o] = $sh($n, $a, implode("\n", $secrets) . "\n", $f); $log .= "$a[0] $e\n$o"; } }
        $sh($n, ['down']); $d = $js("$R/docker.json"); ok(array_keys($d['cts']) === ($files ? [] : ['kopia']) && $d['nets'] === [], 'down takes the containers and the network away' . ($files ? ', and no Kopia was ever here' : ''), json_encode($d));
        if ($at !== 0) { return [$at, $log, $log]; }
        if (isset($x['touch'])) { $x['touch']("$R/disk"); }
        [$e, $o] = $drive("disk_read $R/run after && disk_search $R/run"); $log .= "after $e\n$o"; ok(!str_contains((string) file_get_contents("$R/proc/mounts"), '/dev/sdx') && !glob("$R/mnt/addons/uso-dead-disk") && !isset($js("$R/docker.json")['cts']['uso-dead-look']), 'nothing holds the disk any more');
        if (isset($x['facts'])) { $put("$O/facts.tsv", $x['facts']((string) file_get_contents("$O/facts.tsv"))); } foreach ($x['out'] ?? [] as $a => $c) { $put("$O/$a", $c((string) file_get_contents("$O/$a"))); }
        $r = $js("$O/restore.json"); draw_pages($O, ($x['pages'] ?? []) + ['leg' => $leg, 'apps' => array_column($r['apps'], 'name'), 'vms' => array_column($r['vms'], 'name'), 'shares' => ['appdata' => 'kopia', 'domains' => 'snapshot', 'UnraidSecretaryOffice' => 'kopia'] + ($files ? ['uso-dead-share' => 'kopia'] : [])]);
        $put("$O/page-backup.json", (string) json_encode(['pages' => [['text' => str_repeat("The office\n", 30) . backup_says('notice.no_settings') . "\n" . backup_says($x['backup_says'] ?? 'notice.other_server')]]])); foreach ($x['undrawn'] ?? [] as $a) { unlink("$O/page-$a.json"); }
        $all = ''; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($O, FilesystemIterator::SKIP_DOTS)) as $q) { $all .= file_get_contents((string) $q); } ok(!str_contains($all, $secrets[0]), 'no secret is in what is kept');
        [$e, $o] = run_real(['node', __DIR__ . '/dead-compare.mjs', '--leg', $leg, '--claim', "$base/claim", '--offer', $O, '--want', 'app:uso-dead-db,vm:uso-vm-plain']);
        return [$e, $o, $log];
    };
    // the new server: only the repository, the place and the images. $x: 'repo' changes the repository, 'fault' goes to the played programs, 'facts' and 'offer' change what was seen
    $new = static function (array $x, int $shape) use ($R, $base, $lay, $sh, $put, $cp, $js, $img, $apps, $secrets, $H): array {
        run_real(['rm', '-rf', $R]); run_real(['cp', '-Rp', "$base/set.old", $R]); $lay(); $put("$R/docker.json", json_encode(['images' => $img, 'cts' => [], 'nets' => []])); $f = $x['fault'] ?? ''; $n = "$H/dead-new.sh"; $log = '';
        if (isset($x['repo'])) { $x['repo']("$R/repo"); } if ($x['nocompose'] ?? false) { unlink("$H/docker-compose"); }
        [$e, $o] = $sh($n, ['self', 'images_set', "$H/set"]); ok($e === 0 && count($js("$R/docker.json")['images']) === 3, 'the images are kept and no name is left', $o);
        $put("$R/docker.json", json_encode(['images' => ['kopia'], 'cts' => ['kopia' => ['image' => 'kopia', 'running' => true, 'net' => 'bridge', 'env' => [], 'vols' => [], 'ports' => [], 'cmd' => []]], 'nets' => []]));
        $cp("$R/repo/k-place/backup", "$R/mnt/cache/UnraidSecretaryOffice/backup"); $put("$H/list.json", (string) file_get_contents("$base/claim/list.json")); $O = "$H/out"; $put("$O/hand.tsv", "move.s2_text\ta share\n");
        $there = array_values(array_filter($apps, static fn(string $a): bool => is_dir("$R/repo/k-place/backup/apps/$a"))); $ask = ['uso-dead-db' => ['mariadb_uso-dead-db_dead', 'mariadb_uso-dead-db_more'], 'uso-dead-pg' => ['postgres_uso-dead-pg'], 'uso-dead-nodump' => ['postgres_uso-dead-nodump']];
        $vms = array_values(array_filter(['uso-vm-plain', 'uso-dead-vm'], static fn(string $a): bool => is_dir("$R/repo/k-place/backup/vms/$a"))); $put("$R/boot/config/domain.cfg", "SERVICE=\"disable\"\n"); $put("$O/restore.json", json_encode(['apps' => array_map(static fn(string $a): array => ['id' => $a, 'name' => $a, 'dumps' => array_map(static fn(string $d): array => ['file' => "db/$d.sql.gz"], $ask[$a] ?? [])], $there), 'vms' => array_map(static fn(string $n): array => ['id' => $n, 'name' => $n], $vms), 'place' => ['share' => 'UnraidSecretaryOffice', 'found' => true]]));
        $put("$O/place.txt", implode("\n", ['apps', ...array_map(static fn(string $a): string => "vms/$a", $vms), ...array_map(static fn(string $a): string => "apps/$a", $there)]) . "\n"); draw_pages($O, ['apps' => $there, 'vms' => $vms]); $put("$O/page-backup.json", (string) json_encode(['pages' => [['text' => str_repeat("The office\n", 30) . backup_says('pk.found_new') . "\n" . backup_says('notice.no_settings')]]]));
        [$e, $o] = $sh($n, ['data'], implode("\n", $secrets) . "\n", $f); $log .= "data $e\n$o"; if (!($x['cut'] ?? false)) { [$e, $o] = $sh($n, ['apps', "$H/set"], '', $f); $log .= "apps $e\n$o"; [$e, $o] = $sh($n, ['vm'], '', $f); $log .= "vm $e\n$o"; }
        $sh($n, ['down']); $d = $js("$R/docker.json"); ok(array_keys($d['cts']) === ['kopia'] && $d['nets'] === [], 'down takes the containers and the network away', json_encode($d));
        if (isset($x['names'])) { $put("$O/repo-files.tsv", $x['names']((string) file_get_contents("$O/repo-files.tsv"))); }
        if (isset($x['facts'])) { $put("$O/facts.tsv", $x['facts']((string) file_get_contents("$O/facts.tsv"))); }
        $all = ''; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($O, FilesystemIterator::SKIP_DOTS)) as $q) { $all .= file_get_contents((string) $q); } ok(!str_contains($all, $secrets[0]) && !str_contains($all, $secrets[2]), 'no secret is in what is kept');
        [$e, $o] = run_real(['node', __DIR__ . '/dead-compare.mjs', '--claim', "$base/claim", '--offer', $O, '--want', 'app:uso-dead-db,vm:uso-vm-plain']);
        return [$e, $o, $log];
    };
    $pl = 'k-place/backup/apps'; $vx = 'k-place/backup/vms/uso-dead-vm'; $edit = static fn(string $f, callable $c): Closure => static function (string $r) use ($f, $c): void { $p = "$r/$f"; file_put_contents($p, $c((string) file_get_contents($p))); };
    $drop = static fn(string ...$f): Closure => static function (string $r) use ($f): void { foreach ($f as $x) { ok(file_exists("$r/$x"), "$x was there to be dropped"); run_real(['rm', '-rf', "$r/$x"]); } }; $add = static fn(string $f, string $t = 'x'): Closure => static function (string $r) use ($f, $t, $put): void { $put("$r/$f", $t); };
    $cases = [
        'everything good' => [[], 0, 'GREEN: what the old office claimed is offered, the apps and the VM are back and run'],
        'the VM does not boot' => [['fault' => 'noboot'], 1, 'vm:uso-dead-vm               offsite     yes      no     ?     NO    RED  offered, but it does not run: it starts, but nothing answers inside'],
        'the VM without its disk' => [['repo' => $drop('k-vmx/domains')], 1, 'vm:uso-dead-vm: its data: ERROR unable to get filesystem entry for k-vmx/domains/uso-dead-vm: entry not found'],
        'the VM came back without its TPM' => [['repo' => $drop("$vx/tpm")], 1, 'offered, but it is not back: the value in its TPM is gone'],
        'the VM came back with a fresh NVRAM' => [['repo' => static function (string $r) use ($vx): void { $f = glob("$r/$vx/nvram/*")[0]; file_put_contents($f, 'NVRAM'); }], 1, 'its EFI variable (NVRAM) is gone'],
        'the VM came back with an older disk' => [['repo' => $edit('k-vmx/domains/uso-dead-vm/vdisk1.img', static fn(): string => 'DISK old')], 1, 'the file on its disk is another one'],
        'the VM came back with another MAC' => [['repo' => $edit("$vx/uso-dead-vm.xml", static fn(string $t): string => preg_replace('/52:54:00/', '52:54:01', $t))], 1, 'its MAC address is another one'],
        "the VM's package has no definition" => [['repo' => $drop("$vx/uso-dead-vm.xml")], 1, 'vm:uso-dead-vm: «Restore…» of the VM: blocked restore_file_gone'],
        'nobody asked the VM' => [['facts' => static fn(string $t): string => preg_replace('/^vm:uso-dead-vm\t.*\n/m', '', $t)], 2, 'vm:uso-dead-vm: nobody looked at «value:boot»'],
        'a database with one row too few' => [['fault' => 'row:uso-dead-db'], 1, 'app:uso-dead-db              offsite     yes      no     NO    yes   RED  offered, but it is not back: database dead from its folder: 999 of 1000 rows'],
        'the rows are all there with another content' => [['fault' => 'content:uso-dead-pg'], 1, '500 rows, but another content'],
        'the data folder has an empty database' => [['repo' => $edit('k-uso-dead-nodump/appdata/uso-dead-nodump/data/db.json', static fn(): string => '{"dead":null}')], 1, 'database dead from its folder: no such table'],
        'the dump has one row too few' => [['repo' => $edit("$pl/uso-dead-pg/db/postgres_uso-dead-pg.sql.gz", static fn(string $t): string => gzencode(str_replace('500', '499', gzdecode($t))))], 1, 'database dead from the dump: 499 of 500 rows'],
        'a dump is listed and not there' => [['repo' => $drop("$pl/uso-dead-pg/db/postgres_uso-dead-pg.sql.gz")], 1, '«Restore the database…» db/postgres_uso-dead-pg.sql.gz: blocked restore_file_gone'],
        'a dump into a database that is not there yet fails' => [['fault' => 'safety'], 1, '«Restore the database…» db/mariadb_uso-dead-db_more.sql.gz: failed dump dump_failed'],
        '… and counts like any other red' => [['fault' => 'safety'], 1, 'RED: 1 of 10 units'],
        '… what else is red in the same app is said too' => [['fault' => 'safety', 'repo' => $drop('k-uso-dead-db/appdata/uso-dead-db/notes/BEACON-db.txt')], 1, 'also: app:uso-dead-db: «Restore the database…» db/mariadb_uso-dead-db_more.sql.gz: failed dump dump_failed'],
        'the same database empty although its dump was played' => [['repo' => $edit("$pl/uso-dead-db/db/mariadb_uso-dead-db_more.sql.gz", static fn(string $t): string => gzencode(str_replace('200', '199', gzdecode($t))))], 1, "before he is set up (backup.pk.found_new)\nRED: 1 of 10 units"],
        'a web page without its token' => [['repo' => $edit('k-uso-dead-web/appdata/uso-dead-web/www/index.html', static fn(): string => "Welcome\n")], 1, 'offered, but it does not run: its page answers with the wrong word'],
        'a web page that does not answer' => [['repo' => $drop('k-uso-dead-web/appdata/uso-dead-web/www/page.sh')], 1, 'its page does not answer'],
        'an app is offered but does not run' => [['fault' => 'stops:uso-dead-pg'], 1, 'app:uso-dead-pg              with share  yes      no     NO    NO    RED  offered, but it does not run: its container: exited 1'],
        'its template is not in the package' => [['repo' => $drop("$pl/uso-dead-web/my-uso-dead-web.xml")], 1, 'app:uso-dead-web: «Restore…» of its template or compose files: blocked restore_config_none'],
        'its template came back changed' => [['repo' => $edit("$pl/uso-dead-web/my-uso-dead-web.xml", static fn(string $t): string => str_replace('Tools:', 'Other:', $t))], 1, 'template or compose files: 1 file not the same'],
        'its data is not in the repository' => [['repo' => $drop('k-uso-dead-web/appdata')], 1, 'its data: ERROR unable to get filesystem entry for k-uso-dead-web/appdata/uso-dead-web: entry not found'],
        'a file with a difficult name is missing' => [['repo' => $drop('k-uso-dead-web/appdata/uso-dead-web/www/Bilder für Oma')], 1, 'its files: 2 entries missing'],
        'a file came back with other rights' => [['repo' => static function (string $r): void { chmod("$r/k-appdata/uso-dead-pg/notes/BEACON-pg.txt", 0666); }], 1, 'its files: 1 entry not the same (BEACON-pg.txt)'],
        'docker compose says no' => [['fault' => 'compose'], 1, 'docker compose up: Error response from daemon: no room for it'],
        'the test has no docker compose in the room' => [['nocompose' => true], 2, 'nobody looked at'],
        'the stack without its .env' => [['repo' => $drop("$pl/uso-dead-stack/compose-files/.env")], 1, 'app:uso-dead-stack           with share  yes      no     NO    NO    RED  offered, but it does not run'],
        'the stack with another .env' => [['repo' => $edit("$pl/uso-dead-stack/compose-files/.env", static fn(): string => "DEAD_TOKEN=0\n")], 1, 'its page answers with the wrong word'],
        'the second service of the stack does not run' => [['fault' => 'stops:uso-dead-back'], 1, 'its containers: running / exited 1'],
        'the whole package is missing' => [['repo' => $drop("$pl/uso-dead-stack")], 1, 'reason: PACKAGE MISSING IN THE COPY (the old server left it out of the copy of its place): app:uso-dead-stack'],
        'an excluded file is in the repository' => [['repo' => $add('k-uso-dead-db/appdata/uso-dead-db/cache/CANARY-cache.txt')], 1, 'RED  offsite, and should not be: the cache the user leaves out of an app: 1 name (/uso/.apps/uso-dead-db: appdata/uso-dead-db/cache/CANARY-cache.txt)'],
        'the app that is switched off is in the repository' => [['repo' => $add('k-appdata/uso-dead-off/CANARY-off.txt')], 1, 'should not be: the folder of the app that is switched off'],
        'a share that is only local is in the repository' => [['repo' => $add('k-vm/domains/uso-dead-local/CANARY-local.txt')], 1, 'should not be: a folder of a share that is only backed up locally'],
        "the Kopia's own keys are in the repository" => [['repo' => $add('k-appdata/uso-dead-kopia/repository.config')], 1, 'with its keys'],
        'the dumps the user keeps at home are in the place' => [['repo' => $add("$pl/uso-dead-nodump/db/postgres_uso-dead-nodump.sql.gz", gzencode('x'))], 1, 'should not be: the dumps the user keeps at home'],
        '… and can be brought back' => [['repo' => $add("$pl/uso-dead-nodump/db/postgres_uso-dead-nodump.sql.gz", gzencode('x'))], 1, 'app:uso-dead-nodump          offsite     yes      no     NO    yes   RED  offered, but it is not back: the dump db/postgres_uso-dead-nodump.sql.gz, which the user keeps at home, can be brought back here'],
        'a secret in a file' => [['repo' => $add('k-appdata/uso-dead-pg/data/x', "a $secrets[0] b")], 1, 'should not be: the repository password: in 1 file'],
        'a secret in a packed file' => [['repo' => $add("$pl/uso-dead-pg/db/x.gz", gzencode("a $secrets[2] b"))], 1, "should not be: the storage's secret key: in 1 file"],
        'the search finds nothing: no verdict' => [['repo' => $drop('k-appdata/uso-dead-stack/data/BEACON-stack.txt', 'k-vm/domains/uso-vm-plain/vdisk1.img'), 'facts' => static fn(string $t): string => preg_replace('/^app:uso-dead-stack\tfile\t.*\n/m', '', $t)], 1, 'not known: the search of the repository is blind: uso-vm-plain/vdisk1.img'],
        'only the search is blind: no verdict' => [['repo' => $drop('k-vm/domains/uso-vm-plain/vdisk1.img')], 2, 'NO VERDICT: 1 thing(s)'],
        'one source was not searched at all' => [['names' => static fn(string $t): string => preg_replace('~^/uso/\.apps/uso-dead-nodump\t.*\n~m', '', $t)], 2, 'no name was seen in /uso/.apps/uso-dead-nodump'],
        'the search in packed files is blind' => [['facts' => static fn(string $t): string => preg_replace('/^(repo\tcontrol:dump\t).*$/m', '${1}0', $t)], 2, 'a word in a packed dump is there for sure'],
        'nobody looked for the password' => [['facts' => static fn(string $t): string => preg_replace('/^repo\tsecret:password\t.*\n/m', '', $t)], 2, 'nobody looked for the repository password'],
        'the test broke off before the apps' => [['cut' => true, 'facts' => static fn(string $t): string => $t], 2, 'not known: the set was not looked at to its end'],
        'the test broke off at its last step' => [['facts' => static fn(string $t): string => str_replace("repo\tend\tdone\n", '', $t)], 2, 'NO VERDICT'],
        'one look is missing' => [['facts' => static fn(string $t): string => preg_replace('/^app:uso-dead-pg\truns:folder\t.*\n/m', '', $t)], 2, 'nobody looked at «runs:folder»'],
        'the database was not empty before the dump' => [['facts' => static fn(string $t): string => preg_replace('/^(app:uso-dead-pg\trows:empty:dead\t).*$/m', '${1}500 x', $t)], 2, 'nothing is proved'],
    ];
    $only = getenv('SET_ONLY') ?: '';
    $old(2); run_real(['rm', '-rf', "$base/set.old"]); rename($R, "$base/set.old");
    foreach ($cases as $t => [$x, $code, $text]) { if ($only !== '' && !str_contains($t, $only)) { continue; } [$c, $o, $l] = $new($x, 2); ok($c === $code && str_contains($o, $text), "the set, $t (exit $c, expected $code: $text)", "$o\n$l"); if ($t === 'everything good') { $good = $o; } }
    if (isset($good)) {
        ok(str_contains($good, 'another copy of those dumps') && str_contains($good, 'after.tpl_add Docker → Add Container → template uso-dead-web') && str_contains($good, 'after.compose_up') && str_contains($good, 'after.vm_start VMs → uso-dead-vm → Start') && str_contains($good, 'errors.restore_vm_service_off Settings → VM Manager') && substr_count($good, 'ob.where ') === 7 && str_contains($good, 'its dialog says «blocked restore_file_gone»'), 'the good report names the steps by hand and what was seen', $good);
        if (getenv('SET_SHOW')) { echo $good; }
    }
    if ($only === '' || $only === 'fetch') {        // the binary: only the right one is taken, and nothing is left of another
        $sum = hash('sha256', 'the binary'); $g = "$base/fetch"; $put("$g/bin/curl", "#!/bin/sh\nfor u; do :; done\ncase \$u in *.sha256) cat $g/sum 2>/dev/null ;; *) while [ \"\$1\" != -o ]; do shift; done; cp $g/came \"\$2\" ;; esac\n"); chmod("$g/bin/curl", 0755);
        $put("$g/get.sh", preg_replace('/^SUM=.*$/m', "SUM=$sum", (string) file_get_contents(__DIR__ . '/dead-compose.sh')));
        foreach (['the right one' => [$sum, 'the binary', 0, 'checksum as published'], 'another file came' => [$sum, 'the binarz', 2, 'what came has the wrong checksum'], 'only a part came' => [$sum, 'the bin', 2, 'what came has the wrong checksum'],
            'another sum is published' => [hash('sha256', 'other'), 'the binary', 2, 'another one than this test knows'], 'no sum is published' => [null, 'the binary', 2, 'its published checksum did not come'], 'the file does not come' => [$sum, null, 2, 'it did not come']] as $t => [$p, $f, $code, $text]) {
            run_real(['rm', '-rf', "$g/to", "$g/sum", "$g/came"]); mkdir("$g/to"); if ($p !== null) { $put("$g/sum", "$p *docker-compose-linux-x86_64\n"); } if ($f !== null) { $put("$g/came", $f); }
            [$c, $o] = run_real(['env', "PATH=$g/bin:" . getenv('PATH'), 'bash', "$g/get.sh", "$g/to"]); $left = array_values(array_diff(scandir("$g/to"), ['.', '..']));
            ok($c === $code && str_contains($o, $text) && $left === ($code ? [] : ['docker-compose']), "docker compose, $t (exit $c)", $o . implode(' ', $left));
        }
    }
    if ($only === '') {
        foreach ([1 => false, 3 => true, 4 => true] as $shape => $second) {
            run_real(['rm', '-rf', $R, "$base/set.old"]); $old($shape, false); rename($R, "$base/set.old"); [$c, $o, $l] = $new([], $shape);
            ok($c === 0 && str_contains($o, 'GREEN, VM OFFER ONLY') && str_contains($o, "rule $shape: ") && str_contains($o, 'another copy of those dumps') === $second && str_contains($o, "left out by the user's own rule") === ($shape === 4), "the user's rule written in the way $shape (exit $c)", "$o\n$l");
            if ($shape === 3) { $put("$base/claim/status.json", '{"warning_items":[]}'); [$c, $o, $l] = $new([], 3); ok($c === 1 && str_contains($o, 'the run said nothing (no warning rule_names_base)'), "… and a run that did not warn of it is red (exit $c)", "$o\n$l"); }
        }
        [$c, $o, $l] = $new(['repo' => $add("$pl/uso-dead-nodump/my-uso-dead-nodump.xml")], 4); ok($c === 1 && str_contains($o, 'the user left its whole package out, offered'), "a package the user left out is offered (exit $c)", "$o\n$l");
        // the small set of «hold»
        run_real(['rm', '-rf', $R]); $lay(); $put("$R/docker.json", json_encode(['images' => $img, 'cts' => [], 'nets' => []])); $o = "$R/old/dead-old.sh";
        [$c, $l] = $sh($o, ['self', '0', 'make_set', 'pw']); $d = $js("$R/docker.json"); ok($c === 0 && array_keys($d['cts']) === ['uso-dead-db'] && $js("$R/mnt/cache/appdata/uso-dead-db/data/db.json") === ['dead' => 1000], 'the small set is one app with one database', $l . json_encode($d));
        [$c, $l] = $sh($o, ['self', '0', 'decisions', ''], json_encode(['containers' => [['name' => 'uso-dead-db'], ['name' => 'plex']], 'vms' => [['name' => 'uso-vm-plain']], 'P' => ['share|appdata|mode' => 'kopia']])); $D = json_decode($l, true) ?: [];
        ok($c === 0 && $D['share|appdata|mode'] === 'snapshot' && $D['docker|skip'] === ['plex'] && $D['app|uso-dead-db|kopia'] === 'yes' && !isset($D['app|uso-dead-db|kopia_ignore']) && !isset($D['share|appdata|kopia_ignore']), 'and decided as before', $l);
    }
    echo "the set done\n";
    // the two legs with the USB disk: the same set, the same comparison, and the disk itself
    $T = "Tower"; $gone = static fn(string $re): Closure => static fn(string $t): string => (string) preg_replace($re, '', $t);
    $legs = ['usb-kopia' => [
        'everything good' => [[], 0, 'nothing the user left out is on the disk, which is as it was'],
        'one app is not in the repository any more' => [['repo' => $drop('k-uso-dead-web/appdata')], 1, 'app:uso-dead-web: its data: blocked restore_path_gone'],
        'the VM without its disk' => [['repo' => $drop('k-vmx/domains')], 1, 'vm:uso-dead-vm: its data: blocked restore_path_gone'],
        'the wrong password' => [['pw' => str_repeat('0', 48)], 1, 'restore.target_connect: restore_target_password'],
        'an excluded file is in the repository' => [['repo' => $add('k-uso-dead-db/appdata/uso-dead-db/cache/CANARY-cache.txt')], 1, 'RED  on the disk, and should not be: the cache the user leaves out of an app: 1 name'],
        'the app that is switched off is in the repository' => [['repo' => $add('k-appdata/uso-dead-off/CANARY-off.txt')], 1, 'should not be: the folder of the app that is switched off'],
        'the password stands on the disk' => [['disk' => $add('kopia/note.txt', "x $secrets[0] x")], 1, 'should not be: the repository password, on the disk itself: in 1 file'],
        'the repository changed while it was read' => [['touch' => $add('kopia/q1/new.f')], 1, 'RED  it is not as it was: '],
        'the search of the repository is blind' => [['out' => ['repo-files.tsv' => $gone('~^/uso/\\.apps/uso-dead-nodump\\t.*\\n~m')]], 2, 'no name was seen in /uso/.apps/uso-dead-nodump'],
        'Mr. Backupsy does not send to Mr. Restori' => [['backup_says' => 'notice.no_settings'], 1, 'does not send to Mr. Restori for the backups of another server (backup.notice.other_server)'],
        'nobody reads about the second path' => [['undrawn' => ['usb-2']], 1, 'kr.none       Docker → kopia → Edit: a writable folder for restores - BUT ON NO PAGE'],
    ], 'usb-files' => [
        'everything good' => [[], 0, 'nothing the user left out is on the disk, which is as it was'],
        'the share is silently not on the disk' => [['disk' => $drop("$T/Shares/uso-dead-share")], 1, 'the old office contradicts itself: run yes, settings yes, disk no'],
        'the share came back without its folder' => [['disk' => $drop("$T/Shares/uso-dead-share/$ST/Fotos & Videos")], 1, 'offered, but it is not back: its files: 3 entries missing (Fotos & Videos)'],
        'the share came back with another file' => [['disk' => $add("$T/Shares/uso-dead-share/$ST/BEACON-share.txt", "uso-dead-other\n")], 1, 'its files: 1 entry not the same (BEACON-share.txt)'],
        'an app without its package' => [['disk' => $drop("$T/Apps/uso-dead-web/$ST/UnraidSecretaryOffice")], 1, 'app:uso-dead-web: its data: blocked restore_files_start_no_package'],
        'the app that only lies in the share appdata is gone' => [['disk' => $drop("$T/Shares/appdata/$ST/uso-dead-pg")], 1, 'offered, but it is not back: its data: blocked restore_path_gone'],
        'the VM without its disk' => [['disk' => $drop("$T/VMs/uso-dead-vm/$ST/domains")], 1, 'vm:uso-dead-vm'],
        'the VM does not boot' => [['fault' => 'noboot'], 1, 'it starts, but nothing answers inside'],
        'the disk was written to: a file more' => [['touch' => $add("$T/new.txt")], 1, "RED  it is not as it was: 1 entry new ($T/new.txt)"],
        'the disk was written to: one file has other content' => [['touch' => static function (string $d) use ($T, $ST): void { $f = "$d/$T/Shares/uso-dead-share/$ST/BEACON-share.txt"; $t = filemtime($f); file_put_contents($f, "uso-dead-beacom\n"); touch($f, $t); }], 1, 'it is not as it was: 1 entry changed'],
        'the disk was written to: only a time is another' => [['touch' => static function (string $d) use ($T, $ST): void { touch("$d/$T/Apps/uso-dead-web/$ST/appdata/uso-dead-web/www/index.html", 1700000000); }], 1, 'it is not as it was: 1 entry changed'],
        'the disk was written to: a file is gone' => [['touch' => $drop("$T/Shares/uso-dead-share/$ST/BEACON-share.txt")], 1, 'it is not as it was: 1 entry gone'],
        'the office mounted it to write' => [['fault' => 'rw'], 1, 'it was mounted rw'],
        'nobody saw how it was mounted' => [['facts' => $gone('/^disk\\tmounted\\t.*\\n/m')], 2, 'nobody saw the disk mounted by the office'],
        'the second list of the disk broke off' => [['out' => ['disk-after.tsv' => $gone('/^end\\t.*\\n/m')]], 2, 'disk-after.tsv: the list of the disk is not whole'],
        'an excluded file is on the disk' => [['disk' => $add("$T/Apps/uso-dead-db/$ST/appdata/uso-dead-db/cache/CANARY-cache.txt")], 1, 'RED  on the disk, and should not be: the cache the user leaves out of an app: 1 name (Apps/uso-dead-db: appdata/uso-dead-db/cache/CANARY-cache.txt)'],
        '… outside every unit' => [['disk' => $add("$T/.unfinished/CANARY-local.txt")], 1, 'should not be: a folder of a share that is only backed up locally'],
        'the dumps the user keeps at home are on the disk' => [['disk' => $add("$T/Shares/UnraidSecretaryOffice/$ST/backup/apps/uso-dead-nodump/db/postgres_uso-dead-nodump.sql.gz", gzencode('x'))], 1, 'should not be: the dumps the user keeps at home'],
        "another Kopia's password stands on the disk" => [['disk' => $add("$T/Shares/appdata/$ST/other/x.conf", "a $secrets[0] b")], 1, 'should not be: the repository password, on the disk itself: in 1 file'],
        '… as Kopia writes it down' => [['disk' => $add("$T/Shares/appdata/$ST/other/y.conf", base64_encode($secrets[0]))], 1, 'should not be: the repository password, on the disk itself: in 1 file'],
        '… in a packed file' => [['disk' => $add("$T/Shares/UnraidSecretaryOffice/$ST/backup/server/flash.gz", gzencode("a $secrets[0] b"))], 1, 'the repository password, on the disk itself: in 1 file'],
        'the search for the password is blind' => [['facts' => static fn(string $t): string => (string) preg_replace('/^(repo\\tcontrol:disk\\t).*$/m', '${1}0', $t)], 2, 'a word on the disk itself is there for sure and was not found'],
        'nobody looked for the password on it' => [['facts' => $gone('/^repo\\tsecret:disk\\t.*\\n/m')], 2, 'nobody looked for the repository password, on the disk itself'],
        'the page calls the VMs lost, though they are on the disk' => [['pages' => ['vm_offsite' => []]], 1, 'offered and called lost'],
        'the page does not say that the share must be made' => [['pages' => ['shares' => ['appdata' => 'kopia', 'UnraidSecretaryOffice' => 'kopia']]], 1, 'share:uso-dead-share'],
    ]];
    foreach ($legs as $leg => $cases) {
        if ($only !== '' && $only !== 'everything good' && $only !== 'usb') { continue; }
        run_real(['rm', '-rf', $R, "$base/set.old"]); $old(2); rename($R, "$base/set.old");
        foreach ($cases as $t => [$x, $code, $text]) {
            if ($only === 'everything good' && $t !== $only) { continue; }
            [$c, $o, $l] = $new2($x, 2); ok($c === $code && str_contains($o, $text), "$leg, $t (exit $c, expected $code: $text)", "$o\n$l"); if ($t !== 'everything good') { continue; }
            ok(substr_count($l, 'BUT ON NO PAGE') === 0 && !str_contains($o, 'no text of ours') && (bool) preg_match('/^the disk .*green, unchanged \\(\\d+ entries: .*\\), mounted read-only$/m', $o), "$leg: every step stands on a page, and the disk is as it was", $o); if (getenv('SET_SHOW')) { echo $o; }
            // may the disk be formatted? Only the right one: on USB, virtual, of its size, in use by nobody
            $g = "$H/dead-disk.sh"; $ask = static fn(string ...$a): array => $sh($g, $a); $was = fn(string $f): string => (string) file_get_contents("$R/$f");
            [$c, $l] = $ask('guard', 'DEAD-0001', '40'); ok($c === 0, 'the right disk may be formatted', $l);
            foreach (['another serial number' => [['guard', 'DEAD-0002', '40'], []], 'a real disk' => [[], ['sys/block/sdx/device/vendor' => "WDC\n"]], 'a real model' => [[], ['sys/block/sdx/device/model' => "My Book\n"]], 'another size' => [['guard', 'DEAD-0001', '100'], []], 'no size' => [[], ['sys/block/sdx/size' => "0\n"]],
                'not on USB' => [[], ['disks.json' => json_encode([['tran' => 'sata'] + $disk])]], 'two with that number' => [[], ['disks.json' => json_encode([$disk, ['name' => 'sdy'] + $disk])]], 'mounted' => [[], ['proc/mounts' => "/dev/sdx1 /mnt/x xfs rw 0 0\n"]], 'held by another device' => [[], ['sys/block/sdx/holders/dm-0' => '']],
                'in a pool' => [[], ['var/local/emhttp/disks.ini' => "[\"cache\"]\ndevice=\"sdx\"\n"]]] as $t => [$a, $change]) {
                $keep = []; foreach ($change as $f => $v) { $keep[$f] = is_file("$R/$f") ? $was($f) : null; $put("$R/$f", $v); } [$c, $l] = $ask(...($a ?: ['guard', 'DEAD-0001', '40'])); ok($c === 2 && str_contains($l, 'NO: '), "a disk is not formatted: $t (exit $c)", $l); foreach ($keep as $f => $v) { $v === null ? unlink("$R/$f") : $put("$R/$f", $v); }
            }
            foreach ([['wait', 'DEAD-0001', 'there', '3', 0], ['wait', 'DEAD-0001', 'gone', '3', 1], ['wait', 'DEAD-0002', 'there', '3', 1], ['wait', 'DEAD-0002', 'gone', '3', 0]] as $a) { $code = array_pop($a); [$c, $l] = $ask(...$a); ok($c === $code, implode(' ', $a) . " (exit $c)", $l); }
            $put("$R/proc/mounts", "/dev/sdx1 $R/mnt/held xfs rw 0 0\n"); [$c, $l] = $ask('list', 'DEAD-0001'); ok($c === 2 && str_contains($l, 'the office still holds it'), "a mounted disk is not listed (exit $c)", $l); [$c, $l] = $sh($g, ['close', 'DEAD-0001'], '', 'busy'); ok($c === 1 && str_contains($l, 'still mounted'), "a disk that stays busy is said (exit $c)", $l); [$c, $l] = $ask('close', 'DEAD-0001'); ok($c === 0 && $was('proc/mounts') === '', "and let go (exit $c)", $l);
        }
    }
    if ($only === '' || $only === 'usb-rules') { foreach (['usb-kopia', 'usb-files'] as $leg) { foreach ([1, 3, 4] as $shape) {       // a release takes the rule of the day
        run_real(['rm', '-rf', $R, "$base/set.old"]); $old($shape); rename($R, "$base/set.old"); [$c, $o, $l] = $new2([], $shape);
        ok($c === 0 && str_contains($o, "rule $shape: ") && str_contains($o, "left out by the user's own rule") === ($shape === 4) && str_contains($o, 'after.pick_folder ') === ($shape === 4 && $leg === 'usb-files') && !str_contains($o, 'no text of ours'), "$leg, the user's rule written in the way $shape (exit $c)", "$o\n$l");
        if ($shape === 4 && $leg === 'usb-files') { [$c, $o, $l] = $new2(['disk' => $drop("$T/Apps/uso-dead-nodump/$ST/appdata/uso-dead-nodump")], 4); ok($c === 1 && str_contains($o, 'RED  not back: its data: blocked restore_path_gone'), "… and its folder is not on the disk (exit $c)", "$o\n$l"); }
    } } }
    $leg = 's3'; echo "the legs with the disk done\n";
}
// 8. what a run leaves for the release step (result.tsv): the real dead.sh in a repository of its own, the servers played by an ssh that says
//    yes or no. Only a run that passed, undisturbed and to its end, is taken by tools/release-lib.sh rl_dead
if ($want('result')) {
    $R = "$base/result"; $put = static function (string $f, string $t, int $m = 0644): void { if (!is_dir(dirname($f))) { mkdir(dirname($f), 0755, true); } file_put_contents($f, $t); chmod($f, $m); };
    $sum = hash('sha256', 'the binary'); $put("$R/repo/tools/release-lib.sh", (string) file_get_contents(dirname(__DIR__) . '/release-lib.sh')); $put("$R/repo/agent/agent.php", 'x'); $put("$R/repo/docs/GUIDE.md", 'x');
    foreach ([...glob(__DIR__ . '/dead*'), __DIR__ . '/tower-lock.sh', __DIR__ . '/lib.sh', __DIR__ . '/states-common.sh', __DIR__ . '/states-shares.sh', __DIR__ . '/ask.php'] as $f) { $put("$R/repo/tools/scenarios/" . basename($f), preg_replace('/^SUM=.*$/m', "SUM=$sum", (string) file_get_contents($f))); }
    $put("$R/bin/curl", "#!/bin/sh\n[ \"\$PLAY\" = nocompose ] && exit 22\nfor u; do :; done\ncase \$u in *.sha256) echo $sum ;; *) while [ \"\$1\" != -o ]; do shift; done; printf 'the binary' > \"\$2\" ;; esac\n", 0755);
    $put("$R/bin/ssh", "#!/bin/sh\nfor c; do :; done\ncase \"\$PLAY \$c\" in away*) exit 255 ;; 'stays '*'dead-room.php leave'*) exit 1 ;; 'disturbed '*foreign*) echo 'a suite' ;; 'cut '*'dead-old.sh run'*) : > $R/there; exec /bin/sleep 60 ;; 'room '*'dead-room.php enter'*) exit 1 ;; esac\ncat > /dev/null < /dev/null; exit 0\n", 0755);
    $put("$R/bin/node", "#!/bin/sh\ncase \$1 in *dead-compare*) ;; *) exit 0 ;; esac\ncase \$PLAY in red) echo 'RED: 1 of 3 units'; exit 1 ;; open) echo 'NO VERDICT: 1 thing(s)'; exit 2 ;; *) echo 'GREEN: everything is back'; exit 0 ;; esac\n", 0755); $put("$R/bin/sleep", "#!/bin/sh\nexit 0\n", 0755);
    run_real(['bash', '-c', 'cd "$1" && git init -q && git add -A && git -c user.name=t -c user.email=t@t commit -q -m one', 'x', "$R/repo"]);
    $env = static fn(string $play): array => ['env', "PLAY=$play", "PATH=$R/bin:" . getenv('PATH'), "USO_DEAD_RUNS=$R/runs", "USO_TOWER_LOCK=$R/lock/tower.lock", "TMPDIR=$R/tmp"]; @mkdir("$R/tmp");
    $take = static function (string $legs = 's3') use ($R, $env): array { return run_real([...$env(''), 'bash', '-c', 'cd "$1" && . tools/release-lib.sh && rl_dead "$2" "$(rl_dead_hash . "$(rl_tree .)")" 1 one vm "$3"; e=$?; echo "$RL_DEAD_TAKEN $RL_DEAD"; exit $e', 'x', "$R/repo", "$R/runs", $legs]); };
    foreach (['' => [0, 'undisturbed', 'GREEN: everything is back', 0], 'disturbed' => [0, 'disturbed', 'GREEN: everything is back', 2], 'red' => [1, 'undisturbed', 'RED: 1 of 3 units', 2], 'open' => [2, 'undisturbed', 'NO VERDICT: 1 thing(s)', 2],
        'stays' => [3, 'undisturbed', 'a server is not back as before; the verdict was exit 0: GREEN: everything is back', 2], 'room' => [2, 'unknown', 'NOT RUN: the room was not entered (1)', 2], 'away' => [2, 'unknown', 'NOT RUN: uso-test not reachable', 2], 'nocompose' => [2, 'unknown', 'NOT RUN: no docker compose for the stack', 2], 'cut' => [137, 'unknown', 'not ended', 2]] as $play => [$code, $quiet, $what, $rel]) {
        run_real(['rm', '-rf', "$R/runs", "$R/there"]); $cmd = [...$env($play), 'bash', "$R/repo/tools/scenarios/dead.sh", 'all', 'HEAD', '3'];
        if ($play === 'cut') {          // killed hard in the middle: no trap runs
            $h = proc_open($cmd, [['file', '/dev/null', 'r'], ['file', "$R/out", 'w'], ['redirect', 1]], $p, '/'); $pid = proc_get_status($h)['pid'];
            for ($i = 0; $i < 600 && !file_exists("$R/there"); $i++) { usleep(100000); } posix_kill($pid, SIGKILL); proc_close($h); $c = 137; $o = (string) file_get_contents("$R/out");
        } else { [$c, $o] = run_real($cmd); }
        $f = glob("$R/runs/*/result.tsv"); $l = $f ? explode("\t", rtrim((string) file_get_contents($f[0]), "\n")) : [];
        ok($c === $code && count($l) === 7 && preg_match('/^[0-9a-f]{16}$/', $l[0]) && (int) $l[2] === ($play === 'cut' ? 2 : $code) && $l[4] === $quiet && $l[5] === '3' && $l[6] === $what, 'a run leaves its result: ' . ($play ?: 'good') . " (exit $c)", implode(' | ', $l) . "\n$o");
        [$e, $t] = $take(); ok($e === $rel && str_contains($t, $rel === 0 ? '1 rule 3: GREEN (' : '0 rule 3: '), '… and the release ' . ($rel === 0 ? 'takes it' : 'does not take it') . " (exit $e)", $t);
        if ($play === '') {
            $g = "$R/repo/agent/agent.php"; $put($g, 'y'); [$e] = $take(); ok($e === 2, 'not for other code'); $put($g, 'x'); $put("$R/repo/tools/scenarios/dead-probe.sh.x", 'y'); [$e] = $take(); ok($e === 2, 'not for another test'); unlink("$R/repo/tools/scenarios/dead-probe.sh.x");
            $put("$R/repo/docs/GUIDE.md", 'y'); [$e] = $take(); ok($e === 0, 'but with other docs'); $put("$R/repo/docs/GUIDE.md", 'x');
        }
        ok(!glob("$R/tmp/uso-dead-compose.*") || $play === 'cut', 'the binary is gone from the Mac');
    }
    // «leave --accept» reaches the room's own command (2.0.4: it was dropped on the way), a refused one ends at once; anything else is no call
    $put("$R/bin/ssh", "#!/bin/sh\nfor c; do :; done\necho \"\$c\" >> $R/calls\ncase \"\$PLAY \$c\" in 'refused '*'dead-room.php leave'*) exit 2 ;; esac\ncat > /dev/null < /dev/null; exit 0\n", 0755);
    foreach ([['', [], 0, 'leave;', 1], ['', ['--accept'], 0, 'leave --accept;', 1], ['refused', ['--accept'], 3, 'leave --accept;', 1], ['', ['--force'], 2, 'leave', 0]] as [$play, $how, $code, $text, $n]) {
        @unlink("$R/calls"); [$c, $o] = run_real([...$env($play), 'bash', "$R/repo/tools/scenarios/dead.sh", 'leave', ...$how]);
        $said = substr_count((string) @file_get_contents("$R/calls"), "dead-room.php $text"); ok($c === $code && $said === $n, 'dead.sh leave ' . implode(' ', $how) . " $play (exit $c, $said calls)", $o . (string) @file_get_contents("$R/calls"));
    }
    // the legs with the USB disk: where it is, is the file «where»; the command that moves it is a stand-in, each server sees it only when it is there
    $put("$R/bin/ssh", <<<SH
        #!/bin/sh
        while [ "\$1" = -o ]; do shift 2; done; h=\$1; shift; c="\$*"; w=\$(cat $R/where); here=no; case "\$h \$w" in 'uso-test old'|'uso-test4 new') here=yes ;; esac
        echo "\$h \$c" | head -1 | cut -c1-200 >> $R/calls
        case "\$c" in
            *'dead-disk.sh wait '*' there '*) [ \$here = yes ]; exit ;;
            *'dead-disk.sh wait '*' gone '*) [ \$here = no ]; exit ;;
            *'dead-old.sh check'*) case "\$c" in *USO_DEAD_LEG=usb-*USO_DEAD_SERIAL=DEAD-0001*USO_DEAD_GB=40*) ;; *) exit 9 ;; esac; [ "\$PLAY" = serial ] && { echo 'NO: no disk with the serial number'; exit 2; } ;;
            *'dead-disk.sh list'*) [ \$here = yes ] || exit 2; [ "\$PLAY" = unread ] && exit 2; printf '.uso-target.json\tf\nend\t1\n'; exit 0 ;;
            *'dead-disk.sh names'*) cat > /dev/null; printf '/uso/a\tb\n'; exit 0 ;;
            *'dead-disk.sh words'*) sed 's/\t.*/\t0/'; exit 0 ;;
            *usb.key*) echo 0a1b2c3d; exit 0 ;;
            *'dead-disk.sh close'*) [ "\$PLAY" = held ] && [ "\$h" = uso-test4 ] && exit 1 ;;
            *'dead-room.php enter'*) [ "\$PLAY" = room ] && exit 1 ;;
        esac
        cat > /dev/null < /dev/null; exit 0

        SH, 0755);
    $put("$R/move", <<<SH
        #!/bin/sh
        echo "move \$1" >> $R/calls
        case "\$PLAY \$1" in
            'fails new') exit 5 ;;
            'lost new') exit 0 ;;                                   # says it is done, and it is not there
            'hangs new') exec /bin/sleep 300 ;;
            'stuck away') [ "\$(cat $R/where)" = new ] && exit 1 ;;
            'stopped-old old'|'stopped-new new') kill -TERM \$PPID; /bin/sleep 1 ;;         # the person stops the run while the disk is on its way
        esac
        echo "\$1" > $R/where

        SH, 0755);
    $put("$R/conf", "ver=somebody-elses\ndead_usb_move=$R/move\ndead_usb_serial=DEAD-0001\n"); $put("$R/conf.none", "other=1\n"); $put("$R/conf.bad", "dead_usb_move=$R/nothing-there\ndead_usb_serial=DEAD-0001\n");
    $dead = static function (string $play, array $args, string $conf = 'conf') use ($R, $env, $put): array { $put("$R/calls", ''); [$c, $o] = run_real([...$env($play), "USO_RELEASE_CONF=$R/$conf", 'bash', "$R/repo/tools/scenarios/dead.sh", ...$args]); return [$c, $o, (string) file_get_contents("$R/calls")]; };
    $moves = static fn(string $l): string => implode(' ', preg_match_all('/^move (\w+)$/m', $l, $m) ? $m[1] : []);
    run_real(['rm', '-rf', "$R/runs"]);
    foreach (['usb-kopia', 'usb-files'] as $leg) {
        $put("$R/where", "away\n"); [$c, $o, $l] = $dead('', ['all', 'HEAD', '--leg', $leg, '3']); $f = glob("$R/runs/*-$leg/result.tsv"); $x = $f ? explode("\t", rtrim((string) file_get_contents($f[0]), "\n")) : [];
        ok($c === 0 && count($x) === 7 && $x[5] === $leg && $x[4] === 'undisturbed' && str_contains($o, "leg $leg, rule shape 3"), "$leg: a run leaves its result under its own name (exit $c)", implode(' | ', $x) . "\n$o");
        ok($moves($l) === 'old away new away' && trim((string) file_get_contents("$R/where")) === 'away', "$leg: the disk goes to the old server, away, to the new one, away", $l);
        $at = static fn(string $t, int $from = 0): int => ($i = strpos($l, $t, $from)) === false ? -1 : $i; $order = [$at('move old'), $at('dead-old.sh check'), $at('dead-old.sh run'), $at('dead-old.sh undo'), $at('move away'), $at('dead-room.php enter'), $at('dead-new.sh bare'), $at('move new'), $at('dead-disk.sh list'), $at('dead-new.sh office'), $at('dead-new.sh disk '), $at('dead-new.sh data'), $at('dead-new.sh apps'), $at('dead-new.sh vm'), $at('dead-new.sh disk-off'), $at('dead-disk.sh list', $at('dead-new.sh disk-off')), $at('dead-disk.sh words'), strrpos($l, 'move away'), $at('dead-room.php leave')];
        $sorted = $order; sort($sorted); ok($order === $sorted && $order[0] >= 0 && count(array_unique($order)) === count($order), "$leg: every step in its order: the room is entered and left without the disk", json_encode($order) . "\n$l");
        ok(!str_contains($l, 'undo-target') && !str_contains($l, 'dead-new.sh place') && preg_match('/enter .*--port 1$/m', $l) === 1 && substr_count($l, "USO_DEAD_LEG=$leg bash") === 8, "$leg: nothing of the storage, and no port open to the old server", $l);
        ok(!str_contains($o, 'DEAD-0001'), "$leg: the serial number is not in what is said", $o);
        [$e, $t] = $take('usb'); ok($e === 2 && str_contains($t, $leg === 'usb-kopia' ? 'usb-files: never run' : 'rule '), "… and the release still wants the others (exit $e)", $t);
    }
    $rows = glob("$R/runs/*/result.tsv"); ok(count($rows) === 2, 'each leg has a folder of its own');
    foreach (['serial' => [2, 'or the disk is not the right one', 'old away', false], 'fails' => [2, 'the USB disk did not arrive on uso-test4', 'old away new away', true], 'lost' => [2, 'the USB disk did not arrive on uso-test4', 'old away new away', true], 'hangs' => [2, 'did not arrive on uso-test4', 'old away new away', true],
        'unread' => [2, "the USB disk can't be read", 'old away new away', true], 'room' => [2, 'the room was not entered', 'old away away', true], 'stopped-old' => [2, '', 'old away', false], 'stopped-new' => [2, '', 'old away new away', true], 'stuck' => [3, 'THE USB DISK IS NOT AWAY', 'old away new away away', true], 'held' => [3, 'A SERVER IS NOT BACK AS BEFORE', 'old away new away away', true]] as $play => [$code, $text, $way, $room]) {
        run_real(['rm', '-rf', "$R/runs"]); $put("$R/where", "away\n"); [$c, $o, $l] = $dead($play, ['all', 'HEAD', '--leg', 'usb-files', '3']); $w = trim((string) file_get_contents("$R/where")); $last = strrpos($l, 'move away');
        ok($c === $code && ($text === '' || str_contains($o, $text)) && $moves($l) === $way, "the disk, $play (exit $c, moves: " . $moves($l) . ')', "$o\n$l");
        ok($w === ($play === 'stuck' ? 'new' : 'away') && str_contains($l, 'dead-room.php leave') === $room && (!$room || strrpos($l, 'dead-room.php leave') > strpos($l, 'dead-room.php enter')) && (!str_contains($l, 'dead-old.sh run') || str_contains($l, 'dead-old.sh undo')), "… both servers are put back, and the disk is $w", $l);
        $f = glob("$R/runs/*/result.tsv"); $x = explode("\t", (string) @file_get_contents($f[0] ?? '')); ok(($x[2] ?? '') === (string) $code && ($x[5] ?? '') === 'usb-files', '… and the result says so', implode(' | ', $x));
    }
    foreach (['conf.none' => 'needs dead_usb_move', 'conf.bad' => 'needs dead_usb_move', 'conf.not-there' => 'needs dead_usb_move'] as $conf => $text) { [$c, $o, $l] = $dead('', ['all', 'HEAD', '--leg', 'usb-kopia', '3'], $conf); ok($c === 2 && str_contains($o, $text) && $l === '', "nothing is touched when the settings don't name the disk ($conf, exit $c)", "$o\n$l"); }
    [$c, $o, $l] = $dead('', ['all', 'HEAD', '--leg', 'usb', '3']); ok($c === 2 && $l === '', "no such leg (exit $c)", $o);
    // cut off hard, the disk still on a server: «leave» takes it away first. Nowhere: it is not moved
    foreach (['new' => 'away', 'old' => 'away', 'away' => ''] as $w => $way) { $put("$R/where", "$w\n"); [$c, $o, $l] = $dead('', ['leave']); ok($c === 0 && $moves($l) === $way && trim((string) file_get_contents("$R/where")) === 'away' && ($way === '' || strpos($l, 'move away') < strpos($l, 'dead-room.php leave')), "leave, the disk is $w (exit $c)", "$o\n$l"); }
    echo "the result done\n";
}
printf("%d checks, %d failed\n", $checks, $fails);
exit($fails ? 1 : 0);
