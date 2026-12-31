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

/**
 * A PHP of its own with the office's code, in which no signal ends anything ($none: proc_terminate, posix_kill - PHP lets a
 * function that is switched off be written anew): what a process waiting in the kernel for a dead disk looks like.
 * $code echoes JSON; back comes what it said, how long it took under 'took'.
 */
function usbFilesUnkillable(string $code, string $none = 'proc_terminate'): array
{
    $f = tempnam(sys_get_temp_dir(), 'office-tests-unkillable-');
    $defs = implode('', array_map(fn ($n) => "function $n(...\$a): bool { \$GLOBALS['signals'][] = \$a[1] ?? 15; return true; }\n", explode(',', $none)));
    file_put_contents($f, "<?php\n{$defs}define('AGENT_LIBRARY_ONLY', 1);\ndefine('OFFICE_WEB', " . var_export(OFFICE_WEB, true) . ");\nrequire " . var_export(OFFICE_DIR . '/agent/agent.php', true)
        . ";\n\$T0 = hrtime(true);\n$code\n");
    $t0 = hrtime(true);
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=' . $none . ' ' . escapeshellarg($f) . ' 2>&1');
    unlink($f);
    return (json_decode($out, true) ?: ['said' => $out]) + ['took' => (hrtime(true) - $t0) / 1e9];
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
    same('ub_left_run: the command a shell function - the tool it started is ended with it, not left running', '124 gone',
        usbFilesSh($tmp, "f() { sleep 36 & echo \$! >$tmp/kid; wait; }; ub_left_run 1 /dev/null f; rc=\$?; k=\$(cat $tmp/kid); for i in 1 2 3 4 5; do [[ -d /proc/\$k ]] || break; sleep 0.2; done;"
            . ' [[ -d /proc/$k && "$(_ub_proc_state $k)" != Z ]] && { echo "$rc alive"; kill -9 $k; } || echo "$rc gone"'));
    same('ub_left_abort: a run stopped in the middle of such a command ends it; nothing running: nothing done', '0 124 gone',
        usbFilesSh($tmp, 'ub_left_abort; a=$?; sleep 37 & UB_LEFT_NOW=$!; p=$UB_LEFT_NOW; ub_left_abort; echo "$a $? $([[ -d /proc/$p && "$(_ub_proc_state $p)" != Z ]] && echo alive || echo gone)"'));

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
    // runAll() itself, a command no signal ends: given up and left, never waited for - and it has none of the caller's files
    $r = usbFilesUnkillable('$lock = fopen(' . var_export("$tmp/agent.lock", true) . ', "c+e"); flock($lock, LOCK_EX); $r = run(["sleep", "12"], 1);'
        . ' echo json_encode(["exit" => $r[0], "left" => runWasLeft($r), "kept" => count($GLOBALS["runLeft"]), "signals" => $GLOBALS["signals"], "s" => (hrtime(true) - $T0) / 1e9]); posix_kill(getmypid(), 9);');
    $h = fopen("$tmp/agent.lock", 'c+');
    same('runAll: a command SIGKILL does not end - 124, named as left behind, kept aside; the caller goes on after RUN_DIE_WAIT, and the one left behind holds no lock of the caller\'s',
        [124, true, 1, [9], true, true], [$r['exit'] ?? null, $r['left'] ?? null, $r['kept'] ?? null, $r['signals'] ?? null, ($r['s'] ?? 99) < 1 + RUN_DIE_WAIT + 2, flock($h, LOCK_EX | LOCK_NB)], json_encode($r));
    fclose($h);

    check('runAll: the agent\'s own lock file is opened close-on-exec and given up by work done apart - a command left behind never keeps the next agent from starting',
        (bool) preg_match('/\$lock = fopen\(PID_FILE, \'c\+e\'\);[^\n]*\n\s*\$GLOBALS\[\'runApartClose\'\] = \[\$lock\];/', (string) file_get_contents(OFFICE_DIR . '/agent/agent.php')));

    // work done apart: PHP's own reads of a disk
    $lost = function (callable $f, int $wait) { try { return runApart($f, $wait); } catch (ApartLost $e) { return $e->pid === null ? 'lost' : 'left'; } catch (Problem $e) { return [$e->key, $e->params]; } };
    $t0 = hrtime(true);
    same('runApart: its answer, whatever size; its Problem; what it changes stays its own; nothing within the limit: given up and ended - one that says it goes on is waited for',
        [['a' => str_repeat('x', 300000), 'n' => 0], ['target_absent', ['id' => 1]], 'lost', 'late but there', false],
        [$lost(fn () => ['a' => str_repeat('x', 300000), 'n' => 0], 20), $lost(fn () => throw new Problem('target_absent', ['id' => 1]), 20), $lost(function () { sleep(30); }, 1),
         $lost(function () { $GLOBALS['usbFilesApart'] = 1; runApartBeat(10); sleep(2); return 'late but there'; }, 1), isset($GLOBALS['usbFilesApart'])]);
    check('runApart: the limit is kept', (hrtime(true) - $t0) / 1e9 < 12);
    $r = usbFilesUnkillable('$lock = fopen(' . var_export("$tmp/apart.lock", true) . ', "c+"); flock($lock, LOCK_EX); $GLOBALS["runApartClose"] = [$lock]; $l = null; try { runApart(function () { sleep(12); }, 1); } catch (ApartLost $e) { $l = $e->pid; }'
        . ' fclose($lock); $h = fopen(' . var_export("$tmp/apart.lock", true) . ', "c+"); echo json_encode(["left" => $l !== null && is_dir("/proc/$l"), "kept" => $GLOBALS["runApartLeft"] === [$l], "free" => flock($h, LOCK_EX | LOCK_NB), "s" => (hrtime(true) - $T0) / 1e9]);'
        . ' shell_exec("kill -9 $l");', 'posix_kill');
    same('runApart: a child SIGKILL does not end is left behind, named, and has given up the lock it was started under',
        [true, true, true, true], [$r['left'] ?? null, $r['kept'] ?? null, $r['free'] ?? null, ($r['s'] ?? 99) < 1 + RUN_DIE_WAIT + 2], json_encode($r));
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
        . $t('a000000d', "fs_uuid = aaaa-000d\nfolder = Tower\nkeep = 7 08 09")   // octal to a shell
        . $t('a000000e', "fs_uuid = aaaa-000e\nfolder = Tower\nkeep = 1 0 10")
        . $t('a000000f', "fs_uuid = aaaa-000f\nfolder = Tower\nkeep_vms = 12")
        . $t('a0000010', "fs_uuid = aaaa-0010\nfolder = Tower\nkeep_vms = 0")     // 2.99.6: no copy of a VM at all is no retention
        . $t('a000000a', "fs_uuid = AAAA-0001\nfolder = Other")                  // the first one's disk
        . $t('a000000b', 'pool_guid = 123456789')                               // what a pool would have been
        . "[target \"a000000c\"]\nkind = usb\nmode = kopia\nconfig = /config/uso-a000000c.config\nrepo = 5e0c111122223333\nfs_uuid = aaaa-0001\n");
    $want = 'a0000001=ok a0000002=ok a0000003=invalid a0000004=invalid a0000005=invalid a0000006=invalid a0000007=invalid a0000008=invalid a0000009=invalid '
        . 'a000000d=invalid a000000e=ok a000000f=ok a0000010=invalid a000000a=duplicate a000000b=invalid a000000c=ok';
    $php = backupReadTargets("$tmp/targets.ini");
    same('targets.ini (files): known by fs_uuid and one safe folder name; a retention that can\'t be read is never guessed; one disk, two unencrypted targets: the second not; '
        . 'the engine and the office say the same; counted apart from the Kopia targets',
        [$want, $want, 'files=4 kopia=1'],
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
    same('one rule on both sides: the folder\'s name, the mount options, the default retention, the full copies of a VM', ['Tower Tower-2 my.box', TARGET_MOUNT_OPTS, TARGET_KEEP, (string) TARGET_KEEP_VMS, trim(TARGET_FOLDER_RE, '/D')],
        explode("\n", usbFilesSh($tmp, 'o=""; for f in Tower Tower-2 my.box . .. a/b "a b" "" -x; do [[ "$f" =~ $UB_TGT_FOLDER_RE ]] && o+="$f "; done; echo "${o% }"; echo "$UB_TGT_MOUNT_OPTS"; echo "$UB_TGT_KEEP"; echo "$UB_TGT_KEEP_VMS"; echo "$UB_TGT_FOLDER_RE"')));
    same('the server\'s name as its folder: kept where it is one safe name, made one where not, never the repository\'s folder',
        ['Tower', 'my.box', 'M-nchen-NAS', 'hidden', 'Server', 'Server', 'Kopia-server', 63],
        [targetFolderName('Tower'), targetFolderName('my.box'), targetFolderName('München NAS'), targetFolderName('..hidden'), targetFolderName('..'), targetFolderName(''),
         targetFolderName('Kopia'), strlen(targetFolderName(str_repeat('x', 200)))]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** Every mount of a target's disk: nosymfollow (that none of it can wait for ever: testUsbFilesStalled()) */
function testUsbFilesMounts(): void
{
    $found = $bad = [];
    $files = array_merge(glob(OFFICE_DIR . '/backup/*.sh') ?: [], glob(OFFICE_DIR . '/backup/lib/*.sh') ?: [], glob(OFFICE_DIR . '/plugin/scripts/*.sh') ?: [],
        glob(OFFICE_DIR . '/agent/*.php') ?: [], glob(OFFICE_DIR . '/agent/lib/*.php') ?: [], glob(OFFICE_DIR . '/agent/desks/*.php') ?: []);
    foreach ($files as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES) ?: [] as $i => $l) {
            // /dev/sdX1: what LIESMICH tells the user to type (files.sh), no mount of ours
            if (preg_match('/^\s*(#|\*|\/\/)/', $l) || str_contains($l, ' /dev/sdX1 ') || !preg_match('/\bmount\b.*-t\W+xfs\b/', $l)) {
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
            [['v', 'id', 'mode', 'server_id', 'server_name', 'created', 'folder', 'disk_id'], 'files', 'Tower', '0 yes', 'mine', 1],
            [array_keys($w), $w['mode'], $w['folder'], $engine(), targetMarkerWhose(targetMarkerRead("$tmp/m"), 'a0000001', $ctx), preg_match('/^[0-9a-f]{16}$/D', $w['disk_id'])]);
        // the engine gave it a token; written again for the same target: the disk keeps its id and its token; for another one: a new id
        file_put_contents($file, json_encode(['token' => '0123456789abcdef'] + json_decode((string) file_get_contents($file), true)));
        $again = targetMarkerWrite('a0000001', "$tmp/m", null, $ctx, 'Tower');
        $read = targetMarkerRead("$tmp/m");
        $other = targetMarkerWrite('a0000002', "$tmp/m", null, $ctx, 'Tower');
        same('files marker: written again for the same target it keeps the disk\'s id and token (read back as they are), for another target the disk gets a new id',
            [$w['disk_id'], '0123456789abcdef', $w['disk_id'], '0123456789abcdef', true, false],
            [$again['disk_id'], $again['token'] ?? null, $read['disk_id'] ?? null, $read['token'] ?? null, $other['disk_id'] !== $w['disk_id'], isset($other['token'])]);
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
    foreach (["$tmp/uuid", "$tmp/byid", "$tmp/disk/Tower", "$tmp/sys", "$tmp/xfs"] as $d) {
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
    $pre = "UB_VAR_INI=$tmp/var.ini UB_TGT_ROOT=$root UB_TGT_UUID_DIR=$tmp/uuid UB_TGT_ID_DIR=$tmp/byid UB_MOUNTS_FILE=$tmp/mounts UB_DISKS_INI=$tmp/disks.ini UB_MODE=backup"
        . " UB_SYS_BLOCK=$tmp/sys UB_SYS_XFS=$tmp/xfs";
    $run = function (string $script) use ($tmp, $pre): array {
        file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
        @unlink("$tmp/ev");
        exec('rm -rf ' . escapeshellarg("$tmp/targets"));
        $out = usbFilesSh($tmp, "warn() { echo \"W \$*\" >>$tmp/said; }; err() { echo \"E \$*\" >>$tmp/said; }; log() { :; }; target_files_phase() { :; }; targets_load $tmp/targets.ini; id=a0000001; $script", $pre);
        return [$out, array_map(fn ($l) => str_replace($tmp, '', $l), @file("$tmp/ev", FILE_IGNORE_NEW_LINES) ?: [])];
    };
    $opts = TARGET_MOUNT_OPTS;
    [$out, $ev] = $run('target_begin $id; echo "begin=$? ${TGT_OK[$id]} open=$TGT_OPEN"; target_busy $id && echo busy; ls -A "$(target_mount_point $id)" | paste -sd,; target_storage_there $id; echo "there=$?";'
        . ' TGT_RESULT[$id]=ok; TGT_DISK[$id|whole]=1; target_end $id; echo "end=$? open=$TGT_OPEN"; target_busy $id || echo free; [[ -e "$(target_mount_point $id)" ]] || echo gone');
    same('files seam: target_begin opens the disk (the one set of options), holds the target; its folder is there; target_storage_there looks at the server; target_end unmounts, lets go - '
        . 'no Docker, and no look at the room: a full disk opens (its step prunes first)',
        [['begin=0 yes open=a0000001', 'busy', '.uso-target.json,Tower', 'there=0', 'end=0 open=', 'free', 'gone'],
         ["mount -t xfs -o $opts,allocsize=64k /sdx1 /targets/a0000001", 'umount /targets/a0000001']], [explode("\n", $out), $ev]);
    $d = json_decode((string) file_get_contents("$tmp/data/state/target-a0000001/disk.json"), true);
    // (files mode: a last copy only when every unit got its state - target_files_phase's TGT_DISK whole, set by hand here)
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
            . ' TGT[$id|mode]=kopia; target_usb $id && printf "usb "; target_files $id || printf -- "- "; target_mapping_ok $id || printf "map-no|"; TGT[$id|mode]=files; unset -f target_files_phase; target_storage_ready $id; echo "$? ${TGT_OK[$id]}"', $pre)]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A disk that is slow, stalls, is pulled, has a twin or is still in use: what the engine waits for, what it says and what it never does */
function testUsbFilesStalled(): void
{
    if (!is_readable('/proc/uptime')) {
        check('files stalled: needs /proc - not run here', true);
        return;
    }
    $tmp = usbFilesTmp('stalled');
    $id = 'a0000001';
    foreach (["$tmp/uuid", "$tmp/byid", "$tmp/disk/Tower"] as $d) {
        @mkdir($d, 0700, true);
    }
    touch("$tmp/sdx1");
    touch("$tmp/sdy1");
    $sid = substr(hash('sha256', 'uso-target:1234-5678-ABCD-0123456789AB'), 0, 16);
    $mk = ['v' => 1, 'id' => $id, 'mode' => 'files', 'server_id' => $sid, 'server_name' => 'Tower', 'folder' => 'Tower', 'created' => '2026-12-07T14:02'];
    file_put_contents("$tmp/targets.ini", "[target \"$id\"]\nkind = usb\nmode = files\nname = Open\nfs_uuid = aaaa-0001\nfolder = Tower\n");
    file_put_contents("$tmp/kopia.ini", "[target \"$id\"]\nkind = usb\nmode = kopia\nname = Open\nfs_uuid = aaaa-0001\nconfig = /config/uso-$id.config\nrepo = 5e0c111122223333\n");
    $sh = fn (string $name, string $body) => file_put_contents("$tmp/bin/$name", "#!/bin/bash\nT='$tmp'\n$body") && chmod("$tmp/bin/$name", 0755);
    // each tool: noted; <tool>-does (bash) runs first - a sleep is a disk that does not answer, an exit its own answer
    $does = '[[ -s "$T/${0##*/}-does" ]] && . "$T/${0##*/}-does"' . "\n";
    $sh('mount', 'echo "mount ${@: -2:1}" >>"$T/ev"; ' . $does . 'cp -a "$T/disk/." "$6/"; echo "$5 $6 xfs rw,$4 0 0" >>"$T/mounts"' . "\n");
    $sh('umount', 'echo "umount${2:+ $1}" >>"$T/ev"; [[ "$1" == -l ]] || { ' . trim($does) . '; }; mp="${@: -1}"; find "$mp" -mindepth 1 -delete; grep -v " $mp " "$T/mounts" >"$T/mounts.n"; mv "$T/mounts.n" "$T/mounts"' . "\n");
    $sh('sync', 'echo sync >>"$T/ev"; ' . $does . "exit 0\n");
    $sh('mountpoint', 'grep -q " ${@: -1} " "$T/mounts"' . "\n");
    $sh('lsblk', $does . 'cat "$T/lsblk"' . "\n");
    $sh('df', $does . 'printf "F 1 U A C M\n/dev/x 1000000000000 0 500000000000 0%% /x\n"' . "\n");
    $sh('head', 'if [[ "${@: -1}" == */.uso-target.json ]]; then :; ' . $does . 'fi; for h in /usr/bin/head /bin/head; do [[ -x $h ]] && exec $h "$@"; done' . "\n");
    $one = "KNAME=\"sda\" UUID=\"\"\nKNAME=\"sda1\" UUID=\"1234-ABCD\"\nKNAME=\"sdx1\" UUID=\"AAAA-0001\"\nKNAME=\"sdx1\" UUID=\"AAAA-0001\"\n";
    $two = $one . "KNAME=\"sdy1\" UUID=\"aaaa-0001\"\n";
    $stat = fn (string $f, int $done, int $flight = 0) => file_put_contents("$tmp/$f", "  118 0 2775 1 $done 0 " . ($done * 8) . " 6 $flight " . ($flight * 77) . ' ' . ($flight * 99) . " 0 0 0 0 0 0\n");
    /** @return array{out: string, ev: list<string>, said: string, safe: mixed, mounted: mixed, present: mixed, s: float} */
    $run = function (string $script, array $does = [], string $env = '', string $ini = 'targets.ini') use ($tmp, $id, $mk, $one, $stat): array {
        exec("rm -rf $tmp/targets $tmp/data/state/* $tmp/sys $tmp/xfs $tmp/ev $tmp/said $tmp/*-does $tmp/disk");
        foreach (["$tmp/sys/sdx1", "$tmp/xfs", "$tmp/disk/Tower"] as $d) {
            mkdir($d, 0700, true);
        }
        file_put_contents("$tmp/disk/" . TARGET_MARKER, json_encode(($ini === 'targets.ini' ? [] : ['mode' => 'kopia']) + $mk));
        $stat('sys/sdx1/stat', 1);
        $stat('sys/stat', 1);
        file_put_contents("$tmp/lsblk", $one);
        file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
        file_put_contents("$tmp/var.ini", "regGUID=\"1234-5678-abcd-0123456789AB\"\nfsState=\"Started\"\n");
        file_put_contents("$tmp/disks.ini", "[\"disk1\"]\ndevice=\"sdz\"\n");
        @unlink("$tmp/uuid/aaaa-0001");
        symlink("$tmp/sdx1", "$tmp/uuid/aaaa-0001");
        foreach ($does as $tool => $what) {
            file_put_contents("$tmp/$tool-does", "$what\n");
        }
        $t0 = hrtime(true);
        $out = usbFilesSh($tmp, "for f in warn err log; do eval \"\$f() { echo \\\"\$f \\\$*\\\" >>$tmp/said; }\"; done; target_files_phase() { :; }; target_kopia_pids() { :; }; targets_load $tmp/$ini; id=$id; mp=\"\$(target_mount_point \$id)\";"
            . " nokill() { kill() { :; }; }; canckill() { unset -f kill; }; open() { target_storage_ready \$id && target_storage_open \$id; echo \"open=\$? \${TGT_OK[\$id]:-yes}\"; }; $script; unset -f kill;"
            . ' for x in $TGT_LEFT; do builtin kill -9 "${x%%:*}" 2>/dev/null; done',
            "UB_VAR_INI=$tmp/var.ini UB_TGT_ROOT=$tmp/targets UB_TGT_UUID_DIR=$tmp/uuid UB_TGT_ID_DIR=$tmp/byid UB_MOUNTS_FILE=$tmp/mounts UB_DISKS_INI=$tmp/disks.ini UB_MODE=backup UB_SYS_BLOCK=$tmp/sys"
            . " UB_SYS_XFS=$tmp/xfs UB_TGT_STILL=2 UB_TGT_WRITE_MAX=60 UB_TGT_MOUNT_TIMEOUT=2 UB_TGT_QUICK=1 UB_TGT_GONE_CONFIRM=1 $env");
        $d = json_decode((string) @file_get_contents("$tmp/data/state/target-$id/disk.json"), true) ?: [];
        return ['out' => $out, 'ev' => @file("$tmp/ev", FILE_IGNORE_NEW_LINES) ?: [], 'said' => (string) @file_get_contents("$tmp/said"), 'safe' => $d['safe_to_unplug'] ?? null,
                'mounted' => $d['mounted'] ?? null, 'present' => $d['present'] ?? null, 's' => (hrtime(true) - $t0) / 1e9];
    };
    $may = fn (array $r) => str_contains($r['said'], 'may be unplugged');
    $m = "mount $tmp/sdx1";
    $ok = 'TGT_RESULT[$id]=ok; TGT_DONE_L[$id]="u|1|1|1";';

    // --- a healthy slow disk is waited for; one that completes nothing is not, however busy its times look
    $tick = 'i=1; while (( i < 40 )); do i=$((i+1)); echo "118 0 2775 1 $i 0 $((i*8)) 6 3 $((i*70)) $((i*90)) 0 0 0 0 0 0" >"$T/sys/sdx1/stat"; sleep 0.25; done & echo $! >"$T/tick"; ';
    $flush = str_replace(['sys/sdx1/stat', '118 0 2775 1 $i 0 $((i*8)) 6 3 $((i*70)) $((i*90)) 0 0 0 0 0 0'], ['sys/stat', '1 0 1 1 1 0 8 6 1 1 1 0 0 0 0 $i 5'], $tick);
    $stall = str_replace('1 $i 0 $((i*8)) 6 3', '1 1 0 8 6 3', $tick);
    $end = 'kill $(cat "$T/tick") 2>/dev/null; ';
    $quiet = function () use ($tmp): void { ($p = (int) @file_get_contents("$tmp/tick")) > 1 && posix_kill($p, 9); };
    $r = [];
    foreach (['slow' => $tick . 'sleep 5; ' . $end, 'flushing' => $flush . 'sleep 5; ' . $end] as $k => $what) {
        $r[$k] = $run("open; $ok target_storage_close \$id", ['sync' => $what]);
    }
    same('files stalled: a sync that takes far longer than the still time, its disk completing requests (or only flushes of its cache, which the whole disk counts) - waited for, unmounted for real, may be unplugged',
        array_fill(0, 2, [[$m, 'sync', 'umount'], true, false, true, true]), array_values(array_map(fn ($x) => [$x['ev'], $x['safe'], $x['mounted'], $may($x), $x['s'] > 5], $r)), json_encode($r));
    $r = $run("open; $ok target_storage_close \$id", ['sync' => $stall . 'sleep 30; ' . $end]);
    $quiet();
    same('files stalled: a disk behind a stalled bridge - requests in flight, their times growing, not one completed: the sync given up after the still time; also when the unmount then works, what was never seen written out may not be unplugged',
        [true, [$m, 'sync', 'umount'], false, false, true], [$r['s'] < 12, $r['ev'], $r['safe'], $may($r), str_contains($r['said'], 'was not seen written out')], json_encode($r));
    $r = $run("open; $ok target_storage_close \$id", ['sync' => $tick . 'sleep 30; ' . $end], 'UB_TGT_WRITE_MAX=4');
    $quiet();
    check('files stalled: a disk that moves for ever - an upper end all the same', $r['s'] < 10 && $r['s'] > 2.9 && in_array('sync', $r['ev'], true), json_encode($r));
    $r = $run("open; (sleep 2; sed -i s/Started/Stopping/ $tmp/var.ini) & $ok target_storage_close \$id", ['sync' => $tick . 'sleep 30; ' . $end]);
    $quiet();
    same('files stalled: the array stops while a slow disk is written out - not waited for any longer, no unmount that blocks, not detached, never «may be unplugged»',
        [true, [$m, 'sync'], false, true, false], [$r['s'] < 12, $r['ev'], $r['safe'], $r['mounted'], $may($r)], json_encode($r));

    // --- what no signal ends is left behind: nothing further is sent after it, nothing is called finished
    $r = $run("open; nokill; $ok target_storage_close \$id", ['sync' => 'exec sleep 40']);
    $k = $run("open; nokill; target_storage_close \$id", ['sync' => 'exec sleep 40'], '', 'kopia.ini');
    same('files stalled: the sync left behind in the kernel - no unmount sent after it to wait beside it; unencrypted: stays mounted, Kopia: detached at once; neither may be unplugged',
        [[$m, 'sync'], false, true, false, [$m, 'sync', 'umount -l'], false, false, false], [$r['ev'], $r['safe'], $r['mounted'], $may($r), $k['ev'], $k['safe'], $k['mounted'], $may($k)], json_encode([$r, $k]));
    $r = $run("open; nokill; $ok target_storage_close \$id", ['umount' => "grep -v ' xfs ' \"\$T/mounts\" >\"\$T/m2\"; mv \"\$T/m2\" \"\$T/mounts\"; exec sleep 40"]);
    same('files stalled: the unmount itself left behind, the mount already out of the list - not «unmounted», not «may be unplugged»', [[$m, 'sync', 'umount'], false, false], [$r['ev'], $r['safe'], $may($r)], json_encode($r));
    $r = $run('target_begin $id; echo "begin=$? ${TGT_OK[$id]} $([[ -e "$mp" ]] && echo folder || echo none)"; target_end $id', ['mount' => 'exec sleep 40']);
    $n = $run('nokill; target_begin $id; echo "begin=$? ${TGT_OK[$id]} $([[ -e "$mp" ]] && echo folder || echo none)"; target_end $id', ['mount' => 'exec sleep 40']);
    same('files stalled: a mount past its limit (ended, or left behind in the kernel) - nothing goes there, its folder gone (a mount that wakes up later has no place to land), and nobody calls the one left behind «may be unplugged»',
        ['begin=1 mount none', [$m], 'begin=1 mount none', [$m], false, false], [$r['out'], $r['ev'], $n['out'], $n['ev'], $n['safe'], $may($n) || $may($r)], json_encode([$r, $n]));
    $r = $run('target_begin $id; echo "begin=$? ${TGT_OK[$id]} $([[ -e "$mp" ]] && echo folder || echo none)"; target_end $id', ['mount' => 'exit 32']);
    same('files stalled: a mount that fails - the same', ['begin=1 mount none', [$m], false], [$r['out'], $r['ev'], $may($r)], json_encode($r));
    $r = $run('open; target_marker_check $id "$mp"; echo "$? ${TGT_OK[$id]}"', ['head' => 'exec sleep 40']);
    same('files stalled: the disk stalls after the mount, its marker does not come - a limit there too, nothing goes there', ["open=1 mount", true], [explode("\n", $r['out'])[0], $r['s'] < 14], json_encode($r));
    $r = $run('open; target_free_low "$mp"; echo "low=$?"; target_full_now $id; echo "full=$?"', ['df' => 'exec sleep 40'], '', 'kopia.ini');
    same('files stalled: the room can\'t be asked - never called full, and not waited for', [['open=0 yes', 'low=1', 'full=1'], true], [explode("\n", $r['out']), $r['s'] < 14], json_encode($r));
    $r = $run('mkdir -p "$mp"; TGT_DISK[$id|opened]=1; TGT_DISK[$id|dev]=' . "$tmp/sdx1" . '; mount -t xfs -o x a "$mp" & UB_LEFT_NOW=$!; p=$!; sleep 0.5; target_storage_close $id; [[ -d /proc/$p && "$(_ub_proc_state $p)" != Z ]] && echo alive || echo gone', ['mount' => 'exec sleep 40']);
    same('files stalled: a run stopped in the middle of the mount - the mount is ended with it', 'gone', $r['out'], json_encode($r));

    // --- «may be unplugged» is proven, not supposed
    $r = $run("open; mkdir $tmp/xfs/sdx1; $ok target_storage_close \$id");
    $x = $run("open; rmdir $tmp/xfs; $ok target_storage_close \$id");
    same('files unplug: unmounted, but the kernel still holds the filesystem (a file open in a detached mount, another namespace) - not «may be unplugged», said; the kernel can\'t be asked: the same',
        [[$m, 'sync', 'umount'], false, false, true, false, false], [$r['ev'], $r['safe'], $may($r), str_contains($r['said'], 'has not let go'), $x['safe'], $may($x)], json_encode([$r, $x]));
    $r = $run("open; TGT_FIRST[\$id]=1; $ok target_result_write \$id; echo \"first=\$(jq -c .first_done $tmp/data/state/target-\$id/result.json)\"; target_storage_close \$id; echo \"\${TGT_RESULT[\$id]} \$(jq -c '[.result, .first_done]' $tmp/data/state/target-\$id/result.json)\"",
        ['sync' => 'exit 1']);
    same('files unplug: the last sync says that something could not be written - the copy is failed, also where it was already written down as good; not «may be unplugged»',
        [['open=0 yes', 'first=true', 'failed ["failed",false]'], false, true], [explode("\n", $r['out']), $r['safe'], str_contains($r['said'], 'could not write everything')], json_encode($r));

    // --- two disks with one UUID: neither
    $r = $run('open; target_check() { :; }; target_begin $id; echo "begin=$?"; target_storage_close $id', ['lsblk' => "echo '" . str_replace("\n", "'; echo '", trim($two)) . "'; exit 0"]);
    $x = $run('open', ['lsblk' => 'exit 1']);
    same('files twins: a second disk with the same UUID plugged in - neither is mounted, both named, once; which disks carry it can\'t be asked: nothing either',
        [['open=1 twins', 'begin=1'], [], 1, true, 'open=1 mount', []],
        [explode("\n", $r['out']), $r['ev'], substr_count($r['said'], 'two disks with the same'), str_contains($r['said'], 'sdx1, sdy1'), $x['out'], $x['ev']], json_encode([$r, $x]));
    $r = $run("open; printf '%s' " . escapeshellarg($two) . " >$tmp/lsblk; ln -sfn $tmp/sdy1 $tmp/uuid/aaaa-0001; target_gone_begin; target_gone_look \$id; sleep 1.2; target_gone_look \$id; echo \"gone=\$?\"; target_storage_there \$id; echo \"there=\$?\"; $ok target_storage_close \$id");
    same('files twins: the clone plugged in while the disk is written (the link now names the clone) - the disk is not «unplugged»: nothing more is written, it is synced and unmounted, the twins named, never «may be unplugged»',
        [['open=0 yes', 'gone=1', 'there=1'], [$m, 'sync', 'umount'], false, true, false, true],
        [explode("\n", $r['out']), $r['ev'], $r['safe'], $r['present'], $may($r) || str_contains($r['said'], 'was unplugged'), str_contains($r['said'], 'sdx1, sdy1')], json_encode($r));

    // --- pulled: seen while it is written, let go without a sync, never detached under a writer
    $gone = "rm -r $tmp/sys/sdx1; rm $tmp/uuid/aaaa-0001;";
    $r = $run("open; $gone target_gone_begin; target_gone_look \$id; a=\$?; sleep 1.2; target_gone_look \$id; echo \"gone=\$a,\$?\"; $ok target_storage_close \$id");
    $k = $run("open; $gone target_gone_begin; target_gone_look \$id; sleep 1.2; target_gone_look \$id; echo \"gone=\$?\"; target_storage_close \$id", [], '', 'kopia.ini');
    same('files pulled: the partition and its link gone for the confirm time - gone, said as unplugged, no sync, unencrypted: a plain unmount, Kopia: detached; a disk that is away is not «safe to unplug»',
        [['open=0 yes', 'gone=1,0'], [$m, 'umount'], false, false, true, ['open=0 yes', 'gone=0'], [$m, 'umount -l'], false],
        [explode("\n", $r['out']), $r['ev'], $r['safe'], $r['present'], str_contains($r['said'], 'was unplugged'), explode("\n", $k['out']), $k['ev'], $k['safe']], json_encode([$r, $k]));

    // --- somebody still writes there (a copy a killed run left): never detached under it, never a second mount of the same filesystem
    $was = "mkdir -p \"\$mp\"; echo \"$tmp/sdx1 \$mp xfs rw 0 0\" >>$tmp/mounts; ";
    $r = $run($was . 'open', ['umount' => 'exit 32']);
    $k = $run($was . 'open', ['umount' => 'exit 32'], '', 'kopia.ini');
    same('files in use: an old mount still busy when its step opens - nothing goes there, said, it stays; Kopia (its processes ended before): detached and mounted anew, as ever',
        ['open=1 mount', ['sync', 'umount'], true, 'open=0 yes', ['sync', 'umount', 'umount -l', $m]], [$r['out'], $r['ev'], str_contains($r['said'], 'still in use'), $k['out'], $k['ev']], json_encode([$r, $k]));
    $note = "mkdir -p $tmp/data/state/target-\$id; echo '{\"v\":1,\"safe_to_unplug\":true}' >$tmp/data/state/target-\$id/disk.json; ";
    $r = $run($was . $note . 'targets_stale_release', ['umount' => 'exit 32']);
    $x = $run($was . $note . "mkdir $tmp/xfs/sdx1; targets_stale_release");
    $y = $run($was . $note . 'targets_stale_release');
    same('files in use: what an earlier run left mounted - busy: stays, said, never detached; free: unmounted, and «may be unplugged» only when the kernel let go of it',
        [['sync', 'umount'], true, ['sync', 'umount'], false, ['sync', 'umount'], true], [$r['ev'], str_contains($r['said'], 'could not be unmounted'), $x['ev'], $x['safe'], $y['ev'], $y['safe']], json_encode([$r, $x, $y]));
    // --- before anything is opened
    $r = $run("printf '[\"cache\"]\\ndevice=\"sdx\"\\n' >$tmp/disks.ini; target_begin \$id; echo \"\$? \${TGT_OK[\$id]}\"");
    $x = $run("echo '$tmp/sdx1 /mnt/disks/wd xfs rw 0 0' >>$tmp/mounts; target_storage_ready \$id; echo \"\$? \${TGT_OK[\$id]}\"; target_begin \$id; echo \"\$?\"");
    same('files refused: a disk Unraid has assigned; one mounted elsewhere (asked already at the plan) - never mounted', ['1 unraid_disk', [], "1 mounted_elsewhere\n1", []], [$r['out'], $r['ev'], $x['out'], $x['ev']], json_encode([$r, $x]));
    // --- the server's folder
    $f = fn (string $do) => $run("rm -rf $tmp/disk/Tower; $do; target_begin \$id; echo \"\$? \${TGT_OK[\$id]} \$(stat -c '%F %a' \"\$mp/Tower\" 2>/dev/null)\"")['out'];
    $r = $run('target_begin $id; rmdir "$mp/Tower"; target_storage_there $id; a=$?; ln -s /etc "$mp/Tower"; target_storage_there $id; echo "$a $?"');
    same('files folder: target_begin = 0 means the server\'s folder is there and real - made anew when it is missing (root\'s alone), a file or a link of that name: refused; asked again in the step, and never made there',
        ['0 yes directory 700', '1 wrong_disk regular file 600', '1 wrong_disk symbolic link 777', '1 1'],
        [$f(':'), $f("(umask 077; echo x >$tmp/disk/Tower)"), $f("ln -s /etc $tmp/disk/Tower"), $r['out']], json_encode($r));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The office's side: the same waits, the same proof, the same refusal of twins */
function testUsbFilesOffice(): void
{
    $tmp = usbFilesTmp('office');
    $id = 'a0000001';
    foreach (["$tmp/uuid", "$tmp/root", "$tmp/disk", "$tmp/sys/sdx/sdx1", "$tmp/xfs"] as $d) {
        @mkdir($d, 0700, true);
    }
    touch("$tmp/sdx1");
    symlink("$tmp/sdx1", "$tmp/uuid/aaaa-0001");
    symlink("$tmp/sys/sdx/sdx1", "$tmp/sys/sdx1");
    $sh = fn (string $name, string $body) => file_put_contents("$tmp/bin/$name", "#!/bin/bash\nT='$tmp'\necho \"$name\$([[ \$1 == -l ]] && echo ' -l')\" >>\"\$T/ev\"\n[[ -s \"\$T/$name-does\" ]] && . \"\$T/$name-does\"\n$body") && chmod("$tmp/bin/$name", 0755);
    $sh('mount', 'echo "${@: -2:1} ${@: -1} xfs rw,' . TARGET_MOUNT_OPTS . ' 0 0" >>"$T/mounts"' . "\n");
    $sh('umount', 'grep -v " ${@: -1} " "$T/mounts" >"$T/m.n"; mv "$T/m.n" "$T/mounts"' . "\n");
    $sh('sync', "exit 0\n");
    $part = fn (string $n, string $u) => ['name' => $n, 'type' => 'part', 'uuid' => $u];
    $lsblk = fn (array ...$p) => json_encode(['blockdevices' => array_map(fn ($x) => ['name' => substr($x['name'], 0, -1), 'type' => 'disk', 'uuid' => null, 'children' => [$x]], $p)]);
    $ctx = ['root' => "$tmp/root", 'uuid_dir' => "$tmp/uuid", 'mounts' => "$tmp/mounts", 'state' => "$tmp/data/state", 'bin' => "$tmp/bin", 'sys_block' => "$tmp/sys", 'sys_xfs' => "$tmp/xfs",
            'lsblk' => $lsblk($part('sdx1', 'AAAA-0001'), $part('sdz1', 'bbbb-0002')), 'look_every' => 1, 'still' => 2, 'mount_wait' => 2];
    $stat = fn (string $at, int $done, int $flight) => file_put_contents("$tmp/sys/$at", "118 0 2775 1 $done 0 " . $done * 8 . " 6 $flight " . $flight * 70 . ' ' . $flight * 90 . " 0 0 0 0 0 0\n");
    $try = function (array $does = [], array $more = []) use ($tmp, $ctx, $id, $stat): array {
        exec("rm -rf $tmp/ev $tmp/*-does");
        $stat('sdx/sdx1/stat', 1, 0);
        $stat('sdx/stat', 1, 0);
        file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
        foreach ($does as $t => $w) {
            file_put_contents("$tmp/$t-does", "$w\n");
        }
        $t0 = hrtime(true);
        try {
            targetMount($id, 'aaaa-0001', false, $more + $ctx);
            $r = targetUnmount($id, $more + $ctx);
        } catch (Problem $p) {
            $r = [$p->key, $p->params];
        }
        return [$r, @file("$tmp/ev", FILE_IGNORE_NEW_LINES) ?: [], (hrtime(true) - $t0) / 1e9];
    };
    $clean = ['mount', 'sync', 'umount'];
    $tick = fn (string $line, string $at = 'sdx/sdx1') => "i=1; while (( i < 40 )); do i=\$((i+1)); echo \"$line\" >\"\$T/sys/$at/stat.n\"; mv \"\$T/sys/$at/stat.n\" \"\$T/sys/$at/stat\"; sleep 0.25; done & p=\$!; sleep 5; kill \$p";
    [$r, $ev, $s] = $try(['sync' => $tick('118 0 2775 1 $i 0 $((i*8)) 6 3 $i $i 0 0 0 0 0 0')]);
    [$f, , $fs] = $try(['sync' => $tick('1 0 1 1 1 0 8 6 1 1 1 0 0 0 0 $i 5', 'sdx')]);
    same('office unplug: a slow disk that completes requests, or only flushes of its cache (counted at the whole disk), is waited for, then «may be unplugged»', [true, $clean, true, true, true], [$r, $ev, $s > 5, $f, $fs > 5]);
    [$r, $ev, $s] = $try(['sync' => $tick('118 0 2775 1 1 0 8 6 3 $((i*70)) $((i*90)) 0 0 0 0 0 0')]);
    exec('rm -f ' . escapeshellarg("$tmp/root/$id/x"));
    same('office unplug: one that completes nothing (requests in flight, times that grow) is given up after the still time - and what was not written out may not be unplugged', [false, true], [$r, $s < 5], json_encode($ev));
    mkdir("$tmp/xfs/sdx1");
    [$r, $ev] = $try();
    rmdir("$tmp/xfs/sdx1");
    same('office unplug: unmounted, but the kernel still holds the filesystem - not «may be unplugged»', [false, $clean], [$r, $ev]);
    same('office unplug: the kernel can\'t be asked; the sync failed; the unmount busy (detached): the same', [[false, $clean], [false, $clean], [false, ['mount', 'sync', 'umount', 'umount -l']], [true, $clean]],
        array_map(fn ($x) => array_slice($x, 0, 2), [$try([], ['sys_xfs' => "$tmp/none"]), $try(['sync' => 'exit 1']), $try(['umount' => '[[ $1 == -l ]] || exit 32']), $try()]));
    same('office twins: two disks with the UUID - neither is mounted, both named; lsblk not understood: not mounted either',
        [['target_twins', ['disks' => 'sdx1, sdy1']], [], 'target_mount_failed', []],
        (function () use ($try, $lsblk, $part) {
            $a = $try([], ['lsblk' => $lsblk($part('sdx1', 'aaaa-0001'), $part('sdy1', 'AAAA-0001'))]);
            $b = $try([], ['lsblk' => 'no JSON']);
            return [$a[0], $a[1], $b[0][0] ?? null, $b[1]];
        })());
    // PHP's own reads of a mounted disk have a limit (under /mnt/ always; here by the tests' switch)
    $GLOBALS['targetApart'] = true;
    $GLOBALS['targetApartWait'] = 1;
    $t0 = hrtime(true);
    $slow = targetApart("$tmp/disk", function () { sleep(20); return 'read'; }, 'gave up');
    same('office reads: a folder that does not answer - given up after the limit; the marker and an empty folder read the same way; a folder that is none, a link, one with something in it: never «empty»',
        ['gave up', true, null, true, false, false, false],
        [$slow, (hrtime(true) - $t0) / 1e9 < 5, targetMarkerRead("$tmp/disk"), targetFolderEmpty("$tmp/disk", "$tmp/disk"), targetFolderEmpty("$tmp/disk", "$tmp/nowhere"),
         targetFolderEmpty("$tmp/disk", "$tmp/sys/sdx1"), targetFolderEmpty("$tmp/disk", "$tmp/uuid")]);
    $GLOBALS['targetApartWait'] = 0;                         // nothing answers in time
    @mkdir("$tmp/shut", 0000);                               // a folder that can't be listed (root lists it all the same)
    $late = targetFolderEmpty("$tmp/disk", "$tmp/disk");
    $GLOBALS['targetApartWait'] = 5;
    same('office reads: an empty folder that did not answer in time, or that can\'t be listed, is not «empty» (no new repository goes there)', [false, posix_getuid() === 0],
        [$late, targetFolderEmpty("$tmp/disk", "$tmp/shut")]);
    unset($GLOBALS['targetApart'], $GLOBALS['targetApartWait']);
    // a look reads only so much of a disk made to keep it busy
    @mkdir("$tmp/many/Tower", 0700, true);
    for ($i = 0; $i < TARGET_LOOK_FOLDER + 50; $i++) {
        touch("$tmp/many/Tower/$i");
    }
    same('office look: never more than so many entries of one folder', TARGET_LOOK_FOLDER, targetLookContent("$tmp/many")['copies']);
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
    foreach ([$fake, "$fake/by-uuid", "$fake/by-id", "$fake/sys", "$fake/xfs", "$fake/disk/Test", "$data/state", "$tmp/boot/config/shares", "$mnt/user", "$m/appdata/c1", "$m/appdata/newapp", "$m/films/a",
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
         . " UB_TGT_UUID_DIR=$fake/by-uuid UB_TGT_ID_DIR=$fake/by-id UB_SYS_BLOCK=$fake/sys UB_SYS_XFS=$fake/xfs";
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
        $made = (bool) preg_match('/maple\/appdata@uso-backup-(?!20200101)\d{8}-\d{4}/', (string) file_get_contents("$fake/snaps.txt"));      // whatever year the clock says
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
    check('look: his page has words for it, in every language (this version writes no unencrypted copies)',
        str_contains($js, "if (r.problem === 'files_later') return T('targets.problem.files_later');")
        && array_filter(['en', 'de', 'fr', 'it', 'es'], fn ($l) => empty(langFile(OFFICE_WEB . "/desks/backup/lang/$l.json")['targets.problem.files_later'])) === []);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The formatting writes an unencrypted target too: offered to everybody, Kopia first */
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

    // --- F6: offered to everybody, Kopia first (the proposed one); a mode nobody knows is refused at the click, and by the job whatever its journal says
    $ask2 = $ask(fn () => backupTargetFormat(['disk' => (string) (targetDiskCandidates(true, $ctx)[0]['key'] ?? ''), 'mode' => 'zfs', 'name' => 'Open disk']));
    same('files format: the page is offered both, Kopia first; another mode is refused, nothing queued, nothing written', [['kopia', 'files'], 'bad_request', [], []],
        [backupTargetDisks([])['modes'], $ask2, glob("$tmp/journal/format-*.json"), $calls()]);
    $r = $format();
    $id = is_array($r) ? (string) $r['id'] : '';
    $j = readJson("$tmp/journal/format-$id.json") ?? [];
    file_put_contents("$tmp/journal/format-$id.json", (string) json_encode(['mode' => 'zfs'] + $j));
    $exit = $id === '' ? null : backupFormatJob([$id]);
    $j = readJson("$tmp/journal/format-$id.json") ?? [];
    same('files format: a journal with a mode nobody knows - the job refuses it too, the disk untouched', [1, 'failed', 'target_format_mode', false, []],
        [$exit, $j['result'] ?? null, $j['reason'] ?? null, $j['wiped'] ?? null, $calls()], json_encode($r));
    $names = function (string $d): array { $l = array_values(array_diff(scandir($d) ?: [], ['.', '..'])); sort($l, SORT_STRING); return $l; };       // Unraid's own locale sorts «Tower» before «.uso»
    // --- an unencrypted target, whole at once
    $r = $format();
    $id = is_array($r) ? (string) $r['id'] : '';
    $exit = $id === '' ? null : backupFormatJob([$id]);
    $t = backupReadTargets("$tmp/targets.ini")[$id] ?? [];
    $marker = targetMarkerRead("$tmp/diskdata") ?? [];
    $folder = targetFolderName(hostname());
    same('files format: the disk mounted with the one set of options; the marker (mode files, this server\'s folder, no repository) and the empty folder on it, no kopia/',
        [0, ['wipefs sdaa', 'wipefs sdaa1', 'mount ' . TARGET_MOUNT_OPTS . ' sdaa1', 'umount'], ['files', $folder, null, 'mine'], [TARGET_MARKER, $folder], 2],
        [$exit, $calls(), [$marker['mode'] ?? null, $marker['folder'] ?? null, array_key_exists('repo', $marker) ? $marker['repo'] : '?', targetMarkerWhose($marker ?: null, $id, $ctx)],
         $names("$tmp/diskdata"), count(scandir("$tmp/diskdata/$folder"))], json_encode(readJson("$tmp/journal/format-$id.json")));
    same('files format: the target in targets.ini is whole - fs_uuid, folder, the retention 7 4 6, no config file, no repository; the engine says the same',
        [null, $uuid, $folder, '7 4 6', false, false, 'Open disk', "$id|files|$folder||1"],
        [array_key_exists('problem', $t) ? $t['problem'] : '?', $t['fs_uuid'] ?? null, $t['folder'] ?? null, $t['keep'] ?? null, isset($t['config']), isset($t['repo']), $t['name'] ?? null,
         usbFilesSh($tmp, "targets_load $tmp/targets.ini; echo \"\${TGT_IDS[*]}|\${TGT[$id|mode]}|\${TGT[$id|folder]}|\${TGT_PROBLEM[$id]:-}|\$TGT_FILES_N\"")]);
    same('files format: the engine\'s own marker check takes the disk as it is', '0 yes',
        usbFilesSh($tmp, "targets_load $tmp/targets.ini; TGT_OK[$id]=yes; target_marker_check $id $tmp/diskdata; echo \"\$? \${TGT_OK[$id]}\"", "UB_VAR_INI=$tmp/var.ini"));
    // --- an option the kernel did not give: what is on the disk isn't touched, no target
    $again = function () use ($tmp, $uuid): void {
        exec('rm -rf ' . implode(' ', array_map('escapeshellarg', ["$tmp/diskdata", "$tmp/sys/sdaa/sdaa1", "$tmp/dev/sdaa1", "$tmp/devdisk/by-uuid/$uuid"])) . ' ' . escapeshellarg("$tmp/fx") . '/* ' . escapeshellarg("$tmp/root") . '/*');
        mkdir("$tmp/diskdata");
        file_put_contents("$tmp/mounts", "rootfs / rootfs rw 0 0\n");
        file_put_contents("$tmp/targets.ini", '');
        clearstatcache(true);
    };
    $again();
    touch("$tmp/no-opts");
    $r = $format('No options');
    $id = is_array($r) ? (string) $r['id'] : '';
    $exit = $id === '' ? null : backupFormatJob([$id]);
    unlink("$tmp/no-opts");
    $j = readJson("$tmp/journal/format-$id.json") ?? [];
    same('files format: the mount options not in force - failed at the marker: nothing written to the new filesystem, unmounted, no target',
        [1, 'failed', 'marker', [], 'umount', [], "rootfs / rootfs rw 0 0\n"],
        [$exit, $j['result'] ?? null, $j['stage'] ?? null, $names("$tmp/diskdata"), array_slice($calls(), -1)[0] ?? null, backupReadTargets("$tmp/targets.ini"), file_get_contents("$tmp/mounts")], json_encode([$r, $j]));

    // --- mkfs waits in the kernel for a stalled bridge, and the array stops: no signal ends it. The job ends, the engine's lock is free, the disk is nobody's until it is gone
    $again();
    $mkfs = (string) file_get_contents("$tmp/bin/mkfs.xfs");
    $sh('mkfs.xfs', 'kill -TERM "$(cat "$T/job.pid")"; exec sleep 40' . "\n");
    $r = $format('Stalled');
    $id = is_array($r) ? (string) $r['id'] : '';
    $u = usbFilesUnkillable('date_default_timezone_set("Europe/Zurich"); $GLOBALS["formatCtx"] = ' . var_export($ctx, true) . '; $GLOBALS["formatDir"] = ' . var_export("$tmp/journal", true)
        . '; $GLOBALS["formatRunDir"] = ' . var_export("$tmp/run", true) . '; file_put_contents(' . var_export("$tmp/job.pid", true) . ', getmypid()); $x = backupFormatJob([' . var_export($id, true) . ']);'
        . ' echo json_encode(["exit" => $x, "s" => (hrtime(true) - $T0) / 1e9]);');
    $j = readJson("$tmp/journal/format-$id.json") ?? [];
    $left = $j['left'][0] ?? [];
    $pid = (int) ($left['pid'] ?? 0);
    $lock = fopen("$tmp/state/lock", 'c+');
    $node = fopen("$tmp/dev/sdaa", 'r');
    $free = [flock($lock, LOCK_EX | LOCK_NB), flock($node, LOCK_EX | LOCK_NB)];
    flock($lock, LOCK_UN);
    $row = fn () => (fn ($c) => [$c['offered'] ?? null, $c['why'] ?? null, $c['why_params'] ?? null])(targetDiskCandidates(true, backupFormatLookCtx())[0] ?? []);
    $while = $row();
    $api = $ask(fn () => backupTargetFormat(['disk' => (string) ($r['job']['key'] ?? str_repeat('0', 32)), 'mode' => 'files', 'name' => 'Again']));
    $alive = $pid > 1 && is_dir("/proc/$pid");
    $pid > 1 && posix_kill($pid, 9);
    for ($i = 0; $i < 30 && backupFormatLeftAlive($left); $i++) {
        usleep(100000);
    }
    flock($node, LOCK_UN);
    fclose($node);
    same('files format: a mkfs no signal ends - the job ends all the same (interrupted at that step), the journal names the process, the engine\'s lock is free, the disk\'s own is not; the disk is '
        . 'not offered (in use by mkfs.xfs) and no new formatting of it starts; no target, no mount, no folder of it in state/; once the process is gone the disk is looked at again',
        [1, true, 'interrupted', 'mkfs', 'mkfs.xfs', true, [true, false], [false, 'in_use', ['by' => 'mkfs.xfs']], 'target_format_changed', [], false, true],
        [$u['exit'] ?? null, ($u['s'] ?? 99) < 15, $j['result'] ?? null, $j['stage'] ?? null, $left['tool'] ?? null, $alive, $free, $while, is_string($api) ? $api : 'queued',
         backupReadTargets("$tmp/targets.ini"), is_dir("$tmp/state/target-$id"), $row()[1] !== 'in_use'], json_encode([$u, $j, $r]));
    fclose($lock);
    file_put_contents("$tmp/bin/mkfs.xfs", $mkfs);
    foreach (['formatCtx', 'formatDir', 'formatRunDir', 'formatLaunch'] as $k) {
        unset($GLOBALS[$k]);
    }
    foreach ($keep as $k => $v) {
        $GLOBALS[$k] = $v;
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * Found on a real server with a real USB disk (2026-12-14), the office's side: while the disk is written the run card learns how much
 * lies on it (backupTargetsNow(): only a target being written that is mounted at its own place - statfs, nothing read); «Empty it…»
 * names what really helps in Unassigned Devices (its «Clear Disk», never its «Format»), and «Wake and look» never waits with «not woken»
 */
function testUsbRealDiskPage(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-realdisk-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    @mkdir("$tmp/root/a1b2c3d4", 0700, true);
    @mkdir("$tmp/root/0badc0de", 0700, true);
    try {
        // a1b2c3d4 is «mounted» (the mounts file says so; its numbers are those of the tests' own file system), 0badc0de isn't
        file_put_contents("$tmp/mounts", "/dev/sdx1 $tmp/root/a1b2c3d4 xfs rw,noatime 0 0\n");
        $ctx = ['root' => "$tmp/root", 'mounts' => "$tmp/mounts"];
        $t = fn (string $id, string $result, string $kind = 'usb') => ['id' => $id, 'kind' => $kind, 'mode' => 'files', 'result' => $result];
        $now = backupTargetsNow(['targets' => [$t('a1b2c3d4', 'running'), $t('0badc0de', 'running'), $t('deadbeef', 'planned'), $t('../etc', 'running'), $t('00c0ffee', 'running', 's3')]], $ctx);
        $size = (int) disk_total_space("$tmp/root/a1b2c3d4");
        same('real disk: how much lies on a USB disk being written - only the one mounted at its own place, never one before its turn, a name that is none or S3',
            [['a1b2c3d4'], $size, true], [array_column($now, 'id'), $now[0]['size'] ?? null, ($now[0]['used'] ?? -1) >= 0 && ($now[0]['used'] ?? 0) <= $size]);
        same('real disk: ... no run, no targets: nothing', [[], []], [backupTargetsNow(null, $ctx), backupTargetsNow(['targets' => 'x'], $ctx)]);
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
    $ud = [];
    $wake = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $office = json_decode((string) file_get_contents(OFFICE_WEB . "/lang/$l.json"), true);
        $desk = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/backup/lang/$l.json"), true);
        foreach ([$office['errors.target_format_not_empty'] ?? '', $desk['tdisk.verdict.foreign'] ?? '', $desk['tw.leftover_off'] ?? ''] as $x) {
            $ud[] = str_contains($x, '«Clear Disk»') && str_contains($x, '«Destructive Mode»') && str_contains($x, '«Format»');
        }
        $wake[] = isset($desk['tw.looking_wake']) && $desk['tw.looking_wake'] !== $desk['tw.looking'];
    }
    same('real disk: «Not empty…» in five languages names Unassigned Devices\' «Clear Disk» and its «Destructive Mode», and that its «Format» is not enough', array_fill(0, 15, true), $ud);
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    same('real disk: «Wake and look» waits with words of its own (×5)', [true, true, true, true, true, true], [...$wake, str_contains($js, "T(wake ? 'tw.looking_wake' : 'tw.looking')")]);
}

/**
 * F6: what the office says to an unencrypted USB disk and reads of it (agent/desks/backup-target-files.php): the units on its
 * page, the retention as three numbers, «that's right» to exactly the loss the page showed, a gone unit's states deleted by the
 * engine on that word alone - and nothing of it for a Kopia target, a stale page or a unit that is backed up.
 */
function testUsbFilesDesk(): void
{
    $tmp = usbFilesTmp('office');
    $id = '7e57f11e';
    $uuid = 'f0f0f0f0-1111-2222-3333-444444444444';
    mkdir("$tmp/state/target-$id", 0700, true);
    mkdir("$tmp/by-uuid", 0700);
    $ini = "; mine\n[target \"$id\"]\nkind = usb\nmode = files\nname = USB\nfs_uuid = $uuid\nfolder = Tower\nkeep = 7 4 6\n\n[target \"a1b2c3d4\"]\nkind = usb\nmode = kopia\nname = WD\nfs_uuid = aaaa1111-1111-2222-3333-444444444444\n";
    file_put_contents("$tmp/targets.ini", $ini);
    $st = fn (int $seq, int $t, array $more = []): array => $more + ['state' => date('Y-m-d_Hi', $t), 'seq' => $seq, 'run' => 'r', 'finished' => $t + 60, 'source_time' => $t, 'files' => 10, 'bytes' => 100,
        'missed' => 0, 'live' => [], 'suspect' => null, 'open' => false, 'frozen' => false];
    $t0 = 1791600000;
    $lost = ['why' => ['files'], 'files' => [9000, 10], 'bytes' => [5000000, 100]];
    $states = ['v' => 1, 'id' => $id, 'fs_uuid' => $uuid, 'folder' => 'Tower', 'size' => 1000, 'free' => 400, 'time' => $t0, 'units' => [
        ['dir' => 'Shares/Fotos', 'name' => 'Fotos', 'current' => true, 'last' => ['result' => 'ok', 'code' => '', 'value' => ''],
            'big' => [['path' => 'a.img', 'size' => 5, 'n' => 3], ['path' => 'b.img', 'size' => 9, 'n' => 4], ['path' => 'twice.img', 'size' => 99, 'n' => 2], ['path' => "a\nb", 'size' => 9, 'n' => 9], 'x'], 'states' => [$st(4, $t0, ['suspect' => $lost, 'open' => true]), $st(3, $t0 - 86400, ['frozen' => true, 'files' => 9000, 'bytes' => 5000000])]],
        ['dir' => 'VMs/win', 'name' => 'win', 'current' => true, 'last' => ['result' => 'failed', 'code' => 'unreadable', 'value' => 'win/vdisk1.img'], 'states' => [$st(1, $t0 - 86400, ['live' => ['domains/win'], 'missed' => 0])]],
        ['dir' => 'Apps/weg', 'name' => 'weg', 'current' => false, 'last' => null, 'states' => [$st(2, $t0 - 99000), $st(1, $t0 - 199000)]],
        ['dir' => '../x', 'name' => 'x', 'current' => false, 'states' => [$st(1, $t0)]]]];
    $write = fn (array $s) => file_put_contents("$tmp/state/target-$id/states.json", json_encode($s));
    $write($states);
    $ctx = ['lsblk_file' => "$tmp/none", 'disks_ini' => "$tmp/none", 'devs_ini' => "$tmp/none", 'dev_root' => "$tmp/dev", 'dev_disk' => "$tmp", 'uuid_dir' => "$tmp/by-uuid", 'sys_block' => "$tmp/sys",
            'mounts' => "$tmp/mounts", 'swaps' => "$tmp/none", 'var_ini' => "$tmp/none", 'root' => "$tmp/root", 'state' => "$tmp/state", 'bin' => "$tmp/bin", 'targets_file' => "$tmp/targets.ini", 'markers' => []];
    file_put_contents("$tmp/mounts", '');
    $keep = array_intersect_key($GLOBALS, array_flip(['formatCtx', 'formatDir', 'backupReady', 'backupLaunchTest']));
    $GLOBALS['formatCtx'] = $ctx;
    $GLOBALS['formatDir'] = "$tmp/journal";
    $GLOBALS['backupReady'] = fn (): string => '/engine';
    $ran = [];
    $GLOBALS['backupLaunchTest'] = function (array $a) use (&$ran): void { $ran[] = $a; };
    $ask = function (string $a, array $r) use ($id): string {
        try {
            $f = ['keep' => 'backupTargetKeep', 'confirm' => 'backupTargetConfirm', 'forget' => 'backupTargetForget'][$a];
            $f($r + ['id' => $id]);
            return 'ok';
        } catch (Problem $e) {
            return $e->key;
        }
    };
    $units = fn (): array => array_column(backupTargetFiles($id, backupReadTargets("$tmp/targets.ini")[$id], null, $ctx)['units'], null, 'dir');
    try {
        $f = backupTargetFiles($id, backupReadTargets("$tmp/targets.ini")[$id], null, $ctx);
        same('files office: the retention, the disk\'s room, each unit (one whose name leads out left away)',
            [[7, 4, 6], 1000, 400, ['Shares/Fotos', 'VMs/win', 'Apps/weg']], [$f['keep'], $f['size'], $f['free'], array_column($f['units'], 'dir')]);
        same('files office: large files of a share that changed three times in a row and more, the largest first - not one that did twice, no name with a line break',
            [['share' => 'Fotos', 'path' => 'b.img', 'size' => 9, 'n' => 4], ['share' => 'Fotos', 'path' => 'a.img', 'size' => 5, 'n' => 3]], $f['big']);
        $u = $units();
        same('files office: a loss nobody confirmed - its number and the figures; a unit in use while copied; why there was no new state; a gone one with its states',
            [['from' => 4, 'seq' => 4, 'half' => true, 'back' => false, 'again' => false, 'files' => [9000, 10], 'bytes' => [5000000, 100]], [true, ['code' => 'unreadable', 'value' => 'win/vdisk1.img'], 1], [false, 2, $t0 - 99000]],
            [$u['Shares/Fotos']['suspect'], [$u['VMs/win']['live'], $u['VMs/win']['last'], $u['VMs/win']['states']], [$u['Apps/weg']['current'], $u['Apps/weg']['states'], $u['Apps/weg']['newest']]]);

        // the retention
        same('files office: three numbers saved', 'ok', $ask('keep', ['days' => 14, 'weeks' => 8, 'months' => 0]));
        same('files office: … in targets.ini alone there, every other line as it was', str_replace('keep = 7 4 6', 'keep = 14 8 0', $ini), (string) file_get_contents("$tmp/targets.ini"));
        same('files office: no day at all, a number too long, one missing, text - refused', ['bad_request', 'target_keep', 'target_keep', 'bad_request'],
            [$ask('keep', ['days' => 0, 'weeks' => 4, 'months' => 6]), $ask('keep', ['days' => 1000, 'weeks' => 4, 'months' => 6]), $ask('keep', ['days' => 7, 'weeks' => 4]), $ask('keep', ['days' => '7', 'weeks' => 4, 'months' => 6])]);
        same('files office: a Kopia target has no such retention, one unknown neither', ['target_unknown', 'target_unknown'],
            [$ask('keep', ['id' => 'a1b2c3d4', 'days' => 7, 'weeks' => 4, 'months' => 6]), $ask('keep', ['id' => '00000000', 'days' => 7, 'weeks' => 4, 'months' => 6])]);
        same('files office: … nothing of it written', str_replace('keep = 7 4 6', 'keep = 14 8 0', $ini), (string) file_get_contents("$tmp/targets.ini"));

        // 2.99.6: the full copies of each VM beside them; a page of before that names none leaves their number
        $had = (string) file_get_contents("$tmp/targets.ini");
        $now = fn () => backupTargetFiles($id, backupReadTargets("$tmp/targets.ini")[$id], null, $ctx);
        same('files office: copies of a VM: 2 when nobody chose; saved, read again; kept when the page names none', [2, 'ok', 5, 'ok', 5, [7, 4, 6]],
            [$now()['keep_vms'], $ask('keep', ['days' => 7, 'weeks' => 4, 'months' => 6, 'vms' => 5]), $now()['keep_vms'], $ask('keep', ['days' => 7, 'weeks' => 4, 'months' => 6]), $now()['keep_vms'], $now()['keep']]);
        $was = (string) file_get_contents("$tmp/targets.ini");
        same('files office: … none, too many, text - refused, nothing written', ['target_keep', 'target_keep', 'bad_request', $was],
            [$ask('keep', ['days' => 7, 'weeks' => 4, 'months' => 6, 'vms' => 0]), $ask('keep', ['days' => 7, 'weeks' => 4, 'months' => 6, 'vms' => 1000]), $ask('keep', ['days' => 7, 'weeks' => 4, 'months' => 6, 'vms' => '2']), (string) file_get_contents("$tmp/targets.ini")]);
        file_put_contents("$tmp/targets.ini", $had);
        $vm = fn (string $name, array $st, bool $cur = true) => ['dir' => "VMs/$name", 'current' => $cur, 'states' => $st];
        same('files office: what a copy of every VM takes: measured where it is, else the files\' size (and said so); what lies there; a VM without a state counted; a former one not',
            [['n' => 2, 'sum' => 70, 'largest' => 40, 'lies' => 75, 'measured' => false, 'without' => 1], ['n' => 0, 'sum' => 0, 'largest' => 0, 'lies' => 0, 'measured' => true, 'without' => 0]],
            [backupTargetVms([$vm('a', [['full' => true, 'room' => 40, 'bytes' => 900], ['full' => true, 'room' => 35], ['full' => false, 'room' => null, 'bytes' => 900]]), $vm('b', [['bytes' => 30]]), $vm('c', []),
                $vm('d', [['full' => true, 'room' => 999]], false), ['dir' => 'Shares/x', 'current' => true, 'states' => [['bytes' => 5]]], 'x']), backupTargetVms([])]);

        // «that's right»
        same('files office: «that\'s right» to another loss than the one there, to a unit without one - refused, nothing written', ['target_stale', 'target_stale', false],
            [$ask('confirm', ['unit' => 'Shares/Fotos', 'from' => 3, 'seq' => 3]), $ask('confirm', ['unit' => 'VMs/win', 'from' => 1, 'seq' => 1]), is_file("$tmp/state/target-$id/confirm.json")]);
        same('files office: … to the one there - noted as the engine reads it, no longer asked', ['ok', ['v' => 1, 'units' => ['Shares/Fotos' => 4]], null],
            [$ask('confirm', ['unit' => 'Shares/Fotos', 'from' => 4, 'seq' => 4]), json_decode((string) @file_get_contents("$tmp/state/target-$id/confirm.json"), true), $units()['Shares/Fotos']['suspect']]);
        $next = $states;
        array_unshift($next['units'][0]['states'], $st(5, $t0 + 86400, ['suspect' => $lost, 'open' => true]));
        $write($next);
        same('files office: … a newer loss is asked about anew', 5, $units()['Shares/Fotos']['suspect']['seq'] ?? null);
        // round 5 (the restore tester's N7): 147 files, a loss to 145 (open), 145, a loss to 30 (open), 145 again - the newest loss is made good, the first not:
        // `again` (said «was missing»); the newest as much as before the first loss: `back`; the newest the open loss itself: neither
        $s = fn (int $seq, int $files, ?array $sus = null) => ['seq' => $seq, 'files' => $files, 'bytes' => $files * 10] + ($sus === null ? [] : ['suspect' => $sus]);
        $l1 = $s(2, 145, ['files' => [147, 145], 'bytes' => [1470, 1450]]);
        $l2 = $s(4, 30, ['files' => [145, 30], 'bytes' => [1450, 300]]);
        $loss = fn (array $states, array $open) => array_intersect_key(backupTargetLoss($states, $open), ['half' => 1, 'back' => 1, 'again' => 1]);
        same('files office (N7): the newest loss made good again, an older one not - «again»; all made good - «back»; the loss the newest state itself - neither',
            [['half' => false, 'back' => false, 'again' => true], ['half' => false, 'back' => true, 'again' => false], ['half' => true, 'back' => false, 'again' => false],
             ['half' => false, 'back' => false, 'again' => false]],
            [$loss([$s(5, 145), $l2, $s(3, 145), $l1, $s(1, 147)], [$l2, $l1]), $loss([$s(5, 147), $l2, $s(3, 145), $l1, $s(1, 147)], [$l2, $l1]),
             $loss([$l2, $s(3, 145), $l1, $s(1, 147)], [$l2, $l1]), $loss([$s(3, 145), $l1, $s(1, 147)], [$l1])]);

        // a gone unit's states
        same('files office: delete - not while the disk is away', ['target_absent', []], [$ask('forget', ['unit' => 'Apps/weg', 'states' => 2]), $ran]);
        mkdir("$tmp/dev", 0700);
        touch("$tmp/dev/sdz1");
        symlink("$tmp/dev/sdz1", "$tmp/by-uuid/$uuid");
        $GLOBALS['formatCtx']['uuid_dir'] = "$tmp/by-uuid";
        same('files office: delete - never a unit still backed up, another number of states than the page showed, a unit not on it',
            ['target_stale', 'target_stale', 'target_stale', []],
            [$ask('forget', ['unit' => 'Shares/Fotos', 'states' => 3]), $ask('forget', ['unit' => 'Apps/weg', 'states' => 1]), $ask('forget', ['unit' => 'Apps/none', 'states' => 1]), $ran]);
        if (targetPartition($uuid, $GLOBALS['formatCtx']) !== null) {
            same('files office: delete - the engine does it, for exactly this unit', ['ok', [['/engine/backup.sh', "--target-forget=$id", '--unit=Apps/weg', '--states=2']]], [$ask('forget', ['unit' => 'Apps/weg', 'states' => 2]), $ran]);
        } else {
            check('files office: the stand-in disk is found', false);
        }
        $forget = fn (array $j) => file_put_contents("$tmp/state/target-$id/forget.json", json_encode($j + ['v' => 1, 'id' => $id, 'unit' => 'Apps/weg', 'states' => 1, 'started' => 100, 'finished' => null, 'why' => null]));
        $forget(['state' => 'running']);
        file_put_contents("$tmp/state/lock", '');
        same('files office: «running» with nobody at the engine\'s lock - it ended without a word', ['failed', 'stopped'], (fn ($x) => [$x['state'] ?? null, $x['why'] ?? null])(backupTargetForgetNow($id, $ctx)));
        $h = fopen("$tmp/state/lock", 'ae');
        flock($h, LOCK_EX);
        same('files office: … while it is held - running', 'running', backupTargetForgetNow($id, $ctx)['state'] ?? null);
        flock($h, LOCK_UN);
        $forget(['state' => 'done', 'finished' => 120]);
        $job = fn (int $asked) => backupTargetForgetJob(['id' => $id, 'unit' => 'Apps/weg', 'asked' => $asked])['job']['state'] ?? null;
        same('files office: how it stands - the job asked for, not the one before', ['done', null], [$job(100), $job(101)]);
    } finally {
        foreach (['formatCtx', 'formatDir', 'backupReady', 'backupLaunchTest'] as $k) {
            unset($GLOBALS[$k]);
            if (isset($keep[$k])) {
                $GLOBALS[$k] = $keep[$k];
            }
        }
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/**
 * F6: «USB disk» as a level comes from the complete states on the disk (states.json), never from a run's word: a doubtful one (a
 * loss nobody confirmed, copied while in use) counts and is marked, a deleted one is gone, another disk's list says nothing.
 */
function testUsbFilesLevel(): void
{
    $tmp = usbFilesTmp('level');
    $id = '7e57f11e';
    $uuid = 'f0f0f0f0-1111-2222-3333-444444444444';
    $dir = "$tmp/data/state/target-$id";
    mkdir($dir, 0700, true);
    file_put_contents("$tmp/data/settings.ini", "[general]\ndumps_share = UnraidSecretaryOffice\n[kopia]\nenabled = yes\n[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = kopia\n");
    file_put_contents("$tmp/data/targets.ini", "[target \"$id\"]\nkind = usb\nmode = files\nname = USB\nfs_uuid = $uuid\nfolder = Tower\n");
    $t0 = 1791600000;
    file_put_contents("$tmp/data/state/history.jsonl", json_encode(['run' => 'r1', 'started' => $t0, 'finished' => $t0 + 100, 'result' => 'ok',
        'targets' => [['id' => $id, 'done' => [['name' => 'Fotos', 'ok' => true, 'finished' => $t0 + 50]]]]]) . "\n");
    $turn = 0;
    $level = function (?array $states, array $more = [], ?array $confirm = null) use ($tmp, $dir, $id, $uuid, &$turn): array {
        @unlink("$dir/states.json");
        @unlink("$dir/confirm.json");
        if ($states !== null) {
            file_put_contents("$dir/states.json", json_encode($more + ['v' => 1, 'id' => $id, 'fs_uuid' => $uuid, 'folder' => 'Tower', 'units' => [['dir' => 'Shares/Fotos', 'name' => 'Fotos', 'current' => true, 'states' => $states]]]));
        }
        $confirm === null || file_put_contents("$dir/confirm.json", json_encode(['v' => 1, 'units' => $confirm]));
        foreach (glob("$dir/*.json") ?: [] as $f) {
            touch($f, 1791700000 + ++$turn);          // another file for the truth's stamp every time
        }
        $s = backupReadSettings("$tmp/data/settings.ini");
        $i = backupProtectionInfo('/mnt/user/Fotos/a.jpg', $s, [], backupTruth("$tmp/data", "$tmp/none", "$tmp/none"));
        return [$i['level'], array_values(array_diff($i['why'], ['kopia_never'])), $i['since']];
    };
    $st = fn (int $seq, int $t, array $more = []): array => $more + ['seq' => $seq, 'finished' => $t, 'source_time' => $t - 10, 'live' => [], 'open' => false, 'suspect' => null];
    try {
        same('files level: a complete state on the disk - «USB disk»', ['usb', [], null], $level([$st(1, $t0 + 50)]));
        same('files level: a run that said ok, and no state there (deleted, or never written) - not', [['local', [], null], ['local', [], null]], [$level([]), $level(null)]);
        same('files level: the list of another disk, of another server\'s folder - not', ['local', 'local'],
            [$level([$st(1, $t0 + 50)], ['fs_uuid' => 'aaaa1111-1111-2222-3333-444444444444'])[0], $level([$st(1, $t0 + 50)], ['folder' => 'OldBox'])[0]]);
        same('files level: states of a share the disk\'s backup leaves out since then (no longer backed up) - not', ['local', [], null],
            $level([], ['units' => [['dir' => 'Shares/Fotos', 'name' => 'Fotos', 'current' => false, 'states' => [$st(1, $t0 + 50)]]]]));
        same('files level: a loss nobody confirmed counts, with its mark', ['usb', ['target_suspect'], null], $level([$st(2, $t0 + 50, ['open' => true]), $st(1, $t0 - 9000)]));
        same('files level: … also when the state after it looks whole', ['usb', ['target_suspect'], null], $level([$st(3, $t0 + 50), $st(2, $t0 - 50, ['open' => true])]));
        same('files level: … confirmed - no mark any more', ['usb', [], null], $level([$st(2, $t0 + 50, ['open' => true])], [], ['Shares/Fotos' => 2]));
        same('files level: copied while in use counts, with its mark', ['usb', ['target_live'], null], $level([$st(1, $t0 + 50, ['live' => ['Fotos']])]));
        same('files level: an older copy than the newest run - still «USB disk», since then', ['usb', ['target_old'], $t0 - 9000], $level([$st(1, $t0 - 9000)]));
        // a second target that holds it without a doubt: no mark
        $truth = ['runs' => 1, 'kopia' => ['good' => [], 'last' => [], 'held' => false, 'gone' => false, 'stuck' => null, 'away' => null], 'no_snaps' => [], 'new' => [], 'partner' => [],
                  'targets' => ['7e57f11e' => ['name' => 'USB', 'level' => 'usb', 'good' => ['Fotos' => 5], 'mark' => ['Fotos' => 'suspect']], 'a1b2c3d4' => ['name' => 'WD', 'level' => 'usb', 'good' => ['Fotos' => 5]]]];
        $s = backupReadSettings("$tmp/data/settings.ini");
        same('files level: the same share whole on another USB disk - no mark', false, in_array('target_suspect', backupProtectionInfo('/mnt/user/Fotos/a.jpg', $s, [], $truth)['why'], true));
        $missing = [];
        foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
            $t = langFile(OFFICE_WEB . "/lang/$l.json");
            foreach (['target_suspect', 'target_live'] as $w) {
                isset($t["protect.why.$w"], $t["protect.why_text.$w"]) || $missing[] = "$l $w";
            }
        }
        same('files level: the marks have their words x5', [], $missing);
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}

/**
 * F6: the messages about an unencrypted USB disk in the run's notification (common.sh ub_files_item) - the sentences of
 * tests/usb-files-words.json, which the page must say as well (tests/backuptiles.js); every reason the engine gives has words or
 * the common ones; their keys x5.
 */
function testUsbFilesWords(): void
{
    $tmp = usbFilesTmp('words');
    $list = json_decode((string) file_get_contents(OFFICE_DIR . '/tests/usb-files-words.json'), true);
    $say = function (array $w, string $l) use ($tmp): array {
        file_put_contents("$tmp/lang", json_encode(['lang' => $l]));
        $args = implode(' ', array_map(fn ($k, $v) => escapeshellarg("$k=$v"), array_keys($w['params']), $w['params']));
        [, $out] = runEnv(['bash', '-c', 'source "$1" >/dev/null 2>&1; LOG_FILE=""; warn_code ' . $w['code'] . ' x ' . $args . ' >/dev/null 2>&1; ub_run_items; printf "%s\n%s" "$UB_ITEMS_DESC" "$UB_ITEMS_LINES"', 'sh',
            OFFICE_DIR . '/backup/lib/common.sh'], ['UB_DATA' => "$tmp/data", 'UB_NOTIFY_LANG_FILE' => "$tmp/lang"], 30);
        $o = explode("\n", (string) $out, 2);
        return [$o[0], trim($o[1] ?? '')];
    };
    try {
        check('files words: the list is there', is_array($list) && count($list) > 10);
        foreach ($list as $i => $w) {
            [$short, $long] = $say($w, 'de');
            same("files words: {$w['code']} " . ($w['params']['why'] ?? $w['params']['n'] ?? $i), $w['de'], $long);
            check("files words: … short, in words ($i)", $short !== '' && strlen($short) <= 80 && !preg_match('#[{}]|Shares/|Apps/|VMs/#', $short), $short);
        }
        $bad = [];
        foreach (['en', 'fr', 'es', 'it'] as $l) {
            foreach ([0, 3, 6, 8, 9, 14] as $i) {
                [$short, $long] = $say($list[$i], $l);
                if ($short === '' || $long === '' || preg_match('/[{}]/', $short . $long)) {
                    $bad[] = "$l $i: $short / $long";
                }
            }
        }
        same('files words: the other languages the same way', [], $bad);
        // the variants' keys, a reason's words: everywhere the same ones
        $want = null;
        $diff = [];
        foreach (['de', 'en', 'fr', 'es', 'it'] as $l) {
            $keys = array_values(array_filter(array_keys(langFile(OFFICE_WEB . "/desks/backup/lang/$l.json")), fn ($k) => (bool) preg_match('/^files_|^(?:warn_code|notify_item)\.target_files_|^(?:warn_code|notify_item)\.target_(?:full|yanked)_files$/', $k)));
            sort($keys);
            $want ??= $keys;
            $diff = [...$diff, ...array_diff($want, $keys), ...array_diff($keys, $want)];
        }
        same('files words: the keys x5', [], $diff);
    } finally {
        exec('rm -rf ' . escapeshellarg($tmp));
    }
}
