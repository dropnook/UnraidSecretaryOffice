<?php
declare(strict_types=1);

/*
 * The unencrypted USB disk as a backup target (kind usb, mode files; release 2.0.0, engine 2.92) - the ground: who it is
 * (fs_uuid, the marker's mode and folder), what is planned for it without Docker and without Kopia, how its disk is
 * mounted, and that an office which can't write such copies yet never touches it and says so. Required by tests/run.php;
 * its part is `usbfiles`. The copies themselves (backup/lib/files.sh, engine 2.93): usb-write-tests.php - the runs here use a stand-in for it.
 */

/** Bash with the engine's library: stand-ins in $tmp/bin, its own data folder, $pre before the library is read */
function usbFilesSh(string $tmp, string $script, string $pre = ''): string
{
    $lib = escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh');
    $env = "PATH=$tmp/bin:\$PATH UB_DATA=$tmp/data UB_SETTINGS=$tmp/settings.ini UB_NO_NOTIFY=1 $pre;";
    return trim((string) shell_exec('bash -c ' . escapeshellarg("export $env source $lib >/dev/null 2>&1; LOG_FILE=/dev/null; $script") . ' 2>&1'));
}

/** A fresh folder for a test */
function usbFilesTmp(string $name): string
{
    $tmp = (string) realpath(sys_get_temp_dir()) . "/office-tests-usbfiles-$name-" . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    foreach (["$tmp/bin", "$tmp/data/state"] as $d) {
        @mkdir($d, 0700, true);
    }
    return $tmp;
}

/** Commands with a limit that really end: the engine's ub_left_run, the agent's runAll() */
function testLeftRun(): void
{
    if (!is_readable('/proc/uptime')) {
        check('left run: needs /proc - not run here', true);
        return;
    }
    $tmp = usbFilesTmp('left');
    $t0 = hrtime(true);
    same('ub_left_run: ended by its limit (124, nothing left); its output added to the file; its own exit code; nothing read from stdin',
        ['limit=124 left=[]', 'ran=0 before,hi', 'failed=7', 'stdin=0 []'],
        explode("\n", usbFilesSh($tmp, "O=$tmp/out; ub_left_run 1 \$O sleep 31; echo \"limit=\$? left=[\$UB_LEFT_PID]\"; echo before >\$O;"
            . ' ub_left_run 20 $O echo hi; echo "ran=$? $(paste -sd, $O)"; ub_left_run 20 /dev/null bash -c "exit 7"; echo "failed=$?"; : >$O;'
            . ' echo typed | { ub_left_run 20 $O cat; echo "stdin=$? [$(cat $O)]"; }')));
    check('ub_left_run: the limit is kept (about 1 s, no wait after it)', (hrtime(true) - $t0) / 1e9 < 8);
    // a process no signal ends (kill does nothing here): left behind, named, never waited for - and it holds neither the engine's lock nor the target's
    $t0 = hrtime(true);
    $out = usbFilesSh($tmp, "exec 9>$tmp/lock 8>$tmp/busy; flock -n 9; flock -n 8; kill() { :; }; ub_left_run 1 /dev/null sleep 32; rc=\$?; p=\$UB_LEFT_PID; unset -f kill;"
        . ' alive=no; [[ "$(tr "\0" " " </proc/$p/cmdline)" == "sleep 32 " ]] && alive=yes;'
        . " exec 9>&- 8>&-; flock -n $tmp/lock true && l=free || l=held; flock -n $tmp/busy true && b=free || b=held; kill -9 \$p; echo \"\$rc alive=\$alive lock=\$l busy=\$b\"");
    same('ub_left_run: what SIGKILL does not end is left behind (125, its pid) and holds no lock of the engine', '125 alive=yes lock=free busy=free', $out);
    check('ub_left_run: ... two seconds after its limit, not at its end', (hrtime(true) - $t0) / 1e9 < 10);

    // the agent: a command past its limit is killed and gone; one still there after RUN_DIE_WAIT would be left (runDied())
    $t0 = hrtime(true);
    $r = run(['sleep', '33'], 1);
    check('runAll: a command past its limit is ended (124), nothing left behind', $r[0] === 124 && (hrtime(true) - $t0) / 1e9 < 5 && !str_contains($r[2], 'left behind'), json_encode($r));
    $p = proc_open(['sleep', '34'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    $t0 = hrtime(true);
    $alive = runDied($p);
    $took = (hrtime(true) - $t0) / 1e9;
    $GLOBALS['runLeft'] = [$p];
    runLeftSweep();
    $kept = count($GLOBALS['runLeft']);
    proc_terminate($p, 9);
    $dead = runDied($p);
    runLeftSweep();
    same('runAll: one that does not die is looked at for RUN_DIE_WAIT seconds, kept aside, and let go of once it is gone',
        [false, true, 1, true, 0], [$alive, $took >= RUN_DIE_WAIT && $took < RUN_DIE_WAIT + 2, $kept, $dead, count($GLOBALS['runLeft'])]);
    unset($GLOBALS['runLeft']);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** targets.ini: an unencrypted target by fs_uuid and folder - the engine and the office with one verdict */
function testUsbFilesIni(): void
{
    $tmp = usbFilesTmp('ini');
    $t = fn (string $id, string $keys) => "[target \"$id\"]\nkind = usb\nmode = files\n$keys\n";
    file_put_contents("$tmp/targets.ini", $t('a0000001', "name = Open\nfs_uuid = aaaa-0001\nfolder = Tower\nkeep = 7 4 6")
        . $t('a0000002', "fs_uuid = aaaa-0002\nfolder = Tower")                  // keep: the default
        . $t('a0000003', 'folder = Tower')                                      // no fs_uuid
        . $t('a0000004', 'fs_uuid = aaaa-0004')                                 // no folder
        . $t('a0000005', "fs_uuid = aaaa-0005\nfolder = ..")
        . $t('a0000006', "fs_uuid = aaaa-0006\nfolder = a/b")
        . $t('a0000007', "fs_uuid = aaaa-0007\nfolder = .hidden")
        . $t('a0000008', "fs_uuid = aaaa-0008\nfolder = Tower\nkeep = 0 0 0")     // would prune everything
        . $t('a0000009', "fs_uuid = aaaa-0009\nfolder = Tower\nkeep = all")
        . $t('a000000a', "fs_uuid = AAAA-0001\nfolder = Other")                  // the first one's disk
        . $t('a000000b', 'pool_guid = 123456789')                               // what a pool would have been
        . "[target \"a000000c\"]\nkind = usb\nmode = kopia\nconfig = /config/uso-a000000c.config\nrepo = 5e0c111122223333\nfs_uuid = aaaa-0001\n");
    $want = 'a0000001=ok a0000002=ok a0000003=invalid a0000004=invalid a0000005=invalid a0000006=invalid a0000007=invalid a0000008=invalid a0000009=invalid '
        . 'a000000a=duplicate a000000b=invalid a000000c=ok';
    $php = backupReadTargets("$tmp/targets.ini");
    same('targets.ini (files): known by fs_uuid and one safe folder name; a retention that can\'t be read is never guessed; one disk, two unencrypted targets: the second not; '
        . 'the engine and the office say the same; counted apart from the Kopia targets',
        [$want, $want, 'files=2 kopia=1'],
        [usbFilesSh($tmp, "targets_load $tmp/targets.ini; for id in \"\${TGT_IDS[@]}\"; do printf '%s=%s ' \"\$id\" \"\${TGT_PROBLEM[\$id]:-ok}\"; done"),
         implode(' ', array_map(fn ($id, $x) => "$id=" . ($x['problem'] ?? 'ok'), array_keys($php), $php)),
         usbFilesSh($tmp, "targets_load $tmp/targets.ini; echo \"files=\$TGT_FILES_N kopia=\$TGT_KOPIA_N\"")]);
    // «any whole target»: a server whose only target is an unencrypted disk plans like one with Kopia; a broken or missing one plans nothing
    $one = "$tmp/one.ini";
    file_put_contents($one, $t('a0000001', "fs_uuid = aaaa-0001\nfolder = Tower"));
    file_put_contents("$tmp/bad.ini", $t('a0000001', 'fs_uuid = aaaa-0001'));
    $any = fn (string $f, string $k = 'no') => usbFilesSh($tmp, "KOPIA_ENABLED=$k; targets_load $f; copies_any && echo yes || echo no");
    same('any whole target: an unencrypted one alone, «main» alone; not one that isn\'t whole, not nothing', ['yes', 'yes', 'no', 'no'],
        [$any($one), $any("$tmp/none.ini", 'yes'), $any("$tmp/bad.ini"), $any("$tmp/none.ini")]);
    same('kopia context: none for an unencrypted target - refused, the context stays «main»\'s, no state folder is made',
        ['rc=1 main', false], [usbFilesSh($tmp, "targets_load $one; kopia_target_use a0000001; echo \"rc=\$? \$KOPIA_TGT\""), is_dir("$tmp/data/state/target-a0000001")]);
    // one rule, two sides
    same('one rule on both sides: the folder\'s name, the mount options, the default retention', ['Tower Tower-2 my.box', TARGET_MOUNT_OPTS, TARGET_KEEP, trim(TARGET_FOLDER_RE, '/D')],
        explode("\n", usbFilesSh($tmp, 'o=""; for f in Tower Tower-2 my.box . .. a/b "a b" "" -x; do [[ "$f" =~ $UB_TGT_FOLDER_RE ]] && o+="$f "; done; echo "${o% }"; echo "$UB_TGT_MOUNT_OPTS"; echo "$UB_TGT_KEEP"; echo "$UB_TGT_FOLDER_RE"')));
    same('the server\'s name as its folder: kept where it is one safe name, made one where not, never the repository\'s folder',
        ['Tower', 'my.box', 'M-nchen-NAS', 'hidden', 'Server', 'Server', 'Kopia-server', 63],
        [targetFolderName('Tower'), targetFolderName('my.box'), targetFolderName('München NAS'), targetFolderName('..hidden'), targetFolderName('..'), targetFolderName(''),
         targetFolderName('Kopia'), strlen(targetFolderName(str_repeat('x', 200)))]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** Every mount of a target's disk: nosymfollow - and no command that could wait for ever for a mount, an unmount, a sync */
function testUsbFilesMounts(): void
{
    $found = $bad = [];
    $files = array_merge(glob(OFFICE_DIR . '/backup/*.sh') ?: [], glob(OFFICE_DIR . '/backup/lib/*.sh') ?: [], glob(OFFICE_DIR . '/plugin/scripts/*.sh') ?: [],
        glob(OFFICE_DIR . '/agent/*.php') ?: [], glob(OFFICE_DIR . '/agent/lib/*.php') ?: [], glob(OFFICE_DIR . '/agent/desks/*.php') ?: []);
    foreach ($files as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $i => $l) {
            if (preg_match('/^\s*(#|\*|\/\/)/', $l) || !preg_match('/\bmount\b.*-t\W+xfs\b/', $l)) {
                continue;
            }
            $found[] = basename($f);
            if (!preg_match('/UB_TGT_MOUNT_OPTS|TARGET_MOUNT_OPTS/', $l)) {
                $bad[] = basename($f) . ':' . ($i + 1) . ': ' . trim($l);
            }
        }
    }
    sort($found);
    same('mounts: every mount of a target\'s disk (the engine\'s, the office\'s, the look\'s) takes the one set of options', [['common.sh', 'targetdisk.php', 'targetkopia.php'], []], [$found, $bad]);
    same('mounts: that set - no device nodes, no set-uid, nothing executed, no link followed', ['noatime', 'nodev', 'nosuid', 'noexec', 'nosymfollow'], explode(',', TARGET_MOUNT_OPTS));
    $s = (string) file_get_contents(OFFICE_DIR . '/backup/lib/common.sh');
    preg_match('/\ntarget_unmount\(\) \{.*?\n\}\n/s', $s, $m);
    check('mounts: the engine\'s unmount and its mount of a target\'s disk go through ub_left_run, never `timeout`',
        substr_count($m[0] ?? '', 'ub_left_run') === 3 && !str_contains($m[0] ?? 'timeout', 'timeout ') && !preg_match('/timeout[^\n]* mount -t xfs/', $s));
    // the mounts file's word
    $tmp = usbFilesTmp('mounts');
    $safe = 'rw,nosuid,nodev,noexec,noatime,nosymfollow,attr2,inode64,logbufs=8,noquota';
    $bad = [];
    foreach ([[$safe, true, false], [str_replace('rw,', 'ro,', $safe), false, true], [str_replace(',nosymfollow', '', $safe), false, false],
              [str_replace('nodev,', '', $safe), false, false], ['rw', false, false]] as [$opts, $rw, $ro]) {
        file_put_contents("$tmp/mounts", "/dev/sdx1 $tmp/m xfs $safe 0 0\n/dev/sdx1 $tmp/m xfs $opts 0 0\n");         // the last word counts
        $e = usbFilesSh($tmp, "target_mount_safe $tmp/m && echo yes || echo no", "UB_MOUNTS_FILE=$tmp/mounts");
        $a = [targetMountSafe("$tmp/m", false, ['mounts' => "$tmp/mounts"]), targetMountSafe("$tmp/m", true, ['mounts' => "$tmp/mounts"])];
        if ($e !== ($rw ? 'yes' : 'no') || $a !== [$rw, $ro]) {
            $bad[] = "$opts: engine $e, office " . json_encode($a);
        }
    }
    same('mounts: an unencrypted disk is believed only with every option in force (read/write for the engine; the office also read-only); nothing mounted: never',
        [[], 'no', false], [$bad, usbFilesSh($tmp, "target_mount_safe $tmp/other && echo yes || echo no", "UB_MOUNTS_FILE=$tmp/mounts"), targetMountSafe("$tmp/other", true, ['mounts' => "$tmp/mounts"])]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The marker of an unencrypted disk: the engine's check and the office's reader */
function testUsbFilesMarker(): void
{
    $tmp = usbFilesTmp('marker');
    @mkdir("$tmp/m");
    file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
    $ctx = ['var_ini' => "$tmp/var.ini", 'mounts' => "$tmp/mounts"];
    $sid = (string) targetServerId($ctx);
    $file = "$tmp/m/" . TARGET_MARKER;
    $mk = ['v' => 1, 'id' => 'a0000001', 'mode' => 'files', 'server_id' => $sid, 'server_name' => 'Tower', 'folder' => 'Tower', 'created' => '2026-12-07T14:02'];
    file_put_contents("$tmp/targets.ini", "[target \"a0000001\"]\nkind = usb\nmode = files\nfs_uuid = aaaa-0001\nfolder = Tower\n"
        . "[target \"b0000001\"]\nkind = usb\nmode = kopia\nconfig = /config/uso-b0000001.config\nrepo = 5e0c111122223333\nfs_uuid = bbbb-0001\n");
    $engine = fn (string $id = 'a0000001') => usbFilesSh($tmp, "targets_load $tmp/targets.ini; TGT_OK[$id]=yes; target_marker_check $id $tmp/m; echo \"\$? \${TGT_OK[$id]}\"", "UB_VAR_INI=$tmp/var.ini");
    $bad = [];
    foreach ([
        'mine'               => [json_encode($mk), '0 yes', 'Tower'],
        'another folder'     => [json_encode(['folder' => 'Other'] + $mk), '1 wrong_disk', 'Other'],
        'mode kopia'         => [json_encode(['mode' => 'kopia'] + $mk), '1 wrong_disk', null],
        'another target'     => [json_encode(['id' => 'a0000002'] + $mk), '1 wrong_disk', 'Tower'],
        'another server'     => [json_encode(['server_id' => str_repeat('f', 16)] + $mk), '1 other_server', 'Tower'],
        'no folder'          => [json_encode(array_diff_key($mk, ['folder' => 1])), '1 no_marker', false],
        'a folder no string' => [json_encode(['folder' => ['Tower']] + $mk), '1 no_marker', false],
        'a way out'          => [json_encode(['folder' => '../boot'] + $mk), '1 wrong_disk', false],
        'a line break'       => [json_encode(['folder' => "Tower\n"] + $mk), '1 wrong_disk', false],
        'v 2'                => [json_encode(['v' => 2] + $mk), '1 no_marker', false],
        'too big'            => [json_encode($mk) . str_repeat(' ', 5000), '1 no_marker', false],
        'two objects'        => [json_encode($mk) . "\n" . json_encode($mk), '1 no_marker', false],
        'no JSON'            => ['hello', '1 no_marker', false],
    ] as $what => [$text, $wantE, $wantA]) {
        file_put_contents($file, $text);
        $e = $engine();
        $a = targetMarkerRead("$tmp/m");
        $a = $a === null ? false : $a['folder'];
        if ($e !== $wantE || $a !== $wantA) {
            $bad[] = "$what: engine $e, office " . json_encode($a);
        }
    }
    unlink($file);
    file_put_contents("$tmp/elsewhere.json", json_encode($mk));
    symlink("$tmp/elsewhere.json", $file);
    if ($engine() !== '1 no_marker' || targetMarkerRead("$tmp/m") !== null) {
        $bad[] = 'a link: believed';
    }
    unlink($file);
    posix_mkfifo($file, 0600);
    if ($engine() !== '1 no_marker' || targetMarkerRead("$tmp/m") !== null) {
        $bad[] = 'a FIFO: believed';
    }
    unlink($file);
    if ($engine() !== '1 no_marker') {
        $bad[] = 'none: believed';
    }
    same('files marker: id, server, mode and folder all equal, one JSON object in a plain file of at most 4096 bytes - anything else: nothing is written; a name that leads out is no marker for the office', [], $bad);
    // a Kopia target: as before - but never onto a disk whose marker says files
    file_put_contents($file, json_encode(['id' => 'b0000001', 'mode' => 'kopia'] + $mk));
    $k = [$engine('b0000001')];
    file_put_contents($file, json_encode(array_diff_key(['id' => 'b0000001'] + $mk, ['mode' => 1, 'folder' => 1])));
    $k[] = $engine('b0000001');
    file_put_contents($file, json_encode(['id' => 'b0000001'] + $mk));
    $k[] = $engine('b0000001');
    same('kopia marker: as before (also one without a mode); one that says files - never written to', ['0 yes', '0 yes', '1 wrong_disk'], $k);

    // written by the office: what the engine then takes
    unlink($file);
    file_put_contents("$tmp/mounts", "/dev/sdx1 $tmp/m xfs rw 0 0\n");
    $key = function (callable $f) { try { $f(); return null; } catch (Problem $p) { return $p->key; } };
    if (posix_getuid() === 0) {
        $w = targetMarkerWrite('a0000001', "$tmp/m", null, $ctx, 'Tower');
        same('files marker, written by the office: mode and folder, no repository, no secret - the engine takes it',
            [['v', 'id', 'mode', 'server_id', 'server_name', 'created', 'folder'], 'files', 'Tower', '0 yes', 'mine'],
            [array_keys($w), $w['mode'], $w['folder'], $engine(), targetMarkerWhose(targetMarkerRead("$tmp/m"), 'a0000001', $ctx)]);
        $w = targetMarkerWrite('b0000001', "$tmp/m", null, $ctx);
        same('kopia marker, written by the office: the same keys as before', ['v', 'id', 'mode', 'server_id', 'server_name', 'created'], array_keys($w));
    }
    same('files marker: never with a folder that is none, never with a repository', ['internal', 'internal'],
        [$key(fn () => targetMarkerWrite('a0000001', "$tmp/m", null, $ctx, '../x')), $key(fn () => targetMarkerWrite('a0000001', "$tmp/m", '5e0c111122223333', $ctx, 'Tower'))]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** What F2 stands on: the disk opened, looked at again and closed without a container - the engine's functions one by one */
function testUsbFilesSeam(): void
{
    $tmp = usbFilesTmp('seam');
    $root = "$tmp/targets";
    foreach (["$tmp/uuid", "$tmp/byid", "$tmp/disk/Tower"] as $d) {
        @mkdir($d, 0700, true);
    }
    file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
    touch("$tmp/sdx1");
    symlink("$tmp/sdx1", "$tmp/uuid/aaaa-0001");
    $sid = (string) targetServerId(['var_ini' => "$tmp/var.ini"]);
    $mk = ['v' => 1, 'id' => 'a0000001', 'mode' => 'files', 'server_id' => $sid, 'server_name' => 'Tower', 'folder' => 'Tower', 'created' => '2026-12-07T14:02'];
    file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode($mk));
    file_put_contents("$tmp/targets.ini", "[target \"a0000001\"]\nkind = usb\nmode = files\nname = Open\nfs_uuid = aaaa-0001\nfolder = Tower\n");
    $sh = fn (string $name, string $body) => file_put_contents("$tmp/bin/$name", "#!/bin/bash\nT='$tmp'\n$body") && chmod("$tmp/bin/$name", 0755);
    // mount: what the kernel would show (opts-drop: one option it does not give), the disk's content in the folder
    $sh('mount', 'echo "mount $*" >>"$T/ev"; o="$4"; [[ -s "$T/opts-drop" ]] && o="$(sed "s/,$(cat "$T/opts-drop")//" <<<"$o")"; m=rw; [[ -e "$T/wp" ]] && m=ro' . "\n"
        . 'cp -a "$T/disk/." "$6/"; echo "$5 $6 xfs $m,$o 0 0" >>"$T/mounts"' . "\n");
    $sh('umount', 'echo "umount $*" >>"$T/ev"; mp="${@: -1}"; find "$mp" -mindepth 1 -delete; grep -v " $mp " "$T/mounts" >"$T/mounts.n"; mv "$T/mounts.n" "$T/mounts"' . "\n");
    $sh('sync', "exit 0\n");
    $sh('mountpoint', 'grep -q " ${@: -1} " "$T/mounts"' . "\n");
    $sh('df', 'echo "df $*" >>"$T/ev"; printf "F 1 U A C M\n/dev/x 1000000000000 0 1000 0%% /x\n"' . "\n");          // a full disk
    $sh('docker', 'echo "docker $*" >>"$T/ev"; exit 1' . "\n");
    $pre = "UB_VAR_INI=$tmp/var.ini UB_TGT_ROOT=$root UB_TGT_UUID_DIR=$tmp/uuid UB_TGT_ID_DIR=$tmp/byid UB_MOUNTS_FILE=$tmp/mounts UB_DISKS_INI=$tmp/disks.ini UB_MODE=backup";
    $run = function (string $script) use ($tmp, $pre): array {
        file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
        @unlink("$tmp/ev");
        exec('rm -rf ' . escapeshellarg("$tmp/targets"));
        $out = usbFilesSh($tmp, "warn() { echo \"W \$*\" >>$tmp/said; }; err() { echo \"E \$*\" >>$tmp/said; }; log() { :; }; target_files_phase() { :; }; targets_load $tmp/targets.ini; id=a0000001; $script", $pre);
        return [$out, array_map(fn ($l) => str_replace($tmp, '', $l), @file("$tmp/ev", FILE_IGNORE_NEW_LINES) ?: [])];
    };
    $opts = TARGET_MOUNT_OPTS;
    [$out, $ev] = $run('target_begin $id; echo "begin=$? ${TGT_OK[$id]} open=$TGT_OPEN"; target_busy $id && echo busy; ls -A "$(target_mount_point $id)" | paste -sd,; target_storage_there $id; echo "there=$?";'
        . ' TGT_RESULT[$id]=ok; target_end $id; echo "end=$? open=$TGT_OPEN"; target_busy $id || echo free; [[ -e "$(target_mount_point $id)" ]] || echo gone');
    same('files seam: target_begin opens the disk (the one set of options), holds the target; its folder is there; target_storage_there looks at the server; target_end unmounts, lets go - '
        . 'no Docker, and no look at the room: a full disk opens (its step prunes first)',
        [['begin=0 yes open=a0000001', 'busy', '.uso-target.json,Tower', 'there=0', 'end=0 open=', 'free', 'gone'],
         ["mount -t xfs -o $opts /sdx1 /targets/a0000001", 'umount /targets/a0000001']], [explode("\n", $out), $ev]);
    $d = json_decode((string) file_get_contents("$tmp/data/state/target-a0000001/disk.json"), true);
    same('files seam: disk.json as a Kopia disk\'s - present, unmounted, may be unplugged', [true, false, true, true], [$d['present'] ?? null, $d['mounted'] ?? null, $d['safe_to_unplug'] ?? null, ($d['last_copy'] ?? 0) > 0]);
    // the kernel did not give an option, or the disk is write-protected: nothing on it is read
    $bad = [];
    foreach (['nosymfollow', 'nodev', 'ro'] as $x) {
        $x === 'ro' ? touch("$tmp/wp") : file_put_contents("$tmp/opts-drop", $x);
        [$out, $ev] = $run('target_marker_check() { echo READ; return 0; }; target_begin $id; echo "$? ${TGT_OK[$id]}"; target_end $id');
        if ($out !== '1 mount' || end($ev) !== 'umount /targets/a0000001') {
            $bad[] = "$x: $out " . json_encode($ev);
        }
        @unlink("$tmp/wp");
        @unlink("$tmp/opts-drop");
    }
    same('files seam: an option not in force, or a write-protected disk - the marker isn\'t even read, nothing goes there, unmounted again', [], $bad);
    // what the writer asks again before every step
    $there = fn (string $do) => $run("target_begin \$id; m=\"\$(target_mount_point \$id)\"; $do; TGT_OK[\$id]=yes; target_storage_there \$id; echo \"\$? \${TGT_OK[\$id]}\"")[0];
    same('files seam: asked again in its step - the marker gone or changed, the mount gone, remounted without an option, the disk away or back under another name, mounted elsewhere too: no; TGT_OK keeps its word',
        ['1 yes', '1 yes', '1 yes', '1 yes', '1 yes', '1 yes', '1 yes', '0 yes'],
        [$there('rm "$m/.uso-target.json"'), $there("sed -i 's/\"folder\":\"Tower\"/\"folder\":\"X\"/' \"\$m/.uso-target.json\""), $there("echo >$tmp/mounts"), $there("sed -i s/,nosymfollow// $tmp/mounts"),
         $there("rm $tmp/uuid/aaaa-0001") . (symlink("$tmp/sdx1", "$tmp/uuid/aaaa-0001") ? '' : ''),
         $there("touch $tmp/sdy1; ln -sfn $tmp/sdy1 $tmp/uuid/aaaa-0001") . (unlink("$tmp/uuid/aaaa-0001") && symlink("$tmp/sdx1", "$tmp/uuid/aaaa-0001") ? '' : '!'),
         $there("echo '$tmp/sdx1 /mnt/disks/x xfs rw 0 0' >>$tmp/mounts"), $there(':')]);
    // the modes apart
    same('files seam: the disk and the mode - both are a USB disk, only one is files; no mapping is asked for it; the target without a writer in this engine: unsupported, never opened',
        ['usb files map|usb - map-no|1 unsupported'],
        [usbFilesSh($tmp, "targets_load $tmp/targets.ini; id=a0000001; target_usb \$id && printf 'usb '; target_files \$id && printf 'files '; target_mapping_ok \$id && printf 'map|';"
            . ' TGT[$id|mode]=kopia; target_usb $id && printf "usb "; target_files $id || printf -- "- "; target_mapping_ok $id || printf "map-no|"; TGT[$id|mode]=files; target_storage_ready $id; echo "$? ${TGT_OK[$id]}"', $pre)]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** Whole runs: a server with only an unencrypted disk and no Docker; an engine that can't write it yet; beside Kopia; without Kopia */
function testUsbFilesRun(): void
{
    if (posix_getuid() !== 0) {
        check('files runs: backup.sh runs as root only - not run here', true);
        return;
    }
    $tmp = usbFilesTmp('run');
    $mnt = "$tmp/mnt";
    $m = "$mnt/maple";
    $fake = "$tmp/fake";
    $data = "$tmp/data/unraid-backup";
    $root = "$mnt/addons/UnraidSecretaryOffice/snapshots";
    $tgtRoot = "$mnt/addons/UnraidSecretaryOffice/targets";
    $id = 'a0000001';
    foreach ([$fake, "$fake/by-uuid", "$fake/by-id", "$fake/disk/Test", "$data/state", "$tmp/boot/config/shares", "$mnt/user", "$m/appdata/c1", "$m/appdata/newapp", "$m/films/a",
              "$m/UnraidSecretaryOffice/backup", "$tmp/stage"] as $d) {
        @mkdir($d, 0700, true);
    }
    $mounts0 = $zfs = '';
    foreach (['maple' => $m, 'maple/appdata' => "$m/appdata", 'maple/films' => "$m/films", 'maple/UnraidSecretaryOffice' => "$m/UnraidSecretaryOffice"] as $n => $mp) {
        $mounts0 .= "$n $mp zfs rw 0 0\n";
        $zfs .= "$n\t$mp\ton\t" . crc32($n) . "\t1000\t-\n";
    }
    foreach (['appdata', 'films', 'UnraidSecretaryOffice'] as $n) {
        touch("$tmp/boot/config/shares/$n.cfg");
    }
    $mounts0 .= "shfs $mnt/user fuse.shfs rw 0 0\n";
    file_put_contents("$fake/zfs.txt", $zfs);
    // Docker switched off in Unraid: whoever asks it anything is noted
    file_put_contents("$tmp/boot/config/docker.cfg", "DOCKER_ENABLED=\"no\"\nDOCKER_APP_CONFIG_PATH=\"/mnt/user/appdata/\"\n");
    $sh = fn (string $name, string $body) => file_put_contents("$tmp/bin/$name", "#!/bin/bash\nF='$fake'\n$body") && chmod("$tmp/bin/$name", 0755);
    $sh('docker', 'echo "$*" >>"$F/docker.log"; exit 1' . "\n");
    $sh('zfs', <<<'SH'
case "$1" in
  list) if [[ "$*" == *'-t snapshot'* ]]; then if [[ "$*" == *'-d 1'* ]]; then grep -F -- "${@: -1}@" "$F/snaps.txt"; else cat "$F/snaps.txt"; fi; elif [[ "$*" == *'-t filesystem'* ]]; then cat "$F/zfs.txt"; fi ;;
  snapshot) shift; printf '%s\n' "$@" >>"$F/snaps.txt" ;;
  destroy) grep -vxF -- "$2" "$F/snaps.txt" >"$F/snaps.new"; mv "$F/snaps.new" "$F/snaps.txt" ;;
esac
exit 0
SH);
    // a snapshot mounted: what lies in its dataset appears at the mount (a copy); the USB disk: its content and its options
    $sh('mount', <<<'SH'
case "$*" in *--make-private*|*remount*) exit 0 ;; esac
t="${@: -1}"; s="${@: -2:1}"; mkdir -p "$t"; echo "mount $s" >>"$F/events"
[[ "$*" == *--bind* ]] && exit 0
if [[ "$*" == *"-t xfs"* ]]; then cp -a "$F/disk/." "$t/"; echo "$s $t xfs rw,$4 0 0" >>"$F/mounts"; exit 0; fi
src="$(awk -F'\t' -v d="${s%@*}" '$1 == d { print $2 }' "$F/zfs.txt")"; [[ -n "$src" ]] && cp -a "$src/." "$t/" 2>/dev/null
echo "$s $t fake ro 0 0" >>"$F/mounts"
SH);
    $sh('umount', 't="${@: -1}"; awk -v t="$t" \'$2 != t\' "$F/mounts" >"$F/mounts.new" && mv "$F/mounts.new" "$F/mounts"; case "$t" in */targets/*) echo "umount target" >>"$F/events" ;; esac; find "$t" -mindepth 1 -delete 2>/dev/null; exit 0' . "\n");
    $sh('mountpoint', 't="${@: -1}"; [[ "$t" == */user ]] && exit 0; awk -v t="$t" \'$2 == t { f = 1 } END { exit !f }\' "$F/mounts"' . "\n");
    foreach (['zpool', 'btrfs', 'ssh', 'virsh', 'notify'] as $b) {
        $sh($b, $b === 'notify' ? 'a="$*"; printf "%s\n" "${a//$\'\n\'/ | }" >>"$F/notify.log"' . "\n" : "exit 0\n");
    }
    $clock = "$fake/clock";
    testsClock("$tmp/bin", $clock);
    $env = "export PATH=$tmp/bin:\$PATH UB_DATA=$data UB_MNT=$mnt UB_BOOT=$tmp/boot UB_SHARES_CFG=$tmp/boot/config/shares UB_STAGE=$tmp/stage UB_DISKS_INI=$fake/disks.ini"
         . " UB_MOUNTS_FILE=$fake/mounts UB_NOTIFY_BIN=$tmp/bin/notify UB_NOTIFY_STAMP=$tmp/notify.stamp UB_VAR_INI=$fake/var.ini UB_ARRAY_LOOK=1 UB_PARTNER_DIR=$tmp/partners"
         . " UB_TGT_UUID_DIR=$fake/by-uuid UB_TGT_ID_DIR=$fake/by-id";
    // the engine with a writer for such disks: a copy of it and a stand-in for lib/files.sh - it notes what it would copy, between target_begin and target_end
    $eng = "$tmp/engine";
    exec('cp -a ' . escapeshellarg(OFFICE_DIR . '/backup') . ' ' . escapeshellarg($eng));
    file_put_contents("$eng/lib/files.sh", <<<'SH'
target_files_phase() {
    local id="$1" u l
    TGT_STARTED[$id]="$(date +%s)"
    if ! target_begin "$id"; then TGT_RESULT[$id]="skipped"
    else
        TGT_RESULT[$id]="running"
        for u in "${PLAN_KOPIA[@]}" ${PLAN_TGT_PLACE:+"$PLAN_TGT_PLACE"}; do
            echo "copy $u from $(share_kopia_hostpath "$u" | sed "s#^$MOUNT_ROOT#ROOT#") without [$(paste -sd' ' <<<"${NEW_RULES[$u]:-}${KEPT_RULES[$u]:-}" | xargs)]" >>"$FAKE_EV"
            TGT_DONE_L[$id]+="$u|1|1|$(date +%s)"$'\n'
        done
        TGT_RESULT[$id]="ok"
    fi
    TGT_FINISHED[$id]="$(date +%s)"; target_result_write "$id"; target_end "$id"
}
SH);
    $settings = fn (string $enabled = 'no') => file_put_contents("$data/settings.ini", "[general]\nserver = Test\nmount_root = $root\nview_root = $mnt/addons/UnraidSecretaryOffice/btrfs-snap\n"
        . "snap_prefix = uso-backup-\ndumps_share = UnraidSecretaryOffice\nmin_free_gb = 0\n[zfs]\nretention = 1 0 0\n[docker]\nstop = all\nknown = c1\n[flash]\nmode = off\n[libvirt]\nmode = off\n"
        . "[kopia]\nenabled = $enabled\ncontainer = kopia\nidentity = root@kopia\n"
        . "[share \"appdata\"]\nmode = kopia\nkopia_known = /c1/\n[share \"films\"]\nmode = snapshot\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n");
    $files = "[target \"$id\"]\nkind = usb\nmode = files\nname = Open disk\nfs_uuid = aaaa-0001\nfolder = Test\n";
    $run = function (string $dir, string $args = '') use ($tmp, $fake, $data, $mounts0, $env, $clock): array {
        foreach (['events', 'notify.log', 'docker.log'] as $f) {
            @unlink("$fake/$f");
        }
        @unlink("$data/state/status.json");
        file_put_contents("$fake/mounts", $mounts0);
        file_put_contents("$fake/snaps.txt", "maple/appdata@uso-backup-20200101-0100\n");
        file_put_contents("$fake/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"1234-5678-abcd-0123456789AB\"\n");
        file_put_contents("$fake/disks.ini", "[\"maple\"]\nname=\"maple\"\nspundown=\"0\"\n");
        testsClockRun($clock);
        $out = testsClockRan('files runs', (string) shell_exec('bash -c ' . escapeshellarg("$env FAKE_EV=$fake/events; bash $dir/backup.sh $args </dev/null; echo \"exit=\$?\"") . ' 2>&1'));
        preg_match('/exit=(\d+)\s*$/', $out, $mm);
        $s = json_decode((string) @file_get_contents("$data/state/status.json"), true) ?: [];
        $lines = fn (string $f) => @file("$fake/$f", FILE_IGNORE_NEW_LINES) ?: [];
        return ['exit' => (int) ($mm[1] ?? -1), 'out' => $out . @file_get_contents("$data/logs/latest.log"), 'status' => $s, 'target' => $s['targets'][0] ?? [],
                'usb' => array_values(preg_grep('#sdx1|target$|^copy #', $lines('events')) ?: []), 'docker' => $lines('docker.log'), 'notify' => $lines('notify.log')];
    };
    touch("$fake/sdx1");
    symlink("$fake/sdx1", "$fake/by-uuid/aaaa-0001");
    $sid = substr(hash('sha256', 'uso-target:1234-5678-ABCD-0123456789AB'), 0, 16);
    file_put_contents("$fake/disk/" . TARGET_MARKER, json_encode(['v' => 1, 'id' => $id, 'mode' => 'files', 'server_id' => $sid, 'server_name' => 'Test', 'folder' => 'Test', 'created' => '2026-12-07T14:02']));
    $settings();

    // --- no target at all, Docker off, Kopia off: nothing to mount, as ever
    @unlink("$data/targets.ini");
    $r = $run($eng);
    same('files runs: no target - local snapshots only, nothing mounted for copies, no "targets" in status.json', [0, [], false, false],
        [$r['exit'], $r['usb'], isset($r['status']['targets']), str_contains($r['out'], 'Mounting snapshots under')], $r['out']);
    // --- only an unencrypted disk, no Docker, no Kopia: the units are planned, mounted and handed to its step
    file_put_contents("$data/targets.ini", $files);
    $r = $run($eng);
    same('files runs: a server with only an unencrypted disk and no Docker - its shares in mode kopia and the backup place are planned, mounted and handed to its step; the disk mounted and let go; '
        . 'a new folder nobody decided on stays off the disk; no container is looked for (one list of names, refused at once, as ever with Docker off)',
        [0, ["mount $fake/sdx1", 'copy appdata from ROOT/appdata without [/newapp/]', 'copy UnraidSecretaryOffice from ROOT/UnraidSecretaryOffice without []', 'umount target'],
         ['yes', 'ok', 'files', 2], []],
        [$r['exit'], $r['usb'], [$r['target']['state'] ?? null, $r['target']['result'] ?? null, $r['target']['mode'] ?? null, count($r['target']['done'] ?? [])], array_diff($r['docker'], ['ps -aq'])], $r['out']);
    $res = json_decode((string) @file_get_contents("$data/state/target-$id/result.json"), true) ?: [];
    same('files runs: its result file as every target\'s - its first whole copy made', ['ok', null, true], [$res['result'] ?? null, $res['why'] ?? null, $res['first_done'] ?? null]);
    // --- without Kopia (--no-kopia): the unencrypted disk stays in
    $r = $run($eng, '--no-kopia');
    same('files runs: --no-kopia leaves an unencrypted disk in', [0, 4, 'ok', true], [$r['exit'], count($r['usb']), $r['target']['result'] ?? null, str_contains($r['out'], 'Kopia skipped')], $r['out']);
    // --- a check plans and mounts nothing
    $r = $run($eng, '--check');
    same('files runs: a check says its disk is plugged in and mounts nothing', [[], true], [$r['usb'], str_contains($r['out'], 'its disk is plugged in')], $r['out']);
    // --- beside a Kopia target and Docker off: that one is left out for Docker, this one runs; with --no-kopia too
    file_put_contents("$data/targets.ini", $files . "[target \"b0000001\"]\nkind = s3\nname = Cloud\nconfig = /config/uso-b0000001.config\nrepo = 5e0c111122223333\n");
    $r = $run($eng);
    $by = array_column($r['status']['targets'] ?? [], null, 'id');
    $n = $run($eng, '--no-kopia');
    $byN = array_column($n['status']['targets'] ?? [], null, 'id');
    same('files runs: beside a Kopia target with Docker off - that one is left out for Docker, the unencrypted one runs; --no-kopia: skip, and the unencrypted one runs',
        ['docker_off', 'ok', 'skip', 'ok'], [$by['b0000001']['state'] ?? null, $by[$id]['result'] ?? null, $byN['b0000001']['state'] ?? null, $byN[$id]['result'] ?? null], $r['out'] . $n['out']);
    // --- not plugged in: as a Kopia disk
    file_put_contents("$data/targets.ini", $files);
    unlink("$fake/by-uuid/aaaa-0001");
    $r = $run($eng);
    same('files runs: not plugged in - absent, the run fine, nothing mounted for it, said once', [0, 'absent', [], 1],
        [$r['exit'], $r['target']['state'] ?? null, $r['usb'], count(preg_grep('/not plugged in/', $r['notify']))], $r['out']);
    symlink("$fake/sdx1", "$fake/by-uuid/aaaa-0001");

    // --- THIS office (no writer yet, lib/files.sh not there): never looked at, opened, mounted or written; said plainly; the rest of the run as ever
    if (is_file(OFFICE_DIR . '/backup/lib/files.sh')) {
        $eng2 = "$tmp/engine2";
        exec('cp -a ' . escapeshellarg(OFFICE_DIR . '/backup') . ' ' . escapeshellarg($eng2) . ' && rm ' . escapeshellarg("$eng2/lib/files.sh"));
    } else {
        $eng2 = OFFICE_DIR . '/backup';
    }
    $before = md5((string) shell_exec('find ' . escapeshellarg("$fake/disk") . ' -type f -exec md5sum {} + ; find ' . escapeshellarg("$fake/disk")));
    @unlink("$data/state/target-$id/disk.json");
    $bad = [];
    foreach (['', '--no-kopia', '--target=' . $id, '--check'] as $args) {
        $r = $run($eng2, $args);
        $made = (bool) preg_match('/maple\/appdata@uso-backup-2026/', (string) file_get_contents("$fake/snaps.txt"));
        $seen = ['state' => $r['target']['state'] ?? null, 'disk' => $r['usb'], 'folder' => is_dir("$tgtRoot/$id"), 'said' => str_contains($r['out'], 'does not write unencrypted copies yet'),
                 'docker' => array_values(array_diff($r['docker'], ['ps -aq'])), 'snapshots' => $made];
        if ($seen !== ['state' => 'unsupported', 'disk' => [], 'folder' => false, 'said' => true, 'docker' => [], 'snapshots' => $args !== '--check']) {
            $bad[] = "«{$args}» (exit {$r['exit']}): " . json_encode($seen) . $r['out'];
        }
    }
    unlink("$fake/by-uuid/aaaa-0001");
    $r = $run($eng2);
    same('files runs: an engine without the writer - the target is named «unsupported» with a warning in plain words, its disk never mounted, never «not plugged in»; local snapshots as ever; nothing on the disk changed',
        [[], 'unsupported', [], false, $before],
        [$bad, $r['target']['state'] ?? null, preg_grep('/not plugged in/', $r['notify']), is_file("$data/state/target-$id/disk.json"),
         md5((string) shell_exec('find ' . escapeshellarg("$fake/disk") . ' -type f -exec md5sum {} + ; find ' . escapeshellarg("$fake/disk")))], $r['out']);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The office's look at an unencrypted disk: its copies are seen, its targets.ini row says what this office can do */
function testUsbFilesLook(): void
{
    $tmp = usbFilesTmp('look');
    file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
    $ctx = ['var_ini' => "$tmp/var.ini", 'state' => "$tmp/data/state", 'targets_file' => "$tmp/targets.ini", 'uuid_dir' => "$tmp/uuid", 'mounts' => "$tmp/mounts"];
    $mk = ['v' => 1, 'id' => 'a0000001', 'mode' => 'files', 'server_id' => (string) targetServerId($ctx), 'server_name' => 'Tower', 'folder' => 'Tower', 'created' => '2026-12-07T14:02'];
    @mkdir("$tmp/d/Tower", 0700, true);
    file_put_contents("$tmp/d/" . TARGET_MARKER, json_encode($mk));
    touch("$tmp/d/Tower", 1700000000);
    $empty = targetLookContent("$tmp/d");
    @mkdir("$tmp/d/Tower/Shares/Fotos/2026-12-07_0300", 0700, true);
    touch("$tmp/d/Tower/Shares/Fotos", 1800000000);
    touch("$tmp/d/Tower/Shares", 1700000001);
    touch("$tmp/d/Tower", 1700000002);
    $full = targetLookContent("$tmp/d");
    @mkdir("$tmp/k/kopia", 0700, true);
    touch("$tmp/k/kopia/kopia.repository.f");
    symlink('/etc', "$tmp/k/link");
    $kopia = targetLookContent("$tmp/k");
    same('look: an unencrypted disk - its folder empty after the formatting; with a state in it: copies, last written when the unit\'s folder changed; a Kopia disk as before, a link never followed',
        [['Tower', 0, 1700000000, null], [1, 1800000000], [1, 0, null]],
        [[$empty['marker']['folder'] ?? null, $empty['copies'], $empty['last_write'], $empty['repo_files']], [$full['copies'], $full['last_write']], [$kopia['repo_files'], $kopia['copies'], $kopia['marker']]]);
    // the page's row
    @mkdir("$tmp/uuid");
    touch("$tmp/sdx1");
    symlink("$tmp/sdx1", "$tmp/uuid/aaaa-0001");
    file_put_contents("$tmp/targets.ini", "[target \"a0000001\"]\nkind = usb\nmode = files\nname = Open\nfs_uuid = aaaa-0001\nfolder = Tower\n");
    $row = function (bool $writer) use ($ctx): array {
        $GLOBALS['backupFilesWriter'] = $writer;
        $r = backupTargetsState($ctx)[0];
        unset($GLOBALS['backupFilesWriter']);
        return [$r['mode'], $r['level'], $r['present'], $r['ok'], $r['problem']];
    };
    same('look: his page\'s row - plugged in, level usb; an office that writes no such copies yet says so (files_later), one that does: whole',
        [['files', 'usb', true, false, 'files_later'], ['files', 'usb', true, true, null]], [$row(false), $row(true)]);
    $js = (string) file_get_contents(OFFICE_DIR . '/public/desks/backup/desk.js');
    check('look: his page has words for it, in every language (the wizard\'s own: «Unencrypted (files) — not yet available»)',
        str_contains($js, "if (r.problem === 'files_later') return `\${T('tw.mode.files')} — \${T('tw.mode.later')}`;")
        && array_filter(['en', 'de', 'fr', 'it', 'es'], fn ($l) => empty(langFile(OFFICE_WEB . "/desks/backup/lang/$l.json")['tw.mode.later'])) === []);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The formatting writes an unencrypted target - and only for a tester with root's switch; nobody else is offered it */
function testUsbFilesFormat(): void
{
    if (posix_getuid() !== 0) {
        check('files format: the job is root\'s - not run here', true);
        return;
    }
    $tmp = usbFilesTmp('format');
    foreach (["$tmp/fx", "$tmp/dev", "$tmp/devdisk/by-id", "$tmp/devdisk/by-uuid", "$tmp/usb/pci0/usb2/2-1/block/sdaa/holders", "$tmp/sys", "$tmp/root", "$tmp/state", "$tmp/journal", "$tmp/run", "$tmp/none", "$tmp/diskdata"] as $d) {
        @mkdir($d, 0700, true);
    }
    file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\n");
    file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
    foreach (['disks.ini', 'devs.ini', 'swaps', 'targets.ini'] as $f) {
        file_put_contents("$tmp/$f", '');
    }
    $uuid = 'f0f0f0f0-1111-2222-3333-444444444444';
    $size = 64 << 30;
    $h = fopen("$tmp/dev/sdaa", 'c+b');
    ftruncate($h, $size);
    fclose($h);
    symlink("$tmp/usb/pci0/usb2/2-1/block/sdaa", "$tmp/sys/sdaa");
    symlink("$tmp/dev/sdaa", "$tmp/devdisk/by-id/usb-Test_sdaa-0:0");
    file_put_contents("$tmp/lsblk.json", json_encode(['blockdevices' => [['name' => 'sdaa', 'path' => '/dev/sdaa', 'type' => 'disk', 'tran' => 'usb', 'size' => $size, 'rm' => false, 'vendor' => 'Test',
        'model' => 'Open', 'serial' => 'SER1234', 'fstype' => null, 'label' => null, 'mountpoint' => null]]]));
    $sh = fn (string $name, string $body) => file_put_contents("$tmp/bin/$name", "#!/bin/bash\nT='$tmp'\n$body") && chmod("$tmp/bin/$name", 0755);
    $sh('wipefs', '[[ "$1" == -n ]] && { cat "$T/fx/$(basename "$3").wipefs" 2>/dev/null; exit 0; }; echo "wipefs $(basename "$2")" >>"$T/calls"' . "\n");
    $sh('blkid', '[[ "$4" == -O ]] && exit 2; cat "$T/fx/$(basename "$4").blkid" 2>/dev/null || exit 2' . "\n");
    $sh('partx', 'cat "$T/fx/sdaa.partx" 2>/dev/null' . "\n");
    $sh('sgdisk', '[[ "$1" == -n ]] || exit 0; mkdir -p "$T/sys/sdaa/sdaa1"; echo 1 >"$T/sys/sdaa/sdaa1/partition"; : >"$T/dev/sdaa1"; echo 1 >"$T/fx/sdaa.partx"' . "\n"
        . 'printf "PART_ENTRY_NAME=%s\nPART_ENTRY_OFFSET=2048\n" "${6#1:}" >"$T/fx/sdaa1.blkid"' . "\n");
    $sh('mkfs.xfs', 'printf \'{"signatures":[{"device":"sdaa1","offset":"0x0","type":"xfs","uuid":"' . $uuid . '","label":"%s"}]}\' "$3" >"$T/fx/sdaa1.wipefs"; ln -sfn "$T/dev/sdaa1" "$T/devdisk/by-uuid/' . $uuid . '"' . "\n");
    $sh('xfs_db', 'printf "versionnum = 0xb4b5\nfeatures_compat = 0\nfeatures_ro_compat = 0xd\nfeatures_incompat = 0xb\nfeatures_log_incompat = 0\n"' . "\n");
    foreach (['partprobe', 'udevadm', 'sync'] as $b) {
        $sh($b, "exit 0\n");
    }
    $sh('mount', 'echo "mount $4 $(basename "$5")" >>"$T/calls"; rmdir "$6" && mv "$T/diskdata" "$6" || exit 1; o="$4"; [[ -e "$T/no-opts" ]] && o=noatime; echo "$5 $6 xfs rw,$o 0 0" >>"$T/mounts"' . "\n");
    $sh('umount', 'mp="${@: -1}"; mv "$mp" "$T/diskdata"; mkdir "$mp"; grep -v " $mp " "$T/mounts" >"$T/m.n"; mv "$T/m.n" "$T/mounts"; echo umount >>"$T/calls"' . "\n");
    $ctx = ['lsblk_file' => "$tmp/lsblk.json", 'disks_ini' => "$tmp/disks.ini", 'devs_ini' => "$tmp/devs.ini", 'dev_root' => "$tmp/dev", 'dev_disk' => "$tmp/devdisk", 'uuid_dir' => "$tmp/devdisk/by-uuid",
            'sys_block' => "$tmp/sys", 'mounts' => "$tmp/mounts", 'swaps' => "$tmp/swaps", 'var_ini' => "$tmp/var.ini", 'root' => "$tmp/root", 'state' => "$tmp/state", 'bin' => "$tmp/bin",
            'targets_file' => "$tmp/targets.ini", 'libvirt_etc' => "$tmp/none", 'libvirt_run' => "$tmp/none", 'zpool_status' => '', 'markers' => []];
    $keep = array_intersect_key($GLOBALS, array_flip(['formatCtx', 'formatDir', 'formatRunDir', 'formatLaunch']));
    $GLOBALS['formatCtx'] = $ctx;
    $GLOBALS['formatDir'] = "$tmp/journal";
    $GLOBALS['formatRunDir'] = "$tmp/run";
    $GLOBALS['formatLaunch'] = function (): void {};
    @mkdir(DATA_DIR, 0755, true);
    $ask = function (callable $f) { try { return $f(); } catch (Problem $p) { return $p->key; } };
    $format = fn (string $name = 'Open disk') => $ask(fn () => backupTargetFormat(['disk' => (string) (targetDiskCandidates(true, $ctx)[0]['key'] ?? ''), 'mode' => 'files', 'name' => $name]));
    $calls = function () use ($tmp): array { $c = @file("$tmp/calls", FILE_IGNORE_NEW_LINES) ?: []; @unlink("$tmp/calls"); return $c; };
    $switch = "$tmp/run/format-files.test";

    // --- not offered: the page's list of modes, the API, and the job whatever its journal says
    $offered = backupTargetDisks([])['modes'];
    $no = [$format()];
    mkdir($switch);
    $no[] = $format();
    rmdir($switch);
    symlink("$tmp/var.ini", $switch);
    $no[] = $format();
    unlink($switch);
    touch($switch);
    chmod($switch, 0666);
    $no[] = $format();
    chown($switch, 99);
    chmod($switch, 0600);
    $no[] = $format();
    unlink($switch);
    same('files format: not offered (modes: kopia alone); the API refuses it - also with a switch that is a folder, a link, writable by others or not root\'s; nothing queued, nothing written',
        [['kopia'], array_fill(0, 5, 'target_format_mode'), [], []], [$offered, $no, glob("$tmp/journal/format-*.json"), $calls()]);
    touch($switch);
    chmod($switch, 0600);
    $r = $format();
    unlink($switch);
    $id = is_array($r) ? (string) $r['id'] : '';
    $exit = $id === '' ? null : backupFormatJob([$id]);
    $j = readJson("$tmp/journal/format-$id.json") ?? [];
    same('files format: queued with the switch, the switch gone before the job starts - the job refuses it too, the disk untouched', [1, 'failed', 'target_format_mode', false, []],
        [$exit, $j['result'] ?? null, $j['reason'] ?? null, $j['wiped'] ?? null, $calls()], json_encode($r));
    // --- with the switch: an unencrypted target, whole at once
    touch($switch);
    chmod($switch, 0600);
    $offered = backupTargetDisks([])['modes'];
    $r = $format();
    $id = is_array($r) ? (string) $r['id'] : '';
    $exit = $id === '' ? null : backupFormatJob([$id]);
    $t = backupReadTargets("$tmp/targets.ini")[$id] ?? [];
    $marker = targetMarkerRead("$tmp/diskdata") ?? [];
    $folder = targetFolderName(hostname());
    same('files format: with root\'s switch - the page still isn\'t offered it; the disk mounted with the one set of options; the marker (mode files, this server\'s folder, no repository) and the empty folder on it, no kopia/',
        [['kopia'], 0, ['wipefs sdaa', 'wipefs sdaa1', 'mount ' . TARGET_MOUNT_OPTS . ' sdaa1', 'umount'], ['files', $folder, null, 'mine'], [TARGET_MARKER, $folder], 2],
        [$offered, $exit, $calls(), [$marker['mode'] ?? null, $marker['folder'] ?? null, array_key_exists('repo', $marker) ? $marker['repo'] : '?', targetMarkerWhose($marker ?: null, $id, $ctx)],
         array_values(array_diff(scandir("$tmp/diskdata"), ['.', '..'])), count(scandir("$tmp/diskdata/$folder"))], json_encode(readJson("$tmp/journal/format-$id.json")));
    same('files format: the target in targets.ini is whole - fs_uuid, folder, the retention 7 4 6, no config file, no repository; the engine says the same',
        [null, $uuid, $folder, '7 4 6', false, false, 'Open disk', "$id|files|$folder||1"],
        [array_key_exists('problem', $t) ? $t['problem'] : '?', $t['fs_uuid'] ?? null, $t['folder'] ?? null, $t['keep'] ?? null, isset($t['config']), isset($t['repo']), $t['name'] ?? null,
         usbFilesSh($tmp, "targets_load $tmp/targets.ini; echo \"\${TGT_IDS[*]}|\${TGT[$id|mode]}|\${TGT[$id|folder]}|\${TGT_PROBLEM[$id]:-}|\$TGT_FILES_N\"")]);
    same('files format: the engine\'s own marker check takes the disk as it is', '0 yes',
        usbFilesSh($tmp, "targets_load $tmp/targets.ini; TGT_OK[$id]=yes; target_marker_check $id $tmp/diskdata; echo \"\$? \${TGT_OK[$id]}\"", "UB_VAR_INI=$tmp/var.ini"));
    foreach (['formatCtx', 'formatDir', 'formatRunDir', 'formatLaunch'] as $k) {
        unset($GLOBALS[$k]);
    }
    foreach ($keep as $k => $v) {
        $GLOBALS[$k] = $v;
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}
