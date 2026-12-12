<?php
declare(strict_types=1);

/*
 * The unencrypted USB disk (engine 2.93) and a part that isn't there tonight (2.87, backup/lib/parts.sh): whole runs of backup.sh on real ZFS
 * pools, a real btrfs and a real XFS disk, all in files. What lib/parts.sh, the plan and the mounts do for Kopia must hold for the dated
 * folders: none that lacks a part, none of the good ones pushed out, and the user told.
 */

/**
 * The server: the pools oak and elm (ZFS), birch (btrfs), below $t/mnt as Unraid has them.
 *   sh(script)                    on the server, $OAK, $ELM the pools' real names, $M = $t/mnt
 *   run([args]) -> [exit, text]   backup.sh, the next minute; night() the next day's 03:00 first
 *   last(unit) -> [result, code, value] in states.json; codes() -> the last run's codes, sorted; key(dataset) -> ds:<guid>
 * The engine's zfs and zpool are stand-ins that know these two pools only: the server the tests run on has its own, with the installed office's snapshots
 */
final class UsbParts
{
    public UsbWrite $w;
    public string $t;
    public string $m;
    public string $oak;
    public string $elm;
    public string $out = '';
    private string $clock;
    private string $script = 'backup.sh';

    public static function needs(): string
    {
        $no = usbWriteNeeds('mkfs.btrfs', 'btrfs', 'zpool', 'zfs');
        return $no !== '' ? $no : (is_dir('/sys/module/zfs') ? '' : 'no ZFS');
    }

    public function __construct(string $name, string $settings, array $more = [])
    {
        $this->w = new UsbWrite("parts-$name", 400, ['keep' => '2 0 0']);
        $t = $this->t = $this->w->t;
        $m = $this->m = "$t/mnt";
        $this->oak = 'usoo' . getmypid();
        $this->elm = 'usoe' . getmypid();
        mkdir("$m/user");
        mkdir("$m/birch");
        foreach (['Fotos', 'Both', 'Elmo', 'appdata', 'domains', 'UnraidSecretaryOffice', 'Filme'] as $s) {
            file_put_contents("$t/shares/$s.cfg", "shareUseCache=\"prefer\"\nshareCachePool=\"oak\"\nshareCachePool2=\"" . (in_array($s, ['Both', 'Elmo'], true) ? 'elm' : '') . "\"\n");
        }
        $real = trim((string) shell_exec('command -v zfs'));
        $rpool = trim((string) shell_exec('command -v zpool'));
        file_put_contents("$t/bin/zfs", <<<SH
            #!/bin/bash
            # only the test's own pools: a list is of them alone, whatever writes must name them in every argument
            mine='^({$this->oak}|{$this->elm})([/@#]|\$)'
            named=""; for a in "\${@:2}"; do [[ "\$a" =~ \$mine ]] && named=1; done
            case "\$1" in
                list|get) [[ -n "\$named" ]] && exec $real "\$@"
                    mapfile -t p < <($rpool list -H -o name 2>/dev/null | grep -E "\$mine")
                    (( \${#p[@]} )) || exit 0
                    exec $real "\$@" -r "\${p[@]}" ;;
                snapshot|destroy) for a in "\${@:2}"; do [[ "\$a" =~ \$mine ]] || { echo "\$*" >>$t/zfs-refused; exit 1; }; done; exec $real "\$@" ;;
            esac
            echo "\$*" >>$t/zfs-refused; exit 1
            SH);
        file_put_contents("$t/bin/zpool", "#!/bin/bash\n[[ \"\$1\" == list || \"\$1\" == status || \"\$1\" == get ]] || { echo \"zpool \$*\" >>$t/zfs-refused; exit 1; }\n$rpool \"\$@\" | grep -E '^({$this->oak}|{$this->elm})'\nexit 0\n");
        $ct = ['Name' => '/web', 'Id' => 'id-web', 'Config' => ['Image' => 'web', 'Env' => [], 'Labels' => new stdClass()], 'State' => ['Running' => true], 'HostConfig' => ['NetworkMode' => 'bridge'],
            'Mounts' => [['Type' => 'bind', 'Source' => "$m/user/appdata/web", 'Destination' => '/data', 'RW' => true]]];
        file_put_contents("$t/inspect.json", json_encode([$ct]));
        file_put_contents("$t/bin/docker", "#!/bin/bash\ncase \"\$1\" in info|version) echo 29.0; exit 0 ;; ps) echo id-web; exit 0 ;; inspect) [[ \"\$2\" == -f || \"\$2\" == --format ]] || cat $t/inspect.json; exit 0 ;; stop|start) exit 0 ;; esac\nexit 1\n");
        file_put_contents("$t/vms", '');
        file_put_contents("$t/bin/virsh", "#!/bin/bash\ncase \"\$1\" in list) cat $t/vms ;; domstate) echo 'shut off' ;; dumpxml) echo \"<domain type='kvm'><name>\${@: -1}</name></domain>\" ;;\n"
            . "  domblklist) printf ' Type   Device   Target   Source\\n-------\\n file   disk   hdc   %s\\n' \"\$(cat \"$t/vm-\${@: -1}\")\" ;; esac\nexit 0\n");
        file_put_contents("$t/bin/notify", "#!/bin/bash\necho \"\$*\" >>$t/notes\n");
        foreach (['zfs', 'zpool', 'docker', 'virsh', 'notify'] as $b) {
            chmod("$t/bin/$b", 0755);
        }
        $mnt = trim((string) shell_exec('command -v mount'));
        file_put_contents("$t/bin/mount", "#!/bin/bash\n[[ -s $t/nomount && \"\$*\" == *\"\$(cat $t/nomount)\"* ]] && { echo 'mount: not tonight' >&2; exit 32; }\nexec $mnt \"\$@\"\n");
        chmod("$t/bin/mount", 0755);
        file_put_contents("$t/bin/mv", "#!/bin/bash\n[[ -s $t/nomv && \"\${@: -1}\" == *\"/\$(cat $t/nomv)\" ]] && exit 1\nexec " . trim((string) shell_exec('command -v mv')) . " \"\$@\"\n");
        chmod("$t/bin/mv", 0755);
        $this->clock = "$t/clock";
        testsClock("$t/bin", $this->clock);
        $made = $this->sh("truncate -s 300M $t/oak.img $t/elm.img; truncate -s 200M $t/birch.img; echo 12345678 >$t/key; mkfs.btrfs -q $t/birch.img; mount -o loop $t/birch.img \$M/birch"
            . " && zpool create -f -o cachefile=none -O mountpoint=\$M/oak \$OAK $t/oak.img && zpool create -f -o cachefile=none -O mountpoint=\$M/elm \$ELM $t/elm.img"
            . ' && zfs create $OAK/UnraidSecretaryOffice && mkdir $M/oak/UnraidSecretaryOffice/backup && echo made');
        if (!str_contains($made, 'made')) {
            $this->down();
            throw new RuntimeException("no test pools: $made");
        }
        $this->disks();
        $this->settings($settings);
    }

    public function settings(string $more): void
    {
        file_put_contents("{$this->t}/data/settings.ini", "[general]\nserver = Test\nsnap_prefix = uso-backup-\ndumps_share = UnraidSecretaryOffice\nmin_free_gb = 0\n[zfs]\nretention = 3 0 0\n[docker]\nstop = none\nknown = web\n"
            . "[flash]\nmode = off\n[libvirt]\nmode = off\n[btrfs]\nkeep_days = 3\nmin_free_gb = 0\n[kopia]\nenabled = no\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n$more");
    }

    /** disks.ini: what Unraid says of the pools; null - it doesn't know that one (any more) */
    public function disks(?string $elm = 'Mounted'): void
    {
        $this->w->disks(['oak' => 'Mounted', 'birch' => 'Mounted'] + ($elm === null ? [] : ['elm' => $elm]));
    }

    public function enc(): string
    {
        return "-o encryption=on -o keyformat=passphrase -o keylocation=file://{$this->t}/key";
    }

    public function sh(string $script): string
    {
        return (string) shell_exec('bash -c ' . escapeshellarg("cd /; M={$this->m} OAK={$this->oak} ELM={$this->elm}; $script") . ' 2>&1 </dev/null');
    }

    /** VMs as virsh names them: name => the path of its one disk below /mnt/user */
    public function vms(array $vms): void
    {
        file_put_contents("{$this->t}/vms", implode("\n", array_keys($vms)) . "\n");
        foreach ($vms as $n => $disk) {
            file_put_contents("{$this->t}/vm-$n", "{$this->m}/user/$disk");
        }
    }

    /** backup.sh in a mount namespace of its own, with /mnt/user as the shares lie on the pools then */
    public function run(string $args = ''): array
    {
        testsClockRun($this->clock);
        $t = $this->t;
        $env = "export HOME=$t PATH=$t/bin:\$PATH UB_DATA=$t/data UB_MNT={$this->m} UB_BOOT=$t/boot UB_SHARES_CFG=$t/shares UB_STAGE=$t/stage UB_LIBVIRT=$t/lv UB_DISKS_INI=$t/disks.ini UB_NOTIFY_BIN=$t/bin/notify UB_NOTIFY_STAMP=$t/stamp"
            . " UB_VAR_INI=$t/var.ini UB_ZFS_WAIT=0 UB_TGT_UUID_DIR=$t/by-uuid UB_TGT_ID_DIR=$t/by-id UB_TGT_ROOT=$t/targets UB_ARRAY_LOOK=1 UB_FILES_ROOM=8388608 UB_TGT_MIN_FREE_PCT=2 UB_DEV=$t/dev UB_UDEV_DATA=$t/udev UB_SYS_BLOCK=$t/sys";
        $user = "mount -t tmpfs none {$this->m}/user; for b in oak elm birch; do for d in {$this->m}/\$b/*/; do s=\"\${d%/}\"; s=\"\${s##*/}\"; [[ -d \"\$d\" && ! -e {$this->m}/user/\$s ]] && mkdir {$this->m}/user/\$s && mount --rbind \"\$d\" {$this->m}/user/\$s; done; done";
        $o = (string) shell_exec('unshare -m --propagation private bash -c ' . escapeshellarg("$user; $env; cd $t; bash " . escapeshellarg(OFFICE_DIR . '/backup/' . $this->script) . " $args; echo \"exit=\$?\"") . ' 2>&1 </dev/null');
        testsClockRan('usb parts', $o);
        $this->out = $o . "\n-- log\n" . substr((string) @file_get_contents("$t/data/logs/latest.log"), -9000);
        return [preg_match('/^exit=(\d+)$/m', $o, $m) ? (int) $m[1] : null, $o];
    }

    /** setup.sh, as the page calls it: its text */
    public function setup(string $args): string
    {
        $this->script = 'setup.sh';
        [, $o] = $this->run($args);
        $this->script = 'backup.sh';
        return $o;
    }

    public function night(int $n = 1): array
    {
        for ($r = [null, '']; $n > 0; $n--) {
            testsClockSet($this->clock, testsClockNight($this->clock) - 60);
            $r = $this->run();
        }
        return $r;
    }

    /** A click of the page: the engine's one line of JSON, without what changes */
    public function click(string $args): array
    {
        [, $o] = $this->run($args);
        $l = array_values(array_filter(explode("\n", $o), fn ($x) => $x !== '' && !str_starts_with($x, 'exit=')));
        return count($l) === 1 ? (json_decode($l[0], true) ?: [$l[0]]) : ['lines' => $l];
    }

    public function key(string $ds): string
    {
        return 'ds:' . trim($this->sh("zfs get -H -p -o value guid $ds"));
    }

    public function sub(string $path): string
    {
        return 'sub:birch:' . (preg_match('/^\s*UUID:\s*(\S+)/m', $this->sh("btrfs subvolume show \$M/birch/$path"), $m) ? $m[1] : '?');
    }

    /** @return array{?string, ?string, ?string} */
    public function last(string $unit): array
    {
        $l = array_column($this->w->json('states.json')['units'] ?? [], 'last', 'dir')[$unit] ?? [];
        return [$l['result'] ?? null, $l['code'] ?? null, $l['value'] ?? null];
    }

    /** The last run's errors and warnings: code => its params (several of one code: a list) */
    public function said(): array
    {
        $r = [];
        foreach ((json_decode((string) @file_get_contents("{$this->t}/data/state/status.json"), true) ?: [])['warning_items'] ?? [] as $i) {
            $r[$i['code']][] = $i['params'] ?? [];
        }
        ksort($r);
        return $r;
    }

    /** Who the last run said waits for a missing part, each once */
    public function waits(): array
    {
        $n = [];
        foreach ($this->said() as $code => $l) {
            foreach (str_starts_with($code, 'part_') ? $l : [] as $p) {
                array_push($n, ...explode(', ', $p['sources'] ?? '?'));
            }
        }
        sort($n);
        return $n;
    }

    /** The disk's step in the last run */
    public function result(): ?string
    {
        return (json_decode((string) @file_get_contents("{$this->t}/data/state/status.json"), true) ?: [])['targets'][0]['result'] ?? null;
    }

    /** The yeses on record in meant-empty.json */
    public function yes(): array
    {
        $k = array_keys((json_decode((string) @file_get_contents("{$this->t}/data/state/meant-empty.json"), true) ?: [])['accepted'] ?? []);
        sort($k);
        return $k;
    }

    public function codes(): array
    {
        return array_keys($this->said());
    }

    /** The unit's states on the disk, as they are (sums) */
    public function states(string $unit): array
    {
        return array_filter($this->w->sums(), fn ($d) => str_starts_with($d, "$unit/"), ARRAY_FILTER_USE_KEY);
    }

    /** What the newest state of a unit has, names only, without the packages inside the folders of apps and VMs */
    public function has(string $unit): string
    {
        $s = $this->w->unit($unit)['states'];
        return $s ? trim($this->w->disk('cd ' . escapeshellarg("Test/$unit/" . end($s)) . ' && find . -type f -not -path "*/.uso-backup/*" | cut -c3- | LC_ALL=C sort | xargs')) : '-';
    }

    public function close(string $what): void
    {
        $said = testsClockUnsupported($this->clock);
        $refused = (string) @file_get_contents("{$this->t}/zfs-refused");
        same("$what: the stand-ins knew every call", ['', ''], [$said, $refused]);
        $this->down();
        $this->w->close($what);
    }

    public function down(): void
    {
        foreach ([$this->oak, $this->elm] as $z) {
            if (preg_match('/^uso[oe]\d+$/', $z)) {
                exec("zpool destroy -f $z 2>/dev/null");
            }
        }
        exec('umount ' . escapeshellarg("{$this->m}/birch") . ' 2>/dev/null');
        check('usb parts: the test\'s pools are gone again', !preg_match('/uso[oe]' . getmypid() . '/', (string) shell_exec('zpool list -H -o name 2>/dev/null')) && !str_contains((string) file_get_contents('/proc/mounts'), $this->t));
    }
}

/** A part away - a locked dataset in a share, an app's own, a pool: held, said, the good states untouched for longer than the retention keeps anything; then «That's intended…», with nothing and with something at its place */
function testUsbPartsHeld(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: a part away - not run here ($no)", true);
        return;
    }
    $set = "[share \"Fotos\"]\nmode = kopia\n[share \"Both\"]\nmode = kopia\n[share \"appdata\"]\nmode = kopia\n[app \"web\"]\nkopia = yes\nfolder = appdata/web\n[app \"duo\"]\nkopia = yes\nfolder = appdata/duo\nfolder = Elmo/duo\n[share \"Elmo\"]\nmode = snapshot\n";
    $f = new UsbParts('held', $set);
    $made = $f->sh("zfs create \$OAK/Fotos && zfs create {$f->enc()} \$OAK/Fotos/secret && zfs create \$OAK/Both && zfs create \$ELM/Both && zfs create \$ELM/Elmo && zfs create \$OAK/appdata && zfs create {$f->enc()} \$OAK/appdata/web"
        . ' && cd $M/oak && mkdir appdata/duo appdata/rest && for i in 1 2 3 4 5 6; do echo $i >Fotos/$i; echo $i >Both/o$i; done; echo s >Fotos/secret/s; echo e >../elm/Both/e; echo w >appdata/web/w; echo d >appdata/duo/d; mkdir ../elm/Elmo/duo; echo l >../elm/Elmo/duo/l; echo r >appdata/rest/r');
    $units = ['Shares/Fotos', 'Shares/Both', 'Shares/appdata', 'Apps/web', 'Apps/duo', 'Shares/UnraidSecretaryOffice'];
    $last = fn () => array_combine($units, array_map(fn ($u) => implode(' ', array_filter($f->last($u), fn ($x) => $x !== null)), $units));
    $f->night(2);
    $good = array_fill_keys($units, 'ok');
    same('usb parts: two good nights - every unit, everything in it', [$good, ['1 2 3 4 5 6 secret/s', 'e o1 o2 o3 o4 o5 o6', 'rest/r', 'UnraidSecretaryOffice/backup/apps/web/manifest.json appdata/web/w']],
        [$last(), [$f->has('Shares/Fotos'), $f->has('Shares/Both'), $f->has('Shares/appdata'), preg_replace('# UnraidSecretaryOffice/backup/apps/web/(?!manifest)\S+#', '', $f->has('Apps/web'))]], $made . $f->out);
    $three = ['Shares/Fotos', 'Shares/Both', 'Apps/web', 'Apps/duo'];
    $was = array_map(fn ($u) => $f->states($u), $three);
    $secret = $f->key("{$f->oak}/Fotos/secret");
    $web = $f->key("{$f->oak}/appdata/web");
    $f->sh('for d in Fotos/secret appdata/web; do zfs unmount $OAK/$d && zfs unload-key $OAK/$d; done; zpool export $ELM');
    $f->disks(null);
    $f->night(4);
    same('usb parts: a dataset locked in a share, an app\'s own locked, a pool taken out - four nights with two states kept: each held with the part\'s name, the rest goes on (the app\'s folder is no part of appdata\'s copy), said once',
        [array_merge($good, ['Shares/Fotos' => "held part_missing {$f->oak}/Fotos/secret", 'Shares/Both' => 'held part_missing elm', 'Apps/web' => "held part_missing {$f->oak}/appdata/web", 'Apps/duo' => 'held part_missing elm']), ['Both', 'Elmo', 'Fotos', 'duo', 'web'], false],
        [$last(), $f->waits(), isset($f->said()['target_files_held'])], $f->out);
    same('usb parts: ... their good states are all there, untouched', [true, $was], [count($was[0]) === 2, array_map(fn ($u) => $f->states($u), $three)], $f->out);

    // who waits for a part is the same for the page's look, the check and the setup's plan: without «main» too an app's own folder is no part of its share's copy
    $f->sh('zfs load-key $OAK/Fotos/secret; zfs mount $OAK/Fotos/secret');
    $look = $f->click('--part-look');
    $rows = array_column((json_decode((string) @file_get_contents("{$f->t}/data/state/parts-held.json"), true) ?: [])['held'] ?? [], 'rows', 'key')[$web] ?? null;
    $of = fn (string $o) => preg_match_all('#' . preg_quote("{$f->oak}/appdata/web", '#') . '[^\n]*?(?:So not backed up: ([^.]*)\.|- ([^\n"]*?) not backed up)#', $o, $m) ? array_values(array_unique(array_map(fn ($a, $b) => $a . $b, $m[1], $m[2]))) : [];
    $check = $f->setup('--check');
    $plan = $f->setup('--plan');
    same('usb parts: ... the look after one is back, the setup\'s check and its plan name the app alone', [['ok' => true, 'held' => 2, 'solved' => 1], ['app:web'], ['web'], ['web']], [$look, $rows, $of($check), $of($plan)],
        implode("\n", preg_grep('/appdata.web/', explode("\n", "$check\n-- plan\n$plan"))));
    $f->sh('zfs unmount $OAK/Fotos/secret && zfs unload-key $OAK/Fotos/secret');

    // «That's intended…»: nothing at its place, then something
    same('usb parts: the click for the dataset in the share', [true, "{$f->oak}/Fotos/secret"], (fn ($j) => [$j['ok'] ?? null, $j['name'] ?? $j])($f->click("--part-accept=$secret")), $f->out);
    $f->night();
    same('usb parts: ... the share goes on without it: a new state, nothing missed and nothing said for it', ['ok', '1 2 3 4 5 6', [], ['Both', 'Elmo', 'duo', 'web']],
        [$last()['Shares/Fotos'], $f->has('Shares/Fotos'), $f->w->record('Shares/Fotos', max($f->w->unit('Shares/Fotos')['states']))['missed'] ?? null,
         $f->waits()], $f->out);
    $f->sh('echo new >$M/oak/Fotos/secret/new');
    $f->night();
    same('usb parts: ... something lies at its place: that is copied', ['ok', '1 2 3 4 5 6 secret/new'], [$last()['Shares/Fotos'], $f->has('Shares/Fotos')], $f->out);
    $app = $f->states('Apps/web');
    $f->click("--part-accept=$web");
    $f->night(3);
    same('usb parts: the app\'s own dataset meant so - no state with only its package, three nights: its whole ones stay, no error', ['left_out appdata/web', $app, false, false],
        [$last()['Apps/web'], $f->states('Apps/web'), isset($f->said()['target_files_held']), isset($f->said()['part_locked'])], $f->out);
    $f->sh('echo anew >$M/oak/appdata/web/anew');
    $f->night();
    same('usb parts: ... the app started anew in the empty folder: that is the app now, it is copied; the state with its old files is still there (a big loss is asked about)', ['ok', true, true],
        [$last()['Apps/web'], str_contains($f->has('Apps/web'), 'appdata/web/anew'), array_intersect_key($app, $f->states('Apps/web')) !== []], $f->out);

    // the pool: one click for both who may wait for it
    $meant = fn () => $f->yes();
    $f->disks('Unmountable: Wrong or no file system');
    same('usb parts: a pool that can\'t be read - no click for it, neither kind', [[false, 'unreadable'], []], [(fn ($j) => [$j['ok'] ?? null, $j['why'] ?? null])($f->click('--part-accept=base:elm')), $meant()], $f->out);
    $f->disks('Unmounted');
    $j = $f->click('--part-accept=base:elm');
    same('usb parts: a pool assigned and not mounted - one click, one line, noted for both, and for the share that lay there alone', [['ok' => true, 'key' => 'base:elm', 'name' => 'elm'], ['base:elm', 'empty:Elmo'], []],
        [$j, $meant(), array_keys((json_decode((string) file_get_contents("{$f->t}/data/state/parts.json"), true) ?: [])['shares']['Both']['on'] ?? ['?' => 1]) === ['oak'] ? [] : 'still noted'], $f->out);
    $f->night();
    $duo = $f->has('Apps/duo');
    same('usb parts: ... the share goes on without it, the app without its folder in a share that was only there; the disk\'s step is fine', ['ok', 'o1 o2 o3 o4 o5 o6', 'ok', [true, false], 'ok'],
        [$last()['Shares/Both'], $f->has('Shares/Both'), $last()['Apps/duo'], [str_contains($duo, 'appdata/duo/d'), str_contains($duo, 'Elmo')], $f->result()], $f->out);
    $was = $f->states('Apps/duo');
    $back = [$f->click('--part-undo=base:elm')['ok'] ?? null, $meant()];
    $f->night();
    same('usb parts: ... taken back: both wait for it again', [[true, []], 'held disk_missing elm', 'held disk_missing elm', true], [$back, $last()['Shares/Both'], $last()['Apps/duo'], $was === $f->states('Apps/duo')], $f->out);

    // everything back
    $f->sh("rm \$M/oak/Fotos/secret/new \$M/oak/appdata/web/anew; for d in Fotos/secret appdata/web; do zfs load-key \$OAK/\$d; zfs mount \$OAK/\$d; done; zpool import -d {$f->t} -o cachefile=none \$ELM");
    $f->disks();
    $f->night();
    same('usb parts: all of it back - the next night is whole by itself', [$good, '1 2 3 4 5 6 secret/s', 'e o1 o2 o3 o4 o5 o6', true], [$last(), $f->has('Shares/Fotos'), $f->has('Shares/Both'), str_contains($f->has('Apps/web'), 'appdata/web/w')], $f->out);

    // no notes: the first run after the update. What was backed up before is known by the engine's own snapshots
    unlink("{$f->t}/data/state/parts.json");
    $was = array_map(fn ($u) => $f->states($u), ['Shares/Fotos', 'Apps/web']);
    $f->sh('for d in Fotos/secret appdata/web; do zfs unmount $OAK/$d && zfs unload-key $OAK/$d; done');
    $f->night();
    same('usb parts: the first night without notes - held all the same, and the disk\'s list says why', [["held part_missing {$f->oak}/Fotos/secret", "held part_missing {$f->oak}/appdata/web", 'ok'], $was],
        [[$last()['Shares/Fotos'], $last()['Apps/web'], $last()['Shares/appdata']], array_map(fn ($u) => $f->states($u), ['Shares/Fotos', 'Apps/web'])], $f->out);
    $f->close('usb parts: a part away');
}

/** A part of the backup place's share away (not the place itself): its copy waits, the apps' with their packages of tonight don't */
function testUsbPartsPlace(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: the place - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('place', "[share \"appdata\"]\nmode = kopia\n[app \"web\"]\nkopia = yes\nfolder = appdata/web\n");
    $f->sh("zfs create \$OAK/appdata && mkdir \$M/oak/appdata/web && echo w >\$M/oak/appdata/web/w && zfs create {$f->enc()} \$OAK/UnraidSecretaryOffice/extra && echo x >\$M/oak/UnraidSecretaryOffice/extra/x");
    $f->night();
    $was = $f->states('Shares/UnraidSecretaryOffice');
    $f->sh('zfs unmount $OAK/UnraidSecretaryOffice/extra && zfs unload-key $OAK/UnraidSecretaryOffice/extra');
    $f->night();
    same('usb parts: a dataset in the backup place\'s share is locked - the place\'s copy is held and stays as it was, the app goes on with its package', [['held', 'part_missing', "{$f->oak}/UnraidSecretaryOffice/extra"], true, ['ok', null, null], 2, true],
        [$f->last('Shares/UnraidSecretaryOffice'), $was !== [] && $was === $f->states('Shares/UnraidSecretaryOffice'), $f->last('Apps/web'), count($f->states('Apps/web')), str_contains($f->has('Apps/web'), 'backup/apps/web/manifest.json')], $f->out);
    $f->close('usb parts: the place');
}

/** A child dataset of a share that can't be mounted tonight: the share and everything in it waits - no app's copy with its package alone */
function testUsbPartsUnmounted(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: not mounted - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('mount', "[share \"appdata\"]\nmode = kopia\n[share \"Fotos\"]\nmode = kopia\n[app \"web\"]\nkopia = yes\nfolder = appdata/web\n");
    $f->sh('zfs create $OAK/appdata && zfs create $OAK/appdata/db && zfs create $OAK/Fotos && mkdir $M/oak/appdata/web && echo w >$M/oak/appdata/web/w && echo d >$M/oak/appdata/db/d && echo f >$M/oak/Fotos/f');
    $f->night();
    $units = ['Shares/appdata', 'Apps/web'];
    $good = array_map(fn ($u) => $f->last($u), $units);
    $was = array_map(fn ($u) => $f->states($u), $units);
    file_put_contents("{$f->t}/nomount", "{$f->oak}/appdata/db@");
    $f->night(3);
    $said = $f->said();
    same('usb parts: a child dataset can\'t be mounted, three nights - the share and the app in it are held, their states as they were, the other share goes on; one error names both',
        [[['ok', null, null], ['ok', null, null]], [['held', 'not_mounted', 'appdata'], ['held', 'not_mounted', 'appdata']], $was, ['ok', null, null], [['share' => 'appdata', 'sources' => 'appdata, web']], false],
        [$good, array_map(fn ($u) => $f->last($u), $units), array_map(fn ($u) => $f->states($u), $units), $f->last('Shares/Fotos'), $said['share_unmounted'] ?? null, isset($said['target_files_held'])], $f->out);
    unlink("{$f->t}/nomount");
    $f->night();
    same('usb parts: ... mounted again: whole again', [['ok', null, null], ['ok', null, null], 'db/d'], [...array_map(fn ($u) => $f->last($u), $units), $f->has('Shares/appdata')], $f->out);
    $f->close('usb parts: not mounted');
}

/** What is nobody's loss and never holds a copy up: a VM set to off and what lies inside its dataset, copies made with zfs send, the storeroom, a share set to off */
function testUsbPartsLeftOut(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: left out - not run here ($no)", true);
        return;
    }
    $set = fn (string $own) => "[share \"Fotos\"]\nmode = kopia\n[share \"domains\"]\nmode = kopia\n[share \"appdata\"]\nmode = kopia\n[share \"Priv\"]\nmode = off\n[vm \"winoff\"]\nmode = off\n"
        . "[vm \"own\"]\n{$own}kopia = yes\nfolder = domains/own\n[app \"half\"]\nkopia = yes\nfolder = appdata/half\nfolder = Priv/half\n";
    $f = new UsbParts('out', $set(''));
    $made = $f->sh('zfs create $OAK/Fotos && zfs create $OAK/Fotos/kid && zfs create $OAK/domains && zfs create $OAK/domains/winoff && zfs create $OAK/domains/winoff/data && zfs create $OAK/domains/own && zfs create $OAK/appdata'
        . ' && cd $M/oak && mkdir -p domains/winon appdata/half Priv/half && for d in domains/winon domains/winoff domains/own; do head -c 400000 /dev/urandom >$d/vdisk1.img; done; head -c 400000 /dev/urandom >domains/winoff/data/d;'
        . ' head -c 400000 /dev/urandom >Fotos/big; head -c 400000 /dev/urandom >Fotos/kid/k; echo h >appdata/half/h; echo p >Priv/half/p');
    $f->vms(['winon' => 'domains/winon/vdisk1.img', 'winoff' => 'domains/winoff/vdisk1.img', 'own' => 'domains/own/vdisk1.img']);
    $miss = fn (string $u) => ($s = $f->w->unit($u)['states']) ? array_column($f->w->record($u, max($s))['missed'] ?? [], 'path') : null;
    $f->night();
    $own = $f->states('VMs/own');
    $had = [$f->last('VMs/own')[0], str_contains($f->has('VMs/own'), 'domains/own/vdisk1.img')];
    $f->settings($set("mode = off\n"));
    $f->night(3);
    same('usb parts: a VM set to off with a dataset inside its own - the share is copied without both, nothing is called missed; one with a source of its own set to off: its good state stays, three nights, none with its package alone; an app without its folder in a share set to off',
        [['ok', true], ['ok', null, null], 'winon/vdisk1.img', [], ['left_out', null, 'domains/own'], $own, ['ok', null, null], 'appdata/half/h', 'ok'],
        [$had, $f->last('Shares/domains'), $f->has('Shares/domains'), $miss('Shares/domains'), $f->last('VMs/own'), $f->states('VMs/own'), $f->last('Apps/half'), $f->has('Apps/half'), $f->result()], $made . $f->out);
    // the same, not mounted; copies made with zfs send: of the share's own dataset, with its mount point, and of one in it, under another name; the storeroom
    $snap = trim($f->sh('zfs list -H -t snapshot -o name -s creation -d 1 $OAK/Fotos/kid | tail -n 1'));
    $made = $f->sh("zfs unmount \$OAK/domains/winoff/data; zfs unmount \$OAK/domains/winoff; zfs snapshot \$OAK/Fotos@c && zfs send \$OAK/Fotos@c | zfs recv -u -o mountpoint=\$M/oak/Fotos \$OAK/save; zfs send $snap | zfs recv -u \$OAK/Fotos/kidcopy; zfs send $snap | zfs recv -u \$OAK/Fotos/kid.aside-20261208-030000;"
        . ' zfs create $OAK/Fotos/.UnraidSecretaryOffice-trash-20261208-0300-x && zfs create $OAK/Fotos/.UnraidSecretaryOffice-trash-20261208-0300-x/in && head -c 400000 /dev/urandom >$M/oak/Fotos/.UnraidSecretaryOffice-trash-20261208-0300-x/in/f;'
        . ' zfs unmount $OAK/Fotos/.UnraidSecretaryOffice-trash-20261208-0300-x/in; zfs list -r -o name,mounted,mountpoint $OAK');
    $f->night();
    same('usb parts: ... its datasets not mounted: the same', [['ok', null, null], 'winon/vdisk1.img', []], [$f->last('Shares/domains'), $f->has('Shares/domains'), $miss('Shares/domains')], $made . $f->out);
    // 2.94 (main's rule, 2.87.3: no guess that a dataset is a copy): the copy of a dataset in the share, with the engine's snapshots on it, holds its
    // share - for the disk too - until the user says it is meant to stay out; the copy beside the share, Mr. Restori's and the storeroom hold nothing
    same('usb parts: an unmounted copy of a dataset in the share (zfs send) - no guess: the share waits for the user\'s word, the disk keeps what it has; the copy beside the share, one Mr. Restori put aside, the storeroom: nothing held for them',
        [['held', 'part_missing', "{$f->oak}/Fotos/kidcopy"], true], [$f->last('Shares/Fotos'), !preg_match('~part_missing[^\n]*(save|aside|trash)~', $f->out)], $made . $f->out);
    $yes = $f->click('--part-accept=' . $f->key("{$f->oak}/Fotos/kidcopy"))['ok'] ?? null;
    $f->night();
    same('usb parts: ... «That\'s intended» for the copy - no hole: the share is copied, nothing is missed', [true, ['ok', null, null], 'big kid/k', []],
        [$yes, $f->last('Shares/Fotos'), $f->has('Shares/Fotos'), $miss('Shares/Fotos')], $made . $f->out);
    // ... and one of another pool that belongs into the share and was never there is named
    $made = $f->sh('zfs create -u -o mountpoint=$M/oak/Fotos/away $ELM/away && zfs mount $ELM/away; head -c 400000 /dev/urandom >$M/oak/Fotos/away/a; zfs unmount $ELM/away; ls -d $M/oak/Fotos/away');
    $f->night();
    same('usb parts: a dataset of another pool that belongs into the share, not mounted and never backed up - the share is copied, and the copy says what is not in it', [['ok', null, null], ['away'], true],
        [$f->last('Shares/Fotos'), $miss('Shares/Fotos'), isset($f->said()['target_files_missed'])], $made . $f->out);
    $f->close('usb parts: left out');
}

/** btrfs subvolumes, which no snapshot can hold: named each night, until the user says they are meant to stay out (sub:…) */
function testUsbPartsSubvolumes(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: subvolumes - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('sub', "[share \"Filme\"]\nmode = kopia\n[app \"tape\"]\nkopia = yes\nfolder = Filme/tape\n[app \"duo\"]\nkopia = yes\nfolder = Filme/duo\nfolder = Filme/duo2\n[vm \"winoff\"]\nmode = off\n");
    $made = $f->sh('cd $M/birch && mkdir -p Filme/a Filme/duo && echo a >Filme/a/a && echo d >Filme/duo/d && for v in sub tape duo2 winoff .UnraidSecretaryOffice-trash-x; do btrfs -q subvolume create Filme/$v && echo $v >Filme/$v/f; done; echo made');
    $f->vms(['winoff' => 'Filme/winoff/f']);
    $miss = fn () => ($s = $f->w->unit('Shares/Filme')['states']) ? array_column($f->w->record('Shares/Filme', max($s))['missed'] ?? [], 'path') : null;
    $f->night();
    same('usb parts: subvolumes - the one in the share is named, not the folder of a VM set to off or what was put away; an app with one gets no state', [['ok', null, null], ['sub'], ['failed', 'not_in_snapshot', 'Filme/tape'], 'failed', true],
        [$f->last('Shares/Filme'), $miss(), (fn ($l) => [$l[0], $l[1], 'Filme/tape'])($f->last('Apps/tape')), $f->last('Apps/duo')[0], isset($f->said()['not_held_subvol'])], $made . $f->out);
    $j = $f->click('--part-accept=' . implode(',', array_map(fn ($v) => $f->sub("Filme/$v"), ['sub', 'tape', 'duo2'])));
    $f->night();
    same('usb parts: ... meant so: the share is copied and nothing is missed, the app that is only that one is left alone, the other one copied without it; no code for any of it',
        [true, ['ok', null, null], [], ['left_out', null, 'Filme/tape'], ['ok', null, null], 'Filme/duo/d', []],
        [$j['ok'] ?? $j, $f->last('Shares/Filme'), $miss(), $f->last('Apps/tape'), $f->last('Apps/duo'), $f->has('Apps/duo'), array_values(array_intersect($f->codes(), ['not_held_subvol', 'target_files_missed', 'target_files_held', 'target_files_incomplete']))], $f->out);
    $f->click('--part-undo=' . $f->sub('Filme/sub'));
    $f->night();
    same('usb parts: ... taken back: named again', [['sub'], true], [$miss(), isset($f->said()['target_files_missed'])], $f->out);
    $f->close('usb parts: subvolumes');
}

/** The look at the disks comes before the run has its name and its log: whatever it says or can't write, the run is made - also on a server without a USB disk */
function testUsbPartsLook(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: the look - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('look', "[share \"Both\"]\nmode = kopia\n");
    $f->sh('zfs create $OAK/Both && zfs create $ELM/Both && echo o >$M/oak/Both/o && echo e >$M/elm/Both/e');
    unlink("{$f->t}/data/targets.ini");
    // a night's run: was it made (its id, its result), does its log hold the line once, after the run's own first one
    $night = function (string $line) use ($f): array {
        [$rc] = $f->night();
        $s = json_decode((string) @file_get_contents("{$f->t}/data/state/status.json"), true) ?: [];
        $log = (string) @file_get_contents("{$f->t}/data/logs/run-" . ($s['run'] ?? '-') . '.log');
        $snap = trim($f->sh('zfs list -H -t snapshot -o name -s creation -d 1 $OAK/Both | tail -n 1'));
        return [$rc, $s['result'] ?? null, $snap === "{$f->oak}/Both@uso-backup-" . ($s['run'] ?? '-'), substr_count($log, $line), (int) strpos($log, $line) > (int) strpos($log, '====')];
    };
    $made = fn (int $n) => [0, 'ok', true, $n, $n > 0];
    $first = $night('nothing of this kind');
    $f->sh('zpool export $ELM');
    $f->disks('Unmounted');
    $f->night();
    $yes = $f->click('--part-accept=base:elm')['ok'] ?? null;
    $gone = $night('nothing of this kind');
    $f->sh("zpool import -d {$f->t} -o cachefile=none \$ELM");
    $f->disks();
    $line = 'elm mounted again - «That\'s intended…» for it is over';
    same('usb parts: without a USB disk, a pool the user said is meant to be away is mounted again right before the run - it is made and says so', [$made(0), true, $made(0), $made(1)], [$first, $yes, $gone, $night($line)], $f->out);
    $line = '(which disks this server has could not be noted)';
    $f->sh("cd {$f->t}/data/state && rm -f disks-seen.* && mkdir disks-seen.lock");
    same('usb parts: ... its memory of the disks can\'t be written: every night is made, with a line in its log', [$made(1), $made(1)], [$night($line), $night($line)], $f->out);
    $f->close('usb parts: the look');
}

/** A share deleted or renamed in Unraid, its dataset destroyed, an app's folder deleted: nobody said anything - held, by name, until the click; the others go on */
function testUsbPartsGone(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: gone - not run here ($no)", true);
        return;
    }
    $fotos = "[share \"Fotos\"]\nmode = kopia\n[share \"appdata\"]\nmode = kopia\n[share \"Both\"]\nmode = kopia\n[app \"duo\"]\nkopia = yes\nfolder = appdata/duo\nfolder = Elmo/duo\n[app \"tri\"]\nkopia = yes\nfolder = appdata/tri\nfolder = Both/tri\n";
    $f = new UsbParts('gone', "{$fotos}[share \"Elmo\"]\nmode = snapshot\nid = zfs:1\n[share \"Solo\"]\nmode = kopia\nid = zfs:2\n");
    $make = 'zfs create $ELM/Solo; for i in 1 2 3; do echo $i >$M/elm/Solo/s$i; done';
    $made = $f->sh("zfs create \$OAK/Fotos && zfs create \$OAK/appdata && zfs create \$OAK/Both && zfs create \$ELM/Elmo && $make; cd \$M/oak && mkdir appdata/duo appdata/tri Both/tri ../elm/Elmo/duo"
        . ' && for i in 1 2 3 4 5 6; do echo $i >appdata/duo/c$i; done; echo l >../elm/Elmo/duo/l; echo c >appdata/tri/c; echo t >Both/tri/t; echo b >Both/b; echo f >Fotos/f');
    file_put_contents("{$f->t}/shares/Solo.cfg", "shareUseCache=\"only\"\nshareCachePool=\"elm\"\n");
    $apps = ['Apps/duo', 'Apps/tri', 'Shares/Solo'];
    $last = fn (array $u) => array_map(fn ($x) => rtrim(implode(' ', $f->last($x))), $u);
    $has = fn (string $u) => preg_replace('# ?UnraidSecretaryOffice/backup/\S+#', '', $f->has($u));
    $f->night(2);
    $was = array_map(fn ($u) => $f->states($u), $apps);
    same('usb parts: two good nights, the apps with both their folders', [['ok', 'ok', 'ok'], [2, 2, 2], 'Elmo/duo/l appdata/duo/c1 appdata/duo/c2 appdata/duo/c3 appdata/duo/c4 appdata/duo/c5 appdata/duo/c6', 'Both/tri/t appdata/tri/c'],
        [$last($apps), array_map('count', $was), $has('Apps/duo'), $has('Apps/tri')], $made . $f->out);

    $f->sh('zfs rename $ELM/Elmo $ELM/Elmo2; zfs destroy -r $ELM/Solo; rm -r $M/oak/Both/tri; rmdir $M/elm/Elmo $M/elm/Solo');
    rename("{$f->t}/shares/Elmo.cfg", "{$f->t}/shares/Elmo2.cfg");
    $runs = [];
    for ($i = 0; $i < 3; $i++) {
        $runs[] = [$f->night()[0], $f->result(), count($f->said()['target_files_held'] ?? [])];
    }
    same('usb parts: a share renamed, another one\'s dataset destroyed, an app\'s folder deleted, three nights with two states kept - held with what is gone; the other shares and the place are copied, the run goes to its end',
        [array_fill(0, 3, [1, 'warnings', 3]), ['held gone Elmo', 'held gone Both/tri', 'held gone Solo'], ['ok', 'ok', 'ok', 'ok']],
        [$runs, $last($apps), $last(['Shares/Fotos', 'Shares/appdata', 'Shares/Both', 'Shares/UnraidSecretaryOffice'])], $f->out);
    same('usb parts: ... their whole states are all there, untouched', $was, array_map(fn ($u) => $f->states($u), $apps), $f->out);

    $click = fn (string $k) => (fn ($j) => ($j['ok'] ?? null) === true ? $j['name'] ?? null : $j['why'] ?? $j)($f->click("--part-accept=empty:$k"));
    same('usb parts: the click takes what was named, and nothing else', ['Elmo', 'Both/tri', 'Solo', 'not_missing', 'not_missing', ['empty:Both/tri', 'empty:Elmo', 'empty:Solo']],
        [$click('Elmo'), $click('Both/tri'), $click('Solo'), $click('Elmo/duo'), $click('Fotos'), $f->yes()], $f->out);
    $f->night();
    same('usb parts: ... the apps go on with their other folders, nothing is suspicious or said; the share that is nowhere gets no state, its whole ones stay',
        [['ok', 'ok', 'left_out  Solo'], 'appdata/duo/c1 appdata/duo/c2 appdata/duo/c3 appdata/duo/c4 appdata/duo/c5 appdata/duo/c6', 'appdata/tri/c', $was[2], 'ok', false, null],
        [$last($apps), $has('Apps/duo'), $has('Apps/tri'), $f->states('Shares/Solo'), $f->result(), isset($f->said()['target_files_held']), $f->w->record('Apps/duo', max($f->w->unit('Apps/duo')['states']))['suspect'] ?? null], $f->out);

    $f->sh("zfs rename \$ELM/Elmo2 \$ELM/Elmo; $make; mkdir \$M/oak/Both/tri; echo t2 >\$M/oak/Both/tri/t2");
    rename("{$f->t}/shares/Elmo2.cfg", "{$f->t}/shares/Elmo.cfg");
    $f->night();
    same('usb parts: all of it there again - copied, and each yes is over', [['ok', 'ok', 'ok'], true, 'Both/tri/t2 appdata/tri/c', 's1 s2 s3', []],
        [$last($apps), str_starts_with((string) $has('Apps/duo'), 'Elmo/duo/l '), $has('Apps/tri'), $f->has('Shares/Solo'), $f->yes()], $f->out);
    $f->sh('zfs destroy -r $ELM/Elmo; zfs destroy -r $ELM/Solo; rmdir $M/elm/Elmo $M/elm/Solo');
    unlink("{$f->t}/shares/Elmo.cfg");
    unlink("{$f->t}/shares/Solo.cfg");
    $f->night();
    $held = $last($apps);
    $solo = $f->states('Shares/Solo');
    $f->settings($fotos);
    $f->night();
    same('usb parts: both shares deleted in Unraid: held anew - and taken out of the setup too: nothing is held, no click asked for; the share\'s states stay',
        [['held gone Elmo', 'ok', 'held gone Solo'], 'ok', 'ok', false, [], $solo], [$held, $last(['Apps/duo'])[0], $f->result(), isset($f->said()['target_files_held']), $f->yes(), $f->states('Shares/Solo')], $f->out);
    $f->close('usb parts: gone');
}

/** The one click for a pool that is gone is the yes for what lay there alone - an app's folder in a share that lies elsewhere too - and ends with it */
function testUsbPartsPoolGone(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: the pool gone - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('pool', "[share \"Both\"]\nmode = kopia\n[share \"Elmo\"]\nmode = kopia\n[share \"appdata\"]\nmode = kopia\n[app \"duo\"]\nkopia = yes\nfolder = appdata/duo\nfolder = Both/duo\n[app \"two\"]\nkopia = yes\nfolder = Both/two\n");
    $f->sh('zfs create $OAK/Both && zfs create $ELM/Both && zfs create $ELM/Elmo && zfs create $OAK/appdata && cd $M/oak && mkdir appdata/duo ../elm/Both/duo Both/two ../elm/Both/two && for i in 1 2 3 4 5 6; do echo $i >Both/o$i; echo $i >appdata/duo/c$i; done; echo l >../elm/Both/duo/l; echo x >../elm/Elmo/x; echo o >Both/two/o; echo e >../elm/Both/two/e');
    $units = ['Shares/Both', 'Shares/Elmo', 'Apps/duo', 'Apps/two'];
    $last = fn () => array_map(fn ($x) => rtrim(implode(' ', $f->last($x))), $units);
    $has = fn (string $u) => preg_replace('# ?UnraidSecretaryOffice/backup/\S+#', '', $f->has($u));
    $f->night(2);
    $whole = [$has('Apps/duo'), $has('Apps/two')];
    foreach ([null => 'taken out of Unraid', 'Unmounted' => 'assigned and not mounted'] as $how => $say) {
        $f->sh('zpool export $ELM');
        $f->disks($how === '' ? null : $how);
        $f->night();
        $held = $last();
        $elmo = $f->states('Shares/Elmo');
        $now = fn () => [md5((string) @file_get_contents("{$f->t}/data/state/parts.json")), array_column((json_decode((string) @file_get_contents("{$f->t}/data/state/parts-held.json"), true) ?: [])['held'] ?? [], 'key'), $f->yes()];
        $before = $now();
        $no = [];
        foreach (['meant-empty.json', 'parts.json'] as $file) {
            file_put_contents("{$f->t}/nomv", $file);
            $no[] = [$f->click('--part-accept=base:elm'), $now() === $before];
            unlink("{$f->t}/nomv");
        }
        same("usb parts: a pool $say, and one of the two notes of the click can't be written - «write», and nothing is taken by either", [['base:elm'], [], array_fill(0, 2, [['ok' => false, 'why' => 'write'], true])], [$before[1], $before[2], $no], $f->out);
        $j = $f->click('--part-accept=base:elm');
        $yes = $f->yes();
        $f->night();
        same("usb parts: a pool $say - one click, and the share and both apps go on without it, also the one whose second folder was only there; the share that lay there alone keeps its states",
            [array_fill(0, 4, 'held part_missing elm'), ['ok' => true, 'key' => 'base:elm', 'name' => 'elm'], ['base:elm', 'empty:Both/duo', 'empty:Elmo'], ['ok', 'left_out  Elmo', 'ok', 'ok'], ['appdata/duo/c1 appdata/duo/c2 appdata/duo/c3 appdata/duo/c4 appdata/duo/c5 appdata/duo/c6', 'Both/two/o'], $elmo, 'ok'],
            [$held, $j, $yes, $last(), [$has('Apps/duo'), $has('Apps/two')], $f->states('Shares/Elmo'), $f->result()], $f->out);
        if ($how === '') {
            $back = $f->click('--part-undo=base:elm')['ok'] ?? null;
            $was = $f->states('Apps/duo');
            $f->night();
            same('usb parts: ... taken back: the app waits for its folder, by name', [true, [], 'held gone Both/duo', $was], [$back, $f->yes(), $last()[2], $f->states('Apps/duo')], $f->out);
        }
        $f->sh("zpool import -d {$f->t} -o cachefile=none \$ELM");
        $f->disks();
        $f->night();
        same("usb parts: ... the pool is back: whole again by itself, no yes left", [array_fill(0, 4, 'ok'), $whole, []], [$last(), [$has('Apps/duo'), $has('Apps/two')], $f->yes()], $f->out);
    }
    $f->close('usb parts: the pool gone');
}

/** The yes for an emptied share or folder ends with the first state that has files of it, also when the disk slept at the run's start: the next emptying is asked about */
function testUsbPartsMeantOver(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: a yes that is over - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('over', "[share \"Fotos\"]\nmode = kopia\n[share \"appdata\"]\nmode = snapshot\n[app \"duo\"]\nkopia = yes\nfolder = appdata/duo\nfolder = appdata/two\n");
    $units = ['Shares/Fotos', 'Apps/duo'];
    $last = fn () => array_map(fn ($x) => rtrim(implode(' ', $f->last($x))), $units);
    $f->sh('zfs create $OAK/Fotos && zfs create $OAK/appdata && cd $M/oak && mkdir appdata/duo appdata/two && for i in 1 2 3; do echo $i >Fotos/$i; echo $i >appdata/duo/$i; echo $i >appdata/two/$i; done');
    $out = 'mkdir -p $M/x/f $M/x/t; mv $M/oak/Fotos/* $M/x/f; mv $M/oak/appdata/two/* $M/x/t';
    $in = 'mv $M/x/f/* $M/oak/Fotos; mv $M/x/t/* $M/oak/appdata/two';
    $f->night();
    $f->sh($out);
    $f->night();
    $held = $last();
    $said = [$f->click('--part-accept=empty:Fotos')['ok'] ?? null, $f->click('--part-accept=empty:appdata/two')['ok'] ?? null];
    $f->night();
    same('usb parts: a share and an app\'s folder emptied - held, meant so, copied empty', [['held empty Fotos', 'held empty appdata/two'], [true, true], ['ok', 'ok'], '', ['empty:Fotos', 'empty:appdata/two']],
        [$held, $said, $last(), $f->has('Shares/Fotos'), $f->yes()], $f->out);
    $sleep = fn (bool $s) => $f->w->disks(['oak' => ['fsStatus' => 'Mounted', 'spundown' => $s ? '1' : '0'], 'birch' => 'Mounted', 'elm' => 'Mounted']);
    $f->sh($in);
    $sleep(true);
    $f->night();
    same('usb parts: ... full again while the pool sleeps at the run\'s start: copied, and the yes is over', [['ok', 'ok'], '1 2 3', []], [$last(), $f->has('Shares/Fotos'), $f->yes()], $f->out);
    $f->sh($out);
    $sleep(false);
    $was = array_map(fn ($u) => $f->states($u), $units);
    $f->night(2);
    same('usb parts: ... emptied once more: asked anew, the states with files stay', [['held empty Fotos', 'held empty appdata/two'], $was], [$last(), array_map(fn ($u) => $f->states($u), $units)], $f->out);
    $f->close('usb parts: a yes that is over');
}

/** A share set to off has no notes any more: a pool taken out meanwhile is told by the last state's own record - the new state is suspicious, the whole ones stay */
function testUsbPartsOffMeanwhile(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: off meanwhile - not run here ($no)", true);
        return;
    }
    $set = fn (string $m) => "[share \"Both\"]\nmode = $m\n[share \"Fotos\"]\nmode = kopia\n";
    $f = new UsbParts('off', $set('kopia'));
    $f->sh('zfs create $OAK/Fotos && zfs create $OAK/Both && zfs create $ELM/Both && cd $M/oak && echo f >Fotos/f; for i in 1 2 3 4 5 6; do echo $i >Both/o$i; done; echo e >../elm/Both/e');
    $f->night(2);
    $was = $f->states('Shares/Both');
    $f->settings($set('off'));
    $f->night();
    $f->sh('zpool export $ELM');
    $f->disks(null);
    $f->night();
    $f->settings($set('kopia'));
    $f->night(3);
    $now = $f->states('Shares/Both');
    $new = array_map('basename', array_keys(array_diff_key($now, $was)));
    sort($new);
    same('usb parts: a share off for a while, its second pool taken out meanwhile, on again for three nights - the first state without it is suspicious, and the whole ones are all there',
        [2, [], ['disk'], 'ok'], [count($was), array_diff_assoc($was, $now), $f->w->record('Shares/Both', $new[0] ?? '-')['suspect']['why'] ?? null, $f->last('Shares/Both')[0] ?? null], json_encode([$was, $now]) . $f->out);
    $f->sh("zpool import -d {$f->t} -o cachefile=none \$ELM");
    $f->close('usb parts: off meanwhile');
}

/** An accepted part with new files at its place, and its share can't be mounted one night: nobody sees what lies there - the app waits, no state without them */
function testUsbPartsNotMounted(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: not mounted - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('nomount', "[share \"Fotos\"]\nmode = snapshot\n[share \"appdata\"]\nmode = snapshot\n[app \"duo\"]\nkopia = yes\nfolder = appdata/duo\nfolder = Fotos/pics\n");
    $has = fn () => preg_replace('# ?UnraidSecretaryOffice/backup/\S+#', '', $f->has('Apps/duo'));
    $f->sh("zfs create \$OAK/Fotos && zfs create {$f->enc()} \$OAK/Fotos/pics && zfs create \$OAK/appdata && mkdir \$M/oak/appdata/duo && cd \$M/oak && for i in 1 2 3 4 5 6; do echo \$i >appdata/duo/c\$i; done; echo f >Fotos/f; echo p >Fotos/pics/p");
    $f->night();
    $f->sh('zfs unmount $OAK/Fotos/pics && zfs unload-key $OAK/Fotos/pics');
    $f->night();
    $held = $f->last('Apps/duo')[0] ?? null;
    $ok = $f->click('--part-accept=' . $f->key("{$f->oak}/Fotos/pics"))['ok'] ?? null;
    $f->sh('echo n >$M/oak/Fotos/pics/new');
    $f->night(2);
    $want = 'Fotos/pics/new appdata/duo/c1 appdata/duo/c2 appdata/duo/c3 appdata/duo/c4 appdata/duo/c5 appdata/duo/c6';
    same('usb parts: a locked part accepted, new files at its place - copied', ['held', true, 'ok', $want], [$held, $ok, $f->last('Apps/duo')[0] ?? null, $has()], $f->out);
    $was = $f->states('Apps/duo');
    file_put_contents("{$f->t}/nomount", "{$f->oak}/Fotos@");
    $f->night(2);
    same('usb parts: ... the share can\'t be mounted for two nights: the app waits, its states stay', [['held', 'not_mounted', 'Fotos'], $was, $want], [$f->last('Apps/duo'), $f->states('Apps/duo'), $has()], $f->out);
    unlink("{$f->t}/nomount");
    $f->close('usb parts: not mounted');
}

/** Shares that are plain folders in the root dataset of the same pool (engine 2.87.1): its snapshot is mounted once, and the copy of each of them is whole */
function testUsbPartsRoot(): void
{
    if (($no = UsbParts::needs()) !== '') {
        check("usb parts: root - not run here ($no)", true);
        return;
    }
    $f = new UsbParts('root', "[share \"docs\"]\nmode = kopia\n[share \"kids\"]\nmode = kopia\n[share \"more\"]\nmode = kopia\n[app \"notes\"]\nkopia = yes\nfolder = kids/notes\n");
    foreach (['docs' => '', 'kids' => '', 'more' => 'elm'] as $s => $second) {
        file_put_contents("{$f->t}/shares/$s.cfg", "shareUseCache=\"prefer\"\nshareCachePool=\"oak\"\nshareCachePool2=\"$second\"\n");
    }
    $f->sh('cd $M/oak && mkdir -p docs/deep kids/notes more ../elm/more && echo 1 >docs/d1; echo 2 >docs/deep/d2; echo k >kids/k; echo n >kids/notes/n; echo o >more/o; echo e >../elm/more/e');
    $units = ['Shares/docs', 'Shares/kids', 'Shares/more', 'Apps/notes'];
    $all = fn () => array_map(fn ($u) => [$f->last($u)[0] ?? null, preg_replace('# ?UnraidSecretaryOffice/backup/\S+#', '', (string) $f->has($u)), count($f->states($u))], $units);
    $want = fn (int $n, string $new) => [['ok', "d1 deep/d2$new", $n], ['ok', 'k', $n], ['ok', 'e o', $n], ['ok', 'kids/notes/n', $n]];
    $f->night();
    same('usb parts: two shares that are plain folders in the pool\'s root dataset, a third with a part in each of two pools\' roots, an app in the second with a copy of its own - all whole', [$want(1, ''), 'ok'], [$all(), $f->result()], $f->out);
    $f->sh('echo 3 >$M/oak/docs/e3');
    $f->night();
    same('usb parts: ... and the night after, with a new file', [$want(2, ' e3'), 'ok'], [$all(), $f->result()], $f->out);
    $f->close('usb parts: root');
}
