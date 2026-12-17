<?php
// Docker, Unraid's «Apply», curl and Mr. Restori, played for the self-test of the set (dead-selftest.php, part «set»): the real
// dead-old.sh, dead-new.sh and dead-probe.sh run on any machine, below $DP_ROOT, with these in their PATH. Files are real, a database
// is a file db.json in its data folder that knows each base's rows, a container is a line in docker.json. Nothing here judges.
// The USB disk of the two legs with one is the folder disk/ (in mode kopia only its marker and blobs without meaning: the repository's
// content is repo/ as in the other leg); mounting copies it to the mount point and writes proc/mounts.
//   php dead-played.php docker|compose|curl|wget|rebuild|ask|find|virsh|lsblk|mount|umount|true <arguments>      DP_FAULT: what goes wrong
declare(strict_types=1);
$R = (string) getenv('DP_ROOT'); $F = (string) getenv('DP_FAULT'); $what = $argv[1]; $a = array_slice($argv, 2);
$file = "$R/docker.json"; $s = is_file($file) ? json_decode((string) file_get_contents($file), true) : ['images' => [], 'cts' => [], 'nets' => []];
$save = static function () use (&$s, $file): void { file_put_contents($file, json_encode($s, JSON_PRETTY_PRINT)); };
$die = static function (string $m, int $c = 1): never { fwrite(STDERR, "$m\n"); exit($c); };
/** where the container keeps its database on the host */
$data = static fn(array $c): string => $c['vols']['/var/lib/mysql'] ?? $c['vols']['/var/lib/postgresql/data'] ?? '';
$start = static function (string $n) use (&$s, $data, $F): void {
    $c = &$s['cts'][$n]; $d = $data($c); $c['running'] = true;
    if ($d !== '' && !is_file("$d/db.json")) { @mkdir($d, 0755, true); file_put_contents("$d/db.json", json_encode([$c['env']['MARIADB_DATABASE'] ?? $c['env']['POSTGRES_DB'] ?? 'x' => null])); }
    if ($F === "stops:$n") { $c['running'] = false; $c['exit'] = 1; }
};
$make = static function (string $n, array $c) use (&$s, $die): void {
    if (isset($s['cts'][$n])) { $die("the name $n is taken"); }
    if (!in_array($c['image'], $s['images'], true)) { $die("no image $c[image]: nothing is pulled here"); }
    $s['cts'][$n] = $c + ['running' => false, 'exit' => 0];
};
/** one answer of a container that listens with nc and runs a script for each request */
$page = static function (array $c) use ($R): string {
    if (($c['cmd'][0] ?? '') !== 'nc' || !$c['running']) { return ''; }
    $f = end($c['cmd']); $in = static function (string $t) use ($c): string { foreach ($c['vols'] as $k => $v) { $t = str_replace("$k/", "$v/", $t); } return $t; };
    $sh = @file_get_contents($in($f)); if ($sh === false) { return ''; }
    $h = proc_open(['sh', '-c', $in($sh)], [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $p, '/', $c['env'] + ['PATH' => getenv('PATH'), 'DP_ROOT' => $R, 'DP_FAULT' => getenv('DP_FAULT'), 'DP_NET' => $c['net']]);
    fwrite($p[0], "GET / HTTP/1.1\r\nHost: x\r\nUser-Agent: y\r\n\r\n"); $o = (string) stream_get_contents($p[1]); proc_close($h);
    return str_contains($o, "\r\n\r\n") ? explode("\r\n\r\n", $o, 2)[1] : '';
};
$rows = static function (int $n): string { $t = ''; for ($i = 1; $i <= $n; $i++) { $t .= hash('sha256', (string) $i); } return "$n " . md5($t); };

switch ($what) {
    case 'true': exit(0);
    case 'lsblk':       // the three questions of dead-disk.sh, answered from disks.json
        $dev = basename((string) end($a)); $col = (string) ($a[1] ?? '');
        foreach (json_decode((string) @file_get_contents("$R/disks.json"), true) ?: [] as $d) {
            if ($col === 'NAME,TYPE,SERIAL') { echo "$d[name] disk $d[serial]\n"; } elseif ($d['name'] !== $dev) { continue; }
            elseif ($col === 'TRAN') { echo "$d[tran]\n"; } elseif ($col === 'NAME,FSTYPE') { echo "/dev/$dev \n/dev/{$dev}1 xfs\n"; }
        }
        exit(0);
    case 'mount':       // «mount -t xfs -o ro,… <device> <folder>»: never anything but read-only
        [$at, $dev, $opt] = [array_pop($a), array_pop($a), explode(',', (string) array_pop($a))]; if (!in_array('ro', $opt, true) || !in_array('norecovery', $opt, true)) { $die('this would write to the disk'); }
        passthru('cp -Rp ' . escapeshellarg("$R/disk/.") . ' ' . escapeshellarg($at), $e); if ($e) { exit($e); }
        file_put_contents("$R/proc/mounts", "$dev $at xfs " . implode(',', $opt) . " 0 0\n", FILE_APPEND); exit(0);
    case 'umount':
        $f = "$R/proc/mounts"; $l = file($f) ?: []; $o = array_filter($l, static fn(string $x): bool => explode(' ', $x)[1] !== $a[0]); if (count($o) === count($l)) { $die("$a[0]: not mounted"); } if ($F === 'busy') { $die('target is busy'); }
        file_put_contents($f, implode('', $o)); if ($a[0] === "$R/mnt/addons/uso-dead-disk") { exec('find ' . escapeshellarg($a[0]) . ' -mindepth 1 -delete'); } exit(0);
    case 'find':        // the two forms with -printf; all others - and the list of the disk - are the real one's
        if (!in_array('-printf', $a, true) || str_contains(implode(' ', $a), '%T@')) { pcntl_exec('/usr/bin/find', $a); }
        $deep = ($k = array_search('-maxdepth', $a, true)) !== false ? (int) $a[$k + 1] : 99; $f = $a[array_search('-printf', $a, true) + 1]; $min = in_array('-mindepth', $a, true);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($a[0], FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST); $it->setMaxDepth($deep - 1);
        if (!$min) { echo "\n"; }
        foreach ($it as $x) { echo strtr($f, ['%P' => substr((string) $x, strlen($a[0]) + 1), '%y' => $x->isDir() ? 'd' : 'f', '%m' => sprintf('%o', $x->getPerms() & 07777), '%U:%G' => '99:100', '\t' => "\t", '\n' => "\n"]); }
        exit(0);
    case 'curl': case 'wget':
        $u = parse_url(end($a));
        foreach ($s['cts'] as $c) { if ($what === 'curl' ? isset($c['ports'][(string) $u['port']]) : ($c['net'] === getenv('DP_NET') && ($c['alias'] ?? '') === $u['host'])) { $o = $page($c); echo $o; exit($o === '' ? 7 : 0); } }
        exit(7);
    case 'rebuild':     // a user template becomes a container, as Unraid reads it
        $x = @simplexml_load_file("$R/boot/config/plugins/dockerMan/templates-user/my-$a[0].xml"); if (!$x) { $die('no template'); }
        $c = ['image' => (string) $x->Repository, 'net' => (string) $x->Network, 'env' => [], 'ports' => [], 'vols' => [], 'cmd' => array_values(array_filter(explode(' ', (string) $x->PostArgs)))];
        foreach ($x->Config as $o) { $v = (string) $o; $t = (string) $o['Target']; match ((string) $o['Type']) { 'Port' => $c['ports'][$v] = $t, 'Path' => $c['vols'][$t] = $v, 'Variable' => $c['env'][$t] = $v }; }
        foreach ($c['vols'] as $v) { @mkdir($v, 0755, true); }
        unset($s['cts'][$a[0]]); $make((string) $x->Name, $c); $save(); exit(0);
    case 'virsh':       // a VM: its disk, its NVRAM and its TPM are files that hold the value each was given from inside
        if (!str_contains((string) @file_get_contents("$R/boot/config/domain.cfg"), 'SERVICE="enable"')) { $die('failed to connect to the hypervisor'); }
        [$verb, $n] = [$a[0], $a[1] ?? '']; $m = &$s['vms'][$n]; $q = "$R/etc/libvirt/qemu";
        if ($verb === 'version') { exit(0); }
        if ($verb === 'define') { $x = simplexml_load_file($n); $n = (string) $x->name; if (!str_starts_with($n, 'uso-dead-')) { $die('not this one'); } unset($s['vms'][$a[1]]); $s['vms'][$n] = ['uuid' => (string) $x->uuid, 'mac' => (string) $x->devices->interface->mac['address'], 'disk' => (string) $x->devices->disk->source['file'], 'nvram' => (string) $x->os->nvram, 'on' => false]; $save(); exit(0); }
        if (!str_starts_with($n, 'uso-dead-') || !$m) { $die("failed to get domain '$n'"); }
        $tpm = "$q/swtpm/tpm-states/$m[uuid]/state";
        switch ($verb) {
            case 'domstate': echo $m['on'] ? 'running' : 'shut off', "\n\n"; exit(0);
            case 'domuuid': echo $m['uuid'], "\n\n"; exit(0);
            case 'domiflist': echo " Interface   Type      Source    Model    MAC\n--\n -           network   default   virtio   $m[mac]\n"; exit(0);
            case 'start': if (!is_file($m['disk'])) { $die("error: Cannot access storage file '$m[disk]'"); } if (!is_file($m['nvram'])) { $die('error: no NVRAM'); } $m['on'] = true; @mkdir(dirname($tpm), 0755, true); touch($tpm); $save(); exit(0);
            case 'shutdown': case 'destroy': $m['on'] = false; $save(); exit(0);
            case 'undefine': @unlink($m['nvram']); unset($m, $s['vms'][$n]); $save(); exit(0);
            case 'qemu-agent-command':
                if (!$m['on'] || $F === 'noboot') { $die('Guest agent is not responding'); } $j = json_decode($a[2], true);
                if ($j['execute'] === 'guest-ping') { echo '{"return":{}}'; exit(0); }
                if ($j['execute'] === 'guest-exec-status') { echo json_encode(['return' => ['exited' => true, 'exitcode' => 0, 'out-data' => base64_encode($s['said'])]]); exit(0); }
                $t = $j['arguments']['arg'][1]; $s['said'] = '';
                if (preg_match('~printf %s (\w+) > /root/uso-dead-token && printf \'\\\\007\\\\000\\\\000\\\\000%s\' (\w+) > \$d/UsoDead-[0-9a-f-]{36} .*printf %s (\w+) \| tpm2_nvwrite~s', $t, $x)) { file_put_contents($m['disk'], "DISK $x[1]"); file_put_contents($m['nvram'], "NVRAM $x[2]"); file_put_contents($tpm, "TPM $x[3]"); }
                elseif (str_contains($t, 'tpm2_nvread')) { foreach (['token' => $m['disk'], 'efi' => $m['nvram'], 'tpm' => $tpm] as $k => $f) { $s['said'] .= "$k\t" . (explode(' ', (string) file_get_contents($f))[1] ?? '') . "\n"; } }
                else { $die('this script is not known'); }
                $save(); echo '{"return":{"pid":7}}'; exit(0);
        }
        $die("virsh $verb is not played");
    case 'compose':     // «docker-compose --progress plain up -d» in the stack's folder. A name .env doesn't have is empty there, as with the real one
        if ($a !== ['--progress', 'plain', 'up', '-d']) { $die('this is not played'); } if ($F === 'compose') { $die("Network uso-dead-lan Creating\nError response from daemon: no room for it"); }
        $d = (string) getcwd(); $j = json_decode((string) file_get_contents("$d/compose.yaml"), true); if (!$j) { $die('yaml: could not be read'); } $env = [];
        foreach (explode("\n", (string) file_get_contents("$d/.env")) as $l) { if (str_contains($l, '=')) { [$k, $v] = explode('=', $l, 2); $env[$k] = $v; } }
        array_walk_recursive($j, static function (&$v) use ($env): void { $v = preg_replace_callback('/\$\{(\w+)\}/', static fn(array $m): string => $env[$m[1]] ?? '', (string) $v); });
        foreach ($j['networks'] as $n) { if (!in_array($n['name'], $s['nets'], true)) { $s['nets'][] = $n['name']; } }
        uasort($j['services'], static fn(array $x, array $y): int => count($x['depends_on'] ?? []) <=> count($y['depends_on'] ?? []));
        foreach ($j['services'] as $n => $x) {
            $c = ['image' => $x['image'], 'cmd' => $x['command'], 'env' => $x['environment'] ?? [], 'ports' => [], 'vols' => [], 'net' => $j['networks'][$x['networks'][0]]['name'], 'alias' => $n,
                'labels' => array_map(static fn(string $l): string => "com.docker.compose.$l", ['project=' . basename($d), "project.working_dir=$d", "project.config_files=$d/compose.yaml", "service=$n"])];
            foreach ($x['ports'] ?? [] as $v) { [$h, $t] = explode(':', $v); $c['ports'][$h] = $t; } foreach ($x['volumes'] ?? [] as $v) { [$h, $t] = explode(':', $v); $c['vols'][$t] = $h; }
            $make($x['container_name'], $c); $start($x['container_name']);
        }
        $save(); exit(0);
    case 'ask': if ($a[0] === 'made') { exit(0); } break;
    case 'docker':
        $sub = array_shift($a);
        switch ($sub) {
            case 'image':
                [$v, $n] = [$a[0], end($a)]; $k = array_search($n, $s['images'], true); if ($k === false) { $die("no image $n"); }
                if ($v === 'rm') { array_splice($s['images'], $k, 1); $save(); } exit(0);
            case 'tag': $s['images'][] = $a[1]; $save(); exit(0);
            case 'save': echo "image $a[0]\n"; exit(0);
            case 'load': $s['images'][] = substr(trim((string) stream_get_contents(STDIN)), 6); $save(); exit(0);
            case 'network':
                $n = end($a); $k = array_search($n, $s['nets'], true);
                if ($k === false) { $die("no network $n"); } elseif ($a[0] === 'rm') { foreach ($s['cts'] as $c) { if ($c['net'] === $n) { $die('in use'); } } array_splice($s['nets'], $k, 1); }
                $save(); exit(0);
            case 'ps': foreach ($s['cts'] as $n => $c) { echo "$n\n"; } exit(0);
            case 'run':
                $c = ['net' => 'bridge', 'env' => [], 'vols' => [], 'ports' => [], 'cmd' => [], 'image' => '']; $n = '';
                while ($a && $a[0][0] === '-') { $o = array_shift($a); if ($o === '-d') { continue; } $v = (string) array_shift($a); if ($o === '--name') { $n = $v; } elseif ($o === '-v') { [$h, $t] = explode(':', $v); $c['vols'][$t] = $h; $c['how'][$t] = explode(':', $v)[2] ?? 'rw'; } elseif ($o === '--network') { $c['net'] = $v; } }
                $c['image'] = (string) array_shift($a); $c['cmd'] = $a; $make($n, $c); $s['cts'][$n]['running'] = true; $save(); exit(0);
            case 'rm': foreach (array_slice($a, 1) as $n) { unset($s['cts'][$n]); } $save(); exit(0);
            case 'start': if (!isset($s['cts'][$a[0]])) { $die('no such container'); } $start($a[0]); $save(); exit(0);
            case 'stop': $s['cts'][end($a)]['running'] = false; $save(); exit(0);
            case 'inspect': $c = $s['cts'][end($a)] ?? null; if (!$c) { $die('no such object'); } echo $c['running'] ? 'running' : "exited $c[exit]", "\n"; exit(0);
            case 'exec':
                $stdin = $a[0] === '-i' && array_shift($a); $n = array_shift($a); $c = $s['cts'][$n] ?? null; if (!$c || !$c['running']) { $die("$n does not run"); }
                if ($n === 'kopia' || $n === 'uso-dead-look') {
                    $repo = "$R/repo/"; $look = $n !== 'kopia';
                    if ($look && ($a[0] ?? '') === 'sh') {          // the test's own Kopia: connected with the password, to the disk it sees read-only
                        if (($c['how']['/repo'] ?? '') !== 'ro' || $c['net'] !== 'none' || !in_array('--readonly', $a, true)) { $die('this Kopia could write'); }
                        if (rtrim((string) stream_get_contents(STDIN)) !== trim((string) file_get_contents("$R/disk.pw"))) { $die('invalid repository password'); } touch("$R/look"); exit(0);
                    }
                    while ($a && !in_array($a[0], ['ls', 'restore', 'snapshot', '--version'], true)) { array_shift($a); }
                    if ($look && !is_file("$R/look")) { $die('not connected'); }
                    switch ($a[0] ?? '') {
                        case '--version': echo "0\n"; exit(0);
                        case 'snapshot': readfile("$R/tmp/uso-dead-new/list.json"); exit(0);
                        case 'ls': foreach (explode("\0", rtrim((string) shell_exec('cd ' . escapeshellarg($repo . end($a)) . ' && find . -mindepth 1 -print0'))) as $l) { if ($l !== '') { echo substr($l, 2), is_dir($repo . end($a) . substr($l, 1)) ? '/' : '', "\n"; } } exit(0);
                        case 'restore':
                            if (array_diff(['--mode=local', '--no-overwrite-directories', '--no-overwrite-files', '--no-overwrite-symlinks'], $a)) { $die('this would write over what is there'); }
                            [$from, $to] = array_slice($a, -2); $to = preg_replace('~^/restore/~', "$R/mnt/user/", $to); if (!file_exists($repo . $from)) { $die("ERROR unable to get filesystem entry for $from: entry not found"); }
                            @mkdir($to, 0755, true); passthru('cp -Rp ' . escapeshellarg("$repo$from/.") . ' ' . escapeshellarg($to), $e); exit($e);
                    }
                    $die('this Kopia command is not played');
                }
                $sh = $a[2]; $my = str_contains($sh, 'mariadb'); $d = $data($c) . '/db.json'; $db = json_decode((string) file_get_contents($d), true);
                if (!isset($c['env'][$my ? 'MARIADB_ROOT_PASSWORD' : 'POSTGRES_PASSWORD']) || $my !== isset($c['vols']['/var/lib/mysql']) || !str_contains($sh, '127.0.0.1')) { $die('the database does not let this in'); }
                $base = $a[4] ?? ''; $sql = $stdin ? (string) stream_get_contents(STDIN) : (string) ($a[5] ?? '');
                if ($sql === 'select 1') { echo "1\n"; exit(0); }
                if ($stdin) {
                    if ($my) { if (!preg_match('/^create database if not exists (\w+); use \1; create table t /', $sql, $m)) { $die('sql'); } $base = $m[1]; $k = preg_match_all('/^insert into t values \((\d+), sha2\(\1, 256\)\);$/m', $sql); }
                    else { if (!array_key_exists($base, $db) || !preg_match('/generate_series\(1, (\d+)\)/', $sql, $m)) { $die('sql'); } $k = (int) $m[1]; }
                    $db[$base] = $k; file_put_contents($d, json_encode($db)); exit(0);
                }
                if (!isset($db[$base])) { $die("Table '$base.t' doesn't exist"); }
                $k = $db[$base] - ($F === "row:$n" ? 1 : 0); $o = $rows($k); if ($F === "content:$n") { $o = "$k " . md5('x'); }
                echo $my ? str_replace(' ', "\t", $o) : $o, "\n"; exit(0);
            default: $die("docker $sub is not played");
        }
}
// Mr. Restori, through the mailbox: the disk first, then what preview and start of each kind answer
while ($a && str_starts_with($a[0], '--')) { array_splice($a, 0, $a[0] === '--wait' ? 2 : 1); }
$q = json_decode($a[1] ?? '{}', true); $answer = static function (array $x): never { echo json_encode($x), "\n"; exit(empty($x['ok']) ? 1 : 0); }; $no = static function (string $k) use ($answer): never { $answer(['ok' => false, 'error' => ['key' => $k]]); };
$data_dir = "$R/mnt/cache/office/data"; $usb = json_decode((string) @file_get_contents("$R/usb.json"), true) ?: []; $mark = json_decode((string) @file_get_contents("$R/disk/.uso-target.json"), true) ?: []; $key = 'ro-' . ($mark['id'] ?? ''); $bk = "$R/mnt/user/UnraidSecretaryOffice/backup"; $tower = "$R/disk/Tower";
$at = "$R/mnt/addons/UnraidSecretaryOffice/targets/" . ($mark['id'] ?? ''); $kc = $s['cts']['kopia']['vols'] ?? [];
/** a folder into a place where nothing is, or what is there goes first */
$bring = static function (string $from, string $to) use ($die): void { exec('rm -rf ' . escapeshellarg($to)); @mkdir($to, 0755, true); passthru('cp -Rp ' . escapeshellarg("$from/.") . ' ' . escapeshellarg($to), $e); if ($e) { $die('cp'); } };
/** the units of a disk of plain files, each with its states */
$units = static function () use ($tower): array {
    $o = [];
    foreach (['Shares' => 'share', 'Apps' => 'app', 'VMs' => 'vm'] as $d => $k) { foreach (glob("$tower/$d/*") ?: [] as $f) { $n = basename($f); $o[] = ['dir' => "$d/$n", 'kind' => $k, 'name' => $n, 'place' => $n === 'UnraidSecretaryOffice', 'states' => array_map(static fn(string $x): array => ['state' => basename($x)], array_reverse(glob("$f/*") ?: []))]; } }
    return $o;
};
/** source (as the list names it) => its folder in repo/ */
$repo = []; foreach (json_decode((string) @file_get_contents("$R/tmp/uso-dead-new/list.json"), true) ?: [] as $x) { $repo['root@kopia:' . $x['source']['path']] = $x['id']; }
switch ($a[0]) {
    case 'restore.refresh':
        $l = static function (string $k) use ($bk): array { $o = []; foreach (glob("$bk/$k/*") ?: [] as $f) { $o[] = ['id' => basename($f), 'name' => basename($f), 'dumps' => array_map(static fn(string $d): array => ['file' => 'db/' . basename($d)], glob("$f/db/*.sql.gz") ?: [])]; } return $o; };
        $found = is_file("$bk/server/run.json"); $row = ['key' => $key, 'mode' => $mark['mode'] ?? '', 'own' => false, 'name' => 'USO-0d15'];
        @mkdir($data_dir, 0755, true); file_put_contents("$data_dir/restore.json", json_encode(['apps' => $l('apps'), 'vms' => $l('vms'), 'place' => ['share' => 'UnraidSecretaryOffice', 'found' => $found, 'base' => $found ? $bk : null],
            'targets' => ['rows' => ($usb['on'] ?? false) ? [$row] : [], 'found' => ($usb['looked'] ?? false) && !($usb['on'] ?? false) && $mark ? [['fs_uuid' => $mark['fs_uuid'], 'mode' => $mark['mode'], 'label' => 'USO-0d15', 'whose' => 'other_server']] : []]])); $answer(['ok' => true]);
    case 'restore.targets_look': file_put_contents("$R/usb.json", '{"looked":true}'); $answer(['ok' => true]);
    case 'restore.files_connect': case 'restore.target_connect':
        if (!($usb['looked'] ?? false) || ($q['disk'] ?? '') !== $mark['fs_uuid'] || ($mark['mode'] === 'files') !== ($a[0] === 'restore.files_connect')) { $no('restore_target_unknown'); }
        if ($mark['mode'] === 'kopia') {
            $f = "$R/var/run/unraid-secretary-office/inbox/$q[secret_ref].secret"; $pw = json_decode((string) @file_get_contents($f), true)['password'] ?? null; if ((fileperms($f) & 0077) || (fileperms(dirname($f)) & 0077)) { $no('secret_open'); } unlink($f);
            if (!isset($kc['/uso-targets'])) { $no('restore_target_mapping'); } if ($pw !== trim((string) file_get_contents("$R/disk.pw"))) { $no('restore_target_password'); }
        }
        file_put_contents("$R/usb.json", '{"looked":true,"on":true}'); file_put_contents("$R/proc/mounts", "/dev/sdx1 $at xfs " . ($F === 'rw' ? 'rw' : 'ro') . ",nosuid,nodev,noexec,noatime 0 0\n", FILE_APPEND); $answer(['ok' => true, 'target' => $key]);
    case 'restore.target_disconnect': if (!($usb['on'] ?? false)) { $no('unknown_target'); } file_put_contents("$R/usb.json", '{"looked":true}'); file_put_contents("$R/proc/mounts", preg_replace('~^.*' . preg_quote($at, '~') . ' .*\n~m', '', (string) file_get_contents("$R/proc/mounts"))); $answer(['ok' => true]);
    case 'restore.target_sources': $o = []; foreach ($repo as $n => $x) { $o[] = ['origin' => $n, 'kind' => str_ends_with($n, '/UnraidSecretaryOffice') ? 'place' : (str_contains($n, '/.apps/') ? 'app' : (str_contains($n, '/.vms/') ? 'vm' : 'share'))]; } $answer(['ok' => true, 'sources' => $o]);
    case 'restore.target_states': $answer(['ok' => true, 'list' => ['units' => $units()]]);
    case 'restore.kopia_list': if (($q['target'] ?? '') !== $key || !isset($repo[$q['origin']])) { $no('restore_kopia_list'); } $answer(['ok' => true, 'snapshots' => [['id' => $repo[$q['origin']], 'time' => 5, 'incomplete' => '']]]);
}
$kind = $q['kind'] ?? ''; $disk = null;
if (in_array($kind, ['kopia', 'files', 'usb_place', 'target_start', 'pick'], true)) {
    if (!($usb['on'] ?? false) || ($q['target'] ?? $q['usb'] ?? explode(':', $q['snap'] ?? ':')[1]) !== $key) { $no('unknown_target'); }
    $disk = []; $block = []; $after = [];            // from => to
    if ($kind === 'kopia') { $p = (string) $q['path']; if (!isset($kc['/uso-restore'])) { $block[] = ['key' => 'restore_kopia_none']; } $n = explode('/uso/', $q['origin'])[1]; $disk["$R/repo/$q[snapshot]/" . ($p === '' ? 'backup' : $p)] = $p === '' ? $bk : "$R/mnt/user/" . ($n[0] === '.' ? $p : "$n/$p"); }
    elseif ($kind === 'usb_place') { $u = array_values(array_filter($units(), static fn(array $x): bool => $x['place'])); if (!$u) { $no('unknown_target'); } $disk["$tower/" . $u[0]['dir'] . '/' . $u[0]['states'][0]['state'] . '/backup'] = $bk; }
    elseif ($kind === 'files') { $rel = explode('/', substr($q['path'], strlen("$R/mnt/user/")), 2); if (!is_dir("$R/mnt/user/$rel[0]")) { $block[] = ['key' => 'restore_share_missing']; } $disk["$tower/Shares/$rel[0]/" . substr($q['snap'], strlen("usb:$key:s:")) . (isset($rel[1]) ? "/$rel[1]" : '')] = $q['path']; }
    elseif ($kind === 'pick') { $to = "$R/mnt/user/UnraidSecretaryOffice/restore/files/picked"; foreach ($q['items'] as $i) { $disk["$tower/$q[unit]/$q[ksnap]/$i"] = "$to/$i"; } $after[] = ['key' => 'after.pick_folder', 'params' => ['path' => $to]]; }
    else {
        [$k, $n] = explode('/', $q['unit']); $top = "$tower/$q[unit]/$q[state]"; $pk = "$top/UnraidSecretaryOffice/backup/" . strtolower($k) . "/$n"; if (!is_dir($pk)) { $block[] = ['key' => 'restore_files_start_no_package']; }
        if ($k === 'VMs' && !str_contains((string) file_get_contents("$R/boot/config/domain.cfg"), 'SERVICE="enable"')) { $block = [['key' => 'restore_vm_service_off']]; }
        foreach (glob("$top/{appdata,domains}/*", GLOB_BRACE) ?: [] as $f) { $disk[$f] = "$R/mnt/user/" . substr($f, strlen("$top/")); }
        $after[] = ['key' => $k === 'VMs' ? 'after.usb_start_vm' : (is_dir("$pk/compose-files") ? 'after.usb_start_stack_later' : 'after.usb_start_app')]; $q[$k === 'VMs' ? 'vm' : 'app'] = $n; $q['kind'] = $k === 'VMs' ? 'vm' : 'config';
    }
    foreach ($disk as $f => $t) { if (!$block && !is_dir($f)) { $block[] = ['key' => 'restore_path_gone']; } }
}
$vm = $q['vm'] ?? null; $q['app'] ??= $vm; if ($disk === null) { $pk = "$bk/" . ($vm ? 'vms' : 'apps') . "/$q[app]"; if (!is_dir($pk)) { $no('unknown_target'); } $block = []; $after = []; } $pk ??= ''; $plain = $disk !== null && $kind !== 'target_start';
$tpl = "$R/boot/config/plugins/dockerMan/templates-user"; $todo = []; $said = $after;
if ($plain) { /* only folders */ } elseif ($q['kind'] === 'config') {
    foreach (glob("$pk/my-*.xml") as $f) { $todo[$f] = "$tpl/" . basename($f); $after[] = ['key' => 'after.tpl_add']; }
    foreach (['compose.yaml', '.env'] as $n) { if (is_file("$pk/compose-files/$n")) { $todo["$pk/compose-files/$n"] = "$R/mnt/user/appdata/$q[app]/$n"; $after = [['key' => 'after.compose_up']]; } }
    if (!$todo && !$block) { $block[] = ['key' => 'restore_config_none']; }
} elseif ($vm) {
    $lv = "$R/etc/libvirt/qemu"; $u = preg_match('~<uuid>(.*?)</uuid>~', (string) @file_get_contents("$pk/$vm.xml"), $m) ? $m[1] : ''; $after = [['key' => 'after.vm_disks'], ['key' => 'after.vm_start']]; if ($u === '') { $block[] = ['key' => 'restore_file_gone']; } if (!str_contains((string) @file_get_contents("$R/boot/config/domain.cfg"), 'SERVICE="enable"')) { $block = [['key' => 'restore_vm_service_off']]; }
    foreach (glob("$pk/nvram/*") as $f) { $todo[$f] = "$lv/nvram/" . basename($f); } foreach (glob("$pk/tpm/*/*") as $f) { $todo[$f] = "$lv/swtpm/tpm-states/$u/" . basename($f); }
} elseif (!is_file("$pk/$q[file]")) { $block[] = ['key' => 'restore_file_gone']; } elseif (empty($s['cts'][$q['app']]['running'])) { $block[] = ['key' => 'restore_db_stopped']; }
if ($said) { $after = $said; }
if ($a[0] === 'restore.preview') {
    $m = "$R/measured"; $first = !is_file($m); touch($m);
    $answer(['ok' => true, 'preview' => ['blockers' => $block, 'after' => $after, 'sizes' => $first ? ['measuring' => true] : null, 'stamp' => '20260101-000000', 'token' => sha1('t' . json_encode(array_diff_key($q, ['stamp' => 1, 'token' => 1])))]]);
}
if ($block || ($q['token'] ?? '') !== sha1('t' . json_encode(array_diff_key($q, ['stamp' => 1, 'token' => 1]))) || ($q['stamp'] ?? '') === '') { $answer(['ok' => false, 'error' => ['key' => 'restore_changed']]); }
$id = '20260101-000000-' . bin2hex(random_bytes(2)); $j = ['result' => 'ok', 'steps' => []];
foreach ($disk ?? [] as $from => $to) { $bring($from, $to); }
foreach ($todo as $from => $to) { @mkdir(dirname($to), 0755, true); copy($from, $to); }
if ($vm) { passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' virsh define ' . escapeshellarg("$pk/$vm.xml")); }
if ($q['kind'] === 'db') {
    $d = $data($s['cts'][$q['app']]) . '/db.json'; $db = json_decode((string) file_get_contents($d), true);
    preg_match('/USODUMP (\{.*\})/', (string) gzdecode((string) file_get_contents("$pk/$q[file]")), $m); $in = json_decode($m[1], true);
    if ($F === 'safety' && !array_key_exists($in['base'], $db)) { $j = ['result' => 'failed', 'steps' => [['do' => 'dump', 'state' => 'failed', 'note' => 'dump_failed']]]; } else { $db[$in['base']] = $in['rows']; file_put_contents($d, json_encode($db)); }
}
$o = "$R/mnt/cache/office/data/restore/$id"; @mkdir($o, 0755, true); file_put_contents("$o/journal.json", json_encode($j));
$answer(['ok' => true, 'id' => $id]);
