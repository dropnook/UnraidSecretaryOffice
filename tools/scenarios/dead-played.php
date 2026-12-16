<?php
// Docker, Unraid's «Apply», curl and Mr. Restori, played for the self-test of the set (dead-selftest.php, part «set»): the real
// dead-old.sh, dead-new.sh and dead-probe.sh run on any machine, below $DP_ROOT, with these in their PATH. Files are real, a database
// is a file db.json in its data folder that knows each base's rows, a container is a line in docker.json. Nothing here judges.
//   php dead-played.php docker|compose|curl|wget|rebuild|ask|find|virsh|true <arguments>      DP_FAULT: what goes wrong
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
    case 'find':        // the two forms with -printf; all others are the real one's
        if (!in_array('-printf', $a, true)) { pcntl_exec('/usr/bin/find', $a); }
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
            case 'rm': foreach (array_slice($a, 1) as $n) { unset($s['cts'][$n]); } $save(); exit(0);
            case 'start': if (!isset($s['cts'][$a[0]])) { $die('no such container'); } $start($a[0]); $save(); exit(0);
            case 'stop': $s['cts'][end($a)]['running'] = false; $save(); exit(0);
            case 'inspect': $c = $s['cts'][end($a)] ?? null; if (!$c) { $die('no such object'); } echo $c['running'] ? 'running' : "exited $c[exit]", "\n"; exit(0);
            case 'exec':
                $stdin = $a[0] === '-i' && array_shift($a); $n = array_shift($a); $c = $s['cts'][$n] ?? null; if (!$c || !$c['running']) { $die("$n does not run"); }
                if ($n === 'kopia') {
                    array_shift($a); array_shift($a); $repo = "$R/repo/";
                    if ($a[0] === 'ls') { foreach (explode("\0", rtrim((string) shell_exec('cd ' . escapeshellarg($repo . end($a)) . ' && find . -mindepth 1 -print0'))) as $l) { if ($l !== '') { echo substr($l, 2), is_dir($repo . end($a) . substr($l, 1)) ? '/' : '', "\n"; } } exit(0); }
                    $to = str_replace('/uso-restore/', "$R/mnt/user/UnraidSecretaryOffice/restore/kopia/", $a[3]); @mkdir(dirname($to), 0755, true);
                    passthru('cp -Rp ' . escapeshellarg($repo . $a[2]) . ' ' . escapeshellarg($to), $e); exit($e);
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
// Mr. Restori, through the mailbox: what preview and start of the two kinds answer
while ($a && str_starts_with($a[0], '--')) { array_splice($a, 0, $a[0] === '--wait' ? 2 : 1); }
$q = json_decode($a[1] ?? '{}', true); $vm = $q['vm'] ?? null; $q['app'] ??= $vm; $pk = "$R/mnt/user/UnraidSecretaryOffice/backup/" . ($vm ? 'vms' : 'apps') . "/$q[app]"; $answer = static function (array $x): never { echo json_encode($x), "\n"; exit(empty($x['ok']) ? 1 : 0); };
if (!is_dir($pk)) { $answer(['ok' => false, 'error' => ['key' => 'unknown_target']]); }
$tpl = "$R/boot/config/plugins/dockerMan/templates-user"; $todo = []; $block = []; $after = [];
if ($q['kind'] === 'config') {
    foreach (glob("$pk/my-*.xml") as $f) { $todo[$f] = "$tpl/" . basename($f); $after[] = ['key' => 'after.tpl_add']; }
    foreach (['compose.yaml', '.env'] as $n) { if (is_file("$pk/compose-files/$n")) { $todo["$pk/compose-files/$n"] = "$R/mnt/user/appdata/$q[app]/$n"; $after = [['key' => 'after.compose_up']]; } }
    if (!$todo) { $block[] = ['key' => 'restore_config_none']; }
} elseif ($vm) {
    $lv = "$R/etc/libvirt/qemu"; $u = preg_match('~<uuid>(.*?)</uuid>~', (string) @file_get_contents("$pk/$vm.xml"), $m) ? $m[1] : ''; $after = [['key' => 'after.vm_disks'], ['key' => 'after.vm_start']]; if ($u === '') { $block[] = ['key' => 'restore_file_gone']; }
    foreach (glob("$pk/nvram/*") as $f) { $todo[$f] = "$lv/nvram/" . basename($f); } foreach (glob("$pk/tpm/*/*") as $f) { $todo[$f] = "$lv/swtpm/tpm-states/$u/" . basename($f); }
} elseif (!is_file("$pk/$q[file]")) { $block[] = ['key' => 'restore_file_gone']; } elseif (empty($s['cts'][$q['app']]['running'])) { $block[] = ['key' => 'restore_db_stopped']; }
if ($a[0] === 'restore.preview') {
    $m = "$R/measured"; $first = !is_file($m); touch($m);
    $answer(['ok' => true, 'preview' => ['blockers' => $block, 'after' => $after, 'sizes' => $first ? ['measuring' => true] : null, 'stamp' => '20260101-000000', 'token' => sha1("t$q[kind]$q[app]")]]);
}
if ($block || ($q['token'] ?? '') !== sha1("t$q[kind]$q[app]") || ($q['stamp'] ?? '') === '') { $answer(['ok' => false, 'error' => ['key' => 'restore_changed']]); }
$id = '20260101-000000-' . bin2hex(random_bytes(2)); $j = ['result' => 'ok', 'steps' => []];
foreach ($todo as $from => $to) { @mkdir(dirname($to), 0755, true); copy($from, $to); }
if ($vm) { passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' virsh define ' . escapeshellarg("$pk/$vm.xml")); }
if ($q['kind'] === 'db') {
    $d = $data($s['cts'][$q['app']]) . '/db.json'; $db = json_decode((string) file_get_contents($d), true);
    preg_match('/USODUMP (\{.*\})/', (string) gzdecode((string) file_get_contents("$pk/$q[file]")), $m); $in = json_decode($m[1], true);
    if ($F === 'safety' && !array_key_exists($in['base'], $db)) { $j = ['result' => 'failed', 'steps' => [['do' => 'dump', 'state' => 'failed', 'note' => 'dump_failed']]]; } else { $db[$in['base']] = $in['rows']; file_put_contents($d, json_encode($db)); }
}
$o = "$R/mnt/cache/office/data/restore/$id"; @mkdir($o, 0755, true); file_put_contents("$o/journal.json", json_encode($j));
$answer(['ok' => true, 'id' => $id]);
